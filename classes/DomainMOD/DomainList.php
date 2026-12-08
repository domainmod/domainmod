<?php
/**
 * /classes/DomainMOD/DomainList.php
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
 * Which domains are in the Domains list, and in what order. The list page (domains/index.php) and its server-side
 * data endpoint (domains/list-data.php) both build their filters here, so the first page the server prints, the pages
 * DataTables fetches afterwards, the counts, Export, and the Raw List can't drift apart. What it shares with the SSL
 * Certificates list (page sizes, the search box, counts, rows, and the order) is in ListQuery.
 *
 * The filter conditions are the same SQL fragments the page has always used (whole numbers cast, the TLD, dates, and
 * keyword quoted by PDO, and a segment's stored, already-quoted domain list), so the results don't change.
 */
class DomainList extends ListQuery
{
    // The columns every row has (see selectSql(), which adds the hosting service's once hosting is available). The
    // domain's own registrar is also fee_registrar_id, the one its fee is matched by (see FeeAssign), for the "No fee"
    // cell's link.
    const SELECT_COLUMNS = "d.id, d.domain, d.registrar_id AS fee_registrar_id, d.tld, d.expiry_date, d.total_cost, d.function, d.notes, d.autorenew, d.privacy, d.creation_type_id, d.created_by, d.active, d.insert_time, d.update_time, ra.id AS ra_id, ra.username, r.id AS r_id, r.name AS registrar_name, o.id AS o_id, o.name AS owner_name, cat.id AS pcid, cat.name AS category_name, cat.stakeholder, f.id AS f_id, f.initial_fee, f.renewal_fee, f.transfer_fee, f.privacy_fee, f.misc_fee, c.currency, cc.conversion, dns.id as dnsid, dns.name as dns_name, ip.id AS ipid, ip.ip AS ip, ip.name AS ip_name, ip.rdns";

    // The custom field data table and its domain id column (see ListQuery::fixedJoinOrder())
    const FIELD_DATA_TABLE = 'domain_field_data';
    const FIELD_DATA_ID = 'domain_id';

    /*
     * The fixed join order (see ListQuery::JOIN_ORDER). The fee, its currency, and the user's conversion rate are LEFT
     * JOINs, as the Hosting Services list's are (see HostingList::JOIN_ORDER), so a domain with no fee (fee_id 0, or the
     * id of a fee that no longer exists) stays in the list with NULL fee columns, shown as "No fee", and one whose fee's
     * currency has no rate (or no longer exists) stays with a NULL conversion, shown as "No rate". Both are left out of
     * the total. The rate is joined on the currency row, so a fee whose currency is gone has no rate either. The
     * conversion rate's condition here has no user: joinOrder() adds the signed-in user's id.
     */
    const JOIN_ORDER = array(
        array('domains', 'd', ''),
        array('domain_field_data', 'dfd', ''),
        array('registrar_accounts', 'ra', 'PRIMARY'),
        array('registrars', 'r', 'PRIMARY'),
        array('owners', 'o', 'PRIMARY'),
        array('categories', 'cat', 'PRIMARY'),
        array('fees', 'f', 'PRIMARY', 'f.id = d.fee_id'),
        array('currencies', 'c', 'PRIMARY', 'c.id = f.currency_id'),
        array('currency_conversions', 'cc', 'user_currency', 'cc.currency_id = c.id'),
        array('dns', 'dns', 'PRIMARY'),
        array('ip_addresses', 'ip', 'PRIMARY'));

    // The Hosting Service filter's value for domains with no hosting service (0 already means no filter)
    const NO_SERVICE = -1;

    // Export and the Raw List's order: the expiry date, then the domain (the id keeps domains that tie on both in the
    // same order each time). EXPORT_ORDER_SQL and the keyset (see ListQuery::keysetSql()) are both built from it.
    const EXPORT_ORDER = array('d.expiry_date', 'd.domain', 'd.id');
    const EXPORT_ORDER_SQL = ' ORDER BY ' . self::EXPORT_ORDER[0] . ' ASC, ' . self::EXPORT_ORDER[1] . ' ASC, '
        . self::EXPORT_ORDER[2] . ' ASC';

    // The Live DNS check's join condition: a row only counts for the name it checked
    const LIVE_DNS_JOIN = 'ldc.domain_id = d.id AND ldc.domain = d.domain';

    // Every order ends with the domain and the id
    const TIE_BREAK = array('d.domain ASC', 'd.id ASC');

