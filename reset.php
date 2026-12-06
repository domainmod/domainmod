<?php
/**
 * /reset.php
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

// A reset request's redirect is ended early with an empty body (below), so it's never compressed
ini_set('zlib.output_compression', '0');

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$maint = new DomainMOD\Maintenance();
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$user = new DomainMOD\User();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->loginCheck();
$pdo = $deeb->cnxx;

$page_title = _('Reset Password');
$software_section = "resetpassword";

// How long a password reset link stays valid, in seconds
$reset_link_lifetime = 3600;

$user_identifier = is_string($_POST['user_identifier'] ?? null) ? $_POST['user_identifier'] : '';
$reset_id = (int) ($_REQUEST['id'] ?? 0);
$reset_expires = (int) ($_REQUEST['expires'] ?? 0);
$reset_token = is_string($_REQUEST['token'] ?? null) ? $_REQUEST['token'] : '';
$show_confirm = false;
// The columns Password Sign-In needs, wherever the database has them (see DomainMOD\Sso::passwordRefusal())
$policy_columns = ', admin, active' . (DomainMOD\Sso::hasUserColumn($pdo, 'password_sign_in') ? ', password_sign_in' : '');

if ($reset_id > 0 || $reset_token !== '') {

    // A reset link: check it, then (on the confirmation POST) reset the password
    $result = false;

    if ($reset_id > 0 && $reset_expires >= time() && $reset_token !== '') {

        $stmt = $pdo->prepare("
            SELECT id, first_name, last_name, username, email_address, `password`" . $policy_columns . "
            FROM users
            WHERE id = :user_id
              AND active = '1'");
        $stmt->bindValue('user_id', $reset_id, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if ($result && !hash_equals($user->getResetToken($result->id, $reset_expires, $result->password), $reset_token)) {
            $result = false;
        }

        // A user who can't sign in with a password now (their own Password Sign-In, or Administrators Only) can't use one
        if ($result && !DomainMOD\Sso::passwordAllowed($pdo, (array) $result)) $result = false;

    }

    if (!$result) {

        $_SESSION['s_message_danger'] = $_SESSION['s_message_danger'] ?? '';
        $_SESSION['s_message_danger'] .= _('This password reset link is invalid or has expired.') . '<BR>';
        header('Location: ' . $web_root . "/reset.php");
        exit;

    }

    if ($_SERVER['REQUEST_METHOD'] == 'POST') {

        $new_password = $user->generatePassword(30);

        // Matching on the old hash means only one request can use the link. A new password also forgets the user's
        // remembered devices (two-factor sign-in), in the same transaction. It's recorded in the
        // Change History as an emailed reset, the account's own change, since whoever had the link acted for it.
        $two_factor = new DomainMOD\TwoFactor();
        $reset_username = '';
        $changed = $two_factor->changePassword($result->id, function () use ($pdo, $time, $user, $new_password, $result, &$reset_username) {

            // Locked and checked again inside the write (the settings row, the provider's row with a locking read, then
            // the user's), so a policy or provider change saved in between still applies, and only while the account
            // still has the email address the link was read with, compared byte for byte, so a new password never goes
            // to an address an administrator has just corrected
            $locked = DomainMOD\Sso::lockForPassword($pdo, $result->id);
            if ($locked['refused'] !== '' || !hash_equals((string) $locked['user']['email_address'], (string) $result->email_address)) return false;
            // The username as the locked row has it, for ending its sign-in lock once this commits (below)
            $reset_username = (string) $locked['user']['username'];

            $stmt = $pdo->prepare("
                UPDATE users
                SET `password` = :new_hash,
                    new_password = '1',
                    update_time = :timestamp
                WHERE id = :user_id
                  AND `password` = :old_hash");
            $stmt->bindValue('new_hash', $user->generateHash($new_password), PDO::PARAM_STR);
            $bind_timestamp = $time->stamp();
            $stmt->bindValue('timestamp', $bind_timestamp, PDO::PARAM_STR);
            $stmt->bindValue('user_id', $result->id, PDO::PARAM_INT);
            $stmt->bindValue('old_hash', $result->password, PDO::PARAM_STR);
            $stmt->execute();

            return $stmt->rowCount() === 1;

        }, 'email', $result->id);

        if (!$changed) {

            $_SESSION['s_message_danger'] = $_SESSION['s_message_danger'] ?? '';
            $_SESSION['s_message_danger'] .= _('This password reset link is invalid or has expired.') . '<BR>';
            header('Location: ' . $web_root . "/reset.php");
            exit;

        }

        // The link was used: recorded, and the name's password sign-in lock ends, so the emailed password works at once
        // (with no limits yet, before the database update, there's no lock to end and nothing to report)
        DomainMOD\SignInLog::record('reset', $result->id, $reset_username !== '' ? $reset_username : $result->username, 'password', 'used');
        if ($reset_username !== '' && DomainMOD\SignInLimit::isAvailable($pdo) && !DomainMOD\SignInLimit::endNameLock($pdo, $reset_username)) {
            error_log("DomainMOD: a password reset couldn't end the account's sign-in lock");
        }

        $first_name = $result->first_name;
        $last_name = $result->last_name;
        $username = $result->username;
        $email_address = $result->email_address;
        require_once DIR_INC . '/email/send-new-password.inc.php';

        $_SESSION['s_message_success'] = $_SESSION['s_message_success'] ?? '';
        $_SESSION['s_message_success'] .= _('Your new password has been emailed to you.') . '<BR>';
        header('Location: ' . $web_root . "/");
        exit;

    }

    // A GET only shows the confirmation button, so a mail scanner following the link doesn't reset the password
    $show_confirm = true;

} elseif ($user_identifier != '' && $_SERVER['REQUEST_METHOD'] == 'POST') {

    // The request form carries the security token, so another site can't use up a visitor's address's allowance
    $csrf = new DomainMOD\Csrf();
    $csrf->check(WEB_ROOT . '/reset.php');

    $stmt = $pdo->prepare("
        SELECT id, first_name, last_name, username, email_address, `password`" . $policy_columns . "
        FROM users
        WHERE (username = :username OR email_address = :email_address)
          AND active = '1'");
    $stmt->bindValue('username', $user_identifier, PDO::PARAM_STR);
    $stmt->bindValue('email_address', $user_identifier, PDO::PARAM_STR);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    // The same message either way, so the page doesn't reveal which accounts exist
    $_SESSION['s_message_success'] = $_SESSION['s_message_success'] ?? '';
    $_SESSION['s_message_success'] .= _("If that username or email address matches an account that can sign in with a password, a password reset link will be sent to the account's email address, unless too many were requested in the last hour. If it doesn't arrive, wait an hour before trying again.") . '<BR>';

    /*
     * Finish the response before sending any email, so the response time doesn't reveal whether the account exists
     * (sending can take a while, especially over SMTP)
     */
    session_write_close();
    ignore_user_abort(true);
    header('Location: ' . $web_root . "/");
    header('Connection: close');
    // (always, even if a server setting keeps compression on, so the browser never waits for the work after it: the
    // redirect has no body, and the connection closes)
    header('Content-Length: 0');
    // A buffer that can't be removed is flushed instead, which ends the loop
    while (ob_get_level() > 0) {
        if (!@ob_end_flush()) {
            @ob_flush();
            break;
        }
    }
    flush();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }

    // Nothing changes yet: the user gets a link, and the password is only reset once the link is used. A user who can't
    // sign in with a password gets nothing, with the same answer as for an unknown address.
    /*
     * The limits (see DomainMOD\SignInLimit::resetAllowed()): the address's allowance counts every request, and only a
     * request within it, for an account that may use a password, counts toward the account's. A request over either
     * sends nothing. Only a matching account's request is recorded.
     */
    $reset_eligible = $result && DomainMOD\Sso::passwordAllowed($pdo, (array) $result);
    $reset_allowed = DomainMOD\SignInLimit::resetAllowed($pdo, DomainMOD\SignInLog::clientIp(), $reset_eligible ? (int) $result->id : 0);
    if ($reset_eligible) {
        DomainMOD\SignInLog::record('reset', $result->id, $result->username, 'password', $reset_allowed ? 'requested' : 'limited');
    }

    if ($reset_eligible && $reset_allowed) {

        $expires = time() + $reset_link_lifetime;
        $reset_query = 'id=' . $result->id . '&expires=' . $expires . '&token=' .
            $user->getResetToken($result->id, $expires, $result->password);

        $first_name = $result->first_name;
        $last_name = $result->last_name;
        $username = $result->username;
        $email_address = $result->email_address;
        require_once DIR_INC . '/email/send-reset-link.inc.php';

    }

    exit;

} else {

    if ($_SERVER['REQUEST_METHOD'] == 'POST') {

        $_SESSION['s_message_danger'] = $_SESSION['s_message_danger'] ?? '';
        $form->addFieldError('user_identifier', _('Enter your username or email address'));

    }

}
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag('login'); ?>
<?php require_once DIR_INC . '/layout/header-login.inc.php'; ?>

