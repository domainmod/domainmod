<?php
/**
 * /tests/Unit/ChangeHistorySsoSwitchesTest.php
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

use DomainMOD\ChangeHistoryFieldNames;
use DomainMOD\ChangeHistoryListColumns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Single sign-on's switches in the Change History read as Yes and No, like Read-Only and Admin Privileges: a user's
 * Single Sign-On Allowed and Password Sign-In, and the Single Sign-On page's switches, with System Settings' Password
 * Sign-In by its choices. 5.0.0's first build showed them as 1 and 0.
 */
#[RunTestsInSeparateProcesses]
class ChangeHistorySsoSwitchesTest extends TestCase
{
    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
        define('SOFTWARE_TITLE', 'DomainMOD');
    }

    public static function switches()
    {
        return array(
            array('user', 'sso_allowed'), array('user', 'password_sign_in'), array('user', 'active'), array('user', 'read_only'),
            array('sso', 'active'), array('sso', 'link_by_email'), array('sso', 'create_users'), array('sso', 'group_roles'),
            array('sso', 'require_mfa'), array('sso', 'provider_logout'),
        );
    }

    #[DataProvider('switches')]
    public function testASwitchReadsAsYesOrNo($type, $field)
    {
        $columns = new ChangeHistoryListColumns(array('s_default_timezone' => 'UTC'));
        $this->assertSame('Yes', $columns->valueText($type, $field, '1', ''));
        $this->assertSame('No', $columns->valueText($type, $field, '0', ''));
    }

    public function testPasswordSignInInSystemSettingsReadsAsItsChoices()
    {
        $columns = new ChangeHistoryListColumns(array('s_default_timezone' => 'UTC'));
        $this->assertSame('Administrators Only', $columns->valueText('setting', 'password_sign_in_admins_only', '1', ''));
        $this->assertSame('Everyone', $columns->valueText('setting', 'password_sign_in_admins_only', '0', ''));
    }

    // A number that isn't a switch is still shown as it is
    public function testTheSessionLengthIsStillANumber()
    {
        $columns = new ChangeHistoryListColumns(array('s_default_timezone' => 'UTC'));
        $this->assertSame('8', $columns->valueText('sso', 'session_hours', '8', ''));
    }

    // The fields are named after Edit User's switches, question mark included (Greg's choice, 2026-11-29)
    public function testTheFieldsAreNamedAfterTheSwitches()
    {
        $this->assertSame('Single Sign-On Allowed?', ChangeHistoryFieldNames::forType('user')['sso_allowed']);
        $this->assertSame('Password Sign-In?', ChangeHistoryFieldNames::forType('user')['password_sign_in']);
        $page = file_get_contents(dirname(__DIR__, 2) . '/admin/users/edit.php');
        $this->assertStringContainsString("showSwitch(_('Single Sign-On Allowed') . '?',", $page);
        $this->assertStringContainsString("showSwitch(_('Password Sign-In') . '?',", $page);
    }
}
