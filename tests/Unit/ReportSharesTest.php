<?php
/**
 * /tests/Unit/ReportSharesTest.php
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

use DomainMOD\Chart;
use DomainMOD\CombinedCostReport;
use DomainMOD\CostReport;
use DomainMOD\Database;
use DomainMOD\DomainHostingLinks;
use DomainMOD\Hosting;
use DomainMOD\ListQuery;
use DomainMOD\Reporting;
use DomainMOD\Tests\Support\FakeDatabase;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The reports' percentages: the cost reports' "% of Total" column (every grouping whose chart is a doughnut, after the
 * cost, or after a registrar's or provider's own cost), the share each one is out of (CostReport::shareWhole()), All
 * Costs' column and chart shares, TLD Price Comparison's "% Saved", the charts' share data, and the one read-only
 * snapshot that keeps a page's figures in step. Format::percent() itself is in FormatPercentTest.
 */
class ReportSharesTest extends TestCase
{
    protected function setUp(): void
    {
        Hosting::forgetAvailability();
        DomainHostingLinks::forgetAvailability();
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, null);
        Hosting::forgetAvailability();
        DomainHostingLinks::forgetAvailability();
    }

    // Makes the shared database one at 4.28.0, so Domain Costs has its Hosting Service grouping
    private static function withHostingLinks()
    {
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, Instance::withoutConstructor(Database::class,
            array('cnxx' => new FakeDatabase(array('SELECT db_version' => '4.28.0')))));
    }

    protected function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    // A file's source without its comments, so a commented-out call doesn't count as one
    protected function code($path)
    {
        $code = '';
        foreach (token_get_all($this->source($path)) as $token) {
            if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true)) continue;
            $code .= is_array($token) ? $token[1] : $token;
        }
        return $code;
    }

    protected function chartData($html)
    {
        $this->assertSame(1, preg_match('/data-domainmod-chart="([^"]*)"/', $html, $match));
        return json_decode(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'), true);
    }

    protected function row($id, $cost, $extra = array())
    {
        return (object) (array('id' => $id, 'total_cost' => $cost, 'number_of_assets' => 1) + $extra);
    }

    // Every grouping with a doughnut has the column after its cost, and Month and Hosting Service have none
    public function testWhichGroupingsHaveTheColumn()
    {
        self::withHostingLinks();
        foreach (array('domains', 'ssl', 'hosting') as $section) {
            foreach (CostReport::groupings($section) as $key => $grouping) {
                $values = array_column($grouping['columns'], 'value');
                if (in_array($key, array('month', 'service'), true)) {
                    $this->assertFalse(CostReport::hasShares($grouping), $section . ' ' . $key);
                    $this->assertNotContains('share', $values, $section . ' ' . $key);
                    continue;
                }
                $this->assertSame('doughnut', $grouping['chart']['type'], $section . ' ' . $key);
                $this->assertTrue(CostReport::hasShares($grouping), $section . ' ' . $key);
                $this->assertSame(1, count(array_intersect($values, array('share', 'group_share'))), $section . ' ' . $key);
                $share = array_search('share', $values, true);
                if ($share === false) {
                    // Registrar and Provider: after the group's cost, on the group's first row, and none for the accounts
                    $share = array_search('group_share', $values, true);
                    $this->assertSame('group_cost', $values[$share - 1], $section . ' ' . $key);
                    $this->assertTrue($grouping['columns'][$share]['group_only'], $section . ' ' . $key);
                } else {
                    $this->assertSame('cost', $values[$share - 1], $section . ' ' . $key);
                }
                $this->assertSame(_('% of Total'), $grouping['columns'][$share]['heading']);
            }
        }
        $this->assertSame(array('field', 'group_cost', 'group_share', 'group_count', 'group_per', 'account', 'cost', 'count', 'per'),
            array_column(CostReport::grouping('domains', 'registrar')['columns'], 'value'));
    }

    // The whole is the rows' unrounded costs added up, which is the report's total
    public function testTheWholeIsTheRowsAddedUp()
    {
        $grouping = CostReport::grouping('domains', 'category');
        $rows = array($this->row(1, '0.10'), $this->row(2, '0.20'), $this->row(3, '19.95'));
        $this->assertEqualsWithDelta(20.25, CostReport::shareWhole($grouping, $rows, array()), 0.000001);
        // Floating-point drift, such as 0.10 plus 0.20, stays within a millionth of the total
        $this->assertEqualsWithDelta(0.3, CostReport::shareWhole($grouping, array_slice($rows, 0, 2), array()), 0.000001);
    }

    // No shares when a row's cost is negative, or there's nothing to share, and never for Month
    public function testWhenTheWholeIsNull()
    {
        $category = CostReport::grouping('ssl', 'category');
        $this->assertNull(CostReport::shareWhole($category, array($this->row(1, '30.00'), $this->row(2, '-5.00')), array()));
        $this->assertNull(CostReport::shareWhole($category, array($this->row(1, '0.00')), array()));
        $this->assertNull(CostReport::shareWhole($category, array(), array()));
        $this->assertNull(CostReport::shareWhole(CostReport::grouping('ssl', 'month'), array($this->row(1, '30.00')), array()));
    }

    // Registrar and Provider check each registrar's or provider's own total, so a credit on one account is fine while
    // the registrar's total is still above zero, and a registrar whose total is negative turns the shares off
    public function testARegistrarsOwnTotalDecides()
    {
        foreach (array(array('domains', 'registrar'), array('ssl', 'provider'), array('hosting', 'provider')) as $case) {
            $grouping = CostReport::grouping($case[0], $case[1]);
            $rows = array($this->row(1, '50.00'), $this->row(1, '-10.00'), $this->row(2, '60.00'));
            $subtotals = array('group' => array(1 => $this->row(1, '40.00'), 2 => $this->row(2, '60.00')));
            $this->assertEqualsWithDelta(100.0, CostReport::shareWhole($grouping, $rows, $subtotals), 0.000001, implode(' ', $case));

            $rows = array($this->row(1, '5.00'), $this->row(1, '-10.00'), $this->row(2, '60.00'));
            $subtotals = array('group' => array(1 => $this->row(1, '-5.00'), 2 => $this->row(2, '60.00')));
            $this->assertNull(CostReport::shareWhole($grouping, $rows, $subtotals), implode(' ', $case));
        }
    }

    // A percentage cell: the share's text, its isolated HTML (escaped, so "<0.1%" can't open a tag), and its sort value,
    // or "-" with an empty sort value when the report shows no shares
    public function testTheShareCell()
    {
        $layout = new \DomainMOD\Layout();
        $this->assertSame(array('text' => '25.0%', 'html' => '<bdi dir="ltr">25.0%</bdi>', 'order' => 25.0), $layout->shareCell(5, 20));
        $this->assertSame(array('text' => '<0.1%', 'html' => '<bdi dir="ltr">&lt;0.1%</bdi>', 'order' => 0.005), $layout->shareCell(1, 20000));
        $this->assertSame(array('text' => '-', 'html' => '<bdi dir="ltr">-</bdi>', 'order' => ''), $layout->shareCell(5, null));
        // All Costs' totals row: 100% with shares, "-" without
        $this->assertSame('<bdi dir="ltr">100%</bdi>', $layout->shareCell(80.5, 80.5)['html']);
        $this->assertSame('<bdi dir="ltr">-</bdi>', $layout->shareCell(null, null)['html']);
    }

    // A doughnut's slices carry the table's shares, out of the whole the page passes, and only when it passes one
    public function testDoughnutShares()
    {
        $chart = new Chart();
        $data = $this->chartData($chart->doughnut('d', 'D', array('A', 'B', 'C'), array('30', '10', '60'), '', 100.0));
        $this->assertSame('doughnut', $data['type']);
        $this->assertSame(array('30.0%', '10.0%', '60.0%'), $data['shares']);
        $this->assertSame(_('%s%%'), $data['percentTemplate']);
        $this->assertSame(_('%1$s (%2$s)'), $data['shareTemplate']);

        $data = $this->chartData($chart->doughnut('d', 'D', array('A', 'B'), array('30', '70')));
        $this->assertArrayNotHasKey('shares', $data);
        $this->assertArrayNotHasKey('shareTemplate', $data);
    }

    // A six-group report with two zero-cost groups draws a four-slice doughnut, each slice's share out of the report
    public function testZeroCostGroupsAreLeftOutOfTheSlices()
    {
        $data = $this->chartData((new Chart())->doughnut('d', 'D', array('A', 'B', 'C', 'D', 'E', 'F'),
            array('25', '0', '25', '0', '40', '10'), '', 100.0));
        $this->assertSame('doughnut', $data['type']);
        $this->assertSame(array('A', 'C', 'E', 'F'), $data['labels']);
        $this->assertSame(array('25.0%', '25.0%', '40.0%', '10.0%'), $data['shares']);
    }

    // Five penny groups and a $19.95 one: the bar chart shows each penny group's share exactly as the table does
    public function testThePennyGroupsMatchTheTable()
    {
        $values = array('0.01', '0.01', '0.01', '0.01', '0.01', '19.95');
        $whole = CostReport::shareWhole(CostReport::grouping('domains', 'category'),
            array_map(function ($cost) { return $this->row(1, $cost); }, $values), array());
        $data = $this->chartData((new Chart())->doughnut('d', 'D', array('a', 'b', 'c', 'd', 'e', 'f'), $values, '', $whole));
        $this->assertSame('hbar', $data['type']);
        // Largest first in the chart
        $this->assertSame('f', $data['labels'][0]);
        $this->assertSame(\DomainMOD\Format::percent('19.95', $whole), $data['shares'][0]);
        foreach (array_slice($data['shares'], 1) as $share) {
            $this->assertSame(\DomainMOD\Format::percent('0.01', $whole), $share);
        }
        // A penny is a twentieth of a percent of $20.00, so it rounds to 0.1%
        $this->assertSame('0.1%', $data['shares'][1]);
    }

    // The bar chart's Other has its own share, out of the same whole
    public function testOtherHasItsShare()
    {
        $labels = array();
        $values = array();
        for ($index = 1; $index <= Chart::MAX_BARS + 2; $index++) {
            $labels[] = 'G' . $index;
            $values[] = $index <= Chart::MAX_BARS ? 10 : 5;
        }
        $whole = array_sum($values);
        $data = $this->chartData((new Chart())->doughnut('d', 'D', $labels, $values, '', $whole));
        $this->assertSame(_('Other'), end($data['labels']));
        $this->assertSame(\DomainMOD\Format::percent(10, $whole), end($data['shares']));
        $this->assertCount(Chart::MAX_BARS + 1, $data['shares']);
    }

    // A negative cost draws bars, and the page passes no whole, so there are no shares
    public function testANegativeCostHasNoShares()
    {
        $grouping = CostReport::grouping('domains', 'tld');
        $rows = array($this->row(1, '30.00'), $this->row(2, '-5.00'));
        $whole = CostReport::shareWhole($grouping, $rows, array());
        $data = $this->chartData((new Chart())->doughnut('d', 'D', array('a', 'b'), array('30.00', '-5.00'), '', $whole));
        $this->assertSame('hbar', $data['type']);
        $this->assertArrayNotHasKey('shares', $data);
    }

    // Stacked charts have shares only when asked, with each bar's allowed flag worked out from its own values
    public function testStackedShares()
    {
        $series = array(
            array('name' => 'Healthy', 'values' => array(90, 0, 5), 'colour' => '3'),
            array('name' => 'Suspended', 'values' => array(10, 0, -1), 'colour' => '2'));
        $chart = new Chart();

        $data = $this->chartData($chart->stackedBars('s', 'S', array('A', 'B', 'C'), $series));
        $this->assertArrayNotHasKey('allowed', $data);
        $this->assertArrayNotHasKey('percentTemplate', $data);

        $data = $this->chartData($chart->stackedBars('s', 'S', array('A', 'B', 'C'), $series, '', false, true));
        // A bar with nothing in it, and one with a negative value, allow no shares
        $this->assertSame(array(true, false, false), $data['allowed']);
        $this->assertSame(_('%s%%'), $data['percentTemplate']);
        $this->assertArrayNotHasKey('shares', $data);
        $this->assertArrayNotHasKey('reportShares', $data);

        $data = $this->chartData($chart->stackedMonthBars('m', 'M', array('Overdue', 'May'), $series, true, '', true, true));
        $this->assertSame(array(true, false), $data['allowed']);
        $data = $this->chartData($chart->stackedMonthBars('m', 'M', array('Overdue', 'May'), $series, true));
        $this->assertArrayNotHasKey('allowed', $data);
    }

    // The plain bar chart, the price comparison, and Domains by Hosting Service's bars have no shares
    public function testChartsWithoutShares()
    {
        $chart = new Chart();
        foreach (array(
            $chart->bar('b', 'B', array('May', 'June'), array(1, 2)),
            $chart->priceBars('p', 'P', array('A', 'B'), array(1, 2)),
            $chart->stackedBars('h', 'H', array('Shared', 'VPS'), array(array('name' => 'Domains', 'colour' => 'domains',
                'values' => array(10, 20))), '', true)) as $html) {
            $data = $this->chartData($html);
            foreach (array('shares', 'allowed', 'reportShares', 'percentTemplate') as $key) $this->assertArrayNotHasKey($key, $data);
        }
        $layout = $this->source('_includes/layout/cost-report.inc.php');
        $this->assertStringContainsString("array(array('name' => _('Domains'), 'colour' => \$chart_colour, 'values' => \$bar_amounts)), '', true);", $layout);
    }

    // All Costs: the whole is the groups' totals added up, unless one is negative
    public function testAllCostsWhole()
    {
        $rows = array((object) array('total' => 30.0), (object) array('total' => 70.0));
        $this->assertSame(100.0, CombinedCostReport::shareWhole($rows));
        $this->assertNull(CombinedCostReport::shareWhole(array((object) array('total' => 30.0), (object) array('total' => -1.0))));
        $this->assertNull(CombinedCostReport::shareWhole(array((object) array('total' => 0.0))));
        $this->assertNull(CombinedCostReport::shareWhole(array()));
    }

    // A group with a credit in one section and a positive total still has a share of the report, while its bar allows
    // no section shares
    public function testAllCostsChartShares()
    {
        $row = function ($name, $costs) {
            return (object) array('id' => 1, 'name' => $name, 'ip' => '', 'costs' => $costs, 'total' => array_sum($costs));
        };
        $report = new CombinedCostReport(new CostReport(new FakeDatabase(), 1), array('domains', 'ssl'));
        $rows = array($row('A', array('domains' => 60.0, 'ssl' => 20.0)), $row('B', array('domains' => 25.0, 'ssl' => -5.0)));
        $whole = CombinedCostReport::shareWhole($rows);
        $data = $report->chartData($rows, $whole);
        $this->assertSame(array('A', 'B'), $data['labels']);
        $this->assertSame(array(true, false), $data['allowed']);
        $this->assertSame(array('80.0%', '20.0%'), $data['shares']);

        // No whole: no report shares
        $this->assertSame(array('-', '-'), $report->chartData($rows, null)['shares']);
    }

    // A credit inside Other turns off that bar's section shares, though Other's own total is above zero
    public function testACreditInsideOther()
    {
        $report = new CombinedCostReport(new CostReport(new FakeDatabase(), 1), array('domains', 'ssl'));
        $rows = array();
        for ($index = 1; $index <= CombinedCostReport::MAX_BARS; $index++) {
            $rows[] = (object) array('id' => $index, 'name' => 'G' . $index, 'ip' => '',
                'costs' => array('domains' => 100.0, 'ssl' => 0.0), 'total' => 100.0);
        }
        // Other's SSL adds up to $3.00, above zero, so only the credit inside it can turn its shares off
        $rows[] = (object) array('id' => 98, 'name' => 'X', 'ip' => '', 'costs' => array('domains' => 9.0, 'ssl' => -2.0), 'total' => 7.0);
        $rows[] = (object) array('id' => 99, 'name' => 'Y', 'ip' => '', 'costs' => array('domains' => 5.0, 'ssl' => 5.0), 'total' => 10.0);
        $data = $report->chartData($rows, 1517.0);
        $this->assertSame(_('Other'), end($data['labels']));
        $this->assertSame(3.0, end($data['series']['ssl']));
        $this->assertFalse(end($data['allowed']));
        $this->assertTrue($data['allowed'][0]);
        $this->assertSame(\DomainMOD\Format::percent(17.0, 1517.0), end($data['shares']));

        // Without the credit, Other allows them
        $rows[CombinedCostReport::MAX_BARS]->costs['ssl'] = 2.0;
        $rows[CombinedCostReport::MAX_BARS]->total = 11.0;
        $allowed = $report->chartData($rows, 1521.0)['allowed'];
        $this->assertTrue(end($allowed));

        // The chart gets them as given, with the Share of Total line's label
        $chart = $this->chartData((new Chart())->stackedBars('c', 'C', $data['labels'], array(
            array('name' => 'Domains', 'colour' => 'domains', 'values' => $data['series']['domains']),
            array('name' => 'SSL', 'colour' => 'ssl', 'values' => $data['series']['ssl'])), '', true,
            array('allowed' => $data['allowed'], 'report' => $data['shares'])));
        $this->assertSame($data['allowed'], $chart['allowed']);
        $this->assertSame($data['shares'], $chart['reportShares']);
        $this->assertSame(_('Share of Total: %s'), $chart['reportShareLabel']);
    }

    // All Costs' page: the column after Total, with 100% in the totals row, and every column shown on phones
    public function testTheAllCostsPage()
    {
        $page = $this->source('reporting/costs.php');
        $this->assertStringContainsString("\$cost_share_whole = \$is_month ? null : DomainMOD\\CombinedCostReport::shareWhole(\$cost_rows);", $page);
        $this->assertStringContainsString("\$columns[] = array('heading' => _('% of Total'), 'total' => \$layout->shareCell(\$cost_share_whole, \$cost_share_whole)['html'],", $page);
        $this->assertStringContainsString("return \$layout->shareCell(\$row->total, \$cost_share_whole);", $page);
        $this->assertLessThan(strpos($page, "'heading' => _('% of Total')"), strpos($page, "\$columns[] = array('heading' => _('Total')"));
        $this->assertStringContainsString("array('allowed' => \$chart_data['allowed'], 'report' => \$chart_data['shares'])", $page);
        $this->assertStringContainsString("}, \$cost_rows), \$series, false, '', true, true);", $page);
        // The dense list style shows every column, Total and "% of Total" included, on phones too
        $settings = $this->source('_includes/settings/reporting-all-costs.inc.php');
        $this->assertStringContainsString("\$datatable_class = 'table domainmod-dense-table domainmod-table-start';", $settings);
        $this->assertStringNotContainsString('"responsive"', $settings);
    }

    // The cost reports' layout: the share cells, the blank sort value on a group's later rows, and the chart's whole
    public function testTheCostReportLayout()
    {
        $layout = $this->source('_includes/layout/cost-report.inc.php');
        $this->assertStringContainsString("\$cost_share_whole = \$total_rows > 0 ? DomainMOD\\CostReport::shareWhole(\$cost_grouping, \$cost_rows, \$cost_subtotals) : null;", $layout);
        $this->assertStringContainsString("case 'share':\n            return \$cost_share(\$row->total_cost);", $layout);
        $this->assertStringContainsString("case 'group_share':\n            return \$cost_share(\$cost_subtotals['group'][\$row->id]->total_cost ?? 0);", $layout);
        $this->assertStringContainsString("array('group_cost', 'group_share', 'group_count', 'group_per', 'year_cost')", $layout);
        $this->assertStringContainsString("\$chart_values, \$chart_colour, \$cost_share_whole);", $layout);
        // What the shares are out of, for Domain and SSL Costs (Hosting's intro already says it)
        $this->assertStringContainsString("if (\$report_section != 'hosting' && DomainMOD\\CostReport::hasShares(\$cost_grouping)) {", $layout);
    }

    // Each page's figures are read in one snapshot, after the rates are refreshed, and every read of the report's figures
    // is inside it (none before or after)
    public function testThePagesReadInOneSnapshot()
    {
        $reads = array(
            '_includes/layout/cost-report.inc.php' => array('$cost_report->rows(', '$cost_report->totals(', '$cost_report->chartRows(', '$cost_report->subtotals('),
            'reporting/costs.php' => array('$cost_report->totals(', '$cost_report->monthRows(', '$cost_report->rows('),
            'reporting/domains/tld-pricing.php' => array('$reporting->tldPrices('),
            'reporting/ssl/ssl-pricing.php' => array('$reporting->sslPrices('));
        foreach ($reads as $path => $calls) {
            $page = $this->code($path);
            $this->assertSame(1, substr_count($page, 'DomainMOD\\ListQuery::readInSnapshot($deeb->cnxx,'), $path);
            $start = strpos($page, 'readInSnapshot(');
            $this->assertSame(1, substr_count($page, 'ensureRates('), $path);
            $this->assertLessThan($start, strpos($page, 'ensureRates('), $path);
            // The closure ends at the first "});" after it starts
            $end = strpos($page, '});', $start);
            foreach ($calls as $call) {
                $this->assertSame(1, substr_count($page, $call), $path . ' ' . $call);
                $at = strpos($page, $call);
                $this->assertTrue($at > $start && $at < $end, $path . ' ' . $call . ' is inside the snapshot');
            }
        }
    }

    // The snapshot is committed after the reads, and rolled back if one fails
    public function testReadInSnapshot()
    {
        $pdo = new RecordingPdo();
        $this->assertSame('read', ListQuery::readInSnapshot($pdo, function () use ($pdo) {
            $pdo->query('SELECT 1');
            return 'read';
        }));
        $this->assertSame(array('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ',
            'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY', 'SELECT 1', 'COMMIT'), array_column($pdo->log, 'sql'));

        $pdo = new RecordingPdo();
        try {
            ListQuery::readInSnapshot($pdo, function () {
                throw new \RuntimeException('failed');
            });
            $this->fail('The failure should come through');
        } catch (\RuntimeException $e) {
            $this->assertSame('failed', $e->getMessage());
        }
        // Rolled back, and never committed
        $this->assertSame(array('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ',
            'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY', 'ROLLBACK'), array_column($pdo->log, 'sql'));
    }

    // "% Saved" is the saving over the current cost, and "-" for a current cost that isn't above zero or a negative
    // destination
    public function testPercentSaved()
    {
        $this->assertSame(array('text' => '25.0%', 'order' => 25.0),
            Reporting::savedShare(array('current' => 20.0, 'destination_cost' => 15.0, 'saving' => 5.0)));
        $this->assertSame(array('text' => '-', 'order' => ''),
            Reporting::savedShare(array('current' => 0.0, 'destination_cost' => -1.0, 'saving' => 1.0)));
        $this->assertSame(array('text' => '-', 'order' => ''),
            Reporting::savedShare(array('current' => 10.0, 'destination_cost' => -1.0, 'saving' => 11.0)));
        $this->assertSame('100%', Reporting::savedShare(array('current' => 10.0, 'destination_cost' => 0.0, 'saving' => 10.0))['text']);
        // The figures as the table shows them: $20.00 less $19.91 leaves a hair under $0.09, which is still 0.5%
        $this->assertSame('0.5%', Reporting::savedShare(array('current' => 20.0, 'destination_cost' => 19.91, 'saving' => 20.0 - 19.91))['text']);
        // A current cost that rounds to nothing has no share
        $this->assertSame('-', Reporting::savedShare(array('current' => 0.004, 'destination_cost' => 0.0, 'saving' => 0.004))['text']);

        $page = $this->source('reporting/domains/tld-pricing.php');
        $this->assertStringContainsString("<th><?php echo _('% Saved'); ?></th>", $page);
        // The body has the cell too, so every row has as many cells as the header
        $this->assertStringContainsString("<td data-order=\"<?php echo \$saved['order']; ?>\"><?php echo \$layout->ltr(\$saved['text']); ?></td>", $page);
        $this->assertStringContainsString("DomainMOD\\Reporting::savedShare(\$row)['text']", $page);
        $this->assertLessThan(strpos($page, "<th><?php echo _('% Saved'); ?></th>"), strpos($page, "<th><?php echo _('Yearly Saving'); ?></th>"));
    }

    // js/charts.js shows the doughnut's and the cost bars' shares as PHP gives them, works out only the stacked charts'
    // own, and fills in the translated templates rather than writing its own text
    public function testChartsJs()
    {
        $js = $this->source('js/charts.js');
        // One call (Format::percent() in a comment and the function itself aside)
        $this->assertSame(1, preg_match_all('/(?<![.\w:])percent\(/', str_replace('function percent(', '', $js)));
        $this->assertStringContainsString('return percent(value, whole, data);', $js);
        $this->assertStringContainsString("var share = data.shares ? data.shares[context.dataIndex]", $js);
        $this->assertStringContainsString("legend_item.text = withShare(legend_item.text, data.shares[legend_item.index], data);", $js);
        $this->assertStringContainsString("Chart.overrides.doughnut.plugins.legend.labels.generateLabels(chart)", $js);
        $this->assertStringContainsString("fill(data.reportShareLabel, [isolate(report_share)])", $js);
        $this->assertStringContainsString("fill(data.shareTemplate, [text, isolate(share)])", $js);
        $this->assertStringContainsString('var tenths = Math.floor(share * 10 + 0.5);', $js);
        $this->assertStringNotContainsString('toFixed(', $js);
        // The only literal percent signs are fill()'s, for the template's %% (no "+ '%'" text of its own)
        $this->assertSame(2, substr_count($js, "'%'"));
        $this->assertStringContainsString("if (kind === '%') return '%';", $js);
    }

    // The new columns' export headings
    public function testTheExportsHaveTheColumn()
    {
        $this->assertStringContainsString("_('Yearly Saving'),\n        _('% Saved')", $this->source('reporting/domains/tld-pricing.php'));
        // The cost reports' export writes every column's heading and text, the share included
        $this->assertStringContainsString("return \$cost_cell(\$column, \$row)['text'];", $this->source('_includes/layout/cost-report.inc.php'));
    }
} //@formatter:on
