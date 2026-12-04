<?php
/**
 * /classes/DomainMOD/Rdap.php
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
 * Looks domains up in RDAP (the JSON replacement for WHOIS), using IANA's bootstrap file to find each TLD's server. It
 * has no ties to the Domain Queue, so other features can use it. Every outbound request is HTTPS to a public address
 * (checked with OutboundGuard's PUBLIC rule, then pinned, and sent directly), size-limited, and bounded by the caller's
 * deadline.
 */
class Rdap
{
    public $log;
    public $redirected = false; // whether the last fetch() followed a redirect
    // Whether the last lookup() started its request for the domain itself to the TLD's RDAP server (never set by the
    // IANA download or the registrar's record), so a caller can tell a lookup that asked the registry from one a time
    // guard stopped before it did
    public $domain_request_sent = false;
    // Whether the last lookup() returned without sending that request because its deadline ran out first (in fetch()'s
    // time checks before the request, straight after a slow host name lookup, or in its bootstrap download), so a caller
    // can put the domain off instead of counting a failure
    public $deadline_stopped = false;
    /*
     * Why the last lookup() ended on a refusal whose cause is on this server, or '' (see OutboundGuard): a libcurl older
     * than 7.59, a guard option cURL refused, a connected-address abort (pin_mismatch), a $blocked_ranges value that
     * can't be read (bad_config), or an address in $blocked_ranges (blocked, the operator's own rule). That covers IANA's
     * bootstrap download too. It's never the domain's failure, so a caller holds or retries the domain instead of
     * counting one. A destination the address classes refuse (not_allowed) is never local.
     */
    public $local_refusal = '';
    // Whether the last lookup()'s request for the domain reached the registry (some of it was sent, or it got an
    // HTTP answer), unlike $domain_request_sent, which is set when the attempt starts: a refused connection or a failed
    // certificate check leaves it false
    public $domain_request_delivered = false;
    // Whether the last fetch() stopped before sending because of its deadline, and whether a request it sent was cut
    // off when the deadline came (rather than the server failing to answer in its own time)
    public $last_fetch_stopped = false;
    public $last_fetch_cut_short = false;
    // Why the last fetch() was refused for a cause on this server (see $local_refusal), or ''
    public $last_fetch_local = '';

    // Whether the TLD => server map in memory is a stale cached file kept after a failed refresh (shared, as the map is)
    public static $bootstrap_stale = false;

    // Test-only hook: when set, fetch() calls it with each URL instead of the network, and it returns array(HTTP status,
    // body, Location), so the test harness can play RDAP answers (a direct 404, a redirect, a record) without a server
    public static $test_fetch = null;

    // State shared by every Rdap object in this PHP process (one cron run or page load)
    protected static $bootstrap = null;
    /*
     * The bootstrap of one attempt (one domain's refresh, one queue row, or one watched domain) whose download the
     * caller's deadline cut off, or this server refused (see $local_refusal): array('map', 'cut_off', 'local', the local
     * refusal's reason or ''). It isn't kept for the rest of the request, so the next attempt tries the download again,
     * and newAttempt() clears it (see bootstrap()).
     */
    protected static $attempt_bootstrap = null;
    protected static $last_request = array();          // when each RDAP server was last asked
    protected static $failed_registrar_hosts = array(); // registrar servers that failed or limited requests this run
    protected static $logged_local = array();          // the local refusals already logged in this run, by reason
    // Set while lookup() fetches the domain's own record, so fetch() can mark when that request starts
    protected $tracking_domain_request = false;

    const BOOTSTRAP_URL = 'https://data.iana.org/rdap/dns.json';
    const BOOTSTRAP_MAX_AGE = 604800;   // 7 days
    const BOOTSTRAP_RETRY_AFTER = 3600; // after a failed refresh, wait an hour before trying again
    const BOOTSTRAP_MAX_BYTES = 2097152;
    const LOOKUP_MAX_BYTES = 1048576;
    const MAX_REDIRECTS = 3;
    const MIN_GAP_PER_SERVER = 1.0;     // seconds between requests to the same RDAP server

    public function __construct()
    {
        $this->log = new Log('class.rdap');
    }

    /*
     * Starts a new attempt: a bootstrap download that an earlier attempt's deadline cut off is tried again by the next
     * call that needs it (see bootstrap()). Every task calls it before each item it looks up, so no item inherits
     * another's cutoff.
     */
    public static function newAttempt()
    {
        self::$attempt_bootstrap = null;
    }

    // Whether this attempt has no bootstrap because its download was cut off by the deadline (with no copy on disk to
    // use instead), so a lookup can't go on without it, but nothing failed
    public static function bootstrapCutOff()
    {
        return self::$bootstrap === null && is_array(self::$attempt_bootstrap) && self::$attempt_bootstrap['cut_off'];
    }

    /*
     * Whether this attempt's bootstrap download was cut off by the deadline at all (even when an expired copy on disk
     * serves the attempt instead), so a TLD that copy doesn't name can't be taken as one without RDAP: a newer copy might
     * name it
     */
    public static function downloadCutOff()
    {
        return self::$bootstrap === null && is_array(self::$attempt_bootstrap) && self::$attempt_bootstrap['local'] === '';
    }

