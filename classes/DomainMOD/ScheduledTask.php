<?php
/**
 * /classes/DomainMOD/ScheduledTask.php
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
 * One of the Task Scheduler's tasks, as cron.php (through TaskRunner) and Run Now (admin/scheduler/run.php) both run it.
 * Each task is a subclass named after its job (such as CleanupTask), listed in ScheduledTasks. The defaults here suit
 * most tasks: a subclass gives its slug, name, description, the label its log lines use, and run(), and overrides only
 * what's different about it.
 *
 * The turn-taking facts (takesTurns() and the methods after it) are for the tasks in Scheduler::TURN_TASKS only, and
 * Scheduler::turn() reads them. Every check the Task Scheduler makes before a task runs (readyForSchedule(),
 * runNowRefusal(), and the turn checks) lets a query that fails through, so it's recorded as the task's failure rather
 * than taken for a task with nothing to do (see TaskRunner).
 */
abstract class ScheduledTask
{
    // The most names a value list in a stored error keeps (see encodeError())
    const ERROR_LIST_MAX = 10;

    abstract public function slug();

    // The translated name and description (Scheduler::taskText() shows them, with the stored text for an unknown slug)
    abstract public function name();

    abstract public function description();

    // The label of the task's [START] and [END] log lines (translated, as cron.php always wrote them)
    abstract public function logLabel();

    // Runs the task once, and returns how it went
    abstract public function run(TaskContext $context);

    // Whether a scheduled run can start the task now, checked after the task's row is read again under its lock (one
    // that can't is skipped, as an inactive task is)
    public function readyForSchedule(\PDO $pdo)
    {
        return true;
    }

    // The message Run Now shows instead of running the task (translated and escaped), or '' when it can run
    public function runNowRefusal(\PDO $pdo)
    {
        return '';
    }

