<?php
/**
 * /domains/ledger.php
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
require_once __DIR__ . '/../_includes/start-session.inc.php';
require_once __DIR__ . '/../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$log = new DomainMOD\Log('/domains/ledger.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/domains-ledger.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

/*
 * One Profit and Loss entry for a domain (the ledger, see DomainMOD\DomainLedger): a new one (no id), one of the
 * domain's own, loaded by both its id and the domain, to edit or delete, or a renewal offer (renewal, a one-use token
 * the edit page or Refresh made) to record. The page works only while Profit and Loss is there, and every outcome that
 * doesn't draw the form goes back to the domain's edit page.
 */
$did = (int) (is_scalar($_REQUEST['did'] ?? null) ? $_REQUEST['did'] : 0);
$lid = (int) (is_scalar($_REQUEST['id'] ?? null) ? $_REQUEST['id'] : 0);
$renewal_token = is_string($_REQUEST['renewal'] ?? null) ? $_REQUEST['renewal'] : '';
$edit_page = WEB_ROOT . '/domains/edit.php?did=' . $did;
$user_id = (int) ($_SESSION['s_user_id'] ?? 0);

if (!DomainMOD\DomainLedger::isAvailable($pdo)) {
    $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainLedger::unavailableMessage($pdo), ENT_QUOTES, 'UTF-8') . '<BR>';
    header('Location: ' . $edit_page);
    exit;
}

$stmt = $pdo->prepare("
    SELECT domain, active, status_date, status_revision
    FROM domains
    WHERE id = :did");
$stmt->bindValue('did', $did, PDO::PARAM_INT);
$stmt->execute();
$domain_row = $stmt->fetch(PDO::FETCH_ASSOC);
$stmt->closeCursor();

if ($domain_row === false) {
    $_SESSION['s_message_danger'] .= _('That domain no longer exists.') . '<BR>';
    header('Location: ' . WEB_ROOT . '/domains/index.php');
    exit;
}
$domain_name = (string) $domain_row['domain'];

$stored = $lid !== 0 ? DomainMOD\DomainLedger::row($pdo, $did, $lid) : null;
if ($lid !== 0 && $stored === null) {
    $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainLedger::changedMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
    header('Location: ' . $edit_page);
    exit;
}

$today = $time->userToday();
$timestamp = $time->stamp();
$marketplaces = DomainMOD\DomainInvesting::marketplaces($pdo);
$currencies = DomainMOD\DomainInvesting::currencies($pdo);
$currency_codes = array();
foreach ($currencies as $currency_row) $currency_codes[(int) $currency_row->id] = (string) $currency_row->currency;
list($default_currency_id, $default_currency_code) = DomainMOD\DomainLedger::defaultCurrency($pdo, $user_id);

$posted_text = function ($name) {
    return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
};
$esc = function ($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};

// The domain, locked, inside a write's transaction (null when it's gone)
$lock_domain = function () use ($pdo, $did) {
    return DomainMOD\DomainLedger::lockDomain($pdo, $did);
};

// The refusals every write shares, each going back to the domain's edit page
$refused = function ($why) use ($pdo, $edit_page) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($why === 'restore') {
        $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
    } elseif ($why === 'gone') {
        $_SESSION['s_message_danger'] .= _('That domain no longer exists.') . '<BR>';
        header('Location: ' . WEB_ROOT . '/domains/index.php');
        exit;
    } elseif ($why === 'status') {
        $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainLedger::statusChangedMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
    } elseif ($why === 'used') {
        $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainLedger::usedMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
    } elseif ($why === 'renewal') {
        $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainLedger::renewalGoneMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
    } elseif ($why === 'paid_through') {
        $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainLedger::paidThroughMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
    } else {
        $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainLedger::changedMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
    }
    header('Location: ' . $edit_page);
    exit;
};

/*
 * Runs $apply (the checks and writes) in one transaction: the restore generation the form was drawn with is checked
 * before it and again once the Change History has the shared restore lock, and anything that has changed saves nothing.
 * $apply returns '' when it wrote, or why not. A database conflict during a restore saves nothing and returns 'conflict'
 * with its message added (see domainmod_restore_is_conflict()).
 */
