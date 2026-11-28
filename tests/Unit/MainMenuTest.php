<?php
/**
 * /tests/Unit/MainMenuTest.php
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
 * The main menu's icons: Domains has the globe that stands for domains elsewhere (the Dashboard panel, the empty
 * Domains list, and the "Default for domains" markers), and Subdomains a forked signpost. TypeOrderTest checks the
 * items' order.
 */
class MainMenuTest extends TestCase
{
    public function testTheTopItemsHaveTheirIcons()
    {
        $menu = file_get_contents(dirname(__DIR__, 2) . '/_includes/layout/menu-main.inc.php');
        preg_match_all('#<a href="<\?php echo \$web_root; \?>/([a-z]*)/?" class="nav-link[^\n]*\n\s*<i class="nav-icon bi (bi-[a-z0-9-]+)"></i>#', $menu, $items, PREG_SET_ORDER);
        $icons = array();
        foreach ($items as $item) $icons[$item[1]] = $item[2];
        $this->assertSame('bi-globe2', $icons['domains'] ?? '');
        $this->assertSame('bi-signpost-split-fill', $icons['subdomains'] ?? '');
        // Administration has the building with a gear, so it no longer looks like Maintenance's tools (Greg's choice,
        // 2026-11-28)
        $this->assertSame('bi-building-gear', $icons['admin'] ?? '');
        // Each of the main items has its own icon
        $this->assertSame(count($icons), count(array_unique($icons)));
    }
} //@formatter:on
