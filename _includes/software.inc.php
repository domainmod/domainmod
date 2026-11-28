<?php
/**
 * /_includes/software.inc.php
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
const SOFTWARE_TITLE = 'DomainMOD';
const SOFTWARE_VERSION = '4.27.0';
define('WEB_ROOT', $web_root);
define('DB_HOSTNAME', $dbhostname);
define('DB_NAME', $dbname);
define('DB_USERNAME', $dbusername);
define('DB_PASSWORD', $dbpassword);
// Optional database TLS settings (see config.SAMPLE.inc.php); older config files don't have them. A missing mode means
// 'auto'; any other unrecognised value is refused when connecting, rather than quietly weakening what was asked for
define('DB_SSL_MODE', isset($dbsslmode) ? strtolower(trim((string) $dbsslmode)) : 'auto');
define('DB_SSL_CA', $dbsslca ?? '');
// Optional Task Scheduler key (see config.SAMPLE.inc.php). Older config files don't have one.
define('CRON_KEY', isset($cron_key) ? trim((string) $cron_key) : '');
// Optional installation type for the Upgrade page (see config.SAMPLE.inc.php). Older config files don't have one.
define('INSTALL_TYPE', isset($install_type) ? strtolower(trim((string) $install_type)) : '');
// Optional key that encrypts two-factor sign-in secrets (see config.SAMPLE.inc.php). Older config files don't have one.
define('SECRET_KEY', isset($secret_key) ? trim((string) $secret_key) : '');
// Optional previous key, kept while values encrypted with it are still read (see config.SAMPLE.inc.php). Older config
// files don't have one.
define('PREVIOUS_SECRET_KEY', isset($previous_secret_key) ? trim((string) $previous_secret_key) : '');
