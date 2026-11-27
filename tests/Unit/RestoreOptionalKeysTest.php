<?php
/**
 * /tests/Unit/RestoreOptionalKeysTest.php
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

use DomainMOD\ChangeHistory;
use DomainMOD\RestoreImport;
use PHPUnit\Framework\TestCase;

/*
 * A backup carries each table's definition as the server shows it, so one taken where the Change History's two
 * optional Item-sort indexes exist couldn't be restored onto a server set up with 4 KB pages, which can't create a key
 * that long. The restore now leaves them out of change_history's definition and adds them again afterwards where the
 * server allows.
 */
class RestoreOptionalKeysTest extends TestCase
{
    const DUMPED = "CREATE TABLE `change_history` (\n"
        . "  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n"
        . "  `item_name` varchar(255) NOT NULL DEFAULT '',\n"
        . "  PRIMARY KEY (`id`),\n"
        . "  UNIQUE KEY `operation_item` (`operation_id`,`item_type`,`item_id`,`field`,`change_type`),\n"
        . "  KEY `field` (`field`,`changed_time`),\n"
        . "  KEY `item_name` (`item_name`(191),`changed_time` DESC,`operation_id` DESC),\n"
        . "  KEY `item_name_desc` (`item_name` DESC,`changed_time` DESC,`operation_id` DESC)\n"
        . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci";

    public function testTheOptionalKeysAreLeftOutOfChangeHistorysDefinition()
    {
        list($statement, $removed) = RestoreImport::withoutOptionalKeys(self::DUMPED);
        $this->assertSame(array('item_name', 'item_name_desc'), $removed);
        $this->assertStringNotContainsString('item_name`', substr($statement, strpos($statement, 'PRIMARY KEY')));
        $this->assertStringContainsString("  KEY `field` (`field`,`changed_time`)\n) ENGINE=InnoDB", $statement);
        $this->assertStringContainsString('UNIQUE KEY `operation_item`', $statement);
    }

    // A key with options after its columns (such as a COMMENT) goes with them, so nothing is left behind
    public function testAKeysOptionsGoWithIt()
    {
        $dumped = str_replace(array("`operation_id` DESC),\n  KEY `item_name_desc`", "`operation_id` DESC)\n) ENGINE"),
            array("`operation_id` DESC) COMMENT 'Item sort, ascending',\n  KEY `item_name_desc`", "`operation_id` DESC) COMMENT 'Item sort'\n) ENGINE"), self::DUMPED);
        list($statement, $removed) = RestoreImport::withoutOptionalKeys($dumped);
        $this->assertSame(array('item_name', 'item_name_desc'), $removed);
        $this->assertStringNotContainsString('COMMENT', $statement);
        $this->assertStringContainsString("  KEY `field` (`field`,`changed_time`)\n) ENGINE=InnoDB", $statement);
    }

    // A definition on one line, as another tool might write it, keeps its other keys and its end
    public function testADefinitionOnOneLineKeepsItsEnd()
    {
        $one_line = preg_replace('/\n\s*/', ' ', str_replace("`operation_id` DESC),\n  KEY `item_name_desc`", "`operation_id` DESC) USING BTREE COMMENT 'a, (b) it''s',\n  KEY `item_name_desc`", self::DUMPED));
        list($statement, $removed) = RestoreImport::withoutOptionalKeys($one_line);
        $this->assertSame(array('item_name', 'item_name_desc'), $removed);
        $this->assertStringNotContainsString('KEY `item_name', $statement);
        $this->assertStringNotContainsString('COMMENT', $statement);
        $this->assertStringContainsString('KEY `field` (`field`,`changed_time`) ) ENGINE=InnoDB', $statement);

        $invisible = str_replace("`operation_id` DESC) USING BTREE COMMENT 'a, (b) it''s',", '`operation_id` DESC) /*!80000 INVISIBLE */,', $one_line);
        $this->assertStringContainsString('INVISIBLE', $invisible);
        list($statement, $removed) = RestoreImport::withoutOptionalKeys($invisible);
        $this->assertSame(array('item_name', 'item_name_desc'), $removed);
        $this->assertStringNotContainsString('INVISIBLE', $statement);
        $this->assertStringContainsString('KEY `field` (`field`,`changed_time`) ) ENGINE=InnoDB', $statement);

        $ignored = str_replace('/*!80000 INVISIBLE */', '/*M!100600 IGNORED */', $invisible);
        list($statement, $removed) = RestoreImport::withoutOptionalKeys($ignored);
        $this->assertSame(array('item_name', 'item_name_desc'), $removed);
        $this->assertStringNotContainsString('IGNORED', $statement);

        $double = str_replace("COMMENT 'a, (b) it''s'", 'COMMENT "a, (b) it\'s ""x"""', $one_line);
        $this->assertStringContainsString('COMMENT "a, (b)', $double);
        list($statement, $removed) = RestoreImport::withoutOptionalKeys($double);
        $this->assertSame(array('item_name', 'item_name_desc'), $removed);
        $this->assertStringNotContainsString('KEY `item_name', $statement);
        $this->assertStringContainsString('KEY `field` (`field`,`changed_time`) ) ENGINE=InnoDB', $statement);
    }

