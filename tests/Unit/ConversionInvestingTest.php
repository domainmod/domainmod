<?php
/**
 * /tests/Unit/ConversionInvestingTest.php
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

use DomainMOD\Conversion;
use DomainMOD\HttpClient;
use DomainMOD\Log;
use DomainMOD\Time;
use DomainMOD\Tests\Support\FakeDatabase;
use PHPUnit\Framework\TestCase;

/*
 * Domain investing's currencies in the conversion rates (5.01.0, see the domain investing plan, section 5): the asking
 * prices' currencies get viewing rates, a 0.0000 rate counts as none, the update task refreshes them on their own after
 * the fee currencies, and a default currency change drops the rates it didn't write
 */
class ConversionInvestingTest extends TestCase
{
    private function conversion($pdo, $investing_sql, array $methods = array(), array $rates = array())
    {
        $conversion = $this->getMockBuilder(Conversion::class)->disableOriginalConstructor()
            ->onlyMethods(array_merge(array('investingCurrencies', 'getConvRate'), $methods))->getMock();
        $conversion->method('investingCurrencies')->willReturn($investing_sql);
        $conversion->method('getConvRate')->willReturnCallback(function ($from_currency) use ($rates) {
            return $rates[$from_currency] ?? false;
        });
        $conversion->deeb = (object) array('cnxx' => $pdo);
        $conversion->log = $this->createMock(Log::class);
        $conversion->time = $this->createMock(Time::class);
        $conversion->time->method('stamp')->willReturn('2026-12-05 12:00:00');
        return $conversion;
    }

