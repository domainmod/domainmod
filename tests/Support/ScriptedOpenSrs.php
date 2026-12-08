<?php
/**
 * /tests/Support/ScriptedOpenSrs.php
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

use DomainMOD\OpenSrs;

// OpenSRS with no network: apiCall() answers from a script (see ScriptedCalls), and records each request's XML in
// $urls. getDomainList() runs for real.
class ScriptedOpenSrs extends OpenSrs
{
    use ScriptedCalls;

    /*
     * A page of GET_DOMAINS_BY_EXPIREDATE's reply in the shape of OpenSRS's documented example (page, total, and
     * remainder, then exp_domains), with example values. A null $page, $total, or $remainder leaves that item out.
     */
    public static function listPage(array $names, $page = 1, $total = null, $remainder = 0)
    {
        $items = '';
        if ($page !== null) $items .= "            <item key=\"page\">$page</item>\n";
        if ($total !== null) $items .= "            <item key=\"total\">$total</item>\n";
        if ($remainder !== null) $items .= "            <item key=\"remainder\">$remainder</item>\n";
        $items .= "            <item key=\"exp_domains\">\n              <dt_array>\n";
        foreach (array_values($names) as $n => $name) {
            $items .= "                <item key=\"$n\">\n                  <dt_assoc>\n"
                . '                    <item key="name">' . htmlspecialchars($name, ENT_XML1) . "</item>\n"
                . "                    <item key=\"expiredate\">2030-01-01 00:00:00</item>\n"
                . "                    <item key=\"f_let_expire\">N</item>\n"
                . "                    <item key=\"f_auto_renew\">N</item>\n"
                . "                  </dt_assoc>\n                </item>\n";
        }
        $items .= "              </dt_array>\n            </item>\n";
        return "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"no\"?>\n<!DOCTYPE OPS_envelope SYSTEM \"ops.dtd\">\n"
            . "<OPS_envelope>\n  <header>\n    <version>0.9</version>\n  </header>\n  <body>\n    <data_block>\n      <dt_assoc>\n"
            . "        <item key=\"protocol\">XCP</item>\n        <item key=\"object\">DOMAIN</item>\n"
            . "        <item key=\"action\">REPLY</item>\n        <item key=\"is_success\">1</item>\n"
            . "        <item key=\"attributes\">\n          <dt_assoc>\n" . $items . "          </dt_assoc>\n        </item>\n"
            . "        <item key=\"response_code\">200</item>\n        <item key=\"response_text\">Command successful</item>\n"
            . "      </dt_assoc>\n    </data_block>\n  </body>\n</OPS_envelope>\n";
    }

    public function apiCall($xml, $account_username, $api_key)
    {
        return $this->nextResponse($xml);
    }

} //@formatter:on
