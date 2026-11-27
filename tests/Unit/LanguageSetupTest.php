<?php
/**
 * /tests/Unit/LanguageSetupTest.php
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

// Three older language and installer bugs found in the 4.27.0 review
class LanguageSetupTest extends TestCase
{
    private function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    // The environment gets the language's value, not the text "DEFAULT_LANGUAGE"
    public function testTheEnvironmentGetsTheLanguagesValue(): void
    {
        $init = $this->source('_includes/init.inc.php');
        $this->assertStringContainsString("putenv('LANG=' . DEFAULT_LANGUAGE);", $init);
        $this->assertStringContainsString("putenv('LC_ALL=' . DEFAULT_LANGUAGE);", $init);
        $this->assertStringNotContainsString('=DEFAULT_LANGUAGE', $init);
    }

    // The installer saves only one of its listed languages, and install/go.php, which puts the language into the
    // settings table's definition as text, uses only one of them too
    public function testTheInstallerKeepsToItsListedLanguages(): void
    {
        $page = $this->source('install/language/index.php');
        $this->assertStringContainsString("\$_SESSION['s_installation_language'] = in_array(\$posted_language, \$installer_languages, true) ? \$posted_language : \$selected_language;", $page);
        $this->assertStringNotContainsString("\$sanitize->text(\$_POST['new_language'])", $page);

        $go = $this->source('install/go.php');
        $check = strpos($go, "if (!in_array(\$installation_language, array_keys(\$installer_language_names), true)) \$installation_language = 'en_US.UTF-8';");
        $this->assertNotFalse($check);
        $this->assertLessThan(strpos($go, "NOT NULL DEFAULT '\" . \$installation_language . \"',"), $check);
        $this->assertLessThan($check, strpos($go, "require_once DIR_INC . '/install-languages.inc.php';"));
    }

    public function testEveryInstallerLanguageIsSafeInTheTableDefinition(): void
    {
        require dirname(__DIR__, 2) . '/_includes/install-languages.inc.php';
        foreach (array_keys($installer_language_names) as $code) {
            $this->assertSame(1, preg_match('/^[a-z]{2}_[A-Z]{2}\.UTF-8$/', $code), $code);
        }
    }

    // Sign-in switches to the user's language once it's loaded, before its own messages
    public function testSignInSwitchesToTheUsersLanguageBeforeItsMessages(): void
    {
        $checks = $this->source('checks.php');
        $loaded = strpos($checks, "\$_SESSION['s_default_language'] = \$result->default_language;");
        $switch = strpos($checks, "setlocale(LC_ALL, \$_SESSION['s_default_language']);");
        $message = strpos($checks, "_('Your password should be changed for security purposes.')");
        foreach (array($loaded, $switch, $message) as $at) $this->assertNotFalse($at);
        $this->assertTrue($loaded < $switch && $switch < $message);
    }
}
