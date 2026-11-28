<?php
/**
 * /tests/Unit/RegistrarApiSwitchTest.php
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

use DomainMOD\Api;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\TestCase;

/*
 * A registrar whose API moves from OVH (whose accounts keep their consumer key in the Account ID) to one that doesn't
 * keep a secret there has its accounts' Account IDs blanked, so the consumer keys can't turn up in the plain Account ID
 * field of the registrar account's edit page
 */
class RegistrarApiSwitchTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
    }

    // Registrar 1 uses $api_name now, registrar 2 is OVH, and each has accounts with Account IDs
    private function api($api_name)
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE api_registrars (id INTEGER PRIMARY KEY, name TEXT NOT NULL)");
        $pdo->exec("INSERT INTO api_registrars VALUES (1, 'OVH'), (2, 'Cloudflare')");
        $pdo->exec("CREATE TABLE registrars (id INTEGER PRIMARY KEY, api_registrar_id INTEGER NOT NULL)");
        $pdo->exec("INSERT INTO registrars VALUES (1, " . ($api_name === 'OVH' ? 1 : ($api_name === 'Cloudflare' ? 2 : 0)) . "), (2, 1)");
        $pdo->exec("CREATE TABLE registrar_accounts (id INTEGER PRIMARY KEY, registrar_id INTEGER NOT NULL, account_id TEXT NOT NULL)");
        $pdo->exec("INSERT INTO registrar_accounts VALUES (1, 1, 'key-one'), (2, 1, ''), (3, 1, 'key-three'), (4, 2, 'key-four')");
        return array($pdo, Instance::withoutConstructor(Api::class, array('deeb' => (object) array('cnxx' => $pdo))));
    }

    private function accountIds(\PDO $pdo)
    {
        return $pdo->query("SELECT account_id FROM registrar_accounts ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testMovingOffOvhBlanksOnlyThatRegistrarsAccountIds()
    {
        foreach (array('Cloudflare', null) as $now) {
            list($pdo, $api) = $this->api($now);
            $this->assertSame(2, $api->clearSecretAccountIds(1, true));
            $this->assertSame(array('', '', '', 'key-four'), $this->accountIds($pdo));
        }
    }

    public function testStayingOnOvhOrNeverHavingBeenOnItBlanksNothing()
    {
        list($pdo, $api) = $this->api('OVH');
        $this->assertSame(0, $api->clearSecretAccountIds(1, true));
        list($pdo2, $api2) = $this->api('Cloudflare');
        $this->assertSame(0, $api2->clearSecretAccountIds(1, false));
        $this->assertSame(array('key-one', '', 'key-three', 'key-four'), $this->accountIds($pdo));
        $this->assertSame(array('key-one', '', 'key-three', 'key-four'), $this->accountIds($pdo2));
    }

    // A fake connection for lockedAccountIdSecrets(): registrar 1 is on OVH (API 1), 2 on Cloudflare (API 2), 3 has
    // none
    private function lockingConnection()
    {
        return new class {
            public $queries = array();
            private $sql = '';
            private $bound = 0;
            public function prepare($sql) { $this->sql = $sql; $this->queries[] = array(preg_replace('/\s+/', ' ', trim($sql)), 0); return $this; }
            public function bindValue($name, $value, $type = null) { $this->bound = (int) $value; $this->queries[count($this->queries) - 1][1] = $this->bound; return true; }
            public function execute($params = null) { return true; }
            public function closeCursor() { return true; }
            public function fetchColumn()
            {
                if (strpos($this->sql, 'FROM registrars') !== false) return array(1 => '1', 2 => '2', 3 => '0')[$this->bound] ?? false;
                return array(1 => 'OVH', 2 => 'Cloudflare')[$this->bound] ?? false;
            }
        };
    }

    // An account save locks its registrars in id order, each with a locking read, and gets each one's classification
    public function testAnAccountSaveLocksItsRegistrarsInIdOrder()
    {
        $pdo = $this->lockingConnection();
        $api = Instance::withoutConstructor(Api::class, array('deeb' => (object) array('cnxx' => $pdo)));

        $this->assertSame(array(1 => true, 2 => false, 3 => false), $api->lockedAccountIdSecrets(array(3, '2', 1, 2, 0)));
        $locks = array_values(array_filter($pdo->queries, function ($query) {
            return strpos($query[0], 'FROM registrars') !== false;
        }));
        $this->assertSame(array(1, 2, 3), array_column($locks, 1));
        foreach ($locks as $lock) $this->assertStringEndsWith('FOR UPDATE', $lock[0]);
        // A registrar whose row is gone (4, deleted while the form was open) is left out, so the save can refuse it
        $this->assertSame(array(3 => false), $api->lockedAccountIdSecrets(array(4, 3)));
    }

    // The account's edit page takes those locks before its own row, the order the registrar's page uses, and decides
    // what to save from them, not from what it read before the transaction
    public function testTheAccountPageDecidesFromTheLockedRegistrars()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/assets/edit/registrar-account.php');
        $begin = strpos($source, '$pdo->beginTransaction();');
        $locks = strpos($source, '$account_id_secrets = $api->lockedAccountIdSecrets(array($saved_registrar_id, $new_registrar_id));');
        $row = strpos($source, "FROM registrar_accounts\n                WHERE id = :record_id\n                FOR UPDATE");
        $store = strpos($source, '$account_id_plan = DomainMOD\\Api::accountIdPlan($new_raid, $locked_account[\'account_id\'], $locked_account_id_is_secret,');
        foreach (array($begin, $locks, $row, $store) as $at) $this->assertNotFalse($at);
        $this->assertTrue($begin < $locks && $locks < $row && $row < $store);
        // An account moved to another registrar meanwhile isn't saved, rather than locking that registrar after the
        // account (the reverse of the registrar page's order)
        // A deleted account is caught by the locking read, before anything else
        $deleted = strpos($source, 'if ($locked_registrar_id === false) {');
        $this->assertNotFalse($deleted);
        $this->assertStringContainsString("That registrar account no longer exists.", substr($source, $deleted, 400));
        $moved = strpos($source, 'if (!isset($account_id_secrets[$locked_registrar_id])) {');
        $this->assertTrue($row < $deleted && $deleted < $moved);
        $this->assertNotFalse($moved);
        $branch = substr($source, $moved, strpos($source, 'exit;', $moved) - $moved);
        $this->assertStringContainsString('$pdo->rollback();', $branch);
        $this->assertStringNotContainsString('lockedAccountIdSecrets(', $branch);
        $this->assertTrue($row < $moved && $moved < $store);
    }

    // The registrar's page says beforehand, for a registrar on OVH, that changing the API clears the saved keys
    public function testTheRegistrarPageWarnsBeforeAnOvhSwitch()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/assets/edit/registrar.php');
        $this->assertStringContainsString('if ($api->accountIdIsSecret($rid)) {', $source);
        $this->assertStringContainsString("Saving a change away from OVH clears the Account IDs saved in this registrar's accounts, where OVH keeps its consumer keys.", $source);
        $this->assertStringContainsString("showDropdownTop('new_api_registrar_id', _('API Support'), \$api_support_help, '', '');", $source);
    }

    // A key typed into a secret Account ID field isn't saved once the registrar no longer keeps a secret there, since it
    // would be saved, and shown, as a plain Account ID. The form says how it showed the field.
    public function testAKeyTypedIntoAStaleSecretFieldIsntSaved()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/assets/edit/registrar-account.php');
        $this->assertStringContainsString("\$form_account_id_secret = (\$_POST['account_id_secret'] ?? '') === '1';", $source);
        $this->assertStringContainsString("echo \$form->showInputHidden('account_id_secret', \$account_id_is_secret ? '1' : '0');", $source);
        $stale = strpos($source, "if ((\$form_account_id_secret && \$new_account_id !== '' && !\$locked_account_id_is_secret)");
        $this->assertNotFalse($stale);
        $branch = substr($source, $stale, strpos($source, 'exit;', $stale) - $stale);
        $this->assertStringContainsString('$pdo->rollback();', $branch);
        $this->assertLessThan(strpos($source, '$account_id_plan = DomainMOD\\Api::accountIdPlan('), $stale);
    }

    // The registrar's edit page reads whether the Account ID was a secret before it saves the new API, with the row
    // locked, and clears the accounts in the same transaction
    public function testTheRegistrarPageChecksBeforeAndClearsAfterTheSave()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/assets/edit/registrar.php');
        $begin = strpos($source, '$pdo->beginTransaction();');
        $lock = strpos($source, 'FOR UPDATE', $begin);
        $before = strpos($source, '$account_id_was_secret = $api->accountIdIsSecret($rid);');
        $update = strpos($source, 'api_registrar_id = :new_api_registrar_id,');
        $clear = strpos($source, '$cleared_accounts = $api->clearSecretAccountIds($rid, $account_id_was_secret);');
        $commit = strpos($source, '$pdo->commit();', $clear);
        foreach (array($begin, $lock, $before, $update, $clear, $commit) as $at) $this->assertNotFalse($at);
        $this->assertTrue($begin < $lock && $lock < $before && $before < $update && $update < $clear && $clear < $commit);
    }
}
