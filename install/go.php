<?php
/**
 * /install/go/index.php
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
?>
<?php
require_once __DIR__ . '/../_includes/start-session.inc.php';
require_once __DIR__ . '/../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

/*
 * The restore lock comes first, before anything reads the database: the installer creates temp/restore.lock where it
 * can (or reuses one the web server can use), and where it can't, the database lock stands in for it (see
 * _includes/restore-gate.inc.php). Then it holds the lock exclusively, waiting up to 30 seconds as the upgrade does,
 * until its last write, so it never installs into a database while a restore is replacing its tables, and two install
 * requests at once can't both pass the "already installed" check.
 */
// Only the installer's last step can start the installation, with its form's POST (see DomainMOD\Csrf), checked before
// waiting for the lock. Anything else, such as an old link, goes back to that step with nothing changed.
$csrf = new DomainMOD\Csrf();
$csrf->checkPost(WEB_ROOT . '/install/ready/');
// Only a session that has answered every installer step waits for the lock (the sign-in form's token passes the check
// above too), so a request from anywhere else can't hold the gate. The "already installed" check stays under the lock.
if (DomainMOD\System::installFirstMissingStep() !== '') {
    header('Location: ' . WEB_ROOT . '/install/ready/');
    exit;
}

$restore_lock = DomainMOD\RestoreLock::exclusive(30);
if ($restore_lock['state'] === 'error' && ($restore_lock['reason'] ?? '') === 'database') {
    domainmod_restore_refuse(domainmod_restore_db_unreachable_message('install'));
}
if ($restore_lock['state'] === 'error') domainmod_restore_refuse(domainmod_restore_lock_error_message());
if ($restore_lock['state'] !== 'held' || $restore_lock['flag']) {
    domainmod_restore_refuse(DomainMOD\RestoreLock::message($restore_lock['flag']));
}
// The file's mode, once the lock is held (the lock itself creates the file, where temp/ can be written)
DomainMOD\RestoreLock::prepareFile(true);

$deeb = DomainMOD\Database::getInstance();
$goal = new DomainMOD\Goal();
$log = new DomainMOD\Log('/install/go/index.php');
$system = new DomainMOD\System();
$time = new DomainMOD\Time();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->loginCheck();

$pdo = $deeb->cnxx;
$timestamp = $time->stamp();


// Assets
$temp_default_category = _('[no category]');
$temp_default_stakeholder = _('[no stakeholder]');
$temp_default_owner = _('[no owner]');
$temp_default_dns = _('[no dns]');
$temp_default_ip_address = _('[no ip address]');

// SSL Cert Types
$temp_default_ssl_type_one = _('Web Server SSL/TLS Certificate');
$temp_default_ssl_type_two = _('S/MIME and Authentication Certificate');
$temp_default_ssl_type_three = _('Object Code Signing Certificate');
$temp_default_ssl_type_four = _('Digital ID');

// Hosting Service Types
$temp_default_hosting_types = array(_('Shared'), _('Reseller'), _('VPS'), _('Dedicated'), _('Cloud'), _('DNS'), _('Email'),
    _('Other'));

// Task Scheduler
$temp_task_scheduler_one = _('Domain Queue Processing');
$temp_task_scheduler_two = _('Send Expiration Email');
$temp_task_scheduler_three = _('Update Conversion Rates');
$temp_task_scheduler_four = _('System Cleanup');
$temp_task_scheduler_five = _('Check For New Version');
$temp_task_scheduler_six = _('Data Warehouse Build');
$temp_task_scheduler_seven = _('SSL Queue Processing');
$temp_task_scheduler_eight = _('Check Watch List');
$temp_task_scheduler_ten = _('Refresh Domains');
$temp_task_scheduler_eleven = _('Refresh SSL Certificates');
$temp_task_scheduler_twelve = _('Find Missing SSL Certificates');
$temp_task_scheduler_thirteen = _('Check Redirects');
$temp_task_scheduler_fourteen = _('Send Notifications');
$temp_task_scheduler_fifteen = _('Publish the For Sale Page');

// System Settings
$installation_language = DEFAULT_LANGUAGE ?? '';
$installation_timezone = $_SESSION['s_installation_timezone'] ?? '';
$installation_currency = $_SESSION['s_installation_currency'] ?? '';
// The currency and time zone saved by an older installer (before these files were replaced) can be the old ringgit
// code or a legacy time zone name, which this version no longer seeds, so each is mapped to its current name.
if ($installation_currency === 'RM') $installation_currency = 'MYR';
if (is_string($installation_timezone) && isset(DomainMOD\Time::LEGACY_ZONES[$installation_timezone])) {
    $installation_timezone = DomainMOD\Time::LEGACY_ZONES[$installation_timezone];
}
// The language goes into the settings table's definition as text, so only one of the installer's languages is used, and
// anything else (such as a session from an older installer, or the server's own language) is English (US)
require_once DIR_INC . '/install-languages.inc.php';
if (!in_array($installation_language, array_keys($installer_language_names), true)) $installation_language = 'en_US.UTF-8';

$system->installCheck();

// Every step's answer must be here (the Ready to Install step checks too), so nothing installs with one missing
if ($system->installFirstMissingStep() !== '') {
    header('Location: ' . WEB_ROOT . '/install/ready/');
    exit;
}

