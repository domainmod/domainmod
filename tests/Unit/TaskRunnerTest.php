<?php
/**
 * /tests/Unit/TaskRunnerTest.php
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

use DomainMOD\Log;
use DomainMOD\RestoreLockException;
use DomainMOD\ScheduledTask;
use DomainMOD\Scheduler;
use DomainMOD\TaskContext;
use DomainMOD\TaskResult;
use DomainMOD\TaskRunner;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The Task Scheduler's runner (DomainMOD\TaskRunner): each due task in its own try, so one that fails or throws
 * doesn't stop the others, with its result recorded and its locks let go of however it ends. The runner is given a
 * recording stand-in for Scheduler and stand-in tasks, so nothing touches a database.
 */
class TaskRunnerTest extends TestCase
{
    // An exception whose message holds something private (a URL with a key), which must never be stored or logged
    const SECRET = 'https://example.com/api?key=SECRET-KEY-123';

    protected function setUp(): void
    {
        if (!defined('DB_NAME')) define('DB_NAME', 'domainmod_test');
        // Every log level is written, so the tests see the lines that would hold an exception's message
        if (!defined('DEBUG_MODE')) define('DEBUG_MODE', 1);
    }

    // A task that throws doesn't stop the next, and its result is 'failed' with the code 'exception' and no message text
    public function testAThrowingTaskDoesntStopTheNextOne()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { throw new \RuntimeException(self::SECRET); }),
            'two' => new RunnerStandInTask('two', function () { return TaskResult::success(); })));

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertSame(array(1, 2), array_keys($schedule->finished));
        $this->assertSame(TaskResult::FAILED, $schedule->finished[1]->status);
        $this->assertSame('exception', $schedule->finished[1]->error['code']);
        $this->assertTrue($schedule->finished[1]->caught);
        $this->assertSame(TaskResult::SUCCESS, $schedule->finished[2]->status);
        // Neither the stored error nor any log line holds the message
        $this->assertStringNotContainsString('SECRET', ScheduledTask::encodeError($schedule->finished[1]->error));
        $this->assertStringNotContainsString('SECRET', implode("\n", $runner->error_lines) . json_encode($runner->log->lines));
        $this->assertStringContainsString('RuntimeException', implode("\n", $runner->error_lines));
        $this->assertSame(1, TaskRunner::exitCode($runner->runDue()));
    }

    // A busy restore lock inside a task is 'busy', which doesn't fail the run
    public function testARestoreLockExceptionIsBusy()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { throw new RestoreLockException('Busy'); })));

        $this->assertSame(TaskRunner::OK, $runner->runDue());
        $this->assertSame(TaskResult::BUSY, $schedule->finished[1]->status);
    }

    // A deadlock (and a snapshot conflict) is 'failed' with the code 'conflict'
    public function testADeadlockIsAConflict()
    {
        foreach (array(1213, 1020) as $number) {
            list($runner, $schedule) = $this->runner(array(
                'one' => new RunnerStandInTask('one', function () use ($number) { throw $this->pdoException($number); })));

            $this->assertSame(TaskRunner::FAILED, $runner->runDue());
            $this->assertSame('conflict', $schedule->finished[1]->error['code'], (string) $number);
        }
    }

    // A lost connection stops the run: nothing more is run or recorded, and the outcome is a failure
    public function testALostConnectionStopsTheRun()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { throw $this->pdoException(2006); }),
            'two' => new RunnerStandInTask('two', function () { return TaskResult::success(); })));

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertSame(array(), $schedule->finished);
        $this->assertFalse($runner->tasks['two']->ran);

        // and so does a connection that no longer answers SELECT 1 after any other exception
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { throw new \RuntimeException('x'); }),
            'two' => new RunnerStandInTask('two', function () { return TaskResult::success(); })));
        $schedule->answers = false;
        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertFalse($runner->tasks['two']->ran);
    }

    // A transaction a task left open when it threw is rolled back before its result is written
    public function testAnOpenTransactionIsRolledBack()
    {
        $pdo = new RecordingPdo();
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function (TaskContext $context) {
                $context->pdo()->beginTransaction();
                throw new \RuntimeException('x');
            })), $pdo);

        $runner->runDue();
        $this->assertFalse($pdo->inTransaction());
        $this->assertCount(1, $pdo->statementsWith('ROLLBACK'));
        $this->assertSame(TaskResult::FAILED, $schedule->finished[1]->status);
    }

    // A row with a slug DomainMOD doesn't know is recorded as failed, and the run goes on
    public function testAnUnknownSlugIsRecorded()
    {
        list($runner, $schedule) = $this->runner(array(
            'gone' => null,
            'two' => new RunnerStandInTask('two', function () { return TaskResult::success(); })));

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertSame('unknown_task', $schedule->finished[1]->error['code']);
        $this->assertTrue($schedule->finished[1]->caught);
        $this->assertSame(TaskResult::SUCCESS, $schedule->finished[2]->status);
    }

    // A task whose lock can't be had lets go of its claim at once, and one whose lock is had keeps its claim until after
    // the lock is let go of, with the result recorded in between
    public function testTheLockAndClaimOrder()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); }),
            'two' => new RunnerStandInTask('two', function () { return TaskResult::success(); })));
        $schedule->locked = array(2);

        $this->assertSame(TaskRunner::OK, $runner->runDue());
        $this->assertSame(array('clearStoppedTasks', 'turn', 'leftToOtherRun one', 'getTaskLock 1', 'recoverInterrupted 1',
            'getTask 1', 'startAttempt 1', 'finishTask 1', 'releaseTaskLock 1', 'releaseClaim one', 'leftToOtherRun two',
            'getTaskLock 2', 'releaseClaim two', 'finishTurn'), $schedule->calls);
        $this->assertFalse($runner->tasks['two']->ran);
    }

    // A lock that can't be let go of fails the run, even when the task's result stays 'success'
    public function testALockThatCantBeLetGoOfFailsTheRun()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $schedule->release_throws = true;

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertSame(TaskResult::SUCCESS, $schedule->finished[1]->status);
        // and the claim is still let go of
        $this->assertContains('releaseClaim one', $schedule->calls);
    }

    // A due-task query that throws ends the run as a failure
    public function testADueTaskQueryThatThrowsFailsTheRun()
    {
        $pdo = new RecordingPdo(array('FROM scheduler' => new \PDOException('x')));
        list($runner) = $this->runner(array(), $pdo);
        $runner->due = null;

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertSame(1, TaskRunner::exitCode(TaskRunner::FAILED));
    }

    // A step after the result is saved that throws (such as afterScheduledRun()) leaves the result as it was recorded
    public function testAThrowingStepAfterTheResultLeavesIt()
    {
        $task = new RunnerStandInTask('one', function () { return TaskResult::success(); });
        $task->after = function () { throw new \RuntimeException(self::SECRET); };
        list($runner, $schedule) = $this->runner(array('one' => $task));

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertSame(TaskResult::SUCCESS, $schedule->finished[1]->status);
        $this->assertCount(1, $schedule->finished);
        $this->assertStringNotContainsString('SECRET', json_encode($runner->log->lines));
    }

    // A task that isn't due any more once its lock is had (another run finished it) isn't run or recorded
    public function testATaskFinishedElsewhereIsntRunAgain()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $schedule->next_run = '2999-01-01 00:00:00';

        $this->assertSame(TaskRunner::OK, $runner->runDue());
        $this->assertSame(array(), $schedule->finished);
        $this->assertContains('releaseTaskLock 1', $schedule->calls);
    }

    // An object in a thrown exception's trace that lets go of a named lock when it goes (as a Change History action
    // does) is gone before the result is written, so the lock isn't held while the run goes on
    public function testAThrownExceptionsObjectsGoBeforeTheResultIsWritten()
    {
        $released = false;
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () use (&$released) {
                $holder = new RunnerLockHolder(function () use (&$released) { $released = true; });
                RunnerLockHolder::fail($holder);
            })));
        $schedule->on_finish = function () use (&$released) {
            return $released;
        };

        $runner->runDue();
        $this->assertSame(array(1 => true), $schedule->released_at_finish);
    }

    // Run Now records an abandoned attempt before it runs the task, and its result as Run Now's, then reads the row
    // again for its messages, which are the task's own
    public function testRunNow()
    {
        $task = new RunnerStandInTask('one', function () { return TaskResult::success(); });
        list($runner, $schedule) = $this->runner(array('one' => $task));

        $run = $runner->runNow(1, 7);
        $this->assertSame(array('getTask 1', 'recoverInterrupted 1', 'startAttempt 1', 'finishTask 1', 'getTask 1'), $schedule->calls);
        $this->assertTrue($schedule->run_now[1]);
        $this->assertTrue($run['written']);
        $this->assertTrue($run['reread']);
        $this->assertSame(array(array('success', 'Task Run')), $run['messages']);

        // A task that throws is recorded as failed, with one danger message in place of its own
        list($runner, $schedule) = $this->runner(array('one' => new RunnerStandInTask('one', function () { throw new \RuntimeException(self::SECRET); })));
        $run = $runner->runNow(1, 7);
        $this->assertSame(TaskResult::FAILED, $schedule->finished[1]->status);
        $this->assertSame(array(array('danger', 'The one task failed. Its row shows the error.')), $run['messages']);
        $this->assertStringNotContainsString('SECRET', json_encode($run['messages']));
    }

    // A due task whose turn check threw is recorded as failed under its claim and lock, but only while the row read again
    // under the lock is still due, so a run that finished it meanwhile keeps its result
    public function testATurnFaultIsRecordedOnlyWhileTheTaskIsStillDue()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $schedule->faults = array('one' => new \RuntimeException(self::SECRET));

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertFalse($runner->tasks['one']->ran);
        $this->assertSame(TaskResult::FAILED, $schedule->finished[1]->status);
        $this->assertSame(array('clearStoppedTasks', 'turn', 'claimTask one', 'getTaskLock 1', 'recoverInterrupted 1', 'getTask 1',
            'finishTask 1', 'releaseTaskLock 1', 'releaseClaim one', 'finishTurn'), $schedule->calls);

        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $schedule->faults = array('one' => new \RuntimeException(self::SECRET));
        $schedule->next_run = '2999-01-01 00:00:00';

        $this->assertSame(TaskRunner::OK, $runner->runDue());
        $this->assertSame(array(), $schedule->finished);
        $this->assertContains('releaseTaskLock 1', $schedule->calls);
    }

    // A claim that throws on a connection that still answers leaves the task to the next run, and fails this one, since
    // the task was neither run nor recorded
    public function testAClaimThatThrowsFailsTheRun()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); }),
            'two' => new RunnerStandInTask('two', function () { return TaskResult::success(); })));
        $schedule->claim_throws = array('one');

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertFalse($runner->tasks['one']->ran);
        $this->assertTrue($runner->tasks['two']->ran);
        $this->assertSame(array(2), array_keys($schedule->finished));
    }

    // A turn or claim lock that throws while the turn is taken still runs the tasks without turns, but fails the run
    public function testATurnLockThatThrowsFailsTheRun()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); }),
            'two' => new RunnerStandInTask('two', function () { return TaskResult::success(); })));
        $schedule->turn_claim_error = true;

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertTrue($runner->tasks['one']->ran);
        $this->assertTrue($runner->tasks['two']->ran);
    }

    // The same error on a connection that no longer answers stops the run before any task
    public function testATurnLockThatThrowsOnALostConnectionStopsTheRun()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $schedule->turn_claim_error = true;
        $schedule->answers = false;

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertFalse($runner->tasks['one']->ran);
    }

    // Run Now's busy result (a lock inside the task stayed busy) keeps its own message when the row can't be read again
    public function testABusyRunNowKeepsItsMessageWhenTheRowCantBeReadAgain()
    {
        list($runner, $schedule) = $this->runner(array('one' => new RunnerStandInTask('one', function () {
            return TaskResult::busy(array('busy_message' => 'DomainMOD is busy & will try again.'));
        })));
        $schedule->reread_fails_after = 1;

        $run = $runner->runNow(1, 7);
        $this->assertTrue($run['written']);
        $this->assertFalse($run['reread']);
        $this->assertSame(array(array('danger', 'DomainMOD is busy &amp; will try again.')), $run['messages']);
    }

    // A Run Now whose result can't be saved says how the task went: failed, busy (its own message), or worked
    public function testARunNowResultThatCantBeSavedSaysHowTheTaskWent()
    {
        $cases = array(
            array(function () { throw new \RuntimeException(self::SECRET); }, array('danger', 'The one task failed, and its result couldn&#039;t be saved.')),
            array(function () { return TaskResult::busy(array('busy_message' => 'Busy.')); }, array('danger', 'Busy.')),
            array(function () { return TaskResult::success(); }, array('warning', "The one task ran, but its result couldn&#039;t be saved.")));
        foreach ($cases as list($work, $message)) {
            list($runner, $schedule) = $this->runner(array('one' => new RunnerStandInTask('one', $work)));
            $schedule->finish_throws = true;
            $run = $runner->runNow(1, 7);
            $this->assertTrue($run['write_expected']);
            $this->assertFalse($run['written']);
            $this->assertSame(array($message), $run['messages']);
        }
    }

    // An interrupted attempt whose record can't be written is left on the row for a later run (which can still pause the
    // raise), so the task isn't run or recorded, and the run fails
    public function testARecoveryThatFailsLeavesTheRowAndFailsTheRun()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $schedule->recover_throws = true;

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertFalse($runner->tasks['one']->ran);
        $this->assertSame(array(), $schedule->finished);
        $this->assertContains('releaseTaskLock 1', $schedule->calls);
    }

    // A stopped attempt that couldn't be recorded keeps its task out of the turns, even when the task isn't due (a Run Now
    // attempt, say), so it can't hold them
    public function testAFaultedTaskThatIsntDueIsKeptOutOfTheTurns()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $schedule->rows[7] = 'ssl-queue';
        $schedule->stopped_faults = array(7);

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertSame(array('ssl-queue'), $schedule->turn_faulted);
        $this->assertTrue($runner->tasks['one']->ran);
    }

    // An unknown slug is never written to the logs: the task is named by its id
    public function testAnUnknownSlugIsLoggedByItsId()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $runner->due[] = (object) array('id' => 9, 'name' => 'x', 'slug' => 'stored-secret-slug', 'expression' => '*/10 * * * *', 'active' => '1');
        $schedule->lock_throws_for = array(9);

        $runner->runDue();
        $logged = json_encode(array($runner->error_lines ?? array(), $runner->log->lines));
        $this->assertStringContainsString('task 9', $logged);
        $this->assertStringNotContainsString('stored-secret-slug', $logged);
    }

    // A locked reread that throws records nothing, since another run may have just finished the task, and the run fails
    public function testARereadThatThrowsRecordsNothing()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $schedule->reread_fails_after = 0;

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertFalse($runner->tasks['one']->ran);
        $this->assertSame(array(), $schedule->finished);
        $this->assertContains('releaseTaskLock 1', $schedule->calls);
    }

    // A stopped attempt that couldn't be recorded (perhaps a raised one whose pause wasn't written) fails the run, and the
    // run keeps the host's time limit
    public function testAStoppedAttemptThatCantBeRecordedKeepsTheHostsLimit()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $schedule->rows[7] = 'ssl-queue';
        $schedule->stopped_faults = array(7);

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertFalse($schedule->raise_called);
        $this->assertTrue($runner->tasks['one']->ran);

        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $runner->runDue();
        $this->assertTrue($schedule->raise_called);
    }

    // A due task whose turn check threw, and whose lock then throws on a connection that still answers, fails the run
    public function testATurnFaultWhoseLockThrowsFailsTheRun()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); })));
        $schedule->faults = array('one' => new \RuntimeException(self::SECRET));
        $schedule->lock_throws = true;

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertSame(array(), $schedule->finished);
        // and the claim it took is let go of, so another run can have the task
        $this->assertSame(array('claimTask one', 'getTaskLock 1', 'releaseClaim one'),
            array_values(array_intersect($schedule->calls, array('claimTask one', 'getTaskLock 1', 'releaseClaim one'))));
    }

    // A task whose lock throws on a connection that still answers fails the run, lets go of its claim, and the run goes on
    // to the next task
    public function testALockThatThrowsFailsTheRunAndGoesOn()
    {
        list($runner, $schedule) = $this->runner(array(
            'one' => new RunnerStandInTask('one', function () { return TaskResult::success(); }),
            'two' => new RunnerStandInTask('two', function () { return TaskResult::success(); })));
        $schedule->lock_throws_for = array(1);

        $this->assertSame(TaskRunner::FAILED, $runner->runDue());
        $this->assertFalse($runner->tasks['one']->ran);
        $this->assertTrue($runner->tasks['two']->ran);
        $this->assertContains('releaseClaim one', $schedule->calls);
    }

    // A Run Now refusal whose row can't be read again records nothing and keeps only the refusal
    public function testARefusalWhoseRowCantBeReadAgainRecordsNothing()
    {
        $task = new RunnerStandInTask('one', function () { return TaskResult::success(); });
        $task->refusal = 'It can\'t run yet.';
        list($runner, $schedule) = $this->runner(array('one' => $task));
        $schedule->reread_fails_after = 1;

        $run = $runner->runNow(1, 7);
        $this->assertFalse($task->ran);
        $this->assertSame(array(), $schedule->finished);
        $this->assertFalse($run['write_expected']);
        $this->assertFalse($run['reread']);
        $this->assertSame(array(array('danger', 'It can\'t run yet.')), $run['messages']);
    }

    // The runner gives the task its slot's own day (see Scheduler::slotDay()), so a 23:00 run pushed past midnight by
    // the clocks going forward keeps its day
    public function testTheRunnerGivesTheSlotsOwnDay()
    {
        $day = null;
        list($runner, $schedule) = $this->runner(array('one' => new RunnerStandInTask('one', function (TaskContext $context) use (&$day) {
            $day = $context->scheduledDay();
            return TaskResult::success();
        })));
        $schedule->slot = array('2027-03-28 01:00:00', false, true);
        $schedule->expression = '0 23 * * *';
        $schedule->timezone = 'America/Nuuk';

        $runner->runDue();
        $this->assertSame('2027-03-27', $day);
    }

    // The outcome mapping (section 10 of the plan): the command line's exit code and a web run's HTTP status
    public function testTheOutcomeMapping()
    {
        $this->assertSame(0, TaskRunner::exitCode(TaskRunner::OK));
        $this->assertSame(1, TaskRunner::exitCode(TaskRunner::FAILED));
        $this->assertSame(2, TaskRunner::exitCode(TaskRunner::SKIPPED));
        $this->assertSame(200, TaskRunner::httpStatus(TaskRunner::OK, true));
        $this->assertSame(500, TaskRunner::httpStatus(TaskRunner::FAILED, true));
        $this->assertSame(503, TaskRunner::httpStatus(TaskRunner::SKIPPED, true));
        // A keyless web run keeps today's 200 whatever happens
        foreach (array(TaskRunner::OK, TaskRunner::FAILED, TaskRunner::SKIPPED) as $outcome) {
            $this->assertSame(200, TaskRunner::httpStatus($outcome, false), $outcome);
        }
    }

    private function pdoException($number)
    {
        $e = new \PDOException(self::SECRET);
        $e->errorInfo = array('HY000', $number, self::SECRET);
        return $e;
    }

    // A runner with these tasks due in this order (ids from 1), a recording Scheduler, and a recording log
    private function runner(array $tasks, $pdo = null)
    {
        $schedule = Instance::withoutConstructor(RunnerRecordingScheduler::class);
        $schedule->reset();
        $runner = new RunnerStandInRunner($schedule, $pdo ?? new RecordingPdo(), Instance::withoutConstructor(RunnerRecordingLog::class));
        $runner->tasks = $tasks;
        $id = 0;
        foreach (array_keys($tasks) as $slug) {
            $id++;
            $runner->due[] = (object) array('id' => $id, 'name' => $slug, 'slug' => $slug, 'expression' => '*/10 * * * *', 'active' => '1');
            $schedule->rows[$id] = $slug;
        }
        return array($runner, $schedule);
    }
}

