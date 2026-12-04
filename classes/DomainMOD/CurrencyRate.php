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
 * One conversion rate lookup from the Free Currency Rates API (fcra), the only converter System Settings offers. Any
 * other stored source (one of the five older ones, from a restore or an edit) is treated as fcra, since those never gave
 * a rate without an API key, which DomainMOD doesn't pass, so their addresses (two of them plain http://) are never
 * requested. It fetches through HttpClient, so the lookup has a 5-second connect timeout and a 10-second total,
 * verified certificates, HTTPS only, and no redirects, and goes through OutboundGuard as a fixed host. It also keeps to
 * any overall HttpClient deadline the caller has set (Conversion sets one). An answer is read only when its HTTP status
 * is 200.
 *
 * getConvRate() gives a rate, false for a failed lookup (a refused destination among them), or NOT_SENT when the
 * overall deadline stopped the request before it left, so the caller can try that pair again on the next page load
 * rather than marking it as failed.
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

        $body = $this->fetch($this->address($from_currency, $to_currency));
        if ($body === false || $body === self::NOT_SENT) return $body;

        return self::readRate($this->source, $body, $from_currency, $to_currency);
    }

    // The request address: the Free Currency Rates API's, whatever the stored source (see the class comment)
    public function address($from_currency, $to_currency)
    {
        return 'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/' . strtolower($from_currency) . '.json';
    }

    // The rate in the Free Currency Rates API's answer, whatever the stored source, or false when the answer doesn't have
    // one. Whether it's a usable rate is left to Conversion::validRate(), as before.
    public static function readRate($source, $body, $from_currency, $to_currency)
    {
        $json = json_decode((string) $body, true);
        $rate = $json[strtolower($from_currency)][strtolower($to_currency)] ?? null;

        return is_scalar($rate) ? $rate : false;
    }

    /*
     * Fetches the address and returns the body of a 200 answer, false for a failed lookup (no answer, a timeout, a
     * redirect, an error status, or a refused destination), or NOT_SENT when nothing was sent. The last check before the
     * request leaves comes after HttpClient::init() has set the handle up, as Dynadot::send() makes it: with less than
     * MIN_SECONDS left before the overall deadline, exec() isn't called. HttpClient::exec() can still return false
     * without sending when the deadline passes between that check and the request, so lastWasSent() is read right after
     * it returns false. A refusal (read right after init(), before the time check, since the lookup can use up the time
     * and still refuse, and again after a failed transfer) is a failed lookup, so a blocked source isn't retried on every
     * page load, except a timeout refusal (too little time left to look the host up), which is NOT_SENT.
     */
    protected function fetch($url)
    {
        $handle = HttpClient::init($url, self::CONNECT_TIMEOUT, self::TIMEOUT);

        $refusal = HttpClient::refusal($handle);
        if ($refusal !== null) {
            HttpClient::logRefusal($handle, self::LABEL);
            return $refusal->reason === 'timeout' ? self::NOT_SENT : false;
        }

        $remaining = HttpClient::remaining();
        if ($remaining !== null && $remaining < self::MIN_SECONDS) return self::NOT_SENT;

        $body = $this->transfer($handle);

        if ($body === false) {

            $refusal = HttpClient::refusal($handle);
            if ($refusal !== null) return $refusal->reason === 'timeout' ? self::NOT_SENT : false;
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
