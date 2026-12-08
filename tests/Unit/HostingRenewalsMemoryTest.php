<?php
/**
 * /tests/Unit/HostingRenewalsMemoryTest.php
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

use DomainMOD\Hosting;
use DomainMOD\HostingReport;
use DomainMOD\Tests\Support\LiveRow;
use PHPUnit\Framework\TestCase;

/*
 * Hosting Renewals with many monthly services (5.01.0 small fixes): with 50,000 of them, the page ran out of memory at
 * 128 MB, because HostingReport::renewalList() kept a copy of a service for every renewal in the 90 days. Its renewals
 * are now read one at a time (HostingReport::eachRenewal()), and every row and figure must stay what the whole list gave.
 */
class HostingRenewalsMemoryTest extends TestCase
{
    const TODAY = '2026-11-20';

    // Made-up services() rows: every billing term (2 isn't a valid one), dates from 60 days overdue to 120 days ahead,
    // names that repeat in different cases, missing fees and rates, and costs that don't add up exactly in floats
    private function services($count)
    {
        mt_srand(501);
        $terms = array(1, 1, 1, 3, 6, 12, 24, 2);
        $rows = array();
        for ($i = 0; $i < $count; $i++) {
            $date = Hosting::addDays(self::TODAY, mt_rand(-60, 120));
            $rows[] = (object) array('id' => $i + 1, 'name' => (mt_rand(0, 1) ? 'Plan ' : 'plan ') . mt_rand(1, 40),
                'expiry_date' => $date, 'billing_term' => (string) $terms[mt_rand(0, count($terms) - 1)],
                'renewal_day' => (string) (int) substr($date, 8, 2), 'autorenew' => mt_rand(0, 3) ? '1' : '0',
                'active' => '1', 'has_fee' => mt_rand(0, 9) ? 1 : 0, 'has_rate' => mt_rand(0, 19) ? 1 : 0,
                'converted_cost' => (string) (mt_rand(100, 99999) / 100 * 1.2345));
        }
        usort($rows, function ($a, $b) { return array($a->expiry_date, $a->name) <=> array($b->expiry_date, $b->name); });
        return $rows;
    }

    // The list as renewalList() built it before: the passed stored dates, then a copy of each service for every
    // projected renewal, sorted by payments()
    private function wholeList($services, $end)
    {
        $passed = array();
        $valid = array();
        foreach ($services as $service) {
            if (Hosting::validTerm($service->billing_term)) $valid[] = $service;
            if ($service->expiry_date < self::TODAY) {
                $row = clone $service;
                $row->renewal_date = $service->expiry_date;
                $row->projected = false;
                $row->state = Hosting::renewalState($service->active, $service->autorenew, $service->expiry_date,
                    $service->billing_term, self::TODAY);
                $row->overdue = $row->state === Hosting::STATE_OVERDUE;
                $row->confirm = $row->state === Hosting::STATE_CONFIRM;
                $passed[] = $row;
            }
        }
        $upcoming = HostingReport::payments($valid, self::TODAY, $end);
        foreach ($upcoming as $row) {
            $row->state = '';
            $row->overdue = false;
            $row->confirm = false;
        }
        return array_merge($passed, $upcoming);
    }

    // The tiles as windowTotals() added them before, one window at a time over the whole list
    private function wholeListTiles($rows, array $windows)
    {
        $totals = array();
        foreach ($windows as $days) {
            $end = Hosting::addDays(self::TODAY, $days);
            $totals[$days] = array('count' => 0, 'cost' => 0.0, 'missing' => 0);
            foreach ($rows as $row) {
                if ($row->renewal_date < self::TODAY || $row->renewal_date > $end) continue;
                $totals[$days]['count']++;
                if ($row->has_fee && $row->has_rate) {
                    // To the cent, as each row shows it (small fixes batch 4)
                    $totals[$days]['cost'] += round((float) $row->converted_cost, 2);
                } else {
                    $totals[$days]['missing']++;
                }
            }
        }
        return $totals;
    }

    private function fields($rows)
    {
        $fields = array();
        foreach ($rows as $row) {
            $fields[] = get_object_vars($row);
        }
        return $fields;
    }

    public function testTheRenewalsReadOneAtATimeAreWhatTheWholeListGave()
    {
        $services = $this->services(600);
        foreach (array(30, 60, 90) as $days) {
            $end = Hosting::addDays(self::TODAY, $days);
            $expected = $this->wholeList($services, $end);
            $this->assertGreaterThan(300, count($expected), 'the made-up services renew many times');
            // The same rows, with the same fields, in the same order
            $this->assertSame($this->fields($expected), $this->fields(HostingReport::eachRenewal($services, self::TODAY, $end)));
            $this->assertSame($this->fields($expected), $this->fields(HostingReport::renewalList($services, self::TODAY, $end)));
        }

        // The tiles are added up in the same order, so each cost is the same float, not just a close one
        $end = Hosting::addDays(self::TODAY, 90);
        $this->assertSame($this->wholeListTiles($this->wholeList($services, $end), array(30, 60, 90)),
            HostingReport::windowTotals(HostingReport::eachRenewal($services, self::TODAY, $end), self::TODAY, array(30, 60, 90)));
    }

    // However many renewals go through the tiles and the list, only a few copies of a service are alive at any moment
    // (renewalList() keeps one for every renewal)
    public function testNoCopyIsKeptForEveryRenewal()
    {
        $services = array();
        foreach ($this->services(1200) as $service) {
            $services[] = LiveRow::of($service);
        }
        $end = Hosting::addDays(self::TODAY, 90);

        LiveRow::reset();
        HostingReport::windowTotals(HostingReport::eachRenewal($services, self::TODAY, $end), self::TODAY, array(30, 60, 90));
        $this->assertGreaterThan(0, LiveRow::$peak, 'the renewals were read');
        $this->assertLessThan(10, LiveRow::$peak, 'the tiles');

        LiveRow::reset();
        $count = 0;
        foreach (HostingReport::eachRenewal($services, self::TODAY, $end) as $row) {
            $count++;
        }
        $this->assertGreaterThan(1200, $count);
        $this->assertLessThan(10, LiveRow::$peak, 'the list');

        LiveRow::reset();
        $list = HostingReport::renewalList($services, self::TODAY, $end);
        $this->assertSame($count, LiveRow::$peak, 'renewalList() keeps them all, which is why the pages don\'t use it');
        unset($list);
    }

    // Hosting Renewals and the Reporting page's Upcoming Renewals figure read the renewals one at a time
    public function testThePagesReadTheRenewalsOneAtATime()
    {
        $root = dirname(__DIR__, 2);
        $page = file_get_contents($root . '/reporting/hosting/upcoming-renewals.php');
        $this->assertStringContainsString('DomainMOD\\HostingReport::eachRenewal($services, $today, $window_end)', $page);
        $this->assertStringNotContainsString('renewalList(', $page);
        $figures = file_get_contents($root . '/classes/DomainMOD/ReportFigures.php');
        $this->assertStringContainsString('HostingReport::windowTotals(HostingReport::eachRenewal(', $figures);
        $this->assertStringNotContainsString('renewalList($', $figures);
    }

} //@formatter:on
