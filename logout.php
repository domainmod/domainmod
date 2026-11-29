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
    $address = htmlspecialchars($provider_logout, ENT_QUOTES, 'UTF-8'); ?>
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
    exit;
}

header('Location: ' . $web_root . "/");
exit;
