<?php
/**
 * /classes/DomainMOD/ReportFigures.php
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
//@formatter:off
namespace DomainMOD;

/*
 * The figures the Reporting page's cards and the Dashboard's Needs Attention items show (Greg's choices, 2026-11-27),
 * worked out in one place from the same rows and rules the reports use, so a figure always matches the report it
 * opens: what's at risk (At-Risk Domains, SSL Certificates, and Hosting Services), the fees that are missing (the fees
 * reports' Missing Fees sections), what renews in the next 30 days (the Upcoming Renewals reports' 30-day tiles), what
 * the cost reports add up to (their totals), TLD Price Comparison's and SSL Price Comparison's potential yearly
 * savings, and this year's profit or loss (Profit and Loss's By Year). Each reader is run at most once per
 * page, and a report can hand over the renewal rows it has already read, so the figures add few database reads.
 */
class ReportFigures
{
    // Above this many active SSL certificates, the landing page skips the SSL savings figure, as it does for domains
    // above SAVINGS_MAX_DOMAINS
    const SAVINGS_MAX_CERTS = 20000;
    const UPCOMING_DAYS = 30; // The Upcoming Renewals report's shortest window, which the Reporting page's card shows
    const SAVINGS_MAX_DOMAINS = 20000; // Above this many live domains, the landing page skips the savings figure

    // An item with no usable fee: fee_id 0, or the id of a fee that no longer exists (as FeeAssign::missingSql() writes
    // it, kept here as constants so MISSING_FEES can name them)
    const MISSING_DOMAINS = "(d.fee_id = '0' OR NOT EXISTS (SELECT 1 FROM fees AS mf WHERE mf.id = d.fee_id))";
    const MISSING_SSL = "(sslc.fee_id = '0' OR NOT EXISTS (SELECT 1 FROM ssl_fees AS mf WHERE mf.id = sslc.fee_id))";
    const MISSING_HOSTING = "(hs.fee_id = '0' OR NOT EXISTS (SELECT 1 FROM hosting_fees AS mf WHERE mf.id = hs.fee_id))";

    // Each type's Missing Fees rows: what the report lists (one row per registrar or provider and TLD, certificate
    // type, or service type and billing term), the items with no fee they come from, and the joins both use
    const MISSING_FEES = array(
        'domains' => array(
            'select' => 'r.id, r.name AS registrar, d.tld',
            'from' => 'domains AS d JOIN registrars AS r ON d.registrar_id = r.id',
            'where' => self::MISSING_DOMAINS,
            'group' => 'r.id, r.name, d.tld',
            'order' => 'r.name, r.id, d.tld'),
        'ssl' => array(
            'select' => 'sslp.id, sslp.name AS ssl_provider, sslt.id AS type_id, sslt.type',
            'from' => 'ssl_certs AS sslc JOIN ssl_providers AS sslp ON sslc.ssl_provider_id = sslp.id
                JOIN ssl_cert_types AS sslt ON sslc.type_id = sslt.id',
            'where' => self::MISSING_SSL,
            'group' => 'sslp.id, sslp.name, sslt.id, sslt.type',
            'order' => 'sslp.name, sslp.id, sslt.type'),
        'hosting' => array(
            'select' => 'h.id, h.name AS provider_name, ht.id AS type_id, ht.type, hs.billing_term',
            'from' => 'hosting_services AS hs JOIN hosting AS h ON hs.hosting_id = h.id
                JOIN hosting_types AS ht ON hs.type_id = ht.id',
            'where' => self::MISSING_HOSTING,
            'group' => 'h.id, h.name, ht.id, ht.type, hs.billing_term',
            'order' => 'h.name, h.id, ht.type, ht.id, hs.billing_term'));

    protected $pdo;
    protected $reporting;
    protected $time;
    protected $user_id;
    protected $hosting_available;
    // The rows a report handed over (see useRows()), the days the figures use, and each type's totals (see tally()).
    // Otherwise the domains and SSL certificates are read one at a time and only their totals are kept, so a very large
    // installation's renewals are never all held in memory.
    protected $rows = array();
    protected $today = array();
    protected $tallies = array();

