<?php
/**
 * /tests/Unit/DwAccountsExportColumnsTest.php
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

class DwAccountsExportColumnsTest extends TestCase
{
    // A dw_accounts table made before the email rate limit columns were added doesn't have them, and CREATE TABLE IF
    // NOT EXISTS keeps it, so the export reads them with a fallback instead of logging a warning on every row
    public function testTheLaterColumnsAreReadWithAFallback(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/admin/dw/list-accounts.php');
        foreach (array('max_email_per_hour', 'max_defer_fail_percentage', 'min_defer_fail_to_trigger_protection') as $column) {
            $this->assertStringContainsString('$row->' . $column . " ?? '',", $source, $column);
            $this->assertSame(0, preg_match('/\$row->' . $column . ',/', $source), $column . ' read without a fallback');
        }
    }

    public function testAMissingColumnBecomesAnEmptyCell(): void
    {
        $row = (object) array('suspendtime' => '0');
        $this->assertSame(array('0', ''), array($row->suspendtime, $row->max_email_per_hour ?? ''));
    }
}
