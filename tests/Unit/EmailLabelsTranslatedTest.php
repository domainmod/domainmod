<?php
/**
 * /tests/Unit/EmailLabelsTranslatedTest.php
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

class EmailLabelsTranslatedTest extends TestCase
{
    public static function emails(): array
    {
        $emails = array();
        foreach (glob(dirname(__DIR__, 2) . '/_includes/email/*.inc.php') as $path) {
            $emails[basename($path)] = array($path);
        }
        return $emails;
    }

    // A label such as "URL: " written as a plain string shows in English in every language, so each one goes through
    // gettext, as the HTML parts' labels do
    #[DataProvider('emails')]
    public function testNoEmailWritesAnUntranslatedLabel(string $path): void
    {
        $source = file_get_contents($path);
        $this->assertSame(0, preg_match('/"(?:Installation )?URL: /', $source), basename($path) . ' writes a URL label without gettext');
    }

    public function testTheTextPartsUseTheTranslatedUrlLabel(): void
    {
        $root = dirname(__DIR__, 2) . '/_includes/email/';
        foreach (array('send-new-password.inc.php', 'send-two-factor-notice.inc.php') as $file) {
            $this->assertStringContainsString('$message_text .= _(\'URL\') . ": " . $full_url', file_get_contents($root . $file), $file);
        }
        $this->assertSame(2, substr_count(file_get_contents($root . 'send-test-email.inc.php'), "_('Installation URL') . \": "));
    }
}
