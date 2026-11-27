<?php
/**
 * /classes/DomainMOD/CombinedCostReport.php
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
namespace DomainMOD;

/*
 * The All Costs report (reporting/costs.php): the domains', hosting services', and SSL certificates' costs side by side,
 * grouped by category, IP address, month, or owner. It has no SQL of its own. Each section's figures come from
 * CostReport, as the section's own report shows them, and are put together here.
 *
 * Hosting's costs are yearly figures, as in Hosting Costs, except in Month, and a domain's or an SSL certificate's is
 * its recorded cost, counted once. Month shows the domains and certificates that expire in the range, and Hosting's
 * projected renewals, whose months and years Hosting has already rounded, as Hosting Costs shows them.
 *
 * A section the database doesn't have yet (Hosting before the 4.27.0 update) is left out of everything. The sections'
 * figures are added up unrounded, and rounded only when they're shown.
 */
class CombinedCostReport
{
    // Each section's list and its own report, under WEB_ROOT, in the order shown
    const SECTIONS = array(
        'domains' => array('list' => '/domains/index.php', 'report' => '/reporting/domains/costs.php'),
        'hosting' => array('list' => '/hosting/index.php', 'report' => '/reporting/hosting/costs.php'),
        'ssl' => array('list' => '/ssl/index.php', 'report' => '/reporting/ssl/costs.php'),
    );

    // The bars of the chart of groups. The rest are added together as "Other" (as in Chart::doughnut()).
    const MAX_BARS = Chart::MAX_BARS;

    protected $report;
    protected $sections;

    // $sections are the sections to show (see availableSections()), and $report a CostReport for the signed-in user
    public function __construct(CostReport $report, array $sections)
    {
        $this->report = $report;
        $this->sections = $sections;
    }

    // The sections the database has, in order
    public static function availableSections($hosting_available)
    {
        return $hosting_available ? array('domains', 'hosting', 'ssl') : array('domains', 'ssl');
    }

    public function sections()
    {
        return $this->sections;
    }

    /*
     * The Group By choices, keyed and ordered as the menu lists them (the order of the other cost reports). Each one has:
     *   key, label    the URL value and the menu's text
     *   title, name   the page's title and the short name of the chart and the cards
     *   export        the export's file name
     *   fields        the group's columns: the heading, the export's heading ('csv', when it differs), and the row's field
     *   links         each section's list filter for a count's link
     *   null_links    a section's filter value for the row with no group (Hosting's services with no IP address)
     */
    public static function groupings()
    {
        return array(
            'category' => array('key' => 'category', 'label' => _('Category'),
                'title' => _('All Costs by Category Report'), 'name' => _('All Costs by Category'),
                'export' => _('all_costs_by_category_report'),
                'fields' => array(array('heading' => _('Category'), 'field' => 'name')),
                'links' => array('domains' => 'pcid', 'hosting' => 'hcid', 'ssl' => 'sslpcid')),
            'ip-address' => array('key' => 'ip-address', 'label' => _('IP Address'),
                'title' => _('All Costs by IP Address Report'), 'name' => _('All Costs by IP Address'),
                'export' => _('all_costs_by_ip_address_report'),
                'fields' => array(array('heading' => _('Name'), 'csv' => _('IP Address Name'), 'field' => 'name'),
                    array('heading' => _('IP Address'), 'field' => 'ip'), array('heading' => _('rDNS'), 'field' => 'rdns')),
                'links' => array('domains' => 'ipid', 'hosting' => 'hipid', 'ssl' => 'sslipid'),
                'null_links' => array('hosting' => HostingList::NO_IP)),
            'month' => array('key' => 'month', 'label' => _('Month'),
                'title' => _('All Costs by Month Report'), 'name' => _('All Costs by Month'),
                'export' => _('all_costs_by_month_report'), 'fields' => array(), 'links' => array()),
            'owner' => array('key' => 'owner', 'label' => _('Owner'),
                'title' => _('All Costs by Owner Report'), 'name' => _('All Costs by Owner'),
                'export' => _('all_costs_by_owner_report'),
                'fields' => array(array('heading' => _('Owner'), 'field' => 'name')),
                'links' => array('domains' => 'oid', 'hosting' => 'oid', 'ssl' => 'oid')),
        );
    }

