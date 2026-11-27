<?php
/**
 * /tests/Unit/ReportTypesTest.php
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

use DomainMOD\Layout;
use DomainMOD\ReportTypes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * The Reporting page's reports that come in one per type (Upcoming Renewals, Registrar and Provider Fees, and At-Risk
 * Renewals): each group's pages, the switch's links and what they carry across, the remembered type, the switch's
 * markup, and that each of the nine pages remembers its type only when it's drawn.
 */
class ReportTypesTest extends TestCase
{
    private $session;

    protected function setUp(): void
    {
        if (!defined('WEB_ROOT')) define('WEB_ROOT', '');
        $this->session = $_SESSION ?? null;
        $_SESSION = array();
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session ?? array();
    }

    public function testEachGroupListsItsPagesInTheUsualOrder()
    {
        foreach (array('renewals', 'fees', 'atrisk') as $group) {
            $this->assertSame(array('domains', 'hosting', 'ssl'), ReportTypes::types($group, true), $group);
            $this->assertSame(array('domains', 'ssl'), ReportTypes::types($group, false), $group);
        }
        $this->assertSame(array(), ReportTypes::types('costs', true));
        $this->assertSame('/reporting/hosting/provider-fees.php', ReportTypes::GROUPS['fees']['hosting']);
        $this->assertSame('/reporting/ssl/at-risk.php', ReportTypes::GROUPS['atrisk']['ssl']);
    }

    public function testTheRenewalWindowAndTheFeesScopeCarryAcross()
    {
        $this->assertSame('/reporting/ssl/upcoming-renewals.php?days=30', ReportTypes::url('renewals', 'domains', 'ssl', array('days' => 30)));
        $this->assertSame('/reporting/hosting/provider-fees.php?all=1', ReportTypes::url('fees', 'ssl', 'hosting', array('all' => 1)));
        $this->assertSame('/reporting/domains/registrar-fees.php?all=0', ReportTypes::url('fees', 'hosting', 'domains', array('all' => 0)));
        // Nothing else goes across, and a value that isn't a single value is dropped
        $this->assertSame('/reporting/ssl/upcoming-renewals.php?days=60', ReportTypes::url('renewals', 'hosting', 'ssl', array('days' => 60, 'export_data' => 1)));
        $this->assertSame('/reporting/ssl/provider-fees.php', ReportTypes::url('fees', 'domains', 'ssl', array('all' => array('1'))));
        $this->assertSame('', ReportTypes::url('fees', 'domains', 'watch', array()));
    }

    public static function showCases()
    {
        return array(
            'overdue everywhere' => array('domains', 'ssl', 'overdue', '/reporting/ssl/at-risk.php?show=overdue'),
            'no fee everywhere' => array('hosting', 'domains', 'nofee', '/reporting/domains/at-risk.php?show=nofee'),
            'expiring between hosting and ssl' => array('hosting', 'ssl', 'expiring', '/reporting/ssl/at-risk.php?show=expiring'),
            'expiring has no domains group' => array('ssl', 'domains', 'expiring', '/reporting/domains/at-risk.php'),
            'auto-renewal is domains only' => array('domains', 'hosting', 'autorenew', '/reporting/hosting/at-risk.php'),
            'lock is domains only' => array('domains', 'ssl', 'lock', '/reporting/ssl/at-risk.php'),
            'confirm is hosting only' => array('hosting', 'domains', 'confirm', '/reporting/domains/at-risk.php'),
            'domain problem is ssl only' => array('ssl', 'hosting', 'domain', '/reporting/hosting/at-risk.php'),
        );
    }

    #[DataProvider('showCases')]
    public function testAnAtRiskGroupCarriesAcrossOnlyWhenBothTypesHaveIt($from, $to, $show, $expected)
    {
        $this->assertSame($expected, ReportTypes::url('atrisk', $from, $to, array('show' => $show)));
    }

    public function testThePagesOwnTypeKeepsEveryValue()
    {
        $this->assertSame('/reporting/domains/at-risk.php?show=lock', ReportTypes::url('atrisk', 'domains', 'domains', array('show' => 'lock')));
        $this->assertSame('/reporting/hosting/at-risk.php?show=confirm', ReportTypes::url('atrisk', 'hosting', 'hosting', array('show' => 'confirm')));
        $this->assertSame('/reporting/domains/at-risk.php', ReportTypes::url('atrisk', 'domains', 'domains', array()));
    }

