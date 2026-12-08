<?php
/**
 * /tests/Unit/AtRiskSummaryTest.php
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

use DomainMOD\AtRiskSummary;
use PHPUnit\Framework\TestCase;

/*
 * The sentences that explain the At-Risk reports' numbers (Greg's choices, 2026-11-27): how the tiles overlap, how many
 * of the domains with auto-renewal or the transfer lock off are in the next 30 days, and what the Dashboard's at-risk
 * lines are made of. Only reasons with an item are named, and each sentence reads naturally whatever the counts.
 */
class AtRiskSummaryTest extends TestCase
{
    public function testListsJoinWithASerialComma()
    {
        $this->assertSame('', AtRiskSummary::joinList(array()));
        $this->assertSame('a', AtRiskSummary::joinList(array('a')));
        $this->assertSame('a and b', AtRiskSummary::joinList(array('a', 'b')));
        $this->assertSame('a, b, and c', AtRiskSummary::joinList(array('a', 'b', 'c')));
        $this->assertSame('a, b, c, and d', AtRiskSummary::joinList(array('a', 'b', 'c', 'd')));
    }

    public function testTheDomainsStillToRenew()
    {
        // Greg's example: all six have auto-renewal off, and one of them has the transfer lock off too
        $this->assertSame('Of the at-risk domains expiring in the next 30 days, all have auto-renewal off and 1 has the transfer lock off.',
            AtRiskSummary::domainsExpiring(array('autorenew' => 6, 'lock' => 1), 6, 30));
        $this->assertSame('Of the at-risk domains expiring in the next 30 days, 1 is due within 3 days, 4 have auto-renewal off, and 2 have the transfer lock off.',
            AtRiskSummary::domainsExpiring(array('soon' => 1, 'autorenew' => 4, 'lock' => 2), 5, 30));
        $this->assertSame('Of the at-risk domains expiring in the next 30 days, 1 has auto-renewal off.',
            AtRiskSummary::domainsExpiring(array('autorenew' => 1), 1, 30), 'never "all" for a single domain');
        $this->assertSame('Of the at-risk domains expiring in the next 30 days, all have the transfer lock off.',
            AtRiskSummary::domainsExpiring(array('lock' => 2), 2, 30));
        $this->assertSame('', AtRiskSummary::domainsExpiring(array('overdue' => 3, 'nofee' => 1), 0, 30), 'nothing still to renew');
        $this->assertSame('', AtRiskSummary::domainsRegistry(array('registry' => 0)));
        $this->assertSame('2 domains are on hold, or being deleted or restored, at the registry.', AtRiskSummary::domainsRegistry(array('registry' => 2)));
    }

    public function testTheLinesUnderTheTilesSayHowManyAreInTheWindow()
    {
        $this->assertSame('6 of them expire in the next 30 days.', AtRiskSummary::inWindow(31, 6, 30));
        $this->assertSame('1 of them expires in the next 30 days.', AtRiskSummary::inWindow(13, 1, 30));
        $this->assertSame('All of them expire in the next 30 days.', AtRiskSummary::inWindow(4, 4, 30));
        $this->assertSame('It expires in the next 30 days.', AtRiskSummary::inWindow(1, 1, 30));
        $this->assertSame('None of them expire in the next 30 days.', AtRiskSummary::inWindow(31, 0, 30));
        $this->assertSame('It doesn\'t expire in the next 30 days.', AtRiskSummary::inWindow(1, 0, 30));
        $this->assertSame('', AtRiskSummary::inWindow(0, 0, 30));
    }

    public function testTheCertificatesAndHostingLines()
    {
        $this->assertSame('Of these, 1 is due within 3 days, 3 expire in the next 30 days, and 2 are on a domain with a problem.',
            AtRiskSummary::certs(array('soon' => 1, 'overdue' => 1, 'expiring' => 3, 'domain' => 2), 4, 30));
        $this->assertSame('', AtRiskSummary::certs(array('expiring' => 3), 3, 30), 'the count line already says none are overdue');
        $this->assertSame('', AtRiskSummary::certs(array('overdue' => 1, 'domain' => 1), 1, 30), 'nothing more to say about one');
        $this->assertSame('Of these, 2 renew in the next 30 days without auto-renew and 1 is waiting for its renewal to be confirmed.',
            AtRiskSummary::hosting(array('expiring' => 2, 'confirm' => 1, 'overdue' => 1), 4, 30));
        $this->assertSame('', AtRiskSummary::hosting(array('overdue' => 3), 3, 30));
        $this->assertSame('Of these, 2 have no fee or rate.', AtRiskSummary::hosting(array('nofee' => 2), 2, 30),
            'auto-renewing services listed only for a missing fee');
        $this->assertSame('Of these, 1 is due within 3 days and 2 renew in the next 30 days without auto-renew.',
            AtRiskSummary::hosting(array('soon' => 1, 'expiring' => 2), 2, 30));
    }

