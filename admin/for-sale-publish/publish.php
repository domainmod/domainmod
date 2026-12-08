<?php
/**
 * /admin/for-sale-publish/publish.php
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
$log = new DomainMOD\Log('/admin/for-sale-publish/publish.php');

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$csrf = new DomainMOD\Csrf();
$csrf->checkPost(WEB_ROOT . '/admin/for-sale-publish/');
$system->readOnlyCheck(WEB_ROOT . '/admin/for-sale-publish/'); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

/*
 * Publish Now: runs the Publish the For Sale Page task the way the Task Scheduler's Run Now does (see
 * DomainMOD\TaskRunner::runNow()), under the task's lock, so it always uploads the page, its result is recorded on the
 * task's row too, and it never runs alongside a scheduled upload. The session is let go of while it runs. htmx gets the
 * result message, and a plain POST goes back to the page with it.
 */
$add_messages = function (array $messages) {
    foreach ($messages as $message) {
        $key = array('danger' => 's_message_danger', 'warning' => 's_message_warning')[$message[0]] ?? 's_message_success';
        $_SESSION[$key] = ($_SESSION[$key] ?? '') . $message[1] . '<BR>';
    }
};

if (DEMO_INSTALLATION == true) {

    $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\ForSalePublish::errorText('demo'), ENT_QUOTES, 'UTF-8') . '<BR>';

} elseif (!DomainMOD\ForSalePublish::isAvailable($pdo)) {

    $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\ForSalePublish::unavailableMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';

} else {

    $schedule = new DomainMOD\Scheduler();

    // The acting administrator, checked again on locked rows before anything connects, and in the same transaction the
    // task's row (added back when it's missing, so its lock can always be taken)
    $pdo->beginTransaction();
    try {
        $actor_problem = DomainMOD\ForSalePublish::actorProblem($pdo, $_SESSION);
        $task_id = $actor_problem === '' ? DomainMOD\ForSalePublish::ensureTaskId($pdo) : 0;
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    if ($actor_problem !== '') {

        $_SESSION['s_message_danger'] .= htmlspecialchars($actor_problem, ENT_QUOTES, 'UTF-8') . '<BR>';

    } elseif ($task_id === 0) {

        $_SESSION['s_message_danger'] .= htmlspecialchars(_("The Publish the For Sale Page task couldn't be added to the Task Scheduler."), ENT_QUOTES, 'UTF-8') . '<BR>';

    } elseif (!$schedule->getTaskLock($task_id)) {

        $_SESSION['s_message_danger'] .= _('That task is already running. Please try again once it finishes.') . '<BR>';

    } else {

        DomainMOD\SessionLock::release();
        $run = null;
        try {
            $run = (new DomainMOD\TaskRunner($schedule, $pdo, $log))->runNow($task_id, (int) ($_SESSION['s_user_id'] ?? 0));
        } catch (\Throwable $e) {
            error_log('DomainMOD: Publish Now could not start (' . DomainMOD\ScheduledTask::exceptionSummary($e) . ')');
        } finally {
            try {
                $schedule->releaseTaskLock($task_id);
            } catch (\Throwable $e) {
                // A named lock goes with its connection, so one that couldn't be let go of here still ends with the request
            } finally {
                DomainMOD\SessionLock::reacquire();
            }
        }

        if ($run === null) {
            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _("The task couldn't be run, since the database couldn't be reached.") . '<BR>';
        } else {
            $add_messages($run['messages']);
        }

    }

}

if ($system->isHtmxRequest()) {
    echo $system->htmxTaskResult();
    exit;
}

header('Location: index.php');
exit;
