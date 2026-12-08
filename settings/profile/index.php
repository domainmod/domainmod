<?php
/**
 * /settings/profile/index.php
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
$log = new DomainMOD\Log('/settings/profile/index.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();
$currency = new DomainMOD\Currency();
$conversion = new DomainMOD\Conversion();
$language = new DomainMOD\Language();

$timestamp = $time->stamp();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/settings-profile.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$new_first_name = isset($_POST['new_first_name']) ? $sanitize->text($_POST['new_first_name']) : '';
$new_last_name = isset($_POST['new_last_name']) ? $sanitize->text($_POST['new_last_name']) : '';
$new_email_address = isset($_POST['new_email_address']) ? $sanitize->text($_POST['new_email_address']) : '';
$new_language = isset($_POST['new_language']) ? $sanitize->text($_POST['new_language']) : '';
$new_currency = isset($_POST['new_currency']) ? $sanitize->text($_POST['new_currency']) : '';
$new_timezone = isset($_POST['new_timezone']) ? $sanitize->text($_POST['new_timezone']) : '';
$new_expiration_emails = (int) ($_POST['new_expiration_emails'] ?? 0);

/*
 * The form's baselines (see .data/plans/SSO-PLAN.local.md, "Email changes in an SSO session"): the email address and
 * currency it was opened with, read from the user's rows when it's first drawn (never s_email_address or
 * s_default_currency, which every tab shares), and carried over unchanged when a refused save shows the form again
 */
