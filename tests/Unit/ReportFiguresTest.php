<?php
/**
 * /tests/Unit/ReportFiguresTest.php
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
//@formatter:off
namespace DomainMOD\Tests\Unit;

use DomainMOD\Layout;
use DomainMOD\ReportFigures;
use DomainMOD\Reporting;
use DomainMOD\Time;
use PHPUnit\Framework\TestCase;

/*
 * The Reporting page's and the Dashboard's figures (ReportFigures, Greg's choices, 2026-11-27) come from the same rows
 * and rules as the reports they open, so a figure always matches its report
 */
class ReportFiguresTest extends TestCase
{
    private $session;

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? null;
        $_SESSION['s_default_timezone'] = 'UTC';
        $_SESSION['s_user_id'] = 1;
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session ?? array();
    }

    private function pdo()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        return $pdo;
    }

    private function day($days)
    {
        return (new Time())->userTodayPlusDays($days);
    }

    private function domain($days, $autorenew = '1', $fee = true, $cost = 10.0)
    {
        return (object) array('expiry_date' => $this->day($days), 'autorenew' => $autorenew, 'has_fee' => $fee ? 1 : 0,
            'has_rate' => 1, 'converted_cost' => $cost);
    }

    private function cert($days, $fee = true, $cost = 20.0)
    {
        return (object) array('expiry_date' => $this->day($days), 'domain_id' => null, 'domain_active' => null,
            'domain_expiry_date' => null, 'has_fee' => $fee ? 1 : 0, 'has_rate' => 1, 'converted_cost' => $cost);
    }

    // Figures for domain and SSL rows handed over as the Dashboard does, without the hosting tables
    private function figures(array $domains, array $certs, $pdo = null)
    {
        $figures = new ReportFigures($pdo ?? $this->pdo(), new Reporting(), new Time(), 1, false);
        $figures->useRows('domains', $domains, $this->day(0));
        $figures->useRows('ssl', $certs, $this->day(0));
        return $figures;
    }

    public function testTheAtRiskCountsAreWhatTheAtRiskReportsList()
    {
        $domains = array($this->domain(-3), $this->domain(10, '0'), $this->domain(10), $this->domain(45, '0'));
        $certs = array($this->cert(-1), $this->cert(5), $this->cert(60));
        $reporting = new Reporting();
        $today = $this->day(0);
        $end = $this->day(Reporting::AT_RISK_DAYS);

        $counts = $this->figures($domains, $certs)->atRisk();

        $this->assertSame(array('domains', 'ssl'), array_keys($counts), 'no hosting before the hosting tables exist');
        $this->assertSame(count($reporting->atRiskDomains($domains, $today, $end)), $counts['domains']);
        $this->assertSame(2, $counts['domains'], 'the overdue domain and the one without auto-renewal');
        $this->assertSame(count($reporting->atRiskCerts($certs, $today, $end)), $counts['ssl']);
        $this->assertSame(2, $counts['ssl'], 'every certificate due in the window, overdue ones included');
        $this->assertSame(array('ssl' => 2), $this->figures($domains, $certs)->atRisk(array('ssl')), 'only the types asked for');
    }

    public function testTheUpcomingFiguresAreTheUpcomingRenewalsReportsThirtyDayTile()
    {
        $domains = array($this->domain(-3), $this->domain(1), $this->domain(30, '1', false), $this->domain(31),
            $this->domain(12, '1', true, 2.5));

        $upcoming = $this->figures($domains, array())->upcoming();

        // Today through 30 days ahead: not the overdue one or the one a day later, and the one with no fee is counted
        // but left out of the cost
        $this->assertSame(array('count' => 3, 'cost' => 12.5, 'missing' => 1), $upcoming['domains']);
        $this->assertSame(array('count' => 0, 'cost' => 0.0, 'missing' => 0), $upcoming['ssl']);
        $this->assertSame(ReportFigures::windowTotals($domains, $this->day(0), array(30 => $this->day(30)))[30],
            $upcoming['domains']);
    }

    public function testTheWindowTotalsCountEachWindowFromToday()
    {
        $rows = array($this->domain(-1), $this->domain(0), $this->domain(30), $this->domain(60, '1', false),
            $this->domain(90, '1', true, 5.0), $this->domain(91));

        $totals = ReportFigures::windowTotals($rows, $this->day(0),
            array(30 => $this->day(30), 60 => $this->day(60), 90 => $this->day(90)));

        $this->assertSame(array('count' => 2, 'cost' => 20.0, 'missing' => 0), $totals[30]);
        $this->assertSame(array('count' => 3, 'cost' => 20.0, 'missing' => 1), $totals[60]);
        $this->assertSame(array('count' => 4, 'cost' => 25.0, 'missing' => 1), $totals[90]);
    }

    public function testTheMissingFeesAreTheFeesReportsMissingFeesRows()
    {
        $pdo = $this->pdo();
        $pdo->exec("CREATE TABLE registrars (id INTEGER, name TEXT)");
        $pdo->exec("CREATE TABLE domains (id INTEGER, registrar_id INTEGER, tld TEXT, fee_id TEXT)");
        $pdo->exec("CREATE TABLE ssl_providers (id INTEGER, name TEXT)");
        $pdo->exec("CREATE TABLE ssl_cert_types (id INTEGER, type TEXT)");
        $pdo->exec("CREATE TABLE ssl_certs (id INTEGER, ssl_provider_id INTEGER, type_id INTEGER, fee_id TEXT)");
        $pdo->exec("INSERT INTO registrars VALUES (1, 'Alpha'), (2, 'Beta')");
        // Three domains with no fee on two registrar and TLD pairs, and one with a fee
        $pdo->exec("INSERT INTO domains VALUES (1, 1, 'com', '0'), (2, 1, 'com', '0'), (3, 2, 'net', '0'), (4, 2, 'org', '7')");
        $pdo->exec("INSERT INTO ssl_providers VALUES (1, 'Gamma')");
        $pdo->exec("INSERT INTO ssl_cert_types VALUES (1, 'Wildcard')");
        $pdo->exec("INSERT INTO ssl_certs VALUES (1, 1, 1, '3')");

        $figures = $this->figures(array(), array(), $pdo);
        $missing = $figures->missingFees();
        $items = $figures->missingItems();

        $this->assertSame(array('domains' => 2, 'ssl' => 0), $missing);
        $this->assertSame(count(ReportFigures::missingFeeRows($pdo, 'domains')), $missing['domains']);
        $this->assertSame(array('domains' => 3, 'ssl' => 0), $items);
        $this->assertSame(array(), ReportFigures::missingFeeRows($pdo, 'unknown'));
    }

    // Hosting's Missing Fees rows are per provider, service type, and billing term, while the Dashboard counts services
    public function testHostingMissingFeesCountEachBillingTermWhileItemsCountServices()
    {
        $pdo = $this->pdo();
        foreach (array("CREATE TABLE registrars (id INTEGER, name TEXT)",
            "CREATE TABLE domains (id INTEGER, registrar_id INTEGER, tld TEXT, fee_id TEXT)",
            "CREATE TABLE ssl_providers (id INTEGER, name TEXT)", "CREATE TABLE ssl_cert_types (id INTEGER, type TEXT)",
            "CREATE TABLE ssl_certs (id INTEGER, ssl_provider_id INTEGER, type_id INTEGER, fee_id TEXT)",
            "CREATE TABLE hosting (id INTEGER, name TEXT)", "CREATE TABLE hosting_types (id INTEGER, type TEXT)",
            "CREATE TABLE hosting_services (id INTEGER, hosting_id INTEGER, type_id INTEGER, billing_term INTEGER, fee_id TEXT)",
            "INSERT INTO hosting VALUES (1, 'Delta')", "INSERT INTO hosting_types VALUES (1, 'VPS')",
            // Two monthly services and one yearly one, all without a fee, at the same provider and type
            "INSERT INTO hosting_services VALUES (1, 1, 1, 1, '0'), (2, 1, 1, 1, '0'), (3, 1, 1, 12, '0')") as $sql) {
            $pdo->exec($sql);
        }
        $figures = new ReportFigures($pdo, new Reporting(), new Time(), 1, true);

        $this->assertSame(2, $figures->missingFees()['hosting']);
        $this->assertSame(count(ReportFigures::missingFeeRows($pdo, 'hosting')), $figures->missingFees()['hosting']);
        $this->assertSame(3, $figures->missingItems()['hosting']);
    }

    // Until the Data Warehouse's problems are counted, an installation with a server never gets Needs Attention's
    // all-clear
    public function testTheDataWarehouseCountsAsInUseOnlyWithAServer()
    {
        $pdo = $this->pdo();
        $this->assertFalse($this->figures(array(), array(), $pdo)->dataWarehouseInUse(), 'no table');
        $pdo->exec("CREATE TABLE dw_servers (id INTEGER)");
        $this->assertFalse($this->figures(array(), array(), $pdo)->dataWarehouseInUse(), 'no server');
        $pdo->exec("INSERT INTO dw_servers VALUES (1)");
        $this->assertTrue($this->figures(array(), array(), $pdo)->dataWarehouseInUse());
    }

    // On a very large installation the landing page leaves the savings figure out rather than read every domain
    public function testTheSavingsFigureIsLeftOutAboveTheDomainLimit()
    {
        $pdo = $this->pdo();
        $pdo->exec("CREATE TABLE domains (id INTEGER, active TEXT)");
        $pdo->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < " . (ReportFigures::SAVINGS_MAX_DOMAINS + 1) . ")
            INSERT INTO domains SELECT i, '1' FROM n");
        $this->assertNull($this->figures(array(), array(), $pdo)->tldSaving());
    }

    public function testTheFeesReportsReadTheirMissingFeesFromTheSharedQuery()
    {
        $root = dirname(__DIR__, 2);
        foreach (array('domains' => 'reporting/domains/registrar-fees.php', 'ssl' => 'reporting/ssl/provider-fees.php',
            'hosting' => 'reporting/hosting/provider-fees.php') as $type => $page) {
            $this->assertStringContainsString("\$missing_fees = DomainMOD\\ReportFigures::missingFeeRows(\$pdo, '" . $type . "');",
                file_get_contents($root . '/' . $page), $page);
        }
        foreach (array('reporting/domains/upcoming-renewals.php', 'reporting/ssl/upcoming-renewals.php') as $page) {
            $this->assertStringContainsString('$windows = DomainMOD\\ReportFigures::windowTotals($rows, $today, $window_ends);',
                file_get_contents($root . '/' . $page), $page);
        }
        $this->assertStringContainsString('$total_saving = DomainMOD\\ReportFigures::totalSaving($savings);',
            file_get_contents($root . '/reporting/domains/tld-pricing.php'));
    }

    public function testTheTotalSavingIsTheSumOfEveryDomainsSaving()
    {
        $this->assertSame(12.5, ReportFigures::totalSaving(array('rows' => array(array('saving' => 10.25), array('saving' => 2.25)))));
        $this->assertSame(0, ReportFigures::totalSaving(array('rows' => array())));
    }

    public function testAMenuLinkShowsItsFigureBeforeTheArrowAndSaysItToScreenReaders()
    {
        if (!defined('WEB_ROOT')) define('WEB_ROOT', '');
        $html = (new Layout())->landingLinks('Card', '', array(
            array('/a.php', 'Domains', 'At-Risk Domains', 'bi-a', array('text' => '3', 'spoken' => '3 at risk', 'tone' => 'alert')),
            array('/b.php', 'SSL', 'At-Risk SSL', 'bi-b', array('text' => 'None', 'spoken' => 'nothing at risk', 'tone' => 'none')),
            array('/c.php', 'TLDs', 'TLD Price Comparison', 'bi-c', array())), 'bi-x');

        $this->assertStringContainsString('<a href="/a.php" class="list-group-item list-group-item-action d-flex flex-wrap align-items-center gap-2 px-2 py-1">'
            . '<span class="d-inline-flex align-items-center gap-2"><i class="bi bi-a text-success" aria-hidden="true"></i><span>Domains</span></span>', $html);
        $this->assertStringContainsString('<span class="ms-auto d-inline-flex align-items-center gap-2"><span class="text-end text-danger-emphasis fw-semibold" aria-hidden="true">3</span>'
            . '<span class="visually-hidden">, 3 at risk</span><i class="bi bi-chevron-right small text-body-secondary" aria-hidden="true"></i></span>', $html);
        $this->assertStringContainsString('<span class="text-end text-body-secondary" aria-hidden="true">None</span>'
            . '<span class="visually-hidden">, nothing at risk</span>', $html);
        // A line without a figure keeps its arrow at the end
        $this->assertStringContainsString('(TLD Price Comparison)</span><i class="bi bi-chevron-right ms-auto small text-body-secondary"', $html);
    }

    public function testTheReportingPageShowsEachCardsFigures()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/reporting/index.php');
        foreach (array("\$with_figures(DomainMOD\\ReportTypes::menu('atrisk', \$hosting_available),",
            "DomainMOD\\ReportTypes::types('atrisk', \$hosting_available), \$at_risk_figure), 'bi-exclamation-triangle', 'danger');",
            "DomainMOD\\ReportTypes::types('renewals', \$hosting_available), \$upcoming_figure), 'bi-calendar-event', 'info');",
            "DomainMOD\\ReportTypes::types('fees', \$hosting_available), \$missing_figure), 'bi-cash-coin');",
            "round(\$tld_saving['total'], 2) > 0 ? array('text' => sprintf(_('Save %s a year'),",
            "\$attention_clear = array_sum(\$at_risk) === 0 && !\$figures->dataWarehouseInUse();",
            "if (\$upcoming[\$type]['missing'] > 0) return array('text' => number_format(\$count),",
            "\$tld_saving !== null && round(\$tld_saving['total'], 2) > 0 ? array(",
            "<?php echo _('Nothing needs attention right now.'); ?>") as $part) {
            $this->assertStringContainsString($part, $source, $part);
        }
        // Red is kept for the one urgent card (Greg's choice, 2026-11-27)
        $this->assertSame(1, substr_count($source, "'danger')"));
    }

} //@formatter:on
