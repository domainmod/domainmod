<?php
/**
 * /tests/Unit/AuditTrailMaintenanceTest.php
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
use DomainMOD\Maintenance;
use DomainMOD\RestoreLock;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The audit trail's clean-up writes (AUDIT-TRAIL-PLAN.local.md): the unused fee delete, the fee TLD lowercasing, the
 * registrar accounts' API IP clean-up, and the orphaned subdomain sweep, each recorded in a maintenance action that writes
 * nothing on a quiet day, with the deleted fees and their delete rows always matching. The IDN upgrade's fee merges stay
 * unrecorded, as a past database update's step.
 */
#[RunTestsInSeparateProcesses]
class AuditTrailMaintenanceTest extends TestCase
{
    protected function setUp(): void
    {
        // The named locks' names are keyed by the database name
        define('DB_NAME', 'domainmod_test');
    }

    protected function tearDown(): void
    {
        RestoreLock::$test_state = null;
        ChangeHistory::forgetAvailability();
    }

    private static function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    // A method's source, from its declaration to the next one
    private static function method($source, $name)
    {
        $start = strpos($source, 'function ' . $name . '(');
        $rest = substr($source, $start + 10);
        $found = preg_match('/\n    (public|protected)( static)? function /', $rest, $match, PREG_OFFSET_CAPTURE);
        return $found ? substr($source, $start, $match[0][1] + 10) : substr($source, $start);
    }

    /*
     * A stand-in connection with the history on, for the unused domain fee delete: fees 1 to $count are unused, and
     * fee $taken is given to a domain by another request before the shared locking read sees it. $delete_short makes the
     * delete remove one fee fewer than it was sent.
     */
    private function feePdo($count, $taken, $delete_short = false)
    {
        $pdo = new class(array()) extends RecordingPdo {
            protected $next_id = 100;
            public function lastInsertId(?string $name = null): string|false
            {
                return (string) $this->next_id++;
            }
        };
        $in = function ($sql) {
            return preg_match('/IN \(([0-9,]+)\)/', $sql, $match) ? array_map('intval', explode(',', $match[1])) : array();
        };
        $answers = array(
            'GET_LOCK' => array(array(array('1'))),
            'WHERE f.id > :last' => function ($sql, array $params) use ($count) {
                $rows = array();
                for ($id = (int) $params['last'] + 1; $id <= $count && count($rows) < ChangeHistory::MAX_CHUNK; $id++) $rows[] = array($id);
                return $rows;
            },
            'SELECT DISTINCT fee_id' => function ($sql) use ($in, $taken) {
                return in_array($taken, $in($sql), true) ? array(array($taken)) : array();
            },
            'DELETE FROM fees' => function ($sql) use ($in, $delete_short) {
                $ids = $in($sql);
                if ($delete_short) array_pop($ids);
                return array_map(function ($id) { return array($id); }, $ids);
            },
            // The fees' delete snapshots (and their names), read by ChangeHistoryOperation::deleting()
            'FROM fees AS i' => function ($sql) use ($in) {
                return array_map(function ($id) {
                    return array('item_id' => $id, 'item_name' => '', 'item_fee_id' => 0, 'item_currency_id' => 1,
                        'x_insert_time' => '2026-11-27 10:00:00');
                }, $in($sql));
            });
        (new \ReflectionProperty($pdo, 'answers'))->setValue($pdo, $answers);
        (new \ReflectionProperty(ChangeHistory::class, 'available'))->setValue(null, array(spl_object_id($pdo) => true));
        RestoreLock::$test_state = array('state' => 'held', 'flag' => false);
        return $pdo;
    }

    private function maintenance(RecordingPdo $pdo)
    {
        return Instance::withoutConstructor(Maintenance::class, array('deeb' => (object) array('cnxx' => $pdo)));
    }

