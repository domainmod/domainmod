<?php
/**
 * /classes/DomainMOD/SslList.php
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
 * Which certificates are in the SSL Certificates list, and in what order. The list page (ssl/index.php) and its
 * server-side data endpoint (ssl/list-data.php) both build their filters here, so the first page the server prints, the
 * pages DataTables fetches afterwards, the counts, Export, and the Raw List can't drift apart. What it shares with the
 * Domains list (page sizes, the search box, counts, rows, and the order) is in ListQuery.
 *
 * The filter conditions are SQL fragments, with whole numbers cast, and the dates and keyword quoted by PDO. The keyword
 * matches a certificate's name or its domain, as the page's filter menus match it.
 */
class SslList extends ListQuery
{
    // The statuses of a live certificate, as the list's Live status and the Domains list's SSL Certificate filter have it
    const LIVE_STATUSES = "('1', '2', '3', '4', '5', '6', '7', '8', '9')";

    // The columns every row has (see selectSql()). The certificate's own provider is also fee_provider_id, the one its fee
    // is matched by (see FeeAssign), for the "No fee" cell's link.
    const SELECT_COLUMNS = "sslc.id, sslc.domain_id, sslc.ssl_provider_id AS fee_provider_id, sslc.name, sslc.expiry_date, sslc.total_cost, sslc.notes, sslc.active, sslc.creation_type_id, sslc.created_by, sslc.insert_time, sslc.update_time, sslpa.id AS sslpa_id, sslpa.username, sslp.id AS sslp_id, sslp.name AS ssl_provider_name, o.id AS o_id, o.name AS owner_name, f.id AS f_id, f.initial_fee, f.renewal_fee, f.misc_fee, c.currency AS fee_currency, cc.conversion, d.domain, sslcf.id as type_id, sslcf.type, ip.id AS ip_id, ip.name as ip_name, ip.ip, ip.rdns, cat.id AS cat_id, cat.name AS cat_name";

    // The custom field data table and its certificate id column (see ListQuery::fixedJoinOrder())
    const FIELD_DATA_TABLE = 'ssl_cert_field_data';
    const FIELD_DATA_ID = 'ssl_id';

    /*
     * The fixed join order (see ListQuery::JOIN_ORDER). The domain is a LEFT JOIN, since a certificate doesn't need a
     * domain: one with no domain (domain_id 0, or the id of a domain that no longer exists) has a NULL d.domain. The fee,
     * its currency, and the user's conversion rate are LEFT JOINs too, as the Domains list's are (see
     * DomainList::JOIN_ORDER), so a certificate with no fee stays in the list as "No fee", and one whose fee's currency
     * has no rate (or no longer exists) as "No rate", both left out of the total. The conversion rate's condition here
     * has no user: joinOrder() adds the signed-in user's id.
     */
    const JOIN_ORDER = array(
        array('ssl_certs', 'sslc', ''),
        array('ssl_cert_field_data', 'sslfd', ''),
        array('ssl_accounts', 'sslpa', 'PRIMARY'),
        array('ssl_providers', 'sslp', 'PRIMARY'),
        array('owners', 'o', 'PRIMARY'),
        array('ssl_fees', 'f', 'PRIMARY', 'f.id = sslc.fee_id'),
        array('currencies', 'c', 'PRIMARY', 'c.id = f.currency_id'),
        array('currency_conversions', 'cc', 'user_currency', 'cc.currency_id = c.id'),
        array('domains', 'd', 'PRIMARY', 'd.id = sslc.domain_id'),
        array('ssl_cert_types', 'sslcf', 'PRIMARY'),
        array('ip_addresses', 'ip', 'PRIMARY'),
        array('categories', 'cat', 'PRIMARY'));

    // Export and the Raw List come out in the list's default order, as the Domains list's do, and EXPORT_ORDER_SQL and
    // the keyset (see ListQuery::keysetSql()) are both built from it
    const EXPORT_ORDER = array('sslc.expiry_date', 'sslc.name', 'sslc.id');
    const EXPORT_ORDER_SQL = ' ORDER BY ' . self::EXPORT_ORDER[0] . ' ASC, ' . self::EXPORT_ORDER[1] . ' ASC, '
        . self::EXPORT_ORDER[2] . ' ASC';

