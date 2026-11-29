<?php
/**
 * /sso/link.php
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

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();
$form = new DomainMOD\Form();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/sso.inc.php';

/*
 * Linking a single sign-on account (see .data/plans/SSO-PLAN.local.md, "With a link code from an administrator" and
 * "Confirming a link"):
 *
 *   ?u=<user id>&code=<code>  a link code from an administrator: checked, moved into the session under its own random id
 *                             (after the session ID is replaced), and the browser sent on to ?open=<id> without the code,
 *                             before anything else runs, so the code never stays in the address bar. This page never
 *                             calls System::authCheck(), which would save the address with the code for checks.php.
 *   ?open=<id>                the opened code's page, with a button that starts the flow for that code only
 *   ?confirm=<id>             the identity the provider returned, to confirm with a POST before the link is written
 */
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$pdo = $deeb->cnxx;
$now = time();
$log = new DomainMOD\Log('/sso/link.php');
$identity = new DomainMOD\SsoIdentity($pdo);
$signed_in = ($_SESSION['s_is_logged_in'] ?? 0) == 1;
$home = $signed_in ? WEB_ROOT . '/settings/security/' : WEB_ROOT . '/';

$stop = function ($message) use ($home) {
    $_SESSION['s_message_danger'] .= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '<BR>';
    header('Location: ' . $home);
    exit;
};

try {
    $settings = DomainMOD\Sso::settings($pdo);
    $provider = DomainMOD\Sso::isAvailableNow($pdo) ? DomainMOD\Sso::provider($pdo) : false;
    $problem = DomainMOD\Sso::localProblem($pdo, $settings, $provider, true);
} catch (Throwable $e) {
    $problem = 'unavailable';
}
if ($problem !== '') $stop(DomainMOD\Sso::problemMessage($problem));
if (!DomainMOD\Sso::requestIsHttps($settings['full_url'])) $stop(DomainMOD\Sso::problemMessage('https'));
$name = DomainMOD\Sso::displayName($provider);

// The user a code or a confirmation is for, as a name for the page, or ''
$user_label = function ($user_id) use ($pdo) {
    $stmt = $pdo->prepare("SELECT first_name, last_name, username FROM users WHERE id = :user_id");
    $stmt->bindValue('user_id', (int) $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!$row) return '';
    return html_entity_decode(trim($row['first_name'] . ' ' . $row['last_name']), ENT_QUOTES, 'UTF-8') . ' (' . html_entity_decode($row['username'], ENT_QUOTES, 'UTF-8') . ')';
};

$mode = '';
$entry = null;
$entry_id = '';

