<?php
/**
 * /tests/Unit/NameComListTest.php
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
use DomainMOD\Tests\Support\ScriptedNameCom;
use PHPUnit\Framework\TestCase;

/*
 * Name.com's domain list import made one call to GET /v4/domains, which returns 1,000 domains a page by default, so a
 * larger account imported only its first 1,000. It now reads every page, asking for 1,000 a page, until one comes back
 * without a nextPage, keeps each domain once, and fails the list (the Domain Queue retries it) when the pages don't add
 * up.
 */
class NameComListTest extends TestCase
{
    protected $log;

    protected function namecom(array $responses, $class = ScriptedNameCom::class)
    {
        $this->log = $this->createMock(Log::class);
        $namecom = Instance::withoutConstructor($class, array('log' => $this->log, 'format' => new Format()));
        $namecom->responses = $responses;
        return $namecom;
    }

    // Example names domain-00001.com, domain-00002.com, and so on, $from to $to
    protected static function names($from, $to)
    {
        $names = array();
        for ($n = $from; $n <= $to; $n++) $names[] = sprintf('domain-%05d.com', $n);
        return $names;
    }

    protected static function page($from, $to, $next_page = null, $last_page = null)
    {
        return ScriptedNameCom::listPage($from > $to ? array() : self::names($from, $to), $next_page, $last_page);
    }

    protected static function url($page)
    {
        return 'https://api.name.com/v4/domains?perPage=1000&page=' . $page;
    }

    public function testEveryPageIsReadUntilOneHasNoNextPage()
    {
        $namecom = $this->namecom(array(self::page(1, 1000, 2, 3), self::page(1001, 2000, 3, 3), self::page(2001, 2500)));
        $this->assertSame(array(2500, self::names(1, 2500)), $namecom->getDomainList('user', 'key'));
        $this->assertSame(array(self::url(1), self::url(2), self::url(3)), $namecom->urls);
    }

    public function testASmallAccountTakesOneCall()
    {
        $namecom = $this->namecom(array(self::page(1, 3)));
        $this->assertSame(array(3, self::names(1, 3)), $namecom->getDomainList('user', 'key'));
        $this->assertSame(array(self::url(1)), $namecom->urls);

        // Name.com leaves out empty fields, so an account with no domains may send {}
        $empty = $this->namecom(array('{}'));
        $this->assertSame(array(0, array()), $empty->getDomainList('user', 'key'));
        $this->assertCount(1, $empty->urls);
    }

    // A short page with a nextPage doesn't end the list (Name.com sent fewer than asked for): it goes on
    public function testAShortPageWithANextPageGoesOn()
    {
        $namecom = $this->namecom(array(self::page(1, 10, 2, 2), self::page(11, 15)));
        $this->assertSame(array(15, self::names(1, 15)), $namecom->getDomainList('user', 'key'));
        $this->assertCount(2, $namecom->urls);
    }

