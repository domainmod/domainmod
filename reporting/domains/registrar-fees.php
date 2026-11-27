<?php
/**
 * /reporting/domains/registrar-fees.php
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

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/reporting-domain-fees.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$export_data = (int) ($_GET['export_data'] ?? 0);
$all = $_GET['all'] ?? '';
$all = is_string($all) ? $all : '';

// Every TLD that has domains without a fee, by registrar, for the Missing Fees section (shared with the Reporting
// page's and the Dashboard's counts, see DomainMOD\ReportFigures)
$missing_fees = DomainMOD\ReportFigures::missingFeeRows($pdo, 'domains');

if ($all == "1") {

    $result = $pdo->query("
        SELECT r.id, r.name AS registrar, f.id AS fee_id, f.tld, f.initial_fee, f.renewal_fee, f.transfer_fee,
            f.privacy_fee, f.misc_fee, f.insert_time, f.update_time, c.currency, c.symbol, c.symbol_order,
            c.symbol_space, count(*) AS number_of_fees_total
        FROM registrars AS r, fees AS f, currencies AS c
        WHERE r.id = f.registrar_id
          AND f.currency_id = c.id
        GROUP BY r.name, f.tld
        ORDER BY r.name, f.tld")->fetchAll();

} else {

    $result = $pdo->query("
        SELECT r.id, r.name AS registrar, d.tld, f.id AS fee_id, f.initial_fee, f.renewal_fee, f.transfer_fee,
            f.privacy_fee, f.misc_fee, f.insert_time, f.update_time, c.currency, c.symbol, c.symbol_order,
            c.symbol_space, count(*) AS number_of_fees_total
        FROM registrars AS r, domains AS d, fees AS f, currencies AS c
        WHERE r.id = d.registrar_id
          AND d.fee_id = f.id
          AND f.currency_id = c.id
          AND d.active NOT IN ('0', '10')
        GROUP BY r.name, d.tld
        ORDER BY r.name, d.tld")->fetchAll();

}

$total_rows = count($result);

// The number of domains (not Expired or Sold) using each fee, read once rather than once per row
$fee_counts = $total_rows > 0 ? DomainMOD\Reporting::feeUseCounts($pdo, 'domains') : array();

if ($total_rows > 0) {

    if ($export_data === 1) {

        $export = new DomainMOD\Export();
        // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
        $export->decodesStoredText();

        if ($all == "1") {

            $export_file = $export->openFile(_('registrar_fee_report_all'), strtotime($time->stamp()));

        } else {

            $export_file = $export->openFile(_('registrar_fee_report_active'), strtotime($time->stamp()));

        }

        $row_contents = array($page_title);
        $export->writeRow($export_file, $row_contents);

        $export->writeBlankRow($export_file);

        if ($all == "1") {

            $row_contents = array(_('All Registrar Fees'));

        } else {

            $row_contents = array(_('Active Registrar Fees'));

        }
        $export->writeRow($export_file, $row_contents);

        $export->writeBlankRow($export_file);

        $row_contents = array(
            _('Registrar'),
            _('TLD'),
            _('Initial'),
            _('Renewal'),
            _('Transfer'),
            _('Privacy'),
            _('Misc'),
            _('Currency'),
            _('Domains'),
            _('Inserted'),
            _('Updated')
        );
        $export->writeRow($export_file, $row_contents);

        $new_registrar = "";
        $last_registrar = "";
        $new_tld = "";
        $last_tld = "";

        if ($result) {

            foreach ($result as $row) {

                $new_registrar = $row->registrar;
                $new_tld = $row->tld;

                $row->initial_fee = $currency->format($row->initial_fee, $row->symbol, $row->symbol_order,
                    $row->symbol_space);

                $row->renewal_fee = $currency->format($row->renewal_fee, $row->symbol, $row->symbol_order,
                    $row->symbol_space);

                $row->transfer_fee = $currency->format($row->transfer_fee, $row->symbol,
                    $row->symbol_order, $row->symbol_space);

                $row->privacy_fee = $currency->format($row->privacy_fee, $row->symbol, $row->symbol_order,
                    $row->symbol_space);

                $row->misc_fee = $currency->format($row->misc_fee, $row->symbol, $row->symbol_order,
                    $row->symbol_space);

                unset($row_contents);
                $count = 0;

                $row_contents[$count++] = $row->registrar;
                $row_contents[$count++] = '.' . $row->tld;
                $row_contents[$count++] = $row->initial_fee;
                $row_contents[$count++] = $row->renewal_fee;
                $row_contents[$count++] = $row->transfer_fee;
                $row_contents[$count++] = $row->privacy_fee;
                $row_contents[$count++] = $row->misc_fee;
                $row_contents[$count++] = $row->currency;

                $row_contents[$count++] = $fee_counts[(int) $row->id . ':' . (int) $row->fee_id] ?? 0;

                $row_contents[$count++] = $time->toUserTimezone($row->insert_time);
                $row_contents[$count++] = $time->toUserTimezone($row->update_time);
                $export->writeRow($export_file, $row_contents);

                $last_registrar = $row->registrar;

            }

        }
        $export->closeFile($export_file);

    }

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
<?php echo $layout->reportTypeSwitch('fees', 'domains', array('all' => $all == "1" ? 1 : 0), $hosting_available); ?>
<?php // The switch marks the selected fee view: In Use, the fees something still uses (the default), or All Fees.
// It replaces separate View All and Active Only buttons (Greg's choice, 2026-11-27).
echo $layout->pageSwitch(array(_('In Use') => '/reporting/domains/registrar-fees.php?all=0', _('All Fees') => '/reporting/domains/registrar-fees.php?all=1'), $all == "1" ? _('All Fees') : _('In Use'), _('Fee view')); ?>
<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
if ($total_rows > 0) $layout->addPageAction(_('Export Report'), 'registrar-fees.php?export_data=1&all=' . urlencode($all), 'bi-download');

// Users who can edit fees get links to them: a registrar's name to its fees, and each TLD to its fee (or, when it's
// missing, to Add Registrar Fee for it)
$can_edit = ($_SESSION['s_read_only'] ?? '') != '1';

// A registrar's name, muted after its first row
$registrar_name = function ($row, $first) use ($can_edit) {
    $class = $first ? '' : ' class="text-body-secondary"';
    if (!$can_edit) return '<span' . $class . '>' . $row->registrar . '</span>';
    return '<a href="../../assets/registrar-fees.php?rid=' . (int) $row->id . '"' . $class . '>' . $row->registrar . '</a>';
};

if ($missing_fees) {

    // Each missing TLD has its dot and is kept left to right on right-to-left pages
    $missing_by_registrar = array();
    foreach ($missing_fees as $row) {
        $missing_by_registrar[$row->id]['row'] = $row;
        $missing_by_registrar[$row->id]['tlds'][] = $can_edit
            ? '<a href="../../assets/add/registrar-fee.php?rid=' . (int) $row->id . '&amp;tld=' . urlencode($row->tld) . '&amp;return=missing"><bdi dir="ltr">.' . $row->tld . '</bdi></a>'
            : '<bdi dir="ltr">.' . $row->tld . '</bdi>';
    } ?>

    <h2 class="h4" id="missing"><?php echo _('Missing Fees'); ?></h2>
    <p><?php echo _('Some domains have no fee yet, so they\'re saved without a cost and left out of cost totals. Each TLD below needs a fee at its registrar.'); ?></p>
    <div class="table-responsive mb-4"><table id="<?php echo $slug; ?>-missing" class="table table-sm table-striped mb-0 domainmod-table-start">
        <thead>
        <tr>
            <th scope="col"><?php echo _('Registrar'); ?></th>
            <th scope="col"><?php echo _('Missing TLD Fees'); ?></th>
        </tr>
        </thead>
        <tbody><?php
        foreach ($missing_by_registrar as $missing) { ?>

            <tr>
                <td><?php echo $registrar_name($missing['row'], true); ?></td>
                <td><?php echo implode(', ', $missing['tlds']); ?></td>
            </tr><?php

        } ?>

        </tbody>
    </table></div><?php

    // Setting every missing fee at once changes everyone's data, so it's for administrators only
    if (DomainMOD\FeeNotes::canZeroOut($_SESSION)) {
        echo (new DomainMOD\FeeNotes(false))->zeroOutForm('domain', '/assets/zero-out-domain-fees.php', $all);
    }

}

if ($total_rows > 0) { ?>

    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('Domain Fees'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('Registrar'); ?></th>
            <th><?php echo _('TLD'); ?></th>
            <th><?php echo _('Initial'); ?></th>
            <th><?php echo _('Renewal'); ?></th>
            <th><?php echo _('Transfer'); ?></th>
            <th><?php echo _('Privacy'); ?></th>
            <th><?php echo _('Misc'); ?></th>
            <th><?php echo _('Currency'); ?></th>
            <th><?php echo _('Domains'); ?></th>
            <th><?php echo _('Last Updated'); ?></th>
        </tr>
        </thead>
        <tbody><?php

        $last_registrar = "";

        foreach ($result as $row) {

            $last_updated = $time->lastChangedDate($row->update_time, $row->insert_time);
            // Its stored UTC time as a Unix timestamp, so rows changed on the same day still sort in order, whatever
            // the browser's time zone and across a daylight saving change (0 when it was never recorded)
            $last_updated_order = DomainMOD\Time::isUnset($row->update_time) ? $row->insert_time : $row->update_time;
            $last_updated_order = DomainMOD\Time::isUnset($last_updated_order) ? 0 : (int) strtotime($last_updated_order . ' UTC');

            // Every row names its registrar, so a row still says whose fee it is when the table is sorted another way,
            // and the rows after a registrar's first are muted, so its fees still read as a group
            $first_of_registrar = $row->registrar != $last_registrar || $row->registrar == "";
            $result_domain_count = $fee_counts[(int) $row->id . ':' . (int) $row->fee_id] ?? 0; ?>

            <tr>
                <td data-group="<?php echo (int) $row->id; ?>"><?php echo $registrar_name($row, $first_of_registrar); ?></td>
                <td><?php
                    if ($can_edit) { ?>
                        <a href="../../assets/edit/registrar-fee.php?rid=<?php echo (int) $row->id; ?>&amp;fee_id=<?php echo (int) $row->fee_id; ?>"><bdi dir="ltr">.<?php echo $row->tld; ?></bdi></a><?php
                    } else { ?>
                        <bdi dir="ltr">.<?php echo $row->tld; ?></bdi><?php
                    } ?>
                </td>
                <td data-order="<?php echo (float) $row->initial_fee; ?>"><?php echo $currency->format($row->initial_fee, $row->symbol, $row->symbol_order, $row->symbol_space); ?></td>
                <td data-order="<?php echo (float) $row->renewal_fee; ?>"><?php echo $currency->format($row->renewal_fee, $row->symbol, $row->symbol_order, $row->symbol_space); ?></td>
                <td data-order="<?php echo (float) $row->transfer_fee; ?>"><?php echo $currency->format($row->transfer_fee, $row->symbol, $row->symbol_order, $row->symbol_space); ?></td>
                <td data-order="<?php echo (float) $row->privacy_fee; ?>"><?php echo $currency->format($row->privacy_fee, $row->symbol, $row->symbol_order, $row->symbol_space); ?></td>
                <td data-order="<?php echo (float) $row->misc_fee; ?>"><?php echo $currency->format($row->misc_fee, $row->symbol, $row->symbol_order, $row->symbol_space); ?></td>
                <td><?php echo $row->currency; ?></td>
                <td data-order="<?php echo (int) $result_domain_count; ?>">
                    <?php
                    if (!$result_domain_count) {

                        echo "-";

                    } else {

                        echo "<a href=\"../../domains/index.php?rid=" . $row->id . "&tld="
                            . $row->tld . "\">" . $result_domain_count . "</a>";

                    } ?>
                </td>
                <td data-order="<?php echo (int) $last_updated_order; ?>"><?php echo $last_updated; ?></td>
            </tr><?php

            $last_registrar = $row->registrar;

        } ?>

        </tbody>
    </table>
    </div><?php

} elseif ($all == "1" || (int) $pdo->query("SELECT count(*) FROM fees")->fetchColumn() === 0) {

    // No fees at all reads as "none yet" in either view, since "none in use" would suggest there are some

    echo $layout->emptyState('bi-tags', _('No registrar fees yet'), _('Add fees for your registrars, and this report lists them.'), '', '', '/assets/registrars.php', _('Registrars'));

} else {

    echo $layout->emptyState('bi-tags', _('No fees in use'), _('None of your registrar fees are used by a live domain.'), '', '', 'registrar-fees.php?all=1', _('All Fees'));

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
