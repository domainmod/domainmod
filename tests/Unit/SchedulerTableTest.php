<?php
/**
 * /tests/Unit/SchedulerTableTest.php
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

use DomainMOD\Scheduler;
use DomainMOD\SslFind;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Time;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The Task Scheduler page (admin/scheduler/index.php) is one table, a row per task (Greg's choice, 2026-11-28, in place
 * of a card per task, see Scheduler::taskRow()), styled as Greg chose the same day: the task's name with its
 * description under it, how often it runs in lowercase ("Every 5 minutes", or "Daily at" with the run time menu for an
 * active daily task, which saves as soon as it's changed, see js/scheduler-run-time.js), its last run with how long it
 * took on the same line, its next run, both with "Today" or "Tomorrow" and no seconds, a small Run Now button, and last,
 * a switch per task, which turns it on or off (js/scheduler-switch.js). The rows have more room than table-sm gives.
 * The forms and links post what the cards' did.
 */
#[RunTestsInSeparateProcesses]
class SchedulerTableTest extends TestCase
{
    // 2026-11-28 15:00 UTC, which is 10:00 in New York
    const NOW = 1795878000;

    protected function setUp(): void
    {
        define('SOFTWARE_TITLE', 'DomainMOD');
        define('WEB_ROOT', '/dm');
        $_SESSION = array('s_csrf_token' => 't0k3n', 's_default_timezone' => 'America/New_York');
    }

    protected function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    protected function scheduler()
    {
        return Instance::withoutConstructor(Scheduler::class, array('time' => new Time()));
    }

    protected function task(array $fields = array())
    {
        return (object) array_merge(array(
            'id' => 3, 'name' => 'Send Expiration Email', 'description' => '', 'interval' => 'Daily',
            'expression' => '0 7 * * *', 'timezone' => 'America/New_York', 'last_run' => '2026-11-28 12:00:00',
            'last_duration' => ' (<em>2m 3s</em>)', 'next_run' => '2026-11-29 12:00:00', 'active' => '1',
            'slug' => 'expiration-email'), $fields);
    }

    protected function row(array $fields = array(), $messages = '')
    {
        return $this->scheduler()->taskRow($this->task($fields), $messages, self::NOW);
    }

    // A cell's HTML, found by its column's name
    protected function cell($html, $label)
    {
        $start = strpos($html, 'data-label="' . $label . '"');
        $this->assertNotFalse($start, $label);
        $end = strpos($html, '</t', $start);
        return substr($html, $start, $end - $start);
    }

