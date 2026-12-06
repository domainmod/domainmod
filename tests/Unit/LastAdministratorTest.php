<?php
/**
 * /tests/Unit/LastAdministratorTest.php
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

use DomainMOD\LastAdministrator;
use DomainMOD\Layout;
use DomainMOD\Tests\Support\FakeDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * A save never leaves the installation without an active administrator who isn't read-only (Greg's choice, 2026-11-28,
 * after the only user on dev made itself read-only and nobody could change any user again). See
 * DomainMOD\LastAdministrator.
 */
class LastAdministratorTest extends TestCase
{
    private function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    // $managers are the ids of the active administrators who aren't read-only, as the locking read finds them
    private function db(array $managers)
    {
        return new FakeDatabase(array('FOR UPDATE' => $managers));
    }

    public static function changes()
    {
        return array(
            // The only administrator, user 1
            'the only one makes themselves read-only' => array(array(1), 1, 1, 1, 1, false),
            'the only one removes their own administrator access' => array(array(1), 1, 0, 0, 1, false),
            'the only one deactivates themselves' => array(array(1), 1, 1, 0, 0, false),
            'the only one is deleted' => array(array(1), 1, 0, 0, 0, false),
            'the only one saves themselves unchanged' => array(array(1), 1, 1, 0, 1, true),
            'the only one changes another user' => array(array(1), 2, 0, 1, 1, true),
            'the only one makes another user the second one' => array(array(1), 2, 1, 0, 1, true),
            // With two, either can demote the other
            'one of two is made read-only' => array(array(1, 2), 2, 1, 1, 1, true),
            'one of two removes their own administrator access' => array(array(1, 2), 1, 0, 0, 1, true),
            // None left already (such as a restored backup): only a save that makes one passes this check, though the
            // user page itself needs a writable administrator to make that save
            'none yet, and the save makes one' => array(array(), 3, 1, 0, 1, true),
            'none yet, and the save makes none' => array(array(), 3, 0, 0, 1, false),
        );
    }

    #[DataProvider('changes')]
    public function testASaveThatLeavesNoAdministratorIsRefused(array $managers, $user_id, $admin, $read_only, $active, $expected)
    {
        $this->assertSame($expected, LastAdministrator::keepsOne($this->db($managers), $user_id, $admin, $read_only, $active));
    }

    // The read locks every active administrator who isn't read-only, so it holds them until the save commits
    public function testTheReadLocksTheAdministrators()
    {
        $db = $this->db(array(1));
        LastAdministrator::keepsOne($db, 1, 1, 0, 1);
        // (the first query may be the single sign-on columns' read, see LastAdministrator::hasBreakGlassColumns())
        $locking = array_values(array_filter($db->queries, function ($query) { return strpos($query, 'FOR UPDATE') !== false; }));
        $sql = preg_replace('/\s+/', ' ', $locking[0]);
        $this->assertStringContainsString("FROM users WHERE admin = '1' AND `read_only` = '0' AND active = '1' ORDER BY id FOR UPDATE", $sql);
    }

    /*
     * Two administrators who demote each other at the same moment: the locking read makes the second save wait until
     * the first has committed, and then it reads the administrators as they are after the first, so it's refused
     */
    public function testTwoAdministratorsDemotingEachOtherCantBothSucceed()
    {
        // The first save (user 1 removes user 2's administrator access) finds both, and goes ahead
        $this->assertTrue(LastAdministrator::keepsOne($this->db(array(1, 2)), 2, 0, 0, 1));
        // The second (user 2 removes user 1's) waited for it, so it finds only user 1, and is refused
        $this->assertFalse(LastAdministrator::keepsOne($this->db(array(1)), 1, 0, 0, 1));
    }

    /*
     * The administrator making the save must still be one once the locks are held, so one demoted by a save that
     * committed while theirs waited can't go on with their earlier access
     */
    public function testTheAdministratorMakingTheSaveMustStillBeOne()
    {
        $db = new FakeDatabase(array('WHERE id = :user_id' => 5));
        $this->assertTrue(LastAdministrator::stillManages($db, 5));
        $sql = preg_replace('/\s+/', ' ', $db->queries[0]);
        $this->assertStringContainsString("FROM users WHERE id = :user_id AND admin = '1' AND `read_only` = '0' AND active = '1' FOR UPDATE", $sql);

        // Demoted, made read-only, or deactivated: the locking read finds no row
        $this->assertFalse(LastAdministrator::stillManages(new FakeDatabase(array('WHERE id = :user_id' => false)), 5));
        $this->assertFalse(LastAdministrator::stillManages(new FakeDatabase(), 5));
        // No signed-in user id
        $this->assertFalse(LastAdministrator::stillManages(new FakeDatabase(array('WHERE id = :user_id' => 0)), 0));
    }

