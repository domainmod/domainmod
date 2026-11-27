<?php
/**
 * /tests/Unit/HistoryListFitsTest.php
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
 * The Change History list kept every value on one line, so at 1280 pixels wide its nine columns were wider than the
 * page and the Source column was off the edge. On a wide screen the table is now as wide as its box, and its long text
 * columns wrap.
 */
class HistoryListFitsTest extends TestCase
{
    public function testWideScreensFitTheTableAndWrapTheLongColumns()
    {
        $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(DIR_ROOT . '/css/datatables/history-main.css'));
        $at = strpos($css, '@media (min-width: 1200px) {');
        $this->assertNotFalse($at);
        $block = substr($css, $at);
        $this->assertMatchesRegularExpression('/#history-main\s*\{\s*inline-size:\s*100%;\s*\}/', $block);
        foreach (array('item', 'field', 'from', 'to', 'source', 'note') as $column) {
            $this->assertStringContainsString('.domainmod-list-' . $column, $block, $column);
        }
        $this->assertMatchesRegularExpression('/white-space:\s*normal;/', $block);
        $this->assertStringNotContainsString('.domainmod-list-when', $block, 'the short columns stay on one line');
    }

} //@formatter:on
