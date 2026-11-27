<?php
/**
 * /tests/Unit/AssetsFeeTilesTest.php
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

class AssetsFeeTilesTest extends TestCase
{
    // The Assets page's fee tiles count every fee (COUNT(*) on each fees table), so each opens its report's View All
    // (?all=1), which lists every fee, rather than the default view of only the fees in use, so the counts match
    public function testEachFeeTileOpensTheViewThatListsEveryFee(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/assets/index.php');
        foreach (array('fees' => '/reporting/domains/registrar-fees.php', 'hosting_fees' => '/reporting/hosting/provider-fees.php',
                     'ssl_fees' => '/reporting/ssl/provider-fees.php') as $table => $report) {
            $this->assertStringContainsString("SELECT '" . $table . "', COUNT(*) FROM " . $table . ' AS a', $source, $table);
            $this->assertStringContainsString("landingTile('" . $report . "?all=1'", $source, $report);
            $this->assertStringNotContainsString("landingTile('" . $report . "'", $source, $report);
        }
    }
}
