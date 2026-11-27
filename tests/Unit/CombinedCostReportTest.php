<?php
/**
 * /tests/Unit/CombinedCostReportTest.php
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
use DomainMOD\HostingList;
use PHPUnit\Framework\TestCase;

/*
 * All Costs (reporting/costs.php): DomainMOD\CombinedCostReport puts the domains', hosting services', and SSL
 * certificates' own figures together, so these tests give it a CostReport with known figures. They cover the groups merged
 * by id, the totals, Month's rows and years, a section left out, and the chart, with Chart::stackedBars()'s money format.
 */
class CombinedCostReportTest extends TestCase
{
    const ALL = array('domains', 'hosting', 'ssl');

    // A CostReport that answers with the given rows, totals, and subtotals, each keyed by section
    protected function costReport($rows, $totals = array(), $subtotals = array(), $left_out = array())
    {
        return new class($rows, $totals, $subtotals, $left_out) extends CostReport {

            public $asked = array();
            protected $answers;

            public function __construct($rows, $totals, $subtotals, $left_out)
            {
                $this->answers = array('rows' => $rows, 'totals' => $totals, 'subtotals' => $subtotals, 'left_out' => $left_out);
            }

            public function leftOut($section, $grouping, $start_date, $end_date)
            {
                return $this->answers['left_out'][$section] ?? array('no_fee' => 0, 'no_rate' => 0, 'no_currency' => 0);
            }

            public function rows($section, $grouping, $start_date, $end_date)
            {
                $this->asked[] = array('rows', $section, $grouping['key'], $start_date, $end_date);
                return $this->answers['rows'][$section] ?? array();
            }

            public function totals($section, $grouping, $start_date, $end_date)
            {
                $this->asked[] = array('totals', $section, $grouping['key'], $start_date, $end_date);
                return $this->answers['totals'][$section] ?? (object) array('grand_total' => null, 'number_total' => 0);
            }

            public function subtotals($section, $grouping, $start_date, $end_date)
            {
                $this->asked[] = array('subtotals', $section, $grouping['key'], $start_date, $end_date);
                return $this->answers['subtotals'][$section] ?? array('month' => array(), 'year' => array());
            }

        };
    }

    // A section's grouped row
    protected function row($id, $name, $cost, $count, $extra = array())
    {
        return (object) (array('id' => $id, 'name' => $name, 'total_cost' => $cost, 'number_of_assets' => $count) + $extra);
    }

    protected function report($rows, $sections = self::ALL, $totals = array(), $subtotals = array())
    {
        return new CombinedCostReport($this->costReport($rows, $totals, $subtotals), $sections);
    }

    public function testTheGroupingsInMenuOrder()
    {
        $this->assertSame(array('category', 'ip-address', 'month', 'owner'), array_keys(CombinedCostReport::groupings()));
        foreach (CombinedCostReport::groupings() as $key => $grouping) {
            $this->assertSame($key, $grouping['key']);
            // Every section has the grouping, so its figures are the section's own report's
            foreach (self::ALL as $section) $this->assertArrayHasKey($key, CostReport::groupings($section));
        }
    }

    // An unknown group, or one that isn't text, opens Category
    public function testAnUnknownGroupOpensCategory()
    {
        $this->assertSame('owner', CombinedCostReport::grouping('owner')['key']);
        foreach (array('registrar', '', null, array('owner')) as $value) {
            $this->assertSame('category', CombinedCostReport::grouping($value)['key']);
        }
    }

    // The counts' links use the same filters as the sections' own reports
    public function testTheLinksAreTheSectionsOwn()
    {
        foreach (CombinedCostReport::groupings() as $key => $grouping) {
            foreach ($grouping['links'] as $section => $param) {
                $links = array_column(CostReport::grouping($section, $key)['columns'], 'link');
                $this->assertSame(array($param, 'id'), $links[0], $key . ' ' . $section);
            }
        }
        // Every grouping with groups links every section, and Month, which has no counts, links none
        $this->assertSame(array(
            'category' => array('domains' => 'pcid', 'hosting' => 'hcid', 'ssl' => 'sslpcid'),
            'ip-address' => array('domains' => 'ipid', 'hosting' => 'hipid', 'ssl' => 'sslipid'),
            'month' => array(),
            'owner' => array('domains' => 'oid', 'hosting' => 'oid', 'ssl' => 'oid')), array_column(CombinedCostReport::groupings(), 'links', 'key'));
    }

