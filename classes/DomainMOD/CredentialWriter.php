<?php
/**
 * /classes/DomainMOD/CredentialWriter.php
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
 * Stores saved credentials inside a transaction that holds the settings row lock (see KeyState::writer()): each value
 * is sealed with the key recorded as current, stored plain (an install that has never had a key, or the stopped
 * state), or refused with a CredentialSaveException whose message is safe to show, so nothing is saved half done. An
 * empty value (a Remove box) is always allowed.
 */
class CredentialWriter
{
    public $pdo;
    // 'seal', 'plain', or 'refuse' (see KeyState::mode())
    public $mode;
    public $key;
    public $reason;
    public $state;

    public function __construct(\PDO $pdo, $mode, $key, $reason, array $state)
    {
        $this->pdo = $pdo;
        $this->mode = $mode;
        $this->key = $key;
        $this->reason = $reason;
        $this->state = $state;
    }

    public function seals()
    {
        return $this->mode === 'seal';
    }

    /*
     * The stored form of $plain for a row's column ($kind for the Account ID, see SecretBox::context()), or a
     * CredentialSaveException when it can't be stored: the key is missing or was changed, the column can't hold a sealed
     * value yet, the sealed value is too long for its column, or encryption failed
     */
    public function store($table, $column, $id, $plain, $kind = null)
    {
        $plain = (string) $plain;
        if ($plain === '') return '';
        if ($this->mode === 'refuse') throw new CredentialSaveException(self::message($this->reason));
        if ($this->mode === 'plain') return $plain;
        if (!KeyState::isWide($this->pdo, $table, $column)) throw new CredentialSaveException(self::message('narrow'));
        try {
            $sealed = SecretBox::seal($plain, SecretBox::context($table, $column, $id, $kind), $this->key);
        } catch (\Throwable $e) {
            throw new CredentialSaveException(self::message('failed'));
        }
        if (!KeyState::fits($this->pdo, $table, $column, $sealed)) throw new CredentialSaveException(self::message('too_long'));
        return $sealed;
    }

    // The length of $plain's sealed form (see SecretBox)
    public static function sealedLength($plain)
    {
        return strlen(SecretBox::PREFIX) + SecretKey::ID_LENGTH + 1
            + 4 * (int) ceil((SecretBox::NONCE_BYTES + strlen((string) $plain) + SecretBox::TAG_BYTES) / 3);
    }

    // Throws when a non-empty value couldn't be stored, before anything is written (such as before an insert)
    public function check($table, $column, $plain)
    {
        if ((string) $plain === '') return;
        if ($this->mode === 'refuse') throw new CredentialSaveException(self::message($this->reason));
        if ($this->mode === 'seal' && !KeyState::isWide($this->pdo, $table, $column)) throw new CredentialSaveException(self::message('narrow'));
        if ($this->mode === 'seal' && !KeyState::fitsBytes($this->pdo, $table, $column, self::sealedLength($plain))) {
            throw new CredentialSaveException(self::message('too_long'));
        }
    }

    // Why a credential wasn't saved, for the page
    public static function message($reason)
    {
        if ($reason === 'missing') {
            return _("This credential wasn't saved, because the saved credentials are encrypted but no MFA key is set. Put the key back in config.inc.php (or DOMAINMOD_SECRET_KEY for Docker, then recreate the container), then try again.");
        }
        if ($reason === 'changed') {
            return _("This credential wasn't saved, because DomainMOD's MFA key was changed while it was being saved. Please try again. If this keeps happening, Administration -> MFA Key says what to do.");
        }
        if ($reason === 'pending') {
            return _("This credential wasn't saved, because DomainMOD was still putting back its key settings after a restore. Please try again.");
        }
        if ($reason === 'narrow') {
            return _("This credential wasn't saved, because the database isn't ready for encrypted credentials yet. Run Encrypt Saved Credentials on Administration -> Cleanup, then try again.");
        }
        if ($reason === 'too_long') {
            return _("This credential wasn't saved, because it's too long to store encrypted.");
        }
        if ($reason === 'no_settings') {
            return _("This credential wasn't saved, because the database has no settings row.");
        }
        return _("This credential wasn't saved, because it couldn't be encrypted. Please try again.");
    }

} //@formatter:on
