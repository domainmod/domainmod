<?php
/**
 * /tests/Unit/SignInLimitTest.php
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
use DomainMOD\SignInLimit;
use PHPUnit\Framework\TestCase;

/*
 * Sign-in protection's pure parts (see DomainMOD\SignInLimit and DomainMOD\Login): the address key, the name's trailing
 * characters, counting and the lock, the backoff, the equal-time check's padding, and the equal time itself.
 */
class SignInLimitTest extends TestCase
{
    public function testTheAddressKey()
    {
        $this->assertSame('198.51.99.7', SignInLimit::addressValue('198.51.99.7'));
        // An IPv6 address is cut to its /64 network
        $this->assertSame(SignInLimit::addressValue('2606:4700:1::1'), SignInLimit::addressValue('2606:4700:1::ffff:2'));
        $this->assertNotSame(SignInLimit::addressValue('2606:4700:1::1'), SignInLimit::addressValue('2606:4700:2::1'));
        // No address limit for '' or a special-purpose address
        foreach (array('', 'nonsense', '10.0.0.5', '127.0.0.1', '169.254.1.1', '100.64.0.1', '192.0.2.1', '192.168.1.1',
                     '172.18.0.2', '2001:db8::1', 'ff02::1', '::1', 'fe80::1', 'fd00::1') as $ip) {
            $this->assertNull(SignInLimit::addressValue($ip), $ip);
        }
    }

    // Trailing plain, no-break, and zero-width spaces are cut, and nothing else
    public function testTheNameCut()
    {
        $this->assertSame('alice', SignInLimit::cutName('alice   '));
        $this->assertSame('alice', SignInLimit::cutName("alice\u{00A0}"));
        $this->assertSame('alice', SignInLimit::cutName("alice\u{200B} \u{00A0}"));
        $this->assertSame(' alice', SignInLimit::cutName(' alice'));
        $this->assertSame('Alice', SignInLimit::cutName('Alice'));
    }

    public function testKeysAreKeyedHashesOfKindAndValue()
    {
        $key = str_repeat('ab', 32);
        $this->assertSame(hash_hmac('sha256', 'name|x', $key), SignInLimit::hashFor('name', 'x', $key));
        $this->assertNotSame(SignInLimit::hashFor('name', 'x', $key), SignInLimit::hashFor('address', 'x', $key));
    }

    // Exactly one failure sets each lock, and the lock doubles for each earlier lock in the backoff, to its cap
    public function testCountingAndTheBackoff()
    {
        $now = 1000000;
        $row = array();
        for ($i = 1; $i < SignInLimit::NAME_LIMIT; $i++) {
            $row = SignInLimit::counted($row, $now + $i, SignInLimit::NAME_LIMIT, SignInLimit::NAME_MAX_LOCK, SignInLimit::WINDOW_SECONDS);
            $this->assertFalse($row['set_lock']);
        }
        $row = SignInLimit::counted($row, $now + 20, SignInLimit::NAME_LIMIT, SignInLimit::NAME_MAX_LOCK, SignInLimit::WINDOW_SECONDS);
        $this->assertTrue($row['set_lock']);
        $this->assertSame($now + 20 + SignInLimit::LOCK_SECONDS, $row['locked_until']);
        $this->assertSame(0, $row['failures']);

        // The next lock is twice as long, then the cap holds
        $lengths = array();
        for ($lock = 2; $lock <= 5; $lock++) {
            $start = $row['locked_until'] + 1;
            for ($i = 0; $i < SignInLimit::NAME_LIMIT; $i++) {
                $row = SignInLimit::counted($row, $start + $i, SignInLimit::NAME_LIMIT, SignInLimit::NAME_MAX_LOCK, SignInLimit::WINDOW_SECONDS);
            }
            $lengths[] = $row['locked_until'] - ($start + SignInLimit::NAME_LIMIT - 1);
        }
        $this->assertSame(array(1800, 3600, 3600, 3600), $lengths);

        // lock_count stops at its cap, and is forgotten once the last lock is more than a day old
        $row['lock_count'] = SignInLimit::MAX_LOCK_COUNT;
        $later = SignInLimit::counted($row, $row['last_lock'] + 10, 1, SignInLimit::ADDRESS_MAX_LOCK, SignInLimit::WINDOW_SECONDS);
        $this->assertSame(SignInLimit::MAX_LOCK_COUNT, $later['lock_count']);
        $forgotten = SignInLimit::counted($row, $row['last_lock'] + SignInLimit::BACKOFF_SECONDS + 1, 100, SignInLimit::NAME_MAX_LOCK, SignInLimit::WINDOW_SECONDS);
        $this->assertSame(0, $forgotten['lock_count']);
        // A new window once the old one has passed
        $this->assertSame(1, $forgotten['failures']);
    }

