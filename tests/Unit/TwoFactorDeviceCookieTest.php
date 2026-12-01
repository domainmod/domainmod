<?php
/**
 * /tests/Unit/TwoFactorDeviceCookieTest.php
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

use DomainMOD\TwoFactor;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/*
 * Remember This Device on a browser that several users share: each user has their own cookie, so one user's sign-in
 * can't replace or delete another's, and the old shared cookie from 4.27.0 and 5.0.0 moves to its user's own name
 */
class TwoFactorDeviceCookieTest extends TestCase
{
    const NOW = 1700000000;
    const OLD = '__Secure-domainmod-device';

    protected function setUp(): void
    {
        $_SERVER['HTTPS'] = 'on';
        unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    }

    /*
     * A TwoFactor whose device lookups come from $devices (token => array(user ID, expiry), or a Throwable to throw),
     * with every lookup and Forget All Devices call recorded. $readable says whether the user's secret can be decrypted.
     */
    protected function twoFactor(array $devices, $readable = true, $forget_result = 1)
    {
        $two_factor = new class extends TwoFactor {
            public $devices = array();
            public $readable = true;
            public $forget_result = 1;
            public $lookups = array();
            public $forgets = array();

            public function __construct()
            {
            }

            public function decodeSecret($stored, $user_id)
            {
                return $this->readable ? str_repeat('s', self::SECRET_BYTES) : false;
            }

            public function findDevice($user_id, $password_hash, $token, $now, &$expires = null)
            {
                $this->lookups[] = array($user_id, $token);
                $device = $this->devices[$token] ?? null;
                if ($device instanceof \Throwable) throw $device;
                if ($device === null || $device[0] !== $user_id) return false;
                $expires = $device[1];
                return 'the stamp';
            }

            // Like the real delete, the user's rows are gone afterwards, so a lookup after it would miss
            public function forgetDevices($user_id, $password_hash, $stamp, ?array $session = null)
            {
                $this->forgets[] = $user_id;
                if ($this->forget_result !== false) {
                    $this->devices = array_filter($this->devices, function ($device) use ($user_id) {
                        return !is_array($device) || $device[0] !== $user_id;
                    });
                }
                return $this->forget_result;
            }
        };
        $two_factor->devices = $devices;
        $two_factor->readable = $readable;
        $two_factor->forget_result = $forget_result;
        return $two_factor;
    }

    protected function state($full_url = 'https://dm.test')
    {
        return array('id' => 7, 'secret' => 'stored', 'full_url' => $full_url);
    }

    public function testEachUserHasTheirOwnStableCookieName()
    {
        $name = TwoFactor::deviceCookieName(7);

        $this->assertSame($name, TwoFactor::deviceCookieName(7));
        $this->assertSame($name, TwoFactor::deviceCookieName('7'));
        $this->assertNotSame($name, TwoFactor::deviceCookieName(8));
        // A hash, so no username or plain user ID shows (a check for the ID's digits wouldn't work, since a hash can
        // contain them)
        $this->assertMatchesRegularExpression('/^__Secure-domainmod-device-[0-9a-f]{16}$/D', $name);
        $this->assertMatchesRegularExpression('/^__Secure-domainmod-device-[0-9a-f]{16}$/D', TwoFactor::deviceCookieName(12345));
        // Without WEB_ROOT, the install's path is the root
        $this->assertSame($name, TwoFactor::deviceCookieName(7, '/'));
        $this->assertSame(self::OLD, TwoFactor::oldDeviceCookieName());
    }

    // Two installs on one host, where the browser sends the root install's cookies to the other one too
    public function testTwoInstallsOnOneHostNeverShareAName()
    {
        $this->assertNotSame(TwoFactor::deviceCookieName(7, '/'), TwoFactor::deviceCookieName(7, '/staff/'));
        $this->assertSame(TwoFactor::deviceCookieName(7, '/staff/'), TwoFactor::deviceCookieName(7, '/staff/'));
    }