    /*
     * The keyword search as an SQL condition on a domain column. The term is quoted by PDO rather than pasted into the
     * SQL, and a term that's also a domain or label in another spelling (a pasted xn--mnchen-3ya.de) matches its stored
     * form too. Domains are stored in lowercase, so the term is lowercased. The two values are each worked out from what
     * was typed, so casing rules can't send both to the wrong spelling.
     */
    public static function keywordCondition(\PDO $pdo, $column, $term)
    {
        $term = htmlspecialchars_decode((string) $term, ENT_QUOTES);
        $lower = mb_strtolower($term, 'UTF-8');
        $conditions = array($column . ' LIKE ' . $pdo->quote('%' . $lower . '%'));
        $idn = Domain::normalize($term);
        if ($idn !== '' && $idn !== $lower) $conditions[] = $column . ' LIKE ' . $pdo->quote('%' . $idn . '%');
        return '(' . implode(' OR ', $conditions) . ')';
    }

    /*
     * The list's filters, checked the way the page has always checked them: the id filters as whole numbers, the TLD
     * checked and turned into its stored form (so xn--p1ai finds domains under рф), the status from a fixed list,
     * falling back to Live, and the fixed choices (see normalizeLock(), normalizeLiveDns(), and DomainFilters::normalize()).
     * $request holds the raw values (a missing key, or one that isn't a single value, counts as no filter).
     */
    public static function normalizeState(array $request)
    {
        $single = function ($key) use ($request) {
            $value = $request[$key] ?? '';
            return is_scalar($value) ? (string) $value : '';
        };

        $state = array();
        foreach (array('pcid', 'oid', 'dnsid', 'ipid', 'rid', 'raid', 'segid') as $key) {
            $state[$key] = (int) $single($key);
        }
        // The Hosting Service filter. The Hosting Provider filter it replaced (whid) is no longer read, since a saved
        // provider id isn't a service id.
        $state['hsid'] = self::checkedServiceId($single('hsid'));

        $tld = (new Sanitize())->text($single('tld'));
        // As on the page, a TLD of "0" skips the check and stays as it is
        if ($tld && $tld != '') {
            if ((new Validate())->tld($tld) == false || $tld == '0') {
                $tld = '';
            } else {
                $tld = Domain::normalizeTld(htmlspecialchars_decode($tld, ENT_QUOTES));
            }
        }
        $state['tld'] = $tld;

        $is_active = $single('is_active');
        $state['is_active'] = in_array($is_active, self::VALID_IS_ACTIVE, true) ? $is_active : 'LIVE';

        $state['lock'] = self::normalizeLock($request['lock'] ?? '');
        $state['livedns'] = self::normalizeLiveDns($request['livedns'] ?? '');
        // The Health and Redirect filters (DomainMOD\DomainHealth), only while health is there and a check counts
        $state['health'] = DomainHealth::normalizeFilter($request['health'] ?? '');
        $state['redirect'] = DomainHealth::normalizeRedirectFilter($request['redirect'] ?? '');
        foreach (array_keys(DomainFilters::FILTERS) as $key) {
            $state[$key] = DomainFilters::normalize($key, $request[$key] ?? '');
        }
        // The Listed On filter (a marketplace's id, see DomainInvesting), only once the 5.01.0 update has added listings
        $state['mpid'] = self::normalizeMarketplace($single('mpid'));

        return $state;
    }

    // A Listed On filter value as the list uses it: a marketplace's id, or 0 (no filter) for anything else, or for any
    // value before the 5.01.0 database update adds the listings (see DomainInvesting::isAvailable())
    public static function normalizeMarketplace($mpid)
    {
        $mpid = is_scalar($mpid) ? (int) $mpid : 0;
        return $mpid > 0 && DomainInvesting::isAvailable() ? $mpid : 0;
    }

    /*
     * The Listed On filter's condition for a value (checked with normalizeMarketplace()), written on the domains table
     * alone (as d): '' for 0 (no filter), and the domains with a listing on that marketplace
     */
    public static function marketplaceCondition($mpid)
    {
        $mpid = (int) $mpid;
        if ($mpid <= 0) return '';
        return " AND EXISTS (SELECT 1 FROM domain_listings AS fdl WHERE fdl.domain_id = d.id"
            . " AND fdl.marketplace_id = '" . $mpid . "') ";
    }

    // A Hosting Service filter value as the list uses it: a service's id, NO_SERVICE, or 0 (no filter) for any other
    // number
    public static function checkedServiceId($hsid)
    {
        $hsid = (int) $hsid;
        return $hsid < 0 && $hsid !== self::NO_SERVICE ? 0 : $hsid;
    }

