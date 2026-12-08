<?php
/**
 * /classes/DomainMOD/CombinedRenewalReport.php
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
 * The All Renewals report (reporting/upcoming-renewals.php): what the domains', hosting services', and SSL certificates'
 * renewals will cost, month by month and in the next 30, 60, and 90 days, as All Costs shows their costs. It has no SQL
 * of its own. Each type is read by the same readers its own Upcoming Renewals report uses, with the same dates (the
 * user's date for domains and SSL certificates, and the hosting date for hosting services), and only their figures are
 * added together, so every figure matches the report it opens.
 *
 * The domains and SSL certificates are read one at a time (see Reporting::eachRow()), and the hosting services' renewals
 * are added up without a row per renewal (see countHosting()), so a very large installation's renewals are never all
 * held in memory. A type the database doesn't have yet (Hosting before the 4.27.0 update) is left out of everything.
 * The types' figures are added up unrounded, and rounded only when they're shown.
 */
class CombinedRenewalReport
{
    // The tiles' and the by-type table's windows, in days, as each type's report has them
    const WINDOWS = array(30, 60, 90);

    // The anchor of each type's list on its own report, which the by-type table's links open
    const LIST_ANCHORS = array('domains' => '#domain-list', 'hosting' => '#hosting-list', 'ssl' => '#cert-list');

    protected $pdo;
    protected $reporting;
    protected $time;
    protected $user_id;
    protected $hosting_available;
    // Rows handed over instead of read (see useRows()), the figures read() is adding up, and its last result
    protected $rows = array();
    protected $figures = array();
    protected $result = null;

    // $hosting_available is Hosting::isAvailable(), so nothing reads the hosting tables before the database update
    public function __construct(\PDO $pdo, Reporting $reporting, Time $time, $user_id, $hosting_available)
    {
        $this->pdo = $pdo;
        $this->reporting = $reporting;
        $this->time = $time;
        $this->user_id = (int) $user_id;
        $this->hosting_available = (bool) $hosting_available;
    }

    // The types shown, in the usual order, leaving out Hosting until the hosting tables exist
    public function types()
    {
        return $this->hosting_available ? array('domains', 'hosting', 'ssl') : array('domains', 'ssl');
    }

    /*
     * Hands over a type's rows instead of reading them: 'domains' as Reporting::renewalDomainsEach() gives them, 'ssl'
     * as Reporting::renewalCertsEach() does (an array, or a generator that's read once), and 'hosting' as
     * HostingReport::services() does, each reaching to the end of the renewal chart's 12 months
     */
    public function useRows($type, $rows)
    {
        if (in_array($type, array('domains', 'hosting', 'ssl'), true)) $this->rows[$type] = $rows;
    }

