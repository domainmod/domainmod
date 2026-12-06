<?php
/**
 * /classes/DomainMOD/SslRefresh.php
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
 * Refreshes SSL certificates: one on request (the Refresh button on the SSL certificate edit page), and the due ones on
 * a schedule (the Refresh SSL Certificates task, see refreshDue()). Both read the certificate the site named by the
 * record serves now (SslLookup), and update the record's expiry date and status, with a dated note, and its lookup
 * status row (ssl_cert_status), through the same steps (refreshCertificate() and apply()). They never change the
 * provider, account, type, or fee. Its table comes with the 4.27.0 database update, so nothing here runs before then,
 * and the task's schedule (ssl_refresh_status, see SslRefreshSchedule) comes with the 5.0.0 update.
 */
class SslRefresh
{
    public $deeb;
    public $log;
    public $lookup;
    public $queue;
    public $sanitize;
    public $time;
    // The user refreshing, for the Change History (set by refresh(), and 0 for the task)
    protected $history_user_id = 0;
    // Whether a write in the task's run met another request's (see hadConflict())
    protected $had_conflict = false;

    const DEADLINE = 45;           // seconds for the lookup, as DomainRefresh allows
    const SAME_CERT_GAP = 30;      // seconds between refreshes of the same certificate, per session
    const ANY_CERT_GAP = 5;        // seconds between any two certificate refreshes, per session

    // The Refresh SSL Certificates task (see refreshDue()), whose table comes with this database version
    const AVAILABLE_FROM = '5.0.0';
    const REFRESH_BUDGET = 120;    // seconds a scheduled run may spend on lookups
    const RUN_NOW_BUDGET = 20;     // the same for Run Now
    const REFRESH_BATCH = 50;      // lookups a run makes at most
    const REFRESH_CANDIDATES = 500; // due certificates read at the start of a run
    const REFRESH_NEEDS = 20;      // seconds it needs left in the request on its turn (see Scheduler::turn())

    // The task's name and description as install/go.php and the database update store them (see Scheduler::taskText())
    const TASK_NAME = 'Refresh SSL Certificates';
    const TASK_DESCRIPTION = 'Refreshes the expiry date and status of each live or recently expired SSL certificate from the certificate its site serves now, a few certificates at a time.';

    // The columns of ssl_refresh_status (see SslRefreshSchedule::COLUMNS)
    const STATUS_COLUMNS = array('ssl_id', 'last_attempt', 'last_turn', 'last_success', 'next_due', 'hold_until',
        'failures', 'last_result', 'revision');

