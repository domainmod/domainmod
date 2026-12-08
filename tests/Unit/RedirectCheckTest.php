<?php
/**
 * /tests/Unit/RedirectCheckTest.php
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

use DomainMOD\RedirectCheck;
use DomainMOD\Tests\Support\PublicResolver;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/*
 * RedirectCheck without a database or the network: Redirects To's stored form and its errors, resolving and keeping a
 * site's Location, following a start through scripted responses (RedirectCheck::$test_request, with PublicResolver
 * standing in for DNS, so no request ever leaves the test), combining the two starts, the state machine, and the
 * table's one definition in install/go.php and the draft update block.
 */
class RedirectCheckTest extends TestCase
{
    private $time = 1000000.0;
    // Each test's clock starts after the last one's, so the per-address pacing an earlier test recorded never waits
    private static $base = 1000000.0;

    protected function setUp(): void
    {
        self::$base += 1000000;
        $this->time = self::$base;
        PublicResolver::install();
        // Each read of the clock moves it on, so the per-address pacing never waits
        RedirectCheck::$test_clock = function () {
            return $this->time += 2;
        };
    }

    protected function tearDown(): void
    {
        RedirectCheck::$test_request = null;
        RedirectCheck::$test_clock = null;
        RedirectCheck::$test_destination = null;
        \DomainMOD\HttpClient::clearDeadline();
        PublicResolver::uninstall();
    }

    // Follows one start with $answers, a list of responses for each request in turn, and returns the outcome
    private function follow($scheme, $target, $type, array $answers, array &$asked = array())
    {
        RedirectCheck::$test_request = function ($url) use (&$answers, &$asked) {
            $asked[] = $url;
            return array_shift($answers) ?? array('code' => 'no_connect');
        };
        return $this->checker()->followStart($scheme, 'example.com', $target, $type, $this->time + 1000);
    }

    // A check with the Redirect switch on (it's read from the settings, which a RecordingPdo doesn't have)
    private function checker()
    {
        return new class(new RecordingPdo()) extends RedirectCheck {
            public function switchedOn($lock = false, $strict = false)
            {
                return true;
            }
        };
    }

    public function testTargetsAreStoredInOneAsciiForm()
    {
        $this->assertSame(array('', 'https://www.example.net/landing'), RedirectCheck::normalizeTarget('HTTPS://WWW.Example.NET:443/landing'));
        $this->assertSame(array('', 'http://example.net/'), RedirectCheck::normalizeTarget('http://example.net'));
        $this->assertSame(array('', 'https://example.net:8443/a?b=c'), RedirectCheck::normalizeTarget('https://example.net:8443/a?b=c'));
        $this->assertSame(array('', 'example.net'), RedirectCheck::normalizeTarget(' Example.NET. '));
        $this->assertSame(array('', 'xn--bcher-kva.example'), RedirectCheck::normalizeTarget('bücher.example'));
        $this->assertSame(array('', 'https://example.net/caf%C3%A9?q=%20'), RedirectCheck::normalizeTarget('https://example.net/café?q=%20'));
        $this->assertSame(array('', ''), RedirectCheck::normalizeTarget(''));
    }

    public function testTargetsThatCantBeStoredAreRefused()
    {
        $this->assertSame('scheme', RedirectCheck::normalizeTarget('ftp://example.net/')[0]);
        $this->assertSame('scheme', RedirectCheck::normalizeTarget('example.net/path')[0]);
        $this->assertSame('credentials', RedirectCheck::normalizeTarget('https://user:pass@example.net/')[0]);
        $this->assertSame('fragment', RedirectCheck::normalizeTarget('https://example.net/#top')[0]);
        $this->assertSame('spaces', RedirectCheck::normalizeTarget('https://example.net/a b')[0]);
        $this->assertSame('host', RedirectCheck::normalizeTarget('https://exa_mple/')[0]);
        $this->assertSame('too_long', RedirectCheck::normalizeTarget('https://example.net/' . str_repeat('a', 2100))[0]);
        foreach (array('scheme', 'host', 'credentials', 'fragment', 'spaces', 'too_long', 'self', 'empty') as $code) {
            $this->assertNotSame('', RedirectCheck::targetErrorMessage($code), $code);
        }
    }

    public function testADomainCantRedirectToItself()
    {
        $this->assertTrue(RedirectCheck::pointsAtItself('example.com', 'example.com'));
        $this->assertTrue(RedirectCheck::pointsAtItself('https://www.example.com/landing', 'EXAMPLE.com'));
        $this->assertFalse(RedirectCheck::pointsAtItself('https://shop.example.com/', 'example.com'));
        $this->assertFalse(RedirectCheck::pointsAtItself('', 'example.com'));

        $post = array('new_redirect_on' => '1', 'new_redirect_url' => 'www.example.com', 'new_redirect_type' => '1');
        $this->assertSame(array('self', '', 1), RedirectCheck::postedSettings($post, 'example.com'));
        $post['new_redirect_url'] = 'example.net';
        $this->assertSame(array('', 'example.net', 1), RedirectCheck::postedSettings($post, 'example.com'));
        // The switch off saves no redirect, whatever the field holds, and on with nothing typed asks for an address
        $this->assertSame(array('', '', 0), RedirectCheck::postedSettings(array('new_redirect_url' => 'bad url'), 'example.com'));
        $this->assertSame('empty', RedirectCheck::postedSettings(array('new_redirect_on' => '1'), 'example.com')[0]);
        $this->assertSame(0, RedirectCheck::postedType('9'));
        $this->assertSame(2, RedirectCheck::postedType('2'));
    }

