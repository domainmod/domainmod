<?php
/**
 * /reporting/upcoming-renewals.php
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
<?php //@formatter:off
require_once __DIR__ . '/../_includes/start-session.inc.php';
require_once __DIR__ . '/../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout;
$time = new DomainMOD\Time();
$reporting = new DomainMOD\Reporting();
$fee_notes = new DomainMOD\FeeNotes(!empty($_SESSION['s_read_only']));
$currency = new DomainMOD\Currency();
$dashboard = new DomainMOD\Dashboard();
$chart = new DomainMOD\Chart();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/reporting-all-upcoming-renewals.inc.php';

$system->authCheck();
// Rates for every currency in use, or the reports' figures below would leave out what uses a missing one
(new DomainMOD\Conversion())->ensureRates($_SESSION['s_user_id'] ?? 0, $_SESSION['s_default_currency'] ?? '');

$export_data = (int) ($_GET['export_data'] ?? 0);
// The window the table by type covers: 30, 60, or 90 days (anything else shows 90), as each type's list has them
$days = (int) ($_GET['days'] ?? 90);
if (!in_array($days, array(30, 60, 90), true)) $days = 90;

/*
 * Every figure comes from the readers each type's own Upcoming Renewals report uses, with the same dates (see
 * DomainMOD\CombinedRenewalReport): the user's date for domains and SSL certificates, and the hosting date for hosting
 * services, once the database update has added the hosting tables
 */
$today = $time->userToday();
$hosting_available = DomainMOD\Hosting::isAvailable($deeb->cnxx);
$hosting_today = $hosting_available ? DomainMOD\Hosting::hostingDate($deeb->cnxx) : $today;
$report = new DomainMOD\CombinedRenewalReport($deeb->cnxx, $reporting, $time, $_SESSION['s_user_id'] ?? 0, $hosting_available);
$figures = $report->read($today, $hosting_today);
$months = $figures['months'];
$lists = $figures['lists'][$days];
// The Export Report action and the export itself check the same thing, so the action always gives a file
$has_export = $report->hasExport($days);

// An amount in the user's currency, as the other reports show it
$money = function ($amount) use ($currency) {
    return $currency->format($amount, $_SESSION['s_default_currency_symbol'], $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);
};

$window_title = DomainMOD\CombinedRenewalReport::windowTitle($days);

