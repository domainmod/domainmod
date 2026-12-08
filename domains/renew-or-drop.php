<?php
/**
 * /domains/renew-or-drop.php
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
$log = new DomainMOD\Log('/domains/renew-or-drop.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$currency = new DomainMOD\Currency();
$dashboard = new DomainMOD\Dashboard();
$maint = new DomainMOD\Maintenance();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/domains-renew-or-drop.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

/*
 * Renew or Drop (see DomainMOD\RenewOrDropReport and DomainMOD\RenewalDecision): the live domains due in the window,
 * with what renewing costs and what's recorded about each, and a Renew and a Drop button on each row (pressing the
 * chosen one again makes the domain Undecided). A decision belongs to one renewal: it's stored with the expiry date it was made for, and counts only while the domain's
 * expiry date still equals it. Before the database update adds the decision columns, or after a restore of an older
 * backup, the page shows only how to turn it on, and nothing reads or writes them.
 */
$available = DomainMOD\RenewalDecision::isAvailable($pdo);
$read_only = ($_SESSION['s_read_only'] ?? '') == '1';

// The window and the Decision filter, from the address (a choice's form posts to the same address, so it comes back to
// the same view, even when the shared security check sends it back before this page runs)
$days = DomainMOD\RenewOrDropReport::days($_GET['days'] ?? null);
$decision = DomainMOD\RenewOrDropReport::decisionFilter($_GET['decision'] ?? null);
$back = DomainMOD\RenewOrDropReport::url($days, $decision);
$today = $time->userToday();