    public function testTheRememberedTypeAndItsFallbacks()
    {
        $this->assertSame('domains', ReportTypes::remembered('renewals', true));
        ReportTypes::remember('renewals', 'ssl');
        ReportTypes::remember('fees', 'hosting');
        $this->assertSame('ssl', ReportTypes::remembered('renewals', true));
        $this->assertSame('hosting', ReportTypes::remembered('fees', true));
        $this->assertSame('domains', ReportTypes::remembered('atrisk', true));
        // Hosting falls back to Domains while the hosting tables don't exist
        $this->assertSame('domains', ReportTypes::remembered('fees', false));
        // Unknown groups and types aren't stored
        ReportTypes::remember('renewals', 'watch');
        ReportTypes::remember('costs', 'ssl');
        $this->assertSame(array('renewals' => 'ssl', 'fees' => 'hosting'), $_SESSION[ReportTypes::SESSION_KEY]);
        // A saved value that isn't one of the group's types, or a session value that isn't an array, opens Domains
        $_SESSION[ReportTypes::SESSION_KEY]['atrisk'] = 'watch';
        $this->assertSame('domains', ReportTypes::remembered('atrisk', true));
        $_SESSION[ReportTypes::SESSION_KEY] = 'ssl';
        $this->assertSame('domains', ReportTypes::remembered('renewals', true));
        ReportTypes::remember('atrisk', 'ssl');
        $this->assertSame(array('atrisk' => 'ssl'), $_SESSION[ReportTypes::SESSION_KEY]);
    }

    public function testTheSwitchMarksTheCurrentTypeAndLinksTheOthers()
    {
        $html = (new Layout())->reportTypeSwitch('renewals', 'hosting', array('days' => 60), true);

        $this->assertStringContainsString('role="group" aria-label="Show"', $html);
        $this->assertSame(3, substr_count($html, '<a href="'));
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/domains/upcoming-renewals.php?days=60" class="btn btn-sm btn-outline-secondary">Domains</a>', $html);
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/hosting/upcoming-renewals.php?days=60" class="btn btn-sm btn-danger active" aria-current="true">Hosting Services</a>', $html);
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/ssl/upcoming-renewals.php?days=60" class="btn btn-sm btn-outline-secondary">SSL Certificates</a>', $html);
        $this->assertLessThan(strpos($html, 'SSL Certificates'), strpos($html, 'Hosting Services'));
    }

    public function testTheSwitchEscapesItsLinksAndLeavesOutHostingBeforeTheTables()
    {
        $html = (new Layout())->reportTypeSwitch('atrisk', 'domains', array('show' => '"><b>'), false);

        $this->assertSame(2, substr_count($html, '<a href="'));
        $this->assertStringNotContainsString('Hosting Services', $html);
        $this->assertStringNotContainsString('"><b>', $html);
        $this->assertStringContainsString('show=%22%3E%3Cb%3E', $html);

    }

    public function testTheSwitchIsLeftOutWithOnlyOneType()
    {
        $this->assertSame('', (new Layout())->reportTypeSwitch('costs', 'domains', array(), true));
    }

    public static function pages()
    {
        $pages = array();
        foreach (ReportTypes::GROUPS as $group => $types) {
            foreach ($types as $type => $path) $pages[$path] = array($group, $type, ltrim($path, '/'));
        }
        return $pages;
    }

    /*
     * Each page remembers its type only when it's drawn: after its export (an export with no rows falls through to the
     * page, so the check is on $export_data, not on the export having run) and after any redirect, and it draws the
     * switch after the header, outside its export
     */
    #[DataProvider('pages')]
    public function testEachPageRemembersItsTypeOnlyWhenItsDrawn($group, $type, $path)
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
        $remember = "if (\$export_data !== 1) DomainMOD\\ReportTypes::remember('$group', '$type');";

