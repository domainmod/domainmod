<?php
/**
 * /tests/Unit/HiddenByMissingRateTest.php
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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * Since 4.28.0 the Domains and SSL Certificates lists show every item, with or without a fee or a conversion rate (Greg's
 * choices, 2026-11-27), so the empty states that said items were hidden until they had a fee or a rate are gone. A
 * list that shows nothing while items match gets a plain fallback instead, and the rate's recovery link is in the line
 * under the totals (see DomainMOD\FeeNotes and FeeNotesTest).
 */
class HiddenByMissingRateTest extends TestCase
{
    public static function lists(): array
    {
        return array(
            'domains' => array('domains/index.php', 'DomainList', 'domains AS d', "Some domains can't be listed"),
            'SSL certificates' => array('ssl/index.php', 'SslList', 'ssl_certs AS sslc', "Some SSL certificates can't be listed"),
        );
    }

    private function source(string $page): string
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $page);
    }

    // Nothing is hidden for having no fee or rate any more, so neither hidden state is left
    #[DataProvider('lists')]
    public function testTheHiddenStatesAreGone(string $page): void
    {
        $source = $this->source($page);
        $this->assertStringNotContainsString('hidden until they have a fee', $source);
        $this->assertStringNotContainsString("currency has an exchange rate'", $source);
        $this->assertStringNotContainsString('$hidden_empty_state', $source);
    }

    // Both places that used to show a hidden state (no filters, and filters on) show the fallback, which tells
    // administrators a backup can bring the missing details back and everyone else to ask an administrator
    #[DataProvider('lists')]
    public function testBothBranchesShowTheFallback(string $page, string $class, string $from, string $title): void
    {
        $source = $this->source($page);
        $this->assertSame(2, substr_count($source, 'echo $unlisted_empty_state();'));
        $start = strpos($source, '$unlisted_empty_state = function ()');
        $this->assertNotFalse($start);
        $state = substr($source, $start, strpos($source, '};', $start) - $start);
        $this->assertStringContainsString('_("' . $title . '")', $state);
        $this->assertStringContainsString("(\$_SESSION['s_is_admin'] ?? 0) == 1", $state);
        $this->assertStringContainsString('Restoring a backup can bring them back.', $state);
        $this->assertStringContainsString('Ask your administrator to look into it.', $state);
    }

    /*
     * The filtered branch counts the matching items from the asset's own table alone, with the filter menus' conditions
     * (written on its own columns, see menuParts()) and the custom field filters as a subquery, so an item whose IP
     * address or custom field data row is gone still counts, and the page doesn't say nothing matches
     */
    #[DataProvider('lists')]
    public function testTheFilteredCountReadsTheAssetTableAlone(string $page, string $class, string $from): void
    {
        $source = $this->source($page);
        $this->assertSame(1, preg_match('/without_list_joins = "\s*FROM ' . preg_quote($from, '/') . '\s*WHERE 1 = 1";/', $source));
        $this->assertStringContainsString('without_list_joins . DomainMOD\\' . $class . "::filterSql(\$menu_parts) . \$cf_menu['sql']);", $source);
        $this->assertStringContainsString("->execute(\$cf_menu['params']);", $source);
        $this->assertStringNotContainsString('without_list_joins . $list_filter_sql', $source);
    }
}
