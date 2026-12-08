<?php
/**
 * /tests/Unit/RenewalTotalsMatchRowsTest.php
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

use DomainMOD\CombinedRenewalReport;
use DomainMOD\HostingReport;
use DomainMOD\ReportFigures;
use DomainMOD\Reporting;
use PHPUnit\Framework\TestCase;

/*
 * A renewals report's totals add up each row's cost to the cent, as its cell shows it (small fixes batch 4). Domain
 * Renewals' total read 546.33 while the 35 rows it listed added up to 546.35.
 */
class RenewalTotalsMatchRowsTest extends TestCase
{
    // Three renewals of 182.1133 each: every row shows 182.11, so the total must be 546.33 (unrounded it's 546.3399,
    // which shows as 546.34)
    const COST = 182.1133;
    const SHOWN = 546.33;

    private $session;

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? null;
        $_SESSION['s_default_timezone'] = 'UTC';
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session ?? array();
    }

    private function rows($field = 'expiry_date')
    {
        $rows = array();
        foreach (array('2026-12-10', '2026-12-20', '2026-12-30') as $date) {
            $rows[] = (object) array($field => $date, 'expiry_date' => $date, 'has_fee' => 1, 'has_rate' => 1,
                'converted_cost' => self::COST);
        }
        return $rows;
    }

    private function assertShown($cost, $message = '')
    {
        $this->assertSame(number_format(self::SHOWN, 2), number_format($cost, 2), $message);
    }

    public function testTheDomainAndSslTilesAddEachRowToTheCent()
    {
        $totals = ReportFigures::windowTotals($this->rows(), '2026-12-07', array(30 => '2027-01-06'));
        $this->assertSame(3, $totals[30]['count']);
        $this->assertShown($totals[30]['cost']);

        $totals = ReportFigures::windowTotals($this->rows('renewal_date'), '2026-12-07', array(30 => '2027-01-06'),
            'renewal_date');
        $this->assertShown($totals[30]['cost'], 'SSL rows by renewal date');
    }

    public function testTheHostingTilesAddEachRowToTheCent()
    {
        $totals = HostingReport::windowTotals($this->rows('renewal_date'), '2026-12-07', array(30));
        $this->assertSame(3, $totals[30]['count']);
        $this->assertShown($totals[30]['cost']);
    }

    public function testTheRenewalChartsMonthsAddEachRowToTheCent()
    {
        $months = (new Reporting())->renewalMonths($this->rows(), '2026-12-07');
        $this->assertSame(3, $months[0]['count']);
        $this->assertShown($months[0]['cost']);
    }

    public function testTheAllRenewalsFiguresAddEachRowToTheCent()
    {
        $report = (new \ReflectionClass(CombinedRenewalReport::class))->newInstanceWithoutConstructor();
        $add = new \ReflectionMethod(CombinedRenewalReport::class, 'add');
        $figure = array('count' => 0, 'cost' => 0.0, 'missing' => 0);
        foreach ($this->rows() as $row) $add->invokeArgs($report, array(&$figure, $row));
        $this->assertSame(3, $figure['count']);
        $this->assertShown($figure['cost']);
    }

    // The three lists' Renewal Cost totals are worked out on their pages, and the hosting chart's months in a closure,
    // so their sums are checked in the source
    public function testTheListTotalsAndHostingMonthsAddEachRowToTheCent()
    {
        foreach (array('domains', 'ssl', 'hosting') as $type) {
            $page = file_get_contents(dirname(__DIR__, 2) . '/reporting/' . $type . '/upcoming-renewals.php');
            $this->assertStringContainsString('$list_cost += round((float) $row->converted_cost, 2);', $page, $type);
            $this->assertStringNotContainsString('$list_cost += (float)', $page, $type);
        }
        $reporting = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Reporting.php');
        $this->assertStringContainsString("\$months[\$key]['cost'] += round((float) \$cost, 2);", $reporting);
        $hosting = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/HostingReport.php');
        $this->assertStringContainsString("\$bucket['cost'] += round((float) \$service->converted_cost, 2);", $hosting);
    }
}