    public function testAValidCookieSkipsTheCodeAndLeavesEveryCookie()
    {
        $a = str_repeat('aa', 32);
        $b = str_repeat('bb', 32);
        $two_factor = $this->twoFactor(array($a => array(7, self::NOW + 100), $b => array(8, self::NOW + 200)));
        $cookies = array(TwoFactor::deviceCookieName(7) => $a, TwoFactor::deviceCookieName(8) => $b);

        $result = $two_factor->signInDevice($this->state(), 7, 'the hash', $cookies, self::NOW);

        $this->assertSame(array('stamp' => 'the stamp', 'set' => array(), 'delete' => array()), $result);
        // Only A's own token is looked up
        $this->assertSame(array(array(7, $a)), $two_factor->lookups);
    }

    // The bug: B's sign-in replaced A's cookie, then A's sign-in deleted B's
    public function testAMissDeletesOnlyTheUsersOwnCookie()
    {
        $b = str_repeat('bb', 32);
        $two_factor = $this->twoFactor(array($b => array(8, self::NOW + 200)));
        $cookies = array(TwoFactor::deviceCookieName(7) => str_repeat('cc', 32), TwoFactor::deviceCookieName(8) => $b);

        $result = $two_factor->signInDevice($this->state(), 7, 'the hash', $cookies, self::NOW);

        $this->assertFalse($result['stamp']);
        $this->assertSame(array(TwoFactor::deviceCookieName(7)), $result['delete']);
        $this->assertSame(array(), $result['set']);
        $this->assertSame(array(array(7, str_repeat('cc', 32))), $two_factor->lookups);
    }

    // That needs a recovery code, so the cookie can't skip the code step
    public function testASecretThatCantBeDecryptedDeletesOnlyTheUsersOwnCookie()
    {
        $a = str_repeat('aa', 32);
        $two_factor = $this->twoFactor(array($a => array(7, self::NOW + 100)), false);
        $cookies = array(TwoFactor::deviceCookieName(7) => $a, TwoFactor::deviceCookieName(8) => str_repeat('bb', 32));

        $result = $two_factor->signInDevice($this->state(), 7, 'the hash', $cookies, self::NOW);

        $this->assertSame(array('stamp' => false, 'set' => array(), 'delete' => array(TwoFactor::deviceCookieName(7))), $result);
        $this->assertSame(array(), $two_factor->lookups);
    }

    public function testAMissOnTheUsersOwnCookieLeavesTheOldOneUncheckedAndInPlace()
    {
        $old = str_repeat('aa', 32);
        $two_factor = $this->twoFactor(array($old => array(7, self::NOW + 100)));
        $cookies = array(TwoFactor::deviceCookieName(7) => str_repeat('cc', 32), self::OLD => $old);

        $result = $two_factor->signInDevice($this->state(), 7, 'the hash', $cookies, self::NOW);

        $this->assertFalse($result['stamp']);
        $this->assertSame(array(TwoFactor::deviceCookieName(7)), $result['delete']);
        $this->assertSame(array(array(7, str_repeat('cc', 32))), $two_factor->lookups);
    }

    public function testTheOldCookieMovesToItsUsersOwnNameWithTheDevicesExpiry()
    {
        $old = str_repeat('aa', 32);
        $two_factor = $this->twoFactor(array($old => array(7, self::NOW + 100)));

        $result = $two_factor->signInDevice($this->state(), 7, 'the hash', array(self::OLD => $old), self::NOW);

        $this->assertSame('the stamp', $result['stamp']);
        $this->assertSame(array(TwoFactor::deviceCookieName(7) => array($old, self::NOW + 100)), $result['set']);
        $this->assertSame(array(self::OLD), $result['delete']);
    }

    // It may be another user's who hasn't signed in yet
    public function testAnOldCookieThatIsntTheUsersStays()
    {
        $old = str_repeat('aa', 32);
        $two_factor = $this->twoFactor(array($old => array(7, self::NOW + 100)));

        $result = $two_factor->signInDevice($this->state(), 8, 'the hash', array(self::OLD => $old), self::NOW);

        $this->assertSame(array('stamp' => false, 'set' => array(), 'delete' => array()), $result);
        $this->assertSame(array(array(8, $old)), $two_factor->lookups);
    }

    public function testAnOldCookieWhoseLookupFailsStays()
    {
        $old = str_repeat('aa', 32);
        $two_factor = $this->twoFactor(array($old => new \PDOException('Deadlock')));

        $result = $two_factor->signInDevice($this->state(), 7, 'the hash', array(self::OLD => $old), self::NOW);

        // The code step follows
        $this->assertSame(array('stamp' => false, 'set' => array(), 'delete' => array()), $result);
    }

