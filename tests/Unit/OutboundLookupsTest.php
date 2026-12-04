<?php
/**
 * /tests/Unit/OutboundLookupsTest.php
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

use DomainMOD\Database;
use DomainMOD\OutboundGuard;
use DomainMOD\Rdap;
use DomainMOD\RdapAssets;
use DomainMOD\Sanitize;
use DomainMOD\SslFind;
use DomainMOD\SslRefresh;
use DomainMOD\SslRefreshSchedule;
use DomainMOD\SslLookup;
use DomainMOD\SslQueue;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\WatchCheck;
use DomainMOD\Whois;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The lookups through OutboundGuard: a refusal whose cause is on this server (an address in $blocked_ranges, a
 * $blocked_ranges value that can't be read, an older libcurl) is never the domain's or the registry's failure. IANA's
 * downloads write no failure marker for it, the Watch List holds the entry with its failure count and any pending
 * confirmation kept, and a registrar referral refused this way isn't remembered as a failed registrar. A destination the
 * address classes refuse is still a failure. Played through Rdap::$test_fetch and the guard's resolver hook, with no
 * network.
 */
#[RunTestsInSeparateProcesses]
class OutboundLookupsTest extends TestCase
{
    const BOOTSTRAP = '{"services":[[["com"],["https://rdap.registry.example/"]]]}';
    // 2027-03-10 09:00:00 UTC
    const T = 1804669200;

