<?php
/**
 * /classes/DomainMOD/RenewOrDropReport.php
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
 * Renew or Drop (domains/renew-or-drop.php, see .data/plans/RENEW-OR-DROP-PLAN.local.md): the live domains that are
 * overdue or expire within the window (30, 60, or 90 days), exactly the rows Domain Renewals lists for the same window,
 * each with its renewal cost, its current renewal decision (RenewalDecision), and, as each domain investing part is
 * there, its asking price (part 1), its offers (part 2), and its recorded Profit and Loss figures (part 3). The query is
 * built from fixed parts with bound values, and the figures come from the classes that own them: DomainLedger::figures()
 * through ProfitLossReport::scan(), and DomainOffers::summaries().
 */
class RenewOrDropReport
{
    // The windows, in days, as Domain Renewals has them (anything else is 90)
    const WINDOWS = array(30, 60, 90);
    const DEFAULT_WINDOW = 90;

    // The Decision filter's values (anything else is all)
    const ALL = 'all';
    const FILTERS = array(self::ALL, RenewalDecision::STATE_UNDECIDED, RenewalDecision::STATE_RENEW,
        RenewalDecision::STATE_DROP, RenewalDecision::STATE_MOVED);

    // The page, under domains/
    const PAGE = 'renew-or-drop.php';

    // How many domains' ledger figures are read in one pass (ProfitLossReport::scan()'s batch)
    const LEDGER_BATCH = 500;

    // The figures (DomainLedger::figures()) the page and its export show
    const FIGURE_KEYS = array('rows', 'acquired_purchase', 'acquire_value', 'costs', 'profit', 'reasons');

    protected $pdo;
    protected $user_id;
    protected $today;
    protected $parts;

    /*
     * $today is the user's date. $parts says which parts are there, as parts() returns them, and is worked out when it's
     * left out.
     */
    public function __construct(\PDO $pdo, $user_id, $today, ?array $parts = null)
    {
        $this->pdo = $pdo;
        $this->user_id = (int) $user_id;
        $this->today = (string) $today;
        $this->parts = $parts ?? self::availableParts($pdo);
    }

    // Which parts are there: decision, for_sale, offers, and ledger, each true or false
    public static function availableParts(\PDO $pdo)
    {
        return array('decision' => RenewalDecision::isAvailable($pdo), 'for_sale' => DomainInvesting::isAvailable($pdo),
            'offers' => DomainOffers::isAvailable($pdo), 'ledger' => DomainLedger::isAvailable($pdo));
    }

    public function parts()
    {
        return $this->parts;
    }

    // The window from the request: 30, 60, or 90 days, and 90 for anything else
    public static function days($value)
    {
        $days = is_scalar($value) && preg_match('/^[0-9]{1,3}$/', (string) $value) ? (int) $value : 0;
        return in_array($days, self::WINDOWS, true) ? $days : self::DEFAULT_WINDOW;
    }

    // The Decision filter from the request: one of FILTERS, and all for anything else
    public static function decisionFilter($value)
    {
        return is_string($value) && in_array($value, self::FILTERS, true) ? $value : self::ALL;
    }

    // The Decision filter's choices, value => label, in the order its menu lists them
    public static function filterChoices()
    {
        return array(self::ALL => _('All')) + array_intersect_key(RenewalDecision::labels(), array_flip(array(
            RenewalDecision::STATE_UNDECIDED, RenewalDecision::STATE_RENEW, RenewalDecision::STATE_DROP,
            RenewalDecision::STATE_MOVED)));
    }

    // The page's address for a window and filter, with any other values in $extra (such as focus), relative to domains/
    public static function url($days, $decision, array $extra = array())
    {
        return self::PAGE . '?' . http_build_query(array('days' => self::days($days), 'decision' => self::decisionFilter($decision)) + $extra);
    }