    // Like bootstrapCutOff(), for a download this server refused (see $local_refusal): true only when no copy serves the
    // attempt
    public static function bootstrapLocalRefusal()
    {
        return self::downloadLocalRefusal() && !self::$attempt_bootstrap['map'];
    }

    // Like downloadCutOff(), for a download this server refused: true whenever the attempt's download was refused locally
    public static function downloadLocalRefusal()
    {
        return self::$bootstrap === null && is_array(self::$attempt_bootstrap) && self::$attempt_bootstrap['local'] !== '';
    }

    // The reason this attempt's bootstrap download was refused locally, or ''
    public static function downloadLocalReason()
    {
        return self::downloadLocalRefusal() ? self::$attempt_bootstrap['local'] : '';
    }

    /*
     * Looks up one domain. $deadline is an absolute time (microtime(true)) by which every request must finish; no new
     * request starts after it. Returns status (ok, not_found, no_server, rate_limited, mismatch, or error), expiry_date
     * (Y-m-d or ''), name_servers, registrar_name, registrar_iana_id, registrar_url, statuses (the registry status codes,
     * see DomainStatus), status_read (found, none, or incomplete, see below), registration_date and deletion_date (Y-m-d
     * or '', the registration and deletion events), expiry_source (registrar when the registrar's record gave the expiry
     * date, registry when the registry's did, or '' with no date), redirected (whether the registry's answer came
     * through a redirect), and message (plain text, never taken from the response).
     *
     * A record is only used when it's really the domain asked for (see matchesDomain()). A registry record that isn't is
     * a failed lookup with the status mismatch, which callers treat like error for that domain, except that it never
     * marks the server as failing.
     *
     * The statuses come from the registry's record. Only when it has no known codes ('none') are the registrar's (its
     * record linked as "related") used instead. status_read is 'found' (known codes), 'none' (no known codes in the
     * registry's record, nor in the registrar's when it links one), or 'incomplete' (the registry's status couldn't be
     * read safely, or it had none and its registrar's record couldn't be read, or a referral was malformed), and only
     * 'found' and 'none' may be saved.
     *
     * $status_only is for a lookup made only for the statuses (after a registrar API answer): it follows the registrar
     * link only after a 'none' registry read, and never adds to the list of failed registrar servers, since it runs on
     * whatever time is left.
     */
    public function lookup($domain, $deadline = null, $status_only = false)
    {
        $deadline = $deadline ?? (microtime(true) + 30);
        $result = array('status' => 'error', 'expiry_date' => '', 'name_servers' => array(), 'registrar_name' => '',
            'registrar_iana_id' => '', 'registrar_url' => '', 'statuses' => array(), 'status_read' => 'incomplete',
            'registration_date' => '', 'deletion_date' => '', 'expiry_source' => '', 'redirected' => false,
            'message' => '');
        $this->domain_request_sent = false;
        $this->deadline_stopped = false;
        $this->domain_request_delivered = false;
        $this->local_refusal = '';

        // registries take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $ascii_domain = Domain::forApi($domain);

        if ($ascii_domain === '' || !$this->isHostname($ascii_domain)) {

            $result['message'] = 'Not a valid domain name';
            return $result;

        }

        // without IANA's bootstrap file (no cached copy and the download failed) nothing can be looked up yet; that's
        // a temporary error, not a TLD without RDAP
        if (!$this->bootstrap($deadline)) {

            $this->deadline_stopped = self::bootstrapCutOff();
            if (self::bootstrapLocalRefusal()) $this->local_refusal = self::downloadLocalReason();
            $result['message'] = 'The RDAP bootstrap file is unavailable';
            return $result;

        }

        $server = $this->serverFor($ascii_domain, $deadline);

        // An expired copy that doesn't name the TLD, after a download the deadline cut off, settles nothing
        if ($server === '' && self::downloadCutOff()) {

            $this->deadline_stopped = true;
            $result['message'] = 'The RDAP bootstrap file is unavailable';
            return $result;

        }

        // Nor does one after a download this server refused (see $local_refusal)
        if ($server === '' && self::downloadLocalRefusal()) {

            $this->local_refusal = self::downloadLocalReason();
            $result['message'] = 'The RDAP bootstrap file is unavailable';
            return $result;

        }

        if ($server === '') {

            $result['status'] = 'no_server';
            $result['message'] = 'No RDAP server for this TLD';
            return $result;

        }

        $this->tracking_domain_request = true;
        try {
            list($status, $data, $object) = $this->fetchJson($server . 'domain/' . rawurlencode($ascii_domain), $deadline);
        } finally {
            $this->tracking_domain_request = false;
        }
        $result['redirected'] = $this->redirected;

        if ($status !== 'ok') {

            // Stopped by the deadline before the request for the domain was sent, so nothing was asked of the registry
            if (!$this->domain_request_sent && $this->last_fetch_stopped) $this->deadline_stopped = true;
            // Refused by this server (see $local_refusal), so the registry isn't to blame
            if ($this->last_fetch_local !== '') $this->local_refusal = $this->last_fetch_local;
            $result['status'] = $status;
            $result['message'] = $this->statusMessage($status);
            return $result;

        }

        // the registry's answer to the exact URL asked for may leave out the domain's name, but a record reached
        // through a redirect has to name it
        if (!$this->matchesDomain($object, $ascii_domain, !$result['redirected'])) {

            $result['status'] = 'mismatch';
            $result['message'] = $this->statusMessage('mismatch');
            return $result;

        }

        // a status-only lookup's caller ignores the other details, so they aren't read
        $result['status'] = 'ok';
        if (!$status_only) {
            $result['expiry_date'] = $this->expiryFrom($data);
            $result['expiry_source'] = $result['expiry_date'] !== '' ? 'registry' : '';
            $result['registration_date'] = $this->eventDate($data, 'registration');
            $result['deletion_date'] = $this->eventDate($data, 'deletion');
            $result['name_servers'] = $this->nameServersFrom($data);
            list($result['registrar_name'], $result['registrar_iana_id'], $result['registrar_url']) = $this->registrarFrom($data);
        }
        list($status_read, $statuses) = $object->status_read;

        /*
         * A registry can push its expiry date a year ahead during the auto-renew grace period, so the registrar's own
         * RDAP record (linked as "related") is preferred when it answers, with at least 5 seconds left. A registrar
         * server that failed or limited requests isn't asked again in this process; the registry's answer is kept
         * either way. The same link gives the statuses after a 'none' registry read, and a status-only lookup follows
         * it only for that.
         */
        list($related, $rejected) = $object->related;
        $related_host = strtolower((string) parse_url($related, PHP_URL_HOST));
        $wanted = !$status_only || $status_read === 'none';
        $followed = false;

        if ($related !== '' && $wanted && !isset(self::$failed_registrar_hosts[$related_host]) && $deadline - microtime(true) >= 5) {

            $followed = true;
            list($registrar_status, $registrar_data, $registrar_object) = $this->fetchJson($related, $deadline);

            // a registrar record has to name the domain, since it was reached through a link from the response
            if ($registrar_status === 'ok' && $this->matchesDomain($registrar_object, $ascii_domain, false)) {

                if (!$status_only) {

                    $registrar_expiry = $this->expiryFrom($registrar_data);
                    if ($registrar_expiry !== '') {
                        $result['expiry_date'] = $registrar_expiry;
                        $result['expiry_source'] = 'registrar';
                    }

                }

                if ($status_read === 'none') list($status_read, $statuses) = $registrar_object->status_read;

            } else {

                // A request this server refused, or the deadline stopped or cut short, says nothing about the registrar,
                // so a later domain still asks it
                $not_its_fault = $this->last_fetch_local !== '' || $this->last_fetch_stopped || $this->last_fetch_cut_short;

                // a record for another domain is ignored for everything, and only a server that failed is remembered
                if ($registrar_status !== 'ok' && $registrar_status !== 'not_found' && !$status_only && !$not_its_fault) {
                    self::$failed_registrar_hosts[$related_host] = true;
                }

                // A local refusal changes the outcome only when the registrar's status codes were needed (the registry's
                // read was 'none'): otherwise the registry's answer stands, and the refusal is only logged
                if ($status_read === 'none' && $this->last_fetch_local !== '') $this->local_refusal = $this->last_fetch_local;

                if ($status_read === 'none') $status_read = 'incomplete';

            }

        }

        // With no known codes, a registrar link that wasn't followed (a server that failed earlier, or too little time
        // left) or a referral that was rejected or malformed means the registrar's codes couldn't be checked
        if (!$followed && $status_read === 'none' && ($related !== '' || $rejected)) $status_read = 'incomplete';

        $result['statuses'] = ($status_read === 'found') ? $statuses : array();
        $result['status_read'] = $status_read;

        return $result;
    }

