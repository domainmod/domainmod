<?php
/**
 * /tests/Support/ScriptedNameCom.php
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

use DomainMOD\NameCom;

// Name.com with no network: apiCall() answers from a script (see ScriptedCalls). getDomainList() runs for real.
class ScriptedNameCom extends NameCom
{
    use ScriptedCalls;

    /*
     * A page of GET /v4/domains as Name.com documents it ({domains, nextPage, lastPage, totalCount}, with nextPage and
     * lastPage only when another page follows), with example values. $next_page null leaves nextPage and lastPage out.
     */
    public static function listPage(array $names, $next_page = null, $last_page = null)
    {
        $domains = array();
        foreach ($names as $name) {
            $domains[] = array('domainName' => $name, 'locked' => true, 'autorenewEnabled' => false,
                'expireDate' => '2030-01-01T00:00:00Z', 'createDate' => '2020-01-01T00:00:00Z');
        }
        $body = array('domains' => $domains);
        if ($next_page !== null) $body += array('nextPage' => $next_page, 'lastPage' => $last_page);
        return json_encode($body + array('totalCount' => count($names)));
    }

    public function apiCall($full_url, $account_username, $api_key)
    {
        return $this->nextResponse($full_url);
    }

} //@formatter:on
