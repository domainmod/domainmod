<?php
/**
 * /tests/Unit/HostingFiltersTest.php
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

use DomainMOD\Database;
use DomainMOD\DomainHostingLinks;
use DomainMOD\HostingFilters;
use DomainMOD\HostingList;
use DomainMOD\ListQuery;
use DomainMOD\Tests\Support\FakeDatabase;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\QuotingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The Hosting Services list's Auto-Renewal and Linked Domains filters (HostingFilters): their values, labels, and SQL,
 * and every place on the list they have to reach. Their rows are checked against a database before a release, not here.
 */
class HostingFiltersTest extends TestCase
{
    // Linked Domains reads a domain's hosting links, which come with the 4.28.0 update, so the shared database is one at
    // that version unless a test says otherwise
    protected function setUp(): void
    {
        self::sharedDatabaseAt('4.28.0');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, null);
        DomainHostingLinks::forgetAvailability();
    }

    private static function sharedDatabaseAt($version)
    {
        DomainHostingLinks::forgetAvailability();
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, Instance::withoutConstructor(Database::class,
            array('cnxx' => new FakeDatabase(array('SELECT db_version' => $version)))));
    }

    // Before the 4.28.0 update, Linked Domains isn't available, so a bookmarked value is no filter
    public function testLinkedDomainsNeedsTheUpdate()
    {
        self::sharedDatabaseAt('4.27.0');
        $this->assertFalse(HostingFilters::isAvailable('linked'));
        $this->assertTrue(HostingFilters::isAvailable('autorenew'));
        $this->assertSame('', HostingFilters::normalize('linked', 'has'));
        $this->assertSame('', HostingFilters::condition('linked', 'has'));
        $this->assertSame('off', HostingFilters::normalize('autorenew', 'off'));
        $source = $this->source('hosting/index.php');
        $menu = strpos($source, "\$form->showDropdownTop('linked',");
        $this->assertStringContainsString("if (DomainMOD\\HostingFilters::isAvailable('linked')) {", substr($source, $menu - 300, 300));
    }

    private function source($path)
    {
        return file_get_contents(DIR_ROOT . '/' . $path);
    }

    public function testEveryValueHasALabelAndACondition()
    {
        foreach (HostingFilters::FILTERS as $key => $values) {
            $this->assertSame($values, array_keys(HostingFilters::filterChoices($key)), $key);
            $this->assertNotSame('', HostingFilters::name($key));
            $this->assertTrue(HostingFilters::isAvailable($key));
            foreach ($values as $value) {
                $condition = HostingFilters::condition($key, $value);
                $this->assertStringStartsWith(' AND ', $condition, $key . ' ' . $value);
                $this->assertStringEndsWith(' ', $condition);
                $this->assertStringNotContainsString(':', $condition);
                // Nothing but the hosting service table's alias from outside its own subquery
                preg_match_all('/\b([a-z]+)\.[a-z_]+/', $condition, $aliases);
                $this->assertEmpty(array_diff(array_unique($aliases[1]), array('hs', 'fd', 'fdh')), $condition);
            }
        }
        $this->assertFalse(HostingFilters::isAvailable('other'));
        // Each choice's label, so the menu, the chips, and Export say what the filter does
        $this->assertSame(array('on' => 'On', 'off' => 'Off'), HostingFilters::filterChoices('autorenew'));
        $this->assertSame(array('has' => 'Has Domains', 'none' => 'None'), HostingFilters::filterChoices('linked'));
    }

    public function testTheConditions()
    {
        $this->assertSame(" AND hs.autorenew = '1' ", HostingFilters::condition('autorenew', 'on'));
        // As the edit page's switch reads it, anything but 1 is off
        $this->assertSame(" AND hs.autorenew <> '1' ", HostingFilters::condition('autorenew', 'off'));
        // Any linked domain, whatever its status, as the service's Domains card lists them (a leftover link row for a
        // domain that's gone never counts)
        $exists = "EXISTS (SELECT 1 FROM domain_hosting_services AS fdh JOIN domains AS fd ON fd.id = fdh.domain_id WHERE fdh.service_id = hs.id) ";
        $this->assertSame(" AND " . $exists, HostingFilters::condition('linked', 'has'));
        $this->assertSame(" AND NOT " . $exists, HostingFilters::condition('linked', 'none'));
    }

    public function testOnlyKnownValuesAreFilters()
    {
        $this->assertSame('off', HostingFilters::normalize('autorenew', 'off'));
        $this->assertSame('none', HostingFilters::normalize('linked', 'none'));
        foreach (array('', '0', '1', 'On', 'has', "on' OR 1=1", array('on'), null, 1, true) as $value) {
            $this->assertSame('', HostingFilters::normalize('autorenew', $value));
            $this->assertSame('', HostingFilters::condition('autorenew', $value));
        }
        $this->assertSame('', HostingFilters::normalize('linked', 'on'));
        $this->assertSame('', HostingFilters::condition('other', 'on'));
    }

    public function testTheListAndItsMenusTakeThem()
    {
        $list = new HostingList(new QuotingPdo(), 1, array());
        $state = HostingList::normalizeState(array('autorenew' => 'off', 'linked' => 'has', 'hid' => '3'));
        $this->assertSame(array('off', 'has'), array($state['autorenew'], $state['linked']));
        $parts = $list->filterParts($state, '', '', '');
        foreach (array('autorenew' => 'off', 'linked' => 'has') as $key => $value) {
            $this->assertSame(HostingFilters::condition($key, $value), $parts[$key . '_string'], $key);
            $this->assertStringContainsString($parts[$key . '_string'], HostingList::filterSql($parts));
            // Each menu leaves out only its own filter
            $this->assertStringNotContainsString($parts[$key . '_string'], HostingList::filterSqlWithout($parts, $key));
            $this->assertStringContainsString($parts[$key . '_string'], HostingList::filterSqlWithout($parts, 'hid'));
        }
        // An older caller's state without them still works
        $this->assertSame('', $list->filterParts(array_diff_key($state, HostingFilters::FILTERS), '', '', '')['linked_string']);
    }

    // Every fragment filterParts() makes is joined by filterSql(), so a filter can't be left out of the list or the menus
    public function testEveryFragmentIsJoined()
    {
        $list = new HostingList(new QuotingPdo(), 1, array());
        $parts = $list->filterParts(HostingList::normalizeState(array('oid' => '1', 'hid' => '3', 'hpaid' => '4', 'htid' => '5',
            'hterm' => '3', 'hipid' => '6', 'hcid' => '7', 'autorenew' => 'on', 'linked' => 'none')), 'shop', '2026-01-01', '2026-12-31');
        foreach ($parts as $key => $part) {
            $this->assertNotSame('', $part, $key);
            $this->assertSame(1, substr_count(HostingList::filterSql($parts), $part), $key);
        }
    }

    public function testTheEndpointTakesSingleValues()
    {
        $endpoint = $this->source('hosting/list-data.php');
        $merge = strpos($endpoint, '$single_keys = array_merge($single_keys, array_keys(DomainMOD\HostingFilters::FILTERS));');
        $this->assertNotFalse($merge);
        $this->assertLessThan(strpos($endpoint, 'requestShapeOk($_GET, $single_keys)'), $merge);
        $this->assertFalse(ListQuery::requestShapeOk(array('linked' => array('has')), array('linked')));
    }

    public function testEveryPartOfTheListPageHasThem()
    {
        $source = $this->source('hosting/index.php');
        foreach (array_keys(HostingFilters::FILTERS) as $key) {
            $this->assertStringContainsString("$" . $key . " = DomainMOD\\HostingFilters::normalize('" . $key . "', \$_REQUEST['" . $key . "'] ?? '');", $source);
            $this->assertStringContainsString("'" . $key . "' => $" . $key, $source);
            $this->assertStringContainsString("\$filter_toolbar->addFilter('" . $key . "', $" . $key . ", ''", $source);
            $this->assertStringContainsString("\$form->showDropdownTop('" . $key . "', DomainMOD\\HostingFilters::name('" . $key . "')", $source);
            $this->assertStringContainsString("$" . $key . " !== ''", substr($source, strpos($source, '$hosting_filters_active =')));
        }
        $this->assertStringContainsString("foreach (array('autorenew', 'linked') as \$filter_key) {", $source);
    }

} //@formatter:on
