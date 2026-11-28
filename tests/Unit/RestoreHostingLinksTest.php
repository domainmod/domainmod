<?php
/**
 * /tests/Unit/RestoreHostingLinksTest.php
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

use DomainMOD\RestoreRecovery;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The restore's clean-up of a domain's hosting links (RestoreRecovery::hostingLinksCleanup(), from the 4.28.0 update):
 * what it keeps, empties, or creates again, the decision it saves for a retry, and its notice. The saved result is a
 * real file, in a temp folder of its own, as RestoreGateTest writes it.
 */
class RestoreHostingLinksTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('DIR_TEMP')) define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-links-test-' . bin2hex(random_bytes(4)));
        if (!is_dir(DIR_TEMP)) mkdir(DIR_TEMP, 0700, true);
        if (!function_exists('domainmod_restore_path')) {
            eval('function domainmod_restore_path($name) { $names = array(\'lock\' => \'restore.lock\', \'flag\' => \'restore.flag\', '
                . '\'staged\' => \'restore.staged.php\', \'result\' => \'restore.result.php\', \'keys\' => \'restore.keys.php\'); return DIR_TEMP . \'/\' . $names[$name]; }');
        }
        @unlink(domainmod_restore_path('result'));
    }

    protected function tearDown(): void
    {
        @unlink(domainmod_restore_path('result'));
    }

    // A restored database at $version, whose link table has $columns (or none), $count rows, and its unique
    // (domain_id, service_id) key unless $unique is false
    private function database($version, $columns, $count = 5, $unique = true)
    {
        $tables = array(array('domains', 'id'), array('hosting_services', 'id'));
        foreach ((array) $columns as $column) $tables[] = array('domain_hosting_services', $column);
        return new RecordingPdo(array(
            "COLUMN_NAME = 'db_version'" => array(array(array('n' => 1))),
            'SELECT db_version' => array(array(array('db_version' => $version))),
            "TABLE_NAME IN ('domain_hosting_services', 'domains', 'hosting_services')" => array($tables),
            'INFORMATION_SCHEMA.STATISTICS' => array($unique ? array(array('k' => 'id'), array('k' => 'domain_id,service_id')) : array(array('k' => 'id'))),
            'SELECT count(*) FROM `domain_hosting_services`' => array(array(array('n' => $count)))));
    }

    private const COLUMNS = array('id', 'domain_id', 'service_id', 'insert_time');

    private function touched(RecordingPdo $pdo)
    {
        $kinds = array();
        foreach ($pdo->log as $entry) {
            foreach (array('TRUNCATE TABLE `domain_hosting_services`', 'DROP TABLE IF EXISTS `domain_hosting_services`',
                         'CREATE TABLE IF NOT EXISTS `domain_hosting_services`', 'DELETE FROM domain_hosting_services') as $kind) {
                if (strpos($entry['sql'], $kind) !== false) $kinds[] = $kind;
            }
        }
        return $kinds;
    }

    // A database below 4.28.0 is left alone: the next Upgrade Database makes the table and copies the links
    public function testAnOlderDatabaseIsLeftAlone()
    {
        $pdo = $this->database('4.27.0', self::COLUMNS);
        $this->assertSame(array(), RestoreRecovery::hostingLinksCleanup($pdo, 'r1'));
        $this->assertSame(array(), $this->touched($pdo));
    }

    // With no saved result, the rows stay as they are (running the restore again replaces them), and only rows whose
    // domain or service is gone are deleted
    public function testWithNoSavedResultTheRowsStay()
    {
        $pdo = $this->database('4.28.0', self::COLUMNS);
        $this->assertSame(array(), RestoreRecovery::hostingLinksCleanup($pdo, 'r1'));
        $this->assertSame(array('DELETE FROM domain_hosting_services'), $this->touched($pdo));
    }

    // A plain SQL dump (no manifest) that created the table and imported keeps its links, and the decision is saved
    public function testAPlainDumpKeepsItsLinks()
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true, 'tables' => array('domains', 'domain_hosting_services')));
        $pdo = $this->database('4.28.0', self::COLUMNS);
        $this->assertSame(array(), RestoreRecovery::hostingLinksCleanup($pdo, 'r1'));
        $this->assertSame(array('DELETE FROM domain_hosting_services'), $this->touched($pdo));
        $this->assertTrue(RestoreRecovery::readResult('r1', true)['links_kept']);
    }

    // A full backup whose manifest count doesn't match, a dump without the table, or a failed import: the table is
    // emptied and administrators are told, and a retry makes the same choice from the saved decision
    public function testAnUnverifiedRestoreEmptiesTheLinks()
    {
        foreach (array(
            array('import_ok' => true, 'tables' => array('domain_hosting_services'), 'manifest' => array('domains' => 5)),
            array('import_ok' => true, 'tables' => array('domains')),
            array('import_ok' => false, 'tables' => array('domain_hosting_services')),
            array('import_ok' => true, 'tables' => array('domain_hosting_services'), 'manifest' => array('domain_hosting_services' => 9))) as $result) {
            @unlink(domainmod_restore_path('result'));
            RestoreRecovery::writeResult(array('restore_id' => 'r1') + $result);
            $pdo = $this->database('4.28.0', self::COLUMNS, 5);
            $notices = RestoreRecovery::hostingLinksCleanup($pdo, 'r1');
            $this->assertCount(1, $notices, json_encode($result));
            $this->assertContains('TRUNCATE TABLE `domain_hosting_services`', $this->touched($pdo), json_encode($result));
            $this->assertFalse(RestoreRecovery::readResult('r1', true)['links_kept']);
        }
        // The retry of the last one (the manifest's 9 against 5 rows) finds the counts matching now, but keeps the saved
        // decision
        $pdo = $this->database('4.28.0', self::COLUMNS, 9);
        $this->assertCount(1, RestoreRecovery::hostingLinksCleanup($pdo, 'r1'));
        $this->assertContains('TRUNCATE TABLE `domain_hosting_services`', $this->touched($pdo));
        $this->assertSame(array(), $pdo->statementsWith('SELECT count(*) FROM `domain_hosting_services`'));
    }

    // A manifest whose count matches keeps the links
    public function testAMatchingManifestKeepsTheLinks()
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true, 'tables' => array('domain_hosting_services'),
            'manifest' => array('domain_hosting_services' => 5)));
        $pdo = $this->database('4.28.0', self::COLUMNS, 5);
        $this->assertSame(array(), RestoreRecovery::hostingLinksCleanup($pdo, 'r1'));
        $this->assertNotContains('TRUNCATE TABLE `domain_hosting_services`', $this->touched($pdo));
    }

    // A table without its unique (domain_id, service_id) key (so a plain dump could hold a pair twice) is created again
    // empty, and administrators are told
    public function testATableWithoutItsUniqueKeyIsCreatedAgain()
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true, 'tables' => array('domain_hosting_services')));
        $pdo = $this->database('4.28.0', self::COLUMNS, 5, false);
        $this->assertCount(1, RestoreRecovery::hostingLinksCleanup($pdo, 'r1'));
        $this->assertSame(array('DROP TABLE IF EXISTS `domain_hosting_services`', 'CREATE TABLE IF NOT EXISTS `domain_hosting_services`',
            'DELETE FROM domain_hosting_services'), $this->touched($pdo));
    }

    // From cron.php, where nobody sees the run, the clean-up's notices (such as this one) are written to the log
    public function testCronLogsTheNotices()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/RestoreRecovery.php');
        $cron = substr($source, strpos($source, 'public static function fromCron()'));
        $cron = substr($cron, 0, strpos($cron, 'domainmod_restore_unlock();'));
        $this->assertStringContainsString("foreach ((array) (\$recovery['notices'] ?? array()) as \$notice) {", $cron);
        $this->assertStringContainsString("error_log('DomainMOD: ' . \$notice);", $cron);
    }

    // A missing table, or one without every column, is created again empty
    public function testAMissingTableIsCreatedAgain()
    {
        foreach (array(null, array('id', 'domain_id')) as $columns) {
            $pdo = $this->database('4.28.0', $columns);
            RestoreRecovery::hostingLinksCleanup($pdo, 'r1');
            $touched = $this->touched($pdo);
            $this->assertContains('DROP TABLE IF EXISTS `domain_hosting_services`', $touched);
            $this->assertContains('CREATE TABLE IF NOT EXISTS `domain_hosting_services`', $touched);
        }
    }
} //@formatter:on
