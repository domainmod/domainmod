<?php
/**
 * /classes/DomainMOD/Sso.php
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
 * Single sign-on through OpenID Connect, with one provider per installation (see .data/plans/SSO-PLAN.local.md): the
 * schema (the sso_providers and user_identities tables and the new users and settings columns), whether single sign-on
 * is available and usable, the provider's discovery document and keys, and the flow's start and code exchange. The ID
 * token checks are in SsoToken, and linking, creating users, and roles in SsoIdentity.
 *
 * DomainMOD only ever reads or writes the provider's row 1. A table with any other row, or without row 1, counts as
 * the wrong shape, so single sign-on is unavailable.
 */
class Sso
{
    // The first database version with single sign-on
    const AVAILABLE_FROM = '5.0.0';
    // The provider's only row
    const PROVIDER_ID = 1;
    // A pending sign-in is valid for this long, and a session keeps at most this many
    const PENDING_SECONDS = 600;
    const PENDING_MAX = 3;
    // A returned identity waits for its confirming POST for this long
    const CONFIRM_SECONDS = 300;
    // A link code is valid for this long, and a session keeps at most this many opened codes
    const LINK_CODE_SECONDS = 86400;
    const LINK_CODES_MAX = 3;
    // The stored discovery document and keys are refreshed after this long, a token naming an unknown key refreshes them
    // at most this often, and a copy older than CACHE_MAX_AGE isn't trusted
    const CACHE_REFRESH = 3600;
    const CACHE_KID_REFRESH = 300;
    const CACHE_MAX_AGE = 86400;
    // The largest discovery document or key set read (bytes)
    const FETCH_MAX = 1048576;
    // The longest client secret and issuer accepted
    const SECRET_MAX = 1000;
    const ISSUER_MAX = 255;
    // Session Length's range, in hours
    const SESSION_HOURS_MIN = 1;
    const SESSION_HOURS_MAX = 24;
    const SESSION_HOURS_DEFAULT = 12;
    const NEVER = '1970-01-01 00:00:00';
    // The users columns 5.0.0 adds, with their final defaults
    const USER_COLUMNS = array(
        'password_sign_in' => "TINYINT(1) NOT NULL DEFAULT '1'",
        'sso_allowed' => "TINYINT(1) NOT NULL DEFAULT '1'",
        'password_proven' => "TINYINT(1) NOT NULL DEFAULT '0'",
        'sso_ever_linked' => "TINYINT(1) NOT NULL DEFAULT '0'",
        'ever_signed_in' => "TINYINT(1) NOT NULL DEFAULT '0'",
        'sso_link_code_hash' => "CHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT ''",
        'sso_link_code_until' => "DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'",
        'identity_key' => "CHAR(32) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT ''");
    // The two flags every existing user gets as 1 when the columns are first added (the update's grandfathering)
    const GRANDFATHERED = array('ever_signed_in', 'password_proven');
    // The settings column 5.0.0 adds
    const SETTINGS_COLUMNS = array(
        'password_sign_in_admins_only' => "TINYINT(1) NOT NULL DEFAULT '0'");
    // The two tables' columns, for the restore's check of their shape
    const PROVIDER_COLUMNS = array('id', 'active', 'name', 'issuer', 'client_id', 'client_secret', 'client_auth', 'scopes',
        'link_by_email', 'create_users', 'allowed_domains', 'group_roles', 'groups_claim', 'admin_group', 'readwrite_group',
        'readonly_group', 'require_mfa', 'provider_logout', 'session_hours', 'revision', 'discovery', 'jwks', 'cache_time',
        'cache_attempt_time', 'cache_version', 'registration', 'insert_time', 'update_time');
    const IDENTITY_COLUMNS = array('id', 'user_id', 'user_key', 'issuer', 'subject', 'linked_time', 'last_used_time',
        'registration');
    // How the client secret is sent: OIDC's client_secret_basic (the default) or client_secret_post
    const CLIENT_AUTH = array('basic' => 'client_secret_basic', 'post' => 'client_secret_post');

    // What schema() read, by connection, once per request
    protected static $schema = array();
    // The provider's row as read once per request, by connection
    protected static $provider = array();

    // ===== Schema =====

