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

$conversion = new DomainMOD\Conversion();
$deeb = DomainMOD\Database::getInstance();
$log = new DomainMOD\Log('/admin/scheduler/run.php');
$maint = new DomainMOD\Maintenance();
$schedule = new DomainMOD\Scheduler();
$system = new DomainMOD\System();
$time = new DomainMOD\Time();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$csrf = new DomainMOD\Csrf();
$csrf->check($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/');
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/'); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

$id = is_string($_GET['id'] ?? null) && ctype_digit($_GET['id']) ? (int) $_GET['id'] : 0;

if (DEMO_INSTALLATION == false) {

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

    } elseif (!$schedule->getTaskLock($id)) {

        $_SESSION['s_message_danger'] .= _('That task is already running. Please try again once it finishes.') . '<BR>';

    } else {

        // The session is let go of while the task runs, so the user's other pages aren't held up behind it, and taken
        // back once it finishes, before the result is shown (see DomainMOD\SessionLock)
        DomainMOD\SessionLock::release();

        try {

            $started = $time->stamp();
            $log_extra = array(_('Task ID') => $id, _('Name') => $result->name, _('Slug') => $result->slug, _('Expression') => $result->expression, _('Active') => $result->active, _('Next Run') => $result->next_run);

            if ($result->slug == 'cleanup') {

                $log_message = sprintf('[%s]' . _('Cleanup Tasks'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                $schedule->isRunning($id);
                $cleanup_busy = false;
                try {
                    // Recorded in the Change History as this administrator's
                    $cleanup_result = $maint->performCleanup((int) ($_SESSION['s_user_id'] ?? 0));
                } catch (DomainMOD\RestoreLockException $e) {
                    // The fee-change lock stayed busy (such as during a long CSV import): the task isn't left marked as
                    // running, it stays due (as cron.php leaves it), and the busy message is shown with the result
                    $schedule->isFinished($id);
                    $_SESSION['s_message_danger'] .= htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
                    $cleanup_busy = true;
                }

                if (!$cleanup_busy) {

                    $schedule->finishTask($id, $started);

                    $log_message = sprintf('[%s]' . _('Cleanup Tasks'), DomainMOD\Format::toUpper(_('End')));
                    $log->notice($log_message);

                    $_SESSION['s_message_success'] .= _('System Cleanup Performed') . '<BR>';

                    // A skipped hosting fee step (the hosting lock stayed busy) is shown beside it, and the next run catches up
                    $cleanup_hosting_warning = is_array($cleanup_result) ? (string) ($cleanup_result['hosting_warning'] ?? '') : '';
                    if ($cleanup_hosting_warning !== '') $_SESSION['s_message_warning'] .= htmlspecialchars($cleanup_hosting_warning, ENT_QUOTES, 'UTF-8') . '<BR>';

                }

            } elseif ($result->slug == 'expiration-email') {

                $log_message = sprintf('[%s]' . _('Send Expiration Email'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                $email = new DomainMOD\Email();
                $schedule->isRunning($id);
                $email->sendExpirations();
                $schedule->finishTask($id, $started);

                $log_message = sprintf('[%s]' . _('Send Expiration Email'), DomainMOD\Format::toUpper(_('End')));
                $log->notice($log_message);

            } elseif ($result->slug == 'update-conversion-rates') {

                $log_message = sprintf('[%s]' . _('Update Conversion Rates'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                $schedule->isRunning($id);

                $result_conversion = $pdo->query("
                    SELECT user_id, default_currency
                    FROM user_settings")->fetchAll();

                if (!$result_conversion) {

                    $log_message = 'No user currencies found';
                    $log->critical($log_message);

                } else {

                    $conversion_skipped = 0;

                    foreach ($result_conversion as $row_conversion) {

                        $conversion->updateRates($row_conversion->default_currency, $row_conversion->user_id, false, false);
                        $conversion_skipped += $conversion->skipped;

                    }

                }

                $schedule->finishTask($id, $started);

                $log_message = sprintf('[%s]' . _('Update Conversion Rates'), DomainMOD\Format::toUpper(_('End')));
                $log->notice($log_message);

                // A lookup that failed for any user is a warning, not a success
                if (($conversion_skipped ?? 0) > 0) {

                    $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '')
                        . _('Some conversion rates couldn\'t be fetched, so they weren\'t changed.') . '<BR>';

                } else {

                    $_SESSION['s_message_success'] .= _('Conversion Rates Updated') . '<BR>';

                }

            } elseif ($result->slug == 'check-new-version') {

                $log_message = sprintf('[%s]' . _('New Version Check'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                $schedule->isRunning($id);
                $system->checkVersion(SOFTWARE_VERSION);
                $schedule->finishTask($id, $started);

                $log_message = sprintf('[%s]' . _('New Version Check'), DomainMOD\Format::toUpper(_('End')));
                $log->notice($log_message);

                $_SESSION['s_message_success'] .= _('No Upgrade Available') . '<BR>';

            } elseif ($result->slug == 'data-warehouse-build') {

                $log_message = sprintf('[%s]' . _('Build Data Warehouse'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                $dw = new DomainMOD\DwBuild();
                $schedule->isRunning($id);
                $dw_result = $dw->buildResult();
                $schedule->finishTask($id, $started);

                $log_message = sprintf('[%s]' . _('Build Data Warehouse'), DomainMOD\Format::toUpper(_('End')));
                $log->notice($log_message);

                // A build stopped by credentials that can't be read says why (see DomainMOD\DwBuild::openCredentials()), and
                // so does one that skipped or stopped servers whose destinations weren't allowed (see DomainMOD\OutboundGuard)
                if ($dw_result['status'] === 'unreadable' || $dw_result['status'] === 'refused') {
                    $_SESSION['s_message_danger'] .= $dw_result['message'] . '<BR>';
                } else {
                    $_SESSION['s_message_success'] .= _('Data Warehouse Rebuilt') . '<BR>';
                }

            } elseif ($result->slug == 'domain-queue') {

                $log_message = sprintf('[%s]' . _('Process Domain Queue'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                $queue = new DomainMOD\DomainQueue();
                $schedule->isRunning($id);
                $queue->processQueueList();
                $queue->processQueueDomain();
                $schedule->finishTask($id, $started);
                if ($queue->hadConflict()) {
                    $_SESSION['s_message_danger'] .= _("Someone else changed a domain at the same time, so the Domain Queue couldn't finish part of its work. The Domain Queue shows what's left to do.") . '<BR>';
                }

                $log_message = sprintf('[%s]' . _('Process Domain Queue'), DomainMOD\Format::toUpper(_('End')));
                $log->notice($log_message);

                $_SESSION['s_message_success'] .= _('Domain Queue Processed') . '<BR>';

            } elseif ($result->slug == 'ssl-queue') {

                $log_message = sprintf('[%s]' . _('Process SSL Queue'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                $ssl_queue = new DomainMOD\SslQueue();
                $schedule->isRunning($id);
                $ssl_queue->process();
                $schedule->finishTask($id, $started);
                if ($ssl_queue->hadConflict()) {
                    $_SESSION['s_message_danger'] .= _("Someone else changed a certificate or domain at the same time, so the SSL Queue couldn't finish part of its work. The SSL Queue shows what's left to do.") . '<BR>';
                }

                $log_message = sprintf('[%s]' . _('Process SSL Queue'), DomainMOD\Format::toUpper(_('End')));
                $log->notice($log_message);

                $_SESSION['s_message_success'] .= _('SSL Queue Processed') . '<BR>';

            } elseif ($result->slug == 'domain-refresh') {

                $log_message = sprintf('[%s]' . _('Refresh Domains'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                // One batch with a shorter budget, even while the task is off (Run Now never takes turns)
                $refresh = new DomainMOD\DomainRefresh();
                $schedule->isRunning($id);
                $refresh_summary = $refresh->refreshDue(true);
                $schedule->finishTask($id, $started);
                if ($refresh->hadConflict()) {
                    $_SESSION['s_message_danger'] .= _("Someone else changed a domain at the same time, so Refresh Domains couldn't finish part of its work. Those domains are checked again on a later run.") . '<BR>';
                }

                $log_message = sprintf('[%s]' . _('Refresh Domains'), DomainMOD\Format::toUpper(_('End')));
                $log->notice($log_message, $refresh_summary);

                // When no domain was due, Run Now says so, then when the task will next check one, or that automatic
                // checks are off (see DomainRefresh::nothingDueMessage())
                $refresh_next_due = array_sum($refresh_summary) === 0 ? DomainMOD\DomainRefresh::nextDue($pdo) : false;
                $refresh_task = $refresh_next_due !== false ? $schedule->getTask($id) : false;
                if ($refresh_task) {
                    $_SESSION['s_message_success'] .= DomainMOD\DomainRefresh::nothingDueMessage($refresh_next_due, $refresh_task, $schedule);
                } else {
                    $_SESSION['s_message_success'] .= _('Domains Refreshed') . '<BR>'
                        . sprintf(ngettext('%s domain checked.', '%s domains checked.', $refresh_summary['checked']), number_format($refresh_summary['checked'])) . '<BR>'
                        . sprintf(ngettext('%s domain changed.', '%s domains changed.', $refresh_summary['changed']), number_format($refresh_summary['changed'])) . '<BR>';
                }

            } elseif ($result->slug == 'ssl-refresh') {

                $log_message = sprintf('[%s]' . _('Refresh SSL Certificates'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                // One batch with a shorter budget, even while the task is off (Run Now never takes turns)
                $ssl_refresh = new DomainMOD\SslRefresh();
                $schedule->isRunning($id);
                $ssl_refresh_summary = $ssl_refresh->refreshDue(true);
                $schedule->finishTask($id, $started);
                if ($ssl_refresh->hadConflict()) {
                    $_SESSION['s_message_danger'] .= _("Someone else changed an SSL certificate at the same time, so Refresh SSL Certificates couldn't finish part of its work. Those certificates are checked again on a later run.") . '<BR>';
                }

                $log_message = sprintf('[%s]' . _('Refresh SSL Certificates'), DomainMOD\Format::toUpper(_('End')));
                $log->notice($log_message, $ssl_refresh_summary);

                // When no certificate was due, Run Now says so, then when the task will next check one, or that
                // automatic checks are off (see DomainMOD\SslRefresh::nothingDueMessage())
                $ssl_refresh_next_due = array_sum($ssl_refresh_summary) === 0 ? DomainMOD\SslRefresh::nextDue($pdo) : false;
                $ssl_refresh_task = $ssl_refresh_next_due !== false ? $schedule->getTask($id) : false;
                if ($ssl_refresh_task) {
                    $_SESSION['s_message_success'] .= DomainMOD\SslRefresh::nothingDueMessage($ssl_refresh_next_due, $ssl_refresh_task, $schedule);
                } else {
                    $_SESSION['s_message_success'] .= _('SSL Certificates Refreshed') . '<BR>'
                        . sprintf(ngettext('%s SSL certificate checked.', '%s SSL certificates checked.', $ssl_refresh_summary['checked']), number_format($ssl_refresh_summary['checked'])) . '<BR>'
                        . sprintf(ngettext('%s SSL certificate changed.', '%s SSL certificates changed.', $ssl_refresh_summary['changed']), number_format($ssl_refresh_summary['changed'])) . '<BR>';
                }

            } elseif ($result->slug == 'ssl-find' && DomainMOD\SslFind::notReadyReason($pdo) !== '') {

                // Run Now runs a task whatever its switch says, but not this one while it can't run
                $_SESSION['s_message_danger'] .= DomainMOD\SslFind::notReadyReason($pdo) . '<BR>';

            } elseif ($result->slug == 'ssl-find') {

                $log_message = sprintf('[%s]' . _('Find Missing SSL Certificates'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                // With only subdomains due, a subdomain's shorter lookups are what has to fit (see SslFind::fitsDueWork())
                $ssl_find_fits = DomainMOD\SslFind::fitsDueWork($pdo);

                $ssl_find = new DomainMOD\SslFind();
                $schedule->isRunning($id);
                $ssl_find_summary = $ssl_find->run(true);
                $schedule->finishTask($id, $started);

                // Not when the run checked nothing for lack of time, whose own message below says so
                if (!$ssl_find_fits && !$ssl_find->tooShort()) {
                    $_SESSION['s_message_warning'] .= _("PHP's time limit is too short for this task to run reliably.") . '<BR>';
                }

                $log_message = sprintf('[%s]' . _('Find Missing SSL Certificates'), DomainMOD\Format::toUpper(_('End')));
                $log->notice($log_message, $ssl_find_summary);

                $ssl_find_next_due = array_sum($ssl_find_summary) === 0 && !$ssl_find->tooShort() ? DomainMOD\SslFind::nextDue($pdo) : false;
                $ssl_find_task = $ssl_find_next_due !== false ? $schedule->getTask($id) : false;
                if ($ssl_find->tooShort()) {
                    // PHP's time limit left the run less time than one domain's (or, from the 5.0.0 update, subdomain's)
                    // lookups need
                    $_SESSION['s_message_danger'] .= (DomainMOD\Subdomains::isAvailable($pdo)
                        ? _("PHP's time limit is too short for this task to check a domain or subdomain, so nothing was checked.")
                        : _("PHP's time limit is too short for this task to check a domain, so nothing was checked.")) . '<BR>';
                } elseif ($ssl_find_task) {
                    $_SESSION['s_message_success'] .= DomainMOD\SslFind::nothingDueMessage($ssl_find_next_due, $ssl_find_task, $schedule, $pdo);
                } else {
                    $_SESSION['s_message_success'] .= _('Missing SSL Certificates Looked Up') . '<BR>'
                        . $ssl_find->checkedMessage($ssl_find_summary['checked'], DomainMOD\Subdomains::isAvailable($pdo)) . '<BR>'
                        . sprintf(ngettext('%s certificate added to the SSL Queue.', '%s certificates added to the SSL Queue.', $ssl_find_summary['found']), number_format($ssl_find_summary['found'])) . '<BR>';
                }

            } elseif ($result->slug == 'watch-list') {

                $log_message = sprintf('[%s]' . _('Check Watch List'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                $watch_check = new DomainMOD\WatchCheck($pdo);
                $schedule->isRunning($id);
                $watch_summary = $watch_check->run(true);
                $schedule->finishTask($id, $started);
                if ($watch_check->hadConflict()) {
                    $_SESSION['s_message_danger'] .= _("Someone else changed a watched domain at the same time, so the Watch List check couldn't finish part of its work.") . '<BR>';
                }

                $log_message = sprintf('[%s]' . _('Check Watch List'), DomainMOD\Format::toUpper(_('End')));
                $log->notice($log_message, $watch_summary);

                // Turned off in System Settings, the task does nothing (see WatchCheck::run()), and says so as a warning,
                // which the htmx Run Now's result shows (System::htmxTaskResult())
                if (empty($watch_summary['off'])) {
                    $_SESSION['s_message_success'] .= _('Watch List Checked') . '<BR>';
                } else {
                    $_SESSION['s_message_warning'] .= _('The Watch List is turned off in System Settings, so nothing was checked.') . '<BR>';
                }

            } elseif ($result->slug == 'redirect-check' && !DomainMOD\RedirectCheck::isAvailable($pdo)) {

                // Run Now runs a task whatever its switch says, but not this one while its table can't be used
                $_SESSION['s_message_danger'] .= _("Redirects can't be checked until the database is upgraded.") . '<BR>';

            } elseif ($result->slug == 'redirect-check') {

                $log_message = sprintf('[%s]' . _('Check Redirects'), DomainMOD\Format::toUpper(_('Start')));
                $log->notice($log_message, $log_extra);

                $redirect_check = new DomainMOD\RedirectCheck($pdo);
                $schedule->isRunning($id);
                $redirect_summary = $redirect_check->run(true);
                $schedule->finishTask($id, $started);

                $log_message = sprintf('[%s]' . _('Check Redirects'), DomainMOD\Format::toUpper(_('End')));
                $log->notice($log_message, $redirect_summary);

                if ($redirect_check->wasSwitchedOff()) {
                    // Turned off in System Settings, the task contacts nothing (see RedirectCheck::run())
                    $_SESSION['s_message_warning'] .= _('The Redirect check is turned off in System Settings, so nothing was checked.') . '<BR>';
                } elseif ($redirect_check->tooShort()) {
                    $_SESSION['s_message_danger'] .= _("PHP's time limit is too short for this task to check a domain, so nothing was checked.") . '<BR>';
                } elseif ($redirect_check->lockWasBusy()) {
                    $_SESSION['s_message_warning'] .= _('Another redirect check was running, so nothing was checked. Try again in a moment.') . '<BR>';
                } elseif ($redirect_summary['checked'] === 0) {
                    $redirect_task = $schedule->getTask($id);
                    $_SESSION['s_message_success'] .= DomainMOD\RedirectCheck::nothingDueMessage(DomainMOD\RedirectCheck::nextDue($pdo), $redirect_task, $schedule);
                } else {
                    $_SESSION['s_message_success'] .= _('Redirects Checked') . '<BR>'
                        . sprintf(ngettext('%s domain checked.', '%s domains checked.', $redirect_summary['checked']), number_format($redirect_summary['checked'])) . '<BR>'
                        . sprintf(ngettext('%s redirect working.', '%s redirects working.', $redirect_summary['passed']), number_format($redirect_summary['passed'])) . '<BR>'
                        . sprintf(ngettext('%s redirect used the wrong redirect type.', '%s redirects used the wrong redirect type.', $redirect_summary['wrong_type']), number_format($redirect_summary['wrong_type'])) . '<BR>'
                        . sprintf(ngettext("%s redirect not working.", "%s redirects not working.", $redirect_summary['failed']), number_format($redirect_summary['failed'])) . '<BR>'
                        . sprintf(ngettext("%s check couldn't finish and will be tried again.", "%s checks couldn't finish and will be tried again.", $redirect_summary['retried']), number_format($redirect_summary['retried'])) . '<BR>';
                }
                if ($redirect_check->hadConflict()) {
                    $_SESSION['s_message_warning'] .= _("Someone else was changing a domain at the same time, so a redirect check's result wasn't saved.") . '<BR>';
                }

            }

        } finally {

            // The session is taken back even if letting go of the task's lock throws
            try {
                $schedule->releaseTaskLock($id);
            } finally {
                DomainMOD\SessionLock::reacquire();
            }

        }

    }

} else {

    if (DEMO_INSTALLATION == true) {

        $_SESSION['s_message_danger'] .= _('Tasks Disabled in Demo Mode') . '<BR>';

    } else {

        $_SESSION['s_message_success'] .= _('Task Run') . '<BR>';

    }

}

// An htmx Run Now gets the task's details back with the result in them, instead of a redirect
$task = $schedule->getTask($id);
if ($system->isHtmxRequest() && $task) {
    $messages = $system->htmxTaskResult();
    echo $schedule->taskRow($task, $messages);
    exit;
}

header("Location: index.php");
exit;
