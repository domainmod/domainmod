<?php
/**
 * /tests/Unit/ExpirationEmailDayTest.php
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

use DomainMOD\Email;
use DomainMOD\ExpirationEmailTask;
use DomainMOD\Log;
use DomainMOD\TaskContext;
use DomainMOD\TaskResult;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Time;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The expiry email recorded per scheduled day (user_settings.expiration_email_day, see Email::sendExpirations() and
 * ExpirationEmailTask): a scheduled run saves the day for each send the transport accepted, while the address is still
 * the one it went to, so its retry sends only to the users who haven't had it. Run Now sends to everyone and saves
 * nothing. The users live in a small stand-in database, and the mailer only records what it's given. DEBUG_MODE is a
 * constant, so each test runs in its own process.
 */
#[RunTestsInSeparateProcesses]
class ExpirationEmailDayTest extends TestCase
{
    const DAY = '2026-12-07';

    private $log_file;

    protected function setUp(): void
    {
        define('SOFTWARE_TITLE', 'DomainMOD');
        define('DB_NAME', 'domainmod_test');
        define('DEBUG_MODE', 1);
        define('EMAIL_ENCODING_TYPE', 'UTF-8');
        $_SESSION = array();
        // PHP's error log goes to a file, so the lines can be checked (and a separate process doesn't print them)
        $this->log_file = tempnam(sys_get_temp_dir(), 'dm-email-day-');
        ini_set('error_log', $this->log_file);
    }

    protected function tearDown(): void
    {
        if (is_file($this->log_file)) unlink($this->log_file);
    }

    // A scheduled run saves the day only for accepted sends, its result is a failure with the counts, and the retry
    // sends only to the rest
    public function testOnlyAcceptedSendsAreRecorded()
    {
        $users = new DayUsers(array(1 => 'a@example.com', 2 => 'b@example.com'));
        $email = $this->email($users);
        $email->refused = array('b@example.com');

        $result = $this->attempt($email, self::DAY);
        $this->assertSame(array('a@example.com', 'b@example.com'), $email->sent_to);
        $this->assertSame(self::DAY, $users->day[1]);
        $this->assertSame('1970-01-01', $users->day[2]);
        $this->assertSame(TaskResult::FAILED, $result->status);
        $this->assertSame(array('code' => 'email_failed', 'failed' => 1, 'recipients' => 2, 'unrecorded' => 0), $result->error);
        $this->assertTrue($result->retry);
        $this->assertSame(array(), $_SESSION, 'nothing is written to a session');

        // The retry
        $email->sent_to = array();
        $email->refused = array();
        $result = $this->attempt($email, self::DAY);
        $this->assertSame(array('b@example.com'), $email->sent_to);
        $this->assertSame(TaskResult::SUCCESS, $result->status);
        $this->assertSame(self::DAY, $users->day[2]);
    }

    // Run Now sends to every subscribed user and saves nothing, with today's messages
    public function testRunNowSendsToEveryoneAndRecordsNothing()
    {
        $users = new DayUsers(array(1 => 'a@example.com', 2 => 'b@example.com'));
        $users->day[1] = self::DAY;
        $email = $this->email($users);

        $task = new DayEmailTask($email);
        $context = new TaskContext(true, $users->pdo);
        $result = $task->run($context);
        $this->assertSame(array('a@example.com', 'b@example.com'), $email->sent_to);
        $this->assertSame(array(), $users->pdo->statementsWith('UPDATE user_settings'));
        $this->assertSame(array(array('success', 'Expiration Email Sent')), $task->runNowMessages($result, false, $context));

        $email->refused = array('a@example.com');
        $result = $task->run($context);
        $this->assertSame(array(array('danger', "The expiration email couldn&#039;t be sent to 1 of 2 users. Check the email settings in System Settings.")),
            $task->runNowMessages($result, false, $context));
    }

    // The address is read again just before each send: a new address gets it and is recorded, and a user made inactive
    // or unsubscribed is skipped
    public function testEachUserIsReadAgainBeforeTheirSend()
    {
        $users = new DayUsers(array(1 => 'a@example.com', 2 => 'b@example.com', 3 => 'c@example.com'));
        $email = $this->email($users);
        $users->after_list = function (DayUsers $users) {
            $users->address[1] = 'new-a@example.com';
            $users->active[2] = false;
            $users->subscribed[3] = false;
        };

        $result = $this->attempt($email, self::DAY);
        $this->assertSame(array('new-a@example.com'), $email->sent_to);
        $this->assertSame(self::DAY, $users->day[1]);
        $this->assertSame(TaskResult::SUCCESS, $result->status);

        // The only user unsubscribing before their send leaves nothing tried, so it's 'nothing', not 'done'
        $users = new DayUsers(array(1 => 'a@example.com'));
        $email = $this->email($users);
        $users->after_list = function (DayUsers $users) {
            $users->subscribed[1] = false;
        };
        $result = $this->attempt($email, self::DAY);
        $this->assertSame(array(), $email->sent_to);
        $this->assertSame(TaskResult::NOTHING, $result->status);
    }

