<?php
/**
 * /assets/zero-out-domain-fees.php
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
$log = new DomainMOD\Log('/assets/zero-out-domain-fees.php');
$time = new DomainMOD\Time();
$user = new DomainMOD\User();
$conversion = new DomainMOD\Conversion();
$currency = new DomainMOD\Currency();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/assets-zero-out-domain-fees.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

/*
 * The fees report's "Set All Missing Fees to 0" button posts here (Greg's choices, 2026-11-27). It changes everyone's
 * data, so it's for administrators who can change data, read from the database (System::authFlags()), never the
 * session's cached flags. Only a POST with the CSRF token in its body does anything, so an old banner link with the
 * token in its address, opened again, changes nothing.
 */
// Back to the report's view the form was posted from (In Use or All Fees)
$zero_out_report = WEB_ROOT . '/reporting/domains/registrar-fees.php?all=' . (($_POST['all'] ?? '') === '1' ? '1' : '0');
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

try {

    // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
    $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
    $pdo->beginTransaction();

    /*
     * The change is one Change History action: every item's cost and fee currency is captured first (into a temporary
     * table, see DomainMOD\ChangeHistoryOperation::captureCosts()), and each fee_id cleared because its fee no longer
     * exists is recorded on its own, as a change from the deleted fee to the fee the item ends up with (see
     * DomainMOD\FeeAssign::recordCleared())
     */
    $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ASSET, $_SESSION['s_user_id'], 'zero_out_domain_fees');
    // One fee change at a time, so two fee pages never deadlock over items in each other's groups
    $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));
    // The user's settings row next, before any other row, so a default currency change waits for this save, and
    // the rates it saves are never in a currency the user has just left (see DomainMOD\Conversion::lockUserCurrency())
    $conversion->lockUserCurrency($_SESSION['s_user_id']);
    $history_costs = $history_op->captureCosts('domain');

    /*
     * Only the items with no fee change (see DomainMOD\FeeAssign::repairMissing()): each gets its group's existing fee
     * when there is one, and a fee of 0 is added only for a group that has none, so a priced item is never set to 0 and
     * no group gets a second fee
     */
    $default_currency = $currency->getCurrencyId($user->getDefaultCurrency($_SESSION['s_user_id']));
    $repair = DomainMOD\FeeAssign::repairMissing($pdo, 'domain', $default_currency, $time->stamp());
    DomainMOD\FeeAssign::recordCleared($history_op, 'domain', $repair['cleared'], $pdo);
    // Each fee of 0 it added gets its own create row, in the same action
    foreach ($repair['added_ids'] as $added_fee_id) $history_op->created('dom_fee', $added_fee_id);

    $queryB = new DomainMOD\QueryBuild();

    $sql = $queryB->missingFees('domains');
    $_SESSION['s_missing_domain_fees'] = $system->checkForRows($sql);

    $conversion->updateRates($_SESSION['s_default_currency'], $_SESSION['s_user_id']);


    $history_op->compareCosts($history_costs);
    $history_op->finish();

    if ($pdo->InTransaction()) $pdo->commit();

    $_SESSION['s_message_success'] .= DomainMOD\FeeNotes::repairMessage('domain', $repair) . '<BR>';
    header('Location: ' . $zero_out_report);
    exit;

} catch (Exception $e) {

    if ($pdo->InTransaction()) $pdo->rollback();

    $log_message = 'Unable to set missing fees to 0';
    $log_extra = array('Error' => $e);
    $log->critical($log_message, $log_extra);

    // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
    if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

    throw $e;

}
