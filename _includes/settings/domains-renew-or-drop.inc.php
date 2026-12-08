<?php
/**
 * /_includes/settings/domains-renew-or-drop.inc.php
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
$page_title = _('Renew or Drop');
$breadcrumb = $page_title;
$software_section = "domains";
$slug = "domains-renew-or-drop";
// The page's table has the dense list style (see css/base.css), as Domain Renewals' does. It opens in the order the page
// draws it (a Drop past its expiry date first, then by expiry date), so its rows have no starting sort. The money columns
// sort by their cells' data-order, with "No rate" last whichever way they're sorted (see
// DomainMOD\RenewOrDropReport::moneyOrder()), as the Domains list sorts its money columns.
$datatable_class = 'table domainmod-dense-table domainmod-table-start';
// The list opens at the user's number of domains per page, and the page-length menu lists that number once,
// in order with the others
$page_length = (int) ($_SESSION['s_number_of_domains'] ?? 0);
if ($page_length < 1) $page_length = 50;
$length_menu = array_unique(array($page_length, 50, 75, 100));
sort($length_menu);
// domains/renew-or-drop.php fills in where the table opens (displayStart), from the row a choice was just made on. Each
// draw adds the shown rows' decision buttons (js/renew-or-drop.js, which the page loads after the footer).
$datatable_start = 0;
$datatable_options_for = function ($start) use ($slug, $page_length, $length_menu) {
    return 'domainmodTable(\'#' . $slug . '\', {
                          "paging": true,
                          "lengthChange": true,
                          "pageLength": ' . $page_length . ',
                          "lengthMenu": [ ' . implode(', ', $length_menu) . ', -1 ],
                          "displayStart": ' . (int) $start . ',
                          "searching": true,
                          "info": true,
                          "autoWidth": true,
                          "bAutoWidth": false,
                          "columnDefs": [ {
                                           type: "domainmod-in-group",
                                           targets:   ".domainmod-col-amount"
                                           } ],
                          "ordering": true,
                          "order": [],
                          "orderDescReverse": false,
                          "bSortClasses": false,
                          "dom": \'<"top"lif>r<"domainmod-list-scroll"t><"bottom"ip><"clear">\',
                          "drawCallback": function () {
                            // Each row\'s decision buttons, drawn when the row is shown (see js/renew-or-drop.js)
                            domainmodRenewOrDropButtons(this.api());
                          }
                      })';
};
$datatable_options = $datatable_options_for($datatable_start) . ';';
