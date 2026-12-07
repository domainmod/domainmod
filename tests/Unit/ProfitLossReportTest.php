<?php
/**
 * /tests/Unit/ProfitLossReportTest.php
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
namespace DomainMOD\Tests\Unit;

use DomainMOD\DomainLedger;
use DomainMOD\ProfitLossReport;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Tests\Support\UnconnectedDatabase;
use PHPUnit\Framework\TestCase;

/*
 * Reporting -> Profit and Loss (ProfitLossReport, section 9 of the profit and loss plan): the request's fixed lists and
 * their fallbacks, the SQL each view sends and the values it binds, the per-domain pass's figures, totals, flags,
 * groups, and sorting, and By Month's chart rule
 */
class ProfitLossReportTest extends TestCase
{
    protected function tearDown(): void
    {
        UnconnectedDatabase::remove();
    }

    const VIEWER = array('id' => 1, 'code' => 'USD', 'symbol' => '$', 'order' => '0', 'space' => '0');

    // A ledger row as DomainLedger::figures() reads it, for the viewer's currency
    private static function row($id, $domain_id, $type, $date, $amount, array $extra = array())
    {
        return $extra + array('id' => $id, 'domain_id' => $domain_id, 'type' => (string) $type, 'date' => $date,
            'transaction_date' => $date, 'years' => '0', 'paid_through' => '1970-01-01', 'method' => '0',
            'marketplace_id' => '0', 'source' => (string) DomainLedger::SOURCE_ENTERED, 'period_id' => '0',
            'offer_id' => '0', 'amount' => $amount, 'currency_id' => '1', 'value' => $amount, 'rate_kind' => 'paid',
            'rate_date' => null);
    }

    // A domain as the pass's key query reads it
    private static function domain($id, $name, $active, $status_date, array $extra = array())
    {
        return $extra + array('id' => (string) $id, 'domain' => $name, 'active' => (string) $active,
            'status_date' => $status_date, 'insert_time' => '2024-06-01 00:00:00', 'expiry_date' => '2027-01-01',
            'fee_id' => '0', 'privacy' => '0', 'registrar_id' => '1', 'cat_id' => '1', 'owner_id' => '1', 'tld' => 'com',
            'for_sale' => '0', 'asking_price' => '0.00', 'sale_currency_id' => '0', 'sale_conversion' => null,
            'offers' => '0', 'ks_rows' => '2');
    }

    /*
     * Three domains: alpha.com Sold for 250.00 after a 100.00 hand-registered purchase (profit 150.00), beta.com held
     * after a 50.00 aftermarket purchase and an At Fee renewal of 10.00 (loss 60.00), and gamma.com Sold with an Unknown
     * closing date, a 20.00 purchase, and no recorded sale
     */
    private static function pdo(?array $domains = null, ?array $rows = null)
    {
        $domains = $domains ?? array(
            self::domain(1, 'alpha.com', 10, '2026-03-01', array('registrar_id' => '2')),
            self::domain(2, 'beta.com', 1, '1970-01-01'),
            self::domain(3, 'gamma.com', 10, '1970-01-01'));
        $rows = $rows ?? array(
            self::row(11, 1, DomainLedger::TYPE_PURCHASE, '2025-01-01', '100.00', array('method' => '1')),
            self::row(12, 1, DomainLedger::TYPE_SALE, '2026-03-01', '250.00', array('marketplace_id' => '3')),
            self::row(21, 2, DomainLedger::TYPE_PURCHASE, '2025-02-01', '50.00', array('method' => '2')),
            self::row(22, 2, DomainLedger::TYPE_RENEWAL, '2026-02-01', '10.00',
                array('years' => '1', 'source' => (string) DomainLedger::SOURCE_AT_FEE)),
            self::row(31, 3, DomainLedger::TYPE_PURCHASE, '2024-01-01', '20.00', array('method' => '1')));
        return new RecordingPdo(array(
            'SELECT d.id, d.domain' => function ($sql, $params) use ($domains) {
                return array_values(array_filter($domains, function ($domain) use ($params) {
                    return (int) $domain['id'] > $params['ks_after'];
                }));
            },
            'WHERE t.domain_id IN' => function ($sql, $params) use ($rows) {
                $ids = array_map('intval', array_values(array_filter($params, function ($key) {
                    return strpos($key, 'lr') === 0;
                }, ARRAY_FILTER_USE_KEY)));
                return array_values(array_filter($rows, function ($row) use ($ids) {
                    return in_array((int) $row['domain_id'], $ids, true);
                }));
            },
            'FROM registrars' => array(array(array('id' => '1', 'name' => 'Registrar One'), array('id' => '2', 'name' => 'Two &amp; Co'))),
            'FROM marketplaces' => array(array(array('id' => '3', 'name' => 'Sedo'))),
        ));
    }

    private static function report(RecordingPdo $pdo, $offers = false)
    {
        return new ProfitLossReport($pdo, 7, self::VIEWER, '2026-12-06', $offers);
    }

    private static function request(array $get, ?array $sort = null)
    {
        $request = ProfitLossReport::request($get);
        if ($sort !== null) $request['sort'] = $sort;
        return $request;
    }

    public function testUnknownViewStatusAndFlagFallBack()
    {
        $this->assertSame('domain', ProfitLossReport::view('nope'));
        $this->assertSame('domain', ProfitLossReport::view(array('month')));
        $this->assertSame('year', ProfitLossReport::view('year'));
        $this->assertSame('all', ProfitLossReport::status('gone'));
        $this->assertSame('sold', ProfitLossReport::status('sold'));
        $this->assertSame('', ProfitLossReport::flag('made-up', 'domain', true, false));
        $this->assertSame('', ProfitLossReport::flag(array('at-fee'), 'domain', true, false));

        $request = ProfitLossReport::request(array('view' => 'x', 'status' => 'y', 'flag' => 'z', 'estimates' => 'yes',
            'segid' => 'abc', 'daterange' => '2026-02-30 - 2026-01-01'));
        $this->assertSame('domain', $request['view']);
        $this->assertSame('all', $request['status']);
        $this->assertSame('', $request['flag']);
        $this->assertFalse($request['estimates']);
        $this->assertSame(0, $request['segid']);
        $this->assertTrue($request['range_error']);
        $this->assertSame('', $request['start']);
    }

