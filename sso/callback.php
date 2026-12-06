<?php
/**
 * /sso/callback.php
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
$login = new DomainMOD\Login();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';

/*
 * Where the provider sends the browser back (see .data/plans/SSO-PLAN.local.md, "The sign-in flow", steps 3 to 8). It
 * always ends with a redirect, so the code never stays in the address bar, and never shows why it refused beyond the
 * generic message (the reason goes to the debug log, which records this page without its query).
 */
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$pdo = $deeb->cnxx;
$log = new DomainMOD\Log('/sso/callback.php');

$pending = DomainMOD\Sso::takePending(is_string($_GET['state'] ?? null) ? $_GET['state'] : '');
$purpose = is_array($pending) ? $pending['purpose'] : 'sign_in';
$back = $purpose === 'link' ? WEB_ROOT . '/settings/security/' : WEB_ROOT . '/';

// A refused sign-in (purpose sign_in, with a pending entry) is recorded in the Sign-in Log, with the account when
// SsoIdentity::signIn() found one. Without a pending entry the purpose is unknown, so nothing is recorded, and a link
// flow is never counted as a failed sign-in.
$log_refusals = is_array($pending) && $purpose === 'sign_in';
$fail = function ($reason, $message = null, $user_id = 0, $username = '') use ($log, $back, $log_refusals) {
    $log->warning('Single sign-on refused', array('Reason' => $reason));
    if ($log_refusals) DomainMOD\SignInLog::record('failed', $user_id, $username, 'sso', 'sso_' . $reason);
    $_SESSION['s_message_danger'] .= htmlspecialchars($message ?? _('Single sign-on failed.'), ENT_QUOTES, 'UTF-8') . '<BR>';
    header('Location: ' . $back);
    exit;
};

if (!is_array($pending)) $fail('state');

try {
    $settings = DomainMOD\Sso::settings($pdo);
    $provider = DomainMOD\Sso::isAvailableNow($pdo) ? DomainMOD\Sso::provider($pdo) : false;
    $problem = DomainMOD\Sso::localProblem($pdo, $settings, $provider);
} catch (Throwable $e) {
    $problem = 'unavailable';
}
if ($problem !== '') $fail('problem_' . $problem, DomainMOD\Sso::problemMessage($problem));
if (!DomainMOD\Sso::requestIsHttps($settings['full_url'])) $fail('http');
if ((int) $provider['revision'] !== (int) $pending['revision']) $fail('revision');
if (!DomainMOD\RestoreGeneration::matches($pending['generation'] ?? '')) $fail('generation');
if ($purpose === 'sign_in' && ($_SESSION['s_is_logged_in'] ?? 0) == 1) $fail('signed_in');

// An error from the provider: its code is logged (only a short token of letters, digits, and underscores), its
// description never shown
if (isset($_GET['error'])) {
    $error = is_string($_GET['error']) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $_GET['error']) ? $_GET['error'] : 'unrecognised';
    $log->warning('The single sign-on provider returned an error', array('Error' => $error));
    $fail('provider_error');
}

// RFC 9207: an iss parameter must be the issuer, and must be there when the provider said it sends one
$iss = $_GET['iss'] ?? null;
if ($iss !== null && (!is_string($iss) || ($iss !== $provider['issuer']
    && !(DomainMOD\SsoToken::isGoogle($provider['issuer']) && $iss === DomainMOD\SsoToken::GOOGLE_ISSUER_SHORT)))) {
    $fail('iss');
}
if ($iss === null && !empty($pending['iss_supported'])) $fail('iss_missing');

// The redirect URI built from the live Full DomainMOD URL, checked before the code is sent
if (!hash_equals(DomainMOD\Sso::redirectUri($settings['full_url']), (string) $pending['redirect_uri'])) $fail('redirect_uri');

$code = $_GET['code'] ?? null;
if (!is_string($code) || $code === '' || strlen($code) > 2048) $fail('code');

$secret = DomainMOD\Sso::secret($provider);
if (!$secret->isReadable() || $secret->value === '') $fail('secret', DomainMOD\Sso::problemMessage('secret'));

$id_token = DomainMOD\Sso::exchange($provider, $pending, $code, $secret->value);
if ($id_token === false) $fail('token_request');

$now = time();
$verified = DomainMOD\SsoToken::verify($id_token, DomainMOD\Sso::keys($provider), $provider['issuer'], $provider['client_id'],
    $pending['nonce'], $now, (int) $provider['require_mfa'] === 1);
