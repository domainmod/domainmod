<?php
/**
 * /tests/Support/ScriptedAboveCom.php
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

use DomainMOD\AboveCom;

// Above.com with no network: apiCall() answers from a script (see ScriptedCalls). getDomainList() runs for real.
class ScriptedAboveCom extends AboveCom
{
    use ScriptedCalls;

    /*
     * A page of the domain list as Above.com documents it (<results code="100"><domains total=...><r domain=...>),
     * with example values. $total null leaves the total attribute out.
     */
    public static function listPage(array $names, $offset = 0, $total = null)
    {
        $xml = '<?xml version="1.0"?><results code="100"><domains' . ($total !== null ? ' total="' . htmlspecialchars((string) $total, ENT_XML1) . '"' : '')
            . ' offset="' . (int) $offset . '" limit="1000" sort_by="domain" order="ASC">';
        foreach ($names as $name) {
            $xml .= '<r domain="' . htmlspecialchars($name, ENT_XML1) . '"><expiry>2030-01-01 00:00:00</expiry>'
                . '<dns1>ns1.example.com</dns1><dns2>ns2.example.com</dns2><privacy>off</privacy>'
                . '<autorenew>off</autorenew><status>ok</status></r>';
        }
        return $xml . '</domains></results>';
    }

    public function apiCall($full_url)
    {
        return $this->nextResponse($full_url);
    }

} //@formatter:on
