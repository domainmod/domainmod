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

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();
$form = new DomainMOD\Form();
$time = new DomainMOD\Time();
$reporting = new DomainMOD\Reporting();
$currency = new DomainMOD\Currency();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/reporting-main.inc.php';

$system->authCheck();

$report = $_REQUEST['report'] ?? '';

// The Hosting reports are listed once the database update has added the hosting tables
$hosting_available = DomainMOD\Hosting::isAvailable();

/*
 * The cards' figures (Greg's choices, 2026-11-27), from the rows and rules the reports use (see ReportFigures), so each
 * matches the report it opens: what's at risk, the missing fees, the next 30 days' renewals, the yearly costs, and the
 * potential savings. Each is added to its line on the card (see Layout::landingLinks()). They use the conversion rates
 * already saved, so the menu never waits on a rate lookup: a renewal without a rate shows its count only, a fee without
 * one is left out of the costs and the savings, and an auto-renewing hosting service without one counts as at risk, as
 * the reports count them with the same saved rates. A report's own page looks up any missing rate when it's opened, so its figures can then differ
 * from the card's until the card's page is loaded again.
 */
$figures = new DomainMOD\ReportFigures($deeb->cnxx, $reporting, $time, $_SESSION['s_user_id'] ?? 0, $hosting_available);
$at_risk = $figures->atRisk();
$at_risk_reasons = $figures->atRiskReasons();
$missing_fees = $figures->missingFees();
$upcoming = $figures->upcoming();
$cost_totals = $figures->costTotals();
$tld_saving = $figures->tldSaving();
$ssl_saving = $figures->sslSaving();

// An amount in the user's currency, as the reports show it
$money = function ($amount) use ($currency) {
    return $currency->format($amount, $_SESSION['s_default_currency_symbol'], $_SESSION['s_default_currency_symbol_order'],
        $_SESSION['s_default_currency_symbol_space']);
};

// A menu card's lines (ReportTypes::menu()) with each type's figure added, from $figure($type), or none when it gives
// null
$with_figures = function ($links, $types, $figure) {
    foreach ($links as $index => $link) {
        $type = $types[$index] ?? '';
        $value = $figure($type);
        if ($value !== null) $links[$index][4] = $value;
    }
    return $links;
};

// What's at risk: the count in red, as "3 at risk" (with how many are due within 3 days, when any are, as "3 at risk,
// 1 within 3 days"), or a muted "None"
$at_risk_figure = function ($type) use ($at_risk, $at_risk_reasons) {
    if (!isset($at_risk[$type])) return null;
    $count = $at_risk[$type];
    if ($count === 0) return array('text' => _('None'), 'spoken' => _('nothing at risk'), 'tone' => 'none');
    $soon = DomainMOD\AtRiskSummary::cardSoon($count, $at_risk_reasons[$type] ?? array());
    if ($soon !== null) return array('text' => $soon, 'spoken' => $soon, 'tone' => 'alert');
    $text = sprintf(ngettext('%s at risk', '%s at risk', $count), number_format($count));
    return array('text' => $text, 'spoken' => $text, 'tone' => 'alert');
};

// The missing fees, as the fees report's Missing Fees section lists them: the count in red, or a muted "None missing"
$missing_figure = function ($type) use ($missing_fees) {
    if (!isset($missing_fees[$type])) return null;
    $count = $missing_fees[$type];
    if ($count === 0) return array('text' => _('None missing'), 'spoken' => _('no missing fees'), 'tone' => 'none');
    return array('text' => sprintf(ngettext('%s missing', '%s missing', $count), number_format($count)),
        'spoken' => sprintf(ngettext('%s missing fee', '%s missing fees', $count), number_format($count)), 'tone' => 'alert');
};

