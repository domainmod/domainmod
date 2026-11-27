<?php
/**
 * /classes/DomainMOD/QueryBuild.php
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
namespace DomainMOD;

class QueryBuild
{

    /*
     * Whether any item of a table has no usable fee: fee_id 0, or a fee that no longer exists (see
     * FeeAssign::missingSql()), as the fees reports' Missing Fees sections count them
     */
    public function missingFees($table)
    {
        $sections = array('domains' => 'domain', 'ssl_certs' => 'ssl', 'hosting_services' => 'hosting');
        return "SELECT id
                FROM " . $table . "
                WHERE " . (isset($sections[$table]) ? FeeAssign::missingSql($sections[$table]) : "fee_id = '0'") . "
                LIMIT 1";
    }

    public function singleAsset($table)
    {
        return "SELECT id
                FROM " . $table . "
                LIMIT 1";
    }

} //@formatter:on
