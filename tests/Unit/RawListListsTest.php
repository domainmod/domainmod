<?php
/**
 * /tests/Unit/RawListListsTest.php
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

/*
 * The Domains, Subdomains, Hosting Services, and SSL Certificates lists each have a Raw List (Greg's choice, 2026-11-27,
 * bringing back the SSL Certificates list's and adding the Hosting Services list's, then 2026-11-28, adding the
 * Subdomains list's). The list pages and raw.php aren't classes,
 * so these tests read their source: each list saves its Raw List and links to it by type, and raw.php reads the list a
 * link names, with that list's own classes, custom fields, title, and messages.
 */
class RawListListsTest extends TestCase
{
    private function source($path)
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
        $this->assertNotFalse($source, $path);
        return $source;
    }

    public static function lists()
    {
        return array(
            'domains' => array('domains/index.php', 'domains', 'domain-list-raw', 'DomainList'),
            'ssl certificates' => array('ssl/index.php', 'ssl-certs', 'ssl-list-raw', 'SslList'),
            'hosting services' => array('hosting/index.php', 'hosting', 'hosting-list-raw', 'HostingList'),
            'subdomains' => array('subdomains/index.php', 'subdomains', 'subdomain-list-raw', 'SubdomainList'),
        );
    }

    // Each list saves its Raw List for raw.php, links to it by type, and passes its link the table's search box
    #[DataProvider('lists')]
    public function testEachListHasARawList($path, $type, $id, $class)
    {
        $source = $this->source($path);
        $this->assertStringContainsString("\$_SESSION['s_raw_list_type'] = '" . $type . "';", $source);
        foreach (array('s_raw_list_sql', 's_raw_list_unordered_sql', 's_raw_list_from_sql', 's_raw_list_params', 's_raw_list_filter_keys') as $key) {
            $this->assertStringContainsString("\$_SESSION['" . $key . "'] = ", $source, $path . ': ' . $key);
        }
        $this->assertStringContainsString("'dt_list' => DomainMOD\\" . $class . "::savedListKey(\$raw_list_from_sql, \$list_filter_params), 'dt_type' => '" . $type . "',", $source);
        $this->assertStringContainsString("\$layout->addPageAction(_('Raw List'), \$raw_list_url, 'bi-list-ul', array('target' => '_blank', 'id' => '" . $id . "'));", $source);
        $this->assertStringContainsString("'" . $id . "' => array('dt_layout' => \$list_columns->layoutKey()),", $source);
        // The saved list is the one the page shows: its own FROM with the page's filters
        $this->assertStringContainsString("\$raw_list_from_sql = \$", $source);
        $this->assertMatchesRegularExpression('/\$raw_list_from_sql = \$[a-z_]+->fromSql\(\) \. \$list_filter_sql;/', $source);
    }

    // raw.php reads each list with its own classes and custom fields, and has a title for each
    public function testRawListServesEachList()
    {
        $source = $this->source('raw.php');
        foreach (array("\$page_title = _('Domains (Raw List)');", "\$page_title = _('SSL Certificates (Raw List)');",
            "\$page_title = _('Hosting Services (Raw List)');", "\$list_class = 'DomainMOD\\SslList';",
            "\$list_class = DomainMOD\\Hosting::isAvailable(\$pdo) ? 'DomainMOD\\HostingList' : null;",
            "\$list_class = 'DomainMOD\\DomainList';", "\$list_fields_table = 'ssl_cert_fields';",
            "\$list_fields_table = 'hosting_service_fields';", "\$list_fields_table = 'domain_fields';",
            'new $list_class($pdo', 'DomainMOD\\CustomField::readFilterFields($pdo, $list_fields_table)',
            'new DomainMOD\\CustomFieldFilter($list_fields, $list_alias)') as $needed) {
            $this->assertStringContainsString($needed, $source, $needed);
        }
        $this->assertStringNotContainsString('new DomainMOD\\DomainList(', $source);
        // Every list's names are read with the table search the link carried, as well as the list's own filters
        $this->assertStringContainsString("->exportKeyBatches(\$raw_list_from_sql . \$table_search['sql'],\n                \$raw_list_params + \$table_search['params'], null, false)", $source);
        // The currency rates are only made sure of for a known list with fees, after the type is known
        $rates = strpos($source, "if (\$raw_list_known && \$raw_list_type !== 'subdomains') {\n    (new DomainMOD\\Conversion())->ensureRates(");
        $this->assertNotFalse($rates);
        $this->assertSame(1, substr_count($source, '->ensureRates('));
        $this->assertGreaterThan(strpos($source, '$raw_list_known = '), $rates);
        // An unknown link's message, and Hosting before its tables exist, come before any read
        $refused = strpos($source, "if (!\$raw_list_known) {");
        $this->assertNotFalse($refused);
        $this->assertGreaterThan($refused, strpos($source, "} elseif (\$list_class === null) {"));
        $this->assertGreaterThan($refused, strpos($source, '->beginSnapshot()'));
        // The Domains list's checks stay with the Domains list, and the SSL list's with the SSL list
        $this->assertSame(5, substr_count($source, "\$raw_list_known && \$raw_list_type === 'domains' && "));
        // ...including domain investing's (5.01.0): a saved query naming the for-sale columns or domain_listings isn't run
        // once a restore of an older backup has removed them
        // part by part, the offers log through DomainMOD\\DomainOffers::isAvailable(), which needs both parts
        $this->assertStringContainsString('foreach (DomainMOD\\DomainInvesting::sqlUsesInvesting($raw_list_from_sql) as $raw_list_part)', $source);
        $this->assertStringContainsString('$raw_list_part === DomainMOD\\DomainInvesting::OFFERS ? DomainMOD\\DomainOffers::isAvailable($pdo)', $source);
        $this->assertStringContainsString(': DomainMOD\\DomainInvesting::isAvailable($pdo, $raw_list_part);', $source);
        // ...including health's (5.01.0): a saved query with health or redirect SQL isn't run once health or the redirect
        // table is gone, or under another health signature than the one it was written for
        $this->assertStringContainsString('DomainMOD\\DomainHealth::sqlUsesHealth($raw_list_from_sql)', $source);
        $this->assertStringContainsString("!hash_equals(DomainMOD\\DomainHealth::signature(), is_string(\$_SESSION['s_raw_list_health'] ?? null) ? \$_SESSION['s_raw_list_health'] : '')", $source);
        $this->assertStringContainsString("'lookup' => DomainMOD\\SslFilters::LOOKUP_TABLE, 'refresh' => DomainMOD\\SslFilters::REFRESH_TABLE", $source);
        // ...and the Hosting list's Linked Domains filter's table, after a restore of a backup from before 5.0.0
        $this->assertStringContainsString("\$raw_list_type === 'hosting' && is_string(\$raw_list_from_sql)\n    && strpos(\$raw_list_from_sql, DomainMOD\\HostingFilters::LINKED_TABLE) !== false\n    && !DomainMOD\\DomainHostingLinks::isAvailable(\$pdo)) {\n\n    \$raw_list_message = \$raw_list_mismatch;", $source);
        // A dt_list that isn't text is a stale link, never an old bookmark that reads the saved list unchecked
        $this->assertStringContainsString("if (\$raw_list_status === 'mismatch' || (\$raw_list_status === 'unchecked' && array_key_exists('dt_list', \$_GET))) {", $source);
    }

    // The Hosting list's Linked Domains filter writes the table text raw.php looks for
    public function testRawListLooksForTheHostingLinkTable()
    {
        // condition() needs the link table to exist, which a unit test has no database for, so its source is read
        $this->assertStringContainsString('"EXISTS (SELECT 1 " . self::LINKED_TABLE',
            $this->source('classes/DomainMOD/HostingFilters.php'));
        $this->assertSame('FROM domain_hosting_services AS fdh', \DomainMOD\HostingFilters::LINKED_TABLE);
    }

    // The SSL list's table texts that raw.php looks for are the ones its filters write
    public function testRawListLooksForTheSslFiltersTables()
    {
        foreach (\DomainMOD\SslFilters::FILTERS['lookup'] as $value) {
            $this->assertStringContainsString(\DomainMOD\SslFilters::LOOKUP_TABLE, \DomainMOD\SslFilters::condition('lookup', $value), $value);
        }
        foreach (\DomainMOD\SslFilters::FILTERS['refresh'] as $value) {
            $this->assertStringContainsString(\DomainMOD\SslFilters::REFRESH_TABLE, \DomainMOD\SslFilters::condition('refresh', $value), $value);
        }
    }

    public static function requests()
    {
        $link = array('dt_list' => 'abc123abc123', 'dt_cfk' => 'def');
        return array(
            // Each list's own links read that list, whatever another tab has saved since
            'a domains link' => array(array('dt_type' => 'domains') + $link, 'domains', true),
            'an ssl certificates link' => array(array('dt_type' => 'ssl-certs') + $link, 'ssl-certs', true),
            'a hosting services link' => array(array('dt_type' => 'hosting') + $link, 'hosting', true),
            'a subdomains link' => array(array('dt_type' => 'subdomains', 'dt_list' => 'abc123abc123', 'dt_cfk' => ''), 'subdomains', true),
            'a subdomains link after another tab saved another list' => array(array('dt_type' => 'subdomains') + $link, 'domains', true),
            'a domains link after another tab saved another list' => array(array('dt_type' => 'domains') + $link, 'ssl-certs', true),
            'an ssl certificates link with domains saved' => array(array('dt_type' => 'ssl-certs') + $link, 'domains', true),
            'a link with a search' => array(array('dt_type' => 'hosting', 'dt_search' => 'x', 'dt_layout' => 'l') + $link, 'hosting', true),
            // An old bookmark, or a type alone, reads only the saved list of that type
            'an old domains bookmark' => array(array(), 'domains', true),
            'an old bookmark with ssl certificates saved' => array(array(), 'ssl-certs', true),
            'an old bookmark with hosting services saved' => array(array(), 'hosting', true),
            'an old bookmark with subdomains saved' => array(array(), 'subdomains', true),
            'an old bookmark with nothing saved' => array(array(), '', false),
            'a type alone with the same list saved' => array(array('dt_type' => 'ssl-certs'), 'ssl-certs', true),
            'a type alone with another list saved' => array(array('dt_type' => 'ssl-certs'), 'domains', false),
            'a type with a list for a list' => array(array('dt_type' => 'domains', 'dt_list' => array('x')), 'hosting', false),
            // A link without one of the four types
            'a link without a type' => array($link, 'domains', false),
            'a link with an empty type' => array(array('dt_type' => '') + $link, 'domains', false),
            'a link with an unknown type' => array(array('dt_type' => 'watch') + $link, 'watch', false),
            'a link with a singular type' => array(array('dt_type' => 'subdomain') + $link, 'subdomains', false),
            'a link with a list for a type' => array(array('dt_type' => array('domains')) + $link, 'domains', false),
            'a type that is a list' => array(array('dt_type' => array('domains')), 'domains', false),
        );
    }

    // Which requests read a list: the type a link names, never the saved list's when it names one, and the saved list's
    // type for a plain link (an old bookmark)
    #[DataProvider('requests')]
    public function testOnlyKnownListsAreRead($get, $saved_type, $known)
    {
        $source = $this->source('raw.php');
        $this->assertSame(1, preg_match('/^\$raw_list_link = .*?^\$raw_list_known = .*?;$/ms', $source, $match));
        $saved_get = $_GET;
        $saved_session = $_SESSION ?? null;
        $_GET = $get;
        $_SESSION = array('s_raw_list_type' => $saved_type);
        set_error_handler(function ($severity, $message) {
            throw new \ErrorException($message, 0, $severity);
        });
        try {
            $this->assertSame($known, eval($match[0] . "\nreturn \$raw_list_known;"));
        } finally {
            restore_error_handler();
            $_GET = $saved_get;
            if ($saved_session === null) unset($_SESSION); else $_SESSION = $saved_session;
        }
    }

    // The Hosting Services list's Add buttons still say Add Hosting Service
    public function testTheHostingListsAddButtonsSayAddHostingService()
    {
        $source = $this->source('hosting/index.php');
        $this->assertStringNotContainsString("_('Add Service')", $source);
        $this->assertSame(2, substr_count($source, "\$layout->setPageAddAction(_('Add Hosting Service'), 'add.php');"));
        $this->assertStringContainsString("'/hosting/add.php', _('Add Hosting Service'),", $source);
    }

} //@formatter:on
