<?php
/**
 * /classes/DomainMOD/BulkPreviewTokens.php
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
 * The previews the Bulk Updater keeps in the session until they're applied (SslBulk for SSL certificates, SubdomainBulk
 * for Add Subdomains), each under a random token, in its own session key, so one page's token can't be read as
 * another's. A token is used once, expires after TOKEN_LIFETIME seconds, and is tied to the user who made it.
 */
class BulkPreviewTokens
{
    const TOKEN_LIFETIME = 1800;    // seconds a preview can be applied for
    const MAX_TOKENS = 5;           // previews kept per session key, the oldest dropped first

    /*
     * Saves a preview in the session under $key and returns its token. At most MAX_TOKENS are kept, the oldest dropped
     * first, and expired ones are dropped too.
     */
    public static function saveToken(array &$session, $key, $user_id, array $data, $now)
    {
        $previews = is_array($session[$key] ?? null) ? $session[$key] : array();
        foreach ($previews as $token => $preview) {
            if (!is_array($preview) || (int) ($preview['created'] ?? 0) + self::TOKEN_LIFETIME < (int) $now) unset($previews[$token]);
        }
        uasort($previews, function ($a, $b) {
            return (int) $a['created'] <=> (int) $b['created'];
        });
        while (count($previews) >= self::MAX_TOKENS) array_shift($previews);

        $token = bin2hex(random_bytes(16));
        $data['user_id'] = (int) $user_id;
        $data['created'] = (int) $now;
        $previews[$token] = $data;
        $session[$key] = $previews;

        return $token;
    }

    /*
     * The preview saved under a token in $key: array(data, error), with error '' when it can be used, or 'missing'
     * (never saved, or already used), 'expired', or 'user' (saved for someone else). It stays saved: dropToken() removes
     * it.
     */
    public static function readToken(array $session, $key, $token, $user_id, $now)
    {
        $previews = is_array($session[$key] ?? null) ? $session[$key] : array();
        if (!is_string($token) || !preg_match('/^[0-9a-f]{32}$/', $token) || !isset($previews[$token])
            || !is_array($previews[$token])) {
            return array(null, 'missing');
        }
        $data = $previews[$token];
        if ((int) $data['created'] + self::TOKEN_LIFETIME < (int) $now) return array(null, 'expired');
        if ((int) $data['user_id'] !== (int) $user_id) return array(null, 'user');
        return array($data, '');
    }

    public static function dropToken(array &$session, $key, $token)
    {
        if (is_string($token) && isset($session[$key][$token])) unset($session[$key][$token]);
    }

    // The message for one of readToken()'s errors
    public static function tokenMessage($error)
    {
        if ($error === 'expired') {
            return _('That preview has expired. Please check the list and preview it again.');
        }
        return _("That preview can't be applied anymore. Please check the list and preview it again.");
    }

} //@formatter:on
