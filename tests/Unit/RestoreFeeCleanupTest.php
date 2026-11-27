<?php
/**
 * /tests/Unit/RestoreFeeCleanupTest.php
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
use PHPUnit\Framework\TestCase;

/*
 * Every restore's fee check (RestoreRecovery::feeCleanup(), Greg's choices, 2026-11-27) on SQLite: a fee_id whose fee is
 * gone is cleared, an item keeps a fee only when it belongs to its group, every stored cost is worked out again (a
 * fees-only restore can bring back an older amount under the same id), and a section whose tables are missing or out
 * of date is skipped and reported instead of failing Finish Restore. What changed goes to PHP's error log, which works
 * with debugging off and without the restored log table.
 */
class RestoreFeeCleanupTest extends TestCase
{
    private $error_log;
    private $log_file;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $this->log_file = tempnam(sys_get_temp_dir(), 'dmlog');
        $this->error_log = ini_set('error_log', $this->log_file);
    }

    protected function tearDown(): void
    {
        if ($this->log_file !== null) {
            ini_set('error_log', (string) $this->error_log);
            @unlink($this->log_file);
        }
    }

    private function database($with_hosting = true, $with_log = false)
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        foreach (array(
            "CREATE TABLE domains (id INTEGER PRIMARY KEY, registrar_id INTEGER, tld TEXT, privacy TEXT, fee_id INTEGER, total_cost REAL, fee_fixed TEXT)",
            "CREATE TABLE fees (id INTEGER PRIMARY KEY, registrar_id INTEGER, tld TEXT, renewal_fee REAL, misc_fee REAL, privacy_fee REAL)",
            "CREATE TABLE ssl_certs (id INTEGER PRIMARY KEY, ssl_provider_id INTEGER, type_id INTEGER, fee_id INTEGER, total_cost REAL, fee_fixed TEXT)",
            "CREATE TABLE ssl_fees (id INTEGER PRIMARY KEY, ssl_provider_id INTEGER, type_id INTEGER, renewal_fee REAL, misc_fee REAL)") as $sql) {
            $pdo->exec($sql);
        }
        if ($with_hosting) {
            $pdo->exec("CREATE TABLE hosting_services (id INTEGER PRIMARY KEY, hosting_id INTEGER, type_id INTEGER, billing_term INTEGER, fee_id INTEGER, total_cost REAL, fee_fixed TEXT, revision INTEGER)");
            $pdo->exec("CREATE TABLE hosting_fees (id INTEGER PRIMARY KEY, hosting_id INTEGER, type_id INTEGER, billing_term INTEGER, renewal_fee REAL, misc_fee REAL)");
        }
        if ($with_log) $pdo->exec("CREATE TABLE log (id INTEGER)");
        return $pdo;
    }

    // The columns the database has, as INFORMATION_SCHEMA would give them (feeCleanup()'s $columns)
    private function columns(\PDO $pdo)
    {
        return function () use ($pdo) {
            $columns = array();
            foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN) as $table) {
                foreach ($pdo->query("PRAGMA table_info(" . $table . ")")->fetchAll(\PDO::FETCH_ASSOC) as $column) {
                    $columns[strtolower($table)][] = strtolower($column['name']);
                }
            }
            return $columns;
        };
    }

    private function domains(\PDO $pdo)
    {
        $state = array();
        foreach ($pdo->query("SELECT id, fee_id, total_cost FROM domains ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $state[(int) $row['id']] = array((int) $row['fee_id'], round((float) $row['total_cost'], 2));
        }
        return $state;
    }

    /*
     * An interrupted import's mix (domains from the backup, fees from the old database):
     * - A domain whose fee id exists but belongs to another TLD moves to its own group's fee, with its cost worked out
     *   again, or to no fee.
     * - A dangling one is cleared, then given its group's fee.
     * - A priced domain whose fee amount changed under the same id (a fees-only restore) gets its stored cost
     *   recalculated.
     */
    public function testTheFeesAndCostsAreSetAgainAfterEveryRestore()
    {
        $pdo = $this->database(false);
        $pdo->exec("INSERT INTO fees VALUES (10, 1, 'com', 30, 0, 0), (11, 1, 'net', 15, 0, 0)");
        $pdo->exec("INSERT INTO domains VALUES
            (1, 1, 'com', '0', 11, 15, '1'),  -- the .net fee on a .com domain
            (2, 1, 'org', '0', 10, 30, '1'),  -- the .com fee on a .org domain, and .org has no fee
            (3, 1, 'com', '0', 42, 9, '1'),   -- a fee that's gone
            (4, 1, 'com', '0', 10, 20, '1'),  -- the right fee, at the backup's older amount
            (5, 1, 'com', '0', 0, 0, '0')     -- no fee, in a group with one");

        $notices = RestoreRecovery::feeCleanup($pdo, $this->columns($pdo));

        $this->assertSame(array(1 => array(10, 30.0), 2 => array(0, 0.0), 3 => array(10, 30.0), 4 => array(10, 30.0),
            5 => array(10, 30.0)), $this->domains($pdo));
        $this->assertSame(array("After the restore, 4 domains' fees were set to the ones for their registrars and TLDs, or to no fee, because they had none or their fees were missing or didn't match."), $notices);
        $this->assertStringContainsString('after the restore, domains 3', file_get_contents($this->log_file));

        // Running it again (a retried Finish Restore) changes nothing more
        $this->assertSame(array(), RestoreRecovery::feeCleanup($pdo, $this->columns($pdo)));
        $this->assertSame(array(1 => array(10, 30.0), 2 => array(0, 0.0), 3 => array(10, 30.0), 4 => array(10, 30.0),
            5 => array(10, 30.0)), $this->domains($pdo));
    }

    // A section whose fee table is gone, or that lacks a column the repair needs, is skipped and reported (its own log
    // entry written even with no log table), and the others are still checked. A backup from before the hosting tables
    // (neither of them there) isn't reported.
    public function testAMissingTableOrColumnIsSkippedAndReported()
    {
        $pdo = $this->database(false);
        $pdo->exec("DROP TABLE ssl_fees");
        $pdo->exec("INSERT INTO fees VALUES (10, 1, 'com', 30, 0, 0)");
        $pdo->exec("INSERT INTO domains VALUES (1, 1, 'com', '0', 0, 0, '0')");

        $notices = RestoreRecovery::feeCleanup($pdo, $this->columns($pdo));
        $this->assertSame(array(10, 30.0), $this->domains($pdo)[1]);
        $this->assertContains("SSL certificates' fees weren't checked after the restore, because their table or the SSL fees table is missing or out of date.", $notices);
        $this->assertCount(2, $notices);
        $this->assertStringContainsString("SSL certificates' fees weren't checked", file_get_contents($this->log_file));

        // both tables there, but an old backup's fees table without privacy_fee
        $old = $this->database(false);
        $old->exec("CREATE TABLE fees_old (id INTEGER PRIMARY KEY, registrar_id INTEGER, tld TEXT, renewal_fee REAL, misc_fee REAL)");
        $old->exec("DROP TABLE fees");
        $old->exec("ALTER TABLE fees_old RENAME TO fees");
        $old->exec("INSERT INTO domains VALUES (1, 1, 'com', '0', 7, 9, '1')");
        $this->assertSame(array("Domains' fees weren't checked after the restore, because their table or the domain fees table is missing or out of date."),
            RestoreRecovery::feeCleanup($old, $this->columns($old)));
        $this->assertSame(array(7, 9.0), $this->domains($old)[1], 'nothing in a skipped section changes');
    }

    // The whole repair is one transaction: a failure part-way (here, the domains' cost update, or a later section's)
    // leaves every section as it was, so a retried Finish Restore repeats them all, notices included
    public function testTheRepairIsOneTransaction()
    {
        $pdo = $this->database(false);
        $pdo->exec("INSERT INTO fees VALUES (10, 1, 'com', 30, 0, 0)");
        $pdo->exec("INSERT INTO domains VALUES (1, 1, 'com', '0', 0, 0, '0'), (2, 1, 'com', '0', 10, 30, '1')");
        // The SSL certificates' section fails after the domains' section has run
        $pdo->exec("INSERT INTO ssl_certs VALUES (1, 1, 1, 0, 0, '0')");
        $pdo->exec("CREATE TRIGGER fail_ssl BEFORE UPDATE OF total_cost ON ssl_certs BEGIN SELECT RAISE(ABORT, 'forced'); END");
        try {
            RestoreRecovery::feeCleanup($pdo, $this->columns($pdo));
            $this->fail('Expected the forced error');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('forced', $e->getMessage());
        }
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(array(1 => array(0, 0.0), 2 => array(10, 30.0)), $this->domains($pdo));
        $this->assertStringNotContainsString('after the restore, domains', (string) file_get_contents($this->log_file));
        $pdo->exec("DROP TRIGGER fail_ssl");

        // The domains' cost update fails after their fee_id update has run
        $pdo->exec("CREATE TRIGGER fail_cost BEFORE UPDATE OF total_cost ON domains BEGIN SELECT RAISE(ABORT, 'forced'); END");

        try {
            RestoreRecovery::feeCleanup($pdo, $this->columns($pdo));
            $this->fail('Expected the forced error');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('forced', $e->getMessage());
        }
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(array(1 => array(0, 0.0), 2 => array(10, 30.0)), $this->domains($pdo));

        $pdo->exec("DROP TRIGGER fail_cost");
        $this->assertSame(array("After the restore, 1 domain's fee was set to the one for its registrar and TLD, or to no fee, because it had none or its fee was missing or didn't match."),
            RestoreRecovery::feeCleanup($pdo, $this->columns($pdo)));
        $this->assertSame(array(1 => array(10, 30.0), 2 => array(10, 30.0)), $this->domains($pdo));
    }

} //@formatter:on
