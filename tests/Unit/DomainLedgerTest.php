<?php
/**
 * /tests/Unit/DomainLedgerTest.php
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
use PHPUnit\Framework\TestCase;

/*
 * Profit and Loss's ledger (5.01.0, see the Profit and Loss plan, sections 3.4 to 3.6 and 14): its types and labels,
 * the ownership periods, a domain's figures, every Incomplete reason, and the viewer's conversion rule
 */
class DomainLedgerTest extends TestCase
{
    // A ledger row as the figures read it, converted for the viewer as $value (null without a rate)
    private static function row($id, $type, $date, $value, array $extra = array())
    {
        return $extra + array('id' => $id, 'type' => $type, 'date' => $date, 'years' => 1, 'paid_through' => DomainLedger::NOT_SET,
            'method' => $type === DomainLedger::TYPE_PURCHASE ? DomainLedger::METHOD_AFTERMARKET : 0, 'marketplace_id' => 0,
            'source' => DomainLedger::SOURCE_ENTERED, 'period_id' => 0, 'value' => $value, 'rate_kind' => 'paid', 'rate_date' => '');
    }

    private static function domain($active, $status_date = '2026-01-01', array $extra = array())
    {
        return $extra + array('active' => $active, 'status_date' => $status_date, 'added' => '2021-03-04 10:00:00');
    }

    // Every type, method, and source has its label, and the helpers sort them as section 3.4 says
    public function testTypesAndLabels(): void
    {
        $this->assertSame(array(1, 2, 3, 4, 5, 6, 7), array_keys(DomainLedger::types()));
        $this->assertSame(array(1, 2, 3, 4, 5), array_keys(DomainLedger::methods()));
        $this->assertSame(array(1, 2, 3), array_keys(DomainLedger::sources()));
        foreach (array(DomainLedger::types(), DomainLedger::methods(), DomainLedger::sources()) as $labels) {
            foreach ($labels as $label) $this->assertNotSame('', $label);
        }
        $this->assertTrue(DomainLedger::isIncome(DomainLedger::TYPE_SALE));
        $this->assertTrue(DomainLedger::isIncome(DomainLedger::TYPE_OTHER_INCOME));
        $this->assertFalse(DomainLedger::isIncome(DomainLedger::TYPE_SALE_FEE));
        $this->assertTrue(DomainLedger::usesYears(DomainLedger::TYPE_RENEWAL, 0));
        $this->assertTrue(DomainLedger::usesYears(DomainLedger::TYPE_TRANSFER, 0));
        $this->assertTrue(DomainLedger::usesYears(DomainLedger::TYPE_PURCHASE, DomainLedger::METHOD_HAND));
        $this->assertFalse(DomainLedger::usesYears(DomainLedger::TYPE_PURCHASE, DomainLedger::METHOD_AFTERMARKET));
        $this->assertFalse(DomainLedger::usesYears(DomainLedger::TYPE_OTHER_COST, 0));
        foreach (array(DomainLedger::TYPE_PURCHASE, DomainLedger::TYPE_SALE, DomainLedger::TYPE_SALE_FEE) as $type) {
            $this->assertTrue(DomainLedger::usesMarketplace($type), (string) $type);
        }
        $this->assertFalse(DomainLedger::usesMarketplace(DomainLedger::TYPE_RENEWAL));
        $this->assertTrue(DomainLedger::isClosed(DomainLedger::STATUS_SOLD));
        $this->assertTrue(DomainLedger::isClosed(DomainLedger::STATUS_EXPIRED));
        $this->assertFalse(DomainLedger::isClosed(1));
        $this->assertSame(array('no-purchase', 'no-sale', 'purchase-after-closing', 'no-rate', 'unknown-date', 'estimated'),
            array_keys(DomainLedger::incompleteReasons()));
    }