    /*
     * Three administrators: user 1 demoted user 2 while user 2's save (making user 3 read-only) waited for the lock.
     * Once it resumes, user 1 is still left, so keepsOne() lets it through, and only the actor check stops it.
     */
    public function testAnAdministratorDemotedWhileTheirSaveWaitedIsStopped()
    {
        $db = new FakeDatabase(array('WHERE id = :user_id' => false, 'ORDER BY id' => array(1, 3)));
        $this->assertTrue(LastAdministrator::keepsOne($db, 3, 1, 1, 1));
        $this->assertFalse(LastAdministrator::stillManages($db, 2));
    }

    // The user delete comes from the Danger Zone: its Yes button posts del=1 to edit.php with the session's token, so
    // following a link never deletes anyone
    public function testTheDeleteIsAPostWithTheToken()
    {
        $page = $this->source('admin/users/edit.php');
        $this->assertStringContainsString("\$layout->dangerZone(_('User'), \$new_first_name . ' ' . \$new_last_name, 'edit.php?uid=' . \$uid,", $page);
        $this->assertStringContainsString("\$del = DomainMOD\\Form::postedAction('del') ? 1 : 0;", $page);

        $had_token = isset($_SESSION) && array_key_exists('s_csrf_token', $_SESSION);
        $token = $had_token ? $_SESSION['s_csrf_token'] : null;
        $_SESSION['s_csrf_token'] = str_repeat('b', 64);
        $level = ob_get_level();
        ob_start();
        try {
            (new Layout())->dangerZone('User', 'Someone', 'edit.php?uid=7', 'Delete this user', 'Gone for good.');
        } finally {
            // Every buffer opened since, including any dangerZone() left open if it threw
            while (ob_get_level() > $level + 1) ob_end_clean();
            $html = ob_get_clean();
            if ($had_token) $_SESSION['s_csrf_token'] = $token; else unset($_SESSION['s_csrf_token']);
        }
        $this->assertStringContainsString('<form method="post" action="edit.php?uid=7"', $html);
        $this->assertStringContainsString('<input type="hidden" name="csrf_token" value="' . str_repeat('b', 64) . '">', $html);
        $this->assertMatchesRegularExpression('/name="del" value="1"/', $html);
        $this->assertStringNotContainsString('csrf_token=', $html);
        $this->assertStringNotContainsString('del=1', $html);
    }

