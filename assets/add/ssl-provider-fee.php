<?php
/**
 * /assets/add/ssl-provider-fee.php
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
$log = new DomainMOD\Log('/assets/add/ssl-provider-fee.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$assets = new DomainMOD\Assets();
$conversion = new DomainMOD\Conversion();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();
$validate = new DomainMOD\Validate();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-add-ssl-provider-fee.inc.php';

$system->authCheck();
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');
$pdo = $deeb->cnxx;

// An ID sent as anything but digits (such as an array, which an (int) cast would turn into 1) counts as 0, which
// finds nothing
$sslpid = is_string($_REQUEST['sslpid'] ?? null) && ctype_digit($_REQUEST['sslpid']) ? (int) $_REQUEST['sslpid'] : 0;
// Opened from the SSL Fees report's Missing Fees, the page goes back there once the fee is added (the only return it
// accepts)
$return = ($_REQUEST['return'] ?? '') === 'missing' ? 'missing' : '';
// The link's SSL Type (from Missing Fees) is only chosen when the form first shows. Once it's posted, the type chosen
// in the form is the one saved, even though the form's address still carries the link's.
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $new_type_id = is_string($_POST['new_type_id'] ?? null) && ctype_digit($_POST['new_type_id'])
        ? (int) $_POST['new_type_id'] : 0;
} else {
    $new_type_id = is_string($_GET['type_id'] ?? null) && ctype_digit($_GET['type_id']) ? (int) $_GET['type_id'] : 0;
}
// The fees as typed, so a refused one shows again in its field (each is checked and turned into a number on submit)
// A fee posted as anything but text (such as an array) counts as empty, as the login form's fields do
$new_initial_fee = is_string($_POST['new_initial_fee'] ?? '0') ? trim($_POST['new_initial_fee'] ?? '0') : '';
$new_renewal_fee = is_string($_POST['new_renewal_fee'] ?? '0') ? trim($_POST['new_renewal_fee'] ?? '0') : '';
$new_misc_fee = is_string($_POST['new_misc_fee'] ?? '0') ? trim($_POST['new_misc_fee'] ?? '0') : '';
// A currency posted as anything but text (such as an array) counts as empty, like the fees above
$new_currency = is_string($_POST['new_currency'] ?? null) ? $sanitize->text($_POST['new_currency']) : '';

// The fee is added under this SSL provider, so it has to exist (a bad link, or a provider deleted since the form was
// opened, adds nothing)
$stmt = $pdo->prepare("
    SELECT id
    FROM ssl_providers
    WHERE id = :sslpid");
$stmt->bindValue('sslpid', $sslpid, PDO::PARAM_INT);
$stmt->execute();
$provider_found = $stmt->fetchColumn() !== false;
$stmt->closeCursor();

if (!$provider_found) {

    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('That SSL provider no longer exists.') . '<BR>';
    header("Location: ../ssl-providers.php");
    exit;

}

/*
 * When this provider already has a fee for the type and some of its certificates of that type have no fee (such as after
 * a restore that left them pointing at a deleted fee), the page offers to give them the existing fee instead of adding
 * a second one (Greg's choices, 2026-11-27). It's a POST form, so only a POST with the page's security token (checked for
 * every signed-in POST) does it, and the write permission is read from the database, not the session's cached flag.
 */
