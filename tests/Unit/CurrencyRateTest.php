<?php
/**
 * /tests/Unit/CurrencyRateTest.php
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
use DomainMOD\HttpClient;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/*
 * Conversion rate lookups used GJClasses\Currency, which fetched with no time limit (and, through cURL, no certificate
 * checks). CurrencyRate builds the same address and reads the same answer for each of its six sources, but fetches
 * through HttpClient with a 5-second connect and 10-second total limit, reads only a 200 answer, and reports a lookup
 * the overall deadline stopped before it was sent as NOT_SENT rather than as a failed one. No test uses the network:
 * the requests that really run go to sockets on 127.0.0.1.
 */
class CurrencyRateTest extends TestCase
{
    const KEY = 'example-converter-key-789';

    protected $pdo;

    protected function setUp(): void
    {
        HttpClient::clearDeadline();
        // HttpClient logs a failed request, so the log goes to a stand-in database whose statements the tests can read.
        $this->pdo = new RecordingPdo();
        self::setDatabase(Instance::withoutConstructor(Database::class, array('cnxx' => $this->pdo)));
    }

    protected function tearDown(): void
    {
        HttpClient::clearDeadline();
        self::setDatabase(null);
    }

    private static function setDatabase($value)
    {
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, $value);
    }

    // Each source's address as GJClasses\Currency builds it, whether it's plain HTTP, an answer, and the rate in it
    public static function sources()
    {
        return array(
            'era' => array('era', 'http://api.exchangeratesapi.io/v1/convert?access_key=' . self::KEY . '&from=CAD&to=USD', true,
                '{"success":true,"rates":{"USD":0.7312}}', 0.7312),
            'er-a' => array('er-a', 'https://v6.exchangerate-api.com/v6/' . self::KEY . '/pair/CAD/USD', false,
                '{"result":"success","conversion_rate":0.7312}', 0.7312),
            'fcra' => array('fcra', 'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/cad.json', false,
                '{"date":"2026-11-28","cad":{"usd":0.7312,"eur":0.66}}', 0.7312),
            'fixer' => array('fixer', 'http://data.fixer.io/api/convert?access_key=' . self::KEY . '&from=CAD&to=USD', true,
                '{"success":true,"rates":{"USD":"0.7312"}}', '0.7312'),
            'interzoid' => array('interzoid', 'https://api.interzoid.com/convertcurrency?license=' . self::KEY . '&from=CAD&to=USD&amount=1', false,
                '{"Converted":0.7312,"Code":"Success"}', 0.7312),
            'erh' => array('erh', 'https://api.exchangerate.host/convert?from=CAD&to=USD', false,
                '{"success":true,"info":{"rate":0.7312}}', 0.7312),
        );
    }

    #[DataProvider('sources')]
    public function testEachSourceHasGjClassesAddress($source, $url, $allow_http)
    {
        $this->assertSame(array($url, $allow_http), (new CurrencyRate($source, self::KEY))->address('CAD', 'USD'));

        // The address is the one GJClasses\Currency builds: its fixed part is in that file as written here
        $vendor = file_get_contents(dirname(__DIR__, 2) . '/vendor/chetcuti/gjclasses/src/GJClasses/Currency.php');
        $fixed = strtok(str_replace(self::KEY, "\n", $url), "\n");
        $fixed = preg_replace('/(from=|currencies\/|pair\/)[A-Za-z]{3}.*$/', '$1', $fixed);
        $this->assertStringContainsString("'" . $fixed, $vendor);
    }

    public function testOnlyEraAndFixerArePlainHttp()
    {
        foreach (self::sources() as $source => $row) {
            list(, $url, $allow_http) = $row;
            $this->assertSame(in_array($source, array('era', 'fixer'), true), $allow_http, $source);
            $this->assertSame($allow_http ? 'http://' : 'https://', substr($url, 0, $allow_http ? 7 : 8), $source);
        }
    }

    #[DataProvider('sources')]
    public function testEachSourcesAnswerIsReadWhereGjClassesReadsIt($source, $url, $allow_http, $body, $rate)
    {
        $this->assertSame($rate, CurrencyRate::readRate($source, $body, 'CAD', 'USD'));
        $this->assertFalse(CurrencyRate::readRate($source, '{"unexpected":true}', 'CAD', 'USD'));
        $this->assertFalse(CurrencyRate::readRate($source, 'not json', 'CAD', 'USD'));
    }

    #[DataProvider('sources')]
    public function testALookupFetchesTheAddressAndReadsA200Answer($source, $url, $allow_http, $body, $rate)
    {
        $lookup = new ScriptedCurrencyRate($source, self::KEY);
        $lookup->body = $body;

        $this->assertSame($rate, $lookup->getConvRate('CAD', 'USD'));
        $this->assertSame(array(array($url, $allow_http)), $lookup->fetched);
        // Each lookup has its own 5-second connect and 10-second total limit
        $this->assertSame(array(5, 10), $lookup->timeouts);
    }

    public static function notOk()
    {
        return array('redirect' => array(302), 'moved' => array(301), 'error' => array(500), 'not found' => array(404),
            'no status' => array(0));
    }

    #[DataProvider('notOk')]
    public function testAnAnswerThatIsNot200IsAFailedLookupEvenWhenItLooksLikeARate($status)
    {
        $lookup = new ScriptedCurrencyRate('erh');
        $lookup->body = '{"success":true,"info":{"rate":0.7312}}';
        $lookup->status = $status;

        $this->assertFalse($lookup->getConvRate('CAD', 'USD'));
    }

    public function testTheSameCurrencyAndAnUnknownSourceSendNothing()
    {
        $lookup = new ScriptedCurrencyRate('erh');
        $this->assertSame(1.0, $lookup->getConvRate('USD', 'USD'));

        $unknown = new ScriptedCurrencyRate('nowhere');
        $this->assertFalse($unknown->getConvRate('CAD', 'USD'));

        $this->assertSame(array(), $lookup->fetched);
        $this->assertSame(array(), $unknown->fetched);
    }

    public function testNoLookupStartsWithLessThanOneSecondLeft()
    {
        HttpClient::setDeadline(microtime(true) + 0.5);
        $lookup = new ScriptedCurrencyRate('erh');
        $lookup->body = '{"info":{"rate":0.7312}}';

        $this->assertSame(CurrencyRate::NOT_SENT, $lookup->getConvRate('CAD', 'USD'));
        $this->assertSame(0, $lookup->transfers);
        $this->assertFalse(Conversion::validRate(CurrencyRate::NOT_SENT));
    }

    // A real request's failure is logged, which reads the debug setting (a constant, so it's set in its own process)
    #[RunInSeparateProcess]
    public function testADeadlinePassingBetweenInitAndExecIsNotSent()
    {
        define('DEBUG_MODE', 1);
        HttpClient::setDeadline(microtime(true) + 5);
        $lookup = new LateCurrencyRate('erh');
        $lookup->port = self::closedPort();

        $this->assertSame(CurrencyRate::NOT_SENT, $lookup->getConvRate('CAD', 'USD'));
        $this->assertFalse(HttpClient::lastWasSent());
    }

    // A real request's failure is logged, which reads the debug setting (a constant, so it's set in its own process)
    #[RunInSeparateProcess]
    public function testAnEarlierRequestsLastWasSentDoesNotLeak()
    {
        define('DEBUG_MODE', 1);
        // A request that really runs (to a closed port) and fails is a failed lookup, and leaves lastWasSent() true
        $first = new LocalCurrencyRate('erh');
        $first->port = self::closedPort();
        $this->assertFalse($first->getConvRate('CAD', 'USD'));
        $this->assertTrue(HttpClient::lastWasSent());

        // The next exec() resets it, so a request the deadline then stops is still reported as not sent
        HttpClient::setDeadline(microtime(true) + 5);
        $second = new LateCurrencyRate('erh');
        $second->port = self::closedPort();
        $this->assertSame(CurrencyRate::NOT_SENT, $second->getConvRate('CAD', 'USD'));
    }

    // A real request's failure is logged, which reads the debug setting (a constant, so it's set in its own process)
    #[RunInSeparateProcess]
    public function testARequestThatRunsAndTimesOutIsAFailedLookup()
    {
        define('DEBUG_MODE', 1);
        // A server that takes the connection and never answers
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, $errstr);
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);

        HttpClient::setDeadline(microtime(true) + 1.5);
        $lookup = new LocalCurrencyRate('era');
        $lookup->port = $port;
        $started = microtime(true);

        try {
            $this->assertFalse($lookup->getConvRate('CAD', 'USD'));
        } finally {
            fclose($server);
        }

        $this->assertTrue(HttpClient::lastWasSent());
        $this->assertTrue($lookup->timed_out);
        $this->assertLessThan(5, microtime(true) - $started); // stopped by the deadline, not the 10-second limit
    }

    // A real request's failure is logged, which reads the debug setting (a constant, so it's set in its own process)
    #[RunInSeparateProcess]
    public function testTheApiKeyIsNeverLogged()
    {
        define('DEBUG_MODE', 1);
        $lookup = new LocalCurrencyRate('era', self::KEY);
        $lookup->port = self::closedPort();
        $this->assertFalse($lookup->getConvRate('CAD', 'USD'));

        // The failure was logged, without the address or the key
        $logged = $this->pdo->statementsWith('INSERT INTO `log`');
        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString(self::KEY, serialize($this->pdo->log));
        $this->assertStringContainsString('127.0.0.1', $lookup->fetched[0][0]); // the key was in the address sent
        $this->assertStringContainsString(self::KEY, $lookup->fetched[0][0]);
    }

    // A port on 127.0.0.1 that nothing listens on
    private static function closedPort()
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        fclose($server);
        return $port;
    }

} //@formatter:on

