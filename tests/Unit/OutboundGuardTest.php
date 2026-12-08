<?php
/**
 * /tests/Unit/OutboundGuardTest.php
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

use DomainMOD\OutboundDestination;
use DomainMOD\OutboundGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * OutboundGuard decides where every outbound request may go (a Data Warehouse server could point
 * at cloud metadata). These tests cover its address classes, hosts, rules, modes, ports, exceptions, blocked ranges,
 * and pins, with the resolver hook in place of DNS, so nothing touches the network.
 */
class OutboundGuardTest extends TestCase
{
    const ADMIN_RULES = array(OutboundGuard::ADMIN_DW, OutboundGuard::ADMIN_SMTP, OutboundGuard::ADMIN_SSO);

    protected function setUp(): void
    {
        OutboundGuard::reset();
        if (!defined('SOFTWARE_TITLE')) define('SOFTWARE_TITLE', 'DomainMOD');
    }

    protected function tearDown(): void
    {
        OutboundGuard::reset();
    }

    // Each host the tests resolve, as its A and AAAA answers, and every lookup asked, in order
    private $asked = array();

    private function resolver(array $hosts)
    {
        OutboundGuard::$test_resolve = function ($host, $type) use ($hosts) {
            $this->asked[] = $host . '|' . $type;
            $addresses = $hosts[$host] ?? array();
            return array_values(array_filter($addresses, function ($address) use ($type) {
                return (strpos($address, ':') !== false) === ($type === 'AAAA');
            }));
        };
    }

    // ===== Address classes =====

    public static function addresses()
    {
        return array(
            // never allowed, with the edges of each range
            array('0.0.0.0', 'never'), array('0.255.255.255', 'never'), array('1.0.0.0', 'public'),
            array('169.254.169.254', 'never'), array('169.254.0.0', 'never'), array('169.254.255.255', 'never'),
            array('169.253.255.255', 'public'), array('169.255.0.0', 'public'),
            array('192.0.0.0', 'never'), array('192.0.0.255', 'never'), array('192.0.1.0', 'public'),
            array('192.0.2.0', 'never'), array('192.0.2.255', 'never'), array('192.0.3.0', 'public'),
            array('192.88.99.0', 'never'), array('192.88.99.255', 'never'), array('192.88.98.255', 'public'),
            array('198.18.0.0', 'never'), array('198.19.255.255', 'never'), array('198.20.0.0', 'public'),
            array('198.51.100.1', 'never'), array('203.0.113.1', 'never'), array('203.0.114.0', 'public'),
            array('224.0.0.1', 'never'), array('255.255.255.255', 'never'), array('223.255.255.255', 'public'),
            array('100.100.100.200', 'never'), array('100.100.100.199', 'private'), array('100.100.100.201', 'private'),
            array('168.63.129.16', 'never'), array('168.63.129.15', 'public'), array('168.63.129.17', 'public'),
            array('::', 'never'), array('::127.0.0.1', 'never'), array('::2', 'never'),
            array('fe80::1', 'never'), array('FE80::1', 'never'), array('fec0::1', 'never'),
            array('2001::1', 'never'), array('2001:1ff:ffff::', 'never'), array('2001:200::1', 'public'),
            array('2001:db8::1', 'never'), array('2002::1', 'never'), array('100::1', 'never'),
            array('64:ff9b::1.2.3.4', 'never'), array('64:ff9b:1::1', 'never'), array('ff02::1', 'never'),
            array('3fff::1', 'never'), array('3fff:fff::1', 'never'), array('3fff:1000::1', 'public'),
            array('fd00:ec2::254', 'never'), array('fd00:ec2::23', 'never'), array('fd20:ce::254', 'never'),
            array('fd20:ce::253', 'private'), array('fd20:ce::255', 'private'),
            array('5f00::1', 'never'), array('100:0:0:1::1', 'never'), array('4000::1', 'never'),
            // private
            array('10.0.0.0', 'private'), array('10.255.255.255', 'private'), array('11.0.0.0', 'public'),
            array('172.16.0.0', 'private'), array('172.31.255.255', 'private'), array('172.32.0.0', 'public'),
            array('172.15.255.255', 'public'), array('192.168.0.1', 'private'), array('192.169.0.0', 'public'),
            array('100.64.0.0', 'private'), array('100.127.255.255', 'private'), array('100.128.0.0', 'public'),
            array('fc00::1', 'private'), array('fdff:ffff::1', 'private'),
            // loopback, and every spelling of it
            array('127.0.0.1', 'loopback'), array('127.255.255.255', 'loopback'), array('::1', 'loopback'),
            array('0:0:0:0:0:0:0:1', 'loopback'), array('::ffff:127.0.0.1', 'loopback'), array('::ffff:7f00:1', 'loopback'),
            array('::FFFF:7F00:1', 'loopback'),
            // public, and an IPv4-mapped public address
            array('8.8.8.8', 'public'), array('::ffff:8.8.8.8', 'public'), array('2606:4700::1', 'public'),
            array('2606:4700:0000:0000::0001', 'public'),
            // invalid
            array('', 'invalid'), array('not an address', 'invalid'), array('1.2.3', 'invalid'), array('fe80::1%eth0', 'invalid'));
    }

