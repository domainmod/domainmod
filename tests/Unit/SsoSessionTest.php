<?php
/**
 * /tests/Unit/SsoSessionTest.php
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

use DomainMOD\Login;
use DomainMOD\RestoreGeneration;
use DomainMOD\Sso;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Tests\Support\SsoFixtures;
use DomainMOD\Time;
use DomainMOD\TwoFactor;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Single sign-on sessions and password sign-in (see .data/plans/SSO-PLAN.local.md, "Tests", "Sessions and passwords"
 * and "Sign-in state"): Sso::sessionProblem(), Sso::passwordRefusal() with Administrators Only, Login::completeSignIn()
 * with a prepared sign-in, and TwoFactor::sessionResult() for an SSO session. Each test runs in its own process, since
 * it defines WEB_ROOT and DIR_TEMP (the restore generation lives there).
 */
#[RunTestsInSeparateProcesses]
class SsoSessionTest extends TestCase
{
    const NOW = 1700000000;

    protected $temp;

    protected function setUp(): void
    {
        $this->temp = sys_get_temp_dir() . '/domainmod-sso-session-' . bin2hex(random_bytes(6));
        mkdir($this->temp);
        define('DIR_TEMP', $this->temp);
        define('WEB_ROOT', '/dm');
        define('DEBUG_MODE', 0);
        define('SOFTWARE_TITLE', 'DomainMOD');
        $GLOBALS['force_https'] = 1;
        $_SESSION = array();
        Sso::forgetAvailability();
    }

    protected function tearDown(): void
    {
        $_SESSION = array();
        if (!is_dir($this->temp)) return;
        foreach (scandir($this->temp) as $name) {
            if ($name !== '.' && $name !== '..') unlink($this->temp . '/' . $name);
        }
        rmdir($this->temp);
    }

    protected function db($provider = null, $db_version = '5.0.0')
    {
        return new RecordingPdo(SsoFixtures::answers($provider, $db_version));
    }

    // ===== sessionProblem() =====

    protected function ssoSession(array $changes = array())
    {
        return array_merge(array('s_sign_in_method' => 'sso', 's_sso_revision' => 4,
            's_sso_generation' => RestoreGeneration::current(), 's_sso_time' => self::NOW - 60), $changes);
    }

    protected function sessionProblem(array $session, $provider = null, $settings = null, $now = self::NOW, $db_version = '5.0.0')
    {
        $provider = $provider ?? SsoFixtures::provider();
        $settings = $settings ?? array('full_url' => SsoFixtures::FULL_URL);
        return Sso::sessionProblem($this->db($provider, $db_version), $session, $settings, $provider, $now);
    }

    public function testACurrentSsoSessionIsValid()
    {
        $this->assertSame('', $this->sessionProblem($this->ssoSession()));
    }

    public function testAnSsoSessionEndsWhenTheProviderIsTurnedOff()
    {
        $off = SsoFixtures::provider(array('active' => '0'));
        $this->assertSame('off', $this->sessionProblem($this->ssoSession(), $off));
    }

    public function testAnSsoSessionEndsWhenTheSettingsAreSaved()
    {
        // A save raises the provider's revision
        $this->assertSame('revision', $this->sessionProblem($this->ssoSession(), SsoFixtures::provider(array('revision' => '5'))));
        $this->assertSame('revision', $this->sessionProblem($this->ssoSession(array('s_sso_revision' => null))));
    }

    public function testAnSsoSessionEndsAfterARestore()
    {
        $this->assertSame('generation', $this->sessionProblem($this->ssoSession(array('s_sso_generation' => str_repeat('a', 32)))));
        $this->assertSame('generation', $this->sessionProblem($this->ssoSession(array('s_sso_generation' => ''))));
    }

