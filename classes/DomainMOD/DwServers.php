<?php
/**
 * /classes/DomainMOD/DwServers.php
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

class DwServers
{
    public $deeb;

    /*
     * After processEachServer(), the servers whose destinations were refused (see OutboundGuard), each array(the stored
     * name, whether the cause was on this server), a list, so two servers with the same name each keep their own:
     * skipped before any request for them started (build_status 2), and stopped after at least one had (build_status 3).
     * Neither is finished with serverFinish().
     */
    public $skipped_servers = array();
    public $stopped_servers = array();

    public function __construct()
    {
        $this->deeb = Database::getInstance();
    }

    /*
     * The warning shown when a server is saved with http: each build sends the server's API token or remote access key
     * in its Authorization header, which http leaves unencrypted. It's a warning rather than a refusal, so a server
     * that only answers on http still works. Empty for any other protocol. $name is the stored (escaped) name.
     */
    public static function httpWarning($protocol, $name)
    {
        if ($protocol !== 'http') return '';
        return sprintf(_('Server %s is saved with http, so its API token or remote access key is sent unencrypted each time the Data Warehouse is built. Use https if the server supports it.'), $name);
    }

    public function get()
    {
        return $this->deeb->cnxx->query("
            SELECT id, `name`, `host`, protocol, `port`, username, api_token, `hash`, verify_ssl
            FROM dw_servers
            ORDER BY `name`")->fetchAll();
    }

    /*
     * Returns the names of the servers whose accounts, zones, or records couldn't be retrieved. Each row's destination
     * (DwBuild::checkServer()'s, from the build's check) goes to its first request, so no second lookup comes between the
     * check and that request. A server whose destination was refused gets no request, and one refused partway makes no
     * more requests: what it imported before stays (see $skipped_servers and $stopped_servers).
     */
    public function processEachServer($result)
    {
        $failed_servers = array();
        $this->skipped_servers = array();
        $this->stopped_servers = array();

        $build = new DwBuild();
        $accounts = new DwAccounts();
        $zones = new DwZones();
        $time = new Time();

        $pdo = $this->deeb->cnxx;
        $stmt = $pdo->prepare("
            UPDATE dw_servers
            SET build_start_time = :build_start_time,
                build_status = '0'
            WHERE id = :id");
        $stmt->bindParam('build_start_time', $bind_build_start_time, \PDO::PARAM_STR);
        $stmt->bindParam('id', $bind_id, \PDO::PARAM_INT);

        foreach ($result as $row) {

            $destination = $row->destination ?? DwBuild::checkServer($row);

            // A name that didn't resolve with private hosts allowed goes on, and its requests fail as before (see
            // DwBuild::unresolved())
            if (!$destination->allowed && !DwBuild::unresolved($destination)) {

                $this->serverRefused($row, false, $destination, '');
                continue;

            }

            $bind_build_start_time = $time->stamp();
            $bind_id = $row->id;
            $stmt->execute();

            // A request has started once it's handed to cURL, whether or not it got an answer (a refusal never is)
            $started = false;

            $api_call = $accounts->getApiCall();
            $api_results = $build->apiCall($api_call, $row->host, $row->protocol, $row->port, $row->username,
                $row->api_token, $row->hash, $row->verify_ssl, $destination);
            if (DwBuild::lastRefusal() !== null) {
                $this->serverRefused($row, $started, DwBuild::lastRefusal(), $bind_build_start_time);
                continue;
            }
            $started = DwBuild::lastSent();
            $accounts_retrieved = $accounts->insertAccounts($api_results, $row->id);

            $api_call = $zones->getApiCall();
            $api_results = $build->apiCall($api_call, $row->host, $row->protocol, $row->port, $row->username,
                $row->api_token, $row->hash, $row->verify_ssl);
            if (DwBuild::lastRefusal() !== null) {
                $this->serverRefused($row, $started, DwBuild::lastRefusal(), $bind_build_start_time);
                continue;
            }
            $started = $started || DwBuild::lastSent();
            $zones_retrieved = $zones->insertZones($api_results, $row->id);

            $result_zones = $zones->getInsertedZones($row->id);
            $records_retrieved = $zones->processEachZone($result_zones, $row->id, $row->protocol, $row->host, $row->port,
                $row->username, $row->api_token, $row->hash, $row->verify_ssl);
            if (DwBuild::lastRefusal() !== null) {
                $this->serverRefused($row, $started, DwBuild::lastRefusal(), $bind_build_start_time);
                continue;
            }
            $this->serverFinish($row->id, $bind_build_start_time);

            if (!$accounts_retrieved || !$zones_retrieved || !$records_retrieved) {
                $failed_servers[] = $row->name;
            }

        }

        return $failed_servers;
    }

    /*
     * Records a server whose destination was refused, with no serverFinish(): Skipped (build_status 2) when no request for
     * it had started, with its start and end times put back to the reset values, so its Last Build shows no time, or
     * Stopped (3) when one had, with its start time kept and its end and build times recorded, as serverFinish() would
     * record them. has_ever_been_built keeps its value either way.
     */
    protected function serverRefused($row, $started, OutboundDestination $refusal, $build_start_time)
    {
        $local = $refusal->isServerProblem();
        $pdo = $this->deeb->cnxx;

        if (!$started) {

            $this->skipped_servers[] = array($row->name, $local);
            $stmt = $pdo->prepare("
                UPDATE dw_servers
                SET build_status = '2',
                    build_start_time = '1970-01-01 00:00:00',
                    build_end_time = '1970-01-01 00:00:00',
                    build_time = '0'
                WHERE id = :server_id");

        } else {

            $this->stopped_servers[] = array($row->name, $local);
            list($build_end_time, $total_build_time) = (new DwBuild())->getBuildTime($build_start_time);
            $stmt = $pdo->prepare("
                UPDATE dw_servers
                SET build_status = '3',
                    build_end_time = :build_end_time,
                    build_time = :total_build_time
                WHERE id = :server_id");
            $stmt->bindValue('build_end_time', $build_end_time, \PDO::PARAM_STR);
            $stmt->bindValue('total_build_time', $total_build_time, \PDO::PARAM_INT);

        }

        $stmt->bindValue('server_id', (int) $row->id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    public function serverFinish($server_id, $build_start_time)
    {
        $pdo = $this->deeb->cnxx;

        $build = new DwBuild();

        list($build_end_time, $total_build_time) = $build->getBuildTime($build_start_time);

        $stmt = $pdo->prepare("
            UPDATE dw_servers
            SET build_status = '1',
                build_end_time = :build_end_time,
                build_time = :total_build_time,
                has_ever_been_built = '1'
            WHERE id = :server_id");
        $stmt->bindValue('build_end_time', $build_end_time, \PDO::PARAM_STR);
        $stmt->bindValue('total_build_time', $total_build_time, \PDO::PARAM_INT);
        $stmt->bindValue('server_id', $server_id, \PDO::PARAM_INT);
        $stmt->execute();

    }

} //@formatter:on
