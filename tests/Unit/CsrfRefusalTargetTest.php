<?php
/**
 * /tests/Unit/CsrfRefusalTargetTest.php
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
 * Where a refused request goes (5.01.0 small fixes 5, from the delete plan's review): Csrf::check() keeps only a path in
 * this installation, so a Referer (a whole address) always became the Dashboard. The Domain Queue's and SSL Queue's
 * actions now go back to the queue, as each action does once it's done, and no caller hands check() the Referer.
 */
class CsrfRefusalTargetTest extends TestCase
{
    private function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    public function testTheQueueActionsGoBackToTheQueue()
    {
        $line = "    \$csrf->check(WEB_ROOT . '/queue/'); // a refused request goes back to the queue, as each action does\n";
        $this->assertSame(3, substr_count($this->source('queue/index.php'), $line));
        $this->assertSame(3, substr_count($this->source('queue/ssl/index.php'), $line));
        // Each is followed by the read-only check, whose own target is still the page the request came from
        foreach (array('queue/index.php', 'queue/ssl/index.php') as $page) {
            $this->assertSame(3, substr_count($this->source($page), $line . "    \$system->readOnlyCheck(\$_SERVER['HTTP_REFERER'] ?? WEB_ROOT . '/');"));
        }
    }

    public function testNoCallerHandsCheckTheReferer()
    {
        $root = dirname(__DIR__, 2);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $calls = 0;
        foreach ($iterator as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            // The app's files, without the scratch files used for trying things by hand (test.php and modules/test.php)
            if (substr($path, -4) !== '.php' || preg_match('#^(vendor|\.data|tests|\.git|temp|node_modules)/#', $path)
                || in_array($path, array('test.php', 'modules/test.php'), true)) continue;
            $source = file_get_contents($file->getPathname());
            $calls += preg_match_all('/->check\(/', $source);
            $this->assertDoesNotMatchRegularExpression('/->check\([^;]*HTTP_REFERER/', $source, $path);
        }
        $this->assertGreaterThan(50, $calls);
    }

} //@formatter:on
