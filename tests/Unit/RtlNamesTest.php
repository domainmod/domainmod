<?php
/**
 * /tests/Unit/RtlNamesTest.php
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
 * More right-to-left display slips, seen in Arabic: an asset's name in its list and in a fee page's intro wasn't
 * isolated, so its punctuation could move to the other side (".CSC Corporate Domains, Inc"), and a default badge after
 * it sat on the wrong side. The Renewal Calendar cut a long domain short at its start ("…bblecanopy.com"), and
 * DataTables Responsive's row control still pointed right.
 */
class RtlNamesTest extends TestCase
{
    private static function css()
    {
        return preg_replace('#/\*.*?\*/#s', '', file_get_contents(DIR_ROOT . '/css/base.css'));
    }

    // Each asset list, with the stored names it links to their edit pages
    public static function assetLists()
    {
        return array(
            'account-owners' => array('account-owners.php', array('$row->name')),
            'categories' => array('categories.php', array('$row->name', '$row->stakeholder')),
            'dns' => array('dns.php', array('$row->name')),
            'hosting-accounts' => array('hosting-accounts.php', array('$row->hname', '$row->username', '$row->oname')),
            'hosting-fees' => array('hosting-fees.php', array('$provider_name', '$row->type')),
            'hosting-types' => array('hosting-types.php', array('$row->type')),
            'hosting' => array('hosting.php', array('$row->name')),
            'ip-addresses' => array('ip-addresses.php', array('$row->name', '$row->ip', '$row->rdns')),
            'registrar-accounts' => array('registrar-accounts.php', array('$row->rname', '$row->username', '$row->oname')),
            'registrar-fees' => array('registrar-fees.php', array('$registrar_name')),
            'registrars' => array('registrars.php', array('$row->rname')),
            'ssl-accounts' => array('ssl-accounts.php', array('$row->sslpname', '$row->username', '$row->oname')),
            'ssl-provider-fees' => array('ssl-provider-fees.php', array('$ssl_provider_name', '$row->type')),
            'ssl-providers' => array('ssl-providers.php', array('$row->name')),
            'ssl-types' => array('ssl-types.php', array('$row->type')),
        );
    }

    #[DataProvider('assetLists')]
    public function testAssetNamesAreIsolated($file, array $names)
    {
        $source = file_get_contents(DIR_ROOT . '/assets/' . $file);
        foreach ($names as $name) {
            $this->assertMatchesRegularExpression('#<a href="edit/[^"]*"><bdi><\?php echo ' . preg_quote($name, '#') . '; \?></bdi></a>#', $source, $name);
        }
        // No name links to its edit page without it
        $this->assertDoesNotMatchRegularExpression('#<a href="edit/[^"]*"><\?php echo \$(?!row->(number_of_servers|tld);)[a-z_>-]+; \?></a>#', $source);
    }

    // A cell that starts with an isolated name keeps the page's direction, so a badge after the name follows it
    public function testACellStartingWithAnIsolatedNameKeepsThePageDirection()
    {
        $this->assertMatchesRegularExpression('/\[dir="rtl"\] :is\(#domains-main, #ssl-main, #hosting-main, #watch-main, #history-main, \.domainmod-dense-table\) > tbody > tr >\s*td:has\(> a:first-child > bdi:only-child\) \{\s*unicode-bidi: isolate;\s*\}/', self::css());
    }

    // The calendar's name is cut short in its own text's direction, so a left-to-right name loses its end
    public function testTheCalendarCutsANameShortAtItsEnd()
    {
        $css = self::css();
        $this->assertMatchesRegularExpression('/\[dir="rtl"\] \.domainmod-calendar li\.text-truncate \{\s*display: flex;[^}]*\}/', $css);
        $this->assertMatchesRegularExpression('/\[dir="rtl"\] \.domainmod-calendar li\.text-truncate > a \{\s*display: flex;\s*min-width: 0;\s*\}/', $css);
        $this->assertMatchesRegularExpression('/\[dir="rtl"\] \.domainmod-calendar li\.text-truncate > a > bdi \{\s*min-width: 0;\s*overflow: hidden;\s*text-overflow: ellipsis;\s*\}/', $css);
        $page = file_get_contents(DIR_ROOT . '/reporting/renewal-calendar.php');
        // The link is the item's own child, and the name the link's, as the rules above need
        $this->assertMatchesRegularExpression('#<li class="text-truncate"><i class="bi [^"]*" aria-hidden="true"></i> <a href="[^"]*" title="[^"]*"><span class="visually-hidden">.*?</span>(<\?php echo \$item\[\'reissue\'\] .*? \?>)?<bdi><\?php echo \$html\(\$item\[\'name\'\]\); \?></bdi></a></li>#', $page);
    }

    // A closed row's Responsive control points left, and an open row's is left pointing down
    public function testTheResponsiveRowControlIsTurnedRound()
    {
        $css = self::css();
        $this->assertMatchesRegularExpression('/\[dir="rtl"\] table\.dataTable\.dtr-inline\.collapsed > tbody > tr:not\(\.dtr-expanded\) > :is\(td, th\)\.dtr-control::before,\s*\[dir="rtl"\] table\.dataTable\.dtr-column > tbody > tr:not\(\.dtr-expanded\) > :is\(td, th\):is\(\.dtr-control, \.control\)::before \{\s*border-left: 0 solid transparent;\s*border-right: calc\(var\(--dtr-control-triangle_size\) \* 2\) solid var\(--dtr-control-triangle_color\);\s*\}/', $css);
        $this->assertMatchesRegularExpression('/\[dir="rtl"\] table\.dataTable\.dtr-inline\.collapsed > tbody > tr > :is\(td, th\)\.dtr-control::before \{\s*margin-right: 0;\s*margin-left: \.5em;\s*\}/', $css);
    }

} //@formatter:on
