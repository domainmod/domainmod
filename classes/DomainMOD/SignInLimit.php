<?php
/**
 * /classes/DomainMOD/SignInLimit.php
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
 * Limits on wrong passwords and password reset requests (see .data/plans/SIGNIN-LOG-PLAN.local.md, section 3,
 * "Limits on wrong passwords"), kept in their own small table apart from the Sign-in Log, which they never read. Each
 * row is a keyed hash (hash_hmac() with settings.sign_in_limit_key) of a name, an address, an account and address pair,
 * or a reset counter, never the name or address itself.
 *
 * - A name: NAME_LIMIT failures in a WINDOW_SECONDS window lock it for LOCK_SECONDS, doubling with each further lock
 *   within BACKOFF_SECONDS, to at most NAME_MAX_LOCK a lock. Names lock whether or not an account has them.
 * - An address: ADDRESS_LIMIT failures lock it the same way, to at most ADDRESS_MAX_LOCK a lock. Special-purpose
 *   addresses (NO_LIMIT_RANGES), most likely a proxy or a Docker gateway every visitor shares, have no address limit.
 * - A pair: an account that finished a password sign-in from an address in the last PAIR_SECONDS gets past that
 *   address's lock (its name limit still applies).
 * - Reset requests: RESET_ADDRESS_LIMIT an hour from an address and RESET_NAME_LIMIT links an hour for an account.
 *
 * When the limits can't be used (before the database update, or when the key, a read, or a write fails or times out),
 * an attempt goes on without a limit, with the error in PHP's error log once per request, and once one operation has
 * failed the rest of the request's operations are skipped. Every operation runs with the Sign-in Log's 2-second lock
 * waits (SignInLog::withLockWaits()) and is its own short transaction.
 */
class SignInLimit
{
    // The release whose database update adds the table
    const AVAILABLE_FROM = '5.01.0';

    const KINDS = array('name', 'address', 'pair', 'reset_name', 'reset_addr');

    const WINDOW_SECONDS = 900;
    const NAME_LIMIT = 10;
    const ADDRESS_LIMIT = 30;
    const LOCK_SECONDS = 900;
    const NAME_MAX_LOCK = 3600;
    const ADDRESS_MAX_LOCK = 86400;
    const BACKOFF_SECONDS = 86400;
    const MAX_LOCK_COUNT = 10;
    const PAIR_SECONDS = 2592000;
    const RESET_WINDOW = 3600;
    const RESET_NAME_LIMIT = 3;
    const RESET_ADDRESS_LIMIT = 10;
    // Expired rows each counting write removes, and the daily cleanup's batch
    const PRUNE_EXPIRED = 100;
    const PRUNE_BATCH = 5000;
    // The most remembered-device cookies one request's lookup takes
    const MAX_DEVICE_COOKIES = 50;

    // Special-purpose addresses with no address limit (an IPv4 address mapped into IPv6 is already stored as IPv4)
    const NO_LIMIT_RANGES = '0.0.0.0/8, 10.0.0.0/8, 100.64.0.0/10, 127.0.0.0/8, 169.254.0.0/16, 172.16.0.0/12,
        192.0.0.0/24, 192.0.2.0/24, 192.168.0.0/16, 198.18.0.0/15, 198.51.100.0/24, 203.0.113.0/24, 224.0.0.0/3, ::/128,
        ::1/128, fc00::/7, fe80::/10, ff00::/8, 2001:db8::/32';

    protected static $available = array();
    // Whether an operation in this request has failed (the rest are then skipped)
    protected static $failed = false;
    // The key and the username column's character set and collation, read once per request (null before, false when
    // they can't be read)
    protected static $key = null;
    protected static $collation = null;