    #[DataProvider('addresses')]
    public function testEveryAddressHasItsClass($address, $class)
    {
        $this->assertSame($class, OutboundGuard::classify($address), $address);
        $this->assertSame($class === 'public', OutboundGuard::isPublicAddress($address), $address);
    }

    // The cloud metadata addresses inside the private ranges are refused by every rule, in both modes, even as an
    // exception's address
    public function testCloudMetadataIsNeverAllowed()
    {
        $exceptions = array('dw' => array('meta.test:2087'), 'smtp' => array('meta.test:25'), 'sso' => array('meta.test:443'));
        foreach (array('fd00:ec2::254', 'fd20:ce::254', '100.100.100.200', '168.63.129.16', '169.254.169.254') as $address) {
            $this->resolver(array('meta.test' => array($address)));
            foreach (array(null, 'block') as $mode) {
                OutboundGuard::configure($mode, $exceptions);
                $this->resolver(array('meta.test' => array($address)));
                foreach (array_merge(self::ADMIN_RULES, array(OutboundGuard::PUBLIC, OutboundGuard::FIXED, OutboundGuard::ADMIN_NOTIFY)) as $rule) {
                    $port = array(OutboundGuard::ADMIN_DW => 2087, OutboundGuard::ADMIN_SMTP => 25)[$rule] ?? 443;
                    $result = OutboundGuard::check('meta.test', $port, $rule);
                    $this->assertFalse($result->allowed, $address . ' ' . $rule . ' ' . $mode);
                    $this->assertSame('not_allowed', $result->reason, $address . ' ' . $rule);
                }
                // and as an IP literal, which ADMIN accepts
                $this->assertSame('not_allowed', OutboundGuard::check($address, 2087, OutboundGuard::ADMIN_DW)->reason);
            }
        }
    }

    // ===== Hosts =====

    public static function numericNames()
    {
        return array(array('2130706433'), array('0x7f.1'), array('127.1'), array('relay.0x7f'), array('example.123'),
            array('0x'), array('relay.0X7F'));
    }

    #[DataProvider('numericNames')]
    public function testANameEndingInANumberIsRefused($host)
    {
        $this->resolver(array());
        foreach (array(OutboundGuard::PUBLIC, OutboundGuard::ADMIN_DW, OutboundGuard::FIXED) as $rule) {
            $this->assertSame('bad_host', OutboundGuard::check($host, 2087, $rule)->reason, $host . ' ' . $rule);
        }
        $this->assertSame(array(), $this->asked);
    }

    public function testANameThatOnlyStartsWithHexIsAName()
    {
        $this->resolver(array('0xrelay.example' => array('8.8.8.8')));
        $this->assertTrue(OutboundGuard::check('0xrelay.example', 443, OutboundGuard::PUBLIC)->allowed);
    }

    public static function badHosts()
    {
        return array('@' => array('user@example.com'), 'slash' => array('example.com/x'), 'query' => array('example.com?x'),
            'hash' => array('example.com#x'), 'port' => array('example.com:80'), 'space' => array('exa mple.com'),
            'leading space' => array(' example.com'), 'trailing space' => array('example.com '), 'tab' => array("relay\tname.example"),
            'nul' => array("example.com\0"), 'newline' => array("example.com\n"), 'nbsp' => array("example.com\u{a0}"),
            'empty label' => array('example..com'), 'two dots' => array('example.com..'), 'only a dot' => array('.'),
            'hyphen start' => array('-example.com'), 'long label' => array(str_repeat('a', 64) . '.com'),
            'too long' => array(str_repeat('abcdefghi.', 26) . 'com'), 'zone' => array('fe80::1%eth0'),
            'unclosed bracket' => array('[2001:db8::1'), 'bracketed IPv4' => array('[8.8.8.8]'), 'empty' => array(''));
    }

    #[DataProvider('badHosts')]
    public function testHostsThatCantBeUsedAreRefusedBeforeAnyLookup($host)
    {
        $this->resolver(array());
        foreach (array(OutboundGuard::PUBLIC, OutboundGuard::ADMIN_DW) as $rule) {
            $this->assertSame('bad_host', OutboundGuard::check($host, 2087, $rule)->reason, $rule);
        }
        $this->assertSame(array(), $this->asked);
    }

