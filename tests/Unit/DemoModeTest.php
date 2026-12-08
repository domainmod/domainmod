<?php
/**
 * /tests/Unit/DemoModeTest.php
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
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Demo mode (_includes/config-demo.inc.php). It was turned on only by a request's Host header, so a request that
 * reached the demo with any other Host value skipped every demo guard. It's turned on by the demo's own config.inc.php
 * ($demo_installation = true;) now, which a request can't change. The old host check stayed until the demo had the
 * setting, and is gone since 5.01.0, so the demo's host name alone turns nothing on. DEMO_INSTALLATION is a constant,
 * so each test runs in its own process.
 */
#[RunTestsInSeparateProcesses]
class DemoModeTest extends TestCase
{
    /*
     * Each case: the config.inc.php setting (null when it's left out), the request's Host header (null for the
     * command line, such as cron.php), and whether demo mode is on.
     */
    public static function demoCases()
    {
        return array(
            'set, demo host' => array(true, 'demo.domainmod.org', true),
            'set, another host' => array(true, '203.0.113.7', true),
            'set, a look-alike host' => array(true, 'DEMO.domainmod.org:443', true),
            'set, command line' => array(true, null, true),
            'left out, demo host' => array(null, 'demo.domainmod.org', false),
            'false, demo host' => array(false, 'demo.domainmod.org', false),
            'left out, another host' => array(null, 'domains.example.com', false),
            'left out, command line' => array(null, null, false),
            'false, another host' => array(false, 'domains.example.com', false),
            'false, command line' => array(false, null, false),
            'a string, not true' => array('true', 'domains.example.com', false),
            'one, not true' => array(1, 'domains.example.com', false),
        );
    }

    #[DataProvider('demoCases')]
    public function testDemoModeFollowsTheConfigSetting($setting, $host, $expected)
    {
        if ($host === null) {
            unset($_SERVER['HTTP_HOST']);
        } else {
            $_SERVER['HTTP_HOST'] = $host;
        }
        // As config.inc.php leaves it, in the scope config-demo.inc.php is loaded in
        if ($setting !== null) $demo_installation = $setting;

        require DIR_INC . '/config-demo.inc.php';

        $this->assertSame($expected, DEMO_INSTALLATION);
    }

    /*
     * Every page that loads config-demo.inc.php, itself or through head.inc.php, loads config.inc.php first, so the
     * setting is there when it's read
     */
    public function testEveryPageLoadsTheConfigFirst()
    {
        $files = array();
        $skip = array('.data', '.git', 'node_modules', 'temp', 'tests', 'theme', 'vendor');
        // Local scratch files for trying out classes by hand, which git ignores (as in SecurityPageTest)
        $skip_files = array('modules/test.php', 'test.php');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator(DIR_ROOT, \FilesystemIterator::SKIP_DOTS),
            function ($file, $key, $iterator) use ($skip) {
                return !($iterator->hasChildren() && in_array($file->getFilename(), $skip, true));
            }));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') continue;
            $path = $file->getPathname();
            $relative = substr($path, strlen(DIR_ROOT) + 1);
            if (in_array($relative, $skip_files, true)) continue;
            if ($relative === '_includes/head.inc.php') continue; // checked through the pages that load it
            $source = file_get_contents($path);
            $demo = false;
            foreach (array("require_once DIR_INC . '/config-demo.inc.php';", "require_once DIR_INC . '/head.inc.php';") as $load) {
                $at = strpos($source, $load);
                if ($at !== false && ($demo === false || $at < $demo)) $demo = $at;
            }
            if ($demo === false) continue;
            $files[] = $relative;
            $config = strpos($source, "require_once DIR_INC . '/config.inc.php';");
            $this->assertNotFalse($config, $relative);
            $this->assertLessThan($demo, $config, $relative);
        }
        $this->assertContains('index.php', $files);
        $this->assertContains('cron.php', $files);
        $this->assertContains('assets/registrar-accounts.php', $files);
    }

    // The setting alone decides: nothing in the file reads the request's host
    public function testTheHostHeaderIsNoLongerRead()
    {
        $source = file_get_contents(DIR_INC . '/config-demo.inc.php');
        $this->assertStringNotContainsString('HTTP_HOST', $source);
        $this->assertStringNotContainsString('demo.domainmod.org', $source);
    }

} //@formatter:on
