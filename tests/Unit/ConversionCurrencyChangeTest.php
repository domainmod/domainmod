<?php
/**
 * /tests/Unit/ConversionCurrencyChangeTest.php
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
 * The rate items of the 5.01.0 small fixes. A refresh's lookups take a while and hold no lock, so one that started
 * before a default currency change on Settings -> User Profile could write a rate into the old currency after the
 * change. Rates are now saved only while the user's default currency is still the one they were looked up in
 * (Conversion::writeInCurrency()). The CSV Importer no longer seeds a currency it starts using with a rate of 1, and it
 * looks its rates up after its commit, with none of its locks held.
 */
class ConversionCurrencyChangeTest extends TestCase
{
    // A Conversion whose fee currencies are USD and CAD, and whose lookups give $rates (by currency)
    private function conversion($pdo, array $rates, array $more = array())
    {
        $conversion = $this->getMockBuilder(Conversion::class)->disableOriginalConstructor()
            ->onlyMethods(array_merge(array('getActiveCurrencies', 'getConvRate', 'investingCurrencies'), $more))->getMock();
        $conversion->method('getActiveCurrencies')->willReturn(array(
            (object) array('id' => 1, 'currency' => 'USD'),
            (object) array('id' => 2, 'currency' => 'CAD'),
        ));
        $conversion->method('investingCurrencies')->willReturn('');
        $conversion->method('getConvRate')->willReturnCallback(function ($from_currency) use ($rates) {
            return $rates[$from_currency] ?? false;
        });
        $conversion->deeb = (object) array('cnxx' => $pdo);
        $conversion->log = $this->createMock(Log::class);
        $conversion->time = $this->createMock(Time::class);
        $conversion->time->method('stamp')->willReturn('2026-12-06 12:00:00');
        return $conversion;
    }

