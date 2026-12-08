<?php
/**
 * /logout.php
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

// The page's length is sent with it (below), so it's never compressed after that length is worked out
ini_set('zlib.output_compression', '0');

// No database, only DEMO_INSTALLATION, so the demo records nothing in the Sign-in Log
require_once DIR_INC . '/config-demo.inc.php';

/*
 * Signing out is a POST with the session's token (the Logout forms and the code step's Cancel), so following a link,
 * such as a link prefetcher does, never changes the session: not a signed-in one, not a sign-in under way (a code step,
 * a single sign-on, or a sign-in form's token). A GET ends only a session that DomainMOD has already ended itself and
 * sent here (one that failed its checks, see DomainMOD\SignInLog::sessionEnded(), or a finished restore). Any other GET
 * changes nothing and goes back to where the session was (the Dashboard when signed in, the code step while it's
 * waiting, and otherwise the sign-in page), and a POST without the token does the same with a message (see
 * DomainMOD\Csrf::checkPost(), which reads nothing from the database here).
 */
$logout_signed_in = ($_SESSION['s_is_logged_in'] ?? 0) == 1;
$logout_code_step = !$logout_signed_in && is_array($_SESSION['s_two_factor_pending'] ?? null);
$logout_ended = !empty($_SESSION['s_sign_in_log_ended']) || is_array($_SESSION['s_restore_signin'] ?? null);
if (!$logout_ended) {
    (new DomainMOD\Csrf())->checkPost(WEB_ROOT . ($logout_signed_in ? '/dashboard/' : ($logout_code_step ? '/two-factor.php' : '/')));
}

// Signing out never touches the database, so it always works, even during a restore or an upgrade (this file takes no
// restore lock, see _includes/restore-gate.inc.php)
// A web restore or Finish Restore that finished leaves its sign-in messages in the session before sending the
// administrator here (admin/backup/index.php), so the sign-in page can show them, once. Only the server sets them, so
// they can't be supplied from outside.
$restore_signin = is_array($_SESSION['s_restore_signin'] ?? null) ? $_SESSION['s_restore_signin'] : null;

/*
 * "Also Sign Out of" (see .data/plans/SSO-PLAN.local.md, "Sign-out"): only when the user signs out themselves, with the
 * Logout form's POST and its token, checked against the session (still no database read). The ID token and the
 * provider's end-session address come from the session, which is cleared first, as always, and the browser is then
 * sent on through a short same-origin page. A plain link, or a session that ends on its own, ends only DomainMOD's.
 */
$provider_logout = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (new DomainMOD\Csrf())->isValid()
    && (string) ($_SESSION['s_sso_id_token'] ?? '') !== '' && (string) ($_SESSION['s_sso_end_session'] ?? '') !== '') {
    $end_session = (string) $_SESSION['s_sso_end_session'];
    $provider_logout = $end_session . (strpos($end_session, '?') === false ? '?' : '&') . http_build_query(array(
        'id_token_hint' => (string) $_SESSION['s_sso_id_token'],
        'post_logout_redirect_uri' => (string) ($_SESSION['s_sso_logout_return'] ?? '')), '', '&', PHP_QUERY_RFC3986);
}

/*
 * The Sign-in Log's row (see DomainMOD\SignInLog), read from the session before it's cleared and written only after the
 * whole response has gone (below): a sign-out for a signed-in session, or a cancelled code step for a pending one, but
 * only from the code step's Cancel POST with this session's token, so following a link never writes a row. Nothing
 * after a finished restore, whose session belonged to the replaced database, or once DomainMOD has recorded that it
 * ended the session.
 */
$sign_in_log_row = null;
if ($restore_signin === null && empty($_SESSION['s_sign_in_log_ended'])) {
    if (($_SESSION['s_is_logged_in'] ?? 0) == 1) {
        $sign_in_log_row = array('event' => 'sign_out', 'detail' => 'user', 'user_id' => (int) ($_SESSION['s_user_id'] ?? 0),
            'username' => (string) ($_SESSION['s_username'] ?? ''), 'generation' => (string) ($_SESSION['s_sign_in_generation'] ?? ''),
            'method' => DomainMOD\Sso::isSsoSession($_SESSION) ? 'sso' : 'password');
    } elseif (is_array($_SESSION['s_two_factor_pending'] ?? null) && ($_POST['cancel'] ?? '') === '1'
        && (new DomainMOD\Csrf())->isValid()) {
        $sign_in_log_pending = $_SESSION['s_two_factor_pending'];
        $sign_in_log_row = array('event' => 'failed', 'detail' => 'mfa_cancelled', 'user_id' => (int) ($sign_in_log_pending['user_id'] ?? 0),
            'username' => (string) ($sign_in_log_pending['username'] ?? ''), 'generation' => (string) ($sign_in_log_pending['generation'] ?? ''),
            'method' => 'password');
    }
}

