<?php
/**
 * /tests/Unit/SsoLinkCodeTest.php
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

use DomainMOD\Sso;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Make Link Code on Edit User (admin/users/edit.php) is offered, and works, only while the code's address could be shown
 * and used: a provider with an issuer is saved, and the Full DomainMOD URL allows single sign-on (see
 * Sso::linkCodeProblem()). 5.0.0's first build offered it with no provider or an http:// Full URL, showed nothing, and
 * still logged "Link code made" in the Change History.
 */
#[RunTestsInSeparateProcesses]
class SsoLinkCodeTest extends TestCase
{
    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
        $GLOBALS['force_https'] = 1;
    }

    private function page()
    {
        return file_get_contents(dirname(__DIR__, 2) . '/admin/users/edit.php');
    }

    public function testACodeNeedsASavedProvider()
    {
        $settings = array('full_url' => 'https://dm.example.com/dm');
        $this->assertSame('provider', Sso::linkCodeProblem($settings, false));
        $this->assertSame('provider', Sso::linkCodeProblem($settings, array('issuer' => '', 'active' => 0)));
        $this->assertSame('provider', Sso::linkCodeProblem($settings, array('issuer' => '  ', 'active' => 1)));
        // A saved provider that isn't on yet is enough, so codes can be handed out first
        $this->assertSame('', Sso::linkCodeProblem($settings, array('issuer' => 'https://sso.example.com', 'active' => 0)));
    }

    public function testACodeNeedsAnHttpsFullUrl()
    {
        $provider = array('issuer' => 'https://sso.example.com', 'active' => 1);
        $this->assertSame('https', Sso::linkCodeProblem(array('full_url' => 'http://dm.example.com/dm'), $provider));
        $this->assertSame('https', Sso::linkCodeProblem(false, $provider));
        $GLOBALS['force_https'] = 0;
        $this->assertSame('https', Sso::linkCodeProblem(array('full_url' => 'https://dm.example.com/dm'), $provider));
    }

    public function testEachProblemHasItsOwnMessage()
    {
        $this->assertStringContainsString('Administration -> Single Sign-On', Sso::linkCodeProblemMessage('provider'));
        $this->assertStringContainsString('https://', Sso::linkCodeProblemMessage('https'));
    }

    // The POST refuses before the code is saved or logged, so a refusal leaves no "Link code made" row
    public function testTheSaveRefusesBeforeAnythingIsWritten()
    {
        $page = $this->page();
        $check = strpos($page, '$link_code_problem = DomainMOD\Sso::linkCodeProblem($sso_settings, $sso_provider);');
        $this->assertNotFalse($check);
        $refusal = strpos($page, 'if ($link_code_problem !== \'\') throw new DomainMOD\LastAdministratorException(DomainMOD\Sso::linkCodeProblemMessage($link_code_problem));', $check);
        $this->assertNotFalse($refusal);
        // The refusal comes straight after the check and before the code is saved, logged, or committed
        $this->assertLessThan(200, $refusal - $check);
        $this->assertGreaterThan($refusal, strpos($page, 'SET sso_link_code_hash = :code_hash', $check));
        $this->assertGreaterThan($refusal, strpos($page, "\$history_op->event('user', \$uid, 'sso_link_code', 'made');", $check));
        $this->assertGreaterThan($refusal, strpos($page, '$pdo->commit();', $check));
    }

    // The button shows only when there's no problem, and the reason shows in its place
    public function testTheButtonIsOfferedOnlyWhenACodeCouldBeUsed()
    {
        $page = $this->page();
        // By the saved account, as the POST checks it
        $this->assertStringContainsString("\$link_code_offered = !\$sso_link && \$link_code_user && (int) \$link_code_user->active === 1 && (int) \$link_code_user->sso_allowed === 1", $page);
        $this->assertStringContainsString("SELECT active, sso_allowed\n        FROM users\n        WHERE id = :user_id", $page);
        $this->assertStringContainsString("} elseif (\$link_code_offered && \$link_code_problem === '') {", $page);
        $this->assertStringContainsString('DomainMOD\Sso::linkCodeProblem(DomainMOD\Sso::settings($pdo), $sso_provider_row)', $page);
        $this->assertStringContainsString('htmlspecialchars(DomainMOD\Sso::linkCodeProblemMessage($link_code_problem), ENT_QUOTES, \'UTF-8\')', $page);
    }
}
