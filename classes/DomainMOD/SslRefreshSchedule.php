<?php
/**
 * /classes/DomainMOD/SslRefreshSchedule.php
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
 * The Refresh SSL Certificates task's schedule rules, with no database: which certificates it reads, when one is due,
 * when it's next checked, how failures back off, and which ssl_refresh_status columns each kind of outcome writes (see
 * SslRefresh::refreshDue()). Built like DomainRefreshSchedule, whose time helpers it uses: times are Unix timestamps,
 * and stored times are UTC 'Y-m-d H:i:s' strings, '1970-01-01 00:00:00' when unset.
 *
 * A certificate is due SCHEDULE_DAYS after its last successful read, or SCHEDULE_DAYS_NEAR_EXPIRY after it once its
 * expiry date is within NEAR_EXPIRY_DAYS (or past), since certificates usually renew in their last 30 days. The
 * near-expiry rule only applies while it isn't backing off after failures. A hold (a certificate someone was refreshing
 * at that moment, or a lookup put off by the pacing between connections to one address) waits HOLD seconds and never
 * changes last_result or last_success, so last_result always holds the last real lookup's result.
 */
class SslRefreshSchedule
{
    const SCHEDULE_DAYS = 7;
    const SCHEDULE_DAYS_NEAR_EXPIRY = 1;
    const NEAR_EXPIRY_DAYS = 30;
    const BACKOFF_MAX_DAYS = 30; // a failure waits 1 day, then 2, 4, 8, and so on, up to this
    const HOLD = 3600;           // seconds a certificate waits after a hold

    const DAY = 86400;
    const UNSET_TIME = '1970-01-01 00:00:00';

    // The kinds of outcome a refresh can have (see row())
    const SUCCESS = 'success';             // the certificate was read and saved (or nothing had changed)
    const FAILURE = 'failure';             // the task's lookup failed, or its changes couldn't be saved
    const UNUSABLE = 'unusable';           // the task couldn't work out the host (label or outside)
    const CLICK_FAILURE = 'click_failure'; // a clicked Refresh's lookup failed, or its changes couldn't be saved
    const HOLD_KIND = 'hold';              // put off (busy or pacing), with no failure counted
    const NONE = 'none';                   // nothing to write (a stale result, or a certificate that's gone)

    // The lookup results that are a successful read (SslLookup::$saved_codes): every other stored result is a failure
    const SUCCESS_RESULTS = array('ok', 'untrusted', 'expired');

    // The statuses of a live certificate (SslList::LIVE_STATUSES), and Expired's
    const LIVE_STATUSES = array(1, 2, 3, 4, 5, 6, 7, 8, 9);
    const EXPIRED_STATUS = 0;

    // The columns of ssl_refresh_status a write sets (apart from ssl_id and revision), with their defaults
    const COLUMNS = array('last_attempt' => self::UNSET_TIME, 'last_turn' => self::UNSET_TIME,
        'last_success' => self::UNSET_TIME, 'next_due' => self::UNSET_TIME, 'hold_until' => self::UNSET_TIME,
        'failures' => 0, 'last_result' => '');

    public static function time($stamp)
    {
        return DomainRefreshSchedule::time($stamp);
    }

    public static function stamp($time)
    {
        return DomainRefreshSchedule::stamp($time);
    }

    // The last expiry date that counts as near expiry at $now (inclusive), as the candidate query compares it
    public static function nearExpiryDate($now)
    {
        return gmdate('Y-m-d', (int) $now + self::NEAR_EXPIRY_DAYS * self::DAY);
    }

    // The earliest expiry date an Expired certificate can have and still be read (NEAR_EXPIRY_DAYS ago, inclusive)
    public static function expiredSinceDate($now)
    {
        return gmdate('Y-m-d', (int) $now - self::NEAR_EXPIRY_DAYS * self::DAY);
    }

    public static function isNearExpiry($expiry_date, $now)
    {
        return (string) $expiry_date <= self::nearExpiryDate($now);
    }

    /*
     * Whether the task reads a certificate at all: a live one (statuses 1 to 9), or an Expired one whose expiry date is
     * within the last NEAR_EXPIRY_DAYS, so a renewal installed just after it was marked Expired is still found. With an
     * Order Expiry Date ($order_date, see SslOrderDate), the window runs from the later of the two dates, so a
     * certificate kept Active past its expiry date while its order ran is still read after the order ends.
     */
    public static function isEligible($active, $expiry_date, $now, $order_date = '')
    {
        $active = (int) $active;
        if (in_array($active, self::LIVE_STATUSES, true)) return true;

        $latest = SslOrderDate::latestDate(array('expiry_date' => (string) $expiry_date, 'order_expiry_date' => (string) $order_date));
        return $active === self::EXPIRED_STATUS && $latest >= self::expiredSinceDate($now);
    }

