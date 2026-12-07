<?php
/**
 * /tests/Unit/DomainLedgerFormTest.php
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
use DomainMOD\Form;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * Profit and Loss's forms (5.01.0, see the Profit and Loss plan, sections 6.1 to 6.3): the entry form's checks, the edit
 * page's Sale block and its bookings, the add page's Purchase block, and an entry as the Change History records it
 */
class DomainLedgerFormTest extends TestCase
{
    const TODAY = '2026-12-06';

    protected function setUp(): void
    {
        Form::$field_errors = array();
    }

    protected function tearDown(): void
    {
        Form::$field_errors = array();
    }

    private static function entry(array $changes = array())
    {
        return $changes + array('type' => '2', 'date' => '2026-11-01', 'amount' => '12.99', 'currency_id' => '1', 'booked_amount' => '',
            'booked_currency_id' => '', 'years' => '1', 'method' => '', 'marketplace_id' => '0', 'period_id' => '', 'notes' => 'Paid');
    }

    private static function checked(array $changes, $stored_date = '')
    {
        return DomainLedger::checked(new Form(), self::entry($changes), self::TODAY, array(1, 2), array(3), $stored_date);
    }

    // A valid entry, and the fields a type doesn't use are cleared before they're checked
    public function testAValidEntry(): void
    {
        $this->assertSame(array('type' => 2, 'date' => '2026-11-01', 'amount' => '12.99', 'currency_id' => 1, 'booked_amount' => '',
            'years' => 1, 'method' => 0, 'marketplace_id' => 0, 'period_id' => 0, 'notes' => 'Paid'), self::checked(array()));
        // An Other Cost ignores a bad Years, Method, and Marketplace
        $values = self::checked(array('type' => '4', 'years' => 'x', 'method' => '9', 'marketplace_id' => 'x', 'period_id' => '5'));
        $this->assertSame(array(0, 0, 0, 0), array($values['years'], $values['method'], $values['marketplace_id'], $values['period_id']));
        // A Sale keeps its marketplace and its Sale Of
        $values = self::checked(array('type' => '5', 'marketplace_id' => '3', 'period_id' => '5'));
        $this->assertSame(array(3, 5), array($values['marketplace_id'], $values['period_id']));
        // A Hand Registered Purchase may leave Years blank, stored as 0
        $values = self::checked(array('type' => '1', 'method' => '1', 'years' => ''));
        $this->assertSame(0, $values['years']);
        $this->assertSame(1, $values['method']);
        // A booked amount may be 0.00
        $this->assertSame('0.00', self::checked(array('booked_amount' => '0'))['booked_amount']);
        $this->assertSame(array(), Form::$field_errors);
    }

    // Each mistake is marked under its own field
    public function testMistakes(): void
    {
        foreach (array(array(array('type' => '8'), 'new_type'), array(array('type' => '1', 'method' => '6'), 'new_method'),
                     array(array('date' => '2026-12-07'), 'new_date'), array(array('date' => '1984-12-31'), 'new_date'),
                     array(array('date' => '2026-02-30'), 'new_date'), array(array('amount' => '0'), 'new_amount'),
                     array(array('currency_id' => '9'), 'new_currency_id'), array(array('currency_id' => '1.0'), 'new_currency_id'),
                     array(array('booked_amount' => '-1'), 'new_booked_amount'), array(array('years' => '11'), 'new_years'),
                     array(array('years' => ''), 'new_years'), array(array('type' => '1', 'method' => '2', 'marketplace_id' => '7'), 'new_marketplace_id'),
                     array(array('type' => '5', 'marketplace_id' => 'x'), 'new_marketplace_id')) as list($changes, $field)) {
            Form::$field_errors = array();
            $this->assertNull(self::checked($changes), json_encode($changes));
            $this->assertSame(array($field), array_keys(Form::$field_errors), json_encode($changes));
        }
    }

    // An edit may keep the date it was drawn with, even one now out of range
    public function testAnEditKeepsItsStoredDate(): void
    {
        $this->assertSame('1980-01-01', self::checked(array('date' => '1980-01-01'), '1980-01-01')['date']);
        $this->assertNull(self::checked(array('date' => '1980-01-02'), '1980-01-01'));
    }

