<?php
/**
 * /tests/Unit/CombinedRenewalReportTest.php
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

use DomainMOD\CombinedRenewalReport;
use DomainMOD\Database;
use DomainMOD\FeeNotes;
use DomainMOD\Hosting;
use DomainMOD\HostingReport;
use DomainMOD\ReportFigures;
use DomainMOD\Reporting;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Time;
use PHPUnit\Framework\TestCase;

/*
 * The All Renewals report (Greg's choices, 2026-12-04) adds up the figures each type's own Upcoming Renewals report
 * shows, from the same rows and rules, so every figure matches the report it opens: the tiles, the lists' figures for
 * each window, and the chart's bars, matched by year and month
 */
class CombinedRenewalReportTest extends TestCase
{
    const TODAY = '2026-12-04';

    private $session;

    protected function setUp(): void
    {
        if (!defined('WEB_ROOT')) define('WEB_ROOT', '');
        $this->session = $_SESSION ?? null;
        $_SESSION = array('s_default_timezone' => 'UTC', 's_user_id' => 1, 's_default_currency_symbol' => '$',
            's_default_currency_symbol_order' => '0', 's_default_currency_symbol_space' => '0',
            's_default_currency' => 'USD');
        $this->setDatabase(Instance::withoutConstructor(Database::class));
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session ?? array();
        $this->setDatabase(null);
    }