    // Each flag is offered only where the plan's notes table shows it
    public function testFlagsAreOfferedPerView()
    {
        $this->assertSame(array('at-fee', 'estimated', 'stored-rate', 'no-rate'), ProfitLossReport::offeredFlags('month', true, true));
        $this->assertSame(array('at-fee', 'stored-rate', 'no-rate'), ProfitLossReport::offeredFlags('year', false, false));
        $this->assertSame(ProfitLossReport::FLAGS, ProfitLossReport::offeredFlags('domain', true, false));
        $this->assertNotContains('unknown-date', ProfitLossReport::offeredFlags('registrar', true, true));
        $this->assertNotContains('not-estimated', ProfitLossReport::offeredFlags('domain', false, false));
        $this->assertSame('', ProfitLossReport::flag('no-sale', 'month', true, false));
        $this->assertSame('', ProfitLossReport::flag('estimated', 'domain', false, false));
        $this->assertSame('unknown-date', ProfitLossReport::flag('unknown-date', 'tld', false, false));
        $this->assertSame('', ProfitLossReport::flag('unknown-date', 'tld', false, true));
    }

    // export_data is accepted only as exactly '1', 'entries', or 'offers', and Export Offers isn't offered over time
    public function testExportDataIsComparedAsAString()
    {
        foreach (array('1', 'entries', 'offers') as $value) {
            $this->assertSame($value, ProfitLossReport::exportRequested(array('export_data' => $value), 'domain'));
        }
        foreach (array(1, true, '01', '1 ', '1anything', 'Entries', 'offer', array('1'), '') as $value) {
            $this->assertSame('', ProfitLossReport::exportRequested(array('export_data' => $value), 'domain'));
        }
        $this->assertSame('', ProfitLossReport::exportRequested(array(), 'domain'));
        $this->assertSame('', ProfitLossReport::exportRequested(array('export_data' => 'offers'), 'month'));
        $this->assertSame('entries', ProfitLossReport::exportRequested(array('export_data' => 'entries'), 'year'));
        $this->assertSame('offers', ProfitLossReport::exportRequested(array('export_data' => 'offers'), 'marketplace'));
    }

    // With a range, closed domains are picked by their closing date (status_date) and held ones by an entry dated in it,
    // every date bound under its own name
    public function testTheDomainScopeBindsItsDates()
    {
        $report = self::report(new RecordingPdo());
        list($sql, $params) = $report->domainScope('all', 5, '2026-01-01', '2026-12-31');
        $this->assertStringContainsString("d.status_date >= :closed_start AND d.status_date <= :closed_end", $sql);
        $this->assertStringContainsString("d.status_date <> '1970-01-01'", $sql);
        $this->assertStringContainsString("rdt.transaction_date >= :entry_start AND rdt.transaction_date <= :entry_end", $sql);
        $this->assertStringContainsString("sgd.segment_id = :seg_id", $sql);
        $this->assertSame(array('seg_id' => 5, 'closed_start' => '2026-01-01', 'closed_end' => '2026-12-31',
            'entry_start' => '2026-01-01', 'entry_end' => '2026-12-31'), $params);
        $this->assertStringNotContainsString('2026-01-01', $sql);

        list($sql, $params) = $report->domainScope('sold', 0, '', '');
        $this->assertStringContainsString("d.active = '10'", $sql);
        $this->assertSame(array(), $params);
    }

    // By Domain and the grouped views send the user's id bound (the rate join and the asking price's), never placed in
    // the SQL, and read every domain once in id order
    public function testEveryViewBindsTheUser()
    {
        foreach (ProfitLossReport::VIEWS as $view) {
            $pdo = self::pdo();
            $report = self::report($pdo);
            $get = array('view' => $view, 'daterange' => '2020-01-01 - 2026-12-31');
            if (ProfitLossReport::isOverTime($view)) {
                $report->overTimeReport(self::request($get));
            } else {
                $report->domainReport(self::request($get, array('domain', 'asc')));
            }
            $this->assertNotEmpty($pdo->log, $view);
            foreach ($pdo->log as $entry) {
                $this->assertStringNotContainsString('2020-01-01', $entry['sql'], $view);
                if (strpos($entry['sql'], 'currency_conversions AS') === false) continue;
                $this->assertMatchesRegularExpression('/currency_conversions AS \w+ ON \w+\.currency_id = [\w.]+ AND \w+\.user_id = :\w+/',
                    $entry['sql'], $view);
                $this->assertContains(7, $entry['params'], $view);
            }
            foreach ($pdo->log as $entry) {
                if (strpos($entry['sql'], 'transaction_date >= :entry_start') === false) continue;
                $this->assertSame('2020-01-01', $entry['params']['entry_start'], $view);
                $this->assertSame('2026-12-31', $entry['params']['entry_end'], $view);
            }
        }
    }

    // The ledger rows join the viewer's stored rate with a LEFT JOIN, so a row with no rate is still counted
    public function testTheRateJoinIsALeftJoin()
    {
        $pdo = self::pdo();
        self::report($pdo)->domainReport(self::request(array(), array('domain', 'asc')));
        $reads = $pdo->statementsWith('WHERE t.domain_id IN');
        $this->assertCount(1, $reads);
        $this->assertStringContainsString('LEFT JOIN currency_conversions AS lrc ON lrc.currency_id = t.currency_id AND lrc.user_id = :rate_user', $reads[0]['sql']);
        $this->assertSame(7, $reads[0]['params']['rate_user']);
        $this->assertStringContainsString('ORDER BY t.domain_id, t.transaction_date, t.id', $reads[0]['sql']);

        $keys = $pdo->statementsWith('SELECT d.id, d.domain');
        $this->assertStringContainsString('ORDER BY d.id LIMIT', $keys[0]['sql']);
        $this->assertSame(0, $keys[0]['params']['ks_after']);
        $this->assertSame(7, $keys[0]['params']['sale_user']);
    }

