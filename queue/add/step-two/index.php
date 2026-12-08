<?php
/**
 * /queue/add/step-two/index.php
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
require_once __DIR__ . '/../../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$log = new DomainMOD\Log('/queue/add/step-two/index.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$domain = new DomainMOD\Domain();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();
$ssl_queue = new DomainMOD\SslQueue();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/queue-add.inc.php';

$system->authCheck();
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');
$pdo = $deeb->cnxx;

$new_raid = (int) ($_REQUEST['new_raid'] ?? 0);
$raw_domain_list = isset($_POST['raw_domain_list']) ? $sanitize->text($_POST['raw_domain_list']) : '';
// The SSL tick box, shown once the database update adds the SSL Queue, and ticked when the form is first shown
// unless Find Missing SSL Certificates is on (it then looks for these certificates too). Its lookups are only queued
// for a pasted list, never for domains the registrar supplies.
$ssl_queue_available = $ssl_queue->isAvailable();
$ssl_find_on = $ssl_queue_available && DomainMOD\SslFind::isOn();
$new_import_ssl = ($_SERVER['REQUEST_METHOD'] == 'POST') ? (int) isset($_POST['new_import_ssl']) : ($ssl_find_on ? 0 : 1);

// the chosen account's registrar details, empty until an account is chosen (the form can be submitted without one)
$api_registrar_name = $registrar_notes = '';
$req_account_username = $req_account_password = $req_account_id = $req_reseller_id = $req_api_app_name = '0';
$req_api_key = $req_api_secret = $req_ip_address = $lists_domains = '0';
$ret_expiry_date = $ret_dns_servers = $ret_privacy_status = $ret_autorenewal_status = '0';
$account_username = $account_password = $account_id = $reseller_id = $api_app_name = $api_key = $api_secret = '';
$api_ip_id = 0;
$unreadable_credentials = array();

if ($new_raid !== 0) {

    $stmt = $pdo->prepare("
        SELECT apir.name, apir.req_account_username, apir.req_account_password, apir.req_account_id,
               apir.req_reseller_id, apir.req_api_app_name, apir.req_api_key, apir.req_api_secret, apir.req_ip_address,
               apir.lists_domains, apir.ret_expiry_date, apir.ret_dns_servers, apir.ret_privacy_status,
               apir.ret_autorenewal_status, apir.notes, ra.username, ra.password, ra.account_id, ra.reseller_id,
               ra.api_app_name, ra.api_key, ra.api_secret, ra.api_ip_id
        FROM registrar_accounts AS ra, registrars AS r, api_registrars AS apir
        WHERE ra.registrar_id = r.id
          AND r.api_registrar_id = apir.id
          AND ra.id = :new_raid");
    $stmt->bindValue('new_raid', $new_raid, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $api_registrar_name = $result->name;
        $req_account_username = $result->req_account_username;
        $req_account_password = $result->req_account_password;
        $req_account_id = $result->req_account_id;
        $req_reseller_id = $result->req_reseller_id;
        $req_api_app_name = $result->req_api_app_name;
        $req_api_key = $result->req_api_key;
        $req_api_secret = $result->req_api_secret;
        $req_ip_address = $result->req_ip_address;
        $lists_domains = $result->lists_domains;
        $ret_expiry_date = $result->ret_expiry_date;
        $ret_dns_servers = $result->ret_dns_servers;
        $ret_privacy_status = $result->ret_privacy_status;
        $ret_autorenewal_status = $result->ret_autorenewal_status;
        $registrar_notes = $result->notes;
        $account_username = $result->username;
        $account_password = $result->password;
        $account_id = $result->account_id;
        $reseller_id = $result->reseller_id;
        $api_app_name = $result->api_app_name;
        $api_key = $result->api_key;
        $api_secret = $result->api_secret;
        $api_ip_id = $result->api_ip_id;
        // The saved credentials the API will use that this installation's key can't read (see DomainMOD\SecretBox),
        // the optional ones included (such as Dynadot's API secret, which picks its current API): the account's
        // domains can't be queued until they're entered again
        $unreadable_credentials = DomainMOD\Api::unreadableCredentials($pdo, $new_raid);

    } else {

        // An account that doesn't exist, or whose registrar has no API support, has no API details to show, so go back
        // to step one and say why.
        $stmt = $pdo->prepare("
            SELECT registrar_id
            FROM registrar_accounts
            WHERE id = :new_raid");
        $stmt->bindValue('new_raid', $new_raid, PDO::PARAM_INT);
        $stmt->execute();
        $temp_registrar_id = $stmt->fetchColumn();

        if ($temp_registrar_id !== false) {

            $_SESSION['s_message_danger'] .= _("Either the registrar associated with this account doesn't have API support, or you haven't yet updated the registrar to indicate API support.") . '<BR><BR>' .
                sprintf(_('Please check the %sregistrar%s and try again.'), '<a class="alert-link" href="' . $web_root . '/assets/edit/registrar.php?rid=' . (int) $temp_registrar_id . '">', '</a>') . '<BR>';

        } else {

            $_SESSION['s_message_danger'] .= _('Please choose the registrar account.') . '<BR>';

        }

        header("Location: ../step-one/");
        exit;

    }

}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && DomainMOD\Freenom::isShutDown($api_registrar_name)) {

    // Refused: Freenom's API has shut down, so nothing it would need to answer is queued
    $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\Freenom::queueRefusal(), ENT_QUOTES, 'UTF-8') . '<BR>';

} elseif ($_SERVER['REQUEST_METHOD'] == 'POST' && $unreadable_credentials) {

    // Refused, not only warned: nothing is queued for an account whose credentials can't be read
    $_SESSION['s_message_danger'] .= htmlspecialchars(_("The registrar account's saved API credentials can't be read with this installation's key, so nothing was added to the queue. Enter them again on the account's edit page, then try again."), ENT_QUOTES, 'UTF-8') . '<BR>';

} elseif ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $format = new DomainMOD\Format();
    $domain_array = $format->cleanAndSplitDomains($raw_domain_list);

    // If the registrar has the ability to retrieve the list of domains
    if ($lists_domains == '1' && $raw_domain_list == '') {

        if ($new_raid === 0) {

            if ($new_raid === 0) $_SESSION['s_message_danger'] .= _('Please choose the registrar account.') . '<BR>';

        } else {

            try {

                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    SELECT ra.owner_id, ra.registrar_id, r.api_registrar_id
                    FROM registrar_accounts AS ra, registrars AS r
                    WHERE ra.registrar_id = r.id
                      AND ra.id = :new_raid");
                $stmt->bindValue('new_raid', $new_raid, PDO::PARAM_INT);
                $stmt->execute();
                $result = $stmt->fetch();
                $stmt->closeCursor();

                if (!$result) {

                    // The account was deleted while the form was open (or the form was changed), so nothing is saved.
                    if ($pdo->InTransaction()) $pdo->rollback();
                    $_SESSION['s_message_danger'] .= _('The registrar account you chose no longer exists. Please choose another one.') . '<BR>';
                    header("Location: ../step-one/");
                    exit;

                }

                $temp_owner_id = $result->owner_id;
                $temp_registrar_id = $result->registrar_id;
                $temp_api_registrar_id = $result->api_registrar_id;

                $stmt = $pdo->prepare("
                    INSERT INTO domain_queue_list
                    (api_registrar_id, owner_id, registrar_id, account_id, created_by, insert_time)
                    VALUES
                    (:api_registrar_id, :owner_id, :registrar_id, :new_raid, :user_id, :timestamp)");
                $stmt->bindValue('api_registrar_id', $temp_api_registrar_id, PDO::PARAM_INT);
                $stmt->bindValue('owner_id', $temp_owner_id, PDO::PARAM_INT);
                $stmt->bindValue('registrar_id', $temp_registrar_id, PDO::PARAM_INT);
                $stmt->bindValue('new_raid', $new_raid, PDO::PARAM_INT);
                $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
                $timestamp = $time->stamp();
                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                $stmt->execute();

                $_SESSION['s_domains_in_list_queue'] = '1';

                if ($pdo->InTransaction()) $pdo->commit();

                $_SESSION['s_message_success'] .= _('Registrar Account Added To Domain List Queue') . '<BR>';

                header("Location: ./");
                exit;

            } catch (Exception $e) {

                if ($pdo->InTransaction()) $pdo->rollback();

                $log_message = 'Unable to add registrar account to domain list queue';
                $log_extra = array('Error' => $e);
                $log->critical($log_message, $log_extra);

                // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                throw $e;

            }

        }

    } else { // If the registrar's API DOES NOT have the ability to retrieve the list of domains, or if there's a
             // problem with he automatic import, use the list supplied

        // check to make sure that the registrar associated with the account has API support
        $stmt = $pdo->prepare("
            SELECT ra.id, ra.registrar_id
            FROM registrar_accounts AS ra, registrars AS r, api_registrars AS ar
            WHERE ra.registrar_id = r.id
              AND r.api_registrar_id = ar.id
              AND ra.id = :new_raid");
        $stmt->bindValue('new_raid', $new_raid, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchAll();

        if ($result) {

            $has_api_support = '1';

        } else {

            $stmt2 = $pdo->prepare("
                SELECT registrar_id
                FROM registrar_accounts
                WHERE id = :new_raid");
            $stmt2->bindValue('new_raid', $new_raid, PDO::PARAM_INT);
            $stmt2->execute();
            $temp_registrar_id = $stmt2->fetchColumn();

            $has_api_support = '0';

        }

        if ($new_raid === 0 || $raw_domain_list == '' || $has_api_support != '1') {

            if ($has_api_support != '1' && $new_raid !== 0) {

                $_SESSION['s_message_danger'] .= _("Either the registrar associated with this account doesn't have API support, or you haven't yet updated the registrar to indicate API support.") . '<BR><BR>' .
                    sprintf(_('Please check the %sregistrar%s and try again.'), '<a class="alert-link" href="' . $web_root . '/assets/edit/registrar.php?rid=' . $temp_registrar_id . '">', '</a>') . '<BR>';

            } else {

                if ($new_raid === 0) $_SESSION['s_message_danger'] .= _('Please choose the registrar account.') . '<BR>';
                if ($raw_domain_list == '') $form->addFieldError('raw_domain_list', _('Enter the list of domains to add to the queue'));

            }

        } else {

            list($invalid_to_display, $invalid_domains, $invalid_count, $temp_result_message) = $domain->findInvalidDomains($domain_array);

            if ($raw_domain_list == "" || $invalid_domains == 1) {

                if ($invalid_domains == 1) {

                    if ($invalid_count == 1) {

                        $_SESSION['s_message_danger'] .= sprintf(_('There is %s invalid domain on your list.'), number_format($invalid_count)) . '<BR><BR>' . $temp_result_message;

                    } else {

                        $_SESSION['s_message_danger'] .= sprintf(_('There are %s invalid domains on your list.'), number_format($invalid_count)) . '<BR><BR>' . $temp_result_message;

                        if (($invalid_count - $invalid_to_display) == 1) {

                            $_SESSION['s_message_danger'] .= '<BR>' . sprintf(_('Plus %s other'), number_format($invalid_count - $invalid_to_display)) . '<BR>';

                        } elseif (($invalid_count - $invalid_to_display) > 1) {

                            $_SESSION['s_message_danger'] .= '<BR>' . sprintf(_('Plus %s others'), number_format($invalid_count - $invalid_to_display)) . '<BR>';
                        }

                    }

                } else {

                    $form->addFieldError('raw_domain_list', _('Enter the list of domains to add to the queue'));

                }
                $submission_failed = 1;

            } else {

                $date = new DomainMOD\Date();

                // set by the two checks below when a domain is already in DomainMOD or in the queue
                $has_existing_domains = '0';
                $has_existing_domains_queue = '0';

                // cycle through domains here
                foreach ($domain_array as $key => $new_domain) {

                    $stmt = $pdo->prepare("
                        SELECT domain
                        FROM domains
                        WHERE domain = :new_domain");
                    $stmt->bindValue('new_domain', $new_domain, PDO::PARAM_STR);
                    $stmt->execute();
                    $result = $stmt->fetchAll();

                    if ($result) {

                        $has_existing_domains = '1';

                    }

                }

                // cycle through domains here
                foreach ($domain_array as $key => $new_domain) {

                    $stmt = $pdo->prepare("
                        SELECT domain
                        FROM domain_queue
                        WHERE domain = :new_domain");
                    $stmt->bindValue('new_domain', $new_domain, PDO::PARAM_STR);
                    $stmt->execute();
                    $result = $stmt->fetchAll();

                    if ($result) {

                        $has_existing_domains_queue = '1';

                    }

                }

                if ($new_raid === 0 || $has_existing_domains == '1' || $has_existing_domains_queue == '1') {

                    if ($has_existing_domains == '1') $_SESSION['s_message_danger'] .= sprintf(_('At least one of the domains you entered already exists in %s. %s You should run the domain list through a Segment filter to determine which one(s).'), SOFTWARE_TITLE, '<BR><BR>') . '<BR>';
                    if ($has_existing_domains_queue == '1') $_SESSION['s_message_danger'] .= _('At least one of the domains you entered is already in the domain queue.') . '<BR>';
                    if ($new_raid === 0) $_SESSION['s_message_danger'] .= _('Please choose the registrar account.') . '<BR>';

                    $submission_failed = 1;

                } else {

                    try {

                        $pdo->beginTransaction();

                        $stmt = $pdo->prepare("
                            SELECT ra.owner_id, ra.registrar_id, r.api_registrar_id
                            FROM registrar_accounts AS ra, registrars AS r
                            WHERE ra.registrar_id = r.id
                              AND ra.id = :raid");
                        $stmt->bindValue('raid', $new_raid, PDO::PARAM_INT);
                        $stmt->execute();
                        $result = $stmt->fetch();
                        $stmt->closeCursor();

                        if (!$result) {

                            // The account was deleted while the form was open (or the form was changed), so nothing is saved.
                            if ($pdo->InTransaction()) $pdo->rollback();
                            $_SESSION['s_message_danger'] .= _('The registrar account you chose no longer exists. Please choose another one.') . '<BR>';
                            header("Location: ../step-one/");
                            exit;

                        }

                        $temp_owner_id = $result->owner_id;
                        $temp_registrar_id = $result->registrar_id;
                        $temp_api_registrar_id = $result->api_registrar_id;

                        // cycle through domains here
                        foreach ($domain_array as $key => $new_domain) {

                            $domain_temp = new DomainMOD\Domain();
                            $new_tld = $domain_temp->getTld($new_domain);

                            $stmt = $pdo->prepare("
                                INSERT INTO domain_queue
                                (api_registrar_id, domain, owner_id, registrar_id, account_id, tld, created_by, insert_time)
                                VALUES
                                (:api_registrar_id, :new_domain, :owner_id, :registrar_id, :new_raid, :new_tld, :user_id, :timestamp)");
                            $stmt->bindValue('api_registrar_id', $temp_api_registrar_id, PDO::PARAM_INT);
                            $stmt->bindValue('new_domain', $new_domain, PDO::PARAM_STR);
                            $stmt->bindValue('owner_id', $temp_owner_id, PDO::PARAM_INT);
                            $stmt->bindValue('registrar_id', $temp_registrar_id, PDO::PARAM_INT);
                            $stmt->bindValue('new_raid', $new_raid, PDO::PARAM_INT);
                            $stmt->bindValue('new_tld', $new_tld, PDO::PARAM_STR);
                            $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
                            $timestamp = $time->stamp();
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            $stmt->execute();

                        } // finish cycling through domains here

                        $_SESSION['s_domains_in_queue'] = '1';

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains Added To Queue') . '<BR>';

                        // The SSL certificate lookups, in their own transaction now the domains are committed (it never
                        // throws)
                        if ($ssl_queue_available && $new_import_ssl === 1) {

                            list($ssl_success, $ssl_warning) = $ssl_queue->queueDomainLookups($domain_array, $_SESSION['s_user_id']);
                            $_SESSION['s_message_success'] .= $ssl_success;
                            $_SESSION['s_message_warning'] .= $ssl_warning;

                        }

                        header('Location: ../../../queue/');
                        exit;

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to add domains to queue';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                }

            }

        }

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
<?php echo $layout->stepIndicator(array(_('Registrar Account'), _('Domains')), 2, _('Domain Queue steps')); ?>
<?php
// Freenom's API has shut down, so a Freenom account gets the notice and Go Back only: no API requirements, registrar
// notes, or form fields that would only lead to the refusal above
$freenom_shut_down = DomainMOD\Freenom::isShutDown($api_registrar_name);
if ($freenom_shut_down) {
    echo $system->showMessageWarning(htmlspecialchars(DomainMOD\Freenom::shutDownNote(), ENT_QUOTES, 'UTF-8'));
}
if ($new_raid !== 0 && !$freenom_shut_down) {

    $account_url = $web_root . '/assets/edit/registrar-account.php?raid=' . $new_raid; ?>

    <h2 class="h5 mt-2"><?php echo _('API Requirements'); ?></h2>
    <p><?php echo sprintf(_('%s requires the following credentials in order to use their API. These credentials must be saved with the %sregistrar account asset%s.'), htmlentities($api_registrar_name, ENT_QUOTES, 'UTF-8'), '<a href="' . $account_url . '">', '</a>'); ?></p>
    <ul><?php

    // Each credential the registrar's API needs (its flag, its label, and whether the account is missing it), shown
    // with a line under it saying it's saved, or that it's missing with a link to the registrar account to add it
    $requirements = array(
        array($req_account_username, _('Registrar Account Username'), $account_username == ''),
        array($req_account_password, _('Registrar Account Password'), $account_password == '', 'password'),
        array($req_account_id, _('Registrar Account ID'), $account_id == '', 'account_id'),
        array($req_reseller_id, _('Reseller ID'), $reseller_id == '' || $reseller_id == '0'),
        array($req_api_app_name, _('API Application Name'), $api_app_name == ''),
        array($req_api_key, _('API Key'), $api_key == '', 'api_key'),
        // An optional API secret the API still uses (Dynadot's) is listed when it can't be read
        array(in_array('api_secret', $unreadable_credentials, true) ? '1' : $req_api_secret, _('API Secret'), $api_secret == '', 'api_secret'),
        array($req_ip_address, _('Connecting IP Address'), $api_ip_id == '0'),
    );

    foreach ($requirements as $requirement_row) {

        list($is_required, $requirement, $is_missing) = $requirement_row;
        if ($is_required != '1') continue;

        echo '<li>' . $requirement;
        if (in_array($requirement_row[3] ?? '', $unreadable_credentials, true)) {
            echo '<div class="invalid-feedback d-block"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> '
                . htmlspecialchars(_("The saved value can't be read with this installation's key. Enter it again on the account's edit page."), ENT_QUOTES, 'UTF-8')
                . ' <a href="' . $account_url . '">' . _('Edit the registrar account') . '</a></div>';
        } elseif ($is_missing) {
            // TRANSLATORS: Shown under a credential the registrar account doesn't have yet. The two %s wrap the link to the registrar account and must stay.
            echo '<div class="invalid-feedback d-block"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> ' . sprintf(_('Missing. %sAdd it to the registrar account.%s'), '<a href="' . $account_url . '">', '</a>') . '</div>';
        } else {
            echo '<div class="form-text text-success-emphasis"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> ' . _('Saved') . '</div>';
        }
        echo '</li>';

    } ?>
    </ul><?php

}

$registrar_notes = $registrar_notes ?? '';
if ($registrar_notes != '' && !$freenom_shut_down) {

    echo '<h2 class="h5 mt-4">' . _('Registrar Notes') . '</h2>';
    echo '<p>' . $registrar_notes . '</p>';

}
echo $form->showFormTop('');

if ($new_raid !== 0 && !$freenom_shut_down) {

    if ($lists_domains == '1') {

        echo '<h2 class="h5 mt-4">' . _('Domain List') . '</h2>';

        echo '<p>' . sprintf(_("The %s API has a domain list feature, so you don't even have to supply a list of the domains you want to import, %s will retrieve them for you automatically."), htmlentities($api_registrar_name, ENT_QUOTES, 'UTF-8'), SOFTWARE_TITLE) . '</p>';

        echo $form->showInputTextarea('raw_domain_list', _('Domains to add (one per line)') . ' (' . DomainMOD\Format::toLower(_('Optional')) . ')', '', $unsanitize->text($raw_domain_list), '', '', '');

    } else {

        echo $form->showInputTextarea('raw_domain_list', _('Domains to add (one per line)'), '', $unsanitize->text($raw_domain_list), '1', '', '');
    }

    // With an optional list, the help says the lookups are only for the domains pasted here
    // TRANSLATORS: %s is the app's name, DomainMOD.
    $ssl_switch_help = sprintf(_("Each domain's site is checked once the domain has been imported. When %s has just one record of that domain, a new certificate is linked to it and gets the domain's owner, category, and IP address. Otherwise, such as when the domain isn't imported, the site is still checked, and a new certificate is added without a domain, using your SSL defaults."), SOFTWARE_TITLE);
    if ($lists_domains == '1') $ssl_switch_help .= ' ' . _("Only the domains you paste are looked up, not the ones the registrar's API supplies.");
    if ($ssl_find_on) $ssl_switch_help .= ' ' . _("Find Missing SSL Certificates is on, so it also looks for the certificates of the domains you import over its next runs.");
    if ($ssl_queue_available) echo $form->showSwitch(_("Also import each domain's SSL certificate"), $ssl_switch_help, 'new_import_ssl', $new_import_ssl, '<div class="mb-3">', '</div>');

} ?>
<?php // Go Back and the main button in one row, Back on the start side (css/base.css) ?>
<div class="domainmod-back-next"><?php echo $layout->linkButton('../step-one/', _('Go Back'), 'secondary', 'bi-arrow-left');
if ($new_raid !== 0 && !$freenom_shut_down) {

    echo $form->showSubmitButton(_('Add Domains'), '', '');

} ?></div><?php
echo $form->showFormBottom('');
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