    // $hosting_available is Hosting::isAvailable(), so nothing reads the hosting tables before the database update
    public function __construct(\PDO $pdo, Reporting $reporting, Time $time, $user_id, $hosting_available)
    {
        $this->pdo = $pdo;
        $this->reporting = $reporting;
        $this->time = $time;
        $this->user_id = (int) $user_id;
        $this->hosting_available = (bool) $hosting_available;
    }

    /*
     * Hands over renewal rows a page has already read, so they aren't read again: 'domains' as
     * Reporting::renewalDomainsWithStatus() gives them and 'ssl' as Reporting::renewalCerts() does, each reaching at
     * least AT_RISK_DAYS + 1 days ahead, and 'hosting' as HostingReport::services() does, through at least
     * AT_RISK_DAYS days ahead (as the At-Risk Hosting Services report reads them). Rows further ahead are never
     * counted. $today is the date the page read them for (its userToday(), or for hosting Hosting::hostingDate()), so
     * the figures use that same day.
     */
    public function useRows($type, $rows, $today)
    {
        if (!in_array($type, array('domains', 'ssl', 'hosting'), true)) return;
        $this->rows[$type] = $rows;
        $this->today[$type === 'hosting' ? 'hosting' : 'user'] = $today;
        unset($this->tallies[$type]);
    }

    // Sets the user's date the domains' and SSL certificates' figures use (the page's own userToday()), so they agree
    // with the rest of the page, even across midnight, when the figures read their own rows
    public function useToday($today)
    {
        $this->today['user'] = $today;
        unset($this->tallies['domains'], $this->tallies['ssl']);
    }

    // Today in the user's time zone, and the hosting date (see Hosting::hostingDate()) for hosting, worked out once, so
    // every figure (and the rows they share) uses the same day, even across midnight
    protected function today($type)
    {
        $key = $type === 'hosting' ? 'hosting' : 'user';
        if (!isset($this->today[$key])) {
            $this->today[$key] = $key === 'hosting' ? Hosting::hostingDate($this->pdo) : $this->time->userToday();
        }
        return $this->today[$key];
    }

    // The last day of the window that starts today and runs $days ahead, by the same calendar the reports use
    protected function windowEnd($type, $today, $days)
    {
        return $type === 'hosting' ? Hosting::addDays($today, $days) : $this->time->userTodayPlusDays($days, $today);
    }

    /*
     * Each type's rows: the renewals of the next AT_RISK_DAYS days, overdue ones included, as the At-Risk reports read
     * them (the Upcoming Renewals tile's 30 days are the same window). Rows a page handed over (see useRows()) are used
     * as they are. Otherwise the domains and SSL certificates come one at a time from a fresh read each time (see
     * Reporting::eachRow(), so nothing may query the database while they're read), and the hosting services, which are
     * few, are read once and kept. The SSL certificates come in renewal date order, as SSL Renewals reads them, so their
     * Upcoming Renewals cost adds up in the same order as the report's tile.
     */
    protected function rows($type)
    {
        if (isset($this->rows[$type])) return $this->rows[$type];
        $today = $this->today($type);
        $days = max(Reporting::AT_RISK_DAYS, self::UPCOMING_DAYS);
        if ($type === 'domains') {
            return $this->reporting->renewalDomainsWithStatusEach($this->time->userTodayPlusDays($days + 1, $today));
        } elseif ($type === 'ssl') {
            return $this->reporting->renewalCertsEach($this->time->userTodayPlusDays($days + 1, $today), 'renewal_date');
        }
        return $this->rows[$type] = (new HostingReport($this->pdo, $this->user_id))->services(Hosting::addDays($today, $days));
    }

    // The types a group has here, leaving out Hosting until the hosting tables exist
    protected function types()
    {
        return $this->hosting_available ? array('domains', 'hosting', 'ssl') : array('domains', 'ssl');
    }

