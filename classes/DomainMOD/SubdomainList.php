<?php
/**
 * /classes/DomainMOD/SubdomainList.php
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
 * Which subdomains are in the Subdomains list, and in what order (see Subdomains). The list page (subdomains/index.php)
 * and its server-side data endpoint (subdomains/list-data.php) both build their filters here, as the Watch List does, so
 * the first page, the pages DataTables fetches afterwards, the counts, and Export can't drift apart.
 *
 * One row per subdomain: the parent domain is a JOIN (a subdomain always has one), and the IP address, category, and
 * owner are LEFT JOINs, so a subdomain with no IP address (ip_id 0) shows None. The hosting services are read for the
 * rows shown (SubdomainHostingLinks), and the SSL Certificate column comes from a subquery (Subdomains::
 * liveCertificateSql()), so neither repeats rows. Each filter on a linked table is an EXISTS condition, as DomainFilters
 * does, so filters never repeat rows or change the paging.
 */
class SubdomainList extends ListQuery
{
    const TIE_BREAK = array('s.subdomain ASC', 's.id ASC');

    // The keyword's longest length, as the other lists allow
    const MAX_SEARCH_LENGTH = 200;

    // Rows read at a time for the export
    const EXPORT_CHUNK = 500;

    // The IP Address filter's value for subdomains with no IP address (0 already means no filter)
    const NO_IP = -1;

    // The Status filter's choices (LIVE is the default)
    const STATUS_CHOICES = array('LIVE', 'INACTIVE', 'ALL');

    public function __construct(\PDO $pdo, $user_id)
    {
        // No custom fields: subdomains have none, and ListQuery's constructor would read a custom field join
        $this->pdo = $pdo;
        $this->user_id = (int) $user_id;
        $this->fields = array();
        $this->field_columns = '';
    }

    public function fromSql()
    {
        return "
            FROM subdomains AS s
            JOIN domains AS d ON d.id = s.domain_id
            LEFT JOIN ip_addresses AS ip ON ip.id = s.ip_id
            LEFT JOIN categories AS cat ON cat.id = d.cat_id
            LEFT JOIN owners AS o ON o.id = d.owner_id
            WHERE 1 = 1";
    }

    public function selectSql()
    {
        return "
            SELECT s.id, s.subdomain, s.domain_id, s.ip_id, s.notes, s.active, s.created_by, s.insert_time,
                   d.domain AS domain_name, d.active AS domain_active, ip.name AS ip_name, ip.ip,
                   cat.id AS cat_id, cat.name AS cat_name, o.id AS owner_id, o.name AS owner_name,
                   " . Subdomains::liveCertificateSql('s') . " AS ssl_id,
                   " . Subdomains::liveCertificateSql('s', 'name') . " AS ssl_name,
                   " . Subdomains::liveCertificateSql('s', 'expiry_date') . " AS ssl_expiry_date";
    }

    protected function listColumns(array $settings)
    {
        return new SubdomainListColumns($settings);
    }

    /*
     * The filters from a request, checked: each is its default when it's missing or not one of its allowed values.
     * search_for (a keyword, cut to MAX_SEARCH_LENGTH), is_active (LIVE, the default, INACTIVE, or ALL), did (the
     * parent domain's id), parent (live or notlive, the parent's status), ipid (an IP address's id, or NO_IP), hsid (a
     * hosting service's id), pcid (a category's id), oid (an owner's id), and sslcert (live or none).
     */
    public static function normalizeState(array $get)
    {
        $text = function ($key) use ($get) {
            return is_string($get[$key] ?? null) ? trim($get[$key]) : '';
        };
        $id = function ($key) use ($text) {
            return Hosting::postedInt($text($key), 0);
        };
        $ipid = $text('ipid') === (string) self::NO_IP ? self::NO_IP : $id('ipid');
        return array(
            'search_for' => mb_substr($text('search_for'), 0, self::MAX_SEARCH_LENGTH, 'UTF-8'),
            'is_active' => in_array($text('is_active'), self::STATUS_CHOICES, true) ? $text('is_active') : 'LIVE',
            'did' => $id('did'),
            'parent' => in_array($text('parent'), array('live', 'notlive'), true) ? $text('parent') : '',
            'ipid' => $ipid,
            'hsid' => $id('hsid'),
            'pcid' => $id('pcid'),
            'oid' => $id('oid'),
            'sslcert' => in_array($text('sslcert'), array('live', 'none'), true) ? $text('sslcert') : '');
    }

