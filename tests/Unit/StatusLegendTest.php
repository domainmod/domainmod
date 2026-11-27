<?php
/**
 * /tests/Unit/StatusLegendTest.php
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

use DomainMOD\DomainListColumns;
use DomainMOD\DomainStatus;
use DomainMOD\HostingListColumns;
use DomainMOD\Layout;
use DomainMOD\SslListColumns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * The Domains, SSL Certificates, and Hosting lists show a status as just an icon, with its meaning only in a tooltip,
 * so the icons had to be hovered one at a time to learn them. Each list now has a legend under the table
 * (Layout::statusLegend()), built from the same icons the cells use.
 */
class StatusLegendTest extends TestCase
{
    public function testTheLegendShowsEachIconWithItsMeaning()
    {
        $html = (new Layout())->statusLegend(array(
            array('x', 'Expired <soon>', 'secondary', 'bi-x-circle'),
            array('P', 'Privacy Enabled', 'muted', 'bi-shield-lock-fill')));
        $this->assertStringContainsString('<i class="bi bi-x-circle text-secondary-emphasis" aria-hidden="true"></i> Expired &lt;soon&gt;</li>', $html);
        $this->assertStringContainsString('<i class="bi bi-shield-lock-fill text-body-secondary" aria-hidden="true"></i> Privacy Enabled</li>', $html);
        $this->assertStringContainsString('aria-labelledby="domainmod-status-legend-heading"', $html);
    }

    public function testTheDomainsLegendHasEveryIconItsCellsCanShow()
    {
        $legend = DomainListColumns::legendBadges();
        $this->assertSame(count(DomainListColumns::statusBadges()) + 1 + count(DomainStatus::problemBadgeList()), count($legend));
        $this->assertContains(DomainListColumns::privacyBadge(), $legend);
        foreach (DomainStatus::problemBadgeList() as $badge) $this->assertContains($badge, $legend);
    }

    public static function lists()
    {
        return array(
            'domains' => array('domains/index.php', 'classes/DomainMOD/DomainListColumns.php', 'DomainMOD\\DomainListColumns::legendBadges()'),
            'SSL' => array('ssl/index.php', 'classes/DomainMOD/SslListColumns.php', 'DomainMOD\\SslListColumns::statusBadges()'),
            'hosting' => array('hosting/index.php', 'classes/DomainMOD/HostingListColumns.php', 'DomainMOD\\HostingListColumns::legendBadges()'),
        );
    }

    #[DataProvider('lists')]
    public function testEachListShowsTheLegendFromTheCellsOwnIcons($page, $columns, $call)
    {
        $this->assertStringContainsString('<?php echo $layout->statusLegend(' . $call . '); ?>', file_get_contents(DIR_ROOT . '/' . $page));
        $this->assertStringContainsString('$badges = self::statusBadges();', file_get_contents(DIR_ROOT . '/' . $columns));
    }

    public function testTheHostingLegendHasTheRenewalDateIconsToo()
    {
        $legend = HostingListColumns::legendBadges();
        $this->assertSame(count(HostingListColumns::statusBadges()) + 2, count($legend));
        foreach (HostingListColumns::renewalStateBadges() as $badge) $this->assertContains($badge, $legend);
        $columns = file_get_contents(DIR_ROOT . '/classes/DomainMOD/HostingListColumns.php');
        $this->assertStringContainsString('$state_badge = self::renewalStateBadges()[$state === Hosting::STATE_CONFIRM ? \'confirm\' : \'passed\'];', $columns);
    }

    public function testEveryBadgeHasACodeDescriptionColourAndIcon()
    {
        foreach (array(DomainListColumns::statusBadges(), SslListColumns::statusBadges(), HostingListColumns::legendBadges(), DomainStatus::problemBadgeList()) as $badges) {
            foreach ($badges as $badge) {
                $this->assertCount(4, $badge);
                $this->assertStringStartsWith('bi-', $badge[3]);
            }
        }
    }

} //@formatter:on
