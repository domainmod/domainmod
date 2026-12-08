<?php
/**
 * /reporting/ssl/at-risk.php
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

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/reporting-ssl-at-risk.inc.php';

$system->authCheck();
// Rates for every currency in use, or the lists and reports below would leave out what uses a missing one
(new DomainMOD\Conversion())->ensureRates($_SESSION['s_user_id'] ?? 0, $_SESSION['s_default_currency'] ?? '');
$pdo = $deeb->cnxx;

$export_data = (int) ($_GET['export_data'] ?? 0);
// Which certificates the list shows: all of them, or those a tile counts (anything else shows all)
// The Order Expiry Date's column, tile, filter, and wording, once the database update has added it (see SslOrderDate)
$order_dates = DomainMOD\SslOrderDate::isAvailable($pdo);
$show = is_string($_GET['show'] ?? null) ? $_GET['show'] : 'all';
if (!in_array($show, array('all', 'soon', 'expiring', 'order', 'domain', 'overdue', 'nofee'), true) || ($show === 'order' && !$order_dates)) $show = 'all';

$expiration_days = (int) $pdo->query("
    SELECT expiration_days
    FROM settings")->fetchColumn();

$today = $time->userToday();
$risk_days = DomainMOD\Reporting::AT_RISK_DAYS;
$risk_end = $time->userTodayPlusDays($risk_days, $today);
// The last day of the next 3 days (Reporting::DUE_SOON_DAYS), marked Expiring in 3 Days
$soon_days = DomainMOD\Reporting::DUE_SOON_DAYS;
// TRANSLATORS: %s is a number of days (3), in the At-Risk reports' tile and badge for what's due that soon
$soon_label = sprintf(ngettext('Expiring in %s Day', 'Expiring in %s Days', $soon_days), $soon_days);
// TRANSLATORS: %s is a number of days (3)
$soon_tooltip = sprintf(ngettext('Expires within %s day', 'Expires within %s days', $soon_days), $soon_days);
// Sorted by the next date (the earlier of the two dates), then name, so a certificate whose order has ended is with the
// overdue ones, in the export and without JavaScript too
$at_risk = $reporting->atRiskCerts($reporting->renewalCerts($time->userTodayPlusDays($risk_days + 1, $today), '', false, 'next_date'),
    $today, $risk_end, $time->userTodayPlusDays($soon_days, $today));

$counts = array('soon' => 0, 'expiring' => 0, 'order' => 0, 'domain' => 0, 'overdue' => 0, 'nofee' => 0);
foreach ($at_risk as $row) {
    foreach ($row->reasons as $key) {
        $counts[$key]++;
    }
}

$list = $show === 'all' ? $at_risk : array_values(array_filter($at_risk, function ($row) use ($show) {
    return in_array($show, $row->reasons, true);
}));

// An amount in the user's currency, as the other reports show it
$money = function ($amount) use ($currency) {
    return $currency->format($amount, $_SESSION['s_default_currency_symbol'], $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);
};

$cost_text = function ($row) use ($money) {
    if (!$row->has_fee) return _('No fee');
    if (!$row->has_rate) return _('No rate');
    return $money($row->converted_cost);
};

// The days left to the next date as a number (negative once overdue), and a cost as a number (no fee or no rate sort
// first), so the list's columns sort by value
$days_left = function ($row) use ($today) {
    return (int) round((strtotime($row->next_date) - strtotime($today)) / 86400);
};
$cost_order = function ($row) {
    return !$row->has_fee || !$row->has_rate ? -1 : round((float) $row->converted_cost, 2);
};

// Past the next date: Overdue when the installed certificate has expired (as the Overdue tile counts it), and Order
// Ended when only its order has ended
$days_left_text = function ($row) use ($days_left) {
    $left = $days_left($row);
    if ($left >= 0) return number_format($left);
    return !in_array('overdue', $row->reasons, true) && !empty($row->order_ended) ? _('Order Ended') : _('Overdue');
};

// The reasons, as badges in the list and as plain text in the export. Domain Problem's tooltip names the problem.
$reasons = array(
    'overdue' => array(_('Overdue'), _('Past its expiry date'), 'danger'),
    'soon' => array($soon_label, $soon_tooltip, 'danger'),
    'expiring' => array(_('Expiring Soon'),
        // TRANSLATORS: %s is a number of days (30)
        sprintf(ngettext('Expires in the next %s day', 'Expires in the next %s days', $risk_days), $risk_days), 'warning'),
    'order' => array(_('Order Ending or Ended'),
        // TRANSLATORS: %s is a number of days (30)
        sprintf(ngettext('Its order has ended or ends within %s day', 'Its order has ended or ends within %s days', $risk_days), $risk_days), 'warning'),
    'domain' => array(_('Domain Problem'), '', 'warning'),
    'nofee' => array(_('No Fee or Rate'), _('No fee, or no conversion rate for its currency'), 'secondary'));
$domain_problems = array(
    'expired' => _('Its domain has expired'),
    'inactive' => _('Its domain is inactive'),
    'first' => _('Its domain expires before the certificate'));

// A row's badge for a reason: the order reason says whether the order has ended or ends soon
$reason_label = function ($row, $key) use ($reasons) {
    if ($key === 'order') return $row->order_ended ? _('Order Ended') : _('Order Ends Soon');
    return $reasons[$key][0];
};
$reason_names = function ($row) use ($reason_label) {
    return implode(', ', array_map(function ($key) use ($row, $reason_label) { return $reason_label($row, $key); }, $row->reasons));
};

if ($order_dates) {
    // TRANSLATORS: %1$s is a number of days (30), and %2$s is the Expiration Days setting, such as "60 days"
    $intro = sprintf(ngettext('SSL certificates whose installed certificate expires, or whose order ends, in the next %1$s day, plus any past either date. This report always looks %1$s day ahead, separately from the Expiration Days setting (currently %2$s) that the Dashboard and the reminder emails use. DomainMOD doesn\'t record whether a certificate renews itself, so every certificate in the window is listed.',
        'SSL certificates whose installed certificate expires, or whose order ends, in the next %1$s days, plus any past either date. This report always looks %1$s days ahead, separately from the Expiration Days setting (currently %2$s) that the Dashboard and the reminder emails use. DomainMOD doesn\'t record whether a certificate renews itself, so every certificate in the window is listed.', $risk_days),
        $risk_days, sprintf(ngettext('%s day', '%s days', $expiration_days), $expiration_days));
} else {
    // TRANSLATORS: %1$s is a number of days (30), and %2$s is the Expiration Days setting, such as "60 days"
    $intro = sprintf(ngettext('SSL certificates expiring in the next %1$s day, plus any past their expiry date. This report always looks %1$s day ahead, separately from the Expiration Days setting (currently %2$s) that the Dashboard and the reminder emails use. DomainMOD doesn\'t record whether a certificate renews itself, so every certificate in the window is listed.',
        'SSL certificates expiring in the next %1$s days, plus any past their expiry date. This report always looks %1$s days ahead, separately from the Expiration Days setting (currently %2$s) that the Dashboard and the reminder emails use. DomainMOD doesn\'t record whether a certificate renews itself, so every certificate in the window is listed.', $risk_days), $risk_days, sprintf(ngettext('%s day', '%s days', $expiration_days), $expiration_days));
}

if ($export_data === 1 && $list) {

    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export_file = $export->openFile(_('ssl_at_risk_certificates_report'), $today);

    $row_contents = array($page_title);
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    $row_contents = array($intro);
    $export->writeRow($export_file, $row_contents);

    $row_contents = array(_('Number of SSL Certificates') . ':', number_format(count($list)));
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    $row_contents = array(
        _('Certificate'),
        _('Domain'),
        _('Domain Expiry'),
        _('Expiry Date'));
    if ($order_dates) $row_contents[] = _('Order Expiry');
    array_push($row_contents,
        _('Days Left'),
        _('Provider'),
        _('Account'),
        _('Type'),
        _('Renewal Cost'),
        _('Reasons'));
    $export->writeRow($export_file, $row_contents);

    foreach ($list as $row) {
        $row_contents = array(
            $row->name,
            $row->domain,
            $row->domain_expiry_date,
            $row->expiry_date);
        if ($order_dates) $row_contents[] = DomainMOD\SslOrderDate::shown($row->order_expiry_date);
        array_push($row_contents,
            $days_left_text($row),
            $row->provider_name,
            $row->owner_name . ' (' . $row->username . ')',
            $row->type,
            $cost_text($row),
            $reason_names($row));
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
<?php echo $layout->reportTypeSwitch('atrisk', 'ssl', $show === 'all' ? array() : array('show' => $show), $hosting_available); ?>
<?php echo $layout->calloutTop(); ?>
<?php echo $intro; ?>
<?php echo $layout->calloutBottom(); ?>

<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
$layout->addPageAction(_('View Full Report'), $report_filename, 'bi-arrow-counterclockwise');
if ($list) $layout->addPageAction(_('Export Report'), $report_filename . '?export_data=1&show=' . $show, 'bi-download'); ?>

<?php
// The tiles count reasons, and a certificate can have more than one, so a line first gives the number behind them
$total_at_risk = count($at_risk);
if ($counts['overdue'] === 0) {
    echo '<p class="domainmod-intro">' . sprintf(ngettext('%s at-risk SSL certificate, not overdue.', '%s at-risk SSL certificates, none of them overdue.', $total_at_risk), number_format($total_at_risk));
} else {
    echo '<p class="domainmod-intro">' . sprintf(ngettext('%1$s at-risk SSL certificate, %2$s overdue.', '%1$s at-risk SSL certificates, %2$s of them overdue.', $total_at_risk), number_format($total_at_risk), number_format($counts['overdue']));
}
// Then what the count is made of, so the tiles' overlap explains itself (Greg's choice, 2026-11-27)
$summary = DomainMOD\AtRiskSummary::certs($counts, $total_at_risk, $risk_days);
if ($summary !== '') echo ' ' . htmlspecialchars($summary, ENT_QUOTES, 'UTF-8');
if (array_sum($counts) > $total_at_risk) echo ' ' . _('A certificate can have more than one reason, so the tiles can add up to more.');
echo '</p>'; ?>
<div class="row gy-4"><?php
    echo $dashboard->displayPanel(_('Overdue'), $counts['overdue'], 'danger', 'bi-exclamation-triangle', '/reporting/ssl/at-risk.php?show=overdue#cert-list', _('At-Risk SSL Certificates'));
    echo $dashboard->displayPanel($soon_label, $counts['soon'], 'danger', 'bi-alarm', '/reporting/ssl/at-risk.php?show=soon#cert-list', _('At-Risk SSL Certificates'));
    echo $dashboard->displayPanel(sprintf(_('Expiring Soon (%s days)'), $risk_days), $counts['expiring'], 'warning', 'bi-calendar-event', '/reporting/ssl/at-risk.php?show=expiring#cert-list', _('At-Risk SSL Certificates'));
    if ($order_dates) echo $dashboard->displayPanel(_('Order Ending or Ended'), $counts['order'], 'warning', 'bi-receipt', '/reporting/ssl/at-risk.php?show=order#cert-list', _('At-Risk SSL Certificates'));
    echo $dashboard->displayPanel(_('Domain Problem'), $counts['domain'], 'warning', 'bi-globe2', '/reporting/ssl/at-risk.php?show=domain#cert-list', _('At-Risk SSL Certificates'));
    echo $dashboard->displayPanel(_('No Fee or Rate'), $counts['nofee'], 'secondary', 'bi-question-circle', '/reporting/ssl/at-risk.php?show=nofee#cert-list', _('At-Risk SSL Certificates')); ?>
</div>

<h2 class="h4 mt-4" id="cert-list"><?php echo $show === 'all' ? _('All At-Risk SSL Certificates') : $reasons[$show][0]; ?></h2><?php

if ($show !== 'all') { ?>
    <a href="<?php echo $report_filename; ?>#cert-list"><?php echo _('Show all at-risk SSL certificates'); ?></a><BR><BR><?php
}

if ($list) { ?>

    <strong><?php echo _('Number of SSL Certificates'); ?>:</strong> <?php echo number_format(count($list)); ?><BR><BR>

    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('At-Risk SSL Certificates Report'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('Certificate'); ?></th>
            <th><?php echo _('Reasons'); ?></th>
            <th><?php echo _('Domain'); ?></th>
            <th><?php echo _('Domain Expiry'); ?></th>
            <th><?php echo _('Expiry Date'); ?></th><?php
            if ($order_dates) { ?>
            <th><?php echo _('Order Expiry'); ?></th><?php
            } ?>
            <th><?php echo _('Days Left'); ?></th>
            <th><?php echo _('Provider'); ?></th>
            <th><?php echo _('Account'); ?></th>
            <th><?php echo _('Type'); ?></th>
            <th><?php echo _('Renewal Cost'); ?></th>
        </tr>
        </thead>
        <tbody><?php

        foreach ($list as $row) { ?>

            <tr>
                <td><a href="<?php echo WEB_ROOT; ?>/ssl/edit.php?sslcid=<?php echo (int) $row->id; ?>"><?php echo $row->name; ?></a></td>
                <td data-order="<?php echo htmlspecialchars($reason_names($row), ENT_QUOTES, 'UTF-8'); ?>"><?php
                    foreach ($row->reasons as $key) {
                        $description = $key === 'domain' ? $domain_problems[$row->domain_problem] : $reasons[$key][1];
                        echo $layout->statusBadge($reason_label($row, $key), $description, $reasons[$key][2]) . ' ';
                    } ?></td>
                <td><?php if ($row->domain_id !== null) { ?><a href="<?php echo WEB_ROOT; ?>/domains/edit.php?did=<?php echo (int) $row->domain_id; ?>"><?php echo $row->domain; ?></a><?php } ?></td>
                <td data-order="<?php echo (string) $row->domain_expiry_date; ?>"><?php echo $row->domain_expiry_date; ?></td>
                <td data-order="<?php echo $row->expiry_date; ?>"><?php echo $row->expiry_date; ?></td><?php
                if ($order_dates) {
                    // Empty dates sort after every date
                    $order_shown = DomainMOD\SslOrderDate::shown($row->order_expiry_date); ?>
                <td data-order="<?php echo $order_shown !== '' ? $order_shown : '9999-99-99'; ?>"><?php echo $order_shown; ?></td><?php
                } ?>
                <td data-order="<?php echo $days_left($row); ?>"><?php echo $days_left_text($row); ?></td>
                <td><?php echo $row->provider_name; ?></td>
                <td><?php echo $row->owner_name; ?> (<?php echo $row->username; ?>)</td>
                <td><?php echo $row->type; ?></td>
                <td data-order="<?php echo $cost_order($row); ?>"><?php echo $cost_text($row); ?></td>
            </tr><?php

        } ?>

        </tbody>
    </table>
    </div><?php

} else {

    echo _('No results.') . '<BR>';

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
</body>
</html>
