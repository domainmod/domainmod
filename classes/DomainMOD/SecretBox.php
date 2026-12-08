<?php
/**
 * /classes/DomainMOD/SecretBox.php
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
 * The saved credentials' encryption (see .data/plans/CREDENTIAL-ENCRYPTION-PLAN.local.md): registrar account passwords,
 * API keys, API secrets, and Account IDs, SSL provider account passwords, the Data Warehouse servers' API tokens and
 * remote access keys, and the SMTP password.
 *
 * A sealed value is '<enc1>', the id of the key that sealed it (SecretKey::idOf(), 16 hex characters), ':', and base64
 * of a 12-byte nonce, the ciphertext, and a 16-byte tag: AES-256-GCM with a key derived from the MFA key for this use
 * only ('domainmod-credentials', so it never equals the MFA secrets' key), and the value's table, column, and row as
 * additional data (context()), so a value copied to another row or column doesn't open there. Without a key, a value is
 * stored as it is, with no prefix, and an empty value always stays empty.
 *
 * Any value that starts with '<enc1>' counts as sealed: one that's the whole, well-formed envelope and opens is
 * readable, and anything else (another installation's key, or a damaged or tampered value) is unreadable, never plain.
 * The plain value is exactly the string stored before encryption, HTML entities and all, so each caller keeps its own
 * handling of it.
 *
 * Every write goes through seal() (in practice through CredentialWriter, which also checks the key in use), and every
 * read that needs the value through open(), at the moment of use. No page prints an opened value.
 */
class SecretBox
{
    const PREFIX = '<enc1>';
    const CIPHER = 'aes-256-gcm';
    const NONCE_BYTES = 12;
    const TAG_BYTES = 16;
    const INFO = 'domainmod-credentials';
    // The encrypted columns, by table
    const COLUMNS = array(
        'registrar_accounts' => array('password', 'api_key', 'api_secret', 'account_id'),
        'ssl_accounts' => array('password'),
        'dw_servers' => array('api_token', 'hash'),
        'settings' => array('smtp_password'),
        // From 5.0.0, single sign-on's client secret (Sso), always row 1
        'sso_providers' => array('client_secret'),
        // From 5.01.0, a notification channel's secrets, sealed as one JSON object (Notify)
        'notification_channels' => array('secrets'),
        // From 5.01.0, For Sale publishing's password and SFTP private key (ForSalePublish), always row 1
        'for_sale_publish' => array('password', 'private_key'));
    // The Account ID's two kinds: sealed as a secret (its registrar's API keeps one there, such as OVH's consumer key)
    // or as a plain account number
    const KIND_SECRET = 'secret';
    const KIND_PLAIN = 'plain';

    // The previous key ($previous_secret_key in config.inc.php, PREVIOUS_SECRET_KEY), or '' when there isn't one
    public static function previousKey()
    {
        return defined('PREVIOUS_SECRET_KEY') ? PREVIOUS_SECRET_KEY : '';
    }

    /*
     * A value's additional data: its table, column, and row, such as registrar_accounts.api_key:12. The Account ID's
     * also says the kind it was sealed as (registrar_accounts.account_id:12:secret).
     */
    public static function context($table, $column, $id, $kind = null)
    {
        $context = $table . '.' . $column . ':' . (int) $id;
        if ($kind !== null) $context .= ':' . ($kind === self::KIND_SECRET ? self::KIND_SECRET : self::KIND_PLAIN);
        return $context;
    }

    // The Account ID's kind for a registrar whose Account ID is ($is_secret) or isn't a secret
    public static function accountIdKind($is_secret)
    {
        return $is_secret ? self::KIND_SECRET : self::KIND_PLAIN;
    }

    // Whether a stored value counts as sealed: anything that starts with the prefix
    public static function isSealed($stored)
    {
        return is_string($stored) && strncmp($stored, self::PREFIX, strlen(self::PREFIX)) === 0;
    }

    /*
     * Whether a stored value is a whole, well-formed envelope: the prefix, a 16-character lowercase hex id, ':', and
     * strict base64 of enough bytes for the nonce, at least one byte of ciphertext, and the tag. $exact_bytes gives an
     * MFA secret, whose ciphertext always has 20 bytes, its exact check instead.
     */
    public static function isWellFormed($stored, $exact_bytes = null)
    {
        if (!self::isSealed($stored)) return false;
        $rest = substr($stored, strlen(self::PREFIX));
        if (!preg_match('/^([0-9a-f]{' . SecretKey::ID_LENGTH . '}):([A-Za-z0-9+\/]+={0,2})$/D', $rest, $match)) return false;
        $data = base64_decode($match[2], true);
        if (!is_string($data)) return false;
        if ($exact_bytes !== null) return strlen($data) === (int) $exact_bytes;
        return strlen($data) >= self::NONCE_BYTES + 1 + self::TAG_BYTES;
    }

    // The key id in a well-formed envelope, or '' when it isn't one
    public static function idIn($stored, $exact_bytes = null)
    {
        if (!self::isWellFormed($stored, $exact_bytes)) return '';
        return substr($stored, strlen(self::PREFIX), SecretKey::ID_LENGTH);
    }