    // The page: the short intro, the line with cron.php's last run and the time zone, then the table, with no cards
    public function testThePageIsOneTable()
    {
        $page = $this->source('admin/scheduler/index.php');
        $this->assertStringNotContainsString('taskCard', $page);
        $this->assertStringNotContainsString("_('Current Timestamp')", $page);
        $this->assertStringContainsString("_('The Task Scheduler runs background jobs, such as emailing you about upcoming domain, hosting service, and SSL certificate renewals, from a cron job on your web server that runs %scron.php%s (in the root folder of %s) every 10 minutes.')", $page);
        $this->assertStringContainsString("_('Using the Task Scheduler is optional, but %shighly%s recommended.')", $page);
        $this->assertStringContainsString('https://domainmod.org/docs/userguide/getting-started/#cron-job', $page);
        $this->assertStringContainsString("_('Last run of cron.php: %s')", $page);
        $this->assertStringContainsString("_('Times are in your time zone (%1\$s), which you can change in your %2\$sUser Profile%3\$s.')", $page);
        $this->assertStringContainsString("'<a href=\"' . htmlspecialchars(WEB_ROOT . '/settings/profile/', ENT_QUOTES, 'UTF-8') . '\">', '</a>');", $page);
        // cron.php's last run is still left out when it can't be read
        $this->assertStringContainsString('if ($cron_last_run !== null) {', $page);
        $this->assertStringContainsString('<table class="table table-striped table-sm domainmod-stack-table domainmod-scheduler-table" role="table">', $page);
        // The switch's column last, and no Status column, since the switch shows it
        $headings = '';
        foreach (array('Task', 'Runs', 'Last Run', 'Next Run', 'Actions', 'On') as $heading) {
            $headings .= "        <th scope=\"col\" role=\"columnheader\"><?php echo _('" . $heading . "'); ?></th>\n";
        }
        $this->assertStringContainsString("<tr role=\"row\">\n" . $headings . "    </tr>", $page);
        $this->assertStringNotContainsString("_('Status')", $page);
        $this->assertStringContainsString('echo $schedule->taskRow($task);', $page);
        // Disable All (or Enable All) stays in the page header, before the table
        $this->assertLessThan(strpos($page, '<table'), strpos($page, '$schedule->addChangeAllAction($layout, $result);'));
        // The warning stays at the top, and the scripts for the menus and switches load after the footer's
        $this->assertLessThan(strpos($page, 'domainmod-intro'), strpos($page, "\$schedule->healthAlert('scheduler')"));
        $this->assertStringContainsString("<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>\n<script src=\"<?php echo \$layout->assetUrl('js/scheduler-run-time.js'); ?>\"></script>\n<script src=\"<?php echo \$layout->assetUrl('js/scheduler-switch.js'); ?>\"></script>", $page);
        // Run Now sends the row back
        $this->assertStringContainsString('echo $schedule->taskRow($task, $messages);', $this->source('admin/scheduler/run.php'));
    }

    // An active daily task's row, cell by cell
    public function testAnActiveDailyTasksRow()
    {
        $html = $this->row();

        // The task's name first, and its switch last, after Run Now
        $this->assertStringStartsWith("<tr id=\"domainmod-task-3\" role=\"row\">\n            <th scope=\"row\" role=\"rowheader\"", trim($html));
        $this->assertStringContainsString("<span class=\"visually-hidden\">Working</span></span></div></td>\n            <td role=\"cell\" data-label=\"On\"><form method=\"post\" action=\"update.php\" class=\"domainmod-task-switch mb-0\">", $html);
        $this->assertLessThan(strpos($html, 'data-label="On"'), strpos($html, 'data-label="Actions"'));
        $this->assertStringEndsWith("</form></td>\n        </tr>", trim($html));
        // Each cell's content is one box, so it sits beside the cell's label when the row stacks on a phone
        $this->assertStringContainsString('<th scope="row" role="rowheader" class="fw-normal" data-label="Task"><div>', $html);
        $this->assertStringContainsString('<span class="fw-semibold" id="domainmod-task-3-name">Send Expiration Email</span>', $html);
        // The description shows under the name, small and muted, with no More toggle
        $this->assertStringContainsString("<div class=\"small text-body-secondary\">Emails everyone who&#039;s subscribed about upcoming domain, hosting service, and SSL certificate renewals.", $html);
        $this->assertStringNotContainsString('<details', $html);
        $this->assertStringNotContainsString('badge', $html);
        // The last run with its duration on the same line, muted, and the next run, in the user's zone, with no seconds
        $this->assertSame('data-label="Last Run"><div>Today <bdi dir="ltr">07:00</bdi> <span class="text-body-secondary">· <bdi dir="ltr">2m 3s</bdi></span></div>', $this->cell($html, 'Last Run'));
        $this->assertSame('data-label="Next Run"><div>Tomorrow <bdi dir="ltr">07:00</bdi></div>', $this->cell($html, 'Next Run'));
        // Run Now, small, as in the other compact tables, and the only button in the Actions cell
        $actions = $this->cell($html, 'Actions');
        // It posts the task's id with the session's token, since following a link never runs a task
        $this->assertStringContainsString('<form method="post" action="run.php" class="d-inline" hx-post="run.php" hx-target="#domainmod-task-3" hx-swap="outerHTML" hx-sync="this:drop"', $actions);
        $this->assertStringContainsString('<input type="hidden" name="csrf_token" value="t0k3n">', $actions);
        $this->assertStringContainsString('<input type="hidden" class="form-control" name="id" value="3">', $actions);
        $this->assertStringNotContainsString('hx-get', $actions);
        $this->assertStringContainsString('class="btn btn-sm btn-outline-secondary text-nowrap" data-domainmod-refocus', $actions);
        $this->assertStringNotContainsString('update.php', $actions);
        // No inline styles or scripts, for the CSP, and the old per-task note is gone
        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('The time is saved in your own time zone', $html);
    }

