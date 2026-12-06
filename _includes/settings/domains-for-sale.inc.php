<?php
/**
 * /_includes/settings/domains-for-sale.inc.php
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
$page_title = _('Domains for Sale');
$breadcrumb = $page_title;
$software_section = "domains";
$slug = "domains-for-sale";
// The page's own table has the dense list style (see css/base.css), as the other lists do: every column in a box that
// scrolls sideways, and DataTables puts just the table in a box of its own (js/datatables.js). The prices and offers
// sort by their cells' data-order (see domains/for-sale.php): the money columns as the Domains list sorts them, with
// "No rate" last whichever way they're sorted (see DomainMOD\DomainInvesting::priceOrder()), and the offer count by
// number. Rows that tie stay in domain order both ways, as they do on the Domains list.
$datatable_class = 'table domainmod-dense-table domainmod-table-start';
$datatable_options = 'domainmodTable(\'#' . $slug . '\', {
                          "paging": true,
                          "lengthChange": true,
                          "lengthMenu": [ 25, 50, 75, 100, -1 ],
                          "searching": true,
                          "info": true,
                          "autoWidth": true,
                          "bAutoWidth": false,
                          "columnDefs": [ {
                                           type: "domainmod-in-group",
                                           targets:   ".domainmod-col-amount"
                                           } ],
                          "ordering": true,
                          "order": [[ 0, "asc" ]],
                          "orderDescReverse": false,
                          "bSortClasses": false,
                          "dom": \'<"top"lif>r<"domainmod-list-scroll"t><"bottom"ip><"clear">\'
                      });';
