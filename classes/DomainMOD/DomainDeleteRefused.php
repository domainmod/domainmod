<?php
/**
 * /classes/DomainMOD/DomainDeleteRefused.php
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
 * Thrown when domains can't be deleted, because a table whose rows go with them isn't InnoDB (see
 * DomainInvesting::deleteRefusal()): by the edit page's delete, before its transaction starts, and by
 * DomainInvesting::deleteForDomains(), inside the caller's transaction, before anything is deleted from that table. The
 * caller rolls back its transaction, if one has started, and shows the message.
 */
class DomainDeleteRefused extends \RuntimeException
{
} //@formatter:on
