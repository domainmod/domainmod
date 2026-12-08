<?php
/**
 * /reporting/domains/at-risk.php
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
require_once DIR_INC . '/settings/reporting-domain-at-risk.inc.php';

$system->authCheck();
// Rates for every currency in use, or the lists and reports below would leave out what uses a missing one
(new DomainMOD\Conversion())->ensureRates($_SESSION['s_user_id'] ?? 0, $_SESSION['s_default_currency'] ?? '');
$pdo = $deeb->cnxx;

$export_data = (int) ($_GET['export_data'] ?? 0);
// The transfer lock and registry status reasons come with the 4.27.0 database update (DomainMOD\DomainStatus)
$status_available = DomainMOD\DomainStatus::isAvailable($pdo);
// Which domains the list shows: all of them, or those a tile counts (anything else shows all)
$show = is_string($_GET['show'] ?? null) ? $_GET['show'] : 'all';
$show_values = array('all', 'overdue', 'soon', 'autorenew', 'nofee');
if ($status_available) $show_values = array_merge($show_values, array('lock', 'registry'));
// Renew or Drop's reason (DomainMOD\RenewalDecision): a domain marked to drop whose auto-renewal is still on
$decision_available = DomainMOD\RenewalDecision::isAvailable($pdo);
if ($decision_available) $show_values[] = 'dropping';
if (!in_array($show, $show_values, true)) $show = 'all';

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
$soon_end = $time->userTodayPlusDays($soon_days, $today);
$renewal_rows = $reporting->renewalDomainsWithStatus($time->userTodayPlusDays($risk_days + 1, $today));
$at_risk = $reporting->atRiskDomains($renewal_rows, $today, $risk_end);
// The domains that renew as normal in the same window, for the line under the tiles, counted by ReportFigures from
// these same rows, as the Reporting page and the Dashboard count their figures
$figures = new DomainMOD\ReportFigures($pdo, $reporting, $time, $_SESSION['s_user_id'] ?? 0, false);
$figures->useRows('domains', $renewal_rows, $today);
$renewing_normally = $figures->renewingNormally('domains');

// Why each domain is listed (it can be more than one), as Reporting::atRiskDomainReasons() gives them, which the
// Dashboard's line counts too
$row_reasons = function ($row) use ($today, $soon_end) {
    return DomainMOD\Reporting::atRiskDomainReasons($row, $today, $soon_end);
};

$counts = array_fill_keys($show_values, 0);
unset($counts['all']);
foreach ($at_risk as $row) {
    foreach ($row_reasons($row) as $key) {
        if (isset($counts[$key])) $counts[$key]++;
    }
}

$list = $show === 'all' ? $at_risk : array_values(array_filter($at_risk, function ($row) use ($row_reasons, $show) {
    return in_array($show, $row_reasons($row), true);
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

// The days left as a number (negative once overdue), and a cost as a number (no fee or no rate sort first), so the
// list's columns sort by value
$days_left = function ($row) use ($today) {
    return (int) round((strtotime($row->expiry_date) - strtotime($today)) / 86400);
};
$cost_order = function ($row) {
    return !$row->has_fee || !$row->has_rate ? -1 : round((float) $row->converted_cost, 2);
};

$days_left_text = function ($row) use ($days_left) {
    $left = $days_left($row);
    return $left < 0 ? _('Overdue') : number_format($left);
};

$yes_no = function ($value) {
    return $value == '1' ? _('Yes') : _('No');
};

// The reasons, as badges in the list and as plain text in the export
$reasons = array(
    'overdue' => array(_('Overdue'), _('Past its expiry date'), 'danger'),
    'soon' => array($soon_label, $soon_tooltip, 'danger'),
    'autorenew' => array(_('Auto-Renewal Off'), _('Auto-renewal is off'), 'warning'),
    'nofee' => array(_('No Fee or Rate'), _('No fee, or no conversion rate for its currency'), 'secondary'));
if ($status_available) {
    $reasons['lock'] = array(_('Transfer Lock Off'), _('The transfer lock is off'), 'warning');
    $reasons['registry'] = array(_('Registry Hold or Deletion'), _('The registry has it on hold or is deleting or restoring it'), 'danger');
}
if ($decision_available) {
    $reasons['dropping'] = array(_('Marked to Drop'), _('Marked to drop, but auto-renewal is on'), 'warning');
}

// The list's heading, also written to the export
$list_heading = $show === 'all' ? _('All At-Risk Domains') : $reasons[$show][0];

$expiration_days_text = sprintf(ngettext('%s day', '%s days', $expiration_days), $expiration_days);
if ($status_available) {
    $intro = sprintf(_('This report lists the live domains that might not renew: those expiring in the next %1$s days that have auto-renewal or the transfer lock turned off, are on hold at the registry, or are being deleted or restored by the registry, and all live domains past their expiry date.'), $risk_days) . ' ' . sprintf(_('This report always looks %1$s days ahead, separately from the Expiration Days setting (currently %2$s) that the Dashboard and the reminder emails use.'), $risk_days, $expiration_days_text);
} else {
    $intro = sprintf(_('Domains that might not renew: those expiring in the next %1$s days with auto-renewal off, plus any past their expiry date. This report always looks %1$s days ahead, separately from the Expiration Days setting (currently %2$s) that the Dashboard and the reminder emails use.'), $risk_days, $expiration_days_text);
}
if ($decision_available) {
    $intro .= ' ' . _('Domains marked to drop on Renew or Drop are listed only when auto-renewal is on, or for a transfer lock or registry problem.');
}

// Domains with auto-renewal off that expire later aren't listed here either, so a line links to all of them on the
// Domains list, counted the same way
$manual_list = new DomainMOD\DomainList($pdo, $_SESSION['s_user_id'], array());
$manual_count = $manual_list->count(DomainMOD\DomainList::filterSql($manual_list->filterParts(
    DomainMOD\DomainList::normalizeState(array('is_active' => 'LIVE', 'autorenew' => 'off')), '', '', '')));

// Domains without a transfer lock that expire later aren't listed here, so a line links to all of them on the Domains
// list, counted by the list's own query (the same joins and filters), so the number matches what the link shows
$unlocked_count = 0;
if ($status_available) {
    $unlocked_list = new DomainMOD\DomainList($pdo, $_SESSION['s_user_id'], array());
    $unlocked_count = $unlocked_list->count(DomainMOD\DomainList::filterSql($unlocked_list->filterParts(
        DomainMOD\DomainList::normalizeState(array('is_active' => 'LIVE')), '', '', '')) . DomainMOD\DomainStatus::filterCondition('unlocked'));
}

if ($export_data === 1 && $list) {

    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export_file = $export->openFile(_('at_risk_domains_report'), $today);

    $row_contents = array($page_title);
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    $row_contents = array($intro);
    $export->writeRow($export_file, $row_contents);

    $row_contents = array($list_heading);
    $export->writeRow($export_file, $row_contents);

    $row_contents = array(_('Number of Domains') . ':', number_format(count($list)));
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    $row_contents = array(
        _('Domain'),
        _('Expiry Date'),
        _('Days Left'),
        _('Registrar'),
        _('Account'),
        _('Auto-Renewal'),
        _('Renewal Cost'),
        _('Reasons')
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
            $cost_text($row),
            implode(', ', array_map(function ($key) use ($reasons) { return $reasons[$key][0]; }, $row_reasons($row)))
        );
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
<?php echo $layout->reportTypeSwitch('atrisk', 'domains', $show === 'all' ? array() : array('show' => $show), $hosting_available); ?>
<?php echo $layout->calloutTop(); ?>
<?php echo $intro; ?>
<?php echo $layout->calloutBottom(); ?>

<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
$layout->addPageAction(_('View Full Report'), $report_filename, 'bi-arrow-counterclockwise');
if ($list) $layout->addPageAction(_('Export Report'), $report_filename . '?export_data=1&show=' . $show, 'bi-download'); ?>

<?php
// The tiles count reasons, and a domain can have more than one, so a line first gives the number of domains behind them
$total_at_risk = count($at_risk);
// Counted by their expiry dates, never by the overdue reason, which a domain marked to drop doesn't have
$expiring_at_risk = count(array_filter($at_risk, function ($row) use ($today) {
    return $row->expiry_date >= $today;
}));
echo '<p class="domainmod-intro">' . sprintf(ngettext('%1$s at-risk domain: %2$s overdue and %3$s expiring in the next %4$s days.', '%1$s at-risk domains: %2$s overdue and %3$s expiring in the next %4$s days.', $total_at_risk), number_format($total_at_risk), number_format($total_at_risk - $expiring_at_risk), number_format($expiring_at_risk), number_format($risk_days));
// Then how the tiles overlap: which of the domains still to renew have auto-renewal or the transfer lock off, and which
// the registry has on hold or is deleting (Greg's choice, 2026-11-27, so every tile's number explains itself)
foreach (array(DomainMOD\AtRiskSummary::domainsExpiring($counts, $expiring_at_risk, $risk_days), DomainMOD\AtRiskSummary::domainsRegistry($counts),
    DomainMOD\AtRiskSummary::domainsDropping($counts)) as $sentence) {
    if ($sentence !== '') echo ' ' . htmlspecialchars($sentence, ENT_QUOTES, 'UTF-8');
}
if (array_sum($counts) > $total_at_risk) echo ' ' . _('A domain can have more than one reason, so the tiles can add up to more.');
echo '</p>'; ?>
<div class="row gy-4"><?php
    echo $dashboard->displayPanel(_('Overdue'), $counts['overdue'], 'danger', 'bi-exclamation-triangle', '/reporting/domains/at-risk.php?show=overdue#domain-list', _('At-Risk Domains'));
    echo $dashboard->displayPanel($soon_label, $counts['soon'], 'danger', 'bi-alarm', '/reporting/domains/at-risk.php?show=soon#domain-list', _('At-Risk Domains'));
    echo $dashboard->displayPanel(sprintf(_('Auto-Renewal Off (%s days)'), $risk_days), $counts['autorenew'], 'warning', 'bi-arrow-repeat', '/reporting/domains/at-risk.php?show=autorenew#domain-list', _('At-Risk Domains'));
    echo $dashboard->displayPanel(_('No Fee or Rate'), $counts['nofee'], 'secondary', 'bi-question-circle', '/reporting/domains/at-risk.php?show=nofee#domain-list', _('At-Risk Domains'));
    if ($status_available) {
        echo $dashboard->displayPanel(sprintf(_('Transfer Lock Off (%s days)'), $risk_days), $counts['lock'], 'warning', 'bi-unlock', '/reporting/domains/at-risk.php?show=lock#domain-list', _('At-Risk Domains'));
        echo $dashboard->displayPanel(_('Registry Hold or Deletion'), $counts['registry'], 'danger', 'bi-slash-circle', '/reporting/domains/at-risk.php?show=registry#domain-list', _('At-Risk Domains'));
    }
    if ($decision_available) {
        echo $dashboard->displayPanel(_('Marked to Drop, Auto-Renewal On'), $counts['dropping'], 'warning', 'bi-signpost-split', '/reporting/domains/at-risk.php?show=dropping#domain-list', _('At-Risk Domains'));
    } ?>
</div><?php
// The lines under the cards sit together, so only the first has the gap above it and only the last the usual gap
// below. The first two each count every live domain, then say how many of them are the ones its tile counts,
// expiring in the next 30 days. The last counts the domains in the same 30 days that aren't at risk, with a link to the
// report that lists every renewal (Greg's choice, 2026-11-27).
$under_tiles = array();
// The domains in the window, from the tile's domains. The Domains list these lines count and link to shows every domain,
// with or without a fee or rate, so they're all counted.
$in_list = function ($key) use ($at_risk, $row_reasons) {
    return count(array_filter($at_risk, function ($row) use ($key, $row_reasons) {
        return in_array($key, $row_reasons($row), true);
    }));
};
// The live domains with auto-renewal off that expire in the window, by their expiry dates, so one marked to drop (which
// has no auto-renewal reason) is still counted
$autorenew_in_window = count(array_filter($renewal_rows, function ($row) use ($today, $risk_end) {
    return $row->autorenew != '1' && $row->expiry_date >= $today && $row->expiry_date <= $risk_end;
}));
if ($manual_count > 0) {
    $in_window = DomainMOD\AtRiskSummary::inWindow($manual_count, $autorenew_in_window, $risk_days);
    $under_tiles[] = htmlspecialchars(sprintf(ngettext('%s live domain has auto-renewal off.', '%s live domains have auto-renewal off.', $manual_count), number_format($manual_count)) . ($in_window !== '' ? ' ' . $in_window : ''), ENT_QUOTES, 'UTF-8')
        . ' <a href="' . WEB_ROOT . '/domains/?autorenew=off">' . _('View on the Domains list') . '</a>';
}
if ($unlocked_count > 0) {
    $in_window = DomainMOD\AtRiskSummary::inWindow($unlocked_count, $in_list('lock'), $risk_days);
    $under_tiles[] = htmlspecialchars(sprintf(ngettext('%s live domain has no transfer lock.', '%s live domains have no transfer lock.', $unlocked_count), number_format($unlocked_count)) . ($in_window !== '' ? ' ' . $in_window : ''), ENT_QUOTES, 'UTF-8')
        . ' <a href="' . WEB_ROOT . '/domains/?lock=unlocked">' . _('View on the Domains list') . '</a>';
}
if ($renewing_normally > 0) {
    // TRANSLATORS: %1$s is a number of domains, and %2$s a number of days (30)
    $under_tiles[] = htmlspecialchars(sprintf(ngettext('%1$s more domain renews in the next %2$s days with auto-renewal on.', '%1$s more domains renew in the next %2$s days with auto-renewal on.', $renewing_normally), number_format($renewing_normally), number_format($risk_days)), ENT_QUOTES, 'UTF-8')
        . ' <a href="' . WEB_ROOT . '/reporting/domains/upcoming-renewals.php?days=' . $risk_days . '#domain-list">' . _('View on Upcoming Renewals') . '</a>';
}
$last = count($under_tiles) - 1;
foreach ($under_tiles as $index => $line) {
    $gap_below = $index < $last ? ' mb-2' : '';
    if ($index === 0) {
        echo '<p class="mt-4' . $gap_below . '">' . $line . '</p>';
    } else {
        echo '<p' . ($gap_below !== '' ? ' class="mb-2"' : '') . '>' . $line . '</p>';
    }
} ?>

<h2 class="h4 mt-4" id="domain-list"><?php echo $list_heading; ?></h2><?php

if ($show !== 'all') { ?>
    <a href="<?php echo $report_filename; ?>#domain-list"><?php echo _('Show all at-risk domains'); ?></a><BR><BR><?php
}

if ($list) { ?>

    <strong><?php echo _('Number of Domains'); ?>:</strong> <?php echo number_format(count($list)); ?><BR><BR>

    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('At-Risk Domains Report'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('Domain'); ?></th>
            <th><?php echo _('Reasons'); ?></th>
            <th><?php echo _('Expiry Date'); ?></th>
            <th><?php echo _('Days Left'); ?></th>
            <th><?php echo _('Registrar'); ?></th>
            <th><?php echo _('Account'); ?></th>
            <th><?php echo _('Auto-Renewal'); ?></th>
            <th><?php echo _('Renewal Cost'); ?></th>
        </tr>
        </thead>
        <tbody><?php

        foreach ($list as $row) { ?>

            <tr>
                <td><a href="<?php echo WEB_ROOT; ?>/domains/edit.php?did=<?php echo (int) $row->id; ?>"><?php echo $row->domain; ?></a></td>
                <td data-order="<?php echo htmlspecialchars(implode(', ', array_map(function ($key) use ($reasons) { return $reasons[$key][0]; }, $row_reasons($row))), ENT_QUOTES, 'UTF-8'); ?>"><?php
                    foreach ($row_reasons($row) as $key) {
                        echo $layout->statusBadge($reasons[$key][0], $reasons[$key][1], $reasons[$key][2]) . ' ';
                    } ?></td>
                <td data-order="<?php echo $row->expiry_date; ?>"><?php echo $row->expiry_date; ?></td>
                <td data-order="<?php echo $days_left($row); ?>"><?php echo $days_left_text($row); ?></td>
                <td><?php echo $row->registrar_name; ?></td>
                <td><?php echo $row->owner_name; ?> (<?php echo $row->username; ?>)</td>
                <td><?php echo $yes_no($row->autorenew); ?></td>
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