    /*
     * Whether a record ($object, the names fetchJson() kept from it) is the domain asked for:
     * objectClassName is "domain", and its ldhName (lower case, without a trailing dot) is the punycode form looked up,
     * or, when there's no ldhName, its unicodeName turns into that form. A name that's there but isn't a string makes it
     * a mismatch. A record with neither name matches only when $nameless_ok (the registry's direct answer).
     */
    protected function matchesDomain($object, $ascii_domain, $nameless_ok)
    {
        if (!($object instanceof \stdClass) || ($object->objectClassName ?? null) !== 'domain') return false;

        $has_ldh = property_exists($object, 'ldhName');
        $has_unicode = property_exists($object, 'unicodeName');
        if (($has_ldh && !is_string($object->ldhName)) || ($has_unicode && !is_string($object->unicodeName))) return false;

        $wanted = strtolower($ascii_domain);

        if ($has_ldh) return strtolower(rtrim($object->ldhName, '.')) === $wanted;
        if ($has_unicode) return strtolower(rtrim(Domain::forApi(rtrim($object->unicodeName, '.')), '.')) === $wanted;

        return (bool) $nameless_ok;
    }

    // A record's raw JSON body's statuses: array(read, codes), as DomainStatus::fromRdap() reads them
    protected function statusesFrom($body)
    {
        return $this->statusesFromObject(json_decode((string) $body, false, 32));
    }

