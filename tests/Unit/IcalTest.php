<?php
/**
 * /tests/Unit/IcalTest.php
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
//@formatter:off
namespace DomainMOD\Tests\Unit;

use DomainMOD\Ical;
use PHPUnit\Framework\TestCase;

/*
 * The calendar feed's iCalendar writer (see DomainMOD\Ical): TEXT escaping, folding at 75 octets without splitting a
 * UTF-8 character, CRLF line ends, all-day dates, the calendar's opening lines, and an event's two parts.
 */
class IcalTest extends TestCase
{
    public function testTextIsEscaped()
    {
        $this->assertSame('a\\\\b\;c\,d\ne', Ical::text("a\\b;c,d\ne"));
        // Every line break becomes \n, and other control characters are left out
        $this->assertSame('one\ntwo\nthree', Ical::text("one\r\ntwo\rthree"));
        $this->assertSame('ab', Ical::text("a\x00\x07\x1F\x7Fb"));
        $this->assertSame('tab', Ical::text("t\tab"));
        $this->assertSame('Domain,SSL Certificate\,Inc', Ical::textList(array('Domain', 'SSL Certificate,Inc')));
    }

    // Every physical line is at most 75 octets, continuation lines start with a space, and unfolding gives the line back
    public function testLongLinesAreFoldedAtSeventyFiveOctets()
    {
        foreach (array(str_repeat('a', 300), str_repeat('é', 120), str_repeat('日本', 70), str_repeat('😀x', 50)) as $value) {
            $text = Ical::line('SUMMARY', $value);
            $this->assertStringEndsWith("\r\n", $text);
            $lines = explode("\r\n", substr($text, 0, -2));
            $this->assertGreaterThan(1, count($lines));
            foreach ($lines as $index => $line) {
                $this->assertLessThanOrEqual(Ical::LINE_OCTETS, strlen($line));
                $this->assertTrue(mb_check_encoding($line, 'UTF-8'), 'a character was split');
                if ($index > 0) $this->assertSame(' ', $line[0]);
            }
            $this->assertSame('SUMMARY:' . $value, str_replace("\r\n ", '', substr($text, 0, -2)));
        }
        // A line that fits isn't folded
        $this->assertSame('SUMMARY:' . str_repeat('a', 67) . "\r\n", Ical::line('SUMMARY', str_repeat('a', 67)));
        $this->assertSame(2, count(explode("\r\n", Ical::line('SUMMARY', str_repeat('a', 68)))) - 1);
    }

    public function testDates()
    {
        $this->assertSame('20270301', Ical::date('2027-03-01'));
        $this->assertSame('20270302', Ical::dayAfter('2027-03-01'));
        $this->assertSame('20280101', Ical::dayAfter('2027-12-31'));
        $this->assertSame('20280229', Ical::dayAfter('2028-02-28'));
        $this->assertSame('20280301', Ical::dayAfter('2028-02-29'));
        $this->assertSame('20261205T080000Z', Ical::stamp(gmmktime(8, 0, 0, 12, 5, 2026)));
    }

    // The opening lines: no METHOD, the refresh hints, and a UTC VTIMEZONE so an empty calendar still has a component
    public function testTheCalendarStart()
    {
        $start = Ical::calendarStart('-//DomainMOD//Renewal Feed 5.01.0//EN', 'DomainMOD Renewals', 'Renewals, all of them');
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $start);
        foreach (array("PRODID:-//DomainMOD//Renewal Feed 5.01.0//EN\r\n", "CALSCALE:GREGORIAN\r\n", "X-WR-CALNAME:DomainMOD Renewals\r\n",
                     "X-WR-CALDESC:Renewals\, all of them\r\n", "REFRESH-INTERVAL;VALUE=DURATION:PT6H\r\n", "X-PUBLISHED-TTL:PT6H\r\n",
                     "BEGIN:VTIMEZONE\r\nTZID:UTC\r\nBEGIN:STANDARD\r\n", "TZOFFSETFROM:+0000\r\nTZOFFSETTO:+0000\r\n",
                     "END:STANDARD\r\nEND:VTIMEZONE\r\n") as $part) {
            $this->assertStringContainsString($part, $start);
        }
        $this->assertStringNotContainsString('METHOD', $start);
        $this->assertSame(0, preg_match("/(?<!\r)\n/", $start), 'a bare LF');
        $this->assertSame("END:VCALENDAR\r\n", Ical::calendarEnd());
    }

    // An event's body leaves out DTSTAMP, which withStamp() puts straight after BEGIN:VEVENT
    public function testAnEventAndItsStamp()
    {
        $parts = Ical::event(array('uid' => 'domain-123-1a2b3c4d5e6f7a8b@dm.example.com', 'date' => '2027-03-01',
            'summary' => 'Domain expires: example.com', 'description' => "Registrar: Porkbun\nAccount: greg",
            'url' => 'https://dm.example.com/domains/edit.php?did=123', 'categories' => array('DomainMOD', 'Domain')),
            gmmktime(8, 0, 0, 12, 5, 2026));
        $this->assertStringNotContainsString('DTSTAMP', $parts[0]);
        $this->assertSame("DTSTAMP:20261205T080000Z\r\n", $parts[1]);
        $this->assertSame("BEGIN:VEVENT\r\nUID:domain-123-1a2b3c4d5e6f7a8b@dm.example.com\r\nDTSTART;VALUE=DATE:20270301\r\n"
            . "DTEND;VALUE=DATE:20270302\r\nSUMMARY:Domain expires: example.com\r\nDESCRIPTION:Registrar: Porkbun\\nAccount: greg\r\n"
            . "URL:https://dm.example.com/domains/edit.php?did=123\r\nCATEGORIES:DomainMOD,Domain\r\nTRANSP:TRANSPARENT\r\nEND:VEVENT\r\n",
            $parts[0]);
        $written = Ical::withStamp($parts);
        $this->assertStringStartsWith("BEGIN:VEVENT\r\nDTSTAMP:20261205T080000Z\r\nUID:", $written);
        $this->assertSame(strlen($parts[0]) + strlen($parts[1]), strlen($written));
        // No description or link: those lines are left out
        $bare = Ical::event(array('uid' => 'u', 'date' => '2027-03-01', 'summary' => 's', 'description' => '', 'url' => '',
            'categories' => array()), 0)[0];
        $this->assertStringNotContainsString('DESCRIPTION', $bare);
        $this->assertStringNotContainsString('URL', $bare);
        $this->assertStringNotContainsString('CATEGORIES', $bare);
    }

} //@formatter:on
