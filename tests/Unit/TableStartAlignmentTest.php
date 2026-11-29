<?php
/**
 * /tests/Unit/TableStartAlignmentTest.php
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
 * Every DataTables list starts each column at the start edge, amounts, counts, and dates included (Greg's choice,
 * 2026-11-26), through the domainmod-table-start class and its rule in css/base.css. Only the Change History keeps its
 * own column alignment, so it doesn't take the class. The Domains, SSL Certificates, and Hosting Services lists centred
 * their dates and amounts, and the Watch List right-aligned Expiry and Registered, until they took it too (Greg's choice,
 * 2026-11-29).
 */
class TableStartAlignmentTest extends TestCase
{
    const OWN_ALIGNMENT = array('history-main');

    public function testEveryOtherListTakesTheSharedClass()
    {
        $root = dirname(__DIR__, 2);
        $checked = 0;
        foreach (glob($root . '/_includes/settings/*.inc.php') as $file) {
            $source = file_get_contents($file);
            if (strpos($source, 'domainmodTable(') === false) continue;
            $slug = basename($file, '.inc.php');
            $this->assertSame(1, preg_match("/^\\\$datatable_class = '([^']*)';/m", $source, $match), $slug);
            $classes = explode(' ', $match[1]);
            if (in_array($slug, self::OWN_ALIGNMENT, true)) {
                $this->assertNotContains('domainmod-table-start', $classes, $slug);
            } else {
                $this->assertContains('domainmod-table-start', $classes, $slug);
                $checked++;
            }
        }
        $this->assertGreaterThan(40, $checked);
    }

    // The lists that centred their dates and amounts no longer do
    public function testTheMainListsNoLongerCentreTheirColumns()
    {
        $root = dirname(__DIR__, 2);
        foreach (array('domains-main', 'ssl-main', 'hosting-main') as $slug) {
            $css = file_get_contents($root . '/css/datatables/' . $slug . '.css');
            $this->assertStringNotContainsString('justify-content: center', $css, $slug);
            $this->assertStringNotContainsString('text-align: center', $css, $slug);
        }
    }

    public function testTheSharedRuleOverridesDataTablesNumberAndDateAlignment()
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/css/base.css');
        $this->assertStringContainsString('table.dataTable.domainmod-table-start > :is(thead, tbody, tfoot) > tr > :is(.dt-type-numeric, .dt-type-date):not(.dt-center, .dt-right, .dt-head-center, .dt-head-right, .dt-body-center, .dt-body-right) {
    text-align: start;
}', $css);
        $this->assertStringContainsString('table.dataTable.domainmod-table-start > :is(thead, tfoot) > tr > :is(.dt-type-numeric, .dt-type-date) div:is(.dt-column-header, .dt-column-footer) {
    flex-direction: row;
}', $css);
        // Text headings start at the start edge too, so they sit over their values on right-to-left pages, apart from a
        // column given its own alignment
        $this->assertStringContainsString('table.dataTable.domainmod-table-start > :is(thead, tfoot) > tr > :is(th, td):not(.dt-center, .dt-right, .dt-head-center, .dt-head-right, .dt-body-center, .dt-body-right) {
    text-align: start;
}', $css);
    }

    public function testTheListsNoLongerRightAlignTheirNumbers()
    {
        $root = dirname(__DIR__, 2);
        foreach (array('assets/registrar-fees.php', 'assets/ssl-provider-fees.php', 'assets/hosting-fees.php',
                     'reporting/domains/tld-pricing.php', 'reporting/ssl/ssl-pricing.php', 'admin/dw/dw.php',
                     'classes/DomainMOD/HostingReport.php', 'classes/DomainMOD/DwDisplay.php') as $path) {
            $this->assertStringNotContainsString('text-end', file_get_contents($root . '/' . $path), $path);
        }
        // Upcoming Renewals' month table and the Dashboard's renewal month table start their columns too
        $reporting = file_get_contents($root . '/classes/DomainMOD/Reporting.php');
        foreach (array('renewalMonthsTable', 'renewalMonthsBothTable') as $method) {
            $start = strpos($reporting, 'public function ' . $method . '(');
            $this->assertNotFalse($start, $method);
            $next = strpos($reporting, "\n    public function ", $start + 1);
            $body = $next === false ? substr($reporting, $start) : substr($reporting, $start, $next - $start);
            $this->assertStringNotContainsString('text-end', $body, $method);
        }
    }

    public function testTheDataWarehouseTablesSort()
    {
        $root = dirname(__DIR__, 2);
        foreach (array('domains-edit', 'dw-main', 'reporting-dw-potential-problems') as $slug) {
            $settings = file_get_contents($root . '/_includes/settings/' . $slug . '.inc.php');
            $this->assertStringNotContainsString('"ordering": false', $settings, $slug);
        }
        // The Data Warehouse servers table keeps its All servers totals in the footer, as All Costs does, so sorting
        // never moves them, and sorts Last Build by Unix time
        $dw = file_get_contents($root . '/admin/dw/dw.php');
        $this->assertGreaterThan(strpos($dw, '</tbody>'), strpos($dw, "_('All servers')"));
        $this->assertStringContainsString('<tfoot>', $dw);
        $this->assertStringContainsString("(int) strtotime(\$server->build_start_time . ' UTC')", $dw);
        // All Costs' Month view keeps its date order, so it's the one table left unsortable
        $this->assertStringContainsString('"ordering": false', file_get_contents($root . '/_includes/settings/reporting-all-costs.inc.php'));
    }
}