    public function testAnSsoSessionEndsAfterSessionLength()
    {
        $two_hours = SsoFixtures::provider(array('session_hours' => '2'));
        $this->assertSame('', $this->sessionProblem($this->ssoSession(array('s_sso_time' => self::NOW - 7199)), $two_hours));
        $this->assertSame('expired', $this->sessionProblem($this->ssoSession(array('s_sso_time' => self::NOW - 7200)), $two_hours));
        // A start in the future, or none at all
        $this->assertSame('expired', $this->sessionProblem($this->ssoSession(array('s_sso_time' => self::NOW + 10))));
        $this->assertSame('expired', $this->sessionProblem($this->ssoSession(array('s_sso_time' => 0))));
        // Session Length is kept between 1 and 24 hours
        $zero = SsoFixtures::provider(array('session_hours' => '0'));
        $this->assertSame('expired', $this->sessionProblem($this->ssoSession(array('s_sso_time' => self::NOW - 3600)), $zero));
        $huge = SsoFixtures::provider(array('session_hours' => '200'));
        $this->assertSame('expired', $this->sessionProblem($this->ssoSession(array('s_sso_time' => self::NOW - 86400)), $huge));
    }

    public function testAnSsoSessionEndsWhenTheHttpsConditionsDont()
    {
        $this->assertSame('https', $this->sessionProblem($this->ssoSession(), null, array('full_url' => 'http://dm.example.com/dm')));
        $this->assertSame('https', $this->sessionProblem($this->ssoSession(), null, false));
        $GLOBALS['force_https'] = 0;
        $this->assertSame('https', $this->sessionProblem($this->ssoSession()));
    }

    public function testAnSsoSessionEndsWhenSingleSignOnIsUnavailable()
    {
        $this->assertSame('unavailable', $this->sessionProblem($this->ssoSession(), null, null, self::NOW, '4.27.0'));
        Sso::forgetAvailability();
        // A provider table with a second row
        $pdo = new RecordingPdo(SsoFixtures::answers(null, '5.0.0', array('FROM sso_providers ORDER BY id LIMIT 2' =>
            array(array(SsoFixtures::provider(), SsoFixtures::provider(array('id' => '2')))))));
        $this->assertSame('unavailable', Sso::sessionProblem($pdo, $this->ssoSession(), array('full_url' => SsoFixtures::FULL_URL),
            SsoFixtures::provider(), self::NOW));
    }

    public function testAvailabilityNeedsEveryColumnAndTheirDefaults()
    {
        $this->assertTrue(Sso::isAvailableNow($this->db()));

        // A users table whose grandfathered flags still default to 1 (an addColumns() that stopped part-way)
        Sso::forgetAvailability();
        $rows = array();
        foreach (SsoFixtures::schemaRows() as $row) {
            if ($row[1] === 'password_proven') $row[2] = "'1'";
            $rows[] = array('TABLE_NAME' => $row[0], 'COLUMN_NAME' => $row[1], 'COLUMN_DEFAULT' => $row[2]);
        }
        $pdo = new RecordingPdo(array('INFORMATION_SCHEMA.COLUMNS' => array($rows)) + SsoFixtures::answers());
        $this->assertFalse(Sso::isAvailableNow($pdo));

        // A missing column
        Sso::forgetAvailability();
        $rows = array();
        foreach (SsoFixtures::schemaRows() as $row) {
            if ($row[1] !== 'identity_key') $rows[] = array('TABLE_NAME' => $row[0], 'COLUMN_NAME' => $row[1], 'COLUMN_DEFAULT' => $row[2]);
        }
        $pdo = new RecordingPdo(array('INFORMATION_SCHEMA.COLUMNS' => array($rows)) + SsoFixtures::answers());
        $this->assertFalse(Sso::isAvailableNow($pdo));

        // No row 1
        Sso::forgetAvailability();
        $this->assertFalse(Sso::isAvailableNow($this->db(SsoFixtures::provider(array('id' => '2')))));
        Sso::forgetAvailability();
        $this->assertFalse(Sso::isAvailableNow($this->db(false)));
    }

    public function testAPasswordSessionHasNoSsoChecks()
    {
        $this->assertFalse(Sso::isSsoSession(array('s_sign_in_method' => 'password')));
        $this->assertFalse(Sso::isSsoSession(array()));
        $this->assertTrue(Sso::isSsoSession($this->ssoSession()));
        $this->assertSame('', Sso::ssoWriteProblem($this->db(), array('s_user_id' => 7)));
    }

