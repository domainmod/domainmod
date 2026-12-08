<?php
/**
 * /assets/edit/registrar-account.php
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
$log = new DomainMOD\Log('/assets/edit/registrar-account.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$assets = new DomainMOD\Assets();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();
$validate = new DomainMOD\Validate();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-edit-registrar-account.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

$raid = (int) ($_GET['raid'] ?? 0);
$new_owner_id = (int) ($_POST['new_owner_id'] ?? 0);
$new_registrar_id = (int) ($_POST['new_registrar_id'] ?? 0);
$new_email_address = isset($_POST['new_email_address']) ? $sanitize->text($_POST['new_email_address']) : '';
$new_username = isset($_POST['new_username']) ? $sanitize->text($_POST['new_username']) : '';
$new_password = isset($_POST['new_password']) ? $sanitize->text($_POST['new_password']) : '';
// A typed value wins over its Remove box, so the box only counts when nothing is typed (and a form shown again
// after a failed save doesn't tick it under a value that has to be typed again)
$new_password_remove = (int) ($_POST['new_password_remove'] ?? 0) === 1 && $new_password === '';
$new_account_id = isset($_POST['new_account_id']) ? $sanitize->text($_POST['new_account_id']) : '';
$new_account_id_remove = (int) ($_POST['new_account_id_remove'] ?? 0) === 1 && $new_account_id === '';
$new_reseller = (int) ($_POST['new_reseller'] ?? 0);
$new_reseller_id = isset($_POST['new_reseller_id']) ? $sanitize->text($_POST['new_reseller_id']) : '';
$new_api_app_name = isset($_POST['new_api_app_name']) ? $sanitize->text($_POST['new_api_app_name']) : '';
$new_api_key = isset($_POST['new_api_key']) ? $sanitize->text($_POST['new_api_key']) : '';
$new_api_secret = isset($_POST['new_api_secret']) ? $sanitize->text($_POST['new_api_secret']) : '';
$new_api_key_remove = (int) ($_POST['new_api_key_remove'] ?? 0) === 1 && $new_api_key === '';
$new_api_secret_remove = (int) ($_POST['new_api_secret_remove'] ?? 0) === 1 && $new_api_secret === '';
$new_api_ip_id = (int) ($_POST['new_api_ip_id'] ?? 0);
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';
$new_raid = (int) ($_POST['new_raid'] ?? 0);
// Whether the form showed the Account ID as a secret, so a key typed there isn't saved as a plain one (see the save)
$form_account_id_secret = ($_POST['account_id_secret'] ?? '') === '1';
// Whether the form showed the Account ID masked (a secret, or one that couldn't be read), where empty means keep
$form_account_id_masked = ($_POST['account_id_masked'] ?? '') === '1';
// Whether a failed save blanked a typed Account ID (see below), so the redraw shows it masked and an empty field keeps it
$account_id_blanked = false;
// The registrars' APIs and the account's registrar as they were when the form was drawn, so a form drawn before an API
// switch or a move saves nothing (see DomainMOD\Api::apiFingerprint())
$form_api_fingerprint = is_string($_POST['api_fingerprint'] ?? null) ? $_POST['api_fingerprint'] : '';
$form_account_registrar = (int) ($_POST['account_registrar'] ?? 0);

/*
 * Everything the form is drawn from (the account, its registrar's API, and the APIs' fingerprint) is read in one
 * consistent snapshot, whatever the server's default isolation level, so the field and the fingerprint always match.
 * It's started here for a GET, and after the save for a form shown again, and committed once the form's reads are done.
 */
