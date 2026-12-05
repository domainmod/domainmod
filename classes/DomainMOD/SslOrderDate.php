<?php
/**
 * /classes/DomainMOD/SslOrderDate.php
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
 * An SSL certificate's two dates (see the SSL order dates plan): the Expiry Date (expiry_date), when the installed
 * certificate expires, which Refresh keeps current, and the optional Order Expiry Date (order_expiry_date), when the
 * order or subscription it was bought under ends, typed by the user and never changed by anything automatic. The empty
 * order date is NOT_SET. Two dates are worked out from them where they're read, never stored:
 *
 * - The renewal date, when money is due: the order date when it's set, otherwise the Expiry Date.
 * - The next date, the first thing that needs doing: the earlier of the two (the Expiry Date alone without an order
 *   date). An Expiry Date that was never set (1970-01-01, or the 0000-00-00 older installs can hold) doesn't count as a
 *   real date when an order date is set, so the next date is then the order date.
 *
 * With no order date set, every expression gives the stored expiry_date exactly as it is, so every reader shows what it
 * showed before. The rules are here, in SQL and in PHP, so no page works them out its own way, as LiveDns does for Live
 * DNS. Before the database update adds the columns (see isAvailable()), the SQL names expiry_date alone.
 */
class SslOrderDate
{
    // The database version that adds the columns (see isAvailable())
    const AVAILABLE_FROM = '5.01.0';

    // The empty order date, as the other date columns use it
    const NOT_SET = '1970-01-01';

    // The stored Expiry Dates that mean it was never set (see Time::isUnset())
    const UNSET_DATES = array('1970-01-01', '0000-00-00');

    // The last date a DATE column can hold
    const LAST_DATE = '9999-12-31';

    // The order date field's input name, and the hidden field a form drawn with it posts: the order date it was drawn
    // with ('' for none), so a Save can tell whether the user changed it, and whether someone else did meanwhile
    const FIELD = 'order_datepick';
    const MARKER = 'order_expiry_date_was';

    // The new columns, with their expected shapes: type, nullability, and default (see DomainHealth::shapeProblems())
    const COLUMN_SHAPES = array(
        'ssl_certs' => array(
            'order_expiry_date' => array('date', 'NO', self::NOT_SET)),
        'user_settings' => array(
            'display_ssl_order_expiry_date' => array('tinyint', 'NO', '0')));

    /*
     * The new columns' definitions, for the restore recovery's repair (see RestoreRecovery::sslOrderDateCleanup()): the
     * type as SQL, the default as SQL, the column it goes after, and the condition every saved value must meet to fit the
     * type (on a non-NULL value)
     */
    const COLUMN_DEFINITIONS = array(
        'ssl_certs' => array(
            'order_expiry_date' => array('DATE', "'" . self::NOT_SET . "'", 'expiry_date',
                "CAST(`order_expiry_date` AS CHAR) REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'")),
        'user_settings' => array(
            'display_ssl_order_expiry_date' => array('TINYINT(1)', "'0'", 'display_ssl_expiry_date',
                "CONCAT('', `display_ssl_order_expiry_date`) REGEXP '^-?[0-9]{1,3}$' AND `display_ssl_order_expiry_date` BETWEEN -128 AND 127")));

    // Whether the columns are there, by connection (see isAvailable())
    protected static $available = array();