    /*
     * The report's figures, for $today (the user's date) and $hosting_today (the hosting date, see Hosting::hostingDate()):
     *   types    the types shown (see types())
     *   months   the chart's bars, in the shape Reporting::renewalMonthsBoth() gives (see bars())
     *   tiles    for each window, each type's renewals from today through the window's last day, as its own report's
     *            tile counts them, and their 'total'
     *   lists    for each window, what each type's own list shows for it (passed dates included, as its "Renewal Cost"
     *            and "Number of" lines count them), and their 'total'
     * Each figure has its 'count', the 'cost' of those with a fee and a conversion rate, and how many are 'missing' either
     * one. The lists' figures also have how many of those have no fee ('no_fee'), which their type's Missing Fees lists.
     */
    public function read($today, $hosting_today)
    {
        $empty = array('tiles' => array('count' => 0, 'cost' => 0.0, 'missing' => 0),
            'lists' => array('count' => 0, 'cost' => 0.0, 'missing' => 0, 'no_fee' => 0));
        $types = $this->types();
        $this->figures = array('tiles' => array(), 'lists' => array());
        foreach (self::WINDOWS as $days) {
            $this->figures['tiles'][$days] = array_fill_keys($types, $empty['tiles']);
            $this->figures['lists'][$days] = array_fill_keys($types, $empty['lists']);
        }

        $chart_end = $this->reporting->renewalChartEnd($today);
        $user_ends = array();
        foreach (self::WINDOWS as $days) $user_ends[$days] = $this->time->userTodayPlusDays($days, $today);

        // Domains, as Domain Renewals reads and counts them, each row added to the windows as renewalMonths() reads it
        $domain_rows = $this->rows['domains'] ?? $this->reporting->renewalDomainsEach($chart_end);
        $domain_months = $this->reporting->renewalMonths($this->counted('domains', $domain_rows, $today, $user_ends,
            'expiry_date'), $today);

        // Hosting services, as Hosting Renewals reads and counts them, from the hosting date
        $hosting_months = null;
        if ($this->hosting_available) {
            $services = $this->rows['hosting'] ?? (new HostingReport($this->pdo, $this->user_id))->services(
                Hosting::addDays($this->reporting->renewalChartEnd($hosting_today), -1));
            $hosting_months = HostingReport::renewalMonths($services, $hosting_today);
            $this->countHosting($services, $hosting_today);
        }

        // SSL certificates, as SSL Renewals reads and counts them, by their renewal date (see SslOrderDate)
        $cert_rows = $this->rows['ssl'] ?? $this->reporting->renewalCertsEach($chart_end, 'renewal_date');
        $cert_months = $this->reporting->renewalMonths($this->counted('ssl', $cert_rows, $today, $user_ends,
            'renewal_date'), $today, 'renewal_date');

        foreach (array('tiles', 'lists') as $kind) {
            foreach (self::WINDOWS as $days) {
                $total = $empty[$kind];
                foreach ($types as $type) {
                    foreach (array_keys($total) as $key) {
                        $total[$key] += $this->figures[$kind][$days][$type][$key];
                    }
                }
                $this->figures[$kind][$days]['total'] = $total;
            }
        }

        return $this->result = array('types' => $types,
            'months' => $this->bars($domain_months, $hosting_months, $cert_months, $today, $hosting_today),
            'tiles' => $this->figures['tiles'], 'lists' => $this->figures['lists']);
    }

    /*
     * $rows passed through one at a time, each added to the windows as it goes by: to the tiles' figures by
     * ReportFigures::windowTotals() (as ReportFigures::tally() adds them), and to the lists' figures when its date
     * ($date_field) is on or before the window's last day, overdue ones included, as the report's list filters them.
     * Nothing is kept, and nothing else queries the database while the rows are read (see Reporting::eachRow()).
     */
    protected function counted($type, $rows, $today, array $ends, $date_field)
    {
        foreach ($rows as $row) {
            $windows = ReportFigures::windowTotals(array($row), $today, $ends, $date_field);
            // A row read without the field (an older row shape) falls back to its expiry date, as windowTotals() does
            $date = (string) ($row->{$date_field} ?? $row->expiry_date);
            foreach ($ends as $days => $end) {
                foreach (array('count', 'cost', 'missing') as $key) {
                    $this->figures['tiles'][$days][$type][$key] += $windows[$days][$key];
                }
                if ($date <= $end) $this->add($this->figures['lists'][$days][$type], $row);
            }
            yield $row;
        }
    }

    /*
     * Hosting's windows, one service at a time, by the rules HostingReport::renewalList(), HostingReport::windowTotals(),
     * and Hosting Renewals' list filter apply, without a row per renewal: a stored date before $today (the hosting date)
     * is one passed renewal in every window's list (whatever its billing term), and each projected renewal from $today
     * through the longest window (only for a billing term Hosting::validTerm() allows) is in the tiles and the lists of
     * every window it falls in. The costs are added in the order Hosting Renewals adds them (the passed dates in service
     * order, then the projected renewals by date, name, and ID, as HostingReport::payments() sorts them), so a total of
     * converted amounts rounds the same way. Each projected renewal is kept only as its service's position, grouped by
     * date.
     */
    protected function countHosting($services, $today)
    {
        $ends = array();
        foreach (self::WINDOWS as $days) $ends[$days] = Hosting::addDays($today, $days);
        $last = Hosting::addDays($today, max(self::WINDOWS));
        $by_date = array();
        foreach ($services as $index => $service) {
            if ($service->expiry_date < $today) {
                foreach (self::WINDOWS as $days) $this->add($this->figures['lists'][$days]['hosting'], $service);
            }
            if (!Hosting::validTerm($service->billing_term)) continue;
            foreach (Hosting::renewalsInRange($service->expiry_date, $service->billing_term, $service->renewal_day, $today,
                $last) as $date) {
                $by_date[$date][] = $index;
            }
        }

        ksort($by_date, SORT_STRING);
        foreach ($by_date as $date => $indexes) {
            usort($indexes, function ($a, $b) use ($services) {
                return array(strtolower((string) $services[$a]->name), (int) $services[$a]->id) <=>
                    array(strtolower((string) $services[$b]->name), (int) $services[$b]->id);
            });
            foreach ($indexes as $index) {
                foreach ($ends as $days => $end) {
                    if ($date > $end) continue;
                    $this->add($this->figures['tiles'][$days]['hosting'], $services[$index]);
                    $this->add($this->figures['lists'][$days]['hosting'], $services[$index]);
                }
            }
        }
    }