    // The same, from a body already decoded with JSON objects kept as objects
    protected function statusesFromObject($object)
    {
        if (!($object instanceof \stdClass)) return array('incomplete', array());
        return DomainStatus::fromRdap($object->status ?? null, property_exists($object, 'status'));
    }

    // The RDAP base URL (ending in "/") for the domain's TLD, or '' if the bootstrap has none
    public function serverFor($ascii_domain, $deadline = null)
    {
        $services = $this->bootstrap($deadline ?? (microtime(true) + 30));
        if (!$services) return '';

        // the longest matching suffix wins (entries are TLDs today, but RFC 9224 allows longer ones)
        $labels = explode('.', strtolower($ascii_domain));

        for ($i = 1; $i < count($labels); $i++) {

            $suffix = implode('.', array_slice($labels, $i));
            if (isset($services[$suffix])) return $services[$suffix];

        }

        return '';
    }

    // Whether the IANA bootstrap is available, so an empty serverFor() really means the TLD has no RDAP server
    public function hasBootstrap($deadline = null)
    {
        return (bool) $this->bootstrap($deadline ?? (microtime(true) + 30));
    }

    public function statusMessage($status)
    {
        if ($status === 'not_found') {
            $message = 'Domain not found in RDAP';
        } elseif ($status === 'mismatch') {
            $message = 'The RDAP server answered for a different domain';
        } elseif ($status === 'rate_limited') {
            $message = 'The RDAP server is limiting requests';
        } else {
            $message = 'The RDAP lookup failed';
        }
        return $message;
    }

    // Returns the TLD => server map, from memory, the cache file, or a fresh download
    protected function bootstrap($deadline)
    {
        if (self::$bootstrap !== null) return self::$bootstrap;
        if (self::$attempt_bootstrap !== null) return self::$attempt_bootstrap['map'];

        // Stale until a fresh copy is in memory: a cached file past its age whose refresh failed, or that waits out the
        // retry period after a failure
        self::$bootstrap_stale = false;

        $cache_file = DIR_TEMP . '/rdap-dns.json';
        $failed_file = DIR_TEMP . '/rdap-dns.failed';

        $cached = is_readable($cache_file) ? $this->parseBootstrap((string) @file_get_contents($cache_file)) : null;
        $fresh = $cached && (time() - (int) @filemtime($cache_file)) < self::BOOTSTRAP_MAX_AGE;
        $recently_failed = is_readable($failed_file) && (time() - (int) @filemtime($failed_file)) < self::BOOTSTRAP_RETRY_AFTER;

        if (!$fresh && !$recently_failed) {

            list($status, $body) = $this->fetch(self::BOOTSTRAP_URL, $deadline, self::BOOTSTRAP_MAX_BYTES, false);
            $downloaded = ($status === 'ok') ? $this->parseBootstrap($body) : null;

            if ($downloaded) {

                // write a temporary file and rename it over the cache, so readers never see a partial file
                $temp_file = $cache_file . '.' . getmypid() . '.tmp';

                if (@file_put_contents($temp_file, $body) !== false && @rename($temp_file, $cache_file)) {
                    @unlink($failed_file);
                } else {
                    @unlink($temp_file);
                }

                $cached = $downloaded;

            } elseif ($this->last_fetch_local !== '') {

                /*
                 * This server refused the download (see $local_refusal), so IANA didn't fail: no hour's wait starts, and
                 * the refusal is kept only for this attempt, the way a deadline cutoff is. An expired copy on disk still
                 * serves this attempt.
                 */
                self::$bootstrap_stale = (bool) $cached;
                self::$attempt_bootstrap = array('map' => $cached ?: array(), 'cut_off' => false, 'local' => $this->last_fetch_local);
                return self::$attempt_bootstrap['map'];

            } elseif ($this->last_fetch_stopped || $this->last_fetch_cut_short) {

                /*
                 * The caller's deadline stopped the download (before it was sent, or while the request was under way), so
                 * IANA didn't fail: no hour's wait starts, and the result is kept only for this attempt, so a later caller
                 * with more time tries again. An expired copy on disk still serves this attempt.
                 */
                self::$bootstrap_stale = (bool) $cached;
                self::$attempt_bootstrap = array('map' => $cached ?: array(), 'cut_off' => !$cached, 'local' => '');
                return self::$attempt_bootstrap['map'];

            } else {

                @touch($failed_file);
                self::$bootstrap_stale = (bool) $cached;

                $log_message = 'Unable to refresh the RDAP bootstrap file';
                $log_extra = array('Using Cached Copy' => $cached ? 'Yes' : 'No');
                $this->log->warning($log_message, $log_extra);

            }

        } elseif (!$fresh) {

            // A stale cached copy, during the hour after a failed refresh
            self::$bootstrap_stale = (bool) $cached;

        }

        self::$bootstrap = $cached ?: array();
        return self::$bootstrap;
    }

