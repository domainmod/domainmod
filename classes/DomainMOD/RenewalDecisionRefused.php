<?php
/**
 * /classes/DomainMOD/RenewalDecisionRefused.php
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
 * Thrown inside a write's transaction when a renewal decision can't be saved (see RenewalDecision): a form drawn before a
 * restore, a domain whose expiry date changed since the form was opened, or one that's Sold, Expired, or has no expiry
 * date. The caller rolls back, so nothing has been written, and shows the message, under $field when it names one.
 */
class RenewalDecisionRefused extends \RuntimeException
{
    // The form field the message belongs under, or '' for a page message
    public $field = '';

    public function __construct($message, $field = '')
    {
        parent::__construct((string) $message);
        $this->field = (string) $field;
    }

} //@formatter:on