    // The pause between emails comes before each user is read again, so the address and subscription are read just
    // before the send, with no pause between the reread and the send
    public function testThePauseComesBeforeTheReread()
    {
        $users = new DayUsers(array(1 => 'a@example.com', 2 => 'b@example.com'));
        $email = $this->email($users);
        $email->users = $users;

        $this->attempt($email, self::DAY);
        $this->assertSame(array('reread 1', 'pause', 'reread 2'), $users->events);

        // Users skipped by their reread add no pauses: one pause follows each send
        $users = new DayUsers(array(1 => 'a@example.com', 2 => 'b@example.com', 3 => 'c@example.com', 4 => 'd@example.com'));
        $email = $this->email($users);
        $email->users = $users;
        $users->after_list = function (DayUsers $users) {
            $users->active[2] = false;
            $users->subscribed[3] = false;
        };
        $this->attempt($email, self::DAY);
        $this->assertSame(array('reread 1', 'pause', 'reread 2', 'reread 3', 'reread 4'), $users->events);
        $this->assertSame(array('a@example.com', 'd@example.com'), $email->sent_to);
    }

    // An address changed after the send was accepted and before its day was saved (a change of case included, since
    // the match is BINARY) leaves the user pending: a success with no failure counted, and the retry sends to the new
    // address. An address stored escaped (o&#039;brien) is matched as stored.
    public function testAnAddressChangedAfterTheSendIsPending()
    {
        $users = new DayUsers(array(1 => 'A@example.com', 2 => 'o&#039;brien@example.com'));
        $email = $this->email($users);
        $email->after_send = function ($address) use ($users) {
            if ($address === 'A@example.com') $users->address[1] = 'a@example.com';
        };

        $result = $this->attempt($email, self::DAY);
        $this->assertSame(array('A@example.com', 'o&#039;brien@example.com'), $email->sent_to);
        $this->assertSame('1970-01-01', $users->day[1]);
        $this->assertSame(self::DAY, $users->day[2]);
        $this->assertSame(TaskResult::SUCCESS, $result->status);
        $this->assertSame(1, $result->pending);
        $this->assertStringContainsString('BINARY u.email_address = :address', $users->pdo->statementsWith('UPDATE user_settings')[0]['sql']);

        $email->sent_to = array();
        $email->after_send = null;
        $this->attempt($email, self::DAY);
        $this->assertSame(array('a@example.com'), $email->sent_to);
    }

    // A day that can't be saved is tried once more, the other users are still sent it, and the result is a failure, so
    // the retry sends it again rather than missing it
    public function testADayThatCantBeSavedIsAFailure()
    {
        $users = new DayUsers(array(1 => 'a@example.com', 2 => 'b@example.com'));
        $users->record_fails = array(1);
        $email = $this->email($users);

        $result = $this->attempt($email, self::DAY);
        $this->assertSame(array('a@example.com', 'b@example.com'), $email->sent_to);
        $this->assertCount(3, $users->pdo->statementsWith('UPDATE user_settings'));
        $this->assertSame(TaskResult::FAILED, $result->status);
        $this->assertSame(array('code' => 'email_failed', 'failed' => 0, 'recipients' => 2, 'unrecorded' => 1), $result->error);
        $this->assertSame(self::DAY, $users->day[2]);
        // PHP's error log has the user's id and the exception's class, never its message
        $logged = (string) file_get_contents($this->log_file);
        $this->assertStringContainsString('the expiration email day could not be saved for user 1 (PDOException)', $logged);
        $this->assertStringNotContainsString('Lock wait timeout', $logged);
    }

