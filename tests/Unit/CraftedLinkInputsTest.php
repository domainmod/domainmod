<?php
/**
 * /tests/Unit/CraftedLinkInputsTest.php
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
use PHPUnit\Framework\TestCase;

/*
 * Values from a link or form are read only when they're strings, so a crafted request that sends an array (such as
 * ?token[]=x) is handled like a missing value instead of raising a TypeError or an "Array to string conversion"
 * warning. Sanitize::text() covers the pages that escape what they read (SanitizeTest), and the Data Warehouse's server
 * choice is in DwDisplayTest. These are the pages that read a value without escaping it.
 */
class CraftedLinkInputsTest extends TestCase
{
    // The defaults pages' 13 fields, in the order the pages read them
    const DEFAULT_FIELDS = array('new_default_category_domains', 'new_default_category_ssl', 'new_default_dns',
        'new_default_host', 'new_default_ip_address_domains', 'new_default_ip_address_ssl', 'new_default_owner_domains',
        'new_default_owner_ssl', 'new_default_registrar', 'new_default_registrar_account',
        'new_default_ssl_provider_account', 'new_default_ssl_type', 'new_default_ssl_provider');

    // Each case: the file, the statement that reads the value (a pattern), the request, the variable it sets, and any
    // variables the statement needs
    public static function reads()
    {
        return array(
            'reset link token' => array('reset.php', '/^\$reset_token = .*;$/m', '_REQUEST', 'token', 'reset_token',
                array()),
            'reset username or email' => array('reset.php', '/^\$user_identifier = .*;$/m', '_POST', 'user_identifier',
                'user_identifier', array()),
            'admin password reset username' => array('admin/users/reset-password.php', '/^\$new_username = .*;$/m',
                '_POST', 'new_username', 'new_username', array()),
            'admin password reset display' => array('admin/users/reset-password.php', '/^\$display = .*;$/m', '_POST',
                'display', 'display', array()),
            'Data Warehouse accounts domain' => array('admin/dw/list-accounts.php',
                '/^\$domain = \$_GET\[.*\n\$domain = is_string.*;$/m', '_GET', 'domain', 'domain', array()),
            'Data Warehouse zones domain' => array('admin/dw/list-zones.php',
                '/^\$domain = \$_GET\[.*\n\$domain = is_string.*;$/m', '_GET', 'domain', 'domain', array()),
            'domains/add.php expiry date' => array('domains/add.php', '/^\$new_expiry_date = .*;$/m', '_POST',
                'datepick', 'new_expiry_date', array()),
            'domains/edit.php expiry date' => array('domains/edit.php', '/^\$new_expiry_date = .*;$/m', '_POST',
                'datepick', 'new_expiry_date', array()),
            'ssl/add.php expiry date' => array('ssl/add.php', '/^\$new_expiry_date = .*;$/m', '_POST',
                'datepick', 'new_expiry_date', array()),
            'ssl/edit.php expiry date' => array('ssl/edit.php', '/^\$new_expiry_date = .*;$/m', '_POST',
                'datepick', 'new_expiry_date', array()),
            'queue/edit/index.php expiry date' => array('queue/edit/index.php', '/^\$new_expiry_date = .*;$/m', '_POST',
                'datepick', 'new_expiry_date', array()),
            'bulk/main/index.php expiry date' => array('bulk/main/index.php', '/^\$new_expiry_date = .*;$/m', '_POST',
                'datepick', 'new_expiry_date', array()),
            'sign-in password' => array('index.php', '/^\$new_password = .*;$/m',
                '_POST', 'new_password', 'new_password', array()),
            'Edit Domain TLD' => array('domains/edit.php', '/^\$new_tld = .*;$/m',
                '_POST', 'new_tld', 'new_tld', array()),
            'add DW server protocol' => array('admin/dw/add-server.php', '/^\$new_protocol = .*;$/m',
                '_POST', 'new_protocol', 'new_protocol', array()),
            'edit DW server protocol' => array('admin/dw/edit-server.php', '/^\$new_protocol = .*;$/m',
                '_POST', 'new_protocol', 'new_protocol', array()),
            'edit user language' => array('admin/users/edit.php', '/^\$new_language = .*;$/m',
                '_POST', 'new_language', 'new_language', array()),
            'installer system email' => array('install/email-system/index.php',
                '/^    \$new_system_email = trim\(is_string.*;$/m', '_POST', 'new_system_email', 'new_system_email',
                array()),
            'installer administrator field' => array('install/administrator/index.php',
                '/^        \$values\[\$field\] = .*;$/m', '_POST', 'new_admin_username', 'values',
                array('field' => 'username', 'values' => array())),
            'installer password' => array('install/administrator/index.php', '/^    \$new_password = .*;$/m', '_POST',
                'new_admin_password', 'new_password', array()),
            'installer password confirmation' => array('install/administrator/index.php',
                '/^    \$new_password_confirmation = .*?;$/ms', '_POST', 'new_admin_password_confirmation',
                'new_password_confirmation', array()),
        );
    }

