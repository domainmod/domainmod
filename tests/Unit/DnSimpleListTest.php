<?php
/**
 * /tests/Unit/DnSimpleListTest.php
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
use DomainMOD\Tests\Support\ScriptedDnSimple;
use PHPUnit\Framework\TestCase;

/*
 * DNSimple's domain list import stopped at 30 domains, since GET /v2/:account/domains is paginated (30 a page by
 * default, at most 100) and only the first page was asked for. It now asks for 100 a page, sorted by name, and reads
 * every page until it has as many domains as the pagination object's total_entries (or, with the pagination key left
 * out, until a page has fewer than 100). DNSimple's sandbox confirmed the default of 30, the cap of 100, and an empty page
 * past the end (2026-12-07).
 */
class DnSimpleListTest extends TestCase
{
    protected $log;

    protected function dnsimple(array $responses, $class = ScriptedDnSimple::class)
    {
        $this->log = $this->createMock(Log::class);
        $dnsimple = Instance::withoutConstructor($class, array('log' => $this->log, 'format' => new Format()));
        $dnsimple->responses = $responses;
        return $dnsimple;
    }

    // Example names domain-00001.com, domain-00002.com, and so on, $from to $to
    protected static function names($from, $to)
    {
        $names = array();
        for ($n = $from; $n <= $to; $n++) $names[] = sprintf('domain-%05d.com', $n);
        return $names;
    }

    // Domains $from to $to as page $page of an account with $total domains (null leaves the pagination object out)
    protected static function page($from, $to, $page, $total)
    {
        return ScriptedDnSimple::listPage($from > $to ? array() : self::names($from, $to), $page, $total);
    }

    protected static function url($page)
    {
        return 'https://api.dnsimple.com/v2/1234/domains?per_page=100&page=' . $page . '&sort=name:asc';
    }

    public function testEveryPageIsRead()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, 250), self::page(101, 200, 2, 250), self::page(201, 250, 3, 250)));

        $this->assertSame(array(250, self::names(1, 250)), $dnsimple->getDomainList('key', '1234'));
        $this->assertSame(array(self::url(1), self::url(2), self::url(3)), $dnsimple->urls);
    }

    public function testAnAccountWithFewerThan100DomainsTakesOneCall()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 3, 1, 3)));
        $this->assertSame(array(3, self::names(1, 3)), $dnsimple->getDomainList('key', '1234'));
        $this->assertCount(1, $dnsimple->urls);

        $empty = $this->dnsimple(array(self::page(1, 0, 1, 0)));
        $this->assertSame(array(0, array()), $empty->getDomainList('key', '1234'));
    }

    // Exactly 100 domains: total_entries ends the list after the full first page, with no second call
    public function testAFullLastPageEndsTheListByItsTotal()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, 100)));
        $this->assertSame(array(100, self::names(1, 100)), $dnsimple->getDomainList('key', '1234'));
        $this->assertCount(1, $dnsimple->urls);
    }

    // With the pagination key left out, a full page is followed by the next, and a short or empty page ends the list
    public function testWithoutPaginationAShortPageEndsTheList()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, null), self::page(1, 0, 2, null)));
        $this->assertSame(array(100, self::names(1, 100)), $dnsimple->getDomainList('key', '1234'));
        $this->assertSame(array(self::url(1), self::url(2)), $dnsimple->urls);

        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, null), self::page(101, 130, 2, null)));
        $this->assertSame(array(130, self::names(1, 130)), $dnsimple->getDomainList('key', '1234'));
        $this->assertSame(array(self::url(1), self::url(2)), $dnsimple->urls);
    }

    // With total_entries, a short page doesn't end the list: it goes on to the total
    public function testAShortPageGoesOnToTheTotal()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 50, 1, 120), self::page(51, 100, 2, 120), self::page(101, 120, 3, 120)));
        $this->assertSame(array(120, self::names(1, 120)), $dnsimple->getDomainList('key', '1234'));
        $this->assertCount(3, $dnsimple->urls);
    }

    // A domain sent twice (the list changed while it was read) counts once, so the list goes on to the total
    public function testARepeatedDomainDoesNotCountTowardTheTotal()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, 200), self::page(100, 199, 2, 200), self::page(200, 200, 3, 200)));
        $this->assertSame(array(200, self::names(1, 200)), $dnsimple->getDomainList('key', '1234'));
        $this->assertCount(3, $dnsimple->urls);
    }

    // Without pagination, a repeated domain means the list may have changed and a domain may be missing, with no total
    // to show it, so the list fails (it's retried)
    public function testARepeatedDomainWithoutPaginationFailsTheList()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, null), self::page(100, 150, 2, null)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));
        $this->assertCount(2, $dnsimple->urls);
    }

    // More different domains than total_entries means the total is out of date, so the list fails rather than ending
    // early
    public function testMoreDomainsThanTheTotalFailsTheList()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, 99)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));
        $this->assertCount(1, $dnsimple->urls);
    }

    // An empty page before the total is reached would leave domains missing, so the list fails
    public function testAnEmptyPageBeforeTheTotalFailsTheList()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, 101), self::page(1, 0, 2, 101)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));
    }

    // A later page that fails fails the whole list (the Domain Queue retries it), rather than importing part of it
    public function testAFailedLaterPageFailsTheList()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, 200), '{"message":"Rate limit exceeded"}'));
        $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));
    }

    // A page with nothing new (the page number ignored) would be asked for forever, so the list fails instead
    public function testAPageWithNothingNewFailsTheList()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, 500), self::page(1, 100, 1, 500)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));
        $this->assertCount(2, $dnsimple->urls);
    }

    // A total_entries that isn't a whole number (null or missing included), or that a later page leaves out, fails the list
    public function testATotalThatIsNotANumberFailsTheList()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 30, 1, '30')));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));

        $body = json_decode(self::page(1, 30, 1, 30), true);
        $body['pagination']['total_entries'] = null;
        $dnsimple = $this->dnsimple(array(json_encode($body)));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));

        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, 150), self::page(1, 0, 2, null)));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));

        // a pagination object without total_entries (here saying there are three pages) can't end the list on a short page
        $body = json_decode(self::page(1, 30, 1, 30), true);
        $body['pagination'] = array('current_page' => 1, 'per_page' => 30, 'total_pages' => 3);
        $dnsimple = $this->dnsimple(array(json_encode($body)));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));

        // a pagination that's there as null isn't left out, so it fails too
        $body['pagination'] = null;
        $dnsimple = $this->dnsimple(array(json_encode($body)));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));
    }

    // A total that changes while the list is read means the pages may have shifted, so the list fails (it's retried)
    public function testATotalThatChangesFailsTheList()
    {
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, 101), self::page(1, 0, 2, 100)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));
    }

    public function testTheListStopsAtThePageLimit()
    {
        $limited = get_class(new class extends ScriptedDnSimple {
            const MAX_PAGES = 2;
        });
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, 250), self::page(101, 200, 2, 250)), $limited);
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $dnsimple->getDomainList('key', '1234'));
        $this->assertCount(2, $dnsimple->urls);

        // the last allowed page can still end the list
        $dnsimple = $this->dnsimple(array(self::page(1, 100, 1, 150), self::page(101, 150, 2, 150)), $limited);
        $this->assertSame(array(150, self::names(1, 150)), $dnsimple->getDomainList('key', '1234'));
    }

} //@formatter:on
