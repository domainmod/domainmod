<?php
/**
 * /classes/DomainMOD/OutboundGuard.php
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
 * Where DomainMOD's outbound requests may go. Every request that connects to a host (RDAP, WHOIS, and SSL lookups, the
 * Data Warehouse, SMTP, single sign-on, For Sale publishing, and the fixed hosts in the code) asks check() first, with
 * the rule for its kind of request, and then connects only to the addresses check() returned, so DNS can't swap them
 * afterward.
 *
 * Rules, chosen by the caller, never from the host:
 * - PUBLIC: lookups whose hosts come from outside (RDAP, WHOIS, and SSL lookups). Public addresses only.
 * - ADMIN_DW, ADMIN_SMTP, ADMIN_SSO, and ADMIN_PUBLISH (For Sale publishing), together ADMIN: hosts an administrator
 *   types. Public addresses always, and private and loopback ones while $private_hosts is 'allow'. With 'block', only public addresses on the rule's ports,
 *   apart from the exact host:port pairs the server's operator lists for that feature in $private_host_exceptions.
 * - ADMIN_NOTIFY: ADMIN for a notification channel with its private network box: never loopback, and with 'block', it's
 *   PUBLIC.
 * - FIXED: hosts in the code (registrar APIs, the version check, and so on). Public addresses only.
 *
 * Some addresses are never allowed, by any rule or setting (link-local, which holds cloud metadata, and the other
 * special-use ranges below), and $blocked_ranges adds more. The settings come from config.inc.php only (see
 * config.SAMPLE.inc.php), never from the database, which a customer's administrator or SQL restore can change.
 */
class OutboundGuard
{
    const PUBLIC = 'public';
    const ADMIN_DW = 'admin_dw';
    const ADMIN_SMTP = 'admin_smtp';
    const ADMIN_SSO = 'admin_sso';
    const ADMIN_NOTIFY = 'admin_notify';
    const ADMIN_PUBLISH = 'admin_publish';
    const FIXED = 'fixed';

    const MIN_RESOLVE_TIME = 5; // PHP's resolver has no timeout of its own, so a lookup only starts with this much left
    const MIN_CURL_VERSION = 0x073B00; // 7.59.0, the first libcurl that takes several addresses in one CURLOPT_RESOLVE entry
    const FAILURE_FILE = 'outbound-guard.failed';

    // The ports each ADMIN rule may use while private hosts are blocked (an exception's own port replaces the list)
    const BLOCK_PORTS = array(self::ADMIN_DW => array(2087, 2086, 443), self::ADMIN_SMTP => array(25, 465, 587, 2525),
        self::ADMIN_SSO => array(443), self::ADMIN_PUBLISH => array(22, 21, 990));

    // Each ADMIN rule's key in $private_host_exceptions
    const EXCEPTION_KEYS = array(self::ADMIN_DW => 'dw', self::ADMIN_SMTP => 'smtp', self::ADMIN_SSO => 'sso',
        self::ADMIN_PUBLISH => 'publish');

    // The causes on this server, not the destination: the "problem on this server" messages are for these
    const SERVER_CAUSES = array('bad_config', 'old_curl', 'option', 'pin_mismatch', 'no_stream');

    /*
     * Never allowed, by any rule or setting. IPv4-mapped addresses (::ffff:a.b.c.d) are checked as the IPv4 address they
     * carry, and every IPv6 address outside 2000::/3 that isn't private or loopback is refused too, without being listed.
     */
    const NEVER = array(
        '0.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3', '100.100.100.200/32', '168.63.129.16/32',
        '::/96', 'fe80::/10', 'fec0::/10', '2001::/23', '2001:db8::/32', '2002::/16', '100::/64', '64:ff9b::/96',
        '64:ff9b:1::/48', 'ff00::/8', '3fff::/20', 'fd00:ec2::/32', 'fd20:ce::254/128');
    const LOOPBACK = array('127.0.0.0/8', '::1/128');
    const PRIVATE = array('10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', 'fc00::/7');