    public function testTheOldCookieIsntCheckedOrDeletedWhenTheSecretCantBeDecrypted()
    {
        $old = str_repeat('aa', 32);
        $two_factor = $this->twoFactor(array($old => array(7, self::NOW + 100)), false);

        $result = $two_factor->signInDevice($this->state(), 7, 'the hash', array(self::OLD => $old), self::NOW);

        $this->assertSame(array('stamp' => false, 'set' => array(), 'delete' => array()), $result);
        $this->assertSame(array(), $two_factor->lookups);
    }

    public function testNoCookieIsCheckedOrDeletedOverPlainHttp()
    {
        unset($_SERVER['HTTPS']);
        $a = str_repeat('aa', 32);
        $two_factor = $this->twoFactor(array($a => array(7, self::NOW + 100)));
        $cookies = array(TwoFactor::deviceCookieName(7) => $a, self::OLD => $a);

        $result = $two_factor->signInDevice($this->state('http://dm.test'), 7, 'the hash', $cookies, self::NOW);

        $this->assertSame(array('stamp' => false, 'set' => array(), 'delete' => array()), $result);
        $this->assertSame(array(), $two_factor->lookups);
    }

    public function testNoCookieIsCheckedWhenTwoFactorSignInIsOff()
    {
        $a = str_repeat('aa', 32);
        $two_factor = $this->twoFactor(array($a => array(7, self::NOW + 100)));
        $state = array('secret' => '') + $this->state();

        $result = $two_factor->signInDevice($state, 7, 'the hash', array(TwoFactor::deviceCookieName(7) => $a, self::OLD => $a), self::NOW);

        $this->assertSame(array('stamp' => false, 'set' => array(), 'delete' => array()), $result);
        $this->assertSame(array(), $two_factor->lookups);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheDemoChecksAndDeletesNoCookie()
    {
        define('DEMO_INSTALLATION', true);
        $_SERVER['HTTPS'] = 'on';
        $a = str_repeat('aa', 32);
        $two_factor = $this->twoFactor(array($a => array(7, self::NOW + 100)));
        $cookies = array(TwoFactor::deviceCookieName(7) => $a, self::OLD => $a);

        $result = $two_factor->signInDevice($this->state(), 7, 'the hash', $cookies, self::NOW);

        $this->assertSame(array('stamp' => false, 'set' => array(), 'delete' => array()), $result);
        $this->assertSame(array(), $two_factor->lookups);
    }

    public function testForgetAllDevicesClearsTheUsersOwnCookieAndTheOldOneOnlyIfItWasTheirs()
    {
        $old = str_repeat('aa', 32);
        $cookies = array(TwoFactor::deviceCookieName(7) => str_repeat('cc', 32), TwoFactor::deviceCookieName(8) => str_repeat('bb', 32), self::OLD => $old);

        $two_factor = $this->twoFactor(array($old => array(7, self::NOW + 100)), true, 2);
        $result = $two_factor->forgetDevicesWithCookies(7, 'the hash', 'the stamp', null, $cookies, self::NOW);
        $this->assertSame(array('removed' => 2, 'delete' => array(TwoFactor::deviceCookieName(7), self::OLD)), $result);
        // The old token is checked before its row is deleted
        $this->assertSame(array(array(7, $old)), $two_factor->lookups);
        $this->assertSame(array(7), $two_factor->forgets);

        // Another user's old cookie stays, and so does theirs
        $two_factor = $this->twoFactor(array($old => array(8, self::NOW + 100)), true, 2);
        $result = $two_factor->forgetDevicesWithCookies(7, 'the hash', 'the stamp', null, $cookies, self::NOW);
        $this->assertSame(array('removed' => 2, 'delete' => array(TwoFactor::deviceCookieName(7))), $result);
    }

    // Such as an SSO session whose settings changed since the sign-in
    public function testARefusedForgetAllDevicesClearsNoCookie()
    {
        $old = str_repeat('aa', 32);
        $two_factor = $this->twoFactor(array($old => array(7, self::NOW + 100)), true, false);

        $result = $two_factor->forgetDevicesWithCookies(7, 'the hash', 'the stamp', array(), array(self::OLD => $old), self::NOW);

        $this->assertFalse($result);
    }

    public function testForgetAllDevicesStillRunsWhenTheOldCookiesLookupFails()
    {
        $old = str_repeat('aa', 32);
        $two_factor = $this->twoFactor(array($old => new \PDOException('Deadlock')), true, 1);

        $result = $two_factor->forgetDevicesWithCookies(7, 'the hash', 'the stamp', null, array(self::OLD => $old), self::NOW);

        $this->assertSame(array('removed' => 1, 'delete' => array(TwoFactor::deviceCookieName(7))), $result);
        $this->assertSame(array(7), $two_factor->forgets);
    }

    // A page's source with every run of whitespace as one space, so a statement split over lines can be matched
    protected static function flat($source)
    {
        return preg_replace('/\s+/', ' ', $source);
    }

    // The pages use the helpers above, and only the sign-in and Forget All Devices touch the old name
    public function testThePagesUseEachUsersOwnCookie()
    {
        $code_step = file_get_contents(DIR_ROOT . '/two-factor.php');
        $this->assertStringContainsString("setcookie(DomainMOD\\TwoFactor::deviceCookieName(\$context['user_id']), \$token, array( 'expires' => \$now + DomainMOD\\TwoFactor::REMEMBER_DAYS * 86400, 'path' => DomainMOD\\TwoFactor::deviceCookiePath(), 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'));", self::flat($code_step));
        $this->assertStringNotContainsString('oldDeviceCookieName', $code_step);

        // The cookies set and deleted are exactly the ones the helpers name
        $sign_in = file_get_contents(DIR_ROOT . '/index.php');
        $this->assertStringContainsString("\$device = \$two_factor->signInDevice(\$two_factor_state, \$user_id, \$stored_hash, \$_COOKIE, \$now); \$device_stamp = \$device['stamp'];", self::flat($sign_in));
        $this->assertStringContainsString("foreach (\$device['delete'] as \$device_cookie) { setcookie(\$device_cookie, '', array('expires' => 1, 'path' => DomainMOD\\TwoFactor::deviceCookiePath(), 'secure' => true, 'httponly' => true, 'samesite' => 'Lax')); }", self::flat($sign_in));
        $this->assertStringContainsString("foreach (\$device['set'] as \$device_cookie => \$device_token) { setcookie(\$device_cookie, \$device_token[0], array('expires' => \$device_token[1], 'path' => DomainMOD\\TwoFactor::deviceCookiePath(), 'secure' => true, 'httponly' => true, 'samesite' => 'Lax')); }", self::flat($sign_in));

        $security = file_get_contents(DIR_ROOT . '/settings/security/index.php');
        $this->assertStringContainsString('$two_factor->forgetDevicesWithCookies($user_id, $session_hash, $state[\'stamp\'], $_SESSION, $_COOKIE, $now)', $security);
        $this->assertStringContainsString("foreach (\$forgotten['delete'] as \$device_cookie) { setcookie(\$device_cookie, '', array('expires' => 1, 'path' => DomainMOD\\TwoFactor::deviceCookiePath(), 'secure' => true, 'httponly' => true, 'samesite' => 'Lax')); }", self::flat($security));

        foreach (array('index.php' => $sign_in, 'two-factor.php' => $code_step, 'settings/security/index.php' => $security) as $page => $source) {
            // No page uses the old shared name directly, or calls forgetDevices() without the cookie check
            $this->assertStringNotContainsString('deviceCookieName()', $source, $page);
            $this->assertStringNotContainsString(self::OLD . "'", $source, $page);
            $this->assertStringNotContainsString('->forgetDevices(', $source, $page);
            $this->assertStringNotContainsString('->findDevice(', $source, $page);
            // Every device cookie is written with the install's path
            preg_match_all('/setcookie\(\$device_cookie|setcookie\(DomainMOD\\\\TwoFactor::deviceCookieName/', $source, $writes);
            preg_match_all("/'path' => DomainMOD\\\\TwoFactor::deviceCookiePath\(\)/", $source, $paths);
            $this->assertSame(count($writes[0]), count($paths[0]), $page);
        }
    }

} //@formatter:on
