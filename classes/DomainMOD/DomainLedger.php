<?php
/**
 * /classes/DomainMOD/DomainLedger.php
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
 * Profit and Loss (part 3 of the domain investing plan, .data/plans/PROFIT-LOSS-PLAN.local.md): a money ledger per domain
 * (domain_transactions), one row per amount paid or received, each with its own date, amount, and currency, plus the
 * booked amount in the creating user's default currency, and each domain's status_date (the day its current status was
 * set) and status_revision (raised by every status change and every ledger add, edit, or delete). This class has the
 * types, methods, and sources, the exact decimal arithmetic the figures use, the ownership periods, each domain's
 * figures and estimated renewals, the entry form's checks and writes (domains/ledger.php and every other path that
 * writes a row), the renewal amounts and offers, and the Change History value. Its schema and availability are
 * DomainInvesting's (LEDGER).
 */
class DomainLedger
{
    // The types: Purchase, Renewal, and Transfer pay for registry time, Other Cost and Sale Fee are other costs, and
    // Sale and Other Income are money received
    const TYPE_PURCHASE = 1;
    const TYPE_RENEWAL = 2;
    const TYPE_TRANSFER = 3;
    const TYPE_OTHER_COST = 4;
    const TYPE_SALE = 5;
    const TYPE_SALE_FEE = 6;
    const TYPE_OTHER_INCOME = 7;
    const INCOME_TYPES = array(self::TYPE_SALE, self::TYPE_OTHER_INCOME);

    // How a domain was acquired (every Purchase row has one, other types keep 0)
    const METHOD_HAND = 1;
    const METHOD_AFTERMARKET = 2;
    const METHOD_AUCTION = 3;
    const METHOD_BACKORDER = 4;
    const METHOD_OTHER = 5;

    // Where a row's amount came from: typed, the domain's fee (At Fee), or the CSV importer
    const SOURCE_ENTERED = 1;
    const SOURCE_AT_FEE = 2;
    const SOURCE_IMPORTED = 3;

    // The statuses (domains.active) that close a domain: Expired and Sold
    const STATUS_EXPIRED = 0;
    const STATUS_SOLD = 10;

    // The earliest date a row can have, as the other domain investing dates
    const EARLIEST_DATE = '1985-01-01';

    // The largest amount the amount columns hold (DECIMAL(12,2)), and the most registry years a row can pay for
    const MAX_AMOUNT = '9999999999.99';
    const MAX_YEARS = 10;

    // The empty date
    const NOT_SET = DomainInvesting::NOT_SET;

    // The days a renewal can drift from a whole number of years (the renewal offer, the bulk check, and the estimate)
    const DRIFT_DAYS = 15;

    // The days a hand-entered renewal counts as possibly the same payment as a new one (section 4)
    const RECENT_DAYS = 60;

    // The session keys of the one-use tokens: the entry form's (Add Entry) and the renewal offers'
    const ENTRY_TOKENS = 'ledger_entries';
    const OFFER_TOKENS = 'renewal_offers';

    // Whether the two status columns are there, by connection (see statusColumnsAvailable())
    protected static $status_available = array();

    /*
     * Whether Profit and Loss is on: both part 1 (FOR_SALE, since ledger rows read the marketplaces) and part 3 (LEDGER,
     * whose availability also needs domain_transactions to be sound). Every reader and writer of ledger rows, and every
     * request-time guard, asks this, never LEDGER alone.
     */
    public static function isAvailable($pdo = null)
    {
        return DomainInvesting::isAvailable($pdo, DomainInvesting::FOR_SALE)
            && DomainInvesting::isAvailable($pdo, DomainInvesting::LEDGER);
    }

