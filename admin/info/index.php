<?php
/**
 * /admin/info/index.php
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
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-info.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$pdo = $deeb->cnxx;

/*
 * The MFA Key row (see DomainMOD\SecretKey and .data/plans/MFA-SECRET-KEY-PLAN.local.md): the key's status and a link to
 * Administration -> MFA Key, which shows the details and how to set one. It's shown only while the database has this
 * user as an administrator (System::authFlags(), not the session's cached flag), once the database has MFA.
 */
$auth_flags = $system->authFlags();
$mfa_key_row = null;
if ($auth_flags['admin'] === 1) {

    try {
        $mfa_key_version = (string) $pdo->query("
            SELECT db_version
            FROM settings")->fetchColumn();
        // From the credential encryption on, the status covers the saved credentials too (see
        // DomainMOD\SecretKey::overallStatusHtml())
        $mfa_key_counts = DomainMOD\TwoFactor::isAvailable($mfa_key_version) ? DomainMOD\SecretKey::counts($pdo) : null;
        $mfa_key_status = $mfa_key_counts === null ? null : DomainMOD\SecretKey::overallStatusHtml($pdo, $mfa_key_counts);
    } catch (Throwable $e) {
        $mfa_key_status = htmlspecialchars(_("Couldn't be checked"), ENT_QUOTES, 'UTF-8');
    }

    if ($mfa_key_status !== null) {
        $mfa_key_row = array(_('MFA Key'), $mfa_key_status,
            sprintf(_('%sAdministration -> MFA Key%s shows the MFA key\'s details.'), '<a href="' . WEB_ROOT . '/admin/mfa-key/">', '</a>'));
    }

}
// Restores are off while temp/ isn't writable, which administrators are told here (see _includes/restore-gate.inc.php)
domainmod_restore_warn_admin();
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<!body class="hold-transition skin-red sidebar-mini">
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>

<?php
$connection_status = $deeb->getConnectionStatus();
if ($connection_status === 'encrypted (certificate checked)') {
    $connection_text = _('Encrypted (certificate checked)');
} elseif ($connection_status === 'encrypted (certificate not checked)') {
    $connection_text = _('Encrypted (certificate not checked)');
} else {
    $connection_text = _('Not encrypted');
}
// A connection to the same machine doesn't cross the network, so it doesn't need the advice
$connection_is_local = in_array(strtolower(DB_HOSTNAME), array('localhost', '127.0.0.1', '::1'), true);
// The config line is left-to-right code, so it's isolated (as Layout::ltr() does) and kept on one line, which keeps it
// readable in a right-to-left language.
$connection_advice = ($connection_status !== 'encrypted (certificate checked)' && !$connection_is_local)
    ? sprintf(_('This connection isn\'t protected from an attacker on the network. If your database is on a different server, add %s to config.inc.php to encrypt the connection and check the server\'s certificate.'), '<bdi dir="ltr" class="text-nowrap"><code>$dbsslmode = \'verify\';</code></bdi>')
      . ' ' . sprintf(_('See %sEncrypted Database Connections%s in the User Guide.'), '<a target="_blank" href="https://domainmod.org/docs/userguide/database-encryption/">', '</a>')
    : '';

// PHP's time zone data older than DomainMOD expects can put times in some regions an hour off. A PHP that reads the
// system's data reports '0.system' and isn't warned about, so the advice only covers PHP's own copy. The versions and
// the extension's name are left-to-right code, so they're isolated, as in the connection advice above.
$timezone_advice = DomainMOD\Time::isTzdbOutdated()
    ? sprintf(_('This server\'s time zone data (%1$s) is older than %2$s expects (%3$s), so times in some regions may be off. To fix it, update PHP or add the latest %4$s extension.'),
        $layout->ltr(timezone_version_get()), SOFTWARE_TITLE, $layout->ltr(DomainMOD\Time::MIN_TZDB_VERSION),
        '<bdi dir="ltr"><code>timezonedb</code></bdi>')
    : '';

// The system details, in the same grouped list as the requirements below them: each group's rows show a name and its
// value. Values come from the server, so they're escaped, apart from the version's emphasis and the advice's code.
// Left-to-right values (versions, addresses, paths, and the MySQL mode) are isolated with Layout::ltr(), so in a
// right-to-left language they keep their own order, rather than reading as "(4.25.0) 4.25.0". The version row builds
// the same <bdi> by hand to keep its emphasis. The connection status is translated text, so it isn't isolated.
$esc = function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };

