<?php
/**
 * /tests/Unit/SslRefreshDueTest.php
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
namespace DomainMOD\Tests\Unit;

use DomainMOD\RestoreRecovery;
use DomainMOD\Scheduler;
use DomainMOD\SslFilters;
use DomainMOD\SslList;
use DomainMOD\SslLookup;
use DomainMOD\SslQueue;
use DomainMOD\SslRefresh;
use DomainMOD\SslRefreshSchedule as S;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The Refresh SSL Certificates task (SslRefresh::refreshDue()) with its database steps stubbed: what each kind of lookup
 * writes, the reread before a lookup, a busy certificate, a host it can't work out, the batch cap and the deadline, and
 * a clicked Refresh's failure. Also the schedule's SQL (candidates, the guarded writes, and the filter), the status
 * line's texts that need no dates, the scheduler's entries, the table against the update block and the installer, and
 * the restore's clean-up.
 */
class SslRefreshDueTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('DIR_TEMP')) define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-ssl-refresh-test-' . bin2hex(random_bytes(4)));
        if (!is_dir(DIR_TEMP)) mkdir(DIR_TEMP, 0700, true);
        if (!function_exists('domainmod_restore_path')) {
            eval('function domainmod_restore_path($name) { $names = array(\'lock\' => \'restore.lock\', \'flag\' => \'restore.flag\', '
                . '\'staged\' => \'restore.staged.php\', \'result\' => \'restore.result.php\', \'keys\' => \'restore.keys.php\'); return DIR_TEMP . \'/\' . $names[$name]; }');
        }
        @unlink(domainmod_restore_path('result'));
        SslRefresh::resetScheduleAvailable();
    }

    protected function tearDown(): void
    {
        @unlink(domainmod_restore_path('result'));
        SslRefresh::resetScheduleAvailable();
        \DomainMOD\SslOrderDate::resetAvailable();
        SslLookup::$test_fetch = null;
        $_SESSION = array();
    }

    // A task with these certificates (id => row), schedule rows (id => row), and lookup results (host => code)
    private function task(array $certificates, array $schedules = array(), array $codes = array())
    {
        $system = new class {
            public function getDbVersion()
            {
                return '5.0.0';
            }
        };
        $task = Instance::withoutConstructor(StubSslRefresh::class, array(
            'deeb' => (object) array('cnxx' => new \stdClass()),
            'log' => new SilentLog(),
            'lookup' => Instance::withoutConstructor(SslLookup::class),
            'queue' => Instance::withoutConstructor(SslQueue::class, array('system' => $system))));
        $task->certificates = $certificates;
        $task->schedules = $schedules;
        SslLookup::$test_fetch = function ($host, $deadline) use ($task, $codes) {
            $task->fetched[] = $host;
            return array($codes[$host] ?? 'no_connect', array('host' => $host, 'fingerprint' => '', 'issuer' => '',
                'names' => array(), 'valid_from' => 0, 'valid_to' => 0, 'expiry_date' => '2027-06-01', 'trusted' => true,
                'reason' => ''));
        };
        return $task;
    }

    // The task's run over $ids (every certificate given, by default) with $seconds of its budget left
    private function runTask(StubSslRefresh $task, $ids = null, $seconds = 60)
    {
        return $this->call($task, 'refreshEach', $ids ?? array_keys($task->certificates), microtime(true) + $seconds,
            array('checked' => 0, 'changed' => 0, 'failed' => 0, 'held' => 0));
    }

    private function call($object, $method, ...$args)
    {
        return (new \ReflectionMethod($object, $method))->invoke($object, ...$args);
    }

    private function certificate($id, array $values = array())
    {
        return (object) ($values + array('id' => $id, 'name' => 'www' . $id . '.example.com', 'domain_id' => 0,
            'account_id' => 1, 'expiry_date' => '2027-06-01', 'active' => 1, 'domain' => null, 'revision' => 1));
    }

    private function kinds(StubSslRefresh $task)
    {
        return array_map(function ($saved) {
            return array($saved[0], $saved[1], $saved[2]['code'] ?? '');
        }, $task->saved);
    }

    // Each lookup result: a saved certificate is a success (apply() writes it), a failure is written as one, and a lookup
    // put off by the pacing is a hold that doesn't count toward the batch
    public function testEachKindOfLookup()
    {
        $task = $this->task(array(1 => $this->certificate(1), 2 => $this->certificate(2), 3 => $this->certificate(3),
            4 => $this->certificate(4)), array(), array('www1.example.com' => 'ok', 'www2.example.com' => 'timeout',
            'www3.example.com' => 'deferred', 'www4.example.com' => 'expired'));
        $task->applied_changes = array(4 => array('Status changed from Active to Expired.'));

        $summary = $this->runTask($task);

        $this->assertSame(array('checked' => 3, 'changed' => 1, 'failed' => 1, 'held' => 1), $summary);
        $this->assertSame(array(array(2, S::FAILURE, 'timeout'), array(3, S::HOLD_KIND, 'deferred')), $this->kinds($task));
        // the task's lookups are scheduled ones, each with the schedule's revision read before it (0 for no row)
        $this->assertSame(array(array(1, true, 0), array(4, true, 0)), $task->applies);
    }

    // A certificate someone is refreshing right now is held, and its site isn't read
    public function testABusyCertificateIsHeld()
    {
        $task = $this->task(array(5 => $this->certificate(5)), array(), array('www5.example.com' => 'ok'));
        $task->busy = array(5);

        $this->assertSame(array('checked' => 0, 'changed' => 0, 'failed' => 0, 'held' => 1), $this->runTask($task));
        $this->assertSame(array(array(5, S::HOLD_KIND, '')), $this->kinds($task));
        $this->assertSame(array(), $task->fetched);
    }

    // A Host / Label that isn't a hostname, or one outside its domain, is a failure with no lookup
    public function testAHostItCantWorkOutIsUnusable()
    {
        $task = $this->task(array(
            6 => $this->certificate(6, array('name' => 'Main web server')),
            7 => $this->certificate(7, array('name' => 'shop.other.com', 'domain_id' => 3, 'domain' => 'example.com'))));

        $this->assertSame(array('checked' => 0, 'changed' => 0, 'failed' => 2, 'held' => 0), $this->runTask($task));
        $this->assertSame(array(array(6, S::UNUSABLE, 'label'), array(7, S::UNUSABLE, 'outside')), $this->kinds($task));
        $this->assertSame(array(), $task->fetched);
    }

    // The reread skips a certificate that's gone, no longer read, or no longer due
    public function testTheRereadSkipsWhatChanged()
    {
        $now = time();
        $task = $this->task(array(
            8 => $this->certificate(8, array('active' => 0, 'expiry_date' => '2020-01-01')),
            9 => $this->certificate(9)),
            array(9 => array('ssl_id' => 9, 'last_attempt' => S::UNSET_TIME, 'last_turn' => S::UNSET_TIME,
                'last_success' => S::stamp($now - 60), 'next_due' => S::stamp($now + 7 * S::DAY), 'hold_until' => S::UNSET_TIME,
                'failures' => 0, 'last_result' => 'ok', 'revision' => 4)));
        $this->assertSame(array('checked' => 0, 'changed' => 0, 'failed' => 0, 'held' => 0), $this->runTask($task, array(8, 9, 10)));
        $this->assertSame(array(), $task->fetched);
    }

    // A certificate changed between the first read and the read under its lock isn't looked up
    public function testAChangeBeforeTheLockStopsTheLookup()
    {
        $task = $this->task(array(11 => $this->certificate(11)), array(), array('www11.example.com' => 'ok'));
        $task->renamed_under_lock = array(11 => 'new.example.com');

        $this->assertSame(array('checked' => 0, 'changed' => 0, 'failed' => 0, 'held' => 0), $this->runTask($task));
        $this->assertSame(array(), $task->fetched);
    }

    // At most REFRESH_BATCH lookups a run, and none once too little time is left
    public function testTheBatchCapAndTheDeadline()
    {
        $certificates = array();
        $codes = array();
        for ($id = 1; $id <= SslRefresh::REFRESH_BATCH + 5; $id++) {
            $certificates[$id] = $this->certificate($id);
            $codes['www' . $id . '.example.com'] = 'no_connect';
        }
        $task = $this->task($certificates, array(), $codes);
        $this->assertSame(SslRefresh::REFRESH_BATCH, $this->runTask($task)['checked']);

        $task = $this->task($certificates, array(), $codes);
        $this->assertSame(0, $this->runTask($task, null, SslLookup::MIN_LOOKUP_TIME - 1)['checked']);

        // Time spent on the reads under the lock ends the run before a lookup that couldn't start, with no failure
        $task = $this->task(array(1 => $this->certificate(1)), array(), array('www1.example.com' => 'no_connect'));
        $task->delay_under_lock = 0.3;
        $this->assertSame(array('checked' => 0, 'changed' => 0, 'failed' => 0, 'held' => 0),
            $this->runTask($task, null, SslLookup::MIN_LOOKUP_TIME + 0.2));
        $this->assertSame(array(), $task->fetched);
        $this->assertSame(array(), $task->saved);
    }

    // Nothing runs before the 5.0.0 database update
    public function testNothingRunsBeforeTheUpdate()
    {
        $task = Instance::withoutConstructor(SslRefresh::class, array(
            'deeb' => (object) array('cnxx' => new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '4.27.0')))))),
            'queue' => Instance::withoutConstructor(SslQueue::class, array('system' => new class {
                public function getDbVersion()
                {
                    return '4.27.0';
                }
            }))));
        $this->assertSame(array('checked' => 0, 'changed' => 0, 'failed' => 0, 'held' => 0), $task->refreshDue(true));
    }

    // A clicked Refresh whose lookup ran and failed is recorded as a click's failure, while one put off by the pacing,
    // or one that saved, isn't
    public function testAClickedRefreshRecordsItsFailure()
    {
        $_SESSION = array();
        foreach (array('no_connect' => array(array(12, S::CLICK_FAILURE, 'no_connect')), 'deferred' => array(), 'ok' => array()) as $code => $saved) {
            $task = $this->task(array(12 => $this->certificate(12)), array(), array('www12.example.com' => $code));
            $task->refresh(12, 1, 'www12.example.com', 0);
            $this->assertSame($saved, $this->kinds($task), $code);
            if ($code === 'ok') $this->assertSame(array(array(12, false, 0)), $task->applies);
        }

        // a save that failed is recorded as save_failed
        $task = $this->task(array(12 => $this->certificate(12)), array(), array('www12.example.com' => 'ok'));
        $task->apply_state = 'failed';
        $task->refresh(12, 1, 'www12.example.com', 0);
        $this->assertSame(array(array(12, S::CLICK_FAILURE, 'save_failed')), $this->kinds($task));

        // a save another request's write got in the way of isn't recorded, by a click or by the task
        $task = $this->task(array(12 => $this->certificate(12)), array(), array('www12.example.com' => 'ok'));
        $task->apply_state = 'conflict';
        $task->refresh(12, 1, 'www12.example.com', 0);
        $this->assertSame(array(), $this->kinds($task));
        $task = $this->task(array(12 => $this->certificate(12)), array(), array('www12.example.com' => 'ok'));
        $task->apply_state = 'conflict';
        $this->assertSame(array('checked' => 1, 'changed' => 0, 'failed' => 0, 'held' => 0), $this->runTask($task));
        $this->assertSame(array(), $this->kinds($task));
    }

    // The candidates: live certificates and recently expired ones, due by the schedule's rules, least recently reached
    // first
    public function testTheCandidateQuery()
    {
        $pdo = new RecordingPdo(array('SELECT c.id' => array(array(array('id' => 4), array('id' => 2)))));
        $this->assertSame(array(4, 2), SslRefresh::candidates($pdo, 500));
        // The query follows the check for order dates (see SslOrderDate::isAvailable()), which this database doesn't have
        $statement = $pdo->statementsWith('SELECT c.id')[0];
        $sql = $statement['sql'];
        foreach (array('LEFT JOIN ssl_refresh_status AS s ON s.ssl_id = c.id', "c.active IN " . SslList::LIVE_STATUSES,
                     "c.active = '0' AND c.expiry_date >= :expired_since", 's.hold_until <= :now_hold', 's.next_due <= :now_due',
                     's.failures = 0', "ORDER BY IFNULL(s.last_turn, '1970-01-01 00:00:00'), c.id", 'LIMIT 500') as $part) {
            $this->assertStringContainsString($part, $sql);
        }
        $this->assertSame(S::expiredSinceDate(time()), $statement['params']['expired_since']);
    }

    // The guarded write only changes a row still at the revision read before the lookup, and a hold leaves the revision
    // as it is, while a success (written in the refresh's own transaction) is unconditional
    public function testTheScheduleWrites()
    {
        $write = new \ReflectionMethod(SslRefresh::class, 'writeSchedule');
        $pdo = new RecordingPdo();
        $write->invoke(null, $pdo, 9, array('last_turn' => S::UNSET_TIME, 'hold_until' => S::UNSET_TIME), 3, 0);
        $sql = $pdo->log[0]['sql'];
        $this->assertStringContainsString('s.revision <> :revision', $sql);
        $this->assertStringContainsString('last_turn = IF(revision = :g0_revision, :u_last_turn, last_turn)', $sql);
        $this->assertStringContainsString('revision = IF(revision = :g2_revision, revision + 0, revision)', $sql);
        $this->assertSame(3, $pdo->log[0]['params']['revision']);

        $pdo = new RecordingPdo();
        $write->invoke(null, $pdo, 9, S::row(S::SUCCESS, null, 'ok', 0, '2027-01-01', time()), null, 1);
        $sql = $pdo->log[0]['sql'];
        $this->assertStringNotContainsString(':revision', $sql);
        $this->assertStringContainsString('revision = revision + 1', $sql);
        $this->assertStringContainsString('FROM ssl_certs AS c', $sql);
    }

    // An existing ssl-refresh row is set back to the default schedule, turned on, and given a new next run, in one
    // statement
    private function assertResetsTheTask($flat)
    {
        $at = strpos($flat, "UPDATE scheduler SET `interval` = 'Every 10 Minutes'");
        $this->assertNotFalse($at);
        // The statement ends with its WHERE, so it can only change the ssl-refresh row
        $end = strpos($flat, "WHERE slug = 'ssl-refresh'\");", $at);
        $this->assertNotFalse($end);
        $statement = substr($flat, $at, $end - $at);
        $this->assertStringNotContainsString('WHERE', $statement);
        foreach (array("expression = '*/10 * * * *'", "`timezone` = 'UTC'", "sort_order = '125'", "active = '1'",
                     'next_run = :next_run') as $part) {
            $this->assertStringContainsString($part, $statement);
        }
    }

    // saveOutcome() itself: a task's failure is written only while the certificate's name, domain, expiry date, and
    // status are as they were before the lookup, and a failed click is written whatever the expiry date or status, but
    // never once the name has changed
    public function testTheGuardedOutcomeWrites()
    {
        $before = $this->certificate(5, array('domain_id' => 3));
        $cases = array(
            array(S::FAILURE, array(), true),
            array(S::FAILURE, array('expiry_date' => '2027-07-01'), false),
            array(S::FAILURE, array('active' => 0), false),
            array(S::HOLD_KIND, array('active' => 0), false),
            array(S::CLICK_FAILURE, array('expiry_date' => '2027-07-01'), true),
            array(S::CLICK_FAILURE, array('name' => 'other.example.com'), false),
        );
        foreach ($cases as $index => list($kind, $changed, $written)) {
            $current = array_merge(array('name' => $before->name, 'domain_id' => 3, 'expiry_date' => $before->expiry_date,
                'active' => 1), $changed);
            $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
                'INFORMATION_SCHEMA' => array(array(array('n' => count(SslRefresh::STATUS_COLUMNS)))),
                'FOR UPDATE' => array(array($current))));
            $task = Instance::withoutConstructor(SslRefresh::class, array('deeb' => (object) array('cnxx' => $pdo),
                'log' => new SilentLog()));
            SslRefresh::resetScheduleAvailable();
            $this->call($task, 'saveOutcome', $before, $kind, array('code' => 'no_connect', 'started' => time()), null);
            $this->assertSame($written, count($pdo->statementsWith('INSERT INTO ssl_refresh_status')) > 0, 'case ' . $index);
            $this->assertCount(1, $pdo->statementsWith('COMMIT'), 'case ' . $index);
        }
    }

    // When nothing is due, the next check is skipped for an Expired certificate that will have aged out of the task by then,
    // and kept for one that won't
    public function testTheNextDueSkipsACheckAfterTheWindow()
    {
        $now = time();
        $status = function ($next_due) {
            return array('has_status' => 1, 'next_due' => S::stamp($next_due), 'hold_until' => S::UNSET_TIME,
                'failures' => 1, 'last_success' => S::UNSET_TIME);
        };
        $expired = array('id' => 7, 'active' => 0, 'expiry_date' => gmdate('Y-m-d', $now - 20 * S::DAY))
            + $status($now + 15 * S::DAY);
        $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
                'INFORMATION_SCHEMA' => array(array(array('n' => count(SslRefresh::STATUS_COLUMNS)))),
            'c.active, c.expiry_date' => array(array($expired)), 'LIMIT 1' => array(array())));
        SslRefresh::resetScheduleAvailable();
        $this->assertNull(SslRefresh::nextDue($pdo));

        $soon = array('id' => 7, 'active' => 0, 'expiry_date' => gmdate('Y-m-d', $now - 20 * S::DAY))
            + $status($now + 5 * S::DAY);
        $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
                'INFORMATION_SCHEMA' => array(array(array('n' => count(SslRefresh::STATUS_COLUMNS)))),
            'c.active, c.expiry_date' => array(array($soon)), 'LIMIT 1' => array(array())));
        SslRefresh::resetScheduleAvailable();
        $this->assertSame(S::time(S::stamp($now + 5 * S::DAY)), SslRefresh::nextDue($pdo));
    }

    // Refresh Status on the SSL list: OK, Failing, and Never Refreshed, from the schedule's last result
    public function testTheRefreshStatusFilter()
    {
        $this->assertSame(array('ok', 'failing', 'never'), array_keys(SslFilters::filterChoices('refresh')));
        $this->assertSame('', SslFilters::condition('refresh', 'nope'));
        $this->assertStringContainsString("frs.last_result IN ('ok', 'untrusted', 'expired')", SslFilters::condition('refresh', 'ok'));
        $this->assertStringContainsString("frs.last_result <> '' AND NOT frs.last_result IN", SslFilters::condition('refresh', 'failing'));
        $this->assertStringStartsWith(" AND NOT EXISTS (SELECT 1 FROM ssl_refresh_status AS frs WHERE frs.ssl_id = sslc.id AND frs.last_result <> '')",
            SslFilters::condition('refresh', 'never'));
        // no filter before the 5.0.0 update
        $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '4.27.0')))));
        $this->assertSame('', SslFilters::normalize('refresh', 'ok', $pdo));
    }

    // The status line before the table exists, for a certificate the task doesn't read, with the task off, and before
    // its first check
    public function testTheStatusLineWithoutDates()
    {
        $answers = function ($active, $status) {
            return array(
                'SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
                'INFORMATION_SCHEMA' => array(array(array('n' => count(SslRefresh::STATUS_COLUMNS)))),
                'FROM ssl_certs AS c' => array(array($status)),
                "slug = 'ssl-refresh'" => array(array(array('active' => $active))));
        };
        $row = array('expiry_date' => '2030-01-01', 'active' => 1, 'last_success' => null, 'next_due' => null,
            'hold_until' => null, 'failures' => null, 'last_result' => null, 'has_status' => null);

        $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '4.27.0')))));
        $this->assertSame('', SslRefresh::statusLine($pdo, 1));

        SslRefresh::resetScheduleAvailable();
        $this->assertSame('', SslRefresh::statusLine(new RecordingPdo($answers('1', array('active' => 10) + $row)), 1));
        SslRefresh::resetScheduleAvailable();
        $this->assertSame('Automatic checks are off.', SslRefresh::statusLine(new RecordingPdo($answers('0', $row)), 1));
        SslRefresh::resetScheduleAvailable();
        $this->assertSame('Not checked automatically yet.', SslRefresh::statusLine(new RecordingPdo($answers('1', $row)), 1));
        SslRefresh::resetScheduleAvailable();
        $hold_only = array('has_status' => 1, 'last_result' => '', 'failures' => 0, 'next_due' => S::UNSET_TIME,
            'hold_until' => S::UNSET_TIME, 'last_success' => S::UNSET_TIME) + $row;
        $this->assertSame('Not checked automatically yet.', SslRefresh::statusLine(new RecordingPdo($answers('1', $hold_only)), 1));
    }

    // A failed check's reason comes from its stored code, never text from a response
    public function testTheFailureReasons()
    {
        $refresh = Instance::withoutConstructor(SslRefresh::class, array('queue' => Instance::withoutConstructor(SslQueue::class)));
        $this->assertStringContainsString('Host / Label', $refresh->resultText('label'));
        $this->assertSame("This certificate's Host / Label isn't part of its domain.", $refresh->resultText('outside'));
        $this->assertSame('Nothing answered on port 443.', $refresh->resultText('no_connect'));
        $this->assertSame("The certificate couldn't be saved.", $refresh->resultText('save_failed'));
        $this->assertSame('The lookup failed.', $refresh->resultText('<b>made up</b>'));
    }

    // The task takes its turn after Refresh Domains, with its own needs and name
    public function testTheSchedulerKnowsTheTask()
    {
        $tasks = Scheduler::TURN_TASKS;
        $this->assertSame(array_search('domain-refresh', $tasks, true) + 1, array_search('ssl-refresh', $tasks, true));
        $this->assertSame(SslRefresh::REFRESH_NEEDS, Scheduler::turnNeeds('ssl-refresh'));
        $this->assertSame(SslRefresh::TASK_NAME, Scheduler::taskText('ssl-refresh', 'name', ''));
        $this->assertSame(SslRefresh::TASK_DESCRIPTION, Scheduler::taskText('ssl-refresh', 'description', ''));
        // cron.php and Run Now both run it through its class (see DomainMOD\ScheduledTasks)
        $this->assertInstanceOf(\DomainMOD\SslRefreshTask::class, \DomainMOD\ScheduledTasks::forSlug('ssl-refresh'));
    }

    // The table is the same in the committed 5.0.0 update block and install/go.php, and the task is on in both
    public function testTheTableMatchesTheUpdateAndTheInstaller()
    {
        $table = preg_replace('/\s+/', ' ', trim(SslRefresh::tableSql()));
        $this->assertStringContainsString('PRIMARY KEY (`ssl_id`), KEY `next_due` (`next_due`)', $table);
        $updates = (string) file_get_contents(DIR_ROOT . '/_includes/updates/4.24.02-current.inc.php');
        $start = strpos($updates, "if (\$current_db_version === '4.27.0') {");
        $this->assertNotFalse($start, 'The 4.27.0 to 5.0.0 update block is missing');
        // Just that block, up to the next update's comment when there is one
        $end = strpos($updates, '// upgrade database from', $start);
        $block = $end === false ? substr($updates, $start) : substr($updates, $start, $end - $start);
        $flat = preg_replace('/\s+/', ' ', $block);
        $this->assertStringContainsString($table, $flat);
        $drop = strpos($flat, 'DROP TABLE IF EXISTS `ssl_refresh_status`');
        $transaction = strpos($flat, '$pdo->beginTransaction();');
        $this->assertNotFalse($drop);
        $this->assertNotFalse($transaction);
        $this->assertLessThan($transaction, $drop);
        $this->assertStringContainsString("'ssl-refresh', '125', '0', '1'", $flat);
        $this->assertStringContainsString('DomainMOD\\SslRefresh::TASK_DESCRIPTION', $block);
        $this->assertResetsTheTask($flat);
        $install = preg_replace('/\s+/', ' ', (string) file_get_contents(DIR_ROOT . '/install/go.php'));
        $this->assertStringContainsString('`ssl_refresh_status`', $install);
        $this->assertStringContainsString($table, $install);
        $this->assertStringContainsString("'ssl-refresh', '125', '0', '1'", $install);
    }

    // The restore's clean-up. Below 5.0.0 it does nothing. From 5.0.0 a missing or incomplete table is created again,
    // one that's there is emptied unless the history was kept, and an existing task row keeps its switch
    public function testTheRestoreCleanup()
    {
        $database = function ($version, $columns, $task_exists) {
            $rows = array(array('scheduler', 'slug'));
            foreach ((array) $columns as $column) $rows[] = array('ssl_refresh_status', $column);
            return new RecordingPdo(array(
                "COLUMN_NAME = 'db_version'" => array(array(array('n' => 1))),
                'SELECT db_version' => array(array(array('db_version' => $version))),
                "TABLE_NAME = 'change_operations'" => array(array(array('n' => 0))),
                "TABLE_NAME IN ('ssl_refresh_status', 'scheduler')" => array($rows),
                "slug = 'ssl-refresh'" => array(array(array('n' => $task_exists ? 1 : 0)))));
        };
        $touched = function (RecordingPdo $pdo) {
            $kinds = array();
            foreach ($pdo->log as $entry) {
                foreach (array('TRUNCATE TABLE `ssl_refresh_status`', 'DROP TABLE IF EXISTS `ssl_refresh_status`',
                             'CREATE TABLE IF NOT EXISTS `ssl_refresh_status`', 'INSERT INTO scheduler') as $kind) {
                    if (strpos($entry['sql'], $kind) !== false) $kinds[] = $kind;
                }
            }
            return $kinds;
        };

        $pdo = $database('4.27.0', SslRefresh::STATUS_COLUMNS, false);
        RestoreRecovery::sslRefreshCleanup($pdo, 'r1');
        $this->assertSame(array(), $touched($pdo));

        // (a missing task row is added, on, which the throwaway install checks, since it needs the scheduler's database)
        $pdo = $database('5.0.0', array('ssl_id', 'revision'), true);
        RestoreRecovery::sslRefreshCleanup($pdo, 'r1');
        $this->assertSame(array('DROP TABLE IF EXISTS `ssl_refresh_status`', 'CREATE TABLE IF NOT EXISTS `ssl_refresh_status`'),
            $touched($pdo));
        $this->assertStringContainsString("'ssl-refresh', '125', '0', '1'",
            preg_replace('/\s+/', ' ', (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/RestoreRecovery.php')));

        // no saved decision and no history markers: not kept, so emptied, and an existing task row keeps its switch
        $pdo = $database('5.0.0', SslRefresh::STATUS_COLUMNS, true);
        RestoreRecovery::sslRefreshCleanup($pdo, 'r1');
        $this->assertSame(array('TRUNCATE TABLE `ssl_refresh_status`'), $touched($pdo));
        $this->assertSame(array(), $pdo->statementsWith("UPDATE scheduler"));

        // the history was kept: the rows stay
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'reason' => ''));
        $pdo = $database('5.0.0', SslRefresh::STATUS_COLUMNS, true);
        RestoreRecovery::sslRefreshCleanup($pdo, 'r1');
        $this->assertSame(array(), $touched($pdo));
    }

} //@formatter:on

