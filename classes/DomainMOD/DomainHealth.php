<?php
/**
 * /classes/DomainMOD/DomainHealth.php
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
 * A domain's health (see the Domain Health plan): a small set of checks, each Problem (2), Warning (1), OK (0), or Not
 * Checked (NULL), worked out when it's shown from data DomainMOD already stores, never stored itself. The overall health
 * is the worst counted check. Only live domains have a health (every status except Expired and Sold).
 *
 * Each check is one SQL expression written on the domains table alone, with every other table read through correlated
 * subqueries, so the same fragments work in the list's query, the filter menus' queries (on the unaliased domains
 * table), the toolbar, the Raw List, the Export, the edit page, and the Dashboard count, as LiveDns::filterCondition()
 * does. The user's date (and, for the SSL rules, the UTC instants the user's days start at) is written in as a literal.
 * A check is only built while the tables and columns it reads are there, and counts as Not Checked otherwise.
 */
class DomainHealth
{
    // The database version that adds the columns (see isAvailable())
    const AVAILABLE_FROM = '5.01.0';

    // The checks, in the order they're shown, and the setting's default (every check on)
    const CHECKS = array('renewal', 'lock', 'registry', 'dns', 'ssl', 'refresh', 'redirect');
    const DEFAULT_SETTING = 'renewal,lock,registry,dns,ssl,refresh,redirect';

    // The text every health fragment holds, so raw.php can tell a saved query that uses one (see RedirectCheck::TABLE_SQL
    // for the Redirect check's table)
    const SQL_MARKER = '/* domain health */';

    // The Health filter's values and the Redirect filter's values
    const FILTERS = array('problem', 'warning', 'ok', 'attention');
    const REDIRECT_FILTERS = array('is', 'problem', 'warning', 'not');

    // The live statuses (every status except Expired and Sold), for domains and certificates alike
    const LIVE = "('1', '2', '3', '4', '5', '6', '7', '8', '9')";

    // The refresh results that make the SSL check a problem, and the one that makes it a warning
    const SSL_PROBLEM_RESULTS = array('name_mismatch', 'not_yet_valid', 'bad_certificate');
    const SSL_WARNING_RESULT = 'untrusted';

    // The new columns on existing tables, with their expected shapes: type, nullability, and default
    const COLUMN_SHAPES = array(
        'domains' => array(
            'redirect_url' => array('varchar(2048)', 'NO', ''),
            'redirect_type' => array('tinyint unsigned', 'NO', '0'),
            'redirect_revision' => array('int unsigned', 'NO', '0')),
        'settings' => array(
            'health_checks' => array('varchar(100)', 'NO', self::DEFAULT_SETTING)),
        'user_settings' => array(
            'display_domain_health' => array('tinyint', 'NO', '0')));

    /*
     * The new columns' definitions, for the restore recovery's repair (see RestoreRecovery::healthCleanup()): the type as
     * SQL, the default as SQL, and the condition every saved value must meet to fit the type (on a non-NULL value)
     */
    const COLUMN_DEFINITIONS = array(
        'domains' => array(
            'redirect_url' => array('VARCHAR(2048) CHARACTER SET utf8 COLLATE utf8_bin', "''", 'CHAR_LENGTH(`redirect_url`) <= 2048'),
            'redirect_type' => array('TINYINT(1) UNSIGNED', "'0'", "CONCAT('', `redirect_type`) REGEXP '^[0-9]{1,3}$' AND `redirect_type` <= 255"),
            'redirect_revision' => array('INT(10) UNSIGNED', "'0'", "CONCAT('', `redirect_revision`) REGEXP '^[0-9]{1,10}$' AND `redirect_revision` <= 4294967295")),
        'settings' => array(
            'health_checks' => array('VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci', "'" . self::DEFAULT_SETTING . "'", 'CHAR_LENGTH(`health_checks`) <= 100')),
        'user_settings' => array(
            'display_domain_health' => array('TINYINT(1)', "'0'", "CONCAT('', `display_domain_health`) REGEXP '^-?[0-9]{1,3}$' AND `display_domain_health` BETWEEN -128 AND 127")));

    // The ssl_certs and ssl_cert_status columns the SSL check reads (beyond what SslFilters::isAvailable() checks)
    const SSL_COLUMNS = array('ssl_certs' => array('id', 'domain_id', 'active', 'expiry_date'),
        'ssl_cert_status' => array('ssl_id', 'valid_to', 'last_result'));

    // Whether the columns are there, and what each check can read, by connection (see isAvailable() and builtChecks())
    protected static $available = array();
    protected static $built = array();
    protected static $enabled = array();