try {

    $pdo->beginTransaction();

    $_SESSION['s_installation_mode'] = 1;

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `creation_types` (
            `id` TINYINT(2) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        INSERT INTO creation_types
        (`name`, insert_time)
         VALUES
        ('Installation', '" . $timestamp . "'),
        ('Manual', '" . $timestamp . "'),
        ('Bulk Updater', '" . $timestamp . "'),
        ('Manual or Bulk Updater', '" . $timestamp . "'),
        ('Queue', '" . $timestamp . "'),
        ('CSV Importer', '" . $timestamp . "'),
        ('Queue (Edited Manually)', '" . $timestamp . "')");

    $creation_type_id_installation = $system->getCreationTypeId('Installation');
    $creation_type_id_manual = $system->getCreationTypeId('Manual');

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `users` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `first_name` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `last_name` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `username` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `email_address` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `password` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `new_password` TINYINT(1) NOT NULL DEFAULT '1',
            `admin` TINYINT(1) NOT NULL DEFAULT '0',
            `read_only` TINYINT(1) NOT NULL DEFAULT '1',
            `active` TINYINT(1) NOT NULL DEFAULT '1',
            `number_of_logins` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `last_login` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `two_factor_secret` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `two_factor_last_step` BIGINT(20) UNSIGNED NOT NULL DEFAULT '0',
            `two_factor_failures` SMALLINT(5) UNSIGNED NOT NULL DEFAULT '0',
            `two_factor_locked_until` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `two_factor_stamp` CHAR(32) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `two_factor_codes_confirmed` TINYINT(1) NOT NULL DEFAULT '0',
            `two_factor_enabled_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `password_sign_in` TINYINT(1) NOT NULL DEFAULT '1',
            `sso_allowed` TINYINT(1) NOT NULL DEFAULT '1',
            `password_proven` TINYINT(1) NOT NULL DEFAULT '0',
            `sso_ever_linked` TINYINT(1) NOT NULL DEFAULT '0',
            `ever_signed_in` TINYINT(1) NOT NULL DEFAULT '0',
            `sso_link_code_hash` CHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `sso_link_code_until` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `identity_key` CHAR(32) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $stmt = $pdo->prepare("
        INSERT INTO `users`
        (`first_name`, `last_name`, `username`, `email_address`, `password`, `new_password`, `admin`, `read_only`,
         `two_factor_stamp`, `creation_type_id`, `password_sign_in`, `ever_signed_in`, `password_proven`, `identity_key`,
         `insert_time`)
        VALUES
        (:new_first_name, :new_last_name, :new_username, :new_admin_email, :admin_password,
         '0', '1', '0', :two_factor_stamp, :creation_type_id_installation, '1', '0', '0', :identity_key, :timestamp)");
    // Single sign-on's columns written explicitly: this administrator's first password sign-in sets ever_signed_in and
    // password_proven, so from then on they're the break-glass administrator LastAdministrator::keepsOne() counts
    $stmt->bindValue('identity_key', DomainMOD\Sso::newIdentityKey(), PDO::PARAM_STR);
    // The administrator account from the Administrator Account step, with the password already hashed there, so
    // there's no default password and no forced change at first sign-in (new_password is 0)
    $stmt->bindValue('new_first_name', $_SESSION['s_installation_admin_first_name'], PDO::PARAM_STR);
    $stmt->bindValue('new_last_name', $_SESSION['s_installation_admin_last_name'], PDO::PARAM_STR);
    $stmt->bindValue('new_username', $_SESSION['s_installation_admin_username'], PDO::PARAM_STR);
    $stmt->bindValue('new_admin_email', $_SESSION['s_installation_admin_email'], PDO::PARAM_STR);
    $stmt->bindValue('admin_password', $_SESSION['s_installation_admin_hash'], PDO::PARAM_STR);
    // A random two-factor stamp from the start, like every user after the 4.27.0 upgrade
    $stmt->bindValue('two_factor_stamp', bin2hex(random_bytes(16)), PDO::PARAM_STR);
    $stmt->bindValue('creation_type_id_installation', $creation_type_id_installation, PDO::PARAM_INT);
    $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
    $stmt->execute();
    // The new administrator's id, for their settings below (the username is now whatever they chose)
    $temp_user_id = $pdo->lastInsertId('id');

    // Two-factor sign-in's recovery codes (stored as SHA-256 hashes) and remembered devices (token hashes)
    $pdo->query("
        CREATE TABLE IF NOT EXISTS `user_recovery_codes` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT(10) UNSIGNED NOT NULL,
            `code_hash` CHAR(64) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `used_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `user_code` (`user_id`, `code_hash`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `user_remembered_devices` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT(10) UNSIGNED NOT NULL,
            `token_hash` CHAR(64) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `expires` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `stamp` CHAR(32) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `token_hash` (`token_hash`),
            KEY `user_expires` (`user_id`, `expires`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `user_settings` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT(10) UNSIGNED NOT NULL,
            `default_language` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '" . $installation_language . "',
            `default_currency` VARCHAR(3) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `default_timezone` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '" . $installation_timezone . "',
            `default_category_domains` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_category_ssl` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_dns` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_host` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ip_address_domains` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ip_address_ssl` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_owner_domains` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_owner_ssl` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_registrar` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_registrar_account` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ssl_provider_account` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ssl_type` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ssl_provider` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_category_hosting` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ip_address_hosting` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_owner_hosting` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_hosting_provider_account` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_hosting_type` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `expiration_emails` TINYINT(1) NOT NULL DEFAULT '0',
            `expiration_email_day` DATE NOT NULL DEFAULT '1970-01-01',
            `number_of_domains` INT(5) NOT NULL DEFAULT '50',
            `number_of_ssl_certs` INT(5) NOT NULL DEFAULT '50',
            `number_of_hosting_services` INT(5) NOT NULL DEFAULT '50',
            `display_domain_owner` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_registrar` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_account` TINYINT(1) NOT NULL DEFAULT '1',
            `display_domain_expiry_date` TINYINT(1) NOT NULL DEFAULT '1',
            `display_domain_category` TINYINT(1) NOT NULL DEFAULT '1',
            `display_domain_dns` TINYINT(1) NOT NULL DEFAULT '1',
            `display_domain_host` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_ip` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_tld` TINYINT(1) NOT NULL DEFAULT '1',
            `display_domain_fee` TINYINT(1) NOT NULL DEFAULT '1',
            `display_domain_lock` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_live_dns` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_health` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_for_sale` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_asking_price` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_min_offer` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_listed_on` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_offers` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_highest_offer` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_latest_offer` TINYINT(1) NOT NULL DEFAULT '0',
            `display_domain_renewal_decision` TINYINT(1) NOT NULL DEFAULT '0',
            `display_ssl_owner` TINYINT(1) NOT NULL DEFAULT '1',
            `display_ssl_provider` TINYINT(1) NOT NULL DEFAULT '0',
            `display_ssl_account` TINYINT(1) NOT NULL DEFAULT '1',
            `display_ssl_domain` TINYINT(1) NOT NULL DEFAULT '1',
            `display_ssl_type` TINYINT(1) NOT NULL DEFAULT '1',
            `display_ssl_expiry_date` TINYINT(1) NOT NULL DEFAULT '1',
            `display_ssl_order_expiry_date` TINYINT(1) NOT NULL DEFAULT '0',
            `display_ssl_ip` TINYINT(1) NOT NULL DEFAULT '0',
            `display_ssl_category` TINYINT(1) NOT NULL DEFAULT '0',
            `display_ssl_fee` TINYINT(1) NOT NULL DEFAULT '1',
            `display_hosting_owner` TINYINT(1) NOT NULL DEFAULT '1',
            `display_hosting_provider` TINYINT(1) NOT NULL DEFAULT '0',
            `display_hosting_account` TINYINT(1) NOT NULL DEFAULT '1',
            `display_hosting_type` TINYINT(1) NOT NULL DEFAULT '1',
            `display_hosting_expiry_date` TINYINT(1) NOT NULL DEFAULT '1',
            `display_hosting_ip` TINYINT(1) NOT NULL DEFAULT '0',
            `display_hosting_category` TINYINT(1) NOT NULL DEFAULT '0',
            `display_hosting_fee` TINYINT(1) NOT NULL DEFAULT '1',
            `display_inactive_assets` TINYINT(1) NOT NULL DEFAULT '1',
            `display_dw_intro_page` TINYINT(1) NOT NULL DEFAULT '1',
            `display_getting_started` TINYINT(1) NOT NULL DEFAULT '1',
            `dark_mode` TINYINT(1) NOT NULL DEFAULT '2',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

   $stmt = $pdo->prepare("
        INSERT INTO user_settings
        (user_id, default_currency, expiration_emails, dark_mode, insert_time)
        VALUES
        (:temp_user_id, :installation_currency, '1', '2', :timestamp)");
    $stmt->bindValue('temp_user_id', $temp_user_id, PDO::PARAM_INT);
    $stmt->bindValue('installation_currency', $installation_currency, PDO::PARAM_STR);
    $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
    $stmt->execute();

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `categories` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(150) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `stakeholder` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

   $stmt = $pdo->prepare("
        INSERT INTO `categories`
        (`name`, `stakeholder`, `creation_type_id`, `insert_time`)
        VALUES
        (:temp_default_category, :temp_default_stakeholder, :creation_type_id_installation, :timestamp)");
    $stmt->bindValue('temp_default_category', $temp_default_category, PDO::PARAM_STR);
    $stmt->bindValue('temp_default_stakeholder', $temp_default_stakeholder, PDO::PARAM_STR);
    $stmt->bindValue('creation_type_id_installation', $creation_type_id_installation, PDO::PARAM_INT);
    $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
    $stmt->execute();

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `hosting` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `url` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `owners` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `name` (`name`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

   $stmt = $pdo->prepare("
        INSERT INTO `owners`
        (`name`, `creation_type_id`, `insert_time`)
        VALUES
        (:temp_default_owner, :creation_type_id_installation, :timestamp)");
    $stmt->bindValue('temp_default_owner', $temp_default_owner, PDO::PARAM_STR);
    $stmt->bindValue('creation_type_id_installation', $creation_type_id_installation, PDO::PARAM_INT);
    $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
    $stmt->execute();

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `languages` (
            `id` INT(5) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `language` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        INSERT INTO `languages`
        (`name`, language, insert_time)
         VALUES
        ('English (CA)', 'en_CA.UTF-8', '" . $timestamp . "'),
        ('English (US)', 'en_US.UTF-8', '" . $timestamp . "'),
        ('Arabic', 'ar_SA.UTF-8', '" . $timestamp . "'),
        ('Bengali', 'bn_BD.UTF-8', '" . $timestamp . "'),
        ('Chinese (Simplified)', 'zh_CN.UTF-8', '" . $timestamp . "'),
        ('Chinese (Traditional)', 'zh_TW.UTF-8', '" . $timestamp . "'),
        ('Dutch', 'nl_NL.UTF-8', '" . $timestamp . "'),
        ('French', 'fr_FR.UTF-8', '" . $timestamp . "'),
        ('German', 'de_DE.UTF-8', '" . $timestamp . "'),
        ('Hindi', 'hi_IN.UTF-8', '" . $timestamp . "'),
        ('Indonesian', 'id_ID.UTF-8', '" . $timestamp . "'),
        ('Italian', 'it_IT.UTF-8', '" . $timestamp . "'),
        ('Japanese', 'ja_JP.UTF-8', '" . $timestamp . "'),
        ('Korean', 'ko_KR.UTF-8', '" . $timestamp . "'),
        ('Marathi', 'mr_IN.UTF-8', '" . $timestamp . "'),
        ('Persian', 'fa_IR.UTF-8', '" . $timestamp . "'),
        ('Polish', 'pl_PL.UTF-8', '" . $timestamp . "'),
        ('Portuguese', 'pt_PT.UTF-8', '" . $timestamp . "'),
        ('Portuguese (BR)', 'pt_BR.UTF-8', '" . $timestamp . "'),
        ('Russian', 'ru_RU.UTF-8', '" . $timestamp . "'),
        ('Spanish', 'es_ES.UTF-8', '" . $timestamp . "'),
        ('Tamil', 'ta_IN.UTF-8', '" . $timestamp . "'),
        ('Telugu', 'te_IN.UTF-8', '" . $timestamp . "'),
        ('Turkish', 'tr_TR.UTF-8', '" . $timestamp . "'),
        ('Urdu', 'ur_PK.UTF-8', '" . $timestamp . "'),
        ('Vietnamese', 'vi_VN.UTF-8', '" . $timestamp . "')");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `currencies` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `currency` VARCHAR(3) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `name` VARCHAR(75) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `symbol` VARCHAR(4) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `symbol_order` TINYINT(1) NOT NULL DEFAULT '0',
            `symbol_space` TINYINT(1) NOT NULL DEFAULT '0',
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        INSERT INTO currencies
        (`name`, currency, symbol, insert_time)
        VALUES
        ('Albania Lek', 'ALL', 'Lek', '" . $timestamp . "'),
        ('Afghanistan Afghani', 'AFN', '؋', '" . $timestamp . "'),
        ('Argentina Peso', 'ARS', '$', '" . $timestamp . "'),
        ('Aruba Guilder', 'AWG', 'ƒ', '" . $timestamp . "'),
        ('Australia Dollar', 'AUD', '$', '" . $timestamp . "'),
        ('Azerbaijan New Manat', 'AZN', '" . 'ман' . "', '" . $timestamp . "'),
        ('Bahamas Dollar', 'BSD', '$', '" . $timestamp . "'),
        ('Barbados Dollar', 'BBD', '$', '" . $timestamp . "'),
        ('Belarus Ruble', 'BYR', 'p.', '" . $timestamp . "'),
        ('Belize Dollar', 'BZD', 'BZ$', '" . $timestamp . "'),
        ('Bermuda Dollar', 'BMD', '$', '" . $timestamp . "'),
        ('Bolivia Boliviano', 'BOB', '\$b', '" . $timestamp . "'),
        ('Bosnia and Herzegovina Convertible Marka', 'BAM', 'KM', '" . $timestamp . "'),
        ('Botswana Pula', 'BWP', 'P', '" . $timestamp . "'),
        ('Bulgaria Lev', 'BGN', 'лв', '" . $timestamp . "'),
        ('Brazil Real', 'BRL', 'R$', '" . $timestamp . "'),
        ('Brunei Darussalam Dollar', 'BND', '$', '" . $timestamp . "'),
        ('Cambodia Riel', 'KHR', '៛', '" . $timestamp . "'),
        ('Canada Dollar', 'CAD', '$', '" . $timestamp . "'),
        ('Cayman Islands Dollar', 'KYD', '$', '" . $timestamp . "'),
        ('Chile Peso', 'CLP', '$', '" . $timestamp . "'),
        ('China Yuan Renminbi', 'CNY', '¥', '" . $timestamp . "'),
        ('Colombia Peso', 'COP', '$', '" . $timestamp . "'),
        ('Costa Rica Colon', 'CRC', '₡', '" . $timestamp . "'),
        ('Croatia Kuna', 'HRK', 'kn', '" . $timestamp . "'),
        ('Cuba Peso', 'CUP', '₱', '" . $timestamp . "'),
        ('Czech Republic Koruna', 'CZK', 'Kč', '" . $timestamp . "'),
        ('Denmark Krone', 'DKK', 'kr', '" . $timestamp . "'),
        ('Dominican Republic Peso', 'DOP', 'RD$', '" . $timestamp . "'),
        ('East Caribbean Dollar', 'XCD', '$', '" . $timestamp . "'),
        ('Egypt Pound', 'EGP', '£', '" . $timestamp . "'),
        ('El Salvador Colon', 'SVC', '$', '" . $timestamp . "'),
        ('Estonia Kroon', 'EEK', 'kr', '" . $timestamp . "'),
        ('Euro Member Countries', 'EUR', '€', '" . $timestamp . "'),
        ('Falkland Islands (Malvinas) Pound', 'FKP', '£', '" . $timestamp . "'),
        ('Fiji Dollar', 'FJD', '$', '" . $timestamp . "'),
        ('Ghana Cedis', 'GHC', '¢', '" . $timestamp . "'),
        ('Gibraltar Pound', 'GIP', '£', '" . $timestamp . "'),
        ('Guatemala Quetzal', 'GTQ', 'Q', '" . $timestamp . "'),
        ('Guernsey Pound', 'GGP', '£', '" . $timestamp . "'),
        ('Guyana Dollar', 'GYD', '$', '" . $timestamp . "'),
        ('Honduras Lempira', 'HNL', 'L', '" . $timestamp . "'),
        ('Hong Kong Dollar', 'HKD', '$', '" . $timestamp . "'),
        ('Hungary Forint', 'HUF', 'Ft', '" . $timestamp . "'),
        ('Iceland Krona', 'ISK', 'kr', '" . $timestamp . "'),
        ('India Rupee', 'INR', 'Rs', '" . $timestamp . "'),
        ('Indonesia Rupiah', 'IDR', 'Rp', '" . $timestamp . "'),
        ('Iran Rial', 'IRR', '﷼', '" . $timestamp . "'),
        ('Isle of Man Pound', 'IMP', '£', '" . $timestamp . "'),
        ('Israel Shekel', 'ILS', '₪', '" . $timestamp . "'),
        ('Jamaica Dollar', 'JMD', 'J$', '" . $timestamp . "'),
        ('Japan Yen', 'JPY', '¥', '" . $timestamp . "'),
        ('Jersey Pound', 'JEP', '£', '" . $timestamp . "'),
        ('Kazakhstan Tenge', 'KZT', 'лв', '" . $timestamp . "'),
        ('Korea (North) Won', 'KPW', '₩', '" . $timestamp . "'),
        ('Korea (South) Won', 'KRW', '₩', '" . $timestamp . "'),
        ('Kyrgyzstan Som', 'KGS', 'лв', '" . $timestamp . "'),
        ('Laos Kip', 'LAK', '₭', '" . $timestamp . "'),
        ('Latvia Lat', 'LVL', 'Ls', '" . $timestamp . "'),
        ('Lebanon Pound', 'LBP', '£', '" . $timestamp . "'),
        ('Liberia Dollar', 'LRD', '$', '" . $timestamp . "'),
        ('Lithuania Litas', 'LTL', 'Lt', '" . $timestamp . "'),
        ('Macedonia Denar', 'MKD', 'ден', '" . $timestamp . "'),
        ('Mauritius Rupee', 'MUR', '₨', '" . $timestamp . "'),
        ('Mexico Peso', 'MXN', '$', '" . $timestamp . "'),
        ('Mongolia Tughrik', 'MNT', '₮', '" . $timestamp . "'),
        ('Mozambique Metical', 'MZN', 'MT', '" . $timestamp . "'),
        ('Namibia Dollar', 'NAD', '$', '" . $timestamp . "'),
        ('Nepal Rupee', 'NPR', '₨', '" . $timestamp . "'),
        ('Netherlands Antilles Guilder', 'ANG', 'ƒ', '" . $timestamp . "'),
        ('New Zealand Dollar', 'NZD', '$', '" . $timestamp . "'),
        ('Nicaragua Cordoba', 'NIO', 'C$', '" . $timestamp . "'),
        ('Nigeria Naira', 'NGN', '₦', '" . $timestamp . "'),
        ('Norway Krone', 'NOK', 'kr', '" . $timestamp . "'),
        ('Oman Rial', 'OMR', '﷼', '" . $timestamp . "'),
        ('Pakistan Rupee', 'PKR', '₨', '" . $timestamp . "'),
        ('Panama Balboa', 'PAB', 'B/.', '" . $timestamp . "'),
        ('Paraguay Guarani', 'PYG', 'Gs', '" . $timestamp . "'),
        ('Peru Nuevo Sol', 'PEN', 'S/.', '" . $timestamp . "'),
        ('Philippines Peso', 'PHP', '₱', '" . $timestamp . "'),
        ('Poland Zloty', 'PLN', 'zł', '" . $timestamp . "'),
        ('Qatar Riyal', 'QAR', '﷼', '" . $timestamp . "'),
        ('Romania New Leu', 'RON', 'lei', '" . $timestamp . "'),
        ('Russia Ruble', 'RUB', 'руб', '" . $timestamp . "'),
        ('Saint Helena Pound', 'SHP', '£', '" . $timestamp . "'),
        ('Saudi Arabia Riyal', 'SAR', '﷼', '" . $timestamp . "'),
        ('Serbia Dinar', 'RSD', 'Дин.', '" . $timestamp . "'),
        ('Seychelles Rupee', 'SCR', '₨', '" . $timestamp . "'),
        ('Singapore Dollar', 'SGD', '$', '" . $timestamp . "'),
        ('Solomon Islands Dollar', 'SBD', '$', '" . $timestamp . "'),
        ('Somalia Shilling', 'SOS', 'S', '" . $timestamp . "'),
        ('South Africa Rand', 'ZAR', 'R', '" . $timestamp . "'),
        ('Sri Lanka Rupee', 'LKR', '₨', '" . $timestamp . "'),
        ('Sweden Krona', 'SEK', 'kr', '" . $timestamp . "'),
        ('Switzerland Franc', 'CHF', 'CHF', '" . $timestamp . "'),
        ('Suriname Dollar', 'SRD', '$', '" . $timestamp . "'),
        ('Syria Pound', 'SYP', '£', '" . $timestamp . "'),
        ('Taiwan New Dollar', 'TWD', 'NT$', '" . $timestamp . "'),
        ('Thailand Baht', 'THB', '฿', '" . $timestamp . "'),
        ('Trinidad and Tobago Dollar', 'TTD', 'TT$', '" . $timestamp . "'),
        ('Turkey Lira', 'TRY', '₺', '" . $timestamp . "'),
        ('Tuvalu Dollar', 'TVD', '$', '" . $timestamp . "'),
        ('Ukraine Hryvna', 'UAH', '₴', '" . $timestamp . "'),
        ('United Kingdom Pound', 'GBP', '£', '" . $timestamp . "'),
        ('United States Dollar', 'USD', '$', '" . $timestamp . "'),
        ('Uruguay Peso', 'UYU', '\$U', '" . $timestamp . "'),
        ('Uzbekistan Som', 'UZS', 'лв', '" . $timestamp . "'),
        ('Venezuela Bolivar', 'VEF', 'Bs', '" . $timestamp . "'),
        ('Viet Nam Dong', 'VND', '₫', '" . $timestamp . "'),
        ('Yemen Rial', 'YER', '﷼', '" . $timestamp . "'),
        ('Zimbabwe Dollar', 'ZWD', 'Z$', '" . $timestamp . "'),
        ('Emirati Dirham', 'AED', 'د.إ', '" . $timestamp . "'),
        ('Malaysian Ringgit', 'MYR', 'RM', '" . $timestamp . "'),
        ('Kuwaiti Dinar', 'KWD', 'ك', '" . $timestamp . "'),
        ('Moroccan Dirham', 'MAD', 'م.', '" . $timestamp . "'),
        ('Iraqi Dinar', 'IQD', 'د.ع', '" . $timestamp . "'),
        ('Bangladeshi Taka', 'BDT', 'Tk', '" . $timestamp . "'),
        ('Bahraini Dinar', 'BHD', 'BD', '" . $timestamp . "'),
        ('Kenyan Shilling', 'KES', 'KSh', '" . $timestamp . "'),
        ('CFA Franc', 'XOF', 'CFA', '" . $timestamp . "'),
        ('Jordanian Dinar', 'JOD', 'JD', '" . $timestamp . "'),
        ('Tunisian Dinar', 'TND', 'د.ت', '" . $timestamp . "'),
        ('Ghanaian Cedi', 'GHS', 'GH¢', '" . $timestamp . "'),
        ('Central African CFA Franc BEAC', 'XAF', 'FCFA', '" . $timestamp . "'),
        ('Algerian Dinar', 'DZD', 'دج', '" . $timestamp . "'),
        ('CFP Franc', 'XPF', 'F', '" . $timestamp . "'),
        ('Ugandan Shilling', 'UGX', 'USh', '" . $timestamp . "'),
        ('Tanzanian Shilling', 'TZS', 'TZS', '" . $timestamp . "'),
        ('Ethiopian Birr', 'ETB', 'Br', '" . $timestamp . "'),
        ('Georgian Lari', 'GEL', 'GEL', '" . $timestamp . "'),
        ('Cuban Convertible Peso', 'CUC', 'CUC$', '" . $timestamp . "'),
        ('Burmese Kyat', 'MMK', 'K', '" . $timestamp . "'),
        ('Libyan Dinar', 'LYD', 'LD', '" . $timestamp . "'),
        ('Zambian Kwacha', 'ZMK', 'ZK', '" . $timestamp . "'),
        ('Zambian Kwacha', 'ZMW', 'ZK', '" . $timestamp . "'),
        ('Macau Pataca', 'MOP', 'MOP$', '" . $timestamp . "'),
        ('Armenian Dram', 'AMD', 'AMD', '" . $timestamp . "'),
        ('Angolan Kwanza', 'AOA', 'Kz', '" . $timestamp . "'),
        ('Papua New Guinean Kina', 'PGK', 'K', '" . $timestamp . "'),
        ('Malagasy Ariary', 'MGA', 'Ar', '" . $timestamp . "'),
        ('Ni-Vanuatu Vatu', 'VUV', 'VT', '" . $timestamp . "'),
        ('Sudanese Pound', 'SDG', 'SDG', '" . $timestamp . "'),
        ('Malawian Kwacha', 'MWK', 'MK', '" . $timestamp . "'),
        ('Rwandan Franc', 'RWF', 'FRw', '" . $timestamp . "'),
        ('Gambian Dalasi', 'GMD', 'D', '" . $timestamp . "'),
        ('Maldivian Rufiyaa', 'MVR', 'Rf', '" . $timestamp . "'),
        ('Congolese Franc', 'CDF', 'FC', '" . $timestamp . "'),
        ('Djiboutian Franc', 'DJF', 'Fdj', '" . $timestamp . "'),
        ('Haitian Gourde', 'HTG', 'G', '" . $timestamp . "'),
        ('Samoan Tala', 'WST', '$', '" . $timestamp . "'),
        ('Guinean Franc', 'GNF', 'FG', '" . $timestamp . "'),
        ('Cape Verdean Escudo', 'CVE', '$', '" . $timestamp . "'),
        ('Tongan Pa\'anga', 'TOP', 'T$', '" . $timestamp . "'),
        ('Moldovan Leu', 'MDL', 'MDL', '" . $timestamp . "'),
        ('Sierra Leonean Leone', 'SLL', 'Le', '" . $timestamp . "'),
        ('Burundian Franc', 'BIF', 'FBu', '" . $timestamp . "'),
        ('Mauritanian Ouguiya', 'MRO', 'UM', '" . $timestamp . "'),
        ('Bhutanese Ngultrum', 'BTN', 'Nu.', '" . $timestamp . "'),
        ('Swazi Lilangeni', 'SZL', 'SZL', '" . $timestamp . "'),
        ('Tajikistani Somoni', 'TJS', 'TJS', '" . $timestamp . "'),
        ('Turkmenistani Manat', 'TMT', 'm', '" . $timestamp . "'),
        ('Basotho Loti', 'LSL', 'LSL', '" . $timestamp . "'),
        ('Comoran Franc', 'KMF', 'CF', '" . $timestamp . "'),
        ('Sao Tomean Dobra', 'STD', 'STD', '" . $timestamp . "'),
        ('Seborgan Luigino', 'SPL', 'SPL', '" . $timestamp . "')");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `currency_conversions` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `currency_id` INT(10) UNSIGNED NOT NULL,
            `user_id` INT(10) UNSIGNED NOT NULL,
            `conversion` DECIMAL(12,4) NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `user_currency` (`user_id`, `currency_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `fees` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `registrar_id` INT(10) UNSIGNED NOT NULL,
            `tld` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `initial_fee` DECIMAL(10,2) NOT NULL,
            `renewal_fee` DECIMAL(10,2) NOT NULL,
            `transfer_fee` DECIMAL(10,2) NOT NULL,
            `privacy_fee` DECIMAL(10,2) NOT NULL,
            `misc_fee` DECIMAL(10,2) NOT NULL,
            `currency_id` INT(10) UNSIGNED NOT NULL,
            `fee_fixed` TINYINT(1) NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_fees` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `ssl_provider_id` INT(10) UNSIGNED NOT NULL,
            `type_id` INT(10) UNSIGNED NOT NULL,
            `initial_fee` DECIMAL(10,2) NOT NULL,
            `renewal_fee` DECIMAL(10,2) NOT NULL,
            `misc_fee` DECIMAL(10,2) NOT NULL,
            `currency_id` INT(10) UNSIGNED NOT NULL,
            `fee_fixed` TINYINT(1) NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `domains` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `owner_id` INT(10) UNSIGNED NOT NULL DEFAULT '1',
            `registrar_id` INT(10) UNSIGNED NOT NULL DEFAULT '1',
            `account_id` INT(10) UNSIGNED NOT NULL DEFAULT '1',
            `domain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `tld` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `expiry_date` DATE NOT NULL DEFAULT '1970-01-01',
            `cat_id` INT(10) UNSIGNED NOT NULL DEFAULT '1',
            `fee_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `total_cost` DECIMAL(10,2) NOT NULL,
            `dns_id` INT(10) UNSIGNED NOT NULL DEFAULT '1',
            `ip_id` INT(10) UNSIGNED NOT NULL DEFAULT '1',
            `function` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `autorenew` TINYINT(1) NOT NULL DEFAULT '0',
            `privacy` TINYINT(1) NOT NULL DEFAULT '0',
            `for_sale` TINYINT(1) NOT NULL DEFAULT '0',
            `asking_price` DECIMAL(12,2) NOT NULL DEFAULT '0.00',
            `min_offer` DECIMAL(12,2) NOT NULL DEFAULT '0.00',
            `sale_currency_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `for_sale_date` DATE NOT NULL DEFAULT '1970-01-01',
            `status_date` DATE NOT NULL DEFAULT '1970-01-01',
            `status_revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `renewal_decision` TINYINT(1) NOT NULL DEFAULT '0',
            `renewal_decision_expiry` DATE NOT NULL DEFAULT '1970-01-01',
            `renewal_decision_date` DATE NOT NULL DEFAULT '1970-01-01',
            `redirect_url` VARCHAR(2048) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `redirect_type` TINYINT(1) UNSIGNED NOT NULL DEFAULT '0',
            `redirect_revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `transfer_lock` TINYINT(1) UNSIGNED NOT NULL DEFAULT '0',
            `epp_status` VARCHAR(1000) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `epp_status_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `epp_status_failed_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `active` TINYINT(2) NOT NULL DEFAULT '1',
            `fee_fixed` TINYINT(1) NOT NULL DEFAULT '0',
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `domain` (`domain`),
            KEY `expiry_date` (`expiry_date`, `domain`),
            KEY `registrar_id` (`registrar_id`, `tld`),
            KEY `fee_id` (`fee_id`),
            KEY `account_id` (`account_id`),
            KEY `for_sale` (`for_sale`, `domain`),
            KEY `renewal_decision` (`renewal_decision`, `renewal_decision_expiry`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    // Domain investing: the Marketplaces list, seeded with Afternic and Sedo, each domain's listings, the offers log, and
    // Profit and Loss's ledger (DomainMOD\DomainInvesting::tableSql(), which a unit test compares with the update block's)
    $pdo->query(DomainMOD\DomainInvesting::tableSql('marketplaces'));
    DomainMOD\DomainInvesting::seedMarketplaces($pdo, $timestamp);
    $pdo->query(DomainMOD\DomainInvesting::tableSql('domain_listings'));
    $pdo->query(DomainMOD\DomainInvesting::tableSql('domain_offers'));
    $pdo->query(DomainMOD\DomainInvesting::tableSql('domain_transactions'));

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `domain_hosting_services` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `service_id` INT(10) UNSIGNED NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `domain_service` (`domain_id`, `service_id`),
            KEY `service_domain` (`service_id`, `domain_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    // Subdomains, kept under their parent domain, and their hosting services (the same tables the update creates with
    // DomainMOD\Subdomains::tableSql() and DomainMOD\SubdomainHostingLinks::tableSql())
    $pdo->query("
        CREATE TABLE IF NOT EXISTS `subdomains` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `subdomain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `ip_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `active` TINYINT(1) NOT NULL DEFAULT '1',
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '0',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `subdomain` (`subdomain`),
            KEY `domain_id` (`domain_id`, `subdomain`),
            KEY `ip_id` (`ip_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `subdomain_hosting_services` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `subdomain_id` INT(10) UNSIGNED NOT NULL,
            `service_id` INT(10) UNSIGNED NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `subdomain_service` (`subdomain_id`, `service_id`),
            KEY `service_subdomain` (`service_id`, `subdomain_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    // Single sign-on's provider (one row, DomainMOD only ever uses row 1) and each user's linked identities
    // (DomainMOD\Sso::tableSql(), which a unit test compares with these)
    $pdo->query("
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
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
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

    // Single sign-on's provider row, turned off, before the settings table exists (an installation counts as done once
    // it does, and each CREATE TABLE commits, so a stop after the settings row never leaves a database without this row)
    DomainMOD\Sso::seedProvider($pdo, $timestamp);

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `domain_queue` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `api_registrar_id` SMALLINT(5) NOT NULL DEFAULT '0',
            `domain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `owner_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `registrar_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `account_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `domain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `tld` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `expiry_date` DATE NOT NULL DEFAULT '1970-01-01',
            `cat_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `dns_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `ip_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `autorenew` TINYINT(1) NOT NULL DEFAULT '0',
            `privacy` TINYINT(1) NOT NULL DEFAULT '0',
            `processing` TINYINT(1) NOT NULL DEFAULT '0',
            `ready_to_import` TINYINT(1) NOT NULL DEFAULT '0',
            `finished` TINYINT(1) NOT NULL DEFAULT '0',
            `already_in_domains` TINYINT(1) NOT NULL DEFAULT '0',
            `already_in_queue` TINYINT(1) NOT NULL DEFAULT '0',
            `invalid_domain` TINYINT(1) NOT NULL DEFAULT '0',
            `message` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `last_attempt` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_error` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `copied_to_history` TINYINT(1) NOT NULL DEFAULT '0',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `domain_queue_history` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `api_registrar_id` SMALLINT(5) NOT NULL DEFAULT '0',
            `domain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `owner_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `registrar_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `account_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `domain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `tld` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `expiry_date` DATE NOT NULL DEFAULT '1970-01-01',
            `cat_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `dns_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `ip_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `autorenew` TINYINT(1) NOT NULL DEFAULT '0',
            `privacy` TINYINT(1) NOT NULL DEFAULT '0',
            `already_in_domains` TINYINT(1) NOT NULL DEFAULT '0',
            `already_in_queue` TINYINT(1) NOT NULL DEFAULT '0',
            `invalid_domain` TINYINT(1) NOT NULL DEFAULT '0',
            `message` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `domain_queue_list` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `api_registrar_id` SMALLINT(5) NOT NULL DEFAULT '0',
            `domain_count` INT(6) NOT NULL DEFAULT '0',
            `owner_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `registrar_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `account_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `processing` TINYINT(1) NOT NULL DEFAULT '0',
            `ready_to_import` TINYINT(1) NOT NULL DEFAULT '0',
            `finished` TINYINT(1) NOT NULL DEFAULT '0',
            `last_attempt` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_error` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `copied_to_history` TINYINT(1) NOT NULL DEFAULT '0',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `domain_queue_list_history` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `api_registrar_id` SMALLINT(5) NOT NULL DEFAULT '0',
            `domain_count` INT(6) NOT NULL DEFAULT '0',
            `owner_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `registrar_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `account_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `domain_queue_temp` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `account_id` INT(10) UNSIGNED NOT NULL,
            `domain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `expiry_date` DATE NOT NULL DEFAULT '1970-01-01',
            `ns1` VARCHAR(255) NOT NULL,
            `ns2` VARCHAR(255) NOT NULL,
            `ns3` VARCHAR(255) NOT NULL,
            `ns4` VARCHAR(255) NOT NULL,
            `ns5` VARCHAR(255) NOT NULL,
            `ns6` VARCHAR(255) NOT NULL,
            `ns7` VARCHAR(255) NOT NULL,
            `ns8` VARCHAR(255) NOT NULL,
            `ns9` VARCHAR(255) NOT NULL,
            `ns10` VARCHAR(255) NOT NULL,
            `autorenew` TINYINT(1) NOT NULL DEFAULT '0',
            `privacy` TINYINT(1) NOT NULL DEFAULT '0',
            PRIMARY KEY  (`id`),
            KEY `domain` (`domain`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_queue` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `host` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `domain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `domain_name` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `owner_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `provider_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `account_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `type_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `cat_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `ip_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `wait_for_domain` TINYINT(1) NOT NULL DEFAULT '0',
            `wait_domain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `wait_since` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `exact_domain` TINYINT(1) NOT NULL DEFAULT '0',
            `expiry_date` DATE NOT NULL DEFAULT '1970-01-01',
            `issuer` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `fingerprint` CHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `processing` TINYINT(1) NOT NULL DEFAULT '0',
            `finished` TINYINT(1) NOT NULL DEFAULT '0',
            `already_in_ssl` TINYINT(1) NOT NULL DEFAULT '0',
            `already_in_queue` TINYINT(1) NOT NULL DEFAULT '0',
            `failed` TINYINT(1) NOT NULL DEFAULT '0',
            `message` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `attempts` TINYINT(3) UNSIGNED NOT NULL DEFAULT '0',
            `last_attempt` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `new_ssl_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `copied_to_history` TINYINT(1) NOT NULL DEFAULT '0',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `bound_domain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `bound_subdomain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `bound_generation` VARCHAR(32) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            PRIMARY KEY  (`id`),
            KEY `host` (`host`),
            KEY `finished` (`finished`, `processing`, `last_attempt`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_queue_history` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `host` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `domain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `domain_name` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `owner_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `provider_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `account_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `type_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `cat_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `ip_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `wait_for_domain` TINYINT(1) NOT NULL DEFAULT '0',
            `wait_domain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `wait_since` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `exact_domain` TINYINT(1) NOT NULL DEFAULT '0',
            `expiry_date` DATE NOT NULL DEFAULT '1970-01-01',
            `issuer` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `fingerprint` CHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `finished` TINYINT(1) NOT NULL DEFAULT '0',
            `already_in_ssl` TINYINT(1) NOT NULL DEFAULT '0',
            `already_in_queue` TINYINT(1) NOT NULL DEFAULT '0',
            `failed` TINYINT(1) NOT NULL DEFAULT '0',
            `message` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `attempts` TINYINT(3) UNSIGNED NOT NULL DEFAULT '0',
            `last_attempt` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `new_ssl_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `bound_domain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `bound_subdomain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `bound_generation` VARCHAR(32) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `custom_field_types` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(150) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        INSERT INTO custom_field_types
        (id, `name`, insert_time)
        VALUES
        (1, 'Check Box', '" . $timestamp . "'),
        (2, 'Text', '" . $timestamp . "'),
        (3, 'Text Area', '" . $timestamp . "'),
        (4, 'Date', '" . $timestamp . "'),
        (5, 'Time Stamp', '" . $timestamp . "'),
        (6, 'URL', '" . $timestamp . "')");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `domain_fields` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(75) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `field_name` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `type_id` INT(10) UNSIGNED NOT NULL,
            `description` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `domain_field_data` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `domain_id` (`domain_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_certs` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `owner_id` INT(10) UNSIGNED NOT NULL,
            `ssl_provider_id` INT(10) UNSIGNED NOT NULL,
            `account_id` INT(10) UNSIGNED NOT NULL,
            `domain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `subdomain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `type_id` INT(10) UNSIGNED NOT NULL,
            `ip_id` INT(10) UNSIGNED NOT NULL,
            `cat_id` INT(10) UNSIGNED NOT NULL,
            `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `expiry_date` DATE NOT NULL DEFAULT '1970-01-01',
            `order_expiry_date` DATE NOT NULL DEFAULT '1970-01-01',
            `fee_id` INT(10) UNSIGNED NOT NULL,
            `total_cost` DECIMAL(10,2) NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `active` TINYINT(2) NOT NULL DEFAULT '1',
            `fee_fixed` TINYINT(1) NOT NULL DEFAULT '0',
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `expiry_date` (`expiry_date`, `name`),
            KEY `domain_id` (`domain_id`),
            KEY `ssl_provider_id` (`ssl_provider_id`, `type_id`),
            KEY `type_id` (`type_id`),
            KEY `fee_id` (`fee_id`),
            KEY `account_id` (`account_id`),
            KEY `subdomain_id` (`subdomain_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_cert_types` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `type` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_cert_status` (
            `ssl_id` INT(10) UNSIGNED NOT NULL,
            `host` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `fingerprint` CHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `issuer` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `refreshed_issuer` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NULL DEFAULT NULL,
            `names` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `valid_from` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `valid_to` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `trusted` TINYINT(1) NOT NULL DEFAULT '0',
            `last_check` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_result` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY  (`ssl_id`),
            KEY `fingerprint` (`fingerprint`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $stmt = $pdo->prepare("
        INSERT INTO `ssl_cert_types`
        (`id`, `type`, `creation_type_id`, `insert_time`)
        VALUES
        (1, :temp_default_ssl_type_one, :creation_type_id_installation, :timestamp)");
    $stmt->bindValue('temp_default_ssl_type_one', $temp_default_ssl_type_one, PDO::PARAM_STR);
    $stmt->bindValue('creation_type_id_installation', $creation_type_id_installation, PDO::PARAM_INT);
    $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO `ssl_cert_types`
        (`id`, `type`, `creation_type_id`, `insert_time`)
        VALUES
        (2, :temp_default_ssl_type_two, :creation_type_id_installation, :timestamp)");
    $stmt->bindValue('temp_default_ssl_type_two', $temp_default_ssl_type_two, PDO::PARAM_STR);
    $stmt->bindValue('creation_type_id_installation', $creation_type_id_installation, PDO::PARAM_INT);
    $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO `ssl_cert_types`
        (`id`, `type`, `creation_type_id`, `insert_time`)
        VALUES
        (3, :temp_default_ssl_type_three, :creation_type_id_installation, :timestamp)");
    $stmt->bindValue('temp_default_ssl_type_three', $temp_default_ssl_type_three, PDO::PARAM_STR);
    $stmt->bindValue('creation_type_id_installation', $creation_type_id_installation, PDO::PARAM_INT);
    $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO `ssl_cert_types`
        (`id`, `type`, `creation_type_id`, `insert_time`)
        VALUES
        (4, :temp_default_ssl_type_four, :creation_type_id_installation, :timestamp)");
    $stmt->bindValue('temp_default_ssl_type_four', $temp_default_ssl_type_four, PDO::PARAM_STR);
    $stmt->bindValue('creation_type_id_installation', $creation_type_id_installation, PDO::PARAM_INT);
    $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
    $stmt->execute();

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_cert_fields` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(75) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `field_name` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `type_id` INT(10) UNSIGNED NOT NULL,
            `description` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_cert_field_data` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `ssl_id` INT(10) UNSIGNED NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `ssl_id` (`ssl_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

        $pdo->query("
    CREATE TABLE IF NOT EXISTS `hosting_services` (
        `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        `owner_id` INT(10) UNSIGNED NOT NULL,
        `hosting_id` INT(10) UNSIGNED NOT NULL,
        `account_id` INT(10) UNSIGNED NOT NULL,
        `type_id` INT(10) UNSIGNED NOT NULL,
        `ip_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
        `cat_id` INT(10) UNSIGNED NOT NULL,
        `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `hostname` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
        `billing_term` TINYINT(3) UNSIGNED NOT NULL DEFAULT '12',
        `renewal_day` TINYINT(3) UNSIGNED NOT NULL DEFAULT '1',
        `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
        `expiry_date` DATE NOT NULL DEFAULT '1970-01-01',
        `autorenew` TINYINT(1) NOT NULL DEFAULT '0',
        `fee_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
        `total_cost` DECIMAL(10,2) NOT NULL DEFAULT '0.00',
        `fee_fixed` TINYINT(1) NOT NULL DEFAULT '0',
        `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `active` TINYINT(2) NOT NULL DEFAULT '1',
        `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
        `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
        `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        PRIMARY KEY  (`id`),
        KEY `fee_group` (`hosting_id`, `type_id`, `billing_term`),
        KEY `fee_id` (`fee_id`),
        KEY `account_id` (`account_id`),
        KEY `autorenew_due` (`autorenew`, `active`, `expiry_date`),
        KEY `expiry_date` (`expiry_date`, `name`)
    ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    // Like ssl_accounts, without a password column (people keep those in a password manager)
    $pdo->query("
    CREATE TABLE IF NOT EXISTS `hosting_provider_accounts` (
        `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        `owner_id` INT(10) UNSIGNED NOT NULL,
        `hosting_id` INT(10) UNSIGNED NOT NULL,
        `email_address` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `username` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `reseller` TINYINT(1) NOT NULL DEFAULT '0',
        `reseller_id` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
        `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
        `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        PRIMARY KEY  (`id`),
        KEY `hosting_id` (`hosting_id`)
    ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
    CREATE TABLE IF NOT EXISTS `hosting_types` (
        `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        `type` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
        `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
        `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        PRIMARY KEY  (`id`)
    ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    // A fee is per provider, service type, and billing term (in months), and the unique key keeps it that way
    $pdo->query("
    CREATE TABLE IF NOT EXISTS `hosting_fees` (
        `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        `hosting_id` INT(10) UNSIGNED NOT NULL,
        `type_id` INT(10) UNSIGNED NOT NULL,
        `billing_term` TINYINT(3) UNSIGNED NOT NULL DEFAULT '12',
        `initial_fee` DECIMAL(10,2) NOT NULL,
        `renewal_fee` DECIMAL(10,2) NOT NULL,
        `misc_fee` DECIMAL(10,2) NOT NULL,
        `currency_id` INT(10) UNSIGNED NOT NULL,
        `fee_fixed` TINYINT(1) NOT NULL DEFAULT '0',
        `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        PRIMARY KEY  (`id`),
        UNIQUE KEY `fee_group` (`hosting_id`, `type_id`, `billing_term`)
    ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
    CREATE TABLE IF NOT EXISTS `hosting_service_fields` (
        `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        `name` VARCHAR(75) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `field_name` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `type_id` INT(10) UNSIGNED NOT NULL,
        `description` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
        `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
        `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
        `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        PRIMARY KEY  (`id`)
    ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
    CREATE TABLE IF NOT EXISTS `hosting_service_field_data` (
        `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        `service_id` INT(10) UNSIGNED NOT NULL,
        `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
        PRIMARY KEY  (`id`),
        KEY `service_id` (`service_id`)
    ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $stmt = $pdo->prepare("
        INSERT INTO hosting_types
        (`type`, notes, creation_type_id, insert_time)
        VALUES
        (:type, '', :creation_type_id_installation, :timestamp)");

    foreach ($temp_default_hosting_types as $temp_default_hosting_type) {

        $stmt->bindValue('type', $temp_default_hosting_type, PDO::PARAM_STR);
        $stmt->bindValue('creation_type_id_installation', $creation_type_id_installation, PDO::PARAM_INT);
        $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
        $stmt->execute();

    }

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `dns` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `dns1` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `dns2` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `dns3` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `dns4` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `dns5` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `dns6` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `dns7` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `dns8` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `dns9` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `dns10` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `ip1` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `ip2` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `ip3` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `ip4` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `ip5` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `ip6` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `ip7` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `ip8` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `ip9` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `ip10` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `number_of_servers` TINYINT(2) NOT NULL DEFAULT '0',
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        INSERT INTO `dns`
        (`name`, `dns1`, `dns2`, `number_of_servers`, `creation_type_id`, `insert_time`)
        VALUES
        ('" . $temp_default_dns . "', 'ns1.no-dns.com', 'ns2.no-dns.com', '2', '" . $creation_type_id_installation . "', '" . $timestamp . "')");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `registrars` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `url` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `api_registrar_id` TINYINT(3) NOT NULL DEFAULT '0',
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `name` (`name`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `registrar_accounts` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `owner_id` INT(10) UNSIGNED NOT NULL,
            `registrar_id` INT(10) UNSIGNED NOT NULL,
            `email_address` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `username` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `password` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `account_id` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `reseller` TINYINT(1) NOT NULL DEFAULT '0',
            `reseller_id` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `api_app_name` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `api_key` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `api_secret` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `api_ip_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `registrar_id` (`registrar_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_providers` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `url` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_accounts` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `owner_id` INT(10) UNSIGNED NOT NULL,
            `ssl_provider_id` INT(10) UNSIGNED NOT NULL,
            `email_address` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `username` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `password` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `reseller` TINYINT(1) NOT NULL DEFAULT '0',
            `reseller_id` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `ssl_provider_id` (`ssl_provider_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `segments` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(35) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `description` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `segment` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `number_of_domains` INT(6) NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `segment_data` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `segment_id` INT(10) UNSIGNED NOT NULL,
            `domain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `active` TINYINT(1) NOT NULL DEFAULT '0',
            `inactive` TINYINT(1) NOT NULL DEFAULT '0',
            `missing` TINYINT(1) NOT NULL DEFAULT '0',
            `filtered` TINYINT(1) NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `segment_id` (`segment_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ip_addresses` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `ip` VARCHAR(45) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `rdns` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

   $stmt = $pdo->prepare("
        INSERT INTO `ip_addresses`
        (`id`, `name`, `ip`, `rdns`, `creation_type_id`, `insert_time`)
        VALUES
        ('1', :temp_default_ip_address, '-', '-', :creation_type_id_installation, :timestamp)");
    $stmt->bindValue('temp_default_ip_address', $temp_default_ip_address, PDO::PARAM_STR);
    $stmt->bindValue('creation_type_id_installation', $creation_type_id_installation, PDO::PARAM_INT);
    $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
    $stmt->execute();

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `timezones` (
            `id` INT(5) UNSIGNED NOT NULL AUTO_INCREMENT,
            `timezone` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        INSERT INTO `timezones`
        (`timezone`, `insert_time`)
        VALUES
        ('Africa/Abidjan', '" . $timestamp . "'), ('Africa/Accra', '" . $timestamp . "'), ('Africa/Addis_Ababa', '" . $timestamp . "'), ('Africa/Algiers', '" . $timestamp . "'), ('Africa/Asmara', '" . $timestamp . "'), ('Africa/Bamako', '" . $timestamp . "'), ('Africa/Bangui', '" . $timestamp . "'), ('Africa/Banjul', '" . $timestamp . "'), ('Africa/Bissau', '" . $timestamp . "'), ('Africa/Blantyre', '" . $timestamp . "'), ('Africa/Brazzaville', '" . $timestamp . "'), ('Africa/Bujumbura', '" . $timestamp . "'), ('Africa/Cairo', '" . $timestamp . "'), ('Africa/Casablanca', '" . $timestamp . "'), ('Africa/Ceuta', '" . $timestamp . "'), ('Africa/Conakry', '" . $timestamp . "'), ('Africa/Dakar', '" . $timestamp . "'), ('Africa/Dar_es_Salaam', '" . $timestamp . "'), ('Africa/Djibouti', '" . $timestamp . "'), ('Africa/Douala', '" . $timestamp . "'), ('Africa/El_Aaiun', '" . $timestamp . "'), ('Africa/Freetown', '" . $timestamp . "'), ('Africa/Gaborone', '" . $timestamp . "'), ('Africa/Harare', '" . $timestamp . "'), ('Africa/Johannesburg', '" . $timestamp . "'), ('Africa/Juba', '" . $timestamp . "'), ('Africa/Kampala', '" . $timestamp . "'), ('Africa/Khartoum', '" . $timestamp . "'), ('Africa/Kigali', '" . $timestamp . "'), ('Africa/Kinshasa', '" . $timestamp . "'), ('Africa/Lagos', '" . $timestamp . "'), ('Africa/Libreville', '" . $timestamp . "'), ('Africa/Lome', '" . $timestamp . "'), ('Africa/Luanda', '" . $timestamp . "'), ('Africa/Lubumbashi', '" . $timestamp . "'), ('Africa/Lusaka', '" . $timestamp . "'), ('Africa/Malabo', '" . $timestamp . "'), ('Africa/Maputo', '" . $timestamp . "'), ('Africa/Maseru', '" . $timestamp . "'), ('Africa/Mbabane', '" . $timestamp . "'), ('Africa/Mogadishu', '" . $timestamp . "'), ('Africa/Monrovia', '" . $timestamp . "'), ('Africa/Nairobi', '" . $timestamp . "'), ('Africa/Ndjamena', '" . $timestamp . "'), ('Africa/Niamey', '" . $timestamp . "'), ('Africa/Nouakchott', '" . $timestamp . "'), ('Africa/Ouagadougou', '" . $timestamp . "'), ('Africa/Porto-Novo', '" . $timestamp . "'), ('Africa/Sao_Tome', '" . $timestamp . "'), ('Africa/Timbuktu', '" . $timestamp . "'), ('Africa/Tripoli', '" . $timestamp . "'), ('Africa/Tunis', '" . $timestamp . "'), ('Africa/Windhoek', '" . $timestamp . "'), ('America/Adak', '" . $timestamp . "'), ('America/Anchorage', '" . $timestamp . "'), ('America/Anguilla', '" . $timestamp . "'), ('America/Antigua', '" . $timestamp . "'), ('America/Araguaina', '" . $timestamp . "'), ('America/Argentina/Buenos_Aires', '" . $timestamp . "'), ('America/Argentina/Catamarca', '" . $timestamp . "'), ('America/Argentina/Cordoba', '" . $timestamp . "'), ('America/Argentina/Jujuy', '" . $timestamp . "'), ('America/Argentina/La_Rioja', '" . $timestamp . "'), ('America/Argentina/Mendoza', '" . $timestamp . "'), ('America/Argentina/Rio_Gallegos', '" . $timestamp . "'), ('America/Argentina/Salta', '" . $timestamp . "'), ('America/Argentina/San_Juan', '" . $timestamp . "'), ('America/Argentina/San_Luis', '" . $timestamp . "'), ('America/Argentina/Tucuman', '" . $timestamp . "'), ('America/Argentina/Ushuaia', '" . $timestamp . "'), ('America/Aruba', '" . $timestamp . "'), ('America/Asuncion', '" . $timestamp . "'), ('America/Atikokan', '" . $timestamp . "'), ('America/Atka', '" . $timestamp . "'), ('America/Bahia', '" . $timestamp . "'), ('America/Bahia_Banderas', '" . $timestamp . "'), ('America/Barbados', '" . $timestamp . "'), ('America/Belem', '" . $timestamp . "'), ('America/Belize', '" . $timestamp . "'), ('America/Blanc-Sablon', '" . $timestamp . "'), ('America/Boa_Vista', '" . $timestamp . "'), ('America/Bogota', '" . $timestamp . "'), ('America/Boise', '" . $timestamp . "'), ('America/Cambridge_Bay', '" . $timestamp . "'), ('America/Campo_Grande', '" . $timestamp . "'), ('America/Cancun', '" . $timestamp . "'), ('America/Caracas', '" . $timestamp . "'), ('America/Cayenne', '" . $timestamp . "'), ('America/Cayman', '" . $timestamp . "'), ('America/Chicago', '" . $timestamp . "'), ('America/Chihuahua', '" . $timestamp . "'), ('America/Coral_Harbour', '" . $timestamp . "'), ('America/Costa_Rica', '" . $timestamp . "'), ('America/Creston', '" . $timestamp . "'), ('America/Cuiaba', '" . $timestamp . "'), ('America/Curacao', '" . $timestamp . "'), ('America/Danmarkshavn', '" . $timestamp . "'), ('America/Dawson', '" . $timestamp . "'), ('America/Dawson_Creek', '" . $timestamp . "'), ('America/Denver', '" . $timestamp . "'), ('America/Detroit', '" . $timestamp . "'), ('America/Dominica', '" . $timestamp . "'), ('America/Edmonton', '" . $timestamp . "'), ('America/Eirunepe', '" . $timestamp . "'), ('America/El_Salvador', '" . $timestamp . "'), ('America/Ensenada', '" . $timestamp . "'), ('America/Fortaleza', '" . $timestamp . "'), ('America/Glace_Bay', '" . $timestamp . "'), ('America/Goose_Bay', '" . $timestamp . "'), ('America/Grand_Turk', '" . $timestamp . "'), ('America/Grenada', '" . $timestamp . "'), ('America/Guadeloupe', '" . $timestamp . "'), ('America/Guatemala', '" . $timestamp . "'), ('America/Guayaquil', '" . $timestamp . "'), ('America/Guyana', '" . $timestamp . "'), ('America/Halifax', '" . $timestamp . "'), ('America/Havana', '" . $timestamp . "'), ('America/Hermosillo', '" . $timestamp . "'), ('America/Indiana/Indianapolis', '" . $timestamp . "'), ('America/Indiana/Knox', '" . $timestamp . "'), ('America/Indiana/Marengo', '" . $timestamp . "'), ('America/Indiana/Petersburg', '" . $timestamp . "'), ('America/Indiana/Tell_City', '" . $timestamp . "'), ('America/Indiana/Vevay', '" . $timestamp . "'), ('America/Indiana/Vincennes', '" . $timestamp . "'), ('America/Indiana/Winamac', '" . $timestamp . "'), ('America/Inuvik', '" . $timestamp . "'), ('America/Iqaluit', '" . $timestamp . "'), ('America/Jamaica', '" . $timestamp . "'), ('America/Juneau', '" . $timestamp . "'), ('America/Kentucky/Louisville', '" . $timestamp . "'), ('America/Kentucky/Monticello', '" . $timestamp . "'), ('America/Kralendijk', '" . $timestamp . "'), ('America/La_Paz', '" . $timestamp . "'), ('America/Lima', '" . $timestamp . "'), ('America/Los_Angeles', '" . $timestamp . "'), ('America/Lower_Princes', '" . $timestamp . "'), ('America/Maceio', '" . $timestamp . "'), ('America/Managua', '" . $timestamp . "'), ('America/Manaus', '" . $timestamp . "'), ('America/Marigot', '" . $timestamp . "'), ('America/Martinique', '" . $timestamp . "'), ('America/Matamoros', '" . $timestamp . "'), ('America/Mazatlan', '" . $timestamp . "'), ('America/Menominee', '" . $timestamp . "'), ('America/Merida', '" . $timestamp . "'), ('America/Metlakatla', '" . $timestamp . "'), ('America/Mexico_City', '" . $timestamp . "'), ('America/Miquelon', '" . $timestamp . "'), ('America/Moncton', '" . $timestamp . "'), ('America/Monterrey', '" . $timestamp . "'), ('America/Montevideo', '" . $timestamp . "'), ('America/Montreal', '" . $timestamp . "'), ('America/Montserrat', '" . $timestamp . "'), ('America/Nassau', '" . $timestamp . "'), ('America/New_York', '" . $timestamp . "'), ('America/Nipigon', '" . $timestamp . "'), ('America/Nome', '" . $timestamp . "'), ('America/Noronha', '" . $timestamp . "'), ('America/North_Dakota/Beulah', '" . $timestamp . "'), ('America/North_Dakota/Center', '" . $timestamp . "'), ('America/North_Dakota/New_Salem', '" . $timestamp . "'), ('America/Nuuk', '" . $timestamp . "'), ('America/Ojinaga', '" . $timestamp . "'), ('America/Panama', '" . $timestamp . "'), ('America/Pangnirtung', '" . $timestamp . "'), ('America/Paramaribo', '" . $timestamp . "'), ('America/Phoenix', '" . $timestamp . "'), ('America/Port-au-Prince', '" . $timestamp . "'), ('America/Port_of_Spain', '" . $timestamp . "'), ('America/Porto_Acre', '" . $timestamp . "'), ('America/Porto_Velho', '" . $timestamp . "'), ('America/Puerto_Rico', '" . $timestamp . "'), ('America/Rainy_River', '" . $timestamp . "'), ('America/Rankin_Inlet', '" . $timestamp . "'), ('America/Recife', '" . $timestamp . "'), ('America/Regina', '" . $timestamp . "'), ('America/Resolute', '" . $timestamp . "'), ('America/Rio_Branco', '" . $timestamp . "'), ('America/Santa_Isabel', '" . $timestamp . "'), ('America/Santarem', '" . $timestamp . "'), ('America/Santiago', '" . $timestamp . "'), ('America/Santo_Domingo', '" . $timestamp . "'), ('America/Sao_Paulo', '" . $timestamp . "'), ('America/Scoresbysund', '" . $timestamp . "'), ('America/Shiprock', '" . $timestamp . "'), ('America/Sitka', '" . $timestamp . "'), ('America/St_Barthelemy', '" . $timestamp . "'), ('America/St_Johns', '" . $timestamp . "'), ('America/St_Kitts', '" . $timestamp . "'), ('America/St_Lucia', '" . $timestamp . "'), ('America/St_Thomas', '" . $timestamp . "'), ('America/St_Vincent', '" . $timestamp . "'), ('America/Swift_Current', '" . $timestamp . "'), ('America/Tegucigalpa', '" . $timestamp . "'), ('America/Thule', '" . $timestamp . "'), ('America/Thunder_Bay', '" . $timestamp . "'), ('America/Tijuana', '" . $timestamp . "'), ('America/Toronto', '" . $timestamp . "'), ('America/Tortola', '" . $timestamp . "'), ('America/Vancouver', '" . $timestamp . "'), ('America/Virgin', '" . $timestamp . "'), ('America/Whitehorse', '" . $timestamp . "'), ('America/Winnipeg', '" . $timestamp . "'), ('America/Yakutat', '" . $timestamp . "'), ('America/Yellowknife', '" . $timestamp . "'), ('Antarctica/Casey', '" . $timestamp . "'), ('Antarctica/Davis', '" . $timestamp . "'), ('Antarctica/DumontDUrville', '" . $timestamp . "'), ('Antarctica/Macquarie', '" . $timestamp . "'), ('Antarctica/Mawson', '" . $timestamp . "'), ('Antarctica/McMurdo', '" . $timestamp . "'), ('Antarctica/Palmer', '" . $timestamp . "'), ('Antarctica/Rothera', '" . $timestamp . "'), ('Antarctica/Syowa', '" . $timestamp . "'), ('Antarctica/Vostok', '" . $timestamp . "'), ('Arctic/Longyearbyen', '" . $timestamp . "'), ('Asia/Aden', '" . $timestamp . "'), ('Asia/Almaty', '" . $timestamp . "'), ('Asia/Amman', '" . $timestamp . "'), ('Asia/Anadyr', '" . $timestamp . "'), ('Asia/Aqtau', '" . $timestamp . "'), ('Asia/Aqtobe', '" . $timestamp . "'), ('Asia/Ashgabat', '" . $timestamp . "'), ('Asia/Baghdad', '" . $timestamp . "'), ('Asia/Bahrain', '" . $timestamp . "'), ('Asia/Baku', '" . $timestamp . "'), ('Asia/Bangkok', '" . $timestamp . "'), ('Asia/Beirut', '" . $timestamp . "'), ('Asia/Bishkek', '" . $timestamp . "'), ('Asia/Brunei', '" . $timestamp . "'), ('Asia/Chongqing', '" . $timestamp . "'), ('Asia/Colombo', '" . $timestamp . "'), ('Asia/Damascus', '" . $timestamp . "'), ('Asia/Dhaka', '" . $timestamp . "'), ('Asia/Dili', '" . $timestamp . "'), ('Asia/Dubai', '" . $timestamp . "'), ('Asia/Dushanbe', '" . $timestamp . "'), ('Asia/Gaza', '" . $timestamp . "'), ('Asia/Harbin', '" . $timestamp . "'), ('Asia/Hebron', '" . $timestamp . "'), ('Asia/Ho_Chi_Minh', '" . $timestamp . "'), ('Asia/Hong_Kong', '" . $timestamp . "'), ('Asia/Hovd', '" . $timestamp . "'), ('Asia/Irkutsk', '" . $timestamp . "'), ('Asia/Istanbul', '" . $timestamp . "'), ('Asia/Jakarta', '" . $timestamp . "'), ('Asia/Jayapura', '" . $timestamp . "'), ('Asia/Jerusalem', '" . $timestamp . "'), ('Asia/Kabul', '" . $timestamp . "'), ('Asia/Kamchatka', '" . $timestamp . "'), ('Asia/Karachi', '" . $timestamp . "'), ('Asia/Kashgar', '" . $timestamp . "'), ('Asia/Kathmandu', '" . $timestamp . "'), ('Asia/Khandyga', '" . $timestamp . "'), ('Asia/Kolkata', '" . $timestamp . "'), ('Asia/Krasnoyarsk', '" . $timestamp . "'), ('Asia/Kuala_Lumpur', '" . $timestamp . "'), ('Asia/Kuching', '" . $timestamp . "'), ('Asia/Kuwait', '" . $timestamp . "'), ('Asia/Macau', '" . $timestamp . "'), ('Asia/Magadan', '" . $timestamp . "'), ('Asia/Makassar', '" . $timestamp . "'), ('Asia/Manila', '" . $timestamp . "'), ('Asia/Muscat', '" . $timestamp . "'), ('Asia/Nicosia', '" . $timestamp . "'), ('Asia/Novokuznetsk', '" . $timestamp . "'), ('Asia/Novosibirsk', '" . $timestamp . "'), ('Asia/Omsk', '" . $timestamp . "'), ('Asia/Oral', '" . $timestamp . "'), ('Asia/Phnom_Penh', '" . $timestamp . "'), ('Asia/Pontianak', '" . $timestamp . "'), ('Asia/Pyongyang', '" . $timestamp . "'), ('Asia/Qatar', '" . $timestamp . "'), ('Asia/Qyzylorda', '" . $timestamp . "'), ('Asia/Riyadh', '" . $timestamp . "'), ('Asia/Sakhalin', '" . $timestamp . "'), ('Asia/Samarkand', '" . $timestamp . "'), ('Asia/Seoul', '" . $timestamp . "'), ('Asia/Shanghai', '" . $timestamp . "'), ('Asia/Singapore', '" . $timestamp . "'), ('Asia/Taipei', '" . $timestamp . "'), ('Asia/Tashkent', '" . $timestamp . "'), ('Asia/Tbilisi', '" . $timestamp . "'), ('Asia/Tehran', '" . $timestamp . "'), ('Asia/Tel_Aviv', '" . $timestamp . "'), ('Asia/Thimphu', '" . $timestamp . "'), ('Asia/Tokyo', '" . $timestamp . "'), ('Asia/Ulaanbaatar', '" . $timestamp . "'), ('Asia/Urumqi', '" . $timestamp . "'), ('Asia/Ust-Nera', '" . $timestamp . "'), ('Asia/Vientiane', '" . $timestamp . "'), ('Asia/Vladivostok', '" . $timestamp . "'), ('Asia/Yakutsk', '" . $timestamp . "'), ('Asia/Yangon', '" . $timestamp . "'), ('Asia/Yekaterinburg', '" . $timestamp . "'), ('Asia/Yerevan', '" . $timestamp . "'), ('Atlantic/Azores', '" . $timestamp . "'), ('Atlantic/Bermuda', '" . $timestamp . "'), ('Atlantic/Canary', '" . $timestamp . "'), ('Atlantic/Cape_Verde', '" . $timestamp . "'), ('Atlantic/Faroe', '" . $timestamp . "'), ('Atlantic/Jan_Mayen', '" . $timestamp . "'), ('Atlantic/Madeira', '" . $timestamp . "'), ('Atlantic/Reykjavik', '" . $timestamp . "'), ('Atlantic/South_Georgia', '" . $timestamp . "'), ('Atlantic/St_Helena', '" . $timestamp . "'), ('Atlantic/Stanley', '" . $timestamp . "'), ('Australia/Adelaide', '" . $timestamp . "'), ('Australia/Brisbane', '" . $timestamp . "'), ('Australia/Broken_Hill', '" . $timestamp . "'), ('Australia/Canberra', '" . $timestamp . "'), ('Australia/Currie', '" . $timestamp . "'), ('Australia/Darwin', '" . $timestamp . "'), ('Australia/Eucla', '" . $timestamp . "'), ('Australia/Hobart', '" . $timestamp . "'), ('Australia/Lindeman', '" . $timestamp . "'), ('Australia/Lord_Howe', '" . $timestamp . "'), ('Australia/Melbourne', '" . $timestamp . "'), ('Australia/Perth', '" . $timestamp . "'), ('Australia/Sydney', '" . $timestamp . "'), ('Australia/Yancowinna', '" . $timestamp . "'), ('Etc/GMT', '" . $timestamp . "'), ('Etc/UTC', '" . $timestamp . "'), ('Europe/Amsterdam', '" . $timestamp . "'), ('Europe/Andorra', '" . $timestamp . "'), ('Europe/Athens', '" . $timestamp . "'), ('Europe/Belfast', '" . $timestamp . "'), ('Europe/Belgrade', '" . $timestamp . "'), ('Europe/Berlin', '" . $timestamp . "'), ('Europe/Bratislava', '" . $timestamp . "'), ('Europe/Brussels', '" . $timestamp . "'), ('Europe/Bucharest', '" . $timestamp . "'), ('Europe/Budapest', '" . $timestamp . "'), ('Europe/Busingen', '" . $timestamp . "'), ('Europe/Chisinau', '" . $timestamp . "'), ('Europe/Copenhagen', '" . $timestamp . "'), ('Europe/Dublin', '" . $timestamp . "'), ('Europe/Gibraltar', '" . $timestamp . "'), ('Europe/Guernsey', '" . $timestamp . "'), ('Europe/Helsinki', '" . $timestamp . "'), ('Europe/Isle_of_Man', '" . $timestamp . "'), ('Europe/Istanbul', '" . $timestamp . "'), ('Europe/Jersey', '" . $timestamp . "'), ('Europe/Kaliningrad', '" . $timestamp . "'), ('Europe/Kyiv', '" . $timestamp . "'), ('Europe/Lisbon', '" . $timestamp . "'), ('Europe/Ljubljana', '" . $timestamp . "'), ('Europe/London', '" . $timestamp . "'), ('Europe/Luxembourg', '" . $timestamp . "'), ('Europe/Madrid', '" . $timestamp . "'), ('Europe/Malta', '" . $timestamp . "'), ('Europe/Mariehamn', '" . $timestamp . "'), ('Europe/Minsk', '" . $timestamp . "'), ('Europe/Monaco', '" . $timestamp . "'), ('Europe/Moscow', '" . $timestamp . "'), ('Europe/Nicosia', '" . $timestamp . "'), ('Europe/Oslo', '" . $timestamp . "'), ('Europe/Paris', '" . $timestamp . "'), ('Europe/Podgorica', '" . $timestamp . "'), ('Europe/Prague', '" . $timestamp . "'), ('Europe/Riga', '" . $timestamp . "'), ('Europe/Rome', '" . $timestamp . "'), ('Europe/Samara', '" . $timestamp . "'), ('Europe/San_Marino', '" . $timestamp . "'), ('Europe/Sarajevo', '" . $timestamp . "'), ('Europe/Simferopol', '" . $timestamp . "'), ('Europe/Skopje', '" . $timestamp . "'), ('Europe/Sofia', '" . $timestamp . "'), ('Europe/Stockholm', '" . $timestamp . "'), ('Europe/Tallinn', '" . $timestamp . "'), ('Europe/Tirane', '" . $timestamp . "'), ('Europe/Tiraspol', '" . $timestamp . "'), ('Europe/Vaduz', '" . $timestamp . "'), ('Europe/Vatican', '" . $timestamp . "'), ('Europe/Vienna', '" . $timestamp . "'), ('Europe/Vilnius', '" . $timestamp . "'), ('Europe/Volgograd', '" . $timestamp . "'), ('Europe/Warsaw', '" . $timestamp . "'), ('Europe/Zagreb', '" . $timestamp . "'), ('Europe/Zurich', '" . $timestamp . "'), ('Indian/Antananarivo', '" . $timestamp . "'), ('Indian/Chagos', '" . $timestamp . "'), ('Indian/Christmas', '" . $timestamp . "'), ('Indian/Cocos', '" . $timestamp . "'), ('Indian/Comoro', '" . $timestamp . "'), ('Indian/Kerguelen', '" . $timestamp . "'), ('Indian/Mahe', '" . $timestamp . "'), ('Indian/Maldives', '" . $timestamp . "'), ('Indian/Mauritius', '" . $timestamp . "'), ('Indian/Mayotte', '" . $timestamp . "'), ('Indian/Reunion', '" . $timestamp . "'), ('Pacific/Apia', '" . $timestamp . "'), ('Pacific/Auckland', '" . $timestamp . "'), ('Pacific/Chatham', '" . $timestamp . "'), ('Pacific/Chuuk', '" . $timestamp . "'), ('Pacific/Easter', '" . $timestamp . "'), ('Pacific/Efate', '" . $timestamp . "'), ('Pacific/Fakaofo', '" . $timestamp . "'), ('Pacific/Fiji', '" . $timestamp . "'), ('Pacific/Funafuti', '" . $timestamp . "'), ('Pacific/Galapagos', '" . $timestamp . "'), ('Pacific/Gambier', '" . $timestamp . "'), ('Pacific/Guadalcanal', '" . $timestamp . "'), ('Pacific/Guam', '" . $timestamp . "'), ('Pacific/Honolulu', '" . $timestamp . "'), ('Pacific/Johnston', '" . $timestamp . "'), ('Pacific/Kanton', '" . $timestamp . "'), ('Pacific/Kiritimati', '" . $timestamp . "'), ('Pacific/Kosrae', '" . $timestamp . "'), ('Pacific/Kwajalein', '" . $timestamp . "'), ('Pacific/Majuro', '" . $timestamp . "'), ('Pacific/Marquesas', '" . $timestamp . "'), ('Pacific/Midway', '" . $timestamp . "'), ('Pacific/Nauru', '" . $timestamp . "'), ('Pacific/Niue', '" . $timestamp . "'), ('Pacific/Norfolk', '" . $timestamp . "'), ('Pacific/Noumea', '" . $timestamp . "'), ('Pacific/Pago_Pago', '" . $timestamp . "'), ('Pacific/Palau', '" . $timestamp . "'), ('Pacific/Pitcairn', '" . $timestamp . "'), ('Pacific/Pohnpei', '" . $timestamp . "'), ('Pacific/Port_Moresby', '" . $timestamp . "'), ('Pacific/Rarotonga', '" . $timestamp . "'), ('Pacific/Saipan', '" . $timestamp . "'), ('Pacific/Samoa', '" . $timestamp . "'), ('Pacific/Tahiti', '" . $timestamp . "'), ('Pacific/Tarawa', '" . $timestamp . "'), ('Pacific/Tongatapu', '" . $timestamp . "'), ('Pacific/Wake', '" . $timestamp . "'), ('Pacific/Wallis', '" . $timestamp . "'), ('Pacific/Yap', '" . $timestamp . "')");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `dw_servers` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `host` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `protocol` VARCHAR(5) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `port` INT(5) NOT NULL,
            `username` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `api_token` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `hash` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `verify_ssl` TINYINT(1) NOT NULL DEFAULT '1',
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `dw_accounts` INT(10) UNSIGNED NOT NULL,
            `dw_dns_zones` INT(10) UNSIGNED NOT NULL,
            `dw_dns_records` INT(10) UNSIGNED NOT NULL,
            `build_status` TINYINT(1) NOT NULL DEFAULT '0',
            `build_start_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `build_end_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `build_time` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `has_ever_been_built` TINYINT(1) NOT NULL DEFAULT '0',
            `build_status_overall` TINYINT(1) NOT NULL DEFAULT '0',
            `build_start_time_overall` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `build_end_time_overall` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `build_time_overall` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `has_ever_been_built_overall` TINYINT(1) NOT NULL DEFAULT '0',
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '" . $creation_type_id_manual . "',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `scheduler` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `slug` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `description` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `interval` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'Daily',
            `expression` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '0 7 * * *',
            `timezone` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'UTC',
            `last_run` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_duration` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `last_result` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `last_error` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NULL,
            `failures` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `failing_since` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_success` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `scheduled_for` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `retries` TINYINT(3) UNSIGNED NOT NULL DEFAULT '0',
            `attempt` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `attempt_started` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `next_run` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `sort_order` INT(4) NOT NULL DEFAULT '1',
            `is_running` TINYINT(1) NOT NULL DEFAULT '0',
            `active` TINYINT(1) NOT NULL DEFAULT '1',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
         ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, insert_time)
         VALUES
        (:temp_task_scheduler_one, 'Retrieves information for domains in the queue and adds them to DomainMOD.', 'Every 5 Minutes', '*/5 * * * *', 'domain-queue', '10', '0', '1', '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_one', $temp_task_scheduler_one, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, insert_time)
         VALUES
        (:temp_task_scheduler_two, 'Sends an email out to everyone who\'s subscribed, letting them know of upcoming Domain & SSL Certificate expirations.<BR><BR>Users can subscribe via their User Profile.<BR><BR>Administrators can set the FROM email address and the number of days in the future to display in the email via System Settings.', 'Daily', '0 0 * * *', 'expiration-email', '20', '0', '1', '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_two', $temp_task_scheduler_two, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, insert_time)
         VALUES
        (:temp_task_scheduler_three, 'Retrieves the current currency conversion rates and updates the entire system, which keeps all of the financial information in DomainMOD accurate and up-to-date.<BR><BR>Users can set their default currency via their User Profile.', 'Daily', '0 0 * * *', 'update-conversion-rates', '40', '0', '1', '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_three', $temp_task_scheduler_three, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, insert_time)
         VALUES
        (:temp_task_scheduler_four, '" . "<" . "em>Domains:" . "<" . "/em> Converts all domain entries to lowercase." . "<" . "BR>" . "<" . "BR> " . "<" . "em>TLDs:" . "<" . "/em> Updates all TLD entries in the database to ensure their accuracy." . "<" . "BR>" . "<" . "BR> " . "<" . "em>Segments:" . "<" . "/em> Compares the Segment data to the domain database and records the status of each domain. This keeps the Segment filtering data up-to-date and running smoothly." . "<" . "BR>" . "<" . "BR>" . "<" . "em>Fees:" . "<" . "/em> Cross-references the Domain, SSL Certificate, and fee tables, making sure that everything is accurate. It also deletes all unused fees.', 'Daily', '0 0 * * *', 'cleanup', '60', '0', '1', '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_four', $temp_task_scheduler_four, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, insert_time)
         VALUES
        (:temp_task_scheduler_five, 'Checks to see if there is a newer version of DomainMOD available to download.', 'Daily', '0 0 * * *', 'check-new-version', '80', '0', '1', '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_five', $temp_task_scheduler_five, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, insert_time)
         VALUES
        (:temp_task_scheduler_six, 'Rebuilds the Data Warehouse so that you have the most up-to-date information available.', 'Daily', '0 0 * * *', 'data-warehouse-build', '100', '0', '1', '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_six', $temp_task_scheduler_six, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, insert_time)
         VALUES
        (:temp_task_scheduler_seven, 'Reads the certificates of the sites in the SSL Queue and adds them to DomainMOD.', 'Every 5 Minutes', '*/5 * * * *', 'ssl-queue', '15', '0', '1', '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_seven', $temp_task_scheduler_seven, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, insert_time)
         VALUES
        (:temp_task_scheduler_eight, :temp_task_description_eight, 'Every 10 Minutes', '*/10 * * * *', 'watch-list', '130', '0', '1', '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_eight', $temp_task_scheduler_eight, PDO::PARAM_STR);
    $stmt->bindValue('temp_task_description_eight', DomainMOD\WatchList::TASK_DESCRIPTION, PDO::PARAM_STR);
    $stmt->execute();
    // The Refresh Domains task's schedule, one row per domain (DomainMOD\DomainRefresh::tableSql(), which a unit test
    // compares with this)
    $pdo->query("
        CREATE TABLE IF NOT EXISTS `domain_refresh_status` (
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `last_attempt` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_turn` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_success` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `next_due` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `hold_until` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `failures` SMALLINT(5) UNSIGNED NOT NULL DEFAULT '0',
            `last_source` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `last_result` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `public_next` TINYINT(1) NOT NULL DEFAULT '0',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY  (`domain_id`),
            KEY `next_due` (`next_due`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");

    // The Refresh SSL Certificates task's schedule, one row per certificate (DomainMOD\SslRefresh::tableSql(), which a
    // unit test compares with this)
    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_refresh_status` (
            `ssl_id` INT(10) UNSIGNED NOT NULL,
            `last_attempt` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_turn` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_success` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `next_due` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `hold_until` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `failures` SMALLINT(5) UNSIGNED NOT NULL DEFAULT '0',
            `last_result` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY  (`ssl_id`),
            KEY `next_due` (`next_due`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");

    // What Find Missing SSL Certificates last found for each domain (DomainMOD\SslFind::tableSql(), which a unit test
    // compares with this)
    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_find_status` (
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `last_check` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `next_due` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `hold_until` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_result` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY  (`domain_id`),
            KEY `next_due` (`next_due`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");

    // What Find Missing SSL Certificates last found for each subdomain (the same table the update creates with
    // DomainMOD\SslFind::subdomainTableSql())
    $pdo->query("
        CREATE TABLE IF NOT EXISTS `ssl_find_subdomain_status` (
            `subdomain_id` INT(10) UNSIGNED NOT NULL,
            `last_check` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `next_due` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `hold_until` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_result` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY  (`subdomain_id`),
            KEY `next_due` (`next_due`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");

    // Redirect checks: each redirect domain's latest check (DomainMOD\RedirectCheck::tableSql())
    $pdo->query(DomainMOD\RedirectCheck::tableSql());

    // The Sign-in Log (DomainMOD\SignInLog::tableSql()) and the sign-in limits (DomainMOD\SignInLimit::tableSql())
    $pdo->query(DomainMOD\SignInLog::tableSql());
    $pdo->query(DomainMOD\SignInLimit::tableSql());
    // The calendar feeds (DomainMOD\CalendarFeed::tableSql()), turned off until an administrator allows them
    $pdo->query(DomainMOD\CalendarFeed::tableSql());
    // The notification tables (DomainMOD\Notify::tableSql()), empty until someone adds a channel
    foreach (DomainMOD\Notify::tableSql() as $notify_table_sql) $pdo->query($notify_table_sql);
    // For Sale publishing's settings (DomainMOD\ForSalePublish::tableSql()), empty until an administrator sets it up
    $pdo->query(DomainMOD\ForSalePublish::tableSql());

    // Live DNS: each domain's last live name servers, addresses, and mail servers (DomainMOD\LiveDns::tableSql(), which a
    // unit test compares with this)
    $pdo->query("
        CREATE TABLE IF NOT EXISTS `domain_dns_check` (
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `domain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `checked_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `started_us` BIGINT(20) UNSIGNED NOT NULL DEFAULT '0',
            `result` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `ns_state` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'unknown',
            `ip_state` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'unknown',
            `list_state` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'failed',
            `name_servers` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `a` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `aaaa` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `www_a` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `www_aaaa` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `mx` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `seen_sets` VARCHAR(60) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `stale_sets` VARCHAR(60) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `truncated_sets` VARCHAR(60) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `retry_sets` VARCHAR(60) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `last_ok_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `first_set` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `ip_basis` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `history_ns` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `history_ips` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `history_seen` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            PRIMARY KEY  (`domain_id`),
            KEY `list_state` (`list_state`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");


    // Daily tasks follow the time zone chosen during installation (with its clock changes), and every task gets its
    // first run time.
    $schedule = new DomainMOD\Scheduler();
    $scheduler_timezone = $schedule->getZone($installation_timezone !== '' ? $installation_timezone : 'UTC')->getName();

    $stmt = $pdo->prepare("
        UPDATE scheduler
        SET `timezone` = :timezone
        WHERE `interval` = 'Daily'");
    $stmt->bindValue('timezone', $scheduler_timezone, PDO::PARAM_STR);
    $stmt->execute();

    $result = $pdo->query("
        SELECT id, expression, `timezone`
        FROM scheduler")->fetchAll();

    foreach ($result as $row) {

        $stmt = $pdo->prepare("
            UPDATE scheduler
            SET next_run = :next_run
            WHERE id = :id");
        $stmt->bindValue('next_run', $schedule->getNextRun($row->expression, $row->timezone), PDO::PARAM_STR);
        $stmt->bindValue('id', $row->id, PDO::PARAM_INT);
        $stmt->execute();

    }

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `api_registrars` (
            `id` TINYINT(3) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `req_account_username` TINYINT(1) NOT NULL DEFAULT '0',
            `req_account_password` TINYINT(1) NOT NULL DEFAULT '0',
            `req_account_id` TINYINT(1) NOT NULL DEFAULT '0',
            `req_reseller_id` TINYINT(1) NOT NULL DEFAULT '0',
            `req_api_app_name` TINYINT(1) NOT NULL DEFAULT '0',
            `req_api_key` TINYINT(1) NOT NULL DEFAULT '0',
            `req_api_secret` TINYINT(1) NOT NULL DEFAULT '0',
            `req_ip_address` TINYINT(1) NOT NULL DEFAULT '0',
            `lists_domains` TINYINT(1) NOT NULL DEFAULT '0',
            `ret_expiry_date` TINYINT(1) NOT NULL DEFAULT '0',
            `ret_dns_servers` TINYINT(1) NOT NULL DEFAULT '0',
            `ret_privacy_status` TINYINT(1) NOT NULL DEFAULT '0',
            `ret_autorenewal_status` TINYINT(1) NOT NULL DEFAULT '0',
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        INSERT INTO api_registrars
        (`name`, req_account_username, req_account_password, req_account_id, req_reseller_id, req_api_app_name,
         req_api_key, req_api_secret, req_ip_address, lists_domains, ret_expiry_date, ret_dns_servers,
         ret_privacy_status, ret_autorenewal_status, notes, insert_time)
         VALUES
        ('Above.com', '0', '0', '0', '0', '0', '1', '0', '0', '1', '1', '1', '1', '1', '', '" . $timestamp . "'),
        ('DNSimple', '0', '0', '0', '0', '0', '1', '0', '0', '1', '1', '1', '1', '1', '', '" . $timestamp . "'),
        ('DreamHost', '0', '0', '0', '0', '0', '1', '0', '0', '1', '1', '1', '0', '1', 'DreamHost does not currently allow the WHOIS privacy status of a domain to be retrieved via their API, so all domains added to the Domain Queue from a DreamHost account will have their WHOIS privacy status set to No by default.', '" . $timestamp . "'),
        ('Dynadot', '0', '0', '0', '0', '0', '1', '0', '1', '1', '1', '1', '1', '1', 'API Key and API Secret: both are under Tools -> API in your Dynadot account. The same API Key works for both of Dynadot\'s APIs, so keep a saved API Key as it is and add the API Secret to this registrar account. With an API Secret saved, DomainMOD tries Dynadot\'s current API first. Without one, it uses Dynadot\'s legacy API, which Dynadot plans to retire, so add the secret soon. If you restrict API access by IP address at Dynadot, add this server\'s IP address to the allowed list. If a large list of domains doesn\'t finish importing, set up your cron job to run cron.php with PHP\'s command-line version, or paste your domains into the <strong>Domains to add</strong> field.', '" . $timestamp . "'),
        ('eNom', '1', '1', '0', '0', '0', '0', '0', '0', '1', '1', '1', '1', '1', '', '" . $timestamp . "'),
        ('Fabulous', '1', '1', '0', '0', '0', '0', '0', '0', '1', '1', '1', '1', '1', '', '" . $timestamp . "'),
        ('Freenom', '1', '1', '0', '0', '0', '0', '0', '0', '1', '1', '1', '1', '1', 'Freenom currently only gives API access to reseller accounts.', '" . $timestamp . "'),
        ('Gandi', '0', '0', '0', '0', '0', '1', '0', '0', '1', '1', '1', '0', '1', 'Gandi does not currently allow the WHOIS privacy status of a domain to be retrieved via their API, so all domains added to the Domain Queue from a Gandi account will have their WHOIS privacy status set to No by default.', '" . $timestamp . "'),
        ('GoDaddy', '0', '0', '0', '0', '0', '1', '0', '0', '1', '1', '1', '1', '1', 'API Key: a Personal Access Token from developer.godaddy.com/personal-access-token with the domains.domain:read permission, and leave the API Secret blank. A classic API key and secret also still work until GoDaddy retires them. GoDaddy limits API access to accounts it considers eligible (at times only accounts with at least 10 domains or a Discount Domain Club membership), and if it refuses the requests, domains added to the Domain Queue stay at Pending.', '" . $timestamp . "'),
        ('Internet.bs', '0', '0', '0', '0', '0', '1', '1', '0', '1', '1', '1', '1', '1', '', '" . $timestamp . "'),
        ('Name.com', '1', '0', '0', '0', '0', '1', '0', '0', '1', '1', '1', '1', '1', '', '" . $timestamp . "'),
        ('NameBright', '1', '0', '0', '0', '1', '0', '1', '0', '1', '1', '1', '1', '1', '', '" . $timestamp . "'),
        ('Namecheap', '1', '0', '0', '0', '0', '1', '0', '1', '1', '1', '1', '1', '1', '', '" . $timestamp . "'),
        ('NameSilo', '0', '0', '0', '0', '0', '1', '0', '0', '1', '1', '1', '1', '1', 'NameSilo\'s domains have 6 possible statuses: Active, Expired (grace period), Expired (restore period), Expired (pending delete), Inactive, and Pending Outbound Transfer<BR><BR>When retrieving your list of domains via the API, <STRONG>Inactive</STRONG> domains are not returned.<BR><BR>When retrieving the details of a specific domain via the API, <STRONG>Inactive</STRONG> and <STRONG>Expired (pending delete)</STRONG> domains will not return any data.', '" . $timestamp . "'),
        ('OpenSRS', '1', '0', '0', '0', '0', '1', '0', '1', '1', '1', '1', '1', '1', '', '" . $timestamp . "'),
        ('OVH', '0', '0', '1', '0', '0', '1', '1', '0', '1', '1', '1', '1', '1', 'API Key: your OVH Application Key. API Secret: your Application Secret. Account ID: your Consumer Key. Create all three on the key page for your OVH region (Europe: https://eu.api.ovh.com/createToken/, Canada: https://ca.api.ovh.com/createToken/, US: https://api.us.ovhcloud.com/createToken/) with two read-only rights, GET /domain and GET /domain/*.', '" . $timestamp . "'),
        ('Porkbun', '0', '0', '0', '0', '0', '1', '1', '0', '1', '1', '1', '1', '1', 'When retrieving your list of domains from Porkbun, the current limit is 1,000 domains. If you have more than this you should export the full list of domains from Porkbun and paste it into the <strong>Domains to add</strong> field when adding domains via the Domain Queue.', '" . $timestamp . "'),
        ('ResellerClub', '0', '0', '0', '1', '0', '1', '0', '0', '0', '1', '1', '1', '0', 'ResellerClub does not allow users to retrieve a list of their domains via the API, nor do they return the Auto Renewal status when retrieving the details of a domain. All domains imported via the API will have their Auto Renewal status set to No by default.', '" . $timestamp . "'),
        ('SiteHost', '0', '0', '1', '0', '0', '1', '0', '0', '1', '1', '1', '1', '1', 'Account ID: your SiteHost Account ID, shown on your SiteHost invoices. API Key: a key from the SiteHost Control Panel (API module) with access to Domains (SRS). SiteHost prices are in NZD.', '" . $timestamp . "'),
        ('Cloudflare', '1', '0', '1', '0', '0', '1', '0', '0', '1', '1', '1', '1', '1', 'Username: your Cloudflare account email address (required with a Global API Key; with an API Token it can be any name for this account). Account ID: shown on your Cloudflare dashboard. API Key: an API Token with read access to Registrar domains and Zone Read access (for name servers), or your Global API Key.', '" . $timestamp . "'),
        ('Hostinger', '0', '0', '0', '0', '0', '1', '0', '0', '1', '1', '1', '1', '0', 'API Key: an API token from hPanel (Dev tools, API, API tokens). Hostinger API tokens have full access to your Hostinger account, so consider giving the token an expiry date. Hostinger does not return the Auto Renewal status when retrieving the details of a domain, so all domains imported via the API will have their Auto Renewal status set to No by default.', '" . $timestamp . "'),
        ('RDAP', '0', '0', '0', '0', '0', '0', '0', '0', '0', '1', '1', '0', '0', 'Domain details are looked up using RDAP, the public replacement for WHOIS, or WHOIS itself for domains RDAP doesn\'t cover. Neither one includes a domain\'s WHOIS privacy or auto renewal status, so both will be set to No. You can update them afterwards using the Bulk Updater.', '" . $timestamp . "')");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `goal_activity` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `type` VARCHAR(7) COLLATE utf8_unicode_ci NOT NULL DEFAULT 'unknown',
            `old_version` VARCHAR(10) COLLATE utf8_unicode_ci NOT NULL DEFAULT 'unknown',
            `new_version` VARCHAR(10) COLLATE utf8_unicode_ci NOT NULL DEFAULT 'unknown',
            `ip` VARCHAR(45) COLLATE utf8_unicode_ci NOT NULL DEFAULT 'unknown',
            `agent` LONGTEXT COLLATE utf8_unicode_ci NOT NULL,
            `language` VARCHAR(100) COLLATE utf8_unicode_ci NOT NULL DEFAULT 'unknown',
            `install_type` VARCHAR(12) COLLATE utf8_unicode_ci NOT NULL DEFAULT 'unknown',
            `files_writable` VARCHAR(7) COLLATE utf8_unicode_ci NOT NULL DEFAULT 'unknown',
            `new_activity` TINYINT(1) NOT NULL DEFAULT '1',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `log` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `area` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `level` VARCHAR(9) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `message` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `extra` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `url` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    // The Change History: one row per action, and one row per changed field (see DomainMOD\ChangeHistory)
    $pdo->query("
        CREATE TABLE IF NOT EXISTS `change_operations` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `source` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `action` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `user_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `username` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `note` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `note_code` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `item_count` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            KEY `insert_time` (`insert_time`),
            KEY `source_action` (`source`, `action`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    $pdo->query("
        CREATE TABLE IF NOT EXISTS `change_history` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `operation_id` INT(10) UNSIGNED NOT NULL,
            `item_type` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `item_id` INT(10) UNSIGNED NOT NULL,
            `item_name` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `change_type` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `field` VARCHAR(64) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `old_value` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `new_value` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `old_display` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `new_display` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `old_hash` CHAR(64) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `old_length` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `snapshot` MEDIUMTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `via` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `detail` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `source` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `user_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `changed_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `notified_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `operation_item` (`operation_id`, `item_type`, `item_id`, `field`, `change_type`),
            KEY `item` (`item_type`, `item_id`, `id`),
            KEY `item_life` (`item_type`, `item_id`, `change_type`, `id`),
            KEY `changed_time` (`changed_time`, `id`),
            KEY `source` (`source`, `changed_time`),
            KEY `user_id` (`user_id`, `changed_time`),
            KEY `field` (`field`, `changed_time`),
            KEY `notified_time` (`notified_time`, `id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    /*
     * Two indexes for the Change History's Item sort, one for each direction (ties newest first, see
     * ChangeHistoryList::orderSql()), only where the server honours descending index parts (MariaDB 10.8 and MySQL
     * 8.0 on), since an older one would keep two plain indexes that never serve the sort. They're optional: a
     * server set up with 4 KB pages can't hold a key this long, and the list sorts without them, so a failure here
     * is ignored.
     */
    $history_db = DomainMOD\Database::getInstance();
    if (version_compare($history_db->getDbVersion(), $history_db->getDbType() === 'MariaDB' ? '10.8' : '8.0', '>=')) {
        foreach (array("ADD KEY `item_name` (`item_name`, `changed_time` DESC, `operation_id` DESC)",
                     "ADD KEY `item_name_desc` (`item_name` DESC, `changed_time` DESC, `operation_id` DESC)") as $item_key) {
            try {
                $pdo->query("ALTER TABLE `change_history` " . $item_key);
            } catch (PDOException $e) {
            }
        }
    }

    // The Watch List (DomainMOD\WatchList::tableSql(), which a unit test compares with this)
    $pdo->query("
        CREATE TABLE IF NOT EXISTS `watch_domains` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `domain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `tld` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `reason` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'watch',
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `archived` TINYINT(1) NOT NULL DEFAULT '0',
            `last_status_read` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `has_baseline` TINYINT(1) NOT NULL DEFAULT '0',
            `moved_domain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `stage` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'unknown',
            `pending_stage` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `pending_source` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `pending_since` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '1',
            `statuses` VARCHAR(1000) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `expiry_date` DATE NOT NULL DEFAULT '1970-01-01',
            `registration_date` DATE NOT NULL DEFAULT '1970-01-01',
            `deletion_date` DATE NOT NULL DEFAULT '1970-01-01',
            `expiry_source` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `grace_base_expiry` DATE NOT NULL DEFAULT '1970-01-01',
            `grace_base_source` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `grace_open` TINYINT(1) NOT NULL DEFAULT '0',
            `registrar_name` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `registrar_iana_id` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `registrar_url` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `stage_since` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `stage_last_seen` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `prev_check` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `drop_from` DATE NOT NULL DEFAULT '1970-01-01',
            `drop_to` DATE NOT NULL DEFAULT '1970-01-01',
            `drop_basis` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `last_attempt` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_success` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `next_due` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `hold_until` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `failures` SMALLINT(5) UNSIGNED NOT NULL DEFAULT '0',
            `last_source` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `last_result` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `domain` (`domain`),
            KEY `next_due` (`next_due`),
            KEY `archived_stage` (`archived`, `stage`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");
    // Refresh Domains is on from 5.0.0, so a new install keeps its domains' details current without anyone having to find
    // the task first (Greg's choice, 2026-11-26). It sends each live domain name to its registrar's API or to the public
    // RDAP and WHOIS servers on a schedule, and an administrator can turn it off in the Task Scheduler.
    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, next_run, insert_time)
         VALUES
        (:temp_task_scheduler_ten, :temp_task_description_ten, 'Every 10 Minutes', '*/10 * * * *', 'domain-refresh', '120', '0', '1', :next_run, '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_ten', $temp_task_scheduler_ten, PDO::PARAM_STR);
    $stmt->bindValue('next_run', $schedule->getNextRun('*/10 * * * *', 'UTC'), PDO::PARAM_STR);
    $stmt->bindValue('temp_task_description_ten', DomainMOD\DomainRefresh::TASK_DESCRIPTION, PDO::PARAM_STR);
    $stmt->execute();
    // Refresh SSL Certificates is on, since it only reads the certificates' own sites, as the SSL Queue does
    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, next_run, insert_time)
         VALUES
        (:temp_task_scheduler_eleven, :temp_task_description_eleven, 'Every 10 Minutes', '*/10 * * * *', 'ssl-refresh', '125', '0', '1', :next_run, '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_eleven', $temp_task_scheduler_eleven, PDO::PARAM_STR);
    $stmt->bindValue('next_run', $schedule->getNextRun('*/10 * * * *', 'UTC'), PDO::PARAM_STR);
    $stmt->bindValue('temp_task_description_eleven', DomainMOD\SslRefresh::TASK_DESCRIPTION, PDO::PARAM_STR);
    $stmt->execute();
    // Find Missing SSL Certificates is off until an administrator turns it on, since it looks up every live domain's site
    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, next_run, insert_time)
         VALUES
        (:temp_task_scheduler_twelve, :temp_task_description_twelve, 'Every 10 Minutes', '*/10 * * * *', 'ssl-find', '128', '0', '0', :next_run, '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_twelve', $temp_task_scheduler_twelve, PDO::PARAM_STR);
    $stmt->bindValue('next_run', $schedule->getNextRun('*/10 * * * *', 'UTC'), PDO::PARAM_STR);
    $stmt->bindValue('temp_task_description_twelve', DomainMOD\SslFind::TASK_DESCRIPTION, PDO::PARAM_STR);
    $stmt->execute();
    // Check Redirects is on, since it only contacts the sites of domains set up as redirects (see DomainMOD\RedirectCheck)
    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, next_run, insert_time)
         VALUES
        (:temp_task_scheduler_thirteen, :temp_task_description_thirteen, 'Every 10 Minutes', '*/10 * * * *', 'redirect-check', '135', '0', '1', :next_run, '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_thirteen', $temp_task_scheduler_thirteen, PDO::PARAM_STR);
    $stmt->bindValue('next_run', $schedule->getNextRun('*/10 * * * *', 'UTC'), PDO::PARAM_STR);
    $stmt->bindValue('temp_task_description_thirteen', DomainMOD\RedirectCheck::TASK_DESCRIPTION, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, next_run, insert_time)
         VALUES
        (:temp_task_scheduler_fourteen, :temp_task_description_fourteen, 'Every 10 Minutes', '*/10 * * * *', 'notifications', '140', '0', '1', :next_run, '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_fourteen', $temp_task_scheduler_fourteen, PDO::PARAM_STR);
    $stmt->bindValue('next_run', $schedule->getNextRun('*/10 * * * *', 'UTC'), PDO::PARAM_STR);
    $stmt->bindValue('temp_task_description_fourteen', DomainMOD\Notify::TASK_DESCRIPTION, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare("
        INSERT INTO scheduler
        (`name`, description, `interval`, expression, slug, sort_order, is_running, active, next_run, insert_time)
         VALUES
        (:temp_task_scheduler_fifteen, :temp_task_description_fifteen, 'Every 10 Minutes', '*/10 * * * *', 'publish-for-sale', '145', '0', '1', :next_run, '" . $timestamp . "')");
    $stmt->bindValue('temp_task_scheduler_fifteen', $temp_task_scheduler_fifteen, PDO::PARAM_STR);
    $stmt->bindValue('next_run', $schedule->getNextRun('*/10 * * * *', 'UTC'), PDO::PARAM_STR);
    $stmt->bindValue('temp_task_description_fifteen', DomainMOD\ForSalePublish::TASK_DESCRIPTION, PDO::PARAM_STR);
    $stmt->execute();


    $pdo->query("
        CREATE TABLE IF NOT EXISTS `settings` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `full_url` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'http://',
            `db_version` VARCHAR(12) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `upgrade_available` TINYINT(1) NOT NULL DEFAULT '0',
            `latest_version` VARCHAR(12) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `latest_version_checked` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `cron_last_run` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `cron_raise_paused_until` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `email_address` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `default_category_domains` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_category_ssl` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_dns` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_host` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ip_address_domains` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ip_address_ssl` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_owner_domains` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_owner_ssl` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_registrar` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_registrar_account` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ssl_provider_account` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ssl_type` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ssl_provider` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_category_hosting` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_ip_address_hosting` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_owner_hosting` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_hosting_provider_account` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `default_hosting_type` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `expiration_days` INT(3) NOT NULL DEFAULT '60',
            `email_signature` INT(10) UNSIGNED NOT NULL DEFAULT '1',
            `currency_converter` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'fcra',
            `use_smtp` TINYINT(1) NOT NULL DEFAULT '0',
            `smtp_server` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `smtp_protocol` VARCHAR(3) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'tls',
            `smtp_port` VARCHAR(5) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '587',
            `smtp_email_address` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `smtp_username` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `smtp_password` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `debug_mode` TINYINT(1) NOT NULL DEFAULT '0',
            `local_php_log` TINYINT(1) NOT NULL DEFAULT '0',
            `two_factor_required` TINYINT(1) NOT NULL DEFAULT '0',
            `history_retention_months` INT(10) UNSIGNED NOT NULL DEFAULT '36',
            `use_watch_list` TINYINT(1) NOT NULL DEFAULT '1',
            `refresh_suggestion` TINYINT(1) NOT NULL DEFAULT '0',
            `ssl_find_suggestion` TINYINT(1) NOT NULL DEFAULT '0',
            `mfa_key_suggestion` TINYINT(1) NOT NULL DEFAULT '1',
            `dynadot_secret_suggestion` TINYINT(1) NOT NULL DEFAULT '1',
            `sign_in_log_days` INT(10) UNSIGNED NOT NULL DEFAULT '90',
            `sign_in_limit_key` CHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT '',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `current_key_fingerprint` VARCHAR(64) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `key_history` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `password_sign_in_admins_only` TINYINT(1) NOT NULL DEFAULT '0',
            `health_checks` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'renewal,lock,registry,dns,ssl,refresh,redirect',
            `for_sale_title` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `for_sale_intro` VARCHAR(1000) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `for_sale_contact` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `for_sale_language` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `record_renewals` TINYINT(1) NOT NULL DEFAULT '1',
            `allow_calendar_feeds` TINYINT(1) NOT NULL DEFAULT '0',
            `notify_fanout_batch` SMALLINT UNSIGNED NOT NULL DEFAULT '500',
            `notify_housekeeping_batch` SMALLINT UNSIGNED NOT NULL DEFAULT '5000',
            `notify_stuck_history_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `notify_stuck_attempts` TINYINT UNSIGNED NOT NULL DEFAULT '0',
            `notify_run_count` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");

    // The browser arrives here from the last install step, so cut the Referer back to the installation's root
    $referer = $_SERVER["HTTP_REFERER"] ?? '';
    $install_pos = strrpos($referer, '/install/');
    if ($install_pos !== false) {
        $full_url = substr($referer, 0, $install_pos);
    } else {
        // No Referer, so build it from the request, using a reverse proxy's forwarded scheme and host if it sent them
        $forwarded_proto = strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')[0]));
        $forwarded_host = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_HOST'] ?? '')[0]);
        if ($forwarded_proto == 'https' || $forwarded_proto == 'http') {
            $scheme = $forwarded_proto;
        } else {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        }
        $host = $forwarded_host != '' ? $forwarded_host : ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $full_url = $scheme . '://' . $host . $web_root;
    }
    // settings.full_url is VARCHAR(100)
    $full_url = substr($full_url, 0, 100);

    // The Change History's start marker, which turns recording on, written before the settings row that marks the
    // installation done, so an installed database always has it
    DomainMOD\ChangeHistory::writeStartMarker($pdo);

    /*
     * The key in use (see DomainMOD\KeyState): with a key set, its fingerprint and the history's first entry (and the
     * previous key's, as used), so the new install seals credentials with it from the first save. Without one, nothing is
     * recorded yet.
     */
    $key_state = array('current' => '', 'history' => DomainMOD\KeyState::emptyHistory());
    if (DomainMOD\SecretKey::isSet()) {
        $key_state['id'] = 0;
        DomainMOD\KeyState::recordCurrentIn($key_state, DomainMOD\SecretKey::fingerprintOf(DomainMOD\SecretKey::configured()));
    }

    $stmt = $pdo->prepare("
        INSERT INTO `settings`
        (`full_url`, `db_version`, `email_address`, `current_key_fingerprint`, `key_history`, `sign_in_limit_key`, `insert_time`)
        VALUES
        (:full_url, :software_version, :new_system_email, :current_key_fingerprint, :key_history, :sign_in_limit_key, :timestamp)");
    // The sign-in limits' keying secret (see DomainMOD\SignInLimit)
    $stmt->bindValue('sign_in_limit_key', bin2hex(random_bytes(32)), PDO::PARAM_STR);
    $stmt->bindValue('current_key_fingerprint', $key_state['current'], PDO::PARAM_STR);
    $stmt->bindValue('key_history', DomainMOD\KeyState::encodeHistory($key_state['history']), PDO::PARAM_STR);
    $stmt->bindValue('full_url', $full_url, PDO::PARAM_STR);
    $software_version = SOFTWARE_VERSION;
    $stmt->bindValue('software_version', $software_version, PDO::PARAM_STR);
    $stmt->bindValue('new_system_email', $_SESSION['new_system_email'], PDO::PARAM_STR);
    $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
    $stmt->execute();

    // Without this, the "DomainMOD is not yet installed" message will continue to display after installation. The header isn't displayed on the install file, which is when this normally unsets.
    unset($_SESSION['s_message_danger']);

    unset($_SESSION['new_system_email']);
    unset($_SESSION['s_installation_admin_first_name']);
    unset($_SESSION['s_installation_admin_last_name']);
    unset($_SESSION['s_installation_admin_username']);
    unset($_SESSION['s_installation_admin_email']);
    unset($_SESSION['s_installation_admin_hash']);
    unset($_SESSION['s_installation_reached']);
    unset($_SESSION['s_installation_mode']);

    $goal->installation();

    if ($pdo->InTransaction()) $pdo->commit();

    // A stable restore generation from the start (see DomainMOD\RestoreGeneration). Without a writable temp folder the
    // installation still finishes, and saving a subdomain asks for the folder to be made writable.
    DomainMOD\RestoreGeneration::write();

    $_SESSION['s_message_success'] = $_SESSION['s_message_success'] ?? '';
    $_SESSION['s_message_success'] .= sprintf(_('%s has been installed. Sign in with the administrator account you created.'), SOFTWARE_TITLE) . "<BR>";

    header("Location: ../");
    exit;

} catch (Exception $e) {

    if ($pdo->InTransaction()) $pdo->rollback();

    $log_message = 'Installation failed';
    $log_extra = array('Error' => $e);
    $log->emergency($log_message, $log_extra);

    $_SESSION['s_message_danger'] = $_SESSION['s_message_danger'] ?? '';
    $_SESSION['s_message_danger'] .= $log_message . '<BR>';

    throw $e;

}
