<?php
/**
 * /tests/Unit/EditPageMissingIdTest.php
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
 * Edit Domain and Edit SSL Certificate opened with an ID that doesn't exist (5.01.0 small fixes): before, each drew an
 * empty form, and its custom fields section warned "Attempt to read property ... on bool" for every field. Now each
 * goes back to its list with the "no longer exists" message its Delete already uses, before any of the page is drawn,
 * and a record without a custom field data row shows its custom fields blank. Checked in the page source, since the
 * pages are scripts (the crawl and a Docker probe of every edit page with -1 and an unused ID cover them running).
 */
class EditPageMissingIdTest extends TestCase
{
    private function source($page)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $page);
    }

    public static function pages()
    {
        return array(
            'Edit Domain' => array('domains/edit.php', 'SELECT id FROM domains WHERE id = :did', "_('That domain no longer exists.')",
                'header("Location: ../domains/index.php");', '$domain_exists'),
            'Edit SSL Certificate' => array('ssl/edit.php', 'SELECT id FROM ssl_certs WHERE id = :sslcid',
                "_('That SSL certificate no longer exists.')", 'header("Location: index.php");', '$cert_exists'),
        );
    }

    #[DataProvider('pages')]
    public function testAMissingIdGoesBackToTheListBeforeThePageIsDrawn($page, $exists_sql, $message, $redirect, $exists)
    {
        $source = $this->source($page);
        $check = strpos($source, $exists_sql);
        $this->assertNotFalse($check, 'the page checks that the record exists');
        // In the GET branch, once the record's own read found nothing
        $load = strrpos(substr($source, 0, $check), '$result = $stmt->fetch();');
        $this->assertNotFalse($load);
        $this->assertStringContainsString("    } else {\n", substr($source, $load, $check - $load));
        // Only when the read found no row, the message is added and the page goes back to the list
        $this->assertStringContainsString($exists_sql . "\");\n", $source);
        $after = substr($source, $check, 700);
        $this->assertStringContainsString("        " . $exists . " = \$stmt->fetchColumn() !== false;\n        \$stmt->closeCursor();\n\n"
            . "        if (!" . $exists . ") {\n\n            \$_SESSION['s_message_danger'] = (\$_SESSION['s_message_danger'] ?? '') . "
            . $message . " . '<BR>';\n            " . $redirect . "\n            exit;\n\n        }\n", $after);
        $this->assertLessThan(strpos($source, "require_once DIR_INC . '/doctype.inc.php';"), $check, 'before any output');
    }

    #[DataProvider('pages')]
    public function testTheCustomFieldsReadNothingFromAMissingRow($page)
    {
        $source = $this->source($page);
        $this->assertStringContainsString('$field_data = $result_data ? $result_data->{$row->field_name} : \'\';', $source);
        $this->assertStringNotContainsString('$field_data = $result_data->{$row->field_name};', $source);
    }

} //@formatter:on