    public function testGroupsMergeById()
    {
        $rows = $this->report(array(
            'domains' => array($this->row(1, 'Alpha', '10.00', 2), $this->row(2, 'Beta', '5.00', 1)),
            'hosting' => array($this->row(1, 'Alpha', '120.00', 3)),
            'ssl' => array($this->row(3, 'Gamma', '7.50', 1), $this->row(1, 'Alpha', '1.00', 1))))->rows('category');

        $this->assertSame(array('Alpha', 'Beta', 'Gamma'), array_column($rows, 'name'));
        $this->assertSame(array('domains' => 10.0, 'hosting' => 120.0, 'ssl' => 1.0), $rows[0]->costs);
        $this->assertSame(array('domains' => 2, 'hosting' => 3, 'ssl' => 1), $rows[0]->counts);
        $this->assertSame(131.0, $rows[0]->total);
        // A group only some sections have keeps 0 for the others
        $this->assertSame(array('domains' => 5.0, 'hosting' => 0.0, 'ssl' => 0.0), $rows[1]->costs);
        $this->assertSame(array('domains' => 0, 'hosting' => 0, 'ssl' => 1), $rows[2]->counts);
    }

    // Two groups with one name stay apart, in the order of their ids, and the case of a name doesn't change its place
    // (abc comes before Zed, which a case-sensitive sort would reverse)
    public function testTheSameNameUnderTwoIdsIsTwoRows()
    {
        $rows = $this->report(array(
            'domains' => array($this->row(10, 'Same', '1.00', 1), $this->row(12, 'Zed', '1.00', 1)),
            'ssl' => array($this->row(9, 'Same', '2.00', 1), $this->row(4, 'abc', '1.00', 1))))->rows('owner');

        // Id 10 is merged first, so only sorting by id puts 9 ahead of it
        $this->assertSame(array(4, 9, 10, 12), array_column($rows, 'id'));
        $this->assertSame(array(1.0, 2.0, 1.0, 1.0), array_column($rows, 'total'));
    }

    // With PHP's intl, names sort as the database sorts them: accents and case don't matter, and punctuation comes
    // before letters. Without it, they sort by their lower case text, so an accented letter comes after z. The suite
    // runs both ways (the intl run, and every other run), as DomainTest does.
    public function testNamesSortAsTheDatabaseSortsThem()
    {
        $rows = $this->report(array(
            'domains' => array($this->row(1, 'Fig', '1.00', 1), $this->row(2, '&lt;Tag&gt;', '1.00', 1)),
            'ssl' => array($this->row(3, 'Éclair', '1.00', 1), $this->row(4, '[no category]', '1.00', 1),
                $this->row(5, 'dune', '1.00', 1))))->rows('category');

        if (class_exists('\\Collator')) {
            $this->assertSame(array('[no category]', '&lt;Tag&gt;', 'dune', 'Éclair', 'Fig'), array_column($rows, 'name'));
        } else {
            $this->assertSame(array('&lt;Tag&gt;', '[no category]', 'dune', 'Fig', 'Éclair'), array_column($rows, 'name'));
        }
    }

    // Names that look like numbers sort as text, with or without PHP's intl, as the database sorts them
    public function testNumberLikeNamesSortAsText()
    {
        $rows = $this->report(array(
            'domains' => array($this->row(1, '2', '1.00', 1), $this->row(2, '10', '1.00', 1))))->rows('owner');

        $this->assertSame(array('10', '2'), array_column($rows, 'name'));
    }

    // Hosting's services with no IP address are one None row, at the end, and only its hosting count links anywhere
    public function testTheRowWithNoGroupIsNoneAndComesLast()
    {
        $report = $this->report(array(
            'domains' => array($this->row(1, 'Zulu', '1.00', 1, array('ip' => '192.0.2.1', 'rdns' => 'z.example'))),
            'hosting' => array($this->row(null, null, '24.00', 2, array('ip' => null, 'rdns' => null)))));
        $rows = $report->rows('ip-address');

        $this->assertSame(array('Zulu', _('None')), array_column($rows, 'name'));
        $this->assertSame(array('192.0.2.1', ''), array_column($rows, 'ip'));
        $this->assertNull($rows[1]->id);

        $grouping = CombinedCostReport::grouping('ip-address');
        $this->assertStringEndsWith('/hosting/index.php?hipid=' . HostingList::NO_IP, $report->listUrl($grouping, 'hosting', $rows[1]));
        $this->assertSame('', $report->listUrl($grouping, 'domains', $rows[1]));
        $this->assertStringEndsWith('/domains/index.php?ipid=1', $report->listUrl($grouping, 'domains', $rows[0]));
        $this->assertSame('', $report->listUrl($grouping, 'ssl', $rows[0]));
    }

