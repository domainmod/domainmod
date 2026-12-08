<?php
/**
 * /assets/edit/category.php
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
$log = new DomainMOD\Log('/assets/edit/category.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();
$validate = new DomainMOD\Validate();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-edit-category.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

$pcid = (int) ($_GET['pcid'] ?? 0);

$new_category = isset($_REQUEST['new_category']) ? $sanitize->text($_REQUEST['new_category']) : '';
$new_stakeholder = isset($_REQUEST['new_stakeholder']) ? $sanitize->text($_REQUEST['new_stakeholder']) : '';
$new_notes = isset($_REQUEST['new_notes']) ? $sanitize->text($_REQUEST['new_notes']) : '';
$new_pcid = (int) ($_REQUEST['new_pcid'] ?? 0);

if ($del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the edit page, so the POST never draws it
    $edit_page = WEB_ROOT . '/assets/edit/category.php?pcid=' . $pcid;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    // The delete form posts only del and the token, so the success message's name comes from the row
    $stmt = $pdo->prepare("
        SELECT `name`
        FROM categories
        WHERE id = :pcid");
    $stmt->bindValue('pcid', $pcid, PDO::PARAM_INT);
    $stmt->execute();
    $new_category = (string) $stmt->fetchColumn();
    $stmt->closeCursor();

    /*
     * Once the database has the hosting tables, the checks and the delete hold the hosting lock, so a hosting service
     * can't be given this category between the two
     */
    $hosting_available = DomainMOD\Hosting::isAvailable($pdo);
    if ($hosting_available && !DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {

        $_SESSION['s_message_danger'] .= DomainMOD\Hosting::busyMessage() . '<BR>';
        header("Location: category.php?pcid=" . $pcid);
        exit;

    }

    $deleted = false;

    try {

        /*
         * The asset's row is locked first, in a REPEATABLE READ transaction (set here, so a server default of
         * SERIALIZABLE can't turn the checks below into locking reads), so the checks see everything committed before
         * the lock was granted, and an SSL Bulk Updater apply holding its shared lock on this row finishes first
         */
        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
        $pdo->beginTransaction();
        // One asset action, with the deleted row's snapshot (see DomainMOD\ChangeHistory)
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);
        $stmt = $pdo->prepare("
            SELECT id
            FROM categories
            WHERE id = :pcid
            FOR UPDATE");
        $stmt->bindValue('pcid', $pcid, PDO::PARAM_INT);
        $stmt->execute();
        $stmt->closeCursor();

        $stmt = $pdo->prepare("
            SELECT cat_id
            FROM domains
            WHERE cat_id = :pcid
            LIMIT 1");
        $stmt->bindValue('pcid', $pcid, PDO::PARAM_INT);
        $stmt->execute();
        $existing_domains = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        $existing_hosting_services = false;

        if ($hosting_available) {

            $stmt = $pdo->prepare("
                SELECT id
                FROM hosting_services
                WHERE cat_id = :pcid
                LIMIT 1");
            $stmt->bindValue('pcid', $pcid, PDO::PARAM_INT);
            $stmt->execute();
            $existing_hosting_services = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

        }

        $stmt = $pdo->prepare("
            SELECT id
            FROM ssl_certs
            WHERE cat_id = :pcid
            LIMIT 1");
        $stmt->bindValue('pcid', $pcid, PDO::PARAM_INT);
        $stmt->execute();
        $existing_ssl_certs = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        if ($existing_domains || $existing_hosting_services || $existing_ssl_certs) {

            if ($existing_domains) $_SESSION['s_message_danger'] .= _('This Category has domains associated with it and cannot be deleted.') . '<BR>';
            if ($existing_hosting_services) $_SESSION['s_message_danger'] .= _('This Category has hosting services associated with it and cannot be deleted.') . '<BR>';
            if ($existing_ssl_certs) $_SESSION['s_message_danger'] .= _('This Category has SSL certificates associated with it and cannot be deleted.') . '<BR>';

        } else {

            $history_op->deleting('category', array($pcid));
            $stmt = $pdo->prepare("
                DELETE FROM categories
                WHERE id = :pcid");
            $stmt->bindValue('pcid', $pcid, PDO::PARAM_INT);
            $stmt->execute();

            $deleted = true;

        }

        $history_op->finish();
        $pdo->commit();

    } finally {

        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($hosting_available) DomainMOD\Hosting::unlock($pdo);

    }

    if ($deleted) {

        $_SESSION['s_message_success'] .= sprintf(_('Category %s deleted'), $new_category) . '<BR>';

        header("Location: ../categories.php");
        exit;

    }

    header('Location: ' . $edit_page);
    exit;

}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');

    if ($validate->text($new_category)) {

        try {

            $pdo->beginTransaction();
            // One asset action: the row is captured before the save and compared after it (see DomainMOD\ChangeHistory)
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);

            // The category may have been deleted while the form was open, and then nothing is saved. Its row is locked,
            // as a delete locks it, so a delete waits for this save, or this save waits for the delete and then finds
            // nothing
            $stmt = $pdo->prepare("
                SELECT id
                FROM categories
                WHERE id = :new_pcid
                FOR UPDATE");
            $stmt->bindValue('new_pcid', $new_pcid, PDO::PARAM_INT);
            $stmt->execute();
            $record_exists = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

            if (!$record_exists) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That category no longer exists.') . '<BR>';
                header("Location: ../categories.php");
                exit;

            }

            $history_before = $history_op->capture('category', array($new_pcid));

            $stmt = $pdo->prepare("
                UPDATE categories
                SET `name` = :new_category,
                    stakeholder = :new_stakeholder,
                    notes = :new_notes,
                    update_time = :timestamp
                WHERE id = :new_pcid");
            $stmt->bindValue('new_category', $new_category, PDO::PARAM_STR);
            $stmt->bindValue('new_stakeholder', $new_stakeholder, PDO::PARAM_STR);
            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
            $timestamp = $time->stamp();
            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
            $stmt->bindValue('new_pcid', $new_pcid, PDO::PARAM_INT);
            $stmt->execute();
            $history_op->compare($history_before);

            $history_op->finish();
            if ($pdo->InTransaction()) $pdo->commit();

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to update category';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

        $pcid = $new_pcid;

        $_SESSION['s_message_success'] .= sprintf(_('Category %s updated'), $new_category) . '<BR>';

        header("Location: ../categories.php");
        exit;

    } else {

        $form->addFieldError('new_category', _('Enter the Category name'));

    }

} else {

    $stmt = $pdo->prepare("
        SELECT `name`, stakeholder, notes
        FROM categories
        WHERE id = :pcid");
    $stmt->bindValue('pcid', $pcid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $new_category = $result->name;
        $new_stakeholder = $result->stakeholder;
        $new_notes = $result->notes;

    } else {

        // A category that doesn't exist (deleted, or a mistyped or made-up link) goes back to the list with a message,
        // rather than an empty form
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That category no longer exists.') . '<BR>';
        header("Location: ../categories.php");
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
echo $form->showInputText('new_category', _('Category Name') . ' (150)', '', $unsanitize->text($new_category), '150', '', '1', '', '');
echo $form->showInputText('new_stakeholder', _('Stakeholder') . ' (100)', '', $unsanitize->text($new_stakeholder), '100', '', '', '', '');
echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '', '');
echo $form->showInputHidden('new_pcid', $pcid);
echo $form->showSubmitButton(_('Save'), '', '');
echo $form->showFormBottom('');

// Its Change History, read-only and outside the form, at the form's width (see ChangeHistoryListColumns::editSection())
echo '<div class="domainmod-form">' . DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'category', (int) $pcid, (int) ($system->authFlags()['admin'] ?? 0) === 1) . '</div>';
$layout->dangerZone(_('Category'), $new_category, 'category.php?pcid=' . $pcid, _('Delete this category'), (DomainMOD\Hosting::isAvailable($pdo) ? sprintf(_('This removes %s. It can only be deleted when no domains, hosting services, or SSL certificates use it. It can\'t be undone.'), '<strong>' . htmlentities(html_entity_decode($new_category, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '</strong>') : sprintf(_('This removes %s. It can only be deleted when no domains or SSL certificates use it. It can\'t be undone.'), '<strong>' . htmlentities(html_entity_decode($new_category, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '</strong>')), 2);
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
