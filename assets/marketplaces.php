<?php
/**
 * /assets/marketplaces.php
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

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-marketplaces.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$export_data = (int) ($_GET['export_data'] ?? 0);

// The Marketplaces list comes with the 5.01.0 update (see DomainMOD\DomainInvesting), and its Offers column with the
// offers log (see DomainMOD\DomainOffers)
$available = DomainMOD\DomainInvesting::isAvailable($pdo);
$offers_available = $available && DomainMOD\DomainOffers::isAvailable($pdo);

/*
 * Every marketplace, with how many domains are listed on it, whatever their status: a Sold or Expired domain keeps its
 * listings, which still stop the marketplace being deleted, so they're counted and the count's link shows every status.
 * Its offers and inquiries, every one, are counted in their own grouped subquery, so the listings join can't multiply
 * them. Every marketplace is shown, used or not, since the edit page offers them all.
 */
$result = $available ? $pdo->query("
    SELECT m.id, m.`name`, m.url, m.notes, m.creation_type_id, m.created_by, m.insert_time, m.update_time,
        COUNT(d.id) AS listed" . ($offers_available ? ", COALESCE(MAX(mo.offers), 0) AS offers" : ", 0 AS offers") . "
    FROM marketplaces AS m
    LEFT JOIN domain_listings AS dl ON dl.marketplace_id = m.id
    LEFT JOIN domains AS d ON d.id = dl.domain_id" . ($offers_available ? "
    LEFT JOIN (SELECT marketplace_id, COUNT(*) AS offers
               FROM domain_offers
               GROUP BY marketplace_id) AS mo ON mo.marketplace_id = m.id" : "") . "
    GROUP BY m.id, m.`name`, m.url, m.notes, m.creation_type_id, m.created_by, m.insert_time, m.update_time
    ORDER BY m.`name`")->fetchAll() : array();

if ($export_data === 1 && $available) {

    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export_file = $export->openFile(_('marketplace_list'), strtotime($time->stamp()));

    $row_contents = array($page_title);
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    $row_contents = array(
        _('Marketplace'),
        _('URL'),
        _('Domains Listed'),
    );
    if ($offers_available) $row_contents[] = _('Offers');
    $row_contents = array_merge($row_contents, array(
        _('Notes'),
        _('Creation Type'),
        _('Created By'),
        _('Inserted'),
        _('Updated')
    ));
    $export->writeRow($export_file, $row_contents);

    foreach ($result as $row) {

        $creation_type = $system->getCreationType($row->creation_type_id);

        if ($row->created_by == '0') {
            $created_by = _('Unknown');
        } else {
            $user = new DomainMOD\User();
            $created_by = $user->getFullName($row->created_by);
        }

        $row_contents = array(
            $row->name,
            $row->url,
            (int) $row->listed,
        );
        if ($offers_available) $row_contents[] = (int) $row->offers;
        $row_contents = array_merge($row_contents, array(
            $row->notes,
            $creation_type,
            $created_by,
            $time->toUserTimezone($row->insert_time),
            $time->toUserTimezone($row->update_time)
        ));
        $export->writeRow($export_file, $row_contents);

    }

    $export->closeFile($export_file);

}
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php
if (!$available) {

    echo '<p>' . htmlspecialchars(DomainMOD\DomainInvesting::unavailableMessage(), ENT_QUOTES, 'UTF-8') . '</p>';

} else { ?>

    <p class="domainmod-intro"><?php echo htmlspecialchars(_('The marketplaces where you list domains for sale. Each domain can be listed on any of them, with an optional link to its listing.'), ENT_QUOTES, 'UTF-8'); ?></p><?php

    // The page's actions, drawn in the page header (see Layout::renderPageActions())
    $layout->setPageAddAction(_('Add Marketplace'), 'add/marketplace.php');
    $layout->addPageAction(_('Export'), 'marketplaces.php?export_data=1', 'bi-download');

    if ($result) { ?>

        <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
        <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('Marketplaces'), ENT_QUOTES, 'UTF-8'); ?>">
        <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
            <thead>
            <tr>
                <th><?php echo _('Marketplace'); ?></th>
                <th><?php echo _('URL'); ?></th>
                <th><?php echo _('Domains Listed'); ?></th><?php
                if ($offers_available) { ?>
                <th><?php echo _('Offers'); ?></th><?php
                } ?>
            </tr>
            </thead>
            <tbody><?php

            foreach ($result as $row) {

                // The URL was checked as http or https when it was saved (see DomainMOD\DomainInvesting::urlError()), and
                // it's stored HTML-escaped, as the other asset URLs are
                $url = html_entity_decode((string) $row->url, ENT_QUOTES, 'UTF-8'); ?>

                <tr>
                <td>
                    <a href="edit/marketplace.php?mpid=<?php echo (int) $row->id; ?>"><bdi><?php echo $row->name; ?></bdi></a>
                </td>
                <td><?php

                    if ($url !== '' && preg_match('#^https?://#i', $url)) { ?>

                        <a href="<?php echo htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer"><bdi dir="ltr"><?php echo htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); ?></bdi></a><?php

                    } else {

                        echo '-';

                    } ?>
                </td>
                <td><?php

                    if ((int) $row->listed >= 1) { ?>

                        <a href="../domains/index.php?mpid=<?php echo (int) $row->id; ?>&amp;is_active=ALL"><?php echo number_format((int) $row->listed); ?></a><?php

                    } else {

                        echo '-';

                    } ?>
                </td><?php
                if ($offers_available) { ?>
                <td><?php echo (int) $row->offers >= 1 ? number_format((int) $row->offers) : '-'; ?></td><?php
                } ?>
                </tr><?php

            } ?>

            </tbody>
        </table>
        </div><?php

    } else {

        echo $layout->emptyState('bi-shop', _('No marketplaces yet'), _('Add the marketplaces where you list domains for sale.'));

    }

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
</body>
</html>
