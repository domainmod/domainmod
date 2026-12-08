<?php
/**
 * /index.php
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

// The page is built in a buffer, so a failed sign-in can send it whole and end the response before the work that differs
// between a real name and an unknown one (see DomainMOD\System::finishResponse()), with a length that's what is sent
ini_set('zlib.output_compression', '0');
ob_start();

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$log = new DomainMOD\Log('/index.php');
$maint = new DomainMOD\Maintenance();
$layout = new DomainMOD\Layout();
$login = new DomainMOD\Login();
$user = new DomainMOD\User();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/login.inc.php';

$system->loginCheck();
$pdo = $deeb->cnxx;

$_SESSION['s_installation_mode'] = $system->installMode();

if ($_SESSION['s_installation_mode'] === 1) {

    header("Location: install/");
    exit;

}

// The sign-in form carries the security token too, so another site can't sign a visitor in to an account it chose
if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $csrf = new DomainMOD\Csrf();
    $csrf->check(WEB_ROOT . '/');

}

// Only a plain string counts (a crafted request could send an array, which the form below can't print back)
$new_username = is_string($_POST['new_username'] ?? null) ? $_POST['new_username'] : '';
$new_password = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';

// Work for after the response (see above), or null
$after_response = null;

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $new_username != "" && $new_password != "") {

    $_SESSION['s_read_only'] = '1';
    $_SESSION['s_message_danger'] = $_SESSION['s_message_danger'] ?? '';

    /*
     * The account as stored: its id, its stored username (not the typed spelling, which the column's collation matches
     * without regard to case), and its hash. The password is checked against the hash as read, the older MySQL
     * format included, and any new hash (that format moved to the current one, or a rehash) is only worked out here:
     * it's saved by the locked write below, after its checks, so a sign-in the policy refuses never changes the stored
     * hash (see .data/plans/SSO-PLAN.local.md, "Per user").
     */
    $stmt = $pdo->prepare("
        SELECT id, username, `password`
        FROM users
        WHERE username = :new_username
          AND active = '1'");
    $stmt->bindValue('new_username', $new_username, PDO::PARAM_STR);
    $stmt->execute();
    $account = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();

    /*
     * The sign-in limits (see .data/plans/SIGNIN-LOG-PLAN.local.md, section 3): the request's remembered-device tokens
     * looked up together, then the name's, the address's, and the pair's rows read in one statement, the same reads for
     * every name. A lock stops the password check, which one equal-time dummy check replaces.
     */
    $client_ip = DomainMOD\SignInLog::clientIp();
    $account_id = $account ? (int) $account['id'] : 0;
    $device_passes = false;
    $device_cookies = DomainMOD\SignInLimit::deviceCookies($_COOKIE);
    if ($device_cookies !== array()) {
        try {
            if (DomainMOD\SignInLimit::isAvailable($pdo)) {
                $device_accounts = DomainMOD\SignInLimit::deviceAccounts($pdo, $device_cookies, time());
                $limit_full_url = (string) $pdo->query("SELECT full_url FROM settings LIMIT 1")->fetchColumn();
                $device_passes = DomainMOD\SignInLimit::devicePasses($device_cookies, $device_accounts, $account_id,
                    $account ? (string) $account['password'] : '', $limit_full_url);
            }
        } catch (\Throwable $e) {
            $device_passes = false;
        }
    }
    // The name is keyed by the matched account's stored username, so every spelling the lookup accepts shares its counter
    $limit = DomainMOD\SignInLimit::check($pdo, $new_username, $account ? (string) $account['username'] : null, $client_ip,
        $account_id, $device_passes);

    // Every failed check takes the time of one check at the equal-time cost, whether or not an account matched
    $equal_cost = DomainMOD\Login::equalTimeCost($pdo);
    $legacy_hash = $user->generateLegacyHash($new_password);

    $password_right = false;
    $is_legacy = false;
    if ($limit['refused']) {
        DomainMOD\Login::dummyCheck($new_password, $equal_cost);
    } elseif (!$account) {
        DomainMOD\Login::dummyCheck($new_password, $equal_cost);
    } else {
        if (hash_equals((string) $account['password'], $legacy_hash)) {
            // A password stored in the older format moves to the current one. password_hash() can't take a NUL byte,
            // so a password with one can't move, and the sign-in fails, as it always has.
            try {
                $legacy_rehash = $user->generateHash($new_password);
            } catch (\ValueError $e) {
                $legacy_rehash = '';
            }
            if (is_string($legacy_rehash) && $legacy_rehash !== '') {
                $password_right = true;
                $is_legacy = true;
            }
        } elseif (password_verify($new_password, (string) $account['password'])) {
            $password_right = true;
        } else {
            DomainMOD\Login::padCheck($new_password, DomainMOD\Login::hashCost($account['password']), $equal_cost);
        }
    }
    // A paired account's wrong password at a locked address shows the lock too, as an unpaired attempt there does
    $show_lock = $limit['refused'] || ($limit['paired_locked'] && !$password_right);

    if ($password_right) {

        $stored_hash = (string) $account['password'];
        $start_username = (string) $account['username'];
        $user_id = (int) $account['id'];
        $save_hash = $stored_hash;

        // A password stored in the older format is saved in the current one (made above)
        if ($is_legacy) {
            $save_hash = $legacy_rehash;
        } elseif (password_needs_rehash($stored_hash, PASSWORD_DEFAULT)) {
            // Rehash a password stored with an older algorithm or a lower cost than this PHP's default (PHP 8.4 raised
            // bcrypt's from 10 to 12). password_needs_rehash() is also true for a higher cost, such as a cost 12 hash on
            // PHP 8.3, so a hash is never replaced with a weaker one.
            try {
                $rehashed_password = $user->generateHash($new_password);
            } catch (\ValueError $e) {
                $rehashed_password = '';
            }
            if (is_string($rehashed_password) && $rehashed_password !== '') {
                $stored_info = password_get_info($stored_hash);
                $rehashed_info = password_get_info($rehashed_password);
                $stored_is_as_strong = $stored_info['algo'] === PASSWORD_BCRYPT && $rehashed_info['algo'] === PASSWORD_BCRYPT
                    && ($stored_info['options']['cost'] ?? 0) >= ($rehashed_info['options']['cost'] ?? 0);
                if (!$stored_is_as_strong) $save_hash = $rehashed_password;
            }
        }

        $now = time();

        // The password is right, so the user's own language is used for the code step (kept with the pending sign-in
        // below, so an abandoned code step doesn't leave it behind) and, once signed in, for the first messages from
        // checks.php, which would otherwise show in the sign-in page's language
        $user_language = $login->getUserLanguage($user_id);
        $user_language = $user_language ? (string) $user_language->default_language : '';

        /*
         * Two-factor sign-in, once the live database has it (before the upgrade nobody can have turned it on). If the
         * version or the user's state can't be read, the sign-in is refused rather than skipping the second step.
         */
        $two_factor = new DomainMOD\TwoFactor();
        try {
            $two_factor_available = $two_factor->isAvailableNow();
            $two_factor_state = $two_factor_available ? $two_factor->getState($user_id) : null;
        } catch (\Throwable $e) {
            $two_factor_available = true;
            $two_factor_state = false;
        }

        $device_stamp = false;
        if ($two_factor_available && $two_factor->isOn($two_factor_state) && DomainMOD\TwoFactor::canRememberDevices($two_factor_state['full_url'])) {

            // A remembered device skips the code, unless the secret can't be decrypted (that needs a recovery code). Each
            // user has their own cookie, so users who share a browser keep theirs. The old shared cookie is only checked
            // when the user has none, and only goes once it's moved to theirs (see signInDevice()).
            $device = $two_factor->signInDevice($two_factor_state, $user_id, $stored_hash, $_COOKIE, $now);
            $device_stamp = $device['stamp'];
            foreach ($device['delete'] as $device_cookie) {
                setcookie($device_cookie, '', array('expires' => 1, 'path' => DomainMOD\TwoFactor::deviceCookiePath(),
                    'secure' => true, 'httponly' => true, 'samesite' => 'Lax'));
            }
            foreach ($device['set'] as $device_cookie => $device_token) {
                setcookie($device_cookie, $device_token[0], array('expires' => $device_token[1],
                    'path' => DomainMOD\TwoFactor::deviceCookiePath(), 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'));
            }

        }

        $code_step = $two_factor_available && $two_factor->isOn($two_factor_state) && $device_stamp === false;
        $finished = !$code_step && (!$two_factor_available || $two_factor->pendingSteps($two_factor_state) === array());

        /*
         * The write that finishes the password part, as soon as the password is right and before the code step or
         * completeSignIn(): under the session ID that replaces this one, in a transaction that locks the settings row,
         * reads the provider's row with a locking read, then locks the user's, checks the user may still sign in with a
         * password (their own Password Sign-In, and Administrators Only), that the locked row still has the username,
         * hash, and MFA stamp this sign-in read, and saves the new hash, ever_signed_in, and, when nothing is left to
         * do, password_proven. The security token and the database version are made in it, so completeSignIn() reads
         * nothing and can't fail after the commit.
         */
        $refused = 'failed';
        $prepared = null;
        if (!($two_factor_available && $two_factor_state === false) && session_regenerate_id(true)) {

            try {
                $pdo->beginTransaction();
                $locked = DomainMOD\Sso::lockForPassword($pdo, $user_id);
                $locked_user = $locked['user'];
                $refused = $locked['refused'];
                $stamp_ok = true;
                if ($two_factor_available) {
                    $stmt = $pdo->prepare("SELECT two_factor_stamp FROM users WHERE id = :user_id");
                    $stmt->bindValue('user_id', $user_id, PDO::PARAM_INT);
                    $stmt->execute();
                    $stamp_ok = hash_equals((string) $two_factor_state['stamp'], (string) $stmt->fetchColumn());
                    $stmt->closeCursor();
                }
                if ($refused === '' && (!$locked_user || (string) $locked_user['username'] !== $start_username
                    || !hash_equals((string) $locked_user['password'], $stored_hash) || !$stamp_ok)) {
                    $refused = 'failed';
                }
                // The remembered device that skips the code is looked at again now that the user's row is locked
                // (TwoFactor::deviceHolds()), at the time the lock was granted: if Forget All Devices removed it after
                // the first look, or it expired while the lock was awaited, the code is asked for after all, and its
                // cookie goes
                if ($refused === '' && $device_stamp !== false
                    && !$two_factor->deviceHolds($user_id, $_COOKIE, $device_stamp, time())) {
                    $device_stamp = false;
                    $code_step = true;
                    $finished = false;
                    setcookie(DomainMOD\TwoFactor::deviceCookieName($user_id), '', array('expires' => 1,
                        'path' => DomainMOD\TwoFactor::deviceCookiePath(), 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'));
                }
                if ($refused === '') {
                    // (both flags are sign-in bookkeeping, in ChangeHistory::NEVER, written wherever their columns exist)
                    $flags = '';
                    if (array_key_exists('ever_signed_in', $locked_user)) $flags .= ", ever_signed_in = '1'";
                    if ($finished && array_key_exists('password_proven', $locked_user)) $flags .= ", password_proven = '1'";
                    $stmt = $pdo->prepare("
                        UPDATE users
                        SET `password` = :save_hash" . $flags . "
                        WHERE id = :user_id");
                    $stmt->bindValue('save_hash', $save_hash, PDO::PARAM_STR);
                    $stmt->bindValue('user_id', $user_id, PDO::PARAM_INT);
                    $stmt->execute();
                    $prepared = array('db_version' => $locked['settings']['db_version'] ?? null,
                        'csrf_token' => bin2hex(random_bytes(32)), 'method' => 'password');
                    $pdo->commit();
                } else {
                    $pdo->rollBack();
                }
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $refused = 'failed';
                $prepared = null;
            }

        }

        if ($refused === 'password_sign_in' || $refused === 'admins_only') {

            $sso_name = DomainMOD\Sso::displayName(DomainMOD\Sso::hasProviderTable($pdo) ? DomainMOD\Sso::provider($pdo) : false);
            if ($refused === 'admins_only') {
                $sso_refusal = $sso_name !== '' ? sprintf(_('Only administrators can sign in with a password. Sign in with %s.'), $sso_name)
                    : _('Only administrators can sign in with a password. Sign in with single sign-on.');
            } else {
                $sso_refusal = $sso_name !== '' ? sprintf(_('Your account signs in with %s, not a password.'), $sso_name)
                    : _('Your account signs in with single sign-on, not a password.');
            }
            $_SESSION['s_message_danger'] .= htmlspecialchars($sso_refusal, ENT_QUOTES, 'UTF-8') . '<BR>';
            DomainMOD\SignInLog::record('failed', $user_id, $start_username, 'password',
                $refused === 'admins_only' ? 'admins_only' : 'password_off');

        } elseif ($prepared === null) {

            $_SESSION['s_message_danger'] .= _('Login Failed') . '<BR>';
            DomainMOD\SignInLog::record('failed', $user_id, $start_username, 'password', 'not_finished');

        } elseif ($code_step) {

            // The code step, under the new session ID: nothing that signs the session in is set until the code is
            // right (two-factor.php). It carries the stored username and the hash the write saved.
            $_SESSION['s_two_factor_pending'] = array('user_id' => $user_id, 'username' => $start_username,
                'password_hash' => $save_hash, 'stamp' => (string) $two_factor_state['stamp'], 'time' => $now,
                'wrong' => 0, 'language' => $user_language,
                'language_until' => $now + DomainMOD\TwoFactor::PENDING_SECONDS,
                'generation' => DomainMOD\SignInLog::captureGeneration());
            $_SESSION['s_csrf_token'] = $prepared['csrf_token'];

            // The password is proven, so the name's counter goes, after the response (the redirect opens two-factor.php
            // at once, so the restore lock is let go of first and taken again through the lock file only, and without
            // it, or after a restore in between, the counter just ends with its window or its lock)
            header("Location: two-factor.php");
            $generation_before = DomainMOD\RestoreGeneration::peek();
            domainmod_restore_unlock();
            DomainMOD\System::finishResponse();
            if (domainmod_restore_relock_file_only() && DomainMOD\SignInLog::generationUnchanged($generation_before)) {
                DomainMOD\SignInLimit::clearName($pdo, $limit['name']);
            }
            exit;

        } else {

            $two_factor_session = null;
            if ($two_factor_available) {
                $two_factor_session = array('stamp' => $device_stamp !== false ? $device_stamp : $two_factor_state['stamp'],
                    'verified' => $device_stamp !== false ? 1 : 0);
            }

            // The session ID was replaced just before the write
            $login->completeSignIn($user_id, $start_username, $save_hash, $two_factor_session, true, $prepared);
            // checks.php writes the pair row once the sign-in has no steps left (see DomainMOD\SignInLimit::writePair())
            $_SESSION['s_sign_in_pair_pending'] = 1;
            DomainMOD\SignInLog::record('sign_in', $user_id, $start_username, 'password', $device_stamp !== false ? 'device' : 'password');

            // The sign-in has just checked the password, so a restricted session's setup step (two-factor sign-in
            // is required and not set up yet) doesn't ask for it again for the next 10 minutes
            if ($two_factor_available && in_array('setup', $two_factor->pendingSteps($two_factor_state), true)) {
                $two_factor->grantPermission('setup', $user_id, $save_hash, $two_factor_session['stamp'], $now);
            }

            if ($user_language !== '') $_SESSION['s_default_language'] = $user_language;
            header("Location: checks.php");
            $generation_before = DomainMOD\RestoreGeneration::peek();
            domainmod_restore_unlock();
            DomainMOD\System::finishResponse();
            if (domainmod_restore_relock_file_only() && DomainMOD\SignInLog::generationUnchanged($generation_before)) {
                DomainMOD\SignInLimit::clearName($pdo, $limit['name']);
            }
            exit;

        }

    } else {

        // The typed name is never kept, here or anywhere (a password typed into the Username box by mistake)
        $log->warning('Unable to login');

        if ($show_lock) {
            $_SESSION['s_message_danger'] .= htmlspecialchars(sprintf(ngettext('Too many failed sign-ins. Please sign in again in %d minute.',
                'Too many failed sign-ins. Please sign in again in %d minutes.', $limit['minutes']), $limit['minutes']), ENT_QUOTES, 'UTF-8') . '<BR>';
        } else {
            $_SESSION['s_message_danger'] .= _('Login Failed') . '<BR>';
        }

        // What differs between a real name and an unknown one waits until the page has been sent (see the top)
        $after_response = function () use ($pdo, $new_username, $account, $limit, $show_lock) {
            $name_locked_until = DomainMOD\SignInLimit::countFailure($pdo, $limit['count']);
            if ($show_lock) {
                DomainMOD\SignInLog::record('failed', $account ? (int) $account['id'] : 0, $account ? (string) $account['username'] : '', 'password', 'locked');
            } elseif ($account) {
                DomainMOD\SignInLog::record('failed', (int) $account['id'], (string) $account['username'], 'password', 'wrong_password');
            } else {
                $inactive = false;
                try {
                    if (DomainMOD\SignInLog::isAvailable($pdo)) {
                        $stmt = $pdo->prepare("
                            SELECT id, username
                            FROM users
                            WHERE username = :new_username
                              AND active = '0'");
                        $stmt->bindValue('new_username', $new_username, PDO::PARAM_STR);
                        $stmt->execute();
                        $inactive = $stmt->fetch(PDO::FETCH_ASSOC);
                        $stmt->closeCursor();
                    }
                } catch (\Throwable $e) {
                    $inactive = null;
                }
                if ($inactive) {
                    DomainMOD\SignInLog::record('failed', (int) $inactive['id'], (string) $inactive['username'], 'password', 'inactive');
                } elseif ($inactive === false) {
                    DomainMOD\SignInLog::record('failed', 0, '', 'password', 'unknown_user');
                }
            }
            // Only the failure that set the name's lock emails the account (an active one only, never on the demo)
            if ($name_locked_until > 0 && $account) {
                DomainMOD\SignInLimit::sendLockEmail($pdo, (int) $account['id'], $name_locked_until);
            }
        };

    }

} else {

    if ($_SERVER['REQUEST_METHOD'] == 'POST') {

        $_SESSION['s_message_danger'] = $_SESSION['s_message_danger'] ?? '';

        if ($new_username == "" && $new_password == "") {

            $form->addFieldError(array('new_username', 'new_password'), _('Enter your username & password'));

        } elseif ($new_username == "" || $new_password == "") {

            if ($new_username == "") $form->addFieldError('new_username', _('Enter your username'));
            if ($new_password == "") $form->addFieldError('new_password', _('Enter your password'));

        }

    }

}
$new_password = "";

/*
 * Single sign-on's button, above the password form, whenever it's usable (a stored copy that's too old still shows it,
 * since sso/start.php refreshes it first). With Administrators Only applying, only the button shows, with a link that
 * shows the password form. Whenever there's no button (turned off, an older database after a restore, or the demo),
 * the password form shows as always.
 */
$sso_button = false;
$sso_admins_only = false;
$sso_name = '';
try {
    $sso_settings = DomainMOD\Sso::settings($pdo);
    $sso_provider = DomainMOD\Sso::isAvailableNow($pdo) ? DomainMOD\Sso::provider($pdo) : false;
    $sso_button = DomainMOD\Sso::localProblem($pdo, $sso_settings, $sso_provider, true) === '';
    $sso_admins_only = $sso_button && DomainMOD\Sso::adminsOnlyApplies($pdo, $sso_settings, $sso_provider);
    $sso_name = DomainMOD\Sso::displayName($sso_provider);
} catch (\Throwable $e) {
    $sso_button = false;
    $sso_admins_only = false;
}
$show_password_form = !$sso_admins_only || ($_GET['password'] ?? '') === '1' || $_SERVER['REQUEST_METHOD'] === 'POST';
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <?php
    if ($page_title != "") { ?>
        <title><?php echo $layout->pageTitle($page_title); ?></title><?php
    } else { ?>
        <title><?php echo SOFTWARE_TITLE; ?></title><?php
    } ?>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag('login'); ?>
<?php require_once DIR_INC . '/layout/header-login.inc.php'; ?>

<div class="card card-outline card-danger">
    <div class="card-body login-card-body">
<?php
        if ($sso_button) { ?>

        <form action="<?php echo htmlspecialchars(WEB_ROOT . '/sso/start.php', ENT_QUOTES, 'UTF-8'); ?>" method="post" class="mb-3">
            <?php echo $form->showCsrfField(); ?>
            <input type="hidden" name="purpose" value="sign_in">
            <button type="submit" class="btn btn-danger w-100"><?php echo $sso_name !== '' ? sprintf(htmlspecialchars(_('Sign In With %s'), ENT_QUOTES, 'UTF-8'), $layout->ltr($sso_name))
                : htmlspecialchars(_('Sign In With Single Sign-On'), ENT_QUOTES, 'UTF-8'); ?></button>
        </form><?php

        }

        if ($show_password_form) { ?>

        <p class="login-box-msg"><?php echo _('Please enter your username and password'); ?></p><?php

        if (DEMO_INSTALLATION == true) { ?>

            <strong><?php echo _('Demo Username'); ?>:</strong> demo<BR>
            <strong><?php echo _('Demo Password'); ?>:</strong> demo<BR><BR><?php

        } ?>

        <form action="" method="post">
            <?php echo $form->showCsrfField(); ?>
            <div class="input-group has-validation mb-3">
                <input type="text" class="form-control<?php echo $form->errorClass('new_username'); ?>" placeholder="<?php echo htmlspecialchars(_('Username'), ENT_QUOTES, 'UTF-8'); ?>" name="new_username" id="<?php echo $form->fieldId('new_username'); ?>" value="<?php echo htmlspecialchars($new_username, ENT_QUOTES, 'UTF-8'); // kept after a mistake, so only the password needs typing again ?>" maxlength="30"<?php echo $form->errorAttributes('new_username'); ?><?php if (!DomainMOD\System::$error_shown && $_SERVER['REQUEST_METHOD'] !== 'POST') echo ' autofocus'; // not when there's an error to read first ?>>
                <?php echo $form->errorFeedback('new_username'); ?>
            </div>
            <div class="input-group has-validation mb-3">
                <input type="password" class="form-control<?php echo $form->errorClass('new_password'); ?>" placeholder="<?php echo htmlspecialchars(_('Password'), ENT_QUOTES, 'UTF-8'); ?>" name="new_password" id="<?php echo $form->fieldId('new_password'); ?>" maxlength="72"<?php echo $form->errorAttributes('new_password'); ?>>
                <?php echo $form->errorFeedback('new_password'); ?>
            </div>
            <div class="row">
                <div class="col-8">
                    &nbsp;
                </div>
                <!-- /.col -->
                <div class="col-4">
                    <button type="submit" class="btn btn-danger w-100"><?php echo _('Sign In'); ?></button>
                </div>
                <!-- /.col -->
            </div>
        </form><?php

        } ?>
    </div>
    <!-- /.login-card-body -->
</div><?php

if (DEMO_INSTALLATION == false) { ?>

    <BR><?php
    if (!$show_password_form) { ?>
    <p class="mb-1">
        <a href="index.php?password=1"><?php echo _('Sign in with a password'); ?></a>
    </p><?php
    } ?>
    <p class="mb-1">
        <a href="reset.php"><?php echo _('Forgot your password?'); ?></a>
    </p><?php

}
?>

<?php require_once DIR_INC . '/layout/footer-login.inc.php'; ?>
</body>
</html>
<?php
// A failed sign-in's page is sent and the response ended before its counting, Sign-in Log row, and lock email
if ($after_response !== null) {
    DomainMOD\System::finishResponse();
    try {
        $after_response();
    } catch (\Throwable $e) {
        error_log('DomainMOD: a failed sign-in could not be recorded: ' . $e->getMessage());
    }
}
