<?php
/**
 * /classes/DomainMOD/HttpClient.php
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

use Composer\CaBundle\CaBundle;

/*
 * Shared settings for outbound HTTPS calls (registrar APIs, the Data Warehouse, and system lookups): certificates are
 * always verified, connections and transfers time out, and only HTTPS is allowed. CA certificates come from the
 * server's own setup when it has one, otherwise from the copy bundled with composer/ca-bundle.
 *
 * Every request's destination goes through OutboundGuard, with the rule its caller passes (FIXED, the hosts in the code,
 * by default). A guarded request is checked, pinned to the checked addresses with CURLOPT_RESOLVE (and, where PHP has
 * CURLOPT_PREREQFUNCTION, the address cURL connected to is compared with them before anything is sent), and sent
 * directly, ignoring environment proxies, since a proxy resolves the name itself. A refused request is recorded against
 * its handle, and exec() returns false without sending it.
 */
class HttpClient
{
    private static $ca_option = null;
    private static $bundle_path = null;
    private static $deadline = null;
    private static $timeouts = null; // each handle's own connect and total timeouts, so exec() can cap them again
    private static $last_was_sent = false; // whether the last exec() call got as far as curl_exec()
    private static $guards = null; // each handle's rule, checked destination, and refusal (see guardInfo())

    // Test-only hook: the name of a guard option (such as 'CURLOPT_RESOLVE') to treat as one cURL refused to set
    public static $test_refused_option = null;

    const PREREQ_MIN_VERSION = 0x075000; // 7.80.0, the first libcurl with CURLOPT_PREREQFUNCTION

    /*
     * A cURL handle for $url with verification, timeouts, and HTTPS-only set. Only the Data Warehouse passes $verify =
     * false (servers whose certificate checks the user has switched off), and only the Data Warehouse (servers set to
     * http) and the redirect check (RedirectCheck, which starts from a domain's http:// address) pass $allow_http = true.
     * $rule is the OutboundGuard rule for the request (FIXED for the hosts in the code). A caller that has already run
     * OutboundGuard::check() passes the $destination it got, which is pinned exactly as it is, with no second lookup.
     * Otherwise a guarded request's host is checked here, read from the URL's own text, within the overall deadline,
     * and the URL is rebuilt with the checked host. A refusal (see refusal()) still returns a handle, which exec()
     * never sends.
     */
    public static function init($url, $connect_timeout = 10, $timeout = 30, $verify = true, $allow_http = false,
        $rule = OutboundGuard::FIXED, ?OutboundDestination $destination = null)
    {
        $guarded = OutboundGuard::guards($rule);
        $refusal = null;

        if ($guarded) {

            list($refusal, $destination, $url) = self::guardUrl($url, $rule, $destination);

        }

        // A refused URL is never set on the handle (one holding a NUL byte would make curl_init() throw)
        $handle = $refusal === null ? curl_init($url) : curl_init();
        self::guardInfo()[$handle] = array('rule' => $rule, 'destination' => $guarded ? $destination : null,
            'refusal' => $refusal, 'logged' => false);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        self::handleTimeouts()[$handle] = array($connect_timeout, $timeout);
        self::applyTimeouts($handle);
        $redirects_off = curl_setopt($handle, CURLOPT_FOLLOWLOCATION, false);

        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $protocols_set = curl_setopt($handle, CURLOPT_PROTOCOLS_STR, $allow_http ? 'http,https' : 'https');
        } else {
            $protocols_set = curl_setopt($handle, CURLOPT_PROTOCOLS, $allow_http ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS);
        }

        // A guarded request never goes out half guarded
        if ($guarded && $refusal === null) {

            if (!$redirects_off) {
                self::refuseOption($handle, 'CURLOPT_FOLLOWLOCATION');
            } elseif (!$protocols_set) {
                self::refuseOption($handle, 'CURLOPT_PROTOCOLS');
            } else {
                self::applyGuard($handle, $destination);
            }

        }

        if ($verify) {

            curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($handle, CURLOPT_SSL_VERIFYHOST, 2);

            list($option, $path) = self::caOption();
            if ($option === 'file') {
                curl_setopt($handle, CURLOPT_CAINFO, $path);
            } elseif ($option === 'dir') {
                curl_setopt($handle, CURLOPT_CAPATH, $path);
                // cURL still loads a CA file alongside the directory (curl.cainfo or its built-in default), and fails if
                // that file is missing, so point it at the bundled copy
                curl_setopt($handle, CURLOPT_CAINFO, CaBundle::getBundledCaBundlePath());
            }

        } else {

            curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($handle, CURLOPT_SSL_VERIFYHOST, 0);

        }

