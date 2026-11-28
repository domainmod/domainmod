<?php
/**
 * /tests/Unit/MfaKeySuggestionTest.php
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

use DomainMOD\MfaKeySuggestion;
use DomainMOD\RefreshSuggestion;
use DomainMOD\SslFindSuggestion;
use DomainMOD\System;
use DomainMOD\TwoFactor;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The Dashboard's MFA key notices (DomainMOD\MfaKeySuggestion, MFA-SECRET-KEY-PLAN.local.md): "No key yet", dismissable
 * for good, and "Key missing", which ignores the dismissal and can't be hidden, both only for administrators who aren't
 * read-only, never on the demo, never with a key set, and never from a check that failed. Also the pages that show the
 * key's status or a new key, checked in their source.
 */
#[RunTestsInSeparateProcesses]
class MfaKeySuggestionTest extends TestCase
{
    const KEY = 'a long random key, long enough to not be weak';

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        define('WEB_ROOT', '/dm');
    }

    // A database at $version with the suggestion flags (unless $flag is null) and users with these secrets (unless null)
    protected function database($version, $flag, ?array $secrets = array())
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $columns = 'db_version TEXT NOT NULL, refresh_suggestion INTEGER NOT NULL DEFAULT 1, ssl_find_suggestion INTEGER NOT NULL DEFAULT 1';
        if ($flag !== null) $columns .= ', mfa_key_suggestion INTEGER NOT NULL DEFAULT 1';
        $pdo->exec("CREATE TABLE settings (" . $columns . ")");
        $pdo->exec("INSERT INTO settings (db_version" . ($flag !== null ? ', mfa_key_suggestion' : '') . ") VALUES ('" . $version . "'" . ($flag !== null ? ', ' . (int) $flag : '') . ")");
        if ($secrets !== null) {
            $pdo->exec("CREATE TABLE users (id INTEGER NOT NULL, two_factor_secret TEXT NOT NULL DEFAULT '')");
            $stmt = $pdo->prepare("INSERT INTO users (id, two_factor_secret) VALUES (:id, :secret)");
            foreach ($secrets as $id => $secret) $stmt->execute(array('id' => $id, 'secret' => $secret));
        }
        return $pdo;
    }

    protected function encrypted($user_id)
    {
        return Instance::withoutConstructor(TwoFactor::class, array('secret_key' => self::KEY))->encodeSecret('12345678901234567890', $user_id);
    }

    public function testItsFlagIsItsOwn()
    {
        $this->assertSame('mfa_key_suggestion', MfaKeySuggestion::COLUMN);
        $this->assertSame('mfa-key', MfaKeySuggestion::TASK_SLUG);
        $this->assertNotSame(RefreshSuggestion::TASK_SLUG, MfaKeySuggestion::TASK_SLUG);
        $this->assertNotSame(SslFindSuggestion::TASK_SLUG, MfaKeySuggestion::TASK_SLUG);
    }

    public function testNoKeyYetShowsToAdministratorsUntilHidden()
    {
        $pdo = $this->database('4.28.0', 1, array(1 => '', 2 => 'raw:ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'));
        $this->assertSame('suggest', MfaKeySuggestion::kind($pdo, 1, 0, false, ''));
        $this->assertTrue(MfaKeySuggestion::shows($pdo, 1, 0, false) || defined('SECRET_KEY'));
        $this->assertSame('', MfaKeySuggestion::kind($pdo, 0, 0, false, ''), 'not an administrator');
        $this->assertSame('', MfaKeySuggestion::kind($pdo, 1, 1, false, ''), 'read-only');
        $this->assertSame('', MfaKeySuggestion::kind($pdo, 1, 0, true, ''), 'the demo');
        $this->assertSame('', MfaKeySuggestion::kind($pdo, 1, 0, false, self::KEY), 'a key is set');
        $this->assertSame('', MfaKeySuggestion::kind($this->database('4.28.0', 0), 1, 0, false, ''), 'hidden for good');
    }

    // Hiding it clears only its own flag
    public function testHidingItClearsOnlyItsFlag()
    {
        $pdo = $this->database('4.28.0', 1);
        $this->assertTrue(MfaKeySuggestion::clear($pdo));
        $this->assertSame(array(1, 1, 0), array_map('intval', $pdo->query("SELECT refresh_suggestion, ssl_find_suggestion, mfa_key_suggestion FROM settings")->fetch(\PDO::FETCH_NUM)));
        $this->assertSame('', MfaKeySuggestion::kind($pdo, 1, 0, false, ''));
    }

    // Key missing ignores the flag, and shows even before the flag's column exists (a 4.27.0 database)
    public function testKeyMissingIgnoresTheFlag()
    {
        $this->assertSame('missing', MfaKeySuggestion::kind($this->database('4.28.0', 0, array(3 => $this->encrypted(3))), 1, 0, false, ''));
        $this->assertSame('missing', MfaKeySuggestion::kind($this->database('4.27.0', null, array(3 => $this->encrypted(3))), 1, 0, false, ''));
        $this->assertSame('', MfaKeySuggestion::kind($this->database('4.28.0', 1, array(3 => $this->encrypted(3))), 1, 1, false, ''), 'read-only');
        $this->assertSame('', MfaKeySuggestion::kind($this->database('4.28.0', 1, array(3 => $this->encrypted(3))), 1, 0, false, self::KEY));
        // A malformed encrypted value is damaged, which no key fixes, so it's "No key yet"
        $this->assertSame('suggest', MfaKeySuggestion::kind($this->database('4.28.0', 1, array(3 => 'enc1:short')), 1, 0, false, ''));
    }

    // Before the database has MFA, nothing is read from users, and a check that fails shows nothing
    public function testOlderDatabasesAndFailedChecksShowNothing()
    {
        $this->assertSame('', MfaKeySuggestion::kind($this->database('4.26.0', null, null), 1, 0, false, ''));
        $this->assertSame('', MfaKeySuggestion::kind($this->database('4.27.0', null), 1, 0, false, ''), 'no flag column yet');
        $this->assertSame('', MfaKeySuggestion::kind($this->database('4.28.0', 1, null), 1, 0, false, ''), 'no users table');
        $broken = new \PDO('sqlite::memory:');
        $this->assertSame('', MfaKeySuggestion::kind($broken, 1, 0, false, ''), 'no settings table');
    }

    // "No key yet" is a row in the Suggestions card, which the card's Hide form names, and "Key missing" a warning with
    // no form
    public function testTheNoticesLinkToTheMfaKeyPageAndOnlyNoKeyYetCanBeHidden()
    {
        $system = Instance::withoutConstructor(System::class);
        $row = MfaKeySuggestion::row();
        $this->assertSame('mfa-key', $row['task']);
        $this->assertSame('Set an MFA key', $row['summary']);
        $this->assertSame('/dm/admin/mfa-key/', $row['url']);
        $this->assertSame('bi-key', $row['icon']);
        $html = $row['details'];
        // The text is escaped, apart from its link
        $this->assertStringContainsString('MFA secrets aren&#039;t encrypted, because no MFA key is set.', $html);
        $this->assertStringContainsString('<a href="/dm/admin/mfa-key/">Administration -&gt; MFA Key</a>', $html);
        $missing = MfaKeySuggestion::missingHtml($system);
        $this->assertStringContainsString('alert-warning', $missing);
        $this->assertStringContainsString('no MFA key is set. Put the original key back', $missing);
        $this->assertStringNotContainsString('<form', $missing);
        $this->assertSame('/dm/admin/mfa-key/', MfaKeySuggestion::clearedUrl());
        $this->assertStringContainsString('%sAdministration -> MFA Key%s', MfaKeySuggestion::clearedMessage());
        $this->assertStringNotContainsString('Task Scheduler', MfaKeySuggestion::clearedMessage());
        $this->assertStringNotContainsString('Task Scheduler', $html);
    }

    // The Dashboard asks with the flags as the database has them (and the session's administrator flag, as the MFA Key
    // page checks both), and the dismissal handler knows this suggestion
    public function testTheDashboardAndTheHandlerUseIt()
    {
        $dashboard = file_get_contents(DIR_ROOT . '/dashboard/index.php');
        $this->assertStringContainsString('$mfa_key_flags = $system->authFlags();', $dashboard);
        $this->assertStringContainsString("\$mfa_key_admin = \$mfa_key_flags['admin'] === 1 && (int) (\$_SESSION['s_is_admin'] ?? 0) === 1 ? 1 : 0;", $dashboard);
        $this->assertStringContainsString("DomainMOD\\MfaKeySuggestion::kind(\$pdo, \$mfa_key_admin, \$mfa_key_flags['read_only'], DEMO_INSTALLATION == true)", $dashboard);
        // "Key missing" stays an alert, and "No key yet" joins the card
        $this->assertStringContainsString("if (\$mfa_key_notice === 'missing') {\n    echo DomainMOD\\MfaKeySuggestion::missingHtml(\$system);\n} elseif (\$mfa_key_notice === 'suggest') {\n    \$suggestions[] = DomainMOD\\MfaKeySuggestion::row();\n}", $dashboard);
        $handler = file_get_contents(DIR_ROOT . '/admin/scheduler/suggestion.php');
        $this->assertStringContainsString('DomainMOD\\MfaKeySuggestion::TASK_SLUG => DomainMOD\\MfaKeySuggestion::class', $handler);
    }

    // The installer's section: a key only over the web server's own HTTPS, outside the Install form, never cached
    public function testTheInstallerSuggestsAKeySafely()
    {
        $page = file_get_contents(DIR_ROOT . '/install/ready/index.php');
        $this->assertStringContainsString("header('Cache-Control: no-store');", $page);
        $this->assertStringContainsString("DomainMOD\\SecretKey::canShow('') ? DomainMOD\\SecretKey::suggest() : null", $page);
        $this->assertStringContainsString('DomainMOD\\SecretKey::installerMayShow(', $page);
        $this->assertStringContainsString('if (!DomainMOD\\SecretKey::isSet()) {', $page);
        $section = strpos($page, '<div class="domainmod-mfa-key mb-4">');
        $this->assertNotFalse($section);
        $this->assertLessThan(strpos($page, '<form method="post" class="domainmod-form domainmod-install-ready-form"'), $section);
        $this->assertStringContainsString("js/copy-command.js", $page);
    }

    // System Settings shows the same status as the MFA Key page, to administrators as the database has them, and the
    // prefix-matching counts are gone. The Security page's note is for administrators only, and Backup & Restore says
    // which keys to keep.
    public function testTheOtherPagesShareTheStatus()
    {
        $settings = file_get_contents(DIR_ROOT . '/admin/settings/index.php');
        $this->assertStringContainsString('DomainMOD\\SecretKey::statusHtml(DomainMOD\\SecretKey::counts($pdo))', $settings);
        $this->assertStringContainsString("if (\$system->authFlags()['admin'] === 1) {", $settings);
        $this->assertStringContainsString("_(\"Couldn't be checked\")", $settings);
        $this->assertStringNotContainsString('secretCounts', $settings);
        $this->assertFalse(method_exists(TwoFactor::class, 'secretCounts'));
        $security = file_get_contents(DIR_ROOT . '/settings/security/index.php');
        $this->assertStringContainsString("if ((string) (\$state['admin'] ?? '') === '1' && (int) (\$_SESSION['s_is_admin'] ?? 0) === 1 && !DomainMOD\\SecretKey::isSet()) {", $security);
        $this->assertStringContainsString("((string) (\$state['read_only'] ?? '') !== '0' ? '' : ' ' . (\$in_step", $security);
        $this->assertStringContainsString("\$mfa_key_state = DomainMOD\\SecretKey::state(DomainMOD\\SecretKey::counts(\$pdo, '')) === 'missing' ? 'missing' : 'none';", $security);
        $this->assertStringContainsString("\$mfa_key_state = 'unknown';", $security);
        $this->assertStringContainsString("if (\$mfa_key_state === 'missing' && \$in_step) {", $security);
        $backup = file_get_contents(DIR_ROOT . '/admin/backup/index.php');
        $this->assertStringContainsString('DomainMOD\\SecretKey::backupLines(DomainMOD\\SecretKey::counts($pdo))', $backup);
    }

    // The restore counts the database left at the end: after its own clean-up, after a Finish Restore on its own, and
    // after an earlier restore's recovery only when the new backup is turned down before its import or that recovery
    // fails after its clean-up
    public function testTheRestoreCountsTheDatabaseLeftInPlace()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/RestoreRecovery.php');
        $this->assertStringContainsString("\$notices = array_merge(\$notices, \$finished['notices'], self::mfaNotices(\$finished));", $source);
        $this->assertStringContainsString('$recovery = self::recover($kind, false);', $source);
        $this->assertStringContainsString("'notices' => array_merge(\$notices, self::mfaNotices(\$recovery)), 'recovered' => false, 'recovery_failed' => true);", $source);
        $this->assertStringContainsString("if (\$count_mfa) \$finished['notices'] = array_merge(\$finished['notices'], self::mfaNotices(\$finished));", $source);
        $this->assertStringContainsString("if (\$recovered && empty(\$result['started'])) \$result['notices'] = array_merge(\$result['notices'], SecretKey::restoreNotices());", $source);
        $this->assertSame(2, substr_count($source, "'cleaned' => true"));
        // Both returns that follow a clean-up that ran: the one whose flag couldn't be removed, and the finished one
        $this->assertStringContainsString("return array('ok' => false, 'notices' => \$notices, 'cleaned' => true);", $source);
        $this->assertStringContainsString("return array('ok' => true, 'notices' => \$notices, 'cleaned' => true);", $source);
        $cli = file_get_contents(DIR_ROOT . '/restore.php');
        $this->assertSame(2, substr_count($cli, "This installation's MFA key ID is %s."));
        $this->assertStringContainsString("if (!empty(\$recovery['cleaned']) && DomainMOD\\SecretKey::isSet())", $cli);
    }
} //@formatter:on