    public function testLocationsResolveAgainstTheAddressTheyCameFrom()
    {
        $base = 'http://example.com/a/b';
        $this->assertSame('https://example.net/', RedirectCheck::buildUrl(RedirectCheck::resolveLocation($base, 'https://example.net')));
        $this->assertSame('http://example.com/c', RedirectCheck::buildUrl(RedirectCheck::resolveLocation($base, '/c')));
        $this->assertSame('http://example.com/a/c?d=1', RedirectCheck::buildUrl(RedirectCheck::resolveLocation($base, 'c?d=1')));
        $this->assertSame('http://example.com/c', RedirectCheck::buildUrl(RedirectCheck::resolveLocation($base, '../c')));
        $this->assertSame('http://www.example.com/', RedirectCheck::buildUrl(RedirectCheck::resolveLocation($base, '//www.example.com')));
        $this->assertSame('http://example.com/a/b?x', RedirectCheck::buildUrl(RedirectCheck::resolveLocation($base, '?x')));
        // A fragment is dropped, and anything unreadable is null
        $this->assertSame('https://example.net/', RedirectCheck::buildUrl(RedirectCheck::resolveLocation($base, 'https://example.net/#x')));
        foreach (array('', 'ftp://example.net/', "https://example.net/\r\nX: y", 'https://a b/', 'https://user@example.net/') as $bad) {
            $this->assertNull(RedirectCheck::resolveLocation($base, $bad), $bad);
        }
        $this->assertSame('/a/g', RedirectCheck::removeDotSegments('/a/b/c/./../../g'));
        $this->assertSame('/', RedirectCheck::removeDotSegments('/..'));
    }

    // Only a reduced form of a site's address is kept, so a one-time token in a path or query is never stored
    public function testOnlyTheKeptFormOfAnAddressIsStored()
    {
        $url = RedirectCheck::resolveLocation('http://example.com/', 'https://sso.example.org/login?token=secret');
        $this->assertSame('https://sso.example.org/(path not shown) (query string not shown)', RedirectCheck::keptForm($url, 'example.net'));
        $root = RedirectCheck::resolveLocation('http://example.com/', 'https://example.org/');
        $this->assertSame('https://example.org/', RedirectCheck::keptForm($root, 'example.net'));
        // A match is kept as the target has it, and a bare-host match as its scheme and host alone
        $exact = RedirectCheck::resolveLocation('http://example.com/', 'https://www.example.net/landing');
        $this->assertSame('https://www.example.net/landing', RedirectCheck::keptForm($exact, 'https://www.example.net/landing'));
        $this->assertSame('https://www.example.net', RedirectCheck::keptForm($exact, 'www.example.net'));
        $this->assertTrue(RedirectCheck::matchesTarget($exact, 'www.example.net'));
        $this->assertFalse(RedirectCheck::matchesTarget($exact, 'example.net'));
        $this->assertFalse(RedirectCheck::matchesTarget($exact, 'https://www.example.net/other'));
        $this->assertStringNotContainsString('secret', RedirectCheck::trace(array(array(RedirectCheck::keptForm($url, 'example.net'), 302)), ''));
    }

    public function testAStartIsFollowedOnTheDomainsOwnNamesToTheTarget()
    {
        $asked = array();
        $outcome = $this->follow('http', 'https://www.example.net/landing', RedirectCheck::TYPE_PERMANENT, array(
            array('status' => 301, 'locations' => array('https://example.com/')),
            array('status' => 308, 'locations' => array('/go?id=42')),
            array('status' => 301, 'locations' => array('https://www.example.net/landing'))), $asked);
        $this->assertSame('ok', $outcome['result']);
        $this->assertSame(301, $outcome['status']);
        $this->assertSame('https://www.example.net/landing', $outcome['stopped_at']);
        $this->assertCount(3, $outcome['hops']);
        // It asks for exactly the path and query the site gave, and never requests the target
        $this->assertSame(array('http://example.com/', 'https://example.com/', 'https://example.com/go?id=42'), $asked);
        // The hidden path is set off from the address by a space when it's shown, but stored without one
        $this->assertSame('http://example.com/ → 301 → https://example.com/ → 308 → https://example.com/ (path not shown) (query string not shown) → 301 → https://www.example.net/landing',
            RedirectCheck::trace($outcome['hops'], $outcome['stopped_at']));
        $this->assertSame('https://example.com/(path not shown) (query string not shown)', $outcome['hops'][2][0]);
    }

