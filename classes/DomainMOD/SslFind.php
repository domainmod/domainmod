<?php
/**
 * /classes/DomainMOD/SslFind.php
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
 * The Find Missing SSL Certificates task (off by default): each run picks live domains with no live SSL certificate
 * linked, reads the certificate each one's site serves (the bare name, then its www. name), and adds any certificate
 * within its dates to the SSL Queue, bound to the domain it was found for (see SslQueue::addForDomain()). The SSL Queue
 * looks it up again and saves it with its own checks. What each domain's last check found is kept in ssl_find_status,
 * so a domain with no certificate is checked again after FIND_RECHECK_DAYS. Its tables and the queue's bound_domain_id
 * columns come with the 4.28.0 database update, so nothing here runs before then (see isReady()).
 */
class SslFind
{
    public $deeb;
    public $log;
    public $lookup;
    public $queue;
    // Whether the last run() had less time than one domain's lookups need, so it checked nothing (see tooShort())
    protected $too_short = false;

    const AVAILABLE_FROM = '4.28.0';
    const FIND_BATCH = 25;          // domains a run looks up at most (each can take two lookups)
    const FIND_CANDIDATES = 500;    // due domains read at the start of a run
    const FIND_BUDGET = 120;        // seconds a scheduled run may spend on lookups
    const FIND_RUN_NOW_BUDGET = 40; // the same for Run Now, so it can finish at least one domain
    const FIND_DOMAIN_TIME = 30;    // seconds a domain's lookups need left (two SslLookup::DEADLINE lookups)
    const FIND_NEEDS = 60;          // seconds it needs left in the request on its turn (see Scheduler::turn())
    const FIND_RECHECK_DAYS = 30;   // days before a domain with no certificate, or a failed lookup, is checked again
    const FOUND_DAYS = 7;           // days before a domain whose certificate was queued is checked again
    const HOLD = 3600;              // seconds a domain waits after a lookup was put off
    const WAIT_HOLD = 86400;        // seconds a domain waits while its host is in the SSL Queue, or the queue is full
    const PREVIOUS_TASK_TIME = 10;  // seconds allowed for the task before it to finish (see fitsTimeLimit())

    const TASK_NAME = 'Find Missing SSL Certificates';
    const TASK_DESCRIPTION = 'Looks up the sites of live domains that have no live SSL certificate in DomainMOD and adds any certificate it finds through the SSL Queue, a few domains at a time.';

    // The columns of ssl_find_status
    const STATUS_COLUMNS = array('domain_id', 'last_check', 'next_due', 'hold_until', 'last_result', 'revision');
    const UNSET_TIME = '1970-01-01 00:00:00';

    // The flag cron.php keeps while it leaves the task out for PHP's time limit (see noteTimeLimit())
    const TIME_LIMIT_FLAG = 'ssl-find-time-limit';

