<?php
/**
 * /tests/Unit/FeeAssignTest.php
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

use DomainMOD\FeeAssign;
use PHPUnit\Framework\TestCase;

/*
 * The shared fee rules (DomainMOD\FeeAssign, OPTIONAL-FEES-PLAN.local.md) on small SQLite copies of the item and fee
 * tables: which fee each item keeps or gets, its stored cost, the dangling fee_id reset, "Set All Missing Fees to 0",
 * Add Fee's new and existing fees, and Edit Fee
 */
class FeeAssignTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
    }

    // Domains and their fees: fee_id, registrar_id, tld, privacy, total_cost for each domain (by id), and id, registrar,
    // tld, renewal, misc, privacy for each fee
    private function domains(array $domains, array $fees)
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY, registrar_id INTEGER, tld TEXT, privacy TEXT, fee_id INTEGER,
            total_cost REAL, fee_fixed TEXT DEFAULT '0', update_time TEXT DEFAULT '2020-01-01 00:00:00')");
        $pdo->exec("CREATE TABLE fees (id INTEGER PRIMARY KEY AUTOINCREMENT, registrar_id INTEGER, tld TEXT, initial_fee REAL,
            renewal_fee REAL, transfer_fee REAL, privacy_fee REAL, misc_fee REAL, currency_id INTEGER, fee_fixed TEXT,
            insert_time TEXT)");
        foreach ($fees as $fee) {
            $pdo->exec("INSERT INTO fees (id, registrar_id, tld, initial_fee, renewal_fee, transfer_fee, privacy_fee, misc_fee, currency_id)
                VALUES (" . (int) $fee[0] . ", " . (int) $fee[1] . ", '" . $fee[2] . "', 0, " . $fee[3] . ", 0, " . ($fee[5] ?? 0) . ", " . $fee[4] . ", 1)");
        }
        foreach ($domains as $id => $domain) {
            $pdo->exec("INSERT INTO domains (id, registrar_id, tld, privacy, fee_id, total_cost) VALUES (" . (int) $id . ", "
                . (int) $domain[1] . ", '" . $domain[2] . "', '" . ($domain[3] ?? '0') . "', " . (int) $domain[0] . ", " . ($domain[4] ?? 0) . ")");
        }
        return $pdo;
    }

    private function state(\PDO $pdo, $table = 'domains')
    {
        $state = array();
        foreach ($pdo->query("SELECT id, fee_id, total_cost FROM " . $table . " ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $state[(int) $row['id']] = array((int) $row['fee_id'], round((float) $row['total_cost'], 2));
        }
        return $state;
    }

    // An item keeps a valid fee, one without gets its group's, one with another group's fee gets its own group's (or
    // none), and every cost comes from the fee it ends up with, its privacy fee included when privacy is on
    public function testResolveKeepsValidFeesAndPicksForTheRest()
    {
        $pdo = $this->domains(array(
            1 => array(10, 1, 'com', '0', 99),   // valid, but a stale cost
            2 => array(0, 1, 'com', '1', 0),     // no fee, privacy on
            3 => array(11, 1, 'com', '0', 5),    // the .net fee, but a .com domain (such as after a TLD fix)
            4 => array(42, 1, 'com', '0', 7),    // a fee that's gone
            5 => array(11, 2, 'net', '0', 3),    // another registrar's fee, and its registrar has none for .net
            6 => array(0, 3, 'org', '0', 0)),    // no fee, and its group has none
            array(array(10, 1, 'com', 20, 1, 4), array(11, 1, 'net', 15, 0)));

        FeeAssign::resolve($pdo, 'domain');

        $this->assertSame(array(1 => array(10, 21.0), 2 => array(10, 25.0), 3 => array(10, 21.0), 4 => array(10, 21.0),
            5 => array(0, 0.0), 6 => array(0, 0.0)), $this->state($pdo));
        // fee_fixed follows: 1 with a fee, 0 without
        $this->assertSame(array('1', '1', '1', '1', '0', '0'), $pdo->query("SELECT fee_fixed FROM domains ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
        // and running it again changes nothing
        $this->assertSame(0, FeeAssign::resolve($pdo, 'domain'));
    }

    // A group with a $20 fee and a legacy $0 one: an item without a fee gets the one most items use (the lowest id on a
    // tie), and a recalculation moves no priced item onto the other
    public function testADuplicateGroupKeepsEachItemsFeeAndPicksTheMostUsed()
    {
        $pdo = $this->domains(array(
            1 => array(5, 1, 'com', '0', 20), 2 => array(5, 1, 'com', '0', 20), 3 => array(4, 1, 'com', '0', 0),
            4 => array(0, 1, 'com', '0', 0)),
            array(array(4, 1, 'com', 0, 0), array(5, 1, 'com', 20, 0)));

        $this->assertSame(5, FeeAssign::pickId($pdo, 'domain', array('registrar_id' => 1, 'tld' => 'com')));
        FeeAssign::resolve($pdo, 'domain');
        $this->assertSame(array(1 => array(5, 20.0), 2 => array(5, 20.0), 3 => array(4, 0.0), 4 => array(5, 20.0)), $this->state($pdo));

        // On a tie, the lowest id
        $tie = $this->domains(array(1 => array(5, 1, 'com'), 2 => array(4, 1, 'com'), 3 => array(0, 1, 'com')),
            array(array(4, 1, 'com', 0, 0), array(5, 1, 'com', 20, 0)));
        $this->assertSame(4, FeeAssign::pickId($tie, 'domain', array('registrar_id' => 1, 'tld' => 'com')));
    }

    // A scope limits the change to the items it picks (as adding a domain recalculates only its group)
    public function testResolveWithAScopeChangesOnlyThoseItems()
    {
        $pdo = $this->domains(array(1 => array(0, 1, 'com'), 2 => array(0, 1, 'net')),
            array(array(10, 1, 'com', 20, 0), array(11, 1, 'net', 15, 0)));
        FeeAssign::resolve($pdo, 'domain', " AND registrar_id = :r AND tld = :t", array('r' => 1, 't' => 'com'));
        $this->assertSame(array(1 => array(10, 20.0), 2 => array(0, 0.0)), $this->state($pdo));
    }

    // One item's fee before it's saved: its current one when valid, otherwise the group's, with the cost from that row
    public function testItemFeeKeepsAValidFeeAndPricesFromTheSameRow()
    {
        $pdo = $this->domains(array(1 => array(5, 1, 'com'), 2 => array(5, 1, 'com')),
            array(array(4, 1, 'com', 0, 0), array(5, 1, 'com', 20, 1, 3)));
        $group = array('registrar_id' => 1, 'tld' => 'com');
        $this->assertSame(array(4, '0.00'), FeeAssign::itemFee($pdo, 'domain', $group, 4));
        $this->assertSame(array(5, '24.00'), FeeAssign::itemFee($pdo, 'domain', $group, 0, 1));
        // a fee from another group isn't kept
        $this->assertSame(array(5, '21.00'), FeeAssign::itemFee($pdo, 'domain', $group, 99));
        $this->assertSame(array(0, 0), FeeAssign::itemFee($pdo, 'domain', array('registrar_id' => 2, 'tld' => 'com'), 5));
    }

    // A fee_id whose fee is gone is cleared to 0, with its cost, and returned for the Change History, so a fee added
    // later that takes its id prices nothing it wasn't meant for
    public function testClearDanglingResetsDeletedFeesSoAReusedIdPricesNothing()
    {
        $pdo = $this->domains(array(1 => array(42, 1, 'net', '0', 15), 2 => array(10, 1, 'com', '0', 20)),
            array(array(10, 1, 'com', 20, 0)));

        $this->assertSame(array(1 => 42), FeeAssign::clearDangling($pdo, 'domain'));
        $this->assertSame(array(1 => array(0, 0.0), 2 => array(10, 20.0)), $this->state($pdo));
        $this->assertSame(array(), FeeAssign::clearDangling($pdo, 'domain'));

        // A new .com fee that reuses id 42 doesn't price the .net domain
        $pdo->exec("INSERT INTO fees (id, registrar_id, tld, renewal_fee, misc_fee, privacy_fee, currency_id) VALUES (42, 1, 'com', 30, 0, 0, 1)");
        $this->assertSame(0, (int) $pdo->query("SELECT fee_id FROM domains WHERE id = 1")->fetchColumn());
    }

    // "Set All Missing Fees to 0" gives each item with no fee its group's existing fee (no second fee is added), adds a
    // 0 fee only where none exists, never touches a priced item, and repairs a dangling one even when the new fee
    // takes its old id
    public function testRepairMissingReusesFeesAndLeavesPricedItemsAlone()
    {
        $pdo = $this->domains(array(
            1 => array(1, 1, 'com', '0', 20),   // priced
            2 => array(0, 1, 'com', '0', 0),    // no fee, its group has one
            3 => array(2, 1, 'org', '0', 9),    // its fee (id 2) is gone, and the new .net fee will take id 2
            4 => array(0, 1, 'net', '0', 0)),   // no fee, its group has none
            array(array(1, 1, 'com', 20, 0), array(2, 9, 'xyz', 1, 0)));
        $pdo->exec("DELETE FROM fees WHERE id = 2");
        // AUTOINCREMENT would give the next fee id 3, so make it reuse 2, as MariaDB can after a restore (the .net group
        // comes first, so its new fee takes id 2)
        $pdo->exec("UPDATE sqlite_sequence SET seq = 1 WHERE name = 'fees'");

        $result = FeeAssign::repairMissing($pdo, 'domain', 1, '2026-11-27 10:00:00');

        $this->assertSame(array(3 => 2), $result['cleared']);
        $this->assertSame(3, $result['repaired']);
        $this->assertSame(2, $result['added']);
        $state = $this->state($pdo);
        $this->assertSame(array(1, 20.0), $state[1]);
        $this->assertSame(array(1, 20.0), $state[2]);
        // the .org and .net domains each get their own new 0 fee, never one meant for the other, even though the new
        // .net fee took the .org domain's old fee id
        $net_fee = (int) $pdo->query("SELECT id FROM fees WHERE tld = 'net'")->fetchColumn();
        $org_fee = (int) $pdo->query("SELECT id FROM fees WHERE tld = 'org'")->fetchColumn();
        $this->assertSame(2, $net_fee);
        $this->assertSame(array($org_fee, 0.0), $state[3]);
        $this->assertSame(array($net_fee, 0.0), $state[4]);
        // Only the repaired domains get the update time
        $this->assertSame(array('2020-01-01 00:00:00', '2026-11-27 10:00:00', '2026-11-27 10:00:00', '2026-11-27 10:00:00'),
            $pdo->query("SELECT update_time FROM domains ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
        // one fee per group
        $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM fees WHERE registrar_id = 1 AND tld = 'com'")->fetchColumn());
        // and a later recalculation moves nothing
        $this->assertSame(0, FeeAssign::resolve($pdo, 'domain'));
    }

    // Add Fee's new fee goes only to the items in its group that had no fee before the insert, never to a dangling item
    // from another group whose old fee id the new fee takes
    public function testANewFeeGoesOnlyToItsGroupsMissingItems()
    {
        $pdo = $this->domains(array(1 => array(0, 1, 'com'), 2 => array(7, 1, 'net', '0', 12), 3 => array(0, 2, 'com')),
            array(array(5, 1, 'org', 1, 0)));
        // Domain 2's fee 7 is gone, and the new .com fee will take id 7
        $cleared = FeeAssign::clearDangling($pdo, 'domain');
        $this->assertSame(array(2 => 7), $cleared);
        $group = array('registrar_id' => 1, 'tld' => 'com');
        $this->assertSame(1, FeeAssign::captureMissing($pdo, 'domain', $group));
        $pdo->exec("INSERT INTO fees (id, registrar_id, tld, renewal_fee, misc_fee, privacy_fee, currency_id) VALUES (7, 1, 'com', 30, 2, 0, 1)");
        $this->assertSame(1, FeeAssign::assignCaptured($pdo, 'domain', 7, $group));
        FeeAssign::releaseCaptured($pdo, 'domain');

        $this->assertSame(array(1 => array(7, 32.0), 2 => array(0, 0.0), 3 => array(0, 0.0)), $this->state($pdo));
    }

    // "Use the Existing Fee" gives the group's existing fee to its items with no fee, a dangling one included
    public function testAttachGivesTheExistingFeeToTheGroupsMissingItems()
    {
        $pdo = $this->domains(array(1 => array(0, 1, 'com'), 2 => array(42, 1, 'com', '0', 3), 3 => array(10, 1, 'com', '0', 20)),
            array(array(10, 1, 'com', 20, 0)));
        $this->assertSame(2, FeeAssign::missingInGroup($pdo, 'domain', array('registrar_id' => 1, 'tld' => 'com')));
        $result = FeeAssign::attach($pdo, 'domain', 10, '2026-11-27 10:00:00');
        $this->assertSame(2, $result['repaired']);
        $this->assertSame(array(2 => 42), $result['cleared']);
        $this->assertSame(array(1 => array(10, 20.0), 2 => array(10, 20.0), 3 => array(10, 20.0)), $this->state($pdo));
        // The items given the fee get the update time, as the fee pages have always set it, and the priced one doesn't
        $this->assertSame(array('2026-11-27 10:00:00', '2026-11-27 10:00:00', '2020-01-01 00:00:00'),
            $pdo->query("SELECT update_time FROM domains ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertFalse(FeeAssign::attach($pdo, 'domain', 999));
    }

    // Edit Fee with two fees in one group: an item using the edited fee gets its new cost, an item with no fee gets the
    // edited fee, and an item using the other fee keeps its fee and cost
    public function testEditFeeNeverMovesAnItemOffAnotherValidFee()
    {
        $pdo = $this->domains(array(1 => array(5, 1, 'com', '0', 20), 2 => array(0, 1, 'com'), 3 => array(4, 1, 'com', '0', 0)),
            array(array(4, 1, 'com', 0, 0), array(5, 1, 'com', 20, 0)));
        $pdo->exec("UPDATE fees SET renewal_fee = 25 WHERE id = 5");
        FeeAssign::feeSaved($pdo, 'domain', 5, '2026-11-27 10:00:00');
        $this->assertSame(array(1 => array(5, 25.0), 2 => array(5, 25.0), 3 => array(4, 0.0)), $this->state($pdo));
        // The items using the saved fee get the update time, and the one on the other fee doesn't
        $this->assertSame(array('2026-11-27 10:00:00', '2026-11-27 10:00:00', '2020-01-01 00:00:00'),
            $pdo->query("SELECT update_time FROM domains ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
    }

    // The conditions the counts and the Missing Fees sections share
    public function testTheMissingAndValidConditions()
    {
        $pdo = $this->domains(array(1 => array(0, 1, 'com'), 2 => array(42, 1, 'com'), 3 => array(10, 1, 'com'), 4 => array(10, 2, 'com')),
            array(array(10, 1, 'com', 20, 0)));
        $this->assertSame(array(1, 2), array_map('intval', $pdo->query("SELECT id FROM domains WHERE " . FeeAssign::missingSql('domain') . " ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN)));
        $this->assertSame(array(3), array_map('intval', $pdo->query("SELECT d.id FROM domains AS d WHERE " . FeeAssign::validSql('domain', 'd') . " ORDER BY d.id")->fetchAll(\PDO::FETCH_COLUMN)));
        $this->assertSame("(hs.fee_id = '0' OR NOT EXISTS (SELECT 1 FROM hosting_fees AS mf WHERE mf.id = hs.fee_id))", FeeAssign::missingSql('hosting', 'hs'));
        // ReportFigures keeps the same conditions as constants
        $this->assertSame(FeeAssign::missingSql('domain', 'd'), \DomainMOD\ReportFigures::MISSING_DOMAINS);
        $this->assertSame(FeeAssign::missingSql('ssl', 'sslc'), \DomainMOD\ReportFigures::MISSING_SSL);
        $this->assertSame(FeeAssign::missingSql('hosting', 'hs'), \DomainMOD\ReportFigures::MISSING_HOSTING);
    }

    // Hosting: the group is the provider, type, and billing term, a service with a term no fee can use stays missing
    // after "Set All Missing Fees to 0" (even when a new fee takes its old fee's id), and a service whose fee or cost
    // changes has its revision moved on, so an edit form opened before is refused as stale
    public function testHostingRepairSkipsInvalidTermsAndMovesRevisions()
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE hosting_services (id INTEGER PRIMARY KEY, hosting_id INTEGER, type_id INTEGER, billing_term INTEGER,
            fee_id INTEGER, total_cost REAL, fee_fixed TEXT DEFAULT '0', revision INTEGER DEFAULT 1,
            update_time TEXT DEFAULT '2020-01-01 00:00:00')");
        $pdo->exec("CREATE TABLE hosting_fees (id INTEGER PRIMARY KEY AUTOINCREMENT, hosting_id INTEGER, type_id INTEGER,
            billing_term INTEGER, initial_fee REAL, renewal_fee REAL, misc_fee REAL, currency_id INTEGER, fee_fixed TEXT, insert_time TEXT)");
        $pdo->exec("INSERT INTO hosting_fees (id, hosting_id, type_id, billing_term, renewal_fee, misc_fee) VALUES (3, 1, 1, 12, 100, 5)");
        $pdo->exec("INSERT INTO hosting_services (id, hosting_id, type_id, billing_term, fee_id, total_cost) VALUES
            (1, 1, 1, 12, 0, 0), (2, 1, 1, 7, 8, 4), (3, 1, 1, 1, 0, 0), (4, 1, 1, 12, 3, 105)");

        $result = FeeAssign::repairMissing($pdo, 'hosting', 1, '2026-11-27 10:00:00');
        $this->assertSame(array(2 => 8), $result['cleared']);
        $this->assertSame(2, $result['repaired']);
        $this->assertSame(1, $result['added']);
        $state = $this->state($pdo, 'hosting_services');
        $this->assertSame(array(3, 105.0), $state[1]);
        // the 7-month service can't have a fee, so it stays missing
        $this->assertSame(array(0, 0.0), $state[2]);
        $this->assertNotSame(0, $state[3][0]);
        $this->assertSame(array(3, 105.0), $state[4]);
        $revisions = array_map('intval', $pdo->query("SELECT revision FROM hosting_services ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertGreaterThan(1, $revisions[0]);
        $this->assertGreaterThan(1, $revisions[1]);
        $this->assertSame(1, $revisions[3], 'a priced service that nothing changed keeps its revision');
        $this->assertSame(array('hosting_id', 'type_id', 'billing_term'), FeeAssign::SECTIONS['hosting']['group']);
    }

    // Each section's cost (one term's renewal fee plus misc fee, and a domain's privacy fee when privacy is on), worked
    // out in whole cents
    public function testFeeCostAddsTheRightAmounts()
    {
        $fee = array('renewal_fee' => '10.10', 'misc_fee' => '0.20', 'privacy_fee' => '3.33');
        $this->assertSame('10.30', FeeAssign::feeCost('domain', $fee, 0));
        $this->assertSame('13.63', FeeAssign::feeCost('domain', $fee, 1));
        $this->assertSame('10.30', FeeAssign::feeCost('ssl', $fee, 1));
        $this->assertSame('10.30', FeeAssign::feeCost('hosting', $fee));
    }

    // A negative amount (a CSV import's credit in the misc fee) keeps its sign, as the SQL recalculations keep it, so
    // saving an item gives the cost a recalculation would
    public function testFeeCostKeepsANegativeAmountsSign()
    {
        $this->assertSame('8.00', FeeAssign::feeCost('domain', array('renewal_fee' => '10.00', 'misc_fee' => '-2.00', 'privacy_fee' => '0'), 0));
        $this->assertSame('-1.50', FeeAssign::feeCost('ssl', array('renewal_fee' => '0.50', 'misc_fee' => '-2.00')));
        $this->assertSame('-0.25', FeeAssign::feeCost('hosting', array('renewal_fee' => '0', 'misc_fee' => '-0.25')));
        $this->assertSame('0.00', FeeAssign::feeCost('ssl', array('renewal_fee' => '-0', 'misc_fee' => '0')));
    }

    // The repair's temporary table holds ids as the item tables do (INT UNSIGNED), so an id past the signed range fits
    public function testTheRepairTableHoldsUnsignedIds()
    {
        $this->assertStringContainsString('(id INT UNSIGNED NOT NULL PRIMARY KEY)', file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/FeeAssign.php'));
    }

    // Where a temporary table can't be created, the repair keeps the ids in memory, still fixed before any fee is added,
    // and updates them in batches, with the same result
    public function testRepairWithoutATemporaryTableKeepsTheSameRules()
    {
        $pdo = new class('sqlite::memory:') extends \PDO {
            public function exec(string $statement): int|false
            {
                if (stripos($statement, 'CREATE TEMP') !== false) throw new \PDOException('temporary tables are refused');
                return parent::exec($statement);
            }
        };
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $source = $this->domains(array(1 => array(10, 1, 'com', '0', 20), 2 => array(0, 1, 'com'), 3 => array(7, 1, 'net', '0', 4)),
            array(array(10, 1, 'com', 20, 0)));
        foreach (array('domains', 'fees') as $table) {
            $pdo->exec($source->query("SELECT sql FROM sqlite_master WHERE name = '" . $table . "'")->fetchColumn());
            foreach ($source->query("SELECT * FROM " . $table)->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $pdo->prepare("INSERT INTO " . $table . " (" . implode(', ', array_keys($row)) . ") VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ")")
                    ->execute(array_values($row));
            }
        }

        $result = FeeAssign::repairMissing($pdo, 'domain', 1, '2026-11-27 10:00:00');
        $this->assertSame(2, $result['repaired']);
        $this->assertSame(1, $result['added']);
        $state = $this->state($pdo);
        $this->assertSame(array(10, 20.0), $state[1]);
        $this->assertSame(array(10, 20.0), $state[2]);
        $this->assertNotSame(0, $state[3][0]);
        $this->assertNotSame(7, $state[3][0]);
    }

    // A restore checks these tables and columns before repairing a section (see RestoreRecovery::feeCleanup())
    public function testTheTablesAndColumnsEachRepairNeeds()
    {
        $this->assertSame(array('domains', 'fees'), FeeAssign::tables('domain'));
        $columns = FeeAssign::columns('domain');
        $this->assertContains('privacy', $columns['domains']);
        $this->assertContains('privacy_fee', $columns['fees']);
        $this->assertContains('revision', FeeAssign::columns('hosting')['hosting_services']);
        $this->expectException(\InvalidArgumentException::class);
        FeeAssign::tables('nothing');
    }

} //@formatter:on