    /*
     * Test-only hook: callable($host, $type), with $type 'A' or 'AAAA', returning that lookup's addresses as an array
     * of strings, or false, in place of DNS.
     */
    public static $test_resolve = null;
    // Test-only hook: a libcurl version number (as curl_version()['version_number'] gives it) in place of the real one
    public static $test_curl_version = null;
    // Test-only hook: true or false in place of whether stream_socket_client() can be used
    public static $test_stream_sockets = null;

    // The settings as config.inc.php gave them (see configure()), and as settings() worked them out
    protected static $config = null;
    protected static $settings = null;

    /*
     * Sets the three settings in place of the constants _includes/software.inc.php defines from config.inc.php: the raw
     * $private_hosts, $private_host_exceptions, and $blocked_ranges values (null when the line is missing). For tests,
     * and anything else that has to check another configuration.
     */
    public static function configure($private_hosts = null, $exceptions = null, $blocked_ranges = null)
    {
        self::$config = array($private_hosts, $exceptions, $blocked_ranges);
        self::$settings = null;
    }

    // Goes back to the settings from config.inc.php, with no test hook
    public static function reset()
    {
        self::$config = null;
        self::$settings = null;
        self::$test_resolve = null;
        self::$test_curl_version = null;
        self::$test_stream_sockets = null;
    }

    /*
     * The settings, worked out once: array('mode' => 'allow' or 'block', 'mode_recognized' => whether $private_hosts was
     * missing, empty, 'allow', or 'block', 'exceptions' => array('dw' => ..., 'smtp' => ..., 'sso' => ...,
     * 'publish' => ...) of "host|port" keys, 'exceptions_valid' => false when the value wasn't in the expected shape (so none applies),
     * 'ranges' => the parsed $blocked_ranges, 'ranges_error' => '' or why the list can't be read).
     */
    public static function settings()
    {
        if (self::$settings !== null) return self::$settings;

        if (self::$config !== null) {
            list($mode_raw, $exceptions_raw, $ranges_raw) = self::$config;
        } else {
            $mode_raw = defined('PRIVATE_HOSTS') ? PRIVATE_HOSTS : null;
            $exceptions_raw = defined('PRIVATE_HOST_EXCEPTIONS') ? PRIVATE_HOST_EXCEPTIONS : null;
            $ranges_raw = defined('BLOCKED_RANGES') ? BLOCKED_RANGES : null;
        }

        // Missing or empty means 'allow', and anything else that isn't 'allow' or 'block' (a typo, or a value that isn't a
        // string, such as false) means 'block', so a mistake never opens private addresses
        // Only spaces and tabs are trimmed, so a NUL byte or another control character makes the value unrecognized
        $mode = is_string($mode_raw) ? strtolower(trim($mode_raw, " \t")) : ($mode_raw === null ? '' : 'unrecognized');
        $recognized = in_array($mode, array('', 'allow', 'block'), true);
        $mode = ($mode === '' || $mode === 'allow') ? 'allow' : 'block';

        list($exceptions, $exceptions_valid) = self::parseExceptions($exceptions_raw);
        list($ranges, $ranges_error) = self::parseRanges($ranges_raw);

        return self::$settings = array('mode' => $mode, 'mode_recognized' => $recognized, 'exceptions' => $exceptions,
            'exceptions_valid' => $exceptions_valid, 'ranges' => $ranges, 'ranges_error' => $ranges_error);
    }

    // Whether private hosts are blocked ($private_hosts is 'block', or a value that isn't recognized)
    public static function blocksPrivate()
    {
        return self::settings()['mode'] === 'block';
    }

    // Whether the fixed hosts' requests are checked and pinned: only with private hosts blocked or $blocked_ranges set
    // (or unreadable, which refuses them)
    public static function guardsFixed()
    {
        $settings = self::settings();
        return $settings['mode'] === 'block' || $settings['ranges'] || $settings['ranges_error'] !== '';
    }

    // Whether $rule's requests are checked at all (every rule but FIXED always is)
    public static function guards($rule)
    {
        return $rule !== self::FIXED || self::guardsFixed();
    }