$attach_fee_id = 0;
$attach_missing = 0;
if ($new_type_id !== 0) {
    $attach_fee_id = DomainMOD\FeeAssign::pickId($pdo, 'ssl', array('ssl_provider_id' => $sslpid, 'type_id' => $new_type_id));
    if ($attach_fee_id !== 0) {
        $attach_missing = DomainMOD\FeeAssign::missingInGroup($pdo, 'ssl', array('ssl_provider_id' => $sslpid, 'type_id' => $new_type_id));
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && ($_POST['attach_fee'] ?? '') === '1') {

    if ((int) ($system->authFlags()['read_only'] ?? 1) !== 0) {

        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
        header("Location: ../ssl-provider-fees.php?sslpid=" . $sslpid);
        exit;

    }

    if ($attach_fee_id === 0) {

        $_SESSION['s_message_danger'] .= _('That fee no longer exists.') . '<BR>';

    } else {

        try {

            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
            $pdo->beginTransaction();

            // One Change History action, under the fee-change lock every fee writer takes first (see the add below)
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET,
                $_SESSION['s_user_id'], 'ssl_fee_attach', DomainMOD\ChangeHistory::feeNote($pdo, 'ssl', $sslpid, $new_type_id), 'fee');
            $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));
            // The group's certificates, and every certificate whose fee no longer exists, which attach() clears first
            $history_costs = $history_op->captureCosts('ssl', array(
                array(" AND i.ssl_provider_id = :history_sslpid AND i.type_id = :history_type_id", array('history_sslpid' => $sslpid, 'history_type_id' => $new_type_id)),
                DomainMOD\FeeAssign::danglingScope('ssl')));

            // Picked again under the lock, then given to the group's certificates with no fee (see DomainMOD\FeeAssign::attach())
            $attach_fee_id = DomainMOD\FeeAssign::pickId($pdo, 'ssl', array('ssl_provider_id' => $sslpid, 'type_id' => $new_type_id));
            $attached = $attach_fee_id !== 0 ? DomainMOD\FeeAssign::attach($pdo, 'ssl', $attach_fee_id, $time->stamp()) : false;
            if ($attached !== false) DomainMOD\FeeAssign::recordCleared($history_op, 'ssl', $attached['cleared'], $pdo);

            $_SESSION['s_missing_ssl_fees'] = $system->checkForRows((new DomainMOD\QueryBuild())->missingFees('ssl_certs'));

            $history_op->compareCosts($history_costs);
            $history_op->finish();

            if ($pdo->InTransaction()) $pdo->commit();

            // The fee can be deleted while the request waits for the lock
            if ($attached === false) {
                $_SESSION['s_message_danger'] .= _('That fee no longer exists.') . '<BR>';
            } else {
                $attached_count = (int) $attached['repaired'];
                $_SESSION['s_message_success'] .= sprintf(ngettext('The existing fee for %1$s was given to %2$s SSL certificate.',
                    'The existing fee for %1$s was given to %2$s SSL certificates.', $attached_count), $assets->getSslType($new_type_id),
                    number_format($attached_count)) . '<BR>';
            }

            if ($return === 'missing') {
                header("Location: ../../reporting/ssl/provider-fees.php?all=0" . ($_SESSION['s_missing_ssl_fees'] == 1 ? '#missing' : ''));
            } else {
                header("Location: ../ssl-provider-fees.php?sslpid=" . $sslpid);
            }
            exit;

        } catch (Exception $e) {

            if ($pdo->InTransaction()) $pdo->rollback();

            $log_message = 'Unable to give the existing SSL provider fee to certificates without one';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

    }

} elseif ($_SERVER['REQUEST_METHOD'] == 'POST') {

    // Initial and Renewal are required (marked with an asterisk), Misc is optional
    $fee_fields = array('new_initial_fee' => array($new_initial_fee, true), 'new_renewal_fee' => array($new_renewal_fee, true),
        'new_misc_fee' => array($new_misc_fee, false));
    $has_errors = false;

    // The SSL Type has to be one in the list, since the fee is saved with its ID (the empty choice, a type deleted
    // since the form was opened, and a hand-made request can each send one that isn't)
    $stmt = $pdo->prepare("
        SELECT id
        FROM ssl_cert_types
        WHERE id = :new_type_id");
    $stmt->bindValue('new_type_id', $new_type_id, PDO::PARAM_INT);
    $stmt->execute();
    $type_found = $stmt->fetchColumn() !== false;
    $stmt->closeCursor();

    if (!$type_found) {

        $form->addFieldError('new_type_id', _('Choose the SSL Type'));
        $has_errors = true;

    }

    // The currency has to be one in the list (only a hand-made request can send another), since the fee is saved
    // with its ID
    $stmt = $pdo->prepare("
        SELECT id
        FROM currencies
        WHERE currency = :new_currency");
    $stmt->bindValue('new_currency', $new_currency, PDO::PARAM_STR);
    $stmt->execute();
    $currency_found = $stmt->fetchColumn() !== false;
    $stmt->closeCursor();

    if (!$currency_found) {

        $form->addFieldError('new_currency', _('Choose the Currency'));
        $has_errors = true;

    }

    foreach ($fee_fields as $fee_field => $fee_check) {

        $fee_error = $validate->feeError($fee_check[0], $fee_check[1]);
        if ($fee_error !== '') {
            $form->addFieldError($fee_field, $fee_error);
            $has_errors = true;
        }

    }

    if (!$has_errors) {

        $new_initial_fee = (float) $new_initial_fee;
        $new_renewal_fee = (float) $new_renewal_fee;
        $new_misc_fee = (float) $new_misc_fee;

        $timestamp = $time->stamp();

        $stmt = $pdo->prepare("
            SELECT id
            FROM ssl_fees
            WHERE ssl_provider_id = :sslpid
              AND type_id = :new_type_id
            LIMIT 1");
        $stmt->bindValue('sslpid', $sslpid, PDO::PARAM_INT);
        $stmt->bindValue('new_type_id', $new_type_id, PDO::PARAM_INT);
        $stmt->execute();
        $fee_id = $stmt->fetchColumn();

        if ($fee_id) {

            $_SESSION['s_message_danger'] .= _('A fee for this SSL Type already exists.') . ' [<a href=\'' . WEB_ROOT .
                '/assets/edit/ssl-provider-fee.php?sslpid=' . $sslpid . '&fee_id=' . urlencode($fee_id) .
                '\'>' . DomainMOD\Format::toLower(_('Edit Fee')) . '</a>]<BR>';

        } else {

            try {

                // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
                $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
                $pdo->beginTransaction();

                // The fee add is one Change History action, started before the fee row is inserted, and one fee change at
                // a time (every writer of fees takes this lock before any item or fee lock), so fee writers never deadlock
                $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET,
                    $_SESSION['s_user_id'], 'ssl_fee_add', DomainMOD\ChangeHistory::feeNote($pdo, 'ssl', $sslpid, $new_type_id), 'fee');
                $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));
                // The user's settings row next, before any other row, so a default currency change waits for this save, and
                // the rates it saves are never in a currency the user has just left (see DomainMOD\Conversion::lockUserCurrency())
                $conversion->lockUserCurrency($_SESSION['s_user_id']);

                // Checked again under the lock (the check above is a plain read), so two adds of the same fee can't both
                // insert one. A shared lock is enough, since every fee writer holds the fee-change lock, and it waits for
                // another add's row that isn't committed yet without blocking the recorder's own shared reads of fees.
                $stmt = $pdo->prepare("
                    SELECT id
                    FROM ssl_fees
                    WHERE ssl_provider_id = :sslpid
                      AND type_id = :new_type_id
                    LIMIT 1
                    LOCK IN SHARE MODE");
                $stmt->bindValue('sslpid', $sslpid, PDO::PARAM_INT);
                $stmt->bindValue('new_type_id', $new_type_id, PDO::PARAM_INT);
                $stmt->execute();
                $existing_fee_id = $stmt->fetchColumn();
                $stmt->closeCursor();
                if ($existing_fee_id) throw new DomainException((string) $existing_fee_id);

                /*
                 * The costs are captured first, before the clear below sets any to 0: the certificates with this
                 * provider and type that have no fee, and every certificate whose fee no longer exists (see
                 * DomainMOD\FeeAssign::danglingScope()). Then a fee_id whose fee no longer exists is cleared (and
                 * recorded once the new fee is given out), so the new fee can't take its id and price an item it wasn't
                 * meant for (see DomainMOD\FeeAssign::clearDangling()). Then the certificates with this provider and
                 * type that have no fee are fixed before the insert: they're the only ones the new fee is given to.
                 */
                $fee_group = array('ssl_provider_id' => $sslpid, 'type_id' => $new_type_id);
                $history_costs = $history_op->captureCosts('ssl', array(
                    array(" AND i.ssl_provider_id = :history_sslpid AND i.type_id = :history_type_id AND i.fee_id = '0'", array('history_sslpid' => $sslpid, 'history_type_id' => $new_type_id)),
                    DomainMOD\FeeAssign::danglingScope('ssl')));
                $cleared_fees = DomainMOD\FeeAssign::clearDangling($pdo, 'ssl');
                DomainMOD\FeeAssign::captureMissing($pdo, 'ssl', $fee_group);

                $currency = new DomainMOD\Currency();
                $currency_id = $currency->getCurrencyId($new_currency);

                $stmt = $pdo->prepare("
                    INSERT INTO ssl_fees
                    (ssl_provider_id, type_id, initial_fee, renewal_fee, misc_fee, currency_id, insert_time)
                    VALUES
                    (:sslpid, :new_type_id, :new_initial_fee, :new_renewal_fee, :new_misc_fee, :currency_id, :timestamp)");
                $stmt->bindValue('sslpid', $sslpid, PDO::PARAM_INT);
                $stmt->bindValue('new_type_id', $new_type_id, PDO::PARAM_INT);
                $stmt->bindValue('new_initial_fee', strval($new_initial_fee), PDO::PARAM_STR);
                $stmt->bindValue('new_renewal_fee', strval($new_renewal_fee), PDO::PARAM_STR);
                $stmt->bindValue('new_misc_fee', strval($new_misc_fee), PDO::PARAM_STR);
                $stmt->bindValue('currency_id', $currency_id, PDO::PARAM_INT);
                $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
                $stmt->execute();

                $new_fee_id = $pdo->lastInsertId('id');
                // The fee's own create row, with its amounts and currency, in the same action as the costs it sets
                $history_op->created('ssl_fee', $new_fee_id);

                // The new fee goes to the certificates fixed above, with their cost worked out from it
                DomainMOD\FeeAssign::assignCaptured($pdo, 'ssl', $new_fee_id, $fee_group, $timestamp);
                DomainMOD\FeeAssign::releaseCaptured($pdo, 'ssl');
                // Each fee_id cleared above, as a change from the deleted fee to the fee the item ends up
                // with (the new fee, or none for an item outside this group)
                DomainMOD\FeeAssign::recordCleared($history_op, 'ssl', $cleared_fees, $pdo);

                $temp_type = $assets->getSslType($new_type_id);

                $queryB = new DomainMOD\QueryBuild();

                $sql = $queryB->missingFees('ssl_certs');
                $_SESSION['s_missing_ssl_fees'] = $system->checkForRows($sql);

                $conversion->updateRates($_SESSION['s_default_currency'], $_SESSION['s_user_id']);


                $history_op->compareCosts($history_costs);
                $history_op->finish();

                if ($pdo->InTransaction()) $pdo->commit();

                $_SESSION['s_message_success'] .= sprintf(_('The fee for %s has been added.'), $temp_type) . '<BR>';

                if ($return === 'missing') {
                    // Back to the missing fees while any are left, otherwise to the top of the report
                    header("Location: ../../reporting/ssl/provider-fees.php?all=0" . ($_SESSION['s_missing_ssl_fees'] == 1 ? '#missing' : ''));
                } else {
                    header("Location: ../ssl-provider-fees.php?sslpid=" . $sslpid);
                }
                exit;

            } catch (DomainException $e) {

                // Another administrator added the same fee meanwhile, so nothing is added and it's offered for editing
                if ($pdo->InTransaction()) $pdo->rollback();
                $_SESSION['s_message_danger'] .= _('A fee for this SSL Type already exists.') . ' [<a href=\'' . WEB_ROOT .
                    '/assets/edit/ssl-provider-fee.php?sslpid=' . $sslpid . '&fee_id=' . urlencode($e->getMessage()) .
                    '\'>' . DomainMOD\Format::toLower(_('Edit Fee')) . '</a>]<BR>';

            } catch (Exception $e) {

                if ($pdo->InTransaction()) $pdo->rollback();

                $log_message = 'Unable to add SSL provider fee';
                $log_extra = array('Error' => $e);
                $log->critical($log_message, $log_extra);

                // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
                if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

                throw $e;

            }

        }

    }

}
?>
<?php
// The SSL provider's name (stored HTML-escaped), for the breadcrumb and the summary below
$ssl_provider_name = $assets->getSslProvider($sslpid);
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
// The provider already has a fee for this type, and some of its certificates of the type have none: offer to give them
// the existing fee (see the attach request above)
if ($attach_fee_id !== 0 && $attach_missing > 0) { ?>

    <div class="alert alert-warning" role="status">
        <p><?php echo htmlspecialchars(sprintf(ngettext('This provider already has a fee for %1$s, but %2$s SSL certificate of this type has no fee.',
            'This provider already has a fee for %1$s, but %2$s SSL certificates of this type have no fee.', $attach_missing),
            html_entity_decode((string) $assets->getSslType($new_type_id), ENT_QUOTES, 'UTF-8'), number_format($attach_missing)), ENT_QUOTES, 'UTF-8'); ?></p>
        <form method="post" class="d-inline">
            <?php echo $form->showCsrfField();
            echo $form->showInputHidden('attach_fee', '1');
            echo $form->showInputHidden('sslpid', $sslpid);
            echo $form->showInputHidden('new_type_id', $new_type_id);
            if ($return !== '') echo $form->showInputHidden('return', $return); ?>
            <button type="submit" class="btn btn-outline-secondary"><?php echo _('Use the Existing Fee'); ?></button>
        </form>
        <a class="btn btn-outline-secondary" href="<?php echo htmlspecialchars('../edit/ssl-provider-fee.php?sslpid=' . $sslpid . '&fee_id=' . $attach_fee_id, ENT_QUOTES, 'UTF-8'); ?>"><?php echo _('Edit Fee'); ?></a>
    </div><?php

}

echo $form->showFormTop('');
echo $layout->factList(array(
    array('label' => _('SSL Provider'), 'value' => $unsanitize->text($ssl_provider_name))));

echo $form->showDropdownTop('new_type_id', _('SSL Type'), '', '1', '');
echo $form->showDropdownOption('', _('Choose an SSL Type'), '');
$result = $pdo->query("
    SELECT id, type
    FROM ssl_cert_types
    ORDER BY `type`")->fetchAll();

foreach ($result as $row) {

    echo $form->showDropdownOption($row->id, $row->type, $new_type_id ?? $_SESSION['s_default_ssl_type']);

}
echo $form->showDropdownBottom('', 'new_type_id');

// 11 characters fit the largest fee the fee columns hold (DECIMAL(10,2)), 99999999.99
echo $form->showInputText('new_initial_fee', _('Initial Fee'), '', $new_initial_fee, '11', '', '1', '', '');
echo $form->showInputText('new_renewal_fee', _('Renewal Fee'), '', $new_renewal_fee, '11', '', '1', '', '');
echo $form->showInputText('new_misc_fee', _('Misc Fee'), '', $new_misc_fee, '11', '', '', '', '');

echo $form->showDropdownTop('new_currency', _('Currency'), '', '', '');
$result = $pdo->query("
    SELECT id, currency, `name`, symbol
    FROM currencies
    ORDER BY `name`")->fetchAll();

foreach ($result as $row) {

    echo $form->showDropdownOption($row->currency, $row->name . ' (' . $row->currency . ')',
        $new_currency !== '' ? $new_currency : ($_SESSION['s_default_currency'] ?? '')); // '' until the form is posted

}
echo $form->showDropdownBottom('', 'new_currency');


echo $form->showSubmitButton(_('Add Fee'), '', '');
echo $form->showInputHidden('sslpid', $sslpid);
if ($return !== '') echo $form->showInputHidden('return', $return);
echo $form->showFormBottom('');
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