/*
 * A choice (Renew, Drop, or Undecided) or Mark as Expired, posted with the domain's ID, the expiry date its row was
 * drawn with, and the restore generation. Following a link never runs an action. Every post, saved or refused, goes back
 * to the same window and filter, naming the domain so the page opens the table where its row is.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $system->readOnlyCheck(WEB_ROOT . '/domains/' . $back);

    // The pressed button's value: "decide:<domain ID>:<expiry date>:<decision>" or "expire:<domain ID>:<expiry date>"
    $post_choice = is_string($_POST['choice'] ?? null) ? explode(':', $_POST['choice']) : array();
    $post_action = (string) ($post_choice[0] ?? '');
    $post_did = preg_match('/^[1-9][0-9]{0,9}$/', (string) ($post_choice[1] ?? '')) ? (int) $post_choice[1] : 0;
    $post_expiry = (string) ($post_choice[2] ?? '');
    $post_decision = $post_action === 'decide' ? (string) ($post_choice[3] ?? '') : '';
    if (count($post_choice) !== ($post_action === 'decide' ? 4 : 3)) $post_action = '';
    $post_generation = $_POST['generation'] ?? '';
    $go_back = function (array $extra = array()) use ($days, $decision) {
        header('Location: ' . DomainMOD\RenewOrDropReport::url($days, $decision, $extra));
        exit;
    };
    // A refusal names the domain once it's been read (linked to its edit page), since its row may no longer be in the view
    $refuse = function ($message, $domain = '') use ($go_back, $post_did) {
        $named = '';
        if ($domain !== '') {
            $named = '<a href="edit.php?did=' . (int) $post_did . '"><bdi dir="ltr">'
                . htmlspecialchars(html_entity_decode($domain, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '</bdi></a>: ';
        }
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . $named . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '<BR>';
        $go_back($post_did > 0 ? array('focus' => $post_did) : array());
    };

    // The availability check runs before the page decides which action a post is
    if (!$available) $refuse(DomainMOD\DomainInvesting::unavailableMessage());
    if (!in_array($post_action, array('decide', 'expire'), true) || $post_did === 0) $refuse(_('That choice could not be read, so nothing was saved.'));
    if ($post_action === 'decide' && !in_array($post_decision, array('0', '1', '2'), true)) $refuse(_('That choice could not be read, so nothing was saved.'));
    if (!DomainMOD\DomainInvesting::generationHolds($post_generation)) $refuse(DomainMOD\RestoreGeneration::changedMessage());

    $done = null;
    try {

        // REPEATABLE READ, so the domain's locking read holds even on a server whose default is READ COMMITTED
        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
        $pdo->beginTransaction();

        // The choice is recorded in the Change History, in the same transaction, which also takes the shared restore lock
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_USER, $_SESSION['s_user_id']);

        $problem = '';
        if (!DomainMOD\DomainInvesting::generationHolds($post_generation)) $problem = DomainMOD\RestoreGeneration::changedMessage();

        $locked = false;
        if ($problem === '') {
            $stmt = $pdo->prepare("
                SELECT id, domain, active, expiry_date, renewal_decision, renewal_decision_expiry
                FROM domains
                WHERE id = :did
                FOR UPDATE");
            $stmt->bindValue('did', $post_did, PDO::PARAM_INT);
            $stmt->execute();
            $locked = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$locked) {
                $problem = _('That domain no longer exists.');
            } elseif (!DomainMOD\RenewalDecision::isLive($locked['active'])) {
                $problem = DomainMOD\RenewalDecision::closedMessage();
            } elseif (!DomainMOD\RenewalDecision::isSetDate($locked['expiry_date'])) {
                $problem = _("This domain's expiry date isn't set, so no decision was saved. Set its expiry date first.");
            } elseif ((string) $locked['expiry_date'] !== $post_expiry) {
                $problem = DomainMOD\RenewalDecision::expiryChangedMessage();
            }
        }

        if ($problem === '' && $post_action === 'expire') {
            // Everything that made the button appear, checked again under the lock: the domain's current decision is still
            // Drop for the drawn expiry date, and that date has passed (the user's date)
            $state = DomainMOD\RenewalDecision::current($locked['renewal_decision'], $locked['renewal_decision_expiry'],
                $locked['expiry_date'], $locked['active']);
            if ($state !== DomainMOD\RenewalDecision::STATE_DROP) {
                $problem = _("This domain's renewal decision is no longer Drop, so it wasn't marked Expired.");
            } elseif (strcmp((string) $locked['expiry_date'], $today) >= 0) {
                $problem = _("This domain hasn't passed its expiry date yet, so it wasn't marked Expired.");
            }
        }

        if ($problem !== '') {

            if ($pdo->inTransaction()) $pdo->rollBack();
            $refuse($problem, $locked ? (string) $locked['domain'] : '');

        }

        if ($post_action === 'decide') {

            $fields = array('renewal_decision', 'renewal_decision_expiry', 'renewal_decision_date');
            $history_before = $history_op->capture('domain', array($post_did), $fields, false);
            $stmt = $pdo->prepare("
                UPDATE domains
                SET renewal_decision = :renewal_decision,
                    renewal_decision_expiry = :renewal_decision_expiry,
                    renewal_decision_date = :renewal_decision_date,
                    update_time = :timestamp
                WHERE id = :did");
            $stmt->bindValue('renewal_decision', (int) $post_decision, PDO::PARAM_INT);
            $stmt->bindValue('renewal_decision_expiry', (string) $locked['expiry_date'], PDO::PARAM_STR);
            $stmt->bindValue('renewal_decision_date', $today, PDO::PARAM_STR);
            $stmt->bindValue('timestamp', $time->stamp(), PDO::PARAM_STR);
            $stmt->bindValue('did', $post_did, PDO::PARAM_INT);
            $stmt->execute();
            $history_op->compare($history_before);
            $history_op->finish();
            $pdo->commit();
            $done = DomainMOD\RenewalDecision::current((int) $post_decision, (string) $locked['expiry_date'],
                (string) $locked['expiry_date'], $locked['active']);

        } else {

            // What the Bulk Updater's Mark as Expired writes for one domain, through the same code
            $fields = array('active');
            if (DomainMOD\DomainInvesting::isAvailable($pdo)) $fields[] = 'for_sale';
            if (DomainMOD\DomainLedger::statusColumnsAvailable($pdo)) $fields[] = 'status_date';
            $history_before = $history_op->capture('domain', array($post_did), $fields, false);
            DomainMOD\Domain::writeExpired($pdo, array($post_did), $time->stamp(), $today);
            $maint->updateSegments();
            $history_op->compare($history_before);
            $history_op->finish();
            $pdo->commit();
            $done = 'expired';

        }

    } catch (Exception $e) {

        if ($pdo->inTransaction()) $pdo->rollBack();

        $log_message = $post_action === 'expire' ? 'Unable to mark the domain as expired' : 'Unable to save the renewal decision';
        $log_extra = array('Error' => $e);
        $log->critical($log_message, $log_extra);

        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

        throw $e;

    }

    // The message names the domain. When its row has left the view (it no longer matches the filter, or it's now
    // Expired), the message links to its edit page and says why it's no longer listed.
    $name = htmlspecialchars(html_entity_decode((string) $locked['domain'], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
    $link = '<a href="edit.php?did=' . (int) $post_did . '"><bdi dir="ltr">' . $name . '</bdi></a>';
    if ($done === 'expired') {
        /* TRANSLATORS: %s is a domain, linked to its edit page. */
        $_SESSION['s_message_success'] .= sprintf(_('%s was marked Expired, so it is no longer listed here.'), $link) . '<BR>';
        $go_back();
    }
    /* TRANSLATORS: %1$s is a domain, %2$s its renewal decision (Renew, Drop, or Undecided), and %3$s the expiry date the decision is for, such as 2026-12-20. */
    $saved = sprintf(_('%1$s: %2$s, for the renewal due %3$s.'), '<bdi dir="ltr">' . $name . '</bdi>',
        htmlspecialchars(DomainMOD\RenewalDecision::label($done), ENT_QUOTES, 'UTF-8'), htmlspecialchars((string) $locked['expiry_date'], ENT_QUOTES, 'UTF-8'));
    if ($decision !== DomainMOD\RenewOrDropReport::ALL && $done !== $decision) {
        /* TRANSLATORS: %1$s is a domain, linked to its edit page, and %2$s the Decision filter's choice, such as Undecided. */
        $saved .= ' ' . sprintf(_('%1$s no longer matches the %2$s filter, so it is no longer listed here.'), $link,
            htmlspecialchars(DomainMOD\RenewOrDropReport::filterChoices()[$decision], ENT_QUOTES, 'UTF-8'));
        $_SESSION['s_message_success'] .= $saved . '<BR>';
        $go_back();
    }
    $_SESSION['s_message_success'] .= $saved . '<BR>';
    $go_back(array('focus' => $post_did));

}

