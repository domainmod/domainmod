<?php
/**
 * /tests/Unit/ListFocusWrapTest.php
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
 * A short column on the Domains, SSL Certificates, and Watch lists is as narrow as its values, so a cell there that fits
 * stays on one line while it has focus. Opening it let the column narrow and wrap it, such as an SSL certificate's
 * status icon onto a line of its own after a search left one row. Only a cut-short cell opens, and js/server-list.js
 * marks every cut-short cell, links included.
 */
class ListFocusWrapTest extends TestCase
{
    public function testAFittingShortCellStaysOnOneLineOnFocus()
    {
        foreach (array('domains-main', 'ssl-main', 'watch-main') as $table) {
            $css = file_get_contents(dirname(__DIR__, 2) . '/css/datatables/' . $table . '.css');
            $this->assertMatchesRegularExpression('/@media \(hover: hover\) \{\s*#' . $table . '\.dataTable > tbody > tr > :is\(([^)]*)\):focus-within:not\(\[data-domainmod-cut\]\) \{\s*overflow: hidden;\s*white-space: nowrap;/', $css, $table);
            // It covers every short column, the ones whose rule makes them as narrow as their values (inline-size: 1%)
            preg_match('/@media \(hover: hover\) \{\s*#' . $table . '\.dataTable > tbody > tr > :is\(([^)]*)\):focus-within/', $css, $focus);
            preg_match('/((?:#' . $table . ' > :is\(thead, tbody\) > tr > [^{]+)+)\{\s*inline-size: 1%;/', $css, $short);
            preg_match_all('/\.domainmod-list-[a-z-]+/', $short[1] ?? '', $short_columns);
            preg_match_all('/\.domainmod-list-[a-z-]+/', $focus[1] ?? '', $focus_columns);
            $this->assertNotEmpty($short_columns[0], $table);
            $this->assertEqualsCanonicalizing(array_unique($short_columns[0]), array_unique($focus_columns[0]), $table);
        }
    }

    public function testEveryCutShortCellIsMarked()
    {
        $js = file_get_contents(dirname(__DIR__, 2) . '/js/server-list.js');
        $this->assertStringContainsString("if (cell.scrollWidth > cell.clientWidth) {\n                    cell.setAttribute('data-domainmod-cut', '');\n                    if (!has_stop) cell.setAttribute('tabindex', '0');", $js);
        $this->assertStringNotContainsString("if (!marked && cell.querySelector(", $js, 'cells with a link are marked too');
        // Only a marked (opened) cell is skipped while it has focus, so a focused cell that fits is still measured, and
        // marked if narrowing the window cuts it short
        $this->assertStringContainsString("if (marked && cell.contains(document.activeElement)) return;", $js);
        $this->assertStringNotContainsString("                if (cell.contains(document.activeElement)) return;", $js);
    }
} //@formatter:on