    /*
     * How many items each At-Risk report lists, by type ('domains', 'hosting', and 'ssl'): Reporting::atRiskDomains(),
     * HostingReport::atRisk() (which includes the renewals waiting to be confirmed), and Reporting::atRiskCerts(),
     * over the same window. $types limits it to some of them, such as the Dashboard's domains and SSL certificates.
     */
    public function atRisk(array $types = array())
    {
        $counts = array();
        foreach ($this->types() as $type) {
            if ($types && !in_array($type, $types, true)) continue;
            $counts[$type] = $this->tally($type)['at_risk'];
        }
        return $counts;
    }

    /*
     * How many of each type's At-Risk items have each reason, as the report's tiles count them: for domains,
     * Reporting::atRiskDomainReasons(), and for SSL certificates and hosting services, the reasons atRiskCerts() and
     * HostingReport::atRisk() give each row. $types limits it as atRisk() does. Only reasons with an item are listed.
     */
    public function atRiskReasons(array $types = array())
    {
        $reasons = array();
        foreach ($this->types() as $type) {
            if ($types && !in_array($type, $types, true)) continue;
            $reasons[$type] = $this->tally($type)['reasons'];
        }
        return $reasons;
    }

    /*
     * A type's figures, worked out once per page in one pass over its rows (see rows()): how many items its At-Risk
     * report lists ('at_risk'), how many of those have each reason ('reasons', in the order the items first give them),
     * how many renew as normal ('normal', see renewingNormally()), and for domains and SSL certificates, the Upcoming
     * Renewals tile ('upcoming', see upcoming()). Each domain and SSL certificate is checked on its own by the report's
     * own rules (Reporting::atRiskDomains() and atRiskCerts()), and only the totals are kept, so they can be read one at
     * a time. The hosting services, which are few, are checked together, as HostingReport::atRisk() lists them.
     */
    protected function tally($type)
    {
        if (isset($this->tallies[$type])) return $this->tallies[$type];
        $today = $this->today($type);
        $end = $this->windowEnd($type, $today, Reporting::AT_RISK_DAYS);
        $soon_end = $this->windowEnd($type, $today, Reporting::DUE_SOON_DAYS);
        $tally = array('at_risk' => 0, 'reasons' => array(), 'normal' => 0, 'upcoming' => array());
        $add_reasons = function (array $keys) use (&$tally) {
            foreach ($keys as $key) {
                $tally['reasons'][$key] = ($tally['reasons'][$key] ?? 0) + 1;
            }
        };

        if ($type === 'hosting') {

            $rows = $this->rows($type);
            $listed = array();
            foreach (HostingReport::atRisk($rows, $today, $end, $soon_end) as $row) {
                $tally['at_risk']++;
                $add_reasons($row->reasons);
                $listed[spl_object_id($row)] = true;
            }
            foreach ($rows as $row) {
                if ($row->expiry_date < $today || $row->expiry_date > $end || isset($listed[spl_object_id($row)])) continue;
                // A hosting service whose renewal date has passed isn't renewing as normal, and one with a billing term
                // DomainMOD doesn't know isn't on Upcoming Renewals either (HostingReport::renewalList())
                if (!Hosting::validTerm($row->billing_term)
                    || Hosting::renewalState($row->active, $row->autorenew, $row->expiry_date, $row->billing_term, $today) !== '') continue;
                $tally['normal']++;
            }

        } else {

            $upcoming_ends = array(self::UPCOMING_DAYS => $this->windowEnd($type, $today, self::UPCOMING_DAYS));
            $tally['upcoming'] = array('count' => 0, 'cost' => 0.0, 'missing' => 0);
            foreach ($this->rows($type) as $row) {
                if ($type === 'domains') {
                    if ($this->reporting->atRiskDomains(array($row), $today, $end)) {
                        $tally['at_risk']++;
                        $add_reasons(Reporting::atRiskDomainReasons($row, $today, $soon_end));
                    } elseif ($row->expiry_date >= $today && $row->expiry_date <= $end && !Reporting::isDropping($row)) {
                        // A domain marked to drop (Renew or Drop) isn't renewing, so it isn't counted
                        $tally['normal']++;
                    }
                } else {
                    foreach ($this->reporting->atRiskCerts(array($row), $today, $end, $soon_end) as $listed_row) {
                        $tally['at_risk']++;
                        $add_reasons($listed_row->reasons);
                    }
                }
                // The tile's totals, added up row by row in the same order as windowTotals() adds them (a row outside
                // the window, or without a cost, adds nothing to the cost)
                $window = self::windowTotals(array($row), $today, $upcoming_ends, $type === 'ssl' ? 'renewal_date' : 'expiry_date')[self::UPCOMING_DAYS];
                $tally['upcoming']['count'] += $window['count'];
                $tally['upcoming']['cost'] += $window['cost'];
                $tally['upcoming']['missing'] += $window['missing'];
            }

        }

        return $this->tallies[$type] = $tally;
    }