    // Costs are added unrounded: three thirds of a cent make one cent
    public function testCostsAreAddedUnrounded()
    {
        $rows = $this->report(array(
            'domains' => array($this->row(1, 'A', '0.0034', 1)),
            'hosting' => array($this->row(1, 'A', '0.0034', 1)),
            'ssl' => array($this->row(1, 'A', '0.0034', 1))))->rows('category');

        $this->assertEqualsWithDelta(0.0102, $rows[0]->total, 0.0000001);
        $this->assertSame(0.0034, $rows[0]->costs['ssl']);
    }

    // The totals are the sections' own, not the rows added up
    public function testTheTotalsAreTheSectionsOwn()
    {
        $none = array('no_fee' => 0, 'no_rate' => 0, 'no_currency' => 0);
        $domains_left_out = array('no_fee' => 2, 'no_rate' => 1, 'no_currency' => 0);
        $cost_report = $this->costReport(array('domains' => array($this->row(1, 'A', '999.00', 9))), array(
            'domains' => (object) array('grand_total' => '10.25', 'number_total' => '3'),
            'ssl' => (object) array('grand_total' => '1.50', 'number_total' => 1)), array(),
            array('domains' => $domains_left_out));
        $totals = (new CombinedCostReport($cost_report, self::ALL))->totals('month', '2026-01-01', '2026-12-31');

        // Each section carries its own items left out for having no fee or rate (CostReport::leftOut())
        $this->assertSame(array(
            'domains' => array('cost' => 10.25, 'count' => 3, 'left_out' => $domains_left_out),
            'hosting' => array('cost' => 0.0, 'count' => 0, 'left_out' => $none),
            'ssl' => array('cost' => 1.5, 'count' => 1, 'left_out' => $none)), $totals['sections']);
        $this->assertSame(11.75, $totals['total']);
        $this->assertSame(4, $totals['count']);
        // Each section is asked once, for this grouping and range
        $this->assertSame(array(
            array('totals', 'domains', 'month', '2026-01-01', '2026-12-31'),
            array('totals', 'hosting', 'month', '2026-01-01', '2026-12-31'),
            array('totals', 'ssl', 'month', '2026-01-01', '2026-12-31')), $cost_report->asked);
    }

    // Every month from the first to the last in the range is a row, across a year's end, with 0 where nothing renews
    public function testEveryMonthInTheRangeIsARow()
    {
        $cost_report = $this->costReport(array(), array(), array(
            'domains' => array('month' => array('2026-11' => '10.00'), 'year' => array('2026' => '10.00')),
            'hosting' => array('month' => array('2026-11' => 5.0, '2027-2' => 5.0), 'year' => array('2026' => 5.0, '2027' => 5.0)),
            'ssl' => array('month' => array('2027-1' => '2.00'), 'year' => array('2027' => '2.00'))));
        $figures = (new CombinedCostReport($cost_report, self::ALL))->monthRows('2026-11-15', '2027-02-03');

        // Each section is asked for its Month figures once, for exactly the range given
        $this->assertSame(array(
            array('subtotals', 'domains', 'month', '2026-11-15', '2027-02-03'),
            array('subtotals', 'hosting', 'month', '2026-11-15', '2027-02-03'),
            array('subtotals', 'ssl', 'month', '2026-11-15', '2027-02-03')), $cost_report->asked);

        $this->assertSame(array('2026-11', '2026-12', '2027-1', '2027-2'), array_map(function ($row) {
            return $row->year . '-' . $row->month;
        }, $figures['rows']));
        $this->assertSame(array(15.0, 0.0, 2.0, 5.0), array_map('floatval', array_column($figures['rows'], 'total')));
        $this->assertSame(array('domains' => 0.0, 'hosting' => 0.0, 'ssl' => 0.0), $figures['rows'][1]->costs);
        $this->assertSame(array(2026, 2027), array_keys($figures['years']));
        $this->assertSame(array('domains' => 0.0, 'hosting' => 5.0, 'ssl' => 2.0), $figures['years'][2027]['costs']);
        $this->assertSame(7.0, $figures['years'][2027]['total']);
    }

