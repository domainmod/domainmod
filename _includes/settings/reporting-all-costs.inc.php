<?php
/**
 * /_includes/settings/reporting-all-costs.inc.php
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
// $cost_grouping is the report's grouping (DomainMOD\CombinedCostReport::grouping()), set by the page before this file
$page_title = $cost_grouping['title'];
$breadcrumb = $page_title;
$report_name = $cost_grouping['name'];
$software_section = "reporting";
$slug = "reporting-all-costs";
$report_filename = 'costs.php';
$datatable_class = 'table table-striped dt-responsive cell-border compact domainmod-table-start';
// The columns a narrow screen keeps: the group's (for Month, its year and month) and the total, which is the one before
// the last (By Year follows it in Month, and "% of Total" in the others, which goes into the details row on a phone)
if ($cost_grouping['key'] === 'month') {
    $first_columns = '[ 1, 2 ]';
    $total_column = '-2';
    // Every month in the range, in order, with each year's total on its first row
    $datatable_paging = '"paging": false,
                          "lengthChange": true,
                          "lengthMenu": [ 25, 50, 75, 100, -1 ],
                          "searching": false,
                          "info": false,
                          "ordering": false,';
} else {
    $first_columns = '1';
    $total_column = '-2';
    // The list opens at the user's number of domains per page, and the page-length menu lists that number once,
    // in order with the others
    $page_length = (int) ($_SESSION['s_number_of_domains'] ?? 0);
    if ($page_length < 1) $page_length = 50;
    $length_menu = array_unique(array($page_length, 50, 75, 100));
    sort($length_menu);
    $datatable_paging = '"paging": true,
                          "lengthChange": true,
                          "pageLength": ' . $page_length . ',
                          "lengthMenu": [ ' . implode(', ', $length_menu) . ', -1 ],
                          "searching": true,
                          "info": true,
                          "ordering": true,';
}
$datatable_options = 'domainmodTable(\'#' . $slug . '\', {
                          ' . $datatable_paging . '
                          "autoWidth": true,
                          "bAutoWidth": false,
                          "responsive": {
                               details: {
                                         type: "column"
                                        }
                                        },
                          "columnDefs": [ {
                                           className: "control",
                                           orderable: false,
                                           targets:   0
                                           },
                                           {
                                           responsivePriority: 1,
                                           targets: ' . $first_columns . '
                                           },
                                           {
                                           responsivePriority: 2,
                                           targets: ' . $total_column . '
                                           } ],
                          "order": [[ 1, "asc" ]],
                          "bSortClasses": false,
                          "dom": \'<"top"lif>rt<"bottom"ip><"clear">\'
                      });';
