<?php
/**
 * /classes/DomainMOD/AssetSearch.php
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
 * The Search Results page (search/index.php), which the sidebar's search box opens: one section each for domains,
 * subdomains, hosting services, and SSL certificates, in the menu's order. Each section matches exactly what its own
 * list's Keyword Search matches, through the list class's own filters (DomainList, SubdomainList, HostingList, and
 * SslList), so a section's count is the count its "See all" link opens, and its rows are read with the list's own
 * SELECT and FROM. Nothing new is searched, and nothing is written.
 *
 * Each section shows up to PER_TYPE rows, ranked exact matches first, then names that start with the term, then the
 * rest, each group by name and then id. Its query asks for one more row than it shows, and only a section with more
 * than PER_TYPE matches runs the list's own count.
 *
 * Each section's table has its list's own columns and cells (DomainListColumns, SubdomainListColumns,
 * HostingListColumns, and SslListColumns), as the user's Display Settings and custom fields choose them for that list,
 * so a search result reads exactly as its row in the list does.
 */
class AssetSearch
{
    // The most rows each section shows
    const PER_TYPE = 10;

    // The sections, in the menu's order
    const TYPES = array('domains', 'subdomains', 'hosting', 'ssl');

    // The scopes: live items only (each list's default), or every status
    const SCOPE_LIVE = 'live';
    const SCOPE_ALL = 'all';

    // The custom field tables of the sections that have custom fields
    const FIELD_TABLES = array('domains' => 'domain_fields', 'hosting' => 'hosting_service_fields', 'ssl' => 'ssl_cert_fields');

    protected $pdo;
    protected $user_id;
    protected $settings;

    // $settings is the session's copy for the lists' columns (see sessionSettings()), so the session can be let go of
    public function __construct(\PDO $pdo, $user_id, array $settings = array())
    {
        $this->pdo = $pdo;
        $this->user_id = (int) $user_id;
        $this->settings = $settings;
    }

    // The session values every section's columns read (each list's ListColumns::sessionCopy())
    public static function sessionSettings(array $session)
    {
        return array_merge(DomainListColumns::sessionCopy($session), SubdomainListColumns::sessionCopy($session),
            HostingListColumns::sessionCopy($session), SslListColumns::sessionCopy($session));
    }

