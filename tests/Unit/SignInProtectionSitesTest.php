<?php
/**
 * /tests/Unit/SignInProtectionSitesTest.php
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

use PHPUnit\Framework\TestCase;

/*
 * Sign-in protection's sites, checked in their source: index.php checks the limits before any password check, pads
 * every failed check, and does its failure work after the response. reset.php checks the security token on a request.
 * Edit User's Unlock is its own POST form, with admin/users/unlock.php's checks.
 */
class SignInProtectionSitesTest extends TestCase
{
    protected static function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    public function testTheSignInChecksTheLimitsFirstAndPadsEveryFailure()
    {
        $page = self::source('index.php');
        $check = strpos($page, 'DomainMOD\\SignInLimit::check($pdo, $new_username,');
        $verify = strpos($page, 'password_verify(');
        $this->assertNotFalse($check);
        $this->assertNotFalse($verify);
        $this->assertLessThan($verify, $check);
        // The name is keyed by the matched account's stored username
        $this->assertStringContainsString("\$account ? (string) \$account['username'] : null", $page);
        $this->assertStringContainsString('DomainMOD\\Login::padCheck(', $page);
        $this->assertStringContainsString('DomainMOD\\Login::dummyCheck(', $page);
        // The failure's counting, row, and email come after the response
        $finish = strrpos($page, 'DomainMOD\\System::finishResponse();');
        $this->assertNotFalse($finish);
        $this->assertNotFalse(strpos($page, '$after_response', $finish));
        $this->assertStringNotContainsString("'Username' => \$new_username", $page);
    }

    // finishResponse() stops at a buffer it can't remove, rather than reading it again forever, and then sends no
    // Content-Length, since that buffer's contents weren't counted
    public function testFinishResponseStopsAtABufferItCantRemove()
    {
        $system = self::source('classes/DomainMOD/System.php');
        $method = substr($system, strpos($system, 'public static function finishResponse()'), 1200);
        $this->assertStringContainsString('if ($part === false || !@ob_end_clean()) break;', $method);
        $this->assertStringNotContainsString('ob_get_clean()', substr($method, strpos($method, 'while')));
        $this->assertStringContainsString("if (ob_get_level() === 0 && self::compressionOff()) header('Content-Length: ' . strlen(\$body));", $method);
        // and every early response flushes a buffer it can't remove rather than leaving the page in it, uncompressed
        foreach (array('classes/DomainMOD/System.php', 'logout.php', 'reset.php') as $file) {
            $source = self::source($file);
            $this->assertStringNotContainsString('&& ob_end_flush()', $source, $file);
            $this->assertStringContainsString("if (!@ob_end_flush()) {", $source, $file);
        }
        // A Content-Length is sent only while compression is off (a server can force it on), except for reset.php's empty
        // redirect, which always ends with Content-Length: 0, so its timing never shows the email work. Its early finish,
        // from the comment above it to the length, is one unconditional run of lines, so no condition can wrap the length.
        $reset = self::source('reset.php');
        $this->assertMatchesRegularExpression('/\n     \*\/\n    session_write_close\(\);\n    ignore_user_abort\(true\);\n'
            . '    header\(\'Location: \' \. \$web_root \. "\/"\);\n    header\(\'Connection: close\'\);\n'
            . '(    \/\/[^\n]*\n)*    header\(\'Content-Length: 0\'\);\n/', $reset);
        $logout = self::source('logout.php');
        $length = strpos($logout, "header('Content-Length: ' . strlen(\$logout_page));");
        $this->assertNotFalse($length);
        $this->assertNotFalse(strrpos(substr($logout, 0, $length), "ini_get('zlib.output_compression')"));
        foreach (array('index.php', 'checks.php', 'logout.php', 'reset.php') as $file) {
            $this->assertStringContainsString("ini_set('zlib.output_compression', '0');", self::source($file), $file);
        }
    }

