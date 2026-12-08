<?php
/**
 * /classes/DomainMOD/CalendarFeed.php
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
 * The private calendar feed (see .data/plans/ICAL-EXPIRY-FEED-PLAN.local.md): each user can turn on a secret address,
 * once an administrator has allowed calendar feeds (settings.allow_calendar_feeds, off by default), that any calendar app
 * can subscribe to, showing the renewal dates of live domains, hosting services, and SSL certificates as all-day events,
 * the same items on the same dates as the Renewal Calendar. calendar.php serves it, and settings/calendar-feed/ turns it
 * on, changes its choices, resets it, and turns it off.
 *
 * Only a SHA-256 hash of each feed's token is stored. The token has 256 bits of randomness, so it can't be guessed or
 * worked out from the hash, and a fast hash lets the feed look it up by an indexed column. A token is never logged, and
 * neither is its hash. The table is a runtime table (ChangeHistory::RUNTIME_TABLES): backups hold none of its rows, and
 * every restore empties it (RestoreRecovery::calendarFeedsCleanup()), so no address reset or turned off after a backup
 * can work again.
 */
class CalendarFeed
{
    // The release whose database update adds the table and the setting
    const AVAILABLE_FROM = '5.01.0';

    // The feed's range: from PAST_DAYS days ago (so recently overdue items stay visible) to FUTURE_YEARS years ahead
    const PAST_DAYS = 90;
    const FUTURE_YEARS = 2;

    // A token: TOKEN_BYTES random bytes, base64url-encoded without padding (43 characters)
    const TOKEN_BYTES = 32;

    // Where the settings page keeps a new address until the user clicks Done (see newAddress())
    const SESSION_KEY = 's_calendar_feed_new';

    // The temporary stream a feed is built in: memory first, a temporary file past 2 MB
    const STREAM = 'php://temp/maxmemory:2097152';

    // How often calendar apps that read the hint should fetch the feed again
    const REFRESH = 'PT6H';

    // last_used is updated at most this often (seconds)
    const LAST_USED_EVERY = 3600;

    // The Change History's calendar_feed event values
    const EVENT_ON = 'on';
    const EVENT_CHANGED = 'changed';
    const EVENT_RESET = 'reset';
    const EVENT_OFF = 'off';

    // The feed's choices, as stored, with a new feed's defaults
    const CHOICES = array('include_domains' => 1, 'include_hosting' => 1, 'include_ssl' => 1, 'segment_id' => 0,
        'include_costs' => 0);

    protected static $available = array();

    /*
     * Test-only hook, null outside tests: callable($point), called at each named point ('owner_write' before an owner's
     * write takes its locks, and in a fetch 'build', 'domain' for each domain row, 'write' for each write to the stream,
     * 'last_used', and 'last_check'), so a test can change the database or fail a step there
     */
    public static $test_hook = null;