    // What isReady() and statusAvailable() worked out, by connection, so each is checked once per request
    protected static $ready = array();
    protected static $status_available = array();

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->log = new Log('class.sslfind');
        $this->lookup = new SslLookup();
        $this->queue = new SslQueue();
    }

    /*
     * Whether the database has the task's table and the queue's bound_domain_id columns: version AVAILABLE_FROM or
     * later, and every column of ssl_find_status, ssl_queue.bound_domain_id, and ssl_queue_history.bound_domain_id, so a
     * partial restore that wrote older settings over surviving tables isn't taken for one that has them
     */
    public static function statusAvailable($pdo = null)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_object($pdo)) return false;

        $key = spl_object_id($pdo);
        if (isset(self::$status_available[$key])) return self::$status_available[$key];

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
                      AND ((`TABLE_NAME` = 'ssl_find_status'
                          AND `COLUMN_NAME` IN ('" . implode("', '", self::STATUS_COLUMNS) . "'))
                        OR (`TABLE_NAME` IN ('ssl_queue', 'ssl_queue_history') AND `COLUMN_NAME` = 'bound_domain_id'))")->fetchColumn();
                $available = $columns === count(self::STATUS_COLUMNS) + 2;
            }

        } catch (\Throwable $e) {

            $available = false;

        }

        return self::$status_available[$key] = $available;
    }

    /*
     * What stops the task running, once its tables are there: '' when nothing does, queue_off while SSL Queue Processing
     * is off (it's the task that saves what this one finds), no_choices when SslQueue::taskChoices() has nothing to use,
     * or error when the database can't be read as expected
     */
    protected static function blocker(\PDO $pdo)
    {
        try {
            $queue_active = $pdo->query("
                SELECT active
                FROM scheduler
                WHERE slug = 'ssl-queue'
                LIMIT 1")->fetchColumn();
            if ((string) $queue_active !== '1') return 'queue_off';
            if ((new SslQueue())->taskChoices() === null) return 'no_choices';
        } catch (\Throwable $e) {
            return 'error';
        }

        return '';
    }

    /*
     * Why the task can't run, for its Task Scheduler row, Enable, Enable All, and Run Now, or '' when it can (and before
     * the database update, since the task's row isn't there then). Translated and escaped, with links to the pages to
     * add what's missing.
     */
    public static function notReadyReason($pdo = null)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            return '';
        }
        if (!self::statusAvailable($pdo)) return '';

        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };

        switch (self::blocker($pdo)) {

            case 'queue_off':
                return $esc(_('Turn on SSL Queue Processing first, since it adds the certificates this task finds.'));

            case 'no_choices':
                $links = array();
                foreach (array('ssl-types.php', 'account-owners.php', 'categories.php', 'ip-addresses.php') as $page) {
                    $links[] = '<a href="' . $esc(WEB_ROOT . '/assets/' . $page) . '">';
                    $links[] = '</a>';
                }
                // TRANSLATORS: %1$s and %2$s, %3$s and %4$s, %5$s and %6$s, and %7$s and %8$s are the start and end of the
                // links to the SSL Types, Owners, Categories, and IP Addresses pages.
                return vsprintf($esc(_('Add an %1$sSSL certificate type%2$s, %3$sowner%4$s, %5$scategory%6$s, and %7$sIP address%8$s first.')), $links);

            case 'error':
                return $esc(_("Find Missing SSL Certificates couldn't check whether it can run. Please try again."));

        }

        return '';
    }

    /*
     * Whether the task can run: its tables are there (statusAvailable()), and nothing stops it (blocker()). Worked out
     * once per request and connection. Its Enable action, Enable All, Run Now, the turns, and cron.php all ask it, so an
     * enabled row that later loses a prerequisite neither runs nor reserves time.
     */
    public static function isReady($pdo = null)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_object($pdo)) return false;

        $key = spl_object_id($pdo);
        if (isset(self::$ready[$key])) return self::$ready[$key];

        return self::$ready[$key] = self::statusAvailable($pdo) && self::blocker($pdo) === '';
    }

    /*
     * Whether the task is on and able to run, so the Domain Queue's SSL switch can say the task also looks for the
     * imported domains' certificates (Greg's choice, 2026-11-27). It follows cron.php: the row is active ('1'), the
     * task is ready, and cron.php didn't last leave it out for PHP's time limit (the cron request's own limit, not
     * this page's). False when its row is off, missing, or can't be read.
     */
    public static function isOn($pdo = null)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
            $stmt = $pdo->prepare("
                SELECT active
                FROM scheduler
                WHERE slug = 'ssl-find'");
            $stmt->execute();
            $active = $stmt->fetchColumn();
            $stmt->closeCursor();
        } catch (\Throwable $e) {
            return false;
        }
        return $active !== false && (string) $active === '1' && self::isReady($pdo) && !self::timeLimitNoted();
    }

    // Forgets what isReady() and statusAvailable() worked out (after the database update or a restore, and for tests)
    public static function resetReady()
    {
        self::$ready = array();
        self::$status_available = array();
    }

    /*
     * Whether PHP's time limit leaves room for a domain's lookups after the run's own reserve, the way budget() works it
     * out (a quarter of what's left, at most a minute, kept for the rest of the run), with PREVIOUS_TASK_TIME allowed
     * for the task before it to finish. A request with no limit always fits.
     */
    public static function fitsTimeLimit($max_execution_time = null)
    {
        $limit = $max_execution_time === null ? (int) ini_get('max_execution_time') : (int) $max_execution_time;
        if ($limit <= 0) return true;

        return $limit - min(60, $limit / 4) - self::PREVIOUS_TASK_TIME >= self::FIND_DOMAIN_TIME;
    }

    // The time limit note's flag file
    protected static function flagPath()
    {
        return DIR_TEMP . '/' . self::TIME_LIMIT_FLAG;
    }

    /*
     * Records whether cron.php left the task out for PHP's time limit ($left_out) or ran it: only the cron request
     * holding the task's lock calls this, so an overlapping request never touches it, and a web server's shorter limit
     * never sets the note while cron runs with none
     */
    public static function noteTimeLimit($left_out)
    {
        $path = self::flagPath();
        if ($left_out) {
            if (!file_exists($path)) @touch($path);
        } elseif (file_exists($path)) {
            @unlink($path);
        }
    }

    // Whether cron.php last left the task out for PHP's time limit (its Task Scheduler row then says so)
    public static function timeLimitNoted()
    {
        return file_exists(self::flagPath());
    }

    /*
     * The run's time for lookups: FIND_BUDGET (FIND_RUN_NOW_BUDGET for Run Now), cut down by max_execution_time and by
     * another task's turn, as SslRefresh::budget() does
     */
    public function budget($started, $run_now = false)
    {
        $budget = $run_now ? self::FIND_RUN_NOW_BUDGET : self::FIND_BUDGET;
        $max_execution_time = (int) ini_get('max_execution_time');

        if ($max_execution_time > 0) {

            $remaining = $max_execution_time - ($started - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $started));
            $budget = min($budget, max(0, $remaining - min(60, $remaining / 4)));
            if (!$run_now) $budget = min($budget, max(0, $remaining - Scheduler::reserveFor('ssl-find')));

        }

        return $budget;
    }

    /*
     * The due domains, as ids: live ones (not Expired or Sold) with no live certificate linked (the Domains list's "No
     * Live Certificate"), with no row yet, or whose hold and next check have both passed. Never-checked domains first,
     * then the longest since their last check.
     */
    public static function candidates(\PDO $pdo, $limit)
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare("
            SELECT d.id
            FROM domains AS d
            LEFT JOIN ssl_find_status AS f ON f.domain_id = d.id
            WHERE d.active NOT IN ('0', '10')
              AND NOT EXISTS (
                SELECT 1
                FROM ssl_certs AS c
                WHERE c.domain_id = d.id
                  AND c.active IN " . SslList::LIVE_STATUSES . ")
              AND (f.domain_id IS NULL
                OR (f.hold_until <= :now_hold
                    AND f.next_due <= :now_due))
            ORDER BY IFNULL(f.last_check, '1970-01-01 00:00:00'), d.id
            LIMIT " . (int) $limit);
        $stmt->bindValue('now_hold', $now, \PDO::PARAM_STR);
        $stmt->bindValue('now_due', $now, \PDO::PARAM_STR);
        $stmt->execute();
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $stmt->closeCursor();

        return $ids;
    }

    // Whether a scheduled run would have work (for the turns, see Scheduler::turn()): false, without a query, when the
    // task isn't ready or PHP's time limit leaves no room for it
    public static function reserveNeeded(\PDO $pdo)
    {
        if (!self::isReady($pdo) || !self::fitsTimeLimit()) return false;
        return (bool) self::candidates($pdo, 1);
    }

    /*
     * The task's run (cron.php, and Run Now with $run_now): up to FIND_BATCH domains, each started only with
     * FIND_DOMAIN_TIME left of the run's budget, so its www. name is never squeezed out. Returns the run's counts:
     * checked (domains looked up), found (certificates queued), and held (put off).
     */
    public function run($run_now = false)
    {
        $summary = array('checked' => 0, 'found' => 0, 'held' => 0);
        $this->too_short = false;
        $pdo = $this->deeb->cnxx;
        // Checked afresh rather than through isReady()'s cached answer, since SSL Queue Processing may have been
        // turned off since this request first asked (such as while cron ran an earlier task)
        if (!self::statusAvailable($pdo) || self::blocker($pdo) !== '') return $summary;

        $choices = $this->queue->taskChoices();
        if ($choices === null) return $summary;

        $started = microtime(true);
        $budget = $this->budget($started, $run_now);
        $this->too_short = $budget < self::FIND_DOMAIN_TIME;
        if ($this->too_short) return $summary;

        return $this->findEach(self::candidates($pdo, self::FIND_CANDIDATES), $started + $budget, $choices, $summary);
    }

    // Whether the last run() was left less time than one domain's lookups need by PHP's time limit, so it checked
    // nothing (Run Now says so, rather than reporting a run)
    public function tooShort()
    {
        return $this->too_short;
    }

    // run()'s work over the candidates read at its start, until the batch cap or the deadline
    protected function findEach(array $domain_ids, $deadline, array $choices, array $summary)
    {
        foreach ($domain_ids as $domain_id) {

            if ($summary['checked'] >= self::FIND_BATCH) break;
            if ($deadline - microtime(true) < self::FIND_DOMAIN_TIME) {
                // Out of time before the first domain (the candidate query took the margin) is the same as starting
                // with too little time
                if ($summary['checked'] === 0 && $summary['held'] === 0) $this->too_short = true;
                break;
            }

            // read again, so a domain that got a certificate, was marked Expired or Sold, or was checked meanwhile isn't
            $domain = $this->readDomain($domain_id);
            if (!$domain) continue;
            $status = $this->readStatus($domain_id);
            if ($status !== null && (strtotime($status['hold_until'] . ' UTC') > time() || strtotime($status['next_due'] . ' UTC') > time())) continue;
            $revision = $status === null ? 0 : (int) $status['revision'];

            $host = Domain::normalize((string) $domain->domain);
            $www = Domain::normalize('www.' . $host);

            // A host already waiting in the queue holds the domain for a day, so a slow queue can't take every batch
            if ($this->hostWaiting(array($host, $www))) {
                $this->writeStatus($domain_id, $revision, array('hold_until' => self::stamp(time() + self::WAIT_HOLD)), false);
                $summary['held']++;
                continue;
            }

            // A name too long to store isn't read, and is checked again after FIND_RECHECK_DAYS
            if ($host === '' || mb_strlen($host) > SslQueue::MAX_NAME_LENGTH) {
                $this->writeStatus($domain_id, $revision, $this->checked('name_too_long', self::FIND_RECHECK_DAYS), true);
                $summary['checked']++;
                continue;
            }

            // The reads above take time too, so a domain that would no longer get both of its lookups ends the run here,
            // with nothing recorded for it, rather than being marked as checked without its www. name
            if ($deadline - microtime(true) < self::FIND_DOMAIN_TIME) {
                if ($summary['checked'] === 0 && $summary['held'] === 0) $this->too_short = true;
                break;
            }

            $summary['checked']++;
            $outcome = $this->lookUp($host, mb_strlen($www) <= SslQueue::MAX_NAME_LENGTH ? $www : '', $deadline);

            if ($outcome[0] === 'hold') {
                $this->writeStatus($domain_id, $revision, array('hold_until' => self::stamp(time() + self::HOLD)), false);
                $summary['held']++;
                continue;
            }

            if ($outcome[0] === 'found') {

                $columns = $this->checked('found', self::FOUND_DAYS);
                $result = $this->queue->addForDomain($outcome[1], (int) $domain->id, (string) $domain->domain, $choices,
                    function (\PDO $pdo) use ($domain_id, $revision, $columns) {
                        $this->writeStatus($domain_id, $revision, $columns, true, $pdo);
                    });

                if ($result === 'added') {
                    $summary['found']++;
                } elseif ($result !== 'failed' && $result !== 'gone') {
                    // the queue was full, or the host was queued meanwhile
                    $this->writeStatus($domain_id, $revision, array('hold_until' => self::stamp(time() + self::WAIT_HOLD)), false);
                    $summary['held']++;
                }
                continue;

            }

            $this->writeStatus($domain_id, $revision, $this->checked($outcome[1], self::FIND_RECHECK_DAYS), true);

        }

        return $summary;
    }

    /*
     * The lookup rule: the bare name first. A certificate within its dates (ok or untrusted) is queued under it. A lookup
     * put off (by the pacing between connections to one address) holds the domain. Otherwise its www. name ($www, '' when
     * it wouldn't fit) is read when enough of the run's time is left. Returns array('found', host), array('hold'), or
     * array('none', result): expired when either name served an expired certificate, or else the bare name's code.
     */
    protected function lookUp($host, $www, $deadline)
    {
        list($code) = $this->lookup->fetch($host, min($deadline, microtime(true) + SslLookup::DEADLINE), false);
        if ($code === 'ok' || $code === 'untrusted') return array('found', $host);
        if ($code === 'deferred') return array('hold');

        $result = $code === 'expired' ? 'expired' : $code;
        if ($www === '') return array('none', $result);

        if ($deadline - microtime(true) < SslLookup::MIN_LOOKUP_TIME) return array('hold');

        list($www_code) = $this->lookup->fetch($www, min($deadline, microtime(true) + SslLookup::DEADLINE), false);
        if ($www_code === 'ok' || $www_code === 'untrusted') return array('found', $www);
        if ($www_code === 'deferred') return array('hold');

        return array('none', $www_code === 'expired' ? 'expired' : $result);
    }

    // The columns a finished check writes: its result, and its next check $days after now (a certificate queued, none,
    // or a failure)
    protected function checked($result, $days)
    {
        return array('last_check' => self::stamp(time()), 'next_due' => self::stamp(time() + $days * 86400),
            'hold_until' => self::UNSET_TIME, 'last_result' => (string) $result);
    }

    public static function stamp($time)
    {
        return gmdate('Y-m-d H:i:s', (int) $time);
    }

    // The domain, when it's still live and has no live certificate, or null
    protected function readDomain($domain_id)
    {
        $stmt = $this->deeb->cnxx->prepare("
            SELECT d.id, d.domain
            FROM domains AS d
            WHERE d.id = :domain_id
              AND d.active NOT IN ('0', '10')
              AND NOT EXISTS (
                SELECT 1
                FROM ssl_certs AS c
                WHERE c.domain_id = d.id
                  AND c.active IN " . SslList::LIVE_STATUSES . ")");
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        $stmt->closeCursor();

        return $row ?: null;
    }

    // The domain's row as column => value, or null when it has none
    public function readStatus($domain_id)
    {
        $stmt = $this->deeb->cnxx->prepare("
            SELECT " . implode(', ', self::STATUS_COLUMNS) . "
            FROM ssl_find_status
            WHERE domain_id = :domain_id");
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $row ?: null;
    }

    // Whether any of $hosts has an unfinished row in the SSL Queue
    protected function hostWaiting(array $hosts)
    {
        $hosts = array_values(array_filter($hosts, 'strlen'));
        if (!$hosts) return false;

        $stmt = $this->deeb->cnxx->prepare("
            SELECT id
            FROM ssl_queue
            WHERE host IN (" . implode(', ', array_fill(0, count($hosts), '?')) . ")
              AND finished = '0'
            LIMIT 1");
        $stmt->execute($hosts);
        $found = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $found !== false;
    }

    /*
     * Writes a domain's row in one statement, only while its revision is still the one read before the lookup
     * ($revision, 0 for no row), and only for a domain that still exists. $bump is whether it adds one to the revision
     * (a hold doesn't). $pdo is the connection of the caller's transaction, when it's in one (the queue's add).
     */
    protected function writeStatus($domain_id, $revision, array $columns, $bump, $pdo = null)
    {
        $pdo = $pdo ?? $this->deeb->cnxx;
        $insert = array_merge(array('last_check' => self::UNSET_TIME, 'next_due' => self::UNSET_TIME,
            'hold_until' => self::UNSET_TIME, 'last_result' => ''), $columns);
        $updates = array();
        foreach (array_keys($columns) as $column) {
            $updates[] = $column . ' = IF(revision = :g' . count($updates) . '_revision, :u_' . $column . ', ' . $column . ')';
        }
        $updates[] = 'revision = IF(revision = :g' . count($updates) . '_revision, revision + ' . ($bump ? 1 : 0) . ', revision)';

        try {

            $stmt = $pdo->prepare("
                INSERT INTO ssl_find_status
                (domain_id, " . implode(', ', array_keys($insert)) . ", revision)
                SELECT d.id, " . implode(', ', array_map(function ($column) {
                    return ':i_' . $column;
                }, array_keys($insert))) . ", " . ($bump ? 1 : 0) . "
                FROM domains AS d
                WHERE d.id = :domain_id
                  AND NOT EXISTS (
                    SELECT 1
                    FROM ssl_find_status AS f
                    WHERE f.domain_id = d.id
                      AND f.revision <> :revision)
                ON DUPLICATE KEY UPDATE " . implode(', ', $updates));
            foreach ($insert as $column => $value) $stmt->bindValue('i_' . $column, $value, \PDO::PARAM_STR);
            foreach ($columns as $column => $value) $stmt->bindValue('u_' . $column, $value, \PDO::PARAM_STR);
            $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
            $stmt->bindValue('revision', (int) $revision, \PDO::PARAM_INT);
            for ($i = 0; $i < count($updates); $i++) $stmt->bindValue('g' . $i . '_revision', (int) $revision, \PDO::PARAM_INT);
            $stmt->execute();

        } catch (\Throwable $e) {

            // inside the queue's add, the add is rolled back with it
            if ($pdo->inTransaction()) throw $e;
            try {
                $this->log->warning('Unable to save a domain\'s Find Missing SSL Certificates schedule', array('Domain ID' => (string) $domain_id,
                    'Error' => get_class($e)));
            } catch (\Throwable $log_error) {
            }

        }
    }

    /*
     * When the task will next have a domain due, for Run Now when nothing was: false while one is due already, before
     * the database update, or when the database can't be read, null when no domain will ever be due (none is live
     * without a live certificate), and otherwise the earliest time a domain's hold and next check have both passed
     */
    public static function nextDue(\PDO $pdo)
    {
        if (!self::statusAvailable($pdo)) return false;

        try {

            if (self::candidates($pdo, 1)) return false;

            $next = $pdo->query("
                SELECT MIN(GREATEST(f.next_due, f.hold_until))
                FROM domains AS d
                JOIN ssl_find_status AS f ON f.domain_id = d.id
                WHERE d.active NOT IN ('0', '10')
                  AND NOT EXISTS (
                    SELECT 1
                    FROM ssl_certs AS c
                    WHERE c.domain_id = d.id
                      AND c.active IN " . SslList::LIVE_STATUSES . ")")->fetchColumn();

        } catch (\Throwable $e) {

            return false;

        }

        if ($next === null || $next === false) return null;
        return max(time(), (int) strtotime($next . ' UTC'));
    }

    // Run Now's message when no domain was due (see DomainRefresh::nothingDueMessage())
    public static function nothingDueMessage($next_due, $task, Scheduler $schedule)
    {
        $first = htmlspecialchars(_('No domains are due to be checked for a missing SSL certificate.'), ENT_QUOTES, 'UTF-8') . '<BR>';
        $rest = DomainRefresh::nothingDueMessage($next_due, $task, $schedule);
        $own = htmlspecialchars(_('No domains are due to be checked.'), ENT_QUOTES, 'UTF-8') . '<BR>';
        return $first . (strpos($rest, $own) === 0 ? substr($rest, strlen($own)) : $rest);
    }

    // The task's table, as install/go.php and the database update create it (and the restore's clean-up, when missing)
    public static function tableSql()
    {
        return "
        CREATE TABLE IF NOT EXISTS `ssl_find_status` (
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `last_check` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `next_due` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `hold_until` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_result` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY  (`domain_id`),
            KEY `next_due` (`next_due`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
    }

    // Deletes the rows of domains being deleted, inside the caller's transaction (before the update, nothing is done)
    public static function deleteStatus(\PDO $pdo, $domain_ids)
    {
        $domain_ids = array_values(array_map('intval', (array) $domain_ids));
        if (!$domain_ids || !self::statusAvailable($pdo)) return;

        $stmt = $pdo->prepare("
            DELETE FROM ssl_find_status
            WHERE domain_id IN (" . implode(', ', array_fill(0, count($domain_ids), '?')) . ")");
        $stmt->execute($domain_ids);
    }

    // Deletes rows whose domain is gone (the daily cleanup)
    public static function deleteOrphanStatus(\PDO $pdo)
    {
        if (!self::statusAvailable($pdo)) return;

        $pdo->exec("
            DELETE f
            FROM ssl_find_status AS f
            LEFT JOIN domains AS d ON d.id = f.domain_id
            WHERE d.id IS NULL");
    }

} //@formatter:on
