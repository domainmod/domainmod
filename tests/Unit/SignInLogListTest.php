<?php
/**
 * /tests/Unit/SignInLogListTest.php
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

use DomainMOD\SignInLogList;
use DomainMOD\Tests\Support\RecordingExport;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The Sign-In Log's list (see DomainMOD\SignInLogList, admin/sign-in-log/): its filters, order, cells, export cells,
 * the endpoint's refusals, and the list turning off its search box.
 */
class SignInLogListTest extends TestCase
{
    protected static function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    protected static function row(array $values)
    {
        return (object) ($values + array('id' => 1, 'event' => 'failed', 'user_id' => 0, 'username' => '', 'method' => 'password',
            'detail' => 'unknown_user', 'ip' => '203.0.113.9', 'attempts' => 1, 'logged_time' => '2026-12-01 10:00:00',
            'last_time' => '2026-12-01 10:00:00', 'user_exists' => 0));
    }

    public function testTheFiltersAreCheckedAndBound()
    {
        $state = SignInLogList::normalizeState(array('event' => 'failed', 'user' => '7', 'range' => '7'));
        $this->assertSame(array('event' => 'failed', 'user' => 7, 'range' => '7', 'daterange' => '', 'range_invalid' => false), $state);
        // Anything else falls back to All and the default range
        $state = SignInLogList::normalizeState(array('event' => 'drop', 'user' => '-1', 'range' => 'x', 'daterange' => array()));
        $this->assertSame(array('event' => '', 'user' => 0, 'range' => '30', 'daterange' => '', 'range_invalid' => false), $state);
        $state = SignInLogList::normalizeState(array('range' => 'custom', 'daterange' => '2026-12-05 - 2026-12-01'));
        $this->assertTrue($state['range_invalid']);
        // and falls back to the default range, never to no range at all
        $this->assertSame(array('30', ''), array($state['range'], $state['daterange']));

        $list = new SignInLogList(new RecordingPdo());
        $parts = $list->filterParts(SignInLogList::normalizeState(array('event' => 'failed', 'user' => '7')), '2026-12-01 08:00:00', '2026-12-02 08:00:00');
        $this->assertSame(" AND sl.event = :event AND sl.user_id = :user_id AND sl.last_time >= :from_time AND sl.last_time < :to_time", $parts['sql']);
        $this->assertSame(array('event' => 'failed', 'user_id' => 7, 'from_time' => '2026-12-01 08:00:00', 'to_time' => '2026-12-02 08:00:00'), $parts['params']);
        $unknown = $list->filterParts(SignInLogList::normalizeState(array('user' => 'unknown')), '', '');
        $this->assertSame(" AND sl.user_id = 0 AND sl.event = 'failed' AND sl.detail = 'unknown_user'", $unknown['sql']);
        $none = $list->filterParts(SignInLogList::normalizeState(array('user' => 'none')), '', '');
        $this->assertSame(" AND sl.user_id = 0 AND NOT (sl.event = 'failed' AND sl.detail = 'unknown_user')", $none['sql']);
    }

    public function testTheOrderAlwaysEndsNewestFirst()
    {
        $this->assertSame(' ORDER BY sl.last_time DESC, sl.last_time DESC, sl.id DESC',
            SignInLogList::orderSql(array(), SignInLogList::sortMap(), SignInLogList::defaultOrder()));
        $this->assertSame(' ORDER BY sl.ip ASC, sl.last_time DESC, sl.id DESC',
            SignInLogList::orderSql(array(array(3, 'asc')), SignInLogList::sortMap(), SignInLogList::defaultOrder()));
        // Details can't be sorted, so a request for it falls back to the default
        $this->assertSame(' ORDER BY sl.last_time DESC, sl.last_time DESC, sl.id DESC',
            SignInLogList::orderSql(array(array(5, 'asc')), SignInLogList::sortMap(), SignInLogList::defaultOrder()));
    }