    /*
     * Adds one renewal of $row to $figure: its cost when it has a fee and a rate, otherwise one more missing, and for a
     * list's figure (which has 'no_fee'), one more with no fee when it has none
     */
    protected function add(array &$figure, $row)
    {
        $figure['count']++;
        if ($row->has_fee && $row->has_rate) {
            // To the cent, as the row shows it, so the figures match the lists' rows
            $figure['cost'] += round((float) $row->converted_cost, 2);
        } else {
            $figure['missing']++;
            if (isset($figure['no_fee']) && !$row->has_fee) $figure['no_fee']++;
        }
    }

    /*
     * The chart's bars from each type's own bars (Reporting::renewalMonths() from $today for domains and SSL
     * certificates, and HostingReport::renewalMonths() from $hosting_today for hosting, or null before the hosting tables
     * exist), matched by year and month, never by position. The Overdue bar comes first when any type has one, then
     * every month either date's 12 months have, in order: 12, or 13 in the hours when the two dates are in different
     * months, with each type's bar for a month it doesn't have left empty. Each bar has its label, whether it's the
     * Overdue bar, a 'domains', 'hosting' (only once the hosting tables exist), and 'certs' bucket, and the cost of all of
     * them, as Reporting::renewalMonthsBoth() gives them, so Reporting::renewalMonthsBothTable() can draw them.
     */
    protected function bars($domain_months, $hosting_months, $cert_months, $today, $hosting_today)
    {
        $sources = array('domains' => $this->keyed($domain_months, $today), 'certs' => $this->keyed($cert_months, $today));
        if ($hosting_months !== null) $sources['hosting'] = $this->keyed($hosting_months, $hosting_today);
        $buckets = array('domains', 'hosting', 'certs');
        if ($hosting_months === null) $buckets = array('domains', 'certs');

        $labels = array();
        $has_overdue = false;
        foreach ($sources as $source) {
            if ($source['overdue'] !== null) $has_overdue = true;
            $labels += $source['labels'];
        }
        ksort($labels);

        $bars = array();
        if ($has_overdue) $labels = array('overdue' => _('Overdue')) + $labels;
        foreach ($labels as $key => $label) {
            $overdue = $key === 'overdue';
            $bar = array('label' => $label, 'overdue' => $overdue);
            $cost = 0.0;
            foreach ($buckets as $bucket) {
                $found = $overdue ? $sources[$bucket]['overdue'] : ($sources[$bucket]['months'][$key] ?? null);
                $bar[$bucket] = $found ?? array('label' => $label, 'count' => 0, 'cost' => 0.0, 'missing' => 0,
                    'no_fee' => 0, 'overdue' => $overdue);
                $cost += $bar[$bucket]['cost'];
            }
            $bar['cost'] = $cost;
            $bars[] = $bar;
        }
        return $bars;
    }

    /*
     * One type's bars (renewalMonths()'s shape: the Overdue bar when there is one, then the 12 months from $today's
     * month) keyed by year and month ('YYYY-MM'): its Overdue bar or null, its months, and each month's label
     */
    protected function keyed($months, $today)
    {
        $overdue = null;
        if (!empty($months[0]['overdue'])) $overdue = array_shift($months);
        $this_month = (int) substr($today, 0, 4) * 12 + (int) substr($today, 5, 2) - 1;
        $keyed = array();
        $labels = array();
        foreach (array_values($months) as $index => $month) {
            $key = sprintf('%04d-%02d', intdiv($this_month + $index, 12), ($this_month + $index) % 12 + 1);
            $keyed[$key] = $month;
            $labels[$key] = $month['label'];
        }
        return array('overdue' => $overdue, 'months' => $keyed, 'labels' => $labels);
    }

