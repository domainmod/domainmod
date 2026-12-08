<?php
/**
 * /tests/Unit/OutboundSourceTest.php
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

use PHPUnit\Framework\TestCase;

/*
 * Checks on the source that keep every outbound request behind OutboundGuard: no other class keeps its own address
 * list, every request path passes its rule (and the Data Warehouse's checked destination reaches its first request),
 * every curl_exec() outside HttpClient::exec() reads the handle's refusal first, the pages check before they save, and
 * no refusal message or log entry prints a resolved address.
 */
class OutboundSourceTest extends TestCase
{
    private function source($path)
    {
        $source = file_get_contents(DIR_ROOT . '/' . $path);
        $this->assertNotFalse($source, $path);
        return $source;
    }

    // Where $needle is in $haystack, failing the test when it isn't there, so an ordering check can't pass on a miss
    private function at($haystack, $needle)
    {
        $position = strpos($haystack, $needle);
        $this->assertNotFalse($position, $needle);
        return $position;
    }

    // The text of one method, from its declaration to the next one
    private function method($path, $name)
    {
        $source = $this->source($path);
        $this->assertSame(1, preg_match('/function ' . preg_quote($name, '/') . '\(.*?(?=\n    (?:public|protected|private) (?:static )?function |\n} \/\/@formatter:on)/s', $source, $match), $name);
        return $match[0];
    }

    public function testNoOtherClassDefinesAnAddressList()
    {
        foreach (glob(DIR_ROOT . '/classes/DomainMOD/*.php') as $file) {
            if (basename($file) === 'OutboundGuard.php') continue;
            $source = file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression("#'[0-9]{1,3}(\.[0-9]{1,3}){3}/[0-9]{1,2}'#", $source, basename($file));
            $this->assertDoesNotMatchRegularExpression("#'[0-9a-f]{0,4}(:[0-9a-f]{0,4}){1,7}/[0-9]{1,3}'#i", $source, basename($file));
        }
        $this->assertStringNotContainsString('denied_ipv6', $this->source('classes/DomainMOD/SslLookup.php'));
    }

    public function testEveryRequestPathPassesItsRule()
    {
        $this->assertMatchesRegularExpression('/HttpClient::init\(\$query, 10, 60, \(int\) \$verify_ssl === 1, \$protocol === \'http\', OutboundGuard::ADMIN_DW, \$destination\)/',
            $this->method('classes/DomainMOD/DwBuild.php', 'apiGet'));
        $this->assertMatchesRegularExpression('/HttpClient::init\(\$url, 5, 15, true, false, OutboundGuard::ADMIN_SSO\)/',
            $this->method('classes/DomainMOD/Sso.php', 'fetch'));
        $fetch = $this->method('classes/DomainMOD/Rdap.php', 'fetch');
        $this->assertStringContainsString('OutboundGuard::check($host, 443, OutboundGuard::PUBLIC, $deadline)', $fetch);
        $this->assertStringContainsString('false, OutboundGuard::PUBLIC, $destination)', $fetch);
        $this->assertStringNotContainsString('CURLOPT_RESOLVE', $fetch);
        $this->assertStringContainsString('OutboundGuard::check($server, self::PORT, OutboundGuard::PUBLIC, $deadline)',
            $this->method('classes/DomainMOD/Whois.php', 'query'));
        $this->assertStringContainsString('OutboundGuard::check($ascii_host, self::PORT, OutboundGuard::PUBLIC, $deadline',
            $this->method('classes/DomainMOD/SslLookup.php', 'resolve'));
        $this->assertStringContainsString('OutboundGuard::check($entry[\'host\'], $entry[\'port\'], OutboundGuard::ADMIN_SMTP, $deadline)',
            $this->method('classes/DomainMOD/Smtp.php', 'destinations'));

        // every other HttpClient::init() caller gets FIXED, the default, which init() guards whenever it has to
        $this->assertStringContainsString('$rule = OutboundGuard::FIXED', $this->method('classes/DomainMOD/HttpClient.php', 'init'));
    }