    // Each locked recheck of a signed-in session's own row compares its username by the column's collation, as
    // System::authCheckResult() does: the administration writes, a link from Settings -> Security, and Profile's saves
    public function testTheLockedRechecksCompareTheSessionsUsername()
    {
        $root = dirname(__DIR__, 2);
        $sso = file_get_contents($root . '/classes/DomainMOD/Sso.php');
        $this->assertStringContainsString('SELECT id, (username = :session_username) AS same_username, `password`, active, two_factor_stamp AS stamp', $sso);
        $identity = file_get_contents($root . '/classes/DomainMOD/SsoIdentity.php');
        $this->assertStringContainsString("\$this->lockUser(\$user_id, \$entry['purpose'] === 'link' ? (string) (\$session['s_username'] ?? '') : null);", $identity);
        $this->assertStringContainsString("'same_username' => \$user['same_username'] ?? '0');", $identity);
        $profile = file_get_contents($root . '/settings/profile/index.php');
        $this->assertStringContainsString('(username = :session_username) AS same_username', $profile);
        $this->assertSame(2, substr_count($profile, "\$stmt->bindValue('session_username', (string) (\$_SESSION['s_username'] ?? ''), PDO::PARAM_STR);"));
        $this->assertStringContainsString("'same_username' => \$row['same_username']);", $profile);
    }

    // Profile's second save reads the provider's row again for an SSO session, so it checks the provider as it is now,
    // never the copy the request first read, and takes no settings lock while it may wait on fee rows
    public function testProfilesSecondSaveRechecksTheProviderAsItIsNow()
    {
        $profile = file_get_contents(dirname(__DIR__, 2) . '/settings/profile/index.php');
        $this->assertStringContainsString('$second_settings = DomainMOD\\Sso::settings($pdo);', $profile);
        $this->assertStringContainsString('$second_provider = $sso_session && DomainMOD\\Sso::hasProviderTable($pdo) ? DomainMOD\\Sso::provider($pdo, true) : false;', $profile);
        $this->assertStringContainsString('if (!$row_checks($plain_user, $email_left, $second_settings, $second_provider)) {', $profile);
        $this->assertStringNotContainsString('DomainMOD\\Sso::provider($pdo) : false)) {', $profile);
    }

    public function testSessionStillValidChecksTheLockedUserFirst()
    {
        $session = $this->ssoSession(array('s_user_id' => 7, 's_stored_hash' => 'the hash', 's_two_factor_stamp' => 'the stamp'));
        $user = array('id' => '7', 'active' => '1', 'password' => 'the hash', 'stamp' => 'the stamp');
        $settings = array('full_url' => SsoFixtures::FULL_URL);
        $provider = SsoFixtures::provider();

        $this->assertSame('', Sso::sessionStillValid($this->db(), $session, $settings, $provider, $user, self::NOW));
        $this->assertSame('missing', Sso::sessionStillValid($this->db(), $session, $settings, $provider, array('active' => '0') + $user, self::NOW));
        $this->assertSame('user', Sso::sessionStillValid($this->db(), $session, $settings, $provider, array('id' => '8') + $user, self::NOW));
        $this->assertSame('password', Sso::sessionStillValid($this->db(), $session, $settings, $provider, array('password' => 'new') + $user, self::NOW));
        $this->assertSame('stamp', Sso::sessionStillValid($this->db(), $session, $settings, $provider, array('stamp' => 'new') + $user, self::NOW));
        $this->assertSame('off', Sso::sessionStillValid($this->db(), $session, $settings, SsoFixtures::provider(array('active' => '0')), $user, self::NOW));
        // With the username compared too (by the column's collation, in the caller's read), a renamed user's session no
        // longer passes, as on its next page
        $this->assertSame('', Sso::sessionStillValid($this->db(), $session, $settings, $provider, array('same_username' => '1') + $user, self::NOW));
        $this->assertSame('user', Sso::sessionStillValid($this->db(), $session, $settings, $provider, array('same_username' => '0') + $user, self::NOW));
        $this->assertSame('user', Sso::sessionStillValid($this->db(), $session, $settings, $provider, array('same_username' => null) + $user, self::NOW));
    }

