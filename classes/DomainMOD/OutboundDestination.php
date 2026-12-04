<?php
/**
 * /classes/DomainMOD/OutboundDestination.php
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
namespace DomainMOD;

/*
 * What OutboundGuard::check() decided for one destination: allowed, with the checked addresses (in the resolver's
 * order) that are the only ones the request may use, or refused, with the reason. Either way it holds the host in its
 * normalized form, which is what's stored and what the request is built from.
 */
class OutboundDestination
{
    public $allowed = false;
    public $reason = '';      // why it was refused (see OutboundGuard::check()), or ''
    public $local = false;    // whether the refusal comes from this server (its settings or its libcurl), not the destination
    public $detail = '';      // for a guard option cURL refused, the option's name
    public $rule = '';
    public $host = '';        // lowercase ASCII, trailing dot kept, or an IP literal's address without brackets
    public $port = 0;
    public $addresses = array();
    public $literal = false;  // whether the host is an IP literal, which needs no pin
    public $exception = false; // whether the host and port matched one of the operator's exceptions

    public function refuse($reason, $local = false, $detail = '')
    {
        $this->allowed = false;
        $this->reason = $reason;
        $this->local = $local;
        $this->detail = $detail;
        $this->addresses = array();
        return $this;
    }

    // Whether a refusal's cause is on this server (an unreadable $blocked_ranges, an old libcurl, a guard option cURL
    // refused, a connected-address abort, or TLS without stream_socket_client()), so messages say so. An address in
    // $blocked_ranges is the operator's rule working as meant, so it isn't one, although lookups treat it as local.
    public function isServerProblem()
    {
        return !$this->allowed && in_array($this->reason, OutboundGuard::SERVER_CAUSES, true);
    }

    // The host as it goes in a URL: an IPv6 literal in brackets, anything else as it is
    public function urlHost()
    {
        return ($this->literal && strpos($this->host, ':') !== false) ? '[' . $this->host . ']' : $this->host;
    }

    /*
     * The CURLOPT_RESOLVE entries that pin the checked addresses: "host:port:address,address", each IPv6 address in
     * brackets, so cURL never looks the name up again and can still fall back from one address to the next. A name
     * with a trailing dot gets an entry for each spelling, with and without it, since libcurl versions differ in which
     * one they look up. An IP literal needs none.
     */
    public function pinFor()
    {
        if (!$this->allowed || $this->literal || !$this->addresses) return array();

        $addresses = array_map(function ($address) {
            return strpos($address, ':') !== false ? '[' . $address . ']' : $address;
        }, $this->addresses);
        $list = implode(',', $addresses);

        $names = array($this->host);
        if (substr($this->host, -1) === '.') $names[] = substr($this->host, 0, -1);

        return array_map(function ($name) use ($list) {
            return $name . ':' . $this->port . ':' . $list;
        }, $names);
    }

    // The first checked address, for a socket connection (in brackets for IPv6 when $bracketed)
    public function firstAddress($bracketed = false)
    {
        $address = (string) ($this->addresses[0] ?? '');
        return ($bracketed && strpos($address, ':') !== false) ? '[' . $address . ']' : $address;
    }

    // Whether an address (as cURL reports the one it connected to) is one of the checked ones
    public function holds($address)
    {
        $packed = OutboundGuard::pack((string) $address);
        if ($packed === null) return false;
        foreach ($this->addresses as $checked) {
            if (OutboundGuard::pack($checked) === $packed) return true;
        }
        return false;
    }

} //@formatter:on