    // The destination DwBuild::buildResult() checked reaches the first request with no step dropping it
    public function testTheDataWarehouseChecksBeforeDroppingAndPassesTheDestinationOn()
    {
        $build = $this->method('classes/DomainMOD/DwBuild.php', 'buildResult');
        $this->assertLessThan($this->at($build, '$this->dropDwTables();'), $this->at($build, '$row->destination = self::checkServer($row);'));
        $this->assertLessThan($this->at($build, '$this->dropDwTables();'), $this->at($build, "return self::withParts(array('status' => 'refused', 'case' => 'refused', 'names' => \$refused_servers));"));
        $this->assertLessThan($this->at($build, '$this->dropDwTables();'), $this->at($build, 'OutboundGuard::curlTooOld()'));
        $this->assertStringContainsString('$servers->processEachServer($result)', $build);

        $servers = $this->method('classes/DomainMOD/DwServers.php', 'processEachServer');
        $this->assertStringContainsString('$destination = $row->destination ?? DwBuild::checkServer($row);', $servers);
        $this->assertStringContainsString('$row->api_token, $row->hash, $row->verify_ssl, $destination);', $servers);
        $this->assertStringContainsString('return $this->apiGet($api_call, $host, $protocol, $port, $username, $api_token, $hash, $verify_ssl, $destination);',
            $this->method('classes/DomainMOD/DwBuild.php', 'apiCall'));
        $this->assertStringContainsString('if (DwBuild::lastRefusal() !== null) return false;', $this->method('classes/DomainMOD/DwZones.php', 'processEachZone'));
    }

    // Every curl_exec() in classes/ is inside HttpClient::exec() or comes after a check of the handle's refusal
    public function testEveryCurlExecReadsItsRefusalFirst()
    {
        foreach (glob(DIR_ROOT . '/classes/DomainMOD/*.php') as $file) {
            $source = file_get_contents($file);
            // the calls themselves (comments mention it too)
            preg_match_all('/=\s*curl_exec\(/', $source, $calls, PREG_OFFSET_CAPTURE);
            foreach ($calls[0] as $call) {
                $at = $call[1];
                if (basename($file) === 'HttpClient.php') {
                    $this->assertCount(1, $calls[0], 'HttpClient');
                    $this->assertMatchesRegularExpression('/=\s*curl_exec\(/', $this->method('classes/DomainMOD/HttpClient.php', 'exec'));
                    continue;
                }
                // For Sale publishing's FTPS requests set the guard's options on every request, and read the
                // connected-address check's refusal straight after (see ForSalePublishFtps)
                if (basename($file) === 'ForSalePublishFtps.php') {
                    $this->assertCount(1, $calls[0], 'ForSalePublishFtps');
                    $request = $this->method('classes/DomainMOD/ForSalePublishFtps.php', 'request');
                    $this->assertNotFalse(strpos($request, '$this->guard($handle);'));
                    $this->assertNotFalse(strpos($request, 'if ($this->pin_refused)'));
                    // ...which the connected-address check sets, whenever libcurl has it
                    $guard = $this->method('classes/DomainMOD/ForSalePublishFtps.php', 'guard');
                    foreach (array('$refused = &$this->pin_refused;', 'curl_setopt($handle, CURLOPT_PREREQFUNCTION,', '$refused = true;',
                                 'return CURL_PREREQFUNC_ABORT;') as $needle) {
                        $this->assertStringContainsString($needle, $guard);
                    }
                    $this->assertLessThan(strpos($request, 'curl_exec('), strpos($request, '$this->guard($handle);'));
                    $this->assertLessThan(strpos($request, 'if ($this->pin_refused)'), strpos($request, 'curl_exec('));
                    continue;
                }
                $before = substr($source, max(0, $at - 600), 600);
                $this->assertStringContainsString('HttpClient::refusal($handle) !== null', $before, basename($file));
                $after = substr($source, $at, 600);
                $this->assertStringContainsString('HttpClient::refusal($handle) !== null', $after, basename($file));
            }
        }
    }

