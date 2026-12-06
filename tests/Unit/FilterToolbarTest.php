<?php
/**
 * /tests/Unit/FilterToolbarTest.php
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
use DomainMOD\FilterToolbar;
use PHPUnit\Framework\TestCase;

class FilterToolbarTest extends TestCase
{
    private $separator;

    // The expected URLs join their values with "&", PHP's default (the class passes it itself, see
    // testUrlsUseAPlainAmpersandWhateverTheServerSays())
    protected function setUp(): void
    {
        $this->separator = ini_get('arg_separator.output');
        ini_set('arg_separator.output', '&');
    }

    protected function tearDown(): void
    {
        ini_set('arg_separator.output', $this->separator);
    }

    private function toolbar()
    {
        return new FilterToolbar('domain-filters', 'index.php', 'index.php?reset=1');
    }

    public function testAddFilterIgnoresEmptyAndDefaultValues()
    {
        $toolbar = $this->toolbar();
        $toolbar->addFilter('rid', '', '', 'Registrar');
        $toolbar->addFilter('oid', null, '', 'Owner');
        $toolbar->addFilter('is_active', 'LIVE', 'LIVE', 'Live');
        $toolbar->addFilter('pcid', 0, '0', 'Category');

        $this->assertSame(0, $toolbar->activeCount());
        $this->assertSame('index.php', $toolbar->url());
    }

    public function testAddFilterComparesWithTheDefaultAsText()
    {
        // A status of 0 (Expired) isn't the default status (LIVE), so it's a filter
        $toolbar = $this->toolbar();
        $toolbar->addFilter('is_active', '0', 'LIVE', 'Expired', 'Status');

        $this->assertTrue($toolbar->isActive('is_active'));
        $this->assertSame(1, $toolbar->activeCount());
        $this->assertSame('index.php?is_active=0', $toolbar->url());
    }

    public function testUrlEncodesValuesDropsKeysAndAddsExtras()
    {
        $toolbar = $this->toolbar();
        $toolbar->addFilter('rid', 5, '', 'Registrar A', 'Registrar');
        $toolbar->addFilter('search_for', 'a b&c=d', '', 'a b&c=d');
        $toolbar->addFilter('tld', 'рф', '', 'рф', 'TLD');

        $this->assertSame('index.php?rid=5&search_for=a+b%26c%3Dd&tld=%D1%80%D1%84', $toolbar->url());
        $this->assertSame('index.php?rid=5&tld=%D1%80%D1%84', $toolbar->url(array('search_for')));
        $this->assertSame('index.php?rid=7&search_for=a+b%26c%3Dd&tld=%D1%80%D1%84&expand=1',
            $toolbar->url(array(), array('rid' => 7, 'expand' => 1)));
        $this->assertFalse($toolbar->isActive('oid'));
    }

    /*
     * On a server whose arg_separator.output is "&amp;", the list-data URL (stateUrl()) once came out with "&amp;"
     * between its keys, which an address that's escaped when it's printed sends as a key named "amp;is_active", so
     * paging or sorting a list opened in All Statuses fell back to Live (5.01.0 small fixes). The keys are always joined
     * with a plain "&", by the class itself and by every page (_includes/init.inc.php).
     */
    public function testUrlsUseAPlainAmpersandWhateverTheServerSays()
    {
        ini_set('arg_separator.output', '&amp;');
        $toolbar = $this->toolbar();
        $toolbar->addFilter('is_active', 'ALL', 'LIVE', 'All', 'Status');
        $toolbar->addFilter('rid', 5, '', 'A', 'Registrar');
        $this->assertSame('index.php?is_active=ALL&rid=5', $toolbar->url());
        $this->assertSame('index.php?is_active=ALL&rid=5&search_for=&daterange=&start=10',
            $toolbar->stateUrl('search_for', 'daterange', array('start' => 10)));
        $this->assertStringNotContainsString('&amp;', $toolbar->exportUrl());
        // And the app sets the separator for every other URL it builds, such as the lists' data addresses, which add
        // their own keys to stateUrl()'s
        $init = file_get_contents(dirname(__DIR__, 2) . '/_includes/init.inc.php');
        $this->assertStringContainsString("@ini_set('arg_separator.output', '&');", $init);
        // A server can lock the setting, so the lists' data addresses also join their own keys with '&' themselves
        foreach (array('domains/index.php', 'ssl/index.php', 'hosting/index.php', 'subdomains/index.php', 'watch/index.php') as $page) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
            $this->assertMatchesRegularExpression("/http_build_query\\(array\\('layout' => \\\$list_columns->layoutKey\\(\\)[^;]*, '', '&'\\);/", $source, $page);
        }
        // So do their Raw List links and the pager for when JavaScript is off (Layout::listPager())
        foreach (array('domains/index.php', 'ssl/index.php', 'hosting/index.php', 'subdomains/index.php') as $page) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
            $this->assertMatchesRegularExpression("/raw\\.php\\?' \\. http_build_query\\(array\\([^;]*, '', '&'\\);/", $source, $page);
        }
        $this->assertStringContainsString("'length' => \$length), '', '&'), ENT_QUOTES, 'UTF-8');",
            file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Layout.php'));
    }

    public function testStateUrlAlwaysCarriesTheKeywordAndRange()
    {
        $toolbar = $this->toolbar();
        $this->assertSame('index.php?search_for=&daterange=', $toolbar->stateUrl());

        $toolbar->addFilter('rid', 5, '', 'A', 'Registrar');
        $toolbar->addFilter('daterange', '2026-01-01 - 2026-12-31', '', 'Expiring: 2026-01-01 - 2026-12-31');
        $this->assertSame('index.php?rid=5&daterange=2026-01-01+-+2026-12-31&search_for=', $toolbar->stateUrl());
        $this->assertSame('index.php?rid=5&daterange=2026-01-01+-+2026-12-31&search_for=&export_data=1',
            $toolbar->exportUrl());
        $this->assertSame('index.php?rid=5&daterange=2026-01-01+-+2026-12-31&search_for=&start=0',
            $toolbar->stateUrl('search_for', 'daterange', array('start' => 0)));
    }

    public function testKeepOptionAddsAnOptionForAValueTheMenuDoesNotShow()
    {
        $toolbar = $this->toolbar();
        $toolbar->addFilter('rid', 9, '', 'Old <Registrar> & "Co"', 'Registrar');

        $this->assertSame('<option value="9" dir="auto" selected>Old &lt;Registrar&gt; &amp; &quot;Co&quot;</option>',
            $toolbar->keepOption('rid', array(1, 2, 3)));
    }

    public function testKeepOptionAddsNothingWhenTheValueIsShownOrTheFilterIsOff()
    {
        $toolbar = $this->toolbar();
        $toolbar->addFilter('rid', 2, '', 'Registrar B', 'Registrar');

        // compared as text, so an id from the database (a number or a string) matches
        $this->assertSame('', $toolbar->keepOption('rid', array(1, 2, 3)));
        $this->assertSame('', $toolbar->keepOption('rid', array('1', '2')));
        $this->assertSame('', $toolbar->keepOption('oid', array(1)));
    }

    public function testKeepOptionEscapesTheValue()
    {
        $toolbar = $this->toolbar();
        $toolbar->addFilter('tld', '"><b>', '', 'x', 'TLD');

        $this->assertSame('<option value="&quot;&gt;&lt;b&gt;" dir="auto" selected>x</option>', $toolbar->keepOption('tld', array('com')));
    }

    public function testDecode()
    {
        $this->assertSame('Tom\'s <Co> & "Sons"', FilterToolbar::decode('Tom&#039;s &lt;Co&gt; &amp; &quot;Sons&quot;'));
        $this->assertSame('', FilterToolbar::decode(null));
        $this->assertSame('(not found)', FilterToolbar::notFound());
    }

    public function testToolbarShowsEachFilterAsAnEscapedChip()
    {
        $toolbar = $this->toolbar();
        $toolbar->addFilter('rid', 5, '', '<script>x</script>', 'Registrar');
        $toolbar->addFilter('tld', 'de', '', 'de', 'TLD');

        $html = $toolbar->toolbar();

        $this->assertStringContainsString('<span class="domainmod-filter-chip-text">Registrar: <bdi>&lt;script&gt;x&lt;/script&gt;</bdi></span>', $html);
        $this->assertStringNotContainsString('<script>', $html);
        // removing a chip keeps the other filters
        $this->assertStringContainsString('href="index.php?tld=de" aria-label="Remove filter: Registrar: &lt;script&gt;', $html);
        $this->assertStringContainsString('href="index.php?rid=5" aria-label="Remove filter: TLD: de"', $html);
        $this->assertStringContainsString('<span aria-hidden="true">2</span><span class="visually-hidden">(2 active)</span>', $html);
        $this->assertStringContainsString('href="index.php?rid=5&amp;tld=de&amp;expand=1#domain-filters"', $html);
        $this->assertStringContainsString('<a class="domainmod-filter-clear" href="index.php?reset=1">Clear filters</a>', $html);
    }

    public function testToolbarWithoutFiltersHasNoCountOrClearLink()
    {
        $html = $this->toolbar()->toolbar();

        $this->assertStringNotContainsString('badge', $html);
        $this->assertStringNotContainsString('Clear filters', $html);
        $this->assertStringNotContainsString('domainmod-filter-chip', $html);
    }

    public function testTheExpandedToolbarLinksBackWithoutExpand()
    {
        $toolbar = $this->toolbar();
        $toolbar->addFilter('rid', 5, '', 'A', 'Registrar');

        $html = $toolbar->toolbar(true);

        $this->assertStringContainsString('<a class="btn btn-outline-secondary" href="index.php?rid=5"><i class="bi bi-funnel" aria-hidden="true"></i> Hide Filters</a>', $html);
        $this->assertStringNotContainsString('expand=1', $html);
    }

    private function segmentsMenu(FilterToolbar $toolbar, array $options)
    {
        $toolbar->addMenu('segid', 'Segments', 'bi-collection', $options, 'No segments yet',
            array(array('label' => 'Manage Segments', 'url' => '/segments/?a=1&b=2')));
    }

    public function testAMenuSetsItsFilterAndKeepsTheOthers()
    {
        $toolbar = $this->toolbar();
        $toolbar->addFilter('rid', 5, 0, 'A', 'Registrar');
        $toolbar->addFilter('search_for', 'shop', '', '"shop"', 'Keyword Search');
        $toolbar->addFilter('segid', 2, 0, 'Two', 'Segment');
        $toolbar->carry('cff', 'abc');
        $this->segmentsMenu($toolbar, array(2 => 'Two', 3 => 'Tom & <Co>'));

        $html = $toolbar->toolbar();

        // Another segment takes the active one's place, and the active one is ticked
        $this->assertStringContainsString('<a class="dropdown-item" href="index.php?rid=5&amp;search_for=shop&amp;segid=3&amp;cff=abc"><bdi>Tom &amp; &lt;Co&gt;</bdi></a>', $html);
        $this->assertStringContainsString('<a class="dropdown-item active" href="index.php?rid=5&amp;search_for=shop&amp;segid=2&amp;cff=abc" aria-current="true"><i class="bi bi-check-lg" aria-hidden="true"></i> <bdi>Two</bdi></a>', $html);
        $this->assertSame(1, substr_count($html, 'aria-current'));
        $this->assertStringNotContainsString('No segments yet', $html);
        // The link under them, which is also where the button goes without JavaScript
        $this->assertStringContainsString('<a class="dropdown-item" href="/segments/?a=1&amp;b=2">Manage Segments</a>', $html);
        $this->assertStringContainsString('<a class="btn btn-outline-secondary dropdown-toggle" href="/segments/?a=1&amp;b=2" data-bs-toggle="dropdown"', $html);
        // A menu isn't a filter, so it adds no chip and doesn't change the count
        $this->assertSame(3, $toolbar->activeCount());
    }

    public function testALinkIsAButtonAfterFiltersAndBeforeTheChips()
    {
        $toolbar = $this->toolbar();
        $toolbar->addFilter('rid', 5, 0, 'A', 'Registrar');
        $toolbar->addLink('Changes <1>', '/history/?type=watch&a=1', 'bi-clock-history');

        $html = $toolbar->toolbar();

        $link = '<a class="btn btn-outline-secondary" href="/history/?type=watch&amp;a=1"><i class="bi bi-clock-history" aria-hidden="true"></i> Changes &lt;1&gt;</a>';
        $this->assertStringContainsString($link, $html);
        $this->assertLessThan(strpos($html, $link), strpos($html, 'bi-funnel'));
        $this->assertLessThan(strpos($html, 'domainmod-filter-chip'), strpos($html, $link));
        // A link isn't a filter, so it adds no chip and doesn't change the count
        $this->assertSame(1, $toolbar->activeCount());
    }

    // Every list has a Changes button, which opens its type's changes in the Change History: beside the Filters
    // button, or in the page header when the list has nothing to filter yet
    public function testEveryListLinksToItsChanges()
    {
        foreach (array('domains' => 'domain', 'hosting' => 'hosting', 'ssl' => 'ssl', 'watch' => 'watch') as $folder => $type) {
            $source = file_get_contents(DIR_ROOT . '/' . $folder . '/index.php');
            $this->assertArrayHasKey($type, ChangeHistory::ITEM_TYPES);
            $this->assertStringContainsString("\$filter_toolbar->addLink(_('Changes'), \$web_root . '/history/?type=" . $type . "', 'bi-clock-history');",
                $source);
            $this->assertStringContainsString("\$layout->addPageAction(_('Changes'), \$web_root . '/history/?type=" . $type . "', 'bi-clock-history');",
                $source);
        }
        // The header's button is only for a list without the toolbar
        foreach (array('domains', 'hosting', 'ssl') as $folder) {
            $source = file_get_contents(DIR_ROOT . '/' . $folder . '/index.php');
            $this->assertMatchesRegularExpression('/echo \$filter_toolbar->toolbar\(\$filter_expanded\);\s+\$list_toolbar_shown = true;/', $source);
            $this->assertStringContainsString("if (!\$list_toolbar_shown) \$layout->addPageAction(_('Changes')", $source);
        }
    }

    public function testAMenuWithoutOptionsShowsItsEmptyText()
    {
        $toolbar = $this->toolbar();
        $this->segmentsMenu($toolbar, array());

        $html = $toolbar->toolbar();

        $this->assertStringContainsString('<span class="dropdown-item-text">No segments yet</span>', $html);
        $this->assertStringNotContainsString('domainmod-filter-menu-options', $html);
        $this->assertStringContainsString('>Manage Segments</a>', $html);
    }

    public function testAMenuWithNothingActiveTicksNothing()
    {
        $toolbar = $this->toolbar();
        $this->segmentsMenu($toolbar, array(2 => 'Two'));

        $html = $toolbar->toolbar();

        $this->assertStringContainsString('<a class="dropdown-item" href="index.php?segid=2"><bdi>Two</bdi></a>', $html);
        $this->assertStringNotContainsString('aria-current', $html);
        $this->assertStringNotContainsString('dropdown-menu', $this->toolbar()->toolbar());
    }

    // The custom field set's key (cff) goes on every address, and the filters' key (cfk) only on the state ones
    public function testCarriedKeysHaveNoChipAndNoCount()
    {
        $toolbar = $this->toolbar();
        $toolbar->addFilter('rid', 5, 0, 'Registrar');
        $toolbar->addFilter('cf_note', 'x', '', '"x"', 'Note');
        $toolbar->carry('cff', 'abc');
        $toolbar->carryState('cfk', 'def');

        $this->assertSame(2, $toolbar->activeCount());
        $this->assertSame('index.php?rid=5&cf_note=x&cff=abc', $toolbar->url());
        $this->assertSame('index.php?rid=5&cff=abc', $toolbar->url(array('cf_note')));
        $this->assertSame('index.php?rid=5&cf_note=x&cff=abc&search_for=&daterange=&cfk=def', $toolbar->stateUrl());
        $this->assertSame('index.php?rid=5&cf_note=x&cff=abc&search_for=&daterange=&cfk=def&export_data=1', $toolbar->exportUrl());
        // The state without some filters (the custom field ones, for the filter Reload link)
        $this->assertSame('index.php?rid=5&cff=abc&search_for=&daterange=&cfk=def',
            $toolbar->stateUrl('search_for', 'daterange', array(), array('cf_note')));
        $this->assertStringNotContainsString('cfk', $toolbar->toolbar());
        $this->assertSame(array('rid', 'cf_note'), $toolbar->activeKeys());
    }

} //@formatter:on
