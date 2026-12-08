<?php
/**
 * /tests/Unit/FilterOrderTest.php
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
 * The order of the filters on every page with a filter panel: the search, then what narrows the list most (the segment,
 * status, and dates), then the rest in the order of the list's columns, with the custom fields last. The chips on the
 * toolbar are in the same order.
 */
class FilterOrderTest extends TestCase
{
    // Each page's filters in the panel, and its chips, which are the same unless they're given
    public static function pages()
    {
        return array(
            'domains' => array('domains/index.php', array('search_for', 'segid', 'is_active', 'daterange', 'tld', 'rid', 'raid',
                'dnsid', 'ipid', 'hsid', 'pcid', 'oid', 'autorenew', 'privacy', 'lock', 'livedns', 'health', 'redirect', 'sslcert', 'refresh',
                'forsale', 'mpid', 'offers', 'decision')),
            'ssl' => array('ssl/index.php', array('search_for', 'is_active', 'daterange', 'did', 'sslpid', 'sslpaid', 'ssltid',
                'sslipid', 'sslpcid', 'oid', 'lookup', 'refresh', 'order_date')),
            'hosting' => array('hosting/index.php', array('search_for', 'is_active', 'daterange', 'hterm', 'hid', 'hpaid', 'htid',
                'hipid', 'hcid', 'oid', 'autorenew', 'linked')),
            'watch' => array('watch/index.php', array('search_for', 'stage', 'daterange', 'drop', 'tld', 'registrar', 'reason',
                'added', 'archived')),
            'subdomains' => array('subdomains/index.php', array('search_for', 'is_active', 'did', 'parent', 'ipid', 'hsid', 'pcid',
                'oid', 'sslcert')),
            // An item or an action picked by its id has a chip and no control, and the Date chip shows the custom range
            'history' => array('history/index.php', array('name', 'type', 'range', 'daterange', 'change', 'field', 'source', 'user'),
                array('name', 'type', 'id', 'range', 'change', 'field', 'op', 'source', 'user')),
        );
    }

    #[DataProvider('pages')]
    public function testThePanelAndTheChipsAreInOrder($path, $filters, $chips = null)
    {
        $source = file_get_contents(DIR_ROOT . '/' . $path);
        $start = strpos($source, '$filter_toolbar->panelTop(');
        $panel = substr($source, $start, strpos($source, '$filter_toolbar->panelBottom(') - $start);
        preg_match_all("/\\\$form->show(?:DropdownTop|InputText)\\('([a-z_]+)'/", $panel, $matches);
        $this->assertSame($filters, $matches[1]);

        // A filter with two kinds of value has two calls, one after the other, which count once
        preg_match_all("/\\\$filter_toolbar->addFilter\\('([a-z_]+)'|\\\$cf->(addChips)\\(/", $source, $matches);
        $calls = array();
        foreach ($matches[1] as $index => $key) {
            $call = $key !== '' ? $key : $matches[2][$index];
            if (end($calls) !== $call) $calls[] = $call;
        }

        // The custom fields come last, in the panel and in the chips
        $custom_fields = strpos($panel, '$cf->panelHtml(');
        $this->assertSame(array_merge($chips ?? $filters, $custom_fields === false ? array() : array('addChips')), $calls);
        if ($custom_fields !== false) $this->assertGreaterThan(strrpos($panel, '$form->showDropdownTop('), $custom_fields);
    }

    // The Hosting list filters by a keyword, so its panel has the box, showing the keyword the list uses
    public function testTheHostingPanelShowsItsKeyword()
    {
        $this->assertStringContainsString("\$form->showInputText('search_for', _('Keyword Search'), '', DomainMOD\\FilterToolbar::decode(\$list_search_for)",
            file_get_contents(DIR_ROOT . '/hosting/index.php'));
    }

} //@formatter:on
