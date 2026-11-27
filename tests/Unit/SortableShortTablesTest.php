<?php
/**
 * /tests/Unit/SortableShortTablesTest.php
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
 * These short tables sort too (Greg's choice, 2026-11-27): the two price comparisons' tables for the chosen TLD or
 * certificate type, the Missing Fees tables on the three fees reports and on a hosting provider's fees page, and the
 * domains on a hosting service's edit page. Each is started by its page's settings, opens in the order the page lists
 * it, is left-aligned, and sorts amounts, counts, billing terms, and dates by their values.
 */
class SortableShortTablesTest extends TestCase
{
    // Each table's page, its settings, the id after the slug, and the order it opens in
    const TABLES = array(
        array('reporting/domains/tld-pricing.php', 'reporting-domain-tld-pricing', '-compare', '[ [ 1, "asc" ] ]'),
        array('reporting/ssl/ssl-pricing.php', 'reporting-ssl-pricing', '-compare', '[ [ 1, "asc" ] ]'),
        array('reporting/domains/registrar-fees.php', 'reporting-domain-fees', '-missing', '[ [ 0, "asc" ] ]'),
        array('reporting/ssl/provider-fees.php', 'reporting-ssl-fees', '-missing', '[ [ 0, "asc" ] ]'),
        array('reporting/hosting/provider-fees.php', 'reporting-hosting-fees', '-missing', '[ [ 0, "asc" ], [ 1, "asc" ], [ 2, "asc" ] ]'),
        array('assets/hosting-fees.php', 'assets-hosting-fees', '-missing', '[ [ 0, "asc" ], [ 1, "asc" ] ]'),
        array('hosting/edit.php', 'hosting-edit', '-domains', '[ [ 0, "asc" ] ]'));