    // A database where user 5's default currency is $currency now, with a CAD rate saved before
    private function database($currency)
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        $pdo->exec("CREATE TABLE currency_conversions (id INTEGER PRIMARY KEY, currency_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
            `conversion` TEXT NOT NULL, insert_time TEXT NOT NULL DEFAULT '', update_time TEXT NOT NULL DEFAULT '',
            CONSTRAINT user_currency UNIQUE (user_id, currency_id))");
        $pdo->exec("CREATE TABLE user_settings (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, default_currency TEXT NOT NULL)");
        $pdo->exec("INSERT INTO user_settings (user_id, default_currency) VALUES (5, " . $pdo->quote($currency) . ")");
        $pdo->exec("INSERT INTO currency_conversions (currency_id, user_id, `conversion`) VALUES (2, 5, '0.7300')");
        return $pdo;
    }

    private function rates(\PDO $pdo)
    {
        return $pdo->query("SELECT currency_id, `conversion` FROM currency_conversions WHERE user_id = 5 ORDER BY currency_id")
            ->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    public function testARefreshSavesItsRatesWhileTheCurrencyIsTheSame()
    {
        $pdo = $this->database('USD');
        $conversion = $this->conversion($pdo, array('CAD' => 0.71));
        $this->assertSame('Conversion Rates updated.<BR>', $conversion->updateRates('USD', 5, true, false));
        $this->assertSame(array(1 => '1', 2 => '0.71'), $this->rates($pdo));
        $this->assertSame(0, $conversion->skipped);
    }

    // The scheduler's refresh looked its rates up into USD, and the user switched to EUR before it saved them: nothing is
    // written, the CAD rate the change left is kept, and every rate counts as skipped, so the message is a warning
    public function testARefreshThatStartedBeforeACurrencyChangeSavesNothing()
    {
        $pdo = $this->database('EUR');
        $conversion = $this->conversion($pdo, array('CAD' => 0.71));
        $conversion->log->expects($this->once())->method('info')
            ->with('The default currency changed while conversion rates were being looked up, so they weren\'t saved',
                array('User ID' => 5, 'Looked Up In' => 'USD', 'Default Currency Now' => 'EUR'));

        $this->assertSame("Some conversion rates couldn't be fetched, so they weren't changed.<BR>", $conversion->updateRates('USD', 5, true, false));
        $this->assertSame(array(2 => '0.7300'), $this->rates($pdo));
        $this->assertSame(2, $conversion->skipped);
        $this->assertFalse($pdo->inTransaction());
    }

    // A page load's missing rates are saved the same way
    public function testMissingRatesAreOnlyAddedInTheCurrencyTheyWereLookedUpIn()
    {
        foreach (array('USD' => array(1 => '1', 2 => '0.7300', 3 => '1.08'), 'EUR' => array(2 => '0.7300')) as $now => $expected) {
            $pdo = $this->database($now);
            $conversion = $this->conversion($pdo, array('GBP' => 1.08), array('missingRates', 'failedRateFile'));
            $conversion->method('missingRates')->willReturn(array((object) array('id' => 1, 'currency' => 'USD'),
                (object) array('id' => 3, 'currency' => 'GBP')));
            $conversion->method('failedRateFile')->willReturn(sys_get_temp_dir() . '/domainmod-no-such-' . bin2hex(random_bytes(4)));
            $this->callAddMissingRates($conversion, 5, 'USD');
            $this->assertSame($expected, $this->rates($pdo), $now);
        }
    }

    // The rates are saved in currency id order, whatever order they were looked up in, so a page load's batch and a
    // scheduled refresh's batch lock the same rows in the same order rather than deadlocking
    public function testRatesAreSavedInCurrencyIdOrder()
    {
        $pdo = $this->database('USD');
        $pdo->exec("DELETE FROM currency_conversions");
        $conversion = $this->conversion($pdo, array('GBP' => 1.08, 'CAD' => 0.71), array('missingRates', 'failedRateFile'));
        $conversion->method('missingRates')->willReturn(array((object) array('id' => 3, 'currency' => 'GBP'),
            (object) array('id' => 2, 'currency' => 'CAD'), (object) array('id' => 1, 'currency' => 'USD')));
        $conversion->method('failedRateFile')->willReturn(sys_get_temp_dir() . '/domainmod-no-such-' . bin2hex(random_bytes(4)));
        $this->callAddMissingRates($conversion, 5, 'USD');
        $this->assertSame(array(1, 2, 3), $pdo->query("SELECT currency_id FROM currency_conversions ORDER BY id")
            ->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function callAddMissingRates(Conversion $conversion, $user_id, $default_currency)
    {
        (new \ReflectionMethod(Conversion::class, 'addMissingRates'))->invoke($conversion, $user_id, $default_currency);
    }

    // Each rate is saved in a short transaction of its own, which reads the settings row with a shared lock first, so a
    // Profile save waits for that save or it waits for the Profile save, and no transaction holds one rate row while
    // waiting for another
    public function testEachRateIsSavedInItsOwnTransactionUnderTheSettingsLock()
    {
        $pdo = new RecordingPdo(array('FROM user_settings' => array(array(array('default_currency' => 'USD'))),
            'SELECT id' => array(array(array('id' => 9)))));
        $this->conversion($pdo, array('CAD' => 0.71))->updateRates('USD', 5, true, false);

        $sql = array_map(function ($entry) { return trim(preg_replace('/\s+/', ' ', $entry['sql'])); }, $pdo->log);
        $writes = array_values(array_filter($sql, function ($line) {
            return in_array($line, array('START TRANSACTION', 'COMMIT', 'ROLLBACK'), true) || strpos($line, 'user_settings') !== false
                || strpos($line, 'UPDATE currency_conversions') === 0;
        }));
        $settings = 'SELECT default_currency FROM user_settings WHERE user_id = :user_id ORDER BY id LIMIT 1 LOCK IN SHARE MODE';
        $one = array('START TRANSACTION', $settings, 'UPDATE currency_conversions SET `conversion` = :conversion_rate, update_time = :update_time WHERE currency_id = :currency_id AND user_id = :user_id', 'COMMIT');
        $this->assertSame(array_merge($one, $one), $writes);
    }

    /*
     * Another session added the missing CAD rate after it was found missing: the insert clashes, and rather than update
     * the row while holding the lock the clash gave it (where two clashing saves would deadlock), the save rolls back
     * and saves CAD again, as an update, in a new transaction that checks the currency again
     */
    public function testAClashingInsertIsRolledBackAndSavedAgainAsAnUpdate()
    {
        $clash = new \PDOException('Duplicate entry', 23000);
        $clash->errorInfo = array('23000', 1062, "Duplicate entry '5-2' for key 'user_currency'");
        $inserts = 0;
        $pdo = new RecordingPdo(array(
            'FROM user_settings' => array(array(array('default_currency' => 'USD'))),
            'SELECT COUNT(*)' => array(array(array('COUNT(*)' => 0)), array(array('COUNT(*)' => 1))),
            'INSERT INTO currency_conversions' => function () use ($clash, &$inserts) {
                $inserts++;
                throw $clash;
            },
        ));
        $conversion = $this->conversion($pdo, array('CAD' => 0.71), array('missingRates', 'failedRateFile'));
        $conversion->method('missingRates')->willReturn(array((object) array('id' => 2, 'currency' => 'CAD')));
        $conversion->method('failedRateFile')->willReturn(sys_get_temp_dir() . '/domainmod-no-such-' . bin2hex(random_bytes(4)));
        $this->callAddMissingRates($conversion, 5, 'USD');

        $sql = array_map(function ($entry) { return trim(preg_replace('/\s+/', ' ', $entry['sql'])); }, $pdo->log);
        $flow = array_values(array_filter(array_map(function ($line) {
            foreach (array('START TRANSACTION', 'COMMIT', 'ROLLBACK', 'user_settings', 'INSERT INTO', 'UPDATE currency_conversions') as $kind) {
                if (strpos($line, $kind) !== false) return $kind;
            }
            return null;
        }, $sql)));
        $this->assertSame(array('START TRANSACTION', 'user_settings', 'INSERT INTO', 'ROLLBACK',
            'START TRANSACTION', 'user_settings', 'UPDATE currency_conversions', 'COMMIT'), $flow);
        $this->assertSame(1, $inserts);
        // The clash's own fallback (a locking read for the row, then an update in the same transaction) isn't used
        foreach ($pdo->statementsWith('SELECT COUNT(*)') as $read) {
            $this->assertStringNotContainsString('LOCK IN SHARE MODE', $read['sql']);
        }
    }

    // A save chosen as a deadlock's victim, whose transaction the server has already rolled back, is tried again once in
    // a new transaction that checks the currency again
    public function testADeadlockVictimIsSavedAgainInANewTransaction()
    {
        $deadlock = new \PDOException('Deadlock found when trying to get lock', 40001);
        $deadlock->errorInfo = array('40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction');
        $pdo = new class(array('FROM user_settings' => array(array(array('default_currency' => 'USD'))),
            'SELECT id' => array(array(array('id' => 9))))) extends RecordingPdo {
            public $deadlock;
            public function answer($sql, array $params)
            {
                if ($this->deadlock && strpos($sql, 'UPDATE currency_conversions') !== false) {
                    $this->log[] = array('sql' => $sql, 'params' => $params);
                    $this->in_transaction = false; // the server rolled the transaction back
                    $deadlock = $this->deadlock;
                    $this->deadlock = null;
                    throw $deadlock;
                }
                return parent::answer($sql, $params);
            }
        };
        $pdo->deadlock = $deadlock;
        $conversion = $this->conversion($pdo, array('CAD' => 0.71));
        $this->assertSame('Conversion Rates updated.<BR>', $conversion->updateRates('USD', 5, true, false));

        $flow = array_values(array_filter(array_map(function ($entry) {
            foreach (array('START TRANSACTION', 'COMMIT', 'ROLLBACK', 'user_settings', 'UPDATE currency_conversions') as $kind) {
                if (strpos($entry['sql'], $kind) !== false) return $kind;
            }
            return null;
        }, $pdo->log)));
        $one = array('START TRANSACTION', 'user_settings', 'UPDATE currency_conversions', 'COMMIT');
        // No rollback is sent for the transaction the server already ended
        $this->assertSame(array_merge(array('START TRANSACTION', 'user_settings', 'UPDATE currency_conversions'), $one, $one), $flow);
        // The retry saves the same rate (USD's), then CAD's is saved
        $this->assertSame(array(array(1, '1'), array(1, '1'), array(2, '0.71')), array_map(function ($entry) {
            return array($entry['params']['currency_id'], $entry['params']['conversion_rate']);
        }, $pdo->statementsWith('UPDATE currency_conversions')));
        $this->assertSame(0, $conversion->skipped);
    }

    // A save that clashes twice isn't tried a third time
    public function testASaveThatClashesAgainIsPassedOn()
    {
        $clash = new \PDOException('Duplicate entry', 23000);
        $clash->errorInfo = array('23000', 1062, "Duplicate entry '5-2' for key 'user_currency'");
        $pdo = new RecordingPdo(array('FROM user_settings' => array(array(array('default_currency' => 'USD'))),
            'INSERT INTO currency_conversions' => $clash));
        $conversion = $this->conversion($pdo, array('CAD' => 0.71), array('missingRates', 'failedRateFile'));
        $conversion->method('missingRates')->willReturn(array((object) array('id' => 2, 'currency' => 'CAD')));
        $conversion->method('failedRateFile')->willReturn(sys_get_temp_dir() . '/domainmod-no-such-' . bin2hex(random_bytes(4)));
        try {
            $this->callAddMissingRates($conversion, 5, 'USD');
            $this->fail('The clash was passed on');
        } catch (\PDOException $e) {
            $this->assertSame($clash, $e);
        }
        $this->assertCount(2, $pdo->statementsWith('INSERT INTO currency_conversions'));
        $this->assertCount(2, $pdo->statementsWith('ROLLBACK'));
        $this->assertFalse($pdo->inTransaction());
    }

    // A currency change between two of a refresh's saves stops it there: what was saved before the change stays (the
    // Profile save replaces it), and the rest counts as skipped
    public function testACurrencyChangePartWayStopsTheRestOfTheSaves()
    {
        $pdo = $this->database('USD');
        $conversion = $this->conversion($pdo, array('CAD' => 0.71), array('updateConversionRate'));
        $conversion->expects($this->once())->method('updateConversionRate')
            ->willReturnCallback(function () use ($pdo) {
                $pdo->exec("UPDATE user_settings SET default_currency = 'EUR' WHERE user_id = 5");
            });
        // Logged after the rollback, since the log can be written to the database, where a rollback would remove it
        $conversion->log->expects($this->once())->method('info')->willReturnCallback(function () use ($pdo) {
            $this->assertFalse($pdo->inTransaction());
        });
        $this->assertSame("Some conversion rates couldn't be fetched, so they weren't changed.<BR>", $conversion->updateRates('USD', 5, true, false));
        $this->assertSame(1, $conversion->skipped);
        $this->assertFalse($pdo->inTransaction());
    }

    // Inside a caller's transaction (a fee page's, which holds its fee rows), the currency is read without the settings
    // lock, which could deadlock with a Profile save waiting for those fee rows, and the caller's transaction is left
    // to the caller
    public function testInsideACallersTransactionTheCurrencyIsReadWithoutALock()
    {
        $pdo = new RecordingPdo(array('FROM user_settings' => array(array(array('default_currency' => 'USD'))),
            'SELECT id' => array(array(array('id' => 9)))));
        $pdo->beginTransaction();
        $this->conversion($pdo, array('CAD' => 0.71))->updateRates('USD', 5, true, false);
        $settings = $pdo->statementsWith('user_settings');
        $this->assertCount(1, $settings);
        $this->assertStringNotContainsString('LOCK IN SHARE MODE', $settings[0]['sql']);
        $this->assertCount(2, $pdo->statementsWith('UPDATE currency_conversions'));
        $this->assertCount(1, $pdo->statementsWith('START TRANSACTION'));
        $this->assertSame(array(), $pdo->statementsWith('COMMIT'));
        $this->assertSame(array(), $pdo->statementsWith('ROLLBACK'));
    }

    // A fee page drawn before the user switched to EUR in another browser saves no USD rates, and leaves its own
    // transaction open for its own commit
    public function testInsideACallersTransactionAChangedCurrencySavesNothing()
    {
        $pdo = $this->database('EUR');
        $pdo->beginTransaction();
        $conversion = $this->conversion($pdo, array('CAD' => 0.71));
        $conversion->log->expects($this->once())->method('info');
        $conversion->updateRates('USD', 5, true, false);
        $this->assertTrue($pdo->inTransaction());
        $pdo->commit();
        $this->assertSame(array(2 => '0.7300'), $this->rates($pdo));
    }

    // A clashing insert looks for the other session's row with a locking read, so inside a transaction it isn't hidden
    // by the snapshot
    public function testAClashingInsertLooksForTheRowWithALockingRead()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Conversion.php');
        $this->assertStringContainsString('if ($this->own_save || !self::isDuplicateKey($e) || !$this->rateExists($currency_id, $user_id, true)) throw $e;', $source);
        $pdo = new RecordingPdo(array('FROM currency_conversions' => array(array(array('COUNT(*)' => 1)))));
        $conversion = $this->conversion($pdo, array());
        $method = new \ReflectionMethod(Conversion::class, 'rateExists');
        $method->invoke($conversion, 2, 5, true);
        $method->invoke($conversion, 2, 5);
        $reads = $pdo->statementsWith('FROM currency_conversions');
        $this->assertStringContainsString('LOCK IN SHARE MODE', $reads[0]['sql']);
        $this->assertStringNotContainsString('LOCK IN SHARE MODE', $reads[1]['sql']);
    }

    // The CSV Importer adds no placeholder rate for a currency it starts using: it has none until one is fetched (the
    // cost reports count it as having no rate), never a rate of 1
    public function testTheCsvImporterSeedsNoPlaceholderRate()
    {
        $root = dirname(__DIR__, 2);
        $add = file_get_contents($root . '/classes/DomainMOD/DomainAdd.php');
        $this->assertStringNotContainsString('createCurrencyConversion', $add);
        $this->assertStringNotContainsString('checkForConvRate', $add);
        $assets = file_get_contents($root . '/classes/DomainMOD/Assets.php');
        $this->assertStringNotContainsString('INSERT INTO currency_conversions', $assets);
        $this->assertStringNotContainsString('function checkForConvRate(', file_get_contents($root . '/classes/DomainMOD/Conversion.php'));
    }

    // The CSV Importer's rate lookups run after its commit and once the hostname lock is released, never in between
    public function testTheCsvImporterLooksItsRatesUpAfterItsCommit()
    {
        $csv = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Csv.php');
        $this->assertSame(1, substr_count($csv, '$this->conversion->updateRates($user_currency, $user_id);'));
        $rates = strpos($csv, '$this->conversion->updateRates($user_currency, $user_id);');
        $commit = strpos($csv, 'if ($this->deeb->cnxx->InTransaction()) $this->deeb->cnxx->commit();');
        $unlock = strpos($csv, 'if ($subdomains_on) Subdomains::unlockHostnames($this->deeb->cnxx);', $commit);
        $this->assertNotFalse($commit);
        $this->assertNotFalse($unlock);
        $this->assertGreaterThan($unlock, $rates);
        $this->assertLessThan(strpos($csv, 'return true;', $rates), $rates);
        // The action, and with it the fee lock it holds, goes before the lookups
        $release = strpos($csv, 'unset($history_op);', $unlock);
        $this->assertNotFalse($release);
        $this->assertLessThan($rates, $release);
    }

    // The import is saved before the lookups, so a refresh that fails is logged rather than reported as a failed import,
    // and a log that can't be written (it goes to the database, which may be what failed) doesn't fail it either
    public function testAFailedRateRefreshAfterTheImportIsLogged()
    {
        $csv = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Csv.php');
        $this->assertStringContainsString("        try {
            \$this->conversion->updateRates(\$user_currency, \$user_id);
        } catch (\\Throwable \$e) {
            try {
                \$this->log->error('Unable to update the conversion rates after a CSV import', array('Error' => \$e->getMessage()));
            } catch (\\Throwable \$log_error) {
                // The log is written to the database, which may be what failed
            }
        }

        return true;", $csv);
    }

} //@formatter:on
