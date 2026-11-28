<?php
/**
 * /tests/Unit/AuditTrailAdminActionsTest.php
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
use DomainMOD\RestoreLock;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Time;
use DomainMOD\Upgrade;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The audit trail's administration records (AUDIT-TRAIL-PLAN.local.md): Clear Debug Log and Backup Made as
 * administrator-only events, custom field definitions added, changed, and deleted, and each database update's version
 */
#[RunTestsInSeparateProcesses]
class AuditTrailAdminActionsTest extends TestCase
{
    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
        define('SOFTWARE_TITLE', 'DomainMOD');
        RestoreLock::$test_state = array('state' => 'held', 'flag' => false);
    }

    private static function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    // Clear Debug Log empties the log inside its recorded action's transaction (never TRUNCATE, which commits by
    // itself), and records its event only when the log had rows
    public function testClearDebugLogIsRecordedInItsOwnTransaction()
    {
        $page = self::source('admin/maintenance/clear-log.php');
        $this->assertStringNotContainsString('$pdo->query("TRUNCATE', $page);
        $begin = strpos($page, '$pdo->beginTransaction();');
        $start = strpos($page, "->start(DomainMOD\\ChangeHistory::SOURCE_ADMIN, \$_SESSION['s_user_id'], 'clear_log');");
        $delete = strpos($page, 'DELETE FROM log ORDER BY id LIMIT 10000');
        $event = strpos($page, "if (\$log_cleared > 0) \$history_op->event('system', 0, 'clear_log', 'cleared', '', '', '');");
        $finish = strpos($page, '$history_op->finish();');
        $commit = strpos($page, '$pdo->commit();');
        $message = strpos($page, "_('Debug Log Cleared')");
        foreach (array($begin, $start, $delete, $event, $finish, $commit, $message) as $position) $this->assertNotFalse($position);
        $this->assertTrue($begin < $start && $start < $delete && $delete < $event && $event < $finish && $finish < $commit && $commit < $message);
        $this->assertStringContainsString("if (\$pdo->inTransaction()) \$pdo->rollback();", $page);
    }

    // A backup is recorded once its dump is complete, by the user who made it (read before the session is released)
    public function testABackupIsRecordedOnceItsComplete()
    {
        $page = self::source('admin/backup/download/index.php');
        $user = strpos($page, "\$backup_user_id = (int) (\$_SESSION['s_user_id'] ?? 0);");
        $release = strpos($page, 'DomainMOD\\SessionLock::release();');
        $manifest = strpos($page, 'DomainMOD\\RestoreRecovery::addManifest(');
        $event = strpos($page, "\$history_op->event('system', 0, 'backup_made', 'made', '', '', '');");
        $download = strpos($page, 'readfile($backup_file);');
        foreach (array($user, $release, $manifest, $event, $download) as $position) $this->assertNotFalse($position);
        $this->assertTrue($user < $release && $release < $manifest && $manifest < $event && $event < $download);
        $this->assertStringContainsString("->start(DomainMOD\\ChangeHistory::SOURCE_ADMIN, \$backup_user_id, 'backup');", $page);
    }

    // A custom field definition's add, change, and delete are each one custom field action, the delete's lost values
    // included, so the definition (administrator-only) and the item rows (shown to everyone) share one action
    public function testCustomFieldDefinitionsAreRecorded()
    {
        $schema = self::source('classes/DomainMOD/CustomFieldSchema.php');
        $this->assertStringContainsString("const DEFINITION_TYPES = array('domain' => 'dom_field', 'ssl' => 'ssl_field', 'hosting' => 'host_field');", $schema);
        // Add: after the ALTER TABLE statements (which commit by themselves), in a transaction of its own
        $alter = strpos($schema, 'ALTER TABLE `user_settings`');
        $begin = strpos($schema, '$pdo->beginTransaction();', $alter);
        $add = strpos($schema, "->start(ChangeHistory::SOURCE_CUSTOM_FIELD, \$user_id, 'custom_field_add');");
        $created = strpos($schema, '$op->created(self::DEFINITION_TYPES[$type], (int) $pdo->lastInsertId());');
        foreach (array($alter, $begin, $add, $created) as $position) $this->assertNotFalse($position);
        $this->assertTrue($alter < $begin && $begin < $add && $add < $created);
        // Delete: the definition's delete row goes in with the lost values, before the definition's DELETE
        $delete = strpos($schema, "->start(ChangeHistory::SOURCE_CUSTOM_FIELD, \$user_id, 'custom_field_delete');");
        $values = strpos($schema, 'self::recordValues($pdo, $op, $type, $field);', $delete);
        $deleting = strpos($schema, '$op->deleting(self::DEFINITION_TYPES[$type], array((int) $field_id), true);');
        $drop = strpos($schema, 'DELETE FROM " . $info[\'fields\'] . " WHERE id = :field_id');
        foreach (array($delete, $values, $deleting, $drop) as $position) $this->assertNotFalse($position);
        $this->assertTrue($delete < $values && $values < $deleting && $deleting < $drop);
        foreach (array('domain-fields' => 'dom_field', 'ssl-fields' => 'ssl_field', 'hosting-fields' => 'host_field') as $folder => $type) {
            $edit = self::source('admin/' . $folder . '/edit.php');
            $this->assertStringContainsString("->start(DomainMOD\\ChangeHistory::SOURCE_CUSTOM_FIELD, \$_SESSION['s_user_id'], 'custom_field_edit');", $edit, $folder);
            $this->assertStringContainsString("\$history_before = \$history_op->capture('" . $type . "', array(", $edit, $folder);
            $this->assertStringContainsString('$history_op->compare($history_before);', $edit, $folder);
        }
    }

    // An Upgrade whose connection is $pdo, without its constructor (which connects to the database)
    private function upgrade(RecordingPdo $pdo)
    {
        return Instance::withoutConstructor(Upgrade::class, array('deeb' => (object) array('cnxx' => $pdo), 'time' => new Time()));
    }

    private function availablePdo(array $more = array())
    {
        return new AuditTrailUpgradePdo($more + array(
            'FROM change_operations' => array(array(array('source' => 'system', 'action' => 'history_started'))),
            'INFORMATION_SCHEMA.TABLES' => array(array(array(1))),
            'SELECT id, db_version' => array(array(array('id' => 1, 'db_version' => '4.27.0'))),
            'SELECT username FROM users' => array(array(array('admin')))));
    }

    // Before the history exists, the version moves as it always has, with nothing recorded and no transaction
    public function testBeforeTheHistoryTheVersionMovesAsBefore()
    {
        $error = new \PDOException('Base table not found');
        $error->errorInfo = array('42S02', 1146, 'missing');
        $pdo = new RecordingPdo(array('FROM change_operations' => $error));
        $this->upgrade($pdo)->database('4.26.0');
        $this->assertCount(1, $pdo->statementsWith("SET db_version = '4.26.0'"));
        $this->assertSame(array(), $pdo->statementsWith('START TRANSACTION'));
        $this->assertSame(array(), $pdo->statementsWith('INSERT INTO change_history'));
    }

    // Once it's available, the version and its row go in one transaction, opened here when the update block has none
    public function testTheVersionIsRecordedWithItsMove()
    {
        $pdo = $this->availablePdo();
        $this->upgrade($pdo)->database('4.28.0');
        $statements = array_column($pdo->log, 'sql');
        $begin = array_search('START TRANSACTION', $statements, true);
        $commit = array_search('COMMIT', $statements, true);
        $this->assertNotFalse($begin);
        $this->assertNotFalse($commit);
        $insert = $pdo->statementsWith('INSERT INTO change_history');
        $this->assertCount(1, $insert);
        foreach (array('setting', 'db_version', '4.27.0', '4.28.0', 'upgrade') as $value) $this->assertContains($value, $insert[0]['params'], $value);
        $this->assertCount(1, $pdo->statementsWith("SET db_version = '4.28.0'"));
    }

    // A history write that fails with no update block transaction open leaves the version where it was
    public function testAFailedHistoryWriteLeavesTheVersion()
    {
        $pdo = $this->availablePdo(array('INSERT INTO change_history' => new \RuntimeException('history failed')));
        try {
            $this->upgrade($pdo)->database('4.28.0');
            $this->fail('The failure should be thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('history failed', $e->getMessage());
        }
        $this->assertCount(1, $pdo->statementsWith('ROLLBACK'));
        $this->assertSame(array(), $pdo->statementsWith('COMMIT'));
    }

    // Inside the update block's own transaction, it neither opens nor commits one
    public function testInsideTheBlocksTransactionItUsesThatOne()
    {
        $pdo = $this->availablePdo();
        $pdo->beginTransaction();
        $this->upgrade($pdo)->database('4.28.0');
        $this->assertCount(1, $pdo->statementsWith('START TRANSACTION'));
        $this->assertSame(array(), $pdo->statementsWith('COMMIT'));
        $this->assertCount(1, $pdo->statementsWith('INSERT INTO change_history'));
        $this->assertTrue($pdo->inTransaction());
    }

} //@formatter:on

// RecordingPdo with an insert id for the action's change_operations row
class AuditTrailUpgradePdo extends RecordingPdo
{
    public function lastInsertId(?string $name = null): string|false
    {
        return '10';
    }
}