    // What scheduleAvailable() worked out, by connection, so it's checked once per request
    protected static $schedule_available = array();

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->log = new Log('class.sslrefresh');
        $this->lookup = new SslLookup();
        $this->queue = new SslQueue();
        $this->sanitize = new Sanitize();
        $this->time = new Time();
    }

    /*
     * Refreshes a certificate and returns array(success, lines, parts), as DomainRefresh::refresh() does: the lines make
     * up the message for the user, and the parts (a summary, reasons, changes, and notes) are the edit page's compact
     * result (System::showMessageResult()), all translated and escaped for HTML. $expected_name (plain text) and
     * $expected_domain_id are the name and domain the page was drawn with, so a change made in another window since
     * then stops the refresh. $before_lookup, if given, is called once the refresh is allowed and recorded and before the
     * lookup starts, such as to let go of the session's lock (see DomainMOD\SessionLock).
     */
    public function refresh($ssl_id, $user_id, $expected_name, $expected_domain_id, ?callable $before_lookup = null)
    {
        // Who the Change History says refreshed it (see apply())
        $this->history_user_id = (int) $user_id;

        // The demo makes no outside lookups, as cron.php and the Task Scheduler's Run Now make none there either
        if (defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true) {
            return $this->result(false, _("SSL certificates can't be refreshed on the demo."), array(), array(), array());
        }

        if (!$this->queue->isAvailable()) {
            $unavailable = _('Refresh becomes available after the next database update.');
            return $this->result(false, $unavailable, array(), array(), array());
        }

        $ssl_id = (int) $ssl_id;
        $missing = _('That SSL certificate no longer exists.');

        // Only one refresh of a certificate at a time, across every session
        if (!$this->getLock($ssl_id)) {

            $named = $this->getCertificateRow($ssl_id);
            if (!$named) return $this->result(false, $missing, array(), array(), array());

            $failed = sprintf(_("SSL certificate %s couldn't be refreshed."), (new Layout())->ltr((new Unsanitize())->text((string) $named->name)));
            $busy = _('This SSL certificate is already being refreshed. Please try again in a moment.');
            return $this->result(false, $failed, array($busy), array(), array());

        }

        try {

            // read under the lock, so it includes anything a refresh that just finished saved
            $before = $this->getCertificateRow($ssl_id);
            if (!$before) return $this->result(false, $missing, array(), array(), array());

            $unsanitize = new Unsanitize();
            $plain_name = $unsanitize->text((string) $before->name);
            // '' for a certificate with no domain (0, or a stored id whose domain is gone), which refreshes its own hostname
            $plain_domain = $unsanitize->text((string) $before->domain);
            $failed = sprintf(_("SSL certificate %s couldn't be refreshed."), (new Layout())->ltr($plain_name));

            if ($plain_name !== (string) $expected_name || (int) $before->domain_id !== (int) $expected_domain_id) {
                $other_window = _('This SSL certificate was changed in another window. Please reload the page and try again.');
                return $this->result(false, $failed, array($other_window), array(), array());
            }

            list($host_status, $host) = $this->hostCheck($plain_name, $plain_domain);
            if ($host_status !== 'ok') {
                return $this->result(false, $failed, array($this->refusalMessage($host_status, $plain_name, $plain_domain)), array(), array());
            }

            // after the lock, so a refresh that couldn't start doesn't count toward the wait
            $wait = $this->throttle($ssl_id);
            if ($wait !== '') return $this->result(false, $failed, array($wait), array(), array());

            // Called once the refresh is allowed and recorded, before the lookup, such as to let go of the session's lock
            // (see DomainMOD\SessionLock)
            if ($before_lookup !== null) $before_lookup();

            $outcome = $this->refreshCertificate($before, $host, $this->lookup->now() + self::DEADLINE, false);

            // A lookup that ran and failed, or whose changes couldn't be saved, is recorded on the schedule (see
            // SslRefreshSchedule::CLICK_FAILURE), without counting toward the task's back-off
            if ($outcome['kind'] === SslRefreshSchedule::FAILURE) {
                $this->saveOutcome($before, SslRefreshSchedule::CLICK_FAILURE, $outcome, null);
            }

            if (!$outcome['saved']) {
                $reasons = $outcome['reasons'] ?: array($this->failureMessage($outcome['code']));
                return $this->result(false, $failed, $reasons, array(), array());
            }

            $summary = sprintf(_('SSL certificate %s refreshed.'), (new Layout())->ltr($plain_name));
            return $this->result(true, $summary, $outcome['reasons'], $outcome['changes'],
                array_merge($this->trustNotes($outcome['code'], $outcome['details']), $this->heldNotes($outcome['held'])));

        } finally {

            $this->releaseLock($ssl_id);

        }
    }

    /*
     * Reads the site of a certificate whose checks have passed ($before, from getCertificateRow(), and its host, from
     * hostCheck()) and saves what it found through apply(), for the Refresh button and the task alike. The lookup has
     * until $deadline, with no www. attempt. Returns array('kind' (an SslRefreshSchedule kind: SUCCESS, FAILURE,
     * HOLD_KIND for a lookup put off by the pacing or stopped by a problem on this server (guard_error, see
     * OutboundGuard), which counts no failure, or NONE for a result that's stale or ran into another request's
     * write), 'code' (the lookup's, or
     * save_failed), 'details', 'started' (a timestamp), 'saved', 'changed', 'reasons', and 'changes').
     */
    protected function refreshCertificate($before, $host, $deadline, $scheduled, $schedule_revision = 0)
    {
        $started = time();
        list($code, $details) = $this->lookup->fetch($host, $deadline, false);
        $details['started'] = $started;
        $outcome = array('kind' => SslRefreshSchedule::FAILURE, 'code' => $code, 'details' => $details,
            'started' => $started, 'saved' => false, 'changed' => false, 'reasons' => array(), 'changes' => array(),
            'held' => '');

        if ($code === 'deferred' || $code === 'guard_error') {
            $outcome['kind'] = SslRefreshSchedule::HOLD_KIND;
            return $outcome;
        }
        if (!in_array($code, SslLookup::$saved_codes, true)) return $outcome;

        $applied = $this->apply($before, $code, $details, $scheduled, $schedule_revision);
        list($success, $reasons, $changes, $state) = $applied;
        $held = (string) ($applied[4] ?? '');
        $outcome['reasons'] = $reasons;

        // A stale result, or one another request's write got in the way of (as Refresh Domains treats a conflict), isn't
        // a failure: nothing is recorded, and the certificate is read again on a later run
        if ($state === 'stale' || $state === 'conflict') {
            $outcome['kind'] = SslRefreshSchedule::NONE;
        } elseif (!$success) {
            $outcome['code'] = 'save_failed';
        } else {
            $outcome['kind'] = SslRefreshSchedule::SUCCESS;
            $outcome['saved'] = true;
            $outcome['changed'] = !empty($changes);
            $outcome['changes'] = $changes;
            $outcome['held'] = $held;
        }

        return $outcome;
    }

    /*
     * The Refresh SSL Certificates task (cron.php, and Run Now on the Task Scheduler page with $run_now): reads the due
     * certificates, least recently reached first, up to REFRESH_BATCH lookups within the run's time budget
     * (RUN_NOW_BUDGET for Run Now), each with SslLookup::DEADLINE, and saves each one's schedule row. Nothing happens
     * before the database update that adds the task. Returns the run's counts: checked (lookups made), changed (those
     * that changed a certificate), failed, and held (put off for an hour, with no failure counted).
     */
    public function refreshDue($run_now = false)
    {
        $summary = array('checked' => 0, 'changed' => 0, 'failed' => 0, 'held' => 0);
        $pdo = $this->deeb->cnxx;
        if (!$this->queue->isAvailable() || !self::scheduleAvailable($pdo)) return $summary;

        $started = microtime(true);
        $deadline = $started + $this->budget($started, $run_now);

        return $this->refreshEach(self::candidates($pdo, self::REFRESH_CANDIDATES), $deadline, $summary);
    }

    // refreshDue()'s run over the candidates read at its start, until the batch cap or the deadline
    protected function refreshEach(array $ssl_ids, $deadline, array $summary)
    {
        $this->history_user_id = 0;
        $unsanitize = new Unsanitize();

        foreach ($ssl_ids as $ssl_id) {

            if ($summary['checked'] >= self::REFRESH_BATCH || $deadline - microtime(true) < SslLookup::MIN_LOOKUP_TIME) break;

            // The candidates were read at the start of the run, so the certificate and its schedule are read again: one
            // a person refreshed, edited, deleted, or marked as no longer live meanwhile isn't looked up
            $row = $this->getCertificateRow($ssl_id);
            $status = $this->readSchedule($ssl_id);
            if (!$row || !SslRefreshSchedule::isEligible($row->active, $row->expiry_date, time(), $row->order_expiry_date ?? '')
                || !SslRefreshSchedule::isDue($status, $row->expiry_date, time())) continue;

            // Someone is refreshing it right now, so it's held for an hour
            if (!$this->getLock($ssl_id)) {
                $this->saveOutcome($row, SslRefreshSchedule::HOLD_KIND, array('code' => '', 'started' => 0), $status);
                $summary['held']++;
                continue;
            }

            try {

                // read again under the lock, so a refresh that just finished isn't repeated
                $locked = $this->getCertificateRow($ssl_id);
                $status = $this->readSchedule($ssl_id);
                if (!$locked || (string) $locked->name !== (string) $row->name || (int) $locked->domain_id !== (int) $row->domain_id
                    || !SslRefreshSchedule::isEligible($locked->active, $locked->expiry_date, time(), $locked->order_expiry_date ?? '')
                    || !SslRefreshSchedule::isDue($status, $locked->expiry_date, time())) continue;
                $revision = $status === null ? 0 : (int) $status['revision'];

                list($host_status, $host) = $this->hostCheck($unsanitize->text((string) $locked->name),
                    $unsanitize->text((string) $locked->domain));
                if ($host_status !== 'ok') {
                    $this->saveOutcome($locked, SslRefreshSchedule::UNUSABLE, array('code' => $host_status, 'started' => 0), $status);
                    $summary['failed']++;
                    continue;
                }

                // The reads above take time too, so a lookup that would no longer get its minimum time ends the run
                // here, with nothing counted, rather than failing without contacting the site
                if ($deadline - microtime(true) < SslLookup::MIN_LOOKUP_TIME) break;

                $outcome = $this->refreshCertificate($locked, $host, min($deadline, microtime(true) + SslLookup::DEADLINE),
                    true, $revision);

                if ($outcome['kind'] === SslRefreshSchedule::HOLD_KIND) {
                    $this->saveOutcome($locked, SslRefreshSchedule::HOLD_KIND, $outcome, $status);
                    $summary['held']++;
                    continue;
                }

                $summary['checked']++;
                if ($outcome['changed']) $summary['changed']++;
                if ($outcome['kind'] === SslRefreshSchedule::FAILURE) {
                    $this->saveOutcome($locked, SslRefreshSchedule::FAILURE, $outcome, $status);
                    $summary['failed']++;
                }

            } finally {

                $this->releaseLock($ssl_id);

            }

        }

        return $summary;
    }

    /*
     * The run's time for lookups: REFRESH_BUDGET (RUN_NOW_BUDGET for Run Now), cut down by max_execution_time and by
     * another task's turn, as DomainRefresh::budget() does
     */
    public function budget($started, $run_now = false)
    {
        $budget = $run_now ? self::RUN_NOW_BUDGET : self::REFRESH_BUDGET;
        $max_execution_time = (int) ini_get('max_execution_time');

        if ($max_execution_time > 0) {

            $remaining = $max_execution_time - ($started - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $started));
            $budget = min($budget, max(0, $remaining - min(60, $remaining / 4)));
            if (!$run_now) $budget = min($budget, max(0, $remaining - Scheduler::reserveFor('ssl-refresh')));

        }

        return $budget;
    }

    /*
     * The due certificates, as ids: a live one (statuses 1 to 9), or an Expired one whose expiry date is within the last
     * SslRefreshSchedule::NEAR_EXPIRY_DAYS, with no schedule row yet, or not held and either past next_due or near
     * expiry with a last success more than a day ago and no failures in a row (SslRefreshSchedule::isDue()'s rules).
     * Least recently reached first, never reached first.
     */
    public static function candidates(\PDO $pdo, $limit)
    {
        $now = time();
        $stmt = $pdo->prepare("
            SELECT c.id
            FROM ssl_certs AS c
            LEFT JOIN ssl_refresh_status AS s ON s.ssl_id = c.id
            WHERE " . self::eligibleSql('c', $pdo) . "
              AND (s.ssl_id IS NULL
                OR (s.hold_until <= :now_hold
                    AND (s.next_due <= :now_due
                      OR (c.expiry_date <= :near_expiry
                          AND s.last_success <= :day_ago
                          AND s.failures = 0))))
            ORDER BY IFNULL(s.last_turn, '1970-01-01 00:00:00'), c.id
            LIMIT " . (int) $limit);
        $stmt->bindValue('expired_since', SslRefreshSchedule::expiredSinceDate($now), \PDO::PARAM_STR);
        $stmt->bindValue('now_hold', SslRefreshSchedule::stamp($now), \PDO::PARAM_STR);
        $stmt->bindValue('now_due', SslRefreshSchedule::stamp($now), \PDO::PARAM_STR);
        $stmt->bindValue('near_expiry', SslRefreshSchedule::nearExpiryDate($now), \PDO::PARAM_STR);
        $stmt->bindValue('day_ago', SslRefreshSchedule::stamp($now - SslRefreshSchedule::DAY), \PDO::PARAM_STR);
        $stmt->execute();
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $stmt->closeCursor();

        return $ids;
    }

    // SslRefreshSchedule::isEligible()'s rule in SQL, on the certificate table as $alias, with an :expired_since value
    // (an Expired certificate's window runs from the later of its two dates, see SslOrderDate::latestSql(), once $pdo,
    // the connection the SQL runs on, has order dates)
    public static function eligibleSql($alias, \PDO $pdo)
    {
        return "(" . $alias . ".active IN " . SslList::LIVE_STATUSES . " OR (" . $alias . ".active = '0' AND "
            . SslOrderDate::latestSql($alias, SslOrderDate::isAvailable($pdo)) . " >= :expired_since))";
    }

    /*
     * When the task will next have a certificate due, for Run Now when nothing was: false while one is due already,
     * before the database update, or when the database can't be read as expected, null when no certificate will ever be
     * due (there are none it reads), and otherwise the time (a timestamp), worked out NEXT_DUE_PAGE rows at a time, as
     * DomainRefresh::nextDue() does
     */
    const NEXT_DUE_PAGE = 5000;

    public static function nextDue(\PDO $pdo)
    {
        if (!self::scheduleAvailable($pdo)) return false;

        try {

            if (self::candidates($pdo, 1)) return false;

            $next = null;
            $after = '0';
            $stmt = $pdo->prepare("
                SELECT c.id, c.active, c.expiry_date" . (SslOrderDate::isAvailable($pdo) ? ", c.order_expiry_date" : "") . ",
                    s.ssl_id AS has_status, s.next_due, s.hold_until, s.failures, s.last_success
                FROM ssl_certs AS c
                LEFT JOIN ssl_refresh_status AS s ON s.ssl_id = c.id
                WHERE " . self::eligibleSql('c', $pdo) . "
                  AND c.id > :after
                ORDER BY c.id
                LIMIT " . self::NEXT_DUE_PAGE);

            do {
                $stmt->bindValue('expired_since', SslRefreshSchedule::expiredSinceDate(time()), \PDO::PARAM_STR);
                $stmt->bindValue('after', $after, \PDO::PARAM_STR);
                $stmt->execute();
                $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                $stmt->closeCursor();
                foreach ($rows as $row) {
                    if ($row['has_status'] === null) return false;
                    $check = SslRefreshSchedule::nextCheck($row, $row['expiry_date']);
                    $after = (string) $row['id'];
                    // An Expired certificate is only read for NEAR_EXPIRY_DAYS after the later of its expiry date and its
                    // order expiry date, so a check after that never happens
                    if (!SslRefreshSchedule::isEligible($row['active'], $row['expiry_date'], max(time(), (int) $check),
                        $row['order_expiry_date'] ?? '')) continue;
                    $next = $next === null ? $check : min($next, $check);
                }
            } while (count($rows) === self::NEXT_DUE_PAGE);

        } catch (\Throwable $e) {

            return false;

        }

        return $next === null ? null : max(time(), (int) $next);
    }

    /*
     * Run Now's message when no certificate was due: that none was, then, while the task is on, when its first run after
     * the next one is due will be, or that automatic checks are off (see DomainRefresh::nothingDueMessage())
     */
    public static function nothingDueMessage($next_due, $task, Scheduler $schedule)
    {
        $first = htmlspecialchars(_('No SSL certificates are due to be checked.'), ENT_QUOTES, 'UTF-8') . '<BR>';
        $rest = DomainRefresh::nothingDueMessage($next_due, $task, $schedule);

        // DomainRefresh's message starts with its own first line, which this one replaces
        $own = htmlspecialchars(_('No domains are due to be checked.'), ENT_QUOTES, 'UTF-8') . '<BR>';
        return $first . (strpos($rest, $own) === 0 ? substr($rest, strlen($own)) : $rest);
    }

    // The certificate's schedule row as column => value, or null when it has none
    public function readSchedule($ssl_id)
    {
        $stmt = $this->deeb->cnxx->prepare("
            SELECT " . implode(', ', self::STATUS_COLUMNS) . "
            FROM ssl_refresh_status
            WHERE ssl_id = :ssl_id");
        $stmt->bindValue('ssl_id', (int) $ssl_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $row ?: null;
    }

    /*
     * Saves the schedule row an outcome calls for (see SslRefreshSchedule::row()), outside the refresh's transaction, for
     * $row, the certificate as it was read before the lookup. $status is the schedule row read then (null for none).
     *
     * Nothing is written once the certificate is gone or its name or domain has changed, so a lookup of a name someone
     * has changed since writes nothing. Otherwise a failed click is written whatever the revision (it adds one to it, so
     * a scheduled write still waiting can't overwrite it), while the task's failures and holds are written only while the
     * expiry date and status are also unchanged and the schedule's revision hasn't moved (a missing row counts as
     * revision 0, as a row a hold created does). A hold never changes the revision, so it can't block a click's result.
     * A failure to save is logged and doesn't stop the run.
     */
    protected function saveOutcome($row, $kind, array $outcome, $status)
    {
        $pdo = $this->deeb->cnxx;
        if (!self::scheduleAvailable($pdo)) return;

        $columns = SslRefreshSchedule::row($kind, $status, (string) ($outcome['code'] ?? ''), (int) ($outcome['started'] ?? 0),
            (string) $row->expiry_date, time());
        if ($columns === null) return;

        $guarded = $kind !== SslRefreshSchedule::CLICK_FAILURE;
        $revision = $status === null ? 0 : (int) $status['revision'];

        try {

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT `name`, domain_id, expiry_date, active
                FROM ssl_certs
                WHERE id = :ssl_id
                FOR UPDATE");
            $stmt->bindValue('ssl_id', (int) $row->id, \PDO::PARAM_INT);
            $stmt->execute();
            $current = $stmt->fetch();
            $stmt->closeCursor();

            // A task's failure or hold is also dropped when someone changed the expiry date or status during the lookup,
            // since its back-off was worked out from the old ones (a failed click is always written)
            if ($current && (string) $current->name === (string) $row->name && (int) $current->domain_id === (int) $row->domain_id
                && (!$guarded || ((string) $current->expiry_date === (string) $row->expiry_date
                    && (int) $current->active === (int) $row->active))) {
                self::writeSchedule($pdo, (int) $row->id, $columns, $guarded ? $revision : null,
                    $kind === SslRefreshSchedule::HOLD_KIND ? 0 : 1);
            }

            $pdo->commit();

        } catch (\Throwable $e) {

            try {
                if ($pdo->inTransaction()) $pdo->rollBack();
            } catch (\Throwable $rollback_error) {
            }
            if (function_exists('domainmod_restore_is_conflict') && domainmod_restore_is_conflict($e)) $this->had_conflict = true;
            try {
                $this->log->warning('Unable to save an SSL certificate\'s refresh schedule', array('SSL Certificate' => (string) $row->id,
                    'Error' => get_class($e)));
            } catch (\Throwable $log_error) {
            }

        }
    }

    /*
     * A successful read on the schedule (a Refresh, the task's, or the SSL Queue's import of a new record), inside the
     * caller's transaction: next_due worked out from the certificate's expiry date after the read ($expiry_date), and
     * the back-off cleared. $started is when the lookup started (0 for now). Before the 5.0.0 update, nothing is done.
     */
    public static function writeSuccess(\PDO $pdo, $ssl_id, $code, $started, $expiry_date)
    {
        if (!self::scheduleAvailable($pdo)) return;

        $columns = SslRefreshSchedule::row(SslRefreshSchedule::SUCCESS, null, (string) $code, (int) $started,
            (string) $expiry_date, time());
        self::writeSchedule($pdo, (int) $ssl_id, $columns, null, 1);
    }

    /*
     * Makes a certificate due now, for the Bulk Updater's Refresh from Each Site (inside the caller's transaction):
     * next_due and hold_until now, last_turn unset (so it takes its turn with the other never-checked certificates),
     * and the revision raised, so a scheduled run that read the row (or its absence) before this write loses its
     * guarded write. A certificate with no schedule row gets one, due now, with revision 1. Before the 5.0.0 update,
     * nothing is done.
     */
    public static function makeDue(\PDO $pdo, $ssl_id, $now)
    {
        if (!self::scheduleAvailable($pdo)) return false;

        $stamp = SslRefreshSchedule::stamp($now);
        return self::writeSchedule($pdo, (int) $ssl_id, array('next_due' => $stamp, 'hold_until' => $stamp,
            'last_turn' => SslRefreshSchedule::UNSET_TIME), null, 1);
    }

    /*
     * Writes a schedule row in one statement. With $revision (an int), an existing row is only changed while it still
     * has that revision, and a new row is only created while there's none (a missing row is revision 0). $bump is what
     * the write adds to the revision (0 for a hold, so it never blocks another write, and 1 otherwise).
     */
    protected static function writeSchedule(\PDO $pdo, $ssl_id, array $columns, $revision, $bump)
    {
        $insert = array_merge(SslRefreshSchedule::COLUMNS, $columns);
        $guard = $revision === null ? '' : 'revision = :g%d_revision';
        $updates = array();
        foreach (array_keys($columns) as $column) {
            $updates[] = $guard === ''
                ? $column . ' = :u_' . $column
                : $column . ' = IF(' . sprintf($guard, count($updates)) . ', :u_' . $column . ', ' . $column . ')';
        }
        $updates[] = $guard === '' ? 'revision = revision + ' . (int) $bump
            : 'revision = IF(' . sprintf($guard, count($updates)) . ', revision + ' . (int) $bump . ', revision)';
        $guard_count = count($updates);

        $stmt = $pdo->prepare("
            INSERT INTO ssl_refresh_status
            (ssl_id, " . implode(', ', array_keys($insert)) . ", revision)
            SELECT c.id, " . implode(', ', array_map(function ($column) {
                return ':i_' . $column;
            }, array_keys($insert))) . ", " . (int) $bump . "
            FROM ssl_certs AS c
            WHERE c.id = :ssl_id" . ($revision === null ? "" : "
              AND NOT EXISTS (
                SELECT 1
                FROM ssl_refresh_status AS s
                WHERE s.ssl_id = c.id
                  AND s.revision <> :revision)") . "
            ON DUPLICATE KEY UPDATE " . implode(', ', $updates));
        foreach ($insert as $column => $value) {
            $stmt->bindValue('i_' . $column, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        foreach ($columns as $column => $value) {
            $stmt->bindValue('u_' . $column, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $stmt->bindValue('ssl_id', (int) $ssl_id, \PDO::PARAM_INT);
        if ($revision !== null) {
            $stmt->bindValue('revision', (int) $revision, \PDO::PARAM_INT);
            for ($i = 0; $i < $guard_count; $i++) $stmt->bindValue('g' . $i . '_revision', (int) $revision, \PDO::PARAM_INT);
        }
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    /*
     * Whether a write in the task's run met another request's (errors 1020 and 1213): that certificate is refreshed
     * again on a later run, so Run Now can say so
     */
    public function hadConflict()
    {
        return $this->had_conflict;
    }

    /*
     * Whether the database has the task's table (version AVAILABLE_FROM or later, and ssl_refresh_status with every
     * column this version creates), worked out once per request and connection, as DomainRefresh::scheduleAvailable() is
     */
    public static function scheduleAvailable($pdo = null, $strict = false)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }
        if (!is_object($pdo)) return false;

        $key = spl_object_id($pdo);
        if (isset(self::$schedule_available[$key])) return self::$schedule_available[$key];

        try {

            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
            $available = $version !== '' && version_compare($version, self::AVAILABLE_FROM, '>=');

            if ($available) {
                $columns = (int) $pdo->query("
                    SELECT COUNT(*)
                    FROM `INFORMATION_SCHEMA`.`COLUMNS`
                    WHERE `TABLE_SCHEMA` = DATABASE()
                      AND `TABLE_NAME` = 'ssl_refresh_status'
                      AND `COLUMN_NAME` IN ('" . implode("', '", self::STATUS_COLUMNS) . "')")->fetchColumn();
                $available = $columns === count(self::STATUS_COLUMNS);
            }

        } catch (\Throwable $e) {

            // Only an answer the queries gave is kept (with $strict, for the Task Scheduler's turns, the error is thrown)
            if ($strict) throw $e;
            return false;

        }

        return self::$schedule_available[$key] = $available;
    }

    // Forgets what scheduleAvailable() worked out (after the database update or a restore, and for tests)
    public static function resetScheduleAvailable()
    {
        self::$schedule_available = array();
    }

    // The task's table, as install/go.php and the database update create it (and the restore's clean-up, when missing)
    public static function tableSql()
    {
        return "
        CREATE TABLE IF NOT EXISTS `ssl_refresh_status` (
            `ssl_id` INT(10) UNSIGNED NOT NULL,
            `last_attempt` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_turn` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_success` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `next_due` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `hold_until` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `failures` SMALLINT(5) UNSIGNED NOT NULL DEFAULT '0',
            `last_result` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY  (`ssl_id`),
            KEY `next_due` (`next_due`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
    }

    /*
     * Whether a scheduled run would have work: a due certificate (the candidate query, with LIMIT 1), for the turns the
     * tasks take in a cron run with a time limit (see Scheduler::turn()). False, without a query, before the update.
     */
    public static function reserveNeeded(\PDO $pdo, $strict = false)
    {
        if (!self::scheduleAvailable($pdo, $strict)) return false;
        return (bool) self::candidates($pdo, 1);
    }

    /*
     * Deletes the schedule rows of certificates, inside the caller's transaction: ones being deleted, and ones whose
     * name or domain changed, which are then due at the next run. Before the 5.0.0 update, nothing is done.
     */
    public static function deleteSchedule(\PDO $pdo, $ssl_ids)
    {
        $ssl_ids = array_values(array_map('intval', (array) $ssl_ids));
        if (!$ssl_ids || !self::scheduleAvailable($pdo)) return;

        $stmt = $pdo->prepare("
            DELETE FROM ssl_refresh_status
            WHERE ssl_id IN (" . implode(', ', array_fill(0, count($ssl_ids), '?')) . ")");
        $stmt->execute($ssl_ids);
    }

    // Deletes schedule rows whose certificate is gone (the daily cleanup), in case anything ever removes a certificate
    // without them
    public static function deleteOrphanStatus(\PDO $pdo)
    {
        if (!self::scheduleAvailable($pdo)) return;

        $pdo->exec("
            DELETE s
            FROM ssl_refresh_status AS s
            LEFT JOIN ssl_certs AS c ON c.id = s.ssl_id
            WHERE c.id IS NULL");
    }

    /*
     * The status line at the top of the SSL certificate edit page's Change History section: when the certificate was last
     * checked (by the task or a clicked Refresh) and when the task checks it next, why the last check failed, or that
     * automatic checks are off (with a
     * link to the Task Scheduler for administrators). '' before the database update, and for a certificate the task
     * doesn't read (see SslRefreshSchedule::isEligible()) or that doesn't exist. Every value is escaped, and the dates are
     * in the viewer's time zone.
     */
    public static function statusLine(\PDO $pdo, $ssl_id)
    {
        if (!self::scheduleAvailable($pdo)) return '';

        // A database that can't be read as expected leaves the line out rather than breaking the edit page
        try {
            return self::statusLineFor($pdo, $ssl_id);
        } catch (\Throwable $e) {
            return '';
        }
    }

    // statusLine()'s work, once the task's table is known to be there
    protected static function statusLineFor(\PDO $pdo, $ssl_id)
    {
        $stmt = $pdo->prepare("
            SELECT c.expiry_date" . (SslOrderDate::isAvailable($pdo) ? ", c.order_expiry_date" : "") . ", c.active, s.last_success,
                s.next_due, s.hold_until, s.failures, s.last_result, s.ssl_id AS has_status
            FROM ssl_certs AS c
            LEFT JOIN ssl_refresh_status AS s ON s.ssl_id = c.id
            WHERE c.id = :ssl_id");
        $stmt->bindValue('ssl_id', (int) $ssl_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$row || !SslRefreshSchedule::isEligible($row['active'], $row['expiry_date'], time(), $row['order_expiry_date'] ?? '')) return '';

        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };

        $active = $pdo->query("
            SELECT active
            FROM scheduler
            WHERE slug = 'ssl-refresh'
            LIMIT 1")->fetchColumn();

        $result = (string) ($row['last_result'] ?? '');

        if ((string) $active !== '1') {
            // A last check that failed still says why while the task is off
            $line = '';
            if ($row['has_status'] !== null && SslRefreshSchedule::isFailure($result)) {
                $line = $esc(_('The last check failed.') . ' ' . (new self())->resultText($result)) . ' ';
            }
            $line .= $esc(_('Automatic checks are off.'));
            if ((int) ($_SESSION['s_is_admin'] ?? 0) === 1) {
                // TRANSLATORS: %1$s and %2$s are the start and end of the link to the Task Scheduler page.
                $line .= ' ' . sprintf($esc(_('An administrator can turn them on in the %1$sTask Scheduler%2$s.')),
                    '<a href="' . $esc(WEB_ROOT . '/admin/scheduler/') . '">', '</a>');
            }
            return $line;
        }

        if ($row['has_status'] === null || $result === '') return $esc(_('Not checked automatically yet.'));

        $time = new Time();
        $layout = new Layout();
        $date = function ($timestamp) use ($time, $layout) {
            return $layout->ltr($time->toUserTimezone(SslRefreshSchedule::stamp($timestamp), 'Y-m-d'));
        };
        // A certificate that's due already is checked by the next run. An Expired certificate that will have aged out of
        // the task by then gets no next date, since that check never happens.
        $next = max(time(), (int) SslRefreshSchedule::nextCheck($row, $row['expiry_date']));
        $has_next = SslRefreshSchedule::isEligible($row['active'], $row['expiry_date'], $next, $row['order_expiry_date'] ?? '');

        if (!SslRefreshSchedule::isFailure($result)) {
            return sprintf($esc(_('Last checked %s.')), $date(SslRefreshSchedule::time($row['last_success'])))
                . ($has_next ? ' ' . sprintf($esc(_('Next check around %s.')), $date($next)) : '');
        }

        return $esc(_('The last check failed.') . ' ' . (new self())->resultText($result))
            . ($has_next ? ' ' . sprintf($esc(_('Next try around %s.')), $date($next)) : '');
    }

    // A failed check's reason for the status line, from its stored last_result code (never text from a response)
    public function resultText($result)
    {
        if ($result === 'label') {
            return _("Refresh needs this certificate's Host / Label to be the hostname it's installed on, such as example.com.");
        }
        if ($result === 'outside') return _("This certificate's Host / Label isn't part of its domain.");

        return $this->failureMessage($result);
    }

    // array(success, lines, parts), with the lines in the order the parts are shown
    protected function result($success, $summary, $reasons, $changes, $notes)
    {
        return array($success, array_merge(array($summary), $reasons, $changes, $notes),
            array('summary' => $summary, 'reasons' => $reasons, 'changes' => $changes, 'notes' => $notes));
    }

    // The certificate with its domain's name (null when it has no domain, or its domain is gone) and its status row's
    // revision (null for none), read without locking
    public function getCertificateRow($ssl_id)
    {
        $stmt = $this->deeb->cnxx->prepare("
            SELECT c.id, c.`name`, c.domain_id, c.account_id, c.expiry_date" . (SslOrderDate::isAvailable($this->deeb->cnxx) ? ", c.order_expiry_date" : "") . ",
                c.active, d.domain, s.revision
            FROM ssl_certs AS c
            LEFT JOIN domains AS d ON d.id = c.domain_id
            LEFT JOIN ssl_cert_status AS s ON s.ssl_id = c.id
            WHERE c.id = :ssl_id");
        $stmt->bindValue('ssl_id', (int) $ssl_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        $stmt->closeCursor();

        return $row ?: null;
    }

    /*
     * Which host a certificate's name (plain text) means: array('ok', host) with the host in its stored form
     * (Domain::normalize()) when the name is a hostname at or under its domain, array('label', '') when it isn't a
     * hostname, or array('outside', '') when it's a hostname outside its domain. A certificate with no domain ($domain_name
     * '') accepts any hostname.
     */
    public function hostCheck($plain_name, $domain_name)
    {
        $ascii = $this->queue->asciiHostname($plain_name);
        if ($ascii === '') return array('label', '');
        if ((string) $domain_name !== '' && !SslQueue::isUnder($ascii, $domain_name)) return array('outside', '');

        return array('ok', Domain::normalize($plain_name));
    }

    // Why a name can't be refreshed (hostCheck()'s 'label' or 'outside'), translated and escaped
    public function refusalMessage($status, $plain_name, $domain_name)
    {
        if ($status === 'label') {
            return _("Refresh needs this certificate's Host / Label to be the hostname it's installed on, such as example.com.");
        }

        $layout = new Layout();
        // TRANSLATORS: %1$s is the SSL certificate's Host / Label, and %2$s is the domain it's linked to.
        return sprintf(_("This certificate's Host / Label, %1\$s, isn't part of its domain, %2\$s. Link the certificate to the right domain, set its Domain to None, or change its Host / Label. Then refresh the certificate."),
            $layout->ltr($plain_name), $layout->ltr($domain_name));
    }

    /*
     * Per session, a refresh of the same certificate waits SAME_CERT_GAP seconds and any refresh waits ANY_CERT_GAP
     * seconds, as DomainRefresh does for domains. Returns '' when the refresh can go ahead (and records it), or the
     * message saying how long to wait.
     */
    protected function throttle($ssl_id)
    {
        $now = time();
        $times = $_SESSION['s_ssl_refresh_times'] ?? array();
        if (!is_array($times)) $times = array();

        // Forget refreshes that no longer hold anything up.
        foreach ($times as $id => $time) {
            if ($now - (int) $time >= self::SAME_CERT_GAP) unset($times[$id]);
        }

        $wait = $this->waitMessage($ssl_id, $times, (int) ($_SESSION['s_ssl_refresh_last'] ?? 0), $now);
        if ($wait !== '') return $wait;

        $times[$ssl_id] = $now;
        $_SESSION['s_ssl_refresh_times'] = $times;
        $_SESSION['s_ssl_refresh_last'] = $now;

        return '';
    }

    // How long to wait, from the times this session refreshed each certificate and its last refresh, or ''
    public function waitMessage($ssl_id, $times, $last, $now)
    {
        if (isset($times[$ssl_id]) && $now - (int) $times[$ssl_id] < self::SAME_CERT_GAP) {

            $seconds = self::SAME_CERT_GAP - ($now - (int) $times[$ssl_id]);
            return sprintf(ngettext('Please wait %d second before refreshing this SSL certificate again.',
                'Please wait %d seconds before refreshing this SSL certificate again.', $seconds), $seconds);

        }

        if ($now - $last < self::ANY_CERT_GAP) {

            $seconds = self::ANY_CERT_GAP - ($now - $last);
            return sprintf(ngettext('Please wait %d second before refreshing another SSL certificate.',
                'Please wait %d seconds before refreshing another SSL certificate.', $seconds), $seconds);

        }

        return '';
    }

    // Why a lookup that came with no certificate to save failed, translated
    public function failureMessage($code)
    {
        if ($code === 'deferred') return _('The lookup had to wait for another connection to the same address. Please try again shortly.');

        return $this->queue->getMessage($code);
    }

    /*
     * Compares the lookup with the certificate as it is now and writes the changes, all in one transaction (the lookup
     * is already done). The domain, then the certificate, then its status row are locked, in the same order as the SSL
     * Queue and the bulk delete, and nothing is saved when anything the lookup depended on changed meanwhile. A
     * certificate with no domain (the same joined domain name refresh() went by) locks no domain, and only its stored
     * domain id is checked, so linking it to a domain in another window still stops the refresh.
     *
     * A successful read is also recorded on the task's schedule (ssl_refresh_status, once the 5.0.0 update has added
     * it), in the same transaction, after the status row's lock. For the task ($scheduled), the schedule row is locked
     * too and nothing is saved when its revision isn't $schedule_revision (the one read before the lookup, 0 for no row),
     * so a click or an edit meanwhile always wins, and the changes are recorded as Scheduled Refresh. Returns
     * array(success, reasons, changes, state, held), with state 'saved', 'stale' (something changed meanwhile, or the
     * certificate is gone), 'conflict' (another request changed the same rows at the same moment), or 'failed' (the
     * changes couldn't be saved), and held the Order Expiry Date that kept an Active certificate from becoming Expired
     * (see newStatus()), decided from the order date read under the lock, or '' when nothing was held. It's never a
     * change, so it's never written to the certificate or its notes: refresh() shows it with the result (heldNotes()).
     */
    protected function apply($before, $code, $details, $scheduled = false, $schedule_revision = 0)
    {
        $pdo = $this->deeb->cnxx;

        try {

            $pdo->beginTransaction();

            // The Change History's action starts before anything is locked, so its wait for the custom field definitions
            // (see ChangeHistory::start()) never holds this certificate's locks, as every recorded writer does
            $history_op = (new ChangeHistory($pdo))->start($scheduled ? ChangeHistory::SOURCE_SCHEDULED_REFRESH
                : ChangeHistory::SOURCE_REFRESH, $this->history_user_id, 'ssl_refresh');

            $has_domain = ($before->domain !== null);
            $domain = $has_domain ? $this->lockRow("SELECT domain FROM domains WHERE id = :id FOR UPDATE", (int) $before->domain_id) : null;
            // The order date is read here too, so the status decision uses its current value (an order date changed during
            // the lookup doesn't stop the refresh, since Refresh never writes it)
            $current = $this->lockRow("SELECT `name`, domain_id, account_id, expiry_date" . (SslOrderDate::isAvailable($pdo)
                ? ", order_expiry_date" : "") . ", active, notes FROM ssl_certs WHERE id = :id FOR UPDATE", (int) $before->id);
            $status = $this->lockRow("SELECT revision, refreshed_issuer FROM ssl_cert_status WHERE ssl_id = :id FOR UPDATE", (int) $before->id);
            $schedule_available = self::scheduleAvailable($pdo);
            $schedule = $schedule_available
                ? $this->lockRow("SELECT revision FROM ssl_refresh_status WHERE ssl_id = :id FOR UPDATE", (int) $before->id) : null;

            if (!$current) {

                $pdo->rollback();
                return array(false, array(_('That SSL certificate no longer exists.')), array(), 'stale', '');

            }

            $revision = $status ? (int) $status->revision : null;
            $before_revision = ($before->revision === null) ? null : (int) $before->revision;

            if (($has_domain && (!$domain || (string) $domain->domain !== (string) $before->domain))
                || (int) $current->domain_id !== (int) $before->domain_id
                || (string) $current->name !== (string) $before->name
                || (int) $current->account_id !== (int) $before->account_id
                || (string) $current->expiry_date !== (string) $before->expiry_date
                || (int) $current->active !== (int) $before->active
                || $revision !== $before_revision
                || ($scheduled && ($schedule ? (int) $schedule->revision : 0) !== (int) $schedule_revision)) {

                $pdo->rollback();
                return array(false, array(_('The SSL certificate changed while it was being refreshed. Please try again.')), array(), 'stale', '');

            }

            $compared = $this->compare($current, $code, $details, $status ? $status->refreshed_issuer : null,
                gmdate('Y-m-d', (int) ($details['started'] ?? time())));

            /*
             * The refresh is recorded in the Change History (its action started above), in this transaction: the expiry
             * date and status (not the dated note line, which says what the change rows already say), and the issuer,
             * written before either commit below. A first lookup (no issuer recorded yet) is a change only when the
             * history already knows an issuer for this certificate's current life, such as one a Save's rename cleared.
             */
            $history_before = $history_op->capture('ssl', array((int) $before->id), array('expiry_date', 'active'), false);
            // Both sides as the status row stores them (escaped, see SslQueue::storedText()), as compare() compares them
            $old_issuer = $status ? $status->refreshed_issuer : null;
            $new_issuer = $this->queue->storedText($compared['issuer'], 255);
            if ($history_op->enabled() && (string) $old_issuer !== $new_issuer
                && ($old_issuer !== null || ChangeHistory::knowsIssuer($pdo, (int) $before->id))) {
                $history_op->record('ssl', (int) $before->id, 'issuer', (string) $old_issuer, $new_issuer, 'tls');
            }

            // A successful lookup always updates the status row, with the issuer in the same cleaned form compared above
            $details['issuer'] = $compared['issuer'];
            $this->queue->writeStatus((int) $before->id, $details, $code, true);

            // and the task's schedule: a success, whether it was clicked or scheduled
            if ($schedule_available) {
                self::writeSuccess($pdo, (int) $before->id, $code, (int) ($details['started'] ?? 0), $compared['expiry_date']);
            }

            if (empty($compared['changes'])) {
                $history_op->finish();
                $pdo->commit();
                return array(true, array(_('No changes were made.')), array(), 'saved', $compared['held']);

            }

            // Newest note first, as the domain refresh, the bulk updater, and renewals add theirs (stored in English)
            $note = $this->sanitize->text($this->time->timeBasic() . ' - Refreshed from ' . $details['host'] . '. '
                . implode(' ', $compared['note_changes']));
            $notes = ((string) $current->notes === '') ? $note : $note . "\r\n\r\n" . $current->notes;

            $stmt = $pdo->prepare("
                UPDATE ssl_certs
                SET expiry_date = :expiry_date,
                    active = :active,
                    notes = :notes,
                    update_time = :update_time
                WHERE id = :ssl_id");
            $stmt->bindValue('expiry_date', $compared['expiry_date'], \PDO::PARAM_STR);
            $stmt->bindValue('active', $compared['active'], \PDO::PARAM_INT);
            $stmt->bindValue('notes', $notes, \PDO::PARAM_LOB);
            $stmt->bindValue('update_time', $this->time->stamp(), \PDO::PARAM_STR);
            $stmt->bindValue('ssl_id', (int) $before->id, \PDO::PARAM_INT);
            $stmt->execute();

            $history_op->compare($history_before, '', 'tls');
            $history_op->finish();

            $pdo->commit();

            return array(true, array(), $compared['changes'], 'saved', $compared['held']);

        } catch (\Throwable $e) {

            try {
                if ($pdo->inTransaction()) $pdo->rollback();
            } catch (\Throwable $rollback_error) {
                // the database rolls back when the connection ends
            }

            // logging never stops the result being returned, even when the database connection was lost
            try {

                $log_message = 'Unable to refresh SSL certificate';
                $log_extra = array('SSL Certificate' => (string) $before->id, 'Error' => $e->getMessage());
                $this->log->critical($log_message, $log_extra);

            } catch (\Throwable $log_error) {

                // nothing more can be done

            }

            // Another request changed the same rows at the same moment (see domainmod_restore_is_conflict())
            if (function_exists('domainmod_restore_is_conflict') && domainmod_restore_is_conflict($e)) {
                $this->had_conflict = true;
                return array(false, array(domainmod_restore_conflict_refresh_message()), array(), 'conflict', '');
            }
            return array(false, array(_("The SSL certificate couldn't be updated. Please try again.")), array(), 'failed', '');

        }
    }

    // One row from a fixed query of this class, locked until the transaction ends, or null
    protected function lockRow($sql, $id)
    {
        $stmt = $this->deeb->cnxx->prepare($sql);
        $stmt->bindValue('id', $id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        $stmt->closeCursor();

        return $row ?: null;
    }

    /*
     * What a lookup with a certificate changes, from the certificate's current expiry date, Order Expiry Date (when it
     * was read), and status ($current), its status row's refreshed_issuer (null when neither an import nor a Refresh has
     * recorded one), and $today, the UTC date of the check: array('expiry_date', 'active', 'issuer' (the cleaned plain
     * issuer), 'changes' (lines for the user, translated and escaped), 'note_changes' (sentences for the certificate's
     * notes, in English), and 'held' (the order date that kept an Active certificate from becoming Expired, or '')).
     */
    public function compare($current, $code, $details, $refreshed_issuer, $today = '')
    {
        $changes = array();
        $note_changes = array();
        $expiry_date = (string) $current->expiry_date;
        $active = (int) $current->active;

        if ((string) $details['expiry_date'] !== '' && (string) $details['expiry_date'] !== $expiry_date) {

            $changes[] = sprintf(_('Expiry date changed from %1$s to %2$s.'), $this->html($expiry_date), $this->html($details['expiry_date']));
            $note_changes[] = 'Expiry date changed from ' . $expiry_date . ' to ' . $details['expiry_date'] . '.';
            $expiry_date = (string) $details['expiry_date'];

        }

        $order_date = SslOrderDate::shown($current->order_expiry_date ?? '');
        $new_active = self::newStatus($active, $code, $order_date, $today);
        $held = ($active === 1 && $code === 'expired' && $new_active === 1) ? $order_date : '';

        if ($new_active !== $active) {

            // TRANSLATORS: %1$s is the SSL certificate's status before the refresh, and %2$s is its new status.
            $changes[] = sprintf(_('Status changed from %1$s to %2$s.'), $this->html($this->statusName($active)), $this->html($this->statusName($new_active)));
            $note_changes[] = 'Status changed from ' . ($active === 1 ? 'Active' : 'Expired') . ' to ' . ($new_active === 1 ? 'Active' : 'Expired') . '.';
            $active = $new_active;

        }

        // Compared in its stored form, so a name such as "Example & Sons" isn't seen as changed every time
        $issuer = $this->lookup->cleanText((string) $details['issuer']);

        if ($refreshed_issuer !== null && $this->queue->storedText($issuer, 255) !== (string) $refreshed_issuer) {

            if ($issuer === '') {

                $changes[] = _('The certificate no longer names its issuer.');
                $note_changes[] = 'The certificate no longer names its issuer.';

            } else {

                // an issuer that already ends with a full stop (such as "Entrust, Inc.") doesn't get a second one, unless
                // the full stops are all it has
                $shown = (rtrim($issuer, '.') !== '') ? rtrim($issuer, '.') : $issuer;
                // TRANSLATORS: %s is the name of the company that issued the SSL certificate, such as Let's Encrypt.
                $changes[] = sprintf(_('The certificate is now issued by %s.'), $this->html($shown));
                $note_changes[] = 'The certificate is now issued by ' . $shown . '.';

            }

        }

        return array('expiry_date' => $expiry_date, 'active' => $active, 'issuer' => $issuer, 'changes' => $changes,
            'note_changes' => $note_changes, 'held' => $held);
    }

    /*
     * The status after a lookup: a matching certificate within its dates (ok or untrusted) makes Expired (0) Active (1),
     * and an expired one makes Active (1) Expired (0), unless the certificate's order ($order_date, its Order Expiry
     * Date, '' for none) still runs on $today (the UTC date of the check), which keeps it Active, so it stays in the
     * reminders as overdue until a reissued certificate is installed (see SslOrderDate). Pending statuses (3, 4, and 5)
     * are never changed.
     */
    public static function newStatus($active, $code, $order_date = '', $today = '')
    {
        $active = (int) $active;

        if ($active === 0 && ($code === 'ok' || $code === 'untrusted')) return 1;
        if ($active === 1 && $code === 'expired') {
            $runs = (string) $today !== '' && SslOrderDate::orderRuns(array('order_expiry_date' => (string) $order_date), $today);
            return $runs ? 1 : 0;
        }

        return $active;
    }

    // The result-only line for an expired certificate whose running order kept its status (see newStatus()), never
    // written to the certificate's notes
    public function heldNotes($order_date)
    {
        if ((string) $order_date === '') return array();

        // TRANSLATORS: %s is the date the SSL certificate's order ends, such as 2027-05-01.
        return array(sprintf(_("The certificate this site serves has expired, but its order runs until %s, so its status wasn't changed."),
            $this->html($order_date)));
    }

    // The two statuses Refresh changes between, named as on the edit page
    protected function statusName($active)
    {
        return $active === 1 ? _('Active') : _('Expired');
    }

    // The trust warning shown with the result (only there, not in the certificate's notes)
    public function trustNotes($code, $details)
    {
        if ($code === 'expired') return array(_('This certificate has expired.'));
        if ($code !== 'untrusted') return array();

        return array(($details['reason'] ?? '') === 'self_signed' ? _('This certificate is self-signed.') : _("This certificate isn't trusted."));
    }

    /*
     * The certificate's named lock, taken without waiting. Named locks are shared by every database on the server, so
     * the name includes a short hash of this database's name.
     */
    protected function getLock($ssl_id)
    {
        $stmt = $this->deeb->cnxx->prepare("SELECT GET_LOCK(:lock_name, 0)");
        $stmt->bindValue('lock_name', $this->lockName($ssl_id), \PDO::PARAM_STR);
        $stmt->execute();

        return (string) $stmt->fetchColumn() === '1';
    }

    protected function releaseLock($ssl_id)
    {
        try {

            $stmt = $this->deeb->cnxx->prepare("SELECT RELEASE_LOCK(:lock_name)");
            $stmt->bindValue('lock_name', $this->lockName($ssl_id), \PDO::PARAM_STR);
            $stmt->execute();

        } catch (\Throwable $e) {

            // the database releases the lock when the connection ends

        }
    }

    protected function lockName($ssl_id)
    {
        return 'domainmod_ssl_refresh_' . substr(md5(DB_NAME), 0, 12) . '_' . (int) $ssl_id;
    }

    protected function html($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

} //@formatter:on
