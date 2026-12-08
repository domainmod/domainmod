<?php
/**
 * /domains/edit.php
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
require_once __DIR__ . '/../_includes/start-session.inc.php';
require_once __DIR__ . '/../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$log = new DomainMOD\Log('/domains/edit.php');
$maint = new DomainMOD\Maintenance();
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

$timestamp = $time->stamp();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/domains-edit.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$did = (int) ($_REQUEST['did'] ?? 0);

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

if ($del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the edit page, so the POST never draws it
    $edit_page = WEB_ROOT . '/domains/edit.php?did=' . $did;
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    try {

        // A domain investing table that needs repair stops the delete before anything is written (see
        // DomainMOD\DomainInvesting::deleteRefusal())
        $delete_refusal = DomainMOD\DomainInvesting::deleteRefusal($pdo);
        if ($delete_refusal !== '') throw new DomainMOD\DomainDeleteRefused($delete_refusal);

        $pdo->beginTransaction();

        // The delete is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_USER, $_SESSION['s_user_id']);

        // The domain may have been deleted while the form was open, and then nothing is saved. A domain that's found is
        // locked, before its certificates, as every writer does. Its stored name is read here for the message, since
        // the page reads it only for a save.
        $stmt = $pdo->prepare("
            SELECT domain
            FROM domains
            WHERE id = :record_id
            FOR UPDATE");
        $stmt->bindValue('record_id', $did, PDO::PARAM_INT);
        $stmt->execute();
        $stored_name = $stmt->fetchColumn();
        $stmt->closeCursor();

        if ($stored_name === false) {

            if ($pdo->InTransaction()) $pdo->rollback();
            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That domain no longer exists.') . '<BR>';
            header("Location: ../domains/index.php");
            exit;

        }

        // The domain's delete row, with a snapshot read under its lock, then its SSL certificates, which are kept
        // without a domain: locked after the domain, a page at a time, each recorded going from the domain to none
        // (while the domain's name can still be read)
        $history_op->deleting('domain', array($did));
        // Its subdomains go first, each recorded, locked after the domain and before any certificate (the order every
        // writer keeps), and their certificates are kept with no subdomain (see DomainMOD\Subdomains::deleteForDomains())
        $deleted_subdomains = (new DomainMOD\Subdomains($pdo))->deleteForDomains(array($did), $history_op);
        $domain = new DomainMOD\Domain();
        $unlinked_ssl_certs = $domain->unlinkSslCertificatesRecorded(array($did), $history_op);

        $stmt = $pdo->prepare("
            DELETE FROM domains
            WHERE id = :did");
        $stmt->bindValue('did', $did, PDO::PARAM_INT);
        $stmt->execute();

        // Its hosting links (the delete row's snapshot lists them)
        if (DomainMOD\DomainHostingLinks::isAvailable($pdo)) (new DomainMOD\DomainHostingLinks($pdo))->deleteForDomains(array($did));

        $stmt = $pdo->prepare("
            DELETE FROM domain_field_data
            WHERE domain_id = :did");
        $stmt->bindValue('did', $did, PDO::PARAM_INT);
        $stmt->execute();

        // Its listings and offers (see DomainMOD\DomainInvesting::deleteForDomains())
        DomainMOD\DomainInvesting::deleteForDomains($pdo, array($did));

        // The Refresh Domains task's schedule for it, and its stored live DNS check (its history stays)
        (new DomainMOD\DomainRefresh())->deleteStatus(array($did));
        DomainMOD\SslFind::deleteStatus($pdo, array($did));
        DomainMOD\LiveDns::deleteRows($pdo, array($did));
        DomainMOD\RedirectCheck::deleteRows($pdo, array($did));

        $maint->updateSegments();

        $system->checkExistingAssets();

        $history_op->finish();

        if ($pdo->InTransaction()) $pdo->commit();

        $_SESSION['s_message_success'] = $_SESSION['s_message_success'] ?? '';
        $_SESSION['s_message_success'] .= sprintf(_('Domain %s deleted.'), $sanitize->text($stored_name)) . '<BR>';

        if ($deleted_subdomains > 0) {
            // TRANSLATORS: %s is the number of subdomains deleted with the domain.
            $_SESSION['s_message_success'] .= sprintf(ngettext('%s subdomain was deleted with it.', '%s subdomains were deleted with it.', $deleted_subdomains), number_format($deleted_subdomains)) . '<BR>';
        }

        if ($unlinked_ssl_certs > 0) {
            // TRANSLATORS: %s is the number of SSL certificates that were linked to the deleted domain or domains.
            $_SESSION['s_message_success'] .= sprintf(ngettext('%s SSL certificate was kept without a domain.', '%s SSL certificates were kept without a domain.', $unlinked_ssl_certs), number_format($unlinked_ssl_certs)) . '<BR>';
        }

        header("Location: ../domains/index.php");
        exit;

    } catch (DomainMOD\DomainDeleteRefused $e) {

        // A domain investing table that needs repair (see DomainMOD\DomainInvesting::deleteRefusal()), found before the
        // transaction or, if it came to need repair since, by the delete itself: nothing is deleted
        if ($pdo->InTransaction()) $pdo->rollback();
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . $e->getMessage() . '<BR>';

    } catch (Exception $e) {

        if ($pdo->InTransaction()) $pdo->rollback();

        $log_message = 'Unable to delete domain';
        $log_extra = array('Error' => $e);
        $log->critical($log_message, $log_extra);

        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

        throw $e;

    }

    header('Location: ' . $edit_page);
    exit;

}

/*
 * Check Now, in the Redirect section's own form (see DomainMOD\RedirectCheck::checkNow()), handled after the page's
 * bootstrap and security checks and before every Save check, so it's never taken for an incomplete Save. It always
 * answers in place (htmx, see js/redirect-section.js) with the result part, and the Health and Change History
 * sections as out-of-band swaps, all three read from what's saved inside one snapshot. A post drawn under another
 * restore generation is refused before anything else.
 */
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['redirect_check_now'] ?? '') === '1' && $did !== 0) {

    $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');

    $generation_message = DomainMOD\RedirectCheck::generationMessage($_POST['generation'] ?? null);
    if ($generation_message !== null) {
        $redirect_message = array('danger', $generation_message);
    } else {
        // The session is let go of during the lookup, and taken back before the answer (see DomainMOD\SessionLock)
        try {
            $redirect_message = (new DomainMOD\RedirectCheck($pdo))->checkNow($did,
                (int) ($_POST['redirect_revision'] ?? -1), (int) $_SESSION['s_user_id'],
                array(DomainMOD\SessionLock::class, 'release'));
        } finally {
            DomainMOD\SessionLock::reacquire();
        }
    }

    $redirect_answer = DomainMOD\ListQuery::readInSnapshot($pdo, function () use ($pdo, $did, $redirect_message, $system) {
        return DomainMOD\RedirectCheck::resultPart($pdo, $did, $redirect_message)
            . DomainMOD\DomainHealth::editCard($pdo, $did, true)
            . DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'domain', $did, (int) ($system->authFlags()['admin'] ?? 0) === 1, true,
                DomainMOD\DomainRefresh::statusLine($pdo, $did));
    });
    header('X-DomainMOD-Result: 1');
    echo $redirect_answer;
    exit;

}

$new_domain = isset($_POST['new_domain']) ? $sanitize->text($_POST['new_domain']) : '';
$new_tld = is_string($_POST['new_tld'] ?? null) ? $_POST['new_tld'] : '';

// the domain can't be changed here, so use the stored name and work out its TLD, rather than trusting the posted
// hidden fields (a form opened before an upgrade can hold an old TLD)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $did !== 0) {

    $stmt = $pdo->prepare("
        SELECT domain
        FROM domains
        WHERE id = :did");
    $stmt->bindValue('did', $did, PDO::PARAM_INT);
    $stmt->execute();
    $stored_domain = $stmt->fetchColumn();
    $stmt->closeCursor();

    if ($stored_domain !== false) {

        $new_domain = $sanitize->text($stored_domain);
        $new_tld = DomainMOD\Domain::tldOf($stored_domain);

    }

}
$new_expiry_date = is_string($_POST['datepick'] ?? null) ? $_POST['datepick'] : '';
$new_function = isset($_POST['new_function']) ? $sanitize->text($_POST['new_function']) : '';
$new_cat_id = (int) ($_POST['new_cat_id'] ?? 0);
$new_dns_id = (int) ($_POST['new_dns_id'] ?? 0);
$new_ip_id = (int) ($_POST['new_ip_id'] ?? 0);
// The domain's hosting services, once the 5.0.0 update has added hosting links (see DomainMOD\DomainHostingLinks).
// Only a post with the form's last field, the marker, changes them (a form opened before the update, or one PHP cut
// short, leaves them as they are): a sorted list of ids, or null when it isn't a list of whole numbers (refused below).
// The form also carries the services it was drawn with, so a Save never undoes a change made since it was opened.
$links_available = DomainMOD\DomainHostingLinks::isAvailable($pdo);
$services_shown = $links_available && isset($_POST[DomainMOD\DomainHostingLinks::MARKER]);
$new_service_ids = $services_shown ? DomainMOD\DomainHostingLinks::postedIds($_POST[DomainMOD\DomainHostingLinks::FIELD] ?? null) : array();
$services_original = $services_shown ? DomainMOD\DomainHostingLinks::postedIds(is_string($_POST['new_services_original'] ?? null)
    ? explode(',', $_POST['new_services_original']) : null) : array();
$services_valid = !$services_shown || ($new_service_ids !== null && $services_original !== null
    && !DomainMOD\DomainHostingLinks::overLimit($new_service_ids, $services_original));
// A Save without the marker (a form opened before the update, or one PHP cut short) never changes the links. When it
// came from a form opened before the update (it sends the old new_service_id) and that service isn't the domain's one
// link now, nothing is saved and the form shows again with that service chosen, as Add Domain does, so the change isn't
// lost without a word. A form drawn with no hosting menu at all (before the update, by this code) ends with its own
// last field instead, new_services_absent, and saves the rest. A post with none of these was cut short: nothing is
// saved, and the page opens again with the saved values (so fields the post lost aren't shown blank) and a message to
// check every field. Otherwise the form shows the domain's current links. The Refresh button's post has no form fields
// and is handled below.
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $links_available && !$services_shown && $did !== 0
    && ($_POST['refresh_domain'] ?? '') !== '1') {
    $services_original = (new DomainMOD\DomainHostingLinks($pdo))->idsForDomain($did);
    $new_service_ids = $services_original;
    if (isset($_POST['new_services_absent'])) {
        // A complete form with no hosting menu: the links are left as they are
    } elseif (!isset($_POST['new_service_id'])) {
        $_SESSION['s_message_danger'] .= DomainMOD\DomainHostingLinks::incompleteMessage() . '<BR>';
        header('Location: edit.php?did=' . $did);
        exit;
    } else {
        $old_service_id = DomainMOD\Hosting::postedInt($_POST['new_service_id'], 0);
        $old_choice = $old_service_id > 0 ? array($old_service_id) : array();
        if (!DomainMOD\DomainHostingLinks::sameIds($old_choice, $services_original)) {
            $new_service_ids = $old_choice;
            $services_valid = false;
            $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\DomainHostingLinks::checkServicesMessage());
        }
    }
}
// Before the update, a form from before this code that changed the service is refused, not saved without the change,
// and the redrawn form carries its choice ($legacy_service_pending)
// (one that kept the domain's service needs nothing, since its link is still in domains.service_id, which 4.27.0's
// hosting tables come with)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $did !== 0 && ($_POST['refresh_domain'] ?? '') !== '1'
    && !$links_available && isset($_POST['new_service_id']) && DomainMOD\Hosting::isAvailable($pdo)) {
    $stmt = $pdo->prepare("SELECT service_id FROM domains WHERE id = :did");
    $stmt->bindValue('did', $did, PDO::PARAM_INT);
    $stmt->execute();
    $stored_service_id = (int) $stmt->fetchColumn();
    $stmt->closeCursor();
    if (DomainMOD\Hosting::postedInt($_POST['new_service_id'], 0) !== $stored_service_id) {
        $services_valid = false;
        $legacy_service_pending = DomainMOD\Hosting::postedInt($_POST['new_service_id'], 0);
        $_SESSION['s_message_danger'] .= DomainMOD\DomainHostingLinks::legacyChoiceMessage() . '<BR>';
    }
}
$new_account_id = (int) ($_POST['new_account_id'] ?? 0);
$new_autorenew = (int) ($_POST['new_autorenew'] ?? 0);
$new_privacy = (int) ($_POST['new_privacy'] ?? 0);
$new_active = (int) ($_POST['new_active'] ?? 0);
$sale_recorded = false; // whether the Sale block records a price or fee (set where it's checked, below)
$status_row_drawn = null; // the GET's own read of the status fields, when the form is drawn from the database
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';
/*
 * The domain's redirect (DomainMOD\RedirectCheck), once the 5.01.0 database update has added its columns. Only a post
 * with the Redirect section's marker changes it (a form drawn without the section keeps the saved settings). The form
 * also carries the stored settings it was drawn with, so a Save never overwrites a redirect someone set since.
 */
$redirect_available = DomainMOD\DomainHealth::isAvailable($pdo);
$redirect_shown = $redirect_available && isset($_POST[DomainMOD\RedirectCheck::MARKER]);
$new_redirect_on = (int) ($_POST['new_redirect_on'] ?? 0) === 1 ? 1 : 0;
$new_redirect_url = is_string($_POST['new_redirect_url'] ?? null) ? $_POST['new_redirect_url'] : '';
$new_redirect_type = DomainMOD\RedirectCheck::postedType($_POST['new_redirect_type'] ?? null);
$redirect_drawn_url = is_string($_POST['new_redirect_drawn_url'] ?? null) ? $_POST['new_redirect_drawn_url'] : '';
$redirect_drawn_type = DomainMOD\RedirectCheck::postedType($_POST['new_redirect_drawn_type'] ?? null);
$redirect_valid = true;
$redirect_save = array('', DomainMOD\RedirectCheck::TYPE_ANY);
if ($redirect_shown && ($stored_domain ?? false) !== false) {
    list($redirect_error, $redirect_save_url, $redirect_save_type) = DomainMOD\RedirectCheck::postedSettings($_POST, $stored_domain);
    $redirect_save = array($redirect_save_url, $redirect_save_url === '' ? DomainMOD\RedirectCheck::TYPE_ANY : $redirect_save_type);
    if ($redirect_error !== '') {
        $redirect_valid = false;
        $form->addFieldError('new_redirect_url', DomainMOD\RedirectCheck::targetErrorMessage($redirect_error));
    }
}