/*
 * SslRefresh with its database steps replaced: the certificates, schedule rows, and lookup codes are given, the named
 * lock can be busy, and the schedule writes and apply() calls are recorded rather than made
 */
class StubSslRefresh extends SslRefresh
{
    public $certificates = array();
    public $schedules = array();
    public $codes = array();
    public $busy = array();
    public $renamed_under_lock = array();
    public $delay_under_lock = 0;
    public $applied_changes = array();
    public $apply_state = 'saved';
    public $saved = array();
    public $applies = array();
    public $fetched = array();
    protected $reads = array();

    public function getCertificateRow($ssl_id)
    {
        if (!isset($this->certificates[$ssl_id])) return null;
        $row = clone $this->certificates[$ssl_id];
        $this->reads[$ssl_id] = ($this->reads[$ssl_id] ?? 0) + 1;
        if ($this->reads[$ssl_id] > 1 && isset($this->renamed_under_lock[$ssl_id])) $row->name = $this->renamed_under_lock[$ssl_id];
        if ($this->reads[$ssl_id] > 1 && $this->delay_under_lock > 0) usleep((int) ($this->delay_under_lock * 1000000));
        return $row;
    }

    public function readSchedule($ssl_id)
    {
        return $this->schedules[$ssl_id] ?? null;
    }

    protected function getLock($ssl_id)
    {
        return !in_array($ssl_id, $this->busy, true);
    }

    protected function releaseLock($ssl_id)
    {
    }

    protected function throttle($ssl_id)
    {
        return '';
    }

    protected function saveOutcome($row, $kind, array $outcome, $status)
    {
        $this->saved[] = array((int) $row->id, $kind, $outcome);
    }

    protected function apply($before, $code, $details, $scheduled = false, $schedule_revision = 0)
    {
        $this->applies[] = array((int) $before->id, $scheduled, $schedule_revision);
        $changes = $this->applied_changes[(int) $before->id] ?? array();
        if ($this->apply_state === 'failed') return array(false, array('failed'), array(), 'failed');
        if ($this->apply_state === 'conflict') return array(false, array('conflict'), array(), 'conflict');
        return array(true, array(), $changes, 'saved');
    }
}