// The runner with stand-in tasks, a fixed due list (or the real query when it's null), and PHP's error log kept
class RunnerStandInRunner extends TaskRunner
{
    public $tasks = array();
    public $due = array();
    public $error_lines = array();

    protected function taskFor($slug)
    {
        return $this->tasks[$slug] ?? null;
    }

    protected function stamp()
    {
        return '2026-12-06 12:00:00';
    }

    protected function noteCronTimeLimit()
    {
    }

    protected function dueTasks()
    {
        return $this->due === null ? parent::dueTasks() : $this->due;
    }

    protected function errorLog($message)
    {
        $this->error_lines[] = $message;
    }

    public function __get($name)
    {
        return $this->$name;
    }
}

// A log that keeps its lines
class RunnerRecordingLog extends Log
{
    public $lines = array();

    public function addEntry($level, $message, $extra_info)
    {
        $this->lines[] = array($level, $message, $extra_info);
    }
}

// A task that runs the given function
class RunnerStandInTask extends ScheduledTask
{
    public $ran = false;
    public $after = null;
    public $refusal = '';
    protected $task_slug;
    protected $work;

    public function __construct($slug, callable $work)
    {
        $this->task_slug = $slug;
        $this->work = $work;
    }

    public function slug() { return $this->task_slug; }
    public function name() { return $this->task_slug; }
    public function description() { return $this->task_slug; }
    public function logLabel() { return $this->task_slug; }