    public function testTheDashboardHintsNameTheirReasons()
    {
        $this->assertSame('10 overdue, 1 within 3 days, 6 with auto-renewal off, and 1 with the transfer lock off.',
            AtRiskSummary::dashboardDomains(array('soon' => 1, 'overdue' => 10, 'autorenew' => 6, 'lock' => 1, 'nofee' => 4)));
        $this->assertSame('10 overdue.', AtRiskSummary::dashboardDomains(array('overdue' => 10)));
        $this->assertSame('2 on hold, or being deleted or restored, at the registry.', AtRiskSummary::dashboardDomains(array('registry' => 2)));
        $this->assertSame('2 overdue and 1 on a domain with a problem.', AtRiskSummary::dashboardCerts(array('overdue' => 2, 'domain' => 1), 30));
        $this->assertSame('1 overdue, 1 within 3 days, 3 expiring in the next 30 days, and 2 on a domain with a problem.',
            AtRiskSummary::dashboardCerts(array('soon' => 1, 'overdue' => 1, 'expiring' => 3, 'domain' => 2), 30));
        $this->assertSame('', AtRiskSummary::dashboardDomains(array()));
        $this->assertSame('1 within 3 days, 3 expiring in the next 30 days, and 2 on a domain with a problem.',
            AtRiskSummary::dashboardCerts(array('soon' => 1, 'expiring' => 3, 'domain' => 2), 30));
    }

    public function testTheReportingCardNamesWhatsDueWithinThreeDays()
    {
        $this->assertSame('3 at risk, 1 within 3 days', AtRiskSummary::cardSoon(3, array('soon' => 1)));
        $this->assertNull(AtRiskSummary::cardSoon(3, array('autorenew' => 3)));
        $this->assertNull(AtRiskSummary::cardSoon(0, array('soon' => 1)));
    }

    // The report switch carries the Expiring in 3 Days filter between the three types, as it does Overdue
    public function testTheSwitchCarriesTheSoonFilter()
    {
        foreach (array('domains', 'hosting', 'ssl') as $type) {
            $this->assertContains('soon', \DomainMOD\ReportTypes::SHARED_SHOW[$type], $type);
        }
    }

