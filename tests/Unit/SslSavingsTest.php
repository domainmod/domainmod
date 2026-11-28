<?php
/**
 * /tests/Unit/SslSavingsTest.php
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

use DomainMOD\Database;
use DomainMOD\ReportFigures;
use DomainMOD\Reporting;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Time;
use PHPUnit\Framework\TestCase;

/*
 * SSL Price Comparison's Potential Savings (Greg's choice, 2026-11-27), matching TLD Price Comparison's: each active
 * certificate's yearly saving at the cheapest provider for its type (Reporting::sslSavings(), from the certificates
 * sslPrices() reads), its % Saved, the export, the sorting, and the Reporting page's figure (ReportFigures::sslSaving())
 */
class SslSavingsTest extends TestCase
{
    private $session;

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? null;
        $_SESSION['s_user_id'] = 1;
        $_SESSION['s_default_timezone'] = 'UTC';
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session ?? array();
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, null);
    }

    private function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    private function fee($provider_id, $provider, $type_id, $renewal, $has_rate = 1)
    {
        return (object) array('ssl_provider_id' => $provider_id, 'ssl_provider_name' => $provider, 'type_id' => $type_id,
            'type' => 'Type ' . $type_id, 'has_rate' => $has_rate, 'price' => array('renewal' => $renewal, 'initial' => 0.0));
    }

    private function cert($id, $name, $type_id, $provider_id, $current, $has_fee = 1, $has_rate = 1)
    {
        return (object) array('id' => $id, 'name' => $name, 'type_id' => $type_id, 'type' => 'Type ' . $type_id,
            'ssl_provider_id' => $provider_id, 'ssl_provider_name' => 'Provider ' . $provider_id, 'has_fee' => $has_fee,
            'has_rate' => $has_rate, 'current_cost' => $current);
    }

    // An SQLite database that takes ListQuery::readInSnapshot()'s MySQL snapshot statements as a plain transaction,
    // counting the snapshots
    private function pdo()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new class('sqlite::memory:') extends \PDO {
            public $snapshots = 0;

            public function exec(string $statement): int|false
            {
                if (strpos($statement, 'SET TRANSACTION') === 0) return 0;
                if (strpos($statement, 'START TRANSACTION') === 0) {
                    $this->snapshots++;
                    return parent::exec('BEGIN');
                }
                return parent::exec($statement);
            }
        };
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        return $pdo;
    }

    private function useDatabase(\PDO $pdo)
    {
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, Instance::withoutConstructor(Database::class, array('cnxx' => $pdo)));
    }

    // Each certificate moves to the cheapest other provider for its type, only when that's cheaper than what it costs now
    public function testEachCertificateIsComparedWithTheCheapestOtherProviderForItsType()
    {
        $prices = array(
            'fees' => array($this->fee(1, 'Alpha SSL', 1, 50.0), $this->fee(2, 'Beta SSL', 1, 30.0), $this->fee(3, 'Gamma SSL', 1, 40.0)),
            'certificates' => array(
                $this->cert(1, 'a.example.com', 1, 1, 50.0),
                // At the cheapest provider already, so the next cheapest (Gamma) costs more, and there's no saving
                $this->cert(2, 'b.example.com', 1, 2, 30.0),
                $this->cert(3, 'c.example.com', 1, 3, 40.0),
            ),
        );

        $savings = (new Reporting())->sslSavings($prices);

        $this->assertSame(array('a.example.com', 'c.example.com'), array_map(function ($row) { return $row['cert']->name; }, $savings['rows']));
        $this->assertSame('Beta SSL', $savings['rows'][0]['destination']->ssl_provider_name);
        $this->assertEquals(50.0, $savings['rows'][0]['current']);
        $this->assertEquals(30.0, $savings['rows'][0]['destination_cost']);
        $this->assertEquals(20.0, $savings['rows'][0]['saving']);
        $this->assertEquals(10.0, $savings['rows'][1]['saving']);
        $this->assertSame(0, $savings['left_out']);
        $this->assertSame(1, $savings['types_compared']);
        $this->assertSame('40.0%', Reporting::savedShare($savings['rows'][0])['text']);
        $this->assertEquals(30.0, ReportFigures::totalSaving($savings));
    }

    // Only types with fees (with rates) at two or more providers are compared, so a fee with no rate doesn't count, and
    // nor does a second fee at the same provider
    public function testOnlyTypesWithTwoProvidersWithRatesAreCompared()
    {
        $prices = array(
            'fees' => array(
                $this->fee(1, 'Alpha SSL', 1, 50.0), $this->fee(2, 'Beta SSL', 1, 1.0, 0),
                $this->fee(1, 'Alpha SSL', 2, 50.0), $this->fee(1, 'Alpha SSL', 2, 10.0),
            ),
            'certificates' => array($this->cert(1, 'a.example.com', 1, 1, 50.0), $this->cert(2, 'b.example.com', 2, 1, 50.0),
                // A certificate on an uncompared type with no fee isn't counted as left out
                $this->cert(3, 'c.example.com', 2, 1, null, 0, 0)),
        );

        $savings = (new Reporting())->sslSavings($prices);

        $this->assertSame(array(), $savings['rows']);
        $this->assertSame(0, $savings['types_compared']);
        $this->assertSame(0, $savings['left_out']);
    }

    // A certificate on a compared type whose own fee is missing or has no rate is left out, and counted
    public function testCertificatesWithoutAFeeOrRateAreLeftOutAndCounted()
    {
        $prices = array(
            'fees' => array($this->fee(1, 'Alpha SSL', 1, 50.0), $this->fee(2, 'Beta SSL', 1, 30.0)),
            'certificates' => array(
                $this->cert(1, 'no-fee.example.com', 1, 1, null, 0, 0),
                $this->cert(2, 'no-rate.example.com', 1, 1, null, 1, 0),
                $this->cert(3, 'priced.example.com', 1, 1, 50.0),
            ),
        );

        $savings = (new Reporting())->sslSavings($prices);

        $this->assertSame(array('priced.example.com'), array_map(function ($row) { return $row['cert']->name; }, $savings['rows']));
        $this->assertSame(2, $savings['left_out']);
    }

    // The savings and the Reporting card's cutoff count the certificates TLD Price Comparison would: live ones, leaving
    // out expired (0) and status 10, as the SSL renewal and at-risk reports do
    public function testOnlyLiveCertificatesAreCompared()
    {
        $reporting = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Reporting.php');
        $this->assertStringContainsString("            WHERE sslc.active NOT IN ('0', '10')\n            ORDER BY sslc.name, sslc.id\");", $reporting);
        $figures = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/ReportFigures.php');
        $this->assertStringContainsString("            FROM ssl_certs\n            WHERE active NOT IN ('0', '10')\")->fetchColumn();\n        if (\$active > self::SAVINGS_MAX_CERTS) return null;", $figures);
    }

    // Prices are compared to the cent. Tied destinations go to the first provider by name, and a saving that rounds to
    // nothing isn't one.
    public function testPricesAreComparedToTheCentAndTiesGoToTheFirstName()
    {
        $prices = array(
            'fees' => array($this->fee(1, 'Zeta SSL', 1, 30.004), $this->fee(2, 'Alpha SSL', 1, 30.0), $this->fee(3, 'Own SSL', 1, 30.001)),
            'certificates' => array(
                $this->cert(1, 'a.example.com', 1, 3, 40.0),
                // 30.004 rounds to 30.00, the same as the cheapest, so there's nothing to save
                $this->cert(2, 'b.example.com', 1, 3, 30.004),
            ),
        );

        $savings = (new Reporting())->sslSavings($prices);

        $this->assertCount(1, $savings['rows']);
        $this->assertSame('Alpha SSL', $savings['rows'][0]['destination']->ssl_provider_name);
        $this->assertEquals(30.0, $savings['rows'][0]['destination_cost']);
    }

    // Sorted by saving (to the cent), largest first, then by name, then by id for certificates with the same name
    public function testTheRowsAreSortedBySavingThenNameThenId()
    {
        $prices = array(
            'fees' => array($this->fee(1, 'Alpha SSL', 1, 10.0), $this->fee(2, 'Beta SSL', 1, 100.0)),
            'certificates' => array(
                $this->cert(7, 'same.example.com', 1, 2, 50.0),
                $this->cert(3, 'same.example.com', 1, 2, 50.004),
                $this->cert(1, 'big.example.com', 1, 2, 100.0),
                $this->cert(2, 'another.example.com', 1, 2, 50.0),
            ),
        );

        $savings = (new Reporting())->sslSavings($prices);

        $this->assertSame(array(1, 2, 3, 7), array_map(function ($row) { return (int) $row['cert']->id; }, $savings['rows']));
    }

    // Prices without the certificates (as the overview's tests build them) give no savings, rather than an error
    public function testPricesWithoutCertificatesGiveNoSavings()
    {
        $savings = (new Reporting())->sslSavings(array('fees' => array($this->fee(1, 'Alpha SSL', 1, 10.0), $this->fee(2, 'Beta SSL', 1, 20.0)), 'certs' => array()));

        $this->assertSame(array('rows' => array(), 'left_out' => 0, 'types_compared' => 1), $savings);
    }

    // sslPrices() reads each active certificate with its own fee's renewal and misc fees in the user's currency, and
    // says when its fee is missing or has no rate (including a fee whose currency no longer exists)
    public function testSslPricesReadsEachActiveCertificatesCurrentCost()
    {
        $pdo = $this->pdo();
        foreach (array(
            "CREATE TABLE ssl_providers (id INTEGER, name TEXT)",
            "CREATE TABLE ssl_cert_types (id INTEGER, type TEXT)",
            "CREATE TABLE currencies (id INTEGER, currency TEXT)",
            "CREATE TABLE currency_conversions (id INTEGER, currency_id INTEGER, user_id INTEGER, conversion REAL)",
            "CREATE TABLE ssl_fees (id INTEGER, ssl_provider_id INTEGER, type_id INTEGER, initial_fee REAL, renewal_fee REAL, misc_fee REAL, currency_id INTEGER)",
            "CREATE TABLE ssl_certs (id INTEGER, name TEXT, ssl_provider_id INTEGER, type_id INTEGER, fee_id INTEGER, active INTEGER)",
            "INSERT INTO ssl_providers VALUES (1, 'Alpha SSL'), (2, 'Beta SSL')",
            "INSERT INTO ssl_cert_types VALUES (1, 'Wildcard')",
            "INSERT INTO currencies VALUES (1, 'USD'), (2, 'EUR')",
            // Euros convert at 2 for this user. Another user's rate for dollars doesn't count.
            "INSERT INTO currency_conversions VALUES (1, 2, 1, 2.0), (2, 1, 9, 1.0)",
            "INSERT INTO ssl_fees VALUES (1, 1, 1, 5.0, 40.0, 2.5, 2), (2, 2, 1, 5.0, 30.0, 0.0, 1), (3, 2, 1, 1.0, 1.0, 0.0, 99)",
            // Priced in euros, priced in dollars with no rate, a fee that no longer exists, a fee whose currency is gone,
            // and an expired certificate
            "INSERT INTO ssl_certs VALUES (1, 'euro.example.com', 1, 1, 1, 1), (2, 'dollar.example.com', 2, 1, 2, 1),
                (3, 'gone.example.com', 1, 1, 42, 1), (4, 'nocurrency.example.com', 2, 1, 3, 1), (5, 'expired.example.com', 1, 1, 1, 0)",
        ) as $sql) {
            $pdo->exec($sql);
        }
        $this->useDatabase($pdo);

        $certificates = array();
        foreach ((new Reporting())->sslPrices()['certificates'] as $cert) $certificates[$cert->name] = $cert;

        $this->assertSame(array('dollar.example.com', 'euro.example.com', 'gone.example.com', 'nocurrency.example.com'), array_keys($certificates));
        $this->assertEquals(85.0, $certificates['euro.example.com']->current_cost);
        $this->assertSame('Alpha SSL', $certificates['euro.example.com']->ssl_provider_name);
        $this->assertSame('Wildcard', $certificates['euro.example.com']->type);
        $this->assertEquals(array(1, 1), array($certificates['euro.example.com']->has_fee, $certificates['euro.example.com']->has_rate));
        $this->assertEquals(array(1, 0), array($certificates['dollar.example.com']->has_fee, $certificates['dollar.example.com']->has_rate));
        $this->assertEquals(array(0, 0), array($certificates['gone.example.com']->has_fee, $certificates['gone.example.com']->has_rate));
        $this->assertEquals(array(1, 0), array($certificates['nocurrency.example.com']->has_fee, $certificates['nocurrency.example.com']->has_rate));
    }

    // The Reporting page's figure: how many certificates could move and the yearly total, from the same rows the report
    // reads, or none above SAVINGS_MAX_CERTS active certificates
    public function testTheReportingFigureMatchesTheReport()
    {
        $pdo = $this->pdo();
        foreach (array(
            "CREATE TABLE ssl_providers (id INTEGER, name TEXT)",
            "CREATE TABLE ssl_cert_types (id INTEGER, type TEXT)",
            "CREATE TABLE currencies (id INTEGER, currency TEXT)",
            "CREATE TABLE currency_conversions (id INTEGER, currency_id INTEGER, user_id INTEGER, conversion REAL)",
            "CREATE TABLE ssl_fees (id INTEGER, ssl_provider_id INTEGER, type_id INTEGER, initial_fee REAL, renewal_fee REAL, misc_fee REAL, currency_id INTEGER)",
            "CREATE TABLE ssl_certs (id INTEGER, name TEXT, ssl_provider_id INTEGER, type_id INTEGER, fee_id INTEGER, active INTEGER)",
            "INSERT INTO ssl_providers VALUES (1, 'Alpha SSL'), (2, 'Beta SSL')",
            "INSERT INTO ssl_cert_types VALUES (1, 'Wildcard')",
            "INSERT INTO currencies VALUES (1, 'USD')",
            "INSERT INTO currency_conversions VALUES (1, 1, 1, 1.0)",
            "INSERT INTO ssl_fees VALUES (1, 1, 1, 0.0, 40.0, 0.0, 1), (2, 2, 1, 0.0, 25.5, 0.0, 1)",
            "INSERT INTO ssl_certs VALUES (1, 'a.example.com', 1, 1, 1, 1), (2, 'b.example.com', 1, 1, 1, 1), (3, 'c.example.com', 2, 1, 2, 1)",
        ) as $sql) {
            $pdo->exec($sql);
        }
        $this->useDatabase($pdo);
        $figures = new ReportFigures($pdo, new Reporting(), new Time(), 1, false);

        $saving = $figures->sslSaving();
        $this->assertSame(2, $saving['count']);
        $this->assertEquals(29.0, $saving['total']);
        // The fees and the certificates are read in one snapshot, as the report reads them
        $this->assertSame(1, $pdo->snapshots);

        $pdo->exec("WITH RECURSIVE n(i) AS (SELECT 10 UNION ALL SELECT i + 1 FROM n WHERE i < " . (ReportFigures::SAVINGS_MAX_CERTS + 10) . ")
            INSERT INTO ssl_certs SELECT i, 'x', 1, 1, 1, 1 FROM n");
        $this->assertNull($figures->sslSaving());
    }

    // The page reads the fees and the certificates once, works out the savings and their total from them, and shows the
    // tiles, the table (its columns in TLD Price Comparison's order, with % Saved after Yearly Saving), and the notes
    public function testThePageShowsThePotentialSavings()
    {
        $page = $this->source('reporting/ssl/ssl-pricing.php');
        foreach (array(
            '$savings = $reporting->sslSavings($prices);',
            '$total_saving = DomainMOD\\ReportFigures::totalSaving($savings);',
            "echo \$dashboard->displayPanel(_('Potential Yearly Savings'), count(\$savings['rows']), 'success', 'bi-piggy-bank', '/reporting/ssl/ssl-pricing.php?' . \$query_string(array()) . '#savings', _('SSL Price Comparison'), \$money(\$total_saving));",
            "echo \$dashboard->displayPanel(_('Certificate Types Compared'), \$savings['types_compared'],",
            '<h2 class="h4 mt-5" id="savings"><?php echo _(\'Potential Savings\'); ?></h2>',
            '<table id="<?php echo $slug; ?>-savings" class="<?php echo $datatable_class; ?>">',
            '<td><a href="<?php echo WEB_ROOT; ?>/ssl/edit.php?sslcid=<?php echo (int) $row[\'cert\']->id; ?>"><?php echo $row[\'cert\']->name; ?></a></td>',
            '<td data-order="<?php echo round($row[\'saving\'], 2); ?>"><?php echo $money($row[\'saving\']); ?></td>',
            "<td data-order=\"<?php echo \$saved['order']; ?>\"><?php echo \$layout->ltr(\$saved['text']); ?></td>",
            "echo '<p>' . _('No savings found among the SSL certificates that could be compared.') . '</p>';",
            "if (\$savings['left_out'] > 0) { ?>",
            '<p class="small text-body-secondary"><?php echo $savings_note; ?></p>',
        ) as $part) {
            $this->assertStringContainsString($part, $page, $part);
        }
        $headings = array('SSL Certificate', 'Certificate Type', 'Current Provider', 'Current Yearly Price', 'Cheapest Provider',
            'Cheapest Yearly Price', 'Yearly Saving', '% Saved');
        $table = substr($page, strpos($page, '-savings" class='));
        preg_match_all("#<th><\\?php echo _\\('([^']+)'\\); \\?></th>#", substr($table, 0, strpos($table, '</thead>')), $found);
        $this->assertSame($headings, $found[1]);
        // The tiles come before the overview, and the savings after the comparison
        $this->assertLessThan(strpos($page, 'id="overview"'), strpos($page, '$dashboard->displayPanel('));
        $this->assertLessThan(strpos($page, 'id="savings"'), strpos($page, '<div id="ssl-compare">'));
    }

    // The export has a Potential Savings section after the certificate types, with the total and every row's columns
    public function testTheExportHasThePotentialSavings()
    {
        $page = $this->source('reporting/ssl/ssl-pricing.php');
        $export = substr($page, strpos($page, 'if ($export_data === 1'), strpos($page, '$export->closeFile(') - strpos($page, 'if ($export_data === 1'));
        $this->assertStringContainsString("\$row_contents = array(_('Total Yearly Saving') . ':', \$money(\$total_saving));", $export);
        $this->assertStringContainsString("        _('SSL Certificate'),\n        _('Certificate Type'),\n        _('Current Provider'),\n        _('Current Yearly Price'),\n"
            . "        _('Cheapest Provider'),\n        _('Cheapest Yearly Price'),\n        _('Yearly Saving'),\n        _('% Saved')", $export);
        $this->assertStringContainsString("            \$money(\$row['saving']),\n            DomainMOD\\Reporting::savedShare(\$row)['text']", $export);
        $this->assertLessThan(strpos($export, "array(_('Potential Savings'))"), strpos($export, "array(_('Certificate Types'))"));
        $this->assertLessThan(strpos($export, 'if ($selected) {'), strpos($export, "array(_('Potential Savings'))"));
    }

    // The savings table pages and sorts like the overview, opening with the largest saving first, and the overview and
    // savings tables each name their paging
    public function testTheSavingsTableSortsLargestSavingFirst()
    {
        $settings = $this->source('_includes/settings/reporting-ssl-pricing.inc.php');
        $savings = substr($settings, strpos($settings, "domainmodTable(\\'#' . \$slug . '-savings\\', {"));
        $savings = substr($savings, 0, strpos($savings, '});'));
        $this->assertStringContainsString('"order": [[ 6, "desc" ]],', $savings);
        $this->assertStringContainsString('"paging": true,', $savings);
        $this->assertStringContainsString("sprintf(_('Pages of %s'), _('Potential Savings'))", $savings);
    }

    // The Reporting page's SSL Price Comparison line shows the saving, as the TLD line does
    public function testTheReportingCardShowsTheSslSaving()
    {
        $source = $this->source('reporting/index.php');
        $this->assertStringContainsString('$ssl_saving = $figures->sslSaving();', $source);
        $this->assertStringContainsString("\$ssl_saving !== null && round(\$ssl_saving['total'], 2) > 0 ? array('text' => sprintf(_('Save %s a year'), \$money(\$ssl_saving['total'])),", $source);
        $this->assertStringContainsString("_('The cheapest registrar for each TLD and the cheapest provider for each SSL certificate type, with potential savings')", $source);
    }

} //@formatter:on
