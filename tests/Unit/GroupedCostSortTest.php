<?php
/**
 * /tests/Unit/GroupedCostSortTest.php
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

use DomainMOD\CostReport;
use PHPUnit\Framework\TestCase;

/*
 * The cost reports' Registrar and Provider tables sort (Greg's choice, 2026-11-27): the group's own columns sort whole
 * groups and the other columns sort the rows inside each group, so a group and its accounts always stay together. Month
 * keeps its date order, and every other grouping sorts as before.
 */
class GroupedCostSortTest extends TestCase
{
    // Each section's grouped grouping, and its settings file
    const GROUPED = array('domains' => array('registrar', 'reporting-domain-costs'),
        'ssl' => array('provider', 'reporting-ssl-costs'), 'hosting' => array('provider', 'reporting-hosting-costs'));

    protected function read($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    public function testOnlyRegistrarAndProviderSortByGroup()
    {
        foreach (self::GROUPED as $section => $grouped) {
            foreach (CostReport::groupings($section) as $key => $grouping) {
                $columns = CostReport::groupedSort($grouping);
                if ($key !== $grouped[0]) {
                    $this->assertNull($columns, $section . ' ' . $key);
                    continue;
                }
                $this->assertTrue($grouping['ordering'], $section . ' ' . $key);
                // After the control column: the group's four or five columns, then the account's
                $count = count($grouping['columns']);
                $this->assertSame(range(1, $count), array_merge($columns['group'], $columns['member']), $section);
                foreach (array_values($grouping['columns']) as $index => $column) {
                    $kind = empty($column['group_only']) ? 'member' : 'group';
                    $this->assertContains($index + 1, $columns[$kind], $section . ' ' . $column['heading']);
                }
                $this->assertSame(1, $columns['group'][0], $section . ': the group name comes first');
                $this->assertNotEmpty($columns['member'], $section);
            }
            $month = CostReport::grouping($section, 'month');
            $this->assertFalse($month['ordering'], $section . ': Month keeps its date order');
        }
    }

    public function testTheSettingsGiveEachKindItsSortTypeAndRedrawTheGroups()
    {
        $_SESSION = array('s_number_of_domains' => 20, 's_number_of_ssl_certs' => 20);
        foreach (self::GROUPED as $section => $grouped) {
            foreach (CostReport::groupings($section) as $key => $grouping) {
                $options = $this->datatableOptions($grouped[1], $grouping);
                $columns = CostReport::groupedSort($grouping);
                if ($columns === null) {
                    // Every other grouping opens by column 1, with no group sorting
                    $this->assertStringContainsString('"order": [[ 1, "asc" ]],', $options, $section . ' ' . $key);
                    $this->assertStringNotContainsString('domainmod-group-first', $options, $section . ' ' . $key);
                    $this->assertStringNotContainsString('domainmodShowGroupCells', $options, $section . ' ' . $key);
                    $this->assertStringNotContainsString('orderMulti', $options, $section . ' ' . $key);
                    continue;
                }
                $group = implode(', ', $columns['group']);
                // Registrar and Provider open unsorted, in the order their rows come in
                $this->assertStringContainsString('"ordering": true,', $options, $section);
                $this->assertStringContainsString('"order": [],', $options, $section);
                $this->assertMatchesRegularExpression('/type: "domainmod-group-first",\s+targets: \[ ' . $group . ' \]/', $options, $section);
                $this->assertMatchesRegularExpression('/type: "domainmod-in-group",\s+targets: \[ ' . implode(', ', $columns['member']) . ' \]/', $options, $section);
                // A row's collapsed columns leave out its hidden group cells, and each sort redraws the group cells
                $this->assertMatchesRegularExpression('/type: "column",\s+renderer: domainmodGroupDetails\(\[ ' . $group . ' \]\)/', $options, $section);
                $this->assertStringContainsString('domainmodShowGroupCells(this.api());', $options, $section);
                // No Shift-click second sort, which a group's own order would ignore
                $this->assertStringContainsString('"orderMulti": false,', $options, $section);
            }
        }
    }

    public function testEachRowCarriesItsGroupAndItsSortValues()
    {
        $source = $this->read('_includes/layout/cost-report.inc.php');
        // data-group is the group's place, so a row with no group key is its own group
        $this->assertStringContainsString('<tr<?php if ($grouped_sort) echo \' data-group="\' . $group_place . \'"\'; ?>>', $source);
        // A group's cell: "value|place", hidden after the group's first row for when JavaScript is off
        $this->assertStringContainsString('<td class="domainmod-group-cell<?php if (!$first_of_group) echo \' invisible\'; ?>" data-order="<?php echo $cell_order . \'|\' . sprintf(\'%06d\', $row_place); ?>">', $source);
        // Any other cell: "place|value"
        $this->assertStringContainsString('<td data-order="<?php echo sprintf(\'%06d\', $group_place) . \'|\' . $cell_order; ?>">', $source);
        // A name sorts by the text it shows, and the sort value is escaped for the attribute
        $this->assertStringContainsString("\$cell_order = \$cell['order'] ?? html_entity_decode(strip_tags(\$cell['text']), ENT_QUOTES | ENT_HTML5, 'UTF-8');", $source);
        $this->assertStringContainsString("\$cell_order = htmlspecialchars((string) \$cell_order, ENT_QUOTES, 'UTF-8');", $source);
        // A group's place goes up only on its first row, and every row's place on each row
        $this->assertSame(1, substr_count($source, '$group_place++'));
        $this->assertStringContainsString('                if ($first_of_group) $group_place++;', $source);
        $this->assertStringContainsString("        foreach (\$cost_rows as \$row) {\n            \$row_place++;", $source);
        $this->assertLessThan(strpos($source, '$group_place++'), strpos($source, '$first_of_group = $group_value != $last_group'));
    }

    public function testTheScriptDefinesBothSortTypesAndTheRedraw()
    {
        $script = $this->read('js/datatables.js');
        $this->assertStringContainsString("DataTable.type('domainmod-group-first', {", $script);
        $this->assertStringContainsString("DataTable.type('domainmod-in-group', {", $script);
        $this->assertStringContainsString('function domainmodShowGroupCells(api) {', $script);
        $this->assertStringContainsString("cell.classList.toggle('invisible', repeat);", $script);
        $this->assertStringContainsString('function domainmodGroupDetails(columns) {', $script);
        // The Responsive script is checked for before its renderer is read, and the renderer then does nothing
        $this->assertStringContainsString('var list = DataTable.Responsive && DataTable.Responsive.renderer ? DataTable.Responsive.renderer.listHidden() : null;', $script);
        $this->assertStringNotContainsString('var list = DataTable.Responsive.renderer', $script);
        $this->assertStringContainsString('if (!list) return false;', $script);
        // Numbers sort before text, so the order doesn't depend on which pairs are compared
        $this->assertStringContainsString('if (xn !== null || yn !== null) return xn !== null ? -1 : 1;', $script);
        // The place always sorts in the table's opening order, whatever the direction
        $this->assertStringContainsString('return direction * value(x[0], y[0]) || x[1] - y[1];', $script);
        $this->assertStringContainsString('return x[0] - y[0] || direction * value(x[1], y[1]);', $script);
    }

    protected function tearDown(): void
    {
        $_SESSION = array();
    }

    // The $datatable_options a cost report's settings file sets for a grouping (it only sets variables)
    private function datatableOptions($settings_file, $cost_grouping)
    {
        require DIR_INC . '/settings/' . $settings_file . '.inc.php';

        return $datatable_options;
    }

} //@formatter:on
