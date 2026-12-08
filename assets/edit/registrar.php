<?php
/**
 * /assets/edit/registrar.php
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
$log = new DomainMOD\Log('/assets/edit/registrar.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();
$validate = new DomainMOD\Validate();
$queue = new DomainMOD\DomainQueue();
$api = new DomainMOD\Api();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-edit-registrar.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

$rid = (int) ($_REQUEST['rid'] ?? 0);
$new_registrar = isset($_POST['new_registrar']) ? $sanitize->text($_POST['new_registrar']) : '';
$new_url = isset($_POST['new_url']) ? $sanitize->text($_POST['new_url']) : '';
$new_api_registrar_id = (int) ($_POST['new_api_registrar_id'] ?? 0);
// RDAP is a Domain Queue source, not a registrar's API, so it can't be chosen here
if ($new_api_registrar_id !== 0 && $new_api_registrar_id === $queue->getRdapApiRegistrarId()) $new_api_registrar_id = 0;
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';

if ($del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the edit page, so the POST never draws it
    $edit_page = WEB_ROOT . '/assets/edit/registrar.php?rid=' . $rid;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    // The delete form posts only del and the token, so the success message's name comes from the row
    $stmt = $pdo->prepare("
        SELECT `name`
        FROM registrars
        WHERE id = :rid");
    $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
    $stmt->execute();
    $new_registrar = (string) $stmt->fetchColumn();
    $stmt->closeCursor();

    $existing_registrar_accounts = 0;
    $existing_domains = 0;

    $stmt = $pdo->prepare("
        SELECT registrar_id
        FROM registrar_accounts
        WHERE registrar_id = :rid
        LIMIT 1");
    $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetchColumn();

    if ($result) {

        $existing_registrar_accounts = 1;

    }

    $stmt = $pdo->prepare("
        SELECT registrar_id
        FROM domains
        WHERE registrar_id = :rid
        LIMIT 1");
    $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetchColumn();

    if ($result) {

        $existing_domains = 1;

    }

    if ($existing_registrar_accounts > 0 || $existing_domains > 0) {

        if ($existing_registrar_accounts > 0) $_SESSION['s_message_danger'] .= _('This Registrar has Registrar Accounts associated with it and cannot be deleted.') . '<BR>';
        if ($existing_domains > 0) $_SESSION['s_message_danger'] .= _('This Registrar has domains associated with it and cannot be deleted.') . '<BR>';

    } else {

        try {

            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
            $pdo->beginTransaction();

            /*
             * The checks above run again inside the transaction, as locking reads. This registrar's own row is locked
             * first (below), then the items still using it, then the items pointing at this registrar's fees (captured
             * for the Change History, whose costs lose their currency when those fees go), and only then the assets.
             * Apart from the registrar's row, that's the lock order every writer uses. Each check that finds something
             * refuses with the same message as above.
             */
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id'], 'registrar_delete');
            // One fee change at a time (the fee pages take the same lock first), so they never deadlock
            $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));
            $history_refused = '';
            // The registrar's own row is locked first, so an account save holding a lock on it (the registrar account
            // add and edit pages) finishes before the checks below, and one that starts later waits, then finds no
            // registrar if the delete goes ahead
            $stmt = $pdo->prepare("
                SELECT id
                FROM registrars
                WHERE id = :rid
                FOR UPDATE");
            $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
            $stmt->execute();
            $stmt->closeCursor();
            $stmt = $pdo->prepare("
                SELECT id
                FROM domains
                WHERE registrar_id = :rid
                LIMIT 1
                FOR UPDATE");
            $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
            $stmt->execute();
            if ($stmt->fetchColumn()) $history_refused = _('This Registrar has domains associated with it and cannot be deleted.');
            $stmt->closeCursor();
            $history_costs = $history_refused === '' ? $history_op->captureCosts('domain', " AND i.fee_id IN (SELECT id FROM fees WHERE registrar_id = :history_asset_id)", array('history_asset_id' => $rid)) : null;

            $stmt = $pdo->prepare("
                SELECT id
                FROM registrar_accounts
                WHERE registrar_id = :rid
                LIMIT 1
                FOR UPDATE");
            $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
            $stmt->execute();
            $history_refused = $stmt->fetchColumn() ? _('This Registrar has Registrar Accounts associated with it and cannot be deleted.') : $history_refused;
            $stmt->closeCursor();

            if ($history_refused !== '') {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] .= $history_refused . '<BR>';
                header("Location: registrar.php?rid=" . $rid);
                exit;

            }

            $stmt = $pdo->prepare("
                SELECT id
                FROM fees
                WHERE registrar_id = :rid
                ORDER BY id
                FOR UPDATE");
            $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
            $stmt->execute();
            $history_fee_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $stmt->closeCursor();

            // Each fee the registrar takes with it gets its own delete row, used or not, as does the registrar
            $history_op->deleting('dom_fee', $history_fee_ids);
            $stmt = $pdo->prepare("
                DELETE FROM fees
                WHERE registrar_id = :rid");
            $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
            $stmt->execute();

            $stmt = $pdo->prepare("
                DELETE FROM registrar_accounts
                WHERE registrar_id = :rid");
            $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
            $stmt->execute();

            $history_op->deleting('registrar', array($rid));
            $stmt = $pdo->prepare("
                DELETE FROM registrars
                WHERE id = :rid");
            $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
            $stmt->execute();

            $system->checkExistingAssets();

            $history_op->compareCosts($history_costs);
            $history_op->finish();

            if ($pdo->InTransaction()) $pdo->commit();

            $_SESSION['s_message_success'] .= sprintf(_('Registrar %s deleted'), $new_registrar) . '<BR>';

            header("Location: ../registrars.php");
            exit;

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to delete registrar';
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

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');

    if ($validate->text($new_registrar)) {

        try {

            $pdo->beginTransaction();
            // One asset action, started before the registrar's row is locked (see DomainMOD\ChangeHistory::start())
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);
            // The settings lock first, before the registrar, since an API change can rewrite its accounts' Account IDs
            // (see DomainMOD\KeyState)
            $credential_writer = DomainMOD\KeyState::writer($pdo);

            /*
             * Whether the accounts keep a secret in their Account ID under the registrar's API, read with the
             * registrar's row locked before the API changes, so the accounts can be cleared if the new API doesn't (see
             * Api::clearSecretAccountIds()). The registrar may have been deleted while the form was open, and then
             * nothing is saved: a delete locks the row too, so this save waits for it and then finds nothing.
             */
            $stmt = $pdo->prepare("
                SELECT id
                FROM registrars
                WHERE id = :rid
                FOR UPDATE");
            $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
            $stmt->execute();
            $record_exists = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

            if (!$record_exists) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That registrar no longer exists.') . '<BR>';
                header("Location: ../registrars.php");
                exit;

            }

            $account_id_was_secret = $api->accountIdIsSecret($rid);

            // The registrar, and its accounts' Account IDs, captured under the old API before the save, so an API switch
            // that clears them records each account it changes (a secret Account ID as Changed only)
            $history_before = $history_op->capture('registrar', array($rid));
            $stmt = $pdo->prepare("
                SELECT id
                FROM registrar_accounts
                WHERE registrar_id = :rid
                ORDER BY id");
            $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
            $stmt->execute();
            $history_account_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $stmt->closeCursor();
            $history_accounts = $history_op->capture('reg_acct', $history_account_ids, array('account_id'));

            $stmt = $pdo->prepare("
                UPDATE registrars
                SET `name` = :new_registrar,
                    url = :new_url,
                    api_registrar_id = :new_api_registrar_id,
                    notes = :new_notes,
                    update_time = :timestamp
                WHERE id = :rid");
            $stmt->bindValue('new_registrar', $new_registrar, PDO::PARAM_STR);
            $stmt->bindValue('new_url', $new_url, PDO::PARAM_STR);
            $stmt->bindValue('new_api_registrar_id', $new_api_registrar_id, PDO::PARAM_INT);
            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
            $timestamp = $time->stamp();
            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
            $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
            $stmt->execute();

            $cleared_accounts = $api->clearSecretAccountIds($rid, $account_id_was_secret);
            // A switch to an API that keeps a secret in the Account ID seals the accounts' sealed Account IDs again as
            // secrets, so they stay readable. One that can't be opened stops the whole change, so none is left sealed
            // with a kind it can no longer be opened with.
            $unreadable_account_ids = $api->resealAccountIdsAsSecret($rid, $account_id_was_secret, $credential_writer);
            if ($unreadable_account_ids) {
                $pdo->rollback();
                $_SESSION['s_message_danger'] .= htmlspecialchars(sprintf(_("The registrar's API wasn't changed, because the saved Account ID of these accounts can't be read with this installation's key: %s. Enter each one again, or remove it, on the account's edit page, then change the API."),
                    implode(', ', array_map(function ($name) { return html_entity_decode($name, ENT_QUOTES, 'UTF-8'); }, $unreadable_account_ids))), ENT_QUOTES, 'UTF-8') . '<BR>';
                header("Location: registrar.php?rid=" . urlencode($rid));
                exit;
            }

            $history_op->compare($history_before);
            $history_op->compare($history_accounts);
            $history_op->finish();

            if ($pdo->InTransaction()) $pdo->commit();

        } catch (DomainMOD\CredentialSaveException $e) {

            // An Account ID that couldn't be stored (see DomainMOD\CredentialWriter): nothing is saved
            if ($pdo->InTransaction()) $pdo->rollback();
            $_SESSION['s_message_danger'] .= htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
            header("Location: registrar.php?rid=" . urlencode($rid));
            exit;

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to update registrar';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

        $_SESSION['s_message_success'] .= sprintf(_('Registrar %s updated'), $new_registrar) . '<BR>';
        if ($cleared_accounts > 0) {
            $_SESSION['s_message_success'] .= sprintf(ngettext("The saved Account ID of %s account was cleared, since it held a secret for the registrar's old API.",
                "The saved Account IDs of %s accounts were cleared, since they held secrets for the registrar's old API.", $cleared_accounts), number_format($cleared_accounts)) . '<BR>';
        }

        header("Location: ../registrars.php");
        exit;

    } else {

        if (!$validate->text($new_registrar)) $form->addFieldError('new_registrar', _('Enter the Registrar name'));

    }

} else {

    $stmt = $pdo->prepare("
        SELECT `name`, url, api_registrar_id, notes
        FROM registrars
        WHERE id = :rid");
    $stmt->bindValue('rid', $rid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $new_registrar = $result->name;
        $new_url = $result->url;
        $new_api_registrar_id = $result->api_registrar_id;
        $new_notes = $result->notes;

    } else {

        // A registrar that doesn't exist (deleted, or a mistyped or made-up link) goes back to the list with a message,
        // rather than an empty form
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That registrar no longer exists.') . '<BR>';
        header("Location: ../registrars.php");
        exit;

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
// The page's actions, drawn in the page header (see Layout::renderPageActions())
$layout->addPageAction(_('Fees'), '../registrar-fees.php?rid=' . $rid, 'bi-cash-coin');

echo $form->showFormTop('');
echo $form->showInputText('new_registrar', _('Registrar Name') . ' (100)', '', $unsanitize->text($new_registrar), '100', '', '1', '', '');
echo $form->showInputText('new_url', _("Registrar's URL") . ' (100)', '', $unsanitize->text($new_url), '100', '', '', '', '');

$result = $pdo->query("
    SELECT id, `name`
    FROM api_registrars
    WHERE `name` != 'RDAP'
    ORDER BY `name` ASC")->fetchAll();

if ($result) {

    // A registrar whose API keeps a secret in its accounts' Account ID (OVH's consumer key) says beforehand that changing
    // the API clears those saved values (see Api::clearSecretAccountIds())
    $api_support_help = _("If you have access to the registrar's API, select it from the list below.");
    if ($api->accountIdIsSecret($rid)) {
        $api_support_help .= ' ' . _("Saving a change away from OVH clears the Account IDs saved in this registrar's accounts, where OVH keeps its consumer keys. If you switch back to OVH, you'll need to enter the keys again.");
    }
    // A registrar that uses Freenom's API, which has shut down, says so (see DomainMOD\Freenom)
    foreach ($result as $row) {
        if ((int) $row->id === (int) $new_api_registrar_id && DomainMOD\Freenom::isShutDown($row->name)) {
            $api_support_help .= ' ' . htmlspecialchars(DomainMOD\Freenom::shutDownNote(), ENT_QUOTES, 'UTF-8');
        }
    }
    echo $form->showDropdownTop('new_api_registrar_id', _('API Support'), $api_support_help, '', '');

    echo $form->showDropdownOption('0', 'n/a', '0');

    foreach ($result as $row) {

        // TRANSLATORS: The API Support menu's choice for a registrar API that has shut down. %s is its name, such as Freenom.
        $api_option_name = DomainMOD\Freenom::isShutDown($row->name) ? sprintf(_('%s (unavailable)'), $row->name) : $row->name;
        echo $form->showDropdownOption($row->id, $api_option_name, $new_api_registrar_id);

    }

    echo $form->showDropdownBottom('');

}

echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '', '');
echo $form->showInputHidden('rid', $rid);
echo $form->showSubmitButton(_('Save'), '', '');
echo $form->showFormBottom('');

// Its Change History, read-only and outside the form, at the form's width (see ChangeHistoryListColumns::editSection())
echo '<div class="domainmod-form">' . DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'registrar', (int) $rid, (int) ($system->authFlags()['admin'] ?? 0) === 1) . '</div>';
$layout->dangerZone(_('Registrar'), $new_registrar, 'registrar.php?rid=' . $rid, _('Delete this registrar'), sprintf(_('This removes %s and its fees. It can only be deleted when it has no registrar accounts or domains. It can\'t be undone.'), '<strong>' . htmlentities(html_entity_decode($new_registrar, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '</strong>'), 2);
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
