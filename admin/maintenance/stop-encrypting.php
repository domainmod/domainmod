<?php
/**
 * /admin/maintenance/stop-encrypting.php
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
<?php //@formatter:off
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();
$form = new DomainMOD\Form();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-maintenance-stop-encrypting.inc.php';

/*
 * Stop Encrypting (see DomainMOD\CredentialCleanup::stop()): an administrator who really means to stop encrypting the
 * saved credentials and MFA secrets turns every one back into a plain value while the key is still set, after a red
 * warning and a typed confirmation word. A GET shows the form, and only a POST with a valid CSRF field changes anything.
 * Who may is decided only by the live flags (System::authFlags()), on the GET and again on the POST.
 */
$system->authCheck();
$pdo = $deeb->cnxx;
$flags = $system->authFlags();
if ($flags['admin'] !== 1 || $flags['read_only'] !== 0) {
    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('You are not authorized to perform that action.') . '<BR>';
    header('Location: ' . WEB_ROOT . '/admin/');
    exit;
}

$keys_ready = DomainMOD\KeyState::isReady($pdo);
$demo = defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true;
// TRANSLATORS: the word an administrator types to confirm Stop Encrypting, shown in its label
$confirm_word = _('STOP');

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $csrf = new DomainMOD\Csrf();
    $csrf->check(WEB_ROOT . '/admin/maintenance/stop-encrypting.php');

    // Before the database update, and on the demo, a POST does nothing: the page shows its line, as on a GET
    if ($keys_ready && !$demo) {

        if (!is_string($_POST['confirm'] ?? null) || trim($_POST['confirm']) !== $confirm_word) {

            $form->addFieldError('confirm', sprintf(_('Type %s exactly to stop encrypting.'), $confirm_word));

        } else {

            // One that runs comes back to the page's GET with its result, so a refresh can't send it again
            $run = DomainMOD\CredentialCleanup::stop($pdo, (int) $_SESSION['s_user_id']);
            list($worked, $message) = DomainMOD\CredentialMessages::stopped($run);
            $message_key = $worked ? 's_message_success' : 's_message_danger';
            $message = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
            if ($run['items']) {
                $message .= '<BR>' . implode('<BR>', array_map(function ($item) {
                    return htmlspecialchars(DomainMOD\CredentialCleanup::itemLabel($item), ENT_QUOTES, 'UTF-8');
                }, array_slice($run['items'], 0, 20)));
                $more = count($run['items']) - 20;
                if ($more > 0) $message .= '<BR>' . htmlspecialchars(sprintf(ngettext('And %s more.', 'And %s more.', $more), number_format($more)), ENT_QUOTES, 'UTF-8');
            }
            $_SESSION[$message_key] = ($_SESSION[$message_key] ?? '') . $message . '<BR>';
            header('Location: ' . WEB_ROOT . '/admin/maintenance/stop-encrypting.php');
            exit;

        }

    }

}
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php
if (!$keys_ready) { ?>

    <p><?php echo _('This becomes available after the next database update.'); ?></p><?php

} elseif ($demo) { ?>

    <p><?php echo _("Encryption can't be stopped on the demo."); ?></p><?php

} else {

    ob_start(); ?>
    <div class="domainmod-span-all alert alert-danger d-flex align-items-start gap-2 py-2" id="domainmod-stop-encrypting-warning">
        <i class="bi bi-exclamation-triangle-fill domainmod-message-icon" aria-hidden="true"></i>
        <div class="domainmod-message-text"><?php echo htmlspecialchars(_("Stopping encryption stores every saved credential and MFA secret without encryption again, so the database and every backup taken from now on include them as they are. Use it only if you really mean to stop using the MFA key. Once it's done, the key can be removed from the configuration, and Use This Key Again turns encryption back on while it's still set."), ENT_QUOTES, 'UTF-8'); ?></div>
    </div>
    <div class="domainmod-span-all"><?php
    echo $form->showInputText('confirm', sprintf(_('Type %s to confirm'), htmlspecialchars($confirm_word, ENT_QUOTES, 'UTF-8')), '', '', '50', '', '1', '', '');
    ?>
    </div>
    <div class="domainmod-span-all mb-3"><button type="submit" class="btn btn-danger domainmod-css-button"><?php echo _('Stop Encrypting'); ?></button></div><?php
    $stop_fields = ob_get_clean(); ?>
    <form method="post" class="domainmod-form">
    <?php echo $form->showCsrfField(); ?>
    <?php echo $layout->formSection(_('Stop Encrypting'), 'stop-encrypting', $stop_fields); ?>
    </form><?php

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
</body>
</html>
