<?php
/**
 * /tests/Unit/AssetSearchTest.php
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
namespace DomainMOD\Tests\Unit;

use DomainMOD\AssetSearch;
use DomainMOD\Database;
use DomainMOD\DomainListColumns;
use DomainMOD\DomainList;
use DomainMOD\Hosting;
use DomainMOD\HostingList;
use DomainMOD\HostingListColumns;
use DomainMOD\Layout;
use DomainMOD\ListQuery;
use DomainMOD\Sanitize;
use DomainMOD\SslList;
use DomainMOD\SslListColumns;
use DomainMOD\SubdomainList;
use DomainMOD\SubdomainListColumns;
use DomainMOD\Subdomains;
use DomainMOD\Time;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\QuotingPdo;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The Search Results page's search (DomainMOD\AssetSearch, search/index.php): the term and scope rules, each section's
 * filter against its own list's, the ranking, the "See all" addresses, the 11-row rule, each section's list columns,
 * and the page's HTML for terms that need escaping
 */
#[RunTestsInSeparateProcesses]
class AssetSearchTest extends TestCase
{
    // Terms with characters an address, SQL, or HTML treats specially
    const TERMS = array('shop', 'Shop.Example.COM', 'a&b', 'x#y+z', "it's \"quoted\"", 'münchen', 'xn--mnchen-3ya.de',
        '50%_off\\', '<b>&amp;');

    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
        Subdomains::forgetAvailability();
    }

    // Marks subdomains as there (or not) on a connection, as Subdomains::isAvailable() would find them
    private static function subdomainsAvailable(\PDO $pdo, $available)
    {
        (new \ReflectionProperty(Subdomains::class, 'available'))->setValue(null, array(spl_object_id($pdo) => $available));
    }

    // The same for Hosting
    private static function hostingAvailable(\PDO $pdo, $available)
    {
        (new \ReflectionProperty(Hosting::class, 'available'))->setValue(null, array(spl_object_id($pdo) => $available));
    }

    // A "See all" address's query, as its list page reads it from $_GET
    private static function linkQuery($url)
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $get);
        return $get;
    }

    public function testTheTermIsTrimmedAndChecked()
    {
        $this->assertSame(array('term' => 'shop', 'problem' => ''), AssetSearch::normalizeTerm("  shop\t\n"));
        $this->assertSame(array('term' => 'a b', 'problem' => ''), AssetSearch::normalizeTerm(' a b '));
        foreach (array('', '   ', "\t", "\n", "\r\n", null, array('x'), 5, "\xC3\x28", "shop\xFF") as $value) {
            $this->assertSame(array('term' => '', 'problem' => 'empty'), AssetSearch::normalizeTerm($value), var_export($value, true));
        }

        $longest = str_repeat('é', ListQuery::MAX_SEARCH_LENGTH);
        $this->assertSame(array('term' => $longest, 'problem' => ''), AssetSearch::normalizeTerm(' ' . $longest . ' '));
        $this->assertSame(array('term' => $longest . 'é', 'problem' => 'long'), AssetSearch::normalizeTerm($longest . 'é'));
    }

    public function testTheScopeIsAllOnlyForAll()
    {
        $this->assertSame('all', AssetSearch::normalizeScope('all'));
        foreach (array(null, '', 'live', 'ALL', 'All', array('all'), 1) as $value) {
            $this->assertSame('live', AssetSearch::normalizeScope($value), var_export($value, true));
        }
    }

    /*
     * Each section's filter is exactly its list's own, for the keyword and status its "See all" address gives that
     * list, read the way the list reads them (Sanitize::text() for the Domains, Hosting, and SSL Certificates lists, and
     * SubdomainList::normalizeState() for the Subdomains list), so the section and the list can't count different rows
     */
    public function testEachSectionFiltersExactlyAsItsList()
    {
        $pdo = new QuotingPdo();
        $search = new AssetSearch($pdo, 7);
        $sanitize = new Sanitize();

        foreach (array(true, false) as $subdomains) {
            self::subdomainsAvailable($pdo, $subdomains);
            foreach (self::TERMS as $term) {
                foreach (array('live', 'all') as $scope) {
                    $label = $term . ' / ' . $scope . ($subdomains ? ' / subdomains' : '');

                    $get = self::linkQuery(AssetSearch::seeAllUrl('domains', $term, $scope));
                    $list = new DomainList($pdo, 7, array());
                    $expected = DomainList::filterSql($list->filterParts(DomainList::normalizeState($get), $sanitize->text($get['search_for']), '', ''));
                    $query = $search->query('domains', $term, $scope);
                    $this->assertSame($expected, $query['filter_sql'], $label);
                    $this->assertSame(array(), $query['params']);

                    $get = self::linkQuery(AssetSearch::seeAllUrl('subdomains', $term, $scope));
                    $expected = (new SubdomainList($pdo, 7))->filterParts(SubdomainList::normalizeState($get));
                    $query = $search->query('subdomains', $term, $scope);
                    $this->assertSame($expected['sql'], $query['filter_sql'], $label);
                    $this->assertSame($expected['params'], $query['params'], $label);

                    $get = self::linkQuery(AssetSearch::seeAllUrl('hosting', $term, $scope));
                    $list = new HostingList($pdo, 7, array());
                    $expected = HostingList::filterSql($list->filterParts(HostingList::normalizeState($get), $sanitize->text($get['search_for']), '', ''));
                    $this->assertSame($expected, $search->query('hosting', $term, $scope)['filter_sql'], $label);

                    $get = self::linkQuery(AssetSearch::seeAllUrl('ssl', $term, $scope));
                    $list = new SslList($pdo, 7, array());
                    $expected = SslList::filterSql($list->filterParts(SslList::normalizeState($get), $sanitize->text($get['search_for']), '', ''));
                    $query = $search->query('ssl', $term, $scope);
                    $this->assertSame($expected, $query['filter_sql'], $label);
                    // With subdomains there, the keyword also matches the certificate's subdomain
                    $this->assertSame($subdomains, strpos($query['filter_sql'], 'ksd.subdomain') !== false, $label);
                }
            }
        }

        // The status: live is each list's default, and all is every status
        $this->assertStringContainsString("d.active IN ('1', '2', '3', '4', '5', '6', '7', '8', '9')", $search->query('domains', 'x', 'live')['filter_sql']);
        $this->assertStringContainsString("d.active IN ('0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10')", $search->query('domains', 'x', 'all')['filter_sql']);
        $this->assertStringContainsString("s.active = '1'", $search->query('subdomains', 'x', 'live')['filter_sql']);
        $this->assertStringNotContainsString('s.active', $search->query('subdomains', 'x', 'all')['filter_sql']);
        $this->assertStringContainsString("hs.active IN ('0',", $search->query('hosting', 'x', 'all')['filter_sql']);
        $this->assertStringContainsString("sslc.active IN ('1',", $search->query('ssl', 'x', 'live')['filter_sql']);
    }

    // The "See all" addresses: each list under WEB_ROOT, the keyword, and is_active=ALL for every status, and nothing else
    public function testTheSeeAllAddresses()
    {
        $this->assertSame('/dm/domains/index.php?search_for=shop', AssetSearch::seeAllUrl('domains', 'shop', 'live'));
        $this->assertSame('/dm/subdomains/?search_for=shop&is_active=ALL', AssetSearch::seeAllUrl('subdomains', 'shop', 'all'));
        $this->assertSame('/dm/hosting/index.php?search_for=a%26b+c', AssetSearch::seeAllUrl('hosting', 'a&b c', 'live'));
        // A plain & joins the values, whatever PHP's arg_separator.output says (the page escapes the address once)
        $separator = ini_set('arg_separator.output', '&amp;');
        try {
            $this->assertSame('/dm/ssl/index.php?search_for=x&is_active=ALL', AssetSearch::seeAllUrl('ssl', 'x', 'all'));
            $this->assertSame('/dm/search/?q=x&status=all', AssetSearch::pageUrl('x', 'all'));
        } finally {
            ini_set('arg_separator.output', (string) $separator);
        }
        $this->assertSame('/dm/ssl/index.php?search_for=%23%2B%22%27&is_active=ALL', AssetSearch::seeAllUrl('ssl', '#+"\'', 'all'));

        foreach (AssetSearch::TYPES as $type) {
            foreach (self::TERMS as $term) {
                $get = self::linkQuery(AssetSearch::seeAllUrl($type, $term, 'all'));
                $this->assertSame(array('search_for' => $term, 'is_active' => 'ALL'), $get, $type . ' ' . $term);
                $get = self::linkQuery(AssetSearch::seeAllUrl($type, $term, 'live'));
                $this->assertSame(array('search_for' => $term), $get, $type . ' ' . $term);
            }
        }

        // Each list reads back the status the section used
        $this->assertSame('ALL', DomainList::normalizeState(self::linkQuery(AssetSearch::seeAllUrl('domains', 'x', 'all')))['is_active']);
        $this->assertSame('LIVE', DomainList::normalizeState(self::linkQuery(AssetSearch::seeAllUrl('domains', 'x', 'live')))['is_active']);
        $this->assertSame('ALL', SubdomainList::normalizeState(self::linkQuery(AssetSearch::seeAllUrl('subdomains', 'x', 'all')))['is_active']);
        $this->assertSame('LIVE', SubdomainList::normalizeState(self::linkQuery(AssetSearch::seeAllUrl('subdomains', 'x', 'live')))['is_active']);
        $this->assertSame('ALL', HostingList::normalizeState(self::linkQuery(AssetSearch::seeAllUrl('hosting', 'x', 'all')))['is_active']);
        $this->assertSame('ALL', SslList::normalizeState(self::linkQuery(AssetSearch::seeAllUrl('ssl', 'x', 'all')))['is_active']);

        // The page's own address, for the status switch
        $this->assertSame('/dm/search/?q=a%26b', AssetSearch::pageUrl('a&b', 'live'));
        $this->assertSame('/dm/search/?q=a%26b&status=all', AssetSearch::pageUrl('a&b', 'all'));
    }

    // The ranking: exact, then starts with, then the rest, by name and id, on each section's own name column(s), with
    // the term in the form its keyword condition compares
    public function testTheRanking()
    {
        $search = new AssetSearch(new QuotingPdo(), 1);

        $this->assertSame(" ORDER BY CASE WHEN d.domain = 'shop.com' THEN 0 WHEN d.domain LIKE 'shop.com%' ESCAPE '\\\\' THEN 1 ELSE 2 END ASC, d.domain ASC, d.id ASC",
            $search->query('domains', 'Shop.COM', 'live')['order_sql']);
        // A punycode term also ranks the stored Unicode form
        $this->assertSame(" ORDER BY CASE WHEN d.domain = 'xn--mnchen-3ya.de' OR d.domain = 'münchen.de' THEN 0 WHEN d.domain LIKE 'xn--mnchen-3ya.de%' ESCAPE '\\\\' OR d.domain LIKE 'münchen.de%' ESCAPE '\\\\' THEN 1 ELSE 2 END ASC, d.domain ASC, d.id ASC",
            $search->query('domains', 'xn--mnchen-3ya.de', 'live')['order_sql']);
        $this->assertSame(" ORDER BY CASE WHEN s.subdomain = 'www.xn--mnchen-3ya.de' OR s.subdomain = 'www.münchen.de' THEN 0 WHEN s.subdomain LIKE 'www.xn--mnchen-3ya.de%' ESCAPE '\\\\' OR s.subdomain LIKE 'www.münchen.de%' ESCAPE '\\\\' THEN 1 ELSE 2 END ASC, s.subdomain ASC, s.id ASC",
            $search->query('subdomains', 'WWW.xn--mnchen-3ya.de', 'live')['order_sql']);
        // Hosting ranks its name and hostname, and hosting and certificate names are compared HTML-encoded, as stored
        $this->assertSame(" ORDER BY CASE WHEN hs.name = 'A&amp;B' OR hs.hostname = 'A&amp;B' THEN 0 WHEN hs.name LIKE 'A&amp;B%' ESCAPE '\\\\' OR hs.hostname LIKE 'A&amp;B%' ESCAPE '\\\\' THEN 1 ELSE 2 END ASC, hs.name ASC, hs.id ASC",
            $search->query('hosting', 'A&B', 'all')['order_sql']);
        $this->assertSame(" ORDER BY CASE WHEN sslc.name = 'Café &quot;1&quot;' THEN 0 WHEN sslc.name LIKE 'Café &quot;1&quot;%' ESCAPE '\\\\' THEN 1 ELSE 2 END ASC, sslc.name ASC, sslc.id ASC",
            $search->query('ssl', 'Café "1"', 'live')['order_sql']);
        // \, %, and _ match themselves in the starts-with test, and quotes are quoted
        $this->assertSame(" ORDER BY CASE WHEN sslc.name = '50%_\\\\&#039;' THEN 0 WHEN sslc.name LIKE '50\\\\%\\\\_\\\\\\\\&#039;%' ESCAPE '\\\\' THEN 1 ELSE 2 END ASC, sslc.name ASC, sslc.id ASC",
            $search->query('ssl', "50%_\\'", 'live')['order_sql']);
        // Ranking values are never placeholders, so they can't clash with the Subdomains filter's bound names
        foreach (AssetSearch::TYPES as $type) {
            $this->assertDoesNotMatchRegularExpression('/:\w/', $search->query($type, 'shop', 'live')['order_sql'], $type);
        }
    }

    // A section asks for 11 rows: up to 10 is the count with no COUNT(*), and 11 runs the list's own count
    public function testElevenRowsRunTheCount()
    {
        foreach (array(0 => false, 1 => false, 10 => false, 11 => true) as $found => $counted) {
            $rows = array();
            for ($n = 1; $n <= $found; $n++) $rows[] = array('id' => $n, 'name' => 'Cert ' . $n);
            $pdo = new RecordingPdo(array('LIMIT 11' => array($rows), 'SELECT count(*)' => array(array(array('count' => 42)))));
            self::subdomainsAvailable($pdo, false);

            $section = (new AssetSearch($pdo, 1))->section('ssl', 'cert', 'live');

            $this->assertCount(min($found, 10), $section['rows']);
            $this->assertSame($counted ? 42 : $found, $section['count']);
            $this->assertSame('/dm/ssl/index.php?search_for=cert', $section['url']);
            $count_queries = array_filter($pdo->log, function ($entry) {
                return strpos($entry['sql'], 'SELECT count(*)') !== false;
            });
            $this->assertCount($counted ? 1 : 0, $count_queries, (string) $found);
            if ($counted) {
                // The count runs on exactly the same filter as the rows, status included
                $where = function ($sql) {
                    preg_match('/\sWHERE\s(.*?)(\sORDER BY\s.*)?$/s', $sql, $match);
                    return trim($match[1]);
                };
                $row_queries = array_filter($pdo->log, function ($entry) {
                    return strpos($entry['sql'], 'LIMIT 11') !== false;
                });
                $row_where = $where(preg_replace('/\sLIMIT 11\s*$/', '', reset($row_queries)['sql']));
                $this->assertStringContainsString("sslc.name LIKE '%cert%'", $row_where);
                $this->assertStringContainsString('sslc.active', $row_where);
                $this->assertSame($row_where, $where(reset($count_queries)['sql']));
            }
        }
    }

    // The Subdomains count, which has bound values, gets the same values as its rows
    public function testTheSubdomainCountGetsTheRowsValues()
    {
        $rows = array();
        for ($n = 1; $n <= 11; $n++) $rows[] = array('id' => $n, 'subdomain' => 'www' . $n . '.shop.com');
        $pdo = new RecordingPdo(array('LIMIT 11' => array($rows), 'SELECT count(*)' => array(array(array('count' => 42)))));
        self::subdomainsAvailable($pdo, true);

        $section = (new AssetSearch($pdo, 1))->section('subdomains', 'shop', 'live');

        $this->assertSame(42, $section['count']);
        $row_query = $count_query = null;
        foreach ($pdo->log as $entry) {
            if (strpos($entry['sql'], 'LIMIT 11') !== false) $row_query = $entry;
            if (strpos($entry['sql'], 'SELECT count(*)') !== false) $count_query = $entry;
        }
        $this->assertNotEmpty($row_query['params']);
        $this->assertSame($row_query['params'], $count_query['params']);
        Subdomains::forgetAvailability();
    }

    // Subdomains and Hosting appear only when their own list pages would show them
    public function testOnlyAvailableTypesAreSearched()
    {
        $pdo = new RecordingPdo();
        foreach (array(array(false, false), array(true, false), array(false, true), array(true, true)) as $case) {
            self::subdomainsAvailable($pdo, $case[0]);
            self::hostingAvailable($pdo, $case[1]);
            $expected = array_values(array_filter(array('domains', $case[0] ? 'subdomains' : '', $case[1] ? 'hosting' : '', 'ssl')));
            $this->assertSame($expected, (new AssetSearch($pdo, 1))->types(), json_encode($case));
        }
        Hosting::forgetAvailability();
    }

    // Each "See all" link names its count and list, in one translatable phrase per type
    public function testTheSeeAllText()
    {
        $this->assertSame('See all 1,234 matching domains', AssetSearch::seeAllText('domains', 1234));
        $this->assertSame('See all 11 matching subdomains', AssetSearch::seeAllText('subdomains', 11));
        $this->assertSame('See all 12 matching hosting services', AssetSearch::seeAllText('hosting', 12));
        $this->assertSame('See all 13 matching SSL certificates', AssetSearch::seeAllText('ssl', 13));
        // A single match reads "See the 1 ...", and a small count keeps "See all"
        $this->assertSame('See the 1 matching domain', AssetSearch::seeAllText('domains', 1));
        $this->assertSame('See the 1 matching subdomain', AssetSearch::seeAllText('subdomains', 1));
        $this->assertSame('See the 1 matching hosting service', AssetSearch::seeAllText('hosting', 1));
        $this->assertSame('See the 1 matching SSL certificate', AssetSearch::seeAllText('ssl', 1));
        $this->assertSame('See all 2 matching domains', AssetSearch::seeAllText('domains', 2));
        $this->assertSame('No subdomains match.', AssetSearch::noMatches('subdomains'));
    }

    // The HTML for a fragment, parsed, as the body's child nodes
    private static function parse($html)
    {
        $document = new \DOMDocument();
        $document->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div id="t">' . $html . '</div></body></html>', LIBXML_NOERROR);
        return new \DOMXPath($document);
    }

    // The sidebar's search form from the header, run with a term
    private static function sidebarForm($term)
    {
        $header = file_get_contents(dirname(__DIR__, 2) . '/_includes/layout/header.inc.php');
        $start = strpos($header, '<form class="sidebar-search" role="search"');
        $end = strpos($header, '</form>', $start) + strlen('</form>');
        $file = tempnam(sys_get_temp_dir(), 'domainmod-sidebar-form-');
        file_put_contents($file, substr($header, $start, $end - $start));
        $web_root = '/dm';
        $sidebar_search_term = $term;
        ob_start();
        try {
            include $file;
        } finally {
            unlink($file);
        }
        return ob_get_clean();
    }

    // The page's sections from search/index.php, run with the given sections
    private static function sectionsHtml(array $sections)
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/search/index.php');
        $start = strpos($page, 'foreach ($sections as $type => $section) {');
        $end = strpos($page, '</section><?php', $start) + strlen('</section><?php');
        $file = tempnam(sys_get_temp_dir(), 'domainmod-search-sections-');
        file_put_contents($file, '<?php ' . substr($page, $start, $end - $start) . "\n}\n");
        ob_start();
        try {
            include $file;
        } finally {
            unlink($file);
        }
        return ob_get_clean();
    }

    // Every section with matches links to its list once, whatever its count, and an empty section has no link
    public function testEverySectionWithMatchesLinksToItsList()
    {
        $table = array('headers' => array('<th>Name</th>'), 'cells' => array(array('a.com')), 'classes' => array('domainmod-list-name'));
        // A section with more matches than it shows lists several rows, and still has one link
        $full_table = array_merge($table, array('cells' => array_fill(0, AssetSearch::PER_TYPE, array('a.com'))));
        $html = self::sectionsHtml(array(
            'domains' => array('rows' => array(1), 'count' => 1, 'url' => '/dm/domains/?search_for=a', 'table' => $table),
            'subdomains' => array('rows' => array(), 'count' => 0, 'url' => '/dm/subdomains/?search_for=a', 'table' => $table),
            'hosting' => array('rows' => array(1), 'count' => 2, 'url' => '/dm/hosting/?search_for=a', 'table' => $table),
            'ssl' => array('rows' => array_fill(0, AssetSearch::PER_TYPE, 1), 'count' => 25, 'url' => '/dm/ssl/?search_for=a', 'table' => $full_table)));
        $xpath = self::parse($html);
        $links = array();
        foreach ($xpath->query('//section') as $section) {
            $type = substr($section->getAttribute('aria-labelledby'), strlen('search-'), -strlen('-heading'));
            $links[$type] = array();
            foreach ($xpath->query('.//a', $section) as $link) $links[$type][] = array($link->textContent, $link->getAttribute('href'));
        }
        $this->assertSame(array('domains' => array(array('See the 1 matching domain', '/dm/domains/?search_for=a')),
            'subdomains' => array(),
            'hosting' => array(array('See all 2 matching hosting services', '/dm/hosting/?search_for=a')),
            'ssl' => array(array('See all 25 matching SSL certificates', '/dm/ssl/?search_for=a'))), $links);
        $this->assertSame('No subdomains match.', trim($xpath->query('//section[@aria-labelledby="search-subdomains-heading"]/p')->item(0)->textContent));
        $this->assertSame(AssetSearch::PER_TYPE, $xpath->query('//table[@id="search-main-ssl"]/tbody/tr')->length);
    }

    /*
     * The term on the page: rendered with quotes, angle brackets, ampersands, and literal entity text, it comes back
     * exactly as typed in the sidebar field's value, the Matches for line, the empty message, and the status links'
     * addresses, with no extra attributes or elements
     */
    public function testTheTermIsRenderedExactly()
    {
        $layout = new Layout();
        foreach (array('a "b" \'c\' <d> & e', '&amp; &lt;x&gt;', '<script>alert(1)</script>', 'مثال.com') as $term) {

            $xpath = self::parse(self::sidebarForm($term));
            $input = $xpath->query('//input[@name="q"]')->item(0);
            $this->assertSame($term, $input->getAttribute('value'), $term);
            $names = array();
            foreach ($input->attributes as $attribute) $names[] = $attribute->name;
            $this->assertSame(array('type', 'id', 'name', 'class', 'placeholder', 'autocomplete', 'aria-describedby', 'value'), $names, $term);
            $this->assertSame(0, $xpath->query('//script')->length, $term);

            foreach (array(AssetSearch::matchesLine($term, $layout), AssetSearch::nothingLiveLine($term, $layout)) as $html) {
                $xpath = self::parse($html);
                $this->assertSame(1, $xpath->query('//div[@id="t"]/bdi')->length, $term);
                $this->assertSame($term, $xpath->query('//div[@id="t"]/bdi')->item(0)->textContent, $term);
                $this->assertSame(0, $xpath->query('//div[@id="t"]/bdi/*')->length, $term);
                $this->assertSame(0, $xpath->query('//script')->length, $term);
            }
            $this->assertStringStartsWith('Matches for ', self::parse(AssetSearch::matchesLine($term, $layout))->query('//div[@id="t"]')->item(0)->textContent);

            // The empty message's link searches every status
            $xpath = self::parse(AssetSearch::nothingLiveLine($term, $layout));
            $this->assertSame(1, $xpath->query('//div[@id="t"]/a')->length);
            $link = $xpath->query('//div[@id="t"]/a')->item(0);
            $this->assertSame('Search all statuses', $link->textContent);
            $this->assertSame(array('q' => $term, 'status' => 'all'), self::linkQuery($link->getAttribute('href')));

            // The status switch: Live and All Statuses, each keeping the term, the chosen one marked
            foreach (array('live', 'all') as $scope) {
                $xpath = self::parse(AssetSearch::scopeSwitch($term, $scope));
                $links = $xpath->query('//div[@role="group"]/a');
                $this->assertSame(2, $links->length);
                $this->assertSame(array('Live', 'All Statuses'), array($links->item(0)->textContent, $links->item(1)->textContent));
                $this->assertSame(array('q' => $term), self::linkQuery($links->item(0)->getAttribute('href')));
                $this->assertSame(array('q' => $term, 'status' => 'all'), self::linkQuery($links->item(1)->getAttribute('href')));
                $chosen = $scope === 'live' ? 0 : 1;
                $this->assertSame('true', $links->item($chosen)->getAttribute('aria-current'));
                $this->assertFalse($links->item(1 - $chosen)->hasAttribute('aria-current'));
                $this->assertSame(0, $xpath->query('//div[@role="group"]/a/*')->length);
            }
        }

        // An empty term leaves the box empty, and the form goes to the installation's own Search Results page
        $xpath = self::parse(self::sidebarForm(''));
        $this->assertFalse($xpath->query('//input[@name="q"]')->item(0)->hasAttribute('value'));
        $this->assertSame('/dm/search/', $xpath->query('//form')->item(0)->getAttribute('action'));
    }

    /*
     * Each section has its own list's columns and cells, as the user's Display Settings choose them (the lists' own
     * tests check the cells' escaping), with each column's class. The columns' Currency only fetches the shared Database
     * object, so one that never connected is put in its place.
     */
    public function testEachSectionHasItsListsColumns()
    {
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, Instance::withoutConstructor(Database::class));
        try {
            $session = array('s_display_domain_expiry_date' => '1', 's_display_domain_registrar' => '1',
                's_display_hosting_expiry_date' => '1', 's_display_hosting_provider' => '1', 's_display_ssl_expiry_date' => '1',
                's_display_ssl_provider' => '1', 's_default_currency' => 'CAD', 's_default_timezone' => 'UTC', 's_user_id' => 1);
            $pdo = new QuotingPdo();
            self::subdomainsAvailable($pdo, false);
            $search = new AssetSearch($pdo, 1, AssetSearch::sessionSettings($session));

            $lists = array('domains' => new DomainListColumns(DomainListColumns::sessionCopy($session), array()),
                'subdomains' => new SubdomainListColumns(SubdomainListColumns::sessionCopy($session)),
                'hosting' => new HostingListColumns(HostingListColumns::sessionCopy($session), array()),
                'ssl' => new SslListColumns(SslListColumns::sessionCopy($session), array(), false));
            foreach ($lists as $type => $list_columns) {
                $this->assertSame($list_columns->headerCells(), $search->listColumns($type, array())->headerCells(), $type);
            }

            $certificate = (object) array('id' => 9, 'name' => 'Cert &amp; Co', 'active' => '1', 'expiry_date' => '2027-05-06',
                'sslp_id' => 4, 'ssl_provider_name' => 'Prov &amp; Co');
            $table = $search->table('ssl', array($certificate), array());
            $this->assertSame($lists['ssl']->headerCells(), $table['headers']);
            $this->assertSame(array('domainmod-list-name', 'domainmod-list-expiry', 'domainmod-list-provider'), $table['classes']);
            $expected = array_map(function ($cell) {
                return AssetSearch::listLinks('ssl', $cell);
            }, $lists['ssl']->cells($certificate, (new Time())->userToday()));
            $this->assertSame(array($expected), $table['cells']);
            $this->assertCount(3, $table['cells'][0]);
            // The name and expiry link into the SSL Certificates list's folder, not the Search Results page's
            $this->assertStringContainsString('<a href="/dm/ssl/edit.php?sslcid=9">', $table['cells'][0][0]);
            $this->assertStringContainsString('<a href="/dm/ssl/edit.php?sslcid=9"', $table['cells'][0][1]);
            $this->assertStringNotContainsString('href="edit.php', implode('', $table['cells'][0]));

            // Subdomains get their hosting services, as the Subdomains list's rows do
            $links = new RecordingPdo(array('subdomain_hosting_services' => array(array(
                array('subdomain_id' => 4, 'id' => 31, 'name' => 'Web 1'), array('subdomain_id' => 4, 'id' => 32, 'name' => 'Web &amp; 2')))));
            $subdomain = (object) array('id' => 4, 'subdomain' => 'www.shop.com', 'domain_id' => 3, 'domain_name' => 'shop.com',
                'domain_active' => '1', 'active' => '1', 'ip_id' => 0, 'ip_name' => null, 'ip' => null, 'ssl_id' => null,
                'cat_id' => 0, 'cat_name' => null, 'owner_id' => 0, 'owner_name' => null, 'insert_time' => '2026-01-02 03:04:05');
            $table = (new AssetSearch($links, 1, AssetSearch::sessionSettings($session)))->table('subdomains', array($subdomain), array());
            $services = $table['cells'][0][array_search('domainmod-list-services', $table['classes'], true)];
            $this->assertSame('<a href="/dm/hosting/edit.php?hsid=31">Web 1</a>, <a href="/dm/hosting/edit.php?hsid=32">Web &amp; 2</a>', $services);

            // With nothing chosen in Display Settings, a section has only its name column, as its list does
            $bare = new AssetSearch($pdo, 1, AssetSearch::sessionSettings(array()));
            $this->assertSame(array('name'), array_column($bare->listColumns('ssl', array())->columns(), 'key'));
            $this->assertSame(array('domain'), array_column($bare->listColumns('domains', array())->columns(), 'key'));
        } finally {
            (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, null);
        }
    }

    // A list cell's links relative to its list's folder point into that folder, and every other link is left alone
    public function testListLinksPointIntoTheListsFolder()
    {
        $this->assertSame('<a href="/dm/domains/edit.php?did=3">a.com</a>', AssetSearch::listLinks('domains', '<a href="edit.php?did=3">a.com</a>'));
        $this->assertSame('<a href="/dm/domains/edit.php?did=3#domainmod-section-health" class="x" data-bs-toggle="tooltip">OK</a>',
            AssetSearch::listLinks('domains', '<a href="edit.php?did=3#domainmod-section-health" class="x" data-bs-toggle="tooltip">OK</a>'));
        $this->assertSame('<a class="y" href="/dm/hosting/edit.php?hsid=5">H</a>', AssetSearch::listLinks('hosting', '<a class="y" href="edit.php?hsid=5">H</a>'));
        foreach (array('<a href="../assets/edit/dns.php?dnsid=2">D</a>', '<a href="/dm/subdomains/edit.php?sid=4">S</a>',
            '<a href="#x">X</a>', '<a href="https://example.com/">E</a>', 'edit.php?did=3', '<span title="href=edit.php">t</span>') as $html) {
            $this->assertSame($html, AssetSearch::listLinks('domains', $html), $html);
        }
        // A URL custom field's link, which is in single quotes, the same way
        $this->assertSame("[<a target='_blank' rel='noopener noreferrer' href='/dm/domains/notes.php'>open</a>]",
            AssetSearch::listLinks('domains', "[<a target='_blank' rel='noopener noreferrer' href='notes.php'>open</a>]"));
        $this->assertSame("[<a target='_blank' rel='noopener noreferrer' href='https://example.com/'>open</a>]",
            AssetSearch::listLinks('domains', "[<a target='_blank' rel='noopener noreferrer' href='https://example.com/'>open</a>]"));
        // An address is checked as a browser reads it, with control characters ignored and references decoded
        foreach (array("ht\ttps://example.com/", 'ht&#9;tps://example.com/', ' /x', '&#47;x', '\\\\example.com\\x') as $address) {
            $html = "<a href='" . $address . "'>open</a>";
            $this->assertSame($html, AssetSearch::listLinks('domains', $html), $address);
        }
        // A space inside the address stays part of it, as in a browser, so ".. /" isn't "../"
        $this->assertSame("<a href='/dm/domains/.. /notes.php'>open</a>", AssetSearch::listLinks('domains', "<a href='.. /notes.php'>open</a>"));
        // Two links in one cell are both fixed
        $this->assertSame('<a href="/dm/ssl/edit.php?sslcid=1">a</a> <a href="/dm/ssl/edit.php?sslcid=2">b</a>',
            AssetSearch::listLinks('ssl', '<a href="edit.php?sslcid=1">a</a> <a href="edit.php?sslcid=2">b</a>'));
    }

    // The page: the standard layout, signed-in users only, the session let go of around the reads and taken back before
    // any output, every read in one snapshot, and a gone session sent to the sign-in page
    public function testThePageReadsSafely()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/search/index.php');
        $this->assertStringContainsString("require_once DIR_INC . '/settings/search-main.inc.php';", $page);
        $this->assertStringContainsString("\$system->authCheck();", $page);
        $this->assertLessThan(strpos($page, 'SessionLock::release()'), strpos($page, '$system->authCheck();'));
        $this->assertLessThan(strpos($page, 'ListQuery::readInSnapshot('), strpos($page, 'SessionLock::release()'));
        $this->assertMatchesRegularExpression('/\} finally \{\s*\$session_open = DomainMOD\\\\SessionLock::reacquire\(\);\s*\}/', $page);
        $this->assertLessThan(strpos($page, "require_once DIR_INC . '/doctype.inc.php';"), strpos($page, "header('Location: ' . WEB_ROOT . '/');"));
        // The session it takes back must still be signed in as the same user, and otherwise nothing more is sent
        $this->assertMatchesRegularExpression("/if \\(!\\\$session_open \\|\\| \\(\\\$_SESSION\\['s_is_logged_in'\\] \\?\\? 0\\) != 1 \\|\\| \\(int\\) \\(\\\$_SESSION\\['s_user_id'\\] \\?\\? 0\\) !== \\\$user_id\\) \\{\\s*header\\('Location: ' \\. WEB_ROOT \\. '\\/'\\);\\s*exit;\\s*\\}/", $page);
        // Each table has the standard dense list look, in a scroll box that takes keyboard focus and is named after the
        // section, as Hosting Renewals' table without DataTables does
        $this->assertStringContainsString('<div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(DomainMOD\AssetSearch::title($type), ENT_QUOTES, \'UTF-8\'); ?>">', $page);
        $this->assertStringNotContainsString('domainmod-scroll-table', $page);
        $this->assertStringContainsString('<table id="search-main-<?php echo $type; ?>" class="table domainmod-dense-table domainmod-table-start">', $page);
        // Its own stylesheet, which lets long values wrap, is included for the page
        $this->assertStringContainsString("case 'search-main':", file_get_contents(dirname(__DIR__, 2) . '/css/detect-and-include-datatables-css.inc.php'));
        $this->assertStringContainsString('#search-main-domains', file_get_contents(dirname(__DIR__, 2) . '/css/datatables/search-main.css'));
        // The conversion rates are filled first, as on the lists, and the settings copied, before the session is let go of
        $this->assertNotFalse(strpos($page, '->ensureRates($user_id,'));
        $this->assertNotFalse(strpos($page, 'AssetSearch::sessionSettings($_SESSION)'));
        $this->assertLessThan(strpos($page, 'SessionLock::release()'), strpos($page, '->ensureRates($user_id,'));
        $this->assertLessThan(strpos($page, 'SessionLock::release()'), strpos($page, 'AssetSearch::sessionSettings($_SESSION)'));
        // A custom field deleted while the search ran reads the search once more, and any other error isn't caught
        $this->assertMatchesRegularExpression('/catch \(Throwable \$e\) \{(\s*\/\/[^\n]*\n)+\s*if \(!DomainMOD\\\\CustomFieldFilter::fieldsChangedError\(\$e\)\) throw \$e;\s*\$sections = \$read\(\);\s*\}/', $page);
        // "See all" shows under every section with matches, whatever its count
        $this->assertStringNotContainsString('AssetSearch::PER_TYPE', $page);
        $this->assertLessThan(strpos($page, 'AssetSearch::seeAllText('), strpos($page, "if (!\$section['rows']) {"));
        $this->assertStringContainsString("\$_GET['q']", $page);
        $this->assertStringNotContainsString('$_POST', $page);
        $this->assertStringNotContainsString('$_REQUEST', $page);
    }

} //@formatter:on
