<?php
/**
 * /tests/Unit/ConversionDeadlineTest.php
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

use DomainMOD\Conversion;
use DomainMOD\CurrencyRate;
use DomainMOD\Database;
use DomainMOD\Hosting;
use DomainMOD\HttpClient;
use DomainMOD\Log;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Time;
use PHPUnit\Framework\TestCase;

/*
 * Conversion's lookups run under a 20-second overall HttpClient deadline (keeping a sooner one the caller set, and
 * putting the caller's back afterwards) unless the caller turns it off, as Maintenance -> Update Conversion Rates, the
 * Task Scheduler's Run Now, and cron.php do. A lookup the deadline stopped before it was sent gets no wait mark in
 * ensureRates(), so it's tried on the next page load. lookupRates(), lockedActiveCurrencyIds(), and writeRates() are
 * for Settings -> User Profile, which looks the rates up with no lock held and saves them later.
 */
class ConversionDeadlineTest extends TestCase
{
    // The user's settings row, read before rates are saved (see Conversion::writeInCurrency()): USD, as the tests look up
    const SETTINGS = 'FROM user_settings';
    const USD = array(array(array('default_currency' => 'USD')));

    protected $temp;

    protected function setUp(): void
    {
        HttpClient::clearDeadline();
        Hosting::forgetAvailability();
        if (!defined('DB_NAME')) define('DB_NAME', 'domainmod_test');
        $this->temp = sys_get_temp_dir() . '/domainmod-conversion-' . bin2hex(random_bytes(4));
        mkdir($this->temp);
    }

