<?php
/**
 * /tests/Unit/SubdomainsTest.php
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

use DomainMOD\ChangeHistory;
use DomainMOD\RestoreGeneration;
use DomainMOD\SslFind;
use DomainMOD\SubdomainHostingLinks;
use DomainMOD\Subdomains;
use PHPUnit\Framework\TestCase;

/*
 * Subdomains (see DomainMOD\Subdomains): names compared label by label in ASCII, the parent match, the add form's full
 * name, the name checks, the restore generation, the Find task's fair share, and the tables matching install/go.php
 */
class SubdomainsTest extends TestCase
{
    // Add Subdomain's field is a label only under a parent from a link, and only while it isn't already a full hostname
    // (the parent itself, a name under it, or a name under another stored domain)
    public function testAddReadsTheFieldAsAFullHostnameUnlessItsALabel()
    {
        $other = array(array('name' => 'example.com', 'rows' => array(array('id' => 1, 'label' => ''))));
        $this->assertTrue(Subdomains::readAsFull('api.example.com', 'dev.example.com', false, array()), 'no label field');
        $this->assertTrue(Subdomains::readAsFull('blog', '', false, array()), 'no label field');
        $this->assertFalse(Subdomains::readAsFull('blog', 'example.com', true, array()));
        $this->assertFalse(Subdomains::readAsFull('www.blog', 'example.com', true, array()));
        $this->assertTrue(Subdomains::readAsFull('blog.example.com', 'example.com', true, array()));
        $this->assertTrue(Subdomains::readAsFull('BLOG.Example.com.', 'example.com', true, array()));
        $this->assertTrue(Subdomains::readAsFull('example.com', 'example.com', true, array()));
        $this->assertTrue(Subdomains::readAsFull('api.example.com', 'dev.example.com', true, $other));
        $this->assertFalse(Subdomains::readAsFull('', 'example.com', true, array()));
        // A name ending with a dot (fully qualified, as pasted from a DNS record) is the full hostname, even with no
        // stored domain it sits under
        $this->assertTrue(Subdomains::readAsFull('api.example.net.', 'example.com', true, array()));
        $this->assertTrue(Subdomains::readAsFull(' api.example.net. ', 'example.com', true, array()));

        // So api.example.com with dev.example.com chosen is refused as not under it, never joined to it
        $full = Subdomains::readAsFull('api.example.com', 'dev.example.com', true, $other) ? 'api.example.com'
            : Subdomains::fullName('api.example.com', 'dev.example.com');
        $this->assertSame('api.example.com', $full);
        $this->assertSame('The subdomain has to be under dev.example.com.', Subdomains::nameError($full, 'dev.example.com', true));
    }

    // A single dot at the end is a fully qualified name, but a name with an empty label (two dots) is refused, never
    // saved with the dots taken off
    public function testOnlyOneTrailingDotIsDropped()
    {
        $this->assertSame('blog.example.com', Subdomains::fullName('blog.', 'example.com'));
        $this->assertSame('blog.example.com', Subdomains::fullName('blog.example.com.', 'example.com'));
        $this->assertSame('', Subdomains::fullName('blog..', 'example.com'));
        $this->assertSame('', Subdomains::fullName('blog.example.com..', 'example.com'));
        $this->assertSame(0, substr_count(file_get_contents(DIR_ROOT . '/classes/DomainMOD/Subdomains.php'), "rtrim(trim((string) \$typed), '.')"));
    }

