<?php
/**
 * /tests/Unit/DomainFiltersTest.php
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

use DomainMOD\DomainFilters;
use DomainMOD\DomainList;
use DomainMOD\DomainRefresh;
use DomainMOD\DomainRefreshSchedule;
use DomainMOD\ListQuery;
use DomainMOD\SslList;
use DomainMOD\Tests\Support\QuotingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The Domains list's Auto-Renewal, WHOIS Privacy, SSL Certificate, and Refresh Status filters (DomainFilters): their
 * values, labels, and SQL, and every place on the list they have to reach. Their rows are checked against a database
 * before a release, not here.
 */
class DomainFiltersTest extends TestCase
{
    protected function tearDown(): void
    {
        DomainRefresh::resetScheduleAvailable();
    }

    // Whether the shared connection has the Refresh Domains task's table (a FakeDatabase can't answer for it here)
    private function available($value, $pdo)
    {
        $property = new \ReflectionProperty(DomainRefresh::class, 'schedule_available');
        $property->setValue(null, array(spl_object_id($pdo) => $value));
    }

    private function source($path)
    {
        return file_get_contents(DIR_ROOT . '/' . $path);
    }

    public function testEveryValueHasALabelAndACondition()
    {
        foreach (DomainFilters::FILTERS as $key => $values) {
            $this->assertSame($values, array_keys(DomainFilters::filterChoices($key)), $key);
            $this->assertNotSame('', DomainFilters::name($key));
            foreach ($values as $value) {
                $this->assertStringStartsWith(' AND ', DomainFilters::condition($key, $value), $key . ' ' . $value);
                $this->assertStringEndsWith(' ', DomainFilters::condition($key, $value));
                // Nothing to bind, and nothing but the domains table's alias from outside its own subquery
                $this->assertStringNotContainsString(':', str_replace(DomainRefreshSchedule::UNSET_TIME, '', DomainFilters::condition($key, $value)));
            }
        }
        $this->assertCount(7, array_unique(array_map(array(DomainFilters::class, 'name'), array_keys(DomainFilters::FILTERS))));
        // Each choice's label, so the menu, the chips, and Export say what the filter does
        $this->assertSame(array('on' => 'On', 'off' => 'Off'), DomainFilters::filterChoices('autorenew'));
        $this->assertSame(array('on' => 'On', 'off' => 'Off'), DomainFilters::filterChoices('privacy'));
        $this->assertSame(array('live' => 'Has a Live Certificate', 'none' => 'No Live Certificate'), DomainFilters::filterChoices('sslcert'));
        $this->assertSame(array('ok' => 'OK', 'failing' => 'Failing', 'never' => 'Never Refreshed'), DomainFilters::filterChoices('refresh'));
        $this->assertSame(array('yes' => 'For Sale', 'no' => 'Not for Sale'), DomainFilters::filterChoices('forsale'));
        $this->assertSame(array('any' => 'Any Offers or Inquiries', 'open' => 'Open Offers or Inquiries',
            'none' => 'No Offers or Inquiries'), DomainFilters::filterChoices('offers'));
        $this->assertSame(array('renew' => 'Renew', 'drop' => 'Drop', 'undecided' => 'Undecided',
            'moved' => 'Date Moved Since Drop'), DomainFilters::filterChoices('decision'));
    }

    // The Renewal Decision filter compares the shared rule's state (RenewalDecision::currentSql()), so a Sold or Expired
    // domain, whose state is a closed one, matches no choice
    public function testTheRenewalDecisionConditions()
    {
        foreach (array('renew', 'drop', 'undecided', 'moved') as $value) {
            $this->assertSame(" AND " . \DomainMOD\RenewalDecision::currentSql('d') . " = '" . $value . "' ",
                DomainFilters::condition('decision', $value));
        }
        foreach (array('closed', 'closed_drop', 'all', array('drop'), '') as $value) {
            $this->assertSame('', DomainFilters::condition('decision', $value));
        }
        // Without a database Renew or Drop's columns aren't there, so even a valid choice is dropped
        $this->assertSame('', DomainFilters::normalize('decision', 'drop'));
    }

