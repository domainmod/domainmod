<?php
/**
 * /bulk/ssl/index.php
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
$form = new DomainMOD\Form();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/bulk-ssl.inc.php';

$system->authCheck();
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');
$pdo = $deeb->cnxx;

$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$is_submitted = (int) ($_POST['is_submitted'] ?? 0);

// Refresh from Each Site is offered once the 5.0.0 database update has run, never on the demo (where the task doesn't
// run), and only while Refresh SSL Certificates is on. While it's off, the menu shows it disabled with a line saying
// why.
$refresh_offered = DomainMOD\SslRefresh::scheduleAvailable($pdo) && !(defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true);
$refresh_on = $refresh_offered && (new DomainMOD\SslBulk($pdo))->refreshTaskOn();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $is_submitted === 1) {

    if (!DomainMOD\SslBulk::isOffered($action, $pdo) || ($action === 'RF' && !$refresh_on)) {

        $form->addFieldError('action', _('Invalid selection, please try again'), true);

    } else {

        header('Location: main/index.php?action=' . $action);
        exit;

    }

}
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php echo $layout->pageSwitch(array(_('Domains') => '/bulk/', _('SSL Certificates') => '/bulk/ssl/'), _('SSL Certificates')); ?>
<?php echo $layout->calloutTop(); ?>
<?php echo _('The SSL Certificates Bulk Updater changes many SSL certificates at the same time. Paste their names or their domains, preview what will change, then apply it.'); ?>
<?php echo $layout->calloutBottom(); ?>
<?php
echo $form->showFormTop('');
echo $form->showDropdownTop('action', _('Choose Action'), '', '', '', false, true);
echo $form->showDropdownOption('', _('Choose Action'), $action);
foreach (DomainMOD\SslBulk::actionNames() as $code => $name) {

    // The Order Expiry Date actions only once the database update has added the column
    if (!DomainMOD\SslBulk::isOffered($code, $pdo)) continue;

    if ($code === 'RF') {

        if (!$refresh_offered) continue;
        if (!$refresh_on) {
            echo '<option value="RF" dir="auto" disabled>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</option>';
            continue;
        }

    }

    echo $form->showDropdownOption($code, htmlspecialchars($name, ENT_QUOTES, 'UTF-8'), $action);

}
$after_menu = '';
if ($refresh_offered && !$refresh_on) {
    $after_menu = '<div class="form-text mb-3">' . htmlspecialchars(DomainMOD\SslBulk::refreshOffMessage((int) ($system->authFlags()['admin'] ?? 0) === 1), ENT_QUOTES, 'UTF-8') . '</div>';
}
echo $form->showDropdownBottom($after_menu, 'action');
echo $form->showSubmitButton(_('Next Step'), '', '');
echo $form->showInputHidden('is_submitted', '1');
echo $form->showFormBottom('');
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
