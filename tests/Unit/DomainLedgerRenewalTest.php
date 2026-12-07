<?php
/**
 * /tests/Unit/DomainLedgerRenewalTest.php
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

use DomainMOD\BulkPreviewTokens;
use DomainMOD\ChangeHistoryOperation;
use DomainMOD\Domain;
use DomainMOD\DomainInvesting;
use DomainMOD\DomainLedger;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * Profit and Loss's renewals (5.01.0, see the Profit and Loss plan, sections 4, 6.5, and 14): the whole-year rule for a
 * moved expiry date, the renewal offer and its redemption checks, the 60-day note, and the Bulk Updater's recorded
 * renewals
 */
class DomainLedgerRenewalTest extends TestCase
{
    const FEE = array('initial_fee' => '10.00', 'renewal_fee' => '12.00', 'transfer_fee' => '8.00', 'privacy_fee' => '2.00',
        'misc_fee' => '1.00', 'currency_id' => 1, 'currency' => 'USD', 'symbol' => '$', 'symbol_order' => '0', 'symbol_space' => '0');

    protected function setUp(): void
    {
        DomainInvesting::resetAvailable();
        DomainLedger::resetAvailable();
    }

    protected function tearDown(): void
    {
        DomainInvesting::resetAvailable();
        DomainLedger::resetAvailable();
    }

    // Profit and Loss counts as on for this connection (both parts it needs), as isAvailable() would work it out
    private static function available(RecordingPdo $pdo)
    {
        $property = new \ReflectionProperty(DomainInvesting::class, 'available');
        $available = $property->getValue();
        foreach (array(DomainInvesting::FOR_SALE, DomainInvesting::LEDGER) as $part) $available[spl_object_id($pdo) . ':' . $part] = true;
        $property->setValue(null, $available);
        return $pdo;
    }

    private static function row($id, $type, $date, array $extra = array())
    {
        return $extra + array('id' => $id, 'type' => $type, 'date' => $date, 'amount' => '12.00', 'currency_id' => 1, 'years' => 1,
            'paid_through' => DomainLedger::NOT_SET, 'method' => 0, 'marketplace_id' => 0, 'source' => DomainLedger::SOURCE_ENTERED,
            'offer_id' => 0, 'period_id' => 0, 'revision' => 0);
    }

    // A database with the fee, the user's currency, the domain's status_revision, and its ledger rows
    private static function database(array $rows, $fee = self::FEE)
    {
        // (an insert's id is 42)
        return self::available(new class(array(
            'FROM fees' => array($fee === null ? array() : array($fee)),
            'FROM user_settings' => array(array(array('id' => 1, 'currency' => 'USD'))),
            'SELECT status_revision' => array(array(array('status_revision' => 4))),
            'FROM domain_transactions' => function () use ($rows) {
                return $rows;
            })) extends RecordingPdo {
            public function lastInsertId(?string $name = null): string|false
            {
                return '42';
            }
        });
    }

    private static function after(array $extra = array())
    {
        return $extra + array('id' => 9, 'expiry_date' => '2026-01-01', 'registrar_id' => 2, 'account_id' => 3, 'fee_id' => 5,
            'privacy' => 0, 'active' => 1);
    }

    // The whole years an expiry date moved forward by, within 15 days, from 1 to 10
    public function testTheWholeYearRule(): void
    {
        $this->assertSame(1, DomainLedger::renewalYears('2025-01-01', '2026-01-01'));
        $this->assertSame(3, DomainLedger::renewalYears('2025-01-01', '2028-01-01'));
        $this->assertSame(0, DomainLedger::renewalYears('2025-01-01', '2025-12-01'));
        $this->assertSame(1, DomainLedger::renewalYears('2025-01-01', '2026-01-16'));
        $this->assertSame(0, DomainLedger::renewalYears('2025-01-01', '2026-01-17'));
        $this->assertSame(1, DomainLedger::renewalYears('2024-02-29', '2025-03-01'));
        $this->assertSame(0, DomainLedger::renewalYears('2026-01-01', '2025-01-01'));
        $this->assertSame(10, DomainLedger::renewalYears('2025-01-01', '2035-01-01'));
        $this->assertSame(0, DomainLedger::renewalYears('2025-01-01', '2036-01-01'));
        $this->assertSame(0, DomainLedger::renewalYears('0000-00-00', '2026-01-01'));
    }