    // By Domain's totals are exact and agree with each domain's figures
    public function testByDomainTotalsAndCounts()
    {
        $report = self::report(self::pdo());
        $result = $report->domainReport(self::request(array(), array('domain', 'asc')));
        $this->assertSame(3, $result['count']);
        $this->assertSame(array('alpha.com', 'beta.com', 'gamma.com'), $result['names']);
        $this->assertSame('250.00', $result['totals']['income']);
        $this->assertSame('180.00', $result['totals']['costs']);
        $this->assertSame('70.00', $result['totals']['profit']);
        $this->assertSame('60.00', $result['totals']['held_costs']);
        $this->assertSame(2, $result['sold']);
        $this->assertSame(1, $result['held']);
        // Only alpha.com is complete, closed, and has costs: 150 / 100
        $this->assertSame('150.00', $result['roi']);
        $this->assertSame(1, $result['roi_count']);

        $alpha = ProfitLossReport::unpack($result['results'][0]);
        $this->assertSame(15000, $alpha[ProfitLossReport::F_PROFIT]);
        $this->assertSame(20260301, $alpha[ProfitLossReport::F_CLOSING]);
    }

    // The Average ROI averages exact percentages, so one domain's average matches its own ROI (7.415% shows as 7.42% in
    // both, where a float mean gave 7.41%)
    public function testAverageRoiMatchesTheDomainsOwnRoi()
    {
        $roi = new \ReflectionMethod(ProfitLossReport::class, 'roiExact');
        $exact = $roi->invoke(null, array(ProfitLossReport::F_PROFIT => 7415, ProfitLossReport::F_COSTS => 100000));
        $this->assertSame('7.4150000000', $exact);
        $this->assertSame('7.42', \DomainMOD\DomainLedger::roiPercent(array('74.15', '1000.00')));
        $this->assertSame('7.42', \DomainMOD\DomainLedger::divide(\DomainMOD\DomainLedger::addExact('0', $exact), '1', 2));
        $this->assertSame('0.1230', \DomainMOD\DomainLedger::addExact('0.1234', '-0.0004'));
        $this->assertSame('0.12', \DomainMOD\DomainLedger::add('0.1234', '-0.0004'));
    }

    // Each flag narrows the list, and its note counts the same domains it lists
    public function testEachFlagNarrowsTheView()
    {
        $expected = array('at-fee' => array('beta.com'), 'no-sale' => array('gamma.com'), 'unknown-date' => array('gamma.com'),
            'no-purchase' => array(), 'sale-not-sold' => array(), 'stored-rate' => array(), 'no-rate' => array());
        foreach ($expected as $flag => $names) {
            $result = self::report(self::pdo())->domainReport(self::request(array('flag' => $flag), array('domain', 'asc')));
            $this->assertSame($flag, self::request(array('flag' => $flag))['flag']);
            $this->assertSame($names, $result['names'], $flag);
            $this->assertSame(count($names), $result['notes'][$flag]['domains'], $flag);
        }
        $result = self::report(self::pdo())->domainReport(self::request(array(), array('domain', 'asc')));
        $this->assertSame(1, $result['notes']['at-fee']['rows']);
    }

    // A grouped view joins each domain to one attribute: its current registrar, the method of its acquiring purchase,
    // or the marketplace of its first sale (with the special groups keyed apart), and its totals match By Domain's
    public function testGroupedViewsJoinOneAttributePerDomain()
    {
        $registrar = self::report(self::pdo())->domainReport(self::request(array('view' => 'registrar')));
        $this->assertSame(array('r:1', 'r:2'), array_column($registrar['groups'], 'key'));
        $this->assertSame('Two &amp; Co', $registrar['groups'][1]['name']);
        $this->assertSame('Two & Co', $registrar['groups'][1]['text']);
        $this->assertSame('70.00', $registrar['totals']['profit']);
        $this->assertSame(3, array_sum(array_column($registrar['groups'], 'count')));
        $this->assertSame(array(1, 2, 3), $registrar['ids']);

        $marketplace = self::report(self::pdo())->domainReport(self::request(array('view' => 'marketplace')));
        $keys = array_column($marketplace['groups'], 'key');
        $this->assertSame(array('p:3', ProfitLossReport::NO_SALE_GROUP), $keys);
        $this->assertTrue($marketplace['groups'][1]['special']);
        $this->assertSame(2, $marketplace['groups'][1]['count']);

        $method = self::report(self::pdo())->domainReport(self::request(array('view' => 'method')));
        $this->assertSame(2, count($method['groups']));
        $this->assertSame(2, array_sum(array_map(function ($group) {
            return $group['key'] === 'm:1' ? $group['count'] : 0;
        }, $method['groups'])));
    }

    // The whole filtered list is sorted before paging, with the name and then the id breaking ties
    public function testSortingCoversTheWholeList()
    {
        $result = self::report(self::pdo())->domainReport(self::request(array(), array('profit', 'desc')));
        $this->assertSame(array('alpha.com', 'gamma.com', 'beta.com'), $result['names']);
        $result = self::report(self::pdo())->domainReport(self::request(array(), array('domain', 'desc')));
        $this->assertSame(array('gamma.com', 'beta.com', 'alpha.com'), $result['names']);

        // Two ROI ratios a float can't tell apart are ordered by their exact values
        $domains = array(self::domain(1, 'a.com', 10, '2026-01-01'), self::domain(2, 'b.com', 10, '2026-01-01'));
        $rows = array(
            self::row(1, 1, DomainLedger::TYPE_PURCHASE, '2025-01-01', '30000000000000000.00'),
            self::row(2, 1, DomainLedger::TYPE_SALE, '2026-01-01', '30000000000000001.00'),
            self::row(3, 2, DomainLedger::TYPE_PURCHASE, '2025-01-01', '30000000000000000.00'),
            self::row(4, 2, DomainLedger::TYPE_SALE, '2026-01-01', '30000000000000002.00'));
        $result = self::report(self::pdo($domains, $rows))->domainReport(self::request(array(), array('roi', 'desc')));
        $this->assertSame(array('b.com', 'a.com'), $result['names']);
        $this->assertSame('60000000000000003.00', $result['totals']['income']);
    }