    public static function isAdminRule($rule)
    {
        return in_array($rule, array(self::ADMIN_DW, self::ADMIN_SMTP, self::ADMIN_SSO, self::ADMIN_NOTIFY, self::ADMIN_PUBLISH), true);
    }

    /*
     * $private_host_exceptions as array(rule key => array("host|port" => true)), and whether it was in the expected
     * shape: an array with only the keys dw, smtp, sso, and publish (each optional), each a list of "host:port" strings
     * (an IPv6 address in brackets). Anything else is ignored as a whole, so no exception applies.
     */
    public static function parseExceptions($raw)
    {
        $empty = array('dw' => array(), 'smtp' => array(), 'sso' => array(), 'publish' => array());
        if ($raw === null || $raw === array()) return array($empty, true);
        if (!is_array($raw)) return array($empty, false);

        $parsed = $empty;
        foreach ($raw as $key => $pairs) {
            if (!is_string($key) || !isset($parsed[$key]) || !is_array($pairs)) return array($empty, false);
            foreach ($pairs as $pair) {
                $entry = is_string($pair) ? self::parsePair($pair) : null;
                if ($entry === null) return array($empty, false);
                $parsed[$key][$entry[0] . '|' . $entry[1]] = true;
            }
        }
        return array($parsed, true);
    }

    // A "host:port" pair as array(normalized host, port), or null
    public static function parsePair($pair)
    {
        if (!preg_match('/^(\[[^\]]*\]|[^:\[\]]+):([0-9]{1,5})$/', $pair, $matches)) return null;
        $port = (int) $matches[2];
        if ($port < 1 || $port > 65535) return null;
        list($reason, $host) = self::normalizeHost($matches[1], true);
        if ($reason !== '') return null;
        return array($host, $port);
    }

    /*
     * $blocked_ranges as a list of array(packed network, prefix length), and '' or why it can't be read. Missing is an
     * empty list. A value that isn't an array, or any entry that isn't a valid range, makes the whole list unreadable,
     * which refuses every request DomainMOD makes itself until it's fixed. An IPv4-mapped IPv6 range (::ffff:a.b.c.d/n,
     * n from 96 to 128) becomes the IPv4 range it covers, since addresses are checked that way.
     */
    public static function parseRanges($raw)
    {
        if ($raw === null) return array(array(), '');
        if (!is_array($raw)) return array(array(), 'not_array');

        $ranges = array();
        foreach ($raw as $entry) {
            // only spaces and tabs are trimmed, so a NUL byte or another control character makes the entry invalid
            $range = is_string($entry) ? self::parseRange(trim($entry, " \t")) : null;
            if ($range === null) return array(array(), 'bad_entry');
            $ranges[] = $range;
        }
        return array($ranges, '');
    }