    // February 29 renewed into a year that isn't a leap year becomes February 28 (Bulk Renew's new expiry and its
    // paid_through), and a date that isn't real keeps the old arithmetic
    public function testFebruary29Renewed(): void
    {
        $domain = (new \ReflectionClass(Domain::class))->newInstanceWithoutConstructor();
        $this->assertSame('2029-02-28', $domain->getNewExpiry('2028-02-29', 1));
        $this->assertSame('2032-02-29', $domain->getNewExpiry('2028-02-29', 4));
        $this->assertSame('2027-01-15', $domain->getNewExpiry('2026-01-15', 1));
    }

    // An offer for a renewal: the fee's amount for the years moved, with privacy, in the user's currency, and the
    // Purchase it was made under
    public function testARenewalOffer(): void
    {
        $pdo = self::database(array(self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01')));
        list($offer, $note) = DomainLedger::makeRenewalOffer($pdo, array('expiry_date' => '2025-01-01', 'registrar_id' => 2),
            self::after(array('expiry_date' => '2028-01-01', 'privacy' => 1)), 7, '2026-12-06');
        $this->assertSame('', $note);
        $this->assertSame(DomainLedger::TYPE_RENEWAL, $offer['type']);
        $this->assertSame(3, $offer['years']);
        $this->assertSame('45.00', $offer['amount']);
        $this->assertSame(4, $offer['status_revision']);
        $this->assertSame(1, $offer['acquire_id']);
        $this->assertSame('2028-01-01', $offer['new_expiry']);
        $this->assertSame(array(1, 'USD'), array($offer['booked_currency_id'], $offer['booked_currency_code']));
        $this->assertSame('', $offer['recent']);
        // without privacy
        list($offer) = DomainLedger::makeRenewalOffer(self::database(array()), array('expiry_date' => '2025-01-01', 'registrar_id' => 2),
            self::after(array('expiry_date' => '2028-01-01')), 7, '2026-12-06');
        $this->assertSame('39.00', $offer['amount']);
    }

    // A registrar change is a Transfer: the transfer fee for the first year
    public function testATransferOffer(): void
    {
        list($offer) = DomainLedger::makeRenewalOffer(self::database(array()), array('expiry_date' => '2025-01-01', 'registrar_id' => 8),
            self::after(), 7, '2026-12-06');
        $this->assertSame(DomainLedger::TYPE_TRANSFER, $offer['type']);
        $this->assertSame('9.00', $offer['amount']);
    }

    // No offer for a Sold or Expired domain, one with no fee, a move that isn't whole years, or a fee that comes to 0.00
    public function testNoOffer(): void
    {
        $before = array('expiry_date' => '2025-01-01', 'registrar_id' => 2);
        foreach (array(self::after(array('active' => DomainLedger::STATUS_SOLD)), self::after(array('active' => DomainLedger::STATUS_EXPIRED)),
                     self::after(array('fee_id' => 0)), self::after(array('expiry_date' => '2025-07-01'))) as $after) {
            $this->assertSame(array(null, ''), DomainLedger::makeRenewalOffer(self::database(array()), $before, $after, 7, '2026-12-06'));
        }
        $free = array('renewal_fee' => '0.00', 'misc_fee' => '0.00', 'privacy_fee' => '0.00') + self::FEE;
        list($offer, $note) = DomainLedger::makeRenewalOffer(self::database(array(), $free), $before, self::after(), 7, '2026-12-06');
        $this->assertNull($offer);
        $this->assertStringContainsString('comes to nothing', $note);
        // and none while Profit and Loss is off
        $this->assertSame(array(null, ''), DomainLedger::makeRenewalOffer(new RecordingPdo(), $before, self::after(), 7, '2026-12-06'));
    }

    // A renewal of the same type in the last 60 days is named on the offer (its button then reads "Record Another")
    public function testThe60DayNote(): void
    {
        $rows = array(self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01'), self::row(2, DomainLedger::TYPE_RENEWAL, '2026-10-10'));
        list($offer) = DomainLedger::makeRenewalOffer(self::database($rows), array('expiry_date' => '2025-01-01', 'registrar_id' => 2),
            self::after(), 7, '2026-12-06');
        $this->assertSame('2026-10-10', $offer['recent']);
        // 61 days ago is too long, and a row from an earlier ownership period never counts
        $this->assertNull(DomainLedger::recentRenewal(array(self::row(2, DomainLedger::TYPE_RENEWAL, '2026-10-06')), '2026-12-06',
            array(DomainLedger::TYPE_RENEWAL)));
        $this->assertNotNull(DomainLedger::recentRenewal(array(self::row(2, DomainLedger::TYPE_RENEWAL, '2026-10-07')), '2026-12-06',
            array(DomainLedger::TYPE_RENEWAL)));
        $this->assertNull(DomainLedger::recentRenewal(array(self::row(2, DomainLedger::TYPE_RENEWAL, '2026-11-01'),
            self::row(3, DomainLedger::TYPE_PURCHASE, '2026-11-15')), '2026-12-06', array(DomainLedger::TYPE_RENEWAL)));
        // the bulk check leaves out rows with a paid_through
        $this->assertNull(DomainLedger::recentRenewal(array(self::row(2, DomainLedger::TYPE_RENEWAL, '2026-11-01',
            array('paid_through' => '2027-01-01'))), '2026-12-06', array(DomainLedger::TYPE_RENEWAL), true));
    }

    // The offer's token: missing, expired, and another user's are refused, and a second offer for the domain replaces
    // the first
    public function testTheOffersToken(): void
    {
        $session = array();
        $offer = array('domain_id' => 9, 'years' => 1);
        $token = DomainLedger::keepRenewalOffer($session, 7, $offer);
        $this->assertSame('', BulkPreviewTokens::readToken($session, DomainLedger::OFFER_TOKENS, $token, 7, time())[1]);
        $this->assertSame('missing', BulkPreviewTokens::readToken($session, DomainLedger::OFFER_TOKENS, str_repeat('a', 32), 7, time())[1]);
        $this->assertSame('user', BulkPreviewTokens::readToken($session, DomainLedger::OFFER_TOKENS, $token, 8, time())[1]);
        $this->assertSame('expired', BulkPreviewTokens::readToken($session, DomainLedger::OFFER_TOKENS, $token, 7, time() + 86400 * 30)[1]);
        $second = DomainLedger::keepRenewalOffer($session, 7, $offer);
        $this->assertSame('missing', BulkPreviewTokens::readToken($session, DomainLedger::OFFER_TOKENS, $token, 7, time())[1]);
        $this->assertSame('', BulkPreviewTokens::readToken($session, DomainLedger::OFFER_TOKENS, $second, 7, time())[1]);
    }

    // Redeeming an offer: refused when the expiry changed since, the domain was sold, its registrar, account, or status
    // revision moved, a new Purchase was recorded since, or the paid_through is already recorded
    public function testTheRedemptionChecks(): void
    {
        $offer = array('domain_id' => 9, 'new_expiry' => '2026-01-01', 'status_revision' => 4, 'registrar_id' => 2, 'account_id' => 3,
            'date' => '2026-12-06', 'acquire_id' => 1);
        $domain = self::after(array('status_revision' => 4));
        $purchase = self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01');
        $this->assertSame('', DomainLedger::renewalStillHolds(self::database(array($purchase)), $offer, $domain));
        foreach (array(array('expiry_date' => '2027-01-01'), array('active' => DomainLedger::STATUS_SOLD), array('status_revision' => 5),
                     array('registrar_id' => 8), array('account_id' => 4), array('fee_id' => 0)) as $change) {
            $this->assertSame('renewal', DomainLedger::renewalStillHolds(self::database(array($purchase)), $offer, $change + $domain),
                json_encode($change));
        }
        $this->assertSame('renewal', DomainLedger::renewalStillHolds(self::database(array($purchase,
            self::row(2, DomainLedger::TYPE_PURCHASE, '2026-12-01'))), $offer, $domain));
        $this->assertSame('renewal', DomainLedger::renewalStillHolds(self::database(array($purchase,
            self::row(2, DomainLedger::TYPE_RENEWAL, '2026-11-01', array('paid_through' => '2026-01-01')))), $offer, $domain));
        // a paid_through from an earlier ownership period doesn't count
        $this->assertSame('', DomainLedger::renewalStillHolds(self::database(array(self::row(2, DomainLedger::TYPE_RENEWAL, '2021-11-01',
            array('paid_through' => '2026-01-01')), $purchase)), $offer, $domain));
    }

    // The Bulk Updater's term: one of the dropdown's own values only
    public function testTheBulkTerm(): void
    {
        $this->assertSame(1, DomainLedger::bulkTerm('1'));
        $this->assertSame(10, DomainLedger::bulkTerm('10'));
        foreach (array('0', '11', '10.5', ' 1', '01', 1, null, array('1')) as $raw) $this->assertSame(0, DomainLedger::bulkTerm($raw), var_export($raw, true));
        $this->assertTrue(DomainLedger::expiryFits('9999-12-31'));
        $this->assertFalse(DomainLedger::expiryFits('10000-01-01'));
    }

    // A recorded bulk renewal books a Renewal at the fee, At Fee, with the new expiry as its paid_through, and lists every
    // domain it skips with the reason
    public function testABulkRenewal(): void
    {
        $history = $this->createStub(ChangeHistoryOperation::class);
        $domain = array('id' => 9, 'active' => 1, 'expiry_date' => '2026-01-01', 'fee_id' => 5, 'privacy' => 1);
        $pdo = self::database(array(self::row(1, DomainLedger::TYPE_PURCHASE, '2022-01-01')));
        $this->assertSame('', DomainLedger::bulkRenewal($pdo, $history, $domain, '2028-01-01', 2, array(), array(1, 'USD'), 7,
            '2026-12-06', '2026-12-06 10:00:00'));
        $insert = $pdo->statementsWith('INSERT INTO domain_transactions');
        $this->assertCount(1, $insert);
        foreach (array('type' => DomainLedger::TYPE_RENEWAL, 'amount' => '30.00', 'booked_amount' => '30.00', 'years' => 2,
                     'paid_through' => '2028-01-01', 'source' => DomainLedger::SOURCE_AT_FEE, 'transaction_date' => '2026-12-06') as $key => $value) {
            $this->assertSame($value, $insert[0]['params'][$key], $key);
        }
        $this->assertCount(1, $pdo->statementsWith('SET status_revision = status_revision + 1'));

        $skip = function (array $change, array $rows = array(), $fee = self::FEE, array $rates = array(), array $booked = array(1, 'USD')) use ($history, $domain) {
            $pdo = self::database($rows, $fee);
            $why = DomainLedger::bulkRenewal($pdo, $history, $change + $domain, '2027-01-01', 1, $rates, $booked, 7, '2026-12-06', '2026-12-06 10:00:00');
            $this->assertCount(0, $pdo->statementsWith('INSERT INTO domain_transactions'));
            return $why;
        };
        $this->assertStringContainsString("isn't a valid date", $skip(array('expiry_date' => '0000-00-00')));
        $this->assertSame("Its expiry date isn't set.", $skip(array('expiry_date' => '1970-01-01')));
        $this->assertStringContainsString('marked as sold', $skip(array('active' => DomainLedger::STATUS_SOLD)));
        $this->assertStringContainsString('no fee', $skip(array('fee_id' => 0)));
        $this->assertStringContainsString('no fee', $skip(array(), array(), null));
        $this->assertStringContainsString('0.00', $skip(array(), array(), array('renewal_fee' => '0.00', 'misc_fee' => '0.00', 'privacy_fee' => '0.00') + self::FEE));
        $this->assertStringContainsString('too large', $skip(array(), array(), array('renewal_fee' => '9999999999.99') + self::FEE));
        $this->assertStringContainsString('already recorded', $skip(array(), array(self::row(2, DomainLedger::TYPE_RENEWAL, '2026-01-01',
            array('paid_through' => '2027-01-01')))));
        $this->assertStringContainsString('last 60 days', $skip(array(), array(self::row(2, DomainLedger::TYPE_RENEWAL, '2026-11-20'))));
        $this->assertStringContainsString('EUR', $skip(array(), array(), self::FEE, array(1 => null), array(2, 'EUR')));
    }

} //@formatter:on