// The next 30 days' renewals, as the Upcoming Renewals report's 30-day tile counts them: how many and what they'll
// cost, just how many when any of them is missing a fee or a rate (the cost would leave those out), or a muted "None".
// All's line is every type's figures added together, as the All Renewals report's 30-day tile shows them.
$upcoming_figure = function ($type) use ($upcoming, $money) {
    if (!isset($upcoming[$type])) return null;
    $count = $upcoming[$type]['count'];
    $days = DomainMOD\ReportFigures::UPCOMING_DAYS;
    if ($count === 0) return array('text' => _('None'),
        // TRANSLATORS: %s is a number of days
        'spoken' => sprintf(ngettext('no renewals in the next %s day', 'no renewals in the next %s days', $days), $days), 'tone' => 'none');
    if ($upcoming[$type]['missing'] > 0) return array('text' => number_format($count),
        'spoken' => sprintf(ngettext('%1$s renewal in the next %2$s days', '%1$s renewals in the next %2$s days', $count),
            number_format($count), $days), 'tone' => '');
    $cost = $money($upcoming[$type]['cost']);
    // TRANSLATORS: %1$s is a number of renewals and %2$s what they'll cost, such as "4 · $62.10"
    return array('text' => sprintf(_('%1$s · %2$s'), number_format($count), $cost),
        'spoken' => sprintf(ngettext('%1$s renewal in the next %2$s days, costing %3$s',
            '%1$s renewals in the next %2$s days, costing %3$s', $count), number_format($count), $days, $cost), 'tone' => '');
};

// Each cost report's yearly total as it opens (its default grouping, with every date): the total in the user's
// currency, even when the report leaves out items with no fee or no conversion rate (its own total leaves them out
// too, with a note under it), a muted "None" when there's nothing to add up, or no figure when every item is left out,
// since the report then shows no total, only its note
$total_costs_figure = function ($type) use ($cost_totals, $money) {
    if (!isset($cost_totals[$type])) return null;
    $totals = $cost_totals[$type];
    if ($totals['left_out'] === 0 && round($totals['total'], 2) == 0) return array('text' => _('None'),
        'spoken' => _('no costs'), 'tone' => 'none');
    if ($totals['count'] === 0) return null;
    $cost = $money($totals['total']);
    // TRANSLATORS: A yearly total on the Reporting page's Total Costs card. %s is an amount, such as "$1,240.00".
    return array('text' => sprintf(_('%s a year'), $cost),
        // TRANSLATORS: The same yearly total, as screen readers say it. %s is an amount, such as "$1,240.00".
        'spoken' => sprintf(_('%s a year in total'), $cost), 'tone' => '');
};

// The domains for sale (from the 5.01.0 database update, see DomainMOD\DomainInvesting), or null before it
$for_sale_count = $figures->forSaleCount();

// This calendar year's profit or loss, as Profit and Loss's By Year shows this year's net (see
// ReportFigures::profitLossThisYear()), or null before the ledger is there (the 5.01.0 database update)
$profit_loss = $figures->profitLossThisYear();

// How many domains overdue or due in the next 30 days are still Undecided on Renew or Drop (see
// ReportFigures::undecidedRenewals()), or null before the 5.01.0 database update adds the decision columns
$undecided_count = $figures->undecidedRenewals();

// Profit and Loss's figure: this year's profit or loss in the user's currency, shown as the report shows it (exact, in
// the currency it was worked out in), "Broke even this year" when it nets to zero, "Nothing recorded this year" (as the
// report says "Nothing Recorded Yet") with no entries this year, or no figure when every entry this year is left out
// for having no conversion rate, since its Net would then leave out everything recorded
$profit_loss_figure = function ($profit_loss) use ($currency) {
    if ($profit_loss === null) return '';
    if ($profit_loss['entries'] === 0) return _('Nothing recorded this year');
    if ($profit_loss['valued'] === 0) return '';
    $net = $profit_loss['net'];
    $sign = DomainMOD\DomainLedger::compare($net, '0');
    if ($sign === 0) return _('Broke even this year');
    $amount = $profit_loss['report']->moneyText($currency, ltrim($net, '-'));
    // TRANSLATORS: This year's profit on the Reporting page's Profit and Loss tile. %s is an amount, such as "$1,240.00".
    if ($sign > 0) return sprintf(_('%s profit this year'), $amount);
    // TRANSLATORS: This year's loss on the Reporting page's Profit and Loss tile. %s is an amount, such as "$310.00".
    return sprintf(_('%s loss this year'), $amount);
};