    // One range as array(packed network, prefix length), or null. An address without a prefix is a single address.
    public static function parseRange($text)
    {
        // Only printable characters (inet_pton() throws on a NUL byte)
        if (!preg_match('/^[\x21-\x7e]+\z/', $text)) return null;
        $parts = explode('/', $text);
        if (count($parts) > 2) return null;
        $packed = @inet_pton($parts[0]);
        if ($packed === false || strpos($parts[0], '%') !== false) return null;
        $max = strlen($packed) * 8;
        if (count($parts) === 2) {
            if (!preg_match('/^[0-9]{1,3}$/', $parts[1])) return null;
            $bits = (int) $parts[1];
        } else {
            $bits = $max;
        }
        if ($bits > $max) return null;

        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            if ($bits < 96) return null;
            return array(substr($packed, 12), $bits - 96);
        }
        return array($packed, $bits);
    }

    /*
     * Checks one destination: the host (as given, an IP literal or a name), the port, and the rule. Resolves a name once
     * and returns an OutboundDestination: allowed, with the checked addresses (in the resolver's order) to connect to, or
     * refused, with a reason: bad_host, bad_port, no_dns, not_allowed, timeout, blocked (an address in $blocked_ranges),
     * or bad_config ($blocked_ranges can't be read, found before anything is resolved). Either way, it holds the host in
     * its normalized form (lowercase ASCII, any trailing dot kept). $deadline is an absolute time, as microtime(true)
     * gives: each blocking lookup starts only with at least MIN_RESOLVE_TIME left, and a resolver that comes back after
     * it gives timeout, whatever it returned. $clock, a callable returning the time, replaces microtime(true) for this
     * call only.
     */
    public static function check($host, $port, $rule, $deadline = null, $clock = null)
    {
        $settings = self::settings();
        $now = function () use ($clock) {
            return $clock !== null ? (float) call_user_func($clock) : microtime(true);
        };

        $destination = new OutboundDestination();
        $destination->rule = $rule;
        $destination->host = is_string($host) ? $host : '';
        $destination->port = is_int($port) ? $port : 0;

        if ($settings['ranges_error'] !== '') return $destination->refuse('bad_config', true);

        $block = $settings['mode'] === 'block';
        // A notification channel's private network box doesn't count while private hosts are blocked
        if ($rule === self::ADMIN_NOTIFY && $block) $rule = self::PUBLIC;
        $admin = self::isAdminRule($rule);

        list($reason, $normalized, $literal) = self::normalizeHost($host, $admin);
        $destination->host = $normalized;
        if ($reason !== '') return $destination->refuse($reason);

        if (is_string($port) && preg_match('/^[0-9]{1,5}$/', $port)) $port = (int) $port;
        if (!is_int($port) || $port < 1 || $port > 65535) return $destination->refuse('bad_port');
        $destination->port = $port;

        $exception = $admin && $block && isset(self::EXCEPTION_KEYS[$rule])
            && isset($settings['exceptions'][self::EXCEPTION_KEYS[$rule]][$normalized . '|' . $port]);
        $destination->exception = $exception;

        // An underscore (a Docker service or /etc/hosts name) only where private hosts may be reached
        $private_ok = $admin && (!$block || $exception);
        if ($literal === null && strpos($normalized, '_') !== false && !$private_ok) return $destination->refuse('bad_host');

        if ($admin && $block && !$exception && isset(self::BLOCK_PORTS[$rule]) && !in_array($port, self::BLOCK_PORTS[$rule], true)) {
            return $destination->refuse('bad_port');
        }

        if ($literal !== null) {

            $destination->literal = true;
            $addresses = array($literal);

        } else {

            list($status, $addresses) = self::resolve($normalized, $private_ok, $deadline, $now);
            if ($status !== 'ok') return $destination->refuse($status);

        }

        // Every address is checked against the rule before any against $blocked_ranges, so a name with one of each is
        // always the destination's refusal (not_allowed), whatever order the resolver gave them in
        foreach ($addresses as $address) {

            $class = self::classify($address);
            if ($class === 'never' || $class === 'invalid') return $destination->refuse('not_allowed');
            if ($class === 'loopback' && ($rule === self::ADMIN_NOTIFY || !$private_ok)) return $destination->refuse('not_allowed');
            if ($class === 'private' && !$private_ok) return $destination->refuse('not_allowed');

        }
        foreach ($addresses as $address) {

            if (self::inBlockedRanges($address)) return $destination->refuse('blocked', true);

        }

        $destination->addresses = $addresses;
        $destination->allowed = true;
        return $destination;
    }

    /*
     * array(reason, normalized host, the address of an IP literal or null). The reason is '' or bad_host: whitespace
     * or a control character anywhere, an IP literal where $admin is false, a name that isn't letters, digits,
     * hyphens, and underscores in labels of 1 to 63 characters (253 in all, in its ASCII form), a trailing dot where
     * $admin is false, or a last label that's a number (which cURL would read as an IPv4 address). The normalized host
     * is lowercase ASCII (an internationalised name as its punycode), with a trailing dot kept, or an IP literal's
     * canonical address, without brackets. Underscores are allowed here, and check() decides whether they're used.
     */
    public static function normalizeHost($host, $admin)
    {
        if (!is_string($host) || $host === '') return array('bad_host', '', null);
        if (!mb_check_encoding($host, 'UTF-8') || preg_match('/[\x00-\x20\x7f]|[\x{80}-\x{a0}]|\p{Z}/u', $host)) {
            return array('bad_host', $host, null);
        }

        $bracketed = $host[0] === '[' && substr($host, -1) === ']';
        $inner = $bracketed ? substr($host, 1, -1) : $host;
        $flags = $bracketed ? FILTER_FLAG_IPV6 : 0;
        if (filter_var($inner, FILTER_VALIDATE_IP, $flags) !== false) {
            $address = inet_ntop(inet_pton($inner));
            return array($admin ? '' : 'bad_host', $address, $address);
        }
        if ($bracketed || strpos($host, '[') !== false || strpos($host, ']') !== false) return array('bad_host', $host, null);

        $dot = substr($host, -1) === '.';
        $name = $dot ? substr($host, 0, -1) : $host;
        if ($dot && !$admin) return array('bad_host', $host, null);
        if ($name === '') return array('bad_host', $host, null);

        if (preg_match('/[^\x00-\x7f]/', $name)) {
            $ascii = Domain::toAscii($name);
            if ($ascii === '' || substr($ascii, -1) === '.') return array('bad_host', $host, null);
            $name = $ascii;
        }
        $name = strtolower($name);
        $normalized = $name . ($dot ? '.' : '');

        if (strlen($name) > 253) return array('bad_host', $normalized, null);
        $labels = explode('.', $name);
        foreach ($labels as $label) {
            if (!preg_match('/^[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\z/', $label)) return array('bad_host', $normalized, null);
        }
        // The URL standard's "ends in a number": all digits, or 0x and only hex digits
        if (preg_match('/^(?:[0-9]+|0x[0-9a-f]*)\z/', end($labels))) return array('bad_host', $normalized, null);

        return array('', $normalized, null);
    }

    /*
     * Resolves a name once: array(status, addresses), with status ok, no_dns, or timeout. $as_given resolves the name
     * as it is (so short names and /etc/hosts work, through socket_addrinfo_lookup() when the sockets extension is
     * loaded, since it reads /etc/hosts for IPv6 too), and otherwise it's resolved as an absolute name, so a search
     * suffix can't change it. $now is the clock.
     */
    protected static function resolve($host, $as_given, $deadline, callable $now)
    {
        $name = rtrim($host, '.');
        $lookup_name = $as_given ? $host : $name . '.';
        $enough_time = function () use ($deadline, $now) {
            return $deadline === null || $deadline - $now() >= self::MIN_RESOLVE_TIME;
        };

        if (!$enough_time()) return array('timeout', array());

        $addresses = array();

        if (self::$test_resolve !== null) {

            foreach (array('A', 'AAAA') as $type) {
                if ($type === 'AAAA' && !$enough_time()) return array('timeout', array());
                $answer = call_user_func(self::$test_resolve, $host, $type);
                if (is_array($answer)) foreach ($answer as $address) $addresses[] = (string) $address;
            }

        } elseif ($as_given && function_exists('socket_addrinfo_lookup') && function_exists('socket_addrinfo_explain')) {

            $infos = @socket_addrinfo_lookup($lookup_name, null, array('ai_socktype' => SOCK_STREAM));
            if (is_array($infos)) {
                foreach ($infos as $info) {
                    $explained = socket_addrinfo_explain($info);
                    $address = $explained['ai_addr']['sin_addr'] ?? ($explained['ai_addr']['sin6_addr'] ?? '');
                    if (is_string($address) && $address !== '') $addresses[] = $address;
                }
            }

        } else {

            $ipv4_addresses = @gethostbynamel($lookup_name);
            if (is_array($ipv4_addresses)) $addresses = $ipv4_addresses;

            // the second query has no timeout of its own either
            if (!$enough_time()) return array('timeout', array());

            $ipv6_records = @dns_get_record($lookup_name, DNS_AAAA);
            if (is_array($ipv6_records)) {
                foreach ($ipv6_records as $record) {
                    if (!empty($record['ipv6'])) $addresses[] = $record['ipv6'];
                }
            }

        }

        if ($deadline !== null && $now() > $deadline) return array('timeout', array());

        // Every address in the resolver's order, each once (an IPv4-mapped one is still checked as its IPv4 address)
        $unique = array();
        foreach ($addresses as $address) {
            $packed = @inet_pton($address);
            $key = $packed === false ? $address : $packed;
            if (!isset($unique[$key])) $unique[$key] = $address;
        }
        if (!$unique) return array('no_dns', array());

        return array('ok', array_values($unique));
    }

    /*
     * An address's class: public, private, loopback, never (never allowed), or invalid. It's checked on its packed form,
     * so every spelling of an address lands in the same class, and an IPv4-mapped address as the IPv4 address it carries.
     */
    public static function classify($address)
    {
        $packed = self::pack($address);
        if ($packed === null) return 'invalid';

        if (self::inAny($packed, self::LOOPBACK)) return 'loopback';
        if (self::inAny($packed, self::NEVER)) return 'never';
        if (self::inAny($packed, self::PRIVATE)) return 'private';
        // Outside global unicast (2000::/3), an IPv6 address that isn't private or loopback is never allowed
        if (strlen($packed) === 16 && !self::inRange($packed, inet_pton('2000::'), 3)) return 'never';

        return 'public';
    }

    public static function isPublicAddress($address)
    {
        return self::classify($address) === 'public';
    }

    // Whether an address is in $blocked_ranges
    public static function inBlockedRanges($address)
    {
        $packed = self::pack($address);
        if ($packed === null) return false;
        foreach (self::settings()['ranges'] as $range) {
            if (self::inRange($packed, $range[0], $range[1])) return true;
        }
        return false;
    }

    // An address's packed form (4 bytes for IPv4, an IPv4-mapped address unpacked to its 4 bytes, 16 for IPv6), or null
    public static function pack($address)
    {
        if (!is_string($address) || $address === '' || !preg_match('/^[\x21-\x7e]+\z/', $address) || strpos($address, '%') !== false) return null;
        $packed = @inet_pton(trim($address, '[]'));
        if ($packed === false) return null;
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") return substr($packed, 12);
        return $packed;
    }

    protected static function inAny($packed, array $ranges)
    {
        foreach ($ranges as $range) {
            list($network, $bits) = explode('/', $range);
            if (self::inRange($packed, inet_pton($network), (int) $bits)) return true;
        }
        return false;
    }

    protected static function inRange($packed, $network, $bits)
    {
        if (strlen($network) !== strlen($packed)) return false;
        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;
        if (substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) return false;
        if ($remainder === 0) return true;
        $mask = (0xff << (8 - $remainder)) & 0xff;
        return (ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    /*
     * The URL's own host and port, read from its text (the part between // and the next /, ?, or #, with any user
     * information and port split off), since parse_url() turns a control character in a host into _: array(scheme,
     * host, port, whether the port was in the URL), or null when it can't be read. The host keeps its brackets and any
     * trailing dot. A URL holding whitespace or a control character anywhere gives a host of '' (refused as bad_host).
     */
    public static function urlParts($url)
    {
        if (!is_string($url) || !preg_match('#^([a-z][a-z0-9+.-]*)://([^/?\#]*)#i', $url, $matches)) return null;
        $scheme = strtolower($matches[1]);
        $authority = $matches[2];
        if (preg_match('/[\x00-\x20\x7f]/', $url)) return array($scheme, '', 0, false);

        $at = strrpos($authority, '@');
        if ($at !== false) $authority = substr($authority, $at + 1);

        $port = 0;
        $has_port = false;
        if (preg_match('/^(\[[^\]]*\]|[^:]*)(?::([0-9]*))?$/', $authority, $parts)) {
            $host = $parts[1];
            if (isset($parts[2])) {
                $has_port = true;
                $port = ($parts[2] === '' || strlen($parts[2]) > 5) ? -1 : (int) $parts[2];
            }
        } else {
            return array($scheme, '', 0, false);
        }

        if (!$has_port) $port = $scheme === 'http' ? 80 : 443;
        return array($scheme, $host, $port, $has_port);
    }

    /*
     * $url with its host replaced by the checked destination's (its normalized form, in brackets for an IPv6 literal),
     * so the host cURL parses is the host in the pin. Anything else in the URL is kept as it is.
     */
    public static function rebuildUrl($url, OutboundDestination $destination)
    {
        return preg_replace_callback('#^([a-z][a-z0-9+.-]*://)((?:[^/?\#@]*@)?)(\[[^\]]*\]|[^:/?\#]*)#i', function ($matches) use ($destination) {
            return $matches[1] . $matches[2] . $destination->urlHost();
        }, $url, 1);
    }

    // Whether the installed libcurl is too old to pin several addresses in one CURLOPT_RESOLVE entry (7.59)
    public static function curlTooOld()
    {
        if (self::$test_curl_version !== null) return (int) self::$test_curl_version < self::MIN_CURL_VERSION;
        if (!function_exists('curl_version')) return true;
        $version = curl_version();
        return !is_array($version) || (int) ($version['version_number'] ?? 0) < self::MIN_CURL_VERSION;
    }

    // Whether PHP's stream_socket_client() can be used (SMTP over TLS needs it to keep the TLS name on a pinned address)
    public static function streamSocketsAvailable()
    {
        if (self::$test_stream_sockets !== null) return (bool) self::$test_stream_sockets;
        if (!function_exists('stream_socket_client')) return false;
        $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
        return !in_array('stream_socket_client', $disabled, true);
    }

    /*
     * Records a local failure that can't be known before a request (a guard option cURL refused, or a connected-address
     * abort), with the time and, for an option, its name, nothing else, in temp/outbound-guard.failed, so System
     * Information can show it. A process that can't write it writes the same cause to PHP's error log instead.
     */
    public static function recordLocalFailure($cause, $option = '')
    {
        $record = array('cause' => (string) $cause, 'option' => (string) $option, 'time' => time());
        $written = defined('DIR_TEMP') && @file_put_contents(DIR_TEMP . '/' . self::FAILURE_FILE, json_encode($record)) !== false;
        if (!$written) {
            error_log('DomainMOD: This server couldn\'t make a guarded request (' . $record['cause']
                . ($record['option'] !== '' ? ', ' . $record['option'] : '') . ')');
        }
    }

    // The last local failure recorded by recordLocalFailure(), as array('cause', 'option', 'time'), or null
    public static function lastLocalFailure()
    {
        if (!defined('DIR_TEMP')) return null;
        $file = DIR_TEMP . '/' . self::FAILURE_FILE;
        if (!is_readable($file)) return null;
        $record = json_decode((string) @file_get_contents($file), true);
        if (!is_array($record) || !isset($record['cause'], $record['time'])) return null;
        return array('cause' => (string) $record['cause'], 'option' => (string) ($record['option'] ?? ''), 'time' => (int) $record['time']);
    }

    /*
     * A port typed into a page, as its raw submitted text (before any integer cast, so 587.5 isn't read as 587): an int
     * from 1 to 65535 (digits only), or null when it isn't one. With $blank_is_25 (SMTP), blank or 0 means 25, as System
     * Settings stores and shows a blank port as 0 and PHPMailer then uses 25.
     */
    public static function portFromText($text, $blank_is_25 = false)
    {
        $text = is_scalar($text) ? (string) $text : '';
        if ($blank_is_25 && ($text === '' || $text === '0')) return 25;
        if (!preg_match('/^[0-9]{1,5}$/', $text)) return null;
        $port = (int) $text;
        return ($port >= 1 && $port <= 65535) ? $port : null;
    }

    /*
     * The checks a page runs on a host and port before it saves them (the Data Warehouse pages and System Settings),
     * before it starts its transaction, since a lookup can wait on DNS. Returns array('host' => the host to store (the
     * checked host in its normalized ASCII form, which the length limit applies to), 'host_error', 'port_error',
     * 'page_error', 'warning'), each message '' or translated. A name that doesn't resolve is saved with a warning (DNS
     * can fail for a while), except with private hosts blocked, where it gets the same field error as a refused one, so
     * the page never tells a customer which internal names the server's resolver knows. A cause on this server isn't
     * the field's fault, so it's a page error. A $port of null (one the page has already refused as invalid) checks the
     * host alone, so a refused address is still shown beside the port's error: it's checked on the rule's usual port,
     * or with private hosts blocked, on the port of an operator's exception for that host when there is one, and no port
     * error is given.
     */
    public static function saveCheck($host, $port, $rule, $max_length)
    {
        $result = array('host' => is_string($host) ? $host : '', 'host_error' => '', 'port_error' => '', 'page_error' => '',
            'warning' => '');
        $refused = _("This destination isn't allowed. Enter a different host name or IP address.");

        if ($port === null) $port = self::hostOnlyPort($host, $rule);
        $destination = self::check($host, $port, $rule);
        $result['host'] = $destination->host;

        if ($destination->isServerProblem()) {
            $result['page_error'] = sprintf(_("%s can't check destinations right now because of a problem on this server. See System Information, or PHP's error log, for the reason."), SOFTWARE_TITLE);
            return $result;
        }

        if ($destination->reason === 'bad_port') {
            $result['port_error'] = $rule === self::ADMIN_SMTP ? _('Use port 25, 465, 587, or 2525.')
                : ($rule === self::ADMIN_DW ? _('Use port 2087, 2086, or 443.')
                    : ($rule === self::ADMIN_PUBLISH ? _('Use port 22 for SFTP, or 21 or 990 for FTPS.') : _('Use port 443.')));
            // The host is checked on its own too, so a refused address shows beside the port's error
            $host_only = self::saveCheck($host, null, $rule, $max_length);
            $result['host_error'] = $host_only['host_error'];
            $result['page_error'] = $host_only['page_error'];
            return $result;
        }

        $unresolved = in_array($destination->reason, array('no_dns', 'timeout'), true);
        if (!$destination->allowed && !($unresolved && !self::blocksPrivate())) {
            $result['host_error'] = $refused;
            return $result;
        }

        if (strlen($destination->host) > $max_length) {
            // TRANSLATORS: %d is a number of characters
            $result['host_error'] = sprintf(ngettext('Enter a host name of at most %d character.', 'Enter a host name of at most %d characters.', $max_length),
                $max_length);
            return $result;
        }

        if ($unresolved) {
            $result['warning'] = sprintf(_("%s couldn't look up this host name. The setting was saved, but check the host name before it's used."), SOFTWARE_TITLE);
        }

        return $result;
    }

    // The port saveCheck() checks a host on when the page's own port isn't valid (see saveCheck()), and a page checks an
    // old-form SMTP entry on when the port it takes from the port field isn't valid
    public static function hostOnlyPort($host, $rule)
    {
        $settings = self::settings();
        $key = self::EXCEPTION_KEYS[$rule] ?? '';
        list($reason, $normalized) = self::normalizeHost($host, true);
        if ($settings['mode'] === 'block' && $key !== '' && $reason === '') {
            foreach (array_keys($settings['exceptions'][$key]) as $pair) {
                list($pair_host, $pair_port) = explode('|', $pair);
                if ($pair_host === $normalized) return (int) $pair_port;
            }
        }
        return self::BLOCK_PORTS[$rule][0] ?? 443;
    }

    /*
     * The reason to log for a refusal: for an ADMIN request with private hosts blocked, a name that doesn't resolve, a
     * refused address, and an address in $blocked_ranges are one category, so the Debug Log a customer's administrator
     * can read never tells them apart (which would show which internal names the server's resolver knows)
     */
    public static function logReason(OutboundDestination $destination)
    {
        if (self::isAdminRule($destination->rule) && self::blocksPrivate()
            && in_array($destination->reason, array('no_dns', 'not_allowed', 'blocked'), true)) {
            return 'not_allowed';
        }
        return $destination->reason;
    }

} //@formatter:on
