<?php
/**
 * /tests/Unit/AuditTrailRecorderTest.php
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
use DomainMOD\ChangeHistoryOperation;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The audit trail's recorder (AUDIT-TRAIL-PLAN.local.md): secrets recorded as Changed only, with no value, hash, or
 * length anywhere a row or snapshot could hold one, a registrar account's Account ID as a secret while its registrar
 * keeps one there, a fee's own amounts with their currency, events once per action, item, and field, and a segment's
 * domain list as counts and a sample
 */
class AuditTrailRecorderTest extends TestCase
{
    // A registrar account's row as readImages() reads it: each field's alias in FIELDS then SECRET order
    private function accountRow($id, array $values)
    {
        $fields = ChangeHistory::fields('reg_acct');
        $row = array('item_id' => $id, 'item_name' => '', 'item_fee_id' => 0, 'item_account_stored' => (string) ($values['account_id'] ?? ''),
            'item_registrar_id' => $values['registrar_id'] ?? 1, 'x_creation_type_id' => 1, 'x_created_by' => 1,
            'x_insert_time' => '2026-11-27 10:00:00');
        $n = 0;
        foreach ($fields as $field => $kind) {
            $value = $values[$field] ?? '';
            // A secret comes back as the database's SHA-256 of it, except the encrypted ones, read as stored and hashed in
            // PHP once opened (see ChangeHistory::ENCRYPTED)
            $row['v' . $n] = ($kind === 'secret' && !in_array($field, ChangeHistory::ENCRYPTED['reg_acct'], true)) ? hash('sha256', (string) $value) : $value;
            $n++;
        }
        return $row;
    }

    /*
     * A stand-in connection whose registrar account 5 reads as $states, one per capture or compare in turn, with
     * registrar 2's API keeping a secret in the Account ID (OVH) and registrar 1's not
     */
    private function accountPdo(array $states)
    {
        // (the names' query first, since it reads the same table)
        $pdo = new AuditTrailPdo(array(
            'SELECT i.id, CONCAT' => array(array(array(5, 'Example, Owner (user)'))),
            'FROM registrar_accounts AS i' => function () use (&$states) {
                $state = count($states) > 1 ? array_shift($states) : reset($states);
                return array($this->accountRow(5, $state));
            },
            'FROM registrars AS r' => array(array(array(2, 'OVH'))),
            'SELECT username FROM users' => array(array(array('admin')))));
        return $pdo;
    }

    private function historyInserts(RecordingPdo $pdo)
    {
        return $pdo->statementsWith('INSERT INTO change_history');
    }

    // Every value one history insert sent, as one string, to look for a secret anywhere in it
    private function sentText(RecordingPdo $pdo)
    {
        $text = '';
        foreach ($pdo->log as $entry) $text .= ' ' . implode(' ', array_map('strval', $entry['params']));
        return $text;
    }

    public function testASecretIsReadAsItsHashOnly()
    {
        $pdo = $this->accountPdo(array(array('password' => 'hunter2')));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $op->capture('reg_acct', array(5));
        $read = $pdo->statementsWith('FOR UPDATE')[0]['sql'];
        // The encrypted ones are read as stored, opened, and kept as a hash of the opened value in memory only (see
        // SecretBox), and the others are hashed by the database
        $this->assertStringContainsString('i.`password` AS', $read);
        $this->assertStringContainsString('i.`api_key` AS', $read);
        $this->assertStringContainsString("SHA2(COALESCE(i.`notes`, ''), 256) AS", $read);
        $this->assertStringNotContainsString('hunter2', $this->sentText($pdo));
    }

    public function testAChangedSecretIsRecordedAsChangedOnly()
    {
        $pdo = $this->accountPdo(array(array('password' => 'old secret', 'notes' => 'key ABC123'),
            array('password' => 'new secret', 'notes' => '')));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $before = $op->capture('reg_acct', array(5));
        $op->compare($before);
        $inserts = $this->historyInserts($pdo);
        $this->assertCount(1, $inserts);
        $params = $inserts[0]['params'];
        // Two rows (password and notes), each with empty values and displays, no hash or length, and the secret code
        $this->assertContains('password', $params);
        $this->assertContains('notes', $params);
        $this->assertSame(2, count(array_keys($params, 'secret', true)));
        $sent = $this->sentText($pdo);
        foreach (array('old secret', 'new secret', 'ABC123', hash('sha256', 'old secret'), hash('sha256', 'new secret'),
                     hash('sha256', 'key ABC123')) as $secret) {
            $this->assertStringNotContainsString($secret, $sent, $secret);
        }
    }

