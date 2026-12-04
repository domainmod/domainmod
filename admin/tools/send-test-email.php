<?php
/**
 * /admin/tools/send-test-email.php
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
$login = new DomainMOD\Login();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$csrf = new DomainMOD\Csrf();
$csrf->check($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/');
$pdo = $deeb->cnxx;

$first_name = $_SESSION['s_first_name'];
$last_name = $_SESSION['s_last_name'];
$username = $_SESSION['s_username'];
$email_address = $_SESSION['s_email_address'];
require_once DIR_INC . '/email/send-test-email.inc.php';

if ($email_sent ?? false) { // set by send-test-email.inc.php

    $_SESSION['s_message_success'] .= _("Test Email Sent!") . "<BR>";

} elseif (($email_failure ?? '') === 'not_allowed') {

    $_SESSION['s_message_danger'] .= sprintf(_("%s couldn't send the test email because the SMTP server's address or port isn't allowed. Check SMTP Server and SMTP Server Port in Administration -> System Settings."), SOFTWARE_TITLE) . "<BR>";

} elseif (($email_failure ?? '') === 'local') {

    $_SESSION['s_message_danger'] .= sprintf(_("%s couldn't send the test email because of a problem on this server. See System Information, or PHP's error log, for the reason."), SOFTWARE_TITLE) . "<BR>";

} else {

    $_SESSION['s_message_danger'] .= _("The test email couldn't be sent. Please check your email settings and try again.") . "<BR>";

}

// An htmx request gets just the result message, shown in the Tools card, instead of a redirect
if ($system->isHtmxRequest()) {
    echo $system->htmxTaskResult();
    exit;
}

header("Location: index.php");
exit;
