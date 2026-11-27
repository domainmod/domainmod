<?php
/**
 * /tests/Unit/CustomFieldEditFailedSaveTest.php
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
 * The custom field edit pages read the field's name and data type only when the page was first opened, so a form sent
 * back by its checks (an empty display name) showed again with both undefined, and PHP logged a warning for each. The
 * pages now read the field's saved details on every load and keep what was typed when the form is sent back.
 */
class CustomFieldEditFailedSaveTest extends TestCase
{
    public static function pages()
    {
        return array(
            'domain fields' => array('admin/domain-fields/edit.php', 'cdfid'),
            'SSL fields' => array('admin/ssl-fields/edit.php', 'csfid'),
            'hosting fields' => array('admin/hosting-fields/edit.php', 'chfid'),
        );
    }

    #[DataProvider('pages')]
    public function testTheFieldNameAndTypeAreReadWhenTheFormIsSentBackToo($page, $id)
    {
        $source = file_get_contents(DIR_ROOT . '/' . $page);
        $typed_only = strpos($source, "if (\$_SERVER['REQUEST_METHOD'] != 'POST') {");
        $this->assertNotFalse($typed_only, $page);
        foreach (array('$new_field_name = $result->field_name;', '$new_field_type = $result->field_type;') as $line) {
            $at = strpos($source, $line);
            $this->assertNotFalse($at, $page . ': ' . $line);
            $this->assertLessThan($typed_only, $at, $page . ': ' . $line . ' is set when the form is sent back too');
        }
        // What was typed is kept when the form is sent back
        $typed = substr($source, $typed_only, 200);
        $this->assertStringContainsString('$new_name = $result->name;', $typed);
        $this->assertStringContainsString("bindValue('" . $id . "', \$new_" . $id . ", PDO::PARAM_INT);", $source);
    }

} //@formatter:on