    /*
     * The Hosting Service filter's condition for a value (checked with checkedServiceId()), written on the domains table
     * alone (as d), so the filter menus that query domains without the list's joins can use it too: '' for 0 (no
     * filter), the domains linked to a service for its id (whatever else they're linked to), and for NO_SERVICE the
     * domains with no link to a service that exists, as their Hosting Services cell is blank (see DomainHostingLinks)
     */
    public static function serviceCondition($hsid)
    {
        $hsid = self::checkedServiceId($hsid);
        if ($hsid === 0) return '';
        if ($hsid === self::NO_SERVICE) {
            return " AND NOT EXISTS (SELECT 1 FROM domain_hosting_services AS ndh JOIN hosting_services AS nhs"
                . " ON nhs.id = ndh.service_id WHERE ndh.domain_id = d.id) ";
        }
        return " AND EXISTS (SELECT 1 FROM domain_hosting_services AS fdh WHERE fdh.domain_id = d.id"
            . " AND fdh.service_id = '" . $hsid . "') ";
    }

    /*
     * The Live DNS filter's value (see LiveDns::FILTERS), or '' for none: anything else, or any value before the 4.27.0
     * database update adds the table it filters on, is no filter
     */
    public static function normalizeLiveDns($value)
    {
        if (!is_string($value) || !array_key_exists($value, LiveDns::FILTERS)) return '';
        return LiveDns::isAvailable() ? $value : '';
    }

    /*
     * The Registry Status filter's value (see DomainStatus::FILTERS), or '' for none: anything else, or any value before
     * the 4.27.0 database update adds the columns it filters on, is no filter
     */
    public static function normalizeLock($value)
    {
        $lock = DomainStatus::normalizeFilter($value);
        return ($lock !== '' && DomainStatus::isAvailable()) ? $lock : '';
    }

    /*
     * The filter conditions for a state (see normalizeState()), the keyword, and the date range, as the page's named
     * SQL fragments, each starting with " AND " or empty. $start_date and $end_date are checked dates, or
     * 'YYYY-MM-DD' (or '') when there's no range. $segment is the segment's stored domain list, when the page has
     * already read it (see Segment::storedRow()), so it can't change between the page's check and the filters.
     */
    public function filterParts(array $state, $keyword, $start_date, $end_date, $segment = null)
    {
        $parts = $this->sharedParts($state, $keyword, $start_date, $end_date);

        if ($state['segid'] !== 0) {
            $parts['segid_string'] = " AND d.domain IN (" . ($segment ?? (new Segment())->getSegment($state['segid'])) . ")";
        } else {
            $parts['segid_string'] = '';
        }

        $id_columns = array('pcid' => 'd.cat_id', 'oid' => 'o.id', 'dnsid' => 'dns.id', 'ipid' => 'ip.id',
            'rid' => 'r.id', 'raid' => 'd.account_id');
        foreach ($id_columns as $key => $column) {
            $parts[$key . '_string'] = $state[$key] !== 0 ? " AND " . $column . " = '" . (int) $state[$key] . "' " : '';
        }

        return $parts;
    }

    /*
     * The filter conditions for a filter menu's query, with the same keys as filterParts(), but written on the domains
     * table alone (as d), since a menu doesn't join the list's other tables. The segment's is a subquery on its stored
     * domains, so nine menus don't each repeat a long list. A menu joins them without its own filter's (see
     * filterSqlWithout()).
     */
    public function menuParts(array $state, $keyword, $start_date, $end_date)
    {
        $parts = $this->sharedParts($state, $keyword, $start_date, $end_date);

        $parts['segid_string'] = $state['segid'] !== 0
            ? " AND d.domain IN (SELECT domain FROM segment_data WHERE segment_id = '" . (int) $state['segid'] . "') " : '';

        $id_columns = array('pcid' => 'd.cat_id', 'oid' => 'd.owner_id', 'dnsid' => 'd.dns_id', 'ipid' => 'd.ip_id',
            'rid' => 'd.registrar_id', 'raid' => 'd.account_id');
        foreach ($id_columns as $key => $column) {
            $parts[$key . '_string'] = $state[$key] !== 0 ? " AND " . $column . " = '" . (int) $state[$key] . "' " : '';
        }

        return $parts;
    }

