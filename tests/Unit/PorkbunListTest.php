<?php
/**
 * /tests/Unit/PorkbunListTest.php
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
use DomainMOD\Tests\Support\ScriptedPorkbun;
use PHPUnit\Framework\TestCase;

/*
 * Porkbun's domain list import stopped at 1,000 domains, since POST /domain/listAll returns at most that many a call
 * and only the first chunk was asked for. It now reads every page, each asked for with the number of rows returned so
 * far as its start (Porkbun's documented paging), sorted by name, until a page comes back empty (Porkbun gives no
 * total and only promises up to 1,000 a page, so a short page isn't the end). A domain's
 * details, which come from the same list, are now asked for with the list's exact-match filter, so a domain past the
 * first 1,000 is found too.
 */
class PorkbunListTest extends TestCase
{
    const LIST_URL = 'https://api.porkbun.com/api/json/v3/domain/listAll';

    protected $log;

    protected function porkbun(array $responses, $class = ScriptedPorkbun::class)
    {
        $this->log = $this->createMock(Log::class);
        $porkbun = Instance::withoutConstructor($class, array('log' => $this->log, 'format' => new Format()));
        $porkbun->responses = $responses;
        return $porkbun;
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
        return ScriptedPorkbun::listPage($from > $to ? array() : self::names($from, $to));
    }

    protected static function starts(ScriptedPorkbun $porkbun)
    {
        return array_column($porkbun->bodies, 'start');
    }

    public function testEveryPageIsReadWithTheNextStart()
    {
        $porkbun = $this->porkbun(array(self::page(1, 1000), self::page(1001, 2000), self::page(2001, 2500), self::page(1, 0)));

        $this->assertSame(array(2500, self::names(1, 2500)), $porkbun->getDomainList('key', 'secret'));
        $this->assertSame(array(0, 1000, 2000, 2500), self::starts($porkbun));
        $this->assertSame(array('domain', 'domain', 'domain', 'domain'), array_column($porkbun->bodies, 'sortName'));
        $this->assertSame(array('start' => 1000, 'sortName' => 'domain', 'apikey' => 'key', 'secretapikey' => 'secret'),
            $porkbun->bodies[1]);
        $this->assertSame(array_fill(0, 4, self::LIST_URL), $porkbun->urls);
    }

    // Porkbun may send fewer than 1,000 before the end, so a short page is followed by the next, and an empty one ends it
    public function testAShortPageIsFollowedByTheNext()
    {
        $porkbun = $this->porkbun(array(self::page(1, 3), self::page(1, 0)));
        $this->assertSame(array(3, self::names(1, 3)), $porkbun->getDomainList('key', 'secret'));
        $this->assertSame(array(0, 3), self::starts($porkbun));

        $porkbun = $this->porkbun(array(self::page(1, 500), self::page(501, 1200), self::page(1, 0)));
        $this->assertSame(array(1200, self::names(1, 1200)), $porkbun->getDomainList('key', 'secret'));
        $this->assertSame(array(0, 500, 1200), self::starts($porkbun));

        $empty = $this->porkbun(array(self::page(1, 0)));
        $this->assertSame(array(0, array()), $empty->getDomainList('key', 'secret'));
        $this->assertCount(1, $empty->urls);
    }

    // Exactly 1,000 domains: the second page is empty, and ends the list
    public function testAFullLastPageEndsWithAnEmptyPage()
    {
        $porkbun = $this->porkbun(array(self::page(1, 1000), self::page(1, 0)));
        $this->assertSame(array(1000, self::names(1, 1000)), $porkbun->getDomainList('key', 'secret'));
        $this->assertSame(array(0, 1000), self::starts($porkbun));
    }

