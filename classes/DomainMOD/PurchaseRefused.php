<?php
/**
 * /classes/DomainMOD/PurchaseRefused.php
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
 * Thrown by Add Domain when its Purchase (see DomainLedger::purchaseFee()) can't be saved as it was worked out: the
 * registrar account moved to another registrar, or the fee changed, while the domain was being added. The page shows
 * the form again with the message under the Purchase block. Nothing has been written.
 */
class PurchaseRefused extends \RuntimeException
{
} //@formatter:on
