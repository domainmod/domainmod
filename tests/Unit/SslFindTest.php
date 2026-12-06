<?php
/**
 * /tests/Unit/SslFindTest.php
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

use DomainMOD\ChangeHistoryListColumns;
use DomainMOD\RestoreRecovery;
use DomainMOD\Sanitize;
use DomainMOD\Scheduler;
use DomainMOD\SslFind;
use DomainMOD\SslList;
use DomainMOD\SslLookup;
use DomainMOD\SslQueue;
use DomainMOD\Subdomains;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * Find Missing SSL Certificates (SslFind) with its database steps stubbed: the lookup rule (the bare name, then www.),
 * what each outcome records, the holds, a name too long to store, the queue's answers, and the batch and time caps.
 * Also its candidate query, the time limit rule, the queue's bound rows (SslQueue), the scheduler's entries, the table
 * against the update block and the installer, and the restore's clean-up.
 */
class SslFindTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('DIR_TEMP')) define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-ssl-find-test-' . bin2hex(random_bytes(4)));
        if (!is_dir(DIR_TEMP)) mkdir(DIR_TEMP, 0700, true);
        if (!function_exists('domainmod_restore_path')) {
            eval('function domainmod_restore_path($name) { $names = array(\'lock\' => \'restore.lock\', \'flag\' => \'restore.flag\', '
                . '\'staged\' => \'restore.staged.php\', \'result\' => \'restore.result.php\', \'keys\' => \'restore.keys.php\'); return DIR_TEMP . \'/\' . $names[$name]; }');
        }
        @unlink(domainmod_restore_path('result'));
        SslFind::resetReady();
        SslQueue::resetBoundColumns();
    }

    protected function tearDown(): void
    {
        @unlink(domainmod_restore_path('result'));
        @unlink(DIR_TEMP . '/' . SslFind::TIME_LIMIT_FLAG);
        @unlink(DIR_TEMP . '/' . SslFind::CRON_LIMIT_FILE);
        @unlink(DIR_TEMP . '/' . SslFind::LAST_GROUP_FILE);
        @unlink(DIR_TEMP . '/other-file');
        foreach (glob(DIR_TEMP . '/' . SslFind::CRON_LIMIT_FILE . '.*.tmp') ?: array() as $temp) @unlink($temp);
        Subdomains::forgetAvailability();
        SslLookup::$test_fetch = null;
        SslLookup::$test_clock = null;
        SslFind::resetReady();
        SslQueue::resetBoundColumns();
    }

    // A task over these domains (id => name), with the lookup codes by host and the queue's answer
    private function task(array $domains, array $codes = array(), $queue_answer = 'added')
    {
        $task = Instance::withoutConstructor(StubSslFind::class, array(
            'deeb' => (object) array('cnxx' => new \stdClass()),
            'log' => new SilentLog(),
            'lookup' => Instance::withoutConstructor(SslLookup::class)));
        $task->domains = $domains;
        $task->queue = new StubFindQueue($queue_answer);
        SslLookup::$test_fetch = function ($host, $deadline) use ($task, $codes) {
            $task->fetched[] = $host;
            return array($codes[$host] ?? 'no_connect', array('host' => $host, 'fingerprint' => '', 'issuer' => '',
                'names' => array(), 'valid_from' => 0, 'valid_to' => 0, 'expiry_date' => '2027-06-01', 'trusted' => true,
                'reason' => ''));
        };
        return $task;
    }

    private function runTask(StubSslFind $task, $seconds = 120)
    {
        return (new \ReflectionMethod($task, 'findEach'))->invoke($task, array_keys($task->domains), microtime(true) + $seconds,
            array('type_id' => 1), array('checked' => 0, 'found' => 0, 'held' => 0));
    }

    // What each domain's row was set to: array(domain id, last_result or 'hold', days to the next check or the hold)
    private function writes(StubSslFind $task)
    {
        return array_map(function ($write) {
            $columns = $write[2];
            if (!isset($columns['last_result'])) {
                return array($write[0], 'hold', (int) round((strtotime($columns['hold_until'] . ' UTC') - time()) / 3600));
            }
            return array($write[0], $columns['last_result'], (int) round((strtotime($columns['next_due'] . ' UTC') - time()) / 86400));
        }, $task->writes);
    }

    // The bare name first, and the certificate queued under it, bound to its domain
    public function testACertificateOnTheBareNameIsQueued()
    {
        $task = $this->task(array(1 => 'example.com'), array('example.com' => 'ok'));
        $this->assertSame(array('checked' => 1, 'found' => 1, 'held' => 0), $this->runTask($task));
        $this->assertSame(array('example.com'), $task->fetched);
        $this->assertSame(array(array('example.com', 1, 'example.com')), $task->queue->added);
        $this->assertSame(array(array(1, 'found', 7)), $this->writes($task));
    }

    // Only the www. name has one, so it's queued under that name, still for its domain
    public function testACertificateOnlyOnWwwIsQueuedUnderThatName()
    {
        $task = $this->task(array(2 => 'example.org'), array('example.org' => 'no_connect', 'www.example.org' => 'untrusted'));
        $this->assertSame(1, $this->runTask($task)['found']);
        $this->assertSame(array('example.org', 'www.example.org'), $task->fetched);
        $this->assertSame(array(array('www.example.org', 2, 'example.org')), $task->queue->added);
    }

    // No certificate, a failure, or an expired one is checked again in 30 days, and nothing is queued
    public function testNothingFoundIsCheckedAgainInAMonth()
    {
        $task = $this->task(array(3 => 'a.com', 4 => 'b.com', 5 => 'c.com'),
            array('a.com' => 'no_dns', 'www.a.com' => 'no_dns', 'b.com' => 'expired', 'www.b.com' => 'name_mismatch',
                'c.com' => 'timeout', 'www.c.com' => 'expired'));
        $this->assertSame(array('checked' => 3, 'found' => 0, 'held' => 0), $this->runTask($task));
        $this->assertSame(array(array(3, 'no_dns', 30), array(4, 'expired', 30), array(5, 'expired', 30)), $this->writes($task));
        $this->assertSame(array(), $task->queue->added);
    }

    // A lookup put off by the pacing holds the domain for an hour, with no www. attempt after the bare name's
    public function testAPutOffLookupHoldsTheDomain()
    {
        $task = $this->task(array(6 => 'd.com'), array('d.com' => 'deferred'));
        $this->assertSame(array('checked' => 1, 'found' => 0, 'held' => 1), $this->runTask($task));
        $this->assertSame(array('d.com'), $task->fetched);
        $this->assertSame(array(array(6, 'hold', 1)), $this->writes($task));
    }

    // A host already in the queue holds the domain for a day, with no lookup, and so does a full queue
    public function testTheQueueHoldsADomain()
    {
        $task = $this->task(array(7 => 'e.com'), array('e.com' => 'ok'));
        $task->waiting = array('www.e.com');
        $this->assertSame(array('checked' => 0, 'found' => 0, 'held' => 1), $this->runTask($task));
        $this->assertSame(array(), $task->fetched);
        $this->assertSame(array(array(7, 'hold', 24)), $this->writes($task));

        $task = $this->task(array(8 => 'f.com'), array('f.com' => 'ok'), 'full');
        $this->assertSame(array('checked' => 1, 'found' => 0, 'held' => 1), $this->runTask($task));
        $this->assertSame(array(array(8, 'hold', 24)), $this->writes($task));
        // A domain deleted, or no longer live, while its site was read is left alone: nothing is queued or written
        $task = $this->task(array(9 => 'g.com'), array('g.com' => 'ok'), 'gone');
        $this->assertSame(array('checked' => 1, 'found' => 0, 'held' => 0), $this->runTask($task));
        $this->assertSame(array(), $this->writes($task));
    }

    // A name too long to store isn't read, and a www. name that would be too long isn't tried
    public function testNamesTooLongToStore()
    {
        $long = str_repeat('a', 60) . '.' . str_repeat('a', 36) . '.com';
        $task = $this->task(array(9 => $long));
        $this->runTask($task);
        $this->assertSame(array(), $task->fetched);
        $this->assertSame(array(array(9, 'name_too_long', 30)), $this->writes($task));

        $almost = str_repeat('b', 60) . '.' . str_repeat('b', 32) . '.com';
        $task = $this->task(array(10 => $almost));
        $this->runTask($task);
        $this->assertSame(array($almost), $task->fetched);
    }

    // At most FIND_BATCH domains a run, and none started with less than FIND_DOMAIN_TIME left
    public function testTheBatchAndTimeCaps()
    {
        $domains = array();
        for ($id = 1; $id <= SslFind::FIND_BATCH + 3; $id++) $domains[$id] = 'site' . $id . '.com';
        $task = $this->task($domains);
        $this->assertSame(SslFind::FIND_BATCH, $this->runTask($task, 10000)['checked']);

        $this->assertFalse($task->tooShort());

        // out of time before the first domain counts as too little time, which Run Now reports
        $task = $this->task($domains);
        $this->assertSame(0, $this->runTask($task, SslFind::FIND_DOMAIN_TIME - 1)['checked']);
        $this->assertTrue($task->tooShort());

        // time the reads take ends the run before a domain that would no longer get both lookups, with nothing written
        $task = $this->task(array(1 => 'site1.com'));
        $task->delay_reads = 0.3;
        $this->assertSame(0, $this->runTask($task, SslFind::FIND_DOMAIN_TIME + 0.2)['checked']);
        $this->assertSame(array(), $task->writes);
        $this->assertSame(array(), $task->fetched);
    }

    // The candidates: live domains with no live certificate, never-checked first, then the longest since their check
    public function testTheCandidateQuery()
    {
        $pdo = new RecordingPdo(array('SELECT d.id' => array(array(array('id' => 9)))));
        $this->assertSame(array(9), SslFind::candidates($pdo, 500));
        $sql = $pdo->log[0]['sql'];
        foreach (array("d.active NOT IN ('0', '10')", 'c.active IN ' . SslList::LIVE_STATUSES, 'f.domain_id IS NULL',
                     'f.hold_until <= :now_hold', 'f.next_due <= :now_due',
                     "ORDER BY IFNULL(f.last_check, '1970-01-01 00:00:00'), d.id", 'LIMIT 500') as $part) {
            $this->assertStringContainsString($part, $sql);
        }
    }

    // A request whose time limit leaves less than a domain's lookups after the run's reserve and the task before it
    public function testTheTimeLimitRule()
    {
        $this->assertTrue(SslFind::fitsTimeLimit(0));
        $this->assertFalse(SslFind::fitsTimeLimit(30));
        $this->assertFalse(SslFind::fitsTimeLimit(50));
        $this->assertTrue(SslFind::fitsTimeLimit(54));
        $this->assertTrue(SslFind::fitsTimeLimit(300));

        // the note follows the flag cron.php sets and clears
        SslFind::noteTimeLimit(true);
        $this->assertTrue(SslFind::timeLimitNoted());
        SslFind::noteTimeLimit(false);
        $this->assertFalse(SslFind::timeLimitNoted());

        // the messages' figures come from the rules: a scheduled run's, and Run Now's after its reserve and start
        $this->assertSame(54, SslFind::minimumTimeLimit(SslFind::FIND_DOMAIN_TIME));
        $this->assertSame(34, SslFind::minimumTimeLimit(SslFind::FIND_SUBDOMAIN_TIME));
        $this->assertSame(30, SslFind::minimumRunNowLimit(SslFind::FIND_SHORT_DOMAIN_TIME));
        $this->assertSame(22, SslFind::minimumRunNowLimit(SslFind::FIND_SUBDOMAIN_TIME));
        // Run Now's shorter start is two of SslLookup's shortest lookups, each with its handover
        $this->assertEquals(2 * (SslLookup::MIN_LOOKUP_TIME + SslFind::FIND_HANDOVER), SslFind::FIND_SHORT_DOMAIN_TIME);
    }

    // A task whose domain lookups need $domain_time (Run Now's FIND_SHORT_DOMAIN_TIME, or a scheduled run's
    // FIND_DOMAIN_TIME), with a clock the fake lookups can move on
    private function timedTask(array $domains, array $codes, $domain_time)
    {
        $task = $this->task($domains, $codes);
        (new \ReflectionProperty(SslFind::class, 'domain_time'))->setValue($task, $domain_time);
        SslLookup::$test_clock = function () use ($task) {
            return $task->now();
        };
        return $task;
    }

    // Fake lookups that each use up their whole deadline ($overrun seconds past it, when given), recording the time
    // left and the time given to each host: array(host, seconds it was given, seconds left after it to the run's
    // deadline)
    private function slowLookups(StubSslFind $task, array $codes, $deadline, &$given, $overrun = 0)
    {
        SslLookup::$test_fetch = function ($host, $lookup_deadline) use ($task, $codes, $deadline, &$given, $overrun) {
            $task->fetched[] = $host;
            $given[] = array($host, $lookup_deadline - $task->now(), $deadline - $lookup_deadline);
            $task->clock = $lookup_deadline + $overrun;
            return array($codes[$host] ?? 'no_connect', array('host' => $host));
        };
    }

    private function lookUp(StubSslFind $task, $host, $www, $deadline)
    {
        return (new \ReflectionMethod($task, 'lookUp'))->invoke($task, $host, $www, $deadline);
    }

    // Run Now can start a domain with FIND_SHORT_DOMAIN_TIME left, and a scheduled run still needs FIND_DOMAIN_TIME
    public function testRunNowStartsADomainWithItsShorterTime()
    {
        $task = $this->timedTask(array(1 => 'a.com'), array(), SslFind::FIND_SHORT_DOMAIN_TIME);
        $this->assertSame(1, $this->runTask($task, SslFind::FIND_SHORT_DOMAIN_TIME + 0.4)['checked']);
        $this->assertFalse($task->tooShort());

        $task = $this->timedTask(array(1 => 'a.com'), array(), SslFind::FIND_SHORT_DOMAIN_TIME);
        $this->assertSame(0, $this->runTask($task, SslFind::FIND_SHORT_DOMAIN_TIME - 0.5)['checked']);
        $this->assertTrue($task->tooShort());
        $this->assertSame(array(), $task->fetched);

        $task = $this->timedTask(array(1 => 'a.com'), array(), SslFind::FIND_DOMAIN_TIME);
        $this->assertSame(0, $this->runTask($task, 22)['checked']);
        $this->assertTrue($task->tooShort());
    }

    // In Run Now, the bare name's lookup ends early enough to leave its www. name MIN_LOOKUP_TIME and the handover, so
    // www. is still read when the bare name uses all of its time, and with enough time left it gets the full DEADLINE
    public function testRunNowLeavesTheWwwNameItsTime()
    {
        $task = $this->timedTask(array(1 => 'a.com'), array(), SslFind::FIND_SHORT_DOMAIN_TIME);
        $task->clock = 1000.0;
        $deadline = 1000.0 + SslFind::FIND_SHORT_DOMAIN_TIME + 0.1;
        $given = array();
        $this->slowLookups($task, array('a.com' => 'no_connect', 'www.a.com' => 'no_connect'), $deadline, $given);
        $this->assertSame(array('none', 'no_connect'), $this->lookUp($task, 'a.com', 'www.a.com', $deadline));
        $this->assertSame(array('a.com', 'www.a.com'), $task->fetched);
        $this->assertGreaterThanOrEqual(SslLookup::MIN_LOOKUP_TIME + SslFind::FIND_HANDOVER, $given[0][1]);
        $this->assertGreaterThanOrEqual(SslLookup::MIN_LOOKUP_TIME + SslFind::FIND_HANDOVER - 0.000001, $given[0][2]);
        $this->assertGreaterThanOrEqual(SslLookup::MIN_LOOKUP_TIME + SslFind::FIND_HANDOVER - 0.000001, $given[1][1]);

        // with 40 seconds left, the bare name gets the full DEADLINE
        $task = $this->timedTask(array(1 => 'a.com'), array(), SslFind::FIND_SHORT_DOMAIN_TIME);
        $task->clock = 1000.0;
        $given = array();
        $this->slowLookups($task, array(), 1040.0, $given);
        $this->lookUp($task, 'a.com', 'www.a.com', 1040.0);
        $this->assertEqualsWithDelta(SslLookup::DEADLINE, $given[0][1], 0.000001);

        // a bare name that overruns its deadline leaves too little for www., so the domain is held
        $task = $this->timedTask(array(1 => 'a.com'), array(), SslFind::FIND_SHORT_DOMAIN_TIME);
        $task->clock = 1000.0;
        $given = array();
        $this->slowLookups($task, array('a.com' => 'no_connect'), $deadline, $given, 0.5);
        $this->assertSame(array('hold'), $this->lookUp($task, 'a.com', 'www.a.com', $deadline));
        $this->assertSame(array('a.com'), $task->fetched);
    }

    // In Run Now, a timeout from a lookup given less than DEADLINE never becomes the domain's result: with no
    // certificate on either name it holds the domain, while a certificate on www. is still queued, and other results
    // from a shortened lookup are recorded as usual
    public function testRunNowHoldsADomainItsShorterLookupsTimedOut()
    {
        $run = function (array $codes) {
            $task = $this->timedTask(array(1 => 'a.com'), $codes, SslFind::FIND_SHORT_DOMAIN_TIME);
            $given = array();
            $deadline = microtime(true) + SslFind::FIND_SHORT_DOMAIN_TIME + 0.4;
            $this->slowLookups($task, $codes, $deadline, $given);
            $summary = (new \ReflectionMethod($task, 'findEach'))->invoke($task, array(1), $deadline, array('type_id' => 1),
                array('checked' => 0, 'found' => 0, 'held' => 0));
            return array($task, $summary);
        };

        // the bare name timed out, then www. has one: queued under www.
        list($task, $summary) = $run(array('a.com' => 'timeout', 'www.a.com' => 'ok'));
        $this->assertSame(array('checked' => 1, 'found' => 1, 'held' => 0), $summary);
        $this->assertSame(array(array('www.a.com', 1, 'a.com')), $task->queue->added);

        // a shortened timeout and no certificate (an expired one doesn't count): held for an hour, nothing recorded
        foreach (array(array('a.com' => 'timeout', 'www.a.com' => 'no_connect'), array('a.com' => 'timeout', 'www.a.com' => 'expired'),
                     array('a.com' => 'no_connect', 'www.a.com' => 'timeout')) as $codes) {
            list($task, $summary) = $run($codes);
            $this->assertSame(array('checked' => 1, 'found' => 0, 'held' => 1), $summary, json_encode($codes));
            $this->assertSame(array(array(1, 'hold', 1)), $this->writes($task), json_encode($codes));
        }

        // other results of shortened lookups are recorded for FIND_RECHECK_DAYS
        list($task, $summary) = $run(array('a.com' => 'no_dns', 'www.a.com' => 'no_dns'));
        $this->assertSame(array('checked' => 1, 'found' => 0, 'held' => 0), $summary);
        $this->assertSame(array(array(1, 'no_dns', 30)), $this->writes($task));
    }

    // A scheduled run keeps today's rule near the boundary: www. is tried with 10.4 seconds left, and its timeout leaves
    // the bare name's result to be recorded, with no hold
    public function testAScheduledRunKeepsItsLookupRule()
    {
        $task = $this->task(array(1 => 'a.com'), array('a.com' => 'no_connect', 'www.a.com' => 'timeout'));
        $given = array();
        SslLookup::$test_fetch = function ($host, $deadline) use ($task, &$given) {
            $task->fetched[] = $host;
            $given[] = $deadline - microtime(true);
            return array($host === 'a.com' ? 'no_connect' : 'timeout', array('host' => $host));
        };
        $this->assertSame(array('none', 'no_connect'), $this->lookUp($task, 'a.com', 'www.a.com', microtime(true) + 10.4));
        $this->assertSame(array('a.com', 'www.a.com'), $task->fetched);
        $this->assertLessThan(SslLookup::DEADLINE, $given[1]);
        $this->assertSame(0, $task->clock_reads);
    }

    // run() picks the domain time for Run Now and for a scheduled run, and the mixed loop uses it too
    public function testRunPicksTheDomainTime()
    {
        $task = $this->runnableTask(array(4 => 'd.com'), array(9));
        $task->run(true);
        $this->assertSame(SslFind::FIND_SHORT_DOMAIN_TIME, (new \ReflectionProperty(SslFind::class, 'domain_time'))->getValue($task));
        $task->run();
        $this->assertSame(SslFind::FIND_DOMAIN_TIME, (new \ReflectionProperty(SslFind::class, 'domain_time'))->getValue($task));

        // domains and subdomains due, with the domain going first: Run Now's 22 seconds check the domain
        file_put_contents(DIR_TEMP . '/' . SslFind::LAST_GROUP_FILE, 's');
        $task = $this->runnableTask(array(4 => 'd.com'), array(9));
        $task->budget = 22;
        $summary = $task->run(true);
        $this->assertSame(array('d.com', 'www.d.com'), $task->fetched);
        $this->assertSame(1, $summary['checked']);
        $this->assertFalse($task->tooShort());
    }

    // A Run Now too short with nothing due says nothing is due (no time limit message), while a scheduled run in the
    // same state is still too short, since cron.php's note and turn read it. With something due, Run Now's message
    // gives the figure for what was due.
    public function testRunNowsTimeLimitMessage()
    {
        $task = $this->runnableTask(array(), array());
        $task->budget = 20;
        $this->assertSame(array('checked' => 0, 'found' => 0, 'held' => 0), $task->run(true));
        $this->assertFalse($task->tooShort());
        $task->run();
        $this->assertTrue($task->tooShort());

        // domains due: Run Now needs a 30-second limit
        $task = $this->runnableTask(array(4 => 'd.com'), array());
        $task->budget = 20;
        $task->run(true);
        $this->assertTrue($task->tooShort());
        $this->assertSame("PHP's time limit (max_execution_time) is too short for this task, so nothing was checked. Raise it to at least 30 seconds, then try again.",
            $task->tooShortMessage(20));
        $this->assertSame("This task ran out of time before its first lookup, so nothing was checked. Try again, or raise PHP's time limit (max_execution_time) if this keeps happening.",
            $task->tooShortMessage(30));
        $this->assertSame('This task ran out of time before its first lookup, so nothing was checked. Try again in a few minutes.',
            $task->tooShortMessage(0));

        // only subdomains due: 22 seconds, and with domains due too, a domain's 30
        $task = $this->runnableTask(array(), array(9));
        $task->budget = 10;
        $task->run(true);
        $this->assertTrue($task->tooShort());
        $this->assertStringContainsString('at least 22 seconds', $task->tooShortMessage(20));
        $task = $this->runnableTask(array(4 => 'd.com'), array(9));
        $task->budget = 10;
        $task->run(true);
        $this->assertStringContainsString('at least 30 seconds', $task->tooShortMessage(20));
    }

    // A StubSslFind that run() can run: these domains (id => name) and subdomain ids are due, the task can run, and the
    // queue has its choices
    private function runnableTask(array $domains, array $subdomain_ids)
    {
        $pdo = new RecordingPdo(array(
            'LEFT JOIN ssl_find_status' => array(array_map(function ($id) {
                return array('id' => $id);
            }, array_keys($domains))),
            'LEFT JOIN ssl_find_subdomain_status' => array(array_map(function ($id) {
                return array('id' => $id);
            }, $subdomain_ids))));
        (new \ReflectionProperty(Subdomains::class, 'available'))->setValue(null, array(spl_object_id($pdo) => true));
        $task = $this->task($domains);
        $task->deeb = (object) array('cnxx' => $pdo);
        return $task;
    }

    // budget() gives Run Now at least FIND_SHORT_DOMAIN_TIME with PHP's default 30-second limit, half a second in
    public function testRunNowsBudgetFitsADomainInThirtySeconds()
    {
        $task = $this->task(array());
        $started = microtime(true);
        $saved = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $_SERVER['REQUEST_TIME_FLOAT'] = $started - 0.5;
        try {
            $this->assertGreaterThanOrEqual(SslFind::FIND_SHORT_DOMAIN_TIME, $task->budgetFor($started, true, 30));
            $this->assertLessThan(SslFind::FIND_DOMAIN_TIME, $task->budgetFor($started, true, 30));
        } finally {
            $_SERVER['REQUEST_TIME_FLOAT'] = $saved;
        }
    }

    // cron.php's recorded time limit, and the warning when the task is turned on
    public function testTheCronTimeLimitRecordAndTheTurnOnWarning()
    {
        $path = DIR_TEMP . '/' . SslFind::CRON_LIMIT_FILE;
        $this->assertNull(SslFind::cronTimeLimit());
        SslFind::noteCronTimeLimit(30);
        $this->assertSame(30, SslFind::cronTimeLimit());
        SslFind::noteCronTimeLimit(0);
        $this->assertSame(0, SslFind::cronTimeLimit());
        foreach (array('', 'abc') as $bad) {
            file_put_contents($path, $bad);
            $this->assertNull(SslFind::cronTimeLimit(), $bad);
        }
        SslFind::noteCronTimeLimit(30);
        touch($path, time() - Scheduler::CRON_STALE_SECONDS - 60);
        $this->assertNull(SslFind::cronTimeLimit());
        // a link left at the record's name is replaced, not followed, and no temporary file is left behind
        $other = DIR_TEMP . '/other-file';
        file_put_contents($other, 'keep');
        @unlink($path);
        symlink($other, $path);
        SslFind::noteCronTimeLimit(30);
        $this->assertFalse(is_link($path));
        $this->assertSame('keep', file_get_contents($other));
        $this->assertSame(30, SslFind::cronTimeLimit());
        $this->assertSame(array(), glob($path . '.*.tmp'));

        $due = function (array $domain_ids, array $subdomain_ids) {
            $pdo = new RecordingPdo(array(
                'LEFT JOIN ssl_find_status' => array(array_map(function ($id) {
                    return array('id' => $id);
                }, $domain_ids)),
                'LEFT JOIN ssl_find_subdomain_status' => array(array_map(function ($id) {
                    return array('id' => $id);
                }, $subdomain_ids))));
            (new \ReflectionProperty(Subdomains::class, 'available'))->setValue(null, array(spl_object_id($pdo) => true));
            return $pdo;
        };
        $domain = 'The last run of cron.php had a time limit (max_execution_time) too short for Find Missing SSL Certificates to run reliably. It needs a limit of at least 54 seconds, or a cron job that runs cron.php from the command line, where PHP has no time limit by default.';
        $subdomain = str_replace('54 seconds', '34 seconds', $domain);

        // no record, or no limit
        @unlink($path);
        $this->assertSame('', SslFind::timeLimitWarning($due(array(1), array())));
        SslFind::noteCronTimeLimit(0);
        $this->assertSame('', SslFind::timeLimitWarning($due(array(1), array())));

        SslFind::noteCronTimeLimit(30);
        $this->assertSame($domain, SslFind::timeLimitWarning($due(array(1), array())));
        $this->assertSame($subdomain, SslFind::timeLimitWarning($due(array(), array(2))));
        SslFind::noteCronTimeLimit(35);
        $this->assertSame('', SslFind::timeLimitWarning($due(array(), array(2))));
        // nothing due yet: a domain's figure, since new domains become due
        SslFind::noteCronTimeLimit(40);
        $this->assertSame($domain, SslFind::timeLimitWarning($due(array(), array())));
        // a database it can't read never stops the task being turned on
        $this->assertSame('', SslFind::timeLimitWarning(new RecordingPdo(array('LEFT JOIN ssl_find_status' => new \RuntimeException('lost')))));
        // with cron.php's flag set, the row's note says it instead
        SslFind::noteTimeLimit(true);
        $this->assertSame('', SslFind::timeLimitWarning($due(array(1), array())));
        SslFind::noteTimeLimit(false);

        foreach (array($domain, $subdomain, SslFind::timeLimitNote()) as $message) {
            $this->assertStringEndsWith('.', $message);
        }
        $this->assertStringContainsString('at least 54 seconds', SslFind::timeLimitNote());
    }

    // The time limit wiring: cron.php records its limit after recording its run, update.php warns only when Enable
    // turned the task on from off, or Enable All turned it on, and Run Now's message comes from the run
    public function testTheTimeLimitWiring()
    {
        // cron.php records its run, then runs the tasks through DomainMOD\TaskRunner, which notes the limit after any
        // stopped attempt is recorded and the limit raised (see Scheduler::raiseCronTimeLimit())
        $cron = file_get_contents(DIR_ROOT . '/cron.php');
        $recorded = strpos($cron, '$schedule->recordCronRun();');
        $runner = strpos($cron, '->runDue();');
        $outside_demo = strpos($cron, "} elseif (DEMO_INSTALLATION == false) {");
        foreach (array($recorded, $runner, $outside_demo) as $found) $this->assertNotFalse($found);
        $this->assertLessThan($runner, $recorded);
        $this->assertGreaterThan($outside_demo, $recorded);
        $runner = file_get_contents(DIR_ROOT . '/classes/DomainMOD/TaskRunner.php');
        $stopped = strpos($runner, '$faulted_ids = $schedule->clearStoppedTasks();');
        $raised = strpos($runner, '$schedule->raiseCronTimeLimit();');
        $noted = strpos($runner, '$this->noteCronTimeLimit();');
        foreach (array($stopped, $raised, $noted) as $found) $this->assertNotFalse($found);
        $this->assertTrue($stopped < $raised && $raised < $noted);
        $this->assertStringContainsString('SslFind::noteCronTimeLimit();', $runner);

        $update = file_get_contents(DIR_ROOT . '/admin/scheduler/update.php');
        $this->assertStringContainsString("\$find_warning = \$enable && !empty(\$counts['ssl_find_enabled']) ? DomainMOD\\SslFind::timeLimitWarning(\$pdo) : '';", $update);
        $this->assertStringContainsString("\$find_warning = (\$task->slug ?? '') === 'ssl-find' && (int) \$task->active === 0 ? DomainMOD\\SslFind::timeLimitWarning(\$pdo) : '';", $update);
        $this->assertSame(2, substr_count($update, "\$_SESSION['s_message_warning'] = (\$_SESSION['s_message_warning'] ?? '') . htmlspecialchars(\$find_warning, ENT_QUOTES, 'UTF-8') . '<BR>';"));
        // Enable's warning comes after the task is turned on, so it never stops it
        $enable = substr($update, strpos($update, "} elseif (\$a == 'e') {"));
        $saved = strpos($enable, "\$history_task_save(\$stmt, array('active'));");
        $warned = strpos($enable, '$find_warning = (');
        $this->assertNotFalse($saved);
        $this->assertNotFalse($warned);
        $this->assertLessThan($warned, $saved);
    }

    // Before the 5.0.0 update, or with a queue table missing its column, the task isn't ready
    public function testNotReadyBeforeTheUpdate()
    {
        $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '4.27.0')))));
        $this->assertFalse(SslFind::isReady($pdo));
        $this->assertSame('', SslFind::notReadyReason($pdo));

        SslFind::resetReady();
        $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
            'INFORMATION_SCHEMA' => array(array(array('n' => count(SslFind::STATUS_COLUMNS) + 1)))));
        $this->assertFalse(SslFind::statusAvailable($pdo));
    }

    // The queue keeps bound rows apart: a person's paste or Retry Failed never picks or upgrades one
    public function testTheQueueKeepsBoundRowsApart()
    {
        $pdo = new RecordingPdo(array('INFORMATION_SCHEMA' => array(array(array('n' => 2)))));
        $queue = Instance::withoutConstructor(SslQueue::class, array('deeb' => (object) array('cnxx' => $pdo)));
        (new \ReflectionMethod($queue, 'unfinishedRows'))->invoke($queue, 'example.com');
        $select = $pdo->statementsWith('FROM ssl_queue')[0];
        $this->assertStringContainsString('AND bound_domain_id = :bound_domain_id', $select['sql']);
        $this->assertSame(0, $select['params']['bound_domain_id']);

        (new \ReflectionMethod($queue, 'upgradeRow'))->invoke($queue, 5, 'example.com', array('owner_id' => 0, 'account_id' => 0,
            'provider_id' => 0, 'type_id' => 1, 'cat_id' => 0, 'ip_id' => 0), 2, '2026-11-26 00:00:00');
        $this->assertStringContainsString("AND bound_domain_id = '0'", $pdo->statementsWith('UPDATE ssl_queue')[0]['sql']);

        // before the columns exist, the queries are as they were
        SslQueue::resetBoundColumns();
        $pdo = new RecordingPdo(array('INFORMATION_SCHEMA' => array(array(array('n' => 1)))));
        $queue = Instance::withoutConstructor(SslQueue::class, array('deeb' => (object) array('cnxx' => $pdo)));
        (new \ReflectionMethod($queue, 'unfinishedRows'))->invoke($queue, 'example.com');
        $this->assertStringNotContainsString('bound_domain_id', $pdo->statementsWith('FROM ssl_queue')[0]['sql']);

        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/SslQueue.php');
        $this->assertStringContainsString("if (\$this->hasBoundColumns()) \$columns .= ', `bound_domain_id`';", $source);
        $this->assertStringContainsString("\$action = \$this->unfinishedRows(\$row->host, (int) \$row->bound_domain_id) ? array('mark') : array('reopen');", $source);
        $this->assertStringContainsString("if (self::isBound(\$row)) return \$row;", $source);
    }

    // Find's queue add: a domain deleted or no longer live while its site was read adds nothing, and a live one's row
    // is bound to it
    public function testTheAddLocksTheDomainFirst()
    {
        $add = function (array $domain_rows) {
            $pdo = new RecordingPdo(array('GET_LOCK' => array(array(array('1'))), 'RELEASE_LOCK' => array(array(array('1'))),
                'FROM `domains`' => array($domain_rows), 'FROM ssl_queue' => array(array())));
            $queue = Instance::withoutConstructor(SslQueue::class, array('deeb' => (object) array('cnxx' => $pdo),
                'log' => new SilentLog(), 'time' => new class {
                    public function stamp()
                    {
                        return '2026-11-26 00:00:00';
                    }
                }));
            $written = array();
            $result = $queue->addForDomain('example.com', 9, 'example.com', array('owner_id' => SslQueue::SAME_AS_DOMAIN,
                'account_id' => 0, 'type_id' => 1, 'cat_id' => SslQueue::SAME_AS_DOMAIN, 'ip_id' => SslQueue::SAME_AS_DOMAIN),
                function () use (&$written) {
                    $written[] = true;
                });
            return array($result, $pdo, $written);
        };

        foreach (array(array(), array(array('active' => '0')), array(array('active' => '10'))) as $rows) {
            list($result, $pdo, $written) = $add($rows);
            $this->assertSame('gone', $result);
            $this->assertSame(array(), $pdo->statementsWith('INSERT INTO ssl_queue'));
            $this->assertSame(array(), $written);
        }

        list($result, $pdo, $written) = $add(array(array('active' => '1')));
        $this->assertSame('added', $result);
        $this->assertSame(array(true), $written);
        $log = array_column($pdo->log, 'sql');
        $domain_at = key(array_filter($log, function ($sql) {
            return strpos($sql, 'FROM `domains`') !== false;
        }));
        $queue_at = key(array_filter($log, function ($sql) {
            return strpos($sql, 'FROM ssl_queue') !== false;
        }));
        $this->assertLessThan($queue_at, $domain_at);
        $this->assertStringContainsString('FOR UPDATE', $log[$domain_at]);
        $this->assertLessThan($domain_at, key(array_filter($log, function ($sql) {
            return $sql === 'START TRANSACTION';
        })));
        $insert = $pdo->statementsWith('INSERT INTO ssl_queue')[0];
        $this->assertSame(9, $insert['params']['bound_domain_id']);
        $this->assertSame(9, $insert['params']['domain_id']);
    }

    // A bound row's match: the fingerprint first, then the same hostname compared exactly as well, so a name that only
    // differs in accents isn't taken for it
    public function testTheBoundMatch()
    {
        $certificates = array(4 => array('münchen.de', 1, 'cd34'), 6 => array('munchen.de', 1, 'ef56'));
        $pdo = $this->certificateTable($certificates);
        $queue = Instance::withoutConstructor(SslQueue::class, array('deeb' => (object) array('cnxx' => $pdo)));
        $match = (new \ReflectionMethod($queue, 'boundMatch'))->invoke($queue, array('fingerprint' => 'ab12', 'host' => 'München.de'));
        $this->assertSame(4, $match);
        $by_name = $pdo->statementsWith('BINARY')[0];
        $this->assertStringContainsString("WHERE (`name` IN (:name_stored, :name_ascii) AND BINARY LOWER(`name`) IN (:exact_stored, :exact_ascii))",
            preg_replace('/\s+/', ' ', $by_name['sql']));
        $this->assertSame('münchen.de', $by_name['params']['exact_stored']);
        $this->assertSame('xn--mnchen-3ya.de', $by_name['params']['exact_ascii']);
        $this->assertCount(1, $pdo->statementsWith('s.fingerprint = :fingerprint'));

        // a fingerprint match wins, and its record is locked before its status row, as every writer locks them
        $certificates = array(2 => array('example.org', 0, 'ab12'), 4 => array('example.com', 1, 'cd34'));
        $pdo = $this->certificateTable($certificates);
        $queue = Instance::withoutConstructor(SslQueue::class, array('deeb' => (object) array('cnxx' => $pdo)));
        $this->assertSame(2, (new \ReflectionMethod($queue, 'boundMatch'))->invoke($queue, array('fingerprint' => 'ab12', 'host' => 'example.com')));
        $log = array_column($pdo->log, 'sql');
        $locked = function ($table) use ($log) {
            return key(array_filter($log, function ($sql) use ($table) {
                return strpos($sql, 'FROM ' . $table . "\n") !== false && strpos($sql, 'FOR UPDATE') !== false;
            }));
        };
        $this->assertNotNull($locked('ssl_certs'));
        $this->assertNotNull($locked('ssl_cert_status'));
        $this->assertLessThan($locked('ssl_cert_status'), $locked('ssl_certs'));
        $this->assertStringNotContainsString('fingerprint =', $log[$locked('ssl_cert_status')]);
        $this->assertStringContainsString('WHERE ssl_id IN (2, 4)', $log[$locked('ssl_cert_status')]);
        // every record either read found is locked in one statement, lowest id first
        $this->assertStringContainsString('WHERE id IN (2, 4)', $log[$locked('ssl_certs')]);
        $this->assertStringContainsString('ORDER BY id', $log[$locked('ssl_certs')]);

        // the status rows are locked by their primary key alone, and only those that exist, so no index gap is locked
        $partial = array(2 => array('example.org', 0, 'ab12'), 4 => array('example.com', 0, null), 9 => array('example.com', 1, 'cd34'));
        $pdo = $this->certificateTable($partial);
        $queue = Instance::withoutConstructor(SslQueue::class, array('deeb' => (object) array('cnxx' => $pdo)));
        $this->assertSame(2, (new \ReflectionMethod($queue, 'boundMatch'))->invoke($queue, array('fingerprint' => 'ab12', 'host' => 'example.com')));
        $status_locks = array_values(array_filter(array_column($pdo->log, 'sql'), function ($sql) {
            return strpos($sql, "FROM ssl_cert_status\n") !== false && strpos($sql, 'FOR UPDATE') !== false;
        }));
        $this->assertCount(1, $status_locks);
        $this->assertStringContainsString('WHERE ssl_id IN (2, 9)', $status_locks[0]);

        // one deleted, or given another certificate, after the snapshot isn't taken
        $snapshot = $certificates;
        $now = array(4 => array('example.com', 1, 'cd34'));
        $pdo = $this->certificateTable($now, $snapshot);
        $queue = Instance::withoutConstructor(SslQueue::class, array('deeb' => (object) array('cnxx' => $pdo)));
        $this->assertSame(4, (new \ReflectionMethod($queue, 'boundMatch'))->invoke($queue, array('fingerprint' => 'ab12', 'host' => 'example.com')));
        $now = array(2 => array('example.org', 0, 'ffff'), 4 => array('example.com', 1, 'cd34'));
        $pdo = $this->certificateTable($now, $snapshot);
        $queue = Instance::withoutConstructor(SslQueue::class, array('deeb' => (object) array('cnxx' => $pdo)));
        $this->assertSame(4, (new \ReflectionMethod($queue, 'boundMatch'))->invoke($queue, array('fingerprint' => 'ab12', 'host' => 'example.com')));
        $this->assertStringContainsString('WHERE id IN (2, 4)', $pdo->statementsWith('FOR UPDATE')[0]['sql']);
    }

    // A database of certificates (id => array(name, status, fingerprint)) answering boundMatch()'s queries as MySQL would
    // (the fingerprint column compares exactly). A null fingerprint is a certificate with no status row, and '' one whose
    // status row has been cleared. The reads that aren't locked can be answered from an older $snapshot of
    // the table, and the locked ones always see the table as it is now.
    private function certificateTable(array &$certificates, $snapshot = null)
    {
        $named = function (array $table, $params) {
            ksort($table);
            $ids = array();
            foreach ($table as $id => $certificate) {
                if (in_array(mb_strtolower($certificate[0], 'UTF-8'), array($params['exact_stored'], $params['exact_ascii']), true)) $ids[] = $id;
            }
            return $ids;
        };
        $listed = function ($sql) {
            preg_match('/IN \(([0-9, ]+)\)/', $sql, $found);
            return array_map('intval', explode(',', $found[1]));
        };
        return new RecordingPdo(array(
            'UPDATE ssl_queue' => array(array(array('changed' => 1))),
            'SELECT' => function ($sql, $params) use (&$certificates, $snapshot, $named, $listed) {
                $old = $snapshot ?? $certificates;
                ksort($old);
                if (strpos($sql, "FROM ssl_cert_status\n") !== false && strpos($sql, 'FOR UPDATE') !== false) {
                    $rows = array();
                    foreach ($listed($sql) as $id) {
                        if (isset($certificates[$id]) && $certificates[$id][2] !== null) $rows[] = array('ssl_id' => $id, 'fingerprint' => $certificates[$id][2]);
                    }
                    return $rows;
                }
                if (strpos($sql, "FROM ssl_cert_status\n") !== false) {
                    return array_map(function ($id) {
                        return array('ssl_id' => $id);
                    }, array_values(array_filter($listed($sql), function ($id) use ($old) {
                        return isset($old[$id]) && $old[$id][2] !== null;
                    })));
                }
                if (strpos($sql, 'FOR UPDATE') !== false) {
                    $same = $named($certificates, $params);
                    $rows = array();
                    foreach ($listed($sql) as $id) {
                        if (isset($certificates[$id])) $rows[] = array('id' => $id, 'active' => $certificates[$id][1],
                            'same_name' => in_array($id, $same, true) ? 1 : 0);
                    }
                    return $rows;
                }
                if (strpos($sql, 's.fingerprint = :fingerprint') !== false) {
                    $found = array();
                    foreach ($old as $id => $certificate) {
                        if ($certificate[2] === $params['fingerprint']) $found[] = array('id' => $id);
                    }
                    return $found;
                }
                if (strpos($sql, 'BINARY') !== false) {
                    return array_map(function ($id) {
                        return array('id' => $id);
                    }, $named($old, $params));
                }
                return array();
            }));
    }

    // Only a live record with the hostname counts as the certificate already being in SSL Certificates, so a renewed
    // certificate on a domain whose record for the hostname is Expired has no match (and importLocked() then adds it as
    // a new record), and the Expired one is only read, while the very certificate on an Expired record is never added
    // twice
    public function testABoundRowsHostnameMatchIsOnlyALiveRecord()
    {
        $match = function (array $certificates, $fingerprint = 'new', $snapshot = null) {
            $pdo = $this->certificateTable($certificates, $snapshot);
            $queue = Instance::withoutConstructor(SslQueue::class, array('deeb' => (object) array('cnxx' => $pdo)));
            $id = (new \ReflectionMethod($queue, 'boundMatch'))->invoke($queue, array('fingerprint' => $fingerprint, 'host' => 'example.com'));
            return array($id, $pdo);
        };

        // only an Expired record (or two) with the hostname: nothing matches, so the import adds a new record, and the
        // Expired ones are only read, never changed
        list($id, $pdo) = $match(array(3 => array('example.com', 0, 'old'), 8 => array('Example.com', 0, 'older')));
        $this->assertSame(0, $id);
        $reread = $pdo->statementsWith('WHERE id IN');
        $this->assertCount(1, $reread);
        $this->assertStringContainsString('WHERE id IN (3, 8)', $reread[0]['sql']);
        $this->assertStringContainsString("SELECT id, active, (`name` IN (:name_stored, :name_ascii) AND BINARY LOWER(`name`) IN (:exact_stored, :exact_ascii)) AS same_name",
            preg_replace('/\s+/', ' ', $reread[0]['sql']));
        $this->assertStringContainsString('FOR UPDATE', $reread[0]['sql']);
        foreach ($pdo->log as $statement) {
            $this->assertStringNotContainsString('UPDATE ssl_certs', $statement['sql']);
        }

        // a live record with the hostname, linked to another domain or none, still counts, alone or with Expired ones
        $this->assertSame(5, $match(array(5 => array('example.com', 1, 'other')))[0]);
        $this->assertSame(5, $match(array(3 => array('example.com', 0, 'old'), 5 => array('example.com', 2, 'other')))[0]);

        // the very certificate, recorded on an Expired record, isn't added a second time
        $this->assertSame(3, $match(array(3 => array('example.com', 0, 'new')))[0]);

        // the locked read sees what was committed after the snapshot: a record marked live, marked Expired, or renamed
        $this->assertSame(3, $match(array(3 => array('example.com', 1, 'old')), 'new', array(3 => array('example.com', 0, 'old')))[0]);
        $this->assertSame(0, $match(array(3 => array('example.com', 0, 'old')), 'new', array(3 => array('example.com', 1, 'old')))[0]);
        $this->assertSame(0, $match(array(3 => array('other.example', 1, 'old')), 'new', array(3 => array('example.com', 0, 'old')))[0]);

        // a match of none goes on to the import's new record
        $source = preg_replace('/\s+/', ' ', file_get_contents(DIR_ROOT . '/classes/DomainMOD/SslQueue.php'));
        $this->assertStringContainsString("\$this->bound_match = \$this->boundMatch(\$details); if (\$this->bound_match > 0) return 'bound_already'; }", $source);

        // an Expired record with the hostname given this very certificate after the snapshot isn't added a second time,
        // whether its status row held another certificate or had been cleared
        $this->assertSame(3, $match(array(3 => array('example.com', 0, 'new')), 'new', array(3 => array('example.com', 0, 'old')))[0]);
        $this->assertSame(3, $match(array(3 => array('example.com', 0, 'new')), 'new', array(3 => array('example.com', 0, '')))[0]);

        // no record with the hostname: nothing to read again
        list($id, $pdo) = $match(array(4 => array('example.org', 1, 'other')));
        $this->assertSame(0, $id);
        $this->assertSame(array(), $pdo->statementsWith('WHERE id IN'));
    }

    // A bound row finishes as already in SSL only when its match still holds once the import's transaction has ended:
    // when the record has been marked Expired or deleted meanwhile, or another one matches now, the row is tried again
    public function testABoundRowFinishesOnlyWhenItsMatchStillHolds()
    {
        $finish = function (array $certificates) {
            $pdo = $this->certificateTable($certificates);
            $queue = Instance::withoutConstructor(SslQueue::class, array('deeb' => (object) array('cnxx' => $pdo), 'log' => new SilentLog(),
                'sanitize' => new Sanitize(), 'bound_match' => 5));
            $row = (object) array('id' => 12, 'attempts' => 0, 'insert_time' => '2026-11-26 10:00:00', 'bound_domain_id' => 9,
                'host' => 'example.com');
            (new \ReflectionMethod($queue, 'finishBoundAlready'))->invoke($queue, $row, 'ok', array('host' => 'example.com',
                'fingerprint' => 'new', 'issuer' => 'Example CA', 'expiry_date' => '2027-06-01'));
            return $pdo->statementsWith('UPDATE ssl_queue');
        };

        $updates = $finish(array(5 => array('example.com', 1, 'other')));
        $this->assertCount(1, $updates);
        $this->assertSame(1, $updates[0]['params']['set_already_in_ssl']);
        $this->assertSame(5, $updates[0]['params']['set_new_ssl_id']);

        // marked Expired, deleted, or another record now matches
        foreach (array(array(5 => array('example.com', 0, 'other')), array(), array(5 => array('example.com', 0, 'other'), 7 => array('example.net', 0, 'new')))
            as $certificates) {
            $updates = $finish($certificates);
            $this->assertCount(1, $updates);
            $this->assertArrayNotHasKey('set_already_in_ssl', $updates[0]['params']);
            $this->assertSame('save_failed', $updates[0]['params']['set_message']);
        }
    }

    // Why the task can't run: SSL Queue Processing off, or a database it can't read
    public function testTheNotReadyReasons()
    {
        $answers = array('SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
            'INFORMATION_SCHEMA' => array(array(array('n' => count(SslFind::STATUS_COLUMNS) + 2))));
        $pdo = new RecordingPdo($answers + array("slug = 'ssl-queue'" => array(array(array('active' => '0')))));
        $this->assertStringStartsWith('Turn on SSL Queue Processing first', SslFind::notReadyReason($pdo));
        $this->assertFalse(SslFind::isReady($pdo));

        SslFind::resetReady();
        $pdo = new RecordingPdo($answers + array("slug = 'ssl-queue'" => new \RuntimeException('lost')));
        $this->assertSame(htmlspecialchars("Find Missing SSL Certificates couldn't check whether it can run. Please try again.",
            ENT_QUOTES, 'UTF-8'), SslFind::notReadyReason($pdo));
        $this->assertFalse(SslFind::isReady($pdo));
    }

    // A bound row's domain has to still need a certificate when it's imported
    public function testABoundRowsDomainIsCheckedAtImport()
    {
        $refusal = function ($domain, $live) {
            $pdo = new RecordingPdo(array('FROM `domains`' => array($domain === null ? array() : array($domain)),
                'FROM ssl_certs' => array($live ? array(array('id' => 3)) : array())));
            $queue = Instance::withoutConstructor(SslQueue::class, array('deeb' => (object) array('cnxx' => $pdo)));
            return (new \ReflectionMethod($queue, 'lockBoundDomain'))->invoke($queue, 7)[0];
        };
        $domain = array('domain' => 'example.com', 'owner_id' => 1, 'cat_id' => 1, 'ip_id' => 1, 'active' => 1);
        $this->assertSame('domain_gone', $refusal(null, false));
        $this->assertSame('domain_not_live', $refusal(array('active' => 10) + $domain, false));
        $this->assertSame('domain_has_cert', $refusal($domain, true));
        $this->assertSame('', $refusal($domain, false));

        $queue = Instance::withoutConstructor(SslQueue::class);
        $this->assertSame('The domain no longer exists.', $queue->getMessage('domain_gone'));
        $this->assertSame('The domain is no longer live.', $queue->getMessage('domain_not_live'));
        $this->assertSame('The domain already has a live SSL certificate.', $queue->getMessage('domain_has_cert'));
        $this->assertSame("The certificate wasn't imported because it has expired.", $queue->getMessage('bound_expired'));
        $this->assertSame('Task Scheduler', SslQueue::addedBy((object) array('created_by' => 0, 'first_name' => null, 'last_name' => null)));

        // the already-in-SSL ending only moves the domain's schedule when no newer check was recorded
        $source = preg_replace('/\s+/', ' ', file_get_contents(DIR_ROOT . '/classes/DomainMOD/SslQueue.php'));
        $this->assertStringContainsString("WHERE domain_id = :domain_id AND last_check <= :insert_time", $source);
        $this->assertStringContainsString("\$completed = \$this->updateRow((int) \$row->id, \$values, \"processing = '1' AND finished = '0'\") === 1;", $source);
    }

    // The task takes its turn after Refresh SSL Certificates, with its own needs, name, and history action
    public function testTheSchedulerKnowsTheTask()
    {
        $tasks = Scheduler::TURN_TASKS;
        $this->assertSame(array_search('ssl-refresh', $tasks, true) + 1, array_search('ssl-find', $tasks, true));
        $this->assertSame(SslFind::FIND_NEEDS, Scheduler::turnNeeds('ssl-find'));
        $this->assertSame(SslFind::TASK_NAME, Scheduler::taskText('ssl-find', 'name', ''));
        $this->assertSame(SslFind::TASK_DESCRIPTION, Scheduler::taskText('ssl-find', 'description', ''));
        $this->assertSame('Find Missing SSL Certificates', ChangeHistoryListColumns::actionNames()['ssl_find']);

        // The scheduled run skips it while it isn't ready, before its turn is noted, and its turn counts only after a
        // run that had time to check a domain (see DomainMOD\SslFindTask, which TaskRunner asks)
        $runner = file_get_contents(DIR_ROOT . '/classes/DomainMOD/TaskRunner.php');
        $guard = strpos($runner, 'if (!$task->readyForSchedule($this->pdo)) return;');
        $early = strpos($runner, 'if ($task->creditsTurnBeforeRun()) Scheduler::noteRan($slug);');
        $late = strpos($runner, 'if (!$task->creditsTurnBeforeRun() && $task->countsAsTurn($result, $withheld)) Scheduler::noteRan($slug);');
        foreach (array($guard, $early, $late) as $found) $this->assertNotFalse($found);
        $this->assertTrue($guard < $early && $early < strpos($runner, '$result = $task->run($context);') && $early < $late);
        $task = new \DomainMOD\SslFindTask();
        $this->assertFalse($task->creditsTurnBeforeRun());
        $this->assertTrue($task->countsAsTurn(\DomainMOD\TaskResult::nothing(array(), array('too_short' => false)), false));
        $this->assertFalse($task->countsAsTurn(\DomainMOD\TaskResult::nothing(array(), array('too_short' => true)), false));
        $this->assertFalse($task->countsAsTurn(\DomainMOD\TaskResult::success(array(), array('too_short' => false)), true));
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/SslFindTask.php');
        $this->assertStringContainsString("SslFind::noteTimeLimit(\$withheld || \$result->fact('too_short'));", $source);
        $this->assertStringContainsString('return SslFind::isReady($pdo, true);', $source);
        // Run Now refuses it with its reason (see TaskRunner::runNow())
        $this->assertStringContainsString('return SslFind::notReadyReason($pdo, true);', $source);
        $this->assertStringContainsString("DomainMOD\\SslFind::notReadyReason(\$pdo)", file_get_contents(DIR_ROOT . '/admin/scheduler/update.php'));
    }

    // The table is the same in the update block and, once its held change lands, install/go.php, and the task is off
    public function testTheTableMatchesTheUpdateAndTheInstaller()
    {
        $table = preg_replace('/\s+/', ' ', trim(SslFind::tableSql()));
        $this->assertStringContainsString('PRIMARY KEY (`domain_id`), KEY `next_due` (`next_due`)', $table);
        $draft = DIR_ROOT . '/.data/release/v5.0.0/v5.0.0-db/update-block.php';
        $updates = (string) file_get_contents(DIR_ROOT . '/_includes/updates/4.24.02-current.inc.php');
        $start = strpos($updates, "if (\$current_db_version === '4.27.0') {");
        $block = is_file($draft) ? (string) file_get_contents($draft) : ($start !== false ? substr($updates, $start) : '');
        if ($block !== '') {
            $flat = preg_replace('/\s+/', ' ', $block);
            $this->assertStringContainsString($table, $flat);
            $this->assertLessThan(strpos($flat, '$pdo->beginTransaction();'), strpos($flat, "ADD `bound_domain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0'"));
            $this->assertStringContainsString("'ssl-find', '128', '0', '0'", $flat);
            $this->assertStringContainsString('DomainMOD\\SslFind::TASK_DESCRIPTION', $block);
        }
        // The update file holds the same table and task row once the 5.0.0 block is in it (the dev preview, and the
        // version bump)
        if ($start !== false) {
            $inserted = preg_replace('/\s+/', ' ', substr($updates, $start));
            $this->assertStringContainsString($table, $inserted);
            $this->assertStringContainsString("'ssl-find', '128', '0', '0'", $inserted);
        }
        $install = preg_replace('/\s+/', ' ', (string) file_get_contents(DIR_ROOT . '/install/go.php'));
        if (strpos($install, '`ssl_find_status`') !== false) {
            $this->assertStringContainsString($table, $install);
            $this->assertSame(2, substr_count($install, "`bound_domain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0'"));
            $this->assertStringContainsString("'ssl-find', '128', '0', '0'", $install);
        }
    }

    // The restore's clean-up: bound rows that aren't a finished success go unless the history was kept, whatever the
    // version, and from 5.0.0 the columns, the table, and the task are put right
    public function testTheRestoreCleanup()
    {
        $database = function ($version, array $tables, $task_exists = true) {
            $rows = array();
            foreach ($tables as $table => $columns) {
                foreach ($columns as $column) $rows[] = array($table, $column);
            }
            return new RecordingPdo(array(
                "COLUMN_NAME = 'db_version'" => array(array(array('n' => 1))),
                'SELECT db_version' => array(array(array('db_version' => $version))),
                "TABLE_NAME = 'change_operations'" => array(array(array('n' => 0))),
                "TABLE_NAME IN ('ssl_find_status', 'ssl_queue', 'ssl_queue_history', 'scheduler')" => array($rows),
                "slug = 'ssl-find'" => array(array(array('n' => $task_exists ? 1 : 0)))));
        };
        $touched = function (RecordingPdo $pdo) {
            $kinds = array();
            foreach ($pdo->log as $entry) {
                foreach (array('DELETE FROM ssl_queue', 'ALTER TABLE `ssl_queue`', 'ALTER TABLE `ssl_queue_history`',
                             'TRUNCATE TABLE `ssl_find_status`', 'CREATE TABLE IF NOT EXISTS `ssl_find_status`',
                             "UPDATE scheduler SET active = '0' WHERE slug = 'ssl-find'") as $kind) {
                    if (strpos($entry['sql'], $kind) !== false) $kinds[] = $kind;
                }
            }
            return $kinds;
        };

        // an older dump that left the newer queue in place: only its bound rows go
        $pdo = $database('4.27.0', array('ssl_queue' => array('id', 'bound_domain_id'), 'scheduler' => array('slug')));
        RestoreRecovery::sslFindCleanup($pdo, 'r1');
        $this->assertSame(array('DELETE FROM ssl_queue'), $touched($pdo));
        $this->assertStringContainsString("NOT (finished = '1' AND failed = '0')", $pdo->statementsWith('DELETE FROM ssl_queue')[0]['sql']);

        // 5.0.0 with a queue table missing its column and no Find table: both are put right, and the task turned off
        $pdo = $database('5.0.0', array('ssl_queue' => array('id', 'bound_domain_id'), 'ssl_queue_history' => array('id'),
            'scheduler' => array('slug')));
        RestoreRecovery::sslFindCleanup($pdo, 'r1');
        $this->assertSame(array('DELETE FROM ssl_queue', 'ALTER TABLE `ssl_queue_history`', 'CREATE TABLE IF NOT EXISTS `ssl_find_status`',
            "UPDATE scheduler SET active = '0' WHERE slug = 'ssl-find'"), $touched($pdo));

        // the history was kept: nothing is deleted or emptied
        RestoreRecovery::writeResult(array('restore_id' => 'r1', 'reason' => ''));
        $pdo = $database('5.0.0', array('ssl_queue' => array('id', 'bound_domain_id'), 'ssl_queue_history' => array('bound_domain_id'),
            'ssl_find_status' => SslFind::STATUS_COLUMNS, 'scheduler' => array('slug')));
        RestoreRecovery::sslFindCleanup($pdo, 'r1');
        $this->assertSame(array(), $touched($pdo));
    }

} //@formatter:on

