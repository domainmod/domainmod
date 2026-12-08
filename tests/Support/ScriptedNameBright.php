<?php
/**
 * /tests/Support/ScriptedNameBright.php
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

use DomainMOD\NameBright;

/*
 * NameBright with no network: apiCall() answers the access token call itself, and the domain list's pages from a
 * script (see ScriptedCalls). getDomainList() runs for real.
 */
class ScriptedNameBright extends NameBright
{
    use ScriptedCalls;

    /*
     * A page of GET rest/account/domains in the shape NameBright sends ({ResultsTotal, CurrentPage, Domains}), with
     * example values. $total null leaves ResultsTotal out.
     */
    public static function listPage(array $names, $page = 1, $total = null)
    {
        $domains = array();
        foreach ($names as $name) {
            $domains[] = array('DomainName' => $name, 'Status' => 'Active', 'ExpirationDate' => '2030-01-01T00:00:00',
                'AutoRenew' => false, 'Locked' => true);
        }
        $body = array('CurrentPage' => $page, 'Domains' => $domains);
        if ($total !== null) $body = array('ResultsTotal' => $total) + $body;
        return json_encode($body);
    }

    public function apiCall($full_url, $post_fields, $access_token, $command)
    {
        if ($command == 'accesstoken') return json_encode(array('access_token' => 'token', 'expires_in' => 1800));
        return $this->nextResponse($full_url);
    }

} //@formatter:on
