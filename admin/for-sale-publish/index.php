<?php
/**
 * /admin/for-sale-publish/index.php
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
$form = new DomainMOD\Form();
$time = new DomainMOD\Time();
$log = new DomainMOD\Log('/admin/for-sale-publish/index.php');

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-for-sale-publish.inc.php';

header('Cache-Control: no-store');

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
// The live roles (System::authFlags()), never the session's cached flags, for viewing and for each Save and confirm
$auth_flags = $system->authFlags();
$system->checkAdminUser($auth_flags['admin']);
$pdo = $deeb->cnxx;

/*
 * Administration -> For Sale Publishing (see DomainMOD\ForSalePublish): where the For Sale page is uploaded, over SFTP or
 * FTPS, with the password or private key saved like every other credential. Save and Confirm This Key are POSTs with
 * the session's token (checked by debug.inc.php), and the read-only and demo checks come before anything is written.
 * Test Connection (test.php) and Publish Now (publish.php) are their own POST handlers.
 */
$available = DomainMOD\ForSalePublish::isAvailable($pdo);
$row = $available ? DomainMOD\ForSalePublish::row($pdo) : null;
$r = $row ?? array('enabled' => 0, 'protocol' => 'sftp', 'host' => '', 'port' => 22, 'username' => '', 'auth' => 'password',
    'password' => '', 'private_key' => '', 'host_key' => '', 'pending_host_key' => '', 'pending_revision' => 0,
    'remote_path' => '', 'replace_existing' => 0, 'destination_revision' => 0, 'attempt_revision' => 0, 'last_time' => '1970-01-01 00:00:00',
    'last_outcome' => '', 'last_error' => '', 'last_published' => '1970-01-01 00:00:00');
$action = is_string($_POST['publish_action'] ?? null) ? $_POST['publish_action'] : '';
$posted = $_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save';

// A field's posted text, or the stored value when the form wasn't posted
$field = function ($name, $stored = '') use ($posted) {
    if (!$posted) return (string) $stored;
    return is_string($_POST['new_' . $name] ?? null) ? trim($_POST['new_' . $name]) : '';
};
$flag = function ($name, $stored = 0) use ($posted) {
    if (!$posted) return (int) $stored;
    return (int) ($_POST['new_' . $name] ?? 0) === 1 ? 1 : 0;
};

