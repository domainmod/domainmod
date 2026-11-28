<?php
/**
 * /classes/DomainMOD/ChangeHistoryClear.php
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
//@formatter:off
namespace DomainMOD;

/*
 * Clear Change History (admin/maintenance/clear-history.php): an administrator removes the Change History by hand,
 * Everything or Everything before a date, through the same removal loop pruning uses (ChangeHistory::removePrefix()).
 * The clear is recorded first, in rows no later clear or pruning ever removes: a start record before any row goes, and
 * a completion record in the same transaction as the last deletion. The counts, the records, and the result message
 * each live here once, so 4.29.0's Acknowledge (ACKNOWLEDGE-CHANGES-PLAN.local.md) can extend them in one place.
 */
class ChangeHistoryClear
{
    const SCOPES = array('all', 'before');
    // The fewest seconds a run needs for its batches, or it doesn't start
    const CLEAR_MIN_TIME = 5;

    protected $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /*
     * The choices from a POST, checked before anything is written: the scope must be exactly 'all' or 'before', and for
     * 'before' the date a single valid Y-m-d date that isn't in the future (in the viewer's time zone, $zone). Returns
     * array('scope', 'date', 'cutoff' => the start of that day in UTC or null, 'errors' => field => message). Anything
     * else, a missing date included, is an error, and never falls back to Everything.
     */
    public static function checkChoices(array $post, $zone, $now = 'now')
    {
        $scope = is_string($post['scope'] ?? null) ? $post['scope'] : '';
        $date = is_string($post['date'] ?? null) ? trim($post['date']) : '';
        $errors = array();
        $cutoff = null;

        if (!in_array($scope, self::SCOPES, true)) {
            $errors['scope'] = _('Choose what to clear.');
        } elseif ($scope === 'before') {
            $today = (new \DateTime($now, Time::zone($zone)))->format('Y-m-d');
            // Checked as the history's custom range dates are (ChangeHistoryList::validDates()), as a range of one day
            if (!ChangeHistoryList::validDates($date . ' - ' . $date) || $date > $today) {
                $errors['date'] = _("Enter a valid date that isn't in the future.");
            } else {
                list($cutoff) = ChangeHistoryList::rangeTimes('custom', $zone, $date, $date);
            }
        }

        return array('scope' => $scope, 'date' => $date, 'cutoff' => $cutoff, 'errors' => $errors);
    }

    // Whether the typed confirmation word matches the one shown (translated), exactly, after trimming spaces
    public static function confirmed($typed)
    {
        return is_string($typed) && trim($typed) === self::word();
    }

    // The confirmation word, in the viewer's language, so it's one people can type
    public static function word()
    {
        // TRANSLATORS: the word an administrator types to confirm Clear Change History, shown in its label
        return _('CLEAR');
    }

