<?php
/**
 * /assets/zero-out-hosting-fees.php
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
$log = new DomainMOD\Log('/assets/zero-out-hosting-fees.php');
$time = new DomainMOD\Time();
$user = new DomainMOD\User();
$conversion = new DomainMOD\Conversion();
$currency = new DomainMOD\Currency();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-zero-out-hosting-fees.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

/*
 * The Hosting Fees report's "Set All Missing Fees to 0" button posts here (Greg's choices, 2026-11-27). It changes
 * everyone's data, so it's for administrators who can change data, read from the database (System::authFlags()), never
 * the session's cached flags. Only a POST with the CSRF token in its body does anything, so an old banner link with the
 * token in its address, opened again, changes nothing.
 */
// Back to the report's view the form was posted from (In Use or All Fees)
$zero_out_report = WEB_ROOT . '/reporting/hosting/provider-fees.php?all=' . (($_POST['all'] ?? '') === '1' ? '1' : '0');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {

    header('Location: ' . $zero_out_report);
    exit;

}
$csrf = new DomainMOD\Csrf();
$csrf->check($zero_out_report);
if ($system->authFlags()['admin'] !== 1 || $system->authFlags()['read_only'] !== 0) {

    $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
    header('Location: ' . $zero_out_report);
    exit;

}

// Before the database update there are no hosting fees to set
if (!DomainMOD\Hosting::isAvailable($pdo)) {

    $_SESSION['s_message_danger'] .= DomainMOD\Hosting::unavailableMessage() . '<BR>';
    header('Location: ' . $zero_out_report);
    exit;

}

/*
 * The change holds the hosting lock (see DomainMOD\Hosting::lock()), taken before its transaction, so no fee or service
 * can change between finding the services without a fee and giving them one
 */
if (!DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {

    $_SESSION['s_message_danger'] .= DomainMOD\Hosting::busyMessage() . '<BR>';
    header('Location: ' . $zero_out_report);
    exit;

}

try {

    // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
    $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
    $pdo->beginTransaction();

    /*
     * The change is one Change History action: every service's cost and fee currency is captured first (into a
     * temporary table, see DomainMOD\ChangeHistoryOperation::captureCosts()), and each fee_id cleared because its fee no
     * longer exists is recorded on its own, as a change from the deleted fee to the fee the service ends up with (see
     * DomainMOD\FeeAssign::recordCleared())
     */
    $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id'], 'zero_out_hosting_fees');
    $history_costs = $history_op->captureCosts('hosting');

    /*
     * Only the services with no fee change (see DomainMOD\FeeAssign::repairMissing()): each gets the existing fee for
     * its provider, type, and billing term when there is one, and a fee of 0 is added only where there's none. A
     * service with a billing term no fee can use is left alone, since no fee can be added for it.
     */
    $default_currency = $currency->getCurrencyId($user->getDefaultCurrency($_SESSION['s_user_id']));
    $repair = DomainMOD\FeeAssign::repairMissing($pdo, 'hosting', $default_currency, $time->stamp());
    DomainMOD\FeeAssign::recordCleared($history_op, 'hosting', $repair['cleared'], $pdo);
    // Each fee of 0 it added gets its own create row, in the same action
    foreach ($repair['added_ids'] as $added_fee_id) $history_op->created('host_fee', $added_fee_id);

    $history_op->compareCosts($history_costs);
    $history_op->finish();

    if ($pdo->InTransaction()) $pdo->commit();

} catch (Exception $e) {

    if ($pdo->InTransaction()) $pdo->rollback();

    $log_message = 'Unable to set missing fees to 0';
    $log_extra = array('Error' => $e);
    $log->critical($log_message, $log_extra);

    // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
    if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

    throw $e;

} finally {

    // The action goes (and lets go of anything it holds) before the hosting lock does
    $history_op = null;
    DomainMOD\Hosting::unlock($pdo);

}

$queryB = new DomainMOD\QueryBuild();

$sql = $queryB->missingFees('hosting_services');
$_SESSION['s_missing_hosting_fees'] = $system->checkForRows($sql);

/*
 * A rate for the default currency if no fee used it before, added only now that the change is saved and the hosting
 * lock is let go of, since it can be a network lookup. A failure here leaves the fees saved, and the rate is added on a
 * later page load.
 */
try {
    $conversion->ensureRates($_SESSION['s_user_id'], $_SESSION['s_default_currency']);
} catch (Throwable $e) {
    $log->warning('Unable to add a conversion rate after setting missing hosting fees to 0', array('Error' => $e->getMessage()));
}

$_SESSION['s_message_success'] .= DomainMOD\FeeNotes::repairMessage('hosting', $repair) . '<BR>';
header('Location: ' . $zero_out_report);
exit;
