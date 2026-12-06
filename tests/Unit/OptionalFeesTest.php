<?php
/**
 * /tests/Unit/OptionalFeesTest.php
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

use DomainMOD\Currency;
use DomainMOD\DomainList;
use DomainMOD\DomainListColumns;
use DomainMOD\Export;
use DomainMOD\FeeNotes;
use DomainMOD\Layout;
use DomainMOD\ListQuery;
use DomainMOD\SslList;
use DomainMOD\SslListColumns;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\TestCase;

/*
 * Optional fees for domains and SSL certificates (OPTIONAL-FEES-PLAN.local.md, Greg's choices, 2026-11-27): the lists
 * keep an item with no fee, a deleted fee, no rate, or a fee whose currency is gone, the totals leave them out and count
 * them, the cells say "No fee" or "No rate", the exports leave the cells blank, the lines under the totals and the cost
 * reports say how many were left out, and the banner is gone in favour of the fees reports' button
 */
class OptionalFeesTest extends TestCase
{
    private static function root()
    {
        return dirname(__DIR__, 2);
    }

    private static function source($path)
    {
        return file_get_contents(self::root() . '/' . $path);
    }

    // A list on SQLite, without the 4.27.0 and 5.0.0 tables the plain list doesn't need
    private function sqliteList($class, \PDO $pdo)
    {
        $list = new class($class, $pdo) {
            public $list;
            public function __construct($class, $pdo)
            {
                $this->list = $class === DomainList::class
                    ? new class($pdo, 7, array()) extends DomainList {
                        public function fixedJoinOrder() { return false; }
                        public function hasStatusColumns() { return false; }
                        public function hasLiveDns() { return false; }
                        public function linksAvailable() { return false; }
                    }
                    : new class($pdo, 7, array()) extends SslList {
                        public function fixedJoinOrder() { return false; }
                        public function selectSql()
                        {
                            return "SELECT " . self::SELECT_COLUMNS . ", 0 AS subdomain_id, NULL AS subdomain_name" . $this->field_columns;
                        }
                    };
            }
        };
        return $list->list;
    }