// Whether nothing in Needs Attention has anything to show. Until the Data Warehouse's problems are counted here (with
// its on/off switch, held/dw-switch.patch), an installation with a Data Warehouse server never gets the all-clear,
// since Potential Problems may list something.
$attention_clear = array_sum($at_risk) === 0 && !$figures->dataWarehouseInUse();
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<h2 class="h5 mb-3"><?php echo _('Needs Attention'); ?></h2><?php
if ($attention_clear) { ?>
<p class="small text-body-secondary mb-3"><i class="bi bi-check-circle-fill text-success me-1" aria-hidden="true"></i><?php echo _('Nothing needs attention right now.'); ?></p><?php
} ?>
<div class="row g-3"><?php
    if ($hosting_available) {
        // TRANSLATORS: %s is a number of days
        $atrisk_description = sprintf(ngettext("What's overdue or needs attention in the next %s day, and hosting renewals to confirm",
            "What's overdue or needs attention in the next %s days, and hosting renewals to confirm", DomainMOD\Reporting::AT_RISK_DAYS),
            DomainMOD\Reporting::AT_RISK_DAYS);
    } else {
        // TRANSLATORS: %s is a number of days
        $atrisk_description = sprintf(ngettext("What's overdue or needs attention in the next %s day",
            "What's overdue or needs attention in the next %s days", DomainMOD\Reporting::AT_RISK_DAYS), DomainMOD\Reporting::AT_RISK_DAYS);
    }
    // Red, as the one card that's urgent (Greg's choice, 2026-11-27)
    echo $layout->landingLinks(_('At-Risk Renewals'), $atrisk_description, $with_figures(DomainMOD\ReportTypes::menu('atrisk', $hosting_available),
        DomainMOD\ReportTypes::types('atrisk', $hosting_available), $at_risk_figure), 'bi-exclamation-triangle', 'danger');
    // To show this tile to admins only (as the sidebar's Data Warehouse section is), wrap it in
    // if (isset($_SESSION['s_is_admin']) && $_SESSION['s_is_admin'] === 1) { ... }
    // Its summary of the Data Warehouse's problems (such as "2 accounts without a DNS zone", or "No problems found")
    // goes in as the tile's $detail once the Data Warehouse's on/off switch is in (held/dw-switch.patch)
    echo $layout->landingTile('/reporting/dw/potential-problems.php', _('Potential Problems'), _('Data Warehouse accounts and zones that need a look'), 'bi-heart-pulse', 'info'); ?>
</div>
<h2 class="h5 mt-4 mb-3"><?php echo _('Renewals'); ?></h2>
<div class="row g-3"><?php
    // Every report that comes in more than one type is a menu card listing them, with All first where there's a view of
    // every type together, and a single report is a tile (Greg's choice, 2026-11-26). Each report's switch reaches the
    // other types. Upcoming Renewals comes first, since its figures are what to act on (Greg's choice, 2026-11-27).
    // TRANSLATORS: %s is a number of days
    $renewals_description = sprintf(ngettext('What renewals will cost, month by month, and in the next %s day',
        'What renewals will cost, month by month, and in the next %s days', DomainMOD\ReportFigures::UPCOMING_DAYS), DomainMOD\ReportFigures::UPCOMING_DAYS);
    echo $layout->landingLinks(_('Upcoming Renewals'), $renewals_description, $with_figures(DomainMOD\ReportTypes::menu('renewals', $hosting_available),
        DomainMOD\ReportTypes::types('renewals', $hosting_available), $upcoming_figure), 'bi-calendar-event', 'info');
    echo $layout->landingLinks(_('Renewal Calendar'), _('What renews on each day'), DomainMOD\ReportTypes::calendarMenu($hosting_available), 'bi-calendar3', 'info'); ?>
