<?php
/**
 * /tests/Unit/CsvTest.php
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

use DomainMOD\Assets;
use DomainMOD\Csv;
use DomainMOD\DomainAdd;
use DomainMOD\Export;
use DomainMOD\Sanitize;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Unsanitize;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * Csv::checkColumns(), the CSV Importer's check that every row has the template's columns, and Csv::storedText(), how
 * it stores a domain's Function and Notes and the assets' text columns. The files are written here rather than kept as
 * fixtures, so git's line ending rules can't change them.
 */
class CsvTest extends TestCase
{
    private $files = array();

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) unlink($file);
        }
    }

    private function csvFile($contents)
    {
        $file = tempnam(sys_get_temp_dir(), 'domainmod-csv-');
        file_put_contents($file, $contents);
        $this->files[] = $file;
        return $file;
    }

    private static function row($columns = Csv::COLUMNS, $value = 'x')
    {
        return implode(',', array_fill(0, $columns, $value));
    }

    private function checked($contents)
    {
        $csv = Instance::withoutConstructor(Csv::class);
        $valid = $csv->checkColumns($this->csvFile($contents));
        return array($valid, $csv->invalid_rows, $csv->invalid_row_count);
    }

    public function testTheTemplateHas64Columns()
    {
        $this->assertSame(64, Csv::COLUMNS);
    }

    public static function lineEndings()
    {
        return array('LF' => array("\n"), 'CRLF' => array("\r\n"));
    }

    #[DataProvider('lineEndings')]
    public function testAFileWithEveryRowRightPasses($eol)
    {
        $this->assertSame(array(true, array(), 0), $this->checked(self::row() . $eol . self::row() . $eol));
    }

    #[DataProvider('lineEndings')]
    public function testBlankLinesAreSkippedButStillCounted($eol)
    {
        // Rows are counted like a spreadsheet's, so the short row after two blank lines is row 4
        $contents = self::row() . $eol . $eol . $eol . 'a,b' . $eol . self::row() . $eol;

        $this->assertSame(array(false, array(4), 1), $this->checked($contents));
    }

    #[DataProvider('lineEndings')]
    public function testAShortAndALongRowAreBothBad($eol)
    {
        $contents = self::row() . $eol . self::row(63) . $eol . self::row(65) . $eol . self::row();

        $this->assertSame(array(false, array(2, 3), 2), $this->checked($contents));
    }

    public function testCountsEveryBadRowButKeepsTheFirstTen()
    {
        $lines = array(self::row());
        for ($i = 0; $i < 12; $i++) {
            $lines[] = 'short,row';
            $lines[] = self::row();
        }

        $this->assertSame(array(false, array(2, 4, 6, 8, 10, 12, 14, 16, 18, 20), 12),
            $this->checked(implode("\n", $lines) . "\n"));
    }

    public function testACarriageReturnOnlyFileIsOneLongRow()
    {
        // PHP splits lines on a lone carriage return only with the auto_detect_line_endings setting, which is off by
        // default (and deprecated since PHP 8.1), so a file saved with old Mac line endings reads as a single row with
        // too many columns, and nothing is imported
        if (ini_get('auto_detect_line_endings')) {
            $this->markTestSkipped('This PHP has auto_detect_line_endings on, so lone carriage returns split lines');
        }
        $contents = self::row() . "\r" . self::row() . "\r" . self::row() . "\r";

        $this->assertSame(array(false, array(1), 1), $this->checked($contents));
    }

    public function testQuotedValuesKeepTheirCommasAndLineBreaks()
    {
        $values = array_fill(0, Csv::COLUMNS, 'x');
        $values[0] = '"a, b"';
        $values[12] = "\"first line\nsecond line\"";
        $values[13] = '"say ""hi"""';

        $this->assertSame(array(true, array(), 0), $this->checked(implode(',', $values) . "\n"));
    }

    public function testABackslashBeforeAQuoteDoesNotSwallowTheNextRow()
    {
        // With the empty escape character, a value ending in a backslash ends where its quote does (0ee0eb86)
        $values = array_fill(0, Csv::COLUMNS, 'x');
        $values[12] = '"C:\\folder\\"';
        $row = implode(',', $values);

        $this->assertSame(array(true, array(), 0), $this->checked($row . "\n" . self::row() . "\n"));
        // and the next row is still read and checked: a short one is reported as row 2
        $this->assertSame(array(false, array(2), 1), $this->checked($row . "\n" . self::row(3) . "\n"));
    }

    public function testRunningItAgainStartsFromNothing()
    {
        $csv = Instance::withoutConstructor(Csv::class);

        $this->assertFalse($csv->checkColumns($this->csvFile("a,b\n")));
        $this->assertTrue($csv->checkColumns($this->csvFile(self::row() . "\n")));
        $this->assertSame(array(), $csv->invalid_rows);
        $this->assertSame(0, $csv->invalid_row_count);
    }

    /*
     * The importer stored a domain's Function and Notes as they came, while the add and edit forms store them
     * HTML-escaped, so a file's "R&amp;D" listed and exported as "R&D". They're escaped on import now, as the forms do.
     */
    public function testFunctionAndNotesAreStoredAsTheFormsStoreThem()
    {
        $csv = Instance::withoutConstructor(Csv::class);
        $typed = 'R&amp;D <"Lab"> O\'Brien';
        $this->assertSame((new Sanitize())->text($typed), $csv->storedText($typed));
        $this->assertSame('R&amp;amp;D', $csv->storedText('R&amp;D'));
        // A byte that isn't UTF-8 (Windows-1252's é) is replaced, not the whole field emptied
        $this->assertSame("caf\u{FFFD} renewal", $csv->storedText("caf\xE9 renewal"));
        $this->assertSame('', (new Sanitize())->text("caf\xE9 renewal"));

        // Read back as the file had them: the list and the edit form decode them, and so do exports
        $this->assertSame($typed, (new Unsanitize())->text($csv->storedText($typed)));
        $file = fopen('php://memory', 'w+');
        $export = new Export();
        $export->decodesStoredText();
        $export->writeRow($file, array($csv->storedText('R&amp;D')));
        rewind($file);
        $this->assertSame("R&amp;D\n", stream_get_contents($file));
        fclose($file);

        // parse() reads column 2 (Function) and column 12 (Notes) through it
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Csv.php');
        $this->assertStringContainsString('$function = $this->storedText($row[2]);', $source);
        $this->assertStringContainsString('$domain_notes = $this->storedText($row[12]);', $source);
    }

    /*
     * The importer stored the category, registrar, owner, account, IP address, and DNS profile columns as they came,
     * while their asset forms store them HTML-escaped, so a file's "R&D" category didn't match the "R&amp;D" the
     * Categories form saved, and a second "R&D" category was added. They're escaped on import now, and matched by
     * that stored value.
     */
    public static function assetTextColumns()
    {
        $columns = array(13 => 'category', 14 => 'stakeholder', 15 => 'category_notes', 19 => 'registrar',
            20 => 'registrar_url', 21 => 'registrar_notes', 22 => 'registrar_account_owner',
            23 => 'registrar_account_owner_notes', 24 => 'registrar_account_email_address', 25 => 'registrar_username',
            29 => 'registrar_reseller_id', 30 => 'registrar_account_notes', 31 => 'api_app_name',
            34 => 'api_ip_address_name', 35 => 'api_ip_address', 36 => 'api_ip_address_rdns',
            37 => 'api_ip_address_notes', 38 => 'domain_ip_address_name', 39 => 'domain_ip_address',
            40 => 'domain_ip_address_rdns', 41 => 'domain_ip_address_notes', 42 => 'dns_server_name',
            53 => 'dns_notes');
        for ($i = 1; $i <= 10; $i++) {
            $columns[42 + $i] = 'dns_server_' . $i;
            $columns[53 + $i] = 'dns_ip_' . $i;
        }
        $cases = array();
        foreach ($columns as $column => $variable) $cases[$variable] = array($column, $variable);
        return $cases;
    }

    #[DataProvider('assetTextColumns')]
    public function testAssetTextColumnsAreStoredAsTheirFormsStoreThem($column, $variable)
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Csv.php');
        $this->assertStringContainsString('$' . $variable . ' = $this->storedText($row[' . $column . ']);', $source);
        // and that variable, not the file's column, is what's passed on
        $start = strpos($source, '$added = $this->domainadd->addDomainFull(');
        $call = substr($source, $start, strpos($source, ');', $start) - $start);
        $this->assertStringNotContainsString('$row[', $call);
        $this->assertMatchesRegularExpression('/\$' . $variable . '\b/', $call);
    }

    /*
     * The credentials are HTML-escaped as the Add and Edit Registrar Account forms store them (5.01.0 small fixes), since
     * the registrar API code decodes them when it uses them: stored as they came, a password with "&amp;" in it reached
     * the registrar as "&". checkCredentials() still reads the file as it is.
     */
    public function testCredentialColumnsAreStoredAsTheFormsStoreThem()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Csv.php');
        foreach (array(26 => 'registrar_password', 27 => 'registrar_account_id', 32 => 'api_key',
                     33 => 'api_secret') as $column => $variable) {
            $this->assertContains($column, Csv::CREDENTIAL_COLUMNS);
            $this->assertStringContainsString('$' . $variable . ' = $this->storedCredential($row[' . $column . ']);', $source);
            $this->assertStringNotContainsString('$' . $variable . ' = $row[' . $column . '];', $source);
        }

        // What the API code reads back is what the file had, and what's stored is what a form stores for it
        $csv = Instance::withoutConstructor(Csv::class);
        foreach (array('p&amp;ss', 'a<b>"c\'d&e', 'plain-Key_123', 'pässwörd&€') as $credential) {
            $this->assertSame((new Sanitize())->text($credential), $csv->storedCredential($credential), $credential);
            $this->assertSame($credential, (new Unsanitize())->text($csv->storedCredential($credential)), $credential);
        }

        // A byte that isn't UTF-8 (a file saved as Windows-1252) is kept, rather than replaced or emptying the field
        $windows_1252 = "caf\xE9&1";
        $this->assertSame("caf\xE9&amp;1", $csv->storedCredential($windows_1252));
        $this->assertSame($windows_1252, (new Unsanitize())->text($csv->storedCredential($windows_1252)));
    }

    // A file's "R&D" is looked up as the "R&amp;D" the Categories form stored, so the existing category is found
    public function testAnEscapedNameMatchesTheCategoryTheFormSaved()
    {
        $csv = Instance::withoutConstructor(Csv::class);
        $form_saved = (new Sanitize())->text('R&D');
        $pdo = new RecordingPdo(array('FROM categories' => function ($sql, $params) use ($form_saved) {
            return $params['category_name'] === $form_saved ? array(array('id' => 7)) : array();
        }));
        $assets = Instance::withoutConstructor(Assets::class);
        $assets->deeb = (object) array('cnxx' => $pdo);

        $this->assertTrue($assets->checkForCatByName($csv->storedText('R&D')));
        $this->assertFalse($assets->checkForCatByName('R&D'));
    }

    /*
     * Earlier imports stored these columns as they came, so an asset one of them added is still matched by its
     * unescaped name ("R&D"), once no asset has the escaped one, rather than being added again. The escaped name wins
     * when both exist.
     */
    public function testAnEarlierImportsUnescapedNameIsStillMatched()
    {
        $csv = Instance::withoutConstructor(Csv::class);
        $add = Instance::withoutConstructor(DomainAdd::class);
        $escaped = $csv->storedText('R&D');

        $earlier_import = function ($name) { return $name === 'R&D'; };
        $this->assertSame('R&D', $add->storedMatch($escaped, $earlier_import));

        $both = function ($name) { return $name === 'R&D' || $name === 'R&amp;D'; };
        $this->assertSame($escaped, $add->storedMatch($escaped, $both));

        $none = function ($name) { return false; };
        $this->assertFalse($add->storedMatch($escaped, $none));

        // A file's literal "R&amp;D" isn't matched unescaped, as that would find the "R&amp;D" a form stored for "R&D"
        $form_saved = function ($name) { return $name === 'R&amp;D'; };
        $this->assertFalse($add->storedMatch($csv->storedText('R&amp;D'), $form_saved));
        $this->assertSame('R&amp;D', $add->storedMatch($csv->storedText('R&D'), $form_saved));

        // A name with nothing escaped is looked up once
        $lookups = array();
        $count = function ($name) use (&$lookups) { $lookups[] = $name; return false; };
        $this->assertFalse($add->storedMatch('Example Registrar', $count));
        $this->assertSame(array('Example Registrar'), $lookups);
    }

    // Each named asset DomainAdd::addDomainFull() looks up goes through storedMatch(), and the match it finds is used
    public function testTheImportersAssetLookupsUseStoredMatch()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/DomainAdd.php');
        // Each lookup: the value looked up, the closure and its check, and the line that uses the match
        $lookups = array(
            array('$category', 'function ($name) {', 'checkForCatByName($name)', '$cat_id = $this->assets->getCatId($found);'),
            array('$domain_ip_address', 'function ($ip_address) {', 'checkForIpAddress($ip_address)',
                '$domain_ip_id = $this->assets->getIpAddressId($found);'),
            array('$registrar', 'function ($name) {', 'checkForRegistrarByName($name)',
                '$registrar_id = $this->assets->getRegistrarId($found);'),
            array('$registrar_account_owner', 'function ($name) {', 'checkForOwner($name)',
                '$registrar_account_owner_id = $this->assets->getOwnerId($found);'),
            array('$api_ip_address', 'function ($ip_address) {', 'checkForIpAddress($ip_address)',
                '$api_ip_id = $this->assets->getIpAddressId($found);'),
            array('$registrar_account_username', 'function ($username) use ($registrar_id) {',
                'checkForRegistrarAccount($registrar_id, $username)',
                '$account_id = $this->assets->getRegistrarAccountId($registrar_id, $found);'),
        );
        foreach ($lookups as $lookup) {
            list($value, $closure, $check, $use) = $lookup;
            $this->assertMatchesRegularExpression('/\$found = \$this->storedMatch\(' . preg_quote($value, '/') . ', ' . preg_quote($closure, '/') .
                '\s*return \$this->assets->' . preg_quote($check, '/') . ';\s*\}\);\s*if \(\$found !== false\) \{\s*\/\/[^\n]*\n\s*' .
                preg_quote($use, '/') . '/', $source, $value);
        }
        // Only the DNS profile and the fee are still checked directly, since they're matched by their servers, or by
        // the registrar and TLD, rather than by a name
        preg_match_all('/\$result = \$this->assets->(checkFor\w+)\(/', $source, $direct);
        $this->assertSame(array('checkForDnsProfile', 'checkForFee'), $direct[1]);
    }

} //@formatter:on
