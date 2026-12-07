<?php
/**
 * /settings/index.php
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
require_once __DIR__ . '/../_includes/start-session.inc.php';
require_once __DIR__ . '/../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/settings-main.inc.php';

$system->authCheck();
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<div class="row g-3 mt-1"><?php
    echo $layout->landingTile('/settings/profile/', _('User Profile'), _('Your name, email, language, currency, and time zone'), 'bi-person-circle', 'secondary', '', 2);
    echo $layout->landingTile('/settings/display/', _('Display Settings'), _('Columns, color mode, and how lists look'), 'bi-display', 'secondary', '', 2);
    echo $layout->landingTile('/settings/defaults/', _('User Defaults'), (DomainMOD\Hosting::isAvailable() ? _('Your default assets for new domains, hosting services, and SSL certificates') : _('Your default assets for new domains and SSL certificates')), 'bi-person-gear', 'secondary', '', 2);
    echo $layout->landingTile('/settings/security/', _('Security'), _('Your password and MFA'), 'bi-shield-lock', 'secondary', '', 2);
    // Only while an administrator allows calendar feeds (see DomainMOD\CalendarFeed::isAllowed())
    if (DomainMOD\CalendarFeed::isAllowed()) {
        echo $layout->landingTile('/settings/calendar-feed/', _('Calendar Feed'), _('Subscribe to renewal dates in your calendar app'), 'bi-calendar-check', 'secondary', '', 2);
    }
    // Once the database update adds notifications (DomainMOD\Notify)
    if (DomainMOD\Notify::isAvailable()) {
        echo $layout->landingTile('/settings/notifications/', _('Notifications'), _('Expiry reminders and change alerts through Telegram, Slack, Teams, and other chat services, webhooks, or email'), 'bi-bell', 'secondary', '', 2);
    } ?>
</div>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
