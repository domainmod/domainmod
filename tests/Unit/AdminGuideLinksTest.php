<?php
/**
 * /tests/Unit/AdminGuideLinksTest.php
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
 * The Single Sign-On and MFA Key pages link to their part of the User Guide (5.01.0), the way the Task Scheduler page
 * does: a small line under the page, in a new tab, with the link text inside the translated sentence (escaped, as the
 * rest of these pages' text is). The line is outside the page's own branches, so it shows whatever state the page is
 * in. These are page scripts, so this checks their source, and that the bundled User Guide has the page and section
 * each link goes to.
 */
class AdminGuideLinksTest extends TestCase
{
    public static function pages()
    {
        return array(
            'Single Sign-On' => array('admin/sso/index.php', 'single-sign-on/', ''),
            'MFA Key' => array('admin/mfa-key/index.php', 'security/', 'encrypting-saved-credentials'),
        );
    }

    #[DataProvider('pages')]
    public function testThePageLinksToItsPartOfTheUserGuide($file, $guide_page, $anchor)
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        $url = 'https://domainmod.org/docs/userguide/' . $guide_page . ($anchor !== '' ? '#' . $anchor : '');
        $line = "/<p class=\"text-body-secondary small mt-3 mb-0\"><\\?php\n\\/\\/ TRANSLATORS: The two %s wrap the link to the .+ of the User Guide and must stay\\.\n" .
            "echo sprintf\\(htmlspecialchars\\(_\\('See %s.+%s in the User Guide[^']*\\.'\\), ENT_QUOTES, 'UTF-8'\\), '<a target=\"_blank\" href=\"" . preg_quote($url, '/') .
            "\">', '<\\/a>'\\); \\?><\\/p>\n\s*<\\?php require_once DIR_INC \\. '\\/layout\\/footer\\.inc\\.php'; \\?>/";
        $this->assertSame(1, preg_match($line, $source), $file);

        $guide = dirname(__DIR__, 2) . '/docs/userguide/' . $guide_page . 'index.html';
        $this->assertFileExists($guide);
        if ($anchor !== '') $this->assertStringContainsString('id="' . $anchor . '"', file_get_contents($guide));
    }
} //@formatter:on
