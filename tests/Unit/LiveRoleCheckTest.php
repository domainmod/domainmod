<?php
/**
 * /tests/Unit/LiveRoleCheckTest.php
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

use DomainMOD\System;
use DomainMOD\Tests\Support\FakeDatabase;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * The pages that save go by the user's role as the database has it now, not as the session cached it at sign-in:
 * System::readOnlyCheck() and checkAdminUser() use the flags authCheckResult() read on this request (see
 * System::liveAuthFlags()), so an administrator who's demoted, or a user who's made read-only, is refused on their next
 * request rather than at their next sign-in.
 */
class LiveRoleCheckTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = array();
    }

    protected function tearDown(): void
    {
        $_SESSION = array();
    }

    private function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    // A System whose database answers the sign-in check with $row (two-factor sign-in is left out, as valid)
    private function system($row, &$db = null)
    {
        $db = new FakeDatabase(array('FROM users AS u' => $row));
        $system = new class extends System {
            public function __construct()
            {
            }

            protected function twoFactorResult($user_id, $db_version)
            {
                return 'valid';
            }

            public function flagsForChecks()
            {
                return $this->liveAuthFlags();
            }
        };
        return Instance::withoutConstructor(get_class($system), array('deeb' => (object) array('cnxx' => $db)));
    }

    private function row($admin, $read_only)
    {
        return array('id' => 7, 'password' => 'the hash', 'admin' => $admin, 'read_only' => $read_only,
            'dark_mode' => null, 'db_version' => '4.28.0');
    }

    // A session that signed in as an administrator who isn't read-only
    private function adminSession()
    {
        $_SESSION = array('s_is_logged_in' => 1, 's_username' => 'admin', 's_stored_hash' => 'the hash', 's_is_admin' => 1,
            's_read_only' => '0');
    }

    public static function demotions()
    {
        return array(
            'demoted to a user' => array('0', '0', 0, 0),
            'made read-only' => array('1', '1', 1, 1),
            'demoted and made read-only' => array('0', '1', 0, 1),
        );
    }

    // The session still says administrator and not read-only, but the database says otherwise, and the checks go by
    // the database
    #[DataProvider('demotions')]
    public function testASessionMarkedAdminIsRefusedWhenTheDatabaseSaysOtherwise($admin, $read_only, $expected_admin, $expected_read_only)
    {
        $this->adminSession();
        $system = $this->system($this->row($admin, $read_only));

        $this->assertSame('valid', $system->authCheckResult());
        $this->assertSame(array('admin' => $expected_admin, 'read_only' => $expected_read_only), $system->flagsForChecks());
        // The session's cached flags are left as they were (pages that only show or hide controls still read them)
        $this->assertSame(1, $_SESSION['s_is_admin']);
        $this->assertSame('0', $_SESSION['s_read_only']);
    }

    // And the other way: an administrator the database still has as one, who isn't read-only, is let through
    public function testAnAdministratorWhoIsStillOneCanSave()
    {
        $this->adminSession();
        $system = $this->system($this->row('1', '0'));

        $this->assertSame('valid', $system->authCheckResult());
        $this->assertSame(array('admin' => 1, 'read_only' => 0), $system->flagsForChecks());
    }

    // The checks reuse the page's own sign-in check, so they cost no query of their own, and an object that hasn't
    // made one makes it once
    public function testTheChecksMakeOneQueryAtMost()
    {
        $this->adminSession();
        $system = $this->system($this->row('0', '1'), $db);
        $system->authCheckResult();
        $system->flagsForChecks();
        $system->flagsForChecks();
        $this->assertCount(1, $db->queriesWith('FROM users AS u'));

        $unchecked = $this->system($this->row('0', '1'), $db);
        $this->assertSame(array('admin' => 0, 'read_only' => 1), $unchecked->flagsForChecks());
        $unchecked->flagsForChecks();
        $this->assertCount(1, $db->queriesWith('FROM users AS u'));
    }

    // A session that isn't signed in, or whose user has gone, gets no rights at all
    public function testAnInvalidSessionHasNoRights()
    {
        $system = $this->system($this->row('1', '0'), $db);
        $this->assertSame(array('admin' => 0, 'read_only' => 1), $system->flagsForChecks());
        $this->assertCount(0, $db->queries);

        $this->adminSession();
        $gone = $this->system(false);
        $this->assertSame('invalid', $gone->authCheckResult());
        $this->assertSame(array('admin' => 0, 'read_only' => 1), $gone->flagsForChecks());
    }

    // Both helpers go by the live flags, and readOnlyCheck() no longer reads the session's flag at all
    public function testTheHelpersUseTheLiveFlags()
    {
        $class = $this->source('classes/DomainMOD/System.php');
        $read_only = substr($class, strpos($class, 'public function readOnlyCheck('), 400);
        $this->assertStringContainsString("if (\$this->liveAuthFlags()['read_only'] !== 0) {", $read_only);
        $this->assertStringNotContainsString('s_read_only', $read_only);
        $admin = substr($class, strpos($class, 'public function checkAdminUser('), 300);
        $this->assertStringContainsString("if (\$is_admin !== 1 || \$this->liveAuthFlags()['admin'] !== 1) {", $admin);
    }

    // Every page that calls a helper has made its own sign-in check on the same object first, so the helpers never
    // need a query of their own
    public function testEveryCallerChecksTheSignInFirst()
    {
        $root = dirname(__DIR__, 2);
        $missing = array();
        $callers = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            // Local scratch files for trying out classes by hand, which git ignores (as in SecurityPageTest)
            if (in_array($path, array('modules/test.php', 'test.php'), true)) continue;
            if (substr($path, -4) !== '.php' || preg_match('#^(vendor|tests|\.data|\.git|locales)/#', $path)) continue;
            if ($path === 'classes/DomainMOD/System.php') continue;
            $code = file_get_contents($file->getPathname());
            if (!preg_match_all('/(\$\w+)->(readOnlyCheck|checkAdminUser)\(/', $code, $calls, PREG_OFFSET_CAPTURE)) continue;
            foreach ($calls[1] as $call) {
                $callers++;
                $before = substr($code, 0, $call[1]);
                if (strpos($before, $call[0] . '->authCheck()') === false && strpos($before, $call[0] . '->authCheckResult()') === false) {
                    $missing[] = $path;
                }
            }
        }
        $this->assertGreaterThan(100, $callers);
        $this->assertSame(array(), array_values(array_unique($missing)));
    }
} //@formatter:on
