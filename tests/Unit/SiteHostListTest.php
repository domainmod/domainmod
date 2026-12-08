<?php
/**
 * /tests/Unit/SiteHostListTest.php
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

use DomainMOD\Format;
use DomainMOD\Log;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\ScriptedSiteHost;
use PHPUnit\Framework\TestCase;

/*
 * SiteHost's domain list import read pages up to its total_pages, but at most 100 of them, so an account with more than
 * 10,000 domains could never finish, and a domain that moved between pages while the list was read was imported twice,
 * with another skipped. It now reads up to MAX_PAGES pages, keeps each domain once, and fails the list (the Domain Queue
 * retries it) when a page isn't the one asked for, has nothing new, or the page count or total changes or doesn't add
 * up, as Namecheap's list does.
 */
class SiteHostListTest extends TestCase
{
    protected $log;

    protected function sitehost(array $responses)
    {
        $this->log = $this->createMock(Log::class);
        $sitehost = Instance::withoutConstructor(ScriptedSiteHost::class, array('log' => $this->log, 'format' => new Format()));
        $sitehost->responses = $responses;
        return $sitehost;
    }

    // Example names domain-00001.nz, domain-00002.nz, and so on, $from to $to
    protected static function names($from, $to)
    {
        $names = array();
        for ($n = $from; $n <= $to; $n++) $names[] = sprintf('domain-%05d.nz', $n);
        return $names;
    }

    protected static function page($from, $to, $page, $total_pages, $total_items = null)
    {
        return ScriptedSiteHost::listPage($from > $to ? array() : self::names($from, $to), $page, $total_pages, $total_items);
    }

