<?php
/**
 * /admin/mfa-key/index.php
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
$time = new DomainMOD\Time();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-mfa-key.inc.php';

// A new MFA key can be shown on this page, so no copy of it is ever cached
header('Cache-Control: no-store');

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$pdo = $deeb->cnxx;

/*
 * The MFA key's status and how to set one (see DomainMOD\SecretKey and .data/plans/MFA-SECRET-KEY-PLAN.local.md), only
 * while the database has this user as an administrator (System::authFlags(), not the session's cached flag), so an
 * administrator demoted in another session sees neither the key ID nor the counts. The counts are read once the
 * database has MFA. With no key yet, Show a New Key (a POST with the session's token, checked by debug.inc.php) shows a
 * freshly made key, never saved, only to an administrator who isn't read-only, never on the demo, and only over HTTPS,
 * judged with the Full DomainMOD URL as the database has it now. A POST that doesn't qualify (such as a stale tab after
 * a key was set) shows the status only.
 */
$auth_flags = $system->authFlags();
$system->checkAdminUser($auth_flags['admin']);

$mfa_key_advice = array();
/*
 * The saved credentials' encryption (see DomainMOD\KeyState, DomainMOD\CredentialCleanup, and
 * .data/plans/CREDENTIAL-ENCRYPTION-PLAN.local.md): a configured key this installation has never used is recorded as the
 * key in use, then, once the database has the key's columns, how many values each key opens, when the previous key can
 * come out of the configuration, and the keys this installation has used. $keys_status is the full "No key yet" or "Key
 * missing" check (credentials included), which decides Show a New Key.
 */
