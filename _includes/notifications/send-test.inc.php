<?php
/**
 * /_includes/notifications/send-test.inc.php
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
/*
 * Send Test's work, shared by both send-test.php pages, which set $notify_page and have already refused anything but a
 * POST with the session's token (see DomainMOD\NotifyPage and Notify::sendTest())
 */
$owner_id = DomainMOD\NotifyPage::ownerId($notify_page, $_SESSION);
$ncid = (int) ($_POST['ncid'] ?? 0);
$result_type = 'danger';
$result_text = '';

if (DEMO_INSTALLATION == true) {

    $result_text = _('Notifications are turned off on the demo.');

} elseif (!DomainMOD\Notify::isAvailable($pdo)) {

    // A tab left open while an older database was restored, say (the list page's own message)
    $result_text = _('Notifications become available after the next database update.');

} else {

    $pdo->beginTransaction();
    try {

        $actor_problem = DomainMOD\Notify::lockedAuthorization($pdo, $notify_page === 'admin', $_SESSION);
        $test_channel = $actor_problem === '' ? DomainMOD\Notify::ownedChannel($pdo, $ncid, $owner_id, true) : null;
        $pdo->commit();

    } catch (Exception $e) {

        if ($pdo->InTransaction()) $pdo->rollback();
        $log->critical('Unable to check the notification channel for its test', array('Error' => $e));
        throw $e;

    }

    if ($actor_problem !== '') {

        $result_text = $actor_problem;

    } elseif (!$test_channel) {

        $result_text = _('That notification channel no longer exists.');

    } elseif (!DomainMOD\Notify::takeTestAllowance($pdo, $owner_id === 0 ? (int) $_SESSION['s_user_id'] : $owner_id, (string) $test_channel['kind'] === 'email')) {

        $result_type = 'warning';
        $result_text = (string) $test_channel['kind'] === 'email'
            ? _('An Email to me test can be sent once an hour. Please try again later.')
            // TRANSLATORS: %s is a number of seconds.
            : sprintf(ngettext('Please wait %s second between tests.', 'Please wait %s seconds between tests.', DomainMOD\Notify::TEST_SECONDS),
                number_format(DomainMOD\Notify::TEST_SECONDS));

    } else {

        $email_to = '';
        if ((string) $test_channel['kind'] === 'email') {
            $stmt = $pdo->prepare("
                SELECT email_address
                FROM users
                WHERE id = :id");
            $stmt->bindValue('id', (int) $test_channel['user_id'], PDO::PARAM_INT);
            $stmt->execute();
            $email_to = (string) $stmt->fetchColumn();
        }
        list($test_result, $test_status) = DomainMOD\Notify::sendTest($pdo, $test_channel, (string) ($_SESSION['s_default_language'] ?? 'en_US.UTF-8'), $email_to);
        if ($test_result === 'ok') {
            $result_type = 'success';
            $result_text = DomainMOD\NotifyPage::testSentText((string) $test_channel['type']);
        } else {
            $result_text = DomainMOD\NotifyHttp::resultText($test_result);
        }
        $log->notice('Notification test', array('Channel' => (int) $test_channel['id'], 'Type' => (string) $test_channel['type'],
            'Result' => $test_result, 'Status' => $test_status));

    }

}

// An htmx request gets just the result line for the channel's row, and a plain POST goes back to the list
if ($system->isHtmxRequest()) {
    header('X-DomainMOD-Result: 1');
    $result_html = htmlspecialchars($result_text, ENT_QUOTES, 'UTF-8');
    if ($result_type === 'success') {
        echo $system->showMessageSuccessInline($result_html);
    } elseif ($result_type === 'warning') {
        echo $system->showMessageWarning($result_html);
    } else {
        echo $system->showMessageDanger($result_html);
    }
    exit;
}

$_SESSION['s_message_' . $result_type] .= htmlspecialchars($result_text, ENT_QUOTES, 'UTF-8') . '<BR>';
header('Location: index.php');
exit;
