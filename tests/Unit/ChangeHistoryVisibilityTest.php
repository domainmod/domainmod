<?php
/**
 * /tests/Unit/ChangeHistoryVisibilityTest.php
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
use DomainMOD\ChangeHistoryList;
use DomainMOD\ChangeHistoryListColumns;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Who sees what in the Change History (AUDIT-TRAIL-PLAN.local.md, Greg's choice 1): settings, user, task,
 * administration, and custom field definition rows only for administrators, by the live role, in every query that
 * reads the history, the filters checked against every type, and how the new rows read
 */
#[RunTestsInSeparateProcesses]
class ChangeHistoryVisibilityTest extends TestCase
{
    const HIDDEN = " AND ch.item_type NOT IN ('dom_field', 'ssl_field', 'host_field', 'setting', 'sso', 'user', 'user_set', 'task', 'system')";

    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
        define('SOFTWARE_TITLE', 'DomainMOD');
    }

    private function row(array $values)
    {
        return (object) array_merge(array('id' => 10, 'operation_id' => 3, 'item_type' => 'domain', 'item_id' => 5,
            'item_name' => 'example.com', 'change_type' => 'update', 'field' => 'function', 'old_value' => '',
            'new_value' => '', 'old_display' => '', 'new_display' => '', 'snapshot' => '', 'via' => '', 'detail' => '',
            'source' => 'user', 'user_id' => 1, 'changed_time' => '2026-11-20 03:00:00', 'op_username' => 'admin',
            'op_note' => '', 'op_note_code' => '', 'op_action' => '', 'last_delete_id' => null, 'set_user_id' => null), $values);
    }

    public function testEveryFilterHidesTheAdministratorOnlyTypesFromEveryoneElse()
    {
        $state = ChangeHistoryList::normalizeState(array('range' => 'all'));
        $this->assertSame(self::HIDDEN, (new ChangeHistoryList(new RecordingPdo(), 1))->filterParts($state, '', '')['sql']);
        $this->assertSame(self::HIDDEN, (new ChangeHistoryList(new RecordingPdo(), 1, false))->filterParts($state, '', '')['sql']);
        $this->assertSame('', (new ChangeHistoryList(new RecordingPdo(), 1, true))->filterParts($state, '', '')['sql']);
        // An address that asks for a hidden type shows nothing to anyone else
        $setting = ChangeHistoryList::normalizeState(array('type' => 'setting', 'range' => 'all'));
        $this->assertSame('setting', $setting['type']);
        $sql = (new ChangeHistoryList(new RecordingPdo(), 1))->filterParts($setting, '', '')['sql'];
        $this->assertStringStartsWith(self::HIDDEN, $sql);
        $this->assertStringContainsString('ch.item_type = :f_type', $sql);
    }

    // The life check treats a hidden delete row as missing, whether or not it exists
    public function testALifeCheckLooksOnlyAtRowsTheViewerCanSee()
    {
        $pdo = new RecordingPdo(array('WHERE id = :life' => array(array(array(1)))));
        (new ChangeHistoryList($pdo, 1))->filterParts(ChangeHistoryList::normalizeState(array('type' => 'dom_field', 'id' => '4', 'life' => '9')), '', '');
        $this->assertStringContainsString("change_history.item_type NOT IN ('dom_field',", $pdo->statementsWith('WHERE id = :life')[0]['sql']);
        $admin = new RecordingPdo(array('WHERE id = :life' => array(array(array(1)))));
        (new ChangeHistoryList($admin, 1, true))->filterParts(ChangeHistoryList::normalizeState(array('type' => 'dom_field', 'id' => '4', 'life' => '9')), '', '');
        $this->assertStringNotContainsString('NOT IN', $admin->statementsWith('WHERE id = :life')[0]['sql']);
    }

    // The action line's counts, the empty state, the Action chip, and the Item chip read only the visible rows
    public function testCountsChipsAndTheEmptyStateUseOnlyVisibleRows()
    {
        $pdo = new RecordingPdo(array('count(DISTINCT' => array(array(array('operation_id' => 3, 'changes' => 2, 'items' => 1))),
            'FROM change_operations AS co' => array(array(array('source' => 'custom_field', 'action' => 'custom_field_delete', 'min_via' => '', 'max_via' => '')))));
        $list = new ChangeHistoryList($pdo, 1);
        $this->assertSame(array(3 => array(2, 1)), $list->operationCounts(array(3)));
        $this->assertStringContainsString("change_history.item_type NOT IN ('dom_field',", $pdo->statementsWith('count(DISTINCT')[0]['sql']);
        $list->hasAnyChanges();
        $this->assertStringContainsString(self::HIDDEN, $pdo->statementsWith('SELECT id FROM change_history AS ch')[0]['sql']);
        $list->operationLabel(3);
        $label = $pdo->statementsWith('FROM change_operations AS co')[0]['sql'];
        $this->assertSame(3, substr_count($label, self::HIDDEN));
        $this->assertStringContainsString('AND EXISTS (SELECT 1 FROM change_history AS ch WHERE ch.operation_id = co.id', $label);
        // A hidden type's item name isn't even looked up
        $this->assertFalse($list->itemName('user', 4));
        $this->assertSame(array(), $pdo->statementsWith('SELECT item_name'));
        $this->assertTrue((new ChangeHistoryList(new RecordingPdo(), 1, true))->canSeeType('user'));
        $this->assertFalse($list->canSeeType('task'));
        $this->assertTrue($list->canSeeType('registrar'));
    }

    // The role comes from the live flags on every reader: the page, its data endpoint (and so the export, on the page),
    // and the edit pages' History sections
    public function testTheReadersTakeTheLiveRole()
    {
        $root = dirname(__DIR__, 2);
        $page = file_get_contents($root . '/history/index.php');
        $this->assertStringContainsString("\$is_admin = (int) (\$system->authFlags()['admin'] ?? 0) === 1;", $page);
        $this->assertStringContainsString("new DomainMOD\\ChangeHistoryList(\$pdo, (int) \$_SESSION['s_user_id'], \$is_admin);", $page);
        $this->assertStringNotContainsString('s_is_admin', $page);
        $data = file_get_contents($root . '/history/list-data.php');
        $this->assertStringContainsString("\$is_admin = (int) (\$system->authFlags()['admin'] ?? 0) === 1;", $data);
        $this->assertStringContainsString('new DomainMOD\\ChangeHistoryList($pdo, $user_id, $is_admin);', $data);
        $this->assertLessThan(strpos($data, '$is_admin ='), strpos($data, "\$system->authCheckResult() !== 'valid'"));
        foreach (array('domains/edit.php', 'ssl/edit.php', 'hosting/edit.php', 'watch/edit.php', 'subdomains/edit.php') as $path) {
            $source = file_get_contents($root . '/' . $path);
            $calls = preg_match_all('/editSection\(\$pdo, \'\w+\', \$\w+, /', $source);
            $this->assertGreaterThan(0, $calls, $path);
            $this->assertSame($calls, preg_match_all('/editSection\(\$pdo, \'\w+\', \$\w+, \(int\) \(\$system->authFlags\(\)\[\'admin\'\] \?\? 0\) === 1/', $source), $path);
        }
        // The asset, segment, custom field, and user edit pages each have a History section for their own type (from 5.0.0)
        $sections = array('assets/edit/account-owner.php' => 'owner', 'assets/edit/category.php' => 'category',
            'assets/edit/dns.php' => 'dns', 'assets/edit/host.php' => 'host_prov', 'assets/edit/hosting-fee.php' => 'host_fee',
            'assets/edit/hosting-provider-account.php' => 'host_acct', 'assets/edit/hosting-type.php' => 'host_type',
            'assets/edit/ip-address.php' => 'ip', 'assets/edit/registrar-account.php' => 'reg_acct',
            'assets/edit/registrar-fee.php' => 'dom_fee', 'assets/edit/registrar.php' => 'registrar',
            'assets/edit/ssl-provider-account.php' => 'ssl_acct', 'assets/edit/ssl-provider-fee.php' => 'ssl_fee',
            'assets/edit/ssl-provider.php' => 'ssl_prov', 'assets/edit/ssl-type.php' => 'ssl_type', 'segments/edit.php' => 'segment',
            'admin/domain-fields/edit.php' => 'dom_field', 'admin/ssl-fields/edit.php' => 'ssl_field',
            'admin/hosting-fields/edit.php' => 'host_field', 'admin/users/edit.php' => 'user');
        foreach ($sections as $path => $type) {
            $this->assertMatchesRegularExpression("/editSection\\(\\\$pdo, '" . $type . "', \\(int\\) \\\$\\w+, \\(int\\) \\(\\\$system->authFlags\\(\\)\\['admin'\\] \\?\\? 0\\) === 1\\)/",
                file_get_contents($root . '/' . $path), $path);
        }
        $method = new \ReflectionMethod(ChangeHistoryListColumns::class, 'editSection');
        $this->assertSame('is_admin', $method->getParameters()[3]->getName());
        $this->assertFalse($method->getParameters()[3]->isOptional());
    }

    // Every type and every field code is accepted, and a field in a shape no field has matches nothing
    public function testTheFiltersTakeEveryTypeAndFieldCode()
    {
        foreach (array_keys(ChangeHistory::ITEM_TYPES) as $type) {
            $this->assertSame($type, ChangeHistoryList::normalizeState(array('type' => $type))['type']);
        }
        $this->assertSame('', ChangeHistoryList::normalizeState(array('type' => 'nope'))['type']);
        foreach (array('dns10', 'cf:region', 'cf_display:domain:12', 'password_changed', 'db_version') as $field) {
            $state = ChangeHistoryList::normalizeState(array('field' => $field));
            $this->assertSame($field, $state['field']);
            $this->assertFalse($state['field_invalid']);
        }
        foreach (array('a b', 'x;y', str_repeat('a', 65), ':region', 'cf:') as $field) {
            $state = ChangeHistoryList::normalizeState(array('field' => $field));
            $this->assertSame('', $state['field']);
            $this->assertTrue($state['field_invalid'], $field);
            $this->assertStringContainsString('AND 1 = 0', (new ChangeHistoryList(new RecordingPdo(), 1, true))->filterParts($state, '', '')['sql']);
        }
        // A custom field filter only for a type with custom fields
        $this->assertSame('', ChangeHistoryList::normalizeState(array('type' => 'registrar', 'field' => 'cf:region'))['field']);
        $this->assertSame('cf:region', ChangeHistoryList::normalizeState(array('type' => 'hosting', 'field' => 'cf:region'))['field']);
        // Hosting Services still matches the single hosting service recorded before 5.0.0
        $services = (new ChangeHistoryList(new RecordingPdo(), 1, true))->filterParts(ChangeHistoryList::normalizeState(array('field' => 'services')), '', '');
        $this->assertStringContainsString("ch.field IN ('services', 'service_id')", $services['sql']);
    }

    // The last finished clear that removed something, from its completion record's note code
    public function testTheLastClearIsReadFromItsCompletionRecord()
    {
        $pdo = new RecordingPdo(array('history_clear_done' => array(array(array('insert_time' => '2026-11-20 03:00:00', 'note_code' => 'before:40')))));
        $this->assertSame(array('insert_time' => '2026-11-20 03:00:00', 'scope' => 'before'), (new ChangeHistoryList($pdo, 1))->lastClear());
        $sql = $pdo->statementsWith('history_clear_done')[0]['sql'];
        $this->assertStringContainsString("note_code NOT LIKE '%:0'", $sql);
        $this->assertStringContainsString("source = 'maintenance'", $sql);
        $pdo = new RecordingPdo(array('history_clear_done' => array(array(array('insert_time' => '2026-11-20 03:00:00', 'note_code' => 'all:3')))));
        $this->assertSame('all', (new ChangeHistoryList($pdo, 1))->lastClear()['scope']);
        $this->assertNull((new ChangeHistoryList(new RecordingPdo(), 1))->lastClear());
    }

    // A secret and an account's notes read "(changed)" on the page and in the export, with nothing on the From side
    public function testASecretReadsChanged()
    {
        $columns = new ChangeHistoryListColumns(array('s_default_timezone' => 'UTC'));
        $row = $this->row(array('item_type' => 'setting', 'field' => 'smtp_password', 'detail' => 'secret', 'item_name' => ''));
        $cells = $columns->cells($row, '');
        $keys = array_column($columns->columns(), 'key');
        $this->assertSame('(changed)', $cells[array_search('to', $keys, true)]);
        $this->assertSame('', $cells[array_search('from', $keys, true)]);
        $this->assertStringContainsString('System Settings', $cells[array_search('item', $keys, true)]);
        $this->assertSame('(changed)', $columns->valueText('reg_acct', 'notes', '', '', false, 'secret'));
        $notes = $this->row(array('item_type' => 'reg_acct', 'field' => 'notes', 'detail' => 'secret'));
        $this->assertSame('(changed)', $columns->cells($notes, '')[array_search('to', $keys, true)]);
        // The export passes each row's detail codes, so it reads the same
        $page = file_get_contents(dirname(__DIR__, 2) . '/history/index.php');
        $this->assertStringContainsString('$is_custom ? \'\' : $row->new_display, $checkbox, $row->detail)', $page);
    }

    public function testEventsAndTheNewValuesRead()
    {
        $columns = new ChangeHistoryListColumns(array('s_default_timezone' => 'UTC'));
        $this->assertSame('Reset by an administrator', $columns->valueText('user', 'two_factor', 'reset', '', false, 'event'));
        $this->assertSame('On', $columns->valueText('user', 'two_factor', 'on', '', false, 'event'));
        $this->assertSame('10.00 CAD', $columns->valueText('dom_fee', 'initial_fee', '10.00', 'CAD'));
        $this->assertSame('Active', $columns->valueText('task', 'active', '1', ''));
        $this->assertSame('Inactive', $columns->valueText('task', 'active', '0', ''));
        $this->assertSame('Daily', $columns->valueText('task', 'interval', 'Daily', ''));
        $this->assertSame('Yes', $columns->valueText('user', 'admin', '1', ''));
        $this->assertSame('Forever', $columns->valueText('setting', 'history_retention_months', '0', ''));
        $this->assertSame('3 Years', $columns->valueText('setting', 'history_retention_months', '36', ''));
        $this->assertSame('Dark', $columns->valueText('user_set', 'dark_mode', '1', ''));
        $this->assertSame('Registrar (example)', $columns->valueText('reg_acct', 'registrar_id', '4', 'Registrar (example)'));
        $this->assertSame('None', $columns->valueText('setting', 'default_dns', '0', ''));
        // The Source column: new sources, a custom field's actions as its whole name, and a delete from before 5.0.0
        $this->assertSame('Custom Field Deleted', ChangeHistoryListColumns::sourceText('custom_field', '', ''));
        $this->assertSame('Custom Field Added', ChangeHistoryListColumns::sourceText('custom_field', 'custom_field_add', ''));
        $this->assertSame('Custom Field', ChangeHistoryListColumns::sourceName('custom_field'));
        $this->assertSame('Account, Security page', ChangeHistoryListColumns::sourceText('account', '', 'self'));
        $this->assertSame('Administration: Enable All', ChangeHistoryListColumns::sourceText('admin', 'task_enable_all', ''));
        $this->assertSame('Database Upgrade', ChangeHistoryListColumns::sourceText('upgrade', 'db_version', ''));
        // The segment's Domains row
        $segment = $this->row(array('item_type' => 'segment', 'field' => 'domains', 'old_display' => '120', 'new_display' => '1',
            'old_value' => "a.com\nb.com", 'new_value' => 'c.com'));
        $this->assertSame("120 domains removed\na.com\nb.com\nand 118 more", $columns->segmentDomainsText($segment, 'old'));
        $this->assertSame("1 domain added\nc.com", $columns->segmentDomainsText($segment, 'new'));
    }

    // Item links for the new types, and none for the administration events
    public function testTheNewTypesLinkToTheirPages()
    {
        $this->assertSame('/dm/assets/edit/registrar.php?rid=4', ChangeHistoryListColumns::itemUrl($this->row(array('item_type' => 'registrar', 'item_id' => 4))));
        $this->assertSame('/dm/admin/settings/', ChangeHistoryListColumns::itemUrl($this->row(array('item_type' => 'setting', 'item_id' => 1))));
        $this->assertSame('/dm/admin/users/edit.php?uid=7', ChangeHistoryListColumns::itemUrl($this->row(array('item_type' => 'user_set', 'item_id' => 2, 'set_user_id' => 7))));
        $this->assertSame('', ChangeHistoryListColumns::itemUrl($this->row(array('item_type' => 'system', 'item_id' => 0))));
        // and reads as its type's name, never as deleted
        $columns = new ChangeHistoryListColumns(array('s_default_timezone' => 'UTC'));
        $item = $columns->cells($this->row(array('item_type' => 'system', 'item_id' => 0, 'item_name' => '', 'field' => 'clear_log',
            'detail' => 'event', 'new_value' => 'cleared')), '')[1];
        $this->assertSame('Administration', $item);
        $this->assertSame('/dm/assets/edit/hosting-fee.php?fee_id=3', ChangeHistoryListColumns::itemUrl($this->row(array('item_type' => 'host_fee', 'item_id' => 3))));
        $this->assertSame('/dm/segments/edit.php?segid=8', ChangeHistoryListColumns::itemUrl($this->row(array('item_type' => 'segment', 'item_id' => 8))));
    }

} //@formatter:on
