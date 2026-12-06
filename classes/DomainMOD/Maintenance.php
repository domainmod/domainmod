<?php
/**
 * /classes/DomainMOD/Maintenance.php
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

class Maintenance
{
    public $deeb;
    public $log;
    public $time;
    protected $hosting_fee_warning = '';

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->log = new Log('class.maintenance');
        $this->time = new Time();
    }

    /*
     * The Sign-in Log's entries past its retention setting, and the sign-in limits' expired rows, each in its own try,
     * so a failure is logged and the rest of the clean-up still runs
     */
    protected function pruneSignIns($pdo)
    {
        try {
            SignInLog::prune($pdo);
        } catch (\Throwable $e) {
            $this->log->error('Unable to prune the Sign-in Log', array('Error' => $e->getMessage()));
        }
        try {
            SignInLimit::prune($pdo);
        } catch (\Throwable $e) {
            $this->log->error('Unable to prune the sign-in limits', array('Error' => $e->getMessage()));
        }
    }

    // $user_id is who started it (Run Now on the Task Scheduler page), or 0 for DomainMOD itself (cron)
    public function performCleanup($user_id = 0)
    {
        /*
         * The steps that change items run in one transaction, recorded in the Change History as one maintenance action:
         * the domain names the clean-up lowercases (captured first, only the ones it changes), and every cost the fee
         * recalculation really moves (captured into temporary tables, see ChangeHistoryOperation::captureCosts()), so an
         * ordinary day records nothing
         */
        $pdo = $this->deeb->cnxx;
        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
        $pdo->beginTransaction();

        try {

            $history_op = (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_MAINTENANCE, (int) $user_id, 'cleanup');
            // One fee change at a time (the fee pages take the same lock first), so they never deadlock
            $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));
            $stmt = $pdo->query("
                SELECT id
                FROM domains
                WHERE BINARY domain <> BINARY LOWER(domain)
                ORDER BY id
                FOR UPDATE");
            $history_names = $history_op->capture('domain', array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)),
                array('domain'), false);
            $stmt->closeCursor();
            $history_domain_costs = $history_op->captureCosts('domain');
            $history_ssl_costs = $history_op->captureCosts('ssl');

            // A fee_id whose fee no longer exists is cleared before anything else is done with fees, and recorded, so a
            // fee added later with the same id can't price the item (see FeeAssign::clearDangling()). Hosting's is done
            // in updateHostingFees(), under the hosting lock.
            FeeAssign::recordCleared($history_op, 'domain', FeeAssign::clearDangling($pdo, 'domain'));
            FeeAssign::recordCleared($history_op, 'ssl', FeeAssign::clearDangling($pdo, 'ssl'));

            $this->lowercaseDomains();
            $this->lowercaseTlds($history_op);
            $this->updateTlds();
            $this->updateSegments();
            $this->updateAllFees();

            $history_op->compare($history_names);
            $history_op->compareCosts($history_domain_costs);
            $history_op->compareCosts($history_ssl_costs);
            $history_op->finish();

            $pdo->commit();

        } catch (\Throwable $e) {

            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;

        }

        $this->deleteUnusedFees('fees', 'domains', (int) $user_id);
        $this->deleteUnusedFees('ssl_fees', 'ssl_certs', (int) $user_id);
        // The fee work is done, so the action (and its fee-change lock) goes before the steps that don't touch fees
        $history_op = null;

        /*
         * The hosting fees, as their own step once the domain and SSL fee steps have committed (it holds the hosting lock
         * and owns its transaction, so it never runs inside another one, and it starts after the fee-change lock has gone,
         * so the two locks are never held together). If the hosting data stays busy, or the step fails, only it is
         * skipped: the rest of the clean-up still runs, and the result says so (see hostingFeeWarning()). Unused hosting
         * fees are never deleted, since a fee is often added before its first service.
         */
        $this->hosting_fee_warning = '';
        if (Hosting::isAvailable($pdo)) {

            try {
                // A cron run (no user) waits only as long as its time limit allows (see Hosting::taskWait())
                $hosting_ran = $this->updateHostingFees(Hosting::taskWait('cleanup', (int) $user_id === 0), (int) $user_id);
            } catch (\Throwable $e) {
                $this->log->error('Unable to update the hosting fees', array('Error' => $e->getMessage()));
                $hosting_ran = false;
            }

            if (!$hosting_ran) $this->hosting_fee_warning = self::hostingSkippedMessage();

        }
        $this->zeroInvalidIpIds((int) $user_id);

        /*
         * The saved credentials and MFA secrets stored without encryption, or with the previous key, sealed with the key
         * recorded as current (see CredentialCleanup::encrypt()), in a transaction of its own. Anything it can't do (no
         * key, encryption stopped, or a process still running with an older key) is left for a later run, and a failure
         * is logged, so the rest of the clean-up still runs.
         */
        try {
            KeyState::settle($pdo);
            $encrypted = CredentialCleanup::encrypt($pdo);
            if ($encrypted['count'] > 0) $this->log->info('Saved credentials encrypted', array('Count' => $encrypted['count']));
        } catch (\Throwable $e) {
            $this->log->error('Unable to encrypt the saved credentials', array('Error' => $e->getMessage()));
        }

        // The Change History's pruning, and any custom field columns a delete or add left part-way
        (new ChangeHistory($pdo))->prune();
        $this->pruneSignIns($pdo);
        $this->dropOrphanCustomFieldColumns();
        // Refresh Domains schedules whose domain is gone (a failure is logged, so the rest of the run goes on)
        try {
            DomainRefresh::deleteOrphanStatus($pdo);
        } catch (\Throwable $e) {
            try {
                $this->log->warning('Unable to delete orphaned Refresh Domains schedules', array('Error' => $e->getMessage()));
            } catch (\Throwable $log_error) {
            }
        }
        // Refresh SSL Certificates schedules whose certificate is gone, and Find Missing SSL Certificates rows whose
        // domain is gone (a failure is logged, so the rest of the run goes on)
        try {
            SslRefresh::deleteOrphanStatus($pdo);
            SslFind::deleteOrphanStatus($pdo);
        } catch (\Throwable $e) {
            try {
                $this->log->warning('Unable to delete orphaned SSL certificate schedules', array('Error' => $e->getMessage()));
            } catch (\Throwable $log_error) {
            }
        }
        // Orphaned subdomain rows (see sweepSubdomains())
        $this->sweepSubdomains($pdo, (int) $user_id);
        // Live DNS checks whose domain is gone or was renamed, then every check's states worked out again, so a recompare
        // that was skipped is repaired (a failure is logged, so the rest of the run goes on)
        try {
            LiveDns::cleanup($pdo);
        } catch (\Throwable $e) {
            try {
                $this->log->warning('Unable to clean up the Live DNS checks', array('Error' => $e->getMessage()));
            } catch (\Throwable $log_error) {
            }
        }
        // Redirect checks whose domain is gone (a failure is logged, so the rest of the run goes on)
        try {
            RedirectCheck::cleanup($pdo);
        } catch (\Throwable $e) {
            try {
                $this->log->warning('Unable to clean up the redirect checks', array('Error' => $e->getMessage()));
            } catch (\Throwable $log_error) {
            }
        }

        // The result: the completed message, and the hosting fee step's skipped line ('' when it ran, or when the
        // database doesn't have the hosting tables yet), which cron.php logs and Run Now shows as a warning
        return array('message' => _('Maintenance Completed') . '<BR>', 'hosting_warning' => $this->hosting_fee_warning);
    }

    // The line performCleanup() reports when it had to skip the hosting fee step
    public static function hostingSkippedMessage()
    {
        return _('Hosting fee updates were skipped. The task will try again on its next run.');
    }

    /*
     * The warning from the last performCleanup() on this object (also in its result's 'hosting_warning'):
     * hostingSkippedMessage() when its hosting fee step was skipped (the hosting data stayed busy, or the step failed),
     * otherwise ''. Plain text.
     */
    public function hostingFeeWarning()
    {
        return $this->hosting_fee_warning;
    }

    // Custom field columns with no definition row, left by a delete or add that stopped part-way (see CustomFieldSchema)
    public function dropOrphanCustomFieldColumns()
    {
        $pdo = $this->deeb->cnxx;
        CustomFieldSchema::dropOrphans($pdo, 'domain');
        CustomFieldSchema::dropOrphans($pdo, 'ssl');
        CustomFieldSchema::dropOrphans($pdo, 'hosting');
    }

    public function lowercaseDomains()
    {
        $this->deeb->cnxx->query("UPDATE domains SET domain = LOWER(domain)");
    }

    /*
     * Lowercases the domain fees' TLDs, inside the clean-up's transaction, recording each fee whose TLD changes in its
     * action ($history_op, from 5.0.0): only the fees it changes are captured, so a quiet day records nothing
     */
    public function lowercaseTlds(?ChangeHistoryOperation $history_op = null)
    {
        $pdo = $this->deeb->cnxx;
        $changing = array();
        if ($history_op !== null) {
            $stmt = $pdo->query("
                SELECT id
                FROM fees
                WHERE BINARY tld <> BINARY LOWER(tld)
                ORDER BY id
                FOR UPDATE");
            $changing = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            $stmt->closeCursor();
        }
        $history_before = $history_op !== null ? $history_op->capture('dom_fee', $changing, array('tld')) : null;
        $pdo->query("UPDATE fees SET tld = LOWER(tld)");
        if ($history_op !== null) $history_op->compare($history_before);
    }

    public function updateTlds()
    {
        $pdo = $this->deeb->cnxx;

        $result = $pdo->query("SELECT id, domain FROM domains")->fetchAll();

        if ($result) {

            $pdo = $this->deeb->cnxx;
            $stmt = $pdo->prepare("
                UPDATE domains
                SET tld = :tld
                WHERE id = :id");
            $stmt->bindParam('tld', $bind_tld, \PDO::PARAM_STR);
            $stmt->bindParam('id', $bind_id, \PDO::PARAM_INT);

            foreach ($result as $row) {

                $bind_tld = $this->getTld($row->domain);
                $bind_id = $row->id;
                $stmt->execute();

            }

        }
    }

    public function getTld($domain)
    {
        return Domain::tldOf($domain);
    }

    public function updateSegments()
    {
        $pdo = $this->deeb->cnxx;
        $pdo->query("
            UPDATE segment_data
            SET active = '0',
                inactive = '0',
                missing = '0',
                filtered = '0'");

        $pdo->query("
            UPDATE segment_data
            SET active = '1'
            WHERE domain IN (SELECT domain FROM domains WHERE active NOT IN ('0', '10'))");

        $pdo->query("
            UPDATE segment_data
            SET inactive = '1'
            WHERE domain IN (SELECT domain FROM domains WHERE active IN ('0', '10'))");

        $pdo->query("
            UPDATE segment_data
            SET missing = '1'
            WHERE domain NOT IN (SELECT domain FROM domains)");
    }

    public function updateAllFees()
    {
        $this->updateDomainFees();
        $this->updateSslFees();
    }

    /*
     * Every domain's fee and cost, by the shared rules (see FeeAssign): a domain keeps a fee that's valid for its
     * registrar and TLD, a domain without one gets its group's fee (or none), and every cost is worked out again from its
     * fee. Each fee is marked as worked through, as it always has been. The caller owns the transaction.
     */
    public function updateDomainFees()
    {
        $pdo = $this->deeb->cnxx;

        FeeAssign::resolve($pdo, 'domain');

        $stmt = $pdo->prepare("
            UPDATE fees
            SET fee_fixed = '1',
                update_time = :update_time");
        $stmt->bindValue('update_time', $this->time->stamp(), \PDO::PARAM_STR);
        $stmt->execute();
    }

    /*
     * For a write that ends with updateDomainFee() (adding a domain): locks the domains that share its registrar and TLD,
     * in id order, and captures their cost for the Change History, before the caller's own insert, so two adds at once
     * queue rather than deadlock. Returns what updateDomainFee() needs to record their cost changes.
     */
    public function captureFeePeers(ChangeHistoryOperation $op, $registrar_id, $tld)
    {
        // The TLD as its VARCHAR(50) column stores it, since updateDomainFee() goes by the stored value
        $tld = mb_substr((string) $tld, 0, 50, 'UTF-8');
        // The fee-change named lock first (an add recalculates fees, as the fee pages do), so two adds, or an add and a fee
        // change, queue here instead of each taking a gap or row lock and then deadlocking on the other's. It's held until
        // the action finishes, which is short.
        $op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));

        // The group's domains, locked and their costs captured into a temporary table (see
        // ChangeHistoryOperation::captureCosts()), so a large group never fills PHP's memory. They stay locked, so no
        // other domain joins the group before updateDomainFee() runs.
        return array('op' => $op, 'costs' => $op->captureCosts('domain', array(array(" AND i.registrar_id = :peer_registrar_id AND i.tld = :peer_tld",
            array('peer_registrar_id' => (int) $registrar_id, 'peer_tld' => (string) $tld)))));
    }

    /*
     * Gives a domain its fee and cost, and recalculates the cost of every domain with the same registrar and TLD, by the
     * shared rules (see FeeAssign): a domain with a valid fee keeps it, so adding a domain never moves another priced
     * domain onto a different fee in the same group. With $peers (from captureFeePeers()), the other domains' cost
     * changes are recorded in the same action, marked as a side effect (the group's domains were locked by the capture,
     * so the updates reach only those and this one).
     */
    public function updateDomainFee($domain_id, $peers = null)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT registrar_id, tld
            FROM domains
            WHERE id = :domain_id");
        $stmt->bindValue('domain_id', $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        // nothing to recalculate for a domain that no longer exists
        if (!$result) return;

        $group = array('registrar_id' => (int) $result->registrar_id, 'tld' => (string) $result->tld);
        FeeAssign::resolve($pdo, 'domain', " AND registrar_id = :scope_registrar_id AND tld = :scope_tld",
            array('scope_registrar_id' => $group['registrar_id'], 'scope_tld' => $group['tld']));

        $stmt = $pdo->prepare("
            UPDATE fees
            SET fee_fixed = '1',
                update_time = :update_time
            WHERE registrar_id = :registrar_id
              AND tld = :tld");
        $stmt->bindValue('update_time', $this->time->stamp(), \PDO::PARAM_STR);
        $stmt->bindValue('registrar_id', $group['registrar_id'], \PDO::PARAM_INT);
        $stmt->bindValue('tld', $group['tld'], \PDO::PARAM_STR);
        $stmt->execute();

        if ($peers !== null) $peers['op']->compareCosts($peers['costs'], 'side_effect');
    }

    /*
     * Every SSL certificate's fee and cost, by the shared rules (see FeeAssign and updateDomainFees()). The caller owns
     * the transaction.
     */
    public function updateSslFees()
    {
        $pdo = $this->deeb->cnxx;

        FeeAssign::resolve($pdo, 'ssl');

        $stmt = $pdo->prepare("
            UPDATE ssl_fees
            SET fee_fixed = '1',
                update_time = :update_time");
        $stmt->bindValue('update_time', $this->time->stamp(), \PDO::PARAM_STR);
        $stmt->execute();
    }

    /*
     * Recalculates every hosting service's fee and cost from the hosting fees, matching each service's provider, service
     * type, and billing term (as updateSslFees() does by provider and type), and records each cost it really changes in
     * the Change History as one maintenance action. Unlike the domain and SSL steps, it owns its whole step: it takes the
     * hosting lock (waiting up to $wait_seconds), runs in its own REPEATABLE READ transaction, commits, and lets go of the
     * lock, so it must never be called inside another transaction. Returns whether it ran: false when the hosting lock
     * couldn't be had in time (nothing changed), and true when there's nothing to do because the database doesn't have
     * the hosting tables yet. A failure rolls back and is thrown.
     */
    public function updateHostingFees($wait_seconds, $user_id = 0)
    {
        $pdo = $this->deeb->cnxx;

        if (!Hosting::isAvailable($pdo)) return true;
        if (!Hosting::lock($pdo, $wait_seconds)) return false;

        try {

            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
            $pdo->beginTransaction();

            try {

                $history_op = (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_MAINTENANCE, (int) $user_id, 'update_hosting_fees');
                $history_costs = $history_op->captureCosts('hosting');

                // A fee_id whose fee no longer exists is cleared first, and recorded, so a fee added later with the same
                // id can't price the service (see FeeAssign::clearDangling())
                FeeAssign::recordCleared($history_op, 'hosting', FeeAssign::clearDangling($pdo, 'hosting'));

                // The shared rules (see FeeAssign): a service keeps a valid fee, one without gets its group's fee, and
                // every cost (and the revision of a service whose fee or cost changes) is worked out again
                FeeAssign::resolve($pdo, 'hosting');

                $stmt = $pdo->prepare("
                    UPDATE hosting_fees
                    SET fee_fixed = '1',
                        update_time = :update_time");
                $stmt->bindValue('update_time', $this->time->stamp(), \PDO::PARAM_STR);
                $stmt->execute();

                $history_op->compareCosts($history_costs);
                $history_op->finish();

                $pdo->commit();

            } catch (\Throwable $e) {

                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;

            } finally {

                // The action goes (dropping anything it left) before the lock is let go of
                $history_op = null;

            }

        } finally {

            Hosting::unlock($pdo);

        }

        return true;
    }

    /*
     * Deletes the domain or SSL fees no item uses, recorded in a maintenance action (from 5.0.0), in its own transaction
     * under the fee-change lock the fee pages and the clean-up take, a chunk of MAX_CHUNK fees at a time: the unused fees
     * are locked (a locking read), the items still using any of them are read with a shared locking read (which holds
     * their fee_id index ranges, so no item can take one of these fees until the commit) and those fees are left out,
     * and each fee left gets its delete row with its snapshot before it's deleted. The delete removes only fees that are
     * still unused, and if it removes any other number than the rows recorded, the whole run rolls back, so the deleted
     * fees and the recorded delete rows always match. A fee that becomes used in between is neither deleted nor
     * recorded, and one that becomes unused waits for the next run. A quiet day records nothing.
     */
    public function deleteUnusedFees($fee_table, $compare_table, $user_id = 0)
    {
        $types = array('fees' => 'dom_fee', 'ssl_fees' => 'ssl_fee');
        $items = array('fees' => 'domains', 'ssl_fees' => 'ssl_certs');
        if (!isset($types[$fee_table]) || $items[$fee_table] !== $compare_table) {
            throw new \InvalidArgumentException('Only unused domain and SSL fees are deleted');
        }
        $pdo = $this->deeb->cnxx;

        $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
        $pdo->beginTransaction();

        try {

            $history_op = (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_MAINTENANCE, (int) $user_id, 'cleanup');
            $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));

            $last = 0;
            do {
                $stmt = $pdo->prepare("
                    SELECT f.id
                    FROM " . $fee_table . " AS f
                    WHERE f.id > :last
                      AND NOT EXISTS (SELECT 1 FROM " . $compare_table . " AS i WHERE i.fee_id = f.id)
                    ORDER BY f.id
                    LIMIT " . ChangeHistory::MAX_CHUNK . "
                    FOR UPDATE");
                $stmt->bindValue('last', $last, \PDO::PARAM_INT);
                $stmt->execute();
                $chunk = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
                $stmt->closeCursor();
                if (!$chunk) break;
                $last = end($chunk);

                // The items that use one of these fees now, read with a shared lock: those fees stay
                $stmt = $pdo->query("
                    SELECT DISTINCT fee_id
                    FROM " . $compare_table . "
                    WHERE fee_id IN (" . implode(',', $chunk) . ")
                    LOCK IN SHARE MODE");
                $used = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
                $stmt->closeCursor();
                $unused = array_values(array_diff($chunk, $used));
                if (!$unused) continue;

                $history_op->deleting($types[$fee_table], $unused, true);
                $stmt = $pdo->prepare("
                    DELETE FROM " . $fee_table . "
                    WHERE id IN (" . implode(',', $unused) . ")
                      AND NOT EXISTS (SELECT 1 FROM " . $compare_table . " AS i WHERE i.fee_id = " . $fee_table . ".id)");
                $stmt->execute();
                if ($stmt->rowCount() !== count($unused)) {
                    throw new \RuntimeException('A fee was given to an item while unused fees were being deleted');
                }
            } while (count($chunk) === ChangeHistory::MAX_CHUNK);

            $history_op->finish();
            $pdo->commit();

        } catch (\Throwable $e) {

            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;

        }
    }

    /*
     * IDN upgrade, step 1 of 3 (before the collation changes): puts every stored domain name and TLD into the form
     * Domain::normalize() gives (lowercase Unicode, münchen.de for xn--mnchen-3ya.de). Safe to run again: rows that are
     * already normalised aren't written, so a run that stops part-way (a PHP time limit) can simply be run again.
     * Returns a report (one line per notable change) for the upgrade message; the same lines are written to the log.
     */
    public function normalizeIdnData()
    {
        if (function_exists('set_time_limit')) @set_time_limit(0);
        $report = array();

        $this->normalizeIdnTable('domains', true, $report);
        $this->normalizeIdnTable('domain_queue', true, $report);
        $this->normalizeIdnTable('domain_queue_temp', false, $report);
        $this->normalizeIdnTable('segment_data', false, $report);
        $this->logIdnReport($report);

        // fee merges delete rows, so their report lines are logged in the same transaction as the merges (a rerun
        // couldn't rebuild them)
        $fee_report = array();
        $this->normalizeIdnFees($fee_report);
        $this->normalizeIdnSegments();

        return array_merge($report, $fee_report);
    }

    // IDN upgrade, step 2 of 3: exact (binary) matching on every stored domain name and TLD column. Altering a column
    // to the collation it already has does nothing, so this is safe to run again
    public function changeIdnCollations()
    {
        $pdo = $this->deeb->cnxx;
        $columns = array(
            array('domains', 'domain', 'VARCHAR(255)'), array('domains', 'tld', 'VARCHAR(50)'),
            array('domain_queue', 'domain', 'VARCHAR(255)'), array('domain_queue', 'tld', 'VARCHAR(50)'),
            array('domain_queue_history', 'domain', 'VARCHAR(255)'), array('domain_queue_history', 'tld', 'VARCHAR(50)'),
            array('domain_queue_temp', 'domain', 'VARCHAR(255)'),
            array('segment_data', 'domain', 'VARCHAR(255)'),
            array('fees', 'tld', 'VARCHAR(50)'));
        foreach ($columns as $column) {
            $pdo->query("ALTER TABLE `" . $column[0] . "` MODIFY `" . $column[1] . "` " . $column[2] . " CHARACTER SET utf8 COLLATE utf8_bin NOT NULL");
        }
    }

    // IDN upgrade, step 3 of 3 (after the collation changes): everything that matches by name. Returns a report like
    // normalizeIdnData()'s
    public function finishIdnUpgrade()
    {
        if (function_exists('set_time_limit')) @set_time_limit(0);
        $pdo = $this->deeb->cnxx;
        $report = array();

        // domains that became the same name (Example.com and example.com, or münchen.de and xn--mnchen-3ya.de) are
        // kept, not merged, so the user can decide which to keep
        $result = $pdo->query("
            SELECT domain, COUNT(*) AS total
            FROM domains
            GROUP BY domain
            HAVING COUNT(*) > 1
            ORDER BY domain")->fetchAll();
        foreach ($result as $row) {
            $report[] = sprintf('Domain %s is now listed %d times; check them and delete the extra ones', $row->domain, $row->total);
        }

        // every fee again, from exact TLD matches only: a domain whose old fee only matched through the old collation
        // (a strasse.de fee for a.straße.de) is left without one, and shows under missing fees
        $pdo->query("UPDATE domains SET fee_id = '0', total_cost = '0'");
        $this->updateAllFees();
        $this->updateSegments();

        $this->logIdnReport($report);
        return $report;
    }

    // Normalises one table's domain column (and its tld column, if it has one), a batch at a time
    protected function normalizeIdnTable($table, $has_tld, &$report)
    {
        $pdo = $this->deeb->cnxx;
        $columns = $has_tld ? 'id, domain, tld' : 'id, domain';
        $update = $has_tld
            ? "UPDATE `" . $table . "` SET domain = :domain, tld = :tld WHERE id = :id"
            : "UPDATE `" . $table . "` SET domain = :domain WHERE id = :id";
        $last_id = 0;

        do {

            $stmt = $pdo->prepare("SELECT " . $columns . " FROM `" . $table . "` WHERE id > :last_id ORDER BY id LIMIT 500");
            $stmt->bindValue('last_id', $last_id, \PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll();
            $stmt->closeCursor();
            if (!$rows) break;

            $pdo->beginTransaction();
            $write = $pdo->prepare($update);

            foreach ($rows as $row) {

                $last_id = (int) $row->id;
                $domain = Domain::normalize($row->domain);

                if ($domain === '') {

                    if ($table === 'domains') {
                        $report[] = sprintf('Domain %s isn\'t a valid domain name, so it was left as it is', $row->domain);
                    }
                    continue;

                }

                $tld = $has_tld ? Domain::tldOf($domain) : '';
                if ($domain === $row->domain && (!$has_tld || $tld === $row->tld)) continue;

                // IDNA mapping can make a name longer; one that wouldn't fit its column is left as it is
                if (mb_strlen($domain, 'UTF-8') > 255 || ($has_tld && mb_strlen($tld, 'UTF-8') > 50)) {
                    if ($table === 'domains') {
                        $report[] = sprintf('Domain %s would be too long once converted, so it was left as it is', $row->domain);
                    }
                    continue;
                }

                $write->bindValue('domain', $domain, \PDO::PARAM_STR);
                if ($has_tld) $write->bindValue('tld', $tld, \PDO::PARAM_STR);
                $write->bindValue('id', $row->id, \PDO::PARAM_INT);
                $write->execute();

            }

            $pdo->commit();

        } while (count($rows) === 500);
    }

    /*
     * Normalises fee TLDs. Two fees for one registrar that become the same TLD (xn--p1ai and рф, or DE and de) are
     * merged into one, since the fee screens and updateDomainFees() work by registrar and TLD and couldn't keep them
     * apart: the one already in its normalised form is kept (or else the oldest), its domains take it over, and the
     * other is deleted, reported with its old amounts when they differed
     */
    protected function normalizeIdnFees(&$report)
    {
        $pdo = $this->deeb->cnxx;
        $fees = $pdo->query("
            SELECT f.id, f.registrar_id, f.tld, f.initial_fee, f.renewal_fee, f.transfer_fee, f.privacy_fee,
                   f.misc_fee, f.currency_id, r.name AS registrar_name, c.currency
            FROM fees AS f
            LEFT JOIN registrars AS r ON f.registrar_id = r.id
            LEFT JOIN currencies AS c ON f.currency_id = c.id
            ORDER BY f.id")->fetchAll();

        $groups = array();
        foreach ($fees as $fee) {
            // the stored form (a TLD that doesn't normalise, or would be too long for its column, is left as it is)
            $fee->normalized = Domain::normalizeTld($fee->tld);
            $key = $fee->registrar_id . '|' . $fee->normalized;
            $groups[$key][] = $fee;
        }

        $pdo->beginTransaction();

        foreach ($groups as $group) {

            // the fee to keep: the one whose TLD was already in its normalised form, or else the oldest
            $keep = $group[0];
            foreach ($group as $fee) {
                if ($fee->tld === $fee->normalized) { $keep = $fee; break; }
            }

            foreach ($group as $fee) {

                if ($fee->id === $keep->id) continue;

                $same = $fee->currency_id == $keep->currency_id;
                foreach (array('initial_fee', 'renewal_fee', 'transfer_fee', 'privacy_fee', 'misc_fee') as $amount) {
                    if ((string) $fee->$amount !== (string) $keep->$amount) $same = false;
                }
                if (!$same) {
                    // the domains that move to the kept fee, named in the report while they can still be found
                    $stmt = $pdo->prepare("SELECT domain FROM domains WHERE fee_id = :fee_id ORDER BY domain");
                    $stmt->bindValue('fee_id', $fee->id, \PDO::PARAM_INT);
                    $stmt->execute();
                    $moved = $stmt->fetchAll(\PDO::FETCH_COLUMN);
                    $stmt->closeCursor();
                    $line = sprintf('The %s fee for %s (%s: initial %s, renewal %s, transfer %s, privacy %s, misc %s) was merged into its %s fee; check it',
                        $fee->registrar_name, $fee->tld, $fee->currency, $fee->initial_fee, $fee->renewal_fee,
                        $fee->transfer_fee, $fee->privacy_fee, $fee->misc_fee, $keep->normalized);
                    if ($moved) {
                        $line .= sprintf(' (domains moved to it: %s)', implode(', ', $moved));
                    }
                    $report[] = $line;
                    $this->logIdnReport(array($line));
                }

                $stmt = $pdo->prepare("UPDATE domains SET fee_id = :keep_id WHERE fee_id = :fee_id");
                $stmt->bindValue('keep_id', $keep->id, \PDO::PARAM_INT);
                $stmt->bindValue('fee_id', $fee->id, \PDO::PARAM_INT);
                $stmt->execute();

                $stmt = $pdo->prepare("DELETE FROM fees WHERE id = :fee_id");
                $stmt->bindValue('fee_id', $fee->id, \PDO::PARAM_INT);
                $stmt->execute();

            }

            if ($keep->tld !== $keep->normalized) {
                $stmt = $pdo->prepare("UPDATE fees SET tld = :tld WHERE id = :id");
                $stmt->bindValue('tld', $keep->normalized, \PDO::PARAM_STR);
                $stmt->bindValue('id', $keep->id, \PDO::PARAM_INT);
                $stmt->execute();
            }

        }

        $pdo->commit();
    }

    // Removes a segment's entries that became the same name, and rebuilds its saved list and count. Entries are read
    // a batch at a time, and the list is built as it goes, so only the names seen so far are held in memory
    protected function normalizeIdnSegments()
    {
        $pdo = $this->deeb->cnxx;
        $segments = $pdo->query("SELECT id FROM segments ORDER BY id")->fetchAll();

        foreach ($segments as $segment) {

            $pdo->beginTransaction();
            $seen = array();
            $list = '';
            $last_id = 0;
            $delete = $pdo->prepare("DELETE FROM segment_data WHERE id = :id");

            do {

                $stmt = $pdo->prepare("SELECT id, domain FROM segment_data WHERE segment_id = :segment_id AND id > :last_id ORDER BY id LIMIT 1000");
                $stmt->bindValue('segment_id', $segment->id, \PDO::PARAM_INT);
                $stmt->bindValue('last_id', $last_id, \PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll();
                $stmt->closeCursor();

                foreach ($rows as $row) {
                    $last_id = (int) $row->id;
                    if (isset($seen[$row->domain])) {
                        $delete->bindValue('id', $row->id, \PDO::PARAM_INT);
                        $delete->execute();
                        continue;
                    }
                    $seen[$row->domain] = true;
                    // the same format as Format::formatForMysql()
                    $list .= ($list === '' ? '' : ',') . "'" . str_replace(' ', '', $row->domain) . "'";
                }

            } while (count($rows) === 1000);

            $stmt = $pdo->prepare("UPDATE segments SET segment = :segment, number_of_domains = :total WHERE id = :id");
            $stmt->bindValue('segment', $list, \PDO::PARAM_LOB);
            $stmt->bindValue('total', count($seen), \PDO::PARAM_INT);
            $stmt->bindValue('id', $segment->id, \PDO::PARAM_INT);
            $stmt->execute();
            $pdo->commit();

        }
    }

    // The IDN upgrade's report lines, logged whether or not debugging is on
    protected function logIdnReport($report)
    {
        foreach ($report as $line) {
            $this->log->addEntry('notice', 'IDN upgrade: ' . $line, array());
        }
    }

    /*
     * Zeroes the registrar accounts' API IP address ids whose IP address no longer exists (such as one that's been
     * deleted), recorded in a maintenance action (from 5.0.0) in its own transaction: only the accounts it changes are
     * captured, so a quiet day records nothing. As before, nothing changes while there are no IP addresses at all.
     */
    public function zeroInvalidIpIds($user_id = 0)
    {
        $pdo = $this->deeb->cnxx;

        if ($pdo->query("SELECT id FROM ip_addresses LIMIT 1")->fetchColumn() === false) return;

        $pdo->beginTransaction();

        try {

            $history_op = (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_MAINTENANCE, (int) $user_id, 'cleanup');
            $stmt = $pdo->query("
                SELECT ra.id
                FROM registrar_accounts AS ra
                WHERE ra.api_ip_id <> 0
                  AND NOT EXISTS (SELECT 1 FROM ip_addresses AS ip WHERE ip.id = ra.api_ip_id)
                ORDER BY ra.id
                FOR UPDATE");
            $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            $stmt->closeCursor();

            foreach (array_chunk($ids, ChangeHistory::MAX_CHUNK) as $chunk) {
                $history_before = $history_op->capture('reg_acct', $chunk, array('api_ip_id'));
                $pdo->query("
                    UPDATE registrar_accounts
                    SET api_ip_id = '0'
                    WHERE id IN (" . implode(',', $chunk) . ")");
                $history_op->compare($history_before);
            }

            $history_op->finish();
            $pdo->commit();

        } catch (\Throwable $e) {

            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;

        }
    }

    /*
     * The daily cleanup's sweep of subdomains whose domain is gone, subdomain links whose subdomain or service is gone,
     * and certificates pointing at a subdomain that's gone (see Subdomains::sweepOrphans()). A failure is logged, so the
     * rest of the run goes on.
     */
    protected function sweepSubdomains(\PDO $pdo, $user_id = 0)
    {
        try {
            Subdomains::sweepOrphans($pdo, $user_id);
        } catch (\Throwable $e) {
            try {
                $this->log->warning('Unable to clean up orphaned subdomain rows', array('Error' => $e->getMessage()));
            } catch (\Throwable $log_error) {
            }
        }
    }

} //@formatter:on