    // A credential retyped unchanged records nothing, since it's compared by its opened value
    public function testARetypedCredentialIsNoChange()
    {
        $pdo = $this->accountPdo(array(array('password' => 'hunter2'), array('password' => 'hunter2')));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $op->compare($op->capture('reg_acct', array(5)));
        $this->assertSame(array(), $this->historyInserts($pdo));
    }

    public function testTwoEmptySecretsAreNoChange()
    {
        $pdo = $this->accountPdo(array(array('password' => ''), array('password' => '')));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $op->compare($op->capture('reg_acct', array(5)));
        $this->assertSame(array(), $this->historyInserts($pdo));
    }

    // A captured, B written, B captured, A written: back where the action started, so no row stays
    public function testASecretChangedAndChangedBackAcrossTwoCapturesLeavesNoRow()
    {
        $pdo = $this->accountPdo(array(array('password' => 'A'), array('password' => 'B'), array('password' => 'B'),
            array('password' => 'A')));
        $pdo->answers_extra = function ($sql) {
            if (strpos($sql, 'FROM change_history') !== false && strpos($sql, 'operation_id = :operation_id') !== false
                && strpos($sql, 'SELECT id, item_id, field') !== false) {
                return array(array('id' => 77, 'item_id' => 5, 'field' => 'password', 'old_value' => '', 'old_display' => '',
                    'old_hash' => '', 'old_length' => 0, 'detail' => 'secret'));
            }
            return null;
        };
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $op->compare($op->capture('reg_acct', array(5)));
        $this->assertCount(1, $this->historyInserts($pdo));
        $op->compare($op->capture('reg_acct', array(5)));
        // The second change finds the row the first wrote and removes it, since the value is back to the first hash
        $this->assertCount(1, $pdo->statementsWith('DELETE FROM change_history WHERE id = :id'));
        $this->assertCount(1, $this->historyInserts($pdo));
    }

    // An Account ID is the registrar's own account number, recorded as text, unless its registrar keeps a secret there
    public function testAnAccountIdIsTextForAnOrdinaryRegistrarAndASecretForOne()
    {
        $pdo = $this->accountPdo(array(array('registrar_id' => 1, 'account_id' => '12345'), array('registrar_id' => 1, 'account_id' => '67890')));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $op->compare($op->capture('reg_acct', array(5)));
        $params = $this->historyInserts($pdo)[0]['params'];
        $this->assertContains('12345', $params);
        $this->assertContains('67890', $params);

        $pdo = $this->accountPdo(array(array('registrar_id' => 2, 'account_id' => 'consumer-key-1'), array('registrar_id' => 2, 'account_id' => 'consumer-key-2')));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $op->compare($op->capture('reg_acct', array(5)));
        $sent = $this->sentText($pdo);
        $this->assertStringNotContainsString('consumer-key', $sent);
        $this->assertContains('secret', $this->historyInserts($pdo)[0]['params']);

        // A switch from an ordinary registrar to one that keeps a secret there is compared as a secret too
        $pdo = $this->accountPdo(array(array('registrar_id' => 1, 'account_id' => '12345'), array('registrar_id' => 2, 'account_id' => 'consumer-key')));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $op->compare($op->capture('reg_acct', array(5)));
        $this->assertStringNotContainsString('consumer-key', $this->sentText($pdo));
        $this->assertStringNotContainsString('12345', $this->sentText($pdo));
    }

    /*
     * The registrar's API is read with a shared locking read, so it's the one committed now: a plain read in a delete's
     * transaction would use the snapshot from its first read, before the account was locked, and could miss an API switch
     * to OVH committed in between, recording the consumer key saved after it as a plain Account ID
     */
    public function testTheAccountIdsRegistrarApiIsACurrentRead()
    {
        $pdo = $this->accountPdo(array(array('registrar_id' => 2, 'account_id' => 'consumer-key')));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $op->capture('reg_acct', array(5));
        $reads = $pdo->statementsWith('FROM registrars AS r');
        $this->assertCount(1, $reads);
        $this->assertStringContainsString('LOCK IN SHARE MODE', $reads[0]['sql']);
    }