    /*
     * How many domains or hosting services renew in the next AT_RISK_DAYS days without being at risk, so they'll renew
     * as normal (domains with auto-renewal on and nothing else wrong, and auto-renewing services with a fee and a
     * rate), for the line under the At-Risk report's tiles that points to Upcoming Renewals (Greg's choice,
     * 2026-11-27). Overdue items, hosting services whose renewal date has passed, and hosting services with a billing
     * term DomainMOD doesn't know (which Upcoming Renewals leaves out too) aren't counted. SSL certificates
     * have no such line, since every one in the window is at risk.
     */
    public function renewingNormally($type)
    {
        if (!in_array($type, array('domains', 'hosting'), true) || !in_array($type, $this->types(), true)) return 0;
        return $this->tally($type)['normal'];
    }

    /*
     * Each type's Upcoming Renewals tile for the next UPCOMING_DAYS days: how many renew from today through then
     * ('count'), the cost of those with a fee and a conversion rate ('cost', in the user's currency), and how many are
     * missing either one ('missing'), as the report's own 30-day tile counts them. 'all' comes first, the types' figures
     * added together, as the All Renewals report's 30-day tile adds them (see CombinedRenewalReport).
     */
    public function upcoming()
    {
        $figures = array('all' => array('count' => 0, 'cost' => 0.0, 'missing' => 0));
        foreach ($this->types() as $type) {
            if ($type === 'hosting') {
                // Hosting's projected renewals, as Hosting Renewals lists them
                $today = $this->today($type);
                $end = Hosting::addDays($today, self::UPCOMING_DAYS);
                $totals = HostingReport::windowTotals(HostingReport::eachRenewal($this->rows($type), $today, $end),
                    $today, array(self::UPCOMING_DAYS));
                $figures[$type] = $totals[self::UPCOMING_DAYS];
            } else {
                $figures[$type] = $this->tally($type)['upcoming'];
            }
            foreach (array('count', 'cost', 'missing') as $key) $figures['all'][$key] += $figures[$type][$key];
        }
        return $figures;
    }

    /*
     * The Domain and SSL Renewals reports' tiles from renewal rows (renewalDomains() or renewalCerts() rows): for each
     * window, keyed by its number of days with its last day as the value, the items renewing from $today through that
     * day ('count'), the cost of those with a fee and a rate ('cost'), and how many are missing either one ('missing').
     * An overdue item isn't in them. HostingReport::windowTotals() does the same for hosting's projected renewals.
     * $date_field is the row's date: expiry_date, or renewal_date for renewalCerts() rows (see SslOrderDate).
     */
    public static function windowTotals($rows, $today, array $ends, $date_field = 'expiry_date')
    {
        $totals = array();
        foreach ($ends as $days => $end) {
            $totals[$days] = array('count' => 0, 'cost' => 0.0, 'missing' => 0);
            foreach ($rows as $row) {
                // A row read without the field (an older row shape) falls back to its expiry date
                $date = (string) ($row->{$date_field} ?? $row->expiry_date);
                if ($date < $today || $date > $end) continue;
                $totals[$days]['count']++;
                if ($row->has_fee && $row->has_rate) {
                    // To the cent, as the row shows it, so a tile matches the list's rows
                    $totals[$days]['cost'] += round((float) $row->converted_cost, 2);
                } else {
                    $totals[$days]['missing']++;
                }
            }
        }
        return $totals;
    }

