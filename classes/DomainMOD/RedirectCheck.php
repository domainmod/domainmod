<?php
/**
 * /classes/DomainMOD/RedirectCheck.php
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
 * Redirect checks (see the Domain Health plan): a domain set up as a redirect (domains.redirect_url, with
 * redirect_type) is checked by following its own site's redirects from http://<domain>/ and https://<domain>/, only
 * while they stay on the domain's own names (the domain and its www. name). The target itself, and any other host, is
 * never requested. The latest result, its details, the run of failures, and when it's next due are kept in one row per
 * domain (domain_redirect_check).
 *
 * Every request goes through OutboundGuard with the PUBLIC rule, pinned to the checked addresses (HttpClient), so a
 * domain whose site resolves to an address that isn't public is never contacted. Only a reduced "kept form" of any
 * address a site sends is stored or shown (see keptForm()), since a Location can carry a one-time token.
 *
 * The pure parts (the target's stored form, Location resolution, the kept form, the result order, and the state
 * changes) take plain values, so they're tested without a database or a network.
 */
class RedirectCheck
{
    // The database version that adds the table and the domains columns (see isAvailable())
    const AVAILABLE_FROM = '5.01.0';

    // The table, and the text its SQL always contains, so raw.php can tell a saved query that reads it
    const TABLE = 'domain_redirect_check';
    const TABLE_SQL = 'FROM domain_redirect_check AS';

    // The domain_redirect_check columns this version creates (see isAvailable() and the restore's clean-up)
    const TABLE_COLUMNS = array('domain_id', 'domain', 'config_revision', 'checked_time', 'last_attempt', 'next_due',
        'failures', 'last_failure_time', 'state', 'result', 'http_result', 'http_status', 'http_stopped_at', 'http_hops',
        'https_result', 'https_status', 'https_stopped_at', 'https_hops', 'last_ok_time', 'revision');

    // Each column's shape as tableSql() creates it: its type, whether it's nullable, and its default (null for none)
    const TABLE_SHAPES = array(
        'domain_id' => array('int unsigned', 'NO', null),
        'domain' => array('varchar(255)', 'NO', ''),
        'config_revision' => array('int unsigned', 'NO', '0'),
        'checked_time' => array('datetime', 'NO', '1970-01-01 00:00:00'),
        'last_attempt' => array('datetime', 'NO', '1970-01-01 00:00:00'),
        'next_due' => array('datetime', 'NO', '1970-01-01 00:00:00'),
        'failures' => array('smallint unsigned', 'NO', '0'),
        'last_failure_time' => array('datetime', 'NO', '1970-01-01 00:00:00'),
        'state' => array('varchar(10)', 'NO', ''),
        'result' => array('varchar(20)', 'NO', ''),
        'http_result' => array('varchar(20)', 'NO', ''),
        'http_status' => array('smallint unsigned', 'NO', '0'),
        'http_stopped_at' => array('varchar(2048)', 'NO', ''),
        'http_hops' => array('text', 'NO', null),
        'https_result' => array('varchar(20)', 'NO', ''),
        'https_status' => array('smallint unsigned', 'NO', '0'),
        'https_stopped_at' => array('varchar(2048)', 'NO', ''),
        'https_hops' => array('text', 'NO', null),
        'last_ok_time' => array('datetime', 'NO', '1970-01-01 00:00:00'),
        'revision' => array('int unsigned', 'NO', '0'));

    // Redirect Type: Any Redirect, Permanent (301 or 308), or Temporary (302, 303, or 307)
    const TYPE_ANY = 0;
    const TYPE_PERMANENT = 1;
    const TYPE_TEMPORARY = 2;
    const PERMANENT_STATUSES = array(301, 308);
    const TEMPORARY_STATUSES = array(302, 303, 307);

    // The longest stored address (the target, and each kept form), the most requests one start makes, and the largest
    // response header block read
    const MAX_URL = 2048;
    const MAX_REQUESTS = 5;
    const MAX_HEADER_BYTES = 16384;

    // The schedule: due once a day, and an hour after a failure (or a guard_error hold)
    const CHECK_HOURS = 24;
    const RECHECK_MINUTES = 60;

    // Each start's own time (and each request's), the connection's, and what a domain needs left before its starts
    const START_TIME = 10;
    const CONNECT_TIME = 5;
    const MIN_DOMAIN_TIME = 20; // both starts (HTTP and HTTPS)

    // The task's limits: what it needs left on its turn, its budgets, its batch, and the due domains a run reads
    const REDIRECT_NEEDS = 30;
    const REDIRECT_BUDGET = 60;
    const RUN_NOW_BUDGET = 30;
    const REDIRECT_BATCH = 20;
    const REDIRECT_CANDIDATES = 200;
    const PREVIOUS_TASK_TIME = 10; // seconds allowed for the task before it to finish (see fitsTimeLimit())

    // The longest a save waits for a domain's row lock (seconds), within the check's own deadline
    const LOCK_WAIT = 5;

    // Check Now's budget, and its per-session limits (the same as Refresh SSL Certificates')
    const CHECK_NOW_BUDGET = 30;
    const SAME_DOMAIN_GAP = SslRefresh::SAME_CERT_GAP;
    const ANY_DOMAIN_GAP = SslRefresh::ANY_CERT_GAP;

    // The shared lock every redirect check holds around one domain's lookups (its name gains a hash of DB_NAME)
    const RUN_LOCK = 'domainmod_redirect_run_';

    // The two starts
    const STARTS = array('http', 'https');

    // Every start's result code. downgrade is a bad_location with its own hint (an HTTPS to HTTP hop with details).
    const RESULT_CODES = array('ok', 'wrong_type', 'wrong_target', 'no_redirect', 'too_many', 'bad_location', 'downgrade',
        'bad_response', 'cert_error', 'no_dns', 'not_public', 'blocked', 'no_connect', 'timeout', 'local_error', 'guard_error');
    // The codes tried again without counting, and the one also held for RECHECK_MINUTES
    const RETRY_CODES = array('timeout', 'local_error', 'guard_error');
    const HOLD_CODE = 'guard_error';

    // The states a saved row holds ('' before a first saved result)
    const STATES = array('ok', 'warning', 'problem');

    const UNSET_TIME = '1970-01-01 00:00:00';

    // The task's name and description, as stored in scheduler (Scheduler::taskText() translates them)
    const TASK_NAME = 'Check Redirects';
    const TASK_DESCRIPTION = 'Checks that each domain set up as a redirect still redirects to its expected address, a few domains at a time.';
    const TASK_SLUG = 'redirect-check';

    // The markers a kept form uses (in English, as stored: displayKept() translates them when it's shown)
    const PATH_HIDDEN = '(path not shown)';
    const QUERY_HIDDEN = '(query string not shown)';

    // The cURL errors the check handles and logs itself (a stopped transfer, and the site failures it expects)
    const HANDLED_CURL_ERRORS = array(1, 6, 7, 8, 16, 18, 23, 28, 35, 51, 52, 55, 56, 58, 59, 60, 77, 83, 90, 91, 92);
    // 77 (this server couldn't load its own CA file) isn't the site's certificate: it's a local_error, tried again
    const CERT_CURL_ERRORS = array(35, 51, 58, 59, 60, 83, 90, 91);
    const CONNECT_CURL_ERRORS = array(6, 7, 52, 55, 56);
    // A reply that isn't readable HTTP (1 for HTTP/0.9, which cURL refuses, 8 for a reply it can't read, and 16 and 92
    // for broken HTTP/2): the site's answer, counted as bad_response
    const BAD_RESPONSE_CURL_ERRORS = array(1, 8, 16, 92);

    // Whether the table and columns are there, by connection, worked out once per request (see isAvailable())
    protected static $available = array();

    /*
     * Test-only hooks, null outside tests:
     * - $test_request: a callable($url, OutboundDestination $destination) standing in for one request, returning
     *   array('code' => 'ok' or a failure code, 'status' => the final status, 'locations' => the final block's Location
     *   values)
     * - $test_clock: a callable returning the current time (as microtime(true) does)
     * - $test_destination: a callable(OutboundDestination $checked) returning array(OutboundDestination, local port) to
     *   connect to in its place (the local test server), after the real PUBLIC check has run
     * - $test_time_limit: the value used in place of max_execution_time
     * - $test_ca_file: a CA file trusted for the request (the local test server's HTTPS mode)
     */
    public static $test_request = null;
    public static $test_clock = null;
    public static $test_destination = null;
    public static $test_time_limit = null;
    public static $test_ca_file = null;

    public $pdo;
    public $log;

    // The last run's notes for Run Now
    protected $lock_busy = false;
    protected $switched_off = false;
    protected $too_short = false;
    protected $conflict = false;
    protected $guard_logged = false;
    // Whether the switch was found off partway through the current domain's check (see checkDomain())
    protected $switch_stopped = false;

    public function __construct($pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->cnxx;
        $this->log = new Log('class.redirectcheck');
    }