    // A string is kept, and an array or no value reads as empty, with no warning
    #[DataProvider('reads')]
    public function testTheValueIsReadOnlyAsAString($file, $pattern, $global, $key, $variable, $vars)
    {
        $code = self::statement($file, $pattern);
        $empty = $variable === 'values' ? array('username' => '') : '';
        $kept = $variable === 'values' ? array('username' => 'abc') : 'abc';

        $this->assertSame($kept, self::valueAfter($code, $global, array($key => 'abc'), $variable, $vars));
        $this->assertSame($empty, self::valueAfter($code, $global, array($key => array('abc')), $variable, $vars));
        $this->assertSame($empty, self::valueAfter($code, $global, array($key => array('a' => array('b'))), $variable,
            $vars));
        $this->assertSame($empty, self::valueAfter($code, $global, array(), $variable, $vars));
    }

    // Add Domain's name: a string is normalized and kept, and an array or no value reads as empty, with no warning
    public function testAddDomainReadsTheNameOnlyAsAString()
    {
        $code = self::statement('domains/add.php', '/^\$new_domain = isset.*?;$/ms');
        $vars = array('sanitize' => new \DomainMOD\Sanitize());

        $this->assertSame('example.com', self::valueAfter($code, '_POST', array('new_domain' => 'Example.com'),
            'new_domain', $vars));
        $this->assertSame('', self::valueAfter($code, '_POST', array('new_domain' => array('example.com')),
            'new_domain', $vars));
        $this->assertSame('', self::valueAfter($code, '_POST', array(), 'new_domain', $vars));
    }

    // Both defaults pages read each chosen default only as a string, with the integer 0 (none chosen) for an array or
    // no value, so an array never reaches the database or the session
    public function testTheDefaultsPagesReadEachDefaultOnlyAsAString()
    {
        foreach (array('admin/defaults/index.php', 'settings/defaults/index.php') as $file) {
            $code = self::statement($file, '/^\$posted_default = function .*?^\};$/ms') . "\n"
                . '$picked = $posted_default(\'new_default_dns\');';
            $this->assertSame('3', self::valueAfter($code, '_POST', array('new_default_dns' => '3'), 'picked',
                array()));
            $this->assertSame(0, self::valueAfter($code, '_POST', array('new_default_dns' => array('3')), 'picked',
                array()));
            $this->assertSame(0, self::valueAfter($code, '_POST', array(), 'picked', array()));
            // Every default is read through it, each from its own field
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
            $this->assertDoesNotMatchRegularExpression('/^\$new_default_\w+ = \$_POST\[/m', $source, $file);
            preg_match_all('/^\$(new_default_\w+) = \$posted_default\(\'(\w+)\'\);$/m', $source, $reads,
                PREG_SET_ORDER);
            $this->assertSame(self::DEFAULT_FIELDS, array_column($reads, 2), $file);
            foreach ($reads as $read) $this->assertSame($read[1], $read[2], $file);
        }
    }

    // The Data Warehouse lists choose a server only from a string, so ?server[]=1 keeps the view chosen earlier, as no
    // value does
    public function testTheDataWarehouseListsChooseAServerOnlyFromAString()
    {
        foreach (array('admin/dw/list-accounts.php', 'admin/dw/list-zones.php') as $file) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
            // The page's only chooseServer() call is inside the string check
            $block = self::statement($file,
                '/^if \(isset\(\$_GET\[\'server\'\]\) && is_string\(\$_GET\[\'server\'\]\)\) \{$.*?^\}$/ms');
            $this->assertStringContainsString('$dwdisplay->chooseServer($_GET[\'server\']);', $block, $file);
            $this->assertSame(1, preg_match_all('/chooseServer\s*\(/', $source), $file);
        }
    }

    // Run Now reads the task's ID only from a string of digits, with 0 otherwise, so a missing ID doesn't raise an
    // undefined-key warning (the cast was applied before the fallback until 5.01.0) and id[]=5 doesn't run task 1. It's
    // posted by the Run Now button, since following a link never runs an action
    public function testRunNowReadsTheTaskIdOnlyFromDigits()
    {
        $code = self::statement('admin/scheduler/run.php', '/^\$id = .*;$/m');

        $this->assertSame(5, self::valueAfter($code, '_POST', array('id' => '5'), 'id', array()));
        $this->assertSame(0, self::valueAfter($code, '_POST', array('id' => 'abc'), 'id', array()));
        $this->assertSame(0, self::valueAfter($code, '_POST', array('id' => '5abc'), 'id', array()));
        $this->assertSame(0, self::valueAfter($code, '_POST', array('id' => array('5')), 'id', array()));
        $this->assertSame(0, self::valueAfter($code, '_POST', array(), 'id', array()));
    }

    // The part of $file that $pattern matches
    private static function statement($file, $pattern)
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        if (!preg_match($pattern, $source, $match)) self::fail($file . ' has no match for ' . $pattern);
        return $match[0];
    }

    // $variable after running $code with $request as the $global superglobal and $vars set, failing on any warning or
    // notice
    private static function valueAfter($code, $global, $request, $variable, $vars)
    {
        $saved = $global === '_GET' ? $_GET : ($global === '_POST' ? $_POST : $_REQUEST);
        if ($global === '_GET') $_GET = $request;
        if ($global === '_POST') $_POST = $request;
        if ($global === '_REQUEST') $_REQUEST = $request;
        set_error_handler(function ($severity, $message) use ($code) {
            throw new \ErrorException($message . ' in: ' . $code, 0, $severity);
        });
        try {
            extract($vars);
            eval($code);
            return $$variable;
        } finally {
            restore_error_handler();
            if ($global === '_GET') $_GET = $saved;
            if ($global === '_POST') $_POST = $saved;
            if ($global === '_REQUEST') $_REQUEST = $saved;
        }
    }

} //@formatter:on
