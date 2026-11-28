<?php
/**
 * /tests/Unit/RefreshSuggestionTest.php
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

use DomainMOD\RefreshSuggestion;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Refresh Domains on by default from 4.28.0: a new install seeds the task on, and an upgraded install keeps its setting,
 * with the Dashboard's one-time suggestion to turn it on (DomainMOD\RefreshSuggestion) when the task was off at the
 * upgrade. The suggestion shows only to administrators who aren't read-only, never on the demo, and turning the task on
 * or its Hide button in the Dashboard's Suggestions card clears it for good.
 */
#[RunTestsInSeparateProcesses]
class RefreshSuggestionTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        define('WEB_ROOT', '/dm');
    }

    // A database at $version with the settings flag and, unless $active is null, a Refresh Domains row
    protected function database($version, $flag, $active)
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE settings (db_version TEXT NOT NULL, refresh_suggestion INTEGER NOT NULL DEFAULT 0)");
        $pdo->exec("INSERT INTO settings (db_version, refresh_suggestion) VALUES ('" . $version . "', " . (int) $flag . ")");
        $pdo->exec("CREATE TABLE scheduler (slug TEXT NOT NULL, active TEXT NOT NULL)");
        $pdo->exec("INSERT INTO scheduler (slug, active) VALUES ('domain-queue', '1')");
        if ($active !== null) $pdo->exec("INSERT INTO scheduler (slug, active) VALUES ('domain-refresh', '" . $active . "')");
        return $pdo;
    }

    protected function flag(\PDO $pdo)
    {
        return (int) $pdo->query("SELECT refresh_suggestion FROM settings")->fetchColumn();
    }

    protected function active(\PDO $pdo)
    {
        return $pdo->query("SELECT active FROM scheduler WHERE slug = 'domain-refresh'")->fetchColumn();
    }

    // A new install seeds the task on, and the settings column with no flag, once install/go.php gets its held change
    // at the 4.28.0 version bump. Until then it's 4.27.0's installer, with the task off and no column, and it never has
    // one change without the other. While the change is held, its patch makes both.
    public function testANewInstallSeedsRefreshDomainsOnWithNoSuggestion()
    {
        $source = (string) file_get_contents(DIR_ROOT . '/install/go.php');
        $has_column = strpos($source, "`refresh_suggestion` TINYINT(1) NOT NULL DEFAULT '0',") !== false;
        $this->assertSame($has_column, strpos($source, "'domain-refresh', '120', '0', '1', :next_run") !== false);
        $this->assertSame(!$has_column, strpos($source, "'domain-refresh', '120', '0', '0', :next_run") !== false);
        $held = DIR_ROOT . '/.data/release/v4.28.0/held/domain-refresh-default-install-go.patch';
        if (is_file($held)) {
            $patch = (string) file_get_contents($held);
            $this->assertMatchesRegularExpression("/^-.*'domain-refresh', '120', '0', '0', :next_run/m", $patch);
            $this->assertMatchesRegularExpression("/^\\+.*'domain-refresh', '120', '0', '1', :next_run/m", $patch);
            $this->assertMatchesRegularExpression("/^\\+\\s+`refresh_suggestion` TINYINT\\(1\\) NOT NULL DEFAULT '0',$/m", $patch);
        }
    }

    // The 4.28.0 database update (its draft until the version bump, then the update file) adds the column before its
    // transaction, the same as the installer's, and sets the flag inside it, before the new version is saved
    public function testTheUpdateAddsTheColumnBeforeItsTransactionAndFlagsInsideIt()
    {
        $this->assertSame('4.28.0', RefreshSuggestion::AVAILABLE_FROM);
        $draft = DIR_ROOT . '/.data/release/v4.28.0/v4.28.0-db/update-block.php';
        $updates = (string) file_get_contents(DIR_ROOT . '/_includes/updates/4.24.02-current.inc.php');
        $start = strpos($updates, "if (\$current_db_version === '4.27.0') {");
        $block = is_file($draft) ? (string) file_get_contents($draft) : ($start !== false ? substr($updates, $start) : '');
        if ($block !== '') {
            $flat = preg_replace('/\s+/', ' ', $block);
            $transaction = strpos($flat, '$pdo->beginTransaction();');
            $column = strpos($flat, "ADD `refresh_suggestion` TINYINT(1) NOT NULL DEFAULT '0' AFTER `use_watch_list`");
            $flag = strpos($flat, 'DomainMOD\\RefreshSuggestion::flagOnUpgrade($pdo);');
            $version = strpos($flat, '$upgrade->database($new_version);');
            foreach (array($transaction, $column, $flag, $version) as $at) $this->assertNotFalse($at);
            $this->assertLessThan($transaction, $column);
            $this->assertGreaterThan($transaction, $flag);
            $this->assertLessThan($version, $flag);
        }
        $install = (string) file_get_contents(DIR_ROOT . '/install/go.php');
        if (strpos($install, '`refresh_suggestion`') !== false) {
            $this->assertMatchesRegularExpression("/`use_watch_list` TINYINT\(1\) NOT NULL DEFAULT '1',\s+`refresh_suggestion` TINYINT\(1\) NOT NULL DEFAULT '0',/", $install);
        }
    }

    public function testTheUpgradeFlagsAnInstallWhoseTaskIsOffAndLeavesTheTaskAsItIs()
    {
        $pdo = $this->database('4.28.0', 0, '0');
        RefreshSuggestion::flagOnUpgrade($pdo);
        $this->assertSame(1, $this->flag($pdo));
        $this->assertSame('0', $this->active($pdo));
    }

    public function testTheUpgradeLeavesAnInstallWhoseTaskIsOnUnflaggedAndOn()
    {
        $pdo = $this->database('4.28.0', 0, '1');
        RefreshSuggestion::flagOnUpgrade($pdo);
        $this->assertSame(0, $this->flag($pdo));
        $this->assertSame('1', $this->active($pdo));
    }

    public function testTheUpgradeFlagsNothingWithoutATaskRow()
    {
        $pdo = $this->database('4.28.0', 0, null);
        RefreshSuggestion::flagOnUpgrade($pdo);
        $this->assertSame(0, $this->flag($pdo));
        $this->assertFalse($this->active($pdo));
    }

    public function testItShowsToAnAdministratorWhileFlaggedAndOff()
    {
        $this->assertTrue(RefreshSuggestion::shows($this->database('4.28.0', 1, '0'), 1, '0', false));
    }

    public function testItNeverShowsToOthersOrOnTheDemo()
    {
        $pdo = $this->database('4.28.0', 1, '0');
        $this->assertFalse(RefreshSuggestion::shows($pdo, 0, '0', false), 'not an administrator');
        $this->assertFalse(RefreshSuggestion::shows($pdo, 1, '1', false), 'read-only');
        $this->assertFalse(RefreshSuggestion::shows($pdo, 1, '0', true), 'the demo');
        $this->assertSame(1, $this->flag($pdo));
    }

    public function testItNeverShowsBeforeTheDatabaseUpdate()
    {
        $this->assertFalse(RefreshSuggestion::shows($this->database('4.27.0', 1, '0'), 1, '0', false));
        $this->assertFalse(RefreshSuggestion::clear($this->database('4.27.0', 1, '0')));
    }

    // A database that says 4.28.0 but has no suggestion column (such as one restored part way) shows and clears nothing,
    // rather than stopping the Dashboard
    public function testItNeverShowsWithoutTheColumn()
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE settings (db_version TEXT NOT NULL)");
        $pdo->exec("INSERT INTO settings (db_version) VALUES ('4.28.0')");
        $pdo->exec("CREATE TABLE scheduler (slug TEXT NOT NULL, active TEXT NOT NULL)");
        $pdo->exec("INSERT INTO scheduler (slug, active) VALUES ('domain-refresh', '0')");
        $this->assertFalse(RefreshSuggestion::shows($pdo, 1, '0', false));
        $this->assertFalse(RefreshSuggestion::clear($pdo));
    }

    public function testItNeverShowsUnflaggedOrWithoutATaskRow()
    {
        $this->assertFalse(RefreshSuggestion::shows($this->database('4.28.0', 0, '0'), 1, '0', false));
        $this->assertFalse(RefreshSuggestion::shows($this->database('4.28.0', 1, null), 1, '0', false));
    }

    // A flag left set after the task was turned on is cleared, so turning the task off later doesn't bring it back
    public function testATaskTurnedOnClearsTheFlagForGood()
    {
        $pdo = $this->database('4.28.0', 1, '1');
        $this->assertFalse(RefreshSuggestion::shows($pdo, 1, '0', false));
        $this->assertSame(0, $this->flag($pdo));
        $pdo->exec("UPDATE scheduler SET active = '0' WHERE slug = 'domain-refresh'");
        $this->assertFalse(RefreshSuggestion::shows($pdo, 1, '0', false));
    }

    public function testClearIfOnOnlyClearsOnceTheTaskIsOn()
    {
        $pdo = $this->database('4.28.0', 1, '0');
        $this->assertFalse(RefreshSuggestion::clearIfOn($pdo));
        $this->assertSame(1, $this->flag($pdo));
        $pdo->exec("UPDATE scheduler SET active = '1' WHERE slug = 'domain-refresh'");
        $this->assertTrue(RefreshSuggestion::clearIfOn($pdo));
        $this->assertSame(0, $this->flag($pdo));
    }

    // Its row in the Suggestions card: a short summary linking to the Task Scheduler, the full text (with the same link)
    // for the card's More, and its task, which the card's Hide form posts
    public function testTheSuggestionsRowLinksToTheTaskSchedulerAndNamesItsTask()
    {
        $row = RefreshSuggestion::row();
        $this->assertSame(array('task', 'icon', 'colour', 'summary', 'url', 'details'), array_keys($row));
        $this->assertSame('domain-refresh', $row['task']);
        $this->assertSame('Turn on Refresh Domains', $row['summary']);
        $this->assertSame('/dm/admin/scheduler/', $row['url']);
        $this->assertSame('bi-arrow-repeat', $row['icon']);
        $this->assertSame('info', $row['colour']);
        $this->assertStringContainsString('Refresh Domains keeps the expiry dates', $row['details']);
        $this->assertStringContainsString('<a href="/dm/admin/scheduler/">Task Scheduler</a>', $row['details']);
        // The alert it used to be is gone, as the card has the form now
        $this->assertFalse(method_exists(RefreshSuggestion::class, 'html'));
    }

    // The dismissal clears the suggestion its form names, a form that names none (one from before the form named its
    // task) clears Refresh Domains', and any other value (another word, or an array) clears nothing
    public function testTheDismissalClearsTheSuggestionItsFormNames()
    {
        $source = file_get_contents(DIR_ROOT . '/admin/scheduler/suggestion.php');
        $this->assertStringContainsString("\$task = \$_POST['task'] ?? DomainMOD\\RefreshSuggestion::TASK_SLUG;", $source);
        $guard = strpos($source, 'if (!is_string($task) || !isset($suggestions[$task])) {');
        $this->assertNotFalse($guard);
        $branch = substr($source, $guard, strpos($source, '}', $guard) - $guard);
        $this->assertStringContainsString("header('Location: ' . \$dashboard_url);", $branch);
        $this->assertStringContainsString('exit;', $branch);
        $this->assertStringNotContainsString('clear(', $branch);
        $this->assertStringContainsString('$suggestion = $suggestions[$task];', $source);
        $this->assertLessThan(strpos($source, '$suggestion::clear('), strpos($source, 'if (!is_string($task) || !isset($suggestions[$task])) {'));
        $this->assertStringContainsString('sprintf($suggestion::clearedMessage(),', $source);
        // Each suggestion's cleared message links to its own page (clearedUrl()), not always the Task Scheduler
        $this->assertStringContainsString("'<a href=\"' . htmlspecialchars(\$suggestion::clearedUrl(), ENT_QUOTES, 'UTF-8') . '\">'", $source);
        $this->assertStringNotContainsString("WEB_ROOT . '/admin/scheduler/\">'", $source);
        $this->assertSame('/dm/admin/scheduler/', RefreshSuggestion::clearedUrl());
    }

    // The dismissal changes nothing unless it's a POST from an administrator who isn't read-only, with the session's
    // token, off the demo, every check coming before the flag is cleared
    public function testTheDismissalChecksComeBeforeItClears()
    {
        $source = file_get_contents(DIR_ROOT . '/admin/scheduler/suggestion.php');
        $clear = strpos($source, '$suggestion::clear(');
        $this->assertNotFalse($clear);
        foreach (array('$system->authCheck();', "!== 'POST'", "\$system->checkAdminUser(\$system->authFlags()['admin']);", '$csrf->check(', "if (\$system->authFlags()['read_only'] !== 0) {", 'DEMO_INSTALLATION == true') as $check) {
            $at = strpos($source, $check);
            $this->assertNotFalse($at, $check);
            $this->assertLessThan($clear, $at, $check);
        }
        $this->assertLessThan(strpos($source, '$system->checkAdminUser('), strpos($source, "!== 'POST'"));
    }

    public function testTurningTheTaskOnClearsTheSuggestion()
    {
        $source = file_get_contents(DIR_ROOT . '/admin/scheduler/update.php');
        $this->assertMatchesRegularExpression('/if \(\$enable\) \{\s+DomainMOD\\\\RefreshSuggestion::clearIfOn\(\$pdo\);/', $source);
        $this->assertStringContainsString("if ((\$task->slug ?? '') === DomainMOD\\RefreshSuggestion::TASK_SLUG) DomainMOD\\RefreshSuggestion::clear(\$pdo);", $source);
    }

    // The flags as the database has them (as admin/scheduler/suggestion.php checks them), plus the session's flags (as
    // the Task Scheduler pages check them), and the demo flag
    public function testTheDashboardAsksWithTheDatabasesRoleAndTheDemoFlag()
    {
        $source = file_get_contents(DIR_ROOT . '/dashboard/index.php');
        $this->assertStringContainsString('$task_suggestion_flags = $system->authFlags();', $source);
        $this->assertStringContainsString("\$task_suggestion_admin = \$task_suggestion_flags['admin'] === 1 && (int) (\$_SESSION['s_is_admin'] ?? 0) === 1 ? 1 : 0;", $source);
        $this->assertStringContainsString("\$task_suggestion_read_only = \$task_suggestion_flags['read_only'] === 0 && (string) (\$_SESSION['s_read_only'] ?? '') === '0' ? '0' : '1';", $source);
        $this->assertStringContainsString("if (DomainMOD\\RefreshSuggestion::shows(\$pdo, \$task_suggestion_admin, \$task_suggestion_read_only, DEMO_INSTALLATION == true)) {\n    \$suggestions[] = DomainMOD\\RefreshSuggestion::row();\n}", $source);
    }
} //@formatter:on
