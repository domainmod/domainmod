<?php
/**
 * /classes/DomainMOD/SslFilters.php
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
 * The SSL Certificates list's filters with a fixed list of choices about the certificate itself: Site Lookup, what
 * DomainMOD's last successful read of the site's certificate found. Its values, labels, and SQL condition are here, so
 * the list, its filter menus, its data endpoint, and Export can't differ, as DomainFilters does for the Domains list.
 */
class SslFilters
{
    // Each filter's values (request key => values), named so none is taken for no filter
    const FILTERS = array(
        'lookup' => array('trusted', 'untrusted', 'expired', 'none'));

    // The lookup results a value matches (ssl_cert_status.last_result, see SslLookup). A failed lookup saves nothing,
    // and a row is cleared ('') when the certificate's name or domain changes, so None is every other certificate.
    const LOOKUP_RESULTS = array('trusted' => 'ok', 'untrusted' => 'untrusted', 'expired' => 'expired');

    // The database version that adds the lookup status table
    const AVAILABLE_FROM = '4.27.0';

    // What isAvailable() worked out, by connection, so it's checked once per request
    protected static $available = array();

    // Each filter's name
    public static function name($key)
    {
        return _('Site Lookup');
    }

    // A filter's choices, value => label, in the order its menu lists them
    public static function filterChoices($key)
    {
        // TRANSLATORS: Site Lookup filter choices: what DomainMOD found the last time it read the site's certificate
        return array('trusted' => _('Trusted'), 'untrusted' => _('Not Trusted'), 'expired' => _('Expired'),
            'none' => _('No Result'));
    }

    /*
     * Whether the database has what a filter reads: Site Lookup reads the lookup status table, which comes with the
     * 4.27.0 database update, so a list never fails on a database restored from an incomplete backup. It's checked once
     * per connection.
     */
    public static function isAvailable($key, $pdo = null)
    {
        if (!isset(self::FILTERS[$key])) return false;

        // Without a connection given, the shared one (a connection that fails isn't available)
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_object($pdo)) return false;

        $id = spl_object_id($pdo);
        if (isset(self::$available[$id])) return self::$available[$id];

        try {

            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
            $available = $version !== '' && version_compare($version, self::AVAILABLE_FROM, '>=');

            if ($available) {
                $columns = (int) $pdo->query("
                    SELECT COUNT(*)
                    FROM `INFORMATION_SCHEMA`.`COLUMNS`
                    WHERE `TABLE_SCHEMA` = DATABASE()
                      AND `TABLE_NAME` = 'ssl_cert_status'
                      AND `COLUMN_NAME` IN ('ssl_id', 'last_result')")->fetchColumn();
                $available = $columns === 2;
            }

        } catch (\Throwable $e) {

            $available = false;

        }

        return self::$available[$id] = $available;
    }

    // Forgets what isAvailable() worked out (after the database update or a restore, and for tests)
    public static function resetAvailable()
    {
        self::$available = array();
    }

    // A filter's value as the list uses it: one of its values, or '' (no filter) for anything else, or for any value
    // before the database has what it reads
    public static function normalize($key, $value, $pdo = null)
    {
        if (!is_string($value) || !in_array($value, self::FILTERS[$key] ?? array(), true)) return '';
        return self::isAvailable($key, $pdo) ? $value : '';
    }

    /*
     * A filter's SQL condition, starting with " AND ", or '' for no filter, written on the certificate table alone (as
     * sslc). A certificate has at most one status row, so the four choices hold every certificate once.
     */
    public static function condition($key, $value)
    {
        if (!is_string($value) || !in_array($value, self::FILTERS[$key] ?? array(), true)) return '';

        $row = "EXISTS (SELECT 1 FROM ssl_cert_status AS fss WHERE fss.ssl_id = sslc.id AND fss.last_result ";
        if ($value === 'none') {
            return " AND NOT " . $row . "IN ('" . implode("', '", self::LOOKUP_RESULTS) . "')) ";
        }
        return " AND " . $row . "= '" . self::LOOKUP_RESULTS[$value] . "') ";
    }

} //@formatter:on