    public function testIpLiteralsOnlyForAdminRules()
    {
        foreach (array(OutboundGuard::PUBLIC, OutboundGuard::FIXED) as $rule) {
            $this->assertSame('bad_host', OutboundGuard::check('8.8.8.8', 443, $rule)->reason);
            $this->assertSame('bad_host', OutboundGuard::check('[2606:4700::1]', 443, $rule)->reason);
        }

        $result = OutboundGuard::check('[2606:4700:0::0001]', 2087, OutboundGuard::ADMIN_DW);
        $this->assertTrue($result->allowed);
        $this->assertTrue($result->literal);
        $this->assertSame('2606:4700::1', $result->host);
        $this->assertSame('[2606:4700::1]', $result->urlHost());
        $this->assertSame(array(), $result->pinFor());

        // a bare IPv6 literal is one too, and a private one passes under 'allow'
        $this->assertTrue(OutboundGuard::check('2606:4700::1', 2087, OutboundGuard::ADMIN_DW)->allowed);
        $this->assertTrue(OutboundGuard::check('192.168.1.20', 2087, OutboundGuard::ADMIN_DW)->allowed);
    }

    public function testTrailingDotsAndUnderscores()
    {
        $this->resolver(array('relay.' => array('10.0.0.2'), 'mail_relay' => array('10.0.0.3'), 'example.com' => array('8.8.8.8')));

        // PUBLIC keeps Rdap::isHostname(): no trailing dot, no underscore
        $this->assertSame('bad_host', OutboundGuard::check('example.com.', 443, OutboundGuard::PUBLIC)->reason);
        $this->assertSame('bad_host', OutboundGuard::check('mail_relay', 443, OutboundGuard::PUBLIC)->reason);

        // ADMIN accepts both under 'allow', keeping the dot
        $relay = OutboundGuard::check('relay.', 587, OutboundGuard::ADMIN_SMTP);
        $this->assertTrue($relay->allowed);
        $this->assertSame('relay.', $relay->host);
        $this->assertSame(array('relay.:587:10.0.0.2', 'relay:587:10.0.0.2'), $relay->pinFor());
        $this->assertTrue(OutboundGuard::check('mail_relay', 25, OutboundGuard::ADMIN_SMTP)->allowed);

        // under 'block', an underscore only for an exception's exact host
        OutboundGuard::configure('block', array('smtp' => array('mail_relay:25')));
        $this->resolver(array('mail_relay' => array('10.0.0.3')));
        $this->assertTrue(OutboundGuard::check('mail_relay', 25, OutboundGuard::ADMIN_SMTP)->allowed);
        $this->assertSame('bad_host', OutboundGuard::check('mail_relay', 25, OutboundGuard::ADMIN_DW)->reason);
        $this->assertSame('bad_host', OutboundGuard::check('other_relay', 25, OutboundGuard::ADMIN_SMTP)->reason);
    }

    public function testInternationalisedNamesAreCheckedInTheirAsciiForm()
    {
        $this->resolver(array('xn--mnchen-3ya.de' => array('8.8.8.8')));
        $result = OutboundGuard::check('MÜNCHEN.de', 443, OutboundGuard::PUBLIC);
        $this->assertTrue($result->allowed);
        $this->assertSame('xn--mnchen-3ya.de', $result->host);
        $this->assertSame(array('xn--mnchen-3ya.de|A', 'xn--mnchen-3ya.de|AAAA'), $this->asked);
    }

    public function testEveryAddressOfANameHasToPass()
    {
        // a refused address wins over one in $blocked_ranges, whatever the resolver's order
        OutboundGuard::configure(null, null, array('93.184.216.0/24'));
        $this->resolver(array('one.test' => array('93.184.216.34', '10.0.0.1'), 'two.test' => array('10.0.0.1', '93.184.216.34')));
        $this->assertSame('not_allowed', OutboundGuard::check('one.test', 443, OutboundGuard::PUBLIC)->reason);
        $this->assertSame('not_allowed', OutboundGuard::check('two.test', 443, OutboundGuard::PUBLIC)->reason);
        OutboundGuard::configure();

        $this->resolver(array('mixed.test' => array('8.8.8.8', '10.0.0.1'), 'mixed6.test' => array('8.8.8.8', 'fe80::1'),
            'fine.test' => array('8.8.8.8', '2606:4700::1')));
        $this->assertSame('not_allowed', OutboundGuard::check('mixed.test', 443, OutboundGuard::PUBLIC)->reason);
        $this->assertSame('not_allowed', OutboundGuard::check('mixed6.test', 2087, OutboundGuard::ADMIN_DW)->reason);
        $fine = OutboundGuard::check('fine.test', 443, OutboundGuard::PUBLIC);
        $this->assertSame(array('8.8.8.8', '2606:4700::1'), $fine->addresses);
        $this->assertSame(array('fine.test:443:8.8.8.8,[2606:4700::1]'), $fine->pinFor());
    }

    // A resolver that answers with a public address first and a private one after: the guard resolves once, and its
    // pin holds the first answer
    public function testDnsRebindingCantSwapThePinnedAddress()
    {
        $answers = array('93.184.216.34', '10.0.0.1');
        OutboundGuard::$test_resolve = function ($host, $type) use (&$answers) {
            return $type === 'A' ? array(array_shift($answers)) : array();
        };
        $result = OutboundGuard::check('rebind.test', 443, OutboundGuard::PUBLIC);
        $this->assertTrue($result->allowed);
        $this->assertSame(array('rebind.test:443:93.184.216.34'), $result->pinFor());
        $this->assertTrue($result->holds('93.184.216.34'));
        $this->assertTrue($result->holds('::ffff:93.184.216.34'));
        $this->assertFalse($result->holds('10.0.0.1'));
        $this->assertSame(array('10.0.0.1'), $answers);
    }

