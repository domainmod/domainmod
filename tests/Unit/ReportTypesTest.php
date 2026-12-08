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
 * Renewals, each with a menu card listing its types, and the cost reports, with All Costs first): each group's pages,
 * the switch's links and what they carry across, the menu cards' links, the switch's markup, and that each of the nine
 * pages with a menu card, and the cost reports, draw their switch once, after the header.
 */
class ReportTypesTest extends TestCase
{
    // The groups with a menu card on the Reporting page, listing their types
    const MENU_GROUPS = array('renewals', 'fees', 'atrisk');

    // Each cost report's groupings (Domains' Hosting Service only once the 5.0.0 database update has added its links)
    const COST_GROUPINGS = array(
        'all' => array('category', 'ip-address', 'month', 'owner'),
        'domains' => array('category', 'dns', 'service', 'ip-address', 'month', 'owner', 'registrar', 'tld'),
        'hosting' => array('category', 'ip-address', 'month', 'owner', 'provider', 'type'),
        'ssl' => array('category', 'domain', 'ip-address', 'month', 'owner', 'provider', 'type'));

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
        foreach (array('fees', 'atrisk') as $group) {
            $this->assertSame(array('domains', 'hosting', 'ssl'), ReportTypes::types($group, true), $group);
            $this->assertSame(array('domains', 'ssl'), ReportTypes::types($group, false), $group);
        }
        // Upcoming Renewals starts with the All Renewals report, as the cost reports start with All Costs
        $this->assertSame(array('all', 'domains', 'hosting', 'ssl'), ReportTypes::types('renewals', true));
        $this->assertSame(array('all', 'domains', 'ssl'), ReportTypes::types('renewals', false));
        $this->assertSame(array('all', 'domains', 'hosting', 'ssl'), ReportTypes::types('costs', true));
        $this->assertSame(array('all', 'domains', 'ssl'), ReportTypes::types('costs', false));
        $this->assertSame(array(), ReportTypes::types('sales', true));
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

    // Each menu card lists its group's types in order, opening each type's page, with the type's name, its report's own
    // title for screen readers, and its icon, and leaves out Hosting until the hosting tables exist
    public function testEachMenuListsItsTypesWithTheirReportsTitles()
    {
        $this->assertSame(array(
            array('/reporting/domains/registrar-fees.php?all=0', 'Domains', 'Domain Fees', 'bi-globe2'),
            array('/reporting/hosting/provider-fees.php?all=0', 'Hosting Services', 'Hosting Fees', 'bi-hdd-rack'),
            array('/reporting/ssl/provider-fees.php?all=0', 'SSL Certificates', 'SSL Fees', 'bi-lock')),
            ReportTypes::menu('fees', true, array('all' => 0)));
        $this->assertSame(array(
            array('/reporting/domains/at-risk.php', 'Domains', 'At-Risk Domains Report', 'bi-globe2'),
            array('/reporting/ssl/at-risk.php', 'SSL Certificates', 'At-Risk SSL Certificates Report', 'bi-lock')),
            ReportTypes::menu('atrisk', false));
        // The cost reports' menu starts with All, as their switch does
        $this->assertSame(array(
            array('/reporting/costs.php', 'All', 'All Costs', 'bi-layers'),
            array('/reporting/domains/costs.php', 'Domains', 'Domain Costs', 'bi-globe2'),
            array('/reporting/hosting/costs.php', 'Hosting Services', 'Hosting Costs', 'bi-hdd-rack'),
            array('/reporting/ssl/costs.php', 'SSL Certificates', 'SSL Costs', 'bi-lock')),
            ReportTypes::menu('costs', true));
        // The Renewal Calendar's menu opens the calendar showing All or one type
        $this->assertSame(array(
            array('/reporting/renewal-calendar.php?show=all', 'All', 'Renewal Calendar: All', 'bi-layers'),
            array('/reporting/renewal-calendar.php?show=domains', 'Domains', 'Renewal Calendar: Domains', 'bi-globe2'),
            array('/reporting/renewal-calendar.php?show=ssl', 'SSL Certificates', 'Renewal Calendar: SSL Certificates', 'bi-lock')),
            ReportTypes::calendarMenu(false));
        $this->assertSame(4, count(ReportTypes::calendarMenu(true)));
        $this->assertStringContainsString("\$show_choices", file_get_contents(dirname(__DIR__, 2) . '/reporting/renewal-calendar.php'));
        // Every type in every menu has its report's title, which is the title its own page shows
        $root = dirname(__DIR__, 2);
        foreach (self::MENU_GROUPS as $group) {
            foreach (ReportTypes::types($group, true) as $type) {
                $title = ReportTypes::title($group, $type);
                $this->assertNotSame('', $title, "$group $type");
                $settings = basename(ReportTypes::GROUPS[$group][$type], '.php');
                $found = false;
                foreach (glob($root . '/_includes/settings/reporting-*.inc.php') as $file) {
                    if (strpos(file_get_contents($file), "\$page_title = _('$title');") !== false) $found = true;
                }
                $this->assertTrue($found, "$group $type ($settings)");
            }
        }
    }

