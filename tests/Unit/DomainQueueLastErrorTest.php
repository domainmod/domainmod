<?php
/**
 * /tests/Unit/DomainQueueLastErrorTest.php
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
//@formatter:off
namespace DomainMOD\Tests\Unit;

use DomainMOD\DomainQueue;
use DomainMOD\Dynadot;
use DomainMOD\Log;
use DomainMOD\Tests\Support\FakeDatabase;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Time;
use PHPUnit\Framework\TestCase;

/*
 * Why a Domain Queue list or queued domain is still pending: from the 5.01.0 update, a failed registrar call saves the
 * registrar's own message (or the queue's own reason when it gave none) in the row's last_error, whether or not Debug
 * Mode is on, and a later call that works clears it. The Import Queue page shows the reason, escaped, with when it was
 * last tried.
 */
class DomainQueueLastErrorTest extends TestCase
{
    const SAVE_LIST = 'UPDATE `domain_queue_list` SET last_error = :last_error WHERE id = :id';
    const SAVE_DOMAIN = 'UPDATE `domain_queue` SET last_error = :last_error WHERE id = :id';
    const COLUMN_CHECK = "AND `TABLE_NAME` = 'domain_queue_list'";

    protected function setUp(): void
    {
        DomainQueue::resetLastErrorAvailable();
        (new \ReflectionProperty(DomainQueue::class, 'list_last_attempt'))->setValue(null, null);
        Dynadot::$last_call_skipped = false;
        Dynadot::$last_list_sent = false;
        Dynadot::$last_list_fell_back = null;
        Dynadot::$list_reserve = 0;
    }

    protected function tearDown(): void
    {
        DomainQueue::resetLastErrorAvailable();
    }

    public function testAFailedListStaysPendingWithTheRegistrarsMessageUntilACallWorks()
    {
        $pdo = $this->database();
        $queue = $this->queue($pdo, true);
        $queue->list_result = function ($queue) {
            $queue->setRegistrarError('Invalid request IP: 198.51.100.7 (1011150)');
            return array('', '');
        };

        $queue->processQueueList();

        $this->assertSame(array('registrar|Invalid request IP: 198.51.100.7 (1011150)'), $this->saved($pdo, self::SAVE_LIST));
        $this->assertSame(array(), $pdo->ran("finished = '1'"), 'the list is never marked finished');
        $this->assertCount(1, $pdo->ran("UPDATE domain_queue_list SET processing = '0' WHERE id = :list_id"));

        // the next run gets the list, which clears the reason
        $pdo = $this->database();
        $queue = $this->queue($pdo, true);
        $queue->list_result = function () { return array(1, array()); };

        $queue->processQueueList();

        $this->assertCount(1, $pdo->ran("finished = '1'"));
        $this->assertSame(array(''), $this->saved($pdo, self::SAVE_LIST));
    }

    public function testAListWithNoMessageOrAnErrorGetsTheQueuesOwnReason()
    {
        $cases = array(
            'no message' => array(function () { return array('', ''); }, 'no_domain_list'),
            'an error' => array(function () { throw new \RuntimeException('Table domain_queue is full'); }, 'processing_error'),
        );

        foreach ($cases as $name => list($result, $expected)) {

            $this->setUp();
            $pdo = $this->database();
            $queue = $this->queue($pdo, true);
            $queue->list_result = $result;

            $queue->processQueueList();

            $this->assertSame(array($expected), $this->saved($pdo, self::SAVE_LIST), $name);

        }
    }

    public function testNothingIsSavedBeforeTheUpdateOrForADynadotListThatSentNothing()
    {
        $pdo = $this->database();
        $queue = $this->queue($pdo, false);
        $queue->list_result = function () { return array('', ''); };
        $queue->processQueueList();
        $this->assertSame(array(), $pdo->ran('SET last_error'));

        $this->setUp();
        $pdo = $this->database(array('FROM domain_queue_list AS dql' => array($this->row(5, 'Dynadot'))));
        $queue = $this->queue($pdo, true);
        $queue->list_result = function () {
            Dynadot::$last_list_sent = false;
            return array('', '');
        };
        $queue->processQueueList();
        $this->assertSame(array(), $pdo->ran('SET last_error'));
    }

    public function testAFailedSaveDoesNotStopTheRun()
    {
        $pdo = $this->database(array('SET last_error' => new \RuntimeException('Lost the connection'),
                                     'FROM domain_queue_list AS dql' => array($this->row(5, 'Namecheap'), $this->row(6, 'Namecheap'))));
        $queue = $this->queue($pdo, true);
        $queue->log = $this->createMock(Log::class);
        $logged = array();
        $queue->log->method('error')->willReturnCallback(function ($message, $extra = array()) use (&$logged) {
            $logged[] = array($message, $extra['ID'] ?? null);
        });
        $calls = 0;
        $queue->list_result = function () use (&$calls) {
            $calls++;
            return array('', '');
        };

        $queue->processQueueList();

        $this->assertSame(2, $calls);
        $this->assertSame(array(array('Unable to save why a Domain Queue item is still pending', 5),
            array('Unable to save why a Domain Queue item is still pending', 6)), $logged);
    }