    // The filters (see normalizeState()) as SQL and bound values (array('sql', 'params'))
    public function filterParts(array $state)
    {
        $sql = '';
        $params = array();

        if ($state['is_active'] === 'LIVE') $sql .= " AND s.active = '1'";
        if ($state['is_active'] === 'INACTIVE') $sql .= " AND s.active = '0'";
        if ($state['did'] > 0) {
            $sql .= " AND s.domain_id = :f_did";
            $params['f_did'] = $state['did'];
        }
        // A parent is live unless it's Expired or Sold, as the Find task counts it
        if ($state['parent'] === 'live') $sql .= " AND d.active NOT IN ('0', '10')";
        if ($state['parent'] === 'notlive') $sql .= " AND d.active IN ('0', '10')";
        if ($state['ipid'] === self::NO_IP) {
            $sql .= " AND NOT EXISTS (SELECT 1 FROM ip_addresses AS fip WHERE fip.id = s.ip_id)";
        } elseif ($state['ipid'] > 0) {
            $sql .= " AND s.ip_id = :f_ipid";
            $params['f_ipid'] = $state['ipid'];
        }
        if ($state['hsid'] > 0) {
            $sql .= " AND EXISTS (SELECT 1 FROM subdomain_hosting_services AS fshs WHERE fshs.subdomain_id = s.id AND fshs.service_id = :f_hsid)";
            $params['f_hsid'] = $state['hsid'];
        }
        if ($state['pcid'] > 0) {
            $sql .= " AND d.cat_id = :f_pcid";
            $params['f_pcid'] = $state['pcid'];
        }
        if ($state['oid'] > 0) {
            $sql .= " AND d.owner_id = :f_oid";
            $params['f_oid'] = $state['oid'];
        }
        if ($state['sslcert'] !== '') {
            $sql .= " AND " . ($state['sslcert'] === 'none' ? 'NOT ' : '') . "EXISTS (SELECT 1 FROM ssl_certs AS fsc"
                . " WHERE fsc.subdomain_id = s.id AND fsc.active IN " . SslList::LIVE_STATUSES . ")";
        }
        if ($state['search_for'] !== '') {
            // The whole keyword in the subdomain or the parent (stored in lowercase, or in their IDN form), with \, %, and
            // _ matching themselves
            $lower = mb_strtolower($state['search_for'], 'UTF-8');
            $alternatives = array("s.subdomain LIKE :f_kw_sub ESCAPE '\\\\'", "d.domain LIKE :f_kw_dom ESCAPE '\\\\'");
            $params['f_kw_sub'] = self::likeValue($lower);
            $params['f_kw_dom'] = self::likeValue($lower);
            $idn = Domain::normalize($state['search_for']);
            if ($idn !== '' && $idn !== $lower) {
                $alternatives[] = "s.subdomain LIKE :f_kw_idn ESCAPE '\\\\'";
                $params['f_kw_idn'] = self::likeValue($idn);
            }
            $sql .= " AND (" . implode(' OR ', $alternatives) . ")";
        }

        return array('sql' => $sql, 'params' => $params);
    }

    /*
     * The export's rows, by subdomain, a chunk at a time (keyset), as a generator of chunks, each a generator of rows
     * with their hosting services. It never starts or ends a transaction: the export runs it inside beginSnapshot() and
     * endSnapshot().
     */
    public function exportChunks($filter_sql, array $params, $keys_per_chunk = null)
    {
        $limit = max(1, (int) ($keys_per_chunk ?? self::EXPORT_CHUNK));
        $last = null;
        $links = new SubdomainHostingLinks($this->pdo);
        while (true) {
            $stmt = $this->pdo->prepare($this->selectSql() . $this->fromSql() . $filter_sql
                . ($last !== null ? " AND s.subdomain > :ks_subdomain" : '') . " ORDER BY s.subdomain LIMIT " . $limit);
            $stmt->execute($params + ($last !== null ? array('ks_subdomain' => $last) : array()));
            $rows = $stmt->fetchAll(\PDO::FETCH_OBJ);
            $stmt->closeCursor();
            if (!$rows) break;
            $last = (string) end($rows)->subdomain;
            self::addServices($links, $rows);
            yield (function () use ($rows) {
                foreach ($rows as $row) yield $row;
            })();
            if (count($rows) < $limit) break;
        }
    }

