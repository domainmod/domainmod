<?php
/**
 * /tests/Support/ScriptedCalls.php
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

/*
 * A registrar class's API calls with no network, for its scripted stand-in: each call is answered from a script of
 * response bodies in order (a string, or a callable given the URL), and each URL asked for is recorded.
 */
trait ScriptedCalls
{
    public $responses = array();
    public $urls = array();

    protected function nextResponse($full_url)
    {
        $this->urls[] = $full_url;
        if (!$this->responses) throw new \RuntimeException('No scripted response left for ' . $full_url);
        $response = array_shift($this->responses);
        return is_callable($response) ? $response($full_url) : $response;
    }

} //@formatter:on
