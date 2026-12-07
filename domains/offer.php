<?php
/**
 * /domains/offer.php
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
$log = new DomainMOD\Log('/domains/offer.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/domains-offer.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

/*
 * One inquiry or offer for a domain (the offers log, see DomainMOD\DomainOffers): a new one (no id), or one of the
 * domain's own, loaded by both its id and the domain, to edit or delete. The page works only while the offers log is
 * there, and every outcome that doesn't draw the form goes back to the domain's edit page.
 */
$did = (int) (is_scalar($_REQUEST['did'] ?? null) ? $_REQUEST['did'] : 0);
$oid = (int) (is_scalar($_REQUEST['id'] ?? null) ? $_REQUEST['id'] : 0);
$edit_page = WEB_ROOT . '/domains/edit.php?did=' . $did;

if (!DomainMOD\DomainOffers::isAvailable($pdo)) {
    $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainOffers::unavailableMessage($pdo), ENT_QUOTES, 'UTF-8') . '<BR>';
    header('Location: ' . $edit_page);
    exit;
}

$stmt = $pdo->prepare("
    SELECT domain
    FROM domains
    WHERE id = :did");
$stmt->bindValue('did', $did, PDO::PARAM_INT);
$stmt->execute();
$domain_name = $stmt->fetchColumn();
$stmt->closeCursor();

if ($domain_name === false) {
    $_SESSION['s_message_danger'] .= _('That domain no longer exists.') . '<BR>';
    header('Location: ' . WEB_ROOT . '/domains/index.php');
    exit;
}

$stored = $oid !== 0 ? DomainMOD\DomainOffers::offer($pdo, $did, $oid) : null;
if ($oid !== 0 && $stored === null) {
    $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainOffers::changedMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
    header('Location: ' . $edit_page);
    exit;
}

$today = $time->userToday();
$marketplaces = DomainMOD\DomainInvesting::marketplaces($pdo);
$currencies = DomainMOD\DomainInvesting::currencies($pdo);
$default_currency_id = DomainMOD\DomainInvesting::currencyId($pdo, $_SESSION['s_default_currency'] ?? '');

// What the form was drawn with: the offer's revision, its outcome and outcome date (for the Outcome Date's default),
// and the restore generation
$posted_text = function ($name) {
    return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
};

// The checks and writes of a save or delete, inside $write's transaction (below)
$apply = function ($history_op, $values) use ($pdo, $did, $oid, $time, $posted_text) {
    if (!DomainMOD\DomainInvesting::generationHolds($posted_text('new_generation'))) return 'restore';

    $stmt = $pdo->prepare("
        SELECT id
        FROM domains
        WHERE id = :did
        FOR UPDATE");
    $stmt->bindValue('did', $did, PDO::PARAM_INT);
    $stmt->execute();
    $found = $stmt->fetchColumn() !== false;
    $stmt->closeCursor();
    if (!$found) return 'gone';

    $old = null;
    if ($oid !== 0) {
        $old = DomainMOD\DomainOffers::lockOffer($pdo, $did, $oid);
        if ($old === null || (string) $old['revision'] !== $posted_text('new_revision')) return 'changed';
    }

    // The marketplaces both values name, locked so they can't be deleted before the commit, with their names
    $names = DomainMOD\DomainInvesting::lockMarketplaces($pdo, array_filter(array((int) ($old['marketplace_id'] ?? 0),
        (int) ($values['marketplace_id'] ?? 0))));
    if ($values !== null && (int) $values['marketplace_id'] !== 0 && !isset($names[(int) $values['marketplace_id']])) {
        return 'marketplace';
    }
    if ($values !== null && (int) $values['currency_id'] !== 0
        && !DomainMOD\DomainOffers::lockCurrency($pdo, $values['currency_id'])) {
        return 'currency';
    }
    $codes = $pdo->query("SELECT id, currency FROM currencies")->fetchAll(PDO::FETCH_KEY_PAIR);
    $value_of = function ($row) use ($names, $codes) {
        if ($row === null) return '';
        return DomainMOD\DomainOffers::historyValue($row, $names[(int) $row['marketplace_id']] ?? '',
            $codes[(int) $row['currency_id']] ?? '');
    };

    if ($values === null) {
        DomainMOD\DomainOffers::delete($pdo, $did, $oid);
        $history_op->record('domain', $did, DomainMOD\DomainOffers::historyField($oid), $value_of($old), '');
    } else {
        $id = DomainMOD\DomainOffers::write($pdo, $did, $oid, $values, $_SESSION['s_user_id'], $time->stamp());
        $history_op->record('domain', $did, DomainMOD\DomainOffers::historyField($id), $value_of($old), $value_of($values));
    }
    return '';
};

/*
 * A save ($values from DomainMOD\DomainOffers::checked()) or a delete (null), in one transaction: the restore generation
 * the form was drawn with is checked before it and again once the Change History has the shared restore lock, then the
 * domain is locked, and for an edit or delete the offer (with the revision the form was drawn with), then the
 * marketplace and currency. Anything that has changed saves nothing, and the transaction is rolled back before the
 * action lets go of its lock. Returns '' when it was written, or why not: 'restore', 'gone' (the domain), 'changed'
 * (the offer), 'marketplace', or 'currency' (deleted since the form was opened).
 */
$write = function ($values) use ($pdo, $apply, $posted_text) {
    if (!DomainMOD\DomainInvesting::generationHolds($posted_text('new_generation'))) return 'restore';
    try {
        $pdo->beginTransaction();
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_USER, $_SESSION['s_user_id']);
        $why = $apply($history_op, $values);
        if ($why !== '') {
            $pdo->rollBack();
            return $why;
        }
        $history_op->finish();
        $pdo->commit();
        return '';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
};

// The refusals every write shares: each goes back to the domain's edit page, apart from a deleted marketplace or
// currency, which marks the field and keeps what was typed
$refused = function ($why) use ($pdo, $edit_page) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($why === 'restore') {
        $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
    } elseif ($why === 'gone') {
        $_SESSION['s_message_danger'] .= _('That domain no longer exists.') . '<BR>';
        header('Location: ' . WEB_ROOT . '/domains/index.php');
        exit;
    } else {
        $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainOffers::changedMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
    }
    header('Location: ' . $edit_page);
    exit;
};

$del = DomainMOD\Form::postedAction('del') ? 1 : 0; // the Danger Zone's delete, posted (see DomainMOD\Layout::dangerZone())

if ($del === 1) {

    // A refusal, like every outcome that doesn't delete, goes back to the domain's edit page
    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    $deleted_date = (string) ($stored['offer_date'] ?? '');
    $why = 'changed';

    try {

        if ($oid !== 0) $why = $write(null);

    } catch (Exception $e) {

        if ($pdo->inTransaction()) $pdo->rollBack();

        // Another request changed the same rows at the same moment: nothing was deleted (see
        // domainmod_restore_is_conflict())
        if (domainmod_restore_is_conflict($e)) {
            $_SESSION['s_message_danger'] .= domainmod_restore_conflict_form_message() . '<BR>';
            $why = 'conflict';
        } else {

            $log_message = 'Unable to delete offer';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

    }

    if ($why === '') {
        // TRANSLATORS: %s is the date of the offer or inquiry that was deleted, such as 2026-12-06.
        $_SESSION['s_message_success'] .= sprintf(_('Offer dated %s deleted'), $deleted_date) . '<BR>';
    } elseif ($why !== 'conflict') {
        $refused($why);
    }

    header('Location: ' . $edit_page);
    exit;

}

// A link drawn before a restore (the edit page's links carry its generation) opens nothing, since its ids may now name
// another domain's offer
$link_generation = is_string($_GET['gen'] ?? null) ? $_GET['gen'] : (string) DomainMOD\RestoreGeneration::current();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !DomainMOD\DomainInvesting::generationHolds($link_generation)) {
    $_SESSION['s_message_danger'] .= DomainMOD\RestoreGeneration::changedMessage() . '<BR>';
    header('Location: ' . $edit_page);
    exit;
}

// The form's values: as posted, or the stored offer's, or a new offer's defaults (today, Direct, Open, and the user's
// currency)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $state = DomainMOD\DomainOffers::postedState($_POST);
    $drawn_outcome = $posted_text('new_drawn_outcome');
    $drawn_date = $posted_text('new_drawn_outcome_date');
    $revision = $posted_text('new_revision');
    $generation = $posted_text('new_generation');
} elseif ($stored !== null) {
    $state = array('kind' => (string) (int) $stored['kind'], 'offer_date' => (string) $stored['offer_date'],
        'amount' => (int) $stored['kind'] === DomainMOD\DomainOffers::KIND_OFFER ? (string) $stored['amount'] : '',
        'currency_id' => (string) (int) ($stored['currency_id'] ?: $default_currency_id),
        'marketplace_id' => (string) (int) $stored['marketplace_id'], 'outcome' => (string) (int) $stored['outcome'],
        'outcome_date' => (int) $stored['outcome'] === DomainMOD\DomainOffers::OUTCOME_OPEN ? '' : (string) $stored['outcome_date'],
        'notes' => (string) $unsanitize->text($stored['notes']));
    $drawn_outcome = $state['outcome'];
    $drawn_date = $state['outcome_date'];
    $revision = (string) (int) $stored['revision'];
    $generation = $link_generation;
} else {
    $state = array('kind' => (string) DomainMOD\DomainOffers::KIND_OFFER, 'offer_date' => $today, 'amount' => '',
        'currency_id' => (string) $default_currency_id, 'marketplace_id' => '0',
        'outcome' => (string) DomainMOD\DomainOffers::OUTCOME_OPEN, 'outcome_date' => '', 'notes' => '');
    $drawn_outcome = '0';
    $drawn_date = '';
    $revision = '0';
    $generation = $link_generation;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrf = new DomainMOD\Csrf();
    $csrf->check($edit_page);
    $system->readOnlyCheck($edit_page); // read-only users can't delete or change data

    $state['outcome_date'] = DomainMOD\DomainOffers::outcomeDate($state['outcome'], $state['outcome_date'], $drawn_outcome,
        $drawn_date, $today);
    $values = DomainMOD\DomainOffers::checked($form, $state, $today, array_column($currencies, 'id'),
        array_keys($marketplaces), $stored !== null ? (string) $stored['offer_date'] : '',
        $stored !== null ? (string) $stored['outcome_date'] : '');

    if ($values !== null) {

        $values['notes'] = $sanitize->text($values['notes']);
        $why = 'changed';
        try {
            $why = $write($values);
        } catch (Exception $e) {

            if ($pdo->inTransaction()) $pdo->rollBack();

            // Another request changed the same rows at the same moment: nothing was saved, and the form shows again with
            // what was typed (see domainmod_restore_is_conflict())
            if (domainmod_restore_is_conflict($e)) {
                $_SESSION['s_message_danger'] .= domainmod_restore_conflict_form_message() . '<BR>';
                $why = 'conflict';
            } else {

                $log_message = 'Unable to save offer';
                $log_extra = array('Error' => $e);
                $log->critical($log_message, $log_extra);

                $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                throw $e;

            }

        }

        if ($why === '') {
            $_SESSION['s_message_success'] .= ($oid === 0 ? _('Offer added') : _('Offer updated')) . '<BR>';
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
            $refused($why);
        }

    }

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
$esc = function ($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};
// TRANSLATORS: %s is the domain the offer is for.
echo '<p>' . sprintf($esc(_('For %s')), '<a href="edit.php?did=' . $did . '">' . $layout->ltr(html_entity_decode((string) $domain_name, ENT_QUOTES, 'UTF-8')) . '</a>') . '</p>';

echo $form->showFormTop('');
echo '<div data-domainmod-offer-form data-domainmod-today="' . $esc($today) . '">';

echo $form->showDropdownTop('new_kind', _('Kind'), '', '1', '');
foreach (DomainMOD\DomainOffers::kinds() as $kind_value => $kind_label) {
    echo $form->showDropdownOption((string) $kind_value, $kind_label, $state['kind']);
}
echo $form->showDropdownBottom('', 'new_kind');

echo $form->showInputText('new_offer_date', _('Date') . ' (YYYY-MM-DD)', '', $state['offer_date'], '10', '', '1', '', '');

echo '<div data-domainmod-offer-amount>';
echo $form->showInputText('new_amount', _('Amount'), '', $state['amount'], '15', '', '1', '', '', '', 'ltr');
echo $form->showDropdownTop('new_currency_id', _('Currency'), '', '1', '');
foreach ($currencies as $currency_row) {
    echo $form->showDropdownOption((string) $currency_row->id, $currency_row->name . ' (' . $currency_row->currency . ')', $state['currency_id']);
}
echo $form->showDropdownBottom('', 'new_currency_id');
echo '</div>';

echo $form->showDropdownTop('new_marketplace_id', _('Marketplace'), '', '1', '');
echo $form->showDropdownOption('0', DomainMOD\DomainOffers::directLabel(), $state['marketplace_id']);
foreach ($marketplaces as $marketplace_id => $marketplace_name) {
    echo $form->showDropdownOption((string) $marketplace_id, $marketplace_name, $state['marketplace_id']);
}
echo $form->showDropdownBottom('', 'new_marketplace_id');

echo $form->showDropdownTop('new_outcome', _('Outcome'), '', '1', '');
foreach (DomainMOD\DomainOffers::outcomes() as $outcome_value => $outcome_label) {
    echo $form->showDropdownOption((string) $outcome_value, $outcome_label, $state['outcome']);
}
echo $form->showDropdownBottom('', 'new_outcome');

echo '<div data-domainmod-offer-outcome-date>';
echo $form->showInputText('new_outcome_date', _('Outcome Date') . ' (YYYY-MM-DD)', $esc(DomainMOD\DomainOffers::outcomeDateHint()),
    $state['outcome_date'], '10', '', '', '', '');
echo '</div>';

echo $form->showInputTextarea('new_notes', _('Notes'), $esc(DomainMOD\DomainOffers::notesHint()), $state['notes'], '', '', '');

// Inside the form's wrapper, since its script (js/offer-form.js) sets them as it applies the Outcome Date's default
echo $form->showInputHidden('new_drawn_outcome', $drawn_outcome);
echo $form->showInputHidden('new_drawn_outcome_date', $drawn_date);
echo '</div>';
echo $form->showInputHidden('did', (string) $did);
if ($oid !== 0) echo $form->showInputHidden('id', (string) $oid);
echo $form->showInputHidden('new_revision', $revision);
echo $form->showInputHidden('new_generation', $generation);
echo $form->showSubmitButton($oid === 0 ? _('Add Offer') : _('Save'), '', '');
echo $form->showFormBottom('');

// Record the Sale (Profit and Loss, see DomainMOD\DomainLedger::saleOfferProblem()): an accepted offer that can still be
// booked as the domain's sale opens the domain's edit page with Sold chosen and the Sale block filled in from it
if ($stored !== null && ($_SESSION['s_read_only'] ?? '') != '1' && DomainMOD\DomainLedger::isAvailable($pdo)
    && DomainMOD\DomainLedger::saleOfferProblem($pdo, $did, $oid) === '') {
    $stmt = $pdo->prepare("
        SELECT active
        FROM domains
        WHERE id = :did");
    $stmt->bindValue('did', $did, PDO::PARAM_INT);
    $stmt->execute();
    $sold_now = (int) $stmt->fetchColumn() === DomainMOD\DomainLedger::STATUS_SOLD;
    $stmt->closeCursor();
    if (!$sold_now) {
        echo '<p>' . $layout->linkButton('edit.php?' . http_build_query(array('did' => $did, 'sale_offer' => $oid,
            'gen' => (string) DomainMOD\RestoreGeneration::current())) . '#details',
            _('Record the Sale'), 'outline-secondary', 'bi-cash-coin') . '</p>';
    }
}

if ($oid !== 0 && $stored !== null && ($_SESSION['s_read_only'] ?? '') != '1') {
    // The stored offer's date (what's deleted), never the posted one, which the dialog would show as HTML
    $layout->dangerZone(_('Offer'), (string) $stored['offer_date'], 'offer.php?' . http_build_query(array('did' => $did, 'id' => $oid)),
        _('Delete this offer'), $esc(_("This removes the offer or inquiry from the domain's offers log. It can't be undone.")), 2,
        array('new_revision' => $revision, 'new_generation' => $generation));
}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<?php
// The calendars run through the user's today, or a later date the stored offer has (one saved by a user whose today is
// a day ahead), so the stored date still shows and can be kept, as the server allows
$date_picker_offer = $today;
if ($stored !== null) $date_picker_offer = max($date_picker_offer, (string) $stored['offer_date'], (string) $stored['outcome_date']);
require_once DIR_INC . '/layout/date-picker-footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/offer-form.js'); ?>"></script>
</body>
</html>
