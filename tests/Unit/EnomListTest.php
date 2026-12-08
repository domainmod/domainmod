<?php
/**
 * /tests/Unit/EnomListTest.php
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
use DomainMOD\Tests\Support\ScriptedEnom;
use DomainMOD\Tests\Support\UnconnectedDatabase;
use PHPUnit\Framework\TestCase;

/*
 * eNom's domain list import stopped at 100 domains, since AdvancedDomainSearch returns at most that many a call and
 * only the first page was asked for. It now reads every page, sorted by name, each asked for with the position after
 * the rows returned so far as its StartPosition (eNom's documented paging, starting at 1), until the list has as many
 * domains as eNom's TotalResults (or, with no TotalResults, until a page has fewer than 100).
 */
class EnomListTest extends TestCase
{
    protected $log;

    // getApiUrl() splits the domain with a Domain, whose constructor fetches the shared connection (never used here)
    protected function setUp(): void
    {
        UnconnectedDatabase::install();
    }

    protected function tearDown(): void
    {
        UnconnectedDatabase::remove();
    }

    protected function enom(array $responses, $class = ScriptedEnom::class)
    {
        $this->log = $this->createMock(Log::class);
        $enom = Instance::withoutConstructor($class, array('log' => $this->log, 'format' => new Format()));
        $enom->responses = $responses;
        return $enom;
    }

    // Example names domain-00001.com, domain-00002.com, and so on, $from to $to
    protected static function names($from, $to)
    {
        $names = array();
        for ($n = $from; $n <= $to; $n++) $names[] = sprintf('domain-%05d.com', $n);
        return $names;
    }

    protected static function page($from, $to, $total = null)
    {
        return ScriptedEnom::listPage($from > $to ? array() : self::names($from, $to), $from, $total);
    }