    // The switch posts what the Disable button did (Enable for a task that's off), named by the task's name, with the
    // button for when JavaScript is off (the script hides it)
    public function testTheSwitch()
    {
        $on = $this->cell($this->row(), 'On');
        $this->assertStringContainsString('<form method="post" action="update.php" class="domainmod-task-switch mb-0">', $on);
        $this->assertStringContainsString('<input type="hidden" name="csrf_token" value="t0k3n">', $on);
        $this->assertStringContainsString('<input type="hidden" class="form-control" name="a" value="d">', $on);
        $this->assertStringContainsString('<input type="hidden" class="form-control" name="id" value="3">', $on);
        $this->assertStringContainsString('<div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" id="domainmod-task-switch-3" aria-labelledby="domainmod-task-3-name" checked data-domainmod-task-switch></div>', $on);
        $this->assertStringContainsString('<button type="submit" class="btn btn-sm btn-outline-secondary mt-1" data-domainmod-switch-save>Disable</button>', $on);

        $off = $this->cell($this->row(array('active' => '0')), 'On');
        $this->assertStringContainsString('<input type="hidden" class="form-control" name="a" value="e">', $off);
        $this->assertStringContainsString('aria-labelledby="domainmod-task-3-name" data-domainmod-task-switch>', $off);
        $this->assertStringContainsString('data-domainmod-switch-save>Enable</button>', $off);

        // update.php still reads the same request, a=e or a=d with the task's id, posted by the form (never a link)
        $update = $this->source('admin/scheduler/update.php');
        $this->assertStringContainsString("\$a = \$_POST['a'] ?? '';", $update);
        $this->assertStringContainsString("\$id = (int) (\$_POST['id'] ?? 0);", $update);
    }

    // A task that can't run yet keeps its switch off and greyed out while it's off, with nothing to send
    public function testASwitchThatCantTurnOn()
    {
        $html = $this->scheduler()->taskSwitch('0', 9, 'domainmod-task-9-name', false);
        $this->assertSame('<div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" id="domainmod-task-switch-9" aria-labelledby="domainmod-task-9-name" disabled></div>', $html);
        // While it's on, it can still be turned off
        $this->assertStringContainsString('name="a" value="d"', $this->scheduler()->taskSwitch('1', 9, 'domainmod-task-9-name', false));
    }

    // The run time menu sits in the Runs cell after "Daily at", in a form that posts what the card's did, with Change
    // Time for when JavaScript is off (the script hides it)
    public function testTheRunTimeFormIsInTheRow()
    {
        $runs = $this->cell($this->row(), 'Runs');

        $this->assertStringContainsString('<form name="edit_task_form" method="post" action="update.php" class="domainmod-task-time">', $runs);
        $this->assertStringContainsString('<input type="hidden" name="csrf_token" value="t0k3n">', $runs);
        $this->assertStringContainsString('Daily at <select class="form-select form-select-sm w-auto" name="new_hour" id="domainmod-task-hour-3" aria-labelledby="domainmod-task-hour-3-label domainmod-task-3-name">', $runs);
        $this->assertStringContainsString('<span class="visually-hidden" id="domainmod-task-hour-3-label">Set Run Time</span>', $runs);
        $this->assertStringContainsString('<option value="07" dir="auto" selected>07:00</option>', $runs);
        $this->assertStringContainsString('<input type="hidden" class="form-control" name="a" value="u">', $runs);
        $this->assertStringContainsString('<input type="hidden" class="form-control" name="id" value="3">', $runs);
        $this->assertStringContainsString('<button type="submit" class="btn btn-sm btn-outline-secondary" data-domainmod-run-time-save>Change Time</button>', $runs);
        // Saved in this zone already, so there's no second time in the task's own zone
        $this->assertStringNotContainsString('(America/New_York)', $runs);
    }