    // Nobody subscribed with something expiring is 'nothing', with no warning written anywhere, and Run Now says so
    public function testNobodySubscribedIsNothing()
    {
        $users = new DayUsers(array());
        $email = $this->email($users);
        $task = new DayEmailTask($email);

        $result = $this->attempt($email, self::DAY);
        $this->assertSame(TaskResult::NOTHING, $result->status);
        $this->assertSame(array(), $_SESSION);
        $this->assertSame(array(), $email->getExpEmRecip());
        $this->assertSame(array(array('danger', 'No Users Are Subscribed')), $task->runNowMessages($result, false, new TaskContext(true, $users->pdo)));

        $email->expiring = false;
        $result = $this->attempt($email, self::DAY);
        $this->assertSame(TaskResult::NOTHING, $result->status);
        $this->assertSame(array(array('success', 'No Upcoming Expirations')), $task->runNowMessages($result, false, new TaskContext(true, $users->pdo)));
    }

    // The day is the date of the time being run in the task's own zone, on the first attempt and every retry, and Run
    // Now (or no time) has none
    // The failure message never reads "1 of 1 user"
    public function testTheFailureTextForOneRecipientNamesItPlainly()
    {
        $this->assertSame("The expiration email couldn't be sent to its recipient. Check the email settings in System Settings.",
            ExpirationEmailTask::failedText(1, 1));
        $this->assertSame("The expiration email couldn't be sent to 1 of 2 users. Check the email settings in System Settings.",
            ExpirationEmailTask::failedText(1, 2));
    }

    public function testTheDayComesFromTheScheduledTime()
    {
        $context = new TaskContext(false, null, null, 0, '2026-12-08 04:00:00', true, 'America/Vancouver');
        $this->assertSame('2026-12-07', $context->scheduledDay());
        $this->assertSame('2026-12-08', (new TaskContext(false, null, null, 0, '2026-12-08 04:00:00', false, 'UTC'))->scheduledDay());
        $this->assertSame('', (new TaskContext(true, null, null, 0, '2026-12-08 04:00:00', false, 'UTC'))->scheduledDay());
        $this->assertSame('', (new TaskContext(false, null))->scheduledDay());
    }

    // A send the transport accepted stays a sent one when its log line can't be written
    public function testAnAcceptedSendWhoseLogFailsIsStillSent()
    {
        $email = Instance::withoutConstructor(LoglessEmail::class, array('from_address' => 'from@example.com',
            'log' => Instance::withoutConstructor(ThrowingLog::class)));
        $this->assertTrue($email->intPhpMail('Expiration', 'a@example.com', 'Subject', '<p>Hi</p>', 'Hi'));
        $this->assertStringContainsString('a sent email could not be logged (PDOException)', (string) file_get_contents($this->log_file));

        $smtp = (string) file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Smtp.php');
        $this->assertMatchesRegularExpression("/if \\(\\\$sent\\) \\{\\s+\\/\\/[^\\n]*\\n\\s+\\/\\/[^\\n]*\\n\\s+try \\{\\s+\\\$log_message = \\\$email_title . ' ' . _\\('Email :: SEND SUCCEEDED'\\);/", $smtp);
    }

    // A refused send whose log line can't be written is still a failed send, not an exception, so the expiry email goes
    // on to its next user
    public function testARefusedSendWhoseLogFailsIsStillAFailure()
    {
        $email = Instance::withoutConstructor(RefusingEmail::class, array('from_address' => 'from@example.com',
            'log' => Instance::withoutConstructor(ThrowingLog::class)));
        $this->assertFalse($email->intPhpMail('Expiration', 'a@example.com', 'Subject', '<p>Hi</p>', 'Hi'));
        $this->assertStringContainsString('a failed email could not be logged (PDOException)', (string) file_get_contents($this->log_file));

        // SMTP's failed sends all log through logFailure(), which catches its own errors
        $smtp = (string) file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Smtp.php');
        $this->assertSame(0, substr_count($smtp, '$this->log->error($log_message, $log_extra);') - 1);
        $this->assertSame(4, substr_count($smtp, '$this->logFailure($log_message, $log_extra);'));
    }

    private function email(DayUsers $users)
    {
        return Instance::withoutConstructor(DayEmail::class, array('deeb' => (object) array('cnxx' => $users->pdo),
            'time' => new Time(), 'number_of_days' => 60));
    }

    // One scheduled attempt for $day (or Run Now with ''), through the task
    private function attempt(DayEmail $email, $day)
    {
        $scheduled_for = $day === '' ? '1970-01-01 00:00:00' : $day . ' 07:00:00';
        return (new DayEmailTask($email))->run(new TaskContext($day === '', $email->deeb->cnxx, null, 0, $scheduled_for, false, 'UTC'));
    }
}

