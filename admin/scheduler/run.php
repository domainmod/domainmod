<?php
/**
 * /admin/scheduler/run.php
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
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$log = new DomainMOD\Log('/admin/scheduler/run.php');
$schedule = new DomainMOD\Scheduler();
$system = new DomainMOD\System();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$csrf = new DomainMOD\Csrf();
$csrf->checkPost(WEB_ROOT . '/admin/scheduler/');
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/'); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

$id = is_string($_POST['id'] ?? null) && ctype_digit($_POST['id']) ? (int) $_POST['id'] : 0;

// The task's row, read for the htmx response below
$task = false;
// A database failure on the way, which ends in a response that needs no database (below)
$database_failed = false;

/*
 * Adds Run Now's messages (each array(type, HTML), see DomainMOD\ScheduledTask::runNowMessages()) to the session's
 * danger, warning, and success messages, as the page shows them
 */
$add_messages = function (array $messages) {
    foreach ($messages as $message) {
        $key = array('danger' => 's_message_danger', 'warning' => 's_message_warning')[$message[0]] ?? 's_message_success';
        $_SESSION[$key] = ($_SESSION[$key] ?? '') . $message[1] . '<BR>';
    }
};

if (DEMO_INSTALLATION == false) {

    try {

        $stmt = $pdo->prepare("
            SELECT `name`, slug, expression, active, next_run
            FROM scheduler
            WHERE id = :id");
        $stmt->bindValue('id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to get scheduled task';
            $log_extra = array('Task ID' => $id);
            $log->critical($log_message, $log_extra);
            $locked = false;

        } elseif (!$schedule->getTaskLock($id)) {

            $_SESSION['s_message_danger'] .= _('That task is already running. Please try again once it finishes.') . '<BR>';
            $locked = false;

        } else {

            $locked = true;

        }

    } catch (\Throwable $e) {

        // The task's lookup or its lock failed, before anything ran
        error_log('DomainMOD: Run Now could not start (' . DomainMOD\ScheduledTask::exceptionSummary($e) . ')');
        $database_failed = true;
        $locked = false;
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _("The task couldn't be run, since the database couldn't be reached.") . '<BR>';

    }

    if ($locked) {

        // The session is let go of while the task runs, so the user's other pages aren't held up behind it, and taken
        // back once it finishes, before the result is shown (see DomainMOD\SessionLock)
        DomainMOD\SessionLock::release();

        $run = null;
        try {

            // The task runs through the same runner as cron.php's, with Run Now's arguments and messages (see
            // DomainMOD\TaskRunner::runNow()), recorded in the Change History as this administrator's where it records
            $run = (new DomainMOD\TaskRunner($schedule, $pdo, $log))->runNow($id, (int) ($_SESSION['s_user_id'] ?? 0));

        } catch (\Throwable $e) {

            // A failure before the task ran (such as recording an abandoned attempt), which leaves its row as it was
            error_log('DomainMOD: Run Now could not start (' . DomainMOD\ScheduledTask::exceptionSummary($e) . ')');
            $database_failed = true;

        } finally {

            // The session is taken back even if letting go of the task's lock throws
            try {
                $schedule->releaseTaskLock($id);
            } catch (\Throwable $e) {
                $database_failed = true;
            } finally {
                DomainMOD\SessionLock::reacquire();
            }

        }

        if ($run === null) {
            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _("The task couldn't be run, since the database couldn't be reached.") . '<BR>';
        } else {
            $add_messages($run['messages']);
            // A result that couldn't be saved, or a row that couldn't be read again, leaves the row to the next page
            if (($run['write_expected'] && !$run['written']) || !$run['reread']) $database_failed = true;
        }

    }

} else {

    if (DEMO_INSTALLATION == true) {

        $_SESSION['s_message_danger'] .= _('Tasks Disabled in Demo Mode') . '<BR>';

    } else {

        $_SESSION['s_message_success'] .= _('Task Run') . '<BR>';

    }

}

/*
 * An htmx Run Now gets the task's details back with the result in them, instead of a redirect. The row is read here,
 * after the task's lock was let go of and the session taken again, for every answer. Drawing it is inside
 * the same fallback as the run: when the database can't be used, a response that needs none is sent instead, with the
 * message kept in the session (a refresh for htmx, the redirect for a form post), and any part of the row already drawn
 * is thrown away.
 */
if (!$database_failed && $system->isHtmxRequest()) {
    $buffer_level = ob_get_level();
    ob_start();
    $kept_messages = array();
    try {
        // A change made in another tab while the task ran shows (Run Now's own reread only checks the database answers)
        $task = $schedule->getTask($id);
        if ($task) {
            foreach (array('s_message_danger', 's_message_warning', 's_message_success') as $key) $kept_messages[$key] = $_SESSION[$key] ?? '';
            $messages = $system->htmxTaskResult();
            echo $schedule->taskRow($task, $messages);
            ob_end_flush();
            exit;
        }
        ob_end_clean();
    } catch (\Throwable $e) {
        while (ob_get_level() > $buffer_level) ob_end_clean();
        // The messages htmxTaskResult() took from the session go back, so the refreshed page shows them
        foreach ($kept_messages as $key => $kept) $_SESSION[$key] = $kept;
        $database_failed = true;
    }
}

if ($database_failed && $system->isHtmxRequest()) {
    header('HX-Refresh: true');
    exit;
}

header("Location: index.php");
exit;
