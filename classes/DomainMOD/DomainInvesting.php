<?php
/**
 * /classes/DomainMOD/DomainInvesting.php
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
 * Domain investing's schema and the checks that say what's there (see the domain investing plan,
 * .data/plans/PROFIT-LOSS-PLAN.local.md). The feature comes in parts, each with its own tables and columns, so each part
 * works as soon as its own schema is there, and a database restored from an older backup simply doesn't show it until
 * Upgrade Database. Part 1, 'for_sale', is the managed Marketplaces list (marketplaces), each domain's listings
 * (domain_listings), the for-sale columns on domains, the For Sale List's four settings, and the four Domains list
 * Display Settings. Part 2, 'offers', is the offers log (domain_offers, see DomainOffers) and its three Domains list
 * Display Settings. Part 3, 'ledger', is Profit and Loss (domain_transactions, see DomainLedger), each domain's
 * status_date and status_revision, and settings.record_renewals. Part 4, 'decision', is Renew or Drop (see
 * RenewalDecision): each domain's renewal decision, the expiry date it was made for, and the day it was set, and the
 * Domains list's Renewal Decision Display Setting.
 */
class DomainInvesting
{
    // The database version that adds the first parts (see tableExists())
    const AVAILABLE_FROM = '5.01.0';

    // The parts
    const FOR_SALE = 'for_sale';
    const OFFERS = 'offers';
    const LEDGER = 'ledger';
    const DECISION = 'decision';

    // The database version each part comes with (see isAvailable() and RestoreRecovery::investingCleanup()), so a
    // database restored from a version before a part's never has that part's columns repaired into it
    const PART_VERSIONS = array(self::FOR_SALE => '5.01.0', self::OFFERS => '5.01.0', self::LEDGER => '5.01.0',
        self::DECISION => '5.01.0');

    // The Renewal Decision filter's key on domains (see DomainFilters), added with the decision part's columns
    const DECISION_KEY_SQL = "KEY `renewal_decision` (`renewal_decision`, `renewal_decision_expiry`)";

    // The empty date, as the other date columns use it
    const NOT_SET = '1970-01-01';

    // The creation type a user's marketplace gets by default (Manual, the second of creation_types' seed rows, as
    // install/go.php adds them)
    const CREATION_MANUAL = 2;

    // The marketplaces a new install (and the 5.01.0 update) starts with. Dan.com was closed by GoDaddy in 2025, with its
    // listings moved to Afternic, so it isn't one of them.
    const SEED_MARKETPLACES = array(
        array('Afternic', 'https://www.afternic.com'),
        array('Sedo', 'https://sedo.com'));

    // The new columns on existing tables, by part, with their expected shapes: type, nullability, and default (see
    // DomainHealth::shapeProblems())
    const COLUMN_SHAPES = array(
        self::FOR_SALE => array(
            'domains' => array(
                'for_sale' => array('tinyint', 'NO', '0'),
                'asking_price' => array('decimal(12,2)', 'NO', '0.00'),
                'min_offer' => array('decimal(12,2)', 'NO', '0.00'),
                'sale_currency_id' => array('int unsigned', 'NO', '0'),
                'for_sale_date' => array('date', 'NO', self::NOT_SET)),
            'settings' => array(
                'for_sale_title' => array('varchar(100)', 'NO', ''),
                'for_sale_intro' => array('varchar(1000)', 'NO', ''),
                'for_sale_contact' => array('varchar(255)', 'NO', ''),
                'for_sale_language' => array('varchar(50)', 'NO', '')),
            'user_settings' => array(
                'display_domain_for_sale' => array('tinyint', 'NO', '0'),
                'display_domain_asking_price' => array('tinyint', 'NO', '0'),
                'display_domain_min_offer' => array('tinyint', 'NO', '0'),
                'display_domain_listed_on' => array('tinyint', 'NO', '0')),
            // The new tables' columns the code reads and writes
            'marketplaces' => array(
                'id' => array('int unsigned', 'NO', null),
                'name' => array('varchar(100)', 'NO', null),
                'url' => array('varchar(255)', 'NO', '')),
            'domain_listings' => array(
                'id' => array('int unsigned', 'NO', null),
                'domain_id' => array('int unsigned', 'NO', null),
                'marketplace_id' => array('int unsigned', 'NO', null),
                'listing_url' => array('varchar(2048)', 'NO', ''))),
        self::OFFERS => array(
            'user_settings' => array(
                'display_domain_offers' => array('tinyint', 'NO', '0'),
                'display_domain_highest_offer' => array('tinyint', 'NO', '0'),
                'display_domain_latest_offer' => array('tinyint', 'NO', '0')),
            // The new table's columns the code reads and writes
            'domain_offers' => array(
                'id' => array('int unsigned', 'NO', null),
                'domain_id' => array('int unsigned', 'NO', null),
                'offer_date' => array('date', 'NO', null),
                'kind' => array('tinyint', 'NO', null),
                'amount' => array('decimal(12,2)', 'NO', '0.00'),
                'currency_id' => array('int unsigned', 'NO', '0'),
                'marketplace_id' => array('int unsigned', 'NO', '0'),
                'outcome' => array('tinyint', 'NO', '1'),
                'outcome_date' => array('date', 'NO', self::NOT_SET),
                'notes' => array('longtext', 'NO', null),
                'revision' => array('int unsigned', 'NO', '0'),
                'created_by' => array('int unsigned', 'NO', '0'),
                'insert_time' => array('datetime', 'NO', '1970-01-01 00:00:00'),
                'update_time' => array('datetime', 'NO', '1970-01-01 00:00:00'))),
        self::LEDGER => array(
            'domains' => array(
                'status_date' => array('date', 'NO', self::NOT_SET),
                'status_revision' => array('int unsigned', 'NO', '0')),
            'settings' => array(
                'record_renewals' => array('tinyint', 'NO', '1')),
            // The new table's columns the code reads and writes
            'domain_transactions' => array(
                'id' => array('int unsigned', 'NO', null),
                'domain_id' => array('int unsigned', 'NO', null),
                'type' => array('tinyint', 'NO', null),
                'transaction_date' => array('date', 'NO', null),
                'amount' => array('decimal(12,2)', 'NO', null),
                'currency_id' => array('int unsigned', 'NO', null),
                'booked_amount' => array('decimal(12,2)', 'NO', null),
                'booked_currency_id' => array('int unsigned', 'NO', null),
                'years' => array('tinyint unsigned', 'NO', '0'),
                'paid_through' => array('date', 'NO', self::NOT_SET),
                'method' => array('tinyint', 'NO', '0'),
                'marketplace_id' => array('int unsigned', 'NO', '0'),
                'source' => array('tinyint', 'NO', '1'),
                'offer_id' => array('int unsigned', 'NO', '0'),
                'period_id' => array('int unsigned', 'NO', '0'),
                'notes' => array('longtext', 'NO', null),
                'revision' => array('int unsigned', 'NO', '0'),
                'created_by' => array('int unsigned', 'NO', '0'),
                'insert_time' => array('datetime', 'NO', '1970-01-01 00:00:00'),
                'update_time' => array('datetime', 'NO', '1970-01-01 00:00:00'))),
        self::DECISION => array(
            'domains' => array(
                'renewal_decision' => array('tinyint', 'NO', '0'),
                'renewal_decision_expiry' => array('date', 'NO', self::NOT_SET),
                'renewal_decision_date' => array('date', 'NO', self::NOT_SET)),
            'user_settings' => array(
                'display_domain_renewal_decision' => array('tinyint', 'NO', '0'))));

