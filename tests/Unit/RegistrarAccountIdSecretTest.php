<?php
/**
 * /tests/Unit/RegistrarAccountIdSecretTest.php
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
use DomainMOD\Tests\Support\FakeDatabase;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * OVH keeps its API consumer key in a registrar account's Account ID, so for a registrar whose API does that, the
 * account's edit page treats the Account ID like its API Key (Greg's choice, 2026-11-26): the saved value is never put
 * in the page, an empty field keeps it, its Remove box blanks it, and a typed one isn't put back after a failed save.
 * Before, the page showed the saved consumer key in a plain text field.
 */
class RegistrarAccountIdSecretTest extends TestCase
{
    const PAGE = '/assets/edit/registrar-account.php';

    public static function apis()
    {
        return array(
            'OVH' => array('OVH', true),
            'Cloudflare' => array('Cloudflare', false),
            'DNSimple' => array('DNSimple', false),
            'SiteHost' => array('SiteHost', false),
            'no API' => array(null, false),
        );
    }

    #[DataProvider('apis')]
    public function testOnlyOvhsAccountIdIsASecret($api_name, $is_secret)
    {
        $pdo = new FakeDatabase(array('FROM registrars' => $api_name));
        $api = Instance::withoutConstructor(Api::class, array('deeb' => (object) array('cnxx' => $pdo)));

        $this->assertSame($is_secret, $api->accountIdIsSecret(4));
        $this->assertCount(1, $pdo->queriesWith('api_registrars'));
    }

    public function testOnlyOvhsApiNameKeepsASecret()
    {
        $this->assertTrue(Api::isSecretAccountIdApi('OVH'));
        foreach (array('Cloudflare', 'ovh', '', null, false) as $name) $this->assertFalse(Api::isSecretAccountIdApi($name));
    }

    public function testOvhsNotesSayItsConsumerKeyGoesInTheAccountId()
    {
        $install = file_get_contents(dirname(__DIR__, 2) . '/install/go.php');

        $this->assertSame(1, preg_match("/\\('OVH', [^\\n]*Account ID: your Consumer Key/", $install));
        $this->assertSame(array('OVH'), Api::SECRET_ACCOUNT_ID_APIS);
    }

    // What Api::accountIdPlan() says to store: array(whether to write, the value), for brevity
    private function plan($stored, $saved_secret, $new_secret, $typed, $remove)
    {
        $plan = Api::accountIdPlan(5, $stored, $saved_secret, $new_secret, $typed, $remove);
        return array($plan['write'], $plan['plain']);
    }

    public function testAPlainAccountIdIsSavedAsTyped()
    {
        $this->assertSame(array(true, '1234'), $this->plan('', false, false, '1234', false));
        $this->assertSame(array(true, ''), $this->plan('99', false, false, '', false));
        // the value saved is kept, not written again
        $this->assertSame(array(false, ''), $this->plan('1234', false, false, '1234', false));
    }

    public function testASecretAccountIdWorksLikeTheApiKey()
    {
        // a typed one replaces it, the Remove box blanks it, and an empty field keeps it
        $this->assertSame(array(true, 'ck-new'), $this->plan('ck-old', true, true, 'ck-new', false));
        $this->assertSame(array(true, ''), $this->plan('ck-old', true, true, '', true));
        $this->assertSame(array(false, ''), $this->plan('ck-old', true, true, '', false));
    }

    public function testMovingToARegistrarWithAPlainAccountIdBlanksTheSecret()
    {
        // even when something was typed (CREDENTIAL-ENCRYPTION-PLAN.local.md, "The Account ID")
        $this->assertSame(array(true, ''), $this->plan('ck-old', true, false, '', false));
        $this->assertSame(array(true, ''), $this->plan('ck-old', true, false, '1234', false));
    }

    public function testTheEditPageNeverPutsASecretAccountIdInThePage()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . self::PAGE);

        // the field, the saved value it loads, and the API requirement's Saved line
        // (a plain one that can't be read with this installation's key is a saved-value field too, see SecretBox)
        $this->assertStringContainsString("\$account_id_masked = \$account_id_is_secret || \$account_id_unreadable || \$account_id_blanked\n", $source);
        $this->assertStringContainsString("if (\$account_id_masked) {\n\n    echo \$form->showSavedPassword('new_account_id', "
            . "_('Account ID') . ' (255)', \$has_saved_account_id, '255', \$new_account_id_remove, '', \$account_id_unreadable);", $source);
        $this->assertStringContainsString("\$new_account_id = \$account_id_is_secret ? '' : DomainMOD\\SecretBox::open(\$result->account_id,", $source);
        // the saved Account ID is read for the field's value (blank when secret, opened when plain) and, through the saved
        // values' loop, for whether one is saved
        $this->assertSame(1, substr_count($source, '$result->account_id'));
        $this->assertStringContainsString("\$has_saved_account_id = !\$saved_values['account_id']->isEmpty();", $source);
        // worked out again from the row it renders, so a move to OVH between the two reads can't show the key
        $this->assertStringContainsString("\$account_id_is_secret = \$account_id_is_secret || DomainMOD\\Api::isSecretAccountIdApi(\$result->api_name);", $source);
        // The registrar's API comes from the same query as the Account ID, so the two always match
        $this->assertStringContainsString("ra.api_app_name, ra.api_ip_id, ra.notes, apir.name AS api_name", $source);
        $this->assertStringContainsString("LEFT JOIN api_registrars AS apir ON apir.id = r.api_registrar_id", $source);
        $this->assertStringContainsString("\$account_id_masked ? !\$has_saved_account_id : \$new_account_id == ''", $source);
        // a typed one isn't put back after a failed save, including one typed while moving the account to OVH, or on a
        // form drawn before any registrar's API was switched
        $this->assertStringContainsString("\$typed_account_id_is_secret = \$account_id_is_secret || \$form_account_id_secret || \$api->accountIdIsSecret(\$new_registrar_id)\n            || \$form_api_fingerprint !== DomainMOD\\Api::apiFingerprint(\$pdo);", $source);
        $this->assertStringContainsString("if (\$typed_account_id_is_secret) \$typed_secrets['new_account_id'] = \$new_account_id;", $source);
        // and the redraw shows it masked, so an empty field then keeps the saved value
        $this->assertStringContainsString("\$account_id_blanked = \$new_account_id !== '';\n            \$new_account_id = '';", $source);
    }

    public function testTheEditPageSavesTheAccountIdThroughItsPlan()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . self::PAGE);

        $this->assertStringContainsString('DomainMOD\Api::accountIdPlan($new_raid, $locked_account[\'account_id\'], $locked_account_id_is_secret,', $source);
        $this->assertStringContainsString("\$credential_writer->store('registrar_accounts', 'account_id', \$new_raid, \$account_id_to_store, \$account_id_plan['kind']);", $source);
        $this->assertStringContainsString("\$account_id_column = \$account_id_to_store !== null ? 'account_id = :new_account_id,' : '';", $source);
        $this->assertStringContainsString("if (\$account_id_to_store !== null) \$stmt->bindValue('new_account_id', \$account_id_to_store,"
            . " PDO::PARAM_STR);", $source);
        // the UPDATE sets the column only through $account_id_column
        $this->assertSame(1, substr_count($source, 'account_id = :new_account_id'));
    }

} //@formatter:on
