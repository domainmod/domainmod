<?php
/**
 * /tests/Support/ScriptedSiteHost.php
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

use DomainMOD\SiteHost;

// SiteHost with no network: apiCall() answers from a script (see ScriptedCalls). getDomainList() runs for real.
class ScriptedSiteHost extends SiteHost
{
    use ScriptedCalls;

    /*
     * A page of /srs/list_domains as SiteHost documents it ({return: {data, total_items, current_items, current_page,
     * total_pages}, msg, status}, with the numbers as strings), with example values. $total_items null leaves
     * total_items out.
     */
    public static function listPage(array $names, $page, $total_pages, $total_items = null)
    {
        $data = array();
        foreach ($names as $n => $name) {
            $data[] = array('domain_id' => (string) (1000 + $n), 'domain' => $name, 'state' => 'Active', 'api' => 'NZRS',
                'locked' => '0', 'private' => '0', 'pending' => '0', 'dateregistered' => '2020-01-01 00:00:00',
                'datebilleduntil' => '2030-01-01 00:00:00', 'autorenew_term' => '12');
        }
        $return = array('data' => $data);
        if ($total_items !== null) $return['total_items'] = (string) $total_items;
        $return += array('current_items' => (string) count($names), 'current_page' => (string) $page, 'total_pages' => (string) $total_pages);
        return json_encode(array('return' => $return, 'msg' => 'Successful', 'status' => true));
    }

    public function apiCall($full_url)
    {
        return $this->nextResponse($full_url);
    }

} //@formatter:on
