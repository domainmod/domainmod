<?php
/**
 * /admin/scheduler/index.php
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
$layout = new DomainMOD\Layout();
$schedule = new DomainMOD\Scheduler();
$time = new DomainMOD\Time();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-scheduler-main.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$pdo = $deeb->cnxx;
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php echo $schedule->healthAlert('scheduler'); ?>
<div class="domainmod-intro">
<p><?php
// TRANSLATORS: The first and second %s wrap the file name cron.php and must stay. The third %s is the software's name, DomainMOD.
echo sprintf(_('The Task Scheduler runs background jobs, such as emailing you about upcoming domain, hosting service, and SSL certificate renewals, from a cron job on your web server that runs %scron.php%s (in the root folder of %s) every 10 minutes.'), '<strong>', '</strong>', SOFTWARE_TITLE); ?>
<?php echo ' ' . sprintf(_('Using the Task Scheduler is optional, but %shighly%s recommended.'), '<em>', '</em>'); ?>
<?php echo ' ' . sprintf(_('To stop anyone else from running cron.php, you can give it a key in config.inc.php. See the %sUser Guide%s for details.'), '<a target="_blank" href="https://domainmod.org/docs/userguide/getting-started/#cron-job">', '</a>'); ?></p>
</div>
<?php
$result = $pdo->query("
        SELECT id, `name`, description, `interval`, expression, `timezone`, last_run, last_duration, next_run, active, slug" . ($schedule->hasTaskResults() ? ", " . DomainMOD\Scheduler::RESULT_COLUMNS : "") . "
        FROM scheduler
        ORDER BY sort_order ASC")->fetchAll();
$schedule->addChangeAllAction($layout, $result);

// cron.php's last run, which is left out when the time can't be read (such as while the database upgrade is waiting),
// rather than showing "Never", and the time zone the table's times are in
$cron_last_run = $schedule->getCronLastRun(); ?>
<div class="d-flex flex-wrap column-gap-4 row-gap-1 small text-body-secondary mb-2"><?php
    if ($cron_last_run !== null) {
        $cron_last_run_text = $time->toUserTimezone($cron_last_run, 'Y-m-d H:i', _('Never'));
        $cron_last_run_html = DomainMOD\Time::isUnset($cron_last_run) ? htmlspecialchars($cron_last_run_text, ENT_QUOTES, 'UTF-8') : $layout->ltr($cron_last_run_text); ?>
    <span><?php
        // TRANSLATORS: %s is the date and time cron.php last ran, such as 2026-11-28 10:00, or "Never".
        echo sprintf(htmlspecialchars(_('Last run of cron.php: %s'), ENT_QUOTES, 'UTF-8'), $cron_last_run_html); ?></span><?php
    }
    // A web run that was cut off with its raised time limit pauses the raise for a day (see Scheduler::raiseCronTimeLimit())
    $raise_paused_until = $schedule->raisePausedUntil();
    if ($raise_paused_until !== null) { ?>
    <span><?php
        // TRANSLATORS: %s is the date and time the longer time limit is tried again, such as 2026-11-28 10:00.
        echo sprintf(htmlspecialchars(_("A web run of cron.php was cut off with a 300-second time limit, so web runs keep your host's limit until %s. A cron job that runs cron.php from the command line has no time limit by default."), ENT_QUOTES, 'UTF-8'),
            $layout->ltr($time->toUserTimezone($raise_paused_until, 'Y-m-d H:i', ''))); ?></span><?php
    } ?>
    <span><?php
        // TRANSLATORS: %1$s is the user's time zone, such as America/Vancouver, and %2$s and %3$s go around the link to
        // the User Profile.
        echo sprintf(htmlspecialchars(_('Times are in your time zone (%1$s), which you can change in your %2$sUser Profile%3$s.'), ENT_QUOTES, 'UTF-8'), $layout->ltr($schedule->getZone($_SESSION['s_default_timezone'] ?? 'UTC')->getName()),
            '<a href="' . htmlspecialchars(WEB_ROOT . '/settings/profile/', ENT_QUOTES, 'UTF-8') . '">', '</a>'); ?></span>
</div>
<?php // One row per task, which stacks into a block per task on phones (see Scheduler::taskRow()) ?>
<div class="table-responsive">
<table class="table table-striped table-sm domainmod-stack-table domainmod-scheduler-table" role="table">
    <caption class="visually-hidden"><?php echo _('Tasks'); ?></caption>
    <thead role="rowgroup">
    <tr role="row">
        <th scope="col" role="columnheader"><?php echo _('Task'); ?></th>
        <th scope="col" role="columnheader"><?php echo _('Runs'); ?></th>
        <th scope="col" role="columnheader"><?php echo _('Last Run'); ?></th>
        <th scope="col" role="columnheader"><?php echo _('Next Run'); ?></th>
        <th scope="col" role="columnheader"><?php echo _('Actions'); ?></th>
        <th scope="col" role="columnheader"><?php echo _('On'); ?></th>
    </tr>
    </thead>
    <tbody role="rowgroup"><?php
    foreach ($result as $task) {
        echo $schedule->taskRow($task);
    } ?>
    </tbody>
</table>
</div>
<p class="text-body-secondary small mt-3 mb-0"><?php
// TRANSLATORS: The two %s wrap the link to the Task Scheduler section of the User Guide and must stay.
echo sprintf(_('See %sTask Scheduler%s in the User Guide for what each task does.'), '<a target="_blank" href="https://domainmod.org/docs/userguide/administration/#task-scheduler">', '</a>'); ?></p>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/scheduler-run-time.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/scheduler-switch.js'); ?>"></script>
</body>
</html>
