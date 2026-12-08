<?php
/**
 * /classes/DomainMOD/ProfitLossReport.php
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
 * Reporting -> Profit and Loss (reporting/domains/profit-loss.php, its table's JSON endpoint profit-loss-data.php, and
 * their exports, section 9 of .data/plans/PROFIT-LOSS-PLAN.local.md). Every query is built here from fixed parts: the
 * request's values only pick from fixed lists (the view, status, flag, sort column, and direction), or are bound (the
 * dates, the segment, and the user), never placed in the SQL.
 *
 * By Domain and the grouped views work each domain's lifetime figures out with DomainLedger::figures(), the same rules
 * the edit page uses, reading the domains in scope in id order, a batch at a time, with each batch's ledger rows read in
 * groups bounded by their size. Only each domain's results are kept (packed into a short string), never every row, and
 * only then are they filtered by the flag, totalled, sorted, and paged, so the counts, totals, and pages always agree.
 * A grouped view joins each domain's figures to one attribute of the domain and keeps only each group's totals. By Month
 * and By Year are cash flow: the entries dated in the range, added up by the database as exact DECIMAL(65,2) sums, with
 * the estimated renewal years (when they're on) worked out from the same per-domain pass.
 *
 * Money is exact everywhere: each row is converted and rounded to cents on its own (DomainLedger::viewerSql()), the
 * totals add whole cents as integers and fold them into exact decimal strings before they could get near PHP's integer
 * limit, and ROI is sorted by its exact ratio (DomainLedger::compareRatios()) wherever two ratios are too close for a
 * float to tell apart.
 */
class ProfitLossReport
{
    // The views: By Domain (the default), the two over-time views, and the grouped views
    const VIEWS = array('domain', 'month', 'year', 'registrar', 'category', 'owner', 'tld', 'method', 'marketplace');
    const OVER_TIME = array('month', 'year');
    const GROUPED = array('registrar', 'category', 'owner', 'tld', 'method', 'marketplace');

    // The status filter
    const STATUSES = array('all', 'held', 'closed', 'sold', 'expired');

    // The flags, in the order the notes list them
    const FLAGS = array('at-fee', 'estimated', 'not-estimated', 'stored-rate', 'no-rate', 'no-purchase', 'no-sale',
        'sale-not-sold', 'unknown-date');

    // The flags every view offers (the rest are By Domain's and the grouped views' only), and the estimate flags, which
    // need estimates on
    const EVERY_VIEW_FLAGS = array('at-fee', 'estimated', 'stored-rate', 'no-rate');
    const ESTIMATE_FLAGS = array('estimated', 'not-estimated');

    // The exports: export_data must be exactly one of these strings
    const EXPORTS = array('1', 'entries', 'offers');

    // By Month's chart covers at most this many months, and a grouped view's chart this many groups, with the rest as one
    const MAX_CHART_MONTHS = 120;
    const MAX_CHART_GROUPS = 20;

    // The domains each batch reads, and the rough size of a ledger row and of a domain once read into PHP, which bound
    // each group of rows read at once to ListQuery::EXPORT_GROUP_BYTES
    const KEY_BATCH = 500;
    const ROW_BYTES = 1500;
    const DOMAIN_BYTES = 2000;

    // The size an export's ledger row or offer is counted at, besides its notes
    const EXPORT_ROW_BYTES = 1024;

    // Whole cents are folded into the exact total before they could reach PHP's integer limit (on 32-bit PHP too, where
    // two amounts of INT_DIGITS digits added to a total below this still fit)
    const FOLD_AT = PHP_INT_SIZE >= 8 ? 4000000000000000000 : 1000000000;

    // The most digits of whole cents cents() returns as an integer: 18 always fit in a 64-bit integer, and 9 in a 32-bit one
    const INT_DIGITS = PHP_INT_SIZE >= 8 ? 18 : 9;

    // pack()'s code for one field, and its size in bytes: a 64-bit integer, or on 32-bit PHP (which can't pack one) a
    // 32-bit integer, which holds every field there, since cents past INT_DIGITS digits go as strings
    const PACK_CODE = PHP_INT_SIZE >= 8 ? 'q' : 'l';
    const PACK_BYTES = PHP_INT_SIZE >= 8 ? 8 : 4;

    // A domain's results, packed into a string (see pack()), by position
    const F_ID = 0;
    const F_ACTIVE = 1;
    const F_ACQUIRED = 2;
    const F_ACQ_PURCHASE = 3;
    const F_METHOD = 4;
    const F_CLOSED = 5;
    const F_CLOSING = 6;
    const F_PURCHASE = 7;
    const F_RENEWALS = 8;
    const F_RENEWAL_COUNT = 9;
    const F_OTHER_COSTS = 10;
    const F_SALE_FEES = 11;
    const F_COSTS = 12;
    const F_SALE_PRICE = 13;
    const F_OTHER_INCOME = 14;
    const F_INCOME = 15;
    const F_PROFIT = 16;
    const F_COMPLETE = 17;
    const F_DAYS = 18;
    const F_ASKING = 19;
    const F_OFFERS = 20;
    const F_FOR_SALE = 21;
    const F_EST_POSSIBLE = 22;
    const F_EST_YEARS = 23;
    const F_EST_AMOUNT = 24;
    const F_EST_NO_RATE = 25;
    const F_AT_FEE = 26;
    const F_STORED = 27;
    const F_NO_RATE = 28;
    const F_OLDEST_RATE = 29;
    const F_REASONS = 30;
    const F_SALE_NOT_SOLD = 31;
    const F_HAS_SALE = 32;
    const FIELDS = 33;

    // A blank date, Days Held, or Asking Price in the packed results, and an Asking Price with no rate
    const BLANK = -1;
    const NO_RATE_PRICE = -2;

    // The incomplete reasons (DomainLedger::incompleteReasons()) as bits
    const REASON_BITS = array('no-purchase' => 1, 'no-sale' => 2, 'purchase-after-closing' => 4, 'no-rate' => 8,
        'unknown-date' => 16, 'estimated' => 32);

    // The special groups, keyed apart from every real group (whose keys start with a letter and a colon)
    const NO_PURCHASE_GROUP = '*no-purchase';
    const NO_SALE_GROUP = '*no-sale';
    const NO_MARKETPLACE_GROUP = '*no-marketplace';

    protected $pdo;
    protected $user_id;
    protected $viewer;
    protected $today;
    protected $offers_available;
    protected $fees = null;
    protected $group_names = array();

    /*
     * $viewer is the viewer's default currency as viewerCurrency() reads it, $today the viewer's today, and
     * $offers_available whether the offers part is there (DomainOffers::isAvailable())
     */
    public function __construct(\PDO $pdo, $user_id, array $viewer, $today, $offers_available)
    {
        $this->pdo = $pdo;
        $this->user_id = (int) $user_id;
        $this->viewer = $viewer;
        $this->today = (string) $today;
        $this->offers_available = (bool) $offers_available;
    }

    /*
     * ===== The request =====
     */

    // A view from the request, or By Domain for anything else
    public static function view($value)
    {
        return is_string($value) && in_array($value, self::VIEWS, true) ? $value : 'domain';
    }

    // A status from the request, or All for anything else
    public static function status($value)
    {
        return is_string($value) && in_array($value, self::STATUSES, true) ? $value : 'all';
    }

    public static function isOverTime($view)
    {
        return in_array($view, self::OVER_TIME, true);
    }

    public static function isGrouped($view)
    {
        return in_array($view, self::GROUPED, true);
    }

    /*
     * The flags a view offers: the entry flags and estimated in every view (estimated only while estimates are on), and
     * the domain flags in By Domain and the grouped views, unknown-date only with no date range (a range never lists a
     * closed domain whose closing date is Unknown)
     */
    public static function offeredFlags($view, $estimates, $has_range)
    {
        $flags = array();
        foreach (self::FLAGS as $flag) {
            if (in_array($flag, self::ESTIMATE_FLAGS, true) && !$estimates) continue;
            if (self::isOverTime($view) && !in_array($flag, self::EVERY_VIEW_FLAGS, true)) continue;
            if ($flag === 'unknown-date' && $has_range) continue;
            $flags[] = $flag;
        }
        return $flags;
    }

    // A flag from the request, or '' (no flag) for an unknown one or one the view doesn't offer
    public static function flag($value, $view, $estimates, $has_range)
    {
        return is_string($value) && in_array($value, self::offeredFlags($view, $estimates, $has_range), true) ? $value : '';
    }

    /*
     * The export asked for: export_data exactly '1' (the view), 'entries', or 'offers', compared as strings (so
     * '1anything' draws the page), or ''. Export Offers is only offered in By Domain and the grouped views.
     */
    public static function exportRequested(array $get, $view)
    {
        $value = $get['export_data'] ?? null;
        if (!is_string($value) || !in_array($value, self::EXPORTS, true)) return '';
        if ($value === 'offers' && self::isOverTime($view)) return '';
        return $value;
    }

    /*
     * The report's state from the request ($_GET): the view, status, segment, date range (checked with
     * Date::validRange(), so a malformed or reversed range is an error and no range), estimates (exactly '1'), and the
     * flag, which must be one the view offers
     */
    public static function request(array $get)
    {
        $view = self::view($get['view'] ?? '');
        $status = self::status($get['status'] ?? '');
        $estimates = ($get['estimates'] ?? '') === '1';
        $segid = filter_var(is_string($get['segid'] ?? null) ? $get['segid'] : '', FILTER_VALIDATE_INT,
            array('options' => array('min_range' => 1, 'max_range' => min(PHP_INT_MAX, 4294967295))));
        $segid = $segid === false ? 0 : $segid;
        $range = is_string($get['daterange'] ?? null) ? trim($get['daterange']) : '';
        $range_error = false;
        $start = '';
        $end = '';
        if ($range !== '') {
            if (Date::validRange($range)) {
                $start = substr($range, 0, 10);
                $end = substr($range, -10);
            } else {
                $range_error = true;
                $range = '';
            }
        }
        $flag = self::flag($get['flag'] ?? '', $view, $estimates, $start !== '');
        return array('view' => $view, 'status' => $status, 'estimates' => $estimates, 'segid' => $segid,
            'daterange' => $range, 'start' => $start, 'end' => $end, 'range_error' => $range_error, 'flag' => $flag);
    }