    public function testAQueuedDomainKeepsItsReasonAndAnAnswerClearsIt()
    {
        $pdo = $this->database(array('FROM domain_queue AS dq' => array($this->row(1, 'Namecheap'), $this->row(2, 'Namecheap'))));
        $queue = $this->queue($pdo, true);
        $answers = array(
            function ($queue) {
                $queue->setRegistrarError('Domain name not found (2019166)');
                return array('', '', array(), '', '');
            },
            function () { return array('', '', array(), '', ''); },
        );
        $queue->registrar_info = function ($queue) use (&$answers) {
            return (array_shift($answers))($queue);
        };

        $queue->processQueueDomain();

        $this->assertSame(array('registrar|Domain name not found (2019166)', 'no_domain_details'), $this->saved($pdo, self::SAVE_DOMAIN));

        // a full answer clears the reason before the import starts (the import itself isn't reached on the fake)
        $this->setUp();
        $pdo = $this->database(array('FROM domain_queue AS dq' => array($this->row(1, 'Namecheap'))));
        $queue = $this->queue($pdo, true);
        $queue->registrar_info = function () { return array('', '2030-01-01', array('ns1.example.com'), '1', '1'); };

        $queue->processQueueDomain();

        $this->assertSame('', $this->saved($pdo, self::SAVE_DOMAIN)[0]);
    }

    public function testASkippedDynadotDomainKeepsItsReason()
    {
        $pdo = $this->database(array('FROM domain_queue AS dq' => array($this->row(1, 'Dynadot'))));
        $queue = $this->queue($pdo, true);
        $queue->registrar_info = function () {
            Dynadot::$last_call_skipped = true;
            return array('', '', array(), '', '');
        };

        $queue->processQueueDomain();

        $this->assertSame(array(), $pdo->ran('SET last_error'));
    }

    public function testTheColumnsAreUsedFromTheUpdateOnly()
    {
        $shapes = array(array('domain_queue_list', 'last_error', 'varchar(255)', 'NO', "''"),
                        array('domain_queue', 'last_error', 'varchar(255)', 'NO', "''"));
        $cases = array(
            array('5.01.0', $shapes, true),
            array('5.02.0', $shapes, true),
            array('5.0.0', $shapes, false),
            array('5.01.0', array($shapes[0]), false),
            array('5.01.0', array($shapes[0], array('domain_queue', 'last_error', 'text', 'NO', null)), false),
        );

        foreach ($cases as list($version, $columns, $expected)) {

            DomainQueue::resetLastErrorAvailable();
            $pdo = $this->database(array('FROM settings' => $version, 'COLUMN_TYPE, IS_NULLABLE' => $columns));
            $this->assertSame($expected, DomainQueue::lastErrorAvailable($pdo), $version . ' ' . count($columns));

        }

        DomainQueue::resetLastErrorAvailable();
        $this->assertFalse(DomainQueue::lastErrorAvailable($this->database(array('FROM settings' => new \RuntimeException('No table')))));
    }

    public function testTheSavedReasonFitsTheColumn()
    {
        $queue = Instance::withoutConstructor(DomainQueue::class);

        $this->assertSame('no_domain_list', $queue->lastErrorValue('', 'no_domain_list'));
        $this->assertSame('no_domain_list', $queue->lastErrorValue("  \n ", 'no_domain_list'));
        $this->assertSame('registrar|Bad key', $queue->lastErrorValue("Bad\tkey ", 'no_domain_list'));
        $this->assertSame('registrar|Bad ' . "\u{FFFD}" . ' key', $queue->lastErrorValue("Bad \u{1F600} key", 'no_domain_list'));
        $this->assertSame(DomainQueue::LAST_ERROR_LENGTH, mb_strlen($queue->lastErrorValue(str_repeat('é', 400), 'no_domain_list'), 'UTF-8'));
    }

