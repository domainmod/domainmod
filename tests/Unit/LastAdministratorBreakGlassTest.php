<?php
/**
 * /tests/Unit/LastAdministratorBreakGlassTest.php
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
use DomainMOD\Sso;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Tests\Support\SsoFixtures;
use PHPUnit\Framework\TestCase;

/*
 * The last administrator from 5.0.0 (see .data/plans/SSO-PLAN.local.md, "Break-glass" and "Tests"): wherever the users
 * table has the password_sign_in and password_proven columns, only administrators who sign in with a password and have
 * done so count, so a broken provider never locks everyone out. Without the columns, the old rule is unchanged.
 */
class LastAdministratorBreakGlassTest extends TestCase
{
    protected function setUp(): void
    {
        Sso::forgetAvailability();
    }

    protected function tearDown(): void
    {
        Sso::forgetAvailability();
    }

    /*
     * A database whose locking read finds $qualifying, and whose users have the break-glass flags in $flags (user id =>
     * array(password_sign_in, password_proven)). With $columns false, the users table has neither column.
     */
    protected function db(array $qualifying, array $flags = array(), $columns = true)
    {
        $schema = array();
        if ($columns) {
            foreach (SsoFixtures::schemaRows() as $row) {
                $schema[] = array('TABLE_NAME' => $row[0], 'COLUMN_NAME' => $row[1], 'COLUMN_DEFAULT' => $row[2]);
            }
        }
        return new RecordingPdo(array(
            'INFORMATION_SCHEMA.COLUMNS' => array($schema),
            'ORDER BY id' => array(array_map(function ($id) { return array('id' => $id); }, $qualifying)),
            'FROM users WHERE id = :user_id' => function ($sql, $params) use ($flags) {
                $user_flags = $flags[(int) $params['user_id']] ?? array(0, 0);
                $column = strpos($sql, '`password_sign_in`') !== false ? 0 : 1;
                return array(array('value' => $user_flags[$column]));
            }));
    }

    public function testTheLockingReadCountsOnlyPasswordAdministrators()
    {
        $pdo = $this->db(array(1));
        LastAdministrator::keepsOne($pdo, 1, 1, 0, 1);

        $sql = preg_replace('/\s+/', ' ', $pdo->statementsWith('ORDER BY id')[0]['sql']);
        $this->assertStringContainsString("WHERE admin = '1' AND `read_only` = '0' AND active = '1' AND password_sign_in = '1' AND password_proven = '1' ORDER BY id FOR UPDATE", $sql);
    }

    public function testWithoutTheColumnsTheOldRuleIsUnchanged()
    {
        $pdo = $this->db(array(1), array(), false);
        $this->assertFalse(LastAdministrator::hasBreakGlassColumns($pdo));

        $this->assertTrue(LastAdministrator::keepsOne($pdo, 1, 1, 0, 1));
        $this->assertStringNotContainsString('password_sign_in', $pdo->statementsWith('ORDER BY id')[0]['sql']);
        // A user made an administrator counts, with no flags read
        Sso::forgetAvailability();
        $pdo = $this->db(array(), array(), false);
        $this->assertTrue(LastAdministrator::keepsOne($pdo, 2, 1, 0, 1));
        $this->assertSame(array(), $pdo->statementsWith('FROM users WHERE id = :user_id'));
    }

    public function testTurningPasswordSignInOffForTheLastOneIsRefused()
    {
        $this->assertFalse(LastAdministrator::keepsOne($this->db(array(1)), 1, 1, 0, 1, 0));
        // With another password administrator left, it's fine
        $this->assertTrue(LastAdministrator::keepsOne($this->db(array(1, 2)), 1, 1, 0, 1, 0));
    }

    public function testTheLastOneUnchangedIsKept()
    {
        $this->assertTrue(LastAdministrator::keepsOne($this->db(array(1)), 1, 1, 0, 1));
        $this->assertTrue(LastAdministrator::keepsOne($this->db(array(1)), 1, 1, 0, 1, 1, 1));
    }

