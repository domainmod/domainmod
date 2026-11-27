<?php
/**
 * /tests/Unit/QueueSslSwitchTest.php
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

use DomainMOD\SslFind;
use PHPUnit\Framework\TestCase;

/*
 * While Find Missing SSL Certificates is on, the Domain Queue's "Also import each domain's SSL certificate" switch
 * starts off and its help says the task finds these certificates too (Greg's choice, 2026-11-27)
 */
class QueueSslSwitchTest extends TestCase
{
    const PAGES = array('queue/add/step-two/index.php', 'queue/add/rdap.php');

    protected function setUp(): void
    {
        if (!defined('DIR_TEMP')) define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-queue-ssl-switch-' . bin2hex(random_bytes(4)));
        if (!is_dir(DIR_TEMP)) mkdir(DIR_TEMP, 0700, true);
        SslFind::resetReady();
    }

    protected function tearDown(): void
    {
        @unlink(DIR_TEMP . '/' . SslFind::TIME_LIMIT_FLAG);
        SslFind::resetReady();
    }

    // Marks the task ready for this connection, as isReady() would once the 4.28.0 tables are there
    private function ready(\PDO $pdo)
    {
        $ready = new \ReflectionProperty(SslFind::class, 'ready');
        $ready->setValue(null, array(spl_object_id($pdo) => true));
    }

    private function pdo($active)
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        if ($active !== false) {
            $pdo->exec("CREATE TABLE scheduler (slug TEXT NOT NULL, active TEXT NOT NULL)");
            if ($active !== null) $pdo->exec("INSERT INTO scheduler VALUES ('ssl-find', '" . $active . "')");
        }
        return $pdo;
    }

    public function testTheTaskCountsAsOffUnlessItsRowIsActive()
    {
        $this->assertFalse(SslFind::isOn($this->pdo('0')));
        $this->assertFalse(SslFind::isOn($this->pdo(null)), 'no task row');
        $this->assertFalse(SslFind::isOn($this->pdo(false)), 'no scheduler table');
    }

    // On only as cron.php runs it: an active row ('1'), a ready task, and no time limit note
    public function testTheTaskCountsAsOnOnlyWhenCronWouldRunIt()
    {
        $pdo = $this->pdo('1');
        $this->ready($pdo);
        $this->assertTrue(SslFind::isOn($pdo));

        SslFind::noteTimeLimit(true);
        $this->assertFalse(SslFind::isOn($pdo), 'cron.php left it out for the time limit');
        SslFind::noteTimeLimit(false);
        $this->assertTrue(SslFind::isOn($pdo));

        $other = $this->pdo('2');
        $this->ready($other);
        $this->assertFalse(SslFind::isOn($other), 'cron.php only runs active = 1');

        $not_ready = $this->pdo('1');
        $ready = new \ReflectionProperty(SslFind::class, 'ready');
        $ready->setValue(null, array(spl_object_id($not_ready) => false));
        $this->assertFalse(SslFind::isOn($not_ready), 'not ready');
    }

    public function testBothPagesStartTheSwitchOffAndSaySoWhileTheTaskIsOn()
    {
        foreach (self::PAGES as $page) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
            $this->assertStringContainsString('$ssl_find_on = $ssl_queue_available && DomainMOD\SslFind::isOn();', $source, $page);
            $this->assertStringContainsString("(int) isset(\$_POST['new_import_ssl']) : (\$ssl_find_on ? 0 : 1);", $source, $page);
            $this->assertStringContainsString("if (\$ssl_find_on) \$ssl_switch_help .= ' ' . _(\"Find Missing SSL Certificates is on, so it also looks for the certificates of the domains you import over its next runs.\");", $source, $page);
            $this->assertLessThan(strpos($source, '$new_import_ssl = '), strpos($source, '$ssl_find_on = '), $page . ': worked out before the default');
            $this->assertStringContainsString("echo \$form->showSwitch(_(\"Also import each domain's SSL certificate\"), \$ssl_switch_help, 'new_import_ssl', \$new_import_ssl,", $source, $page . ': the switch shows that help and default');
            $this->assertLessThan(strpos($source, "echo \$form->showSwitch(_(\"Also import each domain's SSL certificate\")"), strpos($source, 'if ($ssl_find_on) $ssl_switch_help .='), $page . ': the sentence is added before the switch shows');
        }
    }

} //@formatter:on