    // Refusals are logged with the service, the reason, or the cause, never the destination's address
    public function testRefusalLogsNeverNameAnAddress()
    {
        $log = $this->method('classes/DomainMOD/HttpClient.php', 'logDestinationRefusal');
        $this->assertStringNotContainsString('->addresses', $log);
        $this->assertStringNotContainsString('->host', $log);
        foreach (array('classes/DomainMOD/Rdap.php' => 'refusedLocally', 'classes/DomainMOD/WatchCheck.php' => 'localAnswer') as $path => $name) {
            $this->assertStringNotContainsString('->addresses', $this->method($path, $name));
        }
        $this->assertStringNotContainsString('->addresses', $this->method('classes/DomainMOD/Smtp.php', 'destinations'));
        $this->assertStringNotContainsString('curl_error(', $this->method('classes/DomainMOD/Smtp.php', 'send'));
    }

    // The save pages check before they start their transaction, and only save once the checks have passed
    public function testThePagesCheckBeforeSaving()
    {
        foreach (array('admin/dw/add-server.php', 'admin/dw/edit-server.php') as $page) {
            $source = $this->source($page);
            $this->assertLessThan($this->at($source, '$pdo->beginTransaction();'), $this->at($source, 'OutboundGuard::saveCheck($new_host_text, $port_valid ? $new_port : null,'), $page);
            $this->assertStringContainsString('OutboundGuard::portFromText($new_port_text)', $source, $page);
            $this->assertStringContainsString('$destination_ok', $source, $page);
            $this->assertStringContainsString('if ($destination_warning !== \'\')', $source, $page);
        }
        $this->assertMatchesRegularExpression('/if \(\$destination_ok && \$credential_error === \'\'/', $this->source('admin/dw/add-server.php'));
        // the host is checked even when the port or protocol isn't valid (on the host alone when the port isn't), and the save
        // stays blocked
        foreach (array('admin/dw/add-server.php', 'admin/dw/edit-server.php') as $page) {
            $source = $this->source($page);
            $this->assertStringContainsString("if (\$new_host_text !== '') {", $source, $page);
            $this->assertStringContainsString('saveCheck($new_host_text, $port_valid ? $new_port : null,', $source, $page);
            $this->assertStringContainsString('$destination_ok = $destination_ok && $destination_check[\'host_error\'] === \'\'', $source, $page);
        }
        // a new server's port starts at 2087, and an edited one keeps its stored port
        $this->assertStringContainsString("if (\$_SERVER['REQUEST_METHOD'] != 'POST') \$new_port = 2087;", $this->source('admin/dw/add-server.php'));
        $this->assertStringNotContainsString('= 2087;', $this->source('admin/dw/edit-server.php'));
        $this->assertMatchesRegularExpression('/if \(!\$destination_ok \|\| \$new_name == ""/', $this->source('admin/dw/edit-server.php'));

        $settings = $this->source('admin/settings/index.php');
        $this->assertLessThan($this->at($settings, '!$smtp_sign_in_unencrypted && $smtp_ok) {'), $this->at($settings, 'OutboundGuard::saveCheck($new_smtp_server_text, $smtp_port, DomainMOD\\OutboundGuard::ADMIN_SMTP, 255)'));
        $this->assertStringContainsString("_('Enter a single host name or IP address. Use the separate fields for the protocol and port.')", $settings);
        $this->assertStringContainsString("if (\$smtp_warning !== '')", $settings);
        // the SMTP server is checked even when its port isn't valid, and the save stays blocked
        $this->assertStringContainsString("} elseif (\$smtp_checks_run) {", $settings);
        $this->assertStringContainsString("\$smtp_entry_port = (\$smtp_entry['port'] >= 1 && \$smtp_entry['port'] <= 65535) ? \$smtp_entry['port']", $settings);
        $this->assertStringContainsString("\$smtp_ok = \$smtp_ok && \$smtp_check['host_error'] === ''", $settings);
        // a changed server that isn't a host at all is refused even with SMTP off
        $this->assertLessThan($this->at($settings, "} elseif (strlen(\$smtp_host) > 255) {"), $this->at($settings, "if (\$smtp_host_problem !== '') {"));
    }