    /*
     * Whether the database has health: version AVAILABLE_FROM or later, and every new column (the three domains columns,
     * settings.health_checks, and user_settings.display_domain_health) in its expected type, length, nullability, and
     * default. Worked out once per request for each connection, and false if it can't be read.
     */
    public static function isAvailable($pdo = null, $strict = false)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }
        if (!is_object($pdo)) return false;

        $key = spl_object_id($pdo);
        if (isset(self::$available[$key])) return self::$available[$key];

        // Only an answer the queries gave is kept: a query that fails answers false without keeping it, or, with $strict
        // (the Task Scheduler's checks, see RedirectCheck::isAvailable()), throws
        try {
            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
            $available = $version !== '' && version_compare($version, self::AVAILABLE_FROM, '>=')
                && self::shapeProblems($pdo, self::COLUMN_SHAPES) === array();
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }

        return self::$available[$key] = $available;
    }

    // Forgets what isAvailable(), builtChecks(), and enabledChecks() worked out (after an upgrade or a restore, a
    // System Settings save, and for tests)
    public static function resetAvailable()
    {
        self::$available = array();
        self::$built = array();
        self::$enabled = array();
    }

    // A column's type as it's compared: lowercase, with an integer's display width dropped (MySQL 8 leaves it out)
    public static function normalizeType($type)
    {
        return (string) preg_replace('/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', strtolower(trim((string) $type)));
    }

    // A column's default as it's compared: null for none, and the value without the quotes MariaDB puts around it
    public static function normalizeDefault($default)
    {
        if ($default === null) return null;
        $default = (string) $default;
        if ($default === 'NULL') return null;
        if (strlen($default) >= 2 && $default[0] === "'" && substr($default, -1) === "'") {
            $default = str_replace("''", "'", substr($default, 1, -1));
        }
        return $default;
    }

    /*
     * The columns in $tables (table => column => array(type, nullable, default)) that are missing or not in their
     * expected shape, as table.column names, read from INFORMATION_SCHEMA in one query. An empty list means they're all
     * as expected.
     */
    public static function shapeProblems($pdo, array $tables)
    {
        $names = array();
        foreach (array_keys($tables) as $table) $names[] = $pdo->quote($table);
        $stmt = $pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN (" . implode(', ', $names) . ")");
        $found = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) {
            $found[strtolower((string) $row[0]) . '.' . strtolower((string) $row[1])] = array(self::normalizeType($row[2]),
                strtoupper((string) $row[3]), self::normalizeDefault($row[4]));
        }
        $stmt->closeCursor();

        $problems = array();
        foreach ($tables as $table => $columns) {
            foreach ($columns as $column => $shape) {
                $name = $table . '.' . $column;
                $have = $found[$name] ?? null;
                // A TEXT column has no default to compare (MariaDB and MySQL report it differently)
                if ($have === null || $have[0] !== $shape[0] || $have[1] !== $shape[1]
                    || ($shape[2] !== null && $have[2] !== $shape[2])) $problems[] = $name;
            }
        }
        return $problems;
    }

    // A table's storage engine, in lower case ('innodb'), or '' when the table isn't there
    public static function tableEngine($pdo, $table)
    {
        $stmt = $pdo->prepare("
            SELECT ENGINE
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table_name");
        $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
        $stmt->execute();
        $engine = strtolower((string) $stmt->fetchColumn());
        $stmt->closeCursor();
        return $engine;
    }

    /*
     * Whether a table is one inserts can rely on: the InnoDB engine, its primary key exactly on $primary_key, and no
     * column outside $columns that an insert would fail on (not nullable and with no default). With $auto_increment, the
     * primary key's column must also be AUTO_INCREMENT (a key with a default would take the same id twice), and with
     * $only_primary_unique, the table must have no unique index but its primary key (one a dump or an administrator
     * added could make a write that's otherwise sound fail).
     */
    public static function tableIsSound($pdo, $table, $primary_key, array $columns, $auto_increment = false, $only_primary_unique = false)
    {
        if (self::tableEngine($pdo, $table) !== 'innodb') return false;

        $stmt = $pdo->prepare("
            SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
            FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table_name
              AND INDEX_NAME = 'PRIMARY'");
        $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
        $stmt->execute();
        $primary = strtolower((string) $stmt->fetchColumn());
        $stmt->closeCursor();
        if ($primary !== strtolower($primary_key)) return false;

        if ($only_primary_unique) {
            $stmt = $pdo->prepare("
                SELECT DISTINCT INDEX_NAME
                FROM INFORMATION_SCHEMA.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = :table_name
                  AND NON_UNIQUE = 0
                  AND INDEX_NAME <> 'PRIMARY'");
            $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
            $stmt->execute();
            $other_unique = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            if ($other_unique) return false;
        }

        $stmt = $pdo->prepare("
            SELECT COLUMN_NAME, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table_name");
        $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_NUM);
        $stmt->closeCursor();
        foreach ($rows as $row) {
            if ($auto_increment && strtolower((string) $row[0]) === strtolower($primary_key)
                && stripos((string) $row[3], 'auto_increment') === false) return false;
            if (in_array(strtolower((string) $row[0]), $columns, true)) continue;
            $has_default = self::normalizeDefault($row[2]) !== null || stripos((string) $row[3], 'auto_increment') !== false;
            if (strtoupper((string) $row[1]) !== 'YES' && !$has_default) return false;
        }
        return true;
    }

    /*
     * ===== Settings =====
     */

    // A stored or posted setting's checks, in the order of CHECKS, unknown names left out ('' is every check off)
    public static function parseSetting($value)
    {
        $names = array_map('trim', explode(',', (string) $value));
        return array_values(array_intersect(self::CHECKS, $names));
    }

    /*
     * The checks turned on in System Settings (settings.health_checks), read once per request for each connection, or
     * fresh with $fresh (the task and Check Now read the Redirect switch fresh under their locks). None while health
     * isn't available. A query that fails answers none without keeping it, or, with $strict (the Task Scheduler's checks,
     * see RedirectCheck::reserveNeeded()), throws.
     */
    public static function enabledChecks($pdo = null, $fresh = false, $strict = false)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return array();
        }
        if (!self::isAvailable($pdo, $strict)) return array();
        $key = spl_object_id($pdo);
        if (!$fresh && isset(self::$enabled[$key])) return self::$enabled[$key];

        try {
            $value = $pdo->query("
                SELECT health_checks
                FROM settings")->fetchColumn();
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return array();
        }
        return self::$enabled[$key] = $value === false ? array() : self::parseSetting($value);
    }

    // The checks' names, by code
    public static function checkNames()
    {
        return array('renewal' => _('Renewal'), 'lock' => _('Transfer Lock'), 'registry' => _('Registry Status'),
            'dns' => _('DNS'), 'ssl' => _('SSL Certificate'), 'refresh' => _('Refresh'), 'redirect' => _('Redirect'));
    }

    // The setting's value as names, for the Change History (such as "Renewal, DNS"), or None
    public static function settingText($value)
    {
        $checks = self::parseSetting($value);
        if (!$checks) return _('None');
        $names = self::checkNames();
        return implode(', ', array_map(function ($check) use ($names) {
            return $names[$check];
        }, $checks));
    }

    /*
     * The checks whose tables and columns are there, by connection, worked out once per request: Renewal always (once
     * health is available), Transfer Lock and Registry Status with DomainStatus's columns, DNS with Live DNS's table,
     * SSL Certificate with the SSL refresh tables and the columns the check reads, Refresh with the domain refresh
     * table, and Redirect with RedirectCheck's table
     */
    public static function availableChecks($pdo = null)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            return array();
        }
        if (!self::isAvailable($pdo)) return array();
        $key = spl_object_id($pdo);
        if (isset(self::$built[$key])) return self::$built[$key];

        $checks = array('renewal');
        try {
            if (DomainStatus::isAvailable($pdo)) array_push($checks, 'lock', 'registry');
            if (LiveDns::isAvailable($pdo)) $checks[] = 'dns';
            if (SslFilters::isAvailable('lookup', $pdo) && SslFilters::isAvailable('refresh', $pdo) && self::sslColumnsThere($pdo)) {
                $checks[] = 'ssl';
            }
            if (DomainFilters::isAvailable('refresh', $pdo)) $checks[] = 'refresh';
            if (RedirectCheck::isAvailable($pdo)) $checks[] = 'redirect';
        } catch (\Throwable $e) {
            // a check that can't be confirmed isn't built
        }

        return self::$built[$key] = array_values(array_intersect(self::CHECKS, $checks));
    }

    // Whether the ssl_certs and ssl_cert_status columns the SSL check reads are there
    protected static function sslColumnsThere($pdo)
    {
        $count = (int) $pdo->query("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND ((TABLE_NAME = 'ssl_certs' AND COLUMN_NAME IN ('" . implode("', '", self::SSL_COLUMNS['ssl_certs']) . "'))
                OR (TABLE_NAME = 'ssl_cert_status' AND COLUMN_NAME IN ('" . implode("', '", self::SSL_COLUMNS['ssl_cert_status']) . "')))")->fetchColumn();
        return $count === count(self::SSL_COLUMNS['ssl_certs']) + count(self::SSL_COLUMNS['ssl_cert_status']);
    }

    // The checks that count: turned on and built
    public static function builtChecks($pdo = null)
    {
        return array_values(array_intersect(self::enabledChecks($pdo), self::availableChecks($pdo)));
    }

    /*
     * ===== Dates =====
     */

    /*
     * The dates the checks compare with, for the user's date ($today, Y-m-d, from Time::userToday()) in their time zone
     * ($zone): today, today plus Reporting::AT_RISK_DAYS, and the UTC instant at which the user's day 30 days ago
     * started (for the SSL rules' DATETIME columns, which hold UTC)
     */
    public static function dates($today = null, $zone = null)
    {
        $today = $today ?? (new Time())->userToday();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $today)) throw new \InvalidArgumentException('Unexpected date');
        $zone = $zone ?? (string) ($_SESSION['s_default_timezone'] ?? 'UTC');

        $plus = new \DateTime($today, new \DateTimeZone('UTC'));
        $plus->modify('+' . Reporting::AT_RISK_DAYS . ' days');

        $window = new \DateTime($today . ' 00:00:00', Time::zone($zone));
        $window->modify('-' . Reporting::AT_RISK_DAYS . ' days');
        $window->setTime(0, 0, 0);
        $window->setTimezone(new \DateTimeZone('UTC'));

        return array('today' => $today, 'soon' => $plus->format('Y-m-d'), 'expired_since' => $window->format('Y-m-d H:i:s'));
    }

    /*
     * ===== The SQL =====
     */

    /*
     * One check's expression, giving 2, 1, 0, or NULL, on $outer ('d' or the unaliased 'domains'), for $dates (see
     * dates()). Every expression holds SQL_MARKER. A check that isn't available is NULL.
     */
    public static function checkSql($check, $outer, array $dates, ?array $available = null)
    {
        $o = $outer === 'domains' ? 'domains' : 'd';
        $available = $available ?? self::availableChecks();
        if (!in_array($check, $available, true)) return 'NULL ' . self::SQL_MARKER;
        $unset = "'1970-01-01 00:00:00'";
        $today = "'" . $dates['today'] . "'";
        $soon = "'" . $dates['soon'] . "'";

        switch ($check) {
            case 'renewal':
                // A domain whose current decision is Drop (Renew or Drop, see RenewalDecision) is meant to lapse, so it's
                // OK, or a warning while auto-renewal is on (its registrar may renew it), once the decision columns are there
                $drop = RenewalDecision::isAvailable() ? " WHEN " . RenewalDecision::currentSql($o) . " = '"
                    . RenewalDecision::STATE_DROP . "' THEN (CASE WHEN " . $o . ".autorenew = 1 THEN 1 ELSE 0 END)" : "";
                return "(CASE" . $drop . " WHEN " . $o . ".expiry_date < " . $today . " THEN 2 WHEN " . $o . ".expiry_date <= " . $soon
                    . " AND " . $o . ".autorenew <> 1 THEN 1 ELSE 0 END " . self::SQL_MARKER . ")";
            case 'lock':
                return "(CASE WHEN " . $o . ".epp_status_time = " . $unset . " THEN NULL WHEN " . $o . ".transfer_lock = "
                    . DomainStatus::LOCK_ON . " THEN 0 WHEN " . $o . ".transfer_lock = " . DomainStatus::LOCK_OFF
                    . " THEN 1 ELSE NULL END " . self::SQL_MARKER . ")";
            case 'registry':
                return "(CASE WHEN " . $o . ".epp_status_time = " . $unset . " THEN NULL WHEN "
                    . DomainStatus::findInSet(array_merge(DomainStatus::HOLD_CODES, DomainStatus::DELETION_CODES), $o . '.epp_status')
                    . " THEN 2 ELSE 0 END " . self::SQL_MARKER . ")";
            case 'dns':
                return "(SELECT CASE WHEN hdns.list_state = 'no_dns' THEN 2 WHEN hdns.list_state IN ('both', 'ns', 'ip') THEN 1"
                    . " WHEN hdns.list_state IN ('ok', 'no_addresses', 'not_set') THEN 0 ELSE NULL END"
                    . " FROM domain_dns_check AS hdns WHERE hdns.domain_id = " . $o . ".id AND hdns.domain = " . $o . ".domain "
                    . self::SQL_MARKER . ")";
            case 'refresh':
                return "(SELECT CASE WHEN hrs.failures > 0 THEN 1 WHEN hrs.last_success <> " . $unset . " THEN 0 ELSE NULL END"
                    . " FROM domain_refresh_status AS hrs WHERE hrs.domain_id = " . $o . ".id " . self::SQL_MARKER . ")";
            case 'ssl':
                $live = "hsc%1\$s.domain_id = " . $o . ".id AND hsc%1\$s.active IN " . self::LIVE;
                $problem_refresh = "'" . implode("', '", self::SSL_PROBLEM_RESULTS) . "'";
                return "(CASE"
                    // A linked live certificate has expired, or its latest refresh found a wrong, early, or unreadable one
                    . " WHEN EXISTS (SELECT 1 FROM ssl_certs AS hsc1 WHERE " . sprintf($live, '1') . " AND hsc1.expiry_date < " . $today . ")"
                    . " OR EXISTS (SELECT 1 FROM ssl_certs AS hsc2 JOIN ssl_refresh_status AS hsr2 ON hsr2.ssl_id = hsc2.id WHERE "
                    . sprintf($live, '2') . " AND hsr2.last_result IN (" . $problem_refresh . "))"
                    // An Expired certificate whose latest read found it expired within the last 30 days, while no linked
                    // live certificate is in date
                    . " OR (EXISTS (SELECT 1 FROM ssl_certs AS hsc3 JOIN ssl_cert_status AS hss3 ON hss3.ssl_id = hsc3.id"
                    . " WHERE hsc3.domain_id = " . $o . ".id AND hsc3.active = '0' AND hss3.last_result = 'expired'"
                    . " AND hss3.valid_to >= '" . $dates['expired_since'] . "')"
                    . " AND NOT EXISTS (SELECT 1 FROM ssl_certs AS hsc4 WHERE " . sprintf($live, '4') . " AND hsc4.expiry_date >= " . $today . "))"
                    . " THEN 2"
                    // A linked live certificate expires within 30 days, or isn't trusted
                    . " WHEN EXISTS (SELECT 1 FROM ssl_certs AS hsc5 WHERE " . sprintf($live, '5') . " AND hsc5.expiry_date <= " . $soon . ")"
                    . " OR EXISTS (SELECT 1 FROM ssl_certs AS hsc6 JOIN ssl_refresh_status AS hsr6 ON hsr6.ssl_id = hsc6.id WHERE "
                    . sprintf($live, '6') . " AND hsr6.last_result = '" . self::SSL_WARNING_RESULT . "')"
                    . " THEN 1"
                    . " WHEN EXISTS (SELECT 1 FROM ssl_certs AS hsc7 WHERE " . sprintf($live, '7') . ") THEN 0"
                    . " ELSE NULL END " . self::SQL_MARKER . ")";
            case 'redirect':
                return "(CASE WHEN " . $o . ".redirect_url = '' THEN NULL ELSE (SELECT CASE hrc.state WHEN 'problem' THEN 2"
                    . " WHEN 'warning' THEN 1 WHEN 'ok' THEN 0 ELSE NULL END " . RedirectCheck::TABLE_SQL . " hrc"
                    . " WHERE hrc.domain_id = " . $o . ".id AND hrc.domain = " . $o . ".domain AND hrc.config_revision = "
                    . $o . ".redirect_revision) END " . self::SQL_MARKER . ")";
        }
        throw new \InvalidArgumentException('Unknown health check');
    }

    /*
     * The overall health's expression on $outer: NULL for a domain that isn't live, and otherwise the largest of the
     * counted checks' values ($checks, see builtChecks()), or NULL when every one is Not Checked. null when no check
     * counts (every check turned off), since there's no health at all then.
     */
    public static function overallSql($outer, array $dates, ?array $checks = null, ?array $available = null)
    {
        $o = $outer === 'domains' ? 'domains' : 'd';
        $checks = $checks ?? self::builtChecks();
        if (!$checks) return null;
        $values = array('-1', '-1');
        foreach ($checks as $check) $values[] = 'COALESCE(' . self::checkSql($check, $o, $dates, $available) . ', -1)';
        return "(CASE WHEN " . $o . ".active IN " . self::LIVE . " THEN NULLIF(GREATEST(" . implode(', ', $values)
            . "), -1) ELSE NULL END)";
    }

    // The Health filter's value, or '' for none (anything else, or any value while there's no health)
    public static function normalizeFilter($value)
    {
        if (!is_string($value) || !in_array($value, self::FILTERS, true)) return '';
        return self::builtChecks() ? $value : '';
    }

    // The Redirect filter's value, or '' for none (anything else, or any value while the Redirect check isn't built)
    public static function normalizeRedirectFilter($value)
    {
        if (!is_string($value) || !in_array($value, self::REDIRECT_FILTERS, true)) return '';
        return in_array('redirect', self::builtChecks(), true) ? $value : '';
    }

    // The Health filter's condition on $outer, as " AND ..." SQL, or ''
    public static function filterCondition($value, $outer = 'd', ?array $dates = null, ?array $checks = null, ?array $available = null)
    {
        if (!is_string($value) || !in_array($value, self::FILTERS, true)) return '';
        $overall = self::overallSql($outer, $dates ?? self::dates(), $checks, $available);
        if ($overall === null) return '';
        $tests = array('problem' => ' = 2', 'warning' => ' = 1', 'ok' => ' = 0', 'attention' => ' >= 1');
        return " AND " . $overall . $tests[$value] . " ";
    }

    // The Redirect filter's condition on $outer, as " AND ..." SQL, or '' (every choice includes the live condition)
    public static function redirectCondition($value, $outer = 'd', ?array $available = null)
    {
        if (!is_string($value) || !in_array($value, self::REDIRECT_FILTERS, true)) return '';
        $o = $outer === 'domains' ? 'domains' : 'd';
        $live = $o . ".active IN " . self::LIVE;
        if ($value === 'is') return " AND " . $live . " AND " . $o . ".redirect_url <> '' " . self::SQL_MARKER . " ";
        if ($value === 'not') return " AND " . $live . " AND " . $o . ".redirect_url = '' " . self::SQL_MARKER . " ";
        $check = self::checkSql('redirect', $o, self::dates(), $available);
        return " AND " . $live . " AND " . $check . ($value === 'problem' ? ' = 2' : ' = 1') . " ";
    }

    // The filters' choices, value => label
    public static function filterChoices()
    {
        return array('problem' => _('Problem'), 'warning' => _('Warning'), 'ok' => _('OK'), 'attention' => _('Needs Attention'));
    }

    public static function redirectChoices()
    {
        return array('is' => _('Is a Redirect'), 'problem' => _('Redirect Problem'), 'warning' => _('Redirect Warning'),
            'not' => _('Not a Redirect'));
    }

    /*
     * The health signature: the user's date and time zone, the turned-on checks, the checks that are built, and whether
     * the Renewal check reads Renew or Drop's decisions, which are all written into the health SQL. A saved or drawn list with a Health or Redirect filter is only used again
     * while it matches.
     */
    public static function signature()
    {
        $dates = self::dates();
        return substr(hash('sha256', implode('|', array($dates['today'], (string) ($_SESSION['s_default_timezone'] ?? 'UTC'),
            implode(',', self::enabledChecks()), implode(',', self::availableChecks()),
            // Whether the Renewal check knows about Renew or Drop's decisions (RenewalDecision::isAvailable())
            RenewalDecision::isAvailable() ? 'decision' : ''))), 0, 16);
    }

    // Whether a list's SQL holds health or redirect SQL
    public static function sqlUsesHealth($sql)
    {
        return strpos((string) $sql, self::SQL_MARKER) !== false || strpos((string) $sql, RedirectCheck::TABLE_SQL) !== false;
    }

    // The message for a list whose health signature no longer matches
    public static function changedMessage()
    {
        return _('The health checks may have changed since this page was opened. Reload the page to see the latest results.');
    }

    // The message for an export refused for the same reason, shown on the list it sends the user back to
    public static function exportRefusedMessage()
    {
        return _('The health checks may have changed, so nothing was exported. Check the list, then select Export again.');
    }

    /*
     * ===== The Domains list =====
     */

    /*
     * The list's select columns, as ", ..." SQL: for the Health column, the overall health and each built check's value
     * (left out when every check is turned off), then the Export's redirect columns, which don't depend on the checks
     */
    public static function listSelect(?array $dates = null)
    {
        $checks = self::builtChecks();
        $overall = self::overallSql('d', $dates ?? self::dates(), $checks);
        $sql = '';
        if ($overall !== null) {
            $sql .= ', ' . $overall . ' AS health_overall';
            foreach ($checks as $check) $sql .= ', ' . self::checkSql($check, 'd', $dates ?? self::dates()) . ' AS health_' . $check;
            // The current renewal decision, for the Renewal check's sentence (see shortSentence())
            if (in_array('renewal', $checks, true) && RenewalDecision::isAvailable()) {
                $sql .= ', ' . RenewalDecision::currentSql('d') . ' AS health_decision';
            }
        }
        // The Export's redirect columns: Redirects To and Redirect Type, and the latest saved result for the current name
        // and settings (only while the table is there)
        $sql .= ', d.redirect_url AS health_redirect_url, d.redirect_type AS health_redirect_type';
        if (RedirectCheck::isAvailable()) {
            $match = RedirectCheck::TABLE_SQL . " hrx WHERE hrx.domain_id = d.id AND hrx.domain = d.domain"
                . " AND hrx.config_revision = d.redirect_revision";
            $sql .= ', (SELECT hrx.result ' . $match . ') AS health_redirect_result, (SELECT hrx.checked_time ' . $match
                . ') AS health_redirect_checked';
        }
        return $sql;
    }

    // The overall expression the Health column sorts by (severity, then the list's tie-breakers), or the domain
    public static function listSort()
    {
        $overall = self::overallSql('d', self::dates());
        return $overall ?? 'd.domain';
    }

    // A state's icon, colour, and word, from its value (2, 1, 0, or null)
    public static function stateBadgeParts($value)
    {
        if ($value === null || $value === '') return array('bi-dash-circle', 'text-body-secondary', _('Not Checked'));
        switch ((int) $value) {
            case 2: return array('bi-x-circle', 'text-danger-emphasis', _('Problem'));
            case 1: return array('bi-exclamation-triangle', 'text-warning-emphasis', _('Warning'));
            default: return array('bi-check-circle', 'text-success-emphasis', _('OK'));
        }
    }

    /*
     * A check's short sentence for the list's tooltip, for a value that isn't OK. $decision is the domain's current
     * renewal decision (RenewalDecision::current()), since the Renewal check's warning means something else for a domain
     * marked Drop.
     */
    public static function shortSentence($check, $value, $decision = '')
    {
        $value = (int) $value;
        switch ($check) {
            case 'renewal':
                if ($value === 1 && $decision === RenewalDecision::STATE_DROP) return self::droppingSentence();
                if ($value === 2) return _('The expiry date has passed.');
                // TRANSLATORS: %s is a number of days
                return sprintf(ngettext('It expires within %s day and auto-renewal is off.',
                    'It expires within %s days and auto-renewal is off.', Reporting::AT_RISK_DAYS), Reporting::AT_RISK_DAYS);
            case 'lock': return DomainStatus::shortSentence('unlocked');
            case 'registry': return _('The registry reports it on hold or being deleted.');
            case 'dns': return $value === 2 ? _('The domain has no live name servers or IP addresses.') : _('The live DNS differs from the DNS Profile or IP Address.');
            case 'ssl': return $value === 2 ? _('A linked SSL certificate has a problem.') : _('A linked SSL certificate expires soon or isn\'t trusted.');
            case 'refresh': return _('The last refresh failed.');
            case 'redirect': return $value === 2 ? _("The redirect isn't working.") : _("The redirect didn't pass its last check.");
        }
        return '';
    }

    // The tooltip and export text's sentences for a row: each counted check that isn't OK
    public static function rowSentences($row)
    {
        $sentences = array();
        foreach (self::CHECKS as $check) {
            $value = $row->{'health_' . $check} ?? null;
            if ($value === null || (int) $value <= 0) continue;
            // A redirect that reaches the right address with the wrong kind of redirect says so, rather than that it failed
            if ($check === 'redirect' && (string) ($row->health_redirect_result ?? '') === 'wrong_type') {
                $sentences[] = RedirectCheck::resultHint('wrong_type');
                continue;
            }
            $sentences[] = self::shortSentence($check, $value, (string) ($row->health_decision ?? ''));
        }
        return $sentences;
    }

    // The Health cell: an icon and the word, linking to the edit page's Health section, with the checks that aren't OK
    // in its tooltip. A dash for a domain that isn't live, or when there's no health.
    public static function listCell($row)
    {
        if (!property_exists($row, 'health_overall') || !in_array((string) ($row->active ?? ''), array('1', '2', '3', '4', '5', '6', '7', '8', '9'), true)) {
            return '-';
        }
        list($icon, $class, $word) = self::stateBadgeParts($row->health_overall);
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $sentences = self::rowSentences($row);
        $tooltip = $sentences ? ' data-bs-toggle="tooltip" data-bs-title="' . $esc(implode(' ', $sentences)) . '"' : '';
        return '<a href="edit.php?did=' . (int) $row->id . '#domainmod-section-health" class="' . $class . '"' . $tooltip
            . '><i class="bi ' . $icon . '" aria-hidden="true"></i> ' . $esc($word) . '</a>';
    }

    // The Health column's export text: the word, then the checks that aren't OK, or '' when there's no health
    public static function exportText($row)
    {
        if (!property_exists($row, 'health_overall') || !in_array((string) ($row->active ?? ''), array('1', '2', '3', '4', '5', '6', '7', '8', '9'), true)) {
            return '';
        }
        return trim(self::stateBadgeParts($row->health_overall)[2] . ' ' . implode(' ', self::rowSentences($row)));
    }

    /*
     * ===== The edit page =====
     */

    /*
     * One domain's checks, for the edit page: array('live' => whether it's live, 'checks' => check => value (2, 1, 0, or
     * null) for every built check, and the details the sentences need), or null when it's gone
     */
    public static function domainChecks(\PDO $pdo, $domain_id)
    {
        $dates = self::dates();
        $available = self::availableChecks($pdo);
        $select = array('d.id', 'd.active', 'd.expiry_date', 'd.autorenew');
        // The current renewal decision, for the Renewal check's sentence (see sentence())
        if (RenewalDecision::isAvailable($pdo)) $select[] = RenewalDecision::currentSql('d') . ' AS health_decision';
        foreach ($available as $check) $select[] = self::checkSql($check, 'd', $dates, $available) . ' AS health_' . $check;
        if (in_array('lock', $available, true)) $select[] = 'd.epp_status';
        if (in_array('dns', $available, true)) {
            $select[] = "(SELECT hdl.list_state FROM domain_dns_check AS hdl WHERE hdl.domain_id = d.id AND hdl.domain = d.domain) AS health_dns_state";
        }
        // The Redirect check's saved result and the Redirect Type, so a wrong kind of redirect gets its own sentence
        if (in_array('redirect', $available, true)) {
            $select[] = 'd.redirect_type AS health_redirect_type';
            $select[] = '(SELECT hrr.result ' . RedirectCheck::TABLE_SQL . ' hrr WHERE hrr.domain_id = d.id AND hrr.domain = d.domain'
                . ' AND hrr.config_revision = d.redirect_revision) AS health_redirect_result';
        }
        $stmt = $pdo->prepare("SELECT " . implode(', ', $select) . " FROM domains AS d WHERE d.id = :domain_id");
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$row) return null;

        $checks = array();
        foreach ($available as $check) $checks[$check] = $row['health_' . $check] === null ? null : (int) $row['health_' . $check];
        return array('live' => in_array((string) $row['active'], array('1', '2', '3', '4', '5', '6', '7', '8', '9'), true),
            'checks' => $checks, 'row' => $row, 'available' => $available);
    }

    // A check's sentence on the edit page, for its value and the domain's details ($row, from domainChecks())
    public static function sentence($check, $value, array $row)
    {
        $esc_date = (string) ($row['expiry_date'] ?? '');
        switch ($check) {
            case 'renewal':
                // A domain marked Drop is meant to lapse: a warning only while auto-renewal is on, and otherwise its date,
                // saying so
                if ((string) ($row['health_decision'] ?? '') === RenewalDecision::STATE_DROP) {
                    if ($value === 1) return self::droppingSentence();
                    if ($value === 0 && (string) ($row['expiry_date'] ?? '') < self::dates()['today']) {
                        return sprintf(_('This domain expired on %s, and you chose to drop it.'), $esc_date);
                    }
                    if ($value === 0) return sprintf(_('This domain expires on %s, and you chose to drop it.'), $esc_date);
                }
                if ($value === 2) return sprintf(_('This domain expired on %s.'), $esc_date);
                if ($value === 1) return sprintf(_('This domain expires on %s, and auto-renewal is off.'), $esc_date);
                return sprintf(_('This domain expires on %s.'), $esc_date);
            case 'lock':
                if ($value === null) return _("The lock status hasn't been checked yet, or the registry didn't report it.");
                return DomainStatus::stateSentence($value === 0 ? 'locked' : 'unlocked');
            case 'registry':
                if ($value === null) return _("The registry status hasn't been read yet.");
                if ($value === 0) return _('The registry reports neither a hold nor a deletion.');
                $codes = explode(',', (string) ($row['epp_status'] ?? ''));
                return DomainStatus::isOnHold($codes) ? _('The registry reports this domain on hold.')
                    : _('The registry reports this domain being deleted or restored.');
            case 'dns':
                $state = (string) ($row['health_dns_state'] ?? '');
                if ($value === 2) return _('The domain has no live name servers or IP addresses.');
                if ($value === 1) {
                    if ($state === 'ns') return _('The live name servers differ from the DNS Profile.');
                    if ($state === 'ip') return _('The live IP addresses differ from the IP Address.');
                    return _('The live name servers differ from the DNS Profile, and the live IP addresses differ from the IP Address.');
                }
                if ($value === 0) return _('The live DNS matches, or there was nothing to compare it with.');
                return _("Live DNS hasn't been checked for this domain's current name, or its last check didn't finish.");
            case 'ssl':
                if ($value === 2) return _('A linked SSL certificate has expired, or its site is serving a certificate for the wrong name, one not yet valid, or one that can\'t be read.');
                // TRANSLATORS: %s is a number of days
                if ($value === 1) return sprintf(ngettext("A linked SSL certificate expires within %s day, or isn't trusted.",
                    "A linked SSL certificate expires within %s days, or isn't trusted.", Reporting::AT_RISK_DAYS), Reporting::AT_RISK_DAYS);
                if ($value === 0) return _('The linked live SSL certificates are in date.');
                return _('No linked SSL certificate is counted.');
            case 'refresh':
                if ($value === 1) return _('The last refresh failed, so the other checks may be out of date.');
                if ($value === 0) return _('The last refresh worked.');
                return _("This domain hasn't been refreshed yet.");
            case 'redirect':
                if ($value === null && (string) ($row['health_redirect_url'] ?? '') === '') return _("This domain isn't set up as a redirect.");
                if ($value === 2) return _("Its last two counted checks didn't pass.");
                if ($value === 1 && (string) ($row['health_redirect_result'] ?? '') === 'wrong_type') {
                    return RedirectCheck::wrongTypeSentence($row['health_redirect_type'] ?? 0);
                }
                if ($value === 1) return _("Its last check didn't pass.");
                if ($value === 0) return _('It redirects to the expected address.');
                return _("This redirect hasn't been checked yet.");
        }
        return '';
    }

    // The Renewal check's warning for a domain marked Drop on Renew or Drop whose auto-renewal is still on
    public static function droppingSentence()
    {
        return _('You chose to drop this domain, but auto-renewal is on.');
    }

    // Where each check's details are on the edit page (or the SSL list), for its link. Refresh's are in the status line at
    // the top of Change History. The SSL list shows every status, since a certificate Refresh has set to Expired can
    // still be the reason for a Problem.
    protected static function detailsLink($check, $domain_id)
    {
        $links = array('renewal' => '#domainmod-section-registration', 'lock' => '#domainmod-section-registry-status',
            'registry' => '#domainmod-section-registry-status', 'dns' => '#domainmod-section-live-dns',
            'refresh' => '#domainmod-section-history', 'redirect' => '#domainmod-section-redirect',
            'ssl' => '../ssl/index.php?did=' . (int) $domain_id . '&is_active=ALL');
        return $links[$check] ?? '';
    }

    /*
     * The edit page's Health section (heading id domainmod-section-health) in its wrapper (#domainmod-health), always on
     * the page, so Refresh and Check Now can replace it with an out-of-band swap ($oob). An empty wrapper before the
     * database update and for a domain that's gone.
     */
    public static function editCard(\PDO $pdo, $domain_id, $oob = false)
    {
        $wrapper = '<div id="domainmod-health"' . ($oob ? ' hx-swap-oob="true"' : '') . '>';
        if (!self::isAvailable($pdo)) return $wrapper . '</div>';

        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        try {
            $data = self::domainChecks($pdo, $domain_id);
        } catch (\Throwable $e) {
            (new Log('class.domainhealth'))->error("Unable to show a domain's health", array('Domain ID' => (int) $domain_id,
                'Error' => $e->getMessage()));
            return $wrapper . '</div>';
        }
        if ($data === null) return $wrapper . '</div>';

        $enabled = self::enabledChecks($pdo);
        $names = self::checkNames();
        if (!$data['live']) {
            $body = '<div class="domainmod-span-all"><p>' . $esc(_('Health is only shown for live domains.')) . '</p></div>';
        } elseif (!$enabled) {
            $body = '<div class="domainmod-span-all"><p>' . $esc(_('Every health check is turned off in System Settings.')) . '</p></div>';
        } else {
            if (in_array('redirect', $data['available'], true)) {
                $stmt = $pdo->prepare("SELECT redirect_url FROM domains WHERE id = :domain_id");
                $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
                $stmt->execute();
                $data['row']['health_redirect_url'] = (string) $stmt->fetchColumn();
                $stmt->closeCursor();
            }
            $overall = null;
            foreach ($data['checks'] as $check => $value) {
                if (in_array($check, $enabled, true) && $value !== null) $overall = max($overall ?? -1, $value);
            }
            list($icon, $class, $word) = self::stateBadgeParts($overall);
            // Laid out like Layout::factList(), with the state in a column of its own: each check's name, its state, then
            // its sentence (stacked on phones)
            $body = '<div class="domainmod-span-all"><dl class="domainmod-facts domainmod-health-facts"><dt>' . $esc(_('Overall'))
                . '</dt><dd class="domainmod-health-state"><span class="' . $class . '"><i class="bi ' . $icon . '" aria-hidden="true"></i> '
                . $esc($word) . '</span></dd>';
            foreach (self::CHECKS as $check) {
                // The Redirect check is listed only for a redirect domain
                if ($check === 'redirect' && (string) ($data['row']['health_redirect_url'] ?? '') === '') continue;
                $link = self::detailsLink($check, $domain_id);
                $name = $link !== '' ? '<a href="' . $esc($link) . '">' . $esc($names[$check]) . '</a>' : $esc($names[$check]);
                if (!in_array($check, $enabled, true)) {
                    $body .= '<dt>' . $name . '</dt><dd class="domainmod-health-off text-body-secondary">'
                        . $esc(_('This check is turned off in System Settings.')) . '</dd>';
                    continue;
                }
                $value = array_key_exists($check, $data['checks']) ? $data['checks'][$check] : null;
                list($icon, $class, $word) = self::stateBadgeParts($value);
                $body .= '<dt>' . $name . '</dt><dd class="domainmod-health-state"><span class="' . $class . '"><i class="bi ' . $icon
                    . '" aria-hidden="true"></i> ' . $esc($word) . '</span></dd><dd>' . $esc(self::sentence($check, $value, $data['row'])) . '</dd>';
            }
            $body .= '</dl></div>';
        }

        return $wrapper . (new Layout())->formSection(_('Health'), 'health', $body) . '</div>';
    }

    /*
     * ===== The Dashboard =====
     */

    // Whether the Dashboard's redirect item and the Redirect filter can be shown: the Redirect check is on and built
    public static function redirectShown($pdo = null)
    {
        return in_array('redirect', self::builtChecks($pdo), true);
    }

} //@formatter:on