    // A type's Missing Fees rows, which its fees report lists ('domains', 'ssl', or 'hosting')
    public static function missingFeeRows(\PDO $pdo, $type)
    {
        if (!isset(self::MISSING_FEES[$type])) return array();
        $query = self::MISSING_FEES[$type];
        return $pdo->query("
            SELECT " . $query['select'] . "
            FROM " . $query['from'] . "
            WHERE " . $query['where'] . "
            GROUP BY " . $query['group'] . "
            ORDER BY " . $query['order'])->fetchAll();
    }

    // How many rows each type's fees report lists in its Missing Fees section, from the same missingFeeRows() it reads
    public function missingFees()
    {
        $counts = array();
        foreach ($this->types() as $type) $counts[$type] = count(self::missingFeeRows($this->pdo, $type));
        return $counts;
    }

    // How many items each type has with no fee, the domains, SSL certificates, or hosting services the Missing Fees rows
    // come from, for the Dashboard
    public function missingItems()
    {
        $counts = array();
        foreach ($this->types() as $type) {
            $query = self::MISSING_FEES[$type];
            $counts[$type] = (int) $this->pdo->query("
                SELECT count(*)
                FROM " . $query['from'] . "
                WHERE " . $query['where'])->fetchColumn();
        }
        return $counts;
    }

    /*
     * Whether any Data Warehouse server is set up, so the Reporting page doesn't say nothing needs attention while
     * Potential Problems may list something. Its own count replaces this once the Data Warehouse's on/off switch is in.
     */
    public function dataWarehouseInUse()
    {
        try {
            return (int) $this->pdo->query("
                SELECT count(*)
                FROM dw_servers")->fetchColumn() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // How many domains are for sale, or null before the 5.01.0 database update (see DomainInvesting::forSaleCount())
    public function forSaleCount()
    {
        return DomainInvesting::forSaleCount($this->pdo);
    }

    /*
     * This calendar year's profit or loss in the user's currency, as Profit and Loss's By Year shows this year's net with
     * its default settings (see ProfitLossReport::yearFigures()), with the report as 'report' (whose moneyText() shows
     * the amount as the report does), or null before the ledger is there (the 5.01.0 database update). It uses the
     * conversion rates already saved, as the other figures do, and reads the user's currency and the entries in one
     * read-only snapshot, as the report does, so they always agree.
     */
    public function profitLossThisYear()
    {
        if (!DomainLedger::isAvailable($this->pdo)) return null;
        $today = $this->today('user');
        $pdo = $this->pdo;
        $user_id = $this->user_id;
        return ListQuery::readInSnapshot($pdo, function () use ($pdo, $user_id, $today) {
            $viewer = ProfitLossReport::viewerCurrency($pdo, $user_id);
            $report = new ProfitLossReport($pdo, $user_id, $viewer, $today, false);
            return $report->yearFigures(substr($today, 0, 4)) + array('report' => $report);
        });
    }

    /*
     * How many live domains due in the next UPCOMING_DAYS days (overdue ones included) are still Undecided on Renew or
     * Drop (see RenewOrDropReport::undecidedCount()), leaving out the ones with no expiry date set, which can't be decided
     * yet, for its Reporting tile, or null before the database update adds the decision columns
     */
    public function undecidedRenewals()
    {
        if (!RenewalDecision::isAvailable($this->pdo)) return null;
        $today = $this->today('user');
        $report = new RenewOrDropReport($this->pdo, $this->user_id, $today);
        return $report->undecidedCount($this->time->userTodayPlusDays(self::UPCOMING_DAYS, $today));
    }

    // TLD Price Comparison's or SSL Price Comparison's potential yearly saving from Reporting::tldSavings() or
    // Reporting::sslSavings() (the sum of every domain's or certificate's saving)
    public static function totalSaving($savings)
    {
        return array_sum(array_column($savings['rows'] ?? array(), 'saving'));
    }

    /*
     * TLD Price Comparison's potential savings: how many domains could move to a cheaper registrar ('count'), and the
     * yearly total ('total', in the user's currency), or null with more than SAVINGS_MAX_DOMAINS live domains, since it
     * reads every live domain and fee, which is too much for a landing page on a very large installation (the report
     * itself still works it out)
     */
    public function tldSaving()
    {
        $live = (int) $this->pdo->query("
            SELECT count(*)
            FROM domains
            WHERE active NOT IN ('0', '10')")->fetchColumn();
        if ($live > self::SAVINGS_MAX_DOMAINS) return null;
        // The fees and the domains in one read-only snapshot, as TLD Price Comparison reads them
        $reporting = $this->reporting;
        $prices = ListQuery::readInSnapshot($this->pdo, function () use ($reporting) {
            return $reporting->tldPrices();
        });
        $savings = $this->reporting->tldSavings($prices);
        return array('count' => count($savings['rows']), 'total' => self::totalSaving($savings));
    }

    /*
     * SSL Price Comparison's potential savings, as tldSaving() gives TLD Price Comparison's: how many certificates could
     * move to a cheaper provider ('count'), and the yearly total ('total', in the user's currency), or null with more
     * than SAVINGS_MAX_CERTS active certificates
     */
    public function sslSaving()
    {
        $active = (int) $this->pdo->query("
            SELECT count(*)
            FROM ssl_certs
            WHERE active NOT IN ('0', '10')")->fetchColumn();
        if ($active > self::SAVINGS_MAX_CERTS) return null;
        // The fees and the certificates in one read-only snapshot, as SSL Price Comparison reads them
        $reporting = $this->reporting;
        $prices = ListQuery::readInSnapshot($this->pdo, function () use ($reporting) {
            return $reporting->sslPrices();
        });
        $savings = $this->reporting->sslSavings($prices);
        return array('count' => count($savings['rows']), 'total' => self::totalSaving($savings));
    }

    /*
     * The cost reports' totals as they open (Greg's choice, 2026-11-27): All Costs at its default grouping (Category)
     * and each type's own report at its default (Registrar or Provider), all with every date, from the reports' own
     * CombinedCostReport::totals(), CostReport::totals(), and CostReport::leftOut(), in one read-only snapshot, as the
     * reports read them. Each is keyed by its type ('all', 'domains', 'hosting' once the hosting tables exist, and
     * 'ssl'), with the total ('total', in the user's currency, hosting's as a yearly figure), how many items it adds up
     * ('count'), and how many it leaves out for having no fee or no conversion rate ('left_out'). $report is the
     * CostReport to read, the signed-in user's when it's not given.
     */
    public function costTotals(?CostReport $report = null)
    {
        $report = $report ?? new CostReport($this->pdo, $this->user_id);
        $types = $this->types();
        return ListQuery::readInSnapshot($this->pdo, function () use ($report, $types) {
            // Each item left out is counted once, under no fee or under no rate, so the two add up to every item left out
            $left_out = function ($counts) {
                return (int) $counts['no_fee'] + (int) $counts['no_rate'];
            };
            $combined = (new CombinedCostReport($report, $types))->totals(CombinedCostReport::grouping('')['key']);
            $figures = array('all' => array('total' => (float) $combined['total'], 'count' => (int) $combined['count'],
                'left_out' => array_sum(array_map(function ($section) use ($left_out) {
                    return $left_out($section['left_out']);
                }, $combined['sections']))));
            foreach ($types as $type) {
                $grouping = CostReport::grouping($type, '');
                $totals = $report->totals($type, $grouping, '', '');
                $figures[$type] = array('total' => (float) $totals->grand_total, 'count' => (int) $totals->number_total,
                    'left_out' => $left_out($report->leftOut($type, $grouping, '', '')));
            }
            return $figures;
        });
    }

} //@formatter:on