    public function testEachWayAStartCanEnd()
    {
        $target = 'example.net';
        $this->assertSame('wrong_type', $this->follow('http', $target, RedirectCheck::TYPE_TEMPORARY,
            array(array('status' => 301, 'locations' => array('https://example.net/x'))))['result']);
        $this->assertSame('wrong_target', $this->follow('http', $target, RedirectCheck::TYPE_ANY,
            array(array('status' => 302, 'locations' => array('https://elsewhere.example/'))))['result']);
        $this->assertSame('no_redirect', $this->follow('http', $target, RedirectCheck::TYPE_ANY, array(array('status' => 200)))['result']);
        $this->assertSame('bad_location', $this->follow('http', $target, RedirectCheck::TYPE_ANY, array(array('status' => 301)))['result']);
        $this->assertSame('bad_location', $this->follow('http', $target, RedirectCheck::TYPE_ANY,
            array(array('status' => 301, 'locations' => array('https://example.net/', 'https://example.net/'))))['result']);
        $this->assertSame('cert_error', $this->follow('https', $target, RedirectCheck::TYPE_ANY, array(array('code' => 'cert_error')))['result']);
        $this->assertSame('timeout', $this->follow('http', $target, RedirectCheck::TYPE_ANY, array(array('code' => 'timeout')))['result']);
        $loop = array_fill(0, 6, array('status' => 302, 'locations' => array('http://www.example.com/')));
        $asked = array();
        $this->assertSame('too_many', $this->follow('http', $target, RedirectCheck::TYPE_ANY, $loop, $asked)['result']);
        $this->assertCount(RedirectCheck::MAX_REQUESTS, $asked);
        // An HTTPS to HTTP hop with details in the address isn't followed
        $this->assertSame('downgrade', $this->follow('https', $target, RedirectCheck::TYPE_ANY,
            array(array('status' => 301, 'locations' => array('http://example.com/account?id=1'))))['result']);
        // A later request with no answer has no status, so an earlier hop's 301 isn't shown beside its failure
        $failed = $this->follow('http', $target, RedirectCheck::TYPE_ANY,
            array(array('status' => 301, 'locations' => array('/next')), array('code' => 'no_connect')));
        $this->assertSame('no_connect', $failed['result']);
        $this->assertSame(0, $failed['status']);
        $this->assertCount(1, $failed['hops']);
    }

    // One start through the local test server with $options, the public address's checked destination swapped for it
    private function wire(array $options, $target = 'example.net')
    {
        $server = \DomainMOD\Tests\Support\LocalServer::start('http', $options);
        try {
            RedirectCheck::$test_destination = function ($destination) use ($server) {
                $local = clone $destination;
                $local->addresses = array('127.0.0.1');
                return array($local, $server->port);
            };
            return $this->checker()->followStart('http', 'example.com', $target, RedirectCheck::TYPE_ANY, $this->time + 1000);
        } finally {
            $server->stop();
        }
    }

    // On the wire: an interim 103 block's Location is replaced by the final block's, and a valid 301 whose headers pass
    // 16 KB is a counted bad_response
    #[RunInSeparateProcess]
    public function testInterimBlocksAndOversizedHeadersOnTheWire()
    {
        define('DEBUG_MODE', 0);
        $outcome = $this->wire(array('status' => 301, 'location' => 'https://example.net/', 'interim' => 'https://elsewhere.example/'));
        $this->assertSame(array('ok', 301), array($outcome['result'], $outcome['status']));
        $big = $this->wire(array('status' => 301, 'location' => 'https://example.net/', 'padding' => 17000));
        $this->assertSame('bad_response', $big['result']);
        $this->assertTrue(RedirectCheck::isCountedFailure('bad_response'));
        $this->assertSame('ok', $this->wire(array('status' => 301, 'location' => 'https://example.net/', 'padding' => 15000))['result']);
        // A site that closes before the body it announced still answered (cURL error 18)
        $this->assertSame('ok', $this->wire(array('status' => 301, 'location' => 'https://example.net/', 'short_body' => true))['result']);
    }

    /*
     * The scheduled run with the switch on when it starts but off once the locks are held: nothing is contacted, nothing
     * counts as checked, Run Now says the switch is off, and both locks are let go. In its own process, since the lock
     * names read DB_NAME and logging reads DEBUG_MODE.
     */
    #[RunInSeparateProcess]
    public function testTheRunStopsWhenTheSwitchIsOffUnderTheLocks()
    {
        define('DEBUG_MODE', 0);
        define('DB_NAME', 'domainmod_test');
        $asked = array();
        RedirectCheck::$test_request = function ($url) use (&$asked) {
            $asked[] = $url;
            return array('status' => 301, 'locations' => array('https://example.net/'));
        };
        RedirectCheck::$test_time_limit = 0;
        $check = new class(new RecordingPdo(array('FROM domains AS d' => array(array(array('id' => 7), array('id' => 8)))))) extends RedirectCheck {
            public $switch = array(true, false);
            public $taken = array();
            public $released = array();
            public function switchedOn($lock = false, $strict = false)
            {
                return (bool) array_shift($this->switch);
            }
            protected function takeLock($name, $wait)
            {
                $this->taken[] = $name;
                return true;
            }
            protected function releaseLock($name)
            {
                $this->released[] = $name;
            }
            public function readDomain($domain_id, $lock = false)
            {
                return array('id' => (int) $domain_id, 'domain' => 'example.com', 'active' => '1', 'redirect_url' => 'example.net',
                    'redirect_type' => 0, 'redirect_revision' => 1);
            }
        };
        // isAvailable() needs a database: its answer for this connection is set as it would be worked out
        $available = new \ReflectionProperty(RedirectCheck::class, 'available');
        $available->setValue(null, array(spl_object_id($check->pdo) => true));

        $summary = $check->run(true);
        $this->assertSame(0, $summary['checked']);
        $this->assertTrue($check->wasSwitchedOff());
        $this->assertSame(array(), $asked);
        $this->assertSame(array(RedirectCheck::runLockName(), RedirectCheck::domainLockName(7)), $check->taken);
        $this->assertSame(array(RedirectCheck::domainLockName(7), RedirectCheck::runLockName()), $check->released);
        RedirectCheck::resetAvailable();
        RedirectCheck::$test_time_limit = null;
    }

