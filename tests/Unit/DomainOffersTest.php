<?php
/**
 * /tests/Unit/DomainOffersTest.php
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

use DomainMOD\ChangeHistoryListColumns;
use DomainMOD\Currency;
use DomainMOD\DomainInvesting;
use DomainMOD\DomainOffers;
use DomainMOD\Form;
use PHPUnit\Framework\TestCase;

/*
 * The offers log (part 2 of the domain investing plan, see DomainOffers): the offer form's checks and the Outcome Date
 * rule, the per-domain summary and its exact Highest Offer, the Change History value, and the pages that use them
 */
class DomainOffersTest extends TestCase
{
    const TODAY = '2026-12-06';

    protected function setUp(): void
    {
        Form::$field_errors = array();
        DomainInvesting::resetAvailable();
    }

    protected function tearDown(): void
    {
        Form::$field_errors = array();
        DomainInvesting::resetAvailable();
    }

    private static function source($path)
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    private static function state(array $values = array())
    {
        return $values + array('kind' => '2', 'offer_date' => '2026-12-01', 'amount' => '1500', 'currency_id' => '1',
            'marketplace_id' => '0', 'outcome' => '1', 'outcome_date' => '', 'notes' => '');
    }

    private static function checked(array $values = array(), $stored_date = '')
    {
        return DomainOffers::checked(new Form(), self::state($values), self::TODAY, array(1, 2), array(7), $stored_date);
    }

    // Every posted field is read as a string, so an array (a crafted post) is an empty value with a field error, never
    // a TypeError from Date::checkDateFormat()
    public function testPostedFieldsThatArentStringsAreEmpty(): void
    {
        $state = DomainOffers::postedState(array('new_kind' => array('2'), 'new_offer_date' => array('2026-12-01'),
            'new_outcome_date' => array(), 'new_amount' => ' 12.5 ', 'new_notes' => "a\r\nb\rc"));
        $this->assertSame('', $state['kind']);
        $this->assertSame('', $state['offer_date']);
        $this->assertSame('', $state['outcome_date']);
        $this->assertSame('12.5', $state['amount']);
        $this->assertSame("a\nb\nc", $state['notes']);
        $this->assertNull(DomainOffers::checked(new Form(), $state + array(), self::TODAY, array(1), array()));
        $this->assertArrayHasKey('new_kind', Form::$field_errors);
        $this->assertArrayHasKey('new_offer_date', Form::$field_errors);
        $this->assertFalse(DomainOffers::dateInRange(array('2026-12-01'), self::TODAY));
    }

    public function testAnOfferIsCheckedAndNormalized(): void
    {
        $this->assertSame(array('kind' => 2, 'offer_date' => '2026-12-01', 'amount' => '1500.00', 'currency_id' => 1,
            'marketplace_id' => 0, 'outcome' => 1, 'outcome_date' => DomainInvesting::NOT_SET, 'notes' => ''), self::checked());
        $this->assertSame(array(), Form::$field_errors);
        $this->assertSame(7, self::checked(array('marketplace_id' => '7'))['marketplace_id']);
    }

    // An Inquiry stores no amount and no currency, whatever was sent, so a bad amount or currency never refuses it
    public function testAnInquiryIgnoresTheAmountAndCurrency(): void
    {
        $values = self::checked(array('kind' => '1', 'amount' => 'abc', 'currency_id' => '99'));
        $this->assertSame('0.00', $values['amount']);
        $this->assertSame(0, $values['currency_id']);
        $this->assertSame(array(), Form::$field_errors);
    }

    // The amount is read as Asking Price is (DomainInvesting::parsePrice()), and an Offer's must be above 0
    public function testAnOffersAmountIsParsedAsAPrice(): void
    {
        $this->assertSame('125.00', self::checked(array('amount' => '125.'))['amount']);
        foreach (array('125,50', '0', '', '-5', '1.234', '99999999999') as $amount) {
            Form::$field_errors = array();
            $this->assertNull(self::checked(array('amount' => $amount)), $amount);
            $this->assertSame(array('new_amount'), array_keys(Form::$field_errors), $amount);
        }
        Form::$field_errors = array();
        self::checked(array('amount' => '0.00'));
        $this->assertSame(array('Enter an amount greater than 0.'), Form::$field_errors['new_amount']);
    }

    // Kind, Outcome, and the ids must be the class's own values and whole numbers, never trusting the posted number
    public function testKindOutcomeAndIdsAreCheckedAgainstTheirValues(): void
    {
        foreach (array(array('kind' => '3'), array('kind' => '2.0'), array('outcome' => '7'), array('outcome' => '0'),
                     array('outcome' => '01'), array('currency_id' => '5'), array('currency_id' => '1e0'),
                     array('marketplace_id' => '-1'), array('marketplace_id' => 'x'), array('marketplace_id' => '8')) as $bad) {
            Form::$field_errors = array();
            $this->assertNull(self::checked($bad), json_encode($bad));
            $this->assertCount(1, Form::$field_errors, json_encode($bad));
        }
        // A marketplace that's gone since the form was opened gets the offer form's own message
        Form::$field_errors = array();
        self::checked(array('marketplace_id' => '8'));
        $this->assertSame(array(DomainOffers::marketplaceGoneMessage()), Form::$field_errors['new_marketplace_id']);
    }

    // The Offer Date is a real date from 1985-01-01 to the user's today, apart from an edit's unchanged stored date
    public function testTheOfferDatesRange(): void
    {
        foreach (array('1984-12-31', '2026-12-07', '2026-02-30', '2026-1-01', '') as $date) {
            Form::$field_errors = array();
            $this->assertNull(self::checked(array('offer_date' => $date)), $date);
            $this->assertSame(array('new_offer_date'), array_keys(Form::$field_errors), $date);
        }
        $this->assertNotNull(self::checked(array('offer_date' => '1985-01-01')));
        $this->assertNotNull(self::checked(array('offer_date' => self::TODAY)));
        // An edit keeps a stored date that's out of range now (such as one saved under another time zone's today)
        $this->assertNotNull(self::checked(array('offer_date' => '2026-12-07'), '2026-12-07'));
        // And the same for its Outcome Date, but only the stored one
        $state = self::state(array('outcome' => '5', 'outcome_date' => '2026-12-07'));
        $this->assertNotNull(DomainOffers::checked(new Form(), $state, self::TODAY, array(1), array(), '', '2026-12-07'));
        $this->assertNull(DomainOffers::checked(new Form(), $state, self::TODAY, array(1), array(), '', '2026-12-06'));
    }

