<?php
/**
 * /tests/Unit/DashboardPanelTest.php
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

use DomainMOD\Dashboard;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Dashboard::displayPanel(): a count card by default, and with a figure (such as All Costs' total cost) the figure in
 * the number's place, escaped, with no count for screen readers, while the count still decides the View link. An
 * empty icon leaves the icon out.
 */
#[RunTestsInSeparateProcesses]
class DashboardPanelTest extends TestCase
{
    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
    }

    public function testACountCard()
    {
        $html = (new Dashboard())->displayPanel('Domains', 1234, 'danger', 'bi-globe2', '/domains/', 'Report', '$5.00 USD');
        $this->assertStringContainsString('<div class="fs-2 fw-semibold lh-1">1,234</div>', $html);
        $this->assertStringContainsString('<i class="bi bi-globe2 fs-3 text-danger" aria-hidden="true"></i>', $html);
        $this->assertStringContainsString('<span class="visually-hidden"> Domains (1,234), Report</span>', $html);
        $this->assertStringContainsString('href="/dm/domains/"', $html);
    }

    // A zero figure still has the link when there are items, such as free hosting services
    public function testAZeroFigureWithItemsHasTheLink()
    {
        $html = (new Dashboard())->displayPanel('Total', 2, 'danger', '', '/reporting/costs.php', '', 'USD', '$0.00');
        $this->assertStringContainsString('href="/dm/reporting/costs.php"', $html);
    }

    public function testAFigureCardWithNoIcon()
    {
        $html = (new Dashboard())->displayPanel('Total', 146, 'danger', '', '/reporting/costs.php', 'Report', 'USD',
            "\u{2066}$8,235.79 <b>\u{2069}");
        $this->assertStringContainsString('<div class="fs-4 fw-semibold lh-1 text-break">' . "\u{2066}" .
            '$8,235.79 &lt;b&gt;' . "\u{2069}" . '</div>', $html);
        $this->assertStringNotContainsString('146', $html);
        $this->assertStringNotContainsString('<i class="bi ', str_replace('<i class="bi bi-arrow-right"', '', $html));
        $this->assertStringContainsString('<span class="visually-hidden"> Total, Report</span>', $html);
        $this->assertStringContainsString('href="/dm/reporting/costs.php"', $html);
    }

    // The count still decides the View link, whatever the figure shows
    public function testAFigureCardWithNoItemsHasNoLink()
    {
        $html = (new Dashboard())->displayPanel('Total', 0, 'danger', '', '/reporting/costs.php', '', 'USD', '$5.00');
        $this->assertStringContainsString('$5.00', $html);
        $this->assertStringNotContainsString('href=', $html);
    }
}
