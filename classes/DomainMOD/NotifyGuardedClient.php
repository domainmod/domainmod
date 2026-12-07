<?php
/**
 * /classes/DomainMOD/NotifyGuardedClient.php
 *
 * This file is part of DomainMOD, an open source domain and internet asset manager.
 * Copyright (c) 2010-2026 Greg Chetcuti <greg@chetcuti.com>
 *
 * Project: http://domainmod.org   Author: https://greg.ca
 *
 * DomainMOD is free software: you can redistribute it and/or modify it under the terms of the GNU General Public
 * License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later
 * version.
 *
 * DomainMOD is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
 * warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with DomainMOD. If not, see
 * http://www.gnu.org/licenses/.
 *
 */
//@formatter:off
namespace DomainMOD;

use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/*
 * The HTTP client a notification attempt gets (see NotifyHttp::clientFor()): a decorator around a new CurlHttpClient
 * that only ever reaches the destination OutboundGuard checked. Every request is refused unless its scheme, host, and
 * port are the checked ones, and is sent with the guard's own options, whatever the caller passed: the address pinned
 * (resolve), no redirects, no proxy, certificates verified against HttpClient's CA choice, the timeouts, no
 * compression, and an on_progress callback that aborts a request whose connected address isn't a checked one
 * (pin_mismatch) or whose body passes MAX_BODY (too_large). It paces requests to the same host, checks the deadline
 * before each request, and asks the mark callback before the first one (a delivery's request_started mark, see
 * Notify), and it keeps a record of the last request it made or refused, which the result codes come from.
 */
class NotifyGuardedClient implements HttpClientInterface
{
    const MAX_BODY = 1048576;  // 1 MB
    const TIMEOUT = 5;         // seconds of idle time
    const MAX_DURATION = 10;   // seconds for a whole request
    const MIN_TIME = 3;        // seconds a request needs left before the deadline to start
    const PACE = 1.0;          // seconds between requests to the same host in a request

    // When each host was last sent a request in this PHP request, shared by every client (Rdap::pace() does the same)
    protected static $last_request = array();

    protected $inner;
    protected $destination;
    protected $scheme;
    protected $deadline;
    protected $mark;
    protected $user_agent;

    /*
     * The record: 'response' (the last response returned, or null), 'refusal' ('' or the reason the last request was
     * refused: not_allowed, timeout, or unsent), 'guard' ('' or pin_mismatch), 'guard_before' (whether that was found
     * before anything was sent), 'too_large' (whether a body passed MAX_BODY), 'requests' (how many were started), and
     * 'message_request' (whether the last request carries the message rather than a lookup)
     */
    public $record = array();

    public function __construct(OutboundDestination $destination, $scheme, $deadline = null, $mark = null,
                                $inner = null, $user_agent = '')
    {
        $this->destination = $destination;
        $this->scheme = (string) $scheme;
        $this->deadline = $deadline === null ? null : (float) $deadline;
        $this->mark = $mark;
        $this->inner = $inner ?? new CurlHttpClient();
        $this->user_agent = $user_agent !== '' ? $user_agent : 'DomainMOD/' . (defined('SOFTWARE_VERSION') ? SOFTWARE_VERSION : '');
        $this->record = array('response' => null, 'refusal' => '', 'guard' => '', 'guard_before' => false,
            'too_large' => false, 'requests' => 0, 'message_request' => true);
    }

