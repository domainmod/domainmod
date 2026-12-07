<?php
/**
 * /tests/Unit/DomainStatusDateSitesTest.php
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
namespace DomainMOD\Tests\Unit;

use DomainMOD\DomainLedger;
use PHPUnit\Framework\TestCase;

/*
 * A safety net for the domains' status date (5.01.0, see the Profit and Loss plan, section 3.5): every insert of a domain
 * sets status_date, and every update that sets a domain's status also sets status_date and raises status_revision, so a
 * new write site can't leave an old closing date behind
 */
class DomainStatusDateSitesTest extends TestCase
{
    // Folders and files whose writes aren't the app's own: libraries, tests, private notes, the installer (which creates
    // the columns), and the past database updates
    const SKIPPED = array('vendor/', 'tests/', '.data/', 'theme/', 'locales/', 'install/', '_includes/updates/');

    private static function files()
    {
        $root = dirname(__DIR__, 2);
        $files = array();
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') continue;
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            foreach (self::SKIPPED as $folder) {
                if (strpos($path, $folder) === 0) continue 2;
            }
            $files[$path] = file_get_contents($file->getPathname());
        }
        ksort($files);
        return $files;
    }

    // Each statement's text, from its keyword to the end of the prepare() call, with where it starts
    private static function statements($source, $pattern)
    {
        preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);
        $found = array();
        foreach ($matches[0] as $match) {
            $end = strpos($source, '");', $match[1]);
            $found[$match[1]] = substr($source, $match[1], ($end === false ? strlen($source) : $end) - $match[1]);
        }
        return $found;
    }

    public function testEveryDomainInsertSetsTheStatusDate(): void
    {
        $sites = array();
        foreach (self::files() as $path => $source) {
            foreach (self::statements($source, '/INSERT INTO\s+domains\b(?!_)/') as $at => $statement) {
                $where = $path . ':' . (substr_count(substr($source, 0, $at), "\n") + 1);
                $sites[] = $path;
                $this->assertStringContainsString('DomainLedger::insertColumns(', $statement, $where);
                $this->assertStringContainsString('DomainLedger::insertValues(', $statement, $where);
                $this->assertStringContainsString('DomainLedger::bindInsert(', substr($source, $at), $where);
            }
        }
        // the add page, the Bulk Updater's Add Domains, the queue's edit page and its import, and the CSV Importer's add
        $this->assertSame(array('bulk/main/index.php', 'classes/DomainMOD/Domain.php', 'classes/DomainMOD/DomainQueue.php',
            'domains/add.php', 'queue/edit/index.php'), array_values(array_unique($sites)));
    }

    public function testEveryStatusUpdateSetsTheStatusDate(): void
    {
        $sites = 0;
        foreach (self::files() as $path => $source) {
            foreach (self::statements($source, '/UPDATE\s+domains\b(?!_)/') as $at => $statement) {
                $set = preg_split('/\bWHERE\b/', $statement)[0];
                if (!preg_match('/\bactive\s*=/', $set)) continue;
                $where = $path . ':' . (substr_count(substr($source, 0, $at), "\n") + 1);
                $sites++;
                if (strpos($set, 'DomainLedger::statusSql(') !== false) {
                    $this->assertStringContainsString('DomainLedger::bindStatus(', substr($source, $at, 3000), $where);
                    // and before active, so its CASEs see the old status
                    $this->assertLessThan(preg_match('/\bactive\s*=/', $set, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : 0,
                        strpos($set, 'DomainLedger::statusSql('), $where);
                } else {
                    // Edit Domain works out both columns itself, under the domain's lock
                    $this->assertSame('domains/edit.php', $path, $where);
                    $this->assertMatchesRegularExpression('/status_date = :new_status_date,\s+status_revision = :new_status_revision,/', $set, $where);
                }
            }
        }
        $this->assertGreaterThanOrEqual(15, $sites);
    }

    // The SET fragment: a new status date and a raised revision only for domains whose status really changes (or that
    // the action books for), each use of the new status with its own placeholder
    public function testTheSetFragment(): void
    {
        $sql = DomainLedger::statusSetSql();
        $this->assertStringContainsString('status_date = CASE WHEN active <> :status_check THEN :status_today ELSE status_date END', $sql);
        $this->assertStringContainsString('status_revision = CASE WHEN active <> :revision_check THEN status_revision + 1 ELSE status_revision END', $sql);
        $this->assertStringContainsString('OR (id IN (1, 2))', DomainLedger::statusSetSql('id IN (1, 2)'));
        $this->assertSame(array('status_check' => 10, 'revision_check' => 10, 'status_today' => '2026-12-06'), DomainLedger::statusParams('10', '2026-12-06'));
        // Without the columns (an older database, or one whose columns are misshapen) nothing is added
        $this->assertSame('', DomainLedger::statusSql(new \DomainMOD\Tests\Support\RecordingPdo()));
        $this->assertSame('', DomainLedger::insertColumns(new \DomainMOD\Tests\Support\RecordingPdo()));
    }

} //@formatter:on
