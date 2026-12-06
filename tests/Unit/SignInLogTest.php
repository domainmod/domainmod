<?php
/**
 * /tests/Unit/SignInLogTest.php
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

use DomainMOD\SignInLog;
use PHPUnit\Framework\TestCase;

/*
 * The Sign-in Log's pure parts (see DomainMOD\SignInLog): the client's address with and without trusted proxies, the
 * cap classes, which rows fold, the session identity rule after a restore, the labels, and retention.
 */
class SignInLogTest extends TestCase
{
    public function testWithNoTrustedProxiesOnlyTheRemoteAddressCounts()
    {
        $server = array('REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7');
        $this->assertSame('203.0.113.9', SignInLog::clientIp($server, ''));
        $this->assertSame('', SignInLog::clientIp(array(), ''));
        $this->assertSame('', SignInLog::clientIp(array('REMOTE_ADDR' => 'not an address'), ''));
    }

    public function testTrustedProxiesAreWalkedFromTheRight()
    {
        // One proxy: the header's last entry is the visitor
        $this->assertSame('198.51.100.7', SignInLog::clientIp(array('REMOTE_ADDR' => '172.18.0.2',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7'), '172.18.0.2'));
        // Two proxies, one of them in a CIDR range
        $this->assertSame('198.51.100.7', SignInLog::clientIp(array('REMOTE_ADDR' => '172.18.0.2',
            'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.7, 10.1.2.3'), '172.18.0.2, 10.0.0.0/8'));
        // IPv6 and an IPv4 address mapped into IPv6
        $this->assertSame('2001:db8::5', SignInLog::clientIp(array('REMOTE_ADDR' => 'fd00::1',
            'HTTP_X_FORWARDED_FOR' => '2001:db8::5'), 'fd00::/8'));
        $this->assertSame('198.51.100.7', SignInLog::normalizeIp('::ffff:198.51.100.7'));
        // A range written as an IPv4-mapped IPv6 range is the IPv4 range it maps
        $this->assertSame(array(array(inet_pton('10.0.0.0'), 8)), SignInLog::parseRanges('::ffff:10.0.0.0/104'));
        $this->assertSame('198.51.100.7', SignInLog::clientIp(array('REMOTE_ADDR' => '10.1.2.3',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.7'), '::ffff:10.0.0.0/104'));
        $this->assertSame(array(), SignInLog::parseRanges('::ffff:10.0.0.0/95, ::ffff:10.0.0.0/129, 10.0.0.0/33'));
        // A header that can't be read keeps the last trusted hop's address
        $this->assertSame('172.18.0.2', SignInLog::clientIp(array('REMOTE_ADDR' => '172.18.0.2',
            'HTTP_X_FORWARDED_FOR' => 'garbage'), '172.18.0.2'));
        $this->assertSame('172.18.0.2', SignInLog::clientIp(array('REMOTE_ADDR' => '172.18.0.2',
            'HTTP_X_FORWARDED_FOR' => ''), '172.18.0.2'));
        // A header from an address that isn't trusted is ignored
        $this->assertSame('203.0.113.9', SignInLog::clientIp(array('REMOTE_ADDR' => '203.0.113.9',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.7'), '172.18.0.2'));
    }

    public function testCapClassesAndFolding()
    {
        $this->assertSame(SignInLog::CAP_UNKNOWN, SignInLog::capClass('failed', 'unknown_user', false));
        $this->assertSame(SignInLog::CAP_ACCOUNT, SignInLog::capClass('failed', 'wrong_password', true));
        $this->assertSame(SignInLog::CAP_RESET, SignInLog::capClass('reset', 'requested', true));
        $this->assertSame(SignInLog::CAP_NONE, SignInLog::capClass('reset', 'used', true));
        $this->assertSame(SignInLog::CAP_ABANDONED, SignInLog::capClass('failed', 'mfa_still_locked', true));
        foreach (array('mfa_wrong', 'mfa_locked', 'mfa_too_many') as $detail) {
            $this->assertSame(SignInLog::CAP_NONE, SignInLog::capClass('failed', $detail, true), $detail);
        }
        foreach (array('sign_in', 'sign_out', 'ended') as $event) {
            $this->assertSame(SignInLog::CAP_NONE, SignInLog::capClass($event, 'password', true), $event);
            $this->assertFalse(SignInLog::folds($event, 'password'), $event);
        }
        $this->assertTrue(SignInLog::folds('failed', 'wrong_password'));
        $this->assertTrue(SignInLog::folds('reset', 'requested'));
        $this->assertFalse(SignInLog::folds('reset', 'used'));
        // Each capped class has its own overflow row
        foreach (array(SignInLog::CAP_UNKNOWN, SignInLog::CAP_ACCOUNT, SignInLog::CAP_RESET, SignInLog::CAP_ABANDONED) as $class) {
            $this->assertTrue(SignInLog::isOverflow(SignInLog::OVERFLOW[$class][0], SignInLog::OVERFLOW[$class][1]));
        }
    }

    // A session's row keeps its user only when both generations are readable and equal
    public function testTheSessionIdentityRule()
    {
        $a = str_repeat('a', 32);
        $b = str_repeat('b', 32);
        $this->assertSame(array(7, 'greg', ''), SignInLog::sessionIdentity($a, 7, 'greg', $a));
        $this->assertSame(array(0, '', 'restored'), SignInLog::sessionIdentity($a, 7, 'greg', $b));
        $this->assertSame(array(0, '', 'unverified'), SignInLog::sessionIdentity('', 7, 'greg', $a));
        $this->assertSame(array(0, '', 'unverified'), SignInLog::sessionIdentity($a, 7, 'greg', ''));
        $this->assertSame(array(0, '', 'unverified'), SignInLog::sessionIdentity('', 7, 'greg', ''));
    }

    public function testNothingIsRecordedWithoutTheDemoSetting()
    {
        // DEMO_INSTALLATION isn't defined in the tests, so the log is off and record() writes nothing
        $this->assertFalse(defined('DEMO_INSTALLATION'));
        $this->assertTrue(SignInLog::isOff());
        $this->assertFalse(SignInLog::record('failed', 0, '', 'password', 'unknown_user'));
    }

    // An unreadable or unusable retention setting gives the caller's fallback, so the restore can ask for null
    public function testTheRetentionSettingsFallback()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->assertNull(SignInLog::retentionDays($pdo, null));
        $this->assertSame(SignInLog::DEFAULT_RETENTION_DAYS, SignInLog::retentionDays($pdo));
        $pdo->exec("CREATE TABLE settings (sign_in_log_days INTEGER)");
        $this->assertNull(SignInLog::retentionDays($pdo, null));
        foreach (array('NULL', '0') as $value) {
            $pdo->exec("DELETE FROM settings");
            $pdo->exec("INSERT INTO settings (sign_in_log_days) VALUES (" . $value . ")");
            $this->assertNull(SignInLog::retentionDays($pdo, null), $value);
            $this->assertSame(SignInLog::DEFAULT_RETENTION_DAYS, SignInLog::retentionDays($pdo), $value);
        }
        $pdo->exec("UPDATE settings SET sign_in_log_days = 365");
        $this->assertSame(365, SignInLog::retentionDays($pdo, null));
        // The daily prune's check inside each batch reads a stored 0 or NULL as the default too, so it doesn't stop
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/SignInLog.php');
        $this->assertStringContainsString('$setting_days = $setting === null || (int) $setting <= 0 ? self::DEFAULT_RETENTION_DAYS : (int) $setting;', $source);
        $this->assertStringContainsString('if ($setting === false || $setting_days !== $days) {', $source);
    }

    // Output compression reads as off only for the values PHP takes as off
    public function testCompressionOff()
    {
        foreach (array('0' => true, '' => true, 'Off' => true, '1' => false, '4096' => false, 'On' => false) as $value => $off) {
            $this->assertSame($off, \DomainMOD\System::compressionOff((string) $value), (string) $value);
        }
    }

    // Labels are looked up by event and detail together
    public function testLabels()
    {
        $this->assertSame('Password, No MFA', SignInLog::detailLabel('sign_in', 'password'));
        $this->assertSame('Password Changed', SignInLog::detailLabel('ended', 'password'));
        $this->assertSame('Password Reset Not Sent', SignInLog::eventLabel('reset', 'limited'));
        $this->assertSame('Password Reset Requested', SignInLog::eventLabel('reset', 'requested'));
        $this->assertSame('Sign-In Failed', SignInLog::eventLabel('failed', 'wrong_password'));
        $this->assertSame('Single Sign-On: no_provider', SignInLog::detailLabel('failed', 'sso_start_no_provider'));
        $this->assertSame('sso_unknown_code', SignInLog::detailLabel('failed', 'sso_unknown_code'));
        $this->assertSame('Single Sign-On', SignInLog::methodLabel('sso'));
        $this->assertSame('', SignInLog::methodLabel('other'));
    }

    public function testRetentionChoices()
    {
        $this->assertSame(array(30, 90, 180, 365), SignInLog::RETENTION_CHOICES);
        $this->assertSame(90, SignInLog::DEFAULT_RETENTION_DAYS);
        $this->assertSame('1 Year', SignInLog::retentionLabel(365));
        $this->assertSame('90 Days', SignInLog::retentionLabel(90));
    }

    // The demo's backup download blanks a row's address, name, and account
    public function testBlankRow()
    {
        $row = SignInLog::blankRow(array('id' => 3, 'ip' => '203.0.113.9', 'username' => 'greg', 'user_id' => 7, 'event' => 'failed'));
        $this->assertSame(array('id' => 3, 'ip' => '', 'username' => '', 'user_id' => 0, 'event' => 'failed'), $row);
    }

} //@formatter:on
