<?php
/**
 * /assets/edit/ssl-provider-account.php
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
$log = new DomainMOD\Log('/assets/edit/ssl-provider-account.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$assets = new DomainMOD\Assets();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();
$validate = new DomainMOD\Validate();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-edit-ssl-account.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

$sslpaid = (int) ($_GET['sslpaid'] ?? 0);
$new_owner_id = (int) ($_POST['new_owner_id'] ?? 0);
$new_ssl_provider_id = (int) ($_POST['new_ssl_provider_id'] ?? 0);
$new_email_address = isset($_POST['new_email_address']) ? $sanitize->text($_POST['new_email_address']) : '';
$new_username = isset($_POST['new_username']) ? $sanitize->text($_POST['new_username']) : '';
$new_password = isset($_POST['new_password']) ? $sanitize->text($_POST['new_password']) : '';
// A typed value wins over its Remove box, so the box only counts when nothing is typed (and a form shown again
// after a failed save doesn't tick it under a value that has to be typed again)
$new_password_remove = (int) ($_POST['new_password_remove'] ?? 0) === 1 && $new_password === '';
$new_reseller = (int) ($_POST['new_reseller'] ?? 0);
$new_reseller_id = isset($_POST['new_reseller_id']) ? $sanitize->text($_POST['new_reseller_id']) : '';
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';
$new_sslpaid = (int) ($_POST['new_sslpaid'] ?? 0);

if ($del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the edit page, so the POST never draws it
    $edit_page = WEB_ROOT . '/assets/edit/ssl-provider-account.php?sslpaid=' . $sslpaid;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    /*
     * The account's row is locked first, in a REPEATABLE READ transaction (set here, so a server default of
     * SERIALIZABLE can't turn the check below into a locking read), so the check sees every certificate committed
     * before the lock was granted, and an SSL Bulk Updater apply holding its shared lock on this row finishes first
     */
    $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
    $pdo->beginTransaction();

    try {

        // One asset action, with the deleted account's snapshot, which leaves its secrets out (see DomainMOD\ChangeHistory)
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);

        // Only the account's own row is locked (the SSL Queue locks providers before accounts, so locking them here too
        // could deadlock with an import), and the names for the message are read after it
        $stmt = $pdo->prepare("
            SELECT id
            FROM ssl_accounts
            WHERE id = :sslpaid
            FOR UPDATE");
        $stmt->bindValue('sslpaid', $sslpaid, PDO::PARAM_INT);
        $stmt->execute();
        $account_exists = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        $result = false;
        if ($account_exists) {
            $stmt = $pdo->prepare("
                SELECT a.username AS username, o.name AS owner_name, p.name AS ssl_provider_name
                FROM ssl_accounts AS a
                LEFT JOIN owners AS o ON o.id = a.owner_id
                LEFT JOIN ssl_providers AS p ON p.id = a.ssl_provider_id
                WHERE a.id = :sslpaid");
            $stmt->bindValue('sslpaid', $sslpaid, PDO::PARAM_INT);
            $stmt->execute();
            $result = $stmt->fetch();
            $stmt->closeCursor();
        }

        if (!$result) {

            // already deleted, or the link was changed
            $pdo->rollback();
            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That SSL provider account no longer exists.') . '<BR>';
            header("Location: ../ssl-accounts.php");
            exit;

        }

        $stmt = $pdo->prepare("
            SELECT account_id
            FROM ssl_certs
            WHERE account_id = :sslpaid
            LIMIT 1");
        $stmt->bindValue('sslpaid', $sslpaid, PDO::PARAM_INT);
        $stmt->execute();
        $existing_ssl_certs = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        if ($existing_ssl_certs) {

            $pdo->rollback();
            $_SESSION['s_message_danger'] .= _('This SSL Account has SSL certificates associated with it and cannot be deleted.') . '<BR>';

        } else {

            $temp_username = $result->username;
            $temp_owner_name = $result->owner_name;
            $temp_ssl_provider_name = $result->ssl_provider_name;

            $history_op->deleting('ssl_acct', array($sslpaid));
            $stmt = $pdo->prepare("
                DELETE FROM ssl_accounts
                WHERE id = :sslpaid");
            $stmt->bindValue('sslpaid', $sslpaid, PDO::PARAM_INT);
            $stmt->execute();

            $history_op->finish();
            $pdo->commit();

            $_SESSION['s_message_success'] .= sprintf(_('SSL Account %s (%s, %s) deleted'), $temp_username, $temp_ssl_provider_name, $temp_owner_name) . '<BR>';

            $system->checkExistingAssets();

            header("Location: ../ssl-accounts.php");
            exit;

        }

    } finally {

        if ($pdo->inTransaction()) $pdo->rollBack();

    }

    header('Location: ' . $edit_page);
    exit;

}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');

    if ($validate->text($new_username) && $new_owner_id !== 0 && $new_ssl_provider_id !== 0) {

        try {

            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
            $pdo->beginTransaction();

            // One asset action, started before the account's row is locked, so its wait for the custom field
            // definitions (see DomainMOD\ChangeHistory::start()) never holds the account, as the SSL Queue starts its
            // action first too
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id'], 'ssl_account_edit');
            // A move to another provider gives the account's certificates that provider's fees (see below), so the
            // fee-change lock comes first, before any certificate is locked, as every fee writer takes it
            $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));
            // Then the settings lock, before the account and its provider, since the password is sealed below (see
            // DomainMOD\KeyState)
            $credential_writer = DomainMOD\KeyState::writer($pdo);

            // the record may have been deleted while the form was open; then nothing is saved
            $stmt = $pdo->prepare("
                SELECT id
                FROM ssl_accounts
                WHERE id = :record_id");
            $stmt->bindValue('record_id', $new_sslpaid, PDO::PARAM_INT);
            $stmt->execute();
            $record_exists = $stmt->fetchColumn();
            $stmt->closeCursor();

            if (!$record_exists) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That SSL provider account no longer exists.') . '<BR>';
                header("Location: ../ssl-accounts.php");
                exit;

            }

            // The SSL provider chosen may have been deleted while the form was open. The read holds a shared lock on
            // its row, so a provider delete (which locks the row first) waits for this save and then finds the account,
            // or this save waits for the delete and then finds nothing, and nothing is saved.
            $stmt = $pdo->prepare("
                SELECT id
                FROM ssl_providers
                WHERE id = :new_ssl_provider_id
                LOCK IN SHARE MODE");
            $stmt->bindValue('new_ssl_provider_id', $new_ssl_provider_id, PDO::PARAM_INT);
            $stmt->execute();
            $provider_exists = $stmt->fetchColumn();
            $stmt->closeCursor();

            if (!$provider_exists) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('The SSL provider you chose no longer exists. Please choose another one.') . '<BR>';
                header("Location: ssl-provider-account.php?sslpaid=" . urlencode($new_sslpaid));
                exit;

            }


            // An empty Password field keeps the saved password, so the column is only set when one is typed or its
            // Remove box is ticked
            $password_to_store = DomainMOD\Form::savedSecretToStore($new_password, $new_password_remove);
            if ($password_to_store !== null) $password_to_store = $credential_writer->store('ssl_accounts', 'password', $new_sslpaid, $password_to_store);
            $password_column = $password_to_store !== null ? '`password` = :new_password,' : '';

            // The account's own row in the same action (its secrets and notes as Changed only)
            $history_account = $history_op->capture('ssl_acct', array($new_sslpaid));
            $stmt = $pdo->prepare("
                UPDATE ssl_accounts
                SET owner_id = :new_owner_id,
                    ssl_provider_id = :new_ssl_provider_id,
                    email_address = :new_email_address,
                    username = :new_username,
                    " . $password_column . "
                    reseller = :new_reseller,
                    reseller_id = :new_reseller_id,
                    notes = :new_notes,
                    update_time = :timestamp
                WHERE id = :new_sslpaid");
            $stmt->bindValue('new_owner_id', $new_owner_id, PDO::PARAM_INT);
            $stmt->bindValue('new_ssl_provider_id', $new_ssl_provider_id, PDO::PARAM_INT);
            $stmt->bindValue('new_email_address', $new_email_address, PDO::PARAM_STR);
            $stmt->bindValue('new_username', $new_username, PDO::PARAM_STR);
            if ($password_to_store !== null) $stmt->bindValue('new_password', $password_to_store, PDO::PARAM_STR);
            $stmt->bindValue('new_reseller', $new_reseller, PDO::PARAM_INT);
            $stmt->bindValue('new_reseller_id', $new_reseller_id, PDO::PARAM_STR);
            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
            $timestamp = $time->stamp();
            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
            $stmt->bindValue('new_sslpaid', $new_sslpaid, PDO::PARAM_INT);
            $stmt->execute();
            $history_op->compare($history_account);

            /*
             * The account's items, captured and locked after the account's own row is saved (the SSL Queue also locks an
             * account before its items), before the account moves them to its new owner or SSL provider, so the Change History
             * records each one that changes, in the asset action started above
             */
            // The account's items a keyset page of 1,000 at a time: locked, captured, moved, and compared, so PHP holds one
            // page at once however large the account is
            $history_last = 0;
            do {
                $stmt = $pdo->prepare("
                    SELECT id
                    FROM ssl_certs
                    WHERE account_id = :account_id
                      AND id > :last_id
                    ORDER BY id
                    LIMIT 1000
                    FOR UPDATE");
                $stmt->bindValue('account_id', $new_sslpaid, PDO::PARAM_INT);
                $stmt->bindValue('last_id', $history_last, PDO::PARAM_INT);
                $stmt->execute();
                $history_chunk = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
                $stmt->closeCursor();
                if (!$history_chunk) break;
                $history_last = end($history_chunk);

                $history_before = $history_op->capture('ssl', $history_chunk, array('account_id', 'owner_id', 'ssl_provider_id', 'total_cost'), false);
                $stmt = $pdo->prepare("
                    UPDATE ssl_certs
                    SET owner_id = :new_owner_id,
                        ssl_provider_id = :new_ssl_provider_id
                    WHERE account_id = :new_sslpaid
                      AND id IN (" . implode(',', $history_chunk) . ")");
                $stmt->bindValue('new_owner_id', $new_owner_id, PDO::PARAM_INT);
                $stmt->bindValue('new_ssl_provider_id', $new_ssl_provider_id, PDO::PARAM_INT);
                $stmt->bindValue('new_sslpaid', $new_sslpaid, PDO::PARAM_INT);
                $stmt->execute();
                // Each certificate's fee for its provider and type by the shared rules (see DomainMOD\FeeAssign::resolve()):
                // one that stays with its provider keeps its valid fee, and one that moves gets the new provider's fee for
                // its type, or none, with its cost worked out again
                DomainMOD\FeeAssign::resolve($pdo, 'ssl', " AND account_id = :scope_sslpaid AND id IN (" . implode(',', $history_chunk) . ")",
                    array('scope_sslpaid' => (int) $new_sslpaid));
                $history_op->compare($history_before);
            } while (count($history_chunk) === 1000);

            $sslpaid = $new_sslpaid;

            $temp_ssl_provider = $assets->getSslProvider($new_ssl_provider_id);
            $temp_owner = $assets->getOwner($new_owner_id);

            $history_op->finish();

            if ($pdo->InTransaction()) $pdo->commit();

            $_SESSION['s_message_success'] .= sprintf(_('SSL Account %s (%s, %s) updated'), $new_username, $temp_ssl_provider, $temp_owner) . '<BR>';

            header("Location: ../ssl-accounts.php");
            exit;

        } catch (DomainMOD\CredentialSaveException $e) {

            // A password that couldn't be stored (see DomainMOD\CredentialWriter): nothing is saved
            if ($pdo->InTransaction()) $pdo->rollback();
            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
            header("Location: ssl-provider-account.php?sslpaid=" . urlencode($new_sslpaid));
            exit;

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to update SSL provider account';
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

        if ($new_ssl_provider_id === 0) {

            $form->addFieldError('new_ssl_provider_id', _('Choose the SSL Provider'));

        }

        if (!$validate->text($new_username)) {
            $form->addFieldError('new_username', _('Enter a username'));
        }

        // A typed password isn't put back in the field, so it has to be typed again
        if ($new_password !== '') {
            $form->addFieldError('new_password', _('Enter the new value again'));
        }

    }

} else {

    $stmt = $pdo->prepare("
        SELECT owner_id, ssl_provider_id, email_address, username, reseller, reseller_id, notes
        FROM ssl_accounts
        WHERE id = :sslpaid");
    $stmt->bindValue('sslpaid', $sslpaid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $new_owner_id = $result->owner_id;
        $new_ssl_provider_id = $result->ssl_provider_id;
        $new_email_address = $result->email_address;
        $new_username = $result->username;
        $new_reseller = $result->reseller;
        $new_reseller_id = $result->reseller_id;
        $new_notes = $result->notes;

    } else {

        // An SSL provider account that doesn't exist (deleted, or a mistyped or made-up link) goes back to the list
        // with a message, rather than an empty form
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That SSL provider account no longer exists.') . '<BR>';
        header("Location: ../ssl-accounts.php");
        exit;

    }

}

// Whether the account has a saved password, for the Password field's note (the field itself never shows it), and
// whether it can be read with this installation's key (see DomainMOD\SecretBox)
$stmt = $pdo->prepare("
    SELECT `password`
    FROM ssl_accounts
    WHERE id = :sslpaid");
$stmt->bindValue('sslpaid', $sslpaid, PDO::PARAM_INT);
$stmt->execute();
$saved_password = DomainMOD\SecretBox::open((string) $stmt->fetchColumn(), DomainMOD\SecretBox::context('ssl_accounts', 'password', $sslpaid));
$stmt->closeCursor();
$has_saved_password = !$saved_password->isEmpty();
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
$result = $pdo->query("
    SELECT id, `name`
    FROM ssl_providers
    ORDER BY `name` ASC")->fetchAll();

if ($result) {

    echo $form->showDropdownTop('new_ssl_provider_id', _('SSL Provider'), '', '1', '');

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->id, $row->name, $new_ssl_provider_id);

    }

    echo $form->showDropdownBottom('', 'new_ssl_provider_id');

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
echo $form->showSavedPassword('new_password', _('Password') . ' (255)', $has_saved_password, '255', $new_password_remove, '', $saved_password->isUnreadable());
// The switch is one grid item, with the same spacing as the other fields
echo $form->showSwitch(_('Reseller Account') . '?', '', 'new_reseller', $new_reseller, '<div class="mb-3">', '</div>');
echo $form->showInputText('new_reseller_id', _('Reseller ID') . ' (100)', '', $unsanitize->text($new_reseller_id), '100', '', '', '', '');
echo $layout->formSection(_('Account'), 'account', ob_get_clean());

ob_start();
echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '<div class="domainmod-span-all">', '</div>');
echo $layout->formSection(_('Notes'), 'notes', ob_get_clean());

echo $form->showInputHidden('new_sslpaid', $sslpaid);
echo $form->showSubmitButton(_('Save'), '', '');
echo $form->showFormBottom('');

// Its Change History, read-only and outside the form, at the form's width (see ChangeHistoryListColumns::editSection())
echo '<div class="domainmod-form">' . DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'ssl_acct', (int) $sslpaid, (int) ($system->authFlags()['admin'] ?? 0) === 1) . '</div>';
$layout->dangerZone(_('SSL Provider Account'), $new_username, 'ssl-provider-account.php?sslpaid=' . $sslpaid, _('Delete this SSL provider account'), sprintf(_('This removes %s. It can only be deleted when no SSL certificates use it. It can\'t be undone.'), '<strong>' . htmlentities(html_entity_decode($new_username, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '</strong>'), 2);
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
