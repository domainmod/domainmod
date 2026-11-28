<?php
/**
 * /tests/Unit/GoDaddyListTest.php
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
use DomainMOD\Tests\Support\ScriptedGoDaddy;
use PHPUnit\Framework\TestCase;

/*
 * GoDaddy's domain list import stopped at 1,000 domains, since GET /v1/domains returns at most that many a call and
 * only the first page was asked for. It now reads every page, each asked for with the last domain of the one before as
 * its marker (GoDaddy's documented paging), until a page has fewer than 1,000. ScriptedGoDaddy answers from pages built
 * from a record in GoDaddy's list shape, with example names, instead of the network.
 */
class GoDaddyListTest extends TestCase
{
    const FIRST_PAGE = 'https://api.godaddy.com/v1/domains?statusGroups=VISIBLE&limit=1000';

    protected $log;

    protected function godaddy(array $responses, $class = ScriptedGoDaddy::class)
    {
        $this->log = $this->createMock(Log::class);
        $godaddy = Instance::withoutConstructor($class, array('log' => $this->log, 'format' => new Format()));
        $godaddy->responses = $responses;
        return $godaddy;
    }

    // Example names domain-00001.com, domain-00002.com, and so on, $from to $to
    protected static function names($from, $to)
    {
        $names = array();
        for ($n = $from; $n <= $to; $n++) $names[] = sprintf('domain-%05d.com', $n);
        return $names;
    }

    protected static function page($from, $to)
    {
        return ScriptedGoDaddy::listPage(self::names($from, $to));
    }

    public function testEveryPageIsReadWithTheLastDomainAsTheMarker()
    {
        $godaddy = $this->godaddy(array(self::page(1, 1000), self::page(1001, 2000), self::page(2001, 2500)));

        $this->assertSame(array(2500, self::names(1, 2500)), $godaddy->getDomainList('key', 'secret'));
        $this->assertSame(array(self::FIRST_PAGE, self::FIRST_PAGE . '&marker=domain-01000.com',
            self::FIRST_PAGE . '&marker=domain-02000.com'), $godaddy->urls);
    }

    public function testAnAccountWithFewerThan1000DomainsTakesOneCall()
    {
        $godaddy = $this->godaddy(array(self::page(1, 3)));
        $this->assertSame(array(3, self::names(1, 3)), $godaddy->getDomainList('key', 'secret'));
        $this->assertSame(array(self::FIRST_PAGE), $godaddy->urls);

        $empty = $this->godaddy(array('[]'));
        $this->assertSame(array(0, array()), $empty->getDomainList('key', 'secret'));
    }

    // Exactly 1,000 domains: the second page is empty, and ends the list
    public function testAFullLastPageEndsWithAnEmptyPage()
    {
        $godaddy = $this->godaddy(array(self::page(1, 1000), '[]'));
        $this->assertSame(array(1000, self::names(1, 1000)), $godaddy->getDomainList('key', 'secret'));
        $this->assertCount(2, $godaddy->urls);
    }

    // Should a page start with its marker, the domain is listed once, and a full page of 999 new domains still goes on
    public function testAPageThatRepeatsItsMarkerListsItOnce()
    {
        $godaddy = $this->godaddy(array(self::page(1, 1000), self::page(1000, 1999), self::page(2000, 2500)));
        $this->assertSame(array(2500, self::names(1, 2500)), $godaddy->getDomainList('key', 'secret'));
        $this->assertCount(3, $godaddy->urls);
    }

    // A later page that fails fails the whole list (the Domain Queue retries it), rather than importing part of it
    public function testAFailedLaterPageFailsTheList()
    {
        $godaddy = $this->godaddy(array(self::page(1, 1000), '{"code":"TOO_MANY_REQUESTS","message":"Rate limit exceeded"}'));
        $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
        $this->assertSame(array('', ''), $godaddy->getDomainList('key', 'secret'));
    }

    // A full page with nothing new (the marker ignored) would be asked for forever, so the list fails instead
    public function testAFullPageWithNothingNewFailsTheList()
    {
        $godaddy = $this->godaddy(array(self::page(1, 1000), self::page(1, 1000)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $godaddy->getDomainList('key', 'secret'));
        $this->assertCount(2, $godaddy->urls);
    }

    // A full page with new domains that ends on a marker already asked with would be asked for again, so the list fails
    public function testAFullPageEndingOnAnEarlierMarkerFailsTheList()
    {
        $second = self::names(1001, 1999);
        $second[] = 'domain-01000.com';
        $godaddy = $this->godaddy(array(self::page(1, 1000), ScriptedGoDaddy::listPage($second)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $godaddy->getDomainList('key', 'secret'));
        $this->assertCount(2, $godaddy->urls);
    }

    public function testTheListStopsAtThePageLimit()
    {
        $limited = get_class(new class extends ScriptedGoDaddy {
            const MAX_PAGES = 2;
        });
        $godaddy = $this->godaddy(array(self::page(1, 1000), self::page(1001, 2000)), $limited);
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $godaddy->getDomainList('key', 'secret'));
        $this->assertCount(2, $godaddy->urls);

        // the last allowed page can still end the list
        $godaddy = $this->godaddy(array(self::page(1, 1000), self::page(1001, 1500)), $limited);
        $this->assertSame(array(1500, self::names(1, 1500)), $godaddy->getDomainList('key', 'secret'));
    }

    public function testTheMarkerIsEncodedInTheUrl()
    {
        $this->assertSame(self::FIRST_PAGE . '&marker=xn--mnchen-3ya.de',
            $this->godaddy(array())->getApiUrl('', 'domainlist', 'xn--mnchen-3ya.de'));
        $this->assertSame(self::FIRST_PAGE . '&marker=a%26b.com', $this->godaddy(array())->getApiUrl('', 'domainlist', 'a&b.com'));
        $this->assertSame(self::FIRST_PAGE, $this->godaddy(array())->getApiUrl('', 'domainlist'));
    }

} //@formatter:on
