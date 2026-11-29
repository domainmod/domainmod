<?php
/**
 * /tests/Support/SsoFixtures.php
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
namespace DomainMOD\Tests\Support;

use DomainMOD\Sso;

/*
 * Single sign-on's test data: a provider row, a discovery document, and the answers a RecordingPdo needs for
 * Sso::isAvailableNow() to find a 5.0.0 database with both tables, every new column, and the provider's one row.
 */
class SsoFixtures
{
    const ISSUER = 'https://idp.example.com';
    const FULL_URL = 'https://dm.example.com/dm';
    // A key set with one usable key (an EC P-256 public key made for these tests, whose private key was thrown away), so
    // the stored copy counts as usable (Sso::isStale())
    const JWKS = '{"keys":[{"kty":"EC","crv":"P-256","kid":"fixture","use":"sig","x":"XX2SUHOtmRcDElvzzi0bU-Acv5dFzFFh4z0tw7xb1FM","y":"zz-IuaCndprqXQklAVXzOWgpzVL8tV-XWnNf0f_6wRQ"}]}';

    // The provider's discovery document
    public static function discovery(array $changes = array())
    {
        return array_merge(array(
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER . '/authorize',
            'token_endpoint' => self::ISSUER . '/token',
            'jwks_uri' => self::ISSUER . '/jwks',
            'end_session_endpoint' => self::ISSUER . '/logout',
            'token_endpoint_auth_methods_supported' => array('client_secret_basic', 'client_secret_post')), $changes);
    }

    // The provider's row 1, turned on, with keys fetched now
    public static function provider(array $changes = array())
    {
        return array_merge(array(
            'id' => '1', 'active' => '1', 'name' => 'Example IdP', 'issuer' => self::ISSUER, 'client_id' => 'dm-client',
            'client_secret' => 'plain-secret', 'client_auth' => 'basic', 'scopes' => '', 'link_by_email' => '0',
            'create_users' => '0', 'allowed_domains' => 'example.com', 'group_roles' => '0', 'groups_claim' => 'groups',
            'admin_group' => 'dm-admins', 'readwrite_group' => 'dm-editors', 'readonly_group' => 'dm-viewers',
            'require_mfa' => '0', 'provider_logout' => '0', 'session_hours' => '12', 'revision' => '4',
            'discovery' => json_encode(self::discovery()), 'jwks' => self::JWKS, 'cache_time' => gmdate('Y-m-d H:i:s'),
            'cache_attempt_time' => gmdate('Y-m-d H:i:s'), 'cache_version' => '9', 'registration' => '0'), $changes);
    }

    // INFORMATION_SCHEMA's rows for a 5.0.0 database (TABLE_NAME, COLUMN_NAME, COLUMN_DEFAULT)
    public static function schemaRows()
    {
        $rows = array(array('sso_providers', 'id', null), array('user_identities', 'id', null));
        foreach (array_keys(Sso::USER_COLUMNS) as $column) {
            $rows[] = array('users', $column, in_array($column, Sso::GRANDFATHERED, true) ? '0' : "'1'");
        }
        foreach (array_keys(Sso::SETTINGS_COLUMNS) as $column) $rows[] = array('settings', $column, "'0'");
        return $rows;
    }

    /*
     * RecordingPdo answers for an available database with $provider as its one row, then $extra (checked first, so
     * a test can answer any other query)
     */
    public static function answers($provider = null, $db_version = '5.0.0', array $extra = array())
    {
        $provider = $provider ?? self::provider();
        $rows = array();
        foreach (self::schemaRows() as $row) $rows[] = array('TABLE_NAME' => $row[0], 'COLUMN_NAME' => $row[1], 'COLUMN_DEFAULT' => $row[2]);
        return $extra + array(
            'INFORMATION_SCHEMA.COLUMNS' => array($rows),
            'SELECT db_version FROM settings' => array(array(array('db_version' => $db_version))),
            'FROM sso_providers ORDER BY id LIMIT 2' => array($provider === false ? array() : array($provider)));
    }

} //@formatter:on
