<?php
/**
 * /assets/edit/account-owner.php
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
$log = new DomainMOD\Log('/assets/edit/account-owner.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();
$validate = new DomainMOD\Validate();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-edit-owner.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

$oid = (int) ($_GET['oid'] ?? 0);

$new_owner = isset($_POST['new_owner']) ? $sanitize->text($_POST['new_owner']) : '';
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';
$new_oid = (int) ($_POST['new_oid'] ?? 0);

if ($del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the edit page, so the POST never draws it
    $edit_page = WEB_ROOT . '/assets/edit/account-owner.php?oid=' . $oid;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    // The delete form posts only del and the token, so the success message's name comes from the row
    $stmt = $pdo->prepare("
        SELECT `name`
        FROM owners
        WHERE id = :oid");
    $stmt->bindValue('oid', $oid, PDO::PARAM_INT);
    $stmt->execute();
    $new_owner = (string) $stmt->fetchColumn();
    $stmt->closeCursor();

    /*
     * Once the database has the hosting tables, the checks and the delete hold the hosting lock, so a hosting service or
     * hosting account can't be given this owner between the two
     */
    $hosting_available = DomainMOD\Hosting::isAvailable($pdo);
    if ($hosting_available && !DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {

        $_SESSION['s_message_danger'] .= DomainMOD\Hosting::busyMessage() . '<BR>';
        header("Location: account-owner.php?oid=" . $oid);
        exit;

    }

    $deleted = false;

    try {

        $existing_registrar_accounts = 0;
        $existing_ssl_accounts = 0;
        $existing_domains = 0;
        $existing_ssl_certs = 0;
        $existing_hosting_provider_accounts = 0;
        $existing_hosting_services = 0;

        if ($hosting_available) {

            $stmt = $pdo->prepare("
                SELECT (SELECT COUNT(*) FROM hosting_provider_accounts WHERE owner_id = :oid_a) AS provider_accounts,
                       (SELECT COUNT(*) FROM hosting_services WHERE owner_id = :oid_b) AS hosting_services");
            $stmt->bindValue('oid_a', $oid, PDO::PARAM_INT);
            $stmt->bindValue('oid_b', $oid, PDO::PARAM_INT);
            $stmt->execute();
            $result = $stmt->fetch();
            $stmt->closeCursor();

            $existing_hosting_provider_accounts = (int) $result->provider_accounts > 0 ? 1 : 0;
            $existing_hosting_services = (int) $result->hosting_services > 0 ? 1 : 0;

        }

        $stmt = $pdo->prepare("
            SELECT owner_id
            FROM registrar_accounts
            WHERE owner_id = :oid
            LIMIT 1");
        $stmt->bindValue('oid', $oid, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if ($result) {

            $existing_registrar_accounts = 1;

        }

        $stmt = $pdo->prepare("
            SELECT owner_id
            FROM ssl_accounts
            WHERE owner_id = :oid
            LIMIT 1");
        $stmt->bindValue('oid', $oid, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if ($result) {

            $existing_ssl_accounts = 1;

        }

        $stmt = $pdo->prepare("
            SELECT owner_id
            FROM domains
            WHERE owner_id = :oid
            LIMIT 1");
        $stmt->bindValue('oid', $oid, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if ($result) {

            $existing_domains = 1;

        }

        $stmt = $pdo->prepare("
            SELECT owner_id
            FROM ssl_certs
            WHERE owner_id = :oid
            LIMIT 1");
        $stmt->bindValue('oid', $oid, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if ($result) {

            $existing_ssl_certs = 1;

        }

        if ($existing_registrar_accounts > 0 || $existing_ssl_accounts > 0 || $existing_domains > 0 ||
            $existing_ssl_certs > 0 || $existing_hosting_provider_accounts > 0 || $existing_hosting_services > 0
        ) {

            if ($existing_registrar_accounts > 0) {
                $_SESSION['s_message_danger'] .= _('This Owner has registrar accounts associated with it and cannot be deleted.') . '<BR>';
            }

            if ($existing_domains > 0) {
                $_SESSION['s_message_danger'] .= _('This Owner has domains associated with it and cannot be deleted.') . '<BR>';
            }

            if ($existing_ssl_accounts > 0) {
                $_SESSION['s_message_danger'] .= _('This Owner has SSL accounts associated with it and cannot be deleted.') . '<BR>';
            }

            if ($existing_ssl_certs > 0) {
                $_SESSION['s_message_danger'] .= _('This Owner has SSL certificates associated with it and cannot be deleted.') . '<BR>';
            }

            if ($existing_hosting_provider_accounts > 0) {
                $_SESSION['s_message_danger'] .= _('This Owner has hosting accounts associated with it and cannot be deleted.') . '<BR>';
            }

            if ($existing_hosting_services > 0) {
                $_SESSION['s_message_danger'] .= _('This Owner has hosting services associated with it and cannot be deleted.') . '<BR>';
            }

        } else {

            try {

                $pdo->beginTransaction();
                // One asset action, with the deleted row's snapshot (see DomainMOD\ChangeHistory)
                $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);
                $history_op->deleting('owner', array($oid));

                $stmt = $pdo->prepare("
                    DELETE FROM owners
                    WHERE id = :oid");
                $stmt->bindValue('oid', $oid, PDO::PARAM_INT);
                $stmt->execute();

                $history_op->finish();
                if ($pdo->InTransaction()) $pdo->commit();

            } catch (Exception $e) {

                if ($pdo->InTransaction()) $pdo->rollback();

                $log_message = 'Unable to delete owner';
                $log_extra = array('Error' => $e);
                $log->critical($log_message, $log_extra);

                // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                throw $e;

            }

            $deleted = true;

        }

    } finally {

        if ($hosting_available) DomainMOD\Hosting::unlock($pdo);

    }

    if ($deleted) {

        $_SESSION['s_message_success'] .= sprintf(_('Owner %s deleted'), $new_owner) . '<BR>';

        header("Location: ../account-owners.php");
        exit;

    }

    header('Location: ' . $edit_page);
    exit;

}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');

    if ($validate->text($new_owner)) {

        try {

            $pdo->beginTransaction();
            // One asset action: the row is captured before the save and compared after it (see DomainMOD\ChangeHistory)
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);

            // The owner may have been deleted while the form was open, and then nothing is saved. Its row is locked,
            // as a delete locks it, so a delete waits for this save, or this save waits for the delete and then finds
            // nothing
            $stmt = $pdo->prepare("
                SELECT id
                FROM owners
                WHERE id = :new_oid
                FOR UPDATE");
            $stmt->bindValue('new_oid', $new_oid, PDO::PARAM_INT);
            $stmt->execute();
            $record_exists = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

            if (!$record_exists) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That owner no longer exists.') . '<BR>';
                header("Location: ../account-owners.php");
                exit;

            }

            $history_before = $history_op->capture('owner', array($new_oid));

            $stmt = $pdo->prepare("
                UPDATE owners
                SET `name` = :new_owner,
                    notes = :new_notes,
                    update_time = :timestamp
                WHERE id = :new_oid");
            $stmt->bindValue('new_owner', $new_owner, PDO::PARAM_STR);
            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
            $timestamp = $time->stamp();
            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
            $stmt->bindValue('new_oid', $new_oid, PDO::PARAM_INT);
            $stmt->execute();
            $history_op->compare($history_before);

            $history_op->finish();
            if ($pdo->InTransaction()) $pdo->commit();

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to update owner';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

        $oid = $new_oid;

        $_SESSION['s_message_success'] .= sprintf(_('Owner %s updated'), $new_owner) . '<BR>';

        header("Location: ../account-owners.php");
        exit;

    } else {

        $form->addFieldError('new_owner', _("Enter the owner's name"));

    }

} else {

    $stmt = $pdo->prepare("
        SELECT `name`, notes
        FROM owners
        WHERE id = :oid");
    $stmt->bindValue('oid', $oid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $new_owner = $result->name;
        $new_notes = $result->notes;

    } else {

        // An owner that doesn't exist (deleted, or a mistyped or made-up link) goes back to the list with a message,
        // rather than an empty form
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That owner no longer exists.') . '<BR>';
        header("Location: ../account-owners.php");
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
echo $form->showFormTop('');
echo $form->showInputText('new_owner', _('Owner Name') . ' (100)', '', $unsanitize->text($new_owner), '100', '', '1', '', '');
echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '', '');
echo $form->showInputHidden('new_oid', $oid);
echo $form->showSubmitButton(_('Save'), '', '');
echo $form->showFormBottom('');

// Once the database has the hosting tables, hosting accounts and hosting services block the delete too
$owner_name_html = '<strong>' . htmlentities(html_entity_decode($new_owner, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '</strong>';
if (DomainMOD\Hosting::isAvailable($pdo)) {
    $owner_delete_text = sprintf(_('This removes %s. It can only be deleted when it has no registrar accounts, hosting accounts, SSL accounts, domains, hosting services, or SSL certificates. It can\'t be undone.'), $owner_name_html);
} else {
    $owner_delete_text = sprintf(_('This removes %s. It can only be deleted when it has no registrar accounts, SSL accounts, domains, or SSL certificates. It can\'t be undone.'), $owner_name_html);
}
// Its Change History, read-only and outside the form, at the form's width (see ChangeHistoryListColumns::editSection())
echo '<div class="domainmod-form">' . DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'owner', (int) $oid, (int) ($system->authFlags()['admin'] ?? 0) === 1) . '</div>';
$layout->dangerZone(_('Owner'), $new_owner, 'account-owner.php?oid=' . $oid, _('Delete this owner'), $owner_delete_text, 2);
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
