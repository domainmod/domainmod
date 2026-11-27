<?php
/**
 * /tests/Unit/SignInVersionCheckTest.php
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

use DomainMOD\System;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\TestCase;

/*
 * Sign-in checks GitHub for a new version only while the Check For New Version task is on, so turning the task off
 * stops every automatic call to GitHub (found by the "What DomainMOD Sends" audit)
 */
class SignInVersionCheckTest extends TestCase
{
    private function system($active)
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        if ($active !== false) {
            $pdo->exec("CREATE TABLE scheduler (slug TEXT NOT NULL, active TEXT NOT NULL)");
            $pdo->exec("INSERT INTO scheduler VALUES ('domain-queue', '1')");
            if ($active !== null) $pdo->exec("INSERT INTO scheduler VALUES ('check-new-version', '" . $active . "')");
        }
        return Instance::withoutConstructor(System::class, array('deeb' => (object) array('cnxx' => $pdo)));
    }

    public function testOnlyAnActiveTaskTurnsTheCheckOn()
    {
        $this->assertTrue($this->system('1')->versionCheckIsOn());
        $this->assertFalse($this->system('0')->versionCheckIsOn());
        $this->assertFalse($this->system(null)->versionCheckIsOn(), 'no task row');
        $this->assertFalse($this->system(false)->versionCheckIsOn(), 'no scheduler table');
    }

    public function testSignInChecksOnlyWhileTheTaskIsOn()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/checks.php');
        $this->assertStringContainsString('if ($system->versionCheckIsOn()) $system->checkVersion(SOFTWARE_VERSION);', $source);
        $this->assertSame(1, substr_count($source, 'checkVersion('));
    }
}
