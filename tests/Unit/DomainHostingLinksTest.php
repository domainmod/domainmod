<?php
/**
 * /tests/Unit/DomainHostingLinksTest.php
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

use DomainMOD\ChangeHistoryListColumns;
use DomainMOD\Database;
use DomainMOD\DomainHostingLinks;
use DomainMOD\DomainList;
use DomainMOD\ListQuery;
use DomainMOD\Tests\Support\FakeDatabase;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\QuotingPdo;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * A domain's hosting services (DomainHostingLinks, from the 5.0.0 update): the posted lists, the reads and writes'
 * SQL, the limit, the Change History's stored values, the column drop, the Domains list's search and rows, and the
 * update block's draft. The rows themselves are checked against a database before a release, not here.
 */
class DomainHostingLinksTest extends TestCase
{
    protected function tearDown(): void
    {
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, null);
        DomainHostingLinks::forgetAvailability();
    }

    // Only the 5.0.0 database has the link table, and a database that can't be asked counts as no
    public function testTheLinksComeWithTheUpdate()
    {
        foreach (array('4.27.0' => false, '5.0.0' => true, '5.0.01' => true, '5.01.0' => true) as $version => $available) {
            DomainHostingLinks::forgetAvailability();
            $this->assertSame($available, DomainHostingLinks::isAvailable(new FakeDatabase(array('SELECT db_version' => $version))), $version);
        }
        DomainHostingLinks::forgetAvailability();
        $this->assertFalse(DomainHostingLinks::isAvailable(new FakeDatabase(array('SELECT db_version' => new \PDOException('no settings')))));
        DomainHostingLinks::forgetAvailability();
        $this->assertFalse(DomainHostingLinks::isAvailable());
    }

    // A posted list: whole numbers only, sorted, without duplicates or zeros, and anything else refused (null)
    public function testPostedIds()
    {
        $this->assertSame(array(), DomainHostingLinks::postedIds(null));
        $this->assertSame(array(), DomainHostingLinks::postedIds(''));
        $this->assertSame(array(), DomainHostingLinks::postedIds(array('0', '')));
        $this->assertSame(array(3, 12), DomainHostingLinks::postedIds(array('12', '3', ' 12 ', 3)));
        $this->assertSame(array(7), DomainHostingLinks::postedIds('7'));
        foreach (array(array('1.5'), array('-2'), array('07'), array('x'), array(array('4')), array('12345678901'), array(true)) as $bad) {
            $this->assertNull(DomainHostingLinks::postedIds($bad), json_encode($bad));
        }
        $this->assertTrue(DomainHostingLinks::sameIds(array(3, '9'), array(9, 3, 3)));
        $this->assertFalse(DomainHostingLinks::sameIds(array(3), array(3, 9)));
        $this->assertSame(array(2, 5), DomainHostingLinks::sortedIds(array('5', 0, -1, 2, 5)));
    }

    // set() adds what's missing and deletes the rest, only for that domain, and refuses a set over the limit that adds a
    // service
    public function testSetWritesOnlyTheDifference()
    {
        $pdo = new RecordingPdo();
        $links = new DomainHostingLinks($pdo);

        $this->assertFalse($links->set(7, array(3, 5), array(5, 3), '2026-11-25 10:00:00'));
        $this->assertSame(array(), $pdo->log);

        $this->assertTrue($links->set(7, array(3, 9), array(3, 5), '2026-11-25 10:00:00'));
        $this->assertCount(2, $pdo->log);
        $this->assertSame("DELETE FROM domain_hosting_services WHERE domain_id = 7 AND service_id IN (5)",
            preg_replace('/\s+/', ' ', trim($pdo->log[0]['sql'])));
        $this->assertStringContainsString('INSERT INTO domain_hosting_services', $pdo->log[1]['sql']);
        $this->assertSame(array('d0' => 7, 's0' => 9, 't0' => '2026-11-25 10:00:00'), $pdo->log[1]['params']);

        // A domain already over the limit (from a restored dump) can still lose services, but never gain one
        $over = range(1, DomainHostingLinks::MAX_SERVICES + 2);
        $this->assertTrue($links->set(7, array_slice($over, 1), $over, '2026-11-25 10:00:00'));
        $this->assertFalse(DomainHostingLinks::overLimit(array_slice($over, 1), $over));
        $this->assertTrue(DomainHostingLinks::overLimit(array_merge(array_slice($over, 1), array(99)), $over));
        $this->assertFalse(DomainHostingLinks::overLimit(range(1, DomainHostingLinks::MAX_SERVICES), array()));

        $this->expectException(\InvalidArgumentException::class);
        $links->set(7, range(1, DomainHostingLinks::MAX_SERVICES + 1), array(), '2026-11-25 10:00:00');
    }

    // setMany() deletes and inserts every domain's difference in chunked statements, and refuses the whole batch before
    // writing when a domain would break the limit
    public function testSetManyWritesTheDifferencesTogether()
    {
        $pdo = new RecordingPdo();
        $links = new DomainHostingLinks($pdo);
        $this->assertSame(array(7, 9), $links->setMany(array(7 => array(array(2), array(1)), 8 => array(array(3), array(3)),
            9 => array(array(2, 4), array(4))), '2026-11-25 10:00:00'));
        $this->assertCount(2, $pdo->log);
        $this->assertSame('DELETE FROM domain_hosting_services WHERE (domain_id, service_id) IN ((7, 1))', $pdo->log[0]['sql']);
        $this->assertSame(array('d0' => 7, 's0' => 2, 't0' => '2026-11-25 10:00:00', 'd1' => 9, 's1' => 2,
            't1' => '2026-11-25 10:00:00'), $pdo->log[1]['params']);

        $pdo = new RecordingPdo();
        $links = new DomainHostingLinks($pdo);
        try {
            $links->setMany(array(7 => array(array(1), array()), 8 => array(range(1, DomainHostingLinks::MAX_SERVICES + 1), array())), '2026-11-25 10:00:00');
            $this->fail('A batch over the limit was written');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(array(), $pdo->log);
        }
    }

    // add() skips domains that already have the service, and refuses a domain that would go over the limit; remove()
    // and deleteForDomains() delete only the rows they're asked to
    public function testAddRemoveAndDelete()
    {
        $pdo = new RecordingPdo();
        $links = new DomainHostingLinks($pdo);
        $current = array(1 => array(4), 2 => array(), 3 => range(10, 10 + DomainHostingLinks::MAX_SERVICES - 2));
        $this->assertSame(array(2, 3), $links->add(array(3, 1, 2), 4, $current, '2026-11-25 10:00:00'));
        $insert = $pdo->statementsWith('INSERT INTO domain_hosting_services');
        $this->assertCount(1, $insert);
        $this->assertSame(array(2, 4, 3, 4), array($insert[0]['params']['d0'], $insert[0]['params']['s0'], $insert[0]['params']['d1'],
            $insert[0]['params']['s1']));

        $links->remove(array(2, 1), 4);
        $remove = $pdo->statementsWith('DELETE FROM domain_hosting_services');
        $this->assertStringContainsString('AND domain_id IN (1,2)', $remove[0]['sql']);
        $this->assertSame(array('service_id' => 4), $remove[0]['params']);
        $links->deleteForDomains(array(9, 8));
        $this->assertStringContainsString('WHERE domain_id IN (8,9)', end($pdo->log)['sql']);

        $full = array(5 => range(1, DomainHostingLinks::MAX_SERVICES));
        // A service the domain already has is fine at the limit
        $this->assertSame(array(), $links->add(array(5), 1, $full, '2026-11-25 10:00:00'));
        $this->expectException(\InvalidArgumentException::class);
        $links->add(array(5), 99, $full, '2026-11-25 10:00:00');
    }

    // Writers lock the domains in id order, then the link rows with FOR UPDATE on the link table alone
    public function testTheLockOrder()
    {
        $pdo = new RecordingPdo(array('FROM domains' => array(array(array('id' => 2), array('id' => 5))),
            'FROM domain_hosting_services' => array(array(array(5, 9), array(5, 3)))));
        $links = new DomainHostingLinks($pdo);
        $this->assertSame(array(2, 5), $links->lockDomains(array(5, 2, 2)));
        $this->assertStringContainsString("WHERE id IN (2,5)\n                ORDER BY id\n                FOR UPDATE", $pdo->log[0]['sql']);
        $this->assertSame(array(2 => array(), 5 => array(9, 3)), $links->lockedForDomains(array(5, 2)));
        $sql = $pdo->log[1]['sql'];
        $this->assertStringContainsString('FROM domain_hosting_services', $sql);
        $this->assertStringContainsString('FOR UPDATE', $sql);
        $this->assertStringNotContainsString('hosting_services AS', $sql);
    }

    // The Change History's values: sorted ids, and the names at the time in name order, cut to 255 characters on a
    // whole name with "and N more", a service that's gone by its id, and an empty set as nothing (shown as None)
    public function testTheHistoryValue()
    {
        $this->assertSame(array('3,9', 'Mail, Web'), DomainHostingLinks::historyValue(array(9, 3), array(3 => 'Web', 9 => 'Mail')));
        $this->assertSame(array('4', '#4'), DomainHostingLinks::historyValue(array(4), array()));
        $this->assertSame(array('', ''), DomainHostingLinks::historyValue(array(), array()));

        $names = array();
        foreach (range(1, 10) as $id) $names[$id] = sprintf('Service %02d ', $id) . str_repeat('x', 30);
        list($value, $display) = DomainHostingLinks::historyValue(array_keys($names), $names);
        $this->assertSame('1,2,3,4,5,6,7,8,9,10', $value);
        $this->assertLessThanOrEqual(255, mb_strlen($display, 'UTF-8'));
        $this->assertMatchesRegularExpression('/, and \d+ more$/', $display);
        $this->assertStringStartsWith('Service 01', $display);
        // One name too long on its own is cut on a character boundary
        $long = DomainHostingLinks::displayList(array(str_repeat('é', 300), 'b'), 255);
        $this->assertLessThanOrEqual(255, mb_strlen($long, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($long, 'UTF-8'));
        $this->assertStringEndsWith(', and 1 more', $long);
    }

    // The history shows a domain's Hosting Services as the names at the time, None for no services, and old Hosting
    // Service rows as they were
    public function testTheHistoryShowsHostingServices()
    {
        $columns = Instance::withoutConstructor(ChangeHistoryListColumns::class, array('unsanitize' => new \DomainMOD\Unsanitize()));
        $this->assertSame('Mail, Web', $columns->valueText('domain', 'services', '3,9', 'Mail, Web'));
        $this->assertSame('None', $columns->valueText('domain', 'services', '', ''));
        $this->assertSame('None', $columns->valueText('domain', 'service_id', '0', ''));
        $names = ChangeHistoryListColumns::fieldNames('domain');
        $this->assertSame('Hosting Services', $names['services']);
        $this->assertSame('Hosting Service', $names['service_id']);
        // The What Changed filter's one choice matches both
        $list = file_get_contents(DIR_ROOT . '/classes/DomainMOD/ChangeHistoryList.php');
        $this->assertStringContainsString("\$sql .= \" AND ch.field IN ('services', 'service_id')\";", $list);
        $history = file_get_contents(DIR_ROOT . '/history/index.php');
        $this->assertStringContainsString("if (\$field_type === 'domain' && \$field_code === 'service_id') continue;", $history);
    }

    // The column drop names every index whose only column is service_id, whatever its name, and nothing else
    public function testTheColumnDrop()
    {
        $pdo = new RecordingPdo(array("COLUMN_NAME = 'service_id'" => array(array(array('n' => 1))),
            'INFORMATION_SCHEMA.STATISTICS' => array(array(array('PRIMARY', 'id'), array('service_id_hosting', 'service_id'),
                array('shared', 'service_id'), array('shared', 'account_id'), array('domain', 'domain')))));
        $this->assertSame('ALTER TABLE `domains` DROP INDEX `service_id_hosting`, DROP `service_id`', DomainHostingLinks::dropColumnSql($pdo));
        $gone = new RecordingPdo(array("COLUMN_NAME = 'service_id'" => array(array(array('n' => 0)))));
        $this->assertSame('', DomainHostingLinks::dropColumnSql($gone));
    }

    // The search box's 'exists' kind: each word's group gets the subquery with its own bound value, as names are stored
    public function testTheSearchMatchesAnyServiceName()
    {
        $list = new DomainList(new QuotingPdo(), 1, array());
        $search = $list->searchSql(array(array('text' => 'R&D', 'negate' => false), array('text' => 'mail', 'negate' => true)),
            array('lower' => array('d.domain'), 'typed' => array(), 'encoded' => array(), 'exists' => array("EXISTS (SELECT 1 WHERE x LIKE :word ESCAPE '\\\\')")));
        $this->assertStringContainsString("EXISTS (SELECT 1 WHERE x LIKE :sw1 ESCAPE '\\\\')", $search['sql']);
        $this->assertStringContainsString(" AND NOT (d.domain LIKE :sw", $search['sql']);
        $this->assertSame('%R&amp;D%', $search['params']['sw1']);
        $this->assertStringNotContainsString(':word', $search['sql']);
    }

    // The list reads each page's services in one query, only once the link table is there, and the export allows for
    // each row's links in its byte estimate
    public function testTheListAddsEachRowsServices()
    {
        $pdo = new RecordingPdo(array('FROM domain_hosting_services AS dhs' => array(array(array(7, 3, 'Web'), array(7, 9, 'Mail')))));
        $list = new class($pdo, 1, array()) extends DomainList {
            public function linksAvailable()
            {
                return true;
            }

            public function bytes()
            {
                return $this->rowBytesSql();
            }
        };
        $rows = $list->attachServices(array((object) array('id' => 7), (object) array('id' => 8)));
        $this->assertSame(array(array('id' => 3, 'name' => 'Web'), array('id' => 9, 'name' => 'Mail')), $rows[0]->service_names);
        $this->assertSame(array(), $rows[1]->service_names);
        $this->assertCount(1, $pdo->log);
        $this->assertStringContainsString('WHERE dhs.domain_id IN (7,8)', $pdo->log[0]['sql']);
        $this->assertStringContainsString('(SELECT COUNT(*) FROM domain_hosting_services AS bdh WHERE bdh.domain_id = d.id) * '
            . DomainHostingLinks::EXPORT_BYTES_PER_LINK, $list->bytes());

        $before = new DomainList(new RecordingPdo(), 1, array());
        $row = (object) array('id' => 7);
        $this->assertSame(array($row), $before->attachServices(array($row)));
        $this->assertObjectNotHasProperty('service_names', $row);
    }

    // recordServicesMany() writes one row per domain whose set changed (none for one that didn't, or for a domain created
    // in the action), reading the services' and domains' names once for the whole batch and inserting the rows together
    public function testTheBulkHistoryIsWrittenInOneBatch()
    {
        $pdo = new class(array(
            'FROM hosting_services WHERE id IN' => array(array(array('id' => 1, 'name' => 'Web'), array('id' => 2, 'name' => 'Mail'))),
            'FROM domains WHERE id IN' => array(array(array('id' => 7, 'domain' => 'a.com'), array('id' => 9, 'domain' => 'c.com'))))) extends RecordingPdo {
            public function lastInsertId(?string $name = null): string|false
            {
                return '1';
            }
        };
        $op = new \DomainMOD\ChangeHistoryOperation($pdo, true, \DomainMOD\ChangeHistory::SOURCE_BULK, 0, 'bulk_AWH');
        $op->recordServicesMany(array(7 => array(array(1), array(1, 2)), 8 => array(array(3), array(3)), 9 => array(array(), array(2))));

        $this->assertCount(1, $pdo->statementsWith('FROM hosting_services WHERE id IN'));
        $this->assertCount(1, $pdo->statementsWith('FROM domains WHERE id IN'));
        $this->assertSame(array(), $pdo->statementsWith('FROM domains WHERE id = :id'));
        $inserts = $pdo->statementsWith('INSERT INTO change_history');
        $this->assertCount(1, $inserts);
        $values = array_values($inserts[0]['params']);
        $this->assertContains('a.com', $values);
        $this->assertContains('c.com', $values);
        $this->assertContains('Web', $values);
        $this->assertContains('Mail, Web', $values);
        $this->assertNotContains(8, $values);
    }

    // The update block (its draft until the release's version bump, then the block in the update file): the table
    // dropped and created before the transaction, the links copied inside it (only to services that exist), the version
    // written, and the column dropped after the commit
    public function testTheUpdateBlockDraft()
    {
        $draft = DIR_ROOT . '/.data/release/v5.0.0/v5.0.0-db/update-block.php';
        $updates = (string) file_get_contents(DIR_ROOT . '/_includes/updates/4.24.02-current.inc.php');
        $start = strpos($updates, "if (\$current_db_version === '4.27.0') {");
        if ($start !== false) {
            // Only the 4.27.0 block, up to the next version's block if there is one (the dev preview, or a later release),
            // even if an old local draft is still there
            $block = substr($updates, $start);
            $next = strpos($block, "if (\$current_db_version === '", 1);
            if ($next !== false) $block = substr($block, 0, $next);
        } elseif (is_file($draft)) {
            $block = file_get_contents($draft);
        } else {
            // Neither yet (a copy without the draft, before the version bump)
            $this->assertFileDoesNotExist($draft);
            return;
        }
        $order = array("if (\$current_db_version === '4.27.0') {", 'DROP TABLE IF EXISTS `domain_hosting_services`',
            'CREATE TABLE IF NOT EXISTS `domain_hosting_services`', '$pdo->beginTransaction();',
            'INSERT INTO domain_hosting_services', 'JOIN hosting_services AS hs ON hs.id = d.service_id',
            '$goal->upgrade($previous_version);', '$upgrade->database($new_version);', '$pdo->commit();',
            'DomainMOD\DomainHostingLinks::dropLegacyColumn($pdo);', '$upgrade->logFailedUpgrade($old_version, $new_version, $e);');
        // The goal call is in the newest block only, so once a later block has it, the 4.27.0 block doesn't (and the
        // newest block, the last one in the file, must)
        if ($start !== false && strpos(substr($updates, $start), "if (\$current_db_version === '", 1) !== false) {
            $order = array_values(array_diff($order, array('$goal->upgrade($previous_version);')));
            $newest = substr($updates, strrpos($updates, "if (\$current_db_version === '"));
            $this->assertStringContainsString('$goal->upgrade($previous_version);', $newest);
            $this->assertSame(1, substr_count($updates, '$goal->upgrade($previous_version);'));
        }
        $at = 0;
        foreach ($order as $step) {
            $found = strpos($block, $step, $at);
            $this->assertNotFalse($found, $step);
            $at = $found + 1;
        }
        // The table matches install/go.php's, once its held change lands at the release's version bump
        $install = file_get_contents(DIR_ROOT . '/install/go.php');
        $installed = strpos($install, 'CREATE TABLE IF NOT EXISTS `domain_hosting_services`') !== false;
        foreach (array('UNIQUE KEY `domain_service` (`domain_id`, `service_id`)', 'KEY `service_domain` (`service_id`, `domain_id`)') as $key) {
            if ($installed) $this->assertStringContainsString($key, $install);
            $this->assertStringContainsString($key, $block);
            $this->assertStringContainsString($key, DomainHostingLinks::tableSql());
        }
    }
} //@formatter:on
