<?php
/**
 * /tests/Unit/FormatPercentTest.php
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

use DomainMOD\Format;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * The reports' percentages (Format::percent()): one decimal place, worked out as floor(share * 10 + 0.5) from
 * $part / $whole * 100, so js/charts.js's percent() gives the same text from the same doubles. A tiny share is "<0.1%",
 * an exact zero "0%", and 1,000 tenths "100%". There's no share ("-") for a whole that isn't above zero or a negative
 * part. Browser checks run the same cases through js/charts.js.
 */
class FormatPercentTest extends TestCase
{
    // Each case: the part, the whole, and the text. A share just under a tie (8,999.99 of 2,000,000 is 0.4499995%) rounds
    // down, and one that floating-point noise puts a hair under a tie (9 of 2,000) still rounds the same way everywhere.
    public static function cases()
    {
        return array(
            'a tie that rounds up' => array(9, 2000, '0.5%'),
            'another tie' => array(3, 2000, '0.2%'),
            'just under a tie' => array(8999.99, 2000000, '0.4%'),
            'a share below 0.0000005%' => array(0.00000001, 2000000, '<0.1%'),
            'a third' => array(1, 3, '33.3%'),
            'two thirds' => array(2, 3, '66.7%'),
            'a third from tenths' => array(0.1, 0.3, '33.3%'),
            'a whole number keeps its decimal' => array(23, 100, '23.0%'),
            'an eighth' => array(1, 8, '12.5%'),
            'a penny of twenty' => array(0.01, 20, '0.1%'),
            'all of it' => array(1, 1, '100%'),
            'rounds to all of it' => array(1999, 2000, '100%'),
            'none of it' => array(0, 5, '0%'),
            'text figures, as the database gives them' => array('12.50', '50.00', '25.0%'),
        );
    }

    #[DataProvider('cases')]
    public function testEachShare($part, $whole, $text)
    {
        $this->assertSame($text, Format::percent($part, $whole));
    }

    // A share above 0 is never 0%, whatever the format, and the "<" goes in front of the whole formatted text
    public function testATinyShareWithASignFirstFormat()
    {
        $this->assertSame('<%0.1', Format::percent(1, 100000000, '%%%s'));
        $this->assertSame('%0', Format::percent(0, 3, '%%%s'));
        $this->assertSame('%100', Format::percent(4, 4, '%%%s'));
        $this->assertSame('12.5 %', Format::percent(1, 8, '%s %%'));
    }

    // A whole that isn't above zero, or a negative part, gives no share
    public function testNoShare()
    {
        foreach (array(array(1, 0), array(0, 0), array(1, -5), array(-1, 5), array(1, '')) as $case) {
            $this->assertSame('-', Format::percent($case[0], $case[1]), implode(' of ', $case));
            $this->assertSame('', Format::percentOrder($case[0], $case[1]), implode(' of ', $case));
        }
    }

    // The sort value is the unrounded share, so 33.3% and 33.33% sort apart
    public function testTheSortValueIsUnrounded()
    {
        $this->assertSame(1 / 3 * 100, Format::percentOrder(1, 3));
        $this->assertSame(0.0, Format::percentOrder(0, 3));
        $this->assertSame(100.0, Format::percentOrder(2, 2));
    }

    // Shares show only when the whole is above zero and no figure that gets one is negative
    public function testWhenSharesShow()
    {
        $this->assertTrue(Format::sharesShown(10, array(4, 6)));
        $this->assertTrue(Format::sharesShown(10, array(0, 10)));
        $this->assertTrue(Format::sharesShown('10.00', array('4.00', '6.00')));
        $this->assertFalse(Format::sharesShown(0, array(0, 0)));
        $this->assertFalse(Format::sharesShown(-5, array()));
        $this->assertFalse(Format::sharesShown(10, array(12, -2)));
        $this->assertFalse(Format::sharesShown(null, array()));
    }
} //@formatter:on
