<?php
/**
 * /_includes/settings/assets-registrars.inc.php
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
$page_title = _('Domain Registrars');
$breadcrumb = $page_title;
$software_section = "assets";
$slug = "assets-registrars";
// The table has the dense list style (see css/base.css), the sample for the asset tables (Greg's choice, 2026-11-27):
// every column in a box that scrolls sideways, so it doesn't use Responsive, and DataTables puts just the table in a
// box of its own (js/datatables.js). The last column, Options, holds only links, so it can't be sorted.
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
                                           orderable: false,
                                           targets:   -1
                                           } ],
                          "ordering": true,
                          "order": [[ 0, "asc" ]],
                          "bSortClasses": false,
                          "dom": \'<"top"lif>r<"domainmod-list-scroll"t><"bottom"ip><"clear">\'
                      });';