    // One grouping, or Category when $key isn't one of them (or isn't text)
    public static function grouping($key)
    {
        $groupings = self::groupings();
        return is_string($key) && isset($groupings[$key]) ? $groupings[$key] : $groupings['category'];
    }

    /*
     * Category's, IP Address's, or Owner's rows, one per group that any section lists (a group whose items all cost
     * nothing included, with a total of 0, while the chart leaves it out), sorted by name and then id, with the row for
     * items with no group (None, with an id of null) last. Each has the group's id and name (and, for IP Address, its ip
     * and rdns), 'costs' and 'counts' keyed by section (0 where the section has none), and the costs' 'total'.
     */
    public function rows($key)
    {
        $empty = array_fill_keys($this->sections, 0);
        $rows = array();
        foreach ($this->sections as $section) {
            foreach ($this->report->rows($section, CostReport::grouping($section, $key), '', '') as $row) {
                $group = $row->id === null ? '' : (string) $row->id;
                if (!isset($rows[$group])) {
                    $rows[$group] = (object) array('id' => $row->id, 'name' => $row->id === null ? _('None') : $row->name,
                        'ip' => $row->ip ?? '', 'rdns' => $row->rdns ?? '', 'costs' => array_map('floatval', $empty),
                        'counts' => $empty, 'total' => 0.0);
                }
                $rows[$group]->costs[$section] += (float) $row->total_cost;
                $rows[$group]->counts[$section] += (int) $row->number_of_assets;
                $rows[$group]->total += (float) $row->total_cost;
            }
        }

        $rows = array_values($rows);
        $compare = self::nameComparer();
        usort($rows, function ($a, $b) use ($compare) {
            if ($a->id === null || $b->id === null) return ($a->id === null) <=> ($b->id === null);
            return $compare((string) $a->name, (string) $b->name) ?: (int) $a->id <=> (int) $b->id;
        });
        return $rows;
    }

    // Compares two names as the database sorts them (accents and case don't matter), or by lower case without PHP's intl,
    // always as text, so names that look like numbers (10 and 2) sort as the database sorts them
    protected static function nameComparer()
    {
        $collator = class_exists('\Collator') ? \Collator::create('root') : null;
        if ($collator) {
            $collator->setStrength(\Collator::PRIMARY);
            return function ($a, $b) use ($collator) {
                return (int) $collator->compare($a, $b);
            };
        }
        return function ($a, $b) {
            return strcmp(Format::toLower($a), Format::toLower($b));
        };
    }

    /*
     * The report's totals, each section's as its own report has them: 'sections' keyed by section, each with its 'cost',
     * 'count', and 'left_out' (CostReport::leftOut()), and the sum of the costs ('total') and counts ('count'). For Month, between the dates, a count is the
     * domains or certificates that expire in the range, or the hosting services with at least one projected renewal in
     * it.
     */
    public function totals($key, $start_date = '', $end_date = '')
    {
        $totals = array('sections' => array(), 'total' => 0.0, 'count' => 0);
        foreach ($this->sections as $section) {
            $grouping = CostReport::grouping($section, $key);
            $row = $this->report->totals($section, $grouping, $start_date, $end_date);
            $cost = (float) $row->grand_total;
            $count = (int) $row->number_total;
            // Each section's items left out for having no fee or rate (see CostReport::leftOut()), for the report's note
            $totals['sections'][$section] = array('cost' => $cost, 'count' => $count,
                'left_out' => $this->report->leftOut($section, $grouping, $start_date, $end_date));
            $totals['total'] += $cost;
            $totals['count'] += $count;
        }
        return $totals;
    }

    /*
     * Month's figures between the dates: 'rows', one for every month from the first to the last in the range, each with
     * its year, month, 'costs' keyed by section (0 where nothing renews), and their 'total', and 'years', every year's
     * 'costs' and 'total' keyed by the year. The years are the sections' own year totals, never the months added up,
     * since Hosting's months and years are each rounded.
     */
    public function monthRows($start_date, $end_date)
    {
        $subtotals = array();
        foreach ($this->sections as $section) {
            $subtotals[$section] = $this->report->subtotals($section, CostReport::grouping($section, 'month'), $start_date,
                $end_date);
        }

        $rows = array();
        $years = array();
        $last = (int) substr($end_date, 0, 4) * 12 + (int) substr($end_date, 5, 2) - 1;
        for ($number = (int) substr($start_date, 0, 4) * 12 + (int) substr($start_date, 5, 2) - 1; $number <= $last; $number++) {
            $year = intdiv($number, 12);
            $month = $number % 12 + 1;
            $rows[] = (object) (array('year' => $year, 'month' => $month)
                + $this->sectionCosts($subtotals, 'month', $year . '-' . $month));
            if (!isset($years[$year])) $years[$year] = $this->sectionCosts($subtotals, 'year', $year);
        }
        return array('rows' => $rows, 'years' => $years);
    }

