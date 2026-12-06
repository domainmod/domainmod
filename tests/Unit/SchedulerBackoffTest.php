<?php
/**
 * /tests/Unit/SchedulerBackoffTest.php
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

use DomainMOD\Scheduler;
use DomainMOD\TaskResult;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Time;
use PHPUnit\Framework\TestCase;

/*
 * What a task's row records after an attempt (Scheduler::nextRunAfter(), Greg's answers of 2026-12-05). A task that runs
 * often keeps its normal times for its first 2 failures, then waits at least an hour. A daily task is tried again 30
 * minutes later, up to 3 times for its time, never at or after its next time. A failed Run Now leaves the schedule as it
 * was. Also the
 * time a daily attempt belongs to (lastSlot() and attemptSlot()), the recording of an attempt that was cut off
 * (recoverInterrupted()), and the raised time limit for keyed web runs, with its pause. Fixed clocks throughout.
 */
class SchedulerBackoffTest extends TestCase
{
    const FREQUENT = '*/10 * * * *';
    const DAILY = '0 7 * * *';

    // A task that runs often keeps its normal times for its first two failures, and waits at least an hour from the third
    public function testAFrequentTaskBacksOffFromItsThirdFailure()
    {
        $now = $this->at('2026-12-07 12:03:00');
        $failed = TaskResult::failed('exception');
        $expected = array(0 => '2026-12-07 12:10:00', 1 => '2026-12-07 12:10:00', 2 => '2026-12-07 13:10:00', 3 => '2026-12-07 13:10:00');
        foreach ($expected as $failures => $next_run) {
            $record = $this->scheduler()->nextRunAfter($failed, $this->task(self::FREQUENT, array('failures' => $failures)), $now);
            $this->assertSame($next_run, $record['next_run'], 'after ' . ($failures + 1) . ' failures');
            $this->assertSame($failures + 1, $record['failures']);
            $this->assertSame(TaskResult::FAILED, $record['last_result']);
        }
        // The streak's start is kept once it's set
        $record = $this->scheduler()->nextRunAfter($failed, $this->task(self::FREQUENT, array('failures' => 2,
            'failing_since' => '2026-12-07 11:00:00')), $now);
        $this->assertSame('2026-12-07 11:00:00', $record['failing_since']);
    }

    // A daily task is tried again 30 minutes later, 3 times for its time, then goes to its next time
    public function testADailyTaskRetriesThreeTimes()
    {
        $failed = TaskResult::failed('exception');
        $record = $this->scheduler()->nextRunAfter($failed, $this->task(self::DAILY), $this->at('2026-12-07 07:00:05'));
        $this->assertSame('2026-12-07 07:30:05', $record['next_run']);
        $this->assertSame(1, $record['retries']);
        $this->assertSame('2026-12-07 07:00:00', $record['scheduled_for']);

        foreach (array(1 => '2026-12-07 08:00:05', 2 => '2026-12-07 08:30:05') as $retries => $next_run) {
            $record = $this->scheduler()->nextRunAfter($failed, $this->task(self::DAILY, array('retries' => $retries,
                'scheduled_for' => '2026-12-07 07:00:00', 'failures' => $retries)), $this->at(gmdate('Y-m-d H:i:s', strtotime($next_run . ' UTC') - 1800)));
            $this->assertSame($next_run, $record['next_run'], 'retry ' . $retries);
            $this->assertSame($retries + 1, $record['retries']);
        }

        // After its third retry, its next time
        $record = $this->scheduler()->nextRunAfter($failed, $this->task(self::DAILY, array('retries' => 3,
            'scheduled_for' => '2026-12-07 07:00:00', 'failures' => 4)), $this->at('2026-12-07 08:30:05'));
        $this->assertSame('2026-12-08 07:00:00', $record['next_run']);
        $this->assertSame(0, $record['retries']);
        $this->assertSame('1970-01-01 00:00:00', $record['scheduled_for']);
        $this->assertSame(5, $record['failures']);

        // and a failure that says not to retry (a partial Data Warehouse build, say) goes there at once
        $record = $this->scheduler()->nextRunAfter(TaskResult::failed('dw', array(), false), $this->task(self::DAILY), $this->at('2026-12-07 07:00:05'));
        $this->assertSame('2026-12-08 07:00:00', $record['next_run']);
        $this->assertSame(0, $record['retries']);
    }