    // Every order ends with the certificate's name and the id
    const TIE_BREAK = array('sslc.name ASC', 'sslc.id ASC');

    // The Domain filter's value for certificates with no domain (0 already means no filter)
    const NO_DOMAIN = -1;

    /*
     * The list's filters, checked the way the page has always checked them: the id filters as whole numbers, the status
     * from a fixed list, falling back to Live, and the fixed choices (see SslFilters::normalize()). $request holds the raw
     * values (a missing key, or one that isn't a single value, counts as no filter). The domain filter also takes
     * NO_DOMAIN, and any other negative number counts as no filter.
     */
    public static function normalizeState(array $request)
    {
        $single = function ($key) use ($request) {
            $value = $request[$key] ?? '';
            return is_scalar($value) ? (string) $value : '';
        };

        $state = array();
        foreach (array('oid', 'did', 'sslpid', 'sslpaid', 'ssltid', 'sslipid', 'sslpcid') as $key) {
            $state[$key] = (int) $single($key);
        }
        $state['did'] = self::checkedDomainId($state['did']);

        $is_active = $single('is_active');
        $state['is_active'] = in_array($is_active, self::VALID_IS_ACTIVE, true) ? $is_active : 'LIVE';

        foreach (array_keys(SslFilters::FILTERS) as $key) {
            $state[$key] = SslFilters::normalize($key, $request[$key] ?? '');
        }

        return $state;
    }

    // A Domain filter value as the list uses it: a domain's id, NO_DOMAIN, or 0 (no filter) for any other number
    public static function checkedDomainId($did)
    {
        $did = (int) $did;
        return $did < 0 && $did !== self::NO_DOMAIN ? 0 : $did;
    }

    /*
     * The Domain filter's condition for a value (checked with checkedDomainId()), written from sslc alone so it works in
     * a query with or without the domains table: '' for 0 (no filter), the certificates linked to an existing domain
     * for its id, and for NO_DOMAIN the certificates with no domain, the ones whose domain_id matches no domain
     * (domain_id 0, or a domain that no longer exists). A certificate pointing at a missing domain id is only ever found
     * under NO_DOMAIN.
     */
    public static function domainCondition($did)
    {
        $did = self::checkedDomainId($did);
        if ($did === 0) return '';
        if ($did === self::NO_DOMAIN) {
            return " AND NOT EXISTS (SELECT 1 FROM domains AS nd WHERE nd.id = sslc.domain_id) ";
        }
        return " AND sslc.domain_id = '" . $did . "' AND EXISTS (SELECT 1 FROM domains AS nd WHERE nd.id = sslc.domain_id) ";
    }