    protected static function starts(ScriptedEnom $enom)
    {
        $starts = array();
        foreach ($enom->urls as $url) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $starts[] = (int) $query['StartPosition'];
        }
        return $starts;
    }

    public function testEveryPageIsReadWithTheNextStartPosition()
    {
        $enom = $this->enom(array(self::page(1, 100, 250), self::page(101, 200, 250), self::page(201, 250, 250)));

        $this->assertSame(array(250, self::names(1, 250)), $enom->getDomainList('user', 'pass'));
        $this->assertSame(array(1, 101, 201), self::starts($enom));
        $this->assertStringContainsString('&OrderBy=SLD&RecordsToReturn=100&StartPosition=1&ResponseType=XML', $enom->urls[0]);
    }

    public function testAnAccountWithFewerThan100DomainsTakesOneCall()
    {
        $enom = $this->enom(array(self::page(1, 3, 3)));
        $this->assertSame(array(3, self::names(1, 3)), $enom->getDomainList('user', 'pass'));
        $this->assertCount(1, $enom->urls);

        $empty = $this->enom(array(self::page(1, 0, 0)));
        $this->assertSame(array(0, array()), $empty->getDomainList('user', 'pass'));
    }

    // Exactly 100 domains: TotalResults ends the list with no second call, and without it an empty page ends it
    public function testAFullLastPageEndsTheList()
    {
        $enom = $this->enom(array(self::page(1, 100, 100)));
        $this->assertSame(array(100, self::names(1, 100)), $enom->getDomainList('user', 'pass'));
        $this->assertCount(1, $enom->urls);

        $enom = $this->enom(array(self::page(1, 100), self::page(101, 100)));
        $this->assertSame(array(100, self::names(1, 100)), $enom->getDomainList('user', 'pass'));
        $this->assertSame(array(1, 101), self::starts($enom));
    }

    // A domain that shows up on two pages (the list changed while it was read) is listed once, and with TotalResults the
    // list goes on until it has that many different domains
    public function testADomainOnTwoPagesIsListedOnce()
    {
        $enom = $this->enom(array(self::page(1, 100, 250), self::page(100, 199, 250), self::page(200, 250, 250)));
        $this->assertSame(array(250, self::names(1, 250)), $enom->getDomainList('user', 'pass'));
        $this->assertSame(array(1, 101, 201), self::starts($enom));
    }

    // Without TotalResults, a repeated domain means the list may have changed and a domain may be missing, with no total
    // to show it, so the list fails (it's retried)
    public function testARepeatedDomainWithoutATotalFailsTheList()
    {
        $enom = $this->enom(array(self::page(1, 100), self::page(100, 150)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $enom->getDomainList('user', 'pass'));
        $this->assertSame(array(1, 101), self::starts($enom));
    }

    // More different domains than TotalResults means the total is out of date, so the list fails rather than ending
    // early
    public function testMoreDomainsThanTheTotalFailsTheList()
    {
        $enom = $this->enom(array(self::page(1, 100, 99)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $enom->getDomainList('user', 'pass'));
        $this->assertCount(1, $enom->urls);
    }

    // A later page that fails fails the whole list (the Domain Queue retries it), rather than importing part of it
    public function testAFailedLaterPageFailsTheList()
    {
        $enom = $this->enom(array(self::page(1, 100, 250),
            '<?xml version="1.0"?><interface-response><ErrCount>1</ErrCount><errors><Err1>Too many requests</Err1></errors></interface-response>'));
        $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
        $this->assertSame(array('', ''), $enom->getDomainList('user', 'pass'));
    }

    // A full page with nothing new (StartPosition ignored) would be asked for forever, so the list fails instead
    public function testAFullPageWithNothingNewFailsTheList()
    {
        $enom = $this->enom(array(self::page(1, 100, 250), self::page(1, 100, 250)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $enom->getDomainList('user', 'pass'));
        $this->assertCount(2, $enom->urls);
    }

    // With TotalResults, a short page doesn't end the list (eNom sent fewer than asked for): it goes on to the total
    public function testAShortPageGoesOnToTheTotal()
    {
        $enom = $this->enom(array(self::page(1, 50, 120), self::page(51, 100, 120), self::page(101, 120, 120)));
        $this->assertSame(array(120, self::names(1, 120)), $enom->getDomainList('user', 'pass'));
        $this->assertSame(array(1, 51, 101), self::starts($enom));
    }

    // An empty page before TotalResults is reached would leave domains missing, so the list fails
    public function testAnEmptyPageBeforeTheTotalFailsTheList()
    {
        $enom = $this->enom(array(self::page(1, 100, 150), self::page(101, 100, 150)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $enom->getDomainList('user', 'pass'));
    }

    // A domain sent twice (the list changed while it was read) counts once, so the list goes on to the total's last one
    public function testARepeatedDomainDoesNotCountTowardTheTotal()
    {
        $enom = $this->enom(array(ScriptedEnom::listPage(self::names(1, 2), 1, 4), ScriptedEnom::listPage(self::names(2, 3), 3, 4),
            ScriptedEnom::listPage(self::names(4, 4), 5, 4)));
        $this->assertSame(array(4, self::names(1, 4)), $enom->getDomainList('user', 'pass'));
        $this->assertSame(array(1, 3, 5), self::starts($enom));
    }

    // A TotalResults that isn't a whole number can't say when the list ends, so the list fails rather than guessing
    public function testATotalThatIsNotANumberFailsTheList()
    {
        $enom = $this->enom(array(self::page(1, 100, '-1')));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $enom->getDomainList('user', 'pass'));

        // a later page that leaves TotalResults out can't end the list either
        $enom = $this->enom(array(self::page(1, 50, 120), self::page(51, 60)));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $enom->getDomainList('user', 'pass'));
    }

    // A total that changes while the list is read means the pages may have shifted, so the list fails (it's retried)
    public function testATotalThatChangesFailsTheList()
    {
        $enom = $this->enom(array(self::page(1, 100, 150), self::page(101, 151, 151)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $enom->getDomainList('user', 'pass'));
    }

    public function testTheListStopsAtThePageLimit()
    {
        $limited = get_class(new class extends ScriptedEnom {
            const MAX_PAGES = 2;
        });
        $enom = $this->enom(array(self::page(1, 100), self::page(101, 200)), $limited);
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $enom->getDomainList('user', 'pass'));
        $this->assertCount(2, $enom->urls);

        // the last allowed page can still end the list
        $enom = $this->enom(array(self::page(1, 100), self::page(101, 150)), $limited);
        $this->assertSame(array(150, self::names(1, 150)), $enom->getDomainList('user', 'pass'));
    }

} //@formatter:on