$write = function (callable $apply, $generation, $failure) use ($pdo, $log, $user_id) {
    if (!DomainMOD\DomainInvesting::generationHolds($generation)) return 'restore';
    try {
        $pdo->beginTransaction();
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_USER, $user_id);
        if (!DomainMOD\DomainInvesting::generationHolds($generation)) {
            $pdo->rollBack();
            return 'restore';
        }
        $why = $apply($history_op);
        if ($why !== '') {
            $pdo->rollBack();
            return $why;
        }
        $history_op->finish();
        $pdo->commit();
        return '';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (domainmod_restore_is_conflict($e)) {
            $_SESSION['s_message_danger'] .= domainmod_restore_conflict_form_message() . '<BR>';
            return 'conflict';
        } else {
            $log->critical($failure, array('Error' => $e));
            $_SESSION['s_message_danger'] .= $failure . '<BR>';
            throw $e;
        }
    }
};

/*
 * ===== An entry =====
 */

// The checks and writes of a save ($values from DomainLedger::checked(), completed below) or a delete (null)
$closing_note = '';
$apply_entry = function ($history_op, $values) use ($pdo, $did, $lid, $posted_text, $lock_domain, $user_id, $timestamp, &$closing_note) {
    $domain = $lock_domain();
    if ($domain === null) return 'gone';
    // A new entry needs the domain as the form saw it: every ledger add, edit, and delete raises status_revision, so a
    // second save of the same form is refused by the database itself
    if ($lid === 0 && $values !== null && (string) $domain['status_revision'] !== $posted_text('new_status_revision')) {
        return 'status';
    }

    $old = null;
    if ($lid !== 0) {
        $old = DomainMOD\DomainLedger::row($pdo, $did, $lid, 'update');
        if ($old === null || (string) $old['revision'] !== $posted_text('new_revision')) return 'changed';
    }
    $rows = DomainMOD\DomainLedger::rowsForDomain($pdo, $did, 'update');

    if ($values !== null) {
        // The marketplace, locked so it can't be deleted before the commit
        if ((int) $values['marketplace_id'] !== 0) {
            $names = DomainMOD\DomainInvesting::lockMarketplaces($pdo, array((int) $values['marketplace_id']));
            if (!isset($names[(int) $values['marketplace_id']])) return 'marketplace';
        }
        if (!DomainMOD\DomainOffers::lockCurrency($pdo, $values['currency_id'])) return 'currency';

        // Which ownership period a Sale belongs to (section 3.6): a chosen "Sale Of" must still name a Purchase row of
        // the domain (not this one), and without the choice a new Sale (or a row turned into one) links to the
        // Purchase that sets Acquired by its date, while an existing Sale keeps its link while it still names one
        if ((int) $values['type'] === DomainMOD\DomainLedger::TYPE_SALE) {
            $purchase_ids = array();
            foreach ($rows as $row) {
                if ((int) $row['type'] === DomainMOD\DomainLedger::TYPE_PURCHASE && (int) $row['id'] !== $lid) $purchase_ids[] = (int) $row['id'];
            }
            if ($posted_text('new_sale_of_shown') === '1') {
                if ((int) $values['period_id'] !== 0 && !in_array((int) $values['period_id'], $purchase_ids, true)) return 'changed';
            } elseif ($old !== null && (int) $old['type'] === DomainMOD\DomainLedger::TYPE_SALE) {
                $values['period_id'] = in_array((int) $old['period_id'], $purchase_ids, true) ? (int) $old['period_id'] : 0;
            } else {
                $values['period_id'] = DomainMOD\DomainLedger::periodAt($rows, $values['date'], $lid === 0 ? PHP_INT_MAX : $lid,
                    $lid !== 0 ? array($lid) : array());
            }
        } else {
            $values['period_id'] = 0;
        }

        // An edit never changes paid_through: one that leaves the row a Renewal or Transfer is refused when another such
        // row in the ownership period its new date falls in already has the same paid_through
        if ($old !== null && (string) $old['paid_through'] !== DomainMOD\DomainLedger::NOT_SET
            && in_array((int) $values['type'], array(DomainMOD\DomainLedger::TYPE_RENEWAL, DomainMOD\DomainLedger::TYPE_TRANSFER), true)
            && DomainMOD\DomainLedger::paidThroughTaken($pdo, $did, $old['paid_through'], $values['date'], $lid, $lid)) {
            return 'paid_through';
        }
    }

    // A Purchase deleted or turned into another type takes its Sale rows' links with it
    if ($old !== null && (int) $old['type'] === DomainMOD\DomainLedger::TYPE_PURCHASE
        && ($values === null || (int) $values['type'] !== DomainMOD\DomainLedger::TYPE_PURCHASE)) {
        DomainMOD\DomainLedger::clearPeriodLinks($pdo, $did, $lid, function ($before, $after) use ($history_op, $pdo, $did) {
            DomainMOD\DomainLedger::record($history_op, $pdo, $did, (int) $before['id'], $before, $after);
        }, $timestamp);
    }

    if ($values === null) {
        DomainMOD\DomainLedger::delete($pdo, $did, $lid);
        DomainMOD\DomainLedger::bumpStatusRevision($pdo, $did);
        DomainMOD\DomainLedger::record($history_op, $pdo, $did, $lid, $old, null);
        return '';
    }

    $id = DomainMOD\DomainLedger::write($pdo, $did, $lid, $values, $user_id, $timestamp);
    DomainMOD\DomainLedger::bumpStatusRevision($pdo, $did);
    $new = $values + array('transaction_date' => $values['date'], 'paid_through' => $old['paid_through'] ?? DomainMOD\DomainLedger::NOT_SET);
    DomainMOD\DomainLedger::record($history_op, $pdo, $did, $id, $old, $new);

    // A Sale saved while the domain is Sold with an Unknown closing date can set it (section 3.5)
    $closing_note = '';
    if ((int) $values['type'] === DomainMOD\DomainLedger::TYPE_SALE && (int) $domain['active'] === DomainMOD\DomainLedger::STATUS_SOLD
        && (string) $domain['status_date'] === DomainMOD\DomainLedger::NOT_SET) {
        $after = DomainMOD\DomainLedger::rowsForDomain($pdo, $did, 'update');
        $sale = array('id' => $id, 'type' => DomainMOD\DomainLedger::TYPE_SALE, 'date' => $values['date'], 'period_id' => $values['period_id']);
        if (DomainMOD\DomainLedger::saleSetsClosing($after, $sale)) {
            $before = $history_op->capture('domain', array($did), array('status_date'), false);
            $stmt = $pdo->prepare("
                UPDATE domains
                SET status_date = :status_date
                WHERE id = :id");
            $stmt->bindValue('status_date', $values['date'], PDO::PARAM_STR);
            $stmt->bindValue('id', $did, PDO::PARAM_INT);
            $stmt->execute();
            $history_op->compare($before);
            $closing_note = 'set';
        } else {
            // Why not: the Sale's date is outside the purchase it sells, or another Sale of that purchase is dated inside it
            $closing_note = DomainMOD\DomainLedger::periodAt($after, $values['date']) !== DomainMOD\DomainLedger::periodOf($after, $sale)
                ? 'outside' : 'other-sale';
        }
    }
    return '';
};

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

if ($renewal_token === '' && $del === 1) {

    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    $deleted_date = (string) ($stored['transaction_date'] ?? '');
    $why = $lid !== 0 ? $write(function ($history_op) use ($apply_entry) {
        return $apply_entry($history_op, null);
    }, $posted_text('new_generation'), 'Unable to delete the Profit and Loss entry') : 'changed';

    if ($why === '') {
        // TRANSLATORS: %s is the date of the Profit and Loss entry that was deleted, such as 2026-12-06.
        $_SESSION['s_message_success'] .= sprintf(_('Entry dated %s deleted'), $esc($deleted_date)) . '<BR>';
    } elseif ($why !== 'conflict') {
        $refused($why);
    }
    header('Location: ' . $edit_page);
    exit;

}

/*
 * ===== A renewal offer =====
 *
 * The button sends only the CSRF field and the token. The offer itself is in the session (DomainLedger::OFFER_TOKENS,
 * see DomainLedger::makeRenewalOffer()), so a user can't change its years, type, or amount. Its booked amount is the
 * quote itself when the quote is in the offer's booked currency, otherwise one converted at a rate fetched for that
 * pair, otherwise one typed on the fallback form below, which shows the offer read-only with only the booked amount and
 * the notes to fill in. Every check is made again under the domain's lock before anything is written.
 */
$renewal = null;
$renewal_booked_error = '';
if ($renewal_token !== '' && $_SERVER['REQUEST_METHOD'] !== 'POST') $refused('renewal');
if ($renewal_token !== '' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    list($renewal, $token_error) = DomainMOD\BulkPreviewTokens::readToken($_SESSION, DomainMOD\DomainLedger::OFFER_TOKENS,
        $renewal_token, $user_id, time());
    if ($token_error !== '' || (int) ($renewal['domain_id'] ?? 0) !== $did) $refused('renewal');

    // The booked amount: the quote, a converted one, or one typed on the fallback form
    $renewal_booked = null;
    $renewal_notes = $posted_text('new_notes');
    $fallback_posted = $posted_text('new_renewal_fallback') === '1';
    if ((int) $renewal['currency_id'] === (int) $renewal['booked_currency_id']) {
        $renewal_booked = $renewal['amount'];
    } elseif ($fallback_posted) {
        list($renewal_booked_error, $typed) = DomainMOD\DomainLedger::parseAmount($posted_text('new_booked_amount'), true);
        if ($renewal_booked_error === '') $renewal_booked = $typed;
    } else {
        $renewal_booked = DomainMOD\DomainLedger::bookedFromRate($pdo, $renewal['amount'],
            DomainMOD\DomainLedger::fetchRate($renewal['currency_code'], $renewal['booked_currency_code']));
    }

    if ($renewal_booked !== null) {

        $why = $write(function ($history_op) use ($pdo, $did, $renewal, $renewal_booked, $renewal_notes, $sanitize, $lock_domain, $user_id, $timestamp) {
            // (as $write checks it: an offer made while the generation couldn't be read holds while it still can't be)
            if (!DomainMOD\DomainInvesting::generationHolds((string) $renewal['generation'])) return 'restore';
            $domain = $lock_domain();
            if ($domain === null) return 'gone';
            $why = DomainMOD\DomainLedger::renewalStillHolds($pdo, $renewal, $domain);
            if ($why !== '') return $why;
            DomainMOD\DomainLedger::book($pdo, $history_op, $did, array('type' => $renewal['type'], 'date' => $renewal['date'],
                'amount' => $renewal['amount'], 'currency_id' => $renewal['currency_id'], 'booked_amount' => $renewal_booked,
                'booked_currency_id' => $renewal['booked_currency_id'], 'years' => $renewal['years'],
                'paid_through' => $renewal['new_expiry'], 'source' => DomainMOD\DomainLedger::SOURCE_AT_FEE,
                'notes' => $sanitize->text($renewal_notes)), $user_id, $timestamp);
            return '';
        }, (string) $renewal['generation'], 'Unable to record the renewal');

        // A failed check drops the token too, so the same offer can't be tried again
        DomainMOD\BulkPreviewTokens::dropToken($_SESSION, DomainMOD\DomainLedger::OFFER_TOKENS, $renewal_token);
        if ($why === '') {
            $_SESSION['s_message_success'] .= htmlspecialchars(DomainMOD\DomainLedger::renewalRecordedMessage($renewal), ENT_QUOTES, 'UTF-8') . '<BR>';
            header('Location: ' . $edit_page);
            exit;
        }
        if ($why === 'conflict') {
            header('Location: ' . $edit_page);
            exit;
        }
        $refused($why === 'changed' ? 'renewal' : $why);

    }

    // No rate (or an amount too large to book): the fallback form, below, asks for the booked amount
    if (!$fallback_posted) $renewal_booked_error = '';
    if ($fallback_posted && $renewal_booked_error !== '') $form->addFieldError('new_booked_amount', $renewal_booked_error);

}

// A link drawn before a restore (the edit page's links carry its generation) opens nothing, since its ids may now name
// another domain's entry
$link_generation = is_string($_GET['gen'] ?? null) ? $_GET['gen'] : (string) DomainMOD\RestoreGeneration::current();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !DomainMOD\DomainInvesting::generationHolds($link_generation)) {
    $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
    header('Location: ' . $edit_page);
    exit;
}

