<?php
/**
 * /tests/Unit/DomainAddDuplicateTest.php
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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * A domain added by hand while an import (the Domain Queue or the CSV importer) added the same name could be inserted
 * twice, since each add checked the name with a plain read that can still see its transaction's earlier snapshot, or
 * before its transaction began. Every add now checks again under the fee lock they all take, as a locking read, just
 * before its insert.
 */
class DomainAddDuplicateTest extends TestCase
{
    public function testTheNameChecksAreLockingReads()
    {
        $domain = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Domain.php');
        $this->assertMatchesRegularExpression('/function checkDomainExistence\(\$domain\).*?WHERE domain = :domain\s+LIMIT 1\s+FOR UPDATE"\);/s', $domain);
        $queue = file_get_contents(DIR_ROOT . '/classes/DomainMOD/DomainQueue.php');
        $this->assertMatchesRegularExpression('/function getDomainIdByName\(\$domain\).*?WHERE domain = :domain\s+LIMIT 1\s+FOR UPDATE"\);/s', $queue);
    }

    public static function pages()
    {
        return array(
            'add domain' => array('domains/add.php', '$fee_peers = $maint->captureFeePeers('),
            'queue edit' => array('queue/edit/index.php', '$fee_peers = $maint->captureFeePeers('),
            'bulk add' => array('bulk/main/index.php', '$history_op->holdNamedLock(\'domainmod_fee_changes_\''),
        );
    }

    #[DataProvider('pages')]
    public function testTheAddChecksAgainUnderTheFeeLockBeforeItsInsert($page, $lock)
    {
        $source = file_get_contents(DIR_ROOT . '/' . $page);
        $at = strpos($source, $lock);
        $this->assertNotFalse($at, $page);
        $check = strpos($source, 'checkDomainExistence($new_domain)', $at);
        $this->assertNotFalse($check, $page . ': checked after the lock');
        $this->assertLessThan(strpos($source, 'INSERT INTO domains', $at), $check, $page . ': before the insert');
        $this->assertStringContainsString('$pdo->rollback();', substr($source, $check, 600), $page);
    }

    // The importers take the fee lock first and keep it, in the same transaction, until after the locking name check
    // and the insert: the CSV Importer for the whole file, and the Domain Queue for each queued domain (both runs)
    public function testTheImportersCheckUnderTheFeeLockTheyHold()
    {
        $lock = "holdNamedLock('domainmod_fee_changes_'";
        $csv = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Csv.php');
        $at = strpos($csv, $lock);
        $this->assertNotFalse($at);
        $add = strpos($csv, '$this->domainadd->addDomainFull(', $at);
        $this->assertNotFalse($add);
        $this->assertLessThan(strpos($csv, '$this->deeb->cnxx->commit();', $add), $add);
        $this->assertStringNotContainsString('RELEASE_LOCK', $csv);
        $add_class = file_get_contents(DIR_ROOT . '/classes/DomainMOD/DomainAdd.php');
        $this->assertStringContainsString('if ($this->domain->checkDomainExistence($domain) == true) {', $add_class);

        $queue = file_get_contents(DIR_ROOT . '/classes/DomainMOD/DomainQueue.php');
        $runs = 0;
        $offset = 0;
        while (($at = strpos($queue, '_fee_lock->' . $lock, $offset)) !== false) {
            $check = strpos($queue, '$existing_domain_id = $this->getDomainIdByName($row->domain);', $at);
            $this->assertNotFalse($check);
            $this->assertLessThan(strpos($queue, '$pdo->commit();', $at), $check, 'checked before the commit ends the lock');
            $offset = $check;
            $runs++;
        }
        $this->assertSame(2, $runs);
    }

} //@formatter:on