$rows = array();
$all_rows = array();
$tiles = array();
// The user's currency, read from user_settings as the Profit and Loss report reads it (the session can be out of date
// after a change made in another browser, while the rates and the ledger figures follow what's saved), with the
// session's as a fallback, in the session's key names
$viewer = DomainMOD\ProfitLossReport::viewerCurrency($pdo, $_SESSION['s_user_id'] ?? 0);
$viewer_currency = $viewer['code'] === '' ? array(
    's_default_currency' => (string) ($_SESSION['s_default_currency'] ?? ''),
    's_default_currency_symbol' => (string) ($_SESSION['s_default_currency_symbol'] ?? ''),
    's_default_currency_symbol_order' => (string) ($_SESSION['s_default_currency_symbol_order'] ?? '0'),
    's_default_currency_symbol_space' => (string) ($_SESSION['s_default_currency_symbol_space'] ?? '0'))
    : array('s_default_currency' => $viewer['code'], 's_default_currency_symbol' => $viewer['symbol'],
        's_default_currency_symbol_order' => $viewer['order'], 's_default_currency_symbol_space' => $viewer['space']);
if ($available) {
    // Rates for every currency in use, or the costs and prices below would leave out what uses a missing one
    (new DomainMOD\Conversion())->ensureRates($_SESSION['s_user_id'] ?? 0, $viewer_currency['s_default_currency']);
    $report = new DomainMOD\RenewOrDropReport($pdo, $_SESSION['s_user_id'] ?? 0, $today);
    $parts = $report->parts();
    $all_rows = $report->rows($time->userTodayPlusDays($days, $today));
    $tiles = DomainMOD\RenewOrDropReport::tiles($all_rows);
    $rows = DomainMOD\RenewOrDropReport::filter($all_rows, $decision);
    $rows = $report->attachOffers($rows);
    if ($parts['ledger']) {
        $rows = $report->attachLedger($rows, $viewer);
    }
} else {
    $parts = array('decision' => false, 'for_sale' => false, 'offers' => false, 'ledger' => false);
}

// An exact amount in the user's currency, as HTML (the symbol as stored) or as plain text (for a tile's line)
$money = function ($amount) use ($currency, $viewer_currency) {
    return $currency->formatDecimal((string) $amount, $viewer_currency['s_default_currency_symbol'], $viewer_currency['s_default_currency_symbol_order'], $viewer_currency['s_default_currency_symbol_space']);
};
$money_text = function ($amount) use ($currency, $viewer_currency) {
    return $currency->formatDecimal((string) $amount, html_entity_decode($viewer_currency['s_default_currency_symbol'], ENT_QUOTES, 'UTF-8'),
        $viewer_currency['s_default_currency_symbol_order'], $viewer_currency['s_default_currency_symbol_space']);
};
$yes_no = function ($value) {
    return $value == '1' ? _('Yes') : _('No');
};
$days_left_text = function ($row) {
    if ($row['unset']) return _('Not set');
    return $row['days_left'] < 0 ? _('Overdue') : number_format($row['days_left']);
};
// The table's line under an expiry date: how many days away it is, or how many days ago it passed
$days_away_text = function ($days) {
    if ($days === 0) return _('Today');
    /* TRANSLATORS: %s is a number of days until a domain's expiry date, such as 12. */
    if ($days > 0) return sprintf(ngettext('In %s day', 'In %s days', $days), number_format($days));
    /* TRANSLATORS: %s is a number of days since a domain's expiry date passed, such as 3. */
    return sprintf(ngettext('%s day ago', '%s days ago', -$days), number_format(-$days));
};
$cost_text = function ($row) use ($money) {
    if ((int) $row['has_fee'] !== 1) return _('No fee');
    if ((int) $row['has_rate'] !== 1 || $row['cost'] === null) return _('No rate');
    return $money($row['cost']);
};
$asking_text = function ($row) use ($money) {
    if (DomainMOD\DomainInvesting::isZero((string) ($row['asking_price'] ?? '0'))) {
        return (int) ($row['for_sale'] ?? 0) === 1 ? htmlspecialchars(_('Make an offer'), ENT_QUOTES, 'UTF-8') : '';
    }
    $value = DomainMOD\RenewOrDropReport::askingValue($row);
    return $value === null ? htmlspecialchars(_('No rate'), ENT_QUOTES, 'UTF-8') : $money($value);
};
$figure = function ($row, $key) {
    return isset($row['figures']) && is_array($row['figures']) ? $row['figures'][$key] : null;
};

