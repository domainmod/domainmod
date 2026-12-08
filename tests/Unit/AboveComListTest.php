<?php
/**
 * /tests/Unit/AboveComListTest.php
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
use DomainMOD\Format;
use DomainMOD\Log;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Tests\Support\ScriptedAboveCom;
use PHPUnit\Framework\TestCase;

/*
 * Above.com's domain list import stopped at 1,000 domains, since its domain list returns at most that many a query
 * and only the first page was asked for. It now reads every page, each asked for with the number of rows returned so
 * far as its offset (Above.com's documented paging), until the list has as many domains as the domains element's
 * total (or, with no total, until a page has fewer than 1,000). Every page is read before any domain is saved, so a
 * failed page saves nothing.
 */
class AboveComListTest extends TestCase
{
    protected $log;
    protected $pdo;

    protected function abovecom(array $responses, $class = ScriptedAboveCom::class)
    {
        $this->log = $this->createMock(Log::class);
        $this->pdo = new RecordingPdo();
        $deeb = Instance::withoutConstructor(Database::class, array('cnxx' => $this->pdo));
        $abovecom = Instance::withoutConstructor($class, array('log' => $this->log, 'format' => new Format(), 'deeb' => $deeb));
        $abovecom->responses = $responses;
        return $abovecom;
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
        return ScriptedAboveCom::listPage($from > $to ? array() : self::names($from, $to), max(0, $from - 1), $total);
    }

