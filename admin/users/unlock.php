<?php
/**
 * /admin/users/unlock.php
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
//@formatter:off
?>
<?php
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$two_factor = new DomainMOD\TwoFactor();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';

/*
 * Ends a user's sign-in locks (admin/users/edit.php's Unlock button, a POST): the password lock on their name and MFA's
 * code-step lock. The session's admin and read-only flags are only loaded at sign-in, so TwoFactor::adminUnlock() checks
 * them again in the database, and refuses if they've changed. Address locks can't be ended here, since the limits only
 * hold hashed addresses.
 */
$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$csrf = new DomainMOD\Csrf();
$csrf->checkPost(WEB_ROOT . '/admin/users/');
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/'); // read-only users can't delete or change data

$uid = (int) ($_POST['uid'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] != 'POST' || DEMO_INSTALLATION == true || !$two_factor->isAvailableNow()) {

    $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
    header('Location: index.php');
    exit;

}

// (the session goes in too, so an SSO session's provider checks are made on the locked rows, see TwoFactor::lockAdmin())
$result = $two_factor->adminUnlock($_SESSION['s_user_id'], $_SESSION['s_stored_hash'] ?? '', $_SESSION['s_two_factor_stamp'] ?? '', $uid, $_SESSION);

if (is_array($result)) {

    $unlocked_name = $result['user']['username'];
    if ($result['name']) {
        $_SESSION['s_message_success'] .= sprintf(_('The password and MFA locks for %s were ended.'), $unlocked_name) . '<BR>';
    } elseif ($result['mfa']) {
        $_SESSION['s_message_danger'] .= sprintf(_("The MFA lock for %s was ended, but a password lock couldn't be checked. A password lock ends by itself within an hour."), $unlocked_name) . '<BR>';
    } else {
        $_SESSION['s_message_danger'] .= sprintf(_("A password lock for %s couldn't be checked. A password lock ends by itself within an hour."), $unlocked_name) . '<BR>';
    }

} elseif ($result === 'primary') {

    $_SESSION['s_message_danger'] .= _("You don't have permissions to edit the primary administrator account.") . '<BR>';

} elseif ($result === 'own') {

    $_SESSION['s_message_danger'] .= _('A lock on your own account ends by itself.') . '<BR>';

} else {

    $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';

}

header('Location: edit.php?uid=' . $uid);
exit;
