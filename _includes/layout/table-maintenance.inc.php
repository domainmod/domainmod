<?php
/**
 * /_includes/layout/table-maintenance.inc.php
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
// Missing fees no longer have a banner on every page (Greg's choice, 2026-11-27): domains, SSL certificates, and hosting
// services without a fee stay in their lists, with "No fee" and a line under the totals, and the Dashboard and the fees
// reports' Missing Fees sections say what's missing, where administrators can set the missing fees to 0
if (DEBUG_MODE == 1) {

    $message = _('Debugging mode is currently enabled.') . " <a href=\"" . $web_root . "/admin/debug-log/\">" . _('View Debug Log') . "</a><BR><BR>";

    $_SESSION['s_is_admin'] = $_SESSION['s_is_admin'] ?? 0;
    if ($_SESSION['s_is_admin'] == 1) {

        $message .= sprintf(_('You can disable debugging mode in %sSettings%s.'), " <a href='" . $web_root . "/admin/settings/'>", "</a>");


    } else {

        $message .= sprintf(_('Please contact your %s administrator to disable debugging'), SOFTWARE_TITLE);

    }

    echo $system->showDebugTable($message);

}
