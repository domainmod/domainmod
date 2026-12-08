<?php
/**
 * /tests/Support/ScriptedNamecheap.php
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

use DomainMOD\Namecheap;

// Namecheap with no network: apiCall() answers from a script (see ScriptedCalls). getDomainList() runs for real.
class ScriptedNamecheap extends Namecheap
{
    use ScriptedCalls;

    /*
     * A page of namecheap.domains.getList as Namecheap documents it (<DomainGetListResult> with a <Domain> element for
     * each domain, and <Paging> with TotalItems, CurrentPage, and PageSize), with example values. $total null leaves
     * Paging out.
     */
    public static function listPage(array $names, $page = 1, $total = null)
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="OK" xmlns="http://api.namecheap.com/xml.response">'
            . '<Errors /><Warnings /><RequestedCommand>namecheap.domains.getList</RequestedCommand>'
            . '<CommandResponse Type="namecheap.domains.getList"><DomainGetListResult>';
        foreach ($names as $n => $name) {
            $xml .= '<Domain ID="' . (1000 + $n) . '" Name="' . htmlspecialchars($name, ENT_XML1) . '" User="user" Created="01/01/2020"'
                . ' Expires="01/01/2030" IsExpired="false" IsLocked="false" AutoRenew="false" WhoisGuard="ENABLED" IsPremium="false" IsOurDNS="true" />';
        }
        $xml .= '</DomainGetListResult>';
        if ($total !== null) {
            $xml .= '<Paging><TotalItems>' . htmlspecialchars((string) $total, ENT_XML1) . '</TotalItems><CurrentPage>' . (int) $page
                . '</CurrentPage><PageSize>100</PageSize></Paging>';
        }
        return $xml . '</CommandResponse><Server>WEB1</Server><GMTTimeDifference>--5:00</GMTTimeDifference><ExecutionTime>0.01</ExecutionTime></ApiResponse>';
    }

    public function apiCall($full_url)
    {
        return $this->nextResponse($full_url);
    }

} //@formatter:on