    // Forgets the pacing times (for the tests)
    public static function resetPacing()
    {
        self::$last_request = array();
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        // A GET is only ever Matrix's alias lookup, which doesn't carry the message
        $this->record['message_request'] = strtoupper($method) !== 'GET';
        $this->record['guard'] = '';
        $this->record['too_large'] = false;

        $parts = OutboundGuard::urlParts($url);
        $same = false;
        if ($parts !== null && $parts[0] === $this->scheme && $parts[2] === $this->destination->port) {
            $host = $parts[1];
            if (substr($host, 0, 1) === '[' && substr($host, -1) === ']') $host = substr($host, 1, -1);
            list($reason, $normalized) = OutboundGuard::normalizeHost($host, true);
            $same = $reason === '' && $normalized === $this->destination->host;
        }
        if (!$same || !$this->destination->allowed) return $this->refuse('not_allowed');

        // Pacing: at least PACE seconds since this host's last request, when there's time to wait
        $key = $this->destination->host . ':' . $this->destination->port;
        if (isset(self::$last_request[$key])) {
            $wait = self::$last_request[$key] + self::PACE - microtime(true);
            if ($wait > 0) {
                if ($this->deadline !== null && $this->deadline - microtime(true) - $wait < self::MIN_TIME) {
                    return $this->refuse($this->record['requests'] === 0 && $this->mark !== null ? 'unsent' : 'timeout');
                }
                usleep((int) ceil($wait * 1000000));
            }
        }

        $left = $this->deadline === null ? null : $this->deadline - microtime(true);
        if ($left !== null && $left < self::MIN_TIME) {
            return $this->refuse($this->record['requests'] === 0 && $this->mark !== null ? 'unsent' : 'timeout');
        }

        // The mark (a delivery's request_started), before the first request: a mark that doesn't take sends nothing. A
        // later request asks it again ($again), so a destination changed (or an owner deactivated) in between gets
        // nothing more. The only later request is Matrix's message after its room lookup, so a refusal there means no
        // message was sent, and it counts as unsent too (the claim given back, not a failed attempt).
        if ($this->mark !== null) {
            if ($this->record['requests'] === 0 && !call_user_func($this->mark)) return $this->refuse('unsent');
            if ($this->record['requests'] > 0 && !call_user_func($this->mark, true)) return $this->refuse('unsent');
            // The mark can wait for a lock, so the time left is read again after it. A first request that runs out of
            // time here was never sent, so it counts as unsent (its claim is given back), not as a failed attempt.
            if ($left !== null) {
                $left = $this->deadline - microtime(true);
                if ($left < self::MIN_TIME) return $this->refuse($this->record['requests'] === 0 ? 'unsent' : 'timeout');
            }
        }

        $options = $this->guarded($options, $left);
        self::$last_request[$key] = microtime(true);
        $this->record['requests']++;
        $this->record['refusal'] = '';
        $response = $this->inner->request($method, OutboundGuard::rebuildUrl($url, $this->destination), $options);
        $this->record['response'] = $response;
        return $response;
    }

    // The caller's options with every guard option set to the decorator's own value
    public function guarded(array $options, $left = null)
    {
        $destination = $this->destination;
        $record = &$this->record;
        $caller_progress = $options['on_progress'] ?? null;

        $options['resolve'] = array();
        if (!$destination->literal) {
            $address = $destination->firstAddress();
            $options['resolve'][$destination->host] = $address;
            if (substr($destination->host, -1) === '.') $options['resolve'][substr($destination->host, 0, -1)] = $address;
        }
        $options['max_redirects'] = 0;
        $options['proxy'] = '';
        $options['no_proxy'] = '*';
        $options['verify_peer'] = true;
        $options['verify_host'] = true;
        unset($options['cafile'], $options['capath'], $options['local_cert'], $options['local_pk'], $options['bindto']);
        $options = array_merge($options, HttpClient::caOptions());
        $options['timeout'] = self::TIMEOUT;
        $options['max_duration'] = $left === null ? self::MAX_DURATION : max(1, min(self::MAX_DURATION, $left - 1));
        $options['extra'] = array();
        $headers = array();
        foreach ((array) ($options['headers'] ?? array()) as $name => $value) {
            if (is_string($name) && in_array(strtolower($name), array('accept-encoding', 'user-agent'), true)) continue;
            if (is_int($name) && is_string($value) && preg_match('/^(accept-encoding|user-agent)\s*:/i', $value)) continue;
            $headers[$name] = $value;
        }
        $headers['Accept-Encoding'] = 'identity';
        $headers['User-Agent'] = $this->user_agent;
        $options['headers'] = $headers;
        $options['on_progress'] = function ($downloaded, $size, array $info) use ($destination, &$record, $caller_progress) {
            $ip = (string) ($info['primary_ip'] ?? '');
            if ($ip !== '' && !$destination->holds(trim($ip, '[]'))) {
                $record['guard'] = 'pin_mismatch';
                $record['guard_before'] = false;
                OutboundGuard::recordLocalFailure('pin_mismatch');
                throw new \RuntimeException('pin_mismatch');
            }
            if ((int) $downloaded > self::MAX_BODY) {
                $record['too_large'] = true;
                throw new \RuntimeException('too_large');
            }
            if (is_callable($caller_progress)) call_user_func($caller_progress, $downloaded, $size, $info);
        };
        return $options;
    }

    // Records a refusal, which replaces any earlier response, and throws the transport exception a refused request gives
    protected function refuse($reason)
    {
        $this->record['refusal'] = $reason;
        $this->record['response'] = null;
        throw new NotifyRefusedException($reason);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    public function withOptions(array $options): static
    {
        // The guard's options can't be changed, so the same client is returned
        return $this;
    }

} //@formatter:on
