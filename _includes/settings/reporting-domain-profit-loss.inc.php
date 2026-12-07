<?php
/**
 * /_includes/settings/reporting-domain-profit-loss.inc.php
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
// $pl_request is the report's state (DomainMOD\ProfitLossReport::request()), set by the page before this file
$page_title = _('Profit and Loss');
$breadcrumb = $page_title;
$report_name = _('Profit and Loss');
$software_section = "reporting";
$slug = "reporting-domain-profit-loss";
$report_filename = 'profit-loss.php';
$datatable_class = 'table domainmod-dense-table domainmod-table-start';
// The tables have the dense list style (see css/base.css). By Domain is paged on the server (js/server-list.js, with
// its settings in the table's data-domainmod-list attribute), the over-time table always shows every period in date
// order on one page, and a grouped view's table lists every group, sortable, at the user's number of rows per page.
if ($pl_request['view'] === 'domain') {
    $datatable_options = 'domainmodServerList(\'#' . $slug . '\');';
} elseif (DomainMOD\ProfitLossReport::isOverTime($pl_request['view'])) {
    $datatable_options = 'domainmodTable(\'#' . $slug . '\', {
                          "paging": false,
                          "searching": false,
                          "info": false,
                          "ordering": false,
                          "autoWidth": true,
                          "bAutoWidth": false,
                          "bSortClasses": false,
                          "dom": \'<"top"lif>r<"domainmod-list-scroll"t><"bottom"ip><"clear">\'
                      });';
} else {
    // The list opens at the user's number of domains per page, and the page-length menu lists that number once, in
    // order with the others
    $page_length = (int) ($_SESSION['s_number_of_domains'] ?? 0);
    if ($page_length < 1) $page_length = 50;
    $length_menu = array_unique(array($page_length, 50, 75, 100));
    sort($length_menu);
    $datatable_options = 'domainmodTable(\'#' . $slug . '\', {
                          "paging": true,
                          "lengthChange": true,
                          "pageLength": ' . $page_length . ',
                          "lengthMenu": [ ' . implode(', ', $length_menu) . ', -1 ],
                          "searching": true,
                          "info": true,
                          "ordering": true,
                          "autoWidth": true,
                          "bAutoWidth": false,
                          "order": [[ 0, "asc" ]],
                          "bSortClasses": false,
                          "dom": \'<"top"lif>r<"domainmod-list-scroll"t><"bottom"ip><"clear">\'
                      });';
}
