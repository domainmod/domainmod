<?php
/**
 * /tests/Unit/SignInLogWriteSitesTest.php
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
 * Where the Sign-in Log is written, checked in each page's source with comments removed: every site records its events,
 * no record() call is given a password, code, token, or secret, logout.php writes only after its response, and the
 * code step's Cancel is a POST.
 */
class SignInLogWriteSitesTest extends TestCase
{
    protected static function code($file)
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        $code = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            $code .= $token->is(array(T_COMMENT, T_DOC_COMMENT)) ? ' ' : $token->text;
        }
        return $code;
    }

    public function testEverySiteRecordsItsEvents()
    {
        $sites = array(
            'index.php' => array("'sign_in'", "'not_finished'", "'locked'", "'wrong_password'", "'inactive'", "'unknown_user'"),
            'two-factor.php' => array("'mfa_wrong'", "'mfa_locked'", "'mfa_too_many'", "'mfa_still_locked'", "'expired'", "'not_finished'"),
            'sso/start.php' => array("'sso_start_' . \$refusal", "\$record_refusal('https')", "\$record_refusal('host')",
                "\$record_refusal('stale')", "\$record_refusal('session')", "\$record_refusal('begin')"),
            'sso/callback.php' => array("'sso_' . \$reason", "'sso_linked'", "'sso_email'", "'sso_created'"),
            'reset.php' => array("'used'"),
            'logout.php' => array("'sign_out'", "'mfa_cancelled'"),
            'classes/DomainMOD/System.php' => array('SignInLog::sessionEnded('),
            'settings/security/index.php' => array('DomainMOD\\SignInLog::sessionEnded($pdo);'));
        foreach ($sites as $file => $needles) {
            $code = self::code($file);
            foreach ($needles as $needle) $this->assertStringContainsString($needle, $code, $file . ': ' . $needle);
        }
    }

    public function testNoRecordCallIsGivenASecret()
    {
        foreach (array('index.php', 'two-factor.php', 'sso/start.php', 'sso/callback.php', 'reset.php', 'logout.php') as $file) {
            preg_match_all('/SignInLog::record\((.*?)\);/s', self::code($file), $calls);
            $this->assertNotEmpty($calls[1], $file);
            foreach ($calls[1] as $arguments) {
                foreach (array('$new_password', '$code', '$_POST', 'token', 'secret') as $forbidden) {
                    $this->assertStringNotContainsString($forbidden, $arguments, $file . ': ' . $arguments);
                }
            }
        }
    }

    // A refused single sign-on is recorded only for a sign-in with a pending entry, so a link is never a failed sign-in
    public function testSingleSignOnRecordsOnlySignIns()
    {
        $callback = self::code('sso/callback.php');
        $this->assertStringContainsString("\$log_refusals = is_array(\$pending) && \$purpose === 'sign_in';", $callback);
        $start = self::code('sso/start.php');
        $this->assertStringContainsString("\$log_refusals = \$purpose === 'sign_in' && (\$_SESSION['s_is_logged_in'] ?? 0) != 1;", $start);
        // The callback passes on the account SsoIdentity::signIn() found
        $this->assertStringContainsString("\$result['user_id'] ?? 0, \$result['username'] ?? ''", $callback);
        // A group refusal keeps the account the identity found
        $identity = self::code('classes/DomainMOD/SsoIdentity.php');
        $groups = strpos($identity, "if (\$role === 'bad' || \$role === 'none') {");
        $this->assertNotFalse($groups);
        $found = strpos($identity, "if (\$plan['user_id'] > 0) \$failed_user = \$this->lockUser(\$plan['user_id']) ?: null;", $groups);
        $this->assertNotFalse($found);
        $this->assertLessThan(strpos($identity, "return \$failed('groups_' . \$role, \$no_access);", $groups), $found);
    }

    // logout.php loads the demo setting and writes its row only after the session is destroyed and the response sent
    public function testLogoutWritesAfterItsResponse()
    {
        $code = self::code('logout.php');
        $this->assertStringContainsString("require_once DIR_INC . '/config-demo.inc.php';", $code);
        $destroy = strpos($code, 'session_destroy();');
        $write = strpos($code, 'DomainMOD\\SignInLog::record(');
        $this->assertNotFalse($destroy);
        $this->assertNotFalse($write);
        $this->assertLessThan($write, $destroy);
        // The response is finished (flushed and, under PHP-FPM, ended) before the write
        $finish = strpos($code, "if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();");
        $this->assertNotFalse($finish);
        $this->assertLessThan($write, $finish);
        $this->assertStringContainsString('domainmod_restore_lock_file_only(', $code);
        $this->assertStringNotContainsString('new DomainMOD\\Log(', $code);
    }

    // The code step's Cancel is a POST with the session's token, and two-factor.php records mfa_locked before it redirects
    public function testTheCodeStepsCancelIsAPost()
    {
        $page = self::code('two-factor.php');
        $this->assertStringContainsString("\$layout->postButton('logout.php', _('Cancel'),", $page);
        $this->assertStringContainsString("array('cancel' => '1')", $page);
        $locked = strpos($page, "'mfa_locked'");
        $this->assertNotFalse($locked);
        $this->assertNotFalse(strpos($page, 'redirectThenNotice(', $locked));
    }

} //@formatter:on