    // Porkbun's list gives no total, so a domain that shows up again (the list changed while it was read) means another
    // may have been skipped, with no way to tell, and the list fails (it's retried)
    public function testARepeatedDomainFailsTheList()
    {
        $porkbun = $this->porkbun(array(self::page(1, 1000), self::page(1000, 1999), self::page(2000, 2500), self::page(1, 0)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $porkbun->getDomainList('key', 'secret'));
        $this->assertSame(array(0, 1000), self::starts($porkbun));

        // in any spelling, on the same page
        $porkbun = $this->porkbun(array(ScriptedPorkbun::listPage(array('Example.com', 'example.COM', 'b.com')), self::page(1, 0)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $porkbun->getDomainList('key', 'secret'));
    }

    // A later page that fails fails the whole list (the Domain Queue retries it), rather than importing part of it
    public function testAFailedLaterPageFailsTheList()
    {
        $porkbun = $this->porkbun(array(self::page(1, 1000), '{"status":"ERROR","message":"Rate limit exceeded"}'));
        $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
        $this->assertSame(array('', ''), $porkbun->getDomainList('key', 'secret'));
    }

    // A full page with nothing new (the start ignored) would be asked for forever, so the list fails instead
    public function testAFullPageWithNothingNewFailsTheList()
    {
        $porkbun = $this->porkbun(array(self::page(1, 1000), self::page(1, 1000)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $porkbun->getDomainList('key', 'secret'));
        $this->assertCount(2, $porkbun->urls);
    }

    // A short page with nothing new (the start ignored) fails the list, rather than being taken as progress
    public function testAShortPageWithNothingNewFailsTheList()
    {
        $porkbun = $this->porkbun(array(self::page(1, 1000), self::page(1, 500)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $porkbun->getDomainList('key', 'secret'));
    }

    public function testTheListStopsAtThePageLimit()
    {
        $limited = get_class(new class extends ScriptedPorkbun {
            const MAX_PAGES = 2;
        });
        $porkbun = $this->porkbun(array(self::page(1, 1000), self::page(1001, 2000)), $limited);
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $porkbun->getDomainList('key', 'secret'));
        $this->assertCount(2, $porkbun->urls);

        // the last allowed page can still end the list
        $porkbun = $this->porkbun(array(self::page(1, 1000), self::page(1, 0)), $limited);
        $this->assertSame(array(1000, self::names(1, 1000)), $porkbun->getDomainList('key', 'secret'));
    }

    // A domain's details are asked for with the list's exact-match filter, so one past the first 1,000 is found
    public function testDetailsAskForJustTheDomain()
    {
        $porkbun = $this->porkbun(array(ScriptedPorkbun::listPage(array('domain-01500.com')),
            '{"status":"SUCCESS","ns":["ns1.example.com","ns2.example.com"]}'));

        list($expiry, $dns) = $porkbun->getFullInfo('key', 'secret', 'domain-01500.com');
        $this->assertSame('2030-01-01', $expiry);
        $this->assertSame(array('ns1.example.com', 'ns2.example.com'), $dns);
        $this->assertSame(array('domain' => 'domain-01500.com', 'apikey' => 'key', 'secretapikey' => 'secret'),
            $porkbun->bodies[0]);
        $this->assertSame(self::LIST_URL, $porkbun->urls[0]);
    }

    /*
     * With the paging, Porkbun's API notes no longer give the 1,000 domain limit: a new install has no note, and the
     * 5.01.0 database update takes the same sentence out of an older install's (the note it was given when the row was
     * added), leaving the note a new install gets
     */
    public function testTheNotesNoLongerGiveTheOldLimit()
    {
        $old_limit = 'When retrieving your list of domains from Porkbun, the current limit is 1,000 domains. If you have more than this you should export the full list of domains from Porkbun and paste it into the <strong>Domains to add</strong> field when adding domains via the Domain Queue.';
        $root = dirname(__DIR__, 2);

        $this->assertSame(1, preg_match("/\\('Porkbun', (?:'[^']*', ){13}'([^']*)'/", (string) file_get_contents($root . '/install/go.php'), $match));
        $this->assertSame('', $match[1]);

        $this->assertSame(1, preg_match("/\\('Porkbun', (?:'[^']*', ){12}'([^']*)'/", (string) file_get_contents($root . '/_includes/updates/4.06.00-4.24.02.inc.php'), $added));
        $this->assertSame($old_limit, $added[1]);
        $this->assertSame($match[1], trim(str_replace($old_limit, '', $added[1])));
    }

} //@formatter:on
