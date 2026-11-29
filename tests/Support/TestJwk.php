<?php
/**
 * /tests/Support/TestJwk.php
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

/*
 * Signing keys made in the test, for single sign-on's ID token checks: an RSA or EC (P-256 or P-384) key pair, its
 * private key as PEM for Firebase\JWT\JWT::encode(), and its public key as a JWK (n and e, or crv, x, and y, in
 * base64url form), so no key ever comes from a file or the network.
 */
class TestJwk
{
    public $private_pem;
    public $jwk;

    // $type is 'RSA', 'P-256', or 'P-384', and $bits an RSA key's length
    public function __construct($type, $kid = null, $bits = 2048)
    {
        if ($type === 'RSA') {
            $key = self::newKey(array('private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits));
            $details = openssl_pkey_get_details($key);
            $this->jwk = array('kty' => 'RSA', 'n' => self::b64url($details['rsa']['n']), 'e' => self::b64url($details['rsa']['e']));
        } else {
            $curves = array('P-256' => array('prime256v1', 32), 'P-384' => array('secp384r1', 48));
            list($curve, $bytes) = $curves[$type];
            $key = self::newKey(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve));
            $details = openssl_pkey_get_details($key);
            // A coordinate with leading zero bytes comes back shorter, and a JWK's are always the curve's full length
            $this->jwk = array('kty' => 'EC', 'crv' => $type,
                'x' => self::b64url(str_pad($details['ec']['x'], $bytes, "\0", STR_PAD_LEFT)),
                'y' => self::b64url(str_pad($details['ec']['y'], $bytes, "\0", STR_PAD_LEFT)));
        }
        if ($kid !== null) $this->jwk['kid'] = $kid;
        if (!openssl_pkey_export($key, $pem)) openssl_pkey_export($key, $pem, null, self::settings());
        $this->private_pem = $pem;
    }

    /*
     * A new key with PHP's own OpenSSL config, or, where that fails (Debian's packaged PHP has no default config that
     * openssl_pkey_new() can read), with a minimal config of its own, as TestCertificates does
     */
    private static function newKey(array $options)
    {
        $key = @openssl_pkey_new($options);
        while (openssl_error_string() !== false) {
        }
        if ($key === false) $key = openssl_pkey_new($options + self::settings());
        if ($key === false) throw new \RuntimeException("Couldn't make a test key: " . (string) openssl_error_string());
        return $key;
    }

    // The 'config' setting pointing at that minimal config, made once per process
    private static function settings()
    {
        static $config = null;
        if ($config === null) {
            $config = tempnam(sys_get_temp_dir(), 'domainmod-test-jwk-cnf-');
            file_put_contents($config, "[ req ]\ndistinguished_name = dn\n[ dn ]\n");
            register_shutdown_function(function () use ($config) { @unlink($config); });
        }
        return array('config' => $config);
    }

    // $value in base64url form, without padding
    public static function b64url($value)
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    // The JWK with $changes merged in (a null value removes that member)
    public function with(array $changes)
    {
        $jwk = array_merge($this->jwk, $changes);
        return array_filter($jwk, function ($value) { return $value !== null; });
    }

    // A token with any header and claims, and a made-up signature, for checks that never reach the signature
    public static function unsigned(array $header, array $claims, $signature = 'c2lnbmF0dXJl')
    {
        return self::b64url(json_encode($header)) . '.' . self::b64url(json_encode($claims)) . '.' . $signature;
    }

} //@formatter:on