    /*
     * The filter conditions for a state (see normalizeState()), the keyword, and the date range, as the page's named
     * SQL fragments, each starting with " AND " or empty. $keyword is the keyword as the page keeps it, HTML-encoded by
     * Sanitize::text(). It's matched against the certificate's name, which is stored encoded the same way, so neither
     * is decoded, or against its domain, as the page's filter menus match it (see DomainList::keywordCondition()). The
     * domain is matched in a subquery on the certificate's domain_id, so the condition can be checked on each
     * certificate before the other tables are joined, which keeps a keyword search fast on a long list. $start_date and
     * $end_date are checked dates, or 'YYYY-MM-DD' (or '') when there's no range.
     */
    public function filterParts(array $state, $keyword, $start_date, $end_date)
    {
        $pdo = $this->pdo;
        $parts = array();

        $active_lists = array(
            'LIVE' => self::LIVE_STATUSES,
            'ALL' => "('0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10')");
        $is_active = $state['is_active'];
        if (isset($active_lists[$is_active])) {
            $parts['is_active_string'] = " AND sslc.active IN " . $active_lists[$is_active] . " ";
        } else {
            $parts['is_active_string'] = " AND sslc.active = '" . (int) $is_active . "' ";
        }

        $id_columns = array('oid' => 'o.id', 'sslpid' => 'sslp.id', 'sslpaid' => 'sslc.account_id',
            'ssltid' => 'sslc.type_id', 'sslipid' => 'sslc.ip_id', 'sslpcid' => 'sslc.cat_id');
        foreach ($id_columns as $key => $column) {
            $parts[$key . '_string'] = $state[$key] !== 0 ? " AND " . $column . " = '" . (int) $state[$key] . "' " : '';
        }
        $parts['did_string'] = self::domainCondition($state['did']);

        $parts['range_string'] = '';
        if ($start_date != '' && $start_date != 'YYYY-MM-DD') {
            // Either date in the range (see SslOrderDate::rangeSql()), as the Dashboard's Coming Up counts them
            $parts['range_string'] = " AND " . SslOrderDate::rangeSql('sslc', $start_date, $end_date, $pdo,
                SslOrderDate::isAvailable($pdo));
        }

        // The keyword matches the certificate's name, its domain, and from the 5.0.0 update its subdomain
        $subdomain_match = Subdomains::isAvailable($pdo) ? " OR sslc.subdomain_id IN (SELECT ksd.id FROM subdomains AS ksd WHERE "
            . DomainList::keywordCondition($pdo, 'ksd.subdomain', $keyword) . ")" : '';
        $parts['search_string'] = $keyword != '' ? " AND (sslc.name LIKE " . $pdo->quote('%' . $keyword . '%')
            . " OR sslc.domain_id IN (SELECT kd.id FROM domains AS kd WHERE "
            . DomainList::keywordCondition($pdo, 'kd.domain', $keyword) . ")" . $subdomain_match . ") " : '';

        foreach (array_keys(SslFilters::FILTERS) as $key) {
            $parts[$key . '_string'] = SslFilters::condition($key, $state[$key] ?? '');
        }

        return $parts;
    }

    /*
     * The filter conditions for the page's filter menus, with the same keys as filterParts(), but written on the
     * certificate table alone (sslc), since the menus don't join the list's other tables: the owner and the SSL provider
     * are the certificate's own columns rather than its account's. Every other fragment already names only sslc (the
     * keyword matches the domain in a subquery). A menu leaves out its own filter (see filterSqlWithout()).
     */
    public function menuParts(array $state, $keyword, $start_date, $end_date)
    {
        $parts = $this->filterParts($state, $keyword, $start_date, $end_date);
        $parts['oid_string'] = $state['oid'] !== 0 ? " AND sslc.owner_id = '" . (int) $state['oid'] . "' " : '';
        $parts['sslpid_string'] = $state['sslpid'] !== 0
            ? " AND sslc.ssl_provider_id = '" . (int) $state['sslpid'] . "' " : '';

        return $parts;
    }

    // Every filter fragment joined, in the page's order
    public static function filterSql(array $parts)
    {
        return $parts['is_active_string'] . $parts['oid_string'] . $parts['did_string'] . $parts['sslpid_string']
            . $parts['sslpaid_string'] . $parts['ssltid_string'] . $parts['sslipid_string'] . $parts['sslpcid_string']
            . $parts['lookup_string'] . $parts['refresh_string'] . ($parts['order_date_string'] ?? '') . $parts['range_string']
            . $parts['search_string'];
    }

    /*
     * The filter fragments joined without one filter's (by its key, such as 'sslpid'), for that filter's own menu, so
     * the menu lists every choice the other filters leave
     */
    public static function filterSqlWithout(array $parts, $key)
    {
        $parts[$key . '_string'] = '';
        return self::filterSql($parts);
    }

    /*
     * The fixed join order with the signed-in user's id in the conversion rate's condition (see JOIN_ORDER), written into
     * the SQL as a whole number, as fromSql() writes it, since the counts bind only the filters' values
     */
    protected function joinOrder()
    {
        $tables = static::JOIN_ORDER;
        foreach ($tables as $n => $table) {
            if ($table[1] === 'cc') $tables[$n][3] = $table[3] . " AND cc.user_id = '" . (int) $this->user_id . "'";
        }
        return $tables;
    }

