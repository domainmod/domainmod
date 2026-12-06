<?php
/**
 * /tests/Unit/DashboardMemoryTest.php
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

use DomainMOD\DomainStatus;
use DomainMOD\ReportFigures;
use DomainMOD\Reporting;
use DomainMOD\Tests\Support\LiveRow;
use DomainMOD\Time;
use PHPUnit\Framework\TestCase;

/*
 * The Dashboard and the Reporting page on a very large installation (small fixes batch 5): with 200,000 domains and
 * memory_limit 128M, the Dashboard ran out of memory reading every renewal of the chart's 12 months at once. The chart
 * and the figures now read their rows one at a time (Reporting::eachRow()) and keep only totals, and every figure must
 * stay exactly what the whole list gave.
 */
class DashboardMemoryTest extends TestCase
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

    // Made-up renewal rows shaped like renewalDomainsWithStatus()'s, from 60 days overdue to 60 days ahead, with every
    // mix of auto-renewal, transfer lock, registry problem, fee, and rate, and costs that don't add up exactly in floats
    private function domains($count)
    {
        mt_srand(428);
        $rows = array();
        for ($i = 0; $i < $count; $i++) {
            $rows[] = (object) array('id' => $i + 1, 'domain' => 'd' . $i . '.example', 'expiry_date' => $this->day(mt_rand(-60, 60)),
                'autorenew' => mt_rand(0, 4) ? '1' : '0', 'has_fee' => mt_rand(0, 9) ? 1 : 0, 'has_rate' => mt_rand(0, 19) ? 1 : 0,
                'converted_cost' => (string) (mt_rand(100, 99999) / 100 * 1.2345),
                'transfer_lock' => mt_rand(0, 6) ? DomainStatus::LOCK_ON : DomainStatus::LOCK_OFF,
                'registry_problem' => mt_rand(0, 30) ? 0 : 1);
        }
        usort($rows, function ($a, $b) { return strcmp($a->expiry_date, $b->expiry_date); });
        return $rows;
    }

    // Made-up rows shaped like renewalCerts()'s, some with a domain that's inactive, expired, or expiring first
    private function certs($count)
    {
        mt_srand(429);
        $rows = array();
        for ($i = 0; $i < $count; $i++) {
            $has_domain = mt_rand(0, 3) > 0;
            $rows[] = (object) array('id' => $i + 1, 'name' => 'c' . $i, 'expiry_date' => $this->day(mt_rand(-40, 60)),
                'domain_id' => $has_domain ? $i + 1 : null, 'domain_active' => $has_domain ? (mt_rand(0, 9) ? '1' : '0') : null,
                'domain_expiry_date' => $has_domain ? $this->day(mt_rand(-20, 90)) : null,
                'has_fee' => mt_rand(0, 9) ? 1 : 0, 'has_rate' => 1, 'converted_cost' => (string) (mt_rand(100, 9999) / 100 * 0.7338));
        }
        usort($rows, function ($a, $b) { return strcmp($a->expiry_date, $b->expiry_date); });
        return $rows;
    }

    // The rows one at a time, as a generator that can only be read once, as Reporting::eachRow() gives them
    private function oneAtATime(array $rows)
    {
        foreach ($rows as $row) {
            yield clone $row;
        }
    }

    // The figures as ReportFigures worked them out before batch 5, from the whole list: the At-Risk lists, their
    // reasons, the domains renewing as normal (by object, as it did), and the 30-day Upcoming Renewals tile
    private function wholeList($type, array $rows)
    {
        $reporting = new Reporting();
        $today = $this->day(0);
        $end = $this->day(Reporting::AT_RISK_DAYS);
        $soon_end = $this->day(Reporting::DUE_SOON_DAYS);
        $listed = $type === 'domains' ? $reporting->atRiskDomains($rows, $today, $end) : $reporting->atRiskCerts($rows, $today, $end, $soon_end);
        $reasons = array();
        $ids = array();
        foreach ($listed as $row) {
            $ids[spl_object_id($row)] = true;
            foreach ($type === 'domains' ? Reporting::atRiskDomainReasons($row, $today, $soon_end) : $row->reasons as $key) {
                $reasons[$key] = ($reasons[$key] ?? 0) + 1;
            }
        }
        $normal = 0;
        foreach ($rows as $row) {
            if ($row->expiry_date < $today || $row->expiry_date > $end || isset($ids[spl_object_id($row)])) continue;
            $normal++;
        }
        $upcoming = ReportFigures::windowTotals($rows, $today, array(ReportFigures::UPCOMING_DAYS => $this->day(ReportFigures::UPCOMING_DAYS)));
        return array('at_risk' => count($listed), 'reasons' => $reasons, 'normal' => $type === 'domains' ? $normal : 0,
            'upcoming' => $upcoming[ReportFigures::UPCOMING_DAYS]);
    }

    public function testTheFiguresReadOneRowAtATimeAreWhatTheWholeListGave()
    {
        $domains = $this->domains(3000);
        $certs = $this->certs(800);
        $figures = new ReportFigures($this->pdo(), new Reporting(), new Time(), 1, false);
        $figures->useRows('domains', $this->oneAtATime($domains), $this->day(0));
        $figures->useRows('ssl', $this->oneAtATime($certs), $this->day(0));

        $at_risk = $figures->atRisk();
        $reasons = $figures->atRiskReasons();
        $upcoming = $figures->upcoming();
        foreach (array('domains' => $domains, 'ssl' => $certs) as $type => $rows) {
            $expected = $this->wholeList($type, $rows);
            $this->assertGreaterThan(100, $expected['at_risk'], $type . ': the made-up rows have plenty at risk');
            $this->assertSame($expected['at_risk'], $at_risk[$type], $type);
            // The same reasons, counted the same, in the same order (the hint lists them in that order)
            $this->assertSame($expected['reasons'], $reasons[$type], $type);
            $this->assertSame($expected['normal'], $figures->renewingNormally($type), $type);
            // The cost is added up in the same order, so it's the same float, not just a close one
            $this->assertSame($expected['upcoming'], $upcoming[$type], $type);
        }
    }

    public function testEachTypeIsReadOnceAndItsFiguresKeptForThePage()
    {
        $reads = 0;
        $count = function (array $rows) use (&$reads) {
            $reads++;
            foreach ($rows as $row) {
                yield $row;
            }
        };
        $figures = new ReportFigures($this->pdo(), new Reporting(), new Time(), 1, false);
        $figures->useRows('domains', $count($this->domains(50)), $this->day(0));
        $figures->useRows('ssl', $count($this->certs(20)), $this->day(0));
        $figures->atRisk();
        $figures->atRiskReasons();
        $figures->renewingNormally('domains');
        $figures->upcoming();
        $this->assertSame(2, $reads, 'one pass per type gives every figure, so a generator that reads once is enough');
    }

    public function testTheChartsBarsAreTheSameReadOneRowAtATime()
    {
        $reporting = new Reporting();
        $today = $this->day(0);
        $domains = $this->domains(2000);
        $certs = $this->certs(500);
        $hosting = array('overdue' => array('count' => 1, 'cost' => 24.0, 'missing' => 0));

        $this->assertSame($reporting->renewalMonthsBoth($domains, $certs, $today, $hosting),
            $reporting->renewalMonthsBoth($this->oneAtATime($domains), $this->oneAtATime($certs), $today, $hosting));
        $this->assertSame($reporting->renewalMonths($domains, $today), $reporting->renewalMonths($this->oneAtATime($domains), $today));
    }

    // The rows as LiveRows, one at a time, so a test can see how many the reader keeps alive at once
    private function liveOneAtATime(array $rows)
    {
        foreach ($rows as $row) {
            yield LiveRow::of($row);
        }
    }

    // The chart and the figures keep only totals: however many rows go through them, only a few are alive at any moment
    // (a reader that collected them first, such as with iterator_to_array(), would keep every one)
    public function testTheChartAndTheFiguresDontKeepTheRowsTheyRead()
    {
        $reporting = new Reporting();
        $today = $this->day(0);
        $domains = $this->domains(2000);
        $certs = $this->certs(500);

        LiveRow::reset();
        $reporting->renewalMonthsBoth($this->liveOneAtATime($domains), $this->liveOneAtATime($certs), $today, array());
        $this->assertGreaterThan(0, LiveRow::$peak, 'the rows were read');
        $this->assertLessThan(10, LiveRow::$peak, 'the chart');

        LiveRow::reset();
        $figures = new ReportFigures($this->pdo(), $reporting, new Time(), 1, false);
        $figures->useRows('domains', $this->liveOneAtATime($domains), $today);
        $figures->useRows('ssl', $this->liveOneAtATime($certs), $today);
        $figures->atRisk();
        $figures->atRiskReasons();
        $figures->renewingNormally('domains');
        $figures->upcoming();
        $this->assertGreaterThan(0, LiveRow::$peak, 'the rows were read');
        $this->assertLessThan(10, LiveRow::$peak, 'the figures');

        // The All Renewals report adds up its windows as its bars read the rows, keeping none of them
        LiveRow::reset();
        $report = new \DomainMOD\CombinedRenewalReport($this->pdo(), $reporting, new Time(), 1, false);
        $report->useRows('domains', $this->liveOneAtATime($domains));
        $report->useRows('ssl', $this->liveOneAtATime($certs));
        $figures = $report->read($today, $today);
        $this->assertGreaterThan(0, LiveRow::$peak, 'the rows were read');
        $this->assertLessThan(10, LiveRow::$peak, 'the All Renewals report');
        $this->assertSame($reporting->renewalMonths($domains, $today), array_column($figures['months'], 'domains'),
            'its bars are the same, read one row at a time');
    }

    // Nothing is read when the generators are made, so the Dashboard's two reads run one after the other, never at once
    // (an unbuffered statement holds the connection until its last row is read)
    public function testTheRenewalReadersWaitUntilTheirFirstRowIsAskedFor()
    {
        $reporting = new Reporting();
        $this->assertInstanceOf(\Generator::class, $reporting->renewalDomainsEach('2027-01-01'));
        $this->assertInstanceOf(\Generator::class, $reporting->renewalDomainsWithStatusEach('2027-01-01'));
        $this->assertInstanceOf(\Generator::class, $reporting->renewalCertsEach('2027-01-01'));
    }

    public function testEachRowGivesEveryRowInOrderAndClosesTheStatement()
    {
        $pdo = $this->pdo();
        $pdo->exec("CREATE TABLE t (id INTEGER, name TEXT)");
        $pdo->exec("INSERT INTO t VALUES (3, 'c'), (1, 'a'), (2, 'b')");
        $expected = $pdo->query("SELECT id, name FROM t ORDER BY id")->fetchAll();

        $stmt = $pdo->prepare("SELECT id, name FROM t ORDER BY id");
        $this->assertEquals($expected, iterator_to_array(Reporting::eachRow($pdo, $stmt), false));

        // Stopping part-way closes the statement, so the connection is free again
        $stmt = $pdo->prepare("SELECT id, name FROM t WHERE id > :id ORDER BY id");
        $stmt->bindValue('id', 1, \PDO::PARAM_INT);
        foreach (Reporting::eachRow($pdo, $stmt) as $row) {
            $this->assertSame('b', $row->name);
            break;
        }
        $this->assertSame(3, (int) $pdo->query("SELECT COUNT(*) FROM t")->fetchColumn());
    }

    // On MySQL and MariaDB only the one statement is unbuffered: the connection's setting is put back once its cursor is
    // closed, after the last row (or when the generator is dropped), so a read that fails part-way is still reported
    public function testEachRowReadsUnbufferedOnlyForItsOwnStatement()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Reporting.php');
        $each = substr($source, strpos($source, 'public static function eachRow('));
        $each = substr($each, 0, strpos($each, "\n    }\n") + 6);
        $this->assertStringContainsString("if (\$pdo->getAttribute(\\PDO::ATTR_DRIVER_NAME) === 'mysql') {", $each);
        $this->assertStringContainsString("\$pdo->setAttribute(Database::mysqlAttribute('USE_BUFFERED_QUERY'), false);", $each);
        $this->assertSame(1, substr_count($each, '} finally {'));
        $finally = strpos($each, '} finally {');
        $this->assertLessThan(strpos($each, 'yield $row;'), strpos($each, '$stmt->execute();'));
        $this->assertLessThan($finally, strpos($each, 'yield $row;'));
        $close = strpos($each, '$stmt->closeCursor();');
        $restore = strpos($each, "if (\$buffered !== null) \$pdo->setAttribute(Database::mysqlAttribute('USE_BUFFERED_QUERY'), \$buffered);");
        $this->assertNotFalse($restore);
        $this->assertLessThan($close, $finally);
        $this->assertLessThan($restore, $close);
        // The statements are handed over unrun, so eachRow() runs them after turning buffering off
        $this->assertSame(2, substr_count($source, "if (\$statement) return \$stmt;\n        \$stmt->execute();"));
    }

    // The Dashboard and the figures read their renewals one at a time, never the whole 12 months (or 30 days) at once
    public function testTheDashboardAndTheFiguresDontHoldEveryRenewal()
    {
        $dashboard = file_get_contents(DIR_ROOT . '/dashboard/index.php');
        $this->assertStringContainsString("\$renewal_months = \$reporting->renewalMonthsBoth(\$reporting->renewalDomainsEach(\$renewal_chart_end),\n    \$reporting->renewalCertsEach(\$renewal_chart_end, 'renewal_date'), \$today, \$hosting_available ? \$renewal_hosting_months : null);", $dashboard);
        $this->assertStringContainsString("if (\$renewal_count || \$renewal_hosting_months) {", $dashboard);
        $this->assertStringContainsString("\$figures->useToday(\$today);", $dashboard);
        foreach (array('renewalDomainsWithStatus(', 'renewalCerts(', 'renewalDomains(', '->useRows(') as $whole) {
            $this->assertStringNotContainsString($whole, $dashboard, $whole);
        }

        $figures = file_get_contents(DIR_ROOT . '/classes/DomainMOD/ReportFigures.php');
        $this->assertStringContainsString('return $this->reporting->renewalDomainsWithStatusEach($this->time->userTodayPlusDays($days + 1, $today));', $figures);
        $this->assertStringContainsString('return $this->reporting->renewalCertsEach($this->time->userTodayPlusDays($days + 1, $today), \'renewal_date\');', $figures);
        $this->assertStringNotContainsString('->renewalDomainsWithStatus(', $figures);
        $this->assertStringNotContainsString('->renewalCerts(', $figures);
    }

} //@formatter:on
