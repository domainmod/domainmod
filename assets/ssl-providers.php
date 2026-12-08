<?php
/**
 * /assets/ssl-providers.php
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
require_once DIR_INC . '/settings/assets-ssl-providers.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$export_data = (int) ($_GET['export_data'] ?? 0);

$result = $pdo->query("
    SELECT id, `name`, url, notes, creation_type_id, created_by, insert_time, update_time
    FROM ssl_providers
    ORDER BY name ASC")->fetchAll();

if ($export_data === 1) {

    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export_file = $export->openFile(_('ssl_provider_list'), strtotime($time->stamp()));

    $row_contents = array($page_title);
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    $row_contents = array(
        _('Status'),
        _('SSL Provider'),
        _('Accounts'),
        _('SSL Certs'),
        _('Default SSL Provider') . '?',
        _('URL'),
        _('Notes'),
        _('Creation Type'),
        _('Created By'),
        _('Inserted'),
        _('Updated')
    );
    $export->writeRow($export_file, $row_contents);

    if ($result) {

        foreach ($result as $row) {

            $total_accounts = $pdo->query("
                SELECT count(*)
                FROM ssl_accounts
                WHERE ssl_provider_id = '" . $row->id . "'")->fetchColumn();

            $total_certs = $pdo->query("
                SELECT count(*)
                FROM ssl_certs
                WHERE active != '0'
                  AND ssl_provider_id = '" . $row->id . "'")->fetchColumn();

            if ($row->id == $_SESSION['s_default_ssl_provider']) {

                $is_default = '1';

            } else {

                $is_default = '0';

            }

            if ($total_certs >= 1) {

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
                $row->name,
                $total_accounts,
                $total_certs,
                $is_default,
                $row->url,
                $row->notes,
                $creation_type,
                $created_by,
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
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<p class="domainmod-intro"><?php echo sprintf(_('Below is a list of all the %s that have been added to %s.'), _('SSL Certificate Providers'), SOFTWARE_TITLE); ?></p>
<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
$layout->setPageAddAction(_('Add SSL Provider'), 'add/ssl-provider.php');
$layout->addPageAction(_('Export'), 'ssl-providers.php?export_data=1', 'bi-download');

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

    // The default (see Settings, User Defaults) is marked with the icon for what it applies to, as on Account Owners.
    // Its tooltip and screen reader text say exactly what it's the default for.
    // Each icon's wrapper holds a space before it, which keeps the hidden text apart from the name when the list is
    // searched or sorted. As an inline block, the wrapper doesn't show that space.
    $default_marker = '<span class="d-inline-block ms-2"> ' . $layout->statusBadge(htmlspecialchars(_('Default for new SSL provider accounts'), ENT_QUOTES, 'UTF-8'), _('Default for new SSL provider accounts'), 'warning', 'bi-lock') . '</span>';

    // The rows are buffered, so if every one is hidden as unused, the empty table gives way to an empty state
    $shown = 0;
    ob_start(); ?>
    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('SSL Providers'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('Provider'); ?></th>
            <th><?php echo _('Accounts'); ?></th>
            <th><?php echo _('Certs'); ?></th>
            <th><?php echo _('Options'); ?></th>
        </tr>
        </thead>

        <tbody><?php

        foreach ($result as $row) {

            $total_accounts = $pdo->query("
                SELECT count(*)
                FROM ssl_accounts
                WHERE ssl_provider_id = '" . $row->id . "'")->fetchColumn();

            $total_certs = $pdo->query("
                SELECT count(*)
                FROM ssl_certs
                WHERE active != '0'
                  AND ssl_provider_id = '" . $row->id . "'")->fetchColumn();

            if ($total_certs >= 1 || $_SESSION['s_display_inactive_assets'] == '1') {

                $shown++; ?>

                <tr>
                <td>
                    <a href="edit/ssl-provider.php?sslpid=<?php echo $row->id; ?>"><bdi><?php echo $row->name; ?></bdi></a><?php if ($_SESSION['s_default_ssl_provider'] == $row->id) echo $default_marker; ?>
                </td>
                <td><?php

                    if ($total_accounts >= 1) { ?>

                        <a href="ssl-accounts.php?sslpid=<?php echo $row->id; ?>"><?php echo number_format($total_accounts); ?></a><?php

                    } else {

                        echo '-';

                    } ?>

                </td>
                <td><?php

                    if ($total_certs >= 1) { ?>

                        <a href="../ssl/index.php?sslpid=<?php echo $row->id; ?>"><?php echo number_format($total_certs); ?></a><?php

                    } else {

                        echo '-';

                    } ?>

                </td>
                <td>
                    <a href="ssl-provider-fees.php?sslpid=<?php echo $row->id; ?>"><?php echo _('Fees'); ?></a><?php if ($row->url != '') { ?><a class="ms-2" target="_blank" rel="noopener" href="<?php echo $row->url; ?>" data-bs-toggle="tooltip" data-bs-title="<?php echo htmlspecialchars(_('Website'), ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i><span class="visually-hidden"><?php echo _('Website'); ?></span></a><?php } ?>
                </td>
                </tr><?php

            }

        } ?>

        </tbody>
    </table>
    </div><?php

    if ($shown === 0) {

        ob_end_clean();
        echo $layout->emptyState('bi-eye-slash', _('No SSL providers are in use'), _('Unused SSL providers are hidden. Choose Show Inactive to see them.'), '', '', '/settings/display/', _('Display Settings'));

    } else {

        ob_end_flush();

    }

} else {

    echo $layout->emptyState('bi-lock', _('No SSL providers yet'), _('Add the companies you buy SSL certificates from.'));

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
</body>
</html>
