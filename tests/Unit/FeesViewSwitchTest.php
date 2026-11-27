<?php
/**
 * /tests/Unit/FeesViewSwitchTest.php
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
 * The three fees reports show In Use (the fees something still uses, the default) or All Fees as a switch under the
 * type switch, marking the selected view, in place of separate View All and Active Only buttons (Greg's choice,
 * 2026-11-27).
 */
class FeesViewSwitchTest extends TestCase
{
    const REPORTS = array(
        'reporting/domains/registrar-fees.php' => array('domains', '/reporting/domains/registrar-fees.php', 'registrar-fees.php'),
        'reporting/hosting/provider-fees.php' => array('hosting', '/reporting/hosting/provider-fees.php', 'provider-fees.php'),
        'reporting/ssl/provider-fees.php' => array('ssl', '/reporting/ssl/provider-fees.php', 'provider-fees.php'));

    public function testEachReportHasTheSwitchUnderItsTypeSwitch()
    {
        foreach (self::REPORTS as $page => $report) {
            list($type, $path, $file) = $report;
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
            $switch = 'echo $layout->pageSwitch(array(_(\'In Use\') => \'' . $path . '?all=0\', _(\'All Fees\') => \'' . $path
                . '?all=1\'), $all == "1" ? _(\'All Fees\') : _(\'In Use\'), _(\'Fee view\'));';
            $this->assertStringContainsString($switch, $source, $page);
            $type_switch = strpos($source, "reportTypeSwitch('fees', '" . $type . "'");
            $this->assertNotFalse($type_switch, $page);
            $this->assertGreaterThan($type_switch, strpos($source, $switch), $page . ': under the type switch');
            // The old buttons are gone, and the empty state's link says All Fees
            $this->assertStringNotContainsString("_('View All')", $source, $page);
            $this->assertStringNotContainsString("_('Active Only')", $source, $page);
            $this->assertStringContainsString("'" . $file . "?all=1', _('All Fees'));", $source, $page);
            // A missing or non-text value opens In Use, and the export keeps the view that's open
            $this->assertStringContainsString('$all = is_string($all) ? $all : \'\';', $source, $page);
            $this->assertStringContainsString("'" . $file . '?export_data=1&all=\' . urlencode($all)', $source, $page);
        }
    }

    // The switch's group gets the label it's given, so the fees reports' two switches have different names for screen
    // readers, and it keeps "Show" when none is given
    public function testTheSwitchNamesItsGroup()
    {
        if (!defined('WEB_ROOT')) define('WEB_ROOT', '');
        $html = (new \DomainMOD\Layout())->pageSwitch(array('In Use' => '/a', 'All Fees' => '/b'), 'All Fees', 'Fee view');
        $this->assertStringContainsString('role="group" aria-label="Fee view"', $html);
        $this->assertStringContainsString('aria-current="true">All Fees</a>', $html);
        $html = (new \DomainMOD\Layout())->pageSwitch(array('Domains' => '/a'), 'Domains');
        $this->assertStringContainsString('role="group" aria-label="Show"', $html);
    }

} //@formatter:on
