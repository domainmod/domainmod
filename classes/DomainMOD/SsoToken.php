<?php
/**
 * /classes/DomainMOD/SsoToken.php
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

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/*
 * Single sign-on's ID token checks (see .data/plans/SSO-PLAN.local.md, "The sign-in flow", step 5): the signature with
 * the provider's keys, through firebase/php-jwt, then every claim DomainMOD relies on. Only RS256, RS384, RS512, ES256,
 * and ES384 are accepted, never none, an HMAC algorithm, or PS256. The key filter (usableKeys()) is shared with the
 * Single Sign-On page's Test and with every refresh of the stored keys, so all three agree on which keys count.
 */
class SsoToken
{
    const ALGORITHMS = array('RS256', 'RS384', 'RS512', 'ES256', 'ES384');
    // The curves DomainMOD accepts, with the algorithm each implies
    const CURVES = array('P-256' => 'ES256', 'P-384' => 'ES384');
    // The shortest RSA key firebase/php-jwt checks a signature with
    const RSA_MIN_BITS = 2048;
    // Seconds of leeway for exp, iat, and nbf
    const LEEWAY = 60;
    // Google's issuer, and the other spelling its ID tokens may carry
    const GOOGLE_ISSUER = 'https://accounts.google.com';
    const GOOGLE_ISSUER_SHORT = 'accounts.google.com';
    // The longest subject identifier OIDC allows (and user_identities.subject holds)
    const SUBJECT_MAX = 255;

    /*
     * The keys DomainMOD can use from a key set (the decoded JSON), each with the algorithm its type implies when it has
     * none (RSA keys RS256, OIDC's default, and EC keys ES256 on P-256 or ES384 on P-384). Keys whose use isn't sig,
     * whose key_ops don't include verify, whose type, curve, and alg don't agree, that are private keys, RSA keys shorter
     * than 2,048 bits, or that firebase/php-jwt can't read are dropped. Returns a list of the keys as arrays.
     */
    public static function usableKeys($jwks)
    {
        if (!is_array($jwks) || !isset($jwks['keys']) || !is_array($jwks['keys'])) return array();

        $usable = array();
        foreach ($jwks['keys'] as $jwk) {
            if (!is_array($jwk) || !isset($jwk['kty']) || !is_string($jwk['kty'])) continue;
            if (array_key_exists('use', $jwk) && $jwk['use'] !== 'sig') continue;
            if (array_key_exists('key_ops', $jwk) && (!is_array($jwk['key_ops']) || !in_array('verify', $jwk['key_ops'], true))) continue;
            if (array_key_exists('kid', $jwk) && !is_string($jwk['kid'])) continue;
            if (array_key_exists('alg', $jwk) && !is_string($jwk['alg'])) continue;
            if (isset($jwk['d'])) continue;

            if ($jwk['kty'] === 'RSA') {
                $alg = $jwk['alg'] ?? 'RS256';
                if (!in_array($alg, array('RS256', 'RS384', 'RS512'), true)) continue;
            } elseif ($jwk['kty'] === 'EC') {
                $curve = $jwk['crv'] ?? null;
                if (!is_string($curve) || !isset(self::CURVES[$curve])) continue;
                $alg = $jwk['alg'] ?? self::CURVES[$curve];
                if ($alg !== self::CURVES[$curve]) continue;
            } else {
                continue;
            }
            $jwk['alg'] = $alg;

            try {
                $key = JWK::parseKey($jwk);
                if ($key === null) continue;
                // firebase/php-jwt refuses RSA keys shorter than 2,048 bits when it checks a signature, so they're
                // dropped here too, or a key set of only short keys would look usable while every sign-in failed
                if ($jwk['kty'] === 'RSA') {
                    $material = $key->getKeyMaterial();
                    $details = $material instanceof \OpenSSLAsymmetricKey ? openssl_pkey_get_details($material) : false;
                    if (!is_array($details) || (int) ($details['bits'] ?? 0) < self::RSA_MIN_BITS) continue;
                }
            } catch (\Throwable $e) {
                continue;
            }
            $usable[] = $jwk;
        }

        return $usable;
    }

    /*
     * The Key to check a token with: by its kid among the usable keys, or, for a token without one, the only usable key
     * when there's exactly one. When keys share the kid, the token's algorithm ($alg, from its header) picks between
     * them, as a key set may publish an RSA and an EC key under one kid. Returns a Key, or 'unknown_kid' (the token names
     * a key the set doesn't have, so a refresh may find it), or 'no_key' (no kid and not exactly one key, or the kid
     * still names more than one key, or none for the token's algorithm).
     */
    public static function keyFor(array $usable, $kid, $alg = null)
    {
        if ($kid === null) {
            if (count($usable) !== 1) return 'no_key';
            return JWK::parseKey($usable[0]);
        }

        $found = array();
        foreach ($usable as $jwk) {
            if (isset($jwk['kid']) && $jwk['kid'] === $kid) $found[] = $jwk;
        }
        if (count($found) === 0) return 'unknown_kid';
        if (count($found) > 1 && is_string($alg)) {
            $found = array_values(array_filter($found, function ($jwk) use ($alg) { return $jwk['alg'] === $alg; }));
        }
        if (count($found) !== 1) return 'no_key';
        return JWK::parseKey($found[0]);
    }

