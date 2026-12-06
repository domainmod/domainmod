<?php
/**
 * /tests/Unit/AuditTrailAdminTest.php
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
use DomainMOD\Scheduler;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Time;
use DomainMOD\TwoFactor;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The audit trail on the administrator's pages (AUDIT-TRAIL-PLAN.local.md): System Settings and its separate forms,
 * System Defaults, the Debug Log switch, users, Reset Password, Reset MFA, and the Task Scheduler record their changes
 * with source admin, inside the transactions their changes run in, and the session and messages follow the commit
 */
#[RunTestsInSeparateProcesses]
class AuditTrailAdminTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('DB_NAME')) define('DB_NAME', 'domainmod_test');
        $_SESSION = array('s_user_id' => 1);
        ChangeHistory::forgetAvailability();
    }

    private static function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    // A connection whose Change History is available, with $answers matched first
    private function historyPdo(array $answers = array())
    {
        return new class($answers + array(
            'SELECT source, `action`' => array(array(array('source' => 'system', 'action' => 'history_started'))),
            'INFORMATION_SCHEMA.TABLES' => array(array(array('count' => 1))),
            'SELECT username FROM users' => array(array(array('username' => 'admin'))),
            'SELECT DISTINCT item_type, item_id' => array(array(array('count' => 1))))) extends RecordingPdo {
            public function lastInsertId(?string $name = null): string|false
            {
                return '9';
            }
        };
    }

    private function markers(RecordingPdo $pdo)
    {
        return array_values(array_filter(array_map(function ($entry) {
            return in_array($entry['sql'], array('START TRANSACTION', 'COMMIT', 'ROLLBACK'), true) ? $entry['sql'] : null;
        }, $pdo->log)));
    }

    // Each page's save runs in a transaction with its Change History action (source admin), and its session values and
    // success message come only after the commit
    public function testTheSettingsPagesRecordAndThenSetTheSession()
    {
        foreach (array('admin/settings/index.php' => "\$_SESSION['s_system_full_url'] = \$new_full_url;",
                     'admin/defaults/index.php' => "\$_SESSION['s_system_default_dns'] = \$new_default_dns;",
                     'admin/users/edit.php' => "\$_SESSION['s_default_timezone'] = \$new_timezone;") as $path => $session) {
            $page = self::source($path);
            $this->assertStringContainsString('->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION[\'s_user_id\'])', $page, $path);
            $commit = strpos($page, 'commit();', strpos($page, '$history_op->finish();'));
            $this->assertNotFalse($commit, $path);
            $this->assertLessThan(strpos($page, $session), $commit, $path);
        }
        $settings = self::source('admin/settings/index.php');
        // The SMTP password is captured with the rest, as a secret (ChangeHistory::SECRET), and the retention and Watch
        // List forms record their own columns
        $this->assertStringContainsString("'smtp_username', 'smtp_password', 'expiration_days'", $settings);
        $this->assertStringContainsString("array('history_retention_months'));", $settings);
        $this->assertStringContainsString("array('use_watch_list'));", $settings);
        // (and from 5.0.0, Password Sign-In's own form, see SSO-PLAN.local.md)
        $this->assertStringContainsString("array('password_sign_in_admins_only'));", $settings);
        // (and from 5.01.0, the Domain Health checks' own form, see DOMAIN-HEALTH-PLAN.local.md)
        $this->assertStringContainsString("array('health_checks'));", $settings);
        // (and from 5.01.0, the Calendar Feeds switch's own form, see ICAL-EXPIRY-FEED-PLAN.local.md)
        $this->assertStringContainsString("array('allow_calendar_feeds'));", $settings);
        $this->assertSame(6, substr_count($settings, "\$history_op->capture('setting', "));
        $this->assertSame(6, substr_count($settings, '$history_op->finish();'));
        $this->assertContains('smtp_password', ChangeHistory::SECRET['setting']);
        $this->assertArrayNotHasKey('smtp_password', ChangeHistory::FIELDS['setting']);

        foreach (array('debug/on/index.php', 'debug/off/index.php') as $path) {
            $this->assertStringContainsString("\$history_op->capture('setting', \$pdo->query(\"SELECT id FROM settings FOR UPDATE\")->fetchAll(PDO::FETCH_COLUMN), array('debug_mode'));", self::source($path), $path);
        }
    }

    // Adding a user records the user and their settings row, and deleting one records a delete row for each
    public function testUsersAreAddedAndDeletedWithTheirSettings()
    {
        $add = self::source('admin/users/add.php');
        $this->assertStringContainsString("\$history_op->created('user', \$temp_user_id);", $add);
        $this->assertStringContainsString("\$history_op->created('user_set', \$pdo->lastInsertId('id'));", $add);
        $edit = self::source('admin/users/edit.php');
        $this->assertLessThan(strpos($edit, 'DELETE FROM user_settings'), strpos($edit, "\$history_op->deleting('user_set', \$history_settings_ids);"));
        $this->assertLessThan(strpos($edit, 'DELETE FROM users'), strpos($edit, "\$history_op->deleting('user', array(\$uid));"));
        // A Save captures only the columns it writes
        $this->assertStringContainsString("\$history_fields = array('first_name', 'last_name', 'username', 'email_address', 'admin', 'read_only', 'active');", $edit);
        // and, from 5.0.0, single sign-on's two columns (see SSO-PLAN.local.md)
        $this->assertStringContainsString("array_merge(\$history_fields, array('password_sign_in', 'sso_allowed'))", $edit);
        $this->assertStringContainsString("\$history_op->capture('user', array(\$uid), \$history_fields);", $edit);
        $this->assertStringContainsString("array('default_language', 'default_currency', 'default_timezone', 'expiration_emails'));", $edit);
    }

    // Require MFA for All Users is recorded on System Settings inside TwoFactor::setRequired()'s own transaction, and
    // the stamps it rotates aren't
    public function testRequiringMfaRecordsTheSettingOnly()
    {
        $pdo = $this->historyPdo(array(
            'FROM users' . "\n" . '            WHERE id = :user_id' => array(array(array('id' => 1, 'username' => 'admin',
                'email_address' => 'a@example.com', 'first_name' => 'A', 'last_name' => 'B', 'password' => 'the hash',
                'active' => '1', 'admin' => '1', 'read_only' => '0', 'secret' => 'raw:X', 'stamp' => 'the stamp'))),
            'SELECT id FROM settings FOR UPDATE' => array(array(array('id' => 1))),
            'FROM settings AS i' => array(array(array('item_id' => 1, 'item_name' => '', 'item_fee_id' => 0, 'v0' => 0)),
                array(array('item_id' => 1, 'item_name' => '', 'item_fee_id' => 0, 'v0' => 1))),
            "WHERE two_factor_secret = ''" => array(array(array('id' => 2)))));
        $two_factor = Instance::withoutConstructor(TwoFactor::class, array('pdo' => $pdo, 'time' => new Time()));
        $this->assertSame('ok', $two_factor->setRequired(1, 'the hash', 'the stamp', true));

        $rows = $pdo->statementsWith('INSERT INTO change_history');
        $this->assertCount(1, $rows);
        $values = array_values($rows[0]['params']);
        $this->assertSame(array('setting', 1, '', 'update', 'two_factor_required', '0', '1'), array_slice($values, 1, 7));
        $this->assertSame(array('admin', 1), array_slice($values, 15, 2));
        $this->assertSame(array('START TRANSACTION', 'COMMIT'), $this->markers($pdo));
    }

    // An administrator's Reset MFA is a "reset" event on the user's item, by the administrator
    public function testResettingAUsersMfaIsAnEvent()
    {
        $user = function ($id, $username, $secret) {
            return array('id' => $id, 'username' => $username, 'email_address' => 'x@example.com', 'first_name' => 'X',
                'last_name' => 'Y', 'password' => 'the hash', 'active' => '1', 'admin' => $id === 1 ? '1' : '0',
                'read_only' => '0', 'secret' => $secret, 'stamp' => 'the stamp');
        };
        $pdo = $this->historyPdo(array(
            'FROM users' . "\n" . '            WHERE id = :user_id' => function ($sql, $params) use ($user) {
                return array((int) $params['user_id'] === 1 ? $user(1, 'admin', 'raw:A') : $user(8, 'jo', 'raw:B'));
            },
            'FROM users AS i' => array(array(array('id' => 8, 'name' => 'X Y (jo)')))));
        $two_factor = Instance::withoutConstructor(TwoFactor::class, array('pdo' => $pdo, 'time' => new Time()));
        $result = $two_factor->adminReset(1, 'the hash', 'the stamp', 8);
        $this->assertSame('jo', $result['username']);

        $rows = $pdo->statementsWith('INSERT INTO change_history');
        $this->assertCount(1, $rows);
        $values = array_values($rows[0]['params']);
        $this->assertSame(array('user', 8, 'X Y (jo)', 'update', 'two_factor', '', 'reset'), array_slice($values, 1, 7));
        $this->assertSame(array('admin', 1), array_slice($values, 15, 2));
    }

    // Enable All and Disable All record one action per task, each inside the task's lock and its own transaction, named
    // for the page's button
    public function testChangeAllRecordsOneActionPerTask()
    {
        $reads = array();
        $pdo = $this->historyPdo(array(
            'WHERE active =' => array(array(array('id' => 3), array('id' => 4))),
            'GET_LOCK' => array(array(array('lock' => '1'))),
            'FROM scheduler AS i' => function ($sql, $params) use (&$reads) {
                preg_match('/IN \((\d+)\)/', $sql, $match);
                $id = (int) $match[1];
                $reads[$id] = ($reads[$id] ?? 0) + 1;
                return array(array('item_id' => $id, 'item_name' => 'Task ' . $id, 'item_fee_id' => 0, 'v0' => $reads[$id] === 1 ? 1 : 0));
            },
            'UPDATE scheduler' => array(array(array('changed' => 1)))));
        $scheduler = Instance::withoutConstructor(Scheduler::class, array('deeb' => (object) array('cnxx' => $pdo)));
        $this->assertSame(array('changed' => 2, 'running' => 0, 'skipped' => 0), $scheduler->disableAll(1));
        // Each UPDATE turns off its own task
        $this->assertSame(array(3, 4), array_map(function ($update) {
            return (int) $update['params']['id'];
        }, $pdo->statementsWith('UPDATE scheduler')));

        $this->assertSame(array('START TRANSACTION', 'COMMIT', 'START TRANSACTION', 'COMMIT'), $this->markers($pdo));
        $operations = $pdo->statementsWith('INSERT INTO change_operations');
        $this->assertCount(2, $operations);
        foreach ($operations as $operation) {
            $this->assertSame(array('admin', 'task_disable_all', 1), array($operation['params']['source'], $operation['params']['action'],
                $operation['params']['user_id']));
        }
        $rows = $pdo->statementsWith('INSERT INTO change_history');
        $this->assertSame(array(3, 4), array_map(function ($row) {
            return array_values($row['params'])[2];
        }, $rows));
        // Each task's capture is taken after its lock and before its UPDATE
        $log = array_column($pdo->log, 'sql');
        $lock = array_search(true, array_map(function ($sql) {
            return strpos($sql, 'GET_LOCK') !== false;
        }, $log), true);
        $capture = array_search(true, array_map(function ($sql) {
            return strpos($sql, 'FROM scheduler AS i') !== false;
        }, $log), true);
        $update = array_search(true, array_map(function ($sql) {
            return strpos($sql, 'UPDATE scheduler') !== false;
        }, $log), true);
        $this->assertLessThan($capture, $lock);
        $this->assertLessThan($update, $capture);

        $page = self::source('admin/scheduler/update.php');
        $this->assertSame(3, substr_count($page, '$history_task_save($stmt, '));
        $this->assertStringContainsString("\$history_before = \$history_op->capture('task', array(\$id), \$fields);", $page);
    }

} //@formatter:on
