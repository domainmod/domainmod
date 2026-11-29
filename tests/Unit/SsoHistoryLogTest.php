<?php
/**
 * /tests/Unit/SsoHistoryLogTest.php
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
use DomainMOD\ChangeHistoryListColumns;
use DomainMOD\Log;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Single sign-on in Change History and the Debug Log (see .data/plans/SSO-PLAN.local.md, "Tests", "Change History",
 * and "Sessions and passwords"): the Single Sign-On item type, its page, the three link events with their fixed value
 * codes, the sso source, and the callback and link pages logged without their query. Each test runs in its own
 * process, since it defines WEB_ROOT and SOFTWARE_TITLE.
 */
#[RunTestsInSeparateProcesses]
class SsoHistoryLogTest extends TestCase
{
    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
        define('SOFTWARE_TITLE', 'DomainMOD');
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_URI'], $_SERVER['SCRIPT_NAME']);
    }

    private function row(array $values)
    {
        return (object) array_merge(array('id' => 10, 'operation_id' => 3, 'item_type' => 'sso', 'item_id' => 1,
            'item_name' => '', 'change_type' => 'update', 'field' => 'issuer', 'old_value' => '', 'new_value' => '',
            'old_display' => '', 'new_display' => '', 'snapshot' => '', 'via' => '', 'detail' => '', 'source' => 'admin',
            'user_id' => 1, 'changed_time' => '2026-11-20 03:00:00', 'op_username' => 'admin', 'op_note' => '',
            'op_note_code' => '', 'op_action' => '', 'last_delete_id' => null), $values);
    }

    public function testTheSingleSignOnTypeAndPage()
    {
        $this->assertSame('Single Sign-On', ChangeHistoryListColumns::typeName('sso'));
        $this->assertSame('/dm/admin/sso/', ChangeHistoryListColumns::itemUrl($this->row(array())));
        $this->assertContains('sso', ChangeHistory::ADMIN_TYPES);
    }

    public function testTheLinkEventsHaveFixedValueCodes()
    {
        foreach (array('sso_linked', 'sso_unlinked', 'sso_link_code') as $field) {
            $this->assertSame('Linked', ChangeHistoryListColumns::eventText($field, 'linked'), $field);
            $this->assertSame('Unlinked', ChangeHistoryListColumns::eventText($field, 'unlinked'), $field);
            $this->assertSame('Link code made', ChangeHistoryListColumns::eventText($field, 'made'), $field);
            // Anything else (such as a subject or a code) is never shown
            $this->assertSame('', ChangeHistoryListColumns::eventText($field, 'user-123'), $field);
        }
    }

    public function testTheSsoSource()
    {
        $this->assertSame('sso', ChangeHistory::SOURCE_SSO);
        $this->assertSame('Single Sign-On', ChangeHistoryListColumns::sourceName('sso'));
        $this->assertSame('Administration', ChangeHistoryListColumns::sourceName('admin'));
        $this->assertSame('Account', ChangeHistoryListColumns::sourceName('account'));
    }

    public static function ssoPages()
    {
        return array(
            'the callback' => array('/dm/sso/callback.php', '/dm/sso/callback.php?code=the-code&state=the-state&iss=https%3A%2F%2Fidp'),
            'the link page' => array('/dm/sso/link.php', '/dm/sso/link.php?code=a-link-code'),
            'at the root' => array('/sso/callback.php', '/sso/callback.php?error=access_denied&error_description=secret'),
        );
    }

    public function testTheCallbackAndLinkPagesAreLoggedWithoutTheirQuery()
    {
        foreach (self::ssoPages() as $name => list($script, $uri)) {
            $_SERVER['SCRIPT_NAME'] = $script;
            $_SERVER['REQUEST_URI'] = $uri;
            $this->assertSame($script, (new Log('test'))->url, $name);
        }
    }

    public function testOtherPagesKeepTheirQuery()
    {
        $_SERVER['SCRIPT_NAME'] = '/dm/sso/start.php';
        $_SERVER['REQUEST_URI'] = '/dm/sso/start.php?purpose=sign_in';
        $this->assertSame('/dm/sso/start.php?purpose=sign_in', (new Log('test'))->url);

        $_SERVER['SCRIPT_NAME'] = '/dm/domains/index.php';
        $_SERVER['REQUEST_URI'] = '/dm/domains/index.php?code=x';
        $this->assertSame('/dm/domains/index.php?code=x', (new Log('test'))->url);
    }

    public function testIsSsoPage()
    {
        $this->assertTrue(Log::isSsoPage('/sso/callback.php'));
        $this->assertTrue(Log::isSsoPage('/dm/sso/link.php'));
        $this->assertFalse(Log::isSsoPage('/sso/start.php'));
        $this->assertFalse(Log::isSsoPage('/sso/callback.php.bak'));
        $this->assertFalse(Log::isSsoPage('/xsso/callback.php'));
    }

} //@formatter:on
