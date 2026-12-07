<?php
/**
 * /domains/add.php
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
$log = new DomainMOD\Log('/domains/add.php');
$maint = new DomainMOD\Maintenance();
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

$timestamp = $time->stamp();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/domains-add.inc.php';

$system->authCheck();
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');
$pdo = $deeb->cnxx;

$new_domain = isset($_POST['new_domain']) && is_string($_POST['new_domain'])
    ? $sanitize->text(DomainMOD\Domain::normalizeOrKeep($_POST['new_domain'])) : '';
$new_expiry_date = is_string($_POST['datepick'] ?? null) ? $_POST['datepick'] : '';
$new_function = isset($_POST['new_function']) ? $sanitize->text($_POST['new_function']) : '';
$new_cat_id = (int) ($_POST['new_cat_id'] ?? 0);
$new_dns_id = (int) ($_POST['new_dns_id'] ?? 0);
$new_ip_id = (int) ($_POST['new_ip_id'] ?? 0);
// The domain's hosting services, once the 5.0.0 update has added hosting links (see DomainMOD\DomainHostingLinks): a
// sorted list of ids, or null when the post isn't a list of whole numbers (refused below). Before the update the form
// has no hosting menu, and nothing posted is written.
$links_available = DomainMOD\DomainHostingLinks::isAvailable($pdo);
$new_service_ids = $links_available ? DomainMOD\DomainHostingLinks::postedIds($_POST[DomainMOD\DomainHostingLinks::FIELD] ?? null) : array();
// A post without the form's last field, the marker, is a form opened before the update (it sends the old
// new_service_id) or one PHP cut short: nothing is created, and the form shows again, with the old choice chosen
$services_refused = false;
// A form drawn by this code before the update has no hosting menu and ends with new_services_absent instead, and is
// complete (with no services)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $links_available && !isset($_POST[DomainMOD\DomainHostingLinks::MARKER])
    && !isset($_POST['new_services_absent'])) {
    $services_refused = true;
    $old_service_id = DomainMOD\Hosting::postedInt($_POST['new_service_id'] ?? '0', 0);
    $new_service_ids = $old_service_id > 0 ? array($old_service_id) : array();
    if ($old_service_id > 0) {
        $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\DomainHostingLinks::checkServicesMessage());
    } else {
        $_SESSION['s_message_danger'] .= DomainMOD\DomainHostingLinks::incompleteMessage() . '<BR>';
    }
}
$services_valid = !$services_refused && $new_service_ids !== null && count($new_service_ids) <= DomainMOD\DomainHostingLinks::MAX_SERVICES;
// Before the update, a form from before this code that chose a service is refused, not saved without it
if ($_SERVER['REQUEST_METHOD'] == 'POST' && DomainMOD\DomainHostingLinks::legacyChoiceRefused($links_available, $_POST)) {
    $services_valid = false;
    $_SESSION['s_message_danger'] .= DomainMOD\DomainHostingLinks::legacyChoiceMessage() . '<BR>';
}
$new_account_id = (int) ($_POST['new_account_id'] ?? 0);
$new_autorenew = (int) ($_POST['new_autorenew'] ?? 0);
$new_privacy = (int) ($_POST['new_privacy'] ?? 0);
$new_active = (int) ($_POST['new_active'] ?? 0);
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';
// The domain's redirect (DomainMOD\RedirectCheck), once the 5.01.0 database update has added its columns, only from a
// form drawn with the Redirect section (one opened before the update adds the domain with no redirect)
$redirect_available = DomainMOD\DomainHealth::isAvailable($pdo);
$redirect_shown = $redirect_available && isset($_POST[DomainMOD\RedirectCheck::MARKER]);
$new_redirect_on = (int) ($_POST['new_redirect_on'] ?? 0) === 1 ? 1 : 0;
$new_redirect_url = is_string($_POST['new_redirect_url'] ?? null) ? $_POST['new_redirect_url'] : '';
$new_redirect_type = DomainMOD\RedirectCheck::postedType($_POST['new_redirect_type'] ?? null);
$redirect_valid = true;
$redirect_save = array('', DomainMOD\RedirectCheck::TYPE_ANY);
if ($redirect_shown) {
    list($redirect_error, $redirect_save_url, $redirect_save_type) = DomainMOD\RedirectCheck::postedSettings($_POST,
        html_entity_decode($new_domain, ENT_QUOTES, 'UTF-8'));
    $redirect_save = array($redirect_save_url, $redirect_save_url === '' ? DomainMOD\RedirectCheck::TYPE_ANY : $redirect_save_type);
    if ($redirect_error !== '') {
        $redirect_valid = false;
        $form->addFieldError('new_redirect_url', DomainMOD\RedirectCheck::targetErrorMessage($redirect_error));
    }
}

/*
 * The For Sale section (DomainMOD\DomainInvesting), once the 5.01.0 database update has added its columns, only from a
 * form drawn with the section (one opened before the update adds the domain not for sale). The form carries the restore
 * generation it was drawn under, so a form drawn before a restore never lists the domain on another marketplace.
 */
$investing_available = DomainMOD\DomainInvesting::isAvailable($pdo);
$for_sale_shown = $investing_available && isset($_POST[DomainMOD\DomainInvesting::MARKER]);
$marketplaces = $investing_available ? DomainMOD\DomainInvesting::marketplaces($pdo) : array();
$sale_currencies = $investing_available ? DomainMOD\DomainInvesting::currencies($pdo) : array();
$for_sale_state = $for_sale_shown ? DomainMOD\DomainInvesting::postedState($_POST) : array('on' => 0, 'asking' => '',
    'min' => '', 'currency_id' => $investing_available ? DomainMOD\DomainInvesting::currencyId($pdo, $_SESSION['s_default_currency'] ?? '') : 0,
    'listings' => array());
$for_sale_valid = true;
$for_sale_save = array('0.00', '0.00', 0, array());