    // The table, as install/go.php, the database update, and the restore's clean-up create it
    public static function tableSql()
    {
        return "
        CREATE TABLE IF NOT EXISTS `sign_in_limits` (
            `kind` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `key_hash` CHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `failures` SMALLINT(5) UNSIGNED NOT NULL DEFAULT '0',
            `window_start` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `locked_until` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `lock_count` TINYINT(3) UNSIGNED NOT NULL DEFAULT '0',
            `last_lock` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `expires` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY (`kind`, `key_hash`),
            KEY `expires` (`expires`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
    }

    /*
     * Whether the limits can be used: the database version is AVAILABLE_FROM or later, then the table, worked out once
     * per request for each connection. Any error answers false.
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
            $available = $version !== '' && version_compare($version, self::AVAILABLE_FROM, '>=');
            if ($available) {
                $stmt = $pdo->query("
                    SELECT COUNT(*)
                    FROM INFORMATION_SCHEMA.TABLES
                    WHERE TABLE_SCHEMA = DATABASE()
                      AND TABLE_NAME = 'sign_in_limits'");
                $available = (int) $stmt->fetchColumn() > 0;
                $stmt->closeCursor();
            }
        } catch (\Throwable $e) {
            $available = false;
        }

        return self::$available[$key] = $available;
    }

    public static function resetAvailable()
    {
        self::$available = array();
        // The keying secret too, which a restore can replace
        self::$key = null;
    }

    // Puts the request's state back, for the tests
    public static function resetForTests()
    {
        self::$available = array();
        self::$failed = false;
        self::$key = null;
        self::$collation = null;
    }

    public static function now()
    {
        return SignInLog::now();
    }

    /*
     * Runs one limits operation with the Sign-in Log's lock waits, or returns $fallback without running it when the
     * limits aren't available or an earlier operation in this request failed. A failure or timeout is logged once,
     * skips the rest of the request's operations, and returns $fallback.
     */
    protected static function run($pdo, callable $work, $fallback = null)
    {
        if (self::$failed) return $fallback;
        try {
            if (!self::isAvailable($pdo)) return $fallback;
            return SignInLog::withLockWaits($pdo, $work);
        } catch (\Throwable $e) {
            self::fail($e);
            if ($pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (\Throwable $rollback) {
                }
            }
            return $fallback;
        }
    }

    // Notes a failed operation, logging it once
    protected static function fail($e)
    {
        if (!self::$failed) {
            error_log('DomainMOD: the sign-in limits could not be used: ' . ($e instanceof \Throwable ? $e->getMessage() : (string) $e));
        }
        self::$failed = true;
    }

    // ===== Keys =====

    // The keying secret (settings.sign_in_limit_key), or false when it can't be read or isn't a 64-character value
    protected static function key($pdo)
    {
        if (self::$key === null) {
            $value = $pdo->query("SELECT sign_in_limit_key FROM settings LIMIT 1")->fetchColumn();
            self::$key = is_string($value) && preg_match('/^[0-9a-f]{64}$/D', $value) === 1 ? $value : false;
        }
        if (self::$key === false) throw new \RuntimeException('The sign-in limit key is missing');
        return self::$key;
    }

    // The keyed hash of a kind and its value
    public static function hashFor($kind, $value, $key)
    {
        return hash_hmac('sha256', $kind . '|' . $value, $key);
    }

    /*
     * A name's value for its key: WEIGHT_STRING() of $name converted to users.username's character set and collation
     * (read once per request and checked against a fixed pattern before it goes into the SQL). The sign-in passes the
     * matched account's stored username, or the typed name when no account matched, so every spelling the lookup treats
     * as a real account's name shares its counter, whatever the collation's padding. Throws when the collation can't be
     * read, so the attempt has no name limit (see run()).
     */
    public static function nameValue($pdo, $name)
    {
        if (self::$collation === null) {
            $stmt = $pdo->query("
                SELECT CHARACTER_SET_NAME, COLLATION_NAME
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'users'
                  AND COLUMN_NAME = 'username'");
            $row = $stmt->fetch(\PDO::FETCH_NUM);
            $stmt->closeCursor();
            self::$collation = is_array($row) && preg_match('/^[a-z0-9_]{1,64}$/D', (string) $row[0]) === 1
                && preg_match('/^[a-z0-9_]{1,64}$/D', (string) $row[1]) === 1 ? array((string) $row[0], (string) $row[1]) : false;
        }
        if (self::$collation === false) throw new \RuntimeException("The username column's collation can't be read");

        list($charset, $collation) = self::$collation;
        $stmt = $pdo->prepare("SELECT HEX(WEIGHT_STRING(CONVERT(:name USING " . $charset . ") COLLATE " . $collation . "))");
        $stmt->bindValue('name', (string) $name, \PDO::PARAM_STR);
        $stmt->execute();
        $weight = $stmt->fetchColumn();
        $stmt->closeCursor();
        if (!is_string($weight)) throw new \RuntimeException("A username's weight can't be read");
        return $weight;
    }

    /*
     * The name a sign-in's counter is keyed from: the matched account's stored username ($stored), or, when no account
     * matched, the typed name cut the way the lookup's comparison ignores its end, so another spelling behaves the same
     * for a real name and an unknown one: trailing space separators and Unicode format characters are removed, and the
     * cut name is used only when the database says it equals the typed one in users.username's collation (asked for
     * every attempt, so the work is the same for every name).
     */
    public static function keyName($pdo, $typed, $stored)
    {
        $typed = (string) $typed;
        $cut = self::cutName($typed);
        self::nameValue($pdo, '');
        list($charset, $collation) = self::$collation;
        $stmt = $pdo->prepare("SELECT CONVERT(:typed USING " . $charset . ") COLLATE " . $collation
            . " = CONVERT(:cut USING " . $charset . ") COLLATE " . $collation);
        $stmt->bindValue('typed', $typed, \PDO::PARAM_STR);
        $stmt->bindValue('cut', $cut, \PDO::PARAM_STR);
        $stmt->execute();
        $equal = (int) $stmt->fetchColumn() === 1;
        $stmt->closeCursor();
        if ($stored !== null) return (string) $stored;
        return $equal ? $cut : $typed;
    }

    /*
     * A typed name without its trailing space separators and Unicode format characters (a plain, no-break, or
     * zero-width space)
     */
    public static function cutName($typed)
    {
        $cut = preg_replace('/[\p{Zs}\p{Cf}]+$/u', '', (string) $typed);
        return is_string($cut) ? $cut : rtrim((string) $typed, ' ');
    }

    /*
     * An address for its limit: the client's address (SignInLog::clientIp()), an IPv6 address cut to its /64 network,
     * or null when it's '' or a special-purpose address (no address limit)
     */
    public static function addressValue($ip)
    {
        $ip = SignInLog::normalizeIp($ip);
        if ($ip === '' || SignInLog::inRanges($ip, SignInLog::parseRanges(self::NO_LIMIT_RANGES))) return null;
        $packed = inet_pton($ip);
        if (strlen($packed) === 16) return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
        return $ip;
    }

    // ===== The check =====

    /*
     * The check before any password check (index.php): reads the name's, the address's, and the pair's rows in one
     * statement, the same way for every name. $stored is the matched account's stored username, or null when no account
     * matched, and the name is keyed as keyName() says. Returns array('refused' => whether a lock stops the password
     * check, 'paired_locked' => whether a pair row let the attempt past an address lock (its wrong password still shows
     * the lock), 'minutes' => the minutes left on the longer lock (the same whether or not a pair
     * row applies, so a paired account doesn't stand out), 'count' => the row keys a failure may count, 'name' => the name's key or null). $device is whether a remembered device passes over every
     * lock. With no limits (not available, or a failure), nothing is refused and nothing counts.
     */
    public static function check($pdo, $typed, $stored, $ip, $user_id, $device)
    {
        $none = array('refused' => false, 'paired_locked' => false, 'minutes' => 0, 'count' => array(), 'name' => null);
        return self::run($pdo, function () use ($pdo, $typed, $stored, $ip, $user_id, $device, $none) {
            $key = self::key($pdo);
            $now = self::now();
            $keys = array();
            // The demo's one name would let anyone lock it for everyone, so the demo has no name limit
            $demo = !defined('DEMO_INSTALLATION') || DEMO_INSTALLATION;
            if (!$demo) $keys['name'] = self::hashFor('name', self::nameValue($pdo, self::keyName($pdo, $typed, $stored)), $key);
            $address = self::addressValue($ip);
            if ($address !== null) {
                $keys['address'] = self::hashFor('address', $address, $key);
                $keys['pair'] = self::hashFor('pair', (int) $user_id . '|' . $address, $key);
            }
            if ($keys === array()) return $none;

            $where = array();
            $values = array();
            $i = 0;
            foreach ($keys as $kind => $hash) {
                $where[] = "(kind = :kind" . $i . " AND key_hash = :key_hash" . $i . ")";
                $values['kind' . $i] = $kind;
                $values['key_hash' . $i] = $hash;
                $i++;
            }
            $stmt = $pdo->prepare("
                SELECT kind, locked_until, expires
                FROM sign_in_limits
                WHERE " . implode(' OR ', $where));
            foreach ($values as $name => $value) $stmt->bindValue($name, $value, \PDO::PARAM_STR);
            $stmt->execute();
            $rows = array();
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) $rows[$row['kind']] = $row;
            $stmt->closeCursor();

            $name_until = isset($rows['name']) && (int) $rows['name']['locked_until'] > $now ? (int) $rows['name']['locked_until'] : 0;
            $address_until = isset($rows['address']) && (int) $rows['address']['locked_until'] > $now ? (int) $rows['address']['locked_until'] : 0;
            $paired = isset($rows['pair']) && (int) $rows['pair']['expires'] > $now;
            $minutes = max(1, (int) ceil((max($name_until, $address_until) - $now) / 60));

            $count = array();
            $result = array('refused' => false, 'paired_locked' => false, 'minutes' => $minutes, 'name' => $keys['name'] ?? null);
            if ($device) {
                // A remembered device passes over every lock, and its wrong password may count on both rows
                if (isset($keys['name'])) $count['name'] = $keys['name'];
                if (isset($keys['address'])) $count['address'] = $keys['address'];
            } elseif ($name_until > 0) {
                $result['refused'] = true;
            } elseif ($address_until > 0) {
                // Only the name counts while only the address is locked, whether or not a pair row lets the attempt past
                if (isset($keys['name'])) $count['name'] = $keys['name'];
                if ($paired) {
                    $result['paired_locked'] = true;
                } else {
                    $result['refused'] = true;
                }
            } else {
                if (isset($keys['name'])) $count['name'] = $keys['name'];
                if (isset($keys['address'])) $count['address'] = $keys['address'];
            }
            $result['count'] = $count;
            return $result;
        }, $none);
    }

    /*
     * Counts one failure on each row $counts names (check()'s 'count'), after the response, each in its own short
     * transaction, then removes up to PRUNE_EXPIRED expired rows. A row that's locked when it's read isn't counted, so
     * attempts during a lock never lengthen it. Returns the time the name's lock ends when this failure set it (for the
     * lock email), or 0.
     */
    public static function countFailure($pdo, array $counts)
    {
        $name_locked = 0;
        foreach ($counts as $kind => $hash) {
            $limit = $kind === 'name' ? self::NAME_LIMIT : self::ADDRESS_LIMIT;
            $max = $kind === 'name' ? self::NAME_MAX_LOCK : self::ADDRESS_MAX_LOCK;
            $until = self::run($pdo, function () use ($pdo, $kind, $hash, $limit, $max) {
                return self::countRow($pdo, $kind, $hash, $limit, $max);
            }, 0);
            if ($kind === 'name') $name_locked = (int) $until;
        }
        self::pruneSome($pdo);
        return $name_locked;
    }

    // One row's count, inside its own transaction (see countFailure()). Returns the lock's end when this set one, or 0.
    protected static function countRow($pdo, $kind, $hash, $limit, $max)
    {
        $now = self::now();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                INSERT INTO sign_in_limits
                (kind, key_hash, window_start, expires)
                VALUES
                (:kind, :key_hash, :now, :expires)
                ON DUPLICATE KEY UPDATE key_hash = key_hash");
            $stmt->bindValue('kind', $kind, \PDO::PARAM_STR);
            $stmt->bindValue('key_hash', $hash, \PDO::PARAM_STR);
            $stmt->bindValue('now', $now, \PDO::PARAM_INT);
            $stmt->bindValue('expires', $now + self::WINDOW_SECONDS, \PDO::PARAM_INT);
            $stmt->execute();

            $row = self::lockRow($pdo, $kind, $hash);
            if (!$row || (int) $row['locked_until'] > $now) {
                $pdo->commit();
                return 0;
            }

            $row = self::counted($row, $now, $limit, $max, self::WINDOW_SECONDS);
            self::saveRow($pdo, $kind, $hash, $row);
            $pdo->commit();
            return $row['set_lock'] ? (int) $row['locked_until'] : 0;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /*
     * A row after one more failure at $now (no database): a new window once the old one has passed, lock_count
     * forgotten once the last lock is more than BACKOFF_SECONDS old, and, when this failure reaches $limit, a lock of
     * LOCK_SECONDS doubled for each earlier lock in the backoff period, to at most $max, with failures back at 0.
     * 'set_lock' says whether this failure set the lock.
     */
    public static function counted(array $row, $now, $limit, $max, $window)
    {
        $row = array_map('intval', array_intersect_key($row, array_flip(array('failures', 'window_start', 'locked_until',
            'lock_count', 'last_lock', 'expires')))) + array('failures' => 0, 'window_start' => 0, 'locked_until' => 0,
            'lock_count' => 0, 'last_lock' => 0, 'expires' => 0);
        $row['set_lock'] = false;
        if ($now >= $row['window_start'] + $window) {
            $row['window_start'] = $now;
            $row['failures'] = 0;
        }
        if ($row['last_lock'] > 0 && $now - $row['last_lock'] > self::BACKOFF_SECONDS) $row['lock_count'] = 0;
        $row['failures']++;
        if ($row['failures'] >= $limit) {
            $row['lock_count'] = min(self::MAX_LOCK_COUNT, $row['lock_count'] + 1);
            $seconds = self::LOCK_SECONDS;
            for ($i = 1; $i < $row['lock_count'] && $seconds < $max; $i++) $seconds *= 2;
            $row['locked_until'] = $now + min($seconds, $max);
            $row['last_lock'] = $now;
            $row['failures'] = 0;
            $row['set_lock'] = true;
        }
        $row['expires'] = max($row['window_start'] + $window, $row['locked_until'],
            $row['last_lock'] > 0 ? $row['last_lock'] + self::BACKOFF_SECONDS : 0);
        return $row;
    }

    protected static function lockRow($pdo, $kind, $hash)
    {
        $stmt = $pdo->prepare("
            SELECT failures, window_start, locked_until, lock_count, last_lock, expires
            FROM sign_in_limits
            WHERE kind = :kind
              AND key_hash = :key_hash
            FOR UPDATE");
        $stmt->bindValue('kind', $kind, \PDO::PARAM_STR);
        $stmt->bindValue('key_hash', $hash, \PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row;
    }

    protected static function saveRow($pdo, $kind, $hash, array $row)
    {
        $stmt = $pdo->prepare("
            UPDATE sign_in_limits
            SET failures = :failures,
                window_start = :window_start,
                locked_until = :locked_until,
                lock_count = :lock_count,
                last_lock = :last_lock,
                expires = :expires
            WHERE kind = :kind
              AND key_hash = :key_hash");
        foreach (array('failures', 'window_start', 'locked_until', 'lock_count', 'last_lock', 'expires') as $column) {
            $stmt->bindValue($column, (int) $row[$column], \PDO::PARAM_INT);
        }
        $stmt->bindValue('kind', $kind, \PDO::PARAM_STR);
        $stmt->bindValue('key_hash', $hash, \PDO::PARAM_STR);
        $stmt->execute();
    }

    // Removes up to PRUNE_EXPIRED rows whose expiry has passed (after each counting write)
    protected static function pruneSome($pdo)
    {
        self::run($pdo, function () use ($pdo) {
            $stmt = $pdo->prepare("
                DELETE FROM sign_in_limits
                WHERE expires < :now
                LIMIT " . (int) self::PRUNE_EXPIRED);
            $stmt->bindValue('now', self::now(), \PDO::PARAM_INT);
            $stmt->execute();
        });
    }

    /*
     * After a right password that passed the sign-in's locked write: removes the name's row, only when it isn't locked
     * at that moment, so a lock other attempts set meanwhile stays. The address's row stays.
     */
    public static function clearName($pdo, $name_key)
    {
        if (!is_string($name_key) || $name_key === '') return;
        self::run($pdo, function () use ($pdo, $name_key) {
            $stmt = $pdo->prepare("
                DELETE FROM sign_in_limits
                WHERE kind = 'name'
                  AND key_hash = :key_hash
                  AND locked_until <= :now");
            $stmt->bindValue('key_hash', $name_key, \PDO::PARAM_STR);
            $stmt->bindValue('now', self::now(), \PDO::PARAM_INT);
            $stmt->execute();
        });
    }

    /*
     * Ends a name's lock (Edit User's Unlock, and a used password reset link): removes the name's row, keyed from the
     * account's stored username. Says whether it worked (false when the limits, the key, or the delete couldn't be used).
     * Unlike the other operations, it runs even after an earlier failure, and reports rather than skips.
     */
    public static function endNameLock($pdo, $username)
    {
        try {
            if (!self::isAvailable($pdo)) return false;
            return SignInLog::withLockWaits($pdo, function () use ($pdo, $username) {
                $key = self::key($pdo);
                $stmt = $pdo->prepare("
                    DELETE FROM sign_in_limits
                    WHERE kind = 'name'
                      AND key_hash = :key_hash");
                $stmt->bindValue('key_hash', self::hashFor('name', self::nameValue($pdo, $username), $key), \PDO::PARAM_STR);
                $stmt->execute();
                return true;
            });
        } catch (\Throwable $e) {
            self::fail($e);
            return false;
        }
    }

    // When the name's lock ends (Unix time), keyed from the account's stored username, or 0 (not locked, or unreadable)
    public static function nameLockedUntil($pdo, $username)
    {
        return (int) self::run($pdo, function () use ($pdo, $username) {
            $stmt = $pdo->prepare("
                SELECT locked_until
                FROM sign_in_limits
                WHERE kind = 'name'
                  AND key_hash = :key_hash");
            $stmt->bindValue('key_hash', self::hashFor('name', self::nameValue($pdo, $username), self::key($pdo)), \PDO::PARAM_STR);
            $stmt->execute();
            $until = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
            return $until > self::now() ? $until : 0;
        }, 0);
    }

    /*
     * Writes or renews the pair row for an account that finished a password sign-in from $ip (checks.php, after the
     * response), so it gets past that address's lock for PAIR_SECONDS. Nothing for an address with no limit.
     */
    public static function writePair($pdo, $user_id, $ip)
    {
        $address = self::addressValue($ip);
        if ($address === null || (int) $user_id <= 0) return;
        self::run($pdo, function () use ($pdo, $user_id, $address) {
            $now = self::now();
            $stmt = $pdo->prepare("
                INSERT INTO sign_in_limits
                (kind, key_hash, window_start, expires)
                VALUES
                ('pair', :key_hash, :now, :expires)
                ON DUPLICATE KEY UPDATE expires = VALUES(expires)");
            $stmt->bindValue('key_hash', self::hashFor('pair', (int) $user_id . '|' . $address, self::key($pdo)), \PDO::PARAM_STR);
            $stmt->bindValue('now', $now, \PDO::PARAM_INT);
            $stmt->bindValue('expires', $now + self::PAIR_SECONDS, \PDO::PARAM_INT);
            $stmt->execute();
        });
    }

    /*
     * Emails an active account that its name was just locked (after the response, once per lock, never on the demo),
     * with the time the lock ends in the user's own time zone
     */
    public static function sendLockEmail($pdo, $user_id, $until)
    {
        if (!defined('DEMO_INSTALLATION') || DEMO_INSTALLATION || (int) $user_id <= 0 || (int) $until <= 0) return;
        try {
            $stmt = $pdo->prepare("
                SELECT u.id, u.first_name, u.last_name, u.username, u.email_address, us.default_timezone
                FROM users AS u
                LEFT JOIN user_settings AS us ON us.user_id = u.id
                WHERE u.id = :user_id
                  AND u.active = '1'");
            $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
            $stmt->execute();
            $user = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$user) return;
            $date = new \DateTime('@' . (int) $until);
            $date->setTimezone(Time::zone((string) ($user['default_timezone'] ?? 'UTC')));
            (new TwoFactor())->sendNotice('sign_in_locked', $user, $date->format('Y-m-d H:i T'));
        } catch (\Throwable $e) {
            error_log('DomainMOD: the sign-in lock email could not be sent: ' . $e->getMessage());
        }
    }

    // ===== Password reset =====

    /*
     * Whether a reset request may send a link (reset.php, after its answer has gone): one for the address's reset_addr
     * row (RESET_ADDRESS_LIMIT an hour), then, only within that and for a matching account ($user_id), one for the
     * account's reset_name row (RESET_NAME_LIMIT an hour), each checked and counted in its own transaction. True when no
     * limit applies or the limits can't be used.
     */
    public static function resetAllowed($pdo, $ip, $user_id)
    {
        $address = self::addressValue($ip);
        if ($address !== null) {
            $ok = self::run($pdo, function () use ($pdo, $address) {
                return self::countReset($pdo, 'reset_addr', self::hashFor('reset_addr', $address, self::key($pdo)), self::RESET_ADDRESS_LIMIT);
            }, true);
            if (!$ok) return false;
        }
        if ((int) $user_id <= 0) return true;
        return (bool) self::run($pdo, function () use ($pdo, $user_id) {
            return self::countReset($pdo, 'reset_name', self::hashFor('reset_name', (string) (int) $user_id, self::key($pdo)), self::RESET_NAME_LIMIT);
        }, true);
    }

    // One reset counter, in its own transaction: true and counted when it's under $limit this hour, otherwise false
    protected static function countReset($pdo, $kind, $hash, $limit)
    {
        $now = self::now();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                INSERT INTO sign_in_limits
                (kind, key_hash, window_start, expires)
                VALUES
                (:kind, :key_hash, :now, :expires)
                ON DUPLICATE KEY UPDATE key_hash = key_hash");
            $stmt->bindValue('kind', $kind, \PDO::PARAM_STR);
            $stmt->bindValue('key_hash', $hash, \PDO::PARAM_STR);
            $stmt->bindValue('now', $now, \PDO::PARAM_INT);
            $stmt->bindValue('expires', $now + self::RESET_WINDOW, \PDO::PARAM_INT);
            $stmt->execute();
            $row = self::lockRow($pdo, $kind, $hash);
            if (!$row) {
                $pdo->commit();
                return true;
            }
            $row = array_map('intval', $row);
            if ($now >= $row['window_start'] + self::RESET_WINDOW) {
                $row['window_start'] = $now;
                $row['failures'] = 0;
            }
            $allowed = $row['failures'] < $limit;
            if ($allowed) $row['failures']++;
            $row['expires'] = $row['window_start'] + self::RESET_WINDOW;
            self::saveRow($pdo, $kind, $hash, $row);
            $pdo->commit();
            return $allowed;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    // ===== Remembered devices =====

    /*
     * The request's remembered-device tokens: every cookie in deviceCookieName()'s form (names starting with
     * __Secure-domainmod-device-) and the old shared cookie by its exact name, at most MAX_DEVICE_COOKIES, each only
     * when it's a well-formed token. Returns cookie name => token.
     */
    public static function deviceCookies(array $cookies)
    {
        $prefix = TwoFactor::oldDeviceCookieName() . '-';
        $found = array();
        foreach ($cookies as $name => $token) {
            if (count($found) >= self::MAX_DEVICE_COOKIES) break;
            $name = (string) $name;
            if ($name !== TwoFactor::oldDeviceCookieName() && strncmp($name, $prefix, strlen($prefix)) !== 0) continue;
            if (!is_string($token) || preg_match('/^[0-9a-f]{64}$/D', $token) !== 1) continue;
            $found[$name] = $token;
        }
        return $found;
    }

    /*
     * Looks up the request's device tokens (deviceCookies()) together, in one query that doesn't depend on the typed
     * name, keeping only the rows TwoFactor::findDevice() would keep: an active account with MFA on and a non-empty
     * stamp, the device's stamp that stamp, and not expired. Returns token => array(user id, the account's stored
     * password). Throws on a database error (the caller treats that as no device).
     */
    public static function deviceAccounts($pdo, array $tokens, $now)
    {
        if ($tokens === array()) return array();
        $hashes = array();
        foreach (array_values(array_unique($tokens)) as $i => $token) $hashes['token_hash' . $i] = hash('sha256', $token);
        $stmt = $pdo->prepare("
            SELECT d.token_hash, d.user_id, u.`password`
            FROM user_remembered_devices AS d, users AS u
            WHERE d.token_hash IN (:" . implode(', :', array_keys($hashes)) . ")
              AND u.id = d.user_id
              AND u.active = '1'
              AND u.two_factor_secret != ''
              AND u.two_factor_stamp != ''
              AND d.stamp = u.two_factor_stamp
              AND d.expires > :now");
        foreach ($hashes as $name => $hash) $stmt->bindValue($name, $hash, \PDO::PARAM_STR);
        $stmt->bindValue('now', (int) $now, \PDO::PARAM_INT);
        $stmt->execute();
        $by_hash = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) $by_hash[$row['token_hash']] = $row;
        $stmt->closeCursor();
        $found = array();
        foreach ($tokens as $token) {
            $row = $by_hash[hash('sha256', $token)] ?? null;
            if ($row) $found[$token] = array((int) $row['user_id'], (string) $row['password']);
        }
        return $found;
    }

    /*
     * Whether a remembered device passes over the locks for this attempt: the matched account's cookie, chosen as
     * TwoFactor::signInDevice() chooses it (the user's own cookie when there is one, the old shared cookie only when
     * there isn't), came back for that account's id with the stored password this sign-in read, and devices can be
     * remembered on this request. $accounts is deviceAccounts()'s answer.
     */
    public static function devicePasses(array $cookies, array $accounts, $user_id, $stored_hash, $full_url)
    {
        if ((int) $user_id <= 0 || !TwoFactor::canRememberDevices($full_url)) return false;
        $own = TwoFactor::deviceCookieName($user_id);
        $old = TwoFactor::oldDeviceCookieName();
        $token = isset($cookies[$own]) ? $cookies[$own] : ($cookies[$old] ?? null);
        if (!is_string($token) || !isset($accounts[$token])) return false;
        list($device_user, $device_hash) = $accounts[$token];
        return $device_user === (int) $user_id && hash_equals($device_hash, (string) $stored_hash);
    }

    // ===== Pruning =====

    /*
     * Removes every expired row, from the daily System Cleanup task, only while the restore lock is held shared with no
     * restore flag, in batches of PRUNE_BATCH through the expires index. Returns how many it removed.
     */
    public static function prune(\PDO $pdo, $budget = SignInLog::PRUNE_BUDGET)
    {
        if (!self::isAvailable($pdo)) return 0;
        $lock = RestoreLock::shared();
        if ($lock['state'] !== 'held' || $lock['flag']) return 0;
        $budget = ChangeHistory::budgetLeft($budget);
        if ($budget < 5) return 0;
        $deadline = microtime(true) + $budget;
        $removed = 0;
        do {
            $batch = SignInLog::withLockWaits($pdo, function () use ($pdo) {
                $stmt = $pdo->prepare("
                    DELETE FROM sign_in_limits
                    WHERE expires < :now
                    LIMIT " . (int) self::PRUNE_BATCH);
                $stmt->bindValue('now', self::now(), \PDO::PARAM_INT);
                $stmt->execute();
                return $stmt->rowCount();
            });
            $removed += $batch;
        } while ($batch >= self::PRUNE_BATCH && microtime(true) < $deadline);
        return $removed;
    }

} //@formatter:on
