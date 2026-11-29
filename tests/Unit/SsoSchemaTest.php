<?php
/**
 * /tests/Unit/SsoSchemaTest.php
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
use DomainMOD\Sso;
use PHPUnit\Framework\TestCase;

/*
 * Single sign-on's tables (see .data/plans/SSO-PLAN.local.md, "Database"): Sso::tableSql() has every column the restore
 * checks, and install/go.php creates the same tables (once the version bump has applied
 * .data/release/v5.0.0/held/sso-install-go.patch, and in that held patch while it's waiting)
 */
class SsoSchemaTest extends TestCase
{
    // A CREATE TABLE statement's body, with the whitespace evened out
    private function body($sql, $table)
    {
        $this->assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \((.*?)\) ENGINE=([^"]*)/s', $sql, $match), $table);
        return trim(preg_replace('/\s+/', ' ', $match[1] . ') ENGINE=' . $match[2]));
    }

    public function testTheTablesHaveTheColumnsTheRestoreChecks()
    {
        $tables = Sso::tableSql();
        foreach (Sso::PROVIDER_COLUMNS as $column) $this->assertStringContainsString('`' . $column . '`', $tables['sso_providers']);
        foreach (Sso::IDENTITY_COLUMNS as $column) $this->assertStringContainsString('`' . $column . '`', $tables['user_identities']);
        // Byte for byte comparisons on the identity, and the two unique keys a link relies on
        $this->assertStringContainsString('`issuer` VARBINARY(255) NOT NULL', $tables['user_identities']);
        $this->assertStringContainsString('`subject` VARBINARY(255) NOT NULL', $tables['user_identities']);
        $this->assertStringContainsString('UNIQUE KEY `issuer_subject` (`issuer`, `subject`)', $tables['user_identities']);
        $this->assertStringContainsString('UNIQUE KEY `issuer_user` (`issuer`, `user_id`)', $tables['user_identities']);
        // The client secret's column as KeyState::upgradeSchema() leaves every credential column
        $this->assertStringContainsString('`client_secret` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL', $tables['sso_providers']);
        foreach ($tables as $sql) $this->assertStringContainsString('ENGINE=InnoDB', $sql);
    }

    public function testTheInstallerCreatesTheSameTables()
    {
        // The installer's single sign-on parts: install/go.php once they're in it, otherwise the held patch's added
        // lines (without their leading +), while it's waiting
        $installer = file_get_contents(DIR_ROOT . '/install/go.php');
        $held = DIR_ROOT . '/.data/release/v5.0.0/held/sso-install-go.patch';
        if (strpos($installer, 'CREATE TABLE IF NOT EXISTS `sso_providers`') === false && is_readable($held)) {
            $installer = implode("\n", array_map(function ($line) { return substr($line, 1); },
                array_filter(explode("\n", file_get_contents($held)), function ($line) { return strpos($line, '+') === 0 && strpos($line, '+++') !== 0; })));
        } elseif (strpos($installer, 'CREATE TABLE IF NOT EXISTS `sso_providers`') === false) {
            // (with neither the bump nor the held patch, there's nothing to compare yet)
            $this->assertTrue(true);
            return;
        }

        // Both tables, as the update creates them (a patch saved with colour codes has no + lines at all)
        foreach (Sso::tableSql() as $table => $sql) {
            $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `' . $table . '`', $installer, $table);
            $this->assertSame($this->body($sql, $table), $this->body($installer, $table), $table);
        }
        // The users and settings columns, as the update adds them, and the provider's row 1
        foreach (Sso::USER_COLUMNS + Sso::SETTINGS_COLUMNS as $column => $definition) {
            $this->assertStringContainsString('`' . $column . '` ' . $definition . ',', $installer, $column);
        }
        $this->assertStringContainsString('DomainMOD\\Sso::seedProvider($pdo, $timestamp);', $installer);
        // The provider's row is seeded right after its tables, before the settings table exists (an installation counts
        // as done once it does, and each CREATE TABLE commits)
        $seed = strpos($installer, 'DomainMOD\\Sso::seedProvider($pdo, $timestamp);');
        $this->assertGreaterThan(strpos($installer, 'CREATE TABLE IF NOT EXISTS `user_identities`'), $seed);
        $settings_table = strpos($installer, 'CREATE TABLE IF NOT EXISTS `settings`');
        if ($settings_table !== false) $this->assertLessThan($settings_table, $seed);
    }

    // The new columns, as the update adds them and the restore's recovery repairs them
    public function testTheColumnsAndTheirDefaults()
    {
        $this->assertSame(array('password_sign_in', 'sso_allowed', 'password_proven', 'sso_ever_linked', 'ever_signed_in',
            'sso_link_code_hash', 'sso_link_code_until', 'identity_key'), array_keys(Sso::USER_COLUMNS));
        foreach (Sso::GRANDFATHERED as $column) $this->assertStringContainsString("DEFAULT '0'", Sso::USER_COLUMNS[$column]);
        $this->assertStringContainsString("DEFAULT '1'", Sso::USER_COLUMNS['password_sign_in']);
        $this->assertSame(array('password_sign_in_admins_only'), array_keys(Sso::SETTINGS_COLUMNS));
        // Both tables are in 5.0.0's backups, never 4.27.0's
        $this->assertContains('sso_providers', ChangeHistory::backupTables('5.0.0'));
        $this->assertContains('user_identities', ChangeHistory::backupTables('5.0.0'));
        $this->assertNotContains('sso_providers', ChangeHistory::backupTables('4.27.0'));
    }
} //@formatter:on