    // The generation's lock file is shared by the web server and cron: it's made 0664 like temp/restore.lock, and opened
    // read-only when it can't be opened for writing
    public function testTheGenerationLockFileIsShared()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/RestoreGeneration.php');
        // current() and write(), and the Sign-in Log's peek() and initialize()
        $this->assertSame(4, substr_count($source, '$lock = self::openLock($folder);'));
        $this->assertStringContainsString("if (\$lock === false) return @fopen(\$path, 'r');", $source);
        $this->assertStringContainsString('@chmod($path, 0664);', $source);
        // and so is the generation file itself, and the Find task's record of which group started
        $this->assertStringContainsString('@chmod($temp, 0664);', $source);
        $find = file_get_contents(DIR_ROOT . '/classes/DomainMOD/SslFind.php');
        $note = substr($find, strpos($find, 'protected static function noteFirstGroup('), 500);
        $this->assertStringContainsString('@unlink($path);', $note);
        $this->assertStringContainsString('@chmod($path, 0664);', $note);
        // The group noted is the one whose item started first, after the time check that passes items over
        $run = substr($find, strpos($find, '$items = self::interleave('), 1500);
        $this->assertStringNotContainsString('if ($items) self::noteFirstGroup(', $run);
        $this->assertLessThan(strpos($run, 'self::noteFirstGroup($item[0]);'), strpos($run, 'if ($deadline - microtime(true) < $needs) {'));
        // and only once that item did some work (checked or held), after its lookup
        $this->assertLessThan(strpos($run, 'self::noteFirstGroup($item[0]);'), strpos($run, '$this->findSubdomain($item[1]'));
        $this->assertStringContainsString("if (!\$noted && \$summary['checked'] + \$summary['held'] > \$worked) {", $run);
        // A run with only domains due records them too
        $this->assertStringContainsString("if (\$summary['checked'] + \$summary['held'] > 0) self::noteFirstGroup('d');", $find);
    }

    // A subdomain's lookup starts only with its time still left after the reads, as a domain's does, so one that no
    // longer fits isn't counted as checked or put off without a lookup
    public function testASubdomainLookupChecksTheTimeAfterItsReads()
    {
        $find = file_get_contents(DIR_ROOT . '/classes/DomainMOD/SslFind.php');
        $method = substr($find, strpos($find, 'protected function findSubdomain('), 3000);
        $check = strpos($method, 'if ($deadline - microtime(true) < self::FIND_SUBDOMAIN_TIME) {');
        $this->assertNotFalse($check);
        $this->assertLessThan($check, strpos($method, '$this->readSubdomainStatus($subdomain_id);'));
        $this->assertLessThan($check, strpos($method, '$this->hostWaiting(array($host))'));
        $lookup = strpos($method, '$this->lookup->fetch($host');
        $this->assertLessThan($lookup, $check);
        $this->assertLessThan(strrpos(substr($method, 0, $lookup), "\$summary['checked']++;"), $check);
        $this->assertStringContainsString('if ($deadline - microtime(true) < $this->domain_time) {', $find);
    }

    public function testANameSitsUnderItsParentOnlyAtALabelBoundary()
    {
        $this->assertTrue(Subdomains::isUnder('blog.example.com', 'example.com'));
        $this->assertTrue(Subdomains::isUnder('api.dev.example.com', 'example.com'));
        $this->assertTrue(Subdomains::isUnder('API.Dev.Example.com.', 'example.com'));
        $this->assertFalse(Subdomains::isUnder('example.com', 'example.com'), 'never the parent itself');
        $this->assertFalse(Subdomains::isUnder('blogexample.com', 'example.com'), 'not across a label');
        $this->assertFalse(Subdomains::isUnder('blog.example.org', 'example.com'));
        $this->assertFalse(Subdomains::isUnder('blog.example.com', ''));
    }

    public function testUnicodeAndPunycodeNamesCompareTheSame()
    {
        if (!function_exists('idn_to_ascii')) $this->markTestSkipped('intl is not loaded');
        $this->assertTrue(Subdomains::isUnder('shop.xn--mnchen-3ya.de', 'münchen.de'));
        $this->assertTrue(Subdomains::isUnder('shop.münchen.de', 'xn--mnchen-3ya.de'));
        // A child stored whole in punycode (a character outside the Basic Multilingual Plane) still sits under its parent
        $this->assertTrue(Subdomains::isUnder("\u{20000}.münchen.de", 'münchen.de'));
    }

    public function testTheAncestorsComeMostSpecificFirstWithoutTheNameItself()
    {
        $this->assertSame(array('dev.example.com', 'example.com'), Subdomains::ancestorNames('api.dev.example.com'));
        $this->assertSame(array('example.com'), Subdomains::ancestorNames('blog.example.com'));
        $this->assertSame(array(), Subdomains::ancestorNames('example.com'));
        $this->assertSame(array(), Subdomains::ancestorNames(''));
    }

    public function testTheSubdomainFieldTakesALabelOrAFullHostname()
    {
        $this->assertSame('blog.example.com', Subdomains::fullName('blog', 'example.com'));
        $this->assertSame('blog.example.com', Subdomains::fullName('Blog.Example.com', 'example.com'));
        $this->assertSame('api.dev.example.com', Subdomains::fullName('api.dev', 'example.com'));
        $this->assertSame('blog.example.com', Subdomains::fullName('blog.example.com.', 'example.com'));
        $this->assertSame('', Subdomains::fullName('', 'example.com'));
        $this->assertSame('', Subdomains::fullName('blog', ''));
    }

    public function testTheNameChecks()
    {
        $this->assertSame('', Subdomains::nameError('blog.example.com', 'example.com'));
        $this->assertNotSame('', Subdomains::nameError('', 'example.com'));
        $this->assertNotSame('', Subdomains::nameError('*.example.com', 'example.com'), 'no wildcard');
        $this->assertNotSame('', Subdomains::nameError('example.com', 'example.com'), 'not the parent itself');
        $this->assertNotSame('', Subdomains::nameError('blog.example.org', 'example.com'));
        $long = str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 61) . '.example.com';
        $this->assertNotSame('', Subdomains::nameError($long, 'example.com'), 'longer than 255 characters');
    }

    public function testTheFindTaskSharesARunBetweenDomainsAndSubdomains()
    {
        $domains = range(1, 40);
        $subdomains = range(101, 140);
        $items = SslFind::interleave($domains, $subdomains, 's');
        $this->assertCount(SslFind::FIND_BATCH, $items);
        $this->assertSame(array('s', 101), $items[0], 'the group that didn\'t start the last run goes first');
        $this->assertSame(array('d', 1), $items[1]);
        $groups = array_count_values(array_column($items, 0));
        $this->assertLessThanOrEqual((int) ceil(SslFind::FIND_BATCH / 2), $groups['s']);
        $this->assertLessThanOrEqual((int) ceil(SslFind::FIND_BATCH / 2), $groups['d']);
        // Either side uses what the other leaves
        $few = SslFind::interleave($domains, array(201, 202), 'd');
        $this->assertCount(SslFind::FIND_BATCH, $few);
        $this->assertSame(2, array_count_values(array_column($few, 0))['s']);
        $this->assertSame(array(array('s', 301)), SslFind::interleave(array(), array(301), 'd'));
    }

    public function testTheRestoreGenerationIsWrittenWholeAndReplacedWhenUnusable()
    {
        if (!defined('DIR_TEMP')) define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-generation-' . bin2hex(random_bytes(4)));
        if (!is_dir(DIR_TEMP)) @mkdir(DIR_TEMP, 0700, true);
        if (!is_dir(DIR_TEMP) || !is_writable(DIR_TEMP)) $this->markTestSkipped('No writable temp folder');
        $path = DIR_TEMP . '/' . RestoreGeneration::FILE;
        $backup = is_file($path) ? file_get_contents($path) : null;
        try {
            $value = str_repeat('ab', 16);
            $this->assertTrue(RestoreGeneration::write($value));
            $this->assertSame($value, RestoreGeneration::current());
            $this->assertTrue(RestoreGeneration::matches($value));
            $this->assertFalse(RestoreGeneration::matches(str_repeat('cd', 16)));
            $this->assertFalse(RestoreGeneration::matches(''));
            $this->assertFalse(RestoreGeneration::valid($value . "\n"));
            $this->assertFalse(RestoreGeneration::matches($value . "\n"));
            $this->assertFalse(RestoreGeneration::write('not a generation'));

            // A malformed file never reads as a known value: it's replaced with a new random one
            file_put_contents($path, 'half');
            $replaced = RestoreGeneration::current();
            $this->assertTrue(RestoreGeneration::valid($replaced));
            $this->assertSame($replaced, RestoreGeneration::current());
            $this->assertFalse(RestoreGeneration::matches('half'));
            @unlink($path);
            $this->assertTrue(RestoreGeneration::valid(RestoreGeneration::current()));
        } finally {
            if ($backup !== null) file_put_contents($path, $backup);
        }
    }

    /*
     * The tables as the update and a restore's clean-up create them (install/go.php gets the same at the version bump,
     * from .data/release/v5.0.0/held/subdomains-install-go.patch, checked against these when it was made), with the
     * columns the restore checks
     */
    public function testTheTablesHaveTheColumnsTheRestoreChecks()
    {
        // The columns the restore checks are the tables' own
        foreach (Subdomains::TABLE_COLUMNS as $column) $this->assertStringContainsString('`' . $column . '`', Subdomains::tableSql());
        foreach (SubdomainHostingLinks::TABLE_COLUMNS as $column) $this->assertStringContainsString('`' . $column . '`', SubdomainHostingLinks::tableSql());
        foreach (SslFind::SUBDOMAIN_STATUS_COLUMNS as $column) $this->assertStringContainsString('`' . $column . '`', SslFind::subdomainTableSql());
    }

    // The Change History knows subdomains as their own type, never mixed with a domain with the same id
    public function testTheChangeHistoryRecordsSubdomainsAsTheirOwnType()
    {
        $this->assertSame('subdomains', ChangeHistory::ITEM_TYPES['subdomain']['table']);
        $this->assertSame('subdomain', ChangeHistory::ITEM_TYPES['subdomain']['name']);
        $this->assertSame(array('subdomain' => 'text', 'domain_id' => 'id', 'ip_id' => 'id', 'active' => 'int', 'notes' => 'long'),
            ChangeHistory::FIELDS['subdomain']);
        $this->assertSame('id', ChangeHistory::FIELDS['ssl']['subdomain_id']);
        $this->assertContains('subdomains', ChangeHistory::backupTables('5.0.0'));
        $operation = file_get_contents(DIR_ROOT . '/classes/DomainMOD/ChangeHistoryOperation.php');
        $this->assertStringContainsString("public function recordServicesMany(array \$sets, \$detail = '', \$type = 'domain')", $operation);
        $this->assertStringContainsString("'subdomain_id' => \"SELECT id, subdomain FROM subdomains WHERE id IN (%s)\"", $operation);
        $columns = file_get_contents(DIR_ROOT . '/classes/DomainMOD/ChangeHistoryListColumns.php');
        $this->assertStringContainsString("'subdomain' => '/subdomains/edit.php?sid='", $columns);
    }

    private function flat($sql)
    {
        return trim(preg_replace('/\s+/', ' ', $sql));
    }

} //@formatter:on
