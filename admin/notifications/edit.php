<?php
/**
 * /admin/notifications/edit.php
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
$log = new DomainMOD\Log('/admin/notifications/edit.php');
$layout = new DomainMOD\Layout();
$form = new DomainMOD\Form();
$time = new DomainMOD\Time();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-notifications-edit.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$ncid = (int) ($_GET['ncid'] ?? 0);
// A refused user goes back to this page, since the Referer can be missing or another site's
if ($_SERVER['REQUEST_METHOD'] == 'POST') $system->readOnlyCheck(WEB_ROOT . '/admin/notifications/edit.php?ncid=' . $ncid); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

/*
 * Edit, resume, or delete a system notification channel (see DomainMOD\NotifyPage). Every action checks the
 * administrator again on locked rows (Notify::lockedAuthorization()). Delete (the Danger Zone) and Resume are read
 * first, so neither is ever read as a save.
 */
$notify_page = 'admin';
$owner_id = DomainMOD\NotifyPage::ownerId($notify_page, $_SESSION);
$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

if (!DomainMOD\Notify::isAvailable($pdo) || DEMO_INSTALLATION == true) {
    header('Location: index.php');
    exit;
}
$channel = DomainMOD\Notify::ownedChannel($pdo, $ncid, $owner_id);
if (!$channel) {
    $_SESSION['s_message_danger'] .= _('That notification channel no longer exists.') . '<BR>';
    header('Location: index.php');
    exit;
}

// The Danger Zone's delete (a POST, see DomainMOD\Layout::dangerZone()) comes before any other POST handling
if ($del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the edit page, so the POST never draws it
    $edit_page = WEB_ROOT . '/admin/notifications/edit.php?ncid=' . $ncid;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    $pdo->beginTransaction();
    try {

        // The administrator checked again on locked rows, then the channel, which must still be a system channel
        $actor_problem = DomainMOD\Notify::lockedAuthorization($pdo, true, $_SESSION);
        $deleted_channel = $actor_problem === '' ? DomainMOD\Notify::ownedChannel($pdo, $ncid, $owner_id, true) : null;
        if ($deleted_channel) DomainMOD\Notify::deleteChannel($pdo, $ncid);
        $pdo->commit();

    } catch (Exception $e) {

        if ($pdo->InTransaction()) $pdo->rollback();
        $log->critical('Unable to delete the notification channel', array('Error' => $e));
        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= _('Unable to delete the notification channel') . '<BR>';
        throw $e;

    }

    if ($actor_problem !== '') {

        $_SESSION['s_message_danger'] .= $actor_problem . '<BR>';
        header('Location: index.php');
        exit;

    }

    if ($deleted_channel) {

        // TRANSLATORS: %s is the notification channel's name.
        $_SESSION['s_message_success'] .= sprintf(_('Notification channel %s deleted'), $deleted_channel['name']) . '<BR>';

        header("Location: index.php");
        exit;

    }

    header('Location: ' . $edit_page);
    exit;

}

// Resume (a POST from the list), read before any save, which the task then finishes (see DomainMOD\Notify::resume())
if (DomainMOD\Form::postedAction('resume')) {

    $edit_page = WEB_ROOT . '/admin/notifications/edit.php?ncid=' . $ncid;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);

    $pdo->beginTransaction();
    try {

        $actor_problem = DomainMOD\Notify::lockedAuthorization($pdo, true, $_SESSION);
        $resumed = $actor_problem === '' && DomainMOD\Notify::ownedChannel($pdo, $ncid, $owner_id, true)
            && DomainMOD\Notify::resume($pdo, $ncid);
        $pdo->commit();

    } catch (Exception $e) {

        if ($pdo->InTransaction()) $pdo->rollback();
        $log->critical('Unable to resume the notification channel', array('Error' => $e));
        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= _('Unable to resume the notification channel') . '<BR>';
        throw $e;

    }

    if ($actor_problem !== '') {

        $_SESSION['s_message_danger'] .= $actor_problem . '<BR>';
        header('Location: index.php');
        exit;

    }

    if ($resumed) {
        // TRANSLATORS: %1$s is the notification channel's name, and %2$s is a number of days.
        $_SESSION['s_message_success'] .= sprintf(ngettext('Notification channel %1$s is resuming. Alerts from the last %2$s day that are still waiting go out on the next runs.',
            'Notification channel %1$s is resuming. Alerts from the last %2$s days that are still waiting go out on the next runs.', DomainMOD\Notify::RESUME_DAYS),
            $channel['name'], DomainMOD\Notify::RESUME_DAYS) . '<BR>';
    } else {
        $_SESSION['s_message_warning'] .= _("That channel isn't paused, so there was nothing to resume.") . '<BR>';
    }
    header('Location: index.php');
    exit;

}