    // ===== Password sign-in =====

    protected function user(array $changes = array())
    {
        return array_merge(array('id' => '7', 'active' => '1', 'admin' => '0', 'read_only' => '1', 'password_sign_in' => '1'), $changes);
    }

    protected function adminsOnly($on = 1)
    {
        return array('full_url' => SsoFixtures::FULL_URL, 'password_sign_in_admins_only' => $on);
    }

    public function testPasswordSignInIsAllowedByDefault()
    {
        $this->assertSame('', Sso::passwordRefusal($this->db(), $this->adminsOnly(0), SsoFixtures::provider(), $this->user()));
        // Before 5.0.0: no provider row and no column
        $old_user = $this->user();
        unset($old_user['password_sign_in']);
        $this->assertSame('', Sso::passwordRefusal($this->db(), array('full_url' => SsoFixtures::FULL_URL), false, $old_user));
    }

    public function testAUserWithoutPasswordSignInIsRefused()
    {
        $this->assertSame('password_sign_in', Sso::passwordRefusal($this->db(), $this->adminsOnly(0), SsoFixtures::provider(), $this->user(array('password_sign_in' => '0'))));
        // Even while single sign-on is hidden
        $this->assertSame('password_sign_in', Sso::passwordRefusal($this->db(), false, false, $this->user(array('password_sign_in' => '0', 'admin' => '1'))));
    }

    public function testAMissingOrInactiveUserIsRefused()
    {
        $this->assertSame('missing', Sso::passwordRefusal($this->db(), $this->adminsOnly(0), SsoFixtures::provider(), false));
        $this->assertSame('missing', Sso::passwordRefusal($this->db(), $this->adminsOnly(0), SsoFixtures::provider(), $this->user(array('active' => '0'))));
    }

    public function testAdministratorsOnlyRefusesOtherUsersWhileSingleSignOnWorks()
    {
        $this->assertSame('', Sso::localProblem($this->db(), $this->adminsOnly(), SsoFixtures::provider()));
        $this->assertSame('admins_only', Sso::passwordRefusal($this->db(), $this->adminsOnly(), SsoFixtures::provider(), $this->user()));
        $this->assertSame('', Sso::passwordRefusal($this->db(), $this->adminsOnly(), SsoFixtures::provider(), $this->user(array('admin' => '1'))));
    }

    public function testAdministratorsOnlyIsSuspendedWhileSingleSignOnCantBeUsed()
    {
        $cases = array(
            'turned off' => array(SsoFixtures::provider(array('active' => '0')), 'off'),
            'keys too old' => array(SsoFixtures::provider(array('cache_time' => gmdate('Y-m-d H:i:s', time() - 90000))), 'stale'),
            'no client secret' => array(SsoFixtures::provider(array('client_secret' => '')), 'secret'),
            'a client secret that cannot be opened' => array(SsoFixtures::provider(array('client_secret' => \DomainMOD\SecretBox::PREFIX . 'damaged')), 'secret'),
        );
        foreach ($cases as $name => list($provider, $problem)) {
            Sso::forgetAvailability();
            $this->assertSame($problem, Sso::localProblem($this->db($provider), $this->adminsOnly(), $provider), $name);
            Sso::forgetAvailability();
            $this->assertSame('', Sso::passwordRefusal($this->db($provider), $this->adminsOnly(), $provider, $this->user()), $name);
        }

        // Over plain HTTP
        $this->assertSame('', Sso::passwordRefusal($this->db(), array('full_url' => 'http://dm.example.com/dm') + $this->adminsOnly(), SsoFixtures::provider(), $this->user()));
    }

    public function testAdministratorsOnlyIsSuspendedWithoutARestoreGeneration()
    {
        $this->tearDown();
        $this->assertSame('generation', Sso::localProblem($this->db(), $this->adminsOnly(), SsoFixtures::provider()));
        $this->assertSame('', Sso::passwordRefusal($this->db(), $this->adminsOnly(), SsoFixtures::provider(), $this->user()));
    }