    // A redirect whose complete headers arrived counts, even when the site then stalls before the body (through the local
    // test server, so nothing leaves the machine), in its own process, since logging reads the DEBUG_MODE constant
    #[RunInSeparateProcess]
    public function testHeadersFollowedByAStallStillCount()
    {
        define('DEBUG_MODE', 0);
        $server = \DomainMOD\Tests\Support\LocalServer::start('http', array('status' => 301, 'location' => 'https://example.net/', 'stall' => 4));
        try {
            // After the real check, the request is sent to the local server in the public address's place
            RedirectCheck::$test_destination = function ($destination) use ($server) {
                $local = clone $destination;
                $local->addresses = array('127.0.0.1');
                return array($local, $server->port);
            };
            \DomainMOD\HttpClient::setDeadline(microtime(true) + 2);
            $asked = microtime(true);
            $outcome = $this->checker()->followStart('http', 'example.com', 'example.net', RedirectCheck::TYPE_ANY, $this->time + 1000);
            $this->assertSame(array('ok', 301), array($outcome['result'], $outcome['status']));
            // It ended at the deadline, not when the body came 4 seconds later
            $this->assertLessThan(3.5, microtime(true) - $asked);
            $this->assertStringContainsString('GET / HTTP/1.1', $server->log());
        } finally {
            $server->stop();
        }
    }

    // A full-address target typed with dot segments matches the address a site sends, and a bare host matches any port
    public function testDotSegmentsAndPortsMatchAsTheyLoad()
    {
        // Existing percent-escapes are kept as they came, in what's stored and what's requested, and compared without case
        $this->assertSame(array('', 'https://example.net/a%2fb?next=%2f'), RedirectCheck::normalizeTarget('https://example.net/a%2fb?next=%2f'));
        $sent = RedirectCheck::resolveLocation('http://example.com/', '/forward?next=%2f&sig=abc');
        $this->assertSame('http://example.com/forward?next=%2f&sig=abc', RedirectCheck::buildUrl($sent));
        $this->assertTrue(RedirectCheck::matchesTarget(RedirectCheck::resolveLocation('http://example.com/', 'https://example.net/a%2Fb?next=%2F'),
            'https://example.net/a%2fb?next=%2f'));
        list(, $stored) = RedirectCheck::normalizeTarget('https://target.example/a/../landing');
        $this->assertSame('https://target.example/a/../landing', $stored);
        $sent = RedirectCheck::resolveLocation('http://example.com/', 'https://target.example/a/../landing');
        $this->assertTrue(RedirectCheck::matchesTarget($sent, $stored));
        $this->assertSame($stored, RedirectCheck::keptForm($sent, $stored));
        $this->assertFalse(RedirectCheck::matchesTarget(RedirectCheck::resolveLocation('http://example.com/', 'https://target.example/a/landing'), $stored));
        $port = RedirectCheck::resolveLocation('http://example.com/', 'https://target.example:8443/landing');
        $this->assertTrue(RedirectCheck::matchesTarget($port, 'target.example'));
        $this->assertSame('https://target.example:8443', RedirectCheck::keptForm($port, 'target.example'));
    }

