<?php
/**
 * /classes/DomainMOD/TaskRunner.php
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
 * Runs the Task Scheduler's tasks (see ScheduledTask and ScheduledTasks): the due tasks for cron.php (runDue()), and one
 * task for Run Now (runNow(), admin/scheduler/run.php). Both run a task the same way, so its code lives in one place.
 *
 * runDue() keeps cron.php's order: stopped tasks recorded (Scheduler::clearStoppedTasks()), PHP's time limit raised
 * (Scheduler::raiseCronTimeLimit()) and noted (SslFind::noteCronTimeLimit()), the due-task query, the turn
 * (Scheduler::turn()), then each due task in sort order under its claim and its lock, and the turn finished.
 *
 * A task that fails no longer ends the run (Greg's answer, 2026-12-05): its exception is caught, any open transaction is
 * rolled back, and it's recorded as the task's failure (an exception's class and database error number, never its
 * message), and the run goes on to the next task. A busy restore lock inside a task is 'busy' (the task stays due). A
 * lost connection stops the run, since nothing more can be recorded through it, and the attempt is found as interrupted
 * on a later run. Everything after a task's result is recorded (its turn credit, its log lines, and
 * ScheduledTask::afterScheduledRun()) has its own try, so it never changes the recorded result.
 *
 * The run's outcome (see exitCode() and httpStatus()) is 'ok', 'failed' (a task failed, a row's slug is unknown, a write
 * or a lock release failed, or the run stopped), or 'skipped' (cron.php's own early exits).
 */
class TaskRunner
{
    const OK = 'ok';
    const FAILED = 'failed';
    const SKIPPED = 'skipped';

    // Driver errors for a connection that's gone (server has gone away, lost connection during query)
    const LOST_CONNECTION = array(2006, 2013);

    protected $schedule;
    protected $pdo;
    protected $log;
    protected $time;
    protected $failed = false;
    protected $stopped = false;

    public function __construct($schedule = null, $pdo = null, $log = null)
    {
        $this->schedule = $schedule ?? new Scheduler();
        $this->pdo = $pdo ?? $this->schedule->deeb->cnxx;
        $this->log = $log ?? new Log('/cron.php');
        $this->time = new Time();
    }

    // The task for a slug (see ScheduledTasks), its own method so the tests can use stand-ins
    protected function taskFor($slug)
    {
        return ScheduledTasks::forSlug($slug);
    }

    // A task as the logs name it: its slug when DomainMOD knows it, otherwise only its id, never a stored slug
    protected function logSlug($slug, $task_id)
    {
        return $this->taskFor((string) $slug) !== null ? (string) $slug : 'task ' . (int) $task_id;
    }

    // The time now, as a UTC timestamp and as a Unix timestamp (its own method so the tests can fix the clock)
    protected function stamp()
    {
        return $this->time->stamp();
    }

