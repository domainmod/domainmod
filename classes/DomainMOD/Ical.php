<?php
/**
 * /classes/DomainMOD/Ical.php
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
namespace DomainMOD;

/*
 * The small part of iCalendar (RFC 5545) the calendar feed needs (see CalendarFeed and calendar.php): TEXT values
 * escaped, content lines folded at 75 octets without splitting a UTF-8 character, CRLF line ends, all-day dates, and
 * UTC times. No library, since the format needed here is small and the vendored libraries don't include one.
 */
class Ical
{
    // The most octets on one content line, the line break not counted (RFC 5545, section 3.1)
    const LINE_OCTETS = 75;
    const CRLF = "\r\n";

    /*
     * A TEXT value escaped (RFC 5545, section 3.3.11): backslashes, semicolons, and commas get a backslash before them,
     * and a line break becomes \n. Any other control character is left out, since it can't appear in a content line.
     */
    public static function text($value)
    {
        $value = str_replace(array("\r\n", "\r"), "\n", (string) $value);
        $value = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $value);
        return str_replace(array('\\', ';', ',', "\n"), array('\\\\', '\;', '\,', '\n'), $value);
    }

    // A list of TEXT values (such as CATEGORIES), each escaped, separated by commas
    public static function textList(array $values)
    {
        return implode(',', array_map(array(self::class, 'text'), $values));
    }

    /*
     * One content line, $name and its value already escaped, folded so no line is longer than LINE_OCTETS octets: each
     * line after the first starts with a space, which counts toward its length, and a UTF-8 character is never split.
     * Ends with CRLF.
     */
    public static function line($name, $value)
    {
        $line = $name . ':' . $value;
        if (strlen($line) <= self::LINE_OCTETS) return $line . self::CRLF;

        $folded = '';
        $limit = self::LINE_OCTETS;
        $current = '';
        foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: str_split($line) as $character) {
            if (strlen($current) + strlen($character) > $limit) {
                $folded .= $current . self::CRLF;
                // The continuation line's leading space counts toward its length
                $current = ' ';
            }
            $current .= $character;
        }
        return $folded . $current . self::CRLF;
    }

    // An all-day date (YYYY-MM-DD) as a DATE value (YYYYMMDD)
    public static function date($date)
    {
        return str_replace('-', '', substr((string) $date, 0, 10));
    }

    // The day after an all-day date (YYYY-MM-DD), as a DATE value, for an event's DTEND
    public static function dayAfter($date)
    {
        return (new \DateTimeImmutable(substr((string) $date, 0, 10), new \DateTimeZone('UTC')))->modify('+1 day')->format('Ymd');
    }

    // A Unix time as a UTC DATE-TIME value (YYYYMMDDTHHMMSSZ)
    public static function stamp($time)
    {
        return gmdate('Ymd\THis\Z', (int) $time);
    }

    /*
     * The calendar's opening lines: VERSION, PRODID, CALSCALE, the name and description calendar apps show, the refresh
     * hints some apps read, and a fixed VTIMEZONE for UTC, which no event uses, so the calendar always has a component
     * even when it has no events (RFC 5545 requires one). No METHOD, since a subscription is a plain snapshot of a
     * calendar, not an iTIP message. $name and $description are plain text.
     */
    public static function calendarStart($product, $name, $description, $refresh = 'PT6H')
    {
        return 'BEGIN:VCALENDAR' . self::CRLF
            . self::line('VERSION', '2.0')
            . self::line('PRODID', self::text($product))
            . self::line('CALSCALE', 'GREGORIAN')
            . self::line('X-WR-CALNAME', self::text($name))
            . self::line('X-WR-CALDESC', self::text($description))
            . self::line('REFRESH-INTERVAL;VALUE=DURATION', $refresh)
            . self::line('X-PUBLISHED-TTL', $refresh)
            . 'BEGIN:VTIMEZONE' . self::CRLF
            . self::line('TZID', 'UTC')
            . 'BEGIN:STANDARD' . self::CRLF
            . self::line('DTSTART', '19700101T000000')
            . self::line('TZOFFSETFROM', '+0000')
            . self::line('TZOFFSETTO', '+0000')
            . self::line('TZNAME', 'UTC')
            . 'END:STANDARD' . self::CRLF
            . 'END:VTIMEZONE' . self::CRLF;
    }

    public static function calendarEnd()
    {
        return 'END:VCALENDAR' . self::CRLF;
    }

    /*
     * One all-day event, returned as two parts so a caller can hash it without the part that changes on every fetch:
     * the event without its DTSTAMP line, and the DTSTAMP line, which goes straight after BEGIN:VEVENT. $event has:
     *   'uid'         the event's unique id
     *   'date'        its date (YYYY-MM-DD)
     *   'summary'     plain text
     *   'description' plain text, one fact per line ("\n" between them), or ''
     *   'url'         the item's address, or ''
     *   'categories'  a list of plain text categories
     * Every event is TRANSPARENT, so it never shows anyone as busy.
     */
    public static function event(array $event, $stamp_time)
    {
        $body = self::line('UID', self::text($event['uid']))
            . self::line('DTSTART;VALUE=DATE', self::date($event['date']))
            . self::line('DTEND;VALUE=DATE', self::dayAfter($event['date']))
            . self::line('SUMMARY', self::text($event['summary']));
        if ((string) ($event['description'] ?? '') !== '') $body .= self::line('DESCRIPTION', self::text($event['description']));
        // A URI value isn't TEXT, so it isn't escaped, and the address never holds a line break
        if ((string) ($event['url'] ?? '') !== '') $body .= self::line('URL', str_replace(array("\r", "\n"), '', $event['url']));
        if (!empty($event['categories'])) $body .= self::line('CATEGORIES', self::textList($event['categories']));
        $body .= self::line('TRANSP', 'TRANSPARENT');
        return array('BEGIN:VEVENT' . self::CRLF . $body . 'END:VEVENT' . self::CRLF,
            self::line('DTSTAMP', self::stamp($stamp_time)));
    }

    // An event as it's written: event()'s parts, with the DTSTAMP line after BEGIN:VEVENT
    public static function withStamp(array $parts)
    {
        return 'BEGIN:VEVENT' . self::CRLF . $parts[1] . substr($parts[0], strlen('BEGIN:VEVENT' . self::CRLF));
    }

} //@formatter:on