    // A daily task saved in another zone shows the menu in the user's zone, and its own zone's time under it
    public function testADailyTaskInAnotherZone()
    {
        $html = $this->row(array('timezone' => 'UTC', 'expression' => '0 12 * * *'));

        $this->assertStringContainsString('<option value="07" dir="auto" selected>07:00</option>', $html);
        $this->assertStringContainsString('<div class="text-body-secondary small"><bdi dir="ltr">12:00 (UTC)</bdi></div>', $html);
    }

    // An inactive daily task has no menu, only "Daily at" and its time, and its switch is off
    public function testAnInactiveDailyTask()
    {
        $html = $this->row(array('active' => '0', 'next_run' => '1970-01-01 00:00:00'));

        $this->assertStringNotContainsString('edit_task_form', $html);
        $this->assertStringContainsString('data-label="Runs"><div>Daily at <bdi dir="ltr">07:00</bdi>', $html);
        $this->assertStringNotContainsString(' checked', $html);
        $this->assertSame('data-label="Next Run"><div>-</div>', $this->cell($html, 'Next Run'));
    }

    // A task that runs every few minutes has no time or menu, and one that never ran says Never, with no duration
    public function testATaskThatNeverRan()
    {
        $html = $this->row(array('id' => 1, 'slug' => 'domain-queue', 'interval' => 'Every 5 Minutes',
            'expression' => '*/5 * * * *', 'last_run' => '1970-01-01 00:00:00', 'last_duration' => ''));

        $this->assertStringNotContainsString('edit_task_form', $html);
        $this->assertStringContainsString('data-label="Runs"><div>Every 5 minutes', $html);
        $this->assertSame('data-label="Last Run"><div>Never</div>', $this->cell($html, 'Last Run'));
    }

    // The intervals in lowercase, with one minute in the singular, and an unknown one as intervalText() gives it
    public function testTheIntervalPhrases()
    {
        $this->assertSame('Every 5 minutes', Scheduler::intervalPhrase('Every 5 Minutes'));
        $this->assertSame('Every 10 minutes', Scheduler::intervalPhrase('Every 10 Minutes'));
        $this->assertSame('Every 1 minute', Scheduler::intervalPhrase('Every 1 Minutes'));
        $this->assertSame('Daily', Scheduler::intervalPhrase('Daily'));
        $this->assertSame('Weekly', Scheduler::intervalPhrase('Weekly'));
    }

    // Today and tomorrow in the user's zone (not UTC's), and any other day as the date and time, never with seconds
    public function testTheShortTimes()
    {
        $schedule = $this->scheduler();
        // 2026-11-29 03:00 UTC is still the 28th, 22:00, in New York
        $this->assertSame('Today <bdi dir="ltr">22:00</bdi>', $schedule->shortTime('2026-11-29 03:00:00', '-', self::NOW));
        $this->assertSame('Tomorrow <bdi dir="ltr">23:59</bdi>', $schedule->shortTime('2026-11-30 04:59:59', '-', self::NOW));
        $this->assertSame('<bdi dir="ltr">2026-11-30 00:00</bdi>', $schedule->shortTime('2026-11-30 05:00:00', '-', self::NOW));
        $this->assertSame('<bdi dir="ltr">2026-11-27 23:59</bdi>', $schedule->shortTime('2026-11-28 04:59:00', '-', self::NOW));
        $this->assertSame('Never', $schedule->shortTime('1970-01-01 00:00:00', 'Never', self::NOW));
    }