// The booked currency: a new entry's is the user's default as it is now, and an existing one keeps its own
$booked_currency_id = $stored !== null ? (int) $stored['booked_currency_id'] : $default_currency_id;
$booked_hint = '';

// The form's values: as posted, or the stored entry's, or a new entry's defaults (a Purchase today, in the user's
// currency)
$entry_token = '';
if ($renewal_token === '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $state = DomainMOD\DomainLedger::postedState($_POST);
    $revision = $posted_text('new_revision');
    $status_revision = $posted_text('new_status_revision');
    $generation = $posted_text('new_generation');
    $drawn_booked_currency = $posted_text('new_booked_currency_id');
    $entry_token = $posted_text('new_entry_token');
} elseif ($stored !== null) {
    $state = array('type' => (string) (int) $stored['type'], 'date' => (string) $stored['transaction_date'],
        'amount' => (string) $stored['amount'], 'currency_id' => (string) (int) $stored['currency_id'],
        'booked_amount' => '', 'booked_currency_id' => (string) (int) $stored['booked_currency_id'],
        'years' => (int) $stored['years'] > 0 ? (string) (int) $stored['years'] : '',
        'method' => (string) (int) $stored['method'], 'marketplace_id' => (string) (int) $stored['marketplace_id'],
        'period_id' => (string) (int) $stored['period_id'], 'notes' => (string) $unsanitize->text($stored['notes']));
    $revision = (string) (int) $stored['revision'];
    $status_revision = (string) (int) $domain_row['status_revision'];
    $generation = $link_generation;
    $drawn_booked_currency = (string) $booked_currency_id;
} else {
    // A new entry starts as a Purchase, or as the type its link asks for (the edit page's "Add the sale" asks for a Sale)
    $link_type = is_string($_GET['type'] ?? null) && ctype_digit($_GET['type'])
        && isset(DomainMOD\DomainLedger::types()[(int) $_GET['type']]) ? (int) $_GET['type'] : DomainMOD\DomainLedger::TYPE_PURCHASE;
    // and a Sale for a Sold domain starts on its closing date, so it lands in the period the domain closed in
    // (a closing date after the user's today, set by someone in a later time zone, can't be saved yet, so it starts today)
    $link_date = $link_type === DomainMOD\DomainLedger::TYPE_SALE && (int) $domain_row['active'] === DomainMOD\DomainLedger::STATUS_SOLD
        && DomainMOD\DomainLedger::isRealDate((string) $domain_row['status_date'])
        && (string) $domain_row['status_date'] !== DomainMOD\DomainInvesting::NOT_SET
        && (string) $domain_row['status_date'] <= (string) $today ? (string) $domain_row['status_date'] : $today;
    $state = array('type' => (string) $link_type, 'date' => $link_date, 'amount' => '',
        'currency_id' => (string) $default_currency_id, 'booked_amount' => '', 'booked_currency_id' => (string) $default_currency_id,
        'years' => '1', 'method' => (string) DomainMOD\DomainLedger::METHOD_HAND, 'marketplace_id' => '0', 'period_id' => '',
        'notes' => '');
    $revision = '0';
    $status_revision = (string) (int) $domain_row['status_revision'];
    $generation = $link_generation;
    $drawn_booked_currency = (string) $booked_currency_id;
}