/*
 * SslFind with its database steps replaced: the domains (id => name) and the queue's waiting hosts are given, and the
 * schedule writes are recorded
 */
class StubSslFind extends SslFind
{
    public $domains = array();
    public $waiting = array();
    public $writes = array();
    public $fetched = array();

    public $delay_reads = 0;
    // The clock lookUpShort() reads (the real one while it's null), and the run's budget (budget()'s while it's null)
    public $clock = null;
    public $clock_reads = 0;
    public $budget = null;

    public function now()
    {
        $this->clock_reads++;
        return $this->clock ?? microtime(true);
    }

    public function budget($started, $run_now = false, $max_execution_time = null)
    {
        return $this->budget ?? parent::budget($started, $run_now, $max_execution_time);
    }

    // budget() itself, for its test
    public function budgetFor($started, $run_now, $max_execution_time)
    {
        return parent::budget($started, $run_now, $max_execution_time);
    }

    protected function canRun(\PDO $pdo)
    {
        return true;
    }

    protected function readDomain($domain_id)
    {
        if ($this->delay_reads > 0) usleep((int) ($this->delay_reads * 1000000));
        return isset($this->domains[$domain_id]) ? (object) array('id' => $domain_id, 'domain' => $this->domains[$domain_id]) : null;
    }

    public function readStatus($domain_id)
    {
        return null;
    }

    protected function hostWaiting(array $hosts)
    {
        return (bool) array_intersect($hosts, $this->waiting);
    }

    protected function writeStatus($domain_id, $revision, array $columns, $bump, $pdo = null)
    {
        $this->writes[] = array($domain_id, $revision, $columns, $bump);
    }
}

// The queue's add for StubSslFind: it answers as given, and runs the task's write as the real add does
class StubFindQueue
{
    public $added = array();

    public function taskChoices()
    {
        return array('type_id' => 1);
    }

    protected $answer;

    public function __construct($answer)
    {
        $this->answer = $answer;
    }

    public function addForDomain($host, $domain_id, $domain_name, $choices, callable $after_add)
    {
        if ($this->answer !== 'added') return $this->answer;
        $this->added[] = array($host, $domain_id, $domain_name);
        call_user_func($after_add, new RecordingPdo());
        return 'added';
    }
}
