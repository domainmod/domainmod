<?php
/**
 * /tests/Support/ScriptedDnSimple.php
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
namespace DomainMOD\Tests\Support;

use DomainMOD\DnSimple;

// DNSimple with no network: apiCall() answers from a script (see ScriptedCalls). getDomainList() runs for real.
class ScriptedDnSimple extends DnSimple
{
    use ScriptedCalls;

    /*
     * A page of GET /v2/:account/domains as DNSimple sends it ({data, pagination}, the shape its sandbox gave on
     * 2026-12-07), with example values. $total_entries is the account's total, and null leaves the pagination object
     * out.
     */
    public static function listPage(array $names, $page, $total_entries)
    {
        $data = array();
        foreach ($names as $n => $name) {
            $data[] = array('id' => 1000 + $n, 'account_id' => 1, 'name' => $name, 'unicode_name' => $name,
                'state' => 'registered', 'auto_renew' => false, 'private_whois' => false, 'expires_on' => '2030-01-01');
        }
        $body = array('data' => $data);
        if ($total_entries !== null) {
            $body['pagination'] = array('current_page' => $page, 'per_page' => 100, 'total_entries' => $total_entries,
                'total_pages' => is_int($total_entries) ? (int) ceil($total_entries / 100) : 1);
        }
        return json_encode($body);
    }

    public function apiCall($api_key, $full_url)
    {
        return $this->nextResponse($full_url);
    }

} //@formatter:on
