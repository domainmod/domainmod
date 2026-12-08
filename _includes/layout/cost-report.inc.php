<?php
/**
 * /_includes/layout/cost-report.inc.php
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
//@formatter:off
/*
 * The Domain Costs, SSL Costs, and Hosting Costs reports (reporting/domains/costs.php, reporting/ssl/costs.php, and
 * reporting/hosting/costs.php), after the page has set $cost_section, $cost_grouping
 * (DomainMOD\CostReport::grouping()), and its settings: the export, or the page with the type switch, its Group By and
 * date filter (which apply as soon as they're changed, see js/report-filter-auto-apply.js), summary, chart, and table.
 * Every view is an address (the filter is a GET form), and the request's values are read only when they're text, so an
 * array can't stop the page.
 *
 * A page that has already worked out the range itself (only Hosting Costs grouped by Month, whose range always has an
 * end) sets $cost_resolved_range to its start and end dates, and $cost_range_is_default to whether that's the 12-month
 * default, before including this file. The queries, the date form, the export link, and the export's heading then use
 * those dates, and this file's own parsing and its check for an end before the start are skipped.
 */
$system->authCheck();
// Rates for every currency in use, or the lists and reports below would leave out what uses a missing one
(new DomainMOD\Conversion())->ensureRates($_SESSION['s_user_id'] ?? 0, $_SESSION['s_default_currency'] ?? '');

$cost_report = new DomainMOD\CostReport($deeb->cnxx, $_SESSION['s_user_id'] ?? 0);
$cost_key = $cost_grouping['key'];

$export_data = DomainMOD\CostReport::exportRequested($_GET);

$submission_failed = 0;
if (isset($cost_resolved_range)) {

    list($new_start_date, $new_end_date) = $cost_resolved_range;
    $daterange = $new_start_date . ' - ' . $new_end_date;

} else {

    $daterange = is_string($_GET['daterange'] ?? null) ? $sanitize->text($_GET['daterange']) : '';

    list($new_start_date, $new_end_date) = $date->splitAndCheckRange($daterange);

    if ($new_start_date != '' && $new_start_date > $new_end_date) {

        $_SESSION['s_message_danger'] .= _('The end date is before the start date.') . '<BR>';
        $submission_failed = 1;

    }

}

// Whether the shown range can be cleared: any range, except the default one a resolved range falls back to
$range_clearable = isset($cost_resolved_range) ? empty($cost_range_is_default) : $new_start_date != '' && $new_end_date != '';

$cost_rows = array();
$cost_chart_rows = array();
$cost_subtotals = array();
$grand_total = null;
$number_total = 0;
$cost_left_out = array('no_fee' => 0, 'no_rate' => 0, 'no_currency' => 0);
if ($submission_failed != 1) {

    // The rows, totals, chart rows, and subtotals are read in one read-only snapshot, so a fee changed between them can't
    // make the table, the chart, the summary card, and each group's share disagree
    // The items left out for having no fee or rate are counted in the same snapshot (see DomainMOD\CostReport::leftOut())
    list($cost_rows, $cost_totals, $cost_chart_rows, $cost_subtotals, $cost_left_out) = DomainMOD\ListQuery::readInSnapshot($deeb->cnxx,
        function () use ($cost_report, $cost_section, $cost_grouping, $new_start_date, $new_end_date) {
            $rows = $cost_report->rows($cost_section, $cost_grouping, $new_start_date, $new_end_date);
            $totals = $cost_report->totals($cost_section, $cost_grouping, $new_start_date, $new_end_date);
            $left_out = $cost_report->leftOut($cost_section, $cost_grouping, $new_start_date, $new_end_date);
            if (!$rows) return array($rows, $totals, array(), array(), $left_out);
            return array($rows, $totals,
                $cost_report->chartRows($cost_section, $cost_grouping, $new_start_date, $new_end_date),
                $cost_report->subtotals($cost_section, $cost_grouping, $new_start_date, $new_end_date), $left_out);
        });
    $grand_total = $cost_totals->grand_total;
    $number_total = $cost_totals->number_total;

}
$total_rows = count($cost_rows);