$_SESSION = array();

if (ini_get("session.use_cookies")) {

    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);

}

session_destroy();

if ($restore_signin !== null) {
    // A new session, with a new id, holding only the messages
    session_id(session_create_id());
    session_start();
    foreach (array('danger' => 's_message_danger', 'success' => 's_message_success') as $kind => $key) {
        $_SESSION[$key] = '';
        foreach ((array) ($restore_signin[$kind] ?? array()) as $message) {
            if ((string) $message !== '') $_SESSION[$key] .= htmlspecialchars((string) $message, ENT_QUOTES, 'UTF-8') . '<BR>';
        }
    }
}

if ($provider_logout !== '' && strncasecmp($provider_logout, 'https://', 8) === 0) {
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    $address = htmlspecialchars($provider_logout, ENT_QUOTES, 'UTF-8');
    ob_start(); ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="refresh" content="0;url=<?php echo $address; ?>">
    <title><?php echo htmlspecialchars(SOFTWARE_TITLE, ENT_QUOTES, 'UTF-8'); ?></title>
</head>
<body>
    <p><a href="<?php echo $address; ?>"><?php echo htmlspecialchars(_('Continue signing out'), ENT_QUOTES, 'UTF-8'); ?></a></p>
</body>
</html><?php
    $logout_page = ob_get_clean();
} else {
    header('Location: ' . $web_root . "/");
    $logout_page = '';
}

/*
 * The whole response goes, and ends, before the Sign-in Log's row is tried, so a slow or missing database never holds up
 * signing out: copied from DomainMOD\TwoFactor::redirectThenNotice() rather than calling DomainMOD\System, which this file
 * never loads
 */
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
ignore_user_abort(true);
header('Connection: close');
// (only while output compression is off, since a server setting can keep it on whatever ini_set() asks)
if (in_array(strtolower(trim((string) ini_get('zlib.output_compression'))), array('', '0', 'off', 'false', 'no'), true)) {
    header('Content-Length: ' . strlen($logout_page));
}
echo $logout_page;
// A buffer that can't be removed is flushed instead, which ends the loop
while (ob_get_level() > 0) {
    if (!@ob_end_flush()) {
        @ob_flush();
        break;
    }
}
flush();
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

/*
 * Then the row, only while the restore lock file is held shared (without waiting, and never the database lock) with no
 * restore flag, on a short-lived connection of its own with a 2-second connect timeout. The session's user is kept only
 * while the restore generation it signed in under is still current (see DomainMOD\SignInLog::sessionIdentity()).
 */
if ($sign_in_log_row !== null && !DomainMOD\SignInLog::isOff()) {
    try {
        if (domainmod_restore_lock_file_only() && !domainmod_restore_flag_exists()) {
            list($sign_in_log_user_id, $sign_in_log_username, $sign_in_log_generation) = DomainMOD\SignInLog::sessionIdentity(
                $sign_in_log_row['generation'], $sign_in_log_row['user_id'], $sign_in_log_row['username']);
            // A sign-out keeps its own detail only when its session is checked, and otherwise gets the restore's. A
            // cancelled step keeps its own detail either way, so its folding and cap class stay the same.
            $sign_in_log_detail = $sign_in_log_row['event'] === 'sign_out' && $sign_in_log_generation !== ''
                ? $sign_in_log_generation : $sign_in_log_row['detail'];
            $sign_in_log_pdo = DomainMOD\Database::connect(array(PDO::ATTR_TIMEOUT => 2))[0];
            DomainMOD\SignInLog::record($sign_in_log_row['event'], $sign_in_log_user_id, $sign_in_log_username,
                $sign_in_log_row['method'], $sign_in_log_detail, $sign_in_log_row['user_id'] > 0, $sign_in_log_pdo);
        }
    } catch (\Throwable $e) {
        error_log('DomainMOD: the Sign-in Log could not be written: ' . $e->getMessage());
    }
}
exit;
