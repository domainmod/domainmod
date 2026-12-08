<?php
/**
 * /checks.php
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
require_once __DIR__ . '/_includes/start-session.inc.php';
require_once __DIR__ . '/_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

// A sign-in's response is ended early with its length (see DomainMOD\System::finishResponse()), so it's never compressed
ini_set('zlib.output_compression', '0');

/*
 * The restore lock (see _includes/restore-gate.inc.php), taken before anything reads the database. Every sign-in
 * comes through here, and only an upgrade request takes the lock exclusively: it's recognised without the database, by
 * its posted upgrade action (Upgrade Database posts u=1, see DomainMOD\Notice::upgradeBody()) and its security token
 * checked against the session (not the session's administrator flag, which this page sets only after the upgrade, on a
 * fresh sign-in), and the sign-in and live administrator checks below then run under the lock. Everything else takes it
 * shared, as any page does. The upgrade below reads the same posted action, so it never runs under the shared lock.
 */
$upgrade_request = DomainMOD\Form::postedAction('u') && ($_SESSION['s_is_logged_in'] ?? 0) == 1 && (new DomainMOD\Csrf())->isValid();
if ($upgrade_request) {
    // The session is let go while the lock is waited for, so a restore in another tab that needs this session to send
    // its answer (Backup & Restore, see there) never waits on this request while it waits on the restore
    session_write_close();
    $upgrade_lock_problem = DomainMOD\RestoreLock::forUpgrade(true);
    @session_start();
    if ($upgrade_lock_problem !== '') domainmod_restore_refuse($upgrade_lock_problem);
} else {
    domainmod_restore_gate();
}

$deeb = DomainMOD\Database::getInstance();
$goal = new DomainMOD\Goal();
$log = new DomainMOD\Log('/checks.php');
$login = new DomainMOD\Login();
$maint = new DomainMOD\Maintenance();
$system = new DomainMOD\System();
$time = new DomainMOD\Time();
$upgrade = new DomainMOD\Upgrade();
$currency = new DomainMOD\Currency();
$custom_field = new DomainMOD\CustomField();
$user = new DomainMOD\User();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$legacy_temp_files = $system->removeLegacyTempFiles();

$_SESSION['s_running_login_checks'] = '1';

// Following a link never runs an action, so only Upgrade Database's POST approves the upgrade, never u=1 in an address
$upgrade_approved = DomainMOD\Form::postedAction('u') ? '1' : '';

/*
 * If the database and software versions are different and the user hasn't already approved the upgrade, send them to
 * notice.php and ask the user to confirm the upgrade
 *
 * If the database and software versions are different and the user HAS approved the upgrade, perform the upgrade
 *
 * Only an administrator who isn't read-only can run the upgrade. Anyone else is always sent to notice.php, which asks
 * them to have an administrator run it, even if they ask for the upgrade directly.
 */
$_SESSION['s_system_db_version'] = $_SESSION['s_system_db_version'] ?? '';
// An upgrade request decides from the database's own version, read under the upgrade's lock, never the version the
// session cached at sign-in, and refreshes the cached one from it
if ($upgrade_request) $_SESSION['s_system_db_version'] = (string) $system->getDbVersion();
$upgrade_waiting = $_SESSION['s_system_db_version'] !== SOFTWARE_VERSION;
if ($upgrade_waiting && $upgrade_approved == '1') {

    $notice = new DomainMOD\Notice();
    if (!$notice->userCanRunUpgrade($_SESSION['s_user_id'] ?? 0)) $upgrade_approved = '';

}

// An upgrade request that won't upgrade (nothing is waiting, or this user can't run it) lets go of the exclusive lock
// and starts again as an ordinary sign-in check, under the shared lock like any page, so it never holds other requests
// up, and everything it then reads (the session's check included) comes after any restore that ran in between
if ($upgrade_request && !($upgrade_waiting && $upgrade_approved == '1')) {
    domainmod_restore_unlock();
    header('Location: ' . WEB_ROOT . '/checks.php');
    exit;
}

