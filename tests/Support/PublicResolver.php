<?php
/**
 * /tests/Support/PublicResolver.php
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

use DomainMOD\OutboundGuard;

/*
 * A stand-in for DNS in tests whose requests go through OutboundGuard but never reach the network (Rdap::$test_fetch,
 * Sso::$fetcher): it answers every host's A lookup with one public address, and its AAAA lookup with none, so the
 * guard's checks run as they do for real. $hosts can map a host to its own addresses (both families in one list).
 */
class PublicResolver
{
    const ADDRESS = '93.184.216.34';

    public static function install(array $hosts = array())
    {
        OutboundGuard::$test_resolve = function ($host, $type) use ($hosts) {
            $addresses = $hosts[$host] ?? array(self::ADDRESS);
            return array_values(array_filter($addresses, function ($address) use ($type) {
                return (strpos($address, ':') !== false) === ($type === 'AAAA');
            }));
        };
    }

    public static function uninstall()
    {
        OutboundGuard::reset();
    }

} //@formatter:on
