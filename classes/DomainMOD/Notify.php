<?php
/**
 * /classes/DomainMOD/Notify.php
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
 * Notifications (from 5.01.0): expiry reminders and change alerts sent to the chat services, webhooks, and Email to me
 * channels that users set up in Settings -> Notifications and administrators set up in Administration -> Notifications.
 *
 * Two steps, both run by the Send Notifications task (NotificationsTask) under its lock. Queueing writes one outbox row
 * per channel per item: the change fan-out reads the Change History rows still to be handled (notified_time unset), and
 * each channel's daily reminder scan (at 09:00 in its time zone) reads domains, hosting services, and SSL certificates.
 * Grouping then puts a channel's waiting rows of one event in a delivery (a webhook's in parts of 100), and delivering
 * claims each due delivery in a short transaction (the channel locked, the revision checked, the hourly slot taken, the
 * rows checked again), sends it after the claim commits, and records the result: retries on 10m, 30m, 2h, 6h, 12h, and
 * 24h, a pause after 3 failures in a row over 24 hours, and a wait after a 429. A delivery's request_started mark is set
 * just before its request, so one left 'sending' by a run that died is either given back (unmarked) or retried
 * (marked). Housekeeping prunes finished rows and drops the work of a channel paused for 30 days.
 */
class Notify
{
    const AVAILABLE_FROM = '5.01.0';
    // The task's description as the database stores it (NotificationsTask::description() has the same text inside _())
    const TASK_DESCRIPTION = 'Sends expiry reminders and change alerts to the chat services, webhooks, and email channels that users set up in Settings -> Notifications and administrators set up in Administration -> Notifications. It sends nothing until a channel exists.';

    const TABLES = array('notification_channels', 'notification_outbox', 'notification_deliveries', 'notification_tests',
        'notification_slow_ops');
    const SETTINGS_COLUMNS = array('notify_fanout_batch', 'notify_housekeeping_batch', 'notify_stuck_history_id',
        'notify_stuck_attempts', 'notify_run_count');
    const UNSET_TIME = '1970-01-01 00:00:00';
    const UNSET_DATE = '1970-01-01';

    const MAX_PER_USER = 10;
    const MAX_SYSTEM = 25;
    const CAP = 6;
    const CAP_WEBHOOK = 30;
    const RETRY_DELAYS = array(600, 1800, 7200, 21600, 43200, 86400); // after attempts 1 to 6, then failed after the 7th
    const MAX_ATTEMPTS = 7;
    const PAUSE_FAILURES = 3;
    const PAUSE_HOURS = 24;
    const BACKLOG_DAYS = 7;
    const RESUME_DAYS = 7;
    const CLEANUP_DAYS = 30;
    const PRUNE_DAYS = 30;
    const SEND_HOUR = 9;
    const DEFAULT_REMINDER_DAYS = '30,7,1';
    const MAX_REMINDER_DAYS = 180;

    const FANOUT_BATCH = 500;
    const FANOUT_MAX_ROWS = 5000;
    const SCAN_BATCH = 5000;
    const GROUP_MAX = 5000;
    // The most groups a daily summary of changes starts in one pass (see buildGroups())
    const DAILY_GROUPS = 10;
    const HOUSEKEEPING_BATCH = 5000;
    const CLAIM_READ = 100;

    const BUDGET = 60;       // seconds a run may use at most
    const RESERVE = 3;       // seconds kept back from the run's budget
    const HTTP_START = 12;   // seconds an HTTP send needs left to start
    const EMAIL_START = 15;  // and an email send
    const CUTOFF = 20;       // background work stops at this much left while a send is waiting

    const TEST_SECONDS = 10;
    const RESUME_BATCH = 1000; // deliveries (and ungrouped rows) a Resume handles in one transaction
    const EMAIL_TEST_SECONDS = 3600;

    // Whether the database has notifications, by connection (see isAvailable())
    protected static $available = array();

    // A clock the tests set (a Unix time), or null for the real time
    public static $test_now = null;

    public $pdo;
    protected $run_now = false;
    protected $deadline = 0.0;
    protected $started = 0.0;
    protected $full_url = '';
    protected $unsent_now = array();
    // Whether startGroup() found the channel's zone or change delivery changed since buildGroups() read it
    protected $group_stale = false;
    protected $log;

    // What a run did, for the task's result and messages
    public $counts = array('sent' => 0, 'retry' => 0, 'failed' => 0, 'waiting' => 0, 'queued' => 0, 'grouped' => 0,
        'dropped' => 0, 'recovered' => 0, 'tidied' => 0, 'started' => false, 'work' => false, 'out_of_time' => false);

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // ---------------------------------------------------------------- availability and schema

    /*
     * Whether the database has notifications: settings.db_version is AVAILABLE_FROM or later and the five tables are
     * there. Worked out once per request for each connection. Only an answer the queries gave is kept: a query that
     * fails answers false without keeping it, or, with $strict (the Task Scheduler's checks), throws.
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
        try {
            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
            $available = $version !== '' && version_compare($version, self::AVAILABLE_FROM, '>=') && self::tablesExist($pdo);
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }
        return self::$available[$key] = $available;
    }

    // Forgets what isAvailable() worked out (after the database update or a restore, and for tests)
    public static function resetAvailable()
    {
        self::$available = array();
    }

    // Whether all five notification tables exist, read fresh each time with any database error thrown (the user delete
    // and the restore cleanup go by the tables alone)
    public static function tablesExist(\PDO $pdo)
    {
        return (int) $pdo->query("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('" . implode("', '", self::TABLES) . "')")->fetchColumn() === count(self::TABLES);
    }

    // Whether any of the notification tables exists (a half-finished upgrade or restore can leave some)
    public static function anyTableExists(\PDO $pdo)
    {
        return (int) $pdo->query("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('" . implode("', '", self::TABLES) . "')")->fetchColumn() > 0;
    }

    // The five tables, one CREATE TABLE IF NOT EXISTS statement each, keyed by name (the update, the installer, and the
    // restore cleanup all create them from here)
    public static function tableSql()
    {
        $u = "INT(10) UNSIGNED NOT NULL DEFAULT '0'";
        $t = "DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'";
        $d = "DATE NOT NULL DEFAULT '1970-01-01'";
        $s = "SMALLINT UNSIGNED NOT NULL DEFAULT '0'";
        $v = function ($length, $default = '') {
            return "VARCHAR(" . $length . ") CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '" . $default . "'";
        };
        $text = "TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL";
        $end = ") ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
        return array(
            'notification_channels' => "
            CREATE TABLE IF NOT EXISTS `notification_channels` (
                `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` $u,
                `name` " . $v(100) . ",
                `type` " . $v(12) . ",
                `kind` " . $v(5, 'http') . ",
                `config` $text,
                `secrets` $text,
                `display_target` " . $v(255) . ",
                `allow_private` TINYINT(1) NOT NULL DEFAULT '0',
                `language` " . $v(30) . ",
                `timezone` " . $v(50) . ",
                `send_reminders` TINYINT(1) NOT NULL DEFAULT '1',
                `reminder_days` " . $v(30, self::DEFAULT_REMINDER_DAYS) . ",
                `remind_expired` TINYINT(1) NOT NULL DEFAULT '1',
                `change_types` " . $v(20, 'domain,ssl') . ",
                `change_fields` " . $v(255, implode(',', NotifyFields::allFieldCodes())) . ",
                `change_sources` " . $v(100, implode(',', NotifyFields::DEFAULT_SOURCES)) . ",
                `expiry_earlier_only` TINYINT(1) NOT NULL DEFAULT '0',
                `change_delivery` " . $v(10, 'immediate') . ",
                `active` TINYINT(1) NOT NULL DEFAULT '1',
                `paused_reason` " . $v(20) . ",
                `paused_time` $t,
                `cleanup_from` $t,
                `pause_notices` " . $v(255) . ",
                `rate_limited_since` $t,
                `revision` INT(10) UNSIGNED NOT NULL DEFAULT '1',
                `destination_since` $t,
                `failures` $s,
                `failing_since` $t,
                `last_success` $t,
                `last_failure` $t,
                `last_result` " . $v(30) . ",
                `wait_until` $t,
                `slow_floor_time` $t,
                `cap_release_time` $t,
                `last_attempt_time` $t,
                `previous_attempt_time` $t,
                `hour_start` $t,
                `hour_count` $s,
                `last_summary_date` $d,
                `last_reminder_date` $d,
                `reminder_scan_date` $d,
                `reminder_scan_id` $u,
                `last_finished_scan_id` $u,
                `resume_drop_before` $t,
                `abandoning_scan_id` $u,
                `has_due` TINYINT(1) NOT NULL DEFAULT '0',
                `ready_time` $t,
                `ready_id` $u,
                `scan_batch_size` SMALLINT UNSIGNED NOT NULL DEFAULT '5000',
                `stamp_batch_size` SMALLINT UNSIGNED NOT NULL DEFAULT '5000',
                `finish_batch_size` SMALLINT UNSIGNED NOT NULL DEFAULT '1000',
                `abandon_batch_size` SMALLINT UNSIGNED NOT NULL DEFAULT '5000',
                `validation_batch_size` SMALLINT UNSIGNED NOT NULL DEFAULT '5000',
                `resume_batch_size` SMALLINT UNSIGNED NOT NULL DEFAULT '5000',
                `rearm_batch_size` SMALLINT UNSIGNED NOT NULL DEFAULT '1000',
                `purge_batch_size` SMALLINT UNSIGNED NOT NULL DEFAULT '5000',
                `cleanup_batch_size` SMALLINT UNSIGNED NOT NULL DEFAULT '5000',
                `finalize_batch_size` SMALLINT UNSIGNED NOT NULL DEFAULT '5000',
                `last_queue_turn` $t,
                `reminder_cursor` " . $v(30) . ",
                `created_by` $u,
                `insert_time` $t,
                `update_time` $t,
                PRIMARY KEY  (`id`),
                KEY `user_id` (`user_id`),
                KEY `selection` (`kind`, `has_due`, `ready_time`, `ready_id`)
            $end AUTO_INCREMENT=1",
            'notification_outbox' => "
            CREATE TABLE IF NOT EXISTS `notification_outbox` (
                `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                `channel_id` $u,
                `revision` $u,
                `dedupe_key` CHAR(64) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `event` " . $v(20) . ",
                `item_type` " . $v(10) . ",
                `item_id` $u,
                `item_name` " . $v(255) . ",
                `item_insert_time` $t,
                `history_id` $u,
                `field` " . $v(64) . ",
                `old_value` $text,
                `new_value` $text,
                `source` " . $v(20) . ",
                `via` " . $v(10) . ",
                `scan_id` $u,
                `scan_date` $d,
                `offset_days` $s,
                `expiry_date` $d,
                `days_left` INT NOT NULL DEFAULT '0',
                `event_time` $t,
                `group_id` " . $v(32) . ",
                `delivery_id` " . $v(40) . ",
                `status` " . $v(10, 'pending') . ",
                `insert_time` $t,
                PRIMARY KEY  (`id`),
                UNIQUE KEY `dedupe` (`channel_id`, `revision`, `dedupe_key`),
                KEY `group_id` (`group_id`),
                KEY `delivery` (`delivery_id`, `status`, `id`),
                KEY `stamping` (`channel_id`, `revision`, `status`, `group_id`, `event`, `scan_id`, `id`)
            $end AUTO_INCREMENT=1",
            'notification_deliveries' => "
            CREATE TABLE IF NOT EXISTS `notification_deliveries` (
                `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                `delivery_id` " . $v(40) . ",
                `channel_id` $u,
                `event` " . $v(20) . ",
                `revision` $u,
                `group_id` " . $v(32) . ",
                `part` INT(10) UNSIGNED NOT NULL DEFAULT '1',
                `parts` INT(10) UNSIGNED NOT NULL DEFAULT '1',
                `group_rearming` TINYINT(1) NOT NULL DEFAULT '0',
                `rearm_cursor_id` $u,
                `rows_finalized` TINYINT(1) NOT NULL DEFAULT '0',
                `group_dropping` TINYINT(1) NOT NULL DEFAULT '0',
                `oldest_time` $t,
                `group_max_id` $u,
                `group_cursor_id` $u,
                `item_count` $u,
                `validated_to_id` $u,
                `group_scan_id` $u,
                `status` " . $v(10, 'pending') . ",
                `request_started` TINYINT(1) NOT NULL DEFAULT '0',
                `claim_undo` $text,
                `attempts` TINYINT UNSIGNED NOT NULL DEFAULT '0',
                `next_attempt` $t,
                `last_attempt` $t,
                `sent_time` $t,
                `last_result` " . $v(30) . ",
                `insert_time` $t,
                PRIMARY KEY  (`id`),
                UNIQUE KEY `delivery_id` (`delivery_id`),
                KEY `parts` (`channel_id`, `revision`, `status`, `next_attempt`, `id`),
                KEY `group_id` (`group_id`)
            $end AUTO_INCREMENT=1",
            'notification_tests' => "
            CREATE TABLE IF NOT EXISTS `notification_tests` (
                `user_id` INT(10) UNSIGNED NOT NULL,
                `last_test_time` $t,
                `last_email_test_time` $t,
                `email_hour_start` $t,
                `email_hour_count` $s,
                PRIMARY KEY  (`user_id`)
            $end",
            'notification_slow_ops' => "
            CREATE TABLE IF NOT EXISTS `notification_slow_ops` (
                `op_key` " . $v(80) . ",
                `attempts` TINYINT UNSIGNED NOT NULL DEFAULT '0',
                `update_time` $t,
                PRIMARY KEY  (`op_key`)
            $end");
    }

    // The settings columns the worker keeps its bookkeeping in, with their definitions
    public static function settingsColumnSql()
    {
        return array(
            'notify_fanout_batch' => "SMALLINT UNSIGNED NOT NULL DEFAULT '500'",
            'notify_housekeeping_batch' => "SMALLINT UNSIGNED NOT NULL DEFAULT '5000'",
            'notify_stuck_history_id' => "INT(10) UNSIGNED NOT NULL DEFAULT '0'",
            'notify_stuck_attempts' => "TINYINT UNSIGNED NOT NULL DEFAULT '0'",
            'notify_run_count' => "INT(10) UNSIGNED NOT NULL DEFAULT '0'");
    }

    /*
     * Adds what the update adds outside the five tables, each only when it's missing (a retried upgrade, and the restore
     * cleanup of a database an import left part-way): change_history.notified_time and its index, and the five settings
     * columns. It never backfills (see backfillHistory()).
     */
    public static function addColumns(\PDO $pdo)
    {
        $has_column = function ($table, $column) use ($pdo) {
            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = :table_name
                  AND COLUMN_NAME = :column_name");
            $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
            $stmt->bindValue('column_name', $column, \PDO::PARAM_STR);
            $stmt->execute();
            $found = (int) $stmt->fetchColumn() > 0;
            $stmt->closeCursor();
            return $found;
        };
        $has_table = function ($table) use ($pdo) {
            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM INFORMATION_SCHEMA.TABLES
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = :table_name");
            $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
            $stmt->execute();
            $found = (int) $stmt->fetchColumn() > 0;
            $stmt->closeCursor();
            return $found;
        };
        if ($has_table('change_history')) {
            if (!$has_column('change_history', 'notified_time')) {
                $pdo->exec("ALTER TABLE `change_history` ADD `notified_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'");
            }
            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM INFORMATION_SCHEMA.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'change_history'
                  AND INDEX_NAME = :index_name");
            $stmt->bindValue('index_name', 'notified_time', \PDO::PARAM_STR);
            $stmt->execute();
            $has_index = (int) $stmt->fetchColumn() > 0;
            $stmt->closeCursor();
            if (!$has_index) $pdo->exec("ALTER TABLE `change_history` ADD KEY `notified_time` (`notified_time`, `id`)");
        }
        if ($has_table('settings')) {
            foreach (self::settingsColumnSql() as $column => $definition) {
                if (!$has_column('settings', $column)) $pdo->exec("ALTER TABLE `settings` ADD `" . $column . "` " . $definition);
            }
        }
    }