    // Costs, income, and profit, each bucket added exactly, and the figures of a complete closed domain
    public function testAClosedDomainsFigures(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-10', '100.00'),
            self::row(2, DomainLedger::TYPE_RENEWAL, '2023-01-05', '12.00'),
            self::row(3, DomainLedger::TYPE_TRANSFER, '2024-01-05', '9.00'),
            self::row(4, DomainLedger::TYPE_OTHER_COST, '2024-02-01', '5.50'),
            self::row(5, DomainLedger::TYPE_SALE, '2025-01-10', '500.00', array('marketplace_id' => 3)),
            self::row(6, DomainLedger::TYPE_SALE_FEE, '2025-01-10', '50.00'),
            self::row(7, DomainLedger::TYPE_OTHER_INCOME, '2024-06-01', '20.00'));
        $f = DomainLedger::figures(self::domain(DomainLedger::STATUS_SOLD, '2025-01-10'), $rows, '2026-12-06');
        $this->assertSame('100.00', $f['purchase']);
        $this->assertSame('21.00', $f['renewals']);
        $this->assertSame(2, $f['renewal_count']);
        $this->assertSame('5.50', $f['other_costs']);
        $this->assertSame('50.00', $f['sale_fees']);
        $this->assertSame('176.50', $f['costs']);
        $this->assertSame('520.00', $f['income']);
        $this->assertSame('343.50', $f['profit']);
        $this->assertTrue($f['closed']);
        $this->assertTrue($f['sold']);
        $this->assertTrue($f['complete']);
        $this->assertSame(array(), $f['reasons']);
        $this->assertSame('2022-01-10', $f['acquired']);
        $this->assertSame(1096, $f['days']);
        $this->assertSame(3, $f['sale_marketplace']);
        $this->assertSame(array('343.50', '176.50'), $f['roi']);
        $this->assertSame('194.62', DomainLedger::roiPercent($f['roi']));
    }

    // With no costs there's no ROI, and a held domain counts its days to today
    public function testNoRoiWithoutCostsAndAHeldDomainsDays(): void
    {
        $f = DomainLedger::figures(self::domain(1), array(self::row(1, DomainLedger::TYPE_PURCHASE, '2026-12-01', '0.00'),
            self::row(2, DomainLedger::TYPE_OTHER_INCOME, '2026-12-02', '10.00')), '2026-12-06');
        $this->assertTrue($f['complete']);
        $this->assertNull($f['roi']);
        $this->assertSame(5, $f['days']);
        $this->assertFalse($f['closed']);
    }

    // Without a Purchase row, Acquired is the date the domain was added and there are no Days Held
    public function testNoPurchaseRow(): void
    {
        $f = DomainLedger::figures(self::domain(1), array(self::row(1, DomainLedger::TYPE_RENEWAL, '2024-01-01', '12.00')), '2026-12-06');
        $this->assertSame('2021-03-04', $f['acquired']);
        $this->assertFalse($f['acquired_purchase']);
        $this->assertNull($f['days']);
        $this->assertSame(array('no-purchase'), $f['reasons']);
        $this->assertNull($f['roi']);
    }

    // A closed domain whose closing date is Unknown, and a Sold one with no Sale row
    public function testAnUnknownClosingDate(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-10', '100.00'));
        $f = DomainLedger::figures(self::domain(DomainLedger::STATUS_SOLD, DomainLedger::NOT_SET), $rows, '2026-12-06');
        $this->assertSame('', $f['closing']);
        $this->assertNull($f['days']);
        $this->assertSame(array('no-sale', 'unknown-date'), $f['reasons']);
        // An Expired domain has no sale to record
        $f = DomainLedger::figures(self::domain(DomainLedger::STATUS_EXPIRED, DomainLedger::NOT_SET), $rows, '2026-12-06');
        $this->assertSame(array('unknown-date'), $f['reasons']);
        $f = DomainLedger::figures(self::domain(DomainLedger::STATUS_EXPIRED, '2024-01-10'), $rows, '2026-12-06');
        $this->assertSame(array(), $f['reasons']);
        $this->assertSame(730, $f['days']);
        // With an Unknown closing date any Sale of the current period counts as the recorded sale
        $f = DomainLedger::figures(self::domain(DomainLedger::STATUS_SOLD, DomainLedger::NOT_SET),
            array_merge($rows, array(self::row(2, DomainLedger::TYPE_SALE, '2030-01-01', '1.00'))), '2026-12-06');
        $this->assertSame(array('unknown-date'), $f['reasons']);
    }

    // Every Purchase after the closing date: the first Purchase sets Acquired, and only rows up to the closing date count
    // toward the period
    public function testEveryPurchaseAfterTheClosingDate(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2025-03-01', '100.00'),
            self::row(2, DomainLedger::TYPE_SALE, '2024-12-01', '300.00'));
        $f = DomainLedger::figures(self::domain(DomainLedger::STATUS_SOLD, '2025-01-01'), $rows, '2026-12-06');
        $this->assertTrue($f['after_closing']);
        $this->assertSame('2025-03-01', $f['acquired']);
        $this->assertNull($f['days']);
        $this->assertContains('purchase-after-closing', $f['reasons']);
        $this->assertNotContains('no-sale', $f['reasons']);
    }

    // A domain sold, bought back, and sold again without a second Sale row has no sale recorded for its current period,
    // also when the sale and the buyback are on the same day
    public function testABuybackSoldAgainWithoutASecondSale(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2020-01-01', '100.00'),
            self::row(2, DomainLedger::TYPE_SALE, '2021-06-01', '300.00'),
            self::row(3, DomainLedger::TYPE_PURCHASE, '2022-01-01', '200.00'));
        $f = DomainLedger::figures(self::domain(DomainLedger::STATUS_SOLD, '2023-01-01'), $rows, '2026-12-06');
        $this->assertSame('2022-01-01', $f['acquired']);
        $this->assertSame(3, $f['acquire_id']);
        $this->assertFalse($f['recorded_sale']);
        $this->assertSame(array('no-sale'), $f['reasons']);
        // Every row still counts toward the money
        $this->assertSame('300.00', $f['costs']);
        $this->assertSame('300.00', $f['income']);

        // The same day: the Sale is linked to the first Purchase, and the buyback (a higher id) starts the new period
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2020-01-01', '100.00'),
            self::row(2, DomainLedger::TYPE_SALE, '2021-06-01', '300.00', array('period_id' => 1)),
            self::row(3, DomainLedger::TYPE_PURCHASE, '2021-06-01', '200.00'));
        $f = DomainLedger::figures(self::domain(DomainLedger::STATUS_SOLD, '2021-06-01'), $rows, '2026-12-06');
        $this->assertSame(3, $f['acquire_id']);
        $this->assertSame(array('no-sale'), $f['reasons']);
        // and a held domain bought back has its earlier sale outside its period, so it isn't flagged sale_not_sold
        $f = DomainLedger::figures(self::domain(1), $rows, '2026-12-06');
        $this->assertFalse($f['sale_not_sold']);
        $this->assertSame(array(), $f['reasons']);
    }

    // Instalment sales: every Sale row adds to the income, and the first one is the recorded sale
    public function testInstalmentSales(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2020-01-01', '100.00'),
            self::row(2, DomainLedger::TYPE_SALE, '2021-01-01', '250.00'),
            self::row(3, DomainLedger::TYPE_SALE, '2021-02-01', '250.00'),
            self::row(4, DomainLedger::TYPE_SALE, '2021-03-01', '250.00'));
        $f = DomainLedger::figures(self::domain(DomainLedger::STATUS_SOLD, '2021-01-01'), $rows, '2026-12-06');
        $this->assertSame('750.00', $f['sale_price']);
        $this->assertSame('650.00', $f['profit']);
        $this->assertTrue($f['recorded_sale']);
        $this->assertSame(array(), $f['reasons']);
    }

    // A Sale on a held domain's current period: recorded, but not marked Sold
    public function testASaleRecordedButNotMarkedSold(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2020-01-01', '100.00'),
            self::row(2, DomainLedger::TYPE_SALE, '2021-01-01', '250.00'));
        $f = DomainLedger::figures(self::domain(1), $rows, '2026-12-06');
        $this->assertTrue($f['sale_not_sold']);
        $this->assertFalse($f['closed']);
    }

    // A row without a conversion rate is counted, its amount is left out of the totals, and the figures are incomplete.
    // Rows converted at a stored rate give the oldest rate's date, and At Fee rows are counted.
    public function testRatesAndSources(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2020-01-01', '100.00', array('rate_kind' => 'stored', 'rate_date' => '2026-11-02 10:00:00')),
            self::row(2, DomainLedger::TYPE_RENEWAL, '2021-01-01', null, array('rate_kind' => 'none')),
            self::row(3, DomainLedger::TYPE_RENEWAL, '2022-01-01', '12.00', array('rate_kind' => 'stored', 'rate_date' => '2026-10-01 10:00:00',
                'source' => DomainLedger::SOURCE_AT_FEE)));
        $f = DomainLedger::figures(self::domain(1), $rows, '2026-12-06');
        $this->assertSame('112.00', $f['costs']);
        $this->assertSame(1, $f['no_rate']);
        $this->assertSame(2, $f['stored']);
        $this->assertSame('2026-10-01', $f['oldest_rate']);
        $this->assertSame(1, $f['at_fee']);
        $this->assertSame(array('no-rate'), $f['reasons']);
        $this->assertNull($f['roi']);
    }

    // With estimates asked for, a domain with estimated years is incomplete for that reason
    public function testEstimatedYearsMakeTheFiguresIncomplete(): void
    {
        $domain = self::domain(1, '2022-01-01', array('expiry_date' => '2026-01-01',
            'fee' => array('amount' => '12.00', 'currency_id' => 1, 'value' => '12.00')));
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01', '100.00'));
        $f = DomainLedger::figures($domain, $rows, '2026-12-06', true);
        $this->assertSame(array('estimated'), $f['reasons']);
        $this->assertSame(3, $f['estimate']['years']);
        $this->assertSame('36.00', $f['estimate']['amount']);
        // and without, the estimate isn't worked out
        $this->assertNull(DomainLedger::figures($domain, $rows, '2026-12-06')['estimate']);
    }

    // Ownership periods: the latest Purchase at or before a position (date, then id), and a linked Sale in its
    // Purchase's period whatever its date
    public function testOwnershipPeriods(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2020-01-01', '1.00'),
            self::row(3, DomainLedger::TYPE_PURCHASE, '2021-06-01', '1.00'),
            self::row(2, DomainLedger::TYPE_SALE, '2021-06-01', '1.00'),
            self::row(4, DomainLedger::TYPE_SALE, '2022-01-01', '1.00', array('period_id' => 1)));
        $this->assertSame(0, DomainLedger::periodAt($rows, '2019-12-31'));
        $this->assertSame(1, DomainLedger::periodAt($rows, '2021-06-01', 2));
        $this->assertSame(3, DomainLedger::periodAt($rows, '2021-06-01'));
        $this->assertSame(1, DomainLedger::periodAt($rows, '2021-06-01', PHP_INT_MAX, array(3)));
        $this->assertSame(1, DomainLedger::periodOf($rows, $rows[2]));
        $this->assertSame(1, DomainLedger::periodOf($rows, $rows[3]));
        $this->assertSame(3, DomainLedger::periodOf($rows, $rows[1]));
        $this->assertSame(array(1, 2, 3, 4), array_column(DomainLedger::sorted($rows), 'id'));
        $this->assertSame(3, (int) DomainLedger::latestPurchase($rows)['id']);
        $this->assertNull(DomainLedger::latestPurchase(array($rows[2])));
        $this->assertSame(3, DomainLedger::saleLink($rows, '2026-01-01'));
    }

    // A Sale sets an Unknown closing date only inside its own period, and only as the period's one Sale inside it
    public function testASaleSettingTheClosingDate(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2026-01-01', '1.00'),
            self::row(2, DomainLedger::TYPE_PURCHASE, '2026-06-01', '1.00'));
        // a May Sale linked to June can't be June's closing date (it's before June), and linked to January it can
        $may_june = array('id' => 3, 'type' => DomainLedger::TYPE_SALE, 'date' => '2026-05-01', 'period_id' => 2);
        $this->assertFalse(DomainLedger::saleSetsClosing(array_merge($rows, array($may_june)), $may_june));
        $may_january = array('period_id' => 1) + $may_june;
        $this->assertTrue(DomainLedger::saleSetsClosing(array_merge($rows, array($may_january)), $may_january));
        // a second Sale of that period inside it stops it
        $other = array('id' => 4, 'type' => DomainLedger::TYPE_SALE, 'date' => '2026-03-01', 'period_id' => 1);
        $this->assertFalse(DomainLedger::saleSetsClosing(array_merge($rows, array($may_january, $other)), $may_january));
    }

    // The "Sale Of" choices name each Purchase, with its position when two share a date
    public function testSaleOfChoices(): void
    {
        $rows = array(array('id' => 5, 'type' => 1, 'date' => '2026-01-01', 'amount' => '10.00', 'currency_id' => 1),
            array('id' => 6, 'type' => 1, 'date' => '2026-01-01', 'amount' => '20.00', 'currency_id' => 2),
            array('id' => 7, 'type' => 1, 'date' => '2026-02-01', 'amount' => '30.00', 'currency_id' => 1),
            array('id' => 8, 'type' => 5, 'date' => '2026-03-01', 'amount' => '40.00', 'currency_id' => 1));
        $choices = DomainLedger::saleOfChoices($rows, array(1 => 'USD', 2 => 'EUR'));
        $this->assertSame(array(5 => '2026-01-01, 10.00 USD (first that day)', 6 => '2026-01-01, 20.00 EUR (second that day)',
            7 => '2026-02-01, 30.00 USD'), $choices);
        $this->assertSame(array(6 => '2026-01-01, 20.00 EUR', 7 => '2026-02-01, 30.00 USD'), DomainLedger::saleOfChoices($rows, array(1 => 'USD', 2 => 'EUR'), 5));
    }

    // The viewer rule (section 5): the amount when the viewer's currency is the currency paid, the booked amount when
    // it's the booked currency, otherwise the amount converted at the viewer's stored rate and rounded on its own, or
    // NULL with no rate (a 0.0000 rate counts as none)
    public function testTheViewerRule(): void
    {
        $sql = DomainLedger::viewerSql('dt', 'cc', 7);
        $paid = strpos($sql, "WHEN dt.currency_id = '7' THEN CAST(dt.amount AS DECIMAL(65,2))");
        $booked = strpos($sql, "WHEN dt.booked_currency_id = '7' THEN CAST(dt.booked_amount AS DECIMAL(65,2))");
        $stored = strpos($sql, 'WHEN cc.conversion > 0 THEN ROUND(CAST(dt.amount AS DECIMAL(65,2)) * CAST(cc.conversion AS DECIMAL(65,4)), 2) ELSE NULL END AS value');
        $this->assertNotFalse($paid);
        $this->assertGreaterThan($paid, $booked);
        $this->assertGreaterThan($booked, $stored);
        $this->assertStringContainsString("THEN 'paid'", $sql);
        $this->assertStringContainsString("THEN 'booked'", $sql);
        $this->assertStringContainsString("THEN 'stored' ELSE 'none' END AS rate_kind", $sql);
        // The id is always a whole number
        $this->assertStringContainsString("dt.currency_id = '1' THEN", DomainLedger::viewerSql('dt', 'cc', "1' OR '1"));
        $join = DomainLedger::viewerJoin('dt', 'cc', 4);
        $this->assertStringContainsString('cc.currency_id = dt.currency_id', $join);
        $this->assertStringContainsString("cc.user_id = '4'", $join);
    }

    // Dates: real dates only, from the earliest date to today, and whole years and months added with month ends kept
    public function testDates(): void
    {
        $this->assertTrue(DomainLedger::isRealDate('2024-02-29'));
        foreach (array('2025-02-29', '0000-00-00', '2026-1-1', '', null) as $date) $this->assertFalse(DomainLedger::isRealDate($date), (string) $date);
        $this->assertTrue(DomainLedger::dateInRange('1985-01-01', '2026-12-06'));
        $this->assertFalse(DomainLedger::dateInRange('1984-12-31', '2026-12-06'));
        $this->assertFalse(DomainLedger::dateInRange('2026-12-07', '2026-12-06'));
        $this->assertSame('2025-02-28', DomainLedger::addYears('2024-02-29', 1));
        $this->assertSame('2028-02-29', DomainLedger::addYears('2024-02-29', 4));
        $this->assertSame('2026-02-28', DomainLedger::addMonths('2025-08-31', 6));
        $this->assertSame('2025-02-28', DomainLedger::addMonths('2025-08-31', -6));
        $this->assertSame(366, DomainLedger::daysBetween('2024-01-01', '2025-01-01'));
        $this->assertSame(-1, DomainLedger::daysBetween('2024-01-02', '2024-01-01'));
        // by the calendar, so dates past 2038 work on 32-bit PHP too
        $this->assertSame(365, DomainLedger::daysBetween('2037-06-01', '2038-06-01'));
        $this->assertSame(-3652058, DomainLedger::daysBetween('9999-12-31', '0001-01-01'));
    }

    // A marketplace named by a Profit and Loss entry can't be deleted, counted whenever the ledger's table exists, after
    // the listings and offers and before the delete
    public function testAMarketplaceUsedByAnEntryCantBeDeleted(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/assets/edit/marketplace.php');
        $count = strpos($source, "DomainMOD\\DomainInvesting::tableExists(\$pdo, 'domain_transactions', 'marketplace_id')");
        $this->assertNotFalse($count);
        $this->assertStringContainsString("FROM domain_transactions\n                WHERE marketplace_id = :mpid", substr($source, $count, 400));
        $refusal = strpos($source, '} elseif ($entries > 0) {');
        $this->assertGreaterThan(strpos($source, '} elseif ($offers > 0) {'), $refusal);
        $this->assertGreaterThan($refusal, strpos($source, "\$history_op->deleting('market', array(\$mpid));"));
        $this->assertGreaterThan($count, $refusal);
        // And its Danger Zone says so before the delete is tried (small fixes batch 4), as the User Guide does
        $this->assertStringContainsString("It can only be deleted when no domains are listed on it, no offers or inquiries came from it, and no Profit and Loss entries use it. It can\\'t be undone.", $source);
    }

    // The Offers table's Record the Sale links: accepted Offers (never Inquiries or other outcomes) not used by a ledger
    // row and not dated before the latest Purchase, from one read of the ledger and one of the used offer ids
    public function testTheOffersTableFindsBookableOffersInTwoQueries(): void
    {
        $pdo = new \DomainMOD\Tests\Support\RecordingPdo(array(
            'DISTINCT offer_id' => array(array(array('offer_id' => 12))),
            'WHERE domain_id = :domain_id' => array(array(array('id' => 1, 'type' => DomainLedger::TYPE_PURCHASE, 'date' => '2025-03-01'),
                array('id' => 2, 'type' => DomainLedger::TYPE_RENEWAL, 'date' => '2026-03-01')))));
        $offer = function ($id, $kind, $outcome, $date) {
            return (object) array('id' => $id, 'kind' => $kind, 'outcome' => $outcome, 'offer_date' => $date);
        };
        $offers = array($offer(10, \DomainMOD\DomainOffers::KIND_OFFER, \DomainMOD\DomainOffers::OUTCOME_ACCEPTED, '2026-01-01'),
            $offer(11, \DomainMOD\DomainOffers::KIND_INQUIRY, \DomainMOD\DomainOffers::OUTCOME_ACCEPTED, '2026-01-01'),
            $offer(12, \DomainMOD\DomainOffers::KIND_OFFER, \DomainMOD\DomainOffers::OUTCOME_ACCEPTED, '2026-01-01'),
            $offer(13, \DomainMOD\DomainOffers::KIND_OFFER, \DomainMOD\DomainOffers::OUTCOME_ACCEPTED, '2025-02-28'),
            $offer(14, \DomainMOD\DomainOffers::KIND_OFFER, \DomainMOD\DomainOffers::OUTCOME_OPEN, '2026-01-01'),
            $offer(15, \DomainMOD\DomainOffers::KIND_OFFER, \DomainMOD\DomainOffers::OUTCOME_ACCEPTED, '2025-03-01'));
        $this->assertSame(array(10, 15), DomainLedger::saleOfferIds($pdo, 5, $offers));
        $this->assertCount(2, $pdo->log);
        $this->assertStringContainsString('WHERE domain_id = ?', $pdo->log[1]['sql']);
        // Record the Sale reads the offer once, and only a row it found chooses Sold and fills the Sale block
        $edit = file_get_contents(dirname(__DIR__, 2) . '/domains/edit.php');
        $this->assertStringContainsString("\$sale_offer_ok = \$sale_offer_row !== null\n    && DomainMOD\\DomainLedger::saleOfferProblem(\$pdo, \$did, \$sale_offer_id, \$sale_offer_row['revision']) === '';\nif (\$sale_offer_ok) \$new_active", $edit);
        $this->assertLessThan(strpos($edit, 'DomainLedger::saleOfferProblem($pdo, $did, $sale_offer_id, $sale_offer_row'), strpos($edit, 'DomainOffers::offer($pdo, $did, $sale_offer_id)'));
        $this->assertSame(1, substr_count($edit, 'DomainMOD\\DomainOffers::offer($pdo, $did, $sale_offer_id)'));
        $this->assertStringContainsString('$sale_offer = $sale_offer_row;', $edit);
        // the link carries the restore generation, and one drawn before a restore fills nothing in
        $this->assertStringContainsString("&& DomainMOD\\DomainInvesting::generationHolds(is_string(\$_GET['gen'] ?? null) ? \$_GET['gen']\n        : (string) DomainMOD\\RestoreGeneration::current());", $edit);
        $offer_page = file_get_contents(dirname(__DIR__, 2) . '/domains/offer.php');
        $this->assertStringContainsString("'sale_offer' => \$oid,\n            'gen' => (string) DomainMOD\\RestoreGeneration::current()))", $offer_page);
        $offers = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/DomainOffers.php');
        $this->assertStringContainsString("'sale_offer' => (int) \$row->id, 'gen' => (string) \$generation)))", $offers);
        // Record the Sale's own check reads only the domain's rows (domain_id is indexed, offer_id isn't)
        $pdo = new \DomainMOD\Tests\Support\RecordingPdo(array('FROM domain_offers' => array(array(array('id' => 10, 'kind' => \DomainMOD\DomainOffers::KIND_OFFER,
            'outcome' => \DomainMOD\DomainOffers::OUTCOME_ACCEPTED, 'offer_date' => '2026-01-01', 'revision' => 0)))));
        DomainLedger::saleOfferProblem($pdo, 5, 10);
        $used = $pdo->statementsWith('offer_id = :offer_id');
        $this->assertCount(1, $used);
        $this->assertStringContainsString('domain_id = :domain_id', $used[0]['sql']);
        $this->assertSame(5, $used[0]['params']['domain_id'] ?? $used[0]['params'][':domain_id'] ?? null);
        $this->assertSame(array(), DomainLedger::saleOfferIds(new \DomainMOD\Tests\Support\RecordingPdo(), 5,
            array($offer(11, \DomainMOD\DomainOffers::KIND_INQUIRY, \DomainMOD\DomainOffers::OUTCOME_ACCEPTED, '2026-01-01'))));
        $this->assertStringNotContainsString('saleOfferProblem(', file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/DomainOffers.php'));
    }

    // Every save that books a row with a marketplace locks it first, so a delete can't leave the row naming a marketplace
    // that's gone, and the Sale Date is checked only when the Sale block records a price or fee
    public function testSavesLockTheirMarketplaceAndBlankSalesSkipTheDateChecks(): void
    {
        $root = dirname(__DIR__, 2);
        $add = file_get_contents($root . '/domains/add.php');
        $this->assertMatchesRegularExpression('/lockMarketplaces\(\$pdo,\s*array\(\(int\) \$purchase_values\[\'marketplace_id\'\]\)\)/', $add);
        $this->assertLessThan(strpos($add, "'type' => DomainMOD\\DomainLedger::TYPE_PURCHASE"), strpos($add, "\$purchase_values['marketplace_id']))"));
        $edit = file_get_contents($root . '/domains/edit.php');
        $this->assertMatchesRegularExpression('/lockMarketplaces\(\$pdo,\s*array\(\(int\) \$sale_values\[\'marketplace_id\'\]\)\)/', $edit);
        $this->assertLessThan(strpos($edit, "'type' => DomainMOD\\DomainLedger::TYPE_SALE,"), strpos($edit, "\$sale_values['marketplace_id']))"));
        $this->assertStringContainsString("if (\$sale_recorded && \$status_date_changed", $edit);
        $this->assertStringContainsString("if (\$sale_recorded) {\n            \$sale_latest", $edit);
        $this->assertStringContainsString("elseif (\$sale_books && \$sale_recorded)", $edit);
        $csv = file_get_contents($root . '/classes/DomainMOD/Csv.php');
        $this->assertLessThan(strpos($csv, 'DomainInvesting::lockMarketplaces($this->deeb->cnxx'), strpos($csv, '$this->deeb->cnxx->beginTransaction()'));
    }

    // A booked amount typed while another default currency was shown never survives a redraw under the new label: the
    // Sale block and Add Entry clear it even when another field was wrong, and the Purchase block clears it whenever the
    // form comes back without a resolved amount
    public function testBookedAmountsAreClearedWhenTheirCurrencyChanged(): void
    {
        $root = dirname(__DIR__, 2);
        $edit = file_get_contents($root . '/domains/edit.php');
        $this->assertStringContainsString("if ((\$sale_state['booked'] !== '' || \$sale_state['fee_booked'] !== '')\n            && (string) \$sale_booked_currency[0] !== \$sale_state['booked_currency_id'])", $edit);
        $ledger = file_get_contents($root . '/domains/ledger.php');
        $redraw = strpos($ledger, '// The form comes back with its errors');
        $this->assertNotFalse($redraw);
        $this->assertStringContainsString("if (\$state['booked_amount'] !== '' && \$drawn_booked_currency !== (string) \$booked_currency_id)", substr($ledger, $redraw, 800));
        $add = file_get_contents($root . '/domains/add.php');
        // an account moved to another registrar meanwhile sends the form back quoting that registrar's fee
        $moved = substr($add, strpos($add, '// The form comes back quoting the fee of the registrar the account is under now'), 900);
        $this->assertStringContainsString("(int) \$purchase_account['registrar_id'], \$tld, \$new_privacy", $moved);
        $this->assertStringContainsString("\$purchase_resolved_text = \$purchase_moved === null ? ''", $moved);
        $this->assertMatchesRegularExpression("/\\} else \\{\\n\\s+\\/\\/ Without a resolved amount, a typed booked amount is cleared[^}]+\\\$purchase_state\\['booked'\\] = '';/", $add);
    }

    // The edit page uses a posted Status Date only while Sold or Expired is chosen, and Add Entry's Sale Of starts on
    // "Go by the sale's date" rather than the purchase for today
    public function testHiddenStatusDatesAndSaleOfDefaults(): void
    {
        $root = dirname(__DIR__, 2);
        $edit = file_get_contents($root . '/domains/edit.php');
        $this->assertStringContainsString("\$status_date_changed = \$status_date_field_shown && DomainMOD\\DomainInvesting::isClosedStatus(\$new_active)", $edit);
        $ledger = file_get_contents($root . '/domains/ledger.php');
        $this->assertStringNotContainsString("\$state['period_id'] = (string) DomainMOD\\DomainLedger::saleLink(", $ledger);
        $this->assertStringContainsString("showDropdownOption('0', _(\"Go by the sale's date\"), \$state['period_id'])", $ledger);
    }

    // Profit and Loss missing while the for-sale part is there (so the database is upgraded) always needs repair, whether
    // its table is unsound, misshapen, or missing, and before the update it comes with the update
    public function testTheUnavailableMessageSaysRepairOnceUpgraded()
    {
        $pdo = new \PDO('sqlite::memory:');
        $cache = new \ReflectionProperty(\DomainMOD\DomainInvesting::class, 'available');
        try {
            $cache->setValue(null, array(spl_object_id($pdo) . ':' . \DomainMOD\DomainInvesting::FOR_SALE => true,
                spl_object_id($pdo) . ':' . \DomainMOD\DomainInvesting::LEDGER => false));
            $this->assertStringStartsWith('The Profit and Loss table needs repair', DomainLedger::unavailableMessage($pdo));
            $cache->setValue(null, array(spl_object_id($pdo) . ':' . \DomainMOD\DomainInvesting::FOR_SALE => false,
                spl_object_id($pdo) . ':' . \DomainMOD\DomainInvesting::LEDGER => false));
            $this->assertSame(\DomainMOD\DomainInvesting::unavailableMessage(), DomainLedger::unavailableMessage($pdo));
        } finally {
            \DomainMOD\DomainInvesting::resetAvailable();
        }
    }

    // A Purchase, a Sale with a price or fee, or Record These Renewals posted after Profit and Loss went (a form drawn
    // while it was there) refuses the whole write rather than leaving the entry out without a word
    public function testLostLedgerRequestsAreRefused()
    {
        $root = dirname(__DIR__, 2);
        $add = file_get_contents($root . '/domains/add.php');
        $this->assertMatchesRegularExpression('/if \(!\$ledger_available && \(int\) \(\$_POST\[DomainMOD\\\\DomainLedger::PURCHASE_TICK\] \?\? 0\) === 1\) \{\s+\$_SESSION\[\'s_message_danger\'\] = \(\$_SESSION\[\'s_message_danger\'\] \?\? \'\'\) \. DomainMOD\\\\DomainLedger::unavailableMessage\(\$pdo\) \. \'<BR>\';\s+\$purchase_valid = false;/', $add);
        $edit = file_get_contents($root . '/domains/edit.php');
        $this->assertMatchesRegularExpression('/if \(\$sale_lost\[\'price\'\] !== \'\' \|\| \$sale_lost\[\'fee\'\] !== \'\'\) \{\s+[^\n]+unavailableMessage\(\$pdo\)[^\n]+\s+\$sale_valid = false;/', $edit);
        $bulk = file_get_contents($root . '/bulk/main/index.php');
        $this->assertMatchesRegularExpression('/&& !\$bulk_ledger && \(int\) \(\$_POST\[\'new_record_renewals\'\] \?\? 0\) === 1\) \{\s+[^\n]+unavailableMessage\(\$pdo\)[^\n]+\s+\$submission_failed = 1;/', $bulk);
        // and so is Mark as Sold's Sale Date
        $this->assertMatchesRegularExpression('/if \(!\$bulk_ledger && is_string\(\$_POST\[\'new_bulk_sale_date\'\] \?\? null\) && trim\(\$_POST\[\'new_bulk_sale_date\'\]\) !== \'\'\) \{\s+[^\n]+unavailableMessage\(\$pdo\)[^\n]+\s+\$submission_failed = 1;/', $bulk);
        // Record These Renewals starts from the user's default on the Next Step post that opens the form
        $this->assertStringContainsString("\$bulk_record_ticked = \$_SERVER['REQUEST_METHOD'] === 'POST' && isset(\$_POST['raw_domain_list']) ? \$bulk_record_renewals", $bulk);
        // (the bulk refusal comes before the check that renews nothing once a submission has failed)
        $this->assertLessThan(strpos($bulk, 'if (($action == "RENEW" || $action == "FR") && ($submission_failed ?? 0) == 1)'),
            strpos($bulk, "&& !\$bulk_ledger && (int) (\$_POST['new_record_renewals'] ?? 0) === 1)"));
    }

    // System Settings saves "Tick 'Record Renewals' by Default" only from a form that showed it, so a form drawn while
    // Profit and Loss wasn't there never turns it off
    public function testTheRecordRenewalsSettingIsSavedOnlyFromAFormThatShowedIt()
    {
        $settings = file_get_contents(dirname(__DIR__, 2) . '/admin/settings/index.php');
        $this->assertStringContainsString("\$record_renewals_saved = \$record_renewals_available && (int) (\$_POST['new_record_renewals_shown'] ?? 0) === 1;", $settings);
        $this->assertStringContainsString("\$record_renewals_saved ? array('record_renewals') : array()", $settings);
        $this->assertStringContainsString("\$new_record_renewals = \$record_renewals_saved ? ((int) (\$_POST['new_record_renewals'] ?? 0) === 1 ? 1 : 0)\n    : (\$record_renewals_available ? (int) \$pdo->query(\"SELECT record_renewals FROM settings LIMIT 1\")->fetchColumn() : 1);", $settings);
        $this->assertStringContainsString('($record_renewals_saved ? "record_renewals = :new_record_renewals,', $settings);
        $this->assertStringContainsString("if (\$record_renewals_saved) \$stmt->bindValue('new_record_renewals'", $settings);
        $this->assertMatchesRegularExpression("/if \\(\\\$record_renewals_available\\) \\{\\s+echo \\\$form->showSwitch\\([^\\n]+'new_record_renewals'[^\\n]+\\s+echo \\\$form->showInputHidden\\('new_record_renewals_shown', '1'\\);/", $settings);
    }

    // The edit page fetches missing rates for a domain with entries (into the stored default currency) before it draws
    // anything, and reads its Profit and Loss section in one snapshot, so the currency and its rates agree
    public function testTheEditPageFetchesRatesAndReadsTheSectionInOneSnapshot()
    {
        $edit = file_get_contents(dirname(__DIR__, 2) . '/domains/edit.php');
        $fetch = strpos($edit, '$rates_for_ledger = $ledger_available && DomainMOD\\DomainLedger::rowsForDomain($pdo, $did);');
        $this->assertNotFalse($fetch);
        // one lookup for the Offers and Profit and Loss sections together, into the stored currency with entries
        $this->assertSame(1, substr_count($edit, '->ensureRates('));
        $this->assertStringContainsString("? DomainMOD\\DomainLedger::defaultCurrency(\$pdo, \$_SESSION['s_user_id'] ?? 0)[1] : (\$_SESSION['s_default_currency'] ?? ''));", substr($edit, $fetch, 600));
        $this->assertLessThan(strpos($edit, "require_once DIR_INC . '/doctype.inc.php';"), $fetch);
        $this->assertMatchesRegularExpression('/DomainMOD\\\\ListQuery::readInSnapshot\(\$pdo,\s+function \(\) use \([^)]*\) \{\s+return DomainMOD\\\\DomainLedger::editSection\(/', $edit);
    }

    // The Status Date starts as the stored date only for a Sold or Expired domain, and blank for any other, and counts as
    // changed only against the value it started with (so any date typed for an open domain is kept)
    public function testTheStatusDateStartsAtTodayForAnOpenDomain()
    {
        $edit = file_get_contents(dirname(__DIR__, 2) . '/domains/edit.php');
        $this->assertStringContainsString("\$status_date_initial = isset(\$_POST['new_status_date_initial']) ? \$posted_string('new_status_date_initial') : \$status_date_drawn;", $edit);
        $this->assertStringContainsString("&& \$status_date_posted !== \$status_date_initial;", $edit);
        $this->assertStringContainsString(": (DomainMOD\\DomainInvesting::isClosedStatus(\$stored_active) ? \$drawn_status_date : '');", $edit);
        $this->assertStringContainsString("_('The day the domain was sold or expired. Leave it blank for the Sale Date, or for today without a sale.')", $edit);
        $this->assertStringContainsString("echo \$form->showInputHidden('new_status_date_initial', \$status_date_start);", $edit);
    }

    // A Sale block posted after the domain's status changed is refused before the other checks (so an error elsewhere
    // never draws the form again without it), and a Record These Renewals form drawn before a restore books nothing
    public function testStaleSalesAndPreRestoreRenewalFormsAreRefused()
    {
        $root = dirname(__DIR__, 2);
        $edit = file_get_contents($root . '/domains/edit.php');
        $early = strpos($edit, "if (\$sale_revision_now === false || (string) \$sale_revision_now !== \$sale_state['status_revision']) {");
        $this->assertNotFalse($early);
        $this->assertLessThan(strpos($edit, 'DomainMOD\\DomainLedger::saleChecked($form, $sale_state'), $early);
        $this->assertStringContainsString('DomainLedger::statusChangedMessage()', substr($edit, $early, 300));
        // (and a posted sale drawn again after the domain was marked Sold keeps its marker and drawn revision, so the next
        // Save is refused rather than dropping it)
        $kept = strpos($edit, "if (!\$sale_block_drawn && isset(\$_POST[DomainMOD\\DomainLedger::SALE_MARKER]) && \$new_active === DomainMOD\\DomainLedger::STATUS_SOLD) {");
        // (outside the status columns' check, so it holds whatever part is missing)
        $this->assertGreaterThan(strrpos(substr($edit, 0, $kept), 'if ($status_columns) {'), strrpos(substr($edit, 0, $kept), "\n}\n"));
        $this->assertNotFalse($kept);
        foreach (array("showInputHidden(DomainMOD\\DomainLedger::SALE_MARKER, '1');",
            "foreach (DomainMOD\\DomainLedger::saleState(\$_POST) as \$sale_key => \$sale_value) {",
            "showInputHidden('new_sale_' . \$sale_key, \$sale_value);") as $field) {
            $this->assertStringContainsString($field, substr($edit, $kept, 1200));
        }
        // (every key saleState() reads is a field named new_sale_ and the key)
        $ledger = file_get_contents($root . '/classes/DomainMOD/DomainLedger.php');
        $state = substr($ledger, strpos($ledger, 'public static function saleState('), 1400);
        preg_match_all("/'([a-z_]+)' => \\\$text\\(\\\$post\\['new_sale_([a-z_]+)'\\]/", $state, $pairs);
        $this->assertCount(13, $pairs[1]);
        $this->assertSame($pairs[1], $pairs[2]);
        $bulk = file_get_contents($root . '/bulk/main/index.php');
        $this->assertStringContainsString("'generation' => (string) DomainMOD\\RestoreGeneration::current()), time()));", $bulk);
        $this->assertMatchesRegularExpression('/\} elseif \(!DomainMOD\\\\DomainInvesting::generationHolds\(\(string\) \(\$bulk_token_data\[\'generation\'\] \?\? \'\'\)\)\) \{[^}]+RestoreGeneration::changedMessage\(\)[^}]+\$submission_failed = 1;/', $bulk);
    }

    // A refused Purchase, Record These Renewals, or Mark as Sold Sale Date is kept on the form drawn again, so pressing
    // the button again is refused again
    public function testRefusedLedgerRequestsAreKeptOnTheRedraw()
    {
        $root = dirname(__DIR__, 2);
        $add = file_get_contents($root . '/domains/add.php');
        $this->assertMatchesRegularExpression('/\} elseif \(\(int\) \(\$_POST\[DomainMOD\\\\DomainLedger::PURCHASE_TICK\] \?\? 0\) === 1\) \{[^}]+showInputHidden\(DomainMOD\\\\DomainLedger::PURCHASE_TICK, \'1\'\);/', $add);
        $bulk = file_get_contents($root . '/bulk/main/index.php');
        $this->assertMatchesRegularExpression('/\} elseif \(\(int\) \(\$_POST\[\'new_record_renewals\'\] \?\? 0\) === 1\) \{[^}]+showInputHidden\(\'new_record_renewals\', \'1\'\);/', $bulk);
        $this->assertMatchesRegularExpression('/\} elseif \(\$action == "S" && is_string\(\$_POST\[\'new_bulk_sale_date\'\] \?\? null\) && trim\(\$_POST\[\'new_bulk_sale_date\'\]\) !== \'\'\) \{[^}]+showInputHidden\(\'new_bulk_sale_date\', trim\(\$_POST\[\'new_bulk_sale_date\'\]\)\);/', $bulk);
    }

    // A Status Date typed before the status columns went missing or misshapen is refused, and kept on the redraw
    public function testALostStatusDateIsRefusedAndKept()
    {
        $edit = file_get_contents(dirname(__DIR__, 2) . '/domains/edit.php');
        $this->assertStringContainsString("\$status_date_lost = !\$status_columns && isset(\$_POST['new_status_revision'], \$_POST['new_status_date'])\n    && DomainMOD\\DomainInvesting::isClosedStatus(\$new_active) && \$status_date_posted !== \$status_date_initial;", $edit);
        $this->assertMatchesRegularExpression('/if \(\$status_date_lost\) \{\s+[^\n]+unavailableMessage\(\$pdo\)[^\n]+\s+\$status_valid = false;/', $edit);
        $this->assertStringContainsString("foreach (array('new_status_date', 'new_status_revision', 'new_status_date_drawn', 'new_status_date_initial') as \$status_field) {", $edit);
    }

    // "Add the sale" opens Add Entry with Sale chosen (a type the link names, if it's a real one), and confirming a renewal
    // checks the restore generation as every other ledger write does
    public function testAddTheSaleOpensASaleAndRenewalsCheckTheGenerationAsWritesDo()
    {
        $root = dirname(__DIR__, 2);
        $ledger = file_get_contents($root . '/classes/DomainMOD/DomainLedger.php');
        $this->assertStringContainsString("\$esc(\$add_link . '&type=' . self::TYPE_SALE) . '\">' . \$esc(_('Add the sale'))", $ledger);
        $page = file_get_contents($root . '/domains/ledger.php');
        $this->assertStringContainsString("\$link_type = is_string(\$_GET['type'] ?? null) && ctype_digit(\$_GET['type'])\n        && isset(DomainMOD\\DomainLedger::types()[(int) \$_GET['type']]) ? (int) \$_GET['type'] : DomainMOD\\DomainLedger::TYPE_PURCHASE;", $page);
        $this->assertStringContainsString("if (!DomainMOD\\DomainInvesting::generationHolds((string) \$renewal['generation'])) return 'restore';", $page);
        // (a Sale for a Sold domain starts on its closing date)
        $this->assertStringContainsString("SELECT domain, active, status_date, status_revision", $page);
        $this->assertMatchesRegularExpression('/\$link_date = \$link_type === DomainMOD\\\\DomainLedger::TYPE_SALE && \(int\) \$domain_row\[\'active\'\] === DomainMOD\\\\DomainLedger::STATUS_SOLD\s+&& DomainMOD\\\\DomainLedger::isRealDate\(\(string\) \$domain_row\[\'status_date\'\]\)/', $page);
        $this->assertStringContainsString("'type' => (string) \$link_type, 'date' => \$link_date,", $page);
        $this->assertStringContainsString("&& (string) \$domain_row['status_date'] <= (string) \$today ? (string) \$domain_row['status_date'] : \$today;", $page);
        $this->assertStringNotContainsString('RestoreGeneration::matches(', $page);
    }

    // Add Domain's form drawn before a restore clears the Purchase's marketplace and currencies too, since their ids may
    // name others now
    public function testARestoreClearsThePurchasesIds()
    {
        $add = file_get_contents(dirname(__DIR__, 2) . '/domains/add.php');
        $this->assertMatchesRegularExpression("/\\\$for_sale_state\\['currency_id'\\] = 0;\\s+\\/\\/[^\\n]+\\n\\s+if \\(\\\$ledger_available\\) \\{\\s+\\\$purchase_state\\['marketplace_id'\\] = '0';\\s+\\\$purchase_state\\['currency_id'\\] = '';\\s+\\\$purchase_state\\['booked_currency_id'\\] = '';/", $add);
        $this->assertMatchesRegularExpression("/\\\$purchase_state\\['booked'\\] = '';\\s+\\/\\/[^\\n]+\\n\\s+\\\$purchase_state\\['amount'\\] = '';/", $add);
    }
}