    public function testTheSwitchMarksTheCurrentTypeAndLinksTheOthers()
    {
        $html = (new Layout())->reportTypeSwitch('renewals', 'hosting', array('days' => 60), true);

        $this->assertStringContainsString('role="group" aria-label="Show"', $html);
        $this->assertSame(4, substr_count($html, '<a href="'));
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/upcoming-renewals.php?days=60" class="btn btn-sm btn-outline-secondary">All</a>', $html);
        $this->assertLessThan(strpos($html, '>Domains<'), strpos($html, '>All<'));
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/domains/upcoming-renewals.php?days=60" class="btn btn-sm btn-outline-secondary">Domains</a>', $html);
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/hosting/upcoming-renewals.php?days=60" class="btn btn-sm btn-danger active" aria-current="true">Hosting Services</a>', $html);
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/ssl/upcoming-renewals.php?days=60" class="btn btn-sm btn-outline-secondary">SSL Certificates</a>', $html);
        $this->assertLessThan(strpos($html, 'SSL Certificates'), strpos($html, 'Hosting Services'));
    }

    // The All Renewals report (Greg's choices, 2026-12-04): first in the Upcoming Renewals group, with its own title, and
    // the window carried to and from it like any other type's
    public function testTheAllRenewalsReportCarriesTheWindowBothWays()
    {
        $this->assertSame('/reporting/upcoming-renewals.php', ReportTypes::GROUPS['renewals']['all']);
        $this->assertSame('All Renewals Report', ReportTypes::title('renewals', 'all'));
        foreach (array('domains', 'hosting', 'ssl') as $type) {
            $this->assertSame(ReportTypes::GROUPS['renewals'][$type] . '?days=30', ReportTypes::url('renewals', 'all', $type, array('days' => 30)), $type);
            $this->assertSame('/reporting/upcoming-renewals.php?days=60', ReportTypes::url('renewals', $type, 'all', array('days' => 60)), $type);
        }
        $this->assertSame('/reporting/upcoming-renewals.php?days=90', ReportTypes::url('renewals', 'all', 'all', array('days' => 90)));
        $this->assertSame(array(
            array('/reporting/upcoming-renewals.php', 'All', 'All Renewals Report', 'bi-layers'),
            array('/reporting/domains/upcoming-renewals.php', 'Domains', 'Domain Renewals Report', 'bi-globe2'),
            array('/reporting/ssl/upcoming-renewals.php', 'SSL Certificates', 'SSL Renewals Report', 'bi-lock')),
            ReportTypes::menu('renewals', false));
        $this->assertSame(4, count(ReportTypes::menu('renewals', true)));
        // The Renewal Calendar's card keeps its links: All once, then each type
        $this->assertSame(array('/reporting/renewal-calendar.php?show=all', '/reporting/renewal-calendar.php?show=domains',
            '/reporting/renewal-calendar.php?show=hosting', '/reporting/renewal-calendar.php?show=ssl'),
            array_column(ReportTypes::calendarMenu(true), 0));
        $html = (new Layout())->reportTypeSwitch('renewals', 'all', array('days' => 30), false);
        $this->assertSame(3, substr_count($html, '<a href="'), 'All, Domains, and SSL Certificates before the hosting tables');
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/upcoming-renewals.php?days=30" class="btn btn-sm btn-danger active" aria-current="true">All</a>', $html);
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/ssl/upcoming-renewals.php?days=30" class="btn btn-sm btn-outline-secondary">SSL Certificates</a>', $html);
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
        $this->assertSame('', (new Layout())->reportTypeSwitch('sales', 'domains', array(), true));
    }

