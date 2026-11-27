<?php
/**
 * /tests/Unit/ExportDecodeCellsTest.php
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

use DomainMOD\Export;
use DomainMOD\Sanitize;
use PHPUnit\Framework\TestCase;

/*
 * Exports wrote names, notes, and the header block's filter names as they're stored, HTML-escaped, so a CSV showed
 * "Acme &amp; Sons". An export of stored text now calls Export::decodesStoredText(), and Export::writeRow() then
 * decodes its text cells, the way Unsanitize::text() does, before protecting them from running as a formula. Cells that
 * are plain text already (the lists' Table Search and custom field filter descriptions) are marked with
 * Export::decoded(), and exports of text kept as it came, or decoded already, don't call it.
 */
class ExportDecodeCellsTest extends TestCase
{
    private function written(array $row, $decodes = true)
    {
        $file = fopen('php://memory', 'w+');
        $export = new Export();
        if ($decodes) $export->decodesStoredText();
        $export->writeRow($file, $row);
        rewind($file);
        $line = stream_get_contents($file);
        fclose($file);
        return $line;
    }

    public function testStoredTextIsWrittenAsItWasTyped()
    {
        $stored = (new Sanitize())->text('Acme & Sons <"Ltd"> O\'Brien');
        $this->assertSame('Acme &amp; Sons &lt;&quot;Ltd&quot;&gt; O&#039;Brien', $stored);
        $this->assertSame("\"Acme & Sons <\"\"Ltd\"\"> O'Brien\",12.5,3\n", $this->written(array($stored, 12.5, 3)));
    }

    public function testADecodedFormulaIsStillProtected()
    {
        $stored = (new Sanitize())->text('=1+1 & more');
        $this->assertSame("\"'=1+1 & more\"\n", $this->written(array($stored)));
    }

    // Text marked as decoded, such as the lists' Table Search, as typed, isn't decoded
    public function testDecodedTextIsWrittenAsItIs()
    {
        $this->assertSame("\"{\"\"name\"\":\"\"R&amp;D\"\"}\"\n", $this->written(array(Export::decoded('{"name":"R&amp;D"}'))));
        $this->assertSame("'=SUM(A1)\n", $this->written(array(Export::decoded('=SUM(A1)'))));
    }

    // An export that doesn't call decodesStoredText() writes its text as it is, so the Debug Log's JSON, a Data
    // Warehouse TXT record, or a Watch List note decoded by its page keeps a literal "&amp;"
    public function testAnExportThatDoesntDecodeWritesTextAsItIs()
    {
        $this->assertSame("\"{\"\"Input\"\":\"\"&quot;hi&quot;\"\"}\",A&amp;B\n", $this->written(array('{"Input":"&quot;hi&quot;"}', 'A&amp;B'), false));
    }

    // The exports of stored text decode it, and the exports of raw or decoded text (the Debug Log, the Data Warehouse's
    // server data, the Change History, the Renewal Calendar, the SSL Queue, and the Watch List) don't, apart from the
    // Data Warehouse's own server name and host
    public function testOnlyTheExportsOfStoredTextDecode()
    {
        $raw = array('admin/debug-log/index.php', 'admin/dw/list-accounts.php', 'admin/dw/list-zones.php', 'history/index.php',
            'queue/ssl/index.php', 'reporting/dw/potential-problems.php', 'reporting/renewal-calendar.php', 'watch/index.php');
        foreach ($raw as $page) {
            $this->assertStringNotContainsString('decodesStoredText()', file_get_contents(DIR_ROOT . '/' . $page), $page);
        }
        foreach (array('domains/index.php', 'ssl/index.php', 'hosting/index.php', 'assets/registrar-fees.php', 'reporting/costs.php',
            '_includes/layout/cost-report.inc.php', 'segments/index.php', 'admin/users/index.php', 'queue/index.php', 'admin/dw/servers.php') as $page) {
            $this->assertMatchesRegularExpression('/\$export = new DomainMOD\\\\Export\(\);\n\s*\/\/[^\n]*\n\s*\$export->decodesStoredText\(\);/', file_get_contents(DIR_ROOT . '/' . $page), $page);
        }
        foreach (array('admin/dw/list-accounts.php', 'admin/dw/list-zones.php') as $page) {
            $source = file_get_contents(DIR_ROOT . '/' . $page);
            $this->assertMatchesRegularExpression('/DomainMOD\\\\Export::decodeCell\(\$\w+->dw_server_name\),\s+DomainMOD\\\\Export::decodeCell\(\$\w+->dw_server_host\),/', $source, $page);
        }
        // The lists' Table Search is what was typed, and the custom field filters are described in plain text
        // (CustomFieldFilter::describe()), not stored text, so they're marked as decoded
        foreach (array('domains/index.php', 'ssl/index.php', 'hosting/index.php') as $page) {
            $source = file_get_contents(DIR_ROOT . '/' . $page);
            $this->assertStringContainsString('DomainMOD\\Export::decoded($export->protectFormula($table_search_for))', $source, $page);
            $this->assertStringContainsString('DomainMOD\\Export::decoded($export->protectFormula($cf_described[\'name\'] . \':\'))', $source, $page);
            $this->assertStringContainsString('DomainMOD\\Export::decoded($export->protectFormula($cf_described[\'label\']))', $source, $page);
        }
    }

    public function testTextWithoutEscapesIsUnchanged()
    {
        $this->assertSame("R&D,\"Backup & Restore\"\n", $this->written(array('R&D', 'Backup & Restore')));
    }

} //@formatter:on
