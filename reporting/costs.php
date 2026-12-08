<?php
/**
 * /reporting/costs.php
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
$form = new DomainMOD\Form();
$currency = new DomainMOD\Currency();
$sanitize = new DomainMOD\Sanitize();
$chart = new DomainMOD\Chart();
$dashboard = new DomainMOD\Dashboard();
$reporting = new DomainMOD\Reporting();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';

// The Group By choice, from the address (an unknown one opens Category)
$cost_grouping = DomainMOD\CombinedCostReport::grouping($_GET['group'] ?? '');
require_once DIR_INC . '/settings/reporting-all-costs.inc.php';

$system->authCheck();
// Rates for every currency in use, or the report would leave out what uses a missing one
(new DomainMOD\Conversion())->ensureRates($_SESSION['s_user_id'] ?? 0, $_SESSION['s_default_currency'] ?? '');

// Hosting is shown once the database update has added the hosting tables
$hosting_available = DomainMOD\Hosting::isAvailable($deeb->cnxx);
$cost_report = new DomainMOD\CombinedCostReport(new DomainMOD\CostReport($deeb->cnxx, $_SESSION['s_user_id'] ?? 0),
    DomainMOD\CombinedCostReport::availableSections($hosting_available));
$cost_sections = $cost_report->sections();
$cost_key = $cost_grouping['key'];
$is_month = $cost_key === 'month';

$export_data = DomainMOD\CostReport::exportRequested($_GET);

/*
 * Month's range always has an end, as Hosting Costs' does: the range asked for when it's a valid one of at most 36
 * months, otherwise the 12 months starting with the current month. The other groupings take no dates.
 */
$new_start_date = '';
$new_end_date = '';
$daterange = '';
$range_is_default = true;
if ($is_month) {

    $today = $hosting_available ? DomainMOD\Hosting::hostingDate($deeb->cnxx) : $time->userToday();
    $month_requested = is_string($_GET['daterange'] ?? null) ? $sanitize->text($_GET['daterange']) : '';
    list($new_start_date, $new_end_date, $month_problem) = DomainMOD\HostingReport::resolveMonthRange($month_requested, $today);
    $daterange = $new_start_date . ' - ' . $new_end_date;
    $range_is_default = array($new_start_date, $new_end_date) === DomainMOD\HostingReport::defaultMonthRange($today);

    if ($month_problem === 'too_long' && !$export_data) {
        // TRANSLATORS: %s is the most months the date range can cover. The next sentence says what the report shows instead.
        $_SESSION['s_message_danger'] .= sprintf(ngettext('The date range can be at most %s month.', 'The date range can be at most %s months.',
            DomainMOD\HostingReport::MAX_RANGE_MONTHS), DomainMOD\HostingReport::MAX_RANGE_MONTHS) . ' '
            // TRANSLATORS: %s is the number of months the report shows when the date range asked for is too long
            . sprintf(ngettext('The report shows the %s month starting this month instead.', 'The report shows the %s months starting this month instead.',
            DomainMOD\HostingReport::DEFAULT_RANGE_MONTHS), DomainMOD\HostingReport::DEFAULT_RANGE_MONTHS) . '<BR>';
    }

}

// The totals and the rows are read in one read-only snapshot, so a fee changed between them can't make the table, the
// chart, the cards, and each group's share disagree
list($cost_totals, $cost_rows, $cost_years) = DomainMOD\ListQuery::readInSnapshot($deeb->cnxx,
    function () use ($cost_report, $cost_key, $is_month, $new_start_date, $new_end_date) {
        $totals = $cost_report->totals($cost_key, $new_start_date, $new_end_date);
        if ($totals['count'] <= 0) return array($totals, array(), array());
        if ($is_month) {
            $month_figures = $cost_report->monthRows($new_start_date, $new_end_date);
            return array($totals, $month_figures['rows'], $month_figures['years']);
        }
        return array($totals, $cost_report->rows($cost_key), array());
    });
$total_rows = count($cost_rows);

// What each group's share is out of (Category, IP Address, and Owner), or null when there are none to show (see
// DomainMOD\CombinedCostReport::shareWhole()), worked out once for the table, the export, and the chart
$cost_share_whole = $is_month ? null : DomainMOD\CombinedCostReport::shareWhole($cost_rows);