/*
 * The For Sale section (DomainMOD\DomainInvesting), once the 5.01.0 database update has added its columns. Only a post
 * with the section's marker changes the for-sale details. The form carries the listings it was drawn with (as their
 * fingerprint) and the restore generation, so a Save never overwrites listings changed since, and a form drawn before a
 * restore saves nothing.
 */
$investing_available = DomainMOD\DomainInvesting::isAvailable($pdo);
$for_sale_shown = $investing_available && isset($_POST[DomainMOD\DomainInvesting::MARKER]);
$for_sale_state = $for_sale_shown ? DomainMOD\DomainInvesting::postedState($_POST) : null;
$listings_drawn = is_string($_POST['new_listings_drawn'] ?? null) ? $_POST['new_listings_drawn'] : '';
$for_sale_valid = true;
$for_sale_save = null;
$marketplaces = $investing_available ? DomainMOD\DomainInvesting::marketplaces($pdo) : array();
$sale_currencies = $investing_available ? DomainMOD\DomainInvesting::currencies($pdo) : array();

/*
 * Profit and Loss (DomainMOD\DomainLedger): the two status columns (status_date and status_revision, written by every
 * status change while they're there, DomainLedger::statusColumnsAvailable()), the Status Date field, and the Sale block.
 * The form carries the domain's status revision and the Status Date it was drawn with, so a Save that changes the status
 * or the Status Date is refused as a whole when either changed since. Only a post with the Sale block's marker, choosing
 * Sold, can book a sale.
 */
$status_columns = DomainMOD\DomainLedger::statusColumnsAvailable($pdo);
$ledger_available = DomainMOD\DomainLedger::isAvailable($pdo);
$posted_string = function ($name) {
    return is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';
};
$status_shown = $status_columns && isset($_POST['new_status_revision']);
$status_revision_drawn = $posted_string('new_status_revision');
$status_date_drawn = $posted_string('new_status_date_drawn');
$status_date_field_shown = $status_shown && isset($_POST['new_status_date']);
$status_date_posted = $posted_string('new_status_date');
// The value the field started with (new_status_date_initial): the stored date for a Sold or Expired domain, and blank for
// any other, whose stored date is the day it became that status, so choosing Sold or Expired never offers that date as
// the closing one, and any date typed there counts (left blank, the closing date is the Sale Date or today)
$status_date_initial = isset($_POST['new_status_date_initial']) ? $posted_string('new_status_date_initial') : $status_date_drawn;
// The Status Date counts only while the chosen status is Sold or Expired (js/ledger-sale.js hides it otherwise), and only
// when it's no longer the value it started with
$status_date_changed = $status_date_field_shown && DomainMOD\DomainInvesting::isClosedStatus($new_active)
    && $status_date_posted !== $status_date_initial;
$status_valid = true;
// A Status Date typed on a form drawn while the status columns were there, which have gone since (they need repair), is
// refused, and kept on the form drawn again, rather than saving the status without it
$status_date_lost = !$status_columns && isset($_POST['new_status_revision'], $_POST['new_status_date'])
    && DomainMOD\DomainInvesting::isClosedStatus($new_active) && $status_date_posted !== $status_date_initial;
$sale_shown = $ledger_available && isset($_POST[DomainMOD\DomainLedger::SALE_MARKER]) && $new_active === DomainMOD\DomainLedger::STATUS_SOLD;
$sale_state = $sale_shown ? DomainMOD\DomainLedger::saleState($_POST) : null;
$sale_values = null;
$sale_bookings = array(null, null);
$sale_valid = true;
$sale_booked_currency = $ledger_available ? DomainMOD\DomainLedger::defaultCurrency($pdo, $_SESSION['s_user_id'] ?? 0) : array(0, '');
$renewal_offer = null;
$renewal_note = '';

/*
 * Renew or Drop's Renewal Decision field (DomainMOD\RenewalDecision), once its columns are there. The form carries the
 * menu's value, the expiry date, and the restore generation it was drawn with, so a Save that leaves the menu as drawn
 * never writes the decision (a Renew from last year doesn't quietly become this year's), and one that changes it is
 * checked against the domain as it is now. A disabled menu (an expiry date that isn't set) posts nothing, so it changes
 * nothing.
 */
$decision_available = DomainMOD\RenewalDecision::isAvailable($pdo);
$decision_form = isset($_POST['new_renewal_decision_drawn']);
$decision_drawn = $posted_string('new_renewal_decision_drawn');
$decision_expiry_drawn = $posted_string('new_renewal_decision_expiry_drawn');
$decision_generation = $posted_string('new_renewal_decision_generation');
$decision_posted = isset($_POST['new_renewal_decision']) ? (is_string($_POST['new_renewal_decision']) ? $_POST['new_renewal_decision'] : '') : null;
$decision_change = $decision_form && $decision_posted !== null && $decision_posted !== $decision_drawn;
$decision_valid = true;
$decision_row_drawn = null; // the GET's own read of the decision columns, when the form is drawn from the database
$decision_restamp = false; // whether a Save was refused because the expiry date moved, so the field is drawn afresh

// Custom Fields. Their values are kept in their own array, keyed by field name, so a field named like one of the
// settings above (such as notes) can't overwrite it (see DomainMOD\CustomField::inputName()).
$custom_field = new DomainMOD\CustomField();
$custom_field_types = $custom_field->getFieldTypes('domain_fields');
$new_custom_fields = DomainMOD\CustomField::postedValues(array_keys($custom_field_types), $_POST);