    public function testNoDnsAndDeadlines()
    {
        $this->resolver(array());
        $this->assertSame('no_dns', OutboundGuard::check('nothing.test', 443, OutboundGuard::PUBLIC)->reason);

        // with less than 5 seconds left, no lookup starts
        $this->assertSame('timeout', OutboundGuard::check('nothing.test', 443, OutboundGuard::PUBLIC, 1000.0, function () { return 996.0; })->reason);
        $this->assertSame(array('nothing.test|A', 'nothing.test|AAAA'), $this->asked);

        // the IPv6 lookup doesn't start when the IPv4 one leaves less than 5 seconds, and a resolver that comes back after
        // the deadline is a timeout whatever it returned
        $now = 1000.0;
        $asked = array();
        OutboundGuard::$test_resolve = function ($host, $type) use (&$now, &$asked) {
            $asked[] = $type;
            $now += 8;
            return $type === 'A' ? array('8.8.8.8') : array();
        };
        $clock = function () use (&$now) { return $now; };
        $this->assertSame('timeout', OutboundGuard::check('slow.test', 443, OutboundGuard::PUBLIC, 1012.0, $clock)->reason);
        $this->assertSame(array('A'), $asked);

        $now = 1000.0;
        $asked = array();
        $this->assertSame('timeout', OutboundGuard::check('slow.test', 443, OutboundGuard::PUBLIC, 1014.0, $clock)->reason);
        $this->assertSame(array('A', 'AAAA'), $asked);
    }

    // ===== Rules, modes, ports, and exceptions =====

    public function testPrivateAndLoopbackFollowTheSetting()
    {
        $this->resolver(array('lan.test' => array('192.168.1.5'), 'local.test' => array('127.0.0.1'), 'pub.test' => array('8.8.8.8')));
        foreach (self::ADMIN_RULES as $rule) {
            $port = array(OutboundGuard::ADMIN_DW => 2087, OutboundGuard::ADMIN_SMTP => 587)[$rule] ?? 443;
            $this->assertTrue(OutboundGuard::check('lan.test', $port, $rule)->allowed, $rule);
            $this->assertTrue(OutboundGuard::check('local.test', $port, $rule)->allowed, $rule);
        }
        $this->assertSame('not_allowed', OutboundGuard::check('lan.test', 443, OutboundGuard::PUBLIC)->reason);
        $this->assertSame('not_allowed', OutboundGuard::check('lan.test', 443, OutboundGuard::FIXED)->reason);

        // a notification channel's box allows private addresses, never loopback, and only under 'allow'
        $this->assertTrue(OutboundGuard::check('192.168.1.20', 8080, OutboundGuard::ADMIN_NOTIFY)->allowed);
        $this->assertSame('not_allowed', OutboundGuard::check('local.test', 8080, OutboundGuard::ADMIN_NOTIFY)->reason);

        OutboundGuard::configure('block');
        $this->resolver(array('lan.test' => array('192.168.1.5'), 'local.test' => array('127.0.0.1'), 'pub.test' => array('8.8.8.8')));
        foreach (self::ADMIN_RULES as $rule) {
            $port = array(OutboundGuard::ADMIN_DW => 2087, OutboundGuard::ADMIN_SMTP => 587)[$rule] ?? 443;
            $this->assertSame('not_allowed', OutboundGuard::check('lan.test', $port, $rule)->reason, $rule);
            $this->assertSame('not_allowed', OutboundGuard::check('local.test', $port, $rule)->reason, $rule);
            $this->assertTrue(OutboundGuard::check('pub.test', $port, $rule)->allowed, $rule);
        }
        // the box doesn't count: the channel is checked as PUBLIC, which refuses an IP literal too
        $this->assertFalse(OutboundGuard::check('192.168.1.20', 8080, OutboundGuard::ADMIN_NOTIFY)->allowed);
    }

