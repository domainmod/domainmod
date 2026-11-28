<?php
/**
 * /classes/DomainMOD/SecretValue.php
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

// A stored credential's state, from SecretBox::open(): empty, readable (with its plain value), or unreadable
class SecretValue
{
    const EMPTY = 'empty';
    const READABLE = 'readable';
    const UNREADABLE = 'unreadable';

    public $state;
    // The plain value ('' unless readable)
    public $value;
    // How it was read: 'plain' (stored without encryption), 'current' or 'previous' (the key that opened it), or ''
    public $role;
    // The value as stored
    public $stored;

    public function __construct($state, $value, $role, $stored)
    {
        $this->state = $state;
        $this->value = (string) $value;
        $this->role = (string) $role;
        $this->stored = (string) $stored;
    }

    public function isEmpty()
    {
        return $this->state === self::EMPTY;
    }

    public function isReadable()
    {
        return $this->state === self::READABLE;
    }

    public function isUnreadable()
    {
        return $this->state === self::UNREADABLE;
    }

    /*
     * A digest of what the value holds, kept in memory only: of the plain value when it's readable (so a value sealed
     * again, whose stored bytes change, digests the same), or of its state and stored bytes when it isn't (so it never
     * matches a readable value, and one unreadable value replaced by another still differs)
     */
    public function digest()
    {
        if ($this->isUnreadable()) return hash('sha256', 'unreadable:' . $this->stored);
        return hash('sha256', $this->value);
    }

} //@formatter:on
