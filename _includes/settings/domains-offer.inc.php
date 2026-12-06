<?php
/**
 * /_includes/settings/domains-offer.inc.php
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
// The offer form adds an offer, or edits the one its id names (see domains/offer.php)
if ((int) (is_scalar($_REQUEST['id'] ?? null) ? $_REQUEST['id'] : 0) !== 0) {

    $page_title = _('Edit Offer');

} else {

    $page_title = _('Add Offer');

}
$breadcrumb = $page_title;
$software_section = "domains";
$slug = "domains-offer";
?>