    // A create or delete snapshot never holds a secret (its value, hash, or length), nor a secret Account ID
    public function testASnapshotLeavesSecretsOut()
    {
        $pdo = $this->accountPdo(array(array('registrar_id' => 2, 'password' => 'hunter2', 'account_id' => 'consumer-key',
            'username' => 'someone', 'notes' => 'my api key')));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $op->deleting('reg_acct', array(5));
        $snapshot = '';
        foreach ($this->historyInserts($pdo)[0]['params'] as $param) {
            if (is_string($param) && strpos($param, '{') === 0) $snapshot = $param;
        }
        $this->assertNotSame('', $snapshot);
        $decoded = json_decode($snapshot, true);
        foreach (ChangeHistory::SECRET['reg_acct'] as $secret) $this->assertArrayNotHasKey($secret, $decoded, $secret);
        $this->assertArrayNotHasKey('account_id', $decoded);
        $this->assertSame('someone', $decoded['username']['v']);
        $this->assertStringNotContainsString('hunter2', $this->sentText($pdo));
        $this->assertStringNotContainsString(hash('sha256', 'hunter2'), $this->sentText($pdo));
    }

    // A fee's amounts compare with the fee's own currency: CAD 10.00 to USD 10.00 changes every amount
    public function testAFeeMovedToAnotherCurrencyRecordsItsAmounts()
    {
        $reads = array(array(3, 10.0), array(4, 10.0));
        $pdo = new AuditTrailPdo(array(
            'SELECT i.id, CONCAT' => array(array(array(9, 'Example (.com)'))),
            'FROM fees AS i' => function () use (&$reads) {
                list($currency, $amount) = count($reads) > 1 ? array_shift($reads) : reset($reads);
                $row = array('item_id' => 9, 'item_name' => '', 'item_fee_id' => 0, 'item_currency_id' => $currency);
                $n = 0;
                foreach (ChangeHistory::fields('dom_fee') as $field => $kind) {
                    $row['v' . $n++] = $kind === 'money' ? $amount : ($field === 'currency_id' ? $currency : ($field === 'tld' ? 'com' : 1));
                }
                return array($row);
            },
            'FROM currencies' => function ($sql) {
                return array(array(3, 'CAD'), array(4, 'USD'));
            },
            'SELECT username FROM users' => array(array(array('admin')))));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $op->compare($op->capture('dom_fee', array(9)));
        $params = $this->historyInserts($pdo)[0]['params'];
        foreach (array('initial_fee', 'renewal_fee', 'transfer_fee', 'privacy_fee', 'misc_fee', 'currency_id') as $field) {
            $this->assertContains($field, $params, $field);
        }
        $this->assertContains('CAD', $params);
        $this->assertContains('USD', $params);
        $this->assertTrue(ChangeHistory::same('money', array('v' => '10', 'd' => 'USD'), array('v' => '10.00', 'd' => 'USD')));
        $this->assertFalse(ChangeHistory::same('money', array('v' => '10', 'd' => 'CAD'), array('v' => '10.00', 'd' => 'USD')));
    }