    // Every report and the Dashboard build their sentences from these, so their numbers explain themselves
    public function testThePagesUseTheSummaries()
    {
        $root = dirname(__DIR__, 2);
        $domains = file_get_contents($root . '/reporting/domains/at-risk.php');
        $this->assertStringContainsString('DomainMOD\AtRiskSummary::domainsExpiring($counts, $expiring_at_risk, $risk_days)', $domains);
        $this->assertStringContainsString('DomainMOD\AtRiskSummary::domainsRegistry($counts)', $domains);
        // The auto-renewal line's window count comes from expiry dates, so a domain marked to drop is still counted
        $this->assertStringContainsString('DomainMOD\AtRiskSummary::inWindow($manual_count, $autorenew_in_window, $risk_days)', $domains);
        $this->assertStringContainsString('DomainMOD\AtRiskSummary::domainsDropping($counts)', $domains);
        $this->assertStringContainsString("DomainMOD\AtRiskSummary::inWindow(\$unlocked_count, \$in_list('lock'), \$risk_days)", $domains);
        // Like the Domains list they link to, the lines' window counts include domains with no fee or rate (Greg's choices,
        // 2026-11-27: the list shows every domain)
        $this->assertStringContainsString('return in_array($key, $row_reasons($row), true);', $domains);
        $this->assertStringNotContainsString('$row->has_fee && $row->has_rate && in_array($key', $domains);
        $this->assertStringContainsString("\$renewing_normally = \$figures->renewingNormally('domains');", $domains);
        $this->assertStringContainsString("WEB_ROOT . '/reporting/domains/upcoming-renewals.php?days=' . \$risk_days . '#domain-list\">' . _('View on Upcoming Renewals')", $domains);
        $this->assertStringContainsString('DomainMOD\AtRiskSummary::certs($counts, $total_at_risk, $risk_days)', file_get_contents($root . '/reporting/ssl/at-risk.php'));
        $hosting = file_get_contents($root . '/reporting/hosting/at-risk.php');
        $this->assertStringContainsString('DomainMOD\AtRiskSummary::hosting($counts, $total_at_risk, $risk_days)', $hosting);
        $this->assertStringContainsString("\$renewing_normally = \$figures->renewingNormally('hosting');", $hosting);
        $this->assertStringContainsString("WEB_ROOT . '/reporting/hosting/upcoming-renewals.php?days=' . \$risk_days . '#hosting-list\">' . _('View on Upcoming Renewals')", $hosting);
        // Each report has an Expiring in 3 Days tile, filter, and badge
        foreach (array('domains' => 'domain-list', 'ssl' => 'cert-list', 'hosting' => 'hosting-list') as $type => $anchor) {
            $source = file_get_contents($root . '/reporting/' . $type . '/at-risk.php');
            $this->assertStringContainsString("displayPanel(\$soon_label, \$counts['soon'], 'danger', 'bi-alarm', '/reporting/" . $type . "/at-risk.php?show=soon#" . $anchor . "'", $source, $type);
            $this->assertStringContainsString("\$soon_label = sprintf(ngettext('Expiring in %s Day', 'Expiring in %s Days', \$soon_days), \$soon_days);", $source, $type);
            $this->assertStringNotContainsString("_('Expiring in %s Days')", $source, $type);
        }
        // Each report lets its tile's View link filter to soon, counts it, and draws its badge from the same reasons
        $ssl = file_get_contents($root . '/reporting/ssl/at-risk.php');
        $this->assertStringContainsString("\$show_values = array('all', 'overdue', 'soon', 'autorenew', 'nofee');", $domains);
        $this->assertStringContainsString("if (!in_array(\$show, array('all', 'soon', 'expiring', 'order', 'domain', 'overdue', 'nofee'), true) || (\$show === 'order' && !\$order_dates)) \$show = 'all';", $ssl);
        $this->assertStringContainsString("if (!in_array(\$show, array('all', 'soon', 'confirm', 'expiring', 'overdue', 'nofee'), true)) \$show = 'all';", $hosting);
        $this->assertStringContainsString("\$counts = array('soon' => 0, 'expiring' => 0, 'order' => 0, 'domain' => 0, 'overdue' => 0, 'nofee' => 0);", $ssl);
        $this->assertStringContainsString("\$counts = array('soon' => 0, 'confirm' => 0, 'expiring' => 0, 'overdue' => 0, 'nofee' => 0);", $hosting);
        $this->assertStringContainsString("'', false, 'next_date')," . "\n" . '    $today, $risk_end, $time->userTodayPlusDays($soon_days, $today));', $ssl);
        $this->assertStringContainsString('DomainMOD\HostingReport::atRisk($services, $today, $risk_end, DomainMOD\Hosting::addDays($today, $soon_days));', $hosting);
        foreach (array($domains, $ssl, $hosting) as $source) {
            $this->assertStringContainsString("'soon' => array(\$soon_label, \$soon_tooltip, 'danger'),", $source);
        }
        // The Reporting card reads every type's reasons, Hosting's too
        $index = file_get_contents($root . '/reporting/index.php');
        $this->assertStringContainsString('$at_risk_reasons = $figures->atRiskReasons();', $index);
        $this->assertStringContainsString("DomainMOD\AtRiskSummary::cardSoon(\$count, \$at_risk_reasons[\$type] ?? array())", $index);
        // The SSL report's lead line counts as overdue only what its Overdue tile counts, not an ended order, which the
        // order tile and the summary count (an ended order once made the page read "1 of them overdue" over a 0 tile)
        $this->assertStringContainsString("if (\$counts['overdue'] === 0) {", $ssl);
        $this->assertStringContainsString("number_format(\$total_at_risk), number_format(\$counts['overdue']));", $ssl);
        $this->assertStringNotContainsString('order_ended) $past_due++', $ssl);
        // and its Days Left says Order Ended, not Overdue, when only the order date has passed
        $this->assertStringContainsString("return !in_array('overdue', \$row->reasons, true) && !empty(\$row->order_ended) ? _('Order Ended') : _('Overdue');", $ssl);
    }
}