    public static function pages()
    {
        $pages = array();
        foreach (self::MENU_GROUPS as $group) {
            foreach (ReportTypes::GROUPS[$group] as $type => $path) $pages[$path] = array($group, $type, ltrim($path, '/'));
        }
        return $pages;
    }

    // Each page draws the switch after the header, outside its export, with its own checked settings, and remembers
    // nothing
    #[DataProvider('pages')]
    public function testEachPageDrawsItsSwitchAfterTheHeader($group, $type, $path)
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
        $this->assertStringNotContainsString('ReportTypes::remember', $source);
        // The switch passes the page's own checked settings, so switching keeps them
        $query = array('renewals' => "array('days' => \$days)", 'fees' => "array('all' => \$all == \"1\" ? 1 : 0)",
            'atrisk' => "\$show === 'all' ? array() : array('show' => \$show)");
        $switch = "\$layout->reportTypeSwitch('$group', '$type', ";
        $this->assertSame(1, substr_count($source, $switch));
        $this->assertSame(1, substr_count($source, $switch . $query[$group] . ', $hosting_available)'));
        $this->assertGreaterThan(strpos($source, "require_once DIR_INC . '/layout/header.inc.php';"), strpos($source, $switch));
        if (strpos($source, '$export->closeFile(') !== false) {
            $this->assertGreaterThan(strrpos($source, '$export->closeFile('), strpos($source, $switch));
        }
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

