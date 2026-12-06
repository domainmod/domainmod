<?php
/**
 * /admin/tools/index.php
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
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-tools-main.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$pdo = $deeb->cnxx;
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<!body class="hold-transition skin-red sidebar-mini">
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>

<?php echo $layout->contentBoxTop(_('Tools'), '3'); ?>
<div id="domainmod-tools-result" data-domainmod-focus></div>
<?php echo $layout->htmxTaskButton('send-test-email.php', _('Send Test Email'), '#domainmod-tools-result', 'innerHTML', 'domainmod-tools-working-1') . $layout->htmxSpinner('domainmod-tools-working-1'); ?><BR>
<?php // TRANSLATORS: %s is the signed-in user's email address
echo sprintf(_('If you want to ensure that your installation is able to send email successfully, click the button above and a test email will be sent to %s.'),
    '<strong>' . htmlspecialchars((string) ($_SESSION['s_email_address'] ?? ''), ENT_QUOTES, 'UTF-8') . '</strong>'); ?>
<?php echo $layout->contentBoxBottom(); ?>

<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