$money = function ($amount) use ($currency) {
    return $currency->format($amount, $_SESSION['s_default_currency_symbol'],
        $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);
};

// Each section's name, columns, and export line, as the sections' own reports name them, and its card's icon. Hosting's
// cost is a yearly figure except in Month, so the export, which has no intro to say so, calls it Yearly Hosting Cost.
$section_text = array(
    'domains' => array('name' => _('Domains'), 'cost' => _('Domain Cost'), 'count' => _('Domains'),
        'number' => _('Number of Domains'), 'icon' => 'bi-globe2'),
    'hosting' => array('name' => _('Hosting Services'), 'cost' => _('Hosting Cost'), 'count' => _('Services'),
        'csv' => _('Hosting Services'), 'yearly' => _('Yearly Hosting Cost'), 'number' => _('Number of Hosting Services'),
        'icon' => 'bi-hdd-rack'),
    'ssl' => array('name' => _('SSL Certificates'), 'cost' => _('SSL Cost'), 'count' => _('SSL Certs'),
        'number' => _('Number of SSL Certificates'), 'icon' => 'bi-lock'));
$export_cost_label = function ($section) use ($section_text, $is_month) {
    return !$is_month && isset($section_text[$section]['yearly']) ? $section_text[$section]['yearly'] : $section_text[$section]['cost'];
};

/*
 * The table's columns: the heading (and the export's, when it differs), and a 'cell' that returns a row's text (for the
 * export), its HTML (for the table, with stored names echoed as they're saved, already escaped), and its data-order
 * (the raw number, for a cost or a count), or null. A 'year' column shows only on its year's first row in the table.
 * 'total' is the column's figure in the totals row.
 */
$text_cell = function ($text) {
    return array('text' => $text, 'html' => $text, 'order' => null);
};
$money_cell = function ($amount) use ($money) {
    $text = $money($amount);
    return array('text' => $text, 'html' => $text, 'order' => round((float) $amount, 2));
};

$columns = array();
if ($is_month) {
    $columns[] = array('heading' => _('Year'), 'year' => true, 'total' => _('Total'), 'cell' => function ($row) use ($text_cell) {
        return $text_cell($row->year);
    });
    $columns[] = array('heading' => _('Month'), 'total' => '', 'cell' => function ($row) use ($text_cell, $reporting) {
        return $text_cell($reporting->monthName($row->month));
    });
}
foreach ($cost_grouping['fields'] as $index => $field) {
    $columns[] = array('heading' => $field['heading'], 'csv' => $field['csv'] ?? $field['heading'],
        'total' => $index === 0 ? _('Total') : '', 'cell' => function ($row) use ($field, $text_cell) {
            return $text_cell($row->{$field['field']});
        });
}
foreach ($cost_sections as $section) {
    $columns[] = array('heading' => $section_text[$section]['cost'],
        'csv' => $export_cost_label($section),
        'total' => $money($cost_totals['sections'][$section]['cost']),
        'cell' => function ($row) use ($section, $money_cell) {
            return $money_cell($row->costs[$section]);
        });
    // One hosting service can renew in several months, so Month has no counts
    if ($is_month) continue;
    $columns[] = array('heading' => $section_text[$section]['count'], 'csv' => $section_text[$section]['csv'] ?? $section_text[$section]['count'],
        'total' => number_format($cost_totals['sections'][$section]['count']),
        'cell' => function ($row) use ($section, $cost_grouping, $cost_report) {
            $count = $row->counts[$section];
            $url = $cost_report->listUrl($cost_grouping, $section, $row);
            return array('text' => $count, 'order' => $count,
                'html' => $url === '' ? $count : '<a href="' . htmlspecialchars(WEB_ROOT . $url, ENT_QUOTES, 'UTF-8') . '">' . $count . '</a>');
        });
}
$columns[] = array('heading' => _('Total'), 'total' => $money($cost_totals['total']), 'cell' => function ($row) use ($money_cell) {
    return $money_cell($row->total);
});
// Each group's share of the report, after its total, with 100% in the totals row ("-" throughout when there's no share)
if (!$is_month) {
    $columns[] = array('heading' => _('% of Total'), 'total' => $layout->shareCell($cost_share_whole, $cost_share_whole)['html'],
        'cell' => function ($row) use ($cost_share_whole, $layout) {
            return $layout->shareCell($row->total, $cost_share_whole);
        });
}
if ($is_month) {
    $columns[] = array('heading' => _('By Year'), 'year' => true, 'total' => '', 'cell' => function ($row) use ($money_cell, $cost_years) {
        return $money_cell($cost_years[$row->year]['total']);
    });
}