    /*
     * The Raw List's names (see raw.php), by subdomain, a batch at a time, as a generator of batches: each row's full
     * name (ks_name) and id (ks_id), read by keyset as exportChunks() reads its rows. $from_sql is the list's fromSql()
     * and filters (the Raw List's saved query), $params their bound values, and $keys_per_chunk the batch size
     * (EXPORT_CHUNK by default). $sizes only matches ListQuery's, since only the names are read. It never starts or ends
     * a transaction: raw.php runs it inside beginSnapshot() and endSnapshot().
     */
    public function exportKeyBatches($from_sql, array $params, $keys_per_chunk = null, $sizes = true)
    {
        $limit = max(1, (int) ($keys_per_chunk ?? self::EXPORT_CHUNK));
        $last = null;
        while (true) {
            $stmt = $this->pdo->prepare("SELECT s.subdomain AS ks_name, s.id AS ks_id" . $from_sql
                . ($last !== null ? " AND s.subdomain > :ks_subdomain" : '') . " ORDER BY s.subdomain LIMIT " . $limit);
            $stmt->execute($params + ($last !== null ? array('ks_subdomain' => $last) : array()));
            $keys = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$keys) return;
            $last = (string) end($keys)['ks_name'];
            yield $keys;
            if (count($keys) < $limit) return;
        }
    }

    // Adds each row's hosting services (array of id and name) as ->services
    public static function addServices(SubdomainHostingLinks $links, array $rows)
    {
        $services = $links->forDomains(array_map(function ($row) {
            return (int) $row->id;
        }, $rows));
        foreach ($rows as $row) $row->services = $services[(int) $row->id] ?? array();
        return $rows;
    }

    // Whether there are any subdomains at all
    public function hasEntries()
    {
        return $this->pdo->query("SELECT id FROM subdomains LIMIT 1")->fetchColumn() !== false;
    }

    // The Domain filter's choices: the domains that have subdomains, id => name, by name
    public function parentChoices()
    {
        $stmt = $this->pdo->query("SELECT DISTINCT d.id, d.domain FROM subdomains AS s JOIN domains AS d ON d.id = s.domain_id ORDER BY d.domain, d.id");
        $choices = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $choices[(int) $row[0]] = (string) $row[1];
        $stmt->closeCursor();
        return $choices;
    }

    // The IP Address filter's choices: the IP addresses subdomains use, id => label, by name
    public function ipChoices()
    {
        $stmt = $this->pdo->query("SELECT DISTINCT ip.id, ip.name, ip.ip FROM subdomains AS s JOIN ip_addresses AS ip ON ip.id = s.ip_id ORDER BY ip.name, ip.id");
        $choices = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $choices[(int) $row[0]] = (string) $row[1] . ' (' . (string) $row[2] . ')';
        $stmt->closeCursor();
        return $choices;
    }

    // The Hosting Service filter's choices: the services subdomains use, id => name, by name
    public function serviceChoices()
    {
        $stmt = $this->pdo->query("SELECT DISTINCT hs.id, hs.name FROM subdomain_hosting_services AS shs JOIN hosting_services AS hs ON hs.id = shs.service_id ORDER BY hs.name, hs.id");
        $choices = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $choices[(int) $row[0]] = (string) $row[1];
        $stmt->closeCursor();
        return $choices;
    }

    // The Category and Owner filters' choices: the parents' categories (or owners) of subdomains, id => name, by name
    public function parentAssetChoices($kind)
    {
        $table = $kind === 'owner' ? 'owners' : 'categories';
        $column = $kind === 'owner' ? 'owner_id' : 'cat_id';
        $stmt = $this->pdo->query("SELECT DISTINCT a.id, a.name FROM subdomains AS s JOIN domains AS d ON d.id = s.domain_id JOIN " . $table . " AS a ON a.id = d." . $column . " ORDER BY a.name, a.id");
        $choices = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $choices[(int) $row[0]] = (string) $row[1];
        $stmt->closeCursor();
        return $choices;
    }

} //@formatter:on
