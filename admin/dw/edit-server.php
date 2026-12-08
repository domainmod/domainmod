<?php
/**
 * /admin/dw/edit-server.php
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
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/dw-edit-server.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$dwsid = (int) ($_GET['dwsid'] ?? 0);
// A refused user goes back to this page, since the Referer can be missing or another site's
if ($_SERVER['REQUEST_METHOD'] == 'POST') $system->readOnlyCheck(WEB_ROOT . '/admin/dw/edit-server.php?dwsid=' . $dwsid); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

$new_name = isset($_POST['new_name']) ? $sanitize->text($_POST['new_name']) : '';
$new_host = isset($_POST['new_host']) ? $sanitize->text($_POST['new_host']) : '';
$new_host_text = is_string($_POST['new_host'] ?? null) ? $_POST['new_host'] : '';
// https in any case, or http, saved in lowercase (see DomainMOD\DwBuild::protocolFor())
$new_protocol = is_string($_POST['new_protocol'] ?? null) ? strtolower($_POST['new_protocol']) : '';
// The port as typed, checked as text, and shown again as typed after a failed save
$new_port_text = is_scalar($_POST['new_port'] ?? null) ? (string) $_POST['new_port'] : '';
$new_port = (int) (DomainMOD\OutboundGuard::portFromText($new_port_text) ?? 0);
$new_username = isset($_POST['new_username']) ? $sanitize->text($_POST['new_username']) : '';
$new_api_token = isset($_POST['new_api_token']) ? $sanitize->text($_POST['new_api_token']) : '';
$new_hash = isset($_POST['new_hash']) ? $sanitize->text($_POST['new_hash']) : '';
// A typed value wins over its Remove box, so the box only counts when nothing is typed (and a form shown again
// after a failed save doesn't tick it under a value that has to be typed again)
$new_api_token_remove = (int) ($_POST['new_api_token_remove'] ?? 0) === 1 && $new_api_token === '';
$new_hash_remove = (int) ($_POST['new_hash_remove'] ?? 0) === 1 && $new_hash === '';
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']): '';
$new_dwsid = (int) ($_POST['new_dwsid'] ?? 0);
// an unticked checkbox isn't posted, so a missing value means certificate checks are off
$new_verify_ssl = (int) ($_POST['new_verify_ssl'] ?? 0) === 1 ? 1 : 0;

if ($del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the edit page, so the POST never draws it
    $edit_page = WEB_ROOT . '/admin/dw/edit-server.php?dwsid=' . $dwsid;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    $stmt = $pdo->prepare("
        SELECT `name`, `host`
        FROM dw_servers
        WHERE id = :dwsid");
    $stmt->bindValue('dwsid', $dwsid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $new_name = $result->name;
        $new_host = $result->host;

    }

    $stmt = $pdo->prepare("
        DELETE FROM dw_accounts
        WHERE server_id = :dwsid");
    $stmt->bindValue('dwsid', $dwsid, PDO::PARAM_INT);
    $stmt->execute();

    $stmt = $pdo->prepare("
        DELETE FROM dw_dns_records
        WHERE server_id = :dwsid");
    $stmt->bindValue('dwsid', $dwsid, PDO::PARAM_INT);
    $stmt->execute();

    $stmt = $pdo->prepare("
        DELETE FROM dw_dns_zones
        WHERE server_id = :dwsid");
    $stmt->bindValue('dwsid', $dwsid, PDO::PARAM_INT);
    $stmt->execute();

    $stmt = $pdo->prepare("
        DELETE FROM dw_servers
        WHERE id = :dwsid");
    $stmt->bindValue('dwsid', $dwsid, PDO::PARAM_INT);
    $stmt->execute();

    $dwstats = new DomainMOD\DwStats();
    $dwstats->updateDwTotalsTable();

    $_SESSION['s_message_success'] .= sprintf(_('Server %s (%s) deleted'), $new_name, $new_host) . '<BR>';

    header("Location: servers.php");
    exit;

}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    /*
     * The host and port are checked before the save starts (see DomainMOD\OutboundGuard::saveCheck()), on the raw
     * submitted text, so a port of 2087.5 isn't read as 2087, and the host is stored as it was checked. The host is
     * checked even when the port or protocol isn't valid, so a refused address is always shown beside their errors. Any
     * problem stops the save. A host that doesn't resolve is saved, with a warning once the save has succeeded.
     */
    $destination_ok = true;
    $destination_warning = '';
    $port_valid = DomainMOD\OutboundGuard::portFromText($new_port_text) !== null;
    if ($new_port_text !== '' && !$port_valid) {
        $form->addFieldError('new_port', _('Enter a port from 1 to 65535.'));
        $destination_ok = false;
    }
    if ($new_protocol !== '' && DomainMOD\DwBuild::protocolFor($new_protocol) === '') {
        $form->addFieldError('new_protocol', _('Choose the secured (https) or unsecured (http) protocol.'));
        $destination_ok = false;
    }
    if ($new_host_text !== '') {
        $destination_check = DomainMOD\OutboundGuard::saveCheck($new_host_text, $port_valid ? $new_port : null,
            DomainMOD\OutboundGuard::ADMIN_DW, 100);
        if ($destination_check['host_error'] !== '') $form->addFieldError('new_host', $destination_check['host_error']);
        if ($destination_check['port_error'] !== '') $form->addFieldError('new_port', $destination_check['port_error']);
        if ($destination_check['page_error'] !== '') {
            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . $destination_check['page_error'] . '<BR>';
        }
        $destination_ok = $destination_ok && $destination_check['host_error'] === '' && $destination_check['port_error'] === ''
            && $destination_check['page_error'] === '';
        // The host as it was checked (lowercase ASCII, any trailing dot kept), which has no character to escape
        if ($destination_ok) $new_host = $destination_check['host'];
        $destination_warning = $destination_check['warning'];
    }

    /*
     * An empty API Token or Remote Access Key/Hash field keeps the saved value, so each column is only set when
     * something is typed or its Remove box is ticked. The server still needs one of them once it's saved. The row is
     * locked until the save, so two saves at once can't each remove a different one and leave neither. The settings
     * lock comes first, since the credentials are sealed with the server's id (see DomainMOD\KeyState).
     */
    $pdo->beginTransaction();
    $credential_writer = DomainMOD\KeyState::writer($pdo);

    $stmt = $pdo->prepare("
        SELECT api_token, `hash`
        FROM dw_servers
        WHERE id = :new_dwsid
        FOR UPDATE");
    $stmt->bindValue('new_dwsid', $new_dwsid, PDO::PARAM_INT);
    $stmt->execute();
    $saved = $stmt->fetch();
    $stmt->closeCursor();

    // The server may have been deleted while the form was open, and then nothing is saved
    if (!$saved) {

        if ($pdo->InTransaction()) $pdo->rollback();
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That server no longer exists.') . '<BR>';
        header("Location: servers.php");
        exit;

    }

    $api_token_to_store = DomainMOD\Form::savedSecretToStore($new_api_token, $new_api_token_remove);
    $hash_to_store = DomainMOD\Form::savedSecretToStore($new_hash, $new_hash_remove);
    $api_token_after_save = $api_token_to_store ?? ($saved ? (string) $saved->api_token : '');
    $hash_after_save = $hash_to_store ?? ($saved ? (string) $saved->hash : '');

    if (!$destination_ok || $new_name == "" || $new_host == "" || $new_protocol == "" || $new_port === 0 || $new_username == "" || ($api_token_after_save === '' && $hash_after_save === '')
    ) {

        if ($pdo->InTransaction()) $pdo->rollback();

        if ($new_name == "") {
            $form->addFieldError('new_name', _('Enter a display name for the server'));
        }
        if ($new_host == "") {
            $form->addFieldError('new_host', _('Enter the hostname'));
        }
        if ($new_protocol == "") {
            $form->addFieldError('new_protocol', _('Enter the protocol'));
        }
        if ($new_port_text === '') {
            $form->addFieldError('new_port', _('Enter the port'));
        }
        if ($new_username == "") {
            $form->addFieldError('new_username', _('Enter the username'));
        }
        if ($api_token_after_save === '' && $hash_after_save === '') {
            $form->addFieldError(array('new_api_token', 'new_hash'), _('Enter either the API token or remote access key/hash'));
        }
        // A typed API token or key isn't put back in the field, so it has to be typed again
        if ($new_api_token !== '') {
            $form->addFieldError('new_api_token', _('Enter the new value again'));
        }
        if ($new_hash !== '') {
            $form->addFieldError('new_hash', _('Enter the new value again'));
        }

    } else {

        try {
            if ($api_token_to_store !== null) $api_token_to_store = $credential_writer->store('dw_servers', 'api_token', $new_dwsid, $api_token_to_store);
            if ($hash_to_store !== null) $hash_to_store = $credential_writer->store('dw_servers', 'hash', $new_dwsid, $hash_to_store);
        } catch (DomainMOD\CredentialSaveException $e) {
            // A credential that couldn't be stored (see DomainMOD\CredentialWriter): nothing is saved
            if ($pdo->InTransaction()) $pdo->rollback();
            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
            header("Location: edit-server.php?dwsid=" . urlencode($new_dwsid));
            exit;
        }

        $api_token_column = $api_token_to_store !== null ? 'api_token = :new_api_token,' : '';
        $hash_column = $hash_to_store !== null ? '`hash` = :new_hash,' : '';

        $stmt = $pdo->prepare("
            UPDATE dw_servers
            SET `name` = :new_name,
                `host` = :new_host,
                protocol = :new_protocol,
                `port` = :new_port,
                username = :new_username,
                " . $api_token_column . "
                " . $hash_column . "
                verify_ssl = :new_verify_ssl,
                notes = :new_notes,
                update_time = :timestamp
            WHERE id = :new_dwsid");
        $stmt->bindValue('new_name', $new_name, PDO::PARAM_STR);
        $stmt->bindValue('new_host', $new_host, PDO::PARAM_STR);
        $stmt->bindValue('new_protocol', $new_protocol, PDO::PARAM_STR);
        $stmt->bindValue('new_port', $new_port, PDO::PARAM_INT);
        $stmt->bindValue('new_username', $new_username, PDO::PARAM_STR);
        if ($api_token_to_store !== null) $stmt->bindValue('new_api_token', $api_token_to_store, PDO::PARAM_STR);
        if ($hash_to_store !== null) $stmt->bindValue('new_hash', $hash_to_store, PDO::PARAM_LOB);
        $stmt->bindValue('new_verify_ssl', $new_verify_ssl, PDO::PARAM_INT);
        $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
        $timestamp = $time->stamp();
        $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
        $stmt->bindValue('new_dwsid', $new_dwsid, PDO::PARAM_INT);
        $stmt->execute();

        if ($pdo->InTransaction()) $pdo->commit();

        $dwsid = $new_dwsid;

        $_SESSION['s_message_success'] .= sprintf(_('Server %s (%s) updated'), $new_name, $new_host) . '<BR>';
        $http_warning = DomainMOD\DwServers::httpWarning($new_protocol, $new_name);
        if ($http_warning !== '') $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . $http_warning . '<BR>';
        if ($destination_warning !== '') $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . $destination_warning . '<BR>';

        header("Location: servers.php");
        exit;

    }

    // Shown again as typed after a failed save (the field escapes it)
    $new_port = $new_port_text;

} else {

    $stmt = $pdo->prepare("
        SELECT `name`, `host`, protocol, `port`, username, verify_ssl, notes
        FROM dw_servers
        WHERE id = :dwsid");
    $stmt->bindValue('dwsid', $dwsid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $new_name = $result->name;
        $new_host = $result->host;
        $new_protocol = $result->protocol;
        $new_port = $result->port;
        $new_username = $result->username;
        $new_verify_ssl = (int) $result->verify_ssl;
        $new_notes = $result->notes;

    } else {

        // A server that doesn't exist (deleted, or a mistyped or made-up link) goes back to the list with a message,
        // rather than an empty form
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That server no longer exists.') . '<BR>';
        header("Location: servers.php");
        exit;

    }

}

// Whether the server has a saved API token and remote access key/hash, for their fields' notes (the fields themselves
// never show them), and whether each can be read with this installation's key (see DomainMOD\SecretBox)
$stmt = $pdo->prepare("
    SELECT api_token, `hash`
    FROM dw_servers
    WHERE id = :dwsid");
$stmt->bindValue('dwsid', $dwsid, PDO::PARAM_INT);
$stmt->execute();
$result = $stmt->fetch();
$stmt->closeCursor();
$saved_api_token = DomainMOD\SecretBox::open($result ? (string) $result->api_token : '', DomainMOD\SecretBox::context('dw_servers', 'api_token', $dwsid));
$saved_hash = DomainMOD\SecretBox::open($result ? (string) $result->hash : '', DomainMOD\SecretBox::context('dw_servers', 'hash', $dwsid));
$has_saved_api_token = !$saved_api_token->isEmpty();
$has_saved_hash = !$saved_hash->isEmpty();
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
echo $form->showFormTop('');
// The fields in titled cards, the same way as the edit domain page (Layout::formSection())
ob_start();
echo $form->showInputText('new_name', _('Name') . ' (100)', _('Enter the display name for this server'), $unsanitize->text($new_name), '100', '', '1', '', '');
echo $form->showInputText('new_host', _('Host Name') . ' (100)', _('Enter the host name of your WHM installation (e.g. server1.example.com).'), $unsanitize->text($new_host), '100', '', '1', '', '');
echo $form->showDropdownTop('new_protocol', _('Protocol') . ' (5)', _('Enter the protocol you connect with.'), '1', '');
echo $form->showDropdownOption('https', _('Secured (https)'), $new_protocol);
echo $form->showDropdownOption('http', _('Unsecured (http)'), $new_protocol);
echo $form->showDropdownBottom('', 'new_protocol');
echo $form->showInputText('new_port', _('Port') . ' (5)', _('Enter the port that you connect to (usually 2086 or 2087).'), $new_port, '5', '', '1', '', '');
echo $form->showSwitch(_('Verify SSL Certificate') . '?', _("Leave this on unless your server uses a self-signed certificate and you connect over a network you trust. When it's on, the server's SSL certificate must be valid for the host name you entered."), 'new_verify_ssl', $new_verify_ssl, '<div class="domainmod-span-all mb-3">', '</div>');
echo $layout->formSection(_('Server'), 'server', ob_get_clean());

// Either credential works, so neither one is marked as required, and they share one field error
ob_start(); ?>
<p class="domainmod-span-all"><?php echo _('Enter an API token or a remote access key. Only one is needed, and an API token is the better choice if your WHM supports it.'); ?></p><?php
echo $form->showInputText('new_username', _('Username') . ' (100)', _('Enter the username for your WHM installation.'), $unsanitize->text($new_username), '100', '', '1', '', '');
echo $form->showSavedPassword('new_api_token', _('API Token') . ' (255)', $has_saved_api_token, '255', $new_api_token_remove, _('Enter the API token.'), $saved_api_token->isUnreadable());
// A password field, so the key is hidden like the API token. It drops the line breaks of a pasted key, which WHM
// doesn't need (DwBuild::apiGet() removes them anyway).
echo '<div class="domainmod-span-all">' . $form->showSavedPassword('new_hash', _('Remote Access Key/Hash'), $has_saved_hash, '', $new_hash_remove, _('Enter the remote access key/hash for your WHM installation. You can retrieve this from your WHM by logging in and searching for "Remote Access". Click on the "Setup Remote Access Key" option on the left, and your hash will be displayed on the right-hand side of the screen.'), $saved_hash->isUnreadable()) . '</div>';
echo $layout->formSection(_('Credentials'), 'credentials', ob_get_clean());

ob_start();
echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '<div class="domainmod-span-all">', '</div>');
echo $layout->formSection(_('Notes'), 'notes', ob_get_clean());

echo $form->showInputHidden('new_dwsid', $dwsid);
echo $form->showSubmitButton(_('Save'), '', '');
echo $form->showFormBottom('');

$layout->dangerZone(_('Server'), $new_name, 'edit-server.php?dwsid=' . $dwsid, _('Delete this server'), sprintf(_('This removes %s and its accounts, DNS zones, and records from the Data Warehouse. It can\'t be undone.'), '<strong>' . htmlentities(html_entity_decode($new_name, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '</strong>'), 2);
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
