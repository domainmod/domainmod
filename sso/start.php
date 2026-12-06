<?php
/**
 * /sso/start.php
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
$two_factor = new DomainMOD\TwoFactor();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/sso.inc.php';

/*
 * Starts a single sign-on flow (see .data/plans/SSO-PLAN.local.md, "The sign-in flow"), always from a POST with the
 * session's token, so another site can't start one into an account it chose. The purpose is sign_in (the sign-in
 * page's button), link (Settings -> Security, for a password session holding the fresh password permission), or
 * link_code (a link code from an administrator, already moved into this session by sso/link.php). Rather than
 * redirecting, it answers with a short same-origin page that sends the browser on as a new navigation, so neither the
 * Content Security Policy's form-action nor a provider that hands off to another identity provider can block it.
 */
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$pdo = $deeb->cnxx;

$refuse = function ($message, $to = null) {
    $_SESSION['s_message_danger'] .= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '<BR>';
    header('Location: ' . ($to ?? WEB_ROOT . '/'));
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . WEB_ROOT . '/');
    exit;
}
(new DomainMOD\Csrf())->check(WEB_ROOT . '/');

$purpose = is_string($_POST['purpose'] ?? null) ? $_POST['purpose'] : '';
if (!in_array($purpose, array('sign_in', 'link', 'link_code'), true)) $refuse(_('Single sign-on failed.'));
$back = $purpose === 'link' ? WEB_ROOT . '/settings/security/' : WEB_ROOT . '/';

// A sign-in refused here, before the browser goes to the provider, is recorded in the Sign-in Log with no user, only for
// a session that isn't signed in (a signed-in session's sign-in POST goes to the Dashboard, or gets the refusal, as
// before, and records nothing)
$log_refusals = $purpose === 'sign_in' && ($_SESSION['s_is_logged_in'] ?? 0) != 1;
$record_refusal = function ($refusal) use ($log_refusals) {
    if ($log_refusals) DomainMOD\SignInLog::record('failed', 0, '', 'sso', 'sso_start_' . $refusal);
};

try {
    $settings = DomainMOD\Sso::settings($pdo);
    $provider = DomainMOD\Sso::isAvailableNow($pdo) ? DomainMOD\Sso::provider($pdo) : false;
    $problem = DomainMOD\Sso::localProblem($pdo, $settings, $provider, true);
} catch (Throwable $e) {
    $problem = 'unavailable';
}
if ($problem !== '') {
    $record_refusal($problem);
    $refuse(DomainMOD\Sso::problemMessage($problem), $back);
}

// Over HTTPS only, at the Full DomainMOD URL's own host and port, so the callback reaches this session's host
if (!DomainMOD\Sso::requestIsHttps($settings['full_url'])) {
    $record_refusal('https');
    $refuse(DomainMOD\Sso::problemMessage('https'), $back);
}
if (!DomainMOD\Sso::hostMatches($settings['full_url'], $_SERVER['HTTP_HOST'] ?? '')) {
    $record_refusal('host');
    $_SESSION['s_message_danger'] .= sprintf(htmlspecialchars(_('Single sign-on only works at %s.'), ENT_QUOTES, 'UTF-8'),
        '<a href="' . htmlspecialchars(DomainMOD\Sso::signOutReturn($settings['full_url']), ENT_QUOTES, 'UTF-8') . '">'
        . $layout->ltr(DomainMOD\Sso::baseUrl($settings['full_url'])) . '</a>') . '<BR>';
    header('Location: ' . WEB_ROOT . '/');
    exit;
}