    // The page's Status cell shows the reason escaped, as a registrar's message is text from outside DomainMOD
    public function testThePageShowsTheReasonEscapedWithWhenItWasLastTried()
    {
        $saved_zone = $_SESSION['s_default_timezone'] ?? null;
        $_SESSION['s_default_timezone'] = 'UTC';

        try {

            $queue = Instance::withoutConstructor(DomainQueue::class, array('time' => new Time()));

            $html = $queue->getLastErrorHtml('registrar|<script>alert("x")</script> & more', '2026-12-05 10:00:00');
            $this->assertStringNotContainsString('<script>', $html);
            $this->assertSame('<BR>Will retry: the registrar replied &quot;<bdi>&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; more</bdi>&quot;'
                . '<BR>Last tried: <bdi dir="ltr">2026-12-05 10:00:00</bdi>', $html);

            $this->assertSame("<BR>Will retry: the registrar didn&#039;t return a domain list", $queue->getLastErrorHtml('no_domain_list', '1970-01-01 00:00:00'));
            $this->assertSame('', $queue->getLastErrorHtml('', '2026-12-05 10:00:00'));
            $this->assertSame('Will retry: an error stopped it from being processed', $queue->getLastErrorMessage('processing_error'));
            $this->assertSame("Will retry: the registrar didn't return the domain's details", $queue->getLastErrorMessage('no_domain_details'));

        } finally {

            if ($saved_zone === null) unset($_SESSION['s_default_timezone']); else $_SESSION['s_default_timezone'] = $saved_zone;

        }
    }

    // Both Status cells and the exports use the saved reason, and the page reads the columns only from the update
    public function testThePageAndExportsUseTheReason()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/queue/index.php');

