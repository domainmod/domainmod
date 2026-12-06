<?php
/**
 * /classes/DomainMOD/SignInLog.php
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
 * The Sign-in Log (see .data/plans/SIGNIN-LOG-PLAN.local.md): every sign-in, failed sign-in, sign-out, session that
 * DomainMOD ended, and password reset request and use, for administrators, kept apart from the Change History with its
 * own retention. A row never holds a password, a code, a token, a session ID, the browser's user agent, or a name that
 * was typed: every username it's given is an account's stored username, read from the database or the session.
 *
 * Writing a row never stops what it records: every write is wrapped, a failure goes to PHP's error log (never the Debug
 * Log, which is a database write too) at most once per request, and every statement runs with 2-second lock waits. On
 * the demo, before the database update, or when the table is missing, nothing is written.
 *
 * Failures and reset requests fold: the same event, detail, account, address, and cap class within FOLD_SECONDS of a
 * row's first attempt add to that row's attempts. Rows that anyone can cause are capped by class (see capClass()), each
 * class to MAX_ROWS_PER_HOUR rows an hour, after which they fold into the class's overflow row for the hour, and each
 * capped class is written under its own named lock, so a flood of one kind never hides or queues another.
 */
class SignInLog
{
    // The release whose database update adds the table
    const AVAILABLE_FROM = '5.01.0';

    const EVENTS = array('sign_in', 'failed', 'sign_out', 'ended', 'reset');
    const METHODS = array('password', 'sso');

    // Repeats fold into one row for this long after its first attempt
    const FOLD_SECONDS = 600;
    // Each capped class's rows an hour, before the rest go to its overflow row
    const MAX_ROWS_PER_HOUR = 500;
    // Row and metadata lock waits for every statement that touches the log, in seconds
    const LOCK_WAIT = 2;
    // How long a capped row waits for its class's named lock, in seconds
    const NAMED_LOCK_WAIT = 1;

    const DEFAULT_RETENTION_DAYS = 90;
    const RETENTION_CHOICES = array(30, 90, 180, 365);
    const PRUNE_BATCH = 5000;
    const PRUNE_BUDGET = 60;

    // The cap classes (sign_in_log.cap_class)
    const CAP_NONE = 0;
    const CAP_UNKNOWN = 1;
    const CAP_ACCOUNT = 2;
    const CAP_RESET = 3;
    const CAP_ABANDONED = 4;

    // Each capped class's overflow row: its event and detail
    const OVERFLOW = array(
        self::CAP_UNKNOWN => array('failed', 'many_unknown'),
        self::CAP_ACCOUNT => array('failed', 'many_account'),
        self::CAP_RESET => array('reset', 'many_reset'),
        self::CAP_ABANDONED => array('failed', 'many_abandoned'));

    // MFA code failures, which only someone with the password reaches and MFA's own lock limits, so they're never capped
    const UNCAPPED_FAILURES = array('mfa_wrong', 'mfa_locked', 'mfa_too_many');
    // Code steps left to lapse, cancelled, or posted to while locked, which someone with the password can repeat
    const ABANDONED_FAILURES = array('mfa_cancelled', 'expired', 'mfa_still_locked');

    // Whether the log can be used, by connection, worked out once per request (see isAvailable())
    protected static $available = array();
    // Whether this request has already reported a failed write to the error log
    protected static $error_logged = false;
    // The restore generation as this request first found it (see requestGeneration()), or null before it's taken
    protected static $request_generation = null;

    // A fixed time for the tests (Unix time), or null for the clock
    public static $test_now = null;