    /*
     * The term from the request (?q=), as array('term' => the trimmed term, 'problem' => '', 'empty', or 'long'). A
     * value that isn't a string, or isn't valid UTF-8, counts as empty: Sanitize::text() turns invalid UTF-8 into an
     * empty string, and the Domains, Hosting, and SSL Certificates lists would then match everything. It's trimmed with
     * trim(), as SubdomainList::normalizeState() trims its keyword, and is long when it's over the lists' keyword limit
     * (ListQuery::MAX_SEARCH_LENGTH).
     */
    public static function normalizeTerm($value)
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) return array('term' => '', 'problem' => 'empty');

        $term = trim($value);
        if ($term === '') return array('term' => '', 'problem' => 'empty');
        if (mb_strlen($term, 'UTF-8') > ListQuery::MAX_SEARCH_LENGTH) return array('term' => $term, 'problem' => 'long');

        return array('term' => $term, 'problem' => '');
    }

    // The scope from the request (?status=): all for 'all', and live for anything else
    public static function normalizeScope($value)
    {
        return $value === self::SCOPE_ALL ? self::SCOPE_ALL : self::SCOPE_LIVE;
    }

    /*
     * The sections a search shows: every type whose own list page would show it (the Subdomains and Hosting lists only
     * once the database has their tables, as those pages check)
     */
    public function types()
    {
        $types = array();
        foreach (self::TYPES as $type) {
            if ($type === 'subdomains' && !Subdomains::isAvailable($this->pdo)) continue;
            if ($type === 'hosting' && !Hosting::isAvailable($this->pdo)) continue;
            $types[] = $type;
        }
        return $types;
    }

    /*
     * Every section of a search for a checked term (see normalizeTerm()) in a scope, by type, each as section() gives
     * it, with its 'table' (see table()). Each list's custom fields are read here too. It only reads, so the page runs
     * it inside one read-only snapshot (ListQuery::readInSnapshot()), where a section's rows, count, and custom fields
     * agree.
     */
    public function search($term, $scope)
    {
        $sections = array();
        foreach ($this->types() as $type) {
            $fields = isset(self::FIELD_TABLES[$type]) ? CustomField::readFilterFields($this->pdo, self::FIELD_TABLES[$type]) : array();
            $section = $this->section($type, $term, $scope, $fields);
            $section['table'] = $this->table($type, $section['rows'], $fields);
            $sections[$type] = $section;
        }
        return $sections;
    }

    /*
     * One section of a search (see search()), as array('rows' => up to PER_TYPE rows, 'count' => how many match, 'url'
     * => its "See all" address). $fields are its list's custom fields, which its rows then carry.
     */
    public function section($type, $term, $scope, array $fields = array())
    {
        $query = $this->query($type, $term, $scope, $fields);
        $list = $query['list'];

        $stmt = $this->pdo->prepare($list->selectSql() . $list->fromSql() . $query['filter_sql'] . $query['order_sql']
            . " LIMIT " . (self::PER_TYPE + 1));
        $stmt->execute($query['params']);
        $rows = $stmt->fetchAll(\PDO::FETCH_OBJ);
        $stmt->closeCursor();

        $count = count($rows) > self::PER_TYPE ? $list->count($query['filter_sql'], $query['params']) : count($rows);

        return array('rows' => array_slice($rows, 0, self::PER_TYPE), 'count' => $count,
            'url' => self::seeAllUrl($type, $term, $scope));
    }

    /*
     * A section's query: its list (a ListQuery with the custom fields $fields, and for domains, the Health column's
     * values while the Domains list shows it), the list's own filters for the term and scope as
     * SQL ('filter_sql') with their bound values ('params'), and the ranking ORDER BY ('order_sql'). The term goes to
     * each list in the form its page gives it: HTML-encoded by Sanitize::text() for the Domains, Hosting, and SSL
     * Certificates lists, and as typed for the Subdomains list, which reads it through its own normalizeState(). Every
     * other filter is its default, and there's no date range, as the "See all" address has no other filter.
     */
    public function query($type, $term, $scope, array $fields = array())
    {
        $term = (string) $term;
        $is_active = $scope === self::SCOPE_ALL ? 'ALL' : 'LIVE';
        $encoded = (new Sanitize())->text($term);
        $request = array('is_active' => $is_active);

        switch ($type) {

            case 'domains':
                $list = new DomainList($this->pdo, $this->user_id, $fields);
                $list->withHealth(($this->settings['s_display_domain_health'] ?? '') == '1');
                $filter_sql = DomainList::filterSql($list->filterParts(DomainList::normalizeState($request), $encoded, '', ''));
                return array('list' => $list, 'filter_sql' => $filter_sql, 'params' => array(),
                    'order_sql' => $this->orderSql(array('d.domain'), $this->domainValues($term), array('d.domain', 'd.id')));

            case 'subdomains':
                $list = new SubdomainList($this->pdo, $this->user_id);
                $state = SubdomainList::normalizeState(array('search_for' => $term, 'is_active' => $is_active));
                $filter = $list->filterParts($state);
                return array('list' => $list, 'filter_sql' => $filter['sql'], 'params' => $filter['params'],
                    'order_sql' => $this->orderSql(array('s.subdomain'), $this->domainValues($state['search_for']),
                        array('s.subdomain', 's.id')));

            case 'hosting':
                $list = new HostingList($this->pdo, $this->user_id, $fields);
                $filter_sql = HostingList::filterSql($list->filterParts(HostingList::normalizeState($request), $encoded, '', ''));
                return array('list' => $list, 'filter_sql' => $filter_sql, 'params' => array(),
                    'order_sql' => $this->orderSql(array('hs.name', 'hs.hostname'), array($encoded), array('hs.name', 'hs.id')));

            case 'ssl':
                $list = new SslList($this->pdo, $this->user_id, $fields);
                $filter_sql = SslList::filterSql($list->filterParts(SslList::normalizeState($request), $encoded, '', ''));
                return array('list' => $list, 'filter_sql' => $filter_sql, 'params' => array(),
                    'order_sql' => $this->orderSql(array('sslc.name'), array($encoded), array('sslc.name', 'sslc.id')));

        }

        throw new \InvalidArgumentException('Unknown search type: ' . $type);
    }

    /*
     * The values a domain or subdomain name is ranked against, as its keyword condition matches it: the term in
     * lowercase, and its stored (IDN) form when that's different (see DomainList::keywordCondition()). The Domains list
     * decodes its HTML-encoded keyword first, so it's given the term as typed here too.
     */
    protected function domainValues($term)
    {
        $lower = mb_strtolower($term, 'UTF-8');
        $values = array($lower);
        $idn = Domain::normalize($term);
        if ($idn !== '' && $idn !== $lower) $values[] = $idn;
        return $values;
    }

    /*
     * The ranking ORDER BY: rows whose own name (any of $columns) equals any of $values first, then those where one
     * starts with one of them, then the rest, each group in the order of $order (the name, then the id, ascending). The
     * values are quoted by PDO, never bound, so they can't clash with a list's own bound names (such as the Subdomains
     * filter's :f_kw_sub), and the starts-with test escapes \, %, and _, so they match themselves. Each comparison uses
     * the column's own collation, as the keyword conditions do.
     */
    public function orderSql(array $columns, array $values, array $order)
    {
        $equals = array();
        $starts = array();
        foreach ($columns as $column) {
            foreach ($values as $value) {
                $equals[] = $column . " = " . $this->pdo->quote($value);
                $starts[] = $column . " LIKE " . $this->pdo->quote(addcslashes($value, '\\%_') . '%') . " ESCAPE '\\\\'";
            }
        }

        $terms = array("CASE WHEN " . implode(' OR ', $equals) . " THEN 0 WHEN " . implode(' OR ', $starts)
            . " THEN 1 ELSE 2 END ASC");
        foreach ($order as $column) {
            $terms[] = $column . " ASC";
        }

        return " ORDER BY " . implode(', ', $terms);
    }

    /*
     * A section's "See all" address: its list, under WEB_ROOT, with the term as its keyword (search_for) and, for every
     * status, is_active=ALL, and no other filter, so the list's other filters are their defaults and its date range is
     * cleared, as the sidebar's search box used to do for the Domains list
     */
    public static function seeAllUrl($type, $term, $scope)
    {
        $pages = array('domains' => '/domains/index.php', 'subdomains' => '/subdomains/', 'hosting' => '/hosting/index.php',
            'ssl' => '/ssl/index.php');
        $query = array('search_for' => (string) $term);
        if ($scope === self::SCOPE_ALL) $query['is_active'] = 'ALL';
        return WEB_ROOT . $pages[$type] . '?' . http_build_query($query, '', '&');
    }

    // The Search Results page's own address for a term and scope, for its status switch and the empty message's link
    public static function pageUrl($term, $scope)
    {
        $query = array('q' => (string) $term);
        if ($scope === self::SCOPE_ALL) $query['status'] = self::SCOPE_ALL;
        return WEB_ROOT . '/search/?' . http_build_query($query, '', '&');
    }

    // The line under the page's heading, naming the term (isolated left to right, see Layout::ltr())
    public static function matchesLine($term, Layout $layout)
    {
        // TRANSLATORS: The line under the Search Results heading. %s is the text the user searched for.
        return sprintf(htmlspecialchars(_('Matches for %s'), ENT_QUOTES, 'UTF-8'), $layout->ltr($term));
    }

    /*
     * The status switch: Live and All Statuses, as real links styled as a small button group, with aria-current on the
     * chosen one, so it works without JavaScript
     */
    public static function scopeSwitch($term, $scope)
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $html = '<div class="btn-group" role="group" aria-label="' . $esc(_('Status')) . '">';
        foreach (array(self::SCOPE_LIVE => _('Live'), self::SCOPE_ALL => _('All Statuses')) as $choice => $label) {
            $chosen = $choice === $scope;
            $html .= '<a href="' . $esc(self::pageUrl($term, $choice)) . '" class="btn btn-sm '
                . ($chosen ? 'btn-danger' : 'btn-outline-secondary') . '"' . ($chosen ? ' aria-current="true"' : '') . '>'
                . $esc($label) . '</a>';
        }
        return $html . '</div>';
    }

    // The line when nothing live matches, with a link that searches every status
    public static function nothingLiveLine($term, Layout $layout)
    {
        // TRANSLATORS: Shown when no live item matches a search, before a link that searches every status. %s is the text the user searched for.
        return sprintf(htmlspecialchars(_('Nothing live matches %s.'), ENT_QUOTES, 'UTF-8'), $layout->ltr($term))
            . ' <a href="' . htmlspecialchars(self::pageUrl($term, self::SCOPE_ALL), ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars(_('Search all statuses'), ENT_QUOTES, 'UTF-8') . '</a>';
    }

    // A section's heading, the menu's own name for the type
    public static function title($type)
    {
        $titles = array('domains' => _('Domains'), 'subdomains' => _('Subdomains'), 'hosting' => _('Hosting'),
            'ssl' => _('SSL Certificates'));
        return $titles[$type];
    }

    // A section's line when nothing matches
    public static function noMatches($type)
    {
        $lines = array('domains' => _('No domains match.'), 'subdomains' => _('No subdomains match.'),
            'hosting' => _('No hosting services match.'), 'ssl' => _('No SSL certificates match.'));
        return $lines[$type];
    }

    // A section's "See all" link text for its count, each type a whole phrase, so translators never fit a name into one
    public static function seeAllText($type, $count)
    {
        $number = number_format($count);
        switch ($type) {
            // TRANSLATORS: A link to the Domains list. %s is how many domains match the search (more than 10).
            case 'domains': return sprintf(ngettext('See all %s matching domain', 'See all %s matching domains', $count), $number);
            // TRANSLATORS: A link to the Subdomains list. %s is how many subdomains match the search (more than 10).
            case 'subdomains': return sprintf(ngettext('See all %s matching subdomain', 'See all %s matching subdomains', $count), $number);
            // TRANSLATORS: A link to the Hosting Services list. %s is how many hosting services match the search (more than 10).
            case 'hosting': return sprintf(ngettext('See all %s matching hosting service', 'See all %s matching hosting services', $count), $number);
            // TRANSLATORS: A link to the SSL Certificates list. %s is how many SSL certificates match the search (more than 10).
            default: return sprintf(ngettext('See all %s matching SSL certificate', 'See all %s matching SSL certificates', $count), $number);
        }
    }

    // A section's list columns, as its list builds them from the user's Display Settings and its custom fields
    public function listColumns($type, array $fields)
    {
        switch ($type) {
            case 'domains': return new DomainListColumns($this->settings, $fields);
            case 'subdomains': return new SubdomainListColumns($this->settings);
            case 'hosting': return new HostingListColumns($this->settings, $fields);
            case 'ssl': return new SslListColumns($this->settings, $fields, Subdomains::isAvailable($this->pdo));
        }

        throw new \InvalidArgumentException('Unknown search type: ' . $type);
    }

    /*
     * A section's table, as its list shows it: array('headers' => the heading cells, 'classes' => each column's class,
     * 'cells' => each row's cells as HTML). The "today" past which an expiry is marked is the list's own: the user's
     * date for domains and SSL certificates, and the hosting date for hosting services (see each list-data.php), and
     * domains and subdomains get their hosting services first, as their lists' rows do. A cell's links that are
     * relative to its list's folder (such as edit.php?did=3) are made to point there (see listLinks()).
     */
    public function table($type, array $rows, array $fields)
    {
        $columns = $this->listColumns($type, $fields);
        if ($type === 'domains') {
            $rows = (new DomainList($this->pdo, $this->user_id, $fields))->attachServices($rows);
        } elseif ($type === 'subdomains') {
            $rows = SubdomainList::addServices(new SubdomainHostingLinks($this->pdo), $rows);
        }
        if ($type === 'hosting') {
            $today = Hosting::hostingDate($this->pdo);
        } elseif ($type === 'subdomains') {
            $today = '';
        } else {
            $today = (new Time())->userToday();
        }

        $cells = array();
        foreach ($rows as $row) {
            $cells[] = array_map(function ($cell) use ($type) {
                return self::listLinks($type, $cell);
            }, $columns->cells($row, $today));
        }

        return array('headers' => $columns->headerCells(), 'classes' => array_map(array($columns, 'columnClass'), $columns->columns()),
            'cells' => $cells);
    }

    /*
     * A list cell's HTML with its links that are relative to the list's own folder (such as edit.php?did=3, or the
     * Health and Live DNS links, or a URL custom field's address with no scheme) pointing into that folder under
     * WEB_ROOT, since the Search Results page is in another folder. Links that start with ../ (the assets and other
     * lists, from a sibling folder, as this page is), /, \, #, or a scheme are left as they are, checked as a browser
     * reads the address: with its character references decoded, tabs, line breaks, and other control characters
     * ignored, and spaces at either end trimmed (see Layout::customFieldLink()).
     */
    public static function listLinks($type, $html)
    {
        $folders = array('domains' => 'domains', 'subdomains' => 'subdomains', 'hosting' => 'hosting', 'ssl' => 'ssl');
        $base = htmlspecialchars(WEB_ROOT . '/' . $folders[$type] . '/', ENT_QUOTES, 'UTF-8');
        // A callback, so the base is added as it is, even with a $ or \ in WEB_ROOT
        return preg_replace_callback('~(<a\s[^>]*?\bhref=(["\']))(.*?)\2~is', function ($match) use ($base) {
            $address = trim(preg_replace('/[\x00-\x1f\x7f]+/', '', html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8')), ' ');
            if (preg_match('~^(\.\./|[/\\\\#]|[a-z][a-z0-9+.-]*:)~i', $address)) return $match[0];
            return $match[1] . $base . $match[3] . $match[2];
        }, (string) $html);
    }

} //@formatter:on
