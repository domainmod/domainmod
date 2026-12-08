<?php
/**
 * /tests/Unit/NamecheapListTest.php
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
use DomainMOD\Tests\Support\ScriptedNamecheap;
use PHPUnit\Framework\TestCase;

/*
 * Namecheap's domain list import read pages of 100 until a short one, with no limit on how many, so an answer that kept
 * sending the same full page was asked for without end, and a domain sent on two pages was imported twice. It now reads
 * at most MAX_PAGES pages, keeps each domain once, fails the list on a page with nothing new, and, when Namecheap gives
 * the list's TotalItems, reads on until it has that many (a short page doesn't end it early), as the other registrars'
 * lists do.
 */
class NamecheapListTest extends TestCase
{
    protected $log;

    protected function namecheap(array $responses, $class = ScriptedNamecheap::class)
    {
        $this->log = $this->createMock(Log::class);
        $namecheap = Instance::withoutConstructor($class, array('log' => $this->log, 'format' => new Format()));
        $namecheap->responses = $responses;
        return $namecheap;
    }

    // Example names domain-00001.com, domain-00002.com, and so on, $from to $to
    protected static function names($from, $to)
    {
        $names = array();
        for ($n = $from; $n <= $to; $n++) $names[] = sprintf('domain-%05d.com', $n);
        return $names;
    }

    protected static function page($from, $to, $page = 1, $total = null)
    {
        return ScriptedNamecheap::listPage($from > $to ? array() : self::names($from, $to), $page, $total);
    }

    // A page with $paging as its Paging element
    protected static function withPaging($page, $paging)
    {
        return str_replace('</DomainGetListResult>', '</DomainGetListResult>' . $paging, $page);
    }