    // The Offers filter reads the offers log on the domain alone: any row, an Open or Countered one, or none
    public function testTheOffersConditions()
    {
        $any = "EXISTS (SELECT 1 FROM domain_offers AS fdo WHERE fdo.domain_id = d.id)";
        $this->assertSame(" AND " . $any . " ", DomainFilters::condition('offers', 'any'));
        $this->assertSame(" AND NOT " . $any . " ", DomainFilters::condition('offers', 'none'));
        $this->assertSame(" AND EXISTS (SELECT 1 FROM domain_offers AS fdo WHERE fdo.domain_id = d.id AND fdo.outcome IN ('1', '2')) ",
            DomainFilters::condition('offers', 'open'));
        $this->assertSame('', DomainFilters::condition('offers', 'closed'));
        $this->assertSame('', DomainFilters::condition('offers', array('any')));
        // Without a database the offers log isn't there, so even a valid choice is dropped
        $this->assertSame('', DomainFilters::normalize('offers', 'any'));
    }

    public function testTheConditions()
    {
        $this->assertSame(" AND d.autorenew = '1' ", DomainFilters::condition('autorenew', 'on'));
        $this->assertSame(" AND d.autorenew <> '1' ", DomainFilters::condition('autorenew', 'off'));
        $this->assertSame(" AND d.privacy = '1' ", DomainFilters::condition('privacy', 'on'));
        $this->assertSame(" AND d.privacy <> '1' ", DomainFilters::condition('privacy', 'off'));
        $exists = "EXISTS (SELECT 1 FROM ssl_certs AS fsc WHERE fsc.domain_id = d.id AND fsc.active IN ('1', '2', '3', '4', '5', '6', '7', '8', '9')) ";
        $this->assertSame(" AND " . $exists, DomainFilters::condition('sslcert', 'live'));
        $this->assertSame(" AND NOT " . $exists, DomainFilters::condition('sslcert', 'none'));
        $row = "EXISTS (SELECT 1 FROM domain_refresh_status AS frs WHERE frs.domain_id = d.id AND ";
        $this->assertSame(" AND " . $row . "frs.failures > 0) ", DomainFilters::condition('refresh', 'failing'));
        $this->assertSame(" AND " . $row . "frs.failures = 0 AND frs.last_success > '1970-01-01 00:00:00') ",
            DomainFilters::condition('refresh', 'ok'));
        $this->assertSame(" AND NOT " . $row . "(frs.failures > 0 OR frs.last_success > '1970-01-01 00:00:00')) ",
            DomainFilters::condition('refresh', 'never'));
    }

    // A live certificate is what the SSL Certificates list's Live status has
    public function testLiveCertificatesAreTheSslListsLiveStatuses()
    {
        $live = (new SslList(new QuotingPdo(), 1, array()))->filterParts(SslList::normalizeState(array()), '', '', '');
        $this->assertSame(" AND sslc.active IN " . SslList::LIVE_STATUSES . " ", $live['is_active_string']);
        $this->assertStringContainsString('fsc.active IN ' . SslList::LIVE_STATUSES, DomainFilters::condition('sslcert', 'live'));
    }

    public function testOnlyKnownValuesAreFilters()
    {
        $this->assertSame('off', DomainFilters::normalize('autorenew', 'off'));
        $this->assertSame('none', DomainFilters::normalize('sslcert', 'none'));
        foreach (array('', '0', '1', 'On', 'live', "on' OR 1=1", array('on'), null, 1, true) as $value) {
            $this->assertSame('', DomainFilters::normalize('autorenew', $value));
            $this->assertSame('', DomainFilters::condition('autorenew', $value));
        }
        $this->assertSame('', DomainFilters::normalize('other', 'on'));
        $this->assertSame('', DomainFilters::condition('other', 'on'));
    }

    // Refresh Status is no filter before the database update adds its table, and the others always work
    public function testRefreshStatusNeedsItsTable()
    {
        $pdo = new QuotingPdo();
        $this->available(false, $pdo);
        $this->assertFalse(DomainFilters::isAvailable('refresh', $pdo));
        $this->assertTrue(DomainFilters::isAvailable('sslcert', $pdo));
        $this->available(true, $pdo);
        $this->assertTrue(DomainFilters::isAvailable('refresh', $pdo));
        // Without a database at all
        $this->assertSame('', DomainFilters::normalize('refresh', 'ok'));
        $this->assertSame('', DomainList::normalizeState(array('refresh' => 'ok'))['refresh']);
    }

