<?php
/**
 * /admin/users/edit.php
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
$log = new DomainMOD\Log('/admin/users/edit.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$currency = new DomainMOD\Currency();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();
$language = new DomainMOD\Language();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-users-edit.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$uid = (int) ($_GET['uid'] ?? 0);
// A refused user goes back to this page, since the Referer can be missing or another site's
if ($_SERVER['REQUEST_METHOD'] == 'POST') $system->readOnlyCheck(WEB_ROOT . '/admin/users/edit.php?uid=' . $uid); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

$new_first_name = isset($_POST['new_first_name']) ? $sanitize->text($_POST['new_first_name']) : '';
$new_last_name = isset($_POST['new_last_name']) ? $sanitize->text($_POST['new_last_name']) : '';
$new_username = isset($_POST['new_username']) ? $sanitize->text($_POST['new_username']) : '';
$original_username = isset($_POST['original_username']) ? $sanitize->text($_POST['original_username']) : '';
$new_email_address = isset($_POST['new_email_address']) ? $sanitize->text($_POST['new_email_address']) : '';
$new_language = is_string($_POST['new_language'] ?? null) ? $_POST['new_language'] : '';
$new_currency = isset($_POST['new_currency']) ? $sanitize->text($_POST['new_currency']) : '';
$new_timezone = isset($_POST['new_timezone']) ? $sanitize->text($_POST['new_timezone']) : '';
$new_expiration_emails = (int) ($_POST['new_expiration_emails'] ?? 0);
// The switches are 1 or 0, never another number, so a crafted value can't slip past the checks on turning one on or off
$new_is_admin = (int) ($_POST['new_is_admin'] ?? 0) === 1 ? 1 : 0;
$new_read_only = (int) ($_POST['new_read_only'] ?? 0) === 1 ? 1 : 0;
$new_is_active = (int) ($_POST['new_is_active'] ?? 0) === 1 ? 1 : 0;
$new_uid = (int) ($_POST['new_uid'] ?? 0);

if ($new_uid === 0) $new_uid = $uid;

$stmt = $pdo->prepare("
    SELECT username
    FROM users
    WHERE id = :user_id");
$stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
$stmt->execute();
$result = $stmt->fetchColumn();

if ($result) {

    if ($result == 'admin' && $_SESSION['s_username'] != 'admin') {

        $_SESSION['s_message_danger'] .= _("You don't have permissions to edit the primary administrator account.") . '<BR>';

        header("Location: index.php");
        exit;

    }

}

/*
 * Single sign-on's controls and the form's baselines (see .data/plans/SSO-PLAN.local.md, "Administration writes" and
 * "Turning password sign-in on"). The form carries the values it was opened with for the email address, Password
 * Sign-In, Single Sign-On, Admin, Read-Only, and Active Account, and a save changes each on the locked row only when its
 * submitted value differs from that baseline, so an older form saved for another field never undoes another
 * administrator's change. A form without baselines (opened before this release) saves what it submits.
 */
$sso_available = DomainMOD\Sso::isAvailableNow($pdo);
$sso_columns = DomainMOD\Sso::hasUserColumn($pdo, 'password_sign_in') && DomainMOD\Sso::hasUserColumn($pdo, 'sso_allowed');
$sso_identity = new DomainMOD\SsoIdentity($pdo);
$new_password_sign_in = (int) ($_POST['new_password_sign_in'] ?? 0) === 1 ? 1 : 0;
$new_sso_allowed = (int) ($_POST['new_sso_allowed'] ?? 0) === 1 ? 1 : 0;
$posted = function ($name) {
    return isset($_POST[$name]) && is_string($_POST[$name]) ? $_POST[$name] : null;
};
$base_email_address = $posted('base_email_address');
$base_admin = $posted('base_is_admin');
$base_read_only = $posted('base_read_only');
$base_active = $posted('base_is_active');
$base_password_sign_in = $posted('base_password_sign_in');
$base_sso_allowed = $posted('base_sso_allowed');
$current_password = $posted('current_password') ?? '';
$sso_action = $posted('sso_action') ?? '';
$calendar_feed_action = $posted('calendar_feed_action') ?? '';
$turned_on_password = '';

/*
 * A new link code's address: Make Link Code's POST keeps the code in the session under the user's ID (so codes made for
 * two users in two tabs don't replace each other), and this user's next GET (other than a delete) shows its address once,
 * built from the Full DomainMOD URL as it is now (only while it's a plain https:// address single sign-on allows), while
 * it's still the user's live code and the viewer isn't read-only now (by this request's check), on a response that's
 * never cached, and clears it, so reloading the page neither shows it again nor makes a new code
 */
$link_code_address = '';
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $del !== 1 && isset($_SESSION['s_sso_new_link_codes'][$uid])) {
    $new_link_code = $_SESSION['s_sso_new_link_codes'][$uid];
    unset($_SESSION['s_sso_new_link_codes'][$uid]);
    if ($system->authFlags()['read_only'] === 0 && is_string($new_link_code) && $sso_identity->codeIsLive($uid, $new_link_code)) {
        $sso_settings_now = DomainMOD\Sso::settings($pdo);
        if ($sso_settings_now && DomainMOD\Sso::httpsProblem($sso_settings_now['full_url'] ?? '') === '') {
            $link_code_address = DomainMOD\Sso::baseUrl($sso_settings_now['full_url']) . '/sso/link.php?u=' . $uid . '&code=' . $new_link_code;
            header('Cache-Control: no-store');
        }
    }
}

// A value the form changed from its baseline, or the locked row's (a missing baseline counts as changed)
$merged = function ($submitted, $baseline, $locked) {
    if ($baseline === null) return $submitted;
    return (string) $submitted !== (string) $baseline ? $submitted : $locked;
};

// The values stored: no longer than their columns once sanitized, and without characters that need four bytes in
// UTF-8, which the utf8 connection and columns can't store unchanged (the forms' limits are only in the browser)
$too_long = function ($value, $max) {
    return mb_strlen((string) $value, 'UTF-8') > $max || preg_match('/[\x{10000}-\x{10FFFF}]/u', (string) $value) === 1;
};