    // When the certificate enters its near-expiry window, or 0 for a date that can't be read (see
    // DomainRefreshSchedule::windowStart())
    public static function windowStart($expiry_date)
    {
        $start = DomainRefreshSchedule::windowStart($expiry_date);
        if ($start <= 0) return 0;

        // DomainRefreshSchedule's window is longer, so it's moved to this one's
        $start += (DomainRefreshSchedule::NEAR_EXPIRY_DAYS - self::NEAR_EXPIRY_DAYS) * self::DAY;
        return max(0, $start);
    }

    // When a certificate is due after a success that started at $started: a day later near expiry, otherwise a week
    // later, but never after the day it enters its near-expiry window
    public static function nextDueAfterSuccess($expiry_date, $started)
    {
        $window = self::windowStart($expiry_date);
        if ($window <= $started) return (int) $started + self::SCHEDULE_DAYS_NEAR_EXPIRY * self::DAY;
        return (int) min($started + self::SCHEDULE_DAYS * self::DAY, $window);
    }

    // The wait after the $failures-th failure in a row (seconds): 1 day, doubling each time, up to BACKOFF_MAX_DAYS
    public static function backoff($failures)
    {
        $failures = max(1, (int) $failures);
        $days = $failures > 6 ? self::BACKOFF_MAX_DAYS : min(self::BACKOFF_MAX_DAYS, 2 ** ($failures - 1));
        return $days * self::DAY;
    }

    /*
     * Whether a certificate is due at $now, from its status row ($status, null when it has none) and its current expiry
     * date: the candidate query's rules (whether it's read at all is isEligible())
     */
    public static function isDue($status, $expiry_date, $now)
    {
        if ($status === null) return true;
        if (self::time($status['hold_until']) > $now) return false;
        if (self::time($status['next_due']) <= $now) return true;

        return self::isNearExpiry($expiry_date, $now) && self::time($status['last_success']) + self::DAY <= $now
            && (int) $status['failures'] === 0;
    }

    /*
     * When the task will next find the certificate due (a timestamp), from the same rules as isDue(), or null when it has
     * no status row (never checked)
     */
    public static function nextCheck($status, $expiry_date)
    {
        if ($status === null) return null;

        $next = self::time($status['next_due']);
        if ((int) $status['failures'] === 0) {
            $next = min($next, max(self::windowStart($expiry_date), self::time($status['last_success']) + self::DAY));
        }

        return max($next, self::time($status['hold_until']));
    }

    // Whether a stored last_result is a failure ('' is no result yet, as a row only holds have written has)
    public static function isFailure($result)
    {
        return (string) $result !== '' && !in_array((string) $result, self::SUCCESS_RESULTS, true);
    }

    /*
     * The status columns an outcome writes, as column => value, or null when it writes nothing. $status is the row read
     * before the lookup (null when there was none), $result is the lookup's code, $started when the lookup started (a
     * timestamp, 0 for now), and $expiry_date the certificate's expiry date after the refresh.
     *
     * A failed click records its result without counting toward the back-off or moving next_due, so a person's retries
     * can't push the next scheduled check out. A host the task can't work out waits BACKOFF_MAX_DAYS, since nothing
     * changes until someone edits the certificate (which deletes its row, so it's due again).
     */
    public static function row($kind, $status, $result, $started, $expiry_date, $now)
    {
        $result = (string) $result;
        $started = (int) $started > 0 ? (int) $started : (int) $now;
        $failures = $status === null ? 0 : (int) $status['failures'];

        switch ($kind) {

            case self::SUCCESS:
                return array('last_attempt' => self::stamp($started), 'last_turn' => self::stamp($now),
                    'last_success' => self::stamp($started),
                    'next_due' => self::stamp(self::nextDueAfterSuccess($expiry_date, $started)),
                    'hold_until' => self::UNSET_TIME, 'failures' => 0, 'last_result' => $result);

            case self::FAILURE:
                $failures = min(65535, $failures + 1);
                return array('last_attempt' => self::stamp($started), 'last_turn' => self::stamp($now),
                    'next_due' => self::stamp($started + self::backoff($failures)), 'hold_until' => self::UNSET_TIME,
                    'failures' => $failures, 'last_result' => $result);

            case self::UNUSABLE:
                $failures = min(65535, $failures + 1);
                return array('last_turn' => self::stamp($now),
                    'next_due' => self::stamp($now + self::BACKOFF_MAX_DAYS * self::DAY), 'hold_until' => self::UNSET_TIME,
                    'failures' => $failures, 'last_result' => $result);

            case self::CLICK_FAILURE:
                return array('last_attempt' => self::stamp($started), 'last_result' => $result);

            case self::HOLD_KIND:
                return array('last_turn' => self::stamp($now), 'hold_until' => self::stamp($now + self::HOLD));

        }

        return null;
    }

} //@formatter:on