/*
 * The Purchase block (Profit and Loss, see DomainMOD\DomainLedger::purchaseBlockHtml()), once the 5.01.0 database update
 * is done: only a post with "Record a Purchase" ticked records one. The Purchase is worked out in full (its amount,
 * currency, and booked amount) before the domain is inserted, and written with it in the add's one transaction.
 */
$ledger_available = DomainMOD\DomainLedger::isAvailable($pdo);
$purchase_booked_currency = $ledger_available ? DomainMOD\DomainLedger::defaultCurrency($pdo, $_SESSION['s_user_id'] ?? 0) : array(0, '');
$purchase_state = $ledger_available && $_SERVER['REQUEST_METHOD'] == 'POST' ? DomainMOD\DomainLedger::purchaseState($_POST)
    : array('on' => false, 'method' => (string) DomainMOD\DomainLedger::METHOD_HAND, 'date' => $time->userToday(), 'years' => '1',
        'marketplace_id' => '0', 'use_fee' => true, 'amount' => '', 'currency_id' => (string) $purchase_booked_currency[0],
        'booked' => '', 'drawn' => '', 'booked_currency_id' => (string) $purchase_booked_currency[0]);
$purchase_valid = true;
$purchase_values = null;
$purchase_resolved = null;
$purchase_booked = '';
$purchase_resolved_text = '';
$purchase_note = '';

/*
 * Adding a domain from the Watch List (watch=ID, from a watched domain's "I own this now"): the entry is read by its id,
 * and its domain, known expiry date, and notes fill in the form when it's first shown. The id travels in a hidden field,
 * and an add of that entry's own domain is recorded with the Watch List as its source. Nothing is archived from the link
 * alone: the Watch List archives the entry once the domain is live here. While the Watch List is turned off in System
 * Settings, the link is ignored.
 */
$watch_id = (int) ($_POST['watch'] ?? ($_GET['watch'] ?? 0));
$watch_entry = null;
if ($watch_id > 0 && DomainMOD\WatchList::isEnabled()) {
    $watch_entry = (new DomainMOD\WatchCheck($pdo))->entry($watch_id);
    if ($watch_entry && $_SERVER['REQUEST_METHOD'] != 'POST') {
        $new_domain = $watch_entry['domain'];
        if (!DomainMOD\Time::isUnset($watch_entry['expiry_date'])) $new_expiry_date = $watch_entry['expiry_date'];
        $new_notes = $watch_entry['notes'];
    }
}

// Custom Fields. Their values are kept in their own array, keyed by field name, so a field named like one of the
// settings above (such as notes) can't overwrite it (see DomainMOD\CustomField::inputName()).
$custom_field = new DomainMOD\CustomField();
$custom_field_types = $custom_field->getFieldTypes('domain_fields');
$new_custom_fields = DomainMOD\CustomField::postedValues(array_keys($custom_field_types), $_POST);

/*
 * Subdomains (from the 5.0.0 update, see DomainMOD\Subdomains): a name stored as a subdomain is refused, and a name
 * under a stored domain is shown again with a notice offering to add it as a subdomain instead, or as a domain anyway
 * (confirm_domain), since some names under another stored name really are registered. The check and the insert hold the
 * hostname lock, so a subdomain with the same name can't be saved in between.
 */