    // A booked amount the form hid (the payment is in the currency it was shown in) is ignored, never refused
    public function testHiddenBookedAmountsAreIgnored(): void
    {
        Form::$field_errors = array();
        $values = self::checked(array('booked_amount' => 'abc', 'booked_currency_id' => '1'));
        $this->assertNotNull($values);
        $this->assertSame('', $values['booked_amount']);
        $this->assertNull(self::checked(array('booked_amount' => 'abc', 'booked_currency_id' => '2')));
        Form::$field_errors = array();
        $sale = DomainLedger::saleChecked(new Form(), self::sale(array('booked' => 'abc', 'fee' => '5', 'fee_booked' => 'x',
            'booked_currency_id' => '1')), self::TODAY, array(1, 2), array(3));
        $this->assertSame(array('', ''), array($sale['booked'], $sale['fee_booked']));
        $this->assertSame(array(), Form::$field_errors);
    }

    // A registration fee that comes to 0.00 is no fee (an amount paid is never 0.00), so the add asks for the amount
    // rather than booking a Purchase the entry page couldn't save again
    public function testAFreeRegistrationFeeIsNoFee(): void
    {
        $pdo = new RecordingPdo(array('SELECT f.id' => array(array(array('id' => 4))),
            'SELECT *' => array(array(array('id' => 4, 'registrar_id' => 2, 'tld' => 'com', 'initial_fee' => '0.00',
                'renewal_fee' => '0.00', 'transfer_fee' => '0', 'privacy_fee' => '0.00', 'misc_fee' => '0.00', 'currency_id' => 1))),
            'SELECT f.initial_fee' => array(array(array('initial_fee' => '0.00', 'renewal_fee' => '0.00', 'privacy_fee' => '0.00',
                'misc_fee' => '0.00', 'currency_id' => 1, 'currency' => 'USD')))));
        $this->assertNull(DomainLedger::purchaseFee($pdo, 2, 'com', 0, 1));
    }