if ($upgrade_waiting && $upgrade_approved != '1') {

    // The notice is shown in the user's language, which is otherwise loaded with the rest of their settings below
    $login->loadUserLanguage($_SESSION['s_user_id'] ?? 0);

    header("Location: notice.php?a=u");
    exit;

} elseif ($upgrade_waiting && $upgrade_approved == '1') {

    // Approving the upgrade changes the database, so the "Upgrade Database" button posts the security token.
    $csrf = new DomainMOD\Csrf();
    $csrf->check('notice.php?a=u');

    $timestamp = $time->stamp();
    require_once DIR_INC . '/update.inc.php';

}

// Load User Info
$result = $login->getUserInfo($_SESSION['s_user_id']);
$_SESSION['s_first_name'] = $result->first_name;
$_SESSION['s_last_name'] = $result->last_name;
$_SESSION['s_email_address'] = $result->email_address;
$_SESSION['s_is_new_password'] = $result->new_password;
$_SESSION['s_number_of_logins'] = $result->number_of_logins;
$login->setPermissions($result);
// The sign-in before this one, for the user menu (DomainMOD\UserMenu::lastSignIn()), kept once per sign-in before
// it's replaced below
if (($_SESSION['s_last_login_recorded'] ?? 0) !== 1) $_SESSION['s_previous_login'] = $result->last_login;

// Tell admins about any sensitive files from an older version that couldn't be deleted automatically
if (!empty($legacy_temp_files) && ($_SESSION['s_is_admin'] ?? 0) === 1) {

    $_SESSION['s_message_danger'] = $_SESSION['s_message_danger'] ?? '';
    $_SESSION['s_message_danger'] .= $system->getLegacyTempFilesWarning($legacy_temp_files) . '<BR>';

}

// Load System Settings
$result = $login->getSystemSettings();
$_SESSION['s_system_full_url'] = $result->full_url;
$_SESSION['s_system_upgrade_available'] = $result->upgrade_available;
$_SESSION['s_system_email_address'] = $result->email_address;
$_SESSION['s_system_default_category_domains'] = $result->default_category_domains;
$_SESSION['s_system_default_category_ssl'] = $result->default_category_ssl;
$_SESSION['s_system_default_dns'] = $result->default_dns;
$_SESSION['s_system_default_host'] = $result->default_host;
$_SESSION['s_system_default_ip_address_domains'] = $result->default_ip_address_domains;
$_SESSION['s_system_default_ip_address_ssl'] = $result->default_ip_address_ssl;
$_SESSION['s_system_default_owner_domains'] = $result->default_owner_domains;
$_SESSION['s_system_default_owner_ssl'] = $result->default_owner_ssl;
$_SESSION['s_system_default_registrar'] = $result->default_registrar;
$_SESSION['s_system_default_registrar_account'] = $result->default_registrar_account;
$_SESSION['s_system_default_ssl_provider_account'] = $result->default_ssl_provider_account;
$_SESSION['s_system_default_ssl_type'] = $result->default_ssl_type;
$_SESSION['s_system_default_ssl_provider'] = $result->default_ssl_provider;
// The hosting defaults come with the 4.27.0 database update (DomainMOD\Hosting), and are 0 (none) until then
$_SESSION['s_system_default_category_hosting'] = $result->default_category_hosting ?? '0';
$_SESSION['s_system_default_ip_address_hosting'] = $result->default_ip_address_hosting ?? '0';
$_SESSION['s_system_default_owner_hosting'] = $result->default_owner_hosting ?? '0';
$_SESSION['s_system_default_hosting_provider_account'] = $result->default_hosting_provider_account ?? '0';
$_SESSION['s_system_default_hosting_type'] = $result->default_hosting_type ?? '0';
$_SESSION['s_system_expiration_days'] = $result->expiration_days;
$_SESSION['s_system_email_signature'] = $result->email_signature;
$_SESSION['s_system_currency_converter'] = $result->currency_converter;
$_SESSION['s_system_local_php_log'] = $result->local_php_log;