    // The fragments filterParts() and menuParts() have in common, all written on the domains table alone (as d)
    protected function sharedParts(array $state, $keyword, $start_date, $end_date)
    {
        $pdo = $this->pdo;
        $parts = array('is_active_string' => self::activeCondition($state['is_active']));

        // Before the 5.0.0 update there are no hosting links, so the filter is no filter
        $parts['hsid_string'] = $this->linksAvailable() ? self::serviceCondition($state['hsid'] ?? 0) : '';

        $parts['range_string'] = '';
        if ($start_date != '' && $start_date != 'YYYY-MM-DD') {
            $parts['range_string'] = " AND (d.expiry_date >= " . $pdo->quote($start_date) . " AND d.expiry_date <= "
                . $pdo->quote($end_date) . ")";
        }

        $parts['tld_string'] = $state['tld'] != '' ? " AND d.tld = " . $pdo->quote($state['tld']) . " " : '';

        $parts['search_string'] = $keyword != '' ? " AND " . self::keywordCondition($pdo, 'd.domain', $keyword) . " " : '';

        $parts['lock_string'] = DomainStatus::filterCondition($state['lock'] ?? '');
        $parts['livedns_string'] = LiveDns::filterCondition($state['livedns'] ?? '');
        foreach (array_keys(DomainFilters::FILTERS) as $key) {
            $parts[$key . '_string'] = DomainFilters::condition($key, $state[$key] ?? '');
        }
        $parts['mpid_string'] = self::marketplaceCondition($state['mpid'] ?? 0);
        // The Health and Redirect filters (DomainMOD\DomainHealth) join only when they apply, since health may not be
        // available, and their conditions can't be built without a database
        $health_string = DomainHealth::filterCondition($state['health'] ?? '');
        if ($health_string !== '') $parts['health_string'] = $health_string;
        $redirect_string = DomainHealth::redirectCondition($state['redirect'] ?? '');
        if ($redirect_string !== '') $parts['redirect_string'] = $redirect_string;

        return $parts;
    }

    // The Status filter's condition: LIVE and ALL are lists of statuses, and anything else is one status
    protected static function activeCondition($is_active)
    {
        $active_lists = array(
            'LIVE' => "('1', '2', '3', '4', '5', '6', '7', '8', '9')",
            'ALL' => "('0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10')");
        if (isset($active_lists[$is_active])) return " AND d.active IN " . $active_lists[$is_active] . " ";
        return " AND d.active = '" . (int) $is_active . "' ";
    }

    // How many of a segment's domains the segment flags write (see writeSegmentFlags()) reads and writes at a time
    const SEGMENT_FLAG_BATCH = 500;

    // The name of segment_data's index on the segment's id (see segmentIndexName()), by connection, worked out once per
    // request
    protected static $segment_index = array();

    /*
     * Writes a segment's "filtered" flags, which mark its active domains that the list's other filters leave out, for
     * domains/results.php's Matching But Filtered Domains list. $filter_sql is the list's other filters, without the
     * segment's, $segment is the segment's stored domain list the page's filters were built from, and $params the
     * filters' bound values.
     *
     * It's one short transaction at REPEATABLE READ, so other requests see the flags as they were or as they end up,
     * never half done. First the segment's list is read again with a shared lock, and if it's changed since the filters
     * were built (it was edited in the meantime), nothing is written and it returns 'changed'. Otherwise the segment's
     * active rows are read and locked a batch at a time, in id order (the latest data, so a domain made active a moment
     * ago is included). The names the other filters match are found with a plain read, which takes no row locks, and
     * the batch's flags are written by id, cleared for those names and set for the rest, with every value bound, so no
     * SQL grows with the segment. With the index on segment_id alone (added in 4.27.0, see segmentIndexName()), only
     * the segment's own rows are locked, in the same id order as Maintenance::updateSegments() takes them, which keeps
     * the two from deadlocking each other. Without it, the batches can also lock other segments' rows as they're read.
     * A lock wait timeout or a deadlock rolls it back and it's tried once more, and any other error (or a second
     * failure) is thrown, after the rollback. Returns 'written' when the flags are written.
     *
     * With custom field filters on, $fields_key is the page's CustomFieldFilter::fieldsKey(), and the custom fields are
     * read once more just before the commit: when they've changed since the page read them (a filtered field replaced
     * under the same name), the flags were worked out from the old filter, so it rolls back and returns
     * 'fields_changed'.
     */
    public function writeSegmentFlags($segid, $filter_sql, $segment, array $params = array(), $fields_key = null)
    {
        for ($attempt = 1; ; $attempt++) {

            try {

                return $this->writeSegmentFlagsOnce((int) $segid, $filter_sql, (string) $segment, $params, $fields_key);

            } catch (\PDOException $e) {

                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                if ($attempt >= 2 || !in_array((int) ($e->errorInfo[1] ?? 0), array(1205, 1213), true)) throw $e;

            } catch (\Throwable $e) {

                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;

            }

        }
    }

