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

    // From 5.01.0 the template has the fifteen domain investing columns after the 64, and a file of either width passes
    public function testBothWidthsPass()
    {
        $this->assertSame(79, Csv::WIDE_COLUMNS);
        $this->assertCount(Csv::WIDE_COLUMNS - Csv::COLUMNS, Csv::INVESTING_COLUMNS);
        $this->assertSame(array(true, array(), 0), $this->checked(self::row() . "\n" . self::row(Csv::WIDE_COLUMNS) . "\n"));
        $this->assertSame(array(false, array(2), 1), $this->checked(self::row() . "\n" . self::row(70) . "\n"));
        $sample = file(dirname(__DIR__, 2) . '/import-template-sample.csv');
        foreach ($sample as $line) $this->assertCount(Csv::WIDE_COLUMNS, str_getcsv($line, ',', '"', ''));
    }

    // An importer with a database answering $answers (a domain whose status is $active), today 2026-12-06, and the
    // fifteen columns from $columns
    private function investing($active, array $columns, array $marketplaces = array('sedo' => 3), array $rates = array(),
                                $status_columns = false)
    {
        $pdo = new class(array('SELECT active' => array(array(array('active' => $active))),
            'FROM currencies' => function ($sql, $params) {
                // the Change History's codes, or one currency by its code
                if (strpos($sql, 'SELECT id, currency') !== false) return array(array('id' => 1, 'currency' => 'USD'), array('id' => 2, 'currency' => 'EUR'));
                return array(array('id' => array('USD' => 1, 'EUR' => 2)[$params['currency'] ?? ''] ?? 0));
            },
            'SELECT db_version' => array(array(array('db_version' => '4.0'))))) extends RecordingPdo {
            public function lastInsertId(?string $name = null): string|false
            {
                return '42';
            }
        };
        $time = $this->createStub(\DomainMOD\Time::class);
        $time->method('userToday')->willReturn('2026-12-06');
        $time->method('stamp')->willReturn('2026-12-06 10:00:00');
        $csv = Instance::withoutConstructor(Csv::class, array('deeb' => (object) array('cnxx' => $pdo), 'time' => $time));
        $values = array_merge(array_fill_keys(Csv::INVESTING_COLUMNS, ''), $columns);
        // With $status_columns, the database answers as one from 5.01.0, with the domain status columns (only for this call)
        $cache = new \ReflectionProperty(\DomainMOD\DomainLedger::class, 'status_available');
        if ($status_columns) $cache->setValue(null, array(spl_object_id($pdo) => true) + $cache->getValue());
        try {
            $csv->importInvesting($this->createStub(\DomainMOD\ChangeHistoryOperation::class), 9, 'example.com',
                array_values($values), 'USD', 7, array(1, 'USD'), $rates, $marketplaces);
        } finally {
            $saved = $cache->getValue();
            unset($saved[spl_object_id($pdo)]);
            $cache->setValue(null, $saved);
        }
        return array($pdo, $csv->investing_notes);
    }

    // A row's Purchase and Sale are booked as imported entries, with the Sale linked to the Purchase, and a listing on an
    // unknown marketplace is skipped with a note
    // While Profit and Loss needs repair, a wide row's filled-in investing columns are reported for its domain rather
    // than dropped without a word (a row with them all blank says nothing)
    public function testInvestingColumnsThatCantBeSavedAreReported()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Csv.php');
        $this->assertMatchesRegularExpression('/\\} elseif \(\$added !== false && count\(\$row\) === self::WIDE_COLUMNS\s+&& implode\(\'\', array_map\(\'trim\', array_slice\(\$row, self::COLUMNS\)\)\) !== \'\'\) \{[^}]+\$this->investingNote\(\$domain, \$investing_table\s+\? _\("Its for-sale, Purchase, and Sale columns weren\'t imported, because the marketplace or Profit and Loss tables need repair\."\)\s+: _\("Its for-sale, Purchase, and Sale columns weren\'t imported, because the database needs to be upgraded first\."\)\);/', $source);
        // (which of the two is worked out before the import's transaction)
        $this->assertLessThan(strpos($source, '$this->deeb->cnxx->beginTransaction()'), strpos($source, "\$investing_table = !\$investing && version_compare("));
        $this->assertStringContainsString("FROM settings\")->fetchColumn(), DomainInvesting::AVAILABLE_FROM, '>=');", $source);
    }

    public function testAWideRowsPurchaseAndSale()
    {
        list($pdo, $notes) = $this->investing(1, array('for_sale' => 'yes', 'asking_price' => '500', 'listed_on' => 'Sedo|Nowhere',
            'purchase_price' => '100', 'acquisition_method' => 'aftermarket', 'purchase_date' => '2026-01-01', 'sale_price' => '300',
            'sale_currency' => 'USD', 'sale_date' => '2026-06-01'));
        $inserts = $pdo->statementsWith('INSERT INTO domain_transactions');
        $this->assertCount(2, $inserts);
        $this->assertSame(array(1, '2026-01-01', '100.00', 2, 3), array($inserts[0]['params']['type'], $inserts[0]['params']['transaction_date'],
            $inserts[0]['params']['amount'], $inserts[0]['params']['method'], $inserts[0]['params']['source']));
        $this->assertSame(array(5, '300.00', 42), array($inserts[1]['params']['type'], $inserts[1]['params']['amount'], $inserts[1]['params']['period_id']));
        $this->assertCount(1, $pdo->statementsWith('INSERT INTO domain_listings'));
        $this->assertSame(array(array('example.com', "The marketplace Nowhere wasn't found, so that listing was skipped.")), $notes);
        // a held domain's closing date isn't touched
        $this->assertCount(0, $pdo->statementsWith('SET status_date'));
    }

    // A Minimum Offer above the Asking Price is refused, as the domain forms refuse it, and an equal one is kept
    public function testForSalePricesKeepTheFormsOrder()
    {
        list($pdo, $notes) = $this->investing(1, array('for_sale' => 'yes', 'asking_price' => '500', 'min_offer' => '750',
            'sale_listing_currency' => 'USD'));
        $update = $pdo->statementsWith('asking_price = :asking_price');
        $this->assertSame(array('0.00', '0.00'), array($update[0]['params']['asking_price'], $update[0]['params']['min_offer']));
        $this->assertSame(array(array('example.com', "Its Minimum Offer was more than its Asking Price, so its prices weren't saved.")), $notes);
        list($pdo, $notes) = $this->investing(1, array('for_sale' => 'yes', 'asking_price' => '500', 'min_offer' => '500',
            'sale_listing_currency' => 'USD'));
        $update = $pdo->statementsWith('asking_price = :asking_price');
        $this->assertSame(array('500.00', '500.00'), array($update[0]['params']['asking_price'], $update[0]['params']['min_offer']));
        $this->assertSame(array(), $notes);
    }

    // A blank sale_date is today, and an invalid one skips the Sale (the Purchase is still imported)
    public function testTheSaleDate()
    {
        list($pdo) = $this->investing(1, array('sale_price' => '300'));
        $this->assertSame('2026-12-06', $pdo->statementsWith('INSERT INTO domain_transactions')[0]['params']['transaction_date']);
        list($pdo, $notes) = $this->investing(1, array('purchase_price' => '100', 'acquisition_method' => 'hand', 'purchase_years' => '2',
            'sale_price' => '300', 'sale_date' => '2026-13-01'));
        $inserts = $pdo->statementsWith('INSERT INTO domain_transactions');
        $this->assertCount(1, $inserts);
        $this->assertSame(array(1, 2, 0), array($inserts[0]['params']['type'], $inserts[0]['params']['years'], $inserts[0]['params']['marketplace_id']));
        $this->assertStringStartsWith('Its sale was skipped', $notes[0][1]);
        // and a Sale dated before the Purchase is skipped too
        list($pdo, $notes) = $this->investing(1, array('purchase_price' => '100', 'purchase_date' => '2026-05-01', 'sale_price' => '300',
            'sale_date' => '2026-04-01'));
        $this->assertCount(1, $pdo->statementsWith('INSERT INTO domain_transactions'));
        $this->assertStringContainsString("before the domain's purchase", $notes[0][1]);
    }

    // A domain imported as Sold is never for sale, and its Sale sets its closing date while the status columns are there
    public function testASoldRowsSale()
    {
        list($pdo) = $this->investing(10, array('for_sale' => 'yes', 'sale_price' => '300', 'sale_date' => '2026-06-01'));
        $this->assertSame(0, $pdo->statementsWith('SET for_sale = :for_sale')[0]['params']['for_sale'] ?? 0);
        // (without the status columns, before the 5.01.0 update, nothing is set)
        $this->assertCount(0, $pdo->statementsWith('SET status_date'));
        // with them, the closing date is the Sale's date, not the import's
        list($pdo) = $this->investing(10, array('sale_price' => '300', 'sale_date' => '2026-06-01'), array(), array(), true);
        $set = $pdo->statementsWith('SET status_date');
        $this->assertCount(1, $set);
        $this->assertSame(array('2026-06-01', 9), array($set[0]['params']['status_date'], $set[0]['params']['domain_id']));
        // and a domain imported as Active keeps it unset, as one with no Sale does
        list($pdo) = $this->investing(1, array('sale_price' => '300', 'sale_date' => '2026-06-01'), array(), array(), true);
        $this->assertCount(0, $pdo->statementsWith('SET status_date'));
        list($pdo) = $this->investing(10, array('purchase_price' => '100'), array(), array(), true);
        $this->assertCount(0, $pdo->statementsWith('SET status_date'));
    }

    // A currency that isn't found, a missing rate, and an unknown method each skip their part with a note
    public function testSkippedParts()
    {
        list($pdo, $notes) = $this->investing(1, array('purchase_price' => '100', 'purchase_currency' => 'XXX', 'sale_price' => '5',
            'sale_currency' => 'EUR'), array(), array('EUR' => null));
        $this->assertCount(0, $pdo->statementsWith('INSERT INTO domain_transactions'));
        $this->assertSame(array("Its purchase was skipped: Its currency wasn't found.",
            'Its sale was skipped: No conversion rate into USD could be found.'), array_column($notes, 1));
        list($pdo, $notes) = $this->investing(1, array('purchase_price' => '100', 'acquisition_method' => 'gift'));
        $this->assertCount(0, $pdo->statementsWith('INSERT INTO domain_transactions'));
        $this->assertStringContainsString('hand, aftermarket, auction, backorder, or other', $notes[0][1]);
    }


    // The rate lookups before the import: a blank currency falls back to the row's fee currency, and a blank fee currency
    // to USD (as DomainAdd does), and only codes of currencies DomainMOD has are looked up
    public function testInvestingRatesLookUpOnlyKnownCurrencies(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'csv');
        $this->files[] = $file;
        $row = function ($fee_currency, $purchase_price, $purchase_currency) {
            $row = array_fill(0, Csv::WIDE_COLUMNS, '');
            $row[11] = $fee_currency;
            $investing = array_fill_keys(Csv::INVESTING_COLUMNS, '');
            $investing['purchase_price'] = $purchase_price;
            $investing['purchase_currency'] = $purchase_currency;
            return array_merge(array_slice($row, 0, Csv::COLUMNS), array_values($investing));
        };
        $handle = fopen($file, 'w');
        foreach (array(array_fill(0, Csv::WIDE_COLUMNS, 'header'), $row('', '10.00', ''), $row('usd', '10.00', 'ZZZ'),
                     $row('', '10.00', 'http://example.com/'), $row('', '', 'QQQ')) as $line) {
            fputcsv($handle, $line, ',', '"', '');
        }
        fclose($handle);
        $pdo = new RecordingPdo(array('SELECT currency' => array(array(array('currency' => 'USD'), array('currency' => 'EUR')))));
        $csv = Instance::withoutConstructor(Csv::class, array('deeb' => (object) array('cnxx' => $pdo)));
        $this->assertSame(array('USD' => '1'), $csv->investingRates($file, 'USD'));
        $this->assertSame('USD', Csv::feeCurrencyCode(' '));
        $this->assertSame('EUR', Csv::feeCurrencyCode(' eur '));
    }
} //@formatter:on
