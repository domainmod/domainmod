<?php
/**
 * /tests/Unit/LightOutlineButtonTest.php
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

// Outline success and danger buttons are darker in light mode, where Bootstrap's green and red text fall just short of
// 4.5:1 on a list's striped rows
class LightOutlineButtonTest extends TestCase
{
    const SHADES = array('success' => '#146c43', 'danger' => '#b02a37');

    public function testLightModeDarkensTheTextBorderAndFill(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/css/base.css');
        foreach (self::SHADES as $kind => $shade) {
            $this->assertSame(1, preg_match('/\[data-bs-theme="light"\] \.btn-outline-' . $kind . ' \{([^}]*)\}/', $css, $rule), $kind);
            foreach (array('--bs-btn-color', '--bs-btn-border-color', '--bs-btn-hover-bg', '--bs-btn-hover-border-color',
                         '--bs-btn-active-bg', '--bs-btn-active-border-color') as $property) {
                $this->assertStringContainsString($property . ': ' . $shade . ';', $rule[1], $kind . ' ' . $property);
            }
        }
    }

    // The darker shades read at 4.5:1 or more on the page (#ffffff) and on a striped row (#fbfbfc), and white text reads
    // at 4.5:1 or more on them when hovered or pressed, where Bootstrap's green (#198754) and red (#dc3545) fall short on
    // a striped row
    public function testTheDarkerShadesPassOnThePageAndRows(): void
    {
        foreach (self::SHADES as $kind => $shade) {
            foreach (array('#ffffff', '#fbfbfc') as $background) {
                $this->assertGreaterThanOrEqual(4.5, self::contrast($shade, $background), $kind . ' on ' . $background);
            }
            $this->assertGreaterThanOrEqual(4.5, self::contrast('#ffffff', $shade), 'white on ' . $kind);
        }
        $this->assertLessThan(4.5, self::contrast('#198754', '#fbfbfc'));
        $this->assertLessThan(4.5, self::contrast('#dc3545', '#fbfbfc'));
    }

    private static function contrast($a, $b)
    {
        $luminance = function ($hex) {
            $channels = array_map(function ($pair) {
                $value = hexdec($pair) / 255;
                return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
            }, str_split(ltrim($hex, '#'), 2));
            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };
        $light = max($luminance($a), $luminance($b));
        $dark = min($luminance($a), $luminance($b));
        return ($light + 0.05) / ($dark + 0.05);
    }
}