// The Refresh Domain form posts here too, and is handled on its own, before the save handler.
if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['refresh_domain'] ?? '') === '1') {

    $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');

    $refresh = new DomainMOD\DomainRefresh();

    // Both Refresh paths' renewal offer (Profit and Loss, see DomainMOD\DomainLedger::makeRenewalOffer()), kept in the session
    // under a one-use token now the session is held again, or the note saying why there's none
    $refresh_offer_html = function (array $parts) {
        if (!empty($parts['renewal_offer'])) {
            $offer = $parts['renewal_offer'];
            return '<div class="mt-2">' . DomainMOD\DomainLedger::offerHtml(DomainMOD\DomainLedger::keepRenewalOffer($_SESSION,
                $_SESSION['s_user_id'], $offer), $offer) . '</div>';
        }
        if (($parts['renewal_note'] ?? '') !== '') {
            return '<div class="mt-2">' . htmlspecialchars($parts['renewal_note'], ENT_QUOTES, 'UTF-8') . '</div>';
        }
        return '';
    };

    // The Refresh button at the top of the page runs in place (htmx, see js/domain-refresh.js): it answers with the
    // result message and, after a refresh that worked, the saved values of the fields Refresh owns, so the page can
    // update them in the form. Without JavaScript it's a normal post, handled below.
    if ($system->isHtmxRequest()) {

        // With Renew or Drop's columns, the decision is read in the same row as the expiry date, so the field is never
        // drawn for a date the form doesn't show (DomainMOD\RenewalDecision)
        $refresh_decision = DomainMOD\RenewalDecision::isAvailable($pdo);
        $refresh_values = function ($pdo, $did) use ($refresh_decision) {
            $stmt = $pdo->prepare("
                SELECT d.expiry_date, d.dns_id, dns.name AS dns_name, d.privacy, d.autorenew, d.notes" . ($refresh_decision
                    ? ", d.active, d.renewal_decision, d.renewal_decision_expiry" . (DomainMOD\DomainInvesting::isAvailable($pdo) ? ", d.for_sale" : "") : "") . "
                FROM domains AS d
                LEFT JOIN dns ON d.dns_id = dns.id
                WHERE d.id = :did");
            $stmt->bindValue('did', $did, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch();
            $stmt->closeCursor();
            return $row;
        };

        // A new refresh of this domain clears any result stored by an earlier one without JavaScript (below)
        if ((int) ($_SESSION['s_refresh_result']['did'] ?? 0) === (int) $did) unset($_SESSION['s_refresh_result']);

        $before = $refresh_values($pdo, $did);
        // The session is let go of during the lookup, once the refresh is allowed, so the user's other pages aren't
        // held up behind it, and taken back before the result is sent, even when the refresh throws (see
        // DomainMOD\SessionLock)
        try {
            list($refreshed, $refresh_lines, $refresh_parts) = $refresh->refresh($did, (int) $_SESSION['s_user_id'],
                array(DomainMOD\SessionLock::class, 'release'));
        } finally {
            DomainMOD\SessionLock::reacquire();
        }

        header('X-DomainMOD-Result: 1');
        echo '<div data-domainmod-focus>';
        // The compact result: a summary, any reasons, the changes, and the notes behind "Why?"
        echo $system->showMessageResult($refreshed ? 'success' : 'danger', $refresh_parts);
        // A renewal offer, when the refresh moved the expiry date forward by whole years (see DomainMOD\DomainLedger)
        echo $refresh_offer_html($refresh_parts);

        if ($refreshed) {

            $after = $refresh_values($pdo, $did);

            if ($after) {

                $values = array(
                    'expiry_date' => (string) $after->expiry_date,
                    'dns_id' => (int) $after->dns_id,
                    'dns_name' => html_entity_decode((string) $after->dns_name, ENT_QUOTES, 'UTF-8'),
                    'privacy' => (int) $after->privacy,
                    'autorenew' => (int) $after->autorenew,
                    // Notes are stored escaped, so they're unescaped the same way the notes field shows them
                    'notes' => $unsanitize->text($after->notes));

                $changed = array();
                foreach (array('expiry_date', 'dns_id', 'privacy', 'autorenew', 'notes') as $field) {
                    if (!$before || (string) $before->$field !== (string) $after->$field) $changed[] = $field;
                }
                $values['changed'] = $changed;
                // The Renewal Decision field as it would be drawn now (DomainMOD\RenewalDecision), always, since the
                // expiry date it belongs to may have moved while the page was open, whatever this lookup changed
                if ($refresh_decision) {
                    $values['decision'] = DomainMOD\RenewalDecision::refreshData(DomainMOD\RenewalDecision::fieldState((array) $after, $time->userToday()));
                }

                $json = json_encode($values, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
                echo '<div id="domainmod-refresh-data" hidden data-values="' . htmlspecialchars($json, ENT_QUOTES, 'UTF-8') . '"></div>';

            }

        }

        echo '</div>';

        // The Registry Status card, redrawn from the saved row, replaces the page's (an out-of-band swap)
        if (DomainMOD\DomainStatus::isAvailable($pdo)) {
            $status_row = DomainMOD\DomainStatus::savedRow($pdo, $did);
            if ($status_row) echo DomainMOD\DomainStatus::editCard($status_row, true, true);
        }

        // The Change History section, redrawn with the refresh's changes, replaces the page's (an out-of-band swap)
        echo DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'domain', $did, (int) ($system->authFlags()['admin'] ?? 0) === 1, true, DomainMOD\DomainRefresh::statusLine($pdo, $did));
        // and so does the Live DNS section, with whatever is stored now, whether or not the DNS step ran
        echo DomainMOD\LiveDns::editCard($pdo, $did, true, true);
        // and the Health section, since a refresh changes what it's worked out from
        echo DomainMOD\DomainHealth::editCard($pdo, $did, true);
        exit;

    }

    // As above, the session is let go of during the lookup, and taken back before the result is saved in it
    try {
        list($refreshed, $refresh_lines, $refresh_parts) = $refresh->refresh($did, (int) $_SESSION['s_user_id'],
            array(DomainMOD\SessionLock::class, 'release'));
    } finally {
        DomainMOD\SessionLock::reacquire();
    }

    // The result is shown under the Refresh button after the redirect, on this domain's page only (see below)
    $_SESSION['s_refresh_result'] = array('did' => (int) $did, 'type' => $refreshed ? 'success' : 'danger', 'parts' => $refresh_parts,
        'offer_html' => $refresh_offer_html($refresh_parts));

    header('Location: edit.php?did=' . $did);
    exit;

}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');

    $date = new DomainMOD\Date();

    // A custom Date or Time Stamp that isn't a real date or time is marked under its field, and nothing is saved
    $custom_fields_valid = DomainMOD\CustomField::markInvalidValues($form, $custom_field_types, $new_custom_fields);

    // A Renewal Decision outside the menu's values (or the Date Moved Since Drop choice, on a form not drawn with it) is
    // refused. A changed one on a form drawn before a restore, or after a restore of an older backup removed the
    // decision columns, refuses the whole Save rather than saving the rest without it.
    if ($decision_posted !== null && (!in_array($decision_posted, DomainMOD\RenewalDecision::FIELD_VALUES, true)
            || ($decision_posted === DomainMOD\RenewalDecision::MOVED_VALUE && $decision_drawn !== DomainMOD\RenewalDecision::MOVED_VALUE))) {
        $form->addFieldError('new_renewal_decision', _('Choose the Renewal Decision'));
        $decision_valid = false;
    } elseif ($decision_change && (!$decision_available || !DomainMOD\DomainInvesting::generationHolds($decision_generation))) {
        $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
        header('Location: edit.php?did=' . $did);
        exit;
    }

    if ($for_sale_shown) {

        // A form drawn before a restore saves nothing, since its ids may now name other marketplaces
        if (!DomainMOD\DomainInvesting::generationHolds($_POST['new_for_sale_generation'] ?? '')) {
            $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
            header('Location: edit.php?did=' . $did);
            exit;
        }

        $for_sale_save = DomainMOD\DomainInvesting::checkedState($form, $for_sale_state, $marketplaces,
            array_column($sale_currencies, 'id'));
        $for_sale_valid = $for_sale_save !== null;

    }

    // A corrected Status Date: a real date from 1985-01-01 to the user's today, or blank for Unknown
    if ($status_date_changed && $status_date_posted !== '' && !DomainMOD\DomainLedger::dateInRange($status_date_posted, $time->userToday())) {
        /* TRANSLATORS: %1$s is the earliest date that can be saved, 1985-01-01, and %2$s is today's date. */
        $form->addFieldError('new_status_date', sprintf(_('Enter a date from %1$s to %2$s, as YYYY-MM-DD.'),
            DomainMOD\DomainLedger::EARLIEST_DATE, $time->userToday()));
        $status_valid = false;
    }

    if ($status_date_lost) {
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . DomainMOD\DomainLedger::unavailableMessage($pdo) . '<BR>';
        $status_valid = false;
    }

    // A Sale with a price or fee, on a form drawn while Profit and Loss was there, which has gone since (its table needs
    // repair), refuses the save rather than marking the domain Sold without it
    if (!$ledger_available && isset($_POST[DomainMOD\DomainLedger::SALE_MARKER]) && $new_active === DomainMOD\DomainLedger::STATUS_SOLD) {
        $sale_lost = DomainMOD\DomainLedger::saleState($_POST);
        if ($sale_lost['price'] !== '' || $sale_lost['fee'] !== '') {
            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . DomainMOD\DomainLedger::unavailableMessage($pdo) . '<BR>';
            $sale_valid = false;
        }
    }

    // The Sale block (section 6.4 of the plan), checked and booked (its rates fetched) before anything is locked. A form
    // drawn before a restore saves nothing.
    if ($sale_shown) {
        if (!DomainMOD\DomainInvesting::generationHolds($sale_state['generation'])) {
            $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
            header('Location: edit.php?did=' . $did);
            exit;
        }
        // A domain whose status changed since the form was drawn (such as one another user marked Sold) is refused now,
        // before any other check, so a form shown again for another field's error never drops the Sale block and lets
        // the next Save go ahead without it (the Save checks the same under the domain's lock)
        $stmt = $pdo->prepare("
            SELECT status_revision
            FROM domains
            WHERE id = :did");
        $stmt->bindValue('did', $did, PDO::PARAM_INT);
        $stmt->execute();
        $sale_revision_now = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($sale_revision_now === false || (string) $sale_revision_now !== $sale_state['status_revision']) {
            $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainLedger::statusChangedMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
            header('Location: edit.php?did=' . $did);
            exit;
        }
        $sale_codes = array();
        foreach ($sale_currencies as $sale_currency_row) $sale_codes[(int) $sale_currency_row->id] = (string) $sale_currency_row->currency;
        $sale_values = DomainMOD\DomainLedger::saleChecked($form, $sale_state, $time->userToday(), array_keys($sale_codes), array_keys($marketplaces));
        $sale_valid = $sale_values !== null;
        // The Sale Date matters only when a price or fee is recorded (a blank price changes only the status)
        $sale_recorded = $sale_valid && ($sale_values['price'] !== '' || $sale_values['fee'] !== '');
        if ($sale_recorded && $status_date_changed && $status_date_posted !== '' && strcmp($sale_values['date'], $status_date_posted) > 0) {
            $form->addFieldError('new_sale_date', _("The Sale Date can't be after the Status Date."));
            $sale_valid = false;
        }
        if ($sale_recorded) {
            $sale_latest = DomainMOD\DomainLedger::latestPurchase(DomainMOD\DomainLedger::rowsForDomain($pdo, $did));
            if ($sale_latest !== null && strcmp($sale_values['date'], (string) $sale_latest['date']) < 0) {
                /* TRANSLATORS: %s is the date of the domain's latest purchase, such as 2026-06-01. */
                $form->addFieldError('new_sale_date', sprintf(_("The Sale Date can't be before the domain's latest purchase, on %s."), $sale_latest['date']));
                $sale_valid = false;
            }
        }
        // Booked amounts typed while another default currency was shown are cleared, even when another field is wrong,
        // since the form comes back labelled with the current one
        if (($sale_state['booked'] !== '' || $sale_state['fee_booked'] !== '')
            && (string) $sale_booked_currency[0] !== $sale_state['booked_currency_id']) {
            // (the fields were hidden, and ignored, while the sale's currency was the one shown)
            if ($sale_state['price_currency_id'] !== $sale_state['booked_currency_id']) {
                $form->addFieldError('new_sale_booked', DomainMOD\DomainLedger::bookedRelabelledMessage());
                $sale_valid = false;
            }
            $sale_state['booked'] = $sale_state['fee_booked'] = '';
        }
        if ($sale_valid) {
            $sale_bookings = DomainMOD\DomainLedger::saleBookings($pdo, $sale_values, $sale_booked_currency[0], $sale_codes);
            if ($sale_bookings[0] === false) {
                $form->addFieldError('new_sale_booked', DomainMOD\DomainLedger::noRateMessage($sale_booked_currency[1]));
                $sale_valid = false;
            }
            if ($sale_bookings[1] === false) {
                $form->addFieldError('new_sale_fee_booked', DomainMOD\DomainLedger::noRateMessage($sale_booked_currency[1]));
                $sale_valid = false;
            }
        }
    }

    if ($date->checkDateFormat($new_expiry_date) && $new_cat_id !== 0 && $new_dns_id !== 0 && $new_ip_id !== 0 &&
        $services_valid && $new_account_id !== 0 && $custom_fields_valid && $redirect_valid && $for_sale_valid &&
        $status_valid && $sale_valid && $decision_valid
    ) {

        /*
         * A Save that changes the domain's hosting services (its chosen set differs from the one the form was drawn with)
         * holds the hosting lock, taken before the transaction, so it and a service delete never meet on the same
         * domain from opposite ends. Any other Save takes no lock, so ordinary edits never wait on hosting maintenance
         * (see DomainMOD\Hosting).
         */
        $services_change = $services_shown && !DomainMOD\DomainHostingLinks::sameIds($new_service_ids, $services_original);

        /*
         * The Save is tried once more when its first try meets a deadlock or a lock wait timeout, either of which rolls it
         * back cleanly. Two Saves of different domains that each add a first listing lock the same gap in domain_listings
         * (see DomainMOD\DomainInvesting::listings()), and one of them is chosen as the deadlock's victim. The retry is
         * the same as DomainMOD\DomainList::writeSegmentFlags()'s.
         */
        for ($save_attempt = 1; ; $save_attempt++) {

            $hosting_locked = false;
            // Once the Save has committed, a later error (such as the live DNS recompare's) never runs it again
            $save_committed = false;

            try {

                if ($services_change) {
                    if (!DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {
                        throw new DomainMOD\HostingServiceRefused(DomainMOD\Hosting::busyMessage(), DomainMOD\HostingServiceRefused::BUSY);
                    }
                    $hosting_locked = true;
                }

                $pdo->beginTransaction();

                // The Save is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_USER, $_SESSION['s_user_id']);

                // The record may have been deleted while the form was open, and then nothing is saved. A locking read, so it
                // never opens the transaction's snapshot before the capture's locking read of the same row.
                $stmt = $pdo->prepare("
                    SELECT id
                    FROM domains
                    WHERE id = :record_id
                    FOR UPDATE");
                $stmt->bindValue('record_id', $did, PDO::PARAM_INT);
                $stmt->execute();
                $record_exists = $stmt->fetchColumn();
                $stmt->closeCursor();

                if (!$record_exists) {

                    if ($pdo->InTransaction()) $pdo->rollback();
                    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That domain no longer exists.') . '<BR>';
                    header("Location: ../domains/index.php");
                    exit;

                }

                // The domain as it was, locked, so only what this Save really changes is recorded
                $history_before = $history_op->capture('domain', array($did));

                /*
                 * The status, its date, and its revision, read under the domain's lock (with the expiry date and registrar,
                 * for a renewal offer). A Save that changes the status or the Status Date, or books a sale, goes ahead only
                 * when the revision and the stored Status Date are still the ones the form was drawn with (otherwise the
                 * whole Save is refused). The new status_date is the Status Date field when it was changed, the Sale Date
                 * when the Save marks the domain Sold with a sale, today when the status changed, and otherwise as stored.
                 */
                $ledger_before = null;
                $new_status_date = null;
                $new_status_revision = null;
                if ($status_columns) {
                    $ledger_before = DomainMOD\DomainLedger::lockDomain($pdo, $did);
                    $status_changed = (int) $ledger_before['active'] !== $new_active;
                    $stored_status_date = (string) $ledger_before['status_date'] === DomainMOD\DomainLedger::NOT_SET ? '' : (string) $ledger_before['status_date'];
                    $sale_books = $sale_shown && (int) $ledger_before['active'] !== DomainMOD\DomainLedger::STATUS_SOLD;
                    $stale = ($status_changed || $status_date_changed || $sale_books) && (!$status_shown
                        || (string) $ledger_before['status_revision'] !== $status_revision_drawn || $stored_status_date !== $status_date_drawn);
                    if ($sale_shown && ((int) $ledger_before['active'] === DomainMOD\DomainLedger::STATUS_SOLD
                        || (string) $ledger_before['status_revision'] !== $sale_state['status_revision']
                        || !DomainMOD\DomainInvesting::generationHolds($sale_state['generation']))) {
                        $stale = true;
                    }
                    $sale_rows = array();
                    if ($sale_books && !$stale) {
                        $sale_rows = DomainMOD\DomainLedger::rowsForDomain($pdo, $did, 'update');
                        $sale_latest = DomainMOD\DomainLedger::latestPurchase($sale_rows);
                        if ($sale_recorded && $sale_latest !== null && strcmp($sale_values['date'], (string) $sale_latest['date']) < 0) $stale = true;
                        if (ctype_digit($sale_state['offer_id']) && (int) $sale_state['offer_id'] !== 0
                            && DomainMOD\DomainLedger::saleOfferProblem($pdo, $did, (int) $sale_state['offer_id'], $sale_state['offer_revision'], true) !== '') {
                            $stale = true;
                        }
                    }
                    // The sale's marketplace, locked so it can't be deleted before the commit
                    if ($sale_books && !$stale && ($sale_values['price'] !== '' || $sale_values['fee'] !== '')
                        && (int) $sale_values['marketplace_id'] !== 0 && !isset(DomainMOD\DomainInvesting::lockMarketplaces($pdo,
                            array((int) $sale_values['marketplace_id']))[(int) $sale_values['marketplace_id']])) {
                        if ($pdo->InTransaction()) $pdo->rollback();
                        if ($hosting_locked) DomainMOD\Hosting::unlock($pdo);
                        $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainInvesting::marketplaceGoneMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
                        header('Location: edit.php?did=' . $did);
                        exit;
                    }
                    if ($stale) {
                        if ($pdo->InTransaction()) $pdo->rollback();
                        if ($hosting_locked) DomainMOD\Hosting::unlock($pdo);
                        $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainLedger::statusChangedMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
                        header('Location: edit.php?did=' . $did);
                        exit;
                    }
                    if ($status_date_changed) {
                        $new_status_date = $status_date_posted === '' ? DomainMOD\DomainLedger::NOT_SET : $status_date_posted;
                    } elseif ($sale_books && $sale_recorded) {
                        $new_status_date = $sale_values['date'];
                    } elseif ($status_changed) {
                        $new_status_date = $time->userToday();
                    } else {
                        $new_status_date = (string) $ledger_before['status_date'];
                    }
                    $new_status_revision = (int) $ledger_before['status_revision'] + ($status_changed || $status_date_changed ? 1 : 0);
                }

                /*
                 * The redirect, read under the domain's lock: a Save that leaves the fields as they were drawn keeps whatever
                 * is saved now, and one that changes them while the saved settings differ from the drawn ones is refused.
                 * The settings that would be saved are checked again against the stored name, so no combination of tabs
                 * can leave a domain redirecting to itself. Changing them, or moving the status into or out of Expired or
                 * Sold, raises redirect_revision below, so an earlier check's result is never shown for the new settings.
                 */
                /*
                 * The renewal decision, read under the domain's lock (DomainMOD\RenewalDecision). A Save from a tab drawn
                 * before the expiry date moved (by Refresh or another tab), which would put an old date back, is refused
                 * as a whole when the domain has a Renew or Drop decision or the Save changes the decision, so a decision
                 * never lands on the wrong renewal. A Save that changes the decision is checked with the stored values
                 * and the ones it leaves: the domain must be live now and after the Save, with an expiry date set. The
                 * decision is stored for the expiry date the Save leaves the domain with.
                 */
                $decision_write = false;
                if ($decision_available) {
                    $decision_stored = DomainMOD\RenewalDecision::storedRow($pdo, $did, true);
                    if ($decision_change && !DomainMOD\DomainInvesting::generationHolds($decision_generation)) {
                        $pdo->rollback();
                        throw new DomainMOD\RenewalDecisionRefused(DomainMOD\RestoreGeneration::changedMessage());
                    }
                    if ($decision_form && $decision_expiry_drawn !== '' && (string) $decision_stored['expiry_date'] !== $decision_expiry_drawn
                        && $new_expiry_date !== (string) $decision_stored['expiry_date']
                        && (DomainMOD\RenewalDecision::stored($decision_stored['renewal_decision']) !== DomainMOD\RenewalDecision::UNDECIDED
                            || $decision_change)) {
                        $pdo->rollback();
                        throw new DomainMOD\RenewalDecisionRefused(DomainMOD\RenewalDecision::saveExpiryChangedMessage($decision_stored['expiry_date']), 'datepick');
                    }
                    if ($decision_change) {
                        if (!DomainMOD\RenewalDecision::isLive($decision_stored['active']) || !DomainMOD\RenewalDecision::isLive($new_active)) {
                            $pdo->rollback();
                            throw new DomainMOD\RenewalDecisionRefused(DomainMOD\RenewalDecision::closedMessage(), 'new_renewal_decision');
                        }
                        if (!DomainMOD\RenewalDecision::isSetDate($new_expiry_date)) {
                            $pdo->rollback();
                            throw new DomainMOD\RenewalDecisionRefused(DomainMOD\RenewalDecision::chooseUnsetMessage(), 'new_renewal_decision');
                        }
                        $decision_write = true;
                    } elseif ($decision_posted === '0' && $new_expiry_date !== (string) $decision_stored['expiry_date']
                        && DomainMOD\RenewalDecision::isLive($new_active)
                        && DomainMOD\RenewalDecision::isSetDate($new_expiry_date)
                        && in_array(DomainMOD\RenewalDecision::current($decision_stored['renewal_decision'], $decision_stored['renewal_decision_expiry'],
                            $new_expiry_date, $new_active), array(DomainMOD\RenewalDecision::STATE_RENEW, DomainMOD\RenewalDecision::STATE_DROP), true)) {
                        // A menu left at Undecided never brings back an older Renew or Drop: a Save that moves the expiry
                        // date back to the one an old decision was made for stores Undecided for it, as the form showed (a
                        // Save that leaves the date as it is never touches a decision another tab made for it)
                        $decision_write = true;
                    }
                }

                $redirect_write = false;
                $redirect_bump = false;
                if ($redirect_available) {
                    $stmt = $pdo->prepare("
                        SELECT domain, active, redirect_url, redirect_type
                        FROM domains
                        WHERE id = :did");
                    $stmt->bindValue('did', $did, PDO::PARAM_INT);
                    $stmt->execute();
                    $redirect_saved = $stmt->fetch();
                    $stmt->closeCursor();
                    $redirect_final = array((string) $redirect_saved->redirect_url, (int) $redirect_saved->redirect_type);
                    if ($redirect_shown) {
                        $redirect_drawn = array($redirect_drawn_url, $redirect_drawn_url === '' ? DomainMOD\RedirectCheck::TYPE_ANY : $redirect_drawn_type);
                        if ($redirect_save !== $redirect_drawn) {
                            if ($redirect_final !== $redirect_drawn) {
                                $pdo->rollback();
                                throw new DomainMOD\RedirectSettingsChanged(_("Someone else changed this domain's redirect since you opened this page."));
                            }
                            $redirect_write = $redirect_save !== $redirect_final;
                            $redirect_final = $redirect_save;
                        }
                    }
                    if (DomainMOD\RedirectCheck::pointsAtItself($redirect_final[0], $redirect_saved->domain)) {
                        $pdo->rollback();
                        throw new DomainMOD\RedirectSettingsChanged(DomainMOD\RedirectCheck::targetErrorMessage('self'));
                    }
                    $redirect_bump = $redirect_write || DomainMOD\RedirectCheck::statusCrossesLive($redirect_saved->active, $new_active);
                }

                /*
                 * The hosting services, when this Save changes them: the domain's links, locked after the domain, must still
                 * be the ones the form was drawn with, or someone changed them since, and nothing is saved (the form shows
                 * again with the current links). Then every chosen service must still exist, and a cancelled one is kept
                 * only when the domain already has it. Nothing is saved, and the form shows again with the services marked,
                 * when one can't be used.
                 */
                $services_current = array();
                if ($services_change) {
                    $domain_links = new DomainMOD\DomainHostingLinks($pdo);
                    $services_current = $domain_links->lockedForDomains(array($did))[$did] ?? array();
                    if (!DomainMOD\DomainHostingLinks::sameIds($services_current, $services_original)) {
                        $pdo->rollback();
                        throw new DomainMOD\HostingLinksChanged(_("This domain's hosting services were changed since the page was opened. Check them, then save again."));
                    }
                    $service_errors = DomainMOD\Hosting::servicesErrors($pdo, $new_service_ids, $services_current);
                    if ($service_errors) {
                        $pdo->rollback();
                        throw new DomainMOD\HostingServiceRefused(reset($service_errors));
                    }
                }

                /*
                 * The for-sale details, read under the domain's lock. A Save that changes the listings (they differ from the
                 * ones the form was drawn with) is refused when the stored ones changed since, and one that leaves them as
                 * drawn keeps whatever is stored now. Every marketplace it lists is locked, so none can be deleted meanwhile.
                 */
                $investing_before = null;
                $listings_current = array();
                $listings_final = array();
                if ($investing_available) {
                    $stmt = $pdo->prepare("
                        SELECT for_sale
                        FROM domains
                        WHERE id = :did");
                    $stmt->bindValue('did', $did, PDO::PARAM_INT);
                    $stmt->execute();
                    $investing_before = (int) $stmt->fetchColumn();
                    $stmt->closeCursor();
                    $listings_current = DomainMOD\DomainInvesting::listings($pdo, array($did), 'update')[$did] ?? array();
                    $listings_final = $listings_current;
                    if ($for_sale_shown) {
                        $listings_posted = $for_sale_save[3];
                        if (!hash_equals($listings_drawn, DomainMOD\DomainInvesting::fingerprint($listings_posted))) {
                            if (!hash_equals($listings_drawn, DomainMOD\DomainInvesting::fingerprint($listings_current))) {
                                $pdo->rollback();
                                throw new DomainMOD\ListingsChanged(DomainMOD\DomainInvesting::listingsChangedMessage());
                            }
                            $listings_final = $listings_posted;
                        }
                        $locked_marketplaces = DomainMOD\DomainInvesting::lockMarketplaces($pdo, array_keys($listings_final));
                        if (count($locked_marketplaces) !== count($listings_final)) {
                            $pdo->rollback();
                            throw new DomainMOD\ListingsChanged(DomainMOD\DomainInvesting::marketplaceGoneMessage());
                        }
                    }
                }

                $stmt = $pdo->prepare("
                    SELECT registrar_id, owner_id
                    FROM registrar_accounts
                    WHERE id = :new_account_id");
                $stmt->bindValue('new_account_id', $new_account_id, PDO::PARAM_INT);
                $stmt->execute();
                $result = $stmt->fetch();
                $stmt->closeCursor();

                if (!$result) {

                    // the account was deleted while the form was open (or the form was changed), so nothing is saved
                    if ($pdo->InTransaction()) $pdo->rollback();
                    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('The registrar account you chose no longer exists. Please choose another one.') . '<BR>';
                    header("Location: edit.php?did=" . $did . "");
                    exit;

                }

                $new_registrar_id = $result->registrar_id;
                $new_owner_id = $result->owner_id;

                /*
                 * The domain's fee and cost by the shared rules (see DomainMOD\FeeAssign::itemFee()): it keeps its current fee
                 * when that's valid for the registrar and TLD it's saved with, and otherwise gets that group's fee (or none),
                 * with the cost worked out from the same fee row the domain is saved with
                 */
                $stmt = $pdo->prepare("
                    SELECT fee_id
                    FROM domains
                    WHERE id = :did");
                $stmt->bindValue('did', $did, PDO::PARAM_INT);
                $stmt->execute();
                $current_fee_id = (int) $stmt->fetchColumn();
                $stmt->closeCursor();

                list($temp_fee_id, $new_total_cost) = DomainMOD\FeeAssign::itemFee($pdo, 'domain',
                    array('registrar_id' => $new_registrar_id, 'tld' => $new_tld), $current_fee_id, $new_privacy);
                $temp_fee_fixed = $temp_fee_id !== 0 ? 1 : 0;

                $stmt = $pdo->prepare("
                    UPDATE domains
                    SET owner_id = :new_owner_id,
                        registrar_id = :new_registrar_id,
                        account_id = :new_account_id,
                        tld = :new_tld,
                        expiry_date = :new_expiry_date,
                        cat_id = :new_cat_id,
                        dns_id = :new_dns_id,
                        ip_id = :new_ip_id,
                        fee_id = :temp_fee_id,
                        total_cost = :new_total_cost,
                        `function` = :new_function,
                        notes = :new_notes,
                        autorenew = :new_autorenew,
                        privacy = :new_privacy,
                        " . ($status_columns ? "status_date = :new_status_date,
                        status_revision = :new_status_revision,
                        " : "") . "active = :new_active,
                        fee_fixed = :temp_fee_fixed,
                        update_time = :timestamp
                    WHERE id = :did");
                $stmt->bindValue('new_owner_id', $new_owner_id, PDO::PARAM_INT);
                $stmt->bindValue('new_registrar_id', $new_registrar_id, PDO::PARAM_INT);
                $stmt->bindValue('new_account_id', $new_account_id, PDO::PARAM_INT);
                $stmt->bindValue('new_tld', $new_tld, PDO::PARAM_STR);
                $stmt->bindValue('new_expiry_date', $new_expiry_date, PDO::PARAM_STR);
                $stmt->bindValue('new_cat_id', $new_cat_id, PDO::PARAM_INT);
                $stmt->bindValue('new_dns_id', $new_dns_id, PDO::PARAM_INT);
                $stmt->bindValue('new_ip_id', $new_ip_id, PDO::PARAM_INT);
                $stmt->bindValue('temp_fee_id', $temp_fee_id, PDO::PARAM_INT);
                $stmt->bindValue('new_total_cost', strval($new_total_cost), PDO::PARAM_STR);
                $stmt->bindValue('new_function', $new_function, PDO::PARAM_STR);
                $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                $stmt->bindValue('new_autorenew', $new_autorenew, PDO::PARAM_INT);
                $stmt->bindValue('new_privacy', $new_privacy, PDO::PARAM_INT);
                $stmt->bindValue('new_active', $new_active, PDO::PARAM_INT);
                if ($status_columns) {
                    $stmt->bindValue('new_status_date', $new_status_date, PDO::PARAM_STR);
                    $stmt->bindValue('new_status_revision', $new_status_revision, PDO::PARAM_INT);
                }
                $stmt->bindValue('temp_fee_fixed', $temp_fee_fixed, PDO::PARAM_INT);
                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                $stmt->bindValue('did', $did, PDO::PARAM_INT);
                $stmt->execute();

                // The renewal decision (see above), for the expiry date this Save leaves the domain with
                if ($decision_write) {
                    $stmt = $pdo->prepare("
                        UPDATE domains
                        SET renewal_decision = :renewal_decision,
                            renewal_decision_expiry = :renewal_decision_expiry,
                            renewal_decision_date = :renewal_decision_date
                        WHERE id = :did");
                    $stmt->bindValue('renewal_decision', (int) $decision_posted, PDO::PARAM_INT);
                    $stmt->bindValue('renewal_decision_expiry', $new_expiry_date, PDO::PARAM_STR);
                    $stmt->bindValue('renewal_decision_date', $time->userToday(), PDO::PARAM_STR);
                    $stmt->bindValue('did', $did, PDO::PARAM_INT);
                    $stmt->execute();
                }

                // The redirect settings (see above), and its revision raised, which also drops its saved check
                if ($redirect_write) {
                    $stmt = $pdo->prepare("
                        UPDATE domains
                        SET redirect_url = :redirect_url,
                            redirect_type = :redirect_type
                        WHERE id = :did");
                    $stmt->bindValue('redirect_url', $redirect_final[0], PDO::PARAM_STR);
                    $stmt->bindValue('redirect_type', $redirect_final[1], PDO::PARAM_INT);
                    $stmt->bindValue('did', $did, PDO::PARAM_INT);
                    $stmt->execute();
                }
                if ($redirect_bump) DomainMOD\RedirectCheck::bumpRevision($pdo, array($did));

                // The for-sale details. A domain saved as Sold or Expired is never for sale, and for_sale_date is the day it
                // was last put up for sale (the user's date), set only when it goes from not for sale to for sale.
                if ($investing_available) {
                    $for_sale_final = DomainMOD\DomainInvesting::isClosedStatus($new_active) ? 0
                        : ($for_sale_shown ? $for_sale_state['on'] : $investing_before);
                    $for_sale_set = "for_sale = :for_sale";
                    $for_sale_params = array('for_sale' => $for_sale_final, 'did' => $did);
                    if ($for_sale_final === 1 && $investing_before !== 1) {
                        $for_sale_set .= ", for_sale_date = :for_sale_date";
                        $for_sale_params['for_sale_date'] = $time->userToday();
                    }
                    if ($for_sale_shown) {
                        $for_sale_set .= ", asking_price = :asking_price, min_offer = :min_offer, sale_currency_id = :sale_currency_id";
                        $for_sale_params['asking_price'] = $for_sale_save[0];
                        $for_sale_params['min_offer'] = $for_sale_save[1];
                        $for_sale_params['sale_currency_id'] = $for_sale_save[2];
                    }
                    $stmt = $pdo->prepare("
                        UPDATE domains
                        SET " . $for_sale_set . "
                        WHERE id = :did");
                    $stmt->execute($for_sale_params);
                    if ($listings_final !== $listings_current) {
                        DomainMOD\DomainInvesting::writeListings($pdo, $did, $listings_current, $listings_final, $timestamp);
                        $history_op->recordListingsMany(array($did => array($listings_current, $listings_final)), $marketplaces);
                    }
                }

                $result = $pdo->query("
                    SELECT field_name
                    FROM domain_fields
                    ORDER BY `name`
                    LOCK IN SHARE MODE")->fetchAll();

                if ($result) {

                    // Started afresh, so a retried Save never keeps a field the first try read
                    $field_array = array();
                    $count = 0;

                    foreach ($result as $row) {

                        $field_array[$count] = $row->field_name;
                        $count++;

                    }

                    foreach ($field_array as $field) {

                        $stmt = $pdo->prepare("
                            UPDATE domain_field_data
                            SET `" . $field . "` = :full_field,
                                update_time = :timestamp
                            WHERE domain_id = :did");
                        $stmt->bindValue('full_field', $new_custom_fields[$field] ?? '', PDO::PARAM_STR);
                        $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                        $stmt->bindValue('did', $did, PDO::PARAM_INT);
                        $stmt->execute();

                    }

                }

                // The hosting services, recorded as one change to the set
                if ($services_change) {
                    $domain_links->set($did, $new_service_ids, $services_current, $timestamp);
                    $history_op->recordServices($did, $services_current, $new_service_ids);
                }

                // The Sale block's Sale and Sale Fee rows (section 6.4 of the plan), linked to the domain's latest Purchase
                if ($status_columns && $sale_books) {
                    $sale_link = DomainMOD\DomainLedger::saleLink($sale_rows, $sale_values['date']);
                    $sale_offer_id = ctype_digit($sale_state['offer_id']) ? (int) $sale_state['offer_id'] : 0;
                    if ($sale_values['price'] !== '') {
                        DomainMOD\DomainLedger::book($pdo, $history_op, $did, array('type' => DomainMOD\DomainLedger::TYPE_SALE,
                            'date' => $sale_values['date'], 'amount' => $sale_values['price'], 'currency_id' => $sale_values['currency_id'],
                            'booked_amount' => $sale_bookings[0], 'booked_currency_id' => $sale_booked_currency[0],
                            'marketplace_id' => $sale_values['marketplace_id'], 'source' => DomainMOD\DomainLedger::SOURCE_ENTERED,
                            'offer_id' => $sale_offer_id, 'period_id' => $sale_link), $_SESSION['s_user_id'], $timestamp);
                    }
                    if ($sale_values['fee'] !== '') {
                        DomainMOD\DomainLedger::book($pdo, $history_op, $did, array('type' => DomainMOD\DomainLedger::TYPE_SALE_FEE,
                            'date' => $sale_values['date'], 'amount' => $sale_values['fee'], 'currency_id' => $sale_values['currency_id'],
                            'booked_amount' => $sale_bookings[1], 'booked_currency_id' => $sale_booked_currency[0],
                            'marketplace_id' => $sale_values['marketplace_id'], 'source' => DomainMOD\DomainLedger::SOURCE_ENTERED),
                            $_SESSION['s_user_id'], $timestamp);
                    }
                }

                // A renewal offer when the Save moved the expiry date forward by whole years (section 4 of the plan), worked
                // out from the write itself, under the same lock
                if ($ledger_available && $ledger_before !== null) {
                    list($renewal_offer, $renewal_note) = DomainMOD\DomainLedger::makeRenewalOffer($pdo, $ledger_before,
                        array('id' => $did, 'expiry_date' => $new_expiry_date, 'registrar_id' => $new_registrar_id,
                            'account_id' => $new_account_id, 'fee_id' => $temp_fee_id, 'privacy' => $new_privacy,
                            'active' => $new_active), $_SESSION['s_user_id'], $time->userToday(), true);
                }

                $maint->updateSegments();

                $queryB = new DomainMOD\QueryBuild();

                $sql = $queryB->missingFees('domains');
                $missing_domain_fees = $system->checkForRows($sql);

                $history_op->compare($history_before);
                $history_op->finish();

                if ($pdo->InTransaction()) $pdo->commit();
                $save_committed = true;
                // Set only once the Save has committed, so a try that's rolled back never leaves it wrong
                $_SESSION['s_missing_domain_fees'] = $missing_domain_fees;

                // The domain's live DNS states, worked out again from its stored check for its DNS profile and IP Address
                // as saved (in their own short transaction, and a failure never fails the save)
                DomainMOD\LiveDns::recompare($pdo, $did);

                $_SESSION['s_message_success'] .= sprintf(_('Domain %s updated'), $new_domain) . '<BR>';
                if ($renewal_offer !== null) {
                    $_SESSION['s_message_success'] .= DomainMOD\DomainLedger::offerHtml(DomainMOD\DomainLedger::keepRenewalOffer($_SESSION,
                        $_SESSION['s_user_id'], $renewal_offer), $renewal_offer) . '<BR>';
                } elseif ($renewal_note !== '') {
                    $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . htmlspecialchars($renewal_note, ENT_QUOTES, 'UTF-8') . '<BR>';
                }

                // A domain saved without a fee can't be costed, so the save says so (DomainMOD\FeeStatus)
                $fee_status = new DomainMOD\FeeStatus();
                $fee_row = $fee_status->domainFee($did);
                if ($fee_row && !$fee_status->hasFee($fee_row)) $_SESSION['s_message_warning'] .= $fee_status->domainWarning($fee_row, true) . '<BR>';

                header('Location: edit.php?did=' . $did);
                exit;

            } catch (DomainMOD\HostingLinksChanged $e) {

                // Someone changed the domain's hosting services since the form was opened: the form shows again with the
                // current ones, which the next Save compares against
                $new_service_ids = $services_original = (new DomainMOD\DomainHostingLinks($pdo))->idsForDomain($did);
                $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, $e->getMessage());

            } catch (DomainMOD\ListingsChanged $e) {

                // The listings changed since the form was opened, or a marketplace was deleted: the form shows again with the
                // current listings, which the next Save compares against, and the rest of what was typed
                $listings_now = DomainMOD\DomainInvesting::listings($pdo, array($did))[$did] ?? array();
                $for_sale_state['listings'] = $listings_now;
                $listings_drawn = DomainMOD\DomainInvesting::fingerprint($listings_now);
                $marketplaces = DomainMOD\DomainInvesting::marketplaces($pdo);
                $form->addFieldError('new_listed', $e->getMessage());

            } catch (DomainMOD\RenewalDecisionRefused $e) {

                // The decision can't be saved (or the expiry date changed since the form was opened): nothing was written,
                // and the form shows again with what was typed, with the message under its field
                if ($pdo->InTransaction()) $pdo->rollback();
                // When the expiry date moved, the field is drawn for the domain as it is now (see below)
                if ($e->field === 'datepick') $decision_restamp = true;
                if ($e->field !== '') {
                    $form->addFieldError($e->field, $e->getMessage());
                } else {
                    $_SESSION['s_message_danger'] .= htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
                }

            } catch (DomainMOD\RedirectSettingsChanged $e) {

                // The redirect changed since the form was opened, or would point at the domain itself: the form shows again
                // with the saved settings, which the next Save compares against
                $redirect_refused = true;
                $form->addFieldError('new_redirect_url', $e->getMessage());

            } catch (DomainMOD\HostingServiceRefused $e) {

                // The hosting lock was busy (nothing was written), or a service can't be used (marked on the menu)
                if ($e->getCode() === DomainMOD\HostingServiceRefused::BUSY) {
                    $_SESSION['s_message_danger'] .= $e->getMessage() . '<BR>';
                } else {
                    $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, $e->getMessage());
                }

            } catch (Exception $e) {

                if ($pdo->InTransaction()) $pdo->rollback();

                // A deadlock or a lock wait timeout on the first try rolled everything back, so it's tried once more
                if (!$save_committed && $save_attempt < 2 && $e instanceof PDOException
                    && in_array((int) ($e->errorInfo[1] ?? 0), array(1205, 1213), true)) continue;

                // Another request changed the same rows at the same moment: nothing was saved, and the form shows again with
                // what was typed (see domainmod_restore_is_conflict())
                if (domainmod_restore_is_conflict($e)) {
                    $_SESSION['s_message_danger'] .= domainmod_restore_conflict_form_message() . '<BR>';
                } else {

                    $log_message = 'Unable to edit domain';
                    $log_extra = array('Error' => $e);
                    $log->critical($log_message, $log_extra);

                    $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                    throw $e;

                }

            } finally {

                if ($hosting_locked) DomainMOD\Hosting::unlock($pdo);

            }

            break;

        }

    } else {

        if (!$date->checkDateFormat($new_expiry_date)) {
            $form->addFieldError('datepick', _('The expiry date you entered is invalid'));
        }

        if ($new_account_id === 0) {

            $form->addFieldError('new_account_id', _('Choose the Registrar Account'));

        }

        if ($new_dns_id === 0) {

            $form->addFieldError('new_dns_id', _('Choose the DNS Profile'));

        }

        if ($new_ip_id === 0) {

            $form->addFieldError('new_ip_id', _('Choose the IP Address'));

        }

        if ($services_shown && ($new_service_ids === null || $services_original === null)) {

            $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\Hosting::serviceGoneMessage());

        } elseif ($services_shown && DomainMOD\DomainHostingLinks::overLimit($new_service_ids, $services_original)) {

            $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\DomainHostingLinks::limitMessage());

        }

        if ($new_cat_id === 0) {

            $form->addFieldError('new_cat_id', _('Choose the Category'));

        }

    }

} else {

    $stmt = $pdo->prepare("
        SELECT d.domain, d.tld, d.expiry_date, d.cat_id, d.dns_id, d.ip_id, d.function, d.notes, d.autorenew, d.privacy, d.active, ra.id AS account_id" .
            ($status_columns ? ", d.status_date, d.status_revision" : "") .
            // Renew or Drop's decision, in the same read as the expiry date the form shows (see the field, below)
            ($decision_available ? ", d.renewal_decision, d.renewal_decision_expiry" . ($investing_available ? ", d.for_sale" : "") : "") . "
        FROM domains AS d, registrar_accounts AS ra
        WHERE d.account_id = ra.id
          AND d.id = :did");
    $stmt->bindValue('did', $did, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $new_domain = $result->domain;
        $new_tld = $result->tld;
        $new_expiry_date = $result->expiry_date;
        $new_cat_id = $result->cat_id;
        $new_dns_id = $result->dns_id;
        $new_ip_id = $result->ip_id;
        $new_service_ids = $services_original = $links_available ? (new DomainMOD\DomainHostingLinks($pdo))->idsForDomain($did) : array();
        $new_function = $result->function;
        $new_notes = $result->notes;
        $new_autorenew = $result->autorenew;
        $new_privacy = $result->privacy;
        $new_active = $result->active;
        // The status, its date, and its revision from this one read, so the form never pairs one status with another's
        // revision (see the status fields, below)
        if ($status_columns) {
            $status_row_drawn = array('active' => $result->active, 'status_date' => $result->status_date,
                'status_revision' => $result->status_revision);
        }
        $new_account_id = $result->account_id;
        if ($decision_available) $decision_row_drawn = (array) $result;

    } else {

        // A domain that doesn't exist (deleted, or a mistyped or made-up link) goes back to the list with a message,
        // rather than an empty form
        $stmt = $pdo->prepare("SELECT id FROM domains WHERE id = :did");
        $stmt->bindValue('did', $did, PDO::PARAM_INT);
        $stmt->execute();
        $domain_exists = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        if (!$domain_exists) {

            $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That domain no longer exists.') . '<BR>';
            header("Location: ../domains/index.php");
            exit;

        }

    }

    if ($result && $investing_available) {

        $stmt = $pdo->prepare("
            SELECT for_sale, asking_price, min_offer, sale_currency_id
            FROM domains
            WHERE id = :did");
        $stmt->bindValue('did', $did, PDO::PARAM_INT);
        $stmt->execute();
        $for_sale_row = $stmt->fetch();
        $stmt->closeCursor();
        $listings_now = DomainMOD\DomainInvesting::listings($pdo, array($did))[$did] ?? array();
        $for_sale_state = array('on' => (int) $for_sale_row->for_sale === 1 ? 1 : 0,
            'asking' => DomainMOD\DomainInvesting::isZero($for_sale_row->asking_price) ? '' : (string) $for_sale_row->asking_price,
            'min' => DomainMOD\DomainInvesting::isZero($for_sale_row->min_offer) ? '' : (string) $for_sale_row->min_offer,
            'currency_id' => (int) $for_sale_row->sale_currency_id !== 0 ? (int) $for_sale_row->sale_currency_id
                : DomainMOD\DomainInvesting::currencyId($pdo, $_SESSION['s_default_currency'] ?? ''),
            'listings' => $listings_now);
        $listings_drawn = DomainMOD\DomainInvesting::fingerprint($listings_now);
        // Read again after the listings, so every marketplace they name has its row on the form (one added since the
        // first read would otherwise be missing, and a Save would remove its listing without a conflict)
        $marketplaces = DomainMOD\DomainInvesting::marketplaces($pdo);

    }

}

?>
<?php
// The Offers section (DomainMOD\DomainOffers), once the 5.01.0 database update has added the offers log. A domain with an
// Offer row looks up any missing rates first, as the Domains list does, so its Highest Offer is converted.
// So does a domain with Profit and Loss entries, so its Costs, Income, and Profit or Loss are converted, into the user's
// default currency as stored (an administrator's Edit User save doesn't update another user's session). One lookup
// covers both, so the page waits for one time budget at most.
$offers_available = DomainMOD\DomainOffers::isAvailable($pdo);
$rates_for_ledger = $ledger_available && DomainMOD\DomainLedger::rowsForDomain($pdo, $did);
if ($rates_for_ledger || ($offers_available && DomainMOD\DomainOffers::hasOfferRows($pdo, $did))) {
    (new DomainMOD\Conversion())->ensureRates($_SESSION['s_user_id'] ?? 0, $rates_for_ledger
        ? DomainMOD\DomainLedger::defaultCurrency($pdo, $_SESSION['s_user_id'] ?? 0)[1] : ($_SESSION['s_default_currency'] ?? ''));
}
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
    <?php require_once DIR_INC . '/layout/date-picker-head.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php
// Refresh, at the top of the page in its own small form (read-only users can't change data, so they don't see it).
// It runs in place with htmx (see js/domain-refresh.js), and without JavaScript it's a normal post.
if (($_SESSION['s_read_only'] ?? '') != '1') {

    $refresh = new DomainMOD\DomainRefresh();
    $refresh_api_name = $refresh->registrarApiName($did);
    // Refresh also checks the transfer lock status once the 4.27.0 database update is done (DomainMOD\DomainStatus)
    $refresh_checks_lock = DomainMOD\DomainStatus::isAvailable($pdo);

    if ($refresh_api_name !== '') {

        $refresh_source = sprintf(_('Updates the expiry date, DNS servers, WHOIS privacy, and auto-renewal from your %s API.'), htmlentities($refresh_api_name, ENT_QUOTES, 'UTF-8'));
        $refresh_details = sprintf(_("Look up this domain's current expiry date, DNS servers, WHOIS privacy, and auto-renewal status using your %s API, and update them here."), $refresh_api_name) . ' ' . _("Some registrars' APIs don't report every one of these, and anything not reported is left as it is.");
        if ($refresh_checks_lock) {
            $refresh_details .= ' ' . _("If the API can't be used, Refresh uses public RDAP or WHOIS data.") . ' ' . _("WHOIS privacy and auto-renewal status aren't available this way, so they're left as they are.");
        } else {
            $refresh_details .= ' ' . _("If the API can't be used, public RDAP and WHOIS data is used instead, which only updates the expiry date and DNS servers.");
        }

    } else {

        $refresh_source = _('Updates the expiry date and DNS servers from public RDAP and WHOIS data.');
        $refresh_details = _("Look up this domain's current expiry date and DNS servers using public RDAP and WHOIS data, and update them here. WHOIS privacy and auto-renewal status aren't available this way, so they're left as they are.");

    }

    if ($refresh_checks_lock) {
        $refresh_source .= ' ' . _('Also checks the transfer lock status using RDAP.');
        $refresh_details .= ' ' . _("Refresh also checks the transfer lock status using RDAP, where it's available.");
    }

    // and looks up live DNS (DomainMOD\LiveDns), once the 4.27.0 database update is done
    if (DomainMOD\LiveDns::isAvailable($pdo)) {
        $refresh_details .= ' ' . _("Refresh also looks up the domain's live name servers, IP addresses, and mail servers through this server's DNS resolver, and only reports them.");
    } ?>

    <div class="domainmod-refresh-row d-flex flex-wrap align-items-center justify-content-end gap-2">
        <span class="text-body-secondary small"><?php echo $refresh_source; ?></span>
        <form method="post" class="d-inline-flex align-items-center" hx-post="edit.php?did=<?php echo $did; ?>" hx-target="#domainmod-refresh-result" hx-swap="innerHTML" hx-indicator="#domainmod-refresh-spinner" hx-disabled-elt="find button" hx-sync="this:drop" data-domainmod-refresh>
            <?php echo $form->showCsrfField(); ?>
            <?php echo $form->showInputHidden('refresh_domain', '1'); ?>
            <?php echo $form->showInputHidden('did', $did); ?>
            <button type="submit" class="btn btn-sm btn-outline-secondary" data-bs-toggle="tooltip" data-bs-title="<?php echo htmlspecialchars($refresh_details, ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> <?php echo _('Refresh'); ?></button>
            <?php echo $layout->htmxSpinner('domainmod-refresh-spinner'); ?>
        </form>
    </div>
    <div id="domainmod-refresh-result" class="domainmod-refresh-result"><?php
    // A result stored by a refresh without JavaScript, shown once, and only on the page of the domain it belongs to
    $stored_refresh = $_SESSION['s_refresh_result'] ?? null;
    if (is_array($stored_refresh) && (int) ($stored_refresh['did'] ?? 0) === (int) $did) {
        echo '<div data-domainmod-focus>' . $system->showMessageResult($stored_refresh['type'] === 'danger' ? 'danger' : 'success', $stored_refresh['parts'])
            . (is_string($stored_refresh['offer_html'] ?? null) ? $stored_refresh['offer_html'] : '') . '</div>';
        unset($_SESSION['s_refresh_result']);
    } ?></div>

    <?php // Asks before a refresh replaces fields the user has changed but not saved (see js/domain-refresh.js) ?>
    <div class="modal fade" id="domainmod-refresh-confirm" tabindex="-1" aria-labelledby="domainmod-refresh-confirm-title" aria-hidden="true" data-message="<?php echo htmlspecialchars(_("You've changed %s but haven't saved. Refreshing saves the looked-up details straight away and replaces what you typed in those fields."), ENT_QUOTES, 'UTF-8'); ?>">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h4 class="modal-title" id="domainmod-refresh-confirm-title"><?php echo _('Unsaved Changes'); ?></h4>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?php echo _('Close'); ?>"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-0" data-domainmod-refresh-message></p>
                </div>
                <div class="modal-footer justify-content-between">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo _('Cancel'); ?></button>
                    <button type="button" class="btn btn-danger" data-domainmod-refresh-anyway><?php echo _('Refresh anyway'); ?></button>
                </div>
            </div>
        </div>
    </div><?php

    // A page shown again after a failed Save holds the user's unsaved values, not the saved ones
    if ($_SERVER['REQUEST_METHOD'] == 'POST') echo '<div hidden data-domainmod-refresh-unsaved></div>';

}

echo $form->showFormTop('');
echo '<div class="mb-3 fs-4 fw-semibold lh-sm text-break">' . htmlentities($new_domain, ENT_QUOTES, 'UTF-8') . '</div>';
// The fields in titled cards (Greg's choice "C", 2026-11-14). Each card's fields are built first, so a card whose
// menus all have nothing to choose from is left out rather than drawn empty. Moving a field to another card is a
// matter of moving its lines between these blocks.
ob_start();
echo $form->showInputText('new_function', _('Function') . ' (255)', '', $unsanitize->text($new_function), '255', '', '', '', '');
$result = $pdo->query("
    SELECT id, `name`
    FROM categories
    ORDER BY name ASC")->fetchAll();

if ($result) {

    echo $form->showDropdownTop('new_cat_id', _('Category'), '', '1', '');

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->id, $row->name, $new_cat_id);

    }

    echo $form->showDropdownBottom('', 'new_cat_id');

}

// Record the Sale (an accepted offer's link, domains/edit.php?did=N&sale_offer=M&gen=G) opens the page with Sold chosen and the
// Sale block filled in from the offer, below, while the offer still passes the checks
$sale_offer_id = (int) (is_scalar($_GET['sale_offer'] ?? null) ? $_GET['sale_offer'] : 0);
// The offer is read once, before the checks (which also hold it to that row's revision), and that row fills the block,
// so a change between the two leaves the page as it was, and any later change is refused as stale when the form is saved
$sale_offer_ok = $sale_offer_id !== 0 && $_SERVER['REQUEST_METHOD'] !== 'POST' && $ledger_available && $offers_available
    && ($_SESSION['s_read_only'] ?? '') != '1'
    // and a link drawn before a restore, whose ids may now name another domain's offer, fills nothing in (as on the
    // ledger and offer pages, a link without one is taken as current)
    && DomainMOD\DomainInvesting::generationHolds(is_string($_GET['gen'] ?? null) ? $_GET['gen']
        : (string) DomainMOD\RestoreGeneration::current());
$sale_offer_row = $sale_offer_ok ? DomainMOD\DomainOffers::offer($pdo, $did, $sale_offer_id) : null;
$sale_offer_ok = $sale_offer_row !== null
    && DomainMOD\DomainLedger::saleOfferProblem($pdo, $did, $sale_offer_id, $sale_offer_row['revision']) === '';
if ($sale_offer_ok) $new_active = DomainMOD\DomainLedger::STATUS_SOLD;

echo $form->showDropdownTop('new_active', _('Domain Status'), '', '', '');
echo $form->showDropdownOption('1', _('Active'), $new_active);
echo $form->showDropdownOption('5', _('Pending (Registration)'), $new_active);
echo $form->showDropdownOption('3', _('Pending (Renewal)'), $new_active);
echo $form->showDropdownOption('2', _('Pending (Transfer)'), $new_active);
echo $form->showDropdownOption('4', _('Pending (Other)'), $new_active);
echo $form->showDropdownOption('10', _('Sold'), $new_active);
echo $form->showDropdownOption('0', _('Expired'), $new_active);
echo $form->showDropdownBottom('');

/*
 * Profit and Loss's status fields (DomainMOD\DomainLedger): the Status Date, shown while the chosen status is Sold or
 * Expired so a closing date can be corrected, and the Sale block, shown while Sold is chosen for a domain that isn't Sold
 * yet (js/ledger-sale.js shows and hides them, and without JavaScript both show). The form carries the status revision
 * and Status Date it was drawn with: a form shown again after an error keeps the ones it was first drawn with.
 */
$sale_block_drawn = false;
if ($status_columns) {
    if ($status_row_drawn !== null) {
        $status_row = $status_row_drawn;
    } else {
        $status_stmt = $pdo->prepare("
            SELECT active, status_date, status_revision
            FROM domains
            WHERE id = :did");
        $status_stmt->bindValue('did', $did, PDO::PARAM_INT);
        $status_stmt->execute();
        $status_row = $status_stmt->fetch(PDO::FETCH_ASSOC);
        $status_stmt->closeCursor();
    }
    $stored_active = $status_row !== false ? (int) $status_row['active'] : $new_active;
    $drawn_revision = $status_shown ? $status_revision_drawn : (string) (int) ($status_row['status_revision'] ?? 0);
    $drawn_status_date = $status_shown ? $status_date_drawn
        : ((string) ($status_row['status_date'] ?? '') === DomainMOD\DomainLedger::NOT_SET ? '' : (string) ($status_row['status_date'] ?? ''));
    $status_date_start = $status_shown ? $status_date_initial
        : (DomainMOD\DomainInvesting::isClosedStatus($stored_active) ? $drawn_status_date : '');
    $status_date_value = $status_date_field_shown ? $status_date_posted : $status_date_start;
    $can_change = ($_SESSION['s_read_only'] ?? '') != '1';
    echo '<div data-domainmod-status-fields data-domainmod-stored-active="' . (int) $stored_active . '">';
    echo '<div data-domainmod-status-date>';
    echo $form->showInputText('new_status_date', _('Status Date') . ' (YYYY-MM-DD)',
        htmlspecialchars(DomainMOD\DomainInvesting::isClosedStatus($stored_active)
            ? _('The day the domain was sold or expired. Leave it blank if it isn\'t known.')
            : _('The day the domain was sold or expired. Leave it blank for the Sale Date, or for today without a sale.'), ENT_QUOTES, 'UTF-8'),
        $status_date_value, '10', '', '', '', '');
    echo '</div>';
    echo $form->showInputHidden('new_status_revision', $drawn_revision);
    echo $form->showInputHidden('new_status_date_drawn', $drawn_status_date);
    echo $form->showInputHidden('new_status_date_initial', $status_date_start);
    if ($ledger_available && $can_change && $stored_active !== DomainMOD\DomainLedger::STATUS_SOLD) {
        $sale_offer = null;
        $sale_same_day = false;
        if ($sale_state === null) {
            $sale_state = array('date' => $time->userToday(), 'price' => '', 'price_currency_id' => (string) $sale_booked_currency[0],
                'marketplace_id' => '0', 'fee' => '', 'fee_kind' => 'amount', 'booked' => '', 'fee_booked' => '', 'offer_id' => '',
                'offer_revision' => '');
            // Opened from an accepted offer (Record the Sale), the block is filled in from it
            if ($sale_offer_ok) {
                $sale_offer = $sale_offer_row;
                $sale_state['price'] = (string) $sale_offer['amount'];
                $sale_state['price_currency_id'] = (string) (int) $sale_offer['currency_id'];
                $sale_state['marketplace_id'] = (string) (int) $sale_offer['marketplace_id'];
                $sale_state['offer_id'] = (string) $sale_offer_id;
                $sale_state['offer_revision'] = (string) (int) $sale_offer['revision'];
                $sale_latest = DomainMOD\DomainLedger::latestPurchase(DomainMOD\DomainLedger::rowsForDomain($pdo, $did));
                $sale_same_day = $sale_latest !== null && (string) $sale_latest['date'] === (string) $sale_offer['offer_date'];
            }
        }
        echo DomainMOD\DomainLedger::saleBlockHtml($form, $sale_state, $sale_currencies, $marketplaces, $sale_booked_currency[0],
            $sale_booked_currency[1], $drawn_revision, (string) DomainMOD\RestoreGeneration::current(), $sale_offer, $sale_same_day);
        $sale_block_drawn = true;
    }
    echo '</div>';
}
// A Status Date posted while the status columns weren't there (see $status_date_lost) goes back as posted, with the
// values the form was first drawn with, so saving again is refused again
if (!$status_columns && isset($_POST['new_status_revision'], $_POST['new_status_date'])) {
    foreach (array('new_status_date', 'new_status_revision', 'new_status_date_drawn', 'new_status_date_initial') as $status_field) {
        if (isset($_POST[$status_field])) echo $form->showInputHidden($status_field, $posted_string($status_field));
    }
}
// A posted sale drawn again when the Sale block can't be shown (the domain was marked Sold meanwhile, or Profit and Loss
// or its status columns went unavailable) keeps its marker and every field as posted, with the revision and restore
// generation it was drawn with, so the next Save is refused again rather than marking the domain Sold without it
if (!$sale_block_drawn && isset($_POST[DomainMOD\DomainLedger::SALE_MARKER]) && $new_active === DomainMOD\DomainLedger::STATUS_SOLD) {
    echo $form->showInputHidden(DomainMOD\DomainLedger::SALE_MARKER, '1');
    foreach (DomainMOD\DomainLedger::saleState($_POST) as $sale_key => $sale_value) {
        echo $form->showInputHidden('new_sale_' . $sale_key, $sale_value);
    }
}

echo $layout->formSection(_('Details'), 'details', ob_get_clean());

// The domain's health (DomainMOD\DomainHealth), read-only, from what's saved, in a wrapper Refresh and Check Now replace
echo DomainMOD\DomainHealth::editCard($pdo, $did);

/*
 * A Save that failed for another reason, on a form drawn before the expiry date moved, gets the same warning under the
 * expiry date as one that reached the Renewal Decision check (see above), since the Renewal Decision field below is
 * drawn afresh for the date the domain has now and a retry would no longer be checked against the old one
 */
$decision_now = null; // the decision columns as saved now, read once for this warning and the field below
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $decision_available) $decision_now = DomainMOD\RenewalDecision::storedRow($pdo, $did);
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $decision_available && $decision_form && !$decision_restamp && $decision_expiry_drawn !== '') {
    if ($decision_now && (string) $decision_now['expiry_date'] !== $decision_expiry_drawn
        && $new_expiry_date !== (string) $decision_now['expiry_date']
        && (DomainMOD\RenewalDecision::stored($decision_now['renewal_decision']) !== DomainMOD\RenewalDecision::UNDECIDED || $decision_change)) {
        $form->addFieldError('datepick', DomainMOD\RenewalDecision::saveExpiryChangedMessage($decision_now['expiry_date']));
    }
}

ob_start();
echo $form->showInputText('datepick', _('Expiry Date') . ' (YYYY-MM-DD)', '', $new_expiry_date, '10', '', '1', '', '');

$result = $pdo->query("
    SELECT ra.id, ra.username, o.name AS o_name, r.name AS r_name
    FROM registrar_accounts AS ra, owners AS o, registrars AS r
    WHERE ra.owner_id = o.id
      AND ra.registrar_id = r.id
    ORDER BY r_name ASC, o_name ASC, ra.username ASC")->fetchAll();

if ($result) {

    echo $form->showDropdownTop('new_account_id', _('Registrar Account'), '', '1', '');

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->id, $row->r_name . ', ' . $row->o_name . ' (' . $row->username . ')', $new_account_id);

    }

    echo $form->showDropdownBottom('', 'new_account_id');

}

// Each switch is one grid item, with the same spacing as the other fields
echo $form->showSwitch(_('Auto-Renewal') . '?', '', 'new_autorenew', $new_autorenew, '<div class="mb-3">', '</div>');
// Renew or Drop's Renewal Decision (DomainMOD\RenewalDecision), beside Auto-Renewal, drawn from what's saved. A failed Save
// shows the posted choice and carries the drawn values unchanged, so a choice made before the error still counts.
// A form drawn from the database uses its own read (so the field belongs to the expiry date the form shows), and a
// failed Save's form reads what's saved now
$decision_saved = !$decision_available ? null : ($decision_row_drawn ?? $decision_now ?? DomainMOD\RenewalDecision::storedRow($pdo, $did));
if ($decision_saved !== null) {
    $decision_field = DomainMOD\RenewalDecision::fieldState($decision_saved, $time->userToday());
    // A Save refused because the expiry date moved draws the field afresh from what's saved now, keeping only a new
    // choice. So does any failed Save whose form was drawn before the decision or the expiry date changed (in another
    // tab, or by Refresh), so the menu never shows a decision beside a note and a date it isn't saved for.
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && $decision_form && $decision_expiry_drawn !== ''
        && ($decision_field['expiry'] !== $decision_expiry_drawn || $decision_field['value'] !== $decision_drawn)) {
        $decision_restamp = true;
    }
    // Drawn afresh, the field shows the decision as it would stand for the expiry date the form would save (a valid one,
    // or else the saved one), which is what a retry that leaves the menu alone leaves the domain with, so a choice is
    // pending, and saved by the retry, whenever it differs from that. The hidden drawn date stays the saved one, for the
    // check that refuses a Save from a form drawn before the expiry date moved.
    if ($decision_restamp && DomainMOD\RenewalDecision::isSetDate($new_expiry_date)
        && (new DomainMOD\Date())->checkDateFormat($new_expiry_date)) {
        $decision_field = DomainMOD\RenewalDecision::fieldState(array('expiry_date' => $new_expiry_date) + $decision_saved, $time->userToday());
        $decision_field['expiry'] = (string) $decision_saved['expiry_date'];
    }
    $decision_redraw = $_SERVER['REQUEST_METHOD'] == 'POST' && $decision_form && !$decision_restamp;
    // A choice still waiting to be saved: one that differs from the menu as drawn, or when drawn afresh, from the
    // decision the menu shows (a choice that matches it is simply that decision, with its own note)
    $decision_pending = $decision_redraw ? $decision_change
        : ($decision_restamp && $decision_change && $decision_posted !== $decision_field['value']);
    if ($decision_restamp && $decision_pending) $decision_field['value_shown'] = $decision_posted;
    if ($decision_redraw && $decision_drawn === DomainMOD\RenewalDecision::MOVED_VALUE && !isset($decision_field['options'][DomainMOD\RenewalDecision::MOVED_VALUE])) {
        $decision_field['options'][DomainMOD\RenewalDecision::MOVED_VALUE] = DomainMOD\RenewalDecision::movedOptionLabel();
    }
    // A choice that wasn't saved stays in a menu that can post it, even if the saved expiry date is unset now, so the next
    // Save never drops it without a word (the Save checks the date it leaves the domain with)
    if ($decision_pending) $decision_field['unset'] = false;
    // A form drawn again with a new choice names the expiry date it would save, which is the one the choice applies to
    // (a choice left as drawn isn't saved, so it stays with the date the domain has now). The drawn choice's own note is
    // kept for the page's script, which shows it if the menu is set back.
    $decision_field['drawn_note'] = $decision_field['note'];
    // The saved decision's "Last time" note and warnings don't describe a new choice, so they're hidden beside its note,
    // and kept for the page's script, which shows them again if the menu is set back
    $decision_field['extra_hidden'] = false;
    if ($decision_pending && DomainMOD\RenewalDecision::isSetDate($new_expiry_date)
        && (new DomainMOD\Date())->checkDateFormat($new_expiry_date)) {
        $decision_field['note'] = DomainMOD\RenewalDecision::renewalNote($new_expiry_date);
        $decision_field['extra_hidden'] = true;
    }
    echo DomainMOD\RenewalDecision::editField($form, $decision_field,
        $decision_redraw ? ($decision_posted ?? $decision_drawn) : ($decision_field['value_shown'] ?? $decision_field['value']),
        $decision_redraw ? $decision_drawn : $decision_field['value'],
        $decision_redraw ? $decision_expiry_drawn : $decision_field['expiry'],
        $decision_redraw ? $decision_generation : (string) DomainMOD\RestoreGeneration::current(),
        ($_SESSION['s_read_only'] ?? '') == '1');
}
echo $form->showSwitch(_('Privacy Enabled') . '?', '', 'new_privacy', $new_privacy, '<div class="mb-3">', '</div>');
echo $layout->formSection(_('Registration'), 'registration', ob_get_clean());

// The registry's status codes and transfer lock (DomainMOD\DomainStatus), read-only, from the saved row (read on its
// own, so after a save that fails validation it still shows what's saved, not the posted form)
if (DomainMOD\DomainStatus::isAvailable($pdo)) {
    $status_row = DomainMOD\DomainStatus::savedRow($pdo, $did);
    if ($status_row) echo DomainMOD\DomainStatus::editCard($status_row, ($_SESSION['s_read_only'] ?? '') != '1');
}

// The saved fee for the domain's TLD at its registrar, or what's missing, with a link to edit or add it for users who
// can edit fees (DomainMOD\FeeStatus)
$fee_status = new DomainMOD\FeeStatus();
$fee_row = $fee_status->domainFee($did);
if ($fee_row) echo $layout->formSection(_('Fee'), 'fee', $fee_status->domainSection($fee_row, ($_SESSION['s_read_only'] ?? '') != '1'));

// For Sale (DomainMOD\DomainInvesting), part of the page's form, once the 5.01.0 database update has added its columns
// (read-only users, who can't change it, see it as text)
if ($investing_available && $for_sale_state !== null && ($_SESSION['s_read_only'] ?? '') == '1') {
    echo $layout->formSection(_('For Sale'), 'for-sale', DomainMOD\DomainInvesting::viewText($for_sale_state, $marketplaces, $sale_currencies));
} elseif ($investing_available && $for_sale_state !== null) {
    echo $layout->formSection(_('For Sale'), 'for-sale', DomainMOD\DomainInvesting::editFields($form, $for_sale_state,
        $marketplaces, $sale_currencies, $listings_drawn, (string) DomainMOD\RestoreGeneration::current(),
        DomainMOD\DomainInvesting::isClosedStatus($new_active)));
}

// Offers (DomainMOD\DomainOffers), display only, never part of the page's Save. Users who can change data add, edit, and
// delete offers on their own page (domains/offer.php).
if ($offers_available) {
    echo $layout->formSection(_('Offers'), 'offers', DomainMOD\DomainOffers::editSection($pdo, $layout, $did,
        $_SESSION['s_user_id'] ?? 0, $_SESSION, ($_SESSION['s_read_only'] ?? '') != '1', (string) DomainMOD\RestoreGeneration::current()));
}

// Profit and Loss (DomainMOD\DomainLedger), display only, never part of the page's Save. Users who can change data add,
// edit, and delete entries on their own page (domains/ledger.php).
// Its reads run in one read-only snapshot, so the viewer's currency and the rates converting into it always agree.
if ($ledger_available) {
    $ledger_generation = (string) DomainMOD\RestoreGeneration::current();
    echo $layout->formSection(_('Profit and Loss'), 'profit-loss', DomainMOD\ListQuery::readInSnapshot($pdo,
        function () use ($pdo, $layout, $did, $time, $ledger_generation) {
            return DomainMOD\DomainLedger::editSection($pdo, $layout, $did, $_SESSION['s_user_id'] ?? 0, $time->userToday(),
                ($_SESSION['s_read_only'] ?? '') != '1', $ledger_generation);
        }));
}

ob_start();
$result = $pdo->query("
    SELECT id, `name`
    FROM dns
    ORDER BY name ASC")->fetchAll();

if ($result) {

    echo $form->showDropdownTop('new_dns_id', _('DNS Profile'), '', '1', '');

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->id, $row->name, $new_dns_id);

    }

    echo $form->showDropdownBottom('', 'new_dns_id');

}

$result = $pdo->query("
    SELECT id, `name`, ip
    FROM ip_addresses
    ORDER BY `name` ASC, ip ASC")->fetchAll();

if ($result) {

    echo $form->showDropdownTop('new_ip_id', _('IP Address'), '', '1', '');

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->id, $row->name . ' (' . $row->ip . ')', $new_ip_id);

    }

    echo $form->showDropdownBottom('', 'new_ip_id');
}

// The optional hosting services, once the 5.0.0 update has added hosting links. The domain's current services are
// listed even when they're cancelled, so a Save that keeps them still works, and so are the ones chosen in a refused
// Save, so they stay chosen until they're taken out. A form shown again keeps the services it was first drawn with.
if ($links_available) {

    // A refused post that wasn't a list of whole numbers shows the domain's current links again (and compares the next
    // Save against them), never an empty menu that a second Save would write, nor the links the form was first drawn
    // with, which someone may have changed since
    if ($new_service_ids === null || $services_original === null) {
        $new_service_ids = $services_original = (new DomainMOD\DomainHostingLinks($pdo))->idsForDomain($did);
    }
    $new_service_ids = (array) $new_service_ids;
    $services_original = (array) $services_original;
    $services = DomainMOD\Hosting::serviceMenu($pdo, array_merge($new_service_ids, $services_original));
    // Shown again after a failed save, the IP Address shown was already chosen, so the services no longer fill it in
    echo $form->showHostingServicesMenu(DomainMOD\DomainHostingLinks::FIELD, $new_service_ids, $services, '', '',
        $_SERVER['REQUEST_METHOD'] == 'POST' ? '' : 'new_ip_id', DomainMOD\Hosting::serviceIps($pdo, array_keys($services)), true);
    echo $form->showInputHidden('new_services_original', implode(',', $services_original));

}

echo $layout->formSection(_('Hosting'), 'hosting', ob_get_clean());

/*
 * The Redirect section (DomainMOD\RedirectCheck), once the 5.01.0 database update is done: the editable part belongs to
 * this form, and the result part (#domainmod-redirect-result) and Check Now's button are filled in from what's saved.
 * Check Now's own form is drawn after this one (never nested in it), and its button points at it with the form
 * attribute. The fields show the saved settings, or what was posted when a Save is shown again, apart from a Save
 * refused because the redirect changed, which shows the saved settings.
 */
if ($redirect_available) {

    $redirect_row = $pdo->prepare("
        SELECT redirect_url, redirect_type, redirect_revision
        FROM domains
        WHERE id = :did");
    $redirect_row->bindValue('did', $did, PDO::PARAM_INT);
    $redirect_row->execute();
    $redirect_current = $redirect_row->fetch();
    $redirect_row->closeCursor();
    $redirect_current_url = $redirect_current ? (string) $redirect_current->redirect_url : '';
    $redirect_current_type = $redirect_current ? (int) $redirect_current->redirect_type : 0;
    $redirect_revision = $redirect_current ? (int) $redirect_current->redirect_revision : 0;

    if ($_SERVER['REQUEST_METHOD'] != 'POST' || !$redirect_shown || !empty($redirect_refused)) {
        $new_redirect_on = $redirect_current_url !== '' ? 1 : 0;
        $new_redirect_url = DomainMOD\RedirectCheck::displayUrl($redirect_current_url);
        $new_redirect_type = $redirect_current_type;
        $redirect_drawn_url = $redirect_current_url;
        $redirect_drawn_type = $redirect_current_type;
    }

    $redirect_after = '';
    if (DomainMOD\RedirectCheck::isAvailable($pdo)) {
        $redirect_after .= '<div id="domainmod-redirect-result" class="mt-2 mb-3" aria-live="polite">'
            . DomainMOD\RedirectCheck::resultPart($pdo, $did) . '</div>';
        // Check Now: for users who can change data, while the Redirect check is on, never on the demo, and only for a
        // domain that's saved as a redirect (it checks the saved settings). Hidden until htmx has bound its form.
        $redirect_can_check = ($_SESSION['s_read_only'] ?? '') != '1' && DEMO_INSTALLATION == false
            && DomainMOD\DomainHealth::redirectShown($pdo) && $redirect_current_url !== '';
        if ($redirect_can_check) {
            // The hidden attribute goes on a plain wrapper, since d-flex's display: flex !important would override it
            $redirect_after .= '<div data-domainmod-redirect-check hidden><div class="d-flex flex-wrap align-items-center gap-2 mb-3">'
                . '<button type="submit" form="domainmod-redirect-check-form" class="btn btn-sm btn-outline-secondary" aria-describedby="domainmod-redirect-check-help"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> '
                . _('Check Now') . '</button>' . $layout->htmxSpinner('domainmod-redirect-spinner')
                . '<span id="domainmod-redirect-check-help" class="text-body-secondary small">' . _('Checks the saved address now. Save any changes first.') . '</span></div></div>';
        }
    }

    echo $layout->formSection(_('Redirect'), 'redirect', DomainMOD\RedirectCheck::editFields($form, $new_redirect_on,
        $new_redirect_url, $new_redirect_type, $redirect_drawn_url, $redirect_drawn_type, $redirect_after));

}

ob_start();
if ($new_notes != '') {
    // Opens the notes on their own page, in a new tab
    $subtext = '<a target="_blank" href="notes.php?did=' . $did . '">' . _('View Full Notes')
        . '<i class="bi bi-box-arrow-up-right ms-1" aria-hidden="true"></i></a>';
} else {
    $subtext = '';
}
echo $form->showInputTextarea('new_notes', _('Notes'), $subtext, $unsanitize->text($new_notes), '', '<div class="domainmod-span-all">', '</div>');

echo $layout->formSection(_('Notes'), 'notes', ob_get_clean());

ob_start();
$result = $pdo->query("
    SELECT field_name
    FROM domain_fields
    ORDER BY type_id, `name`")->fetchAll();

if ($result) {

    $count = 0;

    foreach ($result as $row) {

        $field_array[$count] = $row->field_name;
        $count++;

    }

    foreach ($field_array as $field) {

        $result = $pdo->query("
            SELECT df.name, df.field_name, df.type_id, df.description
            FROM domain_fields AS df, custom_field_types AS cft
            WHERE df.type_id = cft.id
              AND df.field_name = '" . $field . "'")->fetchAll();

        foreach ($result as $row) {

            // A save that failed shows what was entered, blank or not, rather than the stored value
            if ($_SERVER['REQUEST_METHOD'] == 'POST') {

                $field_data = $new_custom_fields[$field] ?? '';

            } else {

                $stmt = $pdo->prepare("
                    SELECT " . $row->field_name . "
                    FROM domain_field_data
                    WHERE domain_id = :did");
                $stmt->bindValue('did', $did, PDO::PARAM_INT);
                $stmt->execute();
                $result_data = $stmt->fetch();
                $stmt->closeCursor();
                // A domain without a custom field data row shows the fields blank
                $field_data = $result_data ? $result_data->{$row->field_name} : '';

                // A Date or Time Stamp that was never set shows blank rather than its placeholder date
                if (($row->type_id == "4" || $row->type_id == "5") && DomainMOD\Time::isUnset($field_data)) {

                    $field_data = '';

                }

            }

            if ($row->type_id == "1") { // Check Box

                echo $form->showCheckbox(DomainMOD\CustomField::inputName($row->field_name), '1', $row->name, $row->description, $field_data, '', '');

            } elseif ($row->type_id == "2") { // Text

                echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $field_data, '255', '', '', '', '');

            } elseif ($row->type_id == "3") { // Text Area

                echo $form->showInputTextarea(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $field_data, '', '<div class="domainmod-span-all">', '</div>');

            } elseif ($row->type_id == "4") { // Date

                echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $field_data, '10', '', '', '', '', '', 'ltr');

            } elseif ($row->type_id == "5") { // Time Stamp

                echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $field_data, '19', '', '', '', '', '', 'ltr');

            } elseif ($row->type_id == "6") { // URL

                echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $field_data, '255', '', '', '', '', '', 'ltr');

            }

        }

    }

}

echo $layout->formSection(_('Custom Fields'), 'custom-fields', ob_get_clean());

echo $form->showInputHidden('did', $did);
echo $form->showInputHidden('new_domain', $new_domain);
echo $form->showInputHidden('new_tld', $new_tld);
echo $form->showSubmitButton(_('Save'), '', '');
// Last on the form, so a post PHP cuts short is the one that loses it (see DomainMOD\DomainHostingLinks::MARKER). A
// form with no hosting menu (before the update) ends with its own field, so a Save sent after the update still counts
// as complete.
if ($links_available) {
    echo $form->servicesMarker();
} elseif (isset($legacy_service_pending)) {
    // A refused Save from a form opened before this code keeps its chosen service, so a Save after the update is still
    // checked against it (see above) and never drops it
    echo $form->showInputHidden('new_service_id', (string) $legacy_service_pending);
} else {
    echo $form->showInputHidden('new_services_absent', '1');
}
echo $form->showFormBottom('');

// Check Now's own form (see above), outside the Save form, so it never posts or loses unsaved edits. It answers in place
// into the result part, and carries the redirect revision and restore generation the page was drawn with.
if (!empty($redirect_can_check)) {
    echo '<form method="post" id="domainmod-redirect-check-form" hx-post="edit.php?did=' . $did . '" hx-target="#domainmod-redirect-result" hx-swap="innerHTML" hx-indicator="#domainmod-redirect-spinner" hx-disabled-elt="[form=domainmod-redirect-check-form]" hx-sync="this:drop">'
        . $form->showCsrfField() . $form->showInputHidden('redirect_check_now', '1') . $form->showInputHidden('did', $did)
        . $form->showInputHidden('redirect_revision', (string) $redirect_revision)
        . $form->showInputHidden('generation', (string) DomainMOD\RestoreGeneration::current()) . '</form>';
}

// The domain's subdomains, read-only and outside the form, at the same width as the cards above them
if (DomainMOD\Subdomains::isAvailable($pdo)) {

    /*
     * The domain's subdomains (see DomainMOD\Subdomains): the first Subdomains::CARD_LIMIT by name, each linked to its
     * page with its status, IP address, hosting services, and live SSL certificate, and a link to the rest in the
     * Subdomains list. The Add a Subdomain button carries the restore generation, so a tab left open across a restore
     * can't open the form for another domain with the same id.
     */
    $subdomain_card = new DomainMOD\Subdomains($pdo);
    $subdomain_count = $subdomain_card->countForDomain($did);
    $esc_card = function ($text) {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    };
    ob_start();
    if ($subdomain_count === 0) {
        echo '<p class="domainmod-span-all mb-3">' . _('This domain has no subdomains yet.') . '</p>';
    } else {
        $card_unsanitize = new DomainMOD\Unsanitize(); ?>
        <div class="domainmod-span-all mb-3"><div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('Subdomains'), ENT_QUOTES, 'UTF-8'); ?>">
        <table class="table domainmod-dense-table domainmod-table-start">
            <thead>
            <tr>
                <th scope="col"><?php echo _('Subdomain'); ?></th>
                <th scope="col"><?php echo _('Status'); ?></th>
                <th scope="col"><?php echo _('IP Address'); ?></th>
                <th scope="col"><?php echo _('Hosting Services'); ?></th>
                <th scope="col"><?php echo _('SSL Certificate'); ?></th>
            </tr>
            </thead>
            <tbody><?php
            foreach ($subdomain_card->forDomain($did) as $card_row) {
                $card_services = array_map(function ($service) use ($card_unsanitize, $esc_card) {
                    return $esc_card($card_unsanitize->text($service['name']));
                }, $card_row->services); ?>
                <tr>
                    <td><a href="../subdomains/edit.php?sid=<?php echo (int) $card_row->id; ?>"><?php echo $layout->ltr((string) $card_row->subdomain); ?></a></td>
                    <td><?php echo $esc_card(DomainMOD\Subdomains::statusNames()[(int) $card_row->active] ?? ''); ?></td>
                    <td><?php echo $card_row->ip_name === null ? $esc_card(_('None')) : $esc_card($card_unsanitize->text($card_row->ip_name) . ' (' . $card_row->ip . ')'); ?></td>
                    <td><?php echo $card_services ? implode(', ', $card_services) : $esc_card(_('None')); ?></td>
                    <td><?php echo $card_row->ssl_id === null ? $esc_card(_('None')) : '<a href="../ssl/edit.php?sslcid=' . (int) $card_row->ssl_id . '">' . $esc_card($card_unsanitize->text($card_row->ssl_name)) . '</a>'; ?></td>
                </tr><?php
            } ?>
            </tbody>
        </table>
        </div></div><?php
        if ($subdomain_count > DomainMOD\Subdomains::CARD_LIMIT) {
            echo '<p class="domainmod-span-all mb-3"><a href="../subdomains/?did=' . (int) $did . '&amp;is_active=ALL">' . _('Open these subdomains in the Subdomains list') . '</a></p>';
        }
    }
    if (($_SESSION['s_read_only'] ?? '') != '1' && DomainMOD\RestoreGeneration::current() !== null) {
        echo '<div class="domainmod-span-all mb-3">' . $layout->linkButton('../subdomains/add.php?' . http_build_query(array('did' => $did,
            'gen' => DomainMOD\RestoreGeneration::current())), _('Add a Subdomain'), 'outline-secondary', 'bi-plus-lg') . '</div>';
    }
    // TRANSLATORS: The heading of the card listing a domain's subdomains. %s is how many subdomains it has.
    echo '<div class="domainmod-form">' . $layout->formSection(sprintf(_('Subdomains (%s)'), number_format($subdomain_count)), 'subdomains', ob_get_clean()) . '</div>';

}

// The domain's live DNS and then its Change History, read-only and outside the form, at the same width as the cards above them
echo '<div class="domainmod-form">';
echo DomainMOD\LiveDns::editCard($pdo, $did, ($_SESSION['s_read_only'] ?? '') != '1');
echo DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'domain', $did, (int) ($system->authFlags()['admin'] ?? 0) === 1, false, DomainMOD\DomainRefresh::statusLine($pdo, $did));
echo '</div>';

$dwaccounts = new DomainMOD\DwAccounts();
$dw_has_accounts = $dwaccounts->checkForAccounts($new_domain);

$dwzones = new DomainMOD\DwZones();
$dw_has_zones = $dwzones->checkForZones($new_domain);

if ($dw_has_accounts === 1 || $dw_has_zones === 1) { ?>

    <h2 class="h3 mt-5"><?php echo sprintf(_('Data Warehouse Information for %s'), htmlentities($new_domain, ENT_QUOTES, 'UTF-8')); ?></h2><?php

}

if ($dw_has_accounts === 1) { ?>

    <?php echo $layout->expandableBoxTop(_('Accounts'), '', '', 3); ?><?php

    $stmt = $pdo->prepare("
        SELECT s.id
        FROM dw_accounts AS a, dw_servers AS s
        WHERE a.server_id = s.id
          AND a.domain = :new_domain
        GROUP BY s.id, s.name
        ORDER BY s.name ASC");
    $stmt->bindValue('new_domain', $new_domain, PDO::PARAM_STR);
    $stmt->execute();
    $result = $stmt->fetchAll();

    // The account's figures in their own columns, without the Domain column (this page is about the domain), and the
    // rest in Responsive's details row (DwDisplay::accountColumns())
    $dwdisplay = new DomainMOD\DwDisplay(); ?>

<table id="<?php echo $slug; ?>-account" class="<?php echo $datatable_class; ?>">
    <thead>
    <tr>
        <th><span class="visually-hidden"><?php echo _('Details'); ?></span></th>
        <?php echo implode('', DomainMOD\DwDisplay::accountHeaderCells(false)); ?>
    </tr>
    </thead>
    <tbody><?php

    foreach ($result as $row) {

        foreach ($dwdisplay->getAccount($row->id, $new_domain) as $account) { ?>

        <tr>
        <td></td>
        <?php echo implode('', DomainMOD\DwDisplay::accountCells($account, false)); ?>
        </tr><?php

        }

    } ?>

    </tbody>
    </table>
    <?php echo $layout->expandableBoxBottom(); ?><?php

}

if ($dw_has_zones === 1) { ?>

    <?php echo $layout->expandableBoxTop(_('DNS Zones & Records'), '', '', 3); ?><?php

    $stmt = $pdo->prepare("
        SELECT z.id AS zone_id, s.name
        FROM dw_dns_zones AS z, dw_servers AS s
        WHERE z.server_id = s.id
          AND z.domain = :new_domain
        ORDER BY s.name, z.zonefile, z.domain");
    $stmt->bindValue('new_domain', $new_domain, PDO::PARAM_STR);
    $stmt->execute();
    $result = $stmt->fetchAll();

    $dwdisplay = new DomainMOD\DwDisplay(); ?>

<table id="<?php echo $slug; ?>-zone" class="<?php echo $datatable_class; ?>">
    <thead>
    <tr>
        <th><span class="visually-hidden"><?php echo _('Details'); ?></span></th>
        <th><?php echo _('Server'); ?></th>
        <th><?php echo _('Records'); ?></th>
    </tr>
    </thead>
    <tbody><?php

    foreach ($result as $row) { ?>

        <tr>
        <td></td>
        <td><?php echo $row->name; ?></td>
        <td><?php echo $dwdisplay->records($row->zone_id); ?></td>
        </tr><?php

    } ?>

    </tbody>
    </table>
    <?php echo $layout->expandableBoxBottom(); ?><?php
}

// TRANSLATORS: The first %s is the domain's name, and the second is the app's name, DomainMOD.
// The confirmation says how many subdomains go with the domain
$delete_subdomain_count = DomainMOD\Subdomains::isAvailable($pdo) ? (new DomainMOD\Subdomains($pdo))->countForDomain($did) : 0;
$layout->dangerZone(_('Domain'), $new_domain, 'edit.php?did=' . $did, _('Delete this domain'), sprintf(_('This removes %s and its details from %s. Any linked SSL certificates are kept without a domain. Deleting the domain can\'t be undone.'), '<strong>' . $layout->ltr(html_entity_decode($new_domain, ENT_QUOTES, 'UTF-8')) . '</strong>', SOFTWARE_TITLE)
    . ($delete_subdomain_count > 0 ? ' ' . sprintf(ngettext('Its %s subdomain is deleted with it.', 'Its %s subdomains are deleted with it.', $delete_subdomain_count), number_format($delete_subdomain_count)) : ''));
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<?php require_once DIR_INC . '/layout/date-picker-footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/domain-refresh.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/hosting-service-ip.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/redirect-section.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/for-sale-section.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/ledger-sale.js'); ?>"></script>
</body>
</html>