    /*
     * The messages Run Now shows for a result, as a list of array(type, HTML), type being 'danger', 'warning', or
     * 'success'. $task_after is the task's row read again after its result was recorded (some messages say when it's
     * next due), and $context holds the connection for any further lookups.
     */
    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        return array();
    }

    // Runs only in cron.php, after the result is recorded and before the task's lock is let go of (empty here)
    public function afterScheduledRun(TaskResult $result, TaskContext $context)
    {
    }

    // The [START] log line, before the run
    public function logStart(Log $log, array $log_extra)
    {
        $log->notice(sprintf('[%s]' . $this->logLabel(), Format::toUpper(_('Start'))), $log_extra);
    }

    /*
     * The log lines after the result is recorded: the [END] line, with the run's counts when the task gives any. A task
     * that logs more (such as a warning) adds it here, so a log write that fails can never change the recorded result.
     */
    public function logEnd(Log $log, TaskResult $result, TaskContext $context)
    {
        $message = sprintf('[%s]' . $this->logLabel(), Format::toUpper(_('End')));
        if ($result->summary) {
            $log->notice($message, $result->summary);
        } else {
            $log->notice($message);
        }
    }

    // Whether a failure that threw (or an attempt that was cut off) is worth retrying in the same daily slot
    public function retryAfterException()
    {
        return true;
    }

    public function retryAfterInterruption()
    {
        return true;
    }

    public function takesTurns()
    {
        return false;
    }

    // The time the task needs left in the request when it starts on its turn
    public function turnNeeds()
    {
        return 0;
    }

    // Whether the task has work for a scheduled run, by a cheap query
    public function hasWork(\PDO $pdo)
    {
        return false;
    }

    // Whether the task is left out of a run's turns before they're worked out (such as one that can't run yet)
    public function leftOutOfTurns(\PDO $pdo)
    {
        return false;
    }

    // Whether a run that's about to start can't count as the task's turn, checked under its lock just before it runs
    public function turnCreditWithheld(\PDO $pdo)
    {
        return false;
    }

    // Whether the turn is credited before the task runs (most tasks), or after, from its result (countsAsTurn())
    public function creditsTurnBeforeRun()
    {
        return true;
    }

    public function countsAsTurn(TaskResult $result, $withheld)
    {
        return true;
    }

    // After the turn is credited (or not), for a task that notes it (see SslFindTask), on a scheduled run only
    public function afterTurnCredit(TaskResult $result, $withheld)
    {
    }

    /*
     * A stored error (scheduler.last_error, see encodeError()) as plain text in the viewer's language, or '' when there's
     * none. It works from the code alone, so it needs no task class, and it never holds an exception's message.
     */
    public static function errorText($last_error)
    {
        $error = self::decodeError($last_error);
        $count = function ($key) use ($error) {
            return number_format((int) ($error[$key] ?? 0));
        };

        switch ((string) ($error['code'] ?? '')) {

            case '':
                return '';

            case 'exception':
                $driver = (int) ($error['driver'] ?? 0);
                if ($driver > 0) {
                    // TRANSLATORS: %s is the database's error number, such as 1054.
                    return sprintf(_('It stopped with a database error (%s).'), $driver);
                }
                // TRANSLATORS: %s is the kind of error, such as TypeError.
                return sprintf(_('It stopped with an unexpected error (%s).'), self::className($error['class'] ?? ''));

            case 'conflict':
                return _('Someone else was changing the same records, so it stopped part-way.');

            case 'interrupted':
                return _('It stopped part-way, probably because a time limit on the web server cut it off, or because the server or database restarted. Running cron.php from the command line avoids web time limits.');

            case 'unknown_task':
                return _("DomainMOD doesn't know this task.");

            case 'email_failed':
                $text = '';
                if ((int) ($error['failed'] ?? 0) > 0) {
                    $text = ExpirationEmailTask::failedText((int) $error['failed'], (int) ($error['recipients'] ?? 0));
                }
                if ((int) ($error['unrecorded'] ?? 0) > 0) {
                    $unrecorded = (int) $error['unrecorded'];
                    $text = trim($text . ' ' . sprintf(ngettext("The expiration email was sent to %s user, but that couldn't be recorded, so they may get it again.",
                        "The expiration email was sent to %s users, but that couldn't be recorded, so they may get it again.", $unrecorded), $count('unrecorded')));
                }
                return $text;

            case 'rates_failed':
                return _("Some conversion rates couldn't be fetched, so they weren't changed.");

            case 'no_currencies':
                return _('No user currencies were found, so no conversion rates were updated.');

            case 'version_failed':
                return VersionCheckTask::failedText();

            case 'dw':
                return DwBuild::failureMessage($error, false);

            case 'publish':
                return ForSalePublish::errorText((string) ($error['reason'] ?? ''));

        }

        return sprintf(_('It stopped with an unexpected error (%s).'), self::className($error['code'] ?? ''));
    }

    /*
     * The note about expiry email recipients still waiting (the 'pending' count beside any error, see encodeError()), as
     * plain text in the viewer's language, or '' when none are. $no_retry is a row with no retry waiting (its retry slot
     * cleared, such as by a change of run time), whose recipients then wait for the next scheduled email.
     */
    public static function pendingText($last_error, $no_retry = false)
    {
        $error = self::decodeError($last_error);
        $pending = (int) ($error['pending'] ?? 0);
        if ($pending <= 0) return '';
        if (!empty($error['pending_closed']) || $no_retry) {
            return sprintf(ngettext("The expiration email wasn't sent to %s user. They're included in the next scheduled email if they're still subscribed.",
                "The expiration email wasn't sent to %s users. They're included in the next scheduled email if they're still subscribed.", $pending), number_format($pending));
        }
        return sprintf(ngettext('Waiting to send the expiration email to %s user.', 'Waiting to send the expiration email to %s users.', $pending), number_format($pending));
    }

    // The error's code and values from a stored error (an empty array for none, or for anything that isn't one)
    public static function decodeError($last_error)
    {
        if (!is_string($last_error) || $last_error === '') return array();
        $error = json_decode($last_error, true);
        return is_array($error) ? $error : array();
    }

    /*
     * An error (a code and values, see TaskResult) as stored in scheduler.last_error, as JSON: a value list keeps at most
     * ERROR_LIST_MAX entries, with the count of the rest beside it (as KEY_more), so the JSON always fits and stays valid.
     * $pending is the expiry email's recipients left for a retry (see Scheduler::nextRunAfter()), kept beside any
     * failure, and $closed says their slot has ended. '' when there's nothing to store.
     */
    public static function encodeError(array $error, $pending = 0, $closed = false)
    {
        $stored = array();
        foreach ($error as $key => $value) {
            if (is_array($value)) {
                $list = array_values($value);
                if (count($list) > self::ERROR_LIST_MAX) $stored[$key . '_more'] = count($list) - self::ERROR_LIST_MAX;
                $value = array_slice($list, 0, self::ERROR_LIST_MAX);
            }
            $stored[$key] = $value;
        }
        if ((int) $pending > 0) {
            $stored['pending'] = (int) $pending;
            if ($closed) $stored['pending_closed'] = true;
        }
        if (!$stored) return '';
        $json = json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return is_string($json) ? $json : '';
    }

    /*
     * An exception as a stored error (see errorText()): 'conflict' for a deadlock or a changed row (errors 1213 and 1020,
     * see domainmod_restore_is_conflict()), otherwise 'exception' with its class and, for a database error, the
     * driver's error number. Never its message, which can hold a value from the query or a registrar address with its key.
     */
    public static function exceptionError(\Throwable $e)
    {
        // A deadlock or a snapshot conflict, as domainmod_restore_is_conflict() reads them (that file isn't always loaded)
        $driver = self::driverError($e);
        if ($e instanceof \PDOException && in_array($driver, array(1020, 1213), true)) return array('code' => 'conflict');
        $error = array('code' => 'exception', 'class' => self::className(get_class($e)));
        if ($driver > 0) $error['driver'] = $driver;
        return $error;
    }

    // An exception as a log line gives it: its class, and for a database error the driver's error number, never its message
    public static function exceptionSummary(\Throwable $e)
    {
        $driver = self::driverError($e);
        return get_class($e) . ($driver > 0 ? ' (' . $driver . ')' : '');
    }

    // The database driver's error number of a PDOException (such as 1054), or 0
    public static function driverError(\Throwable $e)
    {
        if (!$e instanceof \PDOException) return 0;
        if (is_array($e->errorInfo) && isset($e->errorInfo[1]) && is_numeric($e->errorInfo[1])) return (int) $e->errorInfo[1];
        return is_int($e->getCode()) ? (int) $e->getCode() : 0;
    }

    // A class name as an error shows it: without its namespace, letters, digits, and underscores only
    protected static function className($class)
    {
        $class = (string) $class;
        $short = substr($class, (int) strrpos('\\' . $class, '\\'));
        $short = preg_replace('/[^A-Za-z0-9_]/', '', $short);
        return $short === '' ? 'Error' : $short;
    }

} //@formatter:on
