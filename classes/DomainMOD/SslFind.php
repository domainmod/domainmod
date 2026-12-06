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
 * columns come with the 5.0.0 database update, so nothing here runs before then (see isReady()).
 */
class SslFind
{
    public $deeb;
    public $log;
    public $lookup;
    public $queue;
    // Whether the last run() had less time than one domain's lookups need, so it checked nothing (see tooShort())
    protected $too_short = false;
    // How many of the last run()'s checked items were subdomains (see checkedSubdomains())
    protected $checked_subdomains = 0;
    // The time a domain's lookups need left in the last run(): FIND_SHORT_DOMAIN_TIME for Run Now, otherwise
    // FIND_DOMAIN_TIME
    protected $domain_time = self::FIND_DOMAIN_TIME;
    // The time the last run()'s due work needs, for Run Now's message when it was too short (see tooShortMessage()):
    // a subdomain's when only subdomains were due, otherwise a domain's
    protected $due_time = self::FIND_DOMAIN_TIME;
    // Set by Run Now (run.php) when its run was too short, so the row it sends back leaves out cron.php's time limit
    // note, and Run Now shows one time limit message (see Scheduler::taskRow())
    public static $run_now_too_short = false;

    const AVAILABLE_FROM = '5.0.0';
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
    const FIND_SUBDOMAIN_TIME = 15; // seconds a subdomain's lookup needs left (one SslLookup::DEADLINE lookup)
    const FIND_HANDOVER = 0.5;      // seconds allowed for the clock checks around each of Run Now's shorter lookups
    // Seconds a domain's lookups need left in Run Now: two SslLookup::MIN_LOOKUP_TIME lookups, each with FIND_HANDOVER
    // (2 * (10 + 0.5)), so a request with PHP's default 30-second limit can still check one (see lookUpShort())
    const FIND_SHORT_DOMAIN_TIME = 21;
    const RUN_NOW_START_TIME = 1;   // seconds Run Now allows for the request's start and the candidate queries

    // The file where cron.php records its own time limit on each run, for the warning when the task is turned on (see
    // noteCronTimeLimit())
    const CRON_LIMIT_FILE = 'ssl-find-cron-limit';

    // The file that says which group (d for domains, s for subdomains) started the last run, so the next starts with
    // the other (see run())
    const LAST_GROUP_FILE = 'ssl-find-last-group';

    const TASK_NAME = 'Find Missing SSL Certificates';
    const TASK_DESCRIPTION = 'Looks up the sites of live domains and subdomains that have no live SSL certificate in DomainMOD and adds any certificate it finds through the SSL Queue, a few at a time.';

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
     * partial restore that wrote older settings over surviving tables isn't taken for one that has them. Only an answer
     * its queries gave is kept for the connection: a query that fails answers false without keeping it, or, with $strict
     * (the Task Scheduler's checks, see TaskRunner), throws, so a database error isn't taken for a missing table.
     */
    public static function statusAvailable($pdo = null, $strict = false)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            if ($strict) throw $e;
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

            if ($strict) throw $e;
            return false;

        }

