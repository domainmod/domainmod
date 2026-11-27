<?php
/**
 * /tests/Unit/RenewSharedNameTest.php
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

use DomainMOD\Domain;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\TestCase;

/*
 * With two domain records of one name and different expiry dates, the Bulk Updater's Renew Domains once read one
 * record's expiry and wrote its new date onto both, and its full renewal updated by name inside a loop over both
 * records, so each was renewed twice. Each record is now renewed once, by its id, from its own expiry date.
 */
class RenewSharedNameTest extends TestCase
{
    private function pdo()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        // PDO::connect() and the Pdo\Sqlite class arrived in PHP 8.4. The shipped vendor/ has a Pdo\Sqlite stub for older
        // versions, so class_exists() can be true on PHP 8.3 while PDO::connect() isn't there, and the version decides.
        $pdo = PHP_VERSION_ID >= 80400 ? \PDO::connect('sqlite::memory:') : new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        $pdo->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY, domain TEXT, expiry_date TEXT, notes TEXT, update_time TEXT)");
        $pdo->exec("INSERT INTO domains VALUES (1, 'example.com', '2026-03-01', 'first', ''), (2, 'example.com', '2027-06-15', 'second', ''), (3, 'other.com', '2026-01-01', '', '')");
        return $pdo;
    }

    private function domain(\PDO $pdo)
    {
        $time = new class { public function stamp() { return '2026-11-27 12:00:00'; } };
        return Instance::withoutConstructor(Domain::class, array('deeb' => (object) array('cnxx' => $pdo), 'time' => $time));
    }

    public function testEachRecordIsRenewedOnceFromItsOwnExpiry()
    {
        $pdo = $this->pdo();
        $this->domain($pdo)->renew('example.com', 2, '');

        $rows = $pdo->query("SELECT id, expiry_date, update_time FROM domains ORDER BY id")->fetchAll();
        $this->assertSame('2028-03-01', $rows[0]->expiry_date);
        $this->assertSame('2029-06-15', $rows[1]->expiry_date);
        $this->assertSame('2026-01-01', $rows[2]->expiry_date, 'another name is untouched');
        $this->assertSame('2026-11-27 12:00:00', $rows[0]->update_time);
    }

    public function testTheNoteIsAddedToEachRecordOnce()
    {
        $pdo = $this->pdo();
        $concat = function (...$parts) { return implode('', $parts); };
        if ($pdo instanceof \Pdo\Sqlite) $pdo->createFunction('CONCAT', $concat); else $pdo->sqliteCreateFunction('CONCAT', $concat);
        $this->domain($pdo)->renew('example.com', 1, 'Renewed');

        $notes = $pdo->query("SELECT notes FROM domains WHERE domain = 'example.com' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(array("Renewed\r\n\r\nfirst", "Renewed\r\n\r\nsecond"), $notes);
    }

    // The full renewal (FR) reads each record's id and updates by it, never by name
    public function testTheFullRenewalUpdatesByIdNotByName()
    {
        $source = file_get_contents(DIR_ROOT . '/bulk/main/index.php');
        $start = strpos($source, '} elseif ($action == "FR") {');
        $branch = substr($source, $start, strpos($source, '} elseif ($action ==', $start + 10) - $start);
        $this->assertStringContainsString('SELECT id, domain, expiry_date', $branch);
        $this->assertSame(2, substr_count($branch, 'WHERE id = :domain_id'));
        $this->assertStringNotContainsString('WHERE domain = :domain', $branch);
    }

} //@formatter:on
