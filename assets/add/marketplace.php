<?php
/**
 * /assets/add/marketplace.php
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
$log = new DomainMOD\Log('/assets/add/marketplace.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-add-marketplace.inc.php';

$system->authCheck();
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');
$pdo = $deeb->cnxx;

// The Marketplaces list comes with the 5.01.0 update (see DomainMOD\DomainInvesting)
$available = DomainMOD\DomainInvesting::isAvailable($pdo);

$posted_name = is_scalar($_POST['new_marketplace'] ?? null) ? trim((string) $_POST['new_marketplace']) : '';
$posted_url = is_scalar($_POST['new_url'] ?? null) ? trim((string) $_POST['new_url']) : '';
$new_marketplace = $sanitize->text($posted_name);
$new_url = $sanitize->text($posted_url);
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $available) {

    $name_error = DomainMOD\DomainInvesting::nameError($posted_name);
    $url_error = DomainMOD\DomainInvesting::urlError($posted_url, DomainMOD\DomainInvesting::MAX_MARKETPLACE_URL, true);
    if ($name_error !== '') $form->addFieldError('new_marketplace', $name_error);
    if ($url_error !== '') $form->addFieldError('new_url', $url_error);

    if ($name_error === '' && $url_error === '') {

        $added = false;

        try {

            $pdo->beginTransaction();
            // One asset action, with the new row's create row and its snapshot (see DomainMOD\ChangeHistory)
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);

            // A name that's already taken (compared as the unique key compares it) is refused, rather than failing on the key
            $stmt = $pdo->prepare("
                SELECT id
                FROM marketplaces
                WHERE `name` = :name
                LOCK IN SHARE MODE");
            $stmt->bindValue('name', $new_marketplace, PDO::PARAM_STR);
            $stmt->execute();
            $taken = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

            if (!$taken) {

                $stmt = $pdo->prepare("
                    INSERT INTO marketplaces
                    (`name`, url, notes, created_by, insert_time)
                    VALUES
                    (:new_marketplace, :new_url, :new_notes, :created_by, :timestamp)");
                $stmt->bindValue('new_marketplace', $new_marketplace, PDO::PARAM_STR);
                $stmt->bindValue('new_url', $new_url, PDO::PARAM_STR);
                $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                $stmt->bindValue('created_by', $_SESSION['s_user_id'], PDO::PARAM_INT);
                $timestamp = $time->stamp();
                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                $stmt->execute();
                $history_op->created('market', $pdo->lastInsertId());
                $added = true;

            }

            $history_op->finish();
            if ($pdo->InTransaction()) $pdo->commit();

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to add marketplace';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

        if ($added) {

            $_SESSION['s_message_success'] .= sprintf(_('Marketplace %s added'), $new_marketplace) . '<BR>';

            header("Location: ../marketplaces.php");
            exit;

        }

        $form->addFieldError('new_marketplace', _('There is already a marketplace with this name.'));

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
    echo $form->showInputText('new_marketplace', _('Marketplace Name') . ' (' . DomainMOD\DomainInvesting::MAX_NAME . ')', '', $unsanitize->text($new_marketplace), DomainMOD\DomainInvesting::MAX_NAME, '', '1', '', '', '1');
    echo $form->showInputText('new_url', _("Marketplace's URL") . ' (' . DomainMOD\DomainInvesting::MAX_MARKETPLACE_URL . ')', _('Optional. It starts with http:// or https://.'), $unsanitize->text($new_url), DomainMOD\DomainInvesting::MAX_MARKETPLACE_URL, '', '', '', '', '', 'ltr');
    echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '', '');
    echo $form->showSubmitButton(_('Add Marketplace'), '', '');
    echo $form->showFormBottom('');

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