$types = DomainMOD\NotifyPage::types($notify_page, DomainMOD\Notify::channelsFor($pdo, $owner_id), $ncid);
// A channel keeps its service. To use a different service, delete the channel and add a new one.
$type = (string) $channel['type'];
// A channel whose service this page doesn't offer (such as a service DomainMOD no longer has) can't be saved, so a
// save changes nothing, and the page opens again with what's saved
if ($_SERVER['REQUEST_METHOD'] == 'POST' && !in_array($type, $types, true)) {
    $_SESSION['s_message_danger'] .= _("This channel's service can't be used now, so nothing was saved. Delete this channel, and then add a new one.") . '<BR>';
    header('Location: edit.php?ncid=' . (int) $ncid);
    exit;
}
// The saved values the form and the save use
$saved = DomainMOD\Notify::channelValues($channel);
$choices = DomainMOD\NotifyPage::choicesOf($channel);
$posted = array();

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    list($choices, $errors) = DomainMOD\NotifyPage::postedChoices($_POST, $notify_page, $pdo);
    $saved_for_post = array('type' => $type, 'config' => $saved[0], 'secrets' => $saved[1],
        'unreadable' => $saved[2] === 'unreadable');
    $values = DomainMOD\NotifyServices::fromPost($type, $_POST, $saved_for_post, DomainMOD\NotifyHttp::plainHttpAllowed($owner_id, $choices['allow_private'], $type));
    $errors += $values['errors'];
    $destination_error = $errors ? '' : DomainMOD\NotifyPage::destinationProblem($owner_id, $type, $choices, $values, $pdo,
        (int) $_SESSION['s_user_id'], DomainMOD\NotifyPage::savedKey($channel, $saved));

    if ($errors === array() && $destination_error === '') {

        try {

            list($result, $channel_id) = DomainMOD\NotifyPage::save($pdo, $_SESSION, $notify_page, $ncid, $type, $choices, $values['config'], $values['secrets'],
                is_string($_POST['new_read'] ?? null) ? $_POST['new_read'] : '');

        } catch (Exception $e) {

            $log_message = 'Unable to update the notification channel';
            $log->critical($log_message, array('Error' => $e));
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';
            throw $e;

        }

        if ($result === 'ok') {

            // TRANSLATORS: %s is the notification channel's name.
            $_SESSION['s_message_success'] .= sprintf(_('Notification channel %s updated'), htmlspecialchars($choices['name'], ENT_QUOTES, 'UTF-8')) . '<BR>';
            header('Location: index.php');
            exit;

        }

        $_SESSION['s_message_danger'] .= DomainMOD\NotifyPage::saveRefusal($result, $notify_page) . '<BR>';
        if (in_array($result, array('gone', 'actor'), true)) {
            header('Location: index.php');
            exit;
        }
        // A channel that changed since the form was shown opens again with what's saved now, so a second Save can't
        // put the form's older values back
        if ($result === 'changed') {
            header('Location: edit.php?ncid=' . (int) $ncid);
            exit;
        }

    }

    foreach ($errors as $field => $message) $form->addFieldError($field, $message);
    if ($destination_error !== '') $form->addFieldError(DomainMOD\NotifyPage::destinationField($type), $destination_error);
    $posted = $_POST;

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
$warning = DomainMOD\NotifyPage::channelWarning($pdo, $channel);
if ($warning !== '') echo $system->showMessageDanger($warning);
if ($saved[2] === 'unreadable') echo $system->showMessageDanger(DomainMOD\NotifyHttp::resultText('unreadable'));
echo '<div class="mb-3">' . $layout->factList(array(
    array('label' => _('State'), 'value' => DomainMOD\Notify::stateLabel($channel)),
    array('label' => _('Last Sent'), 'value' => $time->toUserTimezone($channel['last_success'], 'Y-m-d H:i', _('Never')), 'ltr' => true))) . '</div>';
echo $form->showFormTop('');
// What the form was first shown with, so a save can tell the channel changed since (NotifyPage::save()): a form shown
// again after a refused save keeps the mark it was sent with, since it still holds the values typed into it
// (a form posted without one is refused the same way, since it's from an unknown time)
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $read_mark = is_string($_POST['new_read'] ?? null) ? $_POST['new_read'] : '';
} else {
    $read_mark = DomainMOD\NotifyPage::readMark($channel);
}
echo $form->showInputHidden('new_read', $read_mark);
echo DomainMOD\NotifyPage::formBody($form, $layout, $pdo, $notify_page, $type, $choices, $posted, $saved);
echo $form->showSubmitButton(_('Save'), '', '');
echo $form->showFormBottom('');

// TRANSLATORS: %s is the notification channel's name.
$layout->dangerZone(_('Notification Channel'), $channel['name'], 'edit.php?ncid=' . $ncid, _('Delete this channel'), sprintf(_("This removes %s and the alerts waiting for it. It can't be undone."), '<strong>' . $channel['name'] . '</strong>'), 2);
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