$new_enabled = $flag('enabled', $r['enabled']);
$new_protocol = $field('protocol', $r['protocol']);
$new_host = $field('host', $r['host']);
$new_port = $field('port', $row ? (int) $r['port'] : '');
$new_username = $field('username', $r['username']);
$new_auth = $field('auth', $r['auth']);
$new_remote_path = $field('remote_path', $r['remote_path']);
$new_replace_existing = $flag('replace_existing', $r['replace_existing']);
$new_password_remove = $posted && (int) ($_POST['new_password_remove'] ?? 0) === 1;
$new_private_key_remove = $posted && (int) ($_POST['new_private_key_remove'] ?? 0) === 1;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, array('save', 'confirm_key'), true)) {

    $system->readOnlyCheck(WEB_ROOT . '/admin/for-sale-publish/');
    if (DEMO_INSTALLATION == true || !$available) {
        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
        header('Location: ' . WEB_ROOT . '/admin/for-sale-publish/');
        exit;
    }

    // The acting administrator, checked again on locked rows before anything is written (save() and confirmKey() check
    // again inside their own transactions), and in the same transaction the task's row (added back when it's missing,
    // so its lock can always be taken)
    $pdo->beginTransaction();
    try {
        $actor_problem = DomainMOD\ForSalePublish::actorProblem($pdo, $_SESSION);
        $publish_task_id = $actor_problem === '' ? DomainMOD\ForSalePublish::ensureTaskId($pdo) : 0;
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if ($actor_problem !== '') {
        $_SESSION['s_message_danger'] .= htmlspecialchars($actor_problem, ENT_QUOTES, 'UTF-8') . '<BR>';
        header('Location: ' . WEB_ROOT . '/admin/for-sale-publish/');
        exit;
    }

    // Settings never change while a publish or a test holds the task's lock (it's let go of when the request ends), so a
    // run always finishes with the settings it started with
    if ($publish_task_id === 0 || !(new DomainMOD\Scheduler())->getTaskLock($publish_task_id)) {
        $_SESSION['s_message_danger'] .= htmlspecialchars(_('The For Sale page is being published or tested. Please try again once it finishes.'), ENT_QUOTES, 'UTF-8') . '<BR>';
        header('Location: ' . WEB_ROOT . '/admin/for-sale-publish/');
        exit;
    }

    if ($action === 'confirm_key') {

        $problem = DomainMOD\ForSalePublish::confirmKey($pdo, is_string($_POST['fingerprint'] ?? null) ? $_POST['fingerprint'] : '', $time->stamp(), $_SESSION);
        if ($problem === '') {
            $_SESSION['s_message_success'] .= _("The server's host key was confirmed.") . '<BR>';
        } else {
            $_SESSION['s_message_danger'] .= htmlspecialchars($problem, ENT_QUOTES, 'UTF-8') . '<BR>';
        }
        header('Location: ' . WEB_ROOT . '/admin/for-sale-publish/');
        exit;

    }

    // ===== Save =====
    $checked = DomainMOD\ForSalePublish::validate(array('enabled' => $new_enabled, 'protocol' => $new_protocol, 'host' => $new_host,
        'port' => $new_port, 'username' => $new_username, 'auth' => $new_auth,
        'password' => is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '',
        'private_key' => is_string($_POST['new_private_key'] ?? null) ? $_POST['new_private_key'] : '',
        'remote_path' => $new_remote_path, 'replace_existing' => $new_replace_existing), $row);
    foreach ($checked['errors'] as $name => $message) $form->addFieldError($name, $message);
    if ($checked['page_error'] !== '') $_SESSION['s_message_danger'] .= htmlspecialchars($checked['page_error'], ENT_QUOTES, 'UTF-8') . '<BR>';

    if (!$checked['errors'] && $checked['page_error'] === '') {

        try {
            $saved = DomainMOD\ForSalePublish::save($pdo, $checked['values'], $new_password_remove, $new_private_key_remove, $time->stamp(),
                $_SESSION, is_string($_POST['new_read'] ?? null) ? $_POST['new_read'] : '');
        } catch (Throwable $e) {
            $log->critical('Unable to save the For Sale publishing settings', array('Error' => get_class($e)));
            throw $e;
        }
        foreach ($saved['errors'] as $name => $message) $form->addFieldError($name, $message);
        if ($saved['problem'] !== '') $_SESSION['s_message_danger'] .= htmlspecialchars($saved['problem'], ENT_QUOTES, 'UTF-8') . '<BR>';
        // Settings that changed after the form was shown open again with what's saved now, so a second Save can't put
        // the form's older values back
        if ($saved['changed']) {
            $_SESSION['s_message_danger'] .= htmlspecialchars(_('The settings changed after this page was opened, so nothing was saved. Check them and save again.'), ENT_QUOTES, 'UTF-8') . '<BR>';
            header('Location: ' . WEB_ROOT . '/admin/for-sale-publish/');
            exit;
        }

        if ($saved['saved']) {
            $_SESSION['s_message_success'] .= _('The For Sale publishing settings were saved.') . '<BR>';
            if ($checked['warning'] !== '') $_SESSION['s_message_warning'] .= htmlspecialchars($checked['warning'], ENT_QUOTES, 'UTF-8') . '<BR>';
            if (!empty($saved['replace_cleared'])) {
                $_SESSION['s_message_warning'] .= htmlspecialchars(_('Replace the Existing File was turned off, since the server, the sign-in, or the remote file changed. Tick it again and save if you mean to replace the file there.'), ENT_QUOTES, 'UTF-8') . '<BR>';
            }
            header('Location: ' . WEB_ROOT . '/admin/for-sale-publish/');
            exit;
        }

    }

    $new_protocol = $checked['values']['protocol'];
    $new_auth = $checked['values']['auth'];

}

// ===== What the page shows =====
$can_change = $auth_flags['read_only'] === 0 && DEMO_INSTALLATION == false;
$problems = array();
$facts = array();
$pending_key = '';
if ($available && $row) {
    $password_state = DomainMOD\ForSalePublish::secret($row, 'password');
    $key_state = DomainMOD\ForSalePublish::secret($row, 'private_key');
    $used_state = DomainMOD\ForSalePublish::secretColumn($row) === 'private_key' ? $key_state : $password_state;
    if ($used_state->isUnreadable()) {
        $problems[] = array(_("The saved password or private key can't be read"), DomainMOD\ForSalePublish::errorText('unreadable'));
    }
    if ((int) $row['enabled'] === 1 && DomainMOD\ForSalePublish::setupProblem($row) === 'host_key_new') {
        $problems[] = array(_('Publishing is waiting for the host key'), DomainMOD\ForSalePublish::errorText('host_key_new'));
    }
    // Publishing that's on, with its task turned off in the Task Scheduler, uploads nothing on its own
    $task_active = $pdo->query("
        SELECT active
        FROM scheduler
        WHERE slug = '" . DomainMOD\ForSalePublish::TASK_SLUG . "'")->fetchColumn();
    if ((int) $row['enabled'] === 1 && $task_active !== false && (int) $task_active !== 1) {
        $problems[] = array(_('The publishing task is turned off'), _("Publish Automatically is on, but the Publish the For Sale Page task is turned off in the Task Scheduler, so nothing is uploaded until it's turned on. Publish Now still works."));
    }
    if ((string) $row['last_outcome'] === DomainMOD\ForSalePublish::FAILED) {
        $problems[] = array(_("The last publish didn't work"), DomainMOD\ForSalePublish::lastResultText($row));
    }
    if ((string) $row['pending_host_key'] !== '' && (int) $row['pending_revision'] === (int) $row['destination_revision']
        && !hash_equals((string) $row['host_key'], (string) $row['pending_host_key'])) {
        $pending_key = (string) $row['pending_host_key'];
    }

    $facts[] = array('label' => _('Publish Automatically'), 'value' => (int) $row['enabled'] === 1 ? _('On') : _('Off'));
    if (DomainMOD\ForSalePublish::isSftp($row['protocol'])) {
        $facts[] = array('label' => _('Confirmed Host Key'), 'value' => (string) $row['host_key'] !== '' ? (string) $row['host_key'] : _('Not confirmed yet'),
            'ltr' => (string) $row['host_key'] !== '');
    }
    if (!DomainMOD\Time::isUnset($row['last_time'])) {
        $facts[] = array('label' => _('Last Run'), 'value' => $time->toUserTimezone($row['last_time'], 'Y-m-d H:i'), 'ltr' => true);
        $facts[] = array('label' => _('Last Result'), 'value' => DomainMOD\ForSalePublish::lastResultText($row));
    }
    if (!DomainMOD\Time::isUnset($row['last_published'])) {
        $facts[] = array('label' => _('Last Published'), 'value' => $time->toUserTimezone($row['last_published'], 'Y-m-d H:i'), 'ltr' => true);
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
if (!$available) {

    echo '<p>' . htmlspecialchars(DomainMOD\ForSalePublish::unavailableMessage(), ENT_QUOTES, 'UTF-8') . '</p>';

} else {

    if (DEMO_INSTALLATION == true) echo $system->showMessageInfo(htmlspecialchars(DomainMOD\ForSalePublish::errorText('demo'), ENT_QUOTES, 'UTF-8'));
    foreach ($problems as list($headline, $summary)) echo $system->showProblem($headline, $summary);

    echo '<p>' . htmlspecialchars(_("Upload the For Sale page to your own website over SFTP or FTPS, whenever it changes. It's the same page Download Page gives on Domains for Sale, and only the one file you name here is ever written."), ENT_QUOTES, 'UTF-8') . '</p>';
    echo '<p>' . htmlspecialchars(_("For safety, use a sign-in that can only write to the page's folder, such as an SFTP or FTP account limited to that folder. The server's own permissions are the real limit on what any account can change."), ENT_QUOTES, 'UTF-8') . '</p>';

    if ($facts) echo $layout->factList($facts);

    // A host key Test Connection found, waiting to be compared and confirmed
    if ($pending_key !== '') {
        echo '<div class="alert alert-warning">';
        echo '<p class="mb-2">' . htmlspecialchars((string) $row['host_key'] === '' ? _("Test Connection found this host key. Compare it with the fingerprint your host gives you before you confirm it.")
            : _("Test Connection found a different host key. Confirm it only if you expected the server's key to change."), ENT_QUOTES, 'UTF-8') . '</p>';
        echo '<p class="mb-2">' . $layout->ltr($pending_key) . '</p>';
        if ($can_change) echo $layout->postButton(WEB_ROOT . '/admin/for-sale-publish/', _('Confirm This Key'), 'primary', '',
            array('publish_action' => 'confirm_key', 'fingerprint' => $pending_key));
        echo '</div>';
    }

    // Test Connection and Publish Now, for the saved settings, with their results shown here
    if ($can_change && $row) { ?>
    <div id="domainmod-publish-result" data-domainmod-focus></div>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2"><?php
        echo $layout->htmxTaskButton('test.php', _('Test Connection'), '#domainmod-publish-result', 'innerHTML', 'domainmod-publish-working-1', ' class="btn btn-outline-secondary" aria-describedby="domainmod-publish-help"');
        echo $layout->htmxSpinner('domainmod-publish-working-1');
        echo $layout->htmxTaskButton('publish.php', _('Publish Now'), '#domainmod-publish-result', 'innerHTML', 'domainmod-publish-working-2', ' class="btn btn-outline-secondary" aria-describedby="domainmod-publish-help"');
        echo $layout->htmxSpinner('domainmod-publish-working-2'); ?>
    </div>
    <p id="domainmod-publish-help" class="text-body-secondary small mb-4"><?php echo htmlspecialchars(_('Test Connection and Publish Now use the saved settings, so save any changes below first.'), ENT_QUOTES, 'UTF-8'); ?></p><?php
    }

    echo $form->showFormTop('');
    echo $form->showInputHidden('publish_action', 'save');
    // What the form was first shown with, so a save can tell the settings changed since (ForSalePublish::save()): a form
    // shown again after a refused save keeps the mark it was sent with, since it still holds the values typed into it
    $read_mark = $posted && is_string($_POST['new_read'] ?? null) ? $_POST['new_read'] : DomainMOD\ForSalePublish::readMark($row);
    echo $form->showInputHidden('new_read', $read_mark);

    ob_start();
    echo $form->showDropdownTop('new_protocol', _('Protocol'), '', '', '');
    echo $form->showDropdownOption('sftp', _('SFTP'), $new_protocol);
    echo $form->showDropdownOption('ftps', _('FTPS, Explicit TLS'), $new_protocol);
    echo $form->showDropdownOption('ftps_implicit', _('FTPS, Implicit TLS'), $new_protocol);
    echo $form->showDropdownBottom('', 'new_protocol');
    echo $form->showInputText('new_host', _('Host'), _("The server's host name or IP address. For FTPS, use the name on the server's certificate, such as your web host's server name, since the certificate must be from a trusted authority and match this name."), $new_host, (string) DomainMOD\ForSalePublish::MAX_HOST, '', '', '', '', '', 'ltr');
    echo $form->showInputText('new_port', _('Port'), _('Leave this empty for the usual port: 22 for SFTP, 21 for FTPS with explicit TLS, or 990 with implicit TLS.'), (string) $new_port, '5', '', '', '', '', '', 'ltr');
    echo $form->showInputText('new_username', _('Username') . ' (' . DomainMOD\ForSalePublish::MAX_USERNAME . ')', '', $new_username, (string) DomainMOD\ForSalePublish::MAX_USERNAME, '', '', '', '', '', 'ltr');
    echo $layout->formSection(_('Server'), 'server', ob_get_clean());

    ob_start();
    echo $form->showRadioTop(_('Sign In With'), _('A private key works with SFTP only.'), '<div class="domainmod-span-all">');
    echo $form->showRadioOption('new_auth', 'password', _('Password'), $new_auth, '', '');
    echo $form->showRadioOption('new_auth', 'key', _('Private Key'), $new_auth, '', '');
    echo $form->showRadioBottom('</div>');
    echo $form->showSavedPassword('new_password', _('Password'), (string) $r['password'] !== '', (string) DomainMOD\ForSalePublish::MAX_PASSWORD,
        $new_password_remove, _('Enter it again whenever the protocol, host, or port changes.'), isset($password_state) && $password_state->isUnreadable());
    $key_note = _('Paste a private key without a passphrase, in OpenSSH, PuTTY, or PEM format. Enter it again whenever the protocol, host, or port changes.');
    if ((string) $r['private_key'] !== '') {
        $key_note .= ' ' . _('Leave this empty to keep the saved value.');
        if (isset($key_state) && $key_state->isUnreadable()) $key_note .= ' ' . DomainMOD\Form::unreadableNote();
    }
    echo $form->showInputTextarea('new_private_key', _('Private Key'), htmlspecialchars($key_note, ENT_QUOTES, 'UTF-8'), '', '', '<div class="domainmod-span-all">', '</div>', '', 'ltr');
    if ((string) $r['private_key'] !== '') {
        echo $form->showCheckbox('new_private_key_remove', '1', _('Remove the saved private key'), '', $new_private_key_remove ? '1' : '', '<div class="domainmod-span-all">', '</div>');
    }
    echo $layout->formSection(_('Sign-In'), 'sign-in', ob_get_clean());

    ob_start();
    echo $form->showInputText('new_remote_path', _('Remote File'), _('The full path of the page as this sign-in sees it on the server, such as /home/me/public_html/domains.html, or /public_html/domains.html for an account limited to its own folder. Only this file is ever written, and its folder must already exist.'), $new_remote_path, (string) DomainMOD\ForSalePublish::MAX_PATH, '', '', '<div class="domainmod-span-all">', '</div>', '', 'ltr');
    echo $form->showCheckbox('new_replace_existing', '1', _('Replace the Existing File'), _("Tick this to replace a file that's already at that path but isn't the For Sale page, such as one you uploaded yourself. It clears itself after the next upload, or when a save changes the server, the sign-in, or the remote file."), $new_replace_existing ? '1' : '', '<div class="domainmod-span-all">', '</div>');
    echo $layout->formSection(_('Remote File'), 'remote-file', ob_get_clean());

    ob_start();
    echo $form->showSwitch(_('Publish Automatically'), _('The Publish the For Sale Page task uploads the page after any change, on its schedule in the Task Scheduler (every 10 minutes unless you change it). Publish Now always uploads it.'), 'new_enabled', $new_enabled, '<div class="domainmod-span-all mb-3">', '</div>');
    echo $layout->formSection(_('Publishing'), 'publishing', ob_get_clean());

    if ($can_change) { ?>
    <div class="d-flex flex-wrap gap-2">
        <button type="submit" class="btn btn-danger"><?php echo _('Save'); ?></button>
    </div><?php
    }
    echo $form->showFormBottom('');

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
