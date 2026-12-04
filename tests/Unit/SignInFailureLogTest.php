<?php
/**
 * /tests/Unit/SignInFailureLogTest.php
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
 * A failed sign-in is logged with the username only. The tried password was logged as asterisks (one per character),
 * which kept its length in the Debug Log (5.01.0). This is a page script, so this checks its source with comments
 * removed.
 */
class SignInFailureLogTest extends TestCase
{
    public function testAFailedSignInLogsTheUsernameOnly()
    {
        $source = self::code('index.php');
        $this->assertSame(1, preg_match("/\\\$log_message = 'Unable to login';\\s*\\\$log_extra = (array\\(.*?\\));\\s*\\\$log->warning\\(\\\$log_message, \\\$log_extra\\);/s", $source, $match));
        $this->assertSame("array('Username' => \$new_username)", $match[1]);
    }

    public function testNothingDerivedFromTheTriedPasswordIsLogged()
    {
        $source = self::code('index.php');
        $this->assertSame(0, preg_match('/obfusc\s*\(/', $source));
        // Every statement that builds or writes a log entry leaves the password out
        preg_match_all('/(?:\$log_extra\s*=|\$log->\w+\s*\()[^;]*;/', $source, $statements);
        $this->assertNotEmpty($statements[0]);
        foreach ($statements[0] as $statement) {
            $this->assertStringNotContainsString('$new_password', $statement);
        }
    }

    // The file's source with each comment replaced by a space, so code that's commented out doesn't count.
    private static function code($file)
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        $code = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            $code .= $token->is(array(T_COMMENT, T_DOC_COMMENT)) ? ' ' : $token->text;
        }
        return $code;
    }
} //@formatter:on
