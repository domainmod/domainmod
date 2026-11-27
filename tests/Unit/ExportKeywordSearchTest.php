<?php
/**
 * /tests/Unit/ExportKeywordSearchTest.php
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

use DomainMOD\FilterToolbar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ExportKeywordSearchTest extends TestCase
{
    public static function lists(): array
    {
        return array(
            'domains' => array('domains/index.php', '$filter_search_for'),
            'SSL certificates' => array('ssl/index.php', '$list_search_for'),
            'hosting' => array('hosting/index.php', '$list_search_for'),
        );
    }

    // The keyword is kept HTML-escaped in the session, so the export's Keyword Search line decodes it ("R&D", not
    // "R&amp;D"), as the filter chips and the filter form do
    #[DataProvider('lists')]
    public function testTheKeywordSearchLineIsDecoded(string $page, string $keyword): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
        $this->assertSame(1, preg_match("/_\('Keyword Search'\) \. ':',\s*DomainMOD\\\\FilterToolbar::decode\(" . preg_quote($keyword, '/') . '\)/', $source), $page);
    }

    public function testDecodeTurnsTheStoredKeywordBackIntoWhatWasTyped(): void
    {
        $this->assertSame('R&D "Labs" <x>', FilterToolbar::decode(htmlspecialchars('R&D "Labs" <x>', ENT_QUOTES, 'UTF-8')));
    }
}