$subdomains_on = DomainMOD\Subdomains::isAvailable($pdo);
$hostname_locked = false;
$confirm_domain = ($_POST['confirm_domain'] ?? '') === '1';
$subdomain_notice = null;

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $date = new DomainMOD\Date();
    $domain = new DomainMOD\Domain();

    // A custom Date or Time Stamp that isn't a real date or time is marked under its field, and nothing is saved
    $custom_fields_valid = DomainMOD\CustomField::markInvalidValues($form, $custom_field_types, $new_custom_fields);

    // The For Sale section's values, checked, and refused as a whole when the form was drawn before a restore
    if ($for_sale_shown) {
        if (!DomainMOD\DomainInvesting::generationHolds($_POST['new_for_sale_generation'] ?? '')) {
            $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
            $for_sale_valid = false;
            // The posted marketplace and currency ids may name others now, so the form is drawn again without them
            $for_sale_state['listings'] = array();
            $for_sale_state['currency_id'] = 0;
            // and so may the Purchase's
            if ($ledger_available) {
                $purchase_state['marketplace_id'] = '0';
                $purchase_state['currency_id'] = '';
                $purchase_state['booked_currency_id'] = '';
                $purchase_state['booked'] = '';
                // and the amount, which was typed in the currency it can't keep, so it's typed again with one chosen
                $purchase_state['amount'] = '';
            }
        } else {
            $for_sale_save = DomainMOD\DomainInvesting::checkedState($form, $for_sale_state, $marketplaces,
                array_column($sale_currencies, 'id'));
            $for_sale_valid = $for_sale_save !== null;
        }
    }

    // A Purchase asked for on a form drawn while Profit and Loss was there, which has gone since (its table needs repair),
    // refuses the add rather than adding the domain without it
    if (!$ledger_available && (int) ($_POST[DomainMOD\DomainLedger::PURCHASE_TICK] ?? 0) === 1) {
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . DomainMOD\DomainLedger::unavailableMessage($pdo) . '<BR>';
        $purchase_valid = false;
    }

    // The Purchase block's values, checked, priced, and booked before anything is locked (section 6.3 of the plan)
    if ($ledger_available && $purchase_state['on']) {
        $purchase_values = DomainMOD\DomainLedger::purchaseChecked($form, $purchase_state, $time->userToday(),
            array_column($sale_currencies, 'id'), array_keys($marketplaces));
        $purchase_valid = $purchase_values !== null;
        if ($purchase_valid && $purchase_values['use_fee']) {
            $stmt = $pdo->prepare("
                SELECT registrar_id
                FROM registrar_accounts
                WHERE id = :new_account_id");
            $stmt->bindValue('new_account_id', $new_account_id, PDO::PARAM_INT);
            $stmt->execute();
            $purchase_registrar_id = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
            $purchase_resolved = $purchase_registrar_id === 0 ? null : DomainMOD\DomainLedger::purchaseFee($pdo, $purchase_registrar_id,
                $domain->getTld($new_domain), $new_privacy, $purchase_values['years']);
            if ($purchase_resolved === null) {
                $form->addFieldError('new_purchase_use_fee', DomainMOD\DomainLedger::noPurchaseFeeMessage());
                $purchase_valid = false;
            }
        } elseif ($purchase_valid) {
            $purchase_resolved = array($purchase_values['amount'], $purchase_values['currency_id'],
                DomainMOD\DomainLedger::currencyCode($pdo, $purchase_values['currency_id']), 0);
        }
        if ($purchase_resolved !== null) {
            // A booked amount typed after an error counts only for the amount it was shown beside
            $purchase_drawn = DomainMOD\DomainLedger::purchaseDrawn($purchase_resolved[0], $purchase_resolved[1], $purchase_booked_currency[0]);
            $purchase_same = $purchase_resolved[1] === (int) $purchase_booked_currency[0];
            $purchase_resolved_text = $purchase_resolved[0] . ' ' . $purchase_resolved[2];
            $purchase_ignored = false; // whether a typed booked amount was cleared for a purchase in the user's own currency
            // A booked amount typed while another default currency was shown is cleared (as the Sale block does)
            if ($purchase_state['booked'] !== '' && $purchase_state['booked_currency_id'] !== (string) $purchase_booked_currency[0]) {
                $purchase_state['booked'] = '';
                if (!$purchase_same) {
                    $form->addFieldError('new_purchase_booked', DomainMOD\DomainLedger::bookedRelabelledMessage());
                    $purchase_valid = false;
                }
                if ($purchase_same) $purchase_ignored = true;
                $purchase_values['booked'] = $purchase_values['booked_error'] = '';
            }
            $purchase_state['booked_currency_id'] = (string) $purchase_booked_currency[0];
            if ($purchase_state['booked'] !== '' && $purchase_state['drawn'] !== '' && $purchase_state['drawn'] !== $purchase_drawn) {
                $purchase_state['booked'] = '';
                if (!$purchase_same) {
                    $form->addFieldError('new_purchase_booked', DomainMOD\DomainLedger::bookedClearedMessage());
                    $purchase_valid = false;
                }
                if ($purchase_same) $purchase_ignored = true;
                $purchase_values['booked'] = $purchase_values['booked_error'] = '';
            }
            $purchase_state['drawn'] = $purchase_drawn;
            if (!$purchase_same && $purchase_values['booked_error'] !== '') {
                $form->addFieldError('new_purchase_booked', $purchase_values['booked_error']);
                $purchase_valid = false;
            }
            if ($purchase_valid) {
                if ($purchase_same) {
                    $purchase_booked = $purchase_resolved[0];
                    if ($purchase_values['booked'] !== '' || $purchase_values['booked_error'] !== '' || $purchase_ignored) {
                        $purchase_note = _('The booked amount was ignored, since the purchase is in your own currency.');
                    }
                } elseif ($purchase_values['booked'] !== '') {
                    $purchase_booked = $purchase_values['booked'];
                } else {
                    $purchase_booked = DomainMOD\DomainLedger::bookedFromRate($pdo, $purchase_resolved[0],
                        DomainMOD\DomainLedger::fetchRate($purchase_resolved[2], $purchase_booked_currency[1])) ?? '';
                    if ($purchase_booked === '') {
                        $form->addFieldError('new_purchase_booked', DomainMOD\DomainLedger::noRateMessage($purchase_booked_currency[1]));
                        $purchase_valid = false;
                    }
                }
            }
        } else {
            // Without a resolved amount, a typed booked amount is cleared (section 6.3 of the plan), so it can't be booked
            // against an amount it wasn't typed for
            $purchase_state['booked'] = '';
            $purchase_state['drawn'] = '';
            $purchase_state['booked_currency_id'] = (string) $purchase_booked_currency[0];
        }
    }

    if ($date->checkDateFormat($new_expiry_date) && $domain->checkFormat($new_domain) && $new_cat_id !== 0 &&
        $new_dns_id !== 0 && $new_ip_id !== 0 && $services_valid && $new_account_id !== 0 && $custom_fields_valid && $redirect_valid
        && $for_sale_valid && $purchase_valid) {

        $stmt = $pdo->prepare("
            SELECT domain
            FROM domains
            WHERE domain = :new_domain
            LIMIT 1");
        $stmt->bindValue('new_domain', $new_domain, PDO::PARAM_STR);
        $stmt->execute();
        $result = $stmt->fetchColumn();

        if ($result) {

            $_SESSION['s_message_danger'] .= sprintf(_('This domain is already in %s.'), SOFTWARE_TITLE) . '<BR>';

        } elseif ($subdomains_on && !($hostname_locked = DomainMOD\Subdomains::lockHostnames($pdo))) {

            $_SESSION['s_message_danger'] .= DomainMOD\Subdomains::busyMessage() . '<BR>';

        } elseif ($subdomains_on && ($stored_subdomains = DomainMOD\Subdomains::storedNames($pdo, array($new_domain)))) {

            $_SESSION['s_message_danger'] .= sprintf(_('%1$s is already in %2$s as a subdomain.'), '<a href="../subdomains/edit.php?sid='
                . (int) reset($stored_subdomains) . '">' . $layout->ltr($unsanitize->text($new_domain)) . '</a>', SOFTWARE_TITLE) . '<BR>';

        } elseif ($subdomains_on && !$confirm_domain && ($subdomain_notice = DomainMOD\Subdomains::bestParent($pdo, $new_domain))) {

            // Shown again with the notice (below), and nothing saved

        } elseif ($new_service_ids && !DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {

            // A domain added with hosting services holds the hosting lock, taken before the transaction, so a service
            // can't be deleted or cancelled between its check and the insert (see DomainMOD\Hosting)
            $_SESSION['s_message_danger'] .= DomainMOD\Hosting::busyMessage() . '<BR>';

        } else {

            try {

                // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                $pdo->beginTransaction();

                // Every hosting service must still exist and not be cancelled. Nothing is saved, and the form shows again
                // with the services marked, when one isn't.
                $service_errors = DomainMOD\Hosting::servicesErrors($pdo, $new_service_ids);
                if ($service_errors) {
                    $pdo->rollback();
                    throw new DomainMOD\HostingServiceRefused(reset($service_errors));
                }

                // The add is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory), with the
                // Watch List as its source when it's that watched domain's own name
                $from_watch = $watch_entry && (string) $watch_entry['domain'] === (string) $new_domain;
                $history_op = (new DomainMOD\ChangeHistory($pdo))->start($from_watch ? DomainMOD\ChangeHistory::SOURCE_WATCH_LIST
                    : DomainMOD\ChangeHistory::SOURCE_USER, $_SESSION['s_user_id'], $from_watch ? 'watch_move' : '');

                $tld = $domain->getTld($new_domain);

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
                    header("Location: add.php");
                    exit;

                }

                $new_registrar_id = $result->registrar_id;
                $new_owner_id = $result->owner_id;

                // The domains whose cost updateDomainFee() recalculates with this one's, locked before the insert
                $fee_peers = $maint->captureFeePeers($history_op, $new_registrar_id, $tld);

                // The domain may have been added (by hand or by an import) since the check above. This recheck runs
                // under the fee lock every add takes (captureFeePeers()), as a locking read, so two adds of one name
                // can't both insert it.
                if ($domain->checkDomainExistence($new_domain)) {

                    if ($pdo->InTransaction()) $pdo->rollback();
                    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . sprintf(_('This domain is already in %s.'), SOFTWARE_TITLE) . '<BR>';
                    header("Location: add.php");
                    exit;

                }

                /*
                 * The registration fee option, priced again under the fee lock: the account's registrar and owner are read
                 * again as a locking read (an account moved meanwhile refuses the add, or adds it under the new owner), and
                 * a fee that changed meanwhile sends the form back with the new figure, so nothing is saved that wasn't shown
                 */
                if ($purchase_values !== null && $purchase_values['use_fee']) {
                    $stmt = $pdo->prepare("
                        SELECT registrar_id, owner_id
                        FROM registrar_accounts
                        WHERE id = :new_account_id
                        LOCK IN SHARE MODE");
                    $stmt->bindValue('new_account_id', $new_account_id, PDO::PARAM_INT);
                    $stmt->execute();
                    $purchase_account = $stmt->fetch(PDO::FETCH_ASSOC);
                    $stmt->closeCursor();
                    if ($purchase_account === false || (int) $purchase_account['registrar_id'] !== $purchase_resolved[3]
                        || (int) $purchase_account['registrar_id'] !== (int) $new_registrar_id) {
                        // The form comes back quoting the fee of the registrar the account is under now (or none)
                        $purchase_moved = $purchase_account === false ? null : DomainMOD\DomainLedger::purchaseFee($pdo,
                            (int) $purchase_account['registrar_id'], $tld, $new_privacy, $purchase_values['years']);
                        $pdo->rollback();
                        $purchase_state['booked'] = '';
                        $purchase_state['drawn'] = $purchase_moved === null ? '' : DomainMOD\DomainLedger::purchaseDrawn($purchase_moved[0], $purchase_moved[1], $purchase_booked_currency[0]);
                        $purchase_resolved_text = $purchase_moved === null ? '' : $purchase_moved[0] . ' ' . $purchase_moved[2];
                        throw new DomainMOD\PurchaseRefused(DomainMOD\DomainLedger::registrarMovedMessage());
                    }
                    $new_owner_id = (int) $purchase_account['owner_id'];
                    $purchase_again = DomainMOD\DomainLedger::purchaseFee($pdo, $purchase_resolved[3], $tld, $new_privacy, $purchase_values['years']);
                    if ($purchase_again === null || $purchase_again[0] !== $purchase_resolved[0] || $purchase_again[1] !== $purchase_resolved[1]) {
                        $pdo->rollback();
                        $purchase_state['booked'] = '';
                        $purchase_state['drawn'] = $purchase_again === null ? '' : DomainMOD\DomainLedger::purchaseDrawn($purchase_again[0], $purchase_again[1], $purchase_booked_currency[0]);
                        $purchase_resolved_text = $purchase_again === null ? '' : $purchase_again[0] . ' ' . $purchase_again[2];
                        throw new DomainMOD\PurchaseRefused($purchase_again === null ? DomainMOD\DomainLedger::noPurchaseFeeMessage()
                            : DomainMOD\DomainLedger::purchaseFeeChangedMessage());
                    }
                }

                // The fee for the registrar and TLD by the shared rules (see DomainMOD\FeeAssign::itemFee()), or none, with
                // the cost worked out from the same fee row
                list($new_fee_id, $new_total_cost) = DomainMOD\FeeAssign::itemFee($pdo, 'domain',
                    array('registrar_id' => (int) $new_registrar_id, 'tld' => (string) $tld), 0, $new_privacy);

                // Before the update, the old hosting_id column is still there, and is written as 0 so it doesn't take its
                // old default of 1 (a real provider on some installs). A stopped upgrade that has dropped it writes the
                // domain as the update does (see Hosting::legacyDomainColumn()). A domain's hosting services are link
                // rows, written below (on a 4.27.0 database, service_id keeps its default of 0).
                if (!DomainMOD\Hosting::legacyDomainColumn($pdo)) {
                    $stmt = $pdo->prepare("
                        INSERT INTO domains
                        (owner_id, registrar_id, account_id, domain, tld, expiry_date, cat_id, dns_id, ip_id,
                         fee_id, total_cost, `function`, notes, autorenew, privacy, created_by,
                         active, " . DomainMOD\DomainLedger::insertColumns($pdo) . "insert_time)
                        VALUES
                        (:new_owner_id, :new_registrar_id, :new_account_id, :new_domain, :tld, :new_expiry_date, :new_cat_id,
                         :new_dns_id, :new_ip_id, :new_fee_id, :new_total_cost, :new_function, :new_notes,
                         :new_autorenew, :new_privacy, :user_id, :new_active, " . DomainMOD\DomainLedger::insertValues($pdo) . ":timestamp)");
                } else {
                    // Legacy: domains.hosting_id before 4.27.0
                    $stmt = $pdo->prepare("
                        INSERT INTO domains
                        (owner_id, registrar_id, account_id, domain, tld, expiry_date, cat_id, dns_id, ip_id,
                         hosting_id, fee_id, total_cost, `function`, notes, autorenew, privacy, created_by,
                         active, " . DomainMOD\DomainLedger::insertColumns($pdo) . "insert_time)
                        VALUES
                        (:new_owner_id, :new_registrar_id, :new_account_id, :new_domain, :tld, :new_expiry_date, :new_cat_id,
                         :new_dns_id, :new_ip_id, 0, :new_fee_id, :new_total_cost, :new_function, :new_notes,
                         :new_autorenew, :new_privacy, :user_id, :new_active, " . DomainMOD\DomainLedger::insertValues($pdo) . ":timestamp)");
                }
                $stmt->bindValue('new_owner_id', $new_owner_id, PDO::PARAM_INT);
                $stmt->bindValue('new_registrar_id', $new_registrar_id, PDO::PARAM_INT);
                $stmt->bindValue('new_account_id', $new_account_id, PDO::PARAM_INT);
                $stmt->bindValue('new_domain', $new_domain, PDO::PARAM_STR);
                $stmt->bindValue('tld', $tld, PDO::PARAM_STR);
                $stmt->bindValue('new_expiry_date', $new_expiry_date, PDO::PARAM_STR);
                $stmt->bindValue('new_cat_id', $new_cat_id, PDO::PARAM_INT);
                $stmt->bindValue('new_dns_id', $new_dns_id, PDO::PARAM_INT);
                $stmt->bindValue('new_ip_id', $new_ip_id, PDO::PARAM_INT);
                $stmt->bindValue('new_fee_id', $new_fee_id, PDO::PARAM_INT);
                $stmt->bindValue('new_total_cost', strval($new_total_cost), PDO::PARAM_STR);
                $stmt->bindValue('new_function', $new_function, PDO::PARAM_STR);
                $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                $stmt->bindValue('new_autorenew', $new_autorenew, PDO::PARAM_INT);
                $stmt->bindValue('new_privacy', $new_privacy, PDO::PARAM_INT);
                $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
                $stmt->bindValue('new_active', $new_active, PDO::PARAM_INT);
                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                DomainMOD\DomainLedger::bindInsert($stmt, $time->userToday(), $pdo);
                $stmt->execute();

                $temp_domain_id = $pdo->lastInsertId('id');

                // The redirect settings (see above), before the create row's snapshot is read, so it lists them
                if ($redirect_save[0] !== '') {
                    $stmt = $pdo->prepare("
                        UPDATE domains
                        SET redirect_url = :redirect_url,
                            redirect_type = :redirect_type
                        WHERE id = :domain_id");
                    $stmt->bindValue('redirect_url', $redirect_save[0], PDO::PARAM_STR);
                    $stmt->bindValue('redirect_type', $redirect_save[1], PDO::PARAM_INT);
                    $stmt->bindValue('domain_id', (int) $temp_domain_id, PDO::PARAM_INT);
                    $stmt->execute();
                }

                /*
                 * The for-sale details, before the create row's snapshot is read, so it lists them. A domain added as Sold
                 * or Expired is never for sale (the message says so). Every marketplace it's listed on is locked first, so
                 * none can be deleted meanwhile, and one that's gone refuses the add.
                 */
                $for_sale_listings = array();
                if ($for_sale_shown) {
                    $for_sale_on = DomainMOD\DomainInvesting::isClosedStatus($new_active) ? 0 : $for_sale_state['on'];
                    $for_sale_listings = $for_sale_save[3];
                    if (count(DomainMOD\DomainInvesting::lockMarketplaces($pdo, array_keys($for_sale_listings))) !== count($for_sale_listings)) {
                        $pdo->rollback();
                        throw new DomainMOD\ListingsChanged(DomainMOD\DomainInvesting::marketplaceGoneMessage());
                    }
                    $stmt = $pdo->prepare("
                        UPDATE domains
                        SET for_sale = :for_sale,
                            asking_price = :asking_price,
                            min_offer = :min_offer,
                            sale_currency_id = :sale_currency_id,
                            for_sale_date = :for_sale_date
                        WHERE id = :domain_id");
                    $stmt->bindValue('for_sale', $for_sale_on, PDO::PARAM_INT);
                    $stmt->bindValue('asking_price', $for_sale_save[0], PDO::PARAM_STR);
                    $stmt->bindValue('min_offer', $for_sale_save[1], PDO::PARAM_STR);
                    $stmt->bindValue('sale_currency_id', $for_sale_save[2], PDO::PARAM_INT);
                    $stmt->bindValue('for_sale_date', $for_sale_on === 1 ? $time->userToday() : DomainMOD\DomainInvesting::NOT_SET, PDO::PARAM_STR);
                    $stmt->bindValue('domain_id', (int) $temp_domain_id, PDO::PARAM_INT);
                    $stmt->execute();
                    if ($for_sale_listings) {
                        DomainMOD\DomainInvesting::writeListings($pdo, (int) $temp_domain_id, array(), $for_sale_listings, $timestamp);
                    }
                    if ($for_sale_on !== $for_sale_state['on']) {
                        $_SESSION['s_message_warning'] .= _("A domain that's Sold or Expired is saved as not for sale.") . '<BR>';
                    }
                }

                $history_op->created('domain', $temp_domain_id);

                // The Purchase row (worked out above), in the same transaction and Change History action, with its
                // marketplace locked so it can't be deleted before the commit
                if ($purchase_values !== null) {
                    if ((int) $purchase_values['marketplace_id'] !== 0 && !isset(DomainMOD\DomainInvesting::lockMarketplaces($pdo,
                            array((int) $purchase_values['marketplace_id']))[(int) $purchase_values['marketplace_id']])) {
                        $pdo->rollback();
                        throw new DomainMOD\PurchaseRefused(DomainMOD\DomainInvesting::marketplaceGoneMessage());
                    }
                    DomainMOD\DomainLedger::book($pdo, $history_op, (int) $temp_domain_id, array('type' => DomainMOD\DomainLedger::TYPE_PURCHASE,
                        'date' => $purchase_values['date'], 'amount' => $purchase_resolved[0], 'currency_id' => $purchase_resolved[1],
                        'booked_amount' => $purchase_booked, 'booked_currency_id' => $purchase_booked_currency[0],
                        'years' => $purchase_values['method'] === DomainMOD\DomainLedger::METHOD_HAND ? $purchase_values['years'] : 0,
                        'method' => $purchase_values['method'], 'marketplace_id' => $purchase_values['marketplace_id'],
                        'source' => $purchase_values['use_fee'] ? DomainMOD\DomainLedger::SOURCE_AT_FEE : DomainMOD\DomainLedger::SOURCE_ENTERED),
                        $_SESSION['s_user_id'], $timestamp);
                }

                // The domain's hosting services (its create row's snapshot lists them)
                if ($new_service_ids) {
                    (new DomainMOD\DomainHostingLinks($pdo))->set($temp_domain_id, $new_service_ids, array(), $timestamp);
                }

                $stmt = $pdo->prepare("
                    INSERT INTO domain_field_data
                    (domain_id, insert_time)
                    VALUES
                    (:temp_domain_id, :timestamp)");
                $stmt->bindValue('temp_domain_id', $temp_domain_id, PDO::PARAM_INT);
                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                $stmt->execute();

                $result = $pdo->query("
                    SELECT field_name
                    FROM domain_fields
                    ORDER BY `name`
                    LOCK IN SHARE MODE")->fetchAll();

                if ($result) {

                    $field_array = array();

                    foreach ($result as $row) {

                        $field_array[] = $row->field_name;

                    }

                    foreach ($field_array as $field) {

                        $stmt = $pdo->prepare("
                            UPDATE domain_field_data
                            SET `" . $field . "` = :full_field
                            WHERE domain_id = :temp_domain_id");
                        $stmt->bindValue('full_field', $new_custom_fields[$field] ?? '', PDO::PARAM_STR);
                        $stmt->bindValue('temp_domain_id', $temp_domain_id, PDO::PARAM_INT);
                        $stmt->execute();

                    }

                }

                $maint->updateDomainFee($temp_domain_id, $fee_peers);

                $queryB = new DomainMOD\QueryBuild();
                $sql = $queryB->missingFees('domains');
                $_SESSION['s_missing_domain_fees'] = $system->checkForRows($sql);

                $maint->updateSegments();

                $system->checkExistingAssets();

                $history_op->finish();

                if ($pdo->InTransaction()) $pdo->commit();

                // The domain links to its edit page, and the form stays here for the next domain
                $_SESSION['s_message_success'] .= sprintf(_('Domain %s added'), '<a href="edit.php?did=' . $temp_domain_id . '">' . $layout->ltr($unsanitize->text($new_domain)) . '</a>') . '<BR>';
                if ($purchase_values !== null) {
                    $purchase_message = $purchase_resolved[1] === (int) $purchase_booked_currency[0]
                        /* TRANSLATORS: %s is an amount with its currency code, such as 15.00 EUR. */
                        ? sprintf(_('Purchase recorded: %s.'), $purchase_resolved[0] . ' ' . $purchase_resolved[2])
                        /* TRANSLATORS: %1$s is the amount paid and %2$s what it was booked as, each with its currency code, such as 15.00 EUR and 17.10 USD. */
                        : sprintf(_('Purchase recorded: %1$s, booked as %2$s.'), $purchase_resolved[0] . ' ' . $purchase_resolved[2],
                            $purchase_booked . ' ' . $purchase_booked_currency[1]);
                    $_SESSION['s_message_success'] .= htmlspecialchars($purchase_message, ENT_QUOTES, 'UTF-8') . '<BR>';
                    if ($purchase_note !== '') $_SESSION['s_message_success'] .= htmlspecialchars($purchase_note, ENT_QUOTES, 'UTF-8') . '<BR>';
                }

                // A domain added without a fee can't be costed, so the add says so (DomainMOD\FeeStatus)
                $fee_status = new DomainMOD\FeeStatus();
                $fee_row = $fee_status->domainFee($temp_domain_id);
                if ($fee_row && !$fee_status->hasFee($fee_row)) $_SESSION['s_message_warning'] .= $fee_status->domainWarning($fee_row, true) . '<BR>';

            } catch (DomainMOD\HostingServiceRefused $e) {

                $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, $e->getMessage());

            } catch (DomainMOD\PurchaseRefused $e) {

                // Nothing was saved: the form shows again, with the message under the Purchase block
                $form->addFieldError('new_purchase_booked', $e->getMessage());

            } catch (DomainMOD\ListingsChanged $e) {

                // A marketplace was deleted while the form was open: the form shows again with the current list
                $marketplaces = DomainMOD\DomainInvesting::marketplaces($pdo);
                $for_sale_state['listings'] = array_intersect_key($for_sale_state['listings'], $marketplaces);
                $form->addFieldError('new_listed', $e->getMessage());

            } catch (Exception $e) {

                if ($pdo->InTransaction()) $pdo->rollback();

                // Another request changed the same rows at the same moment: nothing was saved, and the form shows again with
                // what was typed (see domainmod_restore_is_conflict())
                if (domainmod_restore_is_conflict($e)) {
                    $_SESSION['s_message_danger'] .= domainmod_restore_conflict_form_message() . '<BR>';
                } else {

                    $log_message = 'Unable to add domain';
                    $log_extra = array('Error' => $e);
                    $log->critical($log_message, $log_extra);

                    $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                    throw $e;

                }

            } finally {

                if ($new_service_ids) DomainMOD\Hosting::unlock($pdo);

            }

        }

        if ($hostname_locked) DomainMOD\Subdomains::unlockHostnames($pdo);

    } else {

        if ($new_domain === '') {
            $form->addFieldError('new_domain', _('Enter the domain'));
        } elseif (!$domain->checkFormat($new_domain)) {
            $form->addFieldError('new_domain', _('The domain format is incorrect'));
        }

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

        if ($new_service_ids === null) {

            $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\Hosting::serviceGoneMessage());

        } elseif (count($new_service_ids) > DomainMOD\DomainHostingLinks::MAX_SERVICES) {

            $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\DomainHostingLinks::limitMessage());

        }

        if ($new_cat_id === 0) {

            $form->addFieldError('new_cat_id', _('Choose the Category'));

        }

    }

} else {

    // Casting $new_active as int sets it to 0 on first load, which sets the default status to 'Expired'. The below
    // line sets the default to 'Active' instead.
    $new_active = 1;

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
echo $form->showFormTop('');
if ($watch_entry) echo $form->showInputHidden('watch', $watch_id);
if ($subdomain_notice) {
    // The name sits under a stored domain: add it as a subdomain (the add page, prefilled, with nothing saved yet), or as
    // a domain anyway. When the parent's name is stored on more than one domain, the add page asks which one.
    $notice_query = array('name' => $unsanitize->text($new_domain), 'gen' => (string) DomainMOD\RestoreGeneration::current());
    if (count($subdomain_notice['rows']) === 1) $notice_query['did'] = $subdomain_notice['rows'][0]['id']; ?>
    <div class="alert alert-info" role="alert">
        <p class="mb-2"><?php echo sprintf(htmlspecialchars(_('%1$s looks like a subdomain of %2$s.'), ENT_QUOTES, 'UTF-8'),
            $layout->ltr($unsanitize->text($new_domain)), $layout->ltr($subdomain_notice['name'])); ?></p>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-primary" href="../subdomains/add.php?<?php echo htmlspecialchars(http_build_query($notice_query), ENT_QUOTES, 'UTF-8'); ?>"><?php echo _('Add It as a Subdomain'); ?></a>
            <button type="submit" class="btn btn-outline-secondary" name="confirm_domain" value="1"><?php echo _('Add It as a Domain Anyway'); ?></button>
        </div>
    </div><?php
}
// The fields in titled cards, the same way as the edit domain page. Each card's fields are built first, so a card
// whose menus all have nothing to choose from is left out rather than drawn empty. Moving a field to another card is
// a matter of moving its lines between these blocks.
ob_start();
echo $form->showInputText('new_domain', _('Domain') . ' (255)', '', $unsanitize->text($new_domain), '255', '', '1', '', '', '1');
echo $form->showInputText('new_function', _('Function') . ' (255)', '', $unsanitize->text($new_function), '255', '', '', '', '');

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $to_compare = $new_cat_id;

} else {

    $to_compare = $_SESSION['s_default_category_domains'];

}

$result = $pdo->query("
    SELECT id, `name`
    FROM categories
    ORDER BY name ASC")->fetchAll();

if ($result) {

    echo $form->showDropdownTop('new_cat_id', _('Category'), '', '1', '');

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->id, $row->name, $to_compare);

    }

    echo $form->showDropdownBottom('', 'new_cat_id');
}

echo $form->showDropdownTop('new_active', _('Domain Status'), '', '', '');
echo $form->showDropdownOption('1', _('Active'), $new_active);
echo $form->showDropdownOption('5', _('Pending (Registration)'), $new_active);
echo $form->showDropdownOption('3', _('Pending (Renewal)'), $new_active);
echo $form->showDropdownOption('2', _('Pending (Transfer)'), $new_active);
echo $form->showDropdownOption('4', _('Pending (Other)'), $new_active);
echo $form->showDropdownOption('10', _('Sold'), $new_active);
echo $form->showDropdownOption('0', _('Expired'), $new_active);
echo $form->showDropdownBottom('');

echo $layout->formSection(_('Details'), 'details', ob_get_clean());

ob_start();
if ($new_expiry_date == '') {
    $new_expiry_date = $time->userDatePlusYears(1);
}
echo $form->showInputText('datepick', _('Expiry Date') . ' (YYYY-MM-DD)', '', $new_expiry_date, '10', '', '1', '', '');

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $to_compare = $new_account_id;

} else {

    $to_compare = $_SESSION['s_default_registrar_account'];

}

$result = $pdo->query("
    SELECT ra.id, ra.username, o.name AS o_name, r.name AS r_name
    FROM registrar_accounts AS ra, owners AS o, registrars AS r
    WHERE ra.owner_id = o.id
      AND ra.registrar_id = r.id
    ORDER BY r_name ASC, o_name ASC, ra.username ASC")->fetchAll();

if ($result) {

    echo $form->showDropdownTop('new_account_id', _('Registrar Account'), '', '1', '');

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->id, $row->r_name . ', ' . $row->o_name . ' (' . $row->username . ')', $to_compare);

    }

    echo $form->showDropdownBottom('', 'new_account_id');

}

// Each switch is one grid item, with the same spacing as the other fields
echo $form->showSwitch(_('Auto-Renewal') . '?', '', 'new_autorenew', $new_autorenew, '<div class="mb-3">', '</div>');
echo $form->showSwitch(_('Privacy Enabled') . '?', '', 'new_privacy', $new_privacy, '<div class="mb-3">', '</div>');
echo $layout->formSection(_('Registration'), 'registration', ob_get_clean());

ob_start();
if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $to_compare = $new_dns_id;

} else {

    $to_compare = $_SESSION['s_default_dns'];

}

$result = $pdo->query("
    SELECT id, `name`
    FROM dns
    ORDER BY `name` ASC")->fetchAll();

if ($result) {

    echo $form->showDropdownTop('new_dns_id', _('DNS Profile'), '', '1', '');

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->id, $row->name, $to_compare);

    }

    echo $form->showDropdownBottom('', 'new_dns_id');

}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $to_compare = $new_ip_id;

} else {

    $to_compare = $_SESSION['s_default_ip_address_domains'];

}

