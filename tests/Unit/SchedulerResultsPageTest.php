<?php
/**
 * /tests/Unit/SchedulerResultsPageTest.php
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

use DomainMOD\ScheduledTask;
use DomainMOD\Scheduler;
use DomainMOD\System;
use DomainMOD\TaskResult;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Time;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Task results on the Task Scheduler page (the result line under each task's last run, see Scheduler::resultLine()) and
 * the Dashboard's warning about tasks that keep failing (Scheduler::failureAlert()), with its dismissal, and the page
 * changes that come with them: the result columns read only from 5.01.0, the paused raise, and a schedule change
 * recording an abandoned attempt first and clearing any retry. WEB_ROOT is a constant, so each test runs in its own
 * process.
 */
#[RunTestsInSeparateProcesses]
class SchedulerResultsPageTest extends TestCase
{
    // 2026-11-28 15:00 UTC, which is 10:00 in New York
    const NOW = 1795878000;

    protected function setUp(): void
    {
        define('SOFTWARE_TITLE', 'DomainMOD');
        define('WEB_ROOT', '/dm');
        $_SESSION = array('s_csrf_token' => 't0k3n', 's_default_timezone' => 'America/New_York');
    }

    // A working run says so under its time, and a busy one says it was skipped
    public function testAWorkingOrBusyRunSaysSo()
    {
        $this->assertStringContainsString('<div class="small text-body-secondary">Done</div>', $this->line(array('last_result' => 'success')));
        // The result's lines are in one box, which wraps a long error (see SchedulerTableTest)
        $this->assertSame('<div class="domainmod-task-result"><div class="small text-body-secondary">Done</div></div>', $this->line(array('last_result' => 'success')));
        $this->assertStringContainsString('<div class="small text-body-secondary">Nothing to do</div>', $this->line(array('last_result' => 'nothing')));
        $this->assertStringContainsString('Skipped, since DomainMOD was busy.', $this->line(array('last_result' => 'busy')));
        // and the row has it in its Last Run cell
        $row = $this->results()->taskRow($this->task(array('last_result' => 'success')), '', self::NOW);
        $start = strpos($row, 'data-label="Last Run"');
        $this->assertStringContainsString('Done', substr($row, $start, strpos($row, '</td>', $start) - $start));
        // Before the update (no result columns read), the cell is as it was
        $this->assertSame('', $this->results(false)->resultLine($this->task(array('last_result' => 'success')), self::NOW));
        $this->assertSame('', $this->results()->resultLine($this->task(), self::NOW));
    }

    // A failure is a line in the danger colour, with a decorative icon, the result, and the error, escaped
    public function testAFailureShowsItsError()
    {
        $error = ScheduledTask::encodeError(array('code' => 'dw', 'case' => 'refused', 'names' => array('East & West')));
        $line = $this->line(array('last_result' => 'failed', 'last_error' => $error, 'failures' => 1));
        $this->assertStringContainsString('<div class="small text-danger-emphasis"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> <span class="fw-semibold">Failed</span>', $line);
        $this->assertStringContainsString('East &amp; West', $line);
        $this->assertStringNotContainsString('East & West', $line);
        // The error is in the box that wraps it, with the rest of the result
        $this->assertSame('<div class="domainmod-task-result"><div class="small text-danger-emphasis"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> '
            . '<span class="fw-semibold">Failed</span></div><div class="small text-danger-emphasis">The Data Warehouse wasn&#039;t rebuilt, since the destinations of these servers aren&#039;t allowed: East &amp; West.</div></div>', $line);
        // The first failure has no count
        $this->assertStringNotContainsString('in a row', $line);

        $line = $this->line(array('last_result' => 'interrupted', 'last_error' => '{"code":"interrupted"}', 'failures' => 1));
        $this->assertStringContainsString('<span class="fw-semibold">Stopped part-way</span></div><div class="small text-danger-emphasis">It stopped part-way, probably because', $line);
    }