    // The Outcome Date is a real date from the offer's date to today while the outcome isn't Open, and none while it is
    public function testTheOutcomeDatesRange(): void
    {
        $this->assertSame('2026-12-03', self::checked(array('outcome' => '3', 'outcome_date' => '2026-12-03'))['outcome_date']);
        foreach (array('2026-11-30', '2026-12-07', 'soon', '') as $date) {
            Form::$field_errors = array();
            $this->assertNull(self::checked(array('outcome' => '5', 'outcome_date' => $date)), $date);
            $this->assertSame(array('new_outcome_date'), array_keys(Form::$field_errors), $date);
        }
        $this->assertSame(DomainInvesting::NOT_SET, self::checked(array('outcome' => '1', 'outcome_date' => 'soon'))['outcome_date']);
    }

    // The Outcome Date defaults to today whenever the outcome changes to anything but Open (when the field still holds
    // the date the form was drawn with), and an outcome that stays the same keeps its stored date
    public function testTheOutcomeDateDefaultsToTodayOnAChange(): void
    {
        // A new offer, Open then Declined
        $this->assertSame(self::TODAY, DomainOffers::outcomeDate('3', '', '0', '', self::TODAY));
        // An existing offer moving from Open, and from Declined to Accepted, with the date left as drawn
        $this->assertSame(self::TODAY, DomainOffers::outcomeDate('3', '', '1', '', self::TODAY));
        $this->assertSame(self::TODAY, DomainOffers::outcomeDate('5', '2026-12-02', '3', '2026-12-02', self::TODAY));
        // A date the user typed is kept
        $this->assertSame('2026-12-04', DomainOffers::outcomeDate('5', '2026-12-04', '3', '2026-12-02', self::TODAY));
        // The same outcome keeps its stored date, and Open stores none
        $this->assertSame('2026-12-02', DomainOffers::outcomeDate('3', '2026-12-02', '3', '2026-12-02', self::TODAY));
        $this->assertSame(DomainInvesting::NOT_SET, DomainOffers::outcomeDate('1', '2026-12-02', '3', '2026-12-02', self::TODAY));
    }

    // The form's script does the same as the outcome is chosen, and shows the Amount only for an Offer
    public function testTheFormsScriptMatchesTheServer(): void
    {
        $script = self::source('js/offer-form.js');
        $this->assertStringContainsString("amount.hidden = kind.value !== '2';", $script);
        $this->assertStringContainsString("outcome_box.hidden = outcome.value === '1';", $script);
        $this->assertStringContainsString("if (outcome.value !== '1') {", $script);
        // Once it has set today, the drawn outcome and date match, so the server keeps a date picked after that, even
        // the one the form was drawn with
        $this->assertStringContainsString("drawn_outcome.value = outcome.value;\n                drawn_date.value = today;", $script);
        $this->assertSame('2026-12-02', DomainOffers::outcomeDate('5', '2026-12-02', '5', self::TODAY, self::TODAY));
        $this->assertSame(DomainOffers::KIND_OFFER, 2);
        $this->assertSame(DomainOffers::OUTCOME_OPEN, 1);
    }

    // A converted Highest Offer is formatted from its exact decimal string, so the last cents never change
    public function testTheHighestOfferIsFormattedExactly(): void
    {
        $currency = $this->getMockBuilder(Currency::class)->disableOriginalConstructor()->onlyMethods(array())->getMock();
        $settings = array('s_default_currency_symbol' => '$', 's_default_currency_symbol_order' => '0',
            's_default_currency_symbol_space' => '0');
        $this->assertSame('', DomainOffers::highestText(0, null, $settings, $currency));
        $this->assertSame('No rate', DomainOffers::highestText(2, null, $settings, $currency));
        $this->assertSame('$1,234,567,890,123,456.79', DomainOffers::highestText(1, '1234567890123456.79', $settings, $currency));
        $this->assertSame('$0.50', $currency->formatDecimal('.5', '$', '0', '0', null, false));
        $this->assertSame('12.00 EUR', $currency->formatDecimal('012', 'EUR', '1', '1', null, false));
        $this->assertSame('-1,000.10', $currency->formatDecimal('-1000.1', '', '0', '0', null, false));
        $this->assertSame('0.00', $currency->formatDecimal('abc', '', '0', '0', null, false));
        $this->assertSame('0.00', $currency->formatDecimal('-0.00', '', '0', '0', null, false));
    }