// What each group's share is out of, or null when the grouping shows none or they can't be shown (a negative cost, or
// nothing to share), worked out once for the table, the export, and the chart (see DomainMOD\CostReport::shareWhole())
$cost_share_whole = $total_rows > 0 ? DomainMOD\CostReport::shareWhole($cost_grouping, $cost_rows, $cost_subtotals) : null;

$money = function ($amount) use ($currency) {
    return $currency->format($amount, $_SESSION['s_default_currency_symbol'],
        $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);
};

$grand_total = $money($grand_total);

/*
 * One cell of a row: its text (for the export), its HTML (for the table, with stored names echoed as they're saved,
 * already escaped), and its data-order (the raw number, for a cost, count, or cost per asset, and the unrounded share
 * for a share, empty for "-"), or null
 */
$reporting_months = new DomainMOD\Reporting();
$cost_list = DomainMOD\CostReport::SECTIONS[$cost_section]['list'];
$cost_share = function ($amount) use ($cost_share_whole, $layout) {
    return $layout->shareCell($amount, $cost_share_whole);
};
$cost_cell = function ($column, $row) use ($cost_list, $cost_subtotals, $money, $reporting_months, $cost_share) {
    $order = null;
    $link = '';
    switch ($column['value']) {
        case 'field':
            $text = DomainMOD\CostReport::fieldText($column, $row);
            if (!empty($column['tld'])) {
                return array('text' => '.' . $text, 'html' => '<bdi dir="ltr">.' . $text . '</bdi>', 'order' => null);
            }
            return array('text' => $text, 'html' => $text, 'order' => null);
        case 'cost':
            $amount = $row->total_cost;
            $text = $money($amount);
            $order = round((float) $amount, 2);
            break;
        case 'count':
            $text = $row->number_of_assets;
            $order = (int) $text;
            break;
        case 'per':
            $amount = $row->total_cost / $row->number_of_assets;
            $text = $money($amount);
            $order = round($amount, 2);
            break;
        case 'share':
            return $cost_share($row->total_cost);
        case 'group_share':
            return $cost_share($cost_subtotals['group'][$row->id]->total_cost ?? 0);
        case 'group_cost':
        case 'group_count':
        case 'group_per':
            $group = $cost_subtotals['group'][$row->id] ?? null;
            $group_cost = $group->total_cost ?? null;
            $group_count = $group->number_of_assets ?? 0;
            if ($column['value'] === 'group_count') {
                $text = $group_count;
                $order = (int) $group_count;
            } else {
                $amount = $column['value'] === 'group_cost' ? $group_cost : ($group_count ? $group_cost / $group_count : 0);
                $text = $money($amount);
                $order = round((float) $amount, 2);
            }
            break;
        case 'account':
            $text = $row->owner_name . ' (' . $row->username . ')';
            return array('text' => $text, 'html' => $text, 'order' => null);
        case 'year':
            return array('text' => $row->year, 'html' => $row->year, 'order' => null);
        case 'month':
            $text = $reporting_months->monthName($row->month);
            return array('text' => $text, 'html' => $text, 'order' => null);
        case 'month_cost':
        case 'year_cost':
            $amount = $column['value'] === 'month_cost'
                ? ($cost_subtotals['month'][$row->year . '-' . $row->month] ?? null)
                : ($cost_subtotals['year'][$row->year] ?? null);
            $text = $money($amount);
            $order = round((float) $amount, 2);
            break;
        default:
            $text = '';
    }
    $html = $text;
    if (isset($column['link'])) {
        $html = '<a href="' . $cost_list . '?' . $column['link'][0] . '=' . DomainMOD\CostReport::linkValue($column, $row) . '">' . $text . '</a>';
    }
    return array('text' => $text, 'html' => $html, 'order' => $order);
};

