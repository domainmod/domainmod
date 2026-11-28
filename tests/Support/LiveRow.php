<?php
/**
 * /tests/Support/LiveRow.php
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
namespace DomainMOD\Tests\Support;

/*
 * A row like PDO's FETCH_OBJ rows (a stdClass, so it takes any field) that counts how many rows are alive at once, for
 * tests that check rows read one at a time aren't all kept: $peak is the most there were at any moment since reset().
 */
class LiveRow extends \stdClass
{
    public static $live = 0;
    public static $peak = 0;

    public static function reset()
    {
        self::$live = 0;
        self::$peak = 0;
    }

    // A copy of $row's fields as a LiveRow
    public static function of($row)
    {
        $live = new self();
        foreach (get_object_vars($row) as $field => $value) {
            $live->$field = $value;
        }
        return $live;
    }

    public function __construct()
    {
        self::$live++;
        self::$peak = max(self::$peak, self::$live);
    }

    public function __clone()
    {
        self::$live++;
        self::$peak = max(self::$peak, self::$live);
    }

    public function __destruct()
    {
        self::$live--;
    }

} //@formatter:on
