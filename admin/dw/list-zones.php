<?php
/**
 * /admin/dw/list-zones.php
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
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/dw-list-zones.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);

// The Data Warehouse tables only exist once it has been built.
$dw_check = new DomainMOD\DwZones();
if (!$dw_check->checkForZoneTable()) {

    header("Location: dw.php");
    exit;

}
$pdo = $deeb->cnxx;

// The Data Warehouse page's Servers table links here with ?server=<id> (or all) to choose what to view, then the page
// comes back without it, so Export and the domain links keep working from the session as before
if (isset($_GET['server']) && is_string($_GET['server'])) {

    $dwdisplay = new DomainMOD\DwDisplay();
    $dwdisplay->chooseServer($_GET['server']);
    header("Location: list-zones.php");
    exit;

}

$domain = $_GET['domain'] ?? '';
$domain = is_string($domain) ? $domain : '';
$export_data = (int) ($_GET['export_data'] ?? 0);

// The server chosen on the Data Warehouse page (none yet if this page was opened directly).
$dw_server_id = (int) ($_SESSION['s_dw_server_id'] ?? 0);

if (($_SESSION['s_dw_view_all'] ?? '') == "1") {

    $where_clause = "";
    $where_clause_no_join = "";

} else {

    $where_clause = " AND z.server_id = '" . $dw_server_id . "' ";
    $where_clause_no_join = " AND server_id = '" . $dw_server_id . "' ";
    $where_clause_no_join_first_line = " WHERE server_id = '" . $dw_server_id . "' ";

}

if ($domain != "") {

    $stmt = $pdo->prepare("
        SELECT z.*, s.id AS dw_server_id, s.name AS dw_server_name, s.host AS dw_server_host
        FROM dw_dns_zones AS z, dw_servers AS s
        WHERE z.server_id = s.id
          AND z.domain = :domain" .
          $where_clause . "
        ORDER BY s.name, z.zonefile, z.domain");
    $stmt->bindValue('domain', $domain, PDO::PARAM_STR);
    $stmt->execute();
    $result = $stmt->fetchAll();

} else {

    $result = $pdo->query("
        SELECT z.*, s.id AS dw_server_id, s.name AS dw_server_name, s.host AS dw_server_host
        FROM dw_dns_zones AS z, dw_servers AS s
        WHERE z.server_id = s.id" .
          $where_clause . "
        ORDER BY s.name, z.zonefile, z.domain")->fetchAll();

}

if ($export_data === 1) {

    $export = new DomainMOD\Export();
    $dwdisplay = new DomainMOD\DwDisplay();
    $export_file = $export->openFile(_('dw_dns_zones'), strtotime($time->stamp()));

    $row_contents = array($page_title);
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    if ($domain != "") {

        $stmt = $pdo->prepare("
            SELECT count(*)
            FROM dw_dns_records
            WHERE domain = :domain" .
            $where_clause_no_join);
        $stmt->bindValue('domain', $domain, PDO::PARAM_STR);
        $stmt->execute();
        $total_records_temp = $stmt->fetchColumn();

    } else {

        $total_records_temp = $pdo->query("
            SELECT count(*)
            FROM dw_dns_records" .
            $where_clause_no_join_first_line)->fetchColumn();

    }

    $row_contents = array(
        _('Number of DNS Zones') . ':',
        number_format(count($result))
    );
    $export->writeRow($export_file, $row_contents);

    $row_contents = array(
        _('Number of DNS Records') . ':',
        number_format($total_records_temp)
    );
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    if ($domain != "") {

        $row_contents = array(
            _('Domain Filter') . ':',
            $domain
        );
        $export->writeRow($export_file, $row_contents);

        $export->writeBlankRow($export_file);

    }

    $row_contents = array(
        _('Server Name'),
        _('Host'),
        _('Domain'),
        _('DNS Zone File'),
        _('Original/Primary Zone Source'),
        _('Zone Admin Email'),
        _('Serial'),
        _('Zone Refresh TTL'),
        _('Retry Interval'),
        _('Zone Expiration'),
        _('Minimum Record TTL'),
        _('Authoritative Name Server'),
        _('DNS Record'),
        _('Record TTL'),
        _('Record Class'),
        _('Record Type'),
        _('IP Address'),
        _('Canonical Name'),
        _('Mail Server'),
        _('Mail Server Priority'),
        _('Text Record Data'),
        _('Zone Line #'),
        _('Number of Lines'),
        _('Raw Line Output'),
        _('Inserted (into DW)')
    );
    $export->writeRow($export_file, $row_contents);

    if ($result) {

        foreach ($result as $row_dw_dns_zone_temp) {

            $result_get_records = $dwdisplay->exportRecords($row_dw_dns_zone_temp->dw_server_id,
                $row_dw_dns_zone_temp->domain);

            foreach ($result_get_records as $row_get_records) {

                // The server's name and host were typed into DomainMOD and stored HTML-escaped, so they're decoded,
                // while the records are written as the server sent them
                $row_contents = array(
                    DomainMOD\Export::decodeCell($row_dw_dns_zone_temp->dw_server_name),
                    DomainMOD\Export::decodeCell($row_dw_dns_zone_temp->dw_server_host),
                    $row_get_records->domain,
                    $row_get_records->zonefile,
                    $row_get_records->mname,
                    $row_get_records->rname,
                    $row_get_records->serial,
                    $row_get_records->refresh,
                    $row_get_records->retry,
                    $row_get_records->expire,
                    $row_get_records->minimum,
                    $row_get_records->nsdname,
                    $row_get_records->name,
                    $row_get_records->ttl,
                    $row_get_records->class,
                    $row_get_records->type,
                    $row_get_records->address,
                    $row_get_records->cname,
                    $row_get_records->exchange,
                    $row_get_records->preference,
                    $row_get_records->txtdata,
                    $row_get_records->line,
                    $row_get_records->nlines,
                    $row_get_records->raw,
                    $time->toUserTimezone($row_get_records->insert_time)
                );
                $export->writeRow($export_file, $row_contents);

            }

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
<?php
if (!$result) {

    // Why the list is empty decides what shows: nothing chosen yet, a domain with no match, or none at all
    $dw_view_all = (($_SESSION['s_dw_view_all'] ?? '') == '1');

    if (!$dw_view_all && $dw_server_id === 0) {

        echo $layout->emptyState('bi-database', _('Choose what to view'), _("Choose a server's accounts or DNS zones on the Data Warehouse page."), '', '', '/admin/dw/dw.php', _('Data Warehouse'));

    } elseif ($domain != '' && !$dw_view_all) {

        echo $layout->emptyState('bi-search', _('No DNS zones for this domain on this server'), _('It may be on another server.'), '', '', '/admin/dw/dw.php', _('View all servers'));

    } elseif ($domain != '') {

        echo $layout->emptyState('bi-search', _('No DNS zones for this domain'), _('No DNS zones for this domain were found in the Data Warehouse.'), '', '', '/admin/dw/list-zones.php', _('Show all DNS zones'));

    } elseif (!$dw_view_all) {

        echo $layout->emptyState('bi-hdd-stack', _('No DNS zones on this server'), _('Rebuild the Data Warehouse to import them.'), '', '', '/admin/dw/dw.php', _('Data Warehouse'));

    } else {

        echo $layout->emptyState('bi-hdd-stack', _('No DNS zones in the Data Warehouse'), _('Rebuild the Data Warehouse to import them.'), '', '', '/admin/dw/dw.php', _('Data Warehouse'));

    }

} else {

    // The page's actions, drawn in the page header (see Layout::renderPageActions())
    $layout->addPageAction(_('Export'), 'list-zones.php?export_data=1', 'bi-download');

    $dwdisplay = new DomainMOD\DwDisplay(); ?>

    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(html_entity_decode(strip_tags($page_title), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('Zone'); ?></th>
            <th><?php echo _('Server'); ?></th>
            <th><?php echo _('Records'); ?></th>
        </tr>
        </thead>
        <tbody><?php

        foreach ($result as $row) { ?>

            <tr>
                <td data-order="<?php echo DomainMOD\DwDisplay::escape($row->zonefile); ?>">
                    <?php echo $layout->ltr($row->zonefile); ?>
                    <a class="text-decoration-underline" href="list-accounts.php?domain=<?php echo DomainMOD\DwDisplay::escape(rawurlencode((string) $row->domain)); ?>"><?php echo _('Account'); ?></a>
                </td>
                <td><?php echo DomainMOD\DwDisplay::escape(htmlspecialchars_decode((string) $row->dw_server_name, ENT_QUOTES)); ?></td>
                <td><?php echo $dwdisplay->records($row->id); ?></td>
            </tr><?php

        } ?>

        </tbody>
    </table>
    </div><?php

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
