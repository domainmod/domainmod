<?php
/**
 * /bulk/main/index.php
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
$log = new DomainMOD\Log('/bulk/main/index.php');
$maint = new DomainMOD\Maintenance();
$layout = new DomainMOD\Layout();
$date = new DomainMOD\Date();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$domain = new DomainMOD\Domain();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

$timestamp = $time->stamp();
$timestamp_basic = $time->userToday();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/bulk-main.inc.php';

$system->authCheck();
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');
$pdo = $deeb->cnxx;

$action = isset($_REQUEST['action']) ? $sanitize->text($_REQUEST['action']) : '';

// Add Subdomains has its own page (see DomainMOD\SubdomainBulk)
if ($action === DomainMOD\SubdomainBulk::ACTION) {
    header('Location: ../subdomains/');
    exit;
}

$raw_domain_list = isset($_POST['raw_domain_list']) ? $sanitize->text($_POST['raw_domain_list']) : '';
$new_expiry_date = is_string($_POST['datepick'] ?? null) ? $_POST['datepick'] : '';
$new_function = isset($_POST['new_function']) ? $sanitize->text($_POST['new_function']) : '';
$new_pcid = (int) ($_POST['new_pcid'] ?? 0);
$new_dnsid = (int) ($_POST['new_dnsid'] ?? 0);
$new_ipid = (int) ($_POST['new_ipid'] ?? 0);
// The hosting services for Add Domains and Change Hosting Services, or the one service for Add a Hosting Service and
// Remove a Hosting Service, once the 5.0.0 update has added hosting links (see DomainMOD\DomainHostingLinks): a sorted
// list of ids, or null when the post isn't a list of whole numbers (refused before any lock or write). Before the update
// Add Domains has no hosting menu, and nothing posted is written.
$links_available = DomainMOD\DomainHostingLinks::isAvailable($pdo);
$new_service_ids = $links_available ? DomainMOD\DomainHostingLinks::postedIds($_POST[DomainMOD\DomainHostingLinks::FIELD] ?? null) : array();
// Add a Hosting Service and Remove a Hosting Service choose one service from a single-choice menu
if ($links_available && in_array($action, array('AWH', 'RWH'), true)) {
    $bulk_one_service = DomainMOD\Hosting::postedInt($_POST['new_service_id'] ?? '0', -1);
    $new_service_ids = $bulk_one_service < 0 ? null : ($bulk_one_service > 0 ? array($bulk_one_service) : array());
}
$new_raid = (int) ($_POST['new_raid'] ?? 0);
$new_autorenew = (int) ($_POST['new_autorenew'] ?? 0);
$new_privacy = (int) ($_POST['new_privacy'] ?? 0);
$new_active = (int) ($_POST['new_active'] ?? 0);
$new_notes = isset($_POST['new_notes']) ? $sanitize->text($_POST['new_notes']) : '';
// Mark as For Sale and Remove from Sale (DomainMOD\DomainInvesting), once the 5.01.0 database update has added the
// for-sale columns. Mark as For Sale's prices are replaced only with "Set prices" ticked, and its listings are added to
// each domain's own, never removing any.
$bulk_investing = DomainMOD\DomainInvesting::isAvailable($pdo);
$new_set_prices = (int) ($_POST['new_set_prices'] ?? 0) === 1 ? 1 : 0;
// Mark as Sold's optional Sale Date, and whether the Profit and Loss ledger is there (see DomainMOD\DomainLedger)
$bulk_ledger = DomainMOD\DomainLedger::isAvailable($pdo);
// Set Renewal Decision's choice (Renew, Drop, or Undecided, see DomainMOD\RenewalDecision), once the database update adds
// Renew or Drop's columns: a stored value, or -1 for anything else (refused before anything is locked)
$bulk_decision = DomainMOD\RenewalDecision::isAvailable($pdo);
$new_renewal_decision = is_string($_POST['new_renewal_decision'] ?? null) && in_array($_POST['new_renewal_decision'], array('0', '1', '2'), true)
    ? (int) $_POST['new_renewal_decision'] : -1;
$new_bulk_sale_date = $bulk_ledger && is_string($_POST['new_bulk_sale_date'] ?? null) ? trim($_POST['new_bulk_sale_date']) : '';
$new_asking_price = is_scalar($_POST['new_asking_price'] ?? null) ? trim((string) $_POST['new_asking_price']) : '';
$new_min_offer = is_scalar($_POST['new_min_offer'] ?? null) ? trim((string) $_POST['new_min_offer']) : '';
$new_sale_currency_id = (int) ($_POST['new_sale_currency_id'] ?? 0);
$new_listed = DomainMOD\DomainInvesting::postedListings($_POST['new_listed'] ?? null, array());
// A Mark as For Sale post from a form drawn before a restore is refused, and its marketplace and currency ids, which may
// name others now, are dropped here, before any other check can draw the form again with them and a fresh restore token
$bulk_for_sale_stale = $_SERVER['REQUEST_METHOD'] == 'POST' && $action == 'MFS'
    && !DomainMOD\DomainInvesting::generationHolds($_POST['new_for_sale_generation'] ?? '');
if ($bulk_for_sale_stale) {
    $new_listed = array();
    $new_sale_currency_id = 0;
}

/*
 * For the Change History: locks the domains on the list in id order and reads their recorded columns before an action's
 * statements, for compare() once they've run: only the fields the action writes (and the notes when a note was typed,
 * or when the action always adds its own line, as Force Renew does), so a large list holds as little as it can.
 */
/*
 * The listed domains' ids by lower-case name, read before the action's transaction starts (a plain read inside it would
 * open its snapshot early), so the action can lock them by id in ascending order, as every writer does
 */
