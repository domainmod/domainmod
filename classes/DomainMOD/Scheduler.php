<?php
/**
 * /classes/DomainMOD/Scheduler.php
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

class Scheduler
{
    /*
     * How long cron.php can go without running before administrators are warned (see healthState()). It should run every
     * 10 minutes, but some hosts only allow hourly cron jobs, so two hours keeps the warning from coming and going.
     */
    const CRON_STALE_SECONDS = 7200;

    // The database version whose update adds settings.cron_last_run, the record of cron.php's last run
    const CRON_LAST_RUN_DB_VERSION = '4.26.0';

    /*
     * The session entry that hides the Dashboard's "hasn't run since" warning until the administrator signs out, from
     * the warning's close button (admin/scheduler/dismiss-warning.php, Greg's choice, 2026-11-27). It holds the last
     * run the warning showed, so a newer outage, with a different last run, shows it again.
     */
    const WARNING_DISMISSED = 's_cron_warning_dismissed';

    /*
     * The tasks that take turns in a cron run with a time limit (see turn()), in the order a run reaches them (their sort
     * order) and in the order the turn passes between them
     */
    const TURN_TASKS = array('domain-queue', 'ssl-queue', 'domain-refresh', 'ssl-refresh', 'ssl-find', 'watch-list',
        'redirect-check');

    // How long a run keeps trying for a turn lock held with no claims (see takeTurn())
    const TURN_RETRY_WAIT = 2;

    // The database version whose update adds the task result columns (see hasTaskResults())
    const TASK_RESULTS_DB_VERSION = '5.01.0';

    // The task result columns (table, column, definition), as install/go.php and the 5.01.0 update add them, for the
    // restore's repair of a partial import (see RestoreRecovery::schedulerResultsCleanup())
    const TASK_RESULT_COLUMNS = array(
        array('scheduler', 'last_result', "VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT ''"),
        array('scheduler', 'last_error', "TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NULL"),
        array('scheduler', 'failures', "INT(10) UNSIGNED NOT NULL DEFAULT '0'"),
        array('scheduler', 'failing_since', "DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'"),
        array('scheduler', 'last_success', "DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'"),
        array('scheduler', 'scheduled_for', "DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'"),
        array('scheduler', 'retries', "TINYINT(3) UNSIGNED NOT NULL DEFAULT '0'"),
        array('scheduler', 'attempt', "VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT ''"),
        array('scheduler', 'attempt_started', "DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'"),
        array('user_settings', 'expiration_email_day', "DATE NOT NULL DEFAULT '1970-01-01'"),
        array('settings', 'cron_raise_paused_until', "DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'"));

    /*
     * Backoff (see nextRunAfter()): a daily task that fails is tried again RETRY_SECONDS after it finished, up to
     * DAILY_RETRIES times for the same scheduled time, and a task that runs more often keeps its own times until it has
     * failed FREQUENT_FAILURES times in a row, then waits at least BACKOFF_SECONDS after each failure (Greg's choice,
     * 2026-12-05)
     */
    const RETRY_SECONDS = 1800;
    const DAILY_RETRIES = 3;
    const FREQUENT_FAILURES = 3;
    const BACKOFF_SECONDS = 3600;

    /*
     * A web run of cron.php with its key set gets RAISED_TIME_LIMIT seconds where PHP's limit is lower, and after one
     * that did is cut off mid-task, its web runs keep the host's limit for RAISE_PAUSE_SECONDS (see
     * raiseCronTimeLimit())
     */
    const RAISED_TIME_LIMIT = 300;
    const RAISE_PAUSE_SECONDS = 86400;

    /*
     * The session entry that hides the Dashboard's failing-task warning until the administrator signs out (see
     * failureAlert()). It holds the fingerprint of the failures the warning showed, so a different set shows it again.
     */
    const FAILURE_WARNING_DISMISSED = 's_task_failure_warning_dismissed';

    // How many failures in a row put a task on the Dashboard's warning (the expiry email's first one does, see
    // failureAlert())
    const ALERT_FAILURES = 3;

    public $deeb;
    public $time;

    // This cron run's turn (see turn()): null outside cron.php, with an owner of '' in a run that takes no turns
    protected static $turn = null;

    // Whether this cron run raised PHP's time limit (see raiseCronTimeLimit()), so its attempts are recorded as such
    protected static $raised = false;

    // Whether the database has the task result columns (see hasTaskResults()), worked out once for each Scheduler
    protected $task_results = null;

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->time = new Time();
    }

    /*
     * The turn for a cron run, called by cron.php after its due-task query with the slugs of the tasks it will run.
     *
     * With a time limit (max_execution_time), a run can't fit a lookup from every task that looks domains up, so a run
     * in which at least two of TURN_TASKS will run and have work (a contested run) gives one of them its turn: the tasks
     * before it in the run stop with its needs left (see reserveFor()), and it uses its usual budget. Only one run holds
     * the turn at a time, for the whole run (see takeTurn()), and a contested run that finds another run holding it
     * leaves the turn tasks that run claimed to it (see leftToOtherRun()). temp/scheduler-turn holds whose turn is next. A
     * task due later than this run keeps the turn pointed at it, while a task that's off or has no work is passed over.
     * The turn moves on at the end of the run (see finishTurn()), only when the task it points at ran. Returns the slug
     * of the task that owns the run, or '' for a run that takes no turns.
     */
    public function turn(array $due_slugs, array $faulted = array())
    {
        $pdo = $this->deeb->cnxx;

        /*
         * Each task's own reasons to take no turn (see ScheduledTask::leftOutOfTurns()), such as Find Missing SSL
         * Certificates while it isn't ready, or while PHP's time limit leaves no room for a domain's lookups (it then runs
         * only with whatever time is left), so no task keeps time for it. A check that throws leaves only that task out
         * of the turns, with its error kept for TaskRunner to record (see turnFaults()), so it's never asked twice. The
         * tasks in $faulted (their interrupted attempt couldn't be recorded, see clearStoppedTasks()) are left out too.
         */
        $faults = array_fill_keys($faulted, null);
        $kept = array();
        $left_out = array();
        foreach ($due_slugs as $slug) {
            if (array_key_exists($slug, $faults)) continue;
            $task = $this->taskFor($slug);
            if ($task !== null && $task->takesTurns()) {
                try {
                    if ($task->leftOutOfTurns($pdo)) {
                        $left_out[] = $slug;
                        continue;
                    }
                } catch (\Throwable $e) {
                    $faults[$slug] = $e;
                    continue;
                }
            }
            $kept[] = $slug;
        }
        $due_turns = array_values(array_intersect(self::TURN_TASKS, $kept));
        self::$turn = array('owner' => '', 'handle' => null, 'turn_lock' => false, 'claims' => array(), 'pointer' => '',
            'stored' => '', 'ran' => array(), 'locked_out' => false, 'due' => $due_turns, 'faults' => $faults,
            'claim_error' => false);

        if ((int) ini_get('max_execution_time') <= 0 || count($due_turns) < 2) return '';

        try {
            /*
             * A due task whose work check throws is left out of the due list (which reserveFor() reads) before any
             * return, so no time is kept for it, and it's never the owner. Its error is kept for TaskRunner to record.
             */
            $work = array();
            foreach ($due_turns as $slug) {
                try {
                    $work[$slug] = $this->hasWorkFor($pdo, $slug);
                } catch (\Throwable $e) {
                    self::$turn['faults'][$slug] = $e;
                    self::$turn['due'] = array_values(array_diff(self::$turn['due'], array($slug)));
                }
            }
            $due_turns = self::$turn['due'];
            if (count(array_filter($work)) < 2) return '';

            // Every turn task's state: eligible (runs now with work), waiting (on, with work, but not due in this run),
            // or passed (off, missing, without work, or its check failed)
            $active = $pdo->query("
                SELECT slug, active
                FROM scheduler
                WHERE slug IN ('" . implode("', '", self::TURN_TASKS) . "')")->fetchAll(\PDO::FETCH_KEY_PAIR);
            $states = array();
            foreach (self::TURN_TASKS as $slug) {
                if (isset($work[$slug])) {
                    $states[$slug] = $work[$slug] ? 'eligible' : 'passed';
                } elseif (array_key_exists($slug, self::$turn['faults'])) {
                    $states[$slug] = 'passed';
                } elseif ((string) ($active[$slug] ?? '0') !== '1') {
                    $states[$slug] = 'passed';
                } else {
                    // A task that isn't due in this run and whose check throws is passed over for the run, and logged. A
                    // due task left out of the turns is still due, so its error is kept for TaskRunner, which records the
                    // failed check without running the task.
                    try {
                        $states[$slug] = $this->hasWorkFor($pdo, $slug) ? 'waiting' : 'passed';
                    } catch (\Throwable $e) {
                        $states[$slug] = 'passed';
                        if (in_array($slug, $left_out, true)) {
                            self::$turn['faults'][$slug] = $e;
                        } else {
                            $this->logCronProblem('A scheduled task\'s check for work failed (' . $slug . ')', $e);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // The run takes no turn, and the error is logged and noted, so TaskRunner fails the run (see claimFailed())
            self::$turn['claim_error'] = true;
            $this->logCronProblem('The scheduled tasks\' turns could not be worked out', $e);
            return '';
        }

        return $this->takeTurn($states, $due_turns);
    }

    // The task for a slug (see ScheduledTasks), its own method so the tests can use stand-ins
    protected function taskFor($slug)
    {
        return ScheduledTasks::forSlug($slug);
    }

    // Whether a turn task has work, through its class (see ScheduledTask::hasWork()), letting a query that fails through
    protected function hasWorkFor(\PDO $pdo, $slug)
    {
        $task = $this->taskFor($slug);
        return $task !== null && $task->takesTurns() && (bool) $task->hasWork($pdo);
    }

    /*
     * The due tasks whose turn checks threw in this run (see turn()), each with its error, for TaskRunner to record as
     * failed, and null for one whose interrupted attempt couldn't be recorded (see clearStoppedTasks()), which isn't
     * recorded again
     */
    public function turnFaults()
    {
        return self::$turn['faults'] ?? array();
    }

    /*
     * Takes the turn for a contested run, given each turn task's state (see turn()) and its due turn tasks, and returns
     * the task that owns the run, or '' when another run holds the turn.
     *
     * Two kinds of database lock keep overlapping runs apart (see getTurnLock()): the turn lock, held by the run that
     * holds the turn for the whole run, and a claim on each turn task, which a contested run holds while it runs that
     * task. The holder claims its owner as soon as it has the turn lock, so no other run can take the owner's task with
     * less time than the holder keeps for it. Every other turn task is claimed by whichever contested run reaches it
     * first (see leftToOtherRun()), and a run lets go of a claim once it's done with the task (see releaseClaim()). A run
     * that finds the turn held takes none and never moves it. Taking a claim is a single lock, so two runs can't both
     * think they have one. A turn lock held with no claims (a run that takes no turns moving the turn as it finishes, or
     * a holder done with its owner) is tried again for up to TURN_RETRY_WAIT seconds. Every lock is taken without
     * waiting, so they can't deadlock, and they're all let go of by the end of the run (see finishTurn()), or by the
     * database when the connection ends, so a run that dies frees them straight away.
     *
     * The owner comes from the pointer in temp/scheduler-turn (see turnOwner()), locked while the run holds the turn. A
     * task another run has already claimed can't own the run: it waits for its turn instead, and if it runs later in this
     * run, that doesn't count as its turn (see finishTurn()). Where the file can't be used (a temp folder the cron user
     * can't write, say), whose turn is next can't be kept between runs, so the walk around the cycle starts at a random
     * task instead, and a task that's eligible (due in the run, with work) still owns at least one of those runs in four,
     * on average.
     */
    protected function takeTurn(array $states, array $due_turns)
    {
        $deadline = microtime(true) + self::TURN_RETRY_WAIT;
        try {
            do {
                if ($this->getTurnLock('')) break;
                // A claim held by the run holding the turn lock, on any turn task, since its owner may not be due in this
                // run (a claim another run holds says nothing about the turn)
                $holder = $this->turnLockHolder('');
                $claimed = false;
                foreach (self::TURN_TASKS as $slug) {
                    if ($holder !== null && $this->turnLockHolder($slug) === $holder) $claimed = true;
                }
                if ($claimed || microtime(true) >= $deadline) {
                    self::$turn['locked_out'] = true;
                    return '';
                }
                usleep(100000);
            } while (true);
        } catch (\Throwable $e) {
            // A database error takes no turn, and is logged and noted, so TaskRunner fails the run (see claimFailed())
            self::$turn['locked_out'] = false;
            self::$turn['claim_error'] = true;
            $this->logCronProblem('The scheduled tasks\' turn lock could not be taken', $e);
            return '';
        }

        // Without a turn in the file, the start is random, and the pointer worked out from it is written at the end
        $handle = self::openTurnFile();
        $stored = $handle !== null ? self::readTurnFile($handle) : '';
        $start = $stored !== '' ? $stored : static::randomTurn();
        $claims = array();
        $demoted = array();
        try {
            do {
                list($owner, $pointer) = self::turnOwner($states, $start);
                if ($owner === '') break;
                if ($this->getTurnLock($owner)) {
                    $claims[] = $owner;
                    break;
                }
                $states[$owner] = 'waiting';
                $demoted[] = $owner;
            } while (true);
        } catch (\Throwable $e) {
            if ($handle !== null) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
            $this->releaseTurnLocks(array(''));
            // Logged and noted, so TaskRunner fails the run (see claimFailed()), and the tasks run without turns
            self::$turn['claim_error'] = true;
            $this->logCronProblem('A scheduled task\'s turn claim could not be taken', $e);
            return '';
        }
        self::$turn = array('owner' => $owner, 'handle' => $handle, 'turn_lock' => true, 'claims' => $claims,
            'demoted' => $demoted, 'pointer' => $pointer, 'stored' => $stored, 'ran' => array(), 'locked_out' => false,
            'due' => $due_turns, 'faults' => self::$turn['faults'] ?? array(), 'claim_error' => false);

        return $owner;
    }

    // Where the walk around the cycle starts when temp/scheduler-turn can't be used or holds no turn: a random turn task
    protected static function randomTurn()
    {
        return self::TURN_TASKS[random_int(0, count(self::TURN_TASKS) - 1)];
    }

    /*
     * Whether this cron run leaves a task to another run, asked as the run reaches each task. In a contested run (one
     * holding the turn, or one that found it held), a due turn task this run hasn't claimed is claimed now, without
     * waiting, and left to the other run only when another run has it claimed (or the claim can't be asked for). A claim
     * taken here is let go of once the run is done with the task (see releaseClaim()). Any other task, and every task in
     * a run that takes no turns, is never left.
     */
    public function leftToOtherRun($slug)
    {
        if (self::$turn === null || (empty(self::$turn['turn_lock']) && empty(self::$turn['locked_out']))
            || !in_array($slug, self::$turn['due'] ?? array(), true) || in_array($slug, self::$turn['claims'] ?? array(), true)) {
            return false;
        }
        try {
            if (!$this->getTurnLock($slug)) return true;
        } catch (\Throwable $e) {
            // Noted, so TaskRunner checks the connection (see claimFailed())
            self::$turn['claim_error'] = true;
            return true;
        }
        self::$turn['claims'][] = $slug;
        return false;
    }

    // Whether a query or lock threw while turn() worked out the turn, or the last claim leftToOtherRun() tried threw,
    // cleared as it's read
    public function claimFailed()
    {
        if (self::$turn === null || empty(self::$turn['claim_error'])) return false;
        self::$turn['claim_error'] = false;
        return true;
    }

    /*
     * Takes a task's claim for this run, whether or not the run is contested, so a task another run has claimed as its
     * turn is never recorded as failed under it (see TaskRunner, for a due task whose turn check threw). True when this
     * run has it (taken now or already), false when another run holds it. A database error is thrown. It's let go of as
     * any claim is (see releaseClaim()).
     */
    public function claimTask($slug)
    {
        if (self::$turn === null) return true;
        if (in_array($slug, self::$turn['claims'] ?? array(), true)) return true;
        if (!$this->getTurnLock($slug)) return false;
        self::$turn['claims'][] = $slug;
        return true;
    }

    /*
     * The owner of a contested run and where the turn points afterwards, from each turn task's state (see turn()) and
     * the stored pointer: walking the cycle from the pointer, the first eligible task owns the run. Passed tasks before
     * it are passed over for good (the pointer moves past them), while a waiting task keeps the pointer, so it owns the
     * first contested run it's eligible for.
     */
    public static function turnOwner(array $states, $stored)
    {
        $count = count(self::TURN_TASKS);
        $start = (int) array_search($stored, self::TURN_TASKS, true);
        $pointer = self::TURN_TASKS[$start];
        $holding = false;

        for ($i = 0; $i < $count; $i++) {
            $slug = self::TURN_TASKS[($start + $i) % $count];
            $state = $states[$slug] ?? 'passed';
            if ($state === 'eligible') return array($slug, $pointer);
            if ($state === 'waiting') {
                $holding = true;
            } elseif (!$holding) {
                $pointer = self::TURN_TASKS[($start + $i + 1) % $count];
            }
        }

        return array('', $pointer);
    }

    // The task after $slug in the turn cycle
    public static function nextTurn($slug)
    {
        $index = array_search($slug, self::TURN_TASKS, true);
        return self::TURN_TASKS[($index === false ? 0 : $index + 1) % count(self::TURN_TASKS)];
    }

    // Whether a turn task has work for a scheduled run, by a cheap query (false for a task that isn't a turn task), from
    // its class (see ScheduledTask::hasWork())
    public static function taskHasWork(\PDO $pdo, $slug)
    {
        $task = ScheduledTasks::forSlug($slug);
        return $task !== null && $task->takesTurns() && (bool) $task->hasWork($pdo);
    }

    // The time a task needs left in the request when it starts on its turn (the Domain Queue needs none, since it runs
    // first), from its class (see ScheduledTask::turnNeeds())
    public static function turnNeeds($slug)
    {
        $task = ScheduledTasks::forSlug($slug);
        return $task !== null && $task->takesTurns() ? (int) $task->turnNeeds() : 0;
    }

    /*
     * The seconds a task leaves for the lookup tasks after it, outside Run Now (which never takes turns).
     *
     * For a turn task: the owner's needs when $slug comes before it in the run, and 0 for the owner itself, the tasks
     * after it, and a run that takes no turns.
     *
     * For a task outside TURN_TASKS (one that waits for the hosting lock, see Hosting::taskWait()): the owner's needs
     * until the owner starts, and in a run with no owner, the largest needs of the due turn tasks that haven't started
     * yet. With only the SSL Queue due, that's its 20 seconds before it starts and 0 after.
     */
    public static function reserveFor($slug)
    {
        if (self::$turn === null) return 0;
        $owner = self::$turn['owner'] ?? '';
        if (!in_array($slug, self::TURN_TASKS, true)) {
            if ($owner !== '') return empty(self::$turn['ran'][$owner]) ? self::turnNeeds($owner) : 0;
            $needs = array(0);
            foreach (self::$turn['due'] ?? array() as $due) {
                if (empty(self::$turn['ran'][$due])) $needs[] = self::turnNeeds($due);
            }
            return max($needs);
        }
        if ($owner === '') return 0;

        $order = array_flip(self::TURN_TASKS);
        if (!isset($order[$slug], $order[$owner]) || $order[$slug] >= $order[$owner]) return 0;

        return self::turnNeeds($owner);
    }

    // Records that a task ran in this cron run (one skipped after its reread, as no longer active or due, didn't)
    public static function noteRan($slug)
    {
        if (self::$turn !== null) self::$turn['ran'][$slug] = true;
    }

    /*
     * Lets go of this run's claim on a turn task once it's done with the task (it ran, it was no longer due, or another
     * request had its lock), so another contested run can try the task itself if it's still due (see leftToOtherRun())
     */
    public function releaseClaim($slug)
    {
        if (self::$turn === null || !in_array($slug, self::$turn['claims'] ?? array(), true)) return;
        // One that fails to go back stays on the list, for finishTurn() to try again
        if (!$this->releaseTurnLocks(array($slug))) {
            self::$turn['claims'] = array_values(array_diff(self::$turn['claims'], array($slug)));
        }
    }

    /*
     * The end of a cron run's turn: the turn moves to the task after the one it points at, only when that task ran in
     * this run, and not as a task that couldn't own the run because another run had claimed it (see takeTurn()). A run
     * that takes no turns takes the turn lock without waiting when a turn task ran (a contested run starting meanwhile
     * sees it held with no claims and tries again, see takeTurn()), and moves the turn the same way, so a task that's
     * only due in runs needing no reserve can't hold the turn from the others. A run that found the turn held never
     * moves it, and only lets go of any claims it took. The file is let go of before the locks, and any claims left
     * before the turn lock. If a claim can't be let go of, the turn lock is kept too, so no run can take the turn and
     * have that claim taken for its own (both go with the connection when the request ends).
     */
    public function finishTurn()
    {
        $turn = self::$turn;
        self::$turn = null;
        if ($turn === null) return;

        $handle = $turn['handle'] ?? null;
        if (empty($turn['turn_lock'])) {
            if (!empty($turn['locked_out'])) {
                $this->releaseTurnLocks($turn['claims'] ?? array());
                return;
            }
            // Without a time limit no run takes turns, so the file isn't touched (a command-line run as another user would
            // otherwise create it with permissions a web cron can't use)
            if ((int) ini_get('max_execution_time') <= 0
                || !array_intersect(self::TURN_TASKS, array_keys($turn['ran'] ?? array()))) return;
            try {
                if (!$this->getTurnLock('')) return;
            } catch (\Throwable $e) {
                return;
            }
            $handle = self::openTurnFile();
            if ($handle !== null) {
                $turn['stored'] = self::readTurnFile($handle);
                $turn['pointer'] = $turn['stored'] !== '' ? $turn['stored'] : static::randomTurn();
            }
        }

        // Without the file (see takeTurn()), there's no turn to move, only the locks to let go of
        if ($handle !== null) {
            $ran = !empty($turn['ran'][$turn['pointer']]) && !in_array($turn['pointer'], $turn['demoted'] ?? array(), true);
            $next = $ran ? self::nextTurn($turn['pointer']) : $turn['pointer'];
            // Written over the old turn before the rest is cut off, so a write that fails (a full disk, say) never
            // leaves the file empty
            if ($next !== $turn['stored'] && rewind($handle) && fwrite($handle, $next) === strlen($next)) {
                ftruncate($handle, strlen($next));
                fflush($handle);
            }
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        if (!$this->releaseTurnLocks($turn['claims'] ?? array())) $this->releaseTurnLocks(array(''));
    }

    /*
     * Takes one of the turn's database locks without waiting, and returns whether it got it: the turn lock itself for a
     * $part of '', or a turn task's claim for its slug (see takeTurn()). Like a task's lock, the database lets go of it
     * when the connection ends.
     */
    protected function getTurnLock($part)
    {
        $stmt = $this->deeb->cnxx->prepare("SELECT GET_LOCK(:lock_name, 0)");
        $stmt->bindValue('lock_name', $this->getTurnLockName($part), \PDO::PARAM_STR);
        $stmt->execute();
        $got = (string) $stmt->fetchColumn() === '1';
        $stmt->closeCursor();

        return $got;
    }

    // The database connection that holds one of the turn's locks now (see getTurnLock()), or null when it's free, found
    // without taking it
    protected function turnLockHolder($part)
    {
        $stmt = $this->deeb->cnxx->prepare("SELECT IS_USED_LOCK(:lock_name)");
        $stmt->bindValue('lock_name', $this->getTurnLockName($part), \PDO::PARAM_STR);
        $stmt->execute();
        $holder = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $holder === null || $holder === false ? null : (string) $holder;
    }

    /*
     * Lets go of these turn locks, in the order given, each on its own, so a failure on one still lets go of the rest.
     * Returns the ones that failed (each goes with the connection in the end).
     */
    protected function releaseTurnLocks(array $parts)
    {
        $failed = array();
        foreach ($parts as $part) {
            try {
                $stmt = $this->deeb->cnxx->prepare("SELECT RELEASE_LOCK(:lock_name)");
                $stmt->bindValue('lock_name', $this->getTurnLockName($part), \PDO::PARAM_STR);
                $stmt->execute();
                $stmt->closeCursor();
            } catch (\Throwable $e) {
                $failed[] = $part;
            }
        }
        return $failed;
    }

    // A turn lock's name, which includes a short hash of this database's name, as the task locks' names do
    protected function getTurnLockName($part)
    {
        return 'domainmod_turn_' . substr(md5(DB_NAME), 0, 12) . ($part === '' ? '' : '_' . $part);
    }

    // temp/scheduler-turn, opened and locked without waiting, or null when it can't be created, opened, or locked
    protected static function openTurnFile()
    {
        $path = DIR_TEMP . '/scheduler-turn';
        // Made with mode 0664 by the umask, as temp/restore.lock is (never a chmod() by name afterwards, and 'x' never
        // follows an existing name), so a cron user in the web server's group can share it
        if (!file_exists($path) && !is_link($path)) {
            $umask = umask(0002);
            $created = @fopen($path, 'x');
            umask($umask);
            if ($created !== false) fclose($created);
            clearstatcache();
        }
        if (!is_file($path)) return null;
        $handle = @fopen($path, 'c+');
        if ($handle === false) return null;
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    // Whose turn the file says is next, or '' when it's new, empty, or unreadable (the start is then random, see
    // randomTurn())
    protected static function readTurnFile($handle)
    {
        rewind($handle);
        $stored = trim((string) stream_get_contents($handle));
        return in_array($stored, self::TURN_TASKS, true) ? $stored : '';
    }

    public function isRunning($task_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            UPDATE scheduler
            SET is_running = '1'
            WHERE id = :task_id");
        $stmt->bindValue('task_id', $task_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    public function isFinished($task_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            UPDATE scheduler
            SET is_running = '0'
            WHERE id = :task_id");
        $stmt->bindValue('task_id', $task_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /*
     * Takes the task's database lock without waiting, and returns whether it got it. The database releases a named lock
     * by itself when the connection that holds it ends, so a run that crashes or is killed frees its task straight away.
     */
    public function getTaskLock($task_id)
    {
        $stmt = $this->deeb->cnxx->prepare("SELECT GET_LOCK(:lock_name, 0)");
        $stmt->bindValue('lock_name', $this->getTaskLockName($task_id), \PDO::PARAM_STR);
        $stmt->execute();

        return (string) $stmt->fetchColumn() === '1';
    }

    public function releaseTaskLock($task_id)
    {
        $stmt = $this->deeb->cnxx->prepare("SELECT RELEASE_LOCK(:lock_name)");
        $stmt->bindValue('lock_name', $this->getTaskLockName($task_id), \PDO::PARAM_STR);
        $stmt->execute();
    }

    /*
     * Whether a run holds the task's lock now. It only looks at the lock, never takes it, so a page asking (such as the
     * SSL Queue's processing notice) can't turn away a run starting at the same moment.
     */
    public function isTaskLocked($task_id)
    {
        $stmt = $this->deeb->cnxx->prepare("SELECT IS_USED_LOCK(:lock_name)");
        $stmt->bindValue('lock_name', $this->getTaskLockName($task_id), \PDO::PARAM_STR);
        $stmt->execute();
        $holder = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $holder !== null && $holder !== false;
    }

    /*
     * Named locks are shared by every database on the server, so the name includes a short hash of this database's name,
     * and two installations on one server don't block each other (it stays well under MySQL's 64-character limit).
     */
    protected function getTaskLockName($task_id)
    {
        return 'domainmod_task_' . substr(md5(DB_NAME), 0, 12) . '_' . (int) $task_id;
    }

    /*
     * Records the attempt of any task that isn't really running (its flag is set, but its lock is free), such as after a
     * crash, a time limit that cut the run off, or a lost connection (see recoverInterrupted()), and clears its flag.
     * Each task's lock is let go of however its recovery ends. A lock, recovery, or release that throws while the
     * database still answers is logged, and its task's id is returned, so the run leaves that task alone (see
     * TaskRunner). A lost connection is thrown.
     */
    public function clearStoppedTasks()
    {
        $failed = array();
        $result = $this->deeb->cnxx->query("
            SELECT id
            FROM scheduler
            WHERE is_running = '1'")->fetchAll();

        foreach ($result as $row) {

            $locked = false;

            try {

                $locked = $this->getTaskLock($row->id);
                if ($locked) $this->recoverInterrupted($row->id);

            } catch (\Throwable $e) {

                if (!$this->databaseAnswers()) throw $e;
                $this->logCronProblem('A stopped task\'s attempt could not be recorded (task ' . (int) $row->id . ')', $e);
                $failed[] = (int) $row->id;

            } finally {

                if ($locked) {
                    try {
                        $this->releaseTaskLock($row->id);
                    } catch (\Throwable $e) {
                        if (!$this->databaseAnswers()) throw $e;
                        $this->logCronProblem('A stopped task\'s lock could not be let go of (task ' . (int) $row->id . ')', $e);
                        if (!in_array((int) $row->id, $failed, true)) $failed[] = (int) $row->id;
                    }
                }

            }

        }

        return $failed;
    }

    // Whether the database still answers a query on this connection (SELECT 1), for telling a lost connection apart
    public function databaseAnswers()
    {
        try {
            $this->deeb->cnxx->query("SELECT 1")->fetchColumn();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /*
     * Whether the database has the task result columns (scheduler.last_result and the others, and settings.
     * cron_raise_paused_until and user_settings.expiration_email_day): it's at TASK_RESULTS_DB_VERSION or later, and no
     * upgrade is waiting, as canUseCronLastRun() checks. Until then, the tasks run, finish, and are shown as before.
     */
    public function hasTaskResults()
    {
        if ($this->task_results === null) {
            $db_version = $this->getDbVersion();
            $this->task_results = is_string($db_version) && $db_version !== '' && $db_version === SOFTWARE_VERSION
                && version_compare($db_version, self::TASK_RESULTS_DB_VERSION, '>=');
        }
        return $this->task_results;
    }

    /*
     * Marks a task as running before its work starts: its flag, and with the result columns, what kind of attempt it is
     * ($kind: 'scheduled', 'scheduled_raised', or 'run_now', see attemptKind()) and when it started, so an attempt that's
     * cut off is found later (see recoverInterrupted()). A daily task's first scheduled attempt for a time also saves
     * that time ($scheduled_for, see attemptSlot()), with its retries starting again from 0.
     */
    public function startAttempt($task_id, $kind, $scheduled_for = null)
    {
        if (!$this->hasTaskResults()) {
            $this->isRunning($task_id);
            return;
        }

        $stmt = $this->deeb->cnxx->prepare("
            UPDATE scheduler
            SET is_running = '1',
                attempt = :attempt,
                attempt_started = :attempt_started" . ($scheduled_for !== null ? ",
                scheduled_for = :scheduled_for,
                retries = '0'" : "") . "
            WHERE id = :task_id");
        $stmt->bindValue('attempt', (string) $kind, \PDO::PARAM_STR);
        $stmt->bindValue('attempt_started', $this->time->stamp(), \PDO::PARAM_STR);
        if ($scheduled_for !== null) $stmt->bindValue('scheduled_for', (string) $scheduled_for, \PDO::PARAM_STR);
        $stmt->bindValue('task_id', $task_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    // The kind of attempt a scheduled run makes: 'scheduled_raised' when it raised PHP's time limit, otherwise 'scheduled'
    public static function attemptKind()
    {
        return self::$raised ? 'scheduled_raised' : 'scheduled';
    }

    /*
     * The daily time a scheduled attempt belongs to, as array(the time (UTC), whether it's a retry of it, whether it's
     * the first attempt for it, so startAttempt() saves it). A retry (retries above 0) keeps the time its first attempt
     * saved, unless it only gets to run at or after the task's next time (cron missed a tick, say): it then runs as the
     * new time's first attempt, so recipients never get the old day's report and the new day's one in a row. Any other
     * attempt belongs to the latest time at or before now (see lastSlot()), not a next run that went stale while cron
     * wasn't running. A task that isn't daily, or a database without the result columns, has no time. $now is a Unix
     * timestamp.
     */
    public function attemptSlot($task, $now)
    {
        $unset = '1970-01-01 00:00:00';
        if (!$this->hasTaskResults() || $this->getDailyTime($task->expression ?? '') === null) return array($unset, false, false);

        $scheduled_for = (string) ($task->scheduled_for ?? $unset);
        if ((int) ($task->retries ?? 0) > 0 && !Time::isUnset($scheduled_for)) {
            $next_slot = strtotime($this->getNextRun($task->expression, $task->timezone, strtotime($scheduled_for . ' UTC')) . ' UTC');
            if ((int) $now < $next_slot) return array($scheduled_for, true, false);
        }

        return array($this->lastSlot($task->expression, $task->timezone, $now), false, true);
    }

    /*
     * The latest time a daily task was due at or before $now (a Unix timestamp), as a UTC timestamp, worked out with the
     * same daily time and clock change rules as getNextRun(), or 1970-01-01 00:00:00 for any other expression
     */
    public function lastSlot($expression, $timezone, $now)
    {
        $daily_time = $this->getDailyTime($expression);
        if ($daily_time === null) return '1970-01-01 00:00:00';

        list($hour, $minute) = $daily_time;
        $zone = $this->getZone($timezone);
        $now = (int) $now;
        $today = new \DateTimeImmutable((new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d'), new \DateTimeZone('UTC'));
        $last = null;

        foreach (array('-2 days', '-1 day', '+0 days', '+1 day') as $day) {

            $candidate = $this->resolveLocalTime($today->modify($day)->format('Y-m-d'), $hour, $minute, $zone);
            if ($candidate <= $now && ($last === null || $candidate > $last)) $last = $candidate;

        }

        return gmdate('Y-m-d H:i:s', $last);
    }

    /*
     * The day a daily slot (UTC, from lastSlot()) belongs to, in the task's time zone (Y-m-d), or '' for no slot: the
     * local date whose run time resolves to it. That's the slot's own local date, unless the clocks going forward moved
     * the run time past midnight (a 23:00 run on the night the clocks go forward at 23:00), when it's the day before, so
     * two slots never share a day.
     */
    public function slotDay($expression, $timezone, $slot)
    {
        if ($slot === null || $slot === '' || Time::isUnset($slot)) return '';
        $zone = $this->getZone($timezone);
        $timestamp = strtotime($slot . ' UTC');
        $local_date = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->format('Y-m-d');
        $daily_time = $this->getDailyTime($expression);
        if ($daily_time === null) return $local_date;

        list($hour, $minute) = $daily_time;
        $day_before = (new \DateTimeImmutable($local_date, new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
        foreach (array($local_date, $day_before) as $date) {
            if ($this->resolveLocalTime($date, $hour, $minute, $zone) === $timestamp) return $date;
        }
        return $local_date;
    }

    /*
     * Records an attempt that was cut off: one whose task's flag is still set while nothing holds its lock (the caller
     * holds it). It reads the row again itself, and acts only while the flag is still set, so no attempt is recorded
     * twice. A flag left from before the update, or by a restore (no attempt, or no start time), is only cleared.
     * Otherwise the attempt is recorded as 'interrupted', from when it started, with no duration, as a failure, and its
     * next run follows the backoff (see nextRunAfter()), worked out from now, except a Run Now attempt, which leaves the
     * schedule as it was. An attempt in a run that raised PHP's time limit also pauses the raise for RAISE_PAUSE_SECONDS
     * (see raiseCronTimeLimit()), in the same transaction, which is rolled back here if a write fails. Before the update
     * it only clears the flag, as before. Returns whether it recorded one.
     */
    public function recoverInterrupted($task_id)
    {
        $pdo = $this->deeb->cnxx;
        $unset = '1970-01-01 00:00:00';

        if (!$this->hasTaskResults()) {
            $stmt = $pdo->prepare("
                SELECT is_running
                FROM scheduler
                WHERE id = :task_id");
            $stmt->bindValue('task_id', $task_id, \PDO::PARAM_INT);
            $stmt->execute();
            $is_running = $stmt->fetchColumn();
            $stmt->closeCursor();
            if ((string) $is_running === '1') $this->isFinished($task_id);
            return false;
        }

        $stmt = $pdo->prepare("
            SELECT id, slug, expression, `timezone`, active, next_run, is_running, attempt, attempt_started, scheduled_for,
                retries, failures, failing_since, last_result, last_error, last_success
            FROM scheduler
            WHERE id = :task_id");
        $stmt->bindValue('task_id', $task_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        $stmt->closeCursor();

        if (!$row || (string) $row->is_running !== '1') return false;

        if ((string) $row->attempt === '' || Time::isUnset($row->attempt_started)) {
            $stmt = $pdo->prepare("
                UPDATE scheduler
                SET is_running = '0',
                    attempt = '',
                    attempt_started = '" . $unset . "'
                WHERE id = :task_id");
            $stmt->bindValue('task_id', $task_id, \PDO::PARAM_INT);
            $stmt->execute();
            return false;
        }

        $task = $this->taskFor($row->slug);
        $result = new TaskResult(TaskResult::INTERRUPTED);
        $result->error = array('code' => 'interrupted');
        $result->retry = $task !== null ? (bool) $task->retryAfterInterruption() : true;
        $now = strtotime($this->time->stamp() . ' UTC');
        $record = $this->nextRunAfter($result, $row, $now, (string) $row->attempt === 'run_now');
        $raised = (string) $row->attempt === 'scheduled_raised';

        if ($raised) $pdo->beginTransaction();
        try {

            $stmt = $pdo->prepare("
                UPDATE scheduler
                SET last_run = :last_run,
                    last_duration = '',
                    " . $this->recordSql() . ",
                    is_running = '0',
                    attempt = '',
                    attempt_started = '" . $unset . "'
                WHERE id = :task_id
                  AND is_running = '1'");
            $stmt->bindValue('last_run', (string) $row->attempt_started, \PDO::PARAM_STR);
            $this->bindRecord($stmt, $record);
            $stmt->bindValue('task_id', $task_id, \PDO::PARAM_INT);
            $stmt->execute();

            if ($raised) {
                $stmt = $pdo->prepare("
                    UPDATE settings
                    SET cron_raise_paused_until = :paused_until");
                $stmt->bindValue('paused_until', gmdate('Y-m-d H:i:s', $now + self::RAISE_PAUSE_SECONDS), \PDO::PARAM_STR);
                $stmt->execute();
                $pdo->commit();
            }

        } catch (\Throwable $e) {

            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;

        }

        return true;
    }

    // The result columns a record from nextRunAfter() sets, for an UPDATE (see bindRecord())
    protected function recordSql()
    {
        return "next_run = :next_run,
                    retries = :retries,
                    scheduled_for = :scheduled_for,
                    failures = :failures,
                    failing_since = :failing_since,
                    last_result = :last_result,
                    last_error = :last_error,
                    last_success = :last_success";
    }

    protected function bindRecord($stmt, array $record)
    {
        foreach (array('next_run', 'scheduled_for', 'failing_since', 'last_result', 'last_error', 'last_success') as $column) {
            $stmt->bindValue($column, (string) $record[$column], \PDO::PARAM_STR);
        }
        $stmt->bindValue('retries', (int) $record['retries'], \PDO::PARAM_INT);
        $stmt->bindValue('failures', (int) $record['failures'], \PDO::PARAM_INT);
    }

    /*
     * What a task's row records after an attempt ($result, on the row $task as it was read, at $now, a Unix timestamp):
     * the result columns and when it's next due, worked out from Greg's answers (2026-12-05) as array(next_run, retries,
     * scheduled_for, failures, failing_since, last_result, last_error, last_success).
     *
     * - Success or nothing: the next normal time (for a daily retry, the first time after the time it belongs to, so a
     *   time that fell due during the retries isn't skipped), with the failures and retries cleared.
     * - Success with recipients still pending (the expiry email, see ExpirationEmailTask): timed as a daily failure, but
     *   not counted as one, and while a failure is open, its result and error stay, with the pending count beside it.
     * - Busy: nothing moves, and while a failure is open, its result and error stay too.
     * - A failure (or an interrupted attempt): counted, and for a task that runs often, its next normal time until it
     *   has failed FREQUENT_FAILURES times in a row, then the first normal time at least BACKOFF_SECONDS later. A daily
     *   task is tried again RETRY_SECONDS later, up to DAILY_RETRIES times, never at or after its next time, unless the
     *   failure's retry is false, and then goes to its next time.
     * - Run Now ($run_now): a working one counts as the run, moving the next run from now and clearing any retry, and a
     *   failed one leaves the schedule as it was (Greg's choice, 2026-12-05).
     * A task turned off while it ran keeps its next run. A next run that can't be worked out (a restored row with an
     * expression that can't be read, say) is left as it was, with the retry cleared.
     */
    public function nextRunAfter(TaskResult $result, $task, $now, $run_now = false)
    {
        $now = (int) $now;
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $unset = '1970-01-01 00:00:00';
        $failures = (int) ($task->failures ?? 0);
        $record = array(
            'next_run' => (string) ($task->next_run ?? $unset),
            'retries' => (int) ($task->retries ?? 0),
            'scheduled_for' => (string) ($task->scheduled_for ?? $unset),
            'failures' => $failures,
            'failing_since' => (string) ($task->failing_since ?? $unset),
            'last_result' => (string) ($task->last_result ?? ''),
            'last_error' => (string) ($task->last_error ?? ''),
            'last_success' => (string) ($task->last_success ?? $unset));
        $open_error = ScheduledTask::decodeError($record['last_error']);
        unset($open_error['pending'], $open_error['pending_closed']);
        $expression = (string) ($task->expression ?? '');
        $timezone = (string) ($task->timezone ?? 'UTC');
        $active = (string) ($task->active ?? '0') === '1';
        $daily = $this->getDailyTime($expression) !== null;

        if ($result->isBusy()) {
            if ($failures === 0) {
                $record['last_result'] = TaskResult::BUSY;
                $record['last_error'] = '';
            }
            return $record;
        }

        try {

            $pending = $run_now ? 0 : (int) $result->pending;

            if ($result->isWorking() && !($pending > 0 && $daily && $active)) {

                if ($active) {
                    $retrying = !$run_now && $daily && $record['retries'] > 0 && !Time::isUnset($record['scheduled_for']);
                    // A next run that can't be worked out (an expression it can't read) is left as it was, and the
                    // working result still clears the failure
                    try {
                        $record['next_run'] = $this->getNextRun($expression, $timezone,
                            $retrying ? strtotime($record['scheduled_for'] . ' UTC') : $now);
                    } catch (\Throwable $e) {
                    }
                }
                $record['retries'] = 0;
                $record['scheduled_for'] = $unset;
                $record['failures'] = 0;
                $record['failing_since'] = $unset;
                $record['last_result'] = $result->status;
                $record['last_error'] = '';
                $record['last_success'] = $stamp;
                return $record;

            }

            if ($result->isWorking()) {

                // Recipients still pending: timed as a daily failure, but not counted as one
                $closed = $this->dailyRetry($record, true, $now, $expression, $timezone);
                if ($failures > 0) {
                    $record['last_error'] = ScheduledTask::encodeError($open_error, $pending, $closed);
                } else {
                    $record['last_result'] = TaskResult::SUCCESS;
                    $record['last_error'] = ScheduledTask::encodeError(array(), $pending, $closed);
                    $record['last_success'] = $stamp;
                }
                return $record;

            }

            // A failure, or an attempt that was cut off
            $record['failures'] = $failures + 1;
            if ($failures === 0) $record['failing_since'] = $stamp;
            $record['last_result'] = $result->status === TaskResult::INTERRUPTED ? TaskResult::INTERRUPTED : TaskResult::FAILED;
            $record['last_error'] = ScheduledTask::encodeError($result->error, $pending);
            if ($run_now || !$active) return $record;

            if (!$daily) {
                $from = $record['failures'] < self::FREQUENT_FAILURES ? $now : $now + self::BACKOFF_SECONDS - 1;
                $record['next_run'] = $this->getNextRun($expression, $timezone, $from);
                return $record;
            }

            $closed = $this->dailyRetry($record, $result->retry, $now, $expression, $timezone);
            if ($pending > 0) $record['last_error'] = ScheduledTask::encodeError($result->error, $pending, $closed);
            return $record;

        } catch (\Throwable $e) {

            // The next run can't be worked out, so it's left as it was
            $record['next_run'] = (string) ($task->next_run ?? $unset);
            $record['retries'] = 0;
            $record['scheduled_for'] = $unset;
            return $record;

        }
    }

    /*
     * A daily task's next attempt after one that didn't finish its work, set in $record: RETRY_SECONDS from $now while
     * $retry allows it, it has retries left for its time, and the retry would come before the task's next time, or
     * otherwise that next time (due at once if it has already passed), with the retry cleared. Returns whether the time
     * has closed (no retry is left for it).
     */
    protected function dailyRetry(array &$record, $retry, $now, $expression, $timezone)
    {
        $unset = '1970-01-01 00:00:00';
        $slot = Time::isUnset($record['scheduled_for']) ? $this->lastSlot($expression, $timezone, $now) : $record['scheduled_for'];
        $next_slot = strtotime($this->getNextRun($expression, $timezone, strtotime($slot . ' UTC')) . ' UTC');
        $retries = $record['retries'] + 1;

        if ($retry && $retries <= self::DAILY_RETRIES && $now + self::RETRY_SECONDS < $next_slot) {
            $record['next_run'] = gmdate('Y-m-d H:i:s', $now + self::RETRY_SECONDS);
            $record['retries'] = $retries;
            $record['scheduled_for'] = $slot;
            return false;
        }

        $record['next_run'] = gmdate('Y-m-d H:i:s', $next_slot);
        $record['retries'] = 0;
        $record['scheduled_for'] = $unset;
        return true;
    }

    /*
     * Raises PHP's time limit for a web run of cron.php with its key set (checked by cron.php), to RAISED_TIME_LIMIT
     * seconds where a lower one is set (see cronTimeLimit()), so the lookup tasks get more of their work done in each run
     * (Greg's answer, 2026-12-05). Such a run also carries on when the web cron service stops waiting for it
     * (ignore_user_abort()). A command-line run keeps its own limit, none by default, and a web run without a key keeps
     * the host's, since anyone who can reach cron.php can start one. While settings.cron_raise_paused_until is in the
     * future (a raised run was cut off mid-task, see recoverInterrupted()), the host's limit is kept, since a web server
     * that kills PHP sooner would otherwise cut every run off inside its first task. Returns whether it raised it.
     */
    public function raiseCronTimeLimit()
    {
        self::$raised = false;
        if (!$this->isKeyedWebRun()) return false;
        $this->ignoreUserAbort();
        if ($this->raisePaused()) return false;

        $limit = self::cronTimeLimit($this->currentTimeLimit());
        if ($limit === null || !$this->setTimeLimit($limit)) return false;

        return self::$raised = true;
    }

    // The raised time limit for a current limit (ini_get('max_execution_time')), or null when it's kept: none (0), or
    // RAISED_TIME_LIMIT or more already
    public static function cronTimeLimit($current)
    {
        $current = (int) $current;
        return ($current > 0 && $current < self::RAISED_TIME_LIMIT) ? self::RAISED_TIME_LIMIT : null;
    }

    // Whether a raised run's interruption has paused the raise until a time that hasn't come yet
    public function raisePaused()
    {
        $paused_until = $this->deeb->cnxx->query("
            SELECT cron_raise_paused_until
            FROM settings")->fetchColumn();
        if ($paused_until === false || $paused_until === null || Time::isUnset($paused_until)) return false;

        return strtotime($paused_until . ' UTC') > strtotime($this->time->stamp() . ' UTC');
    }

    // When the raise is paused until (UTC), for the Task Scheduler page, or null when it isn't (or can't be read)
    public function raisePausedUntil()
    {
        try {
            if (!$this->hasTaskResults() || !$this->raisePaused()) return null;
            return (string) $this->deeb->cnxx->query("
                SELECT cron_raise_paused_until
                FROM settings")->fetchColumn();
        } catch (\Throwable $e) {
            return null;
        }
    }

    // A web request to cron.php with its key set (cron.php has already checked the key it was sent)
    protected function isKeyedWebRun()
    {
        return PHP_SAPI !== 'cli' && defined('CRON_KEY') && CRON_KEY !== '';
    }

    protected function ignoreUserAbort()
    {
        // A host can disable it, and PHP 8 then throws when it's called
        if (function_exists('ignore_user_abort')) ignore_user_abort(true);
    }

    protected function currentTimeLimit()
    {
        return ini_get('max_execution_time');
    }

    protected function setTimeLimit($limit)
    {
        return function_exists('set_time_limit') && set_time_limit((int) $limit);
    }

    /*
     * The next time a task is due, worked out from now in the task's time zone, as a UTC timestamp. A daily task (a fixed
     * minute and hour) is worked out with PHP's own dates rather than the cron library, which can skip a whole day or
     * return a repeated time twice when the clocks change. It runs once every day: just after the change when its time
     * doesn't exist that day, and at the first occurrence when its time happens twice. $now (a Unix timestamp) is for
     * testing.
     */
    public function getNextRun($expression, $timezone = 'UTC', $now = null)
    {
        $zone = $this->getZone($timezone);
        $daily_time = $this->getDailyTime($expression);

        if ($daily_time === null) {

            $cron = new \Cron\CronExpression($expression);
            $current_time = ($now === null) ? 'now' : (new \DateTimeImmutable('@' . (int) $now))->setTimezone($zone);
            return $cron->getNextRunDate($current_time, 0, false, $zone->getName())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        }

        list($hour, $minute) = $daily_time;
        $now = ($now === null) ? time() : (int) $now;
        // Today's date in the task's zone, then the days around it as plain calendar dates (worked out in UTC, so a clock
        // change can't move them).
        $today = new \DateTimeImmutable((new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d'), new \DateTimeZone('UTC'));
        $next = null;

        // Yesterday's time too, since a time just before midnight can be moved forward into today by a clock change.
        foreach (array('-1 day', '+0 days', '+1 day') as $day) {

            $candidate = $this->resolveLocalTime($today->modify($day)->format('Y-m-d'), $hour, $minute, $zone);
            if ($candidate > $now && ($next === null || $candidate < $next)) $next = $candidate;

        }

        return gmdate('Y-m-d H:i:s', $next);
    }

    // The hour and minute of a daily task's expression (such as '0 7 * * *'), or null for any other expression.
    public function getDailyTime($expression)
    {
        if (!preg_match('/^(\d{1,2}) (\d{1,2}) \* \* \*$/', trim((string) $expression), $matches)) return null;
        if ((int) $matches[1] > 59 || (int) $matches[2] > 23) return null;

        return array((int) $matches[2], (int) $matches[1]);
    }

    /*
     * A daily task's run time as the clock shows it in another time zone (array(hour, minute)), at its next run, or null
     * for any other expression. The run time menu saves in the user's zone, so it shows the task's time in that zone.
     * $now (a Unix timestamp) is for testing.
     */
    public function getDailyTimeIn($expression, $task_timezone, $user_timezone, $now = null)
    {
        $daily_time = $this->getDailyTime($expression);
        if ($daily_time === null) return null;

        $task_zone = $this->getZone($task_timezone);
        $user_zone = $this->getZone($user_timezone);
        if ($task_zone->getName() === $user_zone->getName()) return $daily_time;

        $next_run = new \DateTimeImmutable($this->getNextRun($expression, $task_zone->getName(), $now), new \DateTimeZone('UTC'));
        $local_time = $next_run->setTimezone($user_zone);

        return array((int) $local_time->format('G'), (int) $local_time->format('i'));
    }

    /*
     * Whether a chosen hour is the time the run time menu showed (see getDailyTimeIn()), so saving it changes nothing.
     * update.php then keeps the task as it is, since saving the same time again in another zone can skip a run (when
     * the clocks go back, the hour shown can be the second of two with the same name, and a saved time runs at the first).
     */
    public function isShownHour($expression, $task_timezone, $user_timezone, $hour, $now = null)
    {
        return $this->getDailyTimeIn($expression, $task_timezone, $user_timezone, $now) === array((int) $hour, 0);
    }

    // Whether a time zone can be used, including older names such as Canada/Pacific (see Time::zone()).
    public function isValidZone($timezone)
    {
        return Time::isKnownZone($timezone);
    }

    // The time zone (an older name becomes the zone it points to), or UTC if it isn't one.
    public function getZone($timezone)
    {
        if (Time::isKnownZone($timezone)) {

            return Time::zone($timezone);

        } else {

            $log = new Log('class.scheduler');
            $log_message = 'Invalid time zone for a scheduled task, so UTC was used';
            $log_extra = array('Time Zone' => (string) $timezone);
            $log->warning($log_message, $log_extra);

            return new \DateTimeZone('UTC');

        }
    }

    /*
     * A local date and time in a zone, as a Unix timestamp. PHP moves a time that doesn't exist (the clocks went forward)
     * forward by the size of the gap. For a time that happens twice (the clocks went back), PHP doesn't always pick the
     * same occurrence, so if the same local time also existed at an earlier offset, the earlier moment is used.
     */
    protected function resolveLocalTime($date, $hour, $minute, $zone)
    {
        $local = new \DateTimeImmutable(sprintf('%s %02d:%02d:00', $date, $hour, $minute), $zone);
        $timestamp = $local->getTimestamp();
        $wall_time = $local->format('Y-m-d H:i');

        // Up to and including a change at exactly this moment (PHP can return the moment of the change itself).
        $transitions = $zone->getTransitions($timestamp - 86400, $timestamp + 1);
        if (!is_array($transitions)) return $timestamp;

        for ($i = 1; $i < count($transitions); $i++) {

            $shift = $transitions[$i - 1]['offset'] - $transitions[$i]['offset'];
            if ($shift <= 0) continue;

            $earlier = $timestamp - $shift;
            $earlier_time = (new \DateTimeImmutable('@' . $earlier))->setTimezone($zone);

            if ($earlier_time->format('Y-m-d H:i') === $wall_time) return $earlier;

        }

        return $timestamp;
    }

    /*
     * Records a finished task: when it ran, how long it took, how it went ($result, a success when it's left out), and
     * when it's next due, worked out now that it has finished, from the task's current settings (so a task that ran past
     * its next time isn't due again immediately, and a task disabled while it ran stays disabled), then clears its
     * running flag and attempt, in one UPDATE (see nextRunAfter()). The one exception is a daily task's working retry,
     * whose next time is worked out from the time the retries belong to, so a next time that passed while it ran is due
     * at once rather than skipped. A busy result (the task couldn't start its work)
     * leaves its last run, how long it took, and its next run as they were, so it stays due. $run_now is for Run Now.
     *
     * Before the database update that adds the result columns (see hasTaskResults()), it writes only what it always
     * wrote: the next run is moved from the finish time for every result except a busy one and one TaskRunner made from
     * an exception, which only clear the running flag, so the task stays due as before.
     */
    public function finishTask($task_id, $started, $result = null, $run_now = false)
    {
        $result = $result instanceof TaskResult ? $result : TaskResult::success();

        if (!$this->hasTaskResults()) {

            if ($result->isBusy() || $result->caught) {
                $this->isFinished($task_id);
                return;
            }

            $task = $this->getTask($task_id);
            if ($task && $task->active == '1') {
                $next_run = $this->getNextRun($task->expression, $task->timezone);
            } else {
                $next_run = $task ? $task->next_run : '1970-01-01 00:00:00';
            }
            $this->updateTime($task_id, $started, $next_run);
            $this->isFinished($task_id);
            return;

        }

        $task = $this->getTask($task_id);
        if (!$task) {
            $this->isFinished($task_id);
            return;
        }

        $current_time = $this->time->stamp();
        $record = $this->nextRunAfter($result, $task, strtotime($current_time . ' UTC'), $run_now);
        $ran = !$result->isBusy();

        $stmt = $this->deeb->cnxx->prepare("
            UPDATE scheduler
            SET " . ($ran ? "last_run = :last_run,
                last_duration = :last_duration,
                " : "") . $this->recordSql() . ",
                is_running = '0',
                attempt = '',
                attempt_started = '1970-01-01 00:00:00'
            WHERE id = :task_id");
        if ($ran) {
            $stmt->bindValue('last_run', $current_time, \PDO::PARAM_STR);
            $stmt->bindValue('last_duration', $this->getTimeDifference($started, $current_time), \PDO::PARAM_STR);
        }
        $this->bindRecord($stmt, $record);
        $stmt->bindValue('task_id', $task_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    public function updateTime($task_id, $timestamp, $next_run)
    {
        $current_time = $this->time->stamp();
        $duration = $this->getTimeDifference($timestamp, $current_time);

        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            UPDATE scheduler
            SET last_run = :last_run,
                last_duration = :last_duration,
                next_run = :next_run
            WHERE id = :task_id");
        $stmt->bindValue('last_run', $current_time, \PDO::PARAM_STR);
        $stmt->bindValue('last_duration', $duration, \PDO::PARAM_STR);
        $stmt->bindValue('next_run', $next_run, \PDO::PARAM_STR);
        $stmt->bindValue('task_id', $task_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    public function getTimeDifference($start_time, $end_time)
    {
        $difference = (strtotime($end_time) - strtotime($start_time));
        $minutes = intval($difference / 60);
        $seconds = $difference - ($minutes * 60);
        if ($minutes != '0') {
            $result = " (<em>" . $minutes . "m " . $seconds . "s</em>)";
        } else {
            $result = " (<em>" . $seconds . "s</em>)";
        }
        return $result;
    }

    /*
     * Whether the scheduled task (cron.php) is set up and running, for the Dashboard's Getting Started checklist: true
     * only when cron.php itself has run recently (see healthState()), so a Run Now on the Task Scheduler page doesn't
     * count. An install whose tasks are all disabled leaves the step unticked, since the step is about setting it up.
     */
    public function hasRunRecently()
    {
        return $this->healthState() === 'ok';
    }

    /*
     * Records a run of cron.php (once per run, whether or not a task is due), so the Task Scheduler's health can be
     * checked (see healthState()). Run Now doesn't call it. A failed write never stops the tasks: it's logged instead.
     */
    public function recordCronRun()
    {
        try {

            if (!$this->canUseCronLastRun()) return;

            $stmt = $this->deeb->cnxx->prepare("
                UPDATE settings
                SET cron_last_run = :cron_last_run");
            $stmt->bindValue('cron_last_run', $this->time->stamp(), \PDO::PARAM_STR);
            $stmt->execute();

        } catch (\Throwable $e) {

            $this->logCronProblem('The run of cron.php could not be recorded', $e);

        }
    }

    /*
     * When cron.php last ran (UTC, 1970-01-01 if it never has), or null when it can't be read: before the database update
     * that adds the column (see canUseCronLastRun()), or when the read fails. Nothing else reads the column.
     */
    public function getCronLastRun()
    {
        try {

            if (!$this->canUseCronLastRun()) return null;

            $last_run = $this->deeb->cnxx->query("
                SELECT cron_last_run
                FROM settings")->fetchColumn();

            return ($last_run === false || $last_run === null) ? null : (string) $last_run;

        } catch (\Throwable $e) {

            $this->logCronProblem('The last run of cron.php could not be read', $e);
            return null;

        }
    }

    /*
     * The Task Scheduler's health, for the warnings on the Dashboard and the Task Scheduler page: 'ok', 'never' (cron.php
     * has never run), 'stale' (it hasn't run for more than CRON_STALE_SECONDS), or 'off' (no task is active, a demo
     * install, the database upgrade is waiting, or the time couldn't be read), when there's nothing to warn about.
     */
    public function healthState()
    {
        return $this->healthDetails()[0];
    }

    // The health state and cron.php's last run (UTC), read once for both
    protected function healthDetails()
    {
        if (defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true) return array('off', null);

        $last_run = $this->getCronLastRun();
        if ($last_run === null) return array('off', null);

        try {

            $any_active = (int) $this->deeb->cnxx->query("
                SELECT COUNT(*)
                FROM scheduler
                WHERE active = '1'")->fetchColumn() > 0;

        } catch (\Throwable $e) {

            $this->logCronProblem('The Task Scheduler\'s tasks could not be read', $e);
            return array('off', null);

        }

        return array(self::cronHealth($last_run, strtotime($this->time->stamp() . ' UTC'), $any_active), $last_run);
    }

    /*
     * The health state from cron.php's last run ($last_run, UTC), the time now ($now, a Unix timestamp), and whether any
     * task is active. A run exactly CRON_STALE_SECONDS ago still counts as ok.
     */
    public static function cronHealth($last_run, $now, $any_active)
    {
        if (!$any_active || $last_run === null) return 'off';
        if (Time::isUnset($last_run)) return 'never';

        $last_run_time = strtotime($last_run . ' UTC');
        if ($last_run_time === false) return 'never';

        return ($now - $last_run_time > self::CRON_STALE_SECONDS) ? 'stale' : 'ok';
    }

    /*
     * The warning for administrators when cron.php isn't running, as a slim alert, or '' when there's nothing to show.
     * $page is 'dashboard' or 'scheduler'. On the Dashboard, a never-run Task Scheduler is left to the Getting Started
     * checklist while it's showing ($getting_started), since its own step says the same. On the Task Scheduler page,
     * where it's set up, a never-run one gets an info alert rather than a warning.
     */
    public function healthAlert($page, $getting_started = false)
    {
        if (($_SESSION['s_is_admin'] ?? 0) !== 1) return '';

        list($state, $last_run) = $this->healthDetails();
        $system = new System();
        $guide_link = '<a target="_blank" href="https://domainmod.org/docs/userguide/getting-started/#cron-job">';

        if ($state === 'stale') {

            // A headline, what it means, the links to fix it, and the cron details behind More (System::showProblem()).
            // The date and time stay in order on right-to-left pages (isolated with Unicode marks, since the headline is
            // plain text).
            $headline = sprintf(_("The Task Scheduler hasn't run since %s"),
                "\u{2066}" . $this->time->toUserTimezone($last_run, 'Y-m-d H:i') . "\u{2069}");
            $summary = _("Expiry emails aren't being sent, and the Import Queue isn't being processed.");
            // The same details on both pages: the Dashboard links to the Task Scheduler, which has Disable All
            $details = _("Check that the cron job for cron.php is still running every 10 minutes, and that its address includes the key if you've given cron.php one.")
                . ' ' . _('To stop using the Task Scheduler, disable all of its tasks.');
            $links = array(array('https://domainmod.org/docs/userguide/getting-started/#cron-job', _('How to set up cron'), true));

            // On the Dashboard, the close button also hides it until sign-out (js/message-dismiss-save.js saves the
            // last run it showed). The Task Scheduler page, where it's fixed, always shows it.
            $dismiss = '';
            if ($page === 'dashboard') {

                if (self::warningDismissed($_SESSION[self::WARNING_DISMISSED] ?? null, $last_run)) return '';

                // The Task Scheduler first, where it's fixed, then the User Guide's cron setup (Greg's choice, 2026-11-28)
                array_unshift($links, array(WEB_ROOT . '/admin/scheduler/', _('Task Scheduler'), false));
                $dismiss = ' data-domainmod-dismiss-url="' . htmlspecialchars(WEB_ROOT . '/admin/scheduler/dismiss-warning.php', ENT_QUOTES, 'UTF-8')
                    . '" data-domainmod-dismiss-value="' . htmlspecialchars($last_run, ENT_QUOTES, 'UTF-8')
                    . '" data-csrf-token="' . htmlspecialchars((new Csrf())->getToken(), ENT_QUOTES, 'UTF-8') . '"';

            }

            return $system->showProblem($headline, $summary, $links, $details, $dismiss);

        } elseif ($state === 'never' && !($page === 'dashboard' && $getting_started)) {

            $message = sprintf(_("The Task Scheduler hasn't run yet. Set up a cron job that runs cron.php every 10 minutes, so %s can send expiry emails and work through the Domain Queue. See the %sUser Guide%s for how to set it up."),
                SOFTWARE_TITLE, $guide_link, '</a>');

            return ($page === 'scheduler') ? $system->showMessageInfo($message) : $system->showMaintenanceTable($message);

        }

        return '';
    }

    /*
     * The Dashboard's warning about scheduled tasks that keep failing (from 5.01.0, see hasTaskResults()), for
     * administrators ($is_admin: the request's live role, System::authFlags()['admin'] === 1, so one demoted since signing
     * in doesn't see task names). It names every active task that has failed (or been cut off) 3 times or more in a row,
     * and the expiry email from its first failure, since a missed expiry email matters at once, with links to the Task
     * Scheduler, where each task's error is shown, and the User Guide. Its close button hides it until sign-out (see
     * admin/scheduler/dismiss-warning.php), for the same tasks and the same streaks (failureFingerprint()), so a new task
     * failing, or a new streak, shows it again. Read-only administrators see it and can close it, as with the stale
     * warning.
     */
    public function failureAlert($is_admin)
    {
        if (!$is_admin) return '';

        try {
            $rows = $this->failingTasks();
        } catch (\Throwable $e) {
            return '';
        }
        if (!$rows) return '';

        $fingerprint = self::failureFingerprint($rows);
        if (($_SESSION[self::FAILURE_WARNING_DISMISSED] ?? null) === $fingerprint) return '';

        $repeating = array();
        $email_failed = '';
        foreach ($rows as $row) {
            $name = self::taskText((string) $row->slug, 'name', $row->name);
            if ((int) $row->failures >= self::ALERT_FAILURES) {
                $repeating[] = $name;
            } else {
                $email_failed = $name;
            }
        }

        // The tasks that keep failing in the headline (the count isn't shown, so there's one sentence for one task and
        // one for more), and the expiry email's first failures in a sentence of their own
        $summary = array();
        if ($repeating) {
            // TRANSLATORS: %s is the name of a scheduled task, such as Send Expiration Email.
            $headline = count($repeating) === 1 ? sprintf(_('A scheduled task keeps failing: %s'), $repeating[0])
                // TRANSLATORS: %s is a list of scheduled tasks' names, such as "Send Expiration Email and Refresh Domains".
                : sprintf(_('Some scheduled tasks keep failing: %s'), AtRiskSummary::joinList($repeating));
            // TRANSLATORS: %s is the name of a scheduled task, such as Send Expiration Email.
            if ($email_failed !== '') $summary[] = sprintf(_('The %s task failed.'), $email_failed);
        } else {
            $headline = sprintf(_('The %s task failed.'), $email_failed);
        }
        $summary[] = _("The Task Scheduler page shows each task's error.");

        $links = array(array(WEB_ROOT . '/admin/scheduler/', _('Task Scheduler'), false),
            array('https://domainmod.org/docs/userguide/administration/#task-scheduler', _('User Guide'), true));
        $dismiss = ' data-domainmod-dismiss-url="' . htmlspecialchars(WEB_ROOT . '/admin/scheduler/dismiss-warning.php', ENT_QUOTES, 'UTF-8')
            . '" data-domainmod-dismiss-kind="failures" data-domainmod-dismiss-value="' . $fingerprint
            . '" data-csrf-token="' . htmlspecialchars((new Csrf())->getToken(), ENT_QUOTES, 'UTF-8') . '"';

        return $this->system()->showProblem($headline, implode(' ', $summary), $links, '', $dismiss);
    }

    // The System object the warning is drawn with (its own method, so the tests can use one with no database)
    protected function system()
    {
        return new System();
    }

    // The tasks the Dashboard's failure warning names (see failureAlert()), in the Task Scheduler's order, or none before
    // the update
    public function failingTasks()
    {
        if (!$this->hasTaskResults()) return array();

        $stmt = $this->deeb->cnxx->prepare("
            SELECT slug, `name`, failures, failing_since
            FROM scheduler
            WHERE active = '1'
              AND (failures >= :alert_failures
                   OR (slug = 'expiration-email' AND failures >= 1))
            ORDER BY sort_order ASC, id ASC");
        $stmt->bindValue('alert_failures', self::ALERT_FAILURES, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        $stmt->closeCursor();
        return $rows ? $rows : array();
    }

    // The failure warning's dismissal value: a SHA-256 hash (64 hex characters) of each named task's slug and when its
    // streak started, sorted, so it changes when another task joins or a new streak starts
    public static function failureFingerprint(array $rows)
    {
        $parts = array();
        foreach ($rows as $row) $parts[] = (string) $row->slug . '|' . (string) $row->failing_since;
        sort($parts, SORT_STRING);
        return hash('sha256', implode("\n", $parts));
    }

    // The current failure warning's fingerprint, or '' when it isn't shown (for its dismissal, see dismiss-warning.php)
    public function currentFailureFingerprint()
    {
        $rows = $this->failingTasks();
        return $rows ? self::failureFingerprint($rows) : '';
    }

    // Whether the session's dismissal ($dismissed) is for this last run, so the warning about it stays hidden
    public static function warningDismissed($dismissed, $last_run)
    {
        return is_string($dismissed) && is_string($last_run) && $last_run !== '' && $dismissed === $last_run;
    }

    // Whether a value is a real date and time as settings.cron_last_run stores it (Y-m-d H:i:s), for the dismissal to
    // keep, checked as CustomField checks a time stamp
    public static function isRunTime($value)
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})\z/', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) && (int) $parts[4] < 24 && (int) $parts[5] < 60
            && (int) $parts[6] < 60;
    }

    /*
     * Whether a database at this version has settings.cron_last_run. New code can arrive before the database update that
     * adds the column (and, before the version bump, SOFTWARE_VERSION is still the older version too), so the column is
     * used only once the database itself is at that version or later.
     */
    public static function hasCronLastRun($db_version)
    {
        return is_string($db_version) && $db_version !== ''
            && version_compare($db_version, self::CRON_LAST_RUN_DB_VERSION, '>=');
    }

    // Whether the column can be read and written now: the database has it, and no database upgrade is waiting
    protected function canUseCronLastRun()
    {
        $db_version = $this->getDbVersion();
        return $db_version === SOFTWARE_VERSION && self::hasCronLastRun($db_version);
    }

    // The database's version, so the columns aren't used before the update that adds them (as System::getDbVersion()
    // reads it, on this Scheduler's connection)
    protected function getDbVersion()
    {
        return $this->deeb->cnxx->query("
            SELECT db_version
            FROM settings")->fetchColumn();
    }

    /*
     * Logs a problem with the Task Scheduler's health record or its tasks. Logging writes to the same database, which may
     * be what failed, so a failed log write goes to PHP's own error log instead, and nothing here can stop a page or
     * cron.php. Only the exception's class and database error number are logged, never its message, which can hold a
     * value from the query or a registrar address with its key (see ScheduledTask::exceptionSummary()).
     */
    protected function logCronProblem($message, $e)
    {
        try {

            $this->getLog()->error($message, array('Error' => ScheduledTask::exceptionSummary($e)));

        } catch (\Throwable $log_e) {

            $this->fallbackLog('DomainMOD: ' . $message . ': ' . ScheduledTask::exceptionSummary($e));

        }
    }

    protected function getLog()
    {
        return new Log('class.scheduler');
    }

    protected function fallbackLog($message)
    {
        error_log($message);
    }

    // The result columns a task's row is read with once the database has them (see hasTaskResults())
    const RESULT_COLUMNS = 'last_result, last_error, failures, failing_since, last_success, scheduled_for, retries, attempt, attempt_started';

    public function getTask($task_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT id, `name`, description, `interval`, expression, `timezone`, last_run, last_duration, next_run, active, slug"
                . ($this->hasTaskResults() ? ", " . self::RESULT_COLUMNS : "") . "
            FROM scheduler
            WHERE id = :task_id
            ORDER BY sort_order ASC");
        $stmt->bindValue('task_id', $task_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        return $result;
    }

    /*
     * Disables every active task, for Disable All on the Task Scheduler page, or enables every inactive one, for Enable
     * All, which includes the tasks that are off on a new install. Each task is changed as Disable or Enable changes it
     * (update.php), once its lock is taken without waiting, so a running task is left as it is, and it can't overwrite
     * the change when it finishes (see finishTask()). Returns how many tasks were changed and how many were running,
     * and for Enable All, whether it turned on Find Missing SSL Certificates (ssl_find_enabled, see
     * SslFind::timeLimitWarning()).
     * Each task's change is its own Change History action (administrators only), captured and compared inside the
     * task's lock and its own transaction, named for the page's button (Enable All or Disable All), by $user_id (the
     * signed-in user when it's null).
     */
    public function disableAll($user_id = null)
    {
        return $this->changeAll(false, $user_id);
    }

    public function enableAll($user_id = null)
    {
        return $this->changeAll(true, $user_id);
    }

    protected function changeAll($enable, $user_id = null)
    {
        $user_id = (int) ($user_id ?? ($_SESSION['s_user_id'] ?? 0));
        $pdo = $this->deeb->cnxx;
        $ids = $pdo->query("
            SELECT id
            FROM scheduler
            WHERE active = '" . ($enable ? '0' : '1') . "'
            ORDER BY sort_order ASC")->fetchAll(\PDO::FETCH_COLUMN);

        $changed = 0;
        $running = 0;
        $skipped = 0;
        $ssl_find_enabled = false;

        foreach ($ids as $task_id) {

            $task_id = (int) $task_id;

            if (!$this->getTaskLock($task_id)) {
                $running++;
                continue;
            }

            try {

                // An abandoned attempt is recorded before the change, so the change wins (see recoverInterrupted())
                $results = $this->hasTaskResults();
                if ($results) $this->recoverInterrupted($task_id);

                if ($enable) {

                    $task = $this->getTask($task_id);
                    if (!$task) continue;

                    // Find Missing SSL Certificates is left off until it can run (see SslFind::isReady())
                    if (($task->slug ?? '') === 'ssl-find' && !SslFind::isReady($pdo)) {
                        $skipped++;
                        continue;
                    }

                    // A fresh schedule, so a retry can't carry an old day into it
                    $stmt = $pdo->prepare("
                        UPDATE scheduler
                        SET active = '1',
                            next_run = :next_run" . ($results ? ",
                            retries = '0',
                            scheduled_for = '1970-01-01 00:00:00'" : "") . "
                        WHERE id = :id
                          AND active = '0'");
                    $stmt->bindValue('next_run', $this->getNextRun($task->expression, $task->timezone), \PDO::PARAM_STR);

                } else {

                    $stmt = $pdo->prepare("
                        UPDATE scheduler
                        SET active = '0',
                            next_run = '1970-01-01 00:00:00'
                        WHERE id = :id
                          AND active = '1'");

                }

                // A task another admin turned on or off since it was read is left as it is, and out of the count
                $pdo->beginTransaction();
                try {
                    $history_op = (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_ADMIN, $user_id,
                        $enable ? 'task_enable_all' : 'task_disable_all');
                    $history_before = $history_op->capture('task', array($task_id), array('active'));
                    $stmt->bindValue('id', $task_id, \PDO::PARAM_INT);
                    $stmt->execute();
                    if ($stmt->rowCount() > 0) {
                        $changed++;
                        if ($enable && ($task->slug ?? '') === 'ssl-find') $ssl_find_enabled = true;
                    }
                    $history_op->compare($history_before);
                    $history_op->finish();
                    $pdo->commit();
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }

            } finally {

                $this->releaseTaskLock($task_id);

            }

        }

        $counts = array('changed' => $changed, 'running' => $running, 'skipped' => $skipped);
        if ($enable) $counts['ssl_find_enabled'] = $ssl_find_enabled;
        return $counts;
    }

    /*
     * Disable All's or Enable All's result as one message: its type ('success', or 'warning' when a running task was
     * left as it was) and its text, from the counts disableAll() or enableAll() returns.
     */
    public static function changeAllMessage($enable, $changed, $running, $skipped = 0)
    {
        // Enable All leaves Find Missing SSL Certificates off while it can't run, and says why (see SslFind::isReady())
        if ($enable && $skipped > 0) {
            // "All tasks" would be wrong with one left off, so it's "the other tasks" then
            if ($running === 0) {
                $text = $changed > 0 ? _('The other tasks are now enabled.') : _('The other tasks were already enabled.');
            } else {
                list($type, $text) = self::changeAllMessage($enable, $changed, $running);
            }
            $left = _("Find Missing SSL Certificates was left disabled, since it can't run yet.") . ' '
                . html_entity_decode(strip_tags(SslFind::notReadyReason()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return array('warning', $text . ' ' . trim($left));
        }

        if ($running === 0) {
            if ($enable) {
                return array('success', $changed > 0 ? _('All tasks are now enabled.') : _('All tasks were already enabled.'));
            }
            return array('success', $changed > 0 ? _('All tasks are now disabled.') : _('All tasks were already disabled.'));
        }

        if ($enable) {
            // Enable All gives way to Disable All once a task is on, so a task left off is enabled from its own card
            $running_text = sprintf(ngettext('%s task is running and was left disabled, so enable it once it finishes.',
                '%s tasks are running and were left disabled, so enable them once they finish.', $running), number_format($running));
            $changed_text = sprintf(ngettext('%s task was enabled.', '%s tasks were enabled.', $changed), number_format($changed));
        } else {
            $running_text = sprintf(ngettext('%s task is running and was left enabled, so try again once it finishes.',
                '%s tasks are running and were left enabled, so try again once they finish.', $running), number_format($running));
            $changed_text = sprintf(ngettext('%s task was disabled.', '%s tasks were disabled.', $changed), number_format($changed));
        }

        return array('warning', $changed === 0 ? $running_text : $changed_text . ' ' . $running_text);
    }

    /*
     * Disable All or Enable All, as a page action that asks first, in the same spot: Disable All while any task is
     * active, for anyone who doesn't use the Task Scheduler, and Enable All once every task is off. Neither is shown on
     * the public demo, where one click would change every task for every visitor. Layout leaves them out for read-only
     * users, and update.php turns them away too. $tasks are the page's task rows.
     */
    public function addChangeAllAction(Layout $layout, array $tasks)
    {
        if (defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true) return;
        if (!$tasks) return;

        $any_active = false;
        $refresh_off = false;
        foreach ($tasks as $task) {
            if ($task->active == '1') $any_active = true;
            if (($task->slug ?? '') === 'domain-refresh' && $task->active != '1') $refresh_off = true;
        }

        if ($any_active) {

            $layout->addPageAction(_('Disable All'), 'update.php', 'bi-toggle-on',
                array('confirm' => array('message' => _("Disable every task? They won't run on their schedule until you enable them again, but Run Now still runs them.")),
                    'fields' => array('a' => 'da')));

        } else {

            // Refresh Domains is the one task that's off on a new install, and once it's on it looks domains up with
            // outside services, so the question names it while it's off
            $message = $refresh_off
                ? _('Enable every task? This includes Refresh Domains, which looks up your domains with registrar APIs, RDAP and WHOIS servers, and DNS resolvers.')
                : _('Enable every task? Each one will run on its schedule again.');
            $layout->addPageAction(_('Enable All'), 'update.php', 'bi-toggle-off',
                array('confirm' => array('message' => $message), 'fields' => array('a' => 'ea')));

        }
    }

    /*
     * A task's name or description ($field is 'name' or 'description') in the viewer's language, found by its slug. The
     * stored name and description are in English (or the installer's language), so they're only shown for a task this
     * list doesn't know, as plain text. They stay in the database as they are.
     */
    public static function taskText($slug, $field, $stored)
    {
        // Each task's own translated name and description (see ScheduledTask)
        $task = ScheduledTasks::forSlug($slug);
        if ($task !== null && $field === 'name') return $task->name();
        if ($task !== null && $field === 'description') return $task->description();

        // The stored description can hold line breaks and emphasis, which become plain text here
        $text = preg_replace('/<br\s*\/?>/i', ' ', (string) $stored);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    // How often a task runs (the stored interval, in English) in the viewer's language, or as stored if it's unknown
    public static function intervalText($stored)
    {
        $intervals = array(
            'Every 5 Minutes' => _('Every 5 Minutes'),
            'Every 10 Minutes' => _('Every 10 Minutes'),
            'Daily' => _('Daily'),
        );

        return $intervals[$stored] ?? (string) $stored;
    }

    /*
     * A stored duration as plain text: getTimeDifference() saves it as HTML for the page it was first shown on (such as
     * ' (<em>2m 3s</em>)'), so this gives '2m 3s', or '' when there's none. Stored rows aren't rewritten.
     */
    public static function durationText($stored)
    {
        $text = trim(html_entity_decode(strip_tags((string) $stored), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (substr($text, 0, 1) === '(' && substr($text, -1) === ')') $text = trim(substr($text, 1, -1));
        return $text;
    }

    /*
     * How often a task runs, as the Task Scheduler's table says it, in lowercase after the first word ("Every 5 minutes"),
     * or as intervalText() gives it for an interval it doesn't know. intervalText() stays as it is for the Change History.
     */
    public static function intervalPhrase($stored)
    {
        if (preg_match('/^Every (\d+) Minutes$/', (string) $stored, $matches)) {
            $minutes = (int) $matches[1];
            // TRANSLATORS: How often a scheduled task runs. %s is a number of minutes, such as 5.
            return sprintf(ngettext('Every %s minute', 'Every %s minutes', $minutes), number_format($minutes));
        }

        return self::intervalText($stored);
    }

    /*
     * A stored time (UTC) as the Task Scheduler's table shows it, in the user's time zone, as HTML: "Today 16:00" or
     * "Tomorrow 16:00" on those days there, and otherwise the date and time ("2026-12-03 16:00"), with no seconds, or
     * $unset when the time was never set. $now (a Unix timestamp) is for testing.
     */
    public function shortTime($stored, $unset, $now = null)
    {
        $esc = function ($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); };
        if (Time::isUnset($stored)) return $esc($unset);

        $layout = new Layout();
        $zone = Time::zone($_SESSION['s_default_timezone'] ?? 'UTC');
        $date = (new \DateTimeImmutable((string) $stored, new \DateTimeZone('UTC')))->setTimezone($zone);
        $today = (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone($zone);

        if ($date->format('Y-m-d') === $today->format('Y-m-d')) {
            // TRANSLATORS: A scheduled task's run time today. %s is the time, such as 16:00.
            return sprintf($esc(_('Today %s')), $layout->ltr($date->format('H:i')));
        }
        if ($date->format('Y-m-d') === $today->modify('+1 day')->format('Y-m-d')) {
            // TRANSLATORS: A scheduled task's run time tomorrow. %s is the time, such as 16:00.
            return sprintf($esc(_('Tomorrow %s')), $layout->ltr($date->format('H:i')));
        }

        return $layout->ltr($date->format('Y-m-d H:i'));
    }

    /*
     * A task's Run Now button, for its row's Actions cell, which runs the task in place with htmx and replaces the
     * whole row with the result (see taskRow()), with the spinner that shows while it runs. Running a task changes data,
     * so the button posts the task's id with the session's security token (see Csrf).
     */
    public function runNowButton($task_id)
    {
        $task_id = (int) $task_id;
        $layout = new Layout();

        // The small size, as in the other compact tables (such as the Import Queue's), with htmx's attributes
        $run_now = $layout->htmxTaskButton('run.php', _('Run Now'), '#domainmod-task-' . $task_id, 'outerHTML',
            'domainmod-task-' . $task_id . '-working', ' class="btn btn-sm btn-outline-secondary text-nowrap" data-domainmod-refocus',
            array('id' => (string) $task_id), 'bi-play-fill');
        $spinner = $layout->htmxSpinner('domainmod-task-' . $task_id . '-working');

        return '<div class="d-flex align-items-center">' . $run_now . $spinner . '</div>';
    }

    /*
     * A task's switch, for the last cell of its row: on while the task runs on its schedule. Turning it on or off sends
     * the form, with the same request the Enable and Disable buttons sent (update.php, a=e or a=d, with the session's
     * security token), through js/scheduler-switch.js, which hides the form's button. Without JavaScript, that button
     * (Enable or Disable) sends it. The switch is named by the task's name ($name_id). A task that can't run yet (see
     * SslFind::isReady()) has its switch turned off and greyed out while it's off, with nothing to send.
     */
    public function taskSwitch($active, $task_id, $name_id, $can_enable = true)
    {
        $form = new Form();
        $task_id = (int) $task_id;
        $on = $active == '1';
        $switch_id = 'domainmod-task-switch-' . $task_id;
        $esc = function ($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); };

        $switch = '<div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" id="'
            . $switch_id . '" aria-labelledby="' . $esc($name_id) . '"' . ($on ? ' checked' : '')
            . (!$on && !$can_enable ? ' disabled' : ' data-domainmod-task-switch') . '></div>';
        if (!$on && !$can_enable) return $switch;

        return '<form method="post" action="update.php" class="domainmod-task-switch mb-0">' . $form->showCsrfField()
            . $form->showInputHidden('a', $on ? 'd' : 'e') . $form->showInputHidden('id', $task_id) . $switch
            . '<button type="submit" class="btn btn-sm btn-outline-secondary mt-1" data-domainmod-switch-save>'
            . $esc($on ? _('Disable') : _('Enable')) . '</button></form>';
    }

    /*
     * A task's row in the Task Scheduler page's table (see index.php): its name with its description under it, how often
     * it runs (with the run time menu for an active daily task), its last run and how long it took, its next run, Run
     * Now, and last, its switch (Greg's choice, 2026-11-28). Each cell names its column (data-label), for the table's stacked layout on phones, where a
     * cell's label and its one box of content sit side by side. Run Now (run.php) sends the whole row back after an htmx
     * run, with the run's result messages in $messages, above the task's name, which take the keyboard focus so they're
     * announced. $now (a Unix timestamp) is for testing.
     */
    public function taskRow($task, $messages = '', $now = null)
    {
        $layout = new Layout();
        $form = new Form();
        $esc = function ($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); };
        $task_id = (int) $task->id;
        $slug = $task->slug ?? '';
        $name = self::taskText($slug, 'name', $task->name);
        $name_id = 'domainmod-task-' . $task_id . '-name';
        $find_reason = $slug === 'ssl-find' ? SslFind::notReadyReason() : '';

        // The last run and how long it took, on one line ("Today 16:00 · 2s")
        $last_run_html = $this->shortTime($task->last_run, _('Never'), $now);
        $duration = Time::isUnset($task->last_run) ? '' : self::durationText($task->last_duration);
        if ($duration !== '') $last_run_html .= ' <span class="text-body-secondary">· ' . $layout->ltr($duration) . '</span>';

        ob_start(); ?>
        <tr id="domainmod-task-<?php echo $task_id; ?>" role="row">
            <th scope="row" role="rowheader" class="fw-normal" data-label="<?php echo $esc(_('Task')); ?>"><div><?php

                if ($messages != '') { ?>
                    <div data-domainmod-focus><?php echo $messages; ?></div><?php
                } ?>

                <span class="fw-semibold" id="<?php echo $name_id; ?>"><?php echo $esc($name); ?></span>
                <div class="small text-body-secondary"><?php echo $esc(self::taskText($slug, 'description', $task->description)); ?></div><?php
                // Find Missing SSL Certificates says why it can't run, or that cron.php leaves it out for PHP's time
                // limit (see SslFind), except in the row Run Now sends back with its own time limit message
                if ($slug === 'ssl-find' && $find_reason !== '') { ?>
                    <p class="text-body-secondary small mb-0"><?php echo $find_reason; ?></p><?php
                } elseif ($slug === 'ssl-find' && SslFind::timeLimitNoted() && !SslFind::$run_now_too_short) { ?>
                    <p class="text-body-secondary small mb-0"><?php echo $esc(SslFind::timeLimitNote()); ?></p><?php
                } ?>

            </div></th>
            <td role="cell" data-label="<?php echo $esc(_('Runs')); ?>"><div><?php

                // A daily task's time is shown in the viewer's time zone, as the line above the table says, and also in
                // its own time zone when that's another one
                $daily_time = $this->getDailyTime($task->expression);
                $user_zone = $_SESSION['s_default_timezone'] ?? 'UTC';
                $user_time = $this->getDailyTimeIn($task->expression, $task->timezone, $user_zone);
                $own_zone = $daily_time !== null && $this->getZone($task->timezone)->getName() !== $this->getZone($user_zone)->getName();
                // TRANSLATORS: How often a daily scheduled task runs, followed by its time (or the menu to choose it), such as "Daily at 07:00".
                $daily_at = $esc(_('Daily at %s'));

                if ($task->interval == 'Daily' && $task->active == '1') {
                    // The menu shows the time in the zone update.php saves in (the user's), so an unchanged choice saves
                    // the same time. A time that isn't on the hour there is shown as its own choice. It saves as soon as
                    // it's changed (js/scheduler-run-time.js, which hides Change Time), or with Change Time without
                    // JavaScript.
                    $hour = ($user_time !== null && $user_time[1] === 0) ? sprintf('%02d', $user_time[0]) : '';
                    $other_time = ($user_time !== null && $user_time[1] !== 0) ? sprintf('%02d:%02d', $user_time[0], $user_time[1]) : '';
                    $field_id = 'domainmod-task-hour-' . $task_id;
                    $menu = '<select class="form-select form-select-sm w-auto" name="new_hour" id="' . $field_id . '" aria-labelledby="'
                        . $field_id . '-label ' . $name_id . '">' . $this->hourSelect($hour, $other_time) . '</select>'; ?>
                    <form name="edit_task_form" method="post" action="update.php" class="domainmod-task-time">
                        <?php echo $form->showCsrfField(); ?>
                        <span class="visually-hidden" id="<?php echo $field_id; ?>-label"><?php echo $esc(_('Set Run Time')); ?></span>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <?php echo sprintf($daily_at, $menu);
                            echo $form->showInputHidden('a', 'u');
                            echo $form->showInputHidden('id', $task_id); ?>
                            <button type="submit" class="btn btn-sm btn-outline-secondary" data-domainmod-run-time-save><?php echo $esc(_('Change Time')); ?></button>
                        </div>
                    </form><?php
                } elseif ($task->interval == 'Daily' && $user_time !== null) {
                    echo sprintf($daily_at, $layout->ltr(sprintf('%02d:%02d', $user_time[0], $user_time[1])));
                } else {
                    echo $esc(self::intervalPhrase($task->interval));
                }

                if ($own_zone) { ?>
                    <div class="text-body-secondary small"><?php echo $layout->ltr(sprintf('%02d:%02d', $daily_time[0], $daily_time[1]) . ' (' . $this->getZone($task->timezone)->getName() . ')'); ?></div><?php
                } ?>

            </div></td>
            <td role="cell" data-label="<?php echo $esc(_('Last Run')); ?>"><div><?php echo $last_run_html . $this->resultLine($task, $now); ?></div></td>
            <td role="cell" data-label="<?php echo $esc(_('Next Run')); ?>"><div><?php echo $this->shortTime($task->next_run, '-', $now); ?></div></td>
            <td role="cell" data-label="<?php echo $esc(_('Actions')); ?>"><?php echo $this->runNowButton($task_id); ?></td>
            <td role="cell" data-label="<?php echo $esc(_('On')); ?>"><?php echo $this->taskSwitch($task->active, $task_id, $name_id, $find_reason === ''); ?></td>
        </tr><?php
        return ob_get_clean();
    }

    /*
     * The last run's result, under its time in the Last Run cell (from 5.01.0, see hasTaskResults()): "Done" or "Nothing
     * to do" for a run that worked, "Skipped, since DomainMOD was busy." for one that couldn't start its work, and for a
     * failed or interrupted run, a line in the danger colour with the error, then from the second failure on, the count
     * and the last successful run. The expiry email's users left for its retry get their own line. Each is plain text, so
     * the colour and the decorative icon are never all it says. $now (a Unix timestamp) is for testing.
     */
    public function resultLine($task, $now = null)
    {
        if (!isset($task->last_result) || !$this->hasTaskResults()) return '';
        $esc = function ($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); };
        $result = (string) $task->last_result;
        $last_error = (string) ($task->last_error ?? '');
        $html = '';

        if ($result === TaskResult::SUCCESS || $result === TaskResult::NOTHING) {

            $html .= '<div class="small text-body-secondary">' . $esc($result === TaskResult::SUCCESS ? _('Done') : _('Nothing to do')) . '</div>';

        } elseif ($result === TaskResult::BUSY) {

            $html .= '<div class="small text-body-secondary">' . $esc(_('Skipped, since DomainMOD was busy.')) . '</div>';

        } elseif ($result === TaskResult::FAILED || $result === TaskResult::INTERRUPTED) {

            $label = $result === TaskResult::FAILED ? _('Failed') : _('Stopped part-way');
            $error = ScheduledTask::errorText($last_error);
            // The result on its own line, then the error under it, so the two read as separate sentences
            $html .= '<div class="small text-danger-emphasis"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> '
                . '<span class="fw-semibold">' . $esc($label) . '</span></div>';
            if ($error !== '') $html .= '<div class="small text-danger-emphasis">' . $esc($error) . '</div>';

            $failures = (int) ($task->failures ?? 0);
            if ($failures >= 2) {
                // TRANSLATORS: %s is how many times in a row a scheduled task has failed, such as 3.
                $html .= '<div class="small text-body-secondary">' . $esc(sprintf(ngettext('Failed %s time in a row.',
                    'Failed %s times in a row.', $failures), number_format($failures))) . ' ';
                if (Time::isUnset($task->last_success ?? '')) {
                    $html .= $esc(_("It hasn't run successfully since the update."));
                } else {
                    // TRANSLATORS: %s is when a scheduled task last worked, such as "Today 07:00".
                    $html .= sprintf($esc(_('Last successful run: %s')), $this->shortTime($task->last_success, '', $now));
                }
                $html .= '</div>';
            }

        }

        // A retry waits only while the task is on and the row keeps its slot (a change of run time clears it, see
        // update.php, and turning the task back on clears it too)
        $pending = ScheduledTask::pendingText($last_error, Time::isUnset($task->scheduled_for ?? '') || (string) ($task->active ?? '1') !== '1');
        if ($pending !== '') $html .= '<div class="small text-body-secondary">' . $esc($pending) . '</div>';

        // In one box, which wraps a long error on wider screens (see css/base.css), while the time stays on one line
        return $html === '' ? '' : '<div class="domainmod-task-result">' . $html . '</div>';
    }

    public function getDateOutput($next_run)
    {
        if ($next_run == '1970-01-01 00:00:00') {
            return 'n/a';
        } else {
            return $next_run;
        }
    }

    // The run time menu's hours, with the task's current hour chosen. A current time that isn't on the hour ($other_time)
    // comes first and is chosen, with no value, so saving it unchanged changes nothing (update.php ignores it).
    public function hourSelect($hour, $other_time = '')
    {
        $form = new Form();
        $options = ($other_time !== '') ? $form->showDropdownOption('', htmlspecialchars($other_time, ENT_QUOTES, 'UTF-8'), '') : '';
        for ($i = 0; $i < 24; $i++) {
            $key = sprintf('%02d', $i);
            $options .= $form->showDropdownOption($key, $key . ':00', $hour);
        }
        return $options;
    }

} //@formatter:on
