<?php
/**
 * /tests/Unit/NotificationsDeferredLowsTest.php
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

use DomainMOD\Notify;
use DomainMOD\NotifyMessage;
use DomainMOD\NotifyPage;
use DomainMOD\NotifyTransports;
use DomainMOD\OutboundGuard;
use DomainMOD\Smtp;
use DomainMOD\SmtpDeadline;
use DomainMOD\Tests\Support\PublicResolver;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

/*
 * The low findings the Notifications build's review left for later (rounds 24 to 49, see
 * DEFERRED-LOWS.local.md), each fixed in small fixes batch 7: an SMTP lookup that ran out of time, a rescan's scan id,
 * the hourly count a given-back claim returns to, a multiline SMTP reply that stalls, a daily summary held open by a
 * late stop, a mixed summary's title, an inherited LANGUAGE variable, the Server field's length, the expired rows'
 * prune, the 30-day cleanup's time checks, Pushover's link label, Send Test's message before a database update, a
 * group per scan, a channel waiting out a rate limit, Resume's drop step, and a time zone change.
 */
class NotificationsDeferredLowsTest extends TestCase
{
    protected function tearDown(): void
    {
        Notify::$test_now = null;
        PublicResolver::uninstall();
    }

    // An in-memory SQLite database whose statements lose MySQL's locking clauses, which SQLite doesn't have
    private static function database()
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new class ('sqlite::memory:') extends \PDO {
            public function prepare(string $query, array $options = array()): \PDOStatement|false
            {
                return parent::prepare(str_replace('FOR UPDATE', '', $query), $options);
            }
        };
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    private static function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    // Round 24: with private hosts blocked, an SMTP server whose lookup ran out of time was reported as a destination
    // that isn't allowed, rather than as an ordinary failure
    public function testATimedOutSmtpLookupIsntReportedAsRefused()
    {
        OutboundGuard::configure('block');
        PublicResolver::install();
        $smtp = $this->getMockBuilder(Smtp::class)->disableOriginalConstructor()->onlyMethods(array())->getMock();
        $smtp->server = 'smtp.example.com';
        $smtp->port = '587';
        $smtp->protocol = 'tls';
        // Less time left than a lookup needs, so it isn't started (OutboundGuard::MIN_RESOLVE_TIME)
        $this->assertSame(array(array(), ''), $smtp->destinations(microtime(true) + 2));
        // A name that doesn't resolve is still refused while private hosts are blocked
        OutboundGuard::$test_resolve = function () { return array(); };
        $this->assertSame(array(array(), 'not_allowed'), $smtp->destinations(microtime(true) + 30));
    }