    protected static function pages(ScriptedNamecheap $namecheap)
    {
        $pages = array();
        foreach ($namecheap->urls as $url) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $pages[] = (int) $query['Page'];
        }
        return $pages;
    }

    public function testEveryPageIsReadUpToTheTotal()
    {
        $namecheap = $this->namecheap(array(self::page(1, 100, 1, 250), self::page(101, 200, 2, 250), self::page(201, 250, 3, 250)));

        $this->assertSame(array(250, self::names(1, 250)), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertSame(array(1, 2, 3), self::pages($namecheap));
        $this->assertStringContainsString('&Command=namecheap.domains.getList&ClientIp=203.0.113.5&PageSize=100&Page=1', $namecheap->urls[0]);
    }

    // Without Paging, a short page ends the list, as before
    public function testWithoutATotalAShortPageEndsTheList()
    {
        $namecheap = $this->namecheap(array(self::page(1, 100), self::page(101, 150, 2)));
        $this->assertSame(array(150, self::names(1, 150)), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertSame(array(1, 2), self::pages($namecheap));

        $empty = $this->namecheap(array(self::page(1, 0)));
        $this->assertSame(array(0, array()), $empty->getDomainList('user', 'key', '203.0.113.5'));

        $empty = $this->namecheap(array(self::page(1, 0, 1, 0)));
        $this->assertSame(array(0, array()), $empty->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertCount(1, $empty->urls);
    }

    // Exactly 100 domains: TotalItems ends the list with no second call, and without it an empty page ends it
    public function testAFullLastPageEndsTheList()
    {
        $namecheap = $this->namecheap(array(self::page(1, 100, 1, 100)));
        $this->assertSame(array(100, self::names(1, 100)), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertCount(1, $namecheap->urls);

        $namecheap = $this->namecheap(array(self::page(1, 100), self::page(101, 100, 2)));
        $this->assertSame(array(100, self::names(1, 100)), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertSame(array(1, 2), self::pages($namecheap));
    }

    // A domain that shows up on two pages (the list changed while it was read) is listed once, and with TotalItems the
    // list goes on until it has that many different domains
    public function testADomainOnTwoPagesIsListedOnce()
    {
        $namecheap = $this->namecheap(array(self::page(1, 100, 1, 250), self::page(100, 199, 2, 250), self::page(200, 250, 3, 250)));
        $this->assertSame(array(250, self::names(1, 250)), $namecheap->getDomainList('user', 'key', '203.0.113.5'));

        // in any spelling
        $namecheap = $this->namecheap(array(ScriptedNamecheap::listPage(array('Example.com', 'example.COM', 'b.com'), 1, 2)));
        $this->assertSame(array(2, array('Example.com', 'b.com')), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
    }

    // Without Paging, a repeated domain means the list may have changed and a domain may be missing, with no total to
    // show it, so the list fails (it's retried)
    public function testARepeatedDomainWithoutATotalFailsTheList()
    {
        $namecheap = $this->namecheap(array(self::page(1, 100), self::page(100, 150, 2)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));

        $namecheap = $this->namecheap(array(ScriptedNamecheap::listPage(array('Example.com', 'example.COM', 'b.com'))));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
    }

    // A later page that fails fails the whole list (the Domain Queue retries it), rather than importing part of it
    public function testAFailedLaterPageFailsTheList()
    {
        $namecheap = $this->namecheap(array(self::page(1, 100, 1, 250),
            '<ApiResponse Status="ERROR"><Errors><Error Number="500000">Too many requests</Error></Errors></ApiResponse>'));
        $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertSame('Too many requests (500000)', $namecheap->last_error);
    }

    // If Namecheap ignores the Page and repeats a full page, the list used to be asked for without end. Now it fails
    public function testAFullPageWithNothingNewFailsTheList()
    {
        $namecheap = $this->namecheap(array(self::page(1, 100, 1, 250), self::page(1, 100, 2, 250)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertCount(2, $namecheap->urls);

        // without Paging, the repeated page fails the list too
        $namecheap = $this->namecheap(array(self::page(1, 100), self::page(1, 100, 2)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertCount(2, $namecheap->urls);

        // and so does a short page of domains already read, rather than ending the list
        $namecheap = $this->namecheap(array(self::page(1, 100), self::page(100, 100, 2)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertCount(2, $namecheap->urls);
    }

    // With TotalItems, a short page doesn't end the list (Namecheap sent fewer than asked for): it goes on to the total
    public function testAShortPageGoesOnToTheTotal()
    {
        $namecheap = $this->namecheap(array(self::page(1, 50, 1, 120), self::page(51, 100, 2, 120), self::page(101, 120, 3, 120)));
        $this->assertSame(array(120, self::names(1, 120)), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertSame(array(1, 2, 3), self::pages($namecheap));
    }

    // An empty page before TotalItems is reached would leave domains missing, so the list fails
    public function testAnEmptyPageBeforeTheTotalFailsTheList()
    {
        $namecheap = $this->namecheap(array(self::page(1, 100, 1, 150), self::page(101, 100, 2, 150)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
    }

    // A TotalItems that isn't a whole number can't say when the list ends, so the list fails rather than guessing
    public function testATotalThatIsNotANumberFailsTheList()
    {
        foreach (array('-1', 'many', '') as $total) {
            $namecheap = $this->namecheap(array(self::page(1, 100, 1, $total)));
            $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
            $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'), $total);
        }

        // a Paging without TotalItems can't say when the list ends
        $namecheap = $this->namecheap(array(self::withPaging(self::page(1, 50), '<Paging><CurrentPage>1</CurrentPage><PageSize>100</PageSize></Paging>')));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));

        // a later page that leaves TotalItems out can't end the list either
        $namecheap = $this->namecheap(array(self::page(1, 100, 1, 150), self::page(101, 150, 2)));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
    }

    // A total that changes while the list is read means the pages may have shifted, so the list fails (it's retried)
    public function testATotalThatChangesFailsTheList()
    {
        $namecheap = $this->namecheap(array(self::page(1, 100, 1, 150), self::page(101, 151, 2, 151)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
    }

    // A page other than the one asked for (its CurrentPage) fails the list, rather than being counted as that page
    public function testADifferentPageFailsTheList()
    {
        $namecheap = $this->namecheap(array(self::page(1, 1, 2, 1)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));

        $namecheap = $this->namecheap(array(self::page(1, 100, 1, 150), self::page(1, 50, 1, 150)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertSame(array(1, 2), self::pages($namecheap));

        // a Paging without CurrentPage, or an empty one, can't show which page it is
        foreach (array('<Paging><TotalItems>50</TotalItems><PageSize>100</PageSize></Paging>', '<Paging />') as $paging) {
            $namecheap = $this->namecheap(array(self::withPaging(self::page(1, 50), $paging)));
            $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
            $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'), $paging);
        }
    }

    // Numbers with spaces around them are read as numbers
    public function testPagingNumbersMayHaveSpaces()
    {
        $namecheap = $this->namecheap(array(self::withPaging(self::page(1, 1),
            '<Paging><TotalItems> 1 </TotalItems><CurrentPage>' . "\n1\n" . '</CurrentPage><PageSize>100</PageSize></Paging>')));
        $this->assertSame(array(1, self::names(1, 1)), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
    }

    // More domains than TotalItems means the total is out of date, so the list fails rather than ending early
    public function testMoreDomainsThanTheTotalFailsTheList()
    {
        $namecheap = $this->namecheap(array(self::page(1, 100, 1, 99)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertCount(1, $namecheap->urls);
    }

    public function testTheListStopsAtThePageLimit()
    {
        $limited = get_class(new class extends ScriptedNamecheap {
            const MAX_PAGES = 2;
        });
        $namecheap = $this->namecheap(array(self::page(1, 100), self::page(101, 200, 2)), $limited);
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
        $this->assertCount(2, $namecheap->urls);

        // the last allowed page can still end the list
        $namecheap = $this->namecheap(array(self::page(1, 100), self::page(101, 150, 2)), $limited);
        $this->assertSame(array(150, self::names(1, 150)), $namecheap->getDomainList('user', 'key', '203.0.113.5'));
    }

} //@formatter:on