if ($submission_failed != 1 && $total_rows > 0 && $export_data) {

    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();

    if ($daterange == '') {

        $export_file = $export->openFile($cost_grouping['export_all'], strtotime($time->stamp()));

    } else {

        $export_file = $export->openFile($cost_grouping['export'], $new_start_date . '--' . $new_end_date);

    }

    $export->writeRow($export_file, array($page_title));

    $export->writeBlankRow($export_file);

    if ($daterange == '') {

        $row_contents = array(_('Date Range') . ':', _('All dates'));

    } elseif (!empty($cost_grouping['range_cells'])) {

        $row_contents = array(_('Date Range') . ':', $new_start_date, $new_end_date);

    } else {

        $row_contents = array(_('Date Range') . ':', $daterange);

    }
    $export->writeRow($export_file, $row_contents);

    if ($cost_section == 'hosting') {
        $number_label = _('Number of Hosting Services') . ':';
    } elseif ($cost_section == 'domains') {
        $number_label = _('Number of Domains') . ':';
    } else {
        $number_label = _('Number of SSL Certificates') . ':';
    }
    $export->writeRow($export_file, array($number_label, $number_total));

    // Hosting's totals are yearly figures, except Month's, which adds up the projected renewals in the range
    $export->writeRow($export_file, array(
        ($cost_section == 'hosting' && $cost_key !== 'month' ? _('Yearly Cost') : _('Total Cost')) . ':',
        $grand_total,
        $_SESSION['s_default_currency']
    ));

    // As on the page, the export says when its rows overlap
    if ($cost_section == 'domains' && $cost_key === 'service') {
        $export->writeRow($export_file, array(_('A domain linked to several hosting services counts under each of them, with its full cost, so the rows can add up to more than the total.')));
    }

    $export->writeBlankRow($export_file);

    $export->writeRow($export_file, array_map(function ($column) {
        return $column['csv'] ?? $column['heading'];
    }, $cost_grouping['columns']));

    // Every row has every cell in the export, its group's ones included
    foreach ($cost_rows as $row) {

        $export->writeRow($export_file, array_map(function ($column) use ($cost_cell, $row) {
            return $cost_cell($column, $row)['text'];
        }, $cost_grouping['columns']));

    }
    $export->closeFile($export_file);

}

if ($submission_failed == 1) $total_rows = 0;

/*
 * The type switch at the top: the selected button reopens the page with the address's own values (an invalid range and
 * its message included), and the other types get the grouping (DomainMOD\ReportTypes::url() opens Category for one they
 * don't have), plus the range the report used: a whole range that passed its check, or on Hosting by Month, the one
 * resolveMonthRange() took, whether the address gave it or it's the default, so switching type keeps the same months
 * (Greg's choice, 2026-11-26).
 */
$hosting_available = DomainMOD\Hosting::isAvailable($deeb->cnxx);
$page_query = array('group' => $cost_key);
if (is_string($_GET['daterange'] ?? null) && $_GET['daterange'] !== '') $page_query['daterange'] = $_GET['daterange'];
$switch_query = array('group' => $cost_key);
if (isset($cost_resolved_range) || ($submission_failed != 1 && $new_start_date != '' && $new_end_date != '')) {
    $switch_query['daterange'] = $new_start_date . ' - ' . $new_end_date;
}

// The date field holds the range as the report used it, so one the picker would clear as the page loads (a single date,
// which the report reads as a one-day range) is still what the next change sends. A range with its end before its start
// keeps its text, as does anything the report didn't read as a range.
$daterange_field = $submission_failed != 1 && $new_start_date != '' && $new_end_date != '' ? $new_start_date . ' - ' . $new_end_date : $daterange;
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
    <?php require_once DIR_INC . '/layout/date-range-picker-head.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php echo $layout->reportTypeSwitch('costs', $cost_section, $page_query, $hosting_available, $switch_query); ?>
<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
$layout->addPageAction(_('View Full Report'), $report_filename . '?' . http_build_query(array('group' => $cost_key)), 'bi-arrow-counterclockwise');
if ($total_rows > 0) {
    $layout->addPageAction(_('Export Report'), $report_filename . '?' . http_build_query(array('group' => $cost_key,
        'export_data' => 1, 'daterange' => html_entity_decode($daterange, ENT_QUOTES, 'UTF-8'))), 'bi-download');
}

// Whether the report covers a date range (a whole, valid one), or every date. The summary below uses it too.
$report_has_range = $new_start_date != '' && $new_end_date != '';
$report_range = $report_has_range ? array('daterange' => $new_start_date . ' - ' . $new_end_date) : array(); ?>

