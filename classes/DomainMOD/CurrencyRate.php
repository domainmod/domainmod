<?php
/**
 * /classes/DomainMOD/CurrencyRate.php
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
namespace DomainMOD;

/*
 * One conversion rate lookup from the currency converter chosen in System Settings. It builds the same address and
 * reads the same answer as GJClasses\Currency does for each of its six sources, but fetches through HttpClient, so the
 * lookup has a 5-second connect timeout and a 10-second total, verified certificates, no redirects, and plain HTTP only
 * for the two sources whose addresses are http:// (era and fixer). It also keeps to any overall HttpClient deadline the
 * caller has set (Conversion sets one). An answer is read only when its HTTP status is 200.
 *
 * getConvRate() gives a rate, false for a failed lookup, or NOT_SENT when the overall deadline stopped the request
 * before it left, so the caller can try that pair again on the next page load rather than marking it as failed.
 */
class CurrencyRate
{
    public $api_key;
    public $source;
    public $timed_out = false; // whether the last lookup was sent and then ran out of time (cURL error 28)

    const NOT_SENT = 'not-sent'; // never a valid rate (Conversion::validRate() refuses it)
    const CONNECT_TIMEOUT = 5;
    const TIMEOUT = 10;
    const MIN_SECONDS = 1; // with less than this left before the overall deadline, nothing is sent
    const LABEL = 'Currency Converter'; // HttpClient logs this, never the address, which can carry the API key

    public function __construct($source, $api_key = '')
    {
        $this->source = $source;
        $this->api_key = $api_key;
    }

    public function getConvRate($from_currency, $to_currency)
    {
        $this->timed_out = false;

        if ($from_currency == $to_currency) return 1.0;

        $address = $this->address($from_currency, $to_currency);
        if ($address === null) return false; // a source GJClasses\Currency doesn't know never gives a rate

        list($url, $allow_http) = $address;
        $body = $this->fetch($url, $allow_http);
        if ($body === false || $body === self::NOT_SENT) return $body;

        return self::readRate($this->source, $body, $from_currency, $to_currency);
    }

    // The request address for the source, and whether it's plain HTTP, as array($url, $allow_http), or null for a
    // source GJClasses\Currency doesn't know. The addresses are exactly the ones it builds.
    public function address($from_currency, $to_currency)
    {
        switch ($this->source) {

            case 'era':
                return array('http://api.exchangeratesapi.io/v1/convert?access_key=' . $this->api_key . '&from=' . $from_currency . '&to=' . $to_currency, true);

            case 'er-a':
                return array('https://v6.exchangerate-api.com/v6/' . $this->api_key . '/pair/' . $from_currency . '/' . $to_currency, false);

            case 'fcra':
                return array('https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/' . strtolower($from_currency) . '.json', false);

            case 'fixer':
                return array('http://data.fixer.io/api/convert?access_key=' . $this->api_key . '&from=' . $from_currency . '&to=' . $to_currency, true);

            case 'interzoid':
                return array('https://api.interzoid.com/convertcurrency?license=' . $this->api_key . '&from=' . $from_currency . '&to=' . $to_currency . '&amount=1', false);

            case 'erh':
                return array('https://api.exchangerate.host/convert?from=' . $from_currency . '&to=' . $to_currency, false);

        }

        return null;
    }

    // The rate in a source's answer, read from the same place GJClasses\Currency reads it, or false when the answer
    // doesn't have one there. Whether it's a usable rate is left to Conversion::validRate(), as before.
    public static function readRate($source, $body, $from_currency, $to_currency)
    {
        $json = json_decode((string) $body, true);

        switch ($source) {

            case 'era':
            case 'fixer':
                $rate = $json['rates'][$to_currency] ?? null;
                break;

            case 'er-a':
                $rate = $json['conversion_rate'] ?? null;
                break;

            case 'fcra':
                $rate = $json[strtolower($from_currency)][strtolower($to_currency)] ?? null;
                break;

            case 'interzoid':
                $rate = $json['Converted'] ?? null;
                break;

            case 'erh':
                $rate = $json['info']['rate'] ?? null;
                break;

            default:
                $rate = null;

        }

        return is_scalar($rate) ? $rate : false;
    }

    /*
     * Fetches the address and returns the body of a 200 answer, false for a failed lookup (no answer, a timeout, a
     * redirect, or an error status), or NOT_SENT when nothing was sent. The last check before the request leaves comes
     * after HttpClient::init() has set the handle up, as Dynadot::send() makes it: with less than MIN_SECONDS left
     * before the overall deadline, exec() isn't called. HttpClient::exec() can still return false without sending when
     * the deadline passes between that check and the request, so lastWasSent() is read right after it returns false.
     */
    protected function fetch($url, $allow_http)
    {
        $handle = HttpClient::init($url, self::CONNECT_TIMEOUT, self::TIMEOUT, true, $allow_http);

        $remaining = HttpClient::remaining();
        if ($remaining !== null && $remaining < self::MIN_SECONDS) return self::NOT_SENT;

        $body = $this->transfer($handle);

        if ($body === false) {

            if (!HttpClient::lastWasSent()) return self::NOT_SENT;
            $this->timed_out = $this->errorNumber($handle) === 28;
            return false;

        }

        if ($this->httpCode($handle) !== 200) return false;

        return $body;
    }

    // The only place a lookup's request leaves
    protected function transfer($handle)
    {
        return HttpClient::exec($handle, self::LABEL);
    }

    protected function httpCode($handle)
    {
        return (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    }

    protected function errorNumber($handle)
    {
        return curl_errno($handle);
    }

} //@formatter:on