    /*
     * The query for the window's rows, from fixed parts, and its bound values: every live domain (not Expired or Sold)
     * whose expiry date is on or before $window_end (the user's today plus the window's days), overdue ones included,
     * as Domain Renewals lists them, with the renewal cost in the user's currency as an exact two-decimal amount (null
     * with no fee or rate, and has_fee and has_rate saying why), and the columns of each part that's there
     */
    public function sql($window_end)
    {
        $columns = "d.id, d.domain, d.expiry_date, d.autorenew, d.active, (f.id IS NOT NULL) AS has_fee,"
            . " (cc.id IS NOT NULL) AS has_rate,"
            . " ROUND(CAST(d.total_cost AS DECIMAL(65,2)) * CAST(cc.conversion AS DECIMAL(65,4)), 2) AS converted_cost";
        if ($this->parts['decision']) {
            $columns .= ", d.renewal_decision, d.renewal_decision_expiry, d.renewal_decision_date";
        }
        if ($this->parts['for_sale']) {
            $columns .= ", d.for_sale, d.asking_price, d.sale_currency_id,"
                . " (SELECT fsc.currency FROM currencies AS fsc WHERE fsc.id = d.sale_currency_id) AS sale_currency,"
                . " " . DomainInvesting::conversionSql($this->user_id) . " AS sale_conversion";
        }
        $sql = "SELECT " . $columns . "
            FROM domains AS d
            LEFT JOIN fees AS f ON d.fee_id = f.id
            LEFT JOIN currencies AS fc ON fc.id = f.currency_id
            LEFT JOIN currency_conversions AS cc ON cc.currency_id = fc.id AND cc.user_id = :user_id
            WHERE d.active NOT IN ('0', '10')
              AND d.expiry_date <= :window_end
            ORDER BY d.expiry_date, d.domain, d.id";
        return array($sql, array('user_id' => $this->user_id, 'window_end' => (string) $window_end));
    }

    /*
     * How many live domains whose expiry date is set and on or before $window_end (overdue ones included) are Undecided,
     * counted in SQL, for the Reporting tile: the same domains as the window's Undecided rows less the ones with no
     * expiry date set, without reading every row
     */
    public function undecidedCount($window_end)
    {
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM domains AS d
            WHERE d.active NOT IN ('0', '10')
              AND d.expiry_date <= :window_end
              AND d.expiry_date > :not_set
              AND " . RenewalDecision::currentSql('d') . " = :undecided");
        $stmt->bindValue('window_end', (string) $window_end, \PDO::PARAM_STR);
        $stmt->bindValue('not_set', RenewalDecision::NOT_SET, \PDO::PARAM_STR);
        $stmt->bindValue('undecided', RenewalDecision::STATE_UNDECIDED, \PDO::PARAM_STR);
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $count;
    }