    // The query string for a state, with any values in $changes replacing its own ('' or null leaves a value out)
    public static function query(array $request, array $changes = array())
    {
        $values = array('view' => $request['view'] === 'domain' ? '' : $request['view'],
            'status' => $request['status'] === 'all' ? '' : $request['status'],
            'segid' => $request['segid'] ? (string) $request['segid'] : '', 'daterange' => $request['daterange'],
            'estimates' => $request['estimates'] ? '1' : '', 'flag' => $request['flag']);
        foreach ($changes as $key => $value) $values[$key] = $value;
        return http_build_query(array_filter($values, function ($value) {
            return $value !== '' && $value !== null;
        }), '', '&');
    }

    /*
     * ===== Labels =====
     */

    public static function viewLabels()
    {
        return array('domain' => _('By Domain'), 'month' => _('By Month'), 'year' => _('By Year'),
            'registrar' => _('By Registrar'), 'category' => _('By Category'), 'owner' => _('By Owner'),
            'tld' => _('By TLD'), 'method' => _('By Acquisition Method'), 'marketplace' => _('By Marketplace'));
    }

    // What a grouped view's groups are, as one group's name is introduced ("Marketplace: Sedo")
    public static function groupLabels()
    {
        return array('registrar' => _('Registrar'), 'category' => _('Category'), 'owner' => _('Owner'), 'tld' => _('TLD'),
            'method' => _('Acquisition Method'), 'marketplace' => _('Marketplace'));
    }

    public static function statusLabels()
    {
        return array('all' => _('All'), 'held' => _('Held'), 'closed' => _('Closed'), 'sold' => _('Sold'),
            'expired' => _('Expired'));
    }

    // The special groups' names and their short descriptions (for the chart's tooltips and accessible labels)
    public static function specialGroups()
    {
        return array(
            self::NO_PURCHASE_GROUP => array(_('No Purchase Recorded'), _('domains with no purchase in the ledger')),
            self::NO_SALE_GROUP => array(_('No Sale Recorded'), _('domains with no sale in the ledger')),
            self::NO_MARKETPLACE_GROUP => array(_('No Marketplace'), _('sales recorded without a marketplace')));
    }

    /*
     * ===== The SQL =====
     */

    // The status filter's condition on domains (d)
    public static function statusSql($status)
    {
        switch ($status) {
            case 'held':
                return " AND d.active NOT IN ('0', '10')";
            case 'closed':
                return " AND d.active IN ('0', '10')";
            case 'sold':
                return " AND d.active = '10'";
            case 'expired':
                return " AND d.active = '0'";
        }
        return '';
    }

    // The segment's condition on domains (d), matched by name as the Domains list does, whatever the domain's status
    protected static function segmentSql($segid, array &$params, $name = 'seg_id')
    {
        if (!$segid) return '';
        $params[$name] = (int) $segid;
        return " AND d.domain IN (SELECT sgd.domain FROM segment_data AS sgd WHERE sgd.segment_id = :" . $name . ")";
    }

    // The viewer's stored rate for a ledger row ($alias), bound to the user (the JOIN DomainLedger::viewerSql() reads)
    protected function rateJoin($alias, $rate_alias, $name, array &$params)
    {
        $params[$name] = $this->user_id;
        return " LEFT JOIN currency_conversions AS " . $rate_alias . " ON " . $rate_alias . ".currency_id = " . $alias
            . ".currency_id AND " . $rate_alias . ".user_id = :" . $name;
    }

    /*
     * By Domain's and the grouped views' domains, as FROM and WHERE on domains (d), and their bound values: the domains
     * with at least one ledger row, by status and segment, and with a date range, the closed domains whose closing date
     * is in it and the held domains with an entry dated in it (a closed domain whose closing date is Unknown is then
     * never listed)
     */
    public function domainScope($status, $segid, $start, $end)
    {
        $params = array();
        $sql = " FROM domains AS d WHERE EXISTS (SELECT 1 FROM domain_transactions AS sdt WHERE sdt.domain_id = d.id)"
            . self::statusSql($status) . self::segmentSql($segid, $params);
        if ($start !== '') {
            $sql .= " AND ((d.active IN ('0', '10') AND d.status_date <> '" . DomainLedger::NOT_SET . "'"
                . " AND d.status_date >= :closed_start AND d.status_date <= :closed_end)"
                . " OR (d.active NOT IN ('0', '10') AND EXISTS (SELECT 1 FROM domain_transactions AS rdt"
                . " WHERE rdt.domain_id = d.id AND rdt.transaction_date >= :entry_start AND rdt.transaction_date <= :entry_end)))";
            $params['closed_start'] = $start;
            $params['closed_end'] = $end;
            $params['entry_start'] = $start;
            $params['entry_end'] = $end;
        }
        return array($sql, $params);
    }

