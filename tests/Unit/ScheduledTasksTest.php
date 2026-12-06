<?php
/**
 * /tests/Unit/ScheduledTasksTest.php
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

use DomainMOD\ChangeHistory;
use DomainMOD\ScheduledTask;
use DomainMOD\ScheduledTasks;
use DomainMOD\Scheduler;
use DomainMOD\TaskResult;
use PHPUnit\Framework\TestCase;

/*
 * The Task Scheduler's registry (DomainMOD\ScheduledTasks): one class per seeded task, the turn tasks in their order, the
 * stored error codes as text that never holds an exception's message, and the result columns, the same in install/go.php
 * and the 5.01.0 update block.
 */
class ScheduledTasksTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('SOFTWARE_TITLE')) define('SOFTWARE_TITLE', 'DomainMOD');
    }

    // The result columns and their shapes, as both install/go.php and the update block add them
    const COLUMNS = array(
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

    // Every seeded slug (install/go.php and the update files) has a class with the same sort order, and every class has
    // a seed
    public function testEverySeededTaskHasAClass()
    {
        $seeds = array();
        $files = array_merge(array(DIR_ROOT . '/install/go.php'), glob(DIR_ROOT . '/_includes/updates/*.php'));
        foreach ($files as $file) {
            preg_match_all("/'([a-z]+(?:-[a-z]+)*)', '([0-9]+)', '[01]', '[01]'/", (string) file_get_contents($file), $found, PREG_SET_ORDER);
            foreach ($found as $seed) $seeds[$seed[1]] = (int) $seed[2];
        }
        ksort($seeds);
        $classes = array_map(function ($task) { return $task[1]; }, ScheduledTasks::TASKS);
        ksort($classes);
        $this->assertSame($classes, $seeds);

        foreach (ScheduledTasks::all() as $slug => $task) {
            $this->assertInstanceOf(ScheduledTask::class, $task, $slug);
            $this->assertSame($slug, $task->slug());
            $this->assertNotSame('', trim($task->name()), $slug);
            $this->assertNotSame('', trim($task->description()), $slug);
            $this->assertNotSame('', trim($task->logLabel()), $slug);
            $this->assertSame($task->name(), Scheduler::taskText($slug, 'name', 'stored'));
            $this->assertSame($task->description(), Scheduler::taskText($slug, 'description', 'stored'));
        }
        $this->assertNull(ScheduledTasks::forSlug('no-such-task'));
        $this->assertNull(ScheduledTasks::forSlug(array()));
        // An unknown slug keeps the stored text
        $this->assertSame('stored', Scheduler::taskText('no-such-task', 'name', 'stored'));
    }

    // The tasks that take turns are TURN_TASKS, in order, with the needs they always had
    public function testTheTurnTasks()
    {
        $this->assertSame(Scheduler::TURN_TASKS, ScheduledTasks::turnTasks());
        foreach (Scheduler::TURN_TASKS as $slug) {
            $this->assertSame(ScheduledTasks::forSlug($slug)->turnNeeds(), Scheduler::turnNeeds($slug), $slug);
        }
        $this->assertSame(\DomainMOD\SslFind::FIND_NEEDS, Scheduler::turnNeeds('ssl-find'));
        $this->assertSame(\DomainMOD\SslRefresh::REFRESH_NEEDS, Scheduler::turnNeeds('ssl-refresh'));
        $this->assertSame(0, Scheduler::turnNeeds('cleanup'));
    }

    // Every stored error code reads as text without a task class, and never holds an exception's message
    public function testEveryErrorCodeReadsAsText()
    {
        $secret = 'https://example.com/?key=SECRET-KEY-123';
        $exception = new \PDOException($secret);
        $exception->errorInfo = array('42S22', 1054, $secret);
        $errors = array(
            ScheduledTask::exceptionError($exception),
            ScheduledTask::exceptionError(new \TypeError($secret)),
            array('code' => 'conflict'), array('code' => 'interrupted'), array('code' => 'unknown_task'),
            array('code' => 'email_failed', 'failed' => 1, 'recipients' => 3),
            array('code' => 'email_failed', 'failed' => 0, 'recipients' => 3, 'unrecorded' => 2),
            array('code' => 'rates_failed'), array('code' => 'no_currencies'), array('code' => 'version_failed'),
            array('code' => 'dw', 'case' => 'refused', 'names' => array('East & West')), array('code' => 'something new'));
        foreach ($errors as $error) {
            $stored = ScheduledTask::encodeError($error);
            $text = ScheduledTask::errorText($stored);
            $this->assertNotSame('', $text, $stored);
            $this->assertStringNotContainsString('SECRET', $stored . $text);
        }
        $this->assertSame('It stopped with a database error (1054).', ScheduledTask::errorText(ScheduledTask::encodeError(ScheduledTask::exceptionError($exception))));
        $this->assertSame('It stopped with an unexpected error (TypeError).', ScheduledTask::errorText(ScheduledTask::encodeError(ScheduledTask::exceptionError(new \TypeError('x')))));
        $this->assertSame('', ScheduledTask::errorText(''));
        $this->assertSame('', ScheduledTask::errorText(null));
        $this->assertSame('', ScheduledTask::errorText('not json'));
        // A summary for a log line has the class and the driver's error number, never the message
        $this->assertSame('PDOException (1054)', ScheduledTask::exceptionSummary($exception));
    }

    // A pending count rides beside any error, and a list is kept short
    public function testThePendingNoteAndShortLists()
    {
        $stored = ScheduledTask::encodeError(array('code' => 'email_failed', 'failed' => 1, 'recipients' => 2), 1);
        $this->assertSame('Waiting to send the expiration email to 1 user.', ScheduledTask::pendingText($stored));
        $stored = ScheduledTask::encodeError(array(), 2, true);
        $this->assertSame("The expiration email wasn't sent to 2 users. They're included in the next scheduled email if they're still subscribed.",
            ScheduledTask::pendingText($stored));
        $this->assertSame('', ScheduledTask::pendingText(ScheduledTask::encodeError(array('code' => 'conflict'))));
        // A row whose retry was cleared (a change of run time) says the recipients wait for the next scheduled email
        $stored = ScheduledTask::encodeError(array(), 1);
        $this->assertSame("The expiration email wasn't sent to 1 user. They're included in the next scheduled email if they're still subscribed.",
            ScheduledTask::pendingText($stored, true));
        $this->assertStringContainsString("ScheduledTask::pendingText(\$last_error, Time::isUnset(\$task->scheduled_for ?? '') || (string) (\$task->active ?? '1') !== '1')",
            (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/Scheduler.php'));

        $names = array();
        for ($i = 1; $i <= 14; $i++) $names[] = 'server' . $i;
        $error = ScheduledTask::decodeError(ScheduledTask::encodeError(array('code' => 'dw', 'case' => 'refused', 'names' => $names)));
        $this->assertCount(10, $error['names']);
        $this->assertSame(4, $error['names_more']);
    }

    // A task's result as the runner and the page read it
    public function testTheResultShapes()
    {
        $this->assertTrue(TaskResult::success()->isWorking());
        $this->assertTrue(TaskResult::nothing()->isWorking());
        $this->assertTrue(TaskResult::busy()->isBusy());
        $failed = TaskResult::failed('rates_failed', array(), false, array('Skipped' => 1), array('skipped' => 1));
        $this->assertTrue($failed->isFailed());
        $this->assertFalse($failed->retry);
        $this->assertSame(array('code' => 'rates_failed'), $failed->error);
        $this->assertSame(1, $failed->fact('skipped'));
        $this->assertSame('x', $failed->fact('missing', 'x'));
        $this->assertTrue((new TaskResult(TaskResult::INTERRUPTED))->isFailed());
    }

    // The result columns are the same in install/go.php and the 5.01.0 update block, and the Change History never
    // records them
    public function testTheColumnsMatchTheUpdateAndTheInstaller()
    {
        $install = preg_replace('/\s+/', ' ', (string) file_get_contents(DIR_ROOT . '/install/go.php'));
        $draft = DIR_ROOT . '/.data/release/v5.01.0/v5.01.0-db/update-block.php';
        $updates = (string) file_get_contents(DIR_ROOT . '/_includes/updates/4.24.02-current.inc.php');
        $start = strpos($updates, "if (\$current_db_version === '5.0.0') {");
        $block = is_file($draft) ? (string) file_get_contents($draft) : ($start !== false ? substr($updates, $start) : '');
        $block = preg_replace('/\s+/', ' ', $block);
        $types = array('scheduler' => 'task', 'user_settings' => 'user_set', 'settings' => 'setting');

        foreach (self::COLUMNS as $column) {
            list($table, $name, $shape) = $column;
            $this->assertStringContainsString('`' . $name . '` ' . $shape . ',', $install, $name);
            if ($block !== '' && strpos($block, 'task_result_columns') !== false) {
                $this->assertStringContainsString("array('" . $table . "', '" . $name . "', \"" . $shape . ' AFTER ', $block, $name);
            }
            $this->assertContains($name, ChangeHistory::NEVER[$types[$table]], $name);
        }
        if (preg_match("/const SOFTWARE_VERSION = '([0-9.]+)';/", (string) file_get_contents(DIR_ROOT . '/_includes/software.inc.php'), $version)
            && version_compare($version[1], Scheduler::TASK_RESULTS_DB_VERSION, '>=')) {
            $this->assertStringContainsString('task_result_columns', $block);
        }
        $this->assertSame(implode(', ', array_slice(array_column(array_slice(self::COLUMNS, 0, 9), 1), 0, 9)), Scheduler::RESULT_COLUMNS);
    }

} //@formatter:on
