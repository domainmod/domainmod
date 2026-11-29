<?php
/**
 * /tests/Unit/SslFindSuggestionTest.php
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
use DomainMOD\SslFindSuggestion;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The Dashboard's one-time suggestion to turn on Find Missing SSL Certificates (DomainMOD\SslFindSuggestion), which
 * works as the Refresh Domains one does (RefreshSuggestionTest), with its own task and its own settings flag, so
 * either can be shown, cleared, or turned on without touching the other
 */
#[RunTestsInSeparateProcesses]
class SslFindSuggestionTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        define('WEB_ROOT', '/dm');
    }

    // A 5.0.0 database with both flags and both tasks' rows
    protected function database($ssl_flag, $ssl_active, $refresh_flag = 0, $refresh_active = '0')
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE settings (db_version TEXT NOT NULL, refresh_suggestion INTEGER NOT NULL DEFAULT 0, ssl_find_suggestion INTEGER NOT NULL DEFAULT 0)");
        $pdo->exec("INSERT INTO settings (db_version, refresh_suggestion, ssl_find_suggestion) VALUES ('5.0.0', " . (int) $refresh_flag . ", " . (int) $ssl_flag . ")");
        $pdo->exec("CREATE TABLE scheduler (slug TEXT NOT NULL, active TEXT NOT NULL)");
        $pdo->exec("INSERT INTO scheduler (slug, active) VALUES ('domain-refresh', '" . $refresh_active . "')");
        if ($ssl_active !== null) $pdo->exec("INSERT INTO scheduler (slug, active) VALUES ('ssl-find', '" . $ssl_active . "')");
        return $pdo;
    }

    protected function flags(\PDO $pdo)
    {
        $row = $pdo->query("SELECT refresh_suggestion, ssl_find_suggestion FROM settings")->fetch(\PDO::FETCH_NUM);
        return array_map('intval', $row);
    }

    public function testItIsTheRefreshSuggestionForItsOwnTaskAndFlag()
    {
        $this->assertSame('ssl-find', SslFindSuggestion::TASK_SLUG);
        $this->assertSame('ssl_find_suggestion', SslFindSuggestion::COLUMN);
        $this->assertSame('refresh_suggestion', RefreshSuggestion::COLUMN);
        $this->assertTrue(is_subclass_of(SslFindSuggestion::class, RefreshSuggestion::class));
    }

    // The upgrade adds the task off, so every upgraded install is flagged, and only this suggestion's flag is set
    public function testTheUpgradeFlagsOnlyThisSuggestion()
    {
        $pdo = $this->database(0, '0', 0, '1');
        SslFindSuggestion::flagOnUpgrade($pdo);
        $this->assertSame(array(0, 1), $this->flags($pdo));
        $this->assertFalse(SslFindSuggestion::shows($this->database(0, '0'), 1, '0', false));
    }

    public function testItShowsWhileFlaggedAndOffAndNeverToOthers()
    {
        $pdo = $this->database(1, '0');
        $this->assertTrue(SslFindSuggestion::shows($pdo, 1, '0', false));
        $this->assertFalse(SslFindSuggestion::shows($pdo, 0, '0', false), 'not an administrator');
        $this->assertFalse(SslFindSuggestion::shows($pdo, 1, '1', false), 'read-only');
        $this->assertFalse(SslFindSuggestion::shows($pdo, 1, '0', true), 'the demo');
        $this->assertFalse(SslFindSuggestion::shows($this->database(1, null), 1, '0', false), 'no task row');
    }

    // Clearing one suggestion, or turning on one task, leaves the other suggestion as it was
    public function testEachSuggestionClearsOnlyItsOwnFlag()
    {
        $pdo = $this->database(1, '0', 1, '0');
        $this->assertTrue(SslFindSuggestion::clear($pdo));
        $this->assertSame(array(1, 0), $this->flags($pdo));
        $this->assertTrue(RefreshSuggestion::shows($pdo, 1, '0', false));

        $pdo = $this->database(1, '1', 1, '0');
        $this->assertFalse(SslFindSuggestion::shows($pdo, 1, '0', false));
        $this->assertSame(array(1, 0), $this->flags($pdo));
        $this->assertTrue(SslFindSuggestion::clearIfOn($this->database(1, '1')));
        $this->assertFalse(SslFindSuggestion::clearIfOn($this->database(1, '0')));
    }

    public function testTheSuggestionsRowNamesItsTask()
    {
        $row = SslFindSuggestion::row();
        $this->assertSame('ssl-find', $row['task']);
        $this->assertSame('Turn on Find Missing SSL Certificates', $row['summary']);
        $this->assertSame('/dm/admin/scheduler/', $row['url']);
        $this->assertSame('bi-search', $row['icon']);
        $this->assertStringContainsString('Find Missing SSL Certificates is a new task', $row['details']);
        $this->assertStringContainsString('<a href="/dm/admin/scheduler/">Task Scheduler</a>', $row['details']);
        $this->assertStringContainsString('Find Missing SSL Certificates', SslFindSuggestion::clearedMessage());
    }

    public function testTheDashboardTheSchedulerAndTheUpdateUseIt()
    {
        $dashboard = file_get_contents(DIR_ROOT . '/dashboard/index.php');
        $this->assertStringContainsString("if (DomainMOD\\SslFindSuggestion::shows(\$pdo, \$task_suggestion_admin, \$task_suggestion_read_only, DEMO_INSTALLATION == true)) {\n    \$suggestions[] = DomainMOD\\SslFindSuggestion::row();\n}", $dashboard);
        $update = file_get_contents(DIR_ROOT . '/admin/scheduler/update.php');
        $this->assertStringContainsString('DomainMOD\\SslFindSuggestion::clearIfOn($pdo);', $update);
        $this->assertStringContainsString("if ((\$task->slug ?? '') === DomainMOD\\SslFindSuggestion::TASK_SLUG) DomainMOD\\SslFindSuggestion::clear(\$pdo);", $update);
        // The update block, in the draft until the version bump and in the update file's 4.27.0 block once it's there
        // (the dev preview, and the version bump), adds the column before the transaction and sets the flag after the
        // task row, inside it
        $draft = DIR_ROOT . '/.data/release/v5.0.0/v5.0.0-db/update-block.php';
        $updates = (string) file_get_contents(DIR_ROOT . '/_includes/updates/4.24.02-current.inc.php');
        $start = strpos($updates, "if (\$current_db_version === '4.27.0') {");
        $sources = array();
        if (is_file($draft)) $sources['the draft block'] = (string) file_get_contents($draft);
        if ($start !== false) $sources['the update file'] = substr($updates, $start);
        foreach ($sources as $name => $block) {
            $flat = preg_replace('/\s+/', ' ', $block);
            $transaction = strpos($flat, '$pdo->beginTransaction();');
            $column = strpos($flat, "ADD `ssl_find_suggestion` TINYINT(1) NOT NULL DEFAULT '0' AFTER `refresh_suggestion`");
            $this->assertNotFalse($column, $name);
            $this->assertLessThan($transaction, $column, $name);
            $task = strpos($flat, "'ssl-find', '128', '0',");
            $this->assertNotFalse($task, $name);
            $flag = strpos($flat, 'DomainMOD\\SslFindSuggestion::flagOnUpgrade($pdo);');
            $this->assertNotFalse($flag, $name);
            $this->assertGreaterThan($task, $flag, $name);
            $this->assertLessThan(strpos($flat, '$upgrade->database($new_version);'), $flag, $name);
        }
    }
} //@formatter:on