if ($export_data === 1 && $has_export) {

    $export = new DomainMOD\Export();
    $export_file = $export->openFile(_('all_upcoming_renewals_report'), $days . '_' . _('days') . '_' . $today);

    // The same figures the page shows (an empty row is a blank line)
    foreach ($report->exportRows($days, $page_title) as $row_contents) {
        if ($row_contents) {
            $export->writeRow($export_file, $row_contents);
        } else {
            $export->writeBlankRow($export_file);
        }
    }

    $export->closeFile($export_file);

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
<?php echo $layout->reportTypeSwitch('renewals', 'all', array('days' => $days), $hosting_available); ?>
<?php echo $layout->calloutTop(); ?>
<?php echo $hosting_available
    ? _('What your domains, hosting services, and SSL certificates will cost to renew over the next year, month by month, and which renewals are due soon. Each type is counted the way its own renewals report counts it, in your currency, and overdue renewals have their own bar in the chart. Expired and sold domains, cancelled hosting services, and expired SSL certificates are left out.')
    : _('What your domains and SSL certificates will cost to renew over the next year, month by month, and which renewals are due soon. Each type is counted the way its own renewals report counts it, in your currency, and overdue renewals have their own bar in the chart. Expired and sold domains and expired SSL certificates are left out.'); ?>
<?php echo $layout->calloutBottom(); ?>

<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
$layout->addPageAction(_('View Full Report'), $report_filename, 'bi-arrow-counterclockwise');
if ($has_export) $layout->addPageAction(_('Export Report'), $report_filename . '?export_data=1&days=' . $days, 'bi-download'); ?>

<div class="row gy-4"><?php
    // Every type's renewals from today through each window's last day, each counted as its own report's tile counts them
    foreach ($figures['tiles'] as $window_days => $window) {
        $detail = $money($window['total']['cost']);
        if ($window['total']['missing'] > 0) $detail .= ' ' . sprintf(_('(%s without a fee or rate)'), number_format($window['total']['missing']));
        echo $dashboard->displayPanel(sprintf(_('Next %s Days'), $window_days), $window['total']['count'], 'danger', 'bi-calendar-event', '/reporting/upcoming-renewals.php?days=' . $window_days . '#by-type', _('All Renewals'), $detail);
    } ?>
</div>

<?php
if (DomainMOD\CombinedRenewalReport::monthsHaveRenewals($months)) {

    ob_start(); ?>

    <div class="mt-3"><?php echo $reporting->renewalMonthsBothTable($months); ?></div>
    <div class="d-flex flex-wrap column-gap-3 mt-3">
        <a href="<?php echo WEB_ROOT; ?>/reporting/domains/upcoming-renewals.php" class="link-underline-opacity-0 link-underline-opacity-75-hover"><?php echo _('Domain Renewals'); ?> <i class="bi bi-arrow-right" aria-hidden="true"></i></a><?php
        if ($hosting_available) { ?>
            <a href="<?php echo WEB_ROOT; ?>/reporting/hosting/upcoming-renewals.php" class="link-underline-opacity-0 link-underline-opacity-75-hover"><?php echo _('Hosting Renewals'); ?> <i class="bi bi-arrow-right" aria-hidden="true"></i></a><?php
        } ?>
        <a href="<?php echo WEB_ROOT; ?>/reporting/ssl/upcoming-renewals.php" class="link-underline-opacity-0 link-underline-opacity-75-hover"><?php echo _('SSL Renewals'); ?> <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
    </div><?php

    $after = ob_get_clean();

    // Each type's bars in its own colour, stacked in the usual order, as the Dashboard's renewal chart draws them
    $renewal_series = array(
        array('name' => _('Domains'), 'values' => array_column(array_column($months, 'domains'), 'cost'), 'colour' => 'domains'));
    if ($hosting_available) {
        $renewal_series[] = array('name' => _('Hosting'), 'values' => array_column(array_column($months, 'hosting'), 'cost'), 'colour' => 'hosting');
    }
    $renewal_series[] = array('name' => _('SSL Certificates'), 'values' => array_column(array_column($months, 'certs'), 'cost'), 'colour' => 'ssl');
    // Its tooltip gives each type's share of the month (the Overdue bar's too)
    echo $chart->stackedMonthBars('all-upcoming-renewals-chart', _('Renewal Costs, Next 12 Months'), array_column($months, 'label'),
        $renewal_series, !empty($months[0]['overdue']), $after, true, true);

} else {

    // Nothing in any bar. The table by type below still shows, since it can list a passed hosting date that's waiting
    // to be confirmed, which no bar holds.
    echo $layout->emptyState('bi-calendar-check', _('No renewals in the next 12 months'), _('Nothing is overdue, and nothing renews in the next 12 months.'), '', '', '', '', 2);

} ?>

<h2 class="h4 mt-5" id="by-type"><?php echo $window_title; ?></h2>

<div class="mb-3">
<div class="btn-group" role="group" aria-label="<?php echo htmlspecialchars(_('Window'), ENT_QUOTES, 'UTF-8'); ?>"><?php
    foreach (array(30, 60, 90) as $window_days) { ?>
        <a href="<?php echo $report_filename; ?>?days=<?php echo $window_days; ?>#by-type" class="btn btn-sm <?php echo $window_days === $days ? 'btn-danger' : 'btn-outline-secondary'; ?>"<?php echo $window_days === $days ? ' aria-current="true"' : ''; ?>><?php echo sprintf(_('%s Days'), $window_days); ?></a><?php
    } ?>
</div>
</div>

<?php // Each type's figures are what its own list shows for the window, which its name and count open, and its No Fee or Rate count opens its missing fees when any has no fee. The dense list style (see css/base.css), without DataTables: the types stay in their usual order. ?>
<div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars($window_title, ENT_QUOTES, 'UTF-8'); ?>">
<table class="table domainmod-dense-table domainmod-table-start">
    <thead>
    <tr>
        <th scope="col"><?php echo _('Type'); ?></th>
        <th scope="col"><?php echo _('Renewals'); ?></th>
        <th scope="col"><?php echo _('Renewal Cost'); ?></th>
        <th scope="col"><?php echo _('No Fee or Rate'); ?></th>
    </tr>
    </thead>
    <tbody><?php
    foreach ($figures['types'] as $type) {
        $type_url = htmlspecialchars(WEB_ROOT . DomainMOD\CombinedRenewalReport::listUrl($type, $days), ENT_QUOTES, 'UTF-8'); ?>

        <tr>
            <th scope="row"><a href="<?php echo $type_url; ?>"><?php echo htmlspecialchars(DomainMOD\ReportTypes::label($type), ENT_QUOTES, 'UTF-8'); ?></a></th>
            <td><a href="<?php echo $type_url; ?>"><?php echo number_format($lists[$type]['count']); ?></a></td>
            <td><?php echo $money($lists[$type]['cost']); ?></td>
            <?php // TRANSLATORS: Read by screen readers after the All Renewals report's No Fee or Rate count, such as "2" then "Domains with no fee or rate". %s is a type (Domains, Hosting Services, or SSL Certificates). ?>
            <td><?php echo $fee_notes->missingLink($type, number_format($lists[$type]['missing']), $lists[$type]['no_fee'], sprintf(_('%s with no fee or rate'), DomainMOD\ReportTypes::label($type))); ?></td>
        </tr><?php

    } ?>

    </tbody>
    <tfoot>
    <tr>
        <th scope="row"><?php echo _('Total'); ?></th>
        <td><?php echo number_format($lists['total']['count']); ?></td>
        <td><?php echo $money($lists['total']['cost']); ?></td>
        <td><?php echo number_format($lists['total']['missing']); ?></td>
    </tr>
    </tfoot>
</table>
</div>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
<?php require_once DIR_INC . '/layout/chart-footer.inc.php'; ?>
</body>
</html>