    // The summary picks the highest Offer row by its converted value rounded to cents, then the later date, then the
    // higher id, leaves out rows with no rate (or a 0 rate) and inquiries, and counts every row
    public function testTheSummaries(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        $pdo->exec("CREATE TABLE domain_offers (id INTEGER PRIMARY KEY, domain_id INTEGER, offer_date TEXT, kind INTEGER,
            amount TEXT, currency_id INTEGER, marketplace_id INTEGER, outcome INTEGER)");
        $pdo->exec("CREATE TABLE currency_conversions (currency_id INTEGER, user_id INTEGER, `conversion` TEXT)");
        $pdo->exec("CREATE TABLE currencies (id INTEGER PRIMARY KEY, currency TEXT)");
        $pdo->exec("INSERT INTO currencies VALUES (1, 'USD'), (2, 'EUR'), (3, 'JPY'), (4, 'CAD')");
        $pdo->exec("INSERT INTO currency_conversions VALUES (1, 5, '1.0000'), (2, 5, '2.0000'), (3, 5, '0.0000'), (1, 6, '9.0000')");
        $pdo->exec("INSERT INTO domain_offers VALUES
            (1, 10, '2026-11-01', 2, '100.00', 1, 0, 3),
            (2, 10, '2026-11-05', 2, '50.00', 2, 7, 2),
            (3, 10, '2026-11-09', 1, '0.00', 0, 0, 1),
            (4, 10, '2026-11-03', 2, '99999.00', 3, 0, 4),
            (5, 11, '2026-10-01', 2, '10.00', 4, 0, 1),
            (6, 12, '2026-10-01', 1, '0.00', 0, 0, 6),
            (30, 20, '2026-11-10', 2, '100.00', 1, 0, 1),
            (20, 20, '2026-11-12', 2, '50.00', 2, 0, 1),
            (40, 21, '2026-11-10', 2, '100.00', 1, 0, 1),
            (41, 21, '2026-11-10', 2, '50.00', 2, 0, 1)");
        $summaries = DomainOffers::summaries($pdo, array(10, 11, 12, 13, 20, 21), 5);
        $this->assertSame(array(10, 11, 12, 20, 21), array_keys($summaries));
        // A tie goes to the later offer_date even with the lower id, then to the higher id on the same date
        $this->assertSame('EUR', $summaries[20]['highest_currency']);
        $this->assertSame('EUR', $summaries[21]['highest_currency']);
        $this->assertSame(4, $summaries[10]['count']);
        $this->assertSame(3, $summaries[10]['offer_rows']);
        $this->assertSame(2, $summaries[10]['open']);
        $this->assertSame('2026-11-09', $summaries[10]['latest']);
        // 100.00 USD and 50.00 EUR (100.00) tie, so the later one wins, in its own amount and currency
        $this->assertEquals(100.0, (float) $summaries[10]['highest']);
        $this->assertSame('50.00', $summaries[10]['highest_amount']);
        $this->assertSame('EUR', $summaries[10]['highest_currency']);
        // No rate for CAD: an Offer row, but no highest
        $this->assertNull($summaries[11]['highest']);
        $this->assertSame(1, $summaries[11]['offer_rows']);
        // Only an inquiry: counted, but no Offer row
        $this->assertSame(0, $summaries[12]['offer_rows']);
        $this->assertSame('', $summaries[12]['highest_amount']);

        $rows = DomainOffers::attachSummaries($pdo, array((object) array('id' => '13'), (object) array('id' => '11')), 5);
        $this->assertNull($rows[0]->offer_summary);
        $this->assertSame(1, $rows[1]->offer_summary['count']);
    }

    // The list's columns, filter, and sort read the offers log with correlated subqueries for the user's rates, never a
    // join in the list's FROM, and the Highest Offer sorts "No rate" last whichever way it's sorted
    public function testTheListsSql(): void
    {
        $highest = DomainOffers::highestSql(5);
        $this->assertStringContainsString("ohcc.user_id = '5'", $highest);
        $this->assertStringContainsString('ohcc.conversion > 0', $highest);
        $this->assertStringContainsString("ohdo.kind = '2'", $highest);
        $this->assertStringContainsString('ROUND(CAST(ohdo.amount AS DECIMAL(65,2)) * CAST(ohcc.conversion AS DECIMAL(65,4)), 2)', $highest);
        $sort = DomainOffers::highestSort(5);
        $this->assertSame('ASC', $sort[0][1]);
        $this->assertStringContainsString('IS NULL THEN 1 ELSE 0 END', $sort[0][0]);
        $this->assertSame('COALESCE(' . $highest . ', 0)', $sort[1]);
        $list = new \DomainMOD\DomainList(new \DomainMOD\Tests\Support\QuotingPdo(), 5, array());
        $list->with_offers = true;
        $this->assertStringNotContainsString('domain_offers', $list->fromSql());
        $this->assertStringContainsString('domain_offers', $list->selectSql());
    }

    // The Change History value: kind and date, amount and currency (none for an Inquiry), marketplace with its id or
    // Direct, outcome and its date, and notes as stored (escaped once), so the page decodes it back to what was typed
    public function testTheHistoryValue(): void
    {
        $row = array('kind' => 2, 'offer_date' => '2026-12-01', 'amount' => '1500.00', 'marketplace_id' => 7, 'outcome' => 3,
            'outcome_date' => '2026-12-03', 'notes' => htmlspecialchars('A &amp; B <b>', ENT_QUOTES, 'UTF-8'));
        $value = DomainOffers::historyValue($row, 'Sedo &amp; Co', 'USD');
        $this->assertSame("Offer, 2026-12-01\n1500.00 USD\nSedo &amp; Co (#7)\nDeclined, 2026-12-03\nNotes: A &amp;amp; B &lt;b&gt;", $value);
        $this->assertSame("Notes: A &amp; B <b>", explode("\n", html_entity_decode($value, ENT_QUOTES, 'UTF-8'))[4]);
        $inquiry = DomainOffers::historyValue(array('kind' => 1, 'marketplace_id' => 0, 'outcome' => 1, 'notes' => '') + $row, '', '');
        $this->assertSame("Inquiry, 2026-12-01\nDirect\nOpen", $inquiry);
        // A marketplace that's gone keeps its id
        $this->assertStringContainsString("\n#7\n", DomainOffers::historyValue($row, '', 'USD'));
        $this->assertSame('offer:12', DomainOffers::historyField('12'));
        $this->assertSame('Offer', ChangeHistoryListColumns::fieldName((object) array('item_type' => 'domain', 'field' => 'offer:12',
            'old_display' => '', 'change_type' => 'update')));
        $this->assertSame('Offers', ChangeHistoryListColumns::fieldNames('domain')['offers']);
    }

    // The pages that show a converted Highest Offer look up missing rates first: the edit page only for a domain with an
    // Offer row (or, from part 3, a Profit and Loss entry, in the same one lookup), and Domains for Sale for its
    // signed-in table (never the downloads)
    public function testThePagesLookUpMissingRates(): void
    {
        $edit = self::source('domains/edit.php');
        $check = strpos($edit, 'if ($rates_for_ledger || ($offers_available && DomainMOD\\DomainOffers::hasOfferRows($pdo, $did))) {');
        $this->assertNotFalse($check);
        $this->assertSame($check, strrpos(substr($edit, 0, strpos($edit, '->ensureRates(', $check)), 'if ('));
        $this->assertLessThan(strpos($edit, "DomainMOD\\DomainOffers::editSection("), strpos($edit, '->ensureRates('));

        $for_sale = self::source('domains/for-sale.php');
        $rates = strpos($for_sale, '->ensureRates(');
        $this->assertNotFalse($rates);
        $this->assertGreaterThan(strpos($for_sale, "if (\$available && \$download === 'csv') {"), $rates);
        $this->assertLessThan(strpos($for_sale, 'DomainMOD\\DomainOffers::summaries('), $rates);
        // The downloads are built before it, and never read the offers
        $this->assertStringNotContainsString('domain_offers', self::source('classes/DomainMOD/ForSaleList.php'));
    }

    // Every reader of the offers log asks DomainOffers::isAvailable() (both parts), never the OFFERS part alone
    public function testTheOffersLogNeedsBothParts(): void
    {
        $this->assertFalse(DomainOffers::isAvailable(new \DomainMOD\Tests\Support\FakeDatabase()));
        foreach (array('domains/index.php', 'domains/list-data.php', 'domains/edit.php', 'domains/offer.php', 'domains/for-sale.php',
                     'assets/marketplaces.php', 'raw.php', 'classes/DomainMOD/DomainFilters.php', 'classes/DomainMOD/DomainList.php',
                     'classes/DomainMOD/Conversion.php', 'classes/DomainMOD/Login.php', 'settings/display/index.php') as $path) {
            $source = self::source($path);
            $this->assertStringContainsString('DomainOffers::isAvailable(', $source, $path);
            $this->assertStringNotContainsString('DomainInvesting::OFFERS)', $source, $path);
        }
        // The deletes ask whether the table exists instead, whatever the part's availability
        $this->assertStringContainsString("DomainMOD\\DomainInvesting::tableExists(\$pdo, 'domain_offers', 'marketplace_id')", self::source('assets/edit/marketplace.php'));
        // (the delete snapshot's counts read the offers and the ledger the same way, from 5.01.0's Profit and Loss)
        $operation = self::source('classes/DomainMOD/ChangeHistoryOperation.php');
        $this->assertStringContainsString("array('domain_offers' => 'offer_counts', 'domain_transactions' => 'ledger_counts')", $operation);
        $this->assertStringContainsString("DomainInvesting::tableExists(\$this->pdo, \$count_table, 'domain_id')", $operation);
    }

    // A domain's offers are deleted with it whenever their table has its domain_id, whatever the part's availability,
    // and a table missing the column is left alone, so its damage never stops a domain being deleted
    public function testDeletesNeedTheTableAndItsColumn(): void
    {
        $columns = function (array $pairs) {
            return new \DomainMOD\Tests\Support\RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.01.0'))),
                'SELECT ENGINE' => array(array(array('e' => 'InnoDB'))),
                'INFORMATION_SCHEMA.COLUMNS' => array(array_map(function ($pair) {
                    return array('TABLE_NAME' => $pair[0], 'COLUMN_NAME' => $pair[1]);
                }, $pairs))));
        };
        $pdo = $columns(array(array('domain_listings', 'domain_id'), array('domain_offers', 'id'), array('domain_offers', 'marketplace_id')));
        $this->assertTrue(DomainInvesting::tableExists($pdo, 'domain_listings', 'domain_id'));
        $this->assertFalse(DomainInvesting::tableExists($pdo, 'domain_offers', 'domain_id'));
        $this->assertTrue(DomainInvesting::tableExists($pdo, 'DOMAIN_OFFERS', 'Marketplace_ID'));
        $this->assertFalse(DomainInvesting::tableExists($pdo, 'marketplaces', 'id'));
        DomainInvesting::deleteForDomains($pdo, array(4, 4, 5));
        $this->assertCount(1, $pdo->statementsWith('DELETE FROM domain_listings WHERE domain_id IN (?, ?)'));
        $this->assertCount(0, $pdo->statementsWith('DELETE FROM domain_offers'));
        // Read once per connection
        $this->assertCount(1, $pdo->statementsWith('INFORMATION_SCHEMA.COLUMNS'));