    // A valid bootstrap file as a TLD => server map, or null
    protected function parseBootstrap($body)
    {
        $data = json_decode($body, true, 16);
        if (!is_array($data) || !isset($data['services']) || !is_array($data['services'])) return null;

        $map = array();

        foreach ($data['services'] as $service) {

            if (!is_array($service) || count($service) < 2 || !is_array($service[0]) || !is_array($service[1])) continue;

            $server = '';

            foreach ($service[1] as $url) {

                if (is_string($url) && stripos($url, 'https://') === 0) {

                    $server = rtrim($url, '/') . '/';
                    break;

                }

            }

            if ($server === '') continue;

            foreach ($service[0] as $tld) {

                if (is_string($tld) && $tld !== '') $map[strtolower($tld)] = $server;

            }

        }

        return $map ?: null;
    }

    /*
     * Fetches and decodes an RDAP response: array(status, data, record), where data is the record as arrays and record
     * holds what the checks that need to tell a list from an object read from it, decoded with JSON objects kept as
     * objects: its objectClassName, ldhName, and unicodeName (for matchesDomain()), status_read (statusesFromObject()),
     * and related (relatedLink()). A body that isn't a JSON object or array, or is nested more than 32 deep, is an
     * error. A JSON array decodes, but it isn't a domain record, so matchesDomain() turns it down.
     */
    protected function fetchJson($url, $deadline)
    {
        list($status, $body) = $this->fetch($url, $deadline, self::LOOKUP_MAX_BYTES, true);
        if ($status !== 'ok') return array($status, null, null);

        // Everything the checks need from the object form is read straight away, and only small results are kept, so
        // the object form is let go of before the array form is decoded and a large response is never held twice
        $object = json_decode($body, false, 32);

        $record = new \stdClass();
        $record->status_read = array('incomplete', array());
        $record->related = array('', false);

        // PHP's object decoder refuses a property name starting with a NUL character, which the array decoder takes. A
        // record like that is still used (as it was before the statuses were read), but its status can't be checked
        // safely, so the status read is incomplete.
        if ($object === null) {

            $data = json_decode($body, true, 32);
            if (!is_array($data) || array_is_list($data)) return is_array($data) ? array('ok', array(), $record) : array('error', null, null);

            foreach (array('objectClassName', 'ldhName', 'unicodeName') as $name) {
                if (array_key_exists($name, $data)) $record->$name = is_string($data[$name]) ? $data[$name] : false;
            }
            // the registrar link is still followed for its expiry date (the incomplete status read keeps its codes out)
            $record->related = array('', true);
            foreach ((is_array($data['links'] ?? null) && array_is_list($data['links'])) ? $data['links'] : array() as $link) {
                if (!is_array($link) || ($link['rel'] ?? null) !== 'related') continue;
                $href = $link['href'] ?? null;
                $type = $link['type'] ?? null;
                if (!is_string($href) || ($type !== null && !is_string($type))) continue;
                $type = strtolower((string) $type);
                if ($type !== '' && strpos($type, 'rdap') === false && strpos($type, 'json') === false) continue;
                if (stripos($href, 'https://') === 0 && stripos($href, '/domain/') !== false) {
                    $record->related = array($href, true);
                    break;
                }
            }
            return array('ok', $data, $record);

        }

        if (!is_array($object) && !($object instanceof \stdClass)) return array('error', null, null);

        // A top-level JSON array isn't a domain record (it has no objectClassName), so it isn't decoded again
        if (is_array($object)) return array('ok', array(), $record);

        // The names are kept only as strings, and one that's there but isn't a string becomes false, so
        // matchesDomain() still sees it as there and malformed
        foreach (array('objectClassName', 'ldhName', 'unicodeName') as $name) {
            if (property_exists($object, $name)) $record->$name = is_string($object->$name) ? $object->$name : false;
        }
        $record->status_read = $this->statusesFromObject($object);
        $record->related = $this->relatedLink($object);
        unset($object);

        $data = json_decode($body, true, 32);
        return is_array($data) ? array('ok', $data, $record) : array('error', null, null);
    }

    /*
     * One HTTPS GET with the destination checks: https on port 443, a hostname (not an IP literal) that resolves only
     * to public addresses (OutboundGuard's PUBLIC rule), with the checked addresses pinned so DNS can't swap them, sent
     * directly, redirects followed by hand (at most three, each checked the same way), and the body capped while it
     * streams.
     * Returns array(status, body), and sets $redirected when it followed a redirect. Also used by Whois for its HTTPS
     * requests to IANA.
     */
    public function fetch($url, $deadline, $max_bytes, $paced)
    {
        $this->redirected = false;
        $this->last_fetch_stopped = false;
        $this->last_fetch_cut_short = false;
        $this->last_fetch_local = '';

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {

            $parts = parse_url($url);

            if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
                || (isset($parts['port']) && (int) $parts['port'] !== 443) || isset($parts['user']) || isset($parts['pass'])) {

                return array('error', '');

            }

            // The host as the URL's own text has it (parse_url() would turn a control character into _)
            $url_parts = OutboundGuard::urlParts($url);
            $host = strtolower((string) ($url_parts[1] ?? ''));
            if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false || !$this->isHostname($host)) return array('error', '');

