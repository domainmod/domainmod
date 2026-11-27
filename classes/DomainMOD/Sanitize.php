<?php
/**
 * /classes/DomainMOD/Sanitize.php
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

class Sanitize
{

   /*
    * Text from a form or link, escaped for HTML. A value that isn't a scalar (a string, number, or true or false), such
    * as the array a crafted link sends with ?search_for[]=x, is read as empty, as a missing value is, instead of
    * raising a TypeError.
    */
   public function text($text)
    {
        if (!is_scalar($text)) return '';
        $sanitize = new \GJClasses\Sanitize();
        return $sanitize->text($text);
    }

} //@formatter:on