    public function run(TaskContext $context)
    {
        $this->ran = true;
        return ($this->work)($context);
    }

    public function afterScheduledRun(TaskResult $result, TaskContext $context)
    {
        if ($this->after !== null) ($this->after)();
    }

    public function runNowRefusal(\PDO $pdo)
    {
        return $this->refusal;
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        return array(array('success', 'Task Run'));
    }
}

// An object that lets go of a "lock" when it goes, as ChangeHistoryOperation does
class RunnerLockHolder
{
    private $on_release;

    public function __construct(callable $on_release)
    {
        $this->on_release = $on_release;
    }

    public function __destruct()
    {
        ($this->on_release)();
    }

    // Throws with the holder as an argument in the trace
    public static function fail(RunnerLockHolder $holder)
    {
        throw new \RuntimeException('x');
    }
}

// A Scheduler that records the calls the runner makes, in order, and the results it's given
class RunnerRecordingScheduler extends Scheduler
{
    public $calls;
    public $finished;
    public $rows;
    public $locked;
    public $answers;
    public $release_throws;
    public $next_run;
    public $on_finish;
    public $released_at_finish;
    public $run_now;
    public $faults;
    public $claim_throws;
    public $claim_error;
    public $reread_fails_after;
    public $finish_throws;
    public $slot;
    public $expression;
    public $timezone;
    public $recover_throws;
    public $lock_throws;
    public $lock_throws_for;