$bulk_known_ids = array();
$bulk_lookup_ids = function (array $domain_names) use ($pdo) {
    $known = array();
    foreach (array_chunk(array_values(array_unique($domain_names)), 60000) as $names) {
        $stmt = $pdo->prepare("
            SELECT id, domain
            FROM domains
            WHERE domain IN (" . implode(', ', array_fill(0, count($names), '?')) . ")");
        $stmt->execute($names);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $known[strtolower((string) $row['domain'])][] = (int) $row['id'];
        $stmt->closeCursor();
    }
    return $known;
};

/*
 * Locks the listed domains, inside the action's transaction, and returns their ids in ascending order: first by primary
 * key in ascending id order (an IN() on the domain index would lock them in name order instead), keeping only rows that
 * still have a listed name, then a locking read by name for every listed name, which only adds rows that appeared since
 * the lookup (a domain added or renamed), so every row with a listed name is included, duplicates too
 */
$bulk_lock_ids = function (array $domain_names) use ($pdo, &$bulk_known_ids) {
    $wanted = array();
    foreach ($domain_names as $name) $wanted[strtolower((string) $name)] = (string) $name;
    $ids = array();
    foreach ($wanted as $key => $name) {
        foreach ($bulk_known_ids[$key] ?? array() as $id) $ids[] = $id;
    }
    $ids = array_values(array_unique($ids));
    sort($ids);

    $locked = array();
    foreach (array_chunk($ids, 1000) as $chunk) {
        $stmt = $pdo->query("
            SELECT id, domain
            FROM domains FORCE INDEX (PRIMARY)
            WHERE id IN (" . implode(',', $chunk) . ")
            ORDER BY id
            FOR UPDATE");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($wanted[strtolower((string) $row['domain'])])) $locked[(int) $row['id']] = true;
        }
        $stmt->closeCursor();
    }

    foreach (array_chunk(array_values($wanted), 60000) as $names) {
        $stmt = $pdo->prepare("
            SELECT id
            FROM domains
            WHERE domain IN (" . implode(', ', array_fill(0, count($names), '?')) . ")
            ORDER BY id
            FOR UPDATE");
        $stmt->execute($names);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $locked[(int) $id] = true;
        $stmt->closeCursor();
    }

    $ids = array_keys($locked);
    sort($ids);
    return $ids;
};

/*
 * Locked ids in the order their domains were pasted (then by id, with rows that appeared since the lookup last), so
 * Change History lists the action's rows in that order. Only for recording: the locks are taken by $bulk_lock_ids, in
 * its order.
 */
$bulk_pasted_order = function (array $ids, array $domain_names) use (&$bulk_known_ids) {
    $position = array();
    foreach ($domain_names as $name) {
        foreach ($bulk_known_ids[strtolower((string) $name)] ?? array() as $id) {
            if (!isset($position[(int) $id])) $position[(int) $id] = count($position);
        }
    }
    usort($ids, function ($a, $b) use ($position) {
        return array($position[(int) $a] ?? PHP_INT_MAX, (int) $a) <=> array($position[(int) $b] ?? PHP_INT_MAX, (int) $b);
    });
    return $ids;
};

$bulk_history_capture = function (DomainMOD\ChangeHistoryOperation $op, array $domain_names) use ($new_notes, $action, $bulk_lock_ids, $bulk_pasted_order, $bulk_investing, $new_set_prices, $pdo) {
    // The listed domains, locked by $bulk_lock_ids, then captured in the order they were pasted
    $ids = $bulk_pasted_order($bulk_lock_ids($domain_names), $domain_names);
    // The fields each action writes (every status action writes only the status)
    $action_fields = array('RENEW' => array('expiry_date'), 'FR' => array('expiry_date', 'active', 'notes'),
        'CPC' => array('cat_id'), 'CDNS' => array('dns_id'), 'CIP' => array('ip_id'), 'CWH' => array(), 'AWH' => array(),
        'RWH' => array(),
        'CRA' => array('account_id', 'owner_id', 'registrar_id', 'total_cost'), 'AURNE' => array('autorenew'),
        'AURND' => array('autorenew'), 'PRVE' => array('privacy', 'total_cost'), 'PRVD' => array('privacy', 'total_cost'),
        'CED' => array('expiry_date'), 'AN' => array('notes'));
    // The for-sale actions, and Mark as Expired and Mark as Sold, which take a domain off sale (from 5.01.0)
    if ($bulk_investing) {
        $action_fields['MFS'] = $new_set_prices ? array('for_sale', 'for_sale_date', 'asking_price', 'min_offer', 'sale_currency_id')
            : array('for_sale', 'for_sale_date');
        $action_fields['RFS'] = array('for_sale');
        $action_fields['E'] = array('active', 'for_sale');
        $action_fields['S'] = array('active', 'for_sale');
    }
    // Set Renewal Decision writes the three decision columns (see DomainMOD\RenewalDecision)
    $action_fields['SRD'] = array('renewal_decision', 'renewal_decision_expiry', 'renewal_decision_date');
    $fields = $action_fields[$action] ?? array('active');
    // Every status action, and Fully Renew, also sets the closing date (Profit and Loss, from 5.01.0)
    if (in_array('active', $fields, true) && DomainMOD\DomainLedger::statusColumnsAvailable($pdo)) $fields[] = 'status_date';
    if ($new_notes !== '') $fields[] = 'notes';
    return $op->capture('domain', $ids, array_values(array_unique($fields)), false);
};

/*
 * What Delete Domains' confirm page shows (see DomainMOD\BulkDeleteConfirm): the listed domains' ids, read again before
 * any transaction, each with its name as it was pasted, in the order the names were pasted, how many subdomains and
 * linked SSL certificates go with them, whether their entries in the offers log go too (whenever its table is there, as
 * DomainMOD\DomainInvesting::deleteForDomains() deletes them then), and the fingerprint the confirm post carries back
 */
$bulk_confirm = null;
$bulk_delete_summary = function (array $domain_names) use ($pdo, $bulk_lookup_ids, $bulk_pasted_order, &$bulk_known_ids) {
    $bulk_known_ids = $bulk_lookup_ids($domain_names);
    $pasted = array();
    foreach ($domain_names as $name) {
        if (!isset($pasted[strtolower((string) $name)])) $pasted[strtolower((string) $name)] = (string) $name;
    }
    $names = array();
    foreach ($bulk_known_ids as $key => $ids) {
        foreach ($ids as $id) $names[(int) $id] = $pasted[$key] ?? (string) $key;
    }
    $ids = $bulk_pasted_order(array_keys($names), $domain_names);
    $counts = DomainMOD\BulkDeleteConfirm::domainCounts($pdo, $ids);
    $offers_log = DomainMOD\DomainInvesting::tableExists($pdo, 'domain_offers', 'domain_id');
    $listed = array();
    foreach ($ids as $id) $listed[] = $names[$id];
    return array('names' => $listed, 'subdomains' => $counts['subdomains'], 'ssl_certs' => $counts['ssl_certs'],
        'offers_log' => $offers_log,
        'fingerprint' => DomainMOD\BulkDeleteConfirm::fingerprint($ids, $counts['subdomains'], $counts['ssl_certs'], $offers_log));
};

/*
 * Renew or Drop's current decisions (see DomainMOD\RenewalDecision) of the locked domains, by id, read inside the action's
 * transaction, so Renew and Fully Renew can count the domains a renewal turned from Drop into Date Moved Since Drop. Empty
 * before the database update adds the decision columns.
 */
$bulk_decision_states = function (array $ids) use ($pdo) {
    $states = array();
    if (!DomainMOD\RenewalDecision::isAvailable($pdo)) return $states;
    foreach (array_chunk(array_values(array_map('intval', $ids)), 1000) as $chunk) {
        foreach ($pdo->query("
            SELECT id, " . DomainMOD\RenewalDecision::currentSql('d') . " AS state
            FROM domains AS d
            WHERE id IN (" . implode(',', $chunk) . ")")->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $state) {
            $states[(int) $id] = (string) $state;
        }
    }
    return $states;
};
// The renewed domains whose decision now shows Date Moved Since Drop, when it didn't before, as a line for the result
$bulk_moved_line = function (array $before, array $after) {
    $moved = 0;
    foreach ($after as $id => $state) {
        if ($state === DomainMOD\RenewalDecision::STATE_MOVED && ($before[$id] ?? '') !== DomainMOD\RenewalDecision::STATE_MOVED) $moved++;
    }
    if ($moved === 0) return '';
    return htmlspecialchars(sprintf(ngettext('%s domain was marked to drop. Its renewal decision now shows Date Moved Since Drop.',
        '%s domains were marked to drop. Their renewal decisions now show Date Moved Since Drop.', $moved), number_format($moved)), ENT_QUOTES, 'UTF-8') . '<BR>';
};


$new_renewal_years = (int) ($_POST['new_renewal_years'] ?? 0);
/*
 * Renew and Fully Renew's "Record These Renewals in Profit and Loss" tick box (see DomainMOD\DomainLedger::bulkRenewal()),
 * only while the ledger is there. With it ticked, the form's one-use token is redeemed before anything is written, the
 * term must be one of the dropdown's own values, and the rates the rows need are fetched before the transaction.
 */
$bulk_record_renewals = $bulk_ledger && $_SERVER['REQUEST_METHOD'] === 'POST' && (int) ($_POST['new_record_renewals'] ?? 0) === 1;
$bulk_renewal_skipped = array();
$bulk_renewal_rates = array();
$bulk_renewal_booked = array(0, '');
$is_submitted = (int) ($_POST['is_submitted'] ?? 0);

// Cancel on Delete Domains' confirm page shows the form again, with the list as it was (see
// DomainMOD\BulkDeleteConfirm)
if ($action == 'DD' && isset($_POST[DomainMOD\BulkDeleteConfirm::CANCEL])) $is_submitted = 0;

// The hosting service actions need the hosting links, so before the 5.0.0 database update they're refused, whatever
// is posted, and the page starts again at the action menu, which doesn't offer them
$bulk_service_actions = array('CWH', 'AWH', 'RWH');
if (in_array($action, $bulk_service_actions, true) && !$links_available) {
    $_SESSION['s_message_danger'] .= DomainMOD\DomainHostingLinks::unavailableMessage() . '<BR>';
    $action = '';
    $is_submitted = 0;
}

/*
 * A completed form for an action that writes hosting links sends the marker as its last field (see
 * DomainMOD\DomainHostingLinks::MARKER). One without it (a form opened before the update, which sends the old
 * new_service_id, or one PHP cut short) writes nothing. A completed post is told from the Next Step post that first opens
 * the form by its list of domains (raw_domain_list), or for Add Domains by add_domains_form, which comes straight after
 * the action and is_submitted at the form's start. Add Domains shows its form again, with the old service chosen, or a
 * message to check every field. So does Change Hosting Services for a form opened before the update (it sends the old
 * new_service_id). The other actions start again at the action menu.
 */
$bulk_completed = $_SERVER['REQUEST_METHOD'] == 'POST' && $is_submitted === 1
    && (isset($_POST['add_domains_form']) || isset($_POST['raw_domain_list']));
if ($links_available && $bulk_completed && !isset($_POST[DomainMOD\DomainHostingLinks::MARKER])) {
    if ($action == 'AD' && isset($_POST['new_services_absent'])) {
        // An Add Domains form drawn by this code before the update (no hosting menu) is complete, with no services
    } elseif ($action == 'AD') {
        $old_service_id = DomainMOD\Hosting::postedInt($_POST['new_service_id'] ?? '0', 0);
        $new_service_ids = $old_service_id > 0 ? array($old_service_id) : array();
        if ($old_service_id > 0) {
            $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\DomainHostingLinks::checkServicesMessage());
        } else {
            $_SESSION['s_message_danger'] .= DomainMOD\DomainHostingLinks::incompleteMessage() . '<BR>';
        }
        $is_submitted = 0;
    } elseif ($action == 'CWH' && isset($_POST['new_service_id'])) {
        // A Change Hosting Service form opened before the update: its form shows again, with the domains, the note,
        // and its old service chosen, for the user to check
        $old_service_id = DomainMOD\Hosting::postedInt($_POST['new_service_id'], 0);
        $new_service_ids = $old_service_id > 0 ? array($old_service_id) : array();
        $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\DomainHostingLinks::checkServicesMessage());
        $is_submitted = 0;
    } elseif (in_array($action, $bulk_service_actions, true)) {
        $_SESSION['s_message_danger'] .= DomainMOD\DomainHostingLinks::incompleteMessage() . '<BR>';
        $action = '';
        $is_submitted = 0;
    }
}

// Custom Fields. Their values are kept in their own array, keyed by field name, so a field named like one of the
// settings above (such as notes) can't overwrite it (see DomainMOD\CustomField::inputName()).
$custom_field = new DomainMOD\CustomField();
$custom_field_types = $custom_field->getFieldTypes('domain_fields');
$new_custom_fields = DomainMOD\CustomField::postedValues(array_keys($custom_field_types), $_POST);

$choose_text = _('Click here to choose the new');

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $is_submitted === 1) {

    $format = new DomainMOD\Format();

    $domain_array = $format->cleanAndSplitDomains($raw_domain_list);

    if ($raw_domain_list == "") {

        $form->addFieldError('raw_domain_list', _('Enter the list of domains to apply the action to'));

        if ($action == 'AN' && $new_notes == '') {

            $form->addFieldError('new_notes', _('Enter the new Note'));

        }

    } else {

        if ($action == 'AN' && $new_notes == '') {

            $form->addFieldError('new_notes', _('Enter the new Note'));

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

                    $form->addFieldError('raw_domain_list', _('Enter the list of domains to apply the action to'));

                }
                $submission_failed = 1;

            } elseif ($action != 'AD' && ($missing = $domain->findMissingDomains($domain_array))[1] > 0) {

                // Every action apart from Add Domains changes existing domains, so stop before any of them is touched
                list($missing_to_display, $missing_count) = $missing;
                $form->addFieldError('raw_domain_list', $domain->missingDomainsMessage($missing_to_display, $missing_count));
                $submission_failed = 1;

            } else {

                // The listed domains' ids, before any action's transaction starts (see $bulk_lock_ids)
                if ($action != 'AD') $bulk_known_ids = $bulk_lookup_ids($domain_array);
                // and, for a delete, their certificates' ids, so they're locked in id order too (see
                // DomainMOD\Domain::unlinkSslCertificatesRecorded())
                $bulk_known_ssl_ids = array();
                if ($action == 'DD' && $bulk_known_ids) {
                    foreach (array_chunk(array_merge(...array_values($bulk_known_ids)), 1000) as $bulk_chunk) {
                        $bulk_known_ssl_ids = array_merge($bulk_known_ssl_ids, array_map('intval', $pdo->query("
                            SELECT id
                            FROM ssl_certs
                            WHERE domain_id IN (" . implode(',', array_map('intval', $bulk_chunk)) . ")")->fetchAll(PDO::FETCH_COLUMN)));
                    }
                }

                // With "Record These Renewals" ticked, a term that isn't one of the dropdown's values, or a form already
                // used, is refused as a whole before anything is renewed
                if (($action == "RENEW" || $action == "FR") && $bulk_record_renewals) {
                    list($bulk_token_data, $bulk_token_error) = DomainMOD\BulkPreviewTokens::readToken($_SESSION, DomainMOD\DomainLedger::BULK_TOKENS,
                        $_POST['new_renewals_token'] ?? null, $_SESSION['s_user_id'], time());
                    if (DomainMOD\DomainLedger::bulkTerm($_POST['new_renewal_years'] ?? null) === 0) {
                        $form->addFieldError('new_renewal_years', DomainMOD\DomainLedger::bulkTermMessage());
                        $submission_failed = 1;
                    } elseif ($bulk_token_error !== '') {
                        $_SESSION['s_message_danger'] .= DomainMOD\DomainLedger::bulkUsedMessage() . '<BR>';
                        $submission_failed = 1;
                    } elseif (!DomainMOD\DomainInvesting::generationHolds((string) ($bulk_token_data['generation'] ?? ''))) {
                        // A form drawn before a restore books nothing into the restored database
                        DomainMOD\BulkPreviewTokens::dropToken($_SESSION, DomainMOD\DomainLedger::BULK_TOKENS, $_POST['new_renewals_token']);
                        $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
                        $submission_failed = 1;
                    } else {
                        // Used now: the session is saved when the request ends, with the token gone
                        DomainMOD\BulkPreviewTokens::dropToken($_SESSION, DomainMOD\DomainLedger::BULK_TOKENS, $_POST['new_renewals_token']);
                        $bulk_renewal_booked = DomainMOD\DomainLedger::defaultCurrency($pdo, $_SESSION['s_user_id']);
                        $bulk_renewal_rates = DomainMOD\DomainLedger::bulkRates($pdo, $domain_array, $bulk_renewal_booked[1]);
                    }
                }

                // Ticked on a form drawn while Profit and Loss was there, which has gone since (its table needs repair):
                // refused as a whole too, rather than renewing without recording the renewals
                if (($action == "RENEW" || $action == "FR") && !$bulk_ledger && (int) ($_POST['new_record_renewals'] ?? 0) === 1) {
                    $_SESSION['s_message_danger'] .= DomainMOD\DomainLedger::unavailableMessage($pdo) . '<BR>';
                    $submission_failed = 1;
                }

                if (($action == "RENEW" || $action == "FR") && ($submission_failed ?? 0) == 1) {

                    // Refused above, so nothing is renewed

                } elseif ($action == "RENEW") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_RENEW', $new_notes);
                        // Recording renewals reads the fees under the domain locks, so no fee change runs meanwhile
                        if ($bulk_record_renewals) $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));
                        $history_before = $bulk_history_capture($history_op, $domain_array);
                        $bulk_states_before = $bulk_decision_states($bulk_lock_ids($domain_array));

                        if (!$bulk_record_renewals) {

                            foreach ($domain_array as $each_domain) {

                                $domain->renew($each_domain, $new_renewal_years, $new_notes);

                            }

                        } else {

                            // Each locked record by its id, read under its lock, with its Renewal row in the same transaction
                            $bulk_renew_ids = $bulk_lock_ids($domain_array);
                            foreach (array_chunk($bulk_renew_ids, 1000) as $bulk_chunk) {
                                foreach ($pdo->query("
                                    SELECT id, domain, expiry_date, active, fee_id, privacy
                                    FROM domains
                                    WHERE id IN (" . implode(',', array_map('intval', $bulk_chunk)) . ")
                                    ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $bulk_row) {
                                    $bulk_new_expiry = $domain->getNewExpiry($bulk_row['expiry_date'], $new_renewal_years);
                                    if (DomainMOD\DomainLedger::isRealDate((string) $bulk_row['expiry_date'])
                                        && !DomainMOD\DomainLedger::expiryFits($bulk_new_expiry)) {
                                        $bulk_renewal_skipped[] = array($bulk_row['domain'], DomainMOD\DomainLedger::expiryTooLateMessage());
                                        continue;
                                    }
                                    $domain->writeNewExpiryById((int) $bulk_row['id'], $bulk_new_expiry, $new_notes);
                                    $bulk_reason = DomainMOD\DomainLedger::bulkRenewal($pdo, $history_op, $bulk_row, $bulk_new_expiry,
                                        $new_renewal_years, $bulk_renewal_rates, $bulk_renewal_booked, $_SESSION['s_user_id'],
                                        $time->userToday(), $timestamp);
                                    if ($bulk_reason !== '') $bulk_renewal_skipped[] = array($bulk_row['domain'], $bulk_reason);
                                }
                            }

                        }

                        $bulk_states_after = $bulk_decision_states(array_keys($bulk_states_before));
                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains Renewed') . '<BR>';
                        $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . $bulk_moved_line($bulk_states_before, $bulk_states_after);
                        if ($bulk_record_renewals) {
                            $_SESSION['s_message_success'] .= htmlspecialchars($bulk_renewal_skipped ? _('Renewals recorded in Profit and Loss, apart from those listed below.') : _('Renewals recorded in Profit and Loss.'), ENT_QUOTES, 'UTF-8') . '<BR>';
                            foreach ($bulk_renewal_skipped as $bulk_skip) {
                                $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . '<bdi>' . htmlspecialchars($bulk_skip[0], ENT_QUOTES, 'UTF-8')
                                    . '</bdi>: ' . htmlspecialchars($bulk_skip[1], ENT_QUOTES, 'UTF-8') . '<BR>';
                            }
                        }

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to renew domains';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "AD") {

                    $date = new DomainMOD\Date();

                    // set by the check below when a domain is already in DomainMOD
                    $has_existing_domains = '0';

                    // cycle through domains here
                    foreach ($domain_array as $key => $new_domain) {

                        $stmt = $pdo->prepare("
                            SELECT domain
                            FROM domains
                            WHERE domain = :new_domain");
                        $stmt->bindValue('new_domain', $new_domain, PDO::PARAM_STR);
                        $stmt->execute();
                        $result = $stmt->fetchColumn();

                        if ($result) {

                            $has_existing_domains = '1';

                        }

                    }

                    // A custom Date or Time Stamp that isn't a real date or time is marked under its field, and nothing is added
                    $custom_fields_valid = DomainMOD\CustomField::markInvalidValues($form, $custom_field_types, $new_custom_fields);

                    $services_valid = $new_service_ids !== null && count($new_service_ids) <= DomainMOD\DomainHostingLinks::MAX_SERVICES;
                    // Before the update, a form from before this code that chose a service is refused, not saved without it
                    if (DomainMOD\DomainHostingLinks::legacyChoiceRefused($links_available, $_POST)) {
                        $services_valid = false;
                        $_SESSION['s_message_danger'] .= DomainMOD\DomainHostingLinks::legacyChoiceMessage() . '<BR>';
                    }
                    /*
                     * Subdomains (from the 5.0.0 update, see DomainMOD\Subdomains): the batch holds the hostname lock
                     * from its check until after its commit, so a subdomain with one of the names can't be saved in
                     * between, and a name stored as a subdomain is refused. Names that only look like subdomains of a
                     * stored domain are added, and listed afterwards with a link to add them as subdomains instead.
                     */
                    $bulk_subdomains_on = DomainMOD\Subdomains::isAvailable($pdo);
                    $bulk_hostname_locked = $bulk_subdomains_on && DomainMOD\Subdomains::lockHostnames($pdo);
                    $bulk_stored_subdomains = $bulk_hostname_locked ? DomainMOD\Subdomains::storedNames($pdo, $domain_array) : array();
                    $bulk_look_like = array();
                    if ($bulk_hostname_locked) {
                        foreach ($domain_array as $bulk_name) {
                            $bulk_parent = DomainMOD\Subdomains::bestParent($pdo, $bulk_name);
                            if ($bulk_parent && !in_array($bulk_parent['name'], $domain_array, true)) $bulk_look_like[$bulk_name] = $bulk_parent['name'];
                        }
                    }

                    if (!$date->checkDateFormat($new_expiry_date) || $new_pcid === 0 || $new_dnsid === 0 || $new_ipid === 0 || !$services_valid || $new_raid === 0 || $has_existing_domains == '1' || !$custom_fields_valid
                        || ($bulk_subdomains_on && !$bulk_hostname_locked) || $bulk_stored_subdomains) {

                        if ($bulk_subdomains_on && !$bulk_hostname_locked) $_SESSION['s_message_danger'] .= DomainMOD\Subdomains::busyMessage() . '<BR>';
                        foreach (array_keys($bulk_stored_subdomains) as $bulk_name) {
                            $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\Subdomains::storedAsSubdomainMessage($bulk_name), ENT_QUOTES, 'UTF-8') . '<BR>';
                        }
                        if ($has_existing_domains == '1') $_SESSION['s_message_danger'] .= sprintf(_('At least one of the domains you entered already exists in %s. %s You should run the domain list through a Segment filter to determine which one(s).'), SOFTWARE_TITLE, '<BR><BR>') . '<BR>';
                        if (!$date->checkDateFormat($new_expiry_date)) $form->addFieldError('datepick', _('You have entered an invalid expiry date'));
                        if ($new_pcid === 0) $form->addFieldError('new_pcid', sprintf(_('Please choose the new %s'), _('Category')));
                        if ($new_dnsid === 0) $form->addFieldError('new_dnsid', sprintf(_('Please choose the new %s'), _('DNS Profile')));
                        if ($new_ipid === 0) $form->addFieldError('new_ipid', sprintf(_('Please choose the new %s'), _('IP Address')));
                        if ($new_service_ids === null) {
                            $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\Hosting::serviceGoneMessage());
                        } elseif (!$services_valid && $links_available) {
                            $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\DomainHostingLinks::limitMessage());
                        }
                        if ($new_raid === 0) $form->addFieldError('new_raid', sprintf(_('Please choose the new %s'), _('Registrar Account')));

                        $submission_failed = 1;

                    } elseif ($new_service_ids && !DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {

                        // Domains added with hosting services hold the hosting lock, taken before the transaction, so a
                        // service can't be deleted or cancelled between its check and the inserts (see DomainMOD\Hosting)
                        $_SESSION['s_message_danger'] .= DomainMOD\Hosting::busyMessage() . '<BR>';
                        $submission_failed = 1;

                    } else {

                        try {

                            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                            $pdo->beginTransaction();

                            // Every hosting service must still exist and not be cancelled. Nothing is added, and the form
                            // shows again with the services marked, when one isn't.
                            $service_errors = DomainMOD\Hosting::servicesErrors($pdo, $new_service_ids);
                            if ($service_errors) {
                                $pdo->rollback();
                                throw new DomainMOD\HostingServiceRefused(reset($service_errors));
                            }

                            // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_AD', $new_notes);
                            $added_links = $new_service_ids ? new DomainMOD\DomainHostingLinks($pdo) : null;

                            // The domains may have been added (by hand or by an import) since the check above. They're
                            // checked again under the fee lock every add takes (Maintenance::captureFeePeers()), as
                            // locking reads, so two adds of one name can't both insert it.
                            $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));
                            foreach ($domain_array as $new_domain) {

                                if ($domain->checkDomainExistence($new_domain)) {

                                    if ($pdo->InTransaction()) $pdo->rollback();
                                    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . sprintf(_('At least one of the domains you entered already exists in %s. %s You should run the domain list through a Segment filter to determine which one(s).'), SOFTWARE_TITLE, '<BR><BR>') . '<BR>';
                                    header("Location: index.php?action=" . urlencode($action) . "");
                                    exit;

                                }

                            }

                            $stmt = $pdo->prepare("
                                SELECT owner_id, registrar_id
                                FROM registrar_accounts
                                WHERE id = :raid");
                            $stmt->bindValue('raid', $new_raid, PDO::PARAM_INT);
                            $stmt->execute();
                            $result = $stmt->fetch();
                            $stmt->closeCursor();

                            if (!$result) {

                                // the account was deleted while the form was open (or the form was changed), so nothing is saved
                                if ($pdo->InTransaction()) $pdo->rollback();
                                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('The registrar account you chose no longer exists. Please choose another one.') . '<BR>';
                                header("Location: index.php?action=" . urlencode($action) . "");
                                exit;

                            }

                            $temp_owner_id = $result->owner_id;
                            $temp_registrar_id = $result->registrar_id;

                            // cycle through domains here
                            foreach ($domain_array as $key => $new_domain) {

                                $new_tld = DomainMOD\Domain::tldOf($new_domain);

                                // The fee for the registrar and TLD by the shared rules (see DomainMOD\FeeAssign::itemFee()), or
                                // none, with the cost worked out from the same fee row
                                list($temp_fee_id, $new_total_cost) = DomainMOD\FeeAssign::itemFee($pdo, 'domain',
                                    array('registrar_id' => (int) $temp_registrar_id, 'tld' => (string) $new_tld), 0, (int) $new_privacy);
                                $temp_fee_fixed = $temp_fee_id !== 0 ? 1 : 0;

                                // Before the update, the old hosting_id column is still there, and is written as 0 so
                                // it doesn't take its old default of 1 (a real provider on some installs). A stopped
                                // upgrade that has dropped it writes the domain as the update does (see
                                // Hosting::legacyDomainColumn()).
                                if (!DomainMOD\Hosting::legacyDomainColumn($pdo)) {
                                    $stmt = $pdo->prepare("
                                        INSERT INTO domains
                                        (owner_id, registrar_id, account_id, domain, tld, expiry_date, cat_id, fee_id,
                                         total_cost, dns_id, ip_id, `function`, notes, autorenew, privacy,
                                         creation_type_id, created_by, active, fee_fixed, " . DomainMOD\DomainLedger::insertColumns($pdo) . "insert_time)
                                        VALUES
                                        (:temp_owner_id, :temp_registrar_id, :new_raid, :new_domain, :new_tld, :new_expiry_date,
                                         :new_pcid, :temp_fee_id, :new_total_cost, :new_dnsid, :new_ipid, :new_function,
                                         :new_notes, :new_autorenew, :new_privacy, :creation_type_id, :user_id, :new_active,
                                         :temp_fee_fixed, " . DomainMOD\DomainLedger::insertValues($pdo) . ":timestamp)");
                                } else {
                                    // Legacy: domains.hosting_id before 4.27.0
                                    $stmt = $pdo->prepare("
                                        INSERT INTO domains
                                        (owner_id, registrar_id, account_id, domain, tld, expiry_date, cat_id, fee_id,
                                         total_cost, dns_id, ip_id, hosting_id, `function`, notes, autorenew, privacy,
                                         creation_type_id, created_by, active, fee_fixed, " . DomainMOD\DomainLedger::insertColumns($pdo) . "insert_time)
                                        VALUES
                                        (:temp_owner_id, :temp_registrar_id, :new_raid, :new_domain, :new_tld, :new_expiry_date,
                                         :new_pcid, :temp_fee_id, :new_total_cost, :new_dnsid, :new_ipid, 0, :new_function,
                                         :new_notes, :new_autorenew, :new_privacy, :creation_type_id, :user_id, :new_active,
                                         :temp_fee_fixed, " . DomainMOD\DomainLedger::insertValues($pdo) . ":timestamp)");
                                }
                                $stmt->bindValue('temp_owner_id', $temp_owner_id, PDO::PARAM_INT);
                                $stmt->bindValue('temp_registrar_id', $temp_registrar_id, PDO::PARAM_INT);
                                $stmt->bindValue('new_raid', $new_raid, PDO::PARAM_INT);
                                $stmt->bindValue('new_domain', $new_domain, PDO::PARAM_STR);
                                $stmt->bindValue('new_tld', $new_tld, PDO::PARAM_STR);
                                $stmt->bindValue('new_expiry_date', $new_expiry_date, PDO::PARAM_STR);
                                $stmt->bindValue('new_pcid', $new_pcid, PDO::PARAM_INT);
                                $stmt->bindValue('temp_fee_id', $temp_fee_id, PDO::PARAM_INT);
                                $stmt->bindValue('new_total_cost', strval($new_total_cost), PDO::PARAM_STR);
                                $stmt->bindValue('new_dnsid', $new_dnsid, PDO::PARAM_INT);
                                $stmt->bindValue('new_ipid', $new_ipid, PDO::PARAM_INT);
                                $stmt->bindValue('new_function', $new_function, PDO::PARAM_STR);
                                $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                                $stmt->bindValue('new_autorenew', $new_autorenew, PDO::PARAM_INT);
                                $stmt->bindValue('new_privacy', $new_privacy, PDO::PARAM_INT);
                                $creation_type_id = $system->getCreationTypeId('Bulk Updater');
                                $stmt->bindValue('creation_type_id', $creation_type_id, PDO::PARAM_INT);
                                $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
                                $stmt->bindValue('new_active', $new_active, PDO::PARAM_INT);
                                $stmt->bindValue('temp_fee_fixed', $temp_fee_fixed, PDO::PARAM_INT);
                                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                                DomainMOD\DomainLedger::bindInsert($stmt, $time->userToday(), $pdo);
                                $stmt->execute();

                                $temp_fee_id = 0;

                                $temp_domain_id = $pdo->lastInsertId('id');
                                $history_op->created('domain', $temp_domain_id);

                                // The new domain's hosting services, the whole chosen set at once
                                if ($added_links) $added_links->set($temp_domain_id, $new_service_ids, array(), $timestamp);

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
                                            SET {$field} = :full_field
                                            WHERE domain_id = :domain_id");
                                        $stmt->bindValue('full_field', $new_custom_fields[$field] ?? '', PDO::PARAM_STR);
                                        $stmt->bindValue('domain_id', $temp_domain_id, PDO::PARAM_INT);
                                        $stmt->execute();

                                    }

                                }

                            } // finish cycling through domains here

                            $queryB = new DomainMOD\QueryBuild();

                            $sql = $queryB->missingFees('domains');
                            $_SESSION['s_missing_domain_fees'] = $system->checkForRows($sql);

                            $maint->updateSegments();

                            $maint->updateTlds();

                            $history_op->finish();

                            if ($pdo->InTransaction()) $pdo->commit();

                            $_SESSION['s_message_success'] .= _('Domains added') . '<BR>';
                            DomainMOD\Subdomains::lookLikeMessage($bulk_look_like);

                        } catch (DomainMOD\HostingServiceRefused $e) {

                            $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, $e->getMessage());
                            $submission_failed = 1;

                        } catch (Exception $e) {

                            if ($pdo->InTransaction()) $pdo->rollback();

                            $log_message = 'Unable to add domains';
                            $log_extra = array('Error' => $e);
                            $log->critical($log_message, $log_extra);

                            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                            throw $e;

                        } finally {

                            if ($new_service_ids) DomainMOD\Hosting::unlock($pdo);

                        }

                    }

                    if ($bulk_hostname_locked) DomainMOD\Subdomains::unlockHostnames($pdo);

                } elseif ($action == "FR") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_FR', $new_notes);
                        // Recording renewals reads the fees under the domain locks, so no fee change runs meanwhile
                        if ($bulk_record_renewals) $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));
                        $history_before = $bulk_history_capture($history_op, $domain_array);
                        $bulk_states_before = $bulk_decision_states($bulk_lock_ids($domain_array));

                        // Each record is renewed once, by its id, from its own expiry date: two records can share one
                        // name, and an update by name would write one record's new date onto both
                        $in_list = str_repeat('?, ', count($domain_array) - 1) . '?';
                        $sql = "SELECT id, domain, expiry_date, active, fee_id, privacy
                                FROM domains
                                WHERE domain IN (" . $in_list . ")
                                ORDER BY id";
                        $stmt = $pdo->prepare($sql);
                        $stmt->execute($domain_array);
                        $result = $stmt->fetchAll();

                        foreach ($result as $row) {

                            // February 29 renewed into a year that isn't a leap year becomes February 28 (Domain::getNewExpiry())
                            $new_expiry = $domain->getNewExpiry($row->expiry_date, $new_renewal_years);
                            if ($bulk_record_renewals && DomainMOD\DomainLedger::isRealDate((string) $row->expiry_date)
                                && !DomainMOD\DomainLedger::expiryFits($new_expiry)) {
                                $bulk_renewal_skipped[] = array($row->domain, DomainMOD\DomainLedger::expiryTooLateMessage());
                                continue;
                            }

                            $renewal_years_string = sprintf(ngettext('%s Year', '%s Years', $new_renewal_years), $new_renewal_years);

                            $new_notes_renewal = $timestamp_basic . ' - ' . sprintf(_('Domain Renewed For %s'), $renewal_years_string);

                            // A renewal sets the domain Active, which drops its redirect check when it was Expired or Sold
                            DomainMOD\RedirectCheck::bumpForStatus($pdo, array((int) $row->id), '1', 'id');

                            if ($new_notes != "") {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET expiry_date = :new_expiry,
                                        " . DomainMOD\DomainLedger::statusSql($pdo) . "
                                        notes = CONCAT(:new_notes, '\r\n\r\n', :new_notes_renewal, '\r\n\r\n', notes),
                                        active = '1',
                                        update_time = :update_time
                                    WHERE id = :domain_id");
                                $stmt->bindValue('new_expiry', $new_expiry, PDO::PARAM_STR);
                                $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                                $stmt->bindValue('new_notes_renewal', $new_notes_renewal, PDO::PARAM_LOB);
                                $stmt->bindValue('update_time', $timestamp, PDO::PARAM_STR);
                                $stmt->bindValue('domain_id', (int) $row->id, PDO::PARAM_INT);
                                DomainMOD\DomainLedger::bindStatus($stmt, 1, $time->userToday(), $pdo);
                                $stmt->execute();

                            } else {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET expiry_date = :new_expiry,
                                        " . DomainMOD\DomainLedger::statusSql($pdo) . "
                                        notes = CONCAT(:new_notes_renewal, '\r\n\r\n', notes),
                                        active = '1',
                                        update_time = :update_time
                                    WHERE id = :domain_id");
                                $stmt->bindValue('new_expiry', $new_expiry, PDO::PARAM_STR);
                                $stmt->bindValue('new_notes_renewal', $new_notes_renewal, PDO::PARAM_LOB);
                                $stmt->bindValue('update_time', $timestamp, PDO::PARAM_STR);
                                $stmt->bindValue('domain_id', (int) $row->id, PDO::PARAM_INT);
                                DomainMOD\DomainLedger::bindStatus($stmt, 1, $time->userToday(), $pdo);
                                $stmt->execute();

                            }

                            // Its Renewal row, from the domain as it was before the update (a Sold one made Active isn't recorded)
                            if ($bulk_record_renewals) {
                                $bulk_reason = DomainMOD\DomainLedger::bulkRenewal($pdo, $history_op, array('id' => (int) $row->id,
                                    'active' => $row->active, 'expiry_date' => $row->expiry_date, 'fee_id' => $row->fee_id,
                                    'privacy' => $row->privacy), $new_expiry, $new_renewal_years, $bulk_renewal_rates,
                                    $bulk_renewal_booked, $_SESSION['s_user_id'], $time->userToday(), $timestamp);
                                if ($bulk_reason !== '') $bulk_renewal_skipped[] = array($row->domain, $bulk_reason);
                            }

                        }

                        $bulk_states_after = $bulk_decision_states(array_keys($bulk_states_before));
                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains Fully Renewed') . '<BR>';
                        $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . $bulk_moved_line($bulk_states_before, $bulk_states_after);
                        if ($bulk_record_renewals) {
                            $_SESSION['s_message_success'] .= htmlspecialchars($bulk_renewal_skipped ? _('Renewals recorded in Profit and Loss, apart from those listed below.') : _('Renewals recorded in Profit and Loss.'), ENT_QUOTES, 'UTF-8') . '<BR>';
                            foreach ($bulk_renewal_skipped as $bulk_skip) {
                                $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . '<bdi>' . htmlspecialchars($bulk_skip[0], ENT_QUOTES, 'UTF-8')
                                    . '</bdi>: ' . htmlspecialchars($bulk_skip[1], ENT_QUOTES, 'UTF-8') . '<BR>';
                            }
                        }

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to fully renew domains';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "CPC") {

                    if ($new_pcid === 0) {

                        $form->addFieldError('new_pcid', sprintf(_('Please choose the new %s'), _('Category')));
                        $submission_failed = 1;

                    } else {

                        try {

                            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                            $pdo->beginTransaction();

                            // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_CPC', $new_notes);
                            $history_before = $bulk_history_capture($history_op, $domain_array);

                            if ($new_notes != "") {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET cat_id  = :new_pcid,
                                        notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                        update_time = :update_time
                                    WHERE domain = :each_domain");
                                $stmt->bindValue('new_pcid', $new_pcid, PDO::PARAM_INT);
                                $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                                $stmt->bindValue('update_time', $timestamp, PDO::PARAM_STR);
                                $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                                foreach ($domain_array as $bind_each_domain) {

                                    $stmt->execute();

                                }

                            } else {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET cat_id  = :new_pcid,
                                        update_time = :timestamp
                                    WHERE domain = :each_domain");
                                $stmt->bindValue('new_pcid', $new_pcid, PDO::PARAM_INT);
                                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                                $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                                foreach ($domain_array as $bind_each_domain) {

                                    $stmt->execute();

                                }

                            }

                            $history_op->compare($history_before);
                            $history_op->finish();

                            if ($pdo->InTransaction()) $pdo->commit();

                            $_SESSION['s_message_success'] .= _('Category Changed') . '<BR>';

                        } catch (Exception $e) {

                            if ($pdo->InTransaction()) $pdo->rollback();

                            $log_message = 'Unable to change category';
                            $log_extra = array('Error' => $e);
                            $log->critical($log_message, $log_extra);

                            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                            throw $e;

                        }

                    }

                } elseif ($action == "CDNS") {

                    if ($new_dnsid === 0) {

                        $form->addFieldError('new_dnsid', sprintf(_('Please choose the new %s'), _('DNS Profile')));
                        $submission_failed = 1;

                    } else {

                        try {

                            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                            $pdo->beginTransaction();

                            // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_CDNS', $new_notes);
                            $history_before = $bulk_history_capture($history_op, $domain_array);

                            if ($new_notes != "") {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET dns_id  = :new_dnsid,
                                        notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                        update_time = :timestamp
                                    WHERE domain = :each_domain");
                                $stmt->bindValue('new_dnsid', $new_dnsid, PDO::PARAM_INT);
                                $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                                $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                                foreach ($domain_array as $bind_each_domain) {

                                    $stmt->execute();

                                }

                            } else {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET dns_id  = :new_dnsid,
                                        update_time = :timestamp
                                    WHERE domain = :each_domain");
                                $stmt->bindValue('new_dnsid', $new_dnsid, PDO::PARAM_INT);
                                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                                $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                                foreach ($domain_array as $bind_each_domain) {

                                    $stmt->execute();

                                }

                            }

                            $history_op->compare($history_before);
                            $history_op->finish();

                            if ($pdo->InTransaction()) $pdo->commit();

                            // The listed domains' live DNS states, worked out again one domain at a time
                            DomainMOD\LiveDns::recompareMany($pdo, $bulk_known_ids ? array_merge(...array_values($bulk_known_ids)) : array());

                            $_SESSION['s_message_success'] .= _('DNS Profile Changed') . '<BR>';

                        } catch (Exception $e) {

                            if ($pdo->InTransaction()) $pdo->rollback();

                            $log_message = 'Unable to change DNS profile';
                            $log_extra = array('Error' => $e);
                            $log->critical($log_message, $log_extra);

                            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                            throw $e;

                        }

                    }

                } elseif ($action == "CIP") {

                    if ($new_ipid === 0) {

                        $form->addFieldError('new_ipid', sprintf(_('Please choose the new %s'), _('IP Address')));
                        $submission_failed = 1;

                    } else {

                        try {

                            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                            $pdo->beginTransaction();

                            // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_CIP', $new_notes);
                            $history_before = $bulk_history_capture($history_op, $domain_array);

                            if ($new_notes != "") {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET ip_id  = :new_ipid,
                                        notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                        update_time = :timestamp
                                    WHERE domain = :each_domain");
                                $stmt->bindValue('new_ipid', $new_ipid, PDO::PARAM_INT);
                                $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                                $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                                foreach ($domain_array as $bind_each_domain) {

                                    $stmt->execute();

                                }

                            } else {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET ip_id  = :new_ipid,
                                        update_time = :timestamp
                                    WHERE domain = :each_domain");
                                $stmt->bindValue('new_ipid', $new_ipid, PDO::PARAM_INT);
                                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                                $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                                foreach ($domain_array as $bind_each_domain) {

                                    $stmt->execute();

                                }

                            }

                            $history_op->compare($history_before);
                            $history_op->finish();

                            if ($pdo->InTransaction()) $pdo->commit();

                            // The listed domains' live DNS states, worked out again one domain at a time
                            DomainMOD\LiveDns::recompareMany($pdo, $bulk_known_ids ? array_merge(...array_values($bulk_known_ids)) : array());

                            $_SESSION['s_message_success'] .= _('IP Address Changed') . '<BR>';

                        } catch (Exception $e) {

                            if ($pdo->InTransaction()) $pdo->rollback();

                            $log_message = 'Unable to change IP address';
                            $log_extra = array('Error' => $e);
                            $log->critical($log_message, $log_extra);

                            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                            throw $e;

                        }

                    }

                } elseif ($action == "AN") {

                    if ($new_notes == "") {

                        $form->addFieldError('new_notes', _('Enter the new Note'));
                        $submission_failed = 1;

                    } else {

                        try {

                            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                            $pdo->beginTransaction();

                            // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_AN', $new_notes);
                            $history_before = $bulk_history_capture($history_op, $domain_array);

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                            $history_op->compare($history_before);
                            $history_op->finish();

                            if ($pdo->InTransaction()) $pdo->commit();

                            $_SESSION['s_message_success'] .= _('Note added') . '<BR>';

                        } catch (Exception $e) {

                            if ($pdo->InTransaction()) $pdo->rollback();

                            $log_message = 'Unable to add note';
                            $log_extra = array('Error' => $e);
                            $log->critical($log_message, $log_extra);

                            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                            throw $e;

                        }

                    }

                } elseif ($action == "CRA") {

                    if ($new_raid === 0) {

                        $form->addFieldError('new_raid', sprintf(_('Please choose the new %s'), _('Registrar Account')));
                        $submission_failed = 1;

                    } else {

                        try {

                            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                            $pdo->beginTransaction();

                            // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_CRA', $new_notes);
                            $history_before = $bulk_history_capture($history_op, $domain_array);

                            $stmt = $pdo->prepare("
                                SELECT ra.id AS ra_id, ra.username, r.id AS r_id, r.name AS r_name, o.id AS o_id, o.name AS o_name
                                FROM registrar_accounts AS ra, registrars AS r, owners AS o
                                WHERE ra.registrar_id = r.id
                                  AND ra.owner_id = o.id
                                  AND ra.id = :new_raid
                                GROUP BY r.name, o.name, ra.username
                                ORDER BY r.name ASC, o.name ASC, ra.username ASC");
                            $stmt->bindValue('new_raid', $new_raid, PDO::PARAM_INT);
                            $stmt->execute();
                            $result = $stmt->fetch();
                            $stmt->closeCursor();

                            if (!$result) {

                                // the account was deleted while the form was open (or the form was changed), so nothing is saved
                                if ($pdo->InTransaction()) $pdo->rollback();
                                $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('The registrar account you chose no longer exists. Please choose another one.') . '<BR>';
                                header("Location: index.php?action=" . urlencode($action) . "");
                                exit;

                            }

                            $new_registrar_account_id = $result->ra_id;
                            $new_username = $result->username;
                            $new_registrar_id = $result->r_id;
                            $new_registrar_name = $result->r_name;
                            $new_owner_id = $result->o_id;
                            $new_owner_name = $result->o_name;

                            if ($new_notes != "") {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET owner_id = :new_owner_id,
                                        registrar_id = :new_registrar_id,
                                        account_id = :new_registrar_account_id,
                                        notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                        update_time = :timestamp
                                    WHERE domain = :each_domain");
                                $stmt->bindValue('new_owner_id', $new_owner_id, PDO::PARAM_INT);
                                $stmt->bindValue('new_registrar_id', $new_registrar_id, PDO::PARAM_INT);
                                $stmt->bindValue('new_registrar_account_id', $new_registrar_account_id, PDO::PARAM_INT);
                                $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                                $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                                foreach ($domain_array as $bind_each_domain) {

                                    $stmt->execute();

                                }

                            } else {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET owner_id = :new_owner_id,
                                        registrar_id = :new_registrar_id,
                                        account_id = :new_registrar_account_id,
                                        update_time = :timestamp
                                    WHERE domain = :each_domain");
                                $stmt->bindValue('new_owner_id', $new_owner_id, PDO::PARAM_INT);
                                $stmt->bindValue('new_registrar_id', $new_registrar_id, PDO::PARAM_INT);
                                $stmt->bindValue('new_registrar_account_id', $new_registrar_account_id, PDO::PARAM_INT);
                                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                                $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                                foreach ($domain_array as $bind_each_domain) {

                                    $stmt->execute();

                                }

                            }

                            /*
                             * The domains' fees by the shared rules (see DomainMOD\FeeAssign::resolve()): a domain that
                             * stays with its registrar keeps its valid fee, and one that moves to another registrar gets
                             * that registrar's fee for its TLD (the one most of its domains use, the lowest id on a tie),
                             * or none, with every cost worked out again from its fee
                             */
                            $fee_scope = array();
                            foreach (array_values($domain_array) as $n => $each_domain) $fee_scope['fee_domain_' . $n] = (string) $each_domain;
                            DomainMOD\FeeAssign::resolve($pdo, 'domain', " AND domain IN (:" . implode(', :', array_keys($fee_scope)) . ")", $fee_scope);

                            $queryB = new DomainMOD\QueryBuild();

                            $sql = $queryB->missingFees('domains');
                            $_SESSION['s_missing_domain_fees'] = $system->checkForRows($sql);

                            $history_op->compare($history_before);
                            $history_op->finish();

                            if ($pdo->InTransaction()) $pdo->commit();

                            $_SESSION['s_message_success'] .= _('Registrar Account Changed') . '<BR>';

                        } catch (Exception $e) {

                            if ($pdo->InTransaction()) $pdo->rollback();

                            $log_message = 'Unable to change registrar account';
                            $log_extra = array('Error' => $e);
                            $log->critical($log_message, $log_extra);

                            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                            throw $e;

                        }

                    }

                } elseif (in_array($action, $bulk_service_actions, true)) {

                    /*
                     * Change Hosting Services (CWH) gives every listed domain exactly the services chosen (none clears
                     * them), Add a Hosting Service (AWH) adds one without touching a domain's others, and Remove a
                     * Hosting Service (RWH) takes one away. Each holds the hosting lock, taken before the transaction, so
                     * a service delete can't slip between the checks and the writes (see DomainMOD\Hosting). The listed
                     * domains are locked, then their link rows, then everything is checked before anything is written.
                     * A note typed on the form is added to every listed domain's notes, and every listed domain's
                     * update time is set, whether or not its links change.
                     */
                    $one_service = $action != 'CWH';
                    // Add and Remove a Hosting Service have a single-choice menu, named new_service_id
                    $service_field = $one_service ? 'new_service_id' : DomainMOD\DomainHostingLinks::FIELD;
                    if ($new_service_ids === null || ($one_service && count($new_service_ids) !== 1)) {

                        $form->addFieldError($service_field, $new_service_ids === null
                            ? DomainMOD\Hosting::serviceGoneMessage() : ($action == 'RWH'
                                ? sprintf(_('Please choose the %s to remove'), _('Hosting Service'))
                                : sprintf(_('Please choose the new %s'), _('Hosting Service'))));
                        $submission_failed = 1;

                    } elseif (!DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {

                        $_SESSION['s_message_danger'] .= DomainMOD\Hosting::busyMessage() . '<BR>';
                        $submission_failed = 1;

                    } else {

                        try {

                            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                            $pdo->beginTransaction();

                            // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory).
                            // Change Hosting Services has its own source name, since the old Change Hosting Service's
                            // rows (bulk_CWH) set a single service.
                            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'],
                                'bulk_' . ($action == 'CWH' ? 'CWHS' : $action), $new_notes);
                            $history_before = $bulk_history_capture($history_op, $domain_array);
                            // The listed domains' ids, locked in id order (again, when the capture above locked them)
                            $service_domain_ids = $bulk_lock_ids($domain_array);

                            $domain_links = new DomainMOD\DomainHostingLinks($pdo);
                            $current_links = $domain_links->lockedForDomains($service_domain_ids);
                            $chosen_id = $one_service ? (int) $new_service_ids[0] : 0;

                            // A cancelled service is refused for the whole batch unless every listed domain already has it.
                            // Remove a Hosting Service can take away any service a domain has, cancelled ones included.
                            if ($action != 'RWH') {
                                $on_every_domain = null;
                                foreach ($current_links as $links_now) {
                                    $on_every_domain = $on_every_domain === null ? $links_now : array_values(array_intersect($on_every_domain, $links_now));
                                }
                                $service_errors = DomainMOD\Hosting::servicesErrors($pdo, $new_service_ids, (array) $on_every_domain);
                                if ($service_errors) {
                                    $pdo->rollback();
                                    throw new DomainMOD\HostingServiceRefused(reset($service_errors));
                                }
                            }

                            // No listed domain may end up with more than the most services a domain can have, though one
                            // already over it (from a restored dump) can still lose services (see DomainHostingLinks::overLimit())
                            if ($action == 'CWH') {
                                foreach ($current_links as $links_now) {
                                    if (DomainMOD\DomainHostingLinks::overLimit($new_service_ids, $links_now)) {
                                        $pdo->rollback();
                                        throw new DomainMOD\HostingServiceRefused(DomainMOD\DomainHostingLinks::limitMessage());
                                    }
                                }
                            } elseif ($action == 'AWH') {
                                $at_limit = array();
                                foreach ($current_links as $domain_id => $links_now) {
                                    if (!in_array($chosen_id, $links_now, true) && count($links_now) + 1 > DomainMOD\DomainHostingLinks::MAX_SERVICES) {
                                        $at_limit[] = $domain_id;
                                    }
                                }
                                if ($at_limit) {
                                    $limit_names = $pdo->query("SELECT domain FROM domains WHERE id IN (" . implode(',', array_slice($at_limit, 0, 10)) . ") ORDER BY domain")->fetchAll(PDO::FETCH_COLUMN);
                                    $pdo->rollback();
                                    throw new DomainMOD\HostingServiceRefused(DomainMOD\DomainHostingLinks::limitMessage() . ' '
                                        . sprintf(ngettext('This domain already has that many: %s', 'These domains already have that many: %s', count($at_limit)),
                                            implode(', ', $limit_names) . (count($at_limit) > 10 ? ', ...' : '')));
                                }
                            }

                            // The links, each domain's change recorded as one change to its set. All three actions write
                            // every domain's rows in a few chunked statements, and the history is written in chunks too,
                            // so a large batch holds the hosting lock briefly.
                            $link_changes = array();
                            foreach ($current_links as $domain_id => $links_now) {
                                if ($action == 'CWH') {
                                    $links_after = $new_service_ids;
                                } elseif ($action == 'AWH') {
                                    $links_after = array_merge($links_now, array($chosen_id));
                                } else {
                                    $links_after = array_values(array_diff($links_now, array($chosen_id)));
                                }
                                if (DomainMOD\DomainHostingLinks::sameIds($links_now, $links_after)) continue;
                                $link_changes[$domain_id] = array($links_now, $links_after);
                            }
                            if ($action == 'CWH' && $link_changes) {
                                $domain_links->setMany(array_map(function ($change) {
                                    return array($change[1], $change[0]);
                                }, $link_changes), $timestamp);
                            } elseif ($action == 'AWH' && $link_changes) {
                                $domain_links->add(array_keys($link_changes), $chosen_id, $current_links, $timestamp);
                            } elseif ($action == 'RWH' && $link_changes) {
                                $domain_links->remove(array_keys($link_changes), $chosen_id);
                            }
                            $history_op->recordServicesMany($link_changes);

                            // The note, and the update time, on every listed domain
                            foreach (array_chunk($service_domain_ids, 1000) as $id_chunk) {
                                if ($new_notes != "") {
                                    $stmt = $pdo->prepare("
                                        UPDATE domains
                                        SET notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                            update_time = :timestamp
                                        WHERE id IN (" . implode(',', $id_chunk) . ")");
                                    $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                                } else {
                                    $stmt = $pdo->prepare("
                                        UPDATE domains
                                        SET update_time = :timestamp
                                        WHERE id IN (" . implode(',', $id_chunk) . ")");
                                }
                                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                                $stmt->execute();
                            }

                            $history_op->compare($history_before);
                            $history_op->finish();

                            if ($pdo->InTransaction()) $pdo->commit();

                            if ($action == 'CWH') {
                                $_SESSION['s_message_success'] .= _('Hosting Services Changed') . '<BR>';
                            } elseif ($action == 'AWH') {
                                $_SESSION['s_message_success'] .= _('Hosting Service Added') . '<BR>';
                            } else {
                                $_SESSION['s_message_success'] .= _('Hosting Service Removed') . '<BR>';
                            }

                        } catch (DomainMOD\HostingServiceRefused $e) {

                            $form->addFieldError($service_field, $e->getMessage());
                            $submission_failed = 1;

                        } catch (Exception $e) {

                            if ($pdo->InTransaction()) $pdo->rollback();

                            $log_message = 'Unable to change hosting services';
                            $log_extra = array('Error' => $e);
                            $log->critical($log_message, $log_extra);

                            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                            throw $e;

                        } finally {

                            DomainMOD\Hosting::unlock($pdo);

                        }

                    }

                } elseif ($action == "DD" && ($bulk_delete_refusal = DomainMOD\DomainInvesting::deleteRefusal($pdo)) !== '') {

                    // A domain investing table that needs repair (see DomainMOD\DomainInvesting::deleteRefusal()), so
                    // nothing is confirmed or deleted
                    $_SESSION['s_message_danger'] .= $bulk_delete_refusal . '<BR>';
                    $submission_failed = 1;

                } elseif ($action == "DD" && DomainMOD\BulkDeleteConfirm::posted($_POST[DomainMOD\BulkDeleteConfirm::FIELD] ?? null) === '') {

                    // Nothing is deleted until the list is confirmed: this post shows what it matched, to check
                    $bulk_confirm = $bulk_delete_summary($domain_array);

                } elseif ($action == "DD") {

                    $bulk_posted_fingerprint = DomainMOD\BulkDeleteConfirm::posted($_POST[DomainMOD\BulkDeleteConfirm::FIELD]);
                    $bulk_list_changed = false;

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_DD', $new_notes);

                        $unlinked_ssl_certs = 0;

                        // The listed domains, locked in ascending id order (see $bulk_lock_ids)
                        $domain_id_list = $bulk_lock_ids($domain_array);

                        if ($domain_id_list) {

                            // Each domain's delete row, with a snapshot read under its lock, then its SSL certificates, which are
                            // kept without a domain: locked after the domains, a page at a time, each recorded going from its
                            // domain to none (while the domains' names can still be read)
                            // In the order they were pasted (the domains are all locked already, and the known certificates
                            // are locked first, by id)
                            $pasted_ids = $bulk_pasted_order($domain_id_list, $domain_array);
                            $history_op->deleting('domain', $pasted_ids, true);
                            // Their subdomains go first, each recorded, locked after the domains and before the
                            // certificates' unlink (see DomainMOD\Subdomains::deleteForDomains())
                            $deleted_subdomains = (new DomainMOD\Subdomains($pdo))->deleteForDomains($domain_id_list, $history_op, $bulk_known_ssl_ids);
                            $unlinked_ssl_certs = $domain->unlinkSslCertificatesRecorded($pasted_ids, $history_op, $bulk_known_ssl_ids, true);

                        }

                        // What the confirm page showed, against what's locked now (see DomainMOD\BulkDeleteConfirm):
                        // anything else deletes nothing (the rollback undoes the steps above), and the confirm page is
                        // shown again
                        $bulk_list_changed = !DomainMOD\BulkDeleteConfirm::matches($bulk_posted_fingerprint,
                            DomainMOD\BulkDeleteConfirm::fingerprint($domain_id_list, $deleted_subdomains ?? 0, $unlinked_ssl_certs,
                                DomainMOD\DomainInvesting::tableExists($pdo, 'domain_offers', 'domain_id')));

                        if ($domain_id_list && !$bulk_list_changed) {

                            $in_list = str_repeat('?, ', count($domain_id_list) - 1) . '?';

                            $sql = "DELETE FROM domains
                                    WHERE id IN (" . $in_list . ")";
                            $stmt = $pdo->prepare($sql);
                            $stmt->execute($domain_id_list);

                            $sql = "DELETE FROM domain_field_data
                                    WHERE domain_id IN (" . $in_list . ")";
                            $stmt = $pdo->prepare($sql);
                            $stmt->execute($domain_id_list);

                            // The Refresh Domains task's schedules for them, and their stored live DNS checks (their
                            // history stays)
                            (new DomainMOD\DomainRefresh())->deleteStatus($domain_id_list);
                            DomainMOD\SslFind::deleteStatus($pdo, $domain_id_list);
                            DomainMOD\LiveDns::deleteRows($pdo, $domain_id_list);
                            DomainMOD\RedirectCheck::deleteRows($pdo, $domain_id_list);
                            // and their hosting links (their delete rows' snapshots list them)
                            if ($links_available) (new DomainMOD\DomainHostingLinks($pdo))->deleteForDomains($domain_id_list);
                            // and their listings and offers (see DomainMOD\DomainInvesting::deleteForDomains())
                            DomainMOD\DomainInvesting::deleteForDomains($pdo, $domain_id_list);


                        }

                        if ($bulk_list_changed) {

                            $pdo->rollback();

                        } else {

                            $maint->updateSegments();

                            $history_op->finish();

                            if ($pdo->InTransaction()) $pdo->commit();

                            $_SESSION['s_message_success'] .= _('Domains Deleted') . '<BR>';

                            if (($deleted_subdomains ?? 0) > 0) {
                                // TRANSLATORS: %s is the number of subdomains deleted with the domains.
                                $_SESSION['s_message_success'] .= sprintf(ngettext('%s subdomain was deleted with them.', '%s subdomains were deleted with them.', $deleted_subdomains), number_format($deleted_subdomains)) . '<BR>';
                            }

                            if ($unlinked_ssl_certs > 0) {
                                // TRANSLATORS: %s is the number of SSL certificates that were linked to the deleted domain or domains.
                                $_SESSION['s_message_success'] .= sprintf(ngettext('%s SSL certificate was kept without a domain.', '%s SSL certificates were kept without a domain.', $unlinked_ssl_certs), number_format($unlinked_ssl_certs)) . '<BR>';
                            }

                        }

                    } catch (DomainMOD\DomainDeleteRefused $e) {

                        // A domain investing table that came to need repair since the check above (see
                        // DomainMOD\DomainInvesting::deleteRefusal()): nothing is deleted
                        if ($pdo->InTransaction()) $pdo->rollback();
                        $_SESSION['s_message_danger'] .= $e->getMessage() . '<BR>';
                        $submission_failed = 1;

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to delete domains';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                    if ($bulk_list_changed) {

                        // The confirm page again, as the list matches now, with the message saying why, or the form with
                        // its missing-domains error when a name on it is gone
                        list($missing_to_display, $missing_count) = $domain->findMissingDomains($domain_array);
                        if ($missing_count > 0) {
                            $form->addFieldError('raw_domain_list', $domain->missingDomainsMessage($missing_to_display, $missing_count));
                            $submission_failed = 1;
                        } else {
                            $_SESSION['s_message_danger'] .= DomainMOD\BulkDeleteConfirm::changedMessage() . '<BR>';
                            $bulk_confirm = $bulk_delete_summary($domain_array);
                        }

                    }

                } elseif ($action == "E") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_E', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        // The listed domains' ids, locked in id order (again, as the capture above locked them), so the rows
                        // written are the rows captured, then the status write Renew or Drop's Mark as Expired shares (see
                        // DomainMOD\Domain::writeExpired(), which also drops their redirect checks and appends the note)
                        DomainMOD\Domain::writeExpired($pdo, $bulk_lock_ids($domain_array), $timestamp, $time->userToday(), $new_notes);

                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains marked as expired') . '<BR>';

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to mark domains as expired';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "S") {

                    /*
                     * The optional Sale Date (Profit and Loss, see DomainMOD\DomainLedger), only while the ledger is there,
                     * since its check reads the domains' Purchase rows. It's the closing date of the domains this action
                     * newly marks Sold, each checked under its lock against its latest Purchase. Without it (or without the
                     * ledger), the closing date is today, as for the other status actions.
                     */
                    $bulk_sale_date = $bulk_ledger && $new_bulk_sale_date !== '' ? $new_bulk_sale_date : '';
                    // A Sale Date entered on a form drawn while Profit and Loss was there, which has gone since (its table
                    // needs repair), is refused rather than closing the domains today instead
                    if (!$bulk_ledger && is_string($_POST['new_bulk_sale_date'] ?? null) && trim($_POST['new_bulk_sale_date']) !== '') {
                        $_SESSION['s_message_danger'] .= DomainMOD\DomainLedger::unavailableMessage($pdo) . '<BR>';
                        $submission_failed = 1;
                    } elseif ($bulk_sale_date !== '' && !DomainMOD\DomainLedger::dateInRange($bulk_sale_date, $time->userToday())) {
                        /* TRANSLATORS: %1$s is the earliest date that can be saved, 1985-01-01, and %2$s is today's date. */
                        $form->addFieldError('new_bulk_sale_date', sprintf(_('Enter a date from %1$s to %2$s, as YYYY-MM-DD.'),
                            DomainMOD\DomainLedger::EARLIEST_DATE, $time->userToday()));
                        $submission_failed = 1;
                    }

                    if (($submission_failed ?? 0) != 1) {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_S', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        /*
                         * The listed records, by their locked ids (two records can share a name, and only the ones that
                         * pass are changed): with a Sale Date, a domain already Sold keeps its closing date, and one whose
                         * latest Purchase is after the date is left unchanged, each listed in the result
                         */
                        $bulk_sold_ids = $bulk_lock_ids($domain_array);
                        $bulk_sold_skipped = array();
                        if ($bulk_sale_date !== '' && $bulk_sold_ids) {
                            $bulk_states = $pdo->query("
                                SELECT id, domain, active
                                FROM domains
                                WHERE id IN (" . implode(',', array_map('intval', $bulk_sold_ids)) . ")
                                ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
                            $bulk_sold_ids = array();
                            foreach ($bulk_states as $bulk_state) {
                                if ((int) $bulk_state['active'] === DomainMOD\DomainLedger::STATUS_SOLD) {
                                    $bulk_sold_skipped[] = array($bulk_state['domain'], _("Already sold, so its closing date wasn't changed."));
                                    $bulk_sold_ids[] = (int) $bulk_state['id'];
                                    continue;
                                }
                                $bulk_latest = DomainMOD\DomainLedger::latestPurchase(DomainMOD\DomainLedger::rowsForDomain($pdo, (int) $bulk_state['id'], 'update'));
                                if ($bulk_latest !== null && strcmp($bulk_sale_date, (string) $bulk_latest['date']) < 0) {
                                    $bulk_sold_skipped[] = array($bulk_state['domain'], _("The Sale Date is before this domain's latest purchase."));
                                    continue;
                                }
                                $bulk_sold_ids[] = (int) $bulk_state['id'];
                            }
                        }

                        // A status into or out of Expired or Sold drops the domains' redirect checks (see DomainMOD\RedirectCheck)
                        if ($bulk_sold_ids) DomainMOD\RedirectCheck::bumpForStatus($pdo, $bulk_sold_ids, '10', 'id');

                        $stmt = $pdo->prepare("
                            UPDATE domains
                            SET " . DomainMOD\DomainLedger::statusSql($pdo) . "active = '10',
                                " . ($bulk_investing ? "for_sale = '0'," : "") . "
                                " . ($new_notes != "" ? "notes = CONCAT(:new_notes, '\r\n\r\n', notes)," : "") . "
                                update_time = :timestamp
                            WHERE id = :each_id");
                        if ($new_notes != "") $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                        $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                        DomainMOD\DomainLedger::bindStatus($stmt, 10, $bulk_sale_date !== '' ? $bulk_sale_date : $time->userToday(), $pdo);
                        $stmt->bindParam('each_id', $bind_each_id, PDO::PARAM_INT);

                        foreach ($bulk_sold_ids as $bind_each_id) {

                            $stmt->execute();

                        }

                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains marked as sold') . '<BR>';
                        foreach ($bulk_sold_skipped as $bulk_skip) {
                            $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . '<bdi>' . htmlspecialchars($bulk_skip[0], ENT_QUOTES, 'UTF-8')
                                . '</bdi>: ' . htmlspecialchars($bulk_skip[1], ENT_QUOTES, 'UTF-8') . '<BR>';
                        }

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to mark domains as sold';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                    }

                } elseif ($action == "SRD" && !$bulk_decision) {

                    // A form drawn before Renew or Drop's database update was undone (a restore of an older backup)
                    $_SESSION['s_message_danger'] .= DomainMOD\DomainInvesting::unavailableMessage() . '<BR>';
                    $submission_failed = 1;

                } elseif ($action == "SRD") {

                    // The choice, checked before anything is locked, and refused as a whole when the form was drawn before a
                    // restore, checked again once the Change History has taken the shared restore lock
                    if ($new_renewal_decision === -1) {
                        $form->addFieldError('new_renewal_decision', _('Choose the Renewal Decision'));
                        $submission_failed = 1;
                    } elseif (!DomainMOD\DomainInvesting::generationHolds($_POST['new_decision_generation'] ?? '')) {
                        // The form shows again without a choice, so it's made again for the restored domains
                        $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
                        $new_renewal_decision = -1;
                        $submission_failed = 1;
                    }

                    if (($submission_failed ?? 0) != 1) {

                        try {

                            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                            $pdo->beginTransaction();

                            // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_SRD', $new_notes);
                            if (!DomainMOD\DomainInvesting::generationHolds($_POST['new_decision_generation'] ?? '')) {
                                throw new DomainMOD\RenewalDecisionRefused(DomainMOD\RestoreGeneration::changedMessage());
                            }
                            $history_before = $bulk_history_capture($history_op, $domain_array);
                            // The listed domains' ids, locked in id order (again, as the capture above locked them), so the
                            // rows written are the rows captured
                            $bulk_ids = $bulk_lock_ids($domain_array);

                            // Each domain gets the decision for its own expiry date, read under its lock. Sold and Expired
                            // domains, and domains whose expiry date isn't set, are skipped and listed.
                            $bulk_rows = array();
                            foreach (array_chunk($bulk_ids, 1000) as $bulk_chunk) {
                                $stmt = $pdo->prepare("
                                    SELECT id, domain, active, expiry_date
                                    FROM domains
                                    WHERE id IN (" . implode(', ', array_fill(0, count($bulk_chunk), '?')) . ")
                                    ORDER BY id
                                    FOR UPDATE");
                                $stmt->execute($bulk_chunk);
                                foreach ($stmt->fetchAll() as $row) $bulk_rows[(int) $row->id] = $row;
                            }
                            $bulk_skipped = array();
                            $bulk_marked = array();
                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET renewal_decision = :renewal_decision,
                                    renewal_decision_expiry = expiry_date,
                                    renewal_decision_date = :renewal_decision_date,
                                    " . ($new_notes != "" ? "notes = CONCAT(:new_notes, '\r\n\r\n', notes)," : "") . "
                                    update_time = :timestamp
                                WHERE id = :domain_id");
                            foreach ($bulk_pasted_order(array_keys($bulk_rows), $domain_array) as $bulk_id) {
                                $row = $bulk_rows[$bulk_id];
                                if (!DomainMOD\RenewalDecision::isLive($row->active) || !DomainMOD\RenewalDecision::isSetDate($row->expiry_date)) {
                                    $bulk_skipped[] = $row->domain;
                                    continue;
                                }
                                $bulk_params = array('renewal_decision' => $new_renewal_decision, 'renewal_decision_date' => $time->userToday(),
                                    'timestamp' => $timestamp, 'domain_id' => $bulk_id);
                                if ($new_notes != "") $bulk_params['new_notes'] = $new_notes;
                                $stmt->execute($bulk_params);
                                $bulk_marked[] = array($row->domain, (string) $row->expiry_date);
                            }

                            // Nothing a segment reads changes, so the segments' saved results are left as they are

                            $history_op->compare($history_before);
                            $history_op->finish();

                            if ($pdo->InTransaction()) $pdo->commit();

                            // Each marked domain with the expiry date its decision applies to, so one whose date moved since
                            // the user looked is easy to spot
                            if ($bulk_marked) $_SESSION['s_message_success'] .= _('Renewal decisions set') . '<BR>';
                            $bulk_label = DomainMOD\RenewalDecision::choices()[$new_renewal_decision];
                            foreach ($bulk_marked as $bulk_mark) {
                                /* TRANSLATORS: %1$s is a domain, %2$s its renewal decision (Renew, Drop, or Undecided), and %3$s the expiry date the decision is for, such as 2026-12-20. */
                                $_SESSION['s_message_success'] .= htmlspecialchars(sprintf(_('%1$s: %2$s, for the renewal due %3$s'), $bulk_mark[0], $bulk_label, $bulk_mark[1]), ENT_QUOTES, 'UTF-8') . '<BR>';
                            }
                            if ($bulk_skipped) {
                                $_SESSION['s_message_warning'] .= sprintf(ngettext("%s domain was skipped, since it's Sold or Expired, or its expiry date isn't set:",
                                    "%s domains were skipped, since they're Sold or Expired, or their expiry date isn't set:", count($bulk_skipped)), number_format(count($bulk_skipped)))
                                    . ' ' . htmlentities(implode(', ', $bulk_skipped), ENT_QUOTES, 'UTF-8') . '<BR>';
                            }

                        } catch (DomainMOD\RenewalDecisionRefused $e) {

                            // A restore ran after the form was drawn: nothing was written, and the form shows again without
                            // a choice, so it's made again for the restored domains
                            if ($pdo->InTransaction()) $pdo->rollback();
                            $_SESSION['s_message_danger'] .= $e->getMessage() . '<BR>';
                            $new_renewal_decision = -1;
                            $submission_failed = 1;

                        } catch (Exception $e) {

                            if ($pdo->InTransaction()) $pdo->rollback();

                            $log_message = 'Unable to set the renewal decisions';
                            $log_extra = array('Error' => $e);
                            $log->critical($log_message, $log_extra);

                            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                            throw $e;

                        }

                    }

                } elseif (($action == "MFS" || $action == "RFS") && !$bulk_investing) {

                    // A form drawn before the 5.01.0 database update was undone (a restore of an older backup)
                    $_SESSION['s_message_danger'] .= DomainMOD\DomainInvesting::unavailableMessage() . '<BR>';
                    $submission_failed = 1;

                } elseif ($action == "MFS") {

                    // The prices and listings, checked before anything is locked, and refused as a whole when the form was
                    // drawn before a restore (its ids may name other marketplaces now)
                    $bulk_marketplaces = DomainMOD\DomainInvesting::marketplaces($pdo);
                    $bulk_save = array('0.00', '0.00', 0, array());
                    if ($bulk_for_sale_stale) {
                        $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
                        $submission_failed = 1;
                    } else {
                        $bulk_save = DomainMOD\DomainInvesting::checkedState($form, array('on' => 1,
                            'asking' => $new_set_prices ? $new_asking_price : '', 'min' => $new_set_prices ? $new_min_offer : '',
                            'currency_id' => $new_sale_currency_id, 'listings' => $new_listed), $bulk_marketplaces,
                            array_column(DomainMOD\DomainInvesting::currencies($pdo), 'id'));
                        // With "Set prices" ticked, the Currency is required, so a kept amount is never relabelled
                        if ($bulk_save !== null && $new_set_prices && $new_sale_currency_id === 0) {
                            $form->addFieldError('new_sale_currency_id', _('Choose the Currency'));
                            $bulk_save = null;
                        }
                        if ($bulk_save === null) $submission_failed = 1;
                    }

                    if (($submission_failed ?? 0) != 1) {

                        try {

                            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                            $pdo->beginTransaction();

                            // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_MFS', $new_notes);
                            // The domains are locked by the capture, then the marketplaces, then the domains' listings
                            $history_before = $bulk_history_capture($history_op, $domain_array);
                            // The listed domains' ids, locked in id order (again, as the capture above locked them), so the
                            // rows written are the rows captured, even when one was added or replaced since the lookup
                            $bulk_ids = $bulk_lock_ids($domain_array);
                            if (count(DomainMOD\DomainInvesting::lockMarketplaces($pdo, array_keys($bulk_save[3]))) !== count($bulk_save[3])) {
                                throw new DomainMOD\ListingsChanged(DomainMOD\DomainInvesting::marketplaceGoneMessage());
                            }

                            // Sold and Expired domains are skipped and listed, since a domain marked either is never for sale
                            $bulk_rows = array();
                            foreach (array_chunk($bulk_ids, 1000) as $bulk_chunk) {
                                $stmt = $pdo->prepare("
                                    SELECT id, domain, active, for_sale
                                    FROM domains
                                    WHERE id IN (" . implode(', ', array_fill(0, count($bulk_chunk), '?')) . ")
                                    ORDER BY id
                                    FOR UPDATE");
                                $stmt->execute($bulk_chunk);
                                foreach ($stmt->fetchAll() as $row) $bulk_rows[(int) $row->id] = $row;
                            }
                            $bulk_skipped = array();
                            $bulk_open = array();
                            foreach ($bulk_rows as $bulk_id => $row) {
                                if (DomainMOD\DomainInvesting::isClosedStatus($row->active)) {
                                    $bulk_skipped[] = $row->domain;
                                } else {
                                    $bulk_open[] = $bulk_id;
                                }
                            }
                            $bulk_listings = DomainMOD\DomainInvesting::listings($pdo, $bulk_open, 'update');

                            // for_sale_date comes first: MySQL sets a single-table UPDATE's columns left to right, so
                            // its IF() has to read for_sale before it's changed
                            $bulk_set = "for_sale_date = IF(for_sale = '1', for_sale_date, :for_sale_date),
                                    for_sale = '1',
                                    update_time = :timestamp";
                            $bulk_params = array('for_sale_date' => $time->userToday(), 'timestamp' => $timestamp);
                            if ($new_set_prices) {
                                $bulk_set .= ",
                                    asking_price = :asking_price,
                                    min_offer = :min_offer,
                                    sale_currency_id = :sale_currency_id";
                                $bulk_params += array('asking_price' => $bulk_save[0], 'min_offer' => $bulk_save[1],
                                    'sale_currency_id' => $bulk_save[2]);
                            }
                            if ($new_notes != "") {
                                $bulk_set .= ",
                                    notes = CONCAT(:new_notes, '\r\n\r\n', notes)";
                                $bulk_params['new_notes'] = $new_notes;
                            }
                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET " . $bulk_set . "
                                WHERE id = :domain_id");
                            $bulk_listing_sets = array();
                            foreach ($bulk_open as $bulk_id) {
                                $stmt->execute($bulk_params + array('domain_id' => $bulk_id));
                                // The ticked marketplaces are added, keeping each existing listing and its Listing URL
                                $bulk_old = $bulk_listings[$bulk_id] ?? array();
                                $bulk_new = $bulk_old + $bulk_save[3];
                                ksort($bulk_new);
                                if ($bulk_new !== $bulk_old) {
                                    DomainMOD\DomainInvesting::writeListings($pdo, $bulk_id, $bulk_old, $bulk_new, $timestamp);
                                    $bulk_listing_sets[$bulk_id] = array($bulk_old, $bulk_new);
                                }
                            }
                            $history_op->recordListingsMany($bulk_listing_sets, $bulk_marketplaces);

                            $maint->updateSegments();

                            $history_op->compare($history_before);
                            $history_op->finish();

                            if ($pdo->InTransaction()) $pdo->commit();

                            if ($bulk_open) $_SESSION['s_message_success'] .= _('Domains marked as for sale') . '<BR>';
                            if ($bulk_skipped) {
                                $_SESSION['s_message_warning'] .= sprintf(ngettext("%s domain was skipped, since it's Sold or Expired:",
                                    "%s domains were skipped, since they're Sold or Expired:", count($bulk_skipped)), number_format(count($bulk_skipped)))
                                    . ' ' . htmlentities(implode(', ', $bulk_skipped), ENT_QUOTES, 'UTF-8') . '<BR>';
                            }

                        } catch (DomainMOD\ListingsChanged $e) {

                            if ($pdo->InTransaction()) $pdo->rollback();
                            $form->addFieldError('new_listed', $e->getMessage());
                            $submission_failed = 1;

                        } catch (Exception $e) {

                            if ($pdo->InTransaction()) $pdo->rollback();

                            $log_message = 'Unable to mark domains as for sale';
                            $log_extra = array('Error' => $e);
                            $log->critical($log_message, $log_extra);

                            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                            throw $e;

                        }

                    }

                } elseif ($action == "RFS") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_RFS', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        // The prices and listings are kept, so a domain can go back on sale in one step
                        $stmt = $pdo->prepare("
                            UPDATE domains
                            SET for_sale = '0',
                                " . ($new_notes != "" ? "notes = CONCAT(:new_notes, '\r\n\r\n', notes)," : "") . "
                                update_time = :timestamp
                            WHERE domain = :each_domain");
                        if ($new_notes != "") $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                        $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                        $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                        foreach ($domain_array as $bind_each_domain) {

                            $stmt->execute();

                        }

                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains removed from sale') . '<BR>';

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to remove domains from sale';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "A") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_A', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        // A status into or out of Expired or Sold drops the domains' redirect checks (see DomainMOD\RedirectCheck)
                        DomainMOD\RedirectCheck::bumpForStatus($pdo, $domain_array, '1');

                        if ($new_notes != "") {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET " . DomainMOD\DomainLedger::statusSql($pdo) . "active = '1',
                                    notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            DomainMOD\DomainLedger::bindStatus($stmt, 1, $time->userToday(), $pdo);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        } else {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET " . DomainMOD\DomainLedger::statusSql($pdo) . "active = '1',
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            DomainMOD\DomainLedger::bindStatus($stmt, 1, $time->userToday(), $pdo);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        }

                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains marked as active') . '<BR>';

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to mark domains as active';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "T") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_T', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        // A status into or out of Expired or Sold drops the domains' redirect checks (see DomainMOD\RedirectCheck)
                        DomainMOD\RedirectCheck::bumpForStatus($pdo, $domain_array, '2');

                        if ($new_notes != "") {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET " . DomainMOD\DomainLedger::statusSql($pdo) . "active = '2',
                                    notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            DomainMOD\DomainLedger::bindStatus($stmt, 2, $time->userToday(), $pdo);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        } else {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET " . DomainMOD\DomainLedger::statusSql($pdo) . "active = '2',
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            DomainMOD\DomainLedger::bindStatus($stmt, 2, $time->userToday(), $pdo);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        }

                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains marked as Pending Transfer') . '<BR>';

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to mark domains as pending transfer';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "PRg") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_PRg', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        // A status into or out of Expired or Sold drops the domains' redirect checks (see DomainMOD\RedirectCheck)
                        DomainMOD\RedirectCheck::bumpForStatus($pdo, $domain_array, '5');

                        if ($new_notes != "") {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET " . DomainMOD\DomainLedger::statusSql($pdo) . "active = '5',
                                    notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            DomainMOD\DomainLedger::bindStatus($stmt, 5, $time->userToday(), $pdo);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        } else {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET " . DomainMOD\DomainLedger::statusSql($pdo) . "active = '5',
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            DomainMOD\DomainLedger::bindStatus($stmt, 5, $time->userToday(), $pdo);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        }

                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains marked as Pending Registration') . '<BR>';

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to mark domains as pending registration';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "PRn") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_PRn', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        // A status into or out of Expired or Sold drops the domains' redirect checks (see DomainMOD\RedirectCheck)
                        DomainMOD\RedirectCheck::bumpForStatus($pdo, $domain_array, '3');

                        if ($new_notes != "") {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET " . DomainMOD\DomainLedger::statusSql($pdo) . "active = '3',
                                    notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            DomainMOD\DomainLedger::bindStatus($stmt, 3, $time->userToday(), $pdo);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        } else {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET " . DomainMOD\DomainLedger::statusSql($pdo) . "active = '3',
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            DomainMOD\DomainLedger::bindStatus($stmt, 3, $time->userToday(), $pdo);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        }

                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains marked as Pending Renewal') . '<BR>';

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to mark domains as pending renewal';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "PO") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_PO', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        // A status into or out of Expired or Sold drops the domains' redirect checks (see DomainMOD\RedirectCheck)
                        DomainMOD\RedirectCheck::bumpForStatus($pdo, $domain_array, '4');

                        if ($new_notes != "") {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET " . DomainMOD\DomainLedger::statusSql($pdo) . "active = '4',
                                    notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            DomainMOD\DomainLedger::bindStatus($stmt, 4, $time->userToday(), $pdo);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        } else {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET " . DomainMOD\DomainLedger::statusSql($pdo) . "active = '4',
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            DomainMOD\DomainLedger::bindStatus($stmt, 4, $time->userToday(), $pdo);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        }

                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains marked as Pending (Other)') . '<BR>';

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to mark domains as pending other';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "AURNE") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_AURNE', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        if ($new_notes != "") {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET autorenew = '1',
                                    notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        } else {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET autorenew = '1',
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        }

                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains marked as Auto-Renewal') . '<BR>';

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to mark domains as auto renewal';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "AURND") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_AURND', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        if ($new_notes != "") {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET autorenew = '0',
                                    notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        } else {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET autorenew = '0',
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        }

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains marked as Manual Renewal') . '<BR>';

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to mark domains as manual renewal';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "PRVE") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_PRVE', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        if ($new_notes != "") {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET privacy = '1',
                                    notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        } else {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET privacy = '1',
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        }

                        $in_list = str_repeat('?, ', count($domain_array) - 1) . '?';
                        $sql = "SELECT d.id, (f.renewal_fee + f.privacy_fee + f.misc_fee) AS total_cost
                                FROM domains AS d, fees AS f
                                WHERE d.fee_id = f.id
                                  AND d.domain IN (" . $in_list . ")";
                        $stmt = $pdo->prepare($sql);
                        $stmt->execute($domain_array);
                        $result = $stmt->fetchAll();

                        foreach ($result as $row) {

                            $pdo->query("
                                UPDATE domains
                                SET total_cost = '" . $row->total_cost . "'
                                WHERE id = '" . $row->id . "'");

                        }

                        $maint->updateSegments();

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains marked as Private WHOIS') . '<BR>';

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to mark domains as private WHOIS';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "PRVD") {

                    try {

                        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                        $pdo->beginTransaction();

                        // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_PRVD', $new_notes);
                        $history_before = $bulk_history_capture($history_op, $domain_array);

                        if ($new_notes != "") {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET privacy = '0',
                                    notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        } else {

                            $stmt = $pdo->prepare("
                                UPDATE domains
                                SET privacy = '0',
                                    update_time = :timestamp
                                WHERE domain = :each_domain");
                            $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                            $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                            foreach ($domain_array as $bind_each_domain) {

                                $stmt->execute();

                            }

                        }

                        $in_list = str_repeat('?, ', count($domain_array) - 1) . '?';
                        $sql = "SELECT d.id, (f.renewal_fee + f.misc_fee) AS total_cost
                                FROM domains AS d, fees AS f
                                WHERE d.fee_id = f.id
                                  AND d.domain IN (" . $in_list . ")";
                        $stmt = $pdo->prepare($sql);
                        $stmt->execute($domain_array);
                        $result = $stmt->fetchAll();

                        foreach ($result as $row) {

                            $pdo->query("
                                UPDATE domains
                                SET total_cost = '" . $row->total_cost . "'
                                WHERE id = '" . $row->id . "'");

                        }

                        $history_op->compare($history_before);
                        $history_op->finish();

                        if ($pdo->InTransaction()) $pdo->commit();

                        $_SESSION['s_message_success'] .= _('Domains marked as Public WHOIS') . '<BR>';

                    } catch (Exception $e) {

                        if ($pdo->InTransaction()) $pdo->rollback();

                        $log_message = 'Unable to mark domains as public WHOIS';
                        $log_extra = array('Error' => $e);
                        $log->critical($log_message, $log_extra);

                        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                        throw $e;

                    }

                } elseif ($action == "CED") {

                    if (!$date->checkDateFormat($new_expiry_date)) {

                        $form->addFieldError('datepick', _('The expiry date you entered is invalid'));
                        $submission_failed = 1;

                    } else {

                        try {

                            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                            $pdo->beginTransaction();

                            // The action is recorded in the Change History, in the same transaction (see DomainMOD\ChangeHistory)
                            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_BULK, $_SESSION['s_user_id'], 'bulk_CED', $new_notes);
                            $history_before = $bulk_history_capture($history_op, $domain_array);

                            if ($new_notes != "") {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET expiry_date = :new_expiry_date,
                                        notes = CONCAT(:new_notes, '\r\n\r\n', notes),
                                        update_time = :timestamp
                                    WHERE domain = :each_domain");
                                $stmt->bindValue('new_expiry_date', $new_expiry_date, PDO::PARAM_STR);
                                $stmt->bindValue('new_notes', $new_notes, PDO::PARAM_LOB);
                                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                                $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                                foreach ($domain_array as $bind_each_domain) {

                                    $stmt->execute();

                                }

                            } else {

                                $stmt = $pdo->prepare("
                                    UPDATE domains
                                    SET expiry_date = :new_expiry_date,
                                        update_time = :timestamp
                                    WHERE domain = :each_domain");
                                $stmt->bindValue('new_expiry_date', $new_expiry_date, PDO::PARAM_STR);
                                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                                $stmt->bindParam('each_domain', $bind_each_domain, PDO::PARAM_STR);

                                foreach ($domain_array as $bind_each_domain) {

                                    $stmt->execute();

                                }

                            }

                            $history_op->compare($history_before);
                            $history_op->finish();

                            if ($pdo->InTransaction()) $pdo->commit();

                            $_SESSION['s_message_success'] .= _('Expiry Date Updated') . '<BR>';

                        } catch (Exception $e) {

                            if ($pdo->InTransaction()) $pdo->rollback();

                            $log_message = 'Unable to update expiry date';
                            $log_extra = array('Error' => $e);
                            $log->critical($log_message, $log_extra);

                            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                            throw $e;

                        }

                    }

                }

                // A failed action redraws the form with its fields marked, rather than ending with only a Go Back button,
                // and Delete Domains' confirm page shows instead of a result
                if (($submission_failed ?? 0) != 1 && $bulk_confirm === null) {
                    $done = "1";
                    $new_data_unformatted = implode(", ", $domain_array);
                }

            }

        }

    }

} else {

    // Casting $new_active as int sets it to 0 on first load, which sets the default status to 'Expired'. The below
    // line sets the default to 'Active' instead.
    if ($action == "AD") $new_active = 1;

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
<?php //@formatter:off
if ($action == "AD") {
    $breadcrumb_text = _('Add Domains');
} elseif ($action == "RENEW") {
    $breadcrumb_text = _('Renew Domains');
} elseif ($action == "FR") {
    $breadcrumb_text = _('Fully Renew Domains');
} elseif ($action == "E") {
    $breadcrumb_text = _('Mark as Expired');
} elseif ($action == "S") {
    $breadcrumb_text = _('Mark as Sold');
} elseif ($action == "MFS") {
    $breadcrumb_text = _('Mark as For Sale');
} elseif ($action == "RFS") {
    $breadcrumb_text = _('Remove from Sale');
} elseif ($action == "SRD") {
    $breadcrumb_text = _('Set Renewal Decision');
} elseif ($action == "A") {
    $breadcrumb_text = _('Mark as Active');
} elseif ($action == "T") {
    $breadcrumb_text = _('Mark as Pending Transfer');
} elseif ($action == "PRg") {
    $breadcrumb_text = _('Mark as Pending Registration');
} elseif ($action == "PRn") {
    $breadcrumb_text = _('Mark as Pending Renewal');
} elseif ($action == "PO") {
    $breadcrumb_text = _('Mark as Pending (Other)');
} elseif ($action == "AURNE") {
    $breadcrumb_text = _('Mark as Auto-Renewal');
} elseif ($action == "AURND") {
    $breadcrumb_text = _('Mark as Manual Renewal');
} elseif ($action == "PRVE") {
    $breadcrumb_text = _('Mark as Private WHOIS');
} elseif ($action == "PRVD") {
    $breadcrumb_text = _('Mark as Public WHOIS');
} elseif ($action == "CED") {
    $breadcrumb_text = _('Change Expiry Date');
} elseif ($action == "CPC") {
    $breadcrumb_text = _('Change Category');
} elseif ($action == "CDNS") {
    $breadcrumb_text = _('Change DNS Profile');
} elseif ($action == "CIP") {
    $breadcrumb_text = _('Change IP Address');
} elseif ($action == "CRA") {
    $breadcrumb_text = _('Change Registrar Account');
} elseif ($action == "CWH") {
    $breadcrumb_text = _('Change Hosting Services');
} elseif ($action == "AWH") {
    $breadcrumb_text = _('Add a Hosting Service');
} elseif ($action == "RWH") {
    $breadcrumb_text = _('Remove a Hosting Service');
} elseif ($action == "DD") {
    $breadcrumb_text = _('Delete Domains');
} elseif ($action == "AN") {
    $breadcrumb_text = _('Add a Note');
} else {
    $breadcrumb_text = '';
}

if ($breadcrumb_text != '') {
    $breadcrumb_end = '<li class=\"active\">' . $breadcrumb_text . '</li>';
} //@formatter:on
?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php
echo $layout->calloutTop() . _("The Bulk Updater allows you to add or modify multiple domains at the same time, whether it's a couple dozen or a couple thousand, all with a few clicks.") . $layout->calloutBottom();
?>
<?php
    $done = $done ?? '';
    if ($done == "1") { ?>

        <?php
        $submission_failed = $submission_failed ?? 0;
        if ($submission_failed != "1") { ?>

        <?php if ($action == "AD") { ?>
            <h2 class="h5"><?php echo _('The following domains were added'); ?></h2>
        <?php } elseif ($action == "RENEW") { ?>
            <h2 class="h5"><?php echo sprintf(ngettext('The following domains were renewed for %s year', 'The following domains were renewed for %s years', $new_renewal_years), htmlentities($new_renewal_years, ENT_QUOTES, 'UTF-8')); ?></h2>
        <?php } elseif ($action == "FR") { ?>
            <h2 class="h5"><?php echo sprintf(ngettext('The following domains were fully renewed for %s year', 'The following domains were fully renewed for %s years', $new_renewal_years), htmlentities($new_renewal_years, ENT_QUOTES, 'UTF-8')); ?></h2>
        <?php } elseif ($action == "E") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as expired'); ?></h2>
        <?php } elseif ($action == "S") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as sold'); ?></h2>
        <?php } elseif ($action == "MFS") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as for sale, apart from any skipped above'); ?></h2>
        <?php } elseif ($action == "RFS") { ?>
            <h2 class="h5"><?php echo _('The following domains were removed from sale'); ?></h2>
        <?php } elseif ($action == "SRD") { ?>
            <h2 class="h5"><?php echo _('The following domains had their renewal decision set, apart from any skipped above'); ?></h2>
        <?php } elseif ($action == "A") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as active'); ?></h2>
        <?php } elseif ($action == "T") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as Pending Transfer'); ?></h2>
        <?php } elseif ($action == "PRg") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as Pending Registration'); ?></h2>
        <?php } elseif ($action == "PRn") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as Pending Renewal'); ?></h2>
        <?php } elseif ($action == "PO") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as Pending (Other)'); ?></h2>
        <?php } elseif ($action == "AURNE") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as Auto-Renewal'); ?></h2>
        <?php } elseif ($action == "AURND") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as Manual Renewal'); ?></h2>
        <?php } elseif ($action == "PRVE") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as Private WHOIS'); ?></h2>
        <?php } elseif ($action == "PRVD") { ?>
            <h2 class="h5"><?php echo _('The following domains were marked as Public WHOIS'); ?></h2>
        <?php } elseif ($action == "CED") { ?>
            <h2 class="h5"><?php echo _('The expiry date was updated for the following domains'); ?></h2>
        <?php } elseif ($action == "CPC") { ?>
            <h2 class="h5"><?php echo _('The following domains had their Category changed'); ?></h2>
        <?php } elseif ($action == "CDNS") { ?>
            <h2 class="h5"><?php echo _('The following domains had their DNS Profile changed'); ?></h2>
        <?php } elseif ($action == "CIP") { ?>
            <h2 class="h5"><?php echo _('The following domains had their IP Address changed'); ?></h2>
        <?php } elseif ($action == "CRA") { ?>
            <h2 class="h5"><?php echo _('The following domains had their Registrar Account changed'); ?></h2>
        <?php } elseif ($action == "CWH") { ?>
            <h2 class="h5"><?php echo _('The following domains had their Hosting Services changed'); ?></h2>
        <?php } elseif ($action == "AWH") { ?>
            <h2 class="h5"><?php echo _('The following domains had the Hosting Service added'); ?></h2>
        <?php } elseif ($action == "RWH") { ?>
            <h2 class="h5"><?php echo _('The following domains had the Hosting Service removed'); ?></h2>
        <?php } elseif ($action == "DD") { ?>
            <h2 class="h5"><?php echo _('The following domains were deleted'); ?></h2>
        <?php } elseif ($action == "AN") { ?>
            <h2 class="h5"><?php echo _('The following domains had the Note appended'); ?></h2>
        <?php } ?>

        <p><?php echo htmlentities($new_data_unformatted, ENT_QUOTES, 'UTF-8'); ?></p><?php

    }

}