<?php // The Group By menu, the date filter, and their button on one row, with a way back to every date once a range is set ?>
<form method="get" action="<?php echo $report_filename; ?>" class="domainmod-form">
    <div class="domainmod-date-filter d-flex flex-wrap align-items-center gap-2 mb-3">
        <label for="group" class="form-label fw-bold mb-0"><?php echo _('Group By'); ?></label>
        <select name="group" id="group" class="form-select w-auto"><?php
            foreach (DomainMOD\CostReport::groupings($cost_section) as $cost_option) {
                echo $form->showDropdownOption($cost_option['key'], $cost_option['label'], $cost_key);
            } ?>
        </select>
        <label for="daterange" class="form-label fw-bold mb-0"><?php echo _('Filter by Date Range'); ?></label>
        <input type="text" name="daterange" id="daterange" class="form-control w-auto" size="23" dir="ltr" value="<?php echo $daterange_field; ?>" />
        <?php echo $form->showSubmitButton(_('Filter Report'), '', ''); ?>
        <?php if ($range_clearable) echo $layout->linkButton($report_filename . '?' . http_build_query(array('group' => $cost_key)), _('Clear')); ?>
    </div>
</form>
<?php
/*
 * The dates the report covers, under the filter, then the summary: one card with the number of domains or SSL
 * certificates as its number, the total cost as its detail line, and a View link to the table below. The total is
 * money, so it never goes in the card's number, which Dashboard::displayPanel() rounds to a whole number. A report with
 * nothing in it gets an empty state instead, and a date range that failed its check shows only its error.
 */
