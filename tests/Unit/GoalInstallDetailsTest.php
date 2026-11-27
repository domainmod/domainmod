<?php
/**
 * /tests/Unit/GoalInstallDetailsTest.php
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

use DomainMOD\Goal;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Time;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The install and upgrade activity (DomainMOD\Goal): the install type is recorded and sent with it once the database
 * update that adds its columns has run, and nothing that identifies anyone is recorded or sent. SOFTWARE_VERSION is
 * a constant, so each test runs in its own process and defines it itself.
 */
#[RunTestsInSeparateProcesses]
class GoalInstallDetailsTest extends TestCase
{
    public function testAnUpgradeRecordsTheInstallDetails()
    {
        define('SOFTWARE_VERSION', '4.27.0');
        $bound = array();
        $sql = '';
        $goal = $this->goal($this->pdo(true, $sql, $bound));
        $goal->upgrade('4.26.0');

        $this->assertStringContainsString('`language`, install_type, files_writable, insert_time', $sql);
        $this->assertStringContainsString(':act_language, :act_install_type, :act_files_writable, :insert_time', $sql);
        $this->assertSame('git', $bound['act_install_type']);
        $this->assertSame('unknown', $bound['act_files_writable']);
        $this->assertSame('4.26.0', $bound['act_old_version']);
    }

    public function testAnInstallRecordsTheInstallDetails()
    {
        define('SOFTWARE_VERSION', '4.27.0');
        $bound = array();
        $sql = '';
        $goal = $this->goal($this->pdo(true, $sql, $bound));
        $goal->installation();

        $this->assertStringContainsString("('i', 'n/a', :act_software_version", $sql);
        $this->assertStringContainsString(':act_install_type, :act_files_writable', $sql);
        $this->assertSame('git', $bound['act_install_type']);
    }

    // An upgrade from an older version records its activity in an update block before the one that adds the columns
    public function testWithoutTheColumnsTheActivityIsRecordedAsBefore()
    {
        define('SOFTWARE_VERSION', '4.26.0');
        $bound = array();
        $sql = '';
        $goal = $this->goal($this->pdo(false, $sql, $bound));
        $goal->upgrade('4.25.0');

        $this->assertStringContainsString('(type, old_version, new_version, ip, agent, `language`, insert_time)', $sql);
        $this->assertArrayNotHasKey('act_install_type', $bound);
        $this->assertFalse($goal->details_read);
    }

    public function testAFailedColumnCheckRecordsTheActivityWithoutThem()
    {
        define('SOFTWARE_VERSION', '4.27.0');
        $bound = array();
        $statement = $this->createMock(\PDOStatement::class);
        $statement->method('bindValue')->willReturnCallback(function ($name, $value) use (&$bound) {
            $bound[$name] = $value;
            return true;
        });
        $statement->expects($this->once())->method('execute')->willReturn(true);
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('query')->willThrowException(new \PDOException('denied'));
        $pdo->method('prepare')->willReturn($statement);

        $this->goal($pdo)->upgrade('4.26.0');

        $this->assertArrayNotHasKey('act_install_type', $bound);
    }

    public function testTheDetailsAreSentWithTheActivity()
    {
        $row = (object) array('id' => 7, 'type' => 'u', 'old_version' => '4.26.0', 'new_version' => '4.27.0',
            'ip' => '10.0.0.1', 'agent' => 'Agent', 'language' => 'en', 'insert_time' => '2026-11-19 10:00:00',
            'install_type' => 'docker', 'files_writable' => 'unknown');
        $goal = $this->goalSending(true, $row);
        $goal->remote();

        $this->assertStringContainsString('SELECT id, type, old_version, new_version, install_type', $goal->select);
        $this->assertStringNotContainsString('files_writable', $goal->select);
        $this->assertSame(array('https://domainmod.org/upgraded/index.php?ov=4.26.0&nv=4.27.0&it=docker'), $goal->sent);
    }

    // Only the event, the versions, and the install type are sent (as of 4.28.0), even for an activity queued with an
    // IP address, user agent, language, and times by an older release before the upgrade
    public function testNothingElseIsSent()
    {
        $row = (object) array('id' => 7, 'type' => 'u', 'old_version' => '4.27.0', 'new_version' => '4.28.0',
            'ip' => '203.0.113.9', 'agent' => 'Mozilla/5.0 Agent', 'language' => 'fr-CA', 'insert_time' => '2026-11-26 10:00:00',
            'install_type' => 'zip', 'files_writable' => 'yes');
        $goal = $this->goalSending(true, $row);
        $goal->remote();

        $this->assertSame(array('https://domainmod.org/upgraded/index.php?ov=4.27.0&nv=4.28.0&it=zip'), $goal->sent);
        foreach (array('ip=', 'a=', 'l=', 'ti=', 'tu=', 'w=', '203.0.113.9', 'Mozilla', 'fr-CA', '2026-11-26') as $absent) {
            $this->assertStringNotContainsString($absent, $goal->sent[0]);
        }
        foreach (array('ip', 'agent', '`language`', 'insert_time', 'files_writable') as $column) {
            $this->assertStringNotContainsString($column, $goal->select);
        }
    }