    /*
     * Whether the database has order dates: version AVAILABLE_FROM or later, and both new columns in their expected type,
     * nullability, and default. Worked out once per request for each connection, and false if it can't be read.
     */
    public static function isAvailable($pdo = null)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_object($pdo)) return false;

        $key = spl_object_id($pdo);
        if (isset(self::$available[$key])) return self::$available[$key];

        try {
            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
            $available = $version !== '' && version_compare($version, self::AVAILABLE_FROM, '>=')
                && DomainHealth::shapeProblems($pdo, self::COLUMN_SHAPES) === array();
        } catch (\Throwable $e) {
            $available = false;
        }

        return self::$available[$key] = $available;
    }

    /*
     * Whether a Raw List query saved by the SSL Certificates list matches the database's order dates ($available), for
     * raw.php. One saved with an order date (its Order Date filter, or an Expiry Date Range that matches either date)
     * isn't current once the column has gone, and one saved before the update with an Expiry Date Range, which matched
     * the Expiry Date alone, isn't current after it. Only the certificate's own column counts (sslc.order_expiry_date),
     * never a custom field with that Database Field Name under its own alias, and never text inside a quoted value, such
     * as a keyword search for "sslc.order_expiry_date". A query it can't read counts as one that has changed.
     */
    public static function savedListCurrent($saved_sql, $available)
    {
        // Each quoted value is read in runs (possessively, so a long one never backtracks), then emptied
        $sql = preg_replace("/'(?:[^'\\\\]++|\\\\.|'')*+'/s", "''", (string) $saved_sql);
        if (!is_string($sql)) return false;
        $names_order = strpos($sql, 'sslc.order_expiry_date') !== false;
        if (!$available) return !$names_order;
        return $names_order || strpos($sql, 'sslc.expiry_date >= ') === false;
    }

    // Forgets what isAvailable() worked out (after an upgrade or a restore, and for tests)
    public static function resetAvailable()
    {
        self::$available = array();
    }

    // Whether to write the order date into SQL: $available when it's given (for tests), otherwise isAvailable() on $pdo
    // (the shared connection when it isn't given)
    protected static function on($available, $pdo = null)
    {
        return $available === null ? self::isAvailable($pdo) : (bool) $available;
    }

    // A column of the certificate table, under its alias ('sslc') or the unaliased table name ('ssl_certs')
    protected static function column($alias, $column)
    {
        return ($alias === '' ? 'ssl_certs' : $alias) . '.' . $column;
    }

    // The SQL condition that the certificate has an order date (any stored value after the empty one)
    public static function setSql($alias = 'sslc')
    {
        return self::column($alias, 'order_expiry_date') . " > '" . self::NOT_SET . "'";
    }

    // The SQL condition that the certificate's Expiry Date was never set
    protected static function unsetExpirySql($alias)
    {
        return self::column($alias, 'expiry_date') . " IN ('" . implode("', '", self::UNSET_DATES) . "')";
    }

    // The renewal date as SQL: the order date when it's set, otherwise the Expiry Date as it's stored
    public static function renewalSql($alias = 'sslc', $available = null)
    {
        $expiry = self::column($alias, 'expiry_date');
        if (!self::on($available)) return $expiry;
        return "(CASE WHEN " . self::setSql($alias) . " THEN " . self::column($alias, 'order_expiry_date') . " ELSE "
            . $expiry . " END)";
    }

    // The next date as SQL: the earlier of the two dates, the order date alone when the Expiry Date was never set, and
    // the Expiry Date as it's stored when there's no order date
    public static function nextSql($alias = 'sslc', $available = null)
    {
        $expiry = self::column($alias, 'expiry_date');
        if (!self::on($available)) return $expiry;
        $order = self::column($alias, 'order_expiry_date');
        return "(CASE WHEN " . self::setSql($alias) . " THEN (CASE WHEN " . self::unsetExpirySql($alias) . " THEN "
            . $order . " ELSE LEAST(" . $expiry . ", " . $order . ") END) ELSE " . $expiry . " END)";
    }

    // The SQL condition that the certificate has a reissue before its renewal (see reissueFirst())
    public static function reissueFirstSql($alias = 'sslc')
    {
        return "(" . self::setSql($alias) . " AND NOT " . self::unsetExpirySql($alias) . " AND "
            . self::column($alias, 'expiry_date') . " < " . self::column($alias, 'order_expiry_date') . ")";
    }

    // The later of the two dates as SQL (the Expiry Date as it's stored when there's no order date), for Refresh's
    // window for Expired certificates
    public static function latestSql($alias = 'sslc', $available = null)
    {
        $expiry = self::column($alias, 'expiry_date');
        if (!self::on($available)) return $expiry;
        return "(CASE WHEN " . self::setSql($alias) . " THEN GREATEST(" . $expiry . ", "
            . self::column($alias, 'order_expiry_date') . ") ELSE " . $expiry . " END)";
    }

    /*
     * The condition that either date is from $start through $end (checked Y-m-d dates, written in as quoted literals,
     * since emulated prepares are off and a placeholder used twice would fail): the Expiry Date (but, when an order date
     * is set, only an Expiry Date that was set), or a set order date. A certificate with no order date matches exactly
     * as it did before order dates, its unset Expiry Date included. The SSL list's Expiry Date Range filter and the
     * Dashboard's Coming Up both use it, so a count and the list its link opens always match.
     */
    public static function rangeSql($alias, $start, $end, $pdo = null, $available = null)
    {
        $pdo = $pdo ?? Database::getInstance()->cnxx;
        $from = $pdo->quote((string) $start);
        $to = $pdo->quote((string) $end);
        $expiry = self::column($alias, 'expiry_date');
        $expiry_range = $expiry . " >= " . $from . " AND " . $expiry . " <= " . $to;
        if (!self::on($available, $pdo)) return "(" . $expiry_range . ")";
        $order = self::column($alias, 'order_expiry_date');
        return "((" . $expiry_range . " AND NOT (" . self::setSql($alias) . " AND " . self::unsetExpirySql($alias)
            . ")) OR (" . self::setSql($alias) . " AND " . $order . " >= " . $from . " AND " . $order . " <= " . $to
            . "))";
    }

    /*
     * ===== The same rules in PHP, for rows already read =====
     */

    // Whether a stored or typed order date is set (a real date after the empty one)
    public static function dateIsSet($date)
    {
        $date = trim((string) $date);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && $date > self::NOT_SET;
    }

    // Whether a row (with expiry_date and, when it was read, order_expiry_date) has an order date
    public static function hasOrderDate(array $row)
    {
        return self::dateIsSet($row['order_expiry_date'] ?? '');
    }

    // Whether a row's Expiry Date was never set
    public static function expiryUnset(array $row)
    {
        return in_array(trim((string) ($row['expiry_date'] ?? '')), self::UNSET_DATES, true);
    }

    // A row's renewal date (see renewalSql())
    public static function renewalDate(array $row)
    {
        return self::hasOrderDate($row) ? (string) $row['order_expiry_date'] : (string) ($row['expiry_date'] ?? '');
    }

    // A row's next date (see nextSql())
    public static function nextDate(array $row)
    {
        $expiry = (string) ($row['expiry_date'] ?? '');
        if (!self::hasOrderDate($row)) return $expiry;
        $order = (string) $row['order_expiry_date'];
        if (self::expiryUnset($row)) return $order;
        return strcmp($expiry, $order) <= 0 ? $expiry : $order;
    }

    // A row's later date (see latestSql())
    public static function latestDate(array $row)
    {
        $expiry = (string) ($row['expiry_date'] ?? '');
        if (!self::hasOrderDate($row)) return $expiry;
        $order = (string) $row['order_expiry_date'];
        return strcmp($expiry, $order) >= 0 ? $expiry : $order;
    }

    /*
     * Whether the installed certificate comes due before the order does, so there's a reissue to do first: an order
     * date is set, the Expiry Date was set, and it's before the order date
     */
    public static function reissueFirst(array $row)
    {
        return self::hasOrderDate($row) && !self::expiryUnset($row)
            && strcmp((string) $row['expiry_date'], (string) $row['order_expiry_date']) < 0;
    }

    // Whether the order still runs on $today (Y-m-d): an order runs through its end date
    public static function orderRuns(array $row, $today)
    {
        return self::hasOrderDate($row) && strcmp((string) $row['order_expiry_date'], (string) $today) >= 0;
    }

    /*
     * What an expiry email line's certificate needs (translated, plain text, '' for a certificate with no order date,
     * whose line is unchanged), from the same rules as nextDate(), so the wording always matches the date shown, and
     * $today, the email's date: a reissue while the order runs through at least $today, a renewal of an order that ended
     * before $today when the certificate came first, and otherwise (the order comes first, both fall on the same day, or
     * the Expiry Date was never set) a renewal of the order
     */
    public static function emailNote(array $row, $today)
    {
        if (!self::hasOrderDate($row)) return '';
        $order = (string) $row['order_expiry_date'];
        if (self::reissueFirst($row)) {
            // TRANSLATORS: %s is the date the SSL certificate's order ends, such as 2028-06-30.
            if (self::orderRuns($row, $today)) return sprintf(_('Reissue and install a new certificate (order runs until %s)'), $order);
            // TRANSLATORS: %s is the date the SSL certificate's order ended, such as 2027-02-01.
            return sprintf(_('Certificate expired. Renew the order, which ended on %s.'), $order);
        }
        return _('Renew the order');
    }

    /*
     * Whether a typed or copied order date is one to store: exactly YYYY-MM-DD to the end of the string (\z, since
     * Date::checkDateFormat()'s $ lets a trailing newline through), a real date, after the empty 1970-01-01 (so typing it
     * never silently clears the date), and no later than the last date a DATE column holds
     */
    public static function isValid($date)
    {
        if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}\z/', $date) !== 1) return false;
        if (!(new Date())->checkDateFormat($date)) return false;
        return strcmp($date, self::NOT_SET) > 0 && strcmp($date, self::LAST_DATE) <= 0;
    }

    // An order date as it's shown: '' when it isn't set
    public static function shown($date)
    {
        return self::dateIsSet($date) ? (string) $date : '';
    }

    // An order date as it's stored: NOT_SET for ''
    public static function stored($date)
    {
        return (string) $date === '' ? self::NOT_SET : (string) $date;
    }

    /*
     * ===== The Add and Edit SSL Certificate pages =====
     */

    /*
     * The Order Expiry Date field, with the same calendar as the Expiry Date field (see date-picker-footer.inc.php),
     * which keeps a typed value exactly as typed, so it's checked by isValid() on the server. $was, when it's given, is
     * the stored order date the form is drawn with, posted back as MARKER. $help is the field's help text ('' for none),
     * shown under the field with $help_below (so the field lines up with the Expiry Date field beside it on the Add and
     * Edit SSL Certificate pages), and otherwise under the label, as the Bulk Updater's fields have it.
     */
    public static function field(Form $form, $value, $was = null, $help = null, $label = null, $help_below = false)
    {
        $help = $help ?? _('When the order or subscription this certificate was bought under ends. Leave it empty if the certificate and its order end on the same date.');
        $label = $label ?? _('Order Expiry Date');
        $help_id = '';
        $below = '';
        if ($help_below && $help !== '') {
            $help_id = $form->fieldId(self::FIELD) . '-help';
            $below = '<div class="form-text" id="' . $help_id . '">' . $help . '</div>';
            $help = '';
        }
        // Left to right on every page, as the Expiry Date's datepick is (see Form::dirAttribute())
        $html = $form->showInputText(self::FIELD, $label . ' (YYYY-MM-DD)', $help, (string) $value, '10', '',
            '', '', '', '', 'ltr', $below, $help_id);
        if ($was !== null) $html .= $form->showInputHidden(self::MARKER, (string) $was);
        return $html;
    }

    // The error for an order date that isn't valid
    public static function invalidMessage()
    {
        return _('The order expiry date you entered is invalid');
    }

    // The error for a Save refused because someone else changed the order date since the page was opened
    public static function changedMessage()
    {
        return _("Someone else changed this certificate's Order Expiry Date since you opened this page. It now shows the saved date, so check it and save again.");
    }

    /*
     * The notices a Save of a certificate adds, worked out from what it left stored: its Expiry Date, its order date
     * ('' or NOT_SET for none), its status, and $today, the user's date. When the installed certificate expires after
     * its order ends, the order may have been renewed. When a certificate saved as Expired has an order that still runs
     * (through its end date, as Refresh treats it), it's left out of reminders and renewal reports.
     */
    public static function saveNotices($expiry_date, $order_date, $active, $today)
    {
        $row = array('expiry_date' => (string) $expiry_date, 'order_expiry_date' => (string) $order_date);
        if (!self::hasOrderDate($row)) return array();

        $notices = array();
        if (!self::expiryUnset($row) && strcmp($row['expiry_date'], $row['order_expiry_date']) > 0) {
            $notices[] = _('The installed certificate expires after its order ends. If the order was renewed, update its Order Expiry Date.');
        }
        if ((string) $active === '0' && self::orderRuns($row, $today)) {
            $notices[] = _("This certificate is marked Expired, so it's left out of reminders and renewal reports. Mark it Active if its order still runs.");
        }
        return $notices;
    }

} //@formatter:on