// A copy too old to trust, or due its hourly refresh, is refreshed first (claimed, so a provider that's down isn't asked
// on every sign-in). A copy too old that can't be refreshed stops here.
if (DomainMOD\Sso::isStale($provider)) {
    $refreshed = DomainMOD\Sso::refresh($pdo, $provider, DomainMOD\Sso::CACHE_KID_REFRESH);
    if ($refreshed === false) {
        $record_refusal('stale');
        $refuse(DomainMOD\Sso::problemMessage('stale'), $back);
    }
    $provider = $refreshed;
} elseif (DomainMOD\Sso::isDue($provider)) {
    $refreshed = DomainMOD\Sso::refresh($pdo, $provider, DomainMOD\Sso::CACHE_REFRESH);
    if ($refreshed !== false) $provider = $refreshed;
}

$now = time();
$extra = array();

if ($purpose === 'sign_in') {

    $system->loginCheck();

} elseif ($purpose === 'link') {

    // A password session, with the fresh password permission Settings -> Security gave it for linking
    $system->authCheck();
    if (DomainMOD\Sso::isSsoSession($_SESSION)) $refuse(_('Single sign-on failed.'), $back);
    $user_id = (int) $_SESSION['s_user_id'];
    $hash = (string) $_SESSION['s_stored_hash'];
    $stamp = (string) ($_SESSION['s_two_factor_stamp'] ?? '');
    if (!$two_factor->hasPermission('sso_link', $user_id, $hash, $stamp, $now)) {
        $refuse(_('Enter your current password first.'), $back);
    }
    $identity = new DomainMOD\SsoIdentity($pdo);
    $locked = DomainMOD\Sso::lockForPassword($pdo, $user_id);
    $user_row = $identity->lockUser($user_id);
    if ($locked['refused'] !== '' || !$user_row || (int) $user_row['sso_allowed'] !== 1
        || $identity->linkFor($user_id, $provider['issuer'])) {
        $refuse(_('Single sign-on failed.'), $back);
    }
    $two_factor->usePermission('sso_link');
    $extra = array('user_id' => $user_id, 'password_hash' => $hash, 'stamp' => $stamp);

} else {

    // The link code this session opened on sso/link.php (by its id, never the code itself in a form)
    $link_id = is_string($_POST['link_id'] ?? null) ? $_POST['link_id'] : '';
    $opened = $_SESSION['s_sso_link_codes'][$link_id] ?? null;
    if (!is_array($opened) || $now - (int) $opened['time'] >= DomainMOD\Sso::LINK_CODE_SECONDS) $refuse(_('Single sign-on failed.'));
    if (($_SESSION['s_is_logged_in'] ?? 0) == 1 && (int) ($_SESSION['s_user_id'] ?? 0) !== (int) $opened['user_id']) {
        $refuse(_('Sign out first, then open the link again.'));
    }
    $extra = array('user_id' => (int) $opened['user_id'], 'code' => (string) $opened['code'], 'link_id' => $link_id);

}

// A session ID fixed in the browser beforehand never holds the pending entry
if (!session_regenerate_id(true)) {
    $record_refusal('session');
    $refuse(DomainMOD\Sso::problemMessage('unavailable'), $back);
}

$address = DomainMOD\Sso::begin($provider, $settings, $purpose, $extra, $now);
if ($address === false) {
    $record_refusal('begin');
    $refuse(DomainMOD\Sso::problemMessage('generation'), $back);
}
$name = DomainMOD\Sso::displayName($provider);
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <meta http-equiv="refresh" content="0;url=<?php echo htmlspecialchars($address, ENT_QUOTES, 'UTF-8'); ?>">
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag('login'); ?>
<?php require_once DIR_INC . '/layout/header-login.inc.php'; ?>

<div class="card card-outline card-danger">
    <div class="card-body login-card-body">
        <p class="login-box-msg"><a href="<?php echo htmlspecialchars($address, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $name !== '' ? sprintf(htmlspecialchars(_('Continue to %s'), ENT_QUOTES, 'UTF-8'), $layout->ltr($name))
            : htmlspecialchars(_('Continue to the provider'), ENT_QUOTES, 'UTF-8'); ?></a></p>
    </div>
</div>

<?php require_once DIR_INC . '/layout/footer-login.inc.php'; ?>
</body>
</html>