    // From the second failure on, the count and the last successful run, or that it hasn't worked since the update
    public function testRepeatedFailuresShowTheCountAndTheLastSuccess()
    {
        $line = $this->line(array('last_result' => 'failed', 'last_error' => '{"code":"conflict"}', 'failures' => 3,
            'last_success' => '2026-11-28 12:00:00'));
        $this->assertStringContainsString('Failed 3 times in a row. Last successful run: ', $line);
        $this->assertStringContainsString('Today', $line);

        $line = $this->line(array('last_result' => 'failed', 'last_error' => '{"code":"conflict"}', 'failures' => 2,
            'last_success' => '1970-01-01 00:00:00'));
        $this->assertStringContainsString("Failed 2 times in a row. It hasn&#039;t run successfully since the update.", $line);
    }

    // The expiry email's users left for its retry get their own line, under any failure
    public function testThePendingLine()
    {
        $retry = array('retries' => 1, 'scheduled_for' => '2026-12-07 07:00:00');
        $line = $this->line($retry + array('last_result' => 'success', 'last_error' => ScheduledTask::encodeError(array(), 2)));
        $this->assertStringContainsString('Done', $line);
        $this->assertStringContainsString('Waiting to send the expiration email to 2 users.', $line);
        $line = $this->line($retry + array('last_result' => 'failed', 'failures' => 1,
            'last_error' => ScheduledTask::encodeError(array('code' => 'email_failed', 'failed' => 1, 'recipients' => 3), 1)));
        $this->assertLessThan(strpos($line, 'Waiting to send'), strpos($line, "couldn&#039;t be sent to 1 of 3 users"));
        // A change of run time clears the retry, so the users wait for the next scheduled email
        $line = $this->line(array('last_result' => 'success', 'retries' => 0, 'scheduled_for' => '1970-01-01 00:00:00',
            'last_error' => ScheduledTask::encodeError(array(), 2)));
        $this->assertStringContainsString('included in the next scheduled email', $line);
        $this->assertStringNotContainsString('Waiting to send', $line);
        // So does turning the task off, since it can't retry while it's off
        $line = $this->line($retry + array('active' => '0', 'last_result' => 'success', 'last_error' => ScheduledTask::encodeError(array(), 2)));
        $this->assertStringContainsString('included in the next scheduled email', $line);
        $this->assertStringNotContainsString('Waiting to send', $line);
    }

    // The Dashboard's warning names each task that keeps failing, by its translated name, with the page and the guide
    public function testTheFailureWarning()
    {
        $alert = $this->alerting(array($this->failing('domain-refresh', 3)))->failureAlert(true);
        $this->assertStringContainsString('A scheduled task keeps failing: Refresh Domains', $alert);
        $this->assertStringContainsString("The Task Scheduler page shows each task&#039;s error.", $alert);
        $this->assertStringContainsString('<a href="/dm/admin/scheduler/">Task Scheduler</a>', $alert);
        $this->assertStringContainsString('https://domainmod.org/docs/userguide/administration/#task-scheduler', $alert);
        $this->assertStringContainsString('data-domainmod-dismiss-kind="failures"', $alert);
        $this->assertStringContainsString('data-domainmod-dismiss-url="/dm/admin/scheduler/dismiss-warning.php"', $alert);
        $this->assertStringContainsString('data-csrf-token="t0k3n"', $alert);

        $alert = $this->alerting(array($this->failing('domain-queue', 4), $this->failing('domain-refresh', 3)))->failureAlert(true);
        $this->assertStringContainsString('Some scheduled tasks keep failing: Domain Queue Processing and Refresh Domains', $alert);

        // The expiry email from its first failure, in a sentence of its own
        $alert = $this->alerting(array($this->failing('expiration-email', 1)))->failureAlert(true);
        $this->assertStringContainsString('The Send Expiration Email task failed.', $alert);
        $alert = $this->alerting(array($this->failing('expiration-email', 1), $this->failing('domain-refresh', 3)))->failureAlert(true);
        $this->assertStringContainsString('A scheduled task keeps failing: Refresh Domains', $alert);
        $this->assertStringContainsString('The Send Expiration Email task failed. The Task Scheduler page', $alert);

        // Not for anyone who isn't an administrator now, and nothing when nothing qualifies
        $this->assertSame('', $this->alerting(array($this->failing('domain-refresh', 3)))->failureAlert(false));
        $this->assertSame('', $this->alerting(array())->failureAlert(true));
    }