    /*
     * The new columns' definitions, by part, for the update block and the restore recovery's repair (see
     * RestoreRecovery::investingCleanup()): the type as SQL, the default as SQL, the column it goes after, and the
     * condition every saved value must meet to fit the type (on a non-NULL value)
     */
    const COLUMN_DEFINITIONS = array(
        self::FOR_SALE => array(
            'domains' => array(
                'for_sale' => array('TINYINT(1)', "'0'", 'privacy',
                    "CONCAT('', `for_sale`) REGEXP '^-?[0-9]{1,3}$' AND `for_sale` BETWEEN -128 AND 127"),
                'asking_price' => array('DECIMAL(12,2)', "'0.00'", 'for_sale',
                    "CONCAT('', `asking_price`) REGEXP '^[0-9]{1,10}(\\\\.[0-9]{1,2})?$'"),
                'min_offer' => array('DECIMAL(12,2)', "'0.00'", 'asking_price',
                    "CONCAT('', `min_offer`) REGEXP '^[0-9]{1,10}(\\\\.[0-9]{1,2})?$'"),
                'sale_currency_id' => array('INT(10) UNSIGNED', "'0'", 'min_offer',
                    "CONCAT('', `sale_currency_id`) REGEXP '^[0-9]{1,10}$' AND `sale_currency_id` <= 4294967295"),
                'for_sale_date' => array('DATE', "'" . self::NOT_SET . "'", 'sale_currency_id',
                    "CAST(`for_sale_date` AS CHAR) REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'")),
            'settings' => array(
                'for_sale_title' => array('VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci', "''", 'health_checks',
                    'CHAR_LENGTH(`for_sale_title`) <= 100'),
                'for_sale_intro' => array('VARCHAR(1000) CHARACTER SET utf8 COLLATE utf8_unicode_ci', "''", 'for_sale_title',
                    'CHAR_LENGTH(`for_sale_intro`) <= 1000'),
                'for_sale_contact' => array('VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci', "''", 'for_sale_intro',
                    'CHAR_LENGTH(`for_sale_contact`) <= 255'),
                'for_sale_language' => array('VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci', "''", 'for_sale_contact',
                    'CHAR_LENGTH(`for_sale_language`) <= 50')),
            'user_settings' => array(
                'display_domain_for_sale' => array('TINYINT(1)', "'0'", 'display_domain_health',
                    "CONCAT('', `display_domain_for_sale`) REGEXP '^-?[0-9]{1,3}$' AND `display_domain_for_sale` BETWEEN -128 AND 127"),
                'display_domain_asking_price' => array('TINYINT(1)', "'0'", 'display_domain_for_sale',
                    "CONCAT('', `display_domain_asking_price`) REGEXP '^-?[0-9]{1,3}$' AND `display_domain_asking_price` BETWEEN -128 AND 127"),
                'display_domain_min_offer' => array('TINYINT(1)', "'0'", 'display_domain_asking_price',
                    "CONCAT('', `display_domain_min_offer`) REGEXP '^-?[0-9]{1,3}$' AND `display_domain_min_offer` BETWEEN -128 AND 127"),
                'display_domain_listed_on' => array('TINYINT(1)', "'0'", 'display_domain_min_offer',
                    "CONCAT('', `display_domain_listed_on`) REGEXP '^-?[0-9]{1,3}$' AND `display_domain_listed_on` BETWEEN -128 AND 127"))),
        self::OFFERS => array(
            'user_settings' => array(
                'display_domain_offers' => array('TINYINT(1)', "'0'", 'display_domain_listed_on',
                    "CONCAT('', `display_domain_offers`) REGEXP '^-?[0-9]{1,3}$' AND `display_domain_offers` BETWEEN -128 AND 127"),
                'display_domain_highest_offer' => array('TINYINT(1)', "'0'", 'display_domain_offers',
                    "CONCAT('', `display_domain_highest_offer`) REGEXP '^-?[0-9]{1,3}$' AND `display_domain_highest_offer` BETWEEN -128 AND 127"),
                'display_domain_latest_offer' => array('TINYINT(1)', "'0'", 'display_domain_highest_offer',
                    "CONCAT('', `display_domain_latest_offer`) REGEXP '^-?[0-9]{1,3}$' AND `display_domain_latest_offer` BETWEEN -128 AND 127"))),
        self::LEDGER => array(
            'domains' => array(
                'status_date' => array('DATE', "'" . self::NOT_SET . "'", 'for_sale_date',
                    "CAST(`status_date` AS CHAR) REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'"),
                'status_revision' => array('INT(10) UNSIGNED', "'0'", 'status_date',
                    "CONCAT('', `status_revision`) REGEXP '^[0-9]{1,10}$' AND `status_revision` <= 4294967295")),
            'settings' => array(
                'record_renewals' => array('TINYINT(1)', "'1'", 'for_sale_language',
                    "CONCAT('', `record_renewals`) REGEXP '^-?[0-9]{1,3}$' AND `record_renewals` BETWEEN -128 AND 127"))),
        self::DECISION => array(
            'domains' => array(
                'renewal_decision' => array('TINYINT(1)', "'0'", 'status_revision',
                    "CONCAT('', `renewal_decision`) REGEXP '^-?[0-9]{1,3}$' AND `renewal_decision` BETWEEN -128 AND 127"),
                'renewal_decision_expiry' => array('DATE', "'" . self::NOT_SET . "'", 'renewal_decision',
                    "CAST(`renewal_decision_expiry` AS CHAR) REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'"),
                'renewal_decision_date' => array('DATE', "'" . self::NOT_SET . "'", 'renewal_decision_expiry',
                    "CAST(`renewal_decision_date` AS CHAR) REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'")),
            'user_settings' => array(
                'display_domain_renewal_decision' => array('TINYINT(1)', "'0'", 'display_domain_latest_offer',
                    "CONCAT('', `display_domain_renewal_decision`) REGEXP '^-?[0-9]{1,3}$' AND `display_domain_renewal_decision` BETWEEN -128 AND 127"))));

    // Each part's new tables (see tableSql()), in the order they're created
    const TABLES = array(self::FOR_SALE => array('marketplaces', 'domain_listings'), self::OFFERS => array('domain_offers'),
        self::LEDGER => array('domain_transactions'));

    /*
     * Each part's tables that must also be sound (see isAvailable()): InnoDB, with id as their primary key, id
     * AUTO_INCREMENT, and no other unique index (DomainHealth::tableIsSound()). A log changed to another engine or given
     * an extra unique key outside a restore is treated as unavailable rather than written to.
     */
    const SOUND_TABLES = array(self::OFFERS => array('domain_offers'), self::LEDGER => array('domain_transactions'));

    /*
     * The tables whose rows deleteForDomains() deletes that must be InnoDB, or a domain can't be deleted (see
     * deleteRefusal()), since a delete that doesn't roll back could lose their rows when the domain's delete rolls back
     */
    const DELETE_NEEDS_INNODB = array('domain_offers', 'domain_transactions');

    // Whether each part is there, by connection and part (see isAvailable())
    protected static $available = array();

    // The parts that are there apart from a SOUND_TABLES table that isn't sound, by connection and part (see
    // isAvailable() and needsRepair())
    protected static $unsound = array();

    /*
     * Whether the database has a part ($part, FOR_SALE by default): the part's version (PART_VERSIONS) or later, every one
     * of the part's new columns and tables in its expected shape, and its SOUND_TABLES sound. Worked out once per request for
     * each connection, and false if it can't be read.
     */
    public static function isAvailable($pdo = null, $part = self::FOR_SALE)
    {
        if (!isset(self::COLUMN_SHAPES[$part])) return false;
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_object($pdo)) return false;

