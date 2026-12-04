<?php
/**
 * /tests/Unit/OutboundCallersTest.php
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
use DomainMOD\DwBuild;
use DomainMOD\DwServers;
use DomainMOD\Dynadot;
use DomainMOD\Format;
use DomainMOD\HttpClient;
use DomainMOD\Log;
use DomainMOD\OutboundGuard;
use DomainMOD\Smtp;
use DomainMOD\Sso;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\LocalServer;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Tests\Support\SsoFixtures;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The callers of OutboundGuard: the Data Warehouse build, SMTP, Dynadot's bookkeeping, and single
 * sign-on. A refused destination is never contacted, its reason never names an address, and a cause on this server is
 * told apart from a refused destination. Requests that really run go to 127.0.0.1 only. Each test runs in its own
 * process, since logging reads the DEBUG_MODE constant.
 */
#[RunTestsInSeparateProcesses]
class OutboundCallersTest extends TestCase
{
    protected $pdo;
    protected $servers = array();
    protected $temp = '';

    protected function setUp(): void
    {
        define('DEBUG_MODE', 1);
        define('SOFTWARE_TITLE', 'DomainMOD');
        define('EMAIL_ENCODING_TYPE', 'UTF-8');
        $this->temp = sys_get_temp_dir() . '/domainmod-outbound-callers-' . bin2hex(random_bytes(6));
        mkdir($this->temp);
        define('DIR_TEMP', $this->temp);
        $this->pdo = new RecordingPdo();
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, Instance::withoutConstructor(Database::class, array('cnxx' => $this->pdo)));
        OutboundGuard::reset();
        HttpClient::clearDeadline();
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) $server->stop();
        OutboundGuard::reset();
        HttpClient::$test_refused_option = null;
        Sso::$fetcher = null;
        foreach (glob($this->temp . '/*') ?: array() as $file) @unlink($file);
        @rmdir($this->temp);
    }

    private function resolve(array $hosts)
    {
        OutboundGuard::$test_resolve = function ($host, $type) use ($hosts) {
            $addresses = $hosts[$host] ?? array();
            return array_values(array_filter($addresses, function ($address) use ($type) {
                return (strpos($address, ':') !== false) === ($type === 'AAAA');
            }));
        };
    }

    // ===== The Data Warehouse =====

    public function testTheProtocolIsHttpsInAnyCaseOrExactlyHttp()
    {
        foreach (array('https' => 'https', 'HTTPS' => 'https', 'Https' => 'https', 'http' => 'http', 'HTTP' => '',
                     'Http' => '', 'ftp' => '', '' => '', 'gopher' => '') as $saved => $used) {
            $this->assertSame($used, DwBuild::protocolFor($saved), $saved);
        }
    }

    public function testEachServerIsCheckedLikeItsRequests()
    {
        $row = function ($host, $protocol = 'https', $port = '2087') {
            return (object) array('id' => 1, 'name' => 'Web 1', 'host' => $host, 'protocol' => $protocol, 'port' => $port);
        };
        $asked = array();
        OutboundGuard::$test_resolve = function ($host, $type) use (&$asked) {
            $asked[] = $host;
            return $type === 'A' ? array('203.0.114.5') : array();
        };

        // a restored row with another protocol is refused before anything is resolved
        $this->assertSame('bad_protocol', DwBuild::checkServer($row('whm.example', 'ftp'))->reason);
        $this->assertSame('bad_protocol', DwBuild::checkServer($row('whm.example', 'HTTP'))->reason);
        $this->assertSame(array(), $asked);

        // cloud metadata, in both families, and a host that would change where the URL points
        $this->assertSame('not_allowed', DwBuild::checkServer($row('169.254.169.254'))->reason);
        $this->assertSame('not_allowed', DwBuild::checkServer($row('[fe80::1]'))->reason);
        foreach (array('user@whm.example', 'whm.example/x', 'whm.example?x', 'whm.example#x', 'example.com:80') as $host) {
            $this->assertSame('bad_host', DwBuild::checkServer($row($host))->reason, $host);
        }
        $this->assertSame('bad_port', DwBuild::checkServer($row('whm.example', 'https', '0'))->reason);
        $this->assertSame('bad_port', DwBuild::checkServer($row('whm.example', 'https', '65536'))->reason);

        // a public IPv6 literal, a private host under 'allow', and HTTPS in capitals
        $this->assertTrue(DwBuild::checkServer($row('2606:4700::1'))->allowed);
        $this->assertTrue(DwBuild::checkServer($row('192.168.1.20', 'HTTPS'))->allowed);
        OutboundGuard::configure('block');
        $this->assertSame('not_allowed', DwBuild::checkServer($row('192.168.1.20'))->reason);
    }

    public function testRefusedServersAreNamedInTheResult()
    {
        $this->assertSame(array('status' => 'refused', 'message' => "The Data Warehouse wasn't rebuilt, since the destinations of these servers aren't allowed: Tom &amp; Jerry, Web 2."),
            DwBuild::refusedResult(array('Tom &amp; Jerry', 'Web 2')));

        $result = DwBuild::resultFor(true, array('Web 1'), array(array('Web 2', false), array('Web 3', true)), array(array('Web 4', false), array('Web 5', true)));
        $this->assertSame('refused', $result['status']);
        $this->assertSame("The Data Warehouse has been rebuilt, but some data couldn't be retrieved from these servers: Web 1. Check their details on the Servers page, then rebuild it again."
            . " Skipped Data Warehouse server Web 2 because its destination isn't allowed."
            . " Skipped Data Warehouse server Web 3 because this server couldn't make the request."
            . " Stopped importing from Data Warehouse server Web 4 because its destination is no longer allowed."
            . " Stopped importing from Data Warehouse server Web 5 because this server couldn't make the request.", $result['message']);

        // the earlier results are unchanged
        $this->assertSame('partial', DwBuild::resultFor(true, array('Web 1'))['status']);
        $this->assertSame('success', DwBuild::resultFor(true, array())['status']);
    }

    private function serverRow($host, $port)
    {
        return (object) array('id' => 3, 'name' => 'Web 1', 'host' => $host, 'protocol' => 'http', 'port' => (string) $port,
            'username' => 'root', 'api_token' => 'token-value', 'hash' => '', 'verify_ssl' => 1);
    }

    // A refused server gets no request and is Skipped (build_status 2), with its times put back to the reset values
    public function testARefusedServerIsSkippedWithNoRequest()
    {
        $server = LocalServer::start('http');
        $this->servers[] = $server;
        $row = $this->serverRow('169.254.169.254', $server->port);
        $row->destination = DwBuild::checkServer($row);

        $servers = new DwServers();
        $this->assertSame(array(), $servers->processEachServer(array($row)));
        $this->assertSame(array(array('Web 1', false)), $servers->skipped_servers);
        $this->assertSame(array(), $servers->stopped_servers);
        $this->assertSame('', $server->log());
        $updates = serialize($this->pdo->log);
        $this->assertStringContainsString("SET build_status = '2'", $updates);
        $this->assertStringNotContainsString("build_status = '1'", $updates);
        $this->assertStringNotContainsString('169.254', serialize($this->pdo->log));
    }

    // A server that passes the check but is refused at its first request (a guard option cURL refused) is Skipped too,
    // with the "this server" message, and the first request used the checked destination with no second lookup
    public function testARefusalAtTheFirstRequestIsSkippedAsLocal()
    {
        $lookups = 0;
        OutboundGuard::$test_resolve = function ($host, $type) use (&$lookups) {
            $lookups++;
            return $type === 'A' ? array('127.0.0.1') : array();
        };
        $row = $this->serverRow('whm.test', 2087);
        $row->destination = DwBuild::checkServer($row);
        $this->assertSame(2, $lookups);
        HttpClient::$test_refused_option = 'CURLOPT_PROXY';

        $servers = new DwServers();
        $servers->processEachServer(array($row));
        $this->assertSame(2, $lookups);
        $this->assertSame(array(array('Web 1', true)), $servers->skipped_servers);
        $this->assertSame("Skipped Data Warehouse server Web 1 because this server couldn't make the request.",
            DwBuild::resultFor(true, array(), $servers->skipped_servers)['message']);
    }

    // A server whose name starts resolving to a refused address after its first request is Stopped (build_status 3),
    // and makes no more requests
    public function testAServerRefusedPartwayIsStopped()
    {
        $server = LocalServer::start('http');
        $this->servers[] = $server;
        $answers = array('127.0.0.1', '169.254.169.254');
        OutboundGuard::$test_resolve = function ($host, $type) use (&$answers) {
            return $type === 'A' ? array($answers[0]) : array();
        };
        $row = $this->serverRow('whm.test', $server->port);
        $row->destination = DwBuild::checkServer($row);
        array_shift($answers);

        $servers = new DwServers();
        $servers->processEachServer(array($row));
        $this->assertSame(array(), $servers->skipped_servers);
        $this->assertSame(array(array('Web 1', false)), $servers->stopped_servers);
        $this->assertSame(1, substr_count($server->log(), 'GET '));
        $this->assertStringContainsString("SET build_status = '3'", serialize($this->pdo->log));
    }

    // With private hosts allowed, a name that doesn't resolve is a DNS problem: the server is neither skipped nor stopped,
    // its requests fail as before, and nothing is sent; two servers with the same name each keep their own result
    public function testAnUnresolvedServerFailsAsBeforeAndNamesStayApart()
    {
        $this->resolve(array());
        $row = $this->serverRow('nothing.test', 2087);
        $row->destination = DwBuild::checkServer($row);
        $this->assertSame('no_dns', $row->destination->reason);
        $this->assertTrue(DwBuild::unresolved($row->destination));
        $servers = new DwServers();
        $this->assertSame(array('Web 1'), $servers->processEachServer(array($row)));
        $this->assertSame(array(), $servers->skipped_servers);
        $this->assertSame(array(), $servers->stopped_servers);

        // a name that didn't resolve for the first request and resolves to a refused address for the next one is Skipped,
        // since no request went out
        $answers = array(array(), array('169.254.169.254'));
        OutboundGuard::$test_resolve = function ($host, $type) use (&$answers) {
            if ($type === 'AAAA') return array();
            return array_shift($answers) ?? array();
        };
        $row->destination = DwBuild::checkServer($row);
        $servers->processEachServer(array($row));
        $this->assertSame(array(array('Web 1', false)), $servers->skipped_servers);
        $this->assertSame(array(), $servers->stopped_servers);

        OutboundGuard::configure('block');
        $this->assertFalse(DwBuild::unresolved(DwBuild::checkServer($row)));

        OutboundGuard::configure();
        $first = $this->serverRow('169.254.169.254', 2087);
        $second = $this->serverRow('169.254.169.253', 2087);
        $first->destination = DwBuild::checkServer($first);
        $second->destination = DwBuild::checkServer($second);
        $servers->processEachServer(array($first, $second));
        $this->assertCount(2, $servers->skipped_servers);
    }

    public function testUpdateEmptyKeepsSkippedAndStoppedServers()
    {
        (new DwBuild())->updateEmpty('1');
        $statements = array_column($this->pdo->log, 'sql');
        $this->assertCount(2, $statements);
        $this->assertStringContainsString("build_status_overall = '0'", $statements[0]);
        $this->assertStringNotContainsString('WHERE', $statements[0]);
        $this->assertStringContainsString('WHERE build_status NOT IN (2, 3)', $statements[1]);

        $this->pdo->log = array();
        (new DwBuild())->buildFinish('2027-03-10 09:00:00', true);
        $this->assertStringContainsString("build_status_overall = '2'", implode("\n", array_column($this->pdo->log, 'sql')));
        $this->pdo->log = array();
        (new DwBuild())->buildFinish('2027-03-10 09:00:00');
        $this->assertStringContainsString("build_status_overall = '1'", implode("\n", array_column($this->pdo->log, 'sql')));
    }

    // ===== SMTP =====

    private function smtp($server, $protocol = '', $port = '587', array $stubs = array('postSend' => true, 'smtpConnect' => true))
    {
        $mail = $this->getMockBuilder(PHPMailer::class)->onlyMethods(array_keys($stubs))->getMock();
        foreach ($stubs as $method => $value) {
            if (is_array($value)) {
                $mail->method($method)->willReturnOnConsecutiveCalls(...$value);
            } elseif ($value instanceof \Throwable) {
                $mail->method($method)->willThrowException($value);
            } else {
                $mail->method($method)->willReturn($value);
            }
        }
        $smtp = $this->getMockBuilder(Smtp::class)->disableOriginalConstructor()->onlyMethods(array('getMailer'))->getMock();
        $smtp->method('getMailer')->willReturn($mail);
        $smtp->log = $this->createMock(Log::class);
        $smtp->format = new Format();
        $smtp->server = $server;
        $smtp->protocol = $protocol;
        $smtp->port = $port;
        $smtp->email_address = 'smtp@example.invalid';
        $smtp->username = '';
        $smtp->password = '';
        return array($smtp, $mail);
    }

    private function send(Smtp $smtp)
    {
        return $smtp->send('Test', 'to@example.invalid', 'reply@example.invalid', 'Subject', '<p>Hi</p>', 'Hi');
    }

    public function testTheOldFormIsRecognised()
    {
        foreach (array(' [fd00::25] ' => false, 'relay.example' => false, '2606:4700::1' => false, '[2606:4700::1]' => false, '10.0.0.2' => false,
                     'relay.example:587' => true, 'a.example;b.example' => true, 'tls://relay.example' => true,
                     'SSL://relay.example' => true, 'relay.internal:0' => true) as $server => $old) {
            $this->assertSame($old, Smtp::isOldForm($server), $server);
        }
        $this->assertSame(25, Smtp::effectivePort(''));
        $this->assertSame(25, Smtp::effectivePort('0'));
        $this->assertSame(587, Smtp::effectivePort('587'));
        $this->assertSame(-1, Smtp::effectivePort('-1'));

        // each entry split as PHPMailer splits it: a saved relay.internal:0 uses the port field
        $entries = Smtp::entries('invalid_host;ssl://relay.example:465;relay.internal:0', '587');
        $this->assertFalse($entries[0]['valid']);
        $this->assertSame(array('valid' => true, 'host' => 'relay.example', 'prefix' => 'ssl', 'port' => 465), $entries[1]);
        $this->assertSame(587, $entries[2]['port']);
    }

    public function testAnOldFormListSendsThroughItsFirstUsableEntry()
    {
        // invalid_host fails PHPMailer's own test (an underscore), so it's skipped even though it resolves
        $this->resolve(array('invalid_host' => array('10.0.0.1'), 'relay.example' => array('10.0.0.2')));
        list($smtp, $mail) = $this->smtp('invalid_host;relay.example');
        $this->assertTrue($this->send($smtp));
        $this->assertSame('10.0.0.2', $mail->Host);

        // with private hosts blocked, the old form is refused, even with an exception for its entry
        OutboundGuard::configure('block', array('smtp' => array('relay.example:587')));
        list($smtp, $mail) = $this->smtp('invalid_host;relay.example', '', '587', array('postSend' => true, 'smtpConnect' => true));
        $mail->expects($this->never())->method('smtpConnect');
        $this->assertFalse($this->send($smtp));
        $this->assertSame('not_allowed', $smtp->last_failure);
    }

    // Each checked address is tried until one connects, then the message goes once
    public function testOnlyTheConnectionIsRetried()
    {
        $this->resolve(array('relay.example' => array('10.0.0.2', '10.0.0.3')));
        list($smtp, $mail) = $this->smtp('relay.example', 'tls', '587', array('postSend' => false, 'smtpConnect' => array(false, true)));
        $mail->expects($this->exactly(2))->method('smtpConnect');
        $mail->expects($this->once())->method('postSend');
        // a relay that takes the connection and then fails the message gets no second attempt
        $this->assertFalse($this->send($smtp));
        $this->assertSame('10.0.0.3', $mail->Host);
        $this->assertSame(array('peer_name' => 'relay.example'), $mail->SMTPOptions['ssl']);
    }

    public function testPreSendFailingStopsWithoutAConnection()
    {
        $this->resolve(array('relay.example' => array('10.0.0.2')));
        list($smtp, $mail) = $this->smtp('relay.example', '', '587', array('preSend' => false, 'smtpConnect' => true, 'postSend' => true));
        $mail->expects($this->never())->method('smtpConnect');
        $this->assertFalse($this->send($smtp));
    }

    public function testAnExceptionFromSmtpConnectIsAFailedSend()
    {
        $this->resolve(array('relay.example' => array('10.0.0.2')));
        list($smtp) = $this->smtp('relay.example', 'tls', '587', array('smtpConnect' => new \PHPMailer\PHPMailer\Exception('Extension missing: openssl'), 'postSend' => true));
        $smtp->log->expects($this->once())->method('error');
        $this->assertFalse($this->send($smtp));
        $this->assertSame('', $smtp->last_failure);
    }

    public function testWhySmtpFailed()
    {
        // every entry refused, and none tried
        $this->resolve(array('meta.example' => array('169.254.169.254'), 'lan.example' => array('10.0.0.2')));
        list($smtp, $mail) = $this->smtp('meta.example;meta.example:2525');
        $mail->expects($this->never())->method('smtpConnect');
        $this->assertFalse($this->send($smtp));
        $this->assertSame('not_allowed', $smtp->last_failure);

        // an entry that was tried and failed wins over one the guard refused
        list($smtp) = $this->smtp('lan.example;meta.example', '', '587', array('smtpConnect' => false, 'postSend' => true));
        $this->assertFalse($this->send($smtp));
        $this->assertSame('', $smtp->last_failure);

        // a malformed first entry, then an unreadable $blocked_ranges: a problem on this server
        OutboundGuard::configure(null, null, 'nonsense');
        list($smtp) = $this->smtp('bad_entry;lan.example');
        $this->assertFalse($this->send($smtp));
        $this->assertSame('local', $smtp->last_failure);

        // a list whose entries are all malformed is an ordinary failure
        OutboundGuard::configure();
        list($smtp) = $this->smtp('bad_one;bad_two');
        $this->assertFalse($this->send($smtp));
        $this->assertSame('', $smtp->last_failure);

        // with private hosts allowed, a name that doesn't resolve is a DNS problem, an ordinary failure, and it wins over a
        // refused entry as a tried one does
        list($smtp) = $this->smtp('nothing.example');
        $this->assertFalse($this->send($smtp));
        $this->assertSame('', $smtp->last_failure);
        list($smtp) = $this->smtp('meta.example;nothing.example');
        $this->assertFalse($this->send($smtp));
        $this->assertSame('', $smtp->last_failure);

        // a single host refused with 'block', and its reason logged as the fixed message
        OutboundGuard::configure('block');
        $this->resolve(array('lan.example' => array('10.0.0.2')));
        list($smtp, $mail) = $this->smtp('lan.example');
        $mail->expects($this->never())->method('smtpConnect');
        $smtp->log->expects($this->once())->method('error')->with('Test Email :: SEND FAILED', $this->callback(function ($extra) {
            return $extra['Error'] === "The SMTP server's destination isn't allowed, so nothing was sent.";
        }));
        $this->assertFalse($this->send($smtp));
        $this->assertSame('not_allowed', $smtp->last_failure);
    }

    // An IPv4-mapped address saved in brackets is handed to PHPMailer in its IPv4 form, which its host check accepts
    public function testAnIpv4MappedRelayIsGivenAsIpv4()
    {
        list($smtp, $mail) = $this->smtp('[::ffff:c0a8:102]', '', '25');
        $this->assertTrue($this->send($smtp));
        $this->assertSame('192.168.1.2', $mail->Host);
        $this->assertTrue(PHPMailer::isValidHost($mail->Host));
    }

    // A saved host with spaces around it still sends, as PHPMailer trimmed it before
    public function testASavedServerWithSpacesStillSends()
    {
        $this->resolve(array('relay.example' => array('10.0.0.2')));
        list($smtp, $mail) = $this->smtp(' relay.example ');
        $this->assertTrue($this->send($smtp));
        $this->assertSame('10.0.0.2', $mail->Host);
    }

    // A saved host with a trailing dot keeps working, with the dot off the TLS name, and an exception that's a short
    // name with an underscore works under 'block'
    public function testTrailingDotsAndExceptionNames()
    {
        $this->resolve(array('relay.example.' => array('10.0.0.2'), 'mail_relay' => array('10.0.0.4')));
        list($smtp, $mail) = $this->smtp('relay.example.', 'tls');
        $this->assertTrue($this->send($smtp));
        $this->assertSame(array('peer_name' => 'relay.example'), $mail->SMTPOptions['ssl']);

        OutboundGuard::configure('block', array('smtp' => array('mail_relay:2525')));
        $this->resolve(array('mail_relay' => array('10.0.0.4')));
        list($smtp, $mail) = $this->smtp('mail_relay', '', '2525');
        $this->assertTrue($this->send($smtp));
        $this->assertSame('10.0.0.4', $mail->Host);
    }

    // ===== Dynadot =====

    private function dynadotSend(Dynadot $dynadot, $handle, $deadline, $paced)
    {
        $method = new \ReflectionMethod(Dynadot::class, 'send');
        return $method->invoke($dynadot, $handle, $deadline, $paced);
    }

    private function dynadotMarkers()
    {
        $rest = new \ReflectionProperty(Dynadot::class, 'last_rest_call');
        return array(Dynadot::$last_list_sent, $rest->getValue(), Dynadot::$last_list_fell_back);
    }

    // A refused Dynadot request is never marked as sent: a timeout refusal is a deadline stop, and any other a failure
    public function testDynadotRefusalsMarkNothingSent()
    {
        $dynadot = new Dynadot();
        (new \ReflectionProperty(Dynadot::class, 'listing'))->setValue($dynadot, true);
        Dynadot::$last_list_sent = false;
        Dynadot::$last_list_fell_back = null;

        OutboundGuard::configure('block');
        HttpClient::setDeadline(microtime(true) + 2);
        $handle = HttpClient::init('https://api.dynadot.com/restful/v2/domains');
        $this->assertSame('timeout', HttpClient::refusal($handle)->reason);
        $this->assertNull($this->dynadotSend($dynadot, $handle, microtime(true) + 2, true));
        $this->assertTrue((new \ReflectionProperty(Dynadot::class, 'stopped'))->getValue($dynadot));
        $this->assertSame(array(false, null, null), $this->dynadotMarkers());

        HttpClient::clearDeadline();
        $this->resolve(array('api.dynadot.com' => array('10.0.0.9')));
        $handle = HttpClient::init('https://api.dynadot.com/restful/v2/domains');
        $this->assertSame(array(0, false), $this->dynadotSend($dynadot, $handle, null, true));
        $this->assertSame(array(false, null, null), $this->dynadotMarkers());
    }

    // A refusal during the transfer (the connected-address check) puts the list's markers back, so a REST list request
    // Dynadot refused, followed by a legacy fallback the guard aborted, isn't logged as having used the legacy API
    public function testAPinMismatchDuringTheTransferPutsTheMarkersBack()
    {
        $dynadot = new AbortedDynadot();
        (new \ReflectionProperty(Dynadot::class, 'listing'))->setValue($dynadot, true);
        (new \ReflectionProperty(Dynadot::class, 'pending_fallback'))->setValue($dynadot, 403);
        Dynadot::$last_list_sent = true; // the REST request did go out
        Dynadot::$last_list_fell_back = null;
        $handle = HttpClient::init('https://api.dynadot.com/api3.xml');

        $this->assertSame(array(0, false), $this->dynadotSend($dynadot, $handle, null, false));
        $this->assertSame(array(true, null, null), $this->dynadotMarkers());
    }

    public function testARefusedLegacyListIsNotMarkedSent()
    {
        OutboundGuard::configure('block');
        $this->resolve(array('api.dynadot.com' => array('10.0.0.9')));
        Dynadot::$last_list_sent = false;
        (new Dynadot())->getDomainList('example-key');
        $this->assertFalse(Dynadot::$last_list_sent);
    }

    // ===== Single sign-on =====

    public function testASingleSignOnRequestIsRefusedBeforeItsSent()
    {
        $this->resolve(array('idp.example.com' => array('169.254.169.254')));
        $answer = Sso::fetch('https://idp.example.com/.well-known/openid-configuration', 'Single Sign-On discovery');
        $this->assertSame(array('status' => 0, 'body' => false, 'refused' => true, 'local' => false), $answer);
        $this->assertSame(array('ok' => false, 'problem' => "The discovery document's address isn't allowed on this server."),
            Sso::fetchUnit('https://idp.example.com', 'basic'));

        // a URL holding a control character is refused before cURL or a test fetcher sees it
        $fetched = array();
        Sso::$fetcher = function ($url) use (&$fetched) {
            $fetched[] = $url;
            return array(200, '{}');
        };
        $this->assertTrue(Sso::fetch("https://idp.example.com/x\0y", 'Test')['refused']);
        $this->assertTrue(Sso::fetch("https://idp\texample.com/x", 'Test')['refused']);
        $this->assertSame(array(), $fetched);
    }

    public function testAnUnresolvableIssuerFollowsTheSetting()
    {
        $this->resolve(array());
        // under 'allow', a name that doesn't resolve is a fetch that failed
        $this->assertSame("The discovery document couldn't be fetched.", Sso::fetchUnit('https://nothing.example', 'basic')['problem']);
        // under 'block', it's refused like a refused one, so the page never tells which names resolve
        OutboundGuard::configure('block');
        $this->assertSame("The discovery document's address isn't allowed on this server.", Sso::fetchUnit('https://nothing.example', 'basic')['problem']);
        $this->resolve(array('lan.example' => array('10.0.0.8')));
        $this->assertSame("The discovery document's address isn't allowed on this server.", Sso::fetchUnit('https://lan.example', 'basic')['problem']);
    }

    private function fetcherFor(array $doc)
    {
        Sso::$fetcher = function ($url) use ($doc) {
            if ($url === SsoFixtures::ISSUER . '/.well-known/openid-configuration') return array(200, json_encode($doc));
            if ($url === $doc['jwks_uri']) return array(200, SsoFixtures::JWKS);
            return array(404, '');
        };
    }

    // The token endpoint is checked without a request, so a provider whose token endpoint is refused is never saved
    // with single sign-on on, or shown as working by Test
    public function testTheTokenEndpointIsCheckedWithoutARequest()
    {
        $this->resolve(array('idp.example.com' => array('93.184.216.34'), 'token.example' => array('169.254.169.254')));
        $this->fetcherFor(SsoFixtures::discovery(array('token_endpoint' => 'https://token.example/token')));
        $this->assertSame("The token endpoint's address isn't allowed on this server.", Sso::fetchUnit(SsoFixtures::ISSUER, 'basic')['problem']);

        // a host holding a tab is refused without asking the resolver for the _ spelling parse_url() would make
        $asked = array();
        OutboundGuard::$test_resolve = function ($host) use (&$asked) {
            $asked[] = $host;
            return array('93.184.216.34');
        };
        $this->fetcherFor(SsoFixtures::discovery(array('token_endpoint' => "https://token\texample/token")));
        $this->assertSame("The token endpoint's address isn't allowed on this server.", Sso::fetchUnit(SsoFixtures::ISSUER, 'basic')['problem']);
        $this->assertNotContains('token_example', $asked);

        // port 8443 is refused under 'block', unless the operator lists it for single sign-on
        $this->resolve(array('token.example' => array('93.184.216.35')));
        OutboundGuard::configure('block');
        $this->assertNotSame('', Sso::tokenEndpointProblem('https://token.example:8443/token'));
        OutboundGuard::configure('block', array('sso' => array('token.example:8443')));
        $this->assertSame('', Sso::tokenEndpointProblem('https://token.example:8443/token'));
        OutboundGuard::configure('block', array('smtp' => array('token.example:8443')));
        $this->assertNotSame('', Sso::tokenEndpointProblem('https://token.example:8443/token'));

        // in $blocked_ranges, it's the token endpoint's own message, not a problem on this server
        OutboundGuard::configure(null, null, array('93.184.216.0/24'));
        $this->assertSame("The token endpoint's address isn't allowed on this server.", Sso::tokenEndpointProblem('https://token.example/token'));

        // an unreadable $blocked_ranges is, once discovery and the keys have passed
        OutboundGuard::configure(null, null, 'nonsense');
        $this->fetcherFor(SsoFixtures::discovery());
        $this->assertSame("Single sign-on couldn't be checked because of a problem on this server. See System Information, or PHP's error log, for the reason.",
            Sso::fetchUnit(SsoFixtures::ISSUER, 'basic')['problem']);
        Sso::$fetcher = null;
        $this->assertSame("Single sign-on couldn't be checked because of a problem on this server. See System Information, or PHP's error log, for the reason.",
            Sso::fetchUnit(SsoFixtures::ISSUER, 'basic')['problem']);
    }

    // A discovery document whose key set or token endpoint points at cloud metadata is refused in both modes
    public function testADiscoveryDocumentCantPointAtCloudMetadata()
    {
        foreach (array(null, 'block') as $mode) {
            OutboundGuard::configure($mode);
            $this->resolve(array('idp.example.com' => array('93.184.216.34'), 'meta.example' => array('169.254.169.254')));
            $this->fetcherFor(SsoFixtures::discovery(array('token_endpoint' => 'https://meta.example/token')));
            $this->assertFalse(Sso::fetchUnit(SsoFixtures::ISSUER, 'basic')['ok'], (string) $mode);
            $this->assertNotSame('', Sso::tokenEndpointProblem('https://169.254.169.254/token'), (string) $mode);
            Sso::$fetcher = null;
            $answer = Sso::fetch('https://meta.example/jwks', 'Single Sign-On keys');
            $this->assertTrue($answer['refused'], (string) $mode);
        }
    }

} //@formatter:on

// A Dynadot whose transfer the connected-address check aborts (recorded on the handle as HttpClient does it)
class AbortedDynadot extends Dynadot
{
    protected function transfer($handle)
    {
        (new \ReflectionMethod(HttpClient::class, 'markRefusal'))->invoke(null, $handle, 'pin_mismatch');
        return array(0, false);
    }
}