// A lookup whose request never leaves: transfer() gives $body, and the answer's status is $status.
class ScriptedCurrencyRate extends CurrencyRate
{
    public $body = false;
    public $status = 200;
    public $fetched = array();
    public $transfers = 0;
    public $timeouts = null;

    protected function fetch($url, $allow_http)
    {
        $this->fetched[] = array($url, $allow_http);
        return parent::fetch($url, $allow_http);
    }

    protected function transfer($handle)
    {
        $this->transfers++;
        $this->timeouts = (new \ReflectionProperty(HttpClient::class, 'timeouts'))->getValue()[$handle];
        return $this->body;
    }

    protected function httpCode($handle)
    {
        return $this->status;
    }
}

// A lookup whose real request goes to $port on 127.0.0.1 instead of the source's host, keeping the rest of the address.
class LocalCurrencyRate extends CurrencyRate
{
    public $port;
    public $fetched = array();

    public function address($from_currency, $to_currency)
    {
        list($url) = parent::address($from_currency, $to_currency);
        $url = preg_replace('#^https?://[^/]+#', 'http://127.0.0.1:' . $this->port, $url);
        return array($url, true);
    }

    protected function fetch($url, $allow_http)
    {
        $this->fetched[] = array($url, $allow_http);
        return parent::fetch($url, $allow_http);
    }
}

// A local lookup whose overall deadline passes after CurrencyRate's own check and just before HttpClient::exec() runs.
class LateCurrencyRate extends LocalCurrencyRate
{
    protected function transfer($handle)
    {
        HttpClient::setDeadline(microtime(true) - 1);
        return parent::transfer($handle);
    }
}
