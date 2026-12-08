<?php
/**
 * /admin/users/add.php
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
<?php //@formatter:off
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$log = new DomainMOD\Log('/admin/users/add.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$user = new DomainMOD\User();
$conversion = new DomainMOD\Conversion();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-users-add.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] == 'POST') $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/'); // read-only users can't delete or change data
$pdo = $deeb->cnxx;

$new_first_name = isset($_POST['new_first_name']) ? $sanitize->text($_POST['new_first_name']) : '';
$new_last_name = isset($_POST['new_last_name']) ? $sanitize->text($_POST['new_last_name']) : '';
$new_username = isset($_POST['new_username']) ? $sanitize->text($_POST['new_username']) : '';
$new_email_address = isset($_POST['new_email_address']) ? $sanitize->text($_POST['new_email_address']) : '';

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $new_first_name != '' && $new_last_name != '' && $new_username != ''
    && $new_email_address != ''
) {

    $existing_username = '';
    $existing_email_address = '';
    $too_long = function ($value, $max) {
        return mb_strlen((string) $value, 'UTF-8') > $max || preg_match('/[\x{10000}-\x{10FFFF}]/u', (string) $value) === 1;
    };

    /*
     * A value that would be stored longer than its column (counted on the sanitized value that's stored), or with a
     * character that needs four bytes in UTF-8, is refused, since the form's limits are only in the browser and the
     * connection's non-strict SQL mode would cut it after the check. The duplicate checks are made again under the
     * settings lock, inside the save's transaction (see below).
     */
    if ($too_long($new_username, DomainMOD\User::MAX_USERNAME)) {
        // TRANSLATORS: %s is a number of characters
        $form->addFieldError('new_username', sprintf(ngettext('The username can be at most %s character.', 'The username can be at most %s characters.',
            DomainMOD\User::MAX_USERNAME), DomainMOD\User::MAX_USERNAME));
    }
    if ($too_long($new_email_address, DomainMOD\User::MAX_EMAIL)) {
        // TRANSLATORS: %s is a number of characters
        $form->addFieldError('new_email_address', sprintf(ngettext('The email address can be at most %s character.', 'The email address can be at most %s characters.',
            DomainMOD\User::MAX_EMAIL), DomainMOD\User::MAX_EMAIL));
    }

    if (DomainMOD\Form::$field_errors !== array()) {

        // (shown with the form below)

    } else {

        $new_password = $user->generatePassword(30);

        try {

            $pdo->beginTransaction();

            // The new user and their settings, recorded as one administration action (administrators only)
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);

            /*
             * The settings row first, so a sign-in that creates a user (single sign-on), Edit User, and Settings -> User
             * Profile can't pass this save with the same username or email address, then the acting administrator
             * checked again on the locked rows (see .data/plans/SSO-PLAN.local.md, "Administration writes")
             */
            list($locked_settings, $locked_provider) = DomainMOD\Sso::lockForAdmin($pdo);
            if (DomainMOD\Sso::actorProblem($pdo, $_SESSION, $locked_settings, $locked_provider) !== '') {
                throw new DomainMOD\LastAdministratorException(DomainMOD\LastAdministrator::actorMessage());
            }
            foreach (array('username' => $new_username, 'email_address' => $new_email_address) as $column => $value) {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE `" . $column . "` = :value");
                $stmt->bindValue('value', $value, PDO::PARAM_STR);
                $stmt->execute();
                if ((int) $stmt->fetchColumn() > 0) {
                    if ($column === 'username') $existing_username = 1;
                    if ($column === 'email_address') $existing_email_address = 1;
                }
                $stmt->closeCursor();
            }
            if ($existing_username === 1 || $existing_email_address === 1) throw new DomainMOD\LastAdministratorException('');

            /*
             * Single sign-on's columns, wherever they exist (read from INFORMATION_SCHEMA, not Sso::isAvailableNow(),
             * which is false while an update is unfinished): ever_signed_in and password_proven always written as 0, never
             * left to a column default, and a new identity_key
             */
            $sso_columns = '';
            $sso_values = '';
            foreach (array('ever_signed_in', 'password_proven') as $column) {
                if (DomainMOD\Sso::hasUserColumn($pdo, $column)) {
                    $sso_columns .= ', ' . $column;
                    $sso_values .= ", '0'";
                }
            }
            if (DomainMOD\Sso::hasUserColumn($pdo, 'identity_key')) {
                $sso_columns .= ', identity_key';
                $sso_values .= ', :identity_key';
            }

            $stmt = $pdo->prepare("
                INSERT INTO users
                (first_name, last_name, username, email_address, `password`, created_by, insert_time" . $sso_columns . ")
                VALUES
                (:first_name, :last_name, :username, :email_address, :new_password, :created_by, :insert_time" . $sso_values . ")");
            if ($sso_values !== '' && strpos($sso_values, ':identity_key') !== false) {
                $stmt->bindValue('identity_key', DomainMOD\Sso::newIdentityKey(), PDO::PARAM_STR);
            }
            $stmt->bindValue('first_name', $new_first_name, PDO::PARAM_STR);
            $stmt->bindValue('last_name', $new_last_name, PDO::PARAM_STR);
            $stmt->bindValue('username', $new_username, PDO::PARAM_STR);
            $stmt->bindValue('email_address', $new_email_address, PDO::PARAM_STR);
            $stmt->bindValue('new_password', $user->generateHash($new_password), PDO::PARAM_STR);
            $stmt->bindValue('created_by', $_SESSION['s_user_id'], PDO::PARAM_INT);
            $bind_timestamp = $time->stamp();
            $stmt->bindValue('insert_time', $bind_timestamp, PDO::PARAM_STR);
            $stmt->execute();

            $temp_user_id = $pdo->lastInsertId('id');
            $history_op->created('user', $temp_user_id);

            $stmt = $pdo->prepare("
                INSERT INTO user_settings
                (user_id,
                 default_currency,
                 default_category_domains,
                 default_category_ssl,
                 default_dns,
                 default_host,
                 default_ip_address_domains,
                 default_ip_address_ssl,
                 default_owner_domains,
                 default_owner_ssl,
                 default_registrar,
                 default_registrar_account,
                 default_ssl_provider,
                 default_ssl_provider_account,
                 default_ssl_type,
                 dark_mode,
                 insert_time)
                 VALUES
                 (:user_id, 'USD', :default_category_domains, :default_category_ssl, :default_dns, :default_host,
                  :default_ip_address_domains, :default_ip_address_ssl, :default_owner_domains, :default_owner_ssl,
                  :default_registrar, :default_registrar_account, :default_ssl_provider, :default_ssl_provider_account,
                  :default_ssl_type, '2', :insert_time)");
            $stmt->bindValue('user_id', $temp_user_id, PDO::PARAM_INT);
            $stmt->bindValue('default_category_domains', $_SESSION['s_system_default_category_domains'], PDO::PARAM_INT);
            $stmt->bindValue('default_category_ssl', $_SESSION['s_system_default_category_ssl'], PDO::PARAM_INT);
            $stmt->bindValue('default_dns', $_SESSION['s_system_default_dns'], PDO::PARAM_INT);
            $stmt->bindValue('default_host', $_SESSION['s_system_default_host'], PDO::PARAM_INT);
            $stmt->bindValue('default_ip_address_domains', $_SESSION['s_system_default_ip_address_domains'], PDO::PARAM_INT);
            $stmt->bindValue('default_ip_address_ssl', $_SESSION['s_system_default_ip_address_ssl'], PDO::PARAM_INT);
            $stmt->bindValue('default_owner_domains', $_SESSION['s_system_default_owner_domains'], PDO::PARAM_INT);
            $stmt->bindValue('default_owner_ssl', $_SESSION['s_system_default_owner_ssl'], PDO::PARAM_INT);
            $stmt->bindValue('default_registrar', $_SESSION['s_system_default_registrar'], PDO::PARAM_INT);
            $stmt->bindValue('default_registrar_account', $_SESSION['s_system_default_registrar_account'], PDO::PARAM_INT);
            $stmt->bindValue('default_ssl_provider', $_SESSION['s_system_default_ssl_provider'], PDO::PARAM_INT);
            $stmt->bindValue('default_ssl_provider_account', $_SESSION['s_system_default_ssl_provider_account'], PDO::PARAM_INT);
            $stmt->bindValue('default_ssl_type', $_SESSION['s_system_default_ssl_type'], PDO::PARAM_INT);
            $bind_timestamp = $time->stamp();
            $stmt->bindValue('insert_time', $bind_timestamp, PDO::PARAM_STR);
            $stmt->execute();
            $history_op->created('user_set', $pdo->lastInsertId('id'));

            // The Hosting defaults (DomainMOD\Hosting) come with the 4.27.0 database update, read from the system
            // settings themselves, since a session that began before the update doesn't have them
            if (DomainMOD\Hosting::isAvailable($pdo)) {

                $stmt = $pdo->prepare("
                    UPDATE user_settings AS us, settings AS s
                    SET us.default_category_hosting = s.default_category_hosting,
                        us.default_ip_address_hosting = s.default_ip_address_hosting,
                        us.default_owner_hosting = s.default_owner_hosting,
                        us.default_hosting_provider_account = s.default_hosting_provider_account,
                        us.default_hosting_type = s.default_hosting_type
                    WHERE us.user_id = :user_id");
                $stmt->bindValue('user_id', $temp_user_id, PDO::PARAM_INT);
                $stmt->execute();

            }

            //@formatter:on

            // No conversion rates are looked up here, so the settings lock is never held during a lookup: the new user's
            // rates are filled in by Conversion::ensureRates() on the pages that need them, starting with the Dashboard

            $history_op->finish();

            if ($pdo->InTransaction()) $pdo->commit();

            $_SESSION['s_message_success'] .= sprintf(_('User %s %s (%s / %s) added'), $new_first_name, $new_last_name, $new_username, $new_password) . '<BR><BR>';

            // Emailing them resets the password, so it's a button that posts, with the session's security token and a
            // one-time id, so a double click resets it once (see DomainMOD\Form::alreadyPosted())
            $_SESSION['s_message_success'] .= sprintf(_('You can email the credentials above to the user yourself, or have %s reset the password and email the new one to them.'), SOFTWARE_TITLE)
                . '<div class="mt-2">' . (new DomainMOD\Layout())->postButton('reset-password.php', _('Reset and Email New Password to User'), 'secondary', '',
                    array('new_username' => $new_username, 'post_once' => DomainMOD\Form::newPostOnceId())) . '</div><BR>';

            $_SESSION['s_message_success'] .= _("Use the below form to customize the new user's account.") . '<BR>';

            header("Location: edit.php?uid=" . $temp_user_id);
            exit;

        } catch (DomainMOD\LastAdministratorException $e) {

            if ($pdo->InTransaction()) $pdo->rollback();
            if ($e->getMessage() !== '') $_SESSION['s_message_danger'] .= htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
            if ($existing_username === 1) $form->addFieldError('new_username', _('A user with that username already exists'));
            if ($existing_email_address === 1) $form->addFieldError('new_email_address', _('A user with that email address already exists'));

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to add user';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

    }

} else {

    if ($_SERVER['REQUEST_METHOD'] == 'POST') {

        if ($new_first_name == '') $form->addFieldError('new_first_name', _("Enter the new user's first name"));
        if ($new_last_name == '') $form->addFieldError('new_last_name', _("Enter the new user's last name"));
        if ($new_username == '') $form->addFieldError('new_username', _("Enter the new user's username"));
        if ($new_email_address == '') $form->addFieldError('new_email_address', _("Enter the new user's email address"));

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
echo $form->showInputText('new_first_name', _('First Name') . ' (50)', '', $unsanitize->text($new_first_name), '50', '', '1', '', '', '1');
echo $form->showInputText('new_last_name', _('Last Name') . ' (50)', '', $sanitize->text($new_last_name), '50', '', '1', '', '');
echo $form->showInputText('new_username', _('Username') . ' (' . DomainMOD\User::MAX_USERNAME . ')', '', $sanitize->text($new_username), (string) DomainMOD\User::MAX_USERNAME, '', '1', '', '');
echo $form->showInputText('new_email_address', _('Email Address') . ' (' . DomainMOD\User::MAX_EMAIL . ')', '', $sanitize->text($new_email_address), (string) DomainMOD\User::MAX_EMAIL, '', '1', '', '');
echo $form->showSubmitButton(_('Add User'), '', '');
echo $form->showFormBottom('');
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<?php //@formatter:on ?>
</body>
</html>
