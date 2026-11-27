<?php
/**
 * /tests/Unit/RtlDisplayTest.php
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
 * Three right-to-left display slips, seen in Arabic: the renewal chart cut short its leftmost month's slanted label,
 * list cells cut short a long left-to-right name at its start instead of its end, and English text in a cell had its
 * punctuation moved to the other side (".Quillfern Media Inc"). The chart now makes room for the label where a
 * reversed axis actually draws it, and list cells take their direction from their own text.
 */
class RtlDisplayTest extends TestCase
{
    public function testAReversedMonthAxisMakesRoomForItsLeftmostLabel()
    {
        $js = file_get_contents(DIR_ROOT . '/js/charts.js');
        $this->assertStringContainsString('afterFit: reversedLabelRoom', $js);
        $at = strpos($js, 'function reversedLabelRoom(axis) {');
        $this->assertNotFalse($at);
        $body = substr($js, $at, 1200);
        $this->assertStringContainsString('if (!rtl || !axis.labelRotation', $body, 'left-to-right charts are left as Chart.js draws them');
        $this->assertStringContainsString('sizes.last.width', $body, 'the last label is the one at the left');
        $this->assertStringContainsString('axis.paddingLeft = Math.max(axis.paddingLeft,', $body);
    }

    public function testListCellsTakeTheirDirectionFromTheirOwnText()
    {
        $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(DIR_ROOT . '/css/base.css'));
        $this->assertMatchesRegularExpression('/\[dir="rtl"\] :is\(#domains-main, #ssl-main, #hosting-main, #watch-main, #history-main, \.domainmod-dense-table\) > tbody > tr > td \{\s*unicode-bidi: plaintext;\s*text-align: right;\s*\}/', $css);
    }

} //@formatter:on
