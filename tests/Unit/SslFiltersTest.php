<?php
/**
 * /tests/Unit/SslFiltersTest.php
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

use DomainMOD\ListQuery;
use DomainMOD\SslFilters;
use DomainMOD\SslList;
use DomainMOD\Tests\Support\QuotingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The SSL Certificates list's Site Lookup filter (SslFilters): its values, labels, and SQL, that it waits for the 4.27.0
 * table, and every place on the list it has to reach. Its rows are checked against a database before a release, not here.
 */
class SslFiltersTest extends TestCase
{
    protected function tearDown(): void
    {
        SslFilters::resetAvailable();
    }

    // Whether a connection has the lookup status table (a FakeDatabase can't answer for it here)
    private function available($value, $pdo)
    {
        $property = new \ReflectionProperty(SslFilters::class, 'available');
        $property->setValue(null, array(spl_object_id($pdo) => $value));
    }

    private function source($path)
    {
        return file_get_contents(DIR_ROOT . '/' . $path);
    }

    public function testEveryValueHasALabelAndACondition()
    {
        $this->assertSame(SslFilters::FILTERS['lookup'], array_keys(SslFilters::filterChoices('lookup')));
        $this->assertSame('Site Lookup', SslFilters::name('lookup'));
        $this->assertSame(array('trusted' => 'Trusted', 'untrusted' => 'Not Trusted', 'expired' => 'Expired', 'none' => 'No Result'),
            SslFilters::filterChoices('lookup'));
        foreach (SslFilters::FILTERS['lookup'] as $value) {
            $condition = SslFilters::condition('lookup', $value);
            $this->assertStringStartsWith(' AND ', $condition, $value);
            $this->assertStringEndsWith(' ', $condition);
            $this->assertStringNotContainsString(':', $condition);
            preg_match_all('/\b([a-z]+)\.[a-z_]+/', $condition, $aliases);
            $this->assertSame(array('fss', 'sslc'), array_values(array_unique($aliases[1])), $condition);
        }
    }

    // A certificate has at most one status row, so the four choices hold every certificate once: the three saved results,
    // and None for no row or any other result (a cleared row, or one from an older version)
    public function testTheConditions()
    {
        $row = "EXISTS (SELECT 1 FROM ssl_cert_status AS fss WHERE fss.ssl_id = sslc.id AND fss.last_result ";
        $this->assertSame(" AND " . $row . "= 'ok') ", SslFilters::condition('lookup', 'trusted'));
        $this->assertSame(" AND " . $row . "= 'untrusted') ", SslFilters::condition('lookup', 'untrusted'));
        $this->assertSame(" AND " . $row . "= 'expired') ", SslFilters::condition('lookup', 'expired'));
        $this->assertSame(" AND NOT " . $row . "IN ('ok', 'untrusted', 'expired')) ", SslFilters::condition('lookup', 'none'));
    }

    public function testOnlyKnownValuesAreFilters()
    {
        $pdo = new QuotingPdo();
        $this->available(true, $pdo);
        $this->assertSame('expired', SslFilters::normalize('lookup', 'expired', $pdo));
        foreach (array('', 'ok', 'Trusted', "none' OR 1=1", array('none'), null, 1, true) as $value) {
            $this->assertSame('', SslFilters::normalize('lookup', $value, $pdo));
            $this->assertSame('', SslFilters::condition('lookup', $value));
        }
        $this->assertSame('', SslFilters::normalize('other', 'none', $pdo));
        $this->assertSame('', SslFilters::condition('other', 'none'));
    }

    // Before the database update adds its table, Site Lookup is no filter, and without a database at all
    public function testSiteLookupNeedsItsTable()
    {
        $pdo = new QuotingPdo();
        $this->available(false, $pdo);
        $this->assertFalse(SslFilters::isAvailable('lookup', $pdo));
        $this->assertSame('', SslFilters::normalize('lookup', 'trusted', $pdo));
        $this->available(true, $pdo);
        $this->assertTrue(SslFilters::isAvailable('lookup', $pdo));
        $this->assertFalse(SslFilters::isAvailable('other', $pdo));
        SslFilters::resetAvailable();
        $this->assertSame('', SslFilters::normalize('lookup', 'trusted'));
        $this->assertSame('', SslList::normalizeState(array('lookup' => 'trusted'))['lookup']);
    }

    public function testTheListAndItsMenusTakeIt()
    {
        $list = new SslList(new QuotingPdo(), 1, array());
        $state = SslList::normalizeState(array('sslpid' => '3')) + array();
        $state['lookup'] = 'untrusted';
        foreach (array($list->filterParts($state, '', '', ''), $list->menuParts($state, '', '', '')) as $parts) {
            $this->assertSame(SslFilters::condition('lookup', 'untrusted'), $parts['lookup_string']);
            $this->assertStringContainsString($parts['lookup_string'], SslList::filterSql($parts));
            $this->assertStringNotContainsString($parts['lookup_string'], SslList::filterSqlWithout($parts, 'lookup'));
            $this->assertStringContainsString($parts['lookup_string'], SslList::filterSqlWithout($parts, 'sslpid'));
        }
        // An older caller's state without it still works
        $this->assertSame('', $list->filterParts(array_diff_key($state, SslFilters::FILTERS), '', '', '')['lookup_string']);
    }

    public function testTheEndpointTakesSingleValues()
    {
        $endpoint = $this->source('ssl/list-data.php');
        $merge = strpos($endpoint, '$single_keys = array_merge($single_keys, array_keys(DomainMOD\SslFilters::FILTERS));');
        $this->assertNotFalse($merge);
        $this->assertLessThan(strpos($endpoint, 'requestShapeOk($_GET, $single_keys)'), $merge);
        // The menus each leave out their own filter
        $this->assertStringContainsString("return DomainMOD\\SslList::filterSqlWithout(\$menu_parts, \$key) . \$cf_menu['sql'];", $this->source('ssl/index.php'));
        $this->assertFalse(ListQuery::requestShapeOk(array('lookup' => array('none')), array('lookup')));
    }

    public function testEveryPartOfTheListPageHasIt()
    {
        $source = $this->source('ssl/index.php');
        $this->assertStringContainsString("\$lookup = DomainMOD\\SslFilters::normalize('lookup', \$_REQUEST['lookup'] ?? '', \$pdo);", $source);
        $this->assertStringContainsString("'lookup' => \$lookup", $source);
        $this->assertStringContainsString("\$filter_toolbar->addFilter('lookup', \$lookup, ''", $source);
        $this->assertStringContainsString("if (DomainMOD\\SslFilters::isAvailable('lookup', \$pdo)) {\n\n                echo \$form->showDropdownTop('lookup'", $source);
        $this->assertStringContainsString("\$lookup !== ''", substr($source, strpos($source, '$ssl_filters_active =')));
        $this->assertStringContainsString("DomainMOD\\SslFilters::filterChoices('lookup')[\$lookup]", substr($source, 0, strpos($source, '$export->writeRow(')));
    }

} //@formatter:on