if ($total_rows > 0 && $export_data) {

    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export_file = $export->openFile($cost_grouping['export'],
        $is_month ? $new_start_date . '--' . $new_end_date : strtotime($time->stamp()));

    $export->writeRow($export_file, array($page_title));

    $export->writeBlankRow($export_file);

    $export->writeRow($export_file, array(_('Date Range') . ':', $is_month ? $daterange : _('All dates')));

    foreach ($cost_sections as $section) {

        $export->writeRow($export_file, array($section_text[$section]['number'] . ':', $cost_totals['sections'][$section]['count']));

        $export->writeRow($export_file, array(
            $export_cost_label($section) . ':',
            $money($cost_totals['sections'][$section]['cost']),
            $_SESSION['s_default_currency']
        ));

    }

    $export->writeRow($export_file, array(
        _('Total Cost') . ':',
        $money($cost_totals['total']),
        $_SESSION['s_default_currency']
    ));

    $export->writeBlankRow($export_file);

    $export->writeRow($export_file, array_map(function ($column) {
        return $column['csv'] ?? $column['heading'];
    }, $columns));

    // Every row has every cell in the export, its year's ones included
    foreach ($cost_rows as $row) {

        $export->writeRow($export_file, array_map(function ($column) use ($row) {
            return $column['cell']($row)['text'];
        }, $columns));

    }
    $export->closeFile($export_file);

}

// The type switch at the top: the selected button reopens the page with the address's own values, and the other types
// get the grouping (DomainMOD\ReportTypes::url() opens Category for one they don't have), plus Month's range, the one
// the address gave or the default the report fell back to, so switching type keeps the same months (Greg's choice,
// 2026-11-26)
$page_query = array('group' => $cost_key);
if (is_string($_GET['daterange'] ?? null) && $_GET['daterange'] !== '') $page_query['daterange'] = $_GET['daterange'];
$switch_query = array('group' => $cost_key);
if ($is_month) $switch_query['daterange'] = $daterange;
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
<?php echo $layout->reportTypeSwitch('costs', 'all', $page_query, $hosting_available, $switch_query); ?>
<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
$report_group = array('group' => $cost_key);
$report_range = $is_month ? array('daterange' => $daterange) : array();
$report_group_url = '/reporting/' . $report_filename . '?' . http_build_query($report_group);
if ($is_month) $layout->addPageAction(_('View Full Report'), $report_filename . '?' . http_build_query($report_group), 'bi-arrow-counterclockwise');
if ($total_rows > 0) {
    $layout->addPageAction(_('Export Report'), $report_filename . '?' . http_build_query($report_group + array('export_data' => 1) + $report_range), 'bi-download');
} ?>

<?php // The Group By menu and its button, with the date filter for Month, and a way back to its default range ?>
<form method="get" action="<?php echo $report_filename; ?>" class="domainmod-form">
    <div class="domainmod-date-filter d-flex flex-wrap align-items-center gap-2 mb-3">
        <label for="group" class="form-label fw-bold mb-0"><?php echo _('Group By'); ?></label>
        <select name="group" id="group" class="form-select w-auto"><?php
            foreach (DomainMOD\CombinedCostReport::groupings() as $cost_option) {
                echo $form->showDropdownOption($cost_option['key'], $cost_option['label'], $cost_key);
            } ?>
        </select><?php
        if ($is_month) { ?>
        <label for="daterange" class="form-label fw-bold mb-0"><?php echo _('Filter by Date Range'); ?></label>
        <input type="text" name="daterange" id="daterange" class="form-control w-auto" size="23" dir="ltr" value="<?php echo $daterange; ?>" /><?php
        }
        echo $form->showSubmitButton(_('Filter Report'), '', '');
        if (!$range_is_default) echo $layout->linkButton($report_filename . '?' . http_build_query($report_group), _('Clear')); ?>
    </div>
