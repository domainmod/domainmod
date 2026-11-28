<?php
/**
 * /assets/add/ssl-provider-account.php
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
$assets = new DomainMOD\Assets();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();
$validate = new DomainMOD\Validate();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-add-ssl-account.inc.php';

$system->authCheck();
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');
$pdo = $deeb->cnxx;

$new_owner_id = (int) ($_POST['new_owner_id'] ?? 0);
$new_ssl_provider_id = (int) ($_POST['new_ssl_provider_id'] ?? 0);
$new_email_address = isset($_POST['new_email_address']) ? $sanitize->text($_POST['new_email_address']) : '';
$new_username = isset($_POST['new_username']) ? $sanitize->text($_POST['new_username']) : '';
$new_password = isset($_POST['new_password']) ? $sanitize->text($_POST['new_password']) : '';
$new_reseller = (int) ($_POST['new_reseller'] ?? 0);
$new_reseller_id = isset($_POST['new_reseller_id']) ? $sanitize->text($_POST['new_reseller_id']): '';
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']): '';
$credential_error = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    if ($validate->text($new_username) && $new_owner_id !== 0 && $new_ssl_provider_id !== 0) {

        // The SSL provider chosen may have been deleted while the form was open. The read holds a shared lock on its
        // row, so a delete (which locks the row first) waits for this add and then finds the account, or this add waits
        // for the delete and then finds nothing, and the account isn't added.
        $pdo->beginTransaction();
        // One asset action, started before the parent's row is locked (see DomainMOD\ChangeHistory::start()), with the new
        // account's create row and its snapshot, which leaves its secrets out
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);
        // The settings lock first, before the provider, since the password is sealed below (see DomainMOD\KeyState)
        $credential_writer = DomainMOD\KeyState::writer($pdo);
        $stmt = $pdo->prepare("
            SELECT id
            FROM ssl_providers
            WHERE id = :new_ssl_provider_id
            LOCK IN SHARE MODE");
        $stmt->bindValue('new_ssl_provider_id', $new_ssl_provider_id, PDO::PARAM_INT);
        $stmt->execute();
        $parent_exists = $stmt->fetchColumn();
        $stmt->closeCursor();

        if (!$parent_exists) {

            if ($pdo->InTransaction()) $pdo->rollback();
            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('The SSL provider you chose no longer exists. Please choose another one.') . '<BR>';
            header("Location: ssl-provider-account.php");
            exit;

        }

        // A password that can't be stored (see DomainMOD\CredentialWriter) adds nothing
        try {
            $credential_writer->check('ssl_accounts', 'password', $new_password);
        } catch (DomainMOD\CredentialSaveException $e) {
            if ($pdo->InTransaction()) $pdo->rollback();
            $credential_error = $e->getMessage();
        }

    }

    if ($credential_error === '' && $validate->text($new_username) && $new_owner_id !== 0 && $new_ssl_provider_id !== 0) {

        // The account is added with its password empty, then it's sealed with the new id and saved, in the same
        // transaction (see DomainMOD\SecretBox::context())
        $stmt = $pdo->prepare("
            INSERT INTO ssl_accounts
            (owner_id, ssl_provider_id, email_address, username, `password`, reseller, reseller_id, notes, created_by,
             insert_time)
            VALUES
            (:new_owner_id, :new_ssl_provider_id, :new_email_address, :new_username, :new_password, :new_reseller,
             :new_reseller_id, :new_notes, :created_by, :timestamp)");
        $stmt->bindValue('new_owner_id', $new_owner_id, PDO::PARAM_INT);
        $stmt->bindValue('new_ssl_provider_id', $new_ssl_provider_id, PDO::PARAM_INT);
        $stmt->bindValue('new_email_address', $new_email_address, PDO::PARAM_STR);
        $stmt->bindValue('new_username', $new_username, PDO::PARAM_STR);
        $stmt->bindValue('new_password', '', PDO::PARAM_STR);
        $stmt->bindValue('new_reseller', $new_reseller, PDO::PARAM_INT);
        $stmt->bindValue('new_reseller_id', $new_reseller_id, PDO::PARAM_STR);
        $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
        $stmt->bindValue('created_by', $_SESSION['s_user_id'], PDO::PARAM_INT);
        $timestamp = $time->stamp();
        $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
        $stmt->execute();
        $new_sslpaid = (int) $pdo->lastInsertId();
        $stmt = $pdo->prepare("
            UPDATE ssl_accounts
            SET `password` = :new_password
            WHERE id = :new_sslpaid");
        $stmt->bindValue('new_password', $credential_writer->store('ssl_accounts', 'password', $new_sslpaid, $new_password), PDO::PARAM_STR);
        $stmt->bindValue('new_sslpaid', $new_sslpaid, PDO::PARAM_INT);
        $stmt->execute();
        $history_op->created('ssl_acct', $new_sslpaid);
        $history_op->finish();
        if ($pdo->InTransaction()) $pdo->commit();

        $_SESSION['s_message_success'] .= sprintf(_('SSL Account %s (%s, %s) added'),
            $new_username, $assets->getSslProvider($new_ssl_provider_id), $assets->getOwner($new_owner_id)) . '<BR>';

        if ($_SESSION['s_has_ssl_account'] != '1') {

            $system->checkExistingAssets();

            header("Location: ../../ssl/index.php");

        } else {

            header("Location: ../ssl-accounts.php");

        }
        exit;

    } elseif ($credential_error === '') {

        if ($new_owner_id === 0) {

            $form->addFieldError('new_owner_id', _('Choose the owner'));

        }

        if ($new_ssl_provider_id === 0) {

            $form->addFieldError('new_ssl_provider_id', _('Choose the SSL Provider'));

        }

        if (!$validate->text($new_username)) { $form->addFieldError('new_username', _('Enter a username')); }

    }

    if ($credential_error !== '') $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . htmlspecialchars($credential_error, ENT_QUOTES, 'UTF-8') . '<BR>';

    // A failed save never sends a typed password back in the page
    if ($new_password !== '') {
        $form->addFieldError('new_password', _('Enter the new value again'));
        $new_password = '';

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
echo $form->showFormTop('');
// The fields in titled cards, the same way as the edit domain page (Layout::formSection()): the account, then the notes
ob_start();
echo $form->showDropdownTop('new_ssl_provider_id', _('SSL Provider'), '', '1', '');

if ($new_ssl_provider_id === 0) {

    $to_compare = $_SESSION['s_default_ssl_provider'];

} else {

    $to_compare = $new_ssl_provider_id;

}
$result = $pdo->query("
    SELECT id, `name`
    FROM ssl_providers
    ORDER BY `name` ASC")->fetchAll();
foreach ($result as $row) {

    echo $form->showDropdownOption($row->id, $row->name, $to_compare);

}
echo $form->showDropdownBottom('', 'new_ssl_provider_id');

echo $form->showDropdownTop('new_owner_id', _('Account Owner'), '', '1', '');

if ($new_owner_id === 0) {

    $to_compare = $_SESSION['s_default_owner_ssl'];

} else {

    $to_compare = $new_owner_id;

}
$result = $pdo->query("
    SELECT id, `name`
    FROM owners
    ORDER BY `name` ASC")->fetchAll();
foreach ($result as $row) {

    echo $form->showDropdownOption($row->id, $row->name, $to_compare);

}
echo $form->showDropdownBottom('', 'new_owner_id');

echo $form->showInputText('new_email_address', _('Email Address') . ' (100)', '', $unsanitize->text($new_email_address), '100', '', '', '', '');
echo $form->showInputText('new_username', _('Username') . ' (100)', '', $unsanitize->text($new_username), '100', '', '1', '', '');
echo $form->showInputText('new_password', _('Password') . ' (255)', '', $unsanitize->text($new_password), '255', '', '', '', '');
// The switch is one grid item, with the same spacing as the other fields
echo $form->showSwitch(_('Reseller Account') . '?', '', 'new_reseller', $new_reseller, '<div class="mb-3">', '</div>');
echo $form->showInputText('new_reseller_id', _('Reseller ID') . ' (100)', '', $unsanitize->text($new_reseller_id), '100', '', '', '', '');
echo $layout->formSection(_('Account'), 'account', ob_get_clean());

ob_start();
echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '<div class="domainmod-span-all">', '</div>');
echo $layout->formSection(_('Notes'), 'notes', ob_get_clean());

echo $form->showSubmitButton(_('Add SSL Provider Account'), '', '');
echo $form->showFormBottom('');
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
