<?php
/**
 * /_includes/settings/domains-ledger.inc.php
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
// The Profit and Loss entry form adds an entry, edits the one its id names, or records a renewal offer (see
// domains/ledger.php)
if (is_string($_REQUEST['renewal'] ?? null)) {

    $page_title = _('Record a Renewal');

} elseif ((int) (is_scalar($_REQUEST['id'] ?? null) ? $_REQUEST['id'] : 0) !== 0) {

    $page_title = _('Edit Entry');

} else {

    $page_title = _('Add Entry');

}
$breadcrumb = $page_title;
$software_section = "domains";
$slug = "domains-ledger";
?>