</form>
<?php
/*
 * The dates Month covers, under the filter, then what the figures are, and the summary: one card per section with its
 * count as its number and its cost as its detail line, linking to the section's own report, and one with the total. A
 * report with nothing in it gets an empty state instead.
 */
if ($is_month) {
    echo $layout->factList(array(array('label' => _('Date Range'), 'value' => $daterange, 'ltr' => true)));
}

$intro = array();
if ($is_month) {
    $intro[] = _('Domains and SSL certificates are counted in the month they expire.');
    if ($hosting_available) {
        $intro[] = _('Hosting shows projected renewals: every renewal of each hosting service in the date range, one billing term\'s cost at a time, in the month it falls in.');
    }
    // TRANSLATORS: %s is the most months the report's range can cover. The next sentence says which months it shows by default.
    $intro[] = sprintf(ngettext('The range is at most %s month.', 'The range is at most %s months.', DomainMOD\HostingReport::MAX_RANGE_MONTHS),
        DomainMOD\HostingReport::MAX_RANGE_MONTHS);
    // TRANSLATORS: %s is the number of months the report shows when no date range is chosen
    $intro[] = sprintf(ngettext('The report shows the %s month starting this month by default.', 'The report shows the %s months starting this month by default.',
        DomainMOD\HostingReport::DEFAULT_RANGE_MONTHS), DomainMOD\HostingReport::DEFAULT_RANGE_MONTHS);
} else {
    $intro[] = _('Each domain and SSL certificate counts its yearly renewal cost.');
    if ($hosting_available) {
        $intro[] = _('Hosting costs are yearly figures, each hosting service\'s cost per billing term scaled to 12 months. Cancelled hosting services are left out.');
    }
}
$intro[] = _('Counts and costs include only items with a fee and a conversion rate.');
// The counts open the Domains, Hosting Services, and SSL Certificates lists, which also show what has no fee or rate
if (!$is_month) $intro[] = _('The counts open lists that also show items without a fee or rate.');
echo '<p class="domainmod-intro">' . implode(' ', $intro) . '</p>';

if ($total_rows > 0) {

    // The amount and its currency code stay in order on right-to-left pages (isolated with Unicode marks, since the
    // card's detail line is plain text). displayPanel() prints the link as given, so its & is escaped here.
    $card_cost = function ($amount) use ($money) {
        return "\u{2066}" . $money($amount) . ' ' . $_SESSION['s_default_currency'] . "\u{2069}";
    };
    $card_query = '?' . http_build_query($report_group + $report_range, '', '&amp;');

    echo '<div class="row gy-4 mb-4">';
    foreach ($cost_sections as $section) {
        $section_cost = $card_cost($cost_totals['sections'][$section]['cost']);
        // TRANSLATORS: A Hosting Costs total. %s is an amount and its currency code, such as "$120.00 USD".
        if ($section === 'hosting' && !$is_month) $section_cost = sprintf(_('%s a year'), $section_cost);
        echo $dashboard->displayPanel($section_text[$section]['name'], $cost_totals['sections'][$section]['count'], 'danger',
            $section_text[$section]['icon'], DomainMOD\CombinedCostReport::SECTIONS[$section]['report'] . $card_query,
            $report_name, $section_cost);
    }
    // The total shows only its cost, since domains, hosting services, and SSL certificates added together aren't a
    // useful count (the count still decides whether the card has its View link). It has no icon, so the cost fits on
    // one line on phones.
    echo $dashboard->displayPanel(_('Total'), $cost_totals['count'], 'danger', '',
        '/reporting/' . $report_filename . $card_query . '#' . $slug, $report_name, $_SESSION['s_default_currency'],
        "\u{2066}" . $money($cost_totals['total']) . "\u{2069}");
    echo '</div>';

} elseif ($is_month) {

    // The link back to the default range is left out when clearing the range would change nothing
    echo $layout->emptyState('bi-calendar-x', _('No costs in this date range'),
        $hosting_available
            ? _('Nothing with a fee and a conversion rate expires or has a projected renewal between these dates.')
            : _('No live domains or SSL certificates with a fee and a conversion rate expire between these dates.'),
        '', '', $range_is_default ? '' : $report_group_url, $range_is_default ? '' : _('Clear the date range'));

} else {

    echo $layout->emptyState('bi-cash-coin', _('No costs to report yet'),
        $hosting_available
            ? _('Live domains, hosting services that aren\'t cancelled, and live SSL certificates are counted here once they have a fee and a conversion rate.')
            : _('Live domains and SSL certificates are counted here once they have a fee and a conversion rate.'));

}

