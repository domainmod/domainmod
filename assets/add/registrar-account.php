<?php
/**
 * /assets/add/registrar-account.php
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
$validate = new DomainMOD\Validate();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-add-registrar-account.inc.php';

$system->authCheck();
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');
$pdo = $deeb->cnxx;

$new_owner_id = (int) ($_POST['new_owner_id'] ?? 0);
$new_registrar_id = (int) ($_POST['new_registrar_id'] ?? 0);
$new_email_address = isset($_POST['new_email_address']) ? $sanitize->text($_POST['new_email_address']) : '';
$new_username = isset($_POST['new_username']) ? $sanitize->text($_POST['new_username']) : '';
$new_password = isset($_POST['new_password']) ? $sanitize->text($_POST['new_password']) : '';
$new_account_id = isset($_POST['new_account_id']) ? $sanitize->text($_POST['new_account_id']) : '';
$new_api_app_name = isset($_POST['new_api_app_name']) ? $sanitize->text($_POST['new_api_app_name']) : '';
$new_api_key = isset($_POST['new_api_key']) ? $sanitize->text($_POST['new_api_key']) : '';
$new_api_secret = isset($_POST['new_api_secret']) ? $sanitize->text($_POST['new_api_secret']) : '';
$new_api_ip_id = (int) ($_POST['new_api_ip_id'] ?? 0);
$new_reseller = (int) ($_POST['new_reseller'] ?? 0);
$new_reseller_id = isset($_POST['new_reseller_id']) ? $sanitize->text($_POST['new_reseller_id']) : '';
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    if ($validate->text($new_username) && $new_owner_id !== 0 && $new_registrar_id !== 0) {

        // The registrar chosen may have been deleted while the form was open. The read holds a shared lock on its
        // row, so a delete (which locks the row first) waits for this add and then finds the account, or this add waits
        // for the delete and then finds nothing, and the account isn't added.
        $pdo->beginTransaction();
        // One asset action, started before the parent's row is locked (see DomainMOD\ChangeHistory::start()), with the new
        // account's create row and its snapshot, which leaves its secrets out
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);
        $stmt = $pdo->prepare("
            SELECT id
            FROM registrars
            WHERE id = :new_registrar_id
            LOCK IN SHARE MODE");
        $stmt->bindValue('new_registrar_id', $new_registrar_id, PDO::PARAM_INT);
        $stmt->execute();
        $parent_exists = $stmt->fetchColumn();
        $stmt->closeCursor();

        if (!$parent_exists) {

            if ($pdo->InTransaction()) $pdo->rollback();
            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('The registrar you chose no longer exists. Please choose another one.') . '<BR>';
            header("Location: registrar-account.php");
            exit;

        }

        $stmt = $pdo->prepare("
            INSERT INTO registrar_accounts
            (owner_id, registrar_id, email_address, username, `password`, account_id, reseller, reseller_id,
             api_app_name, api_key, api_secret, api_ip_id, notes, created_by, insert_time)
            VALUES
            (:new_owner_id, :new_registrar_id, :new_email_address, :new_username, :new_password, :new_account_id,
             :new_reseller, :new_reseller_id, :new_api_app_name, :new_api_key, :new_api_secret, :new_api_ip_id,
             :new_notes, :created_by, :timestamp)");
        $stmt->bindValue('new_owner_id', $new_owner_id, PDO::PARAM_INT);
        $stmt->bindValue('new_registrar_id', $new_registrar_id, PDO::PARAM_INT);
        $stmt->bindValue('new_email_address', $new_email_address, PDO::PARAM_STR);
        $stmt->bindValue('new_username', $new_username, PDO::PARAM_STR);
        $stmt->bindValue('new_password', $new_password, PDO::PARAM_STR);
        $stmt->bindValue('new_account_id', $new_account_id, PDO::PARAM_STR);
        $stmt->bindValue('new_reseller', $new_reseller, PDO::PARAM_INT);
        $stmt->bindValue('new_reseller_id', $new_reseller_id, PDO::PARAM_STR);
        $stmt->bindValue('new_api_app_name', $new_api_app_name, PDO::PARAM_STR);
        $stmt->bindValue('new_api_key', $new_api_key, PDO::PARAM_STR);
        $stmt->bindValue('new_api_secret', $new_api_secret, PDO::PARAM_STR);
        $stmt->bindValue('new_api_ip_id', $new_api_ip_id, PDO::PARAM_INT);
        $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
        $stmt->bindValue('created_by', $_SESSION['s_user_id'], PDO::PARAM_INT);
        $timestamp = $time->stamp();
        $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
        $stmt->execute();
        $history_op->created('reg_acct', $pdo->lastInsertId());
        $history_op->finish();
        if ($pdo->InTransaction()) $pdo->commit();

        $assets = new DomainMOD\Assets();
        $_SESSION['s_message_success'] .= sprintf(_('Registrar Account %s (%s, %s) added'),
                $new_username, $assets->getRegistrar($new_registrar_id), $assets->getOwner($new_owner_id)) . '<BR>';

        if ($_SESSION['s_has_registrar_account'] != '1') {

            $system->checkExistingAssets();

            header("Location: ../../domains/index.php");

        } else {

            header("Location: ../registrar-accounts.php");

        }
        exit;

    } else {

        if ($new_owner_id === 0) {

            $form->addFieldError('new_owner_id', _('Choose the owner'));

        }

        if ($new_registrar_id === 0) {

            $form->addFieldError('new_registrar_id', _('Choose the registrar'));

        }

        if (!$validate->text($new_username)) { $form->addFieldError('new_username', _('Enter a username')); }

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
// The fields in titled cards, the same way as the edit domain page (Layout::formSection()): the account, then its API
// credentials, then the notes
ob_start();
echo $form->showDropdownTop('new_registrar_id', _('Registrar'), '', '1', '');
if ($new_registrar_id === 0) {
    $to_compare = $_SESSION['s_default_registrar'];
} else {
    $to_compare = $new_registrar_id;
}
$result = $pdo->query("
    SELECT id, `name`
    FROM registrars
    ORDER BY `name` ASC")->fetchAll();
// The registrars that use Dynadot's API are marked, for the API Secret notice below, which starts out shown when the
// menu opens on one: the one to compare with, or the first, which the browser picks when none matches
$dynadot_registrar_ids = DomainMOD\DynadotSecretSuggestion::registrarIds($pdo);
$dynadot_opens_on = in_array((int) $to_compare, array_map('intval', array_column($result, 'id')), true) ? (int) $to_compare : (int) ($result[0]->id ?? 0);
$dynadot_chosen = in_array($dynadot_opens_on, $dynadot_registrar_ids, true);
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->name, $to_compare,
        in_array((int) $row->id, $dynadot_registrar_ids, true) ? array('dynadot' => '1') : array());
}
echo $form->showDropdownBottom('', 'new_registrar_id');

echo $form->showDropdownTop('new_owner_id', _('Account Owner'), '', '1', '');
if ($new_owner_id === 0) {
    $to_compare = $_SESSION['s_default_owner_domains'];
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
echo $form->showInputText('new_account_id', _('Account ID') . ' (255)', '', $unsanitize->text($new_account_id), '255', '', '', '', '');
// The switch is one grid item, with the same spacing as the other fields
echo $form->showSwitch(_('Reseller Account') . '?', '', 'new_reseller', $new_reseller, '<div class="mb-3">', '</div>');
echo $form->showInputText('new_reseller_id', _('Reseller ID') . ' (100)', '', $unsanitize->text($new_reseller_id), '100', '', '', '', '');
echo $layout->formSection(_('Account'), 'account', ob_get_clean());

ob_start();
// Dynadot plans to retire the legacy API that an account without an API Secret uses, so a registrar that uses Dynadot's
// API gets a notice asking for both values (see DomainMOD\DynadotSecretSuggestion). It shows for the registrar chosen
// when the page loads, and js/dynadot-secret-notice.js shows or hides it as the Registrar menu changes.
if ($dynadot_registrar_ids) {
    echo '<div class="domainmod-span-all" data-dynadot-secret-notice' . ($dynadot_chosen ? '' : ' hidden') . '>'
        . $system->showMessageWarning(htmlspecialchars(DomainMOD\DynadotSecretSuggestion::addNotice(), ENT_QUOTES, 'UTF-8')) . '</div>';
}
echo $form->showInputText('new_api_app_name', _('API App Name'), '', $unsanitize->text($new_api_app_name), '255', '', '', '', '');
echo $form->showInputText('new_api_key', _('API Key'), '', $unsanitize->text($new_api_key), '255', '', '', '', '');
echo $form->showInputText('new_api_secret', _('API Secret'), '', $unsanitize->text($new_api_secret), '255', '', '', '', '');

echo $form->showDropdownTop('new_api_ip_id', _('API IP Address'), _('The IP address you gave the registrar for API access.') . ' <a href="' . WEB_ROOT . '/assets/add/ip-address.php">' . _('Add an IP address') . '</a>', '', '');
// TRANSLATORS: The API IP Address menu's choice for an account that doesn't use an IP address.
echo $form->showDropdownOption('0', _('None'), '0');
$result = $pdo->query("
    SELECT id, `name`, ip
    FROM ip_addresses
    ORDER BY `name` ASC")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->name . ' (' . $row->ip . ')', $new_api_ip_id);
}
echo $form->showDropdownBottom('');
echo $layout->formSection(_('API Credentials'), 'api-credentials', ob_get_clean());

ob_start();
echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '<div class="domainmod-span-all">', '</div>');
echo $layout->formSection(_('Notes'), 'notes', ob_get_clean());

echo $form->showSubmitButton(_('Add Registrar Account'), '', '');
echo $form->showFormBottom('');
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/dynadot-secret-notice.js'); ?>"></script>
</body>
</html>
