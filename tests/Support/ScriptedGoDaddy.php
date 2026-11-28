<?php
/**
 * /tests/Support/ScriptedGoDaddy.php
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

use DomainMOD\GoDaddy;

/*
 * GoDaddy with no network: apiCall() answers from a script of response bodies in order (a string, or a callable given
 * the URL), and records each URL it's asked for. getDomainList() and getApiUrl() run for real.
 */
class ScriptedGoDaddy extends GoDaddy
{
    public $responses = array();
    public $urls = array();

    /*
     * A page of the domain list as GoDaddy sends it: one record from tests/Fixtures/GoDaddy/domain-list-item.json (the
     * shape of GET /v1/domains' DomainSummary, with example values) for each name, in order
     */
    public static function listPage(array $names)
    {
        $item = json_decode(file_get_contents(dirname(__DIR__) . '/Fixtures/GoDaddy/domain-list-item.json'), true);
        $page = array();
        foreach ($names as $n => $name) {
            $item['domain'] = $name;
            $item['domainId'] = 1000000 + $n;
            $page[] = $item;
        }
        return json_encode($page);
    }

    public function apiCall($api_key, $api_secret, $full_url)
    {
        $this->urls[] = $full_url;
        if (!$this->responses) throw new \RuntimeException('No scripted response left for ' . $full_url);
        $response = array_shift($this->responses);
        return is_callable($response) ? $response($full_url) : $response;
    }

} //@formatter:on
