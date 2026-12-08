<?php
/**
 * /tests/Unit/PasswordResetOnceTest.php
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

use DomainMOD\Form;
use PHPUnit\Framework\TestCase;

/*
 * A double-clicked password reset (5.01.0 small fixes 5, from the delete plan's review): each click posted the reset,
 * so the user was sent, or the page showed, two different passwords. Each reset button now posts its own one-time id,
 * and a second post of the same id in the session resets nothing. The session is locked while a request runs, so the
 * second post always sees the first's mark.
 */
class PasswordResetOnceTest extends TestCase
{
    private $session;
    private $post;

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? null;
        $this->post = $_POST;
        $_SESSION = array();
    }

    protected function tearDown(): void
    {
        if ($this->session === null) unset($_SESSION); else $_SESSION = $this->session;
        $_POST = $this->post;
    }

    private function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    public function testAnIdActsOnce()
    {
        $first = Form::newPostOnceId();
        $second = Form::newPostOnceId();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);
        $this->assertNotSame($first, $second);
        // Checking doesn't use it up, so a refused post (such as one to try again) still acts the next time
        $this->assertFalse(Form::alreadyPosted($first));
        $this->assertFalse(Form::alreadyPosted($first));
        Form::markPosted($first);
        $this->assertTrue(Form::alreadyPosted($first), 'the second post of the same button');
        $this->assertFalse(Form::alreadyPosted($second), "another button's id is its own");
        // A form drawn without an id (such as one opened before the upgrade) always acts
        Form::markPosted('');
        $this->assertFalse(Form::alreadyPosted(''));
        $this->assertSame(array($first), $_SESSION['s_posted_once']);
    }

    public function testTheLastTwentyIdsAreKept()
    {
        $ids = array();
        for ($i = 0; $i < 21; $i++) {
            $ids[] = Form::newPostOnceId();
            Form::markPosted(end($ids));
        }
        $this->assertCount(20, $_SESSION['s_posted_once']);
        $this->assertTrue(Form::alreadyPosted($ids[20]));
        $this->assertTrue(Form::alreadyPosted($ids[1]));
        $this->assertNotContains($ids[0], $_SESSION['s_posted_once']);
        // Something else in the session's place is started again
        $_SESSION['s_posted_once'] = 'x';
        $this->assertFalse(Form::alreadyPosted($ids[1]));
        Form::markPosted($ids[1]);
        $this->assertSame(array($ids[1]), $_SESSION['s_posted_once']);
    }

    public function testOnlyAWellFormedIdIsRead()
    {
        $id = '0123456789abcdef0123456789abcdef';
        $_POST = array('post_once' => $id);
        $this->assertSame($id, Form::postOnceId());
        foreach (array(array($id), strtoupper($id), $id . 'a', $id . "\n", 'x', '') as $value) {
            $_POST = array('post_once' => $value);
            $this->assertSame('', Form::postOnceId());
        }
        $_POST = array();
        $this->assertSame('', Form::postOnceId());
    }

    // Every reset button posts its own id, and the reset checks it before it makes a password
    public function testEveryResetButtonAndTheResetUseIt()
    {
        $edit = $this->source('admin/users/edit.php');
        $this->assertStringContainsString("array('new_username' => \$new_username, 'display' => '1', 'post_once' => DomainMOD\\Form::newPostOnceId()));", $edit);
        $this->assertStringContainsString("array('new_username' => \$new_username, 'post_once' => DomainMOD\\Form::newPostOnceId())); ?>", $edit);
        $this->assertStringContainsString("array('new_username' => \$new_username, 'post_once' => DomainMOD\\Form::newPostOnceId())) . '</div><BR>';",
            $this->source('admin/users/add.php'));
        foreach (array('admin/users/edit.php', 'admin/users/add.php') as $page) {
            $this->assertSame(substr_count($this->source($page), "postButton('reset-password.php'"), substr_count($this->source($page), "'post_once' => DomainMOD\\Form::newPostOnceId()"), $page);
        }
        $reset = $this->source('admin/users/reset-password.php');
        $this->assertStringContainsString("\$post_once = DomainMOD\\Form::postOnceId();\n", $reset);
        $guard = strpos($reset, "} elseif (DomainMOD\\Form::alreadyPosted(\$post_once)) {");
        $this->assertNotFalse($guard);
        // After the checks that refuse without resetting, before the new password is made, and it goes back to the user
        $this->assertGreaterThan(strpos($reset, "To change your own password, use the Security page under Settings."), $guard);
        $this->assertLessThan(strpos($reset, '$new_password = $user->generatePassword(30);'), $guard);
        $this->assertStringContainsString("header('Location: edit.php?uid=' . \$result->id);\n        exit;\n\n    } else {\n\n        \$new_password = \$user->generatePassword(30);",
            substr($reset, $guard));
        // The id is marked only once the password has changed: after the refusals and the changed-user check, before
        // the password is shown or emailed
        $mark = strpos($reset, "        DomainMOD\\Form::markPosted(\$post_once);\n");
        $this->assertNotFalse($mark);
        $this->assertSame(1, substr_count($reset, 'Form::markPosted('));
        $this->assertGreaterThan(strpos($reset, "if (!\$changed) {"), $mark);
        $this->assertGreaterThan(strpos($reset, "} elseif (\$refusal === 'no_password') {"), $mark);
        $this->assertLessThan(strpos($reset, "if (\$display == '1') {"), $mark);
    }

} //@formatter:on
