<?php
/**
 * /tests/Unit/OpenSrsListTest.php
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
use DomainMOD\Tests\Support\ScriptedOpenSrs;
use PHPUnit\Framework\TestCase;

/*
 * OpenSRS's domain list import asked for page 1 of GET_DOMAINS_BY_EXPIREDATE, with a limit of 10,000, and read nothing
 * after it, so a larger account (or a smaller limit on OpenSRS's side) imported only part of its domains. It now reads
 * every page until it has as many different domains as OpenSRS's total, keeps each domain once, and fails the list (the
 * Domain Queue retries it) when the pages don't add up.
 */
class OpenSrsListTest extends TestCase
{
    protected $log;

    protected function opensrs(array $responses, $class = ScriptedOpenSrs::class)
    {
        $this->log = $this->createMock(Log::class);
        $opensrs = Instance::withoutConstructor($class, array('log' => $this->log, 'format' => new Format()));
        $opensrs->responses = $responses;
        return $opensrs;
    }

    // Example names domain-00001.com, domain-00002.com, and so on, $from to $to
    protected static function names($from, $to)
    {
        $names = array();
        for ($n = $from; $n <= $to; $n++) $names[] = sprintf('domain-%05d.com', $n);
        return $names;
    }

    protected static function page($from, $to, $page, $total, $remainder)
    {
        return ScriptedOpenSrs::listPage($from > $to ? array() : self::names($from, $to), $page, $total, $remainder);
    }

    // The page, limit, and dates each request asked for
    protected static function requests(ScriptedOpenSrs $opensrs)
    {
        $requests = array();
        foreach ($opensrs->urls as $xml) {
            $item = function ($key) use ($xml) {
                return preg_match('/<item key="' . $key . '">([^<]*)<\/item>/', $xml, $match) ? $match[1] : null;
            };
            $requests[] = array($item('page'), $item('limit'), $item('exp_from'), $item('exp_to'));
        }
        return $requests;
    }

