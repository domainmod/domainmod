<?php
/**
 * /tests/Unit/RestoreInvestingTest.php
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
namespace DomainMOD\Tests\Unit;

use DomainMOD\DomainInvesting;
use DomainMOD\RestoreRecovery;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The restore's clean-up of domain investing (RestoreRecovery::investingCleanup(), from the 5.01.0 update): which of
 * the marketplaces and listings it keeps, empties, or creates again, the decision it saves for a retry, and its notices.
 * The saved result is a real file, in a temp folder of its own, as RestoreHostingLinksTest writes it.
 */
class RestoreInvestingTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('DIR_TEMP')) define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-investing-test-' . bin2hex(random_bytes(4)));
        if (!is_dir(DIR_TEMP)) mkdir(DIR_TEMP, 0700, true);
        if (!function_exists('domainmod_restore_path')) {
            eval('function domainmod_restore_path($name) { $names = array(\'lock\' => \'restore.lock\', \'flag\' => \'restore.flag\', '
                . '\'staged\' => \'restore.staged.php\', \'result\' => \'restore.result.php\', \'keys\' => \'restore.keys.php\'); return DIR_TEMP . \'/\' . $names[$name]; }');
        }
        @unlink(domainmod_restore_path('result'));
        DomainInvesting::resetAvailable();
    }

    protected function tearDown(): void
    {
        @unlink(domainmod_restore_path('result'));
        DomainInvesting::resetAvailable();
    }

    // A restored database at $version whose new columns are all in shape, with the two tables in shape unless $broken
    // names one (missing columns) or $mistyped names one (every column there, but listing_url or url a VARCHAR(255)
    // and VARCHAR(100)), $count rows in each table, every table InnoDB apart from the one $myisam names, and every id
    // AUTO_INCREMENT apart from the one $no_auto names
    private function database($version, $broken = '', $count = 3, $mistyped = '', $myisam = '', $no_auto = '')
    {
        return new RecordingPdo(array(
            'SELECT ENGINE' => function ($sql, $params) use ($myisam) {
                return array(array('e' => $params['table_name'] === $myisam ? 'MyISAM' : 'InnoDB'));
            },
            "INDEX_NAME = 'PRIMARY'" => array(array(array('k' => 'id'))),
            'COLUMN_NAME, IS_NULLABLE, COLUMN_DEFAULT, EXTRA' => function ($sql, $params) use ($no_auto) {
                return array_map(function ($column) use ($params, $no_auto) {
                    $auto = $column === 'id' && $params['table_name'] !== $no_auto;
                    return array('c' => $column, 'n' => 'NO', 'd' => null, 'x' => $auto ? 'auto_increment' : '');
                }, RestoreRecovery::INVESTING_TABLE_SHAPES[$params['table_name']][0]);
            },
            'TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT' => function ($sql) use ($mistyped) {
                $rows = array();
                foreach (DomainInvesting::COLUMN_SHAPES[DomainInvesting::FOR_SALE] as $table => $columns) {
                    if (strpos($sql, "'" . $table . "'") === false) continue;
                    foreach ($columns as $column => $shape) {
                        if ($table === $mistyped && in_array($column, array('listing_url', 'url'), true)) {
                            $shape[0] = $column === 'url' ? 'varchar(100)' : 'varchar(255)';
                        }
                        $rows[] = array('a' => $table, 'b' => $column, 't' => $shape[0], 'n' => $shape[1], 'd' => $shape[2]);
                    }
                }
                return $rows;
            },
            "COLUMN_NAME = 'db_version'" => array(array(array('n' => 1))),
            'SELECT db_version' => array(array(array('db_version' => $version))),
            'SELECT @@SESSION.sql_mode' => array(array(array('m' => ''))),
            "TABLE_NAME IN ('domains', 'settings', 'user_settings', 'marketplaces', 'domain_listings')" => array(array(
                array('t' => 'domains'), array('t' => 'settings'), array('t' => 'user_settings'), array('t' => 'marketplaces'),
                array('t' => 'domain_listings'))),
            'COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT' => function ($sql, $params) {
                $shape = DomainInvesting::COLUMN_SHAPES[DomainInvesting::FOR_SALE][$params['table_name']][$params['column_name']] ?? null;
                return $shape === null ? array() : array(array('t' => $shape[0], 'n' => $shape[1], 'd' => $shape[2]));
            },
            'INFORMATION_SCHEMA.COLUMNS' => function ($sql, $params) use ($broken) {
                $columns = RestoreRecovery::INVESTING_TABLE_SHAPES[$params['table_name']][0];
                if ($params['table_name'] === $broken) $columns = array('id');
                return array_map(function ($column) { return array('c' => $column); }, $columns);
            },
            'INFORMATION_SCHEMA.STATISTICS' => function ($sql, $params) {
                return array(array('k' => 'id'), array('k' => RestoreRecovery::INVESTING_TABLE_SHAPES[$params['table_name']][1]));
            },
            'SELECT count(*) FROM' => array(array(array('n' => $count)))));
    }

    private function touched(RecordingPdo $pdo)
    {
        $kinds = array();
        foreach ($pdo->log as $entry) {
            foreach (array('DELETE FROM `marketplaces`', 'DELETE FROM `domain_listings`', 'DROP TABLE IF EXISTS `marketplaces`',
                         'DROP TABLE IF EXISTS `domain_listings`', 'DELETE FROM domain_listings', 'ALTER TABLE') as $kind) {
                if (strpos($entry['sql'], $kind) !== false) $kinds[] = $kind;
            }
        }
        return $kinds;
    }

    // Below 5.01.0 nothing is touched: the next Upgrade Database drops and creates the tables as leftovers
    public function testAnOlderDatabaseIsLeftAlone(): void
    {
        $pdo = $this->database('5.0.0');
        $this->assertSame(array(), RestoreRecovery::investingCleanup($pdo, 'r1'));
        $this->assertSame(array(), $this->touched($pdo));
    }

    // With no saved result, the marketplaces stay, but the listings (whose links are published) are emptied
    public function testWithNoSavedResultTheListingsAreEmptied(): void
    {
        $pdo = $this->database('5.01.0');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertCount(1, $notices);
        $this->assertStringContainsString("marketplace listings couldn't be restored", $notices[0]);
        $this->assertSame(array('DELETE FROM `domain_listings`', 'DELETE FROM domain_listings'), $this->touched($pdo));
    }

    // A full dump of all three tables keeps both, and saves the decision
    public function testACompleteDumpKeepsEverything(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings'),
            'manifest' => array('domains' => 3, 'marketplaces' => 3, 'domain_listings' => 3)));
        $pdo = $this->database('5.01.0');
        $this->assertSame(array(), RestoreRecovery::investingCleanup($pdo, 'r1'));
        $this->assertSame(array('DELETE FROM domain_listings'), $this->touched($pdo));
        $this->assertSame(array('marketplaces' => true, 'domain_listings' => true), RestoreRecovery::readResult('r1', true)['investing_kept']);
    }

    // A partial dump with the listings but not the domains can't keep them, since a listing could then pair a buy link
    // with another domain
    public function testListingsNeedTheirDomainsFromTheSameDump(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true, 'tables' => array('marketplaces', 'domain_listings')));
        $pdo = $this->database('5.01.0');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertCount(1, $notices);
        $this->assertContains('DELETE FROM `domain_listings`', $this->touched($pdo));
        $this->assertNotContains('DELETE FROM `marketplaces`', $this->touched($pdo));
    }

    // A manifest count that doesn't match empties the table, and a retry keeps the saved decision
    public function testAnUnverifiedTableIsEmptiedAndTheDecisionKept(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings'),
            'manifest' => array('domains' => 3, 'marketplaces' => 9, 'domain_listings' => 3)));
        $pdo = $this->database('5.01.0');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertCount(1, $notices);
        $this->assertStringContainsString("marketplaces couldn't be restored", $notices[0]);
        $this->assertContains('DELETE FROM `marketplaces`', $this->touched($pdo));
        $this->assertContains('DELETE FROM `domain_listings`', $this->touched($pdo));
        $pdo = $this->database('5.01.0', '', 9);
        RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertContains('DELETE FROM `marketplaces`', $this->touched($pdo));
        $this->assertSame(array(), $pdo->statementsWith('SELECT count(*) FROM'));
    }

    // A misshapen table is created again empty
    public function testAMisshapenTableIsCreatedAgain(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true, 'tables' => array('domains', 'marketplaces', 'domain_listings')));
        $pdo = $this->database('5.01.0', 'domain_listings');
        $this->assertCount(1, RestoreRecovery::investingCleanup($pdo, 'r1'));
        $this->assertContains('DROP TABLE IF EXISTS `domain_listings`', $this->touched($pdo));
        $this->assertNotEmpty($pdo->statementsWith('CREATE TABLE IF NOT EXISTS `domain_listings`'));
    }

    // A table with every column and its unique key, but a column in a shape DomainInvesting::isAvailable() refuses, is
    // created again too, so the restore never leaves the whole feature off
    public function testAMistypedTableIsCreatedAgain(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings'),
            'manifest' => array('domains' => 3, 'marketplaces' => 3, 'domain_listings' => 3)));
        $pdo = $this->database('5.01.0', '', 3, 'domain_listings');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertCount(1, $notices);
        $this->assertStringContainsString("marketplace listings couldn't be restored", $notices[0]);
        $this->assertContains('DROP TABLE IF EXISTS `domain_listings`', $this->touched($pdo));
        $this->assertNotEmpty($pdo->statementsWith('CREATE TABLE IF NOT EXISTS `domain_listings`'));
        $this->assertNotContains('DROP TABLE IF EXISTS `marketplaces`', $this->touched($pdo));
        $pdo = $this->database('5.01.0', '', 3, 'marketplaces');
        RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertContains('DROP TABLE IF EXISTS `marketplaces`', $this->touched($pdo));
    }

    // A table that can't roll back with the domain's writes (not InnoDB) is created again
    public function testATableThatCantRollBackIsCreatedAgain(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings'),
            'manifest' => array('domains' => 3, 'marketplaces' => 3, 'domain_listings' => 3)));
        $pdo = $this->database('5.01.0', '', 3, '', 'domain_listings');
        $this->assertCount(1, RestoreRecovery::investingCleanup($pdo, 'r1'));
        $this->assertContains('DROP TABLE IF EXISTS `domain_listings`', $this->touched($pdo));
        $this->assertNotEmpty($pdo->statementsWith('CREATE TABLE IF NOT EXISTS `domain_listings`'));
        $this->assertNotContains('DROP TABLE IF EXISTS `marketplaces`', $this->touched($pdo));
    }

    // So is one whose id doesn't fill itself in, since every insert leaves the id out
    public function testATableWhoseIdDoesntFillItselfInIsCreatedAgain(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings'),
            'manifest' => array('domains' => 3, 'marketplaces' => 3, 'domain_listings' => 3)));
        $pdo = $this->database('5.01.0', '', 3, '', '', 'domain_listings');
        $this->assertCount(1, RestoreRecovery::investingCleanup($pdo, 'r1'));
        $this->assertContains('DROP TABLE IF EXISTS `domain_listings`', $this->touched($pdo));
        $this->assertNotEmpty($pdo->statementsWith('CREATE TABLE IF NOT EXISTS `domain_listings`'));
    }

    public function testEveryRestoreRunsIt(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/RestoreRecovery.php');
        $this->assertStringContainsString('$notices = array_merge($notices, self::investingCleanup($pdo, $restore_id));', $source);
    }

} //@formatter:on
