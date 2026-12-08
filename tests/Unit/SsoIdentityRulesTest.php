<?php
/**
 * /tests/Unit/SsoIdentityRulesTest.php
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

use DomainMOD\RestoreGeneration;
use DomainMOD\Sso;
use DomainMOD\SsoIdentity;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Tests\Support\SsoFixtures;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Single sign-on's rules for which user an identity is (SsoIdentity, see .data/plans/SSO-PLAN.local.md, "Tests",
 * "Roles", "Linking", and "Creating users"): roles from groups, the email address linking can trust, the role a created
 * user gets, a new user's names, and link codes, with the pages' wording for a provider without a saved name, the
 * Single Sign-On page's help and spacing, and Make Link Code's redirect. Each test runs in its own process, since the
 * link codes need DIR_TEMP (the restore generation lives there).
 */
#[RunTestsInSeparateProcesses]
class SsoIdentityRulesTest extends TestCase
{
    protected $temp;

    protected function setUp(): void
    {
        $this->temp = sys_get_temp_dir() . '/domainmod-sso-identity-' . bin2hex(random_bytes(6));
        mkdir($this->temp);
        define('DIR_TEMP', $this->temp);
        define('SOFTWARE_TITLE', 'DomainMOD');
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->temp)) return;
        foreach (scandir($this->temp) as $name) {
            if ($name !== '.' && $name !== '..') unlink($this->temp . '/' . $name);
        }
        rmdir($this->temp);
    }

    protected function claims(array $values)
    {
        return (object) $values;
    }

    // ===== Roles from groups =====

    public function testEachGroupGivesItsRole()
    {
        $provider = SsoFixtures::provider();
        $this->assertSame('admin', SsoIdentity::groupRole($provider, $this->claims(array('groups' => array('dm-admins')))));
        $this->assertSame('readwrite', SsoIdentity::groupRole($provider, $this->claims(array('groups' => array('dm-editors')))));
        $this->assertSame('readonly', SsoIdentity::groupRole($provider, $this->claims(array('groups' => array('dm-viewers')))));
    }

    public function testTheMostAccessWins()
    {
        $provider = SsoFixtures::provider();
        $this->assertSame('admin', SsoIdentity::groupRole($provider, $this->claims(array('groups' => array('dm-viewers', 'dm-admins', 'dm-editors')))));
        $this->assertSame('readwrite', SsoIdentity::groupRole($provider, $this->claims(array('groups' => array('dm-viewers', 'dm-editors')))));
    }

    public function testGroupsAreComparedExactly()
    {
        $provider = SsoFixtures::provider();
        $this->assertSame('none', SsoIdentity::groupRole($provider, $this->claims(array('groups' => array('DM-Admins', 'dm-admins ')))));
        $this->assertSame('none', SsoIdentity::groupRole($provider, $this->claims(array('groups' => array('other')))));
        $this->assertSame('none', SsoIdentity::groupRole($provider, $this->claims(array('groups' => array()))));

        // Ids that are equal only under PHP's loose comparison
        $numeric = SsoFixtures::provider(array('admin_group' => '1e1', 'readwrite_group' => '0x1A', 'readonly_group' => '100'));
        $this->assertSame('none', SsoIdentity::groupRole($numeric, $this->claims(array('groups' => array('10', '1e2')))));
        $this->assertSame('admin', SsoIdentity::groupRole($numeric, $this->claims(array('groups' => array('1e1')))));
    }

    public function testAnEmptyGroupSettingMatchesNothing()
    {
        $provider = SsoFixtures::provider(array('admin_group' => '', 'readwrite_group' => '', 'readonly_group' => 'dm-viewers'));
        $this->assertSame('none', SsoIdentity::groupRole($provider, $this->claims(array('groups' => array('')))));
    }

    public function testABadGroupsClaimIsRefused()
    {
        $provider = SsoFixtures::provider();
        $this->assertSame('bad', SsoIdentity::groupRole($provider, $this->claims(array())));
        $this->assertSame('bad', SsoIdentity::groupRole($provider, $this->claims(array('groups' => 'dm-admins'))));
        $this->assertSame('bad', SsoIdentity::groupRole($provider, $this->claims(array('groups' => array('dm-admins', 7)))));
        $this->assertSame('bad', SsoIdentity::groupRole($provider, $this->claims(array('groups' => array(array('dm-admins'))))));
        $this->assertSame('bad', SsoIdentity::groupRole(SsoFixtures::provider(array('groups_claim' => '')), $this->claims(array('groups' => array('dm-admins')))));
        $this->assertSame('bad', SsoIdentity::groupRole($provider, null));
        // An Entra ID overage pointer: the groups weren't sent, even if a partial list was
        $overage = $this->claims(array('groups' => array('dm-admins'), '_claim_names' => (object) array('groups' => 'src1')));
        $this->assertSame('bad', SsoIdentity::groupRole($provider, $overage));
    }

    public function testTheGroupsClaimNameIsTheAdministratorsChoice()
    {
        $provider = SsoFixtures::provider(array('groups_claim' => 'roles'));
        $this->assertSame('readonly', SsoIdentity::groupRole($provider, $this->claims(array('roles' => array('dm-viewers'), 'groups' => array('dm-admins')))));
    }

    // ===== The email address linking can trust =====

    public function testAVerifiedEmailInAnAllowedDomainIsTrusted()
    {
        $provider = SsoFixtures::provider();
        $this->assertSame('Jo@Example.com', SsoIdentity::trustedEmail($provider, $this->claims(array('email' => 'Jo@Example.com', 'email_verified' => true))));
    }

    public function testAnUnverifiedEmailIsNotTrusted()
    {
        $provider = SsoFixtures::provider();
        $this->assertNull(SsoIdentity::trustedEmail($provider, $this->claims(array('email' => 'jo@example.com'))));
        $this->assertNull(SsoIdentity::trustedEmail($provider, $this->claims(array('email' => 'jo@example.com', 'email_verified' => false))));
        // Only exactly true
        $this->assertNull(SsoIdentity::trustedEmail($provider, $this->claims(array('email' => 'jo@example.com', 'email_verified' => 'true'))));
        $this->assertNull(SsoIdentity::trustedEmail($provider, $this->claims(array('email' => 'jo@example.com', 'email_verified' => 1))));
        $this->assertNull(SsoIdentity::trustedEmail($provider, $this->claims(array('email' => '', 'email_verified' => true))));
        $this->assertNull(SsoIdentity::trustedEmail($provider, $this->claims(array('email_verified' => true))));
    }

    public function testADomainThatIsNotAllowedIsNotTrusted()
    {
        $provider = SsoFixtures::provider(array('allowed_domains' => "Example.com, example.org\nexample.net"));
        $verified = array('email_verified' => true);
        $this->assertSame('jo@example.org', SsoIdentity::trustedEmail($provider, $this->claims(array('email' => 'jo@example.org') + $verified)));
        $this->assertSame('jo@example.net', SsoIdentity::trustedEmail($provider, $this->claims(array('email' => 'jo@example.net') + $verified)));
        $this->assertNull(SsoIdentity::trustedEmail($provider, $this->claims(array('email' => 'jo@sub.example.com') + $verified)));
        $this->assertNull(SsoIdentity::trustedEmail($provider, $this->claims(array('email' => 'jo@example.com.evil.example') + $verified)));
        $this->assertNull(SsoIdentity::trustedEmail(SsoFixtures::provider(array('allowed_domains' => '')), $this->claims(array('email' => 'jo@example.com') + $verified)));
    }

    public function testGoogleNeedsAnAllowedWorkspaceDomain()
    {
        $google = SsoFixtures::provider(array('issuer' => 'https://accounts.google.com'));
        $email = array('email' => 'jo@example.com', 'email_verified' => true);

        $this->assertNull(SsoIdentity::trustedEmail($google, $this->claims($email)));
        $this->assertNull(SsoIdentity::trustedEmail($google, $this->claims($email + array('hd' => 'other.example'))));
        $this->assertSame('jo@example.com', SsoIdentity::trustedEmail($google, $this->claims($email + array('hd' => 'Example.com'))));
    }

    public function testEntraIdsEmailIsNeverTrusted()
    {
        $entra = SsoFixtures::provider(array('issuer' => 'https://login.microsoftonline.com/tenant/v2.0'));
        $this->assertNull(SsoIdentity::trustedEmail($entra, $this->claims(array('email' => 'jo@example.com', 'email_verified' => true,
            'xms_edov' => true))));
    }

    public function testFourByteCharactersAreLeftOut()
    {
        $this->assertSame('Jo ', SsoIdentity::withoutFourByte("Jo \u{1F600}"));
        $this->assertSame('', SsoIdentity::withoutFourByte("\xff\xfe"));
    }

    // Leaving the emoji out of jo<emoji>@example.com would make it jo@example.com, another user's address
    public function testAnEmailWithFourByteCharactersIsNeverTrusted()
    {
        $provider = SsoFixtures::provider();
        $this->assertNull(SsoIdentity::trustedEmail($provider, $this->claims(array('email' => "jo\u{1F600}@example.com",
            'email_verified' => true))));
        $this->assertNull(SsoIdentity::trustedEmail($provider, $this->claims(array('email' => "jo\xff@example.com",
            'email_verified' => true))));
    }

    // ===== The role a created user gets =====

    public function testNoUserIsCreatedUnlessCreatingIsOn()
    {
        $provider = SsoFixtures::provider(array('create_users' => '0', 'group_roles' => '1'));
        $this->assertNull(SsoIdentity::creationRole($provider, $this->claims(array()), 'admin'));
    }

    public function testAGroupRoleGivesTheCreatedUsersRole()
    {
        $provider = SsoFixtures::provider(array('create_users' => '1', 'group_roles' => '1'));
        $this->assertSame(array(1, 0), SsoIdentity::creationRole($provider, $this->claims(array()), 'admin'));
        $this->assertSame(array(0, 0), SsoIdentity::creationRole($provider, $this->claims(array()), 'readwrite'));
        $this->assertSame(array(0, 1), SsoIdentity::creationRole($provider, $this->claims(array()), 'readonly'));
        // In none of the groups, or a bad claim: never created
        $this->assertNull(SsoIdentity::creationRole($provider, $this->claims(array()), 'none'));
        $this->assertNull(SsoIdentity::creationRole($provider, $this->claims(array()), 'bad'));
    }

    public function testWithoutGroupRolesOnlyGoogleWorkspaceCreatesUsers()
    {
        $claims = $this->claims(array('email' => 'jo@example.com', 'email_verified' => true, 'hd' => 'example.com'));
        $google = SsoFixtures::provider(array('issuer' => 'https://accounts.google.com', 'create_users' => '1', 'group_roles' => '0'));
        $other = SsoFixtures::provider(array('create_users' => '1', 'group_roles' => '0'));

        // As a read-only user
        $this->assertSame(array(0, 1), SsoIdentity::creationRole($google, $claims, null));
        $this->assertNull(SsoIdentity::creationRole($google, $this->claims(array('email' => 'jo@example.com', 'email_verified' => true)), null));
        $this->assertNull(SsoIdentity::creationRole($other, $claims, null));
    }

    public function testEntraIdNeedsAVerifiedDomainOwner()
    {
        $entra = SsoFixtures::provider(array('issuer' => 'https://login.microsoftonline.com/tenant/v2.0', 'create_users' => '1',
            'group_roles' => '1'));
        $this->assertNull(SsoIdentity::creationRole($entra, $this->claims(array()), 'readonly'));
        $this->assertNull(SsoIdentity::creationRole($entra, $this->claims(array('xms_edov' => 'true')), 'readonly'));
        $this->assertSame(array(0, 1), SsoIdentity::creationRole($entra, $this->claims(array('xms_edov' => true)), 'readonly'));
    }

    // ===== A new user's names =====

    public function testTheGivenAndFamilyNamesAreUsed()
    {
        $this->assertSame(array('Jo', 'Smith'), SsoIdentity::newUserNames($this->claims(array('given_name' => ' Jo ', 'family_name' => 'Smith',
            'name' => 'Someone Else')), 'jo@example.com'));
    }

    public function testTheFullNameIsSplitAtItsLastSpace()
    {
        $this->assertSame(array('Mary Ann', 'Lee'), SsoIdentity::newUserNames($this->claims(array('name' => 'Mary Ann Lee')), 'm@example.com'));
        // With only one of the two parts, the full name is used instead
        $this->assertSame(array('Jo', 'Smith'), SsoIdentity::newUserNames($this->claims(array('given_name' => 'Jo', 'name' => 'Jo Smith')), 'j@example.com'));
    }

    public function testWithoutANameTheEmailsLocalPartIsUsed()
    {
        $this->assertSame(array('jo.smith', '-'), SsoIdentity::newUserNames($this->claims(array()), 'jo.smith@example.com'));
        // A one-word name can't be split, so the email is used then too
        $this->assertSame(array('cher', '-'), SsoIdentity::newUserNames($this->claims(array('name' => 'Cher')), 'cher@example.com'));
    }

    public function testNamesAreCutToFiftyCharactersOnceSanitized()
    {
        list($first, $last) = SsoIdentity::newUserNames($this->claims(array('given_name' => str_repeat('a', 60),
            'family_name' => str_repeat('&', 20))), 'x@example.com');
        $this->assertSame(str_repeat('a', 50), $first);
        // Each & becomes &amp; once sanitized, so only ten fit
        $this->assertSame(str_repeat('&', 10), $last);
    }

    public function testCutSanitizedCutsWholeCharacters()
    {
        // A username that becomes 31 characters once sanitized loses the & (whole), and accented letters count as one
        $this->assertSame(str_repeat('a', 26), SsoIdentity::cutSanitized(str_repeat('a', 26) . '&', 30));
        $this->assertSame(str_repeat('é', 30), SsoIdentity::cutSanitized(str_repeat('é', 30), 30));
        $this->assertSame(str_repeat('é', 30), SsoIdentity::cutSanitized(str_repeat('é', 31), 30));
        $this->assertSame('', SsoIdentity::cutSanitized('&&&', 4));
        $this->assertSame('', SsoIdentity::cutSanitized('', 4));
    }

    // ===== Link codes =====

    protected function code()
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    protected function userWithCode($code, array $changes = array())
    {
        $user = array_merge(array('identity_key' => str_repeat('k', 32), 'stamp' => 'the stamp',
            'sso_link_code_until' => gmdate('Y-m-d H:i:s', time() + 3600)), $changes);
        $user['sso_link_code_hash'] = $changes['sso_link_code_hash']
            ?? SsoIdentity::codeHash($code, $user['identity_key'], $user['stamp'], RestoreGeneration::current());
        return $user;
    }

    public function testACodeLooksLikeWhatMakeLinkCodeMakes()
    {
        $this->assertTrue(SsoIdentity::codeLooksRight($this->code()));
        $this->assertTrue(SsoIdentity::codeLooksRight(str_repeat('A', 43)));
        $this->assertFalse(SsoIdentity::codeLooksRight(str_repeat('A', 42)));
        $this->assertFalse(SsoIdentity::codeLooksRight(str_repeat('A', 44)));
        $this->assertFalse(SsoIdentity::codeLooksRight(str_repeat('A', 42) . '+'));
        $this->assertFalse(SsoIdentity::codeLooksRight(str_repeat('A', 42) . "\n"));
        $this->assertFalse(SsoIdentity::codeLooksRight(null));
    }

    public function testTheHashCoversTheKeyStampAndGeneration()
    {
        $hash = SsoIdentity::codeHash('c', 'k', 's', 'g');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        $this->assertNotSame($hash, SsoIdentity::codeHash('c', 'k2', 's', 'g'));
        $this->assertNotSame($hash, SsoIdentity::codeHash('c', 'k', 's2', 'g'));
        $this->assertNotSame($hash, SsoIdentity::codeHash('c', 'k', 's', 'g2'));
        $this->assertNotSame($hash, SsoIdentity::codeHash('c2', 'k', 's', 'g'));
    }

    public function testAnUnexpiredCodeMatches()
    {
        $code = $this->code();
        $this->assertTrue(SsoIdentity::codeMatches($this->userWithCode($code), $code));
        $this->assertFalse(SsoIdentity::codeMatches($this->userWithCode($code), $this->code()));
    }

    public function testAnExpiredOrClearedCodeDoesntMatch()
    {
        $code = $this->code();
        $this->assertFalse(SsoIdentity::codeMatches($this->userWithCode($code, array('sso_link_code_until' => gmdate('Y-m-d H:i:s', time() - 1))), $code));
        $this->assertFalse(SsoIdentity::codeMatches($this->userWithCode($code, array('sso_link_code_until' => '1970-01-01 00:00:00')), $code));
        $this->assertFalse(SsoIdentity::codeMatches($this->userWithCode($code, array('sso_link_code_hash' => '')), $code));
    }

    public function testACodeMadeBeforeAStampChangeOrMfaResetDoesntMatch()
    {
        $code = $this->code();
        $user = $this->userWithCode($code);
        $user['stamp'] = 'a new stamp';
        $this->assertFalse(SsoIdentity::codeMatches($user, $code));

        $user = $this->userWithCode($code);
        $user['identity_key'] = str_repeat('j', 32);
        $this->assertFalse(SsoIdentity::codeMatches($user, $code));
    }

    public function testACodeMadeBeforeARestoreDoesntMatch()
    {
        $code = $this->code();
        $user = $this->userWithCode($code, array('sso_link_code_hash' => SsoIdentity::codeHash($code, str_repeat('k', 32), 'the stamp', str_repeat('0', 32))));
        $this->assertFalse(SsoIdentity::codeMatches($user, $code));
    }

    public function testNoCodeMatchesWithoutARestoreGeneration()
    {
        $code = $this->code();
        $user = $this->userWithCode($code);
        $this->tearDown();
        $this->assertFalse(SsoIdentity::codeMatches($user, $code));
    }

    // ===== Turning password sign-in on (Edit User) =====

    public function testTurningPasswordSignInOnDropsTheProvidersRoles()
    {
        // An administrator from the provider's group, saved with the switches as the form opened them (no JavaScript)
        $this->assertSame(array(0, 1), SsoIdentity::passwordSignInRoles(false, false, '1', '0', '1', '0'));
        // An older form, without baselines
        $this->assertSame(array(0, 1), SsoIdentity::passwordSignInRoles(false, false, '1', '0', null, null));
    }

    public function testRolesChangedInTheSameSaveAreKept()
    {
        // Without JavaScript: a switch changed from the form's baseline is the administrator's choice
        $this->assertSame(array(1, 1), SsoIdentity::passwordSignInRoles(false, false, '1', '1', '0', '0'));
        $this->assertSame(array(0, 0), SsoIdentity::passwordSignInRoles(false, false, '0', '0', '0', '1'));
        // With the switches js/password-sign-in-roles.js set to the defaults, what's submitted is what was chosen
        $this->assertSame(array(1, 0), SsoIdentity::passwordSignInRoles(true, false, '1', '0', '1', '0'));
        $this->assertSame(array(0, 1), SsoIdentity::passwordSignInRoles(true, false, '0', '1', '1', '0'));
    }

    public function testTheAdminAccountsKeepTheirFixedRoles()
    {
        $this->assertSame(array(1, 0), SsoIdentity::passwordSignInRoles(false, true, '1', '0', '1', '0'));
    }

    // Edit User's form says when it showed the two switches, so a form without them (opened before the update, or while
    // single sign-on wasn't available) never turns password sign-in or single sign-on off
    public function testEditUserOnlyTakesTheSwitchesFromAFormThatShowedThem()
    {
        $edit = file_get_contents(dirname(__DIR__, 2) . '/admin/users/edit.php');
        $this->assertStringContainsString("if (!\$sso_available || \$posted('sso_switches_shown') !== '1') {", $edit);
        $shown = strpos($edit, "echo \$form->showInputHidden('sso_switches_shown', '1');");
        $this->assertNotFalse($shown);
        // Inside the block that shows the switches
        $block = strrpos(substr($edit, 0, $shown), 'if ($sso_available && $sso_columns) {');
        $this->assertNotFalse($block);
        $this->assertStringNotContainsString("\n}\n", substr($edit, $block, $shown - $block));
        $this->assertStringContainsString("js/password-sign-in-roles.js", $edit);
    }

    // Deleting a user is an administration write too: the settings and provider rows locked, then the acting
    // administrator checked again, session and all
    public function testEditUsersDeleteChecksTheActorsSession()
    {
        $edit = file_get_contents(dirname(__DIR__, 2) . '/admin/users/edit.php');
        $delete = substr($edit, strpos($edit, 'if (!DomainMOD\\LastAdministrator::keepsOne($pdo, $uid, 0, 0, 0)) {') - 200, 900);
        $this->assertStringContainsString('DomainMOD\\Sso::lockForAdmin($pdo);', $delete);
        $this->assertStringContainsString('DomainMOD\\Sso::actorProblem($pdo, $_SESSION, $sso_settings, $sso_provider)', $delete);
        $this->assertStringNotContainsString('stillManages', $delete);
    }

    // Edit User's switches are 1 or 0, so a crafted 2 can't pass through a value that's neither "turning on" nor
    // "turning off" (and skip the checks on both)
    public function testEditUsersSwitchesAreOneOrZero()
    {
        $edit = file_get_contents(dirname(__DIR__, 2) . '/admin/users/edit.php');
        foreach (array('new_is_admin', 'new_read_only', 'new_is_active', 'new_password_sign_in', 'new_sso_allowed') as $name) {
            $this->assertStringContainsString("\$" . $name . " = (int) (\$_POST['" . $name . "'] ?? 0) === 1 ? 1 : 0;", $edit, $name);
        }
    }

    // A refused reserved username (admin or administrator) puts back the one the form was opened with, as before, since the
    // form shows a reserved username as fixed text with hidden inputs
    public function testARefusedReservedUsernameIsPutBack()
    {
        $edit = file_get_contents(dirname(__DIR__, 2) . '/admin/users/edit.php');
        $this->assertStringContainsString("if ((\$new_username == 'admin' || \$new_username == 'administrator') && \$target['username'] !== \$new_username) {\n"
            . "            \$invalid_username = '1';\n            \$new_username = \$original_username;\n        }", $edit);
    }

    // Only the primary administrator resets that account's password, as only they can edit it
    public function testResetPasswordKeepsThePrimaryAdministratorRule()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/admin/users/reset-password.php');
        $this->assertStringContainsString("if ((string) \$locked_user['username'] === 'admin') {", $page);
        $this->assertStringContainsString("if ((string) \$actor_username !== 'admin') {", $page);
        $this->assertStringContainsString("\$refusal === 'primary'", $page);
    }

    // Reset Password checks the locked row's email address byte for byte, so the password never goes to an address
    // another administrator has just corrected (the UPDATE's comparison uses the column's collation)
    public function testResetPasswordComparesTheLockedAddressExactly()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/admin/users/reset-password.php');
        $this->assertStringContainsString("hash_equals((string) \$result->email_address, (string) \$locked_user['email_address'])", $page);
    }

    // The provider's name is the administrator's own text, so every page escapes it (showSwitch() prints its label as HTML)
    public function testTheSingleSignOnPageEscapesTheProviderName()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/admin/sso/index.php');
        $this->assertStringContainsString("sprintf(_('Also Sign Out of %s'), htmlspecialchars(DomainMOD\\Sso::displayName(\$provider), ENT_QUOTES, 'UTF-8')) : _('Also Sign Out of the Provider'))", $page);
        // A field mistake's tags are stripped (Form::errorFeedback()), so the secret's prefix is given as entities
        $this->assertStringContainsString("can't start with %2\\\$s.\", DomainMOD\\Sso::SECRET_MAX),\n            number_format(DomainMOD\\Sso::SECRET_MAX), '&lt;enc1&gt;'));", $page);
        $this->assertStringNotContainsString("can't start with <enc1>", $page);
    }

    // Edit User shows a new code's address only while it's still the user's live code: a newer code, a turned-off user, or
    // a user no longer allowed to use single sign-on hides it, by the checks sso/link.php makes
    public function testEditUserShowsALinkCodeOnlyWhileItsLive()
    {
        $code = $this->code();
        $live = function (array $changes) use ($code) {
            $user = array_merge(array('active' => '1', 'sso_allowed' => '1'), $this->userWithCode($code), $changes);
            // Answered only for the query's own columns, with two_factor_stamp read as stamp
            $pdo = new RecordingPdo(array('FROM users' => function ($sql, $params) use ($user) {
                if (strpos($sql, 'SELECT active, sso_allowed, identity_key, two_factor_stamp AS stamp, sso_link_code_hash, sso_link_code_until') === false) return array();
                return (int) $params['user_id'] === 7 ? array($user) : array();
            }));
            return (new SsoIdentity($pdo))->codeIsLive(7, $code);
        };
        $this->assertTrue($live(array()));
        $this->assertFalse($live(array('sso_link_code_hash' => SsoIdentity::codeHash($this->code(), str_repeat('k', 32), 'the stamp', RestoreGeneration::current()))));
        $this->assertFalse($live(array('active' => '0')));
        $this->assertFalse($live(array('sso_allowed' => '0')));
        $this->assertFalse($live(array('sso_link_code_until' => gmdate('Y-m-d H:i:s', time() - 1))));
        // No row for the user (fetch() gives false)
        $pdo = new RecordingPdo(array('FROM users' => array(array())));
        $this->assertFalse((new SsoIdentity($pdo))->codeIsLive(8, $code));
        $this->assertFalse((new SsoIdentity($pdo))->codeIsLive(8, ''));
    }

    // ===== A provider without a saved name =====

    // With no name saved, displayName() is '', so each page can use wording made for no name rather than a stand-in
    public function testAProviderWithoutANameHasNoDisplayName()
    {
        $this->assertSame('Okta', Sso::displayName(array('name' => ' Okta ')));
        $this->assertSame('', Sso::displayName(array('name' => '  ')));
        $this->assertSame('', Sso::displayName(array('name' => null)));
        $this->assertSame('', Sso::displayName(false));
    }

    public function testTheAlreadyLinkedMessageReadsWithAndWithoutAName()
    {
        $this->assertSame('That Okta account is already linked to another DomainMOD user.', SsoIdentity::alreadyLinkedMessage(array('name' => 'Okta')));
        $this->assertSame('That provider account is already linked to another DomainMOD user.', SsoIdentity::alreadyLinkedMessage(array('name' => '')));
    }

    // Every string that names the provider has one worded for no name beside it, and nothing uses "your provider" as a
    // stand-in name, which read as "links the your provider account" and "Also Sign Out of your provider"
    public function testEveryPageHasWordingForAProviderWithoutAName()
    {
        $root = dirname(__DIR__, 2);
        $pairs = array(
            'index.php' => array(
                array("_('Only administrators can sign in with a password. Sign in with %s.')", "_('Only administrators can sign in with a password. Sign in with single sign-on.')"),
                array("_('Your account signs in with %s, not a password.')", "_('Your account signs in with single sign-on, not a password.')"),
                array("_('Sign In With %s')", "_('Sign In With Single Sign-On')")),
            'sso/start.php' => array(array("_('Continue to %s')", "_('Continue to the provider')")),
            'sso/link.php' => array(
                array("_('Your %s account is linked.')", "_('Your provider account is linked.')"),
                array("_('Your %s account is linked. You can now sign in with it.')", "_('Your provider account is linked. You can now sign in with it.')"),
                array("_('Link your %1\$s account to %2\$s.')", "_('Link your provider account to %s.')"),
                array("_('%s will ask you to sign in, so you can check which account you use.')", "_('The provider will ask you to sign in, so you can check which account you use.')"),
                array("_('Sign In With %s')", "_('Sign In With Single Sign-On')")),
            'settings/security/index.php' => array(
                array("_('You sign in with %s.')", "_('You sign in with single sign-on.')"),
                array("_('%s will ask you to sign in, so you can check which account you link.')", "_('The provider will ask you to sign in, so you can check which account you link.')"),
                array("_('Link your %s account, so you can sign in with it. Enter your current password first.')", "_('Link your provider account, so you can sign in with it. Enter your current password first.')"),
                array("_('Link Your %s Account')", "_('Link Your Provider Account')")),
            // Each side is a singular and a plural (ngettext), so the unnamed one starts further on
            'admin/users/edit.php' => array(
                array("for %1\$s hour, and links the %2\$s account they sign in with. It won\\'t be shown again.'",
                    "for %s hour, and links the provider account they sign in with. It won\\'t be shown again.'", 600)),
            'admin/sso/index.php' => array(array("_('Also Sign Out of %s')", "_('Also Sign Out of the Provider')")));
        foreach ($pairs as $file => $strings) {
            $page = file_get_contents($root . '/' . $file);
            $this->assertStringNotContainsString("_('your provider')", $page, $file);
            foreach ($strings as $pair) {
                // The named string is the "a name is saved" side of a check on the provider's name alone (the whole
                // condition), with the unnamed one just after it
                $named = strpos($page, $pair[0]);
                $this->assertNotFalse($named, $file . ': ' . $pair[0]);
                $check = strrpos(substr($page, 0, $named), "!== '' ?");
                $this->assertNotFalse($check, $file . ': ' . $pair[0]);
                $this->assertLessThan(300, $named - $check, $file . ': ' . $pair[0]);
                $this->assertMatchesRegularExpression('/(\?php echo |= |\()(\$sso_name|\$name|DomainMOD\\\\Sso::displayName\(\$provider\)) $/', substr($page, 0, $check), $file . ': ' . $pair[0]);
                $unnamed = strpos($page, $pair[1], $named);
                $this->assertNotFalse($unnamed, $file . ': ' . $pair[1]);
                $this->assertLessThan($pair[2] ?? 400, $unnamed - $named, $file . ': ' . $pair[1]);
                $this->assertStringContainsString(' : ', substr($page, $named, $unnamed - $named), $file . ': ' . $pair[1]);
            }
        }
        // Both refusals use the helper, which is the only place the named refusal is written
        $identity = file_get_contents($root . '/classes/DomainMOD/SsoIdentity.php');
        $this->assertStringContainsString('? self::alreadyLinkedMessage($locked_provider) : null);', $identity);
        $this->assertStringContainsString('? self::alreadyLinkedMessage($provider)', $identity);
        $this->assertSame(1, substr_count($identity, "_('That %s account is already linked to another DomainMOD user.')"));
        $this->assertStringNotContainsString("_('your provider')", file_get_contents($root . '/classes/DomainMOD/Sso.php'));
    }

    // ===== The Single Sign-On page and Password Sign-In =====

    // With no linked users, the Issuer URL's help leaves out the sentence about them rather than saying "the 0 linked users"
    public function testTheIssuerHelpLeavesOutTheCountWithNoLinkedUsers()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/admin/sso/index.php');
        $this->assertStringContainsString("_('Issuer URL'), \$linked_count > 0 ? sprintf(ngettext('Changing it leaves the %s linked user unable to sign in until they link again.', 'Changing it leaves the %s linked users unable to sign in until they link again.', \$linked_count), number_format(\$linked_count)) : '',", $page);
    }

    // Each switch is spaced from the field below it the way System Settings' switches are, inside the section's grid
    public function testTheSingleSignOnPagesSwitchesAreSpacedLikeSystemSettings()
    {
        $root = dirname(__DIR__, 2);
        $this->assertStringContainsString("'<div class=\"domainmod-span-all mb-3\">', '</div>');", file_get_contents($root . '/admin/settings/index.php'));
        $page = file_get_contents($root . '/admin/sso/index.php');
        $this->assertSame(6, preg_match_all('/\$form->showSwitch\(/', $page));
        $this->assertSame(6, preg_match_all('/\$form->showSwitch\(.*\'<div class="domainmod-span-all mb-3">\', \'<\/div>\'\);$/m', $page));
    }

    // Password Sign-In's help says "only" once
    public function testThePasswordSignInHelpSaysOnlyOnce()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/admin/settings/index.php');
        $this->assertStringContainsString("_('Administrators Only has no effect unless single sign-on is on and working (see %sAdministration -> Single Sign-On%s).", $page);
        $this->assertStringNotContainsString('applies only', $page);
    }

    // ===== Make Link Code =====

    /*
     * Make Link Code's POST keeps the new address in the session under the user's ID and redirects, so a reload never
     * makes another code. That user's next GET (not a HEAD or a delete) shows it once, while it's still the user's live
     * code and the viewer isn't read-only now, on a response that's never cached, and clears only that user's entry, so
     * a reload doesn't show it again and another tab's code is kept.
     */
    public function testMakeLinkCodeRedirectsAndShowsTheAddressOnce()
    {
        $edit = file_get_contents(dirname(__DIR__, 2) . '/admin/users/edit.php');
        $post = strpos($edit, "if (\$_SERVER['REQUEST_METHOD'] == 'POST' && in_array(\$sso_action, array('unlink', 'link_code'), true)) {");
        $this->assertNotFalse($post);
        $end = strpos($edit, "\n}\n", $post);
        $block = substr($edit, $post, $end - $post);
        $commit = strpos($block, '$pdo->commit();');
        $kept = strpos($block, "\$_SESSION['s_sso_new_link_codes'][\$uid] = \$made_link_code;");
        $this->assertNotFalse($commit);
        $this->assertNotFalse($kept);
        $this->assertTrue($commit < $kept);
        $this->assertStringEndsWith("    header('Location: edit.php?uid=' . \$uid);\n    exit;\n", $block);
        $this->assertStringNotContainsString('$link_code_address', $block);
        $this->assertStringNotContainsString('Cache-Control', $block);

        $shown = strpos($edit, "if (\$_SERVER['REQUEST_METHOD'] === 'GET' && \$del !== 1 && isset(\$_SESSION['s_sso_new_link_codes'][\$uid])) {");
        $this->assertNotFalse($shown);
        $this->assertTrue($shown < $post);
        $read = substr($edit, $shown, strpos($edit, "\n}\n", $shown) - $shown);
        $this->assertStringContainsString("unset(\$_SESSION['s_sso_new_link_codes'][\$uid]);", $read);
        $this->assertStringContainsString("if (\$system->authFlags()['read_only'] === 0 && is_string(\$new_link_code) && \$sso_identity->codeIsLive(\$uid, \$new_link_code)) {\n"
            . "        \$sso_settings_now = DomainMOD\\Sso::settings(\$pdo);\n        if (\$sso_settings_now && DomainMOD\\Sso::httpsProblem(\$sso_settings_now['full_url'] ?? '') === '') {\n"
            . "            \$link_code_address = DomainMOD\\Sso::baseUrl(\$sso_settings_now['full_url']) . '/sso/link.php?u=' . \$uid . '&code=' . \$new_link_code;\n"
            . "            header('Cache-Control: no-store');\n        }\n    }", $read);
        // The POST keeps only the code, so the address always uses the Full DomainMOD URL as it is when it's shown
        $this->assertStringContainsString("\$made_link_code = \$code;\n", $block);
        $this->assertSame(1, substr_count($edit, "'/sso/link.php?u='"));
        // Set only to '' at the top and in the block above
        $this->assertSame(2, preg_match_all('/\$link_code_address = /', $edit));
        $this->assertStringContainsString("header('Cache-Control: no-store');", $read);
        $this->assertTrue(strpos($read, 'unset(') < strpos($read, '$link_code_address = DomainMOD'));
        // A password sign-in or SSO sign-in clears an address that was never shown
        $this->assertContains('s_sso_new_link_codes', Sso::SESSION_KEYS);
    }

} //@formatter:on