    // The item ids of the history rows written, by change type, from the multi-row INSERTs' values (18 a row)
    private function recordedIds(RecordingPdo $pdo, $change_type)
    {
        $ids = array();
        foreach ($pdo->statementsWith('INSERT INTO change_history') as $insert) {
            $values = array_values($insert['params']);
            for ($at = 0; $at + 17 < count($values); $at += 18) {
                if ($values[$at + 4] === $change_type) $ids[] = (int) $values[$at + 2];
            }
        }
        sort($ids);
        return $ids;
    }

    private function deletedIds(RecordingPdo $pdo)
    {
        $ids = array();
        foreach ($pdo->statementsWith('DELETE FROM fees') as $delete) {
            preg_match('/IN \(([0-9,]+)\)/', $delete['sql'], $match);
            $ids = array_merge($ids, array_map('intval', explode(',', $match[1])));
        }
        sort($ids);
        return $ids;
    }

    // More than MAX_CHUNK unused fees, one of them given to a domain during the run: the deleted ids and the recorded
    // delete rows match exactly, and the fee that was taken is neither deleted nor recorded
    public function testTheUnusedFeeDeleteRecordsExactlyTheFeesItDeletes()
    {
        $pdo = $this->feePdo(2500, 1500);
        $this->maintenance($pdo)->deleteUnusedFees('fees', 'domains', 3);

        $expected = array_values(array_diff(range(1, 2500), array(1500)));
        $this->assertSame($expected, $this->deletedIds($pdo));
        $this->assertSame($expected, $this->recordedIds($pdo, 'delete'));
        $this->assertCount(3, $pdo->statementsWith('DELETE FROM fees'));
        // Under the fee-change lock, in one maintenance action that commits
        $this->assertNotEmpty($pdo->statementsWith("GET_LOCK"));
        $operation = $pdo->statementsWith('INSERT INTO change_operations');
        $this->assertCount(1, $operation);
        $this->assertSame(array('maintenance', 'cleanup', 3), array($operation[0]['params']['source'], $operation[0]['params']['action'],
            $operation[0]['params']['user_id']));
        $this->assertNotEmpty($pdo->statementsWith('COMMIT'));
        $this->assertSame(array(), $pdo->statementsWith('ROLLBACK'));
        // The unused fees are locked before anything is read for their snapshots
        $this->assertStringContainsString('FOR UPDATE', $pdo->statementsWith('WHERE f.id > :last')[0]['sql']);
        $this->assertStringContainsString('LOCK IN SHARE MODE', $pdo->statementsWith('SELECT DISTINCT fee_id')[0]['sql']);
    }

    // A delete that removes a different number of fees than were recorded rolls the whole run back
    public function testADeleteThatDoesntMatchItsRecordsRollsBack()
    {
        $pdo = $this->feePdo(20, 0, true);
        try {
            $this->maintenance($pdo)->deleteUnusedFees('fees', 'domains');
            $this->fail('The mismatch was not refused');
        } catch (\RuntimeException $e) {
        }
        $this->assertNotEmpty($pdo->statementsWith('ROLLBACK'));
        $this->assertSame(array(), $pdo->statementsWith('COMMIT'));
    }

    // A failed history write rolls the deletes back
    public function testAFailedHistoryWriteRollsTheDeletesBack()
    {
        $pdo = $this->feePdo(20, 0);
        $answers = (new \ReflectionProperty($pdo, 'answers'))->getValue($pdo);
        $answers = array('INSERT INTO change_history' => new \PDOException('Disk full')) + $answers;
        (new \ReflectionProperty($pdo, 'answers'))->setValue($pdo, $answers);
        try {
            $this->maintenance($pdo)->deleteUnusedFees('fees', 'domains');
            $this->fail('The failed write was not thrown');
        } catch (\PDOException $e) {
        }
        $this->assertNotEmpty($pdo->statementsWith('ROLLBACK'));
        $this->assertSame(array(), $pdo->statementsWith('COMMIT'));
        $this->assertSame(array(), $pdo->statementsWith('DELETE FROM fees'));
    }

