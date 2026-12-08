<?php
/**
 * /reporting/domains/profit-loss.php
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
$form = new DomainMOD\Form();
$currency = new DomainMOD\Currency();
$chart = new DomainMOD\Chart();
$dashboard = new DomainMOD\Dashboard();
$reporting = new DomainMOD\Reporting();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';

// The report's state from the address: the view, status, segment, date range, estimates, and flag, each checked against
// its fixed list or format (see DomainMOD\ProfitLossReport::request())
$pl_request = DomainMOD\ProfitLossReport::request($_GET);
require_once DIR_INC . '/settings/reporting-domain-profit-loss.inc.php';

$system->authCheck();

$pdo = $deeb->cnxx;
$user_id = (int) ($_SESSION['s_user_id'] ?? 0);
$pl_view = $pl_request['view'];
$is_domain = $pl_view === 'domain';
$is_over_time = DomainMOD\ProfitLossReport::isOverTime($pl_view);
$is_grouped = DomainMOD\ProfitLossReport::isGrouped($pl_view);
$estimates = $pl_request['estimates'];
$flag = $pl_request['flag'];

// Profit and Loss comes with the 5.01.0 database update (see DomainMOD\DomainLedger::isAvailable())
$pl_available = DomainMOD\DomainLedger::isAvailable($pdo);
$offers_available = $pl_available && DomainMOD\DomainOffers::isAvailable($pdo);

// The export asked for, if any (export_data exactly 1, entries, or offers), never with a date range that isn't one
$export_type = $pl_available && !$pl_request['range_error'] ? DomainMOD\ProfitLossReport::exportRequested($_GET, $pl_view) : '';
if ($export_type === 'offers' && !$offers_available) $export_type = '';

if ($pl_request['range_error']) {
    $_SESSION['s_message_danger'] .= _('The date range needs two real dates, written YYYY-MM-DD - YYYY-MM-DD, with the first on or before the second, so the report shows every date.') . '<BR>';
}

// The segments, for the Segment menu and the export's header
$segments = array();
if ($pl_available) {
    foreach ($pdo->query("SELECT id, `name` FROM segments ORDER BY `name`, id")->fetchAll(PDO::FETCH_ASSOC) as $segment_row) {
        $segments[(int) $segment_row['id']] = $segment_row['name'];
    }
}

$pl_viewer = null;
$pl_report = null;
$pl_has_entries = false;
$pl_result = null;
$view_labels = DomainMOD\ProfitLossReport::viewLabels();
$status_labels = DomainMOD\ProfitLossReport::statusLabels();
$page_sizes = DomainMOD\ListQuery::pageSizes($_SESSION['s_number_of_domains'] ?? 50);

/*
 * Each note's text (plain), from its counts, or '' when there's nothing to note. Row-based notes give both counts ("3
 * entries At Fee on 2 domains"). $zero keeps a note with nothing in it, for the banner of a flag that picks nothing.
 */
$note_text = function ($note_flag, array $note, $zero = false) {
    $domains = (int) $note['domains'];
    $rows = (int) $note['rows'];
    $domains_text = sprintf(ngettext('%s domain', '%s domains', $domains), number_format($domains));
    if (!$zero && $domains === 0) return '';
    switch ($note_flag) {
        case 'at-fee':
            // TRANSLATORS: %1$s is a number of ledger entries and %2$s a number of domains, such as "2 domains"
            return sprintf(ngettext('%1$s entry At Fee on %2$s', '%1$s entries At Fee on %2$s', $rows), number_format($rows), $domains_text);
        case 'estimated':
            $years = (int) $note['years'];
            // TRANSLATORS: %1$s is a number of domains and %2$s a number of years, such as "4 years"
            return sprintf(ngettext('%1$s domain with estimated renewal years (%2$s)', '%1$s domains with estimated renewal years (%2$s)', $domains),
                number_format($domains), sprintf(ngettext('%s year', '%s years', $years), number_format($years)));
        case 'not-estimated':
            return sprintf(ngettext("%s domain that can't be estimated", "%s domains that can't be estimated", $domains), number_format($domains));
        case 'stored-rate':
            if ($note['oldest'] === '') {
                // TRANSLATORS: %1$s is a number of ledger entries and %2$s a number of domains, such as "2 domains"
                return sprintf(ngettext('%1$s entry converted at a stored rate on %2$s', '%1$s entries converted at a stored rate on %2$s', $rows),
                    number_format($rows), $domains_text);
            }
            // TRANSLATORS: %1$s is a number of ledger entries, %2$s a number of domains, such as "2 domains", and %3$s a date
            return sprintf(ngettext('%1$s entry converted at a stored rate on %2$s, with the oldest rate from %3$s',
                '%1$s entries converted at a stored rate on %2$s, with the oldest rate from %3$s', $rows), number_format($rows),
                $domains_text, $note['oldest']);
        case 'no-rate':
            // TRANSLATORS: %1$s is a number of ledger entries and %2$s a number of domains, such as "2 domains"
            return sprintf(ngettext('%1$s entry with no conversion rate on %2$s', '%1$s entries with no conversion rate on %2$s', $rows),
                number_format($rows), $domains_text);
        case 'no-purchase':
            return sprintf(ngettext('%s domain with no purchase recorded', '%s domains with no purchase recorded', $domains), number_format($domains));
        case 'no-sale':
            return sprintf(ngettext('%s Sold domain without a recorded sale', '%s Sold domains without a recorded sale', $domains), number_format($domains));
        case 'sale-not-sold':
            return sprintf(ngettext("%s domain not marked Sold that has a recorded sale", "%s domains not marked Sold that have a recorded sale", $domains),
                number_format($domains));
        case 'unknown-date':
            return sprintf(ngettext('%s closed domain with an unknown closing date', '%s closed domains with an unknown closing date', $domains),
                number_format($domains));
    }
    return '';
};

