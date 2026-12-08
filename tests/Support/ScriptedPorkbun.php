<?php
/**
 * /tests/Support/ScriptedPorkbun.php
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

use DomainMOD\Porkbun;

/*
 * Porkbun with no network: apiCall() answers from a script (see ScriptedCalls), and records each call's JSON body as
 * requestBody() builds it, decoded. getDomainList(), getFullInfo(), and requestBody() run for real.
 */
class ScriptedPorkbun extends Porkbun
{
    use ScriptedCalls;

    public $bodies = array();

    // A page of POST /domain/listAll as Porkbun documents it ({status, count, domains}), with example values
    public static function listPage(array $names)
    {
        $domains = array();
        foreach ($names as $name) {
            $domains[] = array('domain' => $name, 'status' => 'ACTIVE', 'tld' => substr($name, strpos($name, '.') + 1),
                'createDate' => '2020-01-01 00:00:00', 'expireDate' => '2030-01-01 00:00:00', 'securityLock' => 1,
                'whoisPrivacy' => 1, 'autoRenew' => 0, 'notLocal' => 0);
        }
        return json_encode(array('status' => 'SUCCESS', 'count' => count($domains), 'domains' => $domains));
    }

    public function apiCall($api_key, $api_secret, $full_url, $fields = array())
    {
        $this->bodies[] = json_decode($this->requestBody($api_key, $api_secret, $fields), true);
        return $this->nextResponse($full_url);
    }

} //@formatter:on