$window_title = sprintf(_('Overdue domains and domains expiring in the next %s days'), $days);
$export_data = (int) ($_GET['export_data'] ?? 0);

if ($export_data === 1 && $available && $rows) {

    $export = new DomainMOD\Export();
    // Its rows write names and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export_file = $export->openFile(_('renew_or_drop'), $days . '_' . _('days') . '_' . $today);

    $export->writeRow($export_file, array($page_title));
    $export->writeBlankRow($export_file);
    $export->writeRow($export_file, array($window_title . ':', number_format(count($all_rows))));
    if ($decision !== DomainMOD\RenewOrDropReport::ALL) {
        $export->writeRow($export_file, array(_('Decision') . ':', DomainMOD\RenewOrDropReport::filterChoices()[$decision]));
    }
    $export->writeBlankRow($export_file);

    $headings = array(_('Domain'), _('Expiry Date'), _('Days Left'), _('Auto-Renewal'), _('Renewal Cost'));
    if ($parts['ledger']) array_push($headings, _('Purchase'), _('Recorded Costs'), _('Recorded Profit or Loss'), _('Complete'));
    if ($parts['for_sale']) array_push($headings, _('For Sale'), _('Asking Price'));
    if ($parts['offers']) array_push($headings, _('Offers'), _('Highest Offer'));
    array_push($headings, _('Decision'), _('Last Time'), _('Currency'));
    $export->writeRow($export_file, $headings);

    $plain = function ($amount) {
        return $amount === null ? '' : (string) $amount;
    };
    foreach ($rows as $row) {
        $cells = array($row['domain'], $row['unset'] ? '' : $row['expiry_date'], $days_left_text($row), $yes_no($row['autorenew']),
            (int) $row['has_fee'] !== 1 ? _('No fee') : ($row['cost'] === null ? _('No rate') : $row['cost']));
        if ($parts['ledger']) {
            // Blank for a domain with nothing recorded (as the table's Recorded Profit or Loss is), and "No rate" for a purchase
            // that can't be converted
            if ((int) ($figure($row, 'rows') ?? 0) === 0) {
                array_push($cells, '', '', '', '');
            } else {
                $labels = array_intersect_key(DomainMOD\DomainLedger::incompleteReasons(), array_flip($figure($row, 'reasons')));
                array_push($cells, !$figure($row, 'acquired_purchase') ? '' : ($figure($row, 'acquire_value') ?? _('No rate')),
                    $plain($figure($row, 'costs')), $plain($figure($row, 'profit')), $labels ? implode(', ', $labels) : _('Yes'));
            }
        }
        if ($parts['for_sale']) {
            array_push($cells, $yes_no($row['for_sale']), DomainMOD\DomainInvesting::isZero((string) $row['asking_price'])
                ? ((int) $row['for_sale'] === 1 ? _('Make an offer') : '') : $plain(DomainMOD\RenewOrDropReport::askingValue($row) ?? _('No rate')));
        }
        if ($parts['offers']) {
            $summary = $row['offers'] ?? null;
            array_push($cells, $summary === null ? 0 : (int) $summary['count'], $summary === null || (int) $summary['offer_rows'] < 1
                ? '' : ($summary['highest'] === null ? _('No rate') : (string) $summary['highest']));
        }
        array_push($cells, DomainMOD\RenewalDecision::label($row['state']), $row['last_time'], $viewer_currency['s_default_currency']);
        $export->writeRow($export_file, $cells);
    }

    $export->closeFile($export_file);

}

