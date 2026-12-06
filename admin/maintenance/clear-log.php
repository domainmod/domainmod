<?php
/**
 * /admin/maintenance/clear-log.php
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
// A refused request (an old Clear Debug Log link, which is a GET, or a post with a stale token) changes nothing and lands
// back where it came from: the Debug Log for its own link or form (the one value accepted), or Maintenance
$csrf->checkPost(WEB_ROOT . (($_REQUEST['return'] ?? '') === 'debug-log' ? '/admin/debug-log/' : '/admin/maintenance/'));
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/'); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

/*
 * The log is emptied with DELETE in batches inside the recorded action's transaction (TRUNCATE commits by itself), so a
 * failed Change History write leaves the log as it was. A log that was already empty records nothing.
 */
$pdo->beginTransaction();
try {
    $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id'], 'clear_log');
    $log_cleared = 0;
    do {
        $log_deleted = (int) $pdo->exec("DELETE FROM log ORDER BY id LIMIT 10000");
        $log_cleared += $log_deleted;
    } while ($log_deleted === 10000);
    if ($log_cleared > 0) $history_op->event('system', 0, 'clear_log', 'cleared', '', '', '');
    $history_op->finish();
    $pdo->commit();
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollback();
    throw $e;
}

$_SESSION['s_message_success'] .= _('Debug Log Cleared') . '<BR>';

// An htmx request gets just the result message, shown in the task list's card, instead of a redirect
if ($system->isHtmxRequest()) {
    echo $system->htmxTaskResult();
    exit;
}

// The Debug Log's own Clear Debug Log comes back to the (now empty) log. Only that one value is accepted, so the form
// can't be pointed anywhere else.
if (($_POST['return'] ?? '') === 'debug-log') {
    header("Location: ../debug-log/");
    exit;
}

header("Location: index.php");
exit;
