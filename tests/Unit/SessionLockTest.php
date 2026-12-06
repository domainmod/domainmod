<?php
/**
 * /tests/Unit/SessionLockTest.php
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

use DomainMOD\SessionLock;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/*
 * A long Run Now or Refresh kept the session locked while it ran, so every other page with the same sign-in waited
 * behind it, in any tab. SessionLock lets go of the lock during the long part and takes it back afterwards, without
 * losing what the request or the other pages saved in the session meanwhile.
 */
class SessionLockTest extends TestCase
{
    private function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    // Returns a file's code with its comments left out, so a line that's commented out doesn't count as running.
    private function code($path)
    {
        $code = '';
        foreach (token_get_all($this->source($path)) as $token) {
            if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true)) continue;
            $code .= is_array($token) ? $token[1] : $token;
        }
        return $code;
    }

    public function testMessagesKeepOnlyTheTextAddedWhileReleased()
    {
        $changes = SessionLock::changes(
            array('s_message_success' => 'Earlier<BR>', 's_message_danger' => ''),
            array('s_message_success' => 'Earlier<BR>Watch List Checked<BR>', 's_message_danger' => 'Busy<BR>'));

        $this->assertSame(array(
            's_message_success' => array('append', 'Watch List Checked<BR>'),
            's_message_danger' => array('append', 'Busy<BR>')), $changes);

        // Another page showed the earlier message meanwhile (emptying it) and added one of its own: neither comes back
        // or is lost
        $fresh = SessionLock::apply($changes, array('s_message_success' => '', 's_message_danger' => 'Other tab<BR>', 's_user_id' => 3));

        $this->assertSame(array('s_message_success' => 'Watch List Checked<BR>', 's_message_danger' => 'Other tab<BR>Busy<BR>', 's_user_id' => 3), $fresh);
    }

    public function testOtherKeysAreSetChangedOrRemovedAndUnchangedOnesAreLeftAsSaved()
    {
        $before = array('s_user_id' => 3, 's_domains_in_queue' => '0', 's_refresh_result' => array('did' => 1), 's_dark_mode' => 0);
        $after = array('s_user_id' => 3, 's_domains_in_queue' => '1', 's_system_upgrade_available' => '1', 's_dark_mode' => 0);

        $changes = SessionLock::changes($before, $after);

        $this->assertSame(array(
            's_domains_in_queue' => array('set', '1'),
            's_system_upgrade_available' => array('set', '1'),
            's_refresh_result' => array('unset', null)), $changes);

        // The dark mode another tab turned on meanwhile is kept, since this request didn't change it
        $fresh = SessionLock::apply($changes, array('s_user_id' => 3, 's_domains_in_queue' => '0', 's_refresh_result' => array('did' => 1), 's_dark_mode' => 1));

        $this->assertSame(array('s_user_id' => 3, 's_domains_in_queue' => '1', 's_dark_mode' => 1, 's_system_upgrade_available' => '1'), $fresh);
    }

    public function testAReplacedMessageIsSetRatherThanAppended()
    {
        $this->assertSame(array('s_message_warning' => array('set', 'New<BR>')),
            SessionLock::changes(array('s_message_warning' => 'Old<BR>'), array('s_message_warning' => 'New<BR>')));
        // A key that only looks like a message keeps its whole value
        $this->assertSame(array('s_refresh_last' => array('set', '12')),
            SessionLock::changes(array('s_refresh_last' => '1'), array('s_refresh_last' => '12')));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testReleaseUnlocksTheSessionAndReacquireAddsThisRequestsChangesToWhatOthersSaved()
    {
        $dir = sys_get_temp_dir() . '/domainmod-session-test-' . bin2hex(random_bytes(4));
        mkdir($dir);
        ini_set('session.save_path', $dir);
        // The test's fixed id and the file it writes by hand need these, whatever the CLI's own settings are
        ini_set('session.use_strict_mode', '0');
        ini_set('session.serialize_handler', 'php');
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        session_id('sessionlocktest');
        session_start();
        $_SESSION = array('s_user_id' => 3, 's_message_success' => '');

        $this->assertTrue(SessionLock::release());
        $this->assertSame(PHP_SESSION_NONE, session_status());

        // The file isn't locked any more: another request can take it now, without waiting
        $file = fopen($dir . '/sess_sessionlocktest', 'r+');
        $this->assertTrue(flock($file, LOCK_EX | LOCK_NB));
        // and it saves its own message while this request is still running
        ftruncate($file, 0);
        fwrite($file, 's_user_id|i:3;s_message_success|s:10:"Other tab.";');
        flock($file, LOCK_UN);
        fclose($file);

        // This request's own message, written while released, isn't saved yet
        $_SESSION['s_message_success'] .= 'Task done.';

        $this->assertTrue(SessionLock::reacquire());
        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertSame(array('s_user_id' => 3, 's_message_success' => 'Other tab.Task done.'), $_SESSION);

        // Taking it back twice does nothing more
        $this->assertTrue(SessionLock::reacquire());
        $this->assertSame('Other tab.Task done.', $_SESSION['s_message_success']);

        session_write_close();
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASessionThatEndedMeanwhileIsNotStartedAgainUnderItsOldId()
    {
        $dir = sys_get_temp_dir() . '/domainmod-session-test-' . bin2hex(random_bytes(4));
        mkdir($dir);
        ini_set('session.save_path', $dir);
        // The test's fixed session id needs this, whatever the CLI's own setting is
        ini_set('session.use_strict_mode', '0');
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        session_id('sessionlockgone');
        session_start();
        $_SESSION = array('s_user_id' => 3, 's_message_success' => '');

        $this->assertTrue(SessionLock::release());

        // Another tab signs out, or changes the password, which gives the session a new id: the old one is deleted
        unlink($dir . '/sess_sessionlockgone');

        $_SESSION['s_message_success'] .= 'Task done.';

        $this->assertFalse(SessionLock::reacquire());
        $this->assertSame(PHP_SESSION_NONE, session_status());
        // Nothing is saved, under the old id or a new one
        $this->assertSame(array(), glob($dir . '/*'));

        rmdir($dir);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASessionThatEndedMeanwhileIsNotStartedAgainWithASaveHandlerThatCantCheckIds()
    {
        // A save handler without validateId(), so PHP can't tell whether an id is saved
        $handler = new class implements \SessionHandlerInterface {
            public $records = array();
            public function open($path, $name): bool { return true; }
            public function close(): bool { return true; }
            public function read($id): string|false { return $this->records[$id] ?? ''; }
            public function write($id, $data): bool { $this->records[$id] = $data; return true; }
            public function destroy($id): bool { unset($this->records[$id]); return true; }
            public function gc($max_lifetime): int|false { return 0; }
        };
        ini_set('session.use_strict_mode', '0');
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        session_set_save_handler($handler, false);
        session_id('sessionlockhandler');
        session_start();
        $_SESSION = array('s_user_id' => 3, 's_message_success' => '');

        $this->assertTrue(SessionLock::release());

        // Another tab signs out, which deletes the session
        unset($handler->records['sessionlockhandler']);

        $_SESSION['s_message_success'] .= 'Task done.';

        $this->assertFalse(SessionLock::reacquire());
        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame(array(), $handler->records);
    }

    public function testRunNowLetsGoOfTheSessionWhileTheTaskRunsAndTakesItBackBeforeTheResult()
    {
        $page = $this->source('admin/scheduler/run.php');

        $lock = strpos($page, '$schedule->getTaskLock($id)');
        $release = strpos($page, 'DomainMOD\SessionLock::release();');
        $try = strpos($page, 'try {', $release);
        // The task runs through DomainMOD\TaskRunner::runNow()
        $first_task = strpos($page, '->runNow($id');
        $finally = strpos($page, '} finally {');
        $reacquire = strpos($page, 'DomainMOD\SessionLock::reacquire();');

        $this->assertNotFalse($release);
        $this->assertTrue($lock < $release && $release < $try && $try < $first_task, 'released once the task lock is taken, before any task runs');
        $this->assertTrue($finally < $reacquire, 'taken back in the finally block, whatever the task did');
        // and in a finally block of its own, so letting go of the task's lock can't skip it by throwing (a release that
        // throws is caught first, for the database-free response)
        $this->assertMatchesRegularExpression('/try\s*\{\s*\$schedule->releaseTaskLock\(\$id\);\s*\}\s*catch\s*\(\\\\Throwable \$e\)\s*\{\s*\$database_failed = true;\s*\}\s*finally\s*\{\s*DomainMOD\\\\SessionLock::reacquire\(\);\s*\}/', $page);
        $this->assertLessThan(strpos($page, '$system->htmxTaskResult()'), $reacquire);
        $this->assertLessThan(strpos($page, 'header("Location: index.php")'), $reacquire);
        $this->assertSame(1, substr_count($page, 'SessionLock::release()'));
        $this->assertSame(1, substr_count($page, 'SessionLock::reacquire()'));
    }

    public function testTheEditPagesRefreshLetsGoOfTheSessionOnlyDuringTheLookup()
    {
        $page = $this->source('domains/edit.php');

        $this->assertSame(2, substr_count($page, "\$refresh->refresh(\$did, (int) \$_SESSION['s_user_id'],\n"));
        // (the third is the Redirect section's Check Now, 5.01.0, checked below)
        $this->assertSame(3, substr_count($page, "array(DomainMOD\SessionLock::class, 'release'));\n"));
        $this->assertMatchesRegularExpression('/try\s*\{\s*\$redirect_message = \(new DomainMOD\\\\RedirectCheck\(\$pdo\)\)->checkNow\([^;]*;\s*\}\s*finally\s*\{\s*DomainMOD\\\\SessionLock::reacquire\(\);\s*\}/', $page);
        // Each in a try block that takes the session back in its finally block, even when the refresh throws
        $this->assertSame(2, preg_match_all('/try\s*\{\s*list\(\$refreshed, \$refresh_lines, \$refresh_parts\) = \$refresh->refresh\([^;]*;\s*\}\s*finally\s*\{\s*DomainMOD\\\\SessionLock::reacquire\(\);\s*\}/', $page));

        // Taken back after each refresh, before its result is sent or saved in the session
        $htmx_refresh = strpos($page, "array(DomainMOD\SessionLock::class, 'release'));");
        $htmx_reacquire = strpos($page, 'DomainMOD\SessionLock::reacquire();', $htmx_refresh);
        $this->assertLessThan(strpos($page, "header('X-DomainMOD-Result: 1');", $htmx_refresh), $htmx_reacquire);

        $post_refresh = strpos($page, "array(DomainMOD\SessionLock::class, 'release'));", $htmx_refresh + 1);
        $post_reacquire = strpos($page, 'DomainMOD\SessionLock::reacquire();', $post_refresh);
        $this->assertLessThan(strpos($page, "\$_SESSION['s_refresh_result'] = array(", $post_refresh), $post_reacquire);

        // DomainRefresh calls it only once the refresh is allowed and recorded, so two tabs can't both get past the wait
        $class = $this->source('classes/DomainMOD/DomainRefresh.php');
        $throttle = strpos($class, '$wait = $this->throttle((int) $row->id);');
        $call = strpos($class, 'if ($before_lookup !== null) $before_lookup();');
        $lookup = strpos($class, '$outcome = $this->refreshDomain($row, $user_id, microtime(true) + self::DEADLINE, null);');
        $this->assertTrue($throttle < $call && $call < $lookup);
    }

    public function testTheSslEditPagesRefreshLetsGoOfTheSessionOnlyDuringTheLookup()
    {
        $page = $this->source('ssl/edit.php');

        $this->assertSame(2, substr_count($page, "\$refresh->refresh(\$sslcid, (int) \$_SESSION['s_user_id'], \$expected_name,\n"));
        $this->assertSame(2, substr_count($page, "\$expected_domain_id, array(DomainMOD\SessionLock::class, 'release'));\n"));
        // Each in a try block that takes the session back in its finally block, even when the refresh throws
        $this->assertSame(2, preg_match_all('/try\s*\{\s*list\(\$refreshed, \$refresh_lines, \$refresh_parts\) = \$refresh->refresh\([^;]*;\s*\}\s*finally\s*\{\s*DomainMOD\\\\SessionLock::reacquire\(\);\s*\}/', $page));

        // Taken back after each refresh, before its result is sent or saved in the session
        $htmx_refresh = strpos($page, "array(DomainMOD\SessionLock::class, 'release'));");
        $htmx_reacquire = strpos($page, 'DomainMOD\SessionLock::reacquire();', $htmx_refresh);
        $this->assertLessThan(strpos($page, "header('X-DomainMOD-Result: 1');", $htmx_refresh), $htmx_reacquire);

        $post_refresh = strpos($page, "array(DomainMOD\SessionLock::class, 'release'));", $htmx_refresh + 1);
        $post_reacquire = strpos($page, 'DomainMOD\SessionLock::reacquire();', $post_refresh);
        $this->assertLessThan(strpos($page, "\$_SESSION['s_ssl_refresh_result'] = array(", $post_refresh), $post_reacquire);
        $this->assertLessThan(strpos($page, "\$_SESSION['s_message_danger'] = (\$_SESSION['s_message_danger'] ?? '')", $post_refresh), $post_reacquire);

        // SslRefresh calls it only once the refresh is allowed and recorded, and before the lookup (made here, or
        // through refreshCertificate() once the Refresh SSL Certificates task shares it)
        $class = $this->source('classes/DomainMOD/SslRefresh.php');
        $after_throttle = substr($class, strpos($class, '$wait = $this->throttle($ssl_id);'));
        $call = strpos($after_throttle, 'if ($before_lookup !== null) $before_lookup();');
        $lookups = array_filter(array(strpos($after_throttle, '$this->lookup->fetch('), strpos($after_throttle, '$this->refreshCertificate(')),
            function ($position) { return $position !== false; });
        $this->assertNotFalse($call);
        $this->assertNotEmpty($lookups);
        $this->assertLessThan(min($lookups), $call);
    }

    public function testTheWatchListsCheckNowLetsGoOfTheSessionOnlyDuringTheLookup()
    {
        $page = $this->source('watch/edit.php');

        $check = strpos($page, "\$watch_check->checkNow(\$wid, (int) \$_SESSION['s_user_id'],\n                    array(DomainMOD\SessionLock::class, 'release'));");
        $this->assertNotFalse($check);
        // Taken back in a finally block, whatever the check did, before the result is sent or saved in the session, and
        // before the page's own catch blocks save an error in the session
        $finally = strpos($page, '} finally {', $check);
        $reacquire = strpos($page, 'DomainMOD\SessionLock::reacquire();', $check);
        $this->assertTrue($check < $finally && $finally < $reacquire);
        $this->assertLessThan(strpos($page, "header('X-DomainMOD-Result: 1');", $check), $reacquire);
        $this->assertLessThan(strpos($page, "\$_SESSION['s_message_' . \$type] .=", $check), $reacquire);
        $this->assertLessThan(strpos($page, '} catch (DomainMOD\RestoreLockException $e) {', $check), $reacquire);

        // WatchCheck calls it only once the check is allowed and recorded and holds the install's Check Now lock, and
        // before the lookup
        $class = $this->source('classes/DomainMOD/WatchCheck.php');
        $start = strpos($class, 'public function checkNow(');
        $throttle = strpos($class, '$wait = $this->throttle((int) $row[\'id\']);', $start);
        $lock = strpos($class, 'if (!$got) return', $start);
        $call = strpos($class, 'if ($before_lookup !== null) $before_lookup();', $start);
        $lookup = strpos($class, '$answer = $this->lookup($row, microtime(true) + self::CHECK_NOW_BUDGET, $state);', $start);
        $this->assertNotFalse($call);
        $this->assertTrue($throttle < $lock && $lock < $call && $call < $lookup);
    }

    // The backup releases the session once every check has passed and its custom field locks are held, for the dump and
    // the download, and never reopens it. A failed backup's error goes to the restore gate's handler, which only reads
    // the session.
    public function testTheBackupLetsGoOfTheSessionWhileItDumps()
    {
        $page = $this->code('admin/backup/download/index.php');

        // debug.inc.php checks the CSRF token on a signed-in POST.
        $csrf = strpos($page, "require_once DIR_INC . '/debug.inc.php';");
        $admin = strpos($page, "\$system->checkAdminUser(\$system->authFlags()['admin']);");
        $locks = strpos($page, 'DomainMOD\ChangeHistory::lockCustomFields(');
        // This is the first line after the lock loop, so every custom field lock is held before the release.
        $after_locks = strpos($page, '$backup_version = (string) $system->getDbVersion();');
        $release = strpos($page, 'DomainMOD\SessionLock::release();');
        $dump = strpos($page, '$dump->start($backup_file);');

        foreach (array($csrf, $admin, $locks, $after_locks, $release, $dump) as $at) {
            $this->assertNotFalse($at);
        }
        $this->assertTrue($csrf < $admin && $admin < $locks && $locks < $after_locks && $after_locks < $release
            && $release < $dump,
            'The session is released after the checks and the custom field locks, and before the dump.');
        $this->assertLessThan($release, strrpos($page, 'domainmod_restore_refuse('));
        $this->assertSame(1, substr_count($page, 'SessionLock::release()'));
        $this->assertSame(0, substr_count($page, 'SessionLock::reacquire()'));
        $this->assertStringNotContainsString('$_SESSION', substr($page, $release));
        $this->assertStringNotContainsString('session_start(', substr($page, $release));
    }

    // A restore and Finish Restore close the session just before their long work, and reopen it afterwards to save the
    // sign-in notice.
    public function testTheRestoreClosesTheSessionBeforeItsLongWork()
    {
        $page = $this->code('admin/backup/index.php');

        foreach (array('DomainMOD\RestoreRecovery::restore(', 'DomainMOD\RestoreRecovery::recover(') as $call) {
            $at = strpos($page, $call);
            $this->assertNotFalse($at, $call);
            $close = strrpos(substr($page, 0, $at), 'session_write_close();');
            $this->assertNotFalse($close, $call);
            $between = substr($page, $close, $at - $close);
            // The session is closed just before the call, with nothing between them that opens it or writes to it, and
            // it's reopened after the call, just before the sign-in notice and in the same block.
            $this->assertStringNotContainsString('= DomainMOD\RestoreRecovery::', $between, $call);
            $this->assertStringNotContainsString('$_SESSION[', $between, $call);
            $this->assertStringNotContainsString('session_start(', $between, $call);
            $this->assertStringNotContainsString('$add_messages(', $between, $call);
            $notice = strpos($page, "\$_SESSION['s_restore_signin']", $at);
            $this->assertNotFalse($notice, $call);
            $reopen = strrpos(substr($page, 0, $notice), '@session_start();');
            $this->assertNotFalse($reopen, $call);
            $this->assertGreaterThan($at, $reopen, $call);
            $this->assertDoesNotMatchRegularExpression('/[{}]/', substr($page, $reopen, $notice - $reopen), $call);
        }
    }

} //@formatter:on
