<?php
/**
 * /tests/Unit/FeesReportTablesTest.php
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

use DomainMOD\Reporting;
use PHPUnit\Framework\TestCase;

/*
 * The three fees reports (Domain Fees, Hosting Fees, and SSL Fees): their tables sort on every column but the details
 * column, opening by registrar or provider, with the repeated names muted only while that's the sort column. Every
 * column is left-aligned, amounts, counts, and dates sort by their values, and the number of items using each fee is
 * read once rather than once per row.
 */
class FeesReportTablesTest extends TestCase
{
    // Each report's page and its slug, with the columns its Registrar or Provider column (column 0) sorts by
    const REPORTS = array(
        'reporting/domains/registrar-fees.php' => array('reporting-domain-fees', '0, 1'),
        'reporting/hosting/provider-fees.php' => array('reporting-hosting-fees', '0, 1, 2'),
        'reporting/ssl/provider-fees.php' => array('reporting-ssl-fees', '0, 1'));

    protected function read($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    public function testEachTableSortsAndMutesRepeatsOnlyWhileGroupedByItsFirstColumn()
    {
        foreach (self::REPORTS as $page => $report) {
            list($slug, $columns) = $report;
            $settings = $this->read('_includes/settings/' . $slug . '.inc.php');
            $this->assertStringContainsString('"ordering": true', $settings, $slug);
            $this->assertStringNotContainsString('"ordering": false', $settings, $slug);
            // The name column (column 0) sorts by the name, then the next columns
            $this->assertMatchesRegularExpression('/orderData: \[ ' . preg_quote($columns, '/') . ' \],\s+targets:\s+0\s/', $settings, $slug);
            $order = implode(', ', array_map(function ($column) {
                return '[ ' . trim($column) . ', "asc" ]';
            }, explode(',', $columns)));
            $this->assertStringContainsString('"order": [ ' . $order . ' ]', $settings, $slug);
            // The dense list style has no details column, so the group's name is column 0
            $this->assertStringNotContainsString('"control"', $settings, $slug);
            $this->assertStringContainsString('domainmodMuteRepeats(this.api(), 0);', $settings, $slug);
            // The page names each row's group for the muting, and still mutes the repeats itself for when JavaScript is off
            $source = $this->read($page);
            $this->assertStringContainsString('<td data-group="<?php echo (int) $row->id; ?>">', $source, $page);
            $this->assertStringContainsString("' class=\"text-body-secondary\"'", $source, $page);
        }
        $script = $this->read('js/datatables.js');
        $this->assertStringContainsString('function domainmodMuteRepeats(api, column)', $script);
        $this->assertStringContainsString("order[0][0] === column", $script);
    }

    public function testEveryColumnIsLeftAligned()
    {
        // The shared rule in css/base.css, which every table with the domainmod-table-start class follows
        $css = $this->read('css/base.css');
        $this->assertStringContainsString('table.dataTable.domainmod-table-start > :is(thead, tbody, tfoot) > tr > :is(.dt-type-numeric, .dt-type-date):not(.dt-center, .dt-right, .dt-head-center, .dt-head-right, .dt-body-center, .dt-body-right) {
    text-align: start;
}', $css);
        foreach (self::REPORTS as $report) {
            $this->assertStringContainsString('domainmod-table-start', $this->read('_includes/settings/' . $report[0] . '.inc.php'), $report[0]);
        }
    }

    public function testAmountsCountsAndDatesSortByTheirValues()
    {
        foreach (array_keys(self::REPORTS) as $page) {
            $source = $this->read($page);
            foreach (array('initial_fee', 'renewal_fee', 'misc_fee') as $fee) {
                $this->assertStringContainsString('<td data-order="<?php echo (float) $row->' . $fee . '; ?>">', $source, $page . ' ' . $fee);
            }
            // Last Updated sorts by the stored UTC time as a Unix timestamp, so neither the browser's time zone nor a
            // daylight saving change can put rows out of order, and an unrecorded time sorts as 0
            $this->assertStringContainsString("\$last_updated_order = DomainMOD\\Time::isUnset(\$last_updated_order) ? 0 : (int) strtotime(\$last_updated_order . ' UTC');", $source, $page);
            $this->assertStringContainsString('<td data-order="<?php echo (int) $last_updated_order; ?>">', $source, $page);
            $this->assertMatchesRegularExpression('/<td data-order="<\?php echo \(int\) \$(result_domain_count|service_count|result_ssl_count); \?>">/', $source, $page);
        }
        $domains = $this->read('reporting/domains/registrar-fees.php');
        $this->assertStringContainsString('<td data-order="<?php echo (float) $row->transfer_fee; ?>">', $domains);
        $this->assertStringContainsString('<td data-order="<?php echo (float) $row->privacy_fee; ?>">', $domains);
    }

    public function testNoReportCountsItsItemsOnceForEachRow()
    {
        foreach (array_keys(self::REPORTS) as $page) {
            $source = $this->read($page);
            // The only count left on each page is the check for whether any fees exist at all
            $this->assertSame(1, substr_count($source, 'SELECT count(*)'), $page);
        }
        $this->assertStringContainsString("Reporting::feeUseCounts(\$pdo, 'domains')", $this->read('reporting/domains/registrar-fees.php'));
        $this->assertStringContainsString("Reporting::feeUseCounts(\$pdo, 'ssl')", $this->read('reporting/ssl/provider-fees.php'));
    }

    public function testTheFeeCountsMatchTheOldPerRowCounts()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY, registrar_id INTEGER, fee_id INTEGER, active TEXT)");
        // Registrar 1's fee 7: two live domains, one pending, one Expired (0), and one Sold (10). Registrar 2 uses fee 7
        // too (counted apart), fee 8 has only a Sold domain, and a domain without a fee (0) isn't counted
        $pdo->exec("INSERT INTO domains (registrar_id, fee_id, active) VALUES
            (1, 7, '1'), (1, 7, '1'), (1, 7, '3'), (1, 7, '0'), (1, 7, '10'), (2, 7, '1'), (1, 8, '10'), (1, 0, '1')");
        $this->assertSame(array('1:7' => 3, '2:7' => 1), Reporting::feeUseCounts($pdo, 'domains'));

        $pdo->exec("CREATE TABLE ssl_certs (id INTEGER PRIMARY KEY, ssl_provider_id INTEGER, fee_id INTEGER, active TEXT)");
        // An Expired certificate (0) isn't counted, but every other status is, Sold-like codes included
        $pdo->exec("INSERT INTO ssl_certs (ssl_provider_id, fee_id, active) VALUES
            (4, 2, '1'), (4, 2, '0'), (4, 2, '10'), (5, 3, '0')");
        $this->assertSame(array('4:2' => 2), Reporting::feeUseCounts($pdo, 'ssl'));

        $this->assertSame(array(), Reporting::feeUseCounts($pdo, 'hosting'));
    }
}