    /*
     * How many changes a clear would remove, by the removal's own rule: the rows before the first one dated at or after
     * $cutoff (a UTC time, or null), or up to $bound (the highest id, or null), leaving out the permanent records. It's
     * the preview's estimate and the start record's count.
     */
    public function count($cutoff, $bound)
    {
        $limit = $bound;
        if ($cutoff !== null) {
            $stmt = $this->pdo->prepare("
                SELECT MIN(id)
                FROM change_history
                WHERE changed_time >= :cutoff");
            $stmt->bindValue('cutoff', $cutoff, \PDO::PARAM_STR);
            $stmt->execute();
            $first = $stmt->fetchColumn();
            $stmt->closeCursor();
            // No row dated at or after the cutoff: every row is before it
            if ($first !== false && $first !== null) $limit = (int) $first - 1;
        }
        $stmt = $this->pdo->prepare("
            SELECT count(*)
            FROM change_history AS ch
            WHERE " . ChangeHistory::notPermanentSql('ch') . ($limit !== null ? "
              AND ch.id <= :limit" : ''));
        if ($limit !== null) $stmt->bindValue('limit', (int) $limit, \PDO::PARAM_INT);
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $count;
    }

    // The highest change id now, Everything's bound (0 for none)
    public function highestId()
    {
        return (int) $this->pdo->query("SELECT COALESCE(MAX(id), 0) FROM change_history")->fetchColumn();
    }

    /*
     * Runs a clear for $scope ('all', or 'before' with its $cutoff), by $user_id, starting no batch after $budget
     * seconds. Returns array('result' => 'no_time' (PHP's time limit leaves less than CLEAR_MIN_TIME seconds for the
     * batches, so nothing is written), 'busy' (another clear or pruning holds the removal lock), 'nothing' (no change to
     * remove, and no record written), 'done', or 'partial' (it stopped part-way: the time ran out, a lock wait was given
     * up on, or a restore began), 'removed' => changes removed).
     */
    public function run($scope, $cutoff, $user_id, $budget)
    {
        // Clearing and pruning never remove rows at the same time: the page waits a few seconds for the lock
        if (!ChangeHistory::lockRemoval($this->pdo, 5)) return array('result' => 'busy', 'removed' => 0);

        $timeouts = $this->shortLockWaits();
        try {

            $bound = null;
            // The start record, before any row is removed, with the count the choice would remove, read in the same
            // transaction as Everything's bound (the highest id now), so nothing recorded after it is cleared
            $this->pdo->beginTransaction();
            try {
                if ($scope === 'all') $bound = $this->highestId();
                $count = $this->count($scope === 'all' ? null : $cutoff, $bound);
                if ($count === 0) {
                    $this->pdo->rollBack();
                    return array('result' => 'nothing', 'removed' => 0);
                }
                // With too little time left for a batch (after the lock wait and the count), no start record is written,
                // as pruning doesn't start with less than five seconds to spare
                if (ChangeHistory::budgetLeft($budget, ChangeHistory::CLEAR_BUDGET) < self::CLEAR_MIN_TIME) {
                    $this->pdo->rollBack();
                    return array('result' => 'no_time', 'removed' => 0);
                }
                $this->record('history_clear', $scope, $cutoff, $count, $user_id);
                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }

            // The completion record goes in with the last deletion, in the same transaction
            $run = (new ChangeHistory($this->pdo))->removePrefix($scope === 'all' ? null : $cutoff, $bound,
                ChangeHistory::budgetLeft($budget, ChangeHistory::CLEAR_BUDGET), null,
                function ($removed) use ($scope, $cutoff, $user_id) {
                    $this->record('history_clear_done', $scope, $cutoff, $removed, $user_id);
                });

            return array('result' => $run['finished'] ? 'done' : 'partial', 'removed' => $run['removed']);

        } finally {
            $this->restoreLockWaits($timeouts);
            ChangeHistory::unlockRemoval($this->pdo);
        }
    }

    /*
     * Writes one of the clear's records, inside the caller's transaction: an action (source maintenance) with one event
     * on the system item, holding the scope ('all', or the cutoff in UTC) beside the count. Its note code holds the scope
     * and the count, so lastClear() can pick the notice from the completion record alone.
     */
    protected function record($action, $scope, $cutoff, $count, $user_id)
    {
        $op = (new ChangeHistory($this->pdo))->start(ChangeHistory::SOURCE_MAINTENANCE, $user_id, $action, '',
            $scope . ':' . (int) $count);
        $op->event('system', 0, $action, (int) $count, '', $scope === 'all' ? 'all' : (string) $cutoff, '');
        $op->finish();
    }

    // A short lock wait for this connection's session, so a batch blocked by another action's lock gives up, rolls back,
    // and ends the run part-way. Returns the waits it replaced.
    protected function shortLockWaits()
    {
        $row = $this->pdo->query("SELECT @@SESSION.innodb_lock_wait_timeout AS innodb, @@SESSION.lock_wait_timeout AS meta")->fetch(\PDO::FETCH_ASSOC);
        $this->pdo->exec("SET SESSION innodb_lock_wait_timeout = " . (int) ChangeHistory::CLEAR_LOCK_WAIT
            . ", lock_wait_timeout = " . (int) ChangeHistory::CLEAR_LOCK_WAIT);
        return $row ?: null;
    }

    protected function restoreLockWaits($timeouts)
    {
        if (!$timeouts) return;
        try {
            $this->pdo->exec("SET SESSION innodb_lock_wait_timeout = " . (int) $timeouts['innodb']
                . ", lock_wait_timeout = " . (int) $timeouts['meta']);
        } catch (\Throwable $e) {
        }
    }

    // The page's message for a run's result (see run())
    public static function resultMessage(array $run)
    {
        $removed = (int) $run['removed'];
        switch ($run['result']) {
            case 'no_time':
                return _("PHP's time limit (max_execution_time) is too short to clear the Change History, so nothing was removed. Raise the limit, then try again.");
            case 'busy':
                return _('Another clean-up of the Change History is running. Try again in a few minutes.');
            case 'nothing':
                return _('There are no changes to clear.');
            case 'partial':
                return sprintf(ngettext('%s change was removed before the clear stopped, and some changes may remain. Running Clear Change History again starts a new clear with the choices you make then.',
                    '%s changes were removed before the clear stopped, and some changes may remain. Running Clear Change History again starts a new clear with the choices you make then.',
                    $removed), number_format($removed));
        }
        return sprintf(ngettext('%s change was removed from the Change History.', '%s changes were removed from the Change History.',
            $removed), number_format($removed));
    }

} //@formatter:on