    // A held domain with no income has no ROI (a dash, not -100%), while one with income, or a closed one, has one. It
    // sorts below every domain with an ROI, even a closed one at -100%.
    public function testHeldDomainsWithNoIncomeHaveNoRoi()
    {
        $domains = array(self::domain(1, 'held.com', 1, '2026-01-01'), self::domain(2, 'parked.com', 1, '2026-01-01'),
            self::domain(3, 'sold.com', DomainLedger::STATUS_SOLD, '2026-01-01'),
            self::domain(4, 'zero.com', DomainLedger::STATUS_EXPIRED, '2026-01-01'));
        $rows = array(
            self::row(1, 1, DomainLedger::TYPE_PURCHASE, '2025-01-01', '100.00'),
            self::row(2, 2, DomainLedger::TYPE_PURCHASE, '2025-01-01', '100.00'),
            self::row(3, 2, DomainLedger::TYPE_OTHER_INCOME, '2025-06-01', '25.00'),
            self::row(4, 3, DomainLedger::TYPE_PURCHASE, '2025-01-01', '100.00'),
            self::row(5, 3, DomainLedger::TYPE_SALE, '2026-01-01', '300.00'),
            self::row(6, 4, DomainLedger::TYPE_PURCHASE, '2025-01-01', '100.00'));
        $report = self::report(self::pdo($domains, $rows));
        $result = $report->domainReport(self::request(array(), array('roi', 'desc')));
        $this->assertSame(array('sold.com', 'parked.com', 'zero.com', 'held.com'), $result['names']);
        $roi_column = array_search(_('ROI (%)'), $report->exportColumns(false), true);
        $shown_column = array_search('roi', array_keys($report->domainColumns(false)), true);
        UnconnectedDatabase::install();
        $layout = new \DomainMOD\Layout();
        $currency = new \DomainMOD\Currency();
        $roi = array();
        $exported = array();
        $shown = array();
        foreach ($result['results'] as $i => $packed) {
            $unpacked = ProfitLossReport::unpack($packed);
            $roi[$result['names'][$i]] = ProfitLossReport::hasRoi($unpacked);
            $exported[$result['names'][$i]] = $report->exportCells($unpacked, $result['names'][$i], false)[$roi_column];
            $cells = $report->domainCells($unpacked, $result['names'][$i], false, $layout, $currency, '/dm');
            $shown[$result['names'][$i]] = $cells[$shown_column];
        }
        $this->assertSame(array('sold.com' => true, 'parked.com' => true, 'zero.com' => true, 'held.com' => false), $roi);
        // The export leaves a missing ROI blank, and the table shows a dash
        $this->assertSame(array('sold.com' => '200.00', 'parked.com' => '-75.00', 'zero.com' => '-100.00', 'held.com' => ''),
            $exported);
        $this->assertSame(array('sold.com' => '200.00%', 'parked.com' => '-75.00%', 'zero.com' => '-100.00%', 'held.com' => '-'),
            $shown);
        // The Average ROI still covers only the closed domains
        $this->assertSame('50.00', $result['roi']);
        $this->assertSame(2, $result['roi_count']);
        // and ascending, it comes first, as blank cells do in the other columns
        $result = $report->domainReport(self::request(array(), array('roi', 'asc')));
        $this->assertSame(array('held.com', 'zero.com', 'parked.com', 'sold.com'), $result['names']);
    }

