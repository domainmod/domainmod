<?php
/**
 * /settings/toggles/inactive-assets/index.php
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
require_once __DIR__ . '/../../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$system = new DomainMOD\System();

require_once DIR_INC . '/head.inc.php';

$system->authCheck();
$csrf = new DomainMOD\Csrf();
// It has no page of its own, so an old Hide or Show Inactive link (a GET) lands back on the list it came from (the page
// last drawn), unchanged, as a refused request does
$csrf->checkPost($_SESSION['s_redirect'] ?? WEB_ROOT . '/');

/*
 * A button goes back to the list it was on: each posts its list's address, since the page last drawn in the session can
 * be another tab's, and it's kept to a path in this installation (see DomainMOD\System::readOnlyTarget()). A button
 * drawn before 5.01.0 posts none, so it goes back to the page last drawn, as before.
 */
$return = is_string($_POST['return'] ?? null) ? $_POST['return'] : '';
$back = $return !== '' ? $system->readOnlyTarget($return) : ($_SESSION['s_redirect'] ?? WEB_ROOT . '/');

// The state the button asks for, rather than a flip of whatever the session holds, so a Hide Inactive button on a list
// opened before another tab's change still hides
$display_inactive = $_POST['display_inactive'] ?? '';
if ($display_inactive === '0' || $display_inactive === '1') $_SESSION['s_display_inactive_assets'] = $display_inactive;

header('Location: ' . $back);
exit;