if (isset($_GET['code'])) {

    // Before anything else: checked, moved into the session, and the code taken out of the address
    $code = is_string($_GET['code']) ? $_GET['code'] : '';
    $user_id = is_string($_GET['u'] ?? null) && ctype_digit($_GET['u']) ? (int) $_GET['u'] : 0;
    $stmt = $pdo->prepare("
        SELECT id, active, sso_allowed, identity_key, two_factor_stamp AS stamp, sso_link_code_hash, sso_link_code_until
        FROM users
        WHERE id = :user_id");
    $stmt->bindValue('user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!$user || (string) $user['active'] !== '1' || (int) $user['sso_allowed'] !== 1 || !DomainMOD\SsoIdentity::codeMatches($user, $code, $now)) {
        $log->warning('A single sign-on link code was refused', array('User ID' => $user_id));
        $stop(_("This link isn't valid any more. Ask your administrator for a new one."));
    }
    if ($signed_in && (int) ($_SESSION['s_user_id'] ?? 0) !== $user_id) $stop(_('Sign out first, then open the link again.'));
    if (!session_regenerate_id(true)) $stop(DomainMOD\Sso::problemMessage('unavailable'));

    $codes = is_array($_SESSION['s_sso_link_codes'] ?? null) ? $_SESSION['s_sso_link_codes'] : array();
    while (count($codes) >= DomainMOD\Sso::LINK_CODES_MAX) array_shift($codes);
    $open_id = DomainMOD\Sso::randomToken(16);
    $codes[$open_id] = array('user_id' => $user_id, 'code' => $code, 'time' => $now);
    $_SESSION['s_sso_link_codes'] = $codes;
    header('Location: ' . WEB_ROOT . '/sso/link.php?open=' . rawurlencode($open_id));
    exit;

} elseif (isset($_GET['open'])) {

    $entry_id = is_string($_GET['open']) ? $_GET['open'] : '';
    $entry = $_SESSION['s_sso_link_codes'][$entry_id] ?? null;
    if (!is_array($entry) || $now - (int) $entry['time'] >= DomainMOD\Sso::LINK_CODE_SECONDS) $stop(_("This link isn't valid any more. Ask your administrator for a new one."));
    $mode = 'open';

} else {

    $entry_id = is_string($_GET['confirm'] ?? null) ? $_GET['confirm'] : (is_string($_POST['confirm'] ?? null) ? $_POST['confirm'] : '');
    $entry = $_SESSION['s_sso_confirm'][$entry_id] ?? null;
    if (!is_array($entry) || $now - (int) $entry['time'] >= DomainMOD\Sso::CONFIRM_SECONDS || $now < (int) $entry['time']) {
        unset($_SESSION['s_sso_confirm'][$entry_id]);
        $stop(_('This sign-in has expired, so nothing was linked. Please try again.'));
    }
    $home = $entry['purpose'] === 'link' ? WEB_ROOT . '/settings/security/' : WEB_ROOT . '/';
    $mode = 'confirm';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        (new DomainMOD\Csrf())->check($home);
        // Used once, whatever happens
        unset($_SESSION['s_sso_confirm'][$entry_id]);
        if ($entry['purpose'] === 'link_code' && ($entry['link_id'] ?? '') !== '') unset($_SESSION['s_sso_link_codes'][$entry['link_id']]);
        if (!DomainMOD\RestoreGeneration::matches($entry['generation'] ?? '')) $stop(_('Single sign-on failed.'));
        // A Settings -> Security link needs the session to still be valid
        if ($entry['purpose'] === 'link' && $system->authCheckResult() !== 'valid') $stop(_('Single sign-on failed.'));

        $result = $identity->confirm($entry, $_SESSION);
        if (!$result['ok']) {
            $log->warning('A single sign-on link was refused', array('Reason' => $result['reason']));
            $stop($result['message']);
        }
        $log->info('Linked a single sign-on account', array('User ID' => (int) $entry['user_id']));
        if ($entry['purpose'] === 'link') {
            $linked = $name !== '' ? sprintf(_('Your %s account is linked.'), $name) : _('Your provider account is linked.');
        } else {
            $linked = $name !== '' ? sprintf(_('Your %s account is linked. You can now sign in with it.'), $name)
                : _('Your provider account is linked. You can now sign in with it.');
        }
        $_SESSION['s_message_success'] .= htmlspecialchars($linked, ENT_QUOTES, 'UTF-8') . '<BR>';
        header('Location: ' . $home);
        exit;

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
    <div class="card-body login-card-body"><?php

    if ($mode === 'open') { ?>

        <p class="login-box-msg"><?php echo $name !== '' ? sprintf(htmlspecialchars(_('Link your %1$s account to %2$s.'), ENT_QUOTES, 'UTF-8'),
            $layout->ltr($name), $layout->ltr($user_label($entry['user_id'])))
            : sprintf(htmlspecialchars(_('Link your provider account to %s.'), ENT_QUOTES, 'UTF-8'), $layout->ltr($user_label($entry['user_id']))); ?></p>
        <p><?php echo $name !== '' ? sprintf(htmlspecialchars(_('%s will ask you to sign in, so you can check which account you use.'), ENT_QUOTES, 'UTF-8'), $layout->ltr($name))
            : htmlspecialchars(_('The provider will ask you to sign in, so you can check which account you use.'), ENT_QUOTES, 'UTF-8'); ?></p>
        <form action="<?php echo htmlspecialchars(WEB_ROOT . '/sso/start.php', ENT_QUOTES, 'UTF-8'); ?>" method="post">
            <?php echo $form->showCsrfField(); ?>
            <input type="hidden" name="purpose" value="link_code">
            <input type="hidden" name="link_id" value="<?php echo htmlspecialchars($entry_id, ENT_QUOTES, 'UTF-8'); ?>">
            <button type="submit" class="btn btn-danger w-100"><?php echo $name !== '' ? sprintf(htmlspecialchars(_('Sign In With %s'), ENT_QUOTES, 'UTF-8'), $layout->ltr($name))
                : htmlspecialchars(_('Sign In With Single Sign-On'), ENT_QUOTES, 'UTF-8'); ?></button>
        </form><?php

    } else {

        // The token's email or name (cut to 100 characters), with the provider's subject identifier always beside it,
        // so two accounts with the same name or no email can still be told apart ?>
        <p class="login-box-msg"><?php echo sprintf(htmlspecialchars(_('Link the account %1$s to %2$s?'), ENT_QUOTES, 'UTF-8'),
            $layout->ltr($entry['shown'] !== '' ? $entry['shown'] . ' (' . $entry['subject'] . ')' : $entry['subject']),
            $layout->ltr($user_label($entry['user_id']))); ?></p>
        <form action="<?php echo htmlspecialchars(WEB_ROOT . '/sso/link.php', ENT_QUOTES, 'UTF-8'); ?>" method="post">
            <?php echo $form->showCsrfField(); ?>
            <input type="hidden" name="confirm" value="<?php echo htmlspecialchars($entry_id, ENT_QUOTES, 'UTF-8'); ?>">
            <button type="submit" class="btn btn-danger w-100"><?php echo _('Link the Account'); ?></button>
        </form><?php

    } ?>
    </div>
</div>

<BR>
<p class="mb-1">
    <a href="<?php echo htmlspecialchars($home, ENT_QUOTES, 'UTF-8'); ?>"><?php echo _('Cancel'); ?></a>
</p>

<?php require_once DIR_INC . '/layout/footer-login.inc.php'; ?>
</body>
</html>
