<?php
/**
 * /tests/Unit/ReadOnlyRedirectTest.php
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
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Where System::readOnlyCheck() sends a user it refuses (see System::readOnlyTarget()). A user made read-only while a
 * form was open used to be sent back to the form's own address on the next request, which ran the same check again and
 * looped until the browser gave up (ERR_TOO_MANY_REDIRECTS), and with no Referer the Location was empty. Both now go to
 * the Dashboard, with the message added once.
 */
#[RunTestsInSeparateProcesses]
class ReadOnlyRedirectTest extends TestCase
{
    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
    }

    private function target($method, $request_uri, $redirect_url)
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $request_uri;
        return Instance::withoutConstructor(System::class)->readOnlyTarget($redirect_url);
    }

    public static function targets()
    {
        return array(
            // The loop: a GET of the add page, sent back to itself
            'back to the page itself' => array('GET', '/dm/assets/add/category.php', 'http://example.test/dm/assets/add/category.php', '/dm/dashboard/'),
            'the same page and query' => array('GET', '/dm/domains/edit.php?did=4', 'https://example.test/dm/domains/edit.php?did=4', '/dm/dashboard/'),
            'the same page with several parameters' => array('GET', '/dm/assets/add/hosting-fee.php?hosting_id=5&type_id=9', 'http://example.test/dm/assets/add/hosting-fee.php?hosting_id=5&type_id=9', '/dm/dashboard/'),
            'no Referer' => array('GET', '/dm/assets/add/category.php', '', '/dm/dashboard/'),
            'no Referer on a save' => array('POST', '/dm/assets/add/category.php', '', '/dm/dashboard/'),
            // Anywhere else on the site is kept, as a path with its query, unescaped
            'the list the form came from' => array('GET', '/dm/assets/add/category.php', 'http://example.test/dm/assets/categories.php', '/dm/assets/categories.php'),
            'another record of the same page' => array('GET', '/dm/domains/edit.php?did=4', 'http://example.test/dm/domains/edit.php?did=5', '/dm/domains/edit.php?did=5'),
            'a filtered list' => array('POST', '/dm/watch/', '/dm/watch/?is_active=ALL&oid=7', '/dm/watch/?is_active=ALL&oid=7'),
            // A save is redirected to a GET, so going back to the form is fine: the GET is checked in its turn
            'a save sent back to its form' => array('POST', '/dm/assets/add/category.php', 'http://example.test/dm/assets/add/category.php', '/dm/assets/add/category.php'),
            // Never off the site, and never an address the header can't carry
            'another site' => array('GET', '/dm/assets/add/category.php', 'https://elsewhere.test/dm/domains/?x=1', '/dm/domains/?x=1'),
            'a scheme-relative address' => array('POST', '/dm/x.php', '//elsewhere.test/dm/domains/', '/dm/domains/'),
            'a path starting with two slashes' => array('POST', '/dm/x.php', 'http://example.test//elsewhere.test/phish', '/dm/dashboard/'),
            'a relative address' => array('POST', '/dm/x.php', 'javascript:alert(1)', '/dm/dashboard/'),
            'a backslash' => array('POST', '/dm/x.php', '/\\elsewhere.test', '/dm/dashboard/'),
            'outside the installation' => array('GET', '/dm/assets/add/category.php', 'http://example.test/help/', '/dm/dashboard/'),
            'a path that only starts like it' => array('GET', '/dm/assets/add/category.php', 'http://example.test/dmx/', '/dm/dashboard/'),
            'the installation itself' => array('GET', '/dm/assets/add/category.php', 'http://example.test/dm', '/dm'),
            'a parent segment' => array('GET', '/dm/assets/add/category.php', 'http://example.test/dm/../help/', '/dm/dashboard/'),
            'an encoded parent segment' => array('GET', '/dm/assets/add/category.php', 'http://example.test/dm/%2e%2e/help/', '/dm/dashboard/'),
            'a dot segment' => array('GET', '/dm/assets/add/category.php', 'http://example.test/dm/./domains/', '/dm/dashboard/'),
            'dots in a file name' => array('GET', '/dm/assets/add/category.php', 'http://example.test/dm/assets/..x.php', '/dm/assets/..x.php'),
            'a line break' => array('POST', '/dm/x.php', "/dm/x.php\r\nSet-Cookie: a=b", '/dm/dashboard/'),
        );
    }

    #[DataProvider('targets')]
    public function testARefusedUserIsNeverSentBackToTheSamePage($method, $request_uri, $redirect_url, $expected)
    {
        $this->assertSame($expected, $this->target($method, $request_uri, $redirect_url));
    }

    // The message is added once, so the save's refusal and the form's own check don't show it twice
    public function testTheMessageIsAddedOnce()
    {
        $class = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/System.php');
        $check = substr($class, strpos($class, 'public function readOnlyCheck('), 700);
        $this->assertStringContainsString("strpos(\$_SESSION['s_message_danger'], \$message) === false", $check);
        $this->assertStringContainsString("header('Location: ' . \$this->readOnlyTarget(\$redirect_url));", $check);
    }
}