$result = $pdo->query("
    SELECT id, `name`, ip
    FROM ip_addresses
    ORDER BY `name` ASC, ip ASC")->fetchAll();

if ($result) {

    echo $form->showDropdownTop('new_ip_id', _('IP Address'), '', '1', '');

    foreach ($result as $row) {

        echo $form->showDropdownOption($row->id, $row->name . ' (' . $row->ip . ')', $to_compare);

    }

    echo $form->showDropdownBottom('', 'new_ip_id');

}

// The optional hosting services, once the 5.0.0 update has added hosting links (refused choices show again as they
// were posted, a cancelled one included, so they stay chosen until they're taken out)
if ($links_available) {

    $chosen_services = $_SERVER['REQUEST_METHOD'] == 'POST' ? (array) $new_service_ids : array();
    $services = DomainMOD\Hosting::serviceMenu($pdo, $chosen_services);
    // Shown again after a failed save, the IP Address shown was already chosen, so the services no longer fill it in
    echo $form->showHostingServicesMenu(DomainMOD\DomainHostingLinks::FIELD, $chosen_services, $services, '', '',
        $_SERVER['REQUEST_METHOD'] == 'POST' ? '' : 'new_ip_id', DomainMOD\Hosting::serviceIps($pdo, array_keys($services)));

}

echo $layout->formSection(_('Hosting'), 'hosting', ob_get_clean());

// The Redirect section (DomainMOD\RedirectCheck), once the 5.01.0 database update is done. A new domain has no saved
// redirect, so the form is drawn with none.
if ($redirect_available) {
    echo $layout->formSection(_('Redirect'), 'redirect', DomainMOD\RedirectCheck::editFields($form, $new_redirect_on,
        $new_redirect_url, $new_redirect_type, '', DomainMOD\RedirectCheck::TYPE_ANY));
}

// The For Sale section (DomainMOD\DomainInvesting), once the 5.01.0 database update is done, so a name bought to resell
// is set up in one step. It starts off, with the user's currency.
if ($investing_available) {
    echo $layout->formSection(_('For Sale'), 'for-sale', DomainMOD\DomainInvesting::editFields($form, $for_sale_state,
        $marketplaces, $sale_currencies, '', (string) DomainMOD\RestoreGeneration::current()));
}

// The Purchase block (Profit and Loss, see above), collapsed until "Record a Purchase" is ticked
if ($ledger_available) {
    echo $layout->formSection(_('Purchase'), 'purchase', DomainMOD\DomainLedger::purchaseBlockHtml($form, $purchase_state,
        $sale_currencies, $marketplaces, $purchase_booked_currency[1], $purchase_resolved_text));
} elseif ((int) ($_POST[DomainMOD\DomainLedger::PURCHASE_TICK] ?? 0) === 1) {
    // A Purchase refused because Profit and Loss went unavailable keeps its tick, so adding again is refused again rather
    // than adding the domain without it
    echo $form->showInputHidden(DomainMOD\DomainLedger::PURCHASE_TICK, '1');
}

ob_start();
echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '<div class="domainmod-span-all">', '</div>');
echo $layout->formSection(_('Notes'), 'notes', ob_get_clean());

