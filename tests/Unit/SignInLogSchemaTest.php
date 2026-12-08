<?php
/**
 * /tests/Unit/SignInLogSchemaTest.php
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
use DomainMOD\SignInLimit;
use DomainMOD\SignInLog;
use PHPUnit\Framework\TestCase;

/*
 * The Sign-in Log's and the sign-in limits' schema: the installer builds both tables from their tableSql() and adds the
 * two settings, the newest backup entry has sign_in_log while sign_in_limits is a runtime table backed up empty, and a
 * restore's cleanup runs both steps.
 */
class SignInLogSchemaTest extends TestCase
{
    protected static function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    public function testTheInstallerBuildsBothTablesAndTheSettings()
    {
        $install = self::source('install/go.php');
        $this->assertSame(1, substr_count($install, '$pdo->query(DomainMOD\\SignInLog::tableSql());'));
        $this->assertSame(1, substr_count($install, '$pdo->query(DomainMOD\\SignInLimit::tableSql());'));
        $this->assertMatchesRegularExpression("/`dynadot_secret_suggestion` TINYINT\\(1\\) NOT NULL DEFAULT '1',\\s+`sign_in_log_days` INT\\(10\\) UNSIGNED NOT NULL DEFAULT '90',\\s+`sign_in_limit_key` CHAR\\(64\\) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',/", $install);
        // A fresh install has its keying secret from the start
        $this->assertStringContainsString("\$stmt->bindValue('sign_in_limit_key', bin2hex(random_bytes(32)), PDO::PARAM_STR);", $install);
    }

    public function testTheTablesDefinitions()
    {
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `sign_in_log` (', SignInLog::tableSql());
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `sign_in_limits` (', SignInLimit::tableSql());
        foreach (SignInLog::COLUMNS as $column) {
            $this->assertStringContainsString('`' . $column . '`', SignInLog::tableSql(), $column);
        }
        $this->assertSame('5.01.0', SignInLog::AVAILABLE_FROM);
        $this->assertSame('5.01.0', SignInLimit::AVAILABLE_FROM);
    }

    public function testBackupsHoldTheLogAndOnlyTheLimitsStructure()
    {
        $this->assertContains('sign_in_log', ChangeHistory::BACKUP_TABLES['5.01.0']);
        $this->assertNotContains('sign_in_limits', ChangeHistory::BACKUP_TABLES['5.01.0']);
        // (and from the calendar feed, its feeds, see ICAL-EXPIRY-FEED-PLAN.local.md)
        // (and from notifications, its five tables, see NOTIFICATIONS-PLAN.local.md, and For Sale publishing's settings)
        $this->assertSame(array('sign_in_limits', 'calendar_feeds', 'notification_channels', 'notification_outbox',
            'notification_deliveries', 'notification_tests', 'notification_slow_ops', 'for_sale_publish'), ChangeHistory::RUNTIME_TABLES);
        $download = self::source('admin/backup/download/index.php');
        $this->assertStringContainsString("'no-data' => DomainMOD\\ChangeHistory::RUNTIME_TABLES", $download);
        // The demo's backup has no addresses, names, or accounts in the log
        $this->assertStringContainsString("if (\$table_name === 'sign_in_log' && DEMO_INSTALLATION) {", $download);
    }

    public function testARestoreCleansUpBothTables()
    {
        $recovery = self::source('classes/DomainMOD/RestoreRecovery.php');
        $cleanup = substr($recovery, strpos($recovery, 'public static function cleanup('), 6000);
        $this->assertStringContainsString('self::signInLogCleanup($pdo, $restore_id);', $cleanup);
        $this->assertStringContainsString('self::signInLimitsCleanup($pdo);', $cleanup);
        // The limits are always created again empty, with a usable key
        $limits = substr($recovery, strpos($recovery, 'public static function signInLimitsCleanup('), 2000);
        $this->assertStringContainsString('$pdo->exec("DROP TABLE IF EXISTS `sign_in_limits`");', $limits);
        $this->assertStringContainsString("WHERE sign_in_limit_key IS NULL\n                   OR sign_in_limit_key NOT REGEXP '^[0-9a-f]{64}$'", $limits);
        // A kept log is pruned in place when its definition matches, and rebuilt otherwise, without discarding it
        $log = substr($recovery, strpos($recovery, 'public static function signInLogCleanup('), 3000);
        $this->assertStringContainsString("'log_kept'", $log);
        $this->assertStringContainsString('if (self::signInLogMatches($pdo)) {', $log);
        $this->assertStringContainsString('self::rebuildSignInLog($pdo);', $log);
        // An interrupted rebuild's leftovers are dropped before either path, and the check compares indexes too
        $branch = strpos($log, 'if ($kept && $has_log) {');
        $this->assertNotFalse($branch);
        foreach (array('sign_in_log_check', 'sign_in_log_rebuild', 'sign_in_log_old') as $leftover) {
            $drop = strpos($log, '$pdo->exec("DROP TABLE IF EXISTS `' . $leftover . '`");');
            $this->assertNotFalse($drop, $leftover);
            $this->assertLessThan($branch, $drop, $leftover);
        }
        // A retention setting that can't be read never deletes on a guess
        $this->assertStringContainsString('$days = SignInLog::retentionDays($pdo, null);', $log);
        $this->assertStringContainsString('if ($days !== null) {', $log);
        $rebuild = substr($recovery, strpos($recovery, 'protected static function rebuildSignInLog('), 1500);
        $this->assertStringContainsString('$days = SignInLog::retentionDays($pdo, null);', $rebuild);
        $this->assertStringContainsString('($days !== null ? "', $rebuild);
        $matches = substr($recovery, strpos($recovery, 'protected static function signInLogMatches('), 1000);
        $this->assertStringContainsString("self::indexDefinitions(\$pdo, 'sign_in_log') === self::indexDefinitions(\$pdo, 'sign_in_log_check')", $matches);
        $this->assertStringContainsString("self::tableEngine(\$pdo, 'sign_in_log') === self::tableEngine(\$pdo, 'sign_in_log_check')", $matches);
        $this->assertStringContainsString('RENAME TABLE `sign_in_log` TO `sign_in_log_old`, `sign_in_log_rebuild` TO `sign_in_log`', $recovery);
    }

} //@formatter:on