    // Whether anything at all has been recorded
    public function hasEntries()
    {
        $stmt = $this->pdo->prepare("
            SELECT id
            FROM domain_transactions
            LIMIT 1");
        $stmt->execute();
        $found = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $found !== false && $found !== null;
    }

    /*
     * The cash flow entries: each ledger row dated in the range (every row with no range), of the domains the status and
     * segment pick, with its period (cf_period, by $period 'month' or 'year'), id, date, type, domain, source, and value for the viewer
     * (DomainLedger::viewerSql()), as a derived table's SQL and its bound values
     */
    public function cashFlowSql($period, $status, $segid, $start, $end)
    {
        $params = array();
        $period_sql = $period === 'year' ? "DATE_FORMAT(t.transaction_date, '%Y')" : "DATE_FORMAT(t.transaction_date, '%Y-%m')";
        $sql = "SELECT " . $period_sql . " AS cf_period, t.id, t.transaction_date, t.type, t.domain_id, t.source, "
            . DomainLedger::viewerSql('t', 'cfr', $this->viewer['id'])
            . " FROM domain_transactions AS t JOIN domains AS d ON d.id = t.domain_id"
            . $this->rateJoin('t', 'cfr', 'rate_user', $params)
            . " WHERE 1 = 1" . self::statusSql($status) . self::segmentSql($segid, $params);
        if ($start !== '') {
            $sql .= " AND t.transaction_date >= :entry_start AND t.transaction_date <= :entry_end";
            $params['entry_start'] = $start;
            $params['entry_end'] = $end;
        }
        return array($sql, $params);
    }

    // The cash flow entries a flag picks (on the derived table x): At Fee, converted at a stored rate, or with no rate
    public static function cashFlowFlagSql($flag)
    {
        switch ($flag) {
            case 'at-fee':
                return " WHERE x.source = '" . DomainLedger::SOURCE_AT_FEE . "'";
            case 'stored-rate':
                return " WHERE x.rate_kind = 'stored'";
            case 'no-rate':
                return " WHERE x.rate_kind = 'none'";
        }
        return '';
    }

    // The cash flow's sums (on the derived table x): money in, money out (each leaving out entries with no rate), and how
    // many entries there are, as By Month and By Year add them up
    protected static function cashFlowSumsSql()
    {
        $income = "'" . implode("', '", DomainLedger::INCOME_TYPES) . "'";
        return " CAST(SUM(CASE WHEN x.type IN (" . $income . ") AND x.value IS NOT NULL THEN x.value ELSE 0 END) AS DECIMAL(65,2)) AS money_in,"
            . " CAST(SUM(CASE WHEN x.type NOT IN (" . $income . ") AND x.value IS NOT NULL THEN x.value ELSE 0 END) AS DECIMAL(65,2)) AS money_out,"
            . " COUNT(*) AS entries";
    }

    /*
     * One calendar year's figures (YYYY), as By Year shows that year's row with every status, no segment, and no
     * estimates (the report's defaults), for the Reporting page's card: array('net' (money in minus money out),
     * 'entries' (the entries dated in the year), 'valued' (those with a rate, which the sums count)). One read, through
     * the ledger's date index.
     */
    public function yearFigures($year)
    {
        $year = sprintf('%04d', (int) $year);
        list($inner, $params) = $this->cashFlowSql('year', 'all', 0, $year . '-01-01', $year . '-12-31');
        $stmt = $this->pdo->prepare("SELECT" . self::cashFlowSumsSql() . ", SUM(x.value IS NOT NULL) AS valued"
            . " FROM (" . $inner . ") AS x");
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: array();
        $stmt->closeCursor();
        $in = DomainLedger::amount($row['money_in'] ?? '0') ?? '0.00';
        $out = DomainLedger::amount($row['money_out'] ?? '0') ?? '0.00';
        return array('net' => DomainLedger::subtract($in, $out), 'entries' => (int) ($row['entries'] ?? 0),
            'valued' => (int) ($row['valued'] ?? 0));
    }

    /*
     * ===== Money =====
     */

    // A two-decimal amount string as whole cents: an integer, or, for an amount too large for one (a converted amount
    // can be, since a rate goes up to 99,999,999.9999), the cents as a string of digits, which is kept exact
    public static function cents($amount)
    {
        $amount = DomainLedger::amount($amount) ?? '0.00';
        $digits = ltrim(str_replace(array('-', '.'), '', $amount), '0');
        if (strlen($digits) > self::INT_DIGITS) return ($amount[0] === '-' ? '-' : '') . $digits;
        return (int) str_replace('.', '', $amount);
    }

    // Whole cents (an integer or a string of digits, see cents()) as a two-decimal amount string
    public static function centsText($cents)
    {
        // An integer is read by its digits too, so the most negative one (which has no positive integer) works
        $cents = is_string($cents) ? $cents : (string) (int) $cents;
        $negative = $cents !== '' && $cents[0] === '-';
        $digits = str_pad(ltrim($cents, '-'), 3, '0', STR_PAD_LEFT);
        return ($negative ? '-' : '') . substr($digits, 0, -2) . '.' . substr($digits, -2);
    }

    // $a minus $b in whole cents, exact whatever their size
    public static function centsMinus($a, $b)
    {
        if (is_int($a) && is_int($b)) {
            $difference = $a - $b;
            if (is_int($difference)) return $difference;
        }
        return self::cents(DomainLedger::subtract(self::centsText($a), self::centsText($b)));
    }

    // An exact total: whole cents added as an integer, folded into a decimal string before they could overflow
    protected static function total()
    {
        return array('0.00', 0);
    }

    protected static function addTo(array &$total, $cents)
    {
        if (is_string($cents)) {
            $total[0] = DomainLedger::add($total[0], self::centsText($cents));
            return;
        }
        $sum = $total[1] + (int) $cents;
        // (an integer that can't be added without overflowing, such as a 10-digit difference on 32-bit PHP, goes into
        // the exact total instead)
        if (!is_int($sum)) {
            $total[0] = DomainLedger::add($total[0], self::centsText((int) $cents));
            return;
        }
        $total[1] = $sum;
        if ($total[1] > self::FOLD_AT || $total[1] < -self::FOLD_AT) {
            $total[0] = DomainLedger::add($total[0], self::centsText($total[1]));
            $total[1] = 0;
        }
    }

    protected static function totalText(array $total)
    {
        return DomainLedger::add($total[0], self::centsText($total[1]));
    }

    // A YYYY-MM-DD date as a number (20260131), or 0 for a blank one
    protected static function dateNumber($date)
    {
        $date = substr((string) $date, 0, 10);
        return DomainLedger::isRealDate($date) ? (int) str_replace('-', '', $date) : 0;
    }

    // A dateNumber() back as YYYY-MM-DD, or ''
    public static function numberDate($number)
    {
        $number = (int) $number;
        if ($number <= 0) return '';
        $text = str_pad((string) $number, 8, '0', STR_PAD_LEFT);
        return substr($text, 0, 4) . '-' . substr($text, 4, 2) . '-' . substr($text, 6, 2);
    }

    // An amount in its own currency for the viewer: as it is in the viewer's currency, otherwise converted with the
    // stored rate and rounded to cents on its own, or null with no rate (a stored 0.0000 counts as none)
    protected function forViewer($amount, $currency_id, $conversion)
    {
        if ((int) $currency_id === (int) $this->viewer['id']) return DomainLedger::amount($amount);
        if ($conversion === null || DomainLedger::compare((string) $conversion, '0') <= 0) return null;
        return DomainLedger::multiply($amount, (string) $conversion);
    }

    // Every fee with its viewer rate, by id, read once (the estimate prices each slot at the domain's renewal fee)
    protected function fees()
    {
        if ($this->fees !== null) return $this->fees;
        $params = array('fee_user' => $this->user_id);
        $stmt = $this->pdo->prepare("
            SELECT f.id, f.renewal_fee, f.misc_fee, f.privacy_fee, f.currency_id, fcc.conversion
            FROM fees AS f
            LEFT JOIN currency_conversions AS fcc ON fcc.currency_id = f.currency_id AND fcc.user_id = :fee_user");
        $stmt->execute($params);
        $this->fees = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $fee) {
            $this->fees[(int) $fee['id']] = $fee;
        }
        $stmt->closeCursor();
        return $this->fees;
    }

    // A domain's fee as DomainLedger::figures() reads it for the estimate, or null with none
    protected function domainFee(array $domain)
    {
        $fees = $this->fees();
        $fee = $fees[(int) $domain['fee_id']] ?? null;
        if ($fee === null) return null;
        $amount = DomainLedger::yearCost($fee, $domain['privacy']);
        return array('amount' => $amount, 'currency_id' => (int) $fee['currency_id'],
            'value' => $this->forViewer($amount, $fee['currency_id'], $fee['conversion']));
    }

    /*
     * ===== The per-domain pass =====
     */

    /*
     * Each domain $scope_sql picks (FROM and WHERE on domains d, see domainScope()), in id order, a batch at a time, with
     * its figures (DomainLedger::figures(), with the estimate when $estimates is on): $each($domain, $figures) is called
     * once per domain. Each batch's ledger rows are read in groups whose size is bounded (ListQuery::byteGroups()), and
     * nothing is kept after the call.
     */
    public function scan($scope_sql, array $params, $estimates, callable $each, $batch = self::KEY_BATCH)
    {
        $batch = max(1, (int) $batch);
        $after = 0;
        $offers = $this->offers_available ? DomainOffers::COUNT_SQL : "0";

        do {

            $key_params = $params + array('ks_after' => $after, 'sale_user' => $this->user_id);
            $stmt = $this->pdo->prepare("SELECT d.id, d.domain, d.active, d.status_date, d.insert_time, d.expiry_date, d.fee_id,"
                . " d.privacy, d.registrar_id, d.cat_id, d.owner_id, d.tld, d.for_sale, d.asking_price, d.sale_currency_id,"
                . " ssc.conversion AS sale_conversion, " . $offers . " AS offers,"
                . " (SELECT COUNT(*) FROM domain_transactions AS kdt WHERE kdt.domain_id = d.id) AS ks_rows"
                . str_replace(" FROM domains AS d", " FROM domains AS d LEFT JOIN currency_conversions AS ssc"
                    . " ON ssc.currency_id = d.sale_currency_id AND ssc.user_id = :sale_user", $scope_sql)
                . " AND d.id > :ks_after ORDER BY d.id LIMIT " . $batch);
            $stmt->execute($key_params);
            $keys = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$keys) return;

            foreach ($keys as $n => $key) {
                $keys[$n]['ks_bytes'] = (int) $key['ks_rows'] * self::ROW_BYTES + self::DOMAIN_BYTES;
            }

            foreach (ListQuery::byteGroups($keys) as $group) {

                $rows = $this->ledgerRows(array_column($group, 'id'));
                foreach ($group as $domain) {
                    $input = array('active' => $domain['active'], 'status_date' => $domain['status_date'],
                        'added' => $domain['insert_time'], 'expiry_date' => $domain['expiry_date'],
                        'fee' => $estimates ? $this->domainFee($domain) : null);
                    $figures = DomainLedger::figures($input, $rows[(int) $domain['id']] ?? array(), $this->today, $estimates);
                    $each($domain, $figures);
                }
                unset($rows);

            }

            $after = (int) end($keys)['id'];

        } while (count($keys) === $batch);
    }