if ($submission_failed != 1) {

    echo $layout->factList(array(array(
        'label' => _('Date Range'),
        'value' => $report_has_range ? $new_start_date . ' - ' . $new_end_date : _('All dates'),
        'ltr' => $report_has_range
    )));

    $report_url = '/reporting/' . $report_section . '/' . $report_filename;
    $report_group_url = $report_url . '?' . http_build_query(array('group' => $cost_key));

    // Hosting's costs are yearly figures, and its Month grouping shows projected renewals, so the report says which.
    // The other groupings' counts link to the Hosting list, which also shows services with no fee or rate, so the
    // report says why a count can be lower than the list it opens.
    // A domain linked to several hosting services counts under each of them (see DomainMOD\CostReport)
    if ($report_section == 'domains' && $cost_key === 'service') {
        echo '<p class="domainmod-intro">' . _('A domain linked to several hosting services counts under each of them, with its full cost, so the rows can add up to more than the total.') . '</p>';
    }
    // A report with each group's share says what the shares are out of (Hosting's intro below already says it), and
    // that the lists its counts link to also show the items it leaves out
    if ($report_section != 'hosting' && DomainMOD\CostReport::hasShares($cost_grouping)) {
        echo '<p class="domainmod-intro">' . _('Counts and costs include only items with a fee and a conversion rate.')
            . ($cost_key !== 'month' ? ' ' . _('The linked lists also show items without a fee or a conversion rate.') : '') . '</p>';
    }
    if ($report_section == 'hosting') {
        echo '<p class="domainmod-intro">' . ($cost_key === 'month'
            ? _('This shows projected renewals: every renewal of each hosting service in the date range, one billing term\'s cost at a time, in the month it falls in. The range is at most 36 months and opens at the 12 months starting this month.')
            : _('This report shows yearly figures, each hosting service\'s cost per billing term scaled to 12 months. Cancelled hosting services are left out.')
                . ' ' . _('Counts and costs include only services with a fee and a conversion rate. The list they link to also shows services without them.')) . '</p>';
    }

    if ($total_rows > 0) {

        // The amount and its currency code stay in order on right-to-left pages (isolated with Unicode marks, since
        // the card's detail line is plain text). displayPanel() prints the link as given, so its & is escaped here.
        $report_total = "\u{2066}" . $grand_total . ' ' . $_SESSION['s_default_currency'] . "\u{2069}";
        $report_card_url = $report_url . '?' . http_build_query(array('group' => $cost_key) + $report_range, '', '&amp;') . '#' . $slug;

        echo '<div class="row gy-4 mb-4">';
        if ($report_section == 'hosting') {
            // A yearly figure says so, while Month's total is the projected renewals in the range
            // TRANSLATORS: A Hosting Costs total. %s is an amount and its currency code, such as "$120.00 USD".
            $hosting_total = $cost_key === 'month' ? $report_total : sprintf(_('%s a year'), $report_total);
            echo $dashboard->displayPanel(_('Hosting Services'), (int) $number_total, 'danger', 'bi-hdd-rack', $report_card_url, $report_name, $hosting_total);
        } elseif ($report_section == 'domains') {
            echo $dashboard->displayPanel(_('Domains'), (int) $number_total, 'danger', 'bi-globe2', $report_card_url, $report_name, $report_total);
        } else {
            echo $dashboard->displayPanel(_('SSL Certificates'), (int) $number_total, 'danger', 'bi-lock', $report_card_url, $report_name, $report_total);
        }
        echo '</div>';

    } elseif ($report_has_range) {

        if ($report_section == 'hosting') {
            $report_empty_text = $cost_key === 'month'
                ? _('No hosting services with a fee and a conversion rate have a projected renewal between these dates.')
                : _('No hosting services with a fee and a conversion rate renew between these dates.');
        } elseif ($report_section == 'domains') {
            $report_empty_text = _('No live domains with a fee and a conversion rate expire between these dates.');
        } else {
            $report_empty_text = DomainMOD\SslOrderDate::isAvailable()
                ? _('No live SSL certificates with a fee and a conversion rate are due for renewal between these dates.')
                : _('No live SSL certificates with a fee and a conversion rate expire between these dates.');
        }
        // The link back to every date is left out when clearing the range would change nothing
        echo $layout->emptyState('bi-calendar-x', _('No costs in this date range'), $report_empty_text, '', '',
            $range_clearable ? $report_group_url : '', $range_clearable ? _('Clear the date range') : '');

    } else {

        if ($report_section == 'hosting') {
            $report_empty_text = _('Hosting services that aren\'t cancelled are counted here once they have a fee and a conversion rate.');
        } elseif ($report_section == 'domains') {
            $report_empty_text = _('Live domains are counted here once they have a fee and a conversion rate.');
        } else {
            $report_empty_text = _('Live SSL certificates are counted here once they have a fee and a conversion rate.');
        }
        echo $layout->emptyState('bi-cash-coin', _('No costs to report yet'), $report_empty_text);

    }

    // The items the view leaves out for having no fee or rate (see DomainMOD\FeeNotes::reportLines()), under the summary,
    // or under the empty state when every matching item was left out
    $cost_left_out_lines = (new DomainMOD\FeeNotes(($_SESSION['s_read_only'] ?? '') == '1'))->reportLines(
        $report_section, $cost_left_out['no_fee'], $cost_left_out['no_rate'], $cost_left_out['no_currency']);
    if ($cost_left_out_lines !== '') echo '<p class="mt-4">' . $cost_left_out_lines . '</p>';

}