    // Name.com's list gives no total it documents clearly, so a domain that shows up again (the list changed while it
    // was read) means another may have been skipped, with no way to tell, and the list fails (it's retried)
    public function testARepeatedDomainFailsTheList()
    {
        $namecom = $this->namecom(array(self::page(1, 1000, 2, 2), self::page(1000, 1500)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'));

        // in any spelling, on the same page
        $namecom = $this->namecom(array(ScriptedNameCom::listPage(array('Example.com', 'example.COM', 'b.com'))));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'));
    }

    // A later page that fails fails the whole list (the Domain Queue retries it), rather than importing part of it
    public function testAFailedLaterPageFailsTheList()
    {
        $namecom = $this->namecom(array(self::page(1, 1000, 2, 2), '{"message":"Too Many Requests"}'));
        $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
        $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'));
    }

    // A page with domains but nothing new (the page number ignored) would be asked for forever, so the list fails
    public function testAPageWithNothingNewFailsTheList()
    {
        $namecom = $this->namecom(array(self::page(1, 1000, 2, 3), self::page(1, 1000, 3, 3)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'));
        $this->assertCount(2, $namecom->urls);
    }

    // A page after the first is only asked for because another page said it follows, so an empty one (with or without a
    // nextPage, even as the lastPage promised) would leave domains missing, and the list fails
    public function testAnEmptyLaterPageFailsTheList()
    {
        $cases = array(
            array(self::page(1, 1000, 2, 3), self::page(1, 0, 3, 3)),
            array(self::page(1, 1000, 2, 2), self::page(1, 0)),
            array(self::page(1, 1000, 2, 2), '{}'),
        );
        foreach ($cases as $n => $responses) {
            $namecom = $this->namecom($responses);
            $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
            $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'), (string) $n);
        }
    }

    // A totalCount that isn't a whole number can't be read at all, so the list fails
    public function testATotalCountThatIsNotANumberFailsTheList()
    {
        foreach (array('1', null, -1, 1.5) as $total_count) {
            $body = json_encode(array('domains' => array(array('domainName' => 'a.com')), 'totalCount' => $total_count));
            $namecom = $this->namecom(array($body));
            $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
            $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'), $body);
        }
    }

    // Once the list ends, its totalCounts must fit one reading or the other (each page's domains, or the whole list's),
    // so counts that fit neither fail the list (it's retried) rather than importing it with domains missing
    public function testTotalCountsThatFitNeitherReadingFailTheList()
    {
        $rows = function ($from, $to) {
            return array_map(function ($name) {
                return array('domainName' => $name);
            }, self::names($from, $to));
        };
        $cases = array(
            array(json_encode(array('domains' => array(), 'totalCount' => 12))),
            array(json_encode(array('domains' => $rows(1, 2), 'totalCount' => 1))),
            array(json_encode(array('domains' => $rows(1, 1000), 'nextPage' => 2, 'lastPage' => 2, 'totalCount' => 1002)),
                json_encode(array('domains' => $rows(1001, 1001), 'totalCount' => 1002))),
            array(json_encode(array('domains' => $rows(1, 1000), 'nextPage' => 2, 'lastPage' => 2, 'totalCount' => 1001)),
                json_encode(array('domains' => $rows(1001, 1001)))),
        );
        foreach ($cases as $n => $responses) {
            $namecom = $this->namecom($responses);
            $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
            $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'), (string) $n);
        }

        // either reading is accepted, and so is a list with no totalCount at all
        $cases = array(
            array(json_encode(array('domains' => $rows(1, 1000), 'nextPage' => 2, 'lastPage' => 2, 'totalCount' => 1500)),
                json_encode(array('domains' => $rows(1001, 1500), 'totalCount' => 1500))),
            array(json_encode(array('domains' => $rows(1, 1000), 'nextPage' => 2, 'lastPage' => 2, 'totalCount' => 1000)),
                json_encode(array('domains' => $rows(1001, 1500), 'totalCount' => 500))),
            array(json_encode(array('domains' => $rows(1, 1000), 'nextPage' => 2, 'lastPage' => 2)), json_encode(array('domains' => $rows(1001, 1500)))),
        );
        foreach ($cases as $n => $responses) {
            $namecom = $this->namecom($responses);
            $this->assertSame(array(1500, self::names(1, 1500)), $namecom->getDomainList('user', 'key'), (string) $n);
        }
    }

    // The documented currentPage, from, and to are read as part of the list response, and a currentPage other than the
    // page asked for fails the list, rather than being counted as that page
    public function testCurrentPageFromAndToAreRead()
    {
        $page = function ($from, $to, $current, $extra = array()) {
            $body = json_decode(self::page($from, $to), true);
            return json_encode($body + array('currentPage' => $current, 'from' => $from, 'to' => $to) + $extra);
        };
        $namecom = $this->namecom(array($page(1, 1000, 1, array('nextPage' => 2, 'lastPage' => 2)), $page(1001, 1200, 2)));
        $this->assertSame(array(1200, self::names(1, 1200)), $namecom->getDomainList('user', 'key'));

        // a page's from and to must match its domains, and follow on from the last page's
        $cases = array(
            array($page(1, 10, 1, array('nextPage' => 2, 'lastPage' => 2)), $page(21, 25, 2)),
            array(json_encode(array('domains' => json_decode(self::page(1, 3), true)['domains'], 'from' => 1, 'to' => 5))),
            array(json_encode(array('domains' => json_decode(self::page(1, 3), true)['domains'], 'from' => 1))),
            array(json_encode(array('domains' => json_decode(self::page(1, 3), true)['domains'], 'from' => '1', 'to' => '3'))),
            array(json_encode(array('domains' => json_decode(self::page(1, 2), true)['domains'], 'from' => -1))),
            array(json_encode(array('domains' => array(), 'from' => 0, 'to' => -1))),
            array(json_encode(array('domains' => array(), 'currentPage' => 1, 'from' => 1, 'to' => 1000))),
            array(json_encode(array('domains' => json_decode(self::page(1001, 1010), true)['domains'], 'from' => 1001, 'to' => 1010))),
            array(self::page(1, 1000, 2, 2), json_encode(array('domains' => json_decode(self::page(1001, 1010), true)['domains'],
                'currentPage' => 2, 'from' => 1101, 'to' => 1110))),
        );
        foreach ($cases as $n => $responses) {
            $namecom = $this->namecom($responses);
            $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
            $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'), (string) $n);
        }

        // the first page to give from and to may follow on from pages without them, counting from 0 or from 1
        $namecom = $this->namecom(array(self::page(1, 1000, 2, 2), $page(1001, 1010, 2)));
        $this->assertSame(array(1010, self::names(1, 1010)), $namecom->getDomainList('user', 'key'));
        $namecom = $this->namecom(array(self::page(1, 1000, 2, 2), json_encode(array('domains' => json_decode(self::page(1001, 1010), true)['domains'],
            'currentPage' => 2, 'from' => 1000, 'to' => 1009, 'totalCount' => 10))));
        $this->assertSame(array(1010, self::names(1, 1010)), $namecom->getDomainList('user', 'key'));

        // Name.com leaves out empty fields, so a missing from is 0 (numbering from 0)
        $namecom = $this->namecom(array(json_encode(array('domains' => json_decode(self::page(1, 3), true)['domains'], 'to' => 2))));
        $this->assertSame(array(3, self::names(1, 3)), $namecom->getDomainList('user', 'key'));

        // a page without from and to is taken to follow on, so the next page must start after its rows
        $namecom = $this->namecom(array($page(1, 1000, 1, array('nextPage' => 2, 'lastPage' => 3)),
            self::page(1001, 2000, 3, 3), $page(2001, 2200, 3)));
        $this->assertSame(array(2200, self::names(1, 2200)), $namecom->getDomainList('user', 'key'));

        $namecom = $this->namecom(array($page(1, 1000, 1, array('nextPage' => 2, 'lastPage' => 3)),
            self::page(1001, 2000, 3, 3), $page(2002, 2200, 3)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'));

        foreach (array(2, 0, '1') as $current) {
            $namecom = $this->namecom(array($page(1, 3, $current)));
            $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
            $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'), var_export($current, true));
        }
    }

    // A nextPage that isn't the page after this one, or a lastPage that's missing, unreadable, or before nextPage, can't
    // be counted on to move the list on, so the list fails rather than guessing
    public function testANextPageOrLastPageThatDoesNotAddUpFailsTheList()
    {
        $bad = array(
            array('nextPage' => 3, 'lastPage' => 3),
            array('nextPage' => 1, 'lastPage' => 3),
            array('nextPage' => '2', 'lastPage' => 3),
            array('nextPage' => 2, 'lastPage' => 1),
            array('nextPage' => 2, 'lastPage' => 'many'),
            array('nextPage' => 2),
            array('lastPage' => 3),
            array('nextPage' => null, 'lastPage' => null),
        );
        foreach ($bad as $paging) {
            $body = json_encode(array('domains' => array(array('domainName' => 'example.com'))) + $paging);
            $namecom = $this->namecom(array($body));
            $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
            $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'), json_encode($paging));
            $this->assertCount(1, $namecom->urls);
        }
    }

    // A lastPage that changes, or a list that ends on a page other than an earlier lastPage, means the pages may have
    // shifted while the list was read, so the list fails (it's retried)
    public function testAListThatChangesFailsTheList()
    {
        $namecom = $this->namecom(array(self::page(1, 1000, 2, 3), self::page(1001, 2000, 3, 4)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'));

        $namecom = $this->namecom(array(self::page(1, 1000, 2, 3), self::page(1001, 1500)));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'));
    }

    // An answer that isn't the list response (an unknown field, a JSON list, or domains that aren't a list) fails the
    // list (it's retried)
    public function testAnAnswerThatIsNotTheListFailsTheList()
    {
        foreach (array('{"domains":[],"error":"unauthorized"}', '[]', '{"domains":{}}', '') as $body) {
            $namecom = $this->namecom(array($body));
            $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
            $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'), $body);
        }
    }

    // A domain without a name is an unreadable record, so the list fails rather than finishing with it missing
    public function testAnUnreadableDomainFailsTheList()
    {
        $namecom = $this->namecom(array('{"domains":[{}]}'));
        $this->log->expects($this->once())->method('error')->with('Unable to read a domain in the domain list');
        $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'));
    }

    public function testTheListStopsAtThePageLimit()
    {
        $limited = get_class(new class extends ScriptedNameCom {
            const MAX_PAGES = 2;
        });
        $namecom = $this->namecom(array(self::page(1, 1000, 2, 3), self::page(1001, 2000, 3, 3)), $limited);
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $namecom->getDomainList('user', 'key'));
        $this->assertCount(2, $namecom->urls);

        // the last allowed page can still end the list
        $namecom = $this->namecom(array(self::page(1, 1000, 2, 2), self::page(1001, 1500)), $limited);
        $this->assertSame(array(1500, self::names(1, 1500)), $namecom->getDomainList('user', 'key'));
    }

} //@formatter:on
