<?php
/**
 * /classes/DomainMOD/TaskContext.php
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
 * What a scheduled task's run() is given (see ScheduledTask): whether it's Run Now (each task then passes Run Now's
 * true to its class, such as DomainRefresh::refreshDue(true)), the shared connection, the log, and the user Run Now
 * records in the Change History. On a scheduled run it also holds the daily slot being run (scheduledFor(), from
 * scheduler.scheduled_for, unset otherwise) and whether this attempt is a retry of that slot (isRetry()).
 */
class TaskContext
{
    protected $run_now;
    protected $pdo;
    protected $log;
    protected $user_id;
    protected $scheduled_for;
    protected $retry;
    protected $timezone;
    protected $scheduled_day;

    public function __construct($run_now, $pdo, $log = null, $user_id = 0, $scheduled_for = '1970-01-01 00:00:00',
        $retry = false, $timezone = 'UTC', $scheduled_day = '')
    {
        $this->scheduled_day = (string) $scheduled_day;
        $this->run_now = (bool) $run_now;
        $this->pdo = $pdo;
        $this->log = $log;
        $this->user_id = (int) $user_id;
        $this->scheduled_for = (string) $scheduled_for;
        $this->retry = (bool) $retry;
        $this->timezone = (string) $timezone;
    }

    public function runNow()
    {
        return $this->run_now;
    }

    public function pdo()
    {
        return $this->pdo;
    }

    public function log()
    {
        return $this->log;
    }

    public function userId()
    {
        return $this->user_id;
    }

    // The daily slot this attempt belongs to (UTC), or 1970-01-01 00:00:00 when there's none
    public function scheduledFor()
    {
        return $this->scheduled_for;
    }

    public function isRetry()
    {
        return $this->retry;
    }

    // The task's own time zone, which the scheduled day is worked out in (see ExpirationEmailTask)
    public function timezone()
    {
        return $this->timezone;
    }

    /*
     * The date of the scheduled slot in the task's time zone (Y-m-d), the day the expiry email records its sends for,
     * or '' when this attempt has no slot (Run Now, or before the database update). The runner gives the slot's own day
     * (see Scheduler::slotDay()), which stays right when the clocks going forward moved the run time past midnight.
     */
    public function scheduledDay()
    {
        if ($this->run_now || Time::isUnset($this->scheduled_for)) return '';
        if ($this->scheduled_day !== '') return $this->scheduled_day;
        $zone = Time::isKnownZone($this->timezone) ? Time::zone($this->timezone) : new \DateTimeZone('UTC');
        return (new \DateTimeImmutable($this->scheduled_for, new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
    }

} //@formatter:on
