<?php
/**
 * /tests/Unit/UpdateVersionOrderTest.php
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

use DomainMOD\ChangeHistory;
use PHPUnit\Framework\TestCase;

/*
 * The database update (_includes/update.inc.php) compares versions as strings. From 5.0.0, a zero minor or patch is 0
 * and any other is two digits (5.0.0, 5.0.01, 5.01.0), so string order still matches version_compare().
 */
class UpdateVersionOrderTest extends TestCase
{
    const VERSIONS = array('4.24.02', '4.27.0', '5.0.0', '5.0.01', '5.01.0', '5.01.01', '5.10.0');

    public function testTheUpdateComparesVersionsAsStrings()
    {
        $update = file_get_contents(DIR_ROOT . '/_includes/update.inc.php');
        $this->assertStringContainsString('if ($current_db_version < SOFTWARE_VERSION) {', $update);
        $this->assertStringContainsString("if (\$current_db_version >= '4.24.02') {", $update);
        $this->assertStringContainsString('} elseif ($current_db_version > SOFTWARE_VERSION) {', $update);
    }

    public function testStringOrderMatchesVersionCompare()
    {
        foreach (self::VERSIONS as $a) {
            foreach (self::VERSIONS as $b) {
                $numeric = version_compare($a, $b);
                $this->assertSame($numeric < 0, $a < $b, "$a < $b");
                $this->assertSame($numeric > 0, $a > $b, "$a > $b");
                $this->assertSame($numeric >= 0, $a >= $b, "$a >= $b");
            }
        }
    }

    public function testFiveZeroZeroHasTheBackupTablesOfItsRelease()
    {
        $tables = ChangeHistory::backupTables('5.0.0');
        $this->assertNotNull($tables);
        $this->assertContains('domain_hosting_services', $tables);
        $this->assertContains('domain_hosting_services', ChangeHistory::backupTables('5.0.01'));
        $this->assertContains('domain_hosting_services', ChangeHistory::backupTables('5.01.0'));
        $this->assertNotContains('domain_hosting_services', ChangeHistory::backupTables('4.27.0'));
    }
} //@formatter:on
