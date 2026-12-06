<?php
/**
 * /classes/DomainMOD/Currency.php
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

class Currency
{
    public $deeb;
    public $log;

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->log = new Log('class.currency');
    }

    // $rtl, when given, says whether to isolate the amount for a right-to-left language (see formatIn()), as the
    // calendar feed does for its owner's language. With null, the request's own language decides.
    public function format($amount, $symbol, $order, $space, $rtl = null)
    {
        return $this->formatIn($amount, $symbol, $order, $space, null, $rtl);
    }

    // format() for a language other than the request's ($language_code, such as the For Sale List's Page Language), or
    // the request's own with null. $rtl, when given (true or false), decides instead of either language.
    public function formatIn($amount, $symbol, $order, $space, $language_code, $rtl = null)
    {
        $amount = $amount ?? 0.0;
        return $this->placed(number_format($amount, 2, '.', ','), $symbol, $order, $space, $language_code, $rtl);
    }

    /*
     * format() for an exact decimal string (such as a converted Highest Offer worked out by the database, which can be
     * larger than a float shows to the cent): the grouping and the two decimals are done on the digits themselves, so
     * the last cents never change. A value that isn't a plain decimal number is shown as 0.00.
     */
    public function formatDecimal($amount, $symbol, $order, $space, $language_code = null, $rtl = null)
    {
        $amount = trim((string) $amount);
        if (!preg_match('/^(-?)([0-9]*)(?:\.([0-9]*))?$/', $amount, $parts) || ($parts[2] === '' && ($parts[3] ?? '') === '')) {
            $parts = array('', '', '0', '00');
        }
        $whole = ltrim($parts[2], '0');
        if ($whole === '') $whole = '0';
        $cents = substr(str_pad($parts[3] ?? '', 2, '0'), 0, 2);
        $grouped = strrev(implode(',', str_split(strrev($whole), 3)));
        $sign = $parts[1] === '-' && ($whole !== '0' || $cents !== '00') ? '-' : '';
        return $this->placed($sign . $grouped . '.' . $cents, $symbol, $order, $space, $language_code, $rtl);
    }

    // A formatted number with the currency's symbol on its side (with or without a space), isolated for right-to-left
    // languages (see formatIn())
    protected function placed($number, $symbol, $order, $space, $language_code, $rtl)
    {
        if ($order == "1" && $space == "1") {
            $formatted_output = $number . " " . $symbol;
        } elseif ($order == "1" && $space == "0") {
            $formatted_output = $number . $symbol;
        } elseif ($order == "0" && $space == "1") {
            $formatted_output = $symbol . " " . $number;
        } else {
            $formatted_output = $symbol . $number;
        }

        // In right-to-left languages the amount is isolated as left-to-right text (Unicode's U+2066 and U+2069 around
        // it), so a page keeps its characters in order: the currency symbol, even one written in Arabic script, and a
        // minus sign stay on their configured side in table cells and sentences. Export::writeRow() takes the marks out
        // again, so exported files are as before.
        if ($rtl ?? (new Layout())->isRtl($language_code)) {
            $formatted_output = "\u{2066}" . $formatted_output . "\u{2069}";
        }

        return $formatted_output;
    }

    public function getCurrencyId($currency)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT id
            FROM currencies
            WHERE currency = :currency");
        $stmt->bindValue('currency', $currency, \PDO::PARAM_STR);
        $stmt->execute();
        $result = $stmt->fetchColumn();

        if (!$result) {

            $log_message = 'Unable to retrieve Currency ID';
            $log_extra = array('Currency' => $currency);
            $this->log->critical($log_message, $log_extra);
            return $log_message;

        } else {

            return $result;

        }

    }

    public function getCurrencyInfo($currency)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT `name`, symbol, symbol_order, symbol_space
            FROM currencies
            WHERE currency = :currency");
        $stmt->bindValue('currency', $currency, \PDO::PARAM_STR);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        return array($result->name, $result->symbol, $result->symbol_order, $result->symbol_space);
    }

} //@formatter:on