        $this->assertStringContainsString('$queue_last_error_available = DomainMOD\DomainQueue::lastErrorAvailable($pdo);', $page);
        $this->assertStringContainsString('($queue_last_error_available ? "dql.last_attempt, dql.last_error, " : "")', $page);
        $this->assertStringContainsString('($queue_last_error_available ? "dq.last_attempt, dq.last_error, " : "")', $page);
        $this->assertStringContainsString("echo \$queue->getLastErrorHtml(\$row_lists->last_error ?? '', \$row_lists->last_attempt ?? '');", $page);
        $this->assertStringContainsString("echo \$queue->getLastErrorHtml(\$row_domains->last_error ?? '', \$row_domains->last_attempt ?? '');", $page);
        $this->assertStringContainsString("\$queue->getLastErrorMessage(\$row_lists->last_error ?? '')", $page);
        $this->assertStringContainsString("DomainMOD\\Export::decoded(\$export_processing . ': ' . \$export_reason)", $page);
        $this->assertStringContainsString("DomainMOD\\Export::decoded(\$export_processing . ': ' . \$queue->getLastErrorMessage(\$row_domains->last_error))", $page);
    }

    // Freenom's API has shut down (see Freenom::isShutDown()), so its list is finished with nothing added, and its
    // queued domain fails with that reason, without asking the API, rather than either being retried
    public function testAFreenomListAndDomainEndWithoutAskingTheApi()
    {
        $pdo = $this->database(array('FROM domain_queue_list AS dql' => array($this->row(5, 'Freenom'))));
        $queue = $this->queue($pdo, true);
        $queue->list_result = function () { throw new \LogicException('Freenom\'s API was asked for a list'); };

        $queue->processQueueList();

        // The list is finished with why it has no domains, in one update, for the Import Queue page, and no other list
        // gets a finished reason
        $finished = $pdo->ran("UPDATE domain_queue_list SET processing = '0', ready_to_import = '2', finished = '1', last_error = :last_error WHERE id = :list_id");
        $this->assertCount(1, $finished);
        $this->assertSame('registrar_shut_down', $finished[0][1]['last_error']);
        $this->assertSame(array(), $pdo->ran("UPDATE domain_queue_list SET processing = '0', ready_to_import = '2', finished = '1' WHERE id = :list_id"));
        $this->assertSame(array(), $this->saved($pdo, self::SAVE_LIST));
        $this->assertSame(array(), $pdo->queriesWith('START TRANSACTION'));
        $this->assertSame("Freenom's API has shut down", $queue->getFinishedListReason('registrar_shut_down'));
        $this->assertSame('', $queue->getFinishedListReason(''));
        $this->assertSame('', $queue->getFinishedListReason('no_domain_list'));

        // Before the database update adds the column, the list is still finished, without the reason
        $this->setUp();
        $pdo = $this->database(array('FROM domain_queue_list AS dql' => array($this->row(5, 'Freenom'))));
        $queue = $this->queue($pdo, false);
        $queue->list_result = function () { throw new \LogicException('Freenom\'s API was asked for a list'); };

        $queue->processQueueList();

        $this->assertCount(1, $pdo->ran("UPDATE domain_queue_list SET processing = '0', ready_to_import = '2', finished = '1' WHERE id = :list_id"));
        $this->assertSame(array(), $pdo->ran('last_error = :last_error'));

        // A log that can't be written comes after the list is finished, so it can't send the list back to be retried
        $this->setUp();
        $pdo = $this->database(array('FROM domain_queue_list AS dql' => array($this->row(5, 'Freenom'))));
        $queue = $this->queue($pdo, true);
        $queue->log = $this->createStub(Log::class);
        $queue->log->method('warning')->willThrowException(new \RuntimeException('no log'));
        $queue->list_result = function () { throw new \LogicException('Freenom\'s API was asked for a list'); };

        $queue->processQueueList();

        $this->assertCount(1, $pdo->ran("finished = '1', last_error = :last_error WHERE id = :list_id"));
        $this->assertSame(array(), $pdo->ran("UPDATE domain_queue_list SET processing = '0' WHERE id = :list_id"));

        $this->setUp();
        $pdo = $this->database(array('FROM domain_queue AS dq' => array($this->row(1, 'Freenom'))));
        $queue = $this->queue($pdo, true);
        $queue->registrar_info = function () { throw new \LogicException('Freenom\'s API was asked for details'); };

        $queue->processQueueDomain();

        $invalid = $pdo->ran("UPDATE domain_queue SET finished = '1', invalid_domain = '1', processing = '0', message = :message WHERE id = :queue_domain_id");
        $this->assertCount(1, $invalid);
        $this->assertSame('registrar_shut_down', $invalid[0][1]['message']);
        $this->assertSame("Freenom's API has shut down", $queue->getRdapMessage('registrar_shut_down'));
        $this->assertSame('Freenom&#039;s API has shut down', $queue->getRdapMessageHtml('registrar_shut_down'));
        $this->assertSame(array(), $pdo->ran('SET last_error'), 'a finished domain has no reason to wait');
    }

    /*
     * A DomainQueue on the fake database whose registrar calls are callables, given the queue ($registrar_info for
     * details, $list_result for lists), with the last_error columns there or not ($available)
     */
    private function queue($pdo, $available)
    {
        $queue = new class extends DomainQueue {
            public $registrar_info;
            public $list_result;

            public function __construct()
            {
            }

            public function setRegistrarError($message)
            {
                $this->registrar_error = $message;
            }

            public function fetchRegistrarInfo($api_registrar_name, $registrar_account_id, $domain)
            {
                return ($this->registrar_info)($this);
            }

            protected function getRegistrarDomainList($row)
            {
                return ($this->list_result)($this);
            }

            public function copyToHistoryList() { }
            public function copyToHistoryDomain() { }
            public function processRdapQueue() { }
        };
        $queue->deeb = (object) array('cnxx' => $pdo);
        $queue->log = $this->createStub(Log::class);
        $queue->time = $this->createStub(Time::class);
        (new \ReflectionProperty(DomainQueue::class, 'last_error_available'))->setValue(null, array(spl_object_id($pdo) => $available));
        return $queue;
    }

    // A fake database that keeps each statement that ran, with the values bound to it, in $ran
    private function database(array $answers = array())
    {
        $answers += array(self::COLUMN_CHECK => '1', 'FROM domain_queue_list AS dql' => array($this->row(5, 'Namecheap')));

        return new class($answers) extends FakeDatabase {
            public $statements = array();
            private $prepared = '';
            private $bound = array();

            public function prepare($sql)
            {
                parent::prepare($sql);
                $this->prepared = $sql;
                $this->bound = array();
                return $this;
            }

            public function query($sql)
            {
                parent::prepare($sql);
                $this->statements[] = array($sql, array());
                return $this;
            }

            public function bindValue($name, $value, $type = null)
            {
                $this->bound[$name] = $value;
                return true;
            }

            public function execute($params = null)
            {
                $this->statements[] = array($this->prepared, $this->bound);
                return true;
            }

            public function exec($sql)
            {
                $this->statements[] = array($sql, array());
                return 0;
            }

            public function quote($value)
            {
                return "'" . str_replace("'", "''", (string) $value) . "'";
            }

            // The statements that ran with $text in their SQL (white space made single), each as array(SQL, values)
            public function ran($text)
            {
                return array_values(array_filter($this->statements, function ($statement) use ($text) {
                    return strpos(trim(preg_replace('/\s+/', ' ', $statement[0])), $text) !== false;
                }));
            }
        };
    }

    // The last_error values saved by statements with $text in them, in order
    private function saved($pdo, $text)
    {
        return array_map(function ($statement) { return $statement[1]['last_error']; }, $pdo->ran($text));
    }

    private function row($id, $api_registrar_name)
    {
        return (object) array('id' => $id, 'api_registrar_id' => 1, 'domain' => 'example' . $id . '.com',
            'owner_id' => 1, 'registrar_id' => 1, 'account_id' => 1, 'created_by' => 1,
            'api_registrar_name' => $api_registrar_name);
    }

} //@formatter:on