        return self::$status_available[$key] = $available;
    }

    /*
     * What stops the task running, once its tables are there: '' when nothing does, queue_off while SSL Queue Processing
     * is off (it's the task that saves what this one finds), no_choices when SslQueue::taskChoices() has nothing to use,
     * or error when the database can't be read as expected (with $strict, the error is thrown instead, see
     * statusAvailable())
     */
    protected static function blocker(\PDO $pdo, $strict = false)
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
            if ($strict) throw $e;
            return 'error';
        }

        return '';
    }

    /*
     * Why the task can't run, for its Task Scheduler row, Enable, Enable All, and Run Now, or '' when it can (and before
     * the database update, since the task's row isn't there then). Translated and escaped, with links to the pages to
     * add what's missing. With $strict (Run Now, see ScheduledTask::runNowRefusal()), a query that fails is thrown rather
     * than answered (see statusAvailable()).
     */
    public static function notReadyReason($pdo = null, $strict = false)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return '';
        }
        if (!self::statusAvailable($pdo, $strict)) return '';

        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };

        switch (self::blocker($pdo, $strict)) {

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
     * enabled row that later loses a prerequisite neither runs nor reserves time. Only an answer its queries gave is kept:
     * a query that fails answers false without keeping it, or, with $strict (the Task Scheduler's checks), throws.
     */
    public static function isReady($pdo = null, $strict = false)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }
        if (!is_object($pdo)) return false;

        $key = spl_object_id($pdo);
        if (isset(self::$ready[$key])) return self::$ready[$key];

        try {
            $ready = self::statusAvailable($pdo, true) && self::blocker($pdo, true) === '';
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }

        return self::$ready[$key] = $ready;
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
    public static function fitsTimeLimit($max_execution_time = null, $needs = self::FIND_DOMAIN_TIME)
    {
        $limit = $max_execution_time === null ? (int) ini_get('max_execution_time') : (int) $max_execution_time;
        if ($limit <= 0) return true;

        return $limit - min(60, $limit / 4) - self::PREVIOUS_TASK_TIME >= $needs;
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

    // The smallest time limit, in whole seconds, that fitsTimeLimit() accepts for $needs (54 for a domain, 34 for a
    // subdomain), so the messages' figures come from the rule itself
    public static function minimumTimeLimit($needs)
    {
        $limit = 1;
        while (!self::fitsTimeLimit($limit, $needs)) $limit++;
        return $limit;
    }

    /*
     * The smallest time limit, in whole seconds, that leaves Run Now $needs after budget()'s reserve and
     * RUN_NOW_START_TIME (30 for a domain's FIND_SHORT_DOMAIN_TIME, 22 for a subdomain's FIND_SUBDOMAIN_TIME)
     */
    public static function minimumRunNowLimit($needs)
    {
        $limit = 1;
        while ($limit - min(60, $limit / 4) < $needs + self::RUN_NOW_START_TIME) $limit++;
        return $limit;
    }

    // The task's row's note while cron.php's flag is set (see noteTimeLimit()), with a domain's figure, since the flag
    // doesn't say which work ran short. Translated, not escaped.
    public static function timeLimitNote()
    {
        $seconds = self::minimumTimeLimit(self::FIND_DOMAIN_TIME);
        return sprintf(ngettext("PHP's time limit (max_execution_time) was too short for this task's last run from cron.php. It runs reliably with a limit of at least %s second, or when cron.php runs from the command line, where PHP has no time limit by default.",
            "PHP's time limit (max_execution_time) was too short for this task's last run from cron.php. It runs reliably with a limit of at least %s seconds, or when cron.php runs from the command line, where PHP has no time limit by default.",
            $seconds), number_format($seconds));
    }

    // The cron time limit record's file
    protected static function cronLimitPath()
    {
        return DIR_TEMP . '/' . self::CRON_LIMIT_FILE;
    }

    /*
     * Records cron.php's own time limit (max_execution_time, 0 for none) on each of its runs, so turning the task on can
     * warn when cron.php couldn't run it reliably (see timeLimitWarning()). A web request can't know cron's limit, since
     * a command-line cron has none. Written to a temporary file (0664, since the web server and cron can run as
     * different users) and renamed into place, as RestoreGeneration::writeFile() does, so a reader never sees half a
     * value, and a link left at the record's name is replaced rather than followed.
     */
    public static function noteCronTimeLimit($max_execution_time = null)
    {
        $path = self::cronLimitPath();
        $value = (string) max(0, $max_execution_time === null ? (int) ini_get('max_execution_time') : (int) $max_execution_time);
        // A record that can't be written (even with a file function disabled, or no randomness) is left out, and never
        // stops cron.php's tasks
        try {
            $temp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (@file_put_contents($temp, $value) !== strlen($value)) {
                @unlink($temp);
                return;
            }
            @chmod($temp, 0664);
            if (!@rename($temp, $path)) @unlink($temp);
        } catch (\Throwable $e) {
            try {
                if (isset($temp)) @unlink($temp);
            } catch (\Throwable $unlink_error) {
            }
        }
    }

    // cron.php's recorded time limit, or null when there's no record, it can't be read, or it's older than
    // Scheduler::CRON_STALE_SECONDS (a record that can no longer be written, or one left from an old setup)
    public static function cronTimeLimit()
    {
        $path = self::cronLimitPath();
        clearstatcache(true, $path);
        $written = @filemtime($path);
        if ($written === false || time() - $written > Scheduler::CRON_STALE_SECONDS) return null;
        $value = @file_get_contents($path);
        if (!is_string($value) || !ctype_digit($value)) return null;
        return (int) $value;
    }

    /*
     * The warning when the task is turned on (Enable, and Enable All), or '': cron.php's recorded time limit is too
     * short for the work that's due (a subdomain's FIND_SUBDOMAIN_TIME when only subdomains are due, otherwise a
     * domain's FIND_DOMAIN_TIME, see dueWorkTime()). '' while cron.php's flag is set (the row's note says it then),
     * with no fresh record or no limit, when the limit fits, or when the database can't be read, so the warning never
     * stops the task being turned on. Translated, not escaped.
     */
    public static function timeLimitWarning($pdo = null)
    {
        if (self::timeLimitNoted()) return '';
        $limit = self::cronTimeLimit();
        if ($limit === null || self::fitsTimeLimit($limit)) return '';

        try {
            $needs = self::dueWorkTime($pdo ?? Database::getInstance()->cnxx);
        } catch (\Throwable $e) {
            return '';
        }
        if (self::fitsTimeLimit($limit, $needs)) return '';

        $seconds = self::minimumTimeLimit($needs);
        return sprintf(ngettext('The last run of cron.php had a time limit (max_execution_time) too short for Find Missing SSL Certificates to run reliably. It needs a limit of at least %s second, or a cron job that runs cron.php from the command line, where PHP has no time limit by default.',
            'The last run of cron.php had a time limit (max_execution_time) too short for Find Missing SSL Certificates to run reliably. It needs a limit of at least %s seconds, or a cron job that runs cron.php from the command line, where PHP has no time limit by default.',
            $seconds), number_format($seconds));
    }

    /*
     * The run's time for lookups: FIND_BUDGET (FIND_RUN_NOW_BUDGET for Run Now), cut down by max_execution_time (this
     * request's, unless $max_execution_time is given) and by another task's turn, as SslRefresh::budget() does
     */
    public function budget($started, $run_now = false, $max_execution_time = null)
    {
        $budget = $run_now ? self::FIND_RUN_NOW_BUDGET : self::FIND_BUDGET;
        $max_execution_time = $max_execution_time === null ? (int) ini_get('max_execution_time') : (int) $max_execution_time;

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

    /*
     * Whether PHP's time limit leaves room for the work that's due: a domain's FIND_DOMAIN_TIME when domains are due,
     * and a subdomain's FIND_SUBDOMAIN_TIME when only subdomains are (or nothing is, with the domain time). For the
     * scheduler's turns and cron.php's time-limit note. A query that fails answers false, as a limit that's too short
     * does, or, with $strict (the Task Scheduler's checks, see SslFindTask), is thrown.
     */
    public static function fitsDueWork(\PDO $pdo, $strict = false)
    {
        if (self::fitsTimeLimit()) return true;
        try {
            return self::fitsTimeLimit(null, self::dueWorkTime($pdo, $strict));
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }
    }

    // The time the due work needs (see fitsDueWork()): a subdomain's FIND_SUBDOMAIN_TIME when only subdomains are due,
    // otherwise a domain's FIND_DOMAIN_TIME, including when nothing is due yet, since new domains become due
    protected static function dueWorkTime(\PDO $pdo, $strict = false)
    {
        return !self::candidates($pdo, 1) && self::subdomainCandidates($pdo, 1, $strict) ? self::FIND_SUBDOMAIN_TIME : self::FIND_DOMAIN_TIME;
    }

    // Whether a scheduled run would have work (for the turns, see Scheduler::turn()): false, without a query, when the
    // task isn't ready or PHP's time limit leaves no room for it. With $strict (the turns), a failing readiness query
    // is thrown rather than taken for a task that isn't ready.
    public static function reserveNeeded(\PDO $pdo, $strict = false)
    {
        if (!self::isReady($pdo, $strict)) return false;
        // A domain's lookups need FIND_DOMAIN_TIME, and with only subdomains due, a subdomain's shorter FIND_SUBDOMAIN_TIME
        if (self::candidates($pdo, 1)) return self::fitsTimeLimit();
        return self::subdomainCandidates($pdo, 1, $strict) && self::fitsTimeLimit(null, self::FIND_SUBDOMAIN_TIME);
    }

    /*
     * The due subdomains (from the 5.0.0 update's subdomains, see Subdomains), as ids: live ones under a live parent
     * (not Expired or Sold), with no live certificate linked to the subdomain itself, with no row yet in
     * ssl_find_subdomain_status, or whose hold and next check have both passed. Never-checked ones first, then the longest
     * since their last check. An empty list before the update. $strict is passed to Subdomains::isAvailable().
     */
    public static function subdomainCandidates(\PDO $pdo, $limit, $strict = false)
    {
        if (!Subdomains::isAvailable($pdo, $strict)) return array();
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare("
            SELECT s.id
            FROM subdomains AS s
            LEFT JOIN ssl_find_subdomain_status AS f ON f.subdomain_id = s.id
            WHERE s.active = '1'
              AND EXISTS (SELECT 1 FROM domains AS d WHERE d.id = s.domain_id AND d.active NOT IN ('0', '10'))
              AND NOT EXISTS (
                SELECT 1
                FROM ssl_certs AS c
                WHERE c.subdomain_id = s.id
                  AND c.active IN " . SslList::LIVE_STATUSES . ")
              AND (f.subdomain_id IS NULL
                OR (f.hold_until <= :now_hold
                    AND f.next_due <= :now_due))
            ORDER BY IFNULL(f.last_check, '1970-01-01 00:00:00'), s.id
            LIMIT " . (int) $limit);
        $stmt->bindValue('now_hold', $now, \PDO::PARAM_STR);
        $stmt->bindValue('now_due', $now, \PDO::PARAM_STR);
        $stmt->execute();
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $stmt->closeCursor();
        return $ids;
    }

    /*
     * The run's order: domains and subdomains taken in turn, starting with $first ('d' or 's'), up to half of FIND_BATCH
     * each, with either side using what the other leaves. Returns a list of array(group, id).
     */
    public static function interleave(array $domain_ids, array $subdomain_ids, $first)
    {
        $half = (int) ceil(self::FIND_BATCH / 2);
        $take_domains = min(count($domain_ids), max($half, self::FIND_BATCH - min(count($subdomain_ids), $half)));
        $take_subdomains = min(count($subdomain_ids), self::FIND_BATCH - $take_domains);
        $groups = array('d' => array_slice($domain_ids, 0, $take_domains), 's' => array_slice($subdomain_ids, 0, $take_subdomains));
        $order = $first === 's' ? array('s', 'd') : array('d', 's');
        $items = array();
        while ($groups['d'] || $groups['s']) {
            foreach ($order as $group) {
                if ($groups[$group]) $items[] = array($group, array_shift($groups[$group]));
            }
        }
        return $items;
    }

    // The group that should start this run: the one that didn't start the last (domains when none is recorded)
    protected static function firstGroup()
    {
        $last = @file_get_contents(DIR_TEMP . '/' . self::LAST_GROUP_FILE);
        return $last === 'd' ? 's' : 'd';
    }

    // Records the group that started a run, in a file the web server and cron can both replace (0664, and one another
    // user wrote that can't be written is replaced)
    protected static function noteFirstGroup($group)
    {
        $path = DIR_TEMP . '/' . self::LAST_GROUP_FILE;
        $value = $group === 's' ? 's' : 'd';
        if (@file_put_contents($path, $value) === false) {
            @unlink($path);
            if (@file_put_contents($path, $value) === false) return;
        }
        @chmod($path, 0664);
    }

    /*
     * The task's run (cron.php, and Run Now with $run_now): up to FIND_BATCH domains and subdomains, each domain started
     * only with a domain's time left of the run's budget (FIND_DOMAIN_TIME, or Run Now's FIND_SHORT_DOMAIN_TIME, see
     * lookUpShort()), so its www. name has time too (a lookup that leaves too little for it holds the domain). Returns
     * the run's counts: checked (domains and subdomains checked, a name too long to look up included), found
     * (certificates queued), and held (put off).
     */
    public function run($run_now = false)
    {
        $summary = array('checked' => 0, 'found' => 0, 'held' => 0);
        $this->too_short = false;
        $this->checked_subdomains = 0;
        $this->domain_time = $run_now ? self::FIND_SHORT_DOMAIN_TIME : self::FIND_DOMAIN_TIME;
        $this->due_time = $this->domain_time;
        $pdo = $this->deeb->cnxx;
        if (!$this->canRun($pdo)) return $summary;

        $choices = $this->queue->taskChoices();
        if ($choices === null) return $summary;

        $started = microtime(true);
        $budget = $this->budget($started, $run_now);
        // A run with subdomains due can start with a subdomain's shorter time
        $subdomain_ids = self::subdomainCandidates($pdo, self::FIND_CANDIDATES);
        $this->too_short = $budget < ($subdomain_ids ? self::FIND_SUBDOMAIN_TIME : $this->domain_time);
        if ($this->too_short) {
            // Run Now says so only when something is due (otherwise it says nothing is), with the time for what's due.
            // A scheduled run keeps it, since cron.php's time limit note and its turn read tooShort().
            if ($run_now) {
                $domains_due = (bool) self::candidates($pdo, 1);
                $this->too_short = $domains_due || $subdomain_ids;
                if (!$domains_due) $this->due_time = self::FIND_SUBDOMAIN_TIME;
            }
            return $summary;
        }

        // Domains and subdomains in turn, each started only with its own time left (FIND_DOMAIN_TIME or
        // FIND_SUBDOMAIN_TIME), the group that didn't start the last run going first, so neither can starve the other
        if (!$subdomain_ids) {
            $summary = $this->findEach(self::candidates($pdo, self::FIND_CANDIDATES), $started + $budget, $choices, $summary);
            // Domains had this run, so subdomains go first in the next mixed one
            if ($summary['checked'] + $summary['held'] > 0) self::noteFirstGroup('d');
            return $summary;
        }

        $first = self::firstGroup();
        $domain_ids = self::candidates($pdo, self::FIND_CANDIDATES);
        if (!$domain_ids) $this->due_time = self::FIND_SUBDOMAIN_TIME;
        $items = self::interleave($domain_ids, $subdomain_ids, $first);
        $deadline = $started + $budget;
        // The group recorded as having started the run is the one whose item first did any work (checked or held), so a
        // group passed over for time, here or in its own time check, doesn't count as having had its turn
        $noted = false;
        foreach ($items as $item) {
            if ($summary['checked'] >= self::FIND_BATCH) break;
            // An item that no longer fits is passed over, so a subdomain's shorter lookup can still use the time a domain
            // can't
            $needs = $item[0] === 'd' ? $this->domain_time : self::FIND_SUBDOMAIN_TIME;
            if ($deadline - microtime(true) < $needs) {
                if ($summary['checked'] === 0 && $summary['held'] === 0) $this->too_short = true;
                if ($deadline - microtime(true) < self::FIND_SUBDOMAIN_TIME) break;
                continue;
            }
            $worked = $summary['checked'] + $summary['held'];
            $summary = $item[0] === 'd' ? $this->findEach(array($item[1]), $deadline, $choices, $summary)
                : $this->findSubdomain($item[1], $deadline, $choices, $summary);
            if (!$noted && $summary['checked'] + $summary['held'] > $worked) {
                self::noteFirstGroup($item[0]);
                $noted = true;
            }
        }
        $this->too_short = $this->too_short && $summary['checked'] === 0 && $summary['held'] === 0;
        return $summary;
    }

    /*
     * Whether the task can run now. Checked afresh rather than through isReady()'s cached answer, since SSL Queue
     * Processing may have been turned off since this request first asked (such as while cron ran an earlier task).
     */
    protected function canRun(\PDO $pdo)
    {
        return self::statusAvailable($pdo) && self::blocker($pdo) === '';
    }

    /*
     * One subdomain's lookup (see run()): its name alone, with no www. attempt. A certificate within its dates is queued
     * bound to the subdomain (SslQueue::addForDomain() with the subdomain), a lookup put off holds it, and anything else
     * records the result and its next check. Every write goes through writeSubdomainStatus(), which drops the result if
     * the subdomain changed while the lookup ran.
     */
    protected function findSubdomain($subdomain_id, $deadline, array $choices, array $summary)
    {
        $subdomain = $this->readSubdomain($subdomain_id);
        if (!$subdomain) return $summary;
        $status = $this->readSubdomainStatus($subdomain_id);
        if ($status !== null && (strtotime($status['hold_until'] . ' UTC') > time() || strtotime($status['next_due'] . ' UTC') > time())) return $summary;
        $revision = $status === null ? 0 : (int) $status['revision'];
        $host = Domain::normalize((string) $subdomain->subdomain);

        if ($this->hostWaiting(array($host))) {
            $this->writeSubdomainStatus($subdomain, $revision, array('hold_until' => self::stamp(time() + self::WAIT_HOLD)), false);
            $summary['held']++;
            return $summary;
        }

        // A name too long for the queue isn't read, and is checked again after FIND_RECHECK_DAYS
        if ($host === '' || mb_strlen($host) > SslQueue::MAX_NAME_LENGTH) {
            $this->writeSubdomainStatus($subdomain, $revision, $this->checked('name_too_long', self::FIND_RECHECK_DAYS), true);
            $summary['checked']++;
            $this->checked_subdomains++;
            return $summary;
        }

        // The reads above take time too, so a subdomain whose lookup would no longer fit is left with nothing recorded,
        // rather than being marked as checked after a lookup that couldn't run (as findEach() does for a domain)
        if ($deadline - microtime(true) < self::FIND_SUBDOMAIN_TIME) {
            if ($summary['checked'] === 0 && $summary['held'] === 0) $this->too_short = true;
            return $summary;
        }

        $summary['checked']++;
        $this->checked_subdomains++;
        list($code) = $this->lookup->fetch($host, min($deadline, microtime(true) + SslLookup::DEADLINE), false);

        // A lookup put off, or one a problem on this server stopped (guard_error, see OutboundGuard), holds the subdomain
        // rather than counting as a check
        if ($code === 'deferred' || $code === 'guard_error') {
            $this->writeSubdomainStatus($subdomain, $revision, array('hold_until' => self::stamp(time() + self::HOLD)), false);
            $summary['held']++;
            return $summary;
        }

        if ($code === 'ok' || $code === 'untrusted') {
            $columns = $this->checked('found', self::FOUND_DAYS);
            $result = $this->queue->addForDomain($host, (int) $subdomain->domain_id, (string) $subdomain->domain_name, $choices,
                function (\PDO $pdo) use ($subdomain, $revision, $columns) {
                    $this->writeSubdomainStatus($subdomain, $revision, $columns, true, $pdo);
                }, (int) $subdomain->id);
            if ($result === 'added') {
                $summary['found']++;
            } elseif ($result !== 'failed' && $result !== 'gone') {
                $this->writeSubdomainStatus($subdomain, $revision, array('hold_until' => self::stamp(time() + self::WAIT_HOLD)), false);
                $summary['held']++;
            }
            return $summary;
        }

        $this->writeSubdomainStatus($subdomain, $revision, $this->checked($code, self::FIND_RECHECK_DAYS), true);
        return $summary;
    }

    // The subdomain with its parent's name, when it's still a candidate (see subdomainCandidates()), or null
    protected function readSubdomain($subdomain_id)
    {
        $stmt = $this->deeb->cnxx->prepare("
            SELECT s.id, s.subdomain, s.domain_id, (SELECT d.domain FROM domains AS d WHERE d.id = s.domain_id) AS domain_name
            FROM subdomains AS s
            WHERE s.id = :subdomain_id
              AND s.active = '1'
              AND EXISTS (SELECT 1 FROM domains AS d WHERE d.id = s.domain_id AND d.active NOT IN ('0', '10'))
              AND NOT EXISTS (
                SELECT 1
                FROM ssl_certs AS c
                WHERE c.subdomain_id = s.id
                  AND c.active IN " . SslList::LIVE_STATUSES . ")");
        $stmt->bindValue('subdomain_id', (int) $subdomain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_OBJ);
        $stmt->closeCursor();
        return $row ?: null;
    }

    // The subdomain's status row as column => value, or null when it has none
    public function readSubdomainStatus($subdomain_id)
    {
        $stmt = $this->deeb->cnxx->prepare("
            SELECT " . implode(', ', self::SUBDOMAIN_STATUS_COLUMNS) . "
            FROM ssl_find_subdomain_status
            WHERE subdomain_id = :subdomain_id");
        $stmt->bindValue('subdomain_id', (int) $subdomain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: null;
    }

    /*
     * Writes a subdomain's status row, only if nothing changed while the lookup ran: in one transaction (or the queue's
     * add's, $pdo), the parent domain's row and then the subdomain's are locked (FOR UPDATE), the same rows every change
     * to them locks, and the subdomain has to have the same name and parent as when it was read, still be a candidate
     * (live, under a live parent, with no live certificate linked), and its status row still be at $revision. Otherwise
     * the result is dropped, so a renamed subdomain never inherits its old name's wait. $bump is whether it adds one to
     * the revision (a hold doesn't).
     */
    protected function writeSubdomainStatus($subdomain, $revision, array $columns, $bump, $pdo = null)
    {
        $own = $pdo === null;
        $pdo = $pdo ?? $this->deeb->cnxx;
        try {
            if ($own) $pdo->beginTransaction();
            $parent = $pdo->query("SELECT id, active FROM domains WHERE id = " . (int) $subdomain->domain_id . " FOR UPDATE")->fetch(\PDO::FETCH_OBJ);
            $current = $pdo->query("SELECT id, subdomain, domain_id, active FROM subdomains WHERE id = " . (int) $subdomain->id . " FOR UPDATE")->fetch(\PDO::FETCH_OBJ);
            $live_cert = $pdo->query("SELECT id FROM ssl_certs WHERE subdomain_id = " . (int) $subdomain->id . " AND active IN " . SslList::LIVE_STATUSES . " LIMIT 1")->fetchColumn();
            $row_revision = $pdo->query("SELECT revision FROM ssl_find_subdomain_status WHERE subdomain_id = " . (int) $subdomain->id . " FOR UPDATE")->fetchColumn();
            $unchanged = $parent && !in_array((string) $parent->active, array('0', '10'), true) && $current
                && (string) $current->subdomain === (string) $subdomain->subdomain && (int) $current->domain_id === (int) $subdomain->domain_id
                && (int) $current->active === Subdomains::LIVE && $live_cert === false
                && (int) ($row_revision === false ? 0 : $row_revision) === (int) $revision;
            if ($unchanged) {
                $insert = array_merge(array('last_check' => self::UNSET_TIME, 'next_due' => self::UNSET_TIME,
                    'hold_until' => self::UNSET_TIME, 'last_result' => ''), $columns);
                $updates = array();
                foreach (array_keys($columns) as $column) $updates[] = $column . ' = :u_' . $column;
                $updates[] = 'revision = revision + ' . ($bump ? 1 : 0);
                $stmt = $pdo->prepare("
                    INSERT INTO ssl_find_subdomain_status
                    (subdomain_id, " . implode(', ', array_keys($insert)) . ", revision)
                    VALUES (:subdomain_id, " . implode(', ', array_map(function ($column) {
                        return ':i_' . $column;
                    }, array_keys($insert))) . ", " . ($bump ? 1 : 0) . ")
                    ON DUPLICATE KEY UPDATE " . implode(', ', $updates));
                foreach ($insert as $column => $value) $stmt->bindValue('i_' . $column, $value, \PDO::PARAM_STR);
                foreach ($columns as $column => $value) $stmt->bindValue('u_' . $column, $value, \PDO::PARAM_STR);
                $stmt->bindValue('subdomain_id', (int) $subdomain->id, \PDO::PARAM_INT);
                $stmt->execute();
            } elseif (!$own) {
                // Inside the queue's add, a changed subdomain stops the add too
                throw new \RuntimeException('The subdomain changed while its site was being read');
            }
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                try {
                    $this->log->warning('Unable to save a subdomain\'s Find Missing SSL Certificates schedule', array('Subdomain ID' => (string) $subdomain->id,
                        'Error' => get_class($e)));
                } catch (\Throwable $log_error) {
                }
            } else {
                throw $e;
            }
        }
    }

    // Whether the last run() was left less time than one domain's lookups need by PHP's time limit, so it checked
    // nothing (Run Now says so, rather than reporting a run, see tooShortMessage())
    public function tooShort()
    {
        return $this->too_short;
    }

    /*
     * Run Now's message when the last run() was too short (see tooShort()), with this request's time limit (or
     * $max_execution_time): a limit below what Run Now needs for the due work (minimumRunNowLimit()) says how high to
     * raise it, a limit that should have been enough means the database reads used up the margin, and with no limit, a
     * higher one can't help. Translated, not escaped.
     */
    public function tooShortMessage($max_execution_time = null)
    {
        $limit = $max_execution_time === null ? (int) ini_get('max_execution_time') : (int) $max_execution_time;
        $seconds = self::minimumRunNowLimit($this->due_time);
        if ($limit > 0 && $limit < $seconds) {
            return sprintf(ngettext("PHP's time limit (max_execution_time) is too short for this task, so nothing was checked. Raise it to at least %s second, then try again.",
                "PHP's time limit (max_execution_time) is too short for this task, so nothing was checked. Raise it to at least %s seconds, then try again.",
                $seconds), number_format($seconds));
        }
        if ($limit > 0) {
            return _("This task ran out of time before its first lookup, so nothing was checked. Try again, or raise PHP's time limit (max_execution_time) if this keeps happening.");
        }
        return _('This task ran out of time before its first lookup, so nothing was checked. Try again in a few minutes.');
    }

    // How many of the last run()'s checked items were subdomains, so Run Now names only what it checked
    public function checkedSubdomains()
    {
        return $this->checked_subdomains;
    }

    /*
     * Run Now's line for what the last run() checked, out of $checked items: domains, subdomains, or both. A run that
     * checked nothing (such as one that only put a subdomain off) names both while subdomains are in use
     * ($subdomains_available).
     */
    public function checkedMessage($checked, $subdomains_available = false)
    {
        $checked = (int) $checked;
        $subdomains = min($this->checked_subdomains, $checked);
        $number = number_format($checked);
        if ($checked === 0 && $subdomains_available) {
            return sprintf(ngettext('%s domains and subdomains checked.', '%s domains and subdomains checked.', $checked), $number);
        }
        if ($subdomains === 0) return sprintf(ngettext('%s domain checked.', '%s domains checked.', $checked), $number);
        if ($subdomains === $checked) return sprintf(ngettext('%s subdomain checked.', '%s subdomains checked.', $checked), $number);
        return sprintf(ngettext('%s domains and subdomains checked.', '%s domains and subdomains checked.', $checked), $number);
    }

    // run()'s work over the candidates read at its start, until the batch cap or the deadline
    protected function findEach(array $domain_ids, $deadline, array $choices, array $summary)
    {
        foreach ($domain_ids as $domain_id) {

            if ($summary['checked'] >= self::FIND_BATCH) break;
            if ($deadline - microtime(true) < $this->domain_time) {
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
            if ($deadline - microtime(true) < $this->domain_time) {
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
     * put off (by the pacing between connections to one address), or stopped by a problem on this server (guard_error,
     * see OutboundGuard), holds the domain. Otherwise its www. name ($www, '' when
     * it wouldn't fit) is read when enough of the run's time is left. Returns array('found', host), array('hold'), or
     * array('none', result): expired when either name served an expired certificate, or else the bare name's code.
     */
    protected function lookUp($host, $www, $deadline)
    {
        // Run Now's shorter start has its own rule (see lookUpShort()), and scheduled runs keep this one
        if ($this->domain_time === self::FIND_SHORT_DOMAIN_TIME) return $this->lookUpShort($host, $www, $deadline);

        list($code) = $this->lookup->fetch($host, min($deadline, microtime(true) + SslLookup::DEADLINE), false);
        if ($code === 'ok' || $code === 'untrusted') return array('found', $host);
        if ($code === 'deferred' || $code === 'guard_error') return array('hold');

        $result = $code === 'expired' ? 'expired' : $code;
        if ($www === '') return array('none', $result);

        if ($deadline - microtime(true) < SslLookup::MIN_LOOKUP_TIME) return array('hold');

        list($www_code) = $this->lookup->fetch($www, min($deadline, microtime(true) + SslLookup::DEADLINE), false);
        if ($www_code === 'ok' || $www_code === 'untrusted') return array('found', $www);
        if ($www_code === 'deferred' || $www_code === 'guard_error') return array('hold');

        return array('none', $www_code === 'expired' ? 'expired' : $result);
    }

    /*
     * Run Now's lookup rule (a domain started with FIND_SHORT_DOMAIN_TIME left): the same order and results as
     * lookUp(), but the bare name's lookup ends early enough to leave its www. name SslLookup::MIN_LOOKUP_TIME and
     * FIND_HANDOVER, and www. is tried only with MIN_LOOKUP_TIME and half of FIND_HANDOVER left, so SslLookup's own time
     * check can't turn it into a timeout that was never attempted. With enough time left, the bare name still gets the
     * full SslLookup::DEADLINE. A timeout from a lookup given less than DEADLINE, with no certificate within its dates
     * on either name, holds the domain rather than recording it for FIND_RECHECK_DAYS, so a slow DNS answer or server
     * gets a full lookup from a later scheduled run.
     */
    protected function lookUpShort($host, $www, $deadline)
    {
        $now = $this->now();
        $full = $now + SslLookup::DEADLINE;
        $bare_deadline = min($deadline, $full);
        if ($www !== '') $bare_deadline = min($bare_deadline, $deadline - SslLookup::MIN_LOOKUP_TIME - self::FIND_HANDOVER);
        list($code) = $this->lookup->fetch($host, $bare_deadline, false);
        if ($code === 'ok' || $code === 'untrusted') return array('found', $host);
        if ($code === 'deferred' || $code === 'guard_error') return array('hold');

        $result = $code === 'expired' ? 'expired' : $code;
        $cut_short = $code === 'timeout' && $bare_deadline < $full;
        if ($www === '') return $cut_short ? array('hold') : array('none', $result);

        if ($deadline - $this->now() < SslLookup::MIN_LOOKUP_TIME + self::FIND_HANDOVER / 2) return array('hold');

        $now = $this->now();
        $full = $now + SslLookup::DEADLINE;
        $www_deadline = min($deadline, $full);
        list($www_code) = $this->lookup->fetch($www, $www_deadline, false);
        if ($www_code === 'ok' || $www_code === 'untrusted') return array('found', $www);
        if ($www_code === 'deferred' || $www_code === 'guard_error') return array('hold');

        if ($cut_short || ($www_code === 'timeout' && $www_deadline < $full)) return array('hold');
        return array('none', $www_code === 'expired' ? 'expired' : $result);
    }

    // The time, as microtime(true) gives it, for lookUpShort() (a test can replace it)
    protected function now()
    {
        return microtime(true);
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

            if (self::candidates($pdo, 1) || self::subdomainCandidates($pdo, 1)) return false;
            // A subdomain's next check counts too (from the 5.0.0 update's subdomains)
            $next_subdomain = Subdomains::isAvailable($pdo) ? $pdo->query("
                SELECT MIN(GREATEST(f.next_due, f.hold_until))
                FROM subdomains AS s
                JOIN ssl_find_subdomain_status AS f ON f.subdomain_id = s.id
                WHERE s.active = '1'
                  AND EXISTS (SELECT 1 FROM domains AS d WHERE d.id = s.domain_id AND d.active NOT IN ('0', '10'))
                  AND NOT EXISTS (
                    SELECT 1
                    FROM ssl_certs AS c
                    WHERE c.subdomain_id = s.id
                      AND c.active IN " . SslList::LIVE_STATUSES . ")")->fetchColumn() : null;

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

        if (!empty($next_subdomain) && ($next === null || $next === false || $next_subdomain < $next)) $next = $next_subdomain;
        if ($next === null || $next === false) return null;
        return max(time(), (int) strtotime($next . ' UTC'));
    }

    // Run Now's message when no domain was due (see DomainRefresh::nothingDueMessage())
    public static function nothingDueMessage($next_due, $task, Scheduler $schedule, $pdo = null)
    {
        // From the 5.0.0 update, the task checks subdomains too ($pdo to ask, see Subdomains::isAvailable())
        $first = htmlspecialchars($pdo !== null && Subdomains::isAvailable($pdo)
            ? _('No domains or subdomains are due to be checked for a missing SSL certificate.')
            : _('No domains are due to be checked for a missing SSL certificate.'), ENT_QUOTES, 'UTF-8') . '<BR>';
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

    /*
     * The subdomains' table (from the 5.0.0 update's subdomains, see Subdomains), the same shape as ssl_find_status but
     * keyed by subdomain_id, so a domain and a subdomain with the same id never share a row
     */
    public static function subdomainTableSql()
    {
        return "
        CREATE TABLE IF NOT EXISTS `ssl_find_subdomain_status` (
            `subdomain_id` INT(10) UNSIGNED NOT NULL,
            `last_check` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `next_due` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `hold_until` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `last_result` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
            `revision` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            PRIMARY KEY  (`subdomain_id`),
            KEY `next_due` (`next_due`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
    }

    // The subdomains' table's columns, for the restore's check of its shape
    const SUBDOMAIN_STATUS_COLUMNS = array('subdomain_id', 'last_check', 'next_due', 'hold_until', 'last_result', 'revision');

    /*
     * Deletes the rows of subdomains being deleted, renamed, or moved, inside the caller's transaction, so a new name
     * never inherits the old one's wait (before the update, nothing is done)
     */
    public static function deleteSubdomainStatus(\PDO $pdo, $subdomain_ids)
    {
        $subdomain_ids = array_values(array_map('intval', (array) $subdomain_ids));
        if (!$subdomain_ids || !Subdomains::isAvailable($pdo)) return;
        $pdo->query("DELETE FROM ssl_find_subdomain_status WHERE subdomain_id IN (" . implode(', ', $subdomain_ids) . ")");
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

    // Deletes rows whose domain (or subdomain) is gone (the daily cleanup)
    public static function deleteOrphanStatus(\PDO $pdo)
    {
        if (!self::statusAvailable($pdo)) return;

        if (Subdomains::isAvailable($pdo)) {
            $pdo->exec("
                DELETE f
                FROM ssl_find_subdomain_status AS f
                LEFT JOIN subdomains AS s ON s.id = f.subdomain_id
                WHERE s.id IS NULL");
        }

        $pdo->exec("
            DELETE f
            FROM ssl_find_status AS f
            LEFT JOIN domains AS d ON d.id = f.domain_id
            WHERE d.id IS NULL");
    }

} //@formatter:on