            // PHP's resolver has no per-call timeout, so only start it with at least 5 seconds left
            if ($deadline - microtime(true) < 5) return $this->stopped();

            // Checked with the test hook too (see OutboundGuard::$test_resolve), as on the real path
            $destination = OutboundGuard::check($host, 443, OutboundGuard::PUBLIC, $deadline);
            if (!$destination->allowed) {
                // Too little time left to look the name up, or a host name lookup that used up the time, is a cutoff,
                // checked before a refusal counts as a failure
                if ($destination->reason === 'timeout' || $deadline - microtime(true) < 1) return $this->stopped();
                if ($destination->local) return $this->refusedLocally($destination);
                return array('error', '');
            }

            if ($paced) $this->pace($host);

            $remaining = $deadline - microtime(true);
            if ($remaining < 1) return $this->stopped();

            if (self::$test_fetch !== null) {

                // The domain's own request starts here (a redirect it follows is still that request)
                if ($this->tracking_domain_request) $this->domain_request_sent = true;

                list($http_code, $body, $location) = array_pad(array_values((array) call_user_func(self::$test_fetch, $url)), 3, '');
                $http_code = (int) $http_code;
                if ($this->tracking_domain_request && $http_code > 0) $this->domain_request_delivered = true;
                $body = (string) $body;
                $location = (string) $location;
                if (strlen($body) > $max_bytes) return array('error', '');
                if (in_array($http_code, array(301, 302, 303, 307, 308), true) && $location !== '') {
                    $url = $this->absoluteUrl($location, $parts);
                    $this->redirected = true;
                    continue;
                }
                if ($http_code === 200) return array('ok', $body);
                if ($http_code === 404) return array('not_found', '');
                if ($http_code === 429) return array('rate_limited', '');
                return array('error', '');

            }

            $body = '';
            $too_big = false;
            $location = '';

            // The checked destination is pinned exactly as it is, with no second lookup
            $handle = HttpClient::init($url, (int) max(1, min(10, $remaining)), (int) max(1, min(20, $remaining)), true,
                false, OutboundGuard::PUBLIC, $destination);
            curl_setopt($handle, CURLOPT_HTTPHEADER, array('Accept: application/rdap+json, application/json'));
            curl_setopt($handle, CURLOPT_USERAGENT, 'DomainMOD/' . (defined('SOFTWARE_VERSION') ? SOFTWARE_VERSION : ''));
            curl_setopt($handle, CURLOPT_WRITEFUNCTION, function ($curl, $chunk) use (&$body, &$too_big, $max_bytes) {

                if (strlen($body) + strlen($chunk) > $max_bytes) {

                    $too_big = true;
                    return 0;

                }

                $body .= $chunk;
                return strlen($chunk);

            });
            curl_setopt($handle, CURLOPT_HEADERFUNCTION, function ($curl, $line) use (&$location) {

                if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
                return strlen($line);

            });

            // A refusal from init() itself (an older libcurl, or a guard option cURL refused) never counts as a sent request
            if (HttpClient::refusal($handle) !== null) return $this->refusedLocally(HttpClient::refusal($handle), $handle);

            // The domain's own request starts here, once every check has passed (a redirect it follows is still that
            // request)
            if ($this->tracking_domain_request) $this->domain_request_sent = true;

            $request_started = microtime(true);
            $curl_result = curl_exec($handle);

            // The connected-address check refuses during curl_exec(), before anything is sent, so it's handled as a
            // request that was never sent: on the first hop, the domain's request goes back to not sent (and not
            // delivered)
            if (HttpClient::refusal($handle) !== null) {
                if ($hop === 0 && $this->tracking_domain_request) $this->domain_request_sent = false;
                return $this->refusedLocally(HttpClient::refusal($handle), $handle);
            }

            $http_code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            /*
             * A request that timed out when the caller's deadline came, rather than in the server's own time: the timer
             * that ran out (the connect timeout until the TLS handshake finished, otherwise the whole timeout) was
             * shortened to fit the deadline (whole seconds, rounded down), so it's less than its usual 10 or 20 seconds
             */
            $handshake_done = curl_getinfo($handle, CURLINFO_APPCONNECT_TIME) > 0;
            // The request's bytes went out (CURLINFO_REQUEST_SIZE counts what was sent), or it was answered. RDAP always
            // connects directly (see HttpClient), so no proxy's bytes are counted.
            $delivered = $http_code > 0 || curl_getinfo($handle, CURLINFO_REQUEST_SIZE) > 0;
            if ($this->tracking_domain_request && $delivered) {
                $this->domain_request_delivered = true;
            }
            $usual_limit = $handshake_done ? 20 : 10;
            $timer = (int) max(1, min($usual_limit, $remaining));
            if ($curl_result === false && curl_errno($handle) === CURLE_OPERATION_TIMEDOUT && $timer < $usual_limit
                && microtime(true) - $request_started >= $timer - 0.5) {
                $this->last_fetch_cut_short = true;
                // The deadline ended the domain's own first connection before its TLS handshake finished, so its
                // request never reached the registry (as a WHOIS connection the deadline ends)
                if ($usual_limit === 10 && $hop === 0 && $this->tracking_domain_request) {
                    $this->domain_request_sent = false;
                    $this->last_fetch_stopped = true;
                }
            }
            // No curl_close(): it has done nothing since PHP 8.0 and is deprecated in 8.5

