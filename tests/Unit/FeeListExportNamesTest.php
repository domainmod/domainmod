<?php
/**
 * /tests/Unit/FeeListExportNamesTest.php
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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FeeListExportNamesTest extends TestCase
{
    // Each page, the names its export rows write, and how many rows write them
    public static function pages(): array
    {
        return array(
            'registrar fees' => array('assets/registrar-fees.php', array('$registrar_name'), 1),
            'SSL provider fees' => array('assets/ssl-provider-fees.php', array('$ssl_provider_name', '$row->type'), 1),
            'hosting fees' => array('assets/hosting-fees.php', array('$provider_name', '$row->type'), 2),
        );
    }

    // Names are stored HTML-escaped, and these exports call Export::decodesStoredText(), so Export::writeRow() decodes
    // their cells ("Acme & Sons", not "Acme &amp; Sons") and the rows pass them as stored, without decoding them first
    // (twice would change a name typed as "R&amp;D")
    #[DataProvider('pages')]
    public function testTheExportRowsWriteNamesUnescaped(string $page, array $names, int $rows): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
        $export = substr($source, strpos($source, 'if ($export_data === 1) {'));
        $export = substr($export, 0, strpos($export, '$export->closeFile('));
        foreach ($names as $name) {
            $this->assertSame($rows, preg_match_all('/^\s*' . preg_quote($name, '/') . ',$/m', $export), $page . ': ' . $name);
            $this->assertStringNotContainsString('$unsanitize->text(' . $name . ')', $export, $page . ': ' . $name . ' decoded twice');
        }
    }
}