    public function testCellsEscapeANameAndDescribeFoldedAndOverflowRows()
    {
        if (!defined('WEB_ROOT')) define('WEB_ROOT', '');
        $list = new SignInLogList(new RecordingPdo(), 'UTC');
        $cells = $list->cells(self::row(array('event' => 'failed', 'detail' => 'wrong_password', 'user_id' => 4,
            'username' => '&lt;script&gt;', 'user_exists' => 1, 'attempts' => 3, 'logged_time' => '2026-12-01 10:00:00',
            'last_time' => '2026-12-01 10:07:00')));
        $this->assertStringContainsString('&lt;script&gt;</a>', $cells[2]);
        $this->assertStringContainsString('/admin/users/edit.php?uid=4', $cells[2]);
        $this->assertSame('Wrong Password. 3 attempts from 10:00 to 10:07', $cells[5]);

        $this->assertSame('Unknown Username', $list->userText(self::row(array())));
        $this->assertSame('No Account', $list->userText(self::row(array('detail' => 'many_unknown'))));

        // An overflow row says the hour it covers, whatever its count, with dates when it crosses midnight
        $overflow = self::row(array('detail' => 'many_unknown', 'attempts' => 1, 'logged_time' => '2026-12-01 23:00:00',
            'last_time' => '2026-12-01 23:40:00'));
        $this->assertSame('More Failed Sign-Ins for Unknown Usernames. 1 more attempt in the hour from 23:00, at 23:40', $list->detailsText($overflow));
        // (Tokyo is UTC+9 all year)
        $crossing = new SignInLogList(new RecordingPdo(), 'Asia/Tokyo');
        $this->assertStringContainsString('from 2026-12-01 19:00 to 2026-12-02 01:00', $crossing->detailsText(self::row(array(
            'attempts' => 2, 'logged_time' => '2026-12-01 10:00:00', 'last_time' => '2026-12-01 16:00:00'))));
    }

    /*
     * A folded row whose attempts straddle the end of daylight saving time shows each time's UTC offset (5.01.0 small
     * fixes): 05:58 and 06:02 UTC on 2026-11-01 are 01:58 EDT and 01:02 EST in New York, which read as running backward
     */
    public function testARangeAcrossADaylightSavingChangeShowsItsOffsets()
    {
        $list = new SignInLogList(new RecordingPdo(), 'America/New_York');
        $this->assertSame('Wrong Password. 2 attempts from 01:58 UTC-04:00 to 01:02 UTC-05:00', $list->detailsText(self::row(array(
            'detail' => 'wrong_password', 'attempts' => 2, 'logged_time' => '2026-11-01 05:58:00', 'last_time' => '2026-11-01 06:02:00'))));
        // An overflow row covers one UTC hour, and a zone whose offset is a half hour off UTC changes inside one:
        // Adelaide went from UTC+10:30 to UTC+09:30 at 16:30 UTC on 2026-04-04
        $adelaide = new SignInLogList(new RecordingPdo(), 'Australia/Adelaide');
        $this->assertStringContainsString('in the hour from 02:30 UTC+10:30, the last at 02:20 UTC+09:30', $adelaide->detailsText(self::row(array(
            'detail' => 'many_unknown', 'attempts' => 3, 'logged_time' => '2026-04-04 16:00:00', 'last_time' => '2026-04-04 16:50:00'))));
        // Without a change, no offsets
        $this->assertSame('Wrong Password. 2 attempts from 08:58 to 09:02', $list->detailsText(self::row(array(
            'detail' => 'wrong_password', 'attempts' => 2, 'logged_time' => '2026-12-01 13:58:00', 'last_time' => '2026-12-01 14:02:00'))));
    }

