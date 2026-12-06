<?php
/**
 * /cron.php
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
?>
<?php
require_once __DIR__ . '/_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

// With a key set in config.inc.php, only the command line or a URL with the key can run the Task Scheduler.
if (CRON_KEY !== '' && PHP_SAPI !== 'cli' && !hash_equals(CRON_KEY, is_string($_GET['key'] ?? null) ? $_GET['key'] : '')) {

    http_response_code(403);
    echo _('This script needs its key. See the Task Scheduler section of the User Guide.');
    exit;

}

/*
 * How the run went, for the command line's exit code and a keyed web run's HTTP status (see DomainMOD\TaskRunner::exitCode()
 * and httpStatus()): 'ok', 'failed' (a task failed, or the run stopped on a database error), or 'skipped' (a restore is in
 * progress or didn't finish, the restore lock is busy or can't be used, or the database upgrade is waiting). A web run
 * without a key keeps today's 200 whatever happens, since anyone who can reach it can start one.
 */
$cron_outcome = 'ok';

/*
 * Everything after the key check is inside one try, so an exception that escapes the runner (such as an outage at
 * connection time or a failed due-task query) ends the run as a failure, with a line in PHP's error log that never
 * holds the exception's message, rather than PHP's fatal error.
 */
try {

    /*
     * The restore lock (see _includes/restore-gate.inc.php), before the database version check, the due-task query, or
     * any scheduler bookkeeping, held for the whole run, so tasks are always chosen, run, and finished against one
     * database. A restore that died part-way is finished here first, but only from the command line or with a
     * configured key that matched above (so an anonymous request can never start it), and only when this process can
     * clear the flag. Where the lock file can't be used, the database lock stands in for it. While a restore is
     * running, or neither lock can be used safely, the whole run is skipped, and every task is due again next time.
     */
    if (domainmod_restore_flag_exists() && (PHP_SAPI === 'cli' || CRON_KEY !== '') && DomainMOD\RestoreRecovery::canRecoverHere()) {
        DomainMOD\RestoreRecovery::fromCron();
    }
    $cron_lock = domainmod_restore_lock(false);
    if ($cron_lock['state'] !== 'held' || $cron_lock['flag']) {

        error_log('DomainMOD: scheduled tasks skipped (' . ($cron_lock['flag'] ? 'a restore is in progress or didn\'t finish'
            : ($cron_lock['state'] === 'busy' ? 'the restore lock is busy' : 'neither temp/restore.lock nor the database lock can be used')) . ')');
        // The gate answers the same way when the database can't be reached, so the database is asked itself: a skip
        // when it answers, and a failure when it doesn't
        DomainMOD\Database::getInstance()->cnxx->query("SELECT 1")->fetchColumn();
        $cron_outcome = 'skipped';

    } else {

        $deeb = DomainMOD\Database::getInstance();
        $log = new DomainMOD\Log('/cron.php');
        $schedule = new DomainMOD\Scheduler();
        $system = new DomainMOD\System();

        require_once DIR_INC . '/head.inc.php';
        require_once DIR_INC . '/config-demo.inc.php';
        require_once DIR_INC . '/debug.inc.php';

        $system->removeLegacyTempFiles();

        if (DEMO_INSTALLATION == false && $system->getDbVersion() !== SOFTWARE_VERSION) {

            // New code can expect database changes that only the upgrade makes, so tasks wait until it has run.
            $log_message = 'Scheduled tasks are waiting for the database upgrade';
            $log_extra = array('Database Version' => $system->getDbVersion(), 'Software Version' => SOFTWARE_VERSION);
            $log->notice($log_message, $log_extra);
            $cron_outcome = 'skipped';

        } elseif (DEMO_INSTALLATION == false) {

            // Every run counts, even one with nothing due, so administrators are warned when cron.php stops running.
            $schedule->recordCronRun();

            // Every due task, each in its own try, so one that fails doesn't stop the others (see DomainMOD\TaskRunner)
            $cron_outcome = (new DomainMOD\TaskRunner($schedule, $deeb->cnxx, $log))->runDue();

        }

    }

} catch (\Throwable $e) {

    error_log('DomainMOD: scheduled tasks stopped by ' . DomainMOD\ScheduledTask::exceptionSummary($e) . ' at ' . $e->getFile() . ':' . $e->getLine());
    $cron_outcome = 'failed';

}

if (PHP_SAPI === 'cli') exit(DomainMOD\TaskRunner::exitCode($cron_outcome));
http_response_code(DomainMOD\TaskRunner::httpStatus($cron_outcome, CRON_KEY !== ''));
