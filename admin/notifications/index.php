<?php
/**
 * /admin/notifications/index.php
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
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-notifications-main.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$pdo = $deeb->cnxx;

/*
 * The system notification channels (see DomainMOD\Notify and NotifyPage), shared by the installation, such as a team's
 * Slack or Teams channel. Opening it ends the Dashboard's notice about their alerts that couldn't be sent.
 */
$notify_page = 'admin';
$available = DomainMOD\Notify::isAvailable($pdo);
$channels = $available ? DomainMOD\Notify::channelsFor($pdo, DomainMOD\NotifyPage::ownerId($notify_page, $_SESSION)) : array();
if ($available) $_SESSION[DomainMOD\Notify::seenKey($notify_page)] = DomainMOD\Notify::utc();
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php
if (!$available) {

    echo '<div class="domainmod-intro"><p>' . _('Notifications become available after the next database update.') . '</p></div>';

} else {

    echo '<div class="domainmod-intro"><p>' . _("System channels send expiry reminders and change alerts for every domain, hosting service, and SSL certificate to a shared place, such as a team's Slack or Microsoft Teams channel. They keep working when the administrator who added them leaves.") . '</p>';
    if (DEMO_INSTALLATION == true) echo '<p>' . _('Notifications are turned off on the demo.') . '</p>';
    echo '</div>';
    if (DEMO_INSTALLATION == false && count($channels) < DomainMOD\Notify::MAX_SYSTEM) {
        $layout->setPageAddAction(_('Add Channel'), 'add.php');
    }
    require DIR_INC . '/notifications/channel-list.inc.php';

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