/*
 * The export: the view (in the cost reports' layout: the title, the filters, the totals, then the headings and rows,
 * with amounts as plain numbers and the currency's code in its own column), Export Entries (the raw ledger rows of the
 * listed domains, or over time the entries dated in the range, narrowed by the flag), or Export Offers (every offer of
 * the listed domains, whatever its date). Each reads its rows in byte-bounded batches and covers the whole filtered
 * result, inside the same read-only snapshot as the figures.
 */
// An export streams as the Domains list export does (see DomainMOD\Export::begin()), so one cut off by an error or the
// time limit ends with the "incomplete" row rather than looking complete
$pl_streamed = null;
$write_export = function ($report, array $result, array $viewer, DomainMOD\Export $export) use ($export_type, $pl_request, $is_domain, $is_over_time,
    $is_grouped, $estimates, $flag, $view_labels, $status_labels, $segments, $time, $note_text, $pl_view) {

    // Domain, marketplace, and group names and the notes are stored HTML-escaped, so they're decoded (see
    // Export::decodesStoredText()), and the page's own labels are marked as decoded already
    $export->decodesStoredText();
    $labels = array('1' => 'profit_and_loss', 'entries' => 'profit_and_loss_entries', 'offers' => 'profit_and_loss_offers');
    $file = $export->openStream($labels[$export_type], strtotime($time->stamp()));
    $text = function ($value) {
        return DomainMOD\Export::decoded($value);
    };

    // The listed domains' ids, for Export Entries and Export Offers
    $listed = function () use ($result, $is_grouped) {
        if ($is_grouped) return $result['ids'];
        $ids = array();
        foreach ($result['results'] as $packed) $ids[] = DomainMOD\ProfitLossReport::unpack($packed)[DomainMOD\ProfitLossReport::F_ID];
        return $ids;
    };

    $titles = array('1' => _('Profit and Loss'), 'entries' => _('Profit and Loss Entries'), 'offers' => _('Profit and Loss Offers'));
    $export->writeRow($file, array($text($titles[$export_type])));
    $export->writeBlankRow($file);
    $export->writeRow($file, array($text(_('Date Range') . ':'), $text($pl_request['daterange'] !== '' ? $pl_request['daterange'] : _('All dates'))));
    $export->writeRow($file, array($text(_('View') . ':'), $text($view_labels[$pl_view])));
    $export->writeRow($file, array($text(_('Status') . ':'), $text($status_labels[$pl_request['status']])));
    if ($pl_request['segid'] && isset($segments[$pl_request['segid']])) {
        $export->writeRow($file, array($text(_('Segment') . ':'), $segments[$pl_request['segid']]));
    }
    if ($flag !== '') $export->writeRow($file, array($text(_('Showing') . ':'), $text($note_text($flag, $result['notes'][$flag], true))));
    // and, unfiltered, the notes the page shows above the figures (such as entries left out for having no conversion
    // rate), so the file says what its totals leave out
    if ($flag === '') {
        // (only the notes the page offers for this view, as its banner does)
        $offered_notes = DomainMOD\ProfitLossReport::offeredFlags($pl_view, $estimates, $pl_request['start'] !== '');
        foreach (array_intersect_key($result['notes'], array_flip($offered_notes)) as $note_key => $note) {
            $note_line = $note_text($note_key, $note);
            if ($note_line !== '') $export->writeRow($file, array($text(_('Note') . ':'), $text($note_line)));
        }
    }
    if ($estimates) $export->writeRow($file, array($text(_('Estimated Renewals') . ':'), $text(_('Included'))));

    if ($export_type === 'entries') {
        $export->writeBlankRow($file);
        $export->writeRow($file, array_map($text, array(_('Domain'), _('Date'), _('Type'), _('Amount'), _('Currency Paid'),
            _('Booked Amount'), _('Booked Currency'), _('Years'), _('Method'), _('Marketplace'), _('Source'), _('Notes'))));
        $types = DomainMOD\DomainLedger::types();
        $methods = DomainMOD\DomainLedger::methods();
        $sources = DomainMOD\DomainLedger::sources();
        // Every 500 rows go on, each batch with its own time limit (writeRow() doesn't count rows, so the page does)
        $written = 0;
        $report->eachEntry($is_over_time ? null : $listed(), $pl_request, function (array $row) use ($export, $file, $text, $types, $methods, $sources, &$written) {
            $export->writeRow($file, array($row['domain'], $row['transaction_date'], $text($types[(int) $row['type']] ?? ''),
                DomainMOD\DomainLedger::amount($row['amount']), (string) $row['paid_currency'],
                DomainMOD\DomainLedger::amount($row['booked_amount']), (string) $row['booked_currency'],
                (int) $row['years'] > 0 ? (int) $row['years'] : '', $text($methods[(int) $row['method']] ?? ''),
                (int) $row['marketplace_id'] === 0 ? '' : (string) $row['marketplace'], $text($sources[(int) $row['source']] ?? ''),
                (string) $row['notes']));
            if (++$written % 500 === 0) $export->chunkWritten();
        });
        return array($export, $file);
    }

    if ($export_type === 'offers') {
        $export->writeBlankRow($file);
        $export->writeRow($file, array_map($text, array(_('Domain'), _('Date'), _('Kind'), _('Amount'), _('Currency'),
            _('Marketplace'), _('Outcome'), _('Outcome Date'), _('Notes'))));
        $kinds = DomainMOD\DomainOffers::kinds();
        $outcomes = DomainMOD\DomainOffers::outcomes();
        $written = 0;
        $report->eachOffer($listed(), function (array $row) use ($export, $file, $text, $kinds, $outcomes, &$written) {
            $is_offer = (int) $row['kind'] === DomainMOD\DomainOffers::KIND_OFFER;
            $export->writeRow($file, array($row['domain'], $row['offer_date'], $text($kinds[(int) $row['kind']] ?? ''),
                $is_offer ? DomainMOD\DomainLedger::amount($row['amount']) : '', $is_offer ? (string) $row['currency'] : '',
                (int) $row['marketplace_id'] === 0 ? $text(DomainMOD\DomainOffers::directLabel()) : (string) $row['marketplace'],
                $text($outcomes[(int) $row['outcome']] ?? ''),
                (int) $row['outcome'] === DomainMOD\DomainOffers::OUTCOME_OPEN ? '' : (string) $row['outcome_date'],
                (string) $row['notes']));
            if (++$written % 500 === 0) $export->chunkWritten();
        });
        return array($export, $file);
    }

    // The view: its totals, then its rows
    $code = $viewer['code'];
    if ($is_over_time) {
        $totals = $result['totals'];
        $export->writeRow($file, array($text(_('Money In') . ':'), $totals['in'], $code));
        $export->writeRow($file, array($text(_('Money Out') . ':'), $totals['out'], $code));
        $export->writeRow($file, array($text(_('Net') . ':'), $totals['net'], $code));
        if ($estimates) {
            $export->writeRow($file, array($text(_('Estimated Renewals') . ':'), $totals['estimate'], $code));
            $export->writeRow($file, array($text(_('Net Including Estimates') . ':'), $totals['net_estimate'], $code));
        }
        if ($result['sold'] !== null) $export->writeRow($file, array($text(_('Domains Sold') . ':'), $result['sold']));
        $export->writeBlankRow($file);
        $headings = array(_('Period'), _('Money In'), _('Money Out'), _('Net'));
        if ($estimates) array_push($headings, _('Estimated Renewals'), _('Net Including Estimates'), _('Estimated Years With No Rate'));
        array_push($headings, _('Entries'), _('Currency'));
        $export->writeRow($file, array_map($text, $headings));
        foreach ($result['periods'] as $period => $figures) {
            $row = array((string) $period, $figures['in'], $figures['out'], $figures['net']);
            if ($estimates) array_push($row, $figures['estimate'], $figures['net_estimate'], $figures['estimate_no_rate']);
            array_push($row, $figures['entries'], $code);
            $export->writeRow($file, $row);
        }
        return array($export, $file);
    }

    $totals = $result['totals'];
    $export->writeRow($file, array($text(_('Domains') . ':'), $result['count']));
    $export->writeRow($file, array($text(_('Income') . ':'), $totals['income'], $code));
    $export->writeRow($file, array($text(_('Costs') . ':'), $totals['costs'], $code));
    $export->writeRow($file, array($text(_('Profit or Loss') . ':'), $totals['profit'], $code));
    $export->writeRow($file, array($text(_('Domains Sold') . ':'), $result['sold']));
    $export->writeRow($file, array($text(_('Average ROI (%)') . ':'), $result['roi'], $result['roi_count']));
    $export->writeRow($file, array($text(_('Cost of Held Domains') . ':'), $totals['held_costs'], $code));
    if ($estimates) {
        $export->writeRow($file, array($text(_('Estimated Renewals') . ':'), $totals['estimate'], $code));
        $export->writeRow($file, array($text(_('Profit or Loss Including Estimates') . ':'), $totals['profit_estimate'], $code));
    }
    $export->writeBlankRow($file);

    if ($is_domain) {
        $export->writeRow($file, array_map($text, $report->exportColumns($estimates)));
        foreach ($result['results'] as $index => $packed) {
            $export->writeRow($file, $report->exportCells(DomainMOD\ProfitLossReport::unpack($packed), $result['names'][$index], $estimates));
        }
        return array($export, $file);
    }

    $group_label = DomainMOD\ProfitLossReport::groupLabels()[$pl_view];
    $headings = array(_('Group Type'), _('Group'), _('Domains'), _('Income'), _('Costs'), _('Profit or Loss'), _('Average ROI (%)'),
        _('Domains in Average ROI'), _('Domains Sold'), _('Cost of Held Domains'));
    if ($estimates) array_push($headings, _('Estimated Renewals'), _('Profit or Loss Including Estimates'), _('Estimated Years With No Rate'));
    $headings[] = _('Currency');
    $export->writeRow($file, array_map($text, $headings));
    foreach ($result['groups'] as $group) {
        $row = array($text($group['special'] ? _('Special Group') : $group_label),
            $group['special'] ? $text($group['text']) : $group['name'], $group['count'], $group['income'], $group['costs'],
            $group['profit'], $group['roi'], $group['roi_count'], $group['sold'], $group['held_costs']);
        if ($estimates) array_push($row, $group['estimate'], $group['profit_estimate'], $group['estimate_no_rate']);
        $row[] = $code;
        $export->writeRow($file, $row);
    }
    return array($export, $file);
};

