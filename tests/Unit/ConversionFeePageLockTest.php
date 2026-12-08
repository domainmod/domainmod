<?php
/**
 * /tests/Unit/ConversionFeePageLockTest.php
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
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Time;
use PHPUnit\Framework\TestCase;

/*
 * A fee page's save read the user's default currency without a lock, inside its own transaction, so an administrator who
 * changed that user's currency on Administration -> Users while the save looked its rates up left the save writing
 * rates into the old currency, after the change had dropped them (the read gave the transaction's snapshot). Each fee
 * page now takes a shared lock on the user's settings row right after its fee-change lock, before any other row
 * (Conversion::lockUserCurrency()), the same order a currency change locks them in, and the rates are saved only after a
 * locked read of the currency.
 */
class ConversionFeePageLockTest extends TestCase
{
    const PAGES = array(
        'assets/add/registrar-fee.php',
        'assets/add/ssl-provider-fee.php',
        'assets/edit/registrar-fee.php',
        'assets/edit/ssl-provider-fee.php',
        'assets/zero-out-domain-fees.php',
        'assets/zero-out-ssl-fees.php',
    );

    private function conversion($pdo)
    {
        $conversion = $this->getMockBuilder(Conversion::class)->disableOriginalConstructor()
            ->onlyMethods(array('getActiveCurrencies', 'getConvRate', 'investingCurrencies'))->getMock();
        $conversion->method('getActiveCurrencies')->willReturn(array(
            (object) array('id' => 1, 'currency' => 'USD'),
            (object) array('id' => 2, 'currency' => 'CAD'),
        ));
        $conversion->method('investingCurrencies')->willReturn('');
        $conversion->method('getConvRate')->willReturn(0.71);
        $conversion->deeb = (object) array('cnxx' => $pdo);
        $conversion->log = $this->createMock(Log::class);
        $conversion->time = $this->createMock(Time::class);
        $conversion->time->method('stamp')->willReturn('2026-12-08 12:00:00');
        return $conversion;
    }

    private static function flat($sql)
    {
        return trim(preg_replace('/\s+/', ' ', $sql));
    }

    // The fee page's own lock: one locked read of the user's settings row, nothing else
    public function testLockUserCurrencyTakesASharedLockOnTheSettingsRow()
    {
        $pdo = new RecordingPdo(array('FROM user_settings' => array(array(array('default_currency' => 'USD')))));
        $pdo->beginTransaction();
        $this->conversion($pdo)->lockUserCurrency(5);
        $this->assertSame(array('START TRANSACTION',
            'SELECT default_currency FROM user_settings WHERE user_id = :user_id ORDER BY id LIMIT 1 LOCK IN SHARE MODE'),
            array_map(function ($entry) { return self::flat($entry['sql']); }, $pdo->log));
        $this->assertSame(5, $pdo->log[1]['params']['user_id']);
    }

    // Inside the fee page's transaction, the currency is read with a lock, which gives the row as it's saved now
    public function testRatesInAFeePagesTransactionAreSavedAfterALockedRead()
    {
        $pdo = new RecordingPdo(array('FROM user_settings' => array(array(array('default_currency' => 'USD'))),
            'SELECT id' => array(array(array('id' => 9)))));
        $pdo->beginTransaction();
        $this->assertSame('Conversion Rates updated.<BR>', $this->conversion($pdo)->updateRates('USD', 5));
        $reads = $pdo->statementsWith('FROM user_settings');
        $this->assertCount(1, $reads);
        $this->assertStringEndsWith('LOCK IN SHARE MODE', self::flat($reads[0]['sql']));
        $this->assertCount(2, $pdo->statementsWith('UPDATE currency_conversions'));
    }

    // A change saved before the fee page's lock is seen, and nothing is written into the old currency
    public function testAChangeSavedBeforeTheLockSavesNothing()
    {
        $pdo = new RecordingPdo(array('FROM user_settings' => array(array(array('default_currency' => 'EUR')))));
        $pdo->beginTransaction();
        $conversion = $this->conversion($pdo);
        $conversion->log->expects($this->once())->method('info');
        $conversion->updateRates('USD', 5);
        $this->assertSame(array(), $pdo->statementsWith('currency_conversions'));
    }

    /*
     * Each fee page takes the settings lock right after its fee-change lock, before it locks any other row, and before
     * it saves its rates, in the same transaction
     */
    public function testEachFeePageLocksTheSettingsRowFirst()
    {
        $root = dirname(__DIR__, 2);
        foreach (self::PAGES as $page) {
            $source = file_get_contents($root . '/' . $page);
            $rates = strpos($source, '$conversion->updateRates(');
            $this->assertNotFalse($rates, $page);
            $begin = strrpos(substr($source, 0, $rates), '$pdo->beginTransaction();');
            $this->assertNotFalse($begin, $page);
            $transaction = substr($source, $begin, $rates - $begin);
            $this->assertSame(1, substr_count($transaction, '$conversion->lockUserCurrency($_SESSION[\'s_user_id\']);'), $page);
            $named = strpos($transaction, "holdNamedLock('domainmod_fee_changes_");
            $lock = strpos($transaction, '$conversion->lockUserCurrency(');
            $this->assertNotFalse($named, $page);
            $this->assertGreaterThan($named, $lock, $page);
            // Nothing between the fee-change lock and the settings lock but comments
            $between = substr($transaction, $named, $lock - $named);
            $between = preg_replace('#//[^\n]*#', '', substr($between, strpos($between, "\n")));
            $this->assertSame('', trim($between), $page);
            foreach (array('FOR UPDATE', 'LOCK IN SHARE MODE', '->captureCosts(', '::repairMissing(') as $locking) {
                $first = strpos($transaction, $locking, $named);
                if ($first !== false) $this->assertGreaterThan($lock, $first, $page . ': ' . $locking);
            }
        }
    }

    // A new install's user_settings has a key on user_id, so the lock (and the settings pages' locking reads, which find
    // the row the same way) holds only that user's row, not every row it scans. Upgrades add it in 5.01.0's update.
    public function testTheSettingsTableHasAUserKey()
    {
        $install = file_get_contents(dirname(__DIR__, 2) . '/install/go.php');
        $start = strpos($install, 'CREATE TABLE IF NOT EXISTS `user_settings`');
        $this->assertNotFalse($start);
        $table = substr($install, $start, strpos($install, ') ENGINE=', $start) - $start);
        $this->assertStringContainsString("PRIMARY KEY  (`id`),\n            KEY `user_id` (`user_id`)", $table);
    }
}
//@formatter:on
