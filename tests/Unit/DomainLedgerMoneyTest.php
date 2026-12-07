<?php
/**
 * /tests/Unit/DomainLedgerMoneyTest.php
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
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * Profit and Loss's money (5.01.0, see the Profit and Loss plan, sections 5 and 14): the exact decimal-string helper,
 * rounding each row to cents on its own, a percentage Sale Fee, the largest amount, typed amounts, the booked amount
 * worked out by the database, and the add page's and renewals' fee amounts
 */
class DomainLedgerMoneyTest extends TestCase
{
    // Sums past PHP's integer range (and past 2^53 cents, where a float loses cents) stay exact
    public function testSumsStayExactPastTheIntegerRange(): void
    {
        $this->assertSame('90071992547410.00', DomainLedger::add('90071992547409.93', '0.07'));
        $this->assertSame('10000000000000000000.00', DomainLedger::add('9999999999999999999.99', '0.01'));
        $total = '0.00';
        for ($i = 0; $i < 10; $i++) $total = DomainLedger::add($total, '9999999999.99');
        $this->assertSame('99999999999.90', $total);
        $this->assertSame('-1.50', DomainLedger::subtract('1.00', '2.50'));
        $this->assertSame('0.00', DomainLedger::subtract('2.50', '2.50'));
        $this->assertSame('-90071992547409.93', DomainLedger::subtract('0', '90071992547409.93'));
        $this->assertSame(1, DomainLedger::compare('90071992547409.94', '90071992547409.93'));
        $this->assertSame(-1, DomainLedger::compare('-0.01', '0'));
        $this->assertSame(0, DomainLedger::compare('1.5', '1.50'));
    }

    // Amounts are read as plain decimals only, and rounded half away from zero
    public function testAmountsAreReadAndRounded(): void
    {
        $this->assertSame('12.50', DomainLedger::amount('12.5'));
        $this->assertSame('0.01', DomainLedger::amount('0.005'));
        $this->assertSame('-0.01', DomainLedger::amount('-0.005'));
        $this->assertSame('0.00', DomainLedger::amount('0.004'));
        foreach (array('1e5', '12,50', 'abc', '') as $value) $this->assertNull(DomainLedger::amount($value), $value);
        $this->assertTrue(DomainLedger::isZero('0.00'));
        $this->assertFalse(DomainLedger::isZero('0.01'));
    }

    // Each conversion is rounded to cents on its own, so three conversions of 0.005 total 0.03 wherever they're added
    public function testEachRowIsRoundedOnItsOwn(): void
    {
        $row = DomainLedger::multiply('0.01', '0.5');
        $this->assertSame('0.01', $row);
        $this->assertSame('0.03', DomainLedger::add(DomainLedger::add($row, $row), $row));
        $this->assertSame('123.46', DomainLedger::multiply('100.00', '1.23456'));
        $this->assertSame('-1.23', DomainLedger::multiply('-1.00', '1.2345'));
    }

    // A percentage Sale Fee is that share of the price, rounded half away from zero to cents
    public function testAPercentageSaleFee(): void
    {
        $this->assertSame('12.50', DomainLedger::percentOf('100.00', '12.5'));
        $this->assertSame('0.01', DomainLedger::percentOf('0.10', '5'));
        $this->assertSame('1000.00', DomainLedger::percentOf('1000.00', '100'));
        $this->assertSame('0.00', DomainLedger::percentOf('0.01', '1'));
    }

    // ROI's division, and ratios compared exactly where the rounded percentages tie
    public function testDivisionAndRatios(): void
    {
        $this->assertSame('0.33', DomainLedger::divide('1', '3'));
        $this->assertSame('0.67', DomainLedger::divide('2', '3'));
        $this->assertNull(DomainLedger::divide('1', '0'));
        $this->assertNull(DomainLedger::divide('1', '-2'));
        $this->assertSame('25.00', DomainLedger::roiPercent(array('50.00', '200.00')));
        $this->assertSame('-100.00', DomainLedger::roiPercent(array('-10.00', '10.00')));
        $this->assertSame('', DomainLedger::roiPercent(null));
        // 1/3 and 333333/1000000 round to the same percentage, but they aren't the same ratio
        $this->assertSame(1, DomainLedger::compareRatios('1', '3', '333333', '1000000'));
        $this->assertSame(0, DomainLedger::compareRatios('1', '2', '50', '100'));
    }

    // Amounts too large for DECIMAL(12,2) are refused
    public function testTheLargestAmount(): void
    {
        $this->assertTrue(DomainLedger::fits('9999999999.99'));
        $this->assertFalse(DomainLedger::fits('10000000000.00'));
        $this->assertTrue(DomainLedger::fits('-9999999999.99'));
        $this->assertFalse(DomainLedger::fits('abc'));
        $this->assertSame(array('', '9999999999.99'), DomainLedger::parseAmount('9999999999.99'));
        $this->assertStringContainsString('9999999999.99', DomainLedger::parseAmount('10000000000')[0]);
    }

