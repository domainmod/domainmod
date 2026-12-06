<?php
/**
 * /classes/DomainMOD/TaskResult.php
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
 * What one run of a scheduled task came to (see ScheduledTask::run()), for TaskRunner to record and Run Now to show.
 *
 * status is 'success', 'nothing' (it worked, with nothing to do), 'failed', or 'busy' (it couldn't start its work because
 * DomainMOD was busy, such as the clean-up's fee-change lock staying busy: the task stays due, and it counts as neither
 * a success nor a failure). retry says, for a failure, whether a retry can help (see Scheduler::nextRunAfter()). pending
 * counts work left for a retry with any status (only the expiry email's recipients use it). error is a code and its
 * values, never an exception's message (see ScheduledTask::errorText()). summary holds the counts the task returns, for
 * its log line and Run Now, and facts holds whatever else Run Now's messages read (such as whether the run was too short).
 */
class TaskResult
{
    const SUCCESS = 'success';
    const NOTHING = 'nothing';
    const FAILED = 'failed';
    const BUSY = 'busy';
    // Only Scheduler::recoverInterrupted() records it, for an attempt that was cut off (no task returns it)
    const INTERRUPTED = 'interrupted';

    public $status;
    public $retry = true;
    public $pending = 0;
    public $error = array();
    public $summary = array();
    public $facts = array();
    // Whether TaskRunner made it from an exception the task threw, rather than the task returning it
    public $caught = false;

    public function __construct($status, array $summary = array(), array $facts = array())
    {
        $this->status = $status;
        $this->summary = $summary;
        $this->facts = $facts;
    }

    public static function success(array $summary = array(), array $facts = array())
    {
        return new self(self::SUCCESS, $summary, $facts);
    }

    public static function nothing(array $summary = array(), array $facts = array())
    {
        return new self(self::NOTHING, $summary, $facts);
    }

    public static function busy(array $facts = array())
    {
        return new self(self::BUSY, array(), $facts);
    }

    // A failure with its error code and values (see ScheduledTask::errorText()), retried unless $retry is false
    public static function failed($code, array $values = array(), $retry = true, array $summary = array(), array $facts = array())
    {
        $result = new self(self::FAILED, $summary, $facts);
        $result->error = array('code' => (string) $code) + $values;
        $result->retry = (bool) $retry;
        return $result;
    }

    // Whether the task worked ('success' or 'nothing')
    public function isWorking()
    {
        return $this->status === self::SUCCESS || $this->status === self::NOTHING;
    }

    // Whether it counts as a failure: one the task reported or an exception, or an attempt that was cut off
    public function isFailed()
    {
        return $this->status === self::FAILED || $this->status === self::INTERRUPTED;
    }

    public function isBusy()
    {
        return $this->status === self::BUSY;
    }

    // A fact Run Now's messages read, or $default when the task didn't give it
    public function fact($name, $default = null)
    {
        return array_key_exists($name, $this->facts) ? $this->facts[$name] : $default;
    }

} //@formatter:on