// Load User Settings
$result = $login->getUserSettings($_SESSION['s_user_id']);
$_SESSION['s_default_language'] = $result->default_language;
$_SESSION['s_default_language_name'] = $result->language_name;
// init.inc.php set up gettext before the user's language was known, so it's switched here, and this sign-in's own
// messages (such as the password change and MFA notices) are in the user's language
if ($_SESSION['s_default_language'] != DEFAULT_LANGUAGE) {
    putenv('LANG=' . $_SESSION['s_default_language']);
    putenv('LC_ALL=' . $_SESSION['s_default_language']);
    setlocale(LC_ALL, $_SESSION['s_default_language']);
}
$_SESSION['s_default_currency'] = $result->default_currency;
$_SESSION['s_default_timezone'] = $result->default_timezone;
$_SESSION['s_expiration_emails'] = $result->expiration_emails;
$_SESSION['s_default_category_domains'] = $result->default_category_domains;
$_SESSION['s_default_category_ssl'] = $result->default_category_ssl;
$_SESSION['s_default_dns'] = $result->default_dns;
$_SESSION['s_default_host'] = $result->default_host;
$_SESSION['s_default_ip_address_domains'] = $result->default_ip_address_domains;
$_SESSION['s_default_ip_address_ssl'] = $result->default_ip_address_ssl;
$_SESSION['s_default_owner_domains'] = $result->default_owner_domains;
$_SESSION['s_default_owner_ssl'] = $result->default_owner_ssl;
$_SESSION['s_default_registrar'] = $result->default_registrar;
$_SESSION['s_default_registrar_account'] = $result->default_registrar_account;
$_SESSION['s_default_ssl_provider_account'] = $result->default_ssl_provider_account;
$_SESSION['s_default_ssl_type'] = $result->default_ssl_type;
$_SESSION['s_default_ssl_provider'] = $result->default_ssl_provider;
// The hosting settings come with the 4.27.0 database update (DomainMOD\Hosting), and are their defaults until then
$_SESSION['s_default_category_hosting'] = $result->default_category_hosting ?? '0';
$_SESSION['s_default_ip_address_hosting'] = $result->default_ip_address_hosting ?? '0';
$_SESSION['s_default_owner_hosting'] = $result->default_owner_hosting ?? '0';
$_SESSION['s_default_hosting_provider_account'] = $result->default_hosting_provider_account ?? '0';
$_SESSION['s_default_hosting_type'] = $result->default_hosting_type ?? '0';
$_SESSION['s_number_of_domains'] = $result->number_of_domains;
$_SESSION['s_number_of_ssl_certs'] = $result->number_of_ssl_certs;
$_SESSION['s_number_of_hosting_services'] = $result->number_of_hosting_services ?? '50';
$_SESSION['s_display_domain_owner'] = $result->display_domain_owner;
// The Transfer Lock column (DomainMOD\DomainStatus) comes with the 4.27.0 database update, and is off until then
$_SESSION['s_display_domain_lock'] = $result->display_domain_lock ?? '0';
// The Live DNS column (DomainMOD\LiveDns) comes with the 4.27.0 database update too, and is off until then
$_SESSION['s_display_domain_live_dns'] = $result->display_domain_live_dns ?? '0';
$_SESSION['s_display_domain_health'] = $result->display_domain_health ?? '0';
// The for-sale columns (DomainMOD\DomainInvesting) come with the 5.01.0 database update, and are off until then
$_SESSION['s_display_domain_for_sale'] = $result->display_domain_for_sale ?? '0';
$_SESSION['s_display_domain_asking_price'] = $result->display_domain_asking_price ?? '0';
$_SESSION['s_display_domain_min_offer'] = $result->display_domain_min_offer ?? '0';
$_SESSION['s_display_domain_listed_on'] = $result->display_domain_listed_on ?? '0';
// The offers log's columns (DomainMOD\DomainOffers) come with the 5.01.0 database update too, and are off until then
$_SESSION['s_display_domain_offers'] = $result->display_domain_offers ?? '0';
$_SESSION['s_display_domain_highest_offer'] = $result->display_domain_highest_offer ?? '0';
$_SESSION['s_display_domain_latest_offer'] = $result->display_domain_latest_offer ?? '0';
// Renew or Drop's Renewal Decision column (DomainMOD\RenewalDecision) comes with its database update, and is off until then
$_SESSION['s_display_domain_renewal_decision'] = $result->display_domain_renewal_decision ?? '0';
$_SESSION['s_display_domain_registrar'] = $result->display_domain_registrar;
$_SESSION['s_display_domain_account'] = $result->display_domain_account;
$_SESSION['s_display_domain_expiry_date'] = $result->display_domain_expiry_date;
$_SESSION['s_display_domain_category'] = $result->display_domain_category;
$_SESSION['s_display_domain_dns'] = $result->display_domain_dns;
$_SESSION['s_display_domain_host'] = $result->display_domain_host;
$_SESSION['s_display_domain_ip'] = $result->display_domain_ip;
$_SESSION['s_display_domain_tld'] = $result->display_domain_tld;
$_SESSION['s_display_domain_fee'] = $result->display_domain_fee;
$_SESSION['s_display_ssl_owner'] = $result->display_ssl_owner;
$_SESSION['s_display_ssl_provider'] = $result->display_ssl_provider;
$_SESSION['s_display_ssl_account'] = $result->display_ssl_account;
$_SESSION['s_display_ssl_domain'] = $result->display_ssl_domain;
$_SESSION['s_display_ssl_type'] = $result->display_ssl_type;
$_SESSION['s_display_ssl_ip'] = $result->display_ssl_ip;
$_SESSION['s_display_ssl_category'] = $result->display_ssl_category;
$_SESSION['s_display_ssl_expiry_date'] = $result->display_ssl_expiry_date;
// The Order Expiry column (DomainMOD\SslOrderDate) comes with the 5.01.0 database update, and is off until then
$_SESSION['s_display_ssl_order_expiry_date'] = $result->display_ssl_order_expiry_date ?? '0';
$_SESSION['s_display_ssl_fee'] = $result->display_ssl_fee;
$_SESSION['s_display_hosting_owner'] = $result->display_hosting_owner ?? '1';
$_SESSION['s_display_hosting_provider'] = $result->display_hosting_provider ?? '0';
$_SESSION['s_display_hosting_account'] = $result->display_hosting_account ?? '1';
$_SESSION['s_display_hosting_type'] = $result->display_hosting_type ?? '1';
$_SESSION['s_display_hosting_expiry_date'] = $result->display_hosting_expiry_date ?? '1';
$_SESSION['s_display_hosting_ip'] = $result->display_hosting_ip ?? '0';
$_SESSION['s_display_hosting_category'] = $result->display_hosting_category ?? '0';
$_SESSION['s_display_hosting_fee'] = $result->display_hosting_fee ?? '1';
$_SESSION['s_display_inactive_assets'] = $result->display_inactive_assets;
$_SESSION['s_display_dw_intro_page'] = $result->display_dw_intro_page;
$_SESSION['s_dark_mode'] = (int) $result->dark_mode;
// Read on its own, since the database update that adds it can come after this code (shown when it can't be read)
$_SESSION['s_display_getting_started'] = $user->getGettingStartedDisplay($_SESSION['s_user_id']) ?? 1;