    public function testTheResultsAreShownAndLogged()
    {
        // cron.php logs a refused or unreadable build, and Run Now shows every failed build's message (both through
        // DomainMOD\DataWarehouseTask)
        $task = $this->source('classes/DomainMOD/DataWarehouseTask.php');
        $this->assertStringContainsString("!\$context->runNow() && (\$dw_result['status'] === 'unreadable' || \$dw_result['status'] === 'refused')", $task);
        $this->assertStringContainsString("if (\$result->isFailed()) return array(array('danger', \$dw_result['message']));", $task);
        $dw = $this->source('admin/dw/dw.php');
        foreach (array("'skipped' => array(_('Skipped')", "'stopped' => array(_('Stopped')", "'incomplete' => array(_('Incomplete')") as $label) {
            $this->assertStringContainsString($label, $dw);
        }
        $test_email = $this->source('admin/tools/send-test-email.php');
        $this->assertStringContainsString("couldn't send the test email because the SMTP server's address or port isn't allowed.", $test_email);
        $this->assertStringContainsString("couldn't send the test email because of a problem on this server.", $test_email);
    }

    // A lookup a problem on this server stopped (guard_error) holds a certificate or a discovery candidate rather than
    // counting as a failed or finished check
    public function testGuardErrorsAreHeld()
    {
        $this->assertStringContainsString("if (\$code === 'deferred' || \$code === 'guard_error') {",
            $this->method('classes/DomainMOD/SslRefresh.php', 'refreshCertificate'));
        // the subdomain path writes the same hold as a deferral
        $subdomain = $this->method('classes/DomainMOD/SslFind.php', 'findSubdomain');
        $this->assertLessThan($this->at($subdomain, "array('hold_until' => self::stamp(time() + self::HOLD))"),
            $this->at($subdomain, "if (\$code === 'deferred' || \$code === 'guard_error') {"));
    }

    // Single sign-on's key set goes through the guarded fetch, and its refusal gets the key set's own message
    public function testTheKeySetIsFetchedThroughTheGuard()
    {
        $unit = $this->method('classes/DomainMOD/Sso.php', 'fetchUnit');
        $keys = $this->at($unit, "\$answer = self::fetch(\$doc['jwks_uri'], 'Single Sign-On keys');");
        $this->assertLessThan($this->at($unit, "_(\"The address of the provider's signing keys isn't allowed on this server.\")"), $keys);
        $this->assertSame(2, substr_count($unit, 'self::fetch('));
    }

    // With private hosts blocked, the Domain Queue makes no reverse DNS query for an address that isn't public
    public function testTheDomainQueueSkipsReverseDnsForInternalAddresses()
    {
        $queue = $this->method('classes/DomainMOD/DomainQueue.php', 'updateIp');
        $this->assertLessThan($this->at($queue, 'gethostbyaddr('), $this->at($queue, '(OutboundGuard::blocksPrivate() && !OutboundGuard::isPublicAddress($live_ip))'));
    }

    // The settings are optional, commented-out lines, and read from config.inc.php only, never the environment
    public function testTheSettingsAreOptionalConfigLines()
    {
        $sample = $this->source('_includes/config.SAMPLE.inc.php');
        $this->assertStringContainsString("// \$private_hosts = 'allow'; // allow (the default, also when it's empty) or block", $sample);
        $this->assertStringContainsString("// \$private_host_exceptions = array(", $sample);
        $this->assertStringContainsString("// \$blocked_ranges = array(", $sample);
        $this->assertDoesNotMatchRegularExpression('/^\$(private_hosts|private_host_exceptions|blocked_ranges)\s*=/m', $sample);

        $software = $this->source('_includes/software.inc.php');
        foreach (array('PRIVATE_HOSTS', 'PRIVATE_HOST_EXCEPTIONS', 'BLOCKED_RANGES') as $constant) {
            $this->assertStringContainsString("define('" . $constant . "'", $software);
        }
        $this->assertStringNotContainsString('getenv(', $this->source('classes/DomainMOD/OutboundGuard.php'));
        $this->assertStringNotContainsString('getenv(', $software);
    }

} //@formatter:on