$draw_snapshot = false;
$start_draw_snapshot = function () use ($pdo, &$draw_snapshot) {
    if ($draw_snapshot || $pdo->inTransaction()) return;
    $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
    $pdo->exec("START TRANSACTION WITH CONSISTENT SNAPSHOT");
    $draw_snapshot = true;
};
if ($del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the edit page, so the POST never draws it
    $edit_page = WEB_ROOT . '/assets/edit/registrar-account.php?raid=' . $raid;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    $stmt = $pdo->prepare("
        SELECT account_id
        FROM domains
        WHERE account_id = :raid
        LIMIT 1");
    $stmt->bindValue('raid', $raid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetchColumn();

    if ($result) {

        $_SESSION['s_message_danger'] .= _('This Registrar Account has domains associated with it and cannot be deleted.') . '<BR>';

    } else {

        try {

            $pdo->beginTransaction();
            // One asset action, with the deleted row's snapshot (see DomainMOD\ChangeHistory)
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);

            $stmt = $pdo->prepare("
                SELECT ra.username AS username, ra.registrar_id AS registrar_id, o.name AS owner_name, r.name AS registrar_name
                FROM registrar_accounts AS ra, owners AS o, registrars AS r
                WHERE ra.owner_id = o.id
                  AND ra.registrar_id = r.id
                  AND ra.id = :raid");
            $stmt->bindValue('raid', $raid, PDO::PARAM_INT);
            $stmt->execute();
            $result = $stmt->fetch();
            $stmt->closeCursor();

            if (!$result) {

                // already deleted, or the link was changed
                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That registrar account no longer exists.') . '<BR>';
                header("Location: ../registrar-accounts.php");
                exit;

            }

            $temp_username = $result->username;
            $temp_owner_name = $result->owner_name;
            $temp_registrar_name = $result->registrar_name;

            /*
             * The account's registrar is locked before the account, in the order the registrar's edit page takes them, so
             * this delete and an API switch never deadlock, and the snapshot reads the registrar's API as it's committed
             * now (see DomainMOD\ChangeHistoryOperation::secretAccountIdRegistrars()). An account moved to another
             * registrar since the read above isn't deleted, since its own registrar isn't the one locked.
             */
            $stmt = $pdo->prepare("
                SELECT id
                FROM registrars
                WHERE id = :registrar_id
                LOCK IN SHARE MODE");
            $stmt->bindValue('registrar_id', (int) $result->registrar_id, PDO::PARAM_INT);
            $stmt->execute();
            $stmt->closeCursor();
            $stmt = $pdo->prepare("
                SELECT registrar_id
                FROM registrar_accounts
                WHERE id = :raid
                FOR UPDATE");
            $stmt->bindValue('raid', $raid, PDO::PARAM_INT);
            $stmt->execute();
            $locked_registrar_id = $stmt->fetchColumn();
            $stmt->closeCursor();

            if ($locked_registrar_id === false || (int) $locked_registrar_id !== (int) $result->registrar_id) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _("This registrar account was changed while you were deleting it, so it wasn't deleted. Please try again.") . '<BR>';
                header("Location: registrar-account.php?raid=" . urlencode($raid));
                exit;

            }

            $history_op->deleting('reg_acct', array($raid));
            $stmt = $pdo->prepare("
                DELETE FROM registrar_accounts
                WHERE id = :raid");
            $stmt->bindValue('raid', $raid, PDO::PARAM_INT);
            $stmt->execute();

            $system->checkExistingAssets();

            $history_op->finish();
            if ($pdo->InTransaction()) $pdo->commit();

            $_SESSION['s_message_success'] .= sprintf(_('Registrar Account %s (%s, %s) deleted'), $temp_username, $temp_registrar_name, $temp_owner_name) . '<BR>';

            header("Location: ../registrar-accounts.php");
            exit;

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to delete registrar account';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

    }

    header('Location: ' . $edit_page);
    exit;

}

if ($_SERVER['REQUEST_METHOD'] != 'POST' && $del !== 1) $start_draw_snapshot();

// OVH keeps its API consumer key in the Account ID, so for a registrar whose API does that, the field works like the
// API Key: the saved value is never put in the page, an empty field keeps it, and its Remove box blanks it. It follows
// the account's saved registrar, as the API fields below do.
$api = new DomainMOD\Api();
$stmt = $pdo->prepare("
    SELECT registrar_id
    FROM registrar_accounts
    WHERE id = :raid");
$stmt->bindValue('raid', $_SERVER['REQUEST_METHOD'] == 'POST' ? $new_raid : $raid, PDO::PARAM_INT);
$stmt->execute();
$saved_registrar_id = (int) $stmt->fetchColumn();
$stmt->closeCursor();
$account_id_is_secret = $api->accountIdIsSecret($saved_registrar_id);

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');

    if ($validate->text($new_username) && $new_owner_id !== 0 && $new_registrar_id !== 0) {

        try {

            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
            $pdo->beginTransaction();

            // One asset action, started before the account's row is locked, so its wait for the custom field
            // definitions (see DomainMOD\ChangeHistory::start()) never holds the account, as the SSL Queue starts its
            // action first too
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id'], 'registrar_account_edit');
            // A move to another registrar gives the account's domains that registrar's fees (see below), so the fee-change
            // lock comes first, before any domain is locked, as every fee writer takes it
            $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));
            // Then the settings lock, before any registrar or account, since the credentials are sealed below (see
            // DomainMOD\KeyState)
            $credential_writer = DomainMOD\KeyState::writer($pdo);

            /*
             * The account's registrars are locked before its own row, the order the registrar's edit page uses when it
             * changes an API and clears the accounts' Account IDs, and whether the Account ID is a secret is read again
             * from them (see Api::lockedAccountIdSecrets()), so this save can't write a consumer key back after an API
             * switch has cleared it. An account moved to another registrar meanwhile isn't saved, since locking that
             * registrar now would reverse the order, and the page asks for the change again.
             */
            $account_id_secrets = $api->lockedAccountIdSecrets(array($saved_registrar_id, $new_registrar_id));
            $stmt = $pdo->prepare("
                SELECT registrar_id, account_id
                FROM registrar_accounts
                WHERE id = :record_id
                FOR UPDATE");
            $stmt->bindValue('record_id', $new_raid, PDO::PARAM_INT);
            $stmt->execute();
            $locked_account = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $locked_registrar_id = $locked_account === false ? false : $locked_account['registrar_id'];

            // the record may have been deleted while the form was open; then nothing is saved (read by the locking read
            // above, since a plain read can still see the transaction's earlier snapshot)
            if ($locked_registrar_id === false) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That registrar account no longer exists.') . '<BR>';
                header("Location: ../registrar-accounts.php");
                exit;

            }
            $locked_registrar_id = (int) $locked_registrar_id;

            // The registrar chosen in the form may have been deleted while it was open (its locked read found no row),
            // and then nothing is saved, so the account can't point at a deleted registrar
            if (!isset($account_id_secrets[$new_registrar_id])) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('The registrar you chose no longer exists. Please choose another one.') . '<BR>';
                header("Location: registrar-account.php?raid=" . urlencode($new_raid));
                exit;

            }

            if (!isset($account_id_secrets[$locked_registrar_id])) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('This registrar account was changed while you were editing it, so your changes weren\'t saved. Please make them again.') . '<BR>';
                header("Location: registrar-account.php?raid=" . urlencode($new_raid));
                exit;

            }
            $locked_account_id_is_secret = $account_id_secrets[$locked_registrar_id] ?? false;

            // A value typed into a secret Account ID field whose registrar no longer keeps a secret there (its API was
            // switched while the form was open) would be saved, and then shown, as a plain Account ID, so it isn't
            // saved. Nor is anything from a form drawn before any registrar's API was switched, or before the account
            // was moved, read again under the locks (the field's kind may have changed since it was drawn).
            if (($form_account_id_secret && $new_account_id !== '' && !$locked_account_id_is_secret)
                || $form_api_fingerprint !== DomainMOD\Api::apiFingerprint($pdo, true) || $form_account_registrar !== $locked_registrar_id) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('This registrar account was changed while you were editing it, so your changes weren\'t saved. Please check the Account ID and make them again.') . '<BR>';
                header("Location: registrar-account.php?raid=" . urlencode($new_raid));
                exit;

            }

            // An empty Password, API Key, or API Secret field keeps the saved value, so each column is only set when
            // something is typed or its Remove box is ticked. The Account ID follows its own rules (see
            // DomainMOD\Api::accountIdPlan()). Each value is sealed with the account's id (see DomainMOD\CredentialWriter).
            $account_id_plan = DomainMOD\Api::accountIdPlan($new_raid, $locked_account['account_id'], $locked_account_id_is_secret,
                $account_id_secrets[$new_registrar_id] ?? false, $new_account_id, $new_account_id_remove, $form_account_id_masked);
            if ($account_id_plan['error'] !== '') {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . htmlspecialchars($account_id_plan['error'], ENT_QUOTES, 'UTF-8') . '<BR>';
                header("Location: registrar-account.php?raid=" . urlencode($new_raid));
                exit;

            }
            $password_to_store = DomainMOD\Form::savedSecretToStore($new_password, $new_password_remove);
            $account_id_to_store = $account_id_plan['write'] ? $account_id_plan['plain'] : null;
            $api_key_to_store = DomainMOD\Form::savedSecretToStore($new_api_key, $new_api_key_remove);
            $api_secret_to_store = DomainMOD\Form::savedSecretToStore($new_api_secret, $new_api_secret_remove);
            if ($password_to_store !== null) $password_to_store = $credential_writer->store('registrar_accounts', 'password', $new_raid, $password_to_store);
            if ($account_id_to_store !== null) $account_id_to_store = $credential_writer->store('registrar_accounts', 'account_id', $new_raid, $account_id_to_store, $account_id_plan['kind']);
            if ($api_key_to_store !== null) $api_key_to_store = $credential_writer->store('registrar_accounts', 'api_key', $new_raid, $api_key_to_store);
            if ($api_secret_to_store !== null) $api_secret_to_store = $credential_writer->store('registrar_accounts', 'api_secret', $new_raid, $api_secret_to_store);
            $password_column = $password_to_store !== null ? '`password` = :new_password,' : '';
            $account_id_column = $account_id_to_store !== null ? 'account_id = :new_account_id,' : '';
            $api_key_column = $api_key_to_store !== null ? 'api_key = :new_api_key,' : '';
            $api_secret_column = $api_secret_to_store !== null ? 'api_secret = :new_api_secret,' : '';

            // The account's own row in the same action (its secrets and notes as Changed only)
            $history_account = $history_op->capture('reg_acct', array($new_raid));
            $stmt = $pdo->prepare("
                UPDATE registrar_accounts
                SET owner_id = :new_owner_id,
                    registrar_id = :new_registrar_id,
                    email_address = :new_email_address,
                    username = :new_username,
                    " . $password_column . "
                    " . $account_id_column . "
                    reseller = :new_reseller,
                    reseller_id = :new_reseller_id,
                    api_app_name = :new_api_app_name,
                    " . $api_key_column . "
                    " . $api_secret_column . "
                    api_ip_id = :new_api_ip_id,
                    notes = :new_notes,
                    update_time = :timestamp
                WHERE id = :new_raid");
            $stmt->bindValue('new_owner_id', $new_owner_id, PDO::PARAM_INT);
            $stmt->bindValue('new_registrar_id', $new_registrar_id, PDO::PARAM_INT);
            $stmt->bindValue('new_email_address', $new_email_address, PDO::PARAM_STR);
            $stmt->bindValue('new_username', $new_username, PDO::PARAM_STR);
            if ($password_to_store !== null) $stmt->bindValue('new_password', $password_to_store, PDO::PARAM_STR);
            if ($account_id_to_store !== null) $stmt->bindValue('new_account_id', $account_id_to_store, PDO::PARAM_STR);
            $stmt->bindValue('new_reseller', $new_reseller, PDO::PARAM_INT);
            $stmt->bindValue('new_reseller_id', $new_reseller_id, PDO::PARAM_STR);
            $stmt->bindValue('new_api_app_name', $new_api_app_name, PDO::PARAM_STR);
            if ($api_key_to_store !== null) $stmt->bindValue('new_api_key', $api_key_to_store, PDO::PARAM_STR);
            if ($api_secret_to_store !== null) $stmt->bindValue('new_api_secret', $api_secret_to_store, PDO::PARAM_STR);
            $stmt->bindValue('new_api_ip_id', $new_api_ip_id, PDO::PARAM_INT);
            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
            $timestamp = $time->stamp();
            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
            $stmt->bindValue('new_raid', $new_raid, PDO::PARAM_INT);
            $stmt->execute();
            $history_op->compare($history_account);

            /*
             * The account's items, captured and locked after the account's own row is saved (the SSL Queue also locks an
             * account before its items), before the account moves them to its new owner or registrar, so the Change History
             * records each one that changes, in the asset action started above
             */
            // The account's items a keyset page of 1,000 at a time: locked, captured, moved, and compared, so PHP holds one
            // page at once however large the account is
            $history_last = 0;
            do {
                $stmt = $pdo->prepare("
                    SELECT id
                    FROM domains
                    WHERE account_id = :account_id
                      AND id > :last_id
                    ORDER BY id
                    LIMIT 1000
                    FOR UPDATE");
                $stmt->bindValue('account_id', $new_raid, PDO::PARAM_INT);
                $stmt->bindValue('last_id', $history_last, PDO::PARAM_INT);
                $stmt->execute();
                $history_chunk = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
                $stmt->closeCursor();
                if (!$history_chunk) break;
                $history_last = end($history_chunk);

                $history_before = $history_op->capture('domain', $history_chunk, array('account_id', 'owner_id', 'registrar_id', 'total_cost'), false);
                $stmt = $pdo->prepare("
                    UPDATE domains
                    SET owner_id = :new_owner_id,
                        registrar_id = :new_registrar_id
                    WHERE account_id = :new_raid
                      AND id IN (" . implode(',', $history_chunk) . ")");
                $stmt->bindValue('new_owner_id', $new_owner_id, PDO::PARAM_INT);
                $stmt->bindValue('new_registrar_id', $new_registrar_id, PDO::PARAM_INT);
                $stmt->bindValue('new_raid', $new_raid, PDO::PARAM_INT);
                $stmt->execute();
                // Each domain's fee for its registrar and TLD by the shared rules (see DomainMOD\FeeAssign::resolve()):
                // one that stays with its registrar keeps its valid fee, and one that moves gets the new registrar's fee
                // for its TLD, or none, with its cost worked out again
                DomainMOD\FeeAssign::resolve($pdo, 'domain', " AND account_id = :scope_raid AND id IN (" . implode(',', $history_chunk) . ")",
                    array('scope_raid' => (int) $new_raid));
                $history_op->compare($history_before);
            } while (count($history_chunk) === 1000);

            $raid = $new_raid;

            $temp_registrar = $assets->getRegistrar($new_registrar_id);
            $temp_owner = $assets->getOwner($new_owner_id);

            $history_op->finish();

            if ($pdo->InTransaction()) $pdo->commit();

            $_SESSION['s_message_success'] .= sprintf(_('Registrar Account %s (%s, %s) updated'), $new_username, $temp_registrar, $temp_owner) . '<BR>';
            if ($account_id_plan['cleared']) {
                $_SESSION['s_message_success'] .= _("The Account ID was cleared, since it held a secret for the account's old registrar.") . '<BR>';
            }

            header("Location: ../registrar-accounts.php");
            exit;

        } catch (DomainMOD\CredentialSaveException $e) {

            // A credential that couldn't be stored (see DomainMOD\CredentialWriter): nothing is saved, and no typed value
            // goes back into the page
            if ($pdo->InTransaction()) $pdo->rollback();
            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
            header("Location: registrar-account.php?raid=" . urlencode($new_raid));
            exit;

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to update registrar account';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

    } else {

        if ($new_owner_id === 0) {

            $form->addFieldError('new_owner_id', _('Choose the Owner'));

        }

        if ($new_registrar_id === 0) {

            $form->addFieldError('new_registrar_id', _('Choose the Registrar'));

        }

        if (!$validate->text($new_username)) {
            $form->addFieldError('new_username', _('Enter the username'));
        }

        // A typed password, API key, API secret, or secret Account ID isn't put back in the field, so it has to be
        // typed again. The Account ID counts as secret when the saved registrar's API or the chosen one's keeps a
        // secret in it, so a consumer key typed while moving an account to OVH isn't shown in the plain field either,
        // and when the form showed it as secret, so a key typed there isn't shown after an API switch. It counts as secret
        // too when any registrar's API was switched since the form was drawn (read after the kind, as the add page does),
        // since the chosen registrar's API may have kept a secret there when it was typed.
        $typed_account_id_is_secret = $account_id_is_secret || $form_account_id_secret || $api->accountIdIsSecret($new_registrar_id)
            || $form_api_fingerprint !== DomainMOD\Api::apiFingerprint($pdo);
        $typed_secrets = array('new_password' => $new_password, 'new_api_key' => $new_api_key,
            'new_api_secret' => $new_api_secret);
        if ($typed_account_id_is_secret) $typed_secrets['new_account_id'] = $new_account_id;
        foreach ($typed_secrets as $secret_field => $typed_secret) {
            if ($typed_secret !== '') {
                $form->addFieldError($secret_field, _('Enter the new value again'));
            }
        }
        if ($typed_account_id_is_secret) {
            $account_id_blanked = $new_account_id !== '';
            $new_account_id = '';
        }

    }

} else {

    // Not for a delete, which starts its own transaction below (as above)
    if ($del !== 1) $start_draw_snapshot();
    // The account's registrar's API is read in the same query as its Account ID, so the two always match, even while
    // the account moves or its registrar's API is switched
    $stmt = $pdo->prepare("
        SELECT ra.owner_id, ra.registrar_id, ra.email_address, ra.username, ra.account_id, ra.reseller, ra.reseller_id,
               ra.api_app_name, ra.api_ip_id, ra.notes, apir.name AS api_name
        FROM registrar_accounts AS ra
        LEFT JOIN registrars AS r ON r.id = ra.registrar_id
        LEFT JOIN api_registrars AS apir ON apir.id = r.api_registrar_id
        WHERE ra.id = :raid");
    $stmt->bindValue('raid', $raid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $new_owner_id = $result->owner_id;
        $new_registrar_id = $result->registrar_id;
        $new_email_address = $result->email_address;
        $new_username = $result->username;
        // A secret Account ID never goes into the page (see $account_id_is_secret), worked out again from this row's own
        // registrar, read with it, so an account moved to OVH since the check above is still covered.
        $account_id_is_secret = $account_id_is_secret || DomainMOD\Api::isSecretAccountIdApi($result->api_name);
        // A plain one is opened to be shown (see DomainMOD\SecretBox), and one that can't be opened shows empty
        $new_account_id = $account_id_is_secret ? '' : DomainMOD\SecretBox::open($result->account_id,
            DomainMOD\SecretBox::context('registrar_accounts', 'account_id', $raid, DomainMOD\SecretBox::KIND_PLAIN))->value;
        $new_reseller = $result->reseller;
        $new_reseller_id = $result->reseller_id;
        $new_api_app_name = $result->api_app_name;
        $new_api_ip_id = $result->api_ip_id;
        $new_notes = $result->notes;

    } else {

        // A registrar account that doesn't exist (deleted, or a mistyped or made-up link) goes back to the list with a
        // message, rather than an empty form
        if ($draw_snapshot) $pdo->exec("COMMIT");
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That registrar account no longer exists.') . '<BR>';
        header("Location: ../registrar-accounts.php");
        exit;

    }

}

// Whether the account has a saved password, Account ID, API key, and API secret, for their fields' notes and the API
// requirements (the secret fields themselves never show them), and whether each can be read with this installation's
// key (see DomainMOD\SecretBox), read in the form's snapshot with the registrar it was drawn for
$start_draw_snapshot();
$stmt = $pdo->prepare("
    SELECT ra.`password`, ra.account_id, ra.api_key, ra.api_secret, ra.registrar_id, apir.name AS api_name
    FROM registrar_accounts AS ra
    LEFT JOIN registrars AS r ON r.id = ra.registrar_id
    LEFT JOIN api_registrars AS apir ON apir.id = r.api_registrar_id
    WHERE ra.id = :raid");
$stmt->bindValue('raid', $raid, PDO::PARAM_INT);
$stmt->execute();
$result = $stmt->fetch();
$stmt->closeCursor();
$saved_values = array();
foreach (array('password', 'account_id', 'api_key', 'api_secret') as $saved_column) {
    $saved_kind = $saved_column === 'account_id'
        ? DomainMOD\SecretBox::accountIdKind($result && DomainMOD\Api::isSecretAccountIdApi($result->api_name)) : null;
    $saved_values[$saved_column] = DomainMOD\SecretBox::open($result ? (string) $result->$saved_column : '',
        DomainMOD\SecretBox::context('registrar_accounts', $saved_column, $raid, $saved_kind));
}
$has_saved_password = !$saved_values['password']->isEmpty();
$has_saved_account_id = !$saved_values['account_id']->isEmpty();
$has_saved_api_key = !$saved_values['api_key']->isEmpty();
$has_saved_api_secret = !$saved_values['api_secret']->isEmpty();
// A plain Account ID that can't be read is shown like a secret one, empty with a Remove box, and an empty field keeps it
$account_id_unreadable = $saved_values['account_id']->isUnreadable();
// Drawn masked (empty keeps the saved value) when it's a secret or can't be read, and on a redraw after a failed save
// of a form that showed it masked while the field is still empty, even if another editor has made it readable since,
// or that blanked a typed one, so leaving the field empty then keeps the saved value rather than clearing it
$account_id_masked = $account_id_is_secret || $account_id_unreadable || $account_id_blanked
    || ($_SERVER['REQUEST_METHOD'] == 'POST' && $form_account_id_masked && $new_account_id === '');
// The registrar the form is drawn for, and the registrars' APIs, so a save from an out-of-date form is refused
$draw_account_registrar = $result ? (int) $result->registrar_id : 0;
$draw_api_fingerprint = DomainMOD\Api::apiFingerprint($pdo);
// The opened key and secret decide whether a Dynadot account still uses Dynadot's legacy API (see below), and an
// unreadable secret never counts as missing
$saved_api_key = $saved_values['api_key']->isUnreadable() ? 'unreadable' : $saved_values['api_key']->value;
$saved_api_secret = $saved_values['api_secret']->isUnreadable() ? 'unreadable' : $saved_values['api_secret']->value;

// the registrar's API requirements, for registrars with an API; registrars without one show no API fields
$has_api_support = 0;
$api_registrar_name = $api_registrar_notes = '';
$req_account_username = $req_account_password = $req_account_id = $req_reseller_id = $req_api_app_name = '0';
$req_api_key = $req_api_secret = $req_ip_address = $lists_domains = '0';
$ret_expiry_date = $ret_dns_servers = $ret_privacy_status = $ret_autorenewal_status = '0';

$stmt = $pdo->prepare("
    SELECT apir.name, apir.req_account_username, apir.req_account_password, apir.req_account_id, apir.req_reseller_id,
           apir.req_api_app_name, apir.req_api_key, apir.req_api_secret, apir.req_ip_address, apir.lists_domains,
           apir.ret_expiry_date, apir.ret_dns_servers, apir.ret_privacy_status, apir.ret_autorenewal_status, apir.notes
    FROM registrar_accounts AS ra, registrars AS r, api_registrars AS apir
    WHERE ra.registrar_id = r.id
      AND r.api_registrar_id = apir.id
      AND ra.id = :raid");
$stmt->bindValue('raid', $raid, PDO::PARAM_INT);
$stmt->execute();
$result = $stmt->fetch();
$stmt->closeCursor();

if ($result) {

    $api_registrar_name = $result->name;
    $req_account_username = $result->req_account_username;
    $req_account_password = $result->req_account_password;
    $req_account_id = $result->req_account_id;
    $req_reseller_id = $result->req_reseller_id;
    $req_api_app_name = $result->req_api_app_name;
    $req_api_key = $result->req_api_key;
    $req_api_secret = $result->req_api_secret;
    $req_ip_address = $result->req_ip_address;
    $lists_domains = $result->lists_domains;
    $ret_expiry_date = $result->ret_expiry_date;
    $ret_dns_servers = $result->ret_dns_servers;
    $ret_privacy_status = $result->ret_privacy_status;
    $ret_autorenewal_status = $result->ret_autorenewal_status;
    $api_registrar_notes = $result->notes;

    $has_api_support = 1;

}

// A Dynadot account with an API Key and no API Secret still uses Dynadot's legacy API, which Dynadot plans to retire, so
// its API Credentials start with a notice asking for the API Secret (see DomainMOD\DynadotSecretSuggestion)
$uses_dynadot_legacy_api = DomainMOD\DynadotSecretSuggestion::usesLegacyApi($api_registrar_name, $saved_api_key, $saved_api_secret);
// The form's reads are done
if ($draw_snapshot) $pdo->exec("COMMIT");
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
// credentials (only when the registrar has an API), then the notes
ob_start();
$result = $pdo->query("
    SELECT id, `name`
    FROM registrars
    ORDER BY `name` ASC")->fetchAll();

if ($result) {

    echo $form->showDropdownTop('new_registrar_id', _('Registrar'), '', '1', '');

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->id, $row->name, $new_registrar_id);

    }

    echo $form->showDropdownBottom('', 'new_registrar_id');

}

$result = $pdo->query("
    SELECT id, `name`
    FROM owners
    ORDER BY `name` ASC")->fetchAll();

if ($result) {

    echo $form->showDropdownTop('new_owner_id', _('Account Owner'), '', '1', '');

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->id, $row->name, $new_owner_id);

    }

    echo $form->showDropdownBottom('', 'new_owner_id');

}

echo $form->showInputText('new_email_address', _('Email Address') . ' (100)', '', $unsanitize->text($new_email_address), '100', '', '', '', '');
echo $form->showInputText('new_username', _('Username') . ' (100)', '', $unsanitize->text($new_username), '100', '', '1', '', '');
echo $form->showSavedPassword('new_password', _('Password') . ' (255)', $has_saved_password, '255', $new_password_remove, '', $saved_values['password']->isUnreadable());
// A secret Account ID (see $account_id_is_secret) is a saved-value field, like the API Key, and so is a plain one that
// can't be read with this installation's key
if ($account_id_masked) {

    echo $form->showSavedPassword('new_account_id', _('Account ID') . ' (255)', $has_saved_account_id, '255', $new_account_id_remove, '', $account_id_unreadable);

} else {

    echo $form->showInputText('new_account_id', _('Account ID') . ' (255)', '', $unsanitize->text($new_account_id), '255', '', '', '', '');

}
// The switch is one grid item, with the same spacing as the other fields
echo $form->showSwitch(_('Reseller Account') . '?', '', 'new_reseller', $new_reseller, '<div class="mb-3">', '</div>');
echo $form->showInputText('new_reseller_id', _('Reseller ID') . ' (100)', '', $unsanitize->text($new_reseller_id), '100', '', '', '', '');
echo $layout->formSection(_('Account'), 'account', ob_get_clean());

if ($has_api_support >= 1) {

    ob_start();

    if ($uses_dynadot_legacy_api) {
        echo '<div class="domainmod-span-all">' . $system->showMessageWarning(htmlspecialchars(DomainMOD\DynadotSecretSuggestion::editNotice(), ENT_QUOTES, 'UTF-8')) . '</div>';
    }
    // Freenom's API has shut down, so its accounts' API Credentials start with a notice saying so (see DomainMOD\Freenom),
    // in place of the API's requirements and notes, while the fields stay to edit
    $freenom_shut_down = DomainMOD\Freenom::isShutDown($api_registrar_name);
    if ($freenom_shut_down) {
        echo '<div class="domainmod-span-all">' . $system->showMessageWarning(htmlspecialchars(DomainMOD\Freenom::shutDownNote(), ENT_QUOTES, 'UTF-8')) . '</div>';
    }
    if (!$freenom_shut_down) { ?>

    <div class="domainmod-span-all">
        <h3 class="h6"><?php echo _('API Requirements'); ?></h3>
        <p><?php echo sprintf(_('%s requires the following credentials in order to use their API.'), htmlentities($api_registrar_name, ENT_QUOTES, 'UTF-8')); ?></p>
        <ul><?php

        // Each credential the registrar's API needs (its flag, its label, and whether the account is missing it), with
        // a line under it saying it's saved or missing, the same way as Domain Queue step two
        $requirements = array(
            array($req_account_username, _('Registrar Account Username'), $new_username == ''),
            array($req_account_password, _('Registrar Account Password'), !$has_saved_password),
            array($req_account_id, _('Registrar Account ID'), $account_id_masked ? !$has_saved_account_id : $new_account_id == ''),
            array($req_reseller_id, _('Reseller ID'), $new_reseller_id == '' || $new_reseller_id == '0'),
            array($req_api_app_name, _('API Application Name'), $new_api_app_name == ''),
            array($req_api_key, _('API Key'), !$has_saved_api_key),
            array($req_api_secret, _('API Secret'), !$has_saved_api_secret),
            array($req_ip_address, _('Connecting IP Address'), $new_api_ip_id == 0),
        );

        foreach ($requirements as list($is_required, $requirement, $is_missing)) {

            if ($is_required != '1') continue;

            echo '<li>' . $requirement;
            if ($is_missing) {
                echo '<div class="form-text text-danger-emphasis"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> ' . _('Missing') . '</div>';
            } else {
                echo '<div class="form-text text-success-emphasis"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> ' . _('Saved') . '</div>';
            }
            echo '</li>';

        } ?>
        </ul><?php

        if ($api_registrar_notes != '') {

            echo '<h3 class="h6">' . _('Registrar Notes') . '</h3>';
            echo '<p>' . $api_registrar_notes . '</p>';

        } ?>
    </div><?php

    }

    echo $form->showInputText('new_api_app_name', _('API App Name'), '', $unsanitize->text($new_api_app_name), '255', '', '', '', '');
    echo $form->showSavedPassword('new_api_key', _('API Key'), $has_saved_api_key, '255', $new_api_key_remove, '', $saved_values['api_key']->isUnreadable());
    echo $form->showSavedPassword('new_api_secret', _('API Secret'), $has_saved_api_secret, '255', $new_api_secret_remove, '', $saved_values['api_secret']->isUnreadable());

    $result = $pdo->query("
        SELECT id, `name`, ip
        FROM ip_addresses
        ORDER BY `name` ASC")->fetchAll();

    if ($result) {

        echo $form->showDropdownTop('new_api_ip_id', _('API IP Address'), _('The IP address you gave the registrar for API access.') . ' <a href="' . WEB_ROOT . '/assets/add/ip-address.php">' . _('Add an IP address') . '</a>', '', '');

        // TRANSLATORS: The API IP Address menu's choice for an account that doesn't use an IP address.
        echo $form->showDropdownOption('0', _('None'), '0');

        foreach ($result as $row) {

            echo $form->showDropdownOption($row->id, $row->name . ' (' . $row->ip . ')', $new_api_ip_id);

        }

        echo $form->showDropdownBottom('');

    }

    echo $layout->formSection(_('API Credentials'), 'api-credentials', ob_get_clean());

}

ob_start();
echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '<div class="domainmod-span-all">', '</div>');
echo $layout->formSection(_('Notes'), 'notes', ob_get_clean());

echo $form->showInputHidden('new_raid', $raid);
echo $form->showInputHidden('account_id_secret', $account_id_is_secret ? '1' : '0');
echo $form->showInputHidden('account_id_masked', $account_id_masked ? '1' : '0');
echo $form->showInputHidden('api_fingerprint', $draw_api_fingerprint);
echo $form->showInputHidden('account_registrar', $draw_account_registrar);
echo $form->showSubmitButton(_('Save'), '', '');
echo $form->showFormBottom('');

// Its Change History, read-only and outside the form, at the form's width (see ChangeHistoryListColumns::editSection())
echo '<div class="domainmod-form">' . DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'reg_acct', (int) $raid, (int) ($system->authFlags()['admin'] ?? 0) === 1) . '</div>';
$layout->dangerZone(_('Registrar Account'), $new_username, 'registrar-account.php?raid=' . $raid, _('Delete this registrar account'), sprintf(_('This removes %s. It can only be deleted when no domains use it. It can\'t be undone.'), '<strong>' . htmlentities(html_entity_decode($new_username, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '</strong>'), 2);
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
