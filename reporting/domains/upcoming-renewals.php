<?php
/**
 * /reporting/domains/upcoming-renewals.php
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
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout;
$time = new DomainMOD\Time();
$reporting = new DomainMOD\Reporting();
$currency = new DomainMOD\Currency();
$dashboard = new DomainMOD\Dashboard();
$chart = new DomainMOD\Chart();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/reporting-domain-upcoming-renewals.inc.php';

$system->authCheck();
// Rates for every currency in use, or the lists and reports below would leave out what uses a missing one
(new DomainMOD\Conversion())->ensureRates($_SESSION['s_user_id'] ?? 0, $_SESSION['s_default_currency'] ?? '');

$export_data = (int) ($_GET['export_data'] ?? 0);
// The window the domain list covers: 30, 60, or 90 days (anything else shows 90)
$days = (int) ($_GET['days'] ?? 90);
if (!in_array($days, array(30, 60, 90), true)) $days = 90;

$today = $time->userToday();
$rows = $reporting->renewalDomains($reporting->renewalChartEnd($today));
$months = $reporting->renewalMonths($rows, $today);

// An amount in the user's currency, as the other reports show it
$money = function ($amount) use ($currency) {
    return $currency->format($amount, $_SESSION['s_default_currency_symbol'], $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);
};

// The 30, 60, and 90 day windows' tiles (from today through that many days ahead) and the chosen window's domains
// (overdue ones first, then those expiring by the window's end)
$window_ends = array();
foreach (array(30, 60, 90) as $window_days) $window_ends[$window_days] = $time->userTodayPlusDays($window_days, $today);
$windows = DomainMOD\ReportFigures::windowTotals($rows, $today, $window_ends);

$window_end = $time->userTodayPlusDays($days, $today);
$list = array_values(array_filter($rows, function ($row) use ($window_end) {
    return $row->expiry_date <= $window_end;
}));

$list_cost = 0.0;
$list_missing = 0;
foreach ($list as $row) {
    if ($row->has_fee && $row->has_rate) {
        // Each row's cost as its cell shows it (to the cent), so the total matches the rows
        $list_cost += round((float) $row->converted_cost, 2);
    } else {
        $list_missing++;
    }
}

// What a domain's cost cell shows: its renewal cost, or why it has none
$cost_text = function ($row) use ($money) {
    if (!$row->has_fee) return _('No fee');
    if (!$row->has_rate) return _('No rate');
    return $money($row->converted_cost);
};

// The days left as a number (negative once overdue), and a cost as a number (no fee or no rate sort first), so the
// list's columns sort by value
$days_left = function ($row) use ($today) {
    return (int) round((strtotime($row->expiry_date) - strtotime($today)) / 86400);
};
$cost_order = function ($row) {
    return !$row->has_fee || !$row->has_rate ? -1 : round((float) $row->converted_cost, 2);
};

// Days from today to the expiry date, or "Overdue" once it's passed
$days_left_text = function ($row) use ($days_left) {
    $left = $days_left($row);
    return $left < 0 ? _('Overdue') : number_format($left);
};

$yes_no = function ($value) {
    return $value == '1' ? _('Yes') : _('No');
};

$window_title = sprintf(_('Overdue domains and domains expiring in the next %s days'), $days);

if ($export_data === 1 && $list) {

    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export_file = $export->openFile(_('upcoming_renewals_report'), $days . '_' . _('days') . '_' . $today);

    $row_contents = array($page_title);
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    $row_contents = array($window_title . ':', number_format(count($list)));
    $export->writeRow($export_file, $row_contents);

    $row_contents = array(_('Renewal Cost') . ':', $money($list_cost), $_SESSION['s_default_currency']);
    $export->writeRow($export_file, $row_contents);

    if ($list_missing > 0) {
        $row_contents = array(sprintf(ngettext('%s domain has no fee or rate and is left out of the cost.', '%s domains have no fee or rate and are left out of the cost.', $list_missing), number_format($list_missing)));
        $export->writeRow($export_file, $row_contents);
    }

    $export->writeBlankRow($export_file);

    $row_contents = array(
        _('Domain'),
        _('Expiry Date'),
        _('Days Left'),
        _('Registrar'),
        _('Account'),
        _('Auto-Renewal'),
        _('Privacy'),
        _('Renewal Cost')
    );
    $export->writeRow($export_file, $row_contents);

    foreach ($list as $row) {
        $row_contents = array(
            $row->domain,
            $row->expiry_date,
            $days_left_text($row),
            $row->registrar_name,
            $row->owner_name . ' (' . $row->username . ')',
            $yes_no($row->autorenew),
            $yes_no($row->privacy),
            $cost_text($row)
        );
        $export->writeRow($export_file, $row_contents);
    }

    $export->writeBlankRow($export_file);

    $row_contents = array(_('Month'), _('Domains'), _('Renewal Cost'), _('No Fee or Rate'));
    $export->writeRow($export_file, $row_contents);

    foreach ($months as $month) {
        $row_contents = array($month['label'], $month['count'], $money($month['cost']), $month['missing']);
        $export->writeRow($export_file, $row_contents);
    }

    $export->closeFile($export_file);

}
// The switch below leaves out Hosting until the hosting tables exist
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
<?php echo $layout->reportTypeSwitch('renewals', 'domains', array('days' => $days), $hosting_available); ?>
<?php echo $layout->calloutTop(); ?>
<?php echo _('What your domains will cost to renew over the next year, month by month, and which ones expire soon. Each renewal is counted as one year at its renewal fee, plus privacy and any other fees, in your currency. Expired and sold domains are left out.'); ?>
<?php echo $layout->calloutBottom(); ?>

<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
$layout->addPageAction(_('View Full Report'), $report_filename, 'bi-arrow-counterclockwise');
if ($list) $layout->addPageAction(_('Export Report'), $report_filename . '?export_data=1&days=' . $days, 'bi-download'); ?>

<div class="row gy-4"><?php
    foreach ($windows as $window_days => $window) {
        $detail = $money($window['cost']);
        if ($window['missing'] > 0) $detail .= ' ' . sprintf(_('(%s without a fee or rate)'), number_format($window['missing']));
        echo $dashboard->displayPanel(sprintf(_('Next %s Days'), $window_days), $window['count'], 'danger', 'bi-calendar-event', '/reporting/domains/upcoming-renewals.php?days=' . $window_days . '#domain-list', _('Domain Renewals'), $detail);
    } ?>
</div>

<?php
if ($rows) {

    echo $chart->bar('upcoming-renewals-chart', _('Renewal Costs, Next 12 Months'), array_column($months, 'label'), array_column($months, 'cost'), !empty($months[0]['overdue']), '<div class="mt-3">' . $reporting->renewalMonthsTable($months) . '</div>', true, 'domains');

} ?>

<h2 class="h4 mt-5" id="domain-list"><?php echo $window_title; ?></h2>

<div class="mb-3">
<div class="btn-group" role="group" aria-label="<?php echo htmlspecialchars(_('Window'), ENT_QUOTES, 'UTF-8'); ?>"><?php
    foreach (array(30, 60, 90) as $window_days) { ?>
        <a href="<?php echo $report_filename; ?>?days=<?php echo $window_days; ?>#domain-list" class="btn btn-sm <?php echo $window_days === $days ? 'btn-danger' : 'btn-outline-secondary'; ?>"<?php echo $window_days === $days ? ' aria-current="true"' : ''; ?>><?php echo sprintf(_('%s Days'), $window_days); ?></a><?php
    } ?>
</div>
<a href="<?php echo WEB_ROOT; ?>/reporting/renewal-calendar.php?show=domains" class="ms-2 small"><i class="bi bi-calendar3" aria-hidden="true"></i> <?php echo _('See them on a calendar'); ?></a><?php
// Renew or Drop, keeping the window (from the 5.01.0 database update, see DomainMOD\RenewOrDropReport)
if (DomainMOD\RenewalDecision::isAvailable()) { ?>
<a href="<?php echo WEB_ROOT; ?>/domains/renew-or-drop.php?days=<?php echo $days; ?>#domain-list" class="ms-2 small"><i class="bi bi-signpost-split" aria-hidden="true"></i> <?php echo _('Decide What to Renew or Drop'); ?></a><?php
} ?>
</div>

<?php
if ($list) { ?>

    <strong><?php echo _('Renewal Cost'); ?>:</strong> <?php echo $money($list_cost); ?> <?php echo $_SESSION['s_default_currency']; ?><BR>
    <strong><?php echo _('Number of Domains'); ?>:</strong> <?php echo number_format(count($list)); ?><BR><?php

    if ($list_missing > 0) { ?>
        <em><?php echo sprintf(ngettext('%s domain has no fee or rate and is left out of the cost.', '%s domains have no fee or rate and are left out of the cost.', $list_missing), number_format($list_missing)); ?></em><BR><?php
    } ?>
    <BR>

    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('Domain Renewals Report'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('Domain'); ?></th>
            <th><?php echo _('Expiry Date'); ?></th>
            <th><?php echo _('Days Left'); ?></th>
            <th><?php echo _('Registrar'); ?></th>
            <th><?php echo _('Account'); ?></th>
            <th><?php echo _('Auto-Renewal'); ?></th>
            <th><?php echo _('Privacy'); ?></th>
            <th><?php echo _('Renewal Cost'); ?></th>
        </tr>
        </thead>
        <tbody><?php

        foreach ($list as $row) { ?>

            <tr>
                <td><a href="<?php echo WEB_ROOT; ?>/domains/edit.php?did=<?php echo (int) $row->id; ?>"><?php echo $row->domain; ?></a></td>
                <td data-order="<?php echo $row->expiry_date; ?>"><?php echo $row->expiry_date; ?></td>
                <td data-order="<?php echo $days_left($row); ?>"><?php echo $days_left_text($row); ?></td>
                <td><?php echo $row->registrar_name; ?></td>
                <td><?php echo $row->owner_name; ?> (<?php echo $row->username; ?>)</td>
                <td><?php echo $yes_no($row->autorenew); ?></td>
                <td><?php echo $yes_no($row->privacy); ?></td>
                <td data-order="<?php echo $cost_order($row); ?>"><?php echo $cost_text($row); ?></td>
            </tr><?php

        } ?>

        </tbody>
    </table>
    </div><?php

} else {

    // Nothing in the chosen window, with a link to the 90-day window when it has domains
    $longer_url = $days < 90 && $windows[90]['count'] > 0 ? '/reporting/domains/' . $report_filename . '?days=90#domain-list' : '';
    // TRANSLATORS: Shown under the Domain Renewals report's list when it's empty. %s is the number of days (30, 60, or 90).
    $empty_text = sprintf(_('No live domains are overdue or expire in the next %s days.'), $days);
    // TRANSLATORS: A link under an empty Domain Renewals list. %s is 90, the longest window.
    $longer_label = sprintf(_('Show the next %s days'), 90);
    echo $layout->emptyState('bi-calendar-check', _('No domains to renew'), $empty_text, '', '', $longer_url, $longer_label, 3);

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
<?php require_once DIR_INC . '/layout/chart-footer.inc.php'; ?>
</body>
</html>