if ($bulk_confirm !== null) {

    // Delete Domains' confirm page: what the list matched, what goes with it, and the button that deletes it, with the
    // list and the page's fingerprint, or Cancel, which shows the form again with the list (see
    // DomainMOD\BulkDeleteConfirm). It's all inside the form, so it keeps to the form's width, as the form's own
    // warning does.
    $bulk_count = count($bulk_confirm['names']);
    echo $form->showFormTop('');
    echo '<h2 class="h5">' . $breadcrumb_text . '</h2>';
    echo '<div class="alert alert-danger d-flex align-items-start gap-2 py-2">'
        . '<i class="bi bi-exclamation-triangle-fill domainmod-message-icon" aria-hidden="true"></i>'
        . '<div class="domainmod-message-text">' . htmlspecialchars(implode(' ', DomainMOD\BulkDeleteConfirm::domainSentences($bulk_count,
            $bulk_confirm['subdomains'], $bulk_confirm['ssl_certs'], $bulk_confirm['offers_log'])), ENT_QUOTES, 'UTF-8')
        . ' ' . htmlspecialchars(_("If you don't want to completely remove all traces of the domains from the system, you may be better off marking them as expired instead."), ENT_QUOTES, 'UTF-8') . '</div></div>';
    echo '<h3 class="h6" id="bulk-delete-list-heading">' . htmlspecialchars(_('The domains to delete'), ENT_QUOTES, 'UTF-8') . '</h3>';
    echo '<div class="domainmod-confirm-list mb-3" tabindex="0" role="region" aria-labelledby="bulk-delete-list-heading"><ul class="mb-0">';
    foreach ($bulk_confirm['names'] as $bulk_name) echo '<li dir="auto">' . htmlspecialchars($bulk_name, ENT_QUOTES, 'UTF-8') . '</li>';
    echo '</ul></div>';
    echo $form->showInputHidden('action', $action);
    echo $form->showInputHidden('is_submitted', '1');
    echo $form->showInputHidden('raw_domain_list', $unsanitize->text($raw_domain_list));
    // Cancel first, on the start side as Go Back is, so Enter in the form never deletes. The fingerprint is the Delete
    // button's own value, so only that button can delete: a submit without it (Cancel, or one that lost its fields)
    // shows the form or the confirm page again.
    echo '<div class="domainmod-back-next"><button type="submit" name="' . DomainMOD\BulkDeleteConfirm::CANCEL . '" value="1" class="btn btn-outline-secondary domainmod-css-button">'
        . '<i class="bi bi-arrow-left" aria-hidden="true"></i> ' . htmlspecialchars(_('Cancel'), ENT_QUOTES, 'UTF-8') . '</button>'
        . '<button type="submit" name="' . DomainMOD\BulkDeleteConfirm::FIELD . '" value="' . htmlspecialchars($bulk_confirm['fingerprint'], ENT_QUOTES, 'UTF-8') . '" class="btn btn-primary btn-danger domainmod-css-button">'
        . htmlspecialchars(DomainMOD\BulkDeleteConfirm::domainButton($bulk_count), ENT_QUOTES, 'UTF-8') . '</button></div>';
    echo $form->showFormBottom('');

} elseif ($done != "1") {

    if ($action == '') {

        echo $form->showFormTop('');
        echo $form->showDropdownTop('action', _('Choose Action'), '', '', '', false, true);
        echo $form->showDropdownOption('', _('Choose Action'), $action);
        echo $form->showDropdownOption('AD', _('Add Domains'), $action);
        if (DomainMOD\Subdomains::isAvailable($pdo)) echo $form->showDropdownOption(DomainMOD\SubdomainBulk::ACTION, _('Add Subdomains'), $action);
        echo $form->showDropdownOption('AN', _('Add a Note'), $action);
        echo $form->showDropdownOption('FR', _('Renew Domains (Update Expiry Date, Mark as Active, Add Note)'), $action);
        echo $form->showDropdownOption('RENEW', _('Renew Domains (Update Expiry Date Only)'), $action);
        echo $form->showDropdownOption('A', _('Mark as Active'), $action);
        echo $form->showDropdownOption('T', _('Mark as Pending Transfer'), $action);
        echo $form->showDropdownOption('PRg', _('Mark as Pending Registration'), $action);
        echo $form->showDropdownOption('PRn', _('Mark as Pending Renewal'), $action);
        echo $form->showDropdownOption('PO', _('Mark as Pending (Other)'), $action);
        echo $form->showDropdownOption('E', _('Mark as Expired'), $action);
        echo $form->showDropdownOption('S', _('Mark as Sold'), $action);
        // The for-sale actions need the 5.01.0 database update's columns
        if ($bulk_investing) {
            echo $form->showDropdownOption('MFS', _('Mark as For Sale'), $action);
            echo $form->showDropdownOption('RFS', _('Remove from Sale'), $action);
        }
        // Renew or Drop's action needs its database update's columns
        if ($bulk_decision) echo $form->showDropdownOption('SRD', _('Set Renewal Decision'), $action);
        echo $form->showDropdownOption('AURNE', _('Mark as Auto-Renewal'), $action);
        echo $form->showDropdownOption('AURND', _('Mark as Manual Renewal'), $action);
        echo $form->showDropdownOption('PRVE', _('Mark as Private WHOIS'), $action);
        echo $form->showDropdownOption('PRVD', _('Mark as Public WHOIS'), $action);
        echo $form->showDropdownOption('CPC', _('Change Category'), $action);
        echo $form->showDropdownOption('CDNS', _('Change DNS Profile'), $action);
        echo $form->showDropdownOption('CED', _('Change Expiry Date'), $action);
        echo $form->showDropdownOption('CIP', _('Change IP Address'), $action);
        echo $form->showDropdownOption('CRA', _('Change Registrar Account'), $action);
        if ($links_available) {
            echo $form->showDropdownOption('CWH', _('Change Hosting Services'), $action);
            echo $form->showDropdownOption('AWH', _('Add a Hosting Service'), $action);
            echo $form->showDropdownOption('RWH', _('Remove a Hosting Service'), $action);
        }
        echo $form->showDropdownOption('UCF', _('Update Custom Domain Field'), $action);
        echo $form->showDropdownOption('DD', _('Delete Domains'), $action);
        echo $form->showDropdownBottom('');
        echo $form->showSubmitButton(_('Next Step'), '', '');
        echo $form->showInputHidden('is_submitted', '1');
        echo $form->showFormBottom('');

    }

    echo $form->showFormTop('');

    if ($action != "") {

        // The routing fields first, so a post PHP cuts short still reaches the action's checks, which then find the
        // marker missing (see DomainMOD\DomainHostingLinks::MARKER)
        echo $form->showInputHidden('action', $action);
        echo $form->showInputHidden('is_submitted', '1');
        if ($action == 'AD') echo $form->showInputHidden('add_domains_form', '1');

        // The action's name as the heading over the form, and for Delete Domains, what else goes with the domains as a
        // slim warning under it, inside the form so it keeps to the form's width (like the restore warning on the
        // Backup & Restore page, it isn't a page message, so it isn't announced when the page loads)
        $before_list = '<h2 class="h5">' . $breadcrumb_text . '</h2>';
        if ($action == "DD") {

            $before_list .= '<div class="alert alert-danger d-flex align-items-start gap-2 py-2">'
                . '<i class="bi bi-exclamation-triangle-fill domainmod-message-icon" aria-hidden="true"></i>'
                . '<div class="domainmod-message-text">' . _('Deleting these domains also deletes their custom field data. Any linked SSL certificates are kept without a domain.')
                // From the 5.0.0 update, their subdomains go with them too
                . (DomainMOD\Subdomains::isAvailable($pdo) ? ' ' . _('Their subdomains are deleted too, with their links to hosting services.') : '')
                // From the 5.01.0 update, so are their entries in the offers log (whenever its table is there, as the
                // delete deletes them then, see DomainMOD\DomainInvesting::deleteForDomains())
                . (DomainMOD\DomainInvesting::tableExists($pdo, 'domain_offers', 'domain_id') ? ' ' . _("These domains' entries in the offers log are deleted as well.") : '')
                // and their Profit and Loss entries (whenever that table is there, for the same reason)
                . (DomainMOD\DomainInvesting::tableExists($pdo, 'domain_transactions', 'domain_id') ? ' ' . _("Their Profit and Loss entries are deleted too, so they drop out of the Profit and Loss report.") : '')
                . ' ' . _("If you don't want to completely remove all traces of the domains from the system, you may be better off marking them as expired instead.") . '</div></div>';

        }

        $after_list = '';
        if ($action == "AD") {

            $text = _('Domains to add (one per line)');

        } else {

            $text = _('Domains to update (one per line)');

            // A search box that adds existing domains to the list, and the list's count (new domains can't be picked,
            // so Add Domains has neither)
            $before_list .= $form->showDomainPicker('raw_domain_list', _('Find a domain to add to the list'),
                _('Type part of a domain name, then pick it to add it to the list below. You can also type or paste domains straight into the list.'),
                WEB_ROOT . '/domains/name-search.php');
            $after_list = $form->showDomainListCount('raw_domain_list');

        }

        echo $form->showInputTextarea('raw_domain_list', $text, '', $unsanitize->text($raw_domain_list), '1', $before_list, $after_list);

    }

    // Display forms for various actions
    if ($action == "AD") { // Add Domains

        // Function
        echo $form->showInputText('new_function', _('Function') . ' (255)', '', $unsanitize->text($new_function), '255', '', '', '', '');

        // Expiry Date
        if ($new_expiry_date != "") {
            $temp_expiry_date = $new_expiry_date;
        } else {
            $temp_expiry_date = $time->userDatePlusYears(1);
        }
        echo $form->showInputText('datepick', _('Expiry Date') . ' (YYYY-MM-DD)', '', $temp_expiry_date, '10', '', '1', '', '');

        // Registrar Account
        echo $form->showDropdownTop('new_raid', _('Registrar Account'), '', '1', '');

        $result_account = $pdo->query("
            SELECT ra.id, ra.username, o.name AS o_name, r.name AS r_name
            FROM registrar_accounts AS ra, owners AS o, registrars AS r
            WHERE ra.owner_id = o.id
              AND ra.registrar_id = r.id
            ORDER BY r_name, o_name, ra.username")->fetchAll();

        foreach ($result_account as $row_account) {

            if ($_SERVER['REQUEST_METHOD'] == 'POST') {
                $temp_to_compare = $new_raid;
            } else {
                $temp_to_compare = $_SESSION['s_default_registrar_account'];
            }

            echo $form->showDropdownOption($row_account->id, $row_account->r_name . ', ' . $row_account->o_name . ' (' . $row_account->username . ')', $temp_to_compare);

        }
        echo $form->showDropdownBottom('', 'new_raid');

        // DNS Profile
        echo $form->showDropdownTop('new_dnsid', _('DNS Profile'), '', '1', '');

        $result_dns = $pdo->query("
            SELECT id, `name`
            FROM dns
            ORDER BY name")->fetchAll();

        foreach ($result_dns as $row_dns) {

            if ($_SERVER['REQUEST_METHOD'] == 'POST') {
                $temp_to_compare = $new_dnsid;
            } else {
                $temp_to_compare = $_SESSION['s_default_dns'];
            }

            echo $form->showDropdownOption($row_dns->id, $row_dns->name, $temp_to_compare);

        }
        echo $form->showDropdownBottom('', 'new_dnsid');

        // IP Address
        echo $form->showDropdownTop('new_ipid', _('IP Address'), '', '1', '');

        $result_ip = $pdo->query("
            SELECT id, `name`, ip
            FROM ip_addresses
            ORDER BY name, ip")->fetchAll();

        foreach ($result_ip as $row_ip) {

            if ($_SERVER['REQUEST_METHOD'] == 'POST') {
                $temp_to_compare = $new_ipid;
            } else {
                $temp_to_compare = $_SESSION['s_default_ip_address_domains'];
            }

            echo $form->showDropdownOption($row_ip->id, $row_ip->name . ' (' . $row_ip->ip . ')', $temp_to_compare);

        }
        echo $form->showDropdownBottom('', 'new_ipid');

        // Hosting Services (optional), once the 5.0.0 update has added hosting links. Refused choices show again as
        // they were posted, so they stay chosen until they're taken out.
        if ($links_available) {
            $chosen_services = $_SERVER['REQUEST_METHOD'] == 'POST' ? (array) $new_service_ids : array();
            $services = DomainMOD\Hosting::serviceMenu($pdo, $chosen_services);
            // Shown again after a failed save, the IP Address shown was already chosen, so the services no longer fill it in
            echo $form->showHostingServicesMenu(DomainMOD\DomainHostingLinks::FIELD, $chosen_services, $services, '', '',
                $_SERVER['REQUEST_METHOD'] == 'POST' ? '' : 'new_ipid', DomainMOD\Hosting::serviceIps($pdo, array_keys($services)));
        }

        // Category
        echo $form->showDropdownTop('new_pcid', _('Category'), '', '1', '');

        $result_cat = $pdo->query("
            SELECT id, `name`
            FROM categories
            ORDER BY name")->fetchAll();

        foreach ($result_cat as $row_cat) {

            if ($_SERVER['REQUEST_METHOD'] == 'POST') {
                $temp_to_compare = $new_pcid;
            } else {
                $temp_to_compare = $_SESSION['s_default_category_domains'];
            }

            echo $form->showDropdownOption($row_cat->id, $row_cat->name, $temp_to_compare);

        }
        echo $form->showDropdownBottom('', 'new_pcid');

        // Domain Status
        echo $form->showDropdownTop('new_active', _('Domain Status'), '', '', '');
        echo $form->showDropdownOption('1', _('Active'), $new_active);
        echo $form->showDropdownOption('5', _('Pending (Registration)'), $new_active);
        echo $form->showDropdownOption('3', _('Pending (Renewal)'), $new_active);
        echo $form->showDropdownOption('2', _('Pending (Transfer)'), $new_active);
        echo $form->showDropdownOption('4', _('Pending (Other)'), $new_active);
        echo $form->showDropdownOption('0', _('Expired'), $new_active);
        echo $form->showDropdownOption('10', _('Sold'), $new_active);
        echo $form->showDropdownBottom('');

        // Auto Renewal
        echo $form->showSwitch(_('Auto-Renewal') . '?', '', 'new_autorenew', $new_autorenew, '', '<BR><BR>');

        // WHOIS Privacy Status
        echo $form->showSwitch(_('Privacy Enabled') . '?', '', 'new_privacy', $new_privacy, '', '<BR><BR>');

    } elseif ($action == "RENEW" || $action == "FR") {

        echo $form->showDropdownTop('new_renewal_years', _('Renew For'), '', '', '');
        for ($years = 1; $years <= 10; $years++) {
            echo $form->showDropdownOption((string) $years, sprintf(ngettext('%s Year', '%s Years', $years), $years), $new_renewal_years);
        }
        echo $form->showDropdownBottom('', 'new_renewal_years');

        // Profit and Loss: record each renewal at the domain's fee, with a one-use token (see DomainMOD\DomainLedger::bulkRenewal())
        if ($bulk_ledger) {
            // A completed post (one with the list of domains) keeps what was ticked, and the Next Step post that first
            // opens the form, which has no tick box yet, starts from the user's default
            $bulk_record_ticked = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['raw_domain_list']) ? $bulk_record_renewals
                : DomainMOD\DomainLedger::recordRenewalsDefault($pdo);
            echo $form->showCheckbox('new_record_renewals', '1', _('Record These Renewals in Profit and Loss'),
                htmlspecialchars(_("Records a renewal at each domain's fee, dated today. Sold domains, domains without a fee, and renewals already recorded are skipped and listed."), ENT_QUOTES, 'UTF-8'),
                $bulk_record_ticked ? '1' : '', '', '');
            echo $form->showInputHidden('new_renewals_token', DomainMOD\BulkPreviewTokens::saveToken($_SESSION,
                DomainMOD\DomainLedger::BULK_TOKENS, $_SESSION['s_user_id'], array('action' => $action,
                'generation' => (string) DomainMOD\RestoreGeneration::current()), time()));
        } elseif ((int) ($_POST['new_record_renewals'] ?? 0) === 1) {
            // Ticked on a form drawn while Profit and Loss was there: kept, so renewing again is refused again rather than
            // renewing without recording
            echo $form->showInputHidden('new_record_renewals', '1');
        }

    } elseif ($action == "CPC") {

        echo $form->showDropdownTop('new_pcid', _('New Category'), '', '1', '');
        echo $form->showDropdownOption('', $choose_text . ' ' . _('Category'), $new_pcid);

        $result_cat = $pdo->query("
            SELECT id, `name`
            FROM categories
            ORDER BY name")->fetchAll();

        foreach ($result_cat as $row_cat) {

            if ($_SERVER['REQUEST_METHOD'] == 'POST') {
                $temp_to_compare = $new_pcid;
            } else {
                $temp_to_compare = $_SESSION['s_default_category_domains'];
            }

            echo $form->showDropdownOption($row_cat->id, $row_cat->name, $temp_to_compare);


        }

        echo $form->showDropdownBottom('', 'new_pcid');

    } elseif ($action == "CDNS") {

        echo $form->showDropdownTop('new_dnsid', _('New DNS Profile'), '', '1', '');
        echo $form->showDropdownOption('', $choose_text . ' ' . _('DNS Profile'), $new_dnsid);

        $result_dns = $pdo->query("
            SELECT id, `name`
            FROM dns
            ORDER BY name ASC")->fetchAll();

        foreach ($result_dns as $row_dns) {

            if ($_SERVER['REQUEST_METHOD'] == 'POST') {
                $temp_to_compare = $new_dnsid;
            } else {
                $temp_to_compare = $_SESSION['s_default_dns'];
            }

            echo $form->showDropdownOption($row_dns->id, $row_dns->name, $temp_to_compare);

        }

        echo $form->showDropdownBottom('', 'new_dnsid');

    } elseif ($action == "CIP") {

        echo $form->showDropdownTop('new_ipid', _('New IP Address'), '', '1', '');
        echo $form->showDropdownOption('', $choose_text . ' ' . _('IP Address'), $new_ipid);

        $result_ip = $pdo->query("
            SELECT id, `name`, ip
            FROM ip_addresses
            ORDER BY name ASC, ip ASC")->fetchAll();

        foreach ($result_ip as $row_ip) {

            if ($_SERVER['REQUEST_METHOD'] == 'POST') {
                $temp_to_compare = $new_ipid;
            } else {
                $temp_to_compare = $_SESSION['s_default_ip_address_domains'];
            }

            echo $form->showDropdownOption($row_ip->id, $row_ip->name . ' (' . $row_ip->ip . ')', $temp_to_compare);

        }

        echo $form->showDropdownBottom('', 'new_ipid');

    } elseif ($action == "CRA") {

        echo $form->showDropdownTop('new_raid', _('New Registrar Account'), '', '1', '');
        echo $form->showDropdownOption('', $choose_text . ' ' . _('Registrar Account'), $new_raid);

        $result_account = $pdo->query("
            SELECT ra.id AS ra_id, ra.username, r.name AS r_name, o.name AS o_name
            FROM registrar_accounts AS ra, registrars AS r, owners AS o
            WHERE ra.registrar_id = r.id
              AND ra.owner_id = o.id
            GROUP BY r.name, o.name, ra.username
            ORDER BY r.name ASC, o.name ASC, ra.username ASC")->fetchAll();

        foreach ($result_account as $row_account) {

            if ($_SERVER['REQUEST_METHOD'] == 'POST') {
                $temp_to_compare = $new_raid;
            } else {
                $temp_to_compare = $_SESSION['s_default_registrar_account'];
            }

            echo $form->showDropdownOption($row_account->ra_id, $row_account->r_name . ', ' . $row_account->o_name . ' (' . $row_account->username . ')', $temp_to_compare);

        }

        echo $form->showDropdownBottom('', 'new_raid');

    } elseif ($action == "CWH") {

        // The services every listed domain will have, exactly (none clears them). Refused choices show again as they
        // were posted, so a refused change can't come back as an empty choice that would clear every domain.
        $chosen_services = $_SERVER['REQUEST_METHOD'] == 'POST' ? (array) $new_service_ids : array();
        // It says so under the menu, since an empty choice takes every service off every listed domain. Cancelled
        // services are listed too (labelled as such), since one that every listed domain already has can be kept.
        echo $form->showHostingServicesMenu(DomainMOD\DomainHostingLinks::FIELD, $chosen_services,
            DomainMOD\Hosting::serviceMenu($pdo, $chosen_services, true), '', '<div class="form-text mt-n2 mb-3">'
            . htmlspecialchars(_('Every listed domain will have exactly these hosting services. Leave it empty to remove them all.'), ENT_QUOTES, 'UTF-8') . '</div>');

    } elseif ($action == "AWH" || $action == "RWH") {

        // The one service to add to, or remove from, every listed domain. Remove a Hosting Service lists every service,
        // cancelled ones included, since any service a domain has can be taken away.
        $chosen_service = $_SERVER['REQUEST_METHOD'] == 'POST' && $new_service_ids ? (int) $new_service_ids[0] : 0;
        $services = DomainMOD\Hosting::serviceMenu($pdo, $chosen_service, $action == 'RWH');
        echo $form->showDropdownTop('new_service_id', _('Hosting Service'), '', '1', '', true);
        echo $form->showDropdownOption('', $action == 'RWH' ? sprintf(_('Please choose the %s to remove'), _('Hosting Service'))
            : sprintf(_('Please choose the new %s'), _('Hosting Service')), $chosen_service ?: '');
        foreach ($services as $service_id => $service_label) {
            echo $form->showDropdownOption((int) $service_id, $service_label, $chosen_service);
        }
        if ($chosen_service && !isset($services[$chosen_service])) {
            echo $form->showDropdownOption($chosen_service, htmlspecialchars(sprintf(_('#%s (no longer exists)'), $chosen_service), ENT_QUOTES, 'UTF-8'), $chosen_service);
        }
        echo $form->showDropdownBottom('', 'new_service_id');

    } elseif ($action == "MFS" && $bulk_investing) {

        // The prices, replaced only with "Set prices" ticked (both together, a blank one meaning no price), and the
        // marketplaces to add to each domain's listings (see DomainMOD\DomainInvesting)
        echo $form->showCheckbox('new_set_prices', '1', _('Set prices'), htmlspecialchars(_("Replaces both prices and the currency on every listed domain. Leave it unticked to keep each domain's prices."), ENT_QUOTES, 'UTF-8'), (string) $new_set_prices, '', '');
        echo $form->showInputText('new_asking_price', _('Asking Price'), htmlspecialchars(_('Optional. Leave it blank for "Make an offer".'), ENT_QUOTES, 'UTF-8'), $new_asking_price, '14', '', '', '', '', '', 'ltr');
        echo $form->showInputText('new_min_offer', _('Minimum Offer'), '', $new_min_offer, '14', '', '', '', '', '', 'ltr');
        $bulk_currencies = DomainMOD\DomainInvesting::currencies($pdo);
        $bulk_currency_id = $_SERVER['REQUEST_METHOD'] == 'POST' ? $new_sale_currency_id : DomainMOD\DomainInvesting::currencyId($pdo, $_SESSION['s_default_currency'] ?? '');
        echo $form->showDropdownTop('new_sale_currency_id', _('Currency'), '', '', '');
        echo $form->showDropdownOption('', _('Choose the Currency'), $bulk_currency_id ?: '');
        foreach ($bulk_currencies as $row) {
            echo $form->showDropdownOption($row->id, $row->name . ' (' . $row->currency . ')', $bulk_currency_id);
        }
        echo $form->showDropdownBottom('', 'new_sale_currency_id');
        echo '<div class="mb-3"><strong>' . htmlspecialchars(_('Add Listings On'), ENT_QUOTES, 'UTF-8') . '</strong><BR>'
            . '<span class="form-text">' . htmlspecialchars(_("Added to each domain's listings. Existing listings are kept."), ENT_QUOTES, 'UTF-8') . '</span>'
            . $form->errorFeedback('new_listed', 'new_listed');
        foreach (DomainMOD\DomainInvesting::marketplaces($pdo) as $marketplace_id => $marketplace_name) {
            echo '<div class="form-check"><input class="form-check-input" type="checkbox" name="new_listed[' . (int) $marketplace_id . ']" id="new_listed_' . (int) $marketplace_id . '" value="1"'
                . (isset($new_listed[(int) $marketplace_id]) ? ' checked' : '') . '><label class="form-check-label" for="new_listed_' . (int) $marketplace_id . '"><bdi>' . $marketplace_name . '</bdi></label></div>';
        }
        echo '</div>';
        echo $form->showInputHidden('new_for_sale_generation', (string) DomainMOD\RestoreGeneration::current());

    } elseif ($action == "SRD" && $bulk_decision) {

        // The decision, applied to each domain for its own expiry date, read when the action runs
        echo $form->showDropdownTop('new_renewal_decision', _('Renewal Decision'), htmlspecialchars(_('Applies to the renewal each domain is due for now, at its current expiry date. Sold and Expired domains, and domains whose expiry date is not set, are skipped.'), ENT_QUOTES, 'UTF-8'), '', '');
        // Nothing is chosen at first (or after a form drawn before a restore was refused), so the choice is always made
        if ($new_renewal_decision === -1) echo $form->showDropdownOption('', _('Choose the Renewal Decision'), '');
        foreach (DomainMOD\RenewalDecision::choices() as $choice_value => $choice_label) {
            echo $form->showDropdownOption((string) $choice_value, $choice_label, $new_renewal_decision === -1 ? '' : (string) $new_renewal_decision);
        }
        echo $form->showDropdownBottom('', 'new_renewal_decision');
        echo $form->showInputHidden('new_decision_generation', (string) DomainMOD\RestoreGeneration::current());

    } elseif ($action == "S" && $bulk_ledger) {

        // Mark as Sold's optional Sale Date (Profit and Loss), the closing date of the domains it newly marks Sold
        echo $form->showInputText('new_bulk_sale_date', _('Sale Date') . ' (YYYY-MM-DD)', htmlspecialchars(_("Optional. The closing date for domains this marks as sold. Domains that are already sold keep theirs. Leave it blank for today."), ENT_QUOTES, 'UTF-8'), $new_bulk_sale_date, '10', '', '', '', '');

    } elseif ($action == "S" && is_string($_POST['new_bulk_sale_date'] ?? null) && trim($_POST['new_bulk_sale_date']) !== '') {

        // A Sale Date entered while Profit and Loss was there is kept, so marking them Sold again is refused again rather
        // than closing the domains today
        echo $form->showInputHidden('new_bulk_sale_date', trim($_POST['new_bulk_sale_date']));

    } elseif ($action == "CED") {

        if ($new_expiry_date != "") {
            $temp_expiry_date = $new_expiry_date;
        } else {
            $temp_expiry_date = $timestamp_basic;
        }
        echo $form->showInputText('datepick', _('Expiry Date') . ' (YYYY-MM-DD)', '', $temp_expiry_date, '10', '', '1', '', '');

    }

    if ($action != "") {

        if ($action == "AD") {

            $notes_heading = _('Notes');

        } elseif ($action == "") {

            $notes_heading = '';

        } else {

            $notes_heading = _('Notes (will be appended to current domain notes)');

        }

        if ($action != "DD") {

            if ($action == "AN") {

                echo $form->showInputTextarea('new_notes', $notes_heading, '', $unsanitize->text($new_notes), '1', '', '');

            } else {

                echo $form->showInputTextarea('new_notes', $notes_heading, '', $unsanitize->text($new_notes), '', '', '');
            }

        }

        if ($action == "AD") {

            $result = $pdo->query("
                SELECT field_name
                FROM domain_fields
                ORDER BY type_id, `name`")->fetchAll();

            if ($result) { ?>

                <BR><h2 class="h3"><?php echo _('Custom Fields'); ?></h2><?php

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

                            if ($row->type_id === 1) { // Check Box

                                echo $form->showCheckbox(DomainMOD\CustomField::inputName($row->field_name), '1', $row->name, $row->description, $new_custom_fields[$row->field_name] ?? '', '', '');

                            } elseif ($row->type_id === 2) { // Text

                                echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $new_custom_fields[$row->field_name] ?? '', '255', '', '', '', '');

                            } elseif ($row->type_id === 3) { // Text Area

                                echo $form->showInputTextarea(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $new_custom_fields[$row->field_name] ?? '', '', '', '');

                            } elseif ($row->type_id === 4) { // Date

                                echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $new_custom_fields[$row->field_name] ?? '', '10', '', '', '', '', '', 'ltr');

                            } elseif ($row->type_id === 5) { // Time Stamp

                                echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $new_custom_fields[$row->field_name] ?? '', '19', '', '', '', '', '', 'ltr');

                            } elseif ($row->type_id === 6) { // URL

                                echo $form->showInputText(DomainMOD\CustomField::inputName($row->field_name), $row->name, $row->description, $new_custom_fields[$row->field_name] ?? '', '255', '', '', '', '', '', 'ltr');

                            }

                        }

                    }

                }

            }

        }

        echo $form->showInputHidden('action', $action);

        if ($action == "CDNS") {

            echo $form->showInputHidden('dnsid', $new_dnsid);

        } elseif ($action == "CIP") {

            echo $form->showInputHidden('ipid', $new_ipid);

        } elseif ($action == "CRA") {

            echo $form->showInputHidden('raid', $new_raid);

        } ?>

        <?php // Go Back and the main button in one row, Back on the start side (css/base.css) ?>
        <div class="domainmod-back-next"><?php echo $layout->linkButton('../', _('Go Back'), 'secondary', 'bi-arrow-left');

        if ($action == "AD") {

            echo $form->showSubmitButton(_('Add Domains'), '', '');

        } elseif ($action == "AN") {

            echo $form->showSubmitButton(_('Add Notes'), '', '');

        } elseif ($action == "FR") {

            echo $form->showSubmitButton(_('Mark as Renewed'), '', '');

        } elseif ($action == "RENEW") {

            echo $form->showSubmitButton(_('Mark as Renewed'), '', '');

        } elseif ($action == "A") {

            echo $form->showSubmitButton(_('Mark as Active'), '', '');

        } elseif ($action == "T") {

            echo $form->showSubmitButton(_('Mark as Pending Transfer'), '', '');

        } elseif ($action == "PRg") {

            echo $form->showSubmitButton(_('Mark as Pending Registration'), '', '');

        } elseif ($action == "PRn") {

            echo $form->showSubmitButton(_('Mark as Pending Renewal'), '', '');

        } elseif ($action == "PO") {

            echo $form->showSubmitButton(_('Mark as Pending (Other)'), '', '');

        } elseif ($action == "E") {

            echo $form->showSubmitButton(_('Mark as Expired'), '', '');

        } elseif ($action == "S") {

            echo $form->showSubmitButton(_('Mark as Sold'), '', '');

        } elseif ($action == "MFS") {

            echo $form->showSubmitButton(_('Mark as For Sale'), '', '');

        } elseif ($action == "RFS") {

            echo $form->showSubmitButton(_('Remove from Sale'), '', '');

        } elseif ($action == "SRD") {

            echo $form->showSubmitButton(_('Set Renewal Decision'), '', '');

        } elseif ($action == "AURNE") {

            echo $form->showSubmitButton(_('Mark as Auto-Renewal'), '', '');

        } elseif ($action == "AURND") {

            echo $form->showSubmitButton(_('Mark as Manual Renewal'), '', '');

        } elseif ($action == "PRVE") {

            echo $form->showSubmitButton(_('Mark as Private WHOIS'), '', '');

        } elseif ($action == "PRVD") {

            echo $form->showSubmitButton(_('Mark as Public WHOIS'), '', '');

        } elseif ($action == "CPC") {

            echo $form->showSubmitButton(_('Change Category'), '', '');

        } elseif ($action == "CDNS") {

            echo $form->showSubmitButton(_('Change DNS Profile'), '', '');

        } elseif ($action == "CED") {

            echo $form->showSubmitButton(_('Change Expiry Date'), '', '');

        } elseif ($action == "CIP") {

            echo $form->showSubmitButton(_('Change IP Address'), '', '');

        } elseif ($action == "CRA") {

            echo $form->showSubmitButton(_('Change Registrar Account'), '', '');

        } elseif ($action == "CWH") {

            echo $form->showSubmitButton(_('Change Hosting Services'), '', '');

        } elseif ($action == "AWH") {

            echo $form->showSubmitButton(_('Add a Hosting Service'), '', '');

        } elseif ($action == "RWH") {

            echo $form->showSubmitButton(_('Remove a Hosting Service'), '', '');

        } elseif ($action == "DD") {

            echo $form->showSubmitButton(_('Delete Domains'), '', '');

        } else {

            echo $form->showSubmitButton(_('Perform Bulk Action'), '', '');

        } ?></div><?php

    }

    echo $form->showInputHidden('is_submitted', '1');
    // Last on the form, so a post PHP cuts short is the one that loses it (see DomainMOD\DomainHostingLinks::MARKER)
    if ($links_available && ($action == 'AD' || in_array($action, $bulk_service_actions, true))) echo $form->servicesMarker();
    // An Add Domains form with no hosting menu ends with its own field, so a Save sent after the update still counts as complete
    if (!$links_available && $action == 'AD' && !DomainMOD\DomainHostingLinks::legacyChoiceRefused($links_available, $_POST)) echo $form->showInputHidden('new_services_absent', '1');
    // An Add Domains form refused before the update keeps its chosen service, so a Save after the update is checked against it
    if (!$links_available && $action == 'AD' && DomainMOD\DomainHostingLinks::legacyChoiceRefused($links_available, $_POST)) echo $form->showInputHidden('new_service_id', (string) DomainMOD\Hosting::postedInt($_POST['new_service_id'], 0));
    echo $form->showFormBottom('');

} else { ?>

    <div class="domainmod-back-next"><?php echo $layout->linkButton('../', _('Go Back'), 'secondary', 'bi-arrow-left'); ?></div><?php

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<?php require_once DIR_INC . '/layout/date-picker-footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/bulk-domain-picker.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/hosting-service-ip.js'); ?>"></script>
</body>
</html>
