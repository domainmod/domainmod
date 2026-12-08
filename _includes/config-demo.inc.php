<?php
/**
 * /_includes/config-demo.inc.php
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
/*
 * Demo mode (DEMO_INSTALLATION) turns on the guards that keep the public demo usable for everyone. It's set by the
 * demo's own config.inc.php ($demo_installation = true;), which a request can't change, so a request that reaches the
 * demo with any Host header gets every guard, and a host name alone never turns them on. Other installations leave it
 * out.
 */
if (isset($demo_installation) && $demo_installation === true) {

    define('DEMO_INSTALLATION', true);

} else {

    define('DEMO_INSTALLATION', false);

}
