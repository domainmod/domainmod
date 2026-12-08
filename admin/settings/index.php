<?php
/**
 * /admin/settings/index.php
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
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-settings.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] == 'POST') $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/'); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

/*
 * "Require MFA for All Users", saved by its own form. TwoFactor::setRequired() checks the admin again in
 * the database (the session's admin and read-only flags are only loaded at sign-in). Never on the demo.
 */
$two_factor = new DomainMOD\TwoFactor();
$two_factor_available = $two_factor->isAvailableNow();
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['two_factor_form'] ?? '') === '1') {

    if (DEMO_INSTALLATION == true || !$two_factor_available) {

        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';

    } else {

        $two_factor_result = $two_factor->setRequired($_SESSION['s_user_id'], $_SESSION['s_stored_hash'] ?? '',
            $_SESSION['s_two_factor_stamp'] ?? '', (int) ($_POST['new_two_factor_required'] ?? 0) === 1, $_SESSION);

        if ($two_factor_result === 'ok') {
            $_SESSION['s_message_success'] .= _('The MFA setting was updated.') . '<BR>';
        } elseif ($two_factor_result === 'not_on') {
            $_SESSION['s_message_danger'] .= _('Turn on MFA for your own account (under Settings) before requiring it for everyone.') . '<BR>';
        } else {
            $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
        }

    }

    header("Location: index.php");
    exit;

}

/*
 * Password Sign-In (see .data/plans/SSO-PLAN.local.md, "For everyone"): Everyone, or Administrators Only, which applies
 * only while single sign-on is on and usable. Saved by its own form, in a transaction that locks the settings row, then
 * the provider's row, and checks the acting administrator again. Never on the demo.
 */