    // Nothing that identifies the server or the person signing in is recorded either: those columns get 'unknown'
    public function testNothingIdentifyingIsRecorded()
    {
        define('SOFTWARE_VERSION', '4.28.0');
        $_SERVER['SERVER_ADDR'] = '203.0.113.9';
        $_SERVER['REMOTE_ADDR'] = '198.51.100.7';
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Agent';
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'fr-CA';
        $bound = array();
        $sql = '';
        $goal = $this->goal($this->pdo(true, $sql, $bound));
        $goal->upgrade('4.27.0');

        $this->assertSame('unknown', $bound['act_ip_address']);
        $this->assertSame('unknown', $bound['act_agent']);
        $this->assertSame('unknown', $bound['act_language']);
        $this->assertSame('unknown', $bound['act_files_writable']);
        $this->assertSame('git', $bound['act_install_type']);
    }

    public function testWithoutTheColumnsNothingExtraIsSent()
    {
        $row = (object) array('id' => 7, 'type' => 'i', 'old_version' => 'n/a', 'new_version' => '4.26.0');
        $goal = $this->goalSending(false, $row);
        $goal->remote();

        $this->assertStringNotContainsString('install_type', $goal->select);
        $this->assertSame(array('https://domainmod.org/installed/index.php?v=4.26.0'), $goal->sent);
    }

    public function testTheValuesAreEncodedInTheUrl()
    {
        $row = (object) array('id' => 7, 'type' => 'i', 'old_version' => 'n/a', 'new_version' => '4.27.0',
            'install_type' => 'a&b c');
        $goal = $this->goalSending(true, $row);
        $goal->remote();

        $this->assertStringEndsWith('&it=a%26b+c', $goal->sent[0]);
    }

    // Nothing is kept once a notice is sent (as of 4.28.0): each row is deleted, not marked sent, just before its notice
    public function testEachRowIsDeletedJustBeforeItsNoticeIsSent()
    {
        $rows = array(
            (object) array('id' => 7, 'type' => 'i', 'old_version' => 'n/a', 'new_version' => '4.27.0', 'install_type' => 'zip'),
            (object) array('id' => 8, 'type' => 'u', 'old_version' => '4.27.0', 'new_version' => '4.28.0', 'install_type' => 'zip'));
        $goal = $this->goalSending(true, $rows);
        $goal->remote();

        $this->assertCount(1, $goal->prepared);
        $this->assertMatchesRegularExpression("/DELETE FROM goal_activity\s+WHERE id = :id\s+AND new_activity = '1'/", $goal->prepared[0]);
        $this->assertStringNotContainsString('UPDATE', $goal->prepared[0]);
        $this->assertSame(array('delete id=7', 'send', 'delete id=8', 'send'), $goal->log);
        $this->assertCount(2, $goal->sent);
    }

    // A row another sign-in deleted first has already been sent by it, so it isn't sent again
    public function testARowAnotherSignInTookIsNotSentAgain()
    {
        $row = (object) array('id' => 7, 'type' => 'i', 'old_version' => 'n/a', 'new_version' => '4.28.0', 'install_type' => 'zip');
        $goal = $this->goalSending(true, $row, 0);
        $goal->remote();

        $this->assertSame(array('delete id=7'), $goal->log);
        $this->assertSame(array(), $goal->sent);
    }

    // With nothing waiting, nothing is deleted or sent
    public function testNothingWaitingDeletesAndSendsNothing()
    {
        $goal = $this->goalSending(true, array());
        $goal->remote();

        $this->assertSame(array(), $goal->prepared);
        $this->assertSame(array(), $goal->log);
    }