    // The table, as install/go.php, the database update, and the restore's clean-up create it
    public static function tableSql()
    {
        return "
        CREATE TABLE IF NOT EXISTS `sign_in_log` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `event` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `user_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `username` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `method` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `detail` VARCHAR(40) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `ip` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `attempts` INT(10) UNSIGNED NOT NULL DEFAULT '1',
            `cap_class` TINYINT(3) UNSIGNED NOT NULL DEFAULT '0',
            `logged_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY (`id`),
            KEY `last_time` (`last_time`, `id`),
            KEY `user_time` (`user_id`, `last_time`),
            KEY `ip_time` (`ip`, `last_time`),
            KEY `event_time` (`event`, `logged_time`),
            KEY `cap_time` (`cap_class`, `logged_time`),
            KEY `fold_key` (`event`, `detail`, `user_id`, `ip`, `cap_class`, `username`, `logged_time`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
    }

    // The columns tableSql() makes, for the restore's check of a restored table
    const COLUMNS = array('id', 'event', 'user_id', 'username', 'method', 'detail', 'ip', 'attempts', 'cap_class',
        'logged_time', 'last_time');

    /*
     * Whether the log is there: the database version is AVAILABLE_FROM or later, then the table. Worked out once per
     * request and connection. A missing table or column (before the update, or after a restore of an older backup)
     * answers false, and so does any other error, for this request, since the log never stops a sign-in.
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
                      AND TABLE_NAME = 'sign_in_log'");
                $available = (int) $stmt->fetchColumn() > 0;
                $stmt->closeCursor();
            }
        } catch (\Throwable $e) {
            $available = false;
        }

        return self::$available[$key] = $available;
    }

    // Forgets what isAvailable() worked out (after the database update or a restore, and for tests)
    public static function resetAvailable()
    {
        self::$available = array();
    }

    // Puts the request's state back, for the tests
    public static function resetForTests()
    {
        self::$available = array();
        self::$error_logged = false;
        self::$request_generation = null;
        self::$test_now = null;
    }

    /*
     * Whether nothing is recorded: the demo, where everyone signs in as one user and the public would see each other's
     * addresses, or a page that didn't load config-demo.inc.php (so a forgotten include never records on the demo)
     */
    public static function isOff()
    {
        return !defined('DEMO_INSTALLATION') || DEMO_INSTALLATION;
    }

    public static function now()
    {
        return self::$test_now !== null ? (int) self::$test_now : time();
    }

    // A UTC DATETIME, as Time::stamp() gives
    public static function stamp($unix)
    {
        return gmdate('Y-m-d H:i:s', (int) $unix);
    }

    // ===== The client's address =====

    /*
     * The visitor's IP address, normalised, or '' when it isn't a valid one: REMOTE_ADDR, unless it's one of
     * $trusted_proxies (TRUSTED_PROXIES), when X-Forwarded-For is read from right to left, skipping trusted addresses,
     * and the first untrusted one is the visitor's. The walk stops at the first entry that isn't a valid address, keeping
     * the last trusted hop's address rather than anything further left, which the visitor could have written. A header
     * on its own is never believed.
     */
    public static function clientIp(?array $server = null, $trusted = null)
    {
        $server = $server ?? $_SERVER;
        $trusted = self::parseRanges($trusted ?? (defined('TRUSTED_PROXIES') ? TRUSTED_PROXIES : ''));
        $ip = self::normalizeIp((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($ip === '' || $trusted === array() || !self::inRanges($ip, $trusted)) return $ip;

        $header = (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '');
        if (trim($header) === '') return $ip;
        $hops = array_reverse(explode(',', $header));
        foreach ($hops as $hop) {
            $hop_ip = self::normalizeIp(trim($hop));
            if ($hop_ip === '') return $ip;
            if (!self::inRanges($hop_ip, $trusted)) return $hop_ip;
            $ip = $hop_ip;
        }
        return $ip;
    }

    // An address as inet_ntop() writes it, an IPv4 address mapped into IPv6 as plain IPv4, or '' when it isn't valid
    public static function normalizeIp($ip)
    {
        $ip = (string) $ip;
        if (strlen($ip) > 45 || filter_var($ip, FILTER_VALIDATE_IP) === false) return '';
        $packed = @inet_pton($ip);
        if ($packed === false) return '';
        if (strlen($packed) === 16 && substr($packed, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
            $packed = substr($packed, 12);
        }
        $text = @inet_ntop($packed);
        return is_string($text) ? $text : '';
    }

    /*
     * A list of addresses and CIDR ranges ("172.18.0.2, 192.0.2.0/24, fd00::/8"), as array(packed network, prefix
     * length) pairs. Entries that can't be read are left out.
     */
    public static function parseRanges($list)
    {
        $ranges = array();
        foreach (preg_split('/[\s,]+/', trim((string) $list), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            $parts = explode('/', $entry, 2);
            $ip = self::normalizeIp($parts[0]);
            if ($ip === '') continue;
            $packed = inet_pton($ip);
            $bits = strlen($packed) * 8;
            if (isset($parts[1])) {
                if (!preg_match('/^\d{1,3}$/D', $parts[1])) continue;
                // An IPv4-mapped IPv6 range (::ffff:10.0.0.0/104) is the IPv4 range it maps
                $prefix = (int) $parts[1];
                if ($bits === 32 && strpos($parts[0], ':') !== false) {
                    if ($prefix < 96) continue;
                    $prefix -= 96;
                }
                if ($prefix > $bits) continue;
            } else {
                $prefix = $bits;
            }
            $ranges[] = array($packed, $prefix);
        }
        return $ranges;
    }

    // Whether a normalised address is in one of parseRanges()'s ranges
    public static function inRanges($ip, array $ranges)
    {
        $packed = @inet_pton((string) $ip);
        if ($packed === false) return false;
        foreach ($ranges as $range) {
            list($network, $prefix) = $range;
            if (strlen($network) !== strlen($packed)) continue;
            $bytes = intdiv($prefix, 8);
            $bits = $prefix % 8;
            if ($bytes > 0 && substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) continue;
            if ($bits > 0) {
                $mask = (0xff << (8 - $bits)) & 0xff;
                if ((ord($packed[$bytes]) & $mask) !== (ord($network[$bytes]) & $mask)) continue;
            }
            return true;
        }
        return false;
    }

    // ===== Recording =====

    /*
     * The cap class a row counts toward, from its event and detail and, for a failure, whether the account was known
     * when it happened ($known, decided before a session's restore rule may blank the user): 1 failures with no account,
     * 2 failures for a real account, 3 reset requests, 4 abandoned code steps, or 0 (never capped: sign-ins, sign-outs,
     * ended sessions, reset uses, and MFA code failures)
     */
    public static function capClass($event, $detail, $known)
    {
        if ($event === 'reset') return in_array($detail, array('requested', 'limited', 'many_reset'), true) ? self::CAP_RESET : self::CAP_NONE;
        if ($event !== 'failed' || in_array($detail, self::UNCAPPED_FAILURES, true)) return self::CAP_NONE;
        if (in_array($detail, self::ABANDONED_FAILURES, true)) return self::CAP_ABANDONED;
        return $known ? self::CAP_ACCOUNT : self::CAP_UNKNOWN;
    }

    // Whether a row folds into an earlier one: failures and reset requests (every completed event keeps its own row)
    public static function folds($event, $detail)
    {
        return $event === 'failed' || ($event === 'reset' && $detail !== 'used');
    }

    /*
     * Records one event, and says whether a row was written or folded. $username is the account's stored username (from
     * the database or the session, never typed text), or '' with $user_id 0 when no account matched. $known says whether
     * an account matched, for the cap class, when the caller has blanked the user (see sessionIdentity()), and defaults to
     * whether $user_id is set. $pdo is the connection to use (logout.php's own short one), or the shared one. Never
     * throws.
     */
    public static function record($event, $user_id, $username, $method, $detail, $known = null, $pdo = null)
    {
        if (self::isOff()) return false;
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
            $event = (string) $event;
            $detail = substr((string) $detail, 0, 40);
            if (!in_array($event, self::EVENTS, true)) return false;
            $user_id = max(0, (int) $user_id);
            $username = $user_id > 0 ? mb_substr((string) $username, 0, 30, 'UTF-8') : '';
            $method = in_array($method, self::METHODS, true) ? $method : '';
            $class = self::capClass($event, $detail, $known ?? ($user_id > 0));
            $ip = self::clientIp();

            return self::withLockWaits($pdo, function () use ($pdo, $event, $user_id, $username, $method, $detail, $class, $ip) {
                if (!self::isAvailable($pdo)) return false;
                if ($class === self::CAP_NONE) return self::write($pdo, $event, $user_id, $username, $method, $detail, $ip, $class);

                // Each capped class is written one request at a time under its own lock, and an attempt that can't
                // have it within a second isn't recorded (a flood would only fill the error log instead)
                $lock_name = self::lockName($class);
                $stmt = $pdo->prepare("SELECT GET_LOCK(:lock_name, :wait)");
                $stmt->bindValue('lock_name', $lock_name, \PDO::PARAM_STR);
                $stmt->bindValue('wait', self::NAMED_LOCK_WAIT, \PDO::PARAM_INT);
                $stmt->execute();
                $got = (int) $stmt->fetchColumn() === 1;
                $stmt->closeCursor();
                if (!$got) return false;
                try {
                    return self::write($pdo, $event, $user_id, $username, $method, $detail, $ip, $class);
                } finally {
                    $stmt = $pdo->prepare("SELECT RELEASE_LOCK(:lock_name)");
                    $stmt->bindValue('lock_name', $lock_name, \PDO::PARAM_STR);
                    $stmt->execute();
                    $stmt->closeCursor();
                }
            });
        } catch (\Throwable $e) {
            self::logError($e);
            return false;
        }
    }

    // The named lock a capped class's writes take (keyed by the database name, as the other named locks are)
    public static function lockName($class)
    {
        return 'domainmod_sign_in_log_' . (int) $class . '_' . substr(md5(DB_NAME), 0, 12);
    }

    // Folds the row into a recent one, or inserts it, or (for a capped class over its quota) adds it to the overflow row
    protected static function write($pdo, $event, $user_id, $username, $method, $detail, $ip, $class)
    {
        $now = self::now();
        $stamp = self::stamp($now);

        if (self::folds($event, $detail)) {
            $stmt = $pdo->prepare("
                UPDATE sign_in_log
                SET attempts = attempts + 1,
                    last_time = :last_time
                WHERE event = :event
                  AND detail = :detail
                  AND user_id = :user_id
                  AND ip = :ip
                  AND cap_class = :cap_class
                  AND username = :username
                  AND logged_time >= :since
                ORDER BY id DESC
                LIMIT 1");
            $stmt->bindValue('last_time', $stamp, \PDO::PARAM_STR);
            $stmt->bindValue('event', $event, \PDO::PARAM_STR);
            $stmt->bindValue('detail', $detail, \PDO::PARAM_STR);
            $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
            $stmt->bindValue('ip', $ip, \PDO::PARAM_STR);
            $stmt->bindValue('cap_class', $class, \PDO::PARAM_INT);
            $stmt->bindValue('username', $username, \PDO::PARAM_STR);
            $stmt->bindValue('since', self::stamp($now - self::FOLD_SECONDS), \PDO::PARAM_STR);
            $stmt->execute();
            if ($stmt->rowCount() > 0) return true;
        }

        if ($class !== self::CAP_NONE) {
            // The class's own rows in the last hour, leaving its overflow row out, so the quota is always the full count
            list($overflow_event, $overflow_detail) = self::OVERFLOW[$class];
            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM sign_in_log
                WHERE cap_class = :cap_class
                  AND logged_time >= :hour_ago
                  AND detail <> :overflow_detail");
            $stmt->bindValue('cap_class', $class, \PDO::PARAM_INT);
            $stmt->bindValue('hour_ago', self::stamp($now - 3600), \PDO::PARAM_STR);
            $stmt->bindValue('overflow_detail', $overflow_detail, \PDO::PARAM_STR);
            $stmt->execute();
            $count = (int) $stmt->fetchColumn();
            $stmt->closeCursor();

            if ($count >= self::MAX_ROWS_PER_HOUR) {
                $hour = self::stamp($now - ($now % 3600));
                $stmt = $pdo->prepare("
                    UPDATE sign_in_log
                    SET attempts = attempts + 1,
                        last_time = :last_time
                    WHERE event = :event
                      AND detail = :detail
                      AND logged_time = :hour
                    ORDER BY id
                    LIMIT 1");
                $stmt->bindValue('last_time', $stamp, \PDO::PARAM_STR);
                $stmt->bindValue('event', $overflow_event, \PDO::PARAM_STR);
                $stmt->bindValue('detail', $overflow_detail, \PDO::PARAM_STR);
                $stmt->bindValue('hour', $hour, \PDO::PARAM_STR);
                $stmt->execute();
                if ($stmt->rowCount() > 0) return true;
                return self::insert($pdo, $overflow_event, 0, '', '', $overflow_detail, '', $class, $hour, $stamp);
            }
        }

        return self::insert($pdo, $event, $user_id, $username, $method, $detail, $ip, $class, $stamp, $stamp);
    }

    protected static function insert($pdo, $event, $user_id, $username, $method, $detail, $ip, $class, $logged_time, $last_time)
    {
        $stmt = $pdo->prepare("
            INSERT INTO sign_in_log
            (event, user_id, username, method, detail, ip, attempts, cap_class, logged_time, last_time)
            VALUES
            (:event, :user_id, :username, :method, :detail, :ip, '1', :cap_class, :logged_time, :last_time)");
        $stmt->bindValue('event', $event, \PDO::PARAM_STR);
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->bindValue('username', $username, \PDO::PARAM_STR);
        $stmt->bindValue('method', $method, \PDO::PARAM_STR);
        $stmt->bindValue('detail', $detail, \PDO::PARAM_STR);
        $stmt->bindValue('ip', $ip, \PDO::PARAM_STR);
        $stmt->bindValue('cap_class', $class, \PDO::PARAM_INT);
        $stmt->bindValue('logged_time', $logged_time, \PDO::PARAM_STR);
        $stmt->bindValue('last_time', $last_time, \PDO::PARAM_STR);
        $stmt->execute();
        return true;
    }

    /*
     * Runs $work with the connection's row lock wait (innodb_lock_wait_timeout) and metadata lock wait
     * (lock_wait_timeout) both at LOCK_WAIT seconds, putting the old values back afterward, so a write stuck behind a
     * lock gives up and the page goes on. Shared with SignInLimit.
     */
    public static function withLockWaits($pdo, callable $work, $seconds = self::LOCK_WAIT)
    {
        $old = $pdo->query("SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout")->fetch(\PDO::FETCH_NUM);
        $pdo->exec("SET SESSION innodb_lock_wait_timeout = " . (int) $seconds . ", lock_wait_timeout = " . (int) $seconds);
        try {
            return $work();
        } finally {
            if (is_array($old)) {
                try {
                    $pdo->exec("SET SESSION innodb_lock_wait_timeout = " . (int) $old[0] . ", lock_wait_timeout = " . (int) $old[1]);
                } catch (\Throwable $e) {
                }
            }
        }
    }

    // Reports a failed write to PHP's error log, at most once per request
    public static function logError($e)
    {
        if (self::$error_logged) return;
        self::$error_logged = true;
        error_log('DomainMOD: the Sign-in Log could not be written: ' . ($e instanceof \Throwable ? $e->getMessage() : (string) $e));
    }

    // ===== Sessions and the restore generation =====

    /*
     * The restore generation for a new sign-in (completeSignIn() and index.php's pending code step keep it): the file's
     * value, or, only when the file is missing, a new one (RestoreGeneration::initialize()), or '' when neither works.
     * Never throws and never waits on a stalled restore.
     */
    public static function captureGeneration()
    {
        try {
            $value = RestoreGeneration::peek();
            if ($value === '' && !is_file((defined('DIR_TEMP') ? DIR_TEMP : '') . '/' . RestoreGeneration::FILE)) {
                $value = RestoreGeneration::initialize();
            }
            return RestoreGeneration::valid($value) ? $value : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /*
     * The restore generation as this request first found it, peeked once (never written) before anything in the request
     * can repair the file (System::authCheckResult() takes it at the top of its first call, before its SSO check), or ''
     */
    public static function requestGeneration()
    {
        if (self::$request_generation === null) {
            try {
                self::$request_generation = RestoreGeneration::peek();
            } catch (\Throwable $e) {
                self::$request_generation = '';
            }
        }
        return self::$request_generation;
    }

    /*
     * Whether no restore has finished since $before was peeked (work after a response that let go of the restore lock
     * and took it again): a fresh peek, both valid and equal
     */
    public static function generationUnchanged($before)
    {
        try {
            return RestoreGeneration::valid($before) && hash_equals((string) $before, RestoreGeneration::peek());
        } catch (\Throwable $e) {
            return false;
        }
    }

    /*
     * The user a session's or a pending step's row is recorded against, by the restore generation it kept ($kept) and
     * the request's (requestGeneration()): array(user id, username, '') when both are valid and equal. Otherwise the row
     * has no user, with array(0, '', 'restored') when both were read and differ (a backup was restored, or the temp
     * folder was reset), or array(0, '', 'unverified') when either is missing or unreadable.
     */
    public static function sessionIdentity($kept, $user_id, $username, $current = null)
    {
        $current = $current ?? self::requestGeneration();
        $kept_valid = RestoreGeneration::valid($kept);
        $current_valid = RestoreGeneration::valid($current);
        if ($kept_valid && $current_valid && hash_equals($current, $kept)) return array((int) $user_id, (string) $username, '');
        return array(0, '', $kept_valid && $current_valid ? 'restored' : 'unverified');
    }

    /*
     * Records that DomainMOD ended this session (System::authCheck()'s 'invalid' redirect and Settings -> Security's own
     * redirect to logout.php), once per session: it sets s_sign_in_log_ended, which stops a second row and tells
     * logout.php not to record a sign-out. Never throws.
     */
    public static function sessionEnded($pdo = null)
    {
        if (!empty($_SESSION['s_sign_in_log_ended'])) return;
        $_SESSION['s_sign_in_log_ended'] = 1;
        if (self::isOff()) return;

        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
            $method = Sso::isSsoSession($_SESSION) ? 'sso' : 'password';
            list($user_id, $username, $generation_detail) = self::sessionIdentity($_SESSION['s_sign_in_generation'] ?? '',
                (int) ($_SESSION['s_user_id'] ?? 0), (string) ($_SESSION['s_username'] ?? ''));
            $detail = $generation_detail !== '' ? $generation_detail : self::withLockWaits($pdo, function () use ($pdo) {
                return self::endReason($pdo);
            });
            self::record('ended', $user_id, $username, $method, $detail, $user_id > 0, $pdo);
        } catch (\Throwable $e) {
            self::logError($e);
        }
    }

    /*
     * Why the session ended, for a session whose restore generation matched (sessionEnded() rules out 'restored' and
     * 'unverified' first), from reads of its own, in order: 'inactive' (the account is gone or inactive), 'password'
     * (the password changed), an SSO session's own problem ('sso_' and Sso::sessionProblem()'s code, with
     * 'sso_unavailable' only when the provider table is missing), 'security' (the MFA stamp or state changed), or
     * 'other'. Any error gives 'other'.
     */
    public static function endReason($pdo)
    {
        try {
            $stmt = $pdo->prepare("
                SELECT id, `password`, active
                FROM users
                WHERE username = :username");
            $stmt->bindValue('username', (string) ($_SESSION['s_username'] ?? ''), \PDO::PARAM_STR);
            $stmt->execute();
            $user = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$user || (string) $user['active'] !== '1') return 'inactive';
            if ((string) ($_SESSION['s_stored_hash'] ?? '') === '' || !hash_equals((string) $user['password'], (string) $_SESSION['s_stored_hash'])) {
                return 'password';
            }

            if (Sso::isSsoSession($_SESSION)) {
                $provider = Sso::isAvailableNow($pdo) ? Sso::provider($pdo, true) : false;
                $full_url = (string) $pdo->query("SELECT full_url FROM settings LIMIT 1")->fetchColumn();
                $problem = Sso::sessionProblem($pdo, $_SESSION, array('full_url' => $full_url), $provider, null, true);
                if ($problem === 'unavailable') {
                    $stmt = $pdo->query("
                        SELECT COUNT(*)
                        FROM INFORMATION_SCHEMA.TABLES
                        WHERE TABLE_SCHEMA = DATABASE()
                          AND TABLE_NAME = 'sso_providers'");
                    $has_table = (int) $stmt->fetchColumn() > 0;
                    $stmt->closeCursor();
                    return $has_table ? 'other' : 'sso_unavailable';
                }
                if ($problem !== '') return substr('sso_' . $problem, 0, 40);
            }

            $two_factor = new TwoFactor();
            if ($two_factor->isAvailableNow()) {
                $state = $two_factor->getState((int) $user['id']);
                if ($two_factor->sessionResult($state, $_SESSION, '/checks.php') === 'invalid') return 'security';
            }
        } catch (\Throwable $e) {
            return 'other';
        }
        return 'other';
    }

    // ===== Labels =====

    // The Event column's label for a row
    public static function eventLabel($event, $detail = '')
    {
        if ($event === 'reset') {
            if ($detail === 'used') return _('Password Reset Used');
            if ($detail === 'limited') return _('Password Reset Not Sent');
            return _('Password Reset Requested');
        }
        $labels = self::eventLabels();
        return $labels[$event] ?? (string) $event;
    }

    // The events, for the Event filter: each event's own label (a reset's covers all its kinds)
    public static function eventLabels()
    {
        return array('sign_in' => _('Signed In'), 'failed' => _('Sign-In Failed'), 'sign_out' => _('Signed Out'),
            'ended' => _('Session Ended'), 'reset' => _('Password Reset'));
    }

    // The Method column's label
    public static function methodLabel($method)
    {
        if ($method === 'password') return _('Password');
        if ($method === 'sso') return _('Single Sign-On');
        return '';
    }

    /*
     * The Details column's label for an event and detail together (sign_in password reads "Password, No MFA" while
     * ended password reads "Password Changed"), or the code itself when there's no label
     */
    public static function detailLabel($event, $detail)
    {
        $event = (string) $event;
        $detail = (string) $detail;
        $labels = array(
            'sign_in' => array(
                'password' => _('Password, No MFA'),
                'mfa' => _('Password and Authenticator Code'),
                'recovery_code' => _('Password and Recovery Code'),
                'device' => _('Password and Remembered Device'),
                'sso_linked' => _('Linked Account'),
                'sso_email' => _('Linked by Email Address'),
                'sso_created' => _('New Account Created')),
            'failed' => array(
                'unknown_user' => _('Unknown Username'),
                'wrong_password' => _('Wrong Password'),
                'inactive' => _('Inactive Account'),
                'password_off' => _('Password Sign-In Is Off'),
                'admins_only' => _('Administrators Only'),
                'mfa_wrong' => _('Wrong MFA Code'),
                'mfa_locked' => _('Wrong MFA Code, MFA Locked'),
                'mfa_still_locked' => _('MFA Was Locked'),
                'mfa_too_many' => _('Too Many Wrong MFA Codes'),
                'mfa_cancelled' => _('MFA Step Cancelled'),
                'expired' => _('MFA Step Expired'),
                'not_finished' => _("Sign-In Couldn't Be Finished"),
                'locked' => _('Refused, Too Many Failed Sign-Ins'),
                'many_unknown' => _('More Failed Sign-Ins for Unknown Usernames'),
                'many_account' => _('More Failed Sign-Ins for Accounts'),
                'many_abandoned' => _('More Abandoned MFA Steps'),
                'sso_no_user' => _('Single Sign-On: No Matching Account'),
                'sso_not_allowed' => _('Single Sign-On: Not Allowed for This Account'),
                'sso_provider_error' => _('Single Sign-On: Provider Error'),
                'sso_start_https' => _('Single Sign-On: Not Over HTTPS'),
                'sso_start_host' => _('Single Sign-On: Wrong Address'),
                'sso_start_stale' => _("Single Sign-On: Provider Details Couldn't Be Refreshed"),
                'sso_start_session' => _("Single Sign-On: Session Couldn't Be Started"),
                'sso_start_begin' => _("Single Sign-On: Sign-In Couldn't Be Started")),
            'sign_out' => array(
                'user' => _('Signed Out by the User'),
                'restored' => _('A Backup Was Restored, or the Temp Folder Was Reset'),
                'unverified' => _("Couldn't Check for a Restore")),
            'ended' => array(
                'restored' => _('A Backup Was Restored, or the Temp Folder Was Reset'),
                'unverified' => _("Couldn't Check for a Restore"),
                'inactive' => _('Account Made Inactive or Deleted'),
                'password' => _('Password Changed'),
                'sso_expired' => _('Single Sign-On Session Expired'),
                'sso_off' => _('Single Sign-On Turned Off'),
                'sso_revision' => _('Single Sign-On Settings Saved'),
                'sso_https' => _('Single Sign-On: Not Over HTTPS'),
                'sso_unavailable' => _("Single Sign-On Can't Be Used"),
                'security' => _('MFA Changed'),
                'other' => _('Other')),
            'reset' => array(
                'requested' => _('Link Requested'),
                'used' => _('Link Used, Password Changed'),
                'limited' => _('Too Many Requests'),
                'many_reset' => _('More Reset Requests')));

        if (isset($labels[$event][$detail])) return $labels[$event][$detail];
        // A local problem when single sign-on was started, by its own problem code
        if ($event === 'failed' && strpos($detail, 'sso_start_') === 0) {
            return sprintf(_('Single Sign-On: %s'), substr($detail, 10));
        }
        return $detail;
    }

    // A row with no address, name, or account (the demo's backup download blanks every row with it)
    public static function blankRow(array $row)
    {
        if (array_key_exists('ip', $row)) $row['ip'] = '';
        if (array_key_exists('username', $row)) $row['username'] = '';
        if (array_key_exists('user_id', $row)) $row['user_id'] = 0;
        return $row;
    }

    // Whether a row is a capped class's overflow row
    public static function isOverflow($event, $detail)
    {
        foreach (self::OVERFLOW as $overflow) {
            if ($overflow[0] === $event && $overflow[1] === $detail) return true;
        }
        return false;
    }

    // ===== Retention =====

    // A retention choice's label ("90 Days", "1 Year")
    public static function retentionLabel($days)
    {
        $days = (int) $days;
        if ($days === 365) return _('1 Year');
        return sprintf(ngettext('%s Day', '%s Days', $days), number_format($days));
    }

    /*
     * The retention setting in days. When it can't be read (before the database update adds it) or isn't a positive
     * number, $on_error is returned: the default, or null for a caller that must not delete on a guess.
     */
    public static function retentionDays(\PDO $pdo, $on_error = self::DEFAULT_RETENTION_DAYS)
    {
        try {
            $stmt = $pdo->query("SELECT sign_in_log_days FROM settings LIMIT 1");
            $days = $stmt->fetchColumn();
            $stmt->closeCursor();
            return $days === false || $days === null || (int) $days <= 0 ? $on_error : (int) $days;
        } catch (\Throwable $e) {
            return $on_error;
        }
    }

    /*
     * Removes rows older than the retention setting, from the daily System Cleanup task, only while the restore lock is
     * held shared with no restore flag: by last_time, in batches of PRUNE_BATCH, each its own transaction with the log's
     * lock waits. Each batch deletes first and only then reads the setting with a shared lock, rolling back and ending
     * the run if it changed, so a longer setting saved meanwhile is never undercut and the settings row is never held
     * while the delete waits. A batch that times out rolls back and ends the run. Returns how many rows it removed.
     */
    public static function prune(\PDO $pdo, $budget = self::PRUNE_BUDGET, $now = null)
    {
        if (!self::isAvailable($pdo)) return 0;
        $lock = RestoreLock::shared();
        if ($lock['state'] !== 'held' || $lock['flag']) return 0;

        $days = self::retentionDays($pdo);
        $cutoff = self::stamp(($now ?? self::now()) - $days * 86400);
        $budget = ChangeHistory::budgetLeft($budget);
        if ($budget < 5) return 0;
        $deadline = microtime(true) + $budget;
        $removed = 0;

        do {
            $batch = self::withLockWaits($pdo, function () use ($pdo, $cutoff, $days) {
                $pdo->beginTransaction();
                try {
                    $stmt = $pdo->prepare("
                        DELETE FROM sign_in_log
                        WHERE last_time < :cutoff
                        ORDER BY last_time, id
                        LIMIT " . (int) self::PRUNE_BATCH);
                    $stmt->bindValue('cutoff', $cutoff, \PDO::PARAM_STR);
                    $stmt->execute();
                    $count = $stmt->rowCount();
                    $setting = $pdo->query("SELECT sign_in_log_days FROM settings LIMIT 1 LOCK IN SHARE MODE")->fetchColumn();
                    // (compared as retentionDays() reads it, so a stored 0 or NULL that shows as the default prunes as it)
                    $setting_days = $setting === null || (int) $setting <= 0 ? self::DEFAULT_RETENTION_DAYS : (int) $setting;
                    if ($setting === false || $setting_days !== $days) {
                        $pdo->rollBack();
                        return -1;
                    }
                    $pdo->commit();
                    return $count;
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
            });
            if ($batch < 0) break;
            $removed += $batch;
        } while ($batch >= self::PRUNE_BATCH && microtime(true) < $deadline);

        return $removed;
    }

} //@formatter:on