// The Danger Zone's delete (a POST, see DomainMOD\Layout::dangerZone()) comes before any other POST handling, so it's
// never read as a save, and a save never deletes anyone
if ($del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the edit page, so the POST never draws it
    $edit_page = WEB_ROOT . '/admin/users/edit.php?uid=' . $uid;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    // The user's name for the message, read here, since the form's values are loaded only for a GET
    $stmt = $pdo->prepare("
        SELECT first_name, last_name, username
        FROM users
        WHERE id = :user_id");
    $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
    $stmt->execute();
    $deleted_user = $stmt->fetch();
    $stmt->closeCursor();

    if (!$deleted_user) {

        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That user no longer exists.') . '<BR>';
        header("Location: index.php");
        exit;

    }

    $temp_uid = $pdo->query("
        SELECT id
        FROM users
        WHERE username = 'admin'")->fetchColumn();

    if ($uid == $temp_uid || $uid == $_SESSION['s_user_id']) {

        if ($uid == $temp_uid) $_SESSION['s_message_danger'] .= _('The admin user cannot be deleted.') . '<BR>';
        if ($uid == $_SESSION['s_user_id']) $_SESSION['s_message_danger'] .= _("You can't delete yourself.") . '<BR>';

    } else {

        // With two-factor sign-in, the user's recovery codes and remembered devices go too, in one transaction that
        // locks the user's row first, so nothing can add more while the user is being deleted
        // The delete is one administration action (administrators only), with a delete row for the user and each of
        // their settings rows
        $two_factor = new DomainMOD\TwoFactor();
        $two_factor_available = $two_factor->isAvailableNow();
        $pdo->beginTransaction();
        try {

            // In the save's lock order: the settings row and the provider's row, then the administrators' rows. Nothing
            // is deleted if it would leave no active administrator who isn't read-only (see DomainMOD\LastAdministrator),
            // or if the acting administrator no longer passes the administration writes' check on the locked rows,
            // session and all (see Sso::actorProblem())
            list($sso_settings, $sso_provider) = DomainMOD\Sso::lockForAdmin($pdo);
            if (!DomainMOD\LastAdministrator::keepsOne($pdo, $uid, 0, 0, 0)) {
                throw new DomainMOD\LastAdministratorException(DomainMOD\LastAdministrator::deleteMessage($pdo));
            }
            if (DomainMOD\Sso::actorProblem($pdo, $_SESSION, $sso_settings, $sso_provider) !== '') {
                throw new DomainMOD\LastAdministratorException(DomainMOD\LastAdministrator::actorMessage());
            }

            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
            if ($two_factor_available) $two_factor->deleteUserDataIn($uid);

            $stmt = $pdo->prepare("
                SELECT id
                FROM user_settings
                WHERE user_id = :user_id
                ORDER BY id
                FOR UPDATE");
            $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
            $stmt->execute();
            $history_settings_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            $history_op->deleting('user_set', $history_settings_ids);
            $history_op->deleting('user', array($uid));

            $stmt = $pdo->prepare("
                DELETE FROM user_settings
                WHERE user_id = :user_id");
            $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
            $stmt->execute();

            // The user's calendar feed goes in the same transaction, once the table exists (see DomainMOD\CalendarFeed),
            // and a database error in that check stops the delete rather than skipping the feed
            if (DomainMOD\CalendarFeed::tableExists($pdo)) {
                $stmt = $pdo->prepare("
                    DELETE FROM calendar_feeds
                    WHERE user_id = :user_id");
                $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
                $stmt->execute();
            }

            // The user's notification channels go in the same transaction, and they leave every system channel's pause
            // email list (see DomainMOD\Notify::deleteUser())
            DomainMOD\Notify::deleteUser($pdo, $uid);

            // The user's single sign-on links go in the same transaction
            if (DomainMOD\Sso::hasProviderTable($pdo) && !empty(DomainMOD\Sso::schema($pdo)['tables']['user_identities'])) {
                $stmt = $pdo->prepare("
                    DELETE FROM user_identities
                    WHERE user_id = :user_id");
                $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
                $stmt->execute();
            }

            $stmt = $pdo->prepare("
                DELETE FROM users
                WHERE id = :user_id");
            $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
            $stmt->execute();

            $history_op->finish();
            $pdo->commit();

        } catch (DomainMOD\LastAdministratorException $e) {

            if ($pdo->InTransaction()) $pdo->rollback();
            $_SESSION['s_message_danger'] .= $e->getMessage() . '<BR>';
            header("Location: index.php");
            exit;

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();
            $log->critical('Unable to delete user', array('Error' => $e));
            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= _('Unable to delete user') . '<BR>';
            throw $e;

        }

        $_SESSION['s_message_success'] .= sprintf(_('User %s %s (%s) deleted'), $deleted_user->first_name, $deleted_user->last_name, $deleted_user->username) . '<BR>';

        header("Location: index.php");
        exit;

    }

    header('Location: ' . $edit_page);
    exit;

}

/*
 * Unlink and Make Link Code, each its own POST with the session's token, in a locked transaction that checks the acting
 * administrator again and keeps the primary administrator rule on the locked row
 */
if ($_SERVER['REQUEST_METHOD'] == 'POST' && in_array($sso_action, array('unlink', 'link_code'), true)) {

    if (!$sso_available || DEMO_INSTALLATION == true) {
        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
        header('Location: edit.php?uid=' . $uid);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
        list($sso_settings, $sso_provider) = DomainMOD\Sso::lockForAdmin($pdo);
        $actor_problem = DomainMOD\Sso::actorProblem($pdo, $_SESSION, $sso_settings, $sso_provider);
        if ($actor_problem !== '') throw new DomainMOD\LastAdministratorException(DomainMOD\LastAdministrator::actorMessage());
        $actor_row = $sso_identity->lockUser($_SESSION['s_user_id']);
        $target = $sso_identity->lockUser($uid);
        if (!$target || ($target['username'] === 'admin' && (!$actor_row || $actor_row['username'] !== 'admin'))) {
            throw new DomainMOD\LastAdministratorException(_("You don't have permissions to edit the primary administrator account."));
        }

        if ($sso_action === 'unlink') {

            // Only while the row the form showed is still the user's live link for the configured issuer
            $live = $sso_identity->linkFor($uid, $sso_provider['issuer'], true);
            if (!$live || (int) $live['link_id'] !== (int) ($posted('link_id') ?? 0)) {
                throw new DomainMOD\LastAdministratorException(_('That link has changed since the page was opened, so nothing was unlinked.'));
            }
            $stmt = $pdo->prepare("DELETE FROM user_identities WHERE id = :id");
            $stmt->bindValue('id', (int) $live['link_id'], PDO::PARAM_INT);
            $stmt->execute();
            $stmt = $pdo->prepare("UPDATE users SET two_factor_stamp = :stamp WHERE id = :user_id");
            $stmt->bindValue('stamp', (new DomainMOD\TwoFactor())->newStamp(), PDO::PARAM_STR);
            $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
            $stmt->execute();
            $history_op->event('user', $uid, 'sso_unlinked', 'unlinked');
            $_SESSION['s_message_success'] .= _('The single sign-on account was unlinked.') . '<BR>';

        } else {

            // Never while the code's address couldn't be shown or used (no provider saved, or no https:// Full URL)
            $link_code_problem = DomainMOD\Sso::linkCodeProblem($sso_settings, $sso_provider);
            if ($link_code_problem !== '') throw new DomainMOD\LastAdministratorException(DomainMOD\Sso::linkCodeProblemMessage($link_code_problem));
            // Only for a user set to Allowed with no live link, and never while the restore generation can't be read
            $generation = DomainMOD\RestoreGeneration::current();
            if ((string) $target['active'] !== '1' || (int) $target['sso_allowed'] !== 1 || $sso_identity->linkFor($uid, $sso_provider['issuer'], true)
                || $generation === null || (string) $target['identity_key'] === '') {
                throw new DomainMOD\LastAdministratorException($generation === null ? DomainMOD\Sso::problemMessage('generation')
                    : _("A link code can't be made for this user."));
            }
            $code = DomainMOD\Sso::randomToken(32);
            $stmt = $pdo->prepare("
                UPDATE users
                SET sso_link_code_hash = :code_hash,
                    sso_link_code_until = :until
                WHERE id = :user_id");
            $stmt->bindValue('code_hash', DomainMOD\SsoIdentity::codeHash($code, $target['identity_key'], $target['stamp'], $generation), PDO::PARAM_STR);
            $stmt->bindValue('until', gmdate('Y-m-d H:i:s', time() + DomainMOD\Sso::LINK_CODE_SECONDS), PDO::PARAM_STR);
            $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
            $stmt->execute();
            $history_op->event('user', $uid, 'sso_link_code', 'made');
            $made_link_code = $code;

        }

        $history_op->finish();
        $pdo->commit();
        if (isset($made_link_code)) {
            if (!is_array($_SESSION['s_sso_new_link_codes'] ?? null)) $_SESSION['s_sso_new_link_codes'] = array();
            $_SESSION['s_sso_new_link_codes'][$uid] = $made_link_code;
        }

    } catch (DomainMOD\LastAdministratorException $e) {

        if ($pdo->InTransaction()) $pdo->rollback();
        $_SESSION['s_message_danger'] .= htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
        header('Location: edit.php?uid=' . $uid);
        exit;

    } catch (Exception $e) {

        if ($pdo->InTransaction()) $pdo->rollback();
        $log->critical('Unable to update single sign-on for a user', array('Error' => get_class($e)));
        throw $e;

    }

    header('Location: edit.php?uid=' . $uid);
    exit;

}

/*
 * Turn Off Calendar Feed, its own POST with the session's token, for someone whose feed's address may have leaked: one
 * transaction that checks the acting administrator again, deletes the feed, and records it (see
 * DomainMOD\CalendarFeed::adminTurnOff())
 */
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $calendar_feed_action === 'off') {

    if (!DomainMOD\CalendarFeed::isAvailable($pdo) || DEMO_INSTALLATION == true) {
        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
        header('Location: edit.php?uid=' . $uid);
        exit;
    }

    try {
        $calendar_result = DomainMOD\CalendarFeed::adminTurnOff($pdo, $_SESSION, $uid);
    } catch (Exception $e) {
        $log->critical('Unable to turn off a calendar feed', array('Error' => get_class($e)));
        throw $e;
    }
    if ($calendar_result === 'ok') {
        $_SESSION['s_message_success'] .= _("The user's calendar feed was turned off, and its address no longer works.") . '<BR>';
    } elseif ($calendar_result === 'actor') {
        $_SESSION['s_message_danger'] .= DomainMOD\LastAdministrator::actorMessage() . '<BR>';
    } else {
        $_SESSION['s_message_warning'] .= _("The user's calendar feed is already turned off.") . '<BR>';
    }

    header('Location: edit.php?uid=' . $uid);
    exit;

}

// Set before the checks below, since a form with a field left blank skips them but still shows these messages.
$invalid_username = '';
$invalid_email_address = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $new_first_name != '' && $new_last_name != '' && $new_username != '' && $new_email_address != '') {

    if ($too_long($new_username, DomainMOD\User::MAX_USERNAME)) $invalid_username = '1';
    if ($too_long($new_email_address, DomainMOD\User::MAX_EMAIL)) $invalid_email_address = '1';

}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $new_first_name != '' && $new_last_name != '' && $new_username != ''
    && $new_email_address != '' && $invalid_username != '1' && $invalid_email_address != '1'
) {

    $turning_on = false;
    $email_new_password = null;

    try {

        $pdo->beginTransaction();

        // One administration action (administrators only): the user's row, and each of their settings rows on its own,
        // only the columns this page writes
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);

        /*
         * The locks, in the existing order: the settings row (so the duplicate checks below can't pass another save or
         * a sign-in that creates a user), the provider's row, the qualifying administrators' rows (the first half of
         * LastAdministrator::keepsOne()), then the user's row, merged with the form, and the check run on the merged
         * state, all before the first write
         */
        list($sso_settings, $sso_provider) = DomainMOD\Sso::lockForAdmin($pdo);
        $qualifying = DomainMOD\LastAdministrator::lockQualifying($pdo);
        $actor_problem = DomainMOD\Sso::actorProblem($pdo, $_SESSION, $sso_settings, $sso_provider);
        if ($actor_problem !== '') throw new DomainMOD\LastAdministratorException(DomainMOD\LastAdministrator::actorMessage());

        $stmt = $pdo->prepare("
            SELECT id, username, email_address, `password`, admin, `read_only`, active" . ($sso_columns ? ", password_sign_in, sso_allowed" : '') . "
            FROM users
            WHERE id = :user_id
            FOR UPDATE");
        $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
        $stmt->execute();
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $stmt = $pdo->prepare("SELECT username FROM users WHERE id = :user_id");
        $stmt->bindValue('user_id', (int) $_SESSION['s_user_id'], PDO::PARAM_INT);
        $stmt->execute();
        $actor_username = (string) $stmt->fetchColumn();
        $stmt->closeCursor();

        // The address's user and the form's must be the same, and only the primary administrator acts on that account,
        // judged on the locked row, so a save can never rename the admin account from another account
        if (!$target || $new_uid !== $uid) {
            throw new DomainMOD\LastAdministratorException(_('The user changed while the page was open. Please try again.'));
        }
        if ($target['username'] === 'admin' && $actor_username !== 'admin') {
            throw new DomainMOD\LastAdministratorException(_("You don't have permissions to edit the primary administrator account."));
        }

        // The duplicate checks, under the settings lock
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM users
            WHERE username = :username
              AND id != :user_id");
        $stmt->bindValue('username', $new_username, PDO::PARAM_STR);
        $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() > 0) $invalid_username = '1';
        $stmt->closeCursor();
        // Make sure they aren't trying to assign a reserved username (only that account itself may keep it)
        // (the form then shows the username it was opened with, as before, since it shows a reserved one as fixed text)
        if (($new_username == 'admin' || $new_username == 'administrator') && $target['username'] !== $new_username) {
            $invalid_username = '1';
            $new_username = $original_username;
        }

        $save_email = $merged($new_email_address, $base_email_address, $target['email_address']);
        if ($save_email !== $target['email_address']) {
            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM users
                WHERE email_address = :email_address
                  AND id != :user_id");
            $stmt->bindValue('email_address', $save_email, PDO::PARAM_STR);
            $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
            $stmt->execute();
            if ((int) $stmt->fetchColumn() > 0) $invalid_email_address = '1';
            $stmt->closeCursor();
        }
        if ($invalid_username === '1' || $invalid_email_address === '1') throw new DomainMOD\LastAdministratorException('');

        $save_admin = (int) $merged($new_is_admin, $base_admin, $target['admin']);
        $save_read_only = (int) $merged($new_read_only, $base_read_only, $target['read_only']);
        $save_active = (int) $merged($new_is_active, $base_active, $target['active']);
        $save_password_sign_in = $sso_columns ? (int) $merged($new_password_sign_in, $base_password_sign_in, $target['password_sign_in']) : null;
        $save_sso_allowed = $sso_columns ? (int) $merged($new_sso_allowed, $base_sso_allowed, $target['sso_allowed']) : null;
        // (without single sign-on available, or from a form that didn't show its two switches, such as one opened before
        // the update or while single sign-on wasn't available, they keep what's stored)
        if (!$sso_available || $posted('sso_switches_shown') !== '1') {
            $save_password_sign_in = $sso_columns ? (int) $target['password_sign_in'] : null;
            $save_sso_allowed = $sso_columns ? (int) $target['sso_allowed'] : null;
        }
        $turning_on = $sso_columns && (int) $target['password_sign_in'] === 0 && $save_password_sign_in === 1;
        $turning_off = $sso_columns && (int) $target['password_sign_in'] === 1 && $save_password_sign_in === 0;

        if (($turning_on || $turning_off) && $uid === (int) $_SESSION['s_user_id']) {
            throw new DomainMOD\LastAdministratorException(_("You can't turn your own account's password sign-in on or off. Another administrator can."));
        }
        if ($turning_on) {
            // Roles left over from the provider never become local ones: read-only and not an administrator unless the
            // administrator chose others in this save (see SsoIdentity::passwordSignInRoles()), and the new password
            // only goes to an address the administrator has confirmed
            list($save_admin, $save_read_only) = DomainMOD\SsoIdentity::passwordSignInRoles(
                $posted('password_sign_in_roles_shown') === '1', in_array($target['username'], array('admin', 'administrator'), true),
                $new_is_admin, $new_read_only, $base_admin, $base_read_only);
            if (!hash_equals((string) $target['email_address'], (string) ($base_email_address ?? '')) && $save_email === $target['email_address']) {
                throw new DomainMOD\LastAdministratorException(_("The user's email address changed while the page was open, so password sign-in wasn't turned on. Check the address, then try again."));
            }
        }
        if ($turning_off) {
            // Only for a user with a live link for the configured issuer that has been used to sign in since the issuer
            // and client ID were last set, Single Sign-On left at Allowed, and single sign-on usable by the local checks
            $live = $sso_provider ? $sso_identity->linkFor($uid, $sso_provider['issuer'], true) : false;
            if (!$live || (int) $live['registration'] !== (int) $sso_provider['registration'] || $save_sso_allowed !== 1
                || DomainMOD\Sso::localProblem($pdo, $sso_settings, $sso_provider) !== '') {
                throw new DomainMOD\LastAdministratorException(_("Password sign-in can only be turned off for a user who has signed in through single sign-on since its settings last changed, and while single sign-on is working."));
            }
        }

        // An SSO session that changes its own account's email address needs its current password, when the account has
        // password sign-in, so the provider account can't be used to move its password resets
        if ($uid === (int) $_SESSION['s_user_id'] && DomainMOD\Sso::isSsoSession($_SESSION) && $save_email !== $target['email_address']
            && $sso_columns && (int) $target['password_sign_in'] === 1) {
            $user_helper = new DomainMOD\User();
            $password_ok = $current_password !== '' && (password_verify($current_password, (string) $target['password'])
                || hash_equals((string) $target['password'], $user_helper->generateLegacyHash($current_password)));
            if (!$password_ok) {
                $form->addFieldError('current_password', _('That password is not right.'));
                throw new DomainMOD\LastAdministratorException('');
            }
        }

        // Nothing is saved if it would leave no active administrator who isn't read-only and signs in with a password
        // (see DomainMOD\LastAdministrator), judged on the merged state
        if (!DomainMOD\LastAdministrator::keepsOneOf($pdo, $qualifying, $uid, $save_admin, $save_read_only, $save_active,
            $save_password_sign_in, $turning_on ? 0 : null)) {
            throw new DomainMOD\LastAdministratorException(DomainMOD\LastAdministrator::editMessage($pdo));
        }

        $history_fields = array('first_name', 'last_name', 'username', 'email_address', 'admin', 'read_only', 'active');
        if ($sso_columns) $history_fields = array_merge($history_fields, array('password_sign_in', 'sso_allowed'));
        $history_before = $history_op->capture('user', array($uid), $history_fields);
        $stmt = $pdo->prepare("
            SELECT id
            FROM user_settings
            WHERE user_id = :user_id
            ORDER BY id
            FOR UPDATE");
        $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
        $stmt->execute();
        $history_settings_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt->closeCursor();
        $history_settings_before = $history_op->capture('user_set', $history_settings_ids,
            array('default_language', 'default_currency', 'default_timezone', 'expiration_emails'));

        // A new MFA stamp (ending the user's open sessions) for Not Allowed, deactivating, and Password Sign-In on or off
        $new_stamp = ($sso_columns && ($save_sso_allowed !== (int) $target['sso_allowed'] || $turning_on || $turning_off))
            || ($save_active === 0 && (int) $target['active'] === 1);
        $two_factor = new DomainMOD\TwoFactor();
        $new_stamp = $new_stamp && $two_factor->isAvailableNow();

        $sso_sets = $sso_columns ? ",
                password_sign_in = :password_sign_in,
                sso_allowed = :sso_allowed" : '';
        if ($new_stamp) $sso_sets .= ",
                two_factor_stamp = :new_stamp";
        if ($turning_on) $sso_sets .= ",
                `password` = :new_hash,
                new_password = '1',
                password_proven = '0'";
        $stmt = $pdo->prepare("
            UPDATE users
            SET first_name = :first_name,
                last_name = :last_name,
                username = :username,
                email_address = :email_address,
                admin = :admin,
                `read_only` = :read_only,
                active = :active,
                update_time = :update_time" . $sso_sets . "
            WHERE id = :user_id");
        $stmt->bindValue('first_name', $new_first_name, PDO::PARAM_STR);
        $stmt->bindValue('last_name', $new_last_name, PDO::PARAM_STR);
        $stmt->bindValue('username', $new_username, PDO::PARAM_STR);
        $stmt->bindValue('email_address', $save_email, PDO::PARAM_STR);
        $stmt->bindValue('admin', $save_admin, PDO::PARAM_INT);
        $stmt->bindValue('read_only', $save_read_only, PDO::PARAM_INT);
        $stmt->bindValue('active', $save_active, PDO::PARAM_INT);
        $bind_timestamp = $time->stamp();
        $stmt->bindValue('update_time', $bind_timestamp, PDO::PARAM_STR);
        if ($sso_columns) {
            $stmt->bindValue('password_sign_in', $save_password_sign_in, PDO::PARAM_INT);
            $stmt->bindValue('sso_allowed', $save_sso_allowed, PDO::PARAM_INT);
        }
        if ($new_stamp) $stmt->bindValue('new_stamp', $two_factor->newStamp(), PDO::PARAM_STR);
        if ($turning_on) {
            // Turning password sign-in on resets the password, as Edit User's reset does, inside this transaction: the
            // password write, the remembered-device cleanup, and the Password Changed event. The email goes after the
            // commit.
            $user_helper = new DomainMOD\User();
            $email_new_password = $user_helper->generatePassword(30);
            $stmt->bindValue('new_hash', $user_helper->generateHash($email_new_password), PDO::PARAM_STR);
        }
        $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
        $stmt->execute();
        // A new address is a new destination for the user's Email to me channel (see DomainMOD\Notify::emailAddressChanged())
        if ($save_email !== $target['email_address']) DomainMOD\Notify::emailAddressChanged($pdo, $uid);
        // Making a user inactive turns their calendar feed off, so reactivating them never brings an old address back
        if ($save_active === 0 && (int) $target['active'] === 1 && DomainMOD\CalendarFeed::tableExists($pdo)) {
            DomainMOD\CalendarFeed::deleteForUser($pdo, $history_op, $uid);
        }
        if ($turning_on && $two_factor->isAvailableNow()) {
            $two_factor->deleteDevices($uid);
            $history_op->event('user', $uid, 'password_changed', 'changed', 'admin');
        }

        // The user's default currency as stored, locked, so a change can drop the rates into the old one (below)
        $stmt = $pdo->prepare("
            SELECT default_currency
            FROM user_settings
            WHERE user_id = :user_id
            FOR UPDATE");
        $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
        $stmt->execute();
        $old_currency = (string) $stmt->fetchColumn();
        $stmt->closeCursor();

        $stmt = $pdo->prepare("
            UPDATE user_settings
            SET default_language = :new_language,
                default_currency = :new_currency,
                default_timezone = :new_timezone,
                expiration_emails = :new_expiration_emails,
                update_time = :update_time
            WHERE user_id = :user_id");
        $stmt->bindValue('new_language', $new_language, PDO::PARAM_STR);
        $stmt->bindValue('new_currency', $new_currency, PDO::PARAM_STR);
        $stmt->bindValue('new_timezone', $new_timezone, PDO::PARAM_STR);
        $stmt->bindValue('new_expiration_emails', $new_expiration_emails, PDO::PARAM_INT);
        $bind_timestamp = $time->stamp();
        $stmt->bindValue('update_time', $bind_timestamp, PDO::PARAM_STR);
        $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
        $stmt->execute();

        /*
         * A changed default currency drops every one of the user's rates but the new currency's own (always written as
         * 1), since they convert into the old one, as the user's own Profile change does (see
         * DomainMOD\Conversion::dropOtherRates()). No rate is looked up here: ensureRates() fetches the rest into the
         * new currency on the user's next report, or the update task does.
         */
        if ($old_currency !== '' && $old_currency !== (string) $new_currency) {
            $user_conversion = new DomainMOD\Conversion();
            $kept_rate_ids = array();
            $new_currency_id = (new DomainMOD\Currency())->getCurrencyId($new_currency);
            if ($new_currency_id) {
                $user_conversion->writeRates($uid, array((int) $new_currency_id => 1));
                $kept_rate_ids[] = (int) $new_currency_id;
            }
            $user_conversion->dropOtherRates($uid, $kept_rate_ids);
        }

        $history_op->compare($history_before);
        $history_op->compare($history_settings_before);
        $history_op->finish();

        if ($pdo->InTransaction()) $pdo->commit();

        // The session only after the commit, so a failed save leaves it as the database is
        if ($_SESSION['s_user_id'] == $uid) {

            $_SESSION['s_first_name'] = $new_first_name;
            $_SESSION['s_last_name'] = $new_last_name;
            $_SESSION['s_email_address'] = $save_email;
            $_SESSION['s_default_language'] = $new_language;
            $_SESSION['s_default_language_name'] = $language->getLangName($new_language);
            $_SESSION['s_default_currency'] = $new_currency;
            $_SESSION['s_default_timezone'] = $new_timezone;
            $_SESSION['s_expiration_emails'] = $new_expiration_emails;

            list($_SESSION['s_default_currency_name'], $_SESSION['s_default_currency_symbol'],
                $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space'])
                = $currency->getCurrencyInfo($new_currency);

        }

        $_SESSION['s_message_success'] .= sprintf(_('User %s %s (%s) updated'), $new_first_name, $new_last_name, $new_username) . '<BR>';

        // Password sign-in turned on: the new password is emailed to the address the form showed, now saved
        if ($email_new_password !== null) {
            $new_password = $email_new_password;
            $first_name = $new_first_name;
            $last_name = $new_last_name;
            $username = $new_username;
            $email_address = $save_email;
            require_once DIR_INC . '/email/send-new-password.inc.php';
            $_SESSION['s_message_success'] .= _('Password sign-in is on, and a new password has been emailed to the user.') . '<BR>';
        }

        header("Location: index.php");
        exit;

    } catch (DomainMOD\LastAdministratorException $e) {

        // The form is shown again with what was entered, and the message says why it wasn't saved
        if ($pdo->InTransaction()) $pdo->rollback();
        if ($e->getMessage() !== '') $_SESSION['s_message_danger'] .= htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
        if ($invalid_username === '1') $form->addFieldError('new_username', _('You have entered an invalid username'));
        if ($invalid_email_address === '1') $form->addFieldError('new_email_address', _('You have entered an invalid email address'));

    } catch (Exception $e) {

        if ($pdo->InTransaction()) $pdo->rollback();

        $log_message = 'Unable to update user';
        $log_extra = array('Error' => $e);
        $log->critical($log_message, $log_extra);

        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

        throw $e;

    }

} else {

    if ($_SERVER['REQUEST_METHOD'] == 'POST') {

        if ($new_first_name == '') $form->addFieldError('new_first_name', _("Enter the user's first name"));
        if ($new_last_name == '') $form->addFieldError('new_last_name', _("Enter the user's last name"));
        if ($invalid_username == '1' || $new_username == '') $form->addFieldError('new_username', _('You have entered an invalid username'));
        if ($invalid_email_address == '1' || $new_email_address == '') $form->addFieldError('new_email_address', _('You have entered an invalid email address'));

    }

}

// The form's values (and its baselines) come from the user's row whenever it isn't a save being shown again
if ($_SERVER['REQUEST_METHOD'] != 'POST') {

    $stmt = $pdo->prepare("
        SELECT u.first_name, u.last_name, u.username, u.email_address, us.default_language, us.default_currency, us.default_timezone, us.expiration_emails, u.admin, u.`read_only`, u.active" . ($sso_columns ? ", u.password_sign_in, u.sso_allowed" : '') . "
        FROM users AS u, user_settings AS us
        WHERE u.id = us.user_id
          AND u.id = :user_id");
    $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $new_first_name = $result->first_name;
        $new_last_name = $result->last_name;
        $new_username = $result->username;
        $original_username = $result->username;
        $new_email_address = $result->email_address;
        $new_language = $result->default_language;
        $new_currency = $result->default_currency;
        $new_timezone = $result->default_timezone;
        $new_expiration_emails = $result->expiration_emails;
        $new_is_admin = $result->admin;
        $new_read_only = $result->read_only;
        $new_is_active = $result->active;
        $new_password_sign_in = $sso_columns ? (int) $result->password_sign_in : 1;
        $new_sso_allowed = $sso_columns ? (int) $result->sso_allowed : 1;
        $base_email_address = $result->email_address;
        $base_admin = (string) $result->admin;
        $base_read_only = (string) $result->read_only;
        $base_active = (string) $result->active;
        $base_password_sign_in = (string) $new_password_sign_in;
        $base_sso_allowed = (string) $new_sso_allowed;

    } else {

        // A user that doesn't exist (deleted, or a mistyped or made-up link) goes back to the list with a message,
        // rather than an empty form
        $stmt = $pdo->prepare("SELECT id FROM users WHERE id = :user_id");
        $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
        $stmt->execute();
        $user_exists = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        if (!$user_exists) {

            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That user no longer exists.') . '<BR>';
            header("Location: index.php");
            exit;

        }

    }

}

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
echo $form->showInputText('new_first_name', _('First Name') . ' (50)', '', $unsanitize->text($new_first_name), '50', '', '1', '', '');
echo $form->showInputText('new_last_name', _('Last Name') . ' (50)', '', $unsanitize->text($new_last_name), '50', '', '1', '', '');

if ($new_username == 'admin' || $new_username == 'administrator') { ?>

    <strong><?php echo _('Username'); ?></strong><BR><?php echo $new_username; ?><BR><BR><?php

} else {

    echo $form->showInputText('new_username', _('Username') . ' (' . DomainMOD\User::MAX_USERNAME . ')', '', $unsanitize->text($new_username), (string) DomainMOD\User::MAX_USERNAME, '', '1', '', '');

}

echo $form->showInputText('new_email_address', _('Email Address') . ' (' . DomainMOD\User::MAX_EMAIL . ')', '', $unsanitize->text($new_email_address), (string) DomainMOD\User::MAX_EMAIL, '', '1', '', '');

// An SSO session changing its own account's email address needs its current password, when the account has one
if ($uid == ($_SESSION['s_user_id'] ?? 0) && DomainMOD\Sso::isSsoSession($_SESSION) && $sso_columns && (int) $base_password_sign_in === 1) {
    echo $form->showInputText('current_password', _('Current Password'), _('Needed to change your email address, since password resets are sent to it.'), '', '72', 'current', '', '', '');
}

echo $form->showDropdownTop('new_language', _('Language'), '', '', '');

$result = $pdo->query("
    SELECT name, language
    FROM languages
    ORDER BY name")->fetchAll();

if ($result) {

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->language, $row->name . ' [' . $row->language . ']', $new_language);

    }

}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_currency', _('Currency'), '', '', '');

$result = $pdo->query("
    SELECT currency, `name`, symbol
    FROM currencies
    ORDER BY name")->fetchAll();

if ($result) {

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->currency, $row->name . ' (' . $row->currency . ' ' . $row->symbol . ')', $new_currency);

    }

}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_timezone', _('Time Zone'), '', '', '');

$result = $pdo->query("
    SELECT timezone
    FROM timezones
    ORDER BY timezone")->fetchAll();

if ($result) {

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->timezone, $row->timezone, $new_timezone);

    }

}
echo $form->showDropdownBottom('');

echo $form->showSwitch(_('Subscribe to expiration emails for domains, hosting services, and SSL certificates?'), '', 'new_expiration_emails', $new_expiration_emails, '', '<BR><BR>');

if ($new_username == 'admin' || $new_username == 'administrator') { ?>

    <strong><?php echo _('Admin Privileges') . '?'; ?></strong>&nbsp;&nbsp;<?php echo _('Yes'); ?><BR><BR><?php

} else {

    echo $form->showSwitch(_('Admin Privileges') . '?', '', 'new_is_admin', $new_is_admin, '', '<BR><BR>');

}

if ($new_username == 'admin' || $new_username == 'administrator') { ?>

    <strong><?php echo _('Read-Only') . '?'; ?></strong>&nbsp;&nbsp;<?php echo _('No'); ?><BR><BR><?php

} else {

    echo $form->showSwitch(_('Read-Only User') . '?', '', 'new_read_only', $new_read_only, '', '<BR><BR>');

}

if ($new_username == 'admin' || $new_username == 'administrator') { ?>

    <strong><?php echo _('Active Account') . '?'; ?></strong>&nbsp;&nbsp;<?php echo _('Yes'); ?><BR><BR><?php

} else {

    echo $form->showSwitch(_('Active Account') . '?', '', 'new_is_active', $new_is_active, '', '<BR><BR>');

}

if ($new_username == 'admin' || $new_username == 'administrator') {

    echo $form->showInputHidden('new_username', 'admin');
    echo $form->showInputHidden('new_is_admin', '1');
    echo $form->showInputHidden('new_read_only', '0');
    echo $form->showInputHidden('new_is_active', '1');

}

// Single sign-on's two switches, once it's available: Password Sign-In (never for your own account) and Single Sign-On
if ($sso_available && $sso_columns) {

    if ($uid != ($_SESSION['s_user_id'] ?? 0)) {
        echo $form->showSwitch(_('Password Sign-In') . '?', _('Turning it on resets the password and emails it to the address above, and sets the user to read-only and not an administrator unless you choose other roles here. Turning it off needs the user to have signed in through single sign-on first, so check they can before you do.'), 'new_password_sign_in', $new_password_sign_in, '', '<BR><BR>');
    } else {
        echo $form->showInputHidden('new_password_sign_in', (string) $new_password_sign_in);
    }
    echo $form->showSwitch(_('Single Sign-On Allowed') . '?', _('When this is off, the user can\'t sign in or link an account through single sign-on.'), 'new_sso_allowed', $new_sso_allowed, '', '<BR><BR>');
    echo $form->showInputHidden('sso_switches_shown', '1');
    // (set to 1 by js/password-sign-in-roles.js once it has set the role switches for turning Password Sign-In on)
    echo $form->showInputHidden('password_sign_in_roles_shown', $posted('password_sign_in_roles_shown') === '1' ? '1' : '0');

}

// The values the form was opened with (see the top of this page)
echo $form->showInputHidden('base_email_address', (string) $base_email_address);
echo $form->showInputHidden('base_is_admin', (string) $base_admin);
echo $form->showInputHidden('base_read_only', (string) $base_read_only);
echo $form->showInputHidden('base_is_active', (string) $base_active);
if ($sso_columns) {
    echo $form->showInputHidden('base_password_sign_in', (string) $base_password_sign_in);
    echo $form->showInputHidden('base_sso_allowed', (string) $base_sso_allowed);
}

echo $form->showInputHidden('original_username', $original_username);
echo $form->showInputHidden('new_uid', $uid);
echo $form->showSubmitButton(_('Save'), '', '');

echo $form->showFormBottom('');
?>
<?php if ($uid == ($_SESSION['s_user_id'] ?? 0)) { // resetting your own password here would log you out ?>
<?php echo sprintf(_('To change your own password, use the %sSecurity%s page under Settings.'), '<a href="' . WEB_ROOT . '/settings/security/">', '</a>'); ?><BR><BR>
<?php } else { ?>
<?php // The two ways to reset the user's password, as outline buttons beside each other, wrapping on phones. Each posts
      // the reset with the session's security token, since following a link never runs an action, and with its own
      // one-time id, so a double click resets the password once (see DomainMOD\Form::alreadyPosted()). ?>
<div class="d-flex flex-wrap gap-2 mb-3"><?php
echo $layout->postButton('reset-password.php', _('Reset and Display Password'), 'secondary', '',
    array('new_username' => $new_username, 'display' => '1', 'post_once' => DomainMOD\Form::newPostOnceId()));
echo $layout->postButton('reset-password.php', _('Reset and Email New Password to User'), 'secondary', '',
    array('new_username' => $new_username, 'post_once' => DomainMOD\Form::newPostOnceId())); ?>
</div>
<?php
    // The user's two-factor sign-in, and the reset for a user who has it on (never on the demo)
    $two_factor = new DomainMOD\TwoFactor();
    $two_factor_state = $two_factor->isAvailableNow() ? $two_factor->getState($uid) : false;
    if ($two_factor_state) {

        $two_factor_on = $two_factor->isOn($two_factor_state);
        ob_start();
        echo '<div class="domainmod-span-all">' . $layout->factList(array(
            array('label' => _('MFA'), 'value' => $two_factor_on ? _('On') : _('Off')),
            array('label' => _('Turned On'), 'value' => $two_factor_on ? $time->toUserTimezone($two_factor_state['enabled_time'], 'Y-m-d H:i') : '', 'ltr' => true))) . '</div>';

        // The reset's form wraps the card, so its button sits under the card like the app's other forms
        $two_factor_reset = $two_factor_on && DEMO_INSTALLATION == false;
        if ($two_factor_reset) {

            echo '<div class="domainmod-span-all">';
            echo $form->showCheckbox('confirm_reset', '1', _('Reset this user\'s MFA'), ((string) $two_factor_state['required'] === '1' ? _('Their other sessions are signed out. They set it up again at their next sign-in, since it\'s required for all users.') : _('Their other sessions are signed out. They can then sign in with their password alone, and set it up again under Settings.')), '', '', '');
            echo '</div>';

        }

        $two_factor_card = $layout->formSection(_('MFA'), 'two-factor', ob_get_clean());
        if ($two_factor_reset) {
            echo '<form method="post" action="reset-two-factor.php" class="domainmod-form mb-5">' . $form->showCsrfField()
                . $form->showInputHidden('uid', $uid) . $two_factor_card
                . $form->showSubmitButton(_('Reset MFA'), '', '') . '</form>';
        } else {
            echo '<div class="domainmod-form">' . $two_factor_card . '</div>';
        }

        /*
         * A sign-in lock (the password lock on the user's name, or MFA's code-step lock), with Unlock in a form of its
         * own, a sibling of the Reset MFA form above, never inside it (never on the demo)
         */
        if (DEMO_INSTALLATION == false) {
            $sign_in_locked_until = max($two_factor->isLocked($two_factor_state, time()) ? (int) $two_factor_state['locked_until'] : 0,
                DomainMOD\SignInLimit::nameLockedUntil($pdo, (string) $two_factor_state['username']));
            if ($sign_in_locked_until > 0) { ?>
                <p class="mt-3 mb-2"><?php echo sprintf(htmlspecialchars(_('Sign-in is locked until %s.'), ENT_QUOTES, 'UTF-8'), '<bdi dir="ltr">'
                    . htmlspecialchars($time->toUserTimezone(gmdate('Y-m-d H:i:s', $sign_in_locked_until), 'Y-m-d H:i'), ENT_QUOTES, 'UTF-8') . '</bdi>'); ?></p>
                <div class="mb-5"><?php echo $layout->postButton('unlock.php', _('Unlock'), 'secondary', '', array('uid' => $uid)); ?></div><?php
            }
        }

    }
?>
<?php } ?>
<?php
// The user's calendar feed, when the database has the feature: whether it's on and when it was last used, with Turn Off
// Calendar Feed, a POST of its own, for someone whose address may have leaked (never on the demo)
if (DomainMOD\CalendarFeed::isAvailable($pdo) && DEMO_INSTALLATION == false) {

    $calendar_feed = DomainMOD\CalendarFeed::forUser($pdo, $uid);
    ob_start();
    echo '<div class="domainmod-span-all">' . $layout->factList(array(
        array('label' => _('Calendar Feed'), 'value' => $calendar_feed ? _('On') : _('Off')),
        array('label' => _('Last Used'), 'value' => $calendar_feed ? $time->toUserTimezone($calendar_feed['last_used'], 'Y-m-d H:i', _('Never')) : '', 'ltr' => true))) . '</div>';
    if ($calendar_feed && $sso_available) {
        echo '<p class="domainmod-span-all">' . _('A user removed in your single sign-on provider keeps their calendar feed until you make them inactive or turn their feed off here.') . '</p>';
    }
    echo '<div class="domainmod-form' . ($calendar_feed ? '' : ' mb-5') . '">' . $layout->formSection(_('Calendar Feed'), 'calendar-feed', ob_get_clean()) . '</div>';
    if ($calendar_feed) {
        echo '<div class="mb-5">' . $layout->postButton('edit.php?uid=' . (int) $uid, _('Turn Off Calendar Feed'), 'secondary', '', array('calendar_feed_action' => 'off')) . '</div>';
    }

}
?>
<?php
/*
 * Single sign-on for this user: whether they're linked to the configured issuer, Unlink (naming the link it shows), and
 * Make Link Code (for a user set to Allowed with no live link), each its own POST. A new code's address is shown once.
 */
if ($sso_available && DEMO_INSTALLATION == false) {

    $sso_provider_row = DomainMOD\Sso::provider($pdo);
    $sso_link = $sso_provider_row ? $sso_identity->linkFor($uid, $sso_provider_row['issuer']) : false;
    $sso_name = DomainMOD\Sso::displayName($sso_provider_row);
    ob_start();
    echo '<div class="domainmod-span-all">' . $layout->factList(array(
        array('label' => _('Linked Account'), 'value' => $sso_link ? $sso_link['subject'] : _('Not linked'), 'ltr' => (bool) $sso_link),
        array('label' => _('Last Used'), 'value' => $sso_link && !DomainMOD\Time::isUnset($sso_link['last_used_time'])
            ? $time->toUserTimezone($sso_link['last_used_time'], 'Y-m-d H:i') : '', 'ltr' => true))) . '</div>';
    if ($link_code_address !== '') {
        $link_code_hours = intdiv(DomainMOD\Sso::LINK_CODE_SECONDS, 3600);
        // TRANSLATORS: %1$s is a number of hours, and %2$s is the single sign-on provider's name
        $link_code_text = $sso_name !== '' ? sprintf(htmlspecialchars(ngettext('Give this address to the user yourself, such as by email or chat. It works once, for %1$s hour, and links the %2$s account they sign in with. It won\'t be shown again.',
                'Give this address to the user yourself, such as by email or chat. It works once, for %1$s hours, and links the %2$s account they sign in with. It won\'t be shown again.', $link_code_hours), ENT_QUOTES, 'UTF-8'),
                $link_code_hours, $layout->ltr($sso_name))
            // TRANSLATORS: %s is a number of hours
            : sprintf(htmlspecialchars(ngettext('Give this address to the user yourself, such as by email or chat. It works once, for %s hour, and links the provider account they sign in with. It won\'t be shown again.',
                'Give this address to the user yourself, such as by email or chat. It works once, for %s hours, and links the provider account they sign in with. It won\'t be shown again.', $link_code_hours), ENT_QUOTES, 'UTF-8'),
                $link_code_hours);
        echo '<div class="domainmod-span-all"><p>' . $link_code_text . '</p>'
            . '<p><code class="domainmod-copy-text" dir="ltr">' . htmlspecialchars($link_code_address, ENT_QUOTES, 'UTF-8') . '</code></p></div>';
    }
    // Make Link Code is offered (for an active user) only while a code's address could be shown and used, otherwise the
    // reason instead
    // By the saved account, as Make Link Code's POST checks it, not a form shown again with unsaved changes
    $stmt = $pdo->prepare("
        SELECT active, sso_allowed
        FROM users
        WHERE id = :user_id");
    $stmt->bindValue('user_id', $uid, PDO::PARAM_INT);
    $stmt->execute();
    $link_code_user = $stmt->fetch();
    $stmt->closeCursor();
    $link_code_offered = !$sso_link && $link_code_user && (int) $link_code_user->active === 1 && (int) $link_code_user->sso_allowed === 1
        && $link_code_address === '';
    $link_code_problem = $link_code_offered
        ? DomainMOD\Sso::linkCodeProblem(DomainMOD\Sso::settings($pdo), $sso_provider_row) : '';
    if ($link_code_problem !== '') {
        echo '<div class="domainmod-span-all"><p>' . htmlspecialchars(DomainMOD\Sso::linkCodeProblemMessage($link_code_problem), ENT_QUOTES, 'UTF-8') . '</p></div>';
    }
    $sso_card = $layout->formSection(_('Single Sign-On'), 'single-sign-on', ob_get_clean());
    echo '<div class="domainmod-form">' . $sso_card . '</div>';

    if ($sso_link) {
        echo '<form method="post" action="edit.php?uid=' . (int) $uid . '" class="domainmod-form mb-5">' . $form->showCsrfField()
            . $form->showInputHidden('sso_action', 'unlink') . $form->showInputHidden('link_id', (string) (int) $sso_link['link_id'])
            . $form->showSubmitButton(_('Unlink'), '', '') . '</form>';
    } elseif ($link_code_offered && $link_code_problem === '') {
        echo '<form method="post" action="edit.php?uid=' . (int) $uid . '" class="domainmod-form mb-5">' . $form->showCsrfField()
            . $form->showInputHidden('sso_action', 'link_code') . $form->showSubmitButton(_('Make Link Code'), '', '') . '</form>';
    }

}
?>
<?php
// Its Change History, read-only and outside the form, at the form's width (see ChangeHistoryListColumns::editSection())
echo '<div class="domainmod-form">' . DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'user', (int) $uid, (int) ($system->authFlags()['admin'] ?? 0) === 1) . '</div>';
$layout->dangerZone(_('User'), $new_first_name . ' ' . $new_last_name, 'edit.php?uid=' . $uid, _('Delete this user'), sprintf(_('This removes %s and their settings. It can\'t be undone. The admin user and your own account can\'t be deleted.'), '<strong>' . htmlentities(html_entity_decode($new_first_name . ' ' . $new_last_name, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '</strong>'), 2); ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/password-sign-in-roles.js'); ?>"></script>
</body>
</html>
