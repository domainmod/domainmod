<?php
/**
 * /tests/Unit/ForSalePublishTest.php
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

use DomainMOD\ChangeHistory;
use DomainMOD\ForSaleList;
use DomainMOD\ForSalePublish;
use DomainMOD\ForSalePublishException;
use DomainMOD\ForSalePublishFtps;
use DomainMOD\ForSalePublishSftp;
use DomainMOD\ForSalePublishTask;
use DomainMOD\ForSalePublishTransport;
use DomainMOD\OutboundDestination;
use DomainMOD\OutboundGuard;
use DomainMOD\RestoreLock;
use DomainMOD\ScheduledTask;
use DomainMOD\ScheduledTasks;
use DomainMOD\SecretBox;
use DomainMOD\TaskContext;
use DomainMOD\TaskResult;
use DomainMOD\Tests\Support\FakePublishTransport;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Tests\Support\ScriptedFtps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * For Sale publishing (see DomainMOD\ForSalePublish and PROFIT-LOSS-PLAN.local.md, section 18): the path rules, the host
 * key fingerprint, the marker check, the outbound rule, the settings checks, and each run's decisions (what's uploaded,
 * what's refused before anything is written, and what's recorded) against a scripted connection and a stand-in table.
 * The real SFTP and FTPS connections are checked end to end against throwaway servers (see the build's STATUS notes).
 */
class ForSalePublishTest extends TestCase
{
    const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIB+yJdH5QywnG46bhlqh9rHQZKHsJjkhiO0FAbWQ7FnM';
    // The same key's fingerprint, as ssh-keygen -l gives it
    const FINGERPRINT = 'ssh-ed25519 SHA256:lz8cTui4YZPK/faLoV551xyq+wnki47SfmlzEK4jH9U';
    const PAGE = ForSaleList::MARKER . "\n<!DOCTYPE html>\n<p>For sale</p>\n";

    protected function setUp(): void
    {
        OutboundGuard::reset();
        OutboundGuard::configure(null, null, null);
        RestoreLock::$test_state = array('state' => 'held', 'flag' => false);
        if (!defined('SOFTWARE_TITLE')) define('SOFTWARE_TITLE', 'DomainMOD');
    }

    protected function tearDown(): void
    {
        OutboundGuard::reset();
        RestoreLock::$test_state = null;
        ForSalePublishFtps::$test_refused_option = null;
    }