    // The 4.28.0 database update (its draft until the version bump, then the update file) deletes the rows older releases
    // kept after sending, and blanks the IP address, user agent, and language in the rows still waiting, with the same
    // 'unknown' that 4.28.0 records, inside its transaction and before the new version is saved
    public function testTheUpdateDeletesSentRowsAndBlanksWaitingOnes()
    {
        $goal = Instance::withoutConstructor(Goal::class);
        $this->assertSame(array('unknown', 'unknown', 'unknown'), array($goal->getIp(), $goal->getAgent(), $goal->getLanguage()));
        $draft = DIR_ROOT . '/.data/release/v4.28.0/v4.28.0-db/update-block.php';
        $updates = (string) file_get_contents(DIR_ROOT . '/_includes/updates/4.24.02-current.inc.php');
        $start = strpos($updates, "if (\$current_db_version === '4.27.0') {");
        $block = is_file($draft) ? (string) file_get_contents($draft) : ($start !== false ? substr($updates, $start) : '');
        if ($block !== '') {
            $flat = preg_replace('/\s+/', ' ', $block);
            $transaction = strpos($flat, '$pdo->beginTransaction();');
            $version = strpos($flat, '$upgrade->database($new_version);');
            $delete = strpos($flat, "DELETE FROM goal_activity WHERE new_activity = '0'");
            $blank = strpos($flat, "UPDATE goal_activity SET ip = 'unknown', agent = 'unknown', `language` = 'unknown' WHERE new_activity = '1'");
            foreach (array($transaction, $version, $delete, $blank) as $at) $this->assertNotFalse($at);
            foreach (array($delete, $blank) as $at) {
                $this->assertGreaterThan($transaction, $at);
                $this->assertLessThan($version, $at);
            }
        }
    }

    /*
     * A stand-in database: SHOW COLUMNS lists goal_activity's columns (with the two new ones when $has_columns), and the
     * one prepared insert's SQL and bound values are collected.
     */
    private function pdo($has_columns, &$sql, &$bound)
    {
        $columns = array('id', 'type', 'old_version', 'new_version', 'ip', 'agent', 'language', 'new_activity', 'insert_time', 'update_time');
        if ($has_columns) array_splice($columns, 7, 0, array('install_type', 'files_writable'));
        $show = $this->createMock(\PDOStatement::class);
        $show->method('fetchAll')->with(\PDO::FETCH_COLUMN)->willReturn($columns);

        $insert = $this->createMock(\PDOStatement::class);
        $insert->method('bindValue')->willReturnCallback(function ($name, $value) use (&$bound) {
            $bound[$name] = $value;
            return true;
        });
        $insert->expects($this->once())->method('execute')->willReturn(true);

        $pdo = $this->createMock(\PDO::class);
        $pdo->method('query')->with('SHOW COLUMNS FROM `goal_activity`')->willReturn($show);
        $pdo->expects($this->once())->method('prepare')->willReturnCallback(function ($query) use (&$sql, $insert) {
            $sql = $query;
            return $insert;
        });
        return $pdo;
    }

    // A Goal with a stand-in database, whose install is a Git clone the web server can't write to
    private function goal($pdo)
    {
        return new class($pdo) extends Goal {
            public $details_read = false;

            public function __construct($pdo)
            {
                $this->deeb = (object) array('cnxx' => $pdo);
                $this->time = new Time();
            }

            protected function getInstallDetails()
            {
                $this->details_read = true;
                return array('git', 'no');
            }
        };
    }

    /*
     * A Goal whose waiting activity rows are $rows (one row, or an array of them), with the URLs it would send collected
     * instead of sent. The delete's SQL is kept, and each delete (with the parameter and id bound to it) and send is
     * logged in order. $deleted is how many rows each delete removes (0 when another sign-in has already taken the row).
     */
    private function goalSending($has_columns, $rows, $deleted = 1)
    {
        $rows = is_array($rows) ? $rows : array($rows);
        $select = $this->createMock(\PDOStatement::class);
        $select->method('fetchAll')->willReturn($rows);
        $delete = $this->createMock(\PDOStatement::class);
        $pdo = $this->createMock(\PDO::class);

        $goal = new class($has_columns, $pdo) extends Goal {
            public $sent = array();
            public $select = '';
            public $prepared = array();
            public $log = array();
            public $bound = null;
            private $has_columns;

            public function __construct($has_columns, $pdo)
            {
                $this->has_columns = $has_columns;
                $this->time = new Time();
                $this->deeb = (object) array('cnxx' => $pdo);
            }

            protected function hasInstallColumns()
            {
                return $this->has_columns;
            }

            public function triggerGoal($goal_url)
            {
                $this->sent[] = $goal_url;
                $this->log[] = 'send';
            }
        };

        $delete->method('bindValue')->willReturnCallback(function ($name, $value) use ($goal) {
            $goal->bound = $name . '=' . $value;
            return true;
        });
        $delete->method('execute')->willReturnCallback(function () use ($goal) {
            $goal->log[] = 'delete ' . $goal->bound;
            return true;
        });
        $delete->method('rowCount')->willReturn($deleted);
        $pdo->method('prepare')->willReturnCallback(function ($query) use ($goal, $delete) {
            $goal->prepared[] = $query;
            return $delete;
        });
        $pdo->method('query')->willReturnCallback(function ($query) use ($goal, $select) {
            $goal->select = $query;
            return $select;
        });

        return $goal;
    }

} //@formatter:on