    // The wait shown is the longer lock's whether or not a pair row applies, so a paired account doesn't stand out
    public function testTheWaitIsTheLongerLock()
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/SignInLimit.php');
        $this->assertStringContainsString('$minutes = max(1, (int) ceil((max($name_until, $address_until) - $now) / 60));', $source);
    }

    // A counter's row is made or taken with an exclusive lock, never INSERT IGNORE's shared one, so two requests for one
    // row wait for each other instead of deadlocking
    public function testCountersNeverTakeASharedLockFirst()
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/SignInLimit.php');
        $this->assertStringNotContainsString('INSERT IGNORE', $source);
        $this->assertSame(2, substr_count($source, 'ON DUPLICATE KEY UPDATE key_hash = key_hash'));
    }

    // Each dummy hash is a bcrypt hash of its stated cost, and the padding adds up to one check at the equal-time cost
    public function testTheEqualTimeHashesAndPadding()
    {
        foreach (Login::dummyHashes() as $cost => $hash) {
            $this->assertSame($cost, Login::hashCost($hash));
        }
        $this->assertSame(range(4, 14), array_keys(Login::dummyHashes()));
        $this->assertSame(14, Login::EQUAL_TIME_MAX_COST);
        // Cost 8 padded to 11: checks at 8, 9, and 10 (2^8 + 2^8 + 2^9 + 2^10 = 2^11)
        $this->assertSame(array(8, 9, 10), Login::padCheck('x', 8, 11));
        $this->assertSame(array(), Login::padCheck('x', 11, 11));
        $this->assertSame(array(), Login::padCheck('x', 15, 14));
        // An older, non-bcrypt hash gets one check at the equal-time cost
        $this->assertSame(array(9), Login::padCheck('x', 0, 9));
    }

    /*
     * The timing check: a wrong password for an account whose hash has a lower cost, padded, takes as long as a check
     * against the equal-time dummy (an unknown name), within 10% by the median of several runs
     */
    public function testAPaddedWrongPasswordTakesAsLongAsAnUnknownName()
    {
        $equal = 9;
        $stored = password_hash('right', PASSWORD_BCRYPT, array('cost' => 7));
        $wrong = function () use ($stored, $equal) {
            password_verify('wrong', $stored);
            Login::padCheck('wrong', Login::hashCost($stored), $equal);
        };
        $unknown = function () use ($equal) {
            Login::dummyCheck('wrong', $equal);
        };
        $median = function (callable $run) {
            $times = array();
            for ($i = 0; $i < 9; $i++) {
                $start = hrtime(true);
                $run();
                $times[] = hrtime(true) - $start;
            }
            sort($times);
            return $times[4];
        };
        $median($wrong);
        $median($unknown);
        $wrong_time = $median($wrong);
        $unknown_time = $median($unknown);
        $this->assertLessThan(0.10, abs($wrong_time - $unknown_time) / $unknown_time,
            sprintf('padded %d ns against unknown %d ns', $wrong_time, $unknown_time));
    }

} //@formatter:on