    private static function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    // A stand-in for the settings table, with one row (its values over $row's defaults)
    private function database(array $row = array())
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE for_sale_publish (id INTEGER PRIMARY KEY, enabled INTEGER, protocol TEXT, host TEXT, port INTEGER,
            username TEXT, auth TEXT, password TEXT, private_key TEXT, host_key TEXT, pending_host_key TEXT, pending_revision INTEGER,
            remote_path TEXT, replace_existing INTEGER, config_revision INTEGER, destination_revision INTEGER,
            attempt_revision INTEGER, last_time TEXT, last_outcome TEXT, last_error TEXT, last_hash TEXT, last_hash_revision INTEGER,
            last_published TEXT, insert_time TEXT, update_time TEXT)");
        $row += array('id' => 1, 'enabled' => 1, 'protocol' => 'sftp', 'host' => '8.8.8.8', 'port' => 22, 'username' => 'me',
            'auth' => 'password', 'password' => 'pass', 'private_key' => '', 'host_key' => self::FINGERPRINT, 'pending_host_key' => '',
            'pending_revision' => 0, 'remote_path' => '/home/me/public_html/domains.html', 'replace_existing' => 0,
            'config_revision' => 5, 'destination_revision' => 3, 'attempt_revision' => 0, 'last_time' => '1970-01-01 00:00:00',
            'last_outcome' => '', 'last_error' => '', 'last_hash' => '', 'last_hash_revision' => 0,
            'last_published' => '1970-01-01 00:00:00', 'insert_time' => '1970-01-01 00:00:00', 'update_time' => '1970-01-01 00:00:00');
        $stmt = $pdo->prepare("INSERT INTO for_sale_publish (" . implode(', ', array_keys($row)) . ") VALUES (:"
            . implode(', :', array_keys($row)) . ")");
        foreach ($row as $name => $value) $stmt->bindValue($name, $value);
        $stmt->execute();
        return $pdo;
    }

    private function row(\PDO $pdo)
    {
        return $pdo->query("SELECT * FROM for_sale_publish WHERE id = 1")->fetch(\PDO::FETCH_ASSOC);
    }

    // A publisher with the scripted connection and a fixed page
    private function publisher(\PDO $pdo, FakePublishTransport $transport, $page = self::PAGE)
    {
        return new class($pdo, $transport, $page) extends ForSalePublish {
            public $transport;
            public $page;
            public $made = 0;

            public function __construct(\PDO $pdo, $transport, $page)
            {
                parent::__construct($pdo);
                $this->transport = $transport;
                $this->page = $page;
            }

            protected function page()
            {
                return $this->page;
            }

            protected function transport($protocol)
            {
                $this->made++;
                return $this->transport;
            }

            protected function log($level, $message, array $extra = array())
            {
                $this->transport->logs[] = array($level, $message, $extra);
            }

            protected function logRefusal(OutboundDestination $destination)
            {
                $this->transport->logs[] = array('refusal', $destination->reason, array());
            }
        };
    }

    // ---------------------------------------------------------------- the path, the key, and the marker

    public static function paths()
    {
        return array(
            'a page' => array('/home/me/public_html/domains.html', true),
            'htm, upper case' => array('/www/FOR-SALE.HTM', true),
            'spaces and unicode' => array('/home/me/my site/domaines à vendre.html', true),
            'at the top' => array('/domains.html', true),
            'relative' => array('home/me/domains.html', false),
            'not a page' => array('/home/me/domains.php', false),
            'just the extension' => array('/home/me/.html', false),
            'a hidden file' => array('/home/me/.domains.html', false),
            'a dot inside a name' => array('/home/me/my.domains.html', true),
            'a folder' => array('/home/me/', false),
            'parent' => array('/home/me/../other/domains.html', false),
            'dot' => array('/home/./me/domains.html', false),
            'double slash' => array('/home//me/domains.html', false),
            'wildcard' => array('/home/me/*.html', false),
            'question mark' => array('/home/me/a?.html', false),
            'brackets' => array('/home/me/[a].html', false),
            'backslash' => array('/home/me\\..\\domains.html', false),
            'line break' => array("/home/me/a\r\nDELE x.html", false),
            'NUL' => array("/home/me/a\0.html", false),
            'emoji' => array("/home/me/\u{1F600}.html", false),
            'too long' => array('/' . str_repeat('a', 1020) . '.html', false),
            'not UTF-8' => array("/home/me/\xff.html", false),
            'empty' => array('', false));
    }

    #[DataProvider('paths')]
    public function testThePathRules($path, $usable)
    {
        $this->assertSame($usable, ForSalePublish::pathProblem($path) === '');
    }

    public function testTheFolderOfAPath()
    {
        $this->assertSame('/home/me/public_html', ForSalePublish::folderOf('/home/me/public_html/domains.html'));
        $this->assertSame('/', ForSalePublish::folderOf('/domains.html'));
    }

    public function testTheFingerprintIsOpenSshs()
    {
        $this->assertSame(self::FINGERPRINT, ForSalePublish::fingerprint(self::KEY));
        $this->assertSame('ssh-ed25519', ForSalePublish::keyType(self::FINGERPRINT));
        // The type is read from the key itself, not the label phpseclib puts before it
        $this->assertSame(self::FINGERPRINT, ForSalePublish::fingerprint('rsa-sha2-512 ' . explode(' ', self::KEY)[1]));
        $this->assertSame('', ForSalePublish::fingerprint('ssh-ed25519 not-base64!'));
        $this->assertSame('', ForSalePublish::fingerprint(''));
        $this->assertSame('', ForSalePublish::keyType(''));
    }

    public function testOnlyThePagesOwnFirstLineCountsAsOurs()
    {
        $this->assertSame('<!-- domains-for-sale-list -->', ForSaleList::MARKER);
        $this->assertTrue(ForSalePublish::isOurs(self::PAGE));
        $this->assertTrue(ForSalePublish::isOurs(ForSaleList::MARKER . "\n"));
        $this->assertFalse(ForSalePublish::isOurs(ForSaleList::MARKER));
        $this->assertFalse(ForSalePublish::isOurs("<!DOCTYPE html>\n" . ForSaleList::MARKER . "\n"));
        $this->assertFalse(ForSalePublish::isOurs(' ' . ForSaleList::MARKER . "\n"));
        $this->assertFalse(ForSalePublish::isOurs(''));
    }

    public function testMlstAndSftpTypes()
    {
        $this->assertSame(ForSalePublishTransport::FILE, ForSalePublishFtps::mlstState(array('250-Listing /a.html', ' type=file;size=12;modify=20261206000000; /a.html', '250 End')));
        $this->assertSame(ForSalePublishTransport::FOLDER, ForSalePublishFtps::mlstState(array('250-x', ' Type=dir;perm=el; /a.html', '250 End')));
        $this->assertSame(ForSalePublishTransport::FOLDER, ForSalePublishFtps::mlstState(array(' type=cdir; /a', '250 End')));
        $this->assertSame(ForSalePublishTransport::LINK, ForSalePublishFtps::mlstState(array(' type=OS.unix=symlink;size=4; /a.html')));
        $this->assertSame(ForSalePublishTransport::LINK, ForSalePublishFtps::mlstState(array(' type=OS.unix=slink:/etc/passwd; /a.html')));
        $this->assertSame(ForSalePublishTransport::OTHER, ForSalePublishFtps::mlstState(array(' type=OS.unix=chr-1/3; /a.html')));
        $this->assertNull(ForSalePublishFtps::mlstState(array('250 Done')));

        // A long listing, for a server without MLST
        $this->assertSame(ForSalePublishTransport::FILE, ForSalePublishFtps::listedState('-rw-r--r--    1 1001     1001         1234 Dec 06 22:19 domains.html', 'domains.html'));
        $this->assertSame(ForSalePublishTransport::FILE, ForSalePublishFtps::listedState('-rw-r--r--    1 1001     1001         1234 Dec 06 22:19 /www/my site.html', 'my site.html'));
        $this->assertSame(ForSalePublishTransport::FOLDER, ForSalePublishFtps::listedState('drwxr-xr-x    2 1001     1001         4096 Dec 06 22:19 sub.html', 'sub.html'));
        $this->assertSame(ForSalePublishTransport::LINK, ForSalePublishFtps::listedState('lrwxrwxrwx    1 0        0              10 Dec 06 22:19 link.html -> index.html', 'link.html'));
        $this->assertNull(ForSalePublishFtps::listedState('-rw-r--r--    1 1001     1001         1234 Dec 06 22:19 other.html', 'domains.html'));
        $this->assertNull(ForSalePublishFtps::listedState('12-06-26  10:19PM                 1234 domains.html', 'domains.html'));
        // A server that pads its columns before the name still names the path (small fixes batch 4), but a name that
        // starts with a space is never matched by trimming, and another name stays another name
        $this->assertSame(ForSalePublishTransport::FILE, ForSalePublishFtps::listedState('-rw-r--r--    1 1001     1001         1234 Dec 06 22:19  domains.html', 'domains.html'));
        $this->assertSame(ForSalePublishTransport::LINK, ForSalePublishFtps::listedState('lrwxrwxrwx    1 0        0              10 Dec 06 22:19   link.html -> index.html', 'link.html'));
        $this->assertSame(ForSalePublishTransport::FILE, ForSalePublishFtps::listedState("-rw-r--r--    1 1001     1001         1234 Dec 06 22:19 \tdomains.html", 'domains.html'));
        $this->assertNull(ForSalePublishFtps::listedState('-rw-r--r--    1 1001     1001         1234 Dec 06 22:19   domains.html', ' domains.html'));
        $this->assertNull(ForSalePublishFtps::listedState("-rw-r--r--    1 1001     1001         1234 Dec 06 22:19 \t domains.html", "\tdomains.html"));
        $this->assertNull(ForSalePublishFtps::listedState('-rw-r--r--    1 1001     1001         1234 Dec 06 22:19  other.html', 'domains.html'));

        $this->assertSame(ForSalePublishTransport::FILE, ForSalePublishSftp::stateOf(array('type' => 1)));
        $this->assertSame(ForSalePublishTransport::FOLDER, ForSalePublishSftp::stateOf(array('type' => 2)));
        $this->assertSame(ForSalePublishTransport::LINK, ForSalePublishSftp::stateOf(array('type' => 3)));
        $this->assertSame(ForSalePublishTransport::OTHER, ForSalePublishSftp::stateOf(array('type' => 9)));
        $this->assertSame(ForSalePublishTransport::LINK, ForSalePublishSftp::stateOf(array('mode' => 0120777)));
        $this->assertSame(ForSalePublishTransport::FILE, ForSalePublishSftp::stateOf(array('mode' => 0100644)));
        $this->assertSame(ForSalePublishTransport::OTHER, ForSalePublishSftp::stateOf(array()));
    }

    public function testFtpsUrlsKeepThePathWholeAndAbsolute()
    {
        $ftps = new class(false) extends ForSalePublishFtps {
            public function urlOf(OutboundDestination $destination, $path, $folder = false)
            {
                $this->destination = $destination;
                return $this->url($path, $folder);
            }
        };
        $destination = new OutboundDestination();
        $destination->host = 'files.example.com';
        $destination->port = 21;
        $this->assertSame('ftp://files.example.com:21/%2Fhome/me/my%20site/a%23b%3Fc.html', $ftps->urlOf($destination, '/home/me/my site/a#b?c.html'));
        $this->assertSame('ftp://files.example.com:21/%2Fhome/me/', $ftps->urlOf($destination, '/home/me', true));
        $this->assertSame('ftp://files.example.com:21/%2F/', $ftps->urlOf($destination, '/', true));
        $destination->host = '2001:db8::5';
        $destination->literal = true;
        $this->assertStringStartsWith('ftp://[2001:db8::5]:21/', $ftps->urlOf($destination, '/a.html'));
    }

    // ---------------------------------------------------------------- the outbound rule

    public function testTheOutboundRuleAllowsPrivateHostsOnlyWhereTheOperatorDoes()
    {
        $this->assertTrue(OutboundGuard::isAdminRule(OutboundGuard::ADMIN_PUBLISH));
        $this->assertSame(array(22, 21, 990), OutboundGuard::BLOCK_PORTS[OutboundGuard::ADMIN_PUBLISH]);
        $this->assertSame('publish', OutboundGuard::EXCEPTION_KEYS[OutboundGuard::ADMIN_PUBLISH]);

        // Allowed: private and loopback addresses on any port
        $this->assertTrue(OutboundGuard::check('10.0.0.5', 2222, OutboundGuard::ADMIN_PUBLISH)->allowed);
        $this->assertTrue(OutboundGuard::check('127.0.0.1', 22, OutboundGuard::ADMIN_PUBLISH)->allowed);
        // Never cloud metadata
        $this->assertFalse(OutboundGuard::check('169.254.169.254', 22, OutboundGuard::ADMIN_PUBLISH)->allowed);

        // Blocked: public addresses on the three ports only, apart from the operator's exceptions
        OutboundGuard::configure('block', array('publish' => array('10.0.0.9:2222')));
        $this->assertFalse(OutboundGuard::check('10.0.0.5', 22, OutboundGuard::ADMIN_PUBLISH)->allowed);
        $this->assertTrue(OutboundGuard::check('8.8.8.8', 990, OutboundGuard::ADMIN_PUBLISH)->allowed);
        $this->assertSame('bad_port', OutboundGuard::check('8.8.8.8', 2222, OutboundGuard::ADMIN_PUBLISH)->reason);
        $this->assertTrue(OutboundGuard::check('10.0.0.9', 2222, OutboundGuard::ADMIN_PUBLISH)->allowed);
        // An exception is for its port only
        $this->assertFalse(OutboundGuard::check('10.0.0.9', 22, OutboundGuard::ADMIN_PUBLISH)->allowed);
        // Another feature's exception isn't publishing's
        OutboundGuard::configure('block', array('smtp' => array('10.0.0.9:22')));
        $this->assertTrue(OutboundGuard::settings()['exceptions_valid']);
        $this->assertFalse(OutboundGuard::check('10.0.0.9', 22, OutboundGuard::ADMIN_PUBLISH)->allowed);

        $check = OutboundGuard::saveCheck('8.8.8.8', 2222, OutboundGuard::ADMIN_PUBLISH, 255);
        $this->assertSame('Use port 22 for SFTP, or 21 or 990 for FTPS.', $check['port_error']);
    }

    public function testARefusalsReasonNeverTellsBlockedNamesApart()
    {
        $refused = function ($reason, $rule = OutboundGuard::ADMIN_PUBLISH) {
            $destination = new OutboundDestination();
            $destination->rule = $rule;
            return $destination->refuse($reason, false);
        };
        $this->assertSame('dns', ForSalePublish::refusalReason($refused('no_dns')));
        $this->assertSame('timeout', ForSalePublish::refusalReason($refused('timeout')));
        $this->assertSame('server_problem', ForSalePublish::refusalReason($refused('old_curl')));
        $this->assertSame('not_allowed', ForSalePublish::refusalReason($refused('not_allowed')));
        OutboundGuard::configure('block');
        $this->assertSame('not_allowed', ForSalePublish::refusalReason($refused('no_dns')));
    }

    public function testTheFormsMarkChangesWithWhatItShows()
    {
        $pdo = $this->database();
        $row = $this->row($pdo);
        $mark = ForSalePublish::readMark($row);
        $this->assertSame($mark, ForSalePublish::readMark(array('last_outcome' => 'failed', 'last_hash' => 'x') + $row));
        foreach (array('replace_existing' => 1, 'host_key' => '', 'config_revision' => 6, 'remote_path' => '/x.html') as $column => $value) {
            $this->assertNotSame($mark, ForSalePublish::readMark(array($column => $value) + $row), $column);
        }
        // Never the saved credentials (a save that changes them raises config_revision instead)
        $this->assertSame($mark, ForSalePublish::readMark(array('password' => 'other', 'private_key' => 'other') + $row));
        $this->assertSame(ForSalePublish::readMark(null), ForSalePublish::readMark(null));
        $this->assertNotSame(ForSalePublish::readMark(null), $mark);
    }

    // A guard option cURL won't set stops the FTPS request before anything is sent
    public function testFtpsNeverGoesOutHalfGuarded()
    {
        OutboundGuard::$test_resolve = function ($host, $type) {
            return $type === 'A' ? array('203.0.114.7') : array();
        };
        foreach (array('CURLOPT_RESOLVE', 'CURLOPT_USE_SSL', 'CURLOPT_PROXY', 'CURLOPT_SSL_VERIFYPEER') as $option) {
            ForSalePublishFtps::$test_refused_option = $option;
            $destination = OutboundGuard::check('files.example.com', 21, OutboundGuard::ADMIN_PUBLISH);
            $this->assertTrue($destination->allowed);
            $ftps = new ForSalePublishFtps(false);
            $ftps->open($destination, '', microtime(true) + 60);
            $started = microtime(true);
            try {
                $ftps->signIn('me', 'secret', 'password', microtime(true) + 60);
                $this->fail('It sent a request without ' . $option);
            } catch (ForSalePublishException $e) {
                $this->assertSame('server_problem', $e->reason, $option);
            } finally {
                $ftps->close();
            }
            // Refused before connecting (the address is never tried)
            $this->assertLessThan(1, microtime(true) - $started, $option);
        }
    }

    // Every wait for the server's next packet is held to the run's deadline, and none starts once it has passed
    public function testTheSftpClientStopsAtTheDeadline()
    {
        $client = new class(fopen('php://memory', 'r+')) extends \DomainMOD\ForSalePublishSftpClient {
            public function next()
            {
                return $this->get_channel_packet(0);
            }

            public function hold($wait)
            {
                $this->curTimeout = $wait;
                $this->holdToDeadline();
                return $this->curTimeout;
            }
        };
        $client->deadline = microtime(true) + 2;
        $this->assertLessThanOrEqual(2, $client->hold(30));
        $this->assertGreaterThan(1, $client->hold(30));
        $this->assertLessThanOrEqual(2, $client->hold(false));
        $this->assertSame(0.5, $client->hold(0.5));
        $client->deadline = microtime(true) - 1;
        try {
            $client->next();
            $this->fail('It waited after the deadline');
        } catch (ForSalePublishException $e) {
            $this->assertSame('timeout', $e->reason);
            $this->assertTrue($client->isTimeout());
        }
    }

    // An upload whose last replies come after the deadline is a timeout, never a success
    public function testAnSftpUploadThatFinishesLateIsATimeout()
    {
        $sftp = new class extends ForSalePublishSftp {
            public function useClient($client)
            {
                $this->sftp = $client;
            }
        };
        $sftp->useClient(new class {
            public function setTimeout($seconds)
            {
            }

            public function isTimeout()
            {
                return false;
            }

            public function getSFTPErrors()
            {
                return array();
            }

            public function put($path, $content, $mode, $start, $local_start, $progress)
            {
                usleep(1300000);
                return true;
            }
        });
        try {
            $sftp->upload('/www/domains.html', 'page', microtime(true) + 1.2);
            $this->fail('A late upload counted as done');
        } catch (ForSalePublishException $e) {
            $this->assertSame('timeout', $e->reason);
        }
    }

    // A WRITE the server refused fails the upload, even when put() says it worked and the size comes out right
    public function testAnSftpUploadWithARefusedWriteFails()
    {
        $sftp = new class extends ForSalePublishSftp {
            public function useClient($client)
            {
                $this->sftp = $client;
            }
        };
        $sftp->useClient(new class {
            private $errors = array();

            public function setTimeout($seconds)
            {
            }

            public function isTimeout()
            {
                return false;
            }

            public function getSFTPErrors()
            {
                return $this->errors;
            }

            public function put($path, $content, $mode, $start, $local_start, $progress)
            {
                $this->errors[] = 'NET_SFTP_STATUS_FAILURE: Write failed';
                return true;
            }

            public function lstat($path)
            {
                return array('type' => 1, 'size' => 4);
            }
        });
        try {
            $sftp->upload('/www/domains.html', 'page', microtime(true) + 30);
            $this->fail('An upload with a refused write counted as done');
        } catch (ForSalePublishException $e) {
            $this->assertSame('upload_failed', $e->reason);
        }
    }

    // What SFTP's inspect() decides from LSTAT's own reply and what phpseclib's lstat() returns (it asks STAT too when
    // LSTAT's reply names no type): a link is never a missing file or a file, a file counts only when LSTAT says so, and
    // a reply that names no type, whose STAT then failed, is a check that couldn't be made (5.01.0 small fixes 5: it was
    // taken for a link whose target is missing, so a server that refuses STAT showed a plain file as a link)
    public function testSftpInspectionTellsLinksFromFiles()
    {
        $inspect = function ($returned, $reply, $error = 'NET_SFTP_STATUS_NO_SUCH_FILE: No such file') {
            $sftp = new class extends ForSalePublishSftp {
                public function useClient($client)
                {
                    $this->sftp = $client;
                }
            };
            $sftp->useClient(new class($returned, $reply, $error) {
                public $lstat_reply = null;
                private $returned;
                private $reply;
                private $error;

                public function __construct($returned, $reply, $error)
                {
                    $this->returned = $returned;
                    $this->reply = $reply;
                    $this->error = $error;
                }

                public function setTimeout($seconds)
                {
                }

                public function isTimeout()
                {
                    return false;
                }

                public function lstat($path)
                {
                    $this->lstat_reply = $this->reply;
                    return $this->returned;
                }

                public function getLastSFTPError()
                {
                    return $this->error;
                }

                public function get($path, $local, $offset, $length)
                {
                    return '<!-- d';
                }
            });
            try {
                return $sftp->inspect('/www/domains.html', 64, microtime(true) + 30)['state'];
            } catch (ForSalePublishException $e) {
                return $e->reason;
            }
        };
        $file = array('type' => 1, 'mode' => 0100644, 'size' => 6);
        $untyped = array('size' => 16);
        // Nothing there
        $this->assertSame(ForSalePublishTransport::MISSING, $inspect(false, null));
        $this->assertSame('check_failed', $inspect(false, null, 'NET_SFTP_STATUS_PERMISSION_DENIED: Denied'));
        // LSTAT answered without a type, then STAT failed: a link whose target is missing can't be told from a file
        // whose STAT was refused, whatever the error
        $this->assertSame('check_failed', $inspect(false, $untyped));
        $this->assertSame('check_failed', $inspect(false, $untyped, 'NET_SFTP_STATUS_PERMISSION_DENIED: Denied'));
        $this->assertSame('check_failed', $inspect(false, array('mode' => 0100644, 'size' => 16)));
        // A link whose target is missing, when LSTAT's reply says it's a link (by its mode) and STAT failed
        $this->assertSame(ForSalePublishTransport::LINK, $inspect(false, array('mode' => 0120777)));
        // A link LSTAT names as one
        $this->assertSame(ForSalePublishTransport::LINK, $inspect(array('type' => 3), array('type' => 3)));
        // A link LSTAT answered without a type, returned as its target's attributes
        $this->assertSame('check_failed', $inspect($file, $untyped));
        // A file LSTAT names as one
        $this->assertSame(ForSalePublishTransport::FILE, $inspect($file, $file));
        $this->assertSame(ForSalePublishTransport::FILE, $inspect($file, array('mode' => 0100644)));
    }

    // What FTPS's inspect() decides from the server's answers (each scripted, see ScriptedFtps)
    public function testFtpsInspection()
    {
        $inspect = function (array $script) {
            $ftps = new ScriptedFtps(false);
            $ftps->open(OutboundGuard::check('8.8.8.8', 21, OutboundGuard::ADMIN_PUBLISH), '', microtime(true) + 60);
            $ftps->script = $script;
            try {
                $result = $ftps->inspect('/www/domains.html', 64, microtime(true) + 60);
                return array($result['state'], $result['head'], $ftps->kinds);
            } catch (ForSalePublishException $e) {
                return array($e->reason, '', $ftps->kinds);
            }
        };
        $mlst_file = array(0, '', "250-Listing /www/domains.html\n type=file;size=9; /www/domains.html\n250 End");
        $no_mlst = array(21, '', '500 Unknown command');
        $missing_mlst = array(21, '', '550 No such file');
        $head = array(0, self::PAGE, '226 Done');
        $no_head = array(78, '', '550 No such file');
        $empty_folder = array(0, '', '226 Done');
        $listed = array(0, "-rw-r--r--    1 1001     1001         1234 Dec 06 22:19 domains.html\n", '226 Done');

        // MLST: a file is read, a link or folder isn't
        $this->assertSame(array(ForSalePublishTransport::FILE, substr(self::PAGE, 0, 64), array('mlst', 'head')), $inspect(array('mlst' => $mlst_file, 'head' => $head)));
        $this->assertSame(ForSalePublishTransport::LINK, $inspect(array('mlst' => array(0, '', " type=OS.unix=symlink; /www/domains.html\n250 End")))[0]);
        // 550 is only missing when the folder's listing doesn't name it, and the file can't be read
        $this->assertSame(array(ForSalePublishTransport::MISSING, '', array('mlst', 'folder', 'head')),
            $inspect(array('mlst' => $missing_mlst, 'folder' => $empty_folder, 'head' => $no_head)));
        $this->assertSame('check_failed', $inspect(array('mlst' => $missing_mlst, 'folder' => $listed))[0]);
        // ...also as its listing's last line with no line ending, and among many lines read one at a time
        $this->assertSame('check_failed', $inspect(array('mlst' => $missing_mlst, 'folder' => array(0, rtrim($listed[1]), '226 Done')))[0]);
        $many = str_repeat("-rw-r--r--    1 1001     1001         1234 Dec 06 22:19 other.html\r\n", 5000) . $listed[1];
        $this->assertSame('check_failed', $inspect(array('mlst' => $missing_mlst, 'folder' => array(0, $many, '226 Done')))[0]);
        // A listing spaced differently still names it, and a longer name that ends the same way is refused too (the
        // check only ever refuses more)
        $this->assertSame('check_failed', $inspect(array('mlst' => $missing_mlst, 'head' => $no_head,
            'folder' => array(0, "-rw-r--r--    1 1001     1001         1234 Dec 06 22:19  domains.html\n", '226 Done')))[0]);
        $this->assertSame('check_failed', $inspect(array('mlst' => $missing_mlst, 'head' => $no_head,
            'folder' => array(0, "-rw-r--r--    1 1001     1001         1234 Dec 06 22:19 old domains.html\n", '226 Done')))[0]);
        // A whole line too long to read, even with its line ending, stops the listing
        $this->assertSame('check_failed', $inspect(array('mlst' => $no_mlst, 'list' => array(0, $listed[1] . 'total ' . str_repeat('x', 65531) . "\n", '226 Done')))[0]);
        // A path listing cut off by a line too long to read can't be trusted
        $this->assertSame('check_failed', $inspect(array('mlst' => $no_mlst, 'list' => array(0, $listed[1] . str_repeat('x', 70000), '226 Done')))[0]);
        // A listing the server refuses is never an empty folder (unless the folder isn't there at all)
        $this->assertSame('check_failed', $inspect(array('mlst' => $missing_mlst, 'folder' => array(19, '', '550 Permission denied')))[0]);
        $this->assertSame('folder_missing', $inspect(array('mlst' => $missing_mlst, 'folder' => array(9, '', '550 No such folder'), 'cwd' => array(9, '', '550 No such folder')))[0]);
        // A file left out of every listing but still readable is checked like any other file
        $this->assertSame(array(ForSalePublishTransport::FILE, '<html>home'),
            array_slice($inspect(array('mlst' => $missing_mlst, 'folder' => $empty_folder, 'head' => array(0, '<html>home', '226 Done'))), 0, 2));
        // Without MLST, the path's own long listing decides
        $this->assertSame(array(ForSalePublishTransport::FILE, substr(self::PAGE, 0, 64), array('mlst', 'list', 'head')),
            $inspect(array('mlst' => $no_mlst, 'list' => $listed, 'head' => $head)));
        $this->assertSame(ForSalePublishTransport::LINK, $inspect(array('mlst' => $no_mlst, 'list' => array(0, "lrwxrwxrwx    1 0 0 10 Dec 06 22:19 domains.html -> index.html\n", '226 Done')))[0]);
        $this->assertSame(ForSalePublishTransport::FOLDER, $inspect(array('mlst' => $no_mlst, 'list' => array(0, "-rw-r--r-- 1 0 0 1 Dec 06 22:19 a\n-rw-r--r-- 1 0 0 1 Dec 06 22:19 b\n", '226 Done')))[0]);
        // A listing in a format that can't be read stops the run
        $this->assertSame('check_failed', $inspect(array('mlst' => $no_mlst, 'list' => array(0, "12-06-26  10:19PM  1234 domains.html\n", '226 Done')))[0]);
        $this->assertSame(ForSalePublishTransport::MISSING, $inspect(array('mlst' => $no_mlst, 'list' => $empty_folder, 'folder' => $empty_folder, 'head' => $no_head))[0]);
        // A file the listing calls a file but that can't be read is never written
        $this->assertSame('check_failed', $inspect(array('mlst' => $mlst_file, 'head' => $no_head))[0]);
        // Any other MLST answer stops the run
        $this->assertSame('check_failed', $inspect(array('mlst' => array(21, '', '421 Timeout')))[0]);
    }

    public function testSftpNeedsStreamSockets()
    {
        OutboundGuard::$test_stream_sockets = false;
        $destination = OutboundGuard::check('8.8.8.8', 22, OutboundGuard::ADMIN_PUBLISH);
        try {
            (new ForSalePublishSftp())->open($destination, '', microtime(true) + 60);
            $this->fail('It opened a connection');
        } catch (ForSalePublishException $e) {
            $this->assertSame('server_problem', $e->reason);
        }
    }

    // ---------------------------------------------------------------- the settings form's checks

    public function testTheFormsChecks()
    {
        $base = array('enabled' => 1, 'protocol' => 'sftp', 'host' => '8.8.8.8', 'port' => '', 'username' => 'me', 'auth' => 'password',
            'password' => 'secret', 'private_key' => '', 'remote_path' => '/www/domains.html', 'replace_existing' => 0);

        $checked = ForSalePublish::validate($base);
        $this->assertSame(array(), $checked['errors']);
        $this->assertSame(22, $checked['values']['port']);
        $this->assertSame(990, ForSalePublish::validate(array('protocol' => 'ftps_implicit') + $base)['values']['port']);
        $this->assertSame(21, ForSalePublish::validate(array('protocol' => 'ftps') + $base)['values']['port']);
        // FTPS always signs in with the password
        $this->assertSame('password', ForSalePublish::validate(array('protocol' => 'ftps', 'auth' => 'key') + $base)['values']['auth']);

        $errors = ForSalePublish::validate(array('host' => '', 'username' => '', 'remote_path' => '') + $base)['errors'];
        $this->assertSame(array('new_host', 'new_username', 'new_remote_path'), array_keys($errors));
        // Switched off, a half-filled form can be saved
        $this->assertSame(array(), ForSalePublish::validate(array('enabled' => 0, 'host' => '', 'username' => '', 'remote_path' => '') + $base)['errors']);

        $this->assertArrayHasKey('new_port', ForSalePublish::validate(array('port' => '70000') + $base)['errors']);
        $this->assertArrayHasKey('new_port', ForSalePublish::validate(array('port' => '22.5') + $base)['errors']);
        $this->assertArrayHasKey('new_protocol', ForSalePublish::validate(array('protocol' => 'ftp') + $base)['errors']);
        $this->assertArrayHasKey('new_host', ForSalePublish::validate(array('host' => '169.254.169.254') + $base)['errors']);
        $this->assertArrayHasKey('new_username', ForSalePublish::validate(array('username' => "me\r\nDELE x") + $base)['errors']);
        $this->assertArrayHasKey('new_password', ForSalePublish::validate(array('password' => "pw\r\nDELE x") + $base)['errors']);
        $this->assertArrayHasKey('new_password', ForSalePublish::validate(array('password' => SecretBox::PREFIX . 'x') + $base)['errors']);
        // The password's limit counts characters, as the form and its message do, not bytes
        $this->assertArrayNotHasKey('new_password', ForSalePublish::validate(array('password' => str_repeat('é', ForSalePublish::MAX_PASSWORD)) + $base)['errors']);
        $this->assertArrayHasKey('new_password', ForSalePublish::validate(array('password' => str_repeat('é', ForSalePublish::MAX_PASSWORD + 1)) + $base)['errors']);
        $this->assertArrayHasKey('new_remote_path', ForSalePublish::validate(array('remote_path' => '/www/../etc/x.html') + $base)['errors']);
        $this->assertArrayHasKey('new_private_key', ForSalePublish::validate(array('auth' => 'key', 'private_key' => 'not a key') + $base)['errors']);

        $key = \phpseclib3\Crypt\EC::createKey('Ed25519');
        $this->assertSame(array(), ForSalePublish::validate(array('auth' => 'key', 'private_key' => $key->toString('OpenSSH')) + $base)['errors']);
        // An encrypted key is refused, since the publisher can't ask for its passphrase. phpseclib can't encrypt a key with
        // bcrypt on 32-bit PHP, so this one is ready-made: a throwaway Ed25519 key made with ssh-keygen only for this test
        // (passphrase "passphrase", comment "domainmod-test-only") and never used anywhere else.
        $encrypted = "-----BEGIN OPENSSH PRIVATE KEY-----\n" . chunk_split(
            'b3BlbnNzaC1rZXktdjEAAAAACmFlczI1Ni1jdHIAAAAGYmNyeXB0AAAAGAAAABBdVar+Nh'
            . '5o8YUa3S2l1HfIAAAAIAAAAAEAAAAzAAAAC3NzaC1lZDI1NTE5AAAAIDhViSFqOhGLQYjp'
            . 'ip1x/u7XPqMeNioiSbwkKwVsD3n9AAAAoLKZuWE+yYVMAqDaBETvXId8nfqBsIN8U5XmXm'
            . 'vUJnRAy1kjzRPNdWlMSLHAx/FnCYZQoZqAT6F5t5YSX1sJN+8/2gfLcy9foPbqthkXQ5q8'
            . '+0hSxqudFcNIOmZrKLTiDYxwk9/26yC9Gz7SmwAw5OyKZvwATPjsxg3q90i22+G5RfZSdi'
            . '9/JOWNoW3oupiXOlnVB9Iifbeb40nhyAeI7LI=', 70, "\n") . "-----END OPENSSH PRIVATE KEY-----\n";
        // It really is an encrypted key: it loads with its passphrase (bcrypt needs 64-bit PHP)
        if (PHP_INT_SIZE === 8) {
            $this->assertInstanceOf(\phpseclib3\Crypt\Common\PrivateKey::class, \phpseclib3\Crypt\PublicKeyLoader::loadPrivateKey($encrypted, 'passphrase'));
        }
        $this->assertArrayHasKey('new_private_key', ForSalePublish::validate(array('auth' => 'key', 'private_key' => $encrypted) + $base)['errors']);
    }

    // Switching publishing off needs no new check of a saved server, so a server the rules now refuse can be switched off
    public function testPublishingCanAlwaysBeSwitchedOff()
    {
        OutboundGuard::configure('block');
        $base = array('enabled' => 0, 'protocol' => 'sftp', 'host' => '10.0.0.5', 'port' => '', 'username' => 'me',
            'auth' => 'password', 'password' => '', 'private_key' => '', 'remote_path' => '/www/domains.html', 'replace_existing' => 0);
        $saved = array('host' => '10.0.0.5', 'protocol' => 'sftp', 'port' => 22);
        $this->assertSame(array(), ForSalePublish::validate($base, $saved)['errors']);
        $this->assertArrayHasKey('new_host', ForSalePublish::validate(array('enabled' => 1) + $base, $saved)['errors']);
        $this->assertArrayHasKey('new_host', ForSalePublish::validate(array('host' => '10.0.0.6') + $base, $saved)['errors']);
        $this->assertArrayHasKey('new_host', ForSalePublish::validate(array('port' => '21') + $base, $saved)['errors']);
        $this->assertArrayHasKey('new_host', ForSalePublish::validate($base)['errors']);
    }

    // ---------------------------------------------------------------- publishing

    public function testAFirstPublishCreatesTheFile()
    {
        $pdo = $this->database();
        $transport = new FakePublishTransport();
        $result = $this->publisher($pdo, $transport)->publish();

        $this->assertSame(ForSalePublish::PUBLISHED, $result['outcome']);
        $this->assertSame(array('/home/me/public_html/domains.html' => self::PAGE), $transport->uploaded);
        $this->assertSame(array('open', 'signIn', 'inspect', 'folder', 'upload', 'close'), $transport->calls);
        $this->assertSame('8.8.8.8', $transport->destination->host);
        $row = $this->row($pdo);
        $this->assertSame(hash('sha256', self::PAGE), $row['last_hash']);
        $this->assertSame(5, (int) $row['last_hash_revision']);
        $this->assertSame(0, (int) $row['attempt_revision']);
        $this->assertSame(ForSalePublish::PUBLISHED, $row['last_outcome']);
    }

    public function testAnUnchangedPageIsntUploadedOnSchedule()
    {
        $pdo = $this->database(array('last_hash' => hash('sha256', self::PAGE), 'last_hash_revision' => 5));
        $transport = new FakePublishTransport();
        $publisher = $this->publisher($pdo, $transport);
        $this->assertSame(ForSalePublish::UNCHANGED, $publisher->publish()['outcome']);
        $this->assertSame(0, $publisher->made);
        $this->assertSame(ForSalePublish::UNCHANGED, $this->row($pdo)['last_outcome']);

        // Publish Now (and Run Now) always uploads
        $transport->state = ForSalePublishTransport::FILE;
        $transport->head = self::PAGE;
        $this->assertSame(ForSalePublish::PUBLISHED, $publisher->publish(true)['outcome']);
        $this->assertCount(1, $transport->uploaded);

        // A hash saved under other settings doesn't count
        $pdo = $this->database(array('last_hash' => hash('sha256', self::PAGE), 'last_hash_revision' => 4));
        $transport = new FakePublishTransport();
        $this->assertSame(ForSalePublish::PUBLISHED, $this->publisher($pdo, $transport)->publish()['outcome']);
    }

    public function testPublishingThatIsntSwitchedOnDoesNothingOnSchedule()
    {
        $pdo = $this->database(array('enabled' => 0));
        $transport = new FakePublishTransport();
        $publisher = $this->publisher($pdo, $transport);
        $this->assertSame('off', $publisher->publish()['outcome']);
        $this->assertSame(0, $publisher->made);
        // Publish Now still works
        $this->assertSame(ForSalePublish::PUBLISHED, $publisher->publish(true)['outcome']);
    }

    public function testAnotherFileIsNeverReplacedUnlessTheBoxIsTicked()
    {
        $pdo = $this->database(array('last_hash' => 'abc', 'last_hash_revision' => 5));
        $transport = new FakePublishTransport();
        $transport->state = ForSalePublishTransport::FILE;
        $transport->head = "<!DOCTYPE html>\n<title>My homepage</title>";
        $result = $this->publisher($pdo, $transport)->publish(true);
        $this->assertSame(array(ForSalePublish::FAILED, 'not_ours'), array($result['outcome'], $result['reason']));
        $this->assertSame(array(), $transport->uploaded);
        // Nothing was written, so the saved hash stays
        $this->assertSame('abc', $this->row($pdo)['last_hash']);
        $this->assertSame(0, (int) $this->row($pdo)['attempt_revision']);

        $pdo->exec("UPDATE for_sale_publish SET replace_existing = 1");
        $this->assertSame(ForSalePublish::PUBLISHED, $this->publisher($pdo, $transport)->publish(true)['outcome']);
        $this->assertCount(1, $transport->uploaded);
        // The box clears itself after the upload
        $this->assertSame(0, (int) $this->row($pdo)['replace_existing']);
    }

    public function testFoldersLinksAndMissingFoldersAreRefused()
    {
        foreach (array(ForSalePublishTransport::FOLDER, ForSalePublishTransport::LINK, ForSalePublishTransport::OTHER) as $state) {
            $pdo = $this->database(array('replace_existing' => 1));
            $transport = new FakePublishTransport();
            $transport->state = $state;
            $this->assertSame('not_a_file', $this->publisher($pdo, $transport)->publish(true)['reason'], $state);
            $this->assertSame(array(), $transport->uploaded);
        }
        $pdo = $this->database();
        $transport = new FakePublishTransport();
        $transport->folder = false;
        $this->assertSame('folder_missing', $this->publisher($pdo, $transport)->publish(true)['reason']);
        $this->assertSame(array(), $transport->uploaded);
    }

    public function testAnUploadThatStopsPartWayIsRepairedOnTheNextRun()
    {
        $pdo = $this->database(array('last_hash' => hash('sha256', self::PAGE), 'last_hash_revision' => 5));
        $transport = new FakePublishTransport();
        $transport->state = ForSalePublishTransport::FILE;
        $transport->head = self::PAGE;
        $transport->upload_fails = 'upload_failed';
        $this->assertSame('upload_failed', $this->publisher($pdo, $transport)->publish(true)['reason']);
        $row = $this->row($pdo);
        $this->assertSame('', $row['last_hash']);
        $this->assertSame(3, (int) $row['attempt_revision']);

        // The truncated file has lost its marker line, but this task wrote it, so the next (scheduled) run replaces it,
        // even though the page is the same
        $transport->upload_fails = '';
        $transport->head = '<!-- domains-fo';
        $this->assertSame(ForSalePublish::PUBLISHED, $this->publisher($pdo, $transport)->publish()['outcome']);
        $this->assertSame(0, (int) $this->row($pdo)['attempt_revision']);

        // An attempt saved under another destination doesn't count
        $pdo = $this->database(array('attempt_revision' => 2));
        $this->assertSame('not_ours', $this->publisher($pdo, $transport)->publish()['reason']);

        // Nor does one under this destination when the file there isn't what a stopped upload leaves (someone put their
        // own page at the path after an upload that never started writing)
        $pdo = $this->database(array('attempt_revision' => 3));
        $transport->head = "<!DOCTYPE html>\n<title>Home</title>\n";
        $this->assertSame('not_ours', $this->publisher($pdo, $transport)->publish()['reason']);
        $transport->head = '';
        $this->assertSame(ForSalePublish::PUBLISHED, $this->publisher($pdo, $transport)->publish()['outcome']);
    }

    public function testOnlyAnEmptyFileOrTheStartOfTheMarkerLooksUnfinished()
    {
        $this->assertTrue(ForSalePublish::isUnfinished(''));
        $this->assertTrue(ForSalePublish::isUnfinished('<!-- dom'));
        $this->assertTrue(ForSalePublish::isUnfinished(ForSaleList::MARKER));
        $this->assertFalse(ForSalePublish::isUnfinished(ForSaleList::MARKER . "\n"));
        $this->assertFalse(ForSalePublish::isUnfinished('<!-- x'));
        $this->assertFalse(ForSalePublish::isUnfinished('<html>'));
    }

    public function testNothingAboutTheAccountGoesToAServerWithAnotherKey()
    {
        $pdo = $this->database();
        $transport = new FakePublishTransport();
        $transport->key = 'ssh-ed25519 SHA256:somethingElse';
        $this->assertSame('host_key_changed', $this->publisher($pdo, $transport)->publish(true)['reason']);
        $this->assertSame(array('open', 'close'), $transport->calls);

        // No key confirmed yet: no connection at all
        $pdo = $this->database(array('host_key' => ''));
        $transport = new FakePublishTransport();
        $publisher = $this->publisher($pdo, $transport);
        $this->assertSame('host_key_new', $publisher->publish(true)['reason']);
        $this->assertSame(0, $publisher->made);

        // FTPS has no host key (its certificate is checked by cURL)
        $pdo = $this->database(array('protocol' => 'ftps', 'port' => 21, 'host_key' => ''));
        $transport = new FakePublishTransport();
        $transport->key = '';
        $this->assertSame(ForSalePublish::PUBLISHED, $this->publisher($pdo, $transport)->publish(true)['outcome']);
    }

    public function testTheGuardDecidesBeforeAnyConnection()
    {
        OutboundGuard::configure('block');
        $pdo = $this->database(array('host' => '10.0.0.5'));
        $transport = new FakePublishTransport();
        $publisher = $this->publisher($pdo, $transport);
        $this->assertSame('not_allowed', $publisher->publish(true)['reason']);
        $this->assertSame(0, $publisher->made);

        OutboundGuard::configure('block', array('publish' => array('10.0.0.5:22')));
        $this->assertSame(ForSalePublish::PUBLISHED, $this->publisher($pdo, $transport)->publish(true)['outcome']);
        $this->assertSame(array('10.0.0.5'), $transport->destination->addresses);
    }

    public function testSettingsChangedDuringARunAreNeverOverwritten()
    {
        // Changed before the upload: nothing is written
        $pdo = $this->database();
        $transport = new FakePublishTransport();
        $transport->on_inspect = function () use ($pdo) {
            $pdo->exec("UPDATE for_sale_publish SET config_revision = 6");
        };
        $result = $this->publisher($pdo, $transport)->publish(true);
        $this->assertSame('changed', $result['reason']);
        $this->assertSame(array(), $transport->uploaded);
        $this->assertSame('', $this->row($pdo)['last_outcome']);

        // Changed during the upload: the result isn't saved, so the new settings' first run uploads again
        $pdo = $this->database();
        $transport = new FakePublishTransport();
        $transport->on_upload = function () use ($pdo) {
            $pdo->exec("UPDATE for_sale_publish SET config_revision = 6");
        };
        $this->assertSame(ForSalePublish::PUBLISHED, $this->publisher($pdo, $transport)->publish(true)['outcome']);
        $this->assertSame('', $this->row($pdo)['last_hash']);
        // The finished attempt is cleared all the same, so the file isn't later taken for an unfinished one
        $this->assertSame(0, (int) $this->row($pdo)['attempt_revision']);

        // So is a Replace the Existing File the upload used, while the destination is the same
        $pdo = $this->database(array('replace_existing' => 1));
        $transport = new FakePublishTransport();
        $transport->state = ForSalePublishTransport::FILE;
        $transport->head = '<html>home';
        $transport->on_upload = function () use ($pdo) {
            $pdo->exec("UPDATE for_sale_publish SET config_revision = 6");
        };
        $this->assertSame(ForSalePublish::PUBLISHED, $this->publisher($pdo, $transport)->publish(true)['outcome']);
        $this->assertSame(0, (int) $this->row($pdo)['replace_existing']);
        // ...but not one ticked for a destination saved meanwhile
        $pdo = $this->database(array('replace_existing' => 1));
        $transport->on_upload = function () use ($pdo) {
            $pdo->exec("UPDATE for_sale_publish SET config_revision = 6, destination_revision = 4");
        };
        $this->assertSame(ForSalePublish::PUBLISHED, $this->publisher($pdo, $transport)->publish(true)['outcome']);
        $this->assertSame(1, (int) $this->row($pdo)['replace_existing']);
    }

    public function testFailuresAreRecordedAndNeverHoldACredential()
    {
        $pdo = $this->database(array('password' => 'hunter2-secret'));
        $transport = new FakePublishTransport();
        $transport->sign_in_fails = true;
        $result = $this->publisher($pdo, $transport)->publish(true);
        $this->assertSame('sign_in', $result['reason']);
        $this->assertSame('hunter2-secret', $transport->secret);
        $row = $this->row($pdo);
        $this->assertSame(array(ForSalePublish::FAILED, 'sign_in'), array($row['last_outcome'], $row['last_error']));
        $this->assertStringNotContainsString('hunter2', ForSalePublish::errorText('sign_in'));
        $this->assertSame($row['last_error'], (new ForSalePublishException('sign_in'))->getMessage());
    }

    public function testARestoreInProgressStopsARun()
    {
        RestoreLock::$test_state = array('state' => 'held', 'flag' => true);
        $pdo = $this->database();
        $transport = new FakePublishTransport();
        $publisher = $this->publisher($pdo, $transport);
        $this->assertSame('busy', $publisher->publish(true)['outcome']);
        $this->assertSame(0, $publisher->made);
    }

    // ---------------------------------------------------------------- Test Connection

    public function testTestConnectionKeepsAKeyToConfirmAndNeverSignsInBeforeIt()
    {
        $pdo = $this->database(array('host_key' => ''));
        $transport = new FakePublishTransport();
        $test = $this->publisher($pdo, $transport)->test();
        $this->assertSame(self::FINGERPRINT, $test['pending']);
        $this->assertSame(array('open', 'close'), $transport->calls);
        $this->assertSame(array(self::FINGERPRINT, 3), array($this->row($pdo)['pending_host_key'], (int) $this->row($pdo)['pending_revision']));
        $this->assertSame('warning', end($test['lines'])[0]);

        // A server that no longer offers the confirmed key's type is tried again offering every type, so its new key shows
        $pdo = $this->database();
        $transport = new FakePublishTransport();
        $transport->refuse_key_types = true;
        $transport->key = 'ssh-rsa SHA256:another';
        $test = $this->publisher($pdo, $transport)->test();
        $this->assertSame(array('ssh-ed25519', ''), $transport->key_types);
        $this->assertSame('ssh-rsa SHA256:another', $test['pending']);
        $this->assertNotContains('signIn', $transport->calls);

        // A key that matches the confirmed one drops a different key an earlier test found, so it's no longer offered
        $pdo = $this->database(array('pending_host_key' => 'ssh-rsa SHA256:another', 'pending_revision' => 3));
        $this->publisher($pdo, new FakePublishTransport())->test();
        $this->assertSame('', $this->row($pdo)['pending_host_key']);

        // Confirmed, it signs in and checks the folder and path, writing nothing
        $pdo = $this->database();
        $transport = new FakePublishTransport();
        $test = $this->publisher($pdo, $transport)->test();
        $this->assertSame('', $test['pending']);
        $this->assertSame(array('open', 'signIn', 'folder', 'inspect', 'close'), $transport->calls);
        $this->assertSame(array(), $transport->uploaded);
        $this->assertSame(array('success', 'success', 'success', 'success', 'info', 'info'), array_column($test['lines'], 0));

        // A path the next publish would refuse (a folder, or a file that isn't the For Sale page) ends with that refusal,
        // without the note about what the first publish checks
        foreach (array(array(ForSalePublishTransport::FOLDER, ''), array(ForSalePublishTransport::FILE, '<html>mine')) as list($state, $head)) {
            $transport = new FakePublishTransport();
            $transport->state = $state;
            $transport->head = $head;
            $test = $this->publisher($this->database(), $transport)->test();
            $this->assertSame('danger', end($test['lines'])[0], $state);
        }
    }

    // ---------------------------------------------------------------- the task

    public function testTheTaskMapsEachOutcome()
    {
        $task = new class extends ForSalePublishTask {
            public $outcome = array();
            public $always = null;

            protected function worker(\PDO $pdo)
            {
                $task = $this;
                return new class($pdo, $task) extends ForSalePublish {
                    private $task;

                    public function __construct(\PDO $pdo, $task)
                    {
                        parent::__construct($pdo);
                        $this->task = $task;
                    }

                    public function publish($always = false)
                    {
                        $this->task->always = $always;
                        return $this->task->outcome;
                    }
                };
            }
        };
        $pdo = new \PDO('sqlite::memory:');
        $context = new TaskContext(true, $pdo);

        $task->outcome = array('outcome' => ForSalePublish::PUBLISHED, 'reason' => '', 'message' => '');
        $this->assertSame(TaskResult::SUCCESS, $task->run($context)->status);
        $this->assertTrue($task->always);
        $task->run(new TaskContext(false, $pdo));
        $this->assertFalse($task->always);

        $task->outcome = array('outcome' => ForSalePublish::UNCHANGED, 'reason' => '', 'message' => '');
        $this->assertSame(TaskResult::NOTHING, $task->run($context)->status);
        $task->outcome = array('outcome' => 'busy', 'reason' => '', 'message' => 'Busy.');
        $this->assertSame('Busy.', $task->run($context)->fact('busy_message'));

        $task->outcome = array('outcome' => ForSalePublish::FAILED, 'reason' => 'sign_in', 'message' => '');
        $result = $task->run($context);
        $this->assertSame(array('code' => 'publish', 'reason' => 'sign_in'), $result->error);
        $this->assertFalse($result->retry);
        $this->assertSame(ForSalePublish::errorText('sign_in'), ScheduledTask::errorText(ScheduledTask::encodeError($result->error)));
        $task->outcome = array('outcome' => ForSalePublish::FAILED, 'reason' => 'timeout', 'message' => '');
        $this->assertTrue($task->run($context)->retry);
    }

    public function testEveryReasonHasItsOwnSentence()
    {
        $reasons = array('not_set_up', 'host_key_new', 'host_key_changed', 'unreadable', 'not_allowed', 'dns', 'server_problem',
            'timeout', 'connect', 'ssh', 'ftp', 'tls', 'no_tls', 'sign_in', 'bad_key', 'folder_missing', 'not_a_file', 'not_ours',
            'check_failed', 'write_refused', 'upload_failed', 'changed', 'demo');
        $texts = array_map(array(ForSalePublish::class, 'errorText'), $reasons);
        $this->assertCount(count($reasons), array_unique($texts));
        $this->assertNotContains(ForSalePublish::errorText('something new'), $texts);
        foreach (ForSalePublish::NO_RETRY as $reason) $this->assertContains($reason, $reasons);
    }

    // An upload that stopped part-way can leave a file whose start is neither the page's marker nor an unfinished copy of
    // it, which the next run refuses as not_ours, so the message says what to do then (small fixes batch 4)
    public function testAPartWayUploadSaysWhenReplaceIsNeeded()
    {
        $text = ForSalePublish::errorText('upload_failed');
        $this->assertSame('The upload stopped part-way. The next run tries the whole page again, and if it says another file is already at the remote path, tick Replace the Existing File and save.', $text);
        $this->assertStringContainsString('is already at the remote path', ForSalePublish::errorText('not_ours'));
        $this->assertStringContainsString('Replace the Existing File', ForSalePublish::errorText('not_ours'));
    }

    public function testFtpsCertificateWordingSaysWhatTheCheckNeeds()
    {
        // The TLS failure says why it usually happens, and reaches the page escaped
        $tls = "The TLS connection to the server couldn't be set up, such as when its certificate isn't from a trusted authority or doesn't match the Host, so publishing stopped.";
        $this->assertSame($tls, ForSalePublish::errorText('tls'));
        $failed = TaskResult::failed('publish', array('reason' => 'tls'), true);
        $this->assertSame(array(array('danger', htmlspecialchars($tls, ENT_QUOTES, 'UTF-8'))),
            (new ForSalePublishTask())->runNowMessages($failed, null, new TaskContext(true, new \PDO('sqlite::memory:'))));
        $this->assertStringContainsString('couldn&#039;t', htmlspecialchars($tls, ENT_QUOTES, 'UTF-8'));

        // The Host field's help says which name to use for FTPS, and it's the Host field's own help
        $help = "The server's host name or IP address. For FTPS, use the name on the server's certificate, such as your web host's server name, since the certificate must be from a trusted authority and match this name.";
        $source = self::source('admin/for-sale-publish/index.php');
        $this->assertSame(1, substr_count($source, $help));
        $this->assertSame(1, substr_count($source, "\$form->showInputText('new_host', _('Host'), _(\"" . $help . "\"), \$new_host,"));
    }

    // ---------------------------------------------------------------- how it's wired in

    public function testItsWiredIntoTheRestOfTheApp()
    {
        $this->assertSame(array('ForSalePublishTask', 145), ScheduledTasks::TASKS[ForSalePublish::TASK_SLUG]);
        $this->assertSame(ForSalePublish::TASK_DESCRIPTION, (new ForSalePublishTask())->description());
        $this->assertSame(array('password', 'private_key'), SecretBox::COLUMNS['for_sale_publish']);
        $this->assertContains('for_sale_publish', ChangeHistory::RUNTIME_TABLES);
        foreach (ChangeHistory::BACKUP_TABLES as $tables) $this->assertNotContains('for_sale_publish', $tables);
        $this->assertStringContainsString("'notification_channels', 'for_sale_publish')", self::source('classes/DomainMOD/KeyState.php'));
        $this->assertStringContainsString('ForSalePublish::restoreCleanup($pdo, self::restoredVersion($pdo));', self::source('classes/DomainMOD/RestoreRecovery.php'));
        // What the restore's cleanup does: the table always goes, and comes back empty only for a database new enough
        foreach (array(array('5.0.0', false), array(null, false), array(ForSalePublish::AVAILABLE_FROM, true)) as list($restored, $created)) {
            $pdo = new RecordingPdo();
            ForSalePublish::restoreCleanup($pdo, $restored);
            $sql = array_column($pdo->log, 'sql');
            $this->assertSame("DROP TABLE IF EXISTS `for_sale_publish`", $sql[0], (string) $restored);
            $this->assertSame($created, (bool) $pdo->statementsWith('CREATE TABLE IF NOT EXISTS `for_sale_publish`'), (string) $restored);
            $this->assertSame(array(), $pdo->statementsWith('INSERT'), (string) $restored);
        }

        $installer = self::source('install/go.php');
        $this->assertStringContainsString('$pdo->query(DomainMOD\\ForSalePublish::tableSql());', $installer);
        $this->assertStringContainsString("'publish-for-sale', '145', '0', '1'", $installer);

        // Every page and handler is administrators only, and the handlers take POSTs with the token only
        foreach (array('index.php', 'test.php', 'publish.php') as $page) {
            $this->assertStringContainsString("\$system->checkAdminUser(\$_SESSION['s_is_admin'] ?? 0);", self::source('admin/for-sale-publish/' . $page));
        }
        foreach (array('test.php', 'publish.php') as $page) {
            $source = self::source('admin/for-sale-publish/' . $page);
            $this->assertStringContainsString("\$csrf->checkPost(WEB_ROOT . '/admin/for-sale-publish/');", $source);
            $this->assertStringContainsString("\$system->readOnlyCheck(WEB_ROOT . '/admin/for-sale-publish/');", $source);
            $this->assertStringContainsString('if (DEMO_INSTALLATION == true) {', $source);
        }
        $this->assertStringContainsString('->runNow($task_id,', self::source('admin/for-sale-publish/publish.php'));
        $this->assertStringContainsString('$schedule->getTaskLock($task_id)', self::source('admin/for-sale-publish/test.php'));

        // The table matches what install/go.php and the update create
        $sql = ForSalePublish::tableSql();
        foreach (array('`password` TEXT', '`private_key` TEXT', '`config_revision`', '`destination_revision`', '`attempt_revision`',
                     '`pending_host_key`', '`last_hash` VARCHAR(64)') as $column) {
            $this->assertStringContainsString($column, $sql);
        }
    }

    public function testTheSaveFirstNoteIsShownOnlyWithTheButtons()
    {
        $source = self::source('admin/for-sale-publish/index.php');
        $note = "htmlspecialchars(_('Test Connection and Publish Now use the saved settings, so save any changes below first.'), ENT_QUOTES, 'UTF-8')";
        $this->assertSame(1, substr_count($source, $note));
        $this->assertSame(1, substr_count($source, 'Test Connection and Publish Now use the saved settings'));

        // The block that shows Test Connection and Publish Now: the note is its last line, straight before the brace that closes
        // it, with no other brace in between, so the note can't end up outside it
        $opening = 'if ($can_change && $row) { ?>';
        $start = strpos($source, $opening);
        $this->assertNotFalse($start);
        $paragraph = '<p id="domainmod-publish-help" class="text-body-secondary small mb-4"><?php echo ' . $note . '; ?></p>';
        $end = strpos($source, $paragraph . "<?php\n    }\n", $start);
        $this->assertNotFalse($end);
        $block = substr($source, $start + strlen($opening), $end - $start - strlen($opening));
        $this->assertStringNotContainsString('{', $block);
        $this->assertStringNotContainsString('}', $block);
        // Both buttons point screen readers at the note
        foreach (array("'test.php', _('Test Connection')", "'publish.php', _('Publish Now')") as $button) {
            $this->assertMatchesRegularExpression('/echo \$layout->htmxTaskButton\(' . preg_quote($button, '/') . "[^;]*' class=\"btn btn-outline-secondary\" aria-describedby=\"domainmod-publish-help\"'\);/", $block);
        }
    }

    // Domains for Sale links administrators to For Sale Publishing, in its introduction, and only administrators, since
    // only they can open the page (the 5.01.0 docs audit found no way there from Domains for Sale)
    public function testDomainsForSaleLinksAdministratorsToPublishing()
    {
        $source = self::source('domains/for-sale.php');
        $link = "    if (\$is_admin) {\n        // TRANSLATORS: The two %s wrap the link to Administration -> For Sale Publishing and must stay.\n        echo '<p>' . sprintf(htmlspecialchars(_('Set up %sAdministration -> For Sale Publishing%s to upload the page to your website automatically whenever it changes.'), ENT_QUOTES, 'UTF-8'),\n"
            . "            '<a href=\"' . WEB_ROOT . '/admin/for-sale-publish/\">', '</a>') . '</p>';\n    }\n";
        $this->assertSame(1, substr_count($source, $link));
        $this->assertSame(1, substr_count($source, '/admin/for-sale-publish/'));
        $this->assertStringContainsString("\$is_admin = (int) (\$_SESSION['s_is_admin'] ?? 0) === 1;", $source);
        // It follows the introduction, inside the part shown when domain investing is available
        $intro = strpos($source, "Nothing else about your domains or this installation is included.'), ENT_QUOTES, 'UTF-8') . '</p>';");
        $this->assertNotFalse($intro);
        $this->assertGreaterThan($intro, strpos($source, $link));
        $this->assertLessThan(strpos($source, "if (!\$rows) {"), strpos($source, $link));
        // The page it links to is still for administrators only
        $this->assertStringContainsString("\$system->checkAdminUser(\$auth_flags['admin']);", self::source('admin/for-sale-publish/index.php'));
    }

    // Publish Automatically's help gives the task's real schedule: every 10 minutes, which can't be changed, since the
    // Task Scheduler only changes a daily task's run time (it said "every 10 minutes unless you change it")
    public function testPublishAutomaticallySaysTheTaskRunsEvery10Minutes()
    {
        $source = self::source('admin/for-sale-publish/index.php');
        $this->assertSame(1, substr_count($source, "echo \$form->showSwitch(_('Publish Automatically'), _('The Publish the For Sale Page task in the Task Scheduler checks every 10 minutes and uploads the page after any change. Publish Now always uploads it.'), 'new_enabled', \$new_enabled, "));
        $this->assertStringNotContainsString('unless you change it', $source);
        // Both ways the task is added (a fresh install, and the row put back when it's missing) run it every 10 minutes
        $this->assertStringContainsString("'Every 10 Minutes', '*/10 * * * *', 'publish-for-sale'", self::source('install/go.php'));
        $this->assertStringContainsString("('Publish the For Sale Page', :description, 'Every 10 Minutes', '*/10 * * * *', '\" . self::TASK_SLUG . \"', '145',", self::source('classes/DomainMOD/ForSalePublish.php'));
        $this->assertStringContainsString("(new Scheduler())->getNextRun('*/10 * * * *', 'UTC')", self::source('classes/DomainMOD/ForSalePublish.php'));
        $this->assertStringContainsString("if (!\$task || \$task->interval !== 'Daily') {", self::source('admin/scheduler/update.php'));
    }

} //@formatter:on