    // Each section's month or year figure, 0 when it has none, and their total
    protected function sectionCosts($subtotals, $kind, $key)
    {
        $costs = array();
        foreach ($this->sections as $section) $costs[$section] = (float) ($subtotals[$section][$kind][$key] ?? 0);
        return array('costs' => $costs, 'total' => array_sum($costs));
    }

    /*
     * What Category's, IP Address's, or Owner's shares are out of: the sum of the rows' unrounded totals, which is the
     * report's total, or null when the shares can't be shown (a total that isn't above zero, or a group whose total is
     * negative, see Format::sharesShown())
     */
    public static function shareWhole($rows)
    {
        $totals = array_map(function ($row) {
            return (float) $row->total;
        }, $rows);
        $whole = 0.0;
        foreach ($totals as $total) $whole += $total;
        return Format::sharesShown($whole, $totals) ? $whole : null;
    }

    /*
     * The groups' chart: the labels, and each section's costs for them, keyed by section. The groups with a cost are
     * listed largest first, and those after the first 15 are added together as "Other". Empty arrays when no group has
     * a cost. 'left_out' is whether any group with no cost was left out.
     *
     * For the tooltip's shares, 'allowed' says, per bar, whether its sections' shares of the bar can be shown (its total
     * is above zero and none of its costs is negative, checked across every group "Other" adds together, so a credit
     * hidden in it turns them off), and 'shares' is each bar's share of the report as text, out of $share_whole (see
     * shareWhole()), or "-" when that's null.
     */
    public function chartData($rows, $share_whole = null)
    {
        $shown = array_values(array_filter($rows, function ($row) {
            return array_filter($row->costs, function ($cost) {
                return $cost != 0;
            }) !== array();
        }));
        usort($shown, function ($a, $b) {
            return $b->total <=> $a->total;
        });

        $share = function ($amount) use ($share_whole) {
            return $share_whole === null ? '-' : Format::percent($amount, $share_whole);
        };

        $labels = array();
        $series = array_fill_keys($this->sections, array());
        $allowed = array();
        $shares = array();
        foreach (array_slice($shown, 0, self::MAX_BARS) as $row) {
            $labels[] = $row->ip !== '' ? $row->name . ' (' . $row->ip . ')' : $row->name;
            foreach ($this->sections as $section) $series[$section][] = $row->costs[$section];
            $allowed[] = Format::sharesShown($row->total, $row->costs);
            $shares[] = $share($row->total);
        }
        $others = array_slice($shown, self::MAX_BARS);
        if ($others) {
            $labels[] = _('Other');
            foreach ($this->sections as $section) {
                $series[$section][] = array_sum(array_map(function ($row) use ($section) {
                    return $row->costs[$section];
                }, $others));
            }
            $other_total = 0.0;
            $other_credit = false;
            foreach ($others as $row) {
                $other_total += $row->total;
                foreach ($row->costs as $cost) {
                    if ($cost < 0) $other_credit = true;
                }
            }
            $allowed[] = !$other_credit && $other_total > 0;
            $shares[] = $share($other_total);
        }
        return array('labels' => $labels, 'series' => $series, 'left_out' => count($shown) < count($rows),
            'allowed' => $allowed, 'shares' => $shares);
    }

    /*
     * The address of a section's list, under WEB_ROOT, filtered by a row's group, for its count. A section with nothing in
     * the group, or with no filter for items with no group, has none ('').
     */
    public function listUrl($grouping, $section, $row)
    {
        if (!$row->counts[$section] || !isset($grouping['links'][$section])) return '';
        $value = $row->id ?? ($grouping['null_links'][$section] ?? null);
        if ($value === null) return '';
        return self::SECTIONS[$section]['list'] . '?' . $grouping['links'][$section] . '=' . (int) $value;
    }

} //@formatter:on
