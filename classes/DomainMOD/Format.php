<?php
/**
 * /classes/DomainMOD/Format.php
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

class Format
{
    public $sanitize;

    public function __construct()
    {
        $this->sanitize = new Sanitize();
    }

    public function stripSpacing($input)
    {
        return trim(preg_replace("/^\n+|^[\t\s]*\n+/m", "", $input));
    }

    public function replaceBreaks($input_notes)
    {
        $output_notes = trim($input_notes);
        $output_notes = str_replace("\n\n", "<BR><BR>", $output_notes);
        return str_replace("\n", "<BR>", $output_notes);
    }

    public function cleanAndSplitDomains($raw_domain_list)
    {
        $clean_domain_list = $this->stripSpacing($raw_domain_list);
        $domain_list = explode("\r\n", $clean_domain_list);
        $new_domain_list = array();
        foreach ($domain_list as $value) {
            // the stored form (münchen.de for xn--mnchen-3ya.de), before duplicates are removed; a line that isn't
            // a valid domain is kept as typed, so the page's invalid-domain check still reports it
            $new_domain_list[] = $this->sanitize->text(Domain::normalizeOrKeep($this->stripSpacing($value)));
        }
        return array_unique($new_domain_list);
    }

    public function formatForMysql($domain_list)
    {
        $new_domain_list = array();
        foreach ($domain_list as $value) {
            $new_domain_list[] = $value;
        }
        $list_formatted = implode("\r\n", $new_domain_list);
        $list_formatted = "'" . $list_formatted;
        $list_formatted = $list_formatted . "'";
        $list_formatted = preg_replace("/\r\n/", "','", $list_formatted);
        $list_formatted = str_replace(" ", "", $list_formatted);
        return trim($list_formatted);
    }

    public function obfusc($input)
    {
        return str_repeat("*", strlen($input));
    }

    /*
     * Multibyte-safe versions of strtoupper() and strtolower() for translated text. As of PHP 8.2, strtoupper() and
     * strtolower() only convert ASCII characters, which mangles non-ASCII translations (eg. Polish "Ostrzeżenie" would
     * become "OSTRZEżENIE"). The mbstring extension isn't a requirement, so fall back to the standard functions if it's
     * not available.
     */
    public static function toUpper($input)
    {
        if (function_exists('mb_strtoupper')) {
            return mb_strtoupper($input, 'UTF-8');
        }
        return strtoupper($input);
    }

    public static function toLower($input)
    {
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($input, 'UTF-8');
        }
        return strtolower($input);
    }

    /*
     * A share as a percentage with one decimal place, such as "23.4%", for the reports' "% of Total" and "% Saved"
     * columns, their exports, and their charts, which show this same text, so they always agree. The share is
     * $part / $whole * 100, and its tenths are floor(share * 10 + 0.5), never PHP's round() or JavaScript's toFixed(),
     * which round ties differently. js/charts.js's percent() uses exactly the same steps for a stacked chart's segment's
     * share of its bar, so those are written and rounded the same way. A share above 0 whose tenths come to 0
     * is "<0.1%", an exact zero is "0%", and 1,000 tenths is "100%". Every other share keeps its decimal, such as
     * "23.0%". It's "-" when there's no share to give: a whole that isn't above zero, or a negative part. The number is
     * written en-US style, like every other amount, inside the translated format, so a translator can move the sign.
     * $format is that format, which only the tests pass (such as a sign-first one).
     */
    public static function percent($part, $whole, $format = null)
    {
        $share = self::share($part, $whole);
        if ($share === null) return '-';

        // TRANSLATORS: A percentage. %s is the number, such as "23.4", and %% is the percent sign, so a translation can
        // add a space ("23.4 %") or put the sign first ("%23.4").
        if ($format === null) $format = _('%s%%');
        if ($share == 0) return sprintf($format, '0');
        $tenths = (int) floor($share * 10 + 0.5);
        if ($tenths === 0) return '<' . sprintf($format, '0.1');
        if ($tenths === 1000) return sprintf($format, '100');
        return sprintf($format, intdiv($tenths, 10) . '.' . ($tenths % 10));
    }

    // A percentage's sort value: the unrounded share, or '' when percent() gives "-", for a cell's data-order
    public static function percentOrder($part, $whole)
    {
        $share = self::share($part, $whole);
        return $share === null ? '' : $share;
    }

    /*
     * Whether a report's figures can be shown as shares of $whole: only when the whole is above zero and none of the
     * figures that get a share ($parts) is negative, since a credit would make the others' shares add up to more than
     * 100%
     */
    public static function sharesShown($whole, $parts)
    {
        if (!((float) $whole > 0)) return false;
        foreach ($parts as $part) {
            if ((float) $part < 0) return false;
        }
        return true;
    }

    // The unrounded share, in percent, or null when there's none
    protected static function share($part, $whole)
    {
        $part = (float) $part;
        $whole = (float) $whole;
        if (!($whole > 0) || $part < 0) return null;
        return $part / $whole * 100;
    }
} //@formatter:on