    // A grouped view's Average ROI cells, and its total's, show a dash when no domain has one, as the Average ROI card
    // does, while the export leaves them blank
    public function testEmptyAverageRoiCellsShowADash()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/reporting/domains/profit-loss.php');
        $this->assertStringContainsString("<td data-order=\"<?php echo \$esc(\$group['roi']); ?>\"><?php echo \$group['roi'] === '' ? '-' : \$esc(sprintf(_('%s%%'), \$group['roi'])); ?></td>", $page);
        $this->assertStringContainsString("<td><?php echo \$pl_result['roi'] === '' ? '-' : \$esc(sprintf(_('%s%%'), \$pl_result['roi'])); ?></td>", $page);
        $this->assertStringContainsString("\$pl_result['roi'] === '' ? '-' : sprintf(_('%s%%'), \$pl_result['roi']));", $page);
        $this->assertStringContainsString("\$export->writeRow(\$file, array(\$text(_('Average ROI (%)') . ':'), \$result['roi'], \$result['roi_count']));", $page);
        $this->assertStringContainsString("\$group['profit'], \$group['roi'], \$group['roi_count'], \$group['sold'], \$group['held_costs']);", $page);
    }

    // Sort requests are checked against the columns, falling back to the domain ascending
    public function testSortRequestsAreChecked()
    {
        $report = self::report(new RecordingPdo());
        $this->assertSame(array('roi', 'desc'), $report->sortFrom(array(array('column' => '12', 'dir' => 'DESC')), false));
        $this->assertSame(array('domain', 'asc'), $report->sortFrom(array(array('column' => '99', 'dir' => 'asc')), false));
        $this->assertSame(array('domain', 'asc'), $report->sortFrom(array(array('column' => '1', 'dir' => 'sideways')), false));
        $this->assertSame(array('domain', 'asc'), $report->sortFrom(array(array('column' => '-1', 'dir' => 'asc')), false));
        $this->assertSame(array('profit_estimate', 'asc'), $report->sortFrom(array(array('column' => '16', 'dir' => 'asc')), true));
    }

    // Over time is cash flow by entry date: summed as exact decimals, grouped by period, with a flag picking entries
    public function testOverTimeIsCashFlowByEntryDate()
    {
        $pdo = new RecordingPdo(array(
            'GROUP BY x.cf_period' => array(array(
                array('cf_period' => '2026-01', 'money_in' => '0.00', 'money_out' => '100.00', 'entries' => '1'),
                array('cf_period' => '2026-03', 'money_in' => '250.00', 'money_out' => '0.00', 'entries' => '1'))),
            'COUNT(DISTINCT' => array(array(array('at_fee_rows' => '1', 'at_fee_domains' => '1', 'stored_rows' => '0',
                'stored_domains' => '0', 'stored_oldest' => null, 'no_rate_rows' => '0', 'no_rate_domains' => '0'))),
            "d.active = '10'" => array(array(array('COUNT(*)' => '1'))),
        ));
        $result = self::report($pdo)->overTimeReport(self::request(array('view' => 'month', 'daterange' => '2026-01-01 - 2026-12-31',
            'flag' => 'at-fee')));
        $sums = $pdo->statementsWith('GROUP BY x.cf_period');
        $this->assertCount(1, $sums);
        $this->assertStringContainsString("DATE_FORMAT(t.transaction_date, '%Y-%m') AS cf_period", $sums[0]['sql']);
        $this->assertStringContainsString('AS DECIMAL(65,2)) AS money_in', $sums[0]['sql']);
        $this->assertStringContainsString("WHERE x.source = '2'", $sums[0]['sql']);
        $this->assertStringContainsString('t.transaction_date >= :entry_start AND t.transaction_date <= :entry_end', $sums[0]['sql']);
        $this->assertSame(7, $sums[0]['params']['rate_user']);
        $this->assertSame(array('2026-01', '2026-03'), array_keys($result['periods']));
        $this->assertSame('-100.00', $result['periods']['2026-01']['net']);
        $this->assertSame('150.00', $result['totals']['net']);
        $this->assertNull($result['sold']);
        $this->assertSame(1, $result['notes']['at-fee']['rows']);

        // By Year groups by year, and Domains Sold counts Sold domains by their closing date in the range
        $pdo = new RecordingPdo(array("d.active = '10'" => array(array(array('n' => '4')))));
        $result = self::report($pdo)->overTimeReport(self::request(array('view' => 'year', 'daterange' => '2026-01-01 - 2026-12-31')));
        $this->assertStringContainsString("DATE_FORMAT(t.transaction_date, '%Y') AS cf_period", $pdo->statementsWith('GROUP BY x.cf_period')[0]['sql']);
        $sold = $pdo->statementsWith("d.active = '10'");
        $this->assertStringContainsString('d.status_date >= :sold_start AND d.status_date <= :sold_end', $sold[0]['sql']);
        $this->assertSame(4, $result['sold']);
    }

    // The Reporting page's Profit and Loss figure (Greg's choice, 2026-12-06) is By Year's row for this year with the
    // report's defaults: the same sums over the same entries, dated in the year, with every status, no segment, and no
    // estimates, in one read
    public function testOneYearsFiguresAreByYearsRowForThatYear()
    {
        $answer = array(array(array('cf_period' => '2026', 'money_in' => '250.00', 'money_out' => '110.00', 'entries' => '3',
            'valued' => '3')));
        $pdo = new RecordingPdo(array('GROUP BY x.cf_period' => $answer, 'AS valued' => $answer));
        $report = self::report($pdo);
        $year = $report->yearFigures(2026);
        $this->assertSame(array('net' => '140.00', 'entries' => 3, 'valued' => 3), $year);
        $this->assertCount(1, $pdo->log);
        $sql = $pdo->log[0]['sql'];
        $this->assertStringContainsString("DATE_FORMAT(t.transaction_date, '%Y') AS cf_period", $sql);
        $this->assertStringContainsString('t.transaction_date >= :entry_start AND t.transaction_date <= :entry_end', $sql);
        $this->assertSame(array('rate_user' => 7, 'entry_start' => '2026-01-01', 'entry_end' => '2026-12-31'), $pdo->log[0]['params']);
        $this->assertStringNotContainsString('d.active', $sql);
        $this->assertStringNotContainsString('segment_data', $sql);
        // 'valued' counts only the entries with a value, which the sums count
        $this->assertStringContainsString(', SUM(x.value IS NOT NULL) AS valued FROM (', $sql);

        // By Year's own sums, word for word, so the figure is what the report shows for the year
        $result = $report->overTimeReport(self::request(array('view' => 'year')));
        $by_year = $pdo->statementsWith('GROUP BY x.cf_period')[0]['sql'];
        $sums = function ($sql) {
            $start = strpos($sql, ' CAST(SUM(');
            return substr($sql, $start, strpos($sql, ' AS entries') - $start);
        };
        $this->assertSame($sums($by_year), $sums($sql));
        $this->assertSame('140.00', $result['periods']['2026']['net']);

        // A loss, and a year with nothing recorded (the sums are then NULL)
        $pdo = new RecordingPdo(array('AS valued' => array(array(array('money_in' => '0.00', 'money_out' => '310.00',
            'entries' => '2', 'valued' => '1')))));
        $this->assertSame(array('net' => '-310.00', 'entries' => 2, 'valued' => 1), self::report($pdo)->yearFigures('2026'));
        $pdo = new RecordingPdo(array('AS valued' => array(array(array('money_in' => null, 'money_out' => null,
            'entries' => '0', 'valued' => null)))));
        $this->assertSame(array('net' => '0.00', 'entries' => 0, 'valued' => 0), self::report($pdo)->yearFigures('2026'));
    }

    // A By Domain table drawn in one default currency asks for a reload once the viewer's currency changes, as it does
    // when the estimates or offers columns change
    public function testTheTableLayoutKeyFollowsTheViewersCurrency()
    {
        $pdo = new RecordingPdo(array());
        $usd = new ProfitLossReport($pdo, 7, self::VIEWER, '2026-12-06', false);
        $cad = new ProfitLossReport($pdo, 7, array('id' => 2, 'code' => 'CAD') + self::VIEWER, '2026-12-06', false);
        $this->assertSame('nn1', $usd->layoutKey(false));
        $this->assertNotSame($usd->layoutKey(false), $cad->layoutKey(false));
        $this->assertNotSame($usd->layoutKey(false), $usd->layoutKey(true));
    }

    // Over time, Export Entries reads the entries in the date_domain index's order (date, domain, id), a batch at a
    // time after the last key, so a batch never reads the earlier ones again: 1,001 entries sharing a date and a domain
    // are each exported once, in id order
    public function testOverTimeEntriesExportPagesInIndexOrder()
    {
        $entries = array();
        for ($id = 1; $id <= 1001; $id++) $entries[] = array('ks_id' => $id, 'ks_date' => '2026-01-05', 'ks_domain' => 4, 'ks_bytes' => 100);
        $condition = '(x.transaction_date > :after_date OR (x.transaction_date = :after_date_same AND x.domain_id > :after_domain)'
            . ' OR (x.transaction_date = :after_date_same2 AND x.domain_id = :after_domain_same AND x.id > :after_id))';
        $pdo = new RecordingPdo(array(
            // the keyset, worked out here as the condition above says (which the SQL must hold exactly)
            'AS ks_id' => function ($sql, $params) use ($entries, $condition) {
                if (strpos($sql, $condition) === false || strpos($sql, 'ORDER BY x.transaction_date, x.domain_id, x.id LIMIT 500') === false) return array();
                $after = array_filter($entries, function ($e) use ($params) {
                    $a = array($params['after_date'], (int) $params['after_domain'], (int) $params['after_id']);
                    return array($e['ks_date'], $e['ks_domain'], $e['ks_id']) > $a;
                });
                return array_slice(array_values($after), 0, ProfitLossReport::KEY_BATCH);
            },
            'WHERE t.id IN' => function ($sql, $params) {
                return array_map(function ($id) {
                    return array('id' => $id);
                }, array_values($params));
            },
        ));
        $ids = array();
        self::report($pdo)->eachEntry(null, self::request(array('view' => 'month')), function ($row) use (&$ids) {
            $ids[] = $row['id'];
        });
        $this->assertSame(range(1, 1001), $ids);
        $this->assertCount(3, $pdo->statementsWith('AS ks_id'));
        $this->assertStringContainsString('ORDER BY t.transaction_date, t.domain_id, t.id', $pdo->statementsWith('WHERE t.id IN')[0]['sql']);
    }

    // By Month's chart spans every month from the first to the last, up to 120, and a longer span has no chart
    public function testByMonthsChartRule()
    {
        $span = ProfitLossReport::chartPeriods(array('2025-11' => array(), '2026-02' => array()), 'month');
        $this->assertSame(array('2025-11', '2025-12', '2026-01', '2026-02'), $span);
        $this->assertCount(120, ProfitLossReport::chartPeriods(array('2016-01' => array(), '2025-12' => array()), 'month'));
        $this->assertNull(ProfitLossReport::chartPeriods(array('2016-01' => array(), '2026-01' => array()), 'month'));
        $this->assertCount(30, ProfitLossReport::chartPeriods(array('1997' => array(), '2026' => array()), 'year'));
        $this->assertSame(array(), ProfitLossReport::chartPeriods(array(), 'month'));
    }

    // A grouped chart keeps the 20 largest groups either way and adds the rest as one bar, in italics
    public function testGroupChartKeepsTheLargestGroups()
    {
        $groups = array();
        for ($n = 1; $n <= 23; $n++) {
            $groups[] = array('key' => 'r:' . $n, 'text' => 'R' . $n, 'special' => false, 'description' => '',
                'profit' => ($n % 2 ? '-' : '') . $n . '.00');
        }
        $chart = ProfitLossReport::groupChart($groups, 'registrar');
        $this->assertCount(21, $chart['values']);
        $this->assertSame('-23.00', $chart['values'][0]);
        $this->assertSame('Registrar: R23', $chart['titles'][0]);
        $this->assertSame('-2.00', $chart['values'][20]);
        $this->assertSame(array(20), $chart['italic']);
        $this->assertSame(3, $chart['rest']);
    }

    // Each row has one cell per heading, on the page and in the export, with estimates and offers on or off, and a domain
    // name is shown left to right and linked to its edit page
    public function testRowsMatchTheirHeadings()
    {
        UnconnectedDatabase::install();
        foreach (array(array(false, false), array(true, true), array(true, false), array(false, true)) as $case) {
            list($estimates, $offers) = $case;
            $report = self::report(self::pdo(), $offers);
            $result = $report->domainReport(self::request($estimates ? array('estimates' => '1') : array(), array('domain', 'asc')));
            foreach ($result['results'] as $index => $packed) {
                $cells = $report->domainCells(ProfitLossReport::unpack($packed), $result['names'][$index], $estimates,
                    new \DomainMOD\Layout(), new \DomainMOD\Currency(), '/dm');
                $this->assertCount(count($report->domainColumns($estimates)), $cells);
                $this->assertStringContainsString('<a href="/dm/domains/edit.php?did=', $cells[0]);
                $this->assertStringContainsString('<bdi dir="ltr">' . $result['names'][$index] . '</bdi>', $cells[0]);
                $this->assertCount(count($report->exportColumns($estimates)),
                    $report->exportCells(ProfitLossReport::unpack($packed), $result['names'][$index], $estimates));
            }
        }
        // and By Domain's export has the estimated years with no rate after the estimates, as the other views do
        $report = self::report(self::pdo(), false);
        $columns = $report->exportColumns(true);
        $this->assertSame(_('Estimated Years With No Rate'), $columns[array_search(_('Profit or Loss Including Estimates'), $columns, true) + 1]);
        $result = array_fill(0, ProfitLossReport::FIELDS, 0);
        $result[ProfitLossReport::F_EST_NO_RATE] = 2;
        $cells = $report->exportCells($result, 'a.com', true);
        $this->assertSame(2, $cells[array_search(_('Estimated Years With No Rate'), $columns, true)]);
    }

    // Whole cents are folded into exact decimal strings, so totals past PHP's integer range stay exact
    public function testCentsRoundTrip()
    {
        $this->assertSame(-1234, ProfitLossReport::cents('-12.34'));
        $this->assertSame('-12.34', ProfitLossReport::centsText(-1234));
        $this->assertSame('0.05', ProfitLossReport::centsText(5));
    }

    // A converted amount too large for an integer number of cents stays exact through the report's figures
    public function testCentsTooLargeForAnIntegerStayExact()
    {
        // 9,999,999,999.99 at a rate of 99,999,999.9999 is about 10^18, or 10^20 cents
        $huge = DomainLedger::multiply('9999999999.99', '99999999.9999');
        $cents = ProfitLossReport::cents($huge);
        $this->assertIsString($cents);
        $this->assertSame($huge, ProfitLossReport::centsText($cents));
        $this->assertSame('-' . $huge, ProfitLossReport::centsText(ProfitLossReport::cents('-' . $huge)));
        $this->assertSame(PHP_INT_SIZE >= 8 ? (int) '123456789012345678' : '123456789012345678', ProfitLossReport::cents('1234567890123456.78'));

        $this->assertSame(DomainLedger::subtract($huge, '1.50'), ProfitLossReport::centsText(ProfitLossReport::centsMinus($cents, 150)));
        $this->assertSame(PHP_INT_MAX, ProfitLossReport::centsMinus(PHP_INT_MAX, 0));
        $this->assertSame(DomainLedger::subtract(ProfitLossReport::centsText(-PHP_INT_MAX), '0.02'), ProfitLossReport::centsText(ProfitLossReport::centsMinus(-PHP_INT_MAX, 2)));
        // the most negative integer, which has no positive integer, as text
        $this->assertSame(DomainLedger::subtract(ProfitLossReport::centsText(-PHP_INT_MAX), '0.01'), ProfitLossReport::centsText(PHP_INT_MIN));
        $this->assertSame(array('0.00', '-0.05', '1.00', '-12.34'), array_map(array(ProfitLossReport::class, 'centsText'), array(0, -5, 100, -1234)));
        // and a total that can't take an integer without overflowing takes it exactly
        $add_to = new \ReflectionMethod(ProfitLossReport::class, 'addTo');
        $text = new \ReflectionMethod(ProfitLossReport::class, 'totalText');
        $near = array('0.00', -PHP_INT_MAX + 1);
        $add_to->invokeArgs(null, array(&$near, -5));
        $this->assertSame(DomainLedger::subtract(ProfitLossReport::centsText(-PHP_INT_MAX + 1), '0.05'), $text->invoke(null, $near));

        $result = array_fill(0, ProfitLossReport::FIELDS, 7);
        $result[ProfitLossReport::F_COSTS] = $cents;
        $result[ProfitLossReport::F_PROFIT] = '-' . ltrim($cents, '-');
        $unpacked = ProfitLossReport::unpack(ProfitLossReport::pack($result));
        $this->assertSame($result, $unpacked);
        $this->assertSame(array_fill(0, ProfitLossReport::FIELDS, 7), ProfitLossReport::unpack(ProfitLossReport::pack(array_fill(0, ProfitLossReport::FIELDS, 7))));

        $add = new \ReflectionMethod(ProfitLossReport::class, 'addTo');
        $sum = new \ReflectionMethod(ProfitLossReport::class, 'totalText');
        $total = array('0.00', 0);
        $add->invokeArgs(null, array(&$total, $cents));
        $add->invokeArgs(null, array(&$total, $cents));
        $add->invokeArgs(null, array(&$total, 1));
        $this->assertSame(DomainLedger::add(DomainLedger::add($huge, $huge), '0.01'), $sum->invoke(null, $total));
    }

    // The exports stream as the Domains list export does, so one cut off by an error or the time limit ends with the
    // "incomplete" row (Export::fail() and Export::shutdown()) rather than looking complete
    public function testTheExportsMarkAFileThatStoppedEarly()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/reporting/domains/profit-loss.php');
        $this->assertStringContainsString("\$pl_streamed->begin('profit-loss.php');", $page);
        $this->assertStringContainsString('$file = $export->openStream($labels[$export_type], strtotime($time->stamp()));', $page);
        $this->assertStringNotContainsString('->openFile(', $page);
        // (counted by the page, since writeRow() leaves rows_written alone)
        $this->assertSame(2, substr_count($page, 'if (++$written % 500 === 0) $export->chunkWritten();'));
        $this->assertSame(2, substr_count($page, ', &$written) {'));
        $this->assertStringNotContainsString('rows_written', $page);
        $this->assertMatchesRegularExpression('/\} catch \(\\\\Throwable \$e\) \{\s+\/\/[^\n]+\n\s+if \(\$pl_streamed !== null\) \$pl_streamed->fail\(\$e\);/', $page);
    }

    // On 32-bit PHP (DomainMOD's armhf image) the results pack as 32-bit integers ('q' needs 64-bit PHP), and cents past 9
    // digits stay exact as strings, so neither pack() nor a total can overflow there either
    public function testTheResultsAndTotalsFitThePlatformsIntegers()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/ProfitLossReport.php');
        $this->assertStringContainsString("const FOLD_AT = PHP_INT_SIZE >= 8 ? 4000000000000000000 : 1000000000;", $source);
        $this->assertStringContainsString("const INT_DIGITS = PHP_INT_SIZE >= 8 ? 18 : 9;", $source);
        $this->assertStringContainsString("const PACK_CODE = PHP_INT_SIZE >= 8 ? 'q' : 'l';", $source);
        $this->assertStringContainsString("const PACK_BYTES = PHP_INT_SIZE >= 8 ? 8 : 4;", $source);
        // a total kept at or below FOLD_AT plus one amount of INT_DIGITS digits fits, for both sizes
        $this->assertLessThanOrEqual(2147483647, 1000000000 + 999999999);
        $this->assertLessThanOrEqual(PHP_INT_MAX, ProfitLossReport::FOLD_AT + (int) str_repeat('9', ProfitLossReport::INT_DIGITS));
        $this->assertSame(ProfitLossReport::PACK_BYTES, strlen(pack(ProfitLossReport::PACK_CODE, 1)));
        // a 10-digit amount of cents is a string on 32-bit PHP, and an integer on 64-bit PHP, and round-trips either way
        $cents = ProfitLossReport::cents('25000000.00');
        $this->assertSame(PHP_INT_SIZE >= 8 ? 2500000000 : '2500000000', $cents);
        $result = array_fill(0, ProfitLossReport::FIELDS, 0);
        $result[ProfitLossReport::F_COSTS] = $cents;
        $result[ProfitLossReport::F_ACQUIRED] = 20261206;
        $this->assertSame($result, ProfitLossReport::unpack(ProfitLossReport::pack($result)));
    }

    // By Month and By Year with no entries in the range still show the domains that closed as sold in it
    public function testOverTimeShowsDomainsSoldWithoutEntries()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/reporting/domains/profit-loss.php');
        $this->assertStringContainsString("\$sold_only = !\$has_rows && \$flag === '' && \$pl_has_entries && \$is_over_time && (int) (\$pl_result['sold'] ?? 0) > 0;", $page);
        $this->assertStringContainsString('if ($has_rows || $sold_only) {', $page);
        // (and Export Report is offered for it)
        $this->assertMatchesRegularExpression("/if \\(\\\$has_rows \\|\\| \\\$sold_only\\) \\{\\s+\\\$layout->addPageAction\\(_\\('Export Report'\\)/", $page);
        foreach (array('Money In', 'Money Out', 'Net') as $card) {
            $this->assertStringContainsString("if (!\$sold_only) echo \$dashboard->displayPanel(_('" . $card . "')", $page);
        }
        $this->assertStringContainsString("if (\$estimates && !\$sold_only && (\$flag === '' || \$flag === 'estimated')) {", $page);
    }

    // A grouped view's estimates say how many years were left out for having no rate, on the page and in its CSV
    public function testGroupedEstimatesCountYearsWithNoRate()
    {
        $class = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/ProfitLossReport.php');
        $this->assertStringContainsString("\$group['estimate_no_rate'] += \$result[self::F_EST_NO_RATE];", $class);
        $this->assertStringContainsString("'estimate_no_rate' => \$group['estimate_no_rate'],", $class);
        $page = file_get_contents(dirname(__DIR__, 2) . '/reporting/domains/profit-loss.php');
        $this->assertStringContainsString("_('Profit or Loss Including Estimates'), _('Estimated Years With No Rate'));", $page);
        $this->assertStringContainsString("array_push(\$row, \$group['estimate'], \$group['profit_estimate'], \$group['estimate_no_rate']);", $page);
        $this->assertStringContainsString(". \$no_rate_years(\$group['estimate_no_rate']) . '</td>'", $page);
        $this->assertStringContainsString("\$money(\$totals['estimate']) . \$no_rate_years(\$pl_result['estimate_no_rate'])", $page);
    }

    // The Estimated Renewals cards count the years with no rate in their years, so their detail line says how many of
    // those the amount leaves out, worded as the cells word it
    public function testEstimateCardsSayYearsWithNoRate()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/reporting/domains/profit-loss.php');
        $this->assertStringContainsString("return ' ' . sprintf(ngettext('(%s year with no rate)', '(%s years with no rate)', \$years), number_format(\$years));", $page);
        $this->assertStringContainsString("number_format(\$totals['estimate_years']))\n                            . \$no_rate_years_text(\$totals['estimate_no_rate']),", $page);
        $this->assertStringContainsString("number_format(\$pl_result['estimate_domains'])))\n                            . \$no_rate_years_text(\$pl_result['estimate_no_rate']),", $page);
    }

    // The Domains Sold card counts the Sold domains among the listed ones, so its detail line gives the listed domains
    // as what they're out of, never as a count of sold domains
    public function testDomainsSoldCardSaysWhatItIsOutOf()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/reporting/domains/profit-loss.php');
        $this->assertStringNotContainsString("displayPanel(_('Domains Sold'), \$pl_result['sold'], 'secondary', 'bi-tag', \$card_url(), \$report_name, \$domains_text);", $page);
        $this->assertStringContainsString("displayPanel(_('Domains Sold'), \$pl_result['sold'], 'secondary', 'bi-tag', \$card_url(), \$report_name,\n"
            . "                    sprintf(ngettext('Of %s domain', 'Of %s domains', \$count), number_format(\$count)));", $page);
    }

    // An unfiltered export lists the page's notes in its header, so its totals say what they leave out (such as entries
    // with no conversion rate)
    public function testTheExportsListTheNotes()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/reporting/domains/profit-loss.php');
        $this->assertStringContainsString("\$offered_notes = DomainMOD\\ProfitLossReport::offeredFlags(\$pl_view, \$estimates, \$pl_request['start'] !== '');\n        foreach (array_intersect_key(\$result['notes'], array_flip(\$offered_notes)) as \$note_key => \$note) {\n            \$note_line = \$note_text(\$note_key, \$note);\n            if (\$note_line !== '') \$export->writeRow(\$file, array(\$text(_('Note') . ':'), \$text(\$note_line)));", $page);
    }

    // The CSV import's and Bulk renewal's rate lookups share one time limit, which also cuts a lookup in progress short
    // (through HttpClient's deadline), and the caller's own deadline is put back afterwards
    public function testRateLookupsShareADeadline()
    {
        $csv = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Csv.php');
        $this->assertStringContainsString('return DomainLedger::withRateBudget(function () use ($codes, $booked_code) {', $csv);
        $ledger = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/DomainLedger.php');
        $this->assertStringContainsString('return self::withRateBudget(function () use ($pdo, $domain_names, $booked_code) {', $ledger);
        \DomainMOD\HttpClient::clearDeadline();
        $seen = \DomainMOD\DomainLedger::withRateBudget(function () {
            return \DomainMOD\HttpClient::remaining();
        });
        $this->assertGreaterThan(\DomainMOD\Conversion::BUDGET_SECONDS - 2, $seen);
        $this->assertLessThanOrEqual(\DomainMOD\Conversion::BUDGET_SECONDS, $seen);
        $this->assertNull(\DomainMOD\HttpClient::getDeadline());
        // a sooner deadline of the caller's is kept, and put back
        $soon = microtime(true) + 3;
        \DomainMOD\HttpClient::setDeadline($soon);
        $this->assertLessThanOrEqual(3, \DomainMOD\DomainLedger::withRateBudget(function () {
            return \DomainMOD\HttpClient::remaining();
        }));
        $this->assertSame($soon, \DomainMOD\HttpClient::getDeadline());
        \DomainMOD\HttpClient::clearDeadline();
    }
}