    /*
     * The window's rows ($window_end as sql() takes it), in the page's order (see order()), each an array with the
     * columns sql() reads plus: state (the current decision), days_left (negative once overdue), unset (whether its
     * expiry date isn't set), last_time (the "Last time" note), cost (the renewal cost, or null), and past_drop (a Drop
     * past its expiry date)
     */
    public function rows($window_end)
    {
        list($sql, $params) = $this->sql($window_end);
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = array();
        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) $rows[] = $this->withState($row);
        $stmt->closeCursor();
        return self::order($rows);
    }

    // A row with its state and the other values rows() adds
    public function withState(array $row)
    {
        $decision = $this->parts['decision'] ? ($row['renewal_decision'] ?? 0) : 0;
        $decision_expiry = $this->parts['decision'] ? (string) ($row['renewal_decision_expiry'] ?? self::notSet()) : self::notSet();
        $row['state'] = RenewalDecision::current($decision, $decision_expiry, $row['expiry_date'], $row['active']);
        $row['unset'] = !RenewalDecision::isSetDate($row['expiry_date']);
        $row['days_left'] = RenewalDecision::daysLeft($row['expiry_date'], $this->today);
        $row['last_time'] = $this->parts['decision']
            ? RenewalDecision::lastTime($decision, $decision_expiry, $row['expiry_date'], $row['active']) : '';
        $row['cost'] = (int) $row['has_fee'] === 1 && (int) $row['has_rate'] === 1 && $row['converted_cost'] !== null
            ? DomainLedger::amount((string) $row['converted_cost']) : null;
        $row['past_drop'] = $row['state'] === RenewalDecision::STATE_DROP && !$row['unset']
            && strcmp((string) $row['expiry_date'], $this->today) < 0;
        return $row;
    }

    protected static function notSet()
    {
        return RenewalDecision::NOT_SET;
    }

    /*
     * The page's order: a Drop past its expiry date first (the user's next step is to close it), then by expiry date,
     * then by domain and id, as Domain Renewals sorts its list
     */
    public static function order(array $rows)
    {
        usort($rows, function ($a, $b) {
            return array($a['past_drop'] ? 0 : 1, (string) $a['expiry_date'], (string) $a['domain'], (int) $a['id'])
                <=> array($b['past_drop'] ? 0 : 1, (string) $b['expiry_date'], (string) $b['domain'], (int) $b['id']);
        });
        return $rows;
    }

    // The rows a Decision filter keeps (every row for all)
    public static function filter(array $rows, $decision)
    {
        $decision = self::decisionFilter($decision);
        if ($decision === self::ALL) return $rows;
        return array_values(array_filter($rows, function ($row) use ($decision) {
            return $row['state'] === $decision;
        }));
    }

    /*
     * The tiles' figures, from the window's rows: for each live state, how many domains (count), their renewal cost
     * (cost, an exact two-decimal amount) and how many have no fee or rate and are left out of it (missing), and, for
     * Drop, how many are past their expiry date (past), and how many have no expiry date set, so no decision can be made
     * for them yet (unset)
     */
    public static function tiles(array $rows)
    {
        $tiles = array();
        foreach (RenewalDecision::LIVE_STATES as $state) {
            $tiles[$state] = array('count' => 0, 'cost' => '0.00', 'missing' => 0, 'past' => 0, 'unset' => 0);
        }
        foreach ($rows as $row) {
            if (!isset($tiles[$row['state']])) continue;
            $tile = &$tiles[$row['state']];
            $tile['count']++;
            if ($row['cost'] === null) {
                $tile['missing']++;
            } else {
                $tile['cost'] = DomainLedger::addExact($tile['cost'], $row['cost']);
            }
            if ($row['past_drop']) $tile['past']++;
            if ($row['unset']) $tile['unset']++;
            unset($tile);
        }
        return $tiles;
    }

    /*
     * Each row's offer summary (DomainOffers::summaries(), as offers, null with none), once the offers log is there.
     * Rows keep their order.
     */
    public function attachOffers(array $rows)
    {
        if (!$this->parts['offers'] || !$rows) return $rows;
        $summaries = DomainOffers::summaries($this->pdo, array_column($rows, 'id'), $this->user_id);
        foreach ($rows as $index => $row) $rows[$index]['offers'] = $summaries[(int) $row['id']] ?? null;
        return $rows;
    }

    /*
     * Each row's recorded Profit and Loss figures (DomainLedger::figures(), without the estimate, as figures), for the
     * viewer ($viewer, ProfitLossReport::viewerCurrency()), once Profit and Loss is there. They're read with
     * ProfitLossReport::scan() for the window's domains, a batch at a time, in one pass over their ledger rows. Rows keep
     * their order.
     */
    public function attachLedger(array $rows, array $viewer)
    {
        if (!$this->parts['ledger'] || !$rows) return $rows;
        $report = new ProfitLossReport($this->pdo, $this->user_id, $viewer, $this->today, $this->parts['offers']);
        $figures = array();
        foreach (array_chunk(array_values(array_unique(array_map('intval', array_column($rows, 'id')))), 1000) as $chunk) {
            $params = array();
            foreach ($chunk as $n => $id) $params['rod' . $n] = $id;
            $scope = " FROM domains AS d WHERE d.id IN (:" . implode(', :', array_keys($params)) . ")";
            // Only what the page shows is kept, so a long list's figures stay small
            $report->scan($scope, $params, false, function (array $domain, array $domain_figures) use (&$figures) {
                $figures[(int) $domain['id']] = array_intersect_key($domain_figures, array_flip(self::FIGURE_KEYS));
            }, self::LEDGER_BATCH);
        }
        foreach ($rows as $index => $row) $rows[$index]['figures'] = $figures[(int) $row['id']] ?? null;
        return $rows;
    }

    /*
     * The asking price in the user's currency, with the domain's stored rate for its sale currency (as the Domains list
     * converts it), as an exact two-decimal amount, or null when it has none or its currency has no rate
     */
    public static function askingValue(array $row)
    {
        if (!isset($row['asking_price']) || DomainInvesting::isZero((string) $row['asking_price'])) return null;
        if ($row['sale_conversion'] === null || DomainLedger::compare((string) $row['sale_conversion'], '0') <= 0) return null;
        return DomainLedger::multiply((string) $row['asking_price'], (string) $row['sale_conversion']);
    }

    /*
     * A money cell's sort value for DataTables' domainmod-in-group type (see js/datatables.js): "0|value" for an amount,
     * "0|0" for none ($none), and "1|" for one that can't be converted (No rate), which sorts last whichever way the
     * column is sorted
     */
    public static function moneyOrder($value, $none = false)
    {
        if ($none) return '0|0';
        return $value === null ? '1|' : '0|' . $value;
    }

} //@formatter:on
