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
 * The audit trail's clean-up writes (AUDIT-TRAIL-PLAN.local.md): the fee TLD lowercasing, the registrar accounts' API
 * IP clean-up, and the orphaned subdomain sweep, each recorded in a maintenance action that writes nothing on a quiet
 * day. The clean-up never deletes a fee. The IDN upgrade's fee merges stay unrecorded, as a past database update's
 * step.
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

    // A stand-in connection with the history on
    private function historyPdo()
    {
        $pdo = new class(array()) extends RecordingPdo {
            protected $next_id = 100;
            public function lastInsertId(?string $name = null): string|false
            {
                return (string) $this->next_id++;
            }
        };
        (new \ReflectionProperty(ChangeHistory::class, 'available'))->setValue(null, array(spl_object_id($pdo) => true));
        RestoreLock::$test_state = array('state' => 'held', 'flag' => false);
        return $pdo;
    }

    private function maintenance(RecordingPdo $pdo)
    {
        return Instance::withoutConstructor(Maintenance::class, array('deeb' => (object) array('cnxx' => $pdo)));
    }

    // A quiet day: no invalid API IP address writes no history at all
    public function testAQuietCleanupWritesNothing()
    {
        $pdo = $this->historyPdo();
        (new \ReflectionProperty($pdo, 'answers'))->setValue($pdo, array('SELECT id FROM ip_addresses LIMIT 1' => array(array(array(4)))));
        $this->maintenance($pdo)->zeroInvalidIpIds();
        $this->assertSame(array(), $pdo->statementsWith('INSERT INTO change_history'));
        $this->assertSame(array(), $pdo->statementsWith('INSERT INTO change_operations'));
        $this->assertSame(array(), $pdo->statementsWith('UPDATE registrar_accounts'));
    }

    /*
     * The clean-up never deletes a fee, used or not, since a fee is often entered before its first domain, hosting
     * service, or SSL certificate (until 5.01.0, it deleted every domain and SSL fee no item used, so a fee entered
     * ahead of its first domain was gone the next morning). A fee nothing uses is deleted from its own edit page.
     */
    public function testTheCleanupNeverDeletesAFee()
    {
        $source = self::source('classes/DomainMOD/Maintenance.php');
        $this->assertStringNotContainsString('deleteUnusedFees', $source);
        $cleanup = self::method($source, 'performCleanup');
        $this->assertNotSame('', $cleanup);
        foreach (array('fees', 'ssl_fees', 'hosting_fees') as $table) {
            $this->assertDoesNotMatchRegularExpression('/DELETE\s+FROM\s+`?' . $table . '`?\b/i', $cleanup, $table);
        }
        // Nor does any step it calls on this class (the IDN upgrade's fee merge runs only in a database update)
        preg_match_all('/\$this->(\w+)\(/', $cleanup, $calls);
        foreach (array_unique($calls[1]) as $name) {
            if (strpos($source, 'function ' . $name . '(') === false) continue;
            $this->assertDoesNotMatchRegularExpression('/DELETE\s+FROM\s+`?(ssl_|hosting_)?fees`?\b/i', self::method($source, $name), $name);
        }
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

        // Who started the clean-up is passed to each step's action
        foreach (array('zeroInvalidIpIds((int) $user_id)', 'sweepSubdomains($pdo, (int) $user_id)') as $call) {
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