    protected function setUp(): void
    {
        define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-outbound-lookups-' . getmypid());
        define('DEBUG_MODE', 1);
        define('SOFTWARE_TITLE', 'DomainMOD');
        @mkdir(DIR_TEMP);
        $this->clean();
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, Instance::withoutConstructor(Database::class, array('cnxx' => new RecordingPdo())));
        OutboundGuard::reset();
        Rdap::newAttempt();
    }

    protected function tearDown(): void
    {
        Rdap::$test_fetch = null;
        Whois::$test_resolve = null;
        SslLookup::$test_resolve = null;
        SslLookup::$test_fetch = null;
        OutboundGuard::reset();
        $this->clean();
        @rmdir(DIR_TEMP);
    }

    private function clean()
    {
        foreach (array('rdap-dns.json', 'rdap-dns.failed', 'whois-servers.json', 'whois-servers.failed') as $file) {
            @unlink(DIR_TEMP . '/' . $file);
        }
    }

    // Every host resolves to a public address, apart from the ones given
    private function resolve(array $hosts = array())
    {
        OutboundGuard::$test_resolve = function ($host, $type) use ($hosts) {
            $addresses = $hosts[$host] ?? array('93.184.216.34');
            return array_values(array_filter($addresses, function ($address) use ($type) {
                return (strpos($address, ':') !== false) === ($type === 'AAAA');
            }));
        };
    }

    private function play(array $extra = array())
    {
        Rdap::$test_fetch = function ($url) use ($extra) {
            if (isset($extra[$url])) return $extra[$url];
            if ($url === 'https://data.iana.org/rdap/dns.json') return array(200, self::BOOTSTRAP);
            if (strpos($url, 'https://www.iana.org/domains/root/db/') === 0) return array(200, '<div>WHOIS Server</div> <div>whois.nic.zz</div>');
            if ($url === 'https://rdap.registry.example/domain/example.com') {
                return array(200, json_encode(array('objectClassName' => 'domain', 'ldhName' => 'example.com', 'status' => array('active'))));
            }
            return array(500, '');
        };
    }

    // ===== RDAP and WHOIS =====

    public function testABootstrapDownloadInBlockedRangesIsALocalRefusalWithNoFailureMarker()
    {
        OutboundGuard::configure(null, null, array('203.0.112.0/24'));
        $this->resolve(array('data.iana.org' => array('203.0.112.10')));
        $this->play();
        $rdap = new Rdap();

        $result = $rdap->lookup('example.com', microtime(true) + 30);
        $this->assertSame('error', $result['status']);
        $this->assertSame('blocked', $rdap->local_refusal);
        $this->assertFalse($rdap->deadline_stopped);
        $this->assertFalse($rdap->domain_request_sent);
        $this->assertTrue(Rdap::bootstrapLocalRefusal());
        $this->assertTrue(Rdap::downloadLocalRefusal());
        $this->assertFalse(Rdap::downloadCutOff());
        $this->assertFalse(Rdap::bootstrapCutOff());
        $this->assertFileDoesNotExist(DIR_TEMP . '/rdap-dns.failed');

        // the attempt's later calls still see it, and the next attempt tries again
        $this->assertSame('', $rdap->serverFor('example.com', microtime(true) + 30));
        $this->assertFalse($rdap->hasBootstrap(microtime(true) + 30));
        Rdap::newAttempt();
        $this->assertFalse(Rdap::downloadLocalRefusal());
    }

    public function testAnExpiredCopyStillServesAnAttemptWhoseDownloadWasRefused()
    {
        file_put_contents(DIR_TEMP . '/rdap-dns.json', '{"services":[[["com"],["https://rdap.registry.example/"]]]}');
        touch(DIR_TEMP . '/rdap-dns.json', time() - 8 * 86400);
        OutboundGuard::configure(null, null, array('203.0.112.0/24'));
        $this->resolve(array('data.iana.org' => array('203.0.112.10')));
        $this->play();
        $rdap = new Rdap();

        // the copy names .com, so the lookup goes on with it
        $this->assertSame('ok', $rdap->lookup('example.com', microtime(true) + 30)['status']);
        $this->assertSame('', $rdap->local_refusal);
        $this->assertTrue(Rdap::downloadLocalRefusal());
        $this->assertFalse(Rdap::bootstrapLocalRefusal());
        $this->assertFileDoesNotExist(DIR_TEMP . '/rdap-dns.failed');

        // a TLD it doesn't name is never taken as one without RDAP
        $result = $rdap->lookup('example.net', microtime(true) + 30);
        $this->assertSame('error', $result['status']);
        $this->assertSame('blocked', $rdap->local_refusal);
        $this->assertFalse($rdap->deadline_stopped);
    }

    public function testAnUnreadableBlockedRangesRefusesTheRegistryLocally()
    {
        $this->play();
        $rdap = new Rdap();
        $this->resolve();
        $this->assertTrue($rdap->hasBootstrap(microtime(true) + 30));

        OutboundGuard::configure(null, null, 'nonsense');
        $result = $rdap->lookup('example.com', microtime(true) + 30);
        $this->assertSame('error', $result['status']);
        $this->assertSame('bad_config', $rdap->local_refusal);
        $this->assertFalse($rdap->domain_request_sent);
    }

    // A registry the address classes refuse is a failure, never a local refusal
    public function testARefusedRegistryAddressIsAFailure()
    {
        $this->resolve(array('rdap.registry.example' => array('10.0.0.5')));
        $this->play();
        $rdap = new Rdap();
        $result = $rdap->lookup('example.com', microtime(true) + 30);
        $this->assertSame('error', $result['status']);
        $this->assertSame('', $rdap->local_refusal);
        $this->assertFalse($rdap->domain_request_sent);
    }

    // A local refusal on the registrar referral changes the outcome only when the registrar's codes were needed, and the
    // registrar isn't remembered as failing
    public function testALocallyRefusedReferral()
    {
        OutboundGuard::configure(null, null, array('203.0.112.0/24'));
        $this->resolve(array('rdap.registrar.example' => array('203.0.112.20')));
        $record = function ($statuses) {
            return array(200, json_encode(array('objectClassName' => 'domain', 'ldhName' => 'example.com', 'status' => $statuses,
                'links' => array(array('rel' => 'related', 'href' => 'https://rdap.registrar.example/domain/example.com',
                    'type' => 'application/rdap+json')))));
        };

        // the registry's read was 'none', so the referral was needed: the entry is held, as a local refusal
        $this->play(array('https://rdap.registry.example/domain/example.com' => $record(array())));
        $rdap = new Rdap();
        $result = $rdap->lookup('example.com', microtime(true) + 30);
        $this->assertSame('ok', $result['status']);
        $this->assertSame('incomplete', $result['status_read']);
        $this->assertSame('blocked', $rdap->local_refusal);
        $failed = (new \ReflectionProperty(Rdap::class, 'failed_registrar_hosts'))->getValue();
        $this->assertArrayNotHasKey('rdap.registrar.example', $failed);

        // followed only for the expiry date: the registry's answer stands
        Rdap::newAttempt();
        $this->play(array('https://rdap.registry.example/domain/example.com' => $record(array('active'))));
        $result = $rdap->lookup('example.com', microtime(true) + 30);
        $this->assertSame('found', $result['status_read']);
        $this->assertSame('', $rdap->local_refusal);
    }

    public function testRdapStopsForATimeoutRefusal()
    {
        $this->play();
        $now = microtime(true);
        OutboundGuard::$test_resolve = function ($host, $type) {
            usleep(1200000);
            return $type === 'A' ? array('93.184.216.34') : array();
        };
        $rdap = new Rdap();
        // 6 seconds: the IPv4 lookup starts, and the IPv6 one doesn't, so the bootstrap download is cut off
        $rdap->lookup('example.com', $now + 6);
        $this->assertTrue($rdap->deadline_stopped);
        $this->assertSame('', $rdap->local_refusal);
        $this->assertFileDoesNotExist(DIR_TEMP . '/rdap-dns.failed');
    }

    public function testALocallyRefusedWhoisDiscoveryWritesNoMarker()
    {
        OutboundGuard::configure(null, null, array('203.0.112.0/24'));
        $this->resolve(array('www.iana.org' => array('203.0.112.30')));
        $this->play();
        $whois = new Whois();
        $this->assertSame(array(false, ''), $whois->serverFor('example.zz', microtime(true) + 30));
        $this->assertSame('blocked', $whois->local_refusal);
        $this->assertFalse($whois->discovery_cut_off);
        $this->assertFileDoesNotExist(DIR_TEMP . '/whois-servers.failed');
    }

    public function testWhoisRefusals()
    {
        $this->play();
        file_put_contents(DIR_TEMP . '/whois-servers.json', json_encode(array('zz' => array('server' => 'whois.nic.zz', 'time' => time()))));

        // a timeout refusal is a deadline stop, never a connection failure
        $now = microtime(true);
        OutboundGuard::$test_resolve = function ($host, $type) {
            usleep(1200000);
            return $type === 'A' ? array('93.184.216.34') : array();
        };
        $whois = new Whois();
        $result = $whois->lookup('example.zz', $now + 6);
        $this->assertTrue($whois->deadline_stopped);
        $this->assertFalse($result['connection_failed']);
        $this->assertFalse($whois->domain_request_sent);

        // a WHOIS server in $blocked_ranges is a local refusal, with nothing sent
        OutboundGuard::configure(null, null, array('203.0.112.0/24'));
        $this->resolve(array('whois.nic.zz' => array('203.0.112.43')));
        $result = $whois->lookup('example.zz', microtime(true) + 30);
        $this->assertSame('blocked', $whois->local_refusal);
        $this->assertFalse($result['connection_failed']);
        $this->assertFalse($whois->domain_request_sent);

        // a private one is the failure it was before
        OutboundGuard::configure();
        $this->resolve(array('whois.nic.zz' => array('10.0.0.43')));
        $result = $whois->lookup('example.zz', microtime(true) + 30);
        $this->assertSame('', $whois->local_refusal);
        $this->assertTrue($result['connection_failed']);
    }

    // ===== The Watch List =====

    private function watch()
    {
        $check = new WatchCheck(new RecordingPdo());
        $assets = (new \ReflectionClass(RdapAssets::class))->newInstanceWithoutConstructor();
        $assets->sanitize = new Sanitize();
        $check->assets = $assets;
        return $check;
    }

    private function row(array $values = array())
    {
        return $values + array('id' => 7, 'domain' => 'example.com', 'tld' => 'com', 'reason' => 'watch', 'notes' => '',
            'archived' => 0, 'last_status_read' => 'complete', 'has_baseline' => 1, 'moved_domain_id' => 0, 'stage' => 'registered',
            'pending_stage' => '', 'pending_source' => '', 'pending_since' => '1970-01-01 00:00:00', 'revision' => 1,
            'statuses' => '', 'expiry_date' => '2028-01-01', 'registration_date' => '1970-01-01', 'deletion_date' => '1970-01-01',
            'expiry_source' => 'registry', 'grace_base_expiry' => '1970-01-01', 'grace_base_source' => '', 'grace_open' => 0,
            'registrar_name' => '', 'registrar_iana_id' => '', 'registrar_url' => '', 'stage_since' => '1970-01-01 00:00:00',
            'stage_last_seen' => '1970-01-01 00:00:00', 'prev_check' => '1970-01-01 00:00:00', 'drop_from' => '1970-01-01',
            'drop_to' => '1970-01-01', 'drop_basis' => '', 'last_attempt' => '1970-01-01 00:00:00',
            'last_success' => '1970-01-01 00:00:00', 'next_due' => '1970-01-01 00:00:00', 'hold_until' => '1970-01-01 00:00:00',
            'failures' => 2, 'last_source' => '', 'last_result' => '');
    }

    // A local refusal holds the entry (as a rate limit does), before a pending confirmation, with its failure count,
    // status read, and pending change left as they are
    public function testALocalRefusalIsHeldNotCountedAsAFailure()
    {
        $pending = $this->row(array('pending_stage' => 'not_registered', 'pending_source' => 'rdap', 'pending_since' => '2027-03-10 08:00:00'));
        $answer = array('kind' => 'local', 'source' => 'rdap', 'result' => 'local', 'local_reason' => 'old_curl',
            'request_sent' => false, 'started' => self::T);
        foreach (array($this->row(), $pending) as $row) {
            $decision = $this->watch()->decide($row, $answer, self::T);
            $this->assertSame('local', $decision['outcome']);
            $this->assertSame(gmdate('Y-m-d H:i:s', self::T + WatchCheck::HOLD), $decision['update']['hold_until']);
            foreach (array('failures', 'last_status_read', 'pending_stage', 'pending_source', 'pending_since', 'next_due') as $column) {
                $this->assertArrayNotHasKey($column, $decision['update'], $column);
            }
        }

        $this->assertSame(array('danger', "DomainMOD couldn't complete the lookup because of a problem on this server. Turn on Debugging Mode in Administration -> System Settings to record the reason in the Debug Log."),
            WatchCheck::outcomeMessage('local', $answer));
        $this->assertSame(array('danger', "The registry's server, or IANA's, is at an address this server isn't allowed to reach."),
            WatchCheck::outcomeMessage('local', array('local_reason' => 'blocked') + $answer));
    }

    // A local refusal before anything was sent gives the server's per-run share back, and pauses no server
    public function testAWatchListLookupRefusedLocallyKeepsTheServersShare()
    {
        $this->play();
        OutboundGuard::configure(null, null, array('203.0.112.0/24'));
        $this->resolve(array('rdap.registry.example' => array('203.0.112.50')));
        $state = array('servers' => array(), 'failed' => array());
        $answer = $this->watch()->lookup($this->row(), microtime(true) + 60, $state);
        $this->assertSame('local', $answer['kind']);
        $this->assertSame('blocked', $answer['local_reason']);
        $this->assertSame(array('rdap:rdap.registry.example' => 0), $state['servers']);
        $this->assertSame(array(), $state['failed']);

        // a bootstrap download refused locally is held too, never "no bootstrap"
        Rdap::newAttempt();
        (new \ReflectionProperty(Rdap::class, 'bootstrap'))->setValue(null, null); // the map the first lookup kept
        $this->resolve(array('data.iana.org' => array('203.0.112.10')));
        $this->clean();
        $state = array('servers' => array(), 'failed' => array());
        $answer = $this->watch()->lookup($this->row(), microtime(true) + 60, $state);
        $this->assertSame('local', $answer['kind']);
        $this->assertFileDoesNotExist(DIR_TEMP . '/rdap-dns.failed');

        // while a refused registry address is still a failure
        Rdap::newAttempt();
        OutboundGuard::configure();
        $this->resolve(array('rdap.registry.example' => array('10.0.0.5')));
        $state = array('servers' => array(), 'failed' => array());
        $answer = $this->watch()->lookup($this->row(), microtime(true) + 60, $state);
        $this->assertSame('failure', $answer['kind']);
    }

    // ===== SSL lookups =====

    public function testSslLookupResultCodes()
    {
        $lookup = new SslLookup();
        SslLookup::$test_resolve = function ($host) {
            return array('private.example' => array('10.0.0.1'), 'public.example' => array('93.184.216.34'),
                'v6.example' => array('2001:db8::1'))[$host] ?? array();
        };
        $deadline = microtime(true) + 30;
        $this->assertSame(array('not_public', ''), $lookup->resolve('private.example', $deadline));
        $this->assertSame(array('not_public', ''), $lookup->resolve('v6.example', $deadline));
        $this->assertSame(array('no_dns', ''), $lookup->resolve('nothing.example', $deadline));
        $this->assertSame(array('ok', '93.184.216.34'), $lookup->resolve('public.example', $deadline));

        OutboundGuard::configure(null, null, array('93.184.216.0/24'));
        $this->assertSame(array('blocked', ''), $lookup->resolve('public.example', $deadline));
        OutboundGuard::configure(null, null, 'nonsense');
        $this->assertSame(array('guard_error', ''), $lookup->resolve('public.example', $deadline));

        // retried with its message, but never counted against the row's attempts
        $this->assertSame(array('processing' => 0, 'message' => 'guard_error'), SslQueue::afterResult((object) array('attempts' => 2), 'guard_error'));

        $this->assertContains('guard_error', SslLookup::$retry_codes);
        $this->assertContains('guard_error', SslQueue::$retry_codes);
        $this->assertContains('blocked', SslQueue::$failure_codes);
        $queue = (new \ReflectionClass(SslQueue::class))->newInstanceWithoutConstructor();
        $this->assertSame("This hostname resolves to an address this server isn't allowed to reach, so it can't be checked.", $queue->getMessage('blocked'));
        $this->assertSame("This server couldn't make the lookup. See System Information, or PHP's error log, for the reason.", $queue->getMessage('guard_error'));
        $this->assertNotSame($queue->getMessage('local_error'), $queue->getMessage('guard_error'));
        // a Pending row put back by one says why
        $pending = (object) array('finished' => 0, 'processing' => 0, 'wait_for_domain' => 0, 'attempts' => 0, 'message' => 'guard_error');
        $this->assertSame(array('pending', 'Pending', '', $queue->getMessage('guard_error')), $queue->statusParts($pending));
    }

    // A bare name with no DNS whose www. name is blocked shows the blocked message, while a bare name that timed out keeps
    // its retryable timeout
    public function testTheWwwNamesBlockedResult()
    {
        /** @var array<string, string> $results */
        $results = array();
        SslLookup::$test_fetch = function ($host) use (&$results) {
            // a reset handshake is a quick timeout, after which the www. name is still tried
            return array($results[$host], array('host' => $host, 'reset' => $results[$host] === 'timeout'));
        };
        $lookup = new SslLookup();

        $results = array('example.com' => 'no_dns', 'www.example.com' => 'blocked');
        $this->assertSame('blocked', $lookup->fetch('example.com', microtime(true) + 30, true)[0]);

        $results = array('example.com' => 'timeout', 'www.example.com' => 'blocked');
        $this->assertSame('timeout', $lookup->fetch('example.com', microtime(true) + 30, true)[0]);
    }

    // A scheduled certificate refresh holds a lookup a problem on this server stopped (no failure or back-off counted),
    // and the Refresh button says why
    public function testAnSslRefreshHoldsAGuardError()
    {
        $refresh = (new \ReflectionClass(SslRefresh::class))->newInstanceWithoutConstructor();
        SslLookup::$test_fetch = function ($host) {
            return array('guard_error', array('host' => $host));
        };
        $refresh->lookup = new SslLookup();
        $outcome = (new \ReflectionMethod(SslRefresh::class, 'refreshCertificate'))->invoke($refresh, (object) array(), 'example.com', microtime(true) + 30, true);
        $this->assertSame(SslRefreshSchedule::HOLD_KIND, $outcome['kind']);
        $this->assertSame('guard_error', $outcome['code']);
        $this->assertFalse($outcome['saved']);
    }

    // SSL discovery holds a domain whose lookup a problem on this server stopped, rather than checking it again in 30 days
    public function testSslDiscoveryHoldsAGuardError()
    {
        $find = (new \ReflectionClass(SslFind::class))->newInstanceWithoutConstructor();
        $codes = array();
        SslLookup::$test_fetch = function ($host) use (&$codes) {
            return array($codes[$host] ?? 'no_dns', array('host' => $host));
        };
        $find->lookup = new SslLookup();
        $look_up = new \ReflectionMethod(SslFind::class, 'lookUp');

        $codes = array('example.com' => 'guard_error');
        $this->assertSame(array('hold'), $look_up->invoke($find, 'example.com', 'www.example.com', microtime(true) + 60));
        $codes = array('example.com' => 'no_dns', 'www.example.com' => 'guard_error');
        $this->assertSame(array('hold'), $look_up->invoke($find, 'example.com', 'www.example.com', microtime(true) + 60));
        $codes = array('example.com' => 'no_dns', 'www.example.com' => 'no_dns');
        $this->assertSame(array('none', 'no_dns'), $look_up->invoke($find, 'example.com', 'www.example.com', microtime(true) + 60));
    }

} //@formatter:on
