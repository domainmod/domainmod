<?php
/**
 * /tests/Unit/DarkOutlineButtonTest.php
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

// Outline secondary buttons are lighter in dark mode, where Bootstrap's grey is too faint to read
class DarkOutlineButtonTest extends TestCase
{
    public function testDarkModeLightensTheTextAndBorder(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/css/base.css');
        $this->assertSame(1, preg_match('/\[data-bs-theme="dark"\] \.btn-outline-secondary \{([^}]*)\}/', $css, $rule));
        foreach (array('--bs-btn-color', '--bs-btn-border-color') as $property) {
            $this->assertStringContainsString($property . ': #b5bdcd;', $rule[1]);
        }
        // Hover keeps Bootstrap's grey background with white text, which reads at 4.7:1
        $this->assertStringNotContainsString('--bs-btn-hover', $rule[1]);
    }

    // Dark mode's secondary grey reads at 4.5:1 or more on its page (#2e3440), cards (#3b4252), and striped rows
    // (#434c5e), where Bootstrap's grey doesn't
    public function testTheLighterGreyPassesOnThePageCardsAndRows(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/css/base.css');
        $this->assertStringContainsString('--bs-secondary: #b5bdcd;', $css);
        foreach (array('#2e3440', '#3b4252', '#434c5e') as $background) {
            $this->assertGreaterThanOrEqual(4.5, self::contrast('#b5bdcd', $background), $background);
        }
        $this->assertLessThan(3.0, self::contrast('#6c757d', '#3b4252'));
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