    public function testPortListsApplyOnlyWithPrivateHostsBlocked()
    {
        $this->resolver(array('pub.test' => array('8.8.8.8')));
        $this->assertTrue(OutboundGuard::check('pub.test', 8080, OutboundGuard::ADMIN_DW)->allowed);
        $this->assertTrue(OutboundGuard::check('pub.test', 8443, OutboundGuard::ADMIN_SSO)->allowed);
        foreach (array(0, 65536, -1, '2087.5', 'x', null) as $port) {
            $this->assertSame('bad_port', OutboundGuard::check('pub.test', $port, OutboundGuard::ADMIN_DW)->reason, (string) $port);
        }

        OutboundGuard::configure('block');
        $this->resolver(array('pub.test' => array('8.8.8.8')));
        $lists = array(OutboundGuard::ADMIN_DW => array(2087, 2086, 443), OutboundGuard::ADMIN_SMTP => array(25, 465, 587, 2525),
            OutboundGuard::ADMIN_SSO => array(443));
        foreach ($lists as $rule => $ports) {
            foreach ($ports as $port) $this->assertTrue(OutboundGuard::check('pub.test', $port, $rule)->allowed, $rule . $port);
            foreach (array(22, 80, 3306, 8443) as $port) {
                $this->assertSame('bad_port', OutboundGuard::check('pub.test', $port, $rule)->reason, $rule . $port);
            }
        }
        // the lookups' own rules have no list
        $this->assertTrue(OutboundGuard::check('pub.test', 43, OutboundGuard::PUBLIC)->allowed);
    }

    public function testEachFeaturesExceptionsAreItsOwn()
    {
        $pairs = array('dw' => 'internal.test:8443', 'smtp' => 'internal.test:8443', 'sso' => 'internal.test:8443');
        foreach (array('dw' => OutboundGuard::ADMIN_DW, 'smtp' => OutboundGuard::ADMIN_SMTP, 'sso' => OutboundGuard::ADMIN_SSO) as $key => $rule) {
            OutboundGuard::configure('block', array($key => array($pairs[$key])));
            $this->resolver(array('internal.test' => array('10.9.8.7')));
            foreach (self::ADMIN_RULES as $other) {
                $result = OutboundGuard::check('internal.test', 8443, $other);
                $this->assertSame($other === $rule, $result->allowed, $key . ' ' . $other);
                $this->assertSame($other === $rule, $result->exception, $key . ' ' . $other);
            }
            // only the exact pair: another port, or the name with a trailing dot, isn't covered
            $this->assertFalse(OutboundGuard::check('internal.test', 8444, $rule)->allowed);
            $this->assertFalse(OutboundGuard::check('internal.test.', 8443, $rule)->allowed);
        }
    }

    public function testATrailingDotMakesADifferentPair()
    {
        OutboundGuard::configure('block', array('smtp' => array('relay.:587')));
        $this->resolver(array('relay.' => array('10.0.0.2'), 'relay' => array('10.0.0.2')));
        $this->assertTrue(OutboundGuard::check('relay.', 587, OutboundGuard::ADMIN_SMTP)->allowed);
        $this->assertFalse(OutboundGuard::check('relay', 587, OutboundGuard::ADMIN_SMTP)->allowed);

        OutboundGuard::configure('block', array('smtp' => array('relay:587')));
        $this->resolver(array('relay.' => array('10.0.0.2'), 'relay' => array('10.0.0.2')));
        $this->assertFalse(OutboundGuard::check('relay.', 587, OutboundGuard::ADMIN_SMTP)->allowed);
        $this->assertTrue(OutboundGuard::check('relay', 587, OutboundGuard::ADMIN_SMTP)->allowed);
    }

    public function testExceptionsAreNormalisedAndCanBeIpLiterals()
    {
        OutboundGuard::configure('block', array('dw' => array('WHM.Internal:2087', '[::1]:2087', '10.0.0.5:2086')));
        $this->resolver(array('whm.internal' => array('10.0.0.4')));
        $this->assertTrue(OutboundGuard::check('whm.internal', 2087, OutboundGuard::ADMIN_DW)->allowed);
        $this->assertTrue(OutboundGuard::check('[0:0::1]', 2087, OutboundGuard::ADMIN_DW)->allowed);
        $this->assertTrue(OutboundGuard::check('10.0.0.5', 2086, OutboundGuard::ADMIN_DW)->allowed);
        $this->assertFalse(OutboundGuard::check('10.0.0.5', 2087, OutboundGuard::ADMIN_DW)->allowed);
    }

    public static function badExceptions()
    {
        return array('a string' => array('relay:587'), 'an unknown key' => array(array('mail' => array('relay:587'))),
            'not a list' => array(array('smtp' => 'relay:587')), 'no port' => array(array('smtp' => array('relay'))),
            'a port too high' => array(array('smtp' => array('relay:65536'))), 'a bad host' => array(array('smtp' => array('re lay:25'))),
            'a number key' => array(array(array('relay:25'))));
    }

    #[DataProvider('badExceptions')]
    public function testExceptionsInTheWrongShapeAreIgnoredAsAWhole($exceptions)
    {
        OutboundGuard::configure('block', $exceptions);
        $settings = OutboundGuard::settings();
        $this->assertFalse($settings['exceptions_valid']);
        $this->assertSame(array('dw' => array(), 'smtp' => array(), 'sso' => array(), 'publish' => array()), $settings['exceptions']);
        $this->resolver(array('relay' => array('10.0.0.2')));
        $this->assertFalse(OutboundGuard::check('relay', 587, OutboundGuard::ADMIN_SMTP)->allowed);
    }