        $pdo = $columns(array(array('domain_offers', 'domain_id')));
        DomainInvesting::deleteForDomains($pdo, array(4));
        $this->assertCount(1, $pdo->statementsWith('DELETE FROM domain_offers WHERE domain_id IN (?)'));
        $this->assertFalse(DomainInvesting::tableExists(new \DomainMOD\Tests\Support\RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.01.0'))),
            'INFORMATION_SCHEMA.COLUMNS' => new \PDOException('Gone away'))), 'domain_offers', 'domain_id'));
        // An older database's tables are leftovers the update recreates: never read or deleted from (the cache is by
        // connection, and a freed connection's id can be reused)
        DomainInvesting::resetAvailable();
        $pdo = new \DomainMOD\Tests\Support\RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
            'INFORMATION_SCHEMA.COLUMNS' => array(array(array('TABLE_NAME' => 'domain_offers', 'COLUMN_NAME' => 'domain_id')))));
        $this->assertFalse(DomainInvesting::tableExists($pdo, 'domain_offers', 'domain_id'));
        DomainInvesting::deleteForDomains($pdo, array(4));
        $this->assertCount(0, $pdo->statementsWith('DELETE FROM'));
        $this->assertCount(0, $pdo->statementsWith('INFORMATION_SCHEMA.COLUMNS'));
    }

    // A stand-in database at 5.01.0 whose domain_offers has its domain_id, with the engine $engine
    private static function offersTable($engine, $version = '5.01.0')
    {
        return new \DomainMOD\Tests\Support\RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => $version))),
            'SELECT ENGINE' => array(array(array('e' => $engine))),
            'INFORMATION_SCHEMA.COLUMNS' => array(array(array('TABLE_NAME' => 'domain_offers', 'COLUMN_NAME' => 'domain_id')))));
    }

    // While domain_offers isn't InnoDB, its delete wouldn't roll back with the domain's, so no domain is deleted: the
    // refusal is given before anything is deleted, and the engine is read each time, never from the request's cache
    public function testADeleteIsRefusedWhileTheOffersTableIsntInnoDB(): void
    {
        $pdo = self::offersTable('MyISAM');
        $message = DomainInvesting::deleteRefusal($pdo);
        $this->assertSame("The offers log table needs repair, so domains can't be deleted until it's restored or repaired.", $message);
        try {
            DomainInvesting::deleteForDomains($pdo, array(4));
            $this->fail('The delete was not refused');
        } catch (\DomainMOD\DomainDeleteRefused $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertCount(0, $pdo->statementsWith('DELETE FROM'));
        $this->assertCount(2, $pdo->statementsWith('SELECT ENGINE'));
        // The delete reads the table before its engine, so the engine can't change before the delete
        $order = array_map(function ($entry) {
            return strpos($entry['sql'], 'SELECT ENGINE') !== false ? 'engine'
                : (strpos($entry['sql'], 'SELECT 1 FROM `domain_offers` WHERE domain_id = 0 LIMIT 1') !== false ? 'read' : '');
        }, $pdo->log);
        $this->assertSame(array('engine', 'read', 'engine'), array_values(array_filter($order)));
        $this->assertSame(array('table_name' => 'domain_offers'), $pdo->statementsWith('SELECT ENGINE')[0]['params']);

        // An engine that can't be read counts as not InnoDB
        DomainInvesting::resetAvailable();
        $this->assertSame($message, DomainInvesting::deleteRefusal(self::offersTable(false)));

        // InnoDB (in any case) deletes, and an extra unique index is never asked about
        DomainInvesting::resetAvailable();
        $pdo = self::offersTable('innodb');
        $this->assertSame('', DomainInvesting::deleteRefusal($pdo));
        // The check before the transaction leaves nothing cached, so the delete reads the tables again inside it
        $this->assertCount(1, $pdo->statementsWith('INFORMATION_SCHEMA.COLUMNS'));
        DomainInvesting::tableExists($pdo, 'domain_offers', 'domain_id');
        $this->assertCount(2, $pdo->statementsWith('INFORMATION_SCHEMA.COLUMNS'));
        DomainInvesting::resetAvailable();
        $pdo->log = array();
        $pdo->beginTransaction();
        DomainInvesting::deleteForDomains($pdo, array(4));
        $this->assertCount(1, $pdo->statementsWith('DELETE FROM domain_offers WHERE domain_id IN (?)'));
        // The table is read, then its engine, then its rows are deleted, all inside the caller's transaction
        $order = array_map(function ($entry) {
            foreach (array('START TRANSACTION' => 'start', 'SELECT 1 FROM `domain_offers` WHERE domain_id = 0 LIMIT 1' => 'read',
                         'SELECT ENGINE' => 'engine', 'DELETE FROM domain_offers' => 'delete') as $text => $name) {
                if (strpos($entry['sql'], $text) !== false) return $name;
            }
            return '';
        }, $pdo->log);
        $this->assertSame(array('start', 'read', 'engine', 'delete'), array_values(array_filter($order)));
        $this->assertCount(0, $pdo->statementsWith('INFORMATION_SCHEMA.STATISTICS'));

        // A table that isn't there, or is missing its domain_id, or an older database's leftover, isn't deleted from, so
        // its engine never stops a delete
        foreach (array(array('5.01.0', array()), array('5.01.0', array(array('TABLE_NAME' => 'domain_offers', 'COLUMN_NAME' => 'id'))),
                     array('5.0.0', array(array('TABLE_NAME' => 'domain_offers', 'COLUMN_NAME' => 'domain_id')))) as list($version, $rows)) {
            DomainInvesting::resetAvailable();
            $pdo = new \DomainMOD\Tests\Support\RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => $version))),
                'SELECT ENGINE' => array(array(array('e' => 'MyISAM'))), 'INFORMATION_SCHEMA.COLUMNS' => array($rows)));
            $this->assertSame('', DomainInvesting::deleteRefusal($pdo), $version);
            $this->assertCount(0, $pdo->statementsWith('SELECT ENGINE'), $version);
        }
        // The refusal and the deletes agree on which tables are there, even when the first read of them fails (it isn't
        // cached) and a later one works
        DomainInvesting::resetAvailable();
        $reads = 0;
        $pdo = new \DomainMOD\Tests\Support\RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.01.0'))),
            'SELECT ENGINE' => array(array(array('e' => 'MyISAM'))),
            'INFORMATION_SCHEMA.COLUMNS' => function () use (&$reads) {
                if ($reads++ === 0) throw new \PDOException('Gone away');
                return array(array('TABLE_NAME' => 'domain_offers', 'COLUMN_NAME' => 'domain_id'));
            }));
        try {
            DomainInvesting::deleteForDomains($pdo, array(4));
            $this->fail('The delete was not refused');
        } catch (\DomainMOD\DomainDeleteRefused $e) {
            $this->assertCount(0, $pdo->statementsWith('DELETE FROM'));
        }
        // An empty list of domains deletes no rows and is never refused
        $this->assertSame(array('domain_listings' => 0, 'domain_offers' => 0, 'domain_transactions' => 0), DomainInvesting::deleteForDomains(self::offersTable('MyISAM'), array()));
    }

    // Both delete paths show the refusal and roll back: the edit page checks before its transaction and catches the
    // refusal before its general error, and the Bulk Updater checks before its confirm page and catches the refusal in its
    // delete
    public function testBothDeletePathsShowTheRefusal(): void
    {
        $edit = self::source('domains/edit.php');
        $branch = substr($edit, strpos($edit, 'if ($del === 1) {'));
        // checked before anything is written, after the CSRF and read-only checks, inside the try so its refusal and its
        // errors are handled as the delete's own
        $check = strpos($branch, '$delete_refusal = DomainMOD\\DomainInvesting::deleteRefusal($pdo);');
        $this->assertNotFalse($check);
        $this->assertLessThan($check, strpos($branch, '$system->readOnlyCheck($edit_page);'));
        $this->assertLessThan($check, strpos($branch, "    try {\n"));
        $this->assertLessThan(strpos($branch, '$pdo->beginTransaction();'), $check);
        $this->assertStringContainsString("if (\$delete_refusal !== '') throw new DomainMOD\\DomainDeleteRefused(\$delete_refusal);", $branch);
        $refused = strpos($branch, '} catch (DomainMOD\\DomainDeleteRefused $e) {');
        $this->assertNotFalse($refused);
        $this->assertLessThan(strpos($branch, '} catch (Exception $e) {'), $refused);
        $this->assertLessThan($refused, strpos($branch, "DomainMOD\\DomainInvesting::deleteForDomains(\$pdo, array(\$did));"));
        $catch = substr($branch, $refused, strpos($branch, '} catch (Exception $e) {') - $refused);
        $this->assertStringContainsString('if ($pdo->InTransaction()) $pdo->rollback();', $catch);
        $this->assertStringContainsString('$e->getMessage()', $catch);
        $this->assertStringNotContainsString('throw', $catch);
        $this->assertStringNotContainsString('exit', $catch);

        $bulk = self::source('bulk/main/index.php');
        $check = strpos($bulk, '} elseif ($action == "DD" && ($bulk_delete_refusal = DomainMOD\\DomainInvesting::deleteRefusal($pdo)) !== \'\') {');
        $this->assertNotFalse($check);
        $this->assertLessThan(strpos($bulk, '} elseif ($action == "DD" && DomainMOD\\BulkDeleteConfirm::posted('), $check);
        $branch = substr($bulk, $check, strpos($bulk, '} elseif ($action == "DD" && DomainMOD\\BulkDeleteConfirm::posted(') - $check);
        $this->assertStringContainsString("\$_SESSION['s_message_danger'] .= \$bulk_delete_refusal . '<BR>';", $branch);
        $this->assertStringContainsString('$submission_failed = 1;', $branch);
        $delete = substr($bulk, strpos($bulk, "DomainMOD\\DomainInvesting::deleteForDomains(\$pdo, \$domain_id_list);"));
        $refused = strpos($delete, '} catch (DomainMOD\\DomainDeleteRefused $e) {');
        $this->assertNotFalse($refused);
        $this->assertLessThan(strpos($delete, '} catch (Exception $e) {'), $refused);
        $catch = substr($delete, $refused, strpos($delete, '} catch (Exception $e) {') - $refused);
        $this->assertStringContainsString('if ($pdo->InTransaction()) $pdo->rollback();', $catch);
        $this->assertStringContainsString("\$_SESSION['s_message_danger'] .= \$e->getMessage() . '<BR>';", $catch);
        $this->assertStringContainsString('$submission_failed = 1;', $catch);
        $this->assertStringNotContainsString('throw', $catch);
    }

    // A stand-in database at 5.01.0 with every offers column in shape, whose domain_offers is sound unless $wrong names
    // what's wrong with it: 'engine', 'primary', 'auto' (an id with a default instead), 'unique', or 'fails' (its engine
    // can't be read). $version is the database's version (or a list, one for each successive read of it), and $for_sale
    // adds part 1's columns in shape too.
    private static function offersDatabase($wrong = '', $version = '5.01.0', $for_sale = false)
    {
        $rows = array();
        foreach ($for_sale ? array(DomainInvesting::FOR_SALE, DomainInvesting::OFFERS) : array(DomainInvesting::OFFERS) as $part) {
            foreach (DomainInvesting::COLUMN_SHAPES[$part] as $table => $columns) {
                foreach ($columns as $column => $shape) {
                    $rows[] = array('a' => $table, 'b' => $column, 't' => $shape[0], 'n' => $shape[1], 'd' => $shape[2]);
                }
            }
        }
        return new \DomainMOD\Tests\Support\RecordingPdo(array('SELECT db_version' => array_map(function ($each) {
                return array(array('db_version' => $each));
            }, (array) $version),
            'TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT' => array($rows),
            'SELECT ENGINE' => $wrong === 'fails' ? new \PDOException('Gone away') : array(array(array('e' => $wrong === 'engine' ? 'MyISAM' : 'InnoDB'))),
            "INDEX_NAME = 'PRIMARY'" => array(array(array('k' => $wrong === 'primary' ? 'domain_id,id' : 'id'))),
            // The table's own indexes aren't unique, so they're found only by a query that doesn't ask for unique ones
            "AND INDEX_NAME <> 'PRIMARY'" => function ($sql) use ($wrong) {
                $rows = strpos($sql, 'AND NON_UNIQUE = 0') === false
                    ? array(array('k' => 'domain_date'), array('k' => 'date_domain'), array('k' => 'marketplace_id')) : array();
                if ($wrong === 'unique') $rows[] = array('k' => 'domain_marketplace');
                return $rows;
            },
            'COLUMN_NAME, IS_NULLABLE, COLUMN_DEFAULT, EXTRA' => array(array_map(function ($column) use ($wrong) {
                return $column === 'id' ? array('c' => 'id', 'n' => 'NO', 'd' => $wrong === 'auto' ? '0' : null,
                    'x' => $wrong === 'auto' ? '' : 'auto_increment') : array('c' => $column, 'n' => 'NO', 'd' => null, 'x' => '');
            }, array_keys(DomainInvesting::COLUMN_SHAPES[DomainInvesting::OFFERS]['domain_offers'])))));
    }

    // The offers log is on only while domain_offers is sound: InnoDB, id its primary key and AUTO_INCREMENT, and no
    // other unique index, so a log changed outside a restore is treated as unavailable rather than written to
    public function testTheOffersLogNeedsASoundTable(): void
    {
        $this->assertTrue(DomainInvesting::isAvailable(self::offersDatabase(), DomainInvesting::OFFERS));
        foreach (array('engine', 'primary', 'auto', 'unique') as $wrong) {
            DomainInvesting::resetAvailable();
            $pdo = self::offersDatabase($wrong);
            $this->assertFalse(DomainInvesting::isAvailable($pdo, DomainInvesting::OFFERS), $wrong);
            $this->assertSame(array('table_name' => 'domain_offers'), $pdo->statementsWith('SELECT ENGINE')[0]['params'], $wrong);
        }
        // Worked out once per request for each connection
        DomainInvesting::resetAvailable();
        $pdo = self::offersDatabase();
        DomainInvesting::isAvailable($pdo, DomainInvesting::OFFERS);
        DomainInvesting::isAvailable($pdo, DomainInvesting::OFFERS);
        $this->assertCount(1, $pdo->statementsWith('SELECT ENGINE'));
        // A table read that fails turns it off
        DomainInvesting::resetAvailable();
        $this->assertFalse(DomainInvesting::isAvailable(self::offersDatabase('fails'), DomainInvesting::OFFERS));
        // Part 1's tables aren't asked about: with its columns in shape, it's available whatever their engines
        DomainInvesting::resetAvailable();
        $rows = array();
        foreach (DomainInvesting::COLUMN_SHAPES[DomainInvesting::FOR_SALE] as $table => $columns) {
            foreach ($columns as $column => $shape) {
                $rows[] = array('a' => $table, 'b' => $column, 't' => $shape[0], 'n' => $shape[1], 'd' => $shape[2]);
            }
        }
        $pdo = new \DomainMOD\Tests\Support\RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.01.0'))),
            'TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT' => array($rows),
            'SELECT ENGINE' => array(array(array('e' => 'MyISAM')))));
        $this->assertTrue(DomainInvesting::isAvailable($pdo, DomainInvesting::FOR_SALE));
        $this->assertCount(0, $pdo->statementsWith('SELECT ENGINE'));
    }

    // DomainHealth::tableIsSound() asks for AUTO_INCREMENT and no other unique index only when it's told to, so its
    // other callers (such as RedirectCheck) see no change
    public function testTheSoundnessOptionsAreOffByDefault(): void
    {
        $columns = array_values(array_diff(array_keys(DomainInvesting::COLUMN_SHAPES[DomainInvesting::OFFERS]['domain_offers']), array('id')));
        foreach (array('auto', 'unique') as $wrong) {
            $pdo = self::offersDatabase($wrong);
            $this->assertTrue(\DomainMOD\DomainHealth::tableIsSound($pdo, 'domain_offers', 'id', $columns), $wrong);
            $this->assertCount(0, $pdo->statementsWith("AND INDEX_NAME <> 'PRIMARY'"), $wrong);
        }
        $this->assertFalse(\DomainMOD\DomainHealth::tableIsSound(self::offersDatabase('auto'), 'domain_offers', 'id', $columns, true));
        $this->assertTrue(\DomainMOD\DomainHealth::tableIsSound(self::offersDatabase('unique'), 'domain_offers', 'id', $columns, true));
        $this->assertFalse(\DomainMOD\DomainHealth::tableIsSound(self::offersDatabase('unique'), 'domain_offers', 'id', $columns, false, true));
        $this->assertTrue(\DomainMOD\DomainHealth::tableIsSound(self::offersDatabase('auto'), 'domain_offers', 'id', $columns, false, true));
        $this->assertTrue(\DomainMOD\DomainHealth::tableIsSound(self::offersDatabase(), 'domain_offers', 'id', $columns, true, true));
    }

    // The offer page's hints end with a full stop (the Outcome Date's says what the date is, since the field shows only
    // while the outcome isn't Open), and a read-only user sees the edit page's table without links
    public function testTheOfferPageAndSection(): void
    {
        // The table's scroll region has its own name, not its section's (axe's landmark-unique, small fixes batch 4)
        $section = self::source('classes/DomainMOD/DomainOffers.php');
        $this->assertStringContainsString("role=\"region\" aria-label=\"'\n                . \$esc(_('Offers and Inquiries')) . '\"><table", $section);
        $this->assertStringNotContainsString("aria-label=\"'\n                . \$esc(_('Offers')) . '\"", $section);
        $this->assertSame("Don't add a buyer's contact details here.", DomainOffers::notesHint());
        $this->assertSame('The date the offer or inquiry reached this outcome.', DomainOffers::outcomeDateHint());
        $this->assertStringContainsString("_('Outcome Date') . ' (YYYY-MM-DD)', \$esc(DomainMOD\\DomainOffers::outcomeDateHint()),", self::source('domains/offer.php'));
        $this->assertStringNotContainsString('Not used while the outcome is Open.', self::source('domains/offer.php'));
        $offer = self::source('domains/offer.php');
        $this->assertStringContainsString("if (!DomainMOD\\DomainOffers::isAvailable(\$pdo)) {", $offer);
        $this->assertStringContainsString("DomainMOD\\DomainOffers::offer(\$pdo, \$did, \$oid)", $offer);
        $this->assertStringContainsString("(string) \$old['revision'] !== \$posted_text('new_revision')", $offer);
        // The generation is checked before the transaction and again once the Change History holds the restore lock
        $write = substr($offer, strpos($offer, '$write = function'));
        $this->assertLessThan(strpos($write, '->start(DomainMOD\\ChangeHistory::SOURCE_USER'), strpos($write, 'generationHolds('));
        $apply = substr($offer, strpos($offer, '$apply = function'));
        $this->assertLessThan(strpos($apply, 'FOR UPDATE'), strpos($apply, 'generationHolds('));
        // The script's hidden fields are inside its wrapper (it finds them there), every menu shows its field error, and
        // the stored names are shown as stored (escaped), never decoded into the option's HTML
        $wrapper = substr($offer, strpos($offer, "echo '<div data-domainmod-offer-form"));
        $wrapper = substr($wrapper, 0, strpos($wrapper, "echo '</div>';\necho \$form->showInputHidden('did'"));
        $this->assertStringContainsString("showInputHidden('new_drawn_outcome', \$drawn_outcome)", $wrapper);
        $this->assertStringContainsString("showInputHidden('new_drawn_outcome_date', \$drawn_date)", $wrapper);
        foreach (array('new_kind', 'new_currency_id', 'new_marketplace_id', 'new_outcome') as $menu) {
            $this->assertStringContainsString("showDropdownBottom('', '" . $menu . "')", $offer, $menu);
        }
        $this->assertStringNotContainsString("\$unsanitize->text(\$marketplace_name)", $offer);
        // The Danger Zone names the stored offer's date, never the posted one
        $this->assertStringContainsString("\$layout->dangerZone(_('Offer'), (string) \$stored['offer_date'],", $offer);
        $this->assertStringNotContainsString("\$unsanitize->text(\$currency_row->name)", $offer);
        // The calendar reads only a real YYYY-MM-DD date, never rolling 2026-02-30 over into March (see
        // testTheOfferDatesKeepWhatWasTyped() for its typed text)
        $footer = self::source('_includes/layout/date-picker-footer.inc.php');
        $parse = substr($footer, strpos($footer, 'function domainmodDatePickerParse(text) {'));
        $this->assertStringContainsString('date.getDate() === Number(parts[3]) ? date : undefined;', substr($parse, 0, strpos($parse, "\n    }\n")));
        $this->assertStringContainsString('options.parseDate = domainmodDatePickerParse;', $footer);
        $edit = self::source('domains/edit.php');
        $this->assertStringContainsString("(\$_SESSION['s_read_only'] ?? '') != '1', (string) DomainMOD\\RestoreGeneration::current()));", $edit);
    }

    /*
     * The offer form's dates keep what was typed (domainmodDatePickerKeepTyped(), shared with the Order Expiry Date): an
     * impossible date such as 2026-02-30 stays in the field when it loses focus, rather than being emptied, so the
     * server's error shows beside it. The form's script tells the calendar when it sets the Outcome Date's default, so
     * that date isn't put back to what was typed before.
     */
    public function testTheOfferDatesKeepWhatWasTyped(): void
    {
        $footer = self::source('_includes/layout/date-picker-footer.inc.php');
        $helper = substr($footer, strpos($footer, 'function domainmodDatePickerKeepTyped(field, options, on_ready) {'));
        $helper = substr($helper, 0, strpos($helper, "\n    }\n"));
        foreach (array('var typed = field.value;', 'if (typed !== null && field.value !== typed) field.value = typed;',
                     'if (event.isTrusted) typed = field.value;', "field.addEventListener('domainmod-date-set', function () {\n            typed = null;",
                     'options.parseDate = domainmodDatePickerParse;', 'options.onOpen = domainmodDatePickerOpen;',
                     'domainmodDatePickerReady(selected_dates, date_string, picker);', 'if (on_ready) on_ready(picker);',
                     "if (day && !day.classList.contains('flatpickr-disabled')) typed = null;", "addEventListener('click', picked, true);",
                     "if (event.key === 'Enter') picked(event);", 'options.onChange = keep;', 'options.onValueUpdate = keep;',
                     'options.onClose = keep;', "var picker = flatpickr(field, options);\n        keep();",
                     'if (picker.mobileInput) typed = null;') as $part) {
            $this->assertStringContainsString($part, $helper, $part);
        }
        // Both offer dates use it, with the offer's range, and nothing else gives them a calendar
        $block = substr($footer, strpos($footer, 'if (isset($date_picker_offer))'));
        $block = substr($block, 0, strpos($block, '<?php } ?>'));
        $this->assertStringContainsString("document.querySelectorAll('input[name=\"new_offer_date\"], input[name=\"new_outcome_date\"]').forEach(function (field) {\n        domainmodDatePickerKeepTyped(field, {", $block);
        $this->assertStringContainsString('allowInput: true,', $block);
        $this->assertStringContainsString("minDate: '<?php echo DomainMOD\\DomainOffers::EARLIEST_DATE; ?>',", $block);
        $this->assertStringContainsString("maxDate: '<?php echo htmlspecialchars((string) \$date_picker_offer, ENT_QUOTES, 'UTF-8'); ?>',", $block);
        $this->assertStringNotContainsString('flatpickr(', str_replace('flatpickr.l10ns', '', $block));
        $this->assertSame(1, substr_count($footer, 'new_offer_date'));
        // The script sends the event once it has set today, whether or not the calendar is there
        $script = self::source('js/offer-form.js');
        $set = substr($script, strpos($script, 'if (outcome_date._flatpickr) {'));
        $event = strpos($set, "outcome_date.dispatchEvent(new CustomEvent('domainmod-date-set'));");
        $this->assertNotFalse($event);
        // Set without Flatpickr's change and update hooks, which would put back what was typed before the event says not to
        $this->assertStringContainsString('outcome_date._flatpickr.setDate(today, false);', $set);
        // Once, after the if and its else, so it's sent in both
        $branches_end = strpos($set, "outcome_date.value = today;\n                }\n");
        $this->assertNotFalse($branches_end);
        $this->assertGreaterThan($branches_end, $event);
        $this->assertSame(1, substr_count($script, 'dispatchEvent('));
        $this->assertLessThan(strpos($set, 'drawn_outcome.value = outcome.value;'), $event);
    }

    /*
     * The offer page's message when the offers log isn't available: a damaged domain_offers in an upgraded database
     * (not InnoDB, id not its primary key or not AUTO_INCREMENT, or another unique index) needs repair, while a database
     * that isn't upgraded yet gets the offers log with the next database update
     */
    public function testTheOfferPageSaysWhenTheTableNeedsRepair(): void
    {
        $repair = "The offers log table needs repair, so offers can't be added or changed until it's restored or repaired.";
        $update = DomainInvesting::unavailableMessage();
        foreach (array('engine', 'primary', 'auto', 'unique') as $wrong) {
            DomainInvesting::resetAvailable();
            $pdo = self::offersDatabase($wrong, '5.01.0', true);
            $this->assertTrue(DomainInvesting::needsRepair($pdo, DomainInvesting::OFFERS), $wrong);
            $this->assertSame($repair, DomainOffers::unavailableMessage($pdo), $wrong);
        }
        // A sound table isn't one to repair, and neither is a database before the update or a table whose engine can't
        // be read (each of those gets the update message)
        DomainInvesting::resetAvailable();
        $this->assertFalse(DomainInvesting::needsRepair(self::offersDatabase('', '5.01.0', true), DomainInvesting::OFFERS));
        foreach (array(array('engine', '5.0.0'), array('fails', '5.01.0')) as list($wrong, $version)) {
            DomainInvesting::resetAvailable();
            $pdo = self::offersDatabase($wrong, $version, true);
            $this->assertFalse(DomainInvesting::needsRepair($pdo, DomainInvesting::OFFERS), $wrong . ' ' . $version);
            $this->assertSame($update, DomainOffers::unavailableMessage($pdo), $wrong . ' ' . $version);
        }
        DomainInvesting::resetAvailable();
        $this->assertSame($update, DomainOffers::unavailableMessage(new \DomainMOD\Tests\Support\FakeDatabase()));
        // Part 1 out of shape: the update message, even with domain_offers damaged
        DomainInvesting::resetAvailable();
        $this->assertSame($update, DomainOffers::unavailableMessage(self::offersDatabase('engine')));
        // resetAvailable() forgets it: the same connection, after a restore of a database from before the update
        DomainInvesting::resetAvailable();
        $pdo = self::offersDatabase('engine', array('5.01.0', '5.0.0'), true);
        $this->assertTrue(DomainInvesting::needsRepair($pdo, DomainInvesting::OFFERS));
        $this->assertTrue(DomainInvesting::needsRepair($pdo, DomainInvesting::OFFERS), 'Worked out once per request');
        DomainInvesting::resetAvailable();
        $this->assertFalse(DomainInvesting::needsRepair($pdo, DomainInvesting::OFFERS));
        $this->assertSame($update, DomainOffers::unavailableMessage($pdo));
        // The offer page shows it, escaped, on the edit page it goes back to
        $offer = self::source('domains/offer.php');
        $this->assertStringContainsString("htmlspecialchars(DomainMOD\\DomainOffers::unavailableMessage(\$pdo), ENT_QUOTES, 'UTF-8')", $offer);
        $this->assertStringNotContainsString('DomainInvesting::unavailableMessage()', $offer);
    }

    // An offer's Change History value shows one detail per line, escaped, never run together on one line
    public function testTheHistoryShowsAnOfferLineByLine(): void
    {
        if (!defined('SOFTWARE_TITLE')) define('SOFTWARE_TITLE', 'DomainMOD');
        $columns = new ChangeHistoryListColumns(array('s_default_timezone' => 'UTC'));
        $value = DomainOffers::historyValue(array('kind' => 2, 'offer_date' => '2026-12-01', 'amount' => '1500.00',
            'marketplace_id' => 0, 'outcome' => 3, 'outcome_date' => '2026-12-03',
            'notes' => htmlspecialchars("First <b>\r\nSecond", ENT_QUOTES, 'UTF-8')), '', 'USD');
        $row = (object) array('id' => 1, 'item_type' => 'domain', 'field' => 'offer:12', 'change_type' => 'update', 'detail' => '',
            'old_value' => '', 'new_value' => $value, 'old_display' => '', 'new_display' => '', 'item_name' => 'example.com');
        $cell = new \ReflectionMethod($columns, 'valueCell');
        $html = $cell->invoke($columns, $row, 'new');
        $this->assertStringStartsWith('<span class="domainmod-history-text domainmod-history-preview">Offer, 2026-12-01' . "\n"
            . '1500.00 USD' . "\n" . 'Direct' . "\n" . 'Declined, 2026-12-03' . "\n" . 'Notes: First &lt;b&gt;' . "\n" . 'Second</span> <details', $html);
        $this->assertStringContainsString('<summary>Show full text</summary>', $html);
        $this->assertSame('', $cell->invoke($columns, $row, 'old'));
        // Long notes show their first lines, as a long Notes change does, with the whole value a click away
        $long = DomainOffers::historyValue(array('kind' => 1, 'offer_date' => '2026-12-01', 'amount' => '', 'marketplace_id' => 0,
            'outcome' => 1, 'outcome_date' => '', 'notes' => implode("\n", range(1, 40))), '', '');
        $html = $cell->invoke($columns, (object) (array('new_value' => $long) + (array) $row), 'new');
        $shown = substr($html, 0, strpos($html, ' <details'));
        $this->assertSame(ChangeHistoryListColumns::SUMMARY_LINES, substr_count($shown, "\n"));
        $this->assertStringEndsWith("\n…</span>", $shown);
        $this->assertStringContainsString('aria-label="example.com, Offer, To (change 1)">Inquiry, 2026-12-01' . "\n" . 'Direct', $html);
        $this->assertStringContainsString("\n40</div></details>", $html);
    }

    // The offer page is titled for what it does: Add Offer for a new one, Edit Offer for one of the domain's own
    public function testTheOfferPageTitle(): void
    {
        $settings = self::source('_includes/settings/domains-offer.inc.php');
        $this->assertStringContainsString("if ((int) (is_scalar(\$_REQUEST['id'] ?? null) ? \$_REQUEST['id'] : 0) !== 0) {\n\n    \$page_title = _('Edit Offer');\n\n} else {\n\n    \$page_title = _('Add Offer');", $settings);
        $this->assertStringContainsString("\$breadcrumb = \$page_title;", $settings);
        // The page reads its id the same way
        $this->assertStringContainsString("\$oid = (int) (is_scalar(\$_REQUEST['id'] ?? null) ? \$_REQUEST['id'] : 0);", self::source('domains/offer.php'));
    }
}