    // An event is written once per action, item, and field, with its code as the new value and 'event' in its detail
    public function testAnEventIsWrittenOncePerActionItemAndField()
    {
        $pdo = new AuditTrailPdo(array('FROM users AS i WHERE i.id IN' => array(array(array(4, 'Ann Lee (ann)'))),
            'SELECT username FROM users' => array(array(array('admin')))));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ACCOUNT, 4);
        $op->event('user', 4, 'recovery_codes', 'regenerated');
        $op->event('user', 4, 'recovery_codes', 'regenerated');
        $op->event('user', 4, 'devices_forgotten', 'forgotten');
        $inserts = $this->historyInserts($pdo);
        $this->assertCount(2, $inserts);
        $this->assertContains('event', $inserts[0]['params']);
        $this->assertContains('regenerated', $inserts[0]['params']);
        // A new action records it again (two regenerations in two actions are two rows)
        $op->finish();
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ACCOUNT, 4);
        $op->event('user', 4, 'recovery_codes', 'regenerated');
        $this->assertCount(3, $this->historyInserts($pdo));
        // Before the database update, nothing
        $off = new ChangeHistoryOperation($pdo, false, ChangeHistory::SOURCE_ACCOUNT, 4);
        $off->event('user', 4, 'recovery_codes', 'regenerated');
        $this->assertCount(3, $this->historyInserts($pdo));
    }

    // A segment's list: the counts removed and added, and at most SEGMENT_SAMPLE names of each, in alphabetical order
    public function testASegmentsListIsRecordedAsCountsAndASample()
    {
        $old = array();
        for ($n = 1; $n <= 120; $n++) $old[] = sprintf('d%03d.com', $n);
        $new = array_slice($old, 10);
        $new[] = 'zz.com';
        list($removed, $added) = ChangeHistory::segmentListChange($old, $new);
        $this->assertSame(10, count($removed));
        $this->assertSame(array('zz.com'), $added);
        $this->assertSame('d001.com', $removed[0]);

        $pdo = new AuditTrailPdo(array('FROM segments WHERE id IN' => array(array(array(3, 'Seg'))),
            'SELECT username FROM users' => array(array(array('admin')))));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_SEGMENT, 1);
        $many = array();
        for ($n = 1; $n <= 5000; $n++) $many[] = 'x' . $n . '.com';
        $op->recordSegmentDomains(3, $many, array());
        $params = $this->historyInserts($pdo)[0]['params'];
        $this->assertContains('domains', $params);
        $this->assertContains('5000', $params);
        $sample = '';
        foreach ($params as $param) {
            if (is_string($param) && strpos($param, "\n") !== false) $sample = $param;
        }
        $this->assertCount(ChangeHistory::SEGMENT_SAMPLE, explode("\n", $sample));
        // An unchanged list (reordered, or with a repeat) writes nothing
        $pdo = new AuditTrailPdo(array());
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_SEGMENT, 1);
        $op->recordSegmentDomains(3, array('b.com', 'a.com'), array('a.com', 'b.com', 'a.com'));
        $this->assertSame(array(), $this->historyInserts($pdo));
    }

    // The stored list (quoted and comma-separated) reads as the same bare names the edit page submits
    public function testTheStoredSegmentListDecodes()
    {
        $this->assertSame(array('a.com', 'b.com'), ChangeHistory::decodeSegmentList("'a.com','b.com'"));
        $this->assertSame(array(), ChangeHistory::decodeSegmentList(''));
        $this->assertSame(array(), ChangeHistory::decodeSegmentList("''"));
        $this->assertSame(array('a.com'), ChangeHistory::decodeSegmentList("'a.com'"));
    }

    // A type named from several columns gets its name from an unlocked read (ChangeHistory::NAMES)
    public function testATypeNamedFromSeveralColumnsReadsItsNameUnlocked()
    {
        $pdo = $this->accountPdo(array(array('username' => 'u')));
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 1);
        $images = $op->capture('reg_acct', array(5));
        $this->assertSame('Example, Owner (user)', $images['images'][5]['name']);
        $names = $pdo->statementsWith('SELECT i.id, CONCAT');
        $this->assertStringNotContainsString('FOR UPDATE', $names[0]['sql']);
        foreach (ChangeHistory::NAMES as $type => $sql) {
            $this->assertSame('', ChangeHistory::ITEM_TYPES[$type]['name'], $type);
            $this->assertStringContainsString('%s', $sql, $type);
        }
    }

} //@formatter:on

// RecordingPdo with insert ids, and an optional extra answer checked first ($answers_extra)
class AuditTrailPdo extends RecordingPdo
{
    public $answers_extra = null;
    protected $next_id = 100;

    public function lastInsertId(?string $name = null): string|false
    {
        return (string) $this->next_id++;
    }

    public function answer($sql, array $params)
    {
        if ($this->answers_extra !== null) {
            $rows = ($this->answers_extra)($sql, $params);
            if ($rows !== null) {
                $this->log[] = array('sql' => $sql, 'params' => $params);
                return $rows;
            }
        }
        return parent::answer($sql, $params);
    }
}
