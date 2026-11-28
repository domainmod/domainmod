<?php
/**
 * /tests/Unit/AuditTrailAccountTest.php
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
use DomainMOD\RecoveryCode;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Time;
use DomainMOD\TwoFactor;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The audit trail on a user's own pages (AUDIT-TRAIL-PLAN.local.md): Profile, User Defaults, Display Settings, the
 * Security page, and the emailed password reset record their changes on the user and user_set items with source account,
 * the password and two-factor changes as events in the transactions they already run in, and the header toggles stay
 * unrecorded (Greg's choice 2)
 */
#[RunTestsInSeparateProcesses]
class AuditTrailAccountTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('DB_NAME')) define('DB_NAME', 'domainmod_test');
        $_SESSION = array();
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
            'SELECT username FROM users' => array(array(array('username' => 'jo'))),
            'SELECT DISTINCT item_type, item_id' => array(array(array('count' => 1))),
            'FROM users AS i' => array(array(array('id' => 7, 'name' => 'Jo Smith (jo)'))))) extends RecordingPdo {
            public function lastInsertId(?string $name = null): string|false
            {
                return '9';
            }
        };
    }

    private function twoFactor($pdo)
    {
        $two_factor = $this->getMockBuilder(TwoFactor::class)->disableOriginalConstructor()->onlyMethods(array('isAvailableNow'))->getMock();
        $two_factor->method('isAvailableNow')->willReturn(true);
        $two_factor->pdo = $pdo;
        $two_factor->time = new Time();
        $two_factor->recovery = new RecoveryCode();
        return $two_factor;
    }

    // The history rows written, each as its bound values (operation id, type, id, name, change type, field, old, new, ...)
    private function historyRows(RecordingPdo $pdo)
    {
        return array_map(function ($entry) {
            return array_values($entry['params']);
        }, $pdo->statementsWith('INSERT INTO change_history'));
    }

    private function markers(RecordingPdo $pdo)
    {
        return array_values(array_filter(array_map(function ($entry) {
            return in_array($entry['sql'], array('START TRANSACTION', 'COMMIT', 'ROLLBACK'), true) ? $entry['sql'] : null;
        }, $pdo->log)));
    }

    public function testAPasswordChangeIsRecordedWithHowItHappened()
    {
        $pdo = $this->historyPdo();
        $this->assertTrue($this->twoFactor($pdo)->changePassword(7, function () {
            return true;
        }, 'email', 7));

        $rows = $this->historyRows($pdo);
        $this->assertCount(1, $rows);
        $this->assertSame(array('user', 7, 'Jo Smith (jo)', 'update', 'password_changed', '', 'changed'), array_slice($rows[0], 1, 7));
        // How it happened, and the event's detail code
        $this->assertSame('email', $rows[0][13]);
        $this->assertSame('event', $rows[0][14]);
        $this->assertSame(array('account', 7), array_slice($rows[0], 15, 2));
        $this->assertSame(array('START TRANSACTION', 'COMMIT'), $this->markers($pdo));
        // Nothing about the password itself is ever written
        $this->assertStringNotContainsString('password', implode(' ', array_column($pdo->statementsWith('INSERT INTO change_operations'), 'sql')));
    }

    public function testAnAdministratorsResetIsTheAdministratorsAction()
    {
        $pdo = $this->historyPdo();
        $this->twoFactor($pdo)->changePassword(7, function () {
            return true;
        }, 'admin', 1);
        $row = $this->historyRows($pdo)[0];
        $this->assertSame(array('admin', 1), array_slice($row, 15, 2));
        $this->assertSame(7, $row[2]);
        $this->assertSame('admin', $row[13]);
    }

    public function testAPasswordThatDidntChangeRecordsNothing()
    {
        $pdo = $this->historyPdo();
        $this->assertFalse($this->twoFactor($pdo)->changePassword(7, function () {
            return false;
        }));
        $this->assertSame(array(), $this->historyRows($pdo));
        $this->assertSame(array(), $pdo->statementsWith('DELETE FROM user_remembered_devices'));
    }

    // A history write that fails part-way rolls the new password back, and the exception stops the page before any email
    public function testAFailedHistoryWriteLeavesTheOldPassword()
    {
        $pdo = $this->historyPdo(array('INSERT INTO change_history' => new \PDOException('Failed')));
        $written = false;
        try {
            $this->twoFactor($pdo)->changePassword(7, function () use (&$written) {
                $written = true;
                return true;
            }, 'email', 7);
            $this->fail('The failed history write should be thrown');
        } catch (\PDOException $e) {
            $this->assertSame('Failed', $e->getMessage());
        }
        $this->assertTrue($written);
        $this->assertSame(array('START TRANSACTION', 'ROLLBACK'), $this->markers($pdo));

        // The emailed reset sends its email only after changePassword() returns
        $reset = self::source('reset.php');
        $change = strpos($reset, "}, 'email', \$result->id);");
        $this->assertNotFalse($change);
        $this->assertLessThan(strpos($reset, "require_once DIR_INC . '/email/send-new-password.inc.php';"), $change);
        $admin = self::source('admin/users/reset-password.php');
        $change = strpos($admin, "}, 'admin', (int) \$_SESSION['s_user_id']);");
        $this->assertNotFalse($change);
        $this->assertLessThan(strpos($admin, "require_once DIR_INC . '/email/send-new-password.inc.php';"), $change);
        $this->assertStringContainsString("}, 'self');", self::source('settings/security/index.php'));
    }

    // Two regenerations in a row are two actions with a row each, and a refused one writes nothing
    public function testEachRecoveryCodeRegenerationIsItsOwnEvent()
    {
        $pdo = $this->historyPdo(array('SELECT id, two_factor_last_step' => array(array(array('id' => 7, 'last_step' => 0)))));
        $two_factor = $this->twoFactor($pdo);
        $context = array('user_id' => 7, 'password_hash' => 'the hash', 'stamp' => 'the stamp', 'secret' => 'raw:X',
            'last_step' => 0, 'settings' => true);
        foreach (array(1, 2) as $run) {
            $result = $two_factor->inTransaction($context, 1700000000, false, function () use ($two_factor, $context) {
                return $two_factor->regenerateCodesIn($context);
            });
            $this->assertIsArray($result);
        }
        $rows = $this->historyRows($pdo);
        $this->assertCount(2, $rows);
        $this->assertSame(array('recovery_codes', '', 'regenerated'), array_slice($rows[0], 5, 3));
        $this->assertSame(array('START TRANSACTION', 'COMMIT', 'START TRANSACTION', 'COMMIT'), $this->markers($pdo));

        // The account changed since the attempt started: nothing is regenerated or recorded
        $pdo = $this->historyPdo(array('SELECT id, two_factor_last_step' => array(array())));
        $two_factor = $this->twoFactor($pdo);
        $this->assertSame('expired', $two_factor->inTransaction($context, 1700000000, false, function () use ($two_factor, $context) {
            return $two_factor->regenerateCodesIn($context);
        }));
        $this->assertSame(array(), $this->historyRows($pdo));
        $this->assertSame(array('START TRANSACTION', 'ROLLBACK'), $this->markers($pdo));

        // A change that records and is then refused leaves no action behind for the next one
        $pdo = $this->historyPdo(array('SELECT id, two_factor_last_step' => array(array(array('id' => 7, 'last_step' => 0)))));
        $two_factor = $this->twoFactor($pdo);
        $two_factor->inTransaction($context, 1700000000, false, function () use ($two_factor, $context) {
            $two_factor->regenerateCodesIn($context);
            return 'refused';
        });
        $two_factor->inTransaction($context, 1700000000, false, function () use ($two_factor, $context) {
            return $two_factor->regenerateCodesIn($context);
        });
        $this->assertCount(2, $pdo->statementsWith('INSERT INTO change_operations'));
        $this->assertSame(array('START TRANSACTION', 'ROLLBACK', 'START TRANSACTION', 'COMMIT'), $this->markers($pdo));
    }

    // Forget All Devices runs in a transaction and records its event only when it removed devices
    public function testForgettingDevicesRecordsOnlyWhenSomeWereRemoved()
    {
        $pdo = $this->historyPdo(array('DELETE d' => array(array())));
        $this->assertSame(0, $this->twoFactor($pdo)->forgetDevices(7, 'the hash', 'the stamp'));
        $this->assertSame(array(), $this->historyRows($pdo));
        $this->assertSame(array('START TRANSACTION', 'COMMIT'), $this->markers($pdo));

        $pdo = $this->historyPdo(array('DELETE d' => array(array(array('removed' => 1), array('removed' => 1)))));
        $this->assertSame(2, $this->twoFactor($pdo)->forgetDevices(7, 'the hash', 'the stamp'));
        $rows = $this->historyRows($pdo);
        $this->assertCount(1, $rows);
        $this->assertSame(array('devices_forgotten', '', 'forgotten'), array_slice($rows[0], 5, 3));
    }

    // Setting up an authenticator is "on" the first time, and a replacement while it stays on
    public function testSetupAndReplacementAreDifferentEvents()
    {
        $two_factor = self::source('classes/DomainMOD/TwoFactor.php');
        $save = substr($two_factor, strpos($two_factor, 'public function saveSecret('), 2500);
        $this->assertStringContainsString("\$this->recordEvent(\$context['user_id'], 'two_factor', 'on');", $save);
        $this->assertStringContainsString("\$this->recordEvent(\$context['user_id'], 'authenticator_replaced', 'replaced');", $save);
        $this->assertStringContainsString("\$two_factor->recordEvent(\$user_id, 'two_factor', 'off');", self::source('settings/security/index.php'));
        // The MFA key's storage-only rewrite at sign-in isn't an event
        $use = substr($two_factor, strpos($two_factor, 'public function useCode('), strpos($two_factor, 'protected function isContextLocked(') - strpos($two_factor, 'public function useCode('));
        $this->assertStringNotContainsString('recordEvent', $use);
    }

    // Profile, User Defaults, and Display Settings record every one of the user's settings rows on its own, with source
    // account, and set the session and the success message only after the commit
    public function testTheSettingsPagesRecordAndThenSetTheSession()
    {
        foreach (array('settings/profile/index.php' => "\$_SESSION['s_default_timezone'] = \$new_timezone;",
                     'settings/defaults/index.php' => "\$_SESSION['s_default_dns'] = \$new_default_dns;",
                     'settings/display/index.php' => "\$_SESSION['s_dark_mode'] = \$new_dark_mode;") as $path => $session) {
            $page = self::source($path);
            $this->assertStringContainsString('->start(DomainMOD\ChangeHistory::SOURCE_ACCOUNT, $_SESSION[\'s_user_id\'])', $page, $path);
            $this->assertStringContainsString("->capture('user_set', \$history_settings_ids", $page, $path);
            $this->assertStringContainsString("FROM user_settings\n", $page, $path);
            $commit = strpos($page, '$pdo->commit();');
            if ($commit === false) $commit = strpos($page, '$pdo->InTransaction()) $pdo->commit();');
            $this->assertNotFalse($commit, $path);
            $this->assertLessThan(strpos($page, $session), $commit, $path);
            $success = strpos($page, "\$_SESSION['s_message_success'] .=");
            $this->assertLessThan($success, $commit, $path);
        }
        $this->assertStringContainsString("->capture('user', array((int) \$_SESSION['s_user_id']), array('first_name', 'last_name', 'email_address'))",
            self::source('settings/profile/index.php'));
    }

    // Display Settings: the custom field display columns under their locks, by type and definition id with the field's
    // name, a box whose field changed since the form was drawn skipped, the dark mode as submitted, and the Getting
    // Started setting part of the same Save
    public function testDisplaySettingsRecordsEachCustomFieldsPreference()
    {
        $page = self::source('settings/display/index.php');
        $lock = strpos($page, 'DomainMOD\ChangeHistory::lockCustomFields($pdo, $display_type, 10)');
        $this->assertNotFalse($lock);
        $this->assertLessThan(strpos($page, '$pdo->beginTransaction();'), $lock);
        $this->assertStringContainsString('DomainMOD\ChangeHistory::unlockCustomFields($pdo, $display_type);', $page);
        $this->assertStringContainsString("DomainMOD\ChangeHistory::DISPLAY_FIELD_PREFIX . \$display_type . ':' . (int) \$display_field->id,", $page);
        $this->assertStringContainsString("if (!in_array(\$display_type . ':' . (int) \$display_field->id, \$display_shown, true)) continue;", $page);
        $this->assertStringContainsString("echo \$form->showInputHidden('display_fields_shown[]', \$display_field_shown);", $page);
        $this->assertStringContainsString('$user->setDarkMode($new_dark_mode);', $page);
        $this->assertStringContainsString("throw new RuntimeException('The Getting Started setting could not be saved');", $page);
        // The custom field columns are written only inside the save, never in the first POST block
        $this->assertSame(1, substr_count($page, 'UPDATE `user_settings`'));
    }

    // The header's quick toggles are left out (Greg's choice 2)
    public function testTheHeaderTogglesStayUnrecorded()
    {
        foreach (array('settings/toggles/dark-mode/index.php', 'settings/toggles/getting-started/index.php',
                     'settings/toggles/inactive-assets/index.php') as $path) {
            $this->assertStringNotContainsString('ChangeHistory', self::source($path), $path);
        }
        // and the dark mode toggle still saves the session's value
        $this->assertStringContainsString('$user->setDarkMode();', self::source('settings/toggles/dark-mode/index.php'));
    }

} //@formatter:on