    // Whether any of the chart's bars has a renewal (the Overdue bar's included), from read()'s months
    public static function monthsHaveRenewals($months)
    {
        foreach ($months as $month) {
            foreach (array('domains', 'hosting', 'certs') as $bucket) {
                if (!empty($month[$bucket]['count'])) return true;
            }
        }
        return false;
    }

    /*
     * Whether the report has an export for the window of $days, which both the Export Report action and the export
     * itself check, so the action never leads to the page instead of a file: the window's lists have a renewal, or any
     * bar of the chart does
     */
    public function hasExport($days)
    {
        if ($this->result === null) return false;
        return ($this->result['lists'][$days]['total']['count'] ?? 0) > 0 || self::monthsHaveRenewals($this->result['months']);
    }

    // The heading of the by-type table and the export's count line for the window of $days
    public static function windowTitle($days)
    {
        // TRANSLATORS: The heading of the All Renewals report's table by type. %s is the number of days (30, 60, or 90).
        return sprintf(ngettext('Renewals that have passed or are due in the next %s day', 'Renewals that have passed or are due in the next %s days', $days),
            $days);
    }

    // The address of a type's own Upcoming Renewals report, relative to WEB_ROOT, showing its list for the window of $days
    public static function listUrl($type, $days)
    {
        $url = ReportTypes::url('renewals', 'all', $type, array('days' => (int) $days));
        return $url === '' ? '' : $url . self::LIST_ANCHORS[$type];
    }

    /*
     * The export's rows for the window of $days, from the last read(), with $title (the page's title) first. An empty row
     * is a blank line. Then the window's heading with its count, its Renewal Cost, and a note when any renewal has no
     * fee or rate (the lists' figures, as each type's export writes its list's), the table by type with its Total row,
     * and each month's figures by type with the total cost.
     */
    public function exportRows($days, $title)
    {
        if ($this->result === null || !isset($this->result['lists'][$days])) return array();
        $currency = new Currency();
        $money = function ($amount) use ($currency) {
            return $currency->format($amount, $_SESSION['s_default_currency_symbol'], $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);
        };
        $lists = $this->result['lists'][$days];
        $total = $lists['total'];

        $rows = array(array($title), array());
        $rows[] = array(self::windowTitle($days) . ':', number_format($total['count']));
        $rows[] = array(_('Renewal Cost') . ':', $money($total['cost']), $_SESSION['s_default_currency']);
        if ($total['missing'] > 0) {
            $rows[] = array(sprintf(ngettext('%s renewal has no fee or rate and is left out of the cost.', '%s renewals have no fee or rate and are left out of the cost.', $total['missing']), number_format($total['missing'])));
        }

        $rows[] = array();
        $rows[] = array(_('Type'), _('Renewals'), _('Renewal Cost'), _('No Fee or Rate'));
        foreach ($this->result['types'] as $type) {
            $rows[] = array(ReportTypes::label($type), $lists[$type]['count'], $money($lists[$type]['cost']),
                $lists[$type]['missing']);
        }
        $rows[] = array(_('Total'), $total['count'], $money($total['cost']), $total['missing']);

        $rows[] = array();
        $heading = array(_('Month'));
        foreach ($this->result['types'] as $type) {
            $label = ReportTypes::label($type);
            // TRANSLATORS: An All Renewals report export's column heading. %1$s is a type (Domains, Hosting Services, or SSL Certificates) and %2$s the column (Renewal Cost, or No Fee or Rate).
            array_push($heading, $label, sprintf(_('%1$s: %2$s'), $label, _('Renewal Cost')),
                sprintf(_('%1$s: %2$s'), $label, _('No Fee or Rate')));
        }
        $heading[] = _('Total Cost');
        $rows[] = $heading;
        foreach ($this->result['months'] as $month) {
            $row = array($month['label']);
            foreach ($this->result['types'] as $type) {
                $bucket = $month[$type === 'ssl' ? 'certs' : $type];
                array_push($row, $bucket['count'], $money($bucket['cost']), $bucket['missing']);
            }
            $row[] = $money($month['cost']);
            $rows[] = $row;
        }
        return $rows;
    }

} //@formatter:on
