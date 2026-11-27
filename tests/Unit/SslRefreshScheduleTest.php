<?php
/**
 * /tests/Unit/SslRefreshScheduleTest.php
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

use DomainMOD\SslRefreshSchedule as S;
use PHPUnit\Framework\TestCase;

/*
 * The Refresh SSL Certificates task's schedule rules (SslRefreshSchedule), with no database: which certificates it
 * reads, when one is due, its next check, the back-off, and the columns each kind of outcome writes.
 */
class SslRefreshScheduleTest extends TestCase
{
    private function scheduleRow(array $values = array())
    {
        return $values + array('last_attempt' => S::UNSET_TIME, 'last_turn' => S::UNSET_TIME, 'last_success' => S::UNSET_TIME,
            'next_due' => S::UNSET_TIME, 'hold_until' => S::UNSET_TIME, 'failures' => 0, 'last_result' => '', 'revision' => 1);
    }

    private function now()
    {
        return strtotime('2026-11-26 12:00:00 UTC');
    }

    // Live certificates are read, and Expired ones only within 30 days of their expiry date
    public function testLiveAndRecentlyExpiredCertificatesAreRead()
    {
        $now = $this->now();
        foreach (array(1, 2, 3, 5, 9, '1') as $active) $this->assertTrue(S::isEligible($active, '2020-01-01', $now));
        $this->assertTrue(S::isEligible(0, '2026-10-27', $now));
        $this->assertTrue(S::isEligible('0', '2026-11-25', $now));
        $this->assertFalse(S::isEligible(0, '2026-10-26', $now));
        $this->assertFalse(S::isEligible(10, '2026-11-25', $now));
    }

    // A certificate with no row is due, and a hold puts it off whatever else is due
    public function testNoRowIsDueAndAHoldWins()
    {
        $now = $this->now();
        $this->assertTrue(S::isDue(null, '2030-01-01', $now));
        $this->assertTrue(S::isDue($this->scheduleRow(), '2030-01-01', $now));
        $this->assertFalse(S::isDue($this->scheduleRow(array('hold_until' => S::stamp($now + 60))), '2030-01-01', $now));
    }

    // A week after a success, or a day once within 30 days of expiry, unless it's backing off
    public function testWeeklyThenDailyNearExpiry()
    {
        $now = $this->now();
        $checked = $this->scheduleRow(array('last_success' => S::stamp($now - 2 * S::DAY), 'next_due' => S::stamp($now + 5 * S::DAY)));
        $this->assertFalse(S::isDue($checked, '2027-06-01', $now));
        $this->assertTrue(S::isDue($checked, '2026-12-20', $now));
        $this->assertTrue(S::isDue($checked, '2026-11-01', $now));
        // backing off: next_due decides
        $failing = array('failures' => 2) + $checked;
        $this->assertFalse(S::isDue($failing, '2026-12-20', $now));
        // checked within the last day
        $recent = array('last_success' => S::stamp($now - 3600)) + $checked;
        $this->assertFalse(S::isDue($recent, '2026-12-20', $now));
    }

    // After a success, the next check is a week later, but never after the day the 30-day window starts
    public function testTheNextDueDateAfterASuccess()
    {
        $now = $this->now();
        $this->assertSame($now + 7 * S::DAY, S::nextDueAfterSuccess('2027-06-01', $now));
        $this->assertSame($now + S::DAY, S::nextDueAfterSuccess('2026-12-01', $now));
        $this->assertSame(strtotime('2026-11-30 00:00:00 UTC'), S::nextDueAfterSuccess('2026-12-30', $now));
        $this->assertSame($now + S::DAY, S::nextDueAfterSuccess('not a date', $now));
    }

    public function testFailuresBackOffUpToThirtyDays()
    {
        $this->assertSame(S::DAY, S::backoff(1));
        $this->assertSame(2 * S::DAY, S::backoff(2));
        $this->assertSame(16 * S::DAY, S::backoff(5));
        $this->assertSame(30 * S::DAY, S::backoff(6));
        $this->assertSame(30 * S::DAY, S::backoff(400));
    }