    public function testAStaleKeySetIsAllowedOnlyWhereItIsRefreshedFirst()
    {
        $old = SsoFixtures::provider(array('cache_time' => gmdate('Y-m-d H:i:s', time() - 90000)));
        $this->assertSame('stale', Sso::localProblem($this->db($old), $this->adminsOnly(), $old));
        $this->assertSame('', Sso::localProblem($this->db($old), $this->adminsOnly(), $old, true));
    }

    // ===== Login::completeSignIn() with a prepared sign-in =====

    // Login without its database: reading the database version is counted, and must never happen with $prepared
    protected function login()
    {
        return new class extends Login {
            public $version_reads = 0;

            public function __construct()
            {
            }

            protected function getDbVersion()
            {
                $this->version_reads++;
                return 'read from the database';
            }

            protected function regenerateSession()
            {
                return true;
            }
        };
    }

    // A session with a pending code step, Settings -> Security's permissions, and other SSO entries
    protected function leftovers()
    {
        return array('s_two_factor_pending' => array('user_id' => 7), 's_two_factor_permissions' => array('regenerate' => 1),
            's_two_factor_recovery' => 1, 's_sso_pending' => array('state' => array()), 's_sso_confirm' => array('x' => 1),
            's_sso_link_codes' => array('c' => 1), 's_sso_new_link_codes' => array(3 => 'c'), 's_password_proven' => 1, 's_sso_id_token' => 'old.id.token',
            's_sso_end_session' => 'https://old/logout', 's_sso_logout_return' => 'https://old/', 's_user_redirect' => '/domains/');
    }

    public function testAnSsoSignInSetsItsKeysAndClearsWhatCameBefore()
    {
        $_SESSION = $this->leftovers();
        $login = $this->login();
        $prepared = array('db_version' => '5.0.0', 'csrf_token' => str_repeat('c', 64), 'method' => 'sso',
            'sso' => array('revision' => 4, 'generation' => 'the generation', 'time' => self::NOW));

        $this->assertTrue($login->completeSignIn(7, 'jo', 'the hash', array('stamp' => 'the stamp', 'verified' => 0), false, $prepared));

        $this->assertSame(0, $login->version_reads);
        $this->assertSame('5.0.0', $_SESSION['s_system_db_version']);
        $this->assertSame(str_repeat('c', 64), $_SESSION['s_csrf_token']);
        $this->assertSame('sso', $_SESSION['s_sign_in_method']);
        $this->assertSame(self::NOW, $_SESSION['s_sso_time']);
        $this->assertSame(4, $_SESSION['s_sso_revision']);
        $this->assertSame('the generation', $_SESSION['s_sso_generation']);
        $this->assertSame('the stamp', $_SESSION['s_two_factor_stamp']);
        $this->assertSame(1, $_SESSION['s_is_logged_in']);
        foreach (array('s_two_factor_pending', 's_two_factor_permissions', 's_two_factor_recovery', 's_sso_pending', 's_sso_confirm',
                     's_sso_link_codes', 's_sso_new_link_codes', 's_password_proven', 's_sso_id_token', 's_sso_end_session', 's_sso_logout_return') as $key) {
            $this->assertArrayNotHasKey($key, $_SESSION, $key);
        }
        $this->assertSame('/domains/', $_SESSION['s_user_redirect']);
    }

    public function testAnSsoSignInKeepsTheProvidersSignOutDetails()
    {
        $login = $this->login();
        $prepared = array('db_version' => '5.0.0', 'csrf_token' => 'token', 'method' => 'sso', 'sso' => array('revision' => 4,
            'generation' => 'g', 'time' => self::NOW, 'id_token' => 'new.id.token', 'end_session' => 'https://idp/logout',
            'logout_return' => 'https://dm/'));

        $this->assertTrue($login->completeSignIn(7, 'jo', 'the hash', null, false, $prepared));

        $this->assertSame('new.id.token', $_SESSION['s_sso_id_token']);
        $this->assertSame('https://idp/logout', $_SESSION['s_sso_end_session']);
        $this->assertSame('https://dm/', $_SESSION['s_sso_logout_return']);
    }

