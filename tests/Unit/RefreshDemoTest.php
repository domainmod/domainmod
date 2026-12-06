<?php
/**
 * /tests/Unit/RefreshDemoTest.php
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

use DomainMOD\DomainRefresh;
use DomainMOD\SslRefresh;
use DomainMOD\Tests\Support\FakeDatabase;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/*
 * Refresh on the demo (5.01.0 small fixes): the Refresh buttons on Edit Domain and Edit SSL Certificate made live RDAP
 * and WHOIS lookups for any demo visitor, and a registrar API call when the account had a key, while cron.php and the
 * Task Scheduler's Run Now already make none there. Both refreshes now refuse before they read or look anything up.
 * DEMO_INSTALLATION is a constant, so each test runs in its own process.
 */
class RefreshDemoTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testADomainRefreshIsRefusedOnTheDemo()
    {
        define('DEMO_INSTALLATION', true);
        $pdo = new FakeDatabase();
        $refresh = Instance::withoutConstructor(DomainRefresh::class, array('deeb' => (object) array('cnxx' => $pdo)));
        $called = false;

        $result = $refresh->refresh(7, 1, function () use (&$called) { $called = true; });

        $message = "Domains can't be refreshed on the demo.";
        $this->assertSame(array(false, array($message), array('summary' => $message, 'reasons' => array(), 'changes' => array(),
            'notes' => array())), $result);
        $this->assertFalse($called, 'no lookup starts');
        $this->assertSame(array(), $pdo->queries, 'nothing is read or recorded');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testACertificateRefreshIsRefusedOnTheDemo()
    {
        define('DEMO_INSTALLATION', true);
        $pdo = new FakeDatabase();
        $refresh = Instance::withoutConstructor(SslRefresh::class, array('deeb' => (object) array('cnxx' => $pdo)));
        $called = false;

        $result = $refresh->refresh(7, 1, 'www.example.com', 3, function () use (&$called) { $called = true; });

        $message = "SSL certificates can't be refreshed on the demo.";
        $this->assertSame(array(false, array($message), array('summary' => $message, 'reasons' => array(), 'changes' => array(),
            'notes' => array())), $result);
        $this->assertFalse($called, 'no lookup starts');
        $this->assertSame(array(), $pdo->queries, 'nothing is read or recorded');
    }

    // Outside the demo, the check is the first thing each refresh does, so nothing else runs before it
    public function testTheDemoCheckComesFirst()
    {
        $root = dirname(__DIR__, 2);
        foreach (array('DomainRefresh' => 'public function refresh($domain_id, $user_id, ?callable $before_lookup = null)',
                     'SslRefresh' => 'public function refresh($ssl_id, $user_id, $expected_name, $expected_domain_id, ?callable $before_lookup = null)') as $class => $signature) {
            $source = file_get_contents($root . '/classes/DomainMOD/' . $class . '.php');
            $start = strpos($source, $signature);
            $this->assertNotFalse($start, $class);
            $demo = strpos($source, "if (defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true) {", $start);
            $this->assertNotFalse($demo, $class);
            $body = substr($source, $start, $demo - $start);
            $this->assertStringNotContainsString('$this->', str_replace('$this->history_user_id = (int) $user_id;', '', $body), $class);
        }
    }

} //@formatter:on
