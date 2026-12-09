<?php
/**
 * /tests/Unit/OutboundRequestsTest.php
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
use DomainMOD\HttpClient;
use DomainMOD\Log;
use DomainMOD\OutboundDestination;
use DomainMOD\OutboundGuard;
use DomainMOD\Smtp;
use DomainMOD\System;
use DomainMOD\Format;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\LocalServer;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Tests\Support\TestCertificates;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Guarded requests on local sockets (127.0.0.1 only, so nothing leaves the machine): cURL connects to the pinned
 * address, keeps the Host header a server routes on, never follows a redirect, and ignores environment proxies, while
 * a refused request (an older libcurl, a guard option cURL refused, or a connected-address abort) is never sent. SMTP
 * still verifies the host name over STARTTLS and SMTPS when PHPMailer's Host holds the checked address. Each test runs in
 * its own process, since logging reads the DEBUG_MODE constant.
 */
#[RunTestsInSeparateProcesses]
class OutboundRequestsTest extends TestCase
{
    protected $pdo;
    protected $servers = array();
    protected $temp = '';

    protected function setUp(): void
    {
        define('DEBUG_MODE', 1);
        define('SOFTWARE_TITLE', 'DomainMOD');
        define('EMAIL_ENCODING_TYPE', 'UTF-8');
        $this->temp = sys_get_temp_dir() . '/domainmod-outbound-' . bin2hex(random_bytes(6));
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
        foreach (glob($this->temp . '/*') ?: array() as $file) @unlink($file);
        @rmdir($this->temp);
    }

    private function server($mode, array $options = array())
    {
        return $this->servers[] = LocalServer::start($mode, $options);
    }

    private function resolve(array $hosts)
    {
        OutboundGuard::$test_resolve = function ($host, $type) use ($hosts) {
            return $type === 'A' ? ($hosts[$host] ?? array()) : array();
        };
    }

    // The request goes to the pinned address, with the name in its Host header (pinned.test has no DNS)
    public function testCurlConnectsToThePinnedAddress()
    {
        $server = $this->server('http');
        $this->resolve(array('pinned.test' => array('127.0.0.1')));

        $handle = HttpClient::init('http://pinned.test:' . $server->port . '/json-api/x', 5, 5, true, true, OutboundGuard::ADMIN_DW);
        $this->assertNull(HttpClient::refusal($handle));
        $this->assertSame('pinned-ok', HttpClient::exec($handle, 'Test'));
        $this->assertStringContainsString('Host: pinned.test:' . $server->port, $server->log());
    }

    // A Data Warehouse host with a trailing dot keeps it in the URL and the Host header, as before, and reaches the pin
    public function testATrailingDotHostReachesThePinWithItsOwnHostHeader()
    {
        $server = $this->server('http');
        $this->resolve(array('whm.test.' => array('127.0.0.1')));

        $handle = HttpClient::init('http://whm.test.:' . $server->port . '/json-api/x', 5, 5, true, true, OutboundGuard::ADMIN_DW);
        $this->assertSame('pinned-ok', HttpClient::exec($handle, 'Test'));
        $this->assertStringContainsString('Host: whm.test.:' . $server->port, $server->log());
    }

    public function testARedirectIsNeverFollowed()
    {
        $target = $this->server('http');
        $server = $this->server('http', array('status' => 302, 'location' => 'http://127.0.0.1:' . $target->port . '/next'));
        $this->resolve(array('pinned.test' => array('127.0.0.1')));

        $handle = HttpClient::init('http://pinned.test:' . $server->port . '/x', 5, 5, true, true, OutboundGuard::ADMIN_DW);
        HttpClient::exec($handle, 'Test');
        $this->assertSame(302, (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE));
        $this->assertSame('', $target->log());

        // the version check's stream branch doesn't follow one either, and only a 200 counts
        $this->assertFalse((new System())->getFileContFopen('http://127.0.0.1:' . $server->port . '/version.txt'));
        $this->assertSame('', $target->log());
        $ok = $this->server('http');
        $this->assertSame('pinned-ok', (new System())->getFileContFopen('http://127.0.0.1:' . $ok->port . '/version.txt'));
        $error = $this->server('http', array('status' => 500));
        $this->assertFalse(@(new System())->getFileContFopen('http://127.0.0.1:' . $error->port . '/version.txt'));
    }