    public function testAnAdministratorWhoHasNeverSignedInWithAPasswordDoesntCount()
    {
        // User 2 is made an administrator, with password sign-in on but never used (such as one just added)
        $this->assertFalse(LastAdministrator::keepsOne($this->db(array(), array(2 => array(1, 0))), 2, 1, 0, 1));
        // Or set from groups, without password sign-in
        $this->assertFalse(LastAdministrator::keepsOne($this->db(array(), array(2 => array(0, 1))), 2, 1, 0, 1));
        // One with both counts
        $this->assertTrue(LastAdministrator::keepsOne($this->db(array(), array(2 => array(1, 1))), 2, 1, 0, 1));
        // The save's own values win over what's stored
        $this->assertTrue(LastAdministrator::keepsOne($this->db(array(), array(2 => array(0, 1))), 2, 1, 0, 1, 1));
        $this->assertFalse(LastAdministrator::keepsOne($this->db(array(), array(2 => array(1, 1))), 2, 1, 0, 1, null, 0));
    }

    public function testDemotingTheLastPasswordAdministratorIsRefused()
    {
        $this->assertFalse(LastAdministrator::keepsOne($this->db(array(1)), 1, 1, 1, 1));
        $this->assertFalse(LastAdministrator::keepsOne($this->db(array(1)), 1, 0, 0, 1));
        $this->assertFalse(LastAdministrator::keepsOne($this->db(array(1)), 1, 0, 0, 0));
        // Changing another user leaves them counted
        $this->assertTrue(LastAdministrator::keepsOne($this->db(array(1)), 3, 0, 1, 1, 0, 0));
    }

    public function testKeepsOneOfDecidesOnTheMergedState()
    {
        $pdo = $this->db(array());
        $this->assertTrue(LastAdministrator::keepsOneOf($pdo, array(1), 1, 1, 0, 1));
        $this->assertFalse(LastAdministrator::keepsOneOf($pdo, array(1), 1, 1, 0, 1, 0));
        $this->assertFalse(LastAdministrator::keepsOneOf($pdo, array(1), 1, 1, 0, 1, 1, 0));
        $this->assertTrue(LastAdministrator::keepsOneOf($pdo, array(1, 4), 1, 0, 0, 1));
        // The ids aren't read again
        $this->assertSame(array(), $pdo->statementsWith('ORDER BY id'));
    }

    public function testTheMessagesSayWhichRuleApplies()
    {
        $with = $this->db(array());
        $this->assertStringContainsString('signs in with a password', LastAdministrator::editMessage($with));
        $this->assertStringContainsString('signs in with a password', LastAdministrator::deleteMessage($with));
        $this->assertStringContainsString("wasn't saved", LastAdministrator::editMessage($with));
        $this->assertStringContainsString("wasn't deleted", LastAdministrator::deleteMessage($with));

        Sso::forgetAvailability();
        $without = $this->db(array(), array(), false);
        $this->assertSame("At least one active administrator who isn't read-only is needed, so this change wasn't saved.", LastAdministrator::editMessage($without));
        $this->assertSame("At least one active administrator who isn't read-only is needed, so this user wasn't deleted.", LastAdministrator::deleteMessage($without));
        $this->assertSame("At least one active administrator who isn't read-only is needed, so this change wasn't saved.", LastAdministrator::editMessage());
        $this->assertSame("At least one active administrator who isn't read-only is needed, so this user wasn't deleted.", LastAdministrator::deleteMessage());
    }

    public function testAnUnreadableSchemaCountsAsNoColumns()
    {
        $pdo = new RecordingPdo(array('INFORMATION_SCHEMA' => new \PDOException('gone')));
        $this->assertFalse(LastAdministrator::hasBreakGlassColumns($pdo));
    }

} //@formatter:on
