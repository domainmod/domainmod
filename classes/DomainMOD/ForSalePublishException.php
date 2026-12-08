<?php
/**
 * /classes/DomainMOD/ForSalePublishException.php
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

/*
 * Why a For Sale publishing connection stopped (see ForSalePublish): its reason is one of the codes
 * ForSalePublish::errorText() turns into a sentence, and its message is the same code, never a server's own text, a
 * host name, an address, or a credential, so it's safe to log anywhere.
 */
class ForSalePublishException extends \RuntimeException
{
    public $reason;

    public function __construct($reason)
    {
        $this->reason = (string) $reason;
        parent::__construct($this->reason);
    }

} //@formatter:on