<div class="card card-outline card-danger">
    <div class="card-body"><?php

        if ($show_confirm) { ?>

        <p class="login-box-msg"><?php echo _('Click the button below to reset your password. Your new password will be emailed to you.'); ?></p>

        <form method="post">
            <input type="hidden" name="id" value="<?php echo $reset_id; ?>">
            <input type="hidden" name="expires" value="<?php echo $reset_expires; ?>">
            <input type="hidden" name="token" value="<?php echo htmlspecialchars($reset_token, ENT_QUOTES); ?>">
            <div class="row">
                <div class="col-12">
                    <button type="submit" class="btn btn-danger w-100"><?php echo _('Reset Password'); ?></button>
                </div>
            </div>
        </form><?php

        } else { ?>

        <p class="login-box-msg"><?php echo _('Username or Email Address'); ?></p>

        <form method="post">
            <?php echo $form->showCsrfField(); ?>
            <div class="input-group has-validation mb-3">
                <input type="text" class="form-control<?php echo $form->errorClass('user_identifier'); ?>" placeholder="<?php echo htmlspecialchars(_('Username or Email Address'), ENT_QUOTES, 'UTF-8'); ?>" maxlength="100" name="user_identifier" id="<?php echo $form->fieldId('user_identifier'); ?>"<?php echo $form->errorAttributes('user_identifier'); ?><?php if (!DomainMOD\System::$error_shown && $_SERVER['REQUEST_METHOD'] !== 'POST') echo ' autofocus'; // not when there's an error to read first ?>>
                <?php echo $form->errorFeedback('user_identifier'); ?>
            </div>
            <div class="row">
                <div class="col-12">
                    <button type="submit" class="btn btn-danger w-100"><?php echo _('Reset Password'); ?></button>
                </div>
                <!-- /.col -->
            </div>
        </form><?php

        } ?>
    </div>
    <!-- /.login-card-body -->
</div>
<p class="mt-3 mb-1">
    <a href="./"><?php echo _('Sign In'); ?></a>
</p>
<?php require_once DIR_INC . '/layout/footer-login.inc.php'; ?>
</body>
</html>
