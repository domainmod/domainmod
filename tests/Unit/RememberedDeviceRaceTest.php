<?php
/**
 * /tests/Unit/RememberedDeviceRaceTest.php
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

use DomainMOD\RecoveryCode;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Time;
use DomainMOD\TwoFactor;
use PHPUnit\Framework\TestCase;

/*
 * A sign-in that skips the code with a remembered device, racing Forget All Devices in another session (small fixes
 * batch 4): index.php looked at the device before its transaction, and the transaction rechecked the stamp but not the
 * device, which Forget All Devices doesn't change, so a sign-in already past the first look could still finish without
 * a code. Now the transaction looks at the device again with a locking read once the user's row is locked, and Forget
 * All Devices locks the user's row before its delete, so the two take their locks in the same order.
 */
class RememberedDeviceRaceTest extends TestCase
{
    const NOW = 1700000000;
    const OWN = 'aa';
    const OLD = 'bb';

    private function twoFactor($pdo)
    {
        $two_factor = $this->getMockBuilder(TwoFactor::class)->disableOriginalConstructor()->onlyMethods(array('isAvailableNow'))->getMock();
        $two_factor->method('isAvailableNow')->willReturn(true);
        $two_factor->pdo = $pdo;
        $two_factor->time = new Time();
        $two_factor->recovery = new RecoveryCode();
        return $two_factor;
    }

    private function token($pair)
    {
        return str_repeat($pair, 32);
    }

    private function devicePdo($count)
    {
        return new RecordingPdo(array('FROM user_remembered_devices' => array(array(array('count' => $count)))));
    }

    public function testTheSecondLookIsALockingReadOfTheSameDevice()
    {
        $pdo = $this->devicePdo(1);
        $cookies = array(TwoFactor::deviceCookieName(7) => $this->token(self::OWN));
        $this->assertTrue($this->twoFactor($pdo)->deviceHolds(7, $cookies, 'the stamp', self::NOW));

        $reads = $pdo->statementsWith('FROM user_remembered_devices');
        $this->assertCount(1, $reads);
        $this->assertStringContainsString('LOCK IN SHARE MODE', $reads[0]['sql']);
        // The device's own row: its token, its user, the stamp the first look matched, and not expired
        foreach (array('token_hash = :token_hash', 'user_id = :user_id', 'stamp = :stamp', 'expires > :now') as $condition) {
            $this->assertStringContainsString($condition, $reads[0]['sql']);
        }
        $this->assertSame(array('token_hash' => hash('sha256', $this->token(self::OWN)), 'user_id' => 7, 'stamp' => 'the stamp',
            'now' => self::NOW), $reads[0]['params']);
    }

    // Forget All Devices removed it after the first look, so the code is asked for
    public function testADeviceForgottenSinceTheFirstLookDoesntHold()
    {
        $cookies = array(TwoFactor::deviceCookieName(7) => $this->token(self::OWN));
        $this->assertFalse($this->twoFactor($this->devicePdo(0))->deviceHolds(7, $cookies, 'the stamp', self::NOW));
    }

    // The same cookie signInDevice() looked at: the user's own when there is one (even beside the old shared one),
    // otherwise the old shared one, which the first look moved to the user's own name
    public function testItLooksAtTheCookieTheFirstLookUsed()
    {
        $both = array(TwoFactor::deviceCookieName(7) => $this->token(self::OWN), TwoFactor::oldDeviceCookieName() => $this->token(self::OLD));
        $pdo = $this->devicePdo(1);
        $this->twoFactor($pdo)->deviceHolds(7, $both, 'the stamp', self::NOW);
        $this->assertSame(hash('sha256', $this->token(self::OWN)), $pdo->statementsWith('FROM user_remembered_devices')[0]['params']['token_hash']);

        $old = array(TwoFactor::oldDeviceCookieName() => $this->token(self::OLD));
        $pdo = $this->devicePdo(1);
        $this->assertTrue($this->twoFactor($pdo)->deviceHolds(7, $old, 'the stamp', self::NOW));
        $this->assertSame(hash('sha256', $this->token(self::OLD)), $pdo->statementsWith('FROM user_remembered_devices')[0]['params']['token_hash']);

        // Another user's cookie is never read
        $other = array(TwoFactor::deviceCookieName(8) => $this->token(self::OWN));
        $pdo = $this->devicePdo(1);
        $this->assertFalse($this->twoFactor($pdo)->deviceHolds(7, $other, 'the stamp', self::NOW));
        $this->assertSame(array(), $pdo->log);
    }

    // A token that isn't one, or no stamp, never holds, without asking the database
    public function testAMalformedTokenOrNoStampNeverHolds()
    {
        foreach (array(array('x', 'the stamp'), array($this->token('AA'), 'the stamp'), array(array('a'), 'the stamp'),
                     array($this->token(self::OWN), ''), array($this->token(self::OWN), false)) as $case) {
            $pdo = $this->devicePdo(1);
            $this->assertFalse($this->twoFactor($pdo)->deviceHolds(7, array(TwoFactor::deviceCookieName(7) => $case[0]), $case[1], self::NOW));
            $this->assertSame(array(), $pdo->log);
        }
    }