if ($renewal_token === '' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    // A new entry's form is used once (a resubmitted or retried Add Entry is refused rather than booking the same payment
    // twice)
    if ($lid === 0) {
        list($token_data, $token_error) = DomainMOD\BulkPreviewTokens::readToken($_SESSION, DomainMOD\DomainLedger::ENTRY_TOKENS,
            $entry_token, $user_id, time());
        if ($token_error !== '' || (int) ($token_data['domain_id'] ?? 0) !== $did) $refused('used');
    }

    $values = DomainMOD\DomainLedger::checked($form, $state, $today, array_keys($currency_codes), array_keys($marketplaces),
        $stored !== null ? (string) $stored['transaction_date'] : '');

    if ($values !== null) {

        // The booked amount (section 5): a booked amount typed for another currency than the server would now book in is
        // refused and the field relabelled, the same currency books the amount itself, a typed one is used as typed, an
        // edit that leaves the amount and currency alone keeps its booking, and otherwise a rate is fetched for the pair
        // before the transaction starts
        $values['booked_currency_id'] = $booked_currency_id;
        $booked = null;
        if ((int) $values['currency_id'] === $booked_currency_id) {
            $booked = $values['amount'];
        } elseif ($values['booked_amount'] !== '' && (string) $booked_currency_id !== $drawn_booked_currency) {
            $form->addFieldError('new_booked_amount', DomainMOD\DomainLedger::bookedRelabelledMessage());
            $state['booked_amount'] = '';
        } elseif ($values['booked_amount'] !== '') {
            $booked = $values['booked_amount'];
        } elseif ($stored !== null && DomainMOD\DomainLedger::compare($values['amount'], $stored['amount']) === 0
            && (int) $values['currency_id'] === (int) $stored['currency_id']) {
            $booked = DomainMOD\DomainLedger::amount($stored['booked_amount']);
        } else {
            $booked = DomainMOD\DomainLedger::bookedFromRate($pdo, $values['amount'], DomainMOD\DomainLedger::fetchRate(
                $currency_codes[(int) $values['currency_id']] ?? '', $currency_codes[$booked_currency_id] ?? ''));
            if ($booked === null) {
                $form->addFieldError('new_booked_amount', DomainMOD\DomainLedger::noRateMessage($currency_codes[$booked_currency_id] ?? ''));
                if ($stored !== null) $booked_hint = DomainMOD\DomainLedger::amount($stored['booked_amount']);
            }
        }

        if ($booked !== null) {

            $values['booked_amount'] = $booked;
            // An At Fee row whose amount or currency is corrected becomes Entered
            $values['source'] = DomainMOD\DomainLedger::SOURCE_ENTERED;
            if ($stored !== null) {
                $values['source'] = (int) $stored['source'];
                if ($values['source'] === DomainMOD\DomainLedger::SOURCE_AT_FEE
                    && (DomainMOD\DomainLedger::compare($values['amount'], $stored['amount']) !== 0
                        || (int) $values['currency_id'] !== (int) $stored['currency_id'])) {
                    $values['source'] = DomainMOD\DomainLedger::SOURCE_ENTERED;
                }
            }
            $values['notes'] = $sanitize->text($values['notes']);

            $why = $write(function ($history_op) use ($apply_entry, $values) {
                return $apply_entry($history_op, $values);
            }, $generation, 'Unable to save the Profit and Loss entry');

            if ($why === '') {
                if ($lid === 0) DomainMOD\BulkPreviewTokens::dropToken($_SESSION, DomainMOD\DomainLedger::ENTRY_TOKENS, $entry_token);
                $_SESSION['s_message_success'] .= ($lid === 0 ? _('Entry added') : _('Entry updated')) . '<BR>';
                if ($closing_note === 'set') {
                    /* TRANSLATORS: %s is the date the domain's closing date was set to, such as 2026-12-06. */
                    $_SESSION['s_message_success'] .= $esc(sprintf(_("The domain's closing date was set to the sale's date, %s."), $values['date'])) . '<BR>';
                } elseif ($closing_note === 'outside') {
                    $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . $esc(_("The domain's closing date wasn't set, because the sale's date is outside the purchase it sells.")) . '<BR>';
                } elseif ($closing_note === 'other-sale') {
                    $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . $esc(_("The domain's closing date wasn't set, because the purchase it sells already has a sale recorded.")) . '<BR>';
                }
                header('Location: ' . $edit_page);
                exit;
            }
            if ($why === 'marketplace') {
                $marketplaces = DomainMOD\DomainInvesting::marketplaces($pdo);
                $form->addFieldError('new_marketplace_id', DomainMOD\DomainOffers::marketplaceGoneMessage());
            } elseif ($why === 'currency') {
                $currencies = DomainMOD\DomainInvesting::currencies($pdo);
                $form->addFieldError('new_currency_id', _('Choose the Currency'));
            } elseif ($why !== 'conflict') {
                if ($lid === 0) DomainMOD\BulkPreviewTokens::dropToken($_SESSION, DomainMOD\DomainLedger::ENTRY_TOKENS, $entry_token);
                $refused($why);
            }

        }

    }

    // The form comes back with its errors, and a new entry's with a new token. A booked amount typed while another
    // default currency was shown is cleared, since the form comes back labelled with the current one.
    if ($lid === 0) DomainMOD\BulkPreviewTokens::dropToken($_SESSION, DomainMOD\DomainLedger::ENTRY_TOKENS, $entry_token);
    if ($state['booked_amount'] !== '' && $drawn_booked_currency !== (string) $booked_currency_id) {
        // (the field was hidden, and ignored, while the payment's currency was the one shown)
        if ($state['currency_id'] !== $drawn_booked_currency) {
            $form->addFieldError('new_booked_amount', DomainMOD\DomainLedger::bookedRelabelledMessage());
        }
        $state['booked_amount'] = '';
    }
    $drawn_booked_currency = (string) $booked_currency_id;

}