    protected static function offsets(ScriptedAboveCom $abovecom)
    {
        $offsets = array();
        foreach ($abovecom->urls as $url) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $offsets[] = (int) $query['offset'];
        }
        return $offsets;
    }

    // The domains saved to domain_queue_temp, in order
    protected function saved()
    {
        $saved = array();
        foreach ($this->pdo->log as $statement) {
            if (strpos($statement['sql'], 'INSERT INTO domain_queue_temp') !== false) $saved[] = $statement['params']['domain'];
        }
        return $saved;
    }

    public function testEveryPageIsReadWithTheNextOffset()
    {
        $abovecom = $this->abovecom(array(self::page(1, 1000), self::page(1001, 2000), self::page(2001, 2500)));

        $this->assertSame(array(2500, self::names(1, 2500)), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(0, 1000, 2000), self::offsets($abovecom));
        $this->assertSame(self::names(1, 2500), $this->saved());
        $this->assertStringContainsString('&query=my_domains&limit=1000&offset=0', $abovecom->urls[0]);
    }

    public function testAnAccountWithFewerThan1000DomainsTakesOneCall()
    {
        $abovecom = $this->abovecom(array(self::page(1, 3, 3)));
        $this->assertSame(array(3, self::names(1, 3)), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(0), self::offsets($abovecom));

        $empty = $this->abovecom(array(self::page(1, 0, 0)));
        $this->assertSame(array(0, array()), $empty->getDomainList('key', 7));
    }

    // Exactly 1,000 domains: the total ends the list with no second call, and without one an empty page ends it
    public function testAFullLastPageEndsTheList()
    {
        $abovecom = $this->abovecom(array(self::page(1, 1000, 1000)));
        $this->assertSame(array(1000, self::names(1, 1000)), $abovecom->getDomainList('key', 7));
        $this->assertCount(1, $abovecom->urls);

        $abovecom = $this->abovecom(array(self::page(1, 1000), self::page(1001, 1000)));
        $this->assertSame(array(1000, self::names(1, 1000)), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(0, 1000), self::offsets($abovecom));
    }

    // A domain that shows up on two pages (the list changed while it was read) is listed and saved once, and with a
    // total the list goes on until it has that many different domains
    public function testADomainOnTwoPagesIsListedOnce()
    {
        $abovecom = $this->abovecom(array(self::page(1, 1000, 2500), self::page(1000, 1999, 2500), self::page(2000, 2500, 2500)));
        $this->assertSame(array(2500, self::names(1, 2500)), $abovecom->getDomainList('key', 7));
        $this->assertSame(self::names(1, 2500), $this->saved());
    }

    // Without a total, a repeated domain means the list may have changed and a domain may be missing, with no total to
    // show it, so the list fails (it's retried) and nothing is saved
    public function testARepeatedDomainWithoutATotalFailsTheList()
    {
        $abovecom = $this->abovecom(array(self::page(1, 1000), self::page(1000, 1999)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(), $this->saved());

        // in any spelling, on the same page
        $abovecom = $this->abovecom(array(ScriptedAboveCom::listPage(array('Example.com', 'example.COM', 'b.com'), 0)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(), $this->saved());
    }

    // More different domains than the total means the total is out of date, so the list fails rather than ending early
    public function testMoreDomainsThanTheTotalFailsTheList()
    {
        $abovecom = $this->abovecom(array(self::page(1, 1000, 999)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $abovecom->getDomainList('key', 7));
        $this->assertCount(1, $abovecom->urls);
        $this->assertSame(array(), $this->saved());
    }

    // A later page that fails fails the whole list, and nothing from the earlier pages is saved
    public function testAFailedLaterPageFailsTheListAndSavesNothing()
    {
        $abovecom = $this->abovecom(array(self::page(1, 1000), '<?xml version="1.0"?><results code="200">Internal Error</results>'));
        $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
        $this->assertSame(array('', ''), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(), $this->saved());
    }

    // A full page with nothing new (the offset ignored) would be asked for forever, so the list fails instead
    public function testAFullPageWithNothingNewFailsTheList()
    {
        $abovecom = $this->abovecom(array(self::page(1, 1000), self::page(1, 1000)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $abovecom->getDomainList('key', 7));
        $this->assertCount(2, $abovecom->urls);
        $this->assertSame(array(), $this->saved());
    }

    // With a total, a short page doesn't end the list (Above.com sent fewer than asked for): it goes on to the total
    public function testAShortPageGoesOnToTheTotal()
    {
        $abovecom = $this->abovecom(array(self::page(1, 500, 1200), self::page(501, 1000, 1200), self::page(1001, 1200, 1200)));
        $this->assertSame(array(1200, self::names(1, 1200)), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(0, 500, 1000), self::offsets($abovecom));
    }

    // An empty page before the total is reached would leave domains missing, so the list fails and saves nothing
    public function testAnEmptyPageBeforeTheTotalFailsTheList()
    {
        $abovecom = $this->abovecom(array(self::page(1, 1000, 1500), self::page(1001, 1000, 1500)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(), $this->saved());
    }

    // A domain sent twice (the list changed while it was read) counts once, so the list goes on to the total's last one
    public function testARepeatedDomainDoesNotCountTowardTheTotal()
    {
        $abovecom = $this->abovecom(array(ScriptedAboveCom::listPage(self::names(1, 2), 0, 4),
            ScriptedAboveCom::listPage(self::names(2, 3), 2, 4), ScriptedAboveCom::listPage(self::names(4, 4), 4, 4)));
        $this->assertSame(array(4, self::names(1, 4)), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(0, 2, 4), self::offsets($abovecom));
    }

    // The same domain in another spelling (Unicode, then punycode) is one domain, saved once in its stored form
    public function testADomainInAnotherSpellingIsListedOnce()
    {
        $abovecom = $this->abovecom(array(ScriptedAboveCom::listPage(array('münchen.de', 'example.com'), 0, 3),
            ScriptedAboveCom::listPage(array('xn--mnchen-3ya.de', 'EXAMPLE.org'), 2, 3)));
        $this->assertSame(array(3, array('münchen.de', 'example.com', 'example.org')), $abovecom->getDomainList('key', 7));
        $this->assertSame(array('münchen.de', 'example.com', 'example.org'), $this->saved());
    }

    // A total that isn't a whole number can't say when the list ends, so the list fails rather than guessing
    public function testATotalThatIsNotANumberFailsTheList()
    {
        $abovecom = $this->abovecom(array(self::page(1, 100, 'many')));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(), $this->saved());

        // a later page that leaves the total out can't end the list either
        $abovecom = $this->abovecom(array(self::page(1, 500, 1200), self::page(501, 600)));
        $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
        $this->assertSame(array('', ''), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(), $this->saved());
    }

    // Each domain is saved with its own expiry, name servers, auto renewal, and privacy, not the row before's
    public function testEachDomainIsSavedWithItsOwnDetails()
    {
        $abovecom = $this->abovecom(array('<?xml version="1.0"?><results code="100"><domains total="2">'
            . '<r domain="example.com"><expiry>2030-01-02 03:04:05</expiry><dns1>ns1.example.com</dns1>'
            . '<dns2>ns2.example.com</dns2><dns3>ns3.example.com</dns3><privacy>off</privacy><autorenew>on</autorenew></r>'
            . '<r domain="example.net"><expiry>2031-06-07 00:00:00</expiry><dns1>ns1.example.net</dns1>'
            . '<privacy>on</privacy><autorenew>off</autorenew></r></domains></results>'));

        $this->assertSame(array(2, array('example.com', 'example.net')), $abovecom->getDomainList('key', 7));
        $saved = array();
        foreach ($this->pdo->log as $statement) {
            if (strpos($statement['sql'], 'INSERT INTO domain_queue_temp') !== false) $saved[] = $statement['params'];
        }
        $this->assertSame(array('account_id' => 7, 'domain' => 'example.com', 'expiry_date' => '2030-01-02',
            'ns1' => 'ns1.example.com', 'ns2' => 'ns2.example.com', 'ns3' => 'ns3.example.com', 'ns4' => '', 'ns5' => '',
            'ns6' => '', 'ns7' => '', 'ns8' => '', 'ns9' => '', 'ns10' => '', 'autorenew' => '1', 'privacy' => '0'), $saved[0]);
        $this->assertSame(array('account_id' => 7, 'domain' => 'example.net', 'expiry_date' => '2031-06-07',
            'ns1' => 'ns1.example.net', 'ns2' => '', 'ns3' => '', 'ns4' => '', 'ns5' => '', 'ns6' => '', 'ns7' => '',
            'ns8' => '', 'ns9' => '', 'ns10' => '', 'autorenew' => '0', 'privacy' => '1'), $saved[1]);
    }

    // A total that changes while the list is read means the pages may have shifted, so the list fails and saves nothing
    public function testATotalThatChangesFailsTheList()
    {
        $abovecom = $this->abovecom(array(self::page(1, 1000, 1500), self::page(1001, 1499, 1499)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $abovecom->getDomainList('key', 7));
        $this->assertSame(array(), $this->saved());
    }

    public function testTheListStopsAtThePageLimit()
    {
        // (its constructor, which connects to the database, is skipped)
        $limited = get_class(new class extends ScriptedAboveCom {
            const MAX_PAGES = 2;
            public function __construct() {}
        });
        $abovecom = $this->abovecom(array(self::page(1, 1000), self::page(1001, 2000)), $limited);
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $abovecom->getDomainList('key', 7));
        $this->assertCount(2, $abovecom->urls);

        // the last allowed page can still end the list
        $abovecom = $this->abovecom(array(self::page(1, 1000), self::page(1001, 1500)), $limited);
        $this->assertSame(array(1500, self::names(1, 1500)), $abovecom->getDomainList('key', 7));
    }

} //@formatter:on
