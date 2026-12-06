<?php
/**
 * /tests/Unit/SubdomainRawListTest.php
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

use DomainMOD\Export;
use DomainMOD\SubdomainList;
use DomainMOD\SubdomainListColumns;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The Subdomains list's Raw List (Greg's choice, 2026-11-28), on SQLite with the tables the list reads: it lists the
 * full names of the subdomains the list's filters show, in the list's order, in batches that never skip or repeat one.
 * And the list's IP Address, Category, and Owner cells link to their edit pages, as the Domains list's do, while None
 * and the export stay plain text.
 */
#[RunTestsInSeparateProcesses]
class SubdomainRawListTest extends TestCase
{
    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
    }

    private function source($path)
    {
        return file_get_contents(DIR_ROOT . '/' . $path);
    }

    private function database()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        foreach (array(
            "CREATE TABLE domains (id INTEGER PRIMARY KEY, domain TEXT, active TEXT, cat_id INTEGER, owner_id INTEGER)",
            "CREATE TABLE subdomains (id INTEGER PRIMARY KEY, domain_id INTEGER, subdomain TEXT, ip_id INTEGER, notes TEXT, active INTEGER, created_by INTEGER, insert_time TEXT)",
            "CREATE TABLE ip_addresses (id INTEGER PRIMARY KEY, name TEXT, ip TEXT)",
            "CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT)",
            "CREATE TABLE owners (id INTEGER PRIMARY KEY, name TEXT)",
            "CREATE TABLE ssl_certs (id INTEGER PRIMARY KEY, name TEXT, subdomain_id INTEGER, active TEXT, expiry_date TEXT)",
            "CREATE TABLE hosting_services (id INTEGER PRIMARY KEY, name TEXT)",
            "CREATE TABLE subdomain_hosting_services (id INTEGER PRIMARY KEY, subdomain_id INTEGER, service_id INTEGER, insert_time TEXT)",
            "INSERT INTO domains VALUES (1, 'example.com', '1', 7, 8), (2, 'sold.com', '10', 7, 9)",
            "INSERT INTO categories VALUES (7, 'Work &amp; Play')",
            "INSERT INTO owners VALUES (8, 'Avery'), (9, 'Quinn')",
            "INSERT INTO ip_addresses VALUES (5, 'Web', '192.0.2.5')",
            "INSERT INTO subdomains VALUES (11, 1, 'www.example.com', 5, '', 1, 1, '2026-11-27 00:00:00'),"
                . " (12, 1, 'old.example.com', 0, '', 0, 1, '2026-11-27 00:00:00'), (13, 2, 'shop.sold.com', 0, '', 1, 1, '2026-11-27 00:00:00'),"
                . " (14, 1, 'blog.example.com', 5, '', 1, 1, '2026-11-27 00:00:00'), (15, 1, 'api.example.com', 0, '', 1, 1, '2026-11-27 00:00:00')") as $sql) {
            $pdo->exec($sql);
        }
        return $pdo;
    }

    // The Raw List's names for a request's filters, batch by batch
    private function rawBatches(\PDO $pdo, array $request, $per_batch = null)
    {
        $list = new SubdomainList($pdo, 1);
        $filter = $list->filterParts(SubdomainList::normalizeState($request));
        $batches = array();
        foreach ($list->exportKeyBatches($list->fromSql() . $filter['sql'], $filter['params'], $per_batch, false) as $keys) {
            $batches[] = array_column($keys, 'ks_name');
        }
        return $batches;
    }

    // The list's own rows for the same filters, in its default order
    private function listNames(\PDO $pdo, array $request)
    {
        $list = new SubdomainList($pdo, 1);
        $columns = new SubdomainListColumns(array());
        $filter = $list->filterParts(SubdomainList::normalizeState($request));
        $rows = $list->rows($filter['sql'], array('sql' => '', 'params' => array()),
            SubdomainList::orderSql(array(), $columns->sortMap(), $columns->defaultOrder()), 0, 100, $filter['params']);
        return array_column($rows, 'subdomain');
    }

    public function testTheRawListHasTheListsSubdomainsInTheListsOrder()
    {
        $pdo = $this->database();
        foreach (array(array(), array('is_active' => 'ALL'), array('is_active' => 'INACTIVE'), array('did' => '1'),
            array('ipid' => '5'), array('is_active' => 'ALL', 'ipid' => (string) SubdomainList::NO_IP),
            array('oid' => '9'), array('did' => '2', 'oid' => '8')) as $request) {

            $names = $this->listNames($pdo, $request);
            $this->assertSame($names ? array($names) : array(), $this->rawBatches($pdo, $request), json_encode($request));

        }
        $this->assertSame(array('api.example.com', 'blog.example.com', 'shop.sold.com', 'www.example.com'),
            $this->listNames($pdo, array()), 'live subdomains by name, by default');
    }

    // Batches start after the last name of the one before, so none is skipped or repeated, and a full last batch ends
    // with an empty read
    public function testTheRawListsBatchesNeverSkipOrRepeat()
    {
        $pdo = $this->database();
        $this->assertSame(array(array('api.example.com', 'blog.example.com'), array('old.example.com', 'shop.sold.com'),
            array('www.example.com')), $this->rawBatches($pdo, array('is_active' => 'ALL'), 2));
        $this->assertSame(array(array('api.example.com', 'blog.example.com'), array('shop.sold.com', 'www.example.com')),
            $this->rawBatches($pdo, array(), 2));
        $this->assertSame(array(array('blog.example.com'), array('www.example.com')), $this->rawBatches($pdo, array('ipid' => '5'), 1));
        $this->assertSame(array(), $this->rawBatches($pdo, array('did' => '2', 'oid' => '8')));
    }

    // The IP address, category, and owner link to their edit pages, as the Domains list's do, and None stays text
    public function testTheIpAddressCategoryAndOwnerLinkToTheirEditPages()
    {
        $pdo = $this->database();
        $list = new SubdomainList($pdo, 1);
        $columns = new SubdomainListColumns(array('s_default_timezone' => 'UTC'));
        $keys = array_column($columns->columns(), 'key');
        $filter = $list->filterParts(SubdomainList::normalizeState(array('is_active' => 'ALL')));
        $rows = array();
        foreach ($list->rows($filter['sql'], array('sql' => '', 'params' => array()), ' ORDER BY s.subdomain', 0, 50, $filter['params']) as $row) {
            $row->services = array();
            $rows[$row->subdomain] = array_combine($keys, $columns->cells($row, ''));
        }

        $blog = $rows['blog.example.com'];
        $this->assertSame('<a href="/dm/assets/edit/ip-address.php?ipid=5">Web (192.0.2.5)</a>', $blog['ip']);
        $this->assertSame('<a href="/dm/assets/edit/category.php?pcid=7">Work &amp; Play</a>', $blog['category']);
        $this->assertSame('<a href="/dm/assets/edit/account-owner.php?oid=8">Avery</a>', $blog['owner']);
        $this->assertSame('<a href="/dm/assets/edit/account-owner.php?oid=9">Quinn</a>', $rows['shop.sold.com']['owner']);
        $this->assertSame('None', $rows['api.example.com']['ip'], 'no IP address');

        // A category or owner that's gone (a LEFT JOIN with no row) has no link
        $pdo->exec("DELETE FROM owners WHERE id = 9");
        $pdo->exec("DELETE FROM categories WHERE id = 7");
        $row = $list->rows(" AND s.id = 13", array('sql' => '', 'params' => array()), ' ORDER BY s.subdomain', 0, 50)[0];
        $row->services = array();
        $cells = array_combine($keys, $columns->cells($row, ''));
        $this->assertSame('', $cells['category']);
        $this->assertSame('', $cells['owner']);
    }

    // The export keeps plain text: no links, and stored text decoded
    public function testTheExportKeepsPlainText()
    {
        $pdo = $this->database();
        $list = new SubdomainList($pdo, 1);
        $columns = new SubdomainListColumns(array('s_default_timezone' => 'UTC'));
        $row = $list->rows(" AND s.id = 14", array('sql' => '', 'params' => array()), ' ORDER BY s.subdomain', 0, 50)[0];
        $row->services = array();
        $cells = array_combine(SubdomainListColumns::exportHeadings(), $columns->exportCells(new Export(), $row));
        $this->assertSame('Web (192.0.2.5)', $cells['IP Address']);
        $this->assertSame('Work & Play', $cells['Category']);
        $this->assertSame('Avery', $cells['Owner']);
        foreach ($cells as $cell) $this->assertStringNotContainsString('<a ', (string) $cell);
    }

    // The page's Raw List button comes just before Export, and only with rows to list, as on the other lists
    public function testTheRawListButtonComesBeforeExport()
    {
        $page = $this->source('subdomains/index.php');
        $raw = strpos($page, "\$layout->addPageAction(_('Raw List'), \$raw_list_url, 'bi-list-ul', array('target' => '_blank', 'id' => 'subdomain-list-raw'));");
        $export = strpos($page, "\$layout->addPageAction(_('Export'), \$filter_toolbar->exportUrl(), 'bi-download', array('id' => 'subdomain-list-export'));");
        $this->assertNotFalse($raw);
        $this->assertNotFalse($export);
        $this->assertLessThan($export, $raw);
        $this->assertGreaterThan(strpos($page, 'if ($total_rows > 0) {'), $raw);
        // Its link has no custom field filters' key, since subdomains have none
        $this->assertStringContainsString("'dt_type' => 'subdomains',\n            'dt_cfk' => ''), '', '&');", $page);
        $this->assertStringContainsString("\$_SESSION['s_raw_list_filter_keys'] = array();", $page);
    }

    // raw.php reads the Subdomains list with its own class, with no custom fields, and escapes each name
    public function testRawPhpServesTheSubdomainsList()
    {
        $source = $this->source('raw.php');
        foreach (array("\$page_title = _('Subdomains (Raw List)');",
            "\$list_class = DomainMOD\\Subdomains::isAvailable(\$pdo) ? 'DomainMOD\\SubdomainList' : null;",
            "\$list_settings = DomainMOD\\SubdomainListColumns::sessionCopy(\$_SESSION);",
            "if (\$raw_list_link && \$list_fields_table === null) {",
            "if (\$raw_list_known && \$raw_list_type !== 'subdomains') {",
            "htmlspecialchars((string) \$key['ks_name'], ENT_QUOTES, 'UTF-8')") as $needed) {
            $this->assertStringContainsString($needed, $source, $needed);
        }
        // Before Upgrade Database, the Subdomains list's own message, not Hosting's
        $this->assertStringContainsString("\$raw_list_type === 'subdomains' ? DomainMOD\\Subdomains::unavailableMessage()", $source);
    }

} //@formatter:on
