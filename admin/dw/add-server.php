<?php
/**
 * /admin/dw/add-server.php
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
require_once DIR_INC . '/settings/dw-add-server.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] == 'POST') $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/'); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

$new_name = isset($_POST['new_name']) ? $sanitize->text($_POST['new_name']) : '';
$new_host = isset($_POST['new_host']) ? $sanitize->text($_POST['new_host']) : '';
$new_host_text = is_string($_POST['new_host'] ?? null) ? $_POST['new_host'] : '';
// https in any case, or http, saved in lowercase (see DomainMOD\DwBuild::protocolFor())
$new_protocol = is_string($_POST['new_protocol'] ?? null) ? strtolower($_POST['new_protocol']) : '';
// The port as typed, checked as text, and shown again as typed after a failed save
$new_port_text = is_scalar($_POST['new_port'] ?? null) ? (string) $_POST['new_port'] : '';
$new_port = (int) (DomainMOD\OutboundGuard::portFromText($new_port_text) ?? 0);
// A new server's port starts at WHM's secure port, as its protocol starts at https
if ($_SERVER['REQUEST_METHOD'] != 'POST') $new_port = 2087;
$new_username = isset($_POST['new_username']) ? $sanitize->text($_POST['new_username']): '';
$new_api_token = isset($_POST['new_api_token']) ? $sanitize->text($_POST['new_api_token']) : '';
$new_hash = isset($_POST['new_hash']) ? $sanitize->text($_POST['new_hash']) : '';
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';
// certificate checks are on unless the box is unticked (an unticked checkbox isn't posted)
$new_verify_ssl = $_SERVER['REQUEST_METHOD'] == 'POST' ? (int) ($_POST['new_verify_ssl'] ?? 0) : 1;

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

    $credential_error = '';
    if ($destination_ok && $new_name != "" && $new_host != "" && $new_protocol != "" && $new_port !== 0 && $new_username != "" && ($new_api_token != "" || $new_hash != "")
    ) {

        /*
         * The server is added with its credentials empty, then they're sealed with its new id and saved, in one
         * transaction that takes the settings lock first (see DomainMOD\KeyState and DomainMOD\CredentialWriter), so a
         * credential that can't be stored adds nothing
         */
        $pdo->beginTransaction();
        try {
            $credential_writer = DomainMOD\KeyState::writer($pdo);
            $credential_writer->check('dw_servers', 'api_token', $new_api_token);
            $credential_writer->check('dw_servers', 'hash', $new_hash);
            $stmt = $pdo->prepare("
                INSERT INTO dw_servers
                (`name`, `host`, protocol, `port`, username, `api_token`, `hash`, verify_ssl, notes, created_by, insert_time)
                VALUES
                (:new_name, :new_host, :new_protocol, :new_port, :new_username, :new_api_token, :new_hash, :new_verify_ssl, :new_notes, :created_by, :timestamp)");
            $stmt->bindValue('new_name', $new_name, PDO::PARAM_STR);
            $stmt->bindValue('new_host', $new_host, PDO::PARAM_STR);
            $stmt->bindValue('new_protocol', $new_protocol, PDO::PARAM_STR);
            $stmt->bindValue('new_port', $new_port, PDO::PARAM_INT);
            $stmt->bindValue('new_username', $new_username, PDO::PARAM_STR);
            $stmt->bindValue('new_api_token', '', PDO::PARAM_STR);
            $stmt->bindValue('new_hash', '', PDO::PARAM_LOB);
            $stmt->bindValue('new_verify_ssl', $new_verify_ssl === 1 ? 1 : 0, PDO::PARAM_INT);
            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
            $stmt->bindValue('created_by', $_SESSION['s_user_id'], PDO::PARAM_INT);
            $timestamp = $time->stamp();
            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
            $stmt->execute();
            $new_server_id = (int) $pdo->lastInsertId();
            $stmt = $pdo->prepare("
                UPDATE dw_servers
                SET api_token = :new_api_token,
                    `hash` = :new_hash
                WHERE id = :new_server_id");
            $stmt->bindValue('new_api_token', $credential_writer->store('dw_servers', 'api_token', $new_server_id, $new_api_token), PDO::PARAM_STR);
            $stmt->bindValue('new_hash', $credential_writer->store('dw_servers', 'hash', $new_server_id, $new_hash), PDO::PARAM_LOB);
            $stmt->bindValue('new_server_id', $new_server_id, PDO::PARAM_INT);
            $stmt->execute();
            $pdo->commit();
        } catch (DomainMOD\CredentialSaveException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $credential_error = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

    }

    if ($destination_ok && $credential_error === '' && $new_name != "" && $new_host != "" && $new_protocol != "" && $new_port !== 0 && $new_username != "" && ($new_api_token != "" || $new_hash != "")
    ) {

        $_SESSION['s_message_success'] .= sprintf(_('Server %s (%s) added'), $new_name, $new_host) . '<BR>';
        $http_warning = DomainMOD\DwServers::httpWarning($new_protocol, $new_name);
        if ($http_warning !== '') $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . $http_warning . '<BR>';
        if ($destination_warning !== '') $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . $destination_warning . '<BR>';

        header("Location: servers.php");
        exit;

    } elseif ($credential_error === '') {

        if ($new_name == "") $form->addFieldError('new_name', _('Enter a display name for the server'));
        if ($new_host == "") $form->addFieldError('new_host', _('Enter the hostname'));
        if ($new_protocol == "") $form->addFieldError('new_protocol', _('Enter the protocol'));
        if ($new_port_text === '') $form->addFieldError('new_port', _('Enter the port'));
        if ($new_username == "") { $form->addFieldError('new_username', _('Enter the username')); }
        if ($new_api_token == "" && $new_hash == "") { $form->addFieldError(array('new_api_token', 'new_hash'), _('Enter either the API token or remote access key/hash')); }

    }

    if ($credential_error !== '') $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . htmlspecialchars($credential_error, ENT_QUOTES, 'UTF-8') . '<BR>';

    // A failed save never sends a typed token or key back in the page
    foreach (array('new_api_token' => $new_api_token, 'new_hash' => $new_hash) as $secret_field => $typed_secret) {
        if ($typed_secret !== '') $form->addFieldError($secret_field, _('Enter the new value again'));
    }
    $new_api_token = $new_hash = '';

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
echo $form->showFormTop('');
// The fields in titled cards, the same way as the edit domain page (Layout::formSection())
ob_start();
echo $form->showInputText('new_name', _('Name') . ' (100)', _('Enter the display name for this server'), $unsanitize->text($new_name), '100', '', '1', '', '');
echo $form->showInputText('new_host', _('Host Name') . ' (100)', _('Enter the host name of your WHM installation (e.g. server1.example.com).'), $unsanitize->text($new_host), '100', '', '1', '', '');
echo $form->showDropdownTop('new_protocol', _('Protocol') . ' (5)', _('Enter the protocol you connect with.'), '1', '');
echo $form->showDropdownOption('https', _('Secured (https)'), $new_protocol);
echo $form->showDropdownOption('http', _('Unsecured (http)'), $new_protocol);
echo $form->showDropdownBottom('', 'new_protocol');
echo $form->showInputText('new_port', _('Port') . ' (5)', _('Enter the port that you connect to (usually 2086 or 2087).'), $_SERVER['REQUEST_METHOD'] == 'POST' ? $new_port_text : $new_port, '5', '', '1', '', '');
echo $form->showSwitch(_('Verify SSL Certificate') . '?', _("Leave this on unless your server uses a self-signed certificate and you connect over a network you trust. When it's on, the server's SSL certificate must be valid for the host name you entered."), 'new_verify_ssl', $new_verify_ssl, '<div class="domainmod-span-all mb-3">', '</div>');
echo $layout->formSection(_('Server'), 'server', ob_get_clean());

// Either credential works, so neither one is marked as required, and they share one field error
ob_start(); ?>
<p class="domainmod-span-all"><?php echo _('Enter an API token or a remote access key. Only one is needed, and an API token is the better choice if your WHM supports it.'); ?></p><?php
echo $form->showInputText('new_username', _('Username') . ' (100)', _('Enter the username for your WHM installation.'), $unsanitize->text($new_username), '100', '', '1', '', '');
echo $form->showInputText('new_api_token', _('API Token') . ' (255)', _('Enter the API token.'), $unsanitize->text($new_api_token), '255', '', '', '', '');
echo $form->showInputTextarea('new_hash', _('Remote Access Key/Hash'), _('Enter the remote access key/hash for your WHM installation. You can retrieve this from your WHM by logging in and searching for "Remote Access". Click on the "Setup Remote Access Key" option on the left, and your hash will be displayed on the right-hand side of the screen.'), $unsanitize->text($new_hash), '', '<div class="domainmod-span-all">', '</div>');
echo $layout->formSection(_('Credentials'), 'credentials', ob_get_clean());

ob_start();
echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '<div class="domainmod-span-all">', '</div>');
echo $layout->formSection(_('Notes'), 'notes', ob_get_clean());

echo $form->showSubmitButton(_('Add Server'), '', '');
echo $form->showFormBottom('');
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