    // Round 25: a rescan after today's scan had finished reused that scan's id, so grouping could take its first batch
    // as part of the finished scan
    public function testARescanAfterTodaysScanGetsANewScanId()
    {
        $pdo = self::database();
        $pdo->exec("CREATE TABLE notification_channels (id INTEGER, user_id INTEGER, active INTEGER, revision INTEGER,
            send_reminders INTEGER, remind_expired INTEGER, reminder_scan_id INTEGER, last_finished_scan_id INTEGER,
            reminder_scan_date TEXT, reminder_cursor TEXT, last_reminder_date TEXT)");
        // Today's scan (id 3) finished, then rescan() cleared the last reminder date
        $pdo->exec("INSERT INTO notification_channels VALUES (1, 0, 1, 1, 1, 0, 3, 3, '2026-12-08', '', '1970-01-01')");
        $notify = new class ($pdo) extends Notify {
            public $scanned = array();
            public function placeOf(array $channel)
            {
                return array('UTC', 'en_US.UTF-8');
            }
            protected function scanItems(array $channel, $today)
            {
                $this->scanned[] = (int) $channel['reminder_scan_id'];
                return array(false, 'domain:10', 0);
            }
        };
        Notify::$test_now = gmmktime(10, 0, 0, 12, 8, 2026);
        $this->assertTrue($notify->scanBatch(1));
        $this->assertSame(array(4), $notify->scanned);
        $this->assertSame(array(4, 3), array_map('intval', $pdo->query("SELECT reminder_scan_id, last_finished_scan_id
            FROM notification_channels")->fetch(\PDO::FETCH_NUM)));
        // A scan in progress carries on with its own id
        $this->assertTrue($notify->scanBatch(1));
        $this->assertSame(array(4, 4), $notify->scanned);
    }

    // Round 26: a claim given back after the channel's type changed returned its slot to the count the channel uses
    // now, so an Email to me slot stayed charged
    public function testAGivenBackClaimReturnsToTheCountItCameFrom()
    {
        $notify = new class (new RecordingPdo()) extends Notify {
            public $kinds = array();
            protected function hourCount(array $channel)
            {
                $this->kinds[] = (string) $channel['kind'];
                return array('2026-12-08 10:00:00', 2);
            }
            protected function setHourCount(array $channel, $start, $count)
            {
                $this->kinds[] = (string) $channel['kind'] . ':' . $count;
            }
        };
        $undo = new \ReflectionMethod(Notify::class, 'undoClaim');
        $channel = array('id' => 1, 'user_id' => 5, 'kind' => 'http');
        $delivery = array('id' => 9, 'claim_undo' => json_encode(array('hour_start' => '2026-12-08 10:00:00', 'hour_kind' => 'email',
            'last_attempt_time' => '1970-01-01 00:00:00', 'previous_attempt_time' => '1970-01-01 00:00:00', 'last_attempt' => '1970-01-01 00:00:00')));
        $undo->invoke($notify, $channel, $delivery);
        $this->assertSame(array('email', 'email:1'), $notify->kinds);
        // A claim made before the kind was recorded goes back to the channel's own count, as it did
        $notify->kinds = array();
        $old = json_decode($delivery['claim_undo'], true);
        unset($old['hour_kind']);
        $undo->invoke($notify, $channel, array('claim_undo' => json_encode($old)) + $delivery);
        $this->assertSame(array('http', 'http:1'), $notify->kinds);
    }

    // Round 26: each line of a multiline SMTP reply waited for the whole time left when the reply began, so one that
    // stalled partway could wait past the send's deadline, and its partial reply could read as a success. A last line
    // that arrived partly could also read as a success, after a wait rounded up to a whole second.
    public function testAStalledMultilineReplyStopsAtTheDeadline()
    {
        $connection = new class extends SmtpDeadline {
            public function lines($conn)
            {
                $this->smtp_conn = $conn;
                return $this->get_lines();
            }
        };
        list($ours, $theirs) = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        try {
            fwrite($theirs, "250-mail.example.com\r\n250 SIZE 1000\r\n");
            $connection->deadline = microtime(true) + 5;
            $this->assertSame("250-mail.example.com\r\n250 SIZE 1000\r\n", $connection->lines($ours));

            fwrite($theirs, "250-mail.example.com\r\n");
            $started = microtime(true);
            $connection->deadline = $started + 1.2;
            $this->assertSame('', $connection->lines($ours));
            $this->assertLessThan(1.6, microtime(true) - $started);

            // A last line that arrives only partly ("250 " with no line end) and then stalls is no reply, and the wait
            // ends at the deadline, not at the next whole second
            fwrite($theirs, "250 ");
            $started = microtime(true);
            $connection->deadline = $started + 0.3;
            $this->assertSame('', $connection->lines($ours));
            $this->assertLessThan(0.8, microtime(true) - $started);

            // A continuation line longer than one read is still a continuation line, so its last piece doesn't end the
            // reply (and the reply that closes before its last line is no reply)
            $long = '250-' . str_repeat('x', 506) . "\r\n";
            fwrite($theirs, $long);
            fclose($theirs);
            $theirs = null;
            $connection->deadline = microtime(true) + 5;
            $this->assertSame('', $connection->lines($ours));
        } finally {
            fclose($ours);
            if ($theirs) fclose($theirs);
        }
    }

    // Round 8 of batch 7: a reply that never ends (a relay gone wrong) is no reply once it's longer than any real one, so
    // it can't use up the memory before the deadline
    public function testAnEndlessReplyIsNoReply()
    {
        $connection = new class extends SmtpDeadline {
            public function lines($conn)
            {
                $this->smtp_conn = $conn;
                return $this->get_lines();
            }
        };
        list($ours, $theirs) = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        try {
            fwrite($theirs, str_repeat('250-' . str_repeat('x', 500) . "\r\n", 140));
            $started = microtime(true);
            $connection->deadline = $started + 5;
            $this->assertSame('', $connection->lines($ours));
            $this->assertLessThan(1.0, microtime(true) - $started);
            // and the connection is closed, so the rest is never read as another command's reply
            $this->assertFalse($connection->connected());
            $this->assertFalse(is_resource($ours));
        } finally {
            if (is_resource($ours)) fclose($ours);
            fclose($theirs);
        }
    }

    // After a reply, the connection is blocking again for PHPMailer's writes, with only the time left before the deadline
    // as its timeout, so a relay that stops reading can't hold a write (or a read) past it (a read shows the timeout here)
    public function testTheConnectionKeepsOnlyTheTimeLeftAfterAReply()
    {
        $connection = new class extends SmtpDeadline {
            public function lines($conn)
            {
                $this->smtp_conn = $conn;
                return $this->get_lines();
            }
        };
        list($ours, $theirs) = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        try {
            fwrite($theirs, "250 OK\r\n");
            $started = microtime(true);
            $connection->deadline = $started + 0.4;
            $this->assertSame("250 OK\r\n", $connection->lines($ours));
            $this->assertTrue(stream_get_meta_data($ours)['blocked']);
            $this->assertSame('', (string) fread($ours, 10));
            $this->assertTrue(stream_get_meta_data($ours)['timed_out']);
            $this->assertLessThan(1.0, microtime(true) - $started);
        } finally {
            fclose($ours);
            fclose($theirs);
        }
    }

    // A write to a relay that has stopped reading, or one that reads only a little now and then, waits only until the
    // deadline, however long ago the last reply was and however large the write (a second process reads slowly, so the
    // write keeps making a little progress)
    #[DataProvider('slowReaders')]
    public function testAWriteStopsAtTheDeadline($code)
    {
        $connection = new class extends SmtpDeadline {
            public function use($conn)
            {
                $this->smtp_conn = $conn;
            }
        };
        list($ours, $theirs) = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $reader = $code !== '' ? proc_open(array(PHP_BINARY, '-r', $code), array(0 => $theirs, 1 => array('pipe', 'w')), $pipes) : null;
        if ($code !== '') {
            $this->assertIsResource($reader);
            // The reader says when it's running, so the write starts once it is
            $this->assertSame("ready\n", fgets($pipes[1]));
        }
        try {
            $connection->use($ours);
            stream_set_timeout($ours, 30);
            $started = microtime(true);
            $connection->deadline = $started + 0.3;
            $written = $connection->client_send(str_repeat('x', 8 * 1024 * 1024));
            $elapsed = microtime(true) - $started;
            $this->assertLessThan(1.0, $elapsed);
            // The socket took some of it and then held the rest back, so the write really waited until about the deadline
            // (not a write that failed or gave up at once)
            $this->assertGreaterThan(0.2, $elapsed);
            $this->assertIsInt($written);
            $this->assertGreaterThan(0, $written);
            $this->assertLessThan(8 * 1024 * 1024, $written);
            // and the slow reader had already read some of it while the write waited (it says so after each read, so a
            // line is waiting the moment the write returns)
            if ($code !== '') {
                $read = array($pipes[1]);
                $write = $except = null;
                $this->assertSame(1, stream_select($read, $write, $except, 0));
                $this->assertSame("read\n", fgets($pipes[1]));
            }
        } finally {
            fclose($ours);
            fclose($theirs);
            if (is_resource($reader)) {
                proc_terminate($reader);
                proc_close($reader);
            }
        }
    }

    public static function slowReaders(): array
    {
        return array(
            'a relay that stopped reading' => array(''),
            'a relay that reads a little every 100 ms' => array('echo "ready\\n"; fflush(STDOUT); while (!feof(STDIN)) { usleep(100000); if (fread(STDIN, 65536) !== "") { echo "read\\n"; fflush(STDOUT); } }'),
        );
    }

    // A reply line that arrives in slow pieces, ending after the deadline, is no reply, and the read ends at the deadline,
    // not when the line does: once with a pause before the line's end, and once with a byte at a time (a second process
    // writes them, so the pieces are really spaced out)
    #[DataProvider('slowWriters')]
    public function testAReplyEndingAfterTheDeadlineIsNoReply($code)
    {
        $connection = new class extends SmtpDeadline {
            public function lines($conn)
            {
                $this->smtp_conn = $conn;
                return $this->get_lines();
            }
        };
        $writer = proc_open(array(PHP_BINARY, '-r', $code), array(1 => array('pipe', 'w')), $pipes);
        $this->assertIsResource($writer);
        try {
            $started = microtime(true);
            $connection->deadline = $started + 0.3;
            $this->assertSame('', $connection->lines($pipes[1]));
            $this->assertLessThan(0.6, microtime(true) - $started);
        } finally {
            fclose($pipes[1]);
            proc_close($writer);
        }
    }

    // and a healthy reply that arrives in two pieces, both before the deadline, is read whole
    public function testAReplyInPiecesBeforeTheDeadlineIsRead()
    {
        $connection = new class extends SmtpDeadline {
            public function lines($conn)
            {
                $this->smtp_conn = $conn;
                return $this->get_lines();
            }
        };
        $writer = proc_open(array(PHP_BINARY, '-r', 'fwrite(STDOUT, "250 O"); fflush(STDOUT); usleep(100000); fwrite(STDOUT, "K\\r\\n"); usleep(2000000);'),
            array(1 => array('pipe', 'w')), $pipes);
        $this->assertIsResource($writer);
        try {
            $connection->deadline = microtime(true) + 1.5;
            $this->assertSame("250 OK\r\n", $connection->lines($pipes[1]));
        } finally {
            fclose($pipes[1]);
            proc_terminate($writer);
            proc_close($writer);
        }
    }

    public static function slowWriters(): array
    {
        return array(
            'a pause before the line ends' => array('fwrite(STDOUT, "250 O"); fflush(STDOUT); usleep(900000); fwrite(STDOUT, "K\\r\\n");'),
            'a byte at a time' => array('foreach (str_split("250 OK, a reply sent slowly\\r\\n") as $c) { fwrite(STDOUT, $c); fflush(STDOUT); usleep(100000); }'),
        );
    }

    // Round 29: a time stop after both change events had been grouped, before the reminders, left the daily summary
    // unmarked, so a change recorded before the next pass could go out as a second summary that day
    public function testALateStopStillMarksTheDailySummaryDone()
    {
        $pdo = self::database();
        $pdo->exec("CREATE TABLE notification_channels (id INTEGER, user_id INTEGER, active INTEGER, change_delivery TEXT, last_summary_date TEXT, last_finished_scan_id INTEGER)");
        $pdo->exec("INSERT INTO notification_channels VALUES (1, 0, 1, 'daily', '2026-12-07', 4)");
        $notify = new class ($pdo) extends Notify {
            public $events = array();
            public function placeOf(array $channel)
            {
                return array('UTC', 'en_US.UTF-8');
            }
            protected function fanOutWaiting($before)
            {
                return false;
            }
            protected function startGroup($channel_id, $event, $scan_id, array $place = array())
            {
                $this->events[] = $event;
                return false;
            }
        };
        Notify::$test_now = gmmktime(10, 0, 0, 12, 8, 2026);
        $checks = 0;
        $notify->buildGroups(1, function () use (&$checks) {
            return ++$checks > 2;
        });
        $this->assertSame(array('domain.changed', 'ssl.changed'), $notify->events);
        $this->assertSame('2026-12-08', $pdo->query("SELECT last_summary_date FROM notification_channels")->fetchColumn());
        // A stop before the second change event still leaves it open
        $pdo->exec("UPDATE notification_channels SET last_summary_date = '2026-12-07'");
        $checks = 0;
        $notify->buildGroups(1, function () use (&$checks) {
            return ++$checks > 1;
        });
        $this->assertSame('2026-12-07', $pdo->query("SELECT last_summary_date FROM notification_channels")->fetchColumn());
    }

    // Round 30: a mixed expired summary whose named items were all domains called every item a domain
    public function testAMixedSummaryTitleCountsItems()
    {
        $items = array();
        for ($n = 1; $n <= NotifyMessage::SUMMARY_ITEMS; $n++) {
            $items[] = array('type' => 'domain', 'id' => $n, 'name' => 'd' . $n . '.com', 'expiry_date' => '2026-12-01', 'days_left' => -7);
        }
        $summary = NotifyMessage::summary('telegram', 'expiry.expired', $items, 26, '', array('domain', 'hosting'));
        $this->assertSame('26 items are past their expiry or renewal dates', ltrim($summary['title'], '⚠️ '));
        $this->assertSame('26 domains have expired', ltrim(NotifyMessage::summary('telegram', 'expiry.expired', $items, 26, '', array('domain'))['title'], '⚠️ '));
        $source = self::source('classes/DomainMOD/Notify.php');
        $this->assertStringContainsString('NotifyMessage::summary($type, $event, $items, $item_count, $full_url, $group_types)', $source);
        // The types come from every waiting row of the delivery, not only the ones the summary names
        $start = strpos($source, '$group_types = array();');
        $block = substr($source, $start, strpos($source, '$item_count = ', $start) - $start);
        $this->assertStringContainsString('SELECT DISTINCT item_type', $block);
        $this->assertMatchesRegularExpression("/FROM notification_outbox\\s+WHERE delivery_id = :delivery_id\\s+AND status = 'pending'\"\\);/", $block);
        $this->assertStringNotContainsString('LIMIT', $block);
        $this->assertStringNotContainsString('$valid', $block);
    }

    // Round 33: an inherited LANGUAGE variable, which GNU gettext reads ahead of the locale, stayed set while a
    // channel's messages were written
    public function testAnInheritedLanguageVariableIsClearedForAChannel()
    {
        $saved = getenv('LANGUAGE');
        putenv('LANGUAGE=ar_SA');
        try {
            $this->assertFalse(Notify::inLanguage('en_US.UTF-8', function () {
                return getenv('LANGUAGE');
            }));
            $this->assertSame('ar_SA', getenv('LANGUAGE'));
        } finally {
            putenv($saved === false ? 'LANGUAGE' : 'LANGUAGE=' . $saved);
        }
        // and the locale goes through C before the channel's and before the request's again, since gettext keeps what it
        // has looked up until the locale changes (the test images have no other locales to show it with)
        $source = self::source('classes/DomainMOD/Notify.php');
        $body = substr($source, strpos($source, 'public static function inLanguage('), 2000);
        $this->assertMatchesRegularExpression("/setlocale\\(LC_ALL, 'C'\\);\\s*setlocale\\(LC_ALL, \\\$language\\);/", $body);
        $this->assertMatchesRegularExpression("/setlocale\\(LC_ALL, 'C'\\);\\s*if \\(is_string\\(\\\$before_locale\\)\\) setlocale\\(LC_ALL, \\\$before_locale\\);/", $body);
    }

    // Round 35: the Server inputs took 255 characters, while a server address with a reverse proxy's path can be as
    // long as a URL
    public function testTheServerFieldTakesAWholeUrl()
    {
        $source = self::source('classes/DomainMOD/NotifyPage.php');
        $this->assertStringContainsString("\$max = \$field['name'] === 'server' ? NotifyServices::MAX_URL : NotifyServices::MAX_FIELD;", $source);
        $this->assertStringContainsString("is_string(\$value) ? \$value : '', (string) \$max, '', \$required, '', '');", $source);
    }

    // Round 36: the expired and Confirm renewal prune's DELETE didn't check the item again, so one whose date moved
    // and moved back between the SELECT and the DELETE could lose its row's key
    public function testTheExpiredRowsPruneChecksTheItemAgain()
    {
        $source = self::source('classes/DomainMOD/Notify.php');
        $prune = substr($source, strpos($source, "foreach (array('domain' => \"domains AS i WHERE"), 2600);
        $delete = substr($prune, strpos($prune, 'DELETE FROM notification_outbox'));
        $this->assertStringContainsString("\$gone('notification_outbox')", $delete);
        $this->assertStringContainsString("\$gone('o')", $prune);
        $this->assertStringContainsString('NOT EXISTS (SELECT 1', $prune);
        $this->assertStringContainsString('.item_insert_time)', $prune);
    }

    // Round 37: the 30-day cleanup checked the time once, before its loop over paused channels. Channels it had already
    // cleaned up stayed in its list, so they could use the time on every pass and keep the others waiting.
    public function testThePausedChannelCleanupChecksTheTimeForEachChannel()
    {
        $pdo = self::database();
        $pdo->exec("CREATE TABLE notification_channels (id INTEGER, active INTEGER, paused_reason TEXT, cleanup_from TEXT)");
        $pdo->exec("CREATE TABLE notification_outbox (channel_id INTEGER, status TEXT, group_id TEXT, insert_time TEXT)");
        $pdo->exec("CREATE TABLE notification_deliveries (channel_id INTEGER, status TEXT)");
        $pdo->exec("INSERT INTO notification_channels VALUES (1, 0, 'failing', '2026-01-01 00:00:00'), (2, 0, 'failing', '2026-01-01 00:00:00'), (3, 0, 'backlog', '2026-01-01 00:00:00')");
        // Channel 1 is already cleaned up: its only waiting row is a recent ungrouped one, which a Resume sends
        $pdo->exec("INSERT INTO notification_outbox VALUES (1, 'pending', '', '2026-12-07 10:00:00'), (2, 'pending', 'g2', '2026-01-02 00:00:00')");
        $pdo->exec("INSERT INTO notification_deliveries VALUES (1, 'dropped'), (3, 'pending')");
        $notify = new class ($pdo) extends Notify {
            public $left = array(30, 30, 0);
            public $checked = array();
            public function left()
            {
                return count($this->left) > 1 ? array_shift($this->left) : $this->left[0];
            }
            public function channel($id, $lock = false)
            {
                $this->checked[] = (int) $id;
                return null;
            }
        };
        Notify::$test_now = gmmktime(10, 0, 0, 12, 8, 2026);
        $notify->housekeeping();
        $this->assertSame(array(2), $notify->checked);
        // With time for both, channel 3, kept only for its unfinished delivery, is checked too
        $notify->left = array(30, 30, 30, 0);
        $notify->checked = array();
        $notify->housekeeping();
        $this->assertSame(array(2, 3), $notify->checked);
    }

    // Round 39: Pushover's link label was translated when the summary was sent, after the channel's language had been
    // put back, rather than with the rest of the summary
    public function testPushoversLinkLabelComesWithTheSummary()
    {
        $summary = NotifyMessage::summary('pushover', 'expiry.reminder', array(array('type' => 'domain', 'id' => 1,
            'name' => 'a.com', 'expiry_date' => '2026-12-20', 'days_left' => 12)), 1, 'https://dm.example.com');
        $this->assertSame('Open DomainMOD', $summary['link_title']);
        $summary['link_title'] = 'Ouvrir DomainMOD';
        list(, $message) = NotifyTransports::build('pushover', array(), array('user_key' => 'u', 'app_token' => 't'), $summary,
            new MockHttpClient());
        $this->assertSame('Ouvrir DomainMOD', $message->getOptions()->toArray()['url_title']);
        $this->assertSame('Open DomainMOD', NotifyMessage::testSummary('pushover', 'https://dm.example.com')['link_title']);
    }

    // Round 39: Send Test said notifications were turned off on the demo whenever the feature wasn't available, so a
    // tab left open while an older database was restored got the demo's message
    public function testSendTestSaysWhenTheDatabaseNeedsTheUpdate()
    {
        $source = self::source('_includes/notifications/send-test.inc.php');
        $this->assertStringContainsString("if (DEMO_INSTALLATION == true) {\n\n    \$result_text = _('Notifications are turned off on the demo.');", $source);
        $this->assertStringContainsString("} elseif (!DomainMOD\\Notify::isAvailable(\$pdo)) {", $source);
        $this->assertStringContainsString("_('Notifications become available after the next database update.')", $source);
    }

    // Round 42: grouping took reminder rows from every finished scan, so two days' expired alerts could share a digest
    public function testEachReminderGroupHoldsOneScan()
    {
        $pdo = self::database();
        $pdo->exec("CREATE TABLE notification_channels (id INTEGER, user_id INTEGER, revision INTEGER, type TEXT, change_delivery TEXT,
            resume_drop_before TEXT)");
        $pdo->exec("INSERT INTO notification_channels VALUES (1, 0, 1, 'telegram', 'instant', '1970-01-01 00:00:00')");
        $pdo->exec("CREATE TABLE notification_outbox (id INTEGER, channel_id INTEGER, revision INTEGER, status TEXT, group_id TEXT,
            delivery_id TEXT, event TEXT, scan_id INTEGER, insert_time TEXT)");
        $pdo->exec("INSERT INTO notification_outbox VALUES
            (1, 1, 1, 'pending', '', '', 'expiry.expired', 2, '2026-12-07 09:00:00'),
            (2, 1, 1, 'pending', '', '', 'expiry.expired', 3, '2026-12-08 09:00:00'),
            (3, 1, 1, 'pending', '', '', 'expiry.expired', 2, '2026-12-07 09:00:01')");
        $pdo->exec("CREATE TABLE notification_deliveries (delivery_id TEXT, channel_id INTEGER, event TEXT, revision INTEGER,
            group_id TEXT, part INTEGER, parts INTEGER, oldest_time TEXT, group_max_id INTEGER, item_count INTEGER,
            validated_to_id INTEGER, group_scan_id INTEGER, status TEXT, claim_undo TEXT, next_attempt TEXT, insert_time TEXT)");
        $notify = new class ($pdo) extends Notify {
        };
        Notify::$test_now = gmmktime(10, 0, 0, 12, 8, 2026);
        $start = new \ReflectionMethod(Notify::class, 'startGroup');
        $this->assertTrue($start->invoke($notify, 1, 'expiry.expired', 3));
        $this->assertSame(array(array(1, 2), array(3, 2)), array_map(function ($row) { return array_map('intval', $row); },
            $pdo->query("SELECT o.id, d.group_scan_id FROM notification_outbox AS o JOIN notification_deliveries AS d
                ON d.delivery_id = o.delivery_id ORDER BY o.id")->fetchAll(\PDO::FETCH_NUM)));
        $this->assertTrue($start->invoke($notify, 1, 'expiry.expired', 3));
        $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM notification_deliveries WHERE group_scan_id = 3")->fetchColumn());
        $this->assertFalse($start->invoke($notify, 1, 'expiry.expired', 3));
    }

    // Round 43: a channel waiting out a long Retry-After showed as Active with no hint why its alerts were late
    public function testARateLimitedChannelSaysWhy()
    {
        $pdo = self::database();
        $pdo->exec("CREATE TABLE notification_channels (id INTEGER, revision INTEGER)");
        $pdo->exec("CREATE TABLE notification_deliveries (channel_id INTEGER, revision INTEGER, status TEXT)");
        Notify::$test_now = gmmktime(10, 0, 0, 12, 8, 2026);
        $channel = array('id' => 1, 'active' => 1, 'paused_reason' => '', 'last_result' => 'rate_limited', 'failures' => 0,
            'wait_until' => '2026-12-08 11:00:00');
        $this->assertSame('The service asked DomainMOD to slow down.', NotifyPage::channelWarning($pdo, $channel));
        $this->assertSame('', NotifyPage::channelWarning($pdo, array('last_result' => 'timeout') + $channel));
        // Once the wait is over, or Resume has cleared it, a channel with nothing failing shows no warning
        $this->assertSame('', NotifyPage::channelWarning($pdo, array('wait_until' => '2026-12-08 09:59:59') + $channel));
        $this->assertSame('', NotifyPage::channelWarning($pdo, array('wait_until' => '1970-01-01 00:00:00') + $channel));
    }

    // Round 46: a Resume batch stopped for time still ran its ungrouped rows' drop before committing, and so did one
    // whose last delivery (or the deliveries' query) used up the time
    #[DataProvider('resumeTimeLeft')]
    public function testAResumeBatchStoppedForTimeLeavesTheDrop(array $left)
    {
        $pdo = new RecordingPdo(array(
            "WHERE paused_reason = 'resuming'" => array(array(array('id' => 1))),
            'FROM notification_channels' => array(array(array('id' => 1, 'revision' => 1, 'paused_reason' => 'resuming',
                'resume_drop_before' => '2026-12-01 10:00:00'))),
            'FROM notification_deliveries' => array(array(array('id' => 7, 'status' => 'pending', 'attempts' => 1,
                'oldest_time' => '2026-12-07 10:00:00', 'item_count' => 3, 'request_started' => 0)))));
        $notify = new class ($pdo) extends Notify {
            public $left = array();
            public function left()
            {
                return count($this->left) > 1 ? array_shift($this->left) : $this->left[0];
            }
        };
        $notify->left = $left;
        Notify::$test_now = gmmktime(10, 0, 0, 12, 8, 2026);
        $notify->resumeWork();
        $sql = implode("\n", array_column($pdo->log, 'sql'));
        $this->assertStringNotContainsString("SET status = 'dropped'", $sql);
        $this->assertStringContainsString('COMMIT', $sql);
    }

    public static function resumeTimeLeft(): array
    {
        return array(
            'before the first delivery' => array(array(30, 0)),
            'after the last delivery' => array(array(30, 30, 0)),
        );
    }

    // Round 49: changing only a system channel's time zone deleted its unfinished scan's waiting rows and started the
    // scan over
    public function testATimeZoneChangeAloneKeepsTheScan()
    {
        $source = self::source('classes/DomainMOD/NotifyPage.php');
        $condition = substr($source, strpos($source, "elseif ((string) \$channel['reminder_days'] !== \$choices['reminder_days']"), 400);
        $condition = substr($condition, 0, strpos($condition, 'Notify::remindersChanged'));
        $this->assertStringNotContainsString('timezone', $condition);
        $this->assertStringContainsString('remind_expired', $condition);
        $this->assertStringContainsString('$zone_ahead', $condition);
    }

    // Round 8 of batch 7: a scan kept across a move to a zone a date behind skipped that date there (its date was after
    // the new zone's today, so the next scan waited a day), so that move starts the scan again, and others keep it
    public function testAScanDatedAfterTheNewZonesTodayStartsAgain()
    {
        // 2027-01-01 10:00 UTC: January 2 in Kiritimati (UTC+14), December 31 in UTC-12, January 1 in London
        Notify::$test_now = gmmktime(10, 0, 0, 1, 1, 2027);
        $done = array('reminder_scan_date' => '2027-01-02', 'last_reminder_date' => '2027-01-02');
        $this->assertTrue(NotifyPage::scanAheadOf($done, 'Etc/GMT+12'));
        $this->assertTrue(NotifyPage::scanAheadOf($done, 'Europe/London'));
        $this->assertFalse(NotifyPage::scanAheadOf($done, 'Pacific/Kiritimati'));
        // A scan from today or earlier in the new zone is kept (and replaced there once its date has passed)
        $this->assertFalse(NotifyPage::scanAheadOf(array('reminder_scan_date' => '2027-01-01', 'last_reminder_date' => '2026-12-31'), 'Europe/London'));
        $this->assertFalse(NotifyPage::scanAheadOf(array('reminder_scan_date' => '2026-12-31', 'last_reminder_date' => '2026-12-31'), 'Etc/GMT+12'));
        // An unfinished scan dated ahead counts too, and an empty zone is UTC (January 1 there)
        $unfinished = array('reminder_scan_date' => '2027-01-02', 'last_reminder_date' => '2027-01-01');
        $this->assertTrue(NotifyPage::scanAheadOf($unfinished, 'Europe/London'));
        $this->assertTrue(NotifyPage::scanAheadOf($unfinished, ''));
        $this->assertFalse(NotifyPage::scanAheadOf($unfinished, 'Pacific/Kiritimati'));
    }

} //@formatter:on