    // A quiet day: no unused fees and no invalid API IP address writes no history at all
    public function testAQuietCleanupWritesNothing()
    {
        $pdo = $this->feePdo(0, 0);
        $answers = (new \ReflectionProperty($pdo, 'answers'))->getValue($pdo);
        $answers = array('SELECT id FROM ip_addresses LIMIT 1' => array(array(array(4)))) + $answers;
        (new \ReflectionProperty($pdo, 'answers'))->setValue($pdo, $answers);
        $maintenance = $this->maintenance($pdo);
        $maintenance->deleteUnusedFees('fees', 'domains');
        $maintenance->zeroInvalidIpIds();
        $this->assertSame(array(), $pdo->statementsWith('INSERT INTO change_history'));
        $this->assertSame(array(), $pdo->statementsWith('INSERT INTO change_operations'));
        $this->assertSame(array(), $pdo->statementsWith('UPDATE registrar_accounts'));
    }

    // Only domain and SSL fees are ever deleted as unused (a hosting fee is often added before its first service)
    public function testOnlyDomainAndSslFeesAreDeleted()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->maintenance($this->feePdo(0, 0))->deleteUnusedFees('hosting_fees', 'hosting_services');
    }

    // Each of the clean-up's writes to an audited table is recorded in a maintenance action, under its own rules
    public function testEveryCleanupWriteIsRecorded()
    {
        $source = self::source('classes/DomainMOD/Maintenance.php');

        // The fee TLDs inside the clean-up's action: only the fees that change are captured, before the UPDATE
        $this->assertStringContainsString('$this->lowercaseTlds($history_op);', self::method($source, 'performCleanup'));
        $tlds = self::method($source, 'lowercaseTlds');
        $this->assertLessThan(strpos($tlds, 'UPDATE fees SET tld = LOWER(tld)'), strpos($tlds, "->capture('dom_fee'"));
        $this->assertGreaterThan(strpos($tlds, 'UPDATE fees SET tld = LOWER(tld)'), strpos($tlds, '->compare($history_before)'));

        // The API IP clean-up in its own action, captured before the UPDATE and compared after it
        $ip = self::method($source, 'zeroInvalidIpIds');
        $this->assertStringContainsString('ChangeHistory::SOURCE_MAINTENANCE', $ip);
        $this->assertLessThan(strpos($ip, 'UPDATE registrar_accounts'), strpos($ip, "->capture('reg_acct'"));
        $this->assertGreaterThan(strpos($ip, 'UPDATE registrar_accounts'), strpos($ip, '->compare($history_before)'));
        $this->assertLessThan(strpos($ip, '$pdo->commit()'), strpos($ip, '$history_op->finish();'));

        // The unused fees: the fee-change lock, delete rows before the DELETE, and a check that they match
        $fees = self::method($source, 'deleteUnusedFees');
        $this->assertLessThan(strpos($fees, 'DELETE FROM'), strpos($fees, '->deleting('));
        $this->assertStringContainsString("holdNamedLock('domainmod_fee_changes_'", $fees);
        $this->assertStringContainsString('$stmt->rowCount() !== count($unused)', $fees);

        // Who started the clean-up is passed to each step's action
        foreach (array("deleteUnusedFees('fees', 'domains', (int) \$user_id)", "deleteUnusedFees('ssl_fees', 'ssl_certs', (int) \$user_id)",
                     'zeroInvalidIpIds((int) $user_id)', 'sweepSubdomains($pdo, (int) $user_id)') as $call) {
            $this->assertStringContainsString($call, self::method($source, 'performCleanup'), $call);
        }

        // The IDN upgrade's fee merges and segment rewrites stay unrecorded: they run only in database updates from
        // before the history existed
        foreach (array('normalizeIdnData', 'normalizeIdnTable', 'normalizeIdnFees', 'normalizeIdnSegments') as $name) {
            $this->assertStringNotContainsString('ChangeHistory', self::method($source, $name), $name);
        }
    }

    /*
     * The orphaned subdomain sweep: each subdomain whose domain is gone gets a delete row (through deleteLocked(), which
     * also records its certificates' subdomain_id), and each certificate pointing at a subdomain that was already gone a
     * subdomain_id row, in two maintenance actions that each commit with their changes
     */
    public function testTheOrphanedSubdomainSweepIsRecorded()
    {
        $sweep = self::method(self::source('classes/DomainMOD/Subdomains.php'), 'sweepOrphans');
        $this->assertStringContainsString('->deleteLocked($orphans, $history_op)', $sweep);
        $this->assertLessThan(strpos($sweep, 'UPDATE ssl_certs SET subdomain_id = 0'), strpos($sweep, "->capture('ssl', \$chunk, array('subdomain_id'))"));
        $this->assertGreaterThan(strpos($sweep, 'UPDATE ssl_certs SET subdomain_id = 0'), strpos($sweep, '->compare($history_before)'));
        // Two maintenance actions, each in its own transaction, so the certificates are never locked out of id order: the
        // orphaned subdomains (with their certificates) first, then the certificates whose subdomain is already gone, all
        // locked at once in id order
        $this->assertSame(2, substr_count($sweep, 'self::cleanupAction($pdo, $user_id, function (ChangeHistoryOperation $history_op) use ($pdo) {'));
        $this->assertGreaterThan(strpos($sweep, '->deleteLocked($orphans, $history_op)'), strrpos($sweep, 'self::cleanupAction('));
        $this->assertLessThan(strpos($sweep, "->capture('ssl', \$chunk"), strrpos($sweep, 'self::cleanupAction('));
        $this->assertStringContainsString("ORDER BY sc.id\n                FOR UPDATE", $sweep);
        $action = self::method(self::source('classes/DomainMOD/Subdomains.php'), 'cleanupAction');
        $this->assertStringContainsString('ChangeHistory::SOURCE_MAINTENANCE', $action);
        $this->assertLessThan(strpos($action, '$history_op->finish();'), strpos($action, '$work($history_op);'));
        $this->assertLessThan(strpos($action, '$pdo->commit()'), strpos($action, '$history_op->finish();'));
        // The joined deletes are gone: a subdomain is deleted only after its delete row is written
        $this->assertDoesNotMatchRegularExpression('/DELETE s\s+FROM subdomains/', $sweep);
        $locked = self::method(self::source('classes/DomainMOD/Subdomains.php'), 'deleteLocked');
        $this->assertLessThan(strpos($locked, 'DELETE FROM subdomains'), strpos($locked, "->deleting('subdomain'"));
    }

    /*
     * The RDAP import's resolver lets go of the caller's action once its transaction ends, so the action's named locks
     * (the fee-change and hostname locks) go with it, not with the next domain's lookup. A registrar account created
     * inside an action locks its registrar first, as the Add Registrar Account page does, so its snapshot's shared
     * read of the registrar never waits on an API switch that waits on the new account.
     */
    public function testTheImportsLocksAreLetGoAndTakenInOrder()
    {
        $rdap = self::source('classes/DomainMOD/RdapAssets.php');
        $this->assertSame(2, substr_count($rdap, '$this->history_op = null;'));
        foreach (array('remember', 'forget') as $name) {
            $this->assertStringContainsString('$this->history_op = null;', self::method($rdap, $name), $name);
        }
        $create = self::method(self::source('classes/DomainMOD/Assets.php'), 'createRegistrarAccount');
        $lock = strpos($create, "FROM registrars\n                WHERE id = :registrar_id\n                LOCK IN SHARE MODE");
        $this->assertNotFalse($lock);
        $this->assertLessThan(strpos($create, 'INSERT INTO registrar_accounts'), $lock);
    }

} //@formatter:on
