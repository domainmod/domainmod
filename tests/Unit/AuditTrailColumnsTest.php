<?php
/**
 * /tests/Unit/AuditTrailColumnsTest.php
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
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The audit trail's types and columns (AUDIT-TRAIL-PLAN.local.md): every column of each audited table is placed in
 * exactly one of FIELDS (compared and recorded), SECRET (Changed only), SNAPSHOT_FACTS (only in create and delete
 * snapshots), or NEVER, so a new column has to be placed. Every type is complete in every per-type list, and the keys
 * fit the history's columns.
 */
#[RunTestsInSeparateProcesses]
class AuditTrailColumnsTest extends TestCase
{
    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
        define('SOFTWARE_TITLE', 'DomainMOD');
    }

    /*
     * The columns of a table as install/go.php creates it. A table a release adds reaches install/go.php only at the
     * release's version bump, so until then it's read from the code that creates it on upgrade (subdomains, from
     * Subdomains::tableSql(), sso_providers, from Sso::tableSql(), and marketplaces, which install/go.php creates through
     * DomainInvesting::tableSql()).
     */
    private function installedColumns($table)
    {
        $install = file_get_contents(DIR_ROOT . '/install/go.php');
        if (!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \((.*?)\) ENGINE/s', $install, $match)) {
            $pending = array('subdomains' => \DomainMOD\Subdomains::tableSql(),
                'sso_providers' => \DomainMOD\Sso::tableSql()['sso_providers'],
                'marketplaces' => \DomainMOD\DomainInvesting::tableSql('marketplaces'));
            $this->assertArrayHasKey($table, $pending, $table . ' is in neither install/go.php nor the pending tables');
            $this->assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \((.*?)\) ENGINE/s', $pending[$table], $match), $table);
        }
        preg_match_all('/^\s+`([a-z0-9_]+)`/m', $match[1], $columns);
        return $columns[1];
    }

    /*
     * Whether a column that install/go.php doesn't have yet is one a pending update adds (it reaches install/go.php at the
     * release's version bump): the code outside the Change History that uses it names it as a quoted column, such as
     * RefreshSuggestion::COLUMN
     */
    private function pendingColumn($column)
    {
        foreach (glob(DIR_ROOT . '/classes/DomainMOD/*.php') as $file) {
            if (strpos(basename($file), 'ChangeHistory') === 0) continue;
            $source = file_get_contents($file);
            if (strpos($source, "'" . $column . "'") !== false || strpos($source, '`' . $column . '`') !== false) return true;
        }
        return false;
    }

    public function testEveryColumnOfEachAuditedTableIsPlacedExactlyOnce()
    {
        foreach (ChangeHistory::ITEM_TYPES as $type => $info) {
            // The item types recorded before 5.0.0 keep their own rules (see ChangeHistoryCompareTest), and the system
            // item has no table
            if (in_array($type, array('domain', 'ssl', 'hosting', 'watch', 'system'), true)) continue;
            $placed = array_merge(array_keys(ChangeHistory::FIELDS[$type]), ChangeHistory::SECRET[$type] ?? array(),
                ChangeHistory::SNAPSHOT_FACTS[$type], ChangeHistory::NEVER[$type]);
            $this->assertSame(array_unique($placed), $placed, $type . ': a column placed twice');
            $columns = $this->installedColumns($info['table']);
            // Every installed column is placed, and a placed column install/go.php doesn't have yet is one a pending
            // update adds (so the check holds before and after the version bump)
            $this->assertSame(array(), array_values(array_diff($columns, $placed)), $type . ': columns not placed');
            foreach (array_diff($placed, $columns) as $extra) {
                $this->assertTrue($this->pendingColumn($extra), $type . ': ' . $extra . ' is placed but not a column');
            }
        }
    }

    // The custom field display columns user_settings gains at run time are recorded by field, not as columns
    public function testTheRuntimeDisplayColumnsAreRecordedByField()
    {
        foreach (array('dispcdf_', 'dispcsf_', 'dispchf_') as $prefix) {
            foreach (array_keys(ChangeHistory::FIELDS['user_set']) as $column) $this->assertStringStartsNotWith($prefix, $column);
        }
        $this->assertSame('cf_display:', ChangeHistory::DISPLAY_FIELD_PREFIX);
    }

    public function testEveryTypeIsInEveryPerTypeList()
    {
        foreach (array_keys(ChangeHistory::ITEM_TYPES) as $type) {
            $this->assertArrayHasKey($type, ChangeHistory::FIELDS, $type);
            $this->assertArrayHasKey($type, ChangeHistory::FOLLOWS_ACCOUNT, $type);
            $this->assertArrayHasKey($type, ChangeHistory::SNAPSHOT_FACTS, $type);
            // A type's key fits change_history.item_type (VARCHAR(10))
            $this->assertLessThanOrEqual(10, strlen($type), $type);
            $this->assertNotSame('', ChangeHistoryListColumns::typeName($type), $type);
        }
        // Only the item types whose account_id is a reference follow one
        foreach (ChangeHistory::FOLLOWS_ACCOUNT as $type => $follows) {
            if (!in_array($type, array('domain', 'ssl', 'hosting'), true)) $this->assertSame(array(), $follows, $type);
        }
        // Each type is in exactly one group of the Item Type menu
        $grouped = array_merge(...array_values(ChangeHistory::TYPE_GROUPS));
        sort($grouped);
        $types = array_keys(ChangeHistory::ITEM_TYPES);
        sort($types);
        $this->assertSame($types, $grouped);
        foreach (array_keys(ChangeHistory::TYPE_GROUPS) as $group) {
            $this->assertArrayHasKey($group, ChangeHistoryListColumns::typeGroupNames());
        }
    }

    // Every recorded field, secret, and event has a label, and every field code fits change_history.field (VARCHAR(64))
    public function testEveryFieldHasALabel()
    {
        foreach (array_keys(ChangeHistory::ITEM_TYPES) as $type) {
            if (in_array($type, array('domain', 'ssl', 'hosting', 'watch', 'subdomain'), true)) continue;
            $names = ChangeHistoryListColumns::fieldNames($type);
            $fields = array_merge(array_keys(ChangeHistory::FIELDS[$type]), ChangeHistory::SECRET[$type] ?? array(),
                ChangeHistory::EVENT_FIELDS[$type] ?? array());
            foreach ($fields as $field) {
                $this->assertArrayHasKey($field, $names, $type . ' ' . $field);
                $this->assertLessThanOrEqual(64, strlen($field));
            }
        }
        $this->assertArrayHasKey('db_version', ChangeHistoryListColumns::fieldNames('setting'));
        $this->assertArrayHasKey('domains', ChangeHistoryListColumns::fieldNames('segment'));
    }

    // Secrets are Changed only, an account's notes among them, and nothing secret is ever a compared field
    public function testSecretsAreChangedOnly()
    {
        $this->assertSame(array('password', 'api_key', 'api_secret', 'api_app_name', 'reseller_id', 'notes'), ChangeHistory::SECRET['reg_acct']);
        $this->assertSame(array('password', 'reseller_id', 'notes'), ChangeHistory::SECRET['ssl_acct']);
        $this->assertSame(array('reseller_id', 'notes'), ChangeHistory::SECRET['host_acct']);
        $this->assertSame(array('smtp_password'), ChangeHistory::SECRET['setting']);
        foreach (ChangeHistory::SECRET as $type => $secrets) {
            foreach ($secrets as $secret) {
                $this->assertArrayNotHasKey($secret, ChangeHistory::FIELDS[$type], $type . ' ' . $secret);
                $this->assertSame('secret', ChangeHistory::fields($type)[$secret]);
            }
        }
        // A user's password and two-factor columns are never read: their changes are the derived events
        foreach (array('password', 'new_password', 'two_factor_secret', 'two_factor_stamp', 'two_factor_codes_confirmed',
                     'two_factor_enabled_time') as $column) {
            $this->assertContains($column, ChangeHistory::NEVER['user'], $column);
        }
        // Usernames and email addresses are recorded with their values (Greg's choice 6)
        foreach (array('reg_acct', 'ssl_acct', 'host_acct', 'user') as $type) {
            $this->assertSame('text', ChangeHistory::FIELDS[$type]['username'], $type);
            $this->assertSame('text', ChangeHistory::FIELDS[$type]['email_address'], $type);
        }
        // The database version is recorded only by Upgrade::database()'s derived field
        $this->assertContains('db_version', ChangeHistory::NEVER['setting']);
        $this->assertContains('db_version', ChangeHistory::EXTRA_FIELDS);
    }

    // The administrator-only types (Greg's choice 1), and the custom field definitions, edited only by administrators
    public function testTheAdministratorOnlyTypes()
    {
        $this->assertSame(array('dom_field', 'ssl_field', 'host_field', 'setting', 'sso', 'user', 'user_set', 'task', 'system'),
            ChangeHistory::ADMIN_TYPES);
        foreach (ChangeHistory::TYPE_GROUPS['items'] as $type) $this->assertNotContains($type, ChangeHistory::ADMIN_TYPES);
        foreach (ChangeHistory::TYPE_GROUPS['assets'] as $type) $this->assertNotContains($type, ChangeHistory::ADMIN_TYPES);
        $this->assertNotContains('segment', ChangeHistory::ADMIN_TYPES);
    }

    // The fee kinds: a fee's own amounts compare with their own currency, and no recorded fee field is fee_fixed
    public function testAFeesAmountsUseTheMoneyKind()
    {
        foreach (array('dom_fee', 'ssl_fee', 'host_fee') as $type) {
            $this->assertSame('money', ChangeHistory::FIELDS[$type]['initial_fee']);
            $this->assertSame('id', ChangeHistory::FIELDS[$type]['currency_id']);
            $this->assertContains('fee_fixed', ChangeHistory::NEVER[$type]);
        }
        $this->assertSame('10.50', ChangeHistory::normalize('money', '10.5'));
    }

    /*
     * An event and a secret have only a To side in the export, as on the page, so a clear's scope (a cutoff such as
     * 2026-11-01) never reads as a count in its From column. The export's Item is the page's, and its Snapshot Details
     * use the translated label format.
     */
    public function testTheExportReadsAsThePageDoes()
    {
        $this->assertSame('2,026 changes', ChangeHistoryListColumns::eventText('history_clear', '2026-11-01 08:00:00'));
        $source = file_get_contents(DIR_ROOT . '/history/index.php');
        $this->assertStringContainsString("if (array_intersect(array('event', 'secret'), explode(',', (string) \$row->detail))) \$from = '';", $source);
        $this->assertStringContainsString('$cell($list_columns->itemText($row)),', $source);
        $this->assertStringContainsString("\$snapshot_lines[] = sprintf(_('%1\$s: %2\$s'),", $source);
        $this->assertStringContainsString("if (\$state['field_invalid']) {", $source);

        $columns = new ChangeHistoryListColumns(array('s_default_timezone' => 'UTC'));
        $row = (object) array('item_type' => 'system', 'item_name' => '');
        $this->assertSame('Administration', $columns->itemText($row));
        $row = (object) array('item_type' => 'owner', 'item_name' => 'Example Owner');
        $this->assertSame('Example Owner', $columns->itemText($row));
    }

    // A segment's snapshot says how many domains it had, beside its first ones, so a deleted segment's size isn't lost
    public function testASegmentSnapshotKeepsItsDomainCount()
    {
        $columns = new ChangeHistoryListColumns(array('s_default_timezone' => 'UTC'));
        $text = $columns->segmentSnapshotText(array('v' => "a.com\nb.com", 'd' => '80'));
        $this->assertSame("80 domains\na.com\nb.com\nand 78 more", $text);
        $this->assertSame("1 domain\na.com", $columns->segmentSnapshotText(array('v' => 'a.com', 'd' => '1')));
        $lines = $columns->snapshotLines((object) array('item_type' => 'segment', 'change_type' => 'delete',
            'snapshot' => json_encode(array('domains' => array('v' => "a.com\nb.com", 'd' => '80')))));
        $this->assertSame("80 domains\na.com\nb.com\nand 78 more", $lines[0][1]);
        // isolated left to right, as its change rows are
        $this->assertTrue($lines[0][2]);
    }

} //@formatter:on
