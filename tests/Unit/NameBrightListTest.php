<?php
/**
 * /tests/Unit/NameBrightListTest.php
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
use DomainMOD\Tests\Support\ScriptedNameBright;
use PHPUnit\Framework\TestCase;

/*
 * NameBright's domain list import stopped after the first page, since GET rest/account/domains is paginated and no
 * page was asked for past the first. It now reads every page until it has the ResultsTotal NameBright gives (or, when
 * NameBright gives no ResultsTotal, until a page comes back empty). NameBright may send fewer domains a page than were
 * asked for (its current API gives the list 10 a page by default), so a short page isn't taken as the end.
 */
class NameBrightListTest extends TestCase
{
    protected $log;

    protected function namebright(array $responses, $class = ScriptedNameBright::class)
    {
        $this->log = $this->createMock(Log::class);
        $namebright = Instance::withoutConstructor($class, array('log' => $this->log, 'format' => new Format()));
        $namebright->responses = $responses;
        return $namebright;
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
        return ScriptedNameBright::listPage($from > $to ? array() : self::names($from, $to), $page, $total);
    }

    protected static function url($page)
    {
        return 'https://api.namebright.com/rest/account/domains?page=' . $page . '&domainsPerPage=100';
    }

    // Ten a page, though 100 were asked for: the list goes on until it has ResultsTotal
    public function testEveryPageIsReadUntilTheTotal()
    {
        $namebright = $this->namebright(array(self::page(1, 10, 1, 25), self::page(11, 20, 2, 25), self::page(21, 25, 3, 25)));

        $this->assertSame(array(25, self::names(1, 25)), $namebright->getDomainList('user', 'app', 'secret'));
        $this->assertSame(array(self::url(1), self::url(2), self::url(3)), $namebright->urls);
    }

    // Exactly one full page: ResultsTotal ends the list with no second call
    public function testTheTotalEndsAFullPage()
    {
        $namebright = $this->namebright(array(self::page(1, 100, 1, 100)));
        $this->assertSame(array(100, self::names(1, 100)), $namebright->getDomainList('user', 'app', 'secret'));
        $this->assertCount(1, $namebright->urls);
    }

    // With no ResultsTotal, an empty page ends the list
    public function testWithoutATotalAnEmptyPageEndsTheList()
    {
        $namebright = $this->namebright(array(self::page(1, 10, 1), self::page(11, 15, 2), self::page(1, 0, 3)));
        $this->assertSame(array(15, self::names(1, 15)), $namebright->getDomainList('user', 'app', 'secret'));
        $this->assertCount(3, $namebright->urls);
    }

    public function testAnEmptyAccountTakesOneListCall()
    {
        $namebright = $this->namebright(array(self::page(1, 0, 1, 0)));
        $this->assertSame(array(0, array()), $namebright->getDomainList('user', 'app', 'secret'));
        $this->assertCount(1, $namebright->urls);
    }

    // A later page that fails fails the whole list (the Domain Queue retries it), rather than importing part of it
    public function testAFailedLaterPageFailsTheList()
    {
        $namebright = $this->namebright(array(self::page(1, 10, 1, 25), '{"Message":"An error has occurred."}'));
        $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
        $this->assertSame(array('', ''), $namebright->getDomainList('user', 'app', 'secret'));
    }

    // A page with nothing new (the page number ignored) would be asked for forever, so the list fails instead
    public function testAPageWithNothingNewFailsTheList()
    {
        $namebright = $this->namebright(array(self::page(1, 10, 1, 25), self::page(1, 10, 1, 25)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namebright->getDomainList('user', 'app', 'secret'));
        $this->assertCount(2, $namebright->urls);
    }

    // An empty page before ResultsTotal is reached would leave domains missing, so the list fails
    public function testAnEmptyPageBeforeTheTotalFailsTheList()
    {
        $namebright = $this->namebright(array(self::page(1, 10, 1, 25), self::page(1, 0, 2, 25)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namebright->getDomainList('user', 'app', 'secret'));
    }

    // A domain sent twice (the list changed while it was read) counts once, so the list goes on to the total's last one
    public function testARepeatedDomainDoesNotCountTowardTheTotal()
    {
        $namebright = $this->namebright(array(ScriptedNameBright::listPage(self::names(1, 2), 1, 4),
            ScriptedNameBright::listPage(self::names(2, 3), 2, 4), ScriptedNameBright::listPage(self::names(4, 4), 3, 4)));
        $this->assertSame(array(4, self::names(1, 4)), $namebright->getDomainList('user', 'app', 'secret'));
        $this->assertCount(3, $namebright->urls);
    }

    // Without ResultsTotal, a repeated domain means the list may have changed and a domain may be missing, with no total
    // to show it, so the list fails (it's retried)
    public function testARepeatedDomainWithoutATotalFailsTheList()
    {
        $namebright = $this->namebright(array(self::page(1, 100, 1), self::page(100, 150, 2)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namebright->getDomainList('user', 'app', 'secret'));
        $this->assertCount(2, $namebright->urls);
    }

    // More different domains than ResultsTotal means the total is out of date, so the list fails rather than ending
    // early
    public function testMoreDomainsThanTheTotalFailsTheList()
    {
        $namebright = $this->namebright(array(self::page(1, 100, 1, 99)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namebright->getDomainList('user', 'app', 'secret'));
        $this->assertCount(1, $namebright->urls);
    }

    // A ResultsTotal that isn't a whole number of zero or more can't say when the list ends, so the list fails
    public function testATotalThatIsNotANumberFailsTheList()
    {
        $namebright = $this->namebright(array(self::page(1, 10, 1, -1)));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $namebright->getDomainList('user', 'app', 'secret'));

        $namebright = $this->namebright(array(self::page(1, 10, 1, '25')));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $namebright->getDomainList('user', 'app', 'secret'));

        // null is there, not left out, so it fails too, rather than an empty page ending the list
        $namebright = $this->namebright(array(json_encode(array('ResultsTotal' => null) + json_decode(self::page(1, 10), true))));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $namebright->getDomainList('user', 'app', 'secret'));

        // a later page that leaves the total out can't end the list either
        $namebright = $this->namebright(array(self::page(1, 10, 1, 30), self::page(1, 0, 2)));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $namebright->getDomainList('user', 'app', 'secret'));
    }

    // A total that changes while the list is read means the pages may have shifted, so the list fails (it's retried)
    public function testATotalThatChangesFailsTheList()
    {
        $namebright = $this->namebright(array(self::page(1, 10, 1, 25), self::page(11, 20, 2, 24)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namebright->getDomainList('user', 'app', 'secret'));
    }

    public function testTheListStopsAtThePageLimit()
    {
        $limited = get_class(new class extends ScriptedNameBright {
            const MAX_PAGES = 2;
        });
        $namebright = $this->namebright(array(self::page(1, 10, 1, 25), self::page(11, 20, 2, 25)), $limited);
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namebright->getDomainList('user', 'app', 'secret'));
        $this->assertCount(2, $namebright->urls);

        // a page that reaches the total still ends the list
        $namebright = $this->namebright(array(self::page(1, 10, 1, 20), self::page(11, 20, 2, 20)), $limited);
        $this->assertSame(array(20, self::names(1, 20)), $namebright->getDomainList('user', 'app', 'secret'));
    }

} //@formatter:on
