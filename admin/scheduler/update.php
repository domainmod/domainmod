<?php
/**
 * /admin/scheduler/update.php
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
$system = new DomainMOD\System();
$schedule = new DomainMOD\Scheduler();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$csrf = new DomainMOD\Csrf();
$csrf->checkPost(WEB_ROOT . '/admin/scheduler/');
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/'); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

$a = $_POST['a'] ?? '';
$id = (int) ($_POST['id'] ?? 0);
$new_hour = $_POST['new_hour'] ?? 0;

// Disable All and Enable All take each task's lock themselves, and leave a running task as it is (see
// Scheduler::disableAll()). The public demo doesn't offer them, since one click would change every task for every
// visitor.
if ($a == 'da' || $a == 'ea') {

    if (DEMO_INSTALLATION == true) {

        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('You are not authorized to perform that action.') . '<BR>';
        header("Location: index.php");
        exit;

    }

    $enable = $a == 'ea';
    $counts = $enable ? $schedule->enableAll() : $schedule->disableAll();
    // Once Enable All has turned them on, it clears the Dashboard's suggestions to turn on Refresh Domains and Find
    // Missing SSL Certificates
    if ($enable) {
        DomainMOD\RefreshSuggestion::clearIfOn($pdo);
        DomainMOD\SslFindSuggestion::clearIfOn($pdo);
    }
    list($type, $text) = DomainMOD\Scheduler::changeAllMessage($enable, $counts['changed'], $counts['running'], $counts['skipped']);
    $_SESSION['s_message_' . $type] = ($_SESSION['s_message_' . $type] ?? '') . $text . '<BR>';
    // Once Enable All has turned on Find Missing SSL Certificates, it warns when cron.php's last run had a time limit
    // too short for it (see DomainMOD\SslFind::timeLimitWarning())
    $find_warning = $enable && !empty($counts['ssl_find_enabled']) ? DomainMOD\SslFind::timeLimitWarning($pdo) : '';
    if ($find_warning !== '') {
        $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . htmlspecialchars($find_warning, ENT_QUOTES, 'UTF-8') . '<BR>';
    }
    header("Location: index.php");
    exit;

}

// A change waits for a running task, so the task can't overwrite it when it finishes (see Scheduler::finishTask()).
if (in_array($a, array('u', 'e', 'd'), true) && !$schedule->getTaskLock($id)) {

    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That task is already running. Please try again once it finishes.') . '<BR>';
    header("Location: index.php");
    exit;

}

// An attempt that was cut off (its process killed, or stopped by PHP's time limit) is recorded first, so the change
// below wins over the old attempt's retry (see Scheduler::recoverInterrupted())
if (in_array($a, array('u', 'e', 'd'), true)) $schedule->recoverInterrupted($id);

// From 5.01.0, a new run time or turning a task on also clears any retry, so it can't carry an old day into the new
// schedule (see Scheduler::nextRunAfter())
$clear_retry = $schedule->hasTaskResults() ? ",
            retries = '0',
            scheduled_for = '1970-01-01 00:00:00'" : '';

/*
 * Runs a task's prepared UPDATE as one administration action in the Change History (administrators only), capturing
 * and comparing only the columns it records ($fields: its run time and time zone, or its Active switch). The next run
 * it also sets is bookkeeping. The task's lock is held around it.
 */
$history_task_save = function ($stmt, array $fields) use ($pdo, $id) {
    $pdo->beginTransaction();
    try {
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
        $history_before = $history_op->capture('task', array($id), $fields);
        $stmt->execute();
        $history_op->compare($history_before);
        $history_op->finish();
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollback();
        throw $e;
    }
};

