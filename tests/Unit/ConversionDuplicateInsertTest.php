<?php
/**
 * /tests/Unit/ConversionDuplicateInsertTest.php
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
use DomainMOD\Log;
use DomainMOD\Time;
use PHPUnit\Framework\TestCase;

/*
 * A page load's Conversion::ensureRates() and the Task Scheduler's updateRates() can both find the same rate missing
 * and insert it. The second insert hit the user_currency unique key, and for the scheduled task that stopped the rest
 * of its run. It now updates the row the first one added.
 */
class ConversionDuplicateInsertTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
    }

    private function conversion(\PDO $pdo, array $rates = array())
    {
        $conversion = $this->getMockBuilder(Conversion::class)->disableOriginalConstructor()
            ->onlyMethods(array('getActiveCurrencies', 'getConvRate'))->getMock();
        $conversion->method('getActiveCurrencies')->willReturn(array(
            (object) array('id' => 1, 'currency' => 'USD'),
            (object) array('id' => 2, 'currency' => 'CAD'),
        ));
        $conversion->method('getConvRate')->willReturnCallback(function ($from_currency) use ($rates) {
            return $rates[$from_currency];
        });
        $conversion->deeb = (object) array('cnxx' => $pdo);
        $conversion->log = $this->createMock(Log::class);
        $conversion->time = $this->createMock(Time::class);
        $conversion->time->method('stamp')->willReturn('2026-11-26 12:00:00');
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

    private function rates(\PDO $pdo)
    {
        return $pdo->query("SELECT currency_id, `conversion` FROM currency_conversions WHERE user_id = 5 ORDER BY currency_id")
            ->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    // The other writer added the row after this one found it missing, so the insert clashes and updates it instead
    public function testAnInsertThatClashesUpdatesTheRowAddedMeanwhile()
    {
        $pdo = $this->database();
        $pdo->exec("INSERT INTO currency_conversions (currency_id, user_id, `conversion`) VALUES (2, 5, '1.30')");

        $this->conversion($pdo)->updateConversionRate(1.37, '0', 2, 5);

        $this->assertSame(array(2 => '1.37'), $this->rates($pdo));
    }

    // The scheduled update goes on to the rest of its currencies after a clash
    public function testTheScheduledUpdateFinishesAfterAClash()
    {
        $pdo = $this->database();
        $conversion = $this->conversion($pdo, array('CAD' => 1.37));
        /*
         * updateRates() finds each rate missing and logs it, and the page load's insert lands just then, before its own.
         * The clash rolls the save back and it's tried again (see Conversion::writeInCurrency()). Here the page load's
         * insert is made on the same connection, inside that save's transaction, so the rollback takes it away too, and
         * it's made only the first time.
         */
        $landed = array();
        $conversion->log->method('critical')->willReturnCallback(function ($message, $extra) use ($pdo, &$landed) {
            if (isset($landed[$extra['Currency ID']])) return;
            $landed[$extra['Currency ID']] = true;
            $pdo->exec("INSERT INTO currency_conversions (currency_id, user_id, `conversion`) VALUES (" . (int) $extra['Currency ID'] . ", 5, '0.5')");
        });

        $this->assertSame('Conversion Rates updated.<BR>', $conversion->updateRates('USD', 5));
        $this->assertSame(array(1 => '1', 2 => '1.37'), $this->rates($pdo));
    }

    // Another integrity error is passed on even when the user already has the rate
    public function testAnotherIntegrityErrorIsPassedOnEvenWithTheRowThere()
    {
        $pdo = $this->database();
        $pdo->exec("INSERT INTO currency_conversions (currency_id, user_id, `conversion`) VALUES (2, 5, '1.30')");
        $pdo->exec("CREATE TRIGGER refuse BEFORE INSERT ON currency_conversions BEGIN SELECT RAISE(ABORT, 'refused, UNIQUE policy'); END");

        try {
            $this->conversion($pdo)->updateConversionRate(1.37, '0', 2, 5);
            $this->fail('The error was swallowed');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('refused', $e->getMessage());
        }
        $this->assertSame(array(2 => '1.30'), $this->rates($pdo));
    }

    // Any other database error is passed on as before
    public function testOtherErrorsArePassedOn()
    {
        $pdo = $this->database();
        $pdo->exec("CREATE TRIGGER refuse BEFORE INSERT ON currency_conversions BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $this->expectException(\PDOException::class);
        $this->conversion($pdo)->updateConversionRate(1.37, '0', 2, 5);
    }
}