if ($total_rows > 0) {

    // Each group's share of the total (Month: each month's cost)
    list($chart_labels, $chart_values) = $cost_report->chartData($cost_grouping, $cost_rows, $cost_chart_rows, $cost_subtotals);
    // Bars use the colour of the report's section ($cost_section, see Chart::SERIES_COLOURS), and doughnut slices the
    // palette's colours
    $chart_colour = $cost_section;
    if ($cost_grouping['chart']['type'] === 'bar') {
        echo $chart->bar($slug . '-chart', $report_name, $chart_labels, $chart_values, false, '', true, $chart_colour);
    } elseif ($cost_grouping['chart']['type'] === 'money_bars') {
        // Groups that overlap (a domain counts under each of its hosting services): horizontal money bars, largest first,
        // the first 15 and Other for the rest, as All Costs draws them
        $bar_values = array_map('floatval', $chart_values);
        arsort($bar_values);
        $bar_labels = array();
        $bar_amounts = array();
        $bar_other = 0.0;
        foreach ($bar_values as $bar_index => $bar_value) {
            if (count($bar_amounts) < 15) {
                $bar_labels[] = $chart_labels[$bar_index];
                $bar_amounts[] = $bar_value;
            } else {
                $bar_other += $bar_value;
            }
        }
        if ($bar_other > 0) {
            $bar_labels[] = _('Other');
            $bar_amounts[] = $bar_other;
        }
        echo $chart->stackedBars($slug . '-chart', $report_name, $bar_labels,
            array(array('name' => _('Domains'), 'colour' => $chart_colour, 'values' => $bar_amounts)), '', true);
    } else {
        echo $chart->doughnut($slug . '-chart', $report_name, $chart_labels, $chart_values, $chart_colour, $cost_share_whole);
    }

    // Month's table has only four short columns, so it stops at half the page on wide screens
    $narrow_table = $cost_key === 'month';
    if ($narrow_table) echo '<div class="row"><div class="col-lg-8 col-xl-6">'; ?>

    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(html_entity_decode(strip_tags($page_title), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr><?php
            foreach ($cost_grouping['columns'] as $column) { ?>
            <th><?php echo $column['heading']; ?></th><?php
            } ?>
        </tr>
        </thead>
        <tbody><?php

        // Registrar, Provider, and Month show their group's cells (such as the registrar and its totals) only on the
        // group's first row. Registrar and Provider sort (CostReport::groupedSort()): every row carries its group's
        // cells, hidden after the group's first row here (for when JavaScript is off) and by js/datatables.js after
        // each sort. A group's cells sort by their value, then the row's place as the table opens ("value|place"), so
        // its rows stay together and in order, and the other cells sort inside the group, by the group's place as the
        // table opens ("place|value"). data-group is the group's place, so a row with no group key is its own group.
        $grouped_sort = DomainMOD\CostReport::groupedSort($cost_grouping);
        $last_group = '';
        $group_value = '';
        $group_place = -1;
        $row_place = -1;
        foreach ($cost_rows as $row) {
            $row_place++;

            $first_of_group = true;
            if (isset($cost_grouping['subtotal'])) {
                $group_value = DomainMOD\CostReport::groupKey($cost_grouping, $row);
                $first_of_group = $group_value != $last_group || $group_value == '';
                $last_group = $group_value;
                if ($first_of_group) $group_place++;
            } ?>

            <tr<?php if ($grouped_sort) echo ' data-group="' . $group_place . '"'; ?>><?php
                foreach ($cost_grouping['columns'] as $column) {
                    if ($grouped_sort) {
                        $cell = $cost_cell($column, $row);
                        // A name sorts by the text it shows, not its stored HTML escaping
                        $cell_order = $cell['order'] ?? html_entity_decode(strip_tags($cell['text']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $cell_order = htmlspecialchars((string) $cell_order, ENT_QUOTES, 'UTF-8');
                        if (!empty($column['group_only'])) { ?>
                <td class="domainmod-group-cell" data-order="<?php echo $cell_order . '|' . sprintf('%06d', $row_place); ?>"><span class="domainmod-group-value<?php if (!$first_of_group) echo ' invisible'; ?>"><?php echo $cell['html']; ?></span></td><?php
                        } else { ?>
                <td data-order="<?php echo sprintf('%06d', $group_place) . '|' . $cell_order; ?>"><?php echo $cell['html']; ?></td><?php
                        }
                        continue;
                    }
                    if (!empty($column['group_only']) && !$first_of_group) {
                        // A number column's blank cell still has a (blank) sort value, as DataTables expects
                        $blank_order = in_array($column['value'], array('group_cost', 'group_share', 'group_count', 'group_per', 'year_cost'), true) ? ' data-order=""' : ''; ?>
                <td<?php echo $blank_order; ?>><?php echo $cost_grouping['subtotal']['blank']; ?></td><?php
                        continue;
                    }
                    $cell = $cost_cell($column, $row); ?>
                <td<?php if ($cell['order'] !== null) echo ' data-order="' . $cell['order'] . '"'; ?>><?php echo $cell['html']; ?></td><?php
                } ?>
            </tr><?php

        } ?>

        </tbody>
    </table>
    </div><?php

    if ($narrow_table) echo '</div></div>';

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
<?php require_once DIR_INC . '/layout/date-range-picker-footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/report-filter-auto-apply.js'); ?>"></script>
<?php require_once DIR_INC . '/layout/chart-footer.inc.php'; ?>
</body>
</html>