    // Closing it hides it for the same tasks and streaks, and a new task or streak shows it again
    public function testTheFingerprint()
    {
        $one = array($this->failing('domain-refresh', 3), $this->failing('ssl-queue', 3));
        $fingerprint = Scheduler::failureFingerprint($one);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fingerprint);
        $this->assertSame($fingerprint, Scheduler::failureFingerprint(array_reverse($one)));
        $this->assertStringContainsString('data-domainmod-dismiss-value="' . $fingerprint . '"', $this->alerting($one)->failureAlert(true));

        $_SESSION[Scheduler::FAILURE_WARNING_DISMISSED] = $fingerprint;
        $this->assertSame('', $this->alerting($one)->failureAlert(true));
        // A fourth task qualifying, or a new streak, changes it
        $more = array_merge($one, array($this->failing('watch-list', 3)));
        $this->assertNotSame('', $this->alerting($more)->failureAlert(true));
        $restarted = array($this->failing('domain-refresh', 3, '2026-11-28 14:00:00'), $this->failing('ssl-queue', 3));
        $this->assertNotSame($fingerprint, Scheduler::failureFingerprint($restarted));
        $this->assertSame($fingerprint, $this->alerting($one)->currentFailureFingerprint());
        $this->assertSame('', $this->alerting(array())->currentFailureFingerprint());
    }

    // The tasks it names: active ones with 3 failures or more, and the expiry email from its first, none before the update
    public function testTheFailingTasksQuery()
    {
        $pdo = new RecordingPdo(array('FROM scheduler' => array(array(array('slug' => 'domain-refresh', 'name' => 'x',
            'failures' => 3, 'failing_since' => '2026-11-28 10:00:00')))));
        $rows = Instance::withoutConstructor(ResultsPageScheduler::class, array('deeb' => (object) array('cnxx' => $pdo)))->failingTasks();
        $this->assertCount(1, $rows);
        $sql = preg_replace('/\s+/', ' ', $pdo->statementsWith('FROM scheduler')[0]['sql']);
        $this->assertStringContainsString("WHERE active = '1' AND (failures >= :alert_failures OR (slug = 'expiration-email' AND failures >= 1))", $sql);
        $this->assertSame(3, $pdo->statementsWith('FROM scheduler')[0]['params']['alert_failures']);

        $legacy = Instance::withoutConstructor(ResultsPageScheduler::class, array('deeb' => (object) array('cnxx' => $pdo)));
        $legacy->results = false;
        $this->assertSame(array(), $legacy->failingTasks());
    }

    // The Dashboard shows it by the request's live role, beside the stale warning, and the page reads the columns only
    // from 5.01.0 and says when the raise is paused
    public function testThePagesWiring()
    {
        $dashboard = $this->source('dashboard/index.php');
        $health = strpos($dashboard, "echo \$schedule->healthAlert('dashboard', \$show_getting_started);");
        $failures = strpos($dashboard, "echo \$schedule->failureAlert(\$system->authFlags()['admin'] === 1);");
        $this->assertNotFalse($health);
        $this->assertGreaterThan($health, $failures);

        $page = $this->source('admin/scheduler/index.php');
        $this->assertStringContainsString('($schedule->hasTaskResults() ? ", " . DomainMOD\\Scheduler::RESULT_COLUMNS : "")', $page);
        $this->assertStringContainsString('$raise_paused_until = $schedule->raisePausedUntil();', $page);
        $this->assertStringContainsString("_(\"A web run of cron.php was cut off with a 300-second time limit, so web runs keep your host's limit until %s. A cron job that runs cron.php from the command line has no time limit by default.\")", $page);
        $scheduler = $this->source('classes/DomainMOD/Scheduler.php');
        $this->assertStringContainsString('. ($this->hasTaskResults() ? ", " . self::RESULT_COLUMNS : "") . "', $scheduler);
    }

    // A schedule change records an abandoned attempt first (once the task's lock is had), and a new run time or turning a
    // task on clears any retry from 5.01.0, while turning it off keeps its result
    public function testScheduleChangesRecordTheAttemptFirst()
    {
        $update = $this->source('admin/scheduler/update.php');
        $lock = strpos($update, "if (in_array(\$a, array('u', 'e', 'd'), true) && !\$schedule->getTaskLock(\$id)) {");
        $recover = strpos($update, "if (in_array(\$a, array('u', 'e', 'd'), true)) \$schedule->recoverInterrupted(\$id);");
        $this->assertNotFalse($lock);
        $this->assertNotFalse($recover);
        $this->assertLessThan($recover, $lock);
        $this->assertLessThan(strpos($update, "if (\$a == 'u') {"), $recover);
        $this->assertSame(2, substr_count($update, '" . $clear_retry . "'));
        $this->assertStringContainsString("\$clear_retry = \$schedule->hasTaskResults() ? \",\n            retries = '0',\n            scheduled_for = '1970-01-01 00:00:00'\" : '';", $update);
        $disable = substr($update, strpos($update, "} elseif (\$a == 'd') {"));
        $this->assertStringNotContainsString('last_result', $disable);
        $this->assertStringNotContainsString('$clear_retry', $disable);
        // Enable All the same way, inside changeAll()
        $change_all = substr($this->source('classes/DomainMOD/Scheduler.php'), strpos($this->source('classes/DomainMOD/Scheduler.php'), 'protected function changeAll('));
        $change_all = substr($change_all, 0, strpos($change_all, 'public static function changeAllMessage('));
        $this->assertStringContainsString('$this->recoverInterrupted(', $change_all);
        $this->assertStringContainsString("retries = '0',", $change_all);
    }

    private function source($path)
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    private function line(array $fields)
    {
        return $this->results()->resultLine($this->task($fields), self::NOW);
    }

    private function task(array $fields = array())
    {
        return (object) array_merge(array(
            'id' => 3, 'name' => 'Send Expiration Email', 'description' => '', 'interval' => 'Daily',
            'expression' => '0 7 * * *', 'timezone' => 'America/New_York', 'last_run' => '2026-11-28 12:00:00',
            'last_duration' => ' (<em>2m 3s</em>)', 'next_run' => '2026-11-29 12:00:00', 'active' => '1',
            'slug' => 'expiration-email'), $fields);
    }

    private function failing($slug, $failures, $since = '2026-11-28 10:00:00')
    {
        return (object) array('slug' => $slug, 'name' => 'stored', 'failures' => $failures, 'failing_since' => $since);
    }

    private function results($results = true)
    {
        $schedule = Instance::withoutConstructor(ResultsPageScheduler::class, array('time' => new Time()));
        $schedule->results = $results;
        return $schedule;
    }

    private function alerting(array $rows)
    {
        $schedule = $this->results();
        $schedule->rows = $rows;
        return $schedule;
    }
}

// A Scheduler with or without the result columns, whose failing tasks are given, drawing with a System with no database
class ResultsPageScheduler extends Scheduler
{
    public $results = true;
    public $rows = null;

    public function hasTaskResults()
    {
        return $this->results;
    }

    public function failingTasks()
    {
        return $this->rows === null ? parent::failingTasks() : $this->rows;
    }

    protected function system()
    {
        return Instance::withoutConstructor(System::class);
    }
} //@formatter:on
