<?php
/**
 * /tests/Unit/ChangeHistoryClearTest.php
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
use DomainMOD\ChangeHistoryClear;
use DomainMOD\RestoreLock;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Clear Change History and the removal loop it shares with pruning (ChangeHistory::removePrefix()): the prefix rule,
 * the permanent records stepped past, the completion record written in the last deletion's transaction, part-way runs,
 * the page's checks, and pruning still stopping when the retention setting changes
 */
#[RunTestsInSeparateProcesses]
class ChangeHistoryClearTest extends TestCase
{
    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
        define('SOFTWARE_TITLE', 'DomainMOD');
        define('DB_NAME', 'domainmod');
        RestoreLock::$test_state = array('state' => 'held', 'flag' => false);
    }

    /*
     * A history of $rows (each array(id, changed_time) or array(id, changed_time, 'permanent')) a removal reads in id
     * order: the batch read and the look-ahead both answer from it, and deleted ids go
     */
    private function history(array $rows, $fail_on_batch = 0, array $extra = array())
    {
        $state = array('rows' => array(), 'batch' => 0);
        foreach ($rows as $row) {
            $state['rows'][(int) $row[0]] = array('id' => $row[0], 'operation_id' => 1, 'changed_time' => $row[1],
                'item_type' => isset($row[2]) ? 'system' : 'domain', 'field' => isset($row[2]) ? 'history_clear' : 'notes');
        }
        $pdo = new ClearRecordingPdo($extra + array(
            'FROM change_history FORCE INDEX (PRIMARY)' => function ($sql, $params) use (&$state, $fail_on_batch) {
                preg_match('/LIMIT (\d+)/', $sql, $limit);
                if ((int) $limit[1] > 100) {
                    $state['batch']++;
                    if ($state['batch'] === $fail_on_batch) {
                        $e = new \PDOException('Lock wait timeout exceeded');
                        $e->errorInfo = array('HY000', 1205, 'Lock wait timeout exceeded');
                        throw $e;
                    }
                }
                $out = array();
                foreach ($state['rows'] as $id => $row) {
                    if ($id > (int) $params['after']) $out[] = $row;
                    if (count($out) === (int) $limit[1]) break;
                }
                return $out;
            },
            'DELETE FROM change_history WHERE id IN' => function ($sql) use (&$state) {
                preg_match('/IN \(([\d,]+)\)/', $sql, $ids);
                foreach (explode(',', $ids[1]) as $id) unset($state['rows'][(int) $id]);
                return array();
            }));
        return array($pdo, &$state);
    }

    private function rows($from, $to, $time = '2020-01-01 00:00:00')
    {
        $rows = array();
        for ($id = $from; $id <= $to; $id++) $rows[] = array($id, $time);
        return $rows;
    }

    // The ids each DELETE removed, in order
    private function deleted(RecordingPdo $pdo)
    {
        $ids = array();
        foreach ($pdo->statementsWith('DELETE FROM change_history WHERE id IN') as $entry) {
            preg_match('/IN \(([\d,]+)\)/', $entry['sql'], $match);
            $ids = array_merge($ids, array_map('intval', explode(',', $match[1])));
        }
        return $ids;
    }

    // The batch locks and deletes IN_CHUNK ids per statement, so the database reads each through the primary key, never
    // scanning a whole index (and taking a lock on every row) for a long list
    public function testABatchLocksAndDeletesInShortLists()
    {
        list($pdo) = $this->history($this->rows(1, 1500));
        (new ChangeHistory($pdo))->removePrefix(null, 1500, 60);
        $this->assertCount(3, $pdo->statementsWith('FOR UPDATE'));
        $this->assertCount(3, $pdo->statementsWith('DELETE FROM change_history WHERE id IN'));
        foreach ($pdo->statementsWith('FOR UPDATE') as $lock) {
            preg_match('/IN \(([\d,]+)\)/', $lock['sql'], $ids);
            $this->assertLessThanOrEqual(ChangeHistory::IN_CHUNK, count(explode(',', $ids[1])));
        }
        $this->assertSame(range(1, 1500), $this->deleted($pdo));
        $this->assertLessThan(1000, ChangeHistory::IN_CHUNK);
    }

    public function testAPrefixStopsAtTheFirstRowDatedAtOrAfterTheCutoff()
    {
        list($pdo) = $this->history(array_merge($this->rows(1, 3), array(array(4, '2026-01-01 00:00:00')), $this->rows(5, 6)));
        $run = (new ChangeHistory($pdo))->removePrefix('2025-01-01 00:00:00', null, 60);
        $this->assertSame(array('removed' => 3, 'finished' => true, 'stopped' => ''), $run);
        // A row dated before the cutoff after the first one at or after it stays (a prefix of ids, never rows by time)
        $this->assertSame(array(1, 2, 3), $this->deleted($pdo));
    }

    // The permanent records are stepped past and kept, and an old one never stops the rows after it
    public function testPermanentRecordsAreKept()
    {
        list($pdo) = $this->history(array(array(1, '2020-01-01 00:00:00'), array(2, '2020-01-01 00:00:00', 'permanent'),
            array(3, '2020-01-01 00:00:00'), array(4, '2020-01-01 00:00:00', 'permanent')));
        $run = (new ChangeHistory($pdo))->removePrefix(null, 4, 60);
        $this->assertSame(3 - 1, $run['removed']);
        $this->assertSame(array(1, 3), $this->deleted($pdo));
        $this->assertTrue($run['finished']);
    }

    // The completion callback runs in the transaction that deletes the last rows, before its commit, including a run of
    // exactly one batch
    public function testTheCompletionRecordCommitsWithTheLastDeletion()
    {
        foreach (array(ChangeHistory::PRUNE_BATCH, ChangeHistory::PRUNE_BATCH + 1) as $count) {
            list($pdo) = $this->history($this->rows(1, $count));
            $calls = array();
            $run = (new ChangeHistory($pdo))->removePrefix(null, $count, 60, null, function ($removed) use (&$calls, $pdo) {
                $calls[] = array($removed, count($pdo->log));
            });
            $this->assertSame($count, $run['removed']);
            $this->assertCount(1, $calls);
            $this->assertSame($count, $calls[0][0]);
            // The callback came after the batch's DELETE and before its COMMIT
            $after = array_slice($pdo->log, $calls[0][1]);
            $this->assertSame('COMMIT', $after[0]['sql']);
            $this->assertSame($count === ChangeHistory::PRUNE_BATCH ? 1 : 2, count($pdo->statementsWith('COMMIT')), (string) $count);
        }
    }

    // A full batch followed only by permanent records knows it's the last, so its completion record goes in with it
    public function testAFullBatchFollowedOnlyByPermanentRecordsIsTheLast()
    {
        list($pdo) = $this->history(array_merge($this->rows(1, ChangeHistory::PRUNE_BATCH),
            array(array(ChangeHistory::PRUNE_BATCH + 1, '2020-01-01 00:00:00', 'permanent'),
                array(ChangeHistory::PRUNE_BATCH + 2, '2020-01-01 00:00:00', 'permanent'))));
        $calls = 0;
        $run = (new ChangeHistory($pdo))->removePrefix(null, ChangeHistory::PRUNE_BATCH + 2, 60, null, function () use (&$calls) {
            $calls++;
        });
        $this->assertSame(array('removed' => ChangeHistory::PRUNE_BATCH, 'finished' => true, 'stopped' => ''), $run);
        $this->assertSame(1, $calls);
        $this->assertCount(1, $pdo->statementsWith('COMMIT'));
    }

    // A batch held up by another connection's lock gives up and ends the run part-way, keeping what earlier batches did
    public function testALockWaitEndsTheRunPartWay()
    {
        list($pdo) = $this->history($this->rows(1, ChangeHistory::PRUNE_BATCH + 10), 2);
        $calls = 0;
        $run = (new ChangeHistory($pdo))->removePrefix(null, ChangeHistory::PRUNE_BATCH + 10, 60, null, function () use (&$calls) {
            $calls++;
        });
        $this->assertSame(array('removed' => ChangeHistory::PRUNE_BATCH, 'finished' => false, 'stopped' => 'lock'), $run);
        $this->assertSame(0, $calls);
        $this->assertCount(1, $pdo->statementsWith('ROLLBACK'));
        // and the page says how many were removed before it stopped
        $this->assertStringStartsWith('5,000 changes were removed before the clear stopped',
            ChangeHistoryClear::resultMessage(array('result' => 'partial', 'removed' => $run['removed'])));
    }

    // A batch whose check fails rolls back and stops (pruning's retention setting changed between two batches)
    public function testAFailedCheckStopsTheRun()
    {
        list($pdo) = $this->history($this->rows(1, ChangeHistory::PRUNE_BATCH + 10));
        $checks = 0;
        $run = (new ChangeHistory($pdo))->removePrefix('2025-01-01 00:00:00', null, 60, function () use (&$checks) {
            return ++$checks < 2;
        });
        $this->assertSame(array('removed' => ChangeHistory::PRUNE_BATCH, 'finished' => false, 'stopped' => 'check'), $run);
    }

    // With no time left, no batch starts, and a restore stops the run before its next batch
    public function testNoBatchStartsAfterTheBudgetOrDuringARestore()
    {
        list($pdo) = $this->history($this->rows(1, 3));
        $this->assertSame(array('removed' => 0, 'finished' => false, 'stopped' => 'budget'),
            (new ChangeHistory($pdo))->removePrefix(null, 3, 0));
        RestoreLock::$test_state = array('state' => 'held', 'flag' => true);
        $this->assertSame('restore', (new ChangeHistory($pdo))->removePrefix(null, 3, 60)['stopped']);
        $this->assertSame(array(), $this->deleted($pdo));
    }

    // The budget never passes 120 seconds for a clear, even with PHP's time limit off
    public function testAClearsBudgetIsCapped()
    {
        $limit = ini_get('max_execution_time');
        ini_set('max_execution_time', '0');
        $this->assertSame(120, ChangeHistory::budgetLeft(ChangeHistory::CLEAR_BUDGET, ChangeHistory::CLEAR_BUDGET));
        $this->assertSame(120, ChangeHistory::budgetLeft(600, ChangeHistory::CLEAR_BUDGET));
        ini_set('max_execution_time', (string) $limit);
    }

    // Pruning skips a run while a clear holds the removal lock
    public function testPruningSkipsWhileAClearRuns()
    {
        $pdo = new RecordingPdo(array('history_retention_months' => array(array(array(12))), 'GET_LOCK' => array(array(array(0)))));
        (new \ReflectionProperty(ChangeHistory::class, 'available'))->setValue(null, array(spl_object_id($pdo) => true));
        $this->assertSame(0, (new ChangeHistory($pdo))->prune(60));
        $this->assertSame(array(), $pdo->statementsWith('DELETE FROM change_history'));
        $this->assertCount(1, $pdo->statementsWith('GET_LOCK'));
    }

    public function testTheChoicesAreCheckedBeforeAnythingIsWritten()
    {
        $ok = ChangeHistoryClear::checkChoices(array('scope' => 'all'), 'UTC');
        $this->assertSame(array(), $ok['errors']);
        $this->assertNull($ok['cutoff']);
        $before = ChangeHistoryClear::checkChoices(array('scope' => 'before', 'date' => '2026-01-15'), 'America/Vancouver', '2026-11-27 12:00:00');
        $this->assertSame(array(), $before['errors']);
        // The start of that day in the viewer's time zone, as UTC
        $this->assertSame('2026-01-15 08:00:00', $before['cutoff']);
        foreach (array(array(), array('scope' => 'everything'), array('scope' => array('all')), array('scope' => 'ALL')) as $post) {
            $this->assertArrayHasKey('scope', ChangeHistoryClear::checkChoices($post, 'UTC')['errors']);
        }
        foreach (array(null, '', '2026-02-30', '15/01/2026', array('2026-01-15'), '2026-12-01', '2026-01-15 - 2026-01-16') as $date) {
            $checked = ChangeHistoryClear::checkChoices(array('scope' => 'before', 'date' => $date), 'UTC', '2026-11-27 12:00:00');
            $this->assertArrayHasKey('date', $checked['errors'], var_export($date, true));
            $this->assertNull($checked['cutoff']);
        }
        // Today is allowed
        $this->assertSame(array(), ChangeHistoryClear::checkChoices(array('scope' => 'before', 'date' => '2026-11-27'), 'UTC', '2026-11-27 12:00:00')['errors']);
    }

    public function testTheConfirmationWordMustBeTypedExactly()
    {
        $this->assertTrue(ChangeHistoryClear::confirmed('CLEAR'));
        $this->assertTrue(ChangeHistoryClear::confirmed('  CLEAR '));
        foreach (array('clear', 'Clear', '', null, array('CLEAR'), 'CLEARED') as $typed) {
            $this->assertFalse(ChangeHistoryClear::confirmed($typed), var_export($typed, true));
        }
    }

    public function testTheResultMessages()
    {
        $this->assertSame('1 change was removed from the Change History.', ChangeHistoryClear::resultMessage(array('result' => 'done', 'removed' => 1)));
        $this->assertSame('5,000 changes were removed from the Change History.', ChangeHistoryClear::resultMessage(array('result' => 'done', 'removed' => 5000)));
        $this->assertSame('There are no changes to clear.', ChangeHistoryClear::resultMessage(array('result' => 'nothing', 'removed' => 0)));
        $this->assertStringStartsWith('5,000 changes were removed before the clear stopped, and some changes may remain.',
            ChangeHistoryClear::resultMessage(array('result' => 'partial', 'removed' => 5000)));
        $this->assertStringStartsWith('Another clean-up of the Change History is running.', ChangeHistoryClear::resultMessage(array('result' => 'busy', 'removed' => 0)));
    }

    // A choice with nothing to remove writes no record, and the start record's count uses the preview's rule
    public function testNothingToClearWritesNoRecord()
    {
        $pdo = new RecordingPdo(array('GET_LOCK' => array(array(array(1))), '@@SESSION' => array(array(array('innodb' => 50, 'meta' => 31536000))),
            'MAX(id)' => array(array(array(0))), 'count(*)' => array(array(array(0)))));
        $run = (new ChangeHistoryClear($pdo))->run('all', null, 1, 60);
        $this->assertSame(array('result' => 'nothing', 'removed' => 0), $run);
        $this->assertSame(array(), $pdo->statementsWith('INSERT INTO change_operations'));
        $this->assertCount(1, $pdo->statementsWith('ROLLBACK'));
        // The short lock waits were set, and put back
        $this->assertCount(2, $pdo->statementsWith('SET SESSION innodb_lock_wait_timeout'));
        $this->assertStringContainsString('= 3', $pdo->statementsWith('SET SESSION innodb_lock_wait_timeout')[0]['sql']);
        $this->assertStringContainsString('= 50', $pdo->statementsWith('SET SESSION innodb_lock_wait_timeout')[1]['sql']);
        $this->assertCount(1, $pdo->statementsWith('RELEASE_LOCK'));
        // Busy: another clear or pruning holds the lock
        $busy = new RecordingPdo(array('GET_LOCK' => array(array(array(0)))));
        $this->assertSame('busy', (new ChangeHistoryClear($busy))->run('all', null, 1, 60)['result']);
        $this->assertSame(array(), $busy->statementsWith('START TRANSACTION'));
    }

    /*
     * With PHP's time limit leaving too little time for a batch once the lock wait and the count are done, nothing is
     * written, not even a start record, and the removal lock is let go
     */
    public function testARunWithNoTimeWritesNothing()
    {
        $limit = ini_get('max_execution_time');
        ini_set('max_execution_time', '15');
        $pdo = new RecordingPdo(array('GET_LOCK' => array(array(array(1))), '@@SESSION' => array(array(array('innodb' => 50, 'meta' => 31536000))),
            'MAX(id)' => array(array(array(3))), 'count(*)' => array(array(array(3)))));
        $run = (new ChangeHistoryClear($pdo))->run('all', null, 1, 60);
        ini_set('max_execution_time', (string) $limit);
        $this->assertSame(array('result' => 'no_time', 'removed' => 0), $run);
        $this->assertSame(array(), $pdo->statementsWith('INSERT INTO change_operations'));
        $this->assertSame(array(), $pdo->statementsWith('DELETE FROM change_history'));
        $this->assertCount(1, $pdo->statementsWith('count(*)'));
        $this->assertCount(1, $pdo->statementsWith('ROLLBACK'));
        $this->assertCount(1, $pdo->statementsWith('RELEASE_LOCK'));
        $this->assertStringStartsWith("PHP's time limit (max_execution_time) is too short", ChangeHistoryClear::resultMessage($run));
    }

    /*
     * A whole clear: the start record commits on its own, before any row goes, and the completion record, with the
     * count removed, commits in the transaction of the last deletion, after its DELETE
     */
    public function testARunWritesItsStartAndCompletionRecords()
    {
        list($pdo) = $this->history($this->rows(1, 3), 0, array('GET_LOCK' => array(array(array(1))),
            '@@SESSION' => array(array(array('innodb' => 50, 'meta' => 31536000))), 'MAX(id)' => array(array(array(3))),
            'count(*)' => array(array(array(3)))));
        (new \ReflectionProperty(ChangeHistory::class, 'available'))->setValue(null, array(spl_object_id($pdo) => true));
        $run = (new ChangeHistoryClear($pdo))->run('all', null, 1, 60);
        $this->assertSame(array('result' => 'done', 'removed' => 3), $run);
        $this->assertSame(array(1, 2, 3), $this->deleted($pdo));

        $sql = array_column($pdo->log, 'sql');
        $operations = array_keys(array_filter($sql, function ($statement) {
            return strpos($statement, 'INSERT INTO change_operations') !== false;
        }));
        $this->assertCount(2, $operations);
        $this->assertContains('history_clear', $pdo->log[$operations[0]]['params']);
        $this->assertContains('all:3', $pdo->log[$operations[0]]['params']);
        $this->assertContains('history_clear_done', $pdo->log[$operations[1]]['params']);
        $this->assertContains('all:3', $pdo->log[$operations[1]]['params']);
        // The start record's transaction commits before the first DELETE, and the completion record comes after the last
        // DELETE and before its COMMIT
        $deletes = array_keys(array_filter($sql, function ($statement) {
            return strpos($statement, 'DELETE FROM change_history WHERE id IN') !== false;
        }));
        $commits = array_keys($sql, 'COMMIT', true);
        $this->assertLessThan($deletes[0], $commits[0]);
        $this->assertGreaterThan($commits[0], $operations[1]);
        $this->assertGreaterThan(max($deletes), $operations[1]);
        $this->assertSame(max($commits), min(array_filter($commits, function ($n) use ($operations) {
            return $n > $operations[1];
        })));
    }

    // The preview counts by the removal's rule: before the first row dated at or after the cutoff, leaving out the
    // permanent records
    public function testThePreviewCountsByTheRemovalsRule()
    {
        $pdo = new RecordingPdo(array('MIN(id)' => array(array(array(41))), 'count(*)' => array(array(array(40)))));
        $this->assertSame(40, (new ChangeHistoryClear($pdo))->count('2025-01-01 00:00:00', null));
        $count = $pdo->statementsWith('count(*)')[0];
        $this->assertStringContainsString("NOT (ch.item_type = 'system' AND ch.field IN ('history_clear', 'history_clear_done'))", $count['sql']);
        $this->assertSame(40, $count['params']['limit']);
    }

    /*
     * The page: a GET shows the form, and only a POST with a valid CSRF field clears. The live flags decide who may, on
     * the GET and the POST alike. Before the update and on the demo, it shows its line and a POST does nothing. A POST
     * that runs a clear ends with a redirect to the page's GET.
     */
    public function testThePageChecksEverythingBeforeItClears()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/admin/maintenance/clear-history.php');
        // Each found only as code, at the start of its line, so a commented-out check can't pass
        $at = function ($code) use ($page) {
            return preg_match('/^ *' . preg_quote($code, '/') . '/m', $page, $match, PREG_OFFSET_CAPTURE) ? $match[0][1] : false;
        };
        $flags = $at("if (\$flags['admin'] !== 1 || \$flags['read_only'] !== 0) {");
        $post = $at("if (\$_SERVER['REQUEST_METHOD'] == 'POST') {");
        $csrf = $at("\$csrf->check(WEB_ROOT . '/admin/maintenance/clear-history.php');");
        $gate = $at('if ($history_available && !$demo) {');
        $run = $at('$run = $history_clear->run(');
        $redirect = $at("header('Location: ' . WEB_ROOT . '/admin/maintenance/clear-history.php');");
        foreach (array($flags, $post, $csrf, $gate, $run, $redirect) as $position) $this->assertNotFalse($position);
        $this->assertTrue($flags < $post && $post < $csrf && $csrf < $gate && $gate < $run && $run < $redirect);
        $this->assertStringContainsString('$flags = $system->authFlags();', $page);
        // The date picker's footer reads $time
        $this->assertStringContainsString('$time = new DomainMOD\\Time();', $page);
        $this->assertStringContainsString("require_once DIR_INC . '/layout/date-picker-footer.inc.php';", $page);
        $this->assertStringNotContainsString('checkAdminUser', $page);
        $this->assertStringNotContainsString('readOnlyCheck', $page);
        $this->assertStringNotContainsString("s_is_admin", $page);
        // A refused POST (a wrong word or bad choices) draws the form again rather than clearing
        $this->assertStringContainsString('if (!$choices[\'errors\']) {', $page);
        $this->assertStringContainsString("_('Clearing the Change History becomes available after the next database update.')", $page);
        $this->assertStringContainsString("_(\"The Change History can't be cleared on the demo.\")", $page);
        // Maintenance links to it only once the history is there
        $maintenance = file_get_contents(dirname(__DIR__, 2) . '/admin/maintenance/index.php');
        $this->assertStringContainsString("if (DomainMOD\\ChangeHistory::isAvailable(DomainMOD\\Database::getInstance()->cnxx)) { ?><BR><BR>\n<a href=\"clear-history.php\">", $maintenance);
    }

    /*
     * The form as it's drawn again: the date goes to Form::showInputText() as typed, since it escapes the value itself
     * (escaped twice, "1&2" came back as "1&amp;2"), the scope's error comes from the form's own helper, and the date
     * picker stops at today, as the date's check does, while every other page keeps its ten years ahead
     */
    public function testTheFormKeepsTheDateAsTypedAndThePickerStopsAtToday()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/admin/maintenance/clear-history.php');
        $this->assertStringContainsString("\$form->showInputText('datepick', _('Date') . ' (YYYY-MM-DD)', '', \$choices['date'], '10',", $page);
        $this->assertStringContainsString("echo \$form->errorFeedback('scope');", $page);
        $this->assertStringContainsString("\$date_picker_max = (new DateTime('now', DomainMOD\\Time::zone(\$zone)))->format('Y-m-d');", $page);
        $footer = file_get_contents(dirname(__DIR__, 2) . '/_includes/layout/date-picker-footer.inc.php');
        $this->assertStringContainsString("maxDate: '<?php echo \$date_picker_max ?? \$time->timeBasicPlusYears(10); ?>',", $footer);
    }

} //@formatter:on

// RecordingPdo with insert ids, so a clear's records can be written
class ClearRecordingPdo extends RecordingPdo
{
    protected $next_id = 100;

    public function lastInsertId(?string $name = null): string|false
    {
        return (string) $this->next_id++;
    }
}