    // A Monday 23:00 report that fails retries past midnight, and its success goes to Tuesday's 23:00, so Tuesday's run
    // still happens
    public function testARetryPastMidnightKeepsTheNextDaysRun()
    {
        $expression = '0 23 * * *';
        $failed = TaskResult::failed('exception');
        $record = $this->scheduler()->nextRunAfter($failed, $this->task($expression, array('retries' => 1,
            'scheduled_for' => '2026-12-07 23:00:00', 'failures' => 1)), $this->at('2026-12-07 23:45:00'));
        $this->assertSame('2026-12-08 00:15:00', $record['next_run']);

        $record = $this->scheduler()->nextRunAfter(TaskResult::success(), $this->task($expression, array('retries' => 2,
            'scheduled_for' => '2026-12-07 23:00:00', 'failures' => 2)), $this->at('2026-12-08 00:15:30'));
        $this->assertSame('2026-12-08 23:00:00', $record['next_run']);
        $this->assertSame(0, $record['failures']);
        $this->assertSame(0, $record['retries']);
    }

    // A midnight report whose retry would come at or after its next time goes to that time instead
    public function testARetryNeverPassesTheNextSlot()
    {
        $record = $this->scheduler()->nextRunAfter(TaskResult::failed('exception'), $this->task('0 0 * * *', array('retries' => 1,
            'scheduled_for' => '2026-12-07 00:00:00', 'failures' => 1)), $this->at('2026-12-07 23:45:00'));
        $this->assertSame('2026-12-08 00:00:00', $record['next_run']);
        $this->assertSame(0, $record['retries']);
    }

    // Busy changes nothing, and keeps an open failure's result
    public function testBusyMovesNothing()
    {
        $task = $this->task(self::FREQUENT, array('next_run' => '2026-12-07 12:00:00'));
        $record = $this->scheduler()->nextRunAfter(TaskResult::busy(), $task, $this->at('2026-12-07 12:03:00'));
        $this->assertSame('2026-12-07 12:00:00', $record['next_run']);
        $this->assertSame(TaskResult::BUSY, $record['last_result']);

        $task = $this->task(self::FREQUENT, array('failures' => 2, 'last_result' => 'failed', 'last_error' => '{"code":"exception"}'));
        $record = $this->scheduler()->nextRunAfter(TaskResult::busy(), $task, $this->at('2026-12-07 12:03:00'));
        $this->assertSame('failed', $record['last_result']);
        $this->assertSame('{"code":"exception"}', $record['last_error']);
        $this->assertSame(2, $record['failures']);
    }

    // Success after failures clears them
    public function testSuccessClearsTheStreak()
    {
        $task = $this->task(self::FREQUENT, array('failures' => 4, 'failing_since' => '2026-12-07 08:00:00',
            'last_result' => 'failed', 'last_error' => '{"code":"exception"}'));
        $record = $this->scheduler()->nextRunAfter(TaskResult::nothing(), $task, $this->at('2026-12-07 12:03:00'));
        $this->assertSame(0, $record['failures']);
        $this->assertSame('1970-01-01 00:00:00', $record['failing_since']);
        $this->assertSame('nothing', $record['last_result']);
        $this->assertSame('', $record['last_error']);
        $this->assertSame('2026-12-07 12:03:00', $record['last_success']);
        $this->assertSame('2026-12-07 12:10:00', $record['next_run']);
    }

    // A working result clears the failure even when the next run can't be worked out (an expression restored from a
    // backup that can't be read), leaving the next run as it was
    public function testAWorkingResultClearsTheFailureWhenTheNextRunCantBeWorkedOut()
    {
        $task = $this->task('not an expression', array('next_run' => '2026-12-07 07:30:00', 'failures' => 3,
            'failing_since' => '2026-12-07 05:00:00', 'last_result' => 'failed', 'last_error' => '{"code":"exception"}'));
        foreach (array(true, false) as $run_now) {
            $record = $this->scheduler()->nextRunAfter(TaskResult::success(), $task, $this->at('2026-12-07 07:10:00'), $run_now);
            $this->assertSame('2026-12-07 07:30:00', $record['next_run']);
            $this->assertSame(0, $record['failures']);
            $this->assertSame('success', $record['last_result']);
            $this->assertSame('', $record['last_error']);
            $this->assertSame('2026-12-07 07:10:00', $record['last_success']);
        }
    }

