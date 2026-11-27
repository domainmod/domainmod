<?php
/**
 * /tests/Unit/AccountParentRecheckTest.php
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
 * A registrar account or SSL provider account saved while its registrar or provider was being deleted once ended up
 * pointing at a deleted parent, since the account pages never checked it. The account saves now read the parent's row
 * with a lock inside their transaction and refuse when it's gone, and the deletes lock their own row before checking
 * for accounts, so one always waits for the other.
 */
class AccountParentRecheckTest extends TestCase
{
    public static function saves()
    {
        return array(
            'add registrar account' => array('assets/add/registrar-account.php', "FROM registrars\n            WHERE id = :new_registrar_id\n            LOCK IN SHARE MODE", 'INSERT INTO registrar_accounts', "_('The registrar you chose no longer exists. Please choose another one.')"),
            'add SSL provider account' => array('assets/add/ssl-provider-account.php', "FROM ssl_providers\n            WHERE id = :new_ssl_provider_id\n            LOCK IN SHARE MODE", 'INSERT INTO ssl_accounts', "_('The SSL provider you chose no longer exists. Please choose another one.')"),
            'edit SSL provider account' => array('assets/edit/ssl-provider-account.php', "FROM ssl_providers\n                WHERE id = :new_ssl_provider_id\n                LOCK IN SHARE MODE", 'UPDATE ssl_accounts', "_('The SSL provider you chose no longer exists. Please choose another one.')"),
        );
    }

    #[DataProvider('saves')]
    public function testTheSaveLocksAndRechecksTheParentBeforeWriting($page, $lock, $write, $message)
    {
        $source = file_get_contents(DIR_ROOT . '/' . $page);
        $at = strpos($source, $lock);
        $this->assertNotFalse($at, $page);
        $this->assertGreaterThan(strpos($source, 'beginTransaction()'), $at, $page . ': inside the transaction');
        $this->assertLessThan(strpos($source, $write), $at, $page . ': before the write');
        $refusal = substr($source, $at, 900);
        $this->assertStringContainsString('$pdo->rollback();', $refusal);
        $this->assertStringContainsString($message, $refusal);
        $this->assertStringContainsString('exit;', $refusal);
    }

    public function testTheAddsCommitAfterTheirInsert()
    {
        foreach (array('assets/add/registrar-account.php' => 'INSERT INTO registrar_accounts', 'assets/add/ssl-provider-account.php' => 'INSERT INTO ssl_accounts') as $page => $insert) {
            $source = file_get_contents(DIR_ROOT . '/' . $page);
            $commit = strpos($source, 'if ($pdo->InTransaction()) $pdo->commit();');
            $this->assertNotFalse($commit, $page);
            $this->assertGreaterThan(strpos($source, $insert), $commit, $page);
        }
    }

    // The registrar account's edit page refuses a registrar its locked read found gone (Api::lockedAccountIdSecrets()
    // leaves it out)
    public function testTheRegistrarAccountEditRefusesADeletedRegistrar()
    {
        $source = file_get_contents(DIR_ROOT . '/assets/edit/registrar-account.php');
        $at = strpos($source, 'if (!isset($account_id_secrets[$new_registrar_id])) {');
        $this->assertNotFalse($at);
        $this->assertGreaterThan(strpos($source, '$account_id_secrets = $api->lockedAccountIdSecrets('), $at);
        $this->assertLessThan(strpos($source, 'UPDATE registrar_accounts'), $at);
        $this->assertStringContainsString("_('The registrar you chose no longer exists. Please choose another one.')", substr($source, $at, 500));
    }

    public static function deletes()
    {
        return array(
            'registrar' => array('assets/edit/registrar.php', "FROM registrars\n                WHERE id = :rid\n                FOR UPDATE", "FROM registrar_accounts\n                WHERE registrar_id = :rid"),
            'SSL provider' => array('assets/edit/ssl-provider.php', "FROM ssl_providers\n                WHERE id = :sslpid\n                FOR UPDATE", "FROM ssl_accounts\n                WHERE ssl_provider_id = :sslpid"),
        );
    }

    #[DataProvider('deletes')]
    public function testTheDeleteLocksItsRowBeforeCheckingForAccounts($page, $lock, $accounts)
    {
        $source = file_get_contents(DIR_ROOT . '/' . $page);
        $at = strpos($source, $lock);
        $this->assertNotFalse($at, $page);
        $this->assertGreaterThan(strpos($source, 'beginTransaction()'), $at, $page);
        $this->assertLessThan(strpos($source, $accounts), $at, $page);
    }

} //@formatter:on