    // The token's header, decoded without checking anything, or null
    public static function header($id_token)
    {
        if (!is_string($id_token)) return null;
        $parts = explode('.', $id_token);
        if (count($parts) !== 3) return null;
        try {
            $header = JWT::jsonDecode(JWT::urlsafeB64Decode($parts[0]));
        } catch (\Throwable $e) {
            return null;
        }
        return is_object($header) ? $header : null;
    }

    // The token's key id from its header, or null when it has none (a kid that isn't a string counts as broken: false)
    public static function kidOf($id_token)
    {
        $header = self::header($id_token);
        if ($header === null) return false;
        if (!property_exists($header, 'kid')) return null;
        return is_string($header->kid) ? $header->kid : false;
    }

    // Whether $issuer is Google's
    public static function isGoogle($issuer)
    {
        return (string) $issuer === self::GOOGLE_ISSUER;
    }

    // Whether $issuer is a Microsoft Entra ID tenant's v2.0 issuer
    public static function isEntra($issuer)
    {
        return preg_match('~^https://login\.microsoftonline\.com/[^/?#]+/v2\.0$~', (string) $issuer) === 1;
    }

    // A subject identifier as OIDC defines it: a non-empty string of at most 255 ASCII characters
    public static function validSubject($subject)
    {
        return is_string($subject) && preg_match('/^[\x20-\x7E]{1,' . self::SUBJECT_MAX . '}$/D', $subject) === 1;
    }

    /*
     * Checks an ID token and returns array('ok' => true, 'claims' => the claims, 'subject' => the subject DomainMOD
     * stores: sub, or Entra ID's oid), or array('ok' => false, 'reason' => why, for the log). $usable is
     * usableKeys()'s list. A reason of 'unknown_kid' means the token names a key the set doesn't have.
     */
    public static function verify($id_token, array $usable, $issuer, $client_id, $nonce, $now, $require_mfa = false)
    {
        $refuse = function ($reason) { return array('ok' => false, 'reason' => $reason); };

        $header = self::header($id_token);
        if ($header === null) return $refuse('malformed');
        if (!isset($header->alg) || !is_string($header->alg) || !in_array($header->alg, self::ALGORITHMS, true)) return $refuse('algorithm');

        $kid = self::kidOf($id_token);
        if ($kid === false) return $refuse('malformed');
        try {
            $key = self::keyFor($usable, $kid, $header->alg);
        } catch (\Throwable $e) {
            $key = 'no_key';
        }
        if (is_string($key)) return $refuse($key);
        if (!$key instanceof Key) return $refuse('no_key');

        // The library's clock and leeway are static, so they're set for this check and put back after it
        $saved_leeway = JWT::$leeway;
        $saved_timestamp = JWT::$timestamp;
        JWT::$leeway = self::LEEWAY;
        JWT::$timestamp = (int) $now;
        try {
            $claims = JWT::decode($id_token, $key);
        } catch (\Firebase\JWT\ExpiredException $e) {
            return $refuse('expired');
        } catch (\Firebase\JWT\BeforeValidException $e) {
            return $refuse('not_yet_valid');
        } catch (\Firebase\JWT\SignatureInvalidException $e) {
            return $refuse('signature');
        } catch (\Throwable $e) {
            return $refuse('invalid');
        } finally {
            JWT::$leeway = $saved_leeway;
            JWT::$timestamp = $saved_timestamp;
        }

        // The issuer, exactly (Google's ID tokens may carry either spelling of its issuer)
        $token_issuer = $claims->iss ?? null;
        $issuer_ok = is_string($token_issuer) && $token_issuer === (string) $issuer;
        if (!$issuer_ok && self::isGoogle($issuer) && $token_issuer === self::GOOGLE_ISSUER_SHORT) $issuer_ok = true;
        if (!$issuer_ok) return $refuse('issuer');

        // The audience: the client ID, alone (a token also meant for another client isn't trusted)
        $aud = $claims->aud ?? null;
        if (is_array($aud)) $aud = count($aud) === 1 ? $aud[0] : null;
        if (!is_string($aud) || $aud !== (string) $client_id) return $refuse('audience');
        if (property_exists($claims, 'azp') && (!is_string($claims->azp) || $claims->azp !== (string) $client_id)) return $refuse('azp');

        // exp and iat, both present and integers. iat is checked here, since the library skips its own check whenever
        // nbf is present.
        if (!isset($claims->exp) || !is_int($claims->exp)) return $refuse('exp');
        if (!isset($claims->iat) || !is_int($claims->iat)) return $refuse('iat');
        if ((int) $now - self::LEEWAY >= $claims->exp) return $refuse('expired');
        if ($claims->iat > (int) $now + self::LEEWAY) return $refuse('not_yet_valid');

        if (!isset($claims->nonce) || !is_string($claims->nonce) || !is_string($nonce) || $nonce === ''
            || !hash_equals($nonce, $claims->nonce)) {
            return $refuse('nonce');
        }

        if (!self::validSubject($claims->sub ?? null)) return $refuse('subject');
        $subject = $claims->sub;
        if (self::isEntra($issuer)) {
            if (!self::validSubject($claims->oid ?? null)) return $refuse('subject');
            $subject = $claims->oid;
        }

        if ($require_mfa) {
            $amr = $claims->amr ?? null;
            if (!is_array($amr) || !in_array('mfa', $amr, true)) return $refuse('mfa');
        }

        return array('ok' => true, 'claims' => $claims, 'subject' => $subject);
    }

} //@formatter:on