    // The two tables, as install/go.php and the 5.0.0 update create them
    public static function tableSql()
    {
        return array(
            'sso_providers' => "
        CREATE TABLE IF NOT EXISTS `sso_providers` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `active` TINYINT(1) NOT NULL DEFAULT '0',
            `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `issuer` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `client_id` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `client_secret` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `client_auth` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'basic',
            `scopes` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `link_by_email` TINYINT(1) NOT NULL DEFAULT '0',
            `create_users` TINYINT(1) NOT NULL DEFAULT '0',
            `allowed_domains` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `group_roles` TINYINT(1) NOT NULL DEFAULT '0',
            `groups_claim` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `admin_group` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `readwrite_group` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `readonly_group` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `require_mfa` TINYINT(1) NOT NULL DEFAULT '0',
            `provider_logout` TINYINT(1) NOT NULL DEFAULT '0',
            `session_hours` TINYINT(3) UNSIGNED NOT NULL DEFAULT '12',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '1',
            `discovery` MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `jwks` MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `cache_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `cache_attempt_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `cache_version` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `registration` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1",
            'user_identities' => "
        CREATE TABLE IF NOT EXISTS `user_identities` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT(10) UNSIGNED NOT NULL,
            `user_key` CHAR(32) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `issuer` VARBINARY(255) NOT NULL,
            `subject` VARBINARY(255) NOT NULL,
            `linked_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_used_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `registration` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `issuer_subject` (`issuer`, `subject`),
            UNIQUE KEY `issuer_user` (`issuer`, `user_id`),
            KEY `user_id` (`user_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");
    }

    /*
     * The 5.0.0 schema, run outside the update's transaction (CREATE and ALTER commit by themselves): the two tables
     * dropped and created empty (a database below 5.0.0 can't have valid ones, so any it has were left by an earlier
     * run that stopped, or a restore of an older backup), then the new columns (addColumns()). The provider's row is
     * seeded inside the update's transaction (seedProvider()).
     */
    public static function upgradeSchema(\PDO $pdo)
    {
        $pdo->query("DROP TABLE IF EXISTS `user_identities`");
        $pdo->query("DROP TABLE IF EXISTS `sso_providers`");
        foreach (self::tableSql() as $sql) $pdo->query($sql);
        self::addColumns($pdo);
        self::forgetAvailability();
    }

    /*
     * Adds whichever of the new users and settings columns are missing, and can be stopped at any point and run again
     * safely: the users columns in one ALTER TABLE, so it never leaves some without the others, the two grandfathered
     * flags added as 1 for every existing row when none of the columns was there (a table from before 5.0.0), then
     * both flags' defaults set to 0, and every empty identity_key filled. A table that isn't there is skipped.
     */
    public static function addColumns(\PDO $pdo)
    {
        $present = array();
        foreach ($pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME, COLUMN_DEFAULT
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('users', 'settings')")->fetchAll(\PDO::FETCH_NUM) as $row) {
            $present[$row[0]][strtolower($row[1])] = self::plainDefault($row[2]);
        }

        if (isset($present['users'])) {
            $missing = array_diff_key(self::USER_COLUMNS, $present['users']);
            if ($missing) {
                $changes = array();
                foreach ($missing as $column => $definition) {
                    // A table from before 5.0.0: every existing user counts as having signed in, and as proven
                    if (in_array($column, self::GRANDFATHERED, true)) $definition = "TINYINT(1) NOT NULL DEFAULT '1'";
                    $changes[] = "ADD `" . $column . "` " . $definition;
                }
                $pdo->query("ALTER TABLE `users` " . implode(', ', $changes));
                foreach ($missing as $column => $definition) {
                    $present['users'][$column] = in_array($column, self::GRANDFATHERED, true) ? '1' : null;
                }
            }
            // (a table with only some of them, which only an edited dump leaves, keeps the values it has)
            foreach (self::GRANDFATHERED as $column) {
                if (($present['users'][$column] ?? '0') !== '0') {
                    $pdo->query("ALTER TABLE `users` ALTER `" . $column . "` SET DEFAULT '0'");
                }
            }
            // A link never matches an empty identity_key, so a stop before this leaves those users unlinkable, never
            // linkable to the wrong row
            $ids = $pdo->query("SELECT id FROM users WHERE identity_key = ''")->fetchAll(\PDO::FETCH_COLUMN);
            $stmt = $pdo->prepare("UPDATE users SET identity_key = :identity_key WHERE id = :id AND identity_key = ''");
            foreach ($ids as $id) {
                $stmt->bindValue('identity_key', self::newIdentityKey(), \PDO::PARAM_STR);
                $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
                $stmt->execute();
            }
        }

        if (isset($present['settings'])) {
            foreach (self::SETTINGS_COLUMNS as $column => $definition) {
                if (!array_key_exists($column, $present['settings'])) {
                    $pdo->query("ALTER TABLE `settings` ADD `" . $column . "` " . $definition);
                }
            }
        }

        self::forgetAvailability();
    }

    // A column default as INFORMATION_SCHEMA reports it, without the quotes MariaDB adds
    protected static function plainDefault($default)
    {
        if ($default === null) return null;
        return trim((string) $default, "'");
    }

    // A new users.identity_key
    public static function newIdentityKey()
    {
        return bin2hex(random_bytes(16));
    }

    // The provider's row, turned off, when the table is empty (inside the update's or recovery's transaction)
    public static function seedProvider(\PDO $pdo, $stamp = null)
    {
        $count = (int) $pdo->query("SELECT COUNT(*) FROM sso_providers")->fetchColumn();
        if ($count !== 0) return false;
        $stamp = $stamp ?? (new Time())->stamp();
        $stmt = $pdo->prepare("
            INSERT INTO sso_providers
            (id, active, client_secret, allowed_domains, discovery, jwks, insert_time, update_time)
            VALUES
            (:id, '0', '', '', '', '', :insert_time, :update_time)");
        $stmt->bindValue('id', self::PROVIDER_ID, \PDO::PARAM_INT);
        $stmt->bindValue('insert_time', $stamp, \PDO::PARAM_STR);
        $stmt->bindValue('update_time', $stamp, \PDO::PARAM_STR);
        $stmt->execute();
        return true;
    }

    /*
     * What the database has of single sign-on's schema, read once per request from INFORMATION_SCHEMA: 'tables' (which
     * of the two tables exist), 'users' and 'settings' (which of the new columns exist, with their defaults), and
     * 'error' when the read failed. The password paths use it to see which columns they can read and write.
     */
    public static function schema($pdo)
    {
        $key = spl_object_id($pdo);
        if (isset(self::$schema[$key])) return self::$schema[$key];
        $schema = array('tables' => array(), 'users' => array(), 'settings' => array(), 'error' => false);
        try {
            $stmt = $pdo->query("
                SELECT TABLE_NAME, COLUMN_NAME, COLUMN_DEFAULT
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND ((TABLE_NAME = 'users' AND COLUMN_NAME IN ('" . implode("', '", array_keys(self::USER_COLUMNS)) . "'))
                    OR (TABLE_NAME = 'settings' AND COLUMN_NAME IN ('" . implode("', '", array_keys(self::SETTINGS_COLUMNS)) . "'))
                    OR TABLE_NAME IN ('sso_providers', 'user_identities'))");
            while (is_array($row = $stmt->fetch(\PDO::FETCH_NUM))) {
                list($table, $column, $default) = $row;
                $column = strtolower((string) $column);
                if ($table === 'users' || $table === 'settings') {
                    $schema[$table][$column] = self::plainDefault($default);
                } else {
                    $schema['tables'][$table] = true;
                }
            }
            $stmt->closeCursor();
        } catch (\Throwable $e) {
            $schema = array('tables' => array(), 'users' => array(), 'settings' => array(), 'error' => true);
            // A failed read isn't kept, so the next look reads again
            return $schema;
        }
        return self::$schema[$key] = $schema;
    }

    // Whether the users table has one of the new columns
    public static function hasUserColumn($pdo, $column)
    {
        return array_key_exists($column, self::schema($pdo)['users']);
    }

    // Whether the settings table has Password Sign-In's column
    public static function hasAdminsOnlyColumn($pdo)
    {
        return array_key_exists('password_sign_in_admins_only', self::schema($pdo)['settings']);
    }

    // Whether the sso_providers table is there
    public static function hasProviderTable($pdo)
    {
        return !empty(self::schema($pdo)['tables']['sso_providers']);
    }

    /*
     * Whether single sign-on is available: the live database is at 5.0.0 or later, both tables and every new column
     * are there, the two grandfathered flags default to 0 (so a stopped addColumns() keeps it hidden), and the provider's
     * row 1 is the table's only row. Anything that can't be read counts as unavailable.
     */
    public static function isAvailableNow($pdo = null)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
            if (!is_object($pdo)) return false;
            $version = $pdo->query("SELECT db_version FROM settings LIMIT 1")->fetchColumn();
            if ($version === false || !preg_match('/^[0-9]+(\.[0-9]+)+$/D', (string) $version)
                || version_compare((string) $version, self::AVAILABLE_FROM, '<')) {
                return false;
            }
            $schema = self::schema($pdo);
            if ($schema['error'] || empty($schema['tables']['sso_providers']) || empty($schema['tables']['user_identities'])) return false;
            foreach (array_keys(self::USER_COLUMNS) as $column) {
                if (!array_key_exists($column, $schema['users'])) return false;
            }
            foreach (self::GRANDFATHERED as $column) {
                if ($schema['users'][$column] !== '0') return false;
            }
            foreach (array_keys(self::SETTINGS_COLUMNS) as $column) {
                if (!array_key_exists($column, $schema['settings'])) return false;
            }
            return self::provider($pdo) !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // Forgets what schema(), isAvailableNow(), and provider() read (the update, a restore, a save, and tests)
    public static function forgetAvailability()
    {
        self::$schema = array();
        self::$provider = array();
    }

    // ===== The provider's row =====

    /*
     * The provider's row 1 as an associative array, read once per request, or false when the table holds anything but
     * exactly that one row
     */
    public static function provider($pdo, $fresh = false)
    {
        $key = spl_object_id($pdo);
        if (!$fresh && array_key_exists($key, self::$provider)) return self::$provider[$key];
        $rows = $pdo->query("SELECT * FROM sso_providers ORDER BY id LIMIT 2")->fetchAll(\PDO::FETCH_ASSOC);
        $row = (count($rows) === 1 && (int) $rows[0]['id'] === self::PROVIDER_ID) ? $rows[0] : false;
        return self::$provider[$key] = $row;
    }

    // The provider's row with a locking read, inside the caller's transaction (after the settings row), or false
    public static function lockProvider($pdo)
    {
        $stmt = $pdo->prepare("SELECT * FROM sso_providers WHERE id = :id FOR UPDATE");
        $stmt->bindValue('id', self::PROVIDER_ID, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: false;
    }

    // The settings row's columns single sign-on reads, with a locking read inside the caller's transaction
    public static function lockSettings($pdo)
    {
        $admins_only = self::hasAdminsOnlyColumn($pdo) ? ', password_sign_in_admins_only' : '';
        $row = $pdo->query("
            SELECT id, full_url, db_version" . $admins_only . "
            FROM settings
            FOR UPDATE")->fetch(\PDO::FETCH_ASSOC);
        return $row ?: false;
    }

    // The settings row's columns single sign-on reads, without a lock
    public static function settings($pdo)
    {
        $admins_only = self::hasAdminsOnlyColumn($pdo) ? ', password_sign_in_admins_only' : '';
        $row = $pdo->query("
            SELECT id, full_url, db_version" . $admins_only . "
            FROM settings
            LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        return $row ?: false;
    }

    /*
     * The provider's saved name, or '' when none is saved. Each page then picks between two strings, one with the name
     * and one worded for no name, since a stand-in such as "your provider" reads wrongly in some sentences and titles.
     */
    public static function displayName($provider)
    {
        return is_array($provider) ? trim((string) ($provider['name'] ?? '')) : '';
    }

    // The client secret's state (a SecretValue), opened with its own context only
    public static function secret($provider)
    {
        return SecretBox::open(is_array($provider) ? $provider['client_secret'] : '', SecretBox::context('sso_providers', 'client_secret', self::PROVIDER_ID));
    }

    // ===== Addresses and HTTPS =====

    /*
     * Why the Full DomainMOD URL or the server's setup doesn't allow single sign-on, or '': it has to be a plain https://
     * address (a host and at most a path, with no query, fragment, or user name), $force_https has to be on (so the
     * session cookie is always Secure), and its path has to be this installation's (WEB_ROOT)
     */
    public static function httpsProblem($full_url)
    {
        if (($GLOBALS['force_https'] ?? 0) !== 1) return 'force_https';
        return self::addressProblem($full_url);
    }

    /*
     * httpsProblem()'s address and path checks without its $force_https condition, also used by the calendar feed (see
     * CalendarFeed::setupProblem()): why the Full DomainMOD URL isn't a plain https:// address of this installation (a
     * host and at most a path that's WEB_ROOT, with no query, fragment, or user name), as 'url' or 'path', or ''
     */
    public static function addressProblem($full_url)
    {
        $parts = parse_url((string) $full_url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') return 'url';
        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) return 'url';
        if (strpos((string) $full_url, '?') !== false || strpos((string) $full_url, '#') !== false) return 'url';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        $web_root = defined('WEB_ROOT') ? rtrim((string) WEB_ROOT, '/') : '';
        if ($path !== $web_root) return 'path';
        return '';
    }

    // The Full DomainMOD URL without a trailing slash
    public static function baseUrl($full_url)
    {
        return rtrim((string) $full_url, '/');
    }

    // The redirect URI the provider sends the browser back to
    public static function redirectUri($full_url)
    {
        return self::baseUrl($full_url) . '/sso/callback.php';
    }

    // Where the provider sends the browser after signing out (the sign-in page)
    public static function signOutReturn($full_url)
    {
        return self::baseUrl($full_url) . '/';
    }

    /*
     * Whether this request's Host header (with its port, when it isn't 443) is the Full DomainMOD URL's host and port,
     * the host compared without regard to case, so the callback built from it reaches the session's own host
     */
    public static function hostMatches($full_url, $host_header)
    {
        $parts = parse_url((string) $full_url);
        if (!is_array($parts) || !isset($parts['host'])) return false;
        $want_host = strtolower($parts['host']);
        $want_port = (int) ($parts['port'] ?? 443);
        $host = strtolower(trim((string) $host_header));
        if ($host === '') return false;
        $port = 443;
        if (preg_match('/^(\[[^\]]+\]|[^:]+):([0-9]{1,5})$/', $host, $m)) {
            $host = $m[1];
            $port = (int) $m[2];
        }
        return $host === $want_host && $port === $want_port;
    }

    // Whether this request came over HTTPS (TwoFactor::isHttps(), which trusts a proxy's X-Forwarded-Proto only with an
    // https Full DomainMOD URL)
    public static function requestIsHttps($full_url)
    {
        return TwoFactor::isHttps($full_url);
    }

    // ===== Whether it's usable =====

    /*
     * Whether the stored discovery document and keys are too old to trust, were never fetched, or can't be used (a key
     * set with no usable key, or a document without both endpoints as https:// addresses, such as a damaged row brought
     * back by a restore), so
     * Administrators Only never applies while no sign-in through the provider could work
     */
    public static function isStale($provider, $now = null)
    {
        $now = $now ?? time();
        if (!is_array($provider) || (string) $provider['jwks'] === '' || (string) $provider['discovery'] === '') return true;
        $cached = strtotime((string) $provider['cache_time'] . ' UTC');
        if ($cached === false || $cached <= 0 || $now - $cached >= self::CACHE_MAX_AGE) return true;
        $doc = self::discovery($provider);
        if (!self::isHttpsUrl($doc['authorization_endpoint'] ?? null) || !self::isHttpsUrl($doc['token_endpoint'] ?? null)) return true;
        return count(self::keys($provider)) === 0;
    }

    // Whether the stored copy is due its hourly refresh
    public static function isDue($provider, $now = null)
    {
        $now = $now ?? time();
        $cached = is_array($provider) ? strtotime((string) $provider['cache_time'] . ' UTC') : false;
        return $cached === false || $now - $cached >= self::CACHE_REFRESH;
    }

    /*
     * Why single sign-on can't be used now, or '', from local checks only (no network request): available, turned on,
     * not the demo, the HTTPS conditions from $settings' Full DomainMOD URL, the stored keys not too old (unless
     * $allow_stale, for sso/start.php, which refreshes them first), a usable restore generation, and a client secret
     * that opens. $settings and $provider are rows the caller read (locked ones inside a transaction).
     */
    public static function localProblem($pdo, $settings, $provider, $allow_stale = false)
    {
        if (defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true) return 'demo';
        if (!self::isAvailableNow($pdo)) return 'unavailable';
        if (!is_array($provider) || (int) $provider['active'] !== 1) return 'off';
        if (!is_array($settings)) return 'unavailable';
        if (self::httpsProblem($settings['full_url'] ?? '') !== '') return 'https';
        if (!$allow_stale && self::isStale($provider)) return 'stale';
        if (RestoreGeneration::current() === null) return 'generation';
        $secret = self::secret($provider);
        if (!$secret->isReadable() || $secret->value === '') return 'secret';
        return '';
    }

    // The sign-in page's message for each problem a visitor can see
    public static function problemMessage($problem)
    {
        if ($problem === 'secret') return _("Single sign-on isn't working. Sign in with a password or ask your administrator.");
        return _("Single sign-on isn't working right now. Sign in with a password.");
    }

    /*
     * Why a link code can't be made for anyone now, or '': 'provider' when no provider with an issuer is saved, and
     * 'https' when the Full DomainMOD URL or the server's setup doesn't allow single sign-on (see httpsProblem()), since
     * the code's address could then never be shown or used. The provider doesn't have to be on yet, so codes can be
     * handed out before it's turned on.
     */
    public static function linkCodeProblem($settings, $provider)
    {
        if (!is_array($provider) || trim((string) ($provider['issuer'] ?? '')) === '') return 'provider';
        if (!is_array($settings) || self::httpsProblem($settings['full_url'] ?? '') !== '') return 'https';
        return '';
    }

    // Edit User's message for each of linkCodeProblem()'s problems
    public static function linkCodeProblemMessage($problem)
    {
        if ($problem === 'provider') return _("A link code can't be made until a provider is saved in Administration -> Single Sign-On.");
        return _("A link code can't be made yet.") . ' ' . _('Single sign-on only works while the Full DomainMOD URL is an https:// address for this installation and HTTPS is forced (see the User Guide).');
    }

    // Whether Administrators Only applies: it's set, and single sign-on is usable by the local checks
    public static function adminsOnlyApplies($pdo, $settings, $provider)
    {
        if (!is_array($settings) || (int) ($settings['password_sign_in_admins_only'] ?? 0) !== 1) return false;
        return self::localProblem($pdo, $settings, $provider) === '';
    }

    /*
     * Locks the settings row, then reads the provider's row with a locking read (where its table exists), then locks the
     * user's row, inside the caller's transaction, for the write that finishes a password sign-in or reset. Returns
     * array('settings', 'provider', 'user', 'refused' => '' or why: 'missing', 'password_sign_in', or 'admins_only'). The
     * user's row has the columns the database has (see schema()).
     */
    public static function lockForPassword($pdo, $user_id)
    {
        $settings = self::lockSettings($pdo);
        $provider = self::hasProviderTable($pdo) ? self::lockProvider($pdo) : false;
        $extra = array();
        foreach (array('password_sign_in', 'ever_signed_in', 'password_proven') as $column) {
            if (self::hasUserColumn($pdo, $column)) $extra[] = $column;
        }
        $stmt = $pdo->prepare("
            SELECT id, username, email_address, `password`, active, admin, `read_only`" . ($extra ? ', ' . implode(', ', $extra) : '') . "
            FROM users
            WHERE id = :user_id
            FOR UPDATE");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $user = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return array('settings' => $settings, 'provider' => $provider, 'user' => $user ?: false,
            'refused' => self::passwordRefusal($pdo, $settings, $provider, $user ?: false));
    }

    /*
     * Why a password sign-in can't finish for $user, or '': the user's own Password Sign-In off (wherever the column
     * exists, even while single sign-on is hidden), or Administrators Only applying (only while single sign-on is
     * usable) to a user who isn't an administrator
     */
    public static function passwordRefusal($pdo, $settings, $provider, $user)
    {
        if (!is_array($user) || (string) $user['active'] !== '1') return 'missing';
        if (array_key_exists('password_sign_in', $user) && (int) $user['password_sign_in'] !== 1) return 'password_sign_in';
        if ((int) $user['admin'] !== 1 && is_array($provider) && self::adminsOnlyApplies($pdo, $settings, $provider)) return 'admins_only';
        return '';
    }

    /*
     * Whether a password sign-in may even be started for $username (unlocked, for the sign-in page before it checks the
     * password, and for reset.php before it sends a link), by the same rules as passwordRefusal()
     */
    public static function passwordAllowed($pdo, $user)
    {
        try {
            $provider = self::hasProviderTable($pdo) ? self::provider($pdo) : false;
            return self::passwordRefusal($pdo, self::settings($pdo), $provider, $user) === '';
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ===== The discovery document and keys =====

    /*
     * Tests replace the network with a callable($url, $post_fields, $headers) that returns array(status, body). With
     * none, requests go through HttpClient (HTTPS only, verified certificates, no redirects).
     */
    public static $fetcher = null;

    /*
     * One request: array('status' => the HTTP status, 'body' => the body, or false). A POST when $post is an array (sent
     * form-encoded). Only an answer with status 200 counts for every caller, since HttpClient::exec() returns an error
     * page's body too. Every request goes through OutboundGuard's ADMIN_SSO rule (checked, pinned, and sent directly, on
     * its own host). A refused one comes back as a failed one, with 'refused' => true, and 'local' => true when the cause
     * is on this server. A URL holding a control character anywhere (a NUL byte would make PHP's cURL functions throw) is
     * refused before cURL sees it.
     */
    public static function fetch($url, $label, $post = null, array $headers = array())
    {
        if (!is_string($url) || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return array('status' => 0, 'body' => false, 'refused' => true, 'local' => false);
        }
        if (self::$fetcher !== null) {
            list($status, $body) = call_user_func(self::$fetcher, $url, $post, $headers);
            return array('status' => (int) $status, 'body' => $body);
        }
        $handle = HttpClient::init($url, 5, 15, true, false, OutboundGuard::ADMIN_SSO);
        curl_setopt($handle, CURLOPT_HTTPHEADER, array_merge(array('Accept: application/json'), $headers));
        curl_setopt($handle, CURLOPT_MAXFILESIZE, self::FETCH_MAX);
        // CURLOPT_MAXFILESIZE only stops an answer of unknown length (chunked) from libcurl 8.4.0 on, so the transfer is
        // also stopped once it has received more than that, whatever the version
        curl_setopt($handle, CURLOPT_NOPROGRESS, false);
        curl_setopt($handle, defined('CURLOPT_XFERINFOFUNCTION') ? CURLOPT_XFERINFOFUNCTION : CURLOPT_PROGRESSFUNCTION,
            array(self::class, 'stopOversized'));
        if (is_array($post)) {
            curl_setopt($handle, CURLOPT_POST, true);
            curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post, '', '&', PHP_QUERY_RFC1738));
        }
        $body = HttpClient::exec($handle, $label);
        $refusal = HttpClient::refusal($handle);
        // A name that doesn't resolve is a request that failed, except with private hosts blocked, where it's refused like
        // any other, so the page never tells which internal names the server's resolver knows
        $unresolved = $refusal !== null && in_array($refusal->reason, array('no_dns', 'timeout'), true);
        if ($unresolved && !OutboundGuard::blocksPrivate()) return array('status' => 0, 'body' => false);
        if ($refusal !== null) return array('status' => 0, 'body' => false, 'refused' => true, 'local' => $refusal->isServerProblem());
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        return array('status' => $status, 'body' => $body);
    }

    // The message for a refused request (see fetch()) at one step: the step's own, or the local-cause one
    protected static function refusalProblem(array $answer, $step_message)
    {
        if (!empty($answer['local'])) return _("Single sign-on couldn't be checked because of a problem on this server. See System Information, or PHP's error log, for the reason.");
        return $step_message;
    }

    /*
     * Checks the token endpoint's destination with OutboundGuard's ADMIN_SSO rule, without a request (it takes a POST
     * with a code, so it can't be fetched to check it): '' when it's allowed, or the message to show. Its host is read
     * from the URL's own text, and a URL holding a control character is refused. Whether an allowed endpoint is up is
     * found only at sign-in.
     */
    public static function tokenEndpointProblem($url)
    {
        $parts = OutboundGuard::urlParts($url);
        if ($parts === null || $parts[1] === '' || $parts[2] < 1) {
            $destination = (new OutboundDestination())->refuse('bad_host');
        } else {
            $destination = OutboundGuard::check($parts[1], $parts[2], OutboundGuard::ADMIN_SSO);
        }
        if ($destination->allowed) return '';
        // A name that doesn't resolve may only be down for a while, as at sign-in, except with private hosts blocked,
        // where it gets the same message as a refused one, so the page never tells which internal names resolve
        if (in_array($destination->reason, array('no_dns', 'timeout'), true) && !OutboundGuard::blocksPrivate()) return '';
        $destination->rule = OutboundGuard::ADMIN_SSO;
        HttpClient::logDestinationRefusal($destination, 'Single Sign-On token request');
        return self::refusalProblem(array('local' => $destination->isServerProblem()), _("The token endpoint's address isn't allowed on this server."));
    }

    // fetch()'s progress callback: non-zero (stop the transfer) once more than FETCH_MAX has been received
    public static function stopOversized($handle, $download_total, $downloaded, $upload_total = 0, $uploaded = 0)
    {
        return $downloaded > self::FETCH_MAX ? 1 : 0;
    }

    // Whether $url is an https:// address with a host and no # part (OAuth's endpoints and OIDC's issuer can't have one,
    // and the sign-in's parameters would land after it, where the browser never sends them)
    public static function isHttpsUrl($url)
    {
        if (!is_string($url) || $url === '' || strpos($url, '#') !== false) return false;
        $parts = parse_url($url);
        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== '';
    }

    // The discovery document's address for an issuer
    public static function discoveryUrl($issuer)
    {
        return rtrim((string) $issuer, '/') . '/.well-known/openid-configuration';
    }

    /*
     * Why a discovery document can't be used for $issuer with the client authentication method $client_auth, or '':
     * its issuer must equal the configured one exactly, every endpoint in it must be https://, the authorization and
     * token endpoints and the key set's address must be there, and the method must be listed (no list means only
     * Client Secret Basic)
     */
    public static function discoveryProblem($doc, $issuer, $client_auth)
    {
        if (!is_array($doc)) return _("The discovery document isn't valid JSON.");
        if (!isset($doc['issuer']) || !is_string($doc['issuer']) || $doc['issuer'] !== (string) $issuer) {
            return _("The discovery document's issuer doesn't match the Issuer URL exactly.");
        }
        foreach ($doc as $name => $value) {
            if ((substr((string) $name, -9) === '_endpoint' || $name === 'jwks_uri') && !self::isHttpsUrl($value)) {
                return _('Every address in the discovery document has to be an https:// address, without a # part.');
            }
        }
        foreach (array('authorization_endpoint', 'token_endpoint', 'jwks_uri') as $name) {
            if (!isset($doc[$name])) return _('The discovery document is missing its authorization endpoint, token endpoint, or key set address.');
        }
        $methods = $doc['token_endpoint_auth_methods_supported'] ?? array('client_secret_basic');
        if (!is_array($methods) || !in_array(self::CLIENT_AUTH[$client_auth] ?? '', $methods, true)) {
            return _("The provider doesn't list the chosen way of sending the client secret.");
        }
        return '';
    }

    /*
     * Fetches the discovery document from the issuer and then the key set from its jwks_uri, as one unit, and checks
     * both. Returns array('ok' => true, 'discovery' => its JSON, 'jwks' => the key set's JSON, 'doc' => the document,
     * 'keys' => the usable keys), or array('ok' => false, 'problem' => a message that's safe to show).
     */
    public static function fetchUnit($issuer, $client_auth)
    {
        $fail = function ($problem) { return array('ok' => false, 'problem' => $problem); };
        if (!self::isHttpsUrl($issuer)) return $fail(_('The Issuer URL has to be an https:// address.'));

        $answer = self::fetch(self::discoveryUrl($issuer), 'Single Sign-On discovery');
        if (!empty($answer['refused'])) return $fail(self::refusalProblem($answer, _("The discovery document's address isn't allowed on this server.")));
        if ($answer['status'] !== 200 || !is_string($answer['body'])) return $fail(_("The discovery document couldn't be fetched."));
        if (strlen($answer['body']) > self::FETCH_MAX) return $fail(_('The discovery document is too large.'));
        $doc = json_decode($answer['body'], true);
        $problem = self::discoveryProblem($doc, $issuer, $client_auth);
        if ($problem !== '') return $fail($problem);

        $answer = self::fetch($doc['jwks_uri'], 'Single Sign-On keys');
        if (!empty($answer['refused'])) return $fail(self::refusalProblem($answer, _("The address of the provider's signing keys isn't allowed on this server.")));
        if ($answer['status'] !== 200 || !is_string($answer['body'])) return $fail(_("The provider's signing keys couldn't be fetched."));
        if (strlen($answer['body']) > self::FETCH_MAX) return $fail(_("The provider's key set is too large."));
        $jwks = json_decode($answer['body'], true);
        $keys = SsoToken::usableKeys($jwks);
        if ($keys === array()) return $fail(_("The provider's key set has no RSA or EC signing key DomainMOD can use, so every sign-in would fail."));

        // A provider whose token endpoint is refused is never saved with single sign-on on, or shown as working by Test
        $problem = self::tokenEndpointProblem((string) $doc['token_endpoint']);
        if ($problem !== '') return $fail($problem);

        // Stored as ASCII (characters beyond it escaped as \u sequences), since the database connection is utf8, which
        // can't carry characters that need four bytes, even into the utf8mb4 columns
        return array('ok' => true, 'discovery' => json_encode($doc, JSON_UNESCAPED_SLASHES),
            'jwks' => json_encode($jwks, JSON_UNESCAPED_SLASHES), 'doc' => $doc, 'keys' => $keys);
    }

    // The stored discovery document, decoded, or an empty array
    public static function discovery($provider)
    {
        $doc = is_array($provider) ? json_decode((string) $provider['discovery'], true) : null;
        return is_array($doc) ? $doc : array();
    }

    // The stored key set's usable keys
    public static function keys($provider)
    {
        return is_array($provider) ? SsoToken::usableKeys(json_decode((string) $provider['jwks'], true)) : array();
    }

    /*
     * Refreshes the stored discovery document and keys, at most once every $interval seconds across every request: a
     * conditional write to cache_attempt_time claims the refresh first, so only one request fetches at a time and a
     * provider that's down isn't asked on every sign-in. The new copy is saved only if the row still has the revision
     * and cache_version read before the fetch, so a slow or out-of-order refresh never overwrites newer settings or
     * keys. Returns the saved row, or false (not claimed, the fetch or its checks failed, or a newer save won).
     */
    public static function refresh($pdo, $provider, $interval)
    {
        if (!is_array($provider) || (string) $provider['issuer'] === '') return false;
        $time = new Time();
        $now = $time->stamp();
        $stmt = $pdo->prepare("
            UPDATE sso_providers
            SET cache_attempt_time = :now
            WHERE id = :id
              AND cache_attempt_time < :cutoff");
        $stmt->bindValue('now', $now, \PDO::PARAM_STR);
        $stmt->bindValue('id', self::PROVIDER_ID, \PDO::PARAM_INT);
        $stmt->bindValue('cutoff', gmdate('Y-m-d H:i:s', time() - (int) $interval), \PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) return false;

        $unit = self::fetchUnit($provider['issuer'], $provider['client_auth']);
        $log = new Log('class.sso');
        if (!$unit['ok']) {
            $log->warning('Single sign-on keys could not be refreshed', array('Problem' => $unit['problem']));
            return false;
        }

        $stmt = $pdo->prepare("
            UPDATE sso_providers
            SET discovery = :discovery,
                jwks = :jwks,
                cache_time = :cache_time,
                cache_version = cache_version + 1
            WHERE id = :id
              AND revision = :revision
              AND cache_version = :cache_version");
        $stmt->bindValue('discovery', $unit['discovery'], \PDO::PARAM_STR);
        $stmt->bindValue('jwks', $unit['jwks'], \PDO::PARAM_STR);
        $stmt->bindValue('cache_time', $now, \PDO::PARAM_STR);
        $stmt->bindValue('id', self::PROVIDER_ID, \PDO::PARAM_INT);
        $stmt->bindValue('revision', (int) $provider['revision'], \PDO::PARAM_INT);
        $stmt->bindValue('cache_version', (int) $provider['cache_version'], \PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) return false;

        $old_host = parse_url((string) (self::discovery($provider)['token_endpoint'] ?? ''), PHP_URL_HOST);
        $new_host = parse_url((string) ($unit['doc']['token_endpoint'] ?? ''), PHP_URL_HOST);
        if ($old_host && $new_host && strtolower($old_host) !== strtolower($new_host)) {
            $log->warning('The single sign-on token endpoint moved to another host', array('Old Host' => $old_host, 'New Host' => $new_host));
        }

        self::$provider = array();
        return self::provider($pdo);
    }

    // ===== The flow =====

    // A random value in base64url form, without padding
    public static function randomToken($bytes = 32)
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    // A PKCE verifier: 64 characters from RFC 7636's unreserved set (the base64url form of 48 random bytes)
    public static function pkceVerifier()
    {
        return self::randomToken(48);
    }

    // The S256 challenge for a verifier: the unpadded base64url form of its raw SHA-256 digest (RFC 7636)
    public static function pkceChallenge($verifier)
    {
        return rtrim(strtr(base64_encode(hash('sha256', (string) $verifier, true)), '+/', '-_'), '=');
    }

    // The scopes asked for: openid, email, and profile, plus the administrator's extra scopes
    public static function scopes($provider)
    {
        $scopes = array('openid', 'email', 'profile');
        foreach (preg_split('/\s+/', trim((string) ($provider['scopes'] ?? ''))) as $scope) {
            if ($scope !== '' && preg_match('/^[\x21\x23-\x5B\x5D-\x7E]+$/', $scope) && !in_array($scope, $scopes, true)) $scopes[] = $scope;
        }
        return implode(' ', $scopes);
    }

    /*
     * Starts a flow: makes a state, a nonce, and a PKCE verifier, keeps them in the session under s_sso_pending (at
     * most PENDING_MAX, each valid for PENDING_SECONDS and used once) with the purpose, the redirect URI, the provider's
     * revision, the restore generation, the token endpoint, and whether the provider sends iss, plus $extra (the link's
     * user, hash, and stamp, or the link code's id). The caller has already replaced the session ID. Returns the
     * provider's authorization address, or false without a usable restore generation.
     */
    public static function begin(array $provider, array $settings, $purpose, array $extra = array(), $now = null)
    {
        $now = $now ?? time();
        $generation = RestoreGeneration::current();
        if ($generation === null) return false;
        $doc = self::discovery($provider);
        if (!isset($doc['authorization_endpoint'], $doc['token_endpoint'])) return false;

        $state = self::randomToken(32);
        $nonce = self::randomToken(32);
        $verifier = self::pkceVerifier();
        $redirect_uri = self::redirectUri($settings['full_url']);

        $pending = self::pendingEntries($now);
        while (count($pending) >= self::PENDING_MAX) array_shift($pending);
        $pending[$state] = array_merge($extra, array(
            'state' => $state,
            'nonce' => $nonce,
            'verifier' => $verifier,
            'time' => (int) $now,
            'purpose' => (string) $purpose,
            'redirect_uri' => $redirect_uri,
            'revision' => (int) $provider['revision'],
            'generation' => $generation,
            'token_endpoint' => (string) $doc['token_endpoint'],
            'end_session_endpoint' => isset($doc['end_session_endpoint']) && self::isHttpsUrl($doc['end_session_endpoint']) ? $doc['end_session_endpoint'] : '',
            'iss_supported' => !empty($doc['authorization_response_iss_parameter_supported'])));
        $_SESSION['s_sso_pending'] = $pending;

        $query = array(
            'response_type' => 'code',
            'client_id' => (string) $provider['client_id'],
            'redirect_uri' => $redirect_uri,
            'scope' => self::scopes($provider),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::pkceChallenge($verifier),
            'code_challenge_method' => 'S256');
        // A link asks the provider to sign in again, so the user sees which account they're using
        if ($purpose !== 'sign_in') $query['prompt'] = SsoToken::isGoogle($provider['issuer']) ? 'select_account' : 'login';

        $endpoint = (string) $doc['authorization_endpoint'];
        return $endpoint . (strpos($endpoint, '?') === false ? '?' : '&') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    // The session's pending entries that haven't expired, oldest first
    public static function pendingEntries($now = null)
    {
        $now = $now ?? time();
        $pending = $_SESSION['s_sso_pending'] ?? array();
        if (!is_array($pending)) return array();
        return array_filter($pending, function ($entry) use ($now) {
            return is_array($entry) && isset($entry['time']) && $now - (int) $entry['time'] < self::PENDING_SECONDS && $now >= (int) $entry['time'];
        });
    }

    /*
     * The pending entry for a returned state, removed from the session whatever happens (so each is used once), or null
     * when the state is missing, unknown, or expired
     */
    public static function takePending($state, $now = null)
    {
        $now = $now ?? time();
        $all = $_SESSION['s_sso_pending'] ?? array();
        if (!is_array($all) || !is_string($state) || $state === '' || !isset($all[$state])) return null;
        $entry = $all[$state];
        unset($all[$state]);
        $_SESSION['s_sso_pending'] = $all;
        if (!is_array($entry) || !hash_equals((string) ($entry['state'] ?? ''), $state)) return null;
        if ($now - (int) ($entry['time'] ?? 0) >= self::PENDING_SECONDS || $now < (int) ($entry['time'] ?? 0)) return null;
        return $entry;
    }

    /*
     * Swaps the code for tokens at the token endpoint the flow started with, server to server, with the PKCE verifier,
     * the same redirect URI, and the client secret sent the way the administrator chose. For Client Secret Basic, the
     * client ID and secret are each form-encoded before they're joined (RFC 6749 section 2.3.1). Returns the ID token, or
     * false (logged without the response).
     */
    public static function exchange(array $provider, array $pending, $code, $secret)
    {
        $fields = array(
            'grant_type' => 'authorization_code',
            'code' => (string) $code,
            'redirect_uri' => (string) $pending['redirect_uri'],
            'code_verifier' => (string) $pending['verifier']);
        $headers = array('Content-Type: application/x-www-form-urlencoded');
        if ((string) $provider['client_auth'] === 'post') {
            $fields['client_id'] = (string) $provider['client_id'];
            $fields['client_secret'] = (string) $secret;
        } else {
            $headers[] = 'Authorization: Basic ' . self::basicCredentials($provider['client_id'], $secret);
        }

        $answer = self::fetch((string) $pending['token_endpoint'], 'Single Sign-On token request', $fields, $headers);
        if ($answer['status'] !== 200 || !is_string($answer['body'])) {
            (new Log('class.sso'))->warning('The single sign-on token request failed', array('HTTP Status' => $answer['status']));
            return false;
        }
        $tokens = json_decode($answer['body'], true);
        if (!is_array($tokens) || !isset($tokens['id_token']) || !is_string($tokens['id_token'])) {
            (new Log('class.sso'))->warning('The single sign-on token response had no ID token');
            return false;
        }
        return $tokens['id_token'];
    }

    // Client Secret Basic's credentials: the client ID and secret each form-encoded, joined, and base64-encoded
    public static function basicCredentials($client_id, $secret)
    {
        return base64_encode(urlencode((string) $client_id) . ':' . urlencode((string) $secret));
    }

    // ===== Sessions =====

    /*
     * Why an SSO session is no longer valid, or '' (System::authCheckResult() runs it on every page): single sign-on is
     * available and turned on, the provider's revision and the restore generation are the ones the session signed in
     * with, Session Length hasn't passed, and the HTTPS conditions still hold. $settings is the settings row the check
     * read, and $provider the provider's row (a locking read inside a write's transaction). $generation_matched says the
     * caller has already found the session's restore generation current (the Sign-in Log's SignInLog::endReason(), from
     * the request's one peek), so the blocking RestoreGeneration::matches() isn't called.
     */
    public static function sessionProblem($pdo, array $session, $settings, $provider, $now = null, $generation_matched = false)
    {
        $now = $now ?? time();
        if (defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true) return 'demo';
        if (!self::isAvailableNow($pdo)) return 'unavailable';
        if (!is_array($provider) || (int) $provider['active'] !== 1) return 'off';
        if ((int) ($session['s_sso_revision'] ?? -1) !== (int) $provider['revision']) return 'revision';
        if (!$generation_matched && !RestoreGeneration::matches($session['s_sso_generation'] ?? '')) return 'generation';
        $hours = min(self::SESSION_HOURS_MAX, max(self::SESSION_HOURS_MIN, (int) $provider['session_hours']));
        $started = (int) ($session['s_sso_time'] ?? 0);
        if ($started <= 0 || $now < $started || $now - $started >= $hours * 3600) return 'expired';
        if (!is_array($settings) || self::httpsProblem($settings['full_url'] ?? '') !== '') return 'https';
        return '';
    }

    // Whether the session signed in through single sign-on
    public static function isSsoSession(array $session)
    {
        return ($session['s_sign_in_method'] ?? '') === 'sso';
    }

    // The session keys an SSO sign-in sets, which a password sign-in clears (with Edit User's new link code addresses)
    const SESSION_KEYS = array('s_sign_in_method', 's_sso_time', 's_sso_revision', 's_sso_generation', 's_sso_id_token',
        's_sso_end_session', 's_sso_logout_return', 's_sso_pending', 's_sso_confirm', 's_sso_link_codes', 's_password_proven',
        's_sso_new_link_codes');

    /*
     * Inside a write's transaction, after the settings row and the provider's row (a locking read) are locked: whether
     * the session still passes every check System::authCheckResult() makes, against the locked user row. Returns '' or
     * why not. $user is the user's locked row with `password`, active, and two_factor_stamp (as stamp).
     */
    public static function sessionStillValid($pdo, array $session, $settings, $provider, $user, $now = null)
    {
        if (!is_array($user) || (string) $user['active'] !== '1') return 'missing';
        if ((int) $user['id'] !== (int) ($session['s_user_id'] ?? 0)) return 'user';
        // System::authCheckResult() finds the session's user by username, so a renamed user's session no longer passes.
        // A caller's read compares it as that query does, by the column's collation, as same_username.
        if (array_key_exists('same_username', $user) && (string) $user['same_username'] !== '1') return 'user';
        if (!hash_equals((string) $user['password'], (string) ($session['s_stored_hash'] ?? ''))) return 'password';
        if (array_key_exists('stamp', $user) && $user['stamp'] !== null
            && !hash_equals((string) $user['stamp'], (string) ($session['s_two_factor_stamp'] ?? ''))) {
            return 'stamp';
        }
        if (self::isSsoSession($session)) return self::sessionProblem($pdo, $session, $settings, $provider, $now);
        return '';
    }

    /*
     * For a write by an SSO session (Settings -> Security, Settings -> User Profile, and the administration writes):
     * reads the provider's row with a locking read, after the settings row, and says why the session no longer passes,
     * or ''. A password session needs no provider read and gets ''.
     */
    public static function ssoWriteProblem($pdo, array $session, $settings = null)
    {
        if (!self::isSsoSession($session)) return '';
        $settings = $settings ?? self::lockSettings($pdo);
        $provider = self::hasProviderTable($pdo) ? self::lockProvider($pdo) : false;
        return self::sessionProblem($pdo, $session, $settings, $provider);
    }

    /*
     * The administration writes' check (see .data/plans/SSO-PLAN.local.md, "Administration writes"), inside the write's
     * transaction after the settings row and the provider's row are locked: the acting user is still an active
     * administrator who isn't read-only (LastAdministrator::stillManages(), which locks their row), and their session
     * still passes every System::authCheckResult() condition, for an SSO session against the locked provider row.
     * Returns '', 'actor' (LastAdministrator::actorMessage()), or why the session no longer passes.
     */
    public static function actorProblem($pdo, array $session, $settings, $provider)
    {
        $actor_id = (int) ($session['s_user_id'] ?? 0);
        if (!LastAdministrator::stillManages($pdo, $actor_id)) return 'actor';
        $stmt = $pdo->prepare("
            SELECT id, (username = :session_username) AS same_username, `password`, active, two_factor_stamp AS stamp
            FROM users
            WHERE id = :user_id
            FOR UPDATE");
        $stmt->bindValue('session_username', (string) ($session['s_username'] ?? ''), \PDO::PARAM_STR);
        $stmt->bindValue('user_id', $actor_id, \PDO::PARAM_INT);
        $stmt->execute();
        $actor = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return self::sessionStillValid($pdo, $session, $settings, $provider, $actor);
    }

    /*
     * The Dashboard's problem warning while single sign-on is on but its stored discovery document and keys are too old
     * to trust (System::showProblem()'s layout, as the MFA key's warnings are), for administrators, or ''
     */
    public static function problemHtml(System $system, $pdo, $is_admin, $demo)
    {
        if ((int) $is_admin !== 1 || $demo) return '';
        try {
            if (!self::isAvailableNow($pdo)) return '';
            $provider = self::provider($pdo);
            if (!$provider || (int) $provider['active'] !== 1 || !self::isStale($provider)) return '';
        } catch (\Throwable $e) {
            return '';
        }
        $stale_hours = intdiv(self::CACHE_MAX_AGE, 3600);
        return $system->showProblem(_("Single sign-on's keys are out of date"),
            // TRANSLATORS: %s is a number of hours
            sprintf(ngettext("The provider's signing keys are more than %s hour old or can't be used, so sign-ins through it are refused until they're refreshed. Users who have password sign-in can still sign in with a password.",
                "The provider's signing keys are more than %s hours old or can't be used, so sign-ins through it are refused until they're refreshed. Users who have password sign-in can still sign in with a password.", $stale_hours), $stale_hours),
            array(array(WEB_ROOT . '/admin/sso/', _('Single Sign-On'), false)));
    }

    // The settings row and, where its table exists, the provider's row, both locked, for an administration write
    public static function lockForAdmin($pdo)
    {
        $settings = self::lockSettings($pdo);
        $provider = self::hasProviderTable($pdo) ? self::lockProvider($pdo) : false;
        return array($settings, $provider);
    }

} //@formatter:on
