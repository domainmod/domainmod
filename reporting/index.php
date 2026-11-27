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

// The reports that come in one per type each have one tile, which opens the type the user last opened in its group
// (Domains at first), named in the tile so it's clear before clicking. The report's switch reaches the other types.
$renewals_type = DomainMOD\ReportTypes::remembered('renewals', $hosting_available);
$fees_type = DomainMOD\ReportTypes::remembered('fees', $hosting_available);
$atrisk_type = DomainMOD\ReportTypes::remembered('atrisk', $hosting_available);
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
// Read-only users can't update the conversion rates, so they don't get the reminder to
if (($_SESSION['s_read_only'] ?? '') != '1') {
    echo $layout->calloutTop() . sprintf(_('Before running any reports you should %supdate the conversion rates%s.'), '<a href="' . $web_root . '/maintenance/update-conversions.php?return=reporting&amp;' . (new DomainMOD\Csrf())->query() . '">', '</a>') . $layout->calloutBottom();
} ?>
<h2 class="h5 mb-3"><?php echo _('Renewals'); ?></h2>
<div class="row g-3"><?php
    if ($hosting_available) {
        echo $layout->landingTile('/reporting/renewal-calendar.php', _('Renewal Calendar'), _('What renews on each day: domains, hosting services, and SSL certificates'), 'bi-calendar3', 'info');
    } else {
        echo $layout->landingTile('/reporting/renewal-calendar.php', _('Renewal Calendar'), _('What expires on each day, domains and SSL together'), 'bi-calendar3', 'info');
    }
    echo $layout->landingTile(DomainMOD\ReportTypes::url('renewals', $renewals_type, $renewals_type, array()), _('Upcoming Renewals'), _('What renewals will cost, month by month'), 'bi-calendar-event', 'danger', DomainMOD\ReportTypes::label($renewals_type)); ?>
</div>
<h2 class="h5 mt-4 mb-3"><?php echo _('Fees'); ?></h2>
<div class="row g-3"><?php
    if ($hosting_available) {
        $fees_description = _('Fees in use and missing fees for domains, hosting services, and SSL certificates');
    } else {
        $fees_description = _('Fees in use and missing fees for domains and SSL certificates');
    }
    echo $layout->landingTile(DomainMOD\ReportTypes::url('fees', $fees_type, $fees_type, array('all' => 0)), _('Registrar and Provider Fees'), $fees_description, 'bi-cash-coin', 'success', DomainMOD\ReportTypes::label($fees_type)); ?>
</div>
<h2 class="h5 mt-4 mb-3"><?php echo _('Price Comparisons'); ?></h2>
<div class="row g-3"><?php
    echo $layout->landingTile('/reporting/domains/tld-pricing.php', _('TLD Price Comparison'), _('The cheapest registrar for each TLD, and possible savings'), 'bi-tags', 'success');
    echo $layout->landingTile('/reporting/ssl/ssl-pricing.php', _('SSL Price Comparison'), _('The cheapest provider for each certificate type'), 'bi-shield-lock', 'success'); ?>
</div>
<h2 class="h5 mt-4 mb-3"><?php echo _('Needs Attention'); ?></h2>
<div class="row g-3"><?php
    if ($hosting_available) {
        $atrisk_description = sprintf(_('Domains, hosting services, and SSL certificates that are overdue or need attention in the next %s days, and hosting renewals waiting to be confirmed'), DomainMOD\Reporting::AT_RISK_DAYS);
    } else {
        $atrisk_description = sprintf(_('Domains and SSL certificates that are overdue or need attention in the next %s days'), DomainMOD\Reporting::AT_RISK_DAYS);
    }
    echo $layout->landingTile(DomainMOD\ReportTypes::url('atrisk', $atrisk_type, $atrisk_type, array()), _('At-Risk Renewals'), $atrisk_description, 'bi-exclamation-triangle', 'warning', DomainMOD\ReportTypes::label($atrisk_type));
    // To show this tile to admins only (as the sidebar's Data Warehouse section is), wrap it in
    // if (isset($_SESSION['s_is_admin']) && $_SESSION['s_is_admin'] === 1) { ... }
    echo $layout->landingTile('/reporting/dw/potential-problems.php', _('Potential Problems'), _('Data Warehouse accounts and zones that need a look'), 'bi-heart-pulse', 'info');
    // The Change History for every type (its default range is the last 30 days), which its Type filter narrows to one.
    // The description names watched domains only while the Watch List is in use.
    $watch_enabled = DomainMOD\WatchList::isEnabled();
    if ($hosting_available && $watch_enabled) {
        $changes_description = _('What changed on your domains, hosting services, SSL certificates, and watched domains in the last 30 days');
    } elseif ($hosting_available) {
        $changes_description = _('What changed on your domains, hosting services, and SSL certificates in the last 30 days');
    } elseif ($watch_enabled) {
        $changes_description = _('What changed on your domains, SSL certificates, and watched domains in the last 30 days');
    } else {
        $changes_description = _('What changed on your domains and SSL certificates in the last 30 days');
    }
    echo $layout->landingTile('/history/', _('Recent Changes'), $changes_description, 'bi-clock-history', 'info'); ?>
