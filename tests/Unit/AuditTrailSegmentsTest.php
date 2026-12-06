<?php
/**
 * /tests/Unit/AuditTrailSegmentsTest.php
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
use DomainMOD\ChangeHistoryOperation;
use DomainMOD\Format;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * Segments in the audit trail (AUDIT-TRAIL-PLAN.local.md): the Save locks the segment, reads its stored list before the
 * update, and records the name, description, and notes as compared fields and the domain list as one Domains row, with
 * the counts removed and added and the first 50 of each in alphabetical order. An add is a create row and a delete a
 * delete row with its snapshot.
 */
class AuditTrailSegmentsTest extends TestCase
{
    private static function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    // The stored list (Format::formatForMysql()) decodes to the names the edit page's submission has
    public function testTheStoredListDecodesToTheSubmittedNames()
    {
        $format = Instance::withoutConstructor(Format::class);
        $names = array('example.com', 'münchen.de', 'b.org');
        $this->assertSame($names, ChangeHistory::decodeSegmentList($format->formatForMysql($names)));
        $this->assertSame(array(), ChangeHistory::decodeSegmentList(''));
        $this->assertSame(array('one.com'), ChangeHistory::decodeSegmentList("'one.com'"));
        // An unchanged Save, in another order, changes nothing
        $this->assertSame(array(array(), array()), ChangeHistory::segmentListChange($names, array_reverse($names)));
    }

    // A swap of a few domains in a large segment: the counts, and samples of at most 50 in alphabetical order
    public function testTheDomainsRowKeepsCountsAndAtMostFiftyNames()
    {
        $old = array();
        for ($n = 1; $n <= 5000; $n++) $old[] = sprintf('d%04d.com', $n);
        $new = array_merge(array_slice($old, 120), array('zz.com', 'aa.com'));

        $pdo = new class(array('FROM segments WHERE id IN' => array(array(array(7, 'Big'))))) extends RecordingPdo {
            public function lastInsertId(?string $name = null): string|false
            {
                return '9';
            }
        };
        $op = new ChangeHistoryOperation($pdo, true, ChangeHistory::SOURCE_SEGMENT, 1);
        $op->recordSegmentDomains(7, $old, $new);

        $inserts = $pdo->statementsWith('INSERT INTO change_history');
        $this->assertCount(1, $inserts);
        $values = array_values($inserts[0]['params']);
        // operation, type, id, name, change type, field, old, new, old display, new display
        $this->assertSame(array('segment', 7, 'Big', 'update', 'domains'), array_slice($values, 1, 5));
        $removed = explode("\n", $values[6]);
        $added = explode("\n", $values[7]);
        $this->assertCount(ChangeHistory::SEGMENT_SAMPLE, $removed);
        $this->assertSame('d0001.com', $removed[0]);
        $this->assertSame(array('aa.com', 'zz.com'), $added);
        $this->assertSame(array('120', '2'), array($values[8], $values[9]));

        // An unchanged list writes nothing
        $quiet = new RecordingPdo();
        (new ChangeHistoryOperation($quiet, true, ChangeHistory::SOURCE_SEGMENT, 1))->recordSegmentDomains(7, $old, array_reverse($old));
        $this->assertSame(array(), $quiet->statementsWith('INSERT INTO change_history'));
    }

    // The Save: the segment locked first, its stored list read before the update, captured and compared around it
    public function testTheSaveRecordsItsFieldsAndItsDomainList()
    {
        $edit = self::source('segments/edit.php');
        // The save's action, after the Danger Zone's delete, which comes first and starts its own
        $start = strpos($edit, "\$history_op = (new DomainMOD\\ChangeHistory(\$pdo))->start(DomainMOD\\ChangeHistory::SOURCE_SEGMENT, \$_SESSION['s_user_id']);",
            (int) strpos($edit, "\$history_op->deleting('segment', array(\$segid));"));
        $this->assertNotFalse($start);
        $lock = strpos($edit, "WHERE id = :new_segid\n                    FOR UPDATE", $start);
        $decode = strpos($edit, 'DomainMOD\ChangeHistory::decodeSegmentList($segment_row->segment)', $start);
        $capture = strpos($edit, "\$history_before = \$history_op->capture('segment', array(\$new_segid));", $start);
        $update = strpos($edit, 'UPDATE segments', $start);
        $compare = strpos($edit, '$history_op->compare($history_before);', $start);
        $domains = strpos($edit, '$history_op->recordSegmentDomains($new_segid, $history_old_domains, $domain_array);', $start);
        $finish = strpos($edit, '$history_op->finish();', $start);
        $commit = strpos($edit, '$pdo->commit();', $start);
        foreach (array($lock, $decode, $capture, $update, $compare, $domains, $finish, $commit) as $at) $this->assertNotFalse($at);
        $this->assertLessThan($decode, $lock);
        $this->assertLessThan($update, $capture);
        $this->assertLessThan($compare, $update);
        $this->assertLessThan($finish, $domains);
        $this->assertLessThan($commit, $finish);
        // The success message only after the commit
        $this->assertLessThan(strpos($edit, "sprintf(_('Segment %s updated')", $start), $commit);
    }

    // An add is a create row, and a delete writes its delete row before the segment goes
    public function testAnAddAndADeleteAreRecorded()
    {
        $add = self::source('segments/add.php');
        $this->assertStringContainsString('DomainMOD\ChangeHistory::SOURCE_SEGMENT', $add);
        $this->assertLessThan(strpos($add, "\$history_op->created('segment', \$temp_segment_id);"), strpos($add, '$temp_segment_id = $pdo->lastInsertId'));
        $this->assertLessThan(strpos($add, '$pdo->commit();'), strpos($add, '$history_op->finish();'));

        $edit = self::source('segments/edit.php');
        $delete = substr($edit, strpos($edit, 'if ($del === 1) {'));
        $this->assertLessThan(strpos($delete, 'DELETE FROM segments'), strpos($delete, "\$history_op->deleting('segment', array(\$segid));"));
        $this->assertLessThan(strpos($delete, '$pdo->commit();'), strpos($delete, '$history_op->finish();'));
    }

    // The raw list and the count the clean-up refreshes are never recorded as columns (the list is the Domains row)
    public function testTheRawListIsNeverAColumn()
    {
        $this->assertContains('segment', ChangeHistory::NEVER['segment']);
        $this->assertContains('number_of_domains', ChangeHistory::NEVER['segment']);
        $this->assertArrayNotHasKey('segment', ChangeHistory::FIELDS['segment']);
    }

} //@formatter:on