    public function testTheListAndTheMenusTakeThem()
    {
        $list = new DomainList(new QuotingPdo(), 1, array());
        $state = DomainList::normalizeState(array('autorenew' => 'on', 'privacy' => 'off', 'sslcert' => 'live'));
        foreach (array($list->filterParts($state, '', '', ''), $list->menuParts($state, '', '', '')) as $parts) {
            foreach (array('autorenew' => 'on', 'privacy' => 'off', 'sslcert' => 'live', 'refresh' => '') as $key => $value) {
                $this->assertSame(DomainFilters::condition($key, $value), $parts[$key . '_string'], $key);
            }
            $this->assertStringContainsString(DomainFilters::condition('privacy', 'off'), DomainList::filterSql($parts));
        }
        // An older caller's state without them still works
        $this->assertSame('', $list->filterParts(array_diff_key($state, DomainFilters::FILTERS), '', '', '')['privacy_string']);
    }

    // The data endpoint answers an array with an error, as it does for the list's other filters
    public function testTheEndpointTakesSingleValues()
    {
        $endpoint = $this->source('domains/list-data.php');
        $merge = strpos($endpoint, '$single_keys = array_merge($single_keys, array_keys(DomainMOD\DomainFilters::FILTERS));');
        $this->assertNotFalse($merge);
        $this->assertLessThan(strpos($endpoint, 'requestShapeOk($_GET, $single_keys)'), $merge);
        $this->assertFalse(ListQuery::requestShapeOk(array('privacy' => array('on')), array('privacy')));
        $this->assertTrue(ListQuery::requestShapeOk(array('privacy' => 'on'), array('privacy')));
    }

    public function testEveryPartOfTheListPageHasThem()
    {
        $source = $this->source('domains/index.php');
        foreach (array_keys(DomainFilters::FILTERS) as $key) {
            $this->assertStringContainsString("$" . $key . " = DomainMOD\\DomainFilters::normalize('" . $key . "', \$_REQUEST['" . $key . "'] ?? '');", $source);
            $this->assertStringContainsString("'" . $key . "' => $" . $key, $source);
            $this->assertStringContainsString("\$filter_toolbar->addFilter('" . $key . "', $" . $key . ", ''", $source);
            $this->assertStringContainsString("$" . $key . " !== ''", substr($source, strpos($source, '$domain_filters_active =')));
        }
        // The export's Search Filters lines list them in the panel's order, around Registry Status and Live DNS
        $before = strpos($source, "foreach (array('autorenew', 'privacy') as \$filter_key) {");
        $after = strpos($source, "foreach (array('sslcert', 'refresh') as \$filter_key) {");
        $this->assertNotFalse($before);
        $this->assertNotFalse($after);
        $this->assertLessThan(strpos($source, "_('Registry Status') . ':',"), $before);
        $this->assertGreaterThan($before, strpos($source, "_('Registry Status') . ':',"));
        $this->assertGreaterThan(strpos($source, "_('Registry Status') . ':',"), strpos($source, "_('Live DNS') . ':',"));
        $this->assertGreaterThan(strpos($source, "_('Live DNS') . ':',"), $after);
        $this->assertStringContainsString("if (DomainMOD\\DomainFilters::isAvailable('refresh', \$pdo)) {\n\n                    echo \$form->showDropdownTop('refresh'", $source);
    }

    // A Raw List saved with a Refresh Status filter, when the table has gone since, is a list that has changed
    public function testTheRawListChecksForTheRefreshTable()
    {
        $source = $this->source('raw.php');
        $check = strpos($source, "strpos(\$raw_list_from_sql, DomainMOD\\DomainFilters::REFRESH_TABLE) !== false && !DomainMOD\\DomainFilters::isAvailable('refresh', \$pdo)");
        $this->assertNotFalse($check);
        $this->assertLessThan(strpos($source, '$list_query = new $list_class('), $check);
        // ...and treats the list as one that has changed
        $this->assertStringStartsWith(") {\n\n    \$raw_list_message = \$raw_list_mismatch;", substr($source, strpos($source, "isAvailable('refresh', \$pdo)", $check) + strlen("isAvailable('refresh', \$pdo)")));
        foreach (DomainFilters::FILTERS['refresh'] as $value) {
            $this->assertStringContainsString(DomainFilters::REFRESH_TABLE, DomainFilters::condition('refresh', $value));
        }
    }

} //@formatter:on
