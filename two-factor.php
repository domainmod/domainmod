<?php
/**
 * /two-factor.php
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

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();
$login = new DomainMOD\Login();
$form = new DomainMOD\Form();
$two_factor = new DomainMOD\TwoFactor();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/two-factor.inc.php';

/*
 * The second sign-in step. index.php sends a user here once their password is right and they have two-factor sign-in
 * on, with only s_two_factor_pending set (nothing that signs the session in), and this page signs them in once their
 * authenticator code or a recovery code is right.
 */
$system->loginCheck();

// The restore generation as this request first finds it, for the pending step's Sign-in Log rows (see below)
DomainMOD\SignInLog::requestGeneration();

$pending = $_SESSION['s_two_factor_pending'] ?? null;
$now = time();

/*
 * Records a Sign-in Log row for the pending step's user, who is kept only while the restore generation the step started
 * under is still current (a restore could give the id to another account, see DomainMOD\SignInLog::sessionIdentity()).
 * The detail stays as given, so its folding and cap class do too.
 */
$record_pending = function ($detail) use (&$pending) {
    list($row_user_id, $row_username) = DomainMOD\SignInLog::sessionIdentity($pending['generation'] ?? '',
        (int) ($pending['user_id'] ?? 0), (string) ($pending['username'] ?? ''));
    DomainMOD\SignInLog::record('failed', $row_user_id, $row_username, 'password', $detail, true);
};

if (!is_array($pending)) {

    header('Location: ' . WEB_ROOT . '/');
    exit;

}

if ($now - (int) $pending['time'] > DomainMOD\TwoFactor::PENDING_SECONDS || $now < (int) $pending['time']) {

    $record_pending('expired');
    unset($_SESSION['s_two_factor_pending']);
    $_SESSION['s_message_danger'] .= _('Your sign-in attempt has expired. Please sign in again.') . '<BR>';
    header('Location: ' . WEB_ROOT . '/');
    exit;

}

// The account as it is now, which has to be the one the password was checked against
try {
    $state = $two_factor->isAvailableNow() ? $two_factor->getState($pending['user_id']) : false;
} catch (\Throwable $e) {
    $state = false;
}

if (!$state || !$two_factor->isOn($state) || !hash_equals((string) $state['password'], (string) $pending['password_hash'])
    || !hash_equals((string) $state['stamp'], (string) $pending['stamp'])) {

    $record_pending('expired');
    unset($_SESSION['s_two_factor_pending']);
    $_SESSION['s_message_danger'] .= _('Your sign-in attempt has expired. Please sign in again.') . '<BR>';
    header('Location: ' . WEB_ROOT . '/');
    exit;

}

$secret_readable = $two_factor->decodeSecret($state['secret'], $state['id']) !== false;
$use_recovery = !$secret_readable || ($_GET['recovery'] ?? '') === '1' || ($_POST['recovery'] ?? '') === '1';
$locked = $two_factor->isLocked($state, $now);
$can_remember = DomainMOD\TwoFactor::canRememberDevices($state['full_url']);