    protected function tearDown(): void
    {
        HttpClient::clearDeadline();
        Hosting::forgetAvailability();
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, null);
        foreach (glob($this->temp . '/*') as $file) unlink($file);
        rmdir($this->temp);
    }

    // A Conversion whose fee currencies are USD, CAD, and EUR, and whose lookups run $lookup (given the currency)
    private function conversion(callable $lookup, array $more = array())
    {
        $conversion = $this->getMockBuilder(Conversion::class)->disableOriginalConstructor()
            ->onlyMethods(array_merge(array('getActiveCurrencies', 'getConvRate', 'updateConversionRate'), $more))->getMock();
        $conversion->method('getActiveCurrencies')->willReturn(array(
            (object) array('id' => 1, 'currency' => 'USD'),
            (object) array('id' => 2, 'currency' => 'CAD'),
            (object) array('id' => 3, 'currency' => 'EUR'),
        ));
        $conversion->method('getConvRate')->willReturnCallback($lookup);
        $conversion->deeb = (object) array('cnxx' => new RecordingPdo(array(self::SETTINGS => self::USD, 'FROM currency_conversions' => array(array(array('id' => 9))))));
        $conversion->log = $this->createMock(Log::class);
        $conversion->time = $this->createMock(Time::class);
        return $conversion;
    }

    public function testLookupsRunUnderTheTwentySecondDeadline()
    {
        $seen = array();
        $conversion = $this->conversion(function () use (&$seen) {
            $seen[] = HttpClient::getDeadline();
            return 1.5;
        });
        $start = microtime(true);
        $conversion->updateRates('USD', 5);

        $this->assertCount(2, $seen);
        foreach ($seen as $deadline) {
            $this->assertGreaterThanOrEqual($start + 20, $deadline);
            $this->assertLessThanOrEqual(microtime(true) + 20, $deadline);
        }
        $this->assertNull(HttpClient::getDeadline());
    }

    public function testACallersSoonerDeadlineIsKeptAndPutBack()
    {
        $caller = microtime(true) + 5;
        HttpClient::setDeadline($caller);
        $seen = array();
        $conversion = $this->conversion(function () use (&$seen) {
            $seen[] = HttpClient::getDeadline();
            return 1.5;
        });
        $conversion->updateRates('USD', 5);

        $this->assertSame(array($caller, $caller), $seen);
        $this->assertSame($caller, HttpClient::getDeadline());
    }

    public function testACallersLaterDeadlineIsPutBackAfterTheBudget()
    {
        $caller = microtime(true) + 300;
        HttpClient::setDeadline($caller);
        $seen = array();
        $conversion = $this->conversion(function () use (&$seen) {
            $seen[] = HttpClient::getDeadline();
            return 1.5;
        });
        $conversion->lookupRates('USD');

        $this->assertLessThan($caller - 200, $seen[0]);
        $this->assertSame($caller, HttpClient::getDeadline());
    }

    public function testTheDeadlineIsPutBackWhenALookupThrows()
    {
        $conversion = $this->conversion(function () {
            throw new \RuntimeException('lookup broke');
        });
        try {
            $conversion->updateRates('USD', 5);
            $this->fail('The exception should have been passed on');
        } catch (\RuntimeException $e) {
            $this->assertNull(HttpClient::getDeadline());
        }
    }

    public function testTurningTheBudgetOffSetsNoDeadline()
    {
        $seen = array();
        $conversion = $this->conversion(function () use (&$seen) {
            $seen[] = HttpClient::getDeadline();
            return 1.5;
        });
        $conversion->updateRates('USD', 5, true, false);
        $this->assertSame(array(null, null), $seen);

        $this->assertSame(array(1 => 1, 2 => 1.5, 3 => 1.5), $conversion->lookupRates('USD', false, false));
        $this->assertSame(array(null, null, null, null), $seen);
    }

    public function testTheThreeRefreshesTurnTheBudgetOff()
    {
        $root = dirname(__DIR__, 2);
        // cron.php reads the converter setting from the database, Run Now and Maintenance from the session
        $this->assertStringContainsString('$conversion->updateRates($row_conversion->default_currency, $row_conversion->user_id, true, false);',
            file_get_contents($root . '/cron.php'));
        $this->assertStringContainsString('$conversion->updateRates($row_conversion->default_currency, $row_conversion->user_id, false, false);',
            file_get_contents($root . '/admin/scheduler/run.php'));
        $this->assertStringContainsString("\$conversion->updateRates(\$_SESSION['s_default_currency'], \$_SESSION['s_user_id'], false, false)",
            file_get_contents($root . '/maintenance/update-conversions.php'));
    }

    public function testFromCronReadsTheConverterFromTheDatabaseOtherwiseTheSession()
    {
        $sources = array();
        $conversion = $this->getMockBuilder(Conversion::class)->disableOriginalConstructor()
            ->onlyMethods(array('currencyRate'))->getMock();
        $conversion->method('currencyRate')->willReturnCallback(function ($source) use (&$sources) {
            $sources[] = $source;
            return new FixedCurrencyRate($source);
        });
        $pdo = new RecordingPdo(array(self::SETTINGS => self::USD, 'SELECT `currency_converter`' => array(array(array('currency_converter' => 'fixer')))));
        $conversion->deeb = (object) array('cnxx' => $pdo);
        $conversion->log = $this->createMock(Log::class);

        $session = $_SESSION ?? null;
        $_SESSION['s_system_currency_converter'] = 'erh';
        try {
            $this->assertSame(0.75, $conversion->getConvRate('CAD', 'USD', true));
            $this->assertSame(0.75, $conversion->getConvRate('CAD', 'USD'));
        } finally {
            if ($session === null) unset($_SESSION); else $_SESSION = $session;
        }

        $this->assertSame(array('fixer', 'erh'), $sources);
        $this->assertCount(1, $pdo->statementsWith('SELECT `currency_converter`'));
    }

    public function testLookupRatesGivesEveryRateAndWritesNothing()
    {
        $conversion = $this->conversion(function ($currency) {
            return array('CAD' => '1.38', 'EUR' => 0.92)[$currency];
        });
        $conversion->expects($this->never())->method('updateConversionRate');

        $this->assertSame(array(1 => 1, 2 => '1.38', 3 => 0.92), $conversion->lookupRates('USD'));
        $this->assertFalse($conversion->out_of_time);
        $this->assertSame(array(), $conversion->deeb->cnxx->log);
    }

    public function testLookupRatesWithNoFeeCurrenciesIsACompleteEmptyBatch()
    {
        $conversion = $this->getMockBuilder(Conversion::class)->disableOriginalConstructor()
            ->onlyMethods(array('getActiveCurrencies', 'getConvRate'))->getMock();
        $conversion->method('getActiveCurrencies')->willReturn(false);
        $conversion->expects($this->never())->method('getConvRate');

        $this->assertSame(array(), $conversion->lookupRates('USD'));
    }

    public function testLookupRatesFailsWhenAnyLookupFails()
    {
        $calls = 0;
        $conversion = $this->conversion(function () use (&$calls) {
            $calls++;
            return false;
        });
        $this->assertFalse($conversion->lookupRates('USD'));
        $this->assertFalse($conversion->out_of_time);
        $this->assertSame(1, $calls); // the batch stops at the first failure
    }

    public function testLookupRatesIsOutOfTimeWhenALookupWasNotSent()
    {
        $conversion = $this->conversion(function ($currency) {
            return $currency === 'CAD' ? 1.38 : CurrencyRate::NOT_SENT;
        });
        $this->assertFalse($conversion->lookupRates('USD'));
        $this->assertTrue($conversion->out_of_time);
    }

    public function testLookupRatesIsOutOfTimeWhenALookupTimedOut()
    {
        $conversion = $this->getMockBuilder(Conversion::class)->disableOriginalConstructor()
            ->onlyMethods(array('getActiveCurrencies', 'currencyRate'))->getMock();
        $conversion->method('getActiveCurrencies')->willReturn(array((object) array('id' => 2, 'currency' => 'CAD')));
        $conversion->method('currencyRate')->willReturnCallback(function ($source) {
            $lookup = new FixedCurrencyRate($source);
            $lookup->rate = false;
            $lookup->times_out = true;
            return $lookup;
        });
        $conversion->log = $this->createMock(Log::class);

        $session = $_SESSION ?? null;
        $_SESSION['s_system_currency_converter'] = 'erh';
        try {
            $this->assertFalse($conversion->lookupRates('USD'));
        } finally {
            if ($session === null) unset($_SESSION); else $_SESSION = $session;
        }
        $this->assertTrue($conversion->out_of_time);
    }

    public function testUpdateRatesCountsANotSentLookupAsSkipped()
    {
        $conversion = $this->conversion(function ($currency) {
            return $currency === 'CAD' ? CurrencyRate::NOT_SENT : 0.92;
        });
        $conversion->expects($this->exactly(2))->method('updateConversionRate');

        $this->assertSame("Some conversion rates couldn't be fetched, so they weren't changed.<BR>", $conversion->updateRates('USD', 5));
        $this->assertSame(1, $conversion->skipped);
        $this->assertTrue($conversion->out_of_time);
    }

    public function testWriteRatesSavesEachRateWithNoLookups()
    {
        $conversion = $this->conversion(function () {
            $this->fail('writeRates() looked a rate up');
        });
        $saved = array();
        $conversion->method('updateConversionRate')->willReturnCallback(function ($rate, $is_existing, $currency_id, $user_id) use (&$saved) {
            $saved[] = array($rate, $is_existing, $currency_id, $user_id);
        });

        $conversion->writeRates(5, array(1 => 1, 2 => '1.38', 3 => 0.92));

        $this->assertSame(array(array(1, '1', 1, 5), array('1.38', '1', 2, 5), array(0.92, '1', 3, 5)), $saved);
    }

    public function testWriteRatesAddsAMissingRow()
    {
        $conversion = $this->conversion(function () {
            return 1;
        });
        $conversion->deeb = (object) array('cnxx' => new RecordingPdo(array(self::SETTINGS => self::USD)));
        $conversion->expects($this->once())->method('updateConversionRate')->with('1.38', '0', 2, 5);

        $conversion->writeRates(5, array(2 => '1.38'));
    }

    public function testLockedActiveCurrencyIdsMakesOneLockingQueryPerTable()
    {
        $pdo = new RecordingPdo(array(self::SETTINGS => self::USD,
            'SELECT db_version' => array(array(array('db_version' => Hosting::AVAILABLE_FROM))),
            'FROM `fees`' => array(array(array('currency_id' => 3), array('currency_id' => 1))),
            'FROM `ssl_fees`' => array(array(array('currency_id' => '1'), array('currency_id' => 7))),
            'FROM `hosting_fees`' => array(array(array('currency_id' => 2))),
            // Currency 7 is gone, so only the others join to currencies
            'FROM currencies' => function ($sql, $params) {
                return array_map(function ($id) { return array('id' => (string) $id); },
                    array_values(array_diff(array_values($params), array(7))));
            },
        ));
        $conversion = Instance::withoutConstructor(Conversion::class);

        $this->assertSame(array(1, 2, 3), $conversion->lockedActiveCurrencyIds($pdo));

        foreach (array('fees', 'ssl_fees', 'hosting_fees') as $table) {
            $queries = $pdo->statementsWith('FROM `' . $table . '`');
            $this->assertCount(1, $queries, $table);
            $this->assertStringContainsString('SELECT DISTINCT currency_id', $queries[0]['sql']);
            $this->assertStringContainsString('LOCK IN SHARE MODE', $queries[0]['sql']);
            $this->assertStringNotContainsString('UNION', $queries[0]['sql']);
        }
        $this->assertCount(1, $pdo->statementsWith('FROM currencies'));
    }

    public function testLockedActiveCurrencyIdsLeavesOutHostingFeesBeforeTheHostingTables()
    {
        $pdo = new RecordingPdo(array(self::SETTINGS => self::USD,
            'SELECT db_version' => array(array(array('db_version' => '4.26.0'))),
            'FROM `fees`' => array(array()),
            'FROM `ssl_fees`' => array(array()),
        ));
        $conversion = Instance::withoutConstructor(Conversion::class);

        // No fee currencies at all is an empty list, with no currencies query
        $this->assertSame(array(), $conversion->lockedActiveCurrencyIds($pdo));
        $this->assertSame(array(), $pdo->statementsWith('hosting_fees'));
        $this->assertSame(array(), $pdo->statementsWith('FROM currencies'));
    }

    // ensureRates() with one missing currency (CAD) looked up by $lookup, returning whether a wait mark was left
    private function ensure(callable $lookup, &$conversion = null)
    {
        $conversion = $this->getMockBuilder(Conversion::class)->disableOriginalConstructor()
            ->onlyMethods(array('missingRates', 'getConvRate', 'failedRateFile', 'updateConversionRate'))->getMock();
        $conversion->method('missingRates')->willReturn(array((object) array('id' => 2, 'currency' => 'CAD')));
        $conversion->method('getConvRate')->willReturnCallback($lookup);
        $file = $this->temp . '/conversion-rate-erh_cad_usd.failed';
        $conversion->method('failedRateFile')->willReturn($file);
        $conversion->deeb = (object) array('cnxx' => new RecordingPdo(array(self::SETTINGS => self::USD, 'GET_LOCK' => array(array(array('lock' => 1))))));
        $conversion->log = $this->createMock(Log::class);

        $conversion->ensureRates(5, 'USD');

        return is_file($file);
    }

    public function testEnsureRatesGivesANotSentPairNoWaitMark()
    {
        $this->assertFalse($this->ensure(function () {
            return CurrencyRate::NOT_SENT;
        }, $conversion));
        $this->assertTrue($conversion->out_of_time);

        // So the next page load tries it again at once, and saves it once it works
        $tried = 0;
        $this->assertFalse($this->ensure(function () use (&$tried) {
            $tried++;
            return 1.38;
        }));
        $this->assertSame(1, $tried);
    }

    public function testEnsureRatesGivesAFailedLookupItsWaitMark()
    {
        $this->assertTrue($this->ensure(function () {
            return false;
        }));
    }

    public function testEnsureRatesRunsUnderTheDeadline()
    {
        $seen = null;
        $this->ensure(function () use (&$seen) {
            $seen = HttpClient::remaining();
            return 1.38;
        });
        $this->assertGreaterThan(19, $seen);
        $this->assertLessThanOrEqual(20, $seen);
        $this->assertNull(HttpClient::getDeadline());
    }

    // The real lookup, through the currencyRate() seam, with the caller's deadline nearly gone: nothing is sent, and the
    // pair gets no wait mark
    public function testEnsureRatesWithTooLittleTimeLeftSendsNothingAndLeavesNoMark()
    {
        HttpClient::setDeadline(microtime(true) + 0.5);
        $conversion = $this->getMockBuilder(Conversion::class)->disableOriginalConstructor()
            ->onlyMethods(array('missingRates', 'failedRateFile', 'updateConversionRate', 'currencyRate'))->getMock();
        $conversion->method('missingRates')->willReturn(array((object) array('id' => 2, 'currency' => 'CAD')));
        $file = $this->temp . '/conversion-rate-erh_cad_usd.failed';
        $conversion->method('failedRateFile')->willReturn($file);
        $conversion->method('currencyRate')->willReturnCallback(function ($source, $api_key) {
            return new CurrencyRate($source, $api_key);
        });
        $conversion->expects($this->never())->method('updateConversionRate');
        $conversion->deeb = (object) array('cnxx' => new RecordingPdo(array(self::SETTINGS => self::USD, 'GET_LOCK' => array(array(array('lock' => 1))))));
        $conversion->log = $this->createMock(Log::class);

        $session = $_SESSION ?? null;
        $_SESSION['s_system_currency_converter'] = 'erh';
        try {
            $conversion->ensureRates(5, 'USD');
        } finally {
            if ($session === null) unset($_SESSION); else $_SESSION = $session;
        }

        $this->assertFalse(is_file($file));
        $this->assertTrue($conversion->out_of_time);
    }

} //@formatter:on

// A lookup that never sends anything: it gives $rate, and says it timed out when $times_out is set.
class FixedCurrencyRate extends CurrencyRate
{
    public $rate = 0.75;
    public $times_out = false;

    public function getConvRate($from_currency, $to_currency)
    {
        $this->timed_out = $this->times_out;
        return $this->rate;
    }
}