    // The day a slot belongs to is the local date whose run time resolves to it, so a 23:00 run pushed past midnight by
    // the clocks going forward (America/Nuuk, 27 March 2027) keeps its own day, and the next night's run has the next
    public function testTheSlotsDayAcrossTheClocksGoingForward()
    {
        $scheduler = $this->scheduler();
        $slot = $scheduler->lastSlot('0 23 * * *', 'America/Nuuk', $this->at('2027-03-28 02:00:00'));
        $this->assertSame('2027-03-28 01:00:00', $slot);
        $this->assertSame('2027-03-27', $scheduler->slotDay('0 23 * * *', 'America/Nuuk', $slot));
        $next = $scheduler->lastSlot('0 23 * * *', 'America/Nuuk', $this->at('2027-03-29 02:00:00'));
        $this->assertSame('2027-03-28', $scheduler->slotDay('0 23 * * *', 'America/Nuuk', $next));
        // An ordinary slot is its own local date, and no slot has no day
        $this->assertSame('2026-12-05', $scheduler->slotDay('0 16 * * *', 'America/Los_Angeles', '2026-12-06 00:00:00'));
        $this->assertSame('', $scheduler->slotDay('0 16 * * *', 'UTC', '1970-01-01 00:00:00'));
    }

    // A Run Now that works counts as the run, and one that fails leaves the schedule as it was (Greg's choice)
    public function testRunNow()
    {
        $task = $this->task(self::DAILY, array('next_run' => '2026-12-07 07:30:00', 'retries' => 1,
            'scheduled_for' => '2026-12-07 07:00:00', 'failures' => 1));
        $record = $this->scheduler()->nextRunAfter(TaskResult::failed('exception'), $task, $this->at('2026-12-07 07:10:00'), true);
        $this->assertSame('2026-12-07 07:30:00', $record['next_run']);
        $this->assertSame(1, $record['retries']);
        $this->assertSame('2026-12-07 07:00:00', $record['scheduled_for']);
        $this->assertSame(2, $record['failures']);

        $record = $this->scheduler()->nextRunAfter(TaskResult::success(), $task, $this->at('2026-12-07 07:10:00'), true);
        $this->assertSame('2026-12-08 07:00:00', $record['next_run']);
        $this->assertSame(0, $record['retries']);
        $this->assertSame(0, $record['failures']);
    }

    // The time a daily attempt belongs to is the latest one at or before now: a report last due on Monday that runs on
    // Thursday belongs to Thursday's time, so a failure there never replays Tuesday
    public function testTheLastSlot()
    {
        $schedule = $this->scheduler();
        $this->assertSame('2026-12-10 07:00:00', $schedule->lastSlot(self::DAILY, 'UTC', $this->at('2026-12-10 08:00:00')));
        $this->assertSame('2026-12-09 07:00:00', $schedule->lastSlot(self::DAILY, 'UTC', $this->at('2026-12-10 06:59:59')));
        $this->assertSame('1970-01-01 00:00:00', $schedule->lastSlot(self::FREQUENT, 'UTC', $this->at('2026-12-10 08:00:00')));
        $record = $schedule->nextRunAfter(TaskResult::failed('exception'), $this->task(self::DAILY, array('next_run' => '2026-12-07 07:00:00')),
            $this->at('2026-12-10 08:00:00'));
        $this->assertSame('2026-12-10 07:00:00', $record['scheduled_for']);
        $this->assertSame('2026-12-10 08:30:00', $record['next_run']);

        // Across a clock change, it's the same time getNextRun() gives for that day (02:30 doesn't exist in Vancouver on
        // 2026-03-08), and a daily task is due once a day either side of it
        $zone = 'America/Vancouver';
        foreach (array('2026-03-08', '2026-11-01') as $day) {
            $before = strtotime($day . ' 00:00:00 UTC') - 86400;
            $slot = $schedule->getNextRun('30 2 * * *', $zone, $before + 43200);
            $this->assertSame($slot, $schedule->lastSlot('30 2 * * *', $zone, strtotime($slot . ' UTC') + 60), $day);
            $next = $schedule->getNextRun('30 2 * * *', $zone, strtotime($slot . ' UTC'));
            $gap = strtotime($next . ' UTC') - strtotime($slot . ' UTC');
            $this->assertGreaterThanOrEqual(82800, $gap, $day);
            $this->assertLessThanOrEqual(90000, $gap, $day);
        }
    }

