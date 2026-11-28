<?php
/**
 * /admin/maintenance/encrypt-credentials.php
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

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$csrf = new DomainMOD\Csrf();
$csrf->check($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/');
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/'); // read-only users can't delete or change data
$flags = $system->authFlags();
$system->checkAdminUser($flags['admin']);
$pdo = $deeb->cnxx;

/*
 * Encrypt Saved Credentials (see DomainMOD\CredentialCleanup::encrypt()): seals every saved credential and MFA secret
 * stored without encryption, and seals again every one read with the previous key, with the key recorded as current.
 * Only administrators who aren't read-only, by the live flags, and never on the demo.
 */
if ($flags['read_only'] !== 0 || DEMO_INSTALLATION == true) {
    $worked = false;
    $message = _('You are not authorized to perform that action.');
} else {
    $run = DomainMOD\CredentialCleanup::encrypt($pdo, (int) $_SESSION['s_user_id']);
    list($worked, $message) = DomainMOD\CredentialMessages::encrypted($run);
}

$message_key = $worked ? 's_message_success' : 's_message_danger';
$_SESSION[$message_key] = ($_SESSION[$message_key] ?? '') . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '<BR>';

// An htmx request gets just the result message, shown in the task list's card, instead of a redirect
if ($system->isHtmxRequest()) {
    echo $system->htmxTaskResult();
    exit;
}

header("Location: index.php");
exit;