if ($a == 'u') {

    // The form only sends a whole hour from 0 to 23, so ignore anything else rather than saving a wrong time.
    if (!is_string($new_hour) || !ctype_digit($new_hour) || (int) $new_hour > 23) {
        $schedule->releaseTaskLock($id);
        header("Location: index.php");
        exit;
    }

    // The time is saved as typed, in the admin's own time zone, and the task follows that zone's clock changes.
    $timezone = $schedule->getZone($_SESSION['s_default_timezone'] ?? 'UTC')->getName();
    $task = $schedule->getTask($id);

    // Only a daily task has a run time to change (the page offers the menu for no other), so a posted hour can't turn a
    // task that runs every few minutes into a daily one
    if (!$task || $task->interval !== 'Daily') {
        $schedule->releaseTaskLock($id);
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _("Only a daily task's run time can be changed.") . '<BR>';
        header("Location: index.php");
        exit;
    }

    // The time the menu already showed is kept as it is (see Scheduler::isShownHour()).
    if ($task && $schedule->isShownHour($task->expression, $task->timezone, $timezone, $new_hour)) {
        $schedule->releaseTaskLock($id);
        $_SESSION['s_message_success'] = ($_SESSION['s_message_success'] ?? '') . _('Task Updated') . '<BR>';
        header("Location: index.php");
        exit;
    }

    $full_expression = '0 ' . (int) $new_hour . ' * * *';
    $new_time_utc = $schedule->getNextRun($full_expression, $timezone);

    $stmt = $pdo->prepare("
        UPDATE scheduler
        SET expression = :full_expression,
            `timezone` = :timezone,
            next_run = :new_time_utc" . $clear_retry . "
        WHERE id = :id");
    $stmt->bindValue('full_expression', $full_expression, PDO::PARAM_STR);
    $stmt->bindValue('timezone', $timezone, PDO::PARAM_STR);
    $stmt->bindValue('new_time_utc', $new_time_utc, PDO::PARAM_STR);
    $stmt->bindValue('id', $id, PDO::PARAM_INT);
    $history_task_save($stmt, array('expression', 'timezone'));

    $message = _('Task Updated') . '<BR>';

} elseif ($a == 'e') {

    $task = $schedule->getTask($id);
    $find_reason = ($task && ($task->slug ?? '') === 'ssl-find') ? DomainMOD\SslFind::notReadyReason($pdo) : '';

    // Find Missing SSL Certificates can't be turned on until it can run (see DomainMOD\SslFind::isReady())
    if ($find_reason !== '') {

        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . $find_reason . '<BR>';

    } elseif ($task) {

        $next_run = $schedule->getNextRun($task->expression, $task->timezone);

        $stmt = $pdo->prepare("
            UPDATE scheduler
            SET active = '1',
                next_run = :next_run" . $clear_retry . "
            WHERE id = :id");
        $stmt->bindValue('next_run', $next_run, PDO::PARAM_STR);
        $stmt->bindValue('id', $id, PDO::PARAM_INT);
        $history_task_save($stmt, array('active'));

        // Turning on Refresh Domains or Find Missing SSL Certificates clears its Dashboard suggestion for good
        if (($task->slug ?? '') === DomainMOD\RefreshSuggestion::TASK_SLUG) DomainMOD\RefreshSuggestion::clear($pdo);
        if (($task->slug ?? '') === DomainMOD\SslFindSuggestion::TASK_SLUG) DomainMOD\SslFindSuggestion::clear($pdo);

        $message = _('Task Enabled') . '<BR>';

        // Turning on Find Missing SSL Certificates warns when cron.php's last run had a time limit too short for it, but
        // only when this request turned it on, and never stops it being turned on, since a command-line cron set up
        // later would work (see DomainMOD\SslFind::timeLimitWarning())
        $find_warning = ($task->slug ?? '') === 'ssl-find' && (int) $task->active === 0 ? DomainMOD\SslFind::timeLimitWarning($pdo) : '';
        if ($find_warning !== '') {
            $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . htmlspecialchars($find_warning, ENT_QUOTES, 'UTF-8') . '<BR>';
        }

    }

} elseif ($a == 'd') {

    $stmt = $pdo->prepare("
        UPDATE scheduler
        SET active = '0',
            next_run = '1970-01-01 00:00:00'
        WHERE id = :id");
    $stmt->bindValue('id', $id, PDO::PARAM_INT);
    $history_task_save($stmt, array('active'));

    $message = _('Task Disabled') . '<BR>';

}

if (in_array($a, array('u', 'e', 'd'), true)) $schedule->releaseTaskLock($id);

$_SESSION['s_message_success'] = ($_SESSION['s_message_success'] ?? '') . ($message ?? '');

header("Location: index.php");
exit;