        $this->assertSame(1, substr_count($source, $remember));
        $this->assertSame(1, substr_count($source, 'ReportTypes::remember('));
        $this->assertLessThan(strpos($source, "require_once DIR_INC . '/doctype.inc.php';"), strpos($source, $remember));
        $this->assertGreaterThan(strrpos($source, '$export->closeFile('), strpos($source, $remember));
        if (strpos($source, "header('Location:") !== false) {
            $this->assertGreaterThan(strpos($source, "header('Location:"), strpos($source, $remember));
        }
        // The switch passes the page's own checked settings, so switching keeps them
        $query = array('renewals' => "array('days' => \$days)", 'fees' => "array('all' => \$all == \"1\" ? 1 : 0)",
            'atrisk' => "\$show === 'all' ? array() : array('show' => \$show)");
        $switch = "\$layout->reportTypeSwitch('$group', '$type', ";
        $this->assertSame(1, substr_count($source, $switch));
        $this->assertSame(1, substr_count($source, $switch . $query[$group] . ', $hosting_available)'));
        $this->assertGreaterThan(strpos($source, "require_once DIR_INC . '/layout/header.inc.php';"), strpos($source, $switch));
    }

    // The fee pages pass their scope as 0 or 1 (never the raw value), and every fee page turns an array into no value
    public function testTheFeePagesPassTheirScopeAsZeroOrOne()
    {
        foreach (ReportTypes::GROUPS['fees'] as $path) {
            $source = file_get_contents(dirname(__DIR__, 2) . $path);
            $this->assertStringContainsString("array('all' => \$all == \"1\" ? 1 : 0)", $source, $path);
            $this->assertStringContainsString("\$all = is_string(\$all) ? \$all : '';", $source, $path);
        }
    }

    // The Reporting page has one tile per group, opening the remembered type, with Price Comparisons and Costs unchanged
    public function testTheReportingPageHasOneTilePerGroup()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/reporting/index.php');
        foreach (ReportTypes::GROUPS as $types) {
            foreach ($types as $path) $this->assertStringNotContainsString("'" . $path, $source);
        }
        foreach (array('renewals', 'fees', 'atrisk') as $group) {
            $this->assertSame(1, substr_count($source, "ReportTypes::remembered('$group', \$hosting_available)"));
        }
        // Each tile opens its own group's remembered type, with that group's title and that type's label in the same call
        $tiles = array('renewals' => array("array()", "_('Upcoming Renewals')"),
            'fees' => array("array('all' => 0)", "_('Registrar and Provider Fees')"),
            'atrisk' => array("array()", "_('At-Risk Renewals')"));
        foreach ($tiles as $group => $tile) {
            $call = 'landingTile(DomainMOD\\ReportTypes::url(' . "'$group', " . '$' . $group . '_type, $' . $group . '_type, ' . $tile[0] . '), ' . $tile[1] . ', ';
            $this->assertSame(1, substr_count($source, "ReportTypes::url('$group', "), $group);
            $this->assertSame(1, substr_count($source, $call), $group);
            $at = strpos($source, $call);
            $line = substr($source, $at, strpos($source, "\n", $at) - $at);
            $this->assertStringContainsString(', DomainMOD\\ReportTypes::label($' . $group . '_type))', $line, $group);
        }
        $this->assertStringContainsString("_('TLD Price Comparison')", $source);
        $this->assertStringContainsString("_('SSL Price Comparison')", $source);
        $this->assertStringContainsString("landingLinks(_('All Costs by:')", $source);
    }

    public function testTheLandingPageHasOneRecentChangesTileForEveryType(): void
    {
        // The tile opens the Change History for every type, and the page's Type filter narrows it to one
        $source = file_get_contents(dirname(__DIR__, 2) . '/reporting/index.php');
        $this->assertSame(1, substr_count($source, "landingTile('/history/', _('Recent Changes'), \$changes_description, "));
        $this->assertStringNotContainsString('/history/?type=', $source);
        $this->assertStringNotContainsString("_('Recent Domain Changes')", $source);
        $this->assertSame(1, substr_count($source, "'/history/'"));
        // Hosting services and watched domains are named only while each is there to change
        $branches = array("if (\$hosting_available && \$watch_enabled) {" => array(true, true),
            "} elseif (\$hosting_available) {" => array(true, false),
            "} elseif (\$watch_enabled) {" => array(false, true),
            "} else {\n        \$changes_description" => array(false, false));
        // The description is worked out before the tile that shows it
        $block_start = strpos($source, '$watch_enabled = DomainMOD\\WatchList::isEnabled();');
        $tile_start = strpos($source, "landingTile('/history/'");
        $this->assertNotFalse($block_start);
        $this->assertGreaterThan($block_start, $tile_start);
        $block = substr($source, $block_start, $tile_start - $block_start);
        foreach ($branches as $branch => $names) {
            $start = strpos($block, $branch);
            $this->assertNotFalse($start, $branch);
            $line = substr($block, $start, strpos($block, ';', $start) - $start);
            $this->assertStringContainsString('$changes_description = _(', $line);
            $this->assertSame($names[0], str_contains($line, 'hosting services'), $branch);
            $this->assertSame($names[1], str_contains($line, 'watched domains'), $branch);
        }
    }

} //@formatter:on