    // The table, as install/go.php, the database update, and the restore's clean-up create it
    public static function tableSql()
    {
        return "
        CREATE TABLE IF NOT EXISTS `calendar_feeds` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT(10) UNSIGNED NOT NULL,
            `token_hash` CHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `include_domains` TINYINT(1) NOT NULL DEFAULT '1',
            `include_hosting` TINYINT(1) NOT NULL DEFAULT '1',
            `include_ssl` TINYINT(1) NOT NULL DEFAULT '1',
            `segment_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `include_costs` TINYINT(1) NOT NULL DEFAULT '0',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `last_used` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY (`id`),
            UNIQUE KEY `user_id` (`user_id`),
            UNIQUE KEY `token_hash` (`token_hash`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
    }

    /*
     * Whether calendar feeds can be used: the database version is AVAILABLE_FROM or later, then the table and the
     * settings.allow_calendar_feeds column, worked out once per request for each connection. Any error answers false
     * (and isn't remembered), for showing pages. Writes that must not be skipped use availableOrThrow().
     */
    public static function isAvailable($pdo = null)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
            if (!is_object($pdo)) return false;
            return self::availableOrThrow($pdo);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /*
     * The same check as isAvailable(), but a database error is thrown to the caller instead of answering false, so
     * calendar.php (which answers 503, so the calendar app tries again) never takes an error as the feature being absent
     */
    public static function availableOrThrow(\PDO $pdo)
    {
        $key = spl_object_id($pdo);
        if (isset(self::$available[$key])) return self::$available[$key];

        $version = (string) $pdo->query("
            SELECT db_version
            FROM settings")->fetchColumn();
        $available = $version !== '' && version_compare($version, self::AVAILABLE_FROM, '>=');
        if ($available) {
            $stmt = $pdo->query("
                SELECT
                    (SELECT COUNT(*)
                     FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'calendar_feeds') AS has_table,
                    (SELECT COUNT(*)
                     FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'settings'
                       AND COLUMN_NAME = 'allow_calendar_feeds') AS has_column");
            $found = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $available = $found && (int) $found['has_table'] > 0 && (int) $found['has_column'] > 0;
        }

        return self::$available[$key] = $available;
    }

    /*
     * Whether the calendar_feeds table exists, read fresh each time with any database error thrown, for the clean-ups that
     * delete a user's feed (a user made inactive or deleted): they go by the table alone, so a half-finished upgrade that
     * left out the settings column can never keep an old address
     */
    public static function tableExists(\PDO $pdo)
    {
        return (int) $pdo->query("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'calendar_feeds'")->fetchColumn() > 0;
    }

    public static function resetAvailable()
    {
        self::$available = array();
    }

    // Whether this installation can be the demo (where feeds are never allowed)
    protected static function isDemo()
    {
        return defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true;
    }

    /*
     * Whether users can have calendar feeds now: available, not the demo, and allowed by an administrator. Read without a
     * lock, for showing the page, its tile, and its menu entries. Every write checks it again on the locked settings row.
     */
    public static function isAllowed($pdo = null)
    {
        if (self::isDemo() || !self::isAvailable($pdo)) return false;
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
            return (int) $pdo->query("
                SELECT allow_calendar_feeds
                FROM settings
                LIMIT 1")->fetchColumn() === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /*
     * For calendar.php, whose version check has already passed: whether feeds are allowed, and the Full DomainMOD URL, in
     * one read. A database error is thrown to the caller (which answers 503, so the calendar app tries again), never
     * taken as feeds being turned off.
     */
    public static function feedSettings(\PDO $pdo)
    {
        $row = $pdo->query("
            SELECT allow_calendar_feeds, full_url
            FROM settings
            LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) throw new \RuntimeException('The settings could not be read');
        return array('allowed' => (int) $row['allow_calendar_feeds'] === 1, 'full_url' => (string) $row['full_url']);
    }

    // The setting read with a locking read, inside the caller's transaction, after the settings row is locked
    protected static function lockedAllowed(\PDO $pdo)
    {
        return (int) $pdo->query("
            SELECT allow_calendar_feeds
            FROM settings
            FOR UPDATE")->fetchColumn() === 1;
    }

    // ===== Tokens and addresses =====

    // A new token: TOKEN_BYTES random bytes, base64url-encoded without padding
    public static function newToken()
    {
        return rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
    }

    // The token's stored form: its SHA-256 hash, in lowercase hexadecimal
    public static function tokenHash($token)
    {
        return hash('sha256', (string) $token);
    }

    // Whether $value has a token's form: exactly 43 base64url characters
    public static function isToken($value)
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $value) === 1;
    }

    // The feed's address, from the Full DomainMOD URL
    public static function feedUrl($full_url, $token)
    {
        return Sso::baseUrl($full_url) . '/calendar.php?feed=' . $token;
    }

    /*
     * Why a feed can't be turned on, reset, or widened from this request, or '': 'https' when the request didn't come
     * over HTTPS (TwoFactor::isHttps(), so a proxy's X-Forwarded-Proto counts only with an https:// Full DomainMOD URL),
     * 'url' when the Full DomainMOD URL isn't a plain https:// address of this installation (Sso::addressProblem()), and
     * 'host' when the request didn't reach the Full DomainMOD URL's own host and port (Sso::hostMatches()), so a copied
     * address never starts with http://, and a mistyped or stale setting can't send a new token to another server.
     * $force_https doesn't count.
     */
    public static function setupProblem($full_url, $host_header)
    {
        if (!TwoFactor::isHttps($full_url)) return 'https';
        if (Sso::addressProblem($full_url) !== '') return 'url';
        if (!Sso::hostMatches($full_url, $host_header)) return 'host';
        return '';
    }

    /*
     * The first 16 hexadecimal characters of a SHA-256 hash of the Full DomainMOD URL and the database's name, in every
     * event's UID, so two installations on one host never share a UID
     */
    public static function installId($full_url)
    {
        return substr(hash('sha256', (string) $full_url . "\n" . (defined('DB_NAME') ? DB_NAME : '')), 0, 16);
    }

    // The host in every event's UID: the Full DomainMOD URL's, or the request's when the setting has none
    public static function uidHost($full_url, $host_header = '')
    {
        $host = parse_url((string) $full_url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            $host = preg_replace('/:[0-9]+$/', '', strtolower(trim((string) $host_header)));
        }
        $host = strtolower((string) $host);
        return $host !== '' ? $host : 'localhost';
    }

    // ===== Dates =====

    // Today's date (Y-m-d) in the time zone $timezone (the owner's, see Time::zone()), at the Unix time $now
    public static function todayIn($timezone, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        return (new \DateTimeImmutable('@' . $now))->setTimezone(Time::zone((string) $timezone))->format('Y-m-d');
    }

    // The feed's range from $today, its first and last days (Y-m-d, both included)
    public static function range($today)
    {
        $day = new \DateTimeImmutable((string) $today, new \DateTimeZone('UTC'));
        return array($day->modify('-' . self::PAST_DAYS . ' days')->format('Y-m-d'),
            $day->modify('+' . self::FUTURE_YEARS . ' years')->format('Y-m-d'));
    }

    // Whether $date (Y-m-d) is inside the range array($first, $last)
    public static function inRange($date, array $range)
    {
        return self::isDate($date) && (string) $date >= $range[0] && (string) $date <= $range[1];
    }

    // Whether a stored date is a real YYYY-MM-DD date, so a damaged one (such as 2027-03-00 from an old restore) is left
    // out rather than written as a DATE value a calendar app rejects
    public static function isDate($date)
    {
        if (!is_string($date) || preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $date, $m) !== 1) return false;
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    // ===== Reading feeds =====

    // A user's feed row as an associative array, or false (no lock)
    public static function forUser(\PDO $pdo, $user_id)
    {
        $stmt = $pdo->prepare("
            SELECT id, user_id, token_hash, include_domains, include_hosting, include_ssl, segment_id, include_costs,
                revision, last_used, insert_time, update_time
            FROM calendar_feeds
            WHERE user_id = :user_id");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: false;
    }

    // Every feed's last use (UTC), keyed by its owner's id, for the Users list
    public static function lastUsedByUser(\PDO $pdo)
    {
        $feeds = array();
        foreach ($pdo->query("
            SELECT user_id, last_used
            FROM calendar_feeds")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $feeds[(int) $row['user_id']] = (string) $row['last_used'];
        }
        return $feeds;
    }

    /*
     * The feed a token names, with its owner active, as an associative array, or false: looked up by the token's hash
     * (an indexed column), then the stored hash compared with hash_equals()
     */
    public static function findByToken(\PDO $pdo, $token)
    {
        if (!self::isToken($token)) return false;
        $hash = self::tokenHash($token);
        $stmt = $pdo->prepare("
            SELECT cf.id, cf.user_id, cf.token_hash, cf.include_domains, cf.include_hosting, cf.include_ssl, cf.segment_id,
                cf.include_costs, cf.revision, cf.last_used
            FROM calendar_feeds AS cf
            JOIN users AS u ON u.id = cf.user_id
            WHERE cf.token_hash = :token_hash
              AND u.active = '1'");
        $stmt->bindValue('token_hash', $hash, \PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$row || !hash_equals((string) $row['token_hash'], $hash)) return false;
        return $row;
    }

    /*
     * The last check before a fetch answers, once its body is built and its snapshot has ended: the feed's row read
     * again by id and token hash, with its owner's active flag and the administrator setting. Returns 'ok' when nothing
     * changed, 'saved' when the row is still there with the same token but another revision (a Save meanwhile, so the
     * app should try again), and 'gone' otherwise (a Reset, a Turn off, an inactive owner, or feeds turned off).
     */
    public static function lastCheck(\PDO $pdo, array $feed)
    {
        $stmt = $pdo->prepare("
            SELECT cf.revision, u.active, (SELECT allow_calendar_feeds FROM settings LIMIT 1) AS allowed
            FROM calendar_feeds AS cf
            JOIN users AS u ON u.id = cf.user_id
            WHERE cf.id = :id
              AND cf.token_hash = :token_hash");
        $stmt->bindValue('id', (int) $feed['id'], \PDO::PARAM_INT);
        $stmt->bindValue('token_hash', (string) $feed['token_hash'], \PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$row || (string) $row['active'] !== '1' || (int) $row['allowed'] !== 1) return 'gone';
        return (int) $row['revision'] === (int) $feed['revision'] ? 'ok' : 'saved';
    }

    /*
     * Best-effort usage tracking after a fetch: last_used (UTC) when it's more than LAST_USED_EVERY seconds old, only
     * on the row and revision the build used, so a token reset meanwhile never marks the new one as used, and a fetch
     * whose feed was saved meanwhile (which answers 503) doesn't either. Housekeeping, not an action, and never
     * recorded in the Change History. Any failure (such as a lock wait timeout) is ignored.
     */
    public static function noteUse(\PDO $pdo, array $feed, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        try {
            self::hook('last_used');
            $stmt = $pdo->prepare("
                UPDATE calendar_feeds
                SET last_used = :now
                WHERE id = :id
                  AND token_hash = :token_hash
                  AND revision = :revision
                  AND last_used < :hour_ago");
            $stmt->bindValue('now', gmdate('Y-m-d H:i:s', $now), \PDO::PARAM_STR);
            $stmt->bindValue('id', (int) $feed['id'], \PDO::PARAM_INT);
            $stmt->bindValue('token_hash', (string) $feed['token_hash'], \PDO::PARAM_STR);
            $stmt->bindValue('revision', (int) $feed['revision'], \PDO::PARAM_INT);
            $stmt->bindValue('hour_ago', gmdate('Y-m-d H:i:s', $now - self::LAST_USED_EVERY), \PDO::PARAM_STR);
            $stmt->execute();
            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (\Throwable $rollback) {
                }
            }
            return false;
        }
    }

    // ===== One build per feed =====

    /*
     * The named lock one feed's build holds. Named locks are shared by every database on the server, so it includes a
     * short hash of this database's name, as Hosting::lockName() does.
     */
    public static function lockName($feed_id)
    {
        // The ID as digits without leading zeros, not an int cast, so an ID above 2147483647 keeps its own lock on 32-bit
        // PHP
        $id = is_int($feed_id) || ctype_digit((string) $feed_id) ? ltrim((string) $feed_id, '0') : (string) (int) $feed_id;
        if ($id === '') $id = '0';
        return 'domainmod_calendar_' . substr(md5(defined('DB_NAME') ? DB_NAME : ''), 0, 12) . '_' . $id;
    }

    // Takes the feed's lock without waiting, and says whether it got it
    public static function lock(\PDO $pdo, $feed_id)
    {
        $stmt = $pdo->prepare("SELECT GET_LOCK(:lock_name, 0)");
        $stmt->bindValue('lock_name', self::lockName($feed_id), \PDO::PARAM_STR);
        $stmt->execute();
        $got = (int) $stmt->fetchColumn() === 1;
        $stmt->closeCursor();
        return $got;
    }

    // Lets go of the feed's lock (a failure, such as a lost connection, is ignored: the lock goes with it)
    public static function unlock(\PDO $pdo, $feed_id)
    {
        try {
            $stmt = $pdo->prepare("SELECT RELEASE_LOCK(:lock_name)");
            $stmt->bindValue('lock_name', self::lockName($feed_id), \PDO::PARAM_STR);
            $stmt->execute();
            $stmt->closeCursor();
        } catch (\Throwable $e) {
        }
    }

    // ===== The HTTP answer =====

    // Whether calendar.php answers this request method (anything else gets 405 with Allow: GET, HEAD)
    public static function methodAllowed($method)
    {
        return in_array((string) $method, array('GET', 'HEAD'), true);
    }

    // The weak ETag for a finished hash of the calendar without its DTSTAMP lines
    public static function etag($hash)
    {
        return 'W/"' . substr((string) $hash, 0, 32) . '"';
    }

    // Whether an If-None-Match header matches $etag, by the weak comparison (RFC 9110, section 13.1.2)
    public static function etagMatches($if_none_match, $etag)
    {
        $if_none_match = trim((string) $if_none_match);
        if ($if_none_match === '') return false;
        if ($if_none_match === '*') return true;
        $opaque = preg_replace('#^W/#', '', $etag);
        foreach (explode(',', $if_none_match) as $tag) {
            if (preg_replace('#^W/#', '', trim($tag)) === $opaque) return true;
        }
        return false;
    }

    // Calls the test hook at $point, when one is set
    public static function hook($point)
    {
        if (self::$test_hook !== null) call_user_func(self::$test_hook, $point);
    }

    // ===== Writes =====

    /*
     * Locks the rows an owner's own write needs, in the order User Profile's save takes them: the settings row (with the
     * administrator setting read from it), the provider's row when there is one, then the user's row with the columns
     * Sso::sessionStillValid() checks. Returns array($settings, $allowed, $problem), where $problem is '' when the user
     * row is active and the session still passes every sign-in check (the password hash and MFA stamp it signed in
     * with, and for an SSO session the provider's revision and the restore generation).
     */
    protected static function lockOwner(\PDO $pdo, array $session)
    {
        $settings = Sso::lockSettings($pdo);
        $allowed = $settings ? self::lockedAllowed($pdo) : false;
        $provider = Sso::hasProviderTable($pdo) ? Sso::lockProvider($pdo) : false;
        $stmt = $pdo->prepare("
            SELECT id, active, `password`, two_factor_stamp AS stamp, (username = :session_username) AS same_username
            FROM users
            WHERE id = :user_id
            FOR UPDATE");
        $stmt->bindValue('session_username', (string) ($session['s_username'] ?? ''), \PDO::PARAM_STR);
        $stmt->bindValue('user_id', (int) ($session['s_user_id'] ?? 0), \PDO::PARAM_INT);
        $stmt->execute();
        $user = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $problem = Sso::sessionStillValid($pdo, $session, $settings, $provider, $user);
        return array($settings, $allowed, $problem);
    }

    // The user's feed row with a locking read, inside the caller's transaction, or false
    protected static function lockFeed(\PDO $pdo, $user_id)
    {
        $stmt = $pdo->prepare("
            SELECT id, token_hash, include_domains, include_hosting, include_ssl, segment_id, include_costs, revision
            FROM calendar_feeds
            WHERE user_id = :user_id
            FOR UPDATE");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: false;
    }

    // Whether a segment with the id $segment_id exists (0, every item, always does)
    public static function segmentExists(\PDO $pdo, $segment_id)
    {
        if ((int) $segment_id === 0) return true;
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM segments
            WHERE id = :segment_id");
        $stmt->bindValue('segment_id', (int) $segment_id, \PDO::PARAM_INT);
        $stmt->execute();
        $exists = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();
        return $exists;
    }

    /*
     * Whether saving $choices over the stored $feed could show the calendar more than it showed before, which makes a
     * new address: any change of segment (to or from every item too), a type ticked that wasn't, or costs turned on
     */
    public static function isWider(array $feed, array $choices)
    {
        if ((int) $choices['segment_id'] !== (int) $feed['segment_id']) return true;
        foreach (array('include_domains', 'include_hosting', 'include_ssl', 'include_costs') as $column) {
            if ((int) $choices[$column] === 1 && (int) $feed[$column] !== 1) return true;
        }
        return false;
    }

    /*
     * The feed's choices from a form: each type ticked or not, the segment's id (0 for every item), and costs on or off.
     * $hosting_shown says whether the form showed the hosting services' choice (only once the database has the hosting
     * tables), and without it the stored value is kept.
     */
    public static function postedChoices(array $post, $hosting_shown, $stored = false)
    {
        $choices = array();
        foreach (array('include_domains', 'include_hosting', 'include_ssl', 'include_costs') as $column) {
            $choices[$column] = (int) (($post['new_' . $column] ?? '') === '1');
        }
        if (!$hosting_shown) $choices['include_hosting'] = $stored ? (int) $stored['include_hosting'] : 1;
        $segment = $post['new_segment_id'] ?? '0';
        $choices['segment_id'] = is_string($segment) && ctype_digit($segment) && strlen($segment) <= 10 ? (int) $segment : -1;
        return $choices;
    }

    /*
     * An owner's own write from the feed's page, in one transaction that starts the Change History first (which also
     * refuses while a restore holds the lock), then locks the rows (see lockOwner()), then the feed's row. $action is:
     *   'on'     makes a feed with the default choices (CHOICES), recorded as 'on'
     *   'save'   saves $choices (see postedChoices()), raising the revision, and when they're wider than the stored
     *            ones (isWider(), judged on the locked row), with a new token too, recorded as 'reset'. Otherwise it's
     *            recorded as 'changed' when anything changed.
     *   'reset'  gives the feed a new token, recorded as 'reset'
     *   'off'    deletes the feed, recorded as 'off'
     * Turn on, Reset, and a wider Save need feeds allowed on the locked settings row and no setupProblem() with the
     * locked Full DomainMOD URL and $host_header. Returns array('result' => ..., 'token' => new token or '', 'hash' =>
     * the feed's token hash or '', 'url' => the new address, built from that locked Full DomainMOD URL, or ''), where the result is 'ok', 'session' (the session no longer passes), 'off' (feeds
     * aren't allowed), 'setup' (setupProblem()), 'none' (no feed to change), 'exists' (a feed is already on), or
     * 'segment' (the chosen segment doesn't exist).
     */
    public static function ownerWrite(\PDO $pdo, array $session, $action, array $choices = array(), $host_header = '')
    {
        $user_id = (int) ($session['s_user_id'] ?? 0);
        $settings = false;
        $answer = function ($result, $token = '', $hash = '') use (&$settings) {
            $url = $token !== '' && $settings ? self::feedUrl($settings['full_url'], $token) : '';
            return array('result' => $result, 'token' => $token, 'hash' => $hash, 'url' => $url);
        };
        $time = new Time();

        self::hook('owner_write');
        $pdo->beginTransaction();
        try {
            $history_op = (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_ACCOUNT, $user_id);
            list($settings, $allowed, $problem) = self::lockOwner($pdo, $session);
            if ($problem !== '') {
                $pdo->rollBack();
                return $answer('session');
            }
            $feed = self::lockFeed($pdo, $user_id);
            $setup_ok = function () use ($allowed, $settings, $host_header) {
                if (!$allowed || self::isDemo()) return 'off';
                return self::setupProblem($settings ? $settings['full_url'] : '', $host_header) === '' ? '' : 'setup';
            };

            if ($action === 'on') {

                if ($feed) {
                    $pdo->rollBack();
                    return $answer('exists');
                }
                $refusal = $setup_ok();
                if ($refusal !== '') {
                    $pdo->rollBack();
                    return $answer($refusal);
                }
                $token = self::newToken();
                $hash = self::tokenHash($token);
                $stamp = $time->stamp();
                $stmt = $pdo->prepare("
                    INSERT INTO calendar_feeds
                    (user_id, token_hash, include_domains, include_hosting, include_ssl, segment_id, include_costs, revision,
                     insert_time, update_time)
                    VALUES
                    (:user_id, :token_hash, :include_domains, :include_hosting, :include_ssl, :segment_id, :include_costs, 0,
                     :insert_time, :update_time)");
                $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
                $stmt->bindValue('token_hash', $hash, \PDO::PARAM_STR);
                foreach (self::CHOICES as $column => $value) $stmt->bindValue($column, $value, \PDO::PARAM_INT);
                $stmt->bindValue('insert_time', $stamp, \PDO::PARAM_STR);
                $stmt->bindValue('update_time', $stamp, \PDO::PARAM_STR);
                $stmt->execute();
                $history_op->event('user', $user_id, 'calendar_feed', self::EVENT_ON);

            } elseif ($action === 'reset' || $action === 'save') {

                if (!$feed) {
                    $pdo->rollBack();
                    return $answer('none');
                }
                $wider = $action === 'reset' || self::isWider($feed, $choices);
                $token = '';
                $hash = (string) $feed['token_hash'];
                if ($wider) {
                    $refusal = $setup_ok();
                    if ($refusal !== '') {
                        $pdo->rollBack();
                        return $answer($refusal);
                    }
                    $token = self::newToken();
                    $hash = self::tokenHash($token);
                }
                if ($action === 'save' && !self::segmentExists($pdo, $choices['segment_id'])) {
                    $pdo->rollBack();
                    return $answer('segment');
                }
                $new = $action === 'save' ? $choices : array_intersect_key($feed, self::CHOICES);
                $changed = false;
                foreach (self::CHOICES as $column => $default) {
                    if ((int) $new[$column] !== (int) $feed[$column]) $changed = true;
                }
                $stmt = $pdo->prepare("
                    UPDATE calendar_feeds
                    SET token_hash = :token_hash,
                        include_domains = :include_domains,
                        include_hosting = :include_hosting,
                        include_ssl = :include_ssl,
                        segment_id = :segment_id,
                        include_costs = :include_costs,
                        revision = revision + 1,
                        update_time = :update_time
                    WHERE id = :id");
                $stmt->bindValue('token_hash', $hash, \PDO::PARAM_STR);
                foreach (self::CHOICES as $column => $default) $stmt->bindValue($column, (int) $new[$column], \PDO::PARAM_INT);
                $stmt->bindValue('update_time', $time->stamp(), \PDO::PARAM_STR);
                $stmt->bindValue('id', (int) $feed['id'], \PDO::PARAM_INT);
                $stmt->execute();
                if ($wider) {
                    $history_op->event('user', $user_id, 'calendar_feed', self::EVENT_RESET);
                } elseif ($changed) {
                    $history_op->event('user', $user_id, 'calendar_feed', self::EVENT_CHANGED);
                }

            } elseif ($action === 'off') {

                if (!$feed) {
                    $pdo->rollBack();
                    return $answer('none');
                }
                self::deleteFeed($pdo, (int) $feed['id']);
                $history_op->event('user', $user_id, 'calendar_feed', self::EVENT_OFF);
                $token = '';
                $hash = '';

            } else {

                $pdo->rollBack();
                return $answer('none');

            }

            $history_op->finish();
            $pdo->commit();
            return $answer('ok', $token, $hash);

        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    protected static function deleteFeed(\PDO $pdo, $feed_id)
    {
        $stmt = $pdo->prepare("
            DELETE FROM calendar_feeds
            WHERE id = :id");
        $stmt->bindValue('id', (int) $feed_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /*
     * Inside the caller's transaction (with its Change History operation, after the user's row is locked): deletes the
     * user's feed, if they have one, and records it as turned off. Edit User's save calls it when it makes a user
     * inactive, so reactivating them never brings an old address back. Returns whether there was a feed.
     */
    public static function deleteForUser(\PDO $pdo, $history_op, $user_id)
    {
        $feed = self::lockFeed($pdo, $user_id);
        if (!$feed) return false;
        self::deleteFeed($pdo, (int) $feed['id']);
        $history_op->event('user', (int) $user_id, 'calendar_feed', self::EVENT_OFF);
        return true;
    }

    /*
     * Inside the caller's transaction (with its Change History operation, after the settings row is locked): deletes
     * every feed, recording one 'off' event for each owner, when an administrator turns calendar feeds off. Turning them
     * back on later never brings an old address back.
     */
    public static function deleteAll(\PDO $pdo, $history_op)
    {
        $owners = $pdo->query("
            SELECT user_id
            FROM calendar_feeds
            ORDER BY user_id
            FOR UPDATE")->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->exec("DELETE FROM calendar_feeds");
        foreach ($owners as $owner_id) {
            $history_op->event('user', (int) $owner_id, 'calendar_feed', self::EVENT_OFF);
        }
        return count($owners);
    }

    /*
     * An administrator's Turn Off Calendar Feed for another user (Edit User), in one transaction that starts the Change
     * History, takes the settings row and the provider's row (Sso::lockForAdmin()), and goes ahead only when
     * Sso::actorProblem() finds nothing, as Edit User's delete does. Returns 'ok', 'actor', or 'none' (no feed).
     */
    public static function adminTurnOff(\PDO $pdo, array $session, $user_id)
    {
        $pdo->beginTransaction();
        try {
            $history_op = (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_ADMIN, (int) ($session['s_user_id'] ?? 0));
            list($settings, $provider) = Sso::lockForAdmin($pdo);
            if (Sso::actorProblem($pdo, $session, $settings, $provider) !== '') {
                $pdo->rollBack();
                return 'actor';
            }
            if (!self::deleteForUser($pdo, $history_op, $user_id)) {
                $pdo->rollBack();
                return 'none';
            }
            $history_op->finish();
            $pdo->commit();
            return 'ok';
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /*
     * The new address the settings page shows once, from the session (SESSION_KEY), or '': only while it's this user's
     * and still matches the stored feed's token hash and the current Full DomainMOD URL ($full_url). One that no longer
     * matches (the feed was reset or turned off elsewhere, or the installation moved to another address) is dropped from
     * the session, so an address at an old origin is never shown.
     */
    public static function newAddress(array &$session, $feed, $full_url)
    {
        $held = $session[self::SESSION_KEY] ?? null;
        if (!is_array($held)) return '';
        $url = (string) ($held['url'] ?? '');
        $token = substr($url, strlen(self::feedUrl($full_url, '')));
        if ((int) ($held['user_id'] ?? 0) !== (int) ($session['s_user_id'] ?? -1) || !$feed
            || !hash_equals((string) $feed['token_hash'], (string) ($held['token_hash'] ?? ''))
            || !self::isToken($token) || !hash_equals(self::feedUrl($full_url, $token), $url)
            || !hash_equals((string) $feed['token_hash'], self::tokenHash($token))) {
            unset($session[self::SESSION_KEY]);
            return '';
        }
        return (string) ($held['url'] ?? '');
    }

    // The mark the Done button posts, so Done only dismisses the address its page showed (one from a later reset in
    // another tab stays shown). It's derived from the token's hash, never the token.
    public static function addressMark($token_hash)
    {
        return substr(hash('sha256', 'calendar-feed-done|' . (string) $token_hash), 0, 16);
    }

    // Whether $mark (posted by Done) is the mark of the address held in $session
    public static function marksHeld(array $session, $mark)
    {
        $held = $session[self::SESSION_KEY] ?? null;
        if (!is_array($held) || !is_string($mark) || $mark === '') return false;
        return hash_equals(self::addressMark($held['token_hash'] ?? ''), $mark);
    }

    // ===== Building the calendar =====

    /*
     * Everything an event needs that's the same for every event in one build: 'today' (the owner's), 'hosting_today'
     * (the hosting date, Hosting::hostingDate()), 'range' and 'hosting_range' (see range()), 'costs' (whether costs are
     * shown), 'currency' (array(symbol, order, space), the owner's), 'formatter' (the Currency that formats the
     * costs, made once per build), 'rtl' (whether the owner's language is right to left), 'uid' (array(install id,
     * host), see installId() and uidHost()), and 'base' (the address the events' links start with, the Full DomainMOD
     * URL, or '' when it isn't a plain https address of this installation, so the events then have no links).
     */
    public static function context(array $values)
    {
        return array_merge(array('today' => '', 'hosting_today' => '', 'range' => array('', ''), 'hosting_range' => array('', ''),
            'costs' => false, 'currency' => array('', '0', '0'), 'formatter' => null, 'rtl' => false,
            'uid' => array('', 'localhost'), 'base' => ''), $values);
    }

    // An item's page on this installation, or '' (no link) when there's no usable Full DomainMOD URL
    protected static function itemUrl(array $context, $path)
    {
        return $context['base'] === '' ? '' : $context['base'] . $path;
    }

    // Stored text (names and the like are stored with their special characters encoded) decoded once, as plain text
    public static function plain($text)
    {
        return html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8');
    }

    // A name isolated as left-to-right text (U+2066 and U+2069 around it) in a right-to-left owner's calendar, as
    // Layout::ltr() does on a page
    public static function isolate($text, array $context)
    {
        return $context['rtl'] ? "\u{2066}" . $text . "\u{2069}" : $text;
    }

    // One description line, such as "Registrar: Porkbun"
    protected static function fact($label, $value)
    {
        // TRANSLATORS: One line of a calendar feed event's description. %1$s is a label, such as "Registrar", and %2$s its value.
        return sprintf(_('%1$s: %2$s'), $label, $value);
    }

    // The renewal cost line, or '' when costs aren't shown: the cost in the owner's currency, or why there's none
    protected static function costFact($row, array $context)
    {
        if (!$context['costs']) return '';
        if (!$row->has_fee) {
            $value = _('No fee');
        } elseif (!$row->has_rate) {
            $value = _('No rate');
        } else {
            $value = ($context['formatter'] ?? new Currency())->format((float) $row->converted_cost, $context['currency'][0],
                $context['currency'][1], $context['currency'][2], $context['rtl']);
        }
        return self::fact(_('Renewal Cost'), $value);
    }

    // The account, as the Renewal Calendar shows it (the username, or '' when there's none)
    protected static function account($username)
    {
        return self::plain($username);
    }

    // The description's lines, leaving out any fact with no value
    protected static function description(array $facts)
    {
        return implode("\n", array_values(array_filter($facts, function ($fact) {
            return $fact !== '';
        })));
    }

    // A fact, or '' when its value is empty
    protected static function factIf($label, $value)
    {
        return (string) $value !== '' ? self::fact($label, $value) : '';
    }

    protected static function uid($kind, $id, array $context, $date = '')
    {
        return $kind . '-' . (int) $id . ($date !== '' ? '-' . Ical::date($date) : '') . '-' . $context['uid'][0] . '@' . $context['uid'][1];
    }

    /*
     * A domain's event (from a Reporting::renewalDomains() row) on its expiry date, or null when the date is outside the
     * range. Overdue when the date is before the owner's today.
     */
    public static function domainEvent($row, array $context)
    {
        if (!self::inRange($row->expiry_date, $context['range'])) return null;
        $name = self::isolate(self::plain($row->domain), $context);
        $summary = $row->expiry_date < $context['today']
            // TRANSLATORS: A calendar feed event's title for a domain whose expiry date has passed. %s is the domain.
            ? sprintf(_('Domain expires: %s (overdue)'), $name)
            // TRANSLATORS: A calendar feed event's title for a domain's expiry date. %s is the domain.
            : sprintf(_('Domain expires: %s'), $name);
        return array('uid' => self::uid('domain', $row->id, $context), 'date' => $row->expiry_date, 'summary' => $summary,
            'description' => self::description(array(
                self::factIf(_('Registrar'), self::plain($row->registrar_name)),
                self::factIf(_('Account'), self::account($row->username)),
                self::fact(_('Auto-Renewal'), (int) $row->autorenew === 1 ? _('On') : _('Off')),
                self::factIf(_('Owner'), self::plain($row->owner_name)),
                self::costFact($row, $context))),
            'url' => self::itemUrl($context, '/domains/edit.php?did=' . (int) $row->id),
            'categories' => array('DomainMOD', _('Domain')));
    }

    /*
     * An SSL certificate's events (from a Reporting::renewalCerts() row): its renewal on its renewal date, and when its
     * installed certificate expires before its order ends (SslOrderDate::reissueFirst()), a Reissue event on its Expiry
     * Date, with no cost, each only when its own date is in the range, as the Renewal Calendar checks them separately
     */
    public static function sslEvents($row, array $context)
    {
        $events = array();
        $name = self::isolate(self::plain($row->name), $context);
        $facts = array(
            self::factIf(_('Provider'), self::plain($row->provider_name)),
            self::factIf(_('Account'), self::account($row->username)),
            self::factIf(_('Type'), self::plain($row->type)),
            self::factIf(_('Owner'), self::plain($row->owner_name)),
            self::factIf(_('Domain'), self::isolate(self::plain($row->domain), $context)));
        $url = self::itemUrl($context, '/ssl/edit.php?sslcid=' . (int) $row->id);
        $categories = array('DomainMOD', _('SSL Certificate'));

        if (self::inRange($row->renewal_date, $context['range'])) {
            $summary = $row->renewal_date < $context['today']
                // TRANSLATORS: A calendar feed event's title for an SSL certificate whose renewal date has passed. %s is the certificate's name.
                ? sprintf(_('SSL certificate renewal: %s (overdue)'), $name)
                // TRANSLATORS: A calendar feed event's title for an SSL certificate's renewal date. %s is the certificate's name.
                : sprintf(_('SSL certificate renewal: %s'), $name);
            $events[] = array('uid' => self::uid('ssl', $row->id, $context), 'date' => $row->renewal_date,
                'summary' => $summary, 'description' => self::description(array_merge($facts, array(self::costFact($row, $context)))),
                'url' => $url, 'categories' => $categories);
        }

        if (SslOrderDate::reissueFirst((array) $row) && self::isDate((string) $row->order_expiry_date)
            && self::inRange($row->expiry_date, $context['range'])) {
            $summary = $row->expiry_date < $context['today']
                // TRANSLATORS: A calendar feed event's title for an SSL certificate to reissue whose expiry date has passed. %s is the certificate's name.
                ? sprintf(_('SSL certificate reissue: %s (overdue)'), $name)
                // TRANSLATORS: A calendar feed event's title for an SSL certificate to reissue before its order ends, on its expiry date. %s is the certificate's name.
                : sprintf(_('SSL certificate reissue: %s'), $name);
            // The same wording as the expiration email, which says to renew the order once it has ended
            $reissue = SslOrderDate::emailNote((array) $row, $context['today']);
            $events[] = array('uid' => self::uid('ssl-reissue', $row->id, $context), 'date' => $row->expiry_date,
                'summary' => $summary, 'description' => self::description(array_merge(array($reissue), $facts)),
                'url' => $url, 'categories' => $categories);
        }

        return $events;
    }

    /*
     * A hosting service's events (from a HostingReport::services() row): one on each projected renewal in the hosting
     * range (Hosting::renewalsInRange(), the stored date and each later term), or for a billing term DomainMOD doesn't
     * know, only the stored date, as the Renewal Calendar adds it. Only the stored date can be overdue or waiting for its
     * renewal to be confirmed (Hosting::renewalState(), judged by the hosting date), never a projected renewal. Each
     * renewal date has its own UID, which stays the same when the service is renewed.
     */
    public static function hostingEvents($service, array $context)
    {
        if (!self::isDate((string) $service->expiry_date)) return array();
        if (Hosting::validTerm($service->billing_term)) {
            $dates = Hosting::renewalsInRange($service->expiry_date, $service->billing_term, $service->renewal_day,
                $context['hosting_range'][0], $context['hosting_range'][1]);
        } else {
            $dates = self::inRange($service->expiry_date, $context['hosting_range']) ? array($service->expiry_date) : array();
        }
        if (!$dates) return array();

        $name = self::isolate(self::plain($service->name), $context);
        $description = self::description(array(
            self::factIf(_('Provider'), self::plain($service->provider_name)),
            self::factIf(_('Account'), self::account($service->username)),
            self::factIf(_('Type'), self::plain($service->type)),
            self::fact(_('Auto-Renewal'), (int) $service->autorenew === 1 ? _('On') : _('Off')),
            self::factIf(_('Owner'), self::plain($service->owner_name)),
            self::costFact($service, $context)));
        $events = array();
        foreach ($dates as $date) {
            $state = $date === (string) $service->expiry_date ? Hosting::renewalState($service->active, $service->autorenew,
                $date, $service->billing_term, $context['hosting_today']) : '';
            if ($state === Hosting::STATE_OVERDUE) {
                // TRANSLATORS: A calendar feed event's title for a hosting service whose renewal date has passed. %s is the service's name.
                $summary = sprintf(_('Hosting renewal: %s (overdue)'), $name);
            } elseif ($state === Hosting::STATE_CONFIRM) {
                // TRANSLATORS: A calendar feed event's title for a hosting service whose renewal date has passed and whose renewal is waiting to be confirmed. %s is the service's name.
                $summary = sprintf(_('Hosting renewal: %s (confirm renewal)'), $name);
            } else {
                // TRANSLATORS: A calendar feed event's title for a hosting service's renewal date. %s is the service's name.
                $summary = sprintf(_('Hosting renewal: %s'), $name);
            }
            $events[] = array('uid' => self::uid('hosting', $service->id, $context, $date), 'date' => $date,
                'summary' => $summary, 'description' => $description,
                'url' => self::itemUrl($context, '/hosting/edit.php?hsid=' . (int) $service->id),
                'categories' => array('DomainMOD', _('Hosting Service')));
        }
        return $events;
    }

    /*
     * The calendar's opening lines, in the owner's language: its name, description, and refresh hints (see
     * Ical::calendarStart())
     */
    public static function calendarStart()
    {
        return Ical::calendarStart('-//DomainMOD//Renewal Feed ' . (defined('SOFTWARE_VERSION') ? SOFTWARE_VERSION : '') . '//EN',
            // TRANSLATORS: The name calendar apps show for the calendar feed
            _('DomainMOD Renewals'),
            // TRANSLATORS: The description calendar apps show for the calendar feed
            _('Renewal dates of domains, hosting services, and SSL certificates in DomainMOD'), self::REFRESH);
    }

    /*
     * Writes $text to $stream and adds $hashed (the same text without its DTSTAMP line) to the ETag's hash. A write that
     * fails or comes up short throws, so the request ends with 503 before any header is sent.
     */
    public static function write($stream, $hash, $text, $hashed = null)
    {
        self::hook('write');
        $written = fwrite($stream, $text);
        if ($written === false || $written !== strlen($text)) throw new \RuntimeException('The calendar feed could not be written');
        hash_update($hash, $hashed ?? $text);
    }

    // Writes one event (see Ical::event()) to $stream, its hash without the DTSTAMP line
    public static function writeEvent($stream, $hash, array $event, $stamp_time)
    {
        $parts = Ical::event($event, $stamp_time);
        self::write($stream, $hash, Ical::withStamp($parts), $parts[0]);
    }

    /*
     * Builds the calendar for $feed (findByToken()'s row) into $stream, adding everything but its DTSTAMP lines to $hash.
     * The caller has already done the small lookups that need no snapshot and switched gettext to the owner's language,
     * and gives them as $owner: 'timezone', 'currency' (array(symbol, order, space)), 'rtl', and 'segment_exists'. The
     * hosting services are read first (one small row per service) and written service by service, then the domains to
     * the end, then the certificates, each a row at a time unbuffered (Reporting::eachRow()), so memory stays bounded
     * however many there are. A deleted segment never widens the feed: it then has no events. Returns how many events it
     * wrote.
     */
    public static function build(\PDO $pdo, array $feed, array $owner, $full_url, $host_header, $stream, $hash, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $today = self::todayIn($owner['timezone'], $now);
        $hosting_available = Hosting::isAvailable($pdo);
        $hosting_today = $hosting_available ? Hosting::hostingDate($pdo, $now, true) : $today;
        $context = self::context(array('today' => $today, 'hosting_today' => $hosting_today, 'range' => self::range($today),
            'hosting_range' => self::range($hosting_today), 'costs' => (int) $feed['include_costs'] === 1,
            'currency' => $owner['currency'], 'formatter' => (int) $feed['include_costs'] === 1 ? new Currency() : null,
            'rtl' => (bool) $owner['rtl'],
            'uid' => array(self::installId($full_url), self::uidHost($full_url, $host_header)),
            'base' => Sso::addressProblem($full_url) === '' ? Sso::baseUrl($full_url) : ''));
        $user_id = (int) $feed['user_id'];
        $segment_id = (int) $feed['segment_id'];

        self::write($stream, $hash, self::calendarStart());
        $count = 0;

        if ($owner['segment_exists']) {

            if ($hosting_available && (int) $feed['include_hosting'] === 1) {
                $services = (new HostingReport($pdo, $user_id))->services($context['hosting_range'][1], $segment_id);
                foreach ($services as $index => $service) {
                    foreach (self::hostingEvents($service, $context) as $event) {
                        self::writeEvent($stream, $hash, $event, $now);
                        $count++;
                    }
                    unset($services[$index]);
                }
                unset($services);
            }

            $reporting = new Reporting();
            // The queries' ends are exclusive (the day after the range's last day)
            $end = Hosting::addDays($context['range'][1], 1);

            if ((int) $feed['include_domains'] === 1) {
                foreach ($reporting->renewalDomainsEach($end, $context['range'][0], $segment_id, $user_id) as $row) {
                    self::hook('domain');
                    $event = self::domainEvent($row, $context);
                    if ($event === null) continue;
                    self::writeEvent($stream, $hash, $event, $now);
                    $count++;
                }
            }

            if ((int) $feed['include_ssl'] === 1) {
                foreach ($reporting->renewalCertsEach($end, 'expiry_date', $context['range'][0], $segment_id, $user_id) as $row) {
                    foreach (self::sslEvents($row, $context) as $event) {
                        self::writeEvent($stream, $hash, $event, $now);
                        $count++;
                    }
                }
            }

        }

        self::write($stream, $hash, Ical::calendarEnd());
        return $count;
    }

    /*
     * The owner's settings the build needs, read inside its snapshot before the first unbuffered cursor opens: their
     * language (only when it's installed, otherwise ''), time zone, and currency (array(symbol, order, space), or the
     * code itself when the currency is gone)
     */
    public static function ownerSettings(\PDO $pdo, $user_id)
    {
        $stmt = $pdo->prepare("
            SELECT us.default_language, us.default_timezone, us.default_currency, c.symbol, c.symbol_order,
                c.symbol_space, (SELECT COUNT(*) FROM languages AS l WHERE l.language = us.default_language) AS installed
            FROM user_settings AS us
            LEFT JOIN currencies AS c ON c.currency = us.default_currency
            WHERE us.user_id = :user_id
            ORDER BY us.id
            LIMIT 1");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$row) return array('language' => '', 'timezone' => 'UTC', 'currency' => array('', '0', '0'));
        return array('language' => (int) $row['installed'] > 0 ? (string) $row['default_language'] : '',
            'timezone' => (string) $row['default_timezone'],
            'currency' => $row['symbol'] !== null ? array((string) $row['symbol'], (string) $row['symbol_order'],
                (string) $row['symbol_space']) : array((string) $row['default_currency'], '1', '1'));
    }

    // Switches gettext to $language with the same calls init.inc.php makes, for the rest of the request
    public static function useLanguage($language)
    {
        if ((string) $language === '') return;
        putenv('LANG=' . $language);
        putenv('LC_ALL=' . $language);
        setlocale(LC_ALL, $language);
    }

} //@formatter:on
