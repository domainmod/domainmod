<?php
/**
 * /tests/Support/ScriptedEnom.php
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

use DomainMOD\Enom;

// eNom with no network: apiCall() answers from a script (see ScriptedCalls). getDomainList() runs for real.
class ScriptedEnom extends Enom
{
    use ScriptedCalls;

    /*
     * A page of AdvancedDomainSearch as eNom documents it (<DomainSearch> with TotalResults and <Domains><Domain>),
     * with example values. $total null leaves TotalResults out.
     */
    public static function listPage(array $names, $start_position = 1, $total = null)
    {
        $xml = '<?xml version="1.0"?><interface-response><DomainSearch>'
            . ($total !== null ? '<TotalResults>' . htmlspecialchars((string) $total, ENT_XML1) . '</TotalResults>' : '')
            . '<StartPosition>' . (int) $start_position . '</StartPosition><NextPosition>' . ((int) $start_position + count($names)) . '</NextPosition><Domains>';
        foreach ($names as $n => $name) {
            list($sld, $tld) = explode('.', $name, 2);
            $xml .= '<Domain><DomainNameID>' . (1000 + $n) . '</DomainNameID><SLD>' . $sld . '</SLD><TLD>' . $tld . '</TLD>'
                . '<AutoRenew>0</AutoRenew><ExpDate>1/1/2030</ExpDate></Domain>';
        }
        return $xml . '</Domains></DomainSearch><ErrCount>0</ErrCount></interface-response>';
    }

    public function apiCall($full_url)
    {
        return $this->nextResponse($full_url);
    }

} //@formatter:on