if (!$verified['ok'] && $verified['reason'] === 'unknown_kid') {
    // A key the stored set doesn't have (the provider rotated its keys): refreshed at most every five minutes, and the
    // token checked once more only against a saved set whose row still has the revision this flow started with
    $refreshed = DomainMOD\Sso::refresh($pdo, $provider, DomainMOD\Sso::CACHE_KID_REFRESH);
    if ($refreshed !== false && (int) $refreshed['revision'] === (int) $pending['revision']) {
        $provider = $refreshed;
        $verified = DomainMOD\SsoToken::verify($id_token, DomainMOD\Sso::keys($provider), $provider['issuer'], $provider['client_id'],
            $pending['nonce'], $now, (int) $provider['require_mfa'] === 1);
    }
}
if (!$verified['ok']) $fail('token_' . $verified['reason']);

if ($purpose === 'sign_in') {

    // The session ID is replaced before anything is written, so a failed replacement refuses the sign-in first
    if (!session_regenerate_id(true)) $fail('session_id');

    $identity = new DomainMOD\SsoIdentity($pdo);
    $result = $identity->signIn($pending, $verified);
    if (!$result['ok']) $fail($result['reason'], $result['message'], $result['user_id'] ?? 0, $result['username'] ?? '');

    $user = $result['user'];
    $sso = array('time' => $now, 'revision' => $result['revision'], 'generation' => $pending['generation']);
    // "Also Sign Out of" keeps the ID token, the end-session address, and the return address in the session only
    if ((int) $result['provider']['provider_logout'] === 1 && ($pending['end_session_endpoint'] ?? '') !== '') {
        $sso += array('id_token' => $id_token, 'end_session' => $pending['end_session_endpoint'],
            'logout_return' => DomainMOD\Sso::signOutReturn($settings['full_url']));
    }
    $login->completeSignIn((int) $user['id'], $user['username'], $user['password'],
        array('stamp' => (string) $user['stamp'], 'verified' => 1), true,
        array('db_version' => $result['db_version'], 'csrf_token' => $result['csrf_token'], 'method' => 'sso', 'sso' => $sso));
    $log->info('Signed in with single sign-on', array('User ID' => (int) $user['id'], 'How' => $result['how']));
    $sign_in_details = array('linked' => 'sso_linked', 'email' => 'sso_email', 'create' => 'sso_created');
    DomainMOD\SignInLog::record('sign_in', (int) $user['id'], (string) $user['username'], 'sso',
        $sign_in_details[$result['how']] ?? 'sso_linked');

    header('Location: ' . WEB_ROOT . '/checks.php');
    exit;

}

/*
 * A link (Settings -> Security or a link code): the identity is kept for five minutes as its own confirmation entry,
 * and sso/link.php shows it and takes the confirming POST. A link never signs anyone in.
 */
$claims = $verified['claims'];
$shown = DomainMOD\SsoIdentity::claimString($claims, 'email');
if ($shown === null || $shown === '') $shown = DomainMOD\SsoIdentity::claimString($claims, 'name') ?? '';
$confirm_id = DomainMOD\Sso::randomToken(16);
$confirmations = is_array($_SESSION['s_sso_confirm'] ?? null) ? $_SESSION['s_sso_confirm'] : array();
foreach ($confirmations as $id => $entry) {
    if (!is_array($entry) || $now - (int) ($entry['time'] ?? 0) >= DomainMOD\Sso::CONFIRM_SECONDS) unset($confirmations[$id]);
}
while (count($confirmations) >= DomainMOD\Sso::PENDING_MAX) array_shift($confirmations);
$confirmations[$confirm_id] = array(
    'time' => $now,
    'purpose' => $purpose,
    'user_id' => (int) $pending['user_id'],
    'issuer' => (string) $provider['issuer'],
    'subject' => (string) $verified['subject'],
    'shown' => mb_substr(DomainMOD\SsoIdentity::withoutFourByte($shown), 0, 100, 'UTF-8'),
    'revision' => (int) $pending['revision'],
    'generation' => (string) $pending['generation'],
    'redirect_uri' => (string) $pending['redirect_uri'],
    'password_hash' => (string) ($pending['password_hash'] ?? ''),
    'stamp' => (string) ($pending['stamp'] ?? ''),
    'code' => (string) ($pending['code'] ?? ''),
    'link_id' => (string) ($pending['link_id'] ?? ''));
$_SESSION['s_sso_confirm'] = $confirmations;

header('Location: ' . WEB_ROOT . '/sso/link.php?confirm=' . rawurlencode($confirm_id));
exit;