// Where the table opens: on the page that holds the row a choice was just made on, when it's still in the view
$focus = is_string($_GET['focus'] ?? null) && preg_match('/^[1-9][0-9]{0,9}$/', $_GET['focus']) ? (int) $_GET['focus'] : 0;
$focus_index = $focus > 0 ? array_search($focus, array_map('intval', array_column($rows, 'id')), true) : false;
if ($focus_index !== false) {
    $datatable_start = intdiv((int) $focus_index, $page_length) * $page_length;
    // After domainmodTable() has returned (it moves the table into its own box, which would drop focus set any
    // earlier), keyboard focus moves to that row's Decision cell. The Domain cell stays in view at the box's start edge as
    // the box scrolls (see css/base.css), and the browser's own scroll to the focused Decision cell can leave part of the
    // Decision cell behind the Domain cell (on a phone, the Decision cell is wider than the room left beside the Domain
    // cell). The box then scrolls back towards its start edge (the right in a right-to-left language) by the part of the
    // Decision cell that the Domain cell covers.
    $datatable_options = 'var rod_table = ' . $datatable_options_for($datatable_start) . ';
        var rod_cell = document.getElementById(\'domainmod-decision-' . $focus . '\');
        if (rod_cell) {
            rod_cell.focus();
            var rod_box = rod_cell.closest(\'.domainmod-list-scroll\');
            if (rod_box) {
                var rod_rtl = getComputedStyle(rod_box).direction === \'rtl\';
                var rod_pinned = rod_cell.parentNode.cells[0].getBoundingClientRect();
                var rod_place = rod_cell.getBoundingClientRect();
                var rod_hidden = rod_rtl ? rod_place.right - rod_pinned.left : rod_pinned.right - rod_place.left;
                if (rod_hidden > 0) rod_box.scrollLeft += rod_rtl ? Math.ceil(rod_hidden) : -Math.ceil(rod_hidden);
            }
        }';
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
if (!$available) {

    echo $layout->emptyState('bi-arrow-repeat', _('Renew or Drop'), htmlspecialchars(DomainMOD\DomainInvesting::unavailableMessage(), ENT_QUOTES, 'UTF-8'));

} else { ?>

<?php echo $layout->calloutTop(); ?>
<?php echo htmlspecialchars(_("Decide which domains to renew and which to let go, before each renewal. A decision belongs to one renewal: once a domain's expiry date moves, it's Undecided again, ready for its next review. If you chose Drop and the date moved later, it shows Date Moved Since Drop instead, since it may have renewed. Domains you choose to drop are never closed on their own: once one is past its expiry date, mark it Expired here."), ENT_QUOTES, 'UTF-8'); ?><?php
if ($parts['ledger']) { ?>

<?php
// TRANSLATORS: The two %s wrap the link to the Profit and Loss report and must stay.
echo sprintf(htmlspecialchars(_("The recorded figures count only what's recorded in %sProfit and Loss%s, so renewals that weren't recorded aren't counted."), ENT_QUOTES, 'UTF-8'), '<a href="' . WEB_ROOT . '/reporting/domains/profit-loss.php">', '</a>'); ?><?php
} ?>
<?php echo $layout->calloutBottom(); ?>

<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
if ($rows) $layout->addPageAction(_('Export Report'), DomainMOD\RenewOrDropReport::url($days, $decision, array('export_data' => 1)), 'bi-download'); ?>

<div class="row gy-4"><?php
    $tile_url = function ($state) use ($days) {
        return '/domains/' . DomainMOD\RenewOrDropReport::url($days, $state) . '#domain-list';
    };
    // A tile's line: its cost, then what it leaves out or needs, in one bracket, as Domain Renewals' tiles say it
    $tile_detail = function ($tile, $first, array $notes = array()) {
        if ($tile['missing'] > 0) array_unshift($notes, sprintf(_('%s without a fee or rate'), number_format($tile['missing'])));
        return $notes ? $first . ' (' . implode(', ', $notes) . ')' : $first;
    };
    $tile = $tiles[DomainMOD\RenewalDecision::STATE_UNDECIDED];
    echo $dashboard->displayPanel(_('Undecided'), $tile['count'], 'secondary', 'bi-question-circle', $tile_url(DomainMOD\RenewalDecision::STATE_UNDECIDED), $page_title, $tile_detail($tile, $money_text($tile['cost'])));
    $tile = $tiles[DomainMOD\RenewalDecision::STATE_RENEW];
    echo $dashboard->displayPanel(_('Renew'), $tile['count'], 'success', 'bi-arrow-repeat', $tile_url(DomainMOD\RenewalDecision::STATE_RENEW), $page_title, $tile_detail($tile, $money_text($tile['cost'])));
    $tile = $tiles[DomainMOD\RenewalDecision::STATE_DROP];
    /* TRANSLATORS: %s is the renewal cost not spent on the domains marked Drop, such as $120.00. */
    $drop_detail = $tile_detail($tile, sprintf(_('Saves %s'), $money_text($tile['cost'])), $tile['past'] > 0
        ? array(sprintf(ngettext('%s past its expiry date', '%s past their expiry date', $tile['past']), number_format($tile['past']))) : array());
    echo $dashboard->displayPanel(_('Drop'), $tile['count'], 'danger', 'bi-x-circle', $tile_url(DomainMOD\RenewalDecision::STATE_DROP), $page_title, $drop_detail);
    $tile = $tiles[DomainMOD\RenewalDecision::STATE_MOVED];
    if ($tile['count'] > 0) {
        echo $dashboard->displayPanel(_('Date Moved Since Drop'), $tile['count'], 'warning', 'bi-exclamation-triangle', $tile_url(DomainMOD\RenewalDecision::STATE_MOVED), $page_title, $tile_detail($tile, $money_text($tile['cost'])));
    } ?>
</div>

<h2 class="h4 mt-5" id="domain-list"><?php echo $window_title; ?></h2>

<form method="get" action="<?php echo DomainMOD\RenewOrDropReport::PAGE; ?>#domain-list" class="d-flex flex-wrap align-items-end gap-3 mb-3">
<div>
<div class="small text-body-secondary mb-1" id="rod-window-label"><?php echo _('Window'); ?></div>
<div class="btn-group" role="group" aria-labelledby="rod-window-label"><?php
    foreach (DomainMOD\RenewOrDropReport::WINDOWS as $window_days) { ?>
        <a href="<?php echo htmlspecialchars(DomainMOD\RenewOrDropReport::url($window_days, $decision), ENT_QUOTES, 'UTF-8'); ?>#domain-list" class="btn btn-sm <?php echo $window_days === $days ? 'btn-danger' : 'btn-outline-secondary'; ?>"<?php echo $window_days === $days ? ' aria-current="true"' : ''; ?>><?php echo sprintf(_('%s Days'), $window_days); ?></a><?php
    } ?>
</div>
</div>
<input type="hidden" name="days" value="<?php echo (int) $days; ?>">
<div>
<label for="rod-decision" class="small text-body-secondary mb-1 d-block"><?php echo _('Decision'); ?></label>
<select name="decision" id="rod-decision" class="form-select form-select-sm"><?php
    foreach (DomainMOD\RenewOrDropReport::filterChoices() as $choice_value => $choice_label) { ?>
    <option value="<?php echo htmlspecialchars($choice_value, ENT_QUOTES, 'UTF-8'); ?>" dir="auto"<?php echo $choice_value === $decision ? ' selected' : ''; ?>><?php echo htmlspecialchars($choice_label, ENT_QUOTES, 'UTF-8'); ?></option><?php
    } ?>
</select>
</div>
<button type="submit" class="btn btn-sm btn-outline-secondary"><?php echo _('Show'); ?></button>
</form>

<?php
if ($rows) {

    $currency_code = htmlspecialchars($viewer_currency['s_default_currency'], ENT_QUOTES, 'UTF-8');
    /*
     * The choices post through one form, which carries the security token and the restore generation once, to the page's
     * own window and filter. js/renew-or-drop.js draws each row's buttons only when DataTables shows the row, from its
     * Decision cell's data-domainmod-* attributes (the domain, the expiry date its row was drawn with, the pressed
     * choice, and whether it can be marked Expired), and a button puts its choice in the form's choice field and sends
     * it. A long list stays small this way, since thousands of forms and buttons made the page slow to open. The buttons
     * take the place of the decision's bold label (data-domainmod-state), which stays for read-only users and without
     * JavaScript, apart from Date Moved Since Drop, which is a small note on any row that could have buttons. Without
     * JavaScript, each row that would have buttons links to its Edit Domain page, which has the Renewal Decision field.
     */
    if (!$read_only) {
        $choices = DomainMOD\RenewalDecision::choices();
        $decide_labels = array('renew' => $choices[DomainMOD\RenewalDecision::RENEW], 'drop' => $choices[DomainMOD\RenewalDecision::DROP],
            /* TRANSLATORS: %s is a domain. */
            'group' => _('Renewal decision for %s'),
            'expire' => _('Mark as Expired')); ?>
    <form method="post" action="<?php echo htmlspecialchars($back, ENT_QUOTES, 'UTF-8'); ?>" id="rod-decide" hidden data-domainmod-labels="<?php echo htmlspecialchars(json_encode($decide_labels), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $form->showCsrfField() . $form->showInputHidden('generation', (string) DomainMOD\RestoreGeneration::current()) . $form->showInputHidden('choice', ''); ?></form><?php
    } ?>

    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('Domain'); ?></th>
            <th><?php echo _('Decision'); ?></th>
            <th><?php echo _('Expiry Date'); ?></th>
            <th class="domainmod-col-amount"><?php echo _('Renewal Cost'); ?> (<?php echo $currency_code; ?>)</th><?php
            if ($parts['ledger']) { ?>
            <th class="domainmod-col-amount"><?php echo _('Recorded Profit or Loss'); ?> (<?php echo $currency_code; ?>)</th><?php
            }
            if ($parts['for_sale']) { ?>
            <th class="domainmod-col-amount"><?php echo _('Asking Price'); ?> (<?php echo $currency_code; ?>)</th><?php
            }
            if ($parts['offers']) { ?>
            <th class="domainmod-col-amount"><?php echo _('Highest Offer'); ?> (<?php echo $currency_code; ?>)</th><?php
            } ?>
        </tr>
        </thead>
        <tbody><?php

        foreach ($rows as $row) {
            $domain_name = html_entity_decode((string) $row['domain'], ENT_QUOTES, 'UTF-8');
            $warnings = DomainMOD\RenewalDecision::warnings($row['state'], $row['autorenew'], $row['days_left'],
                $parts['for_sale'] && (int) ($row['for_sale'] ?? 0) === 1); ?>

            <tr>
                <td><a href="edit.php?did=<?php echo (int) $row['id']; ?>"><?php echo $layout->ltr($domain_name); ?></a><?php
                if ($parts['for_sale'] && (int) $row['for_sale'] === 1) { ?>
                    <span class="badge text-bg-info ms-1"><?php echo _('For Sale'); ?></span><?php
                } ?></td>
                <td id="domainmod-decision-<?php echo (int) $row['id']; ?>" tabindex="-1"<?php
                    // The row's choice data for js/renew-or-drop.js, which draws its buttons (Undecided and Date Moved Since Drop
                    // press neither)
                    if (!$read_only && !$row['unset']) {
                        $pressed_choice = array(DomainMOD\RenewalDecision::STATE_RENEW => DomainMOD\RenewalDecision::RENEW,
                            DomainMOD\RenewalDecision::STATE_DROP => DomainMOD\RenewalDecision::DROP)[$row['state']] ?? '';
                        echo ' data-domainmod-decide="' . (int) $row['id'] . ':' . htmlspecialchars((string) $row['expiry_date'], ENT_QUOTES, 'UTF-8')
                            . '" data-domainmod-pressed="' . $pressed_choice . '"' . ($row['past_drop'] ? ' data-domainmod-expire' : '');
                    } ?>><?php
                    if ($row['unset']) {
                        echo '<strong>' . _('Not set') . '</strong><div class="small text-body-secondary">' . htmlspecialchars(DomainMOD\RenewalDecision::expiryUnsetMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
                    } else {
                        // The decision's label, in bold. Where there are buttons, they replace it when they're drawn, apart from
                        // Date Moved Since Drop, which the buttons can't show, so it stays as a small note.
                        $state_label = htmlspecialchars(DomainMOD\RenewalDecision::label($row['state']), ENT_QUOTES, 'UTF-8');
                        if (!$read_only && $row['state'] === DomainMOD\RenewalDecision::STATE_MOVED) {
                            echo '<div class="small">' . $state_label . '</div>';
                        } else {
                            echo '<strong' . (!$read_only ? ' data-domainmod-state' : '') . '>' . $state_label . '</strong>';
                        }
                        if ($row['last_time'] !== '') echo '<div class="small text-body-secondary">' . htmlspecialchars($row['last_time'], ENT_QUOTES, 'UTF-8') . '</div>';
                        echo DomainMOD\RenewalDecision::warningsHtml($warnings);
                        // Without JavaScript, the row links to its Edit Domain page, where the renewal decision can be changed
                        if (!$read_only) { ?>
                    <noscript><div class="mt-1"><a href="edit.php?did=<?php echo (int) $row['id']; ?>#new_renewal_decision"><?php echo _('Edit Domain'); ?><span class="visually-hidden"> (<?php echo htmlspecialchars($domain_name, ENT_QUOTES, 'UTF-8'); ?>)</span></a></div></noscript><?php
                        }
                    } ?></td>
                <td data-order="<?php echo htmlspecialchars((string) $row['expiry_date'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo $row['unset'] ? _('Not set') : htmlspecialchars((string) $row['expiry_date'], ENT_QUOTES, 'UTF-8');
                    // How far off the date is, and whether the domain auto-renews (the export keeps them as their own columns)
                    if (!$row['unset']) echo '<div class="small text-body-secondary">' . htmlspecialchars($days_away_text((int) $row['days_left']), ENT_QUOTES, 'UTF-8') . '</div>';
                    if ((string) $row['autorenew'] === '1') echo '<div class="small text-body-secondary">' . _('Auto-renews') . '</div>'; ?></td>
                <td data-order="<?php echo DomainMOD\RenewOrDropReport::moneyOrder($row['cost'], (int) $row['has_fee'] !== 1); ?>"><?php echo $cost_text($row); ?></td><?php
                if ($parts['ledger']) {
                    $figures = $row['figures'] ?? null;
                    $reasons = 0;
                    foreach ($figures['reasons'] ?? array() as $reason) $reasons |= DomainMOD\ProfitLossReport::REASON_BITS[$reason] ?? 0; ?>
                <td data-order="<?php echo DomainMOD\RenewOrDropReport::moneyOrder($figures === null ? null : $figures['profit'], $figures === null || $figures['rows'] === 0); ?>"><?php
                    if ($figures !== null && $figures['rows'] > 0) {
                        // A loss keeps its minus sign (never colour alone), placed as Profit and Loss places it
                        echo $money($figures['profit']);
                        $badge = DomainMOD\ProfitLossReport::incompleteBadge($reasons);
                        if ($badge !== '') echo ' ' . $badge;
                    } ?></td><?php
                }
                if ($parts['for_sale']) {
                    $asking_none = DomainMOD\DomainInvesting::isZero((string) $row['asking_price']); ?>
                <td data-order="<?php echo DomainMOD\RenewOrDropReport::moneyOrder(DomainMOD\RenewOrDropReport::askingValue($row), $asking_none); ?>"><?php echo $asking_text($row); ?></td><?php
                }
                if ($parts['offers']) {
                    $summary = $row['offers'] ?? null;
                    $highest = $summary === null ? '' : DomainMOD\DomainOffers::highestText($summary['offer_rows'], $summary['highest'], $viewer_currency, $currency); ?>
                <td data-order="<?php echo DomainMOD\DomainOffers::highestOrder($summary); ?>"><?php echo htmlspecialchars($highest, ENT_QUOTES, 'UTF-8');
                    // How many offers and inquiries it has, linked to its Edit Domain page's Offers section (the export keeps the
                    // count as its own column)
                    if ($summary !== null) {
                        /* TRANSLATORS: %s is the date of a domain's latest offer or inquiry, such as 2026-11-30. */
                        $latest = sprintf(_('Latest offer: %s'), (string) $summary['latest']);
                        /* TRANSLATORS: %s is how many offers and inquiries a domain has, such as 3. */
                        $offer_count = sprintf(ngettext('%s offer or inquiry', '%s offers or inquiries', (int) $summary['count']), number_format((int) $summary['count'])); ?>
                    <div class="small"><a href="edit.php?did=<?php echo (int) $row['id']; ?>#domainmod-section-offers" data-bs-toggle="tooltip" data-bs-title="<?php echo htmlspecialchars($latest, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($offer_count, ENT_QUOTES, 'UTF-8'); ?><span class="visually-hidden">, <?php echo htmlspecialchars($latest, ENT_QUOTES, 'UTF-8'); ?></span></a></div><?php
                    } ?></td><?php
                } ?>
            </tr><?php

        } ?>

        </tbody>
    </table>
    </div><?php

} elseif (!$all_rows) {

    // Nothing in the chosen window, with a link to the 90-day window when it has domains
    $longer_url = '';
    if ($days < 90) {
        $longer_count = count((new DomainMOD\RenewOrDropReport($pdo, $_SESSION['s_user_id'] ?? 0, $today, $parts))->rows($time->userTodayPlusDays(90, $today)));
        if ($longer_count > 0) $longer_url = '/domains/' . DomainMOD\RenewOrDropReport::url(90, $decision) . '#domain-list';
    }
    // TRANSLATORS: Shown on Renew or Drop when nothing is due. %s is the number of days (30, 60, or 90).
    $empty_text = sprintf(_('No live domains are overdue or expire in the next %s days.'), $days);
    // TRANSLATORS: A link under an empty Renew or Drop list. %s is 90, the longest window.
    $longer_label = sprintf(_('Show the next %s days'), 90);
    echo $layout->emptyState('bi-calendar-check', _('No domains to renew'), $empty_text, '', '', $longer_url, $longer_label, 3);

} else {

    // Nothing for the chosen decision, with a link back to every decision
    /* TRANSLATORS: Shown on Renew or Drop when no domain in the window has the chosen decision. %s is the decision, such as Drop. */
    $empty_text = sprintf(_('No domains in this window match the %s filter.'), htmlspecialchars(DomainMOD\RenewOrDropReport::filterChoices()[$decision], ENT_QUOTES, 'UTF-8'));
    echo $layout->emptyState('bi-funnel', _('Nothing to Show'), $empty_text, '', '', '/domains/' . DomainMOD\RenewOrDropReport::url($days, DomainMOD\RenewOrDropReport::ALL) . '#domain-list', _('Show All'), 3);

}

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
<script src="<?php echo $layout->assetUrl('js/renew-or-drop.js'); ?>"></script>
</body>
</html>