    // Run Now's result goes in the row's Task cell, above the name, and takes the focus
    public function testRunNowsResultIsInTheRow()
    {
        $html = $this->row(array(), '<div class="domainmod-message">Done</div>');

        $this->assertStringContainsString('<div data-domainmod-focus><div class="domainmod-message">Done</div></div>', $html);
        $this->assertLessThan(strpos($html, 'id="domainmod-task-3-name"'), strpos($html, 'data-domainmod-focus'));
    }

    // Find Missing SSL Certificates' row says, escaped, that cron.php's last run had too short a time limit while
    // cron.php's flag is set, with a domain's figure, and the row Run Now sends back with its own time limit message
    // leaves it out
    public function testTheTimeLimitNoteFollowsCronsFlag()
    {
        define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-scheduler-table-test-' . bin2hex(random_bytes(4)));
        mkdir(DIR_TEMP, 0700, true);
        $note = htmlspecialchars("PHP's time limit (max_execution_time) was too short for this task's last run from cron.php. It runs reliably with a limit of at least 54 seconds, or when cron.php runs from the command line, where PHP has no time limit by default.",
            ENT_QUOTES, 'UTF-8');
        $find = array('slug' => 'ssl-find', 'name' => 'Find Missing SSL Certificates');
        try {
            $this->assertStringNotContainsString('max_execution_time', $this->row($find));
            SslFind::noteTimeLimit(true);
            $this->assertStringContainsString('<p class="text-body-secondary small mb-0">' . $note . '</p>', $this->row($find));
            // only on its own row
            $this->assertStringNotContainsString('max_execution_time', $this->row());
            SslFind::$run_now_too_short = true;
            $this->assertStringNotContainsString('max_execution_time', $this->row($find));
        } finally {
            SslFind::$run_now_too_short = false;
            SslFind::noteTimeLimit(false);
            @rmdir(DIR_TEMP);
        }
    }

    // On phones a row header with a data-label stacks like the cells
    public function testRowHeadersStackOnPhones()
    {
        $css = $this->source('css/base.css');
        $this->assertStringContainsString(".domainmod-stack-table > tbody > tr > td,\n    .domainmod-stack-table > tbody > tr > th[data-label] {\n        display: grid;", $css);
        $this->assertStringContainsString(".domainmod-stack-table > tbody > tr > th[data-label]::before {\n        content: attr(data-label);", $css);
    }

    // A Run Now that fails (such as a read-only administrator's) puts its message in the row header (the task's name),
    // inside the box that holds its content, since a row holds only cells
    public function testAFailedRunNowsMessageStaysInARowsCell()
    {
        $footer = $this->source('_includes/layout/footer.inc.php');
        $this->assertStringContainsString("var cell = target.tagName === 'TR' ? (target.querySelector(':scope > th') || target.cells[0]) : null;", $footer);
        $this->assertStringContainsString("var holder = cell ? (cell.querySelector(':scope > div') || cell) : target;", $footer);
        $this->assertStringContainsString("holder.insertAdjacentElement('afterbegin', alert);", $footer);
    }

