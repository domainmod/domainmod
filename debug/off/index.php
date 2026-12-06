<?php
/**
 * /debug/off/index.php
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

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/settings/system-debug.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$csrf = new DomainMOD\Csrf();

/*
 * A POST (the button below, with the session's security token) turns debugging mode off, then comes back here, so a
 * reload never sends it again. Following a link never runs an action, so a GET changes nothing: it shows the setting as
 * it is, with the button for the change it allows, whichever of the two pages was opened.
 */
if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    // A refused request loads debug.inc.php first, so the refusal is logged in debugging mode, as on other pages.
    if (!$csrf->isValid()) {
        require_once DIR_INC . '/debug.inc.php';
        $csrf->check(WEB_ROOT . '/debug/off/');
    }
    $system->readOnlyCheck(WEB_ROOT . '/debug/off/'); // read-only users can't delete or change data

    // The switch and its Change History action (administrators only) commit together
    $pdo = $deeb->cnxx;
    $pdo->beginTransaction();
    try {
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
        $history_before = $history_op->capture('setting', $pdo->query("SELECT id FROM settings FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN), array('debug_mode'));
        $pdo->query("UPDATE settings SET debug_mode = '0'");
        $history_op->compare($history_before);
        $history_op->finish();
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollback();
        throw $e;
    }

    header('Location: ' . WEB_ROOT . '/debug/off/');
    exit;

}

$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/'); // read-only users can't delete or change data

// Read the setting as it is now, so the debugging alert at the top of the page and the button below match it.
require_once DIR_INC . '/debug.inc.php';
$debug_on = DEBUG_MODE == '1';
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<p><?php echo $debug_on ? _('New log entries appear in the Debug Log.') : _('Debugging mode is off.'); ?></p>
<div class="d-flex flex-wrap gap-2"><?php
echo $layout->linkButton(WEB_ROOT . '/admin/debug-log/', _('View the Debug Log'), 'primary');
echo $debug_on ? $layout->postButton(WEB_ROOT . '/debug/off/', _('Turn Debugging Mode Off'))
    : $layout->postButton(WEB_ROOT . '/debug/on/', _('Turn Debugging Mode On')); ?>
</div>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