    // One try of writeSegmentFlags()
    protected function writeSegmentFlagsOnce($segid, $filter_sql, $segment, array $params, $fields_key = null)
    {
        $pdo = $this->pdo;
        // Named where it exists, so the batches read only the segment's rows, in id order, even for a segment that holds
        // most of the table
        $index_name = $this->segmentIndexName();
        $index_hint = $index_name !== '' ? " FORCE INDEX (`" . str_replace('`', '``', $index_name) . "`)" : "";

        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT `segment`
            FROM segments
            WHERE id = :segid
            LOCK IN SHARE MODE");
        $stmt->bindValue('segid', $segid, \PDO::PARAM_INT);
        $stmt->execute();
        $current = $stmt->fetchColumn();
        $stmt->closeCursor();

        if ($current === false || (string) $current !== $segment) {

            $pdo->rollBack();
            return 'changed';

        }

        $last = 0;

        do {

            // The next batch of the segment's active rows, locked
            $stmt = $pdo->prepare("
                SELECT id, domain
                FROM segment_data" . $index_hint . "
                WHERE segment_id = :segid
                  AND active = '1'
                  AND id > :sg_last
                ORDER BY id ASC
                LIMIT " . self::SEGMENT_FLAG_BATCH . "
                FOR UPDATE");
            $stmt->execute(array('segid' => $segid, 'sg_last' => $last));
            $batch = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
            $stmt->closeCursor();

            if (!$batch) break;
            $last = max(array_keys($batch));

            $names = array();
            foreach (array_values(array_unique($batch)) as $n => $name) {
                $names['sg' . $n] = $name;
            }

            // The ones the list's other filters match
            $stmt = $pdo->prepare("SELECT DISTINCT d.domain" . $this->fromSql() . $filter_sql . " AND d.domain IN (:"
                . implode(', :', array_keys($names)) . ")");
            $stmt->execute($params + $names);
            $matches = array();
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $n => $match) {
                $matches['sm' . $n] = $match;
            }
            $stmt->closeCursor();

            // The batch's flags: cleared for the matches, set for the rest. The names are compared in SQL, with the
            // column's own collation, as the filters compared them (a name stored with a trailing space still equals
            // the name without it).
            $ids = array();
            foreach (array_keys($batch) as $n => $id) {
                $ids['si' . $n] = $id;
            }
            $stmt = $pdo->prepare("
                UPDATE segment_data
                SET filtered = " . ($matches ? "CASE WHEN domain IN (:" . implode(', :', array_keys($matches))
                    . ") THEN '0' ELSE '1' END" : "'1'") . "
                WHERE id IN (:" . implode(', :', array_keys($ids)) . ")");
            $stmt->execute($ids + $matches);

        } while (count($batch) === self::SEGMENT_FLAG_BATCH);

        if ($fields_key !== null) {

            $fields_now = new CustomFieldFilter(CustomField::readFilterFields($pdo, 'domain_fields'), 'dfd');
            if (!hash_equals((string) $fields_key, $fields_now->fieldsKey())) {

                $pdo->rollBack();
                return 'fields_changed';

            }

        }

        $pdo->commit();
        return 'written';
    }

    /*
     * The name of segment_data's index on the segment's id alone (added in 4.27.0, usually named segment_id), when it's
     * there and usable (see ListQuery::indexUsable()), or '' when it isn't. An index that starts with the segment's id
     * but has more columns doesn't count, since its entries aren't in id order within a segment. A failed check counts
     * as no index.
     */
    protected function segmentIndexName()
    {
        $key = spl_object_id($this->pdo);

        if (!isset(self::$segment_index[$key])) {

            try {

                $rows = $this->pdo->query("
                    SELECT *
                    FROM `INFORMATION_SCHEMA`.`STATISTICS`
                    WHERE `TABLE_SCHEMA` = DATABASE()
                      AND `TABLE_NAME` = 'segment_data'")->fetchAll(\PDO::FETCH_ASSOC);

                // Each index's columns, in order, and whether it can be used
                $indexes = array();
                foreach ($rows as $row) {
                    $row = array_change_key_case($row, CASE_LOWER);
                    $name = (string) $row['index_name'];
                    $indexes[$name]['columns'][(int) $row['seq_in_index']] = strtolower((string) $row['column_name']);
                    $indexes[$name]['usable'] = ($indexes[$name]['usable'] ?? true) && self::indexUsable($row);
                }

                $found = '';
                foreach ($indexes as $name => $index) {
                    if ($index['usable'] && $index['columns'] === array(1 => 'segment_id')
                        && ($found === '' || $name === 'segment_id')) {
                        $found = (string) $name;
                    }
                }
                self::$segment_index[$key] = $found;

            } catch (\Throwable $e) {

                self::$segment_index[$key] = '';

            }

        }

        return self::$segment_index[$key];
    }

    /*
     * How many of a segment's active domains the list's filters leave out (its "Matching But Filtered Domains"),
     * worked out from the filters themselves rather than read back from the segment's stored flags. $filter_sql is the
     * list's filters, which include the segment's, and $params their bound values. It's a plain read, which takes no row
     * locks.
     */
    public function segmentFilteredCount($segid, $filter_sql, array $params = array())
    {
        $stmt = $this->pdo->prepare("
            SELECT count(*)
            FROM segment_data AS sd
            WHERE sd.segment_id = :sf_segid
              AND sd.active = '1'
              AND NOT EXISTS (SELECT 1" . $this->fromSql() . $filter_sql . " AND d.domain = sd.domain)");
        $stmt->execute(array('sf_segid' => (int) $segid) + $params);
        $count = $stmt->fetchColumn();
        $stmt->closeCursor();
        return (int) $count;
    }

    // Every filter fragment joined, in the page's order
    public static function filterSql(array $parts)
    {
        return $parts['is_active_string'] . $parts['segid_string'] . $parts['pcid_string'] . $parts['oid_string']
            . $parts['dnsid_string'] . $parts['ipid_string'] . $parts['hsid_string'] . $parts['rid_string']
            . $parts['raid_string'] . $parts['range_string'] . $parts['tld_string'] . $parts['search_string']
            . ($parts['autorenew_string'] ?? '') . ($parts['privacy_string'] ?? '') . ($parts['sslcert_string'] ?? '')
            . ($parts['refresh_string'] ?? '') . ($parts['lock_string'] ?? '') . ($parts['livedns_string'] ?? '')
            . ($parts['health_string'] ?? '') . ($parts['redirect_string'] ?? '') . ($parts['forsale_string'] ?? '')
            . ($parts['mpid_string'] ?? '') . ($parts['offers_string'] ?? '') . ($parts['decision_string'] ?? '');
    }

    /*
     * The filter fragments joined without one filter's (by its key, such as 'rid'), for that filter's own menu, so the
     * menu lists every choice the other filters leave
     */
    public static function filterSqlWithout(array $parts, $key)
    {
        $parts[$key . '_string'] = '';
        return self::filterSql($parts);
    }

    // Whether the database has been updated to a version with hosting services (see Hosting::isAvailable())
    public function hostingAvailable()
    {
        return Hosting::isAvailable($this->pdo);
    }

    /*
     * Whether the database has a domain's hosting services as link rows (the 5.0.0 update, see
     * DomainHostingLinks::isAvailable()). Until it has, the list shows no hosting services and nothing it builds names
     * domain_hosting_services or domains.service_id.
     */
    public function linksAvailable()
    {
        return DomainHostingLinks::isAvailable($this->pdo);
    }

    /*
     * The fixed join order (see ListQuery::joinOrder()): JOIN_ORDER with the signed-in user's id in the conversion
     * rate's condition, then each domain's Live DNS check (for its current name), left joined through its primary key,
     * only while the database has the table (see LiveDns::isAvailable()). A domain's hosting services aren't joined:
     * they're read for each page's rows (see attachServices()). The user's id is written into the SQL as a whole
     * number, as fromSql() writes it, since the counts bind only the filters' values.
     */
    protected function joinOrder()
    {
        $order = static::JOIN_ORDER;
        foreach ($order as $n => $table) {
            if ($table[1] === 'cc') $order[$n][3] = $table[3] . " AND cc.user_id = '" . (int) $this->user_id . "'";
        }
        if ($this->hasLiveDns()) $order[] = array('domain_dns_check', 'ldc', 'PRIMARY', self::LIVE_DNS_JOIN);
        return $order;
    }

    /*
     * The tables the list joins, and the conditions that join them (see ListQuery::fromSql()). Without the fixed join
     * order, the LEFT JOINs (the fee, its currency, the user's conversion rate, and the Live DNS check, see JOIN_ORDER)
     * are written next to domains, since a comma join binds more loosely than LEFT JOIN and a LEFT JOIN's ON can only
     * name the tables in its own operand. Neither order has a WHERE condition on a LEFT JOINed table, which would drop
     * the domains without a match.
     */
    public function fromSql()
    {
        if ($this->fixedJoinOrder()) {
            $tables = $this->joinOrderTables();
        } else {
            $tables = "domains AS d
                 LEFT JOIN fees AS f ON f.id = d.fee_id
                 LEFT JOIN currencies AS c ON c.id = f.currency_id
                 LEFT JOIN currency_conversions AS cc ON cc.currency_id = c.id AND cc.user_id = '" . (int) $this->user_id . "'"
                . ($this->hasLiveDns() ? "
                 LEFT JOIN domain_dns_check AS ldc ON " . self::LIVE_DNS_JOIN : "")
                . ", registrar_accounts AS ra, registrars AS r, owners AS o, categories AS cat, dns AS dns, ip_addresses AS ip, domain_field_data AS dfd";
        }

        return "
            FROM " . $tables . "
            WHERE d.account_id = ra.id
              AND ra.registrar_id = r.id
              AND ra.owner_id = o.id
              AND d.cat_id = cat.id
              AND d.dns_id = dns.id
              AND d.ip_id = ip.id
              AND d.id = dfd.domain_id";
    }

    /*
     * The SQL for the list's total cost in the user's currency (grand_total), how many of its domains have no fee
     * (no_fee_count: fee_id 0, or a fee that no longer exists), and how many have a fee but no conversion rate for its
     * currency (no_rate_count, no_currency_count of them because the currency no longer exists), the ones the total leaves
     * out, read in one pass (add fromSql() and the filters)
     */
    public static function totalsSql()
    {
        return "SELECT SUM(d.total_cost * cc.conversion) AS grand_total,"
            . " COALESCE(SUM(CASE WHEN f.id IS NULL THEN 1 ELSE 0 END), 0) AS no_fee_count,"
            . " COALESCE(SUM(CASE WHEN f.id IS NOT NULL AND cc.conversion IS NULL THEN 1 ELSE 0 END), 0) AS no_rate_count,"
            . " COALESCE(SUM(CASE WHEN f.id IS NOT NULL AND c.id IS NULL THEN 1 ELSE 0 END), 0) AS no_currency_count";
    }

    // Whether the domains table has the registry status columns (see DomainStatus::isAvailable())
    public function hasStatusColumns()
    {
        return DomainStatus::isAvailable($this->pdo);
    }

    // Whether the database has Live DNS's table (see LiveDns::isAvailable())
    public function hasLiveDns()
    {
        return LiveDns::isAvailable($this->pdo);
    }

    /*
     * The columns every row has, plus the registry status columns (under their ds1_ aliases), and the Live DNS badge's
     * columns (under ldc1_ aliases, since custom field names can only hold letters and underscores), each once the
     * 4.27.0 database update adds them, and the current custom fields
     */
    public function selectSql()
    {
        return "SELECT " . self::SELECT_COLUMNS
            . ($this->hasStatusColumns() ? DomainStatus::selectSql('d') : '')
            . ($this->hasLiveDns() ? LiveDns::LIST_SELECT : '')
            . ($this->with_health ? DomainHealth::listSelect() : '')
            . ($this->forSaleAvailable() ? DomainInvesting::listSelect($this->user_id) : '')
            . ($this->with_offers ? DomainOffers::listSelect($this->user_id) : '')
            . ($this->decisionAvailable() ? ", " . RenewalDecision::currentSql('d') . " AS renewal_state" : '') . $this->field_columns;
    }

    /*
     * Whether the rows include the offer columns' values (see DomainOffers::listSelect()): only while one of the Offers,
     * Highest Offer, and Latest Offer columns is shown, since each is a subquery, and only while the offers log is there.
     * The export reads its own summaries instead (see exportKeyBatch()).
     */
    public $with_offers = false;

    public function withOffers($with = true)
    {
        $this->with_offers = $with && DomainOffers::isAvailable($this->pdo);
        return $this;
    }

    // Whether the database has Renew or Drop's decision columns (see RenewalDecision::isAvailable()), so every row has its
    // current decision (renewal_state) for the Renewal Decision column and the export
    public function decisionAvailable()
    {
        return RenewalDecision::isAvailable($this->pdo);
    }

    // Whether the database has the 5.01.0 update's for-sale columns and listings (see DomainInvesting::isAvailable())
    public function forSaleAvailable()
    {
        return DomainInvesting::isAvailable($this->pdo);
    }

    /*
     * Whether the rows include the Health column's values and the Export's redirect columns (see
     * DomainHealth::listSelect()): only while the column is shown, or for the Export, since each is a set of subqueries.
     * The redirect columns are there whenever health is, even with every check turned off.
     */
    public $with_health = false;

    public function withHealth($with = true)
    {
        $this->with_health = $with && DomainHealth::isAvailable($this->pdo);
        return $this;
    }

    // The names of the list's own columns in its rows (see ListQuery::builtInColumnNames()), with the hosting services'
    // (service_names, added to each row by attachServices(), and the 4.27.0 list's service_id and service_name, kept
    // reserved), whatever the database's version
    public static function builtInColumnNames()
    {
        return array_merge(parent::builtInColumnNames(), array('service_id', 'service_name', 'service_names', 'for_sale',
            'asking_price', 'min_offer', 'sale_currency_id', 'sale_currency', 'sale_conversion', 'listing_names', 'offer_count',
            'offer_rows', 'offer_highest', 'offer_latest', 'offer_summary', 'renewal_state', 'health_decision'));
    }

    /*
     * Adds each row's hosting services that still exist (DomainHostingLinks::forDomains(), as service_names: a list of
     * array('id', 'name'), in name order) once the 5.0.0 update has added the link table. Rows keep their order.
     */
    public function attachServices(array $rows)
    {
        if (!$rows || !$this->linksAvailable()) return $rows;
        $links = (new DomainHostingLinks($this->pdo))->forDomains(array_map(function ($row) {
            return (int) $row->id;
        }, $rows));
        foreach ($rows as $row) $row->service_names = $links[(int) $row->id] ?? array();
        return $rows;
    }

    // One page of rows (see ListQuery::rows()), with their hosting services and listings
    public function rows($filter_sql, array $search, $order_sql, $start, $length, array $filter_params = array())
    {
        return $this->attachListings($this->attachServices(parent::rows($filter_sql, $search, $order_sql, $start, $length,
            $filter_params)));
    }

    // Adds each row's listings (DomainInvesting::attachListings()) once the 5.01.0 update has added them
    public function attachListings(array $rows)
    {
        return $rows && $this->forSaleAvailable() ? DomainInvesting::attachListings($this->pdo, $rows) : $rows;
    }

    /*
     * The export's groups (see ListQuery::exportChunks()), each with its rows' hosting services, listings, and offer
     * summaries once their tables are there: a group is read in full first, which its byte estimate already bounds (see
     * rowBytesSql())
     */
    public function exportChunks($filter_sql, array $params, $keys_per_chunk = null)
    {
        $this->batch_offers = null;
        foreach (parent::exportChunks($filter_sql, $params, $keys_per_chunk) as $group) {
            if (!$this->linksAvailable() && !$this->forSaleAvailable() && $this->batch_offers === null) {
                yield $group;
                continue;
            }
            $rows = $this->attachListings($this->attachServices(iterator_to_array($group, false)));
            if ($this->batch_offers !== null) {
                foreach ($rows as $row) $row->offer_summary = $this->batch_offers[(int) $row->id] ?? null;
            }
            yield $rows;
        }
        $this->batch_offers = null;
    }

    // The current key batch's offer summaries (DomainOffers::summaries(), by domain id), or null when the offers log
    // isn't there (see exportKeyBatch())
    protected $batch_offers = null;

    // Reads the offer summaries of a whole key batch's domains in one grouped query (see DomainOffers::summaries()), so
    // a batch split into several byte groups reads each domain's offers once
    protected function exportKeyBatch(array $keys)
    {
        $this->batch_offers = DomainOffers::isAvailable($this->pdo)
            ? DomainOffers::summaries($this->pdo, array_column($keys, 'ks_id'), $this->user_id) : null;
    }

    // Each row's size in bytes, as SQL (see ListQuery::rowBytesSql()), with an allowance for each hosting service link
    protected function rowBytesSql()
    {
        $bytes = parent::rowBytesSql();
        if ($this->linksAvailable()) {
            $bytes = "(" . $bytes . " + (SELECT COUNT(*) FROM domain_hosting_services AS bdh WHERE bdh.domain_id = d.id) * "
                . DomainHostingLinks::EXPORT_BYTES_PER_LINK . ")";
        }
        // and for each listing, its URL and its marketplace's name (see DomainInvesting::MAX_NAME)
        if ($this->forSaleAvailable()) {
            $bytes = "(" . $bytes . " + (SELECT COALESCE(SUM(LENGTH(bdl.listing_url)), 0) + COUNT(*) * "
                . (DomainInvesting::MAX_NAME * 3 + 8) . " FROM domain_listings AS bdl WHERE bdl.domain_id = d.id))";
        }
        return $bytes;
    }

    // The search box's conditions (see ListQuery::searchSql()), where the domain always shows, so it always also matches
    // a word's stored IDN form, as the keyword filter does
    public function searchSql(array $tokens, array $columns)
    {
        return parent::searchSql($tokens, $columns + array('idn' => array('d.domain')));
    }

    // The Domains list's columns, for ListQuery::tableSearchSql()
    protected function listColumns(array $settings)
    {
        return new DomainListColumns($settings, $this->fields, $this->linksAvailable());
    }

} //@formatter:on
