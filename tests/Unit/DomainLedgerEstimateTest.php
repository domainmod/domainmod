<?php
/**
 * /tests/Unit/DomainLedgerEstimateTest.php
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
 * Profit and Loss's estimated renewals (5.01.0, see the Profit and Loss plan, sections 9 and 14): the yearly slots from
 * Acquired to the expiry date, the coverage each recorded row gives, and the slots left to estimate
 */
class DomainLedgerEstimateTest extends TestCase
{
    private static function row($id, $type, $date, $years = 1, array $extra = array())
    {
        return $extra + array('id' => $id, 'type' => $type, 'date' => $date, 'years' => $years, 'paid_through' => DomainLedger::NOT_SET,
            'method' => $type === DomainLedger::TYPE_PURCHASE ? DomainLedger::METHOD_AFTERMARKET : 0, 'marketplace_id' => 0,
            'source' => DomainLedger::SOURCE_ENTERED, 'period_id' => 0, 'value' => '1.00', 'rate_kind' => 'paid', 'rate_date' => '');
    }

    // The estimate for a domain's rows, as figures() works it out: its estimated slots' start dates, or null when it
    // can't be estimated
    private static function estimated(array $rows, $expiry, $today = '2026-12-06', $fee_value = '12.00', $active = 1, $closing = '')
    {
        $domain = array('active' => $active, 'status_date' => $closing === '' ? DomainLedger::NOT_SET : $closing, 'added' => '2020-01-01',
            'expiry_date' => $expiry, 'fee' => $fee_value === false ? null : array('amount' => '12.00', 'currency_id' => 1, 'value' => $fee_value));
        $estimate = DomainLedger::figures($domain, $rows, $today, true)['estimate'];
        return $estimate['possible'] ? $estimate : null;
    }

    private static function starts($estimate)
    {
        return array_column($estimate['slots'], 0);
    }

    // The slots run from Acquired to the one ending on the anniversary nearest the expiry date within 15 days, otherwise
    // the one holding the date six months before it
    public function testTheSlots(): void
    {
        $this->assertSame(array('2022-01-01', '2023-01-01', '2024-01-01', '2025-01-01'), DomainLedger::slots('2022-01-01', '2026-01-01'));
        // January 16 on a January 1 anniversary is still that anniversary, and January 17 falls back to six months before
        $this->assertSame(DomainLedger::slots('2022-01-01', '2026-01-01'), DomainLedger::slots('2022-01-01', '2026-01-16'));
        $this->assertSame(DomainLedger::slots('2022-01-01', '2026-01-01'), DomainLedger::slots('2022-01-01', '2026-01-17'));
        // a drifted renewal: an expiry in September is in the slot holding March
        $this->assertSame(array('2022-01-01', '2023-01-01', '2024-01-01', '2025-01-01', '2026-01-01'), DomainLedger::slots('2022-01-01', '2026-09-01'));
        // February 29 slots fall on February 28 in other years
        $this->assertSame(array('2024-02-29', '2025-02-28', '2026-02-28'), DomainLedger::slots('2024-02-29', '2027-02-28'));
        // an expiry before Acquired still has slot 0, and a date that isn't real has none
        $this->assertSame(array('2022-01-01'), DomainLedger::slots('2022-01-01', '2020-01-01'));
        $this->assertSame(array(), DomainLedger::slots('2022-01-01', '0000-00-00'));
    }

