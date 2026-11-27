<?php
/**
 * /tests/Unit/ReportTypeSwitchRootTest.php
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
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The report type switch (Layout::reportTypeSwitch()) escapes its whole address for the attribute, the install's folder
 * included. WEB_ROOT is a constant, so the test runs in its own process and defines it itself.
 */
#[RunTestsInSeparateProcesses]
class ReportTypeSwitchRootTest extends TestCase
{
    public function testTheSwitchEscapesTheWebRoot()
    {
        define('WEB_ROOT', '/a&b"c');
        $html = (new Layout())->reportTypeSwitch('renewals', 'domains', array('days' => 30), true);

        $this->assertStringContainsString('<a href="/a&amp;b&quot;c/reporting/ssl/upcoming-renewals.php?days=30"', $html);
        $this->assertStringNotContainsString('/a&b"c', $html);
    }

    // The cost reports' switch has four buttons, All first, and three before the hosting tables exist
    public function testTheCostSwitchHasAllFirstAndLeavesOutHostingBeforeTheTables()
    {
        define('WEB_ROOT', '/a&b"c');
        $layout = new Layout();
        $html = $layout->reportTypeSwitch('costs', 'ssl', array('group' => 'type'), true, array('group' => 'type'));

        $this->assertSame(4, substr_count($html, '<a href="'));
        $this->assertStringContainsString('<a href="/a&amp;b&quot;c/reporting/costs.php?group=category" class="btn btn-sm btn-outline-secondary">All</a>', $html);
        $this->assertStringContainsString('<a href="/a&amp;b&quot;c/reporting/hosting/costs.php?group=category" class="btn btn-sm btn-outline-secondary">Hosting Services</a>', $html);
        $this->assertStringContainsString('<a href="/a&amp;b&quot;c/reporting/ssl/costs.php?group=type" class="btn btn-sm btn-danger active" aria-current="true">SSL Certificates</a>', $html);
        $this->assertLessThan(strpos($html, '>Domains<'), strpos($html, '>All<'));
        $this->assertLessThan(strpos($html, '>Hosting Services<'), strpos($html, '>Domains<'));
        $this->assertLessThan(strpos($html, '>SSL Certificates<'), strpos($html, '>Hosting Services<'));

        $html = $layout->reportTypeSwitch('costs', 'all', array('group' => 'month'), false, array('group' => 'month'));
        $this->assertSame(3, substr_count($html, '<a href="'));
        $this->assertStringNotContainsString('Hosting Services', $html);
        $this->assertStringContainsString('<a href="/a&amp;b&quot;c/reporting/domains/costs.php?group=month" class="btn btn-sm btn-outline-secondary">Domains</a>', $html);
    }

} //@formatter:on