    public function testEveryPageIsReadUpToTheTotal()
    {
        $opensrs = $this->opensrs(array(self::page(1, 3, 1, 7, 1), self::page(4, 6, 2, 7, 1), self::page(7, 7, 3, 7, 0)));
        $this->assertSame(array(7, self::names(1, 7)), $opensrs->getDomainList('user', 'key'));
        $requests = self::requests($opensrs);
        $this->assertSame(array('1', '2', '3'), array_column($requests, 0));
        $this->assertSame(array('10000', '10000', '10000'), array_column($requests, 1));
        // every page asks for the same dates
        foreach (array(2, 3) as $column) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $requests[0][$column]);
            $this->assertSame(array_fill(0, 3, $requests[0][$column]), array_column($requests, $column));
        }
    }

    // A full page of 10,000 domains (the page size asked for) is read whole, in one call
    public function testAFullPageIsRead()
    {
        $opensrs = $this->opensrs(array(preg_replace('/>\s+</', '><', self::page(1, 10000, 1, 10000, 0))));
        $this->assertSame(array(10000, self::names(1, 10000)), $opensrs->getDomainList('user', 'key'));
        $this->assertCount(1, $opensrs->urls);
    }

    public function testASmallAccountTakesOneCall()
    {
        $opensrs = $this->opensrs(array(self::page(1, 3, 1, 3, 0)));
        $this->assertSame(array(3, self::names(1, 3)), $opensrs->getDomainList('user', 'key'));
        $this->assertCount(1, $opensrs->urls);

        // an account with no domains, with an empty exp_domains or none at all
        $without_list = preg_replace('/\s*<item key="exp_domains">.*?<\/dt_array>\s*<\/item>/s', '', self::page(1, 0, 1, 0, 0));
        foreach (array(self::page(1, 0, 1, 0, 0), $without_list) as $empty_page) {
            $empty = $this->opensrs(array($empty_page));
            $this->assertSame(array(0, array()), $empty->getDomainList('user', 'key'));
        }
    }

    // A domain sent twice (the list changed while it was read) counts once, so the list goes on to the total
    public function testARepeatedDomainDoesNotCountTowardTheTotal()
    {
        $opensrs = $this->opensrs(array(self::page(1, 2, 1, 4, 1), self::page(2, 3, 2, 4, 1), self::page(4, 4, 3, 4, 0)));
        $this->assertSame(array(4, self::names(1, 4)), $opensrs->getDomainList('user', 'key'));

        // in any spelling
        $opensrs = $this->opensrs(array(ScriptedOpenSrs::listPage(array('Example.com', 'example.COM', 'b.com'), 1, 2, 0)));
        $this->assertSame(array(2, array('Example.com', 'b.com')), $opensrs->getDomainList('user', 'key'));
    }

    // A later page that fails fails the whole list (the Domain Queue retries it), rather than importing part of it
    public function testAFailedLaterPageFailsTheList()
    {
        $opensrs = $this->opensrs(array(self::page(1, 3, 1, 7, 1),
            str_replace('<item key="response_code">200</item>', '<item key="response_code">415</item>', self::page(4, 6, 2, 7, 1))));
        $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
        $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'));
    }

    // A reply that isn't complete XML, or whose exp_domains isn't an array, isn't the list, so the list fails
    public function testAReplyThatIsNotTheListFailsTheList()
    {
        $exp_domains = '/<item key="exp_domains">.*<\/dt_array>\s*<\/item>/s';
        $replies = array(
            str_replace('</OPS_envelope>', '', self::page(1, 3, 1, 3, 0)),
            preg_replace($exp_domains, '<item key="exp_domains">none</item>', self::page(1, 0, 1, 0, 0)),
            preg_replace($exp_domains, '<item key="exp_domains"/>', self::page(1, 0, 1, 0, 0)),
            preg_replace($exp_domains, '<item key="name" >example.com</item>', self::page(1, 0, 1, 0, 0)),
        );
        foreach ($replies as $n => $reply) {
            $opensrs = $this->opensrs(array($reply));
            $this->log->expects($this->once())->method('error')->with('Unable to get domain list');
            $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'), (string) $n);
        }
    }

    // A page with domains but none new (the page number ignored) would be asked for forever, so the list fails
    public function testAPageWithNothingNewFailsTheList()
    {
        $opensrs = $this->opensrs(array(self::page(1, 3, 1, 7, 1), self::page(1, 3, 2, 7, 1)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'));
        $this->assertCount(2, $opensrs->urls);
    }

    // An empty page before the total is reached would leave domains missing, so the list fails
    public function testAnEmptyPageBeforeTheTotalFailsTheList()
    {
        $opensrs = $this->opensrs(array(self::page(1, 3, 1, 7, 1), self::page(1, 0, 2, 7, 1)));
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'));
    }

    // A page other than the one asked for, or one that doesn't say which it is, can't be counted as that page
    public function testADifferentPageFailsTheList()
    {
        foreach (array(0, 2, null) as $page) {
            $opensrs = $this->opensrs(array(self::page(1, 3, $page, 3, 0)));
            $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
            $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'), var_export($page, true));
        }
    }

    // A total that's missing or isn't a whole number, or a remainder that isn't 0 or 1, can't say when the list ends, so
    // the list fails
    public function testATotalOrRemainderThatCannotBeReadFailsTheList()
    {
        foreach (array(null, '-1', 'many', '') as $total) {
            $opensrs = $this->opensrs(array(self::page(1, 3, 1, $total, 0)));
            $this->log->expects($this->once())->method('error')->with("Unable to read the domain list's total");
            $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'), var_export($total, true));
        }

        foreach (array(null, 2, 'no') as $remainder) {
            $opensrs = $this->opensrs(array(self::page(1, 3, 1, 3, $remainder)));
            $this->log->expects($this->once())->method('error')->with('Unable to read whether the domain list has more pages');
            $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'), var_export($remainder, true));
        }
    }

    // A total that changes, more domains than the total, or a remainder that doesn't match what's still to come means
    // the list changed while it was read, so it fails (it's retried)
    public function testAListThatChangesFailsTheList()
    {
        $cases = array(
            array(self::page(1, 3, 1, 7, 1), self::page(4, 6, 2, 8, 1)), // the total changes
            array(self::page(1, 3, 1, 2, 0)), // more domains than the total
            array(self::page(1, 3, 1, 7, 0)), // no remainder, though the total isn't reached
            array(self::page(1, 3, 1, 3, 1)), // a remainder, though the total is reached
            array(self::page(1, 2, 1, 4, 1), self::page(2, 3, 2, 4, 0)), // a repeat, then no remainder short of the total
        );
        foreach ($cases as $n => $responses) {
            $opensrs = $this->opensrs($responses);
            $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
            $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'), (string) $n);
        }
    }

    // Domains are read wherever the response breaks its lines, including all on one line, and with spaces in the tags
    public function testAResponseOnOneLineIsRead()
    {
        $opensrs = $this->opensrs(array(preg_replace('/>\s+</', '><', self::page(1, 3, 1, 3, 0))));
        $this->assertSame(array(3, self::names(1, 3)), $opensrs->getDomainList('user', 'key'));

        $opensrs = $this->opensrs(array(str_replace(
            array('<item key="0">', '<item key="name">', '<item key="page">', '<item key="total">1</item>', '<item key="remainder">',
                '<dt_array>', '</dt_array>', '<dt_assoc>', '</dt_assoc>', 'domain-00001.com</item>'),
            array('<item key="0" >', '<item  key="name" >', '<item key="page" >', '<item  key="total">1</item >', '<item key="remainder" >',
                '<dt_array >', '</dt_array >', '<dt_assoc >', '</dt_assoc >', 'domain-00001.com</item >'),
            self::page(1, 1, 1, 1, 0))));
        $this->assertSame(array(1, self::names(1, 1)), $opensrs->getDomainList('user', 'key'));
    }

    // Only exp_domains' own rows are read, so a name elsewhere in the reply, even in a numbered row of another array
    // after it, can't stand in for a row without one, and a name's character references are decoded
    public function testOnlyTheListsRowsAreRead()
    {
        $page = str_replace('<item key="name">domain-00002.com</item>', '', self::page(1, 2, 1, 2, 0));
        $elsewhere = array('<item key="name">elsewhere.com</item>',
            '<item key="other"><dt_array><item key="0"><dt_assoc><item key="name">elsewhere.com</item></dt_assoc></item></dt_array></item>');
        foreach ($elsewhere as $item) {
            $opensrs = $this->opensrs(array(str_replace('<item key="response_code">', $item . '<item key="response_code">', $page)));
            $this->log->expects($this->once())->method('error')->with('Unable to read a domain in the domain list');
            $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'), $item);
        }

        // without the row missing its name, the other array's row isn't counted, so the list is short of its total
        $page = str_replace('<item key="response_code">', $elsewhere[1] . '<item key="response_code">', self::page(1, 1, 1, 2, 0));
        $opensrs = $this->opensrs(array($page));
        $this->log->expects($this->once())->method('error')->with('The domain list changed while it was read');
        $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'));

        $opensrs = $this->opensrs(array(str_replace('example.com', 'm&#252;nchen.de', ScriptedOpenSrs::listPage(array('example.com'), 1, 1, 0))));
        $this->assertSame(array(1, array('münchen.de')), $opensrs->getDomainList('user', 'key'));
    }

    // A domain with an empty name is an unreadable record, so the list fails rather than finishing with it missing
    public function testAnUnreadableDomainFailsTheList()
    {
        $opensrs = $this->opensrs(array(ScriptedOpenSrs::listPage(array('example.com', ' '), 1, 2, 0)));
        $this->log->expects($this->once())->method('error')->with('Unable to read a domain in the domain list');
        $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'));
    }

    public function testTheListStopsAtThePageLimit()
    {
        $limited = get_class(new class extends ScriptedOpenSrs {
            const MAX_PAGES = 2;
        });
        $opensrs = $this->opensrs(array(self::page(1, 3, 1, 9, 1), self::page(4, 6, 2, 9, 1)), $limited);
        $this->log->expects($this->once())->method('error')->with('Unable to get the next page of the domain list');
        $this->assertSame(array('', ''), $opensrs->getDomainList('user', 'key'));
        $this->assertCount(2, $opensrs->urls);

        // the last allowed page can still end the list
        $opensrs = $this->opensrs(array(self::page(1, 3, 1, 5, 1), self::page(4, 5, 2, 5, 0)), $limited);
        $this->assertSame(array(5, self::names(1, 5)), $opensrs->getDomainList('user', 'key'));
    }


    // The list asks for domains expiring up to 19 years from now, a date after 2038 that 32-bit PHP's mktime() couldn't
    // give (it warned, and the date was wrong)
    public function testTheListsLastDateIsNineteenYearsAhead()
    {
        $before = (int) gmdate('Y');
        $xml = $this->opensrs(array())->domainList(1);
        $after = (int) gmdate('Y');
        $this->assertMatchesRegularExpression('#<item key="exp_to">([0-9]{4}-[0-9]{2}-[0-9]{2})</item>#', $xml);
        preg_match('#<item key="exp_to">([0-9-]+)</item>#', $xml, $match);
        // (the year read on either side of the call, in case a year ended during it)
        $this->assertContains((int) substr($match[1], 0, 4), array($before + 19, $after + 19));
    }
} //@formatter:on
