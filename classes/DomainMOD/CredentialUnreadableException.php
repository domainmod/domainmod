<?php
/**
 * /classes/DomainMOD/CredentialUnreadableException.php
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
 * A saved credential that can't be read with this installation's key (see SecretBox), thrown by the Api getters so no
 * registrar is ever handed an empty value or an envelope. Its message is translated and safe to show.
 */
class CredentialUnreadableException extends \RuntimeException
{
    public function __construct($message = '')
    {
        parent::__construct($message !== '' ? $message : self::queueMessage());
    }

    // What the Domain Queue and Refresh Domains say about an account whose credentials can't be read
    public static function queueMessage()
    {
        return _("The saved API credentials for this registrar account can't be read with this installation's key. Enter them again on the account's edit page.");
    }

} //@formatter:on
