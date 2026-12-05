<?php
/**
 * /tests/Unit/SubdomainBulkTest.php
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

use DomainMOD\BulkPreviewTokens;
use DomainMOD\ChangeHistoryListColumns;
use DomainMOD\RestoreGeneration;
use DomainMOD\SslBulk;
use DomainMOD\SubdomainBulk;
use DomainMOD\Subdomains;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The Bulk Updater's Add Subdomains (DomainMOD\SubdomainBulk and Subdomains::addMany()): the list, where each hostname
 * goes, the limits on the choices, the choices Apply checks, and Apply's locks and outcomes, on a RecordingPdo that
 * answers from a small set of stored domains and subdomains, so no database is needed
 */
class SubdomainBulkTest extends TestCase
{
    // id => array(name, active, expiry date, registrar, owner, account)
    private $domains = array(
        1 => array('example.com', 1, '2027-05-01', 'Reg', 'Acme', 'acct-a'),
        2 => array('example.org', 1, '2027-06-01', 'Reg', 'Acme', 'acct-a'),
        3 => array('example.org', 0, '2026-01-01', 'Reg', 'Beta', 'acct-b'),
        4 => array('example.net', 1, '2027-07-01', 'Reg', 'Acme', 'acct-a'),
        5 => array('shop.example.net', 1, '2027-08-01', 'Reg', 'Acme', 'acct-a'),
        6 => array('twin.test', 1, '2027-09-01', 'Reg', 'Acme', 'acct-a'),
        7 => array('twin.test', 1, '2027-09-01', 'Reg', 'Acme', 'acct-a'));
    // name => id
    private $subdomains = array('old.example.com' => 9);

    protected function tearDown(): void
    {
        (new \ReflectionProperty(\DomainMOD\Database::class, 'instance'))->setValue(null, null);
        // A later fake connection can reuse this one's object id, so its cached availability isn't left behind
        (new \ReflectionProperty(Subdomains::class, 'available'))->setValue(null, array());
    }

    protected function setUp(): void
    {
        if (!defined('DB_NAME')) define('DB_NAME', 'domainmod_test');
        if (!defined('SOFTWARE_TITLE')) define('SOFTWARE_TITLE', 'DomainMOD');
        (new \ReflectionProperty(Subdomains::class, 'available'))->setValue(null, array());
    }

    // A RecordingPdo answering the reads from $this->domains and $this->subdomains, plus $extra answers checked first
    private function store(array $extra = array())
    {
        $domains = $this->domains;
        $subdomains = $this->subdomains;
        // lastInsertId() counts up from 100, for Apply's inserts
        $pdo = new class($extra + array(
            'GET_LOCK' => array(array(array('got' => 1))),
            'SELECT id, subdomain FROM subdomains WHERE subdomain IN' => function ($sql, $params) use ($subdomains) {
                $rows = array();
                foreach ($params as $name) {
                    if (isset($subdomains[$name])) $rows[] = array('id' => $subdomains[$name], 'subdomain' => $name);
                }
                return $rows;
            },
            'SELECT DISTINCT domain FROM domains WHERE domain IN' => function ($sql, $params) use ($domains) {
                return array_map(function ($name) {
                    return array('domain' => $name);
                }, array_values(array_intersect(array_unique(array_column($domains, 0)), $params)));
            },
            'SELECT domain, COUNT(*) FROM domains' => function ($sql, $params) use ($domains) {
                $counts = array_count_values(array_column($domains, 0));
                $rows = array();
                foreach ($params as $name) {
                    if (isset($counts[$name])) $rows[] = array('domain' => $name, 'n' => $counts[$name]);
                }
                return $rows;
            },
            'FROM domains AS d' => function ($sql, $params) use ($domains) {
                $rows = array();
                foreach ($domains as $id => $d) {
                    if (in_array($d[0], $params, true)) {
                        $rows[] = array('id' => $id, 'domain' => $d[0], 'active' => $d[1], 'expiry_date' => $d[2],
                            'registrar_name' => $d[3], 'username' => $d[5], 'owner_name' => $d[4]);
                    }
                }
                return $rows;
            },
            'SELECT id, domain, active FROM domains WHERE id IN' => function ($sql) use ($domains) {
                preg_match('/IN \(([0-9,]+)\)/', $sql, $m);
                $rows = array();
                foreach (explode(',', $m[1]) as $id) {
                    if (isset($domains[(int) $id])) $rows[] = array('id' => (int) $id, 'domain' => $domains[(int) $id][0], 'active' => $domains[(int) $id][1]);
                }
                return $rows;
            })) extends RecordingPdo {
            public $next_id = 100;

            public function lastInsertId(?string $name = null): string|false
            {
                return (string) ++$this->next_id;
            }
        };
        (new \ReflectionProperty(Subdomains::class, 'available'))->setValue(null, array(spl_object_id($pdo) => true));
        return $pdo;
    }

    private function lines(array $typed)
    {
        return SubdomainBulk::parseList(implode("\n", $typed))[0];
    }

    // The list