    public function reset()
    {
        $this->recover_throws = false;
        $this->slot = array(null, false, false);
        $this->expression = '*/10 * * * *';
        $this->timezone = 'UTC';
        $this->lock_throws = false;
        $this->lock_throws_for = array();
        $this->finish_throws = false;
        $this->faults = array();
        $this->claim_throws = array();
        $this->claim_error = false;
        $this->reread_fails_after = null;
        $this->on_finish = null;
        $this->released_at_finish = array();
        $this->run_now = array();
        $this->calls = array();
        $this->finished = array();
        $this->rows = array();
        $this->locked = array();
        $this->answers = true;
        $this->release_throws = false;
        $this->next_run = '2026-12-06 11:50:00';
    }

    public $stopped_faults = array();
    public function clearStoppedTasks() { $this->calls[] = 'clearStoppedTasks'; return $this->stopped_faults; }
    public function hasTaskResults() { return true; }
    public $raise_called = false;
    public function raiseCronTimeLimit() { $this->raise_called = true; }
    public $turn_faulted = array();
    public $turn_claim_error = false;
    public function turn(array $due_slugs, array $faulted = array())
    {
        $this->calls[] = 'turn';
        $this->turn_faulted = $faulted;
        if ($this->turn_claim_error) $this->claim_error = true;
    }
    public function turnFaults() { return $this->faults; }
    public function claimTask($slug) { $this->calls[] = 'claimTask ' . $slug; return true; }