    private function database()
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        $pdo->exec("CREATE TABLE currency_conversions (id INTEGER PRIMARY KEY, currency_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
            `conversion` TEXT NOT NULL, insert_time TEXT NOT NULL DEFAULT '', update_time TEXT NOT NULL DEFAULT '',
            CONSTRAINT user_currency UNIQUE (user_id, currency_id))");
        // The user's settings row, read before rates are saved (see Conversion::writeInCurrency())
        $pdo->exec("CREATE TABLE user_settings (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, default_currency TEXT NOT NULL)");
        $pdo->exec("INSERT INTO user_settings (user_id, default_currency) VALUES (5, 'USD')");
        return $pdo;
    }

    public function testARateTooSmallToStoreIsntStorable(): void
    {
        $this->assertTrue(Conversion::storable('0.0001'));
        $this->assertTrue(Conversion::storable(1));
        $this->assertFalse(Conversion::storable('0.00004'));
        $this->assertFalse(Conversion::storable(false));
        $this->assertFalse(Conversion::storable(0));
    }

    public function testMissingRatesLeaveTheInvestingCurrenciesOutBeforeTheUpdate(): void
    {
        $pdo = new FakeDatabase();
        $this->conversion($pdo, '')->missingRates(5);
        $sql = end($pdo->queries);
        $this->assertStringContainsString('0 AS investing', $sql);
        $this->assertStringNotContainsString('sale_currency_id', $sql);
        $this->assertStringNotContainsString('`conversion` > 0', $sql);
    }

    public function testMissingRatesAddTheInvestingCurrenciesWithAZeroRateAsMissing(): void
    {
        $pdo = new FakeDatabase();
        $this->conversion($pdo, "SELECT sale_currency_id FROM domains WHERE sale_currency_id <> 0")->missingRates(5);
        $sql = end($pdo->queries);
        $this->assertStringContainsString('SELECT sale_currency_id FROM domains WHERE sale_currency_id <> 0', $sql);
        $this->assertStringContainsString('AS investing', $sql);
        $this->assertStringContainsString('AND cc.`conversion` > 0))', $sql);
        // A fee currency's stored 0.0000 rate is left as it is (only the investing branch checks the amount), even when an
        // asking price uses the currency too, so it isn't looked up again on every page load
        $this->assertSame(1, substr_count($sql, '`conversion` > 0'));
        $investing_branch = substr($sql, strpos($sql, 'OR (c.id IN'));
        $this->assertMatchesRegularExpression('/SELECT sale_currency_id FROM domains WHERE sale_currency_id <> 0\s+\)\s+AND c\.id NOT IN\s+\(\s+SELECT currency_id\s+FROM fees/', $investing_branch);
    }

    public function testTheSaleCurrencyIsReadOnlyOnceTheFeatureIsThere(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Conversion.php');
        $this->assertStringContainsString("if (!DomainInvesting::isAvailable(\$this->deeb->cnxx)) return '';", $source);
        // The Profile page's all-or-nothing batch stays the fee currencies only
        foreach (array('getActiveCurrencies', 'lockedActiveCurrencyIds') as $method) {
            $start = strpos($source, 'public function ' . $method . '(');
            $body = substr($source, $start, strpos($source, "\n    }\n", $start) - $start);
            $this->assertStringNotContainsString('investing', $body, $method);
        }
    }

    public function testAnInvestingRateThatWouldStoreAsZeroIsAFailedLookup(): void
    {
        $pdo = $this->database();
        $conversion = $this->conversion($pdo, 'x', array('missingRates', 'failedRateFile'), array('IRR' => '0.00002', 'EUR' => '1.1'));
        $conversion->method('missingRates')->willReturn(array((object) array('id' => 7, 'currency' => 'IRR', 'investing' => 1),
            (object) array('id' => 8, 'currency' => 'EUR', 'investing' => 1)));
        $file = function ($from_currency) {
            return sys_get_temp_dir() . '/domainmod-test-' . getmypid() . '-' . $from_currency . '.failed';
        };
        $conversion->method('failedRateFile')->willReturnCallback($file);
        $method = new \ReflectionMethod(Conversion::class, 'addMissingRates');
        $method->invoke($conversion, 5, 'USD');
        $this->assertSame(array(8 => '1.1'), $pdo->query("SELECT currency_id, `conversion` FROM currency_conversions")->fetchAll(\PDO::FETCH_KEY_PAIR));
        // with the failed lookup's wait marked
        $this->assertFileExists($file('IRR'));
        @unlink($file('IRR'));
    }

    public function testTheUpdateTaskRefreshesInvestingCurrenciesOneByOne(): void
    {
        $pdo = $this->database();
        $pdo->exec("INSERT INTO currency_conversions (currency_id, user_id, `conversion`) VALUES (8, 5, '1.0')");
        $conversion = $this->conversion($pdo, 'x', array('getActiveCurrencies', 'investingOnlyCurrencies'),
            array('CAD' => '0.7', 'EUR' => '1.1', 'XXX' => false));
        $conversion->method('getActiveCurrencies')->willReturn(array((object) array('id' => 2, 'currency' => 'CAD')));
        $conversion->method('investingOnlyCurrencies')->willReturn(array((object) array('id' => 9, 'currency' => 'XXX'),
            (object) array('id' => 8, 'currency' => 'EUR')));
        $message = $conversion->updateRates('USD', 5, true, false);
        // The fee currency's message is unchanged by a currency only an asking price uses
        $this->assertSame('Conversion Rates updated.<BR>', $message);
        $this->assertSame(array(2 => '0.7', 8 => '1.1'), $pdo->query("SELECT currency_id, `conversion` FROM currency_conversions WHERE user_id = 5 ORDER BY currency_id")
            ->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    // With no fee in any currency yet, the update task still refreshes the asking prices' currencies
    public function testTheUpdateTaskRefreshesInvestingCurrenciesWithNoFees(): void
    {
        $pdo = $this->database();
        $conversion = $this->conversion($pdo, 'x', array('getActiveCurrencies', 'investingOnlyCurrencies'), array('EUR' => '1.1'));
        $conversion->method('getActiveCurrencies')->willReturn(array());
        $conversion->method('investingOnlyCurrencies')->willReturn(array((object) array('id' => 8, 'currency' => 'EUR')));
        $this->assertSame('', $conversion->updateRates('USD', 5, true, false));
        $this->assertSame(array(8 => '1.1'), $pdo->query("SELECT currency_id, `conversion` FROM currency_conversions WHERE user_id = 5")
            ->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    // The fee and investing lookups share one time limit, so a slow rate service can't take two limits' worth
    public function testTheFeeAndInvestingLookupsShareOneTimeLimit(): void
    {
        $pdo = $this->database();
        $deadlines = array();
        $conversion = $this->conversion($pdo, 'x', array('getActiveCurrencies', 'investingOnlyCurrencies', 'lookupOne'));
        $conversion->method('getActiveCurrencies')->willReturn(array((object) array('id' => 2, 'currency' => 'CAD')));
        $conversion->method('investingOnlyCurrencies')->willReturn(array((object) array('id' => 8, 'currency' => 'EUR')));
        $conversion->method('lookupOne')->willReturnCallback(function () use (&$deadlines) {
            $deadlines[] = HttpClient::getDeadline();
            usleep(20000);
            return '1.1';
        });
        $conversion->updateRates('USD', 5);
        $this->assertCount(2, $deadlines);
        $this->assertNotNull($deadlines[0]);
        $this->assertSame($deadlines[0], $deadlines[1]);
        $this->assertNull(HttpClient::getDeadline());
    }

    public function testACurrencyChangeDropsTheRatesItDidntWrite(): void
    {
        $pdo = $this->database();
        $pdo->exec("INSERT INTO currency_conversions (currency_id, user_id, `conversion`) VALUES (1, 5, '1'), (2, 5, '0.7'), (3, 5, '1.1'), (3, 6, '1.2')");
        $conversion = $this->conversion($pdo, '');
        $this->assertSame(1, $conversion->dropOtherRates(5, array(1, 2, 2)));
        $this->assertSame(array('1:5', '2:5', '3:6'), $pdo->query("SELECT currency_id || ':' || user_id FROM currency_conversions ORDER BY currency_id, user_id")
            ->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame(2, $conversion->dropOtherRates(5, array()));
    }

    public function testTheProfilePageAlwaysWritesTheNewCurrencysOwnRate(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/settings/profile/index.php');
        $write = strpos($source, '$conversion->writeRates($_SESSION[\'s_user_id\'], array((int) $new_currency_id => 1));');
        $this->assertNotFalse($write);
        $this->assertStringNotContainsString('!$conversion->checkForConvRate(', $source);
        $this->assertGreaterThan($write, strpos($source, '$conversion->dropOtherRates($_SESSION[\'s_user_id\'], $kept_rate_ids);'));
    }

    // The ledger's currencies, paid and booked, join the investing currencies only while Profit and Loss is there
    public function testTheLedgersCurrenciesJoinWithTheirPart(): void
    {
        \DomainMOD\DomainInvesting::resetAvailable();
        $pdo = new \DomainMOD\Tests\Support\RecordingPdo();
        $conversion = \DomainMOD\Tests\Support\Instance::withoutConstructor(Conversion::class, array('deeb' => (object) array('cnxx' => $pdo)));
        $property = new \ReflectionProperty(\DomainMOD\DomainInvesting::class, 'available');
        $set = function (array $parts) use ($property, $pdo) {
            $available = array();
            foreach ($parts as $part) $available[spl_object_id($pdo) . ':' . $part] = true;
            foreach (array(\DomainMOD\DomainInvesting::FOR_SALE, \DomainMOD\DomainInvesting::OFFERS, \DomainMOD\DomainInvesting::LEDGER) as $part) {
                $available += array(spl_object_id($pdo) . ':' . $part => false);
            }
            $property->setValue(null, $available);
        };
        $set(array(\DomainMOD\DomainInvesting::FOR_SALE));
        $this->assertStringNotContainsString('domain_transactions', $conversion->investingCurrencies());
        $set(array(\DomainMOD\DomainInvesting::FOR_SALE, \DomainMOD\DomainInvesting::LEDGER));
        $sql = $conversion->investingCurrencies();
        $this->assertStringContainsString("SELECT currency_id\n               FROM domain_transactions\n               WHERE currency_id <> 0", $sql);
        $this->assertStringContainsString("SELECT booked_currency_id\n               FROM domain_transactions\n               WHERE booked_currency_id <> 0", $sql);
        \DomainMOD\DomainInvesting::resetAvailable();
    }

    // An administrator's change to a user's default currency drops that user's rates into the old one, as the Profile
    // page does, keeping only the new currency's own rate, and looks up none
    public function testEditUserDropsTheRatesIntoTheOldCurrency(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/admin/users/edit.php');
        $read = strpos($source, "SELECT default_currency\n            FROM user_settings\n            WHERE user_id = :user_id\n            FOR UPDATE");
        $update = strpos($source, 'UPDATE user_settings', (int) $read);
        $this->assertNotFalse($read);
        $this->assertGreaterThan($read, $update);
        $drop = strpos($source, "if (\$old_currency !== '' && \$old_currency !== (string) \$new_currency) {", $update);
        $this->assertNotFalse($drop);
        $branch = substr($source, $drop, strpos($source, "\n        }\n", $drop) - $drop);
        $this->assertStringContainsString('$user_conversion->writeRates($uid, array((int) $new_currency_id => 1));', $branch);
        $this->assertStringContainsString('$user_conversion->dropOtherRates($uid, $kept_rate_ids);', $branch);
        $this->assertStringNotContainsString('getConvRate', $branch);
        $this->assertStringNotContainsString('ensureRates', $branch);
    }

} //@formatter:on