    // From 576px up, the rows have more room above and below, every cell starts at the top, and every column but the
    // task's (the first) stays on one line, apart from a task's last result
    public function testTheRowsHaveRoom()
    {
        $css = $this->source('css/base.css');
        $this->assertStringContainsString(".domainmod-scheduler-table > :is(thead, tbody) > tr > :is(th, td):not(:first-child) {\n        width: 1%;\n        white-space: nowrap;", $css);
        $this->assertStringContainsString(".domainmod-scheduler-table > :is(thead, tbody) > tr > :is(th, td) {\n        padding-inline: .75rem;\n    }", $css);
        $this->assertStringContainsString(".domainmod-scheduler-table > tbody > tr > :is(th, td) {\n        padding-block: .5rem;\n        vertical-align: top;\n    }", $css);
        // A task's last result wraps, capped at 16rem and less in a narrower box (the table's box is its container),
        // with the cap never under 5.5rem, and a time in it kept on one line. Only from 576px up, since the cells
        // already wrap when the rows stack on phones.
        $rules = array(
            ".table-responsive:has(> .domainmod-scheduler-table) {\n        container-type: inline-size;\n    }",
            ".domainmod-scheduler-table .domainmod-task-result {\n        inline-size: max-content;\n        min-inline-size: 100%;\n        max-inline-size: 16rem;\n        max-inline-size: clamp(5.5rem, 100cqi - 38rem, 16rem);\n        white-space: normal;\n        overflow-wrap: anywhere;\n    }",
            ".domainmod-scheduler-table .domainmod-task-result bdi {\n        white-space: nowrap;\n    }",
        );
        $media = strpos($css, "@media (min-width: 576px) {\n    .domainmod-scheduler-table > :is(thead, tbody) > tr > :is(th, td):not(:first-child) {");
        $this->assertNotFalse($media);
        foreach ($rules as $rule) {
            $this->assertSame(1, substr_count($css, $rule), $rule);
            $this->assertGreaterThan($media, strpos($css, $rule));
            $this->assertLessThan(strpos($css, "\n}\n", $media), strpos($css, $rule));
        }
    }

    // The menus' script: it hides Change Time, saves a changed menu by submitting its form, and finds the menus as
    // they're used, since Run Now swaps a whole row
    public function testTheRunTimeScript()
    {
        $script = $this->source('js/scheduler-run-time.js');
        $this->assertStringStartsWith("/**\n * /js/scheduler-run-time.js\n", $script);
        $this->assertStringContainsString("button.hidden = true;", $script);
        $this->assertStringContainsString("var menu_selector = 'form.domainmod-task-time select[name=\"new_hour\"]';", $script);
        $this->assertStringContainsString("menu.form.submit();", $script);
        $this->assertStringContainsString("document.addEventListener('change', function (event) {", $script);
        $this->assertStringContainsString("document.addEventListener('htmx:afterSettle'", $script);
        // Nothing is sent for the time the menu loaded with
        $this->assertStringContainsString("if (submitting || !menu.form || !changed(menu)) return;", $script);
        $this->assertStringNotContainsString('eval(', $script);
        $this->assertStringNotContainsString('.style', $script);
    }

    // The switches' script: it hides the Enable and Disable buttons, sends a changed switch's form, puts focus back on it
    // after the reload, and finds the switches as they're used, since Run Now swaps a whole row
    public function testTheSwitchScript()
    {
        $script = $this->source('js/scheduler-switch.js');
        $this->assertStringStartsWith("/**\n * /js/scheduler-switch.js\n", $script);
        $this->assertStringContainsString("root.querySelectorAll('[data-domainmod-switch-save]')", $script);
        $this->assertStringContainsString("button.hidden = true;", $script);
        $this->assertStringContainsString("var switch_selector = 'form.domainmod-task-switch input[data-domainmod-task-switch]';", $script);
        $this->assertStringContainsString("document.addEventListener('change', function (event) {", $script);
        $this->assertStringContainsString("document.addEventListener('htmx:afterSettle'", $script);
        // A second change while the first is sent, or a change back, sends nothing
        $this->assertStringContainsString("if (submitting || target.checked === target.defaultChecked) {", $script);
        $this->assertStringContainsString("saveSignal(target.id);\n        target.form.submit();", $script);
        $this->assertStringContainsString("if (control && control.matches('input[role=\"switch\"]')) control.focus();", $script);
        $this->assertStringNotContainsString('eval(', $script);
        $this->assertStringNotContainsString('.style', $script);
    }

} //@formatter:on