    // The key a credential is sealed with, derived from $key for this use only
    protected static function derive($key, $info)
    {
        return hash_hkdf('sha256', (string) $key, 32, $info);
    }

    /*
     * The stored form of $plain for $context. With $key (the configured key when it's null), an envelope. Without one
     * ('' or no key set), $plain as it is. An empty value stays empty. A failed encryption throws, so the caller's
     * write fails instead of saving nothing.
     */
    public static function seal($plain, $context, $key = null)
    {
        $plain = (string) $plain;
        if ($plain === '') return '';
        $key = $key ?? SecretKey::configured();
        if (!SecretKey::isSet($key)) return $plain;
        return self::sealWith($plain, $context, $key, self::INFO);
    }

    // seal()'s envelope with $key and $info (the MFA secrets use their own, see TwoFactor)
    public static function sealWith($plain, $context, $key, $info)
    {
        if (!SecretKey::isSet($key)) throw new \RuntimeException('A value could not be encrypted without a key');
        $nonce = random_bytes(self::NONCE_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt((string) $plain, self::CIPHER, self::derive($key, $info), OPENSSL_RAW_DATA, $nonce,
            $tag, (string) $context, self::TAG_BYTES);
        if (!is_string($ciphertext) || strlen($tag) !== self::TAG_BYTES) throw new \RuntimeException('A value could not be encrypted');
        return self::PREFIX . SecretKey::idOf($key) . ':' . base64_encode($nonce . $ciphertext . $tag);
    }

    /*
     * The plain value of a well-formed envelope with $key and $info, or false when it doesn't open. The envelope's key
     * id isn't part of the encrypted data, so a value only opens with the key its id names, and one whose id was changed
     * is unreadable rather than counted under the wrong key.
     */
    public static function openWith($stored, $context, $key, $info, $exact_bytes = null)
    {
        if (!SecretKey::isSet($key) || !self::isWellFormed($stored, $exact_bytes)) return false;
        if (!hash_equals(SecretKey::idOf($key), self::idIn($stored, $exact_bytes))) return false;
        $data = base64_decode(substr($stored, strlen(self::PREFIX) + SecretKey::ID_LENGTH + 1), true);
        $nonce = substr($data, 0, self::NONCE_BYTES);
        $tag = substr($data, -self::TAG_BYTES);
        $ciphertext = substr($data, self::NONCE_BYTES, -self::TAG_BYTES);
        $plain = openssl_decrypt($ciphertext, self::CIPHER, self::derive($key, $info), OPENSSL_RAW_DATA, $nonce, $tag,
            (string) $context);
        return is_string($plain) ? $plain : false;
    }

    /*
     * A stored value's state (a SecretValue): empty, readable (a plain value, or an envelope that opens with the current
     * key or, failing that, the previous one), or unreadable. $current and $previous default to the configured keys.
     */
    public static function open($stored, $context, $current = null, $previous = null)
    {
        $stored = (string) $stored;
        if ($stored === '') return new SecretValue(SecretValue::EMPTY, '', '', $stored);
        if (!self::isSealed($stored)) return new SecretValue(SecretValue::READABLE, $stored, 'plain', $stored);

        $current = $current ?? SecretKey::configured();
        $previous = $previous ?? self::previousKey();
        $plain = self::openWith($stored, $context, $current, self::INFO);
        if ($plain !== false) return new SecretValue(SecretValue::READABLE, $plain, 'current', $stored);
        if ($previous !== $current) {
            $plain = self::openWith($stored, $context, $previous, self::INFO);
            if ($plain !== false) return new SecretValue(SecretValue::READABLE, $plain, 'previous', $stored);
        }
        return new SecretValue(SecretValue::UNREADABLE, '', '', $stored);
    }

    // Whether a stored value is readable (decrypted and discarded), for the edit forms' saved state
    public static function canOpen($stored, $context, $current = null, $previous = null)
    {
        return !self::open($stored, $context, $current, $previous)->isUnreadable();
    }

    /*
     * An Account ID opened with either kind, for counts that are about which key a value needs (a backup's summary
     * can't see the registrars' rows), never for showing or using it
     */
    public static function openAccountIdEitherKind($stored, $id, $current = null, $previous = null)
    {
        $value = self::open($stored, self::context('registrar_accounts', 'account_id', $id, self::KIND_SECRET), $current, $previous);
        if (!$value->isUnreadable()) return $value;
        return self::open($stored, self::context('registrar_accounts', 'account_id', $id, self::KIND_PLAIN), $current, $previous);
    }

    /*
     * Which group a stored value counts in, for System Information's and the backups' counts: 'empty', 'plain' (stored
     * without encryption), 'current' or 'previous' (the configured key that opens it), 'damaged' (starts with the
     * prefix but isn't a well-formed envelope), or 'unverified' (well-formed, but neither configured key opens it, so
     * its own id says which key to look for)
     */
    public static function group(SecretValue $value)
    {
        if ($value->isEmpty()) return 'empty';
        if ($value->isReadable()) return $value->role;
        return self::isWellFormed($value->stored) ? 'unverified' : 'damaged';
    }

} //@formatter:on
