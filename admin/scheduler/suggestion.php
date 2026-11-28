<?php
/**
 * /admin/scheduler/suggestion.php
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
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';

/*
 * Clears one of the Dashboard's suggestions for good (to turn on Refresh Domains, see DomainMOD\RefreshSuggestion, or
 * Find Missing SSL Certificates, see DomainMOD\SslFindSuggestion, to set an MFA key, see DomainMOD\MfaKeySuggestion, or
 * to add the API Secret to Dynadot accounts, see DomainMOD\DynadotSecretSuggestion), from its Hide button in the
 * Dashboard's Suggestions card, then goes back to the Dashboard. The button's form names its suggestion. A form without one, from a
 * Dashboard opened before the forms named their task, clears the Refresh Domains suggestion, the only one there was,
 * and any other name clears nothing. Only an administrator who isn't read-only can clear it (as the database has them
 * now, see System::authFlags(), not the session's cached flags), only with a POST carrying the session's token, and
 * never on the demo, where every visitor shares one install.
 */
$system->authCheck();
$dashboard_url = WEB_ROOT . '/dashboard/';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {

    header('Location: ' . $dashboard_url);
    exit;

}

$system->checkAdminUser($system->authFlags()['admin']);
$csrf = new DomainMOD\Csrf();
$csrf->check($dashboard_url);
// Read-only users can't delete or change data
if ($system->authFlags()['read_only'] !== 0) {

    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('You are not authorized to perform that action.') . '<BR>';
    header('Location: ' . $dashboard_url);
    exit;

}

if (DEMO_INSTALLATION == true) {

    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('You are not authorized to perform that action.') . '<BR>';
    header('Location: ' . $dashboard_url);
    exit;

}

// A form without a task is an older Refresh Domains one, and a name that isn't one of these clears nothing
$task = $_POST['task'] ?? DomainMOD\RefreshSuggestion::TASK_SLUG;
$suggestions = array(DomainMOD\RefreshSuggestion::TASK_SLUG => DomainMOD\RefreshSuggestion::class,
    DomainMOD\SslFindSuggestion::TASK_SLUG => DomainMOD\SslFindSuggestion::class,
    DomainMOD\MfaKeySuggestion::TASK_SLUG => DomainMOD\MfaKeySuggestion::class,
    DomainMOD\DynadotSecretSuggestion::TASK_SLUG => DomainMOD\DynadotSecretSuggestion::class);
if (!is_string($task) || !isset($suggestions[$task])) {

    header('Location: ' . $dashboard_url);
    exit;

}
$suggestion = $suggestions[$task];

if ($suggestion::clear($deeb->cnxx)) {

    $_SESSION['s_message_success'] = ($_SESSION['s_message_success'] ?? '') . sprintf($suggestion::clearedMessage(), '<a href="' . htmlspecialchars($suggestion::clearedUrl(), ENT_QUOTES, 'UTF-8') . '">', '</a>') . '<BR>';

} else {

    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _("The suggestion couldn't be hidden. Please try again.") . '<BR>';

}

header('Location: ' . $dashboard_url);
exit;