    // The switch turned off, or the budget running out, under the locks ends the run (a continue there would go on to the
    // next domain), and Run Now's message names the reason only when nothing was checked
    public function testAStopUnderTheLocksEndsTheRun()
    {
        $source = preg_replace('/\s+/', ' ', (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/RedirectCheck.php'));
        $this->assertSame(1, substr_count($source, '$this->switched_off = $summary[\'checked\'] === 0; break;'));
        $this->assertSame(2, substr_count($source, '$this->too_short = $summary[\'checked\'] === 0; break;'));
        // The run's first reads are strict, so an error fails the run instead of looking like nothing to do or the switch off
        $this->assertSame(1, substr_count($source, 'if (!self::isAvailable($this->pdo, true)) return $summary;'));
        $this->assertSame(1, substr_count($source, 'if (!$this->switchedOn(false, true)) { $this->switched_off = true; return $summary; }'));
        $this->assertStringContainsString("DomainHealth::enabledChecks(\$this->pdo, true, \$strict)", $source);
        // A wrong redirect type is reported on its own line, not as working
        $this->assertStringContainsString("\$summary['wrong_type']++;", $source);
        $this->assertStringContainsString("\$redirect_summary['wrong_type']", (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/RedirectCheckTask.php'));
    }

    // Run Now refuses the task, with Check Now's message, while its table can't be used, before the run that would report
    // nothing due
    public function testRunNowSaysSoWhenTheTableCantBeUsed()
    {
        // The task's refusal (see DomainMOD\RedirectCheckTask), which TaskRunner::runNow() checks before it runs the task
        $task = preg_replace('/\s+/', ' ', (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/RedirectCheckTask.php'));
        $message = "_(\"Redirects can't be checked until the database is upgraded.\")";
        $this->assertStringContainsString("return !RedirectCheck::isAvailable(\$pdo, true) ? " . $message . " : '';", $task);
        $runner = preg_replace('/\s+/', ' ', (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/TaskRunner.php'));
        $refusal = strpos($runner, '$refusal = $task->runNowRefusal($this->pdo);');
        $this->assertNotFalse($refusal);
        $this->assertLessThan(strpos($runner, '$result = $task->run($context);', $refusal), $refusal);
        $this->assertStringContainsString($message, (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/RedirectCheck.php'));
    }

    // The switch turned off partway through a check stops its next request, and nothing from the check is saved
    public function testTheSwitchTurnedOffMidCheckStopsTheNextRequest()
    {
        $asked = array();
        RedirectCheck::$test_request = function ($url) use (&$asked) {
            $asked[] = $url;
            return array('status' => 301, 'locations' => array('http://www.example.com/'));
        };
        // On for the first request, then off
        $check = new class(new RecordingPdo()) extends RedirectCheck {
            public $reads = 0;
            public function switchedOn($lock = false, $strict = false)
            {
                return ++$this->reads < 2;
            }
        };
        $domain = array('id' => 4, 'domain' => 'example.com', 'redirect_url' => 'example.net', 'redirect_type' => 0, 'redirect_revision' => 1);
        $this->assertSame(array('timeout', 'switched_off'), $check->checkDomain($domain, null, $this->time + 1000, 0));
        // Only the HTTP start's first request was made: its next hop and the HTTPS start were never sent
        $this->assertSame(array('http://example.com/'), $asked);

        // Turned off while the last request was answered: still nothing is saved
        $late = new class(new RecordingPdo()) extends RedirectCheck {
            public $reads = 0;
            public $locks = array();
            public function switchedOn($lock = false, $strict = false)
            {
                $this->locks[] = $lock;
                return ++$this->reads < 3;
            }
        };
        RedirectCheck::$test_request = function () {
            return array('status' => 301, 'locations' => array('https://example.net/'));
        };
        $this->assertSame(array('ok', 'switched_off'), $late->checkDomain($domain, null, $this->time + 1000, 0));
        // The switch is read under the domain's row lock, and nothing is written
        $sql = implode("\n", array_column($late->pdo->log, 'sql'));
        $this->assertStringContainsString('FOR UPDATE', $sql);
        // Read before each start's request, then under the row lock in the save
        $this->assertSame(array(false, false, true), $late->locks);
        $this->assertStringNotContainsString('domain_redirect_check', $sql);
        $this->assertStringNotContainsString('INSERT', $sql);
        $this->assertStringContainsString('ROLLBACK', strtoupper($sql));
        $this->assertSame("The Redirect check was turned off in System Settings during this check, so the result wasn't saved.",
            RedirectCheck::droppedMessage('switched_off'));
        $source = (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/RedirectCheck.php');
        $this->assertStringContainsString("if (\$saved === 'switched_off') break;", $source);
        $this->assertStringContainsString("if (\$saved !== 'saved') continue;", $source);
    }

    // The save guard drops a result whose domain, settings, name, or row changed after the check started, a first check
    // (no row) included, so a check of an old target never saves over the new one
    public function testTheSaveGuardDropsAResultForChangedSettings()
    {
        $domain = array('id' => 4, 'domain' => 'example.com', 'active' => '1', 'redirect_revision' => 3);
        $row = array('revision' => 7);
        $started = array('id' => 4, 'domain' => 'example.com', 'redirect_revision' => 3, 'row' => null);
        $this->assertSame('', RedirectCheck::dropReason($domain, null, $started));
        // Redirects To changed away and back while a first check ran: the revision moved, so it's dropped
        $this->assertSame('settings', RedirectCheck::dropReason(array('redirect_revision' => 5) + $domain, null, $started));
        $this->assertSame('settings', RedirectCheck::dropReason(array('redirect_revision' => 4) + $domain, $row,
            array('row' => $row) + $started));
        $this->assertSame('status', RedirectCheck::dropReason(false, null, $started));
        $this->assertSame('status', RedirectCheck::dropReason(array('active' => '10') + $domain, null, $started));
        $this->assertSame('status', RedirectCheck::dropReason(array('active' => '0') + $domain, null, $started));
        $this->assertSame('name', RedirectCheck::dropReason(array('domain' => 'example.org') + $domain, null, $started));
        $this->assertSame('row', RedirectCheck::dropReason($domain, $row, $started));
        $this->assertSame('row', RedirectCheck::dropReason($domain, null, array('row' => $row) + $started));
        $this->assertSame('row', RedirectCheck::dropReason($domain, array('revision' => 8), array('row' => $row) + $started));
        $this->assertSame('', RedirectCheck::dropReason($domain, $row, array('row' => $row) + $started));
    }

    // A saved check raises the row's revision, and the column's largest value goes back to 0, also on 32-bit PHP, where
    // a % 4294967296 divides by zero
    public function testASavedCheckRaisesTheRowsRevision()
    {
        $this->assertSame(1, RedirectCheck::nextRevision(null));
        $this->assertSame(8, RedirectCheck::nextRevision(array('revision' => 7)));
        $this->assertSame(8, RedirectCheck::nextRevision(array('revision' => '7')));
        $this->assertSame(0, RedirectCheck::nextRevision(array('revision' => '4294967295')));
        $this->assertSame(0, RedirectCheck::nextRevision(array('revision' => 4294967295)));
    }

    // A row another writer holds past the check's deadline drops the result (error 1205), and the wait fits the deadline
    public function testARowHeldPastTheDeadlineDropsTheResult()
    {
        $held = new \PDOException('Lock wait timeout exceeded');
        $held->errorInfo = array('HY000', 1205, 'Lock wait timeout exceeded');
        $check = new class(new RecordingPdo(array('FOR UPDATE' => $held))) extends RedirectCheck {
            public function switchedOn($lock = false, $strict = false)
            {
                return true;
            }
        };
        RedirectCheck::$test_request = function () {
            return array('status' => 301, 'locations' => array('https://example.net/'));
        };
        $domain = array('id' => 4, 'domain' => 'example.com', 'redirect_url' => 'example.net', 'redirect_type' => 0, 'redirect_revision' => 1);
        $this->assertSame(array('ok', 'locked'), $check->checkDomain($domain, null, $this->time + 1000, 0));
        $this->assertTrue($check->hadConflict());
        $sql = implode("\n", array_column($check->pdo->log, 'sql'));
        $this->assertStringContainsString('SET SESSION innodb_lock_wait_timeout = ' . RedirectCheck::LOCK_WAIT, $sql);
        // and the session's wait is put back
        $this->assertStringEndsWith('SET SESSION innodb_lock_wait_timeout = 50', trim($sql));
        $this->assertSame("Someone else was changing this domain, so this result wasn't saved. It will be checked again.",
            RedirectCheck::droppedMessage('locked'));
        $source = (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/RedirectCheck.php');
        $this->assertStringContainsString('$wait = $this->throttle((int) $domain_id, false);', $source);
        // The switch read in the save holds the settings row until the save ends
        $this->assertStringContainsString("FROM settings\n            LOCK IN SHARE MODE", $source);
        $this->assertStringContainsString('if (!$this->switchedOn(true)) {', $source);
    }

    // The switch is read again after each request's DNS and pacing, just before it's sent, and the body is never decoded
    public function testTheSwitchIsReadJustBeforeEachRequest()
    {
        $source = preg_replace('/\s+/', ' ', (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/RedirectCheck.php'));
        $pace = strpos($source, 'if (!SslLookup::paceAddresses($destination->addresses, $deadline, array($this, \'now\'))) {');
        $switch = strpos($source, 'if (!$this->switchedOn()) { $this->switch_stopped = true;');
        $send = strpos($source, '$response = $this->request(self::buildUrl($request_url), $destination);');
        $this->assertNotFalse($pace);
        $this->assertNotFalse($switch);
        $this->assertNotFalse($send);
        $this->assertLessThan($switch, $pace);
        $this->assertLessThan($send, $switch);
        $this->assertStringContainsString('curl_setopt($handle, CURLOPT_HTTP_CONTENT_DECODING, false);', $source);
    }

    // Error 77 is this server's own CA file, a local_error that's tried again, never the site's certificate
    public function testALocalCaFileProblemIsntACertificateError()
    {
        $this->assertNotContains(77, RedirectCheck::CERT_CURL_ERRORS);
        $this->assertContains(77, RedirectCheck::HANDLED_CURL_ERRORS);
        $this->assertNotContains(77, RedirectCheck::CONNECT_CURL_ERRORS);
        $this->assertFalse(RedirectCheck::isCountedFailure('local_error'));
        // A reply that isn't readable HTTP is the site's answer, a counted bad_response, never a retry
        foreach (array(1, 8, 16, 92) as $errno) {
            $this->assertContains($errno, RedirectCheck::BAD_RESPONSE_CURL_ERRORS);
            $this->assertContains($errno, RedirectCheck::HANDLED_CURL_ERRORS);
            $this->assertNotContains($errno, array_merge(RedirectCheck::CERT_CURL_ERRORS, RedirectCheck::CONNECT_CURL_ERRORS));
        }
        $this->assertTrue(RedirectCheck::isCountedFailure('bad_response'));
    }

    public function testAnAddressThatIsntPublicIsNeverContacted()
    {
        PublicResolver::install(array('example.com' => array('10.0.0.5')));
        $asked = array();
        $outcome = $this->follow('http', 'example.net', RedirectCheck::TYPE_ANY, array(array('status' => 200)), $asked);
        $this->assertSame('not_public', $outcome['result']);
        $this->assertSame(array(), $asked);
    }

    public function testTheTwoStartsCombineByTheFirstRuleThatApplies()
    {
        $start = function ($result) {
            return array('result' => $result, 'status' => 0, 'stopped_at' => '', 'hops' => array());
        };
        $this->assertSame('ok', RedirectCheck::combine(array('http' => $start('ok'), 'https' => $start('ok'))));
        $this->assertSame('no_redirect', RedirectCheck::combine(array('http' => $start('no_redirect'), 'https' => $start('cert_error'))));
        $this->assertSame('cert_error', RedirectCheck::combine(array('http' => $start('timeout'), 'https' => $start('cert_error'))));
        $this->assertSame('guard_error', RedirectCheck::combine(array('http' => $start('timeout'), 'https' => $start('guard_error'))));
        $this->assertSame('wrong_type', RedirectCheck::combine(array('http' => $start('ok'), 'https' => $start('wrong_type'))));
        $this->assertSame('bad_location', RedirectCheck::combine(array('http' => $start('ok'), 'https' => $start('downgrade'))));
        $this->assertSame('timeout', RedirectCheck::combine(array('http' => $start('no_redirect')), true));
        $this->assertTrue(RedirectCheck::isCountedFailure('blocked'));
        $this->assertFalse(RedirectCheck::isCountedFailure('local_error'));
    }

    // One failure is a Warning, and a second, at least an hour after the first, is a Problem. A retry changes nothing.
    public function testTheStateFollowsTheRunOfCountedFailures()
    {
        $starts = array('http' => array('result' => 'no_redirect', 'status' => 200, 'stopped_at' => '', 'hops' => array()));
        $now = 2000000;
        $row = RedirectCheck::nextRow(null, 'example.com', 3, 'no_redirect', $starts, $now);
        $this->assertSame(array('warning', 1, 3), array($row['state'], $row['failures'], $row['config_revision']));
        $this->assertSame(RedirectCheck::stamp($now + 3600), $row['next_due']);

        // A second failure within the hour replaces the result without counting
        $quick = RedirectCheck::nextRow($row, 'example.com', 3, 'no_redirect', $starts, $now + 60);
        $this->assertSame(array('warning', 1), array($quick['state'], $quick['failures']));
        $later = RedirectCheck::nextRow($row, 'example.com', 3, 'no_redirect', $starts, $now + 3600);
        $this->assertSame(array('problem', 2), array($later['state'], $later['failures']));

        // A retry only records the attempt, never earlier than the failure's next check
        $retry = RedirectCheck::nextRow($later, 'example.com', 3, 'timeout', array(), $now + 3700);
        $this->assertSame(array('problem', 2, 'no_redirect'), array($retry['state'], $retry['failures'], $retry['result']));
        $this->assertSame($later['next_due'], $retry['next_due']);
        $held = RedirectCheck::nextRow(null, 'example.com', 3, 'guard_error', array(), $now);
        $this->assertSame(array('', RedirectCheck::stamp($now + 3600)), array($held['state'], $held['next_due']));

        // Reaching the target clears the run
        $ok = RedirectCheck::nextRow($later, 'example.com', 3, 'ok', array('http' => array('result' => 'ok', 'status' => 301,
            'stopped_at' => 'example.net', 'hops' => array(array('http://example.com/', 301)))), $now + 7200);
        $this->assertSame(array('ok', 0, RedirectCheck::UNSET_TIME), array($ok['state'], $ok['failures'], $ok['last_failure_time']));
        $this->assertSame(RedirectCheck::stamp($now + 7200 + 86400), $ok['next_due']);
        $this->assertSame(array(array('http://example.com/', 301)), RedirectCheck::hopsFrom($ok['http_hops']));
    }

    public function testARowForOtherSettingsCountsAsNoRow()
    {
        $row = RedirectCheck::emptyRow('example.com', 4);
        $this->assertTrue(RedirectCheck::rowIsCurrent($row, 'example.com', 4));
        $this->assertFalse(RedirectCheck::rowIsCurrent($row, 'example.com', 5));
        $this->assertFalse(RedirectCheck::rowIsCurrent($row, 'Example.com', 4));
        $this->assertFalse(RedirectCheck::rowIsCurrent(null, 'example.com', 4));
        // Only a status into or out of Expired or Sold drops a check
        $this->assertTrue(RedirectCheck::statusCrossesLive('1', '10'));
        $this->assertTrue(RedirectCheck::statusCrossesLive('0', '3'));
        $this->assertFalse(RedirectCheck::statusCrossesLive('1', '5'));
        $this->assertFalse(RedirectCheck::statusCrossesLive('0', '10'));
    }

    public function testEveryResultCodeHasANameAndAHint()
    {
        // A failed HTTPS handshake (error 35) is a cert_error too, so its name and hint cover both
        $this->assertContains(35, RedirectCheck::CERT_CURL_ERRORS);
        $this->assertSame('HTTPS Error', RedirectCheck::resultName('cert_error'));
        $this->assertSame("The site's HTTPS connection couldn't be set up securely, or its certificate couldn't be verified.",
            RedirectCheck::resultHint('cert_error'));
        // And every state, as Change History shows it
        $this->assertSame(array('OK', 'Warning', 'Problem', 'Not Checked', 'other'), array_map(array(RedirectCheck::class, 'stateName'),
            array('ok', 'warning', 'problem', '', 'other')));
        $this->assertSame('Problem', (new \DomainMOD\ChangeHistoryListColumns(array('s_default_timezone' => 'UTC')))
            ->valueText('domain', 'redirect_state', 'problem', ''));
        foreach (RedirectCheck::RESULT_CODES as $code) {
            $this->assertNotSame('', RedirectCheck::resultName($code), $code);
            if ($code !== 'ok') $this->assertNotSame('', RedirectCheck::resultHint($code), $code);
        }
    }

    // The table's one definition is in install/go.php and the draft update block, with the task row on in both
    public function testTheTableAndTaskMatchTheUpdateAndTheInstaller()
    {
        $this->assertSame(array_keys(RedirectCheck::TABLE_SHAPES), RedirectCheck::TABLE_COLUMNS);
        $install = (string) file_get_contents(DIR_ROOT . '/install/go.php');
        $this->assertStringContainsString('$pdo->query(DomainMOD\\RedirectCheck::tableSql());', $install);
        $this->assertStringContainsString("'redirect-check', '135', '0', '1'", $install);
        $this->assertStringContainsString('DomainMOD\\RedirectCheck::TASK_DESCRIPTION', $install);
        foreach (array("`redirect_url` VARCHAR(2048) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT ''",
            "`redirect_type` TINYINT(1) UNSIGNED NOT NULL DEFAULT '0'", "`redirect_revision` INT(10) UNSIGNED NOT NULL DEFAULT '0'",
            "`display_domain_health` TINYINT(1) NOT NULL DEFAULT '0'",
            "`health_checks` VARCHAR(100) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT 'renewal,lock,registry,dns,ssl,refresh,redirect'") as $column) {
            $this->assertStringContainsString($column, $install);
        }
        $draft = DIR_ROOT . '/.data/release/v5.01.0/v5.01.0-db/update-block.php';
        $updates = (string) file_get_contents(DIR_ROOT . '/_includes/updates/4.24.02-current.inc.php');
        $start = strpos($updates, "if (\$current_db_version === '5.0.0') {");
        $block = is_file($draft) ? (string) file_get_contents($draft) : ($start !== false ? substr($updates, $start) : '');
        // Once the version is 5.01.0 or later, the block has to be there
        if (preg_match("/const SOFTWARE_VERSION = '([0-9.]+)';/", (string) file_get_contents(DIR_ROOT . '/_includes/software.inc.php'), $version)
            && version_compare($version[1], '5.01.0', '>=')) {
            $this->assertNotSame('', $block);
        }
        if ($block !== '') {
            $flat = preg_replace('/\s+/', ' ', $block);
            $create = strpos($flat, '$pdo->query(DomainMOD\\RedirectCheck::tableSql());');
            $this->assertNotFalse($create);
            $this->assertLessThan(strpos($flat, '$pdo->beginTransaction();'), $create);
            $this->assertStringContainsString("'redirect-check', '135', '0', '1'", $flat);
            // A leftover column is dropped and added again in its expected shape
            $this->assertStringContainsString('$pdo->query("ALTER TABLE `" . $health_column[0] . "` DROP `" . $health_column[1] . "`");', $flat);
            $this->assertStringContainsString('DomainMOD\\DomainHealth::resetAvailable();', $flat);
            $this->assertStringContainsString('DomainMOD\\RedirectCheck::resetAvailable();', $flat);
            foreach (\DomainMOD\DomainHealth::COLUMN_SHAPES as $table => $columns) {
                foreach (array_keys($columns) as $column) {
                    $this->assertStringContainsString("array('" . $table . "', '" . $column . "', ", $flat, $column);
                }
            }
        }
    }


    /*
     * Check Now's restore generation: a missing or malformed value (a trailing newline included) is a form that
     * couldn't be read, never the temp folder message (the folder was writable), and no message mentions subdomains
     */
    #[RunInSeparateProcess]
    public function testCheckNowExplainsAMissingOrMalformedGenerationAsAnUnreadableForm()
    {
        define('SOFTWARE_TITLE', 'DomainMOD');
        define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-redirect-generation-' . bin2hex(random_bytes(4)));
        mkdir(DIR_TEMP, 0700, true);
        try {
            $current = \DomainMOD\RestoreGeneration::current();
            $this->assertTrue(\DomainMOD\RestoreGeneration::valid($current));
            $this->assertNull(RedirectCheck::generationMessage($current));

            $unreadable = "This page's form couldn't be read, so the redirect wasn't checked. Reload the page, then try again.";
            foreach (array(null, '', 'not a generation', str_repeat('AB', 16), $current . "\n", array($current), 42) as $posted) {
                $this->assertSame($unreadable, RedirectCheck::generationMessage($posted));
            }
            $this->assertSame("A backup was restored after this page was opened, so the redirect wasn't checked. Reload the page, then try again.",
                RedirectCheck::generationMessage($current === str_repeat('ab', 16) ? str_repeat('cd', 16) : str_repeat('ab', 16)));
        } finally {
            @unlink(DIR_TEMP . '/' . \DomainMOD\RestoreGeneration::FILE);
            @unlink(DIR_TEMP . '/' . \DomainMOD\RestoreGeneration::LOCK_FILE);
            @rmdir(DIR_TEMP);
        }
    }

    // With a temp folder that isn't writable, Check Now says so for this page, whatever the form posted
    #[RunInSeparateProcess]
    public function testCheckNowExplainsATempFolderThatIsntWritableWithoutMentioningSubdomains()
    {
        define('SOFTWARE_TITLE', 'DomainMOD');
        define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-redirect-missing-' . bin2hex(random_bytes(4)));
        $this->assertNull(\DomainMOD\RestoreGeneration::current());
        foreach (array(null, '', str_repeat('ab', 16)) as $posted) {
            $message = RedirectCheck::generationMessage($posted);
            $this->assertSame("DomainMOD couldn't use the restore files in its temp folder, so redirects can't be checked. Make sure the web server can write to the temp folder and its files, then try again.", $message);
            $this->assertStringNotContainsStringIgnoringCase('subdomain', $message);
        }
    }

    // A writable temp folder whose generation lock file can't be opened gets the same message
    #[RunInSeparateProcess]
    public function testCheckNowExplainsALockFileThatCantBeOpened()
    {
        define('SOFTWARE_TITLE', 'DomainMOD');
        define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-redirect-lock-' . bin2hex(random_bytes(4)));
        mkdir(DIR_TEMP, 0700, true);
        // The lock file is a link into a folder that doesn't exist, so fopen() fails whoever runs the tests, root included
        symlink(DIR_TEMP . '/missing/lock', DIR_TEMP . '/' . \DomainMOD\RestoreGeneration::LOCK_FILE);
        try {
            $this->assertTrue(is_writable(DIR_TEMP));
            $this->assertNull(\DomainMOD\RestoreGeneration::current());
            $this->assertSame("DomainMOD couldn't use the restore files in its temp folder, so redirects can't be checked. Make sure the web server can write to the temp folder and its files, then try again.",
                RedirectCheck::generationMessage(str_repeat('ab', 16)));
        } finally {
            @unlink(DIR_TEMP . '/' . \DomainMOD\RestoreGeneration::LOCK_FILE);
            @rmdir(DIR_TEMP);
        }
    }

} //@formatter:on
