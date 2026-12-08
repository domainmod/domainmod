<?php
/**
 * /tests/Support/ScriptedGandi.php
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

use DomainMOD\Gandi;

// Gandi with no network: apiCall() answers from a script (see ScriptedCalls). getDomainList() runs for real.
class ScriptedGandi extends Gandi
{
    use ScriptedCalls;

    // A page of GET /v5/domain/domains as Gandi documents it (a list of domains), with example values
    public static function listPage(array $names)
    {
        $page = array();
        foreach ($names as $n => $name) {
            $page[] = array('fqdn' => $name, 'fqdn_unicode' => $name, 'id' => 'id-' . $n, 'tld' => 'com',
                'autorenew' => false, 'dates' => array('registry_ends_at' => '2030-01-01T00:00:00Z'));
        }
        return json_encode($page);
    }

    public function apiCall($full_url, $api_key)
    {
        return $this->nextResponse($full_url);
    }

} //@formatter:on