    // A retry that only gets to run at or after the next time runs as that time's first attempt, with its new day
    public function testALateRetryRunsAsTheNewSlot()
    {
        $task = $this->task(self::DAILY, array('retries' => 2, 'scheduled_for' => '2026-12-07 07:00:00'));
        $this->assertSame(array('2026-12-07 07:00:00', true, false), $this->scheduler()->attemptSlot($task, $this->at('2026-12-07 08:00:00')));
        $this->assertSame(array('2026-12-08 07:00:00', false, true), $this->scheduler()->attemptSlot($task, $this->at('2026-12-08 07:20:00')));
        $this->assertSame(array('1970-01-01 00:00:00', false, false), $this->scheduler()->attemptSlot($this->task(self::FREQUENT), $this->at('2026-12-08 07:20:00')));
    }

    // An attempt that was cut off is recorded once, as 'interrupted' from when it started, with the backoff, and one in a
    // raised run pauses the raise for a day in the same transaction
    public function testAnInterruptedAttemptIsRecordedOnce()
    {
        $row = array('id' => 5, 'slug' => 'domain-queue', 'expression' => self::FREQUENT, 'timezone' => 'UTC', 'active' => '1',
            'next_run' => '2026-12-07 12:00:00', 'is_running' => '1', 'attempt' => 'scheduled_raised',
            'attempt_started' => '2026-12-07 12:00:10', 'scheduled_for' => '1970-01-01 00:00:00', 'retries' => 0, 'failures' => 0,
            'failing_since' => '1970-01-01 00:00:00', 'last_result' => 'success', 'last_error' => '', 'last_success' => '2026-12-07 11:50:00');
        $pdo = new RecordingPdo(array('FROM scheduler' => array(array($row), array())));
        $schedule = $this->scheduler($pdo, '2026-12-07 12:20:00');

        $this->assertTrue($schedule->recoverInterrupted(5));
        $update = $pdo->statementsWith('UPDATE scheduler')[0];
        $this->assertSame('2026-12-07 12:00:10', $update['params']['last_run']);
        $this->assertSame('interrupted', $update['params']['last_result']);
        $this->assertSame(1, $update['params']['failures']);
        $this->assertSame('2026-12-07 12:30:00', $update['params']['next_run']);
        $this->assertStringContainsString("AND is_running = '1'", $update['sql']);
        $this->assertSame('2026-12-08 12:20:00', $pdo->statementsWith('cron_raise_paused_until')[0]['params']['paused_until']);
        $this->assertCount(1, $pdo->statementsWith('COMMIT'));
        $this->assertStringContainsString("is_running = '0'", $update['sql']);
        // The record and the pause are written inside one transaction, committed only after both
        $order = array_values(array_filter(array_map(function ($entry) {
            foreach (array('START TRANSACTION', 'UPDATE scheduler', 'cron_raise_paused_until', 'COMMIT') as $text) {
                if (strpos($entry['sql'], $text) !== false) return $text;
            }
            return null;
        }, $pdo->statementsWith(''))));
        $this->assertSame(array('START TRANSACTION', 'UPDATE scheduler', 'cron_raise_paused_until', 'COMMIT'), $order);

        // The second call finds the flag cleared and changes nothing
        $this->assertFalse($schedule->recoverInterrupted(5));
        $this->assertCount(1, $pdo->statementsWith('UPDATE scheduler'));
    }