    /*
     * Runs every due task, for cron.php, and returns the run's outcome (OK or FAILED). The caller holds the restore lock
     * for the whole run, and has recorded the run (Scheduler::recordCronRun()).
     */
    public function runDue()
    {
        $this->failed = false;
        $this->stopped = false;
        $schedule = $this->schedule;

        try {

            // Attempts that were cut off are recorded first, so a raised run that was cut off pauses the raise before
            // this run decides its own limit (see Scheduler::raiseCronTimeLimit())
            $faulted_ids = $schedule->clearStoppedTasks();
            // A stopped attempt that couldn't be recorded may be a raised one whose pause wasn't written, so the run keeps
            // the host's limit
            if ($faulted_ids) $this->failed = true;
            if (!$faulted_ids && $schedule->hasTaskResults()) $schedule->raiseCronTimeLimit();
            // cron.php's time limit as the run has it, so turning on Find Missing SSL Certificates can warn when it's too
            // short for the task (see SslFind::noteCronTimeLimit())
            $this->noteCronTimeLimit();

            $rows = $this->dueTasks();

        } catch (\Throwable $e) {

            $this->stop($e, 'the due tasks could not be read');
            return self::FAILED;

        }

        if (!$rows) {

            $this->logSafely('info', 'No scheduled tasks to run');
            return $this->outcome();

        }

        // A task whose interrupted attempt couldn't be recorded is left alone for this run, and nothing keeps time for it
        $faulted_slugs = array();
        $kept = array();
        foreach ($rows as $row) {
            if (in_array((int) $row->id, $faulted_ids, true)) {
                $faulted_slugs[] = (string) $row->slug;
                continue;
            }
            $kept[] = $row;
        }
        // A faulted task that isn't due (a Run Now attempt, say) is left out of the turns as well, so it can't hold them
        $due_ids = array_map(function ($due_row) { return (int) $due_row->id; }, $rows);
        foreach (array_diff($faulted_ids, $due_ids) as $faulted_id) {
            try {
                $faulted_row = $schedule->getTask($faulted_id);
                if ($faulted_row) $faulted_slugs[] = (string) $faulted_row->slug;
            } catch (\Throwable $e) {
                // Best effort: the task is only left in the turns, as it was before it faulted
            }
        }

        // With a time limit, the tasks that look domains up take turns when more than one has work (see
        // Scheduler::turn())
        try {
            $schedule->turn(array_map(function ($task_row) {
                return (string) $task_row->slug;
            }, $kept), $faulted_slugs);
            $faults = $schedule->turnFaults();
            // A query or lock that threw while the turn was worked out takes no turn: the run goes on without turns and
            // fails, and a lost connection stops it
            if ($schedule->claimFailed()) {
                if (!$schedule->databaseAnswers()) {
                    $this->stop(null, 'the database stopped answering while taking the turn');
                    return self::FAILED;
                }
                $this->failed = true;
            }
        } catch (\Throwable $e) {
            $this->stop($e, 'the turn could not be worked out');
            return self::FAILED;
        }

        foreach ($kept as $row) {

            if ($this->stopped) break;
            $slug = (string) $row->slug;

            // A due task whose turn check threw is recorded as failed under its claim and lock, without running it
            if (isset($faults[$slug]) && $faults[$slug] instanceof \Throwable) {
                $this->recordFault($row, $faults[$slug]);
                continue;
            }

            try {

                // Another contested run has claimed this task, so it's left to that run (see
                // Scheduler::leftToOtherRun()). A claim that threw is noted, and the connection checked.
                if ($schedule->leftToOtherRun($slug)) {
                    if ($schedule->claimFailed()) {
                        // The task was neither run nor recorded, so the run fails, and a lost connection stops it
                        if (!$schedule->databaseAnswers()) {
                            $this->stop(null, 'the database stopped answering while claiming ' . $this->logSlug($slug, $row->id));
                        } else {
                            $this->failed = true;
                        }
                    }
                    continue;
                }

                // Another run has this task, so it's left to that run.
                if (!$schedule->getTaskLock($row->id)) {
                    $this->releaseClaim($slug);
                    continue;
                }

            } catch (\Throwable $e) {

                // The task was neither run nor recorded: a lost connection stops the run, and otherwise the run fails and
                // goes on to the next task, letting go of the claim so another run can have this one
                if (!$schedule->databaseAnswers()) {
                    $this->stop($e, 'the lock of ' . $this->logSlug($slug, $row->id) . ' could not be taken');
                    break;
                }
                $this->logProblem('The lock of a scheduled task could not be taken (' . $this->logSlug($slug, $row->id) . ')', $e);
                $this->releaseClaim($slug);
                $this->failed = true;
                continue;

            }

            $this->runLocked($row);

        }

        // The turn locks are best effort: one that can't be let go of goes with the connection when the run ends
        try {
            $schedule->finishTurn();
        } catch (\Throwable $e) {
            $this->logProblem('The turn could not be finished', $e);
        }

        return $this->outcome();
    }

    // The run's outcome so far
    protected function outcome()
    {
        return ($this->failed || $this->stopped) ? self::FAILED : self::OK;
    }

    protected function noteCronTimeLimit()
    {
        SslFind::noteCronTimeLimit();
    }