    // The ledger rows of some domains, by domain id, each as DomainLedger::figures() reads it, converted for the viewer
    protected function ledgerRows(array $domain_ids)
    {
        $params = array();
        $placeholders = array();
        foreach (array_values($domain_ids) as $n => $id) {
            $params['lr' . $n] = (int) $id;
            $placeholders[] = ':lr' . $n;
        }
        if (!$placeholders) return array();
        $join = $this->rateJoin('t', 'lrc', 'rate_user', $params);
        $stmt = $this->pdo->prepare("SELECT " . DomainLedger::figureColumns('t') . ", "
            . DomainLedger::viewerSql('t', 'lrc', $this->viewer['id'])
            . " FROM domain_transactions AS t" . $join
            . " WHERE t.domain_id IN (" . implode(', ', $placeholders) . ")"
            . " ORDER BY t.domain_id, t.transaction_date, t.id");
        $stmt->execute($params);
        $rows = array();
        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $rows[(int) $row['domain_id']][] = $row;
        }
        $stmt->closeCursor();
        return $rows;
    }

    // A domain's results from its figures, as a list by the F_ positions (every value a whole number)
    public function results(array $domain, array $figures)
    {
        $estimate = $figures['estimate'];
        $reasons = 0;
        foreach ($figures['reasons'] as $reason) $reasons |= self::REASON_BITS[$reason] ?? 0;

        // The asking price of a held domain for sale, for the viewer
        $asking = self::BLANK;
        if (!$figures['closed'] && (int) $domain['for_sale'] === 1 && !DomainLedger::isZero($domain['asking_price'])) {
            $value = $this->forViewer($domain['asking_price'], $domain['sale_currency_id'], $domain['sale_conversion']);
            $asking = $value === null ? self::NO_RATE_PRICE : self::cents($value);
        }

        $result = array_fill(0, self::FIELDS, 0);
        $result[self::F_ID] = (int) $domain['id'];
        $result[self::F_ACTIVE] = (int) $domain['active'];
        $result[self::F_ACQUIRED] = self::dateNumber($figures['acquired']);
        $result[self::F_ACQ_PURCHASE] = $figures['acquired_purchase'] ? 1 : 0;
        $result[self::F_METHOD] = (int) $figures['method'];
        $result[self::F_CLOSED] = $figures['closed'] ? 1 : 0;
        $result[self::F_CLOSING] = self::dateNumber($figures['closing']);
        $result[self::F_PURCHASE] = self::cents($figures['purchase']);
        $result[self::F_RENEWALS] = self::cents($figures['renewals']);
        $result[self::F_RENEWAL_COUNT] = (int) $figures['renewal_count'];
        $result[self::F_OTHER_COSTS] = self::cents($figures['other_costs']);
        $result[self::F_SALE_FEES] = self::cents($figures['sale_fees']);
        $result[self::F_COSTS] = self::cents($figures['costs']);
        $result[self::F_SALE_PRICE] = self::cents($figures['sale_price']);
        $result[self::F_OTHER_INCOME] = self::cents($figures['other_income']);
        $result[self::F_INCOME] = self::cents($figures['income']);
        $result[self::F_PROFIT] = self::cents($figures['profit']);
        $result[self::F_COMPLETE] = $figures['complete'] ? 1 : 0;
        $result[self::F_DAYS] = $figures['days'] === null ? self::BLANK : (int) $figures['days'];
        $result[self::F_ASKING] = $asking;
        $result[self::F_OFFERS] = (int) $domain['offers'];
        $result[self::F_FOR_SALE] = (int) $domain['for_sale'] === 1 ? 1 : 0;
        $result[self::F_EST_POSSIBLE] = is_array($estimate) && $estimate['possible'] ? 1 : 0;
        $result[self::F_EST_YEARS] = is_array($estimate) ? (int) $estimate['years'] : 0;
        $result[self::F_EST_AMOUNT] = is_array($estimate) ? self::cents($estimate['amount']) : 0;
        $result[self::F_EST_NO_RATE] = is_array($estimate) ? (int) $estimate['no_rate'] : 0;
        $result[self::F_AT_FEE] = (int) $figures['at_fee'];
        $result[self::F_STORED] = (int) $figures['stored'];
        $result[self::F_NO_RATE] = (int) $figures['no_rate'];
        $result[self::F_OLDEST_RATE] = self::dateNumber($figures['oldest_rate']);
        $result[self::F_REASONS] = $reasons;
        $result[self::F_SALE_NOT_SOLD] = $figures['sale_not_sold'] ? 1 : 0;
        $result[self::F_HAS_SALE] = $figures['sale_marketplace'] === null ? 0 : 1;
        return $result;
    }

    // Whether a domain's results match a flag ('' matches every domain)
    public static function matchesFlag(array $result, $flag)
    {
        switch ($flag) {
            case 'at-fee':
                return $result[self::F_AT_FEE] > 0;
            case 'estimated':
                return $result[self::F_EST_YEARS] > 0;
            case 'not-estimated':
                return $result[self::F_EST_POSSIBLE] === 0;
            case 'stored-rate':
                return $result[self::F_STORED] > 0;
            case 'no-rate':
                return $result[self::F_NO_RATE] > 0;
            case 'no-purchase':
                return $result[self::F_ACQ_PURCHASE] === 0;
            case 'no-sale':
                return ($result[self::F_REASONS] & self::REASON_BITS['no-sale']) !== 0;
            case 'sale-not-sold':
                return $result[self::F_SALE_NOT_SOLD] === 1;
            case 'unknown-date':
                return $result[self::F_CLOSED] === 1 && $result[self::F_CLOSING] === 0;
        }
        return true;
    }

    // The notes' counts, before any are added
    protected static function emptyNotes()
    {
        $notes = array();
        foreach (self::FLAGS as $flag) $notes[$flag] = array('domains' => 0, 'rows' => 0, 'years' => 0, 'oldest' => '');
        return $notes;
    }

    // A domain's results added to the notes' counts
    protected static function noteDomain(array &$notes, array $result)
    {
        foreach (self::FLAGS as $flag) {
            if (!self::matchesFlag($result, $flag)) continue;
            $notes[$flag]['domains']++;
            if ($flag === 'at-fee') $notes[$flag]['rows'] += $result[self::F_AT_FEE];
            if ($flag === 'stored-rate') {
                $notes[$flag]['rows'] += $result[self::F_STORED];
                $oldest = self::numberDate($result[self::F_OLDEST_RATE]);
                if ($oldest !== '' && ($notes[$flag]['oldest'] === '' || strcmp($oldest, $notes[$flag]['oldest']) < 0)) {
                    $notes[$flag]['oldest'] = $oldest;
                }
            }
            if ($flag === 'no-rate') $notes[$flag]['rows'] += $result[self::F_NO_RATE];
            if ($flag === 'estimated') $notes[$flag]['years'] += $result[self::F_EST_YEARS];
        }
    }

    // The ROI ratio as a float, for sorting. The shown ROI and the Average ROI are exact (see DomainLedger::roiPercent()).
    protected static function roiFloat(array $result)
    {
        if (!self::hasRoi($result)) return null;
        return $result[self::F_PROFIT] / $result[self::F_COSTS];
    }

    /*
     * A ROI as an exact percentage with ten decimals, for the Average ROI, which averages these and rounds the mean to two
     * decimals, so one domain's average matches its own ROI (DomainLedger::roiPercent())
     */
    protected static function roiExact(array $result)
    {
        return DomainLedger::roiPercent(array(self::centsText($result[self::F_PROFIT]), self::centsText($result[self::F_COSTS])), 10);
    }

    /*
     * Whether a domain's results have an ROI: complete, with costs above 0, and either closed or with some income. A held
     * domain with no income yet has no ROI, rather than -100%.
     */
    public static function hasRoi(array $result)
    {
        return $result[self::F_COMPLETE] === 1 && $result[self::F_COSTS] > 0
            && ($result[self::F_CLOSED] === 1 || $result[self::F_INCOME] > 0);
    }

    /*
     * ===== By Domain and the grouped views =====
     */

    // By Domain's columns, in order, as key => heading, with the estimate columns while estimates are on and Offers
    // while the offers part is there
    public function domainColumns($estimates)
    {
        $columns = array('domain' => _('Domain'), 'acquired' => _('Acquired'), 'method' => _('Method'),
            'purchase' => _('Purchase'), 'renewals' => _('Renewals and Transfers'), 'other_costs' => _('Other Costs'),
            'costs' => _('Total Costs'), 'closed' => _('Closed'), 'sale_price' => _('Sale Price'),
            'sale_fees' => _('Sale Fees'), 'income' => _('Income'), 'profit' => _('Profit or Loss'), 'roi' => _('ROI'),
            'days' => _('Days Held'), 'asking' => _('Asking Price'));
        if ($this->offers_available) $columns['offers'] = _('Offers');
        if ($estimates) {
            $columns['estimate'] = _('Estimated Renewals');
            $columns['profit_estimate'] = _('Profit or Loss Including Estimates');
        }
        return $columns;
    }

    // The key that ties a table drawn with one set of columns to its requests, so a change since asks for a reload
    public function layoutKey($estimates)
    {
        return ($estimates ? 'e' : 'n') . ($this->offers_available ? 'o' : 'n') . (int) $this->viewer['id'];
    }

    // A sort request from DataTables' order list (column indexes and directions), checked against the columns: the first
    // known column and direction, or the domain ascending
    public function sortFrom(array $order, $estimates)
    {
        $keys = array_keys($this->domainColumns($estimates));
        foreach ($order as $entry) {
            $index = is_array($entry) && is_string($entry['column'] ?? null) && ctype_digit($entry['column']) ? (int) $entry['column'] : -1;
            $direction = is_array($entry) && is_string($entry['dir'] ?? null) ? strtolower($entry['dir']) : '';
            if (!isset($keys[$index]) || !in_array($direction, array('asc', 'desc'), true)) continue;
            return array($keys[$index], $direction);
        }
        return array('domain', 'asc');
    }

    // A domain's sort value for a column (a float, with a blank value lowest), or null for Domain, which sorts by name
    protected static function sortValue(array $result, $column, array $method_ranks)
    {
        $amount = array('purchase' => self::F_PURCHASE, 'renewals' => self::F_RENEWALS, 'other_costs' => self::F_OTHER_COSTS,
            'costs' => self::F_COSTS, 'sale_price' => self::F_SALE_PRICE, 'sale_fees' => self::F_SALE_FEES,
            'income' => self::F_INCOME, 'profit' => self::F_PROFIT, 'estimate' => self::F_EST_AMOUNT, 'offers' => self::F_OFFERS);
        if (isset($amount[$column])) return (float) $result[$amount[$column]];
        switch ($column) {
            case 'acquired':
                return (float) $result[self::F_ACQUIRED] * 2 + $result[self::F_ACQ_PURCHASE];
            case 'method':
                return $result[self::F_METHOD] === 0 ? -INF : (float) ($method_ranks[$result[self::F_METHOD]] ?? 0);
            case 'closed':
                if ($result[self::F_CLOSED] === 0) return -INF;
                return $result[self::F_CLOSING] === 0 ? 0.0 : (float) $result[self::F_CLOSING];
            case 'roi':
                $roi = self::roiFloat($result);
                return $roi === null ? -INF : $roi;
            case 'days':
                return $result[self::F_DAYS] === self::BLANK ? -INF : (float) $result[self::F_DAYS];
            case 'asking':
                return $result[self::F_ASKING] < 0 ? -INF : (float) $result[self::F_ASKING];
            case 'profit_estimate':
                return (float) (self::centsMinus($result[self::F_PROFIT], $result[self::F_EST_AMOUNT]));
        }
        return null;
    }

    // The methods' ranks by label, so Method sorts alphabetically in the viewer's language
    protected static function methodRanks()
    {
        $labels = DomainLedger::methods();
        asort($labels, SORT_STRING | SORT_FLAG_CASE);
        return array_flip(array_keys($labels));
    }

    /*
     * By Domain or a grouped view ($request from request(), with 'sort' as sortFrom() gives it for By Domain): every
     * domain in scope worked out once (see scan()), the notes counted over all of them, and then only the domains the
     * flag picks totalled, and for By Domain kept and sorted, or for a grouped view added to their groups. Returns
     * array('count', 'totals' (exact strings: income, costs, profit, held_costs, estimate, profit_estimate), 'sold',
     * 'held', 'roi' (the average ROI's percentage with two decimals, or ''), 'roi_count', 'estimate_years',
     * 'estimate_domains', 'estimate_no_rate', 'notes', and 'results' with 'names' (By Domain, sorted) or 'groups' with
     * 'ids' (a grouped view, the listed domains' ids, for its exports).
     */
    public function domainReport(array $request)
    {
        $view = $request['view'];
        $grouped = self::isGrouped($view);
        $flag = $request['flag'];
        list($column, $direction) = $request['sort'] ?? array('domain', 'asc');
        list($scope, $params) = $this->domainScope($request['status'], $request['segid'], $request['start'], $request['end']);

        $state = array('count' => 0, 'sold' => 0, 'held' => 0, 'roi_sum' => '0', 'roi_count' => 0, 'estimate_years' => 0,
            'estimate_domains' => 0, 'estimate_no_rate' => 0, 'notes' => self::emptyNotes(), 'results' => array(),
            'names' => array(), 'ids' => array(), 'sort' => array(), 'groups' => array());
        $totals = array('income' => self::total(), 'costs' => self::total(), 'profit' => self::total(),
            'held_costs' => self::total(), 'estimate' => self::total(), 'profit_estimate' => self::total(),
            'purchase' => self::total(), 'renewals' => self::total(), 'other_costs' => self::total(),
            'sale_price' => self::total(), 'sale_fees' => self::total());
        $method_ranks = self::methodRanks();

        $this->scan($scope, $params, $request['estimates'],
            function (array $domain, array $figures) use (&$state, &$totals, $flag, $grouped, $view, $column, $method_ranks) {
                $result = $this->results($domain, $figures);
                self::noteDomain($state['notes'], $result);
                if (!self::matchesFlag($result, $flag)) return;

                $state['count']++;
                self::addTo($totals['income'], $result[self::F_INCOME]);
                self::addTo($totals['costs'], $result[self::F_COSTS]);
                self::addTo($totals['profit'], $result[self::F_PROFIT]);
                self::addTo($totals['purchase'], $result[self::F_PURCHASE]);
                self::addTo($totals['renewals'], $result[self::F_RENEWALS]);
                self::addTo($totals['other_costs'], $result[self::F_OTHER_COSTS]);
                self::addTo($totals['sale_price'], $result[self::F_SALE_PRICE]);
                self::addTo($totals['sale_fees'], $result[self::F_SALE_FEES]);
                self::addTo($totals['estimate'], $result[self::F_EST_AMOUNT]);
                self::addTo($totals['profit_estimate'], self::centsMinus($result[self::F_PROFIT], $result[self::F_EST_AMOUNT]));
                if ($result[self::F_ACTIVE] === DomainLedger::STATUS_SOLD) $state['sold']++;
                if ($result[self::F_CLOSED] === 0) {
                    $state['held']++;
                    self::addTo($totals['held_costs'], $result[self::F_COSTS]);
                }
                // Average ROI covers the complete closed domains with costs above 0
                if ($result[self::F_CLOSED] === 1 && self::hasRoi($result)) {
                    $state['roi_sum'] = DomainLedger::addExact($state['roi_sum'], self::roiExact($result));
                    $state['roi_count']++;
                }
                if ($result[self::F_EST_YEARS] > 0) {
                    $state['estimate_domains']++;
                    $state['estimate_years'] += $result[self::F_EST_YEARS];
                }
                $state['estimate_no_rate'] += $result[self::F_EST_NO_RATE];

                if ($grouped) {
                    $this->addToGroup($state['groups'], $this->groupKey($view, $domain, $figures), $result);
                    $state['ids'][] = $result[self::F_ID];
                    return;
                }
                $state['results'][] = self::pack($result);
                $state['names'][] = (string) $domain['domain'];
                $state['ids'][] = $result[self::F_ID];
                $state['sort'][] = self::sortValue($result, $column, $method_ranks);
            });

        $report = array('count' => $state['count'], 'sold' => $state['sold'], 'held' => $state['held'],
            'roi' => $state['roi_count'] > 0 ? (string) DomainLedger::divide($state['roi_sum'], (string) $state['roi_count'], 2) : '',
            'roi_count' => $state['roi_count'], 'estimate_years' => $state['estimate_years'],
            'estimate_domains' => $state['estimate_domains'], 'estimate_no_rate' => $state['estimate_no_rate'],
            'notes' => $state['notes'], 'totals' => array_map(array(self::class, 'totalText'), $totals));

        if ($grouped) {
            $report['groups'] = $this->finishGroups($view, $state['groups']);
            $report['ids'] = $state['ids'];
            return $report;
        }

        list($report['results'], $report['names']) = self::sortResults($state['results'], $state['names'], $state['ids'],
            $state['sort'], $column, $direction);
        return $report;
    }

    /*
     * By Domain's packed results sorted: by name (Domain), or by the column's sort value, with the name and then the id
     * as the tie-breakers. ROI values too close for floats to order are put in order by their exact ratios.
     */
    protected static function sortResults(array $results, array $names, array $ids, array $sort, $column, $direction)
    {
        if (!$results) return array(array(), array());
        $order = $direction === 'desc' ? SORT_DESC : SORT_ASC;
        if ($column === 'domain' || !$sort || $sort[0] === null) {
            array_multisort($names, $order, SORT_STRING, $ids, SORT_ASC, SORT_NUMERIC, $results);
            return array($results, $names);
        }
        array_multisort($sort, $order, SORT_NUMERIC, $names, SORT_ASC, SORT_STRING, $ids, SORT_ASC, SORT_NUMERIC, $results);
        if ($column === 'roi') {
            list($results, $names) = self::exactRoiRuns($results, $names, $sort, $order);
        }
        return array($results, $names);
    }

    // Runs of ROI values too close for floats to order, put in order by their exact ratios (then name, then id)
    protected static function exactRoiRuns(array $results, array $names, array $sort, $order)
    {
        $count = count($results);
        $start = 0;
        while ($start < $count) {
            $end = $start;
            while ($end + 1 < $count && is_finite($sort[$start]) && is_finite($sort[$end + 1])
                && abs($sort[$end + 1] - $sort[$start]) <= 1e-12 * max(abs($sort[$start]), abs($sort[$end + 1]), 1e-300)) {
                $end++;
            }
            if ($end > $start) {
                $run = array();
                for ($i = $start; $i <= $end; $i++) $run[] = array($results[$i], $names[$i]);
                usort($run, function ($a, $b) use ($order) {
                    $ra = self::unpack($a[0]);
                    $rb = self::unpack($b[0]);
                    $cmp = DomainLedger::compareRatios(self::centsText($ra[self::F_PROFIT]), self::centsText($ra[self::F_COSTS]),
                        self::centsText($rb[self::F_PROFIT]), self::centsText($rb[self::F_COSTS]));
                    if ($order === SORT_DESC) $cmp = -$cmp;
                    return $cmp ?: (strcmp($a[1], $b[1]) ?: ($ra[self::F_ID] <=> $rb[self::F_ID]));
                });
                foreach ($run as $i => $item) {
                    $results[$start + $i] = $item[0];
                    $names[$start + $i] = $item[1];
                }
            }
            $start = $end + 1;
        }
        return array($results, $names);
    }

    // A domain's results (a list by the F_ positions) packed into a string, PACK_BYTES a field, to keep 100,000 domains small
    public static function pack(array $result)
    {
        $big = '';
        foreach ($result as $field => $value) {
            if (is_string($value)) {
                $big .= ' ' . $field . ':' . $value;
                $result[$field] = 0;
            }
        }
        return pack(self::PACK_CODE . self::FIELDS, ...$result) . $big;
    }

    // A domain's packed results as a list by the F_ positions
    public static function unpack($packed)
    {
        $result = array_values(unpack(self::PACK_CODE . self::FIELDS, $packed));
        // Whole cents too large for an integer (see cents()) follow the packed fields as " field:digits"
        if (strlen($packed) > self::FIELDS * self::PACK_BYTES) {
            foreach (explode(' ', ltrim(substr($packed, self::FIELDS * self::PACK_BYTES))) as $item) {
                list($field, $value) = explode(':', $item, 2);
                $result[(int) $field] = $value;
            }
        }
        return $result;
    }

    /*
     * The group a domain joins in a grouped view: its current registrar, category, owner, or TLD, the method of the
     * Purchase row that sets Acquired (or No Purchase Recorded), or the marketplace of its earliest Sale row (or No Sale
     * Recorded, or No Marketplace for a Sale without one). Real groups' keys start with a letter and a colon, and the
     * special groups' with an asterisk, so no name can be mistaken for a special group.
     */
    protected function groupKey($view, array $domain, array $figures)
    {
        switch ($view) {
            case 'registrar':
                return 'r:' . (int) $domain['registrar_id'];
            case 'category':
                return 'c:' . (int) $domain['cat_id'];
            case 'owner':
                return 'o:' . (int) $domain['owner_id'];
            case 'tld':
                return 't:' . (string) $domain['tld'];
            case 'method':
                return $figures['acquired_purchase'] ? 'm:' . (int) $figures['method'] : self::NO_PURCHASE_GROUP;
            case 'marketplace':
                if ($figures['sale_marketplace'] === null) return self::NO_SALE_GROUP;
                return (int) $figures['sale_marketplace'] === 0 ? self::NO_MARKETPLACE_GROUP : 'p:' . (int) $figures['sale_marketplace'];
        }
        return '';
    }

    // A domain's results added to its group's totals
    protected function addToGroup(array &$groups, $key, array $result)
    {
        if (!isset($groups[$key])) {
            $groups[$key] = array('count' => 0, 'sold' => 0, 'held' => 0, 'income' => self::total(), 'costs' => self::total(),
                'profit' => self::total(), 'held_costs' => self::total(), 'estimate' => self::total(),
                'profit_estimate' => self::total(), 'roi_sum' => '0', 'roi_count' => 0,
                'estimate_years' => 0, 'estimate_no_rate' => 0);
        }
        $group = &$groups[$key];
        $group['count']++;
        self::addTo($group['income'], $result[self::F_INCOME]);
        self::addTo($group['costs'], $result[self::F_COSTS]);
        self::addTo($group['profit'], $result[self::F_PROFIT]);
        self::addTo($group['estimate'], $result[self::F_EST_AMOUNT]);
        self::addTo($group['profit_estimate'], self::centsMinus($result[self::F_PROFIT], $result[self::F_EST_AMOUNT]));
        $group['estimate_years'] += $result[self::F_EST_YEARS];
        $group['estimate_no_rate'] += $result[self::F_EST_NO_RATE];
        if ($result[self::F_ACTIVE] === DomainLedger::STATUS_SOLD) $group['sold']++;
        if ($result[self::F_CLOSED] === 0) {
            $group['held']++;
            self::addTo($group['held_costs'], $result[self::F_COSTS]);
        }
        if ($result[self::F_CLOSED] === 1 && self::hasRoi($result)) {
            $group['roi_sum'] = DomainLedger::addExact($group['roi_sum'], self::roiExact($result));
            $group['roi_count']++;
        }
    }

    /*
     * The groups with their names, as a list sorted by name (the special groups after the real ones): each with 'key',
     * 'name' (as stored, HTML-escaped as the other asset names are, for the table), 'text' (plain, for the chart and
     * the export), 'special', 'description' (a special group's), and its totals as exact strings
     */
    protected function finishGroups($view, array $groups)
    {
        $names = $this->groupNames($view);
        $special = self::specialGroups();
        $list = array();
        foreach ($groups as $key => $group) {
            $key = (string) $key;
            if (isset($special[$key])) {
                $name = htmlspecialchars($special[$key][0], ENT_QUOTES, 'UTF-8');
                $text = $special[$key][0];
                $description = $special[$key][1];
            } else {
                $id = substr($key, 2);
                if ($view === 'tld') {
                    $text = '.' . $id;
                    $name = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
                } elseif ($view === 'method') {
                    $text = DomainLedger::methods()[(int) $id] ?? _('Other');
                    $name = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
                } else {
                    // A name as stored is HTML-escaped already
                    $name = isset($names[(int) $id]) ? (string) $names[(int) $id] : htmlspecialchars('#' . $id, ENT_QUOTES, 'UTF-8');
                    $text = html_entity_decode($name, ENT_QUOTES, 'UTF-8');
                }
                $description = '';
            }
            $list[] = array('key' => $key, 'name' => $name, 'text' => $text, 'special' => isset($special[$key]),
                'description' => $description, 'count' => $group['count'], 'sold' => $group['sold'], 'held' => $group['held'],
                'income' => self::totalText($group['income']), 'costs' => self::totalText($group['costs']),
                'profit' => self::totalText($group['profit']), 'held_costs' => self::totalText($group['held_costs']),
                'estimate' => self::totalText($group['estimate']),
                'profit_estimate' => self::totalText($group['profit_estimate']), 'estimate_years' => $group['estimate_years'],
                'estimate_no_rate' => $group['estimate_no_rate'],
                'roi' => $group['roi_count'] > 0 ? (string) DomainLedger::divide($group['roi_sum'], (string) $group['roi_count'], 2) : '',
                'roi_count' => $group['roi_count']);
        }
        usort($list, function ($a, $b) {
            return ($a['special'] <=> $b['special']) ?: (strcasecmp($a['text'], $b['text']) ?: strcmp($a['key'], $b['key']));
        });
        return $list;
    }

    // The names of a grouped view's groups by id, read once (registrars, categories, owners, or marketplaces)
    protected function groupNames($view)
    {
        $tables = array('registrar' => 'registrars', 'category' => 'categories', 'owner' => 'owners',
            'marketplace' => 'marketplaces');
        if (!isset($tables[$view])) return array();
        if (!isset($this->group_names[$view])) {
            $stmt = $this->pdo->prepare("
                SELECT id, `name`
                FROM " . $tables[$view]);
            $stmt->execute();
            $this->group_names[$view] = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
            $stmt->closeCursor();
        }
        return $this->group_names[$view];
    }

    /*
     * A grouped view's chart: the profit or loss of the groups with the largest absolute values (MAX_CHART_GROUPS),
     * largest first, and the rest as one bar. Returns array('labels', 'values' (exact strings), 'titles' (each bar's
     * tooltip title), 'italic' (the bars shown in italics: the special groups and the rest), 'rest' (how many groups the
     * last bar holds, 0 for none)).
     */
    public static function groupChart(array $groups, $view)
    {
        $ordered = $groups;
        usort($ordered, function ($a, $b) {
            $abs = function ($amount) {
                return ltrim($amount, '-');
            };
            return DomainLedger::compare($abs($b['profit']), $abs($a['profit'])) ?: strcasecmp($a['text'], $b['text']);
        });
        $kept = array_slice($ordered, 0, self::MAX_CHART_GROUPS);
        $rest = array_slice($ordered, self::MAX_CHART_GROUPS);
        $group_label = self::groupLabels()[$view] ?? '';
        $chart = array('labels' => array(), 'values' => array(), 'titles' => array(), 'italic' => array(), 'rest' => count($rest));
        foreach ($kept as $index => $group) {
            $chart['labels'][] = $group['text'];
            $chart['values'][] = $group['profit'];
            // TRANSLATORS: A chart bar's name, such as "Marketplace: Sedo", or a special group's with what it holds, such
            // as "No Sale Recorded: domains with no sale in the ledger". %1$s is the first part and %2$s the second.
            $chart['titles'][] = $group['special'] ? sprintf(_('%1$s: %2$s'), $group['text'], $group['description'])
                : sprintf(_('%1$s: %2$s'), $group_label, $group['text']);
            if ($group['special']) $chart['italic'][] = $index;
        }
        if ($rest) {
            $sum = '0.00';
            foreach ($rest as $group) $sum = DomainLedger::add($sum, $group['profit']);
            // TRANSLATORS: A chart's last bar, the groups not shown on their own added together. %s is how many.
            $label = sprintf(_('All Other Groups (%s)'), number_format(count($rest)));
            $chart['labels'][] = $label;
            $chart['values'][] = $sum;
            $chart['titles'][] = $label;
            $chart['italic'][] = count($kept);
        }
        return $chart;
    }

    // An amount for the viewer, as the report shows it (exact, see Currency::formatDecimal()), with the symbol as stored
    public function money(Currency $currency, $amount)
    {
        return $currency->formatDecimal($amount, $this->viewer['symbol'], $this->viewer['order'], $this->viewer['space']);
    }

    // The same amount as plain text, for a card or a chart's tooltip (the symbol decoded)
    public function moneyText(Currency $currency, $amount)
    {
        return $currency->formatDecimal($amount, html_entity_decode($this->viewer['symbol'], ENT_QUOTES, 'UTF-8'),
            $this->viewer['order'], $this->viewer['space']);
    }

    // The Incomplete badge, naming what's missing (its reasons as bits, see REASON_BITS), or '' for complete figures
    public static function incompleteBadge($reasons)
    {
        $labels = array();
        foreach (DomainLedger::incompleteReasons() as $code => $label) {
            if (((int) $reasons & (self::REASON_BITS[$code] ?? 0)) !== 0) $labels[] = $label;
        }
        if (!$labels) return '';
        $text = htmlspecialchars(implode(', ', $labels), ENT_QUOTES, 'UTF-8');
        return '<span class="badge text-bg-warning" tabindex="0" data-bs-toggle="tooltip" data-bs-title="' . $text . '">'
            . htmlspecialchars(_('Incomplete'), ENT_QUOTES, 'UTF-8') . '<span class="visually-hidden">: ' . $text . '</span></span>';
    }

    // The missing items of incomplete figures as plain text (the export's Complete column), or '' for complete figures
    public static function incompleteText($reasons)
    {
        $labels = array();
        foreach (DomainLedger::incompleteReasons() as $code => $label) {
            if (((int) $reasons & (self::REASON_BITS[$code] ?? 0)) !== 0) $labels[] = $label;
        }
        return implode(', ', $labels);
    }

    /*
     * One domain's row in By Domain's table, as HTML cells in domainColumns()' order: the domain linked to its edit page
     * with its status, For Sale, and Incomplete badges, then its figures. $name is the domain as stored.
     */
    public function domainCells(array $result, $name, $estimates, Layout $layout, Currency $currency, $web_root)
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $money = function ($cents) use ($currency) {
            return $this->money($currency, self::centsText($cents));
        };
        $edit = $web_root . '/domains/edit.php?did=' . $result[self::F_ID];

        $domain = '';
        $badges = DomainListColumns::statusBadges();
        if (isset($badges[(string) $result[self::F_ACTIVE]])) {
            $badge = $badges[(string) $result[self::F_ACTIVE]];
            $domain .= $layout->statusBadge($badge[0], $badge[1], $badge[2], $badge[3]) . '&nbsp;';
        }
        $domain .= '<a href="' . $esc($edit) . '"><bdi dir="ltr">' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8', false) . '</bdi></a>';
        if ($result[self::F_FOR_SALE] === 1 && $result[self::F_CLOSED] === 0) {
            $domain .= ' <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle">'
                . $esc(_('For Sale')) . '</span>';
        }
        if ($result[self::F_COMPLETE] === 0) $domain .= ' ' . self::incompleteBadge($result[self::F_REASONS]);

        $acquired = self::numberDate($result[self::F_ACQUIRED]);
        if ($acquired !== '') {
            $acquired = $layout->ltr($acquired);
            // TRANSLATORS: Acquired for a domain with no purchase recorded. %s is the date it was added to DomainMOD.
            if ($result[self::F_ACQ_PURCHASE] === 0) $acquired = sprintf($esc(_('%s (date added)')), $acquired);
        }

        $closed = '';
        if ($result[self::F_CLOSED] === 1) {
            $closed = $result[self::F_CLOSING] === 0 ? $esc(_('Unknown')) : $layout->ltr(self::numberDate($result[self::F_CLOSING]));
        }

        $count = $result[self::F_RENEWAL_COUNT];
        $renewals = $money($result[self::F_RENEWALS]);
        if ($count > 0) {
            $count_text = $esc(sprintf(ngettext('%s renewal or transfer', '%s renewals and transfers', $count), number_format($count)));
            $renewals = '<span tabindex="0" data-bs-toggle="tooltip" data-bs-title="' . $count_text . '">' . $renewals
                . '<span class="visually-hidden"> (' . $count_text . ')</span></span>';
        }

        $roi = '-';
        if (self::hasRoi($result)) {
            $roi = $esc(sprintf(_('%s%%'), DomainLedger::roiPercent(array(self::centsText($result[self::F_PROFIT]),
                self::centsText($result[self::F_COSTS])))));
        }

        $asking = '';
        if ($result[self::F_ASKING] === self::NO_RATE_PRICE) {
            $asking = $esc(_('No rate'));
        } elseif ($result[self::F_ASKING] >= 0) {
            $asking = $money($result[self::F_ASKING]);
        }

        $cells = array('domain' => $domain, 'acquired' => $acquired,
            'method' => $esc(DomainLedger::methods()[$result[self::F_METHOD]] ?? ''),
            'purchase' => $money($result[self::F_PURCHASE]), 'renewals' => $renewals,
            'other_costs' => $money($result[self::F_OTHER_COSTS]), 'costs' => $money($result[self::F_COSTS]),
            'closed' => $closed, 'sale_price' => $money($result[self::F_SALE_PRICE]),
            'sale_fees' => $money($result[self::F_SALE_FEES]), 'income' => $money($result[self::F_INCOME]),
            'profit' => $money($result[self::F_PROFIT]), 'roi' => $roi,
            'days' => $result[self::F_DAYS] === self::BLANK ? '' : $esc(number_format($result[self::F_DAYS])),
            'asking' => $asking);
        if ($this->offers_available) {
            $offers = $result[self::F_OFFERS];
            $cells['offers'] = $offers > 0 ? '<a href="' . $esc($edit . '#domainmod-section-offers') . '">'
                . $esc(number_format($offers)) . '</a>' : $esc('0');
        }
        if ($estimates) {
            $estimate = $result[self::F_EST_YEARS] > 0 || $result[self::F_EST_NO_RATE] > 0 ? $money($result[self::F_EST_AMOUNT]) : '';
            if ($result[self::F_EST_YEARS] > 0) {
                $years = $esc(sprintf(ngettext('%s estimated year', '%s estimated years', $result[self::F_EST_YEARS]),
                    number_format($result[self::F_EST_YEARS])));
                $estimate = '<span tabindex="0" data-bs-toggle="tooltip" data-bs-title="' . $years . '">' . $estimate
                    . '<span class="visually-hidden"> (' . $years . ')</span></span>';
            }
            if ($result[self::F_EST_NO_RATE] > 0) {
                // TRANSLATORS: %s is a number of estimated renewal years left out of an estimate for having no conversion rate
                $estimate .= ' <span class="small text-body-secondary">' . $esc(sprintf(ngettext('(%s year with no rate)',
                    '(%s years with no rate)', $result[self::F_EST_NO_RATE]), number_format($result[self::F_EST_NO_RATE]))) . '</span>';
            }
            $cells['estimate'] = $estimate;
            $cells['profit_estimate'] = $money(self::centsMinus($result[self::F_PROFIT], $result[self::F_EST_AMOUNT]));
        }
        $out = array();
        foreach (array_keys($this->domainColumns($estimates)) as $key) $out[] = $cells[$key] ?? '';
        return $out;
    }

    /*
     * One domain's row in By Domain's export, as plain values in exportColumns()' order: amounts as plain numbers, dates
     * as YYYY-MM-DD, and Complete as Yes or the missing items
     */
    public function exportCells(array $result, $name, $estimates)
    {
        $amount = function ($cents) {
            return self::centsText($cents);
        };
        $status = $result[self::F_ACTIVE] === DomainLedger::STATUS_SOLD ? _('Sold')
            : ($result[self::F_ACTIVE] === DomainLedger::STATUS_EXPIRED ? _('Expired') : _('Held'));
        $closed = $result[self::F_CLOSED] === 1 ? ($result[self::F_CLOSING] === 0 ? _('Unknown') : self::numberDate($result[self::F_CLOSING])) : '';
        $roi = self::hasRoi($result) ? DomainLedger::roiPercent(array(self::centsText($result[self::F_PROFIT]),
            self::centsText($result[self::F_COSTS]))) : '';
        $asking = $result[self::F_ASKING] === self::NO_RATE_PRICE ? Export::decoded(_('No rate'))
            : ($result[self::F_ASKING] >= 0 ? $amount($result[self::F_ASKING]) : '');
        $row = array($name, Export::decoded($status), self::numberDate($result[self::F_ACQUIRED]),
            Export::decoded($result[self::F_ACQ_PURCHASE] === 1 ? _('Purchase') : _('Date Added')),
            Export::decoded(DomainLedger::methods()[$result[self::F_METHOD]] ?? ''), $amount($result[self::F_PURCHASE]),
            $amount($result[self::F_RENEWALS]), $result[self::F_RENEWAL_COUNT], $amount($result[self::F_OTHER_COSTS]),
            $amount($result[self::F_SALE_FEES]), $amount($result[self::F_COSTS]), Export::decoded($closed),
            $amount($result[self::F_SALE_PRICE]), $amount($result[self::F_OTHER_INCOME]), $amount($result[self::F_INCOME]),
            $amount($result[self::F_PROFIT]), $roi, $result[self::F_DAYS] === self::BLANK ? '' : $result[self::F_DAYS], $asking);
        if ($this->offers_available) $row[] = $result[self::F_OFFERS];
        if ($estimates) {
            $row[] = $amount($result[self::F_EST_AMOUNT]);
            $row[] = $result[self::F_EST_YEARS];
            $row[] = $amount(self::centsMinus($result[self::F_PROFIT], $result[self::F_EST_AMOUNT]));
            $row[] = $result[self::F_EST_NO_RATE];
        }
        $row[] = $this->viewer['code'];
        $row[] = Export::decoded($result[self::F_COMPLETE] === 1 ? _('Yes') : self::incompleteText($result[self::F_REASONS]));
        return $row;
    }

    // By Domain's export headings, in exportCells()' order
    public function exportColumns($estimates)
    {
        $columns = array(_('Domain'), _('Status'), _('Acquired'), _('Acquired From'), _('Method'), _('Purchase'),
            _('Renewals and Transfers'), _('Renewals and Transfers Count'), _('Other Costs'), _('Sale Fees'), _('Total Costs'),
            _('Closed'), _('Sale Price'), _('Other Income'), _('Income'), _('Profit or Loss'), _('ROI (%)'), _('Days Held'),
            _('Asking Price'));
        if ($this->offers_available) $columns[] = _('Offers');
        if ($estimates) {
            $columns[] = _('Estimated Renewals');
            $columns[] = _('Estimated Years');
            $columns[] = _('Profit or Loss Including Estimates');
            $columns[] = _('Estimated Years With No Rate');
        }
        $columns[] = _('Currency');
        $columns[] = _('Complete');
        return $columns;
    }

    /*
     * ===== By Month and By Year =====
     */

    /*
     * Cash flow ($request from request()): each period's money in, money out, and entries dated in the range, summed by
     * the database (DECIMAL(65,2)), the flagged entries only while a flag is set, and with estimates on, the estimated
     * renewal years whose slots start in the range. Returns array('periods' => period => array('in', 'out', 'net',
     * 'entries', 'estimate', 'estimate_years', 'estimate_no_rate'), sorted, 'totals' (in, out, net, estimate,
     * net_estimate, entries), 'sold' (Sold domains with a closing date in the range, or null while a flag is set),
     * and 'notes').
     */
    public function overTimeReport(array $request)
    {
        $period = $request['view'] === 'year' ? 'year' : 'month';
        $flag = $request['flag'];
        $estimates = $request['estimates'];
        list($inner, $params) = $this->cashFlowSql($period, $request['status'], $request['segid'], $request['start'], $request['end']);

        $periods = array();
        $blank = array('in' => '0.00', 'out' => '0.00', 'entries' => 0, 'estimate' => self::total(), 'estimate_years' => 0,
            'estimate_no_rate' => 0);

        // The recorded entries (none while the flag is estimated, which picks only estimates)
        if ($flag !== 'estimated') {
            $stmt = $this->pdo->prepare("SELECT x.cf_period," . self::cashFlowSumsSql()
                . " FROM (" . $inner . ") AS x" . self::cashFlowFlagSql($flag)
                . " GROUP BY x.cf_period ORDER BY x.cf_period");
            $stmt->execute($params);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $periods[(string) $row['cf_period']] = array('in' => DomainLedger::amount($row['money_in'] ?? '0') ?? '0.00',
                    'out' => DomainLedger::amount($row['money_out'] ?? '0') ?? '0.00', 'entries' => (int) $row['entries']) + $blank;
            }
            $stmt->closeCursor();
        }

        // The entry notes, over every entry in the range
        $notes = self::emptyNotes();
        $stmt = $this->pdo->prepare("SELECT"
            . " SUM(x.source = '" . DomainLedger::SOURCE_AT_FEE . "') AS at_fee_rows,"
            . " COUNT(DISTINCT CASE WHEN x.source = '" . DomainLedger::SOURCE_AT_FEE . "' THEN x.domain_id END) AS at_fee_domains,"
            . " SUM(x.rate_kind = 'stored') AS stored_rows,"
            . " COUNT(DISTINCT CASE WHEN x.rate_kind = 'stored' THEN x.domain_id END) AS stored_domains,"
            . " MIN(CASE WHEN x.rate_kind = 'stored' THEN x.rate_date END) AS stored_oldest,"
            . " SUM(x.rate_kind = 'none') AS no_rate_rows,"
            . " COUNT(DISTINCT CASE WHEN x.rate_kind = 'none' THEN x.domain_id END) AS no_rate_domains"
            . " FROM (" . $inner . ") AS x");
        $stmt->execute($params);
        $counts = $stmt->fetch(\PDO::FETCH_ASSOC) ?: array();
        $stmt->closeCursor();
        $notes['at-fee']['rows'] = (int) ($counts['at_fee_rows'] ?? 0);
        $notes['at-fee']['domains'] = (int) ($counts['at_fee_domains'] ?? 0);
        $notes['stored-rate']['rows'] = (int) ($counts['stored_rows'] ?? 0);
        $notes['stored-rate']['domains'] = (int) ($counts['stored_domains'] ?? 0);
        $notes['stored-rate']['oldest'] = substr((string) ($counts['stored_oldest'] ?? ''), 0, 10);
        $notes['no-rate']['rows'] = (int) ($counts['no_rate_rows'] ?? 0);
        $notes['no-rate']['domains'] = (int) ($counts['no_rate_domains'] ?? 0);

        // The estimated renewal years whose slots start in the range (only with no flag or the estimated flag, since the
        // other flags pick entries, which estimates aren't)
        if ($estimates && ($flag === '' || $flag === 'estimated')) {
            list($scope, $scope_params) = $this->domainScope($request['status'], $request['segid'], '', '');
            $start = $request['start'];
            $end = $request['end'];
            $this->scan($scope, $scope_params, true, function (array $domain, array $figures) use (&$periods, &$notes, $blank, $period, $start, $end) {
                $estimate = $figures['estimate'];
                if (!is_array($estimate) || !$estimate['slots']) return;
                $years = 0;
                foreach ($estimate['slots'] as $slot) {
                    list($slot_start, $value) = $slot;
                    if ($start !== '' && (strcmp($slot_start, $start) < 0 || strcmp($slot_start, $end) > 0)) continue;
                    $key = $period === 'year' ? substr($slot_start, 0, 4) : substr($slot_start, 0, 7);
                    if (!isset($periods[$key])) $periods[$key] = $blank;
                    $periods[$key]['estimate_years']++;
                    if ($value === null) {
                        $periods[$key]['estimate_no_rate']++;
                    } else {
                        self::addTo($periods[$key]['estimate'], self::cents($value));
                    }
                    $years++;
                }
                if ($years > 0) {
                    $notes['estimated']['domains']++;
                    $notes['estimated']['years'] += $years;
                }
            });
        }

        ksort($periods, SORT_STRING);
        $totals = array('in' => '0.00', 'out' => '0.00', 'net' => '0.00', 'estimate' => '0.00', 'net_estimate' => '0.00',
            'entries' => 0, 'estimate_years' => 0, 'estimate_no_rate' => 0);
        foreach ($periods as $key => $figures) {
            $figures['estimate'] = self::totalText($figures['estimate']);
            $figures['net'] = DomainLedger::subtract($figures['in'], $figures['out']);
            $figures['net_estimate'] = DomainLedger::subtract($figures['net'], $figures['estimate']);
            $periods[$key] = $figures;
            $totals['in'] = DomainLedger::add($totals['in'], $figures['in']);
            $totals['out'] = DomainLedger::add($totals['out'], $figures['out']);
            $totals['estimate'] = DomainLedger::add($totals['estimate'], $figures['estimate']);
            $totals['entries'] += $figures['entries'];
            $totals['estimate_years'] += $figures['estimate_years'];
            $totals['estimate_no_rate'] += $figures['estimate_no_rate'];
        }
        $totals['net'] = DomainLedger::subtract($totals['in'], $totals['out']);
        $totals['net_estimate'] = DomainLedger::subtract($totals['net'], $totals['estimate']);

        return array('periods' => $periods, 'totals' => $totals, 'notes' => $notes,
            'sold' => $flag === '' ? $this->soldCount($request) : null);
    }

    // The Sold domains whose closing date is in the range (every known closing date with no range), by status and segment
    protected function soldCount(array $request)
    {
        $params = array();
        $sql = "SELECT COUNT(*) FROM domains AS d WHERE d.active = '" . DomainLedger::STATUS_SOLD . "'"
            . " AND d.status_date <> '" . DomainLedger::NOT_SET . "'" . self::statusSql($request['status'])
            . self::segmentSql($request['segid'], $params);
        if ($request['start'] !== '') {
            $sql .= " AND d.status_date >= :sold_start AND d.status_date <= :sold_end";
            $params['sold_start'] = $request['start'];
            $params['sold_end'] = $request['end'];
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $count;
    }

    /*
     * The over-time chart's periods: By Month spans every calendar month from the first period with data to the last,
     * empty months as zero, or null when that's more than MAX_CHART_MONTHS (the page suggests By Year or a shorter range
     * instead). By Year spans every year the same way.
     */
    public static function chartPeriods(array $periods, $view)
    {
        if (!$periods) return array();
        $keys = array_keys($periods);
        $first = (string) reset($keys);
        $last = (string) end($keys);
        $span = array();
        if ($view === 'year') {
            for ($year = (int) $first; $year <= (int) $last; $year++) $span[] = (string) $year;
            return $span;
        }
        $index = (int) substr($first, 0, 4) * 12 + (int) substr($first, 5, 2) - 1;
        $stop = (int) substr($last, 0, 4) * 12 + (int) substr($last, 5, 2) - 1;
        if ($stop - $index + 1 > self::MAX_CHART_MONTHS) return null;
        for (; $index <= $stop; $index++) {
            $span[] = sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
        }
        return $span;
    }

    /*
     * ===== The exports' rows =====
     */

    /*
     * The ledger rows of some domains (By Domain and the grouped views' Export Entries), or of the cash flow (over time),
     * a group at a time: $each($row) gets every row, read in key order in batches whose groups are bounded by the notes'
     * size. $domain_ids lists the domains (null over time, where $request picks the rows by date, status, segment, and
     * flag).
     */
    public function eachEntry($domain_ids, array $request, callable $each)
    {
        $columns = "t.id, t.domain_id, d.domain, t.transaction_date, t.type, t.amount, t.currency_id, pc.currency AS paid_currency,"
            . " t.booked_amount, bc.currency AS booked_currency, t.years, t.method, t.marketplace_id, mp.name AS marketplace,"
            . " t.source, t.notes";
        $joins = " JOIN domains AS d ON d.id = t.domain_id LEFT JOIN currencies AS pc ON pc.id = t.currency_id"
            . " LEFT JOIN currencies AS bc ON bc.id = t.booked_currency_id LEFT JOIN marketplaces AS mp ON mp.id = t.marketplace_id";

        if ($domain_ids !== null) {
            foreach (array_chunk(array_values($domain_ids), self::KEY_BATCH) as $chunk) {
                $params = array();
                $placeholders = array();
                foreach ($chunk as $n => $id) {
                    $params['ed' . $n] = (int) $id;
                    $placeholders[] = ':ed' . $n;
                }
                $stmt = $this->pdo->prepare("SELECT t.id AS ks_id, t.domain_id AS ks_domain, COALESCE(LENGTH(t.notes), 0) + "
                    . self::EXPORT_ROW_BYTES . " AS ks_bytes FROM domain_transactions AS t WHERE t.domain_id IN ("
                    . implode(', ', $placeholders) . ") ORDER BY t.domain_id, t.transaction_date, t.id");
                $stmt->execute($params);
                $keys = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                $stmt->closeCursor();
                $this->entryGroups($keys, $columns, $joins, " ORDER BY d.domain, t.domain_id, t.transaction_date, t.id", $each);
            }
            return;
        }

        // Over time: the entries dated in the range, in date order, a batch at a time after the last date, domain, and id
        // (the order of the date_domain index, which ends with the id, so each batch reads on from where the last stopped)
        if ($request['flag'] === 'estimated') return;
        list($inner, $params) = $this->cashFlowSql($request['view'] === 'year' ? 'year' : 'month', $request['status'],
            $request['segid'], $request['start'], $request['end']);
        $after_date = '0001-01-01';
        $after_domain = 0;
        $after_id = 0;
        do {
            $batch_params = $params + array('after_date' => $after_date, 'after_date_same' => $after_date,
                'after_date_same2' => $after_date, 'after_domain' => $after_domain, 'after_domain_same' => $after_domain,
                'after_id' => $after_id);
            $stmt = $this->pdo->prepare("SELECT x.id AS ks_id, x.transaction_date AS ks_date, x.domain_id AS ks_domain,"
                . " COALESCE(LENGTH(nt.notes), 0) + " . self::EXPORT_ROW_BYTES . " AS ks_bytes FROM (" . $inner . ") AS x"
                . " JOIN domain_transactions AS nt ON nt.id = x.id"
                . (self::cashFlowFlagSql($request['flag']) === '' ? " WHERE 1 = 1" : self::cashFlowFlagSql($request['flag']))
                . " AND (x.transaction_date > :after_date OR (x.transaction_date = :after_date_same AND x.domain_id > :after_domain)"
                . " OR (x.transaction_date = :after_date_same2 AND x.domain_id = :after_domain_same AND x.id > :after_id))"
                . " ORDER BY x.transaction_date, x.domain_id, x.id LIMIT " . self::KEY_BATCH);
            $stmt->execute($batch_params);
            $keys = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$keys) return;
            $this->entryGroups($keys, $columns, $joins, " ORDER BY t.transaction_date, t.domain_id, t.id", $each);
            $last = end($keys);
            $after_date = (string) $last['ks_date'];
            $after_domain = (int) $last['ks_domain'];
            $after_id = (int) $last['ks_id'];
        } while (count($keys) === self::KEY_BATCH);
    }

    // The full rows for keys read by eachEntry(), a byte-bounded group at a time
    protected function entryGroups(array $keys, $columns, $joins, $order_sql, callable $each)
    {
        foreach (ListQuery::byteGroups($keys) as $group) {
            $params = array();
            $placeholders = array();
            foreach (array_values($group) as $n => $key) {
                $params['ek' . $n] = (int) $key['ks_id'];
                $placeholders[] = ':ek' . $n;
            }
            $stmt = $this->pdo->prepare("SELECT " . $columns . " FROM domain_transactions AS t" . $joins
                . " WHERE t.id IN (" . implode(', ', $placeholders) . ")" . $order_sql);
            $stmt->execute($params);
            while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) $each($row);
            $stmt->closeCursor();
        }
    }

    // Every offer of some domains (Export Offers), whatever their dates, a byte-bounded group at a time
    public function eachOffer(array $domain_ids, callable $each)
    {
        foreach (array_chunk(array_values($domain_ids), self::KEY_BATCH) as $chunk) {
            $params = array();
            $placeholders = array();
            foreach ($chunk as $n => $id) {
                $params['od' . $n] = (int) $id;
                $placeholders[] = ':od' . $n;
            }
            $stmt = $this->pdo->prepare("SELECT o.id AS ks_id, COALESCE(LENGTH(o.notes), 0) + " . self::EXPORT_ROW_BYTES
                . " AS ks_bytes FROM domain_offers AS o WHERE o.domain_id IN (" . implode(', ', $placeholders) . ")"
                . " ORDER BY o.domain_id, o.offer_date, o.id");
            $stmt->execute($params);
            $keys = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            foreach (ListQuery::byteGroups($keys) as $group) {
                $group_params = array();
                $group_placeholders = array();
                foreach (array_values($group) as $n => $key) {
                    $group_params['ok' . $n] = (int) $key['ks_id'];
                    $group_placeholders[] = ':ok' . $n;
                }
                $stmt = $this->pdo->prepare("SELECT o.id, d.domain, o.offer_date, o.kind, o.amount, oc.currency, o.marketplace_id,"
                    . " omp.name AS marketplace, o.outcome, o.outcome_date, o.notes FROM domain_offers AS o"
                    . " JOIN domains AS d ON d.id = o.domain_id LEFT JOIN currencies AS oc ON oc.id = o.currency_id"
                    . " LEFT JOIN marketplaces AS omp ON omp.id = o.marketplace_id"
                    . " WHERE o.id IN (" . implode(', ', $group_placeholders) . ") ORDER BY d.domain, o.domain_id, o.offer_date, o.id");
                $stmt->execute($group_params);
                while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) $each($row);
                $stmt->closeCursor();
            }
        }
    }

    /*
     * ===== The viewer =====
     */

    /*
     * The viewer's default currency, read from user_settings (never the session, which an administrator's Edit User save
     * doesn't update for another signed-in user): array('id', 'code', 'symbol' (as stored), 'order', 'space'), or a
     * blank one when it can't be found
     */
    public static function viewerCurrency(\PDO $pdo, $user_id)
    {
        $stmt = $pdo->prepare("
            SELECT c.id, c.currency, c.symbol, c.symbol_order, c.symbol_space
            FROM user_settings AS us
            JOIN currencies AS c ON c.currency = us.default_currency
            WHERE us.user_id = :viewer_id
            ORDER BY c.id
            LIMIT 1");
        $stmt->execute(array('viewer_id' => (int) $user_id));
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$row) return array('id' => 0, 'code' => '', 'symbol' => '', 'order' => '0', 'space' => '0');
        return array('id' => (int) $row['id'], 'code' => (string) $row['currency'], 'symbol' => (string) $row['symbol'],
            'order' => (string) $row['symbol_order'], 'space' => (string) $row['symbol_space']);
    }

} //@formatter:on
