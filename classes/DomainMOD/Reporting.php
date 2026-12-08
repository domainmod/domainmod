<?php
/**
 * /classes/DomainMOD/Reporting.php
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

class Reporting
{
    const AT_RISK_DAYS = 30; // The At-Risk reports always look this far ahead, separately from the Expiration Days setting
    const DUE_SOON_DAYS = 3; // Within the At-Risk window, what's due this soon is marked Expiring in 3 Days (Greg, 2026-11-27)

    /*
     * Each fees report's items: the table, the column with the registrar or provider the fee belongs to, and the
     * statuses that aren't counted (Expired and Sold domains, and Expired certificates), as the reports have always
     * counted them
     */
    const FEE_USE = array(
        'domains' => array('table' => 'domains', 'owner' => 'registrar_id', 'skip' => "'0', '10'"),
        'ssl' => array('table' => 'ssl_certs', 'owner' => 'ssl_provider_id', 'skip' => "'0'"));

    /*
     * How many items use each fee on the Domain Fees or SSL Fees report ($type is 'domains' or 'ssl'), read once rather
     * than once per row: the count for each registrar or provider and fee, keyed "owner id:fee id". A fee with no items
     * isn't in the list, so the report shows it as none.
     */
    public static function feeUseCounts(\PDO $pdo, $type)
    {
        if (!isset(self::FEE_USE[$type])) return array();
        $use = self::FEE_USE[$type];
        $counts = array();
        foreach ($pdo->query("
            SELECT " . $use['owner'] . " AS owner_id, fee_id, count(*) AS total
            FROM " . $use['table'] . "
            WHERE fee_id != '0'
              AND active NOT IN (" . $use['skip'] . ")
            GROUP BY " . $use['owner'] . ", fee_id")->fetchAll(\PDO::FETCH_OBJ) as $row) {
            $counts[(int) $row->owner_id . ':' . (int) $row->fee_id] = (int) $row->total;
        }
        return $counts;
    }

    public function getRangeString($column, $new_start_date, $new_end_date)
    {
        if ($new_start_date == '' && $new_end_date == '') {

            $range_string = '';

        } else {

            $range_string = " AND " . $column . " between '" . $new_start_date . "' AND '" . $new_end_date . "' ";

        }
        return $range_string;
    }

    /*
     * The live domains (not Expired or Sold) expiring before $end_date (YYYY-MM-DD, not included), overdue ones
     * included, for Domain Renewals, At-Risk Domains, and the Dashboard. Fees and conversion rates are left joins, so
     * a domain with no fee, or whose fee's currency has no rate for the user, is still listed: its converted_cost is
     * null, and has_fee and has_rate say why. Sorted by expiry date. $start_date (YYYY-MM-DD, included) limits the rows
     * to those expiring on or after it, for the Renewal Calendar's month. Left empty, there's no lower bound.
     */
    public function renewalDomains($end_date, $start_date = '')
    {
        return $this->renewalDomainRows($end_date, $start_date, false);
    }

    /*
     * renewalDomains() with each domain's transfer_lock and a registry_problem flag (1 when the registry has it on hold
     * or is deleting or restoring it, see DomainStatus), for At-Risk Domains and the Dashboard's At Risk tile. Before
     * the 4.27.0 database update adds the columns, it returns exactly what renewalDomains() returns.
     */
    public function renewalDomainsWithStatus($end_date, $start_date = '')
    {
        return $this->renewalDomainRows($end_date, $start_date, DomainStatus::isAvailable(Database::getInstance()->cnxx));
    }

    /*
     * renewalDomains()'s rows one at a time, in the same order, as a generator (see eachRow()), for the Dashboard's
     * renewal chart and the calendar feed, so a very large installation's renewals are never all held in memory.
     * Nothing is read until the first row is asked for. $start_date is as renewalDomains() takes it, $segment_id (0 for
     * none) keeps only the segment's domains, and $user_id is the user whose conversion rates turn the costs into their
     * currency (the signed-in user's when it's null), for the calendar feed, which has no session.
     */
    public function renewalDomainsEach($end_date, $start_date = '', $segment_id = 0, $user_id = null)
    {
        yield from self::eachRow(Database::getInstance()->cnxx, $this->renewalDomainRows($end_date, $start_date, false, true,
            $segment_id, $user_id));
    }

    // renewalDomainsWithStatus()'s rows one at a time, in the same order, as renewalDomainsEach() gives renewalDomains()'s
    public function renewalDomainsWithStatusEach($end_date)
    {
        $pdo = Database::getInstance()->cnxx;
        yield from self::eachRow($pdo, $this->renewalDomainRows($end_date, '', DomainStatus::isAvailable($pdo), true));
    }

    /*
     * The statement behind renewalDomains() and renewalDomainsWithStatus(), with the status columns when $with_status.
     * With $statement, it returns the statement with its values bound but not run, for eachRow(). $segment_id and
     * $user_id are as renewalDomainsEach() takes them. The segment's domains are found with the subquery the Domains
     * list's menus use, with the id bound, so a large segment never builds a long statement.
     */
    private function renewalDomainRows($end_date, $start_date, $with_status, $statement = false, $segment_id = 0, $user_id = null)
    {
        $pdo = Database::getInstance()->cnxx;
        $status_columns = $with_status ? ", d.transfer_lock, (" . DomainStatus::findInSet(array_merge(DomainStatus::HOLD_CODES,
            DomainStatus::DELETION_CODES), 'd.epp_status') . ") AS registry_problem" : "";
        // Renew or Drop's decision and the status it's read with (see RenewalDecision), once its columns are there, so the
        // at-risk rules can leave a domain the user means to drop alone
        $decision_columns = RenewalDecision::isAvailable($pdo) ? ", d.active, d.renewal_decision, d.renewal_decision_expiry" : "";

        $stmt = $pdo->prepare("
            SELECT d.id, d.domain, d.expiry_date, d.autorenew, d.privacy, r.name AS registrar_name,
                o.name AS owner_name, ra.username, (f.id IS NOT NULL) AS has_fee, (cc.id IS NOT NULL) AS has_rate,
                d.total_cost * cc.conversion AS converted_cost" . $status_columns . $decision_columns . "
            FROM domains AS d
            LEFT JOIN registrars AS r ON d.registrar_id = r.id
            LEFT JOIN registrar_accounts AS ra ON d.account_id = ra.id
            LEFT JOIN owners AS o ON d.owner_id = o.id
            LEFT JOIN fees AS f ON d.fee_id = f.id
            LEFT JOIN currencies AS fc ON fc.id = f.currency_id
            LEFT JOIN currency_conversions AS cc ON cc.currency_id = fc.id AND cc.user_id = :user_id
            WHERE d.active NOT IN ('0', '10')
              AND d.expiry_date < :end_date" . ($start_date !== '' ? "
              AND d.expiry_date >= :start_date" : "") . ((int) $segment_id > 0 ? "
              AND d.domain IN (SELECT domain FROM segment_data WHERE segment_id = :segment_id)" : "") . "
            ORDER BY d.expiry_date, d.domain");
        $stmt->bindValue('user_id', (int) ($user_id ?? $_SESSION['s_user_id'] ?? 0), \PDO::PARAM_INT);
        $stmt->bindValue('end_date', $end_date, \PDO::PARAM_STR);
        if ($start_date !== '') $stmt->bindValue('start_date', $start_date, \PDO::PARAM_STR);
        if ((int) $segment_id > 0) $stmt->bindValue('segment_id', (int) $segment_id, \PDO::PARAM_INT);
        if ($statement) return $stmt;
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /*
     * The live SSL certificates (not Expired or status 10) expiring before $end_date (YYYY-MM-DD, not included), overdue
     * ones included, for SSL Renewals and At-Risk SSL Certificates: the SSL twin of renewalDomains(). Each row
     * also carries its domain's id, name, expiry date, and status, for the At-Risk report's domain checks. Fees and
     * conversion rates are left joins, so a certificate with no fee, or whose fee's currency has no rate for the user,
     * is still listed with has_fee and has_rate saying why. Sorted by expiry date.
     *
     * Each row also has its Order Expiry Date (order_expiry_date, the empty 1970-01-01 when it isn't set, or before the
     * database update adds it), its renewal date (renewal_date), and its next date (next_date), see SslOrderDate, and
     * each reader picks the date it needs. Without $start_date, the rows are those whose next date is before
     * $end_date. With $start_date (YYYY-MM-DD, included, the Renewal Calendar's month), only the rows with an item from
     * $start_date up to $end_date: the renewal date, or the Expiry Date when it makes a Reissue item (see
     * SslOrderDate::reissueFirst()). With $statement, it returns the statement with its values bound but not run, for
     * renewalCertsEach(). $sort_by ('renewal_date' or 'next_date') sorts them by that date instead, then by name, in
     * the database's own name order, as the Expiry Date sort does (the same order until the update adds order dates).
     * $segment_id (0 for none) keeps only the certificates whose linked domain is in the segment, and $user_id is the
     * user whose conversion rates turn the costs into their currency (the signed-in user's when it's null), for the
     * calendar feed.
     */
    public function renewalCerts($end_date, $start_date = '', $statement = false, $sort_by = 'expiry_date', $segment_id = 0, $user_id = null)
    {
        $pdo = Database::getInstance()->cnxx;
        $order_dates = SslOrderDate::isAvailable($pdo);
        $renewal = SslOrderDate::renewalSql('sslc', $order_dates);
        $next = SslOrderDate::nextSql('sslc', $order_dates);

        // Each placeholder is used once (emulated prepares are off)
        if ($start_date === '') {
            $bounds = $next . " < :end_date";
        } else {
            $bounds = "((" . $renewal . " >= :start_date AND " . $renewal . " < :end_date)" . ($order_dates ? "
                OR (" . SslOrderDate::reissueFirstSql('sslc') . " AND sslc.expiry_date >= :start_date_reissue
                    AND sslc.expiry_date < :end_date_reissue)" : "") . ")";
        }

        $stmt = $pdo->prepare("
            SELECT sslc.id, sslc.name, sslc.expiry_date, " . ($order_dates ? "sslc.order_expiry_date"
                : "'" . SslOrderDate::NOT_SET . "' AS order_expiry_date") . ", " . $renewal . " AS renewal_date,
                " . $next . " AS next_date, sslp.name AS provider_name, o.name AS owner_name,
                sslpa.username, sslcf.type, d.id AS domain_id, d.domain, d.expiry_date AS domain_expiry_date,
                d.active AS domain_active, (f.id IS NOT NULL) AS has_fee, (cc.id IS NOT NULL) AS has_rate,
                sslc.total_cost * cc.conversion AS converted_cost
            FROM ssl_certs AS sslc
            LEFT JOIN ssl_providers AS sslp ON sslc.ssl_provider_id = sslp.id
            LEFT JOIN ssl_accounts AS sslpa ON sslc.account_id = sslpa.id
            LEFT JOIN owners AS o ON sslc.owner_id = o.id
            LEFT JOIN ssl_cert_types AS sslcf ON sslc.type_id = sslcf.id
            LEFT JOIN domains AS d ON sslc.domain_id = d.id
            LEFT JOIN ssl_fees AS f ON sslc.fee_id = f.id
            LEFT JOIN currencies AS fc ON fc.id = f.currency_id
            LEFT JOIN currency_conversions AS cc ON cc.currency_id = fc.id AND cc.user_id = :user_id
            WHERE sslc.active NOT IN ('0', '10')
              AND " . $bounds . ((int) $segment_id > 0 ? "
              AND d.domain IN (SELECT domain FROM segment_data WHERE segment_id = :segment_id)" : "") . "
            ORDER BY " . (in_array($sort_by, array('renewal_date', 'next_date'), true) ? $sort_by : "sslc.expiry_date") . ", sslc.name");
        $stmt->bindValue('user_id', (int) ($user_id ?? $_SESSION['s_user_id'] ?? 0), \PDO::PARAM_INT);
        $stmt->bindValue('end_date', $end_date, \PDO::PARAM_STR);
        if ((int) $segment_id > 0) $stmt->bindValue('segment_id', (int) $segment_id, \PDO::PARAM_INT);
        if ($start_date !== '') {
            $stmt->bindValue('start_date', $start_date, \PDO::PARAM_STR);
            if ($order_dates) {
                $stmt->bindValue('start_date_reissue', $start_date, \PDO::PARAM_STR);
                $stmt->bindValue('end_date_reissue', $end_date, \PDO::PARAM_STR);
            }
        }
        if ($statement) return $stmt;
        $stmt->execute();

        return $stmt->fetchAll();
    }

    // renewalCerts()'s rows one at a time, in the same order (sorted by $sort_by, as renewalCerts() sorts them), as
    // renewalDomainsEach() gives renewalDomains()'s, with renewalCerts()'s $start_date, $segment_id, and $user_id
    public function renewalCertsEach($end_date, $sort_by = 'expiry_date', $start_date = '', $segment_id = 0, $user_id = null)
    {
        yield from self::eachRow(Database::getInstance()->cnxx, $this->renewalCerts($end_date, $start_date, true, $sort_by,
            $segment_id, $user_id));
    }

    /*
     * Runs $stmt (prepared, with its values bound) and gives its rows one at a time, as a generator. On MySQL and
     * MariaDB the rows are read unbuffered, so neither PHP nor the database driver holds them all, however many there
     * are. Until the last row has been read (or the generator is dropped, which closes the statement), nothing else can
     * use the connection, so whatever reads the rows mustn't query the database as it goes.
     */
    public static function eachRow(\PDO $pdo, \PDOStatement $stmt)
    {
        $buffered = null;
        if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $buffered = $pdo->getAttribute(Database::mysqlAttribute('USE_BUFFERED_QUERY'));
            $pdo->setAttribute(Database::mysqlAttribute('USE_BUFFERED_QUERY'), false);
        }
        try {
            $stmt->execute();
            while (($row = $stmt->fetch()) !== false) {
                yield $row;
            }
        } finally {
            $stmt->closeCursor();
            // Only this statement is unbuffered: the connection's own setting is put back once its cursor is closed,
            // not before, since a driver built on libmysqlclient only reports a read that fails part-way (such as a
            // dropped connection) while the connection is still unbuffered, and would otherwise end early as if done
            if ($buffered !== null) $pdo->setAttribute(Database::mysqlAttribute('USE_BUFFERED_QUERY'), $buffered);
        }
    }

    /*
     * The first day of the month 12 months after $today's (YYYY-MM-DD), the end (not included) of the renewal chart's
     * 12 months
     */
    public function renewalChartEnd($today)
    {
        $first = new \DateTime(substr($today, 0, 7) . '-01');
        $first->modify('+12 months');
        return $first->format('Y-m-d');
    }

    /*
     * The first day of the Dashboard chart's hosting payments: $hosting_today (the hosting date, see
     * Hosting::hostingDate()), as Hosting Renewals and All Renewals count from it, so a projected renewal earlier this
     * month that has already passed isn't in this month's bar. While the hosting date is still in the month before
     * $today's (the user's date), the chart's months start with $today's, so it's the first of that month.
     */
    public function hostingChartStart($today, $hosting_today)
    {
        return max(substr($today, 0, 7) . '-01', (string) $hosting_today);
    }

    /*
     * The renewal chart's bars from renewalDomains() rows (an array, or renewalDomainsEach()'s generator): Overdue
     * (expiring before $today, shown only when there are some), then one per month from $today's month through the
     * 11th month after it. Each bar has its label, the number of domains, the cost of those with a fee and a rate, and
     * how many are left out of the cost for missing either ('missing'), of which 'no_fee' have no fee. $date_field is the row's date to place it by: expiry_date,
     * or renewal_date for renewalCerts() rows, so a certificate's cost falls when its order renews.
     */
    public function renewalMonths($rows, $today, $date_field = 'expiry_date')
    {
        $this_month = (int) substr($today, 0, 4) * 12 + (int) substr($today, 5, 2) - 1;

        $overdue = array('label' => _('Overdue'), 'count' => 0, 'cost' => 0.0, 'missing' => 0, 'no_fee' => 0,
            'overdue' => true);
        $months = array();
        for ($i = 0; $i < 12; $i++) {
            $month_number = ($this_month + $i) % 12 + 1;
            $year = intdiv($this_month + $i, 12);
            $months[$i] = array('label' => $this->monthName($month_number) . ' ' . $year, 'count' => 0, 'cost' => 0.0,
                'missing' => 0, 'no_fee' => 0, 'overdue' => false);
        }

        foreach ($rows as $row) {
            // A row read without the field (an older row shape) falls back to its expiry date
            $date = (string) ($row->{$date_field} ?? $row->expiry_date);
            if ($date < $today) {
                $bucket = &$overdue;
            } else {
                $index = (int) substr($date, 0, 4) * 12 + (int) substr($date, 5, 2) - 1 - $this_month;
                if ($index < 0 || $index > 11) continue;
                $bucket = &$months[$index];
            }
            $bucket['count']++;
            if ($row->has_fee && $row->has_rate) {
                // To the cent, as the row shows it, so the bars add up to the list's rows
                $bucket['cost'] += round((float) $row->converted_cost, 2);
            } else {
                $bucket['missing']++;
                if (!$row->has_fee) $bucket['no_fee']++;
            }
            unset($bucket);
        }

        return $overdue['count'] > 0 ? array_merge(array($overdue), $months) : $months;
    }

    /*
     * The hosting services' payments in the renewal chart's months, as month totals: for every service in any status
     * except Cancelled, each renewal date from $start through $end (YYYY-MM-DD, both included) that
     * Hosting::renewalsInRange() gives adds one term's cost to its month. A service whose stored date is before
     * $overdue_before (the hosting date, see Hosting::hostingDate()) has a renewal state (Hosting::renewalState()): an
     * overdue one's stored date goes in 'overdue' instead of its month, a stored date waiting for its renewal to be
     * confirmed goes in no bucket (it may already be paid, and it isn't overdue), and either way its later renewals are
     * projected into their months as usual. Returns 'YYYY-MM' (and 'overdue', when any service is) => array('count' =>
     * the payments, 'cost' => the cost of those with a fee and a rate, 'missing' => the payments left out of the cost for
     * missing either, 'no_fee' => those of them with no fee), or an empty list before the database update that adds the
     * hosting tables.
     */
    public function renewalHostingMonths($start, $end, $overdue_before = '')
    {
        $pdo = Database::getInstance()->cnxx;
        if (!Hosting::isAvailable($pdo)) return array();

        $stmt = $pdo->prepare("
            SELECT hs.expiry_date, hs.billing_term, hs.renewal_day, hs.active, hs.autorenew, (f.id IS NOT NULL) AS has_fee,
                (cc.id IS NOT NULL) AS has_rate, hs.total_cost * cc.conversion AS converted_cost
            FROM hosting_services AS hs
            LEFT JOIN hosting_fees AS f ON hs.fee_id = f.id
            LEFT JOIN currencies AS fc ON fc.id = f.currency_id
            LEFT JOIN currency_conversions AS cc ON cc.currency_id = fc.id AND cc.user_id = :user_id
            WHERE hs.active <> 0
              AND hs.expiry_date <= :end_date
            ORDER BY hs.id");
        $stmt->bindValue('user_id', (int) ($_SESSION['s_user_id'] ?? 0), \PDO::PARAM_INT);
        $stmt->bindValue('end_date', $end, \PDO::PARAM_STR);
        $stmt->execute();

        return $this->hostingMonths($stmt->fetchAll(), $start, $end, $overdue_before);
    }

    /*
     * Month totals of the payments of hosting service rows (expiry_date, billing_term, renewal_day, active, autorenew,
     * has_fee, has_rate, and converted_cost) from $start through $end, with the overdue stored dates before
     * $overdue_before (YYYY-MM-DD, or '' for none) in 'overdue' rather than their months, and those waiting for their
     * renewal to be confirmed in neither, as renewalHostingMonths() returns them. A row without active or autorenew
     * counts as Active without auto-renew. A service with a billing term outside the allowed list has no projected
     * payments, but an overdue stored date is still in 'overdue', as on Hosting Renewals.
     */
    public function hostingMonths($rows, $start, $end, $overdue_before = '')
    {
        $months = array();
        $add = function ($key, $has_cost, $cost, $has_fee) use (&$months) {
            if (!isset($months[$key])) $months[$key] = array('count' => 0, 'cost' => 0.0, 'missing' => 0, 'no_fee' => 0);
            $months[$key]['count']++;
            if ($has_cost) {
                $months[$key]['cost'] += round((float) $cost, 2);
            } else {
                $months[$key]['missing']++;
                if (!$has_fee) $months[$key]['no_fee']++;
            }
        };
        foreach ($rows as $row) {
            $has_cost = $row->has_fee && $row->has_rate;
            $stored = (string) $row->expiry_date;
            $state = $overdue_before !== '' ? Hosting::renewalState($row->active ?? Hosting::ACTIVE, $row->autorenew ?? 0,
                $stored, $row->billing_term, $overdue_before) : '';
            if ($state === Hosting::STATE_OVERDUE) $add('overdue', $has_cost, $row->converted_cost, $row->has_fee);
            // A billing term DomainMOD doesn't know gives no projected renewals (an overdue stored date is counted above)
            if (!Hosting::validTerm($row->billing_term)) continue;
            foreach (Hosting::renewalsInRange($stored, $row->billing_term, $row->renewal_day, $start, $end) as $date) {
                // A passed stored date leaves its own month: an overdue one is in the Overdue bar, and one waiting for
                // its renewal to be confirmed is in no bar
                if ($state !== '' && $date === $stored) continue;
                $add(substr($date, 0, 7), $has_cost, $row->converted_cost, $row->has_fee);
            }
        }
        return $months;
    }

    /*
     * The Dashboard's renewal chart's bars from renewalDomains() and renewalCerts() rows (arrays, or the generators of
     * renewalDomainsEach() and renewalCertsEach(), which are read in turn): renewalMonths() for each, lined up bar by bar. The Overdue bar is shown when either has overdue items, and the other gets an empty one. Each bar
     * has its label, whether it's the Overdue bar, its domains' and SSL certificates' renewalMonths() buckets, and the
     * costs together. With $hosting_months (renewalHostingMonths()'s month totals), each bar also has its hosting bucket,
     * matched to the month by its year and month (never by position), so a payment before the first month isn't shown,
     * and the Overdue bar's hosting bucket holds the overdue services' stored dates. An overdue service shows the
     * Overdue bar by itself, with empty domain and SSL certificate buckets. The months stay anchored to $today (the
     * user's date), while the hosting date has already decided which services are overdue.
     */
    public function renewalMonthsBoth($domain_rows, $cert_rows, $today, $hosting_months = null)
    {
        $domains = $this->renewalMonths($domain_rows, $today);
        $certs = $this->renewalMonths($cert_rows, $today, 'renewal_date');

        $empty = array('label' => _('Overdue'), 'count' => 0, 'cost' => 0.0, 'missing' => 0, 'no_fee' => 0, 'overdue' => true);
        $hosting_overdue = !empty($hosting_months['overdue']['count']);
        if ($hosting_overdue && empty($domains[0]['overdue']) && empty($certs[0]['overdue'])) {
            array_unshift($domains, $empty);
            array_unshift($certs, $empty);
        }
        if (!empty($domains[0]['overdue']) && empty($certs[0]['overdue'])) array_unshift($certs, $empty);
        if (!empty($certs[0]['overdue']) && empty($domains[0]['overdue'])) array_unshift($domains, $empty);

        $this_month = (int) substr($today, 0, 4) * 12 + (int) substr($today, 5, 2) - 1;
        $month_offset = 0;

        $months = array();
        foreach ($domains as $index => $domain_month) {
            $month = array(
                'label' => $domain_month['label'],
                'overdue' => $domain_month['overdue'],
                'domains' => $domain_month,
                'certs' => $certs[$index],
                'cost' => $domain_month['cost'] + $certs[$index]['cost']);
            if ($hosting_months !== null) {
                $hosting = array('label' => $domain_month['label'], 'count' => 0, 'cost' => 0.0, 'missing' => 0, 'no_fee' => 0,
                    'overdue' => $domain_month['overdue']);
                if ($domain_month['overdue']) {
                    if ($hosting_overdue) $hosting = array_merge($hosting, $hosting_months['overdue']);
                } else {
                    $key = sprintf('%04d-%02d', intdiv($this_month + $month_offset, 12), ($this_month + $month_offset) % 12 + 1);
                    $month_offset++;
                    if (isset($hosting_months[$key])) $hosting = array_merge($hosting, $hosting_months[$key]);
                }
                $month['hosting'] = $hosting;
                $month['cost'] += $hosting['cost'];
            }
            $months[] = $month;
        }
        return $months;
    }

    /*
     * The At-Risk Domains from renewalDomains() rows, the domains that might not renew: every overdue domain, and every
     * domain expiring from $today through $risk_end (the next 30 days) with auto-renewal off. With
     * renewalDomainsWithStatus() rows, a domain in that window without a transfer lock, or that the registry has on
     * hold or is deleting or restoring, is at risk too (an overdue one is listed anyway). A domain marked to drop (see
     * isDropping()) is listed only within the window, while auto-renewal is on, or for a transfer lock that's off while
     * it's still to renew, or a registry problem.
     */
    public function atRiskDomains($rows, $today, $risk_end)
    {
        return array_values(array_filter($rows, function ($row) use ($today, $risk_end) {
            // A domain the user means to drop (see RenewalDecision) isn't at risk of lapsing: within the window, it's
            // listed only while auto-renewal is on (it may renew), or for a transfer lock that's off or a registry problem
            if (self::isDropping($row)) {
                if ($row->expiry_date > $risk_end) return false;
                if ($row->autorenew == '1') return true;
                return isset($row->transfer_lock) && (($row->expiry_date >= $today
                    && (int) $row->transfer_lock === DomainStatus::LOCK_OFF) || (int) $row->registry_problem === 1);
            }
            if ($row->expiry_date < $today) return true;
            if ($row->expiry_date > $risk_end) return false;
            if ($row->autorenew != '1') return true;
            return isset($row->transfer_lock) && ((int) $row->transfer_lock === DomainStatus::LOCK_OFF
                || (int) $row->registry_problem === 1);
        }));
    }

    /*
     * Why an At-Risk Domains row is listed, as the report's reason keys, in the report's order: overdue (past its expiry
     * date), soon (due from $today through $soon_end, the next DUE_SOON_DAYS days, when it's given), autorenew (auto-renewal off, only while it's still to renew), nofee (no fee, or no conversion rate for its
     * currency), and with renewalDomainsWithStatus() rows, lock (no transfer lock, only while it's still to renew) and
     * registry (on hold, or being deleted or restored by the registry, whether overdue or not). A domain marked to drop
     * has dropping (auto-renewal on, so its registrar may renew it) instead of overdue, soon, and autorenew. The
     * report's tiles, its badges, and the Dashboard's line all count these, so they always agree.
     */
    public static function atRiskDomainReasons($row, $today, $soon_end = null)
    {
        $overdue = $row->expiry_date < $today;
        $keys = array();
        // A domain marked to drop (see isDropping()) has none of the lapse reasons (overdue, soon, and auto-renewal off),
        // and dropping instead while auto-renewal is on, overdue or not
        if (self::isDropping($row)) {
            if ($row->autorenew == '1') $keys[] = 'dropping';
            if (!$row->has_fee || !$row->has_rate) $keys[] = 'nofee';
            if (isset($row->transfer_lock)) {
                if (!$overdue && (int) $row->transfer_lock === DomainStatus::LOCK_OFF) $keys[] = 'lock';
                if ((int) $row->registry_problem === 1) $keys[] = 'registry';
            }
            return $keys;
        }
        if ($overdue) $keys[] = 'overdue';
        if (!$overdue && $soon_end !== null && $row->expiry_date <= $soon_end) $keys[] = 'soon';
        if (!$overdue && $row->autorenew != '1') $keys[] = 'autorenew';
        if (!$row->has_fee || !$row->has_rate) $keys[] = 'nofee';
        if (isset($row->transfer_lock)) {
            if (!$overdue && (int) $row->transfer_lock === DomainStatus::LOCK_OFF) $keys[] = 'lock';
            if ((int) $row->registry_problem === 1) $keys[] = 'registry';
        }
        return $keys;
    }

    /*
     * Whether a renewalDomains() row is a live domain whose current decision is Drop (RenewalDecision::current()), read
     * once Renew or Drop's columns are there. A row without them never is.
     */
    public static function isDropping($row)
    {
        if (!isset($row->renewal_decision)) return false;
        return RenewalDecision::current($row->renewal_decision, $row->renewal_decision_expiry, $row->expiry_date,
            $row->active) === RenewalDecision::STATE_DROP;
    }

    /*
     * The At-Risk SSL Certificates from renewalCerts() rows: every certificate whose Expiry Date or Order Expiry Date is
     * overdue or from $today through $risk_end (the next 30 days). DomainMOD doesn't record whether a certificate renews
     * itself, so every certificate in the window is listed. Each row gains its reasons:
     * - overdue, soon (due from $today through $soon_end, the next DUE_SOON_DAYS days, when it's given), and expiring
     *   (only when not overdue), all three for its Expiry Date, and none of them when the certificate has an order date
     *   and its Expiry Date was never set,
     * - order, when its order date is in the window or has passed, with order_ended saying whether it has passed,
     * - domain, with domain_problem naming what's wrong with its domain (never for a certificate with no domain),
     * - and nofee.
     * Each row also gains next_date (see SslOrderDate::nextDate()), when it wasn't read with one.
     */
    public function atRiskCerts($rows, $today, $risk_end, $soon_end = null)
    {
        $listed = array();
        foreach ($rows as $row) {
            $dates = (array) $row;
            $has_order = SslOrderDate::hasOrderDate($dates);
            $expiry_counts = !($has_order && SslOrderDate::expiryUnset($dates));
            $expiry_in = $expiry_counts && $row->expiry_date <= $risk_end;
            $order_in = $has_order && $dates['order_expiry_date'] <= $risk_end;
            if (!$expiry_in && !$order_in) continue;
            $reasons = array();
            if ($expiry_in && $row->expiry_date < $today) {
                $reasons[] = 'overdue';
            } elseif ($expiry_in) {
                if ($soon_end !== null && $row->expiry_date <= $soon_end) $reasons[] = 'soon';
                $reasons[] = 'expiring';
            }
            $row->order_ended = $order_in && $dates['order_expiry_date'] < $today;
            if ($order_in) $reasons[] = 'order';
            if (!isset($row->next_date)) $row->next_date = SslOrderDate::nextDate($dates);
            // A certificate with no domain (a NULL joined domain) has no domain problem, since it doesn't need one
            $row->domain_problem = '';
            if ($row->domain_id === null) {
                // No domain to check
            } elseif ($row->domain_active == '0') {
                $row->domain_problem = 'inactive';
            } elseif ($row->domain_expiry_date < $today) {
                $row->domain_problem = 'expired';
            } elseif ($row->domain_expiry_date < $row->expiry_date) {
                $row->domain_problem = 'first';
            }
            if ($row->domain_problem != '') $reasons[] = 'domain';
            if (!$row->has_fee || !$row->has_rate) $reasons[] = 'nofee';
            $row->reasons = $reasons;
            $listed[] = $row;
        }
        return $listed;
    }

    /*
     * The renewal chart's figures as a table (from renewalMonths()), for screen readers and people without JavaScript:
     * each bar's label, its number of domains (or SSL certificates, when $item is 'certs'), and its cost, noting any
     * left out of the cost
     */
    public function renewalMonthsTable($months, $item = 'domains')
    {
        $currency = new Currency();
        // Each month's "has no fee or rate" note links to its type's missing fees when any of its renewals has no fee
        $fee_notes = new FeeNotes(!empty($_SESSION['s_read_only']));
        $name = $item == 'certs' ? _('SSL Renewal Costs, Next 12 Months') : _('Renewal Costs, Next 12 Months');
        ob_start(); ?>

        <?php // The dense list style (see css/base.css), without DataTables: the months stay in order, Overdue first ?>
        <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8'); ?>">
        <table class="table domainmod-dense-table domainmod-table-start">
            <thead>
            <tr>
                <th scope="col"><?php echo _('Month'); ?></th>
                <th scope="col"><?php echo $item == 'certs' ? _('SSL Certificates') : _('Domains'); ?></th>
                <th scope="col"><?php echo _('Renewal Cost'); ?></th>
            </tr>
            </thead>
            <tbody><?php
            foreach ($months as $month) { ?>

                <tr>
                    <td><?php echo $month['label']; ?></td>
                    <td><?php echo number_format($month['count']); ?></td>
                    <td><?php echo $currency->format($month['cost'], $_SESSION['s_default_currency_symbol'], $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']); ?><?php
                    if ($month['missing'] > 0) { ?>
                        <br><span class="small text-body-secondary"><?php
                        if ($item == 'certs') {
                            echo $fee_notes->missingLink('ssl', sprintf(ngettext('%s SSL certificate has no fee or rate', '%s SSL certificates have no fee or rate', $month['missing']), number_format($month['missing'])), $month['no_fee']);
                        } else {
                            echo $fee_notes->missingLink('domains', sprintf(ngettext('%s domain has no fee or rate', '%s domains have no fee or rate', $month['missing']), number_format($month['missing'])), $month['no_fee']);
                        } ?></span><?php
                    } ?></td>
                </tr><?php

            } ?>

            </tbody>
        </table>
        </div><?php

        return ob_get_clean();
    }

    /*
     * The Dashboard's renewal chart's figures as a table (from renewalMonthsBoth()), for screen readers and people
     * without JavaScript: each bar's label, its domains' and SSL certificates' renewal costs (and its hosting services'
     * payments, when the bars have them), noting any left out of a cost, and the costs together
     */
    public function renewalMonthsBothTable($months)
    {
        $currency = new Currency();
        // Each month's "has no fee or rate" note links to its type's missing fees when any of its renewals has no fee
        $fee_notes = new FeeNotes(!empty($_SESSION['s_read_only']));
        $format = function ($amount) use ($currency) {
            return $currency->format($amount, $_SESSION['s_default_currency_symbol'], $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);
        };
        $with_hosting = isset($months[0]['hosting']);
        ob_start(); ?>

        <?php // The dense list style (see css/base.css), without DataTables: the months stay in order, Overdue first ?>
        <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('Renewal Costs, Next 12 Months'), ENT_QUOTES, 'UTF-8'); ?>">
        <table class="table domainmod-dense-table domainmod-table-start">
            <thead>
            <tr>
                <th scope="col"><?php echo _('Month'); ?></th>
                <th scope="col"><?php echo _('Domains'); ?></th><?php
                if ($with_hosting) { ?>
                    <th scope="col"><?php echo _('Hosting'); ?></th><?php
                } ?>
                <th scope="col"><?php echo _('SSL Certificates'); ?></th>
                <th scope="col"><?php echo _('Total Cost'); ?></th>
            </tr>
            </thead>
            <tbody><?php
            foreach ($months as $month) { ?>

                <tr>
                    <th scope="row"><?php echo $month['label']; ?></th>
                    <td><?php echo $format($month['domains']['cost']); ?><?php
                    if ($month['domains']['missing'] > 0) { ?>
                        <br><span class="small text-body-secondary"><?php echo $fee_notes->missingLink('domains', sprintf(ngettext('%s domain has no fee or rate', '%s domains have no fee or rate', $month['domains']['missing']), number_format($month['domains']['missing'])), $month['domains']['no_fee']); ?></span><?php
                    } ?></td><?php
                    if ($with_hosting) { ?>
                        <td><?php echo $format($month['hosting']['cost']); ?><?php
                        if ($month['hosting']['missing'] > 0) { ?>
                            <br><span class="small text-body-secondary"><?php echo $fee_notes->missingLink('hosting', sprintf(ngettext('%s hosting service has no fee or rate', '%s hosting services have no fee or rate', $month['hosting']['missing']), number_format($month['hosting']['missing'])), $month['hosting']['no_fee']); ?></span><?php
                        } ?></td><?php
                    } ?>
                    <td><?php echo $format($month['certs']['cost']); ?><?php
                    if ($month['certs']['missing'] > 0) { ?>
                        <br><span class="small text-body-secondary"><?php echo $fee_notes->missingLink('ssl', sprintf(ngettext('%s SSL certificate has no fee or rate', '%s SSL certificates have no fee or rate', $month['certs']['missing']), number_format($month['certs']['missing'])), $month['certs']['no_fee']); ?></span><?php
                    } ?></td>
                    <td><?php echo $format($month['cost']); ?></td>
                </tr><?php

            } ?>

            </tbody>
        </table>
        </div><?php

        return ob_get_clean();
    }

    /*
     * Every fee at a registrar with at least one live domain, and every live domain, with their amounts converted to
     * the user's currency, for TLD Price Comparison. Fees at registrars with no live domains are left out, since their
     * prices are usually out of date or were never real prices (such as $0 fees for domains kept for someone else). A
     * fee whose currency has no rate for the user is kept with has_rate 0, so the page can say how many were left out.
     * Each fee row gains its yearly price for each price type (the fee plus the misc fee) and its privacy fee, and each
     * domain its current yearly cost (its own fee's renewal and misc fees, plus privacy when privacy is on), as
     * Maintenance's fee update works out total_cost.
     */
    public function tldPrices()
    {
        $pdo = Database::getInstance()->cnxx;
        $user_id = (int) ($_SESSION['s_user_id'] ?? 0);

        $stmt = $pdo->prepare("
            SELECT f.id AS fee_id, f.registrar_id, r.name AS registrar_name, f.tld, f.initial_fee, f.renewal_fee,
                f.transfer_fee, f.privacy_fee, f.misc_fee, c.currency, (cc.id IS NOT NULL) AS has_rate,
                cc.conversion
            FROM fees AS f
            JOIN registrars AS r ON f.registrar_id = r.id
            JOIN currencies AS c ON f.currency_id = c.id
            LEFT JOIN currency_conversions AS cc ON cc.currency_id = f.currency_id AND cc.user_id = :user_id
            WHERE EXISTS (
                SELECT 1
                FROM domains AS live
                WHERE live.registrar_id = f.registrar_id
                  AND live.active NOT IN ('0', '10'))
            ORDER BY f.tld, r.name");
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $fees = $stmt->fetchAll();

        foreach ($fees as $fee) {
            $conversion = (float) $fee->conversion;
            $fee->price = array(
                'renewal' => ((float) $fee->renewal_fee + (float) $fee->misc_fee) * $conversion,
                'initial' => ((float) $fee->initial_fee + (float) $fee->misc_fee) * $conversion,
                'transfer' => ((float) $fee->transfer_fee + (float) $fee->misc_fee) * $conversion);
            $fee->converted = array(
                'renewal' => (float) $fee->renewal_fee * $conversion,
                'initial' => (float) $fee->initial_fee * $conversion,
                'transfer' => (float) $fee->transfer_fee * $conversion,
                'privacy' => (float) $fee->privacy_fee * $conversion,
                'misc' => (float) $fee->misc_fee * $conversion);
        }

        $stmt = $pdo->prepare("
            SELECT d.id, d.domain, d.tld, d.registrar_id, r.name AS registrar_name, d.privacy,
                (f.id IS NOT NULL) AS has_fee, (cc.id IS NOT NULL) AS has_rate,
                (f.renewal_fee + f.misc_fee + IF(d.privacy = '1', f.privacy_fee, 0)) * cc.conversion AS current_cost
            FROM domains AS d
            LEFT JOIN registrars AS r ON d.registrar_id = r.id
            LEFT JOIN fees AS f ON d.fee_id = f.id
            LEFT JOIN currencies AS fc ON fc.id = f.currency_id
            LEFT JOIN currency_conversions AS cc ON cc.currency_id = fc.id AND cc.user_id = :user_id
            WHERE d.active NOT IN ('0', '10')
            ORDER BY d.domain");
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $domains = $stmt->fetchAll();

        return array('fees' => $fees, 'domains' => $domains);
    }

    /*
     * TLD Price Comparison's overview from tldPrices(): one row per TLD that has at least one fee with a rate, with its
     * fees (cheapest first by renewal price), the cheapest and most expensive registrars (ties share), the spread, how
     * many registrars have a fee for it, and how many of the user's live domains use it. Sorted by domains, most first,
     * then by TLD. Also returns how many fees were left out for having no rate.
     */
    public function tldOverview($prices)
    {
        $by_tld = array();
        $left_out = 0;
        foreach ($prices['fees'] as $fee) {
            if (!$fee->has_rate) {
                $left_out++;
                continue;
            }
            $by_tld[$fee->tld][] = $fee;
        }

        $domain_counts = array();
        foreach ($prices['domains'] as $domain) {
            $domain_counts[$domain->tld] = ($domain_counts[$domain->tld] ?? 0) + 1;
        }

        $rows = array();
        foreach ($by_tld as $tld => $fees) {
            $rows[] = $this->tldRow((string) $tld, $fees, $domain_counts[$tld] ?? 0, 'renewal');
        }

        usort($rows, function ($a, $b) {
            if ($a['domains'] !== $b['domains']) return $b['domains'] - $a['domains'];
            return strcmp($a['tld'], $b['tld']);
        });

        return array('rows' => $rows, 'left_out' => $left_out);
    }

    /*
     * One TLD's fees ranked by a price type (renewal, initial, or transfer), cheapest first: the fees, the cheapest and
     * most expensive fees (ties share, compared to the cent), the spread, and the number of registrars
     */
    public function tldRow($tld, $fees, $domain_count, $price_type)
    {
        $ranked = $this->rankFees($fees, $price_type, 'registrar_name', 'registrar_id');

        return array(
            'tld' => $tld,
            'fees' => $ranked['fees'],
            'cheapest' => $ranked['cheapest'],
            'most_expensive' => $ranked['most_expensive'],
            'low' => $ranked['low'],
            'high' => $ranked['high'],
            'spread' => $ranked['spread'],
            'registrars' => $ranked['sellers'],
            'domains' => $domain_count);
    }

    /*
     * Fees ranked by a price type, cheapest first (ties by the seller's name, from $name_key): the cheapest and most
     * expensive fees by index (ties share, compared to the cent), the lowest and highest prices, the spread, and how
     * many sellers (registrars or SSL providers, from $seller_key) have a fee, for TLD Price Comparison and SSL Price
     * Comparison
     */
    private function rankFees($fees, $price_type, $name_key, $seller_key)
    {
        usort($fees, function ($a, $b) use ($price_type, $name_key) {
            $difference = round($a->price[$price_type], 2) <=> round($b->price[$price_type], 2);
            return $difference !== 0 ? $difference : strcmp($a->$name_key, $b->$name_key);
        });

        $low = round($fees[0]->price[$price_type], 2);
        $high = round($fees[count($fees) - 1]->price[$price_type], 2);
        $cheapest = $most_expensive = array();
        $sellers = array();
        foreach ($fees as $index => $fee) {
            if (round($fee->price[$price_type], 2) == $low) $cheapest[] = $index;
            if (round($fee->price[$price_type], 2) == $high) $most_expensive[] = $index;
            $sellers[$fee->$seller_key] = true;
        }

        return array(
            'fees' => $fees,
            'cheapest' => $cheapest,
            'most_expensive' => $most_expensive,
            'low' => $low,
            'high' => $high,
            'spread' => $high - $low,
            'sellers' => count($sellers));
    }

    /*
     * A potential saving's "% Saved" (on TLD Price Comparison and SSL Price Comparison): the saving as a share of the
     * domain's or certificate's current cost, as the table shows them (each rounded to the cent), as its text and its
     * sort value (see Format::percent()), so a $0.09 saving on $20.00 is 0.5% even when the unrounded saving is a hair
     * under $0.09. It's "-" (with an empty sort value) unless the current cost is above zero and the destination's cost
     * isn't negative.
     */
    public static function savedShare($row)
    {
        $current = round((float) $row['current'], 2);
        $saving = round((float) $row['saving'], 2);
        if (!($current > 0) || (float) $row['destination_cost'] < 0) return array('text' => '-', 'order' => '');
        return array('text' => Format::percent($saving, $current), 'order' => Format::percentOrder($saving, $current));
    }

    /*
     * TLD Price Comparison's potential savings from tldPrices(): every live domain on a TLD with fees (with rates) at
     * two or more registrars where another registrar's full yearly cost for that domain (renewal and misc, plus privacy
     * when the domain has privacy on) is lower than its current cost. The destination is the registrar with the lowest
     * full cost for that domain (ties: the first by name), worked out per domain. Sorted by saving, largest first. Also
     * returns how many domains on those TLDs were left out because their own fee is missing or has no rate.
     */
    public function tldSavings($prices)
    {
        $by_tld = array();
        foreach ($prices['fees'] as $fee) {
            if ($fee->has_rate) $by_tld[$fee->tld][] = $fee;
        }
        $compared = array();
        foreach ($by_tld as $tld => $fees) {
            $registrars = array();
            foreach ($fees as $fee) $registrars[$fee->registrar_id] = true;
            if (count($registrars) >= 2) $compared[$tld] = $fees;
        }

        $rows = array();
        $left_out = 0;
        foreach ($prices['domains'] as $domain) {
            if (!isset($compared[$domain->tld])) continue;
            if (!$domain->has_fee || !$domain->has_rate) {
                $left_out++;
                continue;
            }
            $current = round((float) $domain->current_cost, 2);
            $best = null;
            $best_cost = null;
            foreach ($compared[$domain->tld] as $fee) {
                if ((int) $fee->registrar_id === (int) $domain->registrar_id) continue;
                $cost = round($fee->price['renewal'] + ($domain->privacy == '1' ? $fee->converted['privacy'] : 0), 2);
                if ($best === null || $cost < $best_cost
                    || ($cost == $best_cost && strcmp($fee->registrar_name, $best->registrar_name) < 0)) {
                    $best = $fee;
                    $best_cost = $cost;
                }
            }
            if ($best !== null && $best_cost < $current) {
                $rows[] = array(
                    'domain' => $domain,
                    'current' => $current,
                    'destination' => $best,
                    'destination_cost' => $best_cost,
                    'saving' => $current - $best_cost);
            }
        }

        usort($rows, function ($a, $b) {
            $difference = round($b['saving'], 2) <=> round($a['saving'], 2);
            return $difference !== 0 ? $difference : strcmp($a['domain']->domain, $b['domain']->domain);
        });

        return array('rows' => $rows, 'left_out' => $left_out, 'tlds_compared' => count($compared));
    }

    /*
     * Every fee at an SSL provider with at least one live SSL certificate, with its amounts converted to the user's
     * currency, the user's active SSL certificates counted by type and provider, and each of those certificates, for
     * SSL Price Comparison. Fees at providers with no live certificates are left out, as tldPrices() leaves out
     * registrars with no live domains. A fee whose currency has no rate for the user is kept with has_rate 0, so the
     * page can say how many were left out. Each fee gains its yearly price for each price type (the fee plus the misc
     * fee), and each certificate its current yearly cost (its own fee's renewal and misc fees), as Maintenance's fee
     * update works out total_cost.
     */
    public function sslPrices()
    {
        $pdo = Database::getInstance()->cnxx;
        $user_id = (int) ($_SESSION['s_user_id'] ?? 0);

        $stmt = $pdo->prepare("
            SELECT f.id AS fee_id, f.ssl_provider_id, sslp.name AS ssl_provider_name, f.type_id, sslt.type,
                f.initial_fee, f.renewal_fee, f.misc_fee, c.currency, (cc.id IS NOT NULL) AS has_rate, cc.conversion
            FROM ssl_fees AS f
            JOIN ssl_providers AS sslp ON f.ssl_provider_id = sslp.id
            JOIN ssl_cert_types AS sslt ON f.type_id = sslt.id
            JOIN currencies AS c ON f.currency_id = c.id
            LEFT JOIN currency_conversions AS cc ON cc.currency_id = f.currency_id AND cc.user_id = :user_id
            WHERE EXISTS (
                SELECT 1
                FROM ssl_certs AS live
                WHERE live.ssl_provider_id = f.ssl_provider_id
                  AND live.active NOT IN ('0', '10'))
            ORDER BY sslt.type, sslp.name");
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $fees = $stmt->fetchAll();

        foreach ($fees as $fee) {
            $conversion = (float) $fee->conversion;
            $fee->price = array(
                'renewal' => ((float) $fee->renewal_fee + (float) $fee->misc_fee) * $conversion,
                'initial' => ((float) $fee->initial_fee + (float) $fee->misc_fee) * $conversion);
            $fee->converted = array(
                'renewal' => (float) $fee->renewal_fee * $conversion,
                'initial' => (float) $fee->initial_fee * $conversion,
                'misc' => (float) $fee->misc_fee * $conversion);
        }

        $certs = $pdo->query("
            SELECT type_id, ssl_provider_id, COUNT(*) AS certs
            FROM ssl_certs
            WHERE active NOT IN ('0')
            GROUP BY type_id, ssl_provider_id")->fetchAll();

        // The rate is joined on the fee's currency row, so a fee whose currency no longer exists has no rate
        $stmt = $pdo->prepare("
            SELECT sslc.id, sslc.name, sslc.type_id, sslt.type, sslc.ssl_provider_id, sslp.name AS ssl_provider_name,
                (f.id IS NOT NULL) AS has_fee, (cc.id IS NOT NULL) AS has_rate,
                (f.renewal_fee + f.misc_fee) * cc.conversion AS current_cost
            FROM ssl_certs AS sslc
            LEFT JOIN ssl_providers AS sslp ON sslc.ssl_provider_id = sslp.id
            LEFT JOIN ssl_cert_types AS sslt ON sslc.type_id = sslt.id
            LEFT JOIN ssl_fees AS f ON sslc.fee_id = f.id
            LEFT JOIN currencies AS fc ON fc.id = f.currency_id
            LEFT JOIN currency_conversions AS cc ON cc.currency_id = fc.id AND cc.user_id = :user_id
            WHERE sslc.active NOT IN ('0', '10')
            ORDER BY sslc.name, sslc.id");
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $certificates = $stmt->fetchAll();

        return array('fees' => $fees, 'certs' => $certs, 'certificates' => $certificates);
    }

    /*
     * SSL Price Comparison's overview from sslPrices(): one row per certificate type that has at least one fee with a
     * rate, as sslRow() ranks it by renewal price. Sorted by the user's active certificates of that type, most first,
     * then by type. Also returns how many fees were left out for having no rate.
     */
    public function sslOverview($prices)
    {
        $by_type = array();
        $left_out = 0;
        foreach ($prices['fees'] as $fee) {
            if (!$fee->has_rate) {
                $left_out++;
                continue;
            }
            $by_type[(int) $fee->type_id][] = $fee;
        }

        $cert_counts = array();
        foreach ($prices['certs'] as $row) {
            $cert_counts[(int) $row->type_id] = ($cert_counts[(int) $row->type_id] ?? 0) + (int) $row->certs;
        }

        $rows = array();
        foreach ($by_type as $type_id => $fees) {
            $rows[] = $this->sslRow($type_id, $fees, $cert_counts[$type_id] ?? 0, 'renewal');
        }

        usort($rows, function ($a, $b) {
            if ($a['certs'] !== $b['certs']) return $b['certs'] - $a['certs'];
            return strcmp($a['type'], $b['type']);
        });

        return array('rows' => $rows, 'left_out' => $left_out);
    }

    /*
     * One certificate type's fees ranked by a price type (renewal or initial), cheapest first: the fees, the cheapest
     * and most expensive fees (ties share, compared to the cent), the spread, and the number of providers
     */
    public function sslRow($type_id, $fees, $cert_count, $price_type)
    {
        $ranked = $this->rankFees($fees, $price_type, 'ssl_provider_name', 'ssl_provider_id');

        return array(
            'type_id' => (int) $type_id,
            'type' => (string) $ranked['fees'][0]->type,
            'fees' => $ranked['fees'],
            'cheapest' => $ranked['cheapest'],
            'most_expensive' => $ranked['most_expensive'],
            'low' => $ranked['low'],
            'high' => $ranked['high'],
            'spread' => $ranked['spread'],
            'providers' => $ranked['sellers'],
            'certs' => (int) $cert_count);
    }

    /*
     * SSL Price Comparison's potential savings from sslPrices(), as tldSavings() works them out for domains: every
     * active certificate of a type with fees (with rates) at two or more providers where another provider's yearly
     * cost for that type (renewal and misc) is lower than its current cost. The destination is the provider with the
     * lowest cost (ties: the first by name), worked out per certificate. Sorted by saving, largest first. Also returns
     * how many certificates of those types were left out because their own fee is missing or has no rate, and how many
     * types were compared.
     */
    public function sslSavings($prices)
    {
        $by_type = array();
        foreach ($prices['fees'] as $fee) {
            if ($fee->has_rate) $by_type[(int) $fee->type_id][] = $fee;
        }
        $compared = array();
        foreach ($by_type as $type_id => $fees) {
            $providers = array();
            foreach ($fees as $fee) $providers[$fee->ssl_provider_id] = true;
            if (count($providers) >= 2) $compared[$type_id] = $fees;
        }

        $rows = array();
        $left_out = 0;
        foreach ($prices['certificates'] ?? array() as $cert) {
            if (!isset($compared[(int) $cert->type_id])) continue;
            if (!$cert->has_fee || !$cert->has_rate) {
                $left_out++;
                continue;
            }
            $current = round((float) $cert->current_cost, 2);
            $best = null;
            $best_cost = null;
            foreach ($compared[(int) $cert->type_id] as $fee) {
                if ((int) $fee->ssl_provider_id === (int) $cert->ssl_provider_id) continue;
                $cost = round($fee->price['renewal'], 2);
                if ($best === null || $cost < $best_cost
                    || ($cost == $best_cost && strcmp($fee->ssl_provider_name, $best->ssl_provider_name) < 0)) {
                    $best = $fee;
                    $best_cost = $cost;
                }
            }
            if ($best !== null && $best_cost < $current) {
                $rows[] = array(
                    'cert' => $cert,
                    'current' => $current,
                    'destination' => $best,
                    'destination_cost' => $best_cost,
                    'saving' => $current - $best_cost);
            }
        }

        usort($rows, function ($a, $b) {
            $difference = round($b['saving'], 2) <=> round($a['saving'], 2);
            if ($difference !== 0) return $difference;
            $difference = strcmp($a['cert']->name, $b['cert']->name);
            return $difference !== 0 ? $difference : (int) $a['cert']->id <=> (int) $b['cert']->id;
        });

        return array('rows' => $rows, 'left_out' => $left_out, 'types_compared' => count($compared));
    }

    /*
     * The Renewal Calendar's weeks for $month (YYYY-MM): one array of seven dates (YYYY-MM-DD) per week, Sunday first,
     * with null for the days before the month starts and after it ends, so every week is a full row
     */
    public function calendarWeeks($month)
    {
        $day = new \DateTime($month . '-01');
        $days_in_month = (int) $day->format('t');
        $week = array_fill(0, (int) $day->format('w'), null);
        $weeks = array();
        for ($i = 1; $i <= $days_in_month; $i++) {
            $week[] = $month . '-' . sprintf('%02d', $i);
            if (count($week) === 7) {
                $weeks[] = $week;
                $week = array();
            }
        }
        if ($week) $weeks[] = array_pad($week, 7, null);
        return $weeks;
    }

    // A month's name (1 to 12), translated, as the Cost by Month reports show it
    public function monthName($month)
    {
        $names = array(1 => _('January'), 2 => _('February'), 3 => _('March'), 4 => _('April'), 5 => _('May'),
            6 => _('June'), 7 => _('July'), 8 => _('August'), 9 => _('September'), 10 => _('October'),
            11 => _('November'), 12 => _('December'));
        return $names[(int) $month] ?? '';
    }

} //@formatter:on