// Load Custom Domain Field Data
$_SESSION['s_cdf_data'] = $custom_field->getCDFData();

// Load Custom SSL Field Data
$_SESSION['s_csf_data'] = $custom_field->getCSFData();

// Load Custom Hosting Field Data (none before the database update adds the hosting tables)
$_SESSION['s_chf_data'] = $custom_field->getCHFData();

// Load Currency Info
list($_SESSION['s_default_currency_name'], $_SESSION['s_default_currency_symbol'],
    $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space'])
    = $currency->getCurrencyInfo($_SESSION['s_default_currency']);

// Check to see if there are any domain lists or domains in the queue
$queue = new DomainMOD\DomainQueue();
$queue->checkListQueue();
$queue->checkDomainQueue();

// Check whether the SSL Queue has any rows (read only once the database update has added the table)
$ssl_queue = new DomainMOD\SslQueue();
$ssl_queue->checkSslQueue();

// Check for existing Domain, SSL, and hosting assets
$system->checkExistingAssets();

unset($_SESSION['s_installation_mode']);
// The installer's answers are only for the installer and the first sign-in after it, so its language can't outlast
// that sign-in (see init.inc.php)
unset($_SESSION['s_installation_language'], $_SESSION['s_installation_currency'],
    $_SESSION['s_installation_timezone']);

// Once per sign-in, as a user sent to Change Password (or another sign-in step) comes back through here afterwards
if (($_SESSION['s_last_login_recorded'] ?? 0) !== 1) {

    $login->setLastLogin($_SESSION['s_user_id']);
    $_SESSION['s_last_login_recorded'] = 1;

}

$_SESSION['s_version_error'] = $_SESSION['s_version_error'] ?? 0;
if ($_SESSION['s_version_error'] != '1') {

    // Log installation and upgrade activity
    $goal->remote();

    // Notify if there's a new version available for download
    if ($_SESSION['s_system_upgrade_available'] == '1') {

        if ($_SESSION['s_is_admin'] === 1) {

            $_SESSION['s_message_info'] = $_SESSION['s_message_info'] ?? '';
            $_SESSION['s_message_info'] .= $system->getUpgradeMessage() . '<BR>';

        }

    }

    $queryB = new DomainMOD\QueryBuild();

    /*
     * The missing-fee flags. They read the fee tables too (a fee_id whose fee is gone counts as missing), so a fee table
     * that a restore which stopped part-way left out (see RestoreRecovery::feeCleanup(), which skips that section) only
     * leaves its flag at 0, instead of stopping the sign-in.
     */
    $_SESSION['s_missing_domain_fees'] = '0';
    $_SESSION['s_missing_ssl_fees'] = '0';
    $_SESSION['s_missing_hosting_fees'] = '0';
    try {

        // Check for missing domain fees
        $sql = $queryB->missingFees('domains');
        $_SESSION['s_missing_domain_fees'] = $system->checkForRows($sql);

        // Check for missing ssl fees
        $sql = $queryB->missingFees('ssl_certs');
        $_SESSION['s_missing_ssl_fees'] = $system->checkForRows($sql);

        // Check for missing hosting fees (only once the database update has added the hosting tables)
        if (DomainMOD\Hosting::isAvailable()) {
            $sql = (new DomainMOD\QueryBuild())->missingFees('hosting_services');
            $_SESSION['s_missing_hosting_fees'] = $system->checkForRows($sql);
        }

    } catch (PDOException $e) {

        // PHP's error log, which works without the log table too
        error_log('DomainMOD: unable to check for missing fees at sign-in: ' . $e->getMessage());

    }

    // If it's a new password ask the user to change it
    // (a single sign-on session's steps all belong to password sign-in, see below)
    if ($_SESSION['s_is_new_password'] == 1 && !DomainMOD\Sso::isSsoSession($_SESSION)) {

        $_SESSION['s_message_danger'] = $_SESSION['s_message_danger'] ?? '';
        $_SESSION['s_message_danger'] .= _('Your password should be changed for security purposes.') . '<BR>';
        header("Location: settings/security/");
        exit;

    }

}

/*
 * The sign-in steps still to do, in order: Change Password (if the version check above skipped it), then two-factor
 * setup or replacing a secret that can't be decrypted, then confirming the recovery codes. Each page comes back here
 * while s_running_login_checks is set. System::authCheck() keeps every other page closed until they're done.
 */
$two_factor = new DomainMOD\TwoFactor();
// The pair row a finished password sign-in writes after the response (see below), or null
$pair_write = null;
if ($two_factor->isAvailableNow() && !DomainMOD\Sso::isSsoSession($_SESSION)) {

    $sign_in_steps = $two_factor->pendingSteps($two_factor->getState($_SESSION['s_user_id']));

    /*
     * A password sign-in that has no steps left finishes here, once: its account and this request's address get a pair
     * row (see DomainMOD\SignInLimit::writePair()), so the account gets past a lock on that address. The marker is taken
     * out of the session now, and the row is written after the response.
     */
    if ($sign_in_steps === array() && !empty($_SESSION['s_sign_in_pair_pending'])) {
        $pair_write = array('user_id' => (int) $_SESSION['s_user_id'], 'ip' => DomainMOD\SignInLog::clientIp(),
            'generation' => (string) ($_SESSION['s_sign_in_generation'] ?? ''));
        unset($_SESSION['s_sign_in_pair_pending']);
    }

    /*
     * A password session with nothing left to do proves the account's password sign-in (users.password_proven, see
     * .data/plans/SSO-PLAN.local.md, "Break-glass"), on its first visit here, when the sign-in itself couldn't (a step
     * was pending then): bookkeeping, in a write with the same locks and checks as the sign-in's (the settings row, the
     * provider's row with a locking read, then the user's), only while the account still has the session's password
     * hash and MFA stamp and may still sign in with a password.
     */
    if ($sign_in_steps === array() && DomainMOD\Sso::hasUserColumn($pdo, 'password_proven') && ($_SESSION['s_password_proven'] ?? 0) !== 1) {
        try {
            $pdo->beginTransaction();
            $proven_lock = DomainMOD\Sso::lockForPassword($pdo, $_SESSION['s_user_id']);
            $proven_state = $two_factor->getState($_SESSION['s_user_id']);
            if ($proven_lock['refused'] === '' && is_array($proven_state)
                && hash_equals((string) $proven_state['password'], (string) ($_SESSION['s_stored_hash'] ?? ''))
                && hash_equals((string) $proven_state['stamp'], (string) ($_SESSION['s_two_factor_stamp'] ?? ''))) {
                $stmt = $pdo->prepare("
                    UPDATE users
                    SET password_proven = '1'
                    WHERE id = :user_id
                      AND password_proven = '0'");
                $stmt->bindValue('user_id', (int) $_SESSION['s_user_id'], PDO::PARAM_INT);
                $stmt->execute();
                $_SESSION['s_password_proven'] = 1;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    if (in_array('password', $sign_in_steps, true)) {

        $_SESSION['s_message_danger'] = $_SESSION['s_message_danger'] ?? '';
        $_SESSION['s_message_danger'] .= _('Your password should be changed for security purposes.') . '<BR>';
        header("Location: settings/security/");
        exit;

    } elseif ($sign_in_steps !== array()) {

        // "Require MFA for All Users" is on, and this user hasn't set it up yet
        if (in_array('setup', $sign_in_steps, true)) {

            $_SESSION['s_message_danger'] = $_SESSION['s_message_danger'] ?? '';
            $_SESSION['s_message_danger'] .= _('An administrator requires MFA, so please set it up before continuing.') . '<BR>';

        }

        header("Location: settings/security/");
        exit;

    }

}

// Check GitHub to see if a newer version is available, only while the Check For New Version task is on, so turning it
// off stops the calls to GitHub (the saved answer still shows the upgrade notice)
if ($system->versionCheckIsOn()) $system->checkVersion(SOFTWARE_VERSION);

unset($_SESSION['s_running_login_checks']);

if (isset($_SESSION['s_user_redirect'])) {

    // Never with a security token, so a link that sent a signed-out user to an action can't run it once they sign in.
    $csrf = new DomainMOD\Csrf();
    $temp_redirect = $csrf->removeToken($_SESSION['s_user_redirect']);
    unset($_SESSION['s_user_redirect']);

    header('Location: ' . $temp_redirect);

} else {

    header('Location: dashboard/');

}

/*
 * The pair row, after the response. The browser opens the next page at once, so the restore lock (shared, or exclusive
 * after an upgrade) is let go of first, then taken again through the lock file only, and the row is written only when
 * that's held with no restore flag and the generation the session signed in under is still the current one (a restore
 * in between could give the id to another account).
 */
if ($pair_write !== null) {
    domainmod_restore_unlock();
    DomainMOD\System::finishResponse();
    if (domainmod_restore_relock_file_only() && DomainMOD\SignInLog::generationUnchanged($pair_write['generation'])) {
        DomainMOD\SignInLimit::writePair($pdo, $pair_write['user_id'], $pair_write['ip']);
    }
}
exit;