    // A database error isn't taken as a match: it reaches the sign-in's transaction, which refuses the sign-in
    public function testADatabaseErrorIsThrown()
    {
        $pdo = new RecordingPdo(array('FROM user_remembered_devices' => new \PDOException('deadlock')));
        $this->expectException(\PDOException::class);
        $this->twoFactor($pdo)->deviceHolds(7, array(TwoFactor::deviceCookieName(7) => $this->token(self::OWN)), 'the stamp', self::NOW);
    }

    // Forget All Devices locks the user's row inside its transaction before it deletes anything
    public function testForgetAllDevicesLocksTheUsersRowFirst()
    {
        $pdo = new RecordingPdo(array('DELETE d' => array(array())));
        $this->twoFactor($pdo)->forgetDevices(7, 'the hash', 'the stamp');
        $sql = array_column($pdo->log, 'sql');
        $start = array_search('START TRANSACTION', $sql, true);
        $lock = $this->firstWith($sql, 'FOR UPDATE');
        $delete = $this->firstWith($sql, 'DELETE d');
        $this->assertNotFalse($start);
        $this->assertNotNull($lock);
        $this->assertGreaterThan($start, $lock);
        $this->assertLessThan($delete, $lock);
        $this->assertMatchesRegularExpression('/FROM users\s+WHERE id = :user_id\s+FOR UPDATE/', $sql[$lock]);
        $this->assertSame(array('user_id' => 7), $pdo->log[$lock]['params']);
    }

    private function firstWith(array $sql, $text)
    {
        foreach ($sql as $index => $statement) {
            if (strpos($statement, $text) !== false) return $index;
        }
        return null;
    }

    /*
     * index.php: the second look is inside the password write's transaction, after the user's row is locked and the
     * account is rechecked, and before anything is written, and a device that doesn't hold turns the sign-in into the
     * code step (nothing marks it finished) and deletes the user's own cookie
     */
    public function testTheSignInLooksAgainInsideItsTransaction()
    {
        $page = (string) file_get_contents(dirname(__DIR__, 2) . '/index.php');
        $transaction = substr($page, strpos($page, '$pdo->beginTransaction();'));
        $transaction = substr($transaction, 0, strpos($transaction, '$pdo->commit();'));
        $lock = strpos($transaction, 'DomainMOD\\Sso::lockForPassword($pdo, $user_id);');
        // (with the time the lock was granted, not the request's start, so a device that expired while the lock was awaited
        // doesn't count)
        $recheck = strpos($transaction, '$two_factor->deviceHolds($user_id, $_COOKIE, $device_stamp, time())');
        $stamp = strpos($transaction, '$refused = \'failed\';');
        $write = strpos($transaction, 'UPDATE users');
        $proven = strpos($transaction, "if (\$finished && array_key_exists('password_proven', \$locked_user))");
        foreach (array($lock, $recheck, $stamp, $write, $proven) as $position) $this->assertNotFalse($position);
        // And that helper does lock the user's row, so sign-in and Forget All Devices take their locks in the same order
        // (the user's row, then the devices) and can't deadlock
        $sso = (string) file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Sso.php');
        $helper = substr($sso, strpos($sso, 'public static function lockForPassword('));
        $helper = substr($helper, 0, strpos($helper, "\n    }\n"));
        $this->assertMatchesRegularExpression('/FROM users\s+WHERE id = :user_id\s+FOR UPDATE/', $helper);
        $this->assertLessThan($recheck, $lock);
        $this->assertLessThan($recheck, $stamp);
        $this->assertLessThan($write, $recheck);
        $this->assertLessThan($proven, $recheck);

        $block = substr($transaction, $recheck, strpos($transaction, 'if ($refused === \'\') {', $recheck) - $recheck);
        $this->assertStringContainsString('$device_stamp = false;', $block);
        $this->assertStringContainsString('$code_step = true;', $block);
        $this->assertStringContainsString('$finished = false;', $block);
        $this->assertStringContainsString('setcookie(DomainMOD\\TwoFactor::deviceCookieName($user_id), \'\', array(\'expires\' => 1,', $block);
        // Only a sign-in that's still going ahead and skipped the code is looked at again
        $this->assertStringContainsString("if (\$refused === '' && \$device_stamp !== false\n", substr($transaction, 0, $recheck + 200));
        // The code step that follows uses the account's stamp, which Forget All Devices doesn't change
        $this->assertStringContainsString("'password_hash' => \$save_hash, 'stamp' => (string) \$two_factor_state['stamp'],", $page);
    }
}
