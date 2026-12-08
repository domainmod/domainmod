<?php
/**
 * /assets/registrar-accounts.php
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
require_once DIR_INC . '/settings/assets-registrar-accounts.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$rid = (int) ($_GET['rid'] ?? 0);
$raid = (int) ($_GET['raid'] ?? 0);
$oid = (int) ($_GET['oid'] ?? 0);
$export_data = (int) ($_GET['export_data'] ?? 0);

if ($rid !== 0) { $rid_string = " AND ra.registrar_id = '" . $rid . "' "; } else { $rid_string = ''; }
if ($raid !== 0) { $raid_string = " AND ra.id = '" . $raid . "' "; } else { $raid_string = ''; }
if ($oid !== 0) { $oid_string = " AND ra.owner_id = '" . $oid . "' "; } else { $oid_string = ''; }

$result = $pdo->query("
    SELECT ra.id AS raid, ra.email_address, ra.username, ra.reseller, ra.reseller_id, ra.api_app_name,
        ra.api_ip_id, ra.owner_id, ra.registrar_id, o.id AS oid, o.name AS oname,
        r.id AS rid, r.name AS rname, ra.notes, ra.creation_type_id, ra.created_by, ra.insert_time, ra.update_time
    FROM registrar_accounts AS ra, owners AS o, registrars AS r
    WHERE ra.owner_id = o.id
      AND ra.registrar_id = r.id" .
      $rid_string .
      $raid_string .
      $oid_string . "
    GROUP BY ra.username, oname, rname
    ORDER BY rname, username, oname")->fetchAll();

if ($export_data === 1) {

    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export_file = $export->openFile(_('registrar_account_list'), strtotime($time->stamp()));

    $row_contents = array($page_title);
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    $row_contents = array(
        _('Status'),
        _('Registrar'),
        _('Email Address'),
        _('Username'),
        _('Reseller Account') . '?',
        _('Reseller ID'),
        _('API App Name'),
        _('API IP (Name)'),
        _('API IP (IP)'),
        _('Owner'),
        _('Domains'),
        _('Default Account') . '?',
        _('Notes'),
        _('Creation Type'),
        _('Created By'),
        _('Inserted'),
        _('Updated')
    );
    $export->writeRow($export_file, $row_contents);

    if ($result) {

        foreach ($result as $row) {

            if ($row->api_ip_id != '0') {

                $result_temp = $pdo->query("
                    SELECT `name`, ip
                    FROM ip_addresses
                    WHERE id = '" . $row->api_ip_id . "'")->fetchAll();

                foreach ($result_temp as $row_temp) {

                    $api_ip_name = $row_temp->name;
                    $api_ip_address = $row_temp->ip;

                }

            } else {

                $api_ip_name = '';
                $api_ip_address = '';

            }

            $total_domains = $pdo->query("
                SELECT count(*)
                FROM domains
                WHERE account_id = '" . $row->raid . "'
                  AND active NOT IN ('0', '10')")->fetchColumn();

            if ($row->raid == $_SESSION['s_default_registrar_account']) {

                $is_default = '1';

            } else {

                $is_default = '0';

            }

            if ($row->reseller == '0') {

                $is_reseller = '0';

            } else {

                $is_reseller = '1';

            }

            if ($total_domains >= 1) {

                $status = _('Active');

            } else {

                $status = _('Inactive');

            }

            $creation_type = $system->getCreationType($row->creation_type_id);

            if ($row->created_by == '0') {
                $created_by = _('Unknown');
            } else {
                $user = new DomainMOD\User();
                $created_by = $user->getFullName($row->created_by);
            }

            $row_contents = array(
                $status,
                $row->rname,
                $row->email_address,
                $row->username,
                $is_reseller,
                $row->reseller_id,
                $row->api_app_name,
                $api_ip_name,
                $api_ip_address,
                $row->oname,
                $total_domains,
                $is_default,
                $row->notes,
                $creation_type,
                $created_by,
                $time->toUserTimezone($row->insert_time),
                $time->toUserTimezone($row->update_time)
            );
            $export->writeRow($export_file, $row_contents);

            $current_raid = $row->raid;

        }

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
<p class="domainmod-intro"><?php echo sprintf(_('Below is a list of all the %s that have been added to %s.'), _('Domain Registrar Accounts'), SOFTWARE_TITLE); ?></p>
<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
$layout->setPageAddAction(_('Add Registrar Account'), 'add/registrar-account.php');
$layout->addPageAction(_('Export'), 'registrar-accounts.php?export_data=1&rid=' . $rid . '&raid=' . $raid . '&oid=' . $oid, 'bi-download');

if ($result) {

    // Unused assets are shown or hidden for the rest of the session (the toggle returns to this page)
    if ($_SESSION['s_display_inactive_assets'] == '1') {
        $layout->addPageAction(_('Hide Inactive'), WEB_ROOT . '/settings/toggles/inactive-assets/', 'bi-eye-slash',
            array('post' => true, 'fields' => array('display_inactive' => '0', 'return' => $_SERVER['REQUEST_URI'] ?? ''),
                'read_only_ok' => true));
    } else {
        $layout->addPageAction(_('Show Inactive'), WEB_ROOT . '/settings/toggles/inactive-assets/', 'bi-eye',
            array('post' => true, 'fields' => array('display_inactive' => '1', 'return' => $_SERVER['REQUEST_URI'] ?? ''),
                'read_only_ok' => true));
    }
    $layout->addPageAction(_('Set Defaults'), WEB_ROOT . '/settings/defaults/', 'bi-person-gear');

    // The default account (see Settings, User Defaults) and reseller accounts as icons, with their meanings in a tooltip
    // and for screen readers
    // Each icon's wrapper holds a space before it, which keeps the hidden text apart from the name when the list is
    // searched or sorted. As an inline block, the wrapper doesn't show that space.
    $default_marker = '<span class="d-inline-block ms-2"> ' . $layout->statusBadge(htmlspecialchars(_('Default for domains'), ENT_QUOTES, 'UTF-8'), _('Default for domains'), 'warning', 'bi-globe2') . '</span>';
    $reseller_marker = '<span class="d-inline-block ms-2"> ' . $layout->statusBadge(htmlspecialchars(_('Reseller'), ENT_QUOTES, 'UTF-8'), _('Reseller'), 'info', 'bi-shop') . '</span>';

    // The rows are buffered, so if every one is hidden as unused, the empty table gives way to an empty state
    $shown = 0;
    ob_start(); ?>
    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('Domain Registrar Accounts'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('Registrar'); ?></th>
            <th><?php echo _('Account'); ?></th>
            <th><?php echo _('Owner'); ?></th>
            <th class="pe-3"><?php echo _('Domains'); ?></th>
        </tr>
        </thead>

        <tbody><?php

        foreach ($result as $row) {

            $total_domains = $pdo->query("
                SELECT count(*)
                FROM domains
                WHERE account_id = '" . $row->raid . "'
                  AND active NOT IN ('0', '10')")->fetchColumn();

            if ($total_domains >= 1 || $_SESSION['s_display_inactive_assets'] == '1') {

                $shown++; ?>

                <tr>
                <td>
                    <a href="edit/registrar.php?rid=<?php echo $row->rid; ?>"><bdi><?php echo $row->rname; ?></bdi></a>
                </td>
                <td>
                    <a href="edit/registrar-account.php?raid=<?php echo $row->raid; ?>"><bdi><?php echo $row->username; ?></bdi></a><?php
                    if ($_SESSION['s_default_registrar_account'] == $row->raid) echo $default_marker; ?><?php
                    if ($row->reseller == '1') echo $reseller_marker; ?>
                </td>
                <td>
                    <a href="edit/account-owner.php?oid=<?php echo $row->oid; ?>"><bdi><?php echo $row->oname; ?></bdi></a>
                </td>
                <td class="pe-3"><?php

                    if ($total_domains >= 1) { ?>

                        <a href="../domains/index.php?oid=<?php echo $row->oid; ?>&rid=<?php echo $row->rid; ?>&raid=<?php echo $row->raid; ?>"><?php echo number_format($total_domains); ?></a><?php

                    } else {

                        echo '-';

                    } ?>

                </td>
                </tr><?php

            }

        } ?>

        </tbody>
    </table>
    </div><?php

    if ($shown === 0) {

        ob_end_clean();
        echo $layout->emptyState('bi-eye-slash', _('No registrar accounts are in use'), _('Unused registrar accounts are hidden. Choose Show Inactive to see them.'), '', '', '/settings/display/', _('Display Settings'));

    } else {

        ob_end_flush();

    }

} else {

    $result = $pdo->query("
        SELECT id
        FROM registrars
        LIMIT 1")->fetchAll();

    if (!$result) {

        echo $layout->emptyState('bi-building', _('Add a registrar first'), _('Registrar accounts belong to a registrar.'), '/assets/add/registrar.php', _('Add Registrar'));

    } elseif (($rid !== 0 || $raid !== 0 || $oid !== 0) && $pdo->query("SELECT id FROM registrar_accounts LIMIT 1")->fetchColumn()) {

        // Opened from a link that filters the list (such as one registrar's accounts), and nothing matches
        echo $layout->emptyState('bi-search', _('No registrar accounts match'), _('Try changing or clearing the filters.'), '', '', '/assets/registrar-accounts.php', _('Show all registrar accounts'));

    } else {

        echo $layout->emptyState('bi-person-badge', _('No registrar accounts yet'), _('Add the accounts you hold at your registrars.'));

    }

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
</body>
</html>