    private function setDatabase($value)
    {
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, $value);
    }

    private function pdo()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        return new \PDO('sqlite::memory:');
    }

    private function day($days, $today = self::TODAY)
    {
        return Hosting::addDays($today, $days);
    }

    // A renewalDomains() row
    private function domain($days, $cost = 10.0, $fee = 1, $rate = 1)
    {
        return (object) array('id' => 1, 'domain' => 'example.com', 'expiry_date' => $this->day($days), 'has_fee' => $fee,
            'has_rate' => $rate, 'converted_cost' => $cost);
    }

    // A renewalCerts() row, renewing $renew_days from today (its order date when that's later than its Expiry Date)
    private function cert($days, $cost = 20.0, $fee = 1, $rate = 1, $renew_days = null)
    {
        $renewal = $this->day($renew_days ?? $days);
        return (object) array('id' => 1, 'name' => 'cert', 'expiry_date' => $this->day($days),
            'order_expiry_date' => $renew_days === null ? '1970-01-01' : $renewal, 'renewal_date' => $renewal,
            'next_date' => $this->day($days), 'domain_id' => null, 'domain_active' => null, 'domain_expiry_date' => null,
            'has_fee' => $fee, 'has_rate' => $rate, 'converted_cost' => $cost);
    }

    // A HostingReport::services() row, Active with auto-renew on unless told otherwise
    private function service($date, $term, $cost = 5.0, $fee = 1, $rate = 1, $autorenew = 1, $active = Hosting::ACTIVE)
    {
        static $id = 0;
        $id++;
        return (object) array('id' => $id, 'name' => 'service ' . $id, 'expiry_date' => $date, 'billing_term' => $term,
            'renewal_day' => (int) substr($date, 8, 2), 'autorenew' => $autorenew, 'active' => $active, 'has_fee' => $fee,
            'has_rate' => $rate, 'converted_cost' => $cost);
    }

    // The report with these rows handed over, and hosting only when $services isn't null
    private function report(array $domains, array $certs, $services = null)
    {
        $report = new CombinedRenewalReport($this->pdo(), new Reporting(), new Time(), 1, $services !== null);
        $report->useRows('domains', $domains);
        $report->useRows('ssl', $certs);
        if ($services !== null) $report->useRows('hosting', $services);
        return $report;
    }

    // Each list's figures as its own report adds them up: the rows whose date is on or before the window's last day
    private function listFigures($rows, $field, $end)
    {
        $figure = array('count' => 0, 'cost' => 0.0, 'missing' => 0);
        foreach ($rows as $row) {
            if ($row->{$field} > $end) continue;
            $figure['count']++;
            if ($row->has_fee && $row->has_rate) {
                // To the cent, as the list pages add up their rows
                $figure['cost'] += round((float) $row->converted_cost, 2);
            } else {
                $figure['missing']++;
            }
        }
        return $figure;
    }

    // Hosting Renewals' own figures: its tiles (renewalList() and windowTotals()) and its list, filtered as the page does
    private function hostingReportFigures($services, $today)
    {
        $rows = HostingReport::renewalList($services, $today, Hosting::addDays($today, 90));
        $tiles = HostingReport::windowTotals($rows, $today, CombinedRenewalReport::WINDOWS);
        $lists = array();
        foreach (CombinedRenewalReport::WINDOWS as $days) {
            $lists[$days] = $this->listFigures($rows, 'renewal_date', Hosting::addDays($today, $days));
        }
        return array($tiles, $lists);
    }

    private function assertFigure($expected, $actual, $message)
    {
        $this->assertSame($expected['count'], $actual['count'], $message . ': count');
        $this->assertSame($expected['missing'], $actual['missing'], $message . ': missing');
        // Added up in the report's own order, so even a converted amount's last bit is the same
        $this->assertSame($expected['cost'], $actual['cost'], $message . ': cost');
    }

    private function mixedRows()
    {
        $domains = array($this->domain(-5), $this->domain(0), $this->domain(12, 3.25), $this->domain(30, 7.0, 0),
            $this->domain(31), $this->domain(60, 2.0, 1, 0), $this->domain(61), $this->domain(90, 1.5), $this->domain(91),
            $this->domain(200));
        // One certificate renews on its order date, after its Expiry Date, so it's placed by its renewal date
        $certs = array($this->cert(-2), $this->cert(15, 9.99), $this->cert(20, 30.0, 1, 1, 70), $this->cert(45, 5.0, 0),
            $this->cert(89, 11.0), $this->cert(150));
        $services = array(
            $this->service($this->day(-3), 1, 4.5), $this->service($this->day(-40), 12, 50.0, 1, 1, 0),
            $this->service($this->day(10), 1, 12.0), $this->service($this->day(30), 12, 100.0),
            $this->service($this->day(60), 3, 25.0, 0), $this->service($this->day(90), 6, 33.0),
            $this->service($this->day(91), 12, 40.0), $this->service($this->day(5), 7, 70.0),
            $this->service($this->day(-2), 7, 80.0));
        return array($domains, $certs, $services);
    }

    public function testTheTilesAreEachTypesOwnTilesAddedUp()
    {
        list($domains, $certs, $services) = $this->mixedRows();
        $figures = $this->report($domains, $certs, $services)->read(self::TODAY, self::TODAY);

        $time = new Time();
        $ends = array();
        foreach (CombinedRenewalReport::WINDOWS as $days) $ends[$days] = $time->userTodayPlusDays($days, self::TODAY);
        $own = array('domains' => ReportFigures::windowTotals($domains, self::TODAY, $ends),
            'hosting' => $this->hostingReportFigures($services, self::TODAY)[0],
            'ssl' => ReportFigures::windowTotals($certs, self::TODAY, $ends, 'renewal_date'));
        foreach (CombinedRenewalReport::WINDOWS as $days) {
            $total = array('count' => 0, 'cost' => 0.0, 'missing' => 0);
            foreach ($own as $type => $windows) {
                $this->assertFigure($windows[$days], $figures['tiles'][$days][$type], "$type $days");
                foreach ($total as $key => $value) $total[$key] = $value + $windows[$days][$key];
            }
            $this->assertFigure($total, $figures['tiles'][$days]['total'], "total $days");
        }
        // No tile counts what's overdue: the 30-day domains are today's and day 12's, and day 30's without a fee
        $this->assertSame(array('count' => 3, 'cost' => 13.25, 'missing' => 1), $figures['tiles'][30]['domains']);
        $this->assertSame(array('types' => array('domains', 'hosting', 'ssl')), array_intersect_key($figures, array('types' => 1)));
    }

    // Each type's list figures, overdue rows included, are what its own list counts for the window
    public function testTheListsAreWhatEachTypesListShows()
    {
        list($domains, $certs, $services) = $this->mixedRows();
        $figures = $this->report($domains, $certs, $services)->read(self::TODAY, self::TODAY);

        $time = new Time();
        $hosting_lists = $this->hostingReportFigures($services, self::TODAY)[1];
        foreach (CombinedRenewalReport::WINDOWS as $days) {
            $end = $time->userTodayPlusDays($days, self::TODAY);
            $this->assertFigure($this->listFigures($domains, 'expiry_date', $end), $figures['lists'][$days]['domains'], "domains $days");
            $this->assertFigure($this->listFigures($certs, 'renewal_date', $end), $figures['lists'][$days]['ssl'], "ssl $days");
            $this->assertFigure($hosting_lists[$days], $figures['lists'][$days]['hosting'], "hosting $days");
            $this->assertSame($figures['lists'][$days]['domains']['count'] + $figures['lists'][$days]['hosting']['count']
                + $figures['lists'][$days]['ssl']['count'], $figures['lists'][$days]['total']['count']);
        }
        // The overdue domain is in every list, and not in any tile
        $this->assertSame(4, $figures['lists'][30]['domains']['count']);
        // The three passed hosting dates (overdue, waiting to be confirmed, and a billing term DomainMOD doesn't know) are
        // in every list
        $this->assertSame(3 + $figures['tiles'][30]['hosting']['count'], $figures['lists'][30]['hosting']['count']);
    }

    // Hosting's windows, added up service by service, are what renewalList(), windowTotals(), and the list's filter
    // give: a passed stored date, a billing term DomainMOD doesn't know, and renewals on exactly day 30, 60, and 90
    public function testHostingsWindowsMatchHostingRenewalsOwnRules()
    {
        $services = array(
            $this->service($this->day(-1), 12, 10.0),
            $this->service($this->day(-1), 5, 11.0),
            $this->service($this->day(3), 5, 12.0),
            $this->service($this->day(30), 12, 13.0),
            $this->service($this->day(60), 12, 14.0),
            $this->service($this->day(90), 12, 15.0),
            $this->service($this->day(91), 12, 16.0),
            $this->service($this->day(-20), 1, 1.25, 1, 0),
            $this->service($this->day(29), 1, 2.0));
        $figures = $this->report(array(), array(), $services)->read(self::TODAY, self::TODAY);
        list($tiles, $lists) = $this->hostingReportFigures($services, self::TODAY);
        foreach (CombinedRenewalReport::WINDOWS as $days) {
            $this->assertFigure($tiles[$days], $figures['tiles'][$days]['hosting'], "tile $days");
            $this->assertFigure($lists[$days], $figures['lists'][$days]['hosting'], "list $days");
        }
        // A renewal on exactly day 30, 60, or 90 is in that window, and day 91 in none
        $edges = $this->report(array(), array(), array($this->service($this->day(30), 12), $this->service($this->day(60), 12),
            $this->service($this->day(90), 12), $this->service($this->day(91), 12)))->read(self::TODAY, self::TODAY);
        $this->assertSame(array(30 => 1, 60 => 2, 90 => 3), array_map(function ($window) {
            return $window['hosting']['count'];
        }, $edges['tiles']));
        // A billing term DomainMOD doesn't know has no projected renewals, but its passed stored date is listed
        $unknown = $this->report(array(), array(), array($this->service($this->day(-1), 5), $this->service($this->day(3), 5)))
            ->read(self::TODAY, self::TODAY);
        $this->assertSame(0, $unknown['tiles'][90]['hosting']['count']);
        $this->assertSame(1, $unknown['lists'][90]['hosting']['count']);
    }

    public function testHostingCostsAddUpInHostingRenewalsOrder()
    {
        // Converted amounts with fractions of a cent, listed in an order that isn't their renewal order: added up in
        // service order, the 90-day total rounds to a different cent than Hosting Renewals shows. Before PHP 8.4,
        // round() pre-rounds, so the two orders round alike there and the totals below agree either way.
        $services = array($this->service($this->day(10), 1, 78.844), $this->service($this->day(5), 1, 28.941));
        if (PHP_VERSION_ID >= 80400) {
            $this->assertNotSame(round(78.844 + 78.844 + 78.844 + 28.941 + 28.941 + 28.941, 2),
                round(28.941 + 78.844 + 28.941 + 78.844 + 28.941 + 78.844, 2), 'the two orders round differently');
        }
        $figures = $this->report(array(), array(), $services)->read(self::TODAY, self::TODAY);
        list($tiles, $lists) = $this->hostingReportFigures($services, self::TODAY);
        foreach (CombinedRenewalReport::WINDOWS as $days) {
            $this->assertSame($tiles[$days]['cost'], $figures['tiles'][$days]['hosting']['cost'], "tile $days");
            $this->assertSame($lists[$days]['cost'], $figures['lists'][$days]['hosting']['cost'], "list $days");
        }

        // Two services renewing on the same days are added up by name, then ID, as Hosting Renewals sorts them
        $zeta = $this->service($this->day(5), 1, 78.844);
        $zeta->name = 'Zeta';
        $alpha = $this->service($this->day(5), 1, 28.941);
        $alpha->name = 'alpha';
        $services = array($zeta, $alpha);
        $figures = $this->report(array(), array(), $services)->read(self::TODAY, self::TODAY);
        list($tiles, $lists) = $this->hostingReportFigures($services, self::TODAY);
        foreach (CombinedRenewalReport::WINDOWS as $days) {
            $this->assertSame($tiles[$days]['cost'], $figures['tiles'][$days]['hosting']['cost'], "same day, tile $days");
            $this->assertSame($lists[$days]['cost'], $figures['lists'][$days]['hosting']['cost'], "same day, list $days");
        }

        // And two with the same name, listed with the higher ID first, by ID
        $second = $this->service($this->day(5), 1, 28.941);
        $first = $this->service($this->day(5), 1, 78.844);
        $first->id = $second->id - 1;
        $first->name = $second->name = 'Same';
        $services = array($second, $first);
        $figures = $this->report(array(), array(), $services)->read(self::TODAY, self::TODAY);
        list($tiles, $lists) = $this->hostingReportFigures($services, self::TODAY);
        foreach (CombinedRenewalReport::WINDOWS as $days) {
            $this->assertSame($tiles[$days]['cost'], $figures['tiles'][$days]['hosting']['cost'], "same name, tile $days");
            $this->assertSame($lists[$days]['cost'], $figures['lists'][$days]['hosting']['cost'], "same name, list $days");
        }
    }

    public function testTheBarsAreEachTypesOwnBarsMonthByMonth()
    {
        list($domains, $certs, $services) = $this->mixedRows();
        $figures = $this->report($domains, $certs, $services)->read(self::TODAY, self::TODAY);
        $reporting = new Reporting();

        $own = array('domains' => $reporting->renewalMonths($domains, self::TODAY),
            'certs' => $reporting->renewalMonths($certs, self::TODAY, 'renewal_date'),
            'hosting' => HostingReport::renewalMonths($services, self::TODAY));
        $this->assertCount(13, $figures['months'], 'the Overdue bar, then the 12 months');
        $this->assertTrue($figures['months'][0]['overdue']);
        $this->assertSame('Overdue', $figures['months'][0]['label']);
        foreach ($own as $bucket => $months) {
            $this->assertCount(13, $months, $bucket . ' has an Overdue bar of its own here');
            foreach ($months as $index => $month) {
                $this->assertSame($month, $figures['months'][$index][$bucket], "$bucket $index");
            }
        }
        foreach ($figures['months'] as $month) {
            $this->assertEqualsWithDelta($month['domains']['cost'] + $month['hosting']['cost'] + $month['certs']['cost'],
                $month['cost'], 0.000001);
        }
        $this->assertSame('December 2026', $figures['months'][1]['label']);
        $this->assertSame('November 2027', $figures['months'][12]['label']);
        $this->assertSame(array('label', 'overdue', 'domains', 'hosting', 'certs', 'cost'), array_keys($figures['months'][1]));
    }

    // An overdue domain on its own gives the Overdue bar, with empty hosting and SSL buckets
    public function testAnOverdueDomainAloneGivesTheOverdueBar()
    {
        $figures = $this->report(array($this->domain(-3, 8.0)), array(), array())->read(self::TODAY, self::TODAY);
        $overdue = $figures['months'][0];
        $this->assertTrue($overdue['overdue']);
        $this->assertSame(1, $overdue['domains']['count']);
        $this->assertSame(array('label' => 'Overdue', 'count' => 0, 'cost' => 0.0, 'missing' => 0, 'no_fee' => 0, 'overdue' => true), $overdue['hosting']);
        $this->assertSame(array('label' => 'Overdue', 'count' => 0, 'cost' => 0.0, 'missing' => 0, 'no_fee' => 0, 'overdue' => true), $overdue['certs']);
        $this->assertSame(8.0, $overdue['cost']);
        $this->assertCount(13, $figures['months']);
        $this->assertTrue(CombinedRenewalReport::monthsHaveRenewals($figures['months']));
    }

    // An overdue hosting service on its own gives the Overdue bar too, with its stored date only there
    public function testAnOverdueHostingServiceAloneGivesTheOverdueBar()
    {
        $service = $this->service($this->day(-30), 12, 99.0, 1, 1, 0);
        $figures = $this->report(array(), array(), array($service))->read(self::TODAY, self::TODAY);
        $this->assertTrue($figures['months'][0]['overdue']);
        $this->assertSame(1, $figures['months'][0]['hosting']['count']);
        $this->assertSame(0, $figures['months'][0]['domains']['count']);
        $this->assertSame(HostingReport::renewalMonths(array($service), self::TODAY)[0], $figures['months'][0]['hosting']);
        $this->assertSame(0, $figures['tiles'][90]['total']['count'], 'its next renewal is next year');
        $this->assertSame(1, $figures['lists'][30]['hosting']['count']);
    }

    // A monthly service waiting for its renewal to be confirmed: its stored date is in no bar and no tile, while its
    // next projected renewal is in its month's bar and the 30-day tile, as on Hosting Renewals
    public function testAServiceWaitingToBeConfirmedIsInNoBarOrTile()
    {
        $service = $this->service('2026-12-01', 1, 6.0);
        $this->assertSame(Hosting::STATE_CONFIRM, Hosting::renewalState($service->active, $service->autorenew,
            $service->expiry_date, $service->billing_term, self::TODAY));
        $figures = $this->report(array(), array(), array($service))->read(self::TODAY, self::TODAY);

        $this->assertFalse($figures['months'][0]['overdue'], 'no Overdue bar');
        $this->assertCount(12, $figures['months']);
        $this->assertSame(0, $figures['months'][0]['hosting']['count'], 'December holds no renewal');
        $this->assertSame('January 2027', $figures['months'][1]['label']);
        $this->assertSame(1, $figures['months'][1]['hosting']['count']);
        $this->assertSame(array('count' => 1, 'cost' => 6.0, 'missing' => 0), $figures['tiles'][30]['hosting']);
        $this->assertSame(2, $figures['lists'][30]['hosting']['count'], 'the passed date and January 1');
    }

    public function testMissingFeesAndRatesAreCountedButLeftOutOfTheCost()
    {
        $figures = $this->report(array($this->domain(5, 10.0, 0), $this->domain(6, 10.0, 1, 0), $this->domain(7, 4.0)),
            array($this->cert(8, 50.0, 0)), array($this->service($this->day(9), 12, 20.0, 1, 0)))->read(self::TODAY, self::TODAY);
        $this->assertSame(array('count' => 5, 'cost' => 4.0, 'missing' => 4), $figures['tiles'][30]['total']);
        // The lists also count the renewals with no fee, apart from those with a fee but no rate
        $this->assertSame(array('count' => 5, 'cost' => 4.0, 'missing' => 4, 'no_fee' => 2), $figures['lists'][30]['total']);
        $this->assertSame(1, $figures['lists'][30]['domains']['no_fee']);
        $this->assertSame(1, $figures['lists'][30]['ssl']['no_fee']);
        $this->assertSame(0, $figures['lists'][30]['hosting']['no_fee'], 'a fee with no rate');
        $this->assertArrayNotHasKey('no_fee', $figures['tiles'][30]['total']);
        $this->assertSame(2, $figures['months'][0]['domains']['missing']);
        $this->assertSame(1, $figures['months'][0]['hosting']['missing']);
        $this->assertSame(1, $figures['months'][0]['certs']['missing']);
    }

    // In the hours when the user's date and the hosting date are in different months, the bars are the months either
    // has (13), and each type's bar is its own report's bar for the same month
    public function testTheTwoDatesInDifferentMonthsGiveThirteenBars()
    {
        $user_today = '2026-12-31';
        $hosting_today = '2027-01-01';
        $domains = array($this->domain(27), $this->domain(60));
        $certs = array($this->cert(27));
        $services = array($this->service('2027-01-05', 1, 3.0), $this->service('2027-12-20', 12, 7.0),
            $this->service('2027-01-31', 12, 11.0));
        $figures = $this->report($domains, $certs, $services)->read($user_today, $hosting_today);
        $reporting = new Reporting();

        // Hosting's windows run from the hosting date: a renewal on January 31 is in its 30-day tile and list
        list($tiles, $lists) = $this->hostingReportFigures($services, $hosting_today);
        foreach (CombinedRenewalReport::WINDOWS as $days) {
            $this->assertFigure($tiles[$days], $figures['tiles'][$days]['hosting'], "hosting tile $days");
            $this->assertFigure($lists[$days], $figures['lists'][$days]['hosting'], "hosting list $days");
        }
        $this->assertSame(2, $figures['tiles'][30]['hosting']['count'], 'January 5 and January 31');

        $this->assertCount(13, $figures['months']);
        $this->assertSame('December 2026', $figures['months'][0]['label']);
        $this->assertSame('December 2027', $figures['months'][12]['label']);
        $domain_bars = $reporting->renewalMonths($domains, $user_today);
        $hosting_bars = HostingReport::renewalMonths($services, $hosting_today);
        foreach ($domain_bars as $index => $bar) $this->assertSame($bar, $figures['months'][$index]['domains'], "domains $index");
        foreach ($hosting_bars as $index => $bar) $this->assertSame($bar, $figures['months'][$index + 1]['hosting'], "hosting $index");
        // The first bar has no hosting month, and the last no domain or SSL month
        $this->assertSame(0, $figures['months'][0]['hosting']['count']);
        $this->assertSame('December 2026', $figures['months'][0]['hosting']['label']);
        $this->assertSame(0, $figures['months'][12]['domains']['count']);
        $this->assertSame(2, $figures['months'][12]['hosting']['count'], 'the monthly and the yearly service renew in December 2027');
        $this->assertSame(14, array_sum(array_column(array_column($figures['months'], 'hosting'), 'count')),
            'every hosting renewal is in a bar (the monthly one 12 times, and each yearly one once)');
    }

    // Before the hosting tables exist, nothing is about hosting: no type, no figures, and no hosting bucket at all
    public function testHostingIsLeftOutBeforeTheHostingTablesExist()
    {
        $report = $this->report(array($this->domain(3)), array($this->cert(4)));
        $figures = $report->read(self::TODAY, self::TODAY);
        $this->assertSame(array('domains', 'ssl'), $figures['types']);
        $this->assertSame(array('domains', 'ssl', 'total'), array_keys($figures['tiles'][30]));
        $this->assertSame(array('domains', 'ssl', 'total'), array_keys($figures['lists'][90]));
        foreach ($figures['months'] as $month) $this->assertArrayNotHasKey('hosting', $month);
        $this->assertStringNotContainsString('Hosting', (new Reporting())->renewalMonthsBothTable($figures['months']));
        $this->assertNotContains('Hosting Services', array_merge(...$report->exportRows(30, 'All Renewals Report')));
    }

    // Each bar counts the renewals with no fee apart from those with a fee but no rate ('no_fee'), so only a note about
    // missing fees links to them, for every type, the Overdue bar included
    public function testTheBarsCountTheRenewalsWithNoFee()
    {
        $figures = $this->report(array($this->domain(-2, 1.0, 0), $this->domain(3, 1.0, 0), $this->domain(4, 1.0, 1, 0)),
            array($this->cert(5, 1.0, 1, 0), $this->cert(6, 1.0, 0)),
            array($this->service($this->day(7), 12, 1.0, 0), $this->service($this->day(8), 12, 1.0, 1, 0)))
            ->read(self::TODAY, self::TODAY);
        $overdue = $figures['months'][0];
        $this->assertTrue($overdue['overdue']);
        $this->assertSame(array(1, 1), array($overdue['domains']['missing'], $overdue['domains']['no_fee']));
        $this->assertSame(0, $overdue['certs']['no_fee']);
        $december = $figures['months'][1];
        $this->assertSame(array(2, 1), array($december['domains']['missing'], $december['domains']['no_fee']));
        $this->assertSame(array(2, 1), array($december['certs']['missing'], $december['certs']['no_fee']));
        $this->assertSame(array(2, 1), array($december['hosting']['missing'], $december['hosting']['no_fee']));
        $this->assertSame(0, $figures['months'][2]['hosting']['no_fee'], 'an empty month has none');
    }

    // Each month's "has no fee or rate" note links to its type's missing fees, where one fee clears it from every month,
    // and stays plain when every renewal in it has a fee but no rate, which Missing Fees doesn't list
    public function testTheNoFeeNotesLinkToTheMissingFees()
    {
        $month = function ($missing, $no_fee = null) {
            $no_fee = $no_fee ?? $missing;
            return array('label' => 'January 2027', 'cost' => 0,
                'domains' => array('cost' => 0, 'missing' => $missing, 'no_fee' => $no_fee),
                'hosting' => array('cost' => 0, 'missing' => $missing, 'no_fee' => $no_fee),
                'certs' => array('cost' => 0, 'missing' => $missing, 'no_fee' => $no_fee));
        };
        $no_rate_only = (new Reporting())->renewalMonthsBothTable(array($month(2, 0)));
        $this->assertStringContainsString('2 domains have no fee or rate', $no_rate_only);
        $this->assertStringNotContainsString('<a ', $no_rate_only);
        $html = (new Reporting())->renewalMonthsBothTable(array($month(2)));
        foreach (array('/reporting/domains/registrar-fees.php?all=0#missing">2 domains have no fee or rate</a>',
            '/reporting/hosting/provider-fees.php?all=0#missing">2 hosting services have no fee or rate</a>',
            '/reporting/ssl/provider-fees.php?all=0#missing">2 SSL certificates have no fee or rate</a>') as $link) {
            $this->assertStringContainsString($link, $html);
        }
        $this->assertStringNotContainsString('<a ', (new Reporting())->renewalMonthsBothTable(array($month(0))));
        $single = new Reporting();
        $this->assertStringContainsString('/reporting/ssl/provider-fees.php?all=0#missing">1 SSL certificate has no fee or rate</a>',
            $single->renewalMonthsTable(array(array('label' => 'Overdue', 'count' => 1, 'cost' => 0, 'missing' => 1, 'no_fee' => 1)), 'certs'));
        $this->assertStringContainsString('/reporting/domains/registrar-fees.php?all=0#missing">1 domain has no fee or rate</a>',
            $single->renewalMonthsTable(array(array('label' => 'Overdue', 'count' => 1, 'cost' => 0, 'missing' => 1, 'no_fee' => 1))));
        $this->assertStringNotContainsString('<a ', $single->renewalMonthsTable(array(array('label' => 'Overdue',
            'count' => 1, 'cost' => 0, 'missing' => 1, 'no_fee' => 0))), 'a fee with no rate isn\'t a missing fee');
        // Hosting Renewals' own table links only a month with a renewal that has no fee
        $hosting_month = function ($no_fee) {
            return array(array('label' => 'January 2027', 'count' => 2, 'cost' => 0.0, 'missing' => 2, 'no_fee' => $no_fee,
                'overdue' => false));
        };
        $this->assertStringContainsString('/reporting/hosting/provider-fees.php?all=0#missing">2 renewals have no fee or rate</a>',
            HostingReport::renewalMonthsTable($hosting_month(1)));
        $no_rate = HostingReport::renewalMonthsTable($hosting_month(0));
        $this->assertStringContainsString('2 renewals have no fee or rate', $no_rate);
        $this->assertStringNotContainsString('<a ', $no_rate, 'fees with no rate');
    }

    // The domains and SSL certificates go through once, each row added to the windows as the bars read it
    public function testEachRowIsReadOnce()
    {
        $reads = 0;
        $once = function (array $rows) use (&$reads) {
            $reads++;
            foreach ($rows as $row) {
                yield $row;
            }
        };
        $report = new CombinedRenewalReport($this->pdo(), new Reporting(), new Time(), 1, false);
        $report->useRows('domains', $once(array($this->domain(1), $this->domain(-1))));
        $report->useRows('ssl', $once(array($this->cert(2))));
        $figures = $report->read(self::TODAY, self::TODAY);
        $this->assertSame(2, $reads);
        $this->assertSame(2, $figures['tiles'][30]['total']['count']);
        $this->assertSame(3, $figures['lists'][30]['total']['count']);
        $this->assertSame(1, $figures['months'][0]['domains']['count'], 'the overdue domain is in the bars too');
    }

    public function testTheExportRowsAreThePagesFigures()
    {
        list($domains, $certs, $services) = $this->mixedRows();
        $report = $this->report($domains, $certs, $services);
        $figures = $report->read(self::TODAY, self::TODAY);
        $rows = $report->exportRows(60, 'All Renewals Report');
        $lists = $figures['lists'][60];
        $money = function ($amount) {
            return '$' . number_format($amount, 2);
        };

        $this->assertSame(array('All Renewals Report'), $rows[0]);
        $this->assertSame(array(), $rows[1]);
        $this->assertSame(array('Renewals that have passed or are due in the next 60 days:', number_format($lists['total']['count'])), $rows[2]);
        $this->assertSame(array('Renewal Cost:', $money($lists['total']['cost']), 'USD'), $rows[3]);
        $this->assertSame(array(sprintf('%s renewals have no fee or rate and are left out of the cost.', $lists['total']['missing'])), $rows[4]);
        $this->assertSame(array(), $rows[5]);
        $this->assertSame(array('Type', 'Renewals', 'Renewal Cost', 'No Fee or Rate'), $rows[6]);
        $this->assertSame(array('Domains', $lists['domains']['count'], $money($lists['domains']['cost']), $lists['domains']['missing']), $rows[7]);
        $this->assertSame(array('Hosting Services', $lists['hosting']['count'], $money($lists['hosting']['cost']), $lists['hosting']['missing']), $rows[8]);
        $this->assertSame(array('SSL Certificates', $lists['ssl']['count'], $money($lists['ssl']['cost']), $lists['ssl']['missing']), $rows[9]);
        $this->assertSame(array('Total', $lists['total']['count'], $money($lists['total']['cost']), $lists['total']['missing']), $rows[10]);
        $this->assertSame(array(), $rows[11]);
        $this->assertSame(array('Month', 'Domains', 'Domains: Renewal Cost', 'Domains: No Fee or Rate', 'Hosting Services',
            'Hosting Services: Renewal Cost', 'Hosting Services: No Fee or Rate', 'SSL Certificates',
            'SSL Certificates: Renewal Cost', 'SSL Certificates: No Fee or Rate', 'Total Cost'), $rows[12]);
        $this->assertCount(13 + count($figures['months']), $rows);
        foreach ($figures['months'] as $index => $month) {
            $this->assertSame(array($month['label'], $month['domains']['count'], $money($month['domains']['cost']),
                $month['domains']['missing'], $month['hosting']['count'], $money($month['hosting']['cost']),
                $month['hosting']['missing'], $month['certs']['count'], $money($month['certs']['cost']),
                $month['certs']['missing'], $money($month['cost'])), $rows[13 + $index]);
        }
        // One renewal has the singular note
        $one = $this->report(array($this->domain(3, 1.0, 0)), array(), array());
        $one->read(self::TODAY, self::TODAY);
        $this->assertSame(array('1 renewal has no fee or rate and is left out of the cost.'), $one->exportRows(30, 'T')[4]);
        $this->assertSame(array(), (new CombinedRenewalReport($this->pdo(), new Reporting(), new Time(), 1, false))->exportRows(30, 'T'),
            'nothing before read()');
    }

    // The Export Report action and the export check the same thing: a 30-day window with one renewal 45 days out still
    // has the export, for each type, and an empty install has none
    public function testTheExportIsOfferedWheneverThereIsSomethingToExport()
    {
        foreach (array('domains', 'hosting', 'ssl') as $type) {
            $report = $this->report($type === 'domains' ? array($this->domain(45)) : array(),
                $type === 'ssl' ? array($this->cert(45)) : array(),
                $type === 'hosting' ? array($this->service($this->day(45), 12)) : array());
            $figures = $report->read(self::TODAY, self::TODAY);
            $this->assertSame(0, $figures['lists'][30]['total']['count'], $type);
            $this->assertTrue($report->hasExport(30), $type);
            $this->assertNotSame(array(), $report->exportRows(30, 'T'), $type);
        }
        $empty = $this->report(array(), array(), array());
        $empty->read(self::TODAY, self::TODAY);
        $this->assertFalse($empty->hasExport(90));
        $this->assertFalse((new CombinedRenewalReport($this->pdo(), new Reporting(), new Time(), 1, false))->hasExport(30));

        // The page uses that one check for both, and draws the Export Report action only with it
        $source = file_get_contents(DIR_ROOT . '/reporting/upcoming-renewals.php');
        $this->assertStringContainsString('$has_export = $report->hasExport($days);', $source);
        $this->assertStringContainsString('if ($export_data === 1 && $has_export) {', $source);
        $this->assertStringContainsString("if (\$has_export) \$layout->addPageAction(_('Export Report'), \$report_filename . '?export_data=1&days=' . \$days, 'bi-download');", $source);
        $this->assertStringContainsString('foreach ($report->exportRows($days, $page_title) as $row_contents) {', $source);
        // Each row is written as it is, and only an empty one as a blank line
        $this->assertStringContainsString("        if (\$row_contents) {\n            \$export->writeRow(\$export_file, \$row_contents);\n"
            . "        } else {\n            \$export->writeBlankRow(\$export_file);\n        }", $source);
        $this->assertSame(1, substr_count($source, '$export->writeRow('));
    }

    // With the hosting date on December 4 and a single active, auto-renewing yearly service due December 3, the chart is
    // empty (its stored date waits to be confirmed, and its next renewal is next December), while the table by type
    // counts it and the export is still offered
    public function testTheChartCanBeEmptyWhileTheTableByTypeIsNot()
    {
        $report = $this->report(array(), array(), array($this->service('2026-12-03', 12, 80.0)));
        $figures = $report->read(self::TODAY, self::TODAY);
        $this->assertFalse(CombinedRenewalReport::monthsHaveRenewals($figures['months']));
        $this->assertSame(array('count' => 1, 'cost' => 80.0, 'missing' => 0, 'no_fee' => 0), $figures['lists'][30]['hosting']);
        $this->assertSame(0, $figures['tiles'][90]['total']['count']);
        $this->assertTrue($report->hasExport(30));

        $source = file_get_contents(DIR_ROOT . '/reporting/upcoming-renewals.php');
        $chart = strpos($source, 'if (DomainMOD\\CombinedRenewalReport::monthsHaveRenewals($months)) {');
        $empty = strpos($source, "echo \$layout->emptyState('bi-calendar-check', _('No renewals in the next 12 months'), _('Nothing is overdue, and nothing renews in the next 12 months.')");
        $by_type = strpos($source, '<h2 class="h4 mt-5" id="by-type">');
        $this->assertNotFalse($chart);
        $this->assertNotFalse($empty);
        $this->assertLessThan($empty, $chart);
        // The table by type is outside the chart's condition, so it always shows: the condition's block ends before the
        // table's heading, and nothing else checks for renewals in the chart
        $this->assertLessThan($by_type, $empty);
        $this->assertLessThan($by_type, strpos($source, '} ?>', $empty));
        $this->assertSame(1, substr_count($source, 'monthsHaveRenewals('));
        $this->assertSame(0, substr_count(substr($source, $by_type), 'if ('), 'nothing after the heading hides the table');
        $this->assertSame(1, substr_count($source, 'id="by-type"'));
    }

    // The table by type links each type's name and count to its own report's list for the same window
    public function testEachTypeLinksToItsOwnListForTheWindow()
    {
        $this->assertSame('/reporting/domains/upcoming-renewals.php?days=30#domain-list', CombinedRenewalReport::listUrl('domains', 30));
        $this->assertSame('/reporting/hosting/upcoming-renewals.php?days=60#hosting-list', CombinedRenewalReport::listUrl('hosting', 60));
        $this->assertSame('/reporting/ssl/upcoming-renewals.php?days=90#cert-list', CombinedRenewalReport::listUrl('ssl', 90));
        $root = dirname(__DIR__, 2);
        foreach (CombinedRenewalReport::LIST_ANCHORS as $type => $anchor) {
            $page = file_get_contents($root . '/reporting/' . ($type === 'ssl' ? 'ssl' : $type) . '/upcoming-renewals.php');
            $this->assertStringContainsString('id="' . substr($anchor, 1) . '"', $page, $type);
        }
        $source = file_get_contents($root . '/reporting/upcoming-renewals.php');
        $this->assertStringContainsString("\$type_url = htmlspecialchars(WEB_ROOT . DomainMOD\\CombinedRenewalReport::listUrl(\$type, \$days), ENT_QUOTES, 'UTF-8');", $source);
        $this->assertSame(2, substr_count($source, '<a href="<?php echo $type_url; ?>">'));
        // Each tile opens the table by type for its window, by its full path (displayPanel() puts WEB_ROOT in front)
        $this->assertStringContainsString("'/reporting/upcoming-renewals.php?days=' . \$window_days . '#by-type'", $source);
        // The Total row has no link
        $tfoot = substr($source, strpos($source, '<tfoot>'), strpos($source, '</tfoot>') - strpos($source, '<tfoot>'));
        $this->assertStringNotContainsString('<a ', $tfoot);
        $this->assertStringContainsString("<?php echo _('Total'); ?>", $tfoot);
    }

    // The table by type's No Fee or Rate count opens its type's missing fees when any of them has no fee, while a count
    // of only fees with no rate (which Missing Fees doesn't list), a zero, and the Total row stay plain
    public function testEachTypesNoFeeCountLinksToItsMissingFees()
    {
        $source = file_get_contents(DIR_ROOT . '/reporting/upcoming-renewals.php');
        $this->assertStringContainsString("\$fee_notes = new DomainMOD\\FeeNotes(!empty(\$_SESSION['s_read_only']));", $source);
        $this->assertStringContainsString("<td><?php echo \$fee_notes->missingLink(\$type, number_format(\$lists[\$type]['missing']), \$lists[\$type]['no_fee'], sprintf(_('%s with no fee or rate'), DomainMOD\\ReportTypes::label(\$type))); ?></td>", $source);
        $tfoot = substr($source, strpos($source, '<tfoot>'), strpos($source, '</tfoot>') - strpos($source, '<tfoot>'));
        $this->assertStringContainsString("<td><?php echo number_format(\$lists['total']['missing']); ?></td>", $tfoot);
        $this->assertStringNotContainsString('missingLink', $tfoot);

        $notes = new FeeNotes(false, '/dm');
        $this->assertSame('<a href="/dm/reporting/domains/registrar-fees.php?all=0#missing">3</a>', $notes->missingLink('domains', '3', 1));
        $this->assertSame('<a href="/dm/reporting/hosting/provider-fees.php?all=0#missing">2</a>', $notes->missingLink('hosting', '2', 2));
        $this->assertSame('<a href="/dm/reporting/ssl/provider-fees.php?all=0#missing">1,200</a>', $notes->missingLink('ssl', '1,200', 5));
        $this->assertSame('0', $notes->missingLink('domains', '0', 0));
        $this->assertSame('2', $notes->missingLink('ssl', '2', 0), 'fees with no rate');
        // A bare count gets words for screen readers, so each type's link has its own name, linked or not
        $this->assertSame('<a href="/dm/reporting/hosting/provider-fees.php?all=0#missing">2<span class="visually-hidden"> Hosting Services with no fee or rate</span></a>',
            $notes->missingLink('hosting', '2', 1, 'Hosting Services with no fee or rate'));
        $this->assertSame('2<span class="visually-hidden"> A &amp; B</span>', $notes->missingLink('ssl', '2', 0, 'A & B'));
        foreach (CombinedRenewalReport::LIST_ANCHORS as $type => $anchor) {
            $this->assertArrayHasKey($type, FeeNotes::MISSING_URLS, $type);
        }
    }

    // The page reads its rows the way the type reports do, and draws its chart as the Dashboard draws its renewal chart
    public function testThePageUsesTheTypeReportsReadersAndTheDashboardsChart()
    {
        $class = file_get_contents(DIR_ROOT . '/classes/DomainMOD/CombinedRenewalReport.php');
        $this->assertStringContainsString('$this->reporting->renewalDomainsEach($chart_end)', $class);
        $this->assertStringContainsString("\$this->reporting->renewalCertsEach(\$chart_end, 'renewal_date')", $class);
        $this->assertStringContainsString('Hosting::addDays($this->reporting->renewalChartEnd($hosting_today), -1)', $class);
        $this->assertStringNotContainsString('renewalList($', $class, 'no row per hosting renewal');
        $this->assertStringNotContainsString('->prepare(', $class, 'no SQL of its own');
        $source = file_get_contents(DIR_ROOT . '/reporting/upcoming-renewals.php');
        foreach (array("\$system->authCheck();", "(new DomainMOD\\Conversion())->ensureRates(",
            "\$chart->stackedMonthBars('all-upcoming-renewals-chart', _('Renewal Costs, Next 12 Months'), array_column(\$months, 'label'),",
            "\$renewal_series, !empty(\$months[0]['overdue']), \$after, true, true);",
            "<?php echo \$reporting->renewalMonthsBothTable(\$months); ?>",
            "\$hosting_today = \$hosting_available ? DomainMOD\\Hosting::hostingDate(\$deeb->cnxx) : \$today;",
            "\$figures = \$report->read(\$today, \$hosting_today);",
            "require_once DIR_INC . '/layout/chart-footer.inc.php';") as $part) {
            $this->assertStringContainsString($part, $source, $part);
        }
        $this->assertLessThan(strpos($source, "/reporting/hosting/upcoming-renewals.php\""), strpos($source, "/reporting/domains/upcoming-renewals.php\""));
        $this->assertLessThan(strpos($source, "/reporting/ssl/upcoming-renewals.php\""), strpos($source, "/reporting/hosting/upcoming-renewals.php\""));
        // The SSL certificates come in renewal date order, as SSL Renewals reads them, so the costs add up in its order
        $reporting = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Reporting.php');
        // (from 5.01.0 with the calendar feed's start date, segment, and user after $sort_by, see ICAL-EXPIRY-FEED-PLAN.local.md)
        $this->assertStringContainsString("public function renewalCertsEach(\$end_date, \$sort_by = 'expiry_date', \$start_date = '', \$segment_id = 0, \$user_id = null)", $reporting);
        $this->assertStringContainsString("\$this->renewalCerts(\$end_date, \$start_date, true, \$sort_by,", $reporting);
    }

} //@formatter:on
