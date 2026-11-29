<?php
/**
 * /tests/Unit/SslFindCheckedMessageTest.php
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
namespace DomainMOD\Tests\Unit;

use DomainMOD\SslFind;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * Run Now's summary for Find Missing SSL Certificates names only what the run checked (SslFind::checkedMessage()):
 * 5.0.0's first build said "2 domains and subdomains checked." whenever subdomains were on, even when only domains were
 * checked.
 */
class SslFindCheckedMessageTest extends TestCase
{
    public static function runs()
    {
        return array(
            'domains only' => array(2, 0, '2 domains checked.'),
            'domains only, with subdomains in use' => array(2, 0, '2 domains checked.', true),
            // Nothing checked (such as a run that only put a subdomain off) names both while subdomains are in use
            'nothing, with subdomains in use' => array(0, 0, '0 domains and subdomains checked.', true),
            'one domain' => array(1, 0, '1 domain checked.'),
            'nothing' => array(0, 0, '0 domains checked.'),
            'subdomains only' => array(3, 3, '3 subdomains checked.'),
            'one subdomain' => array(1, 1, '1 subdomain checked.'),
            'both' => array(5, 2, '5 domains and subdomains checked.'),
            'thousands' => array(1200, 0, '1,200 domains checked.'),
        );
    }

    #[DataProvider('runs')]
    public function testTheSummaryNamesWhatWasChecked($checked, $subdomains, $expected, $subdomains_available = false)
    {
        $find = Instance::withoutConstructor(SslFind::class, array('checked_subdomains' => $subdomains));
        $this->assertSame($expected, $find->checkedMessage($checked, $subdomains_available));
    }

    // Each run counts its own subdomains, from zero
    public function testEachRunCountsItsSubdomainsAfresh()
    {
        $class = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/SslFind.php');
        $run = substr($class, strpos($class, 'public function run($run_now = false)'), 400);
        $this->assertStringContainsString('$this->checked_subdomains = 0;', $run);
        // Counted only in findSubdomain(), once for each place it counts a subdomain as checked
        $start = strpos($class, 'protected function findSubdomain(');
        $subdomain = substr($class, $start, strpos($class, "\n    protected function ", $start + 1) - $start);
        $this->assertSame(substr_count($subdomain, "\$summary['checked']++;"), substr_count($subdomain, '$this->checked_subdomains++;'));
        $this->assertSame(2, substr_count($subdomain, '$this->checked_subdomains++;'));
        $this->assertSame(2, substr_count($class, '$this->checked_subdomains++;'));
    }
}