</div>
<div class="row g-3 mt-4"><?php
    echo $layout->landingLinks(_('All Costs by:'), array(
        array('/reporting/costs.php?group=category', _('Category'), _('All Costs by Category')),
        array('/reporting/costs.php?group=ip-address', _('IP Address'), _('All Costs by IP Address')),
        array('/reporting/costs.php?group=month', _('Month'), _('All Costs by Month')),
        array('/reporting/costs.php?group=owner', _('Owner'), _('All Costs by Owner'))));
    $domain_cost_links = array(
        array('/reporting/domains/costs.php?group=category', _('Category'), _('Domain Cost by Category')),
        array('/reporting/domains/costs.php?group=dns', _('DNS Profile'), _('Domain Cost by DNS Profile')));
    // Hosting Service needs a domain's hosting links, which the 4.28.0 database update adds
    if (DomainMOD\DomainHostingLinks::isAvailable()) {
        $domain_cost_links[] = array('/reporting/domains/costs.php?group=service', _('Hosting Service'), _('Domain Cost by Hosting Service'));
    }
    $domain_cost_links = array_merge($domain_cost_links, array(
        array('/reporting/domains/costs.php?group=ip-address', _('IP Address'), _('Domain Cost by IP Address')),
        array('/reporting/domains/costs.php?group=month', _('Month'), _('Domain Cost by Month')),
        array('/reporting/domains/costs.php?group=owner', _('Owner'), _('Domain Cost by Owner')),
        array('/reporting/domains/costs.php?group=registrar', _('Registrar'), _('Domain Cost by Registrar')),
        array('/reporting/domains/costs.php?group=tld', _('TLD'), _('Domain Cost by TLD'))));
    echo $layout->landingLinks(_('Domain Costs by:'), $domain_cost_links);
    if ($hosting_available) {
        echo $layout->landingLinks(_('Hosting Costs by:'), array(
            array('/reporting/hosting/costs.php?group=category', _('Category'), _('Hosting Cost by Category')),
            array('/reporting/hosting/costs.php?group=ip-address', _('IP Address'), _('Hosting Cost by IP Address')),
            array('/reporting/hosting/costs.php?group=month', _('Month'), _('Hosting Cost by Month')),
            array('/reporting/hosting/costs.php?group=owner', _('Owner'), _('Hosting Cost by Owner')),
            array('/reporting/hosting/costs.php?group=provider', _('Provider'), _('Hosting Cost by Provider')),
            array('/reporting/hosting/costs.php?group=type', _('Service Type'), _('Hosting Cost by Service Type'))));
    }
    echo $layout->landingLinks(_('SSL Costs by:'), array(
        array('/reporting/ssl/costs.php?group=category', _('Category'), _('SSL Cost by Category')),
        array('/reporting/ssl/costs.php?group=domain', _('Domain'), _('SSL Cost by Domain')),
        array('/reporting/ssl/costs.php?group=ip-address', _('IP Address'), _('SSL Cost by IP Address')),
        array('/reporting/ssl/costs.php?group=month', _('Month'), _('SSL Cost by Month')),
        array('/reporting/ssl/costs.php?group=owner', _('Owner'), _('SSL Cost by Owner')),
        array('/reporting/ssl/costs.php?group=provider', _('Provider'), _('SSL Cost by Provider')),
        array('/reporting/ssl/costs.php?group=type', _('Type'), _('SSL Cost by Type')))); ?>
</div>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