// Each section's items left out for having no fee or rate (see DomainMOD\FeeNotes::reportLines()), under the cards, or
// under the empty state when every matching item was left out
$cost_left_out_notes = new DomainMOD\FeeNotes(($_SESSION['s_read_only'] ?? '') == '1');
$cost_left_out_lines = '';
foreach ($cost_sections as $section) {
    $section_left_out = $cost_totals['sections'][$section]['left_out'];
    $cost_left_out_lines .= $cost_left_out_notes->reportLines($section, $section_left_out['no_fee'], $section_left_out['no_rate'],
        $section_left_out['no_currency']);
}
if ($cost_left_out_lines !== '') echo '<p class="mt-4">' . $cost_left_out_lines . '</p>';

if ($total_rows > 0) {

    // Each group's costs (Month: each month's), stacked by section in the sections' colours
    $series = array();
    if ($is_month) {
        foreach ($cost_sections as $section) {
            $series[] = array('name' => $section_text[$section]['name'], 'colour' => $section,
                'values' => array_map(function ($row) use ($section) {
                    return $row->costs[$section];
                }, $cost_rows));
        }
        // Each section's share of its month in the tooltip
        echo $chart->stackedMonthBars($slug . '-chart', $report_name, array_map(function ($row) use ($reporting) {
            return $reporting->monthName($row->month) . ' ' . $row->year;
        }, $cost_rows), $series, false, '', true, true);
    } else {
        $chart_data = $cost_report->chartData($cost_rows, $cost_share_whole);
        foreach ($cost_sections as $section) {
            $series[] = array('name' => $section_text[$section]['name'], 'colour' => $section, 'values' => $chart_data['series'][$section]);
        }
        // Each section's share of its group in the tooltip, and the group's share of the report on its own line
        echo $chart->stackedBars($slug . '-chart', $report_name, $chart_data['labels'], $series,
            $chart_data['left_out'] ? $chart->noCostNote() : '', true,
            array('allowed' => $chart_data['allowed'], 'report' => $chart_data['shares']));
    }
    ?>

    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(html_entity_decode(strip_tags($page_title), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr><?php
            foreach ($columns as $column) { ?>
            <th><?php echo $column['heading']; ?></th><?php
            } ?>
        </tr>
        </thead>
        <tbody><?php

        // Month's year and its total show only on the year's first row
        $last_year = '';
        foreach ($cost_rows as $row) {

            $first_of_year = !$is_month || $row->year !== $last_year;
            if ($is_month) $last_year = $row->year; ?>

            <tr><?php
                foreach ($columns as $column) {
                    if (!empty($column['year']) && !$first_of_year) {
                        // A number column's blank cell still has a (blank) sort value, as DataTables expects
                        $blank_order = $column['cell']($row)['order'] !== null ? ' data-order=""' : ''; ?>
                <td<?php echo $blank_order; ?>>&nbsp;</td><?php
                        continue;
                    }
                    $cell = $column['cell']($row); ?>
                <td<?php if ($cell['order'] !== null) echo ' data-order="' . $cell['order'] . '"'; ?>><?php echo $cell['html']; ?></td><?php
                } ?>
            </tr><?php

        } ?>

        </tbody>
        <tfoot>
        <tr><?php
            foreach ($columns as $index => $column) {
                // The first one names the row
                $tag = $index === 0 ? 'th' : 'td'; ?>
            <<?php echo $tag; ?><?php if ($index === 0) echo ' scope="row"'; ?>><?php echo $column['total']; ?></<?php echo $tag; ?>><?php
            } ?>
        </tr>
        </tfoot>
    </table>
    </div><?php

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
<?php require_once DIR_INC . '/layout/date-range-picker-footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/report-filter-auto-apply.js'); ?>"></script>
<?php require_once DIR_INC . '/layout/chart-footer.inc.php'; ?>
</body>
</html>
