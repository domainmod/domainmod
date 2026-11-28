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

    $mfa_key_state = DomainMOD\SecretKey::state($mfa_key_counts);
    $mfa_key_advice = array_map(function ($line) {
        return '<p>' . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '</p>';
    }, DomainMOD\SecretKey::countLines($mfa_key_counts));
    if ($mfa_key_state === 'missing') {
        $mfa_key_advice[] = '<p>' . htmlspecialchars(DomainMOD\SecretKey::missingMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
    }

    $mfa_key_can_change = $auth_flags['read_only'] === 0 && DEMO_INSTALLATION == false;
    if ($mfa_key_state === 'none' && $mfa_key_can_change) {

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

            $mfa_key_advice[] = '<p>' . htmlspecialchars(_("Set an MFA key so DomainMOD can encrypt each user's MFA secret, ideally before anyone turns on MFA."), ENT_QUOTES, 'UTF-8') . '</p>'
                . '<form method="post" action="">' . (new DomainMOD\Csrf())->field()
                . '<input type="hidden" name="mfa_key_show" value="1">'
                . '<button type="submit" class="btn btn-sm btn-outline-secondary">' . htmlspecialchars(_('Show a New Key'), ENT_QUOTES, 'UTF-8') . '</button>'
                . '</form>';

        }

    }

    $mfa_key_status = DomainMOD\SecretKey::statusHtml($mfa_key_counts);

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
    } ?>
</div>

<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/copy-command.js'); ?>"></script>
</body>
</html>