    // PUBLIC and ADMIN requests connect directly, while a fixed host under 'allow' with no $blocked_ranges still uses an
    // environment proxy, as before
    public function testEnvironmentProxiesAreIgnoredForGuardedRequests()
    {
        $server = $this->server('http');
        $proxy = $this->server('http');
        putenv('http_proxy=http://127.0.0.1:' . $proxy->port);
        try {
            $this->resolve(array('pinned.test' => array('127.0.0.1')));
            $handle = HttpClient::init('http://pinned.test:' . $server->port . '/x', 5, 5, true, true, OutboundGuard::ADMIN_DW);
            $this->assertSame('pinned-ok', HttpClient::exec($handle, 'Test'));
            $this->assertSame('', $proxy->log());

            $fixed = HttpClient::init('http://fixed.example.invalid/x', 5, 5, true, true);
            $this->assertSame('pinned-ok', HttpClient::exec($fixed, 'Test'));
            $this->assertStringContainsString('GET http://fixed.example.invalid/x', $proxy->log());

            // with $blocked_ranges set, the fixed host is checked, pinned, and sent directly too
            OutboundGuard::configure(null, null, array('203.0.113.0/24'));
            $this->resolve(array('fixed.example.invalid' => array('8.8.8.8')));
            $before = $proxy->log();
            $direct = HttpClient::init('http://fixed.example.invalid/x', 1, 1, true, true);
            HttpClient::exec($direct, 'Test');
            $this->assertSame($before, $proxy->log());
        } finally {
            putenv('http_proxy');
        }
    }

    public function testARefusedGuardOptionRefusesTheRequestAndIsRecorded()
    {
        $server = $this->server('http');
        $this->resolve(array('pinned.test' => array('127.0.0.1')));
        HttpClient::$test_refused_option = 'CURLOPT_RESOLVE';

        $handle = HttpClient::init('http://pinned.test:' . $server->port . '/x', 5, 5, true, true, OutboundGuard::ADMIN_DW);
        $refusal = HttpClient::refusal($handle);
        $this->assertSame('option', $refusal->reason);
        $this->assertTrue($refusal->isServerProblem());
        $this->assertFalse(HttpClient::exec($handle, 'Data Warehouse server pinned.test'));
        $this->assertFalse(HttpClient::lastWasSent());
        $this->assertSame('', $server->log());
        $this->assertSame(array('cause' => 'option', 'option' => 'CURLOPT_RESOLVE'),
            array_intersect_key(OutboundGuard::lastLocalFailure(), array('cause' => 1, 'option' => 1)));

        // logged once, as a problem on this server, without an address
        HttpClient::exec($handle, 'Data Warehouse server pinned.test');
        $logged = serialize($this->pdo->log);
        $this->assertSame(1, substr_count($logged, "This server couldn't make a guarded request"));
        $this->assertStringNotContainsString('127.0.0.1', $logged);
    }

    public function testAnOldLibcurlRefusesEveryGuardedRequest()
    {
        OutboundGuard::$test_curl_version = 0x073A00;
        $this->resolve(array('pinned.test' => array('127.0.0.1')));
        $handle = HttpClient::init('http://pinned.test:2087/x', 5, 5, true, true, OutboundGuard::ADMIN_DW);
        $this->assertSame('old_curl', HttpClient::refusal($handle)->reason);
        $this->assertFalse(HttpClient::exec($handle, 'Test'));

        // a fixed host under 'allow' with no $blocked_ranges isn't guarded, so it isn't refused
        $this->assertNull(HttpClient::refusal(HttpClient::init('https://api.example.invalid/')));
    }

    // A connection to an address the check didn't return is aborted before anything is sent (PHP 8.4 and later), and
    // recorded as pin_mismatch. The destination here is made by hand, as the guard never gives one like it.
    public function testAConnectedAddressThatWasntCheckedIsAborted()
    {
        $server = $this->server('http');
        $destination = new OutboundDestination();
        $destination->allowed = true;
        $destination->rule = OutboundGuard::ADMIN_DW;
        $destination->literal = true;
        $destination->host = '127.0.0.1';
        $destination->port = $server->port;
        $destination->addresses = array('127.0.0.9');

        $handle = HttpClient::init('http://127.0.0.1:' . $server->port . '/x', 5, 5, true, true, OutboundGuard::ADMIN_DW, $destination);
        $body = HttpClient::exec($handle, 'Test');

        if (!defined('CURLOPT_PREREQFUNCTION')) {
            // the pin alone applies before PHP 8.4
            $this->assertSame('pinned-ok', $body);
            return;
        }
        $this->assertFalse($body);
        $this->assertSame('pin_mismatch', HttpClient::refusal($handle)->reason);
        $this->assertFalse(HttpClient::lastWasSent());
        $this->assertStringNotContainsString('GET ', $server->log());
        $this->assertSame('pin_mismatch', OutboundGuard::lastLocalFailure()['cause']);
    }

