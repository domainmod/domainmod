<?php
/**
 * /tests/Unit/QueueIntroTest.php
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

use PHPUnit\Framework\TestCase;

/*
 * The Domain Queue's intro page (queue/intro.php, Add Domains Automatically) sends people who want an integration for a
 * registrar it doesn't support to the Support Portal, where feature requests live (CONTRIBUTING.md), instead of asking
 * them to email suggestions@domainmod.org (5.01.0 small fixes). The page was the last place that named that address.
 * Checked in the page source, since the page is a script.
 */
class QueueIntroTest extends TestCase
{
    public function testARegistrarRequestGoesToTheSupportPortal()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/queue/intro.php');
        $this->assertStringNotContainsString('suggestions@', $source);
        // (escaped in its double-quoted string, so PHP never reads $s as a variable)
        $this->assertStringContainsString('Does your registrar have an API that isn\'t supported yet? Request an integration in our %1\$sSupport Portal%2\$s, where other users can vote on it.', $source);
        $this->assertStringContainsString('<a href="https://support.domainmod.org" target="_blank" rel="noopener">', $source);
    }

} //@formatter:on