    // A year's total is the sections' own year figures, since Hosting rounds its months and years separately
    public function testAYearIsNeverItsMonthsAddedUp()
    {
        $figures = $this->report(array(), self::ALL, array(), array(
            'hosting' => array('month' => array('2026-1' => 0.33, '2026-2' => 0.33, '2026-3' => 0.33), 'year' => array('2026' => 1.0))))
            ->monthRows('2026-01-01', '2026-03-31');

        $this->assertSame(1.0, $figures['years'][2026]['total']);
        $this->assertEqualsWithDelta(0.99, array_sum(array_column($figures['rows'], 'total')), 0.0000001);
    }

    // A year in the range with no costs at all still has its total
    public function testAYearWithNoCostsHasZeros()
    {
        $figures = $this->report(array())->monthRows('2026-12-01', '2028-01-31');
        $this->assertSame(array(2026, 2027, 2028), array_keys($figures['years']));
        $this->assertSame(array('domains' => 0.0, 'hosting' => 0.0, 'ssl' => 0.0), $figures['years'][2027]['costs']);
        $this->assertCount(14, $figures['rows']);
    }

    // Before the 4.27.0 database update, hosting is never asked for, and nothing has a place for it
    public function testASectionThatIsNotAvailableIsLeftOut()
    {
        $this->assertSame(self::ALL, CombinedCostReport::availableSections(true));
        $sections = CombinedCostReport::availableSections(false);
        $this->assertSame(array('domains', 'ssl'), $sections);

        $cost_report = $this->costReport(array('domains' => array($this->row(1, 'A', '1.00', 1)), 'hosting' => array($this->row(1, 'A', '9.00', 1))));
        $report = new CombinedCostReport($cost_report, $sections);
        $rows = $report->rows('category');
        $this->assertSame(array('domains', 'ssl'), array_keys($rows[0]->costs));
        $this->assertSame(1.0, $rows[0]->total);
        $this->assertSame(array('domains', 'ssl'), array_keys($report->totals('category')['sections']));
        $this->assertSame(array('domains', 'ssl'), array_keys($report->monthRows('2026-01-01', '2026-01-31')['rows'][0]->costs));
        $this->assertSame(array('domains', 'ssl'), array_keys($report->chartData($rows)['series']));
        $this->assertSame(array('domains', 'ssl'), array_values(array_unique(array_column($cost_report->asked, 1))));
    }

    // The chart's groups are the largest first, the first 15 and then Other, without those with no cost
    public function testTheChartHasTheLargestGroupsAndOther()
    {
        $domains = array($this->row(99, 'Free', '0.00', 1));
        for ($i = 1; $i <= 17; $i++) $domains[] = $this->row($i, 'Group ' . $i, (string) $i, 1);
        $report = $this->report(array('domains' => $domains, 'ssl' => array($this->row(1, 'Group 1', '0.75', 1))));
        $data = $report->chartData($report->rows('category'));

        $this->assertCount(Chart::MAX_BARS + 1, $data['labels']);
        $this->assertSame('Group 17', $data['labels'][0]);
        $this->assertSame(_('Other'), $data['labels'][Chart::MAX_BARS]);
        // Groups 1 and 2
        $this->assertSame(3.0, $data['series']['domains'][Chart::MAX_BARS]);
        $this->assertSame(0.75, $data['series']['ssl'][Chart::MAX_BARS]);
        $this->assertTrue($data['left_out']);
    }

    // A chart's data, as the page carries it
    protected function chartData($html)
    {
        $this->assertSame(1, preg_match('/data-domainmod-chart="([^"]*)"/', $html, $match));
        return json_decode(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'), true);
    }

    // Money keeps its fractions, and counts stay whole numbers unless money is asked for
    public function testStackedBarsWithMoney()
    {
        $series = array(array('name' => 'Domains', 'values' => array('0.75', 3), 'colour' => 'domains'));

        $money = $this->chartData((new Chart())->stackedBars('c', 'Costs', array('A', 'B'), $series, '', true));
        $this->assertSame('stacked', $money['type']);
        $this->assertSame('money', $money['format']);
        $this->assertEquals(array(0.75, 3.0), $money['series'][0]['values']);
        $this->assertSame(_('Total Cost'), $money['totalLabel']);

        $counts = $this->chartData((new Chart())->stackedBars('c', 'Counts', array('A', 'B'), $series));
        $this->assertSame('count', $counts['format']);
        $this->assertSame(array(0, 3), $counts['series'][0]['values']);
        $this->assertArrayNotHasKey('totalLabel', $counts);
    }

} //@formatter:on
