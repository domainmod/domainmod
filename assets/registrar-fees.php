<?php
/**
 * /assets/registrar-fees.php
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
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$assets = new DomainMOD\Assets();
$currency = new DomainMOD\Currency();
$unsanitize = new DomainMOD\Unsanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

// An ID sent as anything but digits (such as an array, which an (int) cast would turn into 1) counts as 0, which
// finds nothing
$rid = is_string($_GET['rid'] ?? null) && ctype_digit($_GET['rid']) ? (int) $_GET['rid'] : 0;
$export_data = is_string($_GET['export_data'] ?? null) && ctype_digit($_GET['export_data'])
    ? (int) $_GET['export_data'] : 0;

// The fees listed are this registrar's, so it has to exist (a bad link, or a registrar deleted since the link was
// made, sends the user back to the registrar list)
$stmt = $pdo->prepare("
    SELECT id
    FROM registrars
    WHERE id = :rid");
$stmt->bindValue('rid', $rid, PDO::PARAM_INT);
$stmt->execute();
$registrar_found = $stmt->fetchColumn() !== false;
$stmt->closeCursor();

if (!$registrar_found) {

    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That registrar no longer exists.') . '<BR>';
    header("Location: registrars.php");
    exit;

}

$registrar_name = $assets->getRegistrar($rid);

// The page's title names it, so its settings file comes now
require_once DIR_INC . '/settings/assets-registrar-fees.inc.php';

$stmt = $pdo->prepare("
    SELECT f.id, f.tld, f.initial_fee, f.renewal_fee, f.transfer_fee, f.privacy_fee, f.misc_fee, f.insert_time, f.update_time, c.currency, c.symbol, c.symbol_order, c.symbol_space
    FROM fees AS f, currencies AS c
    WHERE f.currency_id = c.id
      AND f.registrar_id = :rid
    ORDER BY f.tld ASC");
$stmt->bindValue('rid', $rid, PDO::PARAM_INT);
$stmt->execute();
$result = $stmt->fetchAll();

if ($export_data === 1) {

    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export_file = $export->openFile(_('registrar_fee_list'), strtotime($time->stamp()));

    // The title without its markup, and the name unescaped
    $row_contents = array(DomainMOD\Export::decoded(html_entity_decode(strip_tags($page_title), ENT_QUOTES, 'UTF-8')));
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    $row_contents = array(
        _('Registrar'),
        _('TLD'),
        _('Initial Fee'),
        _('Renewal Fee'),
        _('Transfer Fee'),
        _('Privacy Fee'),
        _('Misc Fee'),
        _('Currency'),
        _('Inserted'),
        _('Updated')
    );
    $export->writeRow($export_file, $row_contents);

    if ($result) {

        foreach ($result as $row) {

            $row_contents = array(
                $registrar_name,
                $row->tld,
                $row->initial_fee,
                $row->renewal_fee,
                $row->transfer_fee,
                $row->privacy_fee,
                $row->misc_fee,
                $row->currency,
                $time->toUserTimezone($row->insert_time),
                $time->toUserTimezone($row->update_time)
            );
            $export->writeRow($export_file, $row_contents);

        }

    }

    $export->closeFile($export_file);

}
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle(strip_tags($page_title)); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<div class="domainmod-intro"><?php echo _('Below is a list of all the fees associated with'); ?> <a href="edit/registrar.php?rid=<?php echo urlencode($rid); ?>"><bdi><?php echo $registrar_name; ?></bdi></a>.</div>
<BR>
<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
// Users who can edit fees get links to them: each missing TLD to Add Fee for it, and each TLD to its fee (read-only
// users see them as plain text, as on the Domain Fees report)
$can_edit = ($_SESSION['s_read_only'] ?? '') != '1';
$layout->setPageAddAction(_('Add Fee'), 'add/registrar-fee.php?rid=' . urlencode($rid));
$layout->addPageAction(_('Export'), 'registrar-fees.php?rid=' . urlencode($rid) . '&export_data=1', 'bi-download');

$stmt2 = $pdo->prepare("
    SELECT tld
    FROM domains
    WHERE registrar_id = :rid
      AND " . DomainMOD\FeeAssign::missingSql('domain') . "
    GROUP BY tld
    ORDER BY tld ASC");
$stmt2->bindValue('rid', $rid, PDO::PARAM_INT);
$stmt2->execute();
$result2 = $stmt2->fetchAll();

if ($result2) { ?>

    <h2 class="h4"><?php echo _('Missing TLD Fees'); ?></h2><?php

    $temp_all_missing_fees = '';
    $count = 0;

    foreach ($result2 as $row2) {

        $temp_all_missing_fees .= $can_edit
            ? "<a href=\"add/registrar-fee.php?rid=" . htmlentities($rid) . "&tld=" . $row2->tld . "\">." . $row2->tld . "</a>, "
            : "." . $row2->tld . ", ";
        $count++;

    }

    $all_missing_fees = substr($temp_all_missing_fees, 0, -2); ?>
    <strong><?php echo $all_missing_fees; ?></strong><BR>
    <?php if ($count == 1) { ?>
        <?php echo sprintf(_('You have domains with %s that use this TLD, however there are no fees associated with it yet. You should add this fee as soon as possible.'), $registrar_name); ?><BR><BR><BR>
    <?php } else { ?>
       <?php echo sprintf(_('You have domains with %s that use these TLDs, however there are no fees associated with them yet. You should add these fees as soon as possible.'), $registrar_name); ?><BR><BR><BR>
    <?php }

}

if (!$result) {

    echo $layout->emptyState('bi-cash-coin', _('No fees for this registrar yet'), sprintf(_('Add a fee for each TLD so %s can work out costs.'), SOFTWARE_TITLE));

} else {

    // Each fee cell sorts by its amount (a dash, for no fee, as 0), so every fee column sorts as numbers, even one
    // with no fees in it ?>
    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(html_entity_decode(strip_tags($page_title), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('TLD'); ?></th>
            <th><?php echo _('Initial'); ?></th>
            <th><?php echo _('Renewal'); ?></th>
            <th><?php echo _('Transfer'); ?></th>
            <th><?php echo _('Privacy'); ?></th>
            <th><?php echo _('Misc'); ?></th>
            <th><?php echo _('Currency'); ?></th>
        </tr>
        </thead>
        <tbody><?php

        foreach ($result as $row) { ?>

            <tr>
            <td>
                <?php
                if ($can_edit) { ?>
                    <bdi dir="ltr">.<a href="edit/registrar-fee.php?rid=<?php echo urlencode($rid); ?>&fee_id=<?php echo urlencode($row->id); ?>"><?php echo $row->tld; ?></a></bdi><?php
                } else { ?>
                    <bdi dir="ltr">.<?php echo $row->tld; ?></bdi><?php
                } ?>
            </td>
            <td data-order="<?php echo (float) $row->initial_fee; ?>"><?php
                if ($row->initial_fee > 0) {

                    echo $currency->format($row->initial_fee, $row->symbol, $row->symbol_order, $row->symbol_space);

                } else {

                    echo '-';

                }?>
            </td>
            <td data-order="<?php echo (float) $row->renewal_fee; ?>"><?php
                if ($row->renewal_fee > 0) {

                    echo $currency->format($row->renewal_fee, $row->symbol, $row->symbol_order, $row->symbol_space);

                } else {

                    echo '-';

                } ?>
            </td>
            <td data-order="<?php echo (float) $row->transfer_fee; ?>"><?php
                if ($row->transfer_fee > 0) {

                    echo $currency->format($row->transfer_fee, $row->symbol, $row->symbol_order, $row->symbol_space);

                } else {

                    echo '-';

                } ?>
            </td>
            <td data-order="<?php echo (float) $row->privacy_fee; ?>"><?php
                if ($row->privacy_fee > 0) {

                    echo $currency->format($row->privacy_fee, $row->symbol, $row->symbol_order, $row->symbol_space);

                } else {

                    echo '-';

                } ?>
            </td>
            <td data-order="<?php echo (float) $row->misc_fee; ?>"><?php
                if ($row->misc_fee > 0) {

                    echo $currency->format($row->misc_fee, $row->symbol, $row->symbol_order, $row->symbol_space);

                } else {

                    echo '-';

                } ?>
            </td>
            <td><?php echo $row->currency; ?>
            </td>
            </tr><?php

        } ?>

        </tbody>
    </table>
    </div><?php

}
require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
</body>
</html>