    // The due tasks, in sort order, as cron.php always read them
    protected function dueTasks()
    {
        $stmt = $this->pdo->prepare("
            SELECT id, `name`, slug, expression, active
            FROM scheduler
            WHERE active = '1'
              AND next_run <= :next_run
            ORDER BY sort_order, id");
        $stmt->bindValue('next_run', $this->stamp(), \PDO::PARAM_STR);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /*
     * One due task, with its lock held (and its claim, if this run took one): any attempt left on its row is recorded
     * first, then its row is read again (another run may have just finished it), and it runs if it's still active, due,
     * and ready, with its turn credited as cron.php always credited it. Its lock, then its claim, are let go of however
     * it ends, each in its own try.
     */
    protected function runLocked($row)
    {
        $schedule = $this->schedule;
        $slug = (string) $row->slug;
        $task = $this->taskFor($slug);
        $started = $this->stamp();
        $result = null;
        $context = null;
        $withheld = false;

        try {

            /*
             * An attempt left on the row is recorded first. One whose record can't be written is left as it is (its
             * transaction rolled back, see Scheduler::recoverInterrupted()), so a later run can still record it and pause
             * the raise, and this task waits for that run: the run fails, and a lost connection stops it.
             */
            try {
                $schedule->recoverInterrupted($row->id);
            } catch (\Throwable $e) {
                $this->logProblem('A scheduled task\'s interrupted attempt could not be recorded (' . $this->logSlug($slug, $row->id) . ')', $e);
                if ($this->isLostConnection($e) || !$schedule->databaseAnswers()) {
                    $this->stop(null, 'the database stopped answering while recording ' . $this->logSlug($slug, $row->id));
                } else {
                    $this->failed = true;
                }
                return;
            }

            // Read the task again now that it's locked, since another run may have just finished it. A read that throws
            // records nothing, since the task may no longer be due: the run fails, and a lost connection stops it.
            try {
                $current = $schedule->getTask($row->id);
            } catch (\Throwable $e) {
                $this->logProblem('A scheduled task could not be read again (' . $this->logSlug($slug, $row->id) . ')', $e);
                if ($this->isLostConnection($e) || !$schedule->databaseAnswers()) {
                    $this->stop(null, 'the database stopped answering while reading ' . $this->logSlug($slug, $row->id));
                } else {
                    $this->failed = true;
                }
                return;
            }
            if (!$current || $current->active != '1' || $current->next_run > $this->stamp()) return;

            try {

                // A row whose slug DomainMOD doesn't know is recorded as a failure, so it shows on the Task Scheduler
                // page, and logged with its id, never its stored slug
                if ($task === null) {
                    $this->logSafely('critical', 'There are results, but no matching slugs', array('Task ID' => (int) $row->id));
                    $result = TaskResult::failed('unknown_task');
                    // Before the update, its next run is left as it was, as a task that threw (see Scheduler::finishTask())
                    $result->caught = true;
                } else {

                    // A task that can't run yet is skipped, as an inactive task is (such as Find Missing SSL Certificates
                    // while it isn't ready, see SslFindTask)
                    if (!$task->readyForSchedule($this->pdo)) return;
                    $withheld = (bool) $task->turnCreditWithheld($this->pdo);
                    if ($task->creditsTurnBeforeRun()) Scheduler::noteRan($slug);

                    list($scheduled_for, $is_retry, $first) = $schedule->attemptSlot($current, strtotime($this->stamp() . ' UTC'));
                    $context = new TaskContext(false, $this->pdo, $this->log, 0, $scheduled_for, $is_retry, $current->timezone ?? 'UTC',
                        $schedule->slotDay((string) ($current->expression ?? ''), (string) ($current->timezone ?? 'UTC'), (string) $scheduled_for));
                    $started = $this->stamp();
                    $task->logStart($this->log, array('Task ID' => $row->id, 'Name' => $row->name, 'Slug' => $slug,
                        'Expression' => $row->expression, 'Active' => $row->active, 'Next Run' => $current->next_run));
                    $schedule->startAttempt($row->id, Scheduler::attemptKind(), $first ? $scheduled_for : null);
                    $result = $task->run($context);
                    if (!$result instanceof TaskResult) $result = TaskResult::success();

                }

            } catch (\Throwable $e) {

                $result = $this->caught($e, $task, $slug);
                // The exception goes now: its trace can hold an object whose named lock is let go of only when the object
                // goes (such as a Change History action's, see ChangeHistoryOperation::holdNamedLock()), which would
                // otherwise stay held while the result is written and the next task runs
                unset($e);
                if ($result === null) return;

            }

            if (!$this->record($row->id, $started, $result, false)) return;
            if ($result->isFailed()) $this->failed = true;
            if ($task === null || $context === null) return;

            // Everything after the result is recorded has its own try, so it never changes the recorded result
            $this->afterRecord(function () use ($task, $result, $withheld, $slug) {
                if (!$task->creditsTurnBeforeRun() && $task->countsAsTurn($result, $withheld)) Scheduler::noteRan($slug);
                $task->afterTurnCredit($result, $withheld);
            }, $slug);
            $this->afterRecord(function () use ($task, $result, $context) {
                $task->logEnd($this->log, $result, $context);
            }, $slug);
            $this->afterRecord(function () use ($task, $result, $context) {
                $task->afterScheduledRun($result, $context);
            }, $slug);

        } finally {

            $this->releaseLocks($row->id, $slug);

        }
    }

    /*
     * A due task whose turn check threw (see Scheduler::turn()): under its claim (taken here, so a task another run has
     * claimed as its turn is left to that run) and its lock, the error is recorded as the task's failure, without
     * running it
     */
    protected function recordFault($row, \Throwable $fault)
    {
        $schedule = $this->schedule;
        $slug = (string) $row->slug;
        $this->logException($slug, $fault);

        $claimed = false;
        try {
            if (!$schedule->claimTask($slug)) return;
            $claimed = true;
            if (!$schedule->getTaskLock($row->id)) {
                $this->releaseClaim($slug);
                return;
            }
        } catch (\Throwable $e) {
            // The fault can't be recorded without the lock: a claim taken is let go of, so another run can have the task,
            // the run fails, and a lost connection stops it
            if ($claimed) $this->releaseClaim($slug);
            if (!$schedule->databaseAnswers()) {
                $this->stop($e, 'the lock of ' . $slug . ' could not be taken');
            } else {
                $this->logProblem('The lock of a scheduled task with a failed check could not be taken (' . $slug . ')', $e);
                $this->failed = true;
            }
            return;
        }

        try {
            // Read the task again now that it's locked, as runLocked() does, since another run may have just finished it
            $schedule->recoverInterrupted($row->id);
            $current = $schedule->getTask($row->id);
            if (!$current || $current->active != '1' || $current->next_run > $this->stamp()) return;
            $result = TaskResult::failed('exception', array(), $this->retryAfterException($this->taskFor($slug)));
            $result->error = ScheduledTask::exceptionError($fault);
            $result->caught = true;
            if ($this->record($row->id, $this->stamp(), $result, false)) $this->failed = true;
        } catch (\Throwable $e) {
            // The fault can't be recorded: the run fails, and a lost connection stops it
            $this->logProblem('A scheduled task\'s failed check could not be recorded (' . $slug . ')', $e);
            if ($this->isLostConnection($e) || !$schedule->databaseAnswers()) {
                $this->stop(null, 'the database stopped answering while recording ' . $slug);
            } else {
                $this->failed = true;
            }
        } finally {
            $this->releaseLocks($row->id, $slug);
        }
    }

    /*
     * The result for an exception a task threw: any open transaction is rolled back first, so the next task doesn't
     * start inside a broken one. A lost connection stops the run (null). A busy restore lock is 'busy', and anything else
     * is 'failed', with the exception's class and database error number as its error.
     */
    protected function caught(\Throwable $e, $task, $slug)
    {
        try {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        } catch (\Throwable $rollback_e) {
            // A rollback that fails is a connection that's gone, found just below
        }

        if ($this->isLostConnection($e) || !$this->schedule->databaseAnswers()) {
            $this->stop($e, $slug . ' lost the database connection');
            return null;
        }

        if ($e instanceof RestoreLockException) {
            $this->logSafely('warning', 'A scheduled task was skipped, since DomainMOD was busy', array('Slug' => $slug));
            $result = TaskResult::busy();
            $result->caught = true;
            return $result;
        }

        $this->logException($slug, $e);
        $result = TaskResult::failed('exception', array(), $this->retryAfterException($task));
        $result->error = ScheduledTask::exceptionError($e);
        $result->caught = true;
        return $result;
    }

    protected function retryAfterException($task)
    {
        return $task === null || (bool) $task->retryAfterException();
    }

    /*
     * Writes a task's result (see Scheduler::finishTask()) and returns whether it was written. A write that throws is
     * never turned into a different result: it's logged, the run's outcome becomes a failure, and the row keeps its
     * running flag, so the attempt is found as interrupted later. One best-effort write then changes the attempt from a
     * raised one to an ordinary one, so a run that wasn't cut off doesn't pause the raise. A lost connection stops the run.
     */
    protected function record($task_id, $started, TaskResult $result, $run_now)
    {
        try {

            $this->schedule->finishTask($task_id, $started, $result, $run_now);
            return true;

        } catch (\Throwable $e) {

            try {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            } catch (\Throwable $rollback_e) {
                // Found just below
            }
            if ($this->isLostConnection($e) || !$this->schedule->databaseAnswers()) {
                $this->stop($e, 'a result could not be saved');
                return false;
            }

            $this->failed = true;
            $this->logProblem('A scheduled task\'s result could not be saved (task ' . (int) $task_id . ')', $e);
            try {
                $stmt = $this->pdo->prepare("
                    UPDATE scheduler
                    SET attempt = 'scheduled'
                    WHERE id = :task_id
                      AND attempt = 'scheduled_raised'");
                $stmt->bindValue('task_id', $task_id, \PDO::PARAM_INT);
                $stmt->execute();
            } catch (\Throwable $downgrade_e) {
                // The next run records the attempt as interrupted, and pauses the raise for a day, which is accepted
            }
            return false;

        }
    }

    // One step after a task's result is recorded: a failure is logged and makes the run's outcome a failure, and a lost
    // connection stops the run
    protected function afterRecord(callable $step, $slug)
    {
        if ($this->stopped) return;
        try {
            $step();
        } catch (\Throwable $e) {
            try {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            } catch (\Throwable $rollback_e) {
                // Found just below
            }
            if ($this->isLostConnection($e) || !$this->schedule->databaseAnswers()) {
                $this->stop($e, $slug . ' lost the database connection after its result was saved');
                return;
            }
            $this->failed = true;
            $this->logProblem('A step after a scheduled task\'s result was saved failed (' . $slug . ')', $e);
        }
    }

    /*
     * Lets go of a task's lock, then its claim, each in its own try: a lock that can't be let go of makes the run's
     * outcome a failure (and a lost connection stops it), while the claim's release stays best effort, as it always was
     * (see Scheduler::releaseClaim()). Every named lock goes with the connection when the process ends.
     */
    protected function releaseLocks($task_id, $slug)
    {
        try {
            $this->schedule->releaseTaskLock($task_id);
        } catch (\Throwable $e) {
            $this->failed = true;
            if ($this->isLostConnection($e) || !$this->schedule->databaseAnswers()) {
                $this->stop($e, 'the lock of ' . $this->logSlug($slug, $task_id) . ' could not be let go of');
            } else {
                $this->logProblem('A scheduled task\'s lock could not be let go of (' . $this->logSlug($slug, $task_id) . ')', $e);
            }
        }
        // Another contested run can now try this task, if it's still due.
        $this->releaseClaim($slug);
    }

    protected function releaseClaim($slug)
    {
        try {
            $this->schedule->releaseClaim($slug);
        } catch (\Throwable $e) {
            // Best effort: finishTurn() tries again, and the claim goes with the connection
        }
    }

    // Whether an exception is a lost connection (driver errors 2006 and 2013)
    protected function isLostConnection(\Throwable $e)
    {
        return in_array(ScheduledTask::driverError($e), self::LOST_CONNECTION, true);
    }

    // Stops the run: nothing more can be recorded through a connection that's gone, and the outcome is a failure
    protected function stop($e, $why)
    {
        $this->stopped = true;
        $this->errorLog('DomainMOD: scheduled tasks stopped, since ' . $why . ($e instanceof \Throwable ? ' (' . ScheduledTask::exceptionSummary($e) . ')' : ''));
    }

    // A task's exception in PHP's error log: its slug, class, database error number, file, and line, never its message
    protected function logException($slug, \Throwable $e)
    {
        $this->errorLog('DomainMOD: scheduled task ' . $slug . ' failed with ' . ScheduledTask::exceptionSummary($e) . ' at '
            . $e->getFile() . ':' . $e->getLine());
    }

    // A problem in DomainMOD's log, or PHP's error log when the log can't be written (see Scheduler::logCronProblem())
    protected function logProblem($message, \Throwable $e)
    {
        try {
            $this->log->error($message, array('Error' => ScheduledTask::exceptionSummary($e)));
        } catch (\Throwable $log_e) {
            $this->errorLog('DomainMOD: ' . $message . ': ' . ScheduledTask::exceptionSummary($e));
        }
    }

    // A log line that can't fail the run
    protected function logSafely($level, $message, array $extra = array())
    {
        try {
            $this->log->$level($message, $extra);
        } catch (\Throwable $e) {
            $this->errorLog('DomainMOD: ' . $message);
        }
    }

    protected function errorLog($message)
    {
        error_log($message);
    }

    /*
     * Runs one task for Run Now (admin/scheduler/run.php), which holds the task's lock. Any attempt left on its row is
     * recorded first (see Scheduler::recoverInterrupted()), then the task's refusal is checked (see
     * ScheduledTask::runNowRefusal()), and it runs with Run Now's arguments (TaskContext::runNow()), whatever its switch
     * says. It never takes turns. The result is recorded as Run Now's (a working one counts as the run, a failed one
     * leaves the schedule as it was, see Scheduler::nextRunAfter()), the row is read again, and the messages are built
     * there and then, while the connection is still usable, so run.php only adds them to the session.
     *
     * Returns array('messages' => list of array(type, HTML), 'task' => the row read again, or false, 'write_expected' =>
     * whether a result was to be written, 'written' => whether it was, 'reread' => whether the row was read again, 'result'
     * => the TaskResult, or null). A failure before the task runs (the row's lookup, or recording an abandoned attempt)
     * is thrown, for run.php's fallback. A task that throws is recorded as failed, with one danger message in place of
     * its own, so no success message can follow a failure.
     */
    public function runNow($id, $user_id = 0)
    {
        $schedule = $this->schedule;
        $out = array('messages' => array(), 'task' => false, 'write_expected' => false, 'written' => false, 'reread' => false,
            'result' => null);

        $row = $schedule->getTask($id);
        if (!$row) return $out;
        $schedule->recoverInterrupted($id);

        $slug = (string) $row->slug;
        $task = $this->taskFor($slug);
        $context = new TaskContext(true, $this->pdo, $this->log, $user_id);
        $name = Scheduler::taskText($slug, 'name', $row->name);

        if ($task === null) {
            $out['task'] = $row;
            $out['reread'] = true;
            return $out;
        }

        $started = $this->stamp();
        $result = null;
        try {

            // Run Now runs a task whatever its switch says, but not one that can't run (see ScheduledTask::runNowRefusal())
            $refusal = $task->runNowRefusal($this->pdo);
            if ($refusal !== '') {
                $out['messages'][] = array('danger', $refusal);
                // The row read again for the htmx row, in its own try: the task never started, so a reread that fails
                // records nothing, and run.php's fallback reloads the page with the refusal
                try {
                    $out['task'] = $schedule->getTask($id);
                    $out['reread'] = (bool) $out['task'];
                } catch (\Throwable $e) {
                    $out['task'] = false;
                }
                return $out;
            }

            $task->logStart($this->log, array(_('Task ID') => $id, _('Name') => $row->name, _('Slug') => $slug,
                _('Expression') => $row->expression, _('Active') => $row->active, _('Next Run') => $row->next_run));
            $schedule->startAttempt($id, 'run_now');
            $result = $task->run($context);
            if (!$result instanceof TaskResult) $result = TaskResult::success();

        } catch (\Throwable $e) {

            try {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            } catch (\Throwable $rollback_e) {
                // A connection that's gone is found by the write below
            }
            if ($e instanceof RestoreLockException) {
                // A lock inside the task stayed busy: it stays due, and the lock's own message says why
                $result = TaskResult::busy(array('busy_message' => $e->getMessage()));
                $result->caught = true;
            } else {
                $this->logException($slug, $e);
                $result = TaskResult::failed('exception', array(), $this->retryAfterException($task));
                $result->error = ScheduledTask::exceptionError($e);
                $result->caught = true;
            }
            // The exception goes now, with any named lock an object in its trace holds (see runLocked())
            unset($e);

        }

        $out['result'] = $result;
        $out['write_expected'] = true;
        try {
            $schedule->finishTask($id, $started, $result, true);
            $out['written'] = true;
        } catch (\Throwable $e) {
            $this->logProblem('A scheduled task\'s result could not be saved (task ' . (int) $id . ')', $e);
            // The message says how the task went, as far as that's known, so a task that worked isn't reported as failed
            if ($result->isBusy()) {
                $out['messages'][] = array((string) $result->fact('busy_level', 'danger'), htmlspecialchars((string) $result->fact('busy_message', ''), ENT_QUOTES, 'UTF-8'));
            } elseif ($result->isFailed()) {
                // TRANSLATORS: %s is the task's name, such as Send Expiration Email.
                $out['messages'][] = array('danger', htmlspecialchars(sprintf(_("The %s task failed, and its result couldn't be saved."), $name), ENT_QUOTES, 'UTF-8'));
            } else {
                // TRANSLATORS: %s is the task's name, such as Send Expiration Email.
                $out['messages'][] = array('warning', htmlspecialchars(sprintf(_("The %s task ran, but its result couldn't be saved."), $name), ENT_QUOTES, 'UTF-8'));
            }
            return $out;
        }

        // Its end notices, after the result is saved, so they never change it
        try {
            $task->logEnd($this->log, $result, $context);
        } catch (\Throwable $e) {
            $this->errorLog('DomainMOD: the end of Run Now could not be logged (' . ScheduledTask::exceptionSummary($e) . ')');
        }

        try {
            $out['task'] = $schedule->getTask($id);
            $out['reread'] = (bool) $out['task'];
        } catch (\Throwable $e) {
            $out['task'] = false;
        }

        try {
            if ($result->caught && $result->isFailed()) {
                $out['messages'][] = array('danger', $this->failedMessage($name));
            } elseif ($result->isBusy()) {
                // A busy result always keeps its own message (the lock's), whether or not the row could be read again
                $out['messages'][] = array((string) $result->fact('busy_level', 'danger'), htmlspecialchars((string) $result->fact('busy_message', ''), ENT_QUOTES, 'UTF-8'));
            } elseif (!$out['reread']) {
                $out['messages'][] = $result->isFailed() ? array('danger', $this->failedMessage($name))
                    // TRANSLATORS: %s is the task's name, such as Send Expiration Email.
                    : array('success', htmlspecialchars(sprintf(_('The %s task ran. Its row shows the result.'), $name), ENT_QUOTES, 'UTF-8'));
            } else {
                $out['messages'] = $task->runNowMessages($result, $out['task'], $context);
            }
        } catch (\Throwable $e) {
            if ($result->isFailed()) {
                $out['messages'] = array(array('danger', $this->failedMessage($name)));
            } elseif ($result->isBusy()) {
                $out['messages'] = array(array((string) $result->fact('busy_level', 'danger'), htmlspecialchars((string) $result->fact('busy_message', ''), ENT_QUOTES, 'UTF-8')));
            } else {
                $out['messages'] = array(array('success', htmlspecialchars(sprintf(_('The %s task ran. Its row shows the result.'), $name), ENT_QUOTES, 'UTF-8')));
            }
        }

        return $out;
    }

    // Run Now's message for a task that threw (HTML)
    protected function failedMessage($name)
    {
        if ($this->schedule->hasTaskResults()) {
            // TRANSLATORS: %s is the task's name, such as Send Expiration Email.
            return htmlspecialchars(sprintf(_('The %s task failed. Its row shows the error.'), $name), ENT_QUOTES, 'UTF-8');
        }
        // TRANSLATORS: %s is the task's name, such as Send Expiration Email.
        return htmlspecialchars(sprintf(_("The %s task failed. PHP's error log has the details."), $name), ENT_QUOTES, 'UTF-8');
    }

    // The exit code for a run's outcome, on the command line: 0 when it worked, 1 when a task failed, 2 when it was skipped
    public static function exitCode($outcome)
    {
        if ($outcome === self::FAILED) return 1;
        if ($outcome === self::SKIPPED) return 2;
        return 0;
    }

    /*
     * The HTTP status for a web run's outcome: 200, 500, or 503, with the cron key set ($keyed). Without a key, anyone who
     * can reach cron.php can start a run, so it's always 200, as before (Greg's choice, 2026-12-05).
     */
    public static function httpStatus($outcome, $keyed)
    {
        if (!$keyed) return 200;
        if ($outcome === self::FAILED) return 500;
        if ($outcome === self::SKIPPED) return 503;
        return 200;
    }

} //@formatter:on