    // Typed amounts: a period for decimals, at most two places, never negative, and above 0 unless 0.00 is allowed
    public function testTypedAmounts(): void
    {
        $this->assertSame(array('', '12.50'), DomainLedger::parseAmount(' 12.5 '));
        $this->assertSame(array('', '12.00'), DomainLedger::parseAmount('12.'));
        $this->assertStringContainsString('period for decimals', DomainLedger::parseAmount('12,50')[0]);
        $this->assertStringContainsString("can't be negative", DomainLedger::parseAmount('-5')[0]);
        $this->assertStringContainsString('two decimal places', DomainLedger::parseAmount('1.234')[0]);
        $this->assertStringContainsString('two decimal places', DomainLedger::parseAmount('1e3')[0]);
        $this->assertStringContainsString('greater than 0', DomainLedger::parseAmount('0.00')[0]);
        $this->assertSame(array('', '0.00'), DomainLedger::parseAmount('0', true));
        $this->assertSame(array('', '0.00'), DomainLedger::parseAmount('-0', true));
        $this->assertSame('Enter the amount.', DomainLedger::parseAmount('')[0]);
        $this->assertSame('Enter the amount.', DomainLedger::parseAmount(array('1'))[0]);
    }

    // A fetched rate is kept as the shortest decimal that reads back as the same float, never in exponent notation
    public function testFetchedRatesAsDecimals(): void
    {
        $this->assertSame('1.005', DomainLedger::rateString(1.005));
        $this->assertSame('0.0000001', DomainLedger::rateString(1e-7));
        $this->assertSame('10000000000000000000000000', DomainLedger::rateString(1e25));
        $this->assertSame('2', DomainLedger::rateString(2.0));
        // the same currency needs no rate at all
        $this->assertSame('1', DomainLedger::fetchRate('USD', 'USD'));
    }

    // The booked amount is worked out by the database, and counts as no rate when there's none, it rounds to 0.00 for
    // an amount above 0, or it's too large to save
    public function testTheBookedAmountFromARate(): void
    {
        $answer = function ($value) {
            return new RecordingPdo(array('SELECT ROUND(' => array(array(array('v' => $value)))));
        };
        $pdo = $answer('13.58');
        $this->assertSame('13.58', DomainLedger::bookedFromRate($pdo, '10.00', '1.358'));
        $this->assertSame(array('amount' => '10.00', 'rate' => '1.358'), $pdo->statementsWith('SELECT ROUND(')[0]['params']);
        $this->assertNull(DomainLedger::bookedFromRate($answer('13.58'), '10.00', null));
        $this->assertNull(DomainLedger::bookedFromRate($answer('0.00'), '0.01', '0.0001'));
        $this->assertSame('0.00', DomainLedger::bookedFromRate($answer('0.00'), '0.00', '1.5'));
        $this->assertNull(DomainLedger::bookedFromRate($answer('10000000000.00'), '9999999999.99', '1.1'));
    }

    // The add page's fee option: the initial fee for the first year, the renewal fee for each further year, the misc
    // fee every year, and the privacy fee every year when privacy is on, a blank Years priced as 1
    public function testTheAddPagesFeeOption(): void
    {
        $fee = array('initial_fee' => '10.00', 'renewal_fee' => '12.00', 'transfer_fee' => '8.00', 'misc_fee' => '1.00',
            'privacy_fee' => '2.00');
        $this->assertSame('11.00', DomainLedger::registrationAmount($fee, 0, 1));
        $this->assertSame('13.00', DomainLedger::registrationAmount($fee, 1, 1));
        $this->assertSame('37.00', DomainLedger::registrationAmount($fee, 0, 3));
        $this->assertSame('43.00', DomainLedger::registrationAmount($fee, 1, 3));
        $this->assertSame('11.00', DomainLedger::registrationAmount($fee, 0, 0));
        // and the renewals' amounts: a year at renewal plus misc (plus privacy), and a Transfer's transfer fee first
        $this->assertSame('13.00', DomainLedger::yearCost($fee, 0));
        $this->assertSame('15.00', DomainLedger::yearCost($fee, 1));
        $this->assertSame('30.00', DomainLedger::renewalAmount($fee, 1, 2));
        $this->assertSame('22.00', DomainLedger::renewalAmount($fee, 0, 2, true));
        $this->assertSame('26.00', DomainLedger::renewalAmount($fee, 1, 2, true));
        $this->assertSame('9.00', DomainLedger::renewalAmount($fee, 0, 1, true));
    }

} //@formatter:on
