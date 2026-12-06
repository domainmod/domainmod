<?php
/**
 * /tests/Unit/EditDomainSaveRetryTest.php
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
 * Edit Domain's Save is tried once more after a deadlock (1213) or a lock wait timeout (1205) on its first try (5.01.0
 * small fixes). Two Saves of different domains that each add a first listing read the same empty gap in
 * domain_listings FOR UPDATE, and the one chosen as the deadlock's victim used to show "Someone else changed this at
 * the same time" though nobody had changed that domain. Both errors roll the whole Save back, so trying again is safe,
 * and a second failure is handled as before. Checked in the page source, since the page is a script.
 */
class EditDomainSaveRetryTest extends TestCase
{
    private function save()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/domains/edit.php');
        $start = strpos($source, 'for ($save_attempt = 1; ; $save_attempt++) {');
        $this->assertNotFalse($start);
        $end = strpos($source, "\n            break;\n\n        }\n", $start);
        $this->assertNotFalse($end);
        return substr($source, $start, $end - $start + strlen("\n            break;\n\n        }\n"));
    }

    public function testTheSaveIsTriedOnceMore()
    {
        $save = $this->save();
        // Each try takes its own hosting lock and transaction, and lets the lock go in its finally
        $this->assertLessThan(strpos($save, 'try {'), strpos($save, '$hosting_locked = false;'));
        $this->assertLessThan(strpos($save, '$pdo->beginTransaction();'), strpos($save, 'DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)'));
        $this->assertStringContainsString("} finally {\n\n                if (\$hosting_locked) DomainMOD\\Hosting::unlock(\$pdo);", $save);
        // Only the first try's deadlock or lock wait timeout goes round again, after the rollback
        $retry = strpos($save, "if (!\$save_committed && \$save_attempt < 2 && \$e instanceof PDOException\n                    && in_array((int) (\$e->errorInfo[1] ?? 0), array(1205, 1213), true)) continue;");
        $this->assertNotFalse($retry);
        // (the rollback is the generic handler's own, between its catch and the retry)
        $handler = strrpos(substr($save, 0, $retry), '} catch (Exception $e) {');
        $this->assertNotFalse($handler);
        $this->assertStringContainsString("} catch (Exception \$e) {\n\n                if (\$pdo->InTransaction()) \$pdo->rollback();\n\n",
            substr($save, $handler, $retry - $handler));
        $this->assertLessThan(strpos($save, 'if (domainmod_restore_is_conflict($e)) {'), $retry);
        // Never once the Save has committed (the live DNS recompare and the fee check run after it)
        $this->assertStringContainsString("\$save_committed = false;", $save);
        $commit = strpos($save, "if (\$pdo->InTransaction()) \$pdo->commit();\n                \$save_committed = true;");
        $this->assertNotFalse($commit);
        $this->assertLessThan(strpos($save, 'DomainMOD\LiveDns::recompare($pdo, $did);'), $commit);
        // The missing fees flag is worked out inside the try but set in the session only after the commit
        $this->assertSame(1, substr_count($save, "\$_SESSION['s_missing_domain_fees']"));
        $this->assertGreaterThan($commit, strpos($save, "\$_SESSION['s_missing_domain_fees'] = \$missing_domain_fees;"));
        // A retry reads the custom fields afresh
        $this->assertStringContainsString("\$field_array = array();\n                    \$count = 0;", $save);
        // Every other way out of the try leaves the loop, once its finally has run
        $this->assertLessThan(strrpos($save, 'break;'), strrpos($save, '} finally {'));
        $this->assertSame(1, substr_count($save, 'continue;'));
    }

} //@formatter:on