    /*
     * The tables the list joins, and the conditions that join them (see ListQuery::fromSql()). Without the fixed join
     * order, the LEFT JOINs (the domain, the fee, its currency, and the user's conversion rate, see JOIN_ORDER) are
     * written next to ssl_certs (a LEFT JOIN's ON can only name the tables in its own operand). Neither order has a
     * WHERE condition on a LEFT JOINed table, which would drop the certificates without a match.
     */
    public function fromSql()
    {
        if ($this->fixedJoinOrder()) {
            $tables = $this->joinOrderTables();
        } else {
            $tables = "ssl_certs AS sslc
                 LEFT JOIN domains AS d ON d.id = sslc.domain_id
                 LEFT JOIN ssl_fees AS f ON f.id = sslc.fee_id
                 LEFT JOIN currencies AS c ON c.id = f.currency_id
                 LEFT JOIN currency_conversions AS cc ON cc.currency_id = c.id AND cc.user_id = '" . (int) $this->user_id . "',
                 ssl_accounts AS sslpa, ssl_providers AS sslp, owners AS o, ssl_cert_types AS sslcf, ip_addresses AS ip,
                 categories AS cat, ssl_cert_field_data AS sslfd";
        }

        return "
            FROM " . $tables . "
            WHERE sslc.account_id = sslpa.id
              AND sslpa.ssl_provider_id = sslp.id
              AND sslpa.owner_id = o.id
              AND sslc.type_id = sslcf.id
              AND sslc.ip_id = ip.id
              AND sslc.cat_id = cat.id
              AND sslc.id = sslfd.ssl_id";
    }

    /*
     * The SQL for the list's total cost in the user's currency (grand_total), how many of its certificates have no fee
     * (no_fee_count: fee_id 0, or a fee that no longer exists), and how many have a fee but no conversion rate for its
     * currency (no_rate_count, no_currency_count of them because the currency no longer exists), the ones the total leaves
     * out, read in one pass (add fromSql() and the filters)
     */
    public static function totalsSql()
    {
        return "SELECT SUM(sslc.total_cost * cc.conversion) AS grand_total,"
            . " COALESCE(SUM(CASE WHEN f.id IS NULL THEN 1 ELSE 0 END), 0) AS no_fee_count,"
            . " COALESCE(SUM(CASE WHEN f.id IS NOT NULL AND cc.conversion IS NULL THEN 1 ELSE 0 END), 0) AS no_rate_count,"
            . " COALESCE(SUM(CASE WHEN f.id IS NOT NULL AND c.id IS NULL THEN 1 ELSE 0 END), 0) AS no_currency_count";
    }

    // The columns every row has, plus the current custom fields, from the 5.0.0 update the name of the subdomain the
    // certificate covers (subdomain_name, NULL for none), from a subquery so no row is repeated, and from the 5.01.0
    // update the certificate's Order Expiry Date (see SslOrderDate)
    public function selectSql()
    {
        $subdomain = Subdomains::isAvailable($this->pdo)
            ? ", sslc.subdomain_id, (SELECT sd.subdomain FROM subdomains AS sd WHERE sd.id = sslc.subdomain_id) AS subdomain_name"
            : ", 0 AS subdomain_id, NULL AS subdomain_name";
        $order = SslOrderDate::isAvailable($this->pdo) ? ", sslc.order_expiry_date" : '';
        return "SELECT " . self::SELECT_COLUMNS . $subdomain . $order . $this->field_columns;
    }

    // The names of the list's own columns in its rows, subdomain_id, subdomain_name, and order_expiry_date included (see
    // ListQuery::builtInColumnNames()), so a new custom field can't take one of them as its Database Field Name
    public static function builtInColumnNames()
    {
        return array_merge(parent::builtInColumnNames(), array('subdomain_id', 'subdomain_name', 'order_expiry_date'));
    }

    // The SSL Certificates list's columns, for ListQuery::tableSearchSql()
    protected function listColumns(array $settings)
    {
        return new SslListColumns($settings, $this->fields, Subdomains::isAvailable($this->pdo));
    }

} //@formatter:on
