<?php
/**
 * /classes/DomainMOD/DwBuild.php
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

class DwBuild
{
    public $deeb;
    public $log;

    // The refusal of the last apiGet() request (an OutboundDestination that wasn't allowed), or null when it was handed
    // to cURL, so the build can tell a request that was refused from one that was sent and failed
    protected static $last_refusal = null;
    // Whether the last apiGet() request was handed to cURL (a refusal, or a name that didn't resolve, never is)
    protected static $last_sent = false;

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->log = new Log('class.dwbuild');
    }

    // Rebuilds the Data Warehouse, and returns the result's message (see buildResult())
    public function build()
    {
        return $this->buildResult()['message'];
    }

    /*
     * Rebuilds the Data Warehouse from every server, and returns how it went as array('status' => 'success', 'partial'
     * (some servers' data couldn't be retrieved), 'refused' (some servers' destinations aren't allowed, see
     * OutboundGuard, so they were skipped, or stopped partway, or every one was, so nothing was dropped or rebuilt),
     * 'unreadable' (some server's credential can't be read with this installation's key, so nothing was dropped or
     * rebuilt), or 'no-servers', 'message' => the translated message for the page)
     */
    public function buildResult()
    {
        $accounts = new DwAccounts();
        $zones = new DwZones();
        $records = new DwRecords();
        $servers = new DwServers();
        $stats = new DwStats();
        $time = new Time();

        $pdo = $this->deeb->cnxx;
        $result = $servers->get();

        if (!$result) {

            $log_message = 'There are no web servers to process in the DW';
            $this->log->info($log_message);
            return self::resultFor(false, array());

        }

        // Before anything is dropped, the credential each server's build will use is opened (see openCredentials()), so
        // a key that can't read one leaves the warehouse as it is
        list($result, $unreadable_servers) = self::openCredentials($result);
        if ($unreadable_servers) {

            $this->log->error("The Data Warehouse wasn't rebuilt, since some servers' credentials can't be read with this installation's key");
            return self::withParts(array('status' => 'unreadable', 'case' => 'unreadable', 'names' => array_values($unreadable_servers)));

        }

        /*
         * Beside the credentials, and before anything is dropped, each server's protocol, host, and port are checked
         * once, with the checks every request makes (see checkServer()), so refused servers leave the last import in
         * place. A cause on this server that would refuse every request (a libcurl older than 7.59, or a
         * $blocked_ranges value that can't be read) leaves it in place too.
         */
        if (OutboundGuard::curlTooOld() || OutboundGuard::settings()['ranges_error'] !== '') {

            $this->log->error("The Data Warehouse wasn't rebuilt, since this server can't make guarded requests");
            return self::withParts(array('status' => 'refused', 'case' => 'guarded'));

        }

        $refused_servers = array();
        foreach ($result as $row) {
            $row->destination = self::checkServer($row);
            if (!$row->destination->allowed && !self::unresolved($row->destination)) $refused_servers[] = $row->name;
        }
        if (count($refused_servers) === count($result)) {

            $this->log->error("The Data Warehouse wasn't rebuilt, since no server's destination is allowed");
            return self::withParts(array('status' => 'refused', 'case' => 'refused', 'names' => $refused_servers));

        }

        $this->dropDwTables();

        $build_start_time_o = $time->stamp();

        $stmt = $pdo->prepare("
            UPDATE dw_servers
            SET build_status_overall = '0',
                build_start_time_overall = :build_start_time_o,
                build_end_time_overall = '1970-01-01 00:00:00',
                build_time = '0',
                build_status = '0',
                build_start_time = '1970-01-01 00:00:00',
                build_end_time = '1970-01-01 00:00:00',
                build_time_overall = '0',
                dw_accounts = '0',
                dw_dns_zones = '0',
                dw_dns_records = '0'");
        $stmt->bindValue('build_start_time_o', $build_start_time_o, \PDO::PARAM_STR);
        $stmt->execute();

        $accounts->createTable();
        $zones->createTable();
        $records->createTable();
        $failed_servers = $servers->processEachServer($result);

        $clean = new DwClean();
        $clean->all();

        $result = $servers->get();
        $stats->updateServerStats($result);
        $stats->updateDwTotalsTable();
        $this->buildFinish($build_start_time_o, $servers->skipped_servers || $servers->stopped_servers);
        list($temp_dw_accounts, $temp_dw_dns_zones, $temp_dw_dns_records) = $stats->getServerTotals();
        $has_empty = $this->checkDwAssets($temp_dw_accounts, $temp_dw_dns_zones, $temp_dw_dns_records);
        $this->updateEmpty($has_empty);

        $result = self::resultFor(true, $failed_servers, $servers->skipped_servers, $servers->stopped_servers);
        if ($result['status'] === 'partial' || $result['status'] === 'refused') {
            $result['parts'] = array('status' => $result['status'], 'case' => 'build', 'failed' => array_values((array) $failed_servers),
                'skipped' => array_values($servers->skipped_servers), 'stopped' => array_values($servers->stopped_servers));
        }
        return $result;
    }

    /*
     * A failed rebuild's status and message from what its message is built from ($parts, see failureMessage()), with
     * $parts kept beside them, so the Task Scheduler can record the failure without its message (see DataWarehouseTask)
     */
    protected static function withParts(array $parts)
    {
        return array('status' => $parts['status'], 'message' => self::failureMessage($parts), 'parts' => $parts);
    }

    /*
     * A failed rebuild's message, from what it's built from ($parts): 'case' is 'guarded' (this server can't make guarded
     * requests), 'unreadable' or 'refused' (with the stored server 'names' that stopped it before the build), or 'build'
     * (after a build, with the 'failed' server names, and the 'skipped' and 'stopped' servers, each array(the stored name,
     * whether the cause was on this server), see resultFor()). Server names are stored HTML-escaped, so they're decoded,
     * then escaped again for HTML ($html, for the pages and Run Now), or left as plain text (for the Task Scheduler's
     * row, see ScheduledTask::errorText(), which escapes it where it's shown). A stored error keeps at most 10 names in a
     * list, with the count of the rest (KEY_more, see ScheduledTask::encodeError()), which the message gives at the end.
     * The wording is the same in both places.
     */
    public static function failureMessage(array $parts, $html = true)
    {
        $name = function ($stored) use ($html) {
            $plain = htmlspecialchars_decode((string) $stored, ENT_QUOTES);
            return $html ? DwDisplay::escape($plain) : $plain;
        };
        $list = function ($key) use ($parts, $name) {
            return implode(', ', array_map($name, array_values((array) ($parts[$key] ?? array()))));
        };
        $more = 0;
        foreach (array('names', 'failed', 'skipped', 'stopped') as $key) $more += (int) ($parts[$key . '_more'] ?? 0);

        $messages = array();
        switch ((string) ($parts['case'] ?? '')) {

            case 'guarded':
                $messages[] = _("The Data Warehouse wasn't rebuilt, since this server can't make guarded requests. See System Information, or PHP's error log, for the reason.");
                break;

            case 'unreadable':
                $messages[] = sprintf(_("The Data Warehouse wasn't rebuilt, since the saved credentials of these servers can't be read with this installation's key: %s. Enter them again on the Servers page, then rebuild it."), $list('names'));
                break;

            case 'refused':
                $messages[] = sprintf(_("The Data Warehouse wasn't rebuilt, since the destinations of these servers aren't allowed: %s."), $list('names'));
                break;

            case 'build':
                if (!empty($parts['failed'])) {
                    $messages[] = sprintf(_("The Data Warehouse has been rebuilt, but some data couldn't be retrieved from these servers: %s. Check their details on the Servers page, then rebuild it again."), $list('failed'));
                }
                // A partial build's message names only the servers whose data couldn't be retrieved (see resultFor())
                if (($parts['status'] ?? '') === 'refused') {
                    foreach ((array) ($parts['skipped'] ?? array()) as $server) {
                        list($server_name, $local) = array_values((array) $server) + array('', false);
                        $messages[] = sprintf($local ? _("Skipped Data Warehouse server %s because this server couldn't make the request.")
                            : _("Skipped Data Warehouse server %s because its destination isn't allowed."), $name($server_name));
                    }
                    foreach ((array) ($parts['stopped'] ?? array()) as $server) {
                        list($server_name, $local) = array_values((array) $server) + array('', false);
                        $messages[] = sprintf($local ? _("Stopped importing from Data Warehouse server %s because this server couldn't make the request.")
                            : _('Stopped importing from Data Warehouse server %s because its destination is no longer allowed.'), $name($server_name));
                    }
                }
                break;

        }

        if ($more > 0) {
            // TRANSLATORS: %s is how many more Data Warehouse servers had this problem but aren't named in the message above.
            $messages[] = sprintf(ngettext("%s more server isn't listed.", "%s more servers aren't listed.", $more), number_format($more));
        }

        return implode(' ', $messages);
    }

    /*
     * A server row's protocol as a request uses it: https in any case (libcurl reads HTTPS as https), or exactly http, or
     * '' for anything else (such as a restored ftp, or HTTP, which never sent anything and isn't turned into plain HTTP
     * that would send the WHM credential unencrypted)
     */
    public static function protocolFor($protocol)
    {
        $protocol = (string) $protocol;
        if (strtolower($protocol) === 'https') return 'https';
        return $protocol === 'http' ? 'http' : '';
    }

    /*
     * Checks a server row's destination with OutboundGuard's ADMIN_DW rule: an OutboundDestination, allowed or refused.
     * A protocol other than https or http is refused (bad_protocol) before anything is resolved.
     */
    public static function checkServer($row)
    {
        if (self::protocolFor($row->protocol) === '') {
            $refusal = new OutboundDestination();
            $refusal->rule = OutboundGuard::ADMIN_DW;
            $refusal->host = (string) $row->host;
            return $refusal->refuse('bad_protocol');
        }
        $port = is_numeric($row->port) && (string) (int) $row->port === (string) $row->port ? (int) $row->port : 0;
        return OutboundGuard::check((string) $row->host, $port, OutboundGuard::ADMIN_DW);
    }

    // The result of a rebuild that didn't start because every server's destination was refused, naming the servers
    // (stored HTML-escaped)
    public static function refusedResult(array $server_names)
    {
        return array('status' => 'refused', 'message' => self::failureMessage(array('case' => 'refused', 'names' => $server_names)));
    }

    // The refusal of the last apiGet() request, or null (see $last_refusal)
    public static function lastRefusal()
    {
        return self::$last_refusal;
    }

    // Whether the last apiGet() request was handed to cURL (see $last_sent)
    public static function lastSent()
    {
        return self::$last_sent;
    }

    /*
     * Whether a refusal is a name that didn't resolve (or ran out of time doing it) with private hosts allowed: a DNS
     * problem, not a refused destination, so the build treats it as a request that failed, as before, rather than
     * skipping or stopping the server. Nothing is sent to an address that wasn't checked either way.
     */
    public static function unresolved(OutboundDestination $destination)
    {
        return !$destination->allowed && in_array($destination->reason, array('no_dns', 'timeout'), true)
            && !OutboundGuard::blocksPrivate();
    }

    /*
     * The server rows with the credential each one's build will use opened (see SecretBox): its API token when one is
     * saved, otherwise its remote access key/hash, the order apiGet() follows, so an unused, unreadable hash beside a
     * readable token doesn't stop anything, and the unused one is blanked so no envelope is ever sent. Returns
     * array(rows, names of the servers whose credential can't be read). The rows are the ones checked, passed on to
     * processEachServer(), so a server edited after the check can't bring in a credential that wasn't checked.
     */
    public static function openCredentials(array $rows)
    {
        $unreadable = array();
        foreach ($rows as $row) {
            $token = SecretBox::open((string) $row->api_token, SecretBox::context('dw_servers', 'api_token', (int) $row->id));
            if (!$token->isEmpty()) {
                $row->api_token = $token->value;
                $row->hash = '';
                if ($token->isUnreadable()) $unreadable[] = $row->name;
                continue;
            }
            $hash = SecretBox::open((string) $row->hash, SecretBox::context('dw_servers', 'hash', (int) $row->id));
            $row->api_token = '';
            $row->hash = $hash->value;
            if ($hash->isUnreadable()) $unreadable[] = $row->name;
        }
        return array($rows, $unreadable);
    }

    // The result of a rebuild stopped by credentials that can't be read, naming the servers (stored HTML-escaped)
    public static function unreadableResult(array $server_names)
    {
        return array('status' => 'unreadable', 'message' => self::failureMessage(array('case' => 'unreadable', 'names' => $server_names)));
    }

    /*
     * A rebuild's status and message: 'no-servers' when there were no servers to rebuild from, 'refused' when some
     * servers were skipped or stopped because their destinations weren't allowed ($skipped and $stopped, each a list of
     * array(the server's stored name, whether the cause was on this server), see DwServers::processEachServer()), 'partial' when some
     * servers' data couldn't be retrieved ($failed_server_names, as stored, which the message names), and 'success'
     * otherwise. A refused result names its servers after any "couldn't be retrieved" message.
     */
    public static function resultFor($has_servers, $failed_server_names, array $skipped = array(), array $stopped = array())
    {
        if (!$has_servers) {

            return array('status' => 'no-servers', 'message' => _('There are no servers in the Data Warehouse to rebuild.'));

        }

        // The messages are built in failureMessage(), which the Task Scheduler's row uses too
        $parts = array('case' => 'build', 'failed' => (array) $failed_server_names, 'skipped' => $skipped, 'stopped' => $stopped);
        if ($skipped || $stopped) return array('status' => 'refused', 'message' => self::failureMessage(array('status' => 'refused') + $parts));
        if (!empty($failed_server_names)) return array('status' => 'partial', 'message' => self::failureMessage(array('status' => 'partial') + $parts));

        return array('status' => 'success', 'message' => _('The Data Warehouse has been rebuilt.'));
    }

    public function dropDwTables()
    {
        $pdo = $this->deeb->cnxx;
        $pdo->query("DROP TABLE IF EXISTS dw_accounts");
        $pdo->query("DROP TABLE IF EXISTS dw_dns_zones");
        $pdo->query("DROP TABLE IF EXISTS dw_dns_records");
    }

    // Finishes the full build. With $incomplete (a server was skipped or stopped because its destination was refused),
    // its status is 2, which the Data Warehouse page shows as Incomplete, rather than 1 (Successful).
    public function buildFinish($build_start_time_o, $incomplete = false)
    {
        $pdo = $this->deeb->cnxx;

        list($build_end_time_o, $total_build_time_o) = $this->getBuildTime($build_start_time_o);

        $stmt = $pdo->prepare("
            UPDATE dw_servers
            SET build_status_overall = '" . ($incomplete ? '2' : '1') . "',
                build_end_time_overall = :build_end_time_o,
                build_time_overall = :total_build_time_o,
                has_ever_been_built_overall = '1'");
        $stmt->bindValue('build_end_time_o', $build_end_time_o, \PDO::PARAM_STR);
        $stmt->bindValue('total_build_time_o', $total_build_time_o, \PDO::PARAM_INT);
        $stmt->execute();

    }

    public function getBuildTime($build_start_time)
    {
        $time = new Time();

        $build_end_time = $time->stamp();

        $total_build_time = (strtotime($build_end_time) - strtotime($build_start_time));

        return array($build_end_time, $total_build_time);
    }

    public function checkDwAssets($temp_dw_accounts, $temp_dw_dns_zones, $temp_dw_dns_records)
    {
        $empty_assets = '0';

        if ($temp_dw_accounts == "0" && $temp_dw_dns_zones == "0" && $temp_dw_dns_records == "0") {

            $empty_assets = '1';

        }

        return $empty_assets;
    }

    // A build that imported nothing resets the overall build fields for every row, and each server's own fields, apart
    // from the servers this build skipped or stopped (status 2 or 3), which keep showing as Skipped or Stopped
    public function updateEmpty($empty_assets)
    {
        if ($empty_assets == '1') {

            $this->deeb->cnxx->query("
                UPDATE dw_servers
                SET build_status_overall = '0',
                    build_start_time_overall = '1970-01-01 00:00:00',
                    build_end_time_overall = '1970-01-01 00:00:00',
                    build_time_overall = '0'");

            $this->deeb->cnxx->query("
                UPDATE dw_servers
                SET build_time = '0',
                    build_status = '0',
                    build_start_time = '1970-01-01 00:00:00',
                    build_end_time = '1970-01-01 00:00:00',
                    dw_accounts = '0',
                    dw_dns_zones = '0',
                    dw_dns_records = '0'
                WHERE build_status NOT IN (2, 3)");

        }
    }

    public function apiCall($api_call, $host, $protocol, $port, $username, $api_token, $hash, $verify_ssl = 1,
        ?OutboundDestination $destination = null)
    {
        return $this->apiGet($api_call, $host, $protocol, $port, $username, $api_token, $hash, $verify_ssl, $destination);
    }

    /*
     * Certificates are verified unless the user has switched verification off for this server (self-signed
     * certificates), and servers set to the http protocol are allowed plain HTTP. Every request goes through OutboundGuard's
     * ADMIN_DW rule: the build's first request for a server passes the $destination checkServer() checked, so there's no
     * second lookup, and every later one is checked again. A refused request returns false, and lastRefusal() says why.
     */
    public function apiGet($api_call, $host, $protocol, $port, $username, $api_token, $hash, $verify_ssl = 1,
        ?OutboundDestination $destination = null)
    {
        self::$last_refusal = null;
        self::$last_sent = false;

        $protocol = self::protocolFor($protocol);
        if ($protocol === '') {
            self::$last_refusal = self::checkServer((object) array('protocol' => '', 'host' => $host, 'port' => $port));
            HttpClient::logDestinationRefusal(self::$last_refusal, 'Data Warehouse server ' . $host);
            return false;
        }

        // The host as the server's check saw it (trailing dot kept, in brackets for an IPv6 address)
        $url_host = $destination !== null ? $destination->urlHost()
            : (filter_var((string) $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $host . ']' : (string) $host);
        $query = $protocol . "://" . $url_host . ":" . $port . $api_call;
        $curl = HttpClient::init($query, 10, 60, (int) $verify_ssl === 1, $protocol === 'http', OutboundGuard::ADMIN_DW, $destination);
        $header = array();
        if ($api_token != "") {
            $header[0] = "Authorization: WHM " . $username . ":" . $api_token;
        } else {
            $header[0] = "Authorization: WHM " . $username . ":" . preg_replace("'(\r|\n)'", "", $hash); // Remove newlines
        }
        curl_setopt($curl, CURLOPT_HTTPHEADER, $header); // Set curl header
        $api_results = HttpClient::exec($curl, 'Data Warehouse server ' . $host);
        $refusal = HttpClient::refusal($curl);
        self::$last_refusal = ($refusal !== null && !self::unresolved($refusal)) ? $refusal : null;
        self::$last_sent = HttpClient::lastWasSent();

        return $api_results;
    }

    // A failed request leaves no string to decode, which counts the same as an empty reply
    public function convertToArray($api_result)
    {
        return is_string($api_result) ? json_decode($api_result, true) : null;
    }

} //@formatter:on