    // The tables both lists read, with one item of each kind: 1 a fee and a rate, 2 no fee, 3 a deleted fee, 4 a fee
    // with no rate for the user, 5 a fee whose currency is gone (with a stray rate for it), 6 a fee of 0
    private function database()
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $item = "id INTEGER, account_id INTEGER, owner_id INTEGER, cat_id INTEGER, ip_id INTEGER, fee_id INTEGER, total_cost REAL,
            notes TEXT, active INTEGER, creation_type_id INTEGER, created_by INTEGER, insert_time TEXT, update_time TEXT, expiry_date TEXT";
        foreach (array(
            "CREATE TABLE domains (" . $item . ", domain TEXT, tld TEXT, registrar_id INTEGER, dns_id INTEGER, function TEXT, autorenew INTEGER, privacy INTEGER)",
            "CREATE TABLE ssl_certs (" . $item . ", name TEXT, domain_id INTEGER, ssl_provider_id INTEGER, type_id INTEGER)",
            "CREATE TABLE domain_field_data (id INTEGER, domain_id INTEGER)",
            "CREATE TABLE ssl_cert_field_data (id INTEGER, ssl_id INTEGER)",
            "CREATE TABLE registrar_accounts (id INTEGER, registrar_id INTEGER, owner_id INTEGER, username TEXT)",
            "CREATE TABLE ssl_accounts (id INTEGER, ssl_provider_id INTEGER, owner_id INTEGER, username TEXT)",
            "CREATE TABLE registrars (id INTEGER, name TEXT)",
            "CREATE TABLE ssl_providers (id INTEGER, name TEXT)",
            "CREATE TABLE ssl_cert_types (id INTEGER, type TEXT)",
            "CREATE TABLE owners (id INTEGER, name TEXT)",
            "CREATE TABLE categories (id INTEGER, name TEXT, stakeholder TEXT)",
            "CREATE TABLE dns (id INTEGER, name TEXT)",
            "CREATE TABLE ip_addresses (id INTEGER, name TEXT, ip TEXT, rdns TEXT)",
            "CREATE TABLE fees (id INTEGER, currency_id INTEGER, initial_fee REAL, renewal_fee REAL, transfer_fee REAL, privacy_fee REAL, misc_fee REAL)",
            "CREATE TABLE ssl_fees (id INTEGER, currency_id INTEGER, initial_fee REAL, renewal_fee REAL, misc_fee REAL)",
            "CREATE TABLE currencies (id INTEGER, currency TEXT)",
            "CREATE TABLE currency_conversions (id INTEGER, currency_id INTEGER, user_id INTEGER, conversion REAL)",
            "INSERT INTO registrar_accounts VALUES (1, 2, 3, 'me')", "INSERT INTO ssl_accounts VALUES (1, 2, 3, 'me')",
            "INSERT INTO registrars VALUES (2, 'Reg')", "INSERT INTO ssl_providers VALUES (2, 'Prov')",
            "INSERT INTO ssl_cert_types VALUES (4, 'Wildcard')", "INSERT INTO owners VALUES (3, 'Owner')",
            "INSERT INTO categories VALUES (6, 'Cat', '')", "INSERT INTO dns VALUES (5, 'DNS')",
            "INSERT INTO ip_addresses VALUES (5, 'Main', '10.0.0.1', '')",
            "INSERT INTO currencies VALUES (1, 'CAD'), (2, 'EUR')",
            // fee 10 in CAD, 11 in EUR (no rate for user 7), 12 in a currency that's gone (9), 13 a fee of 0
            "INSERT INTO fees VALUES (10, 1, 0, 9, 0, 0, 1), (11, 2, 0, 9, 0, 0, 1), (12, 9, 0, 9, 0, 0, 1), (13, 1, 0, 0, 0, 0, 0)",
            "INSERT INTO ssl_fees VALUES (10, 1, 0, 9, 1), (11, 2, 0, 9, 1), (12, 9, 0, 9, 1), (13, 1, 0, 0, 0)",
            "INSERT INTO currency_conversions VALUES (1, 1, 7, 1.5), (2, 2, 99, 2.0), (3, 9, 7, 4.0)") as $sql) {
            $pdo->exec($sql);
        }
        foreach (array(1 => 10, 2 => 0, 3 => 42, 4 => 11, 5 => 12, 6 => 13) as $id => $fee_id) {
            $cost = $fee_id === 13 ? 0 : 10;
            $pdo->exec("INSERT INTO domains VALUES (" . $id . ", 1, 3, 6, 5, " . $fee_id . ", " . $cost . ", '', 1, 1, 0, '', '', '2027-01-0" . $id . "', 'd" . $id . ".com', 'com', 2, 5, '', 1, 0)");
            $pdo->exec("INSERT INTO ssl_certs VALUES (" . $id . ", 1, 3, 6, 5, " . $fee_id . ", " . $cost . ", '', 1, 1, 0, '', '', '2027-01-0" . $id . "', 'c" . $id . "', 0, 2, 4)");
            $pdo->exec("INSERT INTO domain_field_data VALUES (" . $id . ", " . $id . ")");
            $pdo->exec("INSERT INTO ssl_cert_field_data VALUES (" . $id . ", " . $id . ")");
        }
        return $pdo;
    }

    public static function lists()
    {
        return array('domains' => array(DomainList::class, 'd'), 'SSL certificates' => array(SslList::class, 'sslc'));
    }

    // Every item is listed, the total leaves out the ones that can't be costed, and the counts say how many
    #[\PHPUnit\Framework\Attributes\DataProvider('lists')]
    public function testEveryItemIsListedAndTheTotalCountsTheOnesLeftOut($class, $alias)
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = $this->database();
        $list = $this->sqliteList($class, $pdo);
        $filter = " AND " . $alias . ".active IN ('1') ";

        $rows = $pdo->query($list->selectSql() . $list->fromSql() . $filter . ' ORDER BY ' . $alias . '.id')->fetchAll(\PDO::FETCH_OBJ);
        $this->assertSame(array(1, 2, 3, 4, 5, 6), array_map('intval', array_column($rows, 'id')));
        $this->assertNotNull($rows[0]->conversion);
        $this->assertNull($rows[1]->f_id);
        $this->assertNull($rows[2]->f_id, 'a deleted fee is no fee');
        $this->assertNotNull($rows[3]->f_id);
        $this->assertNull($rows[3]->conversion);
        $this->assertNotNull($rows[4]->f_id);
        $this->assertNull($rows[4]->conversion, 'a fee whose currency is gone has no rate, even with a stray rate row');
        $this->assertSame(2, (int) ($rows[0]->fee_registrar_id ?? $rows[0]->fee_provider_id));

        $totals = $pdo->query($class::totalsSql() . $list->fromSql() . $filter)->fetch(\PDO::FETCH_OBJ);
        // Only items 1 (10 at 1.5) and 6 (a fee of 0) are costed
        $this->assertEqualsWithDelta(15.0, (float) $totals->grand_total, 0.001);
        $this->assertSame(2, (int) $totals->no_fee_count);
        $this->assertSame(2, (int) $totals->no_rate_count);
        $this->assertSame(1, (int) $totals->no_currency_count);

        // Sorting by the Fee column puts the items that can't be costed first ascending, as the Hosting list does
        $sort = $class === DomainList::class ? DomainListColumns::OPTIONAL['fee'][1][0] : SslListColumns::OPTIONAL['fee'][1][0];
        $sorted = $pdo->query('SELECT ' . $alias . '.id' . $list->fromSql() . $filter . ' ORDER BY ' . $sort . ' ASC, ' . $alias . '.id ASC')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(array(2, 3, 4, 5, 6, 1), array_map('intval', $sorted));
    }

    // A Raw List query saved before 5.0.0 (with the fees as a required table) counts as a list that has changed
    public function testTheRawListRefusesAQuerySavedBeforeTheFeesWereOptional()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = $this->database();
        $this->assertTrue(ListQuery::savedFeeJoinCurrent('domains', $this->sqliteList(DomainList::class, $pdo)->fromSql()));
        $this->assertTrue(ListQuery::savedFeeJoinCurrent('ssl-certs', $this->sqliteList(SslList::class, $pdo)->fromSql()));
        $this->assertFalse(ListQuery::savedFeeJoinCurrent('domains', "
            FROM domains AS d, registrar_accounts AS ra, fees AS f, currencies AS c WHERE d.fee_id = f.id"));
        $this->assertFalse(ListQuery::savedFeeJoinCurrent('ssl-certs', "
            FROM ssl_certs AS sslc STRAIGHT_JOIN ssl_fees AS f FORCE INDEX (PRIMARY)"));
        $this->assertTrue(ListQuery::savedFeeJoinCurrent('hosting', 'anything'));
        // raw.php checks it after the list's type and key, through the usual changed-list message
        $raw = self::source('raw.php');
        $this->assertStringContainsString("!DomainMOD\\ListQuery::savedFeeJoinCurrent(\$raw_list_type, \$raw_list_from_sql)", $raw);
        $this->assertLessThan(strpos($raw, 'savedFeeJoinCurrent('), strpos($raw, 'rawLinkStatus('));
    }

    // A list's cells for a row (see ListFeeCellReadOnlyTest for the priced ones)
    private function cell($class, $key, $row, $read_only = '0')
    {
        $currency = new class extends Currency {
            public function __construct() {}
            public function format($amount, $symbol, $order, $space, $rtl = null) { return $symbol . number_format((float) $amount, 2); }
        };
        $settings = array('s_default_currency_symbol' => '$', 's_default_currency_symbol_order' => '0',
            's_default_currency_symbol_space' => '0', 's_read_only' => $read_only);
        $columns = Instance::withoutConstructor($class, array('settings' => $settings, 'layout' => new Layout(),
            'currency' => $currency, 'web_root' => '/dm'));
        return (new \ReflectionMethod($class, 'cell'))->invoke($columns, array('key' => $key), $row, '2026-11-27');
    }

    // "No fee" links to Add Fee for the item's own registrar and TLD (or provider and type), "No rate" to the fee, and
    // read-only users get plain text. The TLD of a domain with no fee links to Add Fee too, never to an empty fee_id.
    public function testNoFeeAndNoRateCells()
    {
        $no_fee = (object) array('f_id' => null, 'conversion' => null, 'total_cost' => '0', 'r_id' => 3, 'fee_registrar_id' => 8,
            'tld' => 'co.uk', 'sslp_id' => 6, 'fee_provider_id' => 9, 'type_id' => 4);
        $no_rate = (object) array('f_id' => 12, 'conversion' => null, 'total_cost' => '10', 'r_id' => 3, 'tld' => 'com',
            'sslp_id' => 6, 'type_id' => 4);

        $this->assertSame('<a href="/dm/assets/add/registrar-fee.php?rid=8&amp;tld=co.uk">No fee</a>', $this->cell(DomainListColumns::class, 'fee', $no_fee));
        $this->assertSame('<a href="/dm/assets/add/registrar-fee.php?rid=8&amp;tld=co.uk"><bdi dir="ltr">.co.uk</bdi></a>', $this->cell(DomainListColumns::class, 'tld', $no_fee));
        $this->assertSame('<a href="/dm/assets/add/ssl-provider-fee.php?sslpid=9&amp;type_id=4">No fee</a>', $this->cell(SslListColumns::class, 'fee', $no_fee));
        $this->assertSame('<a href="../assets/edit/registrar-fee.php?rid=3&fee_id=12">No rate</a>', $this->cell(DomainListColumns::class, 'fee', $no_rate));
        $this->assertSame('<a href="../assets/edit/ssl-provider-fee.php?sslpid=6&fee_id=12">No rate</a>', $this->cell(SslListColumns::class, 'fee', $no_rate));

        foreach (array(DomainListColumns::class, SslListColumns::class) as $class) {
            $this->assertSame('No fee', $this->cell($class, 'fee', $no_fee, '1'));
            $this->assertSame('No rate', $this->cell($class, 'fee', $no_rate, '1'));
        }
        $this->assertSame('<bdi dir="ltr">.co.uk</bdi>', $this->cell(DomainListColumns::class, 'tld', $no_fee, '1'));
        // The add-fee links are built without a database (FeeStatus's helpers are static)
        $this->assertTrue((new \ReflectionMethod(\DomainMOD\FeeStatus::class, 'addDomainFeeUrl'))->isStatic());
        $this->assertTrue((new \ReflectionMethod(\DomainMOD\FeeStatus::class, 'addSslFeeUrl'))->isStatic());
    }

    // An export's fee cells: blank for no fee, the user's-currency cells blank for no rate (with the fee's own amounts
    // and currency kept), everything blank for a currency that's gone, and a fee of 0 still 0
    public function testExportFeeCells()
    {
        $money = function ($amount) {
            return '$' . number_format($amount, 2);
        };
        $this->assertSame(array('', '', '', '', ''), Export::feeCells((object) array('f_id' => null, 'conversion' => null), array('1', '2'), null, $money));
        $this->assertSame(array('', '', '1.00', '2.00', 'EUR'), Export::feeCells((object) array('f_id' => 5, 'conversion' => null), array('1.00', '2.00'), 'EUR', $money));
        $this->assertSame(array('', '', '', '', ''), Export::feeCells((object) array('f_id' => 5, 'conversion' => '4'), array('1.00', '2.00'), null, $money));
        $this->assertSame(array('$1.50', '$3.00', '1.00', '2.00', 'CAD'), Export::feeCells((object) array('f_id' => 5, 'conversion' => '1.5'), array('1.00', '2.00'), 'CAD', $money));
        $this->assertSame(array('$0.00', '0.00', 'CAD'), Export::feeCells((object) array('f_id' => 5, 'conversion' => '1.5'), array('0.00'), 'CAD', $money));

        $this->assertSame(array(), Export::leftOutRows(0, 0, 'A', 'B'));
        $this->assertSame(array(array('A:', '1,200'), array('B:', '3')), Export::leftOutRows(1200, 3, 'A', 'B'));
        // Each list's export writes them under its total, from its own snapshot's counts (with the table search)
        foreach (array('domains/index.php' => 'DomainList', 'ssl/index.php' => 'SslList', 'hosting/index.php' => 'HostingList') as $page => $class) {
            $source = self::source($page);
            $this->assertStringContainsString('DomainMOD\\Export::leftOutRows($no_fee_count, $no_rate_count,', $source, $page);
            $this->assertStringContainsString('DomainMOD\\' . $class . '::totalsSql()', $source, $page);
        }
        // and the segment results export reads the domain's own fee, not one borrowed by registrar and TLD
        $segment = self::source('classes/DomainMOD/Segment.php');
        $this->assertStringContainsString('LEFT JOIN fees AS f ON f.id = d.fee_id', $segment);
        $this->assertStringContainsString('LEFT JOIN currency_conversions AS cc ON cc.currency_id = c.id AND cc.user_id = :user_id', $segment);
        $this->assertStringContainsString('DomainMOD\\Export::feeCells($row, array($row->initial_fee, $row->renewal_fee),', self::source('domains/results.php'));
    }

    private function notes($read_only)
    {
        $_SESSION['s_csrf_token'] = 'tok';
        return new FeeNotes($read_only, '/dm');
    }

    // The lines under a list's total: the counts with their plural forms, the missing fees link, and the rate's way out
    public function testTheLinesUnderTheTotals()
    {
        $html = $this->notes(false)->listLines('domains', 1, 3, 0);
        $this->assertStringContainsString("1 domain has no fee and isn&#039;t in the total. <a href=\"/dm/reporting/domains/registrar-fees.php?all=0#missing\">Add the missing fees</a>", $html);
        $this->assertStringContainsString("3 domains&#039; costs are left out of the total because there are no conversion rates for their fee currencies.", $html);
        // The rate's way out goes to the Maintenance page and names its button, which runs the update (a link never
        // runs one)
        $this->assertStringContainsString('fee currencies. Update the rates with Update Conversion Rates on the <a href="/dm/maintenance/">Maintenance</a> page.', $html);
        $this->assertStringNotContainsString(\DomainMOD\Csrf::FIELD, $html);

        $read_only = $this->notes(true)->listLines('ssl', 2, 1, 0);
        $this->assertStringContainsString('2 SSL certificates have no fee and aren&#039;t in the total. <a href="/dm/reporting/ssl/provider-fees.php?all=0#missing">View the missing fees</a>', $read_only);
        $this->assertStringContainsString('It tries again when this list loads, at most once an hour.', $read_only);
        $this->assertStringNotContainsString('update-conversions', $read_only);

        // A fee whose currency is gone: the line says to edit the fee, and offers no rate update when none can help
        $gone = $this->notes(false)->listLines('hosting', 0, 1, 1);
        $this->assertStringContainsString('Edit the fee to choose its currency.', $gone);
        $this->assertStringNotContainsString('update-conversions', $gone);
        $this->assertStringNotContainsString('tries again', $this->notes(true)->listLines('hosting', 0, 1, 1));

        $this->assertSame('', $this->notes(false)->listLines('domains', 0, 0));
        $this->assertSame('', $this->notes(false)->listLines('domains', 0, 0, 0, true));
        $this->assertStringContainsString('3 domains have no fee, so their costs are left out of this report.', $this->notes(false)->reportLines('domains', 3, 0));
        $this->assertStringContainsString('1 SSL certificate has no fee, so its cost is left out of this report.', $this->notes(false)->reportLines('ssl', 1, 0));
        $this->assertStringContainsString('It tries again when this report loads, at most once an hour.', $this->notes(true)->reportLines('hosting', 0, 2));
    }

    // With a filter or keyword on, the lines say the counts cover only the results shown, since Missing Fees lists the
    // missing fees of every item
    public function testFilteredListsSayTheCountsAreTheResults()
    {
        $html = $this->notes(false)->listLines('domains', 2, 1, 0, true);
        $this->assertStringContainsString("2 domains in these results have no fee and aren&#039;t in the total. <a href=\"/dm/reporting/domains/registrar-fees.php?all=0#missing\">Add the missing fees</a>", $html);
        $this->assertStringContainsString("The cost of 1 domain in these results is left out of the total because there&#039;s no conversion rate for its fee currency.", $html);
        $this->assertStringContainsString('1 SSL certificate in these results has no fee', $this->notes(true)->listLines('ssl', 1, 0, 0, true));
        $this->assertStringContainsString('The costs of 3 hosting services in these results are left out of the total because there are no conversion rates for their fee currencies.',
            $this->notes(false)->listLines('hosting', 0, 3, 0, true));
        // Unfiltered, the lines read as before
        $this->assertStringNotContainsString('in these results', $this->notes(false)->listLines('domains', 2, 1, 0));
    }

    // Each list and the segment summary show the lines, whether the Fee column is on or off
    public function testEveryListShowsTheLines()
    {
        foreach (array('domains/index.php' => 'domains', 'ssl/index.php' => 'ssl', 'hosting/index.php' => 'hosting') as $page => $type) {
            $source = self::source($page);
            $this->assertStringContainsString("->listLines('" . $type . "', \$no_fee_count", $source, $page);
            // Every list says whether a filter or keyword is on (any active filter, the keyword included)
            $this->assertStringContainsString("\$no_rate_count, \$no_currency_count, \$filter_toolbar->activeCount() > 0);", $source, $page);
            $this->assertStringNotContainsString("s_display_" . ($type === 'ssl' ? 'ssl' : 'domain') . "_fee'] == '1' && \$list_left_out", $source);
        }
        $this->assertStringContainsString('$segment_left_out', self::source('domains/index.php'));
        $this->assertStringContainsString("\$no_fee_count, \$no_rate_count, \$no_currency_count, \$filter_toolbar->activeCount() > 0) : '';", self::source('domains/index.php'));
    }

    // The cost reports and All Costs say how many matching items they leave out (see CostReport::leftOut())
    public function testTheCostReportsSayWhatTheyLeaveOut()
    {
        $this->assertStringContainsString('$cost_report->leftOut($cost_section, $cost_grouping, $new_start_date, $new_end_date)', self::source('_includes/layout/cost-report.inc.php'));
        $this->assertStringContainsString('->reportLines(', self::source('_includes/layout/cost-report.inc.php'));
        $this->assertStringContainsString('->reportLines($section,', self::source('reporting/costs.php'));
        $report = self::source('classes/DomainMOD/CostReport.php');
        $this->assertStringContainsString('COUNT(DISTINCT CASE WHEN f.id IS NULL THEN', $report);
        // a grouping that can list a domain twice (Hosting Service) counts each once, as its total does
        $this->assertStringContainsString("if (!empty(\$grouping['totals_unjoined'])) unset(\$grouping['left_join']);", substr($report, strpos($report, 'function leftOut(')));
    }

    // Hosting Costs by Month counts each service with a projected renewal in the range once, by its projected renewals
    public function testTheProjectedHostingMonthCountsServicesLeftOut()
    {
        $service = function ($expiry, $has_fee, $has_rate, $has_currency = true) {
            return (object) array('expiry_date' => $expiry, 'billing_term' => '1', 'renewal_day' => 15, 'has_fee' => $has_fee,
                'has_rate' => $has_rate, 'has_currency' => $has_currency, 'converted_cost' => 10);
        };
        // A monthly service whose stored date is before the range still renews inside it
        $totals = \DomainMOD\HostingReport::monthTotals(array($service('2026-01-15', false, false), $service('2026-01-15', true, false),
            $service('2026-01-15', true, true), $service('2030-01-15', false, false)), '2026-03-01', '2026-04-30');
        $this->assertSame(1, $totals['no_fee']);
        $this->assertSame(1, $totals['no_rate']);
        $this->assertSame(0, $totals['no_currency']);
        $this->assertSame(1, $totals['count']);
        // A fee whose currency is gone counts as no rate and as no currency, so the line says to edit the fee
        $totals = \DomainMOD\HostingReport::monthTotals(array($service('2026-01-15', true, false, false), $service('2026-01-15', true, false)),
            '2026-03-01', '2026-04-30');
        $this->assertSame(2, $totals['no_rate']);
        $this->assertSame(1, $totals['no_currency']);
        $report = self::source('classes/DomainMOD/CostReport.php');
        $this->assertStringContainsString("'no_currency' => (int) \$projection['no_currency']", $report);
        $this->assertStringContainsString('(fc.id IS NOT NULL) AS has_currency', self::source('classes/DomainMOD/HostingReport.php'));
    }

    // The every-page banner is gone, and "Set All Missing Fees to 0" is on the three aggregate fees reports only, for
    // administrators who can change data
    public function testTheBannerIsGoneAndTheButtonIsOnTheFeesReports()
    {
        $banner = self::source('_includes/layout/table-maintenance.inc.php');
        foreach (array('s_missing_domain_fees', 's_missing_ssl_fees', 's_missing_hosting_fees', 'zero-out', 'will not be visible') as $text) {
            $this->assertStringNotContainsString($text, $banner, $text);
        }
        $this->assertStringContainsString('DEBUG_MODE', $banner);

        foreach (array('reporting/domains/registrar-fees.php' => array('domain', 'zero-out-domain-fees.php'),
                     'reporting/ssl/provider-fees.php' => array('ssl', 'zero-out-ssl-fees.php'),
                     'reporting/hosting/provider-fees.php' => array('hosting', 'zero-out-hosting-fees.php')) as $page => $form) {
            $source = self::source($page);
            $this->assertStringContainsString("if (DomainMOD\\FeeNotes::canZeroOut(\$_SESSION)) {", $source, $page);
            $this->assertStringContainsString("->zeroOutForm('" . $form[0] . "', '/assets/" . $form[1] . "', \$all)", $source, $page);
            // The handler returns to the view the form was posted from
            $this->assertStringContainsString("/" . $page . "?all=' . ((\$_POST['all'] ?? '') === '1' ? '1' : '0');",
                self::source('assets/' . $form[1]), $form[1]);
            $this->assertStringNotContainsString('hidden from', $source, $page);
        }
        // never on a single provider's own fees page, where it would change other providers too
        foreach (array('assets/hosting-fees.php', 'assets/registrar-fees.php', 'assets/ssl-provider-fees.php') as $page) {
            $this->assertStringNotContainsString('zeroOutForm', self::source($page), $page);
        }
        $this->assertTrue(FeeNotes::canZeroOut(array('s_is_admin' => 1, 's_read_only' => '0')));
        $this->assertFalse(FeeNotes::canZeroOut(array('s_is_admin' => 0, 's_read_only' => '0')));
        $this->assertFalse(FeeNotes::canZeroOut(array('s_is_admin' => 1, 's_read_only' => '1')));

        // The form posts the token in its body, never in its address
        $form = $this->notes(false)->zeroOutForm('domain', '/assets/zero-out-domain-fees.php');
        $this->assertStringContainsString('<form method="post" action="/dm/assets/zero-out-domain-fees.php"', $form);
        $this->assertStringContainsString('type="hidden" name="' . \DomainMOD\Csrf::FIELD . '"', $form);
        $this->assertStringContainsString('Set All Missing Fees to 0', $form);
        $this->assertStringContainsString("Domains that already have a fee aren&#039;t changed.", $form);
        $this->assertStringContainsString('<input type="hidden" name="all" value="0">', $form);
        $this->assertStringContainsString('<input type="hidden" name="all" value="1">', $this->notes(false)->zeroOutForm('domain', '/assets/zero-out-domain-fees.php', '1'));
    }

    // The handlers do nothing on a GET (such as an old banner link with the token in it), and check the administrator
    // and write flags as the database has them now, never the session's
    public function testTheZeroOutHandlersArePostOnlyForAdministrators()
    {
        foreach (array('domain' => 'domain', 'ssl' => 'ssl', 'hosting' => 'hosting') as $file => $section) {
            $source = self::source('assets/zero-out-' . $file . '-fees.php');
            $post = strpos($source, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {");
            $flags = strpos($source, "if (\$system->authFlags()['admin'] !== 1 || \$system->authFlags()['read_only'] !== 0) {");
            $write = strpos($source, 'FeeAssign::repairMissing($pdo, \'' . $section . '\'');
            $this->assertNotFalse($post, $file);
            $this->assertNotFalse($flags, $file);
            $this->assertNotFalse($write, $file);
            $this->assertLessThan($flags, $post);
            $this->assertLessThan($write, $flags);
            $this->assertStringNotContainsString('readOnlyCheck(', $source, $file);
            $this->assertStringNotContainsString("s_redirect']", $source, $file);
            $this->assertStringContainsString("FeeAssign::recordCleared(\$history_op, '" . $section . "', \$repair['cleared'], \$pdo)", $source, $file);
        }
    }

    /*
     * Add Fee (a new fee, and "Use the Existing Fee") and Edit Fee record each dangling fee_id they clear as a change
     * from the deleted fee to the fee the item ends up with, as the zero-out pages do: recordCleared() is given $pdo and
     * runs after the fee is given out. They recorded "No fee", then gave the item a fee that was never recorded.
     */
    public function testTheFeePagesRecordTheReplacementForAClearedFeeId()
    {
        foreach (array('registrar-fee' => 'domain', 'ssl-provider-fee' => 'ssl', 'hosting-fee' => 'hosting') as $page => $section) {
            $add = self::source('assets/add/' . $page . '.php');
            $this->assertStringContainsString("FeeAssign::recordCleared(\$history_op, '" . $section . "', \$attached['cleared'], \$pdo);", $add, $page);

            // A new fee: cleared before the insert, recorded once the new fee is given out
            $clear = strpos($add, "\$cleared_fees = DomainMOD\\FeeAssign::clearDangling(\$pdo, '" . $section . "');");
            $assign = strpos($add, "DomainMOD\\FeeAssign::assignCaptured(\$pdo, '" . $section . "', \$new_fee_id, \$fee_group, \$timestamp);");
            $record = strpos($add, "DomainMOD\\FeeAssign::recordCleared(\$history_op, '" . $section . "', \$cleared_fees, \$pdo);");
            $this->assertNotFalse($clear, $page);
            $this->assertNotFalse($assign, $page);
            $this->assertNotFalse($record, $page);
            $this->assertLessThan($assign, $clear, $page);
            $this->assertLessThan($record, $assign, $page);
            $this->assertStringNotContainsString("recordCleared(\$history_op, '" . $section . "', DomainMOD\\FeeAssign::clearDangling(", $add, $page);

            $edit = self::source('assets/edit/' . $page . '.php');
            $this->assertStringContainsString("FeeAssign::recordCleared(\$history_op, '" . $section . "', DomainMOD\\FeeAssign::feeSaved(\$pdo, '" . $section . "', \$fee_id, \$timestamp), \$pdo);", $edit, $page);
        }
    }

    /*
     * Add Fee's new fee cleared dangling fee_ids (setting their cost to 0) before it captured costs, so an item in the
     * new fee's group was logged from 0, and neither it nor "Use the Existing Fee" captured a dangling item outside the
     * group, which lost its cost with no row. Every Add Fee capture now includes the dangling items
     * (FeeAssign::danglingScope()), and a new fee captures before it clears.
     */
    public function testAddFeeCapturesCostsBeforeItClearsDanglingFees()
    {
        foreach (array('registrar-fee' => 'domain', 'ssl-provider-fee' => 'ssl', 'hosting-fee' => 'hosting') as $page => $section) {
            $add = self::source('assets/add/' . $page . '.php');
            $scope = "DomainMOD\\FeeAssign::danglingScope('" . $section . "')";
            $this->assertSame(2, substr_count($add, $scope), $page . ': "Use the Existing Fee" and a new fee');

            // "Use the Existing Fee": captured before attach() clears
            $this->assertLessThan(strpos($add, "DomainMOD\\FeeAssign::attach("), strpos($add, $scope), $page);

            // A new fee: captured, then cleared, then the missing items fixed
            $clear = strpos($add, "\$cleared_fees = DomainMOD\\FeeAssign::clearDangling(\$pdo, '" . $section . "');");
            $capture = strrpos(substr($add, 0, $clear), "\$history_costs = \$history_op->captureCosts('" . $section . "', array(");
            $this->assertNotFalse($clear, $page);
            $this->assertNotFalse($capture, $page);
            // the new fee's own capture, not "Use the Existing Fee"'s earlier one
            $this->assertGreaterThan(strpos($add, "DomainMOD\\FeeAssign::attach("), $capture, $page);
            $this->assertNotFalse(strpos(substr($add, $capture, $clear - $capture), $scope), $page);
            $this->assertLessThan(strpos($add, "DomainMOD\\FeeAssign::captureMissing(\$pdo, '" . $section . "', \$fee_group);"), $clear, $page);
        }
    }

    // A registrar fee's messages name its TLD with the dot (".com"), as "Use the Existing Fee" does
    public function testTheRegistrarFeeMessagesShowTheTldWithItsDot()
    {
        $tld = "\$layout->ltr('.' . html_entity_decode(\$new_tld, ENT_QUOTES, 'UTF-8'))";
        $this->assertStringContainsString("sprintf(_('The fee for %s has been added.'),\n                    " . $tld . ")", self::source('assets/add/registrar-fee.php'));
        $this->assertStringContainsString("sprintf(_('The fee for %s has been updated.'),\n        " . $tld . ")", self::source('assets/edit/registrar-fee.php'));
        $this->assertSame('<bdi dir="ltr">.co.uk &amp; more</bdi>', (new Layout())->ltr('.' . html_entity_decode('co.uk &amp; more', ENT_QUOTES, 'UTF-8')));
    }

    /*
     * The 5.0.0 upgrade's fee reset captures the costs of each section's items with a deleted fee before it clears them
     * and compares them after, in its one Change History action, so a cleared item's old cost is recorded beside its
     * fee_id row. It's checked in the draft update block when it's there, and in the update file once the 5.0.0 block
     * is in it (the dev preview, and the version bump).
     */
    public function testTheUpgradesFeeResetRecordsTheOldCosts()
    {
        $step = "foreach (array('domain', 'ssl', 'hosting') as \$fee_section) {\n"
            . "            \$fee_history_costs = \$fee_history_op->captureCosts(\$fee_section, array(DomainMOD\\FeeAssign::danglingScope(\$fee_section)));\n"
            . "            DomainMOD\\FeeAssign::recordCleared(\$fee_history_op, \$fee_section, DomainMOD\\FeeAssign::clearDangling(\$pdo, \$fee_section));\n"
            . "            \$fee_history_op->compareCosts(\$fee_history_costs);\n"
            . "        }\n"
            . "        \$fee_history_op->finish();";
        $sources = array();
        $draft = self::root() . '/.data/release/v5.0.0/v5.0.0-db/update-block.php';
        if (is_file($draft)) $sources['the draft block'] = self::source('.data/release/v5.0.0/v5.0.0-db/update-block.php');
        $updates = self::source('_includes/updates/4.24.02-current.inc.php');
        $start = strpos($updates, "if (\$current_db_version === '4.27.0') {");
        if ($start !== false) $sources['the update file'] = substr($updates, $start);
        if (!$sources) $this->markTestSkipped('Neither the draft block nor the 5.0.0 update block is here');
        foreach ($sources as $name => $source) {
            $this->assertStringContainsString("start(DomainMOD\\ChangeHistory::SOURCE_UPGRADE, 0, 'fee_reset');\n        " . $step, $source, $name);
            // inside the upgrade's transaction, with no commit between its start and the step
            $begin = strrpos(substr($source, 0, strpos($source, $step)), '$pdo->beginTransaction();');
            $this->assertNotFalse($begin, $name);
            $this->assertStringNotContainsString('commit()', substr($source, $begin, strpos($source, $step) - $begin), $name);
        }
    }

    // Add Fee's "Use the Existing Fee" is a POST form, checked with the write flag from the database
    public function testUseTheExistingFeeIsAPostWithALiveWriteCheck()
    {
        foreach (array('registrar-fee' => 'domain', 'ssl-provider-fee' => 'ssl', 'hosting-fee' => 'hosting') as $page => $section) {
            $source = self::source('assets/add/' . $page . '.php');
            $attach = strpos($source, "if (\$_SERVER['REQUEST_METHOD'] == 'POST' && (\$_POST['attach_fee'] ?? '') === '1') {");
            $this->assertNotFalse($attach, $page);
            $check = strpos($source, "if ((int) (\$system->authFlags()['read_only'] ?? 1) !== 0) {", $attach);
            $write = strpos($source, "DomainMOD\\FeeAssign::attach(\$pdo, '" . $section . "', \$attach_fee_id, \$time->stamp())", $attach);
            $this->assertNotFalse($check, $page);
            $this->assertLessThan($write, $check);
            $this->assertStringContainsString('<form method="post" class="d-inline">', $source, $page);
            $this->assertStringContainsString("echo \$form->showInputHidden('attach_fee', '1');", $source, $page);
            // A fee deleted while the request waited for the lock is reported as gone, never as given to 0 items
            $this->assertMatchesRegularExpression("/if \\(\\\$attached === false\\) \\{\\s*\\\$_SESSION\\['s_message_danger'\\] \\.= _\\('That fee no longer exists\\.'\\)/",
                substr($source, $write), $page);
            $this->assertStringNotContainsString('$attached === false ? 0', $source, $page);
        }
        // The TLD is isolated on right-to-left pages, and the service type and billing term use the translated format
        $this->assertSame(2, substr_count(self::source('assets/add/registrar-fee.php'), "\$layout->ltr('.' . html_entity_decode(\$lookup_tld, ENT_QUOTES, 'UTF-8'))"));
        $this->assertSame(2, substr_count(self::source('assets/add/hosting-fee.php'), "sprintf(_('%1\$s (%2\$s)'), "));
    }

    /*
     * Every page and class that writes a domain's, SSL certificate's, or hosting service's fee_id goes through the
     * shared rules (DomainMOD\FeeAssign), apart from the ones listed here with why: past database updates and the IDN
     * migration's fee merge keep their own logic, item inserts take the fee FeeAssign picked, and the shared helper
     * itself writes them
     */
    const FEE_ID_WRITERS = array(
        'classes/DomainMOD/FeeAssign.php' => 'the shared rules themselves',
        'classes/DomainMOD/Maintenance.php' => "the IDN migration's fee merge and rebuild (normalizeIdnFees() and finishIdnUpgrade()), kept as they are",
        'classes/DomainMOD/DomainRefresh.php' => 'writes the fee FeeAssign::itemFee() picked (Domain::getFeeIdAndTotalCost())',
        'classes/DomainMOD/Domain.php' => 'addDomain() inserts the fee its callers picked through FeeAssign',
        'classes/DomainMOD/SslQueue.php' => 'inserts the fee FeeAssign::itemFee() picked',
        'classes/DomainMOD/SslBulk.php' => "writes the pair's most-used fee, or the certificate's own valid one (FeeAssign::itemFee())",
        'classes/DomainMOD/HostingLinkImport.php' => "the 4.27.0 database update's import of the old hosting links",
        'domains/add.php' => 'inserts the fee FeeAssign::itemFee() picked', 'domains/edit.php' => 'saves the fee FeeAssign::itemFee() picked',
        'ssl/add.php' => 'inserts the fee FeeAssign::itemFee() picked', 'ssl/edit.php' => 'saves the fee FeeAssign::itemFee() picked',
        'hosting/add.php' => 'inserts the fee FeeAssign::itemFee() picked', 'hosting/edit.php' => 'saves the fee FeeAssign::itemFee() picked',
        'queue/edit/index.php' => 'inserts no fee, then Maintenance::updateDomainFee() applies the shared rules',
        'bulk/main/index.php' => 'inserts the fee FeeAssign::itemFee() picked',
        'install/go.php' => 'the installation');

    public function testEveryFeeIdWriteGoesThroughTheSharedRules()
    {
        $writes = '/(UPDATE\s+`?(domains|ssl_certs|hosting_services)\b[^;]*?\bSET\b[^;]*?\bfee_id\s*=)|(INSERT\s+INTO\s+`?(domains|ssl_certs|hosting_services)\b\s*\([^)]*\bfee_id\b)|(SET\s+(hs\.|d\.|sslc\.)?fee_id\s*=)/si';
        $found = array();
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root(), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') continue;
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen(self::root()) + 1));
            foreach (array('_includes/updates/', 'vendor/', 'tests/', '.data/', 'theme/') as $folder) {
                if (strpos($path, $folder) === 0) continue 2;
            }
            if (preg_match($writes, file_get_contents($file->getPathname()))) $found[] = $path;
        }
        sort($found);
        $this->assertSame(array(), array_values(array_diff($found, array_keys(self::FEE_ID_WRITERS))),
            "fee_id writes that don't go through DomainMOD\\FeeAssign");
        // Every page that used to reassign fees by its own UPDATE now calls the shared rules
        foreach (array('assets/zero-out-domain-fees.php', 'assets/zero-out-ssl-fees.php', 'assets/zero-out-hosting-fees.php',
                     'assets/add/registrar-fee.php', 'assets/add/ssl-provider-fee.php', 'assets/add/hosting-fee.php',
                     'assets/edit/registrar-fee.php', 'assets/edit/ssl-provider-fee.php', 'assets/edit/hosting-fee.php',
                     'assets/edit/hosting-provider-account.php', 'assets/edit/registrar-account.php', 'assets/edit/ssl-provider-account.php',
                     'classes/DomainMOD/DomainAdd.php', 'classes/DomainMOD/RestoreRecovery.php') as $path) {
            $this->assertStringContainsString('FeeAssign::', self::source($path), $path);
        }
    }

    // The CSV importer gives a new domain the fee it just created, with that fee's cost, and clears a dangling fee_id
    // before creating one
    public function testTheCsvImporterPricesFromTheFeeItGives()
    {
        $source = self::source('classes/DomainMOD/DomainAdd.php');
        $clear = strpos($source, "FeeAssign::clearDangling(\$this->deeb->cnxx, 'domain')");
        $create = strpos($source, '$this->assets->createFee(');
        $price = strpos($source, "list(\$fee_id, \$total_cost) = FeeAssign::itemFee(\$this->deeb->cnxx, 'domain',");
        $this->assertNotFalse($clear);
        $this->assertLessThan($create, $clear);
        $this->assertGreaterThan($create, $price);
        $this->assertStringNotContainsString('getFeeIdAndTotalCost(', $source);
    }

    // Wording: nothing says an item without a fee is hidden any more
    public function testNothingSaysAnItemWithoutAFeeIsHidden()
    {
        foreach (array('classes/DomainMOD/FeeStatus.php', 'classes/DomainMOD/Dashboard.php', 'queue/ssl/index.php', 'queue/index.php',
                     'bulk/ssl/main/index.php', 'reporting/domains/registrar-fees.php', 'reporting/ssl/provider-fees.php') as $path) {
            $source = self::source($path);
            foreach (array('hidden from the', "won't appear", 'will not be visible', 'is hidden from') as $text) {
                $this->assertStringNotContainsString($text, $source, $path . ': ' . $text);
            }
        }
        $this->assertStringContainsString('Domains without a fee stay in your lists and are left out of cost totals until one is added.', self::source('classes/DomainMOD/Dashboard.php'));
    }

    // The At-Risk Domains lines' window counts include domains with no fee or rate, as the Domains list now shows them
    public function testTheAtRiskWindowCountsIncludeNoFeeDomains()
    {
        $source = self::source('reporting/domains/at-risk.php');
        $start = strpos($source, '$in_list = function ($key)');
        $this->assertNotFalse($start);
        $this->assertStringNotContainsString('has_fee', substr($source, $start, 300));
    }

    // The sign-in's missing-fee flags read the fee tables, so a fee table a part-way restore left out (a section
    // feeCleanup() skips) leaves the flags at 0 instead of stopping the sign-in
    public function testTheSignInSurvivesAMissingFeeTable()
    {
        $source = self::source('checks.php');
        $reset = strpos($source, "\$_SESSION['s_missing_ssl_fees'] = '0';");
        $try = strpos($source, 'try {', (int) $reset);
        $checks = strpos($source, "\$queryB->missingFees('ssl_certs')", (int) $try);
        $catch = strpos($source, '} catch (PDOException $e) {', (int) $checks);
        $this->assertNotFalse($reset);
        $this->assertNotFalse($try);
        $this->assertNotFalse($checks);
        $this->assertNotFalse($catch);
        $this->assertStringContainsString("error_log('DomainMOD: unable to check for missing fees at sign-in: '", substr($source, $catch, 300));
        $this->assertStringContainsString("missingFees('hosting_services')", substr($source, $checks, $catch - $checks));
    }

    // A restore's notices reach the sign-in page after a successful upload too
    public function testRestoreNoticesReachTheSignInPage()
    {
        $this->assertStringContainsString("\$_SESSION['s_restore_signin'] = array('danger' => array_values((array) (\$restore['notices'] ?? array())),", self::source('admin/backup/index.php'));
        $this->assertStringContainsString('$notices = array_merge($notices, self::feeCleanup($pdo));', self::source('classes/DomainMOD/RestoreRecovery.php'));
    }

    // An account or type change that leaves a certificate in its provider and type keeps its own valid fee, read from
    // its locked row (the preview's rows don't carry fee_id), even when another fee in the group is the most used
    public function testABulkAccountChangeKeepsACertificatesOwnValidFee()
    {
        $row = array('id' => 5, 'name' => 'a.example', 'domain_id' => 0, 'domain' => null, 'ssl_provider_id' => 1,
            'account_id' => 1, 'type_id' => 1, 'expiry_date' => '2030-01-01', 'active' => 1);
        $asset = array('id' => '8', 'username' => 'ops', 'ssl_provider_id' => '1', 'owner_id' => '9', 'provider_name' => 'Acme',
            'owner_name' => 'Owner');
        // FeeAssign asks the driver's name (MySQL here, so its reads are locking reads inside the transaction)
        $pdo = new class(array(
            'GET_LOCK' => array(array(array('got' => 1))),
            'FROM ssl_accounts' => array(array(array('id' => 8, 'username' => 'ops', 'ssl_provider_id' => 1, 'owner_id' => 9))),
            'FROM ssl_providers' => array(array(array('name' => 'Acme'))),
            'FROM owners' => array(array(array('name' => 'Owner'))),
            'FROM ssl_fees AS f' => array(array(array('id' => 31, 'total_cost' => '0.00'))),
            'SELECT fee_id FROM ssl_certs' => array(array(array('fee_id' => 40))),
            'WHERE id = :fee_id' => function ($sql, $params) {
                $fees = array(31 => array('id' => 31, 'ssl_provider_id' => 1, 'type_id' => 1, 'renewal_fee' => '0.00', 'misc_fee' => '0.00'),
                    40 => array('id' => 40, 'ssl_provider_id' => 1, 'type_id' => 1, 'renewal_fee' => '20.00', 'misc_fee' => '5.00'));
                return isset($fees[(int) $params['fee_id']]) ? array($fees[(int) $params['fee_id']]) : array();
            },
            'FORCE INDEX (PRIMARY)' => array(array($row)))) extends \DomainMOD\Tests\Support\RecordingPdo {
            public function getAttribute(int $attribute): mixed
            {
                return $attribute === \PDO::ATTR_DRIVER_NAME ? 'mysql' : null;
            }
        };
        $host_check = function () {
            return array('ok', '');
        };
        $preview = array('action' => 'CSA', 'values' => array('note' => '', 'date' => '', 'asset_id' => 8, 'custom_value' => ''),
            'asset' => $asset, 'rows' => array(5 => $row), 'order' => array(5), 'queued' => array());

        $result = (new \DomainMOD\SslBulk($pdo))->apply($preview, 1, '2026-11-26 12:00:00', '2026-11-26', $host_check, null,
            strtotime('2026-11-26 12:00:00'));

        $this->assertSame('done', $result[0]);
        $this->assertStringContainsString('FOR UPDATE', $pdo->statementsWith('SELECT fee_id FROM ssl_certs')[0]['sql']);
        $update = $pdo->statementsWith('UPDATE ssl_certs')[0]['params'];
        $this->assertSame(array(40, '25.00'), array($update['fee_id'], $update['total_cost']));
        $this->assertStringContainsString('LOCK IN SHARE MODE', $pdo->statementsWith('WHERE id = :fee_id')[0]['sql']);
    }

} //@formatter:on
