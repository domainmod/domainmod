<?php
/**
 * /tests/Unit/DwServerHttpWarningTest.php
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

use DomainMOD\DwServers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DwServerHttpWarningTest extends TestCase
{
    // Each build sends the server's API token or remote access key in its Authorization header, so a server saved with
    // http is warned about, and https (or anything else) isn't
    public function testOnlyHttpIsWarnedAbout(): void
    {
        $warning = DwServers::httpWarning('http', 'Web &amp; Mail');
        $this->assertStringContainsString('Server Web &amp; Mail is saved with http', $warning);
        $this->assertStringContainsString('sent unencrypted', $warning);
        $this->assertSame('', DwServers::httpWarning('https', 'Web'));
        $this->assertSame('', DwServers::httpWarning(array('http'), 'Web'));
        $this->assertSame('', DwServers::httpWarning('', 'Web'));
    }

    public static function pages(): array
    {
        return array('add' => array('admin/dw/add-server.php', 'added'), 'edit' => array('admin/dw/edit-server.php', 'updated'));
    }

    // Saving a server adds the warning after the page's success message, as a warning, and still saves the server
    #[DataProvider('pages')]
    public function testSavingAServerWithHttpWarns(string $page, string $word): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
        $saved = strpos($source, "sprintf(_('Server %s (%s) " . $word . "'), \$new_name, \$new_host)");
        $warning = strpos($source, '$http_warning = DomainMOD\\DwServers::httpWarning($new_protocol, $new_name);');
        $this->assertNotFalse($saved);
        $this->assertNotFalse($warning);
        $this->assertGreaterThan($saved, $warning);
        $this->assertLessThan(strpos($source, 'header("Location: servers.php");', $warning), $warning);
        $this->assertStringContainsString("if (\$http_warning !== '') \$_SESSION['s_message_warning'] = (\$_SESSION['s_message_warning'] ?? '') . \$http_warning . '<BR>';", $source);
    }
}