    public static function modes()
    {
        return array('missing' => array(null, 'allow', true), 'empty' => array('', 'allow', true),
            'allow' => array('allow', 'allow', true), 'ALLOW, spaced' => array(' ALLOW ', 'allow', true),
            'block' => array('block', 'block', true), 'a typo' => array('blok', 'block', false),
            'a NUL byte' => array("\0", 'block', false), 'allow with a NUL byte' => array("allow\0", 'block', false),
            'a newline' => array("\n", 'block', false), 'allow, tabbed' => array("\tallow\t", 'allow', true),
            'a number' => array(1, 'block', false), 'false' => array(false, 'block', false), 'true' => array(true, 'block', false),
            'unrecognized' => array('unrecognized', 'block', false));
    }

    #[DataProvider('modes')]
    public function testAnUnrecognisedModeBlocks($value, $mode, $recognized)
    {
        OutboundGuard::configure($value);
        $this->assertSame($mode, OutboundGuard::settings()['mode']);
        $this->assertSame($recognized, OutboundGuard::settings()['mode_recognized']);
    }

    // ===== Blocked ranges =====

    public function testBlockedRangesRefuseEveryRuleInBothModes()
    {
        foreach (array(null, 'block') as $mode) {
            OutboundGuard::configure($mode, array('dw' => array('internal.test:2087')), array('203.0.113.0/24', '93.184.216.0/24', '2606:4700::/32', '10.9.0.0/16'));
            $this->resolver(array('pub.test' => array('93.184.216.34'), 'pub6.test' => array('2606:4700::5'), 'internal.test' => array('10.9.8.7')));
            foreach (array(OutboundGuard::PUBLIC, OutboundGuard::FIXED, OutboundGuard::ADMIN_SSO) as $rule) {
                $result = OutboundGuard::check('pub.test', 443, $rule);
                $this->assertSame('blocked', $result->reason, $rule);
                $this->assertTrue($result->local, $rule);
                $this->assertFalse($result->isServerProblem(), $rule);
                $this->assertSame('blocked', OutboundGuard::check('pub6.test', 443, $rule)->reason, $rule);
            }
            // an exception included
            $this->assertSame('blocked', OutboundGuard::check('internal.test', 2087, OutboundGuard::ADMIN_DW)->reason, (string) $mode);
        }
    }

    public function testAnIpv4MappedRangeCatchesTheIpv4Address()
    {
        OutboundGuard::configure(null, null, array('::ffff:93.184.216.0/120'));
        $this->assertSame(array(array(inet_pton('93.184.216.0'), 24)), OutboundGuard::settings()['ranges']);
        $this->resolver(array('pub.test' => array('93.184.216.34')));
        $this->assertSame('blocked', OutboundGuard::check('pub.test', 443, OutboundGuard::PUBLIC)->reason);
        $this->assertTrue(OutboundGuard::inBlockedRanges('::ffff:93.184.216.1'));
        $this->assertFalse(OutboundGuard::inBlockedRanges('93.184.217.1'));
    }

    public static function badRanges()
    {
        return array('a string' => array('203.0.113.0/24'), 'an empty string' => array(''), 'false' => array(false),
            'one bad entry' => array(array('203.0.113.0/24', 'nonsense')), 'a prefix too long' => array(array('203.0.113.0/33')),
            'a mapped range too short' => array(array('::ffff:0:0/95')), 'a number' => array(array(10)),
            'a zone' => array(array('fe80::%eth0/64')), 'a negative prefix' => array(array('10.0.0.0/-1')),
            'a NUL byte' => array(array("192.0.2.1\0junk/32")), 'a trailing NUL byte' => array(array("10.0.0.0/8\0")),
            'a space' => array(array('10.0.0.0 /8')));
    }

    // A list that can't be read fails every request DomainMOD makes itself, before anything is resolved, as a local cause
    #[DataProvider('badRanges')]
    public function testAnUnreadableBlockedRangesFailsEveryRequest($ranges)
    {
        OutboundGuard::configure(null, null, $ranges);
        $this->resolver(array('pub.test' => array('8.8.8.8')));
        $this->assertNotSame('', OutboundGuard::settings()['ranges_error']);
        $this->assertTrue(OutboundGuard::guardsFixed());
        foreach (array(OutboundGuard::PUBLIC, OutboundGuard::FIXED, OutboundGuard::ADMIN_DW, OutboundGuard::ADMIN_SMTP, OutboundGuard::ADMIN_SSO) as $rule) {
            $result = OutboundGuard::check('pub.test', 443, $rule);
            $this->assertSame('bad_config', $result->reason, $rule);
            $this->assertTrue($result->isServerProblem(), $rule);
        }
        $this->assertSame(array(), $this->asked);
    }