    // A refused destination's request never starts, and the log says so without the address
    public function testARefusedDestinationIsNeverSentOrNamed()
    {
        $server = $this->server('http');
        $this->resolve(array('meta.test' => array('169.254.169.254')));
        $handle = HttpClient::init('http://meta.test:' . $server->port . '/latest/meta-data/', 5, 5, true, true, OutboundGuard::ADMIN_DW);
        $this->assertSame('not_allowed', HttpClient::refusal($handle)->reason);
        $this->assertFalse(HttpClient::exec($handle, 'Data Warehouse server meta.test'));
        $logged = serialize($this->pdo->log);
        $this->assertStringContainsString("A remote server's address isn't allowed", $logged);
        $this->assertStringNotContainsString('169.254', $logged);
    }

    // With private hosts blocked, a transport error for an ADMIN request is logged as a category, not cURL's text
    public function testBlockedModeLogsAnAdminErrorAsACategory()
    {
        OutboundGuard::configure('block', array('dw' => array('pinned.test:2087')));
        $this->resolve(array('pinned.test' => array('127.0.0.1')));
        $handle = HttpClient::init('http://pinned.test:2087/x', 2, 2, true, true, OutboundGuard::ADMIN_DW);
        $this->assertNull(HttpClient::refusal($handle));
        $this->assertFalse(HttpClient::exec($handle, 'Test'));
        $logged = serialize($this->pdo->log);
        $this->assertStringContainsString('Could not connect', $logged);
        $this->assertStringNotContainsString('127.0.0.1', $logged);
    }

    // With private hosts blocked, or $blocked_ranges set, the stream branch never runs, and with 'allow' it's the only
    // one tried
    public function testTheStreamBranchOnlyRunsUnguarded()
    {
        $server = $this->server('http', array('status' => 500));
        $url = 'http://127.0.0.1:' . $server->port . '/version.txt';
        $system = Instance::withoutConstructor(System::class, array('log' => $this->createMock(Log::class)));

        $this->assertFalse(@$system->getFileContents('Test', 'warning', $url));
        $this->assertSame(1, substr_count($server->log(), 'GET /version.txt'));

        foreach (array(array('block'), array(null, null, array('203.0.113.0/24'))) as $settings) {
            OutboundGuard::configure(...$settings);
            $this->assertFalse($system->getFileContents('Test', 'warning', $url));
            $this->assertSame(1, substr_count($server->log(), 'GET /version.txt'));
        }
    }

    // ===== SMTP =====

    private function certificates()
    {
        $ca = TestCertificates::make(array('cn' => 'Outbound Test CA', 'ca' => true));
        $files = array('ca' => $this->temp . '/ca.pem');
        file_put_contents($files['ca'], $ca['pem']);
        foreach (array('mail' => 'mail.test', 'other' => 'other.test') as $key => $name) {
            $leaf = TestCertificates::make(array('cn' => $name, 'san' => array('DNS.1 = ' . $name), 'signer' => $ca));
            $files[$key] = $this->temp . '/' . $key . '.pem';
            file_put_contents($files[$key], $leaf['pem'] . $leaf['key_pem']);
        }
        return $files;
    }

    private function smtp($host, $port, $protocol, $ca_file)
    {
        $mail = new PHPMailer();
        $mail->Timeout = 5;
        $mail->SMTPOptions = array('ssl' => array('cafile' => $ca_file, 'verify_peer' => true, 'verify_peer_name' => true));
        $smtp = $this->getMockBuilder(Smtp::class)->disableOriginalConstructor()->onlyMethods(array('getMailer'))->getMock();
        $smtp->method('getMailer')->willReturn($mail);
        $smtp->log = $this->createMock(Log::class);
        $smtp->format = new Format();
        $smtp->server = $host;
        $smtp->protocol = $protocol;
        $smtp->port = (string) $port;
        $smtp->email_address = 'smtp@example.invalid';
        $smtp->username = '';
        $smtp->password = '';
        return array($smtp, $mail);
    }