        return $handle;
    }

    /*
     * Runs the request and returns the body, or false on failure (exactly what curl_exec() returns, so callers' existing
     * checks still apply). Failures are logged with $label and the cURL error, never the URL, which can carry API keys.
     * A refused request (see refusal()) isn't sent: it's logged once and returns false. $handled lists cURL error numbers
     * the caller handles and logs itself (such as 23, a callback that stopped the transfer on purpose), which aren't
     * logged here.
     */
    public static function exec($handle, $label, array $handled = array())
    {
        self::$last_was_sent = false;

        if (self::refusal($handle) !== null) {

            self::logRefusal($handle, $label);
            return false;

        }

        // Once an overall deadline has passed, no new request starts. It's logged and returned as a timeout.
        $remaining = self::remaining();
        if ($remaining !== null && $remaining <= 0) {

            $log = new Log('class.httpclient');
            $log->error("A remote server didn't respond in time", array('Service' => $label, 'cURL Error' => 'The overall time limit had already passed'));
            return false;

        }

        // Set the handle's timeouts again, since a deadline may have come closer, been set, or been cleared since init().
        // A handle init() didn't make is left as it is.
        if (isset(self::handleTimeouts()[$handle])) self::applyTimeouts($handle);

        self::$last_was_sent = true;
        $result = curl_exec($handle);

        // The connected-address check refuses during curl_exec(), before anything is sent
        if (self::refusal($handle) !== null) {

            self::$last_was_sent = false;
            self::logRefusal($handle, $label);
            return false;

        }

        if ($result === false && !in_array(curl_errno($handle), $handled, true)) {

            $errno = curl_errno($handle);
            $extra = array('Service' => $label, 'cURL Error' => $errno . ': ' . self::errorText($handle, $errno));

            if (in_array($errno, array(35, 51, 58, 59, 60, 77, 83, 90, 91), true)) {
                $message = 'Unable to verify the SSL certificate of a remote server (see the Troubleshooting section of the User Guide)';
            } elseif ($errno === 28) {
                $message = "A remote server didn't respond in time";
            } else {
                $message = 'Unable to connect to a remote server';
            }

            $log = new Log('class.httpclient');
            $log->error($message, $extra);

        }

        return $result;
    }

    /*
     * The cURL error for the log. For an ADMIN request with private hosts blocked (one a customer's administrator can
     * aim, and read in the Debug Log), a fixed category takes the place of curl_error()'s text, which can name the
     * address it tried.
     */
    private static function errorText($handle, $errno)
    {
        $info = self::guardInfo()[$handle] ?? null;
        if (!$info || !OutboundGuard::isAdminRule($info['rule']) || !OutboundGuard::blocksPrivate()) return curl_error($handle);

        if ($errno === 28) return 'Timed out';
        if (in_array($errno, array(35, 51, 58, 59, 60, 77, 83, 90, 91), true)) return 'Certificate check failed';
        if (in_array($errno, array(52, 56), true)) return 'Refused by the server';
        return 'Could not connect';
    }

    /*
     * The refusal recorded for a handle (an OutboundDestination that wasn't allowed: its reason, whether it's local, and
     * for a guard option cURL refused, the option's name), or null when the request may go. A refusal found during
     * curl_exec() (the connected-address check) is recorded too, so it's read again after the transfer.
     */
    public static function refusal($handle)
    {
        $info = self::guardInfo()[$handle] ?? null;
        return $info ? $info['refusal'] : null;
    }

    /*
     * Logs a handle's refusal once, with the service label and never the address: "A remote server's address isn't
     * allowed", or for a timeout refusal (too little time left to look the name up) "A remote server didn't respond in
     * time", or for a cause on this server "This server couldn't make a guarded request". exec() calls it, and a caller
     * that reads a refusal without calling exec() calls it itself.
     */
    public static function logRefusal($handle, $label)
    {
        $guards = self::guardInfo();
        $info = $guards[$handle] ?? null;
        if (!$info || $info['refusal'] === null || $info['logged']) return;
        $info['logged'] = true;
        $guards[$handle] = $info;
        self::logDestinationRefusal($info['refusal'], $label);
    }

    // Logs a refusal with no handle (such as one OutboundGuard::check() returned to a caller that sends nothing)
    public static function logDestinationRefusal(OutboundDestination $refusal, $label)
    {
        $log = new Log('class.httpclient');

        if ($refusal->reason === 'timeout') {

            $log->error("A remote server didn't respond in time", array('Service' => $label, 'cURL Error' => 'Too little time was left to look up its address'));

        } elseif ($refusal->isServerProblem()) {

            $log->error("This server couldn't make a guarded request", array('Service' => $label,
                'Cause' => $refusal->reason . ($refusal->detail !== '' ? ' (' . $refusal->detail . ')' : '')));

        } else {

            $log->error("A remote server's address isn't allowed", array('Service' => $label, 'Reason' => OutboundGuard::logReason($refusal)));

        }
    }

    // The rule and the checked destination of a guarded handle, and its refusal, in a WeakMap (an entry goes with its handle)
    private static function guardInfo()
    {
        if (self::$guards === null) self::$guards = new \WeakMap();
        return self::$guards;
    }

    /*
     * Checks a guarded request's URL: array(refusal or null, the checked destination, the URL rebuilt with its checked
     * host). The host and port are read from the URL's own text (see OutboundGuard::urlParts()), exactly as given,
     * trailing dot included. A libcurl older than 7.59 can't pin several addresses, so it refuses every guarded request.
     */
    private static function guardUrl($url, $rule, ?OutboundDestination $destination)
    {
        $refused = function ($reason, $local = false) use ($rule) {
            $refusal = new OutboundDestination();
            $refusal->rule = $rule;
            return array($refusal->refuse($reason, $local), null, '');
        };

        if (OutboundGuard::curlTooOld()) return $refused('old_curl', true);

        if ($destination === null) {

            $parts = OutboundGuard::urlParts($url);
            if ($parts === null || $parts[1] === '') return $refused('bad_host');
            if ($parts[2] < 1) return $refused('bad_port');
            $destination = OutboundGuard::check($parts[1], $parts[2], $rule, self::$deadline);

        }

        if (!$destination->allowed) return array($destination, null, '');

        return array(null, $destination, OutboundGuard::rebuildUrl($url, $destination));
    }

    /*
     * Sets a guarded handle's pin and direct connection, and the connected-address check where PHP and libcurl have it.
     * If cURL refuses any of these options, the request is refused, so it never goes out half guarded.
     */
    private static function applyGuard($handle, OutboundDestination $destination)
    {
        $options = array('CURLOPT_PROXY' => array(CURLOPT_PROXY, ''), 'CURLOPT_NOPROXY' => array(CURLOPT_NOPROXY, '*'));
        if (!$destination->literal) $options['CURLOPT_RESOLVE'] = array(CURLOPT_RESOLVE, $destination->pinFor());

        foreach ($options as $name => $option) {
            if (self::$test_refused_option === $name || !curl_setopt($handle, $option[0], $option[1])) {
                self::refuseOption($handle, $name);
                return;
            }
        }

        if (defined('CURLOPT_PREREQFUNCTION') && (int) (curl_version()['version_number'] ?? 0) >= self::PREREQ_MIN_VERSION) {

            $set = curl_setopt($handle, CURLOPT_PREREQFUNCTION, function ($curl, $primary_ip) use ($destination) {
                if ($destination->holds((string) $primary_ip)) return CURL_PREREQFUNC_OK;
                self::markRefusal($curl, 'pin_mismatch');
                OutboundGuard::recordLocalFailure('pin_mismatch');
                return CURL_PREREQFUNC_ABORT;
            });
            if (!$set) self::refuseOption($handle, 'CURLOPT_PREREQFUNCTION');

        }
    }

    // Refuses a handle whose guard option cURL wouldn't set, and records the cause for System Information
    private static function refuseOption($handle, $name)
    {
        self::markRefusal($handle, 'option', $name);
        OutboundGuard::recordLocalFailure('option', $name);
    }

    // Records a local refusal against a handle
    private static function markRefusal($handle, $reason, $detail = '')
    {
        $guards = self::guardInfo();
        $info = $guards[$handle] ?? array('rule' => OutboundGuard::FIXED, 'destination' => null, 'refusal' => null, 'logged' => false);
        $refusal = new OutboundDestination();
        $refusal->rule = $info['rule'];
        if ($info['destination'] !== null) {
            $refusal->host = $info['destination']->host;
            $refusal->port = $info['destination']->port;
        }
        $info['refusal'] = $refusal->refuse($reason, true, $detail);
        $guards[$handle] = $info;
    }

    // Whether the last exec() call sent its request (called curl_exec()), so a caller whose exec() returned false can tell
    // a request that ran and failed from one the overall deadline stopped before it left. Each exec() call resets it.
    public static function lastWasSent()
    {
        return self::$last_was_sent;
    }

    /*
     * An optional overall deadline (an absolute time, as microtime(true) returns) for every call made until it's cleared,
     * so a task that makes several calls, or waits and retries, can't run past it. Refreshing a domain sets one around
     * its registrar call. With none set, calls behave exactly as before.
     */
    public static function setDeadline($deadline)
    {
        self::$deadline = (float) $deadline;
    }

    public static function clearDeadline()
    {
        self::$deadline = null;
    }

    // The overall deadline itself (an absolute time), or null when none is set, so a caller that sets its own for a while
    // can put back exactly the one it found.
    public static function getDeadline()
    {
        return self::$deadline;
    }

    // The seconds left before the overall deadline, or null when none is set.
    public static function remaining()
    {
        return self::$deadline === null ? null : self::$deadline - microtime(true);
    }

    // Sets a handle's own timeouts, each capped to the whole seconds left before an overall deadline when one is set (at
    // least one second, since cURL treats 0 as no limit).
    private static function applyTimeouts($handle)
    {
        list($connect_timeout, $timeout) = self::handleTimeouts()[$handle];

        $remaining = self::remaining();
        if ($remaining !== null) {
            $seconds = max(1, (int) floor($remaining));
            $connect_timeout = min($connect_timeout, $seconds);
            $timeout = min($timeout, $seconds);
        }

        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, $connect_timeout);
        curl_setopt($handle, CURLOPT_TIMEOUT, $timeout);
    }

    // A WeakMap, so an entry goes away with its handle.
    private static function handleTimeouts()
    {
        if (self::$timeouts === null) self::$timeouts = new \WeakMap();
        return self::$timeouts;
    }

    // SSL options for a PHP stream context (file_get_contents() on an https:// URL). Streams don't read curl.cainfo, so
    // this always uses composer/ca-bundle's choice (openssl.cafile/capath, then the system bundle, then its own copy).
    public static function streamSslOptions()
    {
        $options = array('verify_peer' => true, 'verify_peer_name' => true);

        $path = self::bundlePath();
        if (is_dir($path)) {
            $options['capath'] = $path;
        } else {
            $options['cafile'] = $path;
        }

        return $options;
    }

    /*
     * The same CA choice as caOption(), as Symfony HTTP client options (for the notification channels' guarded client,
     * see NotifyGuardedClient): nothing for 'none' (curl.cainfo is set, and cURL uses it), cafile for a file, and for
     * a folder, capath plus composer/ca-bundle's bundled file as cafile, as init() sets them on a cURL handle
     */
    public static function caOptions()
    {
        list($option, $path) = self::caOption();
        if ($option === 'file') return array('cafile' => $path);
        if ($option === 'dir') return array('capath' => $path, 'cafile' => CaBundle::getBundledCaBundlePath());
        return array();
    }

    // Which CA certificates to point cURL at: none when the administrator has set curl.cainfo (cURL uses it), otherwise
    // the system bundle composer/ca-bundle finds (honouring openssl.cafile and openssl.capath), falling back to its own
    // bundled copy. Returns array('file' | 'dir' | 'none', path), worked out once per request.
    private static function caOption()
    {
        if (self::$ca_option !== null) return self::$ca_option;

        $configured = (string) ini_get('curl.cainfo');
        if ($configured !== '' && is_file($configured) && is_readable($configured)) {
            return self::$ca_option = array('none', '');
        }

        $path = self::bundlePath();

        if (is_dir($path)) {
            return self::$ca_option = array('dir', $path);
        }

        return self::$ca_option = array('file', $path);
    }

    private static function bundlePath()
    {
        if (self::$bundle_path === null) self::$bundle_path = CaBundle::getSystemCaRootBundlePath();
        return self::$bundle_path;
    }

} //@formatter:on