    /*
     * The user edit and delete check inside their transactions, before they write, and a refusal saves nothing. From
     * 5.0.0 (SSO-PLAN.local.md, "Administration writes") the save's check is split: the administrators' locking read,
     * then the user's row locked and merged with the form, then the check on the merged state, all before the first
     * write, with the acting administrator checked again on the locked rows (Sso::actorProblem(), which calls
     * stillManages()).
     */
    public function testTheUserPagesCheckBeforeTheyWrite()
    {
        $page = $this->source('admin/users/edit.php');

        $save = strpos($page, "if (\$_SERVER['REQUEST_METHOD'] == 'POST' && \$new_first_name != '' && \$new_last_name != '' && \$new_username != ''\n");
        $this->assertNotFalse($save);
        $begin = strpos($page, '$pdo->beginTransaction();', $save);
        $lock_read = strpos($page, '$qualifying = DomainMOD\LastAdministrator::lockQualifying($pdo);', $save);
        $actor = strpos($page, '$actor_problem = DomainMOD\Sso::actorProblem($pdo, $_SESSION, $sso_settings, $sso_provider);', $save);
        $row = strpos($page, 'FOR UPDATE");', $lock_read);
        $check = strpos($page, 'if (!DomainMOD\LastAdministrator::keepsOneOf($pdo, $qualifying, $uid, $save_admin, $save_read_only, $save_active,', $save);
        $update = strpos($page, 'UPDATE users', $save);
        foreach (array($begin, $lock_read, $actor, $row, $check, $update) as $at) $this->assertNotFalse($at);
        $this->assertTrue($begin < $lock_read && $lock_read < $actor && $actor < $row && $row < $check && $check < $update);
        $this->assertStringContainsString("throw new DomainMOD\\LastAdministratorException(DomainMOD\\LastAdministrator::editMessage(\$pdo));", $page);

        // The delete is the Danger Zone's branch, before the save, so its transaction is found inside that branch
        $branch = strpos($page, 'if ($del === 1) {');
        $this->assertNotFalse($branch);
        $this->assertLessThan($save, $branch);
        $delete_begin = strpos($page, '$pdo->beginTransaction();', $branch);
        $delete_check = strpos($page, 'if (!DomainMOD\LastAdministrator::keepsOne($pdo, $uid, 0, 0, 0)) {', $branch);
        $delete = strpos($page, 'DELETE FROM users', $branch);
        $this->assertLessThan($save, $delete);
        foreach (array($delete_begin, $delete_check, $delete) as $at) $this->assertNotFalse($at);
        $this->assertTrue($delete_begin < $delete_check && $delete_check < $delete);
        $this->assertStringContainsString("throw new DomainMOD\\LastAdministratorException(DomainMOD\\LastAdministrator::deleteMessage(\$pdo));", $page);

        // The delete then checks the administrator making it is still one, session and all (the administration writes'
        // check, on the settings and provider rows it locks first), after the locks and before the write
        $delete_locks = strpos($page, 'list($sso_settings, $sso_provider) = DomainMOD\Sso::lockForAdmin($pdo);', $delete_begin);
        $actor_check = "if (DomainMOD\\Sso::actorProblem(\$pdo, \$_SESSION, \$sso_settings, \$sso_provider) !== '') {\n";
        $delete_actor = strpos($page, $actor_check, $delete_begin);
        foreach (array($delete_locks, $delete_actor) as $at) $this->assertNotFalse($at);
        $this->assertTrue($delete_begin < $delete_locks && $delete_locks < $delete_check && $delete_check < $delete_actor && $delete_actor < $delete);
        $this->assertStringNotContainsString('LastAdministrator::stillManages(', $page);
        // Sso::actorProblem() calls stillManages() first
        $this->assertStringContainsString("if (!LastAdministrator::stillManages(\$pdo, \$actor_id)) return 'actor';", $this->source('classes/DomainMOD/Sso.php'));

        // A save never deletes anyone: only the Danger Zone's posted del does, in the one branch before the save, which
        // always ends with a redirect, so the delete's POST never falls through to the save or draws the page
        $this->assertSame(1, substr_count($page, 'if ($del === 1) {'));
        $this->assertStringNotContainsString("\$_GET['del']", $page);
        $branch_end = strpos($page, "    header('Location: ' . \$edit_page);\n    exit;\n\n}\n", $branch);
        $this->assertNotFalse($branch_end);
        $this->assertLessThan($save, $branch_end);
        // The primary administrator's own protection stays
        $this->assertStringContainsString("if (\$result == 'admin' && \$_SESSION['s_username'] != 'admin') {", $page);
    }

    // Nothing else changes a user's administrator, read-only, or active flags
    public function testOnlyTheUserEditChangesTheRoles()
    {
        $root = dirname(__DIR__, 2);
        $found = array();
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            // Local scratch files for trying out classes by hand, which git ignores (as in SecurityPageTest)
            if (in_array($path, array('modules/test.php', 'test.php'), true)) continue;
            if (substr($path, -4) !== '.php' || preg_match('#^(vendor|tests|\.data|\.git|locales|_includes/updates)/#', $path)) continue;
            $code = file_get_contents($file->getPathname());
            if (preg_match_all('/UPDATE\s+`?users`?\s+SET(.*?)WHERE/s', $code, $sets)) {
                foreach ($sets[1] as $set) {
                    if (preg_match('/\b(admin|read_only|active)`?\s*=/', $set)) $found[] = $path;
                }
            }
            if (preg_match('/DELETE\s+FROM\s+`?users`?\b/', $code)) $found[] = $path;
        }
        // From 5.0.0, also the roles set at sign-in from groups (SsoIdentity) and the Single Sign-On page's reset of them
        // when its groups change (SSO-PLAN.local.md, "Roles")
        sort($found);
        $this->assertSame(array('admin/sso/index.php', 'admin/users/edit.php', 'admin/users/edit.php', 'classes/DomainMOD/SsoIdentity.php'), $found);
    }
} //@formatter:on