    // With only the Purchase, every later slot up to today is estimated, at the fee as it is now
    public function testOnlyThePurchase(): void
    {
        $estimate = self::estimated(array(self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01', 0)), '2026-01-01');
        $this->assertSame(array('2023-01-01', '2024-01-01', '2025-01-01'), self::starts($estimate));
        $this->assertSame('36.00', $estimate['amount']);
        $this->assertSame(0, $estimate['no_rate']);
    }

    // A Hand Registered Purchase's years cover its first slots, and an aftermarket one without years covers slot 0
    public function testThePurchasesYears(): void
    {
        $hand = self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01', 2, array('method' => DomainLedger::METHOD_HAND));
        $this->assertSame(array('2024-01-01', '2025-01-01'), self::starts(self::estimated(array($hand), '2026-01-01')));
    }

    // A renewal with a paid_through covers the slots ending at it, and a multi-year row covers every one of its years
    public function testPaidThroughCoverage(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01', 0),
            self::row(2, DomainLedger::TYPE_RENEWAL, '2022-12-20', 1, array('paid_through' => '2024-01-01')));
        $this->assertSame(array('2024-01-01', '2025-01-01'), self::starts(self::estimated($rows, '2026-01-01')));
        $rows[1] = self::row(2, DomainLedger::TYPE_RENEWAL, '2022-12-20', 3, array('paid_through' => '2026-01-01'));
        $this->assertSame(array(), self::starts(self::estimated($rows, '2026-01-01')));
    }

    // A dated row without a paid_through covers the slot its date falls in, a multi-year one the slots after it, and a
    // late or early receipt the nearest uncovered slot
    public function testDatedRows(): void
    {
        $purchase = self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01', 0);
        // dated in slot 3: slots 1 and 2 are left
        $this->assertSame(array('2023-01-01', '2024-01-01'),
            self::starts(self::estimated(array($purchase, self::row(2, DomainLedger::TYPE_RENEWAL, '2025-01-10')), '2026-01-01')));
        // a three-year row dated in slot 1 covers 1 to 3
        $this->assertSame(array(),
            self::starts(self::estimated(array($purchase, self::row(2, DomainLedger::TYPE_RENEWAL, '2023-01-05', 3)), '2026-01-01')));
        // two receipts dated in the same slot (same-day renewals, or a late one): the second takes the nearest uncovered
        // slot, an earlier one winning a tie
        $rows = array($purchase, self::row(2, DomainLedger::TYPE_RENEWAL, '2024-06-01'), self::row(3, DomainLedger::TYPE_RENEWAL, '2024-06-01'));
        $this->assertSame(array('2025-01-01'), self::starts(self::estimated($rows, '2026-01-01')));
        // a receipt dated after the last slot (an early renewal for next year) counts toward the last slot
        $rows = array($purchase, self::row(2, DomainLedger::TYPE_RENEWAL, '2025-12-20'));
        $this->assertSame(array('2023-01-01', '2024-01-01'), self::starts(self::estimated($rows, '2026-01-01')));
        // a receipt entered for an estimated year removes that year's estimate
        $before = self::estimated(array($purchase), '2026-01-01');
        $after = self::estimated(array($purchase, self::row(2, DomainLedger::TYPE_RENEWAL, '2024-01-03')), '2026-01-01');
        $this->assertSame($before['years'] - 1, $after['years']);
        $this->assertNotContains('2024-01-01', self::starts($after));
    }

    // Overlapping coverage counts each slot once
    public function testOverlappingCoverage(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01', 2, array('method' => DomainLedger::METHOD_HAND)),
            self::row(2, DomainLedger::TYPE_RENEWAL, '2022-12-20', 2, array('paid_through' => '2025-01-01')));
        $this->assertSame(array('2025-01-01'), self::starts(self::estimated($rows, '2026-01-01')));
    }

    // A renewal dated before the purchase doesn't count, and a buyback's earlier rows belong to the earlier period
    public function testRowsOutsideThePeriod(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_RENEWAL, '2021-06-01'), self::row(2, DomainLedger::TYPE_PURCHASE, '2022-01-01', 0));
        $this->assertSame(3, self::estimated($rows, '2026-01-01')['years']);
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2018-01-01', 0), self::row(2, DomainLedger::TYPE_RENEWAL, '2019-01-02'),
            self::row(3, DomainLedger::TYPE_SALE, '2020-01-01'), self::row(4, DomainLedger::TYPE_PURCHASE, '2022-01-01', 0));
        $this->assertSame(array('2023-01-01', '2024-01-01', '2025-01-01'), self::starts(self::estimated($rows, '2026-01-01')));
    }

    // Slots that start after today, or after a closed domain's closing date, aren't estimated
    public function testSlotsAfterTodayOrTheClosingDate(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01', 0));
        $this->assertSame(array('2023-01-01', '2024-01-01'), self::starts(self::estimated($rows, '2026-01-01', '2024-06-01')));
        $this->assertSame(array('2023-01-01'),
            self::starts(self::estimated($rows, '2026-01-01', '2026-12-06', '12.00', DomainLedger::STATUS_EXPIRED, '2023-06-01')));
        // a closed domain with an Unknown closing date can't be estimated
        $this->assertNull(self::estimated($rows, '2026-01-01', '2026-12-06', '12.00', DomainLedger::STATUS_EXPIRED));
    }

    // No estimate without a Purchase, a fee, or a real expiry date, and a fee without a rate is counted, not added
    public function testWhatCantBeEstimated(): void
    {
        $this->assertNull(self::estimated(array(self::row(1, DomainLedger::TYPE_RENEWAL, '2023-01-01')), '2026-01-01'));
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01', 0));
        $this->assertNull(self::estimated($rows, '2026-01-01', '2026-12-06', false));
        $this->assertNull(self::estimated($rows, '0000-00-00'));
        $estimate = self::estimated($rows, '2026-01-01', '2026-12-06', null);
        $this->assertSame(3, $estimate['years']);
        $this->assertSame(3, $estimate['no_rate']);
        $this->assertSame('0.00', $estimate['amount']);
        // a fee in another currency converted for the viewer is added as converted
        $this->assertSame('40.50', self::estimated($rows, '2026-01-01', '2026-12-06', '13.50')['amount']);
    }

} //@formatter:on
