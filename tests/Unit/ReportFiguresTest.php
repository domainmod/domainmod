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

use DomainMOD\CombinedCostReport;
use DomainMOD\CostReport;
use DomainMOD\Currency;
use DomainMOD\DomainInvesting;
use DomainMOD\DomainLedger;
use DomainMOD\Layout;
use DomainMOD\ReportFigures;
use DomainMOD\Reporting;
use DomainMOD\ReportTypes;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Tests\Support\UnconnectedDatabase;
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
        DomainInvesting::resetAvailable();
        DomainLedger::resetAvailable();
        UnconnectedDatabase::remove();
    }

    private function pdo()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        return $pdo;
    }

    // An SQLite database that takes ListQuery::readInSnapshot()'s MySQL snapshot statements as a plain transaction,
    // counting the snapshots (as SslSavingsTest's does)
    private function snapshotPdo()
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

    /*
     * The tables the cost reports read at their default groupings (Registrar, Provider, and All Costs' Category), with
     * the hosting tables when $hosting is true. User 1 has a rate for currencies 1 (1.0) and 2 (0.5), and none for 3.
     */
    private function costDatabase($hosting)
    {
        $pdo = $this->snapshotPdo();
        $item = 'id INTEGER, fee_id INTEGER, total_cost REAL, active TEXT, expiry_date TEXT, account_id INTEGER, owner_id INTEGER, cat_id INTEGER';
        $tables = array(
            "CREATE TABLE domains (" . $item . ", registrar_id INTEGER)",
            "CREATE TABLE ssl_certs (" . $item . ", ssl_provider_id INTEGER)",
            "CREATE TABLE fees (id INTEGER, currency_id INTEGER)", "CREATE TABLE ssl_fees (id INTEGER, currency_id INTEGER)",
            "CREATE TABLE currencies (id INTEGER)",
            "CREATE TABLE currency_conversions (currency_id INTEGER, user_id INTEGER, conversion REAL)",
            "CREATE TABLE registrars (id INTEGER)", "CREATE TABLE registrar_accounts (id INTEGER)",
            "CREATE TABLE ssl_providers (id INTEGER)", "CREATE TABLE ssl_accounts (id INTEGER)",
            "CREATE TABLE owners (id INTEGER)", "CREATE TABLE categories (id INTEGER)",
            "INSERT INTO currencies VALUES (1), (2), (3)",
            "INSERT INTO currency_conversions VALUES (1, 1, 1.0), (2, 1, 0.5), (3, 2, 1.0)",
            "INSERT INTO fees VALUES (1, 1), (2, 2), (3, 3)", "INSERT INTO ssl_fees VALUES (1, 1)",
            "INSERT INTO registrars VALUES (1)", "INSERT INTO registrar_accounts VALUES (1)",
            "INSERT INTO ssl_providers VALUES (1)", "INSERT INTO ssl_accounts VALUES (1)",
            "INSERT INTO owners VALUES (1)", "INSERT INTO categories VALUES (1)",
            // 10 and 20 at a rate of 0.5, then one with no fee, one whose fee's currency has no rate for user 1, one
            // that's sold (left out of every cost report), and one whose category no longer exists, which the
            // Registrar report counts and All Costs' Category doesn't
            "INSERT INTO domains VALUES (1, 1, 10.0, '1', '2027-01-10', 1, 1, 1, 1), (2, 2, 20.0, '1', '2027-02-10', 1, 1, 1, 1),
                (3, 0, 15.0, '1', '2027-03-10', 1, 1, 1, 1), (4, 3, 15.0, '1', '2027-03-10', 1, 1, 1, 1),
                (5, 1, 99.0, '10', '2027-03-10', 1, 1, 1, 1), (6, 1, 5.0, '1', '2027-04-10', 1, 1, 99, 1)",
            "INSERT INTO ssl_certs VALUES (1, 1, 30.0, '1', '2027-01-10', 1, 1, 1, 1), (2, 0, 40.0, '1', '2027-01-10', 1, 1, 1, 1)");
        if ($hosting) {
            $tables = array_merge($tables, array(
                "CREATE TABLE hosting_services (" . $item . ", hosting_id INTEGER, billing_term INTEGER)",
                "CREATE TABLE hosting_fees (id INTEGER, currency_id INTEGER)", "CREATE TABLE hosting (id INTEGER)",
                "CREATE TABLE hosting_provider_accounts (id INTEGER)",
                "INSERT INTO hosting_fees VALUES (1, 1)", "INSERT INTO hosting VALUES (1)",
                "INSERT INTO hosting_provider_accounts VALUES (1)",
                // 10 a month (120 a year), 50 a year, and one with a billing term DomainMOD doesn't know, left out
                "INSERT INTO hosting_services VALUES (1, 1, 10.0, '1', '2027-01-10', 1, 1, 1, 1, 1),
                    (2, 1, 50.0, '1', '2027-01-10', 1, 1, 1, 1, 12), (3, 1, 70.0, '1', '2027-01-10', 1, 1, 1, 1, 5)"));
        }
        foreach ($tables as $sql) $pdo->exec($sql);
        return $pdo;
    }

    // What the cost reports show as they open, from CostReport's and CombinedCostReport's own totals
    private function reportTotals(\PDO $pdo, array $types)
    {
        $report = new CostReport($pdo, 1);
        $combined = (new CombinedCostReport($report, $types))->totals('category');
        $totals = array('all' => array($combined['total'], $combined['count']));
        foreach ($types as $type) {
            $row = $report->totals($type, CostReport::grouping($type, ''), '', '');
            $totals[$type] = array((float) $row->grand_total, (int) $row->number_total);
        }
        return $totals;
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

    // Each type's reasons, as the At-Risk reports' tiles count them, with what's due within 3 days marked soon, and the
    // domains that renew as normal in the same 30 days (Greg's choices, 2026-11-27)
    public function testTheAtRiskReasonsAreWhatTheReportsTilesCount()
    {
        $locked_off = $this->domain(2, '0');
        $locked_off->transfer_lock = \DomainMOD\DomainStatus::LOCK_OFF;
        $locked_off->registry_problem = 0;
        $fine = $this->domain(20);
        $fine->transfer_lock = \DomainMOD\DomainStatus::LOCK_ON;
        $fine->registry_problem = 0;
        $overdue = $this->domain(-3);
        $overdue->transfer_lock = \DomainMOD\DomainStatus::LOCK_ON;
        $overdue->registry_problem = 0;
        $late = $this->domain(10, '0');
        $late->transfer_lock = \DomainMOD\DomainStatus::LOCK_ON;
        $late->registry_problem = 0;
        $today_due = $this->domain(0);
        $today_due->transfer_lock = \DomainMOD\DomainStatus::LOCK_ON;
        $today_due->registry_problem = 0;
        // Due exactly 3 days out is still within 3 days, and day 4 isn't
        $day_three = $this->domain(3, '0');
        $day_three->transfer_lock = \DomainMOD\DomainStatus::LOCK_ON;
        $day_three->registry_problem = 0;
        $day_four = $this->domain(4, '0');
        $day_four->transfer_lock = \DomainMOD\DomainStatus::LOCK_ON;
        $day_four->registry_problem = 0;
        // Healthy renewals on the window's last day and the day after it
        $day_thirty = $this->domain(30);
        $day_thirty->transfer_lock = \DomainMOD\DomainStatus::LOCK_ON;
        $day_thirty->registry_problem = 0;
        $day_thirty_one = $this->domain(31);
        $day_thirty_one->transfer_lock = \DomainMOD\DomainStatus::LOCK_ON;
        $day_thirty_one->registry_problem = 0;
        $domains = array($overdue, $locked_off, $late, $fine, $today_due, $day_three, $day_four, $day_thirty, $day_thirty_one);
        $certs = array($this->cert(-1), $this->cert(3), $this->cert(4), $this->cert(20, false));

        $figures = $this->figures($domains, $certs);
        $reasons = $figures->atRiskReasons();

        // A domain due in 3 days with auto-renewal on (today_due) still isn't at risk, so soon only marks listed ones
        $this->assertSame(array('overdue' => 1, 'soon' => 2, 'autorenew' => 4, 'lock' => 1), $reasons['domains']);
        $this->assertSame(array('overdue' => 1, 'soon' => 1, 'expiring' => 3, 'nofee' => 1), $reasons['ssl']);
        $this->assertSame(5, $figures->atRisk()['domains']);
        // The domains due today, in 20 days, and in 30 days, with auto-renewal on, renew as normal, and day 31 is outside
        $this->assertSame(3, $figures->renewingNormally('domains'));
        $this->assertSame(0, $figures->renewingNormally('ssl'), 'every certificate in the window is at risk');
        // The report's own rule gives the same reasons
        $soon_end = $this->day(Reporting::DUE_SOON_DAYS);
        $this->assertSame(array('soon', 'autorenew', 'lock'), Reporting::atRiskDomainReasons($locked_off, $this->day(0), $soon_end));
        $this->assertSame(array('autorenew'), Reporting::atRiskDomainReasons($late, $this->day(0), $soon_end));
        $this->assertSame(array('overdue'), Reporting::atRiskDomainReasons($overdue, $this->day(0), $soon_end));
    }

    // Hosting's at-risk rule marks a listed service due within 3 days, never adds one, and the services that
    // auto-renew with a fee in the window renew as normal
    public function testHostingMarksSoonOnlyOnListedServices()
    {
        $today = $this->day(0);
        $service = function ($days, $autorenew) {
            return (object) array('expiry_date' => $this->day($days), 'autorenew' => $autorenew, 'active' => '1',
                'billing_term' => 12, 'has_fee' => 1, 'has_rate' => 1, 'converted_cost' => 5.0);
        };
        $rows = array($service(1, '0'), $service(2, '1'), $service(3, '0'), $service(4, '0'), $service(15, '0'), $service(25, '1'));
        $listed = \DomainMOD\HostingReport::atRisk($rows, $today, $this->day(30), $this->day(Reporting::DUE_SOON_DAYS));
        $this->assertCount(4, $listed);
        $this->assertSame(array('soon', 'expiring'), $listed[0]->reasons);
        $this->assertSame(array('soon', 'expiring'), $listed[1]->reasons, 'due exactly 3 days out');
        $this->assertSame(array('expiring'), $listed[2]->reasons, 'day 4');
        $this->assertSame(array('expiring'), $listed[3]->reasons);

        $figures = new ReportFigures($this->pdo(), new Reporting(), new Time(), 1, true);
        $unknown_term = $service(20, '1');
        $unknown_term->billing_term = 7;
        $figures->useRows('hosting', array($service(1, '0'), $service(2, '1'), $service(15, '0'), $service(25, '1'), $unknown_term,
            $service(30, '1'), $service(31, '1')), $today);
        // A billing term DomainMOD doesn't know isn't on Upcoming Renewals, so it isn't counted, and day 31 is outside
        $this->assertSame(3, $figures->renewingNormally('hosting'));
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

    // The Reporting page's All line (Greg's choices, 2026-12-04) is every type's 30-day tile added together, with and
    // without hosting, and it's the All Renewals report's own 30-day tile for the same dates and saved rates, a hosting
    // renewal projected for exactly day 30 included
    public function testTheUpcomingAllFigureIsTheAllRenewalsReportsThirtyDayTile()
    {
        $today = $this->day(0);
        $cert = function ($days, $fee = true, $cost = 20.0) {
            $row = $this->cert($days, $fee, $cost);
            $row->order_expiry_date = '1970-01-01';
            $row->renewal_date = $row->expiry_date;
            $row->next_date = $row->expiry_date;
            return $row;
        };
        $service = function ($days, $term, $cost, $fee = 1) {
            $date = $this->day($days);
            return (object) array('id' => $days, 'name' => 's' . $days, 'expiry_date' => $date, 'billing_term' => $term,
                'renewal_day' => (int) substr($date, 8, 2), 'autorenew' => '1', 'active' => '1', 'has_fee' => $fee,
                'has_rate' => 1, 'converted_cost' => $cost);
        };
        $domains = array($this->domain(-3), $this->domain(1), $this->domain(30, '1', false), $this->domain(12, '1', true, 2.5));
        $certs = array($cert(-1), $cert(5, true, 7.25), $cert(31));
        $services = array($service(30, 12, 40.0), $service(-2, 1, 3.0), $service(10, 1, 6.0, 0), $service(31, 12, 9.0));

        foreach (array(false, true) as $hosting) {
            $figures = new ReportFigures($this->pdo(), new Reporting(), new Time(), 1, $hosting);
            $figures->useRows('domains', $domains, $today);
            $figures->useRows('ssl', $certs, $today);
            if ($hosting) $figures->useRows('hosting', $services, $today);
            $upcoming = $figures->upcoming();

            $types = $hosting ? array('domains', 'hosting', 'ssl') : array('domains', 'ssl');
            $this->assertSame(array_merge(array('all'), $types), array_keys($upcoming), 'All first');
            foreach (array('count', 'missing') as $key) {
                $this->assertSame(array_sum(array_column(array_intersect_key($upcoming, array_flip($types)), $key)), $upcoming['all'][$key], $key);
            }
            $this->assertSame(array_sum(array_column(array_intersect_key($upcoming, array_flip($types)), 'cost')),
                $upcoming['all']['cost']);

            $report = new \DomainMOD\CombinedRenewalReport($this->pdo(), new Reporting(), new Time(), 1, $hosting);
            $report->useRows('domains', $domains);
            $report->useRows('ssl', $certs);
            if ($hosting) $report->useRows('hosting', $services);
            $tile = $report->read($today, $today)['tiles'][ReportFigures::UPCOMING_DAYS]['total'];
            $this->assertSame($tile['count'], $upcoming['all']['count'], $hosting ? 'with hosting' : 'without hosting');
            $this->assertSame($tile['missing'], $upcoming['all']['missing']);
            $this->assertSame($tile['cost'], $upcoming['all']['cost']);
        }
        // With hosting: the domains due on days 1, 12, and 30, the certificate on day 5, and the yearly service on day 30,
        // the monthly one's renewals on days 10 and 40 (one in the window, without a fee), and the overdue monthly one's
        // next renewal
        $this->assertSame(7, $upcoming['all']['count']);
        $this->assertSame(2, $upcoming['all']['missing']);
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
        $pdo->exec("CREATE TABLE fees (id INTEGER)");
        $pdo->exec("CREATE TABLE ssl_fees (id INTEGER)");
        $pdo->exec("INSERT INTO registrars VALUES (1, 'Alpha'), (2, 'Beta')");
        // Three domains with no fee on two registrar and TLD pairs, one with a fee, and two whose fee no longer exists
        // (one on a pair that already has a domain with no fee, so it's still one missing fee there)
        $pdo->exec("INSERT INTO domains VALUES (1, 1, 'com', '0'), (2, 1, 'com', '0'), (3, 2, 'net', '0'), (4, 2, 'org', '7'),
            (5, 2, 'net', '42'), (6, 1, 'biz', '43')");
        $pdo->exec("INSERT INTO fees VALUES (7)");
        $pdo->exec("INSERT INTO ssl_providers VALUES (1, 'Gamma')");
        $pdo->exec("INSERT INTO ssl_cert_types VALUES (1, 'Wildcard')");
        $pdo->exec("INSERT INTO ssl_certs VALUES (1, 1, 1, '3')");
        $pdo->exec("INSERT INTO ssl_fees VALUES (3)");

        $figures = $this->figures(array(), array(), $pdo);
        $missing = $figures->missingFees();
        $items = $figures->missingItems();

        // A fee_id whose fee is gone counts as missing, as the lists' "No fee" does (see FeeAssign::missingSql()): the
        // fee groups (Alpha .biz, Alpha .com, Beta .net) and the items (five) both include it
        $this->assertSame(array('domains' => 3, 'ssl' => 0), $missing);
        $this->assertSame(count(ReportFigures::missingFeeRows($pdo, 'domains')), $missing['domains']);
        $this->assertSame(array('domains' => 5, 'ssl' => 0), $items);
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
            "CREATE TABLE fees (id INTEGER)", "CREATE TABLE ssl_fees (id INTEGER)", "CREATE TABLE hosting_fees (id INTEGER)",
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
        $this->assertStringContainsString('$windows = DomainMOD\\ReportFigures::windowTotals($rows, $today, $window_ends);',
            file_get_contents($root . '/reporting/domains/upcoming-renewals.php'));
        // SSL certificates by their renewal date (see SslOrderDate)
        $this->assertStringContainsString("\$windows = DomainMOD\\ReportFigures::windowTotals(\$rows, \$today, \$window_ends, 'renewal_date');",
            file_get_contents($root . '/reporting/ssl/upcoming-renewals.php'));
        $this->assertStringContainsString('$total_saving = DomainMOD\\ReportFigures::totalSaving($savings);',
            file_get_contents($root . '/reporting/domains/tld-pricing.php'));
    }

    public function testTheTotalSavingIsTheSumOfEveryDomainsSaving()
    {
        $this->assertSame(12.5, ReportFigures::totalSaving(array('rows' => array(array('saving' => 10.25), array('saving' => 2.25)))));
        $this->assertSame(0, ReportFigures::totalSaving(array('rows' => array())));
    }

    // The Total Costs card's figures (Greg's choice, 2026-11-27) are the totals each cost report opens with: its default
    // grouping and every date, leaving out what has no fee or no rate, as the report's own total does
    public function testTheCostTotalsAreWhatEachCostReportTotals()
    {
        $pdo = $this->costDatabase(true);
        $figures = new ReportFigures($pdo, new Reporting(), new Time(), 1, true);

        $totals = $figures->costTotals();

        $this->assertSame(1, $pdo->snapshots, 'read in one snapshot');
        $this->assertSame(array('all', 'domains', 'hosting', 'ssl'), array_keys($totals));
        foreach ($this->reportTotals($pdo, array('domains', 'hosting', 'ssl')) as $type => $report) {
            $this->assertEqualsWithDelta($report[0], $totals[$type]['total'], 0.000001, $type);
            $this->assertSame($report[1], $totals[$type]['count'], $type);
        }
        $this->assertEqualsWithDelta(25.0, $totals['domains']['total'], 0.000001, 'the Registrar report counts a domain whose category is gone');
        $this->assertSame(3, $totals['domains']['count']);
        $this->assertSame(2, $totals['domains']['left_out'], 'the domain with no fee and the one with no rate');
        $this->assertEqualsWithDelta(170.0, $totals['hosting']['total'], 0.000001, 'yearly figures');
        $this->assertSame(0, $totals['hosting']['left_out'], 'a billing term DomainMOD doesn\'t know isn\'t costed or counted');
        $this->assertEqualsWithDelta(30.0, $totals['ssl']['total'], 0.000001);
        $this->assertSame(1, $totals['ssl']['left_out']);
        // All Costs opens at Category, which leaves out the domain whose category is gone, so its total isn't the
        // types' totals added up
        $this->assertEqualsWithDelta(220.0, $totals['all']['total'], 0.000001);
        $this->assertSame(5, $totals['all']['count']);
        $this->assertSame(3, $totals['all']['left_out']);
    }

    public function testTheCostTotalsLeaveOutHostingUntilTheHostingTablesExist()
    {
        $pdo = $this->costDatabase(false);
        $totals = (new ReportFigures($pdo, new Reporting(), new Time(), 1, false))->costTotals();

        $this->assertSame(array('all', 'domains', 'ssl'), array_keys($totals));
        foreach ($this->reportTotals($pdo, array('domains', 'ssl')) as $type => $report) {
            $this->assertEqualsWithDelta($report[0], $totals[$type]['total'], 0.000001, $type);
            $this->assertSame($report[1], $totals[$type]['count'], $type);
        }
        $this->assertEqualsWithDelta(50.0, $totals['all']['total'], 0.000001);
    }

    // Each total is read at the report's default grouping with every date, from the CostReport given
    public function testTheCostTotalsAskTheReportsForTheirDefaultViews()
    {
        $report = new class extends CostReport {
            public $asked = array();

            public function __construct()
            {
            }

            public function totals($section, $grouping, $start_date, $end_date)
            {
                $this->asked[] = array('totals', $section, $grouping['key'], $start_date, $end_date);
                return (object) array('grand_total' => array('domains' => '12.5', 'hosting' => null, 'ssl' => '7')[$section],
                    'number_total' => $section === 'hosting' ? 0 : 1);
            }

            public function leftOut($section, $grouping, $start_date, $end_date)
            {
                $this->asked[] = array('leftOut', $section, $grouping['key'], $start_date, $end_date);
                return array('no_fee' => $section === 'hosting' ? 2 : 0, 'no_rate' => 1, 'no_currency' => 1);
            }
        };
        $pdo = $this->snapshotPdo();

        $totals = (new ReportFigures($pdo, new Reporting(), new Time(), 1, true))->costTotals($report);

        $this->assertSame(array(
            'all' => array('total' => 19.5, 'count' => 2, 'left_out' => 5),
            'domains' => array('total' => 12.5, 'count' => 1, 'left_out' => 1),
            'hosting' => array('total' => 0.0, 'count' => 0, 'left_out' => 3),
            'ssl' => array('total' => 7.0, 'count' => 1, 'left_out' => 1)), $totals);
        $this->assertSame(array(
            array('totals', 'domains', 'category', '', ''), array('leftOut', 'domains', 'category', '', ''),
            array('totals', 'hosting', 'category', '', ''), array('leftOut', 'hosting', 'category', '', ''),
            array('totals', 'ssl', 'category', '', ''), array('leftOut', 'ssl', 'category', '', ''),
            array('totals', 'domains', 'registrar', '', ''), array('leftOut', 'domains', 'registrar', '', ''),
            array('totals', 'hosting', 'provider', '', ''), array('leftOut', 'hosting', 'provider', '', ''),
            array('totals', 'ssl', 'provider', '', ''), array('leftOut', 'ssl', 'provider', '', '')), $report->asked);
        $this->assertSame(1, $pdo->snapshots);
    }

    // The Reporting page's Total Costs figure, run from the page's own code: the yearly total, even with items left out
    // (as the report's total is), a muted "None" with nothing to add up, and none when every item is left out
    public function testTheTotalCostsFigureShowsWhatTheReportTotals()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/reporting/index.php');
        $this->assertSame(1, preg_match('~\$total_costs_figure = function .*?\n\};~s', $source, $match));
        $money = function ($amount) {
            return '$' . number_format((float) $amount, 2);
        };
        $cost_totals = array(
            'all' => array('total' => 1240.0, 'count' => 9, 'left_out' => 0),
            'domains' => array('total' => 60.5, 'count' => 4, 'left_out' => 2),
            'hosting' => array('total' => 0.001, 'count' => 0, 'left_out' => 0),
            'ssl' => array('total' => 0.0, 'count' => 0, 'left_out' => 3));
        $total_costs_figure = eval($match[0] . "\nreturn \$total_costs_figure;");

        $this->assertSame(array('text' => '$1,240.00 a year', 'spoken' => '$1,240.00 a year in total', 'tone' => ''),
            $total_costs_figure('all'));
        $this->assertSame(array('text' => '$60.50 a year', 'spoken' => '$60.50 a year in total', 'tone' => ''),
            $total_costs_figure('domains'), 'the amount, leaving out what the report leaves out');
        $this->assertSame(array('text' => 'None', 'spoken' => 'no costs', 'tone' => 'none'), $total_costs_figure('hosting'));
        $this->assertNull($total_costs_figure('ssl'), 'every certificate is left out, so the report shows no total');
        $this->assertNull($total_costs_figure('other'));
        // A total of zero from items that are costed but cost nothing is still "None", while one with items left out
        // shows the amount the report shows
        $cost_totals['all'] = array('total' => 0.0, 'count' => 2, 'left_out' => 0);
        $cost_totals['domains'] = array('total' => 0.0, 'count' => 2, 'left_out' => 1);
        $total_costs_figure = eval($match[0] . "\nreturn \$total_costs_figure;");
        $this->assertSame('None', $total_costs_figure('all')['text']);
        $this->assertSame('$0.00 a year', $total_costs_figure('domains')['text']);
    }

    // The Reporting page's Profit and Loss figure (Greg's choice, 2026-12-06): By Year's row for this year in the user's
    // time zone, read with the user's currency and saved rates, and nothing before the ledger is there
    public function testTheProfitAndLossFigureIsThisYearsRowInByYear()
    {
        $pdo = new RecordingPdo(array(
            'FROM user_settings' => array(array(array('id' => '2', 'currency' => 'CAD', 'symbol' => '$', 'symbol_order' => '0',
                'symbol_space' => '0'))),
            'AS valued' => array(array(array('money_in' => '1500.00', 'money_out' => '260.00', 'entries' => '5', 'valued' => '5')))));
        $figures = new ReportFigures($pdo, new Reporting(), new Time(), 3, false);
        $this->assertNull($figures->profitLossThisYear());
        $this->assertCount(0, $pdo->statementsWith('AS valued'));

        $property = new \ReflectionProperty(DomainInvesting::class, 'available');
        $available = $property->getValue();
        foreach (array(DomainInvesting::FOR_SALE, DomainInvesting::LEDGER) as $part) $available[spl_object_id($pdo) . ':' . $part] = true;
        $property->setValue(null, $available);
        $figures->useToday('2026-12-06');
        $year = $figures->profitLossThisYear();
        $this->assertIsArray($year);
        UnconnectedDatabase::install();
        $this->assertSame(array('net' => '1240.00', 'entries' => 5, 'valued' => 5), array_diff_key($year, array('report' => 0)));
        // with the report, to show the amount in the currency it was worked out in
        $this->assertSame('$1,240.00', $year['report']->moneyText(new Currency(), $year['net']));
        $read = $pdo->statementsWith('AS valued');
        $this->assertCount(1, $read);
        $this->assertSame(array('rate_user' => 3, 'entry_start' => '2026-01-01', 'entry_end' => '2026-12-31'), $read[0]['params']);
        // in the user's currency (the CASE in DomainLedger::viewerSql() compares with its id), read with the entries in
        // one read-only snapshot
        $this->assertStringContainsString("t.currency_id = '2'", $read[0]['sql']);
        $sql = array_column($pdo->log, 'sql');
        $this->assertSame(array('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ',
            'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY', 'user_settings', 'AS valued', 'COMMIT'),
            array_map(function ($statement) {
                foreach (array('user_settings', 'AS valued') as $part) if (strpos($statement, $part) !== false) return $part;
                return $statement;
            }, array_slice($sql, array_search('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', $sql, true))));

        // and this year is the user's, in their time zone: at 10:30 on 31 December in UTC, it's already 2027 in Kiritimati
        $_SESSION['s_default_timezone'] = 'Pacific/Kiritimati';
        $time = new class extends Time {
            public function userToday($now = 'now')
            {
                return parent::userToday('@1798713000');
            }
        };
        (new ReportFigures($pdo, new Reporting(), $time, 3, false))->profitLossThisYear();
        $read = $pdo->statementsWith('AS valued');
        $this->assertSame('2027-01-01', end($read)['params']['entry_start']);
    }

    // The Profit and Loss tile's figure, run from the page's own code: a profit or a loss in the user's currency,
    // breaking even, nothing recorded this year, and no figure when every entry this year has no rate
    public function testTheProfitAndLossFigureSaysProfitOrLossThisYear()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/reporting/index.php');
        $this->assertSame(1, preg_match('~\$profit_loss_figure = function .*?\n\};~s', $source, $match));
        UnconnectedDatabase::install();
        $currency = new Currency();
        $profit_loss_figure = eval($match[0] . "\nreturn \$profit_loss_figure;");
        $report = new \DomainMOD\ProfitLossReport(new RecordingPdo(), 1, array('id' => 1, 'code' => 'EUR', 'symbol' => '&euro;',
            'order' => '1', 'space' => '1'), '2026-12-06', false);
        $year = function ($net, $entries, $valued) use ($report) {
            return array('net' => $net, 'entries' => $entries, 'valued' => $valued, 'report' => $report);
        };

        $this->assertSame('1,240.00 € profit this year', $profit_loss_figure($year('1240.00', 4, 4)));
        $this->assertSame('310.50 € loss this year', $profit_loss_figure($year('-310.50', 2, 1)));
        // exact, as the report shows it, where a float would change the last cent
        $this->assertSame('100,000,000,000,000.01 € profit this year', $profit_loss_figure($year('100000000000000.01', 1, 1)));
        $this->assertSame('Broke even this year', $profit_loss_figure($year('0.00', 2, 2)));
        $this->assertSame('Nothing recorded this year', $profit_loss_figure($year('0.00', 0, 0)));
        $this->assertSame('', $profit_loss_figure($year('0.00', 3, 0)),
            'every entry is left out for having no rate, so its Net would leave out everything recorded');
        $this->assertSame('', $profit_loss_figure(null));
        $this->assertStringContainsString("\$profit_loss = \$figures->profitLossThisYear();", $source);
        $this->assertStringContainsString("'bi-graph-up-arrow', 'secondary',\n            \$profit_loss_figure(\$profit_loss));", $source);
    }

    // The Reporting page's Upcoming Renewals figures, run from the page's own code: All's line shows the types' figures
    // added together (see ReportFigures::upcoming()), as each type's line shows its own
    public function testTheUpcomingRenewalsFigureShowsAllsTotal()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/reporting/index.php');
        $this->assertSame(1, preg_match('~\$upcoming_figure = function .*?\n\};~s', $source, $match));
        $money = function ($amount) {
            return '$' . number_format((float) $amount, 2);
        };
        $upcoming = array('all' => array('count' => 3, 'cost' => 62.1, 'missing' => 0),
            'domains' => array('count' => 2, 'cost' => 50.0, 'missing' => 0),
            'ssl' => array('count' => 1, 'cost' => 12.1, 'missing' => 0));
        $upcoming_figure = eval($match[0] . "\nreturn \$upcoming_figure;");
        $this->assertSame('3 · $62.10', $upcoming_figure('all')['text']);
        $this->assertSame('2 · $50.00', $upcoming_figure('domains')['text']);
        $upcoming['all'] = array('count' => 0, 'cost' => 0.0, 'missing' => 0);
        $upcoming_figure = eval($match[0] . "\nreturn \$upcoming_figure;");
        $this->assertSame('None', $upcoming_figure('all')['text']);
        // And the Upcoming Renewals card's lines start with All, so All's line gets that figure
        $this->assertSame('all', ReportTypes::types('renewals', false)[0]);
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
            "\$with_figures(DomainMOD\\ReportTypes::menu('costs', \$hosting_available),",
            "DomainMOD\\ReportTypes::types('costs', \$hosting_available), \$total_costs_figure), 'bi-wallet2');",
            "\$cost_totals = \$figures->costTotals();",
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