    /*
     * Marks every history row recorded before notifications existed as handled, so none of it ever alerts: rows still
     * unset get the given time, in batches of 5,000 by id, each its own short statement, safe to repeat
     */
    public static function backfillHistory(\PDO $pdo, $time)
    {
        $last_id = 0;
        while (true) {
            $stmt = $pdo->prepare("
                SELECT MAX(id)
                FROM (SELECT id
                      FROM change_history
                      WHERE id > :last_id
                      ORDER BY id
                      LIMIT 5000) AS batch");
            $stmt->bindValue('last_id', $last_id, \PDO::PARAM_INT);
            $stmt->execute();
            $to = $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($to === null || $to === false) break;
            $stmt = $pdo->prepare("
                UPDATE change_history
                SET notified_time = :time_set
                WHERE id > :last_id
                  AND id <= :to_id
                  AND notified_time = '1970-01-01 00:00:00'");
            $stmt->bindValue('time_set', $time, \PDO::PARAM_STR);
            $stmt->bindValue('last_id', $last_id, \PDO::PARAM_INT);
            $stmt->bindValue('to_id', (int) $to, \PDO::PARAM_INT);
            $stmt->execute();
            $last_id = (int) $to;
        }
    }

    /*
     * After a restore: every notification table is dropped (a restore removes every channel, and backups leave the
     * tables' rows out anyway), and for a restored database of AVAILABLE_FROM or later, created again empty, with the
     * columns outside them added where an import left them out. An older database is left to the next Upgrade
     * Database. Running it twice changes nothing more. A database error throws, as the other recovery steps' do.
     */
    public static function restoreCleanup(\PDO $pdo, $restored_version)
    {
        foreach (self::TABLES as $table) $pdo->exec("DROP TABLE IF EXISTS `" . $table . "`");
        if ($restored_version !== null && version_compare((string) $restored_version, self::AVAILABLE_FROM, '>=')) {
            foreach (self::tableSql() as $sql) $pdo->exec($sql);
            self::addColumns($pdo);
            self::addTaskRow($pdo);
        }
        self::resetAvailable();
    }

    // The Send Notifications task's row, added (on, sorted last) when a restore left the scheduler without it
    protected static function addTaskRow(\PDO $pdo)
    {
        if ($pdo->query("SHOW TABLES LIKE 'scheduler'")->fetchColumn() === false) return;
        if ((int) $pdo->query("SELECT COUNT(*) FROM scheduler WHERE slug = 'notifications'")->fetchColumn() > 0) return;
        $stmt = $pdo->prepare("
            INSERT INTO scheduler
            (`name`, description, `interval`, expression, slug, sort_order, is_running, active, `timezone`, next_run,
             insert_time)
             VALUES
            ('Send Notifications', :description, 'Every 10 Minutes', '*/10 * * * *', 'notifications', '140', '0', '1',
             'UTC', :next_run, :insert_time)");
        $stmt->bindValue('description', self::TASK_DESCRIPTION, \PDO::PARAM_STR);
        $stmt->bindValue('next_run', (new Scheduler())->getNextRun('*/10 * * * *', 'UTC'), \PDO::PARAM_STR);
        $stmt->bindValue('insert_time', gmdate('Y-m-d H:i:s'), \PDO::PARAM_STR);
        $stmt->execute();
    }

    // ---------------------------------------------------------------- times and places

    public static function now()
    {
        return self::$test_now !== null ? (int) self::$test_now : time();
    }

    public static function utc($time = null)
    {
        return gmdate('Y-m-d H:i:s', $time === null ? self::now() : (int) $time);
    }

    // A local date and time in a zone, as a DateTimeImmutable
    public static function local($zone, $time = null)
    {
        return (new \DateTimeImmutable('@' . ($time === null ? self::now() : (int) $time)))->setTimezone(Time::zone($zone));
    }

    // Whether 09:00 has passed on the local date, and that date is after $last (so a day's work starts once)
    public static function dueToday($zone, $last)
    {
        $local = self::local($zone);
        if ((int) $local->format('G') < self::SEND_HOUR) return false;
        return $local->format('Y-m-d') > (string) $last;
    }

    // A channel's time zone and language: the owner's for a personal channel, its own for a system channel
    public function placeOf(array $channel)
    {
        if ((int) $channel['user_id'] === 0) {
            return array((string) $channel['timezone'] !== '' ? (string) $channel['timezone'] : 'UTC',
                (string) $channel['language'] !== '' ? (string) $channel['language'] : 'en_US.UTF-8');
        }
        $stmt = $this->pdo->prepare("
            SELECT default_timezone, default_language
            FROM user_settings
            WHERE user_id = :user_id");
        $stmt->bindValue('user_id', (int) $channel['user_id'], \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return array((string) ($row['default_timezone'] ?? '') !== '' ? (string) $row['default_timezone'] : 'UTC',
            (string) ($row['default_language'] ?? '') !== '' ? (string) $row['default_language'] : 'en_US.UTF-8');
    }

    /*
     * Runs $work with gettext in $language, and puts the request's own language back after, whatever happens (a channel's
     * messages are written in its owner's language, or a system channel's own)
     */
    public static function inLanguage($language, callable $work)
    {
        $before_lang = getenv('LANG');
        $before_all = getenv('LC_ALL');
        $before_language = getenv('LANGUAGE');
        $before_locale = setlocale(LC_ALL, 0);
        try {
            putenv('LANG=' . $language);
            putenv('LC_ALL=' . $language);
            // GNU gettext reads LANGUAGE ahead of the locale, so an inherited one (a cron service's, say) is cleared
            // while the channel's language is in use, as ForSaleList does. The locale goes through C first, since
            // gettext keeps the translations it has looked up until the locale changes, and the channel's language can be
            // the one already set.
            putenv('LANGUAGE');
            setlocale(LC_ALL, 'C');
            setlocale(LC_ALL, $language);
            return $work();
        } finally {
            putenv($before_lang === false ? 'LANG' : 'LANG=' . $before_lang);
            putenv($before_all === false ? 'LC_ALL' : 'LC_ALL=' . $before_all);
            putenv($before_language === false ? 'LANGUAGE' : 'LANGUAGE=' . $before_language);
            setlocale(LC_ALL, 'C');
            if (is_string($before_locale)) setlocale(LC_ALL, $before_locale);
        }
    }

    // The install's URL, for links ('' when it isn't set)
    public function fullUrl()
    {
        $url = (string) $this->pdo->query("
            SELECT full_url
            FROM settings")->fetchColumn();
        return $url === 'http://' ? '' : $url;
    }

    public static function dedupeKey($text)
    {
        return hash('sha256', (string) $text);
    }

    // A channel's stored config and secrets, decoded: array(config, secrets, state) where state is '', unreadable, or
    // config_error
    public static function channelValues(array $channel)
    {
        $type = (string) $channel['type'];
        if (!NotifyServices::isType($type)) return array(array(), array(), 'config_error');
        $keys = NotifyServices::KEYS[$type];
        $config = NotifyServices::decode($channel['config'] === '' ? '{}' : $channel['config'], $keys[0]);
        $opened = SecretBox::open((string) $channel['secrets'], SecretBox::context('notification_channels', 'secrets', (int) $channel['id']));
        if ($opened->isUnreadable()) return array(is_array($config) ? $config : array(), array(), 'unreadable');
        $secrets = NotifyServices::decode($opened->isEmpty() ? '{}' : $opened->value, $keys[1]);
        if (!is_array($config) || !is_array($secrets) || !NotifyServices::isComplete($type, $config, $secrets)) {
            return array(is_array($config) ? $config : array(), is_array($secrets) ? $secrets : array(), 'config_error');
        }
        return array($config, $secrets, '');
    }

    // ---------------------------------------------------------------- the run

    /*
     * One pass of the worker, within $budget seconds (see budget()): recovery of attempts a dead run left, the revision
     * purge, Resume work, then queueing (the change fan-out and each channel's reminder scan), grouping, and sending,
     * taking turns when time is short, and housekeeping. Returns $this->counts.
     */
    public function run($budget, $run_now = false)
    {
        $this->started = microtime(true);
        $this->run_now = (bool) $run_now;
        $this->deadline = $this->started + max(0, (float) $budget - self::RESERVE);
        $this->log = new Log('class.notify');
        $this->full_url = $this->fullUrl();
        $deadline_before = HttpClient::getDeadline();

        try {
            if ($this->left() < 1) {
                $this->counts['out_of_time'] = true;
                return $this->counts;
            }
            $this->counts['started'] = true;
            $this->recover();
            $this->purgeOldRevisions();
            $this->resumeWork();

            // Turn-taking on short runs (a web cron's, with less than the full budget): a counted run that's even sends
            // first. Only a run with time to send is counted, so runs too short to send never shift the turns.
            $sends_first = false;
            if ((float) $budget < self::BUDGET && $this->left() >= self::HTTP_START && $this->sendEligible()) {
                $count = $this->countRun();
                $sends_first = $count % 2 === 0;
            }
            if ($sends_first) {
                $this->sendStep();
                $this->background(false);
            } else {
                $this->background(true);
                $this->sendStep();
                if ($this->left() > self::CUTOFF) $this->background(false);
            }
            $this->housekeeping();
            $this->counts['waiting'] += $this->waitingCount();
            return $this->counts;
        } finally {
            if ($deadline_before === null) {
                HttpClient::clearDeadline();
            } else {
                HttpClient::setDeadline($deadline_before);
            }
        }
    }

    // Seconds left in the run
    public function left()
    {
        return $this->deadline - microtime(true);
    }

    /*
     * The run's budget: BUDGET seconds, cut down when max_execution_time is set (a quarter of what's left, at most a
     * minute, is kept for the rest of the request, as the refresh's budget does)
     */
    public static function budget($started, $max_execution_time = null)
    {
        $budget = self::BUDGET;
        $max_execution_time = $max_execution_time ?? (int) ini_get('max_execution_time');
        if ($max_execution_time > 0) {
            $remaining = $max_execution_time - ($started - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $started));
            $budget = min($budget, max(0, $remaining - min(60, $remaining / 4)));
        }
        return $budget;
    }

    // Raises settings.notify_run_count (the turn-taking counter) and returns its new value
    protected function countRun()
    {
        $this->pdo->exec("UPDATE settings SET notify_run_count = notify_run_count + 1");
        return (int) $this->pdo->query("SELECT notify_run_count FROM settings")->fetchColumn();
    }

    // Whether a delivery could be claimed now (its channel active, not waiting after a 429, its time come)
    protected function sendEligible()
    {
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM notification_deliveries AS d
            JOIN notification_channels AS c ON c.id = d.channel_id AND c.revision = d.revision
            LEFT JOIN users AS u ON u.id = c.user_id
            WHERE d.status = 'pending'
              AND d.next_attempt <= :now_time
              AND c.active = '1'
              AND c.wait_until <= :now_wait
              AND (c.user_id = 0 OR u.active = '1')
              AND (c.kind <> 'email' OR :email_ok = 1)");
        $now = self::utc();
        $stmt->bindValue('now_time', $now, \PDO::PARAM_STR);
        $stmt->bindValue('now_wait', $now, \PDO::PARAM_STR);
        $stmt->bindValue('email_ok', $this->left() >= self::EMAIL_START ? 1 : 0, \PDO::PARAM_INT);
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $count > 0;
    }

    // Whether a delivery is due now (on the same terms as sendStep()), only an email one with $email_only
    protected function dueSend($email_only)
    {
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM notification_deliveries AS d
            JOIN notification_channels AS c ON c.id = d.channel_id AND c.revision = d.revision
            LEFT JOIN users AS u ON u.id = c.user_id
            WHERE d.status = 'pending'
              AND d.next_attempt <= :now_time
              AND c.active = '1'
              AND c.wait_until <= :now_wait
              AND (c.user_id = 0 OR u.active = '1')
              AND (c.kind = 'email' OR :email_only = 0)");
        $now = self::utc();
        $stmt->bindValue('now_time', $now, \PDO::PARAM_STR);
        $stmt->bindValue('now_wait', $now, \PDO::PARAM_STR);
        $stmt->bindValue('email_only', $email_only ? 1 : 0, \PDO::PARAM_INT);
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $count > 0;
    }

    // Deliveries waiting for a later run (pending, for the current revision)
    protected function waitingCount()
    {
        return (int) $this->pdo->query("
            SELECT COUNT(*)
            FROM notification_deliveries AS d
            JOIN notification_channels AS c ON c.id = d.channel_id AND c.revision = d.revision
            WHERE d.status = 'pending'")->fetchColumn();
    }

    // Queueing and grouping: on the first call ($first) at most half the budget, and never past the cutoff while a send
    // is waiting
    protected function background($first)
    {
        $stop = function () use ($first) {
            $left = $this->left();
            if ($left < 2) return true;
            if ($first && microtime(true) - $this->started > ($this->deadline - $this->started) / 2) return true;
            return $left < self::CUTOFF && $this->sendEligible();
        };
        // The fan-out and the channel rotation each get turns
        while (!$stop()) {
            $fanned = $this->fanOut();
            $scanned = $stop() ? false : $this->rotation($stop);
            if (!$fanned && !$scanned) break;
        }
    }

    // ---------------------------------------------------------------- change fan-out

    /*
     * One fan-out batch: up to FANOUT_BATCH history rows still unhandled (notified_time unset), oldest id first (fewer
     * when the rows they'd write would pass FANOUT_MAX_ROWS), queued for every channel that wants them and marked handled
     * in the same transaction, so a change is never queued for some channels and not others. Returns whether it did any.
     */
    public function fanOut()
    {
        $stmt = $this->pdo->prepare("
            SELECT id, item_type, item_id, item_name, change_type, field, old_value, new_value, source, via, changed_time
            FROM change_history
            WHERE notified_time = '1970-01-01 00:00:00'
            ORDER BY id
            LIMIT " . self::FANOUT_BATCH);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if (!$rows) return false;
        $this->counts['work'] = true;

        $this->pdo->beginTransaction();
        try {
            $channels = $this->pdo->query("
                SELECT id, user_id, revision, change_types, change_fields, change_sources, expiry_earlier_only, destination_since
                FROM notification_channels
                ORDER BY id
                FOR UPDATE")->fetchAll(\PDO::FETCH_ASSOC);

            $insert = $this->pdo->prepare("
                INSERT IGNORE INTO notification_outbox
                (channel_id, revision, dedupe_key, event, item_type, item_id, item_name, history_id, field, old_value,
                 new_value, source, via, event_time, status, insert_time)
                VALUES
                (:channel_id, :revision, :dedupe_key, :event, :item_type, :item_id, :item_name, :history_id, :field, :old_value,
                 :new_value, :source, :via, :event_time, 'pending', :insert_time)");
            $now = self::utc();
            $written = 0;
            $handled = array();
            foreach ($rows as $row) {
                if ($written >= self::FANOUT_MAX_ROWS && $handled) break;
                $handled[] = (int) $row['id'];
                $type = (string) $row['item_type'];
                if (!NotifyFields::alertable($type, $row['field'], $row['old_value'], $row['new_value'], $row['change_type'])) continue;
                $group = NotifyFields::groupFor($row['source']);
                if ($group === '' || !$channels) continue;
                if ($this->deletedAfter($type, (int) $row['item_id'], (int) $row['id'])) continue;
                foreach ($channels as $channel) {
                    if (!self::wantsChange($channel, $type, (string) $row['field'], $group, $row['old_value'], $row['new_value'])) continue;
                    if ((string) $row['changed_time'] < (string) $channel['destination_since']) continue;
                    $insert->bindValue('channel_id', (int) $channel['id'], \PDO::PARAM_INT);
                    $insert->bindValue('revision', (int) $channel['revision'], \PDO::PARAM_INT);
                    $insert->bindValue('dedupe_key', self::dedupeKey('change|' . (int) $row['id']), \PDO::PARAM_STR);
                    $insert->bindValue('event', $type === 'ssl' ? 'ssl.changed' : 'domain.changed', \PDO::PARAM_STR);
                    $insert->bindValue('item_type', $type, \PDO::PARAM_STR);
                    $insert->bindValue('item_id', (int) $row['item_id'], \PDO::PARAM_INT);
                    $insert->bindValue('item_name', (string) $row['item_name'], \PDO::PARAM_STR);
                    $insert->bindValue('history_id', (int) $row['id'], \PDO::PARAM_INT);
                    $insert->bindValue('field', (string) $row['field'], \PDO::PARAM_STR);
                    $insert->bindValue('old_value', (string) $row['old_value'], \PDO::PARAM_STR);
                    $insert->bindValue('new_value', (string) $row['new_value'], \PDO::PARAM_STR);
                    $insert->bindValue('source', (string) $row['source'], \PDO::PARAM_STR);
                    $insert->bindValue('via', (string) $row['via'], \PDO::PARAM_STR);
                    $insert->bindValue('event_time', (string) $row['changed_time'], \PDO::PARAM_STR);
                    $insert->bindValue('insert_time', $now, \PDO::PARAM_STR);
                    $insert->execute();
                    $written += $insert->rowCount();
                }
            }
            $mark = $this->pdo->prepare("
                UPDATE change_history
                SET notified_time = changed_time
                WHERE id IN (" . implode(',', array_map('intval', $handled)) . ")
                  AND notified_time = '1970-01-01 00:00:00'");
            $mark->execute();
            $this->pdo->commit();
            $this->counts['queued'] += $written;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
        return true;
    }

    // Whether a channel wants a change: its item type, field, and source group ticked, and for the expiry date with "only
    // when it moves earlier", only a date that moved earlier
    public static function wantsChange(array $channel, $type, $field, $group, $old, $new)
    {
        if (!in_array($type, NotifyFields::listOf($channel['change_types'], NotifyFields::CHANGE_TYPES), true)) return false;
        if (!in_array($type . ':' . $field, NotifyFields::listOf($channel['change_fields'], NotifyFields::allFieldCodes()), true)) return false;
        if ($group !== null && !in_array($group, NotifyFields::listOf($channel['change_sources'], array_keys(NotifyFields::SOURCE_GROUPS)), true)) return false;
        if ($field === 'expiry_date' && (int) $channel['expiry_earlier_only'] === 1 && !((string) $new < (string) $old)) return false;
        return true;
    }

    /*
     * Whether a Change History row recorded before $before (UTC) is still to be queued. Rows aren't in changed_time
     * order by id (one operation's batches share its time), so every row still to be queued is checked, through the
     * fan-out's own index, each time (a row can be committed between two channels' checks)
     */
    protected function fanOutWaiting($before)
    {
        $stmt = $this->pdo->prepare("
            SELECT id
            FROM change_history
            WHERE notified_time = '1970-01-01 00:00:00'
              AND changed_time < :before
            LIMIT 1");
        $stmt->bindValue('before', (string) $before, \PDO::PARAM_STR);
        $stmt->execute();
        $waiting = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $waiting;
    }

    // Whether a delete row for the item has a higher id than $history_id (Change History's lifetime rule)
    protected function deletedAfter($type, $item_id, $history_id)
    {
        $stmt = $this->pdo->prepare("
            SELECT MAX(id)
            FROM change_history
            WHERE item_type = :item_type
              AND item_id = :item_id
              AND change_type = 'delete'");
        $stmt->bindValue('item_type', $type, \PDO::PARAM_STR);
        $stmt->bindValue('item_id', $item_id, \PDO::PARAM_INT);
        $stmt->execute();
        $max = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $max > $history_id;
    }

    // ---------------------------------------------------------------- the channel rotation: reminder scans and groups

    /*
     * Gives each channel a turn, least recently served first: one reminder scan batch when its scan is due, then its
     * groups. Returns whether any channel did work.
     */
    protected function rotation(callable $stop)
    {
        $channels = $this->pdo->query("
            SELECT id
            FROM notification_channels
            ORDER BY last_queue_turn, id")->fetchAll(\PDO::FETCH_COLUMN);
        $did = false;
        foreach ($channels as $id) {
            if ($stop()) break;
            $stmt = $this->pdo->prepare("UPDATE notification_channels SET last_queue_turn = :now_time WHERE id = :id");
            $stmt->bindValue('now_time', self::utc(), \PDO::PARAM_STR);
            $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
            $stmt->execute();
            if ($this->scanBatch((int) $id)) $did = true;
            if ($this->buildGroups((int) $id, $stop)) $did = true;
        }
        return $did;
    }

    // Reads one channel row, locked when $lock (inside the caller's transaction)
    public function channel($id, $lock = false)
    {
        $stmt = $this->pdo->prepare("
            SELECT *
            FROM notification_channels
            WHERE id = :id" . ($lock ? "
            FOR UPDATE" : ""));
        $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: null;
    }

    // A channel's reminder offsets, distinct, from smallest
    public static function offsets($stored)
    {
        $offsets = array();
        foreach (explode(',', (string) $stored) as $value) {
            $value = trim($value);
            if ($value === '' || !ctype_digit($value) || (int) $value > self::MAX_REMINDER_DAYS) continue;
            $offsets[(int) $value] = true;
        }
        $offsets = array_keys($offsets);
        sort($offsets);
        return array_slice($offsets, 0, 5);
    }

    // The offset that applies to an item $days_left days out: the smallest offset at least $days_left, or null
    public static function applicableOffset(array $offsets, $days_left)
    {
        foreach ($offsets as $offset) {
            if ($offset >= $days_left) return $offset;
        }
        return null;
    }

    // Whole days from $from to $to (Y-m-d)
    public static function daysBetween($from, $to)
    {
        $a = new \DateTimeImmutable($from, new \DateTimeZone('UTC'));
        $b = new \DateTimeImmutable($to, new \DateTimeZone('UTC'));
        return (int) $a->diff($b)->format('%r%a');
    }

    /*
     * One batch of a channel's daily reminder scan: started on the first run at or after 09:00 local time on a local
     * date later than the last finished one (an unfinished scan from an earlier date is abandoned first, its ungrouped
     * rows deleted), up to SCAN_BATCH items after the cursor (domains, then hosting services, then SSL certificates), the
     * cursor moved in the same transaction as the rows. Returns whether it did any work.
     */
    public function scanBatch($channel_id)
    {
        $channel = $this->channel($channel_id);
        if (!$channel || (int) $channel['active'] !== 1) return false;
        if ((int) $channel['send_reminders'] !== 1 && (int) $channel['remind_expired'] !== 1) return false;
        if ((int) $channel['user_id'] > 0 && !$this->ownerActive((int) $channel['user_id'])) return false;
        list($zone) = $this->placeOf($channel);
        $today = self::local($zone)->format('Y-m-d');
        $scanning = (string) $channel['reminder_scan_date'] === $today && (string) $channel['reminder_cursor'] !== '';
        if (!$scanning && !self::dueToday($zone, (string) $channel['last_reminder_date'])) return false;

        $this->counts['work'] = true;
        $this->pdo->beginTransaction();
        try {
            $channel = $this->channel($channel_id, true);
            if (!$channel || (int) $channel['active'] !== 1) {
                $this->pdo->commit();
                return false;
            }
            // The date and due check again, from the locked row (its time zone can have changed since the first read)
            list($zone) = $this->placeOf($channel);
            $today = self::local($zone)->format('Y-m-d');
            $scanning = (string) $channel['reminder_scan_date'] === $today && (string) $channel['reminder_cursor'] !== '';
            if (!$scanning && !self::dueToday($zone, (string) $channel['last_reminder_date'])) {
                $this->pdo->commit();
                return false;
            }
            // A new scan, with an id of its own, whenever none is in progress: on a new date, and also for a rescan (see
            // rescan()) after today's scan finished, so grouping never takes its first batch for that finished scan's
            if (!$scanning) {
                // An unfinished scan from an earlier date is abandoned, its ungrouped rows deleted
                if ((int) $channel['reminder_scan_id'] > (int) $channel['last_finished_scan_id']) {
                    $stmt = $this->pdo->prepare("
                        DELETE FROM notification_outbox
                        WHERE channel_id = :channel_id
                          AND revision = :revision
                          AND scan_id = :scan_id
                          AND group_id = ''
                          AND status = 'pending'");
                    $stmt->bindValue('channel_id', $channel_id, \PDO::PARAM_INT);
                    $stmt->bindValue('revision', (int) $channel['revision'], \PDO::PARAM_INT);
                    $stmt->bindValue('scan_id', (int) $channel['reminder_scan_id'], \PDO::PARAM_INT);
                    $stmt->execute();
                }
                $channel['reminder_scan_id'] = (int) $channel['reminder_scan_id'] + 1;
                $channel['reminder_scan_date'] = $today;
                $channel['reminder_cursor'] = 'domain:0';
            }
            list($finished, $cursor, $written) = $this->scanItems($channel, $today);
            $stmt = $this->pdo->prepare("
                UPDATE notification_channels
                SET reminder_scan_id = :scan_id,
                    reminder_scan_date = :scan_date,
                    reminder_cursor = :cursor,
                    last_reminder_date = :last_date,
                    last_finished_scan_id = :finished_id
                WHERE id = :id");
            $stmt->bindValue('scan_id', (int) $channel['reminder_scan_id'], \PDO::PARAM_INT);
            $stmt->bindValue('scan_date', $today, \PDO::PARAM_STR);
            $stmt->bindValue('cursor', $finished ? '' : $cursor, \PDO::PARAM_STR);
            $stmt->bindValue('last_date', $finished ? $today : (string) $channel['last_reminder_date'], \PDO::PARAM_STR);
            $stmt->bindValue('finished_id', $finished ? (int) $channel['reminder_scan_id'] : (int) $channel['last_finished_scan_id'], \PDO::PARAM_INT);
            $stmt->bindValue('id', $channel_id, \PDO::PARAM_INT);
            $stmt->execute();
            $this->pdo->commit();
            $this->counts['queued'] += $written;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
        return true;
    }

    // Whether a user exists and is active
    protected function ownerActive($user_id)
    {
        $stmt = $this->pdo->prepare("SELECT active FROM users WHERE id = :id");
        $stmt->bindValue('id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $active = $stmt->fetchColumn();
        $stmt->closeCursor();
        return (string) $active === '1';
    }

    /*
     * The items a scan batch reads, after the cursor: array(id, name, insert_time, date, date_field, active, autorenew,
     * billing_term) rows for $type, at most $limit, in id order
     */
    public function scanRows($type, $after, $limit, array $ids = array())
    {
        $where = $ids ? "i.id IN (" . implode(',', array_map('intval', $ids)) . ")" : "i.id > :after";
        if ($type === 'domain') {
            $sql = "SELECT i.id, i.domain AS name, i.insert_time, i.expiry_date AS date, 'expiry_date' AS date_field, i.active,
                        0 AS autorenew, '' AS billing_term
                    FROM domains AS i
                    WHERE " . $where . "
                      AND i.active NOT IN ('0', '10')";
        } elseif ($type === 'ssl') {
            $available = SslOrderDate::isAvailable($this->pdo);
            $next = SslOrderDate::nextSql('i', $available);
            $field = $available ? "(CASE WHEN " . $next . " = i.expiry_date THEN 'expiry_date' ELSE 'order_expiry_date' END)" : "'expiry_date'";
            $sql = "SELECT i.id, i.name, i.insert_time, " . $next . " AS date, " . $field . " AS date_field, i.active,
                        0 AS autorenew, '' AS billing_term
                    FROM ssl_certs AS i
                    WHERE " . $where . "
                      AND i.active NOT IN ('0', '10')";
        } else {
            if (!Hosting::isAvailable($this->pdo)) return array();
            $sql = "SELECT i.id, i.name, i.insert_time, i.expiry_date AS date, 'expiry_date' AS date_field, i.active,
                        i.autorenew, i.billing_term
                    FROM hosting_services AS i
                    WHERE " . $where . "
                      AND i.active <> 0";
        }
        $stmt = $this->pdo->prepare($sql . ($ids ? "" : "
            ORDER BY i.id
            LIMIT " . (int) $limit));
        if (!$ids) $stmt->bindValue('after', (int) $after, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows;
    }

    /*
     * What a reminder row should be for an item today: array(event, offset, days_left) or null when nothing applies
     * (the date unset, no offset applies, reminders or the expired alert off, or a hosting service with no state).
     * $today is the channel's local date, $hosting_date the hosting date.
     */
    public static function reminderFor(array $channel, $type, array $item, $today, $hosting_date)
    {
        $date = (string) $item['date'];
        if (Time::isUnset($date)) return null;
        $from = $type === 'hosting' ? $hosting_date : $today;
        $days = self::daysBetween($from, $date);
        if ($days >= 0) {
            if ((int) $channel['send_reminders'] !== 1) return null;
            $offset = self::applicableOffset(self::offsets($channel['reminder_days']), $days);
            if ($offset === null) return null;
            return array('expiry.reminder', $offset, $days);
        }
        if ((int) $channel['remind_expired'] !== 1) return null;
        if ($type === 'hosting') {
            $state = Hosting::renewalState($item['active'], $item['autorenew'], $date, $item['billing_term'], $hosting_date);
            if ($state === Hosting::STATE_CONFIRM) return array('expiry.confirm', 0, $days);
            if ($state === Hosting::STATE_OVERDUE) return array('expiry.expired', 0, $days);
            return null;
        }
        return array('expiry.expired', 0, $days);
    }

    // A reminder row's dedupe key: the item (with its insert time, so a reused id is another item), its date, and the
    // offset or the event
    public static function reminderKey($event, $type, array $item, $offset)
    {
        $base = $type . '|' . (int) $item['id'] . '|' . (string) $item['insert_time'] . '|' . (string) $item['date'];
        if ($event === 'expiry.reminder') return self::dedupeKey('reminder|' . $base . '|' . (int) $offset);
        if ($event === 'expiry.confirm') return self::dedupeKey('confirm|' . $base);
        return self::dedupeKey('expired|' . $base);
    }

    // One scan batch's reads and writes: array(finished, cursor, rows written)
    protected function scanItems(array $channel, $today)
    {
        $order = array('domain', 'hosting', 'ssl');
        list($type, $after) = array_pad(explode(':', (string) $channel['reminder_cursor'], 2), 2, '0');
        if (!in_array($type, $order, true)) {
            $type = 'domain';
            $after = 0;
        }
        $hosting_date = Hosting::isAvailable($this->pdo) ? Hosting::hostingDate($this->pdo, self::now()) : $today;
        $insert = $this->pdo->prepare("
            INSERT IGNORE INTO notification_outbox
            (channel_id, revision, dedupe_key, event, item_type, item_id, item_name, item_insert_time, field, old_value,
             new_value, scan_id, scan_date, offset_days, expiry_date, days_left, event_time, status, insert_time)
            VALUES
            (:channel_id, :revision, :dedupe_key, :event, :item_type, :item_id, :item_name, :item_insert_time, :field, '',
             '', :scan_id, :scan_date, :offset_days, :expiry_date, :days_left, :event_time, 'pending', :insert_time)");
        $now = self::utc();
        $budget = self::SCAN_BATCH;
        $written = 0;
        $index = array_search($type, $order, true);
        while ($index < count($order) && $budget > 0) {
            $type = $order[$index];
            $rows = $this->scanRows($type, (int) $after, $budget);
            foreach ($rows as $item) {
                $after = (int) $item['id'];
                $reminder = self::reminderFor($channel, $type, $item, $today, $hosting_date);
                if ($reminder === null) continue;
                list($event, $offset, $days) = $reminder;
                $insert->bindValue('channel_id', (int) $channel['id'], \PDO::PARAM_INT);
                $insert->bindValue('revision', (int) $channel['revision'], \PDO::PARAM_INT);
                $insert->bindValue('dedupe_key', self::reminderKey($event, $type, $item, $offset), \PDO::PARAM_STR);
                $insert->bindValue('event', $event, \PDO::PARAM_STR);
                $insert->bindValue('item_type', $type, \PDO::PARAM_STR);
                $insert->bindValue('item_id', (int) $item['id'], \PDO::PARAM_INT);
                $insert->bindValue('item_name', (string) $item['name'], \PDO::PARAM_STR);
                $insert->bindValue('item_insert_time', (string) $item['insert_time'], \PDO::PARAM_STR);
                $insert->bindValue('field', (string) $item['date_field'], \PDO::PARAM_STR);
                $insert->bindValue('scan_id', (int) $channel['reminder_scan_id'], \PDO::PARAM_INT);
                $insert->bindValue('scan_date', $today, \PDO::PARAM_STR);
                $insert->bindValue('offset_days', (int) $offset, \PDO::PARAM_INT);
                $insert->bindValue('expiry_date', (string) $item['date'], \PDO::PARAM_STR);
                $insert->bindValue('days_left', (int) $days, \PDO::PARAM_INT);
                $insert->bindValue('event_time', $now, \PDO::PARAM_STR);
                $insert->bindValue('insert_time', $now, \PDO::PARAM_STR);
                $insert->execute();
                $written += $insert->rowCount();
            }
            $budget -= count($rows);
            if ($budget > 0) {
                $index++;
                $after = 0;
            }
        }
        $finished = $index >= count($order);
        return array($finished, $finished ? '' : $order[$index] . ':' . (int) $after, $written);
    }

    /*
     * Starts a channel's groups for its current revision: a delivery for each event with waiting rows (changes as they
     * happen, or a daily channel's changes once a day at 09:00, and each finished reminder scan's rows by event), at
     * most GROUP_MAX rows a group, a webhook's in parts of 100. Each group is one transaction with the channel locked.
     * Returns whether it started any.
     */
    public function buildGroups($channel_id, ?callable $stop = null)
    {
        $this->group_stale = false;
        $channel = $this->channel($channel_id);
        // A paused (or resuming) channel's rows wait ungrouped, so Resume judges each one by its own age
        if (!$channel || (int) $channel['active'] !== 1) return false;
        list($zone) = $this->placeOf($channel);
        $today = self::local($zone)->format('Y-m-d');
        // A daily summary waits until every change recorded before today's 09:00 has been queued, so it isn't marked
        // sent with some of them still to come (later changes never hold it up)
        $daily_due = (string) $channel['change_delivery'] === 'daily' && self::dueToday($zone, (string) $channel['last_summary_date'])
            && !$this->fanOutWaiting(self::local($zone)->setTime(self::SEND_HOUR, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        $started = false;
        $events = array(
            array('domain.changed', 0), array('ssl.changed', 0),
            array('expiry.reminder', (int) $channel['last_finished_scan_id']),
            array('expiry.expired', (int) $channel['last_finished_scan_id']),
            array('expiry.confirm', (int) $channel['last_finished_scan_id']));
        $mark_summary = false;
        $capped = false;
        foreach ($events as $pair) {
            list($event, $scan_id) = $pair;
            $is_change = in_array($event, array('domain.changed', 'ssl.changed'), true);
            // Out of time (the run's own check): the rest waits for a later pass. Only a stop before a change event
            // leaves the summary open, so one that comes once both have been grouped doesn't hold it for the reminders.
            if ($stop !== null && $stop()) {
                if ($is_change) $capped = true;
                break;
            }
            if ($is_change && (string) $channel['change_delivery'] === 'daily' && !$daily_due) continue;
            if (!$is_change && $scan_id === 0) continue;
            // A daily summary takes every waiting change, a group of GROUP_MAX rows at a time (at most DAILY_GROUPS
            // groups, so a run stays short), rather than leaving the rest to the next day
            $groups = 0;
            while ($this->startGroup($channel_id, $event, $scan_id, array($zone, (string) $channel['change_delivery']))) {
                $started = true;
                if (!($is_change && $daily_due)) break;
                // The run's own time check between groups too, so a large daily summary leaves time for sending (the
                // rest is grouped on a later pass, which then marks the summary done)
                if (++$groups >= self::DAILY_GROUPS || ($stop !== null && $stop())) {
                    $capped = true;
                    break;
                }
            }
            if ($is_change && $daily_due) $mark_summary = true;
        }
        // A pass that stopped at the cap (for either kind of change) may have left rows, and one whose channel changed
        // its zone or delivery under it judged the schedule from old settings, so the summary is marked done on a later
        // pass that groups the rest
        if ($mark_summary && !$capped && !$this->group_stale) {
            // With the channel locked, and only while its zone and change delivery are still the ones judged by
            $this->pdo->beginTransaction();
            try {
                $locked = $this->channel($channel_id, true);
                if ($locked && array($this->placeOf($locked)[0], (string) $locked['change_delivery']) === array($zone, (string) $channel['change_delivery'])) {
                    $stmt = $this->pdo->prepare("
                        UPDATE notification_channels
                        SET last_summary_date = :today
                        WHERE id = :id
                          AND last_summary_date < :today_check");
                    $stmt->bindValue('today', $today, \PDO::PARAM_STR);
                    $stmt->bindValue('today_check', $today, \PDO::PARAM_STR);
                    $stmt->bindValue('id', $channel_id, \PDO::PARAM_INT);
                    $stmt->execute();
                }
                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
        }
        return $started;
    }

    /*
     * Makes a channel's reminder scan due again, for a reminder key freed at a claim: its last finished date is cleared,
     * and a scan in progress starts again from the first item (it may already have passed the freed one)
     */
    protected function rescan($channel_id)
    {
        $stmt = $this->pdo->prepare("
            UPDATE notification_channels
            SET last_reminder_date = '1970-01-01',
                reminder_cursor = IF(reminder_cursor <> '', 'domain:0', '')
            WHERE id = :id");
        $stmt->bindValue('id', (int) $channel_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /*
     * Starts one group (see buildGroups()), returning whether it did. $place is the zone and change delivery buildGroups()
     * judged the schedule by: if the locked channel has others now, nothing starts and group_stale is set
     */
    protected function startGroup($channel_id, $event, $scan_id, array $place = array())
    {
        $this->pdo->beginTransaction();
        try {
            $channel = $this->channel($channel_id, true);
            if (!$channel) {
                $this->pdo->commit();
                return false;
            }
            if ($place && array($this->placeOf($channel)[0], (string) $channel['change_delivery']) !== $place) {
                $this->group_stale = true;
                $this->pdo->commit();
                return false;
            }
            // A reminder group holds one finished scan's rows, the oldest scan's first, so two days' scans finished
            // before a pass groups them never share one digest
            if ($scan_id > 0) {
                $stmt = $this->pdo->prepare("
                    SELECT MIN(scan_id)
                    FROM notification_outbox
                    WHERE channel_id = :channel_id
                      AND revision = :revision
                      AND status = 'pending'
                      AND group_id = ''
                      AND event = :event
                      AND scan_id BETWEEN 1 AND :scan_id
                      AND insert_time >= :drop_before");
                $stmt->bindValue('channel_id', $channel_id, \PDO::PARAM_INT);
                $stmt->bindValue('revision', (int) $channel['revision'], \PDO::PARAM_INT);
                $stmt->bindValue('event', $event, \PDO::PARAM_STR);
                $stmt->bindValue('scan_id', $scan_id, \PDO::PARAM_INT);
                $stmt->bindValue('drop_before', (string) $channel['resume_drop_before'], \PDO::PARAM_STR);
                $stmt->execute();
                $oldest_scan = $stmt->fetchColumn();
                $stmt->closeCursor();
                if ($oldest_scan === null || $oldest_scan === false) {
                    $this->pdo->commit();
                    return false;
                }
                $scan_id = (int) $oldest_scan;
            }
            $stmt = $this->pdo->prepare("
                SELECT id, insert_time
                FROM notification_outbox
                WHERE channel_id = :channel_id
                  AND revision = :revision
                  AND status = 'pending'
                  AND group_id = ''
                  AND event = :event
                  AND scan_id = :scan_id
                  AND insert_time >= :drop_before
                ORDER BY id
                LIMIT " . self::GROUP_MAX . "
                FOR UPDATE");
            $stmt->bindValue('channel_id', $channel_id, \PDO::PARAM_INT);
            $stmt->bindValue('revision', (int) $channel['revision'], \PDO::PARAM_INT);
            $stmt->bindValue('event', $event, \PDO::PARAM_STR);
            $stmt->bindValue('scan_id', $scan_id, \PDO::PARAM_INT);
            $stmt->bindValue('drop_before', (string) $channel['resume_drop_before'], \PDO::PARAM_STR);
            $stmt->execute();
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$rows) {
                $this->pdo->commit();
                return false;
            }
            $group_id = bin2hex(random_bytes(16));
            $ids = array_map(function ($row) { return (int) $row['id']; }, $rows);
            $oldest = min(array_map(function ($row) { return (string) $row['insert_time']; }, $rows));
            $parts = (string) $channel['type'] === 'webhook' ? array_chunk($ids, NotifyMessage::WEBHOOK_PART) : array($ids);
            $now = self::utc();
            $base_id = bin2hex(random_bytes(16));
            $insert = $this->pdo->prepare("
                INSERT INTO notification_deliveries
                (delivery_id, channel_id, event, revision, group_id, part, parts, oldest_time, group_max_id, item_count,
                 validated_to_id, group_scan_id, status, claim_undo, next_attempt, insert_time)
                VALUES
                (:delivery_id, :channel_id, :event, :revision, :group_id, :part, :parts, :oldest_time, :group_max_id,
                 :item_count, :validated_to_id, :group_scan_id, 'pending', '', :next_attempt, :insert_time)");
            foreach ($parts as $n => $part_ids) {
                $delivery_id = $n === 0 ? $base_id : $base_id . '-' . ($n + 1);
                $insert->bindValue('delivery_id', $delivery_id, \PDO::PARAM_STR);
                $insert->bindValue('channel_id', $channel_id, \PDO::PARAM_INT);
                $insert->bindValue('event', $event, \PDO::PARAM_STR);
                $insert->bindValue('revision', (int) $channel['revision'], \PDO::PARAM_INT);
                $insert->bindValue('group_id', $group_id, \PDO::PARAM_STR);
                $insert->bindValue('part', $n + 1, \PDO::PARAM_INT);
                $insert->bindValue('parts', count($parts), \PDO::PARAM_INT);
                $insert->bindValue('oldest_time', $oldest, \PDO::PARAM_STR);
                $insert->bindValue('group_max_id', max($ids), \PDO::PARAM_INT);
                $insert->bindValue('item_count', count($part_ids), \PDO::PARAM_INT);
                $insert->bindValue('validated_to_id', max($part_ids), \PDO::PARAM_INT);
                $insert->bindValue('group_scan_id', $scan_id, \PDO::PARAM_INT);
                $insert->bindValue('next_attempt', $now, \PDO::PARAM_STR);
                $insert->bindValue('insert_time', $now, \PDO::PARAM_STR);
                $insert->execute();
                $update = $this->pdo->prepare(sprintf("
                    UPDATE notification_outbox
                    SET group_id = :group_id,
                        delivery_id = :delivery_id
                    WHERE id IN (%s)", implode(',', $part_ids)));
                $update->bindValue('group_id', $group_id, \PDO::PARAM_STR);
                $update->bindValue('delivery_id', $delivery_id, \PDO::PARAM_STR);
                $update->execute();
            }
            $this->pdo->commit();
            $this->counts['grouped'] += count($parts);
            $this->counts['work'] = true;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
        return true;
    }

    // ---------------------------------------------------------------- delivering

    /*
     * The sending step: the oldest due deliveries first, each claimed, sent, and recorded, while there's time to start
     * a send (HTTP_START seconds, or EMAIL_START for email)
     */
    public function sendStep()
    {
        $tried = array();
        while ($this->left() >= self::HTTP_START) {
            $stmt = $this->pdo->prepare("
                SELECT d.id, c.kind
                FROM notification_deliveries AS d
                JOIN notification_channels AS c ON c.id = d.channel_id AND c.revision = d.revision
                LEFT JOIN users AS u ON u.id = c.user_id
                WHERE d.status = 'pending'
                  AND d.next_attempt <= :now_time
                  AND c.active = '1'
                  AND c.wait_until <= :now_wait
                  AND (c.user_id = 0 OR u.active = '1')
                  AND (c.kind <> 'email' OR :email_ok = 1)
                ORDER BY d.next_attempt, d.id
                LIMIT 50");
            $now = self::utc();
            $stmt->bindValue('now_time', $now, \PDO::PARAM_STR);
            $stmt->bindValue('now_wait', $now, \PDO::PARAM_STR);
            $stmt->bindValue('email_ok', $this->left() >= self::EMAIL_START ? 1 : 0, \PDO::PARAM_INT);
            $stmt->execute();
            $candidates = array();
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (!isset($tried[(int) $row['id']])) $candidates[] = $row;
            }
            $stmt->closeCursor();
            if (!$candidates) break;
            foreach ($candidates as $row) {
                if ($this->left() < self::HTTP_START) {
                    $this->counts['out_of_time'] = true;
                    break 2;
                }
                // An email needs more time to start than an HTTP send, so one that can't start is left for a later run
                // and the sends behind it still get their turn
                if ((string) $row['kind'] === 'email' && $this->left() < self::EMAIL_START) {
                    $this->counts['out_of_time'] = true;
                    $tried[(int) $row['id']] = true;
                    continue;
                }
                $tried[(int) $row['id']] = true;
                $this->counts['work'] = true;
                $this->attempt((int) $row['id']);
            }
        }
        // Due sends left for lack of time (an email the query left out, or anything once too little time is left to
        // start the loop) count as waiting for a later run, so the task doesn't report nothing to send
        if (!$this->counts['out_of_time'] && $this->left() < self::EMAIL_START && $this->dueSend($this->left() >= self::HTTP_START)) {
            $this->counts['out_of_time'] = true;
        }
    }

    /*
     * Checks a claim's rows against the items' current state and the channel's current choices: array(valid rows, ids
     * to drop, ids whose key is released). A change row is dropped when its history row is gone or now holds another
     * row, a later delete row ends its item, or its field (or "only when it moves earlier") is no longer wanted. A
     * reminder row is dropped when its item is gone (or its id now belongs to another item), isn't live, has another
     * date, or, for a reminder, today's offset isn't the row's, and when reminders or the expired alert are now off. A
     * hosting row whose renewal state no longer matches is dropped too, with its key released when $attempted is false.
     * Valid reminder rows get days_left worked out again from today.
     */
    public function checkRows(array $channel, array $rows, $today, $hosting_date, $attempted)
    {
        $valid = array();
        $drop = array();
        $release = array();
        $by_type = array();
        foreach ($rows as $row) $by_type[(string) $row['item_type']][] = (int) $row['item_id'];

        $items = array();
        $history = array();
        $deleted = array();
        $is_change = in_array((string) ($rows[0]['event'] ?? ''), array('domain.changed', 'ssl.changed'), true);
        if ($is_change) {
            $ids = array_map(function ($row) { return (int) $row['history_id']; }, $rows);
            foreach ($this->pdo->query("
                SELECT id, item_type, item_id, changed_time
                FROM change_history
                WHERE id IN (" . implode(',', $ids) . ")")->fetchAll(\PDO::FETCH_ASSOC) as $found) {
                $history[(int) $found['id']] = $found;
            }
            foreach ($by_type as $type => $item_ids) {
                $stmt = $this->pdo->prepare("
                    SELECT item_id, MAX(id) AS last_delete
                    FROM change_history
                    WHERE item_type = :item_type
                      AND item_id IN (" . implode(',', array_unique($item_ids)) . ")
                      AND change_type = 'delete'
                    GROUP BY item_id");
                $stmt->bindValue('item_type', $type, \PDO::PARAM_STR);
                $stmt->execute();
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $found) $deleted[$type . ':' . (int) $found['item_id']] = (int) $found['last_delete'];
                $stmt->closeCursor();
            }
        } else {
            foreach ($by_type as $type => $item_ids) {
                foreach ($this->scanRows($type, 0, 0, array_unique($item_ids)) as $found) $items[$type . ':' . (int) $found['id']] = $found;
            }
        }
        $offsets = self::offsets($channel['reminder_days']);

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $type = (string) $row['item_type'];
            $key = $type . ':' . (int) $row['item_id'];
            if ($is_change) {
                $found = $history[(int) $row['history_id']] ?? null;
                $ok = $found !== null && (string) $found['item_type'] === $type && (int) $found['item_id'] === (int) $row['item_id']
                    && (string) $found['changed_time'] === (string) $row['event_time']
                    && ($deleted[$key] ?? 0) <= (int) $row['history_id']
                    && NotifyFields::alertable($type, $row['field'], $row['old_value'], $row['new_value'])
                    && self::wantsChange($channel, $type, (string) $row['field'], NotifyFields::groupFor((string) $row['source']), $row['old_value'], $row['new_value']);
                if ($ok) {
                    $valid[] = $row;
                } else {
                    $drop[] = $id;
                }
                continue;
            }
            $item = $items[$key] ?? null;
            $event = (string) $row['event'];
            // The same item, date, and date (an SSL certificate's own expiry or its order's), so a reminder never names
            // the wrong one
            $ok = $item !== null && (string) $item['insert_time'] === (string) $row['item_insert_time']
                && (string) $item['date'] === (string) $row['expiry_date'];
            // The message names the date as it is now: the item's current name, and the field that sets the date now
            // (an SSL certificate's own expiry or its order's, which can switch while the date stays the same)
            if ($ok) {
                $row['item_name'] = (string) $item['name'];
                $row['field'] = (string) $item['date_field'];
            }
            $state_drop = false;
            if ($ok) {
                $now_reminder = self::reminderFor($channel, $type, $item, $today, $hosting_date);
                if ($event === 'expiry.reminder') {
                    $ok = (int) $channel['send_reminders'] === 1 && $now_reminder !== null && $now_reminder[0] === 'expiry.reminder'
                        && self::applicableOffset($offsets, $now_reminder[2]) === (int) $row['offset_days'];
                    // Too early for its offset today (a time zone change since it was queued),
                    // with that offset still set: dropped, and its key freed when never attempted, so the scan queues
                    // it again once it's due
                    $state_drop = !$ok && (int) $channel['send_reminders'] === 1 && in_array((int) $row['offset_days'], $offsets, true)
                        && self::daysBetween($type === 'hosting' ? $hosting_date : $today, (string) $row['expiry_date']) > (int) $row['offset_days'];
                    if ($ok) $row['days_left'] = $now_reminder[2];
                } elseif ($type === 'hosting') {
                    // An Overdue or Confirm renewal row is sent only while the service's state is still that one
                    $ok = (int) $channel['remind_expired'] === 1 && $now_reminder !== null && $now_reminder[0] === $event;
                    $state_drop = !$ok && (int) $channel['remind_expired'] === 1;
                    if ($ok) $row['days_left'] = $now_reminder[2];
                } else {
                    // An expired alert goes only while the date has passed in the channel's zone today (a time zone
                    // change since it was queued can make it today's date again): if not, it's dropped, and its key is
                    // freed when it was never attempted, so a later scan queues it again once the date has passed
                    $days = self::daysBetween($today, (string) $row['expiry_date']);
                    $ok = (int) $channel['remind_expired'] === 1 && $days < 0;
                    $state_drop = !$ok && (int) $channel['remind_expired'] === 1;
                    if ($ok) $row['days_left'] = $days;
                }
            }
            if ($ok) {
                $row['name_now'] = $item['name'];
                $valid[] = $row;
            } else {
                $drop[] = $id;
                if ($state_drop && !$attempted) $release[] = $id;
            }
        }
        return array($valid, $drop, $release);
    }

    // Marks rows dropped, releasing the keys of $release (each replaced by the SHA-256 of released|<row id>)
    protected function dropRows(array $drop, array $release)
    {
        if ($drop) {
            $this->pdo->exec("
                UPDATE notification_outbox
                SET status = 'dropped'
                WHERE id IN (" . implode(',', array_map('intval', $drop)) . ")
                  AND status = 'pending'");
        }
        if ($release) {
            $this->pdo->exec("
                UPDATE notification_outbox
                SET dedupe_key = SHA2(CONCAT('released|', id), 256)
                WHERE id IN (" . implode(',', array_map('intval', $release)) . ")");
        }
        $this->counts['dropped'] += count($drop);
    }

    // The item arrays NotifyMessage takes, from checked rows
    public static function messageItems(array $rows)
    {
        $items = array();
        foreach ($rows as $row) {
            $items[] = array('type' => (string) $row['item_type'], 'id' => (int) $row['item_id'], 'name' => (string) $row['item_name'],
                'field' => (string) $row['field'], 'old' => (string) $row['old_value'], 'new' => (string) $row['new_value'],
                'source' => (string) $row['source'], 'via' => (string) $row['via'], 'changed_at' => (string) $row['event_time'],
                'expiry_date' => (string) $row['expiry_date'], 'days_left' => (int) $row['days_left'],
                'date_field' => (string) $row['field']);
        }
        return $items;
    }

    // The hourly count a channel uses: the channel's own, or for Email to me, the owner's (notification_tests), locked
    protected function hourCount(array $channel)
    {
        if ((string) $channel['kind'] === 'email') {
            $stmt = $this->pdo->prepare("
                INSERT IGNORE INTO notification_tests
                (user_id)
                VALUES
                (:user_id)");
            $stmt->bindValue('user_id', (int) $channel['user_id'], \PDO::PARAM_INT);
            $stmt->execute();
            $stmt = $this->pdo->prepare("
                SELECT email_hour_start AS hour_start, email_hour_count AS hour_count
                FROM notification_tests
                WHERE user_id = :user_id
                FOR UPDATE");
            $stmt->bindValue('user_id', (int) $channel['user_id'], \PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            return array((string) $row['hour_start'], (int) $row['hour_count']);
        }
        return array((string) $channel['hour_start'], (int) $channel['hour_count']);
    }

    // Writes the hourly count back (see hourCount())
    protected function setHourCount(array $channel, $start, $count)
    {
        if ((string) $channel['kind'] === 'email') {
            $stmt = $this->pdo->prepare("
                UPDATE notification_tests
                SET email_hour_start = :hour_start,
                    email_hour_count = :hour_count
                WHERE user_id = :user_id");
            $stmt->bindValue('user_id', (int) $channel['user_id'], \PDO::PARAM_INT);
        } else {
            $stmt = $this->pdo->prepare("
                UPDATE notification_channels
                SET hour_start = :hour_start,
                    hour_count = :hour_count
                WHERE id = :user_id");
            $stmt->bindValue('user_id', (int) $channel['id'], \PDO::PARAM_INT);
        }
        $stmt->bindValue('hour_start', (string) $start, \PDO::PARAM_STR);
        $stmt->bindValue('hour_count', (int) $count, \PDO::PARAM_INT);
        $stmt->execute();
    }

    public static function capFor($type)
    {
        return (string) $type === 'webhook' ? self::CAP_WEBHOOK : self::CAP;
    }

    // Reads one delivery row, locked when $lock
    protected function delivery($id, $lock = false)
    {
        $stmt = $this->pdo->prepare("
            SELECT *
            FROM notification_deliveries
            WHERE id = :id" . ($lock ? "
            FOR UPDATE" : ""));
        $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: null;
    }

    /*
     * One attempt at a delivery: the claim (one transaction), then the request (after the claim commits, with the mark
     * set just before it), then the result (another transaction)
     */
    public function attempt($delivery_row_id)
    {
        $claim = $this->claim($delivery_row_id);
        if ($claim === null) return;
        list($delivery, $channel, $payload) = $claim;

        $pdo = $this->pdo;
        $id = (int) $delivery['id'];
        // The mark is refused once the channel's destination has changed since the claim (its revision raised), so a
        // claimed send never goes to an address or URL that was replaced in between. A later request of the same
        // attempt (such as Matrix's message after its room lookup) calls it with $again, which checks the same without
        // setting the mark. Both also check a personal channel's owner is still active, since the send can wait on a
        // lookup after the claim.
        $owner_active = "(c.user_id = 0 OR EXISTS (SELECT 1 FROM users AS u WHERE u.id = c.user_id AND u.active = '1'))";
        $mark = function ($again = false) use ($pdo, $id, $owner_active) {
            if ($again) {
                $stmt = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM notification_deliveries AS d
                    JOIN notification_channels AS c ON c.id = d.channel_id
                    WHERE d.id = :id
                      AND d.status = 'sending'
                      AND c.revision = d.revision
                      AND " . $owner_active);
                $stmt->bindValue('id', $id, \PDO::PARAM_INT);
                $stmt->execute();
                $same = (int) $stmt->fetchColumn() === 1;
                $stmt->closeCursor();
                return $same;
            }
            $stmt = $pdo->prepare("
                UPDATE notification_deliveries AS d
                JOIN notification_channels AS c ON c.id = d.channel_id
                SET d.request_started = '1'
                WHERE d.id = :id
                  AND d.status = 'sending'
                  AND d.request_started = '0'
                  AND c.revision = d.revision
                  AND " . $owner_active);
            $stmt->bindValue('id', $id, \PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->rowCount() === 1;
        };

        if (isset($payload['result'])) {
            $result = array('result' => $payload['result'], 'status' => 0, 'retry_after' => null, 'unsent' => false);
        } elseif ((string) $channel['kind'] === 'email') {
            $result = $this->sendEmail($payload, $mark);
        } elseif ($this->left() < self::HTTP_START) {
            // The claim can wait for a lock, so the time is checked again after it: an HTTP send that can't start now
            // (its lookup and request need HTTP_START) is unsent, its claim given back
            $result = array('result' => '', 'status' => 0, 'retry_after' => null, 'unsent' => true);
        } else {
            $result = $this->sendHttp($channel, $payload, $mark, $this->deadline);
        }
        $this->record($delivery, $result);
    }

    // An HTTP attempt: the destination checked, then the bridge or the webhook through the guarded client
    public static function sendHttp(array $channel, array $payload, $mark, $deadline)
    {
        $type = (string) $channel['type'];
        $destination = NotifyServices::destination($type, $payload['config'], $payload['secrets']);
        if ($destination === null) return array('result' => 'config_error', 'status' => 0, 'retry_after' => null, 'unsent' => false);
        $rule = NotifyHttp::rule($channel['user_id'], $channel['allow_private'], $type);
        list($client, $refusal) = NotifyHttp::clientFor($destination[0], $destination[1], $destination[2], $rule, $deadline, $mark);
        if ($client === null) return array('result' => $refusal, 'status' => 0, 'retry_after' => null, 'unsent' => false);
        if ($type === 'webhook') {
            return NotifyWebhook::send($payload['config'], $payload['secrets'], $payload['event'], $payload['delivery_id'],
                $payload['body'], $client);
        }
        return NotifyTransports::send($type, $payload['config'], $payload['secrets'], $payload['summary'], $client);
    }

    // An Email to me attempt, with the mark set just before the email is handed off
    protected function sendEmail(array $payload, $mark)
    {
        if (!$mark()) return array('result' => '', 'status' => 0, 'retry_after' => null, 'unsent' => true);
        // The mark can wait for a lock, so the time is checked again after it: an email that can't start now is unsent
        if ($this->left() < self::EMAIL_START) return array('result' => '', 'status' => 0, 'retry_after' => null, 'unsent' => true);
        $sent = self::emailSend($payload['to'], $payload['email']);
        // The SMTP server is the install's, not the channel's, so a guard refusal of it (a local error or a destination
        // that isn't allowed) is a server_problem, which never adds to the channel's failures
        $result = $sent ? 'ok' : (in_array(self::$email_failure, array('local', 'not_allowed'), true) ? 'server_problem' : 'email_failed');
        return array('result' => $result, 'status' => 0, 'retry_after' => null, 'unsent' => false);
    }

    // Hands an email off through Email::send() with a short timeout (the tests replace it)
    public static $email_sender = null;
    // Why the last emailSend() failed (Email::$last_failure): 'not_allowed', 'local', or ''
    public static $email_failure = '';
    public static function emailSend($to, array $message)
    {
        self::$email_failure = '';
        if (self::$email_sender !== null) return (bool) call_user_func(self::$email_sender, $to, $message);
        list($subject, $html, $text) = $message;
        $email = new Email();
        // TRANSLATORS: The kind of email, shown in the email's details.
        $sent = $email->send(_('Notification'), $to, $subject, $html, $text, 10);
        if (!$sent) self::$email_failure = (string) $email->last_failure;
        return $sent;
    }

    /*
     * The claim: in one transaction, the channel locked and checked (active, the revision, no wait, the owner still
     * active), the rows checked again, the hourly slot taken, the attempt counted, the delivery marked 'sending' with the
     * values it overwrote in claim_undo, and the request built. Returns array(delivery, channel, payload) or null when
     * nothing is to be sent now.
     */
    protected function claim($delivery_row_id)
    {
        $this->pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
        $this->pdo->beginTransaction();
        try {
            $peek = $this->delivery($delivery_row_id);
            if (!$peek) {
                $this->pdo->commit();
                return null;
            }
            $channel = $this->channel((int) $peek['channel_id'], true);
            $delivery = $this->delivery($delivery_row_id, true);
            $now = self::utc();
            if (!$channel || !$delivery || (string) $delivery['status'] !== 'pending' || (int) $delivery['revision'] !== (int) $channel['revision']
                || (int) $channel['active'] !== 1 || (string) $channel['wait_until'] > $now || (string) $delivery['next_attempt'] > $now
                || (int) $delivery['group_dropping'] !== 0) {
                $this->pdo->commit();
                return null;
            }
            if ((int) $channel['user_id'] > 0 && !$this->ownerActive((int) $channel['user_id'])) {
                $this->pdo->commit();
                return null;
            }

            // The rows, checked
            $webhook = (string) $channel['type'] === 'webhook';
            $stmt = $this->pdo->prepare("
                SELECT *
                FROM notification_outbox
                WHERE delivery_id = :delivery_id
                  AND status = 'pending'
                ORDER BY id
                LIMIT " . self::CLAIM_READ);
            $stmt->bindValue('delivery_id', (string) $delivery['delivery_id'], \PDO::PARAM_STR);
            $stmt->execute();
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            list($zone, $language) = $this->placeOf($channel);
            $today = self::local($zone)->format('Y-m-d');
            $hosting_date = Hosting::isAvailable($this->pdo) ? Hosting::hostingDate($this->pdo, self::now()) : $today;
            // Ever attempted: Resume gives a delivery fresh attempts but keeps its last attempt's time
            $attempted = (int) $delivery['attempts'] > 0 || !Time::isUnset((string) $delivery['last_attempt']);
            list($valid, $drop, $release) = $rows ? $this->checkRows($channel, $rows, $today, $hosting_date, $attempted)
                : array(array(), array(), array());
            $this->dropRows($drop, $release);
            // A freed key can only be queued again by a scan, and today's may already be done, so the next one is due
            if ($release) $this->rescan((int) $channel['id']);
            if (!$webhook) $valid = array_slice($valid, 0, NotifyMessage::SUMMARY_ITEMS);
            // The types of every item the summary counts, not only the ones it names, so its title never calls a mixed
            // group all domains (see NotifyMessage::summary())
            $group_types = array();
            if (!$webhook) {
                $stmt = $this->pdo->prepare("
                    SELECT DISTINCT item_type
                    FROM notification_outbox
                    WHERE delivery_id = :delivery_id
                      AND status = 'pending'");
                $stmt->bindValue('delivery_id', (string) $delivery['delivery_id'], \PDO::PARAM_STR);
                $stmt->execute();
                $group_types = array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
                $stmt->closeCursor();
            }
            $item_count = max(0, (int) $delivery['item_count'] - count($drop));

            if (!$valid) {
                $left = (int) $this->pdo->query("
                    SELECT COUNT(*)
                    FROM notification_outbox
                    WHERE delivery_id = " . $this->pdo->quote((string) $delivery['delivery_id']) . "
                      AND status = 'pending'")->fetchColumn();
                $stmt = $this->pdo->prepare("
                    UPDATE notification_deliveries
                    SET status = :status,
                        item_count = :item_count,
                        rows_finalized = :finalized
                    WHERE id = :id");
                $stmt->bindValue('status', $left === 0 ? 'dropped' : 'pending', \PDO::PARAM_STR);
                $stmt->bindValue('item_count', $item_count, \PDO::PARAM_INT);
                $stmt->bindValue('finalized', $left === 0 ? 1 : 0, \PDO::PARAM_INT);
                $stmt->bindValue('id', (int) $delivery['id'], \PDO::PARAM_INT);
                $stmt->execute();
                $this->pdo->commit();
                return null;
            }

            // The hourly slot
            list($hour_start, $hour_count) = $this->hourCount($channel);
            if ((string) $hour_start <= self::utc(self::now() - 3600)) {
                $hour_start = $now;
                $hour_count = 0;
            }
            if ($hour_count >= self::capFor($channel['type'])) {
                $release_time = self::utc(strtotime($hour_start . ' UTC') + 3600);
                $stmt = $this->pdo->prepare("
                    UPDATE notification_deliveries
                    SET item_count = :item_count,
                        next_attempt = :release_time
                    WHERE id = :id");
                $stmt->bindValue('item_count', $item_count, \PDO::PARAM_INT);
                $stmt->bindValue('release_time', $release_time, \PDO::PARAM_STR);
                $stmt->bindValue('id', (int) $delivery['id'], \PDO::PARAM_INT);
                $stmt->execute();
                $stmt = $this->pdo->prepare("UPDATE notification_channels SET cap_release_time = :release_time WHERE id = :id");
                $stmt->bindValue('release_time', $release_time, \PDO::PARAM_STR);
                $stmt->bindValue('id', (int) $channel['id'], \PDO::PARAM_INT);
                $stmt->execute();
                $this->pdo->commit();
                return null;
            }
            // The count's kind goes with it, so a slot given back after the channel's type changed returns to the
            // count it came from (see undoClaim())
            $undo = array('hour_start' => (string) $hour_start, 'hour_kind' => (string) $channel['kind'],
                'last_attempt_time' => (string) $channel['last_attempt_time'],
                'previous_attempt_time' => (string) $channel['previous_attempt_time'],
                'last_attempt' => (string) $delivery['last_attempt']);
            $this->setHourCount($channel, $hour_start, $hour_count + 1);

            $stmt = $this->pdo->prepare("
                UPDATE notification_channels
                SET previous_attempt_time = last_attempt_time,
                    last_attempt_time = :now_time,
                    cap_release_time = '1970-01-01 00:00:00',
                    slow_floor_time = '1970-01-01 00:00:00'
                WHERE id = :id");
            $stmt->bindValue('now_time', $now, \PDO::PARAM_STR);
            $stmt->bindValue('id', (int) $channel['id'], \PDO::PARAM_INT);
            $stmt->execute();
            $stmt = $this->pdo->prepare("
                UPDATE notification_deliveries
                SET status = 'sending',
                    attempts = attempts + 1,
                    last_attempt = :now_time,
                    request_started = '0',
                    claim_undo = :claim_undo,
                    item_count = :item_count
                WHERE id = :id");
            $stmt->bindValue('now_time', $now, \PDO::PARAM_STR);
            $stmt->bindValue('claim_undo', json_encode($undo), \PDO::PARAM_STR);
            $stmt->bindValue('item_count', $item_count, \PDO::PARAM_INT);
            $stmt->bindValue('id', (int) $delivery['id'], \PDO::PARAM_INT);
            $stmt->execute();

            // The request, built in memory in the channel's language
            list($config, $secrets, $state) = self::channelValues($channel);
            $payload = array('config' => $config, 'secrets' => $secrets, 'event' => (string) $delivery['event'],
                'delivery_id' => (string) $delivery['delivery_id']);
            if ($state !== '') {
                $payload['result'] = $state;
            } else {
                $items = self::messageItems($valid);
                $full_url = $this->full_url;
                $event = (string) $delivery['event'];
                $type = (string) $channel['type'];
                $built = self::inLanguage($language, function () use ($webhook, $event, $delivery, $items, $full_url, $type, $item_count, $group_types) {
                    if ($webhook) {
                        return array('body' => NotifyMessage::webhookPayload($event, (string) $delivery['delivery_id'],
                            (int) $delivery['part'], (int) $delivery['parts'], $items, $full_url));
                    }
                    $summary = NotifyMessage::summary($type, $event, $items, $item_count, $full_url, $group_types);
                    return array('summary' => $summary, 'email' => $type === 'email' ? NotifyMessage::email($summary) : null);
                });
                $payload = array_merge($payload, $built);
                if ((string) $channel['kind'] === 'email') {
                    $stmt = $this->pdo->prepare("SELECT email_address FROM users WHERE id = :id");
                    $stmt->bindValue('id', (int) $channel['user_id'], \PDO::PARAM_INT);
                    $stmt->execute();
                    $payload['to'] = (string) $stmt->fetchColumn();
                    $stmt->closeCursor();
                    if ($payload['to'] === '') $payload['result'] = 'no_address';
                }
            }
            $this->pdo->commit();
            return array($this->delivery($delivery_row_id), $channel, $payload);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /*
     * Gives back what an unsent claim took, from its claim_undo: the hourly slot (only while the count is still the
     * same hour's), the channel's attempt times, and the attempt itself, and puts the delivery back to pending. Inside
     * the caller's transaction, with the channel and the delivery locked.
     */
    protected function undoClaim(array $channel, array $delivery)
    {
        $undo = json_decode((string) $delivery['claim_undo'], true);
        if (is_array($undo)) {
            // The slot comes back only while the count is still the hour the claim used, to the count the claim took it
            // from (the owner's Email to me count, or the channel's own), even if the channel's type changed since
            $counted = isset($undo['hour_kind']) ? array('kind' => (string) $undo['hour_kind']) + $channel : $channel;
            list($start, $count) = $this->hourCount($counted);
            if ($count > 0 && (string) $start === (string) ($undo['hour_start'] ?? '')) $this->setHourCount($counted, $start, $count - 1);
            $stmt = $this->pdo->prepare("
                UPDATE notification_channels
                SET last_attempt_time = :last_time,
                    previous_attempt_time = :previous_time
                WHERE id = :id");
            $stmt->bindValue('last_time', (string) ($undo['last_attempt_time'] ?? self::UNSET_TIME), \PDO::PARAM_STR);
            $stmt->bindValue('previous_time', (string) ($undo['previous_attempt_time'] ?? self::UNSET_TIME), \PDO::PARAM_STR);
            $stmt->bindValue('id', (int) $channel['id'], \PDO::PARAM_INT);
            $stmt->execute();
        }
        $stmt = $this->pdo->prepare("
            UPDATE notification_deliveries
            SET status = 'pending',
                attempts = IF(attempts > 0, attempts - 1, 0),
                last_attempt = :last_attempt,
                request_started = '0',
                claim_undo = ''
            WHERE id = :id");
        $stmt->bindValue('last_attempt', (string) ($undo['last_attempt'] ?? self::UNSET_TIME), \PDO::PARAM_STR);
        $stmt->bindValue('id', (int) $delivery['id'], \PDO::PARAM_INT);
        $stmt->execute();
    }

    /*
     * The recipients of a pause email, chosen once when the channel is paused: the owner of a personal channel, or for a
     * system channel the active administrators who get expiration emails (at most 10), as "id:new" entries
     */
    protected function pauseRecipients(array $channel)
    {
        if ((int) $channel['user_id'] > 0) return (int) $channel['user_id'] . ':new';
        $ids = $this->pdo->query("
            SELECT u.id
            FROM users AS u
            JOIN user_settings AS us ON us.user_id = u.id
            WHERE u.admin = '1'
              AND u.active = '1'
              AND us.expiration_emails = '1'
            ORDER BY u.id
            LIMIT 10")->fetchAll(\PDO::FETCH_COLUMN);
        return implode(',', array_map(function ($id) { return (int) $id . ':new'; }, $ids));
    }

    /*
     * Records an attempt's result, in one transaction with the channel and the delivery locked. A result for a delivery
     * whose revision isn't the channel's changes nothing on the channel (the delivery is dropped). See the class comment
     * for what each result does.
     */
    public function record(array $delivery, array $result)
    {
        $this->pdo->beginTransaction();
        try {
            $channel = $this->channel((int) $delivery['channel_id'], true);
            $delivery = $this->delivery((int) $delivery['id'], true);
            if (!$delivery || (string) $delivery['status'] !== 'sending') {
                $this->pdo->commit();
                return;
            }
            // Nothing was sent, so the claim is given back first (its hourly slot included), even when the destination
            // changed meanwhile: the old revision's delivery is then purged with the rest of its work
            if ($channel && !empty($result['unsent'])) {
                $this->undoClaim($channel, $delivery);
                $this->unsent_now[(int) $delivery['id']] = true;
                $this->pdo->commit();
                return;
            }
            if (!$channel || (int) $delivery['revision'] !== (int) $channel['revision']) {
                $this->finish($delivery, 'dropped', '');
                $this->pdo->commit();
                return;
            }
            $channel = $this->gapReset($channel);
            $now = self::utc();
            $code = (string) $result['result'];

            if ($code === 'ok') {
                $this->finish($delivery, 'sent', 'ok', $now);
                $stmt = $this->pdo->prepare("
                    UPDATE notification_channels
                    SET last_success = :now_time,
                        last_result = 'ok',
                        failures = 0,
                        failing_since = '1970-01-01 00:00:00',
                        rate_limited_since = '1970-01-01 00:00:00'
                    WHERE id = :id");
                $stmt->bindValue('now_time', $now, \PDO::PARAM_STR);
                $stmt->bindValue('id', (int) $channel['id'], \PDO::PARAM_INT);
                $stmt->execute();
                $this->counts['sent']++;
                $this->pdo->commit();
                return;
            }

            if ($code === 'rate_limited') {
                $wait = self::utc(self::now() + (int) ($result['retry_after'] ?? 600));
                $since = (string) $channel['rate_limited_since'];
                // A first 429 (gapReset() has already cleared the period after a long gap) starts counting again
                if (Time::isUnset($since)) {
                    $since = (string) $delivery['last_attempt'];
                }
                $stmt = $this->pdo->prepare("
                    UPDATE notification_deliveries
                    SET status = 'pending',
                        attempts = IF(attempts > 0, attempts - 1, 0),
                        next_attempt = :wait_until,
                        last_result = 'rate_limited',
                        request_started = '0',
                        claim_undo = ''
                    WHERE id = :id");
                $stmt->bindValue('wait_until', $wait, \PDO::PARAM_STR);
                $stmt->bindValue('id', (int) $delivery['id'], \PDO::PARAM_INT);
                $stmt->execute();
                $backlog = $since <= self::utc(self::now() - self::BACKLOG_DAYS * 86400);
                $stmt = $this->pdo->prepare("
                    UPDATE notification_channels
                    SET wait_until = :wait_until,
                        rate_limited_since = :since,
                        last_result = 'rate_limited',
                        active = :active,
                        paused_reason = :reason,
                        paused_time = :paused_time,
                        cleanup_from = :cleanup_from,
                        pause_notices = :notices
                    WHERE id = :id");
                $stmt->bindValue('wait_until', $wait, \PDO::PARAM_STR);
                $stmt->bindValue('since', $since, \PDO::PARAM_STR);
                $stmt->bindValue('active', $backlog ? 0 : 1, \PDO::PARAM_INT);
                $stmt->bindValue('reason', $backlog ? 'backlog' : '', \PDO::PARAM_STR);
                $stmt->bindValue('paused_time', $backlog ? $now : (string) $channel['paused_time'], \PDO::PARAM_STR);
                $stmt->bindValue('cleanup_from', $backlog ? $now : (string) $channel['cleanup_from'], \PDO::PARAM_STR);
                $stmt->bindValue('notices', $backlog ? $this->pauseRecipients($channel) : (string) $channel['pause_notices'], \PDO::PARAM_STR);
                $stmt->bindValue('id', (int) $channel['id'], \PDO::PARAM_INT);
                $stmt->execute();
                $this->counts['retry']++;
                $this->pdo->commit();
                return;
            }

            // A failure: temporary ones are retried until the seventh attempt, permanent ones end at once
            $attempts = (int) $delivery['attempts'];
            if (NotifyHttp::isTemporary($code) && $attempts < self::MAX_ATTEMPTS) {
                $next = self::utc(self::now() + self::RETRY_DELAYS[min($attempts, count(self::RETRY_DELAYS)) - 1]);
                $stmt = $this->pdo->prepare("
                    UPDATE notification_deliveries
                    SET status = 'pending',
                        next_attempt = :next_attempt,
                        last_result = :result,
                        request_started = '0',
                        claim_undo = ''
                    WHERE id = :id");
                $stmt->bindValue('next_attempt', $next, \PDO::PARAM_STR);
                $stmt->bindValue('result', $code, \PDO::PARAM_STR);
                $stmt->bindValue('id', (int) $delivery['id'], \PDO::PARAM_INT);
                $stmt->execute();
                $this->counts['retry']++;
            } else {
                $this->finish($delivery, 'failed', $code);
                $this->counts['failed']++;
                try {
                    $this->log->error('Notification :: SEND FAILED', array('Channel' => (int) $channel['id'],
                        'Delivery' => (string) $delivery['delivery_id'], 'Result' => $code));
                } catch (\Throwable $ignored) {
                }
            }
            $this->recordFailure($channel, $code, $now);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    // A failed attempt's effect on the channel: the result shown, and for a failure that counts, the streak and the pause
    protected function recordFailure(array $channel, $code, $now)
    {
        $counts = NotifyHttp::countsAsFailure($code);
        $failures = (int) $channel['failures'] + ($counts ? 1 : 0);
        $since = $counts && Time::isUnset($channel['failing_since']) ? $now : (string) $channel['failing_since'];
        $pause = $counts && (int) $channel['active'] === 1 && $failures >= self::PAUSE_FAILURES && !Time::isUnset($since)
            && $since <= self::utc(self::now() - self::PAUSE_HOURS * 3600);
        $stmt = $this->pdo->prepare("
            UPDATE notification_channels
            SET last_failure = :now_time,
                last_result = :result,
                failures = :failures,
                failing_since = :since,
                active = :active,
                paused_reason = :reason,
                paused_time = :paused_time,
                cleanup_from = :cleanup_from,
                pause_notices = :notices
            WHERE id = :id");
        $stmt->bindValue('now_time', $now, \PDO::PARAM_STR);
        $stmt->bindValue('result', $code, \PDO::PARAM_STR);
        $stmt->bindValue('failures', min(65535, $failures), \PDO::PARAM_INT);
        $stmt->bindValue('since', $since, \PDO::PARAM_STR);
        $stmt->bindValue('active', $pause ? 0 : (int) $channel['active'], \PDO::PARAM_INT);
        $stmt->bindValue('reason', $pause ? 'failing' : (string) $channel['paused_reason'], \PDO::PARAM_STR);
        $stmt->bindValue('paused_time', $pause ? $now : (string) $channel['paused_time'], \PDO::PARAM_STR);
        $stmt->bindValue('cleanup_from', $pause ? $now : (string) $channel['cleanup_from'], \PDO::PARAM_STR);
        $stmt->bindValue('notices', $pause ? $this->pauseRecipients($channel) : (string) $channel['pause_notices'], \PDO::PARAM_STR);
        $stmt->bindValue('id', (int) $channel['id'], \PDO::PARAM_INT);
        $stmt->execute();
    }

    // Ends a delivery ('sent', 'failed', or 'dropped') and copies that state to its pending rows, in the caller's transaction
    protected function finish(array $delivery, $status, $result, $sent_time = null)
    {
        $stmt = $this->pdo->prepare("
            UPDATE notification_deliveries
            SET status = :status,
                last_result = :result,
                sent_time = :sent_time,
                request_started = '0',
                claim_undo = '',
                rows_finalized = '1'
            WHERE id = :id");
        $stmt->bindValue('status', $status, \PDO::PARAM_STR);
        $stmt->bindValue('result', (string) $result, \PDO::PARAM_STR);
        $stmt->bindValue('sent_time', $sent_time ?? (string) $delivery['sent_time'], \PDO::PARAM_STR);
        $stmt->bindValue('id', (int) $delivery['id'], \PDO::PARAM_INT);
        $stmt->execute();
        $stmt = $this->pdo->prepare("
            UPDATE notification_outbox
            SET status = :status
            WHERE delivery_id = :delivery_id
              AND status = 'pending'");
        $stmt->bindValue('status', $status, \PDO::PARAM_STR);
        $stmt->bindValue('delivery_id', (string) $delivery['delivery_id'], \PDO::PARAM_STR);
        $stmt->execute();
    }

    // ---------------------------------------------------------------- recovery, purge, Resume, and housekeeping

    /*
     * An attempt made more than a day after the channel's attempt before it (both claim times) ends any rate-limit
     * period, whatever its answer, so a gap with no attempts never counts as being rate limited. Runs with the channel
     * locked, and returns the channel as it now stands.
     */
    private function gapReset(array $channel)
    {
        $previous = (string) $channel['previous_attempt_time'];
        $last = (string) $channel['last_attempt_time'];
        if (Time::isUnset((string) $channel['rate_limited_since']) || Time::isUnset($previous) || Time::isUnset($last)) {
            return $channel;
        }
        if ($previous >= self::utc(strtotime($last . ' UTC') - 86400)) return $channel;
        $stmt = $this->pdo->prepare("UPDATE notification_channels SET rate_limited_since = :unset WHERE id = :id");
        $stmt->bindValue('unset', self::UNSET_TIME, \PDO::PARAM_STR);
        $stmt->bindValue('id', (int) $channel['id'], \PDO::PARAM_INT);
        $stmt->execute();
        $channel['rate_limited_since'] = self::UNSET_TIME;
        return $channel;
    }

    /*
     * Deliveries a run that died left 'sending' (never this run's own unsent ones): one without the mark is given back
     * (see undoClaim()), and one with it had its request started, so its outcome is unknown and it's retried on the
     * usual schedule as 'interrupted', which never adds to the channel's failures
     */
    public function recover()
    {
        $ids = $this->pdo->query("
            SELECT id
            FROM notification_deliveries
            WHERE status = 'sending'
            ORDER BY id
            LIMIT 1000")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            if (isset($this->unsent_now[(int) $id])) continue;
            $this->counts['work'] = true;
            $peek = $this->delivery((int) $id);
            if (!$peek) continue;
            $this->pdo->beginTransaction();
            try {
                $channel = $this->channel((int) $peek['channel_id'], true);
                $delivery = $this->delivery((int) $id, true);
                if (!$delivery || (string) $delivery['status'] !== 'sending') {
                    $this->pdo->commit();
                    continue;
                }
                if (!$channel) {
                    $this->finish($delivery, 'dropped', '');
                } elseif ((int) $delivery['request_started'] === 0) {
                    $this->undoClaim($channel, $delivery);
                } else {
                    if ((int) $delivery['revision'] === (int) $channel['revision']) $this->gapReset($channel);
                    $attempts = (int) $delivery['attempts'];
                    if ($attempts >= self::MAX_ATTEMPTS) {
                        $this->finish($delivery, 'failed', 'interrupted');
                    } else {
                        $stmt = $this->pdo->prepare("
                            UPDATE notification_deliveries
                            SET status = 'pending',
                                next_attempt = :next_attempt,
                                last_result = 'interrupted',
                                request_started = '0',
                                claim_undo = ''
                            WHERE id = :id");
                        $stmt->bindValue('next_attempt', self::utc(self::now() + self::RETRY_DELAYS[max(1, min($attempts, 6)) - 1]), \PDO::PARAM_STR);
                        $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
                        $stmt->execute();
                    }
                }
                $this->pdo->commit();
                $this->counts['recovered']++;
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
        }
    }

    /*
     * Deletes the unfinished work of a channel's earlier revisions (after a destination edit), and of a channel that's
     * gone, at most HOUSEKEEPING_BATCH rows a call, channel by channel so each delete uses the tables' channel indexes:
     * the pending outbox rows, then the unfinished deliveries, never a 'sending' one (recovery settles those first).
     * Returns whether it used its whole batch (so there may be more).
     */
    public function purgeOldRevisions()
    {
        $batch = self::HOUSEKEEPING_BATCH;
        $revisions = array();
        foreach ($this->pdo->query("SELECT id, revision FROM notification_channels")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $revisions[(int) $row['id']] = (int) $row['revision'];
        }
        // Every channel with rows (read through the indexes that start with channel_id), with the revision kept: a gone
        // channel's rows are all deleted
        $targets = array();
        foreach (array('notification_outbox', 'notification_deliveries') as $table) {
            foreach ($this->pdo->query("SELECT DISTINCT channel_id FROM `" . $table . "`")->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $targets[(int) $id] = $revisions[(int) $id] ?? PHP_INT_MAX;
            }
        }
        $deleted = 0;
        foreach ($targets as $channel_id => $revision) {
            $unfinished = array('notification_outbox' => "status = 'pending'", 'notification_deliveries' => "status IN ('building', 'pending')");
            foreach ($unfinished as $table => $statuses) {
                if ($deleted >= $batch) break 2;
                $stmt = $this->pdo->prepare("
                    DELETE FROM `" . $table . "`
                    WHERE channel_id = :channel_id
                      AND revision < :revision
                      AND " . $statuses . "
                    LIMIT " . (int) ($batch - $deleted));
                $stmt->bindValue('channel_id', $channel_id, \PDO::PARAM_INT);
                $stmt->bindValue('revision', $revision, \PDO::PARAM_INT);
                $stmt->execute();
                $deleted += $stmt->rowCount();
            }
        }
        if ($deleted > 0) {
            $this->counts['tidied'] += $deleted;
            $this->counts['work'] = true;
        }
        return $deleted >= $batch;
    }

    /*
     * Resume's background work, for each channel marked 'resuming': its unfinished groups started within RESUME_DAYS get
     * a fresh set of attempts now, older ones are dropped, ungrouped rows queued before the Resume's cutoff are dropped,
     * and then the channel is made active again, all in one transaction per channel
     */
    public function resumeWork()
    {
        $ids = $this->pdo->query("
            SELECT id
            FROM notification_channels
            WHERE paused_reason = 'resuming'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            // One batch per transaction (RESUME_BATCH deliveries and as many ungrouped rows), each started only while time
            // is left, so a long backlog spreads over runs, and the channel turns active with its last batch
            $done = false;
            while (!$done) {
                if ($this->left() < 2) return;
                $this->counts['work'] = true;
                $this->pdo->beginTransaction();
                try {
                    $channel = $this->channel((int) $id, true);
                    if (!$channel || (string) $channel['paused_reason'] !== 'resuming') {
                        $this->pdo->commit();
                        continue 2;
                    }
                    // The same cutoff for groups as for ungrouped rows: 7 days before the click (resume_drop_before), so a
                    // late run doesn't shorten the window the Resume promised
                    $cutoff = Time::isUnset((string) $channel['resume_drop_before'])
                        ? self::utc(self::now() - self::RESUME_DAYS * 86400) : (string) $channel['resume_drop_before'];
                    // Only deliveries still to handle: one already rearmed (pending, no attempts, due now) is left alone, so
                    // every batch makes progress
                    $stmt = $this->pdo->prepare("
                        SELECT *
                        FROM notification_deliveries
                        WHERE channel_id = :channel_id
                          AND revision = :revision
                          AND status IN ('building', 'pending', 'sending')
                          AND (status <> 'pending' OR attempts > 0 OR next_attempt > :now_time OR oldest_time < :cutoff)
                        ORDER BY id
                        LIMIT " . self::RESUME_BATCH . "
                        FOR UPDATE");
                    $stmt->bindValue('channel_id', (int) $id, \PDO::PARAM_INT);
                    $stmt->bindValue('revision', (int) $channel['revision'], \PDO::PARAM_INT);
                    $stmt->bindValue('now_time', self::utc(), \PDO::PARAM_STR);
                    $stmt->bindValue('cutoff', $cutoff, \PDO::PARAM_STR);
                    $stmt->execute();
                    $deliveries = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                    $stmt->closeCursor();
                    // A batch also stops once the deliveries it dropped have reached HOUSEKEEPING_BATCH rows (dropping one
                    // finishes all its rows), or time runs short, and what's left is handled by the next batch
                    $more = count($deliveries) >= self::RESUME_BATCH;
                    $rows = 0;
                    $out_of_time = false;
                    foreach ($deliveries as $delivery) {
                        if ($rows >= self::HOUSEKEEPING_BATCH || $this->left() < 2) {
                            $more = true;
                            $out_of_time = $this->left() < 2;
                            break;
                        }
                        if ((string) $delivery['status'] === 'sending' && (int) $delivery['request_started'] === 0) {
                            $this->undoClaim($channel, $delivery);
                            $delivery = $this->delivery((int) $delivery['id'], true);
                        }
                        if ((string) $delivery['oldest_time'] >= $cutoff) {
                            $stmt = $this->pdo->prepare("
                                UPDATE notification_deliveries
                                SET status = 'pending',
                                    attempts = 0,
                                    next_attempt = :now_time,
                                    request_started = '0',
                                    claim_undo = ''
                                WHERE id = :id");
                            $stmt->bindValue('now_time', self::utc(), \PDO::PARAM_STR);
                            $stmt->bindValue('id', (int) $delivery['id'], \PDO::PARAM_INT);
                            $stmt->execute();
                        } else {
                            $this->finish($delivery, 'dropped', '');
                            $rows += max(1, (int) $delivery['item_count']);
                        }
                    }
                    // A batch stopped for time, or whose deliveries (or their query) used up the time, commits what it did
                    // and leaves the ungrouped rows' drop (up to RESUME_BATCH rows) to a later run, so it never runs past
                    // the deadline
                    if ($out_of_time || $this->left() < 2) {
                        $this->pdo->commit();
                        continue;
                    }
                    $stmt = $this->pdo->prepare("
                        UPDATE notification_outbox
                        SET status = 'dropped'
                        WHERE channel_id = :channel_id
                          AND revision = :revision
                          AND status = 'pending'
                          AND group_id = ''
                          AND insert_time < :drop_before
                        LIMIT " . self::RESUME_BATCH);
                    $stmt->bindValue('channel_id', (int) $id, \PDO::PARAM_INT);
                    $stmt->bindValue('revision', (int) $channel['revision'], \PDO::PARAM_INT);
                    $stmt->bindValue('drop_before', (string) $channel['resume_drop_before'], \PDO::PARAM_STR);
                    $stmt->execute();
                    if ($more || $stmt->rowCount() >= self::RESUME_BATCH) {
                        $this->pdo->commit();
                        continue;
                    }
                    $done = true;
                    $stmt = $this->pdo->prepare("
                        UPDATE notification_channels
                        SET active = '1',
                            paused_reason = '',
                            resume_drop_before = '1970-01-01 00:00:00'
                        WHERE id = :id");
                    $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
                    $stmt->execute();
                    $this->pdo->commit();
                } catch (\Throwable $e) {
                    if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                    throw $e;
                }
            }
        }
    }

    /*
     * Housekeeping, in batches of HOUSEKEEPING_BATCH while time is left: the 30-day cleanup of channels paused that long
     * (their unfinished work dropped, apart from ungrouped rows from the last RESUME_DAYS, which a Resume sends), then pruning, which only ever deletes finished rows: deliveries 30 days after
     * they were made once their whole group is finished, change rows 30 days after they were queued, reminder rows once
     * their date is more than a day past, expired and Confirm renewal rows once their item is gone or has another date,
     * and rows whose key was released
     */
    public function housekeeping()
    {
        if ($this->left() < 2) return;
        $batch = self::HOUSEKEEPING_BATCH;
        $old = self::utc(self::now() - self::CLEANUP_DAYS * 86400);
        $tidied = 0;

        // Only channels with something left to drop, so ones already cleaned up don't use the time on every pass and
        // keep the rest (and the pruning below) waiting
        $keep_from = self::utc(self::now() - self::RESUME_DAYS * 86400);
        $paused = $this->pdo->prepare("
            SELECT c.id
            FROM notification_channels c
            WHERE c.active = '0'
              AND c.paused_reason IN ('failing', 'backlog')
              AND c.cleanup_from < :old_time
              AND (EXISTS (SELECT 1
                           FROM notification_outbox o
                           WHERE o.channel_id = c.id
                             AND o.status = 'pending'
                             AND (o.group_id <> '' OR o.insert_time < :keep_from))
                   OR EXISTS (SELECT 1
                              FROM notification_deliveries d
                              WHERE d.channel_id = c.id
                                AND d.status IN ('building', 'pending')))
            ORDER BY c.id");
        $paused->bindValue('old_time', $old, \PDO::PARAM_STR);
        $paused->bindValue('keep_from', $keep_from, \PDO::PARAM_STR);
        $paused->execute();
        foreach ($paused->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            // The time is checked before each channel, so many paused channels after a long outage can't overrun the
            // run (the rest wait for the next day's pass)
            if ($this->left() < 2) break;
            $this->pdo->beginTransaction();
            try {
                $channel = $this->channel((int) $id, true);
                if ($channel && (int) $channel['active'] === 0 && in_array($channel['paused_reason'], array('failing', 'backlog'), true)
                    && (string) $channel['cleanup_from'] < $old) {
                    // Ungrouped rows from the last RESUME_DAYS stay, since a Resume sends those (a paused channel still
                    // queues, and builds no groups)
                    $stmt = $this->pdo->prepare("
                        UPDATE notification_outbox
                        SET status = 'dropped'
                        WHERE channel_id = :channel_id
                          AND status = 'pending'
                          AND (group_id <> '' OR insert_time < :keep_from)
                        LIMIT " . $batch);
                    $stmt->bindValue('channel_id', (int) $id, \PDO::PARAM_INT);
                    $stmt->bindValue('keep_from', $keep_from, \PDO::PARAM_STR);
                    $stmt->execute();
                    $dropped = $stmt->rowCount();
                    $tidied += $dropped;
                    // Its deliveries are finalized only once no waiting row is left (a full batch leaves the rest to
                    // the next run), so a Resume in between never finds rows tied to finished deliveries
                    if ($dropped < $batch) {
                        $stmt = $this->pdo->prepare("
                            UPDATE notification_deliveries
                            SET status = 'dropped',
                                rows_finalized = '1',
                                claim_undo = ''
                            WHERE channel_id = :channel_id
                              AND status IN ('building', 'pending')");
                        $stmt->bindValue('channel_id', (int) $id, \PDO::PARAM_INT);
                        $stmt->execute();
                        $tidied += $stmt->rowCount();
                    }
                }
                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
        }

        // Each prune below is one batch of at most HOUSEKEEPING_BATCH rows (the ids chosen first, then deleted with the
        // same conditions checked again), started only while time is left, and the rest waits for the next day's pass
        $open_groups = "NOT EXISTS (SELECT 1
                                    FROM (SELECT DISTINCT group_id
                                          FROM notification_deliveries
                                          WHERE status IN ('building', 'pending', 'sending')) AS open_groups
                                    WHERE open_groups.group_id = %s.group_id)";
        if ($this->left() >= 2) {
            $stmt = $this->pdo->prepare("
                SELECT d.id
                FROM notification_deliveries AS d
                WHERE d.status IN ('sent', 'failed', 'dropped')
                  AND d.rows_finalized = '1'
                  AND d.insert_time < :old_time
                  AND " . sprintf($open_groups, 'd') . "
                ORDER BY d.id
                LIMIT " . $batch);
            $stmt->bindValue('old_time', $old, \PDO::PARAM_STR);
            $stmt->execute();
            $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            $stmt->closeCursor();
            if ($ids) {
                $stmt = $this->pdo->prepare("
                    DELETE FROM notification_deliveries
                    WHERE id IN (" . implode(',', $ids) . ")
                      AND status IN ('sent', 'failed', 'dropped')
                      AND rows_finalized = '1'
                      AND " . sprintf($open_groups, 'notification_deliveries'));
                $stmt->execute();
                $tidied += $stmt->rowCount();
            }
        }

        if ($this->left() >= 2) {
            $stmt = $this->pdo->prepare("
                DELETE FROM notification_outbox
                WHERE status IN ('sent', 'failed', 'dropped')
                  AND ((event IN ('domain.changed', 'ssl.changed') AND insert_time < :old_time)
                    OR (event = 'expiry.reminder' AND expiry_date < :past_date)
                    OR dedupe_key = SHA2(CONCAT('released|', id), 256))
                LIMIT " . $batch);
            $stmt->bindValue('old_time', self::utc(self::now() - self::PRUNE_DAYS * 86400), \PDO::PARAM_STR);
            $stmt->bindValue('past_date', gmdate('Y-m-d', self::now() - 86400), \PDO::PARAM_STR);
            $stmt->execute();
            $tidied += $stmt->rowCount();
        }

        // An expired or Confirm renewal row goes once its item is gone or its date has moved. The DELETE checks that
        // again, so an item whose date moves and moves back between the SELECT and the DELETE keeps its row's key.
        foreach (array('domain' => "domains AS i WHERE i.id = {o}.item_id AND i.expiry_date = {o}.expiry_date",
                     'hosting' => "hosting_services AS i WHERE i.id = {o}.item_id AND i.expiry_date = {o}.expiry_date",
                     'ssl' => "ssl_certs AS i WHERE i.id = {o}.item_id AND " . SslOrderDate::nextSql('i') . " = {o}.expiry_date") as $type => $match) {
            if ($type === 'hosting' && !Hosting::isAvailable($this->pdo)) continue;
            if ($this->left() < 2) break;
            $gone = function ($outbox) use ($match) {
                return "NOT EXISTS (SELECT 1
                                    FROM " . str_replace('{o}', $outbox, $match) . "
                                      AND i.insert_time = " . $outbox . ".item_insert_time)";
            };
            $stmt = $this->pdo->prepare("
                SELECT o.id
                FROM notification_outbox AS o
                WHERE o.status IN ('sent', 'failed', 'dropped')
                  AND o.event IN ('expiry.expired', 'expiry.confirm')
                  AND o.item_type = :item_type
                  AND " . $gone('o') . "
                ORDER BY o.id
                LIMIT " . $batch);
            $stmt->bindValue('item_type', $type, \PDO::PARAM_STR);
            $stmt->execute();
            $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            $stmt->closeCursor();
            if (!$ids) continue;
            $stmt = $this->pdo->prepare("
                DELETE FROM notification_outbox
                WHERE id IN (" . implode(',', $ids) . ")
                  AND status IN ('sent', 'failed', 'dropped')
                  AND event IN ('expiry.expired', 'expiry.confirm')
                  AND " . $gone('notification_outbox'));
            $stmt->execute();
            $tidied += $stmt->rowCount();
        }
        if ($tidied > 0) {
            $this->counts['tidied'] += $tidied;
            $this->counts['work'] = true;
        }
    }

    // ---------------------------------------------------------------- the pages' writes

    /*
     * The fresh, locked authorization every channel write makes inside its transaction: for a system channel, the
     * settings and provider rows locked and the acting user still an active administrator who isn't read-only, with a
     * session that still passes. For a personal channel, it's the same locks and the user's own row read FOR UPDATE,
     * with a session that still passes. Returns '' when allowed, or the message to show.
     */
    public static function lockedAuthorization(\PDO $pdo, $system, array $session)
    {
        if ($system) {
            list($settings, $provider) = Sso::lockForAdmin($pdo);
            return Sso::actorProblem($pdo, $session, $settings, $provider) === '' ? '' : LastAdministrator::actorMessage();
        }
        $settings = Sso::lockSettings($pdo);
        $provider = Sso::isSsoSession($session) && Sso::hasProviderTable($pdo) ? Sso::lockProvider($pdo) : false;
        $stmt = $pdo->prepare("
            SELECT id, active, `password`, two_factor_stamp AS stamp, (username = :session_username) AS same_username
            FROM users
            WHERE id = :id
            FOR UPDATE");
        $stmt->bindValue('session_username', (string) ($session['s_username'] ?? ''), \PDO::PARAM_STR);
        $stmt->bindValue('id', (int) ($session['s_user_id'] ?? 0), \PDO::PARAM_INT);
        $stmt->execute();
        $user = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return Sso::sessionStillValid($pdo, $session, $settings, $provider, $user) === '' ? '' : LastAdministrator::actorMessage();
    }

    // The channels a page lists: a user's own, or the system channels ($user_id 0)
    public static function channelsFor(\PDO $pdo, $user_id)
    {
        $stmt = $pdo->prepare("
            SELECT *
            FROM notification_channels
            WHERE user_id = :user_id
            ORDER BY name, id");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows;
    }

    // One channel of a page's kind (a user's own, or a system channel), or null. It's locked when $lock is true.
    public static function ownedChannel(\PDO $pdo, $id, $user_id, $lock = false)
    {
        $stmt = $pdo->prepare("
            SELECT *
            FROM notification_channels
            WHERE id = :id
              AND user_id = :user_id" . ($lock ? "
            FOR UPDATE" : ""));
        $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: null;
    }

    // How many deliveries of a channel ended 'failed' (still in the table)
    public static function failedCount(\PDO $pdo, $channel_id)
    {
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM notification_deliveries AS d
            JOIN notification_channels AS c ON c.id = d.channel_id AND c.revision = d.revision
            WHERE d.channel_id = :channel_id
              AND d.status = 'failed'");
        $stmt->bindValue('channel_id', (int) $channel_id, \PDO::PARAM_INT);
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $count;
    }

    // A channel's state's label: Active, Failing, Paused, or Resuming
    public static function stateLabel(array $channel)
    {
        // TRANSLATORS: A notification channel's state.
        if ((string) $channel['paused_reason'] === 'resuming') return _('Resuming');
        // TRANSLATORS: A notification channel's state.
        if ((int) $channel['active'] !== 1) return _('Paused');
        // TRANSLATORS: A notification channel's state.
        if ((int) $channel['failures'] > 0) return _('Failing');
        return _('Active');
    }

    /*
     * A destination edit, in the caller's transaction with the channel locked: the revision raised, destination_since
     * set to a fresh time, the reminder scan reset, the old endpoint's state cleared (the hourly count stays), and a pause
     * kept with its cleanup counted from now. The old revision's unfinished work is deleted by the task afterwards.
     */
    public static function destinationEdited(\PDO $pdo, $channel_id)
    {
        $stmt = $pdo->prepare("
            UPDATE notification_channels
            SET revision = revision + 1,
                destination_since = :now_time,
                reminder_scan_date = '1970-01-01',
                reminder_cursor = '',
                last_reminder_date = '1970-01-01',
                failures = 0,
                failing_since = '1970-01-01 00:00:00',
                rate_limited_since = '1970-01-01 00:00:00',
                wait_until = '1970-01-01 00:00:00',
                slow_floor_time = '1970-01-01 00:00:00',
                last_result = '',
                cleanup_from = IF(active = '0', :now_cleanup, cleanup_from)
            WHERE id = :id");
        $now = self::utc();
        $stmt->bindValue('now_time', $now, \PDO::PARAM_STR);
        $stmt->bindValue('now_cleanup', $now, \PDO::PARAM_STR);
        $stmt->bindValue('id', (int) $channel_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    // A reminder choice change, in the caller's transaction: the scan reset, and an unfinished scan's ungrouped rows deleted
    public static function remindersChanged(\PDO $pdo, array $channel)
    {
        if ((int) $channel['reminder_scan_id'] > (int) $channel['last_finished_scan_id']) {
            $stmt = $pdo->prepare("
                DELETE FROM notification_outbox
                WHERE channel_id = :channel_id
                  AND revision = :revision
                  AND scan_id = :scan_id
                  AND group_id = ''
                  AND status = 'pending'");
            $stmt->bindValue('channel_id', (int) $channel['id'], \PDO::PARAM_INT);
            $stmt->bindValue('revision', (int) $channel['revision'], \PDO::PARAM_INT);
            $stmt->bindValue('scan_id', (int) $channel['reminder_scan_id'], \PDO::PARAM_INT);
            $stmt->execute();
        }
        $stmt = $pdo->prepare("
            UPDATE notification_channels
            SET reminder_scan_date = '1970-01-01',
                reminder_cursor = '',
                last_reminder_date = '1970-01-01',
                last_finished_scan_id = reminder_scan_id
            WHERE id = :id");
        $stmt->bindValue('id', (int) $channel['id'], \PDO::PARAM_INT);
        $stmt->execute();
    }

    /*
     * Deletes a channel with its outbox rows and deliveries, in the caller's transaction: any unsent claim on it is
     * settled first (an unmarked one gives back its hourly slot, which matters for Email to me's per-user count)
     */
    public static function deleteChannel(\PDO $pdo, $channel_id)
    {
        $notify = new self($pdo);
        $channel = $notify->channel($channel_id, true);
        if (!$channel) return;
        $stmt = $pdo->prepare("
            SELECT *
            FROM notification_deliveries
            WHERE channel_id = :channel_id
              AND status = 'sending'
            FOR UPDATE");
        $stmt->bindValue('channel_id', (int) $channel_id, \PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $delivery) {
            if ((int) $delivery['request_started'] === 0) $notify->undoClaim($channel, $delivery);
        }
        $stmt->closeCursor();
        foreach (array('notification_outbox', 'notification_deliveries') as $table) {
            $stmt = $pdo->prepare("DELETE FROM `" . $table . "` WHERE channel_id = :channel_id");
            $stmt->bindValue('channel_id', (int) $channel_id, \PDO::PARAM_INT);
            $stmt->execute();
        }
        $stmt = $pdo->prepare("DELETE FROM notification_channels WHERE id = :id");
        $stmt->bindValue('id', (int) $channel_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /*
     * Deletes a user's channels and their notification rows, and takes the user out of every system channel's pause
     * email list, in the caller's transaction (the user delete). Only once the tables exist: a database error throws,
     * so the delete stops rather than leaving channels behind.
     */
    public static function deleteUser(\PDO $pdo, $user_id)
    {
        if (!self::anyTableExists($pdo)) return;
        // Every channel row this changes is locked first, in one statement in id order (as the fan-out locks them), so
        // the two can't each hold a lock the other is waiting for
        $stmt = $pdo->prepare("
            SELECT id
            FROM notification_channels
            WHERE user_id = :user_id
               OR (user_id = 0 AND pause_notices <> '')
            ORDER BY id
            FOR UPDATE");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $stmt->closeCursor();
        $stmt = $pdo->prepare("SELECT id FROM notification_channels WHERE user_id = :user_id ORDER BY id");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) self::deleteChannel($pdo, (int) $id);
        $rows = $pdo->query("
            SELECT id, pause_notices
            FROM notification_channels
            WHERE user_id = 0
              AND pause_notices <> ''
            ORDER BY id
            FOR UPDATE")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $kept = array();
            foreach (explode(',', (string) $row['pause_notices']) as $entry) {
                if ((int) explode(':', $entry)[0] !== (int) $user_id) $kept[] = $entry;
            }
            $update = $pdo->prepare("UPDATE notification_channels SET pause_notices = :notices WHERE id = :id");
            $update->bindValue('notices', implode(',', $kept), \PDO::PARAM_STR);
            $update->bindValue('id', (int) $row['id'], \PDO::PARAM_INT);
            $update->execute();
        }
        $stmt = $pdo->prepare("DELETE FROM notification_tests WHERE user_id = :user_id");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    // A user's Email to me channel gets a new destination (their address changed), in the caller's transaction
    public static function emailAddressChanged(\PDO $pdo, $user_id)
    {
        if (!self::isAvailable($pdo)) return;
        $stmt = $pdo->prepare("
            SELECT id
            FROM notification_channels
            WHERE user_id = :user_id
              AND type = 'email'
            FOR UPDATE");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) self::destinationEdited($pdo, (int) $id);
    }

    /*
     * The Resume click, in the caller's transaction with the channel locked: the channel shows as Resuming, its failure
     * streak and 429 wait are cleared, and the task does the rest (see resumeWork()). A second click while it's still
     * Resuming keeps the first click's cutoff, so the window it promised doesn't shrink
     */
    public static function resume(\PDO $pdo, $channel_id)
    {
        $stmt = $pdo->prepare("
            UPDATE notification_channels
            SET resume_drop_before = IF(paused_reason = 'resuming' AND resume_drop_before > '1970-01-01 00:00:00',
                    resume_drop_before, :drop_before),
                paused_reason = 'resuming',
                failures = 0,
                failing_since = '1970-01-01 00:00:00',
                rate_limited_since = '1970-01-01 00:00:00',
                wait_until = '1970-01-01 00:00:00',
                pause_notices = ''
            WHERE id = :id
              AND active = '0'");
        $stmt->bindValue('drop_before', self::utc(self::now() - self::RESUME_DAYS * 86400), \PDO::PARAM_STR);
        $stmt->bindValue('id', (int) $channel_id, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() === 1;
    }

    /*
     * Takes a user's Send Test allowance (one test every TEST_SECONDS across all their channels, and one email test an
     * hour), with one conditional write committed on its own, so two requests at once can't both pass. A save with a new
     * destination takes the same allowance as an HTTP test. Returns whether it was taken.
     */
    public static function takeTestAllowance(\PDO $pdo, $user_id, $email)
    {
        $now = self::utc();
        $test_cutoff = self::utc(self::now() - self::TEST_SECONDS);
        $email_cutoff = self::utc(self::now() - self::EMAIL_TEST_SECONDS);
        if ($email) {
            $stmt = $pdo->prepare("
                INSERT INTO notification_tests
                (user_id, last_test_time, last_email_test_time)
                VALUES
                (:user_id, :now_one, :now_two)
                ON DUPLICATE KEY UPDATE
                    last_email_test_time = IF(last_test_time <= :test_cutoff_one AND last_email_test_time <= :email_cutoff_one, VALUES(last_email_test_time), last_email_test_time),
                    last_test_time = IF(last_test_time <= :test_cutoff_two AND last_email_test_time = VALUES(last_email_test_time), VALUES(last_test_time), last_test_time)");
            $stmt->bindValue('test_cutoff_one', $test_cutoff, \PDO::PARAM_STR);
            $stmt->bindValue('email_cutoff_one', $email_cutoff, \PDO::PARAM_STR);
            $stmt->bindValue('test_cutoff_two', $test_cutoff, \PDO::PARAM_STR);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO notification_tests
                (user_id, last_test_time, last_email_test_time)
                VALUES
                (:user_id, :now_one, '1970-01-01 00:00:00')
                ON DUPLICATE KEY UPDATE
                    last_test_time = IF(last_test_time <= :test_cutoff_one, VALUES(last_test_time), last_test_time)");
            $stmt->bindValue('test_cutoff_one', $test_cutoff, \PDO::PARAM_STR);
        }
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->bindValue('now_one', $now, \PDO::PARAM_STR);
        if ($email) $stmt->bindValue('now_two', $now, \PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    /*
     * A Send Test to a channel (its stored values), with no delivery and no mark: array(result code, HTTP status). Email
     * to me goes to $email_to. The message is written in $language.
     */
    public static function sendTest(\PDO $pdo, array $channel, $language, $email_to = '')
    {
        list($config, $secrets, $state) = self::channelValues($channel);
        if ($state !== '') return array($state, 0);
        $notify = new self($pdo);
        $full_url = $notify->fullUrl();
        $type = (string) $channel['type'];
        // Each test has its own delivery ID, so a receiver that skips repeated IDs still takes a second test
        $delivery_id = 'test-' . bin2hex(random_bytes(8));
        $payload = self::inLanguage($language, function () use ($type, $full_url, $config, $secrets, $delivery_id) {
            $summary = NotifyMessage::testSummary($type, $full_url);
            return array('config' => $config, 'secrets' => $secrets, 'event' => 'test', 'delivery_id' => $delivery_id,
                'summary' => $summary, 'email' => NotifyMessage::email($summary),
                'body' => NotifyMessage::webhookPayload('test', $delivery_id, 1, 1, array(), $full_url));
        });
        if ((string) $channel['kind'] === 'email') {
            if ((string) $email_to === '') return array('no_address', 0);
            return array(self::emailSend($email_to, $payload['email']) ? 'ok' : 'email_failed', 0);
        }
        $result = self::sendHttp($channel, $payload, null, microtime(true) + 25);
        if (!empty($result['unsent'])) return array('unsent_time', 0);
        return array((string) $result['result'], (int) $result['status']);
    }

    /*
     * The Dashboard notice counts for one owner ($user_id, or 0 for the system channels): array(paused channels,
     * channels with a delivery that ended 'failed' since $seen_after (when the owner last opened the page)
     */
    public static function problemCounts(\PDO $pdo, $user_id, $seen_after = self::UNSET_TIME)
    {
        if (!self::isAvailable($pdo)) return array(0, 0);
        $stmt = $pdo->prepare("
            SELECT
                (SELECT COUNT(*)
                 FROM notification_channels
                 WHERE user_id = :user_id_one
                   AND active = '0') AS paused,
                (SELECT COUNT(DISTINCT d.channel_id)
                 FROM notification_deliveries AS d
                 JOIN notification_channels AS c ON c.id = d.channel_id AND c.revision = d.revision
                 WHERE c.user_id = :user_id_two
                   AND d.status = 'failed'
                   AND d.last_attempt > :seen_after) AS failed");
        $stmt->bindValue('user_id_one', (int) $user_id, \PDO::PARAM_INT);
        $stmt->bindValue('user_id_two', (int) $user_id, \PDO::PARAM_INT);
        $stmt->bindValue('seen_after', (string) $seen_after, \PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return array((int) $row['paused'], (int) $row['failed']);
    }

    // The session key that holds when the owner last opened a Notifications page ('settings' or 'admin')
    public static function seenKey($page)
    {
        return 's_notify_seen_' . ($page === 'admin' ? 'admin' : 'settings');
    }

    /*
     * The Dashboard's warnings: the user's own paused channels and failed alerts, and for an administrator who isn't
     * read-only, the system channels'. A failed alert's warning stops once its page has been opened in this session
     * (seenKey()), and a paused channel's stays until it's resumed or deleted.
     */
    public static function problemHtml(System $system, \PDO $pdo, array $session, $is_admin, $demo)
    {
        if ($demo || !self::isAvailable($pdo)) return '';
        $html = '';
        $scopes = array(array((int) ($session['s_user_id'] ?? 0), 'settings', '/settings/notifications/'));
        if ($is_admin) $scopes[] = array(0, 'admin', '/admin/notifications/');
        foreach ($scopes as $scope) {
            list($owner, $page, $url) = $scope;
            if ($page === 'settings' && $owner === 0) continue;
            list($paused, $failed) = self::problemCounts($pdo, $owner, (string) ($session[self::seenKey($page)] ?? self::UNSET_TIME));
            if ($paused === 0 && $failed === 0) continue;
            $parts = array();
            // TRANSLATORS: %s is a number.
            if ($paused > 0) $parts[] = sprintf(ngettext('%s channel is paused.', '%s channels are paused.', $paused), number_format($paused));
            // TRANSLATORS: %s is a number.
            if ($failed > 0) $parts[] = sprintf(ngettext("%s channel has alerts that couldn't be sent.", "%s channels have alerts that couldn't be sent.", $failed), number_format($failed));
            $headline = $page === 'admin' ? _('Some system notification channels need attention') : _('Some of your notification channels need attention');
            $html .= $system->showProblem($headline, implode(' ', $parts), array(array(WEB_ROOT . $url, _('Open Notifications'))));
        }
        return $html;
    }

    /*
     * The pause emails still to send, oldest pause first: for each paused channel, its recipients at 'new' or 'try1'
     * (whose earlier send was cut short), as array(channel row, user id) pairs, at most $limit. A recipient found at
     * 'try2' had both tries cut short and is marked done without a send.
     */
    public static function pendingPauseNotices(\PDO $pdo, $limit = 20)
    {
        $out = array();
        $rows = $pdo->query("
            SELECT *
            FROM notification_channels
            WHERE active = '0'
              AND paused_reason IN ('failing', 'backlog')
              AND (pause_notices LIKE '%:new%' OR pause_notices LIKE '%:try%')
            ORDER BY paused_time, id")->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            foreach (explode(',', (string) $row['pause_notices']) as $entry) {
                list($user_id, $state) = array_pad(explode(':', $entry, 2), 2, '');
                if ($state === 'try2') {
                    self::pauseNoticeStep($pdo, (int) $row['id'], (string) $row['paused_time'], (int) $user_id, 'try2', 'done');
                } elseif (($state === 'new' || $state === 'try1') && count($out) < $limit) {
                    $out[] = array($row, (int) $user_id);
                }
            }
        }
        return $out;
    }

    /*
     * Moves one recipient of a channel's pause email from $from to $to ('new' -> 'try1' -> 'try2', or to 'done'), under
     * the channel row's lock, only while the channel is still paused with the same paused_time and the recipient is
     * still at $from, so a Resume or a deletion while an email is in flight is never undone. Returns whether it moved.
     */
    public static function pauseNoticeStep(\PDO $pdo, $channel_id, $paused_time, $user_id, $from, $to)
    {
        $moved = false;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                SELECT pause_notices, paused_time, active
                FROM notification_channels
                WHERE id = :id
                FOR UPDATE");
            $stmt->bindValue('id', (int) $channel_id, \PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if ($row && (string) $row['active'] === '0' && (string) $row['paused_time'] === (string) $paused_time) {
                $entries = array();
                foreach (explode(',', (string) $row['pause_notices']) as $entry) {
                    if ($entry === (int) $user_id . ':' . $from) {
                        $entry = (int) $user_id . ':' . $to;
                        $moved = true;
                    }
                    $entries[] = $entry;
                }
                if ($moved) {
                    $update = $pdo->prepare("
                        UPDATE notification_channels
                        SET pause_notices = :notices
                        WHERE id = :id");
                    $update->bindValue('notices', implode(',', $entries), \PDO::PARAM_STR);
                    $update->bindValue('id', (int) $channel_id, \PDO::PARAM_INT);
                    $update->execute();
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return $moved;
    }

} //@formatter:on
