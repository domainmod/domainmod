<?php
/**
 * /tests/Unit/AuditTrailAssetPagesTest.php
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
 * The audit trail's asset pages (AUDIT-TRAIL-PLAN.local.md, "Where each change is recorded"): every asset add, edit,
 * and delete page records its own row in the Change History (source asset), a delete records the fees it takes with it,
 * each in the same action, the registrar's API switch records the accounts whose Account ID it clears, and the success
 * message is set only after the commit
 */
class AuditTrailAssetPagesTest extends TestCase
{
    private static function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    // Each page: the item type it records, and how (created after its insert, captured and compared around its save, and
    // a delete row before its delete)
    public static function pages()
    {
        return array(
            'owner add' => array('assets/add/account-owner.php', 'owner', array('created')),
            'category add' => array('assets/add/category.php', 'category', array('created')),
            'dns add' => array('assets/add/dns.php', 'dns', array('created')),
            'service type add' => array('assets/add/hosting-type.php', 'host_type', array('created')),
            'hosting provider add' => array('assets/add/host.php', 'host_prov', array('created')),
            'hosting account add' => array('assets/add/hosting-provider-account.php', 'host_acct', array('created')),
            'ip address add' => array('assets/add/ip-address.php', 'ip', array('created')),
            'registrar add' => array('assets/add/registrar.php', 'registrar', array('created')),
            'registrar account add' => array('assets/add/registrar-account.php', 'reg_acct', array('created')),
            'ssl provider add' => array('assets/add/ssl-provider.php', 'ssl_prov', array('created')),
            'ssl account add' => array('assets/add/ssl-provider-account.php', 'ssl_acct', array('created')),
            'ssl type add' => array('assets/add/ssl-type.php', 'ssl_type', array('created')),
            'registrar fee add' => array('assets/add/registrar-fee.php', 'dom_fee', array('created')),
            'ssl fee add' => array('assets/add/ssl-provider-fee.php', 'ssl_fee', array('created')),
            'hosting fee add' => array('assets/add/hosting-fee.php', 'host_fee', array('created')),
            'owner edit' => array('assets/edit/account-owner.php', 'owner', array('capture', 'deleting')),
            'category edit' => array('assets/edit/category.php', 'category', array('capture', 'deleting')),
            'dns edit' => array('assets/edit/dns.php', 'dns', array('capture', 'deleting')),
            'service type edit' => array('assets/edit/hosting-type.php', 'host_type', array('capture', 'deleting')),
            'hosting provider edit' => array('assets/edit/host.php', 'host_prov', array('capture', 'deleting')),
            'hosting account edit' => array('assets/edit/hosting-provider-account.php', 'host_acct', array('capture', 'deleting')),
            'ip address edit' => array('assets/edit/ip-address.php', 'ip', array('capture', 'deleting')),
            'registrar edit' => array('assets/edit/registrar.php', 'registrar', array('capture', 'deleting')),
            'registrar account edit' => array('assets/edit/registrar-account.php', 'reg_acct', array('capture', 'deleting')),
            'ssl provider edit' => array('assets/edit/ssl-provider.php', 'ssl_prov', array('capture', 'deleting')),
            'ssl account edit' => array('assets/edit/ssl-provider-account.php', 'ssl_acct', array('capture', 'deleting')),
            'ssl type edit' => array('assets/edit/ssl-type.php', 'ssl_type', array('capture', 'deleting')),
            'registrar fee edit' => array('assets/edit/registrar-fee.php', 'dom_fee', array('capture')),
            'ssl fee edit' => array('assets/edit/ssl-provider-fee.php', 'ssl_fee', array('capture')),
            'hosting fee edit' => array('assets/edit/hosting-fee.php', 'host_fee', array('capture', 'deleting')),
            'domain zero-out' => array('assets/zero-out-domain-fees.php', 'dom_fee', array('created')),
            'ssl zero-out' => array('assets/zero-out-ssl-fees.php', 'ssl_fee', array('created')),
            'hosting zero-out' => array('assets/zero-out-hosting-fees.php', 'host_fee', array('created')));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function testEveryAssetPageRecordsItsOwnRow($path, $type, array $how)
    {
        $source = self::source($path);
        $this->assertArrayHasKey($type, ChangeHistory::ITEM_TYPES);
        $this->assertStringContainsString('start(DomainMOD\\ChangeHistory::SOURCE_ASSET', $source);
        foreach ($how as $method) {
            $this->assertStringContainsString('->' . $method . "('" . $type . "'", $source, $path . ': ' . $method);
        }
        // Every capture is compared, every action started is finished, and each start sits inside a transaction
        $this->assertSame(preg_match_all('/\$history_before = /', $source), preg_match_all('/->compare\(\$history_before\b/', $source), $path);
        foreach (array('history_account', 'history_fee', 'history_accounts') as $capture) {
            $this->assertSame(substr_count($source, '$' . $capture . ' = $history_op->capture('),
                substr_count($source, '->compare($' . $capture . ')'), $path . ': ' . $capture);
        }
        $this->assertLessThanOrEqual(substr_count($source, '$history_op->finish();'),
            preg_match_all('/\$history_op = \(new DomainMOD\\\\ChangeHistory\(/', $source), $path);
        $this->assertGreaterThanOrEqual(preg_match_all('/\$history_op = \(new DomainMOD\\\\ChangeHistory\(/', $source),
            substr_count($source, '$pdo->beginTransaction();'), $path);
    }

    // An add page sets its success message only once its action is finished and committed, so a failed history write
    // never reports the asset as added
    public static function addPages()
    {
        return array_filter(self::pages(), function ($page) {
            return strpos($page[0], 'assets/add/') === 0 && strpos($page[0], 'fee') === false;
        });
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('addPages')]
    public function testAnAddPagesMessageComesAfterItsCommit($path)
    {
        $source = self::source($path);
        $created = strpos($source, '$history_op->created(');
        $finish = strpos($source, '$history_op->finish();', $created);
        $commit = strpos($source, '$pdo->commit();', $finish);
        $message = strpos($source, "\$_SESSION['s_message_success'] .=", $created);
        $this->assertNotFalse($finish, $path);
        $this->assertNotFalse($commit, $path);
        $this->assertGreaterThan($commit, $message, $path);
        // The new row's id is read straight after its insert, before the history writes rows of its own
        $insert = strrpos(substr($source, 0, $created), '->execute();');
        $this->assertSame('', trim(substr($source, $insert + strlen('->execute();'), $created - $insert - strlen('->execute();'))), $path);
    }

    // A delete records the fees it takes with it, each its own delete row, read under the locks it already took, and
    // then the asset itself, before their DELETE statements
    public static function feeDeletes()
    {
        return array(
            'registrar' => array('assets/edit/registrar.php', 'fees', 'dom_fee', 'registrars', 'registrar'),
            'ssl provider' => array('assets/edit/ssl-provider.php', 'ssl_fees', 'ssl_fee', 'ssl_providers', 'ssl_prov'),
            'ssl type' => array('assets/edit/ssl-type.php', 'ssl_fees', 'ssl_fee', 'ssl_cert_types', 'ssl_type'),
            'hosting provider' => array('assets/edit/host.php', 'hosting_fees', 'host_fee', 'hosting', 'host_prov'),
            'service type' => array('assets/edit/hosting-type.php', 'hosting_fees', 'host_fee', 'hosting_types', 'host_type'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('feeDeletes')]
    public function testADeleteRecordsTheFeesItTakes($path, $fee_table, $fee_type, $asset_table, $asset_type)
    {
        $source = self::source($path);
        $locked = strpos($source, "\$history_fee_ids = array_map('intval', \$stmt->fetchAll(PDO::FETCH_COLUMN));");
        $fees = strpos($source, "\$history_op->deleting('" . $fee_type . "', \$history_fee_ids);");
        $fee_delete = strpos($source, 'DELETE FROM ' . $fee_table, $fees);
        $asset = strpos($source, "\$history_op->deleting('" . $asset_type . "', array(", $fee_delete);
        $this->assertNotFalse($locked, $path);
        $this->assertNotFalse($fees, $path);
        $this->assertLessThan($fees, $locked, $path);
        $this->assertNotFalse($fee_delete, $path);
        $this->assertNotFalse($asset, $path);
        $this->assertNotFalse(strpos($source, 'DELETE FROM ' . $asset_table, $asset), $path);
        // In the delete's own action (the one that already records the item costs)
        $this->assertSame(1, preg_match('/FROM ' . $fee_table . '\n\s+WHERE [^\n]+\n\s+ORDER BY id\n\s+FOR UPDATE/', $source), $path);
    }

    // The registrar's API switch captures its accounts' Account IDs under the old API, before the save, and compares them
    // after Api::clearSecretAccountIds(), in the registrar's own action
    public function testTheRegistrarsApiSwitchRecordsTheAccountsItClears()
    {
        $source = self::source('assets/edit/registrar.php');
        $capture = strpos($source, "\$history_accounts = \$history_op->capture('reg_acct', \$history_account_ids, array('account_id'));");
        $update = strpos($source, 'UPDATE registrars');
        $clear = strpos($source, '$api->clearSecretAccountIds($rid, $account_id_was_secret);');
        $compare = strpos($source, '$history_op->compare($history_accounts);');
        $this->assertNotFalse($capture);
        $this->assertLessThan($update, $capture);
        $this->assertLessThan($compare, $clear);
        $this->assertLessThan(strpos($source, '$history_op->finish();', $compare), $compare);
    }

    // The zero-out pages record the fees of 0 they add, which FeeAssign::repairMissing() lists
    public function testTheZeroOutPagesRecordTheFeesTheyAdd()
    {
        $this->assertStringContainsString("'added_ids' => \$added_ids", self::source('classes/DomainMOD/FeeAssign.php'));
        foreach (array('domain' => 'dom_fee', 'ssl' => 'ssl_fee', 'hosting' => 'host_fee') as $section => $type) {
            $source = self::source('assets/zero-out-' . $section . '-fees.php');
            $this->assertStringContainsString("foreach (\$repair['added_ids'] as \$added_fee_id) \$history_op->created('" . $type . "', \$added_fee_id);", $source);
        }
    }

    // A delete row for each of a registrar's fees, in one action, with each fee's amounts in its own currency
    public function testDeletingFeesWritesADeleteRowForEach()
    {
        $fees = array(11 => array('com', '10.00', 2), 12 => array('net', '12.50', 3));
        $pdo = new class(array(
            'CONCAT(COALESCE(r.name' => function ($sql) {
                return array(array('id' => 11, 'name' => 'Example (.com)'), array('id' => 12, 'name' => 'Example (.net)'));
            },
            'FROM fees AS i' => function ($sql) use ($fees) {
                $rows = array();
                foreach ($fees as $id => $fee) {
                    if (strpos($sql, (string) $id) === false) continue;
                    $rows[] = array('item_id' => $id, 'item_name' => '', 'item_fee_id' => 0, 'item_currency_id' => $fee[2],
                        'v0' => 5, 'v1' => $fee[0], 'v2' => $fee[1], 'v3' => $fee[1], 'v4' => '0', 'v5' => '0', 'v6' => '0',
                        'v7' => $fee[2], 'x_insert_time' => '2026-01-01 00:00:00');
                }
                return $rows;
            },
            'FROM currencies' => array(array(array('id' => 2, 'currency' => 'CAD'), array('id' => 3, 'currency' => 'USD'))),
            'FROM registrars' => array(array(array('id' => 5, 'name' => 'Example'))),
        )) extends RecordingPdo {
            public function lastInsertId(?string $name = null): string|false
            {
                return '77';
            }
        };
        $pdo->beginTransaction();
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_ASSET, 0, 'registrar_delete');
        $op->deleting('dom_fee', array(11, 12));

        $inserts = $pdo->statementsWith('INSERT INTO change_history');
        $this->assertCount(1, $inserts);
        $params = array_values($inserts[0]['params']);
        // Each row is the operation id, its 14 values, the source, the user, and the time
        $this->assertCount(36, $params);
        $this->assertSame(array('dom_fee', 11, 'Example (.com)', 'delete'), array_slice($params, 1, 4));
        $this->assertSame(array('dom_fee', 12, 'Example (.net)', 'delete'), array_slice($params, 19, 4));
        $first = json_decode($params[12], true);
        $this->assertSame(array('v' => '10.00', 'd' => 'CAD'), $first['initial_fee']);
        $this->assertSame('Example', $first['registrar_id']['d']);
        $this->assertSame('2026-01-01 00:00:00', $first['fact:insert_time']['v']);
        $second = json_decode($params[30], true);
        $this->assertSame(array('v' => '12.50', 'd' => 'USD'), $second['renewal_fee']);
    }

    /*
     * A registrar account's delete locks its registrar before the account, in the order the registrar's edit page takes
     * them, so the two never deadlock, and deletes nothing when the account has moved to another registrar since it was
     * read
     */
    public function testARegistrarAccountDeleteLocksItsRegistrarFirst()
    {
        $page = self::source('assets/edit/registrar-account.php');
        $delete = substr($page, strpos($page, 'if ($del === 1) {'));
        $registrar = strpos($delete, "FROM registrars\n                WHERE id = :registrar_id\n                LOCK IN SHARE MODE");
        $account = strpos($delete, "FROM registrar_accounts\n                WHERE id = :raid\n                FOR UPDATE");
        $recheck = strpos($delete, "(int) \$locked_registrar_id !== (int) \$result->registrar_id");
        $deleting = strpos($delete, "\$history_op->deleting('reg_acct', array(\$raid));");
        foreach (array($registrar, $account, $recheck, $deleting) as $position) $this->assertNotFalse($position);
        $this->assertTrue($registrar < $account && $account < $recheck && $recheck < $deleting);
    }

} //@formatter:on