// A small users and user_settings table behind a RecordingPdo, answering the queries the expiry email sends
class DayUsers
{
    public $address = array();
    public $active = array();
    public $subscribed = array();
    public $day = array();
    public $record_fails = array();
    public $after_list = null;
    public $events = array();
    public $pdo;

    public function __construct(array $addresses)
    {
        foreach ($addresses as $id => $address) {
            $this->address[$id] = $address;
            $this->active[$id] = true;
            $this->subscribed[$id] = true;
            $this->day[$id] = '1970-01-01';
        }
        $this->pdo = new RecordingPdo(array(
            'SELECT u.id, u.email_address' => function ($sql, $params) {
                $rows = array();
                foreach (array_keys($this->address) as $id) {
                    if ($this->wants($id, $params['day'] ?? null, $sql)) $rows[] = array('id' => $id, 'email_address' => $this->address[$id]);
                }
                if ($this->after_list !== null) ($this->after_list)($this);
                return $rows;
            },
            'AND u.id = :user_id' => function ($sql, $params) {
                $id = $params['user_id'];
                $this->events[] = 'reread ' . $id;
                return $this->wants($id, $params['day'], $sql) ? array(array('email_address' => $this->address[$id])) : array();
            },
            'UPDATE user_settings' => function ($sql, $params) {
                $id = $params['user_id'];
                if (in_array($id, $this->record_fails, true)) throw new \PDOException('Lock wait timeout');
                // BINARY: byte for byte, case included
                if (($this->address[$id] ?? null) !== $params['address'] || $this->day[$id] === $params['day']) return array();
                $this->day[$id] = $params['day'];
                return array(array());
            }));
    }

    // Whether a user matches a query, applying only the conditions its SQL really has, so a query that leaves one out
    // fails the tests
    private function wants($id, $day, $sql)
    {
        return isset($this->address[$id])
            && ($this->active[$id] || strpos($sql, "u.active = '1'") === false)
            && ($this->subscribed[$id] || strpos($sql, "us.expiration_emails = '1'") === false)
            && ($day === null || $this->day[$id] !== $day || strpos($sql, 'us.expiration_email_day <> :day') === false);
    }
}

// The expiry email with something expiring, an empty message, and a mailer that only records the addresses it's given
class DayEmail extends Email
{
    public $sent_to = array();
    public $refused = array();
    public $after_send = null;
    public $expiring = true;

    public function checkExpiring($from_cron = false)
    {
        return $this->expiring ? array(array((object) array('id' => 1)), '0', array()) : false;
    }

    public function send($email_title, $to_address, $subject, $message_html, $message_text, $timeout = null)
    {
        $this->sent_to[] = $to_address;
        if ($this->after_send !== null) ($this->after_send)($to_address);
        return !in_array($to_address, $this->refused, true);
    }

    public $users = null;

    protected function pause()
    {
        if ($this->users !== null) $this->users->events[] = 'pause';
    }

    public function messageTopHtml($subject) { return ''; }
    public function messageTopText() { return ''; }
    public function showDomainsHtml($result_domains, $timestamp_basic) { return ''; }
    public function showDomainsText($result_domains, $timestamp_basic) { return ''; }
    public function showSslHtml($result_ssl, $timestamp_basic) { return ''; }
    public function showSslText($result_ssl, $timestamp_basic) { return ''; }
    public function showHostingHtml($result_hosting) { return ''; }
    public function showHostingText($result_hosting) { return ''; }
    public function messageBottomHtml() { return ''; }
    public function messageBottomText() { return ''; }
}

// The task, with the stand-in mailer
class DayEmailTask extends ExpirationEmailTask
{
    private $stand_in;

    public function __construct(Email $email)
    {
        $this->stand_in = $email;
    }

    protected function email()
    {
        return $this->stand_in;
    }
}

// A mailer whose PHPMailer accepts every message without sending it
class LoglessEmail extends Email
{
    public function getMailer()
    {
        return new AcceptingMailer();
    }
}

class AcceptingMailer extends PHPMailer
{
    public function send()
    {
        return true;
    }
}

// A mailer whose PHPMailer refuses every message
class RefusingEmail extends Email
{
    public function getMailer()
    {
        return new RefusingMailer();
    }
}

class RefusingMailer extends PHPMailer
{
    public function send()
    {
        return false;
    }
}

// A log that can't be written
class ThrowingLog extends Log
{
    public function addEntry($level, $message, $extra_info)
    {
        throw new \PDOException('The log table is gone');
    }
} //@formatter:on