// The Remote IP Address comes from an outside service (ipify), so it's looked up only when asked: Look up posts to
// remote-ip.php in place with htmx, and the address replaces the button. Without JavaScript, remote-ip.php comes back
// here with the answer, shown once. The wrapper takes focus back and is read out when the answer arrives. The button is
// a form, which can't go inside a span, so the wrapper and the row's value are divs (the row's fourth item, below). The
// wrapper is an inline block, so the spinner after it stays beside the button.
if (isset($_SESSION['s_remote_ip_lookup'])) {
    $remote_ip_value = $_SESSION['s_remote_ip_lookup'] !== '' ? $layout->ltr($_SESSION['s_remote_ip_lookup']) : $esc(_('Unknown'));
    unset($_SESSION['s_remote_ip_lookup']);
} else {
    $remote_ip_value = '<div id="domainmod-remote-ip" class="d-inline-block" tabindex="-1" data-domainmod-focus data-domainmod-refocus>'
        . $layout->htmxTaskButton('remote-ip.php', _('Look up'), '#domainmod-remote-ip', 'innerHTML',
            'domainmod-remote-ip-working', ' class="btn btn-sm btn-outline-secondary domainmod-css-button"', array(), 'bi-search')
        . '</div>' . $layout->htmxSpinner('domainmod-remote-ip-working');
}
$domainmod_rows = array(
    array(_('Version'), '<bdi dir="ltr">' . $esc(SOFTWARE_VERSION) . ' (<em>' . $esc($_SESSION['s_system_db_version']) . '</em>)</bdi>'));
if ($mfa_key_row !== null) $domainmod_rows[] = $mfa_key_row;

/*
 * Where outbound requests may go (see DomainMOD\OutboundGuard and config.SAMPLE.inc.php): the mode, and with private
 * hosts blocked, how many exceptions each feature has, plus how many blocked ranges are set (never the hosts or ranges
 * themselves). The notes say why when a setting can't be used, when this server can't make guarded requests, and when
 * the SMTP server is still saved in the old form. The settings' names are left-to-right code, so they're isolated.
 */