if ($_SERVER['REQUEST_METHOD'] == 'POST' && !$locked) {

    $csrf = new DomainMOD\Csrf();
    $csrf->check('two-factor.php');

    $code = is_string($_POST['code'] ?? null) ? $_POST['code'] : '';
    $remember = $can_remember && ($_POST['remember'] ?? '') === '1';
    $context = $two_factor->context($state, $pending['password_hash'], false);
    $pdo = $deeb->cnxx;

    /*
     * The same locked checks the password step made (see .data/plans/SSO-PLAN.local.md, "Per user"): the settings row,
     * then the provider's row with a locking read, then the user's. A code step that no longer passes them (Password
     * Sign-In turned off, Administrators Only, or the account renamed) ends without counting a wrong code, and a right
     * code finishes only while they pass, saving ever_signed_in and, when nothing is left to do, password_proven in the
     * same transaction that uses the code, with the recovery codes left counted there too.
     */
    $context['with_provider'] = true;
    $context['failure_check'] = function () use ($pdo, $pending) {
        $locked = DomainMOD\Sso::lockForPassword($pdo, $pending['user_id']);
        return $locked['refused'] === '' && $locked['user'] && (string) $locked['user']['username'] === (string) $pending['username'];
    };
    $finish = function ($used) use ($pdo, $pending, $state, $two_factor) {
        $locked = DomainMOD\Sso::lockForPassword($pdo, $pending['user_id']);
        if ($locked['refused'] !== '') return 'refused_' . $locked['refused'];
        if (!$locked['user'] || (string) $locked['user']['username'] !== (string) $pending['username']) return 'expired';
        // (both flags are sign-in bookkeeping, in ChangeHistory::NEVER, written wherever their columns exist)
        $flags = array();
        if (array_key_exists('ever_signed_in', $locked['user'])) $flags[] = "ever_signed_in = '1'";
        if (array_key_exists('password_proven', $locked['user']) && $two_factor->pendingSteps($state) === array()) $flags[] = "password_proven = '1'";
        if ($flags) {
            $stmt = $pdo->prepare("
                UPDATE users
                SET update_time = update_time, " . implode(', ', $flags) . "
                WHERE id = :user_id");
            $stmt->bindValue('user_id', (int) $pending['user_id'], PDO::PARAM_INT);
            $stmt->execute();
        }
        return array('secret' => $used['secret'], 'codes_left' => $two_factor->remainingCodes($pending['user_id']),
            'db_version' => $locked['settings']['db_version'] ?? null, 'csrf_token' => bin2hex(random_bytes(32)));
    };

    if ($code === '') {

        $form->addFieldError('code', $use_recovery ? _('Enter a recovery code') : _('Enter the code from your authenticator app'));

    } elseif (!session_regenerate_id(true)) {

        // Checked before the code is used, so a recovery code isn't spent on a sign-in that can't finish
        $_SESSION['s_message_danger'] .= _('Login Failed') . '<BR>';
        $record_pending('not_finished');

    } else {

        // The secret as the code check leaves it (it may have been saved again encrypted), for remembering the device
        $checked = $two_factor->useCode($context, $code, $now, false, $finish);

        if ($checked['result'] === 'ok') {

            unset($_SESSION['s_two_factor_pending']);

            // The session ID was replaced just before the code was used
            if ($login->completeSignIn($state['id'], $pending['username'], $pending['password_hash'],
                array('stamp' => $state['stamp'], 'verified' => 1), true, array('db_version' => $checked['change']['db_version'],
                'csrf_token' => $checked['change']['csrf_token'], 'method' => 'password'))) {

                // A restore renews every MFA stamp, so a pending step that got this far is still the same account.
                // checks.php writes the pair row once the sign-in has no steps left (see DomainMOD\SignInLimit::writePair()).
                $_SESSION['s_sign_in_pair_pending'] = 1;
                DomainMOD\SignInLog::record('sign_in', (int) $state['id'], (string) $pending['username'], 'password',
                    $checked['type'] === 'recovery' ? 'recovery_code' : 'mfa');

                // The sign-in has just checked the password, so a restricted session's replacement step (the secret
                // can't be decrypted) doesn't ask for it again for the next 10 minutes
                if (in_array('replace', $two_factor->pendingSteps($state), true)) {
                    $two_factor->grantPermission('replace', $state['id'], $pending['password_hash'], $state['stamp'], $now);
                }

                if ($checked['type'] === 'recovery') {

                    $two_factor->grantRecoveryPermission($state['id'], $state['stamp']);
                    $codes_left = (int) $checked['change']['codes_left'];
                    $_SESSION['s_message_warning'] .= sprintf(ngettext('You signed in with a recovery code. You have %d recovery code left.',
                        'You signed in with a recovery code. You have %d recovery codes left.', $codes_left), $codes_left)
                        . ' <a href="' . htmlspecialchars(WEB_ROOT . '/settings/security/', ENT_QUOTES, 'UTF-8') . '">'
                        . _('Set up a new authenticator') . '</a>.<BR>';

                }

                $token = false;
                if ($remember) {
                    $context['secret'] = $checked['change']['secret'];
                    $token = $two_factor->rememberDevice($context, $now, $state['full_url'])['token'];
                }
                if (is_string($token)) {
                    setcookie(DomainMOD\TwoFactor::deviceCookieName($context['user_id']), $token, array(
                        'expires' => $now + DomainMOD\TwoFactor::REMEMBER_DAYS * 86400,
                        'path' => DomainMOD\TwoFactor::deviceCookiePath(), 'secure' => true, 'httponly' => true,
                        'samesite' => 'Lax'));
                }

                if (($pending['language'] ?? '') !== '') $_SESSION['s_default_language'] = $pending['language'];
                header('Location: checks.php');
                exit;

            }

            $_SESSION['s_message_danger'] .= _('Login Failed') . '<BR>';
            $record_pending('not_finished');
            header('Location: ' . WEB_ROOT . '/');
            exit;

        } elseif ($checked['result'] === 'unreadable') {

            $use_recovery = true;
            $secret_readable = false;

        } elseif ($checked['result'] === 'lockout' || $checked['result'] === 'locked') {

            // Only the wrong code that set the lock sends the email, after showing this page again (still pending, so it
            // shows the lock), so a slow mail server can't keep the page waiting
            if ($checked['result'] === 'lockout') {
                // This wrong code set the lock: recorded here, and not again when the next page shows the lock
                $record_pending('mfa_locked');
                $_SESSION['s_two_factor_pending']['lock_recorded'] = 1;
                $two_factor->redirectThenNotice('two-factor.php', 'locked', $state);
            }
            $locked = true;
            $state = $two_factor->getState($state['id']) ?: $state;

        } elseif ($checked['result'] === 'refused_password_sign_in' || $checked['result'] === 'refused_admins_only') {

            $record_pending($checked['result'] === 'refused_admins_only' ? 'admins_only' : 'password_off');
            unset($_SESSION['s_two_factor_pending']);
            $_SESSION['s_message_danger'] .= htmlspecialchars($checked['result'] === 'refused_admins_only'
                ? _('Only administrators can sign in with a password now.') : _('Your account no longer signs in with a password.'), ENT_QUOTES, 'UTF-8') . '<BR>';
            header('Location: ' . WEB_ROOT . '/');
            exit;

        } elseif ($checked['result'] === 'expired' || strpos((string) $checked['result'], 'refused_') === 0) {

            $record_pending('expired');
            unset($_SESSION['s_two_factor_pending']);
            $_SESSION['s_message_danger'] .= _('Your sign-in attempt has expired. Please sign in again.') . '<BR>';
            header('Location: ' . WEB_ROOT . '/');
            exit;

        } else {

            $_SESSION['s_two_factor_pending']['wrong'] = (int) $pending['wrong'] + 1;

            if ($_SESSION['s_two_factor_pending']['wrong'] >= DomainMOD\TwoFactor::PENDING_MAX_WRONG) {

                // The wrong code that ends the attempt is one row, this one
                $record_pending('mfa_too_many');
                unset($_SESSION['s_two_factor_pending']);
                $_SESSION['s_message_danger'] .= _('Too many wrong codes. Please sign in again.') . '<BR>';
                header('Location: ' . WEB_ROOT . '/');
                exit;

            }

            $record_pending('mfa_wrong');
            $form->addFieldError('code', $use_recovery ? _('That recovery code is not right.') : _('That code is not right.'));

        }

    }

}

/*
 * The page is about to show the lock (and drop the pending attempt): recorded once per attempt, for a GET or a POST
 * with this session's security token, but not on the page that follows the wrong code that set the lock, which was
 * recorded as mfa_locked
 */
if ($locked && empty($pending['lock_recorded']) && empty($_SESSION['s_two_factor_pending']['lock_recorded'])
    && ($_SERVER['REQUEST_METHOD'] !== 'POST' || (new DomainMOD\Csrf())->isValid())) {
    $record_pending('mfa_still_locked');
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
    <div class="card-body login-card-body"><?php

        if ($locked) {

            // The lock outlasts this sign-in attempt, so the user signs in again once it's over
            unset($_SESSION['s_two_factor_pending']);
            $minutes_left = max(1, (int) ceil(((int) $state['locked_until'] - $now) / 60)); ?>

            <p class="login-box-msg"><?php echo sprintf(ngettext('Too many wrong codes were entered. Please sign in again in %d minute.',
                'Too many wrong codes were entered. Please sign in again in %d minutes.', $minutes_left), $minutes_left); ?></p><?php

        } else {

            if (!$secret_readable) { ?>

                <p class="login-box-msg"><?php echo _("Your authenticator code can't be checked right now. Please use one of your recovery codes."); ?></p><?php

            } elseif ($use_recovery) { ?>

                <p class="login-box-msg"><?php echo _('Enter one of your recovery codes.'); ?></p><?php

            } else { ?>

                <p class="login-box-msg"><?php echo _('Enter the code from your authenticator app.'); ?></p><?php

            } ?>

            <form action="two-factor.php" method="post">
                <?php echo $form->showCsrfField(); ?>
                <?php if ($use_recovery) { ?><input type="hidden" name="recovery" value="1"><?php } ?>
                <div class="input-group has-validation mb-3"><?php
                    if ($use_recovery) { ?>
                    <input type="text" class="form-control<?php echo $form->errorClass('code'); ?>" placeholder="<?php echo htmlspecialchars(_('Recovery Code'), ENT_QUOTES, 'UTF-8'); ?>" name="code" id="<?php echo $form->fieldId('code'); ?>" maxlength="30" autocomplete="off" autocapitalize="characters" spellcheck="false" dir="ltr"<?php echo $form->errorAttributes('code'); ?><?php if (!DomainMOD\System::$error_shown) echo ' autofocus'; ?>><?php
                    } else { ?>
                    <input type="text" class="form-control<?php echo $form->errorClass('code'); ?>" placeholder="<?php echo htmlspecialchars(_('Code'), ENT_QUOTES, 'UTF-8'); ?>" name="code" id="<?php echo $form->fieldId('code'); ?>" maxlength="7" autocomplete="one-time-code" inputmode="numeric" dir="ltr"<?php echo $form->errorAttributes('code'); ?><?php if (!DomainMOD\System::$error_shown) echo ' autofocus'; ?>><?php
                    } ?>
                    <?php echo $form->errorFeedback('code'); ?>
                </div><?php

                if ($can_remember) { ?>

                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="remember" value="1" id="domainmod-remember-device">
                    <label class="form-check-label" for="domainmod-remember-device"><?php echo sprintf(_('Remember This Device for %d Days'), DomainMOD\TwoFactor::REMEMBER_DAYS); ?></label>
                </div><?php

                } ?>

                <div class="row">
                    <div class="col-8">
                        &nbsp;
                    </div>
                    <!-- /.col -->
                    <div class="col-4">
                        <button type="submit" class="btn btn-danger w-100"><?php echo _('Verify'); ?></button>
                    </div>
                    <!-- /.col -->
                </div>
            </form><?php

        } ?>
    </div>
    <!-- /.login-card-body -->
</div>

<BR>
<p class="mb-1"><?php

    if (!$locked && $secret_readable) {

        if ($use_recovery) { ?>

            <a href="two-factor.php"><?php echo _('Use the Authenticator App'); ?></a><BR><?php

        } else { ?>

            <a href="two-factor.php?recovery=1"><?php echo _('Use a Recovery Code'); ?></a><BR><?php

        }

    } ?>

</p>
<?php
// Cancel posts with the security token, so logout.php can record the cancelled step (following a link never writes a row)
echo '<div class="mb-1">' . $layout->postButton('logout.php', _('Cancel'), 'secondary', '', array('cancel' => '1'),
    array('class' => 'btn btn-link p-0 align-baseline')) . '</div>';
?>

<?php require_once DIR_INC . '/layout/footer-login.inc.php'; ?>
</body>
</html>