    /*
     * The Time column shows UTC offsets on a day with a repeated hour (small fixes batch 4): 05:20 and 06:10 UTC on
     * 2026-11-01 are 01:20 EDT and 01:10 EST in New York, so the newer row would read as earlier. Every time that day
     * gets its offset, a day without a repeated hour (the start of daylight saving time included) gets none, and the
     * export's Time column matches the page's
     */
    public function testTheTimeColumnShowsOffsetsOnADayWithARepeatedHour()
    {
        if (!defined('WEB_ROOT')) define('WEB_ROOT', '');
        $pdo = new RecordingPdo();
        $list = new SignInLogList($pdo, 'America/New_York');
        $time = function ($utc) use ($list) {
            return $list->cells(self::row(array('logged_time' => $utc, 'last_time' => $utc)))[0];
        };
        $this->assertSame('<bdi dir="ltr" class="text-nowrap">2026-11-01 01:20 UTC-04:00</bdi>', $time('2026-11-01 05:20:00'));
        $this->assertSame('<bdi dir="ltr" class="text-nowrap">2026-11-01 01:10 UTC-05:00</bdi>', $time('2026-11-01 06:10:00'));
        // The rest of that day too, from just after midnight to just before the next one
        $this->assertStringContainsString('2026-11-01 00:05 UTC-04:00', $time('2026-11-01 04:05:00'));
        $this->assertStringContainsString('2026-11-01 23:55 UTC-05:00', $time('2026-11-02 04:55:00'));
        // The days either side, and the start of daylight saving time (an hour skipped, none repeated), get none
        $this->assertStringContainsString('2026-10-31 23:55</bdi>', $time('2026-11-01 03:55:00'));
        $this->assertStringContainsString('2026-11-02 00:05</bdi>', $time('2026-11-02 05:05:00'));
        $this->assertStringContainsString('2026-03-08 03:10</bdi>', $time('2026-03-08 07:10:00'));
        // A zone without daylight saving time never does
        $this->assertStringContainsString('2026-11-01 14:10</bdi>', (new SignInLogList($pdo, 'Asia/Tokyo'))->cells(self::row(array('last_time' => '2026-11-01 05:10:00')))[0]);
        // A zone with a half-hour offset (Adelaide, 2026-04-05, back an hour), and the export
        $adelaide = new SignInLogList($pdo, 'Australia/Adelaide');
        $this->assertSame('2026-04-05 02:20 UTC+09:30', $adelaide->exportCells(new RecordingExport($pdo), self::row(array('last_time' => '2026-04-04 16:50:00')))[0]);
        $this->assertSame('2026-11-01 01:10 UTC-05:00', $list->exportCells(new RecordingExport($pdo), self::row(array('last_time' => '2026-11-01 06:10:00')))[0]);
        // A change of half an hour (Lord Howe Island, 2026-04-05, 02:00 back to 01:30)
        $lord_howe = new SignInLogList($pdo, 'Australia/Lord_Howe');
        $this->assertSame('2026-04-05 01:40 UTC+11:00', $lord_howe->exportCells(new RecordingExport($pdo), self::row(array('last_time' => '2026-04-04 14:40:00')))[0]);
        $this->assertSame('2026-04-05 01:40 UTC+10:30', $lord_howe->exportCells(new RecordingExport($pdo), self::row(array('last_time' => '2026-04-04 15:10:00')))[0]);
        // A repeated midnight (Havana, 2025-11-02, 01:00 back to 00:00): both 00:10s get their offsets, and the day
        // before doesn't
        $havana = new SignInLogList($pdo, 'America/Havana');
        $this->assertSame('2025-11-02 00:10 UTC-04:00', $havana->exportCells(new RecordingExport($pdo), self::row(array('last_time' => '2025-11-02 04:10:00')))[0]);
        $this->assertSame('2025-11-02 00:10 UTC-05:00', $havana->exportCells(new RecordingExport($pdo), self::row(array('last_time' => '2025-11-02 05:10:00')))[0]);
        $this->assertSame('2025-11-01 23:50', $havana->exportCells(new RecordingExport($pdo), self::row(array('last_time' => '2025-11-02 03:50:00')))[0]);
        // An unset time stays empty
        $this->assertFalse($list->dayRepeatsAnHour('1970-01-01 00:00:00'));
    }

    public function testExportCellsAreProtected()
    {
        $pdo = new RecordingPdo();
        $list = new SignInLogList($pdo, 'UTC');
        $cells = $list->exportCells(new RecordingExport($pdo), self::row(array('user_id' => 4, 'username' => '=cmd()', 'detail' => 'wrong_password')));
        $this->assertNotSame('=cmd()', $cells[2]);
        $this->assertStringEndsWith('=cmd()', $cells[2]);
    }

    // The endpoint answers in JSON: 401 for a session that isn't valid, 403 for a user who isn't an administrator by the
    // live flags, never a redirect, and refuses a search
    public function testTheEndpointRefusesEveryoneButAdministrators()
    {
        $source = self::source('admin/sign-in-log/list-data.php');
        $this->assertStringContainsString("if (\$system->authCheckResult() !== 'valid') {", $source);
        $this->assertStringContainsString("if ((int) (\$system->authFlags()['admin'] ?? 0) !== 1) \$respond(403,", $source);
        $this->assertStringContainsString("|| isset(\$_GET['search'])) \$respond(400,", $source);
        $this->assertStringNotContainsString('header(\'Location', $source);
        $this->assertStringContainsString('DomainMOD\\SignInLog::isOff()', $source);
        $page = self::source('admin/sign-in-log/index.php');
        $this->assertStringContainsString("\$system->checkAdminUser(\$system->authFlags()['admin']);", $page);
        $this->assertStringContainsString("'noSearch' => true,", $page);
        $this->assertStringNotContainsString('searchLinks', $page);
    }

    // The list's script leaves the search out of every request and link when noSearch is set, and every other list keeps
    // its search
    public function testTheScriptTurnsOffSearchOnlyForThisList()
    {
        $script = self::source('js/server-list.js');
        $this->assertStringContainsString("var no_search = config.noSearch === true;", $script);
        $this->assertStringContainsString("if (no_search) delete data.search;", $script);
        $this->assertStringContainsString('"searching": !no_search,', $script);
        $this->assertStringContainsString('Object.keys(no_search ? {} : (config.searchLinks || {}))', $script);
        foreach (array('history/index.php', 'domains/index.php') as $file) {
            $this->assertStringNotContainsString('noSearch', self::source($file), $file);
        }
    }

} //@formatter:on
