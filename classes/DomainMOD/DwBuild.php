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
     * (some servers' data couldn't be retrieved), 'unreadable' (some server's credential can't be read with this
     * installation's key, so nothing was dropped or rebuilt), or 'no-servers', 'message' => the translated message for
     * the page)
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
            return self::unreadableResult($unreadable_servers);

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
        $this->buildFinish($build_start_time_o);
        list($temp_dw_accounts, $temp_dw_dns_zones, $temp_dw_dns_records) = $stats->getServerTotals();
        $has_empty = $this->checkDwAssets($temp_dw_accounts, $temp_dw_dns_zones, $temp_dw_dns_records);
        $this->updateEmpty($has_empty);

        return self::resultFor(true, $failed_servers);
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
        $names = array_map(function ($name) {
            return DwDisplay::escape(htmlspecialchars_decode((string) $name, ENT_QUOTES));
        }, $server_names);
        return array('status' => 'unreadable', 'message' => sprintf(_("The Data Warehouse wasn't rebuilt, since the saved credentials of these servers can't be read with this installation's key: %s. Enter them again on the Servers page, then rebuild it."), implode(', ', $names)));
    }

    /*
     * A rebuild's status and message: 'no-servers' when there were no servers to rebuild from, 'partial' when some
     * servers' data couldn't be retrieved ($failed_server_names, as stored, which the message names), and 'success'
     * otherwise
     */
    public static function resultFor($has_servers, $failed_server_names)
    {
        if (!$has_servers) {

            return array('status' => 'no-servers', 'message' => _('There are no servers in the Data Warehouse to rebuild.'));

        }

        if (!empty($failed_server_names)) {

            // server names are stored HTML-escaped (they're typed in DomainMOD), so they're decoded before escaping
            $server_names = array_map(function ($name) {
                return DwDisplay::escape(htmlspecialchars_decode((string) $name, ENT_QUOTES));
            }, $failed_server_names);
            return array('status' => 'partial', 'message' => sprintf(_("The Data Warehouse has been rebuilt, but some data couldn't be retrieved from these servers: %s. Check their details on the Servers page, then rebuild it again."), implode(', ', $server_names)));

        }

        return array('status' => 'success', 'message' => _('The Data Warehouse has been rebuilt.'));
    }

    public function dropDwTables()
    {
        $pdo = $this->deeb->cnxx;
        $pdo->query("DROP TABLE IF EXISTS dw_accounts");
        $pdo->query("DROP TABLE IF EXISTS dw_dns_zones");
        $pdo->query("DROP TABLE IF EXISTS dw_dns_records");
    }

    public function buildFinish($build_start_time_o)
    {
        $pdo = $this->deeb->cnxx;

        list($build_end_time_o, $total_build_time_o) = $this->getBuildTime($build_start_time_o);

        $stmt = $pdo->prepare("
            UPDATE dw_servers
            SET build_status_overall = '1',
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

    public function updateEmpty($empty_assets)
    {
        if ($empty_assets == '1') {

            $this->deeb->cnxx->query("
                UPDATE dw_servers
                SET build_status_overall = '0',
                    build_start_time_overall = '1970-01-01 00:00:00',
                    build_end_time_overall = '1970-01-01 00:00:00',
                    build_time = '0',
                    build_status = '0',
                    build_start_time = '1970-01-01 00:00:00',
                    build_end_time = '1970-01-01 00:00:00',
                    build_time_overall = '0',
                    build_status_overall = '0',
                    dw_accounts = '0',
                    dw_dns_zones = '0',
                    dw_dns_records = '0'");

        }
    }

    public function apiCall($api_call, $host, $protocol, $port, $username, $api_token, $hash, $verify_ssl = 1)
    {
        return $this->apiGet($api_call, $host, $protocol, $port, $username, $api_token, $hash, $verify_ssl);
    }

    // Certificates are verified unless the user has switched verification off for this server (self-signed certificates);
    // servers set to the http protocol are allowed plain HTTP
    public function apiGet($api_call, $host, $protocol, $port, $username, $api_token, $hash, $verify_ssl = 1)
    {
        $query = $protocol . "://" . $host . ":" . $port . $api_call;
        $curl = HttpClient::init($query, 10, 60, (int) $verify_ssl === 1, $protocol === 'http');
        $header = array();
        if ($api_token != "") {
            $header[0] = "Authorization: WHM " . $username . ":" . $api_token;
        } else {
            $header[0] = "Authorization: WHM " . $username . ":" . preg_replace("'(\r|\n)'", "", $hash); // Remove newlines
        }
        curl_setopt($curl, CURLOPT_HTTPHEADER, $header); // Set curl header
        $api_results = HttpClient::exec($curl, 'Data Warehouse server ' . $host);

        return $api_results;
    }

    // A failed request leaves no string to decode, which counts the same as an empty reply
    public function convertToArray($api_result)
    {
        return is_string($api_result) ? json_decode($api_result, true) : null;
    }

} //@formatter:on