    // The registration fee is read as it is now inside the add's transaction (a locking read under the fee lock), not
    // from the transaction's earlier snapshot, and as a plain read before it
    public function testThePurchaseFeeIsReadCurrentInTheTransaction(): void
    {
        $answers = function () {
            return array('SELECT f.id' => array(array(array('id' => 4))),
                'SELECT *' => array(array(array('id' => 4, 'registrar_id' => 2, 'tld' => 'com', 'initial_fee' => '12.00',
                    'renewal_fee' => '12.00', 'transfer_fee' => '0', 'privacy_fee' => '0.00', 'misc_fee' => '0.00', 'currency_id' => 1))),
                'SELECT f.initial_fee' => array(array(array('initial_fee' => '18.00', 'renewal_fee' => '18.00', 'privacy_fee' => '0.00',
                    'misc_fee' => '0.00', 'currency_id' => 1, 'currency' => 'USD'))));
        };
        $pdo = new RecordingPdo($answers());
        $this->assertSame('18.00', DomainLedger::purchaseFee($pdo, 2, 'com', 0, 1)[0]);
        $this->assertStringNotContainsString('LOCK IN SHARE MODE', $pdo->statementsWith('SELECT f.initial_fee')[0]['sql']);
        $pdo = new RecordingPdo($answers());
        $pdo->beginTransaction();
        DomainLedger::purchaseFee($pdo, 2, 'com', 0, 1);
        $this->assertStringContainsString('LOCK IN SHARE MODE', $pdo->statementsWith('SELECT f.initial_fee')[0]['sql']);
        // so is every other fee the ledger prices from inside a write (the renewal offer and Bulk Updater renewals)
        $source = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/DomainLedger.php');
        preg_match_all('/FROM fees(?: AS f)?\s.*?WHERE f?\.?id = :fee_id"([^;]*);/s', $source, $reads);
        $this->assertCount(3, $reads[1]);
        $this->assertSame(array(' . self::currentRead($pdo))', ' . self::currentRead($pdo))',
            " . (\$fee_locked ? self::currentRead(\$pdo) : ''))"), array_map(function ($tail) {
                return strtok($tail, "\n");
            }, $reads[1]));
        // (the renewal offer locks the fee only when the write already did, through FeeAssign::itemFee(): the edit page
        // always, and a Refresh only when it reassigned the fee)
        $this->assertStringContainsString("\$time->userToday(), true);", file_get_contents(dirname(__DIR__, 2) . '/domains/edit.php'));
        $this->assertStringContainsString("\$this->time->userToday(),\n                    \$sql_fees !== '');",
            file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/DomainRefresh.php'));
    }

    private static function sale(array $changes = array())
    {
        return $changes + array('date' => '2026-12-01', 'price' => '1000', 'price_currency_id' => '1', 'marketplace_id' => '0', 'fee' => '',
            'fee_kind' => 'amount', 'booked' => '', 'fee_booked' => '');
    }

    // The Sale block: an optional price above 0, an optional fee as an amount or a percentage of the price
    public function testTheSaleBlock(): void
    {
        $check = function (array $changes) {
            return DomainLedger::saleChecked(new Form(), self::sale($changes), self::TODAY, array(1, 2), array(3));
        };
        $this->assertSame(array('date' => '2026-12-01', 'price' => '1000.00', 'currency_id' => 1, 'marketplace_id' => 0, 'fee' => '',
            'percent' => '', 'booked' => '', 'fee_booked' => ''), $check(array()));
        $this->assertSame('', $check(array('price' => ''))['price']);
        $values = $check(array('fee' => '12.5', 'fee_kind' => 'percent', 'marketplace_id' => '3'));
        $this->assertSame(array('125.00', '12.50', 3), array($values['fee'], $values['percent'], $values['marketplace_id']));
        $this->assertSame('15.00', $check(array('fee' => '15'))['fee']);
        // a percentage fee that rounds to 0.00 books no fee
        $this->assertSame('', $check(array('price' => '0.01', 'fee' => '1', 'fee_kind' => 'percent'))['fee']);
        $this->assertSame('900.00', $check(array('price_currency_id' => '2', 'booked' => '900'))['booked']);
        // a blank price and fee record nothing, so a blank or out-of-range date and a deleted marketplace pass
        $this->assertSame(array('', ''), array_values(array_intersect_key($check(array('price' => '', 'date' => '', 'marketplace_id' => '4')),
            array('price' => 1, 'fee' => 1))));
        Form::$field_errors = array();
        $this->assertNull($check(array('price' => '', 'fee' => '5', 'date' => '')));
        $this->assertArrayHasKey('new_sale_date', Form::$field_errors);
        foreach (array(array(array('date' => '2026-12-07'), 'new_sale_date'), array(array('price' => '-1'), 'new_sale_price'),
                     array(array('price_currency_id' => '5'), 'new_sale_price_currency_id'), array(array('marketplace_id' => '4'), 'new_sale_marketplace_id'),
                     array(array('fee' => '0', 'fee_kind' => 'percent'), 'new_sale_fee'), array(array('fee' => '100.01', 'fee_kind' => 'percent'), 'new_sale_fee'),
                     array(array('fee' => '1.234', 'fee_kind' => 'percent'), 'new_sale_fee'),
                     array(array('price' => '', 'fee' => '5', 'fee_kind' => 'percent'), 'new_sale_fee'),
                     array(array('fee' => 'x'), 'new_sale_fee'), array(array('booked' => 'x'), 'new_sale_booked'),
                     array(array('fee_booked' => '-2'), 'new_sale_fee_booked')) as list($changes, $field)) {
            Form::$field_errors = array();
            $this->assertNull($check($changes), json_encode($changes));
            $this->assertSame(array($field), array_keys(Form::$field_errors), json_encode($changes));
        }
    }

    // The Sale block's bookings: the same currency books the amount, a typed figure is used as typed, and a percentage
    // fee with no typed figure is that percentage of the Sale's booking
    public function testTheSaleBookings(): void
    {
        $pdo = new RecordingPdo();
        $sale = array('price' => '1000.00', 'currency_id' => 1, 'fee' => '125.00', 'percent' => '12.50', 'booked' => '', 'fee_booked' => '');
        $this->assertSame(array('1000.00', '125.00'), DomainLedger::saleBookings($pdo, $sale, 1, array(1 => 'USD')));
        $this->assertSame(array('900.00', '112.50'), DomainLedger::saleBookings($pdo, array('booked' => '900.00') + $sale, 2,
            array(1 => 'USD', 2 => 'EUR')));
        $this->assertSame(array('900.00', '100.00'), DomainLedger::saleBookings($pdo, array('booked' => '900.00', 'fee_booked' => '100.00') + $sale, 2,
            array(1 => 'USD', 2 => 'EUR')));
        $this->assertSame(array(null, null), DomainLedger::saleBookings($pdo, array('price' => '', 'fee' => '') + $sale, 1, array(1 => 'USD')));
        $this->assertSame(array(), $pdo->log);
    }

    private static function purchase(array $changes = array())
    {
        return DomainLedger::purchaseState($changes + array(DomainLedger::PURCHASE_TICK => '1', 'new_purchase_method' => '2',
            'new_purchase_date' => '2026-12-01', 'new_purchase_amount' => '500', 'new_purchase_currency_id' => '1'));
    }

    // The Sale block's Currency has its own name (the For Sale section's is new_sale_currency_id), and a currency
    // that's missing (such as from a form drawn before the field was renamed) or isn't in the list (such as one deleted
    // since) asks for the currency rather than showing the first
    public function testTheSaleBlockCurrency(): void
    {
        $currencies = array((object) array('id' => 1, 'name' => 'US Dollar', 'currency' => 'USD'),
            (object) array('id' => 2, 'name' => 'Euro', 'currency' => 'EUR'));
        $draw = function ($currency_id) use ($currencies) {
            Form::$field_errors = array();
            return DomainLedger::saleBlockHtml(new Form(), self::sale(array('price_currency_id' => $currency_id, 'offer_id' => '',
                'offer_revision' => '')), $currencies, array(), 1, 'USD', 0, '1');
        };
        $html = $draw('2');
        $this->assertStringContainsString('name="new_sale_price_currency_id" id="domainmod-field-new_sale_price_currency_id"', $html);
        $this->assertStringNotContainsString('new_sale_currency_id', $html);
        $this->assertStringNotContainsString(_('Choose the Currency'), $html);
        $this->assertMatchesRegularExpression('/value="2" dir="auto" selected/', $html);
        $this->assertMatchesRegularExpression('/value="" dir="auto" selected>' . preg_quote(_('Choose the Currency'), '/') . '/', $draw(''));
        $this->assertMatchesRegularExpression('/value="" dir="auto" selected>' . preg_quote(_('Choose the Currency'), '/') . '/', $draw('9'));
        // (a currency id written with a leading zero is the same currency, as saleChecked() reads it, so it alone is
        // chosen)
        $html = $draw('02');
        $this->assertStringNotContainsString(_('Choose the Currency'), $html);
        $this->assertSame(1, preg_match('/name="new_sale_price_currency_id".*?<\/select>/s', $html, $menu));
        $this->assertSame(array(1, 1), array(substr_count($menu[0], ' selected>'), substr_count($menu[0], 'value="2" dir="auto" selected>')));
        // (and one that isn't digits, which saleChecked() refuses, chooses only the placeholder)
        preg_match('/name="new_sale_price_currency_id".*?<\/select>/s', $draw('1e0'), $menu);
        $this->assertSame(array(1, 1), array(substr_count($menu[0], ' selected>'), substr_count($menu[0], 'value="" dir="auto" selected>')));
    }

    // The add page's Purchase block: only a ticked block records, Years and the fee option are for Hand Registered only,
    // and a Hand Registered purchase has no marketplace
    public function testThePurchaseBlock(): void
    {
        $check = function (array $state) {
            return DomainLedger::purchaseChecked(new Form(), $state, self::TODAY, array(1, 2), array(3));
        };
        $this->assertFalse(DomainLedger::purchaseState(array())['on']);
        $this->assertSame((string) DomainLedger::METHOD_HAND, DomainLedger::purchaseState(array())['method']);
        $this->assertSame(array('method' => 2, 'date' => '2026-12-01', 'years' => 0, 'marketplace_id' => 0, 'use_fee' => false,
            'amount' => '500.00', 'currency_id' => 1, 'booked' => '', 'booked_error' => ''), $check(self::purchase()));
        $this->assertSame(3, $check(self::purchase(array('new_purchase_marketplace_id' => '3')))['marketplace_id']);
        $hand = $check(self::purchase(array('new_purchase_method' => '1', 'new_purchase_years' => '3', 'new_purchase_marketplace_id' => '3',
            'new_purchase_use_fee' => '1')));
        $this->assertSame(array(1, 3, 0, true, '', 0), array($hand['method'], $hand['years'], $hand['marketplace_id'], $hand['use_fee'],
            $hand['amount'], $hand['currency_id']));
        $this->assertSame(0, $check(self::purchase(array('new_purchase_method' => '1', 'new_purchase_years' => '')))['years']);
        // the fee tick box, hidden (but still posted) for the other methods, counts only for Hand Registered
        $auction = $check(self::purchase(array('new_purchase_method' => '3', 'new_purchase_use_fee' => '1')));
        $this->assertSame(array(false, '500.00'), array($auction['use_fee'], $auction['amount']));
        $this->assertSame('2', DomainLedger::purchaseState(array('new_purchase_booked_currency_id' => '2'))['booked_currency_id']);
        foreach (array(array(array('new_purchase_method' => '7'), 'new_purchase_method'), array(array('new_purchase_date' => ''), 'new_purchase_date'),
                     array(array('new_purchase_method' => '1', 'new_purchase_years' => '11'), 'new_purchase_years'),
                     array(array('new_purchase_marketplace_id' => '4'), 'new_purchase_marketplace_id'),
                     array(array('new_purchase_amount' => '0'), 'new_purchase_amount'),
                     array(array('new_purchase_currency_id' => ''), 'new_purchase_currency_id')) as list($changes, $field)) {
            Form::$field_errors = array();
            $this->assertNull($check(self::purchase($changes)), json_encode($changes));
            $this->assertSame(array($field), array_keys(Form::$field_errors), json_encode($changes));
        }
        // a booked amount's mistake is handed back, not marked, since the add ignores the field for the user's own currency
        Form::$field_errors = array();
        $typo = $check(self::purchase(array('new_purchase_booked' => '1,5')));
        $this->assertSame(array('', true, array()), array($typo['booked'], $typo['booked_error'] !== '', Form::$field_errors));
        $this->assertSame('', $check(self::purchase(array('new_purchase_booked' => '9.50')))['booked_error']);
        $this->assertSame('12.00|1|2', DomainLedger::purchaseDrawn('12.00', 1, 2));
    }

    // An entry as the Change History records it: one line per detail, with the type, amounts, years, paid through,
    // method, marketplace, Sale Of, source, and notes, escaped once
    public function testTheHistoryValue(): void
    {
        $row = array('type' => DomainLedger::TYPE_PURCHASE, 'transaction_date' => '2026-01-01', 'amount' => '10.00', 'currency_id' => 1,
            'booked_amount' => '13.58', 'booked_currency_id' => 2, 'years' => 2, 'paid_through' => DomainLedger::NOT_SET,
            'method' => DomainLedger::METHOD_HAND, 'marketplace_id' => 3, 'source' => DomainLedger::SOURCE_ENTERED,
            'period_id' => 0, 'notes' => 'A &amp; B');
        $lines = explode("\n", DomainLedger::historyValue($row, 'Sedo &amp; Co', array(1 => 'USD', 2 => 'CAD')));
        $this->assertSame('10.00 USD', $lines[1]);
        $this->assertSame('Booked as 13.58 CAD', $lines[2]);
        $this->assertSame('2 years', $lines[3]);
        $this->assertContains('Sedo &amp; Co (#3)', $lines);
        $this->assertContains('Notes: A &amp; B', $lines);
        $sale = array('type' => DomainLedger::TYPE_SALE, 'period_id' => 4, 'years' => 0, 'paid_through' => '2027-01-01', 'marketplace_id' => 9) + $row;
        $value = DomainLedger::historyValue($sale, '', array(1 => 'USD'));
        $this->assertStringContainsString("\n#9\n", $value);
        $this->assertStringContainsString('Sale of purchase #4', $value);
        $this->assertStringContainsString('Paid through 2027-01-01', $value);
        $this->assertStringNotContainsString('<b>', DomainLedger::historyValue(array('type' => 99) + $row, '', array(1 => '<b>')));
        $this->assertSame('ledger:12', DomainLedger::historyField('12'));
    }

} //@formatter:on
