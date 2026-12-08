<?php
/**
 * /assets/edit/marketplace.php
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
$log = new DomainMOD\Log('/assets/edit/marketplace.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-edit-marketplace.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

// The Marketplaces list comes with the 5.01.0 update (see DomainMOD\DomainInvesting)
$available = DomainMOD\DomainInvesting::isAvailable($pdo);

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

$mpid = (int) ($_GET['mpid'] ?? 0);

$posted_name = is_scalar($_POST['new_marketplace'] ?? null) ? trim((string) $_POST['new_marketplace']) : '';
$posted_url = is_scalar($_POST['new_url'] ?? null) ? trim((string) $_POST['new_url']) : '';
$new_marketplace = $sanitize->text($posted_name);
$new_url = $sanitize->text($posted_url);
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';
$new_mpid = (int) ($_POST['new_mpid'] ?? 0);

if ($available && $del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the edit page, so the POST never draws it
    $edit_page = WEB_ROOT . '/assets/edit/marketplace.php?mpid=' . $mpid;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    // A form drawn before a restore can't delete whichever marketplace the restore put at the same id
    if (!DomainMOD\DomainInvesting::generationHolds($_POST['new_generation'] ?? '')) {
        $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
        header('Location: ' . WEB_ROOT . '/assets/marketplaces.php');
        exit;
    }

    $deleted = false;
    $deleted_name = '';

    try {

        /*
         * The marketplace's row is locked first, in a REPEATABLE READ transaction (set here, so a server default of
         * SERIALIZABLE can't turn the check below into a locking read), so the check sees every listing committed before
         * the lock was granted, and a save holding its shared lock on this row (see
         * DomainMOD\DomainInvesting::lockMarketplaces()) finishes first
         */
        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
        $pdo->beginTransaction();
        // One asset action, with the deleted row's snapshot (see DomainMOD\ChangeHistory)
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);
        $stmt = $pdo->prepare("
            SELECT `name`
            FROM marketplaces
            WHERE id = :mpid
            FOR UPDATE");
        $stmt->bindValue('mpid', $mpid, PDO::PARAM_INT);
        $stmt->execute();
        $deleted_name = (string) $stmt->fetchColumn();
        $stmt->closeCursor();

        $stmt = $pdo->prepare("
            SELECT count(*)
            FROM domain_listings
            WHERE marketplace_id = :mpid");
        $stmt->bindValue('mpid', $mpid, PDO::PARAM_INT);
        $stmt->execute();
        $listings = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        // The offers that came from it (the offers log, see DomainMOD\DomainOffers), counted whenever their table exists,
        // whatever the part's availability, so an offer never names a deleted marketplace
        $offers = 0;
        if (DomainMOD\DomainInvesting::tableExists($pdo, 'domain_offers', 'marketplace_id')) {
            $stmt = $pdo->prepare("
                SELECT count(*)
                FROM domain_offers
                WHERE marketplace_id = :mpid");
            $stmt->bindValue('mpid', $mpid, PDO::PARAM_INT);
            $stmt->execute();
            $offers = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
        }

        // And the Profit and Loss entries that name it (the ledger, see DomainMOD\DomainLedger), counted the same way
        $entries = 0;
        if (DomainMOD\DomainInvesting::tableExists($pdo, 'domain_transactions', 'marketplace_id')) {
            $stmt = $pdo->prepare("
                SELECT count(*)
                FROM domain_transactions
                WHERE marketplace_id = :mpid");
            $stmt->bindValue('mpid', $mpid, PDO::PARAM_INT);
            $stmt->execute();
            $entries = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
        }

        if ($listings > 0) {

            $_SESSION['s_message_danger'] .= sprintf(ngettext('This Marketplace has %s domain listed on it and cannot be deleted.',
                'This Marketplace has %s domains listed on it and cannot be deleted.', $listings), number_format($listings)) . '<BR>';

        } elseif ($offers > 0) {

            $_SESSION['s_message_danger'] .= sprintf(ngettext('This Marketplace has %s offer or inquiry from it and cannot be deleted.',
                'This Marketplace has %s offers or inquiries from it and cannot be deleted.', $offers), number_format($offers)) . '<BR>';

        } elseif ($entries > 0) {

            $_SESSION['s_message_danger'] .= sprintf(ngettext('This Marketplace is used by %s Profit and Loss entry and cannot be deleted.',
                'This Marketplace is used by %s Profit and Loss entries and cannot be deleted.', $entries), number_format($entries)) . '<BR>';

        } else {

            $history_op->deleting('market', array($mpid));
            $stmt = $pdo->prepare("
                DELETE FROM marketplaces
                WHERE id = :mpid");
            $stmt->bindValue('mpid', $mpid, PDO::PARAM_INT);
            $stmt->execute();

            $deleted = true;

        }

        $history_op->finish();
        $pdo->commit();

    } finally {

        if ($pdo->inTransaction()) $pdo->rollBack();

    }

    if ($deleted) {

        $_SESSION['s_message_success'] .= sprintf(_('Marketplace %s deleted'), $deleted_name) . '<BR>';

        header("Location: ../marketplaces.php");
        exit;

    }

    header('Location: ' . $edit_page);
    exit;

}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $available) {

    $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');

    // A form drawn before a restore can't save over whichever marketplace the restore put at the same id
    if (!DomainMOD\DomainInvesting::generationHolds($_POST['new_generation'] ?? '')) {
        $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
        header('Location: ' . WEB_ROOT . '/assets/marketplaces.php');
        exit;
    }

    $name_error = DomainMOD\DomainInvesting::nameError($posted_name);
    $url_error = DomainMOD\DomainInvesting::urlError($posted_url, DomainMOD\DomainInvesting::MAX_MARKETPLACE_URL, true);
    if ($name_error !== '') $form->addFieldError('new_marketplace', $name_error);
    if ($url_error !== '') $form->addFieldError('new_url', $url_error);

    if ($name_error === '' && $url_error === '') {

        $saved = false;

        try {

            $pdo->beginTransaction();
            // One asset action: the row is captured before the save and compared after it (see DomainMOD\ChangeHistory)
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);

            // The marketplace may have been deleted while the form was open, and then nothing is saved. Its row is locked,
            // as a delete locks it, so a delete waits for this save, or this save waits for the delete and then finds
            // nothing
            $stmt = $pdo->prepare("
                SELECT id
                FROM marketplaces
                WHERE id = :new_mpid
                FOR UPDATE");
            $stmt->bindValue('new_mpid', $new_mpid, PDO::PARAM_INT);
            $stmt->execute();
            $record_exists = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

            if (!$record_exists) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That marketplace no longer exists.') . '<BR>';
                header("Location: ../marketplaces.php");
                exit;

            }

            $history_before = $history_op->capture('market', array($new_mpid));

            // Another marketplace with the same name (compared as the unique key compares it) refuses the rename
            $stmt = $pdo->prepare("
                SELECT id
                FROM marketplaces
                WHERE `name` = :name
                  AND id <> :new_mpid
                LOCK IN SHARE MODE");
            $stmt->bindValue('name', $new_marketplace, PDO::PARAM_STR);
            $stmt->bindValue('new_mpid', $new_mpid, PDO::PARAM_INT);
            $stmt->execute();
            $taken = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

            if (!$taken) {

                $stmt = $pdo->prepare("
                    UPDATE marketplaces
                    SET `name` = :new_marketplace,
                        url = :new_url,
                        notes = :new_notes,
                        update_time = :timestamp
                    WHERE id = :new_mpid");
                $stmt->bindValue('new_marketplace', $new_marketplace, PDO::PARAM_STR);
                $stmt->bindValue('new_url', $new_url, PDO::PARAM_STR);
                $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                $timestamp = $time->stamp();
                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                $stmt->bindValue('new_mpid', $new_mpid, PDO::PARAM_INT);
                $stmt->execute();
                $history_op->compare($history_before);
                $saved = true;

            }

            $history_op->finish();
            if ($pdo->InTransaction()) $pdo->commit();

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to update marketplace';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

        $mpid = $new_mpid;

        if ($saved) {

            $_SESSION['s_message_success'] .= sprintf(_('Marketplace %s updated'), $new_marketplace) . '<BR>';

            header("Location: ../marketplaces.php");
            exit;

        }

        $form->addFieldError('new_marketplace', _('There is already a marketplace with this name.'));

    }

} elseif ($available) {

    $stmt = $pdo->prepare("
        SELECT `name`, url, notes
        FROM marketplaces
        WHERE id = :mpid");
    $stmt->bindValue('mpid', $mpid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $new_marketplace = $result->name;
        $new_url = $result->url;
        $new_notes = $result->notes;

    } else {

        // A marketplace that doesn't exist (deleted, or a mistyped or made-up link) goes back to the list with a
        // message, rather than an empty form
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That marketplace no longer exists.') . '<BR>';
        header("Location: ../marketplaces.php");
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
if (!$available) {

    echo '<p>' . htmlspecialchars(DomainMOD\DomainInvesting::unavailableMessage(), ENT_QUOTES, 'UTF-8') . '</p>';

} else {

    echo $form->showFormTop('');
    echo $form->showInputText('new_marketplace', _('Marketplace Name') . ' (' . DomainMOD\DomainInvesting::MAX_NAME . ')', '', $unsanitize->text($new_marketplace), DomainMOD\DomainInvesting::MAX_NAME, '', '1', '', '');
    // The saved URL, as a link beside the field (checked as http or https when it was saved), opened in a new tab
    $saved_url = html_entity_decode((string) $new_url, ENT_QUOTES, 'UTF-8');
    $url_link = $saved_url !== '' && preg_match('#^https?://#i', $saved_url) && $_SERVER['REQUEST_METHOD'] != 'POST'
        ? '<a href="' . htmlspecialchars($saved_url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">' . htmlspecialchars(_('Open the marketplace'), ENT_QUOTES, 'UTF-8') . '</a>' : '';
    echo $form->showInputText('new_url', _("Marketplace's URL") . ' (' . DomainMOD\DomainInvesting::MAX_MARKETPLACE_URL . ')', _('Optional. It starts with http:// or https://.'), $unsanitize->text($new_url), DomainMOD\DomainInvesting::MAX_MARKETPLACE_URL, '', '', '', '', '', 'ltr', $url_link);
    echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '', '');
    echo $form->showInputHidden('new_mpid', $mpid);
    echo $form->showInputHidden('new_generation', (string) DomainMOD\RestoreGeneration::current());
    echo $form->showSubmitButton(_('Save'), '', '');
    echo $form->showFormBottom('');

    // Its Change History, read-only and outside the form, at the form's width (see ChangeHistoryListColumns::editSection())
    echo '<div class="domainmod-form">' . DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'market', (int) $mpid, (int) ($system->authFlags()['admin'] ?? 0) === 1) . '</div>';
    $layout->dangerZone(_('Marketplace'), $new_marketplace, 'marketplace.php?mpid=' . $mpid, _('Delete this marketplace'), sprintf(_('This removes %s. It can only be deleted when no domains are listed on it, no offers or inquiries came from it, and no Profit and Loss entries use it. It can\'t be undone.'), '<strong>' . htmlentities(html_entity_decode($new_marketplace, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '</strong>'), 2,
        array('new_generation' => (string) DomainMOD\RestoreGeneration::current()));

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