$keys_lines = array();
$keys_history = array();
$keys_time = function ($stored) use ($time) {
    try {
        return $time->toUserTimezone($stored, 'Y-m-d H:i');
    } catch (Exception $e) {
        return (string) $stored;
    }
};
$keys_status = 'none';
try {
    if (DEMO_INSTALLATION == false && $auth_flags['read_only'] === 0) DomainMOD\KeyState::settle($pdo);
    DomainMOD\KeyState::forget();
    // (a schema that couldn't be read throws, since it could hide encrypted credentials, see DomainMOD\KeyState::status())
    $keys_status = DomainMOD\KeyState::status($pdo);
    // (a restore's saved key state that can't be read keeps every save refused, so it's said first, see DomainMOD\KeyState)
    if ($keys_status === 'pending') {
        $keys_lines[] = !empty(DomainMOD\KeyState::peek($pdo)['saved_unreadable'])
            ? _("The installation's encryption key settings, saved in the temp folder before a restore, can't be read, so credentials can't be saved until they're put back. Make sure the web server can read the temp folder's restore.keys.php file, then open this page again.")
            : _("The installation's encryption key settings, saved before a restore, couldn't be put back into the database yet, so credentials can't be saved until they are. Check the server's error log for the database error, then open this page again.");
    }
    if (DomainMOD\KeyState::isReady($pdo)) {
        $keys_counts = DomainMOD\CredentialCleanup::counts($pdo);
        $keys_lines = array_merge($keys_lines, DomainMOD\CredentialCleanup::countLines($keys_counts['credentials'], _('Saved credentials')));
        $keys_lines = array_merge($keys_lines, DomainMOD\CredentialCleanup::countLines($keys_counts['mfa'], _('MFA secrets')));
        if ($keys_lines === array()) $keys_lines[] = _('No saved credentials or MFA secrets are stored yet.');
        if (DomainMOD\SecretKey::isSet(DomainMOD\SecretBox::previousKey())) {
            $keys_left = $keys_counts['credentials']['previous'] + $keys_counts['mfa']['previous']
                + DomainMOD\CredentialCleanup::unreadableCount($keys_counts['credentials']) + DomainMOD\CredentialCleanup::unreadableCount($keys_counts['mfa'])
                + $keys_counts['credentials']['damaged'] + $keys_counts['mfa']['damaged'];
            $keys_lines[] = $keys_left === 0
                ? _("No stored value needs the previous key now, and none is unreadable or damaged, so after taking a new backup, the previous key can come out of the configuration. Keep a copy of it, labelled with its key ID, for as long as you keep backups taken before this point.")
                : _("Keep the previous key in the configuration for now: some stored values still need it, can't be read, or are damaged. Run Encrypt Saved Credentials on Administration -> Cleanup once every process uses the new key, then check this page again.");
        }
        $keys_state = DomainMOD\KeyState::peek($pdo);
        foreach ($keys_state['history']['keys'] as $keys_entry) {
            // TRANSLATORS: A key's role in the MFA Key page's key history table, on its own in a table cell.
            $keys_role = hash_equals($keys_state['current'], $keys_entry['fp']) ? _('in use')
                // TRANSLATORS: A key's role in the MFA Key page's key history table, on its own in a table cell.
                : ($keys_entry['stopped'] ? _('encryption stopped with it')
                    // TRANSLATORS: A key's role in the MFA Key page's key history table, on its own in a table cell.
                    : ($keys_entry['imported'] ? _('from a restored backup')
                        // TRANSLATORS: A key's role in the MFA Key page's key history table, on its own in a table cell.
                        : _('used before')));
            // Stored in UTC, and shown in the user's time zone (a time that can't be read is shown as stored)
            $keys_history[] = array($keys_entry['id'], $keys_role, $keys_time($keys_entry['from']), $keys_time($keys_entry['to']));
        }
    }
} catch (Throwable $e) {
    $keys_lines = array(_("The saved credentials couldn't be checked."));
    // (so Show a New Key isn't offered from a check that failed)
    $keys_status = 'unknown';
}
try {
    $mfa_settings = $pdo->query("
        SELECT db_version, full_url
        FROM settings")->fetch(PDO::FETCH_ASSOC);
    $mfa_key_counts = is_array($mfa_settings) && DomainMOD\TwoFactor::isAvailable((string) $mfa_settings['db_version'])
        ? DomainMOD\SecretKey::counts($pdo) : null;
    $mfa_key_failed = false;
} catch (Throwable $e) {
    $mfa_settings = false;
    $mfa_key_counts = null;
    $mfa_key_failed = true;
}

if ($mfa_key_failed) {

    $mfa_key_status = htmlspecialchars(_("Couldn't be checked"), ENT_QUOTES, 'UTF-8');

} elseif ($mfa_key_counts === null) {

    // A database waiting for its upgrade has no MFA yet, so it's never queried
    $mfa_key_status = htmlspecialchars(_('MFA will be available once the database has been upgraded.'), ENT_QUOTES, 'UTF-8');

} else {

    // The full check (see $keys_status), so a key is never offered while saved credentials are encrypted
    $mfa_key_state = $keys_status === 'missing' ? 'missing' : DomainMOD\SecretKey::state($mfa_key_counts);
    $mfa_key_advice = array_map(function ($line) {
        return '<p>' . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '</p>';
    }, DomainMOD\SecretKey::countLines($mfa_key_counts, null, $keys_status));
    if ($mfa_key_state === 'missing') {
        $mfa_key_advice[] = '<p>' . htmlspecialchars(DomainMOD\KeyState::isReady($pdo) ? DomainMOD\SecretKey::credentialsMissingMessage($pdo)
            : DomainMOD\SecretKey::missingMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
    }

    $mfa_key_can_change = $auth_flags['read_only'] === 0 && DEMO_INSTALLATION == false;
    if ($mfa_key_state === 'none' && $keys_status === 'none' && $mfa_key_can_change) {

        $mfa_key_docker = (new DomainMOD\InstallType())->detect(INSTALL_TYPE)['type'] === 'docker';
        $mfa_key_guide = new DomainMOD\UpgradeGuide();
        if (!DomainMOD\SecretKey::canShow($mfa_settings['full_url'] ?? '')) {

            // Over plain HTTP: the command that makes a key on the server, and how to get one made here
            $mfa_key_advice[] = DomainMOD\SecretKey::setupHtml('page', $mfa_key_docker, null, $mfa_key_guide)
                . '<p>' . htmlspecialchars(_('To have a key made for you, open this page over HTTPS.'), ENT_QUOTES, 'UTF-8') . '</p>';

        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['mfa_key_show'] ?? '') === '1') {

            $mfa_key_advice[] = '<p>' . htmlspecialchars(_('Use this key only if no MFA key has been set since you opened this page.'), ENT_QUOTES, 'UTF-8') . '</p>'
                . DomainMOD\SecretKey::setupHtml('page', $mfa_key_docker, DomainMOD\SecretKey::suggest(), $mfa_key_guide);

        } else {

            $mfa_key_advice[] = '<p>' . htmlspecialchars(_("Set an MFA key so DomainMOD can encrypt each user's MFA secret and every saved credential, ideally before anyone turns on MFA or saves a credential."), ENT_QUOTES, 'UTF-8') . '</p>'
                . '<form method="post" action="">' . (new DomainMOD\Csrf())->field()
                . '<input type="hidden" name="mfa_key_show" value="1">'
                . '<button type="submit" class="btn btn-sm btn-outline-secondary">' . htmlspecialchars(_('Show a New Key'), ENT_QUOTES, 'UTF-8') . '</button>'
                . '</form>';

        }

    }

    // (a key state check that fails, here or above, shows as not checked rather than stopping the page)
    try {
        $mfa_key_status = $keys_status === 'unknown' ? htmlspecialchars(_("Couldn't be checked"), ENT_QUOTES, 'UTF-8')
            : DomainMOD\SecretKey::overallStatusHtml($pdo, $mfa_key_counts);
    } catch (Throwable $e) {
        $mfa_key_status = htmlspecialchars(_("Couldn't be checked"), ENT_QUOTES, 'UTF-8');
    }

}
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
<div class="domainmod-mfa-key-page">
    <dl class="domainmod-facts"><dt><?php echo _('Status'); ?></dt><dd><?php echo $mfa_key_status; ?></dd></dl><?php
    if ($mfa_key_advice !== array()) { // Paragraphs, a form, and copyable blocks (see DomainMOD\SecretKey::setupHtml()) ?>
    <div class="domainmod-mfa-key"><?php echo implode('', $mfa_key_advice); ?></div><?php
    }
    // The saved credentials' encryption: the counts, the previous key's retirement, and the keys used (ids only)
    if ($keys_lines !== array()) { ?>
    <h2 class="h5 mt-4"><?php echo _('Saved Credentials'); ?></h2><?php
        foreach ($keys_lines as $keys_line) { ?>
    <p><?php echo htmlspecialchars($keys_line, ENT_QUOTES, 'UTF-8'); ?></p><?php
        }
        echo '<p>' . sprintf(htmlspecialchars(_('%sAdministration -> Cleanup%s has Encrypt Saved Credentials, Use This Key Again, and Stop Encrypting.'), ENT_QUOTES, 'UTF-8'),
            '<a href="' . htmlspecialchars(WEB_ROOT . '/admin/maintenance/', ENT_QUOTES, 'UTF-8') . '">', '</a>') . '</p>';
    }
    if ($keys_history !== array()) { ?>
    <h2 class="h5 mt-4"><?php echo _('Keys Used'); ?></h2>
    <div class="table-responsive"><table class="table table-sm"><thead><tr><th><?php echo _('Key ID'); ?></th><th><?php echo _('Status'); ?></th><th><?php echo _('From'); ?></th><th><?php echo _('Until'); ?></th></tr></thead><tbody><?php
        foreach ($keys_history as list($keys_id, $keys_role, $keys_from, $keys_to)) { ?>
    <tr><td><?php echo $layout->ltr($keys_id); ?></td><td><?php echo htmlspecialchars($keys_role, ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo $keys_from === '' ? '' : $layout->ltr($keys_from); ?></td><td><?php echo $keys_to === '' ? '' : $layout->ltr($keys_to); ?></td></tr><?php
        } ?>
    </tbody></table></div><?php
    } ?>
</div>
<p class="text-body-secondary small mt-3 mb-0"><?php
// TRANSLATORS: The two %s wrap the link to the Encrypting Saved Credentials section of the User Guide and must stay.
echo sprintf(htmlspecialchars(_('See %sEncrypting Saved Credentials%s in the User Guide for how the MFA key is used.'), ENT_QUOTES, 'UTF-8'), '<a target="_blank" href="https://domainmod.org/docs/userguide/security/#encrypting-saved-credentials">', '</a>'); ?></p>

<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/copy-command.js'); ?>"></script>
</body>
</html>