    public function testAPasswordSignInClearsTheSsoKeys()
    {
        $_SESSION = $this->leftovers() + array('s_sign_in_method' => 'sso', 's_sso_time' => self::NOW, 's_sso_revision' => 4,
            's_sso_generation' => 'g');
        $login = $this->login();
        $prepared = array('db_version' => '5.0.0', 'csrf_token' => str_repeat('d', 64), 'method' => 'password');

        $this->assertTrue($login->completeSignIn(7, 'jo', 'the hash', null, false, $prepared));

        $this->assertSame(0, $login->version_reads);
        $this->assertSame(str_repeat('d', 64), $_SESSION['s_csrf_token']);
        foreach (Sso::SESSION_KEYS as $key) $this->assertArrayNotHasKey($key, $_SESSION, $key);
        // A password sign-in's own code step is left for two-factor.php
        $this->assertArrayHasKey('s_two_factor_pending', $_SESSION);
    }

    public function testWithoutAPreparedSignInTheVersionIsRead()
    {
        $login = $this->login();
        $this->assertTrue($login->completeSignIn(7, 'jo', 'the hash'));
        $this->assertSame(1, $login->version_reads);
        $this->assertSame('read from the database', $_SESSION['s_system_db_version']);
        $this->assertArrayNotHasKey('s_sign_in_method', $_SESSION);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $_SESSION['s_csrf_token']);
    }

    public function testAnEmptyPreparedTokenIsReplacedWithANewOne()
    {
        $login = $this->login();
        $this->assertTrue($login->completeSignIn(7, 'jo', 'the hash', null, false, array('db_version' => '5.0.0', 'csrf_token' => '')));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $_SESSION['s_csrf_token']);
        $this->assertSame(0, $login->version_reads);
    }

    // ===== TwoFactor::sessionResult() for an SSO session =====

    protected function twoFactor()
    {
        return Instance::withoutConstructor(TwoFactor::class, array('secret_key' => 'a key', 'pdo' => null, 'time' => new Time()));
    }

    protected function state(array $values = array())
    {
        return $values + array('id' => 7, 'secret' => '', 'new_password' => '0', 'required' => '0',
            'codes_confirmed' => '1', 'stamp' => 'the stamp', 'last_step' => 0, 'password' => 'the hash');
    }

    public function testAnSsoSessionSkipsThePasswordSignInSteps()
    {
        $sso = array('s_sign_in_method' => 'sso', 's_stored_hash' => 'the hash', 's_two_factor_stamp' => 'the stamp');
        $password = array('s_stored_hash' => 'the hash', 's_two_factor_stamp' => 'the stamp');
        $two_factor = $this->twoFactor();

        // A temporary password (new_password) is a password sign-in step
        $temporary = $this->state(array('new_password' => '1'));
        $this->assertSame('steps_pending', $two_factor->sessionResult($temporary, $password, '/domains/index.php'));
        $this->assertSame('valid', $two_factor->sessionResult($temporary, $sso, '/domains/index.php'));

        // "Require MFA for All Users", unverified, with setup to do
        $required = $this->state(array('required' => '1'));
        $this->assertSame('steps_pending', $two_factor->sessionResult($required, $password, '/domains/index.php'));
        $this->assertSame('valid', $two_factor->sessionResult($required, $sso, '/domains/index.php'));
    }

    public function testAnSsoSessionStillChecksTheHashAndStamp()
    {
        $two_factor = $this->twoFactor();
        $this->assertSame('invalid', $two_factor->sessionResult($this->state(), array('s_sign_in_method' => 'sso',
            's_stored_hash' => 'an old hash', 's_two_factor_stamp' => 'the stamp'), '/domains/index.php'));
        $this->assertSame('invalid', $two_factor->sessionResult($this->state(), array('s_sign_in_method' => 'sso',
            's_stored_hash' => 'the hash', 's_two_factor_stamp' => 'an old stamp'), '/domains/index.php'));
        $this->assertSame('invalid', $two_factor->sessionResult($this->state(), array('s_sign_in_method' => 'sso',
            's_stored_hash' => 'the hash'), '/domains/index.php'));
        $this->assertSame('invalid', $two_factor->sessionResult(false, array('s_sign_in_method' => 'sso'), '/domains/index.php'));
    }

} //@formatter:on
