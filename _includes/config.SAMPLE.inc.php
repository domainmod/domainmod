<?php
/**
 * /_includes/config.SAMPLE.inc.php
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
// Path Settings
$web_root = '/dm'; // don't include trailing slash (if you're installing in the root just leave this blank)

// Database Settings
$dbhostname = 'localhost';
$dbname = 'db_name';
$dbusername = 'db_username';
$dbpassword = 'dbPassword123';

// Encrypted Database Connections (optional)
// By default DomainMOD connects as before, and only uses an encrypted connection if the database server requires
// one. That encrypted connection doesn't check the server's certificate, so it doesn't protect you from an attacker
// on the network. If your database is on a different server, set $dbsslmode to 'verify' to always encrypt the
// connection and check the server's certificate. 'off' never encrypts the connection.
// $dbsslmode = 'auto'; // auto, verify, or off
// $dbsslca = '/path/to/ca.pem'; // for 'verify': the CA that signed the server's certificate (default: the system's trusted CAs)

// Task Scheduler Key (optional)
// By default cron.php runs whenever its URL is opened, which is how many installations schedule it. If you set a key,
// cron.php only runs from the command line (php cron.php) or from a URL that includes the key, such as
// https://example.com/cron.php?key=YourKeyHere. Use a long random value, and update your scheduled job to match.
// $cron_key = '';

// MFA Key (optional, but recommended: set it when you install, before anyone turns on MFA or saves a credential)
// If you set a key, DomainMOD encrypts each user's MFA secret and every saved credential (registrar and SSL provider
// account passwords, API keys, API secrets, and Account IDs, the Data Warehouse servers' API tokens and remote access
// keys, the SMTP password, the single sign-on client secret, each notification channel's secrets, and the For Sale
// publishing password and private key) with it, so a copy of the database (such as a backup) doesn't give them away.
// Values saved before the key was set are encrypted by the System Cleanup task once a day, or right away with
// Administration -> Cleanup -> Encrypt Saved Credentials, so backups taken before then still include them unencrypted.
// Use a long random value, such as the output of `openssl rand -hex 32` or
// `php -r 'echo bin2hex(random_bytes(32)), "\n";'`, and keep it safe with your other settings: the key isn't in
// DomainMOD's backups. If the key is lost, the saved credentials have to be entered again, and users with MFA on need a
// recovery code or an administrator's reset to sign in, so use the same value when you move or restore your
// installation. Administration -> MFA Key shows whether a key is set and its key ID, and can make one for you over
// HTTPS.
// $secret_key = '';

// Previous MFA Key (optional, only while changing the key)
// To change the key, put the old one here and the new one in $secret_key. DomainMOD then reads values encrypted with
// either, and Encrypt Saved Credentials (or the daily System Cleanup) encrypts them again with the new one. Keep a copy
// of the old key, labelled with its key ID, for as long as you keep backups taken while it was in use, and remove it
// from here only once Administration -> MFA Key says it can come out.
// $previous_secret_key = '';

// Installation Type (optional)
// The Upgrade page (Administration -> Upgrade) works out how DomainMOD was installed, so it can show the right upgrade
// steps. If it gets it wrong, set it here: docker, git, zip, or softaculous.
// $install_type = 'zip';

// Trusted Reverse Proxies (optional)
// Behind a reverse proxy, every visitor seems to come from the proxy's own address, so the Sign-in Log shows that address
// and the sign-in limits can't tell visitors apart. List the proxies' own addresses here, separated by commas (CIDR
// ranges such as 172.18.0.0/24 are allowed), and DomainMOD reads the visitor's address from the X-Forwarded-For header
// those proxies add. Each listed proxy must add the address it received the request from to the end of that header (as
// nginx's $proxy_add_x_forwarded_for, Caddy, and Traefik do), never pass on the header it received unchanged. List only
// the proxies that forward requests to DomainMOD, never a whole private range that your visitors also use, since a
// visitor at a listed address could then write any address they like.
// $trusted_proxies = '172.18.0.2, 192.0.2.10';

// Outbound Requests (optional)
// DomainMOD's lookups and the hosts an administrator enters never connect to cloud metadata (169.254.169.254) or the
// other link-local and special-use addresses. By default ('allow'), the hosts an administrator enters (Data Warehouse servers, the SMTP server, the single sign-on
// provider, and the For Sale publishing server) may also be on a private or loopback address, such as a WHM server on
// your LAN or a mail relay on the same server. Set $private_hosts to 'block' to allow only public addresses for every outbound request, and only the usual
// ports for those four features (2087, 2086, or 443 for the Data Warehouse, 25, 465, 587, or 2525 for SMTP, 443 for
// single sign-on, and 22, 21, or 990 for For Sale publishing). With 'block', $private_host_exceptions lists exact
// host:port pairs that are allowed anyway, each feature in its own list, and an exception's host may be on a private address. $blocked_ranges lists more address
// ranges that no request DomainMOD makes itself may reach, in either mode. If DomainMOD can't read $blocked_ranges,
// every request it makes itself fails until it's fixed, and System Information says why.
// $private_hosts = 'allow'; // allow (the default, also when it's empty) or block (any other value counts as block)
// $private_host_exceptions = array('smtp' => array('relay.internal:587'), 'dw' => array(), 'sso' => array(), 'publish' => array());
// $blocked_ranges = array('203.0.113.0/24');
