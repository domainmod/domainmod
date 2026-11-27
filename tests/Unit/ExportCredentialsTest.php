<?php
/**
 * /tests/Unit/ExportCredentialsTest.php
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
 * No CSV export writes out a saved credential (Greg's choice, 2026-11-26). The Data Warehouse servers export used to
 * write each server's saved API token and remote access key/hash. Every page that opens an export (as a file or a
 * stream) is checked, and so is every class with an export function, since those classes build the streamed exports'
 * rows. Neither may name a credential column, apart from a test of whether one is saved, or select every column of a
 * table that might hold one.
 */
class ExportCredentialsTest extends TestCase
{
    const CREDENTIAL_COLUMNS = array('api_key', 'api_secret', 'api_token', 'code_hash', 'hash', 'password', 'smtp_password',
        'token_hash', 'two_factor_secret');

    // The tables that hold those columns (and registrar_accounts.account_id holds an OVH account's consumer key)
    const CREDENTIAL_TABLES = array('dw_servers', 'registrar_accounts', 'settings', 'ssl_accounts', 'user_recovery_codes',
        'user_remembered_devices', 'users');

    // Pages and classes the scans must find, so neither can quietly skip them
    const KNOWN_EXPORT_PAGES = array('/admin/dw/servers.php', '/domains/index.php', '/domains/results.php',
        '/history/index.php', '/hosting/index.php', '/ssl/index.php', '/watch/index.php');
    const KNOWN_EXPORT_CLASSES = array('ChangeHistoryList.php', 'DomainList.php', 'WatchList.php');