$sso_available = DomainMOD\Sso::isAvailableNow($pdo);
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['password_sign_in_form'] ?? '') === '1') {

    if (DEMO_INSTALLATION == true || !$sso_available) {

        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';

    } else {

        $new_admins_only = (int) ($_POST['new_password_sign_in_admins_only'] ?? 0) === 1 ? 1 : 0;
        $pdo->beginTransaction();
        try {
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
            list($sso_settings, $sso_provider) = DomainMOD\Sso::lockForAdmin($pdo);
            if (DomainMOD\Sso::actorProblem($pdo, $_SESSION, $sso_settings, $sso_provider) !== '') {
                $pdo->rollBack();
                $_SESSION['s_message_danger'] .= DomainMOD\LastAdministrator::actorMessage() . '<BR>';
            } else {
                $history_before = $history_op->capture('setting', array((int) $sso_settings['id']), array('password_sign_in_admins_only'));
                $stmt = $pdo->prepare("
                    UPDATE settings
                    SET password_sign_in_admins_only = :admins_only,
                        update_time = :update_time");
                $stmt->bindValue('admins_only', $new_admins_only, PDO::PARAM_INT);
                $stmt->bindValue('update_time', $time->stamp(), PDO::PARAM_STR);
                $stmt->execute();
                $history_op->compare($history_before);
                $history_op->finish();
                $pdo->commit();
                $_SESSION['s_message_success'] .= _('The Password Sign-In setting was updated.') . '<BR>';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

    }

    header("Location: index.php");
    exit;

}

/*
 * How long the Change History is kept, saved by its own form, and only once the database update has added the setting
 * (ChangeHistory::isAvailable()), so the page keeps working before then. 0 is Forever.
 */
$history_available = DomainMOD\ChangeHistory::isAvailable($pdo);
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['history_form'] ?? '') === '1') {

    $new_history_retention = filter_var($_POST['new_history_retention_months'] ?? '', FILTER_VALIDATE_INT);

    // The administrator and read-only flags as the database has them now, since a shorter setting lets the next System
    // Cleanup remove history for good, read with the user's row locked in the same transaction as the save, so access removed meanwhile counts
    $history_saved = false;
    if ($history_available && in_array($new_history_retention, DomainMOD\ChangeHistory::RETENTION_CHOICES, true)) {

        $pdo->beginTransaction();
        try {
            // One administration action, recorded in the Change History (administrators only)
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
            // The settings row lock first, before the user's row, the order every settings write takes (see
            // DomainMOD\KeyState)
            DomainMOD\KeyState::lock($pdo);
            $stmt = $pdo->prepare("
                SELECT admin, read_only
                FROM users
                WHERE id = :user_id
                  AND active = '1'
                FOR UPDATE");
            $stmt->bindValue('user_id', (int) $_SESSION['s_user_id'], PDO::PARAM_INT);
            $stmt->execute();
            $history_user = $stmt->fetch();
            $stmt->closeCursor();
            if ($history_user && (int) $history_user->admin === 1 && (int) $history_user->read_only === 0) {
                $history_before = $history_op->capture('setting', $pdo->query("SELECT id FROM settings FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN), array('history_retention_months'));
                $stmt = $pdo->prepare("
                    UPDATE settings
                    SET history_retention_months = :history_retention_months,
                        update_time = :update_time");
                $stmt->bindValue('history_retention_months', $new_history_retention, PDO::PARAM_INT);
                $stmt->bindValue('update_time', $time->stamp(), PDO::PARAM_STR);
                $stmt->execute();
                $history_op->compare($history_before);
                $history_saved = true;
            }
            $history_op->finish();
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollback();
            throw $e;
        }

    }

    if ($history_saved) {
        $_SESSION['s_message_success'] .= _('The Change History setting was updated.') . '<BR>';
    } else {
        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
    }

    header("Location: index.php");
    exit;

}

/*
 * How long the Sign-in Log is kept (DomainMOD\SignInLog), saved by its own form in the same shape as the Change History
 * setting's, once the database update has added the log, and never on the demo, which keeps no log
 */
$sign_in_log_available = DomainMOD\SignInLog::isAvailable($pdo) && DEMO_INSTALLATION != true;
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['sign_in_log_form'] ?? '') === '1') {

    $new_sign_in_log_days = filter_var($_POST['new_sign_in_log_days'] ?? '', FILTER_VALIDATE_INT);

    // The administrator and read-only flags as the database has them now, read with the user's row locked in the same
    // transaction as the save, since a shorter setting lets the next System Cleanup remove entries for good
    $sign_in_log_saved = false;
    if ($sign_in_log_available && in_array($new_sign_in_log_days, DomainMOD\SignInLog::RETENTION_CHOICES, true)) {

        $pdo->beginTransaction();
        try {
            // One administration action, recorded in the Change History (administrators only)
            $sign_in_log_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
            // The settings row lock first, before the user's row, the order every settings write takes (see
            // DomainMOD\KeyState)
            DomainMOD\KeyState::lock($pdo);
            $stmt = $pdo->prepare("
                SELECT admin, read_only
                FROM users
                WHERE id = :user_id
                  AND active = '1'
                FOR UPDATE");
            $stmt->bindValue('user_id', (int) $_SESSION['s_user_id'], PDO::PARAM_INT);
            $stmt->execute();
            $sign_in_log_user = $stmt->fetch();
            $stmt->closeCursor();
            if ($sign_in_log_user && (int) $sign_in_log_user->admin === 1 && (int) $sign_in_log_user->read_only === 0) {
                $sign_in_log_before = $sign_in_log_op->capture('setting', $pdo->query("SELECT id FROM settings FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN), array('sign_in_log_days'));
                $stmt = $pdo->prepare("
                    UPDATE settings
                    SET sign_in_log_days = :sign_in_log_days,
                        update_time = :update_time");
                $stmt->bindValue('sign_in_log_days', $new_sign_in_log_days, PDO::PARAM_INT);
                $stmt->bindValue('update_time', $time->stamp(), PDO::PARAM_STR);
                $stmt->execute();
                $sign_in_log_op->compare($sign_in_log_before);
                $sign_in_log_saved = true;
            }
            $sign_in_log_op->finish();
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollback();
            throw $e;
        }

    }

    if ($sign_in_log_saved) {
        $_SESSION['s_message_success'] .= _('The Sign-In Log setting was updated.') . '<BR>';
    } else {
        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
    }

    header("Location: index.php");
    exit;

}

/*
 * The Domain Health checks that count (DomainMOD\DomainHealth), saved by their own form as one setting, once the 5.01.0
 * database update has added it. An empty submission means every check off, never the defaults. Saved the same way as
 * the Watch List switch below, with the user's row rechecked under its lock, and recorded in the Change History.
 */
$health_available = DomainMOD\DomainHealth::isAvailable($pdo) && DEMO_INSTALLATION == false;
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['health_form'] ?? '') === '1') {

    $new_health_checks = array();
    foreach (DomainMOD\DomainHealth::CHECKS as $health_check) {
        if ((int) ($_POST['new_health_' . $health_check] ?? 0) === 1) $new_health_checks[] = $health_check;
    }
    $health_saved = false;
    if ($health_available) {

        $pdo->beginTransaction();
        try {
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
            DomainMOD\KeyState::lock($pdo);
            $stmt = $pdo->prepare("
                SELECT admin, read_only
                FROM users
                WHERE id = :user_id
                  AND active = '1'
                FOR UPDATE");
            $stmt->bindValue('user_id', (int) $_SESSION['s_user_id'], PDO::PARAM_INT);
            $stmt->execute();
            $health_user = $stmt->fetch();
            $stmt->closeCursor();
            if ($health_user && (int) $health_user->admin === 1 && (int) $health_user->read_only === 0) {
                $history_before = $history_op->capture('setting', $pdo->query("SELECT id FROM settings FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN), array('health_checks'));
                $stmt = $pdo->prepare("
                    UPDATE settings
                    SET health_checks = :health_checks,
                        update_time = :update_time");
                $stmt->bindValue('health_checks', implode(',', $new_health_checks), PDO::PARAM_STR);
                $stmt->bindValue('update_time', $time->stamp(), PDO::PARAM_STR);
                $stmt->execute();
                $history_op->compare($history_before);
                $health_saved = true;
            }
            $history_op->finish();
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollback();
            throw $e;
        }

    }

    if ($health_saved) {
        $_SESSION['s_message_success'] .= _('The Domain Health settings were updated.') . '<BR>';
    } else {
        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
    }

    header("Location: index.php");
    exit;

}

/*
 * "Use the Watch List", saved by its own form, once the database update has added the Watch List
 * (WatchList::isAvailable()). Off hides the Watch List and stops its checks, and keeps its entries (see
 * WatchList::isEnabled()). The administrator and read-only flags are read as the database has them now, with the user's
 * row locked in the same transaction as the save, as for the Change History setting. Never on the demo, where the
 * Watch List can't be changed either.
 */
$watch_available = DomainMOD\WatchList::isAvailable() && DEMO_INSTALLATION == false;
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['watch_form'] ?? '') === '1') {

    $new_use_watch_list = (int) ($_POST['new_use_watch_list'] ?? 0) === 1 ? 1 : 0;
    $watch_saved = false;
    if ($watch_available) {

        $pdo->beginTransaction();
        try {
            // One administration action, recorded in the Change History (administrators only)
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
            // The settings row lock first, before the user's row, the order every settings write takes (see
            // DomainMOD\KeyState)
            DomainMOD\KeyState::lock($pdo);
            $stmt = $pdo->prepare("
                SELECT admin, read_only
                FROM users
                WHERE id = :user_id
                  AND active = '1'
                FOR UPDATE");
            $stmt->bindValue('user_id', (int) $_SESSION['s_user_id'], PDO::PARAM_INT);
            $stmt->execute();
            $watch_user = $stmt->fetch();
            $stmt->closeCursor();
            if ($watch_user && (int) $watch_user->admin === 1 && (int) $watch_user->read_only === 0) {
                $history_before = $history_op->capture('setting', $pdo->query("SELECT id FROM settings FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN), array('use_watch_list'));
                $stmt = $pdo->prepare("
                    UPDATE settings
                    SET use_watch_list = :use_watch_list,
                        update_time = :update_time");
                $stmt->bindValue('use_watch_list', $new_use_watch_list, PDO::PARAM_INT);
                $stmt->bindValue('update_time', $time->stamp(), PDO::PARAM_STR);
                $stmt->execute();
                $history_op->compare($history_before);
                $watch_saved = true;
            }
            $history_op->finish();
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollback();
            throw $e;
        }

    }

    if ($watch_saved) {
        $_SESSION['s_message_success'] .= _('The Watch List setting was updated.') . '<BR>';
    } else {
        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
    }

    header("Location: index.php");
    exit;

}

/*
 * Whether users can have calendar feeds (see DomainMOD\CalendarFeed), saved by its own form, only once the database has
 * the feature, and never on the demo. One transaction starts the Change History, locks the settings row and the
 * provider's row, and goes ahead only when the acting administrator still passes every check, as the Password Sign-In
 * setting's save does. Turning feeds off deletes every feed in the same transaction, with one event for each owner, so
 * turning them back on never brings an old address back.
 */
$calendar_available = DomainMOD\CalendarFeed::isAvailable($pdo) && DEMO_INSTALLATION == false;
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['calendar_form'] ?? '') === '1') {

    if (!$calendar_available) {

        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';

    } else {

        $new_allow_calendar_feeds = (int) ($_POST['new_allow_calendar_feeds'] ?? 0) === 1 ? 1 : 0;
        $pdo->beginTransaction();
        try {
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
            list($calendar_settings, $calendar_provider) = DomainMOD\Sso::lockForAdmin($pdo);
            if (DomainMOD\Sso::actorProblem($pdo, $_SESSION, $calendar_settings, $calendar_provider) !== '') {
                $pdo->rollBack();
                $_SESSION['s_message_danger'] .= DomainMOD\LastAdministrator::actorMessage() . '<BR>';
            } else {
                $history_before = $history_op->capture('setting', array((int) $calendar_settings['id']), array('allow_calendar_feeds'));
                $stmt = $pdo->prepare("
                    UPDATE settings
                    SET allow_calendar_feeds = :allow_calendar_feeds,
                        update_time = :update_time");
                $stmt->bindValue('allow_calendar_feeds', $new_allow_calendar_feeds, PDO::PARAM_INT);
                $stmt->bindValue('update_time', $time->stamp(), PDO::PARAM_STR);
                $stmt->execute();
                $history_op->compare($history_before);
                $calendar_deleted = $new_allow_calendar_feeds === 0 ? DomainMOD\CalendarFeed::deleteAll($pdo, $history_op) : 0;
                $history_op->finish();
                $pdo->commit();
                $_SESSION['s_message_success'] .= _('The Calendar Feeds setting was updated.') . '<BR>';
                if ($calendar_deleted > 0) {
                    $_SESSION['s_message_success'] .= sprintf(ngettext('%s calendar feed was turned off.', '%s calendar feeds were turned off.', $calendar_deleted), number_format($calendar_deleted)) . '<BR>';
                }
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

    }

    header("Location: index.php");
    exit;

}

$new_full_url = isset($_POST['new_full_url']) ? $sanitize->text($_POST['new_full_url']) : '';
$new_email_address = isset($_POST['new_email_address']) ? $sanitize->text($_POST['new_email_address']) : '';
$new_expiration_days = (int) ($_POST['new_expiration_days'] ?? 0);
$new_email_signature = (int) ($_POST['new_email_signature'] ?? 0);
$new_currency_converter = isset($_POST['new_currency_converter']) ? $sanitize->text($_POST['new_currency_converter']) : '';
$new_use_smtp = (int) ($_POST['new_use_smtp'] ?? 0);
$new_smtp_server = isset($_POST['new_smtp_server']) ? $sanitize->text($_POST['new_smtp_server']) : '';
// TLS, SSL, or none (empty), for a server such as a local relay that has no encryption.
$new_smtp_protocol = in_array($_POST['new_smtp_protocol'] ?? '', array('tls', 'ssl', ''), true) ? ($_POST['new_smtp_protocol'] ?? '') : 'tls';
$new_smtp_port = (int) ($_POST['new_smtp_port'] ?? 0);
// The port as typed, checked as text (so 587.5 isn't read as 587), and shown again as typed after a failed save
$new_smtp_port_text = is_scalar($_POST['new_smtp_port'] ?? null) ? (string) $_POST['new_smtp_port'] : '';
$new_smtp_server_text = is_string($_POST['new_smtp_server'] ?? null) ? $_POST['new_smtp_server'] : '';
$new_smtp_email_address = isset($_POST['new_smtp_email_address']) ? $sanitize->text($_POST['new_smtp_email_address']) : '';
$new_smtp_username = isset($_POST['new_smtp_username']) ? $sanitize->text($_POST['new_smtp_username']) : '';
$new_smtp_password = isset($_POST['new_smtp_password']) ? $sanitize->text($_POST['new_smtp_password']) : '';
// A typed value wins over its Remove box, so the box only counts when nothing is typed (and a form shown again
// after a failed save doesn't tick it under a value that has to be typed again)
$new_smtp_password_remove = (int) ($_POST['new_smtp_password_remove'] ?? 0) === 1 && $new_smtp_password === '';
$new_debug_mode = (int) ($_POST['new_debug_mode'] ?? 0);
$new_local_php_log = (int) ($_POST['new_local_php_log'] ?? 0);
// Profit and Loss's "Tick 'Record Renewals' by Default" (see DomainMOD\DomainLedger), shown only while the ledger is
// there, and saved only from a form that showed it (it sends new_record_renewals_shown), so a form drawn without it
// never turns it off
$record_renewals_available = DomainMOD\DomainLedger::isAvailable($pdo);
$record_renewals_saved = $record_renewals_available && (int) ($_POST['new_record_renewals_shown'] ?? 0) === 1;
// (a form that didn't show it, sent back with an error, shows it as stored, never as unticked)
$new_record_renewals = $record_renewals_saved ? ((int) ($_POST['new_record_renewals'] ?? 0) === 1 ? 1 : 0)
    : ($record_renewals_available ? (int) $pdo->query("SELECT record_renewals FROM settings LIMIT 1")->fetchColumn() : 1);
// A username and password are never sent without encryption, so signing in needs TLS or SSL.
$smtp_sign_in_unencrypted = $new_smtp_protocol === '' && ($new_smtp_username !== '' || $new_smtp_password !== '');

/*
 * The SMTP server's checks (see DomainMOD\OutboundGuard), before the save starts, since a lookup can wait on DNS:
 * - The port's format, on every save: digits only, from 1 to 65535, or blank or 0 for 25. An unchanged port an earlier
 *   version saved out of range passes on a save where the address and port checks don't run.
 * - A new or changed server that isn't blank must be a single host (no list, protocol prefix, or port), whether SMTP is
 *   on or off. Clearing it is always allowed.
 * - The address and port checks run only when SMTP is on after the save and the server, the port, or the SMTP setting
 *   itself is changing. A server saved before 5.01.0 as a list (or with a prefix or port) and left unchanged is refused
 *   with private hosts blocked, and otherwise checked entry by entry, as sending does, so a list that sends today can
 *   still be saved.
 */
$smtp_ok = true;
$smtp_warning = '';
if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $saved_smtp = $pdo->query("
        SELECT use_smtp, smtp_server, smtp_port
        FROM settings
        ORDER BY id
        LIMIT 1")->fetch();
    $smtp_server_changed = !$saved_smtp || $new_smtp_server !== (string) $saved_smtp->smtp_server;
    $smtp_port_changed = !$saved_smtp || $new_smtp_port_text !== (string) $saved_smtp->smtp_port;
    $use_smtp_changed = !$saved_smtp || $new_use_smtp !== (int) $saved_smtp->use_smtp;
    // An unchanged server is judged without spaces around it, as sending trims it (a new one is checked as typed)
    if (!$smtp_server_changed) $new_smtp_server_text = trim($new_smtp_server_text);
    $smtp_checks_run = $new_use_smtp === 1 && $new_smtp_server_text !== ''
        && ($smtp_server_changed || $smtp_port_changed || $use_smtp_changed);
    $smtp_old_form = DomainMOD\Smtp::isOldForm($new_smtp_server_text);
    $smtp_port = DomainMOD\OutboundGuard::portFromText($new_smtp_port_text, true);

    if (($smtp_port_changed || $smtp_checks_run) && $smtp_port === null) {
        $form->addFieldError('new_smtp_port', _('Enter a port from 1 to 65535, or leave it blank for port 25.'));
        $smtp_ok = false;
    }

    if ($smtp_checks_run && DomainMOD\OutboundGuard::settings()['ranges_error'] !== '') {

        // The guard's configuration comes first, so a problem on this server isn't reported as the field's
        $_SESSION['s_message_danger'] .= sprintf(_("%s can't check destinations right now because of a problem on this server. See System Information, or PHP's error log, for the reason."), SOFTWARE_TITLE) . '<BR>';
        $smtp_ok = false;

    } elseif ($new_smtp_server_text !== '' && $smtp_old_form && ($smtp_server_changed || ($smtp_checks_run && DomainMOD\OutboundGuard::blocksPrivate()))) {

        $form->addFieldError('new_smtp_server', _('Enter a single host name or IP address. Use the separate fields for the protocol and port.'));
        $smtp_ok = false;

    } elseif ($smtp_checks_run && $smtp_old_form) {

        // An unchanged list: saved when at least one entry can be used, as sending skips the others
        $smtp_usable = false;
        foreach (DomainMOD\Smtp::entries($new_smtp_server_text, $new_smtp_port_text) as $smtp_entry) {
            if (!$smtp_entry['valid']) continue;
            // An entry that takes the port field's port, when that isn't valid, is checked on its host alone, so only the
            // port's own error shows for it
            $smtp_entry_port = ($smtp_entry['port'] >= 1 && $smtp_entry['port'] <= 65535) ? $smtp_entry['port']
                : DomainMOD\OutboundGuard::hostOnlyPort($smtp_entry['host'], DomainMOD\OutboundGuard::ADMIN_SMTP);
            $smtp_destination = DomainMOD\OutboundGuard::check($smtp_entry['host'], $smtp_entry_port, DomainMOD\OutboundGuard::ADMIN_SMTP);
            $smtp_unresolved = in_array($smtp_destination->reason, array('no_dns', 'timeout'), true);
            if ($smtp_destination->allowed || $smtp_unresolved) $smtp_usable = true;
            if ($smtp_unresolved) $smtp_warning = sprintf(_("%s couldn't look up this host name. The setting was saved, but check the host name before it's used."), SOFTWARE_TITLE);
        }
        if (!$smtp_usable) {
            $form->addFieldError('new_smtp_server', _("This destination isn't allowed. Enter a different host name or IP address."));
            $smtp_ok = false;
        }

    } elseif ($smtp_checks_run) {

        // Checked even when the port isn't valid (on the host alone), so a refused address shows beside the port's error
        $smtp_check = DomainMOD\OutboundGuard::saveCheck($new_smtp_server_text, $smtp_port, DomainMOD\OutboundGuard::ADMIN_SMTP, 255);
        if ($smtp_check['host_error'] !== '') $form->addFieldError('new_smtp_server', $smtp_check['host_error']);
        if ($smtp_check['port_error'] !== '') $form->addFieldError('new_smtp_port', $smtp_check['port_error']);
        if ($smtp_check['page_error'] !== '') $_SESSION['s_message_danger'] .= $smtp_check['page_error'] . '<BR>';
        $smtp_ok = $smtp_ok && $smtp_check['host_error'] === '' && $smtp_check['port_error'] === '' && $smtp_check['page_error'] === '';
        // The host as it was checked (lowercase ASCII, any trailing dot kept), which has no character to escape
        if ($smtp_ok) $new_smtp_server = $smtp_check['host'];
        $smtp_warning = $smtp_check['warning'];

    } elseif ($new_smtp_server_text !== '' && $smtp_server_changed && !$smtp_old_form) {

        // Saved in the same normalized form the checks store, held to the column's length
        list($smtp_host_problem, $smtp_host) = DomainMOD\OutboundGuard::normalizeHost($new_smtp_server_text, true);
        if ($smtp_host_problem !== '') {
            // not a host name or IP address at all (such as one with a path in it), which couldn't be turned on later
            $form->addFieldError('new_smtp_server', _('Enter a single host name or IP address. Use the separate fields for the protocol and port.'));
            $smtp_ok = false;
        } elseif (strlen($smtp_host) > 255) {
            $smtp_host_max = 255;
            // TRANSLATORS: %d is a number of characters
            $form->addFieldError('new_smtp_server', sprintf(ngettext('Enter a host name of at most %d character.', 'Enter a host name of at most %d characters.', $smtp_host_max),
                $smtp_host_max));
            $smtp_ok = false;
        } else {
            $new_smtp_server = $smtp_host;
        }

    }

}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $new_email_address != '' && $new_full_url != '' && $new_expiration_days !== 0 &&
    !$smtp_sign_in_unencrypted && $smtp_ok) {

    // An empty SMTP Password field keeps the saved password, so the column is only set when one is typed or its
    // Remove box is ticked
    $smtp_password_to_store = DomainMOD\Form::savedSecretToStore($new_smtp_password, $new_smtp_password_remove);
    $smtp_password_column = $smtp_password_to_store !== null ? 'smtp_password = :new_smtp_password,' : '';

    // The save and its Change History action (administrators only) commit together. The SMTP password is a secret,
    // recorded as changed only (see DomainMOD\ChangeHistory::SECRET), and sealed with the settings row's id under the
    // settings lock (see DomainMOD\CredentialWriter).
    $pdo->beginTransaction();
    try {

        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
        $credential_writer = DomainMOD\KeyState::writer($pdo);
        if ($smtp_password_to_store !== null) {
            $smtp_password_to_store = $credential_writer->store('settings', 'smtp_password', $credential_writer->state['id'], $smtp_password_to_store);
        }
        $history_before = $history_op->capture('setting', $pdo->query("SELECT id FROM settings FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN),
            array_merge(array('full_url', 'email_address', 'use_smtp', 'smtp_server', 'smtp_protocol', 'smtp_port', 'smtp_email_address',
                'smtp_username', 'smtp_password', 'expiration_days', 'email_signature', 'currency_converter', 'debug_mode',
                'local_php_log'), $record_renewals_saved ? array('record_renewals') : array()));

        $stmt = $pdo->prepare("
            UPDATE settings
            SET full_url = :new_full_url,
                email_address = :new_email_address,
                use_smtp = :new_use_smtp,
                smtp_server = :new_smtp_server,
                smtp_protocol = :new_smtp_protocol,
                smtp_port = :new_smtp_port,
                smtp_email_address = :new_smtp_email_address,
                smtp_username = :new_smtp_username,
                " . $smtp_password_column . "
                expiration_days = :new_expiration_days,
                email_signature = :new_email_signature,
                currency_converter = :new_currency_converter,
                debug_mode = :new_debug_mode,
                local_php_log = :new_local_php_log,
                " . ($record_renewals_saved ? "record_renewals = :new_record_renewals,
                " : "") . "update_time = :timestamp");
        $stmt->bindValue('new_full_url', $new_full_url, PDO::PARAM_STR);
        $stmt->bindValue('new_email_address', $new_email_address, PDO::PARAM_STR);
        $stmt->bindValue('new_use_smtp', $new_use_smtp, PDO::PARAM_INT);
        $stmt->bindValue('new_smtp_server', $new_smtp_server, PDO::PARAM_STR);
        $stmt->bindValue('new_smtp_protocol', $new_smtp_protocol, PDO::PARAM_STR);
        $stmt->bindValue('new_smtp_port', $new_smtp_port, PDO::PARAM_INT);
        $stmt->bindValue('new_smtp_email_address', $new_smtp_email_address, PDO::PARAM_STR);
        $stmt->bindValue('new_smtp_username', $new_smtp_username, PDO::PARAM_STR);
        if ($smtp_password_to_store !== null) $stmt->bindValue('new_smtp_password', $smtp_password_to_store, PDO::PARAM_STR);
        $stmt->bindValue('new_expiration_days', $new_expiration_days, PDO::PARAM_INT);
        $stmt->bindValue('new_email_signature', $new_email_signature, PDO::PARAM_INT);
        $stmt->bindValue('new_currency_converter', $new_currency_converter, PDO::PARAM_STR);
        $stmt->bindValue('new_debug_mode', $new_debug_mode, PDO::PARAM_INT);
        $stmt->bindValue('new_local_php_log', $new_local_php_log, PDO::PARAM_INT);
        if ($record_renewals_saved) $stmt->bindValue('new_record_renewals', $new_record_renewals, PDO::PARAM_INT);
        $timestamp = $time->stamp();
        $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
        $stmt->execute();

        $history_op->compare($history_before);
        $history_op->finish();
        $pdo->commit();

    } catch (DomainMOD\CredentialSaveException $e) {

        // An SMTP password that couldn't be stored: nothing is saved
        if ($pdo->inTransaction()) $pdo->rollback();
        $_SESSION['s_message_danger'] .= htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
        header("Location: index.php");
        exit;

    } catch (Exception $e) {

        if ($pdo->inTransaction()) $pdo->rollback();
        (new DomainMOD\Log('/admin/settings/index.php'))->critical('Unable to update the System Settings', array('Error' => $e));
        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= _('Unable to update the System Settings') . '<BR>';
        throw $e;

    }

    // The session and the message only after the commit, so a failed save leaves them as the database is
    $_SESSION['s_system_full_url'] = $new_full_url;
    $_SESSION['s_system_email_address'] = $new_email_address;
    $_SESSION['s_system_expiration_days'] = $new_expiration_days;
    $_SESSION['s_system_email_signature'] = $new_email_signature;
    $_SESSION['s_system_currency_converter'] = $new_currency_converter;
    $_SESSION['s_system_local_php_log'] = $new_local_php_log;

    $_SESSION['s_message_success'] .= _('The System Settings were updated.') . '<BR>';
    if ($smtp_warning !== '') $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . $smtp_warning . '<BR>';

    header("Location: index.php");
    exit;

} else {

    if ($_SERVER['REQUEST_METHOD'] == 'POST') {

        if ($new_full_url == "") $form->addFieldError('new_full_url', sprintf(_('Enter the full URL of your %s installation'), SOFTWARE_TITLE));
        if ($new_email_address == "") $form->addFieldError('new_email_address', _('Enter the system email address'));
        if ($new_expiration_days == "") $form->addFieldError('new_expiration_days', _('Enter the number of days to display in expiration emails'));
        if ($smtp_sign_in_unencrypted) $form->addFieldError('new_smtp_username', _('Choose TLS or SSL to sign in to the SMTP server, or leave the username and password blank.'));
        // A typed password isn't put back in the field, so it has to be typed again
        if ($new_smtp_password !== '' && !$smtp_sign_in_unencrypted) $form->addFieldError('new_smtp_password', _('Enter the new value again'));
        if ($new_smtp_password !== '' && $smtp_sign_in_unencrypted) $form->addFieldError('new_smtp_password', _('Choose TLS or SSL and enter the new value again, or leave it blank.'));
        // The port is shown again as typed (the field escapes it)
        $new_smtp_port = $new_smtp_port_text;

    } else {

        $stmt = $pdo->prepare("
            SELECT full_url, email_address, use_smtp, smtp_server, smtp_protocol, smtp_port, smtp_email_address,
                smtp_username, expiration_days, email_signature, currency_converter, debug_mode,
                local_php_log
            FROM settings");
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if ($result) {

            $new_full_url = $result->full_url;
            $new_email_address = $result->email_address;
            $new_use_smtp = $result->use_smtp;
            $new_smtp_server = $result->smtp_server;
            $new_smtp_protocol = $result->smtp_protocol;
            $new_smtp_port = $result->smtp_port;
            $new_smtp_email_address = $result->smtp_email_address;
            $new_smtp_username = $result->smtp_username;
            $new_expiration_days = $result->expiration_days;
            $new_email_signature = $result->email_signature;
            $new_currency_converter = $result->currency_converter;
            $new_debug_mode = $result->debug_mode;
            $new_local_php_log = $result->local_php_log;
            $new_record_renewals = $record_renewals_available ? (int) $pdo->query("SELECT record_renewals FROM settings LIMIT 1")->fetchColumn() : 1;

        }

    }
}

// Whether an SMTP password is saved, for the note under the field (the field itself never shows it), and whether it can
// be read with this installation's key (see DomainMOD\SecretBox)
$saved_smtp_row = $pdo->query("
    SELECT id, smtp_password
    FROM settings
    ORDER BY id
    LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$saved_smtp_password = DomainMOD\SecretBox::open($saved_smtp_row ? (string) $saved_smtp_row['smtp_password'] : '',
    DomainMOD\SecretBox::context('settings', 'smtp_password', $saved_smtp_row ? (int) $saved_smtp_row['id'] : 0));
$has_saved_smtp_password = !$saved_smtp_password->isEmpty();
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php
echo $form->showFormTop('');
echo $form->showInputText('new_full_url', sprintf(_('Full %s URL'), SOFTWARE_TITLE) . ' (100)', sprintf(_('Enter the full URL of your %s installation, excluding the trailing slash (Example: http://example.com/domainmod)'), SOFTWARE_TITLE), $unsanitize->text($new_full_url), '100', '', '1', '', '');
echo $form->showInputText('new_email_address', _('System Email Address') . ' (100)', sprintf(_('This should be a valid email address that is monitored by the %s System Administrator. It will be used in various system locations, such as the REPLY-TO address for emails sent by %s.'), SOFTWARE_TITLE, SOFTWARE_TITLE), $unsanitize->text($new_email_address), '100', '', '1', '', '');
echo $form->showInputText('new_expiration_days', _('Expiration Days to Display'), sprintf(_("The number of days ahead that expiration emails cover, and that the Dashboard's %s table shows beside 7 and 30 days."), _('Coming Up')), $new_expiration_days, '3', '', '1', '', '');
echo $form->showDropdownTop('new_email_signature', _('Email Signature'), _("Every email sent by the system (new account notices, expiration emails, etc.) includes a signature with a user's full name and email address. Use the menu below to choose whose signature appears."), '1', '');
$result = $pdo->query("
    SELECT id, `first_name`, `last_name`
    FROM users
    ORDER BY first_name, last_name")->fetchAll();

foreach ($result as $row) {

    echo $form->showDropdownOption($row->id, $row->first_name . ' ' . $row->last_name, $_SESSION['s_system_email_signature']);

}
echo $form->showDropdownBottom('');
echo $form->showDropdownTop('new_currency_converter', _('Currency Converter'), _("Although it doesn't happen often, sometimes currency converters can experience downtime. If this happens, and your conversions aren't working properly, try a different source."), '', '');
echo $form->showDropdownOption('fcra', _('Free Currency Rates API'), $new_currency_converter);
echo $form->showDropdownBottom('');

echo $form->showSwitch(_('Debugging Mode') . '', sprintf(_("Unless you're having problems with %s and support has asked you to turn this on, you should leave it turned off."), SOFTWARE_TITLE), 'new_debug_mode', $new_debug_mode, '<div class="mb-3">', '</div>');

echo $form->showSwitch(_('Local PHP Log') . '',
    _('This allows you to log PHP errors in a local file called domainmod.log, instead of recording them in the main PHP log.') . '<BR>' .
    '<strong>' . _('Warning') . ':</strong> ' . sprintf(_("Only enable this feature temporarily for troubleshooting, and if you're asked to by %s support."), SOFTWARE_TITLE) .
    ' ' . sprintf(_('Leaving it enabled all the time will cause logged errors to be visible to everyone who knows the URL to your %s installation, which could allow them to compromise your system.'), SOFTWARE_TITLE), 'new_local_php_log', $new_local_php_log, '<div class="mb-3">', '</div>');

// Profit and Loss: whether the Bulk Updater's "Record These Renewals in Profit and Loss" tick box starts ticked
if ($record_renewals_available) {
    echo $form->showSwitch(_("Tick 'Record Renewals' by Default"), _("Whether the Bulk Updater's Renew Domains actions start with 'Record These Renewals in Profit and Loss' ticked."), 'new_record_renewals', $new_record_renewals, '<div class="mb-3">', '</div>');
    echo $form->showInputHidden('new_record_renewals_shown', '1');
}

// The SMTP settings in their own card, always open, with the switch that turns them on first
ob_start();
echo $form->showSwitch(_('Use SMTP Server') . '?', sprintf(_("If the instance of PHP running on your %s server isn't configured to send mail, you can use an external SMTP server to send system emails."), SOFTWARE_TITLE), 'new_use_smtp', $new_use_smtp, '<div class="domainmod-span-all mb-3">', '</div>');
echo $form->showInputText('new_smtp_server', _('SMTP Server') . ' (255)', _('If you plan on using an external SMTP server, enter the server name here.'), $unsanitize->text($new_smtp_server), '100', '', '', '', '');
echo $form->showRadioTop(_('SMTP Server Protocol'), sprintf(_('Choose %s only for a server that has no encryption and needs no sign-in, such as a local relay.'), _('None')), '');
echo $form->showRadioOption('new_smtp_protocol', 'tls', _('TLS'), $new_smtp_protocol, '', '');
echo $form->showRadioOption('new_smtp_protocol', 'ssl', _('SSL'), $new_smtp_protocol, '', '');
echo $form->showRadioOption('new_smtp_protocol', '', _('None'), $new_smtp_protocol, '', '');
echo $form->showRadioBottom('');
echo $form->showInputText('new_smtp_port', _('SMTP Server Port') . ' (5)', '', $new_smtp_port, '5', '', '', '', '');
echo $form->showInputText('new_smtp_email_address', _('SMTP Email Address') . ' (100)', '', $unsanitize->text($new_smtp_email_address), '100', '', '', '', '');
echo $form->showInputText('new_smtp_username', _('SMTP Username') . ' (100)', _('This is usually the same as the SMTP Email Address.') . ' ' . _('Leave it blank if your SMTP server doesn\'t need you to sign in.'), $unsanitize->text($new_smtp_username), '100', '', '', '', '');
echo $form->showSavedPassword('new_smtp_password', _('SMTP Password') . ' (255)', $has_saved_smtp_password, '255', $new_smtp_password_remove, '', $saved_smtp_password->isUnreadable());
echo $layout->formSection(_('SMTP Server Settings'), 'smtp', ob_get_clean());

echo $form->showSubmitButton(_('Update System Settings'), '', '');
echo $form->showFormBottom('');

// Two-factor sign-in: the "require" setting, and the MFA key's status, from the same buckets as the MFA Key page
// (see DomainMOD\SecretKey), which shows its details
if ($two_factor_available && DEMO_INSTALLATION == false) {

    $two_factor_admin = $two_factor->getState($_SESSION['s_user_id']);
    try {
        $mfa_key_status = DomainMOD\SecretKey::overallStatusHtml($pdo, DomainMOD\SecretKey::counts($pdo));
    } catch (Throwable $e) {
        $mfa_key_status = htmlspecialchars(_("Couldn't be checked"), ENT_QUOTES, 'UTF-8');
    }
    ob_start();
    // Only while the database still has this user as an administrator (see System::authFlags()), like the MFA Key page
    if ($system->authFlags()['admin'] === 1) {
        echo '<div class="domainmod-span-all"><dl class="domainmod-facts"><dt>' . _('MFA Key') . '</dt><dd>' . $mfa_key_status . '</dd></dl></div>';
        echo '<p class="domainmod-span-all">' . sprintf(_('%sAdministration -> MFA Key%s shows the MFA key\'s details.'), '<a href="' . WEB_ROOT . '/admin/mfa-key/">', '</a>') . '</p>';
    }
    echo '<p class="domainmod-span-all">' . _('The MFA key encrypts MFA secrets and saved credentials. Until a value is encrypted, a database backup includes it as it is. While a key is in use, Encrypt Saved Credentials on Administration -> Cleanup (or the daily System Cleanup) encrypts both kinds of value saved without it, and each MFA secret is also encrypted the next time its user enters a correct code from their authenticator app.') . '</p>';
    echo $form->showInputHidden('two_factor_form', '1');
    echo $form->showSwitch(_('Require MFA for All Users'), _('Until users turn on MFA for their own account, they can only change their password and set up MFA. You need MFA on for your own account first. It applies to password sign-ins only, since a single sign-on provider handles its own MFA.'), 'new_two_factor_required', (int) ($two_factor_admin['required'] ?? 0), '<div class="domainmod-span-all mb-3">', '</div>');
    // Its own form, set apart from System Settings above, with its button under its card like that form's
    echo '<div class="mt-5">' . $form->showFormTop('') . $layout->formSection(_('Set Up MFA'), 'two-factor', ob_get_clean())
        . $form->showSubmitButton(_('Update MFA Setting'), '', '') . $form->showFormBottom('') . '</div>';

}

// Password Sign-In (see above)
if ($sso_available && DEMO_INSTALLATION == false) {

    $sso_settings_now = DomainMOD\Sso::settings($pdo);
    ob_start();
    echo $form->showInputHidden('password_sign_in_form', '1');
    echo $form->showRadioTop(_('Password Sign-In'), sprintf(_('Administrators Only has no effect unless single sign-on is on and working (see %sAdministration -> Single Sign-On%s). Users then sign in through the provider, and administrators can still sign in with a password and MFA.'), '<a href="' . WEB_ROOT . '/admin/sso/">', '</a>'), '<div class="domainmod-span-all mb-3">');
    echo $form->showRadioOption('new_password_sign_in_admins_only', '0', _('Everyone'), (string) (int) ($sso_settings_now['password_sign_in_admins_only'] ?? 0), '', '');
    echo $form->showRadioOption('new_password_sign_in_admins_only', '1', _('Administrators Only'), (string) (int) ($sso_settings_now['password_sign_in_admins_only'] ?? 0), '', '');
    echo $form->showRadioBottom('</div>');
    echo '<div class="mt-5">' . $form->showFormTop('') . $layout->formSection(_('Password Sign-In'), 'password-sign-in', ob_get_clean())
        . $form->showSubmitButton(_('Update Password Sign-In Setting'), '', '') . $form->showFormBottom('') . '</div>';

}

// How long the Change History is kept (see above)
if ($history_available) {

    $history_retention = DomainMOD\ChangeHistory::retentionMonths($pdo);
    ob_start();
    echo $form->showInputHidden('history_form', '1');
    echo $form->showDropdownTop('new_history_retention_months', _('Keep change history for'), _('Older changes are removed by the daily System Cleanup task. A shorter time keeps backups smaller.'), '', '<div class="domainmod-span-all mb-3">');
    foreach (DomainMOD\ChangeHistory::RETENTION_CHOICES as $retention_months) {
        $retention_label = $retention_months === 0 ? _('Forever')
            : sprintf(ngettext('%s Year', '%s Years', $retention_months / 12), $retention_months / 12);
        echo $form->showDropdownOption($retention_months, $retention_label, $history_retention);
    }
    echo $form->showDropdownBottom('</div>');
    echo '<div class="mt-5">' . $form->showFormTop('') . $layout->formSection(_('Change History'), 'change-history', ob_get_clean())
        . $form->showSubmitButton(_('Update Change History Setting'), '', '') . $form->showFormBottom('') . '</div>';

}

// How long the Sign-in Log is kept (see above)
if ($sign_in_log_available) {

    $sign_in_log_days = DomainMOD\SignInLog::retentionDays($pdo);
    ob_start();
    echo $form->showInputHidden('sign_in_log_form', '1');
    echo $form->showDropdownTop('new_sign_in_log_days', _('Keep the sign-in log for'), _('Older entries are removed by the daily System Cleanup task.'), '', '<div class="domainmod-span-all mb-3">');
    foreach (DomainMOD\SignInLog::RETENTION_CHOICES as $retention_days) {
        echo $form->showDropdownOption($retention_days, DomainMOD\SignInLog::retentionLabel($retention_days), $sign_in_log_days);
    }
    echo $form->showDropdownBottom('</div>');
    echo '<div class="mt-5">' . $form->showFormTop('') . $layout->formSection(_('Sign-In Log'), 'sign-in-log', ob_get_clean())
        . $form->showSubmitButton(_('Update Sign-In Log Setting'), '', '') . $form->showFormBottom('') . '</div>';

}

// The Domain Health checks that count (see above)
if ($health_available) {

    ob_start();
    echo $form->showInputHidden('health_form', '1');
    echo '<p class="domainmod-span-all">' . _("Choose which checks count toward each domain's health on the Domains list, the domain's page, and the Dashboard. A check that's turned off doesn't count toward any domain's health.") . '</p>';
    $health_enabled = DomainMOD\DomainHealth::enabledChecks($pdo, true);
    foreach (DomainMOD\DomainHealth::checkNames() as $health_check => $health_name) {
        echo $form->showSwitch($health_name, '', 'new_health_' . $health_check, in_array($health_check, $health_enabled, true) ? 1 : 0, '<div class="domainmod-span-all mb-3">', '</div>');
    }
    echo '<div class="mt-5">' . $form->showFormTop('') . $layout->formSection(_('Domain Health'), 'domain-health', ob_get_clean())
        . $form->showSubmitButton(_('Update Domain Health Settings'), '', '') . $form->showFormBottom('') . '</div>';

}

// Whether the Watch List is in use (see above)
if ($watch_available) {

    ob_start();
    echo $form->showInputHidden('watch_form', '1');
    echo $form->showSwitch(_('Use the Watch List'), _('Turn this off to hide the Watch List from every user and stop its checks. Your watched domains are kept, so turning it back on brings everything back.'), 'new_use_watch_list', DomainMOD\WatchList::isEnabled() ? 1 : 0, '<div class="domainmod-span-all mb-3">', '</div>');
    echo '<div class="mt-5">' . $form->showFormTop('') . $layout->formSection(_('Watch List'), 'watch-list', ob_get_clean())
        . $form->showSubmitButton(_('Update Watch List Setting'), '', '') . $form->showFormBottom('') . '</div>';

}

// Whether users can have calendar feeds (see above)
if ($calendar_available) {

    ob_start();
    echo $form->showInputHidden('calendar_form', '1');
    echo $form->showSwitch(_('Allow calendar feeds'), _("Let each user subscribe to renewal dates from their calendar app with a private address. Anyone with a user's address can read their renewals, and calendar services keep a copy. Turning this off turns every user's feed off, and their addresses stop working for good: after it's turned on again, each user has to turn their feed on again to get a new address."), 'new_allow_calendar_feeds', DomainMOD\CalendarFeed::isAllowed($pdo) ? 1 : 0, '<div class="domainmod-span-all mb-3">', '</div>');
    echo '<div class="mt-5">' . $form->showFormTop('') . $layout->formSection(_('Calendar Feeds'), 'calendar-feeds', ob_get_clean())
        . $form->showSubmitButton(_('Update Calendar Feeds Setting'), '', '') . $form->showFormBottom('') . '</div>';

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