    // The next check from the same rules: the near-expiry date while it isn't backing off, never before a hold
    public function testTheNextCheck()
    {
        $now = $this->now();
        $this->assertNull(S::nextCheck(null, '2027-01-01'));
        $status = $this->scheduleRow(array('last_success' => S::stamp($now), 'next_due' => S::stamp($now + 7 * S::DAY)));
        $this->assertSame($now + 7 * S::DAY, S::nextCheck($status, '2027-06-01'));
        $this->assertSame($now + S::DAY, S::nextCheck($status, '2026-12-01'));
        $this->assertSame($now + 7 * S::DAY, S::nextCheck(array('failures' => 1) + $status, '2026-12-01'));
        $this->assertSame($now + 9 * S::DAY, S::nextCheck(array('hold_until' => S::stamp($now + 9 * S::DAY)) + $status, '2027-06-01'));
    }

    public function testWhichResultsAreFailures()
    {
        foreach (array('ok', 'untrusted', 'expired', '') as $result) $this->assertFalse(S::isFailure($result), $result);
        foreach (array('timeout', 'name_mismatch', 'save_failed', 'label', 'outside') as $result) {
            $this->assertTrue(S::isFailure($result), $result);
        }
    }

    // A success clears the back-off and the hold, and works out next_due from the expiry date after the read
    public function testASuccessWritesEveryColumn()
    {
        $now = $this->now();
        $row = S::row(S::SUCCESS, $this->scheduleRow(array('failures' => 4, 'hold_until' => S::stamp($now + 60))), 'untrusted',
            $now - 5, '2027-06-01', $now);
        $this->assertSame(array('last_attempt' => S::stamp($now - 5), 'last_turn' => S::stamp($now),
            'last_success' => S::stamp($now - 5), 'next_due' => S::stamp($now - 5 + 7 * S::DAY), 'hold_until' => S::UNSET_TIME,
            'failures' => 0, 'last_result' => 'untrusted'), $row);
    }

    // The task's failure counts toward the back-off, and a host it can't work out waits the full 30 days
    public function testTheTasksFailuresBackOff()
    {
        $now = $this->now();
        $row = S::row(S::FAILURE, $this->scheduleRow(array('failures' => 2)), 'timeout', $now, '2027-06-01', $now);
        $this->assertSame(3, $row['failures']);
        $this->assertSame(S::stamp($now + 4 * S::DAY), $row['next_due']);
        $this->assertSame('timeout', $row['last_result']);
        $this->assertArrayNotHasKey('last_success', $row);

        $row = S::row(S::UNUSABLE, null, 'label', 0, '2027-06-01', $now);
        $this->assertSame(1, $row['failures']);
        $this->assertSame(S::stamp($now + 30 * S::DAY), $row['next_due']);
        $this->assertArrayNotHasKey('last_attempt', $row);
    }

    // A failed click records its result only, so it never moves the next check or the back-off
    public function testAFailedClickOnlyRecordsItsResult()
    {
        $now = $this->now();
        $this->assertSame(array('last_attempt' => S::stamp($now), 'last_result' => 'no_connect'),
            S::row(S::CLICK_FAILURE, $this->scheduleRow(array('failures' => 3)), 'no_connect', $now, '2027-06-01', $now));
    }

    // A hold never touches last_result or last_success, so the Refresh Status filter can't move without a new lookup
    public function testAHoldOnlyHolds()
    {
        $now = $this->now();
        $this->assertSame(array('last_turn' => S::stamp($now), 'hold_until' => S::stamp($now + 3600)),
            S::row(S::HOLD_KIND, $this->scheduleRow(array('last_result' => 'timeout')), 'deferred', 0, '2027-06-01', $now));
        $this->assertNull(S::row(S::NONE, null, '', 0, '2027-06-01', $now));
    }

} //@formatter:on
