<?php
/**
 * /tests/Unit/TypeOrderTest.php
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
 * Wherever domains, hosting, and SSL certificates appear together, they're in that order: Domains, then Hosting, then SSL
 * Certificates. This checks the main places, the sidebar, the Dashboard, Reporting, and the expiration email, by where
 * each part appears in the source. The Reporting page's reports that come in one per type follow ReportTypes' order.
 */
class TypeOrderTest extends TestCase
{
    protected function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    public static function orders()
    {
        return array(
            'sidebar items' => array('_includes/layout/menu-main.inc.php', array(
                '<?php echo $web_root; ?>/domains/"', '<?php echo $web_root; ?>/hosting/"', '<?php echo $web_root; ?>/ssl/"')),
            'sidebar asset groups' => array('_includes/layout/menu-main.inc.php', array(
                "<li class=\"nav-header\"><?php echo _('Domains') ?></li>", "<li class=\"nav-header\"><?php echo _('Hosting') ?></li>",
                "<li class=\"nav-header\"><?php echo _('SSL Certificates') ?></li>", "<li class=\"nav-header\"><?php echo _('Shared') ?></li>")),
            'sidebar custom fields' => array('_includes/layout/menu-main.inc.php', array(
                '/admin/domain-fields/"', '/admin/hosting-fields/"', '/admin/ssl-fields/"')),
            'dashboard totals' => array('dashboard/index.php', array(
                "ngettext('%s Domain', '%s Domains', \$total_live_domains)", "ngettext('%s Hosting Service', '%s Hosting Services', \$total_live_hosting)",
                "ngettext('%s SSL Certificate', '%s SSL Certificates', \$total_live_ssl)", "ngettext('%s Sold Domain', '%s Sold Domains', \$total_sold_domains)")),
            'dashboard coming up' => array('dashboard/index.php', array(
                "dueCounts(\$pdo, 'domains'", "dueCounts(\$pdo, 'hosting'", "dueCounts(\$pdo, 'ssl'")),
            'dashboard pending' => array('dashboard/index.php', array(
                "_('Domain renewals')", "_('Hosting renewals')", "_('SSL renewals')")),
            'dashboard chart series' => array('dashboard/index.php', array(
                "array_column(array_column(\$renewal_months, 'domains'), 'cost')",
                "array_column(array_column(\$renewal_months, 'hosting'), 'cost')",
                "array_column(array_column(\$renewal_months, 'certs'), 'cost')")),
            // The Reporting page has one tile per group, and the reports' switch lists the types in ReportTypes' order
            'reporting renewals' => array('classes/DomainMOD/ReportTypes.php', array(
                "'/reporting/upcoming-renewals.php'", "'/reporting/domains/upcoming-renewals.php'", "'/reporting/hosting/upcoming-renewals.php'", "'/reporting/ssl/upcoming-renewals.php'")),
            'reporting fees' => array('classes/DomainMOD/ReportTypes.php', array(
                "'/reporting/domains/registrar-fees.php'", "'/reporting/hosting/provider-fees.php'", "'/reporting/ssl/provider-fees.php'")),
            'reporting at risk' => array('classes/DomainMOD/ReportTypes.php', array(
                "'/reporting/domains/at-risk.php'", "'/reporting/hosting/at-risk.php'", "'/reporting/ssl/at-risk.php'")),
            'reporting costs switch' => array('classes/DomainMOD/ReportTypes.php', array(
                "'/reporting/costs.php'", "'/reporting/domains/costs.php'", "'/reporting/hosting/costs.php'", "'/reporting/ssl/costs.php'")),
            'reporting switch labels' => array('classes/DomainMOD/ReportTypes.php', array(
                "case 'all': return _('All');", "case 'domains': return _('Domains');", "case 'hosting': return _('Hosting Services');",
                "case 'ssl': return _('SSL Certificates');")),
            'expiration email' => array('classes/DomainMOD/Email.php', array(
                '$this->showDomainsHtml(', '$this->showHostingHtml(', '$this->showSslHtml(',
                '$this->showDomainsText(', '$this->showHostingText(', '$this->showSslText(')),
            // One card for the cost reports, listing All and then each type (Greg's choice, 2026-11-26)
            'reporting costs card' => array('reporting/index.php', array(
                "landingLinks(_('Total Costs')", "DomainMOD\\ReportTypes::menu('costs', \$hosting_available)")),
        );
    }

    /*
     * The sidebar's main items: Domains, then Subdomains right after it (from the 5.0.0 update), Hosting and SSL
     * Certificates, then the Import Queue right after SSL Certificates (it imports into Domains and SSL Certificates),
     * the Watch List, the Bulk Updater, Reporting, Change History, and Assets. Assets' Domains group ends with Segments,
     * then Marketplaces (from the 5.01.0 update), as the Assets page's tiles do.
     */
    public function testTheSidebarsMainItemsAreInOrder()
    {
        $source = $this->source('_includes/layout/menu-main.inc.php');
        preg_match_all('#<a href="<\?php echo \$web_root; \?>/([a-z]*)/?" class="nav-link#', $source, $matches);
        $this->assertSame(array('', 'domains', 'subdomains', 'hosting', 'ssl', 'queue', 'watch', 'bulk', 'reporting', 'history'),
            array_slice($matches[1], 0, 10));
        $this->assertLessThan(strpos($source, "aria-label=\"<?php echo _('Assets'); ?>\""), strpos($source, '/history/"'));
        $this->assertSame(1, substr_count($source, '/segments/"'));
        $this->assertLessThan(strpos($source, '/segments/"'), strpos($source, '/reporting/domains/registrar-fees.php'));
        // Only its own link and Marketplaces lie between it and the Hosting heading
        $start = strpos($source, '/segments/"');
        $end = strpos($source, "<li class=\"nav-header\"><?php echo _('Hosting') ?>");
        $this->assertLessThan($end, $start);
        $between = substr($source, $start, $end - $start);
        $this->assertSame(2, substr_count($between, 'class="nav-link'));
        $this->assertSame(1, substr_count($between, '/assets/marketplaces.php"'));
        $this->assertStringContainsString('if (DomainMOD\\DomainInvesting::isAvailable()) {', $between);
    }

    #[DataProvider('orders')]
    public function testTheTypesAreInOrder($path, $parts)
    {
        $source = $this->source($path);
        $positions = array();
        foreach ($parts as $part) {
            $this->assertSame(1, substr_count($source, $part), $part);
            $positions[] = strpos($source, $part);
        }
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
    }

} //@formatter:on