if ($pl_available) {

    // The viewer's default currency, read from user_settings, once before the rates are looked up (which writes, so it
    // runs before the read-only snapshot) and again inside the snapshot, where that value labels and converts everything
    $pl_viewer_before = DomainMOD\ProfitLossReport::viewerCurrency($pdo, $user_id);
    (new DomainMOD\Conversion())->ensureRates($user_id, $pl_viewer_before['code']);

    $today = $time->userToday();
    $pl_sorted_request = $pl_request + array('sort' => array('domain', 'asc'));

    if ($export_type !== '') {
        $pl_streamed = new DomainMOD\Export();
        $pl_streamed->begin('profit-loss.php');
    }

    // The figures, the notes, and any export are read in one read-only snapshot, so they always agree
    try {
        list($pl_viewer, $pl_report, $pl_has_entries, $pl_result, $pl_export) = DomainMOD\ListQuery::readInSnapshot($pdo,
            function () use ($pdo, $user_id, $today, $offers_available, $is_over_time, $pl_request, $pl_sorted_request,
                $write_export, $pl_streamed) {
                $viewer = DomainMOD\ProfitLossReport::viewerCurrency($pdo, $user_id);
                $report = new DomainMOD\ProfitLossReport($pdo, $user_id, $viewer, $today, $offers_available);
                if (!$report->hasEntries()) return array($viewer, $report, false, null, null);
                $result = $is_over_time ? $report->overTimeReport($pl_request) : $report->domainReport($pl_sorted_request);
                $export = $pl_streamed !== null ? $write_export($report, $result, $viewer, $pl_streamed) : null;
                return array($viewer, $report, true, $result, $export);
            });
    } catch (\Throwable $e) {
        // Before the file starts, back to the page with a message, and once it has, the "incomplete" row (it never returns)
        if ($pl_streamed !== null) $pl_streamed->fail($e);
        throw $e;
    }

    if ($pl_export !== null) $pl_export[0]->closeFile($pl_export[1]);

}