    public function testFixedHostsAreGuardedOnlyWhenBlockedOrWithRanges()
    {
        $this->assertFalse(OutboundGuard::guardsFixed());
        $this->assertTrue(OutboundGuard::guards(OutboundGuard::PUBLIC));
        $this->assertFalse(OutboundGuard::guards(OutboundGuard::FIXED));
        OutboundGuard::configure('block');
        $this->assertTrue(OutboundGuard::guards(OutboundGuard::FIXED));
        OutboundGuard::configure(null, null, array('93.184.216.0/24'));
        $this->assertTrue(OutboundGuard::guards(OutboundGuard::FIXED));

        // a fixed host under 'allow' is refused when it resolves into a blocked range
        $this->resolver(array('api.example.com' => array('93.184.216.7')));
        $this->assertSame('blocked', OutboundGuard::check('api.example.com', 443, OutboundGuard::FIXED)->reason);
    }

    // ===== URLs =====

    public function testTheHostIsReadFromTheUrlsOwnText()
    {
        $this->assertSame(array('https', 'example.com', 443, false), OutboundGuard::urlParts('https://example.com/path?q#f'));
        $this->assertSame(array('https', 'idp.example', 8443, true), OutboundGuard::urlParts('https://user:pw@idp.example:8443/x'));
        $this->assertSame(array('http', 'whm.example.', 2087, true), OutboundGuard::urlParts('http://whm.example.:2087/json-api'));
        $this->assertSame(array('https', '[2606:4700::1]', 443, false), OutboundGuard::urlParts('https://[2606:4700::1]/x'));
        // a control character anywhere gives no host, so nothing is resolved for a host parse_url() made up
        $this->assertSame('', OutboundGuard::urlParts("https://relay\tname.example/x")[1]);
        $this->assertSame('', OutboundGuard::urlParts("https://example.com/x\0y")[1]);
        $this->assertSame(-1, OutboundGuard::urlParts('https://example.com:/x')[2]);
        $this->assertNull(OutboundGuard::urlParts('not a url'));

        $destination = OutboundGuard::check('[2606:4700::1]', 2087, OutboundGuard::ADMIN_DW);
        $this->assertSame('https://u@[2606:4700::1]:2087/x', OutboundGuard::rebuildUrl('https://u@[2606:4700:0::1]:2087/x', $destination));
        $this->resolver(array('xn--mnchen-3ya.de' => array('8.8.8.8')));
        $destination = OutboundGuard::check('München.de', 443, OutboundGuard::ADMIN_SSO);
        $this->assertSame('https://xn--mnchen-3ya.de/.well-known/x', OutboundGuard::rebuildUrl('https://München.de/.well-known/x', $destination));
    }

    // ===== The save checks =====

    public function testPortsAreCheckedAsTyped()
    {
        $this->assertSame(2087, OutboundGuard::portFromText('2087'));
        foreach (array('2087.5', '587000', '-1', '0', '', ' 25', 'x', '65536', '1e3') as $text) {
            $this->assertNull(OutboundGuard::portFromText($text), $text);
        }
        $this->assertSame(25, OutboundGuard::portFromText('', true));
        $this->assertSame(25, OutboundGuard::portFromText('0', true));
        $this->assertNull(OutboundGuard::portFromText('587.5', true));
    }

    public function testSaveChecks()
    {
        $this->resolver(array('lan.test' => array('192.168.1.5'), 'meta.test' => array('169.254.169.254')));
        $refused = "This destination isn't allowed. Enter a different host name or IP address.";

        $this->assertSame($refused, OutboundGuard::saveCheck('meta.test', 2087, OutboundGuard::ADMIN_DW, 100)['host_error']);
        $this->assertSame($refused, OutboundGuard::saveCheck('169.254.169.254', 2087, OutboundGuard::ADMIN_DW, 100)['host_error']);
        $this->assertSame($refused, OutboundGuard::saveCheck('[fe80::1]', 2087, OutboundGuard::ADMIN_DW, 100)['host_error']);
        $this->assertSame('', OutboundGuard::saveCheck('lan.test', 2087, OutboundGuard::ADMIN_DW, 100)['host_error']);

        // a name that doesn't resolve is saved with a warning, in its ASCII form, held to the column's length
        $unresolved = OutboundGuard::saveCheck('Ünresolved.test', 2087, OutboundGuard::ADMIN_DW, 100);
        $this->assertSame('', $unresolved['host_error']);
        $this->assertSame('xn--nresolved-p9a.test', $unresolved['host']);
        $this->assertStringContainsString("couldn't look up this host name", $unresolved['warning']);
        $long = str_repeat('a', 60) . '.' . str_repeat('b', 40);
        $this->assertSame('Enter a host name of at most 100 characters.', OutboundGuard::saveCheck($long, 2087, OutboundGuard::ADMIN_DW, 100)['host_error']);

        // with 'block', a name that doesn't resolve gets the same error as a refused one, and ports are limited
        OutboundGuard::configure('block');
        $this->resolver(array('lan.test' => array('192.168.1.5')));
        $this->assertSame($refused, OutboundGuard::saveCheck('nothing.test', 2087, OutboundGuard::ADMIN_DW, 100)['host_error']);
        $this->assertSame($refused, OutboundGuard::saveCheck('lan.test', 2087, OutboundGuard::ADMIN_DW, 100)['host_error']);
        $this->assertSame('Use port 2087, 2086, or 443.', OutboundGuard::saveCheck('lan.test', 8080, OutboundGuard::ADMIN_DW, 100)['port_error']);
        $this->assertSame('Use port 25, 465, 587, or 2525.', OutboundGuard::saveCheck('lan.test', 8080, OutboundGuard::ADMIN_SMTP, 255)['port_error']);

        // an unreadable $blocked_ranges is a page error, not the field's
        OutboundGuard::configure(null, null, 'nonsense');
        $check = OutboundGuard::saveCheck('lan.test', 2087, OutboundGuard::ADMIN_DW, 100);
        $this->assertSame('', $check['host_error']);
        $this->assertStringContainsString('because of a problem on this server', $check['page_error']);
    }