    // The Reporting page has one menu card per group, listing its types (Greg's choice, 2026-11-26), with no report
    // addresses of its own and nothing remembered
    public function testTheReportingPageHasOneMenuPerGroup()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/reporting/index.php');
        foreach (self::MENU_GROUPS as $group) {
            foreach (ReportTypes::GROUPS[$group] as $path) $this->assertStringNotContainsString("'" . $path, $source);
        }
        $menus = array('renewals' => array("_('Upcoming Renewals')", "DomainMOD\\ReportTypes::menu('renewals', \$hosting_available)"),
            'fees' => array("_('Registrar and Provider Fees')", "DomainMOD\\ReportTypes::menu('fees', \$hosting_available, array('all' => 0))"),
            'atrisk' => array("_('At-Risk Renewals')", "DomainMOD\\ReportTypes::menu('atrisk', \$hosting_available)"),
            'costs' => array("_('Total Costs')", "DomainMOD\\ReportTypes::menu('costs', \$hosting_available)"));
        foreach ($menus as $group => $menu) {
            $this->assertSame(1, substr_count($source, "ReportTypes::menu('$group', "), $group);
            $at = strpos($source, 'landingLinks(' . $menu[0] . ', ');
            $this->assertNotFalse($at, $group);
            $line = substr($source, $at, strpos($source, "\n", $at) - $at);
            $this->assertStringContainsString($menu[1], $line, $group);
        }
        $this->assertStringContainsString("_('TLD Price Comparison')", $source);
        $this->assertStringContainsString("_('SSL Price Comparison')", $source);
        $this->assertStringNotContainsString('ReportTypes::label(', $source);
        $this->assertStringNotContainsString('ReportTypes::remember', $source);
    }

    // The Reporting page holds reports only (Greg's choice, 2026-11-26): the Change History is on the main menu, so the
    // page doesn't repeat it with a Recent Changes tile
    public function testTheReportingPageLeavesTheChangeHistoryToTheMainMenu(): void
    {
        $root = dirname(__DIR__, 2);
        $source = file_get_contents($root . '/reporting/index.php');
        $this->assertStringNotContainsString('/history/', $source);
        $this->assertStringNotContainsString("_('Recent Changes')", $source);
        $this->assertStringNotContainsString("_('Recent Domain Changes')", $source);
        $this->assertStringContainsString('/history/', file_get_contents($root . '/_includes/layout/menu-main.inc.php'));
    }

    // Every cost report is in the Reporting page's Costs section (Greg's choice, 2026-11-26), after Needs Attention and
    // Renewals (Greg's choice, 2026-11-27, so what needs action comes first): Total Costs, the fees report, and the price
    // comparisons, each as a menu card. Domain Investing comes last (Greg's choice, 2026-12-06), with the Domains for
    // Sale, Profit and Loss, and Renew or Drop tiles. Renewals holds two menu cards, and Needs Attention holds At-Risk
    // Renewals' menu card and the Potential Problems tile.
    public function testTheReportingPageGroupsEveryCostReportUnderCosts(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/reporting/index.php');
        preg_match_all('~<h2 class="h5[^"]*"><\?php echo _\(\'([^\']+)\'\); \?></h2>~', $source, $matches);
        $this->assertSame(array('Needs Attention', 'Renewals', 'Costs', 'Domain Investing'), $matches[1]);
        $start = strpos($source, "_('Costs'); ?></h2>");
        $costs = substr($source, $start, strpos($source, "_('Domain Investing'); ?></h2>") - $start);
        $last = -1;
        foreach (array("->landingLinks(_('Total Costs')", "->landingLinks(_('Registrar and Provider Fees')",
            "->landingLinks(_('Price Comparisons')") as $item) {
            $at = strpos($costs, $item);
            $this->assertNotFalse($at, $item);
            $this->assertGreaterThan($last, $at, $item);
            $last = $at;
        }
        $this->assertSame(3, substr_count($costs, '->landingLinks('));
        $this->assertSame(1, substr_count($costs, "->landingLinks(_('Total Costs'), _('By category, IP address, month, owner, and more'), \$with_figures(DomainMOD\\ReportTypes::menu('costs', \$hosting_available),"));
        // and no tiles: Domains for Sale, Profit and Loss, and Renew or Drop (all from 5.01.0) are Domain Investing's, in
        // that order, and the section is drawn only when any of those tiles is there
        $this->assertSame(0, substr_count($costs, '->landingTile('));
        $investing = substr($source, strpos($source, "_('Domain Investing'); ?></h2>"));
        $this->assertSame(3, substr_count($investing, '->landingTile('));
        $this->assertSame(0, substr_count($investing, '->landingLinks('));
        $for_sale = strpos($investing, "->landingTile('/domains/for-sale.php', _('Domains for Sale')");
        $this->assertNotFalse($for_sale);
        $profit_loss = strpos($investing, "->landingTile('/reporting/domains/profit-loss.php', _('Profit and Loss')");
        $this->assertGreaterThan($for_sale, $profit_loss);
        $this->assertGreaterThan($profit_loss, strpos($investing, "->landingTile('/domains/renew-or-drop.php?days='"));
        // Renew or Drop's line counts the undecided domains, in the singular or the plural
        $this->assertStringContainsString("ngettext('%1\$s undecided domain, overdue or due in the next %2\$s days', '%1\$s undecided domains, overdue or due in the next %2\$s days', \$undecided_count)", $investing);
        $this->assertStringContainsString("if (\$for_sale_count !== null || \$profit_loss !== null || \$undecided_count !== null) { ?>\n<h2 class=\"h5 mt-4 mb-3\"><?php echo _('Domain Investing'); ?></h2>", $source);
        $start = strpos($source, "_('Needs Attention'); ?></h2>");
        $attention = substr($source, $start, strpos($source, "_('Renewals'); ?></h2>") - $start);
        $this->assertSame(1, substr_count($attention, "->landingLinks(_('At-Risk Renewals')"));
        $this->assertSame(1, substr_count($attention, '->landingTile('));
        $this->assertStringContainsString("_('Potential Problems')", $attention);
        // Renewals holds the Upcoming Renewals and Renewal Calendar menu cards, and no tiles
        $start = strpos($source, "_('Renewals'); ?></h2>");
        $renewals = substr($source, $start, strpos($source, "_('Costs'); ?></h2>") - $start);
        $this->assertSame(1, substr_count($renewals, "->landingLinks(_('Renewal Calendar'), _('What renews on each day'), DomainMOD\\ReportTypes::calendarMenu(\$hosting_available), "));
        $this->assertSame(1, substr_count($renewals, "->landingLinks(_('Upcoming Renewals')"));
        // Upcoming Renewals comes first, since its figures are what to act on (Greg's choice, 2026-11-27)
        $this->assertLessThan(strpos($renewals, "->landingLinks(_('Renewal Calendar')"), strpos($renewals, "->landingLinks(_('Upcoming Renewals')"));
        $this->assertSame(0, substr_count($renewals, '->landingTile('));
        $this->assertSame(6, substr_count($source, '->landingLinks('));
    }

    public function testTheCostReportsStartWithAll()
    {
        $this->assertSame('All', ReportTypes::label('all'));
        $this->assertSame('/reporting/costs.php', ReportTypes::GROUPS['costs']['all']);
        $this->assertSame('/reporting/ssl/costs.php', ReportTypes::GROUPS['costs']['ssl']);
        $this->assertSame(array('category', 'ip-address', 'month', 'owner'), ReportTypes::SHARED_GROUPS);
    }

    // Every grouping of every cost report, opened on each other type: the four every type has go across, and the rest
    // (such as Hosting's Service Type or Provider, which SSL has under the same names) open Category
    public static function costGroupings()
    {
        $cases = array();
        foreach (self::COST_GROUPINGS as $from => $keys) {
            foreach (array_keys(self::COST_GROUPINGS) as $to) {
                if ($to === $from) continue;
                foreach ($keys as $key) {
                    $expected = in_array($key, array('category', 'ip-address', 'month', 'owner'), true) ? $key : 'category';
                    $cases["$from $key to $to"] = array($from, $to, $key, $expected);
                }
            }
        }
        return $cases;
    }

    #[DataProvider('costGroupings')]
    public function testACostGroupingGoesAcrossOnlyWhenEveryTypeHasIt($from, $to, $key, $expected)
    {
        $this->assertSame(ReportTypes::GROUPS['costs'][$to] . '?group=' . $expected,
            ReportTypes::url('costs', $from, $to, array('group' => $key)));
    }

    // The date range goes to a section's report with any grouping, and to All Costs only with Month, its one grouping
    // that takes dates. The page it opens still checks the range itself.
    public function testTheCostReportsCarryTheirRangeOnlyWhereItsUsed()
    {
        $range = array('daterange' => '2026-01-01 - 2026-06-30');
        $this->assertSame('/reporting/ssl/costs.php?group=category&daterange=2026-01-01+-+2026-06-30',
            ReportTypes::url('costs', 'domains', 'ssl', array('group' => 'tld') + $range));
        $this->assertSame('/reporting/hosting/costs.php?group=owner&daterange=2026-01-01+-+2026-06-30',
            ReportTypes::url('costs', 'ssl', 'hosting', array('group' => 'owner') + $range));
        $this->assertSame('/reporting/domains/costs.php?group=month&daterange=2026-01-01+-+2026-06-30',
            ReportTypes::url('costs', 'all', 'domains', array('group' => 'month') + $range));
        $this->assertSame('/reporting/costs.php?group=month&daterange=2026-01-01+-+2026-06-30',
            ReportTypes::url('costs', 'domains', 'all', array('group' => 'month') + $range));
        // All Costs' other groupings take no dates, so it opens with every date
        $this->assertSame('/reporting/costs.php?group=category', ReportTypes::url('costs', 'domains', 'all', array('group' => 'category') + $range));
        $this->assertSame('/reporting/costs.php?group=category', ReportTypes::url('costs', 'ssl', 'all', array('group' => 'type') + $range));
        $this->assertSame('/reporting/costs.php?group=owner', ReportTypes::url('costs', 'hosting', 'all', array('group' => 'owner') + $range));
        // Without a range, only the grouping goes
        $this->assertSame('/reporting/domains/costs.php?group=category', ReportTypes::url('costs', 'all', 'domains', array('group' => 'category')));
    }

    // A cost report's own button reopens it with its address's values, a range with its end before its start included
    public function testACostReportsOwnButtonKeepsItsValues()
    {
        $this->assertSame('/reporting/domains/costs.php?group=tld&daterange=2026-06-30+-+2026-01-01',
            ReportTypes::url('costs', 'domains', 'domains', array('group' => 'tld', 'daterange' => '2026-06-30 - 2026-01-01')));
        $this->assertSame('/reporting/costs.php?group=month', ReportTypes::url('costs', 'all', 'all', array('group' => 'month')));
    }

    // A grouping that isn't text opens Category, and a range that isn't text, or is empty, is dropped
    public function testACostReportsValuesThatArentTextAreDropped()
    {
        $this->assertSame('/reporting/ssl/costs.php?group=category', ReportTypes::url('costs', 'domains', 'ssl',
            array('group' => array('owner'), 'daterange' => array('2026-01-01 - 2026-06-30'))));
        $this->assertSame('/reporting/ssl/costs.php?group=category', ReportTypes::url('costs', 'domains', 'ssl', array()));
        $this->assertSame('/reporting/ssl/costs.php?group=owner', ReportTypes::url('costs', 'domains', 'ssl', array('group' => 'owner', 'daterange' => '')));
    }

    /*
     * The cost reports draw the switch once, after the header (so never in an export), and remember nothing. The
     * selected button gets the address's own values, and the other types get the range the report used, whether the
     * address gave it or it's the default (Greg's choice, 2026-11-26), so switching type keeps the same months.
     */
    public function testTheCostReportsDrawTheSwitchWithoutRemembering()
    {
        $root = dirname(__DIR__, 2);
        $pages = array(
            '_includes/layout/cost-report.inc.php' => "\$layout->reportTypeSwitch('costs', \$cost_section, \$page_query, \$hosting_available, \$switch_query)",
            'reporting/costs.php' => "\$layout->reportTypeSwitch('costs', 'all', \$page_query, \$hosting_available, \$switch_query)");
        foreach ($pages as $path => $switch) {
            $source = file_get_contents($root . '/' . $path);
            $this->assertSame(1, substr_count($source, 'reportTypeSwitch('), $path);
            $this->assertSame(1, substr_count($source, $switch), $path);
            $this->assertGreaterThan(strpos($source, "require_once DIR_INC . '/layout/header.inc.php';"), strpos($source, $switch), $path);
            $this->assertGreaterThan(strrpos($source, '$export->closeFile('), strpos($source, $switch), $path);
            $this->assertStringNotContainsString('ReportTypes::remember(', $source, $path);
            $this->assertStringContainsString("if (is_string(\$_GET['daterange'] ?? null) && \$_GET['daterange'] !== '') \$page_query['daterange'] = \$_GET['daterange'];", $source, $path);
        }
        foreach (array('domains', 'hosting', 'ssl') as $section) {
            $source = file_get_contents($root . "/reporting/$section/costs.php");
            $this->assertStringNotContainsString('reportTypeSwitch(', $source, $section);
            $this->assertStringNotContainsString('ReportTypes::remember(', $source, $section);
            $this->assertStringContainsString("require_once DIR_INC . '/layout/cost-report.inc.php';", $source, $section);
        }
        $layout = file_get_contents($root . '/_includes/layout/cost-report.inc.php');
        $this->assertStringContainsString("if (isset(\$cost_resolved_range) || (\$submission_failed != 1 && \$new_start_date != '' && \$new_end_date != '')) {", $layout);
        $this->assertStringContainsString("\$new_end_date != '')) {\n    \$switch_query['daterange'] = \$new_start_date . ' - ' . \$new_end_date;\n}", $layout);
        $hosting = file_get_contents($root . '/reporting/hosting/costs.php');
        $this->assertStringContainsString('resolveMonthRange($month_requested, $hosting_today);', $hosting);
        $this->assertStringNotContainsString('$cost_range_given', $hosting);
        $all = file_get_contents($root . '/reporting/costs.php');
        $this->assertStringContainsString('resolveMonthRange($month_requested, $today);', $all);
        $this->assertStringNotContainsString('$range_given', $all);
        $this->assertStringContainsString("if (\$is_month) \$switch_query['daterange'] = \$daterange;", $all);
    }

} //@formatter:on