        $key = spl_object_id($pdo) . ':' . $part;
        if (isset(self::$available[$key])) return self::$available[$key];

        try {
            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
            $available = $version !== '' && version_compare($version, self::PART_VERSIONS[$part] ?? self::AVAILABLE_FROM, '>=')
                && DomainHealth::shapeProblems($pdo, self::COLUMN_SHAPES[$part]) === array();
            foreach (self::SOUND_TABLES[$part] ?? array() as $table) {
                if (!$available) break;
                $available = DomainHealth::tableIsSound($pdo, $table, 'id',
                    array_values(array_diff(array_keys(self::COLUMN_SHAPES[$part][$table]), array('id'))), true, true);
                if (!$available) self::$unsound[$key] = true;
            }
        } catch (\Throwable $e) {
            $available = false;
            unset(self::$unsound[$key]);
        }

        return self::$available[$key] = $available;
    }

    /*
     * Whether a part isn't there only because one of its SOUND_TABLES tables isn't sound: the database is upgraded and
     * the part's columns and tables have their expected shape, but such a table was changed to another engine, lost
     * AUTO_INCREMENT on its id, or was given another unique index, so it needs repair rather than a database update
     */
    public static function needsRepair($pdo = null, $part = self::FOR_SALE)
    {
        if (self::isAvailable($pdo, $part)) return false;
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_object($pdo)) return false;
        return isset(self::$unsound[spl_object_id($pdo) . ':' . $part]);
    }

    // Forgets what isAvailable() and tableExists() worked out (after an upgrade or a restore, and for tests)
    public static function resetAvailable()
    {
        self::$available = array();
        self::$unsound = array();
        self::$tables = array();
    }

    // The domain investing tables that exist, with their columns, by connection (see tableExists())
    protected static $tables = array();

    /*
     * Whether a domain investing table exists, with the column a delete or count filters on ($column, such as domain_id),
     * whatever its part's availability (read from INFORMATION_SCHEMA.COLUMNS once per request for each connection).
     * Deletes check it rather than isAvailable(), which also depends on unrelated columns such as the Display Settings
     * ones, so a part turned off by a misshapen column never leaves rows behind (a domain's offers when it's deleted) or
     * lets a marketplace still named by them be deleted. A table that's missing the column is left alone, so its damage
     * never stops a domain or marketplace being deleted (the next restore or update recreates it). So is every table
     * while the database is older than AVAILABLE_FROM (such as a 5.0.0 backup restored over a newer one): its tables are
     * leftovers the update drops and creates again empty, so their rows never describe the restored domains. False if
     * it can't be read.
     */
    public static function tableExists($pdo, $table, $column)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_object($pdo)) return false;

        $key = spl_object_id($pdo);
        if (!isset(self::$tables[$key])) {
            try {
                $columns = array();
                $version = (string) $pdo->query("
                    SELECT db_version
                    FROM settings")->fetchColumn();
                if ($version === '' || version_compare($version, self::AVAILABLE_FROM, '<')) {
                    self::$tables[$key] = $columns;
                    return false;
                }
                foreach ($pdo->query("
                    SELECT TABLE_NAME, COLUMN_NAME
                    FROM INFORMATION_SCHEMA.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE()
                      AND TABLE_NAME IN ('marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions')")->fetchAll(\PDO::FETCH_NUM) as $row) {
                    $columns[strtolower((string) $row[0])][] = strtolower((string) $row[1]);
                }
                self::$tables[$key] = $columns;
            } catch (\Throwable $e) {
                return false;
            }
        }
        return in_array(strtolower((string) $column), self::$tables[$key][strtolower((string) $table)] ?? array(), true);
    }

    // A new table's definition, as install/go.php, the update block, and the restore recovery create it
    public static function tableSql($table)
    {
        switch ($table) {

            case 'marketplaces':
                return "
        CREATE TABLE IF NOT EXISTS `marketplaces` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `url` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . self::CREATION_MANUAL . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `name` (`name`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";

            case 'domain_listings':
                return "
        CREATE TABLE IF NOT EXISTS `domain_listings` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `marketplace_id` INT(10) UNSIGNED NOT NULL,
            `listing_url` VARCHAR(2048) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `domain_marketplace` (`domain_id`, `marketplace_id`),
            KEY `marketplace_id` (`marketplace_id`, `domain_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";

            // The offers log (part 2, see DomainOffers): one row per inquiry or offer
            case 'domain_offers':
                return "
        CREATE TABLE IF NOT EXISTS `domain_offers` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `offer_date` DATE NOT NULL,
            `kind` TINYINT(2) NOT NULL,
            `amount` DECIMAL(12,2) NOT NULL DEFAULT '0.00',
            `currency_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `marketplace_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `outcome` TINYINT(2) NOT NULL DEFAULT '1',
            `outcome_date` DATE NOT NULL DEFAULT '" . self::NOT_SET . "',
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `domain_date` (`domain_id`, `offer_date`),
            KEY `date_domain` (`offer_date`, `domain_id`),
            KEY `marketplace_id` (`marketplace_id`, `domain_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";

            // Profit and Loss's ledger (part 3, see DomainLedger): one row per amount paid or received for a domain
            case 'domain_transactions':
                return "
        CREATE TABLE IF NOT EXISTS `domain_transactions` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `type` TINYINT(2) NOT NULL,
            `transaction_date` DATE NOT NULL,
            `amount` DECIMAL(12,2) NOT NULL,
            `currency_id` INT(10) UNSIGNED NOT NULL,
            `booked_amount` DECIMAL(12,2) NOT NULL,
            `booked_currency_id` INT(10) UNSIGNED NOT NULL,
            `years` TINYINT(3) UNSIGNED NOT NULL DEFAULT '0',
            `paid_through` DATE NOT NULL DEFAULT '" . self::NOT_SET . "',
            `method` TINYINT(2) NOT NULL DEFAULT '0',
            `marketplace_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `source` TINYINT(2) NOT NULL DEFAULT '1',
            `offer_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `period_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `domain_date` (`domain_id`, `transaction_date`),
            KEY `date_domain` (`transaction_date`, `domain_id`),
            KEY `marketplace_id` (`marketplace_id`, `domain_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";

        }

        throw new \InvalidArgumentException('Unknown domain investing table');
    }

    // Adds the seed marketplaces (SEED_MARKETPLACES), for a table that was just created empty
    public static function seedMarketplaces(\PDO $pdo, $timestamp)
    {
        $installation = (int) $pdo->query("
            SELECT id
            FROM creation_types
            WHERE `name` = 'Installation'")->fetchColumn();
        if ($installation < 1) $installation = 1;

        $stmt = $pdo->prepare("
            INSERT INTO marketplaces
            (`name`, url, notes, creation_type_id, insert_time)
            VALUES
            (:name, :url, '', :creation_type_id, :insert_time)");
        foreach (self::SEED_MARKETPLACES as $seed) {
            $stmt->bindValue('name', $seed[0], \PDO::PARAM_STR);
            $stmt->bindValue('url', $seed[1], \PDO::PARAM_STR);
            $stmt->bindValue('creation_type_id', $installation, \PDO::PARAM_INT);
            $stmt->bindValue('insert_time', (string) $timestamp, \PDO::PARAM_STR);
            $stmt->execute();
        }
    }

    // The longest marketplace name, marketplace URL, and Listing URL, as the columns hold them
    const MAX_NAME = 100;
    const MAX_MARKETPLACE_URL = 255;
    const MAX_LISTING_URL = 2048;

    // The largest price the price columns hold (DECIMAL(12,2))
    const MAX_PRICE = '9999999999.99';

    // The message for a page or action that needs the 5.01.0 update's for-sale columns and tables
    public static function unavailableMessage()
    {
        return _('Domain investing becomes available after the next database update.');
    }

    // Why a Domains export with a For Sale or Listed On filter wasn't made (see domains/index.php)
    public static function exportRefusedMessage()
    {
        return _("The For Sale and Listed On filters aren't available until the database is upgraded, so the export wasn't made. Check the list and export it again.");
    }

    // Why the Domains list asks for a reload when its For Sale or Listed On filter is no longer available (see
    // domains/list-data.php)
    public static function filtersGoneMessage()
    {
        return _("The For Sale and Listed On filters aren't available until the database is upgraded. Reload the page to see the list without them.");
    }

    // The message for a marketplace that's gone since the form was opened
    public static function marketplaceGoneMessage()
    {
        return _('A marketplace on this form was deleted after the form was opened, so nothing was saved. Check the listings and save again.');
    }

    // The message for listings someone else changed since the form was opened (see ListingsChanged)
    public static function listingsChangedMessage()
    {
        return _("This domain's listings were changed by someone else after the form was opened, so nothing was saved. The form now shows the current listings. Check them and save again.");
    }

    /*
     * The message to show under a marketplace name typed into the form ($name, as posted), or '' when it can be saved:
     * at least two characters after trimming, at most MAX_NAME as it's stored (HTML-escaped, as the asset pages store
     * names, so an & counts as five), and no | (the separator the CSV importer will use between listings)
     */
    public static function nameError($name)
    {
        $name = is_scalar($name) ? trim((string) $name) : '';
        if (mb_strlen($name, 'UTF-8') < 2 || ctype_space($name)) return _('Enter the Marketplace name');
        if (mb_strlen(htmlspecialchars($name, ENT_QUOTES, 'UTF-8'), 'UTF-8') > self::MAX_NAME) {
            // TRANSLATORS: %s is a number of characters
            return sprintf(ngettext('The name can be up to %s character long.', 'The name can be up to %s characters long.', self::MAX_NAME),
                number_format(self::MAX_NAME));
        }
        if (strpos($name, '|') !== false) return _('The name can\'t contain a | character.');
        return '';
    }

    /*
     * The message to show under a URL typed into the form ($url, as posted), or '' when it can be saved (a blank URL can,
     * since every URL here is optional): an absolute http or https address, with no sign-in details in it, of at
     * most $max characters, counted as it's stored: HTML-escaped when $escaped (a marketplace's own URL, stored as the
     * asset pages store theirs), otherwise as typed (a Listing URL)
     */
    public static function urlError($url, $max, $escaped = false)
    {
        $url = is_scalar($url) ? trim((string) $url) : '';
        if ($url === '') return '';
        if (mb_strlen($escaped ? htmlspecialchars($url, ENT_QUOTES, 'UTF-8') : $url, 'UTF-8') > (int) $max) {
            // TRANSLATORS: %s is a number of characters
            return sprintf(ngettext('The URL can be up to %s character long.', 'The URL can be up to %s characters long.', (int) $max), number_format((int) $max));
        }
        if (preg_match('/[\x00-\x20\x7f]/', $url)) return _('Enter a URL that starts with http:// or https://.');
        // Checked without its #fragment, which the Redirect check's parser doesn't take (a marketplace's listing link can
        // have one), and saved as typed
        $parsed = RedirectCheck::normalizeAbsolute(self::withoutFragment($url), true);
        // The Redirect check's message, already translated
        if ($parsed === 'credentials') return RedirectCheck::targetErrorMessage('credentials');
        if (!is_array($parsed)) return _('Enter a URL that starts with http:// or https://.');
        // A host a browser refuses (such as marketplace.123, whose last label is a number), read as the For Sale List reads it
        $raw_host = parse_url(self::withoutFragment($url), PHP_URL_HOST);
        if (ForSaleList::canonicalHost(is_string($raw_host) ? $raw_host : $parsed['host']) === null) {
            return _('Enter a URL that starts with http:// or https://.');
        }
        return '';
    }

    // A URL without its #fragment, if it has one
    public static function withoutFragment($url)
    {
        $fragment_at = strpos((string) $url, '#');
        return $fragment_at === false ? (string) $url : substr((string) $url, 0, $fragment_at);
    }

    /*
     * A price typed into the form ($price, as posted) as array(message, amount): the message to show under its field (''
     * when it can be saved), and the amount as a two-decimal string ('0.00' for a blank price, which means no price). A
     * price is a plain number with a period for decimals and at most two decimal places, from 0 to MAX_PRICE.
     */
    public static function parsePrice($price)
    {
        $price = is_string($price) || is_int($price) || is_float($price) ? trim((string) $price) : '';
        if ($price === '') return array('', '0.00');
        if (strpos($price, ',') !== false && substr_count($price, ',') === 1 && strpos($price, '.') === false
            && preg_match('/^[0-9]+,[0-9]{1,2}$/', $price)) {
            /* TRANSLATORS: %s is an example price, such as 2500.00. */
            return array(sprintf(_('Use a period for decimals, such as %s.'), '2500.00'), '0.00');
        }
        if (preg_match('/^-/', $price) && preg_match('/[1-9]/', $price)) return array(_("A price can't be negative."), '0.00');
        if (!preg_match('/^-?([0-9]+)(\.([0-9]{0,2}))?$/', $price, $parts)) {
            /* TRANSLATORS: %s is an example price, such as 2500.00. */
            return array(sprintf(_('Enter the price as a number with up to two decimal places, such as %s.'), '2500.00'), '0.00');
        }
        $whole = ltrim($parts[1], '0');
        if ($whole === '') $whole = '0';
        $cents = str_pad($parts[3] ?? '', 2, '0');
        $amount = $whole . '.' . $cents;
        if (strlen($whole) > 10) {
            /* TRANSLATORS: %s is the largest price that can be saved, 9999999999.99. */
            return array(sprintf(_('The largest price that can be saved is %s.'), self::MAX_PRICE), '0.00');
        }
        return array('', $amount);
    }

    /*
     * The message for a minimum offer above the asking price (both two-decimal strings from parsePrice()), or '' when
     * they fit together: either can be 0.00 (no price), and a minimum offer can equal the asking price
     */
    public static function priceOrderError($asking_price, $min_offer)
    {
        if (self::isZero($asking_price) || self::isZero($min_offer)) return '';
        return self::compare($min_offer, $asking_price) > 0 ? _("The Minimum Offer can't be more than the Asking Price.") : '';
    }

    // Whether a two-decimal amount is zero
    public static function isZero($amount)
    {
        return preg_match('/^0*(\.0*)?$/', trim((string) $amount)) === 1;
    }

    // Compares two non-negative two-decimal amounts exactly, as strings (-1, 0, or 1)
    public static function compare($a, $b)
    {
        $split = function ($amount) {
            $parts = explode('.', trim((string) $amount) . '.');
            $whole = ltrim($parts[0], '0');
            return array(str_pad($whole, 12, '0', STR_PAD_LEFT), str_pad(substr($parts[1], 0, 2), 2, '0'));
        };
        return strcmp(implode('.', $split($a)), implode('.', $split($b))) <=> 0;
    }

    /*
     * The currency both prices are saved with: $currency_id when either price is set, and 0 when neither is (a domain
     * with no price has no currency), on every path that saves prices
     */
    public static function savedCurrencyId($asking_price, $min_offer, $currency_id)
    {
        return self::isZero($asking_price) && self::isZero($min_offer) ? 0 : (int) $currency_id;
    }

    // The status values (domains.active) that end a sale: a domain marked Sold or Expired is never for sale
    const CLOSED_STATUSES = array(0, 10);

    // Whether a status ends a sale (see CLOSED_STATUSES)
    public static function isClosedStatus($active)
    {
        return in_array((int) $active, self::CLOSED_STATUSES, true);
    }

    /*
     * How many domains are for sale, as the For Sale List counts them (for sale, and not Sold or Expired), or null before
     * the 5.01.0 database update adds the for-sale columns (see isAvailable())
     */
    public static function forSaleCount(\PDO $pdo)
    {
        if (!self::isAvailable($pdo)) return null;
        return (int) $pdo->query("
            SELECT count(*)
            FROM domains
            WHERE for_sale = '1'
              AND active NOT IN ('" . implode("', '", self::CLOSED_STATUSES) . "')")->fetchColumn();
    }

    // Every marketplace, by name, as id => name (the name as stored, HTML-escaped as the other asset names are)
    public static function marketplaces(\PDO $pdo)
    {
        return $pdo->query("
            SELECT id, `name`
            FROM marketplaces
            ORDER BY `name`, id")->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /*
     * The domains' listings, as domain id => array(marketplace id => Listing URL), sorted by marketplace id, with $lock
     * 'share' or 'update' adding the matching locking read (the caller has locked the domains first). Domains with none
     * are left out.
     */
    public static function listings(\PDO $pdo, $domain_ids, $lock = '')
    {
        $domain_ids = array_values(array_unique(array_map('intval', (array) $domain_ids)));
        $listings = array();
        if (!$domain_ids) return $listings;
        $suffix = $lock === 'update' ? ' FOR UPDATE' : ($lock === 'share' ? ' LOCK IN SHARE MODE' : '');
        foreach (array_chunk($domain_ids, 1000) as $chunk) {
            $stmt = $pdo->prepare("
                SELECT domain_id, marketplace_id, listing_url
                FROM domain_listings
                WHERE domain_id IN (" . implode(', ', array_fill(0, count($chunk), '?')) . ")
                ORDER BY domain_id, marketplace_id" . $suffix);
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $listings[(int) $row['domain_id']][(int) $row['marketplace_id']] = (string) $row['listing_url'];
            }
        }
        return $listings;
    }

    /*
     * Locks the marketplaces a save names (LOCK IN SHARE MODE, after the domain locks, in id order), so a marketplace
     * can't be deleted between the check and the write (its delete takes FOR UPDATE first, see
     * assets/edit/marketplace.php). Returns the ids that still exist, as id => name.
     */
    public static function lockMarketplaces(\PDO $pdo, $marketplace_ids)
    {
        $marketplace_ids = array_values(array_unique(array_map('intval', (array) $marketplace_ids)));
        sort($marketplace_ids);
        if (!$marketplace_ids) return array();
        $stmt = $pdo->prepare("
            SELECT id, `name`
            FROM marketplaces
            WHERE id IN (" . implode(', ', array_fill(0, count($marketplace_ids), '?')) . ")
            ORDER BY id
            LOCK IN SHARE MODE");
        $stmt->execute($marketplace_ids);
        return $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /*
     * Writes a domain's listings so they match $new (marketplace id => Listing URL), given its current ones ($old, read
     * under the domain's lock), in the caller's transaction: rows for marketplaces no longer listed are deleted, new ones
     * inserted, and a changed URL updated. Returns whether anything changed.
     */
    public static function writeListings(\PDO $pdo, $domain_id, array $old, array $new, $timestamp)
    {
        $changed = false;
        $gone = array_diff_key($old, $new);
        if ($gone) {
            $ids = array_map('intval', array_keys($gone));
            $stmt = $pdo->prepare("
                DELETE FROM domain_listings
                WHERE domain_id = ?
                  AND marketplace_id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ")");
            $stmt->execute(array_merge(array((int) $domain_id), $ids));
            $changed = true;
        }
        $insert = $pdo->prepare("
            INSERT INTO domain_listings
            (domain_id, marketplace_id, listing_url, insert_time, update_time)
            VALUES
            (:domain_id, :marketplace_id, :listing_url, :insert_time, :update_time)");
        $update = $pdo->prepare("
            UPDATE domain_listings
            SET listing_url = :listing_url,
                update_time = :update_time
            WHERE domain_id = :domain_id
              AND marketplace_id = :marketplace_id");
        foreach ($new as $marketplace_id => $url) {
            if (!array_key_exists($marketplace_id, $old)) {
                $insert->execute(array('domain_id' => (int) $domain_id, 'marketplace_id' => (int) $marketplace_id,
                    'listing_url' => (string) $url, 'insert_time' => (string) $timestamp, 'update_time' => (string) $timestamp));
                $changed = true;
            } elseif ((string) $old[$marketplace_id] !== (string) $url) {
                $update->execute(array('domain_id' => (int) $domain_id, 'marketplace_id' => (int) $marketplace_id,
                    'listing_url' => (string) $url, 'update_time' => (string) $timestamp));
                $changed = true;
            }
        }
        return $changed;
    }

    /*
     * The listings a form posted, as marketplace id => Listing URL (trimmed), from its ticked marketplaces
     * ($_POST['new_listing'], marketplace id => '1') and their URLs ($_POST['new_listing_url'], marketplace id => URL),
     * ignoring anything that isn't a whole-number id above 0
     */
    public static function postedListings($ticked, $urls)
    {
        $listings = array();
        if (!is_array($ticked)) return $listings;
        $urls = is_array($urls) ? $urls : array();
        foreach ($ticked as $id => $on) {
            if (!is_scalar($on) || (string) $on !== '1' || !preg_match('/^[1-9][0-9]{0,9}$/', (string) $id)) continue;
            $url = $urls[$id] ?? '';
            $listings[(int) $id] = is_scalar($url) ? trim((string) $url) : '';
        }
        ksort($listings);
        return $listings;
    }

    /*
     * The listings a form was drawn with, posted back as one field (see drawnField()) so a save can tell whether someone
     * else changed them in between: a fingerprint of the sorted (marketplace id, Listing URL) pairs
     */
    public static function fingerprint(array $listings)
    {
        ksort($listings);
        $pairs = array();
        foreach ($listings as $id => $url) $pairs[] = (int) $id . "\t" . (string) $url;
        return hash('sha256', implode("\n", $pairs));
    }

    /*
     * The signed-in user's stored rate for a domain's sale currency (d.sale_currency_id), as an SQL expression: NULL when
     * there's none, or when it's 0.0000, which counts as no rate (see Conversion::missingRates()). currency_conversions
     * has one row per user and currency, so it's a single value.
     */
    public static function conversionSql($user_id)
    {
        return "(SELECT fscc.conversion FROM currency_conversions AS fscc WHERE fscc.currency_id = d.sale_currency_id"
            . " AND fscc.user_id = '" . (int) $user_id . "' AND fscc.conversion > 0)";
    }

    // The Domains list's for-sale columns (see DomainList::selectSql()), for the user whose rates convert the prices
    public static function listSelect($user_id)
    {
        return ", d.for_sale, d.asking_price, d.min_offer, d.sale_currency_id,"
            . " (SELECT fsc.currency FROM currencies AS fsc WHERE fsc.id = d.sale_currency_id) AS sale_currency, "
            . self::conversionSql($user_id) . " AS sale_conversion";
    }

    /*
     * A price column's sort (Asking Price or Minimum Offer, $column 'asking_price' or 'min_offer'): domains whose price
     * can't be converted ("No rate") last whichever way the column is sorted, then the converted price (no price counts
     * as 0), then the list's usual tie-breakers (the domain)
     */
    public static function priceSort($column, $user_id)
    {
        $column = $column === 'min_offer' ? 'd.min_offer' : 'd.asking_price';
        $rate = self::conversionSql($user_id);
        return array(array("(CASE WHEN " . $column . " > 0 AND " . $rate . " IS NULL THEN 1 ELSE 0 END)", 'ASC'),
            "(CASE WHEN " . $column . " > 0 THEN " . $column . " * " . $rate . " ELSE 0 END)");
    }

    /*
     * A price cell's sort value on the Domains for Sale page's table ($key 'asking_price' or 'min_offer'), sorted as the
     * Domains list sorts its price columns (see priceSort()). It's "place|value" for DataTables' domainmod-in-group type
     * (see js/datatables.js), which sorts the place first, always ascending, then the value in the chosen direction. A
     * price that can't be converted ("1|") sorts last whichever way the column is sorted: its currency has no rate, or
     * $sort is missing or no longer matches the row, so a row never sorts by a value it doesn't show. Otherwise it's the
     * price in the user's currency, with no price (shown as "-" or "Make an offer") counting as 0. $row is a
     * ForSaleList::rows() row, and $sort the domain's row from the page's sort query: its sale currency's code, its
     * prices, and each price in the user's currency as "<key>_order" (null when there's no price or no rate).
     */
    public static function priceOrder(array $row, $key, ?array $sort)
    {
        if (self::isZero($row[$key]) || $row['currency'] === '') return '0|0';
        if ($sort === null || (string) $sort['currency'] !== $row['currency'] || (string) $sort[$key] !== $row[$key]
            || $sort[$key . '_order'] === null) return '1|';
        return '0|' . $sort[$key . '_order'];
    }

    // The Listed On column's sort: a domain's first marketplace name, so a domain with none sorts first ascending
    const LISTED_SORT = "(SELECT MIN(lsm.name) FROM domain_listings AS lsdl JOIN marketplaces AS lsm ON lsm.id = lsdl.marketplace_id WHERE lsdl.domain_id = d.id)";

    // The Domains list's search on the Listed On column: any of a domain's marketplace names, as a positive EXISTS, as
    // DomainListColumns::SERVICE_SEARCH searches its hosting services
    const LISTED_SEARCH = "EXISTS (SELECT 1 FROM domain_listings AS wsdl JOIN marketplaces AS wsm ON wsm.id = wsdl.marketplace_id WHERE wsdl.domain_id = d.id AND wsm.name LIKE :word ESCAPE '\\\\')";

    /*
     * A listing as a link to its marketplace page ($name is the marketplace's name as stored, HTML-escaped, and $url the
     * Listing URL as stored, checked as http or https when it was saved), or the name alone when it has no URL (or one
     * that isn't http or https). DomainMOD never fetches it.
     */
    public static function listingLink($name, $url)
    {
        $name = '<bdi>' . $name . '</bdi>';
        $url = (string) $url;
        if ($url === '' || !preg_match('#^https?://#i', $url)) return $name;
        return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">'
            . $name . '</a>';
    }

    /*
     * Each row's listings (as listing_names: a list of array('id', 'name', 'url'), in marketplace name order), read in a
     * few chunked queries, for the Domains list's Listed On column and Export. Rows keep their order.
     */
    public static function attachListings(\PDO $pdo, array $rows)
    {
        if (!$rows) return $rows;
        $ids = array_values(array_unique(array_map(function ($row) {
            return (int) $row->id;
        }, $rows)));
        $listings = array();
        foreach (array_chunk($ids, 1000) as $chunk) {
            $stmt = $pdo->prepare("
                SELECT dl.domain_id, m.id, m.`name`, dl.listing_url
                FROM domain_listings AS dl
                JOIN marketplaces AS m ON m.id = dl.marketplace_id
                WHERE dl.domain_id IN (" . implode(', ', array_fill(0, count($chunk), '?')) . ")
                ORDER BY m.`name`, m.id");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $listing) {
                $listings[(int) $listing['domain_id']][] = array('id' => (int) $listing['id'], 'name' => (string) $listing['name'],
                    'url' => (string) $listing['listing_url']);
            }
        }
        foreach ($rows as $row) $row->listing_names = $listings[(int) $row->id] ?? array();
        return $rows;
    }

    /*
     * The domain investing parts a saved list's SQL reads (FOR_SALE for the for-sale columns or domain_listings, OFFERS
     * for domain_offers, and DECISION for the renewal decision columns), so Raw List can tell a list saved before a
     * restore of an older backup (see raw.php). Quoted values, such as a keyword, are left out first, so a keyword that
     * names a column isn't taken for one, domain_offers counts only as a table (after FROM or JOIN), so a custom field
     * named domain_offers, which the SQL names as a column, isn't taken for it, and the decision columns count only on
     * the domains table (d.), never a custom field of the same name.
     */
    public static function sqlUsesInvesting($sql)
    {
        $sql = preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/s", "''", (string) $sql) ?? (string) $sql;
        $parts = array();
        if (preg_match('/\bd\.(for_sale|asking_price|min_offer|sale_currency_id)\b|\bdomain_listings\b/', $sql) === 1) {
            $parts[] = self::FOR_SALE;
        }
        if (preg_match('/\b(FROM|JOIN)\s+`?domain_offers\b/i', $sql) === 1) $parts[] = self::OFFERS;
        if (preg_match('/\bd\.renewal_decision(_expiry|_date)?\b/', $sql) === 1) $parts[] = self::DECISION;
        return $parts;
    }

    /*
     * A row's listings (attachListings()'s listing_names) as the Domains export writes them: "Marketplace: URL" ("Marketplace"
     * alone when there's no URL), separated by " | ", which a marketplace's name can't hold (see nameError()). The names
     * are decoded, since they're stored HTML-escaped, and the URLs are plain text.
     */
    public static function exportListings(array $listings)
    {
        $cells = array();
        foreach ($listings as $listing) {
            $name = htmlspecialchars_decode((string) $listing['name'], ENT_QUOTES);
            $cells[] = (string) $listing['url'] === '' ? $name : $name . ': ' . $listing['url'];
        }
        return implode(' | ', $cells);
    }

    /*
     * A domain's listings ($listings maps marketplace id => Listing URL) as the Change History records them: one
     * "Marketplace: URL" line each ("Marketplace" alone when there's no URL), sorted, with $names mapping marketplace id
     * => name (a marketplace that's gone shows as its id). The URL is HTML-escaped, as the names are stored, so the whole
     * value is escaped once, as the Change History stores text. '' for none.
     */
    public static function listingsHistoryValue(array $listings, array $names)
    {
        $lines = array();
        foreach ($listings as $marketplace_id => $url) {
            $name = $names[(int) $marketplace_id] ?? '#' . (int) $marketplace_id;
            $lines[] = (string) $url === '' ? (string) $name : $name . ': ' . htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8');
        }
        sort($lines, SORT_STRING);
        return implode("\n", $lines);
    }

    /*
     * ===== The For Sale section (Add Domain and Edit Domain) =====
     */

    // The section's last field: only a post that has it changes the for-sale details (a form drawn without the
    // section, before the 5.01.0 update or cut short by PHP, leaves them as they are)
    const MARKER = 'new_for_sale_shown';

    // Every currency, by name, for the section's Currency menu, as rows with id, currency, and name
    public static function currencies(\PDO $pdo)
    {
        return $pdo->query("
            SELECT id, currency, `name`
            FROM currencies
            ORDER BY `name`")->fetchAll();
    }

    // The id of a currency code (such as the user's default currency), or 0 when there's none
    public static function currencyId(\PDO $pdo, $code)
    {
        $stmt = $pdo->prepare("
            SELECT id
            FROM currencies
            WHERE currency = :currency");
        $stmt->bindValue('currency', (string) $code, \PDO::PARAM_STR);
        $stmt->execute();
        $id = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $id;
    }

    /*
     * The section's values as posted: array('on' => 0 or 1, 'asking' and 'min' as typed, 'currency_id', 'listings' =>
     * marketplace id => Listing URL as typed). Only meaningful when the post has MARKER.
     */
    public static function postedState(array $post)
    {
        $text = function ($value) {
            return is_scalar($value) ? trim((string) $value) : '';
        };
        return array('on' => (int) ($post['new_for_sale'] ?? 0) === 1 ? 1 : 0, 'asking' => $text($post['new_asking_price'] ?? ''),
            'min' => $text($post['new_min_offer'] ?? ''), 'currency_id' => (int) ($post['new_sale_currency_id'] ?? 0),
            'listings' => self::postedListings($post['new_listed'] ?? null, $post['new_listing_url'] ?? null));
    }

    /*
     * The section's values checked, with each mistake marked under its field ($form->addFieldError()): the prices
     * parsed, the minimum offer no more than the asking price, a currency from the list whenever a price is set, the
     * ticked marketplaces among $marketplaces (id => name), and each Listing URL valid. Returns the values to save,
     * array(asking, min, currency_id, listings), or null when anything is wrong.
     */
    public static function checkedState(Form $form, array $state, array $marketplaces, array $currency_ids)
    {
        $ok = true;
        list($asking_error, $asking) = self::parsePrice($state['asking']);
        list($min_error, $min) = self::parsePrice($state['min']);
        if ($asking_error !== '') {
            $form->addFieldError('new_asking_price', $asking_error);
            $ok = false;
        }
        if ($min_error !== '') {
            $form->addFieldError('new_min_offer', $min_error);
            $ok = false;
        }
        if ($asking_error === '' && $min_error === '') {
            $order_error = self::priceOrderError($asking, $min);
            if ($order_error !== '') {
                $form->addFieldError('new_min_offer', $order_error);
                $ok = false;
            }
        }
        $currency_id = self::savedCurrencyId($asking, $min, $state['currency_id']);
        $priced = !self::isZero($asking) || !self::isZero($min);
        if ($priced && !in_array($currency_id, array_map('intval', $currency_ids), true)) {
            $form->addFieldError('new_sale_currency_id', _('Choose the Currency'));
            $ok = false;
        }
        $listings = array();
        foreach ($state['listings'] as $marketplace_id => $url) {
            if (!isset($marketplaces[$marketplace_id])) {
                $form->addFieldError('new_listed', self::marketplaceGoneMessage());
                $ok = false;
                continue;
            }
            $url_error = self::urlError($url, self::MAX_LISTING_URL);
            if ($url_error !== '') {
                $form->addFieldError('new_listing_url_' . (int) $marketplace_id, $url_error);
                $ok = false;
                continue;
            }
            $listings[(int) $marketplace_id] = (string) $url;
        }
        return $ok ? array($asking, $min, $currency_id, $listings) : null;
    }

    /*
     * The section's fields for the page's own form: the For Sale switch, Asking Price, Minimum Offer, Currency, and a
     * tick box per marketplace with its optional Listing URL. $state is postedState()'s shape, $marketplaces id => name
     * (stored HTML-escaped), $currencies currencies()'s rows, $drawn the fingerprint of the listings the form is drawn
     * with (Edit Domain, '' on Add Domain), and $generation the restore generation it's drawn under. While the switch is
     * off, the fields are greyed with a note (js/for-sale-section.js keeps that in step), and Save still saves them.
     */
    public static function editFields(Form $form, array $state, array $marketplaces, array $currencies, $drawn, $generation, $closed = false)
    {
        $html = '<div class="domainmod-span-all" data-domainmod-for-sale-section>';
        $html .= $form->showSwitch(_('This domain is for sale'), $closed
            ? htmlspecialchars(_("A domain that's Sold or Expired is saved as not for sale."), ENT_QUOTES, 'UTF-8') : '',
            'new_for_sale', $state['on'] ? '1' : '0', '<div class="mb-3" data-domainmod-for-sale-toggle>', '</div>');
        $html .= '<p class="text-body-secondary" data-domainmod-for-sale-note' . ($state['on'] ? ' hidden' : '') . '>'
            . htmlspecialchars(_('Not for sale. The prices and listings are kept.'), ENT_QUOTES, 'UTF-8') . '</p>';
        $html .= '<div data-domainmod-for-sale-fields' . ($state['on'] ? '' : ' class="domainmod-for-sale-off"') . '>';
        $html .= $form->showInputText('new_asking_price', _('Asking Price'),
            htmlspecialchars(_('Optional. Leave it blank for "Make an offer".'), ENT_QUOTES, 'UTF-8'),
            $state['asking'], '14', '', '', '', '', '', 'ltr');
        $html .= $form->showInputText('new_min_offer', _('Minimum Offer'),
            htmlspecialchars(_('Optional. The lowest offer you would consider.'), ENT_QUOTES, 'UTF-8'),
            $state['min'], '14', '', '', '', '', '', 'ltr');
        $html .= $form->showDropdownTop('new_sale_currency_id', _('Currency'), '', '', '');
        if (!in_array((int) $state['currency_id'], array_map('intval', array_column($currencies, 'id')), true)) {
            $html .= $form->showDropdownOption('', _('Choose the Currency'), '');
        }
        foreach ($currencies as $row) {
            $html .= $form->showDropdownOption($row->id, $row->name . ' (' . $row->currency . ')', (int) $state['currency_id']);
        }
        $html .= $form->showDropdownBottom('', 'new_sale_currency_id');

        $html .= '<div class="mb-3"><strong>' . htmlspecialchars(_('Listed On'), ENT_QUOTES, 'UTF-8') . '</strong><BR>';
        if (!$marketplaces) {
            $html .= '<span class="text-body-secondary">' . htmlspecialchars(_('No marketplaces yet. Add them under Assets -> Marketplaces.'), ENT_QUOTES, 'UTF-8') . '</span>';
        }
        if ($marketplaces) {
            $html .= '<div class="form-text">' . htmlspecialchars(_("A Listing URL is shown as a public link in the page and CSV downloaded from Domains for Sale, unless that page says it's left out."), ENT_QUOTES, 'UTF-8') . '</div>';
        }
        $html .= $form->errorFeedback('new_listed', 'new_listed');
        foreach ($marketplaces as $marketplace_id => $name) {
            $marketplace_id = (int) $marketplace_id;
            $listed = array_key_exists($marketplace_id, $state['listings']);
            $box = 'new_listed_' . $marketplace_id;
            $url_field = 'new_listing_url_' . $marketplace_id;
            $html .= '<div class="form-check mt-2">'
                . '<input class="form-check-input" type="checkbox" name="new_listed[' . $marketplace_id . ']" id="' . $box . '" value="1"' . ($listed ? ' checked' : '') . '>'
                . '<label class="form-check-label" for="' . $box . '"><bdi>' . $name . '</bdi></label></div>';
            $html .= '<input type="text" class="form-control form-control-sm mt-1' . $form->errorClass($url_field) . '" dir="ltr"'
                . ' name="new_listing_url[' . $marketplace_id . ']" id="' . $url_field . '" maxlength="' . self::MAX_LISTING_URL . '"'
                . ' value="' . htmlspecialchars((string) ($state['listings'][$marketplace_id] ?? ''), ENT_QUOTES, 'UTF-8') . '"'
                . ' placeholder="' . htmlspecialchars(_('Listing URL (optional)'), ENT_QUOTES, 'UTF-8') . '"'
                . ' aria-label="' . htmlspecialchars(sprintf(_('Listing URL on %s (optional)'), html_entity_decode($name, ENT_QUOTES, 'UTF-8')), ENT_QUOTES, 'UTF-8') . '"'
                . $form->errorAttributes($url_field, $url_field) . '>'
                . $form->errorFeedback($url_field, $url_field);
        }
        $html .= '</div></div>';
        $html .= $form->showInputHidden('new_listings_drawn', (string) $drawn);
        $html .= $form->showInputHidden('new_for_sale_generation', (string) $generation);
        $html .= $form->showInputHidden(self::MARKER, '1');
        return $html . '</div>';
    }

    /*
     * The section as text, for read-only users, who can't change it: whether the domain is for sale, its prices in their
     * currency, and its listings (linked when they have a Listing URL). $state, $marketplaces, and $currencies are
     * editFields()'s.
     */
    public static function viewText(array $state, array $marketplaces, array $currencies)
    {
        $code = '';
        foreach ($currencies as $row) {
            if ((int) $row->id === (int) $state['currency_id']) $code = (string) $row->currency;
        }
        $price = function ($amount) use ($code) {
            if ((string) $amount === '' || self::isZero($amount)) return '';
            return htmlspecialchars(trim((string) $amount . ' ' . $code), ENT_QUOTES, 'UTF-8');
        };
        $listed = array();
        foreach ($state['listings'] as $marketplace_id => $url) {
            if (isset($marketplaces[(int) $marketplace_id])) $listed[] = self::listingLink($marketplaces[(int) $marketplace_id], $url);
        }
        $none = '<span class="text-body-secondary">' . htmlspecialchars(_('None'), ENT_QUOTES, 'UTF-8') . '</span>';
        $line = function ($label, $value) use ($none) {
            return '<p class="mb-2"><strong>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ':</strong> ' . ($value !== '' ? $value : $none) . '</p>';
        };
        return '<div class="domainmod-span-all">'
            . $line(_('For Sale'), htmlspecialchars($state['on'] ? _('Yes') : _('No'), ENT_QUOTES, 'UTF-8'))
            . $line(_('Asking Price'), $price($state['asking']) !== '' ? $price($state['asking']) : htmlspecialchars(_('Make an offer'), ENT_QUOTES, 'UTF-8'))
            . $line(_('Minimum Offer'), $price($state['min']))
            . $line(_('Listed On'), implode(', ', $listed)) . '</div>';
    }

    /*
     * Whether a post's restore generation ($posted, drawn with the form) still holds: it must match the current one, and
     * a form drawn when the temp folder wasn't writable (no generation) passes only while it still isn't
     */
    public static function generationHolds($posted)
    {
        $posted = is_string($posted) ? $posted : '';
        if ($posted === '') return RestoreGeneration::current() === null;
        return RestoreGeneration::matches($posted);
    }

    // The tables deleteForDomains() deletes from
    const DELETE_TABLES = array('domain_listings', 'domain_offers', 'domain_transactions');

    // The DELETE_TABLES that exist with their domain_id (tableExists()), read once for a delete, so its refusal and its
    // deletes always agree on which tables are there
    protected static function deleteTablesThere(\PDO $pdo)
    {
        return array_values(array_filter(self::DELETE_TABLES, function ($table) use ($pdo) {
            return self::tableExists($pdo, $table, 'domain_id');
        }));
    }

    /*
     * Why domains can't be deleted now, or '' when they can: one of the DELETE_NEEDS_INNODB tables exists with its
     * domain_id (tableExists()) but isn't InnoDB, so its delete wouldn't roll back with the domain's. An extra unique index
     * doesn't stop a delete. The engine is read each time, never from the request's cache. Asked before a delete's
     * transaction starts (both delete paths), so it forgets which tables it found there, and the delete's own reads
     * inside the transaction (the Change History snapshot's and deleteForDomains()'s, which checks the engines again) see
     * the tables as they are then.
     */
    public static function deleteRefusal(\PDO $pdo)
    {
        $there = self::deleteTablesThere($pdo);
        unset(self::$tables[spl_object_id($pdo)]);
        return self::engineRefusal($pdo, $there);
    }

    // deleteRefusal() for the tables in $there that exist
    protected static function engineRefusal(\PDO $pdo, array $there)
    {
        foreach (self::DELETE_NEEDS_INNODB as $table) {
            if (!in_array($table, $there, true)) continue;
            if (DomainHealth::tableEngine($pdo, $table) !== 'innodb') return self::deleteRefusedMessage($table);
        }
        return '';
    }

    // The message for domains that can't be deleted because $table isn't InnoDB (see deleteRefusal())
    public static function deleteRefusedMessage($table)
    {
        switch ($table) {
            case 'domain_offers':
                return _("The offers log table needs repair, so domains can't be deleted until it's restored or repaired.");
            case 'domain_transactions':
                return _("The Profit and Loss table needs repair, so domains can't be deleted until it's restored or repaired.");
        }
        throw new \InvalidArgumentException('Unknown domain investing table');
    }

    /*
     * Deletes the domains' listings, offers, and ledger rows (Profit and Loss), inside the
     * caller's transaction, after it has locked the domains. Called beside the delete of their custom field data on both
     * delete paths (the edit page's and the Bulk Updater's). Each table is checked on its own, by whether it exists with
     * its domain_id (tableExists()), not by its part's availability, so a part turned off by an unrelated misshapen column never
     * leaves a domain's rows behind to show up again once it's repaired. Before anything is deleted, it throws
     * DomainDeleteRefused when a DELETE_NEEDS_INNODB table isn't InnoDB (as deleteRefusal() says), and the caller rolls
     * back. Returns how many rows it deleted, by table.
     */
    public static function deleteForDomains(\PDO $pdo, $domain_ids)
    {
        $domain_ids = array_values(array_unique(array_map('intval', (array) $domain_ids)));
        $deleted = array('domain_listings' => 0, 'domain_offers' => 0, 'domain_transactions' => 0);
        if (!$domain_ids) return $deleted;

        $there = self::deleteTablesThere($pdo);
        // Each table whose engine is checked is read first, inside the caller's transaction, so the table's metadata lock
        // is held until the transaction ends and its engine can't be changed between the check and the delete
        foreach (array_intersect(self::DELETE_NEEDS_INNODB, $there) as $table) {
            $pdo->query("SELECT 1 FROM `" . $table . "` WHERE domain_id = 0 LIMIT 1")->closeCursor();
        }
        $refusal = self::engineRefusal($pdo, $there);
        if ($refusal !== '') throw new DomainDeleteRefused($refusal);

        $deletes = array('domain_listings' => "DELETE FROM domain_listings WHERE domain_id IN (",
            'domain_offers' => "DELETE FROM domain_offers WHERE domain_id IN (",
            'domain_transactions' => "DELETE FROM domain_transactions WHERE domain_id IN (");
        foreach ($deletes as $table => $delete) {
            if (!in_array($table, $there, true)) continue;
            foreach (array_chunk($domain_ids, 1000) as $chunk) {
                $stmt = $pdo->prepare($delete . implode(', ', array_fill(0, count($chunk), '?')) . ")");
                $stmt->execute($chunk);
                $deleted[$table] += $stmt->rowCount();
            }
        }
        return $deleted;
    }

} //@formatter:on
