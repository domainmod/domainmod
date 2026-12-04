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
use DomainMOD\OutboundGuard;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/*
 * Conversion rate lookups used GJClasses\Currency, which fetched with no time limit (and, through cURL, no certificate
 * checks). CurrencyRate fetches through HttpClient with a 5-second connect and 10-second total limit, reads only a 200
 * answer, and reports a lookup the overall deadline stopped before it was sent as NOT_SENT rather than as a failed one.
 * Every stored source is read as the Free Currency Rates API (the only one System Settings offers), so the older
 * sources' addresses, two of them plain http://, are never requested, and a destination OutboundGuard refuses is a
 * failed lookup. No test uses the network: the requests that really run go to sockets on 127.0.0.1.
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
        OutboundGuard::reset();
        self::setDatabase(null);
    }

    private static function setDatabase($value)
    {
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, $value);
    }

    const FCRA = 'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/cad.json';
    const FCRA_ANSWER = '{"date":"2026-11-28","cad":{"usd":0.7312,"eur":0.66}}';

    // Every source a settings row can hold: the one System Settings offers, the five older ones, and one it never knew
    public static function sources()
    {
        return array('fcra' => array('fcra'), 'era' => array('era'), 'er-a' => array('er-a'), 'fixer' => array('fixer'),
            'interzoid' => array('interzoid'), 'erh' => array('erh'), 'unknown' => array('nowhere'));
    }

    #[DataProvider('sources')]
    public function testEverySourceGetsTheFreeCurrencyRatesAddress($source)
    {
        $this->assertSame(self::FCRA, (new CurrencyRate($source, self::KEY))->address('CAD', 'USD'));
    }

    #[DataProvider('sources')]
    public function testEverySourceReadsTheFreeCurrencyRatesAnswer($source)
    {
        $this->assertSame(0.7312, CurrencyRate::readRate($source, self::FCRA_ANSWER, 'CAD', 'USD'));
        $this->assertFalse(CurrencyRate::readRate($source, '{"success":true,"info":{"rate":0.7312}}', 'CAD', 'USD'));
        $this->assertFalse(CurrencyRate::readRate($source, 'not json', 'CAD', 'USD'));
    }

    // No request allows plain HTTP: no http:// address is left, and the handle is made with HttpClient's HTTPS-only default
    public function testNoRequestAllowsPlainHttp()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/CurrencyRate.php');
        $this->assertNotFalse($source);
        $this->assertStringNotContainsString("'http://", $source);
        $this->assertMatchesRegularExpression('/HttpClient::init\(\$url, self::CONNECT_TIMEOUT, self::TIMEOUT\)/', $source);
        $this->assertDoesNotMatchRegularExpression('/allow_http/', $source);
    }

    #[DataProvider('sources')]
    public function testALookupFetchesTheAddressAndReadsA200Answer($source)
    {
        $lookup = new ScriptedCurrencyRate($source, self::KEY);
        $lookup->body = self::FCRA_ANSWER;

        $this->assertSame(0.7312, $lookup->getConvRate('CAD', 'USD'));
        $this->assertSame(array(self::FCRA), $lookup->fetched);
        // Each lookup has its own 5-second connect and 10-second total limit
        $this->assertSame(array(5, 10), $lookup->timeouts);
    }

    // With $blocked_ranges set, the fixed host is checked: a refusal is a failed lookup, never NOT_SENT, so a blocked
    // source isn't retried on every page load, even when the lookup used up the time it needs
    #[RunInSeparateProcess]
    public function testARefusedRequestIsAFailedLookupEvenWithTooLittleTimeLeft()
    {
        define('DEBUG_MODE', 1); // the refusal is logged, which reads the debug setting
        OutboundGuard::configure(null, null, array('203.0.113.0/24'));
        HttpClient::setDeadline(microtime(true) + 30);
        OutboundGuard::$test_resolve = function ($host, $type) {
            // the lookup leaves less than CurrencyRate's minimum time
            HttpClient::setDeadline(microtime(true) + 0.5);
            return $type === 'A' ? array('203.0.113.9') : false;
        };
        $lookup = new ScriptedCurrencyRate('fcra');
        $lookup->body = self::FCRA_ANSWER;

        $this->assertFalse($lookup->getConvRate('CAD', 'USD'));
        $this->assertSame(0, $lookup->transfers);
    }

    // Too little time left to look the host up is a timeout refusal, which stays NOT_SENT, as a deadline stop is
    #[RunInSeparateProcess]
    public function testATimeoutRefusalIsNotSent()
    {
        define('DEBUG_MODE', 1); // the refusal is logged, which reads the debug setting
        OutboundGuard::configure(null, null, array('203.0.113.0/24'));
        HttpClient::setDeadline(microtime(true) + 2);
        $lookup = new ScriptedCurrencyRate('fcra');
        $lookup->body = self::FCRA_ANSWER;

        $this->assertSame(CurrencyRate::NOT_SENT, $lookup->getConvRate('CAD', 'USD'));
        $this->assertSame(0, $lookup->transfers);
    }

    public static function notOk()
    {
        return array('redirect' => array(302), 'moved' => array(301), 'error' => array(500), 'not found' => array(404),
            'no status' => array(0));
    }

    #[DataProvider('notOk')]
    public function testAnAnswerThatIsNot200IsAFailedLookupEvenWhenItLooksLikeARate($status)
    {
        $lookup = new ScriptedCurrencyRate('fcra');
        $lookup->body = self::FCRA_ANSWER;
        $lookup->status = $status;

        $this->assertFalse($lookup->getConvRate('CAD', 'USD'));
    }

    public function testTheSameCurrencySendsNothing()
    {
        $lookup = new ScriptedCurrencyRate('fcra');
        $this->assertSame(1.0, $lookup->getConvRate('USD', 'USD'));
        $this->assertSame(array(), $lookup->fetched);
    }

    public function testNoLookupStartsWithLessThanOneSecondLeft()
    {
        HttpClient::setDeadline(microtime(true) + 0.5);
        $lookup = new ScriptedCurrencyRate('fcra');
        $lookup->body = self::FCRA_ANSWER;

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
        $lookup = new LateCurrencyRate('fcra');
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
        $first = new LocalCurrencyRate('fcra');
        $first->port = self::closedPort();
        $this->assertFalse($first->getConvRate('CAD', 'USD'));
        $this->assertTrue(HttpClient::lastWasSent());

        // The next exec() resets it, so a request the deadline then stops is still reported as not sent
        HttpClient::setDeadline(microtime(true) + 5);
        $second = new LateCurrencyRate('fcra');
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
        $lookup = new LocalCurrencyRate('fcra');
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

        // The failure was logged, without the address or the key, and no key is ever put in the address
        $logged = $this->pdo->statementsWith('INSERT INTO `log`');
        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString(self::KEY, serialize($this->pdo->log));
        $this->assertStringContainsString('127.0.0.1', $lookup->fetched[0]);
        $this->assertStringNotContainsString(self::KEY, $lookup->fetched[0]);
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

    protected function fetch($url)
    {
        $this->fetched[] = $url;
        return parent::fetch($url);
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
        return preg_replace('#^https://[^/]+#', 'https://127.0.0.1:' . $this->port, parent::address($from_currency, $to_currency));
    }

    protected function fetch($url)
    {
        $this->fetched[] = $url;
        return parent::fetch($url);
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
