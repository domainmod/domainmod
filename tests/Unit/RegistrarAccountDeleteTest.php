<?php
/**
 * /tests/Unit/RegistrarAccountDeleteTest.php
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
 * Deleting a registrar account (its Danger Zone posts del=1 to assets/edit/registrar-account.php) starts its own transaction, so the read
 * snapshot the edit form is drawn in must not be open by then. 5.0.0's first build started it for every GET, including
 * the delete, so beginTransaction() threw "There is already an active transaction" and every delete gave a 500.
 */
class RegistrarAccountDeleteTest extends TestCase
{
    private function page()
    {
        return file_get_contents(dirname(__DIR__, 2) . '/assets/edit/registrar-account.php');
    }

    // The delete comes before anything that starts the snapshot, and always ends with a redirect, so the snapshot is
    // never started for a delete (each later start still skips a delete too)
    public function testTheSnapshotIsNeverStartedBeforeADelete()
    {
        $page = $this->page();
        $delete = strpos($page, "if (\$del === 1) {\n");
        $this->assertNotFalse($delete);
        $this->assertSame(0, preg_match_all('/^.*\$start_draw_snapshot\(\);$/m', substr($page, 0, $delete)));
        $end = strpos($page, "    header('Location: ' . \$edit_page);\n    exit;\n\n}\n", $delete);
        $this->assertNotFalse($end);
        $this->assertStringNotContainsString('$start_draw_snapshot();', substr($page, $delete, $end - $delete));

        // The two starts that came before the delete when it was a link still skip one
        $this->assertSame(2, preg_match_all('/^.*\$del !== 1\) \$start_draw_snapshot\(\);$/m', substr($page, $end)));
    }

    // The delete still opens its own transaction, which is what the snapshot would collide with
    public function testTheDeleteRunsInItsOwnTransaction()
    {
        $page = $this->page();
        $delete = substr($page, strpos($page, "if (\$del === 1) {\n"));
        $this->assertStringContainsString('$pdo->beginTransaction();', $delete);
        $this->assertStringContainsString('if ($draw_snapshot || $pdo->inTransaction()) return;', $page);
    }
}