    /*
     * Whether the status writes can set domains.status_date and status_revision: the database version and the shapes of
     * just those two columns, worked out once per request for each connection. Never the whole LEDGER part, so a missing
     * ledger table or setting can't let a status change skip its date and leave an old closing date behind.
     */
    public static function statusColumnsAvailable($pdo = null)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_object($pdo)) return false;
        $key = spl_object_id($pdo);
        if (isset(self::$status_available[$key])) return self::$status_available[$key];
        try {
            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
            $available = $version !== '' && version_compare($version, DomainInvesting::AVAILABLE_FROM, '>=')
                && DomainHealth::shapeProblems($pdo, array('domains' => DomainInvesting::COLUMN_SHAPES[DomainInvesting::LEDGER]['domains'])) === array();
        } catch (\Throwable $e) {
            $available = false;
        }
        return self::$status_available[$key] = $available;
    }

    // Forgets what statusColumnsAvailable() worked out (after an upgrade or a restore, and for tests)
    public static function resetAvailable()
    {
        self::$status_available = array();
    }

    /*
     * The message for a page or action that needs Profit and Loss while it isn't available: that its table needs repair
     * when the for-sale part is there (so the database is upgraded, since every part has the same version gate) but the
     * ledger isn't, whether domain_transactions is unsound, misshapen, or missing, and otherwise that it comes with the
     * next database update
     */
    public static function unavailableMessage($pdo = null)
    {
        if (DomainInvesting::isAvailable($pdo, DomainInvesting::FOR_SALE)) {
            return _("The Profit and Loss table needs repair, so entries can't be added or changed until it's restored or repaired.");
        }
        return DomainInvesting::unavailableMessage();
    }

    // The types, by value, as they're labelled
    public static function types()
    {
        return array(self::TYPE_PURCHASE => _('Purchase'), self::TYPE_RENEWAL => _('Renewal'),
            self::TYPE_TRANSFER => _('Transfer'), self::TYPE_OTHER_COST => _('Other Cost'), self::TYPE_SALE => _('Sale'),
            self::TYPE_SALE_FEE => _('Sale Fee'), self::TYPE_OTHER_INCOME => _('Other Income'));
    }

    // The acquisition methods, by value, as they're labelled
    public static function methods()
    {
        return array(self::METHOD_HAND => _('Hand Registered'), self::METHOD_AFTERMARKET => _('Aftermarket'),
            self::METHOD_AUCTION => _('Auction'), self::METHOD_BACKORDER => _('Backorder or Drop Catch'),
            self::METHOD_OTHER => _('Other'));
    }

    // The sources, by value, as they're labelled
    public static function sources()
    {
        return array(self::SOURCE_ENTERED => _('Entered'), self::SOURCE_AT_FEE => _('At Fee'), self::SOURCE_IMPORTED => _('Imported'));
    }

    // Whether a type is money received (Sale or Other Income), rather than a cost
    public static function isIncome($type)
    {
        return in_array((int) $type, self::INCOME_TYPES, true);
    }

    // Whether a row of this type (and method, for a Purchase) keeps its years: Renewal, Transfer, and a Hand Registered
    // Purchase
    public static function usesYears($type, $method)
    {
        return in_array((int) $type, array(self::TYPE_RENEWAL, self::TYPE_TRANSFER), true)
            || ((int) $type === self::TYPE_PURCHASE && (int) $method === self::METHOD_HAND);
    }

    // Whether a row of this type keeps a marketplace (Purchase, Sale, and Sale Fee)
    public static function usesMarketplace($type)
    {
        return in_array((int) $type, array(self::TYPE_PURCHASE, self::TYPE_SALE, self::TYPE_SALE_FEE), true);
    }

    // Whether a status closes a domain (Sold or Expired)
    public static function isClosed($active)
    {
        return in_array((int) $active, array(self::STATUS_SOLD, self::STATUS_EXPIRED), true);
    }

    // The message for a row someone else changed or deleted since the form was opened
    public static function changedMessage()
    {
        return _('This entry was changed or deleted by someone else after the form was opened, so nothing was saved. Open it again to see the current details.');
    }

    // The message for a form (the Sale block, a renewal offer, or Add Entry) drawn before the domain's status or entries
    // changed
    public static function statusChangedMessage()
    {
        return _("This domain's status or entries changed since you opened this page.");
    }

    // The message for a one-use form sent again
    public static function usedMessage()
    {
        return _('This form was already used.');
    }

    // The entry form's notes hint (they're the user's own, and a buyer's contact details don't belong there)
    public static function notesHint()
    {
        return _("Don't add a buyer's contact details here.");
    }

    /*
     * ===== Exact decimal arithmetic =====
     *
     * Every amount, total, and ratio is worked out on decimal strings, never floats, so the PHP figures and the database's
     * DECIMAL(65,2) arithmetic always give the same cent. Rounding is half away from zero, as MariaDB's ROUND() of an
     * exact decimal.
     */

    // A decimal string split into array(negative, digits, scale), or null when it isn't a plain decimal number
    protected static function split($value)
    {
        $value = trim((string) $value);
        if (!preg_match('/^([+-]?)([0-9]*)(?:\.([0-9]*))?$/', $value, $parts) || ($parts[2] === '' && ($parts[3] ?? '') === '')) {
            return null;
        }
        $fraction = $parts[3] ?? '';
        $digits = ltrim($parts[2] . $fraction, '0');
        if ($digits === '') $digits = '0';
        return array($parts[1] === '-' && $digits !== '0', $digits, strlen($fraction));
    }

    // Two digit strings with no sign, compared (-1, 0, or 1)
    protected static function ucmp($a, $b)
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        if (strlen($a) !== strlen($b)) return strlen($a) <=> strlen($b);
        return strcmp($a, $b) <=> 0;
    }

    // Two digit strings added
    protected static function uadd($a, $b)
    {
        $a = strrev($a);
        $b = strrev($b);
        $out = '';
        $carry = 0;
        for ($i = 0, $n = max(strlen($a), strlen($b)); $i < $n; $i++) {
            $sum = (int) ($a[$i] ?? 0) + (int) ($b[$i] ?? 0) + $carry;
            $out .= $sum % 10;
            $carry = intdiv($sum, 10);
        }
        if ($carry) $out .= $carry;
        $out = ltrim(strrev($out), '0');
        return $out === '' ? '0' : $out;
    }

    // $a minus $b, two digit strings with $a at least $b
    protected static function usub($a, $b)
    {
        $a = strrev($a);
        $b = strrev($b);
        $out = '';
        $borrow = 0;
        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            $diff = (int) $a[$i] - (int) ($b[$i] ?? 0) - $borrow;
            $borrow = $diff < 0 ? 1 : 0;
            $out .= $diff + ($borrow ? 10 : 0);
        }
        $out = ltrim(strrev($out), '0');
        return $out === '' ? '0' : $out;
    }

    // Two digit strings multiplied
    protected static function umul($a, $b)
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        if ($a === '' || $b === '') return '0';
        $result = array_fill(0, strlen($a) + strlen($b), 0);
        $ra = strrev($a);
        $rb = strrev($b);
        for ($i = 0, $na = strlen($ra); $i < $na; $i++) {
            $carry = 0;
            $da = (int) $ra[$i];
            for ($j = 0, $nb = strlen($rb); $j < $nb; $j++) {
                $sum = $result[$i + $j] + $da * (int) $rb[$j] + $carry;
                $result[$i + $j] = $sum % 10;
                $carry = intdiv($sum, 10);
            }
            $k = $i + strlen($rb);
            while ($carry) {
                $sum = $result[$k] + $carry;
                $result[$k] = $sum % 10;
                $carry = intdiv($sum, 10);
                $k++;
            }
        }
        $out = ltrim(strrev(implode('', $result)), '0');
        return $out === '' ? '0' : $out;
    }

    // A digit string divided by another (above 0), as array(quotient, remainder)
    protected static function udiv($a, $b)
    {
        $quotient = '';
        $remainder = '0';
        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            $remainder = ltrim($remainder . $a[$i], '0');
            if ($remainder === '') $remainder = '0';
            $digit = 0;
            while (self::ucmp($remainder, $b) >= 0) {
                $remainder = self::usub($remainder, $b);
                $digit++;
            }
            $quotient .= $digit;
        }
        $quotient = ltrim($quotient, '0');
        return array($quotient === '' ? '0' : $quotient, $remainder);
    }

    // A digit string scaled up to $scale decimal places from $from
    protected static function rescale($digits, $from, $scale)
    {
        return $scale > $from ? $digits . str_repeat('0', $scale - $from) : $digits;
    }

    // A signed digit string with $scale decimal places, written as a decimal ("-12.50")
    protected static function written($negative, $digits, $scale)
    {
        $digits = str_pad(ltrim($digits, '0'), $scale + 1, '0', STR_PAD_LEFT);
        $whole = substr($digits, 0, strlen($digits) - $scale);
        $fraction = $scale > 0 ? '.' . substr($digits, -$scale) : '';
        $zero = trim($whole . $fraction, '0.') === '';
        return ($negative && !$zero ? '-' : '') . $whole . $fraction;
    }

    // Signed digit strings added: array(negative, digits)
    protected static function signedAdd(array $a, array $b)
    {
        if ($a[0] === $b[0]) return array($a[0], self::uadd($a[1], $b[1]));
        if (self::ucmp($a[1], $b[1]) >= 0) return array($a[0], self::usub($a[1], $b[1]));
        return array($b[0], self::usub($b[1], $a[1]));
    }

    // An amount as a two-decimal string ("12.50"), or null when it isn't a plain decimal number. More decimals are
    // rounded half away from zero.
    public static function amount($value)
    {
        $parts = self::split($value);
        if ($parts === null) return null;
        return self::roundTo($parts[0], $parts[1], $parts[2], 2);
    }

    // A signed digit string with $scale places rounded half away from zero to $places
    protected static function roundTo($negative, $digits, $scale, $places)
    {
        if ($scale <= $places) return self::written($negative, self::rescale($digits, $scale, $places), $places);
        $cut = $scale - $places;
        $digits = str_pad($digits, $cut + 1, '0', STR_PAD_LEFT);
        $kept = substr($digits, 0, -$cut);
        if ((int) substr($digits, -$cut, 1) >= 5) $kept = self::uadd($kept, '1');
        return self::written($negative, $kept, $places);
    }

    // Two amounts added, exactly, as a two-decimal string
    public static function add($a, $b)
    {
        return self::sum($a, $b, 2);
    }

    // Two decimal strings added, exactly, keeping the larger of their scales (at least two places)
    public static function addExact($a, $b)
    {
        return self::sum($a, $b, null);
    }

    // Two decimal strings added, rounded to $places, or to the larger of their scales when it's null
    protected static function sum($a, $b, $places)
    {
        $pa = self::split($a) ?? array(false, '0', 0);
        $pb = self::split($b) ?? array(false, '0', 0);
        $scale = max($pa[2], $pb[2], 2);
        $sum = self::signedAdd(array($pa[0], self::rescale($pa[1], $pa[2], $scale)), array($pb[0], self::rescale($pb[1], $pb[2], $scale)));
        return self::roundTo($sum[0], $sum[1], $scale, $places ?? $scale);
    }

    // $a minus $b, exactly
    public static function subtract($a, $b)
    {
        $pb = self::split($b) ?? array(false, '0', 0);
        return self::add($a, self::written(!$pb[0] && $pb[1] !== '0', $pb[1], $pb[2]));
    }

    // Two decimals compared exactly (-1, 0, or 1)
    public static function compare($a, $b)
    {
        $difference = self::split(self::subtractExact($a, $b));
        if ($difference === null || $difference[1] === '0') return 0;
        return $difference[0] ? -1 : 1;
    }

    // $a minus $b at their own scale (for compare())
    protected static function subtractExact($a, $b)
    {
        $pa = self::split($a) ?? array(false, '0', 0);
        $pb = self::split($b) ?? array(false, '0', 0);
        $scale = max($pa[2], $pb[2]);
        $sum = self::signedAdd(array($pa[0], self::rescale($pa[1], $pa[2], $scale)),
            array(!$pb[0] && $pb[1] !== '0', self::rescale($pb[1], $pb[2], $scale)));
        return self::written($sum[0], $sum[1], $scale);
    }

    // Whether an amount is zero
    public static function isZero($amount)
    {
        $parts = self::split($amount);
        return $parts === null || $parts[1] === '0';
    }

    // Whether an amount fits DECIMAL(12,2), from -MAX_AMOUNT to MAX_AMOUNT
    public static function fits($amount)
    {
        $parts = self::split($amount);
        if ($parts === null) return false;
        return self::compare(self::written(false, $parts[1], $parts[2]), self::MAX_AMOUNT) <= 0;
    }

    /*
     * An amount multiplied by a rate (any decimal string, such as a stored DECIMAL(12,4) rate or a fetched one),
     * rounded half away from zero to $places, as ROUND(CAST(amount AS DECIMAL(65,2)) * CAST(rate AS DECIMAL(65,4)), 2)
     * gives it
     */
    public static function multiply($amount, $rate, $places = 2)
    {
        $pa = self::split($amount) ?? array(false, '0', 0);
        $pr = self::split($rate) ?? array(false, '0', 0);
        return self::roundTo($pa[0] !== $pr[0], self::umul($pa[1], $pr[1]), $pa[2] + $pr[2], $places);
    }

    /*
     * $a divided by $b (above 0), rounded half away from zero to $places, or null when $b isn't above 0. ROI uses it with
     * a profit and its costs.
     */
    public static function divide($a, $b, $places = 2)
    {
        $pa = self::split($a);
        $pb = self::split($b);
        if ($pa === null || $pb === null || $pb[1] === '0' || $pb[0]) return null;
        // a / b = (A / 10^sa) / (B / 10^sb), worked out to one more place than asked, then rounded
        $extra = $places + 1;
        $numerator = $pa[1] . str_repeat('0', $pb[2] + $extra);
        $denominator = $pb[1] . str_repeat('0', $pa[2]);
        list($quotient) = self::udiv($numerator, ltrim($denominator, '0') === '' ? '1' : ltrim($denominator, '0'));
        return self::roundTo($pa[0], $quotient, $extra, $places);
    }

    /*
     * Two ratios ($a1 / $b1 and $a2 / $b2, each $b above 0) compared exactly (-1, 0, or 1), so ROI sorts by the exact
     * ratio, never the rounded percentage
     */
    public static function compareRatios($a1, $b1, $a2, $b2)
    {
        $left = self::multiplyExact($a1, $b2);
        $right = self::multiplyExact($a2, $b1);
        return self::compare($left, $right);
    }

    // Two decimals multiplied at their full scale
    protected static function multiplyExact($a, $b)
    {
        $pa = self::split($a) ?? array(false, '0', 0);
        $pb = self::split($b) ?? array(false, '0', 0);
        return self::written($pa[0] !== $pb[0], self::umul($pa[1], $pb[1]), $pa[2] + $pb[2]);
    }

    /*
     * A fetched rate (a PHP float, since the rate service's JSON number is decoded as one) as the shortest decimal
     * string that reads back as the same float, as json_encode() writes it with serialize_precision -1, such as 1.005,
     * and never in exponent notation. The database works out a booking from it exactly.
     */
    public static function rateString($rate)
    {
        $previous = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        $text = json_encode((float) $rate);
        ini_set('serialize_precision', (string) $previous);
        if (!is_string($text)) return '0';
        if (stripos($text, 'e') === false) return strpos($text, '.') === false ? $text : rtrim(rtrim($text, '0'), '.');
        list($mantissa, $exponent) = preg_split('/e/i', $text);
        $negative = strpos($mantissa, '-') === 0;
        $mantissa = ltrim($mantissa, '-+');
        $point = strpos($mantissa, '.');
        $digits = str_replace('.', '', $mantissa);
        $whole = ($point === false ? strlen($mantissa) : $point) + (int) $exponent;
        if ($whole <= 0) {
            $out = '0.' . str_repeat('0', -$whole) . $digits;
        } elseif ($whole >= strlen($digits)) {
            $out = $digits . str_repeat('0', $whole - strlen($digits));
        } else {
            $out = substr($digits, 0, $whole) . '.' . substr($digits, $whole);
        }
        if (strpos($out, '.') !== false) $out = rtrim(rtrim($out, '0'), '.');
        return ($negative ? '-' : '') . $out;
    }

    /*
     * ===== Dates =====
     */

    // A date plus whole years, where February 29 plus a year is February 28 in a non-leap year (the one rule Bulk Renew,
    // the renewal offers, and the estimate's slots share)
    public static function addYears($date, $years)
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $date, $parts)) return (string) $date;
        $year = (int) $parts[1] + (int) $years;
        $month = (int) $parts[2];
        $day = min((int) $parts[3], self::daysInMonth($month, $year));
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    // A date plus (or minus) whole months, a day past the new month's end becoming its last day
    public static function addMonths($date, $months)
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $date, $parts)) return (string) $date;
        $index = (int) $parts[1] * 12 + (int) $parts[2] - 1 + (int) $months;
        $year = intdiv($index, 12);
        $month = $index % 12 + 1;
        $day = min((int) $parts[3], self::daysInMonth($month, $year));
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    // The days from one date to another (negative when $to is earlier)
    public static function daysBetween($from, $to)
    {
        $a = \DateTime::createFromFormat('!Y-m-d', (string) $from, new \DateTimeZone('UTC'));
        $b = \DateTime::createFromFormat('!Y-m-d', (string) $to, new \DateTimeZone('UTC'));
        if (!$a || !$b) return 0;
        // By the calendar rather than by timestamps, so a date past 2038 works on 32-bit PHP too
        $days = (int) $a->diff($b)->days;
        return $b < $a ? -$days : $days;
    }

    // Whether a value is a real YYYY-MM-DD date (never 0000-00-00 or 2027-02-30)
    public static function isRealDate($date)
    {
        return is_string($date) && (new Date())->checkDateFormat($date) && $date !== '0000-00-00';
    }

    // Whether a date is a real date from EARLIEST_DATE to $today
    public static function dateInRange($date, $today)
    {
        return self::isRealDate($date) && strcmp($date, self::EARLIEST_DATE) >= 0 && strcmp($date, (string) $today) <= 0;
    }

    /*
     * ===== Ownership periods =====
     *
     * Rows are ordered by date, then id. A row's position compares (date, id). A new row gets the highest id, so it goes
     * after every row of its date.
     */

    // Rows sorted by date, then id
    public static function sorted(array $rows)
    {
        usort($rows, function ($a, $b) {
            return strcmp((string) $a['date'], (string) $b['date']) ?: ((int) $a['id'] <=> (int) $b['id']);
        });
        return $rows;
    }

    // Whether position ($date_a, $id_a) is on or before ($date_b, $id_b)
    protected static function atOrBefore($date_a, $id_a, $date_b, $id_b)
    {
        $cmp = strcmp((string) $date_a, (string) $date_b);
        return $cmp < 0 || ($cmp === 0 && (int) $id_a <= (int) $id_b);
    }

    /*
     * The id of the Purchase row whose ownership period a position falls in: the latest Purchase row at or before it (by
     * date, then id), or 0 before the first. $id is the row's own id (PHP_INT_MAX for a new row, which goes after every
     * row of its date). Rows in $skip (ids) are left out, such as a Purchase being turned into another type.
     */
    public static function periodAt(array $rows, $date, $id = PHP_INT_MAX, array $skip = array())
    {
        $found = 0;
        $found_date = '';
        $found_id = 0;
        foreach ($rows as $row) {
            if ((int) $row['type'] !== self::TYPE_PURCHASE || in_array((int) $row['id'], $skip, true)) continue;
            if (!self::atOrBefore($row['date'], $row['id'], $date, $id)) continue;
            if ($found === 0 || self::atOrBefore($found_date, $found_id, $row['date'], $row['id'])) {
                $found = (int) $row['id'];
                $found_date = (string) $row['date'];
                $found_id = (int) $row['id'];
            }
        }
        return $found;
    }

    /*
     * The ownership period a row belongs to: a Sale linked to a Purchase row of the domain (period_id) belongs to that
     * Purchase's period, whatever its date, and every other row (a Sale with 0 included) to the period of its position
     */
    public static function periodOf(array $rows, array $row)
    {
        if ((int) $row['type'] === self::TYPE_SALE && (int) ($row['period_id'] ?? 0) !== 0) {
            foreach ($rows as $other) {
                if ((int) $other['id'] === (int) $row['period_id'] && (int) $other['type'] === self::TYPE_PURCHASE) {
                    return (int) $other['id'];
                }
            }
        }
        if ((int) $row['type'] === self::TYPE_PURCHASE) return (int) $row['id'];
        return self::periodAt($rows, $row['date'], $row['id']);
    }

    /*
     * The domain's acquiring Purchase and current ownership period (section 3.6): array('acquire' => the Purchase row
     * that sets Acquired, or null with none, 'after_closing' => whether every Purchase row is after the closing date,
     * 'rows' => the current period's rows). $closed says whether the domain is Sold or Expired, and $closing is its
     * closing date ('' when it's Unknown).
     */
    public static function currentPeriod(array $rows, $closed, $closing)
    {
        $rows = self::sorted($rows);
        $purchases = array_values(array_filter($rows, function ($row) {
            return (int) $row['type'] === self::TYPE_PURCHASE;
        }));
        if (!$purchases) return array('acquire' => null, 'after_closing' => false, 'rows' => $rows);
        $acquire = end($purchases);
        $after_closing = false;
        if ($closed && $closing !== '') {
            $before = array_values(array_filter($purchases, function ($row) use ($closing) {
                return strcmp((string) $row['date'], $closing) <= 0;
            }));
            if ($before) {
                $acquire = end($before);
            } else {
                $acquire = $purchases[0];
                $after_closing = true;
            }
        }
        if ($after_closing) {
            $period = array_values(array_filter($rows, function ($row) use ($closing) {
                return strcmp((string) $row['date'], $closing) <= 0;
            }));
        } else {
            $period = array_values(array_filter($rows, function ($row) use ($rows, $acquire) {
                return self::periodOf($rows, $row) === (int) $acquire['id'];
            }));
        }
        return array('acquire' => $acquire, 'after_closing' => $after_closing, 'rows' => $period);
    }

    /*
     * Whether a Sold domain counts as having its sale recorded: the current ownership period has a Sale row dated on or
     * before its closing date (any Sale row of the period when the closing date is Unknown)
     */
    public static function hasRecordedSale(array $period_rows, $closing)
    {
        foreach ($period_rows as $row) {
            if ((int) $row['type'] !== self::TYPE_SALE) continue;
            if ($closing === '' || strcmp((string) $row['date'], $closing) <= 0) return true;
        }
        return false;
    }

    /*
     * ===== A domain's figures =====
     */

    // The reasons a domain's figures can be incomplete, by code, as they're labelled (the report's badge and the edit
    // page's section)
    public static function incompleteReasons()
    {
        return array('no-purchase' => _('No purchase recorded'), 'no-sale' => _('No sale recorded'),
            'purchase-after-closing' => _('Purchase after the closing date'), 'no-rate' => _('Missing conversion rate'),
            'unknown-date' => _('Closing date unknown'), 'estimated' => _('Estimated renewals'));
    }

    /*
     * A domain's figures for a viewer (section 3.6). $domain has 'active', 'status_date', 'added' (the date it was added
     * to DomainMOD), and, for the estimate, 'expiry_date' and 'fee' (null, or array('amount', 'currency_id', 'value'),
     * the domain's renewal fee as it is now and that converted for the viewer, null without a rate). $rows has the
     * domain's ledger rows, each with 'id', 'type', 'date', 'years', 'paid_through', 'method', 'marketplace_id',
     * 'source', 'period_id', and 'value' (converted for the viewer, see viewerSql(), null without a rate), plus
     * 'rate_kind' and 'rate_date'. With $estimates, the estimated renewals (estimate()) are worked out too. Every amount
     * is an exact two-decimal string.
     */
    public static function figures(array $domain, array $rows, $today, $estimates = false)
    {
        $rows = self::sorted($rows);
        $closed = self::isClosed($domain['active']);
        $closing = $closed && (string) $domain['status_date'] !== self::NOT_SET && self::isRealDate((string) $domain['status_date'])
            ? (string) $domain['status_date'] : '';
        $period = self::currentPeriod($rows, $closed, $closing);
        $acquire = $period['acquire'];

        $sum = array('purchase' => '0.00', 'renewals' => '0.00', 'other_costs' => '0.00', 'sale_fees' => '0.00',
            'sale_price' => '0.00', 'other_income' => '0.00');
        $renewal_count = 0;
        $at_fee = 0;
        $stored = 0;
        $no_rate = 0;
        $oldest_rate = '';
        $sale_marketplace = null;
        foreach ($rows as $row) {
            $type = (int) $row['type'];
            if ((int) $row['source'] === self::SOURCE_AT_FEE) $at_fee++;
            if ($type === self::TYPE_SALE && $sale_marketplace === null) $sale_marketplace = (int) $row['marketplace_id'];
            if (in_array($type, array(self::TYPE_RENEWAL, self::TYPE_TRANSFER), true)) $renewal_count++;
            if ($row['value'] === null) {
                $no_rate++;
                continue;
            }
            if (($row['rate_kind'] ?? '') === 'stored') {
                $stored++;
                $date = substr((string) ($row['rate_date'] ?? ''), 0, 10);
                if ($date !== '' && ($oldest_rate === '' || strcmp($date, $oldest_rate) < 0)) $oldest_rate = $date;
            }
            $bucket = array(self::TYPE_PURCHASE => 'purchase', self::TYPE_RENEWAL => 'renewals', self::TYPE_TRANSFER => 'renewals',
                self::TYPE_OTHER_COST => 'other_costs', self::TYPE_SALE_FEE => 'sale_fees', self::TYPE_SALE => 'sale_price',
                self::TYPE_OTHER_INCOME => 'other_income')[$type] ?? null;
            if ($bucket !== null) $sum[$bucket] = self::add($sum[$bucket], $row['value']);
        }
        $costs = self::add(self::add(self::add($sum['purchase'], $sum['renewals']), $sum['other_costs']), $sum['sale_fees']);
        $income = self::add($sum['sale_price'], $sum['other_income']);
        $profit = self::subtract($income, $costs);

        $sold = (int) $domain['active'] === self::STATUS_SOLD;
        $recorded_sale = self::hasRecordedSale($period['rows'], $closing);
        $period_has_sale = false;
        foreach ($period['rows'] as $row) {
            if ((int) $row['type'] === self::TYPE_SALE) $period_has_sale = true;
        }

        // Acquired: the acquiring Purchase's date, or the date it was added to DomainMOD with no Purchase row
        $acquired = $acquire !== null ? (string) $acquire['date'] : substr((string) ($domain['added'] ?? ''), 0, 10);
        $days = null;
        if ($acquire !== null && !$period['after_closing'] && (!$closed || $closing !== '')) {
            $days = max(0, self::daysBetween($acquired, $closed ? $closing : (string) $today));
        }

        $reasons = array();
        if ($acquire === null) $reasons[] = 'no-purchase';
        if ($sold && !$recorded_sale) $reasons[] = 'no-sale';
        if ($period['after_closing']) $reasons[] = 'purchase-after-closing';
        if ($no_rate > 0) $reasons[] = 'no-rate';
        if ($closed && $closing === '') $reasons[] = 'unknown-date';

        $estimate = null;
        if ($estimates) {
            $estimate = self::estimate($domain, $period, $closed, $closing, (string) $today);
            if ($estimate['years'] > 0) $reasons[] = 'estimated';
        }

        $complete = !$reasons;
        $roi = $complete && self::compare($costs, '0') > 0 ? array($profit, $costs) : null;

        return array('closed' => $closed, 'sold' => $sold, 'closing' => $closing, 'acquired' => $acquired,
            'acquired_purchase' => $acquire !== null, 'acquire_id' => $acquire !== null ? (int) $acquire['id'] : 0,
            'acquire_value' => $acquire !== null ? $acquire['value'] : null,
            'method' => $acquire !== null ? (int) $acquire['method'] : 0, 'after_closing' => $period['after_closing'],
            'purchase' => $sum['purchase'], 'renewals' => $sum['renewals'], 'renewal_count' => $renewal_count,
            'other_costs' => $sum['other_costs'], 'sale_fees' => $sum['sale_fees'], 'sale_price' => $sum['sale_price'],
            'other_income' => $sum['other_income'], 'costs' => $costs, 'income' => $income, 'profit' => $profit,
            'recorded_sale' => $recorded_sale, 'sale_not_sold' => !$sold && $period_has_sale, 'days' => $days,
            'reasons' => $reasons, 'complete' => $complete, 'roi' => $roi, 'at_fee' => $at_fee, 'stored' => $stored,
            'no_rate' => $no_rate, 'oldest_rate' => $oldest_rate, 'sale_marketplace' => $sale_marketplace,
            'rows' => count($rows), 'estimate' => $estimate);
    }

    // ROI as a percentage with two decimals ("12.50"), or $places, or '' when there's none
    public static function roiPercent($roi, $places = 2)
    {
        if (!is_array($roi)) return '';
        return (string) self::divide(self::multiplyExact($roi[0], '100'), $roi[1], $places);
    }

    /*
     * ===== Estimated renewals (section 9) =====
     */

    /*
     * The yearly slots from Acquired to the current expiry date: array of slot starts (slot k starts on Acquired plus k
     * years), from slot 0 through the last slot, which is the one ending on the anniversary nearest the expiry date
     * within DRIFT_DAYS, otherwise the slot containing the date six months before the expiry date, and never before slot
     * 0. Empty when either date isn't real.
     */
    public static function slots($acquired, $expiry)
    {
        if (!self::isRealDate($acquired) || !self::isRealDate($expiry)) return array();
        $last = self::slotEnding($acquired, $expiry);
        if ($last === null) $last = self::slotContaining($acquired, self::addMonths($expiry, -6));
        $last = max(0, min($last, 500));
        $starts = array();
        for ($k = 0; $k <= $last; $k++) $starts[] = self::addYears($acquired, $k);
        return $starts;
    }

    // The slot that ends on the anniversary nearest $date within DRIFT_DAYS (the anniversary n ends slot n - 1), or null
    protected static function slotEnding($acquired, $date)
    {
        $years = (int) substr($date, 0, 4) - (int) substr($acquired, 0, 4);
        $best = null;
        $best_gap = null;
        for ($n = max(1, $years - 1); $n <= $years + 1; $n++) {
            $gap = abs(self::daysBetween(self::addYears($acquired, $n), $date));
            if ($gap <= self::DRIFT_DAYS && ($best_gap === null || $gap < $best_gap)) {
                $best = $n - 1;
                $best_gap = $gap;
            }
        }
        return $best;
    }

    // The slot a date falls in (0 for a date before Acquired)
    protected static function slotContaining($acquired, $date)
    {
        if (strcmp($date, $acquired) < 0) return 0;
        $k = max(0, (int) substr($date, 0, 4) - (int) substr($acquired, 0, 4) - 1);
        while (strcmp(self::addYears($acquired, $k + 1), $date) <= 0) $k++;
        while ($k > 0 && strcmp(self::addYears($acquired, $k), $date) > 0) $k--;
        return $k;
    }

    /*
     * A domain's estimated renewal years, worked out each time and never stored (section 9): array('possible' => whether
     * it can be estimated, 'years' => the slots estimated, 'amount' => their total converted for the viewer, 'no_rate'
     * => the estimated slots without a rate, 'slots' => each estimated slot as array(start date, value or null)).
     */
    public static function estimate(array $domain, array $period, $closed, $closing, $today)
    {
        $none = array('possible' => false, 'years' => 0, 'amount' => '0.00', 'no_rate' => 0, 'slots' => array());
        $acquire = $period['acquire'];
        $fee = $domain['fee'] ?? null;
        if ($acquire === null || $period['after_closing'] || ($closed && $closing === '') || !is_array($fee)
            || !self::isRealDate((string) ($domain['expiry_date'] ?? ''))) {
            return $none;
        }
        $acquired = (string) $acquire['date'];
        $starts = self::slots($acquired, (string) $domain['expiry_date']);
        if (!$starts) return $none;
        $last = count($starts) - 1;
        $covered = array_fill(0, count($starts), false);

        // Fixed coverage: the acquiring Purchase's years from slot 0 (slot 0 alone without years), then each Renewal or
        // Transfer with a paid_through, the years ending on the slot boundary nearest it within DRIFT_DAYS, or else
        // ending with the slot containing the date six months before it
        $purchase_years = max(1, (int) $acquire['years']);
        for ($k = 0; $k < $purchase_years && $k <= $last; $k++) $covered[$k] = true;
        $dated = array();
        foreach (self::sorted($period['rows']) as $row) {
            $type = (int) $row['type'];
            if (!in_array($type, array(self::TYPE_RENEWAL, self::TYPE_TRANSFER), true)) continue;
            if (strcmp((string) $row['date'], $acquired) < 0) continue;
            $years = max(1, (int) $row['years']);
            $paid = (string) ($row['paid_through'] ?? self::NOT_SET);
            if ($paid !== self::NOT_SET && self::isRealDate($paid)) {
                $ending = self::slotEnding($acquired, $paid);
                $end = $ending !== null ? $ending : self::slotContaining($acquired, self::addMonths($paid, -6));
                for ($k = $end - $years + 1; $k <= $end; $k++) {
                    if ($k >= 0 && $k <= $last) $covered[$k] = true;
                }
                continue;
            }
            $dated[] = $row;
        }

        // Then the dated rows, in date-then-id order: each covers its years of uncovered slots, starting with the
        // uncovered slot nearest the slot its date falls in (the last slot for a date after it, an earlier slot winning a
        // tie), then the next uncovered slots after it, then the nearest before it
        foreach ($dated as $row) {
            $years = max(1, (int) $row['years']);
            $at = min($last, self::slotContaining($acquired, (string) $row['date']));
            $first = null;
            for ($distance = 0; $distance <= $last && $first === null; $distance++) {
                foreach (array($at - $distance, $at + $distance) as $k) {
                    if ($k >= 0 && $k <= $last && !$covered[$k]) {
                        $first = $k;
                        break;
                    }
                }
            }
            if ($first === null) continue;
            $order = array($first);
            for ($k = $first + 1; $k <= $last; $k++) $order[] = $k;
            for ($k = $first - 1; $k >= 0; $k--) $order[] = $k;
            foreach ($order as $k) {
                if ($years <= 0) break;
                if ($covered[$k]) continue;
                $covered[$k] = true;
                $years--;
            }
        }

        $result = array('possible' => true, 'years' => 0, 'amount' => '0.00', 'no_rate' => 0, 'slots' => array());
        foreach ($starts as $k => $start) {
            if ($covered[$k] || strcmp($start, $today) > 0 || ($closed && strcmp($start, $closing) > 0)) continue;
            $result['years']++;
            $result['slots'][] = array($start, $fee['value']);
            if ($fee['value'] === null) {
                $result['no_rate']++;
            } else {
                $result['amount'] = self::add($result['amount'], $fee['value']);
            }
        }
        return $result;
    }

    /*
     * ===== Converting for a viewer =====
     */

    /*
     * The SQL for a ledger row's ($alias) value for a viewer, by section 5's rule: its amount when the viewer's default
     * currency ($currency_id) is the currency paid, its booked amount when it's the booked currency, and otherwise the
     * amount converted with the viewer's stored rate ($rate_alias, a LEFT JOIN on currency_conversions for the row's
     * currency and the viewer) and rounded to cents on its own, or NULL with no rate (a stored 0.0000 counts as none).
     * Selected as value, rate_kind ('paid', 'booked', 'stored', or 'none'), and rate_date (the stored rate's date).
     */
    public static function viewerSql($alias, $rate_alias, $currency_id)
    {
        $id = (int) $currency_id;
        return "CASE WHEN " . $alias . ".currency_id = '" . $id . "' THEN CAST(" . $alias . ".amount AS DECIMAL(65,2))"
            . " WHEN " . $alias . ".booked_currency_id = '" . $id . "' THEN CAST(" . $alias . ".booked_amount AS DECIMAL(65,2))"
            . " WHEN " . $rate_alias . ".conversion > 0 THEN ROUND(CAST(" . $alias . ".amount AS DECIMAL(65,2)) * CAST("
            . $rate_alias . ".conversion AS DECIMAL(65,4)), 2) ELSE NULL END AS value,"
            . " CASE WHEN " . $alias . ".currency_id = '" . $id . "' THEN 'paid' WHEN " . $alias . ".booked_currency_id = '" . $id
            . "' THEN 'booked' WHEN " . $rate_alias . ".conversion > 0 THEN 'stored' ELSE 'none' END AS rate_kind,"
            . " IF(" . $rate_alias . ".update_time > '1970-01-01 00:00:00', " . $rate_alias . ".update_time, " . $rate_alias
            . ".insert_time) AS rate_date";
    }

    // The JOIN viewerSql() needs, for a user
    public static function viewerJoin($alias, $rate_alias, $user_id)
    {
        return " LEFT JOIN currency_conversions AS " . $rate_alias . " ON " . $rate_alias . ".currency_id = " . $alias
            . ".currency_id AND " . $rate_alias . ".user_id = '" . (int) $user_id . "'";
    }

    // The columns figures() reads from a ledger row ($alias)
    public static function figureColumns($alias)
    {
        return $alias . ".id, " . $alias . ".domain_id, " . $alias . ".type, " . $alias . ".transaction_date AS `date`, "
            . $alias . ".years, " . $alias . ".paid_through, " . $alias . ".method, " . $alias . ".marketplace_id, "
            . $alias . ".source, " . $alias . ".period_id, " . $alias . ".offer_id, " . $alias . ".amount, " . $alias
            . ".currency_id";
    }

    /*
     * ===== Reading and writing rows =====
     */

    // The columns a row is read with for the form and its checks
    const ROW_COLUMNS = "id, domain_id, `type`, transaction_date, amount, currency_id, booked_amount, booked_currency_id,
        years, paid_through, method, marketplace_id, source, offer_id, period_id, notes, revision";

    // A domain's row, loaded by both its id and its domain, or null ($lock 'update' takes FOR UPDATE, after the domain's
    // lock)
    public static function row(\PDO $pdo, $domain_id, $row_id, $lock = '')
    {
        $stmt = $pdo->prepare("
            SELECT " . self::ROW_COLUMNS . "
            FROM domain_transactions
            WHERE id = :id
              AND domain_id = :domain_id" . ($lock === 'update' ? "
            FOR UPDATE" : ''));
        $stmt->bindValue('id', (int) $row_id, \PDO::PARAM_INT);
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row === false ? null : $row;
    }

    /*
     * A domain's rows in the shape the period helpers read ('id', 'type', 'date', 'years', 'paid_through', 'method',
     * 'period_id', 'offer_id', ...), by date then id, with $lock 'update' or 'share' adding the locking read (the caller
     * has locked the domain first)
     */
    public static function rowsForDomain(\PDO $pdo, $domain_id, $lock = '')
    {
        $suffix = $lock === 'update' ? ' FOR UPDATE' : ($lock === 'share' ? ' LOCK IN SHARE MODE' : '');
        $stmt = $pdo->prepare("
            SELECT id, `type`, transaction_date AS `date`, amount, currency_id, years, paid_through, method, marketplace_id,
                source, offer_id, period_id, revision
            FROM domain_transactions
            WHERE domain_id = :domain_id
            ORDER BY transaction_date, id" . $suffix);
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows;
    }

    /*
     * The domain's status, status date, and status revision, with its expiry date, registrar, account, and fee, locked
     * (FOR UPDATE), or null when it's gone
     */
    public static function lockDomain(\PDO $pdo, $domain_id)
    {
        $stmt = $pdo->prepare("
            SELECT id, domain, active, status_date, status_revision, expiry_date, registrar_id, account_id, fee_id, privacy
            FROM domains
            WHERE id = :id
            FOR UPDATE");
        $stmt->bindValue('id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row === false ? null : $row;
    }

    // Raises a domain's status_revision (every ledger add, edit, and delete does, under the domain's lock)
    public static function bumpStatusRevision(\PDO $pdo, $domain_id)
    {
        $stmt = $pdo->prepare("
            UPDATE domains
            SET status_revision = status_revision + 1
            WHERE id = :id");
        $stmt->bindValue('id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /*
     * The SET fragment a status action's UPDATE puts before active = :new_active (section 3.5): status_date becomes
     * :status_today only on domains whose status really changes, and status_revision is raised on those, and on every
     * domain $booked_sql picks (a condition on the domain, such as an id list Fully Renew books a Renewal for). MariaDB
     * assigns a single-table UPDATE's columns left to right, so the CASEs see the old status. Each use of the new status
     * has its own placeholder (:status_check and :revision_check), bound to the same value by statusParams().
     */
    public static function statusSetSql($booked_sql = '')
    {
        $revision = $booked_sql === '' ? "CASE WHEN active <> :revision_check THEN status_revision + 1 ELSE status_revision END"
            : "CASE WHEN active <> :revision_check OR (" . $booked_sql . ") THEN status_revision + 1 ELSE status_revision END";
        return "status_date = CASE WHEN active <> :status_check THEN :status_today ELSE status_date END,
                        status_revision = " . $revision . ",
                        ";
    }

    // The values statusSetSql()'s placeholders are bound to
    public static function statusParams($new_active, $today)
    {
        return array('status_check' => (int) $new_active, 'revision_check' => (int) $new_active, 'status_today' => (string) $today);
    }

    // statusSetSql() while the two status columns are there, otherwise nothing (see statusColumnsAvailable())
    public static function statusSql($pdo = null, $booked_sql = '')
    {
        return self::statusColumnsAvailable($pdo) ? self::statusSetSql($booked_sql) : '';
    }

    // Binds statusSql()'s placeholders on $stmt, when it has them
    public static function bindStatus($stmt, $new_active, $today, $pdo = null)
    {
        if (!self::statusColumnsAvailable($pdo)) return;
        foreach (self::statusParams($new_active, $today) as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
    }

    /*
     * Every insert of a domain row sets status_date (section 3.5) while the two status columns are there: insertColumns()
     * goes before insert_time in the column list, insertValues() in the same place in VALUES, and bindInsert() binds it
     * ($date, the user's today for a new domain, or NOT_SET for an imported Sold or Expired one). status_revision keeps
     * its default of 0.
     */
    public static function insertColumns($pdo = null)
    {
        return self::statusColumnsAvailable($pdo) ? 'status_date, ' : '';
    }

    public static function insertValues($pdo = null)
    {
        return self::statusColumnsAvailable($pdo) ? ':ledger_status_date, ' : '';
    }

    public static function bindInsert($stmt, $date, $pdo = null)
    {
        if (self::statusColumnsAvailable($pdo)) $stmt->bindValue('ledger_status_date', (string) $date, \PDO::PARAM_STR);
    }

    /*
     * ===== The entry form (domains/ledger.php) =====
     */

    // The form's fields, as posted: each a string ('' for anything that isn't one), notes with their line breaks made \n
    public static function postedState(array $post)
    {
        $text = function ($value) {
            return is_string($value) ? trim($value) : '';
        };
        return array('type' => $text($post['new_type'] ?? ''), 'date' => $text($post['new_date'] ?? ''),
            'amount' => $text($post['new_amount'] ?? ''), 'currency_id' => $text($post['new_currency_id'] ?? ''),
            'booked_amount' => $text($post['new_booked_amount'] ?? ''),
            'booked_currency_id' => $text($post['new_booked_currency_id'] ?? ''),
            'years' => $text($post['new_years'] ?? ''), 'method' => $text($post['new_method'] ?? ''),
            'marketplace_id' => $text($post['new_marketplace_id'] ?? ''), 'period_id' => $text($post['new_period_id'] ?? ''),
            'notes' => is_string($post['new_notes'] ?? null) ? str_replace(array("\r\n", "\r"), "\n", $post['new_notes']) : '');
    }

    /*
     * A typed amount ($value) as array(message, amount): the message for its field ('' when it can be saved) and the
     * amount as a two-decimal string. $zero_ok allows 0.00 (a booked amount can be 0.00, an amount paid can't).
     */
    public static function parseAmount($value, $zero_ok = false)
    {
        $value = is_string($value) || is_int($value) ? trim((string) $value) : '';
        if ($value === '') return array(_('Enter the amount.'), '0.00');
        if (preg_match('/^[0-9]+,[0-9]{1,2}$/', $value)) {
            /* TRANSLATORS: %s is an example amount, such as 2500.00. */
            return array(sprintf(_('Use a period for decimals, such as %s.'), '2500.00'), '0.00');
        }
        if (preg_match('/^-/', $value) && preg_match('/[1-9]/', $value)) return array(_("An amount can't be negative."), '0.00');
        if (!preg_match('/^-?[0-9]+(\.[0-9]{0,2})?$/', $value)) {
            /* TRANSLATORS: %s is an example amount, such as 2500.00. */
            return array(sprintf(_('Enter the amount as a number with up to two decimal places, such as %s.'), '2500.00'), '0.00');
        }
        $amount = self::amount(ltrim($value, '-'));
        if (!self::fits($amount)) {
            /* TRANSLATORS: %s is the largest amount that can be saved, 9999999999.99. */
            return array(sprintf(_('The largest amount that can be saved is %s.'), self::MAX_AMOUNT), '0.00');
        }
        if (!$zero_ok && self::isZero($amount)) return array(_('Enter an amount greater than 0.'), '0.00');
        return array('', $amount);
    }

    /*
     * The form's values checked, with each mistake marked under its field ($form->addFieldError()). The fields a row's
     * type doesn't use are cleared first (Years is kept only for Renewal, Transfer, and a Hand Registered Purchase,
     * Method only for a Purchase, and Marketplace only for a Purchase, Sale, or Sale Fee), and only then checked, so an
     * unused value is ignored. The type and method must be the class's own values, and ids whole numbers. The date must
     * be a real date from EARLIEST_DATE to the user's $today, except that an edit may keep the date it was drawn with
     * ($stored_date) as it is. The amount must be above 0 with at most two decimals, the currency one of $currency_ids,
     * the marketplace 0 or one of $marketplace_ids, and Years 1 to MAX_YEARS for a Renewal or Transfer (a Hand Registered
     * Purchase may leave it blank, stored as 0). A booked amount, when typed, is checked the same way but may be 0.00.
     * Returns the values to save, array('type', 'date', 'amount', 'currency_id', 'booked_amount' (as typed, '' for none),
     * 'years', 'method', 'marketplace_id', 'period_id', 'notes'), or null when anything is wrong.
     */
    public static function checked(Form $form, array $state, $today, array $currency_ids, array $marketplace_ids, $stored_date = '')
    {
        $ok = true;
        $whole = function ($value) {
            return is_string($value) && preg_match('/^(0|[1-9][0-9]{0,9})$/', $value) === 1;
        };

        $type = $whole($state['type']) ? (int) $state['type'] : 0;
        if (!isset(self::types()[$type])) {
            $form->addFieldError('new_type', _('Choose the Type'));
            $ok = false;
        }
        $method = $type === self::TYPE_PURCHASE ? ($whole($state['method']) ? (int) $state['method'] : 0) : 0;
        if ($type === self::TYPE_PURCHASE && !isset(self::methods()[$method])) {
            $form->addFieldError('new_method', _('Choose the Method'));
            $ok = false;
        }

        $date = (string) $state['date'];
        $keeps_date = $stored_date !== '' && $date === (string) $stored_date;
        if (!$keeps_date && !self::dateInRange($date, $today)) {
            /* TRANSLATORS: %1$s is the earliest date that can be saved, 1985-01-01, and %2$s is today's date. */
            $form->addFieldError('new_date', sprintf(_('Enter a date from %1$s to %2$s, as YYYY-MM-DD.'), self::EARLIEST_DATE, (string) $today));
            $ok = false;
        }

        list($amount_error, $amount) = self::parseAmount($state['amount']);
        if ($amount_error !== '') {
            $form->addFieldError('new_amount', $amount_error);
            $ok = false;
        }
        $currency_id = $whole($state['currency_id']) ? (int) $state['currency_id'] : 0;
        if (!in_array($currency_id, array_map('intval', $currency_ids), true)) {
            $form->addFieldError('new_currency_id', _('Choose the Currency'));
            $ok = false;
        }

        // The booked amount, unless the payment is in the currency the form showed it in (the field is hidden then, and
        // the amount books itself)
        $booked = '';
        if ((string) $state['booked_amount'] !== '' && (string) $currency_id !== (string) ($state['booked_currency_id'] ?? '')) {
            list($booked_error, $booked) = self::parseAmount($state['booked_amount'], true);
            if ($booked_error !== '') {
                $form->addFieldError('new_booked_amount', $booked_error);
                $ok = false;
            }
        }

        $years = 0;
        if (self::usesYears($type, $method)) {
            $blank_ok = $type === self::TYPE_PURCHASE;
            if ((string) $state['years'] === '' && $blank_ok) {
                $years = 0;
            } elseif ($whole($state['years']) && (int) $state['years'] >= 1 && (int) $state['years'] <= self::MAX_YEARS) {
                $years = (int) $state['years'];
            } else {
                /* TRANSLATORS: %s is the most years a row can pay for, 10. */
                $form->addFieldError('new_years', sprintf(_('Enter a number of years from 1 to %s.'), self::MAX_YEARS));
                $ok = false;
            }
        }

        $marketplace_id = 0;
        if (self::usesMarketplace($type)) {
            $marketplace_id = $whole($state['marketplace_id']) ? (int) $state['marketplace_id'] : -1;
            if ($marketplace_id !== 0 && !in_array($marketplace_id, array_map('intval', $marketplace_ids), true)) {
                $form->addFieldError('new_marketplace_id', $marketplace_id > 0 ? DomainOffers::marketplaceGoneMessage() : _('Choose the Marketplace'));
                $ok = false;
            }
        }

        $period_id = $type === self::TYPE_SALE && $whole($state['period_id'] ?? '') ? (int) $state['period_id'] : 0;

        if (!$ok) return null;
        return array('type' => $type, 'date' => $date, 'amount' => $amount, 'currency_id' => $currency_id,
            'booked_amount' => $booked, 'years' => $years, 'method' => $method, 'marketplace_id' => $marketplace_id,
            'period_id' => $period_id, 'notes' => (string) $state['notes']);
    }

    /*
     * A rate for a booking, fetched for that pair at save time (never a stored one, section 5): the rate from the
     * currency paid ($from, a code) straight into the booked currency ($to, a code), as the shortest decimal string that
     * reads back as the fetched float (rateString()), or null when none can be had. Always called before the write's
     * transaction, so no network request runs while rows are locked. None is fetched in demo mode. $conversion is a seam
     * for the tests.
     */
    public static function fetchRate($from, $to, ?Conversion $conversion = null)
    {
        if ((string) $from === (string) $to) return '1';
        if (defined('DEMO_INSTALLATION') && DEMO_INSTALLATION) return null;
        try {
            $rate = ($conversion ?? new Conversion())->getConvRate((string) $from, (string) $to);
        } catch (\Throwable $e) {
            return null;
        }
        if (!Conversion::validRate($rate)) return null;
        return self::rateString($rate);
    }

    /*
     * A booked amount worked out by the database from an amount and a fetched rate, as ROUND(CAST(amount AS
     * DECIMAL(12,2)) * CAST(rate AS DECIMAL(65,30)), 2), or null when there's no rate, or the result rounds to 0.00 for
     * an amount above 0, or passes DECIMAL(12,2) (each counts as having no rate)
     */
    public static function bookedFromRate(\PDO $pdo, $amount, $rate)
    {
        if ($rate === null) return null;
        $stmt = $pdo->prepare("SELECT ROUND(CAST(:amount AS DECIMAL(12,2)) * CAST(:rate AS DECIMAL(65,30)), 2)");
        $stmt->bindValue('amount', (string) $amount, \PDO::PARAM_STR);
        $stmt->bindValue('rate', (string) $rate, \PDO::PARAM_STR);
        $stmt->execute();
        $booked = (string) $stmt->fetchColumn();
        $stmt->closeCursor();
        if (self::amount($booked) === null || !self::fits($booked)) return null;
        if (self::isZero($booked) && !self::isZero($amount)) return null;
        return self::amount($booked);
    }

    // A currency's code, or '' when it's gone
    public static function currencyCode(\PDO $pdo, $currency_id)
    {
        $stmt = $pdo->prepare("SELECT currency FROM currencies WHERE id = :id");
        $stmt->bindValue('id', (int) $currency_id, \PDO::PARAM_INT);
        $stmt->execute();
        $code = (string) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $code;
    }

    /*
     * Writes a row ($values: 'type', 'date', 'amount', 'currency_id', 'booked_amount', 'booked_currency_id', 'years',
     * 'method', 'marketplace_id', 'source', 'notes' (stored HTML-escaped, as the asset pages store theirs), and for a new
     * row 'paid_through', 'offer_id', and 'period_id'), in the caller's transaction, after it has locked the domain (and,
     * for an edit, the row): a new one when $row_id is 0, otherwise the row, with its revision raised. An edit never
     * changes paid_through or offer_id. Returns the row's id.
     */
    public static function write(\PDO $pdo, $domain_id, $row_id, array $values, $user_id, $timestamp)
    {
        $params = array('type' => (int) $values['type'], 'transaction_date' => (string) $values['date'],
            'amount' => (string) $values['amount'], 'currency_id' => (int) $values['currency_id'],
            'booked_amount' => (string) $values['booked_amount'], 'booked_currency_id' => (int) $values['booked_currency_id'],
            'years' => (int) ($values['years'] ?? 0), 'method' => (int) ($values['method'] ?? 0),
            'marketplace_id' => (int) ($values['marketplace_id'] ?? 0), 'source' => (int) $values['source'],
            'period_id' => (int) ($values['period_id'] ?? 0), 'notes' => (string) ($values['notes'] ?? ''),
            'update_time' => (string) $timestamp, 'domain_id' => (int) $domain_id);
        if ((int) $row_id === 0) {
            $stmt = $pdo->prepare("
                INSERT INTO domain_transactions
                (domain_id, `type`, transaction_date, amount, currency_id, booked_amount, booked_currency_id, years,
                 paid_through, method, marketplace_id, source, offer_id, period_id, notes, revision, created_by, insert_time,
                 update_time)
                VALUES
                (:domain_id, :type, :transaction_date, :amount, :currency_id, :booked_amount, :booked_currency_id, :years,
                 :paid_through, :method, :marketplace_id, :source, :offer_id, :period_id, :notes, 0, :created_by, :insert_time,
                 :update_time)");
            $stmt->execute($params + array('paid_through' => (string) ($values['paid_through'] ?? self::NOT_SET),
                'offer_id' => (int) ($values['offer_id'] ?? 0), 'created_by' => (int) $user_id, 'insert_time' => (string) $timestamp));
            return (int) $pdo->lastInsertId();
        }
        $stmt = $pdo->prepare("
            UPDATE domain_transactions
            SET `type` = :type,
                transaction_date = :transaction_date,
                amount = :amount,
                currency_id = :currency_id,
                booked_amount = :booked_amount,
                booked_currency_id = :booked_currency_id,
                years = :years,
                method = :method,
                marketplace_id = :marketplace_id,
                source = :source,
                period_id = :period_id,
                notes = :notes,
                revision = revision + 1,
                update_time = :update_time
            WHERE id = :id
              AND domain_id = :domain_id");
        $stmt->execute($params + array('id' => (int) $row_id));
        return (int) $row_id;
    }

    // Deletes a domain's row, in the caller's transaction, after it has locked the domain and the row
    public static function delete(\PDO $pdo, $domain_id, $row_id)
    {
        $stmt = $pdo->prepare("
            DELETE FROM domain_transactions
            WHERE id = :id
              AND domain_id = :domain_id");
        $stmt->bindValue('id', (int) $row_id, \PDO::PARAM_INT);
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /*
     * When a Purchase row is deleted or edited into another type, its Sale rows' period_id is set to 0 in the same
     * transaction, each one's revision raised and recorded as an edit in the Change History ($record is called with each
     * Sale row before and after), so an open form for one of them is refused as stale. Returns how many it changed.
     */
    public static function clearPeriodLinks(\PDO $pdo, $domain_id, $purchase_id, callable $record, $timestamp)
    {
        $stmt = $pdo->prepare("
            SELECT " . self::ROW_COLUMNS . "
            FROM domain_transactions
            WHERE domain_id = :domain_id
              AND period_id = :period_id
              AND `type` = '" . self::TYPE_SALE . "'
            ORDER BY id
            FOR UPDATE");
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->bindValue('period_id', (int) $purchase_id, \PDO::PARAM_INT);
        $stmt->execute();
        $sales = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$sales) return 0;
        $update = $pdo->prepare("
            UPDATE domain_transactions
            SET period_id = 0,
                revision = revision + 1,
                update_time = :update_time
            WHERE id = :id");
        foreach ($sales as $sale) {
            $update->execute(array('id' => (int) $sale['id'], 'update_time' => (string) $timestamp));
            $record($sale, array('period_id' => 0) + $sale);
        }
        return count($sales);
    }

    /*
     * Whether another Renewal or Transfer in the ownership period a date falls in already has $paid_through (a locking
     * read, after the domain's lock), leaving out the row $except_id. A row from an earlier ownership period never counts,
     * since a name dropped and bought back can be renewed to the same date again.
     */
    public static function paidThroughTaken(\PDO $pdo, $domain_id, $paid_through, $date, $id = PHP_INT_MAX, $except_id = 0)
    {
        if ((string) $paid_through === self::NOT_SET) return false;
        $rows = self::rowsForDomain($pdo, $domain_id, 'share');
        $period = self::periodAt($rows, $date, $id);
        foreach ($rows as $row) {
            if ((int) $row['id'] === (int) $except_id) continue;
            if (!in_array((int) $row['type'], array(self::TYPE_RENEWAL, self::TYPE_TRANSFER), true)) continue;
            if ((string) $row['paid_through'] !== (string) $paid_through) continue;
            if (self::periodAt($rows, $row['date'], $row['id']) === $period) return true;
        }
        return false;
    }

    /*
     * The latest Renewal or Transfer ($types) dated in the last RECENT_DAYS before $today in the ownership period $today
     * falls in, or null: $hand_only leaves out rows with a paid_through (the bulk check's "entered by hand")
     */
    public static function recentRenewal(array $rows, $today, array $types, $hand_only = false)
    {
        $period = self::periodAt($rows, $today);
        $since = self::addMonths($today, 0);
        $since = (new \DateTime($since, new \DateTimeZone('UTC')))->modify('-' . self::RECENT_DAYS . ' days')->format('Y-m-d');
        $found = null;
        foreach (self::sorted($rows) as $row) {
            if (!in_array((int) $row['type'], $types, true)) continue;
            if ($hand_only && (string) $row['paid_through'] !== self::NOT_SET) continue;
            if (strcmp((string) $row['date'], $since) < 0 || strcmp((string) $row['date'], $today) > 0) continue;
            if (self::periodAt($rows, $row['date'], $row['id']) !== $period) continue;
            $found = $row;
        }
        return $found;
    }

    /*
     * ===== Renewal amounts =====
     */

    // A fee row's renewal cost for one year: renewal plus misc, plus privacy when privacy is on (FeeAssign::feeCost()'s
    // rule), as an exact two-decimal string
    public static function yearCost(array $fee, $privacy)
    {
        $cost = self::add($fee['renewal_fee'], $fee['misc_fee']);
        return (int) $privacy === 1 ? self::add($cost, $fee['privacy_fee']) : $cost;
    }

    /*
     * A renewal's amount from a fee row: $years × (renewal + misc, plus privacy when privacy is on), or for a Transfer the
     * transfer fee + ($years − 1) × renewal fee + $years × misc fee, plus $years × privacy fee when privacy is on
     */
    public static function renewalAmount(array $fee, $privacy, $years, $transfer = false)
    {
        $years = max(1, (int) $years);
        if (!$transfer) return self::multiply(self::yearCost($fee, $privacy), (string) $years);
        $amount = self::add($fee['transfer_fee'], self::multiply($fee['renewal_fee'], (string) ($years - 1)));
        $amount = self::add($amount, self::multiply($fee['misc_fee'], (string) $years));
        if ((int) $privacy === 1) $amount = self::add($amount, self::multiply($fee['privacy_fee'], (string) $years));
        return $amount;
    }

    /*
     * The add page's registration fee option: initial_fee for the first year plus renewal_fee for each further year,
     * plus misc_fee for every year, plus privacy_fee for every year if privacy is on (a blank Years is priced as 1)
     */
    public static function registrationAmount(array $fee, $privacy, $years)
    {
        $years = max(1, (int) $years);
        $amount = self::add($fee['initial_fee'], self::multiply($fee['renewal_fee'], (string) ($years - 1)));
        $amount = self::add($amount, self::multiply($fee['misc_fee'], (string) $years));
        if ((int) $privacy === 1) $amount = self::add($amount, self::multiply($fee['privacy_fee'], (string) $years));
        return $amount;
    }

    /*
     * The whole years an expiry date moved forward by, for a renewal offer: N = the move in days ÷ 365.25, rounded, from
     * 1 to MAX_YEARS, and the new date must be within DRIFT_DAYS of the old date plus N years. 0 for anything else (a
     * backward move, a correction, or more than MAX_YEARS).
     */
    public static function renewalYears($old, $new)
    {
        if (!self::isRealDate($old) || !self::isRealDate($new) || strcmp($new, $old) <= 0) return 0;
        $years = (int) round(self::daysBetween($old, $new) / 365.25);
        if ($years < 1 || $years > self::MAX_YEARS) return 0;
        return abs(self::daysBetween(self::addYears($old, $years), $new)) <= self::DRIFT_DAYS ? $years : 0;
    }

    /*
     * ===== Shared writes =====
     */

    // A user's default currency as array(id, code), read from user_settings (never the session, which an
    // administrator's Edit User save doesn't update for another signed-in user), or array(0, '') with none
    public static function defaultCurrency(\PDO $pdo, $user_id)
    {
        $stmt = $pdo->prepare("
            SELECT c.id, c.currency
            FROM user_settings AS us
            JOIN currencies AS c ON c.currency = us.default_currency
            WHERE us.user_id = :user_id");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_NUM);
        $stmt->closeCursor();
        return $row === false ? array(0, '') : array((int) $row[0], (string) $row[1]);
    }

    /*
     * Records a row's add ($old null), edit, or delete ($new null) in the Change History, under its domain, with the
     * marketplace names and currency codes read in the caller's transaction
     */
    public static function record(ChangeHistoryOperation $history_op, \PDO $pdo, $domain_id, $row_id, $old, $new)
    {
        $marketplace_ids = array_filter(array((int) ($old['marketplace_id'] ?? 0), (int) ($new['marketplace_id'] ?? 0)));
        $names = $marketplace_ids ? DomainInvesting::marketplaces($pdo) : array();
        $codes = $pdo->query("SELECT id, currency FROM currencies")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $value = function ($row) use ($names, $codes) {
            if ($row === null) return '';
            return self::historyValue($row, $names[(int) $row['marketplace_id']] ?? '', $codes);
        };
        $history_op->record('domain', (int) $domain_id, self::historyField($row_id), $value($old), $value($new));
    }

    /*
     * Books a new row for a domain the caller has locked, inside its transaction and Change History operation (the
     * bulk renewals, the renewal offers, the add page's Purchase, the Sale block, and the CSV importer): writes it, raises
     * the domain's status_revision, and records it. $values are write()'s, already checked, with 'notes' as stored
     * (HTML-escaped). Returns the new row's id.
     */
    public static function book(\PDO $pdo, ChangeHistoryOperation $history_op, $domain_id, array $values, $user_id, $timestamp)
    {
        $values += array('years' => 0, 'method' => 0, 'marketplace_id' => 0, 'paid_through' => self::NOT_SET,
            'offer_id' => 0, 'period_id' => 0, 'notes' => '');
        $id = self::write($pdo, $domain_id, 0, $values, $user_id, $timestamp);
        self::bumpStatusRevision($pdo, $domain_id);
        self::record($history_op, $pdo, $domain_id, $id, null, $values + array('transaction_date' => $values['date']));
        return $id;
    }

    /*
     * The Purchase row that sets Acquired for a new row dated $date (the latest Purchase on or before it, by date, then
     * id), read from rows already locked by the caller, or 0 with none: a new Sale's period_id
     */
    public static function saleLink(array $rows, $date)
    {
        return self::periodAt($rows, $date);
    }

    /*
     * Whether a Sale row just saved (in $rows, the domain's rows after the save) sets a Sold domain's Unknown closing
     * date (section 3.5): its date must fall inside the ownership period it belongs to, and once it's the closing date,
     * make that same Purchase current (both are the latest Purchase on or before its date, by date then id, being the
     * Sale's own period, or none for a Sale with no Purchase), and no other Sale of that period may be dated inside it
     */
    public static function saleSetsClosing(array $rows, array $sale)
    {
        $period = self::periodOf($rows, $sale);
        if (self::periodAt($rows, $sale['date']) !== $period) return false;
        foreach ($rows as $row) {
            if ((int) $row['id'] === (int) $sale['id'] || (int) $row['type'] !== self::TYPE_SALE) continue;
            if (self::periodOf($rows, $row) === $period && self::periodAt($rows, $row['date']) === $period) return false;
        }
        return true;
    }

    /*
     * The "Sale Of" choices for a domain's Sale row: each Purchase row (leaving out $except_id, the row being edited) by
     * its date and amount with its currency code, and its position when two share a date ("second that day"), as
     * array(id => label), in date-then-id order
     */
    public static function saleOfChoices(array $rows, array $codes, $except_id = 0)
    {
        $purchases = array();
        foreach (self::sorted($rows) as $row) {
            if ((int) $row['type'] === self::TYPE_PURCHASE && (int) $row['id'] !== (int) $except_id) $purchases[] = $row;
        }
        $per_day = array();
        foreach ($purchases as $row) $per_day[(string) $row['date']] = ($per_day[(string) $row['date']] ?? 0) + 1;
        $ordinals = array(1 => _('first that day'), 2 => _('second that day'), 3 => _('third that day'));
        $seen = array();
        $choices = array();
        foreach ($purchases as $row) {
            $date = (string) $row['date'];
            $seen[$date] = ($seen[$date] ?? 0) + 1;
            $label = $date . ', ' . trim($row['amount'] . ' ' . ($codes[(int) $row['currency_id']] ?? ''));
            if ($per_day[$date] > 1) {
                /* TRANSLATORS: %d is a purchase's position among the purchases on the same day, such as 4. */
                $label .= ' (' . ($ordinals[$seen[$date]] ?? sprintf(_('number %d that day'), $seen[$date])) . ')';
            }
            $choices[(int) $row['id']] = $label;
        }
        return $choices;
    }

    // The domain's latest Purchase row (by date, then id), or null with none
    public static function latestPurchase(array $rows)
    {
        $latest = null;
        foreach (self::sorted($rows) as $row) {
            if ((int) $row['type'] === self::TYPE_PURCHASE) $latest = $row;
        }
        return $latest;
    }

    /*
     * ===== The add page's Purchase block (section 6.3) =====
     */

    // Only a post with the block's tick box ticked records a Purchase
    const PURCHASE_TICK = 'new_purchase_record';

    // The block's fields, as posted ('' for anything that isn't a string)
    public static function purchaseState(array $post)
    {
        $text = function ($name, $default = '') use ($post) {
            return array_key_exists($name, $post) ? (is_string($post[$name]) ? trim($post[$name]) : '') : $default;
        };
        return array('on' => (int) ($post[self::PURCHASE_TICK] ?? 0) === 1, 'method' => $text('new_purchase_method', (string) self::METHOD_HAND),
            'date' => $text('new_purchase_date'), 'years' => $text('new_purchase_years', '1'),
            'marketplace_id' => $text('new_purchase_marketplace_id', '0'),
            'use_fee' => (int) ($post['new_purchase_use_fee'] ?? 0) === 1, 'amount' => $text('new_purchase_amount'),
            'currency_id' => $text('new_purchase_currency_id'), 'booked' => $text('new_purchase_booked'),
            'drawn' => $text('new_purchase_drawn'), 'booked_currency_id' => $text('new_purchase_booked_currency_id'));
    }

    /*
     * The block's values checked, each mistake marked under its field: a method of the class's own, a real date from
     * EARLIEST_DATE to $today, Years for Hand Registered blank (stored as 0) or 1 to MAX_YEARS, a marketplace that exists
     * (or 0, and always 0 for Hand Registered), "Use the Registrar's Registration Fee" only for Hand Registered, and
     * otherwise an amount above 0 in a currency that exists. A typed booked amount is checked too. Returns array('method',
     * 'date', 'years', 'marketplace_id', 'use_fee', 'amount' ('' with the fee option), 'currency_id' (0 with it),
     * 'booked' ('' for none)), or null when anything is wrong.
     */
    public static function purchaseChecked(Form $form, array $state, $today, array $currency_ids, array $marketplace_ids)
    {
        $ok = true;
        $method = ctype_digit($state['method']) ? (int) $state['method'] : 0;
        if (!isset(self::methods()[$method])) {
            $form->addFieldError('new_purchase_method', _('Choose how the domain was acquired.'));
            $ok = false;
        }
        if (!self::dateInRange($state['date'], $today)) {
            /* TRANSLATORS: %1$s is the earliest date that can be saved, 1985-01-01, and %2$s is today's date. */
            $form->addFieldError('new_purchase_date', sprintf(_('Enter a date from %1$s to %2$s, as YYYY-MM-DD.'), self::EARLIEST_DATE, (string) $today));
            $ok = false;
        }
        $years = 0;
        if ($method === self::METHOD_HAND && $state['years'] !== '') {
            $years = preg_match('/^(10|[1-9])$/', $state['years']) ? (int) $state['years'] : -1;
            if ($years < 1) {
                /* TRANSLATORS: %s is the most years a renewal can pay for, 10. */
                $form->addFieldError('new_purchase_years', sprintf(_('Enter a whole number of years from 1 to %s, or leave it blank.'), self::MAX_YEARS));
                $ok = false;
                $years = 0;
            }
        }
        $marketplace_id = 0;
        if ($method !== self::METHOD_HAND && $state['marketplace_id'] !== '' && $state['marketplace_id'] !== '0') {
            $marketplace_id = ctype_digit($state['marketplace_id']) ? (int) $state['marketplace_id'] : -1;
            if (!in_array($marketplace_id, array_map('intval', $marketplace_ids), true)) {
                $form->addFieldError('new_purchase_marketplace_id', DomainOffers::marketplaceGoneMessage());
                $ok = false;
            }
        }
        // The registration fee tick box counts only for Hand Registered (the form hides it for the other methods, and a
        // hidden tick box is still posted)
        $use_fee = $state['use_fee'] && $method === self::METHOD_HAND;
        $amount = '';
        $currency_id = 0;
        if (!$use_fee) {
            list($error, $amount) = self::parseAmount($state['amount']);
            if ($error !== '') {
                $form->addFieldError('new_purchase_amount', $error);
                $ok = false;
            }
            $currency_id = ctype_digit($state['currency_id']) ? (int) $state['currency_id'] : 0;
            if (!in_array($currency_id, array_map('intval', $currency_ids), true)) {
                $form->addFieldError('new_purchase_currency_id', _('Choose the Currency'));
                $ok = false;
            }
        }
        // A typed booked amount's mistake is returned rather than marked, since the field is ignored when the purchase
        // turns out to be in the user's own currency (the caller marks it otherwise)
        $booked = '';
        $booked_error = '';
        if ($state['booked'] !== '') {
            list($booked_error, $booked) = self::parseAmount($state['booked'], true);
            if ($booked_error !== '') $booked = '';
        }
        if (!$ok) return null;
        return array('method' => $method, 'date' => $state['date'], 'years' => $years, 'marketplace_id' => $marketplace_id,
            'use_fee' => $use_fee, 'amount' => $amount, 'currency_id' => $currency_id, 'booked' => $booked,
            'booked_error' => $booked_error);
    }

    /*
     * The registration fee option's amount and currency for a registrar and TLD (section 6.3): the fee the shared rules
     * give the domain (FeeAssign::itemFee()), priced by registrationAmount() (a blank Years as one year), as array(amount,
     * currency id, currency code, registrar id), or null when there's no fee. Inside a transaction (the add's, under the
     * fee lock), the fee row is read as it is now (see currentRead()).
     */
    public static function purchaseFee(\PDO $pdo, $registrar_id, $tld, $privacy, $years)
    {
        list($fee_id) = FeeAssign::itemFee($pdo, 'domain', array('registrar_id' => (int) $registrar_id, 'tld' => (string) $tld), 0, (int) $privacy);
        if ((int) $fee_id === 0) return null;
        $stmt = $pdo->prepare("
            SELECT f.initial_fee, f.renewal_fee, f.privacy_fee, f.misc_fee, f.currency_id, c.currency
            FROM fees AS f
            JOIN currencies AS c ON c.id = f.currency_id
            WHERE f.id = :fee_id" . self::currentRead($pdo));
        $stmt->bindValue('fee_id', (int) $fee_id, \PDO::PARAM_INT);
        $stmt->execute();
        $fee = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ($fee === false) return null;
        $amount = self::registrationAmount($fee, $privacy, $years);
        // A fee that comes to 0.00 is no fee, since an amount paid is never 0.00 (see parseAmount())
        if (!self::fits($amount) || self::compare($amount, '0') <= 0) return null;
        return array($amount, (int) $fee['currency_id'], (string) $fee['currency'], (int) $registrar_id);
    }

    /*
     * A shared locking read inside a transaction, so a fee is read as it is now (under the caller's locks) rather than
     * from the transaction's earlier snapshot, as FeeAssign::currentRead() does. Outside a transaction, and on SQLite,
     * a plain read is current already.
     */
    protected static function currentRead(\PDO $pdo)
    {
        return $pdo->inTransaction() && $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? "
            LOCK IN SHARE MODE" : '';
    }

    // The "drawn" value the form carries back after an error: the resolved amount, its currency, and the booked currency
    public static function purchaseDrawn($amount, $currency_id, $booked_currency_id)
    {
        return $amount . '|' . (int) $currency_id . '|' . (int) $booked_currency_id;
    }

    public static function registrarMovedMessage()
    {
        return _('The registrar account moved to another registrar while you were adding the domain. Please check the details and save again.');
    }

    public static function purchaseFeeChangedMessage()
    {
        return _("The registrar's fee changed while you were adding the domain, so the purchase amount was worked out again. Check it and save again.");
    }

    public static function noPurchaseFeeMessage()
    {
        return _("There's no registration fee for this registrar and TLD, so enter the amount instead.");
    }

    public static function bookedClearedMessage()
    {
        return _('The purchase amount changed, so the booked amount was cleared. Enter it again, or leave it blank to convert at today\'s rate.');
    }

    /*
     * The block's HTML (js/add-purchase.js opens it while the tick box is ticked, and shows each field only for the methods
     * that use it, and without JavaScript everything shows): the tick box, Method, Date, Years (Hand Registered),
     * Marketplace (not Hand Registered), "Use the Registrar's Registration Fee" (Hand Registered), Amount and Currency, and
     * the booked amount in the user's currency, with the resolved amount it was last drawn with
     */
    public static function purchaseBlockHtml(Form $form, array $state, array $currencies, array $marketplaces, $booked_code, $resolved = '')
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $html = '<div class="domainmod-span-all" data-domainmod-purchase>';
        $html .= $form->showCheckbox(self::PURCHASE_TICK, '1', _('Record a Purchase'), $esc(_('Records what the domain cost in Profit and Loss.')),
            $state['on'] ? '1' : '', '', '');
        $html .= '<div data-domainmod-purchase-fields>';
        $html .= $form->showDropdownTop('new_purchase_method', _('Method'), '', '', '');
        foreach (self::methods() as $value => $label) $html .= $form->showDropdownOption((string) $value, $label, $state['method']);
        $html .= $form->showDropdownBottom('', 'new_purchase_method');
        $html .= $form->showInputText('new_purchase_date', _('Date') . ' (YYYY-MM-DD)', '', $state['date'], '10', '', '', '', '');
        $html .= '<div data-domainmod-purchase-hand>';
        $html .= $form->showInputText('new_purchase_years', _('Years'), $esc(_('Optional. The registry years paid for, from 1 to 10.')), $state['years'], '2', '', '', '', '', '', 'ltr');
        $html .= $form->showCheckbox('new_purchase_use_fee', '1', _("Use the Registrar's Registration Fee"),
            $esc(_("Works out the amount from the registrar's fees for this TLD, in the fee's currency.")), $state['use_fee'] ? '1' : '', '', '');
        $html .= '</div>';
        $html .= '<div data-domainmod-purchase-market>';
        $html .= $form->showDropdownTop('new_purchase_marketplace_id', _('Marketplace'), '', '', '');
        $html .= $form->showDropdownOption('0', _('None'), $state['marketplace_id']);
        foreach ($marketplaces as $marketplace_id => $marketplace_name) {
            $html .= $form->showDropdownOption((string) $marketplace_id, $marketplace_name, $state['marketplace_id']);
        }
        $html .= $form->showDropdownBottom('', 'new_purchase_marketplace_id');
        $html .= '</div>';
        $html .= '<div data-domainmod-purchase-typed>';
        $html .= $form->showInputText('new_purchase_amount', _('Amount'), '', $state['amount'], '15', '', '', '', '', '', 'ltr');
        $html .= $form->showDropdownTop('new_purchase_currency_id', _('Currency'), '', '', '');
        foreach ($currencies as $currency_row) {
            $html .= $form->showDropdownOption((string) $currency_row->id, $currency_row->name . ' (' . $currency_row->currency . ')', $state['currency_id']);
        }
        $html .= $form->showDropdownBottom('', 'new_purchase_currency_id');
        $html .= '</div>';
        $help = self::bookedHelp($booked_code);
        if ($resolved !== '') {
            /* TRANSLATORS: %s is an amount with its currency code, such as 15.00 EUR. */
            $help .= ' ' . sprintf(_('It applies to %s.'), $resolved);
        }
        /* TRANSLATORS: %s is a currency code, such as USD. */
        $html .= $form->showInputText('new_purchase_booked', sprintf(_('Amount in %s'), $booked_code), $esc($help), $state['booked'], '15', '', '', '', '', '', 'ltr');
        $html .= $form->showInputHidden('new_purchase_drawn', $state['drawn']);
        $html .= $form->showInputHidden('new_purchase_booked_currency_id', $state['booked_currency_id'] ?? '');
        $html .= '</div></div>';
        return $html;
    }

    /*
     * ===== Bulk Renew and Fully Renew (section 4) =====
     */

    // The Bulk Updater's one-use token for "Record These Renewals in Profit and Loss" (BulkPreviewTokens' session key)
    const BULK_TOKENS = 'bulk_renewals';

    // Whether the tick box starts ticked (settings.record_renewals, on unless it was turned off)
    public static function recordRenewalsDefault(\PDO $pdo)
    {
        if (!self::isAvailable($pdo)) return false;
        return (int) $pdo->query("SELECT record_renewals FROM settings LIMIT 1")->fetchColumn() === 1;
    }

    // A Renew For term as submitted: 1 to 10 for one of the dropdown's own values ("1" to "10"), otherwise 0
    public static function bulkTerm($raw)
    {
        return is_string($raw) && preg_match('/^(10|[1-9])$/', $raw) ? (int) $raw : 0;
    }

    public static function bulkTermMessage()
    {
        // TRANSLATORS: %s is a number of years
        return sprintf(ngettext('Please choose a term of 1 to %s year.', 'Please choose a term of 1 to %s years.', self::MAX_YEARS), self::MAX_YEARS);
    }

    public static function bulkUsedMessage()
    {
        return _('This form was already used.');
    }

    /*
     * Runs $work (a batch of rate lookups) under one overall time limit, Conversion::BUDGET_SECONDS from now or a sooner
     * deadline the caller has set, which also cuts short a lookup in progress, and puts the caller's deadline back
     * afterwards, as Conversion::withBudget() does. A lookup the limit stops has no rate.
     */
    public static function withRateBudget(callable $work)
    {
        $caller_deadline = HttpClient::getDeadline();
        $deadline = microtime(true) + Conversion::BUDGET_SECONDS;
        if ($caller_deadline !== null && $caller_deadline < $deadline) $deadline = $caller_deadline;
        try {
            HttpClient::setDeadline($deadline);
            return $work();
        } finally {
            if ($caller_deadline === null) {
                HttpClient::clearDeadline();
            } else {
                HttpClient::setDeadline($caller_deadline);
            }
        }
    }

    // The rates a bulk renewal will need, fetched before its transaction: one per fee currency of the listed domains
    // (as read then), into the booked currency, as array(currency id => rate or null), under one time limit
    public static function bulkRates(\PDO $pdo, array $domain_names, $booked_code)
    {
        return self::withRateBudget(function () use ($pdo, $domain_names, $booked_code) {
            return self::bulkRatesNow($pdo, $domain_names, $booked_code);
        });
    }

    protected static function bulkRatesNow(\PDO $pdo, array $domain_names, $booked_code)
    {
        $rates = array();
        if (!$domain_names) return $rates;
        foreach (array_chunk(array_values($domain_names), 1000) as $names) {
            $stmt = $pdo->prepare("
                SELECT DISTINCT c.id, c.currency
                FROM domains AS d
                JOIN fees AS f ON f.id = d.fee_id
                JOIN currencies AS c ON c.id = f.currency_id
                WHERE d.domain IN (" . implode(', ', array_fill(0, count($names), '?')) . ")");
            $stmt->execute($names);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (array_key_exists((int) $row['id'], $rates)) continue;
                $rates[(int) $row['id']] = (string) $row['currency'] === (string) $booked_code ? '1'
                    : self::fetchRate((string) $row['currency'], (string) $booked_code);
            }
            $stmt->closeCursor();
        }
        return $rates;
    }

    // Whether a new expiry date can be stored (DATE ends at 9999-12-31)
    public static function expiryFits($new_expiry)
    {
        return preg_match('/^([0-9]+)-/', (string) $new_expiry, $parts) && (int) $parts[1] <= 9999;
    }

    public static function expiryTooLateMessage()
    {
        return _('Its new expiry date would be past 9999-12-31.');
    }

    /*
     * One domain's Renewal row from a bulk renewal, under its lock and the fee-change lock, in the action's transaction
     * and Change History operation: $domain is the domain as read under its lock before the update (id, active,
     * expiry_date, fee_id, privacy). Returns '' when the row was written, or why it wasn't (each listed in the result).
     */
    public static function bulkRenewal(\PDO $pdo, ChangeHistoryOperation $history_op, array $domain, $new_expiry, $years,
                                       array $rates, array $booked, $user_id, $today, $timestamp)
    {
        if (!self::isRealDate((string) $domain['expiry_date'])) return _("Its expiry date isn't a valid date.");
        // 1970-01-01 is the database's unset date, not a date a renewal can be paid from
        if ((string) $domain['expiry_date'] === DomainInvesting::NOT_SET) return _("Its expiry date isn't set.");
        if ((int) $domain['active'] === self::STATUS_SOLD) return _('It was marked as sold, so no renewal was recorded.');
        $stmt = $pdo->prepare("
            SELECT renewal_fee, misc_fee, privacy_fee, currency_id
            FROM fees
            WHERE id = :fee_id" . self::currentRead($pdo));
        $stmt->bindValue('fee_id', (int) $domain['fee_id'], \PDO::PARAM_INT);
        $stmt->execute();
        $fee = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ((int) $domain['fee_id'] === 0 || $fee === false) return _('It has no fee.');
        $amount = self::renewalAmount($fee, $domain['privacy'], $years);
        if (self::isZero($amount) || self::compare($amount, '0') < 0) return _('Its fees come to 0.00.');
        if (!self::fits($amount)) return _("Its fee is too large to record as a renewal.");

        $rows = self::rowsForDomain($pdo, $domain['id'], 'update');
        if (self::paidThroughTaken($pdo, $domain['id'], $new_expiry, $today)) {
            return _('A renewal to this expiry date was already recorded.');
        }
        if (self::recentRenewal($rows, $today, array(self::TYPE_RENEWAL, self::TYPE_TRANSFER), true) !== null) {
            // TRANSLATORS: %s is a number of days
            return sprintf(ngettext("A renewal was entered in the last %s day. If this is a second payment, use Add Entry on the domain's page.",
                "A renewal was entered in the last %s days. If this is a second payment, use Add Entry on the domain's page.", self::RECENT_DAYS), self::RECENT_DAYS);
        }

        list($booked_id, $booked_code) = $booked;
        if ((int) $fee['currency_id'] === (int) $booked_id) {
            $booked_amount = $amount;
        } else {
            $booked_amount = self::bookedFromRate($pdo, $amount, $rates[(int) $fee['currency_id']] ?? null);
            if ($booked_amount === null) {
                /* TRANSLATORS: %s is a currency code, such as USD. */
                return sprintf(_('No conversion rate into %s could be found.'), (string) $booked_code);
            }
        }

        self::book($pdo, $history_op, $domain['id'], array('type' => self::TYPE_RENEWAL, 'date' => (string) $today,
            'amount' => $amount, 'currency_id' => (int) $fee['currency_id'], 'booked_amount' => $booked_amount,
            'booked_currency_id' => (int) $booked_id, 'years' => (int) $years, 'source' => self::SOURCE_AT_FEE,
            'paid_through' => (string) $new_expiry), $user_id, $timestamp);
        return '';
    }

    /*
     * ===== The edit page's Profit and Loss section =====
     */

    /*
     * One domain's rows converted for a viewer (viewerSql()), newest first, with each row's marketplace name and
     * currency code, and the viewer's currency as array(id, code, symbol, order, space)
     */
    public static function viewerRows(\PDO $pdo, $domain_id, $user_id)
    {
        list($currency_id) = self::defaultCurrency($pdo, $user_id);
        $stmt = $pdo->prepare("
            SELECT " . self::figureColumns('t') . ", t.notes, t.revision, c.currency, c.symbol, c.symbol_order, c.symbol_space,
                m.`name` AS marketplace, "
                . self::viewerSql('t', 'cc', $currency_id) . "
            FROM domain_transactions AS t
            LEFT JOIN currencies AS c ON c.id = t.currency_id
            LEFT JOIN marketplaces AS m ON m.id = t.marketplace_id" . self::viewerJoin('t', 'cc', $user_id) . "
            WHERE t.domain_id = :domain_id
            ORDER BY t.transaction_date DESC, t.id DESC");
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $stmt = $pdo->prepare("
            SELECT id, currency, symbol, symbol_order, symbol_space
            FROM currencies
            WHERE id = :id");
        $stmt->bindValue('id', (int) $currency_id, \PDO::PARAM_INT);
        $stmt->execute();
        $viewer = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return array($rows, $viewer === false ? null : $viewer);
    }

    /*
     * The edit page's Profit and Loss section (its body, for Layout::formSection()): the domain's rows in a dense table,
     * newest first (date, type, amount in the currency paid, marketplace, and source), then its Costs, Income, and
     * Profit or Loss in the viewer's currency, and any Incomplete reasons, or a line saying there are none yet. Display
     * only, never part of the page's Save. Users who can change data ($can_change) get Add Entry and a link on each
     * row's date. $generation is the restore generation the links carry.
     */
    public static function editSection(\PDO $pdo, Layout $layout, $domain_id, $user_id, $today, $can_change, $generation)
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $stmt = $pdo->prepare("
            SELECT active, status_date, insert_time, expiry_date
            FROM domains
            WHERE id = :id");
        $stmt->bindValue('id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $domain = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ($domain === false) return '';
        list($rows, $viewer) = self::viewerRows($pdo, $domain_id, $user_id);
        $currency = new Currency();
        $unsanitize = new Unsanitize();
        $html = '';
        $add_link = 'ledger.php?' . http_build_query(array('did' => (int) $domain_id, 'gen' => (string) $generation));
        if (!$rows) {
            $html .= '<p class="domainmod-span-all mb-3">' . $esc(_('No entries yet.')) . '</p>';
        } else {
            $types = self::types();
            $sources = self::sources();
            $html .= '<div class="domainmod-span-all mb-3"><div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="'
                . $esc(_('Profit and Loss Entries')) . '"><table class="table domainmod-dense-table domainmod-table-start"><thead><tr>'
                . '<th scope="col">' . $esc(_('Date')) . '</th><th scope="col">' . $esc(_('Type')) . '</th>'
                . '<th scope="col">' . $esc(_('Amount')) . '</th><th scope="col">' . $esc(_('Marketplace')) . '</th>'
                . '<th scope="col">' . $esc(_('Source')) . '</th></tr></thead><tbody>';
            foreach ($rows as $row) {
                $date = $esc($row['date']);
                if ($can_change) {
                    $date = '<a href="ledger.php?' . $esc(http_build_query(array('did' => (int) $domain_id, 'id' => (int) $row['id'],
                        'gen' => (string) $generation))) . '">' . $date . '</a>';
                }
                $marketplace = (int) $row['marketplace_id'] === 0 ? '-'
                    : ($row['marketplace'] === null ? '-' : '<bdi>' . $esc($unsanitize->text($row['marketplace'])) . '</bdi>');
                $html .= '<tr><td>' . $date . '</td><td>' . $esc($types[(int) $row['type']] ?? '') . '</td><td dir="ltr">'
                    . ($row['currency'] === null ? $esc($row['amount'])
                        : $esc($currency->formatDecimal((string) $row['amount'], html_entity_decode((string) $row['symbol'], ENT_QUOTES, 'UTF-8'),
                            $row['symbol_order'], $row['symbol_space']) . ' ' . $row['currency'])) . '</td><td>' . $marketplace . '</td><td>'
                    . $esc($sources[(int) $row['source']] ?? '') . '</td></tr>';
            }
            $html .= '</tbody></table></div></div>';
        }

        $figures = self::figures(array('active' => $domain['active'], 'status_date' => $domain['status_date'],
            'added' => $domain['insert_time']), $rows, $today);
        $money = function ($amount) use ($currency, $viewer, $esc) {
            if ($viewer === null) return $esc($amount);
            return $esc($currency->formatDecimal($amount, html_entity_decode((string) $viewer['symbol'], ENT_QUOTES, 'UTF-8'),
                $viewer['symbol_order'], $viewer['symbol_space']) . ' ' . $viewer['currency']);
        };
        $line = function ($label, $value) use ($esc) {
            return '<div><strong>' . $esc($label) . ':</strong> ' . $value . '</div>';
        };
        if ($rows) {
            $html .= '<div class="domainmod-span-all mb-3">' . $line(_('Costs'), $money($figures['costs']))
                . $line(_('Income'), $money($figures['income'])) . $line(_('Profit or Loss'), $money($figures['profit']));
            $labels = self::incompleteReasons();
            if ($figures['reasons']) {
                $html .= $line(_('Incomplete'), $esc(implode(', ', array_map(function ($reason) use ($labels) {
                    return $labels[$reason];
                }, $figures['reasons']))));
            }
            if ($figures['sale_not_sold']) $html .= '<div>' . $esc(_('A sale is recorded, but the domain isn\'t marked Sold.')) . '</div>';
            $html .= '</div>';
        }
        // A Sold domain without a recorded sale says so, with a way to add it
        if ($figures['sold'] && !$figures['recorded_sale']) {
            $html .= '<div class="domainmod-span-all mb-3">' . $esc(_('No sale recorded.'))
                . ($can_change ? ' <a href="' . $esc($add_link . '&type=' . self::TYPE_SALE) . '">' . $esc(_('Add the sale')) . '</a>' : '') . '</div>';
        }
        if ($can_change) {
            $html .= '<div class="domainmod-span-all mb-3">' . $layout->linkButton($add_link, _('Add Entry'), 'outline-secondary', 'bi-plus-lg') . '</div>';
        }
        return $html;
    }

    /*
     * ===== The Sale block (section 6.4) =====
     */

    // The block's marker: only a Save that posts it can book a sale
    const SALE_MARKER = 'new_sale_shown';

    // $percent per cent of $amount, rounded half away from zero to cents
    public static function percentOf($amount, $percent)
    {
        return (string) self::divide(self::multiplyExact($amount, $percent), '100', 2);
    }

    // The block's fields, as posted
    public static function saleState(array $post)
    {
        $text = function ($value) {
            return is_string($value) ? trim($value) : '';
        };
        return array('date' => $text($post['new_sale_date'] ?? ''), 'price' => $text($post['new_sale_price'] ?? ''),
            'price_currency_id' => $text($post['new_sale_price_currency_id'] ?? ''), 'marketplace_id' => $text($post['new_sale_marketplace_id'] ?? ''),
            'fee' => $text($post['new_sale_fee'] ?? ''), 'fee_kind' => $text($post['new_sale_fee_kind'] ?? 'amount'),
            'booked' => $text($post['new_sale_booked'] ?? ''), 'fee_booked' => $text($post['new_sale_fee_booked'] ?? ''),
            'booked_currency_id' => $text($post['new_sale_booked_currency_id'] ?? ''),
            'offer_id' => $text($post['new_sale_offer_id'] ?? ''), 'offer_revision' => $text($post['new_sale_offer_revision'] ?? ''),
            'status_revision' => $text($post['new_sale_status_revision'] ?? ''), 'generation' => $text($post['new_sale_generation'] ?? ''));
    }

    /*
     * The block's values checked, each mistake marked under its field: a real Sale Date from EARLIEST_DATE to $today, an
     * optional Sale Price above 0, a currency and marketplace that exist, and an optional Sale Fee, an amount or a
     * percentage (above 0, at most 100, two decimals) that needs a valid Sale Price. Returns array('date', 'price' (''
     * for none), 'currency_id', 'marketplace_id', 'fee' (the amount, '' for none), 'percent' ('' for an amount),
     * 'booked' and 'fee_booked' (as typed, '' for none)), or null when anything is wrong.
     */
    public static function saleChecked(Form $form, array $state, $today, array $currency_ids, array $marketplace_ids)
    {
        $ok = true;
        // A blank price and fee record nothing, so their date and marketplace aren't checked
        $recorded = $state['price'] !== '' || $state['fee'] !== '';
        if ($recorded && !self::dateInRange($state['date'], $today)) {
            /* TRANSLATORS: %1$s is the earliest date that can be saved, 1985-01-01, and %2$s is today's date. */
            $form->addFieldError('new_sale_date', sprintf(_('Enter a date from %1$s to %2$s, as YYYY-MM-DD.'), self::EARLIEST_DATE, (string) $today));
            $ok = false;
        }
        $price = '';
        if ($state['price'] !== '') {
            list($error, $price) = self::parseAmount($state['price']);
            if ($error !== '') {
                $form->addFieldError('new_sale_price', $error);
                $ok = false;
                $price = '';
            }
        }
        $currency_id = ctype_digit($state['price_currency_id']) ? (int) $state['price_currency_id'] : 0;
        if (!in_array($currency_id, array_map('intval', $currency_ids), true)) {
            $form->addFieldError('new_sale_price_currency_id', _('Choose the Currency'));
            $ok = false;
        }
        $marketplace_id = ctype_digit($state['marketplace_id']) ? (int) $state['marketplace_id'] : ($state['marketplace_id'] === '' ? 0 : -1);
        if ($recorded && $marketplace_id !== 0 && !in_array($marketplace_id, array_map('intval', $marketplace_ids), true)) {
            $form->addFieldError('new_sale_marketplace_id', DomainOffers::marketplaceGoneMessage());
            $ok = false;
        }
        $fee = '';
        $percent = '';
        if ($state['fee'] !== '') {
            if ($state['fee_kind'] === 'percent') {
                $parsed = self::amount($state['fee']);
                if (!preg_match('/^[0-9]+(\.[0-9]{1,2})?$/', $state['fee']) || self::isZero($parsed) || self::compare($parsed, '100') > 0) {
                    $form->addFieldError('new_sale_fee', _('Enter a percentage greater than 0 and at most 100, with up to two decimal places.'));
                    $ok = false;
                } elseif ($price === '') {
                    $form->addFieldError('new_sale_fee', _('A percentage Sale Fee needs a Sale Price.'));
                    $ok = false;
                } else {
                    $percent = $parsed;
                    $fee = self::percentOf($price, $percent);
                    if (self::isZero($fee)) $fee = '';
                }
            } else {
                list($error, $fee) = self::parseAmount($state['fee']);
                if ($error !== '') {
                    $form->addFieldError('new_sale_fee', $error);
                    $ok = false;
                    $fee = '';
                }
            }
        }
        // The booked amounts, unless the sale is in the currency the form showed them in (the fields are hidden then)
        $booked_shown = (string) $currency_id !== (string) ($state['booked_currency_id'] ?? '');
        foreach (array('booked' => 'new_sale_booked', 'fee_booked' => 'new_sale_fee_booked') as $key => $field) {
            if ($state[$key] === '' || !$booked_shown) continue;
            list($error) = self::parseAmount($state[$key], true);
            if ($error !== '') {
                $form->addFieldError($field, $error);
                $ok = false;
            }
        }
        if (!$ok) return null;
        return array('date' => $state['date'], 'price' => $price, 'currency_id' => $currency_id, 'marketplace_id' => $marketplace_id,
            'fee' => $fee, 'percent' => $percent, 'booked' => $state['booked'] === '' || !$booked_shown ? '' : self::amount($state['booked']),
            'fee_booked' => $state['fee_booked'] === '' || !$booked_shown ? '' : self::amount($state['fee_booked']));
    }

    /*
     * The block's bookings (section 5), worked out before the Save's transaction: array(sale booked, fee booked), each
     * null when its row isn't booked (no price or fee) and false when it needs a typed figure (no rate). The same
     * currency books the amount itself, a typed figure is used as typed, a percentage fee's empty field is that
     * percentage of the Sale's booking, and otherwise a rate is fetched for the pair.
     */
    public static function saleBookings(\PDO $pdo, array $sale, $booked_currency_id, array $codes)
    {
        $same = (int) $sale['currency_id'] === (int) $booked_currency_id;
        $rate = false;
        $rate_for = function () use (&$rate, $sale, $booked_currency_id, $codes) {
            if ($rate === false) $rate = self::fetchRate($codes[(int) $sale['currency_id']] ?? '', $codes[(int) $booked_currency_id] ?? '');
            return $rate;
        };
        $sale_booked = null;
        if ($sale['price'] !== '') {
            if ($same) {
                $sale_booked = $sale['price'];
            } elseif ($sale['booked'] !== '') {
                $sale_booked = $sale['booked'];
            } else {
                $sale_booked = self::bookedFromRate($pdo, $sale['price'], $rate_for()) ?? false;
            }
        }
        $fee_booked = null;
        if ($sale['fee'] !== '') {
            if ($same) {
                $fee_booked = $sale['fee'];
            } elseif ($sale['fee_booked'] !== '') {
                $fee_booked = $sale['fee_booked'];
            } elseif ($sale['percent'] !== '' && is_string($sale_booked)) {
                $fee_booked = self::percentOf($sale_booked, $sale['percent']);
            } else {
                $fee_booked = self::bookedFromRate($pdo, $sale['fee'], $rate_for()) ?? false;
            }
        }
        return array($sale_booked, $fee_booked);
    }

    /*
     * Why an accepted offer can't fill in or book the Sale block, under the domain's lock when $lock ('' when it can):
     * it must belong to the domain, be an Offer (never an Inquiry), still be Accepted, be dated on or after the domain's
     * latest Purchase row, not be any ledger row's offer_id already, and, when $revision is given, still have that revision
     */
    public static function saleOfferProblem(\PDO $pdo, $domain_id, $offer_id, $revision = null, $lock = false)
    {
        $offer = $lock ? DomainOffers::lockOffer($pdo, $domain_id, $offer_id) : DomainOffers::offer($pdo, $domain_id, $offer_id);
        if ($offer === null || (int) $offer['kind'] !== DomainOffers::KIND_OFFER
            || (int) $offer['outcome'] !== DomainOffers::OUTCOME_ACCEPTED) {
            return 'offer';
        }
        if ($revision !== null && (string) $offer['revision'] !== (string) $revision) return 'offer';
        $latest = self::latestPurchase(self::rowsForDomain($pdo, $domain_id, $lock ? 'share' : ''));
        if ($latest !== null && strcmp((string) $offer['offer_date'], (string) $latest['date']) < 0) return 'offer';
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM domain_transactions
            WHERE domain_id = :domain_id
              AND offer_id = :offer_id" . ($lock ? "
            LOCK IN SHARE MODE" : ''));
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->bindValue('offer_id', (int) $offer_id, \PDO::PARAM_INT);
        $stmt->execute();
        $used = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();
        return $used ? 'offer' : '';
    }

    /*
     * The ids of the offers among $offers (one domain's offer rows, each with id, kind, outcome, and offer_date) that
     * saleOfferProblem() would pass without a revision or lock, read with two queries for the whole list, for the edit
     * page's Offers table
     */
    public static function saleOfferIds(\PDO $pdo, $domain_id, array $offers)
    {
        $candidates = array();
        foreach ($offers as $offer) {
            $offer = (array) $offer;
            if ((int) $offer['kind'] !== DomainOffers::KIND_OFFER || (int) $offer['outcome'] !== DomainOffers::OUTCOME_ACCEPTED) continue;
            $candidates[(int) $offer['id']] = (string) $offer['offer_date'];
        }
        if (!$candidates) return array();
        $latest = self::latestPurchase(self::rowsForDomain($pdo, $domain_id));
        $stmt = $pdo->prepare("
            SELECT DISTINCT offer_id
            FROM domain_transactions
            WHERE domain_id = ?
              AND offer_id IN (" . implode(', ', array_fill(0, count($candidates), '?')) . ")");
        $stmt->execute(array_merge(array((int) $domain_id), array_keys($candidates)));
        $used = array_flip(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
        $stmt->closeCursor();
        $ids = array();
        foreach ($candidates as $id => $offer_date) {
            if (isset($used[$id]) || ($latest !== null && strcmp($offer_date, (string) $latest['date']) < 0)) continue;
            $ids[] = $id;
        }
        return $ids;
    }

    /*
     * The block's HTML (shown by js/ledger-sale.js while Sold is chosen for a domain that isn't Sold, and always without
     * JavaScript): Sale Date, Sale Price, Currency, Marketplace, Sale Fee (an amount or a percentage), and the two booked
     * amounts (each shown while the currency isn't the booked one), with its hidden fields. $offer, when it was opened
     * from an accepted offer, fills it in and shows the offer's dates.
     */
    public static function saleBlockHtml(Form $form, array $state, array $currencies, array $marketplaces, $booked_currency_id,
                                         $booked_code, $status_revision, $generation, $offer = null, $same_day = false)
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $html = '<div class="domainmod-span-all" data-domainmod-sale-block data-domainmod-booked-currency="' . $esc((string) $booked_currency_id) . '">';
        $html .= '<h3 class="h6">' . $esc(_('Sale')) . '</h3>';
        $html .= '<p>' . $esc(_('Record the sale now, or leave the price blank to change only the status.')) . '</p>';
        if ($offer !== null) {
            /* TRANSLATORS: %1$s is the date an offer was made and %2$s the date it was accepted. */
            $html .= '<p>' . $esc(sprintf(_('From the offer made on %1$s and accepted on %2$s. Set the Sale Date to the day it was paid.'),
                $offer['offer_date'], $offer['outcome_date'])) . '</p>';
            if ($same_day) {
                $html .= '<p>' . $esc(_("This offer is dated the same day as the domain's latest purchase. Check that it's for this purchase before saving.")) . '</p>';
            }
        }
        $html .= $form->showInputText('new_sale_date', _('Sale Date') . ' (YYYY-MM-DD)', '', $state['date'], '10', '', '', '', '');
        $html .= $form->showInputText('new_sale_price', _('Sale Price'), '', $state['price'], '15', '', '', '', '', '', 'ltr');
        $html .= $form->showDropdownTop('new_sale_price_currency_id', _('Currency'), $esc(_('Used for the price and the fee.')), '', '');
        // (read as saleChecked() reads it, and a currency that's missing or isn't in the list, such as one deleted since,
        // is never replaced by the first one unasked)
        $chosen = ctype_digit((string) $state['price_currency_id']) ? (int) $state['price_currency_id'] : 0;
        if (!in_array($chosen, array_map('intval', array_column($currencies, 'id')), true)) {
            $html .= $form->showDropdownOption('', _('Choose the Currency'), '');
        }
        foreach ($currencies as $currency_row) {
            $html .= $form->showDropdownOption((string) $currency_row->id, $currency_row->name . ' (' . $currency_row->currency . ')', (string) $chosen);
        }
        $html .= $form->showDropdownBottom('', 'new_sale_price_currency_id');
        $html .= $form->showDropdownTop('new_sale_marketplace_id', _('Marketplace'), '', '', '');
        $html .= $form->showDropdownOption('0', _('None'), $state['marketplace_id']);
        foreach ($marketplaces as $marketplace_id => $marketplace_name) {
            $html .= $form->showDropdownOption((string) $marketplace_id, $marketplace_name, $state['marketplace_id']);
        }
        $html .= $form->showDropdownBottom('', 'new_sale_marketplace_id');
        $html .= $form->showInputText('new_sale_fee', _('Sale Fee'), $esc(_('The commission or other fee taken from the sale.')), $state['fee'], '15', '', '', '', '', '', 'ltr');
        $html .= $form->showDropdownTop('new_sale_fee_kind', _('Sale Fee Is'), '', '', '');
        $html .= $form->showDropdownOption('amount', _('An Amount'), $state['fee_kind']);
        $html .= $form->showDropdownOption('percent', _('A Percentage of the Sale Price'), $state['fee_kind']);
        $html .= $form->showDropdownBottom('', 'new_sale_fee_kind');
        $html .= '<div data-domainmod-sale-booked>';
        /* TRANSLATORS: %s is a currency code, such as USD. */
        $html .= $form->showInputText('new_sale_booked', sprintf(_('Sale Price in %s'), $booked_code), $esc(self::bookedHelp($booked_code)),
            $state['booked'], '15', '', '', '', '', '', 'ltr');
        /* TRANSLATORS: %s is a currency code, such as USD. */
        $html .= $form->showInputText('new_sale_fee_booked', sprintf(_('Sale Fee in %s'), $booked_code),
            $esc(_('For a percentage fee, leave it blank to use the same percentage of the sale price above.')), $state['fee_booked'], '15', '', '', '', '', '', 'ltr');
        $html .= '</div>';
        $html .= $form->showInputHidden('new_sale_booked_currency_id', (string) $booked_currency_id);
        $html .= $form->showInputHidden('new_sale_offer_id', $state['offer_id']);
        $html .= $form->showInputHidden('new_sale_offer_revision', $state['offer_revision']);
        $html .= $form->showInputHidden('new_sale_status_revision', (string) $status_revision);
        $html .= $form->showInputHidden('new_sale_generation', (string) $generation);
        $html .= $form->showInputHidden(self::SALE_MARKER, '1');
        return $html . '</div>';
    }

    /*
     * ===== Renewal offers (section 4) =====
     */

    // The message for a renewal offer that can't be recorded anymore
    public static function renewalGoneMessage()
    {
        return _("This renewal can't be recorded from here anymore. Use Add Entry to record it.");
    }

    // The message for an edit that would book the same renewal twice
    public static function paidThroughMessage()
    {
        return _('Another renewal in the same ownership period already paid through that date, so nothing was saved.');
    }

    // The message for a booked amount typed for a currency the form no longer books in
    public static function bookedRelabelledMessage()
    {
        return _('Your default currency changed after this form was opened, so the booked amount was cleared. Enter it again in the currency shown, or leave it blank to convert it.');
    }

    // The message for a booking with no rate, naming the booked currency
    public static function noRateMessage($code)
    {
        /* TRANSLATORS: %s is a currency code, such as USD. */
        return sprintf(_('No conversion rate into %1$s could be found, so enter the amount in %1$s.'), (string) $code);
    }

    // The booked amount field's help text, naming its currency
    public static function bookedHelp($code)
    {
        /* TRANSLATORS: %s is a currency code, such as USD. */
        return sprintf(_("What was paid or received in %s. Leave it blank to convert at today's rate, which is used whatever the entry's date."), (string) $code);
    }

    // The success message for a recorded renewal offer
    public static function renewalRecordedMessage(array $offer)
    {
        $years = (int) $offer['years'];
        if ((int) $offer['type'] === self::TYPE_TRANSFER) {
            /* TRANSLATORS: %s is a number of years. */
            return sprintf(ngettext('%s-year transfer recorded', '%s-year transfer recorded', $years), $years);
        }
        /* TRANSLATORS: %s is a number of years. */
        return sprintf(ngettext('%s-year renewal recorded', '%s-year renewal recorded', $years), $years);
    }

    /*
     * A renewal offer worked out from a write that moved a domain's expiry date, inside that write's transaction, under
     * the domain's lock, after the write: $before has the expiry date and registrar_id read under the lock before the
     * write, and $after the domain as the write saved it (id, expiry_date, registrar_id, account_id, fee_id, privacy,
     * active). Returns array(offer, note): the offer to keep in the session (null with none) and a note for the message
     * ('' with nothing to say). Never made in demo mode. With $fee_locked (the write already read the domain's fee as a
     * locking read, through FeeAssign::itemFee()), the fee is read as it is now (see currentRead()). Otherwise it's a
     * plain read, so a write that never locked the fee (a Refresh that leaves the privacy alone) takes no new fee lock
     * after its domain lock, which a fee delete takes in the other order.
     */
    public static function makeRenewalOffer(\PDO $pdo, array $before, array $after, $user_id, $today, $fee_locked = false)
    {
        if (defined('DEMO_INSTALLATION') && DEMO_INSTALLATION) return array(null, '');
        if (!self::isAvailable($pdo)) return array(null, '');
        $years = self::renewalYears((string) $before['expiry_date'], (string) $after['expiry_date']);
        if ($years === 0 || self::isClosed($after['active']) || (int) $after['fee_id'] === 0) return array(null, '');

        $stmt = $pdo->prepare("
            SELECT f.initial_fee, f.renewal_fee, f.transfer_fee, f.privacy_fee, f.misc_fee, f.currency_id, c.currency,
                c.symbol, c.symbol_order, c.symbol_space
            FROM fees AS f
            JOIN currencies AS c ON c.id = f.currency_id
            WHERE f.id = :fee_id" . ($fee_locked ? self::currentRead($pdo) : ''));
        $stmt->bindValue('fee_id', (int) $after['fee_id'], \PDO::PARAM_INT);
        $stmt->execute();
        $fee = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ($fee === false) return array(null, '');

        $transfer = (int) $before['registrar_id'] !== (int) $after['registrar_id'];
        $amount = self::renewalAmount($fee, $after['privacy'], $years, $transfer);
        if (self::isZero($amount) || self::compare($amount, '0') < 0) {
            return array(null, _("The domain's fee comes to nothing, so there's no renewal to record."));
        }
        if (!self::fits($amount)) return array(null, _("The domain's fee is too large to record as a renewal."));

        list($booked_id, $booked_code) = self::defaultCurrency($pdo, $user_id);
        if ($booked_id === 0) return array(null, '');

        $stmt = $pdo->prepare("
            SELECT status_revision
            FROM domains
            WHERE id = :id");
        $stmt->bindValue('id', (int) $after['id'], \PDO::PARAM_INT);
        $stmt->execute();
        $status_revision = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        $rows = self::rowsForDomain($pdo, $after['id']);
        $type = $transfer ? self::TYPE_TRANSFER : self::TYPE_RENEWAL;
        $recent = self::recentRenewal($rows, $today, array($type));

        $offer = array('domain_id' => (int) $after['id'], 'status_revision' => $status_revision,
            'registrar_id' => (int) $after['registrar_id'], 'account_id' => (int) $after['account_id'], 'type' => $type,
            'years' => $years, 'old_expiry' => (string) $before['expiry_date'], 'new_expiry' => (string) $after['expiry_date'],
            'amount' => $amount, 'currency_id' => (int) $fee['currency_id'], 'currency_code' => (string) $fee['currency'],
            'symbol' => (string) $fee['symbol'], 'symbol_order' => (string) $fee['symbol_order'],
            'symbol_space' => (string) $fee['symbol_space'], 'booked_currency_id' => $booked_id,
            'booked_currency_code' => $booked_code, 'acquire_id' => self::periodAt($rows, $today), 'date' => (string) $today,
            'generation' => (string) RestoreGeneration::current(), 'recent' => $recent !== null ? (string) $recent['date'] : '');
        return array($offer, '');
    }

    /*
     * Keeps an offer in the session under a one-use token (BulkPreviewTokens, OFFER_TOKENS), replacing the domain's
     * earlier one, and returns the token
     */
    public static function keepRenewalOffer(array &$session, $user_id, array $offer)
    {
        foreach ((array) ($session[self::OFFER_TOKENS] ?? array()) as $token => $kept) {
            if (is_array($kept) && (int) ($kept['domain_id'] ?? 0) === (int) $offer['domain_id']) unset($session[self::OFFER_TOKENS][$token]);
        }
        return BulkPreviewTokens::saveToken($session, self::OFFER_TOKENS, $user_id, $offer, time());
    }

    /*
     * The offer's message, with its button: a small POST form to domains/ledger.php carrying only the CSRF field, the
     * domain, and the token. The button names the type, the years, and the amount ("Record a 3-Year Renewal at
     * $389.97"), and after a recent row of the same type, the message names it and the button reads "Record Another ...".
     */
    public static function offerHtml($token, array $offer)
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $years = (int) $offer['years'];
        $amount = (new Currency())->format($offer['amount'], $offer['symbol'], $offer['symbol_order'], $offer['symbol_space']);
        $transfer = (int) $offer['type'] === self::TYPE_TRANSFER;
        if ($offer['recent'] !== '') {
            $label = $transfer
                /* TRANSLATORS: %1$s is a number of years and %2$s an amount, such as $12.99. */
                ? sprintf(ngettext('Record Another %1$s-Year Transfer at %2$s', 'Record Another %1$s-Year Transfer at %2$s', $years), $years, $amount)
                /* TRANSLATORS: %1$s is a number of years and %2$s an amount, such as $12.99. */
                : sprintf(ngettext('Record Another %1$s-Year Renewal at %2$s', 'Record Another %1$s-Year Renewal at %2$s', $years), $years, $amount);
            /* TRANSLATORS: %s is a date, such as 2026-11-02. */
            $note = sprintf($transfer ? _('A transfer was already recorded on %s.') : _('A renewal was already recorded on %s.'), $offer['recent']);
        } else {
            $label = $transfer
                /* TRANSLATORS: %1$s is a number of years and %2$s an amount, such as $12.99. */
                ? sprintf(ngettext('Record a %1$s-Year Transfer at %2$s', 'Record a %1$s-Year Transfer at %2$s', $years), $years, $amount)
                /* TRANSLATORS: %1$s is a number of years and %2$s an amount, such as $12.99. */
                : sprintf(ngettext('Record a %1$s-Year Renewal at %2$s', 'Record a %1$s-Year Renewal at %2$s', $years), $years, $amount);
            $note = '';
        }
        return ($note !== '' ? $esc($note) . ' ' : '') . '<form method="post" action="' . $esc(WEB_ROOT . '/domains/ledger.php')
            . '" class="d-inline">' . (new Form())->showCsrfField() . '<input type="hidden" name="did" value="'
            . (int) $offer['domain_id'] . '"><input type="hidden" name="renewal" value="' . $esc($token)
            . '"><button type="submit" class="btn btn-sm btn-outline-secondary">' . $esc($label) . '</button></form>';
    }

    /*
     * Whether a kept offer can still be recorded, under the domain's lock ($domain from lockDomain()): '' when it can,
     * otherwise 'renewal'. The expiry date must still be the offer's new date, status_revision, registrar_id, and
     * account_id must be the offer's, the domain must not be Sold or Expired and must still have a fee, the Purchase row
     * that sets Acquired must be the one the offer saw, and no Renewal or Transfer in the ownership period the new row's
     * date falls in may already have its paid_through (both locking reads).
     */
    public static function renewalStillHolds(\PDO $pdo, array $offer, array $domain)
    {
        if ((string) $domain['expiry_date'] !== (string) $offer['new_expiry']
            || (int) $domain['status_revision'] !== (int) $offer['status_revision']
            || (int) $domain['registrar_id'] !== (int) $offer['registrar_id']
            || (int) $domain['account_id'] !== (int) $offer['account_id']
            || self::isClosed($domain['active']) || (int) $domain['fee_id'] === 0) {
            return 'renewal';
        }
        $rows = self::rowsForDomain($pdo, $domain['id'], 'update');
        if (self::periodAt($rows, $offer['date']) !== (int) $offer['acquire_id']) return 'renewal';
        if (self::paidThroughTaken($pdo, $domain['id'], $offer['new_expiry'], $offer['date'])) return 'renewal';
        return '';
    }

    /*
     * ===== Change History =====
     */

    /*
     * A row ($row has its columns, notes as stored, HTML-escaped) as the Change History records it, under the domain as
     * the field ledger:<id>: its type and date, amount and currency code, booked amount and code, years, paid through,
     * method, marketplace (its name with its id, or none for 0), source, and notes, one line each. $marketplace is the
     * marketplace's name as stored (HTML-escaped), and $codes maps currency id => code. The value is escaped once, as the
     * Change History stores text.
     */
    public static function historyValue(array $row, $marketplace, array $codes)
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $types = self::types();
        $type = (int) $row['type'];
        $date = (string) ($row['transaction_date'] ?? $row['date'] ?? '');
        $lines = array($esc($types[$type] ?? (string) $type) . ', ' . $esc($date));
        $lines[] = $esc(trim($row['amount'] . ' ' . ($codes[(int) $row['currency_id']] ?? '')));
        /* TRANSLATORS: %s is an amount and its currency code, such as "12.99 USD". */
        $lines[] = $esc(sprintf(_('Booked as %s'), trim($row['booked_amount'] . ' ' . ($codes[(int) $row['booked_currency_id']] ?? ''))));
        if ((int) $row['years'] > 0) {
            /* TRANSLATORS: %s is a number of years. */
            $lines[] = $esc(sprintf(ngettext('%s year', '%s years', (int) $row['years']), (int) $row['years']));
        }
        if ((string) ($row['paid_through'] ?? self::NOT_SET) !== self::NOT_SET) {
            /* TRANSLATORS: %s is the expiry date a renewal paid through. */
            $lines[] = $esc(sprintf(_('Paid through %s'), $row['paid_through']));
        }
        if ($type === self::TYPE_PURCHASE) $lines[] = $esc(self::methods()[(int) $row['method']] ?? (string) $row['method']);
        $marketplace_id = (int) $row['marketplace_id'];
        if ($marketplace_id !== 0) {
            $lines[] = (string) $marketplace !== '' ? (string) $marketplace . ' (#' . $marketplace_id . ')' : '#' . $marketplace_id;
        }
        if ($type === self::TYPE_SALE && (int) ($row['period_id'] ?? 0) !== 0) {
            /* TRANSLATORS: %s is the id of the Purchase entry a Sale belongs to. */
            $lines[] = $esc(sprintf(_('Sale of purchase #%s'), (int) $row['period_id']));
        }
        $lines[] = $esc(self::sources()[(int) $row['source']] ?? (string) $row['source']);
        if ((string) $row['notes'] !== '') $lines[] = $esc(_('Notes')) . ': ' . (string) $row['notes'];
        return implode("\n", $lines);
    }

    // The Change History field a row is recorded under, on its domain
    public static function historyField($row_id)
    {
        return 'ledger:' . (int) $row_id;
    }

    // The days in a month (cal_days_in_month() needs the calendar extension, which isn't on every host)
    protected static function daysInMonth($month, $year)
    {
        return (int) gmdate('t', gmmktime(0, 0, 0, (int) $month, 1, (int) $year));
    }

} //@formatter:on