    // STARTTLS and SMTPS still check the certificate against the name the administrator entered, while PHPMailer's Host
    // holds the checked address, and a certificate for another name fails both, so verification is really on
    public function testSmtpVerifiesTheHostNameOnAPinnedConnection()
    {
        $files = $this->certificates();
        $this->resolve(array('mail.test' => array('127.0.0.1')));

        foreach (array('starttls' => 'tls', 'smtps' => 'ssl') as $mode => $protocol) {
            $good = $this->server('smtp', array('tls' => $mode, 'cert' => $files['mail']));
            list($smtp, $mail) = $this->smtp('mail.test', $good->port, $protocol, $files['ca']);
            $this->assertTrue($smtp->send('Test', 'to@example.invalid', 'reply@example.invalid', 'Subject', '<p>Hi</p>', 'Hi'), $mode);
            $this->assertSame('127.0.0.1', $mail->Host, $mode);
            $this->assertStringContainsString('delivered', $good->log(), $mode);

            $wrong = $this->server('smtp', array('tls' => $mode, 'cert' => $files['other']));
            list($smtp) = $this->smtp('mail.test', $wrong->port, $protocol, $files['ca']);
            $this->assertFalse($smtp->send('Test', 'to@example.invalid', 'reply@example.invalid', 'Subject', '<p>Hi</p>', 'Hi'), $mode);
            $this->assertSame('', $smtp->last_failure, $mode);
            $this->assertStringNotContainsString('delivered', $wrong->log(), $mode);
        }
    }

    // A send with a deadline (a notification's) reads each reply without blocking (DomainMOD\SmtpDeadline), over STARTTLS
    // and SMTPS as well as a plain connection, and still delivers
    public function testASendWithADeadlineDeliversOverTls()
    {
        $files = $this->certificates();
        $this->resolve(array('mail.test' => array('127.0.0.1')));
        foreach (array('starttls' => 'tls', 'smtps' => 'ssl') as $mode => $protocol) {
            $good = $this->server('smtp', array('tls' => $mode, 'cert' => $files['mail']));
            list($smtp) = $this->smtp('mail.test', $good->port, $protocol, $files['ca']);
            $this->assertTrue($smtp->send('Test', 'to@example.invalid', 'reply@example.invalid', 'Subject', '<p>Hi</p>', 'Hi', 10), $mode);
            $this->assertStringContainsString('delivered', $good->log(), $mode);
        }
    }

    // A relay whose reply to EHLO is far too long has its connection closed (DomainMOD\\SmtpDeadline), and that isn't a
    // connection, though PHPMailer counts a failed greeting as one without encryption or a sign-in: the next relay in
    // the list is tried, and its own good greeting counts (the flag is cleared for each connection), so the message goes
    // there, and the first relay gets just one connection (it counts them), not a second to send the message
    public function testARelayWhoseGreetingIsFarTooLongIsNotConnected()
    {
        $count_file = $this->temp . '/connections';
        $code = '$server = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($server, false), "\\n"; fflush(STDOUT); $n = 0;'
            . ' while ($c = @stream_socket_accept($server, 3)) { file_put_contents(' . var_export($count_file, true) . ', (string) ++$n);'
            . ' fwrite($c, "220 hi\\r\\n"); fgets($c); fwrite($c, str_repeat("250-" . str_repeat("x", 500) . "\\r\\n", 140) . "250 OK\\r\\n");'
            . ' stream_set_timeout($c, 1); while (($l = fgets($c)) !== false) fwrite($c, "550 refused\\r\\n"); fclose($c); }';
        $relay = proc_open(array(PHP_BINARY, '-r', $code), array(1 => array('pipe', 'w')), $pipes);
        $this->assertIsResource($relay);
        try {
            $port = (int) substr(strrchr(trim((string) fgets($pipes[1])), ':'), 1);
            $good = $this->server('smtp');
            $this->resolve(array('bad.test' => array('127.0.0.1'), 'good.test' => array('127.0.0.1')));
            list($smtp) = $this->smtp('bad.test:' . $port . ';good.test:' . $good->port, $port, '', '');
            $this->assertTrue($smtp->send('Test', 'to@example.invalid', 'reply@example.invalid', 'Subject', '<p>Hi</p>', 'Hi', 10));
            $this->assertStringContainsString('delivered', $good->log());
            $this->assertSame('1', (string) @file_get_contents($count_file));
        } finally {
            proc_terminate($relay);
            proc_close($relay);
        }
    }

