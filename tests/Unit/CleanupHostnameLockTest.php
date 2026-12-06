<?php
/**
 * /tests/Unit/CleanupHostnameLockTest.php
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

use DomainMOD\Maintenance;
use DomainMOD\Subdomains;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The daily clean-up's domain lowercasing (5.01.0 small fixes). Domain and subdomain names are compared exactly, so a
 * legacy domain stored as Blog.Example.com didn't stop blog.example.com being added as a subdomain, and lowercasing it
 * then kept one hostname in two places. The clean-up now holds the hostname lock while it lowercases, as every other
 * write that changes a name does (in a short step of its own, so the lock isn't held while the fee steps run), and
 * leaves a name whose lowercase form is stored as a subdomain as it is.
 */
class CleanupHostnameLockTest extends TestCase
{
    protected function tearDown(): void
    {
        Subdomains::forgetAvailability();
    }

    private static function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    private function maintenance(RecordingPdo $pdo)
    {
        return Instance::withoutConstructor(Maintenance::class, array('deeb' => (object) array('cnxx' => $pdo)));
    }

    // A connection at $version, with the subdomain tables and columns there from 5.0.0
    private function pdo($version)
    {
        return new RecordingPdo(array(
            'SELECT db_version FROM settings' => array(array(array($version))),
            'INFORMATION_SCHEMA.TABLES' => array(array(array(3))),
            'INFORMATION_SCHEMA.COLUMNS' => array(array(array(5)))));
    }

    // Only the rows found are changed, and a name stored as a subdomain keeps its case
    public function testANameStoredAsASubdomainKeepsItsCase()
    {
        $pdo = $this->pdo('5.0.0');
        $this->maintenance($pdo)->lowercaseDomains(array(4, 9));
        $update = $pdo->statementsWith('UPDATE domains');
        $this->assertCount(1, $update);
        $this->assertStringContainsString('SET domain = LOWER(domain)', $update[0]['sql']);
        $this->assertStringContainsString('WHERE id IN (4,9)', $update[0]['sql']);
        $this->assertStringContainsString('AND BINARY domain <> BINARY LOWER(domain)', $update[0]['sql']);
        $this->assertStringContainsString('AND LOWER(domain) NOT IN (SELECT subdomain FROM subdomains)', $update[0]['sql']);
    }

    // Before the database update that adds subdomains, there's no subdomains table to check
    public function testBeforeSubdomainsEveryNameIsLowercased()
    {
        $pdo = $this->pdo('4.27.0');
        $this->maintenance($pdo)->lowercaseDomains(array(4));
        $update = $pdo->statementsWith('UPDATE domains');
        $this->assertCount(1, $update);
        $this->assertStringNotContainsString('subdomains', $update[0]['sql']);
    }

    // A day with no mixed-case names takes no lock and starts no transaction, after a plain read that locks nothing
    public function testAQuietDayTakesNoLock()
    {
        $pdo = $this->pdo('5.0.0');
        (new \ReflectionMethod(Maintenance::class, 'lowercaseDomainNames'))->invoke($this->maintenance($pdo), 0);
        $this->assertCount(1, $pdo->log);
        $this->assertStringContainsString('WHERE BINARY domain <> BINARY LOWER(domain)', $pdo->log[0]['sql']);
        $this->assertStringNotContainsString('FOR UPDATE', $pdo->log[0]['sql']);
    }

    /*
     * The names are lowercased in a short step of their own, before the fee steps' transaction, so the hostname lock is
     * never held while they wait for the fee-change lock. The lock comes before the step's transaction (Subdomains' lock
     * order), the names wait for the next run while it's busy, and it's let go however the step ends.
     */
    public function testTheCleanupHoldsTheHostnameLockOnlyForTheNames()
    {
        $source = self::source('classes/DomainMOD/Maintenance.php');
        $start = strpos($source, 'public function performCleanup(');
        $cleanup = substr($source, $start, strpos($source, '$this->hosting_fee_warning = \'\';', $start) - $start);
        $step = strpos($cleanup, '$this->lowercaseDomainNames((int) $user_id);');
        $this->assertNotFalse($step);
        $this->assertLessThan(strpos($cleanup, '$pdo->beginTransaction();'), $step);
        $this->assertStringNotContainsString('lockHostnames', $cleanup);
        $this->assertStringNotContainsString('$this->lowercaseDomains(', $cleanup);

        $start = strpos($source, 'protected function lowercaseDomainNames(');
        $names = substr($source, $start, strpos($source, 'public function lowercaseDomains(', $start) - $start);
        $lock = strpos($names, 'if (!Subdomains::lockHostnames($pdo)) return;');
        $this->assertNotFalse($lock);
        $this->assertLessThan($lock, strpos($names, 'if (!$found) return;'));
        // Inside the transaction, only the rows found are locked, by id
        $this->assertStringContainsString("WHERE id IN (\" . implode(',', \$chunk) . \")\n                      AND BINARY domain <> BINARY LOWER(domain)\n                    ORDER BY id\n                    FOR UPDATE", $names);
        $this->assertStringContainsString('$this->lowercaseDomains($ids);', $names);
        // The transaction starts inside the try whose finally lets the lock go, so a failed start can't keep it
        $try = strpos($names, 'try {');
        $this->assertLessThan($try, $lock);
        $this->assertLessThan(strpos($names, '$pdo->beginTransaction();'), $try);
        // Only the names that change are captured, before the UPDATE, and compared after it, in the step's own action
        $this->assertStringContainsString('ChangeHistory::SOURCE_MAINTENANCE', $names);
        $this->assertLessThan(strpos($names, '$this->lowercaseDomains($ids);'), strpos($names, "->capture('domain'"));
        $this->assertGreaterThan(strpos($names, '$this->lowercaseDomains($ids);'), strpos($names, '$history_op->compare($history_names);'));
        $this->assertLessThan(strpos($names, '$pdo->commit();'), strpos($names, '$history_op->finish();'));
        $this->assertMatchesRegularExpression('/\} finally \{\s+Subdomains::unlockHostnames\(\$pdo\);/', $names);
    }

} //@formatter:on