    public function testADefinitionWithoutThemAndOtherStatementsAreUnchanged()
    {
        $plain = str_replace(array(",\n  KEY `item_name` (`item_name`(191),`changed_time` DESC,`operation_id` DESC)",
            ",\n  KEY `item_name_desc` (`item_name` DESC,`changed_time` DESC,`operation_id` DESC)"), '', self::DUMPED);
        $this->assertSame(array($plain, array()), RestoreImport::withoutOptionalKeys($plain));
        $other = str_replace('`change_history`', '`change_history_old`', self::DUMPED);
        $this->assertSame(array($other, array()), RestoreImport::withoutOptionalKeys($other));
        $insert = "INSERT INTO `change_history` VALUES (1,'KEY `item_name` (x)')";
        $this->assertSame(array($insert, array()), RestoreImport::withoutOptionalKeys($insert));
    }

    public function testTheKeysAreAddedBackFromTheSameDefinitionsAsTheInstaller()
    {
        $go = file_get_contents(DIR_ROOT . '/install/go.php');
        foreach (ChangeHistory::OPTIONAL_KEYS as $name => $columns) {
            $this->assertStringContainsString('ADD KEY `' . $name . '` ' . $columns, $go, $name);
        }
        $import = file_get_contents(DIR_ROOT . '/classes/DomainMOD/RestoreImport.php');
        $this->assertStringContainsString('if ($left_out) $this->addOptionalKeys(array_unique($left_out));', $import);
    }

    // On a server that can hold them, each key left out is added back, and one the server refuses (such as on 4 KB
    // pages) doesn't stop the others or fail the restore. An older server isn't asked.
    public function testTheKeysAreAddedBackWhereTheServerCanHoldThem()
    {
        foreach (array(true, false) as $takes) {
            $import = new class ($takes) extends RestoreImport {
                public $queries = array();
                private $takes;
                public function __construct($takes)
                {
                    $this->takes = $takes;
                    $queries = &$this->queries;
                    $this->restore_connection = new class ($queries) {
                        private $queries;
                        public function __construct(&$queries) { $this->queries = &$queries; }
                        public function query($sql)
                        {
                            $this->queries[] = $sql;
                            if (count($this->queries) === 1) throw new \mysqli_sql_exception('Specified key was too long', 1071);
                            return true;
                        }
                    };
                }
                protected function serverTakesOptionalKeys() { return $this->takes; }
                public function addBack(array $names) { $this->addOptionalKeys($names); }
            };
            $import->addBack(array('item_name', 'item_name_desc'));
            $expected = !$takes ? array() : array(
                'ALTER TABLE `change_history` ADD KEY `item_name` ' . ChangeHistory::OPTIONAL_KEYS['item_name'],
                'ALTER TABLE `change_history` ADD KEY `item_name_desc` ' . ChangeHistory::OPTIONAL_KEYS['item_name_desc']);
            $this->assertSame($expected, $import->queries);
        }
        $this->assertTrue(RestoreImport::takesOptionalKeys('MariaDB', '10.8.3'));
        $this->assertFalse(RestoreImport::takesOptionalKeys('MariaDB', '10.6.18'));
        $this->assertTrue(RestoreImport::takesOptionalKeys('MySQL', '8.0.36'));
        $this->assertFalse(RestoreImport::takesOptionalKeys('MySQL', '5.7.44'));
    }

} //@formatter:on