    // A port the page has refused (null) checks the host alone, so a refused address still gets its error, with no port
    // error, and an operator's exception for that host is checked on its own port
    public function testTheHostIsCheckedWhenThePortIsNotValid()
    {
        $refused = "This destination isn't allowed. Enter a different host name or IP address.";
        $this->resolver(array('lan.test' => array('192.168.1.5'), 'relay.test' => array('10.0.0.2')));
        foreach (array(OutboundGuard::ADMIN_DW => 100, OutboundGuard::ADMIN_SMTP => 255) as $rule => $length) {
            $check = OutboundGuard::saveCheck('169.254.169.254', null, $rule, $length);
            $this->assertSame($refused, $check['host_error'], $rule);
            $this->assertSame('', $check['port_error'], $rule);
            $this->assertSame('', OutboundGuard::saveCheck('lan.test', null, $rule, $length)['host_error'], $rule);
        }

        OutboundGuard::configure('block', array('smtp' => array('relay.test:1025')));
        $this->resolver(array('lan.test' => array('192.168.1.5'), 'relay.test' => array('10.0.0.2')));
        $this->assertSame($refused, OutboundGuard::saveCheck('lan.test', null, OutboundGuard::ADMIN_DW, 100)['host_error']);
        $check = OutboundGuard::saveCheck('relay.test', null, OutboundGuard::ADMIN_SMTP, 255);
        $this->assertSame('', $check['host_error']);
        $this->assertSame('', $check['port_error']);
        // a valid port still gets the port rules, and a refused address beside a refused port gets both errors
        $this->assertSame('Use port 25, 465, 587, or 2525.', OutboundGuard::saveCheck('relay.test', 8025, OutboundGuard::ADMIN_SMTP, 255)['port_error']);
        $check = OutboundGuard::saveCheck('169.254.169.254', 8025, OutboundGuard::ADMIN_DW, 100);
        $this->assertSame('Use port 2087, 2086, or 443.', $check['port_error']);
        $this->assertSame($refused, $check['host_error']);
        $this->assertSame('', OutboundGuard::saveCheck('8.8.8.8', 8025, OutboundGuard::ADMIN_DW, 100)['host_error']);
        // an old-form SMTP entry that takes an invalid port field is checked on its host alone
        $this->assertSame(1025, OutboundGuard::hostOnlyPort('relay.test', OutboundGuard::ADMIN_SMTP));
        $this->assertSame(25, OutboundGuard::hostOnlyPort('other.test', OutboundGuard::ADMIN_SMTP));
    }

    // With 'block', the log records a name that doesn't resolve and a refused one as the same category
    public function testTheLogCantTellAnUnresolvedNameFromARefusedOne()
    {
        OutboundGuard::configure('block');
        $this->resolver(array('lan.test' => array('192.168.1.5')));
        $unresolved = OutboundGuard::check('nothing.test', 443, OutboundGuard::ADMIN_SSO);
        $refused = OutboundGuard::check('lan.test', 443, OutboundGuard::ADMIN_SSO);
        $this->assertSame(OutboundGuard::logReason($refused), OutboundGuard::logReason($unresolved));

        OutboundGuard::configure();
        $this->resolver(array());
        $this->assertSame('no_dns', OutboundGuard::logReason(OutboundGuard::check('nothing.test', 443, OutboundGuard::ADMIN_SSO)));
    }

    public function testAnOldLibcurlIsTooOld()
    {
        OutboundGuard::$test_curl_version = 0x073A00;
        $this->assertTrue(OutboundGuard::curlTooOld());
        OutboundGuard::$test_curl_version = 0x073B00;
        $this->assertFalse(OutboundGuard::curlTooOld());
    }

    public function testARefusalKeepsTheNormalisedHost()
    {
        $this->resolver(array());
        $refusal = OutboundGuard::check('MÜNCHEN.de', 443, OutboundGuard::ADMIN_DW);
        $this->assertInstanceOf(OutboundDestination::class, $refusal);
        $this->assertSame('no_dns', $refusal->reason);
        $this->assertSame('xn--mnchen-3ya.de', $refusal->host);
    }

} //@formatter:on
