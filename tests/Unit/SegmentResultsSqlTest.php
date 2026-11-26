<?php
/**
 * /tests/Unit/SegmentResultsSqlTest.php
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

use DomainMOD\Hosting;
use DomainMOD\Segment;
use DomainMOD\Tests\Support\FakeDatabase;
use PHPUnit\Framework\TestCase;

// The segment results lists' query lists every domain its summary counts, without a database
class SegmentResultsSqlTest extends TestCase
{
    // Whether hosting is available is kept per connection for the request, so each test starts without it
    protected function setUp(): void
    {
        Hosting::forgetAvailability();
    }

    protected function tearDown(): void
    {
        Hosting::forgetAvailability();
    }

    public function testEachListReadsItsOwnFlag()
    {
        $this->assertStringContainsString("AND inactive = '1'", Segment::resultsSql('inactive'));
        $this->assertStringContainsString("AND filtered = '1'", Segment::resultsSql('filtered'));
    }

    public function testAnUnknownTypeFallsBackToInactive()
    {
        $this->assertSame(Segment::resultsSql('inactive'), Segment::resultsSql("missing' OR '1"));
    }

    public function testOnlyDomainsAreRequired()
    {
        foreach (array('inactive', 'filtered') as $type) {
            $sql = preg_replace('/\s+/', ' ', Segment::resultsSql($type));
            $from = substr($sql, strpos($sql, ' FROM '), strpos($sql, ' WHERE ') - strpos($sql, ' FROM '));

            // A domain without a fee, category, DNS profile, IP address, or account (an inner join) was left out
            $this->assertStringStartsWith(' FROM domains AS d LEFT JOIN', $from);
            $this->assertStringNotContainsString(',', $from);
            $this->assertSame(0, preg_match('/(?<!LEFT) JOIN/', $from));
            foreach (array('registrar_accounts AS ra', 'registrars AS r', 'owners AS o', 'fees AS f',
                         'currency_conversions AS cc', 'categories AS cat', 'dns ON', 'ip_addresses AS ip') as $table) {
                $this->assertStringContainsString('LEFT JOIN ' . $table, $from);
            }

            // The user's conversion is part of the join, or a domain without a fee would drop out again
            $this->assertStringContainsString('AND cc.user_id = :user_id', $from);
            $this->assertStringNotContainsString('user_id', substr($sql, strpos($sql, ' WHERE ')));

            // Domains no longer name a hosting provider
            $this->assertStringNotContainsString('hosting_id', $sql);
            $this->assertStringNotContainsString('hosting AS h', $sql);
        }
    }

    // The results join no hosting table, before or after the 4.28.0 update: a domain's hosting services are link rows
    // (DomainHostingLinks), added to each chunk's rows for the Hosting Services column (see Segment::resultsRows())
    public function testTheResultsJoinNoHostingTable()
    {
        foreach (array('4.26.0', '4.27.0', '4.28.0', new \PDOException('no settings table')) as $answer) {
            Hosting::forgetAvailability();
            \DomainMOD\DomainHostingLinks::forgetAvailability();
            $sql = Segment::resultsSql('inactive', new FakeDatabase(array('SELECT db_version' => $answer)));
            $this->assertStringNotContainsString('hs.', $sql);
            $this->assertStringNotContainsString('hosting', $sql);
            $this->assertStringNotContainsString('service_id', $sql);
        }
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Segment.php');
        $this->assertStringContainsString("\$links = (new DomainHostingLinks(\$pdo))->forDomains(array_column(\$rows, 'id'));", $source);
    }
} //@formatter:on
