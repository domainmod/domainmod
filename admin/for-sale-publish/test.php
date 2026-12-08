<?php
/**
 * /admin/for-sale-publish/test.php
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
$layout = new DomainMOD\Layout();
$log = new DomainMOD\Log('/admin/for-sale-publish/test.php');

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$csrf = new DomainMOD\Csrf();
$csrf->checkPost(WEB_ROOT . '/admin/for-sale-publish/');
$system->readOnlyCheck(WEB_ROOT . '/admin/for-sale-publish/'); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

/*
 * Test Connection (see DomainMOD\ForSalePublish::test()), for the saved settings, never writing anything on the server.
 * It holds the Publish the For Sale Page task's lock while it runs, as Run Now and Publish Now do, so it never runs
 * alongside an upload, and lets go of the session meanwhile. htmx gets the result lines (with Confirm This Key for a
 * host key that was found), and a plain POST goes back to the page with them as messages.
 */
$lines = array();
$pending = '';

if (DEMO_INSTALLATION == true) {

    $lines[] = array('danger', DomainMOD\ForSalePublish::errorText('demo'));

} elseif (!DomainMOD\ForSalePublish::isAvailable($pdo)) {

    $lines[] = array('danger', DomainMOD\ForSalePublish::unavailableMessage());

} else {

    $schedule = new DomainMOD\Scheduler();

    // The acting administrator, checked again on locked rows before anything connects, and in the same transaction the
    // task's row (added back when it's missing, so its lock can always be taken)
    $pdo->beginTransaction();
    try {
        $actor_problem = DomainMOD\ForSalePublish::actorProblem($pdo, $_SESSION);
        $task_id = $actor_problem === '' ? DomainMOD\ForSalePublish::ensureTaskId($pdo) : 0;
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    if ($actor_problem !== '') {

        $lines[] = array('danger', $actor_problem);

    } elseif ($task_id === 0 || !$schedule->getTaskLock($task_id)) {

        $lines[] = array('warning', _('The For Sale page is being published or tested. Please try again once it finishes.'));

    } else {

        DomainMOD\SessionLock::release();
        try {
            $test = (new DomainMOD\ForSalePublish($pdo))->test();
            $lines = $test['lines'];
            $pending = $test['pending'];
        } finally {
            try {
                $schedule->releaseTaskLock($task_id);
            } finally {
                DomainMOD\SessionLock::reacquire();
            }
        }
        $log->notice('For Sale publishing test', array('Steps' => count($lines), 'Host Key Found' => $pending !== '' ? 'Yes' : 'No'));

    }

}

if ($system->isHtmxRequest()) {
    header('X-DomainMOD-Result: 1');
    foreach ($lines as list($type, $text)) {
        $method = array('success' => 'showMessageSuccessInline', 'danger' => 'showMessageDanger', 'warning' => 'showMessageWarning', 'info' => 'showMessageInfo')[$type];
        echo $system->$method(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    }
    if ($pending !== '') {
        echo '<p class="mb-2">' . $layout->ltr($pending) . '</p>';
        echo '<div class="mb-3">' . $layout->postButton(WEB_ROOT . '/admin/for-sale-publish/', _('Confirm This Key'), 'primary', '',
            array('publish_action' => 'confirm_key', 'fingerprint' => $pending)) . '</div>';
    }
    exit;
}

// A plain POST gets the lines as one message, in the order the steps ran, shown as the worst of them
$types = array_column($lines, 0);
$key = in_array('danger', $types, true) ? 's_message_danger' : (in_array('warning', $types, true) ? 's_message_warning' : 's_message_success');
$texts = array();
foreach ($lines as list($type, $text)) $texts[] = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
if ($texts) $_SESSION[$key] = ($_SESSION[$key] ?? '') . implode('<BR>', $texts) . '<BR>';
header('Location: index.php');
exit;