    // A line a server sends in the same write as its reply to STARTTLS, before encryption starts, closes the connection,
    // so it's never read as if it came through TLS: with a deadline (notifications, through SmtpDeadline's own STARTTLS)
    // and without one. The same server without the extra line still takes the message both ways.
    public function testSmtpRefusesDataSentBeforeTlsStarts()
    {
        $files = $this->certificates();
        $this->resolve(array('mail.test' => array('127.0.0.1')));

        foreach (array('with a deadline' => 10, 'without one' => null) as $label => $timeout) {
            $good = $this->server('smtp', array('tls' => 'starttls', 'cert' => $files['mail']));
            list($smtp) = $this->smtp('mail.test', $good->port, 'tls', $files['ca']);
            $this->assertTrue($smtp->send('Test', 'to@example.invalid', 'reply@example.invalid', 'Subject', '<p>Hi</p>', 'Hi', $timeout), $label);
            $this->assertStringContainsString('delivered', $good->log(), $label);

            $injecting = $this->server('smtp', array('tls' => 'starttls', 'cert' => $files['mail'], 'inject' => "250 Injected\r\n"));
            list($smtp, $mail) = $this->smtp('mail.test', $injecting->port, 'tls', $files['ca']);
            $logged = null;
            $smtp->log->method('error')->willReturnCallback(function ($message, $extra) use (&$logged) {
                $logged = $extra['Error'] ?? '';
            });
            $this->assertFalse($smtp->send('Test', 'to@example.invalid', 'reply@example.invalid', 'Subject', '<p>Hi</p>', 'Hi', $timeout), $label);
            // Refused by the check itself, not by a TLS handshake that failed for some other reason
            $this->assertStringContainsString('STARTTLS command failed', (string) $logged, $label);
            $this->assertSame('Unexpected data received before TLS negotiation', $mail->getSMTPInstance()->getError()['detail'], $label);
            // Nothing more is said once the extra line has arrived: no EHLO over TLS, no message
            $after = strstr($injecting->log(), 'STARTTLS');
            $this->assertNotFalse($after, $label);
            $this->assertStringNotContainsString('EHLO', $after, $label);
            $this->assertStringNotContainsString('delivered', $after, $label);
        }
    }

    // A relay entered as localhost is pinned to 127.0.0.1 with opportunistic STARTTLS off, as PHPMailer decides for
    // localhost, so a local relay that sends today still sends
    public function testALocalhostRelayStillSendsWithoutStartTls()
    {
        $files = $this->certificates();
        $relay = $this->server('smtp', array('tls' => 'starttls', 'cert' => $files['other']));
        $this->resolve(array('localhost' => array('127.0.0.1')));

        list($smtp, $mail) = $this->smtp('localhost', $relay->port, '', $files['ca']);
        $this->assertTrue($smtp->send('Test', 'to@example.invalid', 'reply@example.invalid', 'Subject', '<p>Hi</p>', 'Hi'));
        $this->assertSame('127.0.0.1', $mail->Host);
        $this->assertFalse($mail->SMTPAutoTLS);
        $this->assertStringNotContainsString('STARTTLS', $relay->log());
        $this->assertStringContainsString('delivered', $relay->log());
    }

    // Without stream_socket_client(), plain SMTP is still pinned (PHPMailer's fsockopen() fallback), and TLS or SSL is
    // refused as a problem on this server
    public function testSmtpWithoutStreamSocketsRefusesOnlyTls()
    {
        $relay = $this->server('smtp');
        $this->resolve(array('relay.test' => array('127.0.0.1')));
        OutboundGuard::$test_stream_sockets = false;

        list($smtp) = $this->smtp('relay.test', $relay->port, '', $this->temp . '/none.pem');
        $this->assertTrue($smtp->send('Test', 'to@example.invalid', 'reply@example.invalid', 'Subject', '<p>Hi</p>', 'Hi'));

        foreach (array('tls', 'ssl') as $protocol) {
            list($smtp) = $this->smtp('relay.test', $relay->port, $protocol, $this->temp . '/none.pem');
            $this->assertFalse($smtp->send('Test', 'to@example.invalid', 'reply@example.invalid', 'Subject', '<p>Hi</p>', 'Hi'));
            $this->assertSame('local', $smtp->last_failure, $protocol);
        }

        // a saved tls:// entry with the protocol field set to none uses TLS too, so it's refused the same way
        list($smtp) = $this->smtp('tls://relay.test:' . $relay->port, $relay->port, '', $this->temp . '/none.pem');
        $this->assertFalse($smtp->send('Test', 'to@example.invalid', 'reply@example.invalid', 'Subject', '<p>Hi</p>', 'Hi'));
        $this->assertSame('local', $smtp->last_failure);
    }

} //@formatter:on