    // A pause that can't be written rolls the record back with it, so the attempt is still there for a later run to record
    // and pause the raise
    public function testAPauseThatCantBeWrittenRollsTheRecordBack()
    {
        $row = array('id' => 5, 'slug' => 'domain-queue', 'expression' => self::FREQUENT, 'timezone' => 'UTC', 'active' => '1',
            'next_run' => '2026-12-07 12:00:00', 'is_running' => '1', 'attempt' => 'scheduled_raised',
            'attempt_started' => '2026-12-07 12:00:10', 'scheduled_for' => '1970-01-01 00:00:00', 'retries' => 0, 'failures' => 0,
            'failing_since' => '1970-01-01 00:00:00', 'last_result' => 'success', 'last_error' => '', 'last_success' => '2026-12-07 11:50:00');
        $pdo = new RecordingPdo(array('cron_raise_paused_until' => new \PDOException('Lock wait timeout'), 'FROM scheduler' => array(array($row))));
        $schedule = $this->scheduler($pdo, '2026-12-07 12:20:00');

        try {
            $schedule->recoverInterrupted(5);
            $this->fail('The failed pause should be thrown');
        } catch (\PDOException $e) {
        }
        $this->assertCount(0, $pdo->statementsWith('COMMIT'));
        $this->assertCount(1, $pdo->statementsWith('ROLLBACK'));
        $this->assertFalse($pdo->inTransaction());
    }

    // An attempt that kept the host's limit doesn't pause the raise, and a Run Now attempt leaves the schedule alone
    public function testAnOrdinaryOrRunNowAttemptDoesntPauseTheRaise()
    {
        foreach (array('scheduled', 'run_now') as $attempt) {
            $row = array('id' => 5, 'slug' => 'domain-queue', 'expression' => self::FREQUENT, 'timezone' => 'UTC', 'active' => '1',
                'next_run' => '2026-12-07 12:00:00', 'is_running' => '1', 'attempt' => $attempt,
                'attempt_started' => '2026-12-07 12:00:10', 'scheduled_for' => '1970-01-01 00:00:00', 'retries' => 0, 'failures' => 0,
                'failing_since' => '1970-01-01 00:00:00', 'last_result' => '', 'last_error' => '', 'last_success' => '1970-01-01 00:00:00');
            $pdo = new RecordingPdo(array('FROM scheduler' => array(array($row))));
            $this->assertTrue($this->scheduler($pdo, '2026-12-07 12:20:00')->recoverInterrupted(5), $attempt);
            $this->assertSame(array(), $pdo->statementsWith('cron_raise_paused_until'), $attempt);
            $this->assertSame($attempt === 'run_now' ? '2026-12-07 12:00:00' : '2026-12-07 12:30:00',
                $pdo->statementsWith('UPDATE scheduler')[0]['params']['next_run'], $attempt);
        }
    }

    // A flag left from before the update (no attempt) is only cleared
    public function testALegacyFlagIsOnlyCleared()
    {
        $row = array('id' => 5, 'slug' => 'domain-queue', 'expression' => self::FREQUENT, 'timezone' => 'UTC', 'active' => '1',
            'next_run' => '2026-12-07 12:00:00', 'is_running' => '1', 'attempt' => '', 'attempt_started' => '1970-01-01 00:00:00',
            'scheduled_for' => '1970-01-01 00:00:00', 'retries' => 0, 'failures' => 0, 'failing_since' => '1970-01-01 00:00:00',
            'last_result' => '', 'last_error' => '', 'last_success' => '1970-01-01 00:00:00');
        $pdo = new RecordingPdo(array('FROM scheduler' => array(array($row))));
        $this->assertFalse($this->scheduler($pdo, '2026-12-07 12:20:00')->recoverInterrupted(5));
        $update = $pdo->statementsWith('UPDATE scheduler');
        $this->assertCount(1, $update);
        $this->assertStringNotContainsString('last_result', $update[0]['sql']);
    }

    // The raised limit for each current one, and which runs get it
    public function testTheRaisedTimeLimit()
    {
        foreach (array(0 => null, 30 => 300, 299 => 300, 300 => null, 600 => null) as $current => $raised) {
            $this->assertSame($raised, Scheduler::cronTimeLimit($current), (string) $current);
        }

        // A keyed web run with 30 seconds is raised, a keyless one or the command line isn't, and nor is one in the pause
        foreach (array(array(true, '1970-01-01 00:00:00', true), array(false, '1970-01-01 00:00:00', false),
                     array(true, '2026-12-08 00:00:00', false), array(true, '2026-12-07 11:00:00', true)) as $case) {
            list($keyed, $paused_until, $raises) = $case;
            $pdo = new RecordingPdo(array('cron_raise_paused_until' => array(array(array('cron_raise_paused_until' => $paused_until)))));
            $schedule = $this->scheduler($pdo, '2026-12-07 12:00:00', RaiseStandInScheduler::class);
            $schedule->keyed = $keyed;
            $this->assertSame($raises, $schedule->raiseCronTimeLimit(), json_encode($case));
            $this->assertSame($raises ? array(300) : array(), $schedule->limits_set, json_encode($case));
            $this->assertSame($raises ? 'scheduled_raised' : 'scheduled', Scheduler::attemptKind());
        }
    }

