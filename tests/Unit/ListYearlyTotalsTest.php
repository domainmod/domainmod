<?php
/**
 * /tests/Unit/ListYearlyTotalsTest.php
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
 * The Domains and SSL Certificates lists say what their total is, as Hosting does: a Total Yearly Cost, and an Average
 * Monthly Cost worked out from it with Hosting::averageMonthlyCost(), on the page, in the export, and (for domains) in a
 * segment's summary (Greg's choice, 2026-11-27)
 */
class ListYearlyTotalsTest extends TestCase
{
    public function testDomainsAndSslShowTheYearlyTotalAndTheMonthlyAverage()
    {
        foreach (array('domains/index.php' => 2, 'ssl/index.php' => 1) as $page => $exports) {
            $source = file_get_contents(DIR_ROOT . '/' . $page);
            $this->assertStringNotContainsString("_('Total Cost')", $source, $page);
            $this->assertStringContainsString("DomainMOD\\Hosting::averageMonthlyCost(\$list_totals->grand_total)", $source, $page);
            $this->assertStringContainsString("DomainMOD\\Hosting::averageMonthlyCost(\$export_totals->grand_total)", $source, $page);
            $this->assertSame($exports, substr_count($source, "_('Average Monthly Cost') . ':',"), $page);
            // Each export row holds the monthly amount and is written to the file
            $this->assertSame($exports, preg_match_all("~_\\('Average Monthly Cost'\\) \\. ':',\\s+\\\$average_monthly,\\s+\\\$_SESSION\\['s_default_currency'\\]\\s+\\);\\s+\\\$export->writeRow\\(\\\$export_file, \\\$row_contents\\);~", $source), $page);
            $this->assertSame(1, substr_count($source, "<strong><?php echo _('Average Monthly Cost'); ?>:</strong> <?php echo htmlentities(\$average_monthly, ENT_QUOTES, 'UTF-8'); ?>"), $page);
            $this->assertLessThan(strpos($source, "<strong><?php echo _('Average Monthly Cost')"), strpos($source, "<strong><?php echo _('Total Yearly Cost')"), $page);
        }
        $domains = file_get_contents(DIR_ROOT . '/domains/index.php');
        $this->assertStringContainsString("array('label' => _('Average Monthly Cost'), 'value' => \$average_monthly . ' ' . \$_SESSION['s_default_currency'],", $domains);
    }
} //@formatter:on