    public function testNoExportPageReadsASavedCredential()
    {
        $root = dirname(__DIR__, 2);
        $found = array();
        $pages = array();
        $skip = array('.data', '.git', 'locales', 'node_modules', 'temp', 'tests', 'theme', 'vendor');
        // Local scratch files for trying out classes by hand, which git ignores (as in SecurityPageTest)
        $skip_files = array('/modules/test.php', '/test.php');
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            function ($file, $key, $iterator) use ($skip) {
                return !($iterator->hasChildren() && in_array($file->getFilename(), $skip, true));
            }));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') continue;
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
            if (in_array($path, $skip_files, true)) continue;
            list($code, $strings) = self::parse(file_get_contents($file->getPathname()));
            if (!preg_match('/->\s*(openFile|openStream)\s*\(/i', $code)) continue;
            $pages[] = $path;
            foreach (self::credentialReads($code, $strings) as $read) $found[] = $path . ' ' . $read;
        }
        $this->assertSame(array(), $found);
        $this->assertSame(array(), array_values(array_diff(self::KNOWN_EXPORT_PAGES, $pages)));
        $this->assertGreaterThan(40, count($pages));
    }

    public function testNoExportClassReadsASavedCredential()
    {
        $found = array();
        $classes = array();
        foreach (glob(dirname(__DIR__, 2) . '/classes/DomainMOD/*.php') as $file) {
            list($code, $strings) = self::parse(file_get_contents($file));
            if (!preg_match('/\bfunction\s+export\w*\s*\(/i', $code)) continue;
            $classes[] = basename($file);
            foreach (self::credentialReads($code, $strings) as $read) $found[] = basename($file) . ' ' . $read;
        }
        $this->assertSame(array(), $found);
        $this->assertSame(array(), array_values(array_diff(self::KNOWN_EXPORT_CLASSES, $classes)));
    }

    public function testTheDataWarehouseServersPageNoLongerReadsTheTokenOrKey()
    {
        list($code) = self::parse(file_get_contents(dirname(__DIR__, 2) . '/admin/dw/servers.php'));
        $this->assertSame(1, preg_match('/\bSELECT\b(.*?)\bFROM\s+`?dw_servers`?\b/is', $code, $match));
        $this->assertDoesNotMatchRegularExpression('/\*|\b(api_token|hash)\b/i', $match[1]);
        $this->assertStringNotContainsString("_('API Token')", $code);
        $this->assertStringNotContainsString("_('Hash')", $code);
    }

    // The source without its comments, and its string literals, through PHP's own tokenizer, so a comment can't hide
    // or fake a match and each query is read on its own
    private static function parse($source)
    {
        $code = '';
        $strings = array();
        // Inside a heredoc or a nowdoc, which decode their text differently from a double-quoted string
        $doc = '';
        foreach (token_get_all($source) as $token) {
            // A comment becomes blanks of the same length, keeping its line breaks, so the tokens around it stay apart
            if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true)) {
                $code .= preg_replace('/[^\n]/', ' ', $token[1]);
                continue;
            }
            if (is_array($token) && $token[0] === T_START_HEREDOC) $doc = strpos($token[1], "'") === false ? 'heredoc' : 'nowdoc';
            if (is_array($token) && $token[0] === T_END_HEREDOC) $doc = '';
            // A string's value as PHP reads it, without its quotes (see decodeDoubleQuoted())
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                // Without a binary string's b prefix, such as b"..."
                $literal = ltrim($token[1], 'bB');
                $strings[] = $literal[0] === "'"
                    ? preg_replace('/\\\\([\'\\\\])/', '$1', substr($literal, 1, -1))
                    : self::decodeDoubleQuoted(substr($literal, 1, -1), true);
            } elseif (is_array($token) && $token[0] === T_ENCAPSED_AND_WHITESPACE) {
                $strings[] = $doc === 'nowdoc' ? $token[1] : self::decodeDoubleQuoted($token[1], $doc === '');
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        return array($code, $strings);
    }

    // Each saved credential the code could read: a credential column named anywhere (in any case inside a query), apart
    // from PHP's hash() and tests of whether one is saved, such as "u.two_factor_secret != '' AS two_factor_on", and
    // what each query's select lists read (see queryReads())
    private static function credentialReads($code, $strings)
    {
        $columns = '/\b(' . implode('|', self::CREDENTIAL_COLUMNS) . ')\b(?!\s*\()(?!\s*(?:!=|<>)\s*\'\')(?!\s+IS\s+(?:NOT\s+)?NULL)/';
        preg_match_all($columns, $code, $matches);
        $found = $matches[1];
        foreach ($strings as $string) {
            if (!preg_match('/\bSELECT\b/i', $string)) continue;
            preg_match_all($columns . 'i', $string, $matches);
            foreach ($matches[1] as $column) $found[] = strtolower($column);
            foreach (self::queries(self::blankValues($string)) as $query) {
                foreach (self::queryReads(self::blankSubqueries($query[0]), self::blankSubqueries($query[1])) as $read) {
                    $found[] = $read;
                }
            }
        }
        return array_values(array_unique($found));
    }

    // A double-quoted string's or a heredoc's text as PHP reads it: \n, \r, \t, \v, \e, \f, \\, \$, octal, hex, and \u{}
    // escapes are decoded, and so is \" in a double-quoted string (a heredoc keeps it). Any other backslash is kept as
    // written, as PHP keeps it, such as a \' that MySQL then reads as an escaped apostrophe inside a value.
    private static function decodeDoubleQuoted($text, $double_quoted)
    {
        $simple = array('n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'e' => "\e", 'f' => "\f", '\\' => '\\', '$' => '$',
            '"' => '"');
        $characters = $double_quoted ? 'nrtvef\\\\$"' : 'nrtvef\\\\$';
        return preg_replace_callback('/\\\\(?:([' . $characters . '])|([0-7]{1,3})|[xX]([0-9A-Fa-f]{1,2})|u\{([0-9A-Fa-f]+)\})/',
            function ($match) use ($simple) {
                if (($match[1] ?? '') !== '') return $simple[$match[1]];
                if (($match[2] ?? '') !== '') return chr(octdec($match[2]) & 255);
                if (($match[3] ?? '') !== '') return chr(hexdec($match[3]));
                return mb_chr(hexdec($match[4]), 'UTF-8');
            }, $text);
    }

    // The SQL with its quoted values blanked, keeping every offset, so a parenthesis or a keyword inside a value can't
    // change how a query reads
    private static function blankValues($sql)
    {
        return preg_replace_callback('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', function ($match) {
            return $match[0][0] . str_repeat(' ', strlen($match[0]) - 2) . substr($match[0], -1);
        }, $sql);
    }

    // The text with each subquery (a parenthesised SELECT) replaced by a 0 and blanks, keeping every offset, so a
    // subquery's tables and columns aren't read as its outer query's, and an operator between two stays an operator.
    // queries() reads each subquery on its own.
    private static function blankSubqueries($text)
    {
        $length = strlen($text);
        for ($start = 0; $start < $length; $start++) {
            if (!preg_match('/\G\(\s*SELECT\b/i', $text, $match, 0, $start)) continue;
            $depth = 0;
            for ($end = $start; $end < $length - 1; $end++) {
                if ($text[$end] === '(') $depth++;
                if ($text[$end] === ')' && --$depth === 0) break;
            }
            $text = substr_replace($text, '0' . str_repeat(' ', $end - $start), $start, $end - $start + 1);
            $start = $end;
        }
        return $text;
    }

    // Each query in one SQL string, as its select list and FROM clause. SELECT, its FROM, and the clause that ends it
    // (WHERE, GROUP BY, ORDER BY, LIMIT, HAVING, UNION, or a closing parenthesis) are matched at the same depth of
    // parentheses, so a subquery in a select list or a FROM clause doesn't cut its outer query short
    private static function queries($sql)
    {
        // Keywords and parentheses count only outside backtick-quoted names, such as an alias named `limit`
        $scan = preg_replace_callback('/`[^`]*`/', function ($match) {
            return '`' . str_repeat(' ', strlen($match[0]) - 2) . '`';
        }, $sql);
        preg_match_all('/\bSELECT\b|\bFROM\b|\b(?:WHERE|GROUP\s+BY|ORDER\s+BY|LIMIT|HAVING|UNION)\b|[()]/i', $scan, $tokens,
            PREG_OFFSET_CAPTURE);
        $queries = array();
        $open = array();
        $depth = 0;
        foreach ($tokens[0] as $token) {
            list($text, $offset) = $token;
            $word = strtoupper(preg_replace('/\s+/', ' ', $text));
            if ($word === '(') {
                $depth++;
            } elseif ($word === ')') {
                if (isset($open[$depth])) $queries[] = self::query($sql, $open[$depth], $offset);
                unset($open[$depth]);
                $depth--;
            } elseif ($word === 'SELECT') {
                if (isset($open[$depth])) $queries[] = self::query($sql, $open[$depth], $offset);
                $open[$depth] = array('select' => $offset + 6, 'from' => null, 'end' => null);
            } elseif ($word === 'FROM') {
                if (isset($open[$depth]) && $open[$depth]['from'] === null) $open[$depth]['from'] = $offset;
            } elseif (isset($open[$depth]) && $open[$depth]['from'] !== null && $open[$depth]['end'] === null) {
                $open[$depth]['end'] = $offset;
            }
        }
        foreach ($open as $query) $queries[] = self::query($sql, $query, strlen($sql));
        return $queries;
    }

    // One query's select list and FROM clause, from the offsets queries() found
    private static function query($sql, $query, $end)
    {
        if ($query['from'] === null) return array(substr($sql, $query['select'], $end - $query['select']), '');
        $from_end = $query['end'] ?? $end;
        return array(substr($sql, $query['select'], $query['from'] - $query['select']),
            substr($sql, $query['from'] + 4, $from_end - $query['from'] - 4));
    }

    // What one select list reads from the tables after its FROM: * or alias.* over a table that holds credentials, and
    // registrar_accounts.account_id, which holds an OVH account's consumer key
    private static function queryReads($select, $from)
    {
        $found = array();
        // Each table in the FROM and JOIN clauses, by its name and its alias (MySQL's reserved join keywords are never one)
        $clause = $from;
        $keyword = '(?:CROSS|INNER|JOIN|LEFT|NATURAL|ON|OUTER|RIGHT|STRAIGHT_JOIN|USING)\b';
        preg_match_all('/(?:^|\bJOIN\b|\bSTRAIGHT_JOIN\b|,)\s*`?(\w+)`?(?:\s+(?:AS\s+)?(?!' . $keyword . ')`?(\w+)`?)?/i', $clause,
            $tables, PREG_SET_ORDER);
        $credential_names = array();
        $account_names = array();
        foreach ($tables as $table) {
            if (!in_array(strtolower($table[1]), self::CREDENTIAL_TABLES, true)) continue;
            $names = array_filter(array($table[1], $table[2] ?? ''), 'strlen');
            $credential_names = array_merge($credential_names, $names);
            if (strtolower($table[1]) === 'registrar_accounts') $account_names = array_merge($account_names, $names);
        }
        if ($credential_names === array()) return $found;
        // An output alias (AS name) names a result column, not a column read
        $select = preg_replace('/\bAS\s+`?\w+`?/i', '', $select);
        // A bare *, also after a modifier such as DISTINCT, and alias.*, also with spaces around the dot
        $columns_only = preg_replace('/^\s*(?:(?:ALL|DISTINCT|DISTINCTROW|HIGH_PRIORITY|STRAIGHT_JOIN|SQL_\w+)\s+)*/i', '', $select);
        if (preg_match('/(?:^|,)\s*\*\s*(?:,|$)/', trim($columns_only))) {
            $found[] = 'SELECT * FROM ' . implode(', ', $credential_names);
        }
        preg_match_all('/`?(\w+)`?\s*\.\s*\*/', $select, $wildcards);
        foreach ($wildcards[1] as $name) {
            if (in_array(strtolower($name), array_map('strtolower', $credential_names), true)) $found[] = $name . '.*';
        }
        if ($account_names !== array()) {
            // Unqualified, or qualified by registrar_accounts or its alias (a domain's account_id is its account's ID)
            preg_match_all('/(?:`?(\w+)`?\s*\.\s*)?`?\baccount_id\b`?/i', $select, $columns, PREG_SET_ORDER);
            foreach ($columns as $column) {
                if (($column[1] ?? '') === '' || in_array(strtolower($column[1]), array_map('strtolower', $account_names), true)) {
                    $found[] = 'registrar_accounts.account_id';
                }
            }
        }
        return $found;
    }

} //@formatter:on