if ($renewal_token === '' && $lid === 0) {
    $entry_token = DomainMOD\BulkPreviewTokens::saveToken($_SESSION, DomainMOD\DomainLedger::ENTRY_TOKENS, $user_id,
        array('domain_id' => $did), time());
}

// The domain's rows, for the "Sale Of" choice (shown only with two or more other Purchase rows)
$domain_rows = DomainMOD\DomainLedger::rowsForDomain($pdo, $did);
$sale_of = DomainMOD\DomainLedger::saleOfChoices($domain_rows, $currency_codes, $lid);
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
// TRANSLATORS: %s is the domain the entry is for.
echo '<p>' . sprintf($esc(_('For %s')), '<a href="edit.php?did=' . $did . '">' . $layout->ltr(html_entity_decode($domain_name, ENT_QUOTES, 'UTF-8')) . '</a>') . '</p>';

$booked_code = $currency_codes[$booked_currency_id] ?? '';

if ($renewal !== null) {

    // The renewal offer's fallback form: the offer read-only, with the booked amount (required) and the notes
    $types = DomainMOD\DomainLedger::types();
    echo $layout->factList(array(
        array('label' => _('Type'), 'value' => $types[(int) $renewal['type']] ?? ''),
        array('label' => _('Date'), 'value' => $renewal['date'], 'ltr' => true),
        array('label' => _('Amount'), 'value' => trim($renewal['amount'] . ' ' . $renewal['currency_code']), 'ltr' => true),
        array('label' => _('Years'), 'value' => (string) (int) $renewal['years']),
        array('label' => _('Paid Through'), 'value' => $renewal['new_expiry'], 'ltr' => true)));
    echo '<p>' . $esc(DomainMOD\DomainLedger::noRateMessage($renewal['booked_currency_code'])) . '</p>';
    echo $form->showFormTop('');
    /* TRANSLATORS: %s is a currency code, such as USD. */
    echo $form->showInputText('new_booked_amount', sprintf(_('Amount in %s'), $renewal['booked_currency_code']),
        $esc(DomainMOD\DomainLedger::bookedHelp($renewal['booked_currency_code'])), $posted_text('new_booked_amount'), '15', '', '1', '', '', '', 'ltr');
    echo $form->showInputTextarea('new_notes', _('Notes'), $esc(DomainMOD\DomainLedger::notesHint()), $posted_text('new_notes'), '', '', '');
    echo $form->showInputHidden('did', (string) $did);
    echo $form->showInputHidden('renewal', $renewal_token);
    echo $form->showInputHidden('new_renewal_fallback', '1');
    echo $form->showSubmitButton(_('Record the Renewal'), '', '');
    echo $form->showFormBottom('');

} else {

    echo $form->showFormTop('');
    echo '<div data-domainmod-ledger-form data-domainmod-booked-currency="' . $esc((string) $booked_currency_id) . '">';

    echo $form->showDropdownTop('new_type', _('Type'), '', '1', '');
    foreach (DomainMOD\DomainLedger::types() as $type_value => $type_label) {
        echo $form->showDropdownOption((string) $type_value, $type_label, $state['type']);
    }
    echo $form->showDropdownBottom('', 'new_type');

    echo '<div data-domainmod-ledger-method>';
    echo $form->showDropdownTop('new_method', _('Method'), '', '1', '');
    foreach (DomainMOD\DomainLedger::methods() as $method_value => $method_label) {
        echo $form->showDropdownOption((string) $method_value, $method_label, $state['method']);
    }
    echo $form->showDropdownBottom('', 'new_method');
    echo '</div>';

    echo $form->showInputText('new_date', _('Date') . ' (YYYY-MM-DD)', $esc(_('The day it was paid or received.')), $state['date'], '10', '', '1', '', '');

    echo $form->showInputText('new_amount', _('Amount'), '', $state['amount'], '15', '', '1', '', '', '', 'ltr');
    echo $form->showDropdownTop('new_currency_id', _('Currency'), '', '1', '');
    foreach ($currencies as $currency_row) {
        echo $form->showDropdownOption((string) $currency_row->id, $currency_row->name . ' (' . $currency_row->currency . ')', $state['currency_id']);
    }
    echo $form->showDropdownBottom('', 'new_currency_id');

    // The booked amount, shown while the currency paid isn't the booked currency
    echo '<div data-domainmod-ledger-booked>';
    $booked_subtext = DomainMOD\DomainLedger::bookedHelp($booked_code);
    /* TRANSLATORS: %s is a booked amount kept before the entry's amount changed, such as 12.99. */
    if ($booked_hint !== '') $booked_subtext .= ' ' . sprintf(_('It was %s.'), $booked_hint);
    /* TRANSLATORS: %s is a currency code, such as USD. */
    echo $form->showInputText('new_booked_amount', sprintf(_('Amount in %s'), $booked_code), $esc($booked_subtext),
        $state['booked_amount'], '15', '', '', '', '', '', 'ltr');
    echo '</div>';

    echo '<div data-domainmod-ledger-years>';
    echo $form->showInputText('new_years', _('Years'), $esc(_('The registry years paid for, from 1 to 10.')), $state['years'], '2', '', '', '', '', '', 'ltr');
    echo '</div>';

    echo '<div data-domainmod-ledger-marketplace>';
    echo $form->showDropdownTop('new_marketplace_id', _('Marketplace'), '', '', '');
    echo $form->showDropdownOption('0', _('None'), $state['marketplace_id']);
    foreach ($marketplaces as $marketplace_id => $marketplace_name) {
        echo $form->showDropdownOption((string) $marketplace_id, $marketplace_name, $state['marketplace_id']);
    }
    echo $form->showDropdownBottom('', 'new_marketplace_id');
    echo '</div>';

    if (count($sale_of) >= 2) {
        echo '<div data-domainmod-ledger-sale-of>';
        echo $form->showDropdownTop('new_period_id', _('Sale Of'), $esc(_('The purchase this sale belongs to.')), '', '');
        echo $form->showDropdownOption('0', _("Go by the sale's date"), $state['period_id']);
        foreach ($sale_of as $purchase_id => $purchase_label) {
            echo $form->showDropdownOption((string) $purchase_id, $purchase_label, $state['period_id']);
        }
        echo $form->showDropdownBottom('', 'new_period_id');
        echo $form->showInputHidden('new_sale_of_shown', '1');
        echo '</div>';
    }

    if ($stored !== null && (string) $stored['paid_through'] !== DomainMOD\DomainLedger::NOT_SET) {
        echo $layout->factList(array(array('label' => _('Paid Through'), 'value' => $stored['paid_through'], 'ltr' => true)));
    }

    echo $form->showInputTextarea('new_notes', _('Notes'), $esc(DomainMOD\DomainLedger::notesHint()), $state['notes'], '', '', '');
    echo '</div>';

    echo $form->showInputHidden('did', (string) $did);
    if ($lid !== 0) echo $form->showInputHidden('id', (string) $lid);
    echo $form->showInputHidden('new_revision', $revision);
    echo $form->showInputHidden('new_status_revision', $status_revision);
    echo $form->showInputHidden('new_generation', $generation);
    echo $form->showInputHidden('new_booked_currency_id', $drawn_booked_currency);
    if ($lid === 0) echo $form->showInputHidden('new_entry_token', $entry_token);
    echo $form->showSubmitButton($lid === 0 ? _('Add Entry') : _('Save'), '', '');
    echo $form->showFormBottom('');

    if ($lid !== 0 && $stored !== null && ($_SESSION['s_read_only'] ?? '') != '1') {
        // The stored entry's date (what's deleted), never the posted one, which the dialog would show as HTML
        $layout->dangerZone(_('Entry'), (string) $stored['transaction_date'], 'ledger.php?' . http_build_query(array('did' => $did, 'id' => $lid)),
            _('Delete this entry'), $esc(_("This removes the entry from the domain's Profit and Loss. It can't be undone.")), 2,
            array('new_revision' => $revision, 'new_generation' => $generation));
    }

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<?php
// The calendar runs through the user's today, or a later date the stored entry has (one saved by a user whose today is
// a day ahead), so the stored date still shows and can be kept, as the server allows
$date_picker_offer = $today;
if ($stored !== null) $date_picker_offer = max($date_picker_offer, (string) $stored['transaction_date']);
require_once DIR_INC . '/layout/date-picker-footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/ledger-form.js'); ?>"></script>
</body>
</html>
