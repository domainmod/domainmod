<?php
/**
 * /tests/Unit/ScheduledTaskResultsTest.php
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
use DomainMOD\ConversionRatesTask;
use DomainMOD\CustomFieldSchema;
use DomainMOD\DataWarehouseTask;
use DomainMOD\DomainRefresh;
use DomainMOD\DomainRefreshTask;
use DomainMOD\DwBuild;
use DomainMOD\RedirectCheck;
use DomainMOD\RedirectCheckTask;
use DomainMOD\RestoreLock;
use DomainMOD\RestoreRecovery;
use DomainMOD\Scheduler;
use DomainMOD\ScheduledTask;
use DomainMOD\SslRefresh;
use DomainMOD\SslRefreshTask;
use DomainMOD\TaskContext;
use DomainMOD\TaskResult;
use DomainMOD\VersionCheckTask;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * Two tasks' results as the Task Scheduler records them (a Data Warehouse build that didn't get every server's data is
 * never retried in its slot, and its stored error reads as today's message, and conversion rates a lookup couldn't fetch
 * are a failure), and the named lock the custom field repair takes, which is now let go of however the repair ends,
 * since the scheduled run goes on to its next task on the same connection.
 */
class ScheduledTaskResultsTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('DB_NAME')) define('DB_NAME', 'domainmod_test');
        RestoreLock::$test_state = array('state' => 'held', 'flag' => false);
    }

    protected function tearDown(): void
    {
        RestoreLock::$test_state = null;
    }

    // A partial, refused (each of its cases), or unreadable build is a failure that isn't retried, and its stored error
    // reads as the build's own message, with an escaped server name read as typed
    public function testADataWarehouseBuildThatDidntFinishIsntRetried()
    {
        $builds = array(
            'partial' => array('case' => 'build', 'status' => 'partial', 'failed' => array('East &amp; West')),
            'refused' => array('case' => 'refused', 'names' => array('East &amp; West')),
            'refused, skipped' => array('case' => 'build', 'status' => 'refused', 'failed' => array(),
                'skipped' => array(array('East &amp; West', true)), 'stopped' => array()),
            'refused, stopped' => array('case' => 'build', 'status' => 'refused', 'failed' => array(),
                'skipped' => array(), 'stopped' => array(array('East &amp; West', false))),
            'unreadable' => array('case' => 'unreadable', 'names' => array('East &amp; West')));
        foreach ($builds as $label => $parts) {
            $status = explode(',', $label)[0];
            $task = new BuildStandInTask(array('status' => $status, 'message' => DwBuild::failureMessage($parts), 'parts' => $parts));
            $result = $task->run(new TaskContext(false, null));

            $this->assertSame(TaskResult::FAILED, $result->status, $label);
            $this->assertFalse($result->retry, $label);
            $this->assertSame('dw', $result->error['code'], $label);
            $text = ScheduledTask::errorText(ScheduledTask::encodeError($result->error));
            $this->assertSame(DwBuild::failureMessage($parts, false), $text, $label);
            $this->assertStringContainsString('East & West', $text, $label);
            // Run Now shows the build's own message
            $this->assertSame(array(array('danger', $task->build_result['message'])), $task->runNowMessages($result, false, new TaskContext(true, null)), $label);
        }

        $nothing = (new BuildStandInTask(array('status' => 'no-servers', 'message' => 'x')))->run(new TaskContext(false, null));
        $this->assertSame(TaskResult::NOTHING, $nothing->status);
        $worked = (new BuildStandInTask(array('status' => 'success', 'message' => 'x')))->run(new TaskContext(false, null));
        $this->assertSame(TaskResult::SUCCESS, $worked->status);
        $this->assertFalse((new DataWarehouseTask())->retryAfterException());
    }

    // Rates a lookup couldn't fetch for any user are a failure (retried) on a scheduled run, the run's converter setting
    // comes from the database, and no currencies at all is a failure of its own
    public function testConversionRatesThatCouldntBeFetchedAreAFailure()
    {
        $pdo = new RecordingPdo(array('FROM user_settings' => array(array(
            array('user_id' => 1, 'default_currency' => 'USD'), array('user_id' => 2, 'default_currency' => 'EUR')))));
        $task = new RatesStandInTask(array(1, 0));
        $result = $task->run(new TaskContext(false, $pdo));
        $this->assertSame(TaskResult::FAILED, $result->status);
        $this->assertSame('rates_failed', $result->error['code']);
        $this->assertTrue($result->retry);
        $this->assertSame(1, $result->fact('skipped'));
        $this->assertSame(array(array('USD', 1, true), array('EUR', 2, true)), $task->conversion->calls);

        // Every lookup working (an asking-price currency no fee uses is only logged, see Conversion::updateRates())
        $task = new RatesStandInTask(array(0, 0));
        $this->assertSame(TaskResult::SUCCESS, $task->run(new TaskContext(true, $pdo))->status);
        $this->assertSame(array(array('USD', 1, false), array('EUR', 2, false)), $task->conversion->calls);

        $none = (new RatesStandInTask(array()))->run(new TaskContext(false, new RecordingPdo()));
        $this->assertSame('no_currencies', $none->error['code']);
    }

    // The refresh tasks ask strictly whether the database has their tables, so an error fails the run instead of looking
    // like nothing to do
    public function testARefreshWhoseTablesCantBeCheckedFails()
    {
        foreach (array(array(DomainRefresh::class, DomainRefreshTask::class), array(SslRefresh::class, SslRefreshTask::class)) as $classes) {
            list($refresh, $task) = $classes;
            $refresh::resetScheduleAvailable();
            $pdo = new RecordingPdo(array('SELECT db_version' => new \PDOException('Lock wait timeout')));
            try {
                (new $task())->run(new TaskContext(false, $pdo));
                $this->fail($task . ' should throw');
            } catch (\PDOException $e) {
                $this->assertSame('Lock wait timeout', $e->getMessage());
            }
            $refresh::resetScheduleAvailable();
        }
    }

    // A partial restore that left a 5.0.0-shaped scheduler beside a 5.01.0 settings row gets the missing result columns
    // added with their defaults, keeping any that are there, and an older restored version is left to the upgrade
    public function testARestoreAddsTheMissingTaskResultColumns()
    {
        $present = array('settings.cron_raise_paused_until', 'user_settings.expiration_email_day');
        $pdo = new RecordingPdo(array("COLUMN_NAME = 'db_version'" => array(array(array(1))),
            'SELECT db_version FROM settings' => array(array(array('5.01.0'))),
            'FROM INFORMATION_SCHEMA.TABLES' => array(array(array('scheduler'), array('settings'), array('user_settings'))),
            'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT' => function ($sql, $params) use ($present) {
                return in_array($params['table_name'] . '.' . $params['column_name'], $present, true)
                    ? array(array('datetime', 'NO', '1970-01-01 00:00:00')) : array();
            }));
        RestoreRecovery::schedulerResultsCleanup($pdo);
        $altered = array_map(function ($entry) { return $entry['sql']; }, $pdo->statementsWith('ALTER TABLE'));
        $this->assertCount(9, $altered);
        $this->assertContains("ALTER TABLE `scheduler` ADD `last_result` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT ''", $altered);
        $this->assertContains("ALTER TABLE `scheduler` ADD `attempt_started` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'", $altered);
        $this->assertCount(0, $pdo->statementsWith('ADD `cron_raise_paused_until`'));

        $older = new RecordingPdo(array("COLUMN_NAME = 'db_version'" => array(array(array(1))),
            'SELECT db_version FROM settings' => array(array(array('5.0.0')))));
        RestoreRecovery::schedulerResultsCleanup($older);
        $this->assertCount(0, $older->statementsWith('ALTER TABLE'));

        // It runs in the restore's cleanup, and its columns match install/go.php's
        $cleanup = (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/RestoreRecovery.php');
        $this->assertStringContainsString("self::calendarFeedsCleanup(\$pdo);\n        self::schedulerResultsCleanup(\$pdo);", $cleanup);
        $install = (string) file_get_contents(DIR_ROOT . '/install/go.php');
        foreach (Scheduler::TASK_RESULT_COLUMNS as $task_result_column) {
            $this->assertStringContainsString('`' . $task_result_column[1] . '` ' . $task_result_column[2] . ',', $install, $task_result_column[1]);
        }
    }

    // Check Redirects finding its run lock held before it checked a domain is busy, so the task stays due and an open
    // failure stays open, with the same message for Run Now
    public function testRedirectsBlockedByAnotherCheckAreBusy()
    {
        $task = new RedirectsStandInTask(true, 0);
        $result = $task->run(new TaskContext(false, new RecordingPdo()));
        $this->assertSame(TaskResult::BUSY, $result->status);
        $this->assertSame('Another redirect check was running, so nothing was checked. Try again in a moment.', $result->fact('busy_message'));
        // Routine contention, so Run Now shows it as a warning (see TaskRunner::runNow())
        $this->assertSame('warning', $result->fact('busy_level'));
        $this->assertStringContainsString("array((string) \$result->fact('busy_level', 'danger'), htmlspecialchars((string) \$result->fact('busy_message', '')",
            (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/TaskRunner.php'));
        $this->assertStringContainsString("if (function_exists('ignore_user_abort')) ignore_user_abort(true);",
            (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/Scheduler.php'));

        $this->assertSame(TaskResult::SUCCESS, (new RedirectsStandInTask(true, 2))->run(new TaskContext(false, new RecordingPdo()))->status);
        $this->assertSame(TaskResult::NOTHING, (new RedirectsStandInTask(false, 0))->run(new TaskContext(false, new RecordingPdo()))->status);
    }

    // Run Now's version check says a newer version is available when it found one
    public function testTheVersionChecksRunNowMessageFollowsWhatItFound()
    {
        $task = new VersionStandInTask();
        $context = new TaskContext(true, new RecordingPdo());
        $this->assertSame(array(array('success', 'A new version is available.')),
            $task->runNowMessages(TaskResult::success(array(), array('available' => true)), null, $context));
        $this->assertSame(array(array('success', 'No Upgrade Available')),
            $task->runNowMessages(TaskResult::success(array(), array('available' => false)), null, $context));
    }

    // The custom field repair lets go of its lock when anything after taking it throws, before putting the wait back
    public function testTheCustomFieldRepairLetsGoOfItsLock()
    {
        $type = array_keys(ChangeHistory::ITEM_TYPES)[0];

        // The wait can't be read
        $pdo = new RecordingPdo(array('GET_LOCK' => array(array(array('got' => 1))),
            '@@SESSION.lock_wait_timeout' => new \PDOException('gone')));
        try {
            CustomFieldSchema::dropOrphans($pdo, $type);
            $this->fail('It should have thrown');
        } catch (\PDOException $e) {
        }
        $this->assertCount(1, $pdo->statementsWith('RELEASE_LOCK'));

        // The repair's own query fails: the lock goes first, then the wait is put back
        $pdo = new RecordingPdo(array('GET_LOCK' => array(array(array('got' => 1))),
            '@@SESSION.lock_wait_timeout' => array(array(array('wait' => 50))), 'SELECT field_name' => new \PDOException('gone')));
        try {
            CustomFieldSchema::dropOrphans($pdo, $type);
            $this->fail('It should have thrown');
        } catch (\PDOException $e) {
        }
        $sql = array_column($pdo->log, 'sql');
        $released = array_keys(array_filter($sql, function ($s) { return strpos($s, 'RELEASE_LOCK') !== false; }));
        $restored = array_keys(array_filter($sql, function ($s) { return strpos($s, 'SET SESSION lock_wait_timeout = 50') !== false; }));
        $this->assertCount(1, $released);
        $this->assertCount(1, $restored);
        $this->assertLessThan($restored[0], $released[0]);
    }
}

// The Data Warehouse task with a given build result
class BuildStandInTask extends DataWarehouseTask
{
    public $build_result;

    public function __construct(array $build_result)
    {
        $this->build_result = $build_result;
    }

    protected function build()
    {
        return $this->build_result;
    }
}

// The conversion task with a converter that skips the given number of rates for each user in turn
class RedirectsStandInTask extends RedirectCheckTask
{
    private $busy;
    private $checked;

    public function __construct($busy, $checked)
    {
        $this->busy = $busy;
        $this->checked = $checked;
    }

    protected function redirectCheck(\PDO $pdo)
    {
        $check = Instance::withoutConstructor(RedirectsStandInCheck::class);
        $check->busy = $this->busy;
        $check->checked = $this->checked;
        return $check;
    }
}

class RedirectsStandInCheck extends RedirectCheck
{
    public $busy = false;
    public $checked = 0;

    public function run($run_now = false)
    {
        return array('checked' => $this->checked, 'passed' => $this->checked, 'wrong_type' => 0, 'failed' => 0, 'retried' => 0);
    }

    public function lockWasBusy()
    {
        return $this->busy;
    }

    public function wasSwitchedOff()
    {
        return false;
    }

    public function tooShort()
    {
        return false;
    }

    public function hadConflict()
    {
        return false;
    }
}

class VersionStandInTask extends VersionCheckTask
{
    protected function system()
    {
        return new class {
            public function getUpgradeMessage()
            {
                return 'A new version is available.<BR>';
            }
        };
    }
}

class RatesStandInTask extends ConversionRatesTask
{
    public $conversion;

    public function __construct(array $skipped)
    {
        $this->conversion = new class($skipped) {
            public $skipped = 0;
            public $calls = array();
            private $per_user;

            public function __construct(array $per_user)
            {
                $this->per_user = $per_user;
            }

            public function updateRates($currency, $user_id, $from_cron, $budget)
            {
                $this->calls[] = array($currency, $user_id, $from_cron);
                $this->skipped = (int) array_shift($this->per_user);
            }
        };
    }

    protected function conversion()
    {
        return $this->conversion;
    }
} //@formatter:on