</div>
<h2 class="h5 mt-4 mb-3"><?php echo _('Costs'); ?></h2>
<div class="row g-3"><?php
    // Every cost report together (Greg's choice, 2026-11-26): the cost reports for every type together and for each
    // type (each report's Group By menu chooses the grouping), the fees report for each type, and the two price
    // comparisons
    echo $layout->landingLinks(_('Total Costs'), _('By category, IP address, month, owner, and more'), $with_figures(DomainMOD\ReportTypes::menu('costs', $hosting_available),
        DomainMOD\ReportTypes::types('costs', $hosting_available), $total_costs_figure), 'bi-wallet2');
    echo $layout->landingLinks(_('Registrar and Provider Fees'), _('Fees in use, and any that are missing'), $with_figures(DomainMOD\ReportTypes::menu('fees', $hosting_available, array('all' => 0)),
        DomainMOD\ReportTypes::types('fees', $hosting_available), $missing_figure), 'bi-cash-coin');
    echo $layout->landingLinks(_('Price Comparisons'), _('The cheapest registrar or provider, and what you could save'), array(
        array('/reporting/domains/tld-pricing.php', _('TLDs'), _('TLD Price Comparison'), 'bi-globe2',
            // The potential yearly saving, as TLD Price Comparison's Potential Savings totals it, when there is one
            $tld_saving !== null && round($tld_saving['total'], 2) > 0 ? array('text' => sprintf(_('Save %s a year'), $money($tld_saving['total'])),
                'spoken' => sprintf(_('save %s a year'), $money($tld_saving['total'])), 'tone' => '') : array()),
        array('/reporting/ssl/ssl-pricing.php', _('SSL Certificates'), _('SSL Price Comparison'), 'bi-lock',
            // The potential yearly saving, as SSL Price Comparison's Potential Savings totals it, when there is one
            $ssl_saving !== null && round($ssl_saving['total'], 2) > 0 ? array('text' => sprintf(_('Save %s a year'), $money($ssl_saving['total'])),
                'spoken' => sprintf(_('save %s a year'), $money($ssl_saving['total'])), 'tone' => '') : array())), 'bi-tags'); ?>
</div><?php
// Domain Investing (Greg's choice, 2026-12-06): the domains for sale, Profit and Loss, and Renew or Drop side by side,
// after Costs, shown once any of them is there
if ($for_sale_count !== null || $profit_loss !== null || $undecided_count !== null) { ?>
<h2 class="h5 mt-4 mb-3"><?php echo _('Domain Investing'); ?></h2>
<div class="row g-3"><?php
    // The domains for sale, a tile that opens the Domains for Sale page with its downloads
    if ($for_sale_count !== null) {
        echo $layout->landingTile('/domains/for-sale.php', _('Domains for Sale'), _('Your domains for sale, with a page and a CSV to upload anywhere'), 'bi-shop', 'secondary',
            sprintf(ngettext('%s domain for sale', '%s domains for sale', $for_sale_count), number_format($for_sale_count)));
    }

    // Profit and Loss, once the ledger is there, with this year's profit or loss
    if ($profit_loss !== null) {
        echo $layout->landingTile('/reporting/domains/profit-loss.php', _('Profit and Loss'), _('What each domain cost and earned, by domain, period, or group'), 'bi-graph-up-arrow', 'secondary',
            $profit_loss_figure($profit_loss));
    }

    // Renew or Drop (from the 5.01.0 database update, see DomainMOD\RenewOrDropReport), with how many domains overdue or
    // due in the next 30 days are still Undecided
    if ($undecided_count !== null) {
        echo $layout->landingTile('/domains/renew-or-drop.php?days=' . DomainMOD\ReportFigures::UPCOMING_DAYS, _('Renew or Drop'), _('Decide which domains to renew and which to let go before each renewal'), 'bi-signpost-split', 'secondary',
            sprintf(ngettext('%1$s undecided domain, overdue or due in the next %2$s days', '%1$s undecided domains, overdue or due in the next %2$s days', $undecided_count), number_format($undecided_count), DomainMOD\ReportFigures::UPCOMING_DAYS));
    } ?>
</div><?php
} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
