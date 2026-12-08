<?php
/**
 * /tests/Unit/GandiListTest.php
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
use DomainMOD\Tests\Support\ScriptedGandi;
use PHPUnit\Framework\TestCase;

/*
 * Gandi's domain list import stopped after the first page, since GET /v5/domain/domains is paginated and only page 1
 * was asked for. It now asks for 100 a page, sorted by name, and reads every page until one comes back empty, which
 * Gandi documents for a page past the last. Gandi documents no default or largest page size, so a short page isn't
 * taken as the end.
 */
class GandiListTest extends TestCase
{
    protected $log;

    protected function gandi(array $responses, $class = ScriptedGandi::class)
    {
        $this->log = $this->createMock(Log::class);
        $gandi = Instance::withoutConstructor($class, array('log' => $this->log, 'format' => new Format()));
        $gandi->responses = $responses;
        return $gandi;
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
        return ScriptedGandi::listPage($from > $to ? array() : self::names($from, $to));
    }

    protected static function url($page)
    {
        return 'https://api.gandi.net/v5/domain/domains?per_page=100&page=' . $page . '&sort_by=fqdn';
    }

    public function testEveryPageIsReadUntilAnEmptyOne()
    {
        $gandi = $this->gandi(array(self::page(1, 100), self::page(101, 200), self::page(201, 250), '[]'));

        $this->assertSame(array(250, self::names(1, 250)), $gandi->getDomainList('key'));
        $this->assertSame(array(self::url(1), self::url(2), self::url(3), self::url(4)), $gandi->urls);
    }

    // Gandi may send fewer than were asked for, so a short page is followed by the next
    public function testAShortPageIsNotTheEnd()
    {
        $gandi = $this->gandi(array(self::page(1, 25), self::page(26, 50), self::page(51, 60), '[]'));
        $this->assertSame(array(60, self::names(1, 60)), $gandi->getDomainList('key'));
        $this->assertCount(4, $gandi->urls);
    }

    public function testAnEmptyAccountTakesOneCall()
    {
        $gandi = $this->gandi(array('[]'));
        $this->assertSame(array(0, array()), $gandi->getDomainList('key'));
        $this->assertSame(array(self::url(1)), $gandi->urls);
    }

    // Gandi's list gives no total, so a domain that shows up again (the list changed while it was read) means another
    // may have been skipped, with no way to tell, and the list fails (it's retried)
    public function testARepeatedDomainFailsTheList()
    {
        $gandi = $this->gandi(array(self::page(1, 100), self::page(100, 199), '[]'));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $gandi->getDomainList('key'));
        $this->assertCount(2, $gandi->urls);

        // in any spelling, on the same page
        $gandi = $this->gandi(array(ScriptedGandi::listPage(array('Example.com', 'example.COM', 'b.com')), '[]'));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $gandi->getDomainList('key'));
    }

    // A later page that fails fails the whole list (the Domain Queue retries it), rather than importing part of it
    public function testAFailedLaterPageFailsTheList()
    {
        $gandi = $this->gandi(array(self::page(1, 100), '{"code":429,"message":"Too many requests"}'));
        $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
        $this->assertSame(array('', ''), $gandi->getDomainList('key'));
    }

    // A page with nothing new (the page number ignored) would be asked for forever, so the list fails instead
    public function testAPageWithNothingNewFailsTheList()
    {
        $gandi = $this->gandi(array(self::page(1, 10), self::page(1, 10)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $gandi->getDomainList('key'));
        $this->assertCount(2, $gandi->urls);
    }

    // A page of domains already listed in another spelling (capitals) has nothing new, so the list fails
    public function testAPageInAnotherSpellingHasNothingNew()
    {
        $gandi = $this->gandi(array(ScriptedGandi::listPage(array('example.com', 'example.net')),
            ScriptedGandi::listPage(array('EXAMPLE.COM', 'Example.net'))));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $gandi->getDomainList('key'));
    }

    public function testTheListStopsAtThePageLimit()
    {
        $limited = get_class(new class extends ScriptedGandi {
            const MAX_PAGES = 2;
        });
        $gandi = $this->gandi(array(self::page(1, 100), self::page(101, 150)), $limited);
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $gandi->getDomainList('key'));
        $this->assertCount(2, $gandi->urls);
    }

} //@formatter:on