    public function leftToOtherRun($slug)
    {
        $this->calls[] = 'leftToOtherRun ' . $slug;
        if (!in_array($slug, $this->claim_throws, true)) return false;
        $this->claim_error = true;
        return true;
    }

    public function claimFailed()
    {
        $failed = $this->claim_error;
        $this->claim_error = false;
        return $failed;
    }
    public function databaseAnswers() { return $this->answers; }
    public function getTaskLock($task_id)
    {
        $this->calls[] = 'getTaskLock ' . $task_id;
        if ($this->lock_throws || in_array($task_id, $this->lock_throws_for, true)) throw new \PDOException('x');
        return !in_array($task_id, $this->locked, true);
    }
    public function finishTurn() { $this->calls[] = 'finishTurn'; }
    public function recoverInterrupted($task_id)
    {
        $this->calls[] = 'recoverInterrupted ' . $task_id;
        if ($this->recover_throws) throw new \PDOException('x');
    }
    public function attemptSlot($task, $now) { return $this->slot; }
    public function startAttempt($task_id, $kind, $scheduled_for = null) { $this->calls[] = 'startAttempt ' . $task_id; }

    public function getTask($task_id)
    {
        $this->calls[] = 'getTask ' . $task_id;
        if ($this->reread_fails_after !== null && count(array_keys($this->calls, 'getTask ' . $task_id, true)) > $this->reread_fails_after) {
            throw new \PDOException('x');
        }
        return (object) array('id' => $task_id, 'name' => $this->rows[$task_id], 'slug' => $this->rows[$task_id], 'active' => '1', 'next_run' => $this->next_run,
            'timezone' => $this->timezone, 'expression' => $this->expression);
    }

    public function finishTask($task_id, $started, $result = null, $run_now = false)
    {
        $this->calls[] = 'finishTask ' . $task_id;
        if ($this->finish_throws) throw new \PDOException('x');
        $this->finished[$task_id] = $result;
        $this->run_now[$task_id] = $run_now;
        if ($this->on_finish !== null) $this->released_at_finish[$task_id] = ($this->on_finish)();
    }

    public function releaseTaskLock($task_id)
    {
        $this->calls[] = 'releaseTaskLock ' . $task_id;
        if ($this->release_throws) throw new \PDOException('x');
    }

    public function releaseClaim($slug) { $this->calls[] = 'releaseClaim ' . $slug; }
} //@formatter:on