    protected static function pages(ScriptedSiteHost $sitehost)
    {
        $pages = array();
        foreach ($sitehost->urls as $url) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $pages[] = (int) $query['filters']['page_number'];
        }
        return $pages;
    }

    protected function expectError($message)
    {
        $this->log->expects($this->once())->method('error')->with($message);
    }

    public function testEveryPageIsReadUpToThePageCount()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 3, 250), self::page(101, 200, 2, 3, 250), self::page(201, 250, 3, 3, 250)));
        $this->log->expects($this->never())->method('error');

        $this->assertSame(array(250, self::names(1, 250)), $sitehost->getDomainList('key', '1'));
        $this->assertSame(array(1, 2, 3), self::pages($sitehost));
    }

    public function testAnAccountWithNoDomainsIsAnEmptyList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 0, 1, 0, 0)));
        $this->log->expects($this->never())->method('error');

        $this->assertSame(array(0, array()), $sitehost->getDomainList('key', '1'));
    }

    public function testWithoutATotalThePageCountEndsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 2), self::page(101, 150, 2, 2)));
        $this->log->expects($this->never())->method('error');

        $this->assertSame(array(150, self::names(1, 150)), $sitehost->getDomainList('key', '1'));
    }

    public function testMoreThanTenThousandDomainsAreRead()
    {
        $responses = array();
        for ($p = 1; $p <= 101; $p++) $responses[] = self::page(($p - 1) * 100 + 1, $p * 100, $p, 101, 10100);
        $sitehost = $this->sitehost($responses);
        $this->log->expects($this->never())->method('error');

        list($count, $list) = $sitehost->getDomainList('key', '1');
        $this->assertSame(10100, $count);
        $this->assertSame(self::names(1, 10100), $list);
    }

    public function testADomainOnTwoPagesWithATotalIsListedOnce()
    {
        // the page boundary moved by one, but the total shows nothing was skipped
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 2, 150), ScriptedSiteHost::listPage(array_merge(array('DOMAIN-00100.nz'), self::names(101, 150)), 2, 2, 150)));
        $this->log->expects($this->never())->method('error');

        $this->assertSame(array(150, self::names(1, 150)), $sitehost->getDomainList('key', '1'));
    }

    public function testARepeatThatSkippedADomainFailsTheList()
    {
        // domain 101 slid back onto page 1 as the pages shifted, so page 2 repeats 100 and never sends 101
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 2, 150), ScriptedSiteHost::listPage(array_merge(array('domain-00100.nz'), self::names(102, 150)), 2, 2, 150)));
        $this->expectError('The domain list changed while it was read');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testARepeatedDomainWithoutATotalFailsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 2), ScriptedSiteHost::listPage(array_merge(array('domain-00100.nz'), self::names(101, 150)), 2, 2)));
        $this->expectError('The domain list changed while it was read');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testAPageWithNothingNewFailsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 3, 300), self::page(1, 100, 2, 3, 300)));
        $this->expectError('Unable to get the next page of the domain list');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
        $this->assertCount(2, $sitehost->urls);
    }

    public function testAnEmptyPageBeforeTheLastFailsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 3), self::page(1, 0, 2, 3)));
        $this->expectError('Unable to get the next page of the domain list');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testADifferentPageFailsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 2, 150), self::page(101, 150, 1, 2, 150)));
        $this->expectError('Unable to get the next page of the domain list');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testAPageMissingSomeOfItsDomainsFailsTheList()
    {
        // current_items says two, but only one came back
        $page = json_decode(self::page(1, 1, 1, 1), true);
        $page['return']['current_items'] = '2';
        $sitehost = $this->sitehost(array(json_encode($page)));
        $this->expectError('Unable to get the next page of the domain list');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testDomainsOnAPagePastThePageCountFailTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 1, 1, 0, 1)));
        $this->expectError('Unable to get the next page of the domain list');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    // A field SiteHost sends as null isn't left out, so it can't stand for the page asked for, its count, or the total
    public function testANullPageNumberCountOrTotalFailsTheList()
    {
        foreach (array('current_page', 'current_items', 'total_items') as $field) {

            $page = json_decode(self::page(1, 1, 1, 1), true);
            $page['return'][$field] = null;
            $sitehost = $this->sitehost(array(json_encode($page)));

            $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'), $field);

        }
    }

    // A page count over the cap fails on the first page, rather than after reading every page it could
    public function testAPageCountOverTheCapFailsOnTheFirstPage()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, ScriptedSiteHost::MAX_PAGES + 1)));
        $this->expectError('Unable to get the next page of the domain list');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
        $this->assertSame(array(1), self::pages($sitehost));
    }

    // A later page that comes back empty, even the last, means domains went missing, with or without a total
    public function testAnEmptyLastPageAfterTheFirstFailsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 2), self::page(1, 0, 2, 2)));
        $this->expectError('Unable to get the next page of the domain list');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testAPageCountThatChangesFailsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 2), self::page(101, 200, 2, 3), self::page(201, 220, 3, 3)));
        $this->expectError('The domain list changed while it was read');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testATotalThatChangesFailsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 2, 150), self::page(101, 151, 2, 2, 151)));
        $this->expectError('The domain list changed while it was read');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testATotalALaterPageLeavesOutFailsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 2, 150), self::page(101, 150, 2, 2)));
        $this->expectError('Unable to read the domain list\'s total');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testATotalThatIsNotANumberFailsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 50, 1, 1, 'fifty')));
        $this->expectError('Unable to read the domain list\'s total');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testMoreDomainsThanTheTotalFailsTheList()
    {
        // page two already passes the total, so the list fails there, without asking for page three
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 3, 150), self::page(101, 200, 2, 3, 150), self::page(201, 250, 3, 3, 150)));
        $this->expectError('The domain list changed while it was read');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
        $this->assertSame(array(1, 2), self::pages($sitehost));
    }

    public function testFewerDomainsThanTheTotalFailsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 2, 160), self::page(101, 150, 2, 2, 160)));
        $this->expectError('The domain list changed while it was read');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testAMissingPageCountFailsTheList()
    {
        $page = json_decode(self::page(1, 50, 1, 1, 50), true);
        unset($page['return']['total_pages']);
        $sitehost = $this->sitehost(array(json_encode($page)));
        $this->expectError('Unable to get domain list (no page count)');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

    public function testAFailedLaterPageFailsTheList()
    {
        $sitehost = $this->sitehost(array(self::page(1, 100, 1, 2, 150), json_encode(array('msg' => 'Error', 'status' => false))));
        $this->expectError('Unable to get domain list');

        $this->assertSame(array('', ''), $sitehost->getDomainList('key', '1'));
    }

} //@formatter:on