// Amounts for the viewer (exact, see DomainMOD\Currency::formatDecimal()): as HTML for the tables, and as plain text
// (isolated, so it keeps its order on right-to-left pages) for the cards and the chart
$money = function ($amount) use ($pl_report, $currency) {
    return $pl_report->money($currency, $amount);
};
$money_text = function ($amount) use ($pl_report, $currency) {
    return $pl_report->moneyText($currency, $amount);
};
// An estimate's note of the renewal years left out for having no conversion rate, as By Domain shows it, as plain
// text (with a leading space, or '' when there are none) for a card's detail line, and as HTML for a cell
$no_rate_years_text = function ($years) {
    if ($years <= 0) return '';
    // TRANSLATORS: %s is a number of estimated renewal years left out of an estimate for having no conversion rate
    return ' ' . sprintf(ngettext('(%s year with no rate)', '(%s years with no rate)', $years), number_format($years));
};
$no_rate_years = function ($years) use ($no_rate_years_text) {
    if ($years <= 0) return '';
    return ' <span class="small text-body-secondary">' . htmlspecialchars(ltrim($no_rate_years_text($years)), ENT_QUOTES, 'UTF-8') . '</span>';
};
$esc = function ($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};
$page_url = function (array $changes = array()) use ($pl_request, $report_filename) {
    $query = DomainMOD\ProfitLossReport::query($pl_request, $changes);
    return $report_filename . ($query !== '' ? '?' . $query : '');
};
$has_rows = $pl_has_entries && ($is_over_time ? count($pl_result['periods']) > 0 : $pl_result['count'] > 0);
// By Month and By Year with no entries in the range, but domains closed as sold in it (without a recorded sale), show
// just the Domains Sold card, and can export it
$sold_only = !$has_rows && $flag === '' && $pl_has_entries && $is_over_time && (int) ($pl_result['sold'] ?? 0) > 0;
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
<?php
if (!$pl_available) {

    echo $layout->emptyState('bi-graph-up-arrow', $esc(_('Profit and Loss Isn\'t Available Yet')),
        $esc(DomainMOD\DomainLedger::unavailableMessage($pdo)));

} else {

    // The page's actions, drawn in the page header (see Layout::renderPageActions()): the exports, each covering the
    // whole filtered result. Export Offers is By Domain's and the grouped views' only.
    if ($has_rows || $sold_only) {
        $layout->addPageAction(_('Export Report'), $page_url(array('export_data' => '1')), 'bi-download');
    }
    if ($has_rows) {
        $layout->addPageAction(_('Export Entries'), $page_url(array('export_data' => 'entries')), 'bi-download');
        if (!$is_over_time && $offers_available) {
            $layout->addPageAction(_('Export Offers'), $page_url(array('export_data' => 'offers')), 'bi-download');
        }
    } ?>

<?php // The filters, one GET form, so a report can be bookmarked. Each choice applies as soon as it's changed (see js/report-filter-auto-apply.js). ?>
<form method="get" action="<?php echo $report_filename; ?>" class="domainmod-form">
    <div class="domainmod-date-filter d-flex flex-wrap align-items-center gap-2 mb-3">
        <label for="view" class="form-label fw-bold mb-0"><?php echo _('View'); ?></label>
        <select name="view" id="view" class="form-select w-auto"><?php
            foreach ($view_labels as $view_key => $view_label) {
                echo $form->showDropdownOption($view_key, $esc($view_label), $pl_view);
            } ?>
        </select>
        <label for="status" class="form-label fw-bold mb-0"><?php echo _('Status'); ?></label>
        <select name="status" id="status" class="form-select w-auto"><?php
            foreach ($status_labels as $status_key => $status_label) {
                echo $form->showDropdownOption($status_key, $esc($status_label), $pl_request['status']);
            } ?>
        </select><?php
        if ($segments) { ?>
        <label for="segid" class="form-label fw-bold mb-0"><?php echo _('Segment'); ?></label>
        <select name="segid" id="segid" class="form-select w-auto"><?php
            echo $form->showDropdownOption('', $esc(_('All Domains')), $pl_request['segid'] ? (string) $pl_request['segid'] : '');
            // The segments' names are stored HTML-escaped, as the other asset names are
            foreach ($segments as $segment_id => $segment_name) {
                echo $form->showDropdownOption((string) $segment_id, $segment_name, $pl_request['segid'] ? (string) $pl_request['segid'] : '');
            } ?>
        </select><?php
        } ?>
        <label for="daterange" class="form-label fw-bold mb-0"><?php echo _('Filter by Date Range'); ?></label>
        <input type="text" name="daterange" id="daterange" class="form-control w-auto" size="23" dir="ltr" value="<?php echo $esc($pl_request['daterange']); ?>" />
        <div class="form-check mb-0">
            <input class="form-check-input" type="checkbox" name="estimates" id="estimates" value="1"<?php if ($estimates) echo ' checked'; ?>>
            <label class="form-check-label" for="estimates"><?php echo _('Include Estimated Renewals'); ?></label>
        </div><?php
        echo $form->showSubmitButton(_('Filter Report'), '', '');
        // Clear keeps the view, as the cost reports keep their Group By, and turns every filter off, estimates included
        $is_default = $pl_request['status'] === 'all' && !$pl_request['segid'] && $pl_request['daterange'] === '' && !$estimates
            && $flag === '';
        $clear_url = $report_filename . ($pl_view === 'domain' ? '' : '?' . http_build_query(array('view' => $pl_view), '', '&'));
        if (!$is_default) echo $layout->linkButton($clear_url, _('Clear')); ?>
    </div>
</form>
<?php
    // What the figures are, under the filters
    $intro = array();
    if ($is_over_time) {
        $intro[] = _('Cash flow: the money in and out from the entries dated in each period. Without a date range, every entry is included.');
    } elseif ($is_grouped) {
        $intro[] = _('Each group adds up the By Domain figures of its domains, so its totals match By Domain\'s for the same filters.');
    } else {
        $intro[] = _('Each domain\'s lifetime figures, from every entry recorded for it, whatever its date. With a date range, the report lists the closed domains whose closing date is in it and the held domains with an entry in it.');
    }
    if ($pl_viewer !== null && $pl_viewer['code'] !== '') {
        // TRANSLATORS: %s is a currency code, such as "USD"
        $intro[] = sprintf(_('Amounts are in %s. An entry paid in another currency uses its booked amount when that\'s in %s, and your stored conversion rate otherwise.'),
            $esc($pl_viewer['code']), $esc($pl_viewer['code']));
    }
    if ($estimates) {
        $intro[] = _('Estimated renewals are the renewal years nobody recorded, each priced at the domain\'s renewal fee as it is today, and they\'re shown apart from what was recorded.');
    }
    // Renewals still to come stay in their own reports
    // TRANSLATORS: %1$s and %2$s are links to two reports, All Renewals and Renewal Calendar
    $intro[] = sprintf(_('For renewals still to come, see %1$s and the %2$s.'),
        '<a href="' . $esc(WEB_ROOT . '/reporting/upcoming-renewals.php') . '">' . $esc(_('All Renewals')) . '</a>',
        '<a href="' . $esc(WEB_ROOT . '/reporting/renewal-calendar.php') . '">' . $esc(_('Renewal Calendar')) . '</a>');
    if ($pl_request['daterange'] !== '') {
        echo $layout->factList(array(array('label' => _('Date Range'), 'value' => $pl_request['daterange'], 'ltr' => true)));
    }
    echo '<p class="domainmod-intro">' . implode(' ', $intro) . '</p>';

    if (!$pl_has_entries) {

        echo $layout->emptyState('bi-journal-plus', $esc(_('Nothing Recorded Yet')),
            $esc(_('Record what you paid for each domain and what you sold it for on its edit page, and the figures show here.')),
            '', '', 'https://domainmod.org/docs/userguide/reporting/#profit-and-loss', _('How to Start'));

    } else {

        $notes = $pl_result['notes'];

        // A flag narrows the view: the banner says what's shown, with a link that clears it
        if ($flag !== '') {
            // TRANSLATORS: %s is a whole phrase that names what's shown, such as "2 Sold domains without a recorded sale"
            echo '<div class="alert alert-info d-flex flex-wrap align-items-center gap-2" role="status">'
                . $esc(sprintf(_('Showing %s.'), $note_text($flag, $notes[$flag], true)))
                . ' <a class="alert-link" href="' . $esc($page_url(array('flag' => ''))) . '">' . $esc(_('Show Everything')) . '</a></div>';
        }

        $card_url = function () use ($page_url, $slug) {
            return htmlspecialchars('/reporting/domains/' . $page_url() . '#' . $slug, ENT_QUOTES, 'UTF-8');
        };

        if ($has_rows || $sold_only) {

            // The summary cards, each with the count behind it on its detail line, and money as the exact amount
            echo '<div class="row gy-4 mb-4">';
            if ($is_over_time) {
                $totals = $pl_result['totals'];
                $entries_text = sprintf(ngettext('%s entry', '%s entries', $totals['entries']), number_format($totals['entries']));
                if (!$sold_only) echo $dashboard->displayPanel(_('Money In'), $totals['entries'], 'success', '', $card_url(), $report_name, $entries_text, $money_text($totals['in']));
                if (!$sold_only) echo $dashboard->displayPanel(_('Money Out'), $totals['entries'], 'danger', '', $card_url(), $report_name, $entries_text, $money_text($totals['out']));
                if (!$sold_only) echo $dashboard->displayPanel(_('Net'), $totals['entries'], 'secondary', '', $card_url(), $report_name, $entries_text, $money_text($totals['net']));
                if ($pl_result['sold'] !== null) {
                    echo $dashboard->displayPanel(_('Domains Sold'), $pl_result['sold'], 'secondary', 'bi-tag', $card_url(), $report_name,
                        $pl_request['daterange'] !== '' ? _('Closed in this date range') : _('With a known closing date'));
                }
                if ($estimates && !$sold_only && ($flag === '' || $flag === 'estimated')) {
                    echo $dashboard->displayPanel(_('Estimated Renewals'), $totals['estimate_years'], 'warning', '', $card_url(), $report_name,
                        sprintf(ngettext('%s estimated year', '%s estimated years', $totals['estimate_years']), number_format($totals['estimate_years']))
                            . $no_rate_years_text($totals['estimate_no_rate']),
                        $money_text($totals['estimate']));
                }
            } else {
                $totals = $pl_result['totals'];
                $count = $pl_result['count'];
                $domains_text = sprintf(ngettext('%s domain', '%s domains', $count), number_format($count));
                echo $dashboard->displayPanel(_('Income'), $count, 'success', '', $card_url(), $report_name, $domains_text, $money_text($totals['income']));
                echo $dashboard->displayPanel(_('Costs'), $count, 'danger', '', $card_url(), $report_name, $domains_text, $money_text($totals['costs']));
                echo $dashboard->displayPanel(_('Profit or Loss'), $count, 'secondary', '', $card_url(), $report_name, $domains_text, $money_text($totals['profit']));
                // (out of the listed domains, which the cards beside it count)
                echo $dashboard->displayPanel(_('Domains Sold'), $pl_result['sold'], 'secondary', 'bi-tag', $card_url(), $report_name,
                    sprintf(ngettext('Of %s domain', 'Of %s domains', $count), number_format($count)));
                // TRANSLATORS: A percentage with two decimals. %s is the number, such as "23.45".
                echo $dashboard->displayPanel(_('Average ROI'), $pl_result['roi_count'], 'secondary', '', $card_url(), $report_name,
                    sprintf(ngettext('From %s closed domain', 'From %s closed domains', $pl_result['roi_count']), number_format($pl_result['roi_count'])),
                    $pl_result['roi'] === '' ? '-' : sprintf(_('%s%%'), $pl_result['roi']));
                echo $dashboard->displayPanel(_('Cost of Held Domains'), $pl_result['held'], 'secondary', '', $card_url(), $report_name,
                    sprintf(ngettext('%s held domain', '%s held domains', $pl_result['held']), number_format($pl_result['held'])),
                    $money_text($totals['held_costs']));
                if ($estimates) {
                    echo $dashboard->displayPanel(_('Estimated Renewals'), $pl_result['estimate_domains'], 'warning', '', $card_url(), $report_name,
                        // TRANSLATORS: %1$s is a number of estimated renewal years and %2$s a number of domains, such as "3 domains"
                        sprintf(ngettext('%1$s year on %2$s', '%1$s years on %2$s', $pl_result['estimate_years']), number_format($pl_result['estimate_years']),
                            sprintf(ngettext('%s domain', '%s domains', $pl_result['estimate_domains']), number_format($pl_result['estimate_domains'])))
                            . $no_rate_years_text($pl_result['estimate_no_rate']),
                        $money_text($totals['estimate']));
                }
            }
            echo '</div>';

        } elseif ($flag === '') {

            // Nothing in the filters (the flag's banner already says what it found)
            echo $layout->emptyState('bi-calendar-x', $esc(_('Nothing to Show')),
                $esc(_('Nothing recorded matches these filters.')), '', '', $clear_url, _('Clear'));

        }

        if ($has_rows && $is_over_time) {

            // Money in and out per period as bars (money out below zero), with the net as a line, and with estimates on,
            // the estimate as its own bars. By Month spans every month from the first with data to the last, up to 120.
            $span = DomainMOD\ProfitLossReport::chartPeriods($pl_result['periods'], $pl_view);
            if ($span === null) {
                // TRANSLATORS: %s is the most months the chart can show, a number of months (120)
                echo '<p class="small text-body-secondary mt-4">' . $esc(sprintf(ngettext('The chart covers at most %s month. Choose By Year or a shorter date range to see it.',
                    'The chart covers at most %s months. Choose By Year or a shorter date range to see it.', DomainMOD\ProfitLossReport::MAX_CHART_MONTHS),
                    DomainMOD\ProfitLossReport::MAX_CHART_MONTHS)) . '</p>';
            } else {
                $series_in = $series_out = $series_estimate = $series_net = array('values' => array(), 'texts' => array());
                $chart_labels = array();
                foreach ($span as $period) {
                    $figures = $pl_result['periods'][$period] ?? array('in' => '0.00', 'out' => '0.00', 'net' => '0.00', 'estimate' => '0.00');
                    $chart_labels[] = $pl_view === 'year' ? $period : $reporting->monthName(substr($period, 5, 2)) . ' ' . substr($period, 0, 4);
                    $series_in['values'][] = $figures['in'];
                    $series_in['texts'][] = $money_text($figures['in']);
                    $series_out['values'][] = DomainMOD\DomainLedger::subtract('0', $figures['out']);
                    $series_out['texts'][] = $money_text($figures['out']);
                    $series_estimate['values'][] = DomainMOD\DomainLedger::subtract('0', $figures['estimate']);
                    $series_estimate['texts'][] = $money_text($figures['estimate']);
                    $series_net['values'][] = $figures['net'];
                    $series_net['texts'][] = $money_text($figures['net']);
                }
                $chart_series = array(array('name' => _('Money In'), 'colour' => '3') + $series_in,
                    array('name' => _('Money Out'), 'colour' => '2') + $series_out);
                if ($estimates && ($flag === '' || $flag === 'estimated')) {
                    $chart_series[] = array('name' => _('Estimated Renewals'), 'colour' => '4') + $series_estimate;
                }
                echo $chart->signedBars($slug . '-chart', $report_name . ' - ' . $view_labels[$pl_view], $chart_labels, $chart_series,
                    array('name' => _('Net'), 'colour' => '1') + $series_net, '',
                    array('currency' => array('symbol' => $pl_viewer['symbol'], 'order' => $pl_viewer['order'], 'space' => $pl_viewer['space'])));
            }

        } elseif ($has_rows && $is_grouped) {

            // Each group's profit or loss, the 20 largest either way, and the rest as one bar
            $group_chart = DomainMOD\ProfitLossReport::groupChart($pl_result['groups'], $pl_view);
            echo $chart->signedBars($slug . '-chart', $report_name . ' - ' . $view_labels[$pl_view], $group_chart['labels'],
                array(array('name' => _('Profit or Loss'), 'colour' => '1', 'values' => $group_chart['values'],
                    'texts' => array_map($money_text, $group_chart['values']))), null, '',
                array('horizontal' => true, 'titles' => $group_chart['titles'], 'italic' => $group_chart['italic'],
                    'currency' => array('symbol' => $pl_viewer['symbol'], 'order' => $pl_viewer['order'], 'space' => $pl_viewer['space'])));

        }

        if ($has_rows && $is_domain) {

            // By Domain's table: its first page drawn here, and later pages, sorts, and sizes from its JSON endpoint
            $columns = $pl_report->domainColumns($estimates);
            $column_keys = array_keys($columns);
            $list_length = DomainMOD\ListQuery::checkedLength($_GET['length'] ?? '', $page_sizes);
            $list_start = DomainMOD\ListQuery::checkedStart($_GET['start'] ?? 0);
            $list_start -= $list_start % $list_length;
            if ($list_start >= $pl_result['count']) $list_start = (int) (floor(($pl_result['count'] - 1) / $list_length) * $list_length);
            $list_state_url = $page_url();
            $list_config = array(
                'url' => WEB_ROOT . '/reporting/domains/profit-loss-data.php?' . DomainMOD\ProfitLossReport::query($pl_request,
                    array('layout' => $pl_report->layoutKey($estimates))),
                'columns' => array_map(function ($key) {
                    return array('orderable' => true, 'control' => false, 'className' => 'domainmod-pl-' . str_replace('_', '-', $key));
                }, $column_keys),
                'responsive' => false,
                'noSearch' => true,
                'order' => array(array(0, 'asc')),
                'start' => $list_start,
                'length' => $list_length,
                'sizes' => $page_sizes['sizes'],
                'total' => $pl_result['count'],
                'messages' => array(
                    'error' => _("That didn't work. Please reload the page and try again."),
                    'signin' => _('Your session has ended. Please sign in again.'),
                    'signinLink' => _('Sign In'),
                    'reload' => _('This report changed in another tab. Reload the page to see it.'),
                    'reloadLink' => _('Reload'),
                    'close' => _('Close'),
                    'paging' => sprintf(_('Pages of %s'), _('Profit and Loss')),
                    'scroll' => _('Profit and Loss'),
                ),
                'signinUrl' => WEB_ROOT . '/',
                'reloadUrl' => WEB_ROOT . '/reporting/domains/' . $list_state_url,
            ); ?>

    <div id="<?php echo $slug; ?>-message"></div>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo $esc(_('Profit and Loss')); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>" data-domainmod-list="<?php echo $esc(json_encode($list_config)); ?>">
        <thead>
        <tr><?php
            foreach ($columns as $key => $heading) { ?>
            <th class="domainmod-pl-<?php echo str_replace('_', '-', $key); ?>"><?php echo $esc($heading); ?></th><?php
            } ?>
        </tr>
        </thead>
        <tbody><?php
        $page_end = min($pl_result['count'], $list_start + $list_length);
        for ($index = $list_start; $index < $page_end; $index++) {
            $cells = $pl_report->domainCells(DomainMOD\ProfitLossReport::unpack($pl_result['results'][$index]), $pl_result['names'][$index],
                $estimates, $layout, $currency, WEB_ROOT); ?>
            <tr><?php
                foreach ($cells as $cell_index => $cell) { ?>
                <td class="domainmod-pl-<?php echo str_replace('_', '-', $column_keys[$cell_index]); ?>"><?php echo $cell; ?></td><?php
                } ?>
            </tr><?php
        } ?>
        </tbody>
    </table>
    </div>
    <?php echo $layout->listPager($pl_result['count'], $list_start, $list_length, $list_state_url, sprintf(_('Pages of %s'), _('Profit and Loss'))); ?><?php

        } elseif ($has_rows && $is_over_time) {

            // Every period with entries (or estimates), in date order, with the totals under them
            $totals = $pl_result['totals']; ?>

    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo $esc(_('Profit and Loss')); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo $esc($pl_view === 'year' ? _('Year') : _('Month')); ?></th>
            <th><?php echo $esc(_('Money In')); ?></th>
            <th><?php echo $esc(_('Money Out')); ?></th>
            <th><?php echo $esc(_('Net')); ?></th><?php
            if ($estimates) { ?>
            <th><?php echo $esc(_('Estimated Renewals')); ?></th>
            <th><?php echo $esc(_('Net Including Estimates')); ?></th><?php
            } ?>
            <th><?php echo $esc(_('Entries')); ?></th>
        </tr>
        </thead>
        <tbody><?php
        foreach ($pl_result['periods'] as $period => $figures) {
            $period = (string) $period;
            $period_label = $pl_view === 'year' ? $period : $reporting->monthName(substr($period, 5, 2)) . ' ' . substr($period, 0, 4); ?>
            <tr>
                <td><?php echo $esc($period_label); ?></td>
                <td><?php echo $money($figures['in']); ?></td>
                <td><?php echo $money($figures['out']); ?></td>
                <td><?php echo $money($figures['net']); ?></td><?php
                if ($estimates) { ?>
                <td><?php echo $money($figures['estimate']) . $no_rate_years($figures['estimate_no_rate']); ?></td>
                <td><?php echo $money($figures['net_estimate']); ?></td><?php
                } ?>
                <td><?php echo $esc(number_format($figures['entries'])); ?></td>
            </tr><?php
        } ?>
        </tbody>
        <tfoot>
        <tr>
            <th scope="row"><?php echo $esc(_('Total')); ?></th>
            <td><?php echo $money($totals['in']); ?></td>
            <td><?php echo $money($totals['out']); ?></td>
            <td><?php echo $money($totals['net']); ?></td><?php
            if ($estimates) { ?>
            <td><?php echo $money($totals['estimate']) . $no_rate_years($totals['estimate_no_rate']); ?></td>
            <td><?php echo $money($totals['net_estimate']); ?></td><?php
            } ?>
            <td><?php echo $esc(number_format($totals['entries'])); ?></td>
        </tr>
        </tfoot>
    </table>
    </div><?php

        } elseif ($has_rows && $is_grouped) {

            // Every group, with the special groups in italics, and the totals under them (which match By Domain's)
            $totals = $pl_result['totals'];
            $amount_cell = function ($amount) use ($money) {
                return '<td data-order="' . htmlspecialchars($amount, ENT_QUOTES, 'UTF-8') . '">' . $money($amount) . '</td>';
            }; ?>

    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo $esc(_('Profit and Loss')); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo $esc(DomainMOD\ProfitLossReport::groupLabels()[$pl_view]); ?></th>
            <th><?php echo $esc(_('Domains')); ?></th>
            <th><?php echo $esc(_('Income')); ?></th>
            <th><?php echo $esc(_('Costs')); ?></th>
            <th><?php echo $esc(_('Profit or Loss')); ?></th>
            <th><?php echo $esc(_('Average ROI')); ?></th>
            <th><?php echo $esc(_('Domains Sold')); ?></th>
            <th><?php echo $esc(_('Cost of Held Domains')); ?></th><?php
            if ($estimates) { ?>
            <th><?php echo $esc(_('Estimated Renewals')); ?></th>
            <th><?php echo $esc(_('Profit or Loss Including Estimates')); ?></th><?php
            } ?>
        </tr>
        </thead>
        <tbody><?php
        foreach ($pl_result['groups'] as $group) {
            // A real group's name as stored (escaped already, and never escaped twice), and a special group's in italics
            $group_name = $group['special'] ? '<em>' . $group['name'] . '</em>'
                : '<bdi>' . htmlspecialchars($group['name'], ENT_QUOTES, 'UTF-8', false) . '</bdi>'; ?>
            <tr>
                <td data-order="<?php echo $esc(($group['special'] ? '1 ' : '0 ') . $group['text']); ?>"><?php echo $group_name; ?></td>
                <td><?php echo $esc(number_format($group['count'])); ?></td>
                <?php echo $amount_cell($group['income']) . $amount_cell($group['costs']) . $amount_cell($group['profit']); ?>
                <td data-order="<?php echo $esc($group['roi']); ?>"><?php echo $group['roi'] === '' ? '-' : $esc(sprintf(_('%s%%'), $group['roi'])); ?></td>
                <td><?php echo $esc(number_format($group['sold'])); ?></td>
                <?php echo $amount_cell($group['held_costs']); ?><?php
                if ($estimates) {
                    echo '<td data-order="' . htmlspecialchars($group['estimate'], ENT_QUOTES, 'UTF-8') . '">' . $money($group['estimate'])
                        . $no_rate_years($group['estimate_no_rate']) . '</td>' . $amount_cell($group['profit_estimate']);
                } ?>
            </tr><?php
        } ?>
        </tbody>
        <tfoot>
        <tr>
            <th scope="row"><?php echo $esc(_('Total')); ?></th>
            <td><?php echo $esc(number_format($pl_result['count'])); ?></td>
            <td><?php echo $money($totals['income']); ?></td>
            <td><?php echo $money($totals['costs']); ?></td>
            <td><?php echo $money($totals['profit']); ?></td>
            <td><?php echo $pl_result['roi'] === '' ? '-' : $esc(sprintf(_('%s%%'), $pl_result['roi'])); ?></td>
            <td><?php echo $esc(number_format($pl_result['sold'])); ?></td>
            <td><?php echo $money($totals['held_costs']); ?></td><?php
            if ($estimates) { ?>
            <td><?php echo $money($totals['estimate']) . $no_rate_years($pl_result['estimate_no_rate']); ?></td>
            <td><?php echo $money($totals['profit_estimate']); ?></td><?php
            } ?>
        </tr>
        </tfoot>
    </table>
    </div><?php

        }

        // The notes under the table, each a link to the same view narrowed to what it counts (whose count always equals
        // the note's). While a flag is set only the banner shows, since a note could only describe the narrowed view.
        if ($flag === '') {
            $note_items = '';
            foreach (DomainMOD\ProfitLossReport::offeredFlags($pl_view, $estimates, $pl_request['start'] !== '') as $note_flag) {
                $text = $note_text($note_flag, $notes[$note_flag]);
                if ($text === '') continue;
                $note_items .= '<li><a href="' . $esc($page_url(array('flag' => $note_flag))) . '">' . $esc($text) . '</a></li>';
            }
            if ($note_items !== '') {
                echo '<h2 class="h6 mt-4">' . $esc(_('Notes')) . '</h2><ul class="small">' . $note_items . '</ul>';
            }
        }

        // Estimates aren't entries, so Export Entries has nothing while only they're shown
        if ($is_over_time && $flag === 'estimated') {
            echo '<p class="small text-body-secondary mt-3">' . $esc(_('Export Entries has no rows here, since estimates aren\'t entries.')) . '</p>';
        }

    }

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
<?php require_once DIR_INC . '/layout/date-range-picker-footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/report-filter-auto-apply.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/server-list.js'); ?>"></script>
<?php require_once DIR_INC . '/layout/chart-footer.inc.php'; ?>
</body>
</html>
