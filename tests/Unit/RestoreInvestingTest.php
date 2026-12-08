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
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/*
 * The restore's clean-up of domain investing (RestoreRecovery::investingCleanup(), from the 5.01.0 update): which of
 * the marketplaces, listings, offers, and Profit and Loss entries it keeps, empties, or creates again, the decision it saves for a retry, and its notices.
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
    // AUTO_INCREMENT apart from the one $no_auto names (whose id has a default of 0 instead when $id_default), and no unique
    // index beyond each table's own apart from one more on the table $extra_unique names
    private function database($version, $broken = '', $count = 3, $mistyped = '', $myisam = '', $no_auto = '', $extra_unique = '',
        $id_default = false, $missing_column = '')
    {
        // Every part's expected column shapes, by table
        $shapes = array();
        foreach (DomainInvesting::COLUMN_SHAPES as $part_shapes) {
            foreach ($part_shapes as $table => $columns) $shapes[$table] = ($shapes[$table] ?? array()) + $columns;
        }
        return new RecordingPdo(array(
            'SELECT ENGINE' => function ($sql, $params) use ($myisam) {
                return array(array('e' => $params['table_name'] === $myisam ? 'MyISAM' : 'InnoDB'));
            },
            "INDEX_NAME = 'PRIMARY'" => array(array(array('k' => 'id'))),
            'COLUMN_NAME, IS_NULLABLE, COLUMN_DEFAULT, EXTRA' => function ($sql, $params) use ($no_auto, $id_default) {
                return array_map(function ($column) use ($params, $no_auto, $id_default) {
                    $auto = $column === 'id' && $params['table_name'] !== $no_auto;
                    $default = $column === 'id' && !$auto && $id_default ? '0' : null;
                    return array('c' => $column, 'n' => 'NO', 'd' => $default, 'x' => $auto ? 'auto_increment' : '');
                }, RestoreRecovery::INVESTING_TABLE_SHAPES[$params['table_name']][0]);
            },
            'TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT' => function ($sql) use ($mistyped, $shapes) {
                $rows = array();
                foreach ($shapes as $table => $columns) {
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
            "TABLE_NAME IN ('domains', 'settings', 'user_settings', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions')" => array(array(
                array('t' => 'domains'), array('t' => 'settings'), array('t' => 'user_settings'), array('t' => 'marketplaces'),
                array('t' => 'domain_listings'), array('t' => 'domain_offers'), array('t' => 'domain_transactions'))),
            'COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT' => function ($sql, $params) use ($shapes, $missing_column) {
                // $missing_column ('table.column') is one the restored dump didn't have
                if ($params['table_name'] . '.' . $params['column_name'] === $missing_column) return array();
                $shape = $shapes[$params['table_name']][$params['column_name']] ?? null;
                return $shape === null ? array() : array(array('t' => $shape[0], 'n' => $shape[1], 'd' => $shape[2]));
            },
            'INFORMATION_SCHEMA.COLUMNS' => function ($sql, $params) use ($broken) {
                $columns = RestoreRecovery::INVESTING_TABLE_SHAPES[$params['table_name']][0];
                if ($params['table_name'] === $broken) $columns = array('id');
                return array_map(function ($column) { return array('c' => $column); }, $columns);
            },
            'INFORMATION_SCHEMA.STATISTICS' => function ($sql, $params) use ($extra_unique) {
                $keys = array_values(array_unique(array('id', RestoreRecovery::INVESTING_TABLE_SHAPES[$params['table_name']][1])));
                if ($params['table_name'] === $extra_unique) $keys[] = 'domain_id,marketplace_id';
                return array_map(function ($key) { return array('k' => $key); }, $keys);
            },
            'SELECT count(*) FROM' => array(array(array('n' => $count)))));
    }

    private function touched(RecordingPdo $pdo)
    {
        $kinds = array();
        foreach ($pdo->log as $entry) {
            foreach (array('DELETE FROM `marketplaces`', 'DELETE FROM `domain_listings`', 'DELETE FROM `domain_offers`',
                         'DROP TABLE IF EXISTS `marketplaces`', 'DROP TABLE IF EXISTS `domain_listings`',
                         'DROP TABLE IF EXISTS `domain_offers`', 'DELETE FROM `domain_transactions`',
                         'DROP TABLE IF EXISTS `domain_transactions`', 'DELETE FROM domain_listings', 'DELETE FROM domain_offers',
                         'DELETE FROM domain_transactions', 'UPDATE domain_transactions SET marketplace_id = 0 WHERE marketplace_id <> 0',
                         'UPDATE domain_offers SET marketplace_id = 0 WHERE marketplace_id <> 0', 'ALTER TABLE') as $kind) {
                if (strpos($entry['sql'], $kind) !== false) $kinds[] = $kind;
            }
        }
        return $kinds;
    }

    // A renewal decision restored without its expiry date or the day it was set can't be matched to a renewal, so it's
    // cleared to Undecided, with a notice, worked out from the rows (so a retry clears the same ones), and a missing
    // column is added first
    #[RunInSeparateProcess]
    public function testADecisionWithoutItsDatesIsCleared(): void
    {
        if (!defined('DEBUG_MODE')) define('DEBUG_MODE', 0);
        $clear = "UPDATE `domains` SET `renewal_decision` = '0', `renewal_decision_expiry` = '1970-01-01', `renewal_decision_date` = '1970-01-01'"
            . " WHERE `renewal_decision` <> '0' AND (`renewal_decision_expiry` <= '1970-01-01' OR `renewal_decision_date` <= '1970-01-01')";
        $pdo = $this->database('5.01.0', '', 3, '', '', '', '', false, 'domains.renewal_decision_expiry');
        RestoreRecovery::investingCleanup($pdo, 'r1');
        $sql = array_column($pdo->log, 'sql');
        $added = array_search("ALTER TABLE `domains` ADD `renewal_decision_expiry` DATE NOT NULL DEFAULT '1970-01-01'", $sql, true);
        $cleared = array_search($clear, $sql, true);
        $this->assertNotFalse($added);
        $this->assertNotFalse($cleared);
        $this->assertGreaterThan($added, $cleared, 'the column is added before the rows are cleared');
        // A restore with every column runs the same statement, which clears only rows without their dates
        $pdo = $this->database('5.01.0');
        RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertContains($clear, array_column($pdo->log, 'sql'));
        // A database older than the part is left alone
        $pdo = $this->database('5.0.0');
        RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertNotContains($clear, array_column($pdo->log, 'sql'));
    }

    // The clean-up's statement, run on rows, clears only decisions without both dates
    public function testTheClearOutClearsOnlyDecisionsWithoutTheirDates(): void
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/RestoreRecovery.php');
        $this->assertSame(1, preg_match('/WHERE `renewal_decision` <> \'" \. RenewalDecision::UNDECIDED \. "\' AND \(`renewal_decision_expiry` <= \'"/', $source));
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE domains (id, renewal_decision, renewal_decision_expiry, renewal_decision_date)");
        $pdo->exec("INSERT INTO domains VALUES (1, '2', '2026-12-20', '2026-12-01'), (2, '1', '1970-01-01', '2026-12-01'),
            (3, '2', '2026-12-20', '1970-01-01'), (4, '0', '1970-01-01', '1970-01-01'), (5, '1', '2027-01-05', '2026-11-30')");
        $count = $pdo->exec("UPDATE `domains` SET `renewal_decision` = '0', `renewal_decision_expiry` = '1970-01-01', `renewal_decision_date` = '1970-01-01'"
            . " WHERE `renewal_decision` <> '0' AND (`renewal_decision_expiry` <= '1970-01-01' OR `renewal_decision_date` <= '1970-01-01')");
        $this->assertSame(2, $count);
        $this->assertSame(array('1' => '2', '2' => '0', '3' => '0', '4' => '0', '5' => '1'),
            array_map('strval', $pdo->query("SELECT id, renewal_decision FROM domains ORDER BY id")->fetchAll(\PDO::FETCH_KEY_PAIR)));
    }

    // Below 5.01.0 nothing is touched: the next Upgrade Database drops and creates the tables as leftovers
    public function testAnOlderDatabaseIsLeftAlone(): void
    {
        $pdo = $this->database('5.0.0');
        $this->assertSame(array(), RestoreRecovery::investingCleanup($pdo, 'r1'));
        $this->assertSame(array(), $this->touched($pdo));
    }

    // With no saved result, the marketplaces stay, but the listings (whose links are published), the offers (which
    // could be shown against another domain), and the Profit and Loss entries (which could add another install's money to
    // a domain) are emptied
    public function testWithNoSavedResultTheListingsAndOffersAreEmptied(): void
    {
        $pdo = $this->database('5.01.0');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertCount(3, $notices);
        $this->assertStringContainsString("marketplace listings couldn't be restored", $notices[0]);
        $this->assertStringContainsString("offers couldn't be restored", $notices[1]);
        $this->assertStringContainsString("Profit and Loss entries couldn't be restored", $notices[2]);
        $this->assertSame(array('DELETE FROM `domain_listings`', 'DELETE FROM `domain_offers`', 'DELETE FROM `domain_transactions`',
            'DELETE FROM domain_listings', 'DELETE FROM domain_offers', 'DELETE FROM domain_transactions'), $this->touched($pdo));
    }

    // A full dump of all four tables keeps the three investing ones, and saves the decision. Only rows whose domain or
    // marketplace is gone are cleared: a listing deleted, and an offer deleted with its domain or set to Direct.
    public function testACompleteDumpKeepsEverything(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions'),
            'manifest' => array('domains' => 3, 'marketplaces' => 3, 'domain_listings' => 3, 'domain_offers' => 3, 'domain_transactions' => 3)));
        $pdo = $this->database('5.01.0');
        $this->assertSame(array(), RestoreRecovery::investingCleanup($pdo, 'r1'));
        $this->assertSame(array('DELETE FROM domain_listings', 'DELETE FROM domain_offers', 'DELETE FROM domain_transactions'),
            $this->touched($pdo));
        // A kept ledger row's links that no longer name a row of its own domain are cleared
        foreach (array('NOT EXISTS (SELECT 1 FROM marketplaces AS m WHERE m.id = domain_transactions.marketplace_id)',
                     'AND o.domain_id = domain_transactions.domain_id', 'LEFT JOIN domain_transactions AS p ON p.id = dt.period_id') as $text) {
            $this->assertCount(1, $pdo->statementsWith($text), $text);
        }
        // Only the offers whose domain is gone
        $this->assertCount(1, $pdo->statementsWith('DELETE FROM domain_offers
                WHERE NOT EXISTS (SELECT 1 FROM domains AS d WHERE d.id = domain_offers.domain_id)'));
        $this->assertSame(array('marketplaces' => true, 'domain_listings' => true, 'domain_offers' => true, 'domain_transactions' => true),
            RestoreRecovery::readResult('r1', true)['investing_kept']);
        $orphans = $pdo->statementsWith('NOT EXISTS (SELECT 1 FROM marketplaces AS m WHERE m.id = domain_offers.marketplace_id)');
        $this->assertCount(1, $orphans);
        $this->assertStringContainsString('SET marketplace_id = 0', $orphans[0]['sql']);
    }

    // A decision saved before the offers log was built has none for the offers (or the ledger), which counts as not kept
    public function testASavedDecisionWithoutOffersEmptiesThem(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions'),
            'investing_kept' => array('marketplaces' => true, 'domain_listings' => true)));
        $pdo = $this->database('5.01.0');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertCount(2, $notices);
        $this->assertStringContainsString("offers couldn't be restored", $notices[0]);
        $this->assertStringContainsString("Profit and Loss entries couldn't be restored", $notices[1]);
        $this->assertContains('DELETE FROM `domain_transactions`', $this->touched($pdo));
        $this->assertContains('DELETE FROM `domain_offers`', $this->touched($pdo));
        $this->assertNotContains('DELETE FROM `domain_listings`', $this->touched($pdo));
    }

    // Offers need their domains from the same dump, but not the marketplaces: kept offers whose marketplaces weren't
    // kept are set to Direct
    public function testOffersKeptWithoutTheirMarketplacesAreSetToDirect(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'domain_listings', 'domain_offers')));
        $pdo = $this->database('5.01.0');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertStringContainsString("marketplaces couldn't be restored", $notices[0]);
        // (the ledger wasn't in this dump, so it's emptied)
        $this->assertStringContainsString("Profit and Loss entries couldn't be restored", $notices[1]);
        $this->assertCount(2, $notices);
        $this->assertNotContains('DELETE FROM `domain_offers`', $this->touched($pdo));
        $this->assertContains('UPDATE domain_offers SET marketplace_id = 0 WHERE marketplace_id <> 0', $this->touched($pdo));
        $this->assertTrue(RestoreRecovery::readResult('r1', true)['investing_kept']['domain_offers']);

        // and without the domains they're emptied
        @unlink(domainmod_restore_path('result'));
        RestoreRecovery::writeResult(array('restore_id' => 'r2', 'import_ok' => true,
            'tables' => array('marketplaces', 'domain_offers')));
        $pdo = $this->database('5.01.0');
        RestoreRecovery::investingCleanup($pdo, 'r2');
        $this->assertContains('DELETE FROM `domain_offers`', $this->touched($pdo));
        $this->assertNotContains('UPDATE domain_offers SET marketplace_id = 0 WHERE marketplace_id <> 0', $this->touched($pdo));
    }

    // An offers table with a unique index beyond its primary key is created again empty, since clearing marketplaces to
    // Direct could collide with it
    public function testAnOffersTableWithAnotherUniqueKeyIsCreatedAgain(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions')));
        $pdo = $this->database('5.01.0', '', 3, '', '', '', 'domain_offers');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertCount(1, $notices);
        $this->assertStringContainsString("offers couldn't be restored", $notices[0]);
        $this->assertContains('DROP TABLE IF EXISTS `domain_offers`', $this->touched($pdo));
        $this->assertNotEmpty($pdo->statementsWith('CREATE TABLE IF NOT EXISTS `domain_offers`'));
        $this->assertNotContains('DROP TABLE IF EXISTS `domain_listings`', $this->touched($pdo));
    }

    // A partial dump with the listings but not the domains can't keep them, since a listing could then pair a buy link
    // with another domain
    public function testListingsNeedTheirDomainsFromTheSameDump(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true, 'tables' => array('marketplaces', 'domain_listings', 'domain_offers')));
        $pdo = $this->database('5.01.0');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertCount(3, $notices);
        $this->assertContains('DELETE FROM `domain_listings`', $this->touched($pdo));
        $this->assertNotContains('DELETE FROM `marketplaces`', $this->touched($pdo));
    }

    // A manifest count that doesn't match empties the table, and a retry keeps the saved decision
    public function testAnUnverifiedTableIsEmptiedAndTheDecisionKept(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions'),
            'manifest' => array('domains' => 3, 'marketplaces' => 9, 'domain_listings' => 3, 'domain_offers' => 3, 'domain_transactions' => 3)));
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
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true, 'tables' => array('domains', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions')));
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
            'tables' => array('domains', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions'),
            'manifest' => array('domains' => 3, 'marketplaces' => 3, 'domain_listings' => 3, 'domain_offers' => 3, 'domain_transactions' => 3)));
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
            'tables' => array('domains', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions'),
            'manifest' => array('domains' => 3, 'marketplaces' => 3, 'domain_listings' => 3, 'domain_offers' => 3, 'domain_transactions' => 3)));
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
            'tables' => array('domains', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions'),
            'manifest' => array('domains' => 3, 'marketplaces' => 3, 'domain_listings' => 3, 'domain_offers' => 3, 'domain_transactions' => 3)));
        $pdo = $this->database('5.01.0', '', 3, '', '', 'domain_listings');
        $this->assertCount(1, RestoreRecovery::investingCleanup($pdo, 'r1'));
        $this->assertContains('DROP TABLE IF EXISTS `domain_listings`', $this->touched($pdo));
        $this->assertNotEmpty($pdo->statementsWith('CREATE TABLE IF NOT EXISTS `domain_listings`'));
    }

    // and so is one whose id has a default instead of AUTO_INCREMENT, which would take the same id twice: the offers'
    // table here, while the listings' table, whose id fills itself in, is kept
    public function testATableWhoseIdHasADefaultIsCreatedAgain(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions'),
            'manifest' => array('domains' => 3, 'marketplaces' => 3, 'domain_listings' => 3, 'domain_offers' => 3, 'domain_transactions' => 3)));
        $pdo = $this->database('5.01.0', '', 3, '', '', 'domain_offers', '', true);
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertCount(1, $notices);
        $this->assertStringContainsString("offers couldn't be restored", $notices[0]);
        $this->assertContains('DROP TABLE IF EXISTS `domain_offers`', $this->touched($pdo));
        $this->assertNotEmpty($pdo->statementsWith('CREATE TABLE IF NOT EXISTS `domain_offers`'));
        $this->assertNotContains('DROP TABLE IF EXISTS `domain_listings`', $this->touched($pdo));
        // With AUTO_INCREMENT, the same table is kept
        RestoreRecovery::writeResult(array('restore_id' => 'r2', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions'),
            'manifest' => array('domains' => 3, 'marketplaces' => 3, 'domain_listings' => 3, 'domain_offers' => 3, 'domain_transactions' => 3)));
        $pdo = $this->database('5.01.0');
        $this->assertSame(array(), RestoreRecovery::investingCleanup($pdo, 'r2'));
        $this->assertNotContains('DROP TABLE IF EXISTS `domain_offers`', $this->touched($pdo));
    }

    // Profit and Loss entries need their domains from the same dump, but not the marketplaces or offers: kept entries
    // whose marketplaces weren't kept lose them, with a notice, and without the domains they're emptied
    public function testLedgerRowsKeptWithoutTheirMarketplacesLoseThem(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'domain_offers', 'domain_transactions')));
        $pdo = $this->database('5.01.0');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertNotContains('DELETE FROM `domain_transactions`', $this->touched($pdo));
        $this->assertContains('UPDATE domain_transactions SET marketplace_id = 0 WHERE marketplace_id <> 0', $this->touched($pdo));
        $this->assertTrue(RestoreRecovery::readResult('r1', true)['investing_kept']['domain_transactions']);
        foreach ($notices as $notice) $this->assertStringNotContainsString("Profit and Loss entries couldn't be restored", $notice);

        @unlink(domainmod_restore_path('result'));
        RestoreRecovery::writeResult(array('restore_id' => 'r2', 'import_ok' => true,
            'tables' => array('marketplaces', 'domain_transactions')));
        $pdo = $this->database('5.01.0');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r2');
        $this->assertContains('DELETE FROM `domain_transactions`', $this->touched($pdo));
        $this->assertStringContainsString("Profit and Loss entries couldn't be restored", end($notices));
    }

    // A ledger table in the wrong shape is created again empty, and the other tables are kept
    public function testAMisshapenLedgerIsCreatedAgain(): void
    {
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'import_ok' => true,
            'tables' => array('domains', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions')));
        $pdo = $this->database('5.01.0', 'domain_transactions');
        $notices = RestoreRecovery::investingCleanup($pdo, 'r1');
        $this->assertCount(1, $notices);
        $this->assertStringContainsString("Profit and Loss entries couldn't be restored", $notices[0]);
        $this->assertContains('DROP TABLE IF EXISTS `domain_transactions`', $this->touched($pdo));
        $this->assertNotEmpty($pdo->statementsWith('CREATE TABLE IF NOT EXISTS `domain_transactions`'));
        $this->assertNotContains('DROP TABLE IF EXISTS `domain_offers`', $this->touched($pdo));
    }

    public function testEveryRestoreRunsIt(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/RestoreRecovery.php');
        $this->assertStringContainsString('$notices = array_merge($notices, self::investingCleanup($pdo, $restore_id));', $source);
    }

} //@formatter:on