    /*
     * Whether the database has redirect checks: health is available (version AVAILABLE_FROM or later and the new
     * columns in their expected shapes, see DomainHealth::isAvailable()), and domain_redirect_check has every column as
     * tableSql() creates it (type, length, nullability, and default), its primary key on domain_id, the InnoDB engine,
     * and no other column an insert would fail on. Worked out once per request for each connection, and false if it
     * can't be read. Until it's true, nothing reads or writes the table, and no site is contacted.
     */
    public static function isAvailable($pdo = null, $strict = false)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }
        if (!is_object($pdo)) return false;

        $key = spl_object_id($pdo);
        if (isset(self::$available[$key])) return self::$available[$key];

        // Only an answer the queries gave is kept: a query that fails answers false without keeping it, or, with $strict
        // (the Task Scheduler's checks, see RedirectCheckTask), throws
        try {
            $available = DomainHealth::isAvailable($pdo, true)
                && DomainHealth::shapeProblems($pdo, array(self::TABLE => self::TABLE_SHAPES)) === array()
                && DomainHealth::tableIsSound($pdo, self::TABLE, 'domain_id', array_keys(self::TABLE_SHAPES));
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }

        return self::$available[$key] = $available;
    }

    // Forgets what isAvailable() worked out (after the database update or a restore, and for tests)
    public static function resetAvailable()
    {
        self::$available = array();
    }

    // The table, as install/go.php, the database update, and the restore's clean-up create it
    public static function tableSql()
    {
        return "
        CREATE TABLE IF NOT EXISTS `domain_redirect_check` (
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `domain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `config_revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `checked_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_attempt` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `next_due` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `failures` SMALLINT(5) UNSIGNED NOT NULL DEFAULT '0',
            `last_failure_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `state` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `result` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `http_result` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `http_status` SMALLINT(5) UNSIGNED NOT NULL DEFAULT '0',
            `http_stopped_at` VARCHAR(2048) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `http_hops` TEXT CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `https_result` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `https_status` SMALLINT(5) UNSIGNED NOT NULL DEFAULT '0',
            `https_stopped_at` VARCHAR(2048) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `https_hops` TEXT CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `last_ok_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY  (`domain_id`),
            KEY `next_due` (`next_due`),
            KEY `state` (`state`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
    }

    /*
     * ===== The target (Redirects To) =====
     */

    /*
     * A typed Redirects To value in its stored form: array(error, stored). error is '' when it can be saved, or one of
     * scheme (not http or https, or a bare host with a path, port, or query), host (a host Domain::normalize() doesn't
     * accept), credentials (a user name or password), fragment, spaces (spaces or control characters), or too_long (over
     * MAX_URL in its stored form). An empty value is array('', ''): no redirect.
     *
     * A full address (scheme://host...) is stored with its scheme and host lowercased, the host in its ASCII form, a
     * default port dropped, an empty path stored as /, and every non-ASCII character (or one a URL can't hold as it is)
     * in the path or query percent-encoded, with existing percent-escapes kept. A bare host is stored as its ASCII form
     * alone. Nothing the user typed is removed: an address that can't be stored this way is refused.
     */
    public static function normalizeTarget($input)
    {
        if (!is_string($input)) return array('host', '');
        $input = trim($input, " \t\n\r");
        if ($input === '') return array('', '');
        if (!mb_check_encoding($input, 'UTF-8')) return array('host', '');
        if (preg_match('/[\x00-\x20\x7f]/', $input) || preg_match('/[\x{0080}-\x{00a0}\x{2028}\x{2029}]/u', $input)) {
            return array('spaces', '');
        }
        if (strpos($input, '#') !== false) return array('fragment', '');

        if (strpos($input, '://') === false) {
            // A bare host: nothing but the name
            if (strpos($input, '@') !== false) return array('credentials', '');
            if (preg_match('#[/?:\\\\]#', $input)) return array('scheme', '');
            $host = self::asciiHost($input);
            if ($host === '') return array('host', '');
            return strlen($host) > self::MAX_URL ? array('too_long', '') : array('', $host);
        }

        $url = self::normalizeAbsolute($input, true);
        if (!is_array($url)) return array($url, '');
        $stored = self::buildUrl($url);
        return strlen($stored) > self::MAX_URL ? array('too_long', '') : array('', $stored);
    }

    // A host's stored ASCII form (Domain::normalize(), then its punycode), lowercased with no trailing dot, or '' when
    // it isn't a valid name
    public static function asciiHost($host)
    {
        $host = rtrim((string) $host, '.');
        $normalized = Domain::normalize($host);
        if ($normalized === '' || strpos($normalized, '.') === false) return '';
        return strtolower(Domain::toAscii($normalized));
    }

    /*
     * An absolute http or https address split and put into the stored form: array('scheme', 'host', 'port' (0 for the
     * default), 'path', 'query' (null for none)). Anything else returns the reason as a string, as normalizeTarget()
     * names them ('scheme' for an address it can't split).
     */
    public static function normalizeAbsolute($url, $typed = false)
    {
        if (!preg_match('#^([A-Za-z][A-Za-z0-9+.-]*)://([^/?\#]*)([^?\#]*)(\?[^\#]*)?$#', (string) $url, $parts)) {
            return 'scheme';
        }
        $scheme = strtolower($parts[1]);
        if ($scheme !== 'http' && $scheme !== 'https') return 'scheme';

        $authority = $parts[2];
        if (strpos($authority, '@') !== false) return 'credentials';
        $port = 0;
        if (preg_match('/^([^:\[\]]*):([0-9]*)$/', $authority, $port_parts)) {
            $authority = $port_parts[1];
            if ($port_parts[2] !== '') {
                if (strlen($port_parts[2]) > 5) return 'host';
                $port = (int) $port_parts[2];
                if ($port < 1 || $port > 65535) return 'host';
            }
        }
        $host = self::asciiHost($authority);
        if ($host === '') return 'host';
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) $port = 0;

        $path = self::encodePart($parts[3]);
        if ($path === '') $path = '/';
        $query = isset($parts[4]) && $parts[4] !== '' ? self::encodePart(substr($parts[4], 1)) : null;

        return array('scheme' => $scheme, 'host' => $host, 'port' => $port, 'path' => $path, 'query' => $query);
    }

    /*
     * A path or query in its stored ASCII form (RFC 3986): each byte outside the characters a URL may hold as they are
     * (letters, digits, and -._~!$&'()*+,;=:@/?) is percent-encoded, including every byte of a non-ASCII character. An
     * existing percent-escape is kept exactly as it is (a site may check its own address byte for byte), and a % that
     * doesn't start one is encoded as %25. Comparisons ignore the escapes' case (see matchesTarget()).
     */
    public static function encodePart($text)
    {
        $text = (string) $text;
        $out = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '%' && $i + 2 < $length + 1 && preg_match('/^[0-9A-Fa-f]{2}$/', substr($text, $i + 1, 2))) {
                $out .= '%' . substr($text, $i + 1, 2);
                $i += 2;
            } elseif (preg_match("#^[A-Za-z0-9\\-._~!$&'()*+,;=:@/?]$#", $char)) {
                $out .= $char;
            } else {
                $out .= '%' . strtoupper(bin2hex($char));
            }
        }
        return $out;
    }

    // An address from normalizeAbsolute()'s parts
    public static function buildUrl(array $url)
    {
        return $url['scheme'] . '://' . $url['host'] . ($url['port'] ? ':' . $url['port'] : '') . $url['path']
            . ($url['query'] !== null ? '?' . $url['query'] : '');
    }

    // Whether a stored target is a bare host (any address on it matches)
    public static function isBareHost($stored)
    {
        return (string) $stored !== '' && strpos((string) $stored, '://') === false;
    }

    // A stored target or kept address as it's shown: its host in Unicode, the rest as stored (escape it when it's shown)
    public static function displayUrl($stored)
    {
        $stored = (string) $stored;
        if ($stored === '') return '';
        if (self::isBareHost($stored)) return self::unicodeHost($stored);
        if (!preg_match('#^(https?://)([^/:?\s]+)(.*)$#s', $stored, $parts)) return $stored;
        return $parts[1] . self::unicodeHost($parts[2]) . $parts[3];
    }

    // An ASCII host in Unicode, or as it is when it can't be converted
    public static function unicodeHost($host)
    {
        $unicode = Domain::normalize((string) $host);
        return $unicode !== '' ? $unicode : (string) $host;
    }

    // Whether a stored target points at the domain itself or its www. name (a domain can't redirect to itself)
    public static function pointsAtItself($stored, $domain)
    {
        $stored = (string) $stored;
        if ($stored === '') return false;
        $ascii = self::asciiHost($domain);
        if ($ascii === '') return false;
        if (self::isBareHost($stored)) {
            $host = $stored;
        } else {
            $parts = self::normalizeAbsolute($stored);
            $host = is_array($parts) ? $parts['host'] : '';
        }
        return $host === $ascii || $host === 'www.' . $ascii;
    }

    // Redirect Type from a posted value: 0, 1, or 2 (anything else is Any Redirect)
    public static function postedType($value)
    {
        $type = is_scalar($value) ? (int) $value : 0;
        return in_array($type, array(self::TYPE_ANY, self::TYPE_PERMANENT, self::TYPE_TEMPORARY), true) ? $type : self::TYPE_ANY;
    }

    // The Redirect Type menu's choices
    public static function typeChoices()
    {
        return array(self::TYPE_ANY => _('Any Redirect'), self::TYPE_PERMANENT => _('Permanent (301 or 308)'),
            self::TYPE_TEMPORARY => _('Temporary (302, 303, or 307)'));
    }

    // The message for a target error from normalizeTarget(), or for one that points at the domain itself ('self')
    public static function targetErrorMessage($error)
    {
        switch ($error) {
            case 'scheme': return _('Enter a full address that starts with http:// or https://, or a host name on its own, such as example.net.');
            case 'host': return _("The host name in this address isn't valid.");
            case 'credentials': return _("The address can't contain a username or password.");
            case 'fragment': return _("The address can't contain a # fragment.");
            case 'spaces': return _("The address can't contain spaces or control characters.");
            // TRANSLATORS: %s is a number of characters
            case 'too_long': return sprintf(ngettext('The address is longer than %s character.', 'The address is longer than %s characters.', self::MAX_URL),
                number_format(self::MAX_URL));
            case 'self': return _("A domain can't redirect to itself or its www. name.");
            case 'empty': return _('Enter the address this domain redirects to.');
            default: return _("This address can't be saved.");
        }
    }

    // The hidden field a form drawn with the Redirect section posts (see editFields()), as DomainHostingLinks::MARKER
    const MARKER = 'new_redirect_marker';

    /*
     * The Redirect section's editable part, for Add Domain and Edit Domain (its formSection()'s body): the switch,
     * Redirects To (shown with its host in Unicode), Redirect Type, the marker, and the stored values the form was drawn
     * with. $after is added at the end (Edit Domain's result part and Check Now button). js/redirect-section.js hides
     * the two fields while the switch is off.
     */
    public static function editFields(Form $form, $on, $url, $type, $drawn_url, $drawn_type, $after = '')
    {
        $html = '<div class="domainmod-span-all" data-domainmod-redirect-section>';
        $html .= $form->showSwitch(_('This domain redirects to another address'), '', 'new_redirect_on', $on ? '1' : '0',
            '<div class="mb-3" data-domainmod-redirect-toggle>', '</div>');
        $html .= '<div data-domainmod-redirect-fields>';
        $html .= $form->showInputText('new_redirect_url', _('Redirects To'),
            htmlspecialchars(_('Enter a full address, such as https://www.example.net/landing, to match it exactly, or a host name on its own, such as example.net, to match any address on that host.'), ENT_QUOTES, 'UTF-8'),
            (string) $url, (string) self::MAX_URL, '', '', '', '', '', 'ltr');
        $html .= $form->showDropdownTop('new_redirect_type', _('Redirect Type'), '', '', '');
        foreach (self::typeChoices() as $value => $label) {
            $html .= $form->showDropdownOption((string) $value, $label, (string) (int) $type);
        }
        $html .= $form->showDropdownBottom('');
        $html .= '</div>';
        $html .= $form->showInputHidden('new_redirect_drawn_url', (string) $drawn_url);
        $html .= $form->showInputHidden('new_redirect_drawn_type', (string) (int) $drawn_type);
        $html .= $form->showInputHidden(self::MARKER, '1');
        $html .= $after;
        return $html . '</div>';
    }

    /*
     * The redirect settings a Save posts, checked: array(error, stored url, type). A switch that's off saves no redirect
     * (url '', type Any Redirect), and one that's on needs an address. The error is '' or a targetErrorMessage() code.
     */
    public static function postedSettings(array $post, $domain)
    {
        if ((int) ($post['new_redirect_on'] ?? 0) !== 1) return array('', '', self::TYPE_ANY);
        list($error, $stored) = self::normalizeTarget($post['new_redirect_url'] ?? '');
        if ($error === '' && $stored === '') $error = 'empty';
        if ($error === '' && self::pointsAtItself($stored, $domain)) $error = 'self';
        return array($error, $error === '' ? $stored : '', self::postedType($post['new_redirect_type'] ?? null));
    }

    /*
     * ===== Following a site's redirects =====
     */

    /*
     * A Location value resolved against the address it came from (RFC 3986, section 5), in the stored form: the
     * normalizeAbsolute() parts, or null when it can't be read (missing, holding control characters or spaces, not http
     * or https, a user name or password, a host that isn't valid, or over MAX_URL in its stored form). A fragment is
     * dropped, since a browser never sends it. Nothing is trimmed or changed to make it fit.
     */
    public static function resolveLocation($base, $location)
    {
        if (!is_string($location) || $location === '' || strlen($location) > self::MAX_URL * 4) return null;
        if (preg_match('/[\x00-\x20\x7f]/', $location)) return null;
        if (!mb_check_encoding($location, 'UTF-8')) return null;
        $hash = strpos($location, '#');
        if ($hash !== false) $location = substr($location, 0, $hash);
        if ($location === '') return null;

        $base_parts = is_array($base) ? $base : self::normalizeAbsolute((string) $base);
        if (!is_array($base_parts)) return null;
        $origin = $base_parts['scheme'] . '://' . $base_parts['host'] . ($base_parts['port'] ? ':' . $base_parts['port'] : '');

        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $location)) {
            $target = $location;
        } elseif (substr($location, 0, 2) === '//') {
            $target = $base_parts['scheme'] . ':' . $location;
        } elseif ($location[0] === '/') {
            list($path, $query) = self::splitQuery($location);
            $target = $origin . self::removeDotSegments($path) . ($query !== null ? '?' . $query : '');
        } elseif ($location[0] === '?') {
            $target = $origin . $base_parts['path'] . $location;
        } else {
            list($relative, $query) = self::splitQuery($location);
            $directory = substr($base_parts['path'], 0, (int) strrpos($base_parts['path'], '/') + 1);
            $target = $origin . self::removeDotSegments($directory . $relative) . ($query !== null ? '?' . $query : '');
        }

        $parts = self::normalizeAbsolute($target);
        if (!is_array($parts)) return null;
        $parts['path'] = self::removeDotSegments($parts['path']);
        if (strlen(self::buildUrl($parts)) > self::MAX_URL) return null;
        return $parts;
    }

    // A reference split at its first ?, as array(path, query or null)
    protected static function splitQuery($reference)
    {
        $at = strpos($reference, '?');
        return $at === false ? array($reference, null) : array(substr($reference, 0, $at), substr($reference, $at + 1));
    }

    // RFC 3986's remove_dot_segments, on a path ('/' for an empty result)
    public static function removeDotSegments($path)
    {
        $input = (string) $path;
        $output = '';
        while ($input !== '') {
            if (strpos($input, '../') === 0) {
                $input = substr($input, 3);
            } elseif (strpos($input, './') === 0) {
                $input = substr($input, 2);
            } elseif (strpos($input, '/./') === 0) {
                $input = substr($input, 2);
            } elseif ($input === '/.') {
                $input = '/';
            } elseif (strpos($input, '/../') === 0 || $input === '/..') {
                $input = $input === '/..' ? '/' : substr($input, 3);
                $at = strrpos($output, '/');
                $output = $at === false ? '' : substr($output, 0, $at);
            } elseif ($input === '.' || $input === '..') {
                $input = '';
            } else {
                $next = strpos($input, '/', $input[0] === '/' ? 1 : 0);
                if ($next === false) $next = strlen($input);
                $output .= substr($input, 0, $next);
                $input = substr($input, $next);
            }
        }
        return $output === '' ? '/' : $output;
    }

    /*
     * Whether an address (resolveLocation()'s parts, with its dot segments removed) matches a stored target: for a full
     * address, exactly, once the target's own dot segments are removed the same way (the stored form keeps them as typed),
     * and for a bare host, any address on that host over HTTP or HTTPS
     */
    public static function matchesTarget(array $url, $target)
    {
        $target = (string) $target;
        if ($target === '') return false;
        if (self::isBareHost($target)) return $url['host'] === $target;
        if (self::buildUrl($url) === $target) return true;
        $parts = self::normalizeAbsolute($target);
        if (!is_array($parts)) return false;
        $parts['path'] = self::removeDotSegments($parts['path']);
        return self::escapesUppercased(self::buildUrl($parts)) === self::escapesUppercased(self::buildUrl($url));
    }

    // An address with its percent-escapes' hex digits uppercased, for comparing (RFC 3986 treats %2f and %2F alike)
    protected static function escapesUppercased($url)
    {
        return (string) preg_replace_callback('/%[0-9A-Fa-f]{2}/', function ($match) {
            return strtoupper($match[0]);
        }, (string) $url);
    }

    // Whether an address stays on the domain's own names (the domain and its www. name, over HTTP or HTTPS, on the
    // default ports), given the domain's ASCII form
    public static function isOwnName(array $url, $ascii_domain)
    {
        return (int) $url['port'] === 0 && ($url['host'] === $ascii_domain || $url['host'] === 'www.' . $ascii_domain);
    }

    /*
     * What's kept of an address a site sent (the only form ever stored or shown): one that matches a full-address target
     * is kept as the target has it, one that matches a bare-host target as its scheme and host alone, and any other as
     * its scheme, host, and port, with its path when that's /, "(path not shown)" for any other path, and "(query string
     * not shown)" when it had one. A kept form over MAX_URL has its path replaced with "(path not shown)".
     */
    public static function keptForm(array $url, $target)
    {
        $origin = $url['scheme'] . '://' . $url['host'] . ($url['port'] ? ':' . $url['port'] : '');
        if (self::matchesTarget($url, $target)) return self::isBareHost($target) ? $origin : (string) $target;

        $path_hidden = '/' . self::PATH_HIDDEN;
        $kept = $origin . ($url['path'] === '/' ? '/' : $path_hidden) . ($url['query'] !== null ? ' ' . self::QUERY_HIDDEN : '');
        if (strlen($kept) > self::MAX_URL) $kept = $origin . $path_hidden;
        return $kept;
    }

    // A kept form as it's shown, with its markers translated (the path's set off from the address by a space, so it
    // doesn't read as part of it) and its host in Unicode (escape it when it's shown)
    public static function displayKept($kept)
    {
        return str_replace(array('/' . self::PATH_HIDDEN, self::QUERY_HIDDEN), array('/ ' . _('(path not shown)'), _('(query string not shown)')),
            self::displayUrl($kept));
    }

    // Whether a status is one of the five redirects
    public static function isRedirectStatus($status)
    {
        return in_array((int) $status, array(301, 302, 303, 307, 308), true);
    }

    // Whether a redirect status is the kind Redirect Type asks for
    public static function typeMatches($status, $type)
    {
        if ((int) $type === self::TYPE_PERMANENT) return in_array((int) $status, self::PERMANENT_STATUSES, true);
        if ((int) $type === self::TYPE_TEMPORARY) return in_array((int) $status, self::TEMPORARY_STATUSES, true);
        return true;
    }

    // The current time, from the test clock when one is set
    public function now()
    {
        return self::$test_clock !== null ? (float) call_user_func(self::$test_clock) : microtime(true);
    }

    // An empty start outcome with a result code
    protected static function startOutcome($result)
    {
        return array('result' => (string) $result, 'status' => 0, 'stopped_at' => '', 'hops' => array());
    }

    /*
     * Follows one start ('http' or 'https') of a domain (its ASCII form) toward a stored target, with $type the
     * Redirect Type, until $deadline (an absolute time). Returns array('result' => code, 'status' => the status of the
     * request it ended on (0 when that request had no answer), 'stopped_at' => the kept form of the address it stopped at ('' for none), 'hops' => a list of
     * array(kept address, status) for each request answered with a redirect). Each request is checked and pinned
     * through OutboundGuard first, and its addresses paced.
     */
    public function followStart($scheme, $ascii_domain, $target, $type, $deadline)
    {
        $outcome = self::startOutcome('');
        $url = array('scheme' => $scheme, 'host' => $ascii_domain, 'port' => 0, 'path' => '/', 'query' => null);

        for ($request = 1; $request <= self::MAX_REQUESTS; $request++) {

            // A request that ends without an answer has no status of its own (an earlier hop's is in the trace)
            $outcome['status'] = 0;
            $port = $url['scheme'] === 'https' ? 443 : 80;
            $destination = OutboundGuard::check($url['host'], $port, OutboundGuard::PUBLIC, $deadline, array($this, 'now'));
            if (!$destination->allowed) {
                $outcome['result'] = self::refusalCode($destination);
                if ($outcome['result'] === 'guard_error') $this->logGuardError($destination);
                return $outcome;
            }
            if (!SslLookup::paceAddresses($destination->addresses, $deadline, array($this, 'now'))) {
                $outcome['result'] = 'timeout';
                return $outcome;
            }

            // The switch, read again just before every request (after its DNS and pacing), stops the check
            if (!$this->switchedOn()) {
                $this->switch_stopped = true;
                $outcome['result'] = 'timeout';
                return $outcome;
            }

            $request_url = $url;
            $request_url['host'] = $destination->urlHost();
            $response = $this->request(self::buildUrl($request_url), $destination);
            if ($response['code'] !== 'ok') {
                $outcome['result'] = $response['code'];
                if ($response['code'] === 'guard_error') $this->log->warning("Check Redirects couldn't make a guarded request on this server");
                return $outcome;
            }

            $status = (int) $response['status'];
            $outcome['status'] = $status;
            if (!self::isRedirectStatus($status)) {
                $outcome['result'] = 'no_redirect';
                return $outcome;
            }
            $outcome['hops'][] = array(self::keptForm($url, $target), $status);

            $locations = (array) $response['locations'];
            $next = count($locations) === 1 ? self::resolveLocation($url, $locations[0]) : null;
            if ($next === null) {
                $outcome['result'] = 'bad_location';
                return $outcome;
            }
            $outcome['stopped_at'] = self::keptForm($next, $target);

            if (self::matchesTarget($next, $target)) {
                $outcome['result'] = self::typeMatches($status, $type) ? 'ok' : 'wrong_type';
                return $outcome;
            }
            if (!self::isOwnName($next, $ascii_domain)) {
                $outcome['result'] = 'wrong_target';
                return $outcome;
            }
            // No downgrade with details: an HTTPS to HTTP hop is only followed to / with no query string
            if ($url['scheme'] === 'https' && $next['scheme'] === 'http' && ($next['path'] !== '/' || $next['query'] !== null)) {
                $outcome['result'] = 'downgrade';
                return $outcome;
            }
            $url = $next;

        }

        $outcome['result'] = 'too_many';
        return $outcome;
    }

    // A refused destination's result code (as SslLookup::resolve() maps them)
    public static function refusalCode(OutboundDestination $destination)
    {
        if ($destination->isServerProblem()) return 'guard_error';
        switch ($destination->reason) {
            case 'blocked': return 'blocked';
            case 'no_dns':
            case 'bad_host': return 'no_dns';
            case 'timeout': return 'timeout';
        }
        return 'not_public';
    }

    // A guard_error is logged once per run, as a warning, since every domain after it would hit the same cause
    protected function logGuardError(OutboundDestination $destination)
    {
        if ($this->guard_logged) return;
        $this->guard_logged = true;
        $this->log->warning("Check Redirects couldn't check an address on this server", array('Cause' => $destination->reason
            . ($destination->detail !== '' ? ' (' . $destination->detail . ')' : '')));
    }

    /*
     * One GET request, pinned to the checked destination: array('code', 'status', 'locations'). code is ok once the
     * final response's headers are in (the body is never read: the transfer stops at its first byte), or bad_response
     * (headers over MAX_HEADER_BYTES, or none), cert_error, no_connect, timeout, local_error, or guard_error (a refusal
     * recorded on the handle).
     */
    protected function request($url, OutboundDestination $destination)
    {
        if (self::$test_request !== null) {
            $answer = (array) call_user_func(self::$test_request, $url, $destination);
            return array('code' => (string) ($answer['code'] ?? 'ok'), 'status' => (int) ($answer['status'] ?? 0),
                'locations' => array_values((array) ($answer['locations'] ?? array())));
        }

        $connect_to = null;
        if (self::$test_destination !== null) {
            list($destination, $local_port) = call_user_func(self::$test_destination, $destination);
            $connect_to = $destination->host . ':' . $destination->port . ':127.0.0.1:' . (int) $local_port;
        }

        $handle = HttpClient::init($url, self::CONNECT_TIME, self::START_TIME, true, true, OutboundGuard::PUBLIC, $destination);
        $headers = array('bytes' => 0, 'aborted' => false, 'status' => 0, 'locations' => array(), 'complete' => false);
        curl_setopt($handle, CURLOPT_HTTPGET, true);
        curl_setopt($handle, CURLOPT_USERAGENT, 'DomainMOD/' . (defined('SOFTWARE_VERSION') ? SOFTWARE_VERSION : ''));
        curl_setopt($handle, CURLOPT_ENCODING, 'identity');
        // The body is never read, so it's never decoded either: a body a site encoded badly can't fail a good redirect
        curl_setopt($handle, CURLOPT_HTTP_CONTENT_DECODING, false);
        if ($connect_to !== null) curl_setopt($handle, CURLOPT_CONNECT_TO, array($connect_to));
        if (self::$test_ca_file !== null) curl_setopt($handle, CURLOPT_CAINFO, self::$test_ca_file);
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, function ($curl, $line) use (&$headers) {
            $headers['bytes'] += strlen($line);
            if ($headers['bytes'] > self::MAX_HEADER_BYTES) {
                $headers['aborted'] = true;
                return 0;
            }
            $trimmed = rtrim($line, "\r\n");
            if (preg_match('#^HTTP/[0-9.]+\s+([0-9]{3})#', $trimmed, $match)) {
                // A new header block (an interim 1xx response's block is replaced by the next one)
                $headers['status'] = (int) $match[1];
                $headers['locations'] = array();
                $headers['complete'] = false;
            } elseif ($trimmed === '') {
                if ($headers['status'] >= 200) $headers['complete'] = true;
            } elseif (!$headers['complete'] && preg_match('/^location\s*:(.*)$/i', $trimmed, $match)) {
                $headers['locations'][] = trim($match[1], " \t");
            }
            return strlen($line);
        });
        // The body is never read: the transfer stops at its first byte, which counts as success once the headers are in
        curl_setopt($handle, CURLOPT_WRITEFUNCTION, function ($curl, $data) {
            return 0;
        });

        $answer = HttpClient::exec($handle, 'Redirect check', self::HANDLED_CURL_ERRORS);

        if (HttpClient::refusal($handle) !== null) return array('code' => 'guard_error', 'status' => 0, 'locations' => array());
        if ($answer === false && !HttpClient::lastWasSent()) return array('code' => 'timeout', 'status' => 0, 'locations' => array());

        $errno = $answer === false ? curl_errno($handle) : 0;
        if ($headers['aborted']) {
            $this->log->notice('A redirect check stopped at response headers over 16 KB', array('Host' => $destination->host));
            return array('code' => 'bad_response', 'status' => 0, 'locations' => array());
        }
        // Once the final response's complete headers are in, the site has answered, whatever happens to the body after
        // them (a stall, a close before the body it announced, or a broken chunk)
        if ($headers['complete']) {
            return array('code' => 'ok', 'status' => $headers['status'], 'locations' => $headers['locations']);
        }

        if ($errno === 28) {
            $code = 'timeout';
        } elseif (in_array($errno, self::CERT_CURL_ERRORS, true)) {
            $code = 'cert_error';
        } elseif (in_array($errno, self::CONNECT_CURL_ERRORS, true)) {
            $code = 'no_connect';
        } elseif (in_array($errno, self::BAD_RESPONSE_CURL_ERRORS, true) || $errno === 0 || $errno === 23) {
            $code = 'bad_response';
        } else {
            $code = 'local_error';
        }
        if (in_array($errno, self::HANDLED_CURL_ERRORS, true)) {
            $this->log->notice('A redirect check request failed', array('Host' => $destination->host, 'Result' => $code));
        }
        return array('code' => $code, 'status' => 0, 'locations' => array());
    }

    /*
     * The domain's result from its two starts (followStart() outcomes keyed by 'http' and 'https'), with the first rule
     * that applies: a counted failure on either start (the HTTP start's first when both failed), then a retry code on
     * either (guard_error first, so the longer wait applies), then wrong_type on either, otherwise ok. A start skipped
     * for lack of time ($skipped) makes the whole check a timeout, so nothing from a half-finished check is saved. A
     * downgrade counts as bad_location.
     */
    public static function combine(array $starts, $skipped = false)
    {
        if ($skipped) return 'timeout';
        $results = array();
        foreach (self::STARTS as $scheme) {
            if (isset($starts[$scheme])) $results[] = (string) $starts[$scheme]['result'];
        }
        foreach ($results as $result) {
            if (self::isCountedFailure($result)) return $result === 'downgrade' ? 'bad_location' : $result;
        }
        if (in_array(self::HOLD_CODE, $results, true)) return self::HOLD_CODE;
        foreach ($results as $result) {
            if (in_array($result, self::RETRY_CODES, true)) return $result;
        }
        if (in_array('wrong_type', $results, true)) return 'wrong_type';
        return 'ok';
    }

    // Whether a result counts as a failure (anything but ok, wrong_type, and the retry codes)
    public static function isCountedFailure($result)
    {
        return !in_array((string) $result, array_merge(array('ok', 'wrong_type'), self::RETRY_CODES), true);
    }

    /*
     * ===== States and the schedule =====
     */

    // A stored time from a timestamp
    public static function stamp($time)
    {
        return gmdate('Y-m-d H:i:s', (int) $time);
    }

    // A stored time as a timestamp (0 for the unset time)
    public static function seconds($stamp)
    {
        if (Time::isUnset($stamp)) return 0;
        $time = strtotime((string) $stamp . ' UTC');
        return $time === false ? 0 : $time;
    }

    // A fresh row for a domain's current name and settings, with nothing found yet
    public static function emptyRow($domain, $config_revision)
    {
        return array('domain' => (string) $domain, 'config_revision' => (int) $config_revision, 'checked_time' => self::UNSET_TIME,
            'last_attempt' => self::UNSET_TIME, 'next_due' => self::UNSET_TIME, 'failures' => 0,
            'last_failure_time' => self::UNSET_TIME, 'state' => '', 'result' => '', 'http_result' => '', 'http_status' => 0,
            'http_stopped_at' => '', 'http_hops' => '', 'https_result' => '', 'https_status' => 0, 'https_stopped_at' => '',
            'https_hops' => '', 'last_ok_time' => self::UNSET_TIME, 'revision' => 0);
    }

    /*
     * The revision a saved check gives its row: 1 for a new row, otherwise one more than the stored row's, back to 0 after
     * the column's largest value. Compared without an int cast or a % 4294967296, which fail on 32-bit PHP.
     */
    public static function nextRevision($row)
    {
        if ($row === null) return 1;
        return $row['revision'] >= 4294967295 ? 0 : $row['revision'] + 1;
    }

    // Whether a stored row belongs to the domain's current name and settings (any other counts as no row)
    public static function rowIsCurrent($row, $domain, $redirect_revision)
    {
        return is_array($row) && (string) $row['domain'] === (string) $domain
            && (int) $row['config_revision'] === (int) $redirect_revision;
    }

    /*
     * The row a check writes, from the current row ($row, null when there's none for the current name and settings),
     * the combined result, the two starts, and the time ($now, a timestamp). A retry records only the attempt and when
     * it's next due (now, or RECHECK_MINUTES ahead for guard_error, never earlier than a counted failure's next_due). ok
     * and wrong_type end a streak. A counted failure raises failures from 0 to 1, and a running streak only when the last
     * counted failure was at least RECHECK_MINUTES ago, so two quick checks can't make a Problem.
     */
    public static function nextRow($row, $domain, $config_revision, $combined, array $starts, $now)
    {
        $base = is_array($row) ? $row : self::emptyRow($domain, $config_revision);
        $base['domain'] = (string) $domain;
        $base['config_revision'] = (int) $config_revision;
        $base['last_attempt'] = self::stamp($now);
        $recheck = $now + self::RECHECK_MINUTES * 60;

        if (in_array($combined, self::RETRY_CODES, true)) {
            $due = $combined === self::HOLD_CODE ? $recheck : $now;
            if ((int) $base['failures'] > 0) $due = max($due, self::seconds($base['next_due']));
            $base['next_due'] = self::stamp($due);
            return $base;
        }

        $base['result'] = (string) $combined;
        $base['checked_time'] = self::stamp($now);
        foreach (self::STARTS as $scheme) {
            $start = $starts[$scheme] ?? self::startOutcome('');
            $base[$scheme . '_result'] = (string) $start['result'];
            $base[$scheme . '_status'] = (int) $start['status'];
            $base[$scheme . '_stopped_at'] = (string) $start['stopped_at'];
            $base[$scheme . '_hops'] = $start['hops'] ? (string) json_encode(array_slice($start['hops'], 0, self::MAX_REQUESTS),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';
        }

        if ($combined === 'ok' || $combined === 'wrong_type') {
            $base['failures'] = 0;
            $base['last_failure_time'] = self::UNSET_TIME;
            $base['state'] = $combined === 'ok' ? 'ok' : 'warning';
            if ($combined === 'ok') $base['last_ok_time'] = self::stamp($now);
            $base['next_due'] = self::stamp($now + self::CHECK_HOURS * 3600);
            return $base;
        }

        $failures = (int) $base['failures'];
        if ($failures === 0) {
            $failures = 1;
            $base['last_failure_time'] = self::stamp($now);
        } elseif ($now - self::seconds($base['last_failure_time']) >= self::RECHECK_MINUTES * 60) {
            $failures = min(65535, $failures + 1);
            $base['last_failure_time'] = self::stamp($now);
        }
        $base['failures'] = $failures;
        $base['state'] = $failures >= 2 ? 'problem' : 'warning';
        $base['next_due'] = self::stamp($recheck);
        return $base;
    }

    // The hops stored for a start, as a list of array(kept address, status)
    public static function hopsFrom($stored)
    {
        $hops = json_decode((string) $stored, true);
        if (!is_array($hops)) return array();
        $clean = array();
        foreach (array_slice($hops, 0, self::MAX_REQUESTS) as $hop) {
            if (is_array($hop) && isset($hop[0], $hop[1]) && is_string($hop[0])) $clean[] = array($hop[0], (int) $hop[1]);
        }
        return $clean;
    }

    // A start's trace, such as "http://example.com/ → 301 → https://www.example.net/landing", from its kept forms
    public static function trace(array $hops, $stopped_at)
    {
        $parts = array();
        foreach ($hops as $hop) {
            $parts[] = self::displayKept($hop[0]);
            $parts[] = (string) (int) $hop[1];
        }
        if ((string) $stopped_at !== '') $parts[] = self::displayKept($stopped_at);
        return implode(' → ', $parts);
    }

    /*
     * ===== Locks =====
     */

    // The shared run lock's name (named locks are shared by every database on the server)
    public static function runLockName()
    {
        return self::RUN_LOCK . substr(md5(DB_NAME), 0, 12);
    }

    // A domain's lock's name
    public static function domainLockName($domain_id)
    {
        return 'domainmod_redirect_domain_' . substr(md5(DB_NAME), 0, 12) . '_' . (int) $domain_id;
    }

    // Takes a named lock, waiting at most $wait seconds
    protected function takeLock($name, $wait)
    {
        $stmt = $this->pdo->prepare("SELECT GET_LOCK(:lock_name, :wait)");
        $stmt->bindValue('lock_name', $name, \PDO::PARAM_STR);
        $stmt->bindValue('wait', max(0, (int) $wait), \PDO::PARAM_INT);
        $stmt->execute();
        $taken = (string) $stmt->fetchColumn() === '1';
        $stmt->closeCursor();
        return $taken;
    }

    protected function releaseLock($name)
    {
        try {
            $stmt = $this->pdo->prepare("SELECT RELEASE_LOCK(:lock_name)");
            $stmt->bindValue('lock_name', $name, \PDO::PARAM_STR);
            $stmt->execute();
            $stmt->closeCursor();
        } catch (\Throwable $e) {
            // the database releases the lock when the connection ends
        }
    }

    /*
     * ===== Reading and writing =====
     */

    // The domain's redirect settings (id, domain, active, redirect_url, redirect_type, and redirect_revision), locked
    // with $lock (inside a transaction), or null when it's gone
    public function readDomain($domain_id, $lock = false)
    {
        $stmt = $this->pdo->prepare("
            SELECT id, domain, active, redirect_url, redirect_type, redirect_revision
            FROM domains
            WHERE id = :domain_id" . ($lock ? "
            FOR UPDATE" : ""));
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: null;
    }

    // The domain's stored row (any name or settings), or null. With $lock (inside a transaction), it stays locked.
    public static function readRow(\PDO $pdo, $domain_id, $lock = false)
    {
        $stmt = $pdo->prepare("
            SELECT `" . implode('`, `', array_diff(self::TABLE_COLUMNS, array('domain_id'))) . "`
            FROM domain_redirect_check
            WHERE domain_id = :domain_id" . ($lock ? "
            FOR UPDATE" : ""));
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: null;
    }

    // Whether a domain row is live and set up as a redirect
    public static function isLiveRedirect($domain)
    {
        return is_array($domain) && !in_array((string) $domain['active'], array('0', '10'), true) && (string) $domain['redirect_url'] !== '';
    }

    /*
     * Why a check's result can't be saved, from the domain and row as they are now (read under the domain's row lock)
     * and as they were when the check started ($started): 'status' (gone, or saved as Expired or Sold), 'settings' (its
     * redirect_revision moved), 'name' (its name changed), 'row' (the row isn't as it was: another check finished first,
     * or a Save deleted it), or '' when it can be saved. Checked in that order, the first match wins.
     */
    public static function dropReason($domain, $row, array $started)
    {
        if (!$domain || in_array((string) $domain['active'], array('0', '10'), true)) return 'status';
        if ((int) $domain['redirect_revision'] !== (int) $started['redirect_revision']) return 'settings';
        if ((string) $domain['domain'] !== (string) $started['domain']) return 'name';
        if (($row === null) !== ($started['row'] === null)) return 'row';
        if ($row !== null && (int) $row['revision'] !== (int) $started['row']['revision']) return 'row';
        return '';
    }

    /*
     * Saves a check's result, in its own transaction: the domain is locked and read again, and the result is dropped
     * when dropReason() gives a reason. Otherwise the row is written with its revision raised, and the Change History
     * records the state and found-address changes (source redirect_check, with $user_id for Check Now). The Redirect
     * switch is read once the domain's row is locked, so a result is never saved after the switch is turned off. Each
     * row lock waits at most until $deadline (at least a second, as WatchCheck's writes do), and a row another writer
     * holds past it drops the result ('locked'). Returns 'saved' or the reason.
     */
    public function save(array $started, $combined, array $starts, $user_id = 0, $deadline = null)
    {
        $pdo = $this->pdo;
        $wait = $deadline === null ? self::LOCK_WAIT : (int) max(1, min(self::LOCK_WAIT, floor($deadline - $this->now())));
        $previous = $this->setLockWait($wait);
        $pdo->beginTransaction();
        try {
            $domain = $this->readDomain((int) $started['id'], true);
            if (!$this->switchedOn(true)) {
                $pdo->rollBack();
                return 'switched_off';
            }
            $row = $domain ? self::readRow($pdo, (int) $started['id'], true) : null;
            $reason = self::dropReason($domain, $row, $started);
            if ($reason !== '') {
                $pdo->rollBack();
                $this->conflict = true;
                return $reason;
            }

            $current = self::rowIsCurrent($row, $domain['domain'], $domain['redirect_revision']) ? $row : null;
            $next = self::nextRow($current, $domain['domain'], (int) $domain['redirect_revision'], $combined, $starts, time());
            $next['revision'] = self::nextRevision($row);
            $this->writeRow((int) $started['id'], $next, $row !== null);

            if (!in_array($combined, self::RETRY_CODES, true)) {
                $op = (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_REDIRECT_CHECK, (int) $user_id,
                    '');
                $old_state = $current !== null ? (string) $current['state'] : '';
                $op->record('domain', (int) $started['id'], 'redirect_state', $old_state, $next['state']);
                foreach (self::STARTS as $scheme) {
                    $old = $current !== null ? (string) $current[$scheme . '_stopped_at'] : '';
                    $op->record('domain', (int) $started['id'], 'redirect_found_' . $scheme, $old, $next[$scheme . '_stopped_at'],
                        '', '', '', '', 'raw');
                }
                $op->finish();
            }

            $pdo->commit();
            return 'saved';
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            // A row another writer held past the wait (error 1205) drops the result, and the domain is checked again
            if ($e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1205) {
                $this->conflict = true;
                return 'locked';
            }
            throw $e;
        } finally {
            $this->setLockWait($previous);
        }
    }

    // Sets the session's row lock wait (seconds) and returns the one it had (as WatchCheck::setLockWait() does)
    protected function setLockWait($seconds)
    {
        $previous = (int) $this->pdo->query("SELECT @@SESSION.innodb_lock_wait_timeout")->fetchColumn();
        $this->pdo->exec("SET SESSION innodb_lock_wait_timeout = " . (int) $seconds);
        return $previous > 0 ? $previous : 50;
    }

    // Writes a whole row (an insert, or an update of every column), inside the caller's transaction
    protected function writeRow($domain_id, array $row, $exists)
    {
        $columns = array_values(array_diff(self::TABLE_COLUMNS, array('domain_id')));
        if ($exists) {
            $sets = array();
            foreach ($columns as $column) $sets[] = '`' . $column . '` = :' . $column;
            $stmt = $this->pdo->prepare("
                UPDATE domain_redirect_check
                SET " . implode(', ', $sets) . "
                WHERE domain_id = :domain_id");
        } else {
            $stmt = $this->pdo->prepare("
                INSERT INTO domain_redirect_check
                (`domain_id`, `" . implode('`, `', $columns) . "`)
                VALUES
                (:domain_id, :" . implode(', :', $columns) . ")");
        }
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        foreach ($columns as $column) {
            $value = $row[$column];
            $stmt->bindValue($column, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $stmt->execute();
    }

    /*
     * Deletes the rows of domains being deleted, or whose redirect settings or status a Save changed, inside the
     * caller's transaction, only while the table is available (a raised redirect_revision alone already makes an old row
     * ignored)
     */
    public static function deleteRows(\PDO $pdo, $domain_ids)
    {
        $domain_ids = array_values(array_unique(array_map('intval', (array) $domain_ids)));
        if (!$domain_ids || !self::isAvailable($pdo)) return;

        $stmt = $pdo->prepare("
            DELETE FROM domain_redirect_check
            WHERE domain_id IN (" . implode(', ', array_fill(0, count($domain_ids), '?')) . ")");
        $stmt->execute($domain_ids);
    }

    /*
     * Raises the redirect_revision of domains whose redirect settings or status (into or out of Expired or Sold)
     * changed, and deletes their rows, inside the caller's transaction. Only while the domains columns are there (see
     * DomainHealth::isAvailable()).
     */
    public static function bumpRevision(\PDO $pdo, $domain_ids)
    {
        $domain_ids = array_values(array_unique(array_map('intval', (array) $domain_ids)));
        if (!$domain_ids || !DomainHealth::isAvailable($pdo)) return;

        $stmt = $pdo->prepare("
            UPDATE domains
            SET redirect_revision = IF(redirect_revision >= 4294967295, 0, redirect_revision + 1)
            WHERE id IN (" . implode(', ', array_fill(0, count($domain_ids), '?')) . ")");
        $stmt->execute($domain_ids);
        self::deleteRows($pdo, $domain_ids);
    }

    /*
     * For a write that sets several domains' status to $new_active (the Bulk Updater's status actions and renewals):
     * raises the redirect_revision of those whose current status crosses into or out of Expired or Sold, and deletes
     * their rows, inside the caller's transaction, before the status is written (the caller has already locked the
     * domains, in id order). $values are domain names ($by 'domain') or ids ($by 'id').
     */
    public static function bumpForStatus(\PDO $pdo, array $values, $new_active, $by = 'domain')
    {
        $values = array_values(array_unique(array_map($by === 'id' ? 'intval' : 'strval', $values)));
        if (!$values || !DomainHealth::isAvailable($pdo)) return;

        $ids = array();
        foreach (array_chunk($values, 500) as $chunk) {
            $stmt = $pdo->prepare("
                SELECT id, active
                FROM domains
                WHERE " . ($by === 'id' ? 'id' : 'domain') . " IN (" . implode(', ', array_fill(0, count($chunk), '?')) . ")");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (self::statusCrossesLive($row['active'], $new_active)) $ids[] = (int) $row['id'];
            }
            $stmt->closeCursor();
        }
        foreach (array_chunk($ids, 500) as $chunk) self::bumpRevision($pdo, $chunk);
    }

    // Whether a status change moves a domain into or out of Expired or Sold (which raises its redirect_revision)
    public static function statusCrossesLive($old_active, $new_active)
    {
        $dead = array('0', '10');
        return in_array((string) $old_active, $dead, true) !== in_array((string) $new_active, $dead, true);
    }

    // Maintenance's sweep: rows whose domain is gone
    public static function cleanup(\PDO $pdo)
    {
        if (!self::isAvailable($pdo)) return;
        $pdo->query("
            DELETE rc
            FROM domain_redirect_check AS rc
            LEFT JOIN domains AS d ON d.id = rc.domain_id
            WHERE d.id IS NULL");
    }

    // Whether the Redirect check is turned on in System Settings, read fresh from settings
    // With $lock (inside a transaction), the settings row is read with a shared lock, so the switch can't be turned off
    // until the transaction ends. With $strict (the task's first read), an error is thrown rather than taken for off.
    public function switchedOn($lock = false, $strict = false)
    {
        if (!$lock) return in_array('redirect', DomainHealth::enabledChecks($this->pdo, true, $strict), true);
        if (!DomainHealth::isAvailable($this->pdo)) return false;
        $value = $this->pdo->query("
            SELECT health_checks
            FROM settings
            LOCK IN SHARE MODE")->fetchColumn();
        return $value !== false && in_array('redirect', DomainHealth::parseSetting($value), true);
    }

    /*
     * ===== The task =====
     */

    /*
     * Whether PHP's time limit leaves room for one domain's check after the run's own reserve, as
     * SslFind::fitsTimeLimit() works it out. A request with no limit always fits.
     */
    public static function fitsTimeLimit($max_execution_time = null)
    {
        if ($max_execution_time === null) $max_execution_time = self::$test_time_limit ?? (int) ini_get('max_execution_time');
        $limit = (int) $max_execution_time;
        if ($limit <= 0) return true;
        return $limit - min(60, $limit / 4) - self::PREVIOUS_TASK_TIME >= self::REDIRECT_NEEDS;
    }

    /*
     * The due domains, as ids: live ones with a Redirects To value whose row is missing, doesn't match their current
     * name or settings, or is due, the oldest last_attempt first (never-tried ones first), so domains that keep timing
     * out don't hold the front of the queue
     */
    public static function candidates(\PDO $pdo, $limit)
    {
        $stmt = $pdo->prepare("
            SELECT d.id
            FROM domains AS d
            LEFT JOIN domain_redirect_check AS rc ON rc.domain_id = d.id
            WHERE d.active NOT IN ('0', '10')
              AND d.redirect_url <> ''
              AND (rc.domain_id IS NULL
                OR rc.domain <> d.domain
                OR rc.config_revision <> d.redirect_revision
                OR rc.next_due <= :now)
            ORDER BY IFNULL(rc.last_attempt, '1970-01-01 00:00:00'), d.id
            LIMIT " . max(1, (int) $limit));
        $stmt->bindValue('now', gmdate('Y-m-d H:i:s'), \PDO::PARAM_STR);
        $stmt->execute();
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $stmt->closeCursor();
        return $ids;
    }

    // Whether a scheduled run would have work (for the turns, see Scheduler::turn()): false, without a query, while
    // redirects aren't available, the switch is off, or PHP's time limit can't fit a domain. With $strict (the turns), a
    // query that fails is thrown rather than taken for no work.
    public static function reserveNeeded(\PDO $pdo, $strict = false)
    {
        try {
            if (!self::isAvailable($pdo, $strict) || !self::fitsTimeLimit()) return false;
            if (!in_array('redirect', DomainHealth::enabledChecks($pdo, false, $strict), true)) return false;
            return (bool) self::candidates($pdo, 1);
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }
    }

    // When the task will next have a domain due, for Run Now when nothing was: null when no redirect domain is live
    public static function nextDue(\PDO $pdo)
    {
        try {
            $next = $pdo->query("
                SELECT MIN(rc.next_due)
                FROM domains AS d
                JOIN domain_redirect_check AS rc ON rc.domain_id = d.id AND rc.domain = d.domain
                    AND rc.config_revision = d.redirect_revision
                WHERE d.active NOT IN ('0', '10')
                  AND d.redirect_url <> ''")->fetchColumn();
        } catch (\Throwable $e) {
            return null;
        }
        if ($next === null || $next === false) return null;
        return max(time(), self::seconds($next));
    }

    // The run's time for lookups: REDIRECT_BUDGET (RUN_NOW_BUDGET for Run Now), cut down by max_execution_time and by
    // the tasks after it (Scheduler::reserveFor()), as SslFind::budget() does
    public function budget($started, $run_now = false)
    {
        $budget = $run_now ? self::RUN_NOW_BUDGET : self::REDIRECT_BUDGET;
        $max_execution_time = self::$test_time_limit ?? (int) ini_get('max_execution_time');

        if ($max_execution_time > 0) {
            $remaining = $max_execution_time - ($started - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $started));
            $budget = min($budget, max(0, $remaining - min(60, $remaining / 4)));
            if (!$run_now) $budget = min($budget, max(0, $remaining - Scheduler::reserveFor(self::TASK_SLUG)));
        }

        return $budget;
    }

    /*
     * The task's run (cron.php, and Run Now with $run_now): up to REDIRECT_BATCH due domains, each started only when the
     * budget still has MIN_DOMAIN_TIME. Each domain takes the run lock (waiting at most until the budget can no longer
     * fit a domain) and then its own lock, and is read again under them: one that's no longer live, a redirect, or due
     * is skipped without counting. The Redirect switch is read again for each domain, and a run whose switch is now off
     * stops. Returns the counts: checked (looked up), passed, failed, and retried.
     */
    public function run($run_now = false)
    {
        $summary = array('checked' => 0, 'passed' => 0, 'wrong_type' => 0, 'failed' => 0, 'retried' => 0);
        $this->lock_busy = $this->switched_off = $this->too_short = $this->conflict = $this->guard_logged = false;
        // The first reads are strict, so an error fails the run instead of looking like nothing to do or the switch off
        if (!self::isAvailable($this->pdo, true)) return $summary;
        if (!$this->switchedOn(false, true)) {
            $this->switched_off = true;
            return $summary;
        }

        $candidates = self::candidates($this->pdo, self::REDIRECT_CANDIDATES);
        $started = $this->now();
        $deadline = $started + $this->budget($started, $run_now);
        if ($candidates && $deadline - $this->now() < self::MIN_DOMAIN_TIME) {
            $this->too_short = true;
            return $summary;
        }

        foreach ($candidates as $domain_id) {
            if ($summary['checked'] >= self::REDIRECT_BATCH) break;
            if ($deadline - $this->now() < self::MIN_DOMAIN_TIME) {
                $this->too_short = $summary['checked'] === 0;
                break;
            }

            $wait = (int) floor($deadline - $this->now() - self::MIN_DOMAIN_TIME);
            if (!$this->takeLock(self::runLockName(), $wait)) {
                $this->lock_busy = $summary['checked'] === 0;
                break;
            }
            try {
                if (!$this->takeLock(self::domainLockName($domain_id), 0)) continue;
                try {
                    // The switch, read again under the locks, stops the run
                    if (!$this->switchedOn()) {
                        $this->switched_off = $summary['checked'] === 0;
                        break;
                    }
                    $domain = $this->readDomain($domain_id);
                    if (!self::isLiveRedirect($domain)) continue;
                    $row = self::readRow($this->pdo, $domain_id);
                    $current = self::rowIsCurrent($row, $domain['domain'], $domain['redirect_revision']) ? $row : null;
                    if ($current !== null && self::seconds($current['next_due']) > time()) continue;
                    // The budget, checked again after the locks and the reread
                    if ($deadline - $this->now() < self::MIN_DOMAIN_TIME) {
                        $this->too_short = $summary['checked'] === 0;
                        break;
                    }

                    $summary['checked']++;
                    list($combined, $saved) = $this->checkDomain($domain, $row, $deadline, 0);
                    // Turned off partway through: the run ends. A dropped result counts as checked, but not as an outcome.
                    if ($saved === 'switched_off') break;
                    if ($saved !== 'saved') continue;
                    if (in_array($combined, self::RETRY_CODES, true)) {
                        $summary['retried']++;
                    } elseif ($combined === 'wrong_type') {
                        $summary['wrong_type']++;
                    } elseif (self::isCountedFailure($combined)) {
                        $summary['failed']++;
                        $this->log->notice('A redirect check failed', array('Domain' => (string) $domain['domain'], 'Result' => $combined));
                    } else {
                        $summary['passed']++;
                    }
                } finally {
                    $this->releaseLock(self::domainLockName($domain_id));
                }
            } finally {
                $this->releaseLock(self::runLockName());
            }
        }

        return $summary;
    }

    /*
     * Checks one domain (read under its locks, with $row its stored row) and saves the result: both starts, each with
     * START_TIME of its own within $deadline, the HTTPS start only while its full START_TIME is left (otherwise the
     * whole check is a retry). The overall HttpClient deadline it found is put back. Returns array(combined result, the
     * save's outcome).
     */
    public function checkDomain(array $domain, $row, $deadline, $user_id)
    {
        $ascii = self::asciiHost($domain['domain']);
        $started = array('id' => (int) $domain['id'], 'domain' => (string) $domain['domain'],
            'redirect_revision' => (int) $domain['redirect_revision'], 'row' => $row);

        $previous_deadline = HttpClient::getDeadline();
        $starts = array();
        $skipped = false;
        $this->switch_stopped = false;
        try {
            foreach (self::STARTS as $scheme) {
                // Once the switch is found off (see followStart()), the other start isn't made
                if ($this->switch_stopped) {
                    $starts[$scheme] = self::startOutcome('timeout');
                    continue;
                }
                if ($deadline - $this->now() < self::START_TIME) {
                    $skipped = true;
                    $starts[$scheme] = self::startOutcome('timeout');
                    continue;
                }
                $start_deadline = min($deadline, $this->now() + self::START_TIME);
                HttpClient::setDeadline($start_deadline);
                $starts[$scheme] = $ascii === '' ? self::startOutcome('no_dns')
                    : $this->followStart($scheme, $ascii, (string) $domain['redirect_url'], (int) $domain['redirect_type'], $start_deadline);
            }
        } finally {
            if ($previous_deadline === null) {
                HttpClient::clearDeadline();
            } else {
                HttpClient::setDeadline($previous_deadline);
            }
        }

        // Turned off partway through, nothing from the check is saved (save() reads the switch again under the row lock)
        if ($this->switch_stopped) return array('timeout', 'switched_off');
        $combined = self::combine($starts, $skipped);
        return array($combined, $this->save($started, $combined, $starts, $user_id, $deadline));
    }

    // Whether the last run() found the run lock busy before checking anything (Run Now says so)
    public function lockWasBusy()
    {
        return $this->lock_busy;
    }

    // Whether the last run() found the Redirect check turned off
    public function wasSwitchedOff()
    {
        return $this->switched_off;
    }

    // Whether the last run() had too little time for one domain
    public function tooShort()
    {
        return $this->too_short;
    }

    // Whether a result of the last run() was dropped because the domain or its row changed meanwhile
    public function hadConflict()
    {
        return $this->conflict;
    }

    // Run Now's message when no domain was due (HTML)
    public static function nothingDueMessage($next_due, $task, Scheduler $schedule)
    {
        $own = htmlspecialchars(_('No domains are due to be checked.'), ENT_QUOTES, 'UTF-8') . '<BR>';
        $rest = DomainRefresh::nothingDueMessage($next_due, $task, $schedule);
        if (strpos($rest, $own) === 0) $rest = substr($rest, strlen($own));
        return htmlspecialchars(_('No redirects are due to be checked.'), ENT_QUOTES, 'UTF-8') . '<BR>' . $rest;
    }

    /*
     * ===== Check Now =====
     */

    /*
     * Check Now for one domain's saved settings ($drawn_revision is the redirect_revision the form was drawn with, and
     * $release a callable that lets go of the session during the lookup). Refuses, contacting nothing, in a demo
     * install, while the Redirect check is off, within the per-session limits, while another redirect check holds the
     * run lock, and when the domain is gone, no longer live, no longer a redirect, or changed since the form was drawn.
     * Returns array(type, message): success, warning, or danger, with the message as plain text.
     */
    public function checkNow($domain_id, $drawn_revision, $user_id, $release = null)
    {
        if (defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true) {
            return array('danger', _("Redirects can't be checked on the demo."));
        }
        if (!self::isAvailable($this->pdo)) return array('danger', _("Redirects can't be checked until the database is upgraded."));

        $wait = $this->throttle((int) $domain_id, false);
        if ($wait !== '') return array('warning', $wait);

        $busy = _('Another redirect check is running. Try again in a moment.');
        if (!$this->takeLock(self::runLockName(), 0)) return array('warning', $busy);
        try {
            if (!$this->takeLock(self::domainLockName($domain_id), 0)) return array('warning', $busy);
            try {
                if (!$this->switchedOn()) {
                    return array('warning', _('The Redirect check is turned off in System Settings, so nothing was checked.'));
                }
                $domain = $this->readDomain($domain_id);
                if (!$domain) return array('danger', _('That domain no longer exists.'));
                if (in_array((string) $domain['active'], array('0', '10'), true)) {
                    return array('danger', _("This domain isn't live, so its redirect wasn't checked."));
                }
                if ((string) $domain['redirect_url'] === '') return array('danger', _("This domain isn't set up as a redirect."));
                if ((int) $domain['redirect_revision'] !== (int) $drawn_revision) {
                    return array('danger', _("This domain's redirect settings changed since you opened this page. Reload the page, then try again."));
                }

                $row = self::readRow($this->pdo, $domain_id);
                // The wait between checks starts only once a check really starts
                $this->throttle((int) $domain_id);
                if ($release !== null) call_user_func($release);
                $this->conflict = false;
                list($combined, $saved) = $this->checkDomain($domain, $row, $this->now() + self::CHECK_NOW_BUDGET, (int) $user_id);
            } finally {
                $this->releaseLock(self::domainLockName($domain_id));
            }
        } finally {
            $this->releaseLock(self::runLockName());
        }

        if ($saved !== 'saved') return array('danger', self::droppedMessage($saved));
        if (in_array($combined, self::RETRY_CODES, true)) {
            return array('warning', sprintf(_("This check couldn't finish. %s The result shown is from the last completed check."),
                self::resultHint($combined)));
        }
        if ($combined === 'ok') return array('success', _('Redirect checked.') . ' ' . self::resultHint($combined));
        return array(self::isCountedFailure($combined) ? 'danger' : 'warning',
            _('Redirect checked.') . ' ' . self::resultHint($combined));
    }

    // Why a result was dropped (see dropReason())
    /*
     * Check Now's restore generation check (the form carries the generation it was drawn under): null when $posted is
     * the current generation, otherwise the message that says why nothing was checked. No current generation (the temp
     * folder, or its generation or lock file, isn't writable) comes first, since then there's nothing to match. A missing or malformed value is a form that
     * can't be read, and a well-formed one that differs is a form drawn before a restore.
     */
    public static function generationMessage($posted)
    {
        $current = RestoreGeneration::current();
        if ($current === null) {
            return sprintf(_("%s couldn't use the restore files in its temp folder, so redirects can't be checked. Make sure the web server can write to the temp folder and its files, then try again."), SOFTWARE_TITLE);
        }
        if (!RestoreGeneration::valid($posted)) return _("This page's form couldn't be read, so the redirect wasn't checked. Reload the page, then try again.");
        if (!hash_equals($current, $posted)) return _('A backup was restored after this page was opened, so the redirect wasn\'t checked. Reload the page, then try again.');
        return null;
    }

    public static function droppedMessage($reason)
    {
        switch ($reason) {
            case 'status': return _("This domain's status changed while it was being checked, so the result wasn't saved.");
            case 'settings': return _("This domain's redirect settings or status changed while it was being checked, so the result wasn't saved.");
            case 'name': return _("This domain's name changed while it was being checked, so the result wasn't saved.");
            case 'locked': return _("Someone else was changing this domain, so this result wasn't saved. It will be checked again.");
            case 'switched_off': return _("The Redirect check was turned off in System Settings during this check, so the result wasn't saved.");
            default: return _("Another check of this domain finished first, so this result wasn't saved.");
        }
    }

    // Per session, a check of the same domain waits SAME_DOMAIN_GAP seconds and any check waits ANY_DOMAIN_GAP. With
    // $record false it only says whether one may start, so a refused attempt (such as a busy lock) never starts the wait.
    protected function throttle($domain_id, $record = true)
    {
        $now = time();
        $times = $_SESSION['s_redirect_check_times'] ?? array();
        if (!is_array($times)) $times = array();
        foreach ($times as $id => $time) {
            if ($now - (int) $time >= self::SAME_DOMAIN_GAP) unset($times[$id]);
        }
        $last = (int) ($_SESSION['s_redirect_check_last'] ?? 0);

        if (isset($times[$domain_id])) {
            $seconds = self::SAME_DOMAIN_GAP - ($now - (int) $times[$domain_id]);
            return sprintf(ngettext('Please wait %d second before checking this redirect again.',
                'Please wait %d seconds before checking this redirect again.', $seconds), $seconds);
        }
        if ($now - $last < self::ANY_DOMAIN_GAP) {
            $seconds = self::ANY_DOMAIN_GAP - ($now - $last);
            return sprintf(ngettext('Please wait %d second before checking another redirect.',
                'Please wait %d seconds before checking another redirect.', $seconds), $seconds);
        }

        if (!$record) return '';
        $times[$domain_id] = $now;
        $_SESSION['s_redirect_check_times'] = $times;
        $_SESSION['s_redirect_check_last'] = $now;
        return '';
    }

    /*
     * ===== Names, hints, and the edit page =====
     */

    // A result code's name
    public static function resultName($code)
    {
        $names = array(
            'ok' => _('OK'),
            'wrong_type' => _('Wrong Redirect Type'),
            'wrong_target' => _('Wrong Address'),
            'no_redirect' => _('No Redirect'),
            'too_many' => _('Too Many Redirects'),
            'bad_location' => _('Unreadable Redirect'),
            'downgrade' => _('Unreadable Redirect'),
            'bad_response' => _('Unreadable Response'),
            'cert_error' => _('HTTPS Error'),
            'no_dns' => _('No DNS'),
            'not_public' => _('Not Public'),
            'blocked' => _('Blocked'),
            'no_connect' => _('No Connection'),
            'timeout' => _('Timed Out'),
            'local_error' => _('Error on This Server'),
            'guard_error' => _('Error on This Server'));
        return $names[(string) $code] ?? _('Not Checked');
    }

    // A result code's hint, one or two sentences
    public static function resultHint($code)
    {
        switch ((string) $code) {
            case 'ok': return _('It redirects to the expected address.');
            case 'wrong_type': return _('It redirects to the right address, but with the wrong kind of redirect.');
            case 'wrong_target': return _('It redirects somewhere other than the expected address.');
            case 'no_redirect': return _('The site answered without redirecting.') . ' ' . _("If this site redirects in its page rather than its headers, DomainMOD can't check it.");
            // TRANSLATORS: %s is a number of redirects
            case 'too_many': return sprintf(ngettext('The site redirected %s time without leaving its own names.',
                'The site redirected %s times without leaving its own names.', self::MAX_REQUESTS), number_format(self::MAX_REQUESTS));
            case 'bad_location': return _("The site's redirect address was missing, repeated, or couldn't be read.");
            case 'downgrade': return _("This site sent a redirect from HTTPS to HTTP with extra details in the address, so DomainMOD didn't follow it.");
            case 'bad_response': return _("This site's response couldn't be read, or its headers were too large.");
            case 'cert_error': return _("The site's HTTPS connection couldn't be set up securely, or its certificate couldn't be verified.");
            case 'no_dns': return _("This domain's site doesn't resolve.");
            case 'not_public': return _("This domain's site resolves to an address that isn't public, so it can't be checked.");
            case 'blocked': return _("This domain's site resolves to an address this server isn't allowed to reach, so it can't be checked.");
            case 'no_connect': return _("Nothing answered at this domain's site.");
            case 'timeout': return _("The site didn't respond in time.");
            case 'local_error': return _('Something went wrong on this server while checking the site.');
            case 'guard_error': return _("This server couldn't make the check. See System Information, or PHP's error log, for the reason.");
        }
        return '';
    }

    // The sentence for a redirect that reached the right address with the other kind of redirect, from the saved Redirect
    // Type ($type)
    public static function wrongTypeSentence($type)
    {
        return (int) $type === self::TYPE_TEMPORARY
            ? _('It redirects to the right address, but with a permanent redirect instead of a temporary one.')
            : _('It redirects to the right address, but with a temporary redirect instead of a permanent one.');
    }

    // The Redirect check's sentence for a saved row (see DomainHealth::sentences())
    public static function stateSentence($row, $type)
    {
        if (!is_array($row) || (string) $row['state'] === '') return _("This redirect hasn't been checked yet.");
        if ($row['state'] === 'ok') return _('It redirects to the expected address.');
        if ((string) $row['result'] === 'wrong_type') return self::wrongTypeSentence($type);
        if ($row['state'] === 'warning') {
            return _("It didn't pass its last check. It will be checked again once an hour has passed.");
        }
        return _("Its last two counted checks didn't pass.");
    }

    // The Redirect check's value (2, 1, 0, or null) from a saved row, as DomainHealth's SQL works it out
    public static function stateValue($row)
    {
        if (!is_array($row)) return null;
        $values = array('problem' => 2, 'warning' => 1, 'ok' => 0);
        return $values[(string) $row['state']] ?? null;
    }

    // A saved state by name, as Change History shows it ('' is Not Checked)
    public static function stateName($state)
    {
        $names = array('ok' => _('OK'), 'warning' => _('Warning'), 'problem' => _('Problem'), '' => _('Not Checked'));
        return $names[(string) $state] ?? (string) $state;
    }

    /*
     * The Redirect section's result part (#domainmod-redirect-result's contents): $message (array(type, text)) when
     * there is one, then the latest saved result for the domain's saved settings (a heading naming them, the state, when
     * it was checked, and each start's result, status, and trace). Only the message for a domain that isn't a redirect.
     */
    public static function resultPart(\PDO $pdo, $domain_id, $message = null)
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $layout = new Layout();
        $html = '';
        if (is_array($message) && (string) $message[1] !== '') {
            $class = array('success' => 'alert-success', 'warning' => 'alert-warning', 'danger' => 'alert-danger')[$message[0]] ?? 'alert-info';
            $html .= '<div class="alert ' . $class . ' py-2 mb-2" role="status">' . $esc($message[1]) . '</div>';
        }
        if (!self::isAvailable($pdo)) return $html;

        $stmt = $pdo->prepare("
            SELECT id, domain, active, redirect_url, redirect_type, redirect_revision
            FROM domains
            WHERE id = :domain_id");
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $domain = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$domain || (string) $domain['redirect_url'] === '') return $html;

        $row = self::readRow($pdo, $domain_id);
        if (!self::rowIsCurrent($row, $domain['domain'], $domain['redirect_revision'])) $row = null;

        $type_name = self::typeChoices()[(int) $domain['redirect_type']] ?? self::typeChoices()[self::TYPE_ANY];
        // TRANSLATORS: %1$s is the saved Redirects To address, and %2$s its Redirect Type, such as Any Redirect
        $html .= '<p class="mb-1"><strong>' . sprintf($esc(_('Last check of the saved address, %1$s (%2$s)')),
            $layout->ltr(self::displayUrl($domain['redirect_url'])), $esc($type_name)) . '</strong></p>';

        list($icon, $class, $word) = DomainHealth::stateBadgeParts(self::stateValue($row));
        $html .= '<p class="mb-1"><span class="' . $class . '"><i class="bi ' . $icon . '" aria-hidden="true"></i> '
            . $esc($word) . '</span> ' . $esc(self::stateSentence($row, (int) $domain['redirect_type']));
        if ($row !== null && !Time::isUnset($row['checked_time'])) {
            $html .= ' ' . sprintf($esc(_('Checked %s.')), $layout->ltr((new Time())->toUserTimezone($row['checked_time'], 'Y-m-d H:i')));
        }
        $html .= '</p>';

        if ($row !== null && (string) $row['result'] !== '') {
            $html .= '<ul class="mb-0 ps-3">';
            foreach (self::STARTS as $scheme) {
                if ((string) $row[$scheme . '_result'] === '') continue;
                $label = $scheme === 'http' ? _('From HTTP') : _('From HTTPS');
                $html .= '<li><strong>' . $esc($label) . '</strong> ' . $esc(self::resultName($row[$scheme . '_result']));
                // TRANSLATORS: %s is an HTTP status code, such as 301
                if ((int) $row[$scheme . '_status'] > 0) $html .= ' (' . $esc(sprintf(_('status %s'), (int) $row[$scheme . '_status'])) . ')';
                $trace = self::trace(self::hopsFrom($row[$scheme . '_hops']), $row[$scheme . '_stopped_at']);
                if ($trace !== '') $html .= '<br>' . $layout->ltr($trace);
                if ($row[$scheme . '_result'] !== 'ok') {
                    $html .= '<br><span class="text-body-secondary small">' . $esc(self::resultHint($row[$scheme . '_result'])) . '</span>';
                }
                $html .= '</li>';
            }
            $html .= '</ul>';
        }

        return $html;
    }

} //@formatter:on
