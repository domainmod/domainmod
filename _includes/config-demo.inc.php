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
 * demo with another Host header still gets every guard. Other installations leave it out.
 *
 * Until the demo's config.inc.php has the setting, a request for demo.domainmod.org still turns demo mode on, as it
 * always has, so the demo keeps its guards through the release that adds the setting. Remove the host check once the
 * demo has the setting.
 */
if (isset($demo_installation) && $demo_installation === true) {

    define('DEMO_INSTALLATION', true);

} elseif (isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] == 'demo.domainmod.org') {

    define('DEMO_INSTALLATION', true);

} else {

    define('DEMO_INSTALLATION', false);

}