$outbound = DomainMOD\OutboundGuard::settings();
$code = function ($text) { return '<bdi dir="ltr"><code>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</code></bdi>'; };
$outbound_notes = array();
if (!$outbound['mode_recognized']) {
    $outbound_notes[] = sprintf(_("The %s value in config.inc.php wasn't recognized, so private hosts are blocked. Use 'allow' or 'block'."), $code('$private_hosts'));
}
if (!$outbound['exceptions_valid']) {
    $outbound_notes[] = sprintf(_("The %s value in config.inc.php isn't in the expected shape, so no exception applies. See config.SAMPLE.inc.php for an example."), $code('$private_host_exceptions'));
}
if ($outbound['ranges_error'] !== '') {
    $outbound_notes[] = sprintf(_("The %s value in config.inc.php can't be read, so every request %s makes itself fails until it's fixed. It has to be a list of IPv4 or IPv6 ranges, such as %s."), $code('$blocked_ranges'), SOFTWARE_TITLE, $code("array('203.0.113.0/24')"));
}
if (DomainMOD\OutboundGuard::curlTooOld()) {
    $outbound_notes[] = sprintf(_("This server's libcurl is older than version %s, so the requests %s checks through it fail: RDAP lookups, Data Warehouse builds, single sign-on, and, with private hosts blocked or blocked ranges set, its requests to the hosts in its code. Update libcurl."), $layout->ltr('7.59'), SOFTWARE_TITLE);
}
if (!DomainMOD\OutboundGuard::streamSocketsAvailable()) {
    $outbound_notes[] = sprintf(_("PHP's %s function is disabled on this server, so email can't be sent through an SMTP server that uses TLS or SSL."), $code('stream_socket_client()'));
}
$outbound_failure = DomainMOD\OutboundGuard::lastLocalFailure();
if ($outbound_failure !== null) {
    $outbound_when = (new DomainMOD\Time())->toUserTimezone(gmdate('Y-m-d H:i:s', $outbound_failure['time']), 'Y-m-d H:i');
    if ($outbound_failure['cause'] === 'pin_mismatch') {
        $outbound_notes[] = sprintf(_("On %s, a request was stopped because the address cURL connected to wasn't one %s had checked."), $layout->ltr($outbound_when), SOFTWARE_TITLE);
    } else {
        $outbound_notes[] = sprintf(_("On %s, a request was stopped because cURL refused the %s option it needs."), $layout->ltr($outbound_when), $code($outbound_failure['option']));
    }
}
try {
    $outbound_smtp_server = (string) $pdo->query("
        SELECT smtp_server
        FROM settings
        ORDER BY id
        LIMIT 1")->fetchColumn();
} catch (Throwable $e) {
    $outbound_smtp_server = '';
}
if (DomainMOD\Smtp::isOldForm($outbound_smtp_server)) {
    $outbound_notes[] = _('The SMTP server is saved as a list, or with a protocol or port in it. Change it to a single host name or IP address in Administration -> System Settings.');
}
$domainmod_rows[] = array(_('Outbound Requests'),
    $esc($outbound['mode'] === 'block' ? _('Private Hosts Blocked') : _('Private Hosts Allowed')), implode(' ', $outbound_notes));
if ($outbound['mode'] === 'block') {
    $domainmod_rows[] = array(_('SMTP Exceptions'), $layout->ltr(number_format(count($outbound['exceptions']['smtp']))));
    $domainmod_rows[] = array(_('Data Warehouse Exceptions'), $layout->ltr(number_format(count($outbound['exceptions']['dw']))));
    $domainmod_rows[] = array(_('Single Sign-On Exceptions'), $layout->ltr(number_format(count($outbound['exceptions']['sso']))));
    $domainmod_rows[] = array(_('For Sale Publishing Exceptions'), $layout->ltr(number_format(count($outbound['exceptions']['publish']))));
}
$domainmod_rows[] = array(_('Blocked Ranges'), $layout->ltr(number_format(count($outbound['ranges']))));
$info_groups = array(
    array(SOFTWARE_TITLE, $domainmod_rows),
    array(_('Web Server'), array(
        array(_('Local IP Address'), $layout->ltr($_SERVER['SERVER_ADDR'] ?? '')),
        array(_('Remote IP Address'), $remote_ip_value, '', true),
        array(_('Web Server OS'), $layout->ltr(php_uname())),
        array(_('Web Server Software'), $layout->ltr($_SERVER['SERVER_SOFTWARE'] ?? '')))),
    array('PHP', array(
        array(_('PHP Version'), $layout->ltr(phpversion())),
        array(_('PHP Time Zone Database'), $layout->ltr(timezone_version_get()), $timezone_advice),
        array(_('PHP Error Log Location'), $layout->ltr(ini_get('error_log'))))),
    array(_('Database'), array(
        array(_('MySQL Version'), $layout->ltr($pdo->query('select version()')->fetchColumn())),
        array(_('MySQL Mode'), $layout->ltr($pdo->query('select @@sql_mode')->fetchColumn())),
        array(_('Database Connection'), $esc($connection_text), $connection_advice))));
?>
<div class="domainmod-requirements domainmod-system-info">
    <div class="domainmod-requirements-list"><?php
    foreach ($info_groups as $group_index => $group) {
        list($group_label, $rows) = $group; ?>
        <div class="domainmod-requirements-group" id="domainmod-system-info-<?php echo $group_index; ?>"><?php echo $esc($group_label); ?></div>
        <ul class="domainmod-requirements-rows" aria-labelledby="domainmod-system-info-<?php echo $group_index; ?>"><?php
        foreach ($rows as $row) { ?>
            <li>
                <div>
                    <span class="domainmod-requirements-name"><?php echo $esc($row[0]); ?><span class="visually-hidden">:</span></span>
                    <?php $value_tag = !empty($row[3]) ? 'div' : 'span'; ?>
                    <<?php echo $value_tag; ?> class="domainmod-system-info-value"><?php echo $row[1]; ?></<?php echo $value_tag; ?>><?php
                    if (!empty($row[2])) { ?>
                    <span class="domainmod-requirements-fix"><?php echo $row[2]; ?></span><?php
                    } ?>
                </div>
            </li><?php
        } ?>
        </ul><?php
    } ?>
    </div>
</div>
<h2 class="h5 mt-4 mb-3"><?php echo _('Software Requirements'); ?></h2>
<?php echo $system->requirementsChecklist(); ?>

<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