    public function testTheResetRequestChecksItsToken()
    {
        $page = self::source('reset.php');
        $branch = strpos($page, "} elseif (\$user_identifier != '' && \$_SERVER['REQUEST_METHOD'] == 'POST') {");
        $this->assertNotFalse($branch);
        // The request's branch checks the token before anything else counts toward the reset limit
        $check = strpos($page, "\$csrf->check(WEB_ROOT . '/reset.php');", $branch);
        $this->assertNotFalse($check);
        $this->assertLessThan(strpos($page, 'DomainMOD\\SignInLimit::resetAllowed(', $branch), $check);
        $this->assertStringContainsString('$form->showCsrfField()', $page);
        $this->assertStringContainsString('DomainMOD\\SignInLimit::resetAllowed(', $page);
        // A used link ends the name's lock, and reports a failure only when the limits exist
        $this->assertStringContainsString("if (\$reset_username !== '' && DomainMOD\\SignInLimit::isAvailable(\$pdo) && !DomainMOD\\SignInLimit::endNameLock(\$pdo, \$reset_username)) {", $page);
    }

    // The lock email offers an administrator's Unlock only to accounts Unlock can end, never the primary administrator
    public function testTheLockEmailForThePrimaryAdministrator()
    {
        $page = self::source('_includes/email/send-two-factor-notice.inc.php');
        $branch = strpos($page, "\$notice_body = \$username === 'admin'");
        $this->assertNotFalse($branch);
        $sooner = strpos($page, 'an administrator can end the lock sooner', $branch);
        $this->assertNotFalse($sooner);
        // The primary administrator's text comes first and doesn't offer it
        $this->assertStringNotContainsString('end the lock sooner', substr($page, $branch, strpos($page, ': sprintf(', $branch) - $branch));
    }

    public function testUnlockIsItsOwnCheckedPost()
    {
        $page = self::source('admin/users/unlock.php');
        foreach (array('$system->authCheck();', "\$system->checkAdminUser(\$_SESSION['s_is_admin'] ?? 0);", '$csrf->checkPost(',
                     '$system->readOnlyCheck(', "\$_SERVER['REQUEST_METHOD'] != 'POST' || DEMO_INSTALLATION == true",
                     '$two_factor->adminUnlock(') as $needle) {
            $this->assertStringContainsString($needle, $page, $needle);
        }
        // On Edit User, Unlock comes after the Reset MFA form has closed, never inside it
        $edit = self::source('admin/users/edit.php');
        $reset_form_end = strpos($edit, "\$form->showSubmitButton(_('Reset MFA'), '', '') . '</form>';");
        $unlock = strpos($edit, "\$layout->postButton('unlock.php', _('Unlock')");
        $this->assertNotFalse($reset_form_end);
        $this->assertNotFalse($unlock);
        $this->assertLessThan($unlock, $reset_form_end);
        // adminUnlock() refuses the admin's own account and, for anyone else, the primary administrator
        $two_factor = self::source('classes/DomainMOD/TwoFactor.php');
        $unlock_method = substr($two_factor, strpos($two_factor, 'public function adminUnlock('), 3000);
        $this->assertStringContainsString("if ((int) \$admin_id === (int) \$user_id) return 'own';", $unlock_method);
        $this->assertStringContainsString("\$result = 'primary';", $unlock_method);
        $this->assertStringContainsString("\$history_op->event('user', (int) \$user_id, 'sign_in_unlocked', 'unlocked');", $unlock_method);
        $this->assertStringContainsString('SignInLimit::endNameLock(', $unlock_method);
    }

    // Pages that check the session record ended sessions, so they load the demo setting the log reads
    public function testTheNewPagesLoadTheDemoSetting()
    {
        foreach (array('admin/sign-in-log/index.php', 'admin/sign-in-log/list-data.php', 'admin/users/unlock.php',
                     'settings/security/index.php', 'logout.php') as $file) {
            $this->assertStringContainsString("require_once DIR_INC . '/config-demo.inc.php';", self::source($file), $file);
        }
    }

} //@formatter:on
