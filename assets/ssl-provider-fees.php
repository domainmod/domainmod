<?php
/**
 * /assets/ssl-provider-fees.php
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
$sslpid = is_string($_GET['sslpid'] ?? null) && ctype_digit($_GET['sslpid']) ? (int) $_GET['sslpid'] : 0;
$export_data = is_string($_GET['export_data'] ?? null) && ctype_digit($_GET['export_data'])
    ? (int) $_GET['export_data'] : 0;

// The fees listed are this SSL provider's, so it has to exist (a bad link, or a provider deleted since the link was
// made, sends the user back to the SSL provider list)
$stmt = $pdo->prepare("
    SELECT id
    FROM ssl_providers
    WHERE id = :sslpid");
$stmt->bindValue('sslpid', $sslpid, PDO::PARAM_INT);
$stmt->execute();
$ssl_provider_found = $stmt->fetchColumn() !== false;
$stmt->closeCursor();

if (!$ssl_provider_found) {

    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That SSL provider no longer exists.') . '<BR>';
    header("Location: ssl-providers.php");
    exit;

}

$ssl_provider_name = $assets->getSslProvider($sslpid);

// The page's title names it, so its settings file comes now
require_once DIR_INC . '/settings/assets-ssl-provider-fees.inc.php';

$stmt = $pdo->prepare("
    SELECT f.id, f.initial_fee, f.renewal_fee, f.misc_fee, f.insert_time, f.update_time, sslct.type, c.currency, c.symbol, c.symbol_order, c.symbol_space
    FROM ssl_fees AS f, ssl_cert_types AS sslct, currencies AS c
    WHERE f.currency_id = c.id
      AND f.type_id = sslct.id
      AND f.ssl_provider_id = :sslpid
    ORDER BY sslct.type ASC");
$stmt->bindValue('sslpid', $sslpid, PDO::PARAM_INT);
$stmt->execute();
$result = $stmt->fetchAll();

if ($export_data === 1) {

    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export_file = $export->openFile(_('ssl_provider_fee_list'), strtotime($time->stamp()));

    // The title without its markup, and the name unescaped
    $row_contents = array(DomainMOD\Export::decoded(html_entity_decode(strip_tags($page_title), ENT_QUOTES, 'UTF-8')));
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    $row_contents = array(
        _('SSL Provider'),
        _('Type'),
        _('Initial Fee'),
        _('Renewal Fee'),
        _('Misc Fee'),
        _('Currency'),
        _('Inserted'),
        _('Updated')
    );
    $export->writeRow($export_file, $row_contents);

    if ($result) {

        foreach ($result as $row) {

            $row_contents = array(
                $ssl_provider_name,
                $row->type,
                $row->initial_fee,
                $row->renewal_fee,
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
<div class="domainmod-intro"><?php echo _('Below is a list of all the fees associated with'); ?> <a href="edit/ssl-provider.php?sslpid=<?php echo urlencode($sslpid); ?>"><bdi><?php echo $ssl_provider_name; ?></bdi></a>.</div>
<BR>
<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
// Users who can edit fees get links to them: each missing type to Add Fee for it, and each type to its fee (read-only
// users see them as plain text, as on the SSL Fees report)
$can_edit = ($_SESSION['s_read_only'] ?? '') != '1';
$layout->setPageAddAction(_('Add Fee'), 'add/ssl-provider-fee.php?sslpid=' . urlencode($sslpid));
$layout->addPageAction(_('Export'), 'ssl-provider-fees.php?sslpid=' . urlencode($sslpid) . '&export_data=1', 'bi-download');

$stmt2 = $pdo->prepare("
    SELECT sslct.id, sslct.type
     FROM ssl_certs AS sslc, ssl_cert_types AS sslct
     WHERE sslc.type_id = sslct.id
       AND sslc.ssl_provider_id = :sslpid
       AND " . DomainMOD\FeeAssign::missingSql('ssl', 'sslc') . "
     GROUP BY sslct.type
     ORDER BY sslct.type ASC");
$stmt2->bindValue('sslpid', $sslpid, PDO::PARAM_INT);
$stmt2->execute();
$result2 = $stmt2->fetchAll();

if ($result2) { ?>

    <h2 class="h4"><?php echo _('Missing SSL Type Fees'); ?></h2><?php

    $temp_all_missing_fees = '';
    $count = 0;

    foreach ($result2 as $row2) {

        $temp_all_missing_fees = $temp_all_missing_fees .= $can_edit
            ? "<a href=\"add/ssl-provider-fee.php?sslpid=" . $sslpid . "&type_id=" . $row2->id . "\">" . $row2->type . "</a>, "
            : $row2->type . ", ";
        $count++;

    }

    $all_missing_fees = substr($temp_all_missing_fees, 0, -2); ?>
    <strong><?php echo $all_missing_fees; ?></strong><BR>
    <?php
    if ($count == 1) {
        echo sprintf(_('You have SSL certificates with %s that use this SSL Type, however there are no fees associated with it yet. You should add this fee as soon as possible.'), $ssl_provider_name) . '<BR><BR><BR>';
    } else {
        echo sprintf(_('You have SSL certificates with %s that use these SSL Types, however there are no fees associated with them yet. You should add these fees as soon as possible.'), $ssl_provider_name) . '<BR><BR><BR>';
    }

}

if (!$result) {

    echo $layout->emptyState('bi-cash-coin', _('No fees for this SSL provider yet'), sprintf(_('Add a fee for each certificate type so %s can work out costs.'), SOFTWARE_TITLE));

} else {

    // Each fee cell sorts by its amount (a dash, for no fee, as 0), so every fee column sorts as numbers, even one
    // with no fees in it ?>
    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(html_entity_decode(strip_tags($page_title), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('Type'); ?></th>
            <th><?php echo _('Initial Fee'); ?></th>
            <th><?php echo _('Renewal Fee'); ?></th>
            <th><?php echo _('Misc Fee'); ?></th>
            <th><?php echo _('Currency'); ?></th>
        </tr>
        </thead>
        <tbody><?php

        foreach ($result as $row) { ?>

            <tr>
            <td>
                <?php
                if ($can_edit) { ?>
                    <a href="edit/ssl-provider-fee.php?sslpid=<?php echo urlencode($sslpid); ?>&fee_id=<?php echo urlencode($row->id); ?>"><bdi><?php echo $row->type; ?></bdi></a><?php
                } else {
                    echo $row->type;
                } ?>
            </td>
            <td data-order="<?php echo (float) $row->initial_fee; ?>"><?php
                if ($row->initial_fee > 0) {

                    echo $currency->format($row->initial_fee, $row->symbol, $row->symbol_order, $row->symbol_space);

                } else {

                    echo '-';

                }?>
            </td>
            <td data-order="<?php echo (float) $row->renewal_fee; ?>">
                <?php
                if ($row->renewal_fee > 0) {

                    echo $currency->format($row->renewal_fee, $row->symbol, $row->symbol_order, $row->symbol_space);

                } else {

                    echo '-';

                }?>
            </td>
            <td data-order="<?php echo (float) $row->misc_fee; ?>">
                <?php
                if ($row->misc_fee > 0) {

                    echo $currency->format($row->misc_fee, $row->symbol, $row->symbol_order, $row->symbol_space);

                } else {

                    echo '-';

                }?>
            </td>
            <td>
                <?php echo $row->currency; ?>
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