            if ($too_big) return array('error', '');

            // Some servers (Verisign among them) close the connection without a TLS close_notify after a 404, so cURL
            // reports an error even though the status line arrived; a 404 or 429 still counts, nothing else does
            if ($curl_result === false) {

                if ($http_code === 404) return array('not_found', '');
                if ($http_code === 429) return array('rate_limited', '');
                return array('error', '');

            }

            if (in_array($http_code, array(301, 302, 303, 307, 308), true) && $location !== '') {

                $url = $this->absoluteUrl($location, $parts);
                $this->redirected = true;
                continue;

            }

            if ($http_code === 200) return array('ok', $body);
            if ($http_code === 404) return array('not_found', '');
            if ($http_code === 429) return array('rate_limited', '');
            return array('error', '');

        }

        return array('error', '');
    }

    // fetch()'s answer when its deadline stopped it before the request was sent
    protected function stopped()
    {
        $this->last_fetch_stopped = true;
        return array('error', '');
    }

    /*
     * fetch()'s answer when a request was refused for a cause on this server (see $local_refusal). It's logged once per
     * run for each reason, since every domain would log it again: through HttpClient::logRefusal() for a refusal
     * recorded on a cURL handle, otherwise (OutboundGuard::check()'s own) directly.
     */
    protected function refusedLocally(OutboundDestination $refusal, $handle = null)
    {
        $this->last_fetch_local = $refusal->reason;
        if (!isset(self::$logged_local[$refusal->reason])) {
            self::$logged_local[$refusal->reason] = true;
            if ($handle !== null) {
                HttpClient::logRefusal($handle, 'RDAP');
            } else {
                HttpClient::logDestinationRefusal($refusal, 'RDAP');
            }
        }
        return array('error', '');
    }

    // Waits so requests to the same server are at least MIN_GAP_PER_SERVER apart
    protected function pace($host)
    {
        if (isset(self::$last_request[$host])) {

            $wait = self::MIN_GAP_PER_SERVER - (microtime(true) - self::$last_request[$host]);
            if ($wait > 0) usleep((int) ($wait * 1000000));

        }

        self::$last_request[$host] = microtime(true);
    }

    // Resolves a redirect's Location against the URL that returned it (RFC 3986 section 5.2); the result is checked
    // again by fetch() before it's requested
    protected function absoluteUrl($location, $base_parts)
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) return $location;
        if (strpos($location, '//') === 0) return 'https:' . $location;

        $query = '';

        $query_start = strpos($location, '?');
        if ($query_start !== false) {

            $query = substr($location, $query_start);
            $location = substr($location, 0, $query_start);

        }

        $fragment_start = strpos($location, '#');
        if ($fragment_start !== false) $location = substr($location, 0, $fragment_start);

        if ($location === '') {

            $path = $base_parts['path'] ?? '/';
            if ($query === '' && isset($base_parts['query'])) $query = '?' . $base_parts['query'];

        } elseif ($location[0] === '/') {

            $path = $location;

        } else {

            $base_path = $base_parts['path'] ?? '/';
            $path = substr($base_path, 0, (int) strrpos($base_path, '/') + 1) . $location;

        }

        // remove "." and ".." segments
        $output = array();

        foreach (explode('/', $path) as $segment) {

            if ($segment === '..') {

                if (count($output) > 1) array_pop($output);

            } elseif ($segment !== '.') {

                $output[] = $segment;

            }

        }

        $ends_in_dot_segment = substr($path, -3) === '/..' || substr($path, -2) === '/.' || $path === '..' || $path === '.';
        $path = implode('/', $output) . ($ends_in_dot_segment ? '/' : '');
        if ($path === '' || $path[0] !== '/') $path = '/' . $path;

        return 'https://' . $base_parts['host'] . $path . $query;
    }

    // One checked public address for the host (OutboundGuard's PUBLIC rule), or '' if it's refused
    public function publicAddress($host)
    {
        return OutboundGuard::check($host, 443, OutboundGuard::PUBLIC)->firstAddress();
    }

    // Whether an address is public (see OutboundGuard::classify())
    public function isPublicAddress($address)
    {
        return OutboundGuard::isPublicAddress((string) $address);
    }

    // An ASCII hostname: LDH labels of 1-63 characters, at most 253 in total, no trailing dot
    public function isHostname($name)
    {
        if (!is_string($name) || $name === '' || strlen($name) > 253) return false;

        foreach (explode('.', $name) as $label) {

            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i', $label)) return false;

        }

        return true;
    }

    // The expiration event as a UTC Y-m-d date, or '' if there's none or it can't be read
    protected function expiryFrom($data)
    {
        return $this->eventDate($data, 'expiration');
    }

    // An event's date (such as expiration, registration, or deletion) as a UTC Y-m-d date, or '' if there's none or it
    // can't be read
    protected function eventDate($data, $action)
    {
        foreach ((array) ($data['events'] ?? array()) as $event) {

            if (!is_array($event) || ($event['eventAction'] ?? '') !== $action) continue;

            $date = $event['eventDate'] ?? '';

            // RFC 3339: a time of 00:00:00 to 23:59:59 (optional fraction) and an offset of at most 14:00, so nothing is
            // quietly rolled into another day
            if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})(T([01]\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d+)?)?(Z|[+-]((0\d|1[0-3]):[0-5]\d|14:00))?)?$/i', $date, $date_parts)) return '';

            // DateTimeImmutable turns 2027-02-30 into 2027-03-02, so check the calendar date first
            if (!checkdate((int) $date_parts[2], (int) $date_parts[3], (int) $date_parts[1])) return '';

            try {

                $expiry_time = new \DateTimeImmutable($date, new \DateTimeZone('UTC'));

            } catch (\Exception $e) {

                return '';

            }

            return $expiry_time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');

        }

        return '';
    }

    // Valid hostnames from nameservers[].ldhName: lowercase, no duplicates, order kept, at most 10
    protected function nameServersFrom($data)
    {
        $name_servers = array();

        foreach ((array) ($data['nameservers'] ?? array()) as $name_server) {

            $name = is_array($name_server) ? strtolower(rtrim((string) ($name_server['ldhName'] ?? ''), '.')) : '';
            if ($this->isHostname($name) && !in_array($name, $name_servers, true)) $name_servers[] = $name;
            if (count($name_servers) === 10) break;

        }

        return $name_servers;
    }

    // array(name, IANA Registrar ID, https URL) of the entity with the registrar role, each '' if missing
    protected function registrarFrom($data)
    {
        foreach ((array) ($data['entities'] ?? array()) as $entity) {

            if (!is_array($entity) || !in_array('registrar', (array) ($entity['roles'] ?? array()), true)) continue;

            $name = '';
            $url = '';

            foreach ((array) ($entity['vcardArray'][1] ?? array()) as $property) {

                if (!is_array($property) || count($property) < 4) continue;
                if ($property[0] === 'fn' && is_string($property[3])) $name = trim($property[3]);
                if ($property[0] === 'url' && is_string($property[3])) $url = trim($property[3]);

            }

            $iana_id = '';

            foreach ((array) ($entity['publicIds'] ?? array()) as $public_id) {

                if (is_array($public_id) && strcasecmp((string) ($public_id['type'] ?? ''), 'IANA Registrar ID') === 0
                    && ctype_digit((string) ($public_id['identifier'] ?? '')) && (int) $public_id['identifier'] > 0) {

                    $iana_id = (string) $public_id['identifier'];

                }

            }

            // only the vCard's url is the registrar's website (an entity's links usually point back at RDAP)
            if (stripos($url, 'https://') !== 0) $url = '';

            return array($name, $iana_id, $url);

        }

        return array('', '', '');
    }

    /*
     * The registrar's RDAP URL from a "related" link, and whether anything was rejected or malformed: array(url or '',
     * rejected), from the record decoded with JSON objects kept as objects. links must be a JSON array. The first entry
     * that's an object with rel "related", an https /domain/ URL, and an RDAP, JSON, or missing type (null counts as
     * missing) is followed. Rejected: a links value that isn't an array, an entry that isn't an object, a rel that's there
     * but isn't a string, a "related" entry whose href or type is there but isn't a string (null counts as missing), and
     * a "related" entry of an RDAP, JSON, or missing type that fails the URL checks. A well-formed link of another type
     * (such as a text/html page) isn't a referral, so it's simply ignored.
     */
    protected function relatedLink($object)
    {
        if (!($object instanceof \stdClass) || !property_exists($object, 'links')) return array('', false);
        if (!is_array($object->links)) return array('', true);

        $rejected = false;

        foreach ($object->links as $link) {

            if (!($link instanceof \stdClass)) {
                $rejected = true;
                continue;
            }

            $rel = property_exists($link, 'rel') ? $link->rel : '';
            if (!is_string($rel)) {
                $rejected = true;
                continue;
            }
            if ($rel !== 'related') continue;

            $href = $link->href ?? null;
            $type = $link->type ?? null;
            if (($href !== null && !is_string($href)) || ($type !== null && !is_string($type))) {
                $rejected = true;
                continue;
            }

            $type = strtolower((string) $type);
            if ($type !== '' && strpos($type, 'rdap') === false && strpos($type, 'json') === false) continue;

            if (is_string($href) && stripos($href, 'https://') === 0 && stripos($href, '/domain/') !== false) {
                return array($href, $rejected);
            }

            $rejected = true;

        }

        return array('', $rejected);
    }
} //@formatter:on
