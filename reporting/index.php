<?php
/**
 * /reporting/index.php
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
$form = new DomainMOD\Form();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/reporting-main.inc.php';

$system->authCheck();

$report = $_REQUEST['report'] ?? '';

// The Hosting reports are listed once the database update has added the hosting tables
$hosting_available = DomainMOD\Hosting::isAvailable();
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<h2 class="h5 mb-3"><?php echo _('Renewals'); ?></h2>
<div class="row g-3"><?php
    // Every report that comes in more than one type is a menu card listing them, with All first where there's a view of
    // every type together, and a single report is a tile (Greg's choice, 2026-11-26). Each report's switch reaches the
    // other types.
    echo $layout->landingLinks(_('Renewal Calendar'), _('What renews on each day'), DomainMOD\ReportTypes::calendarMenu($hosting_available), 'bi-calendar3', 'info');
    echo $layout->landingLinks(_('Upcoming Renewals'), _('What renewals will cost, month by month'), DomainMOD\ReportTypes::menu('renewals', $hosting_available), 'bi-calendar-event', 'danger'); ?>
</div>
<h2 class="h5 mt-4 mb-3"><?php echo _('Costs'); ?></h2>
<div class="row g-3"><?php
    // Every cost report together (Greg's choice, 2026-11-26): the cost reports for every type together and for each
    // type (each report's Group By menu chooses the grouping), the fees report for each type, and the two price
    // comparisons
    echo $layout->landingLinks(_('Total Costs'), _('By category, IP address, month, owner, and more'), DomainMOD\ReportTypes::menu('costs', $hosting_available), 'bi-pie-chart');
    echo $layout->landingLinks(_('Registrar and Provider Fees'), _('Fees in use, and any that are missing'), DomainMOD\ReportTypes::menu('fees', $hosting_available, array('all' => 0)), 'bi-cash-coin');
    echo $layout->landingLinks(_('Price Comparisons'), _('The cheapest registrar for each TLD, with possible savings, and the cheapest provider for each SSL certificate type'), array(
        array('/reporting/domains/tld-pricing.php', _('TLDs'), _('TLD Price Comparison'), 'bi-diagram-3'),
        array('/reporting/ssl/ssl-pricing.php', _('SSL Certificates'), _('SSL Price Comparison'), 'bi-lock')), 'bi-tags'); ?>
</div>
<h2 class="h5 mt-4 mb-3"><?php echo _('Needs Attention'); ?></h2>
<div class="row g-3"><?php
    if ($hosting_available) {
        $atrisk_description = sprintf(_("What's overdue or needs attention in the next %s days, and hosting renewals to confirm"), DomainMOD\Reporting::AT_RISK_DAYS);
    } else {
        $atrisk_description = sprintf(_("What's overdue or needs attention in the next %s days"), DomainMOD\Reporting::AT_RISK_DAYS);
    }
    echo $layout->landingLinks(_('At-Risk Renewals'), $atrisk_description, DomainMOD\ReportTypes::menu('atrisk', $hosting_available), 'bi-exclamation-triangle', 'warning');
    // To show this tile to admins only (as the sidebar's Data Warehouse section is), wrap it in
    // if (isset($_SESSION['s_is_admin']) && $_SESSION['s_is_admin'] === 1) { ... }
    echo $layout->landingTile('/reporting/dw/potential-problems.php', _('Potential Problems'), _('Data Warehouse accounts and zones that need a look'), 'bi-heart-pulse', 'info'); ?>
</div>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
