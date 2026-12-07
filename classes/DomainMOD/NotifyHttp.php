<?php
/**
 * /classes/DomainMOD/NotifyHttp.php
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

/*
 * The address rules for notification channels: which OutboundGuard rule a channel uses, the check itself (on every
 * attempt, not only when a channel is saved), what a refusal records, and the guarded client an attempt gets. There's
 * no resolver or address list here: OutboundGuard does all of that.
 */
class NotifyHttp
{
    // A client the tests use in place of CurlHttpClient (a Symfony MockHttpClient), or null
    public static $test_inner = null;

    /*
     * The rule a channel uses: ADMIN_NOTIFY for a system channel of a self-hosted type (NotifyServices::hasServer()) with
     * the private network box ticked (which OutboundGuard turns into PUBLIC while private hosts are blocked), PUBLIC for
     * everything else, the fixed hosts included even if the box was ticked, so a resolver pointing one at an internal
     * address is refused like any other name
     */
    public static function rule($user_id, $allow_private, $type)
    {
        return ((int) $user_id === 0 && (int) $allow_private === 1 && NotifyServices::hasServer($type)) ? OutboundGuard::ADMIN_NOTIFY : OutboundGuard::PUBLIC;
    }

    /*
     * The result code for a refused check: server_problem for a cause on this server (an unreadable $blocked_ranges,
     * and the other OutboundGuard::SERVER_CAUSES), timeout when the lookup ran out of time, dns_failed for a name that
     * didn't resolve, and not_allowed for everything else (a private, loopback, or reserved address, an address in
     * $blocked_ranges, or a host or port the rule refuses)
     */
    public static function refusalResult(OutboundDestination $destination)
    {
        if ($destination->isServerProblem()) return 'server_problem';
        if ($destination->reason === 'timeout') return 'timeout';
        if ($destination->reason === 'no_dns') return 'dns_failed';
        return 'not_allowed';
    }

    /*
     * Whether plain http:// may be used: only a system channel with the private network box, while private hosts may
     * be reached, for the types that allow it (NotifyServices::PLAIN_HTTP_TYPES), and then only to a private address
     * (checked per attempt in clientFor())
     */
    public static function plainHttpAllowed($user_id, $allow_private, $type)
    {
        return self::rule($user_id, $allow_private, $type) === OutboundGuard::ADMIN_NOTIFY && !OutboundGuard::blocksPrivate()
            && in_array($type, NotifyServices::PLAIN_HTTP_TYPES, true);
    }

    /*
     * Checks a destination and returns array(client, result): a NotifyGuardedClient for it with result '', or null with
     * the refusal's result code. Plain http:// is only allowed under ADMIN_NOTIFY to addresses that are all private.
     */
    public static function clientFor($scheme, $host, $port, $rule, $deadline = null, $mark = null)
    {
        $scheme = strtolower((string) $scheme);
        if (!in_array($scheme, array('http', 'https'), true)) return array(null, 'not_allowed');
        $port = (int) $port;
        if (substr((string) $host, 0, 1) === '[' && substr((string) $host, -1) === ']') $host = substr((string) $host, 1, -1);
        $destination = OutboundGuard::check((string) $host, $port, $rule, $deadline);
        if (!$destination->allowed) return array(null, self::refusalResult($destination));
        if ($scheme === 'http') {
            if ($rule !== OutboundGuard::ADMIN_NOTIFY || OutboundGuard::blocksPrivate()) return array(null, 'not_allowed');
            foreach ($destination->addresses as $address) {
                if (OutboundGuard::classify($address) !== 'private') return array(null, 'not_allowed');
            }
        }
        return array(new NotifyGuardedClient($destination, $scheme, $deadline, $mark, self::$test_inner), '');
    }

    // The check a save makes before storing a destination: '' when it's allowed, or the page's message
    public static function saveMessage($scheme, $host, $port, $rule)
    {
        list($client, $result) = self::clientFor($scheme, $host, $port, $rule, microtime(true) + 10);
        if ($client !== null) return '';
        // A host the rule refuses as written (an IP address, a trailing dot, or an underscore) gets its own message, since
        // nothing was looked up
        if ($result === 'not_allowed' && strtolower((string) $scheme) !== 'http') {
            $bare = (string) $host;
            if (substr($bare, 0, 1) === '[' && substr($bare, -1) === ']') $bare = substr($bare, 1, -1);
            $admin = $rule === OutboundGuard::ADMIN_NOTIFY;
            list($reason, $normalized, $literal) = OutboundGuard::normalizeHost($bare, $admin);
            if ($reason !== '' || ($literal === null && strpos($normalized, '_') !== false && !$admin)
                || (!$admin && substr($normalized, -1) === '.')) {
                return $admin
                    ? _('Enter a host name such as chat.example.com, or tick the private network box to use an IP address or a short name.')
                    : _('Enter a host name such as chat.example.com. IP addresses and names with underscores aren\'t allowed here.');
            }
        }
        return self::resultText($result);
    }

    // A result code's message on the pages (never text from a response)
    public static function resultText($result)
    {
        $texts = array(
            // TRANSLATORS: The result of sending a notification.
            'ok' => _('Sent'),
            'timeout' => _("The service didn't answer in time."),
            'dns_failed' => _("The server's name couldn't be found."),
            'no_connect' => _("The server couldn't be reached."),
            'tls_failed' => _("The server's certificate couldn't be verified."),
            'http_401' => _('The service refused the credentials (401).'),
            'http_403' => _('The service refused the request (403).'),
            'http_404' => _("The service couldn't find the destination (404). It may have been deleted."),
            'http_4xx' => _('The service refused the request.'),
            'http_408' => _('The service timed out (408).'),
            'http_5xx' => _('The service had an error.'),
            'redirect' => _('The service answered with a redirect, which is never followed.'),
            'not_allowed' => _("This address isn't allowed. It may be a private network address."),
            'bad_answer' => _("The service's answer couldn't be read, so the message may or may not have arrived."),
            'too_large' => _("The service's answer was too large."),
            'config_error' => _("The channel's settings couldn't be read. Edit the channel and save it again."),
            'interrupted' => _('The attempt was interrupted.'),
            'rate_limited' => _('The service asked DomainMOD to slow down.'),
            'server_problem' => _('A problem on this server stopped the request. An administrator can check System Information.'),
            'unreadable' => _("The channel's saved credentials can't be read with this installation's key. Enter them again."),
            'email_failed' => _("The email couldn't be sent. Check the email settings."),
            'no_address' => _('Your account has no email address.'),
            'unsent_time' => _("There wasn't time to send the test. Please try again."));
        return $texts[$result] ?? _('The message couldn\'t be sent.');
    }

    // Whether a result is temporary (retried on the usual schedule)
    public static function isTemporary($result)
    {
        return in_array($result, array('timeout', 'dns_failed', 'no_connect', 'http_408', 'http_5xx', 'interrupted',
            'server_problem', 'email_failed'), true);
    }

    // Whether a failed result adds to the channel's failure streak (causes on this server never do)
    public static function countsAsFailure($result)
    {
        return !in_array($result, array('ok', 'rate_limited', 'server_problem', 'unreadable', 'interrupted'), true);
    }

} //@formatter:on