    protected function read($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    // The settings' call that starts one table, up to its closing "});"
    protected function call($settings, $id)
    {
        $start = strpos($settings, "domainmodTable(\\'#' . \$slug . '" . $id . "\\'");
        $this->assertNotFalse($start, $id);
        return substr($settings, $start, strpos($settings, '});', $start) - $start);
    }

    public function testEachTableIsStartedSortableInThePagesOwnOrder()
    {
        foreach (self::TABLES as $table) {
            list($page, $slug, $id, $order) = $table;
            $call = $this->call($this->read('_includes/settings/' . $slug . '.inc.php'), $id);
            $this->assertStringContainsString('"ordering": true', $call, $page);
            $this->assertStringContainsString('"order": ' . $order, $call, $page);
            $this->assertStringContainsString('"paging": false', $call, $page);
            $this->assertStringContainsString('"searching": false', $call, $page);
            $this->assertMatchesRegularExpression('/<table id="<\\?php echo \\$slug; \\?>' . preg_quote($id, '/') . '" class="/', $this->read($page), $page);
        }
    }

    public function testEveryTableIsLeftAligned()
    {
        foreach (self::TABLES as $table) {
            list($page, $slug, $id) = $table;
            if ($slug === 'hosting-edit') {
                // The edit page's only table takes its settings' class, as the lists do
                $this->assertStringContainsString("\$datatable_class = 'table table-sm table-striped mb-0 domainmod-table-start';", $this->read('_includes/settings/hosting-edit.inc.php'));
                $this->assertStringContainsString('<table id="<?php echo $slug; ?>-domains" class="<?php echo $datatable_class; ?>">', $this->read($page));
                continue;
            }
            $this->assertMatchesRegularExpression('/<table id="<\?php echo \$slug; \?>' . preg_quote($id, '/') . '" class="[^"]*\bdomainmod-table-start\b/', $this->read($page), $page);
        }
    }

    public function testNumbersSortByTheirValues()
    {
        foreach (array('reporting/domains/tld-pricing.php', 'reporting/ssl/ssl-pricing.php') as $page) {
            $source = $this->read($page);
            $this->assertStringContainsString('<td data-order="<?php echo round($fee->price[$price_type], 2); ?>">', $source, $page);
            $amounts = $page === 'reporting/domains/tld-pricing.php'
                ? array('renewal', 'initial', 'transfer', 'privacy', 'misc') : array('renewal', 'initial', 'misc');
            foreach ($amounts as $amount) {
                $this->assertStringContainsString('<td data-order="<?php echo round($fee->converted[\'' . $amount . '\'], 2); ?>">', $source, $page . ' ' . $amount);
            }
            $this->assertStringContainsString('<td data-order="<?php echo $compare_count; ?>">', $source, $page);
            // The name sorts by itself (as it's stored, escaped), without the Cheapest and Most Expensive badges
            $this->assertMatchesRegularExpression('/<td data-order="<\?php echo \$fee->(registrar_name|ssl_provider_name); \?>">/', $source, $page);
        }
        foreach (array('reporting/hosting/provider-fees.php', 'assets/hosting-fees.php') as $page) {
            $this->assertStringContainsString('<td data-order="<?php echo (int) $row->billing_term; ?>">', $this->read($page), $page);
        }
        $this->assertStringContainsString('<td data-order="<?php echo (int) $row->total_services; ?>">', $this->read('assets/hosting-fees.php'));
        $this->assertStringContainsString('<td data-order="<?php echo htmlspecialchars((string) $service_domain->expiry_date, ENT_QUOTES, \'UTF-8\'); ?>">', $this->read('hosting/edit.php'));
    }

    public function testTheGroupedAndListColumnsSortAsTheFeesReportsDo()
    {
        // The hosting Missing Fees table groups a provider's rows, muting its name only while sorted by it
        $hosting = $this->call($this->read('_includes/settings/reporting-hosting-fees.inc.php'), '-missing');
        $this->assertStringContainsString('orderData: [ 0, 1, 2 ]', $hosting);
        $this->assertStringContainsString('domainmodMuteRepeats(this.api(), 0);', $hosting);
        // Its provider cell sorts by its place in the query's order (name, then id), so providers of one name never mix
        $this->assertStringContainsString('<td data-group="<?php echo (int) $row->id; ?>" data-order="<?php echo $provider_place; ?>">', $this->read('reporting/hosting/provider-fees.php'));
        $hosting_page = $this->read('reporting/hosting/provider-fees.php');
        $this->assertStringContainsString('if ($first_of_provider) $provider_place++;', $hosting_page);
        // It moves on once per provider, which only holds while the loop remembers the last provider
        $this->assertStringContainsString('$first_of_provider = $row->id != $last_provider;', $hosting_page);
        $this->assertStringContainsString("            \$last_provider = \$row->id;\n        } ?>", $hosting_page);
        // The domain and SSL Missing Fees tables have one row per registrar or provider, and their list of missing fees
        // doesn't sort
        foreach (array('reporting-domain-fees', 'reporting-ssl-fees') as $slug) {
            $this->assertMatchesRegularExpression('/orderable: false,\s+targets:\s+1/', $this->call($this->read('_includes/settings/' . $slug . '.inc.php'), '-missing'), $slug);
        }
    }

    public function testTheComparisonTableIsStartedAgainWhenHtmxSwapsInANewOne()
    {
        foreach (array('reporting-domain-tld-pricing', 'reporting-ssl-pricing') as $slug) {
            $settings = $this->read('_includes/settings/' . $slug . '.inc.php');
            $this->assertStringContainsString('if (!table || DataTable.isDataTable(table)) return;', $settings, $slug);
            $this->assertStringContainsString('domainmodCompareTable(document);', $settings, $slug);
            // The swapped-in table is started by the listener itself
            $this->assertMatchesRegularExpression('/document\.addEventListener\("htmx:load", function \(event\) \{\s+'
                . 'domainmodCompareTable\(event\.detail\.elt\.parentNode \|\| document\);\s+\}\);/', $settings, $slug);
            // Tied prices keep the page's own order (ties by name), so the comparison opens by the price alone, with no
            // secondary sort, and its name column sorts as plain text
            $call = $this->call($settings, '-compare');
            $this->assertStringNotContainsString('orderData', $call, $slug);
            $this->assertMatchesRegularExpression('/type: "string-utf8",\s+targets: 0/', $call, $slug);
            // A replaced table is let go once htmx has removed it, not before the swap (which can fail or be cancelled)
            $this->assertStringNotContainsString('htmx:beforeSwap', $settings, $slug);
            $this->assertStringContainsString('document.addEventListener("htmx:beforeCleanupElement", function (event) {', $settings, $slug);
            $this->assertStringContainsString("if (!old || old.id !== \\'' . \$slug . '-compare\\' || !DataTable.isDataTable(old)) return;", $settings, $slug);
            $this->assertStringContainsString('setTimeout(function () { api.destroy(); }, 0);', $settings, $slug);
        }
    }

} //@formatter:on