    private function at($stamp)
    {
        return strtotime($stamp . ' UTC');
    }

    // A task row as the runner reads it (active, in UTC, with no failures), with $columns changed
    private function task($expression, array $columns = array())
    {
        return (object) ($columns + array('expression' => $expression, 'timezone' => 'UTC', 'active' => '1',
            'next_run' => '2026-12-07 07:00:00', 'retries' => 0, 'scheduled_for' => '1970-01-01 00:00:00', 'failures' => 0,
            'failing_since' => '1970-01-01 00:00:00', 'last_result' => '', 'last_error' => '', 'last_success' => '1970-01-01 00:00:00'));
    }

    // A stopped task whose lock, or its release, throws while the database still answers is logged and handed back for
    // the run to leave alone, and the other stopped tasks are still recovered
    public function testAStoppedTaskWhoseLockThrowsIsLeftAlone()
    {
        $pdo = new RecordingPdo(array("WHERE is_running = '1'" => array(array(array('id' => 1), array('id' => 2), array('id' => 3)))));
        $schedule = $this->scheduler($pdo, '2026-12-07 12:00:00', StoppedStandInScheduler::class);
        $schedule->lock_throws = array(1);
        $schedule->release_throws = array(3);

        $this->assertSame(array(1, 3), $schedule->clearStoppedTasks());
        $this->assertSame(array(2, 3), $schedule->recovered);
        $this->assertSame(array(2), $schedule->released);
        $this->assertCount(2, $schedule->problems);
    }

    // A Scheduler with the result columns, on $pdo, whose clock reads $now
    private function scheduler($pdo = null, $now = '2026-12-07 12:00:00', $class = ResultsStandInScheduler::class)
    {
        $time = new FixedClockTime();
        $time->now = $now;
        return Instance::withoutConstructor($class, array('deeb' => (object) array('cnxx' => $pdo ?? new RecordingPdo()),
            'time' => $time));
    }
}

// A clock that reads a fixed time
class FixedClockTime extends Time
{
    public $now;

    public function stamp()
    {
        return $this->now;
    }
}

// A Scheduler on a database that has the result columns
class ResultsStandInScheduler extends Scheduler
{
    public function hasTaskResults()
    {
        return true;
    }
}

// A Scheduler whose task locks can throw, which records what clearStoppedTasks() did
class StoppedStandInScheduler extends ResultsStandInScheduler
{
    public $lock_throws = array();
    public $release_throws = array();
    public $recovered = array();
    public $released = array();
    public $problems = array();

    public function getTaskLock($task_id)
    {
        if (in_array((int) $task_id, $this->lock_throws, true)) throw new \PDOException('Lock wait timeout');
        return true;
    }

    public function releaseTaskLock($task_id)
    {
        if (in_array((int) $task_id, $this->release_throws, true)) throw new \PDOException('Lock wait timeout');
        $this->released[] = (int) $task_id;
    }

    public function recoverInterrupted($task_id)
    {
        $this->recovered[] = (int) $task_id;
        return false;
    }

    public function databaseAnswers()
    {
        return true;
    }

    protected function logCronProblem($message, $e)
    {
        $this->problems[] = $message;
    }
}

// A Scheduler whose run is keyed or not, with a 30-second limit, that keeps the limits it would set
class RaiseStandInScheduler extends ResultsStandInScheduler
{
    public $keyed = false;
    public $limits_set = array();

    protected function isKeyedWebRun() { return $this->keyed; }
    protected function ignoreUserAbort() { }
    protected function currentTimeLimit() { return '30'; }

    protected function setTimeLimit($limit)
    {
        $this->limits_set[] = $limit;
        return true;
    }
} //@formatter:on
