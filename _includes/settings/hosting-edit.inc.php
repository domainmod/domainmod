<?php
/**
 * /_includes/settings/hosting-edit.inc.php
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
$page_title = _('Edit Hosting Service');
$breadcrumb = $page_title;
$software_section = "hosting";
$slug = "hosting-edit";
// The domains that use the service, a short table (up to the card's limit) that sorts, opening by domain name
$datatable_class = 'table table-sm table-striped mb-0 domainmod-table-start';
$datatable_options = 'domainmodTable(\'#' . $slug . '-domains\', {
                          "paging": false,
                          "lengthChange": false,
                          "searching": false,
                          "info": false,
                          "autoWidth": false,
                          "ordering": true,
                          "order": [ [ 0, "asc" ] ],
                          "bSortClasses": false,
                          "dom": \'<"top"lif>rt<"bottom"ip><"clear">\'
                      });';