ob_start();
$result = $pdo->query("
    SELECT field_name
    FROM domain_fields
    ORDER BY type_id ASC, `name` ASC")->fetchAll();

if ($result) {

    $field_array = array();

    foreach ($result as $row) {

        $field_array[] = $row->field_name;

    }

    foreach ($field_array as $field) {

        $stmt = $pdo->prepare("
            SELECT df.name, df.field_name, df.type_id, df.description
            FROM domain_fields AS df, custom_field_types AS cft
            WHERE df.type_id = cft.id
              AND df.field_name = :field");
        $stmt->bindValue('field', $field, PDO::PARAM_STR);
        $stmt->execute();
        $result = $stmt->fetchAll();

        if ($result) {

            foreach ($result as $row) {

                if ($row->type_id == "1") { // Check Box

                    echo $form->showCheckbox(DomainMOD\CustomField::inputName($row->field_name), '1', $row->name, $row->description, $new_custom_fields[$field] ?? '', '', '');

                } elseif ($row->type_id == "2") { // Text

                    echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $new_custom_fields[$field] ?? '', '255', '', '', '', '');

                } elseif ($row->type_id == "3") { // Text Area

                    echo $form->showInputTextarea(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $new_custom_fields[$field] ?? '', '', '<div class="domainmod-span-all">', '</div>');

                } elseif ($row->type_id == "4") { // Date

                    echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $new_custom_fields[$field] ?? '', '10', '', '', '', '', '', 'ltr');

                } elseif ($row->type_id == "5") { // Time Stamp

                    echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $new_custom_fields[$field] ?? '', '19', '', '', '', '', '', 'ltr');

                } elseif ($row->type_id == "6") { // URL

                    echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $new_custom_fields[$field] ?? '', '255', '', '', '', '', '', 'ltr');

                }

            }

        }

    }

}

echo $layout->formSection(_('Custom Fields'), 'custom-fields', ob_get_clean());

echo $form->showSubmitButton(_('Add Domain'), '', '');
// Last on the form, so a post PHP cuts short is the one that loses it (see DomainMOD\DomainHostingLinks::MARKER)
if ($links_available) echo $form->servicesMarker();
// A form with no hosting menu ends with its own field, so a Save sent after the update still counts as complete
if (!$links_available && !DomainMOD\DomainHostingLinks::legacyChoiceRefused($links_available, $_POST)) echo $form->showInputHidden('new_services_absent', '1');
// A form refused before the update keeps its chosen service, so a Save after the update is checked against it
if (!$links_available && DomainMOD\DomainHostingLinks::legacyChoiceRefused($links_available, $_POST)) echo $form->showInputHidden('new_service_id', (string) DomainMOD\Hosting::postedInt($_POST['new_service_id'], 0));
echo $form->showFormBottom('');
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<?php require_once DIR_INC . '/layout/date-picker-footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/hosting-service-ip.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/redirect-section.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/for-sale-section.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/add-purchase.js'); ?>"></script>
</body>
</html>
