<?php
/**
 * /assets/edit/ip-address.php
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
$log = new DomainMOD\Log('/assets/edit/ip-address.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();
$validate = new DomainMOD\Validate();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-edit-ip-address.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

$ipid = (int) ($_GET['ipid'] ?? 0);
$new_name = isset($_POST['new_name']) ? $sanitize->text($_POST['new_name']) : '';
$new_ip = isset($_POST['new_ip']) ? $sanitize->text($_POST['new_ip']) : '';
$new_rdns = isset($_POST['new_rdns']) ? $sanitize->text($_POST['new_rdns']) : '';
$new_ipid = (int) ($_POST['new_ipid'] ?? 0);
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';

if ($del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the edit page, so the POST never draws it
    $edit_page = WEB_ROOT . '/assets/edit/ip-address.php?ipid=' . $ipid;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    // The delete form posts only del and the token, so the success message's name comes from the row
    $stmt = $pdo->prepare("
        SELECT `name`, ip
        FROM ip_addresses
        WHERE id = :ipid");
    $stmt->bindValue('ipid', $ipid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();
    $new_name = $result ? (string) $result->name : '';
    $new_ip = $result ? (string) $result->ip : '';

    /*
     * Once the database has the hosting tables, the checks and the delete hold the hosting lock, so a hosting service
     * can't be given this IP address between the two
     */
    $hosting_available = DomainMOD\Hosting::isAvailable($pdo);
    if ($hosting_available && !DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {

        $_SESSION['s_message_danger'] .= DomainMOD\Hosting::busyMessage() . '<BR>';
        header("Location: ip-address.php?ipid=" . $ipid);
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
            FROM ip_addresses
            WHERE id = :ipid
            FOR UPDATE");
        $stmt->bindValue('ipid', $ipid, PDO::PARAM_INT);
        $stmt->execute();
        $stmt->closeCursor();

        $stmt = $pdo->prepare("
            SELECT ip_id
            FROM domains
            WHERE ip_id = :ipid
            LIMIT 1");
        $stmt->bindValue('ipid', $ipid, PDO::PARAM_INT);
        $stmt->execute();
        $existing_domains = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        $existing_hosting_services = false;

        if ($hosting_available) {

            $stmt = $pdo->prepare("
                SELECT id
                FROM hosting_services
                WHERE ip_id = :ipid
                LIMIT 1");
            $stmt->bindValue('ipid', $ipid, PDO::PARAM_INT);
            $stmt->execute();
            $existing_hosting_services = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

        }

        $stmt = $pdo->prepare("
            SELECT id
            FROM ssl_certs
            WHERE ip_id = :ipid
            LIMIT 1");
        $stmt->bindValue('ipid', $ipid, PDO::PARAM_INT);
        $stmt->execute();
        $existing_ssl_certs = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        // Subdomains (from the 5.0.0 update), checked inside the same hosting lock, which a subdomain save that
        // chooses an IP address takes too (see DomainMOD\Subdomains::save())
        $existing_subdomains = false;
        if (DomainMOD\Subdomains::isAvailable($pdo)) {
            $stmt = $pdo->prepare("
                SELECT id
                FROM subdomains
                WHERE ip_id = :ipid
                LIMIT 1");
            $stmt->bindValue('ipid', $ipid, PDO::PARAM_INT);
            $stmt->execute();
            $existing_subdomains = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();
        }

        if ($existing_domains || $existing_hosting_services || $existing_subdomains || $existing_ssl_certs) {

            if ($existing_domains) $_SESSION['s_message_danger'] .= _('This IP Address has domains associated with it and cannot be deleted.') . '<BR>';
            if ($existing_hosting_services) $_SESSION['s_message_danger'] .= _('This IP Address has hosting services associated with it and cannot be deleted.') . '<BR>';
            if ($existing_subdomains) $_SESSION['s_message_danger'] .= _('This IP Address has subdomains associated with it and cannot be deleted.') . '<BR>';
            if ($existing_ssl_certs) $_SESSION['s_message_danger'] .= _('This IP Address has SSL certificates associated with it and cannot be deleted.') . '<BR>';

        } else {

            $history_op->deleting('ip', array($ipid));
            $stmt = $pdo->prepare("
                DELETE FROM ip_addresses
                WHERE id = :ipid");
            $stmt->bindValue('ipid', $ipid, PDO::PARAM_INT);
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

        $_SESSION['s_message_success'] .= sprintf(_('IP Address %s (%s) deleted'), $new_name, $new_ip) . '<BR>';

        header("Location: ../ip-addresses.php");
        exit;

    }

    header('Location: ' . $edit_page);
    exit;

}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');

    if ($validate->text($new_name) && $validate->text($new_ip)) {

        try {

            $pdo->beginTransaction();
            // One asset action: the row is captured before the save and compared after it (see DomainMOD\ChangeHistory)
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id']);

            // The IP address may have been deleted while the form was open, and then nothing is saved. Its row is locked,
            // as a delete locks it, so a delete waits for this save, or this save waits for the delete and then finds
            // nothing
            $stmt = $pdo->prepare("
                SELECT id
                FROM ip_addresses
                WHERE id = :new_ipid
                FOR UPDATE");
            $stmt->bindValue('new_ipid', $new_ipid, PDO::PARAM_INT);
            $stmt->execute();
            $record_exists = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();

            if (!$record_exists) {

                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That IP address no longer exists.') . '<BR>';
                header("Location: ../ip-addresses.php");
                exit;

            }

            $history_before = $history_op->capture('ip', array($new_ipid));

            $stmt = $pdo->prepare("
                UPDATE ip_addresses
                SET name = :new_name,
                    ip = :new_ip,
                    rdns = :new_rdns,
                    notes = :new_notes,
                    update_time = :timestamp
                WHERE id = :new_ipid");
            $stmt->bindValue('new_name', $new_name, PDO::PARAM_STR);
            $stmt->bindValue('new_ip', $new_ip, PDO::PARAM_STR);
            $stmt->bindValue('new_rdns', $new_rdns, PDO::PARAM_STR);
            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
            $timestamp = $time->stamp();
            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
            $stmt->bindValue('new_ipid', $new_ipid, PDO::PARAM_INT);
            $stmt->execute();
            $history_op->compare($history_before);

            $history_op->finish();
            if ($pdo->InTransaction()) $pdo->commit();

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to update IP address';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

        $ipid = $new_ipid;

        // The live DNS states of the domains using this IP Address, worked out again one domain at a time
        DomainMOD\LiveDns::recompareMany($pdo, DomainMOD\LiveDns::domainsUsing($pdo, 'ip_id', $ipid));

        $_SESSION['s_message_success'] .= sprintf(_('IP Address %s (%s) updated'), $new_name, $new_ip) . '<BR>';

        header("Location: ../ip-addresses.php");
        exit;

    } else {

        if (!$validate->text($new_name)) $form->addFieldError('new_name', _('Enter a name for the IP Address'));
        if (!$validate->text($new_ip)) $form->addFieldError('new_ip', _('Enter the IP Address'));

    }

} else {

    $stmt = $pdo->prepare("
        SELECT `name`, ip, rdns, notes
        FROM ip_addresses
        WHERE id = :ipid");
    $stmt->bindValue('ipid', $ipid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $new_name = $result->name;
        $new_ip = $result->ip;
        $new_rdns = $result->rdns;
        $new_notes = $result->notes;

    } else {

        // An IP address that doesn't exist (deleted, or a mistyped or made-up link) goes back to the list with a
        // message, rather than an empty form
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That IP address no longer exists.') . '<BR>';
        header("Location: ../ip-addresses.php");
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
echo $form->showInputText('new_name', _('IP Address Name') . ' (100)', '', $unsanitize->text($new_name), '100', '', '1', '', '');
echo $form->showInputText('new_ip', _('IP Address') . ' (100)', '', $unsanitize->text($new_ip), '100', '', '1', '', '');
echo $form->showInputText('new_rdns', _('rDNS') . ' (100)', '', $unsanitize->text($new_rdns), '100', '', '', '', '');
echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '', '');
echo $form->showInputHidden('new_ipid', $ipid);
echo $form->showSubmitButton(_('Save'), '', '');
echo $form->showFormBottom('');

// Once the database has subdomains (or hosting), they block the delete too
$ip_name_html = '<strong>' . htmlentities(html_entity_decode($new_name, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '</strong>';
if (DomainMOD\Subdomains::isAvailable($pdo)) {
    $ip_delete_text = sprintf(_('This removes %s. It can only be deleted when no domains, subdomains, hosting services, or SSL certificates use it. It can\'t be undone.'), $ip_name_html);
} elseif (DomainMOD\Hosting::isAvailable($pdo)) {
    $ip_delete_text = sprintf(_('This removes %s. It can only be deleted when no domains, hosting services, or SSL certificates use it. It can\'t be undone.'), $ip_name_html);
} else {
    $ip_delete_text = sprintf(_('This removes %s. It can only be deleted when no domains or SSL certificates use it. It can\'t be undone.'), $ip_name_html);
}
// Its Change History, read-only and outside the form, at the form's width (see ChangeHistoryListColumns::editSection())
echo '<div class="domainmod-form">' . DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'ip', (int) $ipid, (int) ($system->authFlags()['admin'] ?? 0) === 1) . '</div>';
$layout->dangerZone(_('IP Address'), $new_name, 'ip-address.php?ipid=' . $ipid, _('Delete this IP address'), $ip_delete_text, 2);
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
