<?php
/**
 * /settings/notifications/add.php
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
$log = new DomainMOD\Log('/settings/notifications/add.php');
$layout = new DomainMOD\Layout();
$form = new DomainMOD\Form();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/settings-notifications-add.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

/*
 * Add a notification channel (see DomainMOD\NotifyPage). The service is chosen first from a list of links, then the
 * form shows only that service's fields, so it works the same without JavaScript. A save checks every value, checks
 * that the destination's address is allowed, then saves in one transaction that checks the user again on locked rows
 * (NotifyPage::save()). Read-only users can use it, as it adds only their own channels.
 */
$notify_page = 'settings';
if (!DomainMOD\Notify::isAvailable($pdo) || DEMO_INSTALLATION == true) {
    header('Location: index.php');
    exit;
}
$owner_id = DomainMOD\NotifyPage::ownerId($notify_page, $_SESSION);
$types = DomainMOD\NotifyPage::types($notify_page, DomainMOD\Notify::channelsFor($pdo, $owner_id));
$type = is_string($_POST['new_type'] ?? null) ? $_POST['new_type'] : (is_string($_GET['type'] ?? null) ? $_GET['type'] : '');
if (!in_array($type, $types, true)) $type = '';
$choices = DomainMOD\NotifyPage::defaults($notify_page, $_SESSION);
$posted = array();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $type !== '') {

    list($choices, $errors) = DomainMOD\NotifyPage::postedChoices($_POST, $notify_page, $pdo);
    $values = DomainMOD\NotifyServices::fromPost($type, $_POST, null, DomainMOD\NotifyHttp::plainHttpAllowed($owner_id, $choices['allow_private'], $type));
    $errors += $values['errors'];
    $destination_error = $errors ? '' : DomainMOD\NotifyPage::destinationProblem($owner_id, $type, $choices, $values, $pdo,
        (int) $_SESSION['s_user_id']);

    if ($errors === array() && $destination_error === '') {

        try {

            list($result, $channel_id) = DomainMOD\NotifyPage::save($pdo, $_SESSION, $notify_page, 0, $type, $choices, $values['config'], $values['secrets']);

        } catch (Exception $e) {

            $log_message = 'Unable to add the notification channel';
            $log->critical($log_message, array('Error' => $e));
            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';
            throw $e;

        }

        if ($result === 'actor') {

            // The session no longer passes the sign-in checks (the password or MFA changed in another session, say), so
            // it ends, recorded in the Sign-in Log as System::authCheck() records it
            DomainMOD\SignInLog::sessionEnded($pdo);
            header('Location: ' . WEB_ROOT . '/logout.php');
            exit;

        }

        if ($result === 'ok') {

            // TRANSLATORS: %s is the notification channel's name.
            $_SESSION['s_message_success'] .= sprintf(_('Notification channel %s added'), htmlspecialchars($choices['name'], ENT_QUOTES, 'UTF-8')) . '<BR>';
            header('Location: index.php');
            exit;

        }

        $_SESSION['s_message_danger'] .= DomainMOD\NotifyPage::saveRefusal($result, $notify_page) . '<BR>';
        if (in_array($result, array('limit', 'email'), true)) {
            header('Location: index.php');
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
if ($type === '') {

    echo '<div class="domainmod-intro"><p>' . _('Choose the service to send to.') . '</p></div>';
    echo DomainMOD\NotifyPage::typePicker($types, 'add.php');

} else {

    echo '<p><a href="add.php">' . _('Choose another service') . '</a></p>';
    echo $form->showFormTop('');
    echo $form->showInputHidden('new_type', $type);
    echo DomainMOD\NotifyPage::formBody($form, $layout, $pdo, $notify_page, $type, $choices, $posted, null);
    echo $form->showSubmitButton(_('Add Channel'), '', '');
    echo $form->showFormBottom('');

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
