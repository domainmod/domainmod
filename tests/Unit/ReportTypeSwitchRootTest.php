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

} //@formatter:on