$base_email_address = is_string($_POST['base_email_address'] ?? null) ? $_POST['base_email_address'] : null;
$base_currency = is_string($_POST['base_currency'] ?? null) ? $_POST['base_currency'] : null;
$current_password = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
$sso_session = DomainMOD\Sso::isSsoSession($_SESSION);
$stmt = $pdo->prepare("
    SELECT u.email_address, u.`password`" . (DomainMOD\Sso::hasUserColumn($pdo, 'password_sign_in') ? ', u.password_sign_in' : '') . ", us.default_currency
    FROM users AS u
    LEFT JOIN user_settings AS us ON us.user_id = u.id
    WHERE u.id = :user_id");
$stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
$stmt->execute();
$profile_row = $stmt->fetch(PDO::FETCH_ASSOC);
$stmt->closeCursor();
if ($base_email_address === null) $base_email_address = (string) ($profile_row['email_address'] ?? '');
if ($base_currency === null) $base_currency = (string) ($profile_row['default_currency'] ?? '');
// The Current Password field shows only for an SSO session of a user with password sign-in
$asks_password = $sso_session && (int) ($profile_row['password_sign_in'] ?? 1) === 1;

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $new_first_name != "" && $new_last_name != "" && $new_email_address != "") {

    // A value stored longer than its column (counted on the sanitized value), or with a four-byte character, is refused
    if (mb_strlen($new_email_address, 'UTF-8') > DomainMOD\User::MAX_EMAIL || preg_match('/[\x{10000}-\x{10FFFF}]/u', $new_email_address) === 1) {
        // TRANSLATORS: %s is a number of characters
        $form->addFieldError('new_email_address', sprintf(ngettext('The email address can be at most %s character.', 'The email address can be at most %s characters.',
            DomainMOD\User::MAX_EMAIL), DomainMOD\User::MAX_EMAIL));
    }

    // The rates for a new currency, looked up first, with no lock held (see Conversion::lookupRates())
    $currency_changing = $new_currency !== '' && $new_currency !== $base_currency;
    $looked_up = $currency_changing && DomainMOD\Form::$field_errors === array() ? $conversion->lookupRates($new_currency) : false;
    $lookup_out_of_time = $currency_changing && $conversion->out_of_time;

    // The checks every save makes on the locked rows: the user's row still has the email address the form was opened
    // with, is active, and has the session's password hash and MFA stamp, and the session still passes
    $row_checks = function ($row, $expected_email, $settings, $provider) use ($pdo) {
        if (!$row || (string) $row['active'] !== '1' || !hash_equals((string) $row['email_address'], (string) $expected_email)) return false;
        $session_row = array('id' => $row['id'], 'active' => $row['active'], 'password' => $row['password'], 'stamp' => $row['stamp'],
            'same_username' => $row['same_username']);
        return DomainMOD\Sso::sessionStillValid($pdo, $_SESSION, $settings, $provider, $session_row) === '';
    };
    // (same_username: the session's username compared as System::authCheckResult() compares it, see Sso::sessionStillValid())
    $user_columns = "id, active, `password`, email_address, two_factor_stamp AS stamp, (username = :session_username) AS same_username" . (DomainMOD\Sso::hasUserColumn($pdo, 'password_sign_in') ? ', password_sign_in' : '');

    if (DomainMOD\Form::$field_errors === array()) {

        $email_left = null;
        try {

            /*
             * The first transaction: the user's row (the names and the email). It locks the settings row when the email
             * changes, and on every save from an SSO session (whose HTTPS conditions are rechecked from that row), then
             * for an SSO session the provider's row, then the user's row, in the order TwoFactor::inTransaction() uses.
             */
            $email_changing = $new_email_address !== $base_email_address;
            $pdo->beginTransaction();
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ACCOUNT, $_SESSION['s_user_id']);
            $locked_settings = ($email_changing || $sso_session) ? DomainMOD\Sso::lockSettings($pdo) : DomainMOD\Sso::settings($pdo);
            $locked_provider = $sso_session && DomainMOD\Sso::hasProviderTable($pdo) ? DomainMOD\Sso::lockProvider($pdo) : false;
            $stmt = $pdo->prepare("SELECT " . $user_columns . " FROM users WHERE id = :user_id FOR UPDATE");
            $stmt->bindValue('session_username', (string) ($_SESSION['s_username'] ?? ''), PDO::PARAM_STR);
            $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
            $stmt->execute();
            $locked_user = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$row_checks($locked_user, $base_email_address, $locked_settings, $locked_provider)) {
                throw new DomainMOD\LastAdministratorException(_('Your account changed while this page was open, so your profile wasn\'t updated. Check it, then try again.'));
            }

            if ($new_email_address !== $locked_user['email_address']) {
                // The duplicate check, under the settings lock, as Add User and Edit User make it
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email_address = :email_address AND id != :user_id");
                $stmt->bindValue('email_address', $new_email_address, PDO::PARAM_STR);
                $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
                $stmt->execute();
                $taken = (int) $stmt->fetchColumn() > 0;
                $stmt->closeCursor();
                if ($taken) {
                    $form->addFieldError('new_email_address', _('A user with that email address already exists'));
                    throw new DomainMOD\LastAdministratorException('');
                }
                // An SSO session changing the email of a user with password sign-in needs the current password, so the
                // provider account can't be used to send the user's password resets to an address of its own
                if ($sso_session && (int) ($locked_user['password_sign_in'] ?? 1) === 1) {
                    $user_helper = new DomainMOD\User();
                    $password_ok = $current_password !== '' && (password_verify($current_password, (string) $locked_user['password'])
                        || hash_equals((string) $locked_user['password'], $user_helper->generateLegacyHash($current_password)));
                    if (!$password_ok) {
                        $form->addFieldError('current_password', _('That password is not right.'));
                        throw new DomainMOD\LastAdministratorException('');
                    }
                }
            }

            $history_before = $history_op->capture('user', array((int) $_SESSION['s_user_id']), array('first_name', 'last_name', 'email_address'));
            $stmt = $pdo->prepare("
                UPDATE users
                SET first_name = :new_first_name,
                    last_name = :new_last_name,
                    email_address = :new_email_address,
                    update_time = :timestamp
                WHERE id = :user_id");
            $stmt->bindValue('new_first_name', $new_first_name, PDO::PARAM_STR);
            $stmt->bindValue('new_last_name', $new_last_name, PDO::PARAM_STR);
            $stmt->bindValue('new_email_address', $new_email_address, PDO::PARAM_STR);
            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
            $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
            $stmt->execute();
            // A new address is a new destination for the user's Email to me channel (see DomainMOD\Notify::emailAddressChanged())
            if ($new_email_address !== $locked_user['email_address']) DomainMOD\Notify::emailAddressChanged($pdo, (int) $_SESSION['s_user_id']);
            $history_op->compare($history_before);
            $history_op->finish();
            $pdo->commit();
            $email_left = $new_email_address;

            // The session matches the saved row as soon as it commits, whatever the second transaction does
            $_SESSION['s_first_name'] = $new_first_name;
            $_SESSION['s_last_name'] = $new_last_name;
            $_SESSION['s_email_address'] = $new_email_address;

            /*
             * The second transaction: the preferences, and the currency with its rates when the batch looked up above is
             * complete for the currencies in use as they are now (read with locking reads, one per fee table, at
             * REPEATABLE READ, so a fee added in another currency meanwhile waits for this to commit, or makes the batch
             * incomplete). Otherwise the saved currency and its rates are kept, and the user is told to try again.
             */
            if ($currency_changing) $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
            $pdo->beginTransaction();
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ACCOUNT, $_SESSION['s_user_id']);
            $stmt = $pdo->prepare("
                SELECT id, default_currency
                FROM user_settings
                WHERE user_id = :user_id
                ORDER BY id
                FOR UPDATE");
            $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
            $stmt->execute();
            $settings_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$settings_rows) {
                // every user has a settings row; without one there's nothing to save the preferences to
                $pdo->rollBack();
                $_SESSION['s_message_danger'] .= _('Your settings couldn\'t be found, so your profile wasn\'t updated.') . '<BR>';
                header("Location: index.php");
                exit;
            }
            // For an SSO session, the provider's row is read again (no lock, so a fee edit holding its rows while it
            // looks rates up never makes this save hold the settings row other sign-ins need), so the session is
            // checked against the provider as it is now, not as this request first read it. These plain reads come
            // after the user_settings lock, so under REPEATABLE READ their snapshot includes whatever committed while
            // this save waited for it.
            $second_settings = DomainMOD\Sso::settings($pdo);
            $second_provider = $sso_session && DomainMOD\Sso::hasProviderTable($pdo) ? DomainMOD\Sso::provider($pdo, true) : false;
            $stmt = $pdo->prepare("SELECT " . $user_columns . " FROM users WHERE id = :user_id");
            $stmt->bindValue('session_username', (string) ($_SESSION['s_username'] ?? ''), PDO::PARAM_STR);
            $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
            $stmt->execute();
            $plain_user = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$row_checks($plain_user, $email_left, $second_settings, $second_provider)) {
                $pdo->rollBack();
                $_SESSION['s_message_warning'] .= _('Your name and email address were saved, but your account changed before your other settings could be, so they weren\'t.') . '<BR>';
                header("Location: index.php");
                exit;
            }
            $history_settings_ids = array_column($settings_rows, 'id');
            $history_settings_before = $history_op->capture('user_set', $history_settings_ids,
                array('default_language', 'default_currency', 'default_timezone', 'expiration_emails'));

            $saved_currency = (string) $settings_rows[0]['default_currency'];
            $currency_to_save = $saved_currency;
            $currency_failed = false;
            if ($currency_changing) {
                $complete = false;
                if (is_array($looked_up) && $saved_currency === $base_currency) {
                    $complete = true;
                    foreach ($conversion->lockedActiveCurrencyIds($pdo) as $currency_id) {
                        if (!array_key_exists((int) $currency_id, $looked_up)) $complete = false;
                    }
                }
                if ($complete) {
                    $currency_to_save = $new_currency;
                    $conversion->writeRates($_SESSION['s_user_id'], $looked_up);
                    $kept_rate_ids = array_keys($looked_up);
                    // The new currency's own rate, 1, always written (updating a row that's already there), so a
                    // same-currency amount never shows "No rate"
                    $new_currency_id = (new DomainMOD\Currency())->getCurrencyId($new_currency);
                    if ($new_currency_id) {
                        $conversion->writeRates($_SESSION['s_user_id'], array((int) $new_currency_id => 1));
                        $kept_rate_ids[] = (int) $new_currency_id;
                    }
                    // Every other rate of the user's converts into the old currency, so it goes (see
                    // Conversion::dropOtherRates()), and ensureRates() or the update task fetches it again
                    $conversion->dropOtherRates($_SESSION['s_user_id'], $kept_rate_ids);
                } else {
                    $currency_failed = true;
                }
            }

            if ($new_language != DEFAULT_LANGUAGE) {

                // gettext was set up in the session's language, so it's switched here, and the success messages
                // saved for the page after the redirect are translated into the new language.
                setlocale(LC_ALL, $new_language);

            }

            $stmt = $pdo->prepare("
                UPDATE user_settings
                SET default_language = :new_language,
                    default_currency = :new_currency,
                    default_timezone = :new_timezone,
                    expiration_emails = :new_expiration_emails,
                    update_time = :timestamp
                WHERE user_id = :user_id");
            $stmt->bindValue('new_language', $new_language, PDO::PARAM_STR);
            $stmt->bindValue('new_currency', $currency_to_save, PDO::PARAM_STR);
            $stmt->bindValue('new_timezone', $new_timezone, PDO::PARAM_STR);
            $stmt->bindValue('new_expiration_emails', $new_expiration_emails, PDO::PARAM_INT);
            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
            $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
            $stmt->execute();

            $history_op->compare($history_settings_before);
            $history_op->finish();

            if ($pdo->InTransaction()) $pdo->commit();

            // The session after the commit, with the currency the transaction actually saved
            $_SESSION['s_default_language'] = $new_language;
            $_SESSION['s_default_language_name'] = $language->getLangName($new_language);
            $_SESSION['s_default_currency'] = $currency_to_save;
            $_SESSION['s_default_timezone'] = $new_timezone;
            $_SESSION['s_expiration_emails'] = $new_expiration_emails;

            list($_SESSION['s_default_currency_name'], $_SESSION['s_default_currency_symbol'],
                $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space'])
                = $currency->getCurrencyInfo($currency_to_save);

            if ($currency_failed) {
                $_SESSION['s_message_warning'] .= ($lookup_out_of_time
                    ? _("Your currency wasn't changed, because its conversion rates took too long to look up. Try the change again in Settings -> User Profile.")
                    : _("Your currency wasn't changed, because its conversion rates couldn't be looked up. Try the change again in Settings -> User Profile.")) . '<BR>';
            } elseif ($currency_changing) {
                $_SESSION['s_message_success'] .= _('Conversion Rates updated.') . '<BR>';
            }
            $_SESSION['s_message_success'] .= _('Your profile was updated.') . '<BR>';

            header("Location: index.php");
            exit;

        } catch (DomainMOD\LastAdministratorException $e) {

            if ($pdo->InTransaction()) $pdo->rollback();
            if ($e->getMessage() !== '') $_SESSION['s_message_danger'] .= htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to update profile';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

    }

} else {

    if ($_SERVER['REQUEST_METHOD'] == 'POST') {

        if ($new_email_address == "") $form->addFieldError('new_email_address', _('Your email address could not be updated'));
        if ($new_first_name == "") $form->addFieldError('new_first_name', _('Your first name could not be updated'));
        if ($new_last_name == "") $form->addFieldError('new_last_name', _('Your last name could not be updated'));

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

if ($new_first_name != "") {
    $temp_first_name = $new_first_name;
} else {
    $temp_first_name = $_SESSION['s_first_name'];
}
echo $form->showInputText('new_first_name', _('First Name') . ' (50)', '', $unsanitize->text($temp_first_name), '50', '', '1', '', '');

if ($new_last_name != "") {
    $temp_last_name = $new_last_name;
} else {
    $temp_last_name = $_SESSION['s_last_name'];
}
echo $form->showInputText('new_last_name', _('Last Name') . ' (50)', '', $unsanitize->text($temp_last_name), '50', '', '1', '', '');

// From the user's row when the form is first drawn, not s_email_address
if ($new_email_address != "") {
    $temp_email_address = $new_email_address;
} else {
    $temp_email_address = $base_email_address;
}
echo $form->showInputText('new_email_address', _('Email Address') . ' (' . DomainMOD\User::MAX_EMAIL . ')', '', $unsanitize->text($temp_email_address), (string) DomainMOD\User::MAX_EMAIL, '', '1', '', '');
if ($asks_password) {
    echo $form->showInputText('current_password', _('Current Password'), _('Needed to change your email address, since password resets are sent to it.'), '', '72', 'current', '', '', '');
}
echo $form->showInputHidden('base_email_address', $base_email_address);
echo $form->showInputHidden('base_currency', $base_currency);

echo $form->showDropdownTop('new_language', _('Language'), '', '', '');

$result = $pdo->query("
    SELECT name, language
    FROM languages
    ORDER BY name")->fetchAll();

foreach ($result as $row) {

    echo $form->showDropdownOption($row->language, $row->name . ' [' . $row->language . ']', $_SESSION['s_default_language']);

}

echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_currency', _('Currency'), '', '', '');

$result = $pdo->query("
    SELECT currency, `name`, symbol
    FROM currencies
    ORDER BY name")->fetchAll();

foreach ($result as $row) {

    echo $form->showDropdownOption($row->currency, $row->name . ' (' . $row->currency . ' ' . $row->symbol . ')', $_SERVER['REQUEST_METHOD'] == 'POST' && $new_currency !== '' ? $new_currency : $base_currency);

}

echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_timezone', _('Time Zone'), '', '', '');

$result = $pdo->query("
    SELECT timezone
    FROM timezones
    ORDER BY timezone")->fetchAll();

foreach ($result as $row) {

    echo $form->showDropdownOption($row->timezone, $row->timezone, $_SESSION['s_default_timezone']);

}

echo $form->showDropdownBottom('');

if ($new_expiration_emails !== 0) {
    $temp_expiration_emails = $new_expiration_emails;
} else {
    $temp_expiration_emails = $_SESSION['s_expiration_emails'];
}

// TRANSLATORS: The two %s wrap the link to the Notifications page in Settings and must stay.
$notify_line = DomainMOD\Notify::isAvailable($pdo) ? sprintf(_('To get reminders and change alerts in a chat service or through a webhook, use %sSettings -> Notifications%s.'),
    '<a href="' . htmlspecialchars(WEB_ROOT . '/settings/notifications/', ENT_QUOTES, 'UTF-8') . '">', '</a>') : '';
echo $form->showSwitch(_('Subscribe to expiration emails for domains, hosting services, and SSL certificates?'), $notify_line, 'new_expiration_emails', $temp_expiration_emails, '', '<BR><BR>');

echo $form->showSubmitButton(_('Update Profile'), '', '');
echo $form->showFormBottom('');
?>

<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