    public function testAHostnameIsReadInItsStoredFormOrRefused()
    {
        $this->assertSame('www.example.com', SubdomainBulk::storedName(' WWW.Example.com. '));
        $this->assertSame('www.bücher.example', SubdomainBulk::storedName('www.xn--bcher-kva.example'));
        $this->assertSame('www.bücher.example', SubdomainBulk::storedName('www.BÜCHER.example'));
        foreach (array('', 'example', '*.example.com', 'a b.example.com', 'a..b.example.com', 'www.example.com..') as $bad) {
            $this->assertSame('', SubdomainBulk::storedName($bad), $bad);
        }
        $this->assertSame('', SubdomainBulk::storedName(str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 63) . '.com'));
    }

    public function testBlankLinesAreIgnoredAndARepeatCountsOnce()
    {
        list($lines, $repeats, $error) = SubdomainBulk::parseList("a.example.com\r\n\n  \nA.EXAMPLE.COM.\nnot a host\r b.example.com\nnot a host ");
        $this->assertSame('', $error);
        $this->assertSame(2, $repeats);
        $this->assertSame(array(
            array('typed' => 'a.example.com', 'name' => 'a.example.com'),
            array('typed' => 'not a host', 'name' => ''),
            array('typed' => 'b.example.com', 'name' => 'b.example.com')), $lines);
    }

    public function testTheListLimits()
    {
        // Too much text is refused first, even when a line is also too long
        $this->assertSame('bytes', SubdomainBulk::parseList(str_repeat('a', SubdomainBulk::MAX_BYTES + 1))[2]);
        $this->assertSame('length', SubdomainBulk::parseList(str_repeat('a', 252) . '.com')[2]);
        $this->assertSame('', SubdomainBulk::parseList(str_repeat('a', 251) . '.com')[2]);
        // The line's own spaces count toward its length
        $this->assertSame('length', SubdomainBulk::parseList(str_repeat(' ', 10) . str_repeat('a', 242) . '.com')[2]);

        $names = array();
        for ($i = 0; $i < SubdomainBulk::MAX_LINES; $i++) $names[] = 'h' . $i . '.example.com';
        $this->assertSame('', SubdomainBulk::parseList(implode("\n", $names))[2]);
        // Only distinct entries count toward the limit, not repeats
        $this->assertSame('', SubdomainBulk::parseList(implode("\n", array_merge($names, array('h1.example.com', 'H2.example.com'))))[2]);
        $this->assertSame('lines', SubdomainBulk::parseList(implode("\n", array_merge($names, array('one-more.example.com'))))[2]);
        $this->assertSame('lines', SubdomainBulk::parseList(implode("\n", array_merge($names, array('not a host'))))[2]);
    }

    public function testTheListMessages()
    {
        $this->assertSame('The list is longer than 100 KB. Please split it and add each part on its own.', SubdomainBulk::listMessage('bytes'));
        $this->assertSame('The list has more than 1,000 lines. Please split it and add each part on its own.', SubdomainBulk::listMessage('lines'));
        $this->assertSame(SslBulk::listMessage('length'), SubdomainBulk::listMessage('length'));
        $this->assertSame('Enter the subdomains to add', SubdomainBulk::listMessage(''));
    }

    // The limits on the choices

    public function testTheMenuLimitLeavesRoomForTheRestOfTheForm()
    {
        $this->assertSame(SubdomainBulk::MAX_MENUS, SubdomainBulk::menuLimit('1000'));
        $this->assertSame(SubdomainBulk::MAX_MENUS, SubdomainBulk::menuLimit(SubdomainBulk::MAX_MENUS + SubdomainBulk::SPARE_FIELDS));
        $this->assertSame(10, SubdomainBulk::menuLimit('30'));
        $this->assertSame(0, SubdomainBulk::menuLimit('15'));
        // Not set (or unreadable) leaves the usual limit
        $this->assertSame(SubdomainBulk::MAX_MENUS, SubdomainBulk::menuLimit(false));
    }

    public function testTheChoicesFitByMenusAndByOptions()
    {
        $best = array('a.one.test' => array('name' => 'one.test', 'count' => 3), 'b.one.test' => array('name' => 'one.test', 'count' => 3),
            'a.two.test' => array('name' => 'two.test', 'count' => 2), 'a.solo.test' => array('name' => 'solo.test', 'count' => 1));
        // Two menus (a name counts once, however many hosts sit under it), five options
        $this->assertTrue(SubdomainBulk::withinLimits($best, 2));
        $this->assertFalse(SubdomainBulk::withinLimits($best, 1));
        $this->assertTrue(SubdomainBulk::withinLimits(array('a.big.test' => array('name' => 'big.test', 'count' => SubdomainBulk::MAX_OPTIONS)), 1));
        $this->assertFalse(SubdomainBulk::withinLimits(array('a.big.test' => array('name' => 'big.test', 'count' => SubdomainBulk::MAX_OPTIONS + 1)), 1));
        $this->assertTrue(SubdomainBulk::withinLimits(array(), 0));
        // The options are limited across every menu, not one menu at a time
        $half = intdiv(SubdomainBulk::MAX_OPTIONS, 2);
        $this->assertTrue(SubdomainBulk::withinLimits(array('a.one.test' => array('name' => 'one.test', 'count' => $half),
            'a.two.test' => array('name' => 'two.test', 'count' => SubdomainBulk::MAX_OPTIONS - $half)), 2));
        $this->assertFalse(SubdomainBulk::withinLimits(array('a.one.test' => array('name' => 'one.test', 'count' => $half + 1),
            'a.two.test' => array('name' => 'two.test', 'count' => SubdomainBulk::MAX_OPTIONS - $half)), 2));
    }

    // Where each hostname goes

    public function testEachLineFallsIntoOneGroup()
    {
        $pdo = $this->store();
        $result = (new SubdomainBulk($pdo))->classify($this->lines(array('api.shop.example.net', 'a.example.org', 'old.example.com',
            'example.net', 'x.nowhere.test', 'not a host', 'y.twin.test', 'b.example.org', 'deep.x.example.com')), 500);

        $groups = array();
        foreach ($result['rows'] as $row) $groups[$row['typed']] = array($row['group'], $row['parent'] ?? null);
        $this->assertSame(array(
            'api.shop.example.net' => array(SubdomainBulk::READY, 'shop.example.net'),
            'a.example.org' => array(SubdomainBulk::CHOOSE, 'example.org'),
            'old.example.com' => array(SubdomainBulk::SUBDOMAIN, null),
            'example.net' => array(SubdomainBulk::DOMAIN, null),
            'x.nowhere.test' => array(SubdomainBulk::NO_DOMAIN, null),
            'not a host' => array(SubdomainBulk::INVALID, null),
            'y.twin.test' => array(SubdomainBulk::CHOOSE, 'twin.test'),
            'b.example.org' => array(SubdomainBulk::CHOOSE, 'example.org'),
            'deep.x.example.com' => array(SubdomainBulk::READY, 'example.com')), $groups);
        $this->assertSame(9, $result['rows'][2]['id']);
        // One choice for each name, numbered from 1 in the order they first appear
        $this->assertSame(array(1 => 'example.org', 2 => 'twin.test'), $result['choices']);
        $this->assertSame(array(2, 3), array_column($result['parents']['example.org'], 'id'));
        $this->assertSame('Reg, Beta (acct-b)', $result['parents']['example.org'][1]['label']);
        $this->assertSame(array('shop.example.net', 'example.org', 'twin.test', 'example.com'), array_keys($result['parents']));
    }

    // A hostname on the list is never another one's parent: only stored domains are
    public function testTwoNewHostnamesNeverBecomeEachOthersParents()
    {
        $result = (new SubdomainBulk($this->store()))->classify($this->lines(array('blog.example.com', 'api.blog.example.com')), 500);
        $this->assertSame(array('example.com', 'example.com'), array_column($result['rows'], 'parent'));
        $this->assertSame(array(SubdomainBulk::READY, SubdomainBulk::READY), array_column($result['rows'], 'group'));
    }

    // Choices that don't fit stop before any domain row is read
    public function testTooManyChoicesStopBeforeTheRowsAreRead()
    {
        $pdo = $this->store();
        $this->assertNull((new SubdomainBulk($pdo))->classify($this->lines(array('a.example.org', 'a.twin.test')), 1));
        $this->assertSame(array(), $pdo->statementsWith('FROM domains AS d'));
        $this->assertNotNull((new SubdomainBulk($this->store()))->classify($this->lines(array('a.example.org', 'a.twin.test')), 2));
    }

    public function testTheNamesAreReadFiveHundredAtATime()
    {
        $hosts = array();
        for ($i = 0; $i < 501; $i++) $hosts[] = 'h' . $i . '.example.com';
        $pdo = $this->store();
        $this->assertSame(array(), Subdomains::storedDomainNames($pdo, $hosts));
        $this->assertCount(2, $pdo->statementsWith('SELECT DISTINCT domain'));
        $parents = Subdomains::bestParentsMany($pdo, $hosts);
        $this->assertCount(501, $parents);
        $this->assertSame('example.com', $parents['h500.example.com']['name']);
        // One ancestor name each (example.com), so one count query, and the one best name's rows once
        $this->assertCount(1, $pdo->statementsWith('SELECT domain, COUNT(*)'));
        $this->assertCount(1, $pdo->statementsWith('FROM domains AS d'));

        $deep = array();
        for ($i = 0; $i < 300; $i++) $deep[] = 'a.b' . $i . '.example.com';
        $pdo = $this->store();
        Subdomains::bestParentsMany($pdo, $deep);
        // 301 distinct ancestor names (each b<i>.example.com and example.com), 500 a query
        $this->assertCount(1, $pdo->statementsWith('SELECT domain, COUNT(*)'));
        $deep[] = 'a.extra.b1.example.com';
        for ($i = 300; $i < 500; $i++) $deep[] = 'a.b' . $i . '.example.com';
        $pdo = $this->store();
        Subdomains::bestParentsMany($pdo, $deep);
        $this->assertCount(2, $pdo->statementsWith('SELECT domain, COUNT(*)'));
    }

    public function testThePreviewChecksTheSettingsFirst()
    {
        $form = array('list' => 'a.example.com', 'ip_id' => 5, 'service_ids' => array(), 'active' => 1, 'notes' => '');
        $lines = $this->lines(array('a.example.com'));
        $pdo = $this->store(array('FROM ip_addresses' => array(array())));
        $this->assertSame(array('errors', array('new_ip_id' => Subdomains::ipGoneMessage())),
            (new SubdomainBulk($pdo))->preview($form, $lines, 0, '', 'gen', 500));
        $this->assertSame(array(), $pdo->statementsWith('FROM domains'));

        $pdo = $this->store(array('FROM ip_addresses' => array(array(array('id' => 5, 'name' => 'Web', 'ip' => '192.0.2.1')))));
        list($status, $preview) = (new SubdomainBulk($pdo))->preview(array('active' => 0) + $form, $lines, 3, 'Note', 'gen', 500);
        $this->assertSame('preview', $status);
        $this->assertSame(array('ip' => array('id' => 5, 'name' => 'Web', 'ip' => '192.0.2.1'), 'services' => array(),
            'active' => Subdomains::INACTIVE, 'notes' => 'Note'), $preview['settings']);
        $this->assertSame(array(SubdomainBulk::ACTION, 'gen', 3), array($preview['action'], $preview['generation'], $preview['repeats']));
        // Every read in one read-only snapshot
        $this->assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', $pdo->log[0]['sql']);
        $this->assertStringContainsString('READ ONLY', $pdo->log[1]['sql']);

        $too_many = $this->lines(array('a.example.org', 'a.twin.test'));
        $this->assertSame(array('too_many', array()), (new SubdomainBulk($this->store()))->preview(array('ip_id' => 0) + $form, $too_many, 0, '', 'gen', 1));

        $services = array('service_ids' => range(1, 11), 'ip_id' => 0) + $form;
        $this->assertSame(\DomainMOD\SubdomainHostingLinks::limitMessage(),
            (new SubdomainBulk($this->store()))->preview($services, $lines, 0, '', 'gen', 500)[1]['new_service_ids']);
    }

    public function testACancelledOrGoneServiceIsAnError()
    {
        $form = array('list' => 'a.example.com', 'ip_id' => 0, 'service_ids' => array(2, 3), 'active' => 1, 'notes' => '');
        $lines = $this->lines(array('a.example.com'));
        $pdo = $this->store(array('SELECT id, `name`, active FROM hosting_services' => array(array(array('id' => 2, 'name' => 'A', 'active' => 1),
            array('id' => 3, 'name' => 'B', 'active' => 0)))));
        $this->assertSame(array('errors', array('new_service_ids' => \DomainMOD\Hosting::serviceCancelledMessage())),
            (new SubdomainBulk($pdo))->preview($form, $lines, 0, '', 'gen', 500));
        $pdo = $this->store(array('SELECT id, `name`, active FROM hosting_services' => array(array(array('id' => 2, 'name' => 'A', 'active' => 1)))));
        $this->assertSame(array('errors', array('new_service_ids' => \DomainMOD\Hosting::serviceGoneMessage())),
            (new SubdomainBulk($pdo))->preview($form, $lines, 0, '', 'gen', 500));
    }

    // The choices

    private function preview()
    {
        return (new SubdomainBulk($this->store()))->classify($this->lines(array('a.example.org', 'a.example.com', 'x.twin.test',
            'b.example.org', 'y.twin.test')), 500);
    }

    public function testEachChoiceMustBeOneOfItsRowsOrDontAddThem()
    {
        $preview = $this->preview();
        $this->assertSame(array(array(1 => '3', 2 => 'skip'), array()), SubdomainBulk::checkChoices($preview, array(1 => '3', 2 => 'skip')));
        $this->assertSame(array(array(1 => '2'), array(2)), SubdomainBulk::checkChoices($preview, array(1 => '2')));
        // Another name's row, an unknown id, a number rather than a string, or an array are all refused
        $this->assertSame(array(array(), array(1, 2)), SubdomainBulk::checkChoices($preview, array(1 => '6', 2 => '99')));
        $this->assertSame(array(array(), array(1, 2)), SubdomainBulk::checkChoices($preview, array(1 => 2, 2 => array('6'))));
        $this->assertSame(array(array(), array(1, 2)), SubdomainBulk::checkChoices($preview, 'skip'));
        $this->assertSame(array(array(), array(1, 2)), SubdomainBulk::checkChoices($preview, array(1 => ' 3', 2 => 'Skip')));
    }

    public function testApplyAddsTheReadyAndChosenHostnamesInTheListsOrder()
    {
        list($add, $skipped) = SubdomainBulk::rowsToAdd($this->preview(), array(1 => '3', 2 => 'skip'));
        $this->assertSame(array(
            array('name' => 'a.example.org', 'domain_id' => 3, 'domain' => 'example.org', 'candidates' => array(2, 3)),
            array('name' => 'a.example.com', 'domain_id' => 1, 'domain' => 'example.com', 'candidates' => array(1)),
            array('name' => 'b.example.org', 'domain_id' => 3, 'domain' => 'example.org', 'candidates' => array(2, 3))), $add);
        $this->assertSame(array('x.twin.test', 'y.twin.test'), array_column($skipped, 'name'));
    }

    // Every hostname under one name shares that name's candidate ids, so 1,000 hostnames under a name stored on 2,000
    // rows (both limits reached) don't hold two million ids
    public function testHostnamesUnderOneNameShareItsCandidates()
    {
        $parent_rows = array();
        for ($id = 1; $id <= SubdomainBulk::MAX_OPTIONS; $id++) $parent_rows[] = array('id' => $id, 'label' => '', 'active' => 1, 'expiry_date' => '');
        $rows = array();
        for ($i = 0; $i < SubdomainBulk::MAX_LINES; $i++) {
            $rows[] = array('typed' => 'h' . $i . '.big.test', 'name' => 'h' . $i . '.big.test', 'group' => SubdomainBulk::CHOOSE, 'parent' => 'big.test');
        }
        $preview = array('rows' => $rows, 'parents' => array('big.test' => $parent_rows), 'choices' => array(1 => 'big.test'));
        $before = memory_get_usage();
        list($add) = SubdomainBulk::rowsToAdd($preview, array(1 => '7'));
        $this->assertCount(SubdomainBulk::MAX_LINES, $add);
        $this->assertSame(range(1, SubdomainBulk::MAX_OPTIONS), $add[999]['candidates']);
        $this->assertLessThan(4 * 1024 * 1024, memory_get_usage() - $before);
    }

    public function testRowsThatLookTheSameAreToldApartByExpiryAndId()
    {
        $preview = $this->preview();
        $this->assertSame(array(2 => 'Reg, Acme (acct-a)', 3 => 'Reg, Beta (acct-b)'), SubdomainBulk::choiceLabels($preview['parents']['example.org']));
        $this->assertSame(array(6 => 'Reg, Acme (acct-a), expires 2027-09-01, ID 6', 7 => 'Reg, Acme (acct-a), expires 2027-09-01, ID 7'),
            SubdomainBulk::choiceLabels($preview['parents']['twin.test']));
        // Labels that differ only in their spacing look the same on the page, so they're told apart too
        $rows = array(array('id' => 4, 'label' => 'Reg, Acme  Corp (acct-a)', 'expiry_date' => '2027-01-01'),
            array('id' => 5, 'label' => 'Reg, Acme Corp (acct-a) ', 'expiry_date' => '2027-02-01'),
            array('id' => 8, 'label' => 'Reg, Beta (acct-b)', 'expiry_date' => '2027-03-01'));
        $this->assertSame(array(4 => 'Reg, Acme  Corp (acct-a), expires 2027-01-01, ID 4', 5 => 'Reg, Acme Corp (acct-a) , expires 2027-02-01, ID 5',
            8 => 'Reg, Beta (acct-b)'), SubdomainBulk::choiceLabels($rows));
    }

    public function testTheReasonsEscapeTheTextButNotTheHostname()
    {
        $name = '<bdi dir="ltr">a&amp;b</bdi>';
        $this->assertSame($name . ' is already a subdomain.', SubdomainBulk::reasonHtml(SubdomainBulk::SUBDOMAIN, $name));
        $this->assertSame($name . ' is already in ' . SOFTWARE_TITLE . ' as a domain, so it can&#039;t also be a subdomain.',
            SubdomainBulk::reasonHtml(SubdomainBulk::DOMAIN, $name));
        $this->assertSame($name . ' isn&#039;t under any domain in ' . SOFTWARE_TITLE . '. Add its domain first.', SubdomainBulk::reasonHtml(SubdomainBulk::NO_DOMAIN, $name));
        $this->assertSame($name . ' wasn&#039;t added, since you chose not to add the hostnames under its domain.', SubdomainBulk::reasonHtml(SubdomainBulk::SKIPPED, $name));
        $this->assertSame($name . ' isn&#039;t a valid hostname.', SubdomainBulk::reasonHtml(SubdomainBulk::INVALID, $name));
        // The domain reason matches Add Subdomain's
        $this->assertSame(htmlspecialchars(Subdomains::storedAsDomainMessage('x'), ENT_QUOTES, 'UTF-8'), SubdomainBulk::reasonHtml(SubdomainBulk::DOMAIN, 'x'));
    }

    // The preview tokens

    public function testEachBulkUpdaterKeepsItsOwnPreviews()
    {
        $session = array();
        $ssl = SslBulk::saveToken($session, 1, array('action' => 'CPC'), 1000);
        $sub = BulkPreviewTokens::saveToken($session, SubdomainBulk::SESSION_KEY, 1, array('action' => SubdomainBulk::ACTION), 1000);
        $this->assertSame('missing', BulkPreviewTokens::readToken($session, SubdomainBulk::SESSION_KEY, $ssl, 1, 1000)[1]);
        $this->assertSame('missing', SslBulk::readToken($session, $sub, 1, 1000)[1]);
        $this->assertSame(SubdomainBulk::ACTION, BulkPreviewTokens::readToken($session, SubdomainBulk::SESSION_KEY, $sub, 1, 1000)[0]['action']);
        $this->assertSame('user', BulkPreviewTokens::readToken($session, SubdomainBulk::SESSION_KEY, $sub, 2, 1000)[1]);
        // Five kept for each, so a burst of one kind never pushes out the other's
        for ($i = 0; $i < 7; $i++) BulkPreviewTokens::saveToken($session, SubdomainBulk::SESSION_KEY, 1, array(), 1001 + $i);
        $this->assertCount(BulkPreviewTokens::MAX_TOKENS, $session[SubdomainBulk::SESSION_KEY]);
        $this->assertSame('', SslBulk::readToken($session, $ssl, 1, 1010)[1]);
    }

    public function testTheChangeHistoryNamesTheAction()
    {
        $this->assertSame('Add Subdomains', ChangeHistoryListColumns::actionNames()[SubdomainBulk::HISTORY_ACTION]);
    }

    // The page

    public function testThePagesWiring()
    {
        $root = dirname(__DIR__, 2);
        $this->assertStringContainsString('$slug = "bulk-subdomains";', file_get_contents($root . '/_includes/settings/bulk-subdomains.inc.php'));
        $this->assertStringContainsString('$software_section = "bulk";', file_get_contents($root . '/_includes/settings/bulk-subdomains.inc.php'));
        $page = file_get_contents($root . '/bulk/subdomains/index.php');
        $this->assertStringContainsString("pageSwitch(array(_('Domains') => '/bulk/', _('SSL Certificates') => '/bulk/ssl/'), _('Domains'))", $page);
        $this->assertStringContainsString("\$system->readOnlyCheck(\$_SERVER['HTTP_REFERER'] ?? '');", $page);

        // A user who is read-only now is refused before either post is read, and the demo refuses both
        $read_only = strpos($page, "authFlags()['read_only']");
        $this->assertNotFalse($read_only);
        $this->assertLessThan(strpos($page, "\$available && \$step === 'preview'"), $read_only);
        $this->assertSame(2, substr_count($page, 'if (DEMO_INSTALLATION == true) {'));
        $this->assertSame(1, substr_count($page, 'BulkPreviewTokens::readToken('));
        // The services marker is the last field on both forms
        $this->assertSame(2, substr_count($page, "echo \$form->servicesMarker();\n    echo \$form->showFormBottom('');"));
        // Apply's checks in order: the marker, the generation, the choices, then the write
        $apply = strpos($page, "(\$step === 'apply' || \$step === 'back')");
        $order = array("elseif (\$step === 'back')", 'DEMO_INSTALLATION', 'DomainHostingLinks::MARKER', 'RestoreGeneration::matches($saved',
            'SubdomainBulk::checkChoices(', '->addMany(');
        $last = $apply;
        foreach ($order as $text) {
            $at = strpos($page, $text, $last);
            $this->assertNotFalse($at, $text);
            $this->assertGreaterThan($last, $at, $text);
            $last = $at;
        }
        // An apply keeps the token, to apply again, when it's busy, has a choice left unanswered, is cut short, or is on the
        // demo
        $busy = strpos($page, "if (\$status === 'busy') {");
        $this->assertNotFalse($busy);
        $this->assertStringNotContainsString('dropToken', substr($page, $busy, strpos($page, '} elseif ($status !== \'\') {', $busy) - $busy));
        // These outcomes drop it first: Go Back, a restore since the preview, nothing left to add, a failed apply, and
        // every completed outcome
        $drop = '(\s*\/\/[^\n]*)*\s+DomainMOD\\\\BulkPreviewTokens::dropToken\(\$_SESSION, \$session_key, \$posted_token\);/';
        foreach (array("\} elseif \(\\\$step === 'back'\) \{", "\\\$generation === null \|\| !DomainMOD\\\\RestoreGeneration::matches\(\\\$saved\['generation'\]\)\) \{",
            'if \(!\$add\) \{', '\} catch \(Throwable \$e\) \{', "\} elseif \(\\\$status !== ''\) \{") as $branch) {
            $this->assertMatchesRegularExpression('/' . $branch . $drop, $page, $branch);
        }
        $this->assertSame(5, substr_count($page, 'BulkPreviewTokens::dropToken('));
        // Every radio button of a domain choice is marked with the choice's mistake (two: the rows, and Don't add them),
        // and the message they name is shown under the group
        $this->assertSame(2, preg_match_all('/showRadioOption\(\$field, [^;]+, true\);/', $page));
        $this->assertStringContainsString("echo \$form->errorFeedback(\$field);\n            echo '</fieldset>';", $page);

        // The Bulk Updater's menus offer it once the database has subdomains, and send it to its own page
        foreach (array('bulk/index.php' => 'subdomains/', 'bulk/main/index.php' => '../subdomains/') as $file => $target) {
            $source = file_get_contents($root . '/' . $file);
            $this->assertMatchesRegularExpression('/if \(DomainMOD\\\\Subdomains::isAvailable\((\$pdo)?\)\) echo \$form->showDropdownOption\(DomainMOD\\\\SubdomainBulk::ACTION, _\(\'Add Subdomains\'\), \$action\);/', $source, $file);
            $this->assertStringContainsString('Location: ' . $target, $source, $file);
        }
    }

    // Apply

    private function generation()
    {
        if (!defined('DIR_TEMP')) define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-generation-' . bin2hex(random_bytes(4)));
        if (!is_dir(DIR_TEMP)) @mkdir(DIR_TEMP, 0700, true);
        if (!is_dir(DIR_TEMP) || !is_writable(DIR_TEMP)) $this->markTestSkipped('No writable temp folder');
        $current = RestoreGeneration::current();
        if ($current === null) $this->markTestSkipped('No restore generation');
        return $current;
    }

    private function addRows()
    {
        return array(
            array('name' => 'a.example.org', 'domain_id' => 3, 'domain' => 'example.org', 'candidates' => array(2, 3)),
            array('name' => 'a.example.com', 'domain_id' => 1, 'domain' => 'example.com', 'candidates' => array(1)));
    }

    private function settings($ip = null)
    {
        return array('ip' => $ip, 'services' => array());
    }

    // The position of the first statement with $text, failing when there's none
    private function position(RecordingPdo $pdo, $text)
    {
        foreach ($pdo->log as $i => $entry) {
            if (strpos($entry['sql'], $text) !== false) return $i;
        }
        $this->fail('No statement with ' . $text);
    }

    public function testARestoreSinceThePreviewWritesNothingAndTakesNoLock()
    {
        $this->generation();
        $pdo = $this->store();
        $result = (new Subdomains($pdo))->addMany($this->addRows(), $this->settings(), 1, '', 1, str_repeat('0f', 16));
        $this->assertSame('changed_generation', $result['status']);
        $this->assertSame(array(), $pdo->log);
    }

    public function testALockThatIsntFreeIsBusy()
    {
        $generation = $this->generation();
        $pdo = $this->store(array('GET_LOCK' => array(array(array('got' => 0)))));
        $this->assertSame('busy', (new Subdomains($pdo))->addMany($this->addRows(), $this->settings(), 1, '', 1, $generation)['status']);
        $this->assertSame(array(), $pdo->statementsWith('START TRANSACTION'));
        $this->assertSame(array(), $pdo->statementsWith('RELEASE_LOCK'));

        // The hostname lock taken but not the hosting lock: the hostname lock is released
        $pdo = $this->store(array('GET_LOCK' => function ($sql, $params) {
            return array(array('got' => $params['lock_name'] === Subdomains::lockName() ? 1 : 0));
        }));
        $this->assertSame('busy', (new Subdomains($pdo))->addMany($this->addRows(), $this->settings(), 1, '', 1, $generation)['status']);
        $this->assertSame(array(), $pdo->statementsWith('START TRANSACTION'));
        $released = $pdo->statementsWith('RELEASE_LOCK');
        $this->assertCount(1, $released);
        $this->assertSame(Subdomains::lockName(), $released[0]['params']['lock_name']);
    }

    // The hostname lock, then the hosting lock, then the transaction, then every candidate row, in id order
    public function testTheLocksComeInOrderAndEveryCandidateRowIsLocked()
    {
        $generation = $this->generation();
        $pdo = $this->store(array('FROM ip_addresses' => array(array())));
        $result = (new Subdomains($pdo))->addMany($this->addRows(), $this->settings(array('id' => 5, 'name' => 'Web', 'ip' => '192.0.2.1')), 1, '', 1, $generation);

        $this->assertSame(array('errors', array('new_ip_id' => Subdomains::ipGoneMessage())), array($result['status'], $result['errors']));
        $locks = $pdo->statementsWith('GET_LOCK');
        $this->assertSame(Subdomains::lockName(), $locks[0]['params']['lock_name']);
        $this->assertSame(\DomainMOD\Hosting::lockName(), $locks[1]['params']['lock_name']);
        $this->assertLessThan($this->position($pdo, 'START TRANSACTION'), $this->position($pdo, 'REPEATABLE READ'));
        $this->assertLessThan($this->position($pdo, 'FROM domains WHERE id IN'), $this->position($pdo, 'START TRANSACTION'));
        $this->assertStringContainsString('WHERE id IN (1,2,3) ORDER BY id FOR UPDATE', $pdo->statementsWith('FROM domains WHERE id IN')[0]['sql']);
        $this->assertStringContainsString('LOCK IN SHARE MODE', $pdo->statementsWith('FROM ip_addresses')[0]['sql']);
        $this->assertSame(array(), $pdo->statementsWith('INSERT INTO subdomains'));
        $this->assertSame('ROLLBACK', $pdo->log[count($pdo->log) - 3]['sql']);
        $this->assertCount(2, $pdo->statementsWith('RELEASE_LOCK'));
    }

    public function testAnythingChangedSinceThePreviewWritesNothing()
    {
        $generation = $this->generation();
        $cases = array(
            'a candidate row deleted' => function () {
                unset($this->domains[2]);
            },
            'a candidate row renamed' => function () {
                $this->domains[2][0] = 'renamed.org';
            },
            'another row with the name' => function () {
                $this->domains[8] = array('example.com', 1, '2027-01-01', 'Reg', 'Acme', 'acct-a');
            },
            'the hostname stored as a domain' => function () {
                $this->domains[8] = array('a.example.org', 1, '2027-01-01', 'Reg', 'Acme', 'acct-a');
            },
            'the hostname stored as a subdomain' => function () {
                $this->subdomains['a.example.com'] = 10;
            });
        $saved = array($this->domains, $this->subdomains);
        foreach ($cases as $label => $change) {
            list($this->domains, $this->subdomains) = $saved;
            $change();
            $pdo = $this->store();
            $result = (new Subdomains($pdo))->addMany($this->addRows(), $this->settings(), 1, '', 1, $generation);
            $this->assertSame('changed', $result['status'], $label);
            $this->assertSame(array(), $pdo->statementsWith('INSERT INTO subdomains'), $label);
        }
        list($this->domains, $this->subdomains) = $saved;
    }

    // Every hostname under a name is rechecked, not only the first: a more specific domain added over the second one
    // is a change
    public function testEachHostnameUnderANameIsRechecked()
    {
        $generation = $this->generation();
        $rows = array(
            array('name' => 'a.example.org', 'domain_id' => 2, 'domain' => 'example.org', 'candidates' => array(2, 3)),
            array('name' => 'b.dev.example.org', 'domain_id' => 2, 'domain' => 'example.org', 'candidates' => array(2, 3)));
        $this->domains[8] = array('dev.example.org', 1, '2027-01-01', 'Reg', 'Acme', 'acct-a');
        $pdo = $this->store();
        $this->assertSame('changed', (new Subdomains($pdo))->addMany($rows, $this->settings(), 1, '', 1, $generation)['status']);
        $this->assertSame(array(), $pdo->statementsWith('INSERT INTO subdomains'));
        unset($this->domains[8]);
    }

    public function testAGoneSettingWinsOverAChange()
    {
        $generation = $this->generation();
        unset($this->domains[2]);
        $pdo = $this->store(array('FROM ip_addresses' => array(array())));
        $result = (new Subdomains($pdo))->addMany($this->addRows(), $this->settings(array('id' => 5, 'name' => 'Web', 'ip' => '192.0.2.1')), 1, '', 1, $generation);
        $this->assertSame('errors', $result['status']);

        // A renamed IP address is a change, not an error
        $this->domains[2] = array('example.org', 1, '2027-06-01', 'Reg', 'Acme', 'acct-a');
        $pdo = $this->store(array('FROM ip_addresses' => array(array(array('id' => 5, 'name' => 'Web 2', 'ip' => '192.0.2.1')))));
        $result = (new Subdomains($pdo))->addMany($this->addRows(), $this->settings(array('id' => 5, 'name' => 'Web', 'ip' => '192.0.2.1')), 1, '', 1, $generation);
        $this->assertSame('changed', $result['status']);
    }

    // The shared connection (System::getCreationTypeId() reads it) is $pdo itself
    private function shareConnection(RecordingPdo $pdo)
    {
        (new \ReflectionProperty(\DomainMOD\Database::class, 'instance'))->setValue(null,
            \DomainMOD\Tests\Support\Instance::withoutConstructor(\DomainMOD\Database::class, array('cnxx' => $pdo)));
    }

    public function testApplyInsertsEverySubdomainAndItsLinksThenCommits()
    {
        $generation = $this->generation();
        $pdo = $this->store(array(
            'FROM creation_types' => array(array(array('id' => 3))),
            'SELECT active' => array(array(array('active' => 1))),
            'SELECT id, `name` FROM hosting_services WHERE id IN' => array(array(array('id' => 2, 'name' => 'Web'), array('id' => 4, 'name' => 'Mail'))),
            'FROM ip_addresses' => array(array(array('id' => 5, 'name' => 'Web', 'ip' => '192.0.2.1')))));
        $this->shareConnection($pdo);
        $settings = array('ip' => array('id' => 5, 'name' => 'Web', 'ip' => '192.0.2.1'), 'services' => array(4 => array('name' => 'Mail'), 2 => array('name' => 'Web')));

        $result = (new Subdomains($pdo))->addMany($this->addRows(), $settings, 0, 'A note', 7, $generation);

        $this->assertSame(array('saved', array(), array(101, 102)), array($result['status'], $result['errors'], $result['ids']));
        $inserts = $pdo->statementsWith('INSERT INTO subdomains');
        $this->assertCount(2, $inserts);
        $this->assertSame(array('a.example.org', 3, 5, 'A note', Subdomains::INACTIVE, 3, 7),
            array($inserts[0]['params']['subdomain'], $inserts[0]['params']['domain_id'], $inserts[0]['params']['ip_id'], $inserts[0]['params']['notes'],
                $inserts[0]['params']['active'], $inserts[0]['params']['creation_type_id'], $inserts[0]['params']['created_by']));
        $this->assertSame(array('a.example.com', 1, 5, 'A note', Subdomains::INACTIVE, 3, 7),
            array($inserts[1]['params']['subdomain'], $inserts[1]['params']['domain_id'], $inserts[1]['params']['ip_id'], $inserts[1]['params']['notes'],
                $inserts[1]['params']['active'], $inserts[1]['params']['creation_type_id'], $inserts[1]['params']['created_by']));
        $this->assertSame($inserts[0]['params']['insert_time'], $inserts[1]['params']['update_time']);
        // Both subdomains get both services, in one insert after the subdomains
        $links = $pdo->statementsWith('INSERT INTO subdomain_hosting_services');
        $this->assertCount(1, $links);
        $last_insert = max(array_keys(array_filter($pdo->log, function ($entry) {
            return strpos($entry['sql'], 'INSERT INTO subdomains') !== false;
        })));
        $this->assertGreaterThan($last_insert, $this->position($pdo, 'INSERT INTO subdomain_hosting_services'));
        $this->assertGreaterThan($this->position($pdo, 'INSERT INTO subdomain_hosting_services'), $this->position($pdo, 'COMMIT'));
        $params = $links[0]['params'];
        $pairs = array();
        for ($n = 0; isset($params['d' . $n]); $n++) $pairs[] = array($params['d' . $n], $params['s' . $n]);
        $this->assertSame(array(array(101, 2), array(101, 4), array(102, 2), array(102, 4)), $pairs);
        // Committed, then both locks released
        $this->assertLessThan($this->position($pdo, 'RELEASE_LOCK'), $this->position($pdo, 'COMMIT'));
        $this->assertSame(array(), $pdo->statementsWith('ROLLBACK'));
    }

    // With the Change History on, one operation is written with this action and its note, and every new subdomain gets a
    // create row whose snapshot, read after its hosting links are written and before the commit, holds its services
    public function testApplyRecordsACreateSnapshotOfEverySubdomainBeforeTheCommit()
    {
        $generation = $this->generation();
        $links = array();
        $pdo = $this->store(array(
            'FROM creation_types' => array(array(array('id' => 3))),
            'SELECT active' => array(array(array('active' => 1))),
            'SELECT id, `name` FROM hosting_services WHERE id IN' => array(array(array('id' => 2, 'name' => 'Web'))),
            'INSERT INTO subdomain_hosting_services' => function ($sql, $params) use (&$links) {
                for ($n = 0; isset($params['d' . $n]); $n++) $links[] = array($params['d' . $n], $params['s' . $n]);
                return array();
            },
            // The new rows as they'll be committed, and their links as written above
            'FROM subdomains AS i' => function ($sql) {
                preg_match('/i\.id IN \(([0-9,]+)\)/', $sql, $m);
                $rows = array();
                foreach (explode(',', $m[1]) as $id) {
                    $rows[] = array('item_id' => (int) $id, 'item_name' => 'host' . $id . '.example.com', 'item_fee_id' => 0,
                        'v0' => 'host' . $id . '.example.com', 'v1' => 1, 'v2' => 0, 'v3' => 1, 'v4' => 'A note', 'v4h' => hash('sha256', 'A note'),
                        'v4l' => 6, 'v4b' => 6, 'x_creation_type_id' => 3, 'x_created_by' => 7, 'x_insert_time' => '2026-12-05 12:00:00');
                }
                return $rows;
            },
            // Only the links of the subdomains the read asks for
            'FROM subdomain_hosting_services' => function ($sql) use (&$links) {
                preg_match('/subdomain_id IN \(([0-9,]+)\)/', $sql, $m);
                $ids = array_map('intval', explode(',', $m[1]));
                $rows = array();
                foreach ($links as $link) {
                    if (in_array($link[0], $ids, true)) $rows[] = array('subdomain_id' => $link[0], 'service_id' => $link[1]);
                }
                return $rows;
            }));
        $this->shareConnection($pdo);
        $history = new \ReflectionProperty(\DomainMOD\ChangeHistory::class, 'available');
        $was = $history->getValue();
        $history->setValue(null, array(spl_object_id($pdo) => true));
        try {
            $result = (new Subdomains($pdo))->addMany($this->addRows(), array('ip' => null, 'services' => array(2 => array('name' => 'Web'))),
                1, 'A note', 7, $generation);
        } finally {
            $history->setValue(null, $was);
        }

        $this->assertSame('saved', $result['status']);
        $operation = $pdo->statementsWith('INSERT INTO change_operations');
        $this->assertCount(1, $operation);
        $this->assertSame(array(\DomainMOD\ChangeHistory::SOURCE_BULK, SubdomainBulk::HISTORY_ACTION, 7, 'A note'),
            array($operation[0]['params']['source'], $operation[0]['params']['action'], $operation[0]['params']['user_id'], $operation[0]['params']['note']));
        // One create row for each new subdomain (each row's values after the operation id: its type, id, name, change
        // type, ..., snapshot), each snapshot with the service linked to it
        $history_rows = $pdo->statementsWith('INSERT INTO change_history');
        $this->assertCount(1, $history_rows);
        $params = $history_rows[0]['params'];
        $created = array();
        for ($row = 0; isset($params[$row * 18 + 1]); $row++) {
            $base = $row * 18 + 1;
            $this->assertSame(array('subdomain', 'create'), array($params[$base + 1], $params[$base + 4]));
            $created[] = $params[$base + 2];
            $this->assertStringContainsString('Web', $params[$base + 12]);
        }
        $this->assertSame(array(101, 102), $created);
        $this->assertLessThan($this->position($pdo, 'INSERT INTO change_history'), $this->position($pdo, 'INSERT INTO subdomain_hosting_services'));
        $this->assertLessThan($this->position($pdo, 'COMMIT'), $this->position($pdo, 'INSERT INTO change_history'));
    }

    // At Apply, a chosen service that's gone or cancelled since the preview is an error under its field, and one that's
    // been renamed is a change, and none of them writes anything
    public function testApplyRechecksTheServices()
    {
        $generation = $this->generation();
        $settings = array('ip' => null, 'services' => array(2 => array('name' => 'Web')));
        $cases = array(
            'gone' => array(array('SELECT active' => array(array())), 'errors', \DomainMOD\Hosting::serviceGoneMessage()),
            'cancelled' => array(array('SELECT active' => array(array(array('active' => \DomainMOD\Hosting::CANCELLED)))), 'errors',
                \DomainMOD\Hosting::serviceCancelledMessage()),
            'renamed' => array(array('SELECT active' => array(array(array('active' => 1))),
                'SELECT id, `name` FROM hosting_services WHERE id IN' => array(array(array('id' => 2, 'name' => 'Web 2')))), 'changed', null));
        foreach ($cases as $label => list($answers, $status, $message)) {
            $pdo = $this->store($answers);
            $result = (new Subdomains($pdo))->addMany($this->addRows(), $settings, 1, '', 1, $generation);
            $this->assertSame($status, $result['status'], $label);
            if ($message !== null) $this->assertSame(array(\DomainMOD\DomainHostingLinks::FIELD => $message), $result['errors'], $label);
            $this->assertSame(array(), $pdo->statementsWith('INSERT INTO'), $label);
            // The service checked is the one chosen
            $this->assertSame(2, $pdo->statementsWith('SELECT active')[0]['params']['service_id'], $label);
            foreach ($pdo->statementsWith('FROM hosting_services WHERE id IN') as $read) $this->assertStringContainsString('WHERE id IN (2)', $read['sql'], $label);
            $this->assertNotEmpty($pdo->statementsWith('ROLLBACK'), $label);
            $this->assertCount(2, $pdo->statementsWith('RELEASE_LOCK'), $label);
        }
    }

    // A failed insert part way through rolls everything back and is thrown (a duplicate isn't a busy apply)
    public function testAFailedInsertRollsBackTheWholeBatch()
    {
        $generation = $this->generation();
        $error = new \PDOException('duplicate');
        $error->errorInfo = array('23000', 1062, 'Duplicate entry');
        $count = 0;
        $pdo = $this->store(array(
            'FROM creation_types' => array(array(array('id' => 3))),
            'INSERT INTO subdomains' => function () use (&$count, $error) {
                if (++$count === 2) throw $error;
                return array();
            }));
        $this->shareConnection($pdo);
        try {
            (new Subdomains($pdo))->addMany($this->addRows(), $this->settings(), 1, '', 1, $generation);
            $this->fail('Expected the error');
        } catch (\PDOException $e) {
            $this->assertSame(1062, $e->errorInfo[1]);
        }
        $this->assertSame(2, $count);
        $this->assertSame(array(), $pdo->statementsWith('COMMIT'));
        $this->assertNotEmpty($pdo->statementsWith('ROLLBACK'));
        $this->assertCount(2, $pdo->statementsWith('RELEASE_LOCK'));
        // Rolled back before either lock is released
        $this->assertLessThan($this->position($pdo, 'RELEASE_LOCK'), $this->position($pdo, 'ROLLBACK'));
    }

    public function testADeadlockOrLockWaitTimeoutIsBusy()
    {
        $generation = $this->generation();
        foreach (array(1213, 1205) as $code) {
            $error = new \PDOException('lock');
            $error->errorInfo = array('40001', $code, 'lock');
            $pdo = $this->store(array('FROM domains WHERE id IN' => $error));
            $this->assertSame('busy', (new Subdomains($pdo))->addMany($this->addRows(), $this->settings(), 1, '', 1, $generation)['status']);
            $this->assertNotEmpty($pdo->statementsWith('ROLLBACK'));
            $this->assertCount(2, $pdo->statementsWith('RELEASE_LOCK'));
        }

        $error = new \PDOException('other');
        $error->errorInfo = array('HY000', 2006, 'gone away');
        $pdo = $this->store(array('FROM domains WHERE id IN' => $error));
        try {
            (new Subdomains($pdo))->addMany($this->addRows(), $this->settings(), 1, '', 1, $generation);
            $this->fail('Expected the error');
        } catch (\PDOException $e) {
            $this->assertNotEmpty($pdo->statementsWith('ROLLBACK'));
            $this->assertCount(2, $pdo->statementsWith('RELEASE_LOCK'));
        }
    }

} //@formatter:on
