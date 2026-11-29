<?php
/**
 * /tests/Unit/SsoTokenTest.php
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
namespace DomainMOD\Tests\Unit;

use DomainMOD\SsoToken;
use DomainMOD\Tests\Support\TestJwk;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * Single sign-on's ID token checks (SsoToken, see .data/plans/SSO-PLAN.local.md, "Tests"): the key filter, the key a
 * token is checked with, and every claim, each refusing what it should while a valid token is accepted. The keys are
 * made in the test.
 */
class SsoTokenTest extends TestCase
{
    const NOW = 1700000000;
    const ISSUER = 'https://idp.example.com';
    const CLIENT = 'domainmod-client';
    const NONCE = 'the-nonce-value';

    protected static $rsa;
    protected static $other_rsa;
    protected static $p256;
    protected static $p384;

    public static function setUpBeforeClass(): void
    {
        self::$rsa = new TestJwk('RSA', 'rsa1');
        self::$other_rsa = new TestJwk('RSA', 'rsa1');
        self::$p256 = new TestJwk('P-256', 'ec256');
        self::$p384 = new TestJwk('P-384', 'ec384');
    }

    // A valid token's claims, with $changes merged in (a null value removes that claim)
    protected function claims(array $changes = array())
    {
        $claims = array_merge(array('iss' => self::ISSUER, 'aud' => self::CLIENT, 'sub' => 'user-123',
            'iat' => self::NOW, 'exp' => self::NOW + 300, 'nonce' => self::NONCE), $changes);
        return array_filter($claims, function ($value) { return $value !== null; });
    }

    // A token signed with the RSA key (its kid unless $kid is false)
    protected function rsaToken(array $changes = array(), $kid = 'rsa1', $signer = null)
    {
        $signer = $signer ?? self::$rsa;
        return JWT::encode($this->claims($changes), $signer->private_pem, 'RS256', $kid === false ? null : $kid);
    }

    protected function verify($token, ?array $keys = null, $issuer = self::ISSUER, $require_mfa = false)
    {
        $keys = $keys ?? SsoToken::usableKeys(array('keys' => array(self::$rsa->jwk)));
        return SsoToken::verify($token, $keys, $issuer, self::CLIENT, self::NONCE, self::NOW, $require_mfa);
    }

    protected function assertRefused($reason, $result)
    {
        $this->assertFalse($result['ok'], 'The token was accepted.');
        $this->assertSame($reason, $result['reason']);
    }

    // ===== The key filter =====

    public function testUsableKeysKeepsSigningKeysAndGivesEachItsAlgorithm()
    {
        $keys = SsoToken::usableKeys(array('keys' => array(self::$rsa->jwk, self::$p256->jwk, self::$p384->jwk)));

        $this->assertCount(3, $keys);
        // RSA keys default to RS256 (OIDC's default), and EC keys take their curve's algorithm
        $this->assertSame(array('RS256', 'ES256', 'ES384'), array_column($keys, 'alg'));
    }

    public static function droppedKeys()
    {
        return array(
            'use is enc' => array('RSA', array('use' => 'enc')),
            'key_ops without verify' => array('RSA', array('key_ops' => array('sign', 'encrypt'))),
            'key_ops that is not a list' => array('RSA', array('key_ops' => 'verify')),
            'a kid that is not a string' => array('RSA', array('kid' => 7)),
            'an alg that is not a string' => array('RSA', array('alg' => array('RS256'))),
            'a private key' => array('RSA', array('d' => 'c2VjcmV0')),
            'an RSA key with PS256' => array('RSA', array('alg' => 'PS256')),
            'an RSA key with HS256' => array('RSA', array('alg' => 'HS256')),
            'an RSA key with an EC algorithm' => array('RSA', array('alg' => 'ES256')),
            'an EC key whose alg does not match its curve' => array('P-256', array('alg' => 'ES384')),
            'a P-384 key with ES256' => array('P-384', array('alg' => 'ES256')),
            'an EC key on an unsupported curve' => array('P-256', array('crv' => 'P-521')),
            'an EC key with no curve' => array('P-256', array('crv' => null)),
            'a symmetric key' => array('RSA', array('kty' => 'oct', 'k' => 'c2VjcmV0')),
            'no kty' => array('RSA', array('kty' => null)),
            'an RSA key with a broken modulus' => array('RSA', array('n' => null)),
        );
    }

    #[DataProvider('droppedKeys')]
    public function testUsableKeysDropsWhatCantBeUsed($type, array $changes)
    {
        $base = array('RSA' => self::$rsa, 'P-256' => self::$p256, 'P-384' => self::$p384)[$type];
        $this->assertSame(array(), SsoToken::usableKeys(array('keys' => array($base->with($changes)))));
    }

    public function testUsableKeysKeepsAKeyWhoseKeyOpsIncludeVerify()
    {
        $this->assertCount(1, SsoToken::usableKeys(array('keys' => array(self::$rsa->with(array('use' => 'sig', 'key_ops' => array('verify')))))));
    }

    public function testUsableKeysNeedsAKeySet()
    {
        $this->assertSame(array(), SsoToken::usableKeys(null));
        $this->assertSame(array(), SsoToken::usableKeys('keys'));
        $this->assertSame(array(), SsoToken::usableKeys(array()));
        $this->assertSame(array(), SsoToken::usableKeys(array('keys' => 'none')));
        $this->assertSame(array(), SsoToken::usableKeys(array('keys' => array('not a key'))));
    }

    // firebase/php-jwt won't check a signature with an RSA key shorter than 2,048 bits, so a set of only those has no
    // usable key (and the stored copy counts as stale, see Sso::isStale())
    public function testAShortRsaKeyIsntUsable()
    {
        $short = new TestJwk('RSA', 'short', 1024);
        $this->assertSame(array(), SsoToken::usableKeys(array('keys' => array($short->jwk))));
        $this->assertCount(1, SsoToken::usableKeys(array('keys' => array($short->jwk, self::$rsa->jwk))));
    }

    public function testAnEncryptionOnlyKeySetHasNoUsableKey()
    {
        $set = array('keys' => array(self::$rsa->with(array('use' => 'enc')), self::$p256->with(array('use' => 'enc'))));
        $this->assertSame(array(), SsoToken::usableKeys($set));
    }

    // ===== The key a token is checked with =====

    public function testKeyForFindsTheKeyByItsKid()
    {
        $keys = SsoToken::usableKeys(array('keys' => array(self::$rsa->jwk, self::$p256->jwk)));

        $this->assertInstanceOf(Key::class, SsoToken::keyFor($keys, 'rsa1'));
        $this->assertSame('ES256', SsoToken::keyFor($keys, 'ec256')->getAlgorithm());
        $this->assertSame('unknown_kid', SsoToken::keyFor($keys, 'missing'));
    }

    public function testKeyForWithoutAKidNeedsExactlyOneKey()
    {
        $one = SsoToken::usableKeys(array('keys' => array(self::$rsa->with(array('kid' => null)))));
        $two = SsoToken::usableKeys(array('keys' => array(self::$rsa->jwk, self::$p256->jwk)));

        $this->assertInstanceOf(Key::class, SsoToken::keyFor($one, null));
        $this->assertSame('no_key', SsoToken::keyFor($two, null));
        $this->assertSame('no_key', SsoToken::keyFor(array(), null));
    }

    public function testTwoKeysWithOneKidAreRefused()
    {
        $keys = SsoToken::usableKeys(array('keys' => array(self::$rsa->jwk, self::$other_rsa->jwk)));
        $this->assertSame('no_key', SsoToken::keyFor($keys, 'rsa1'));
        $this->assertSame('no_key', SsoToken::keyFor($keys, 'rsa1', 'RS256'));
    }

    // An RSA and an EC key under one kid: the token's algorithm picks the key
    public function testTheTokensAlgorithmPicksBetweenKeysThatShareAKid()
    {
        $keys = SsoToken::usableKeys(array('keys' => array(self::$rsa->jwk, self::$p256->with(array('kid' => 'rsa1')))));
        $this->assertSame('RS256', SsoToken::keyFor($keys, 'rsa1', 'RS256')->getAlgorithm());
        $this->assertSame('ES256', SsoToken::keyFor($keys, 'rsa1', 'ES256')->getAlgorithm());
        $this->assertSame('no_key', SsoToken::keyFor($keys, 'rsa1', 'ES384'));
        $this->assertSame('no_key', SsoToken::keyFor($keys, 'rsa1'));
    }

    // ===== Signatures and algorithms =====

    public function testAValidTokenIsAccepted()
    {
        $result = $this->verify($this->rsaToken());

        $this->assertTrue($result['ok']);
        $this->assertSame('user-123', $result['subject']);
        $this->assertSame(self::CLIENT, $result['claims']->aud);
    }

    public function testTheLibrarysClockIsPutBack()
    {
        $leeway = JWT::$leeway;
        $timestamp = JWT::$timestamp;
        $this->verify($this->rsaToken());
        $this->verify($this->rsaToken(array('exp' => self::NOW - 1000)));

        $this->assertSame($leeway, JWT::$leeway);
        $this->assertSame($timestamp, JWT::$timestamp);
    }

    public function testAWrongSignatureIsRefused()
    {
        // Signed with another key that claims the same kid
        $this->assertRefused('signature', $this->verify($this->rsaToken(array(), 'rsa1', self::$other_rsa)));

        // A changed payload under the original signature
        $parts = explode('.', $this->rsaToken());
        $parts[1] = TestJwk::b64url(json_encode($this->claims(array('sub' => 'someone-else'))));
        $this->assertRefused('signature', $this->verify(implode('.', $parts)));
    }

    public static function refusedAlgorithms()
    {
        return array('none' => array('none'), 'HS256' => array('HS256'), 'PS256' => array('PS256'),
            'lower case' => array('rs256'), 'missing' => array(null));
    }

    #[DataProvider('refusedAlgorithms')]
    public function testOnlyTheListedAlgorithmsAreAccepted($alg)
    {
        $header = array('typ' => 'JWT', 'kid' => 'rsa1');
        if ($alg !== null) $header['alg'] = $alg;
        $this->assertRefused('algorithm', $this->verify(TestJwk::unsigned($header, $this->claims())));
    }

    public function testAnHs256TokenSignedWithThePublicKeyIsRefused()
    {
        // The classic confusion attack: the RSA public key used as an HMAC secret
        $token = JWT::encode($this->claims(), json_encode(self::$rsa->jwk), 'HS256', 'rsa1');
        $this->assertRefused('algorithm', $this->verify($token));
    }

    public function testATokenThatIsNotAJwtIsRefused()
    {
        $this->assertRefused('malformed', $this->verify('not.a-token'));
        $this->assertRefused('malformed', $this->verify('only-one-part'));
        $this->assertRefused('malformed', $this->verify(null));
        $this->assertRefused('malformed', $this->verify(TestJwk::unsigned(array('alg' => 'RS256', 'kid' => 7), $this->claims())));
    }

    public function testAnUnknownKidSaysSo()
    {
        $this->assertRefused('unknown_kid', $this->verify($this->rsaToken(array(), 'rotated-key')));
    }

    public function testATokenWithoutAKidAgainstOneKeyAndTwo()
    {
        $one = SsoToken::usableKeys(array('keys' => array(self::$rsa->with(array('kid' => null)))));
        $two = SsoToken::usableKeys(array('keys' => array(self::$rsa->with(array('kid' => null)), self::$p256->jwk)));
        $token = $this->rsaToken(array(), false);

        $this->assertTrue($this->verify($token, $one)['ok']);
        $this->assertRefused('no_key', $this->verify($token, $two));
    }

    public function testEcKeysOnBothCurves()
    {
        $keys = SsoToken::usableKeys(array('keys' => array(self::$p256->jwk, self::$p384->jwk)));

        // A P-256 key with no alg is used as ES256
        $this->assertTrue($this->verify(JWT::encode($this->claims(), self::$p256->private_pem, 'ES256', 'ec256'), $keys)['ok']);
        $this->assertTrue($this->verify(JWT::encode($this->claims(), self::$p384->private_pem, 'ES384', 'ec384'), $keys)['ok']);
        // A token whose alg isn't its key's is refused
        $this->assertFalse($this->verify(JWT::encode($this->claims(), self::$p384->private_pem, 'ES384', 'ec256'), $keys)['ok']);
    }

    public function testARsaTokenCheckedAgainstAnEcKeyIsRefused()
    {
        $keys = SsoToken::usableKeys(array('keys' => array(self::$p256->with(array('kid' => 'rsa1')))));
        $this->assertFalse($this->verify($this->rsaToken(), $keys)['ok']);
    }

    // ===== The claims =====

    public function testAWrongIssuerIsRefused()
    {
        $this->assertRefused('issuer', $this->verify($this->rsaToken(array('iss' => 'https://evil.example.com'))));
        $this->assertRefused('issuer', $this->verify($this->rsaToken(array('iss' => self::ISSUER . '/'))));
        $this->assertRefused('issuer', $this->verify($this->rsaToken(array('iss' => null))));
    }

    public function testGooglesShortIssuerIsAcceptedOnlyForGoogle()
    {
        $token = $this->rsaToken(array('iss' => 'accounts.google.com'));

        $this->assertTrue($this->verify($token, null, 'https://accounts.google.com')['ok']);
        $this->assertTrue($this->verify($this->rsaToken(array('iss' => 'https://accounts.google.com')), null, 'https://accounts.google.com')['ok']);
        $this->assertRefused('issuer', $this->verify($token));
    }

    public function testTheAudienceMustBeTheClientAlone()
    {
        $this->assertRefused('audience', $this->verify($this->rsaToken(array('aud' => 'another-client'))));
        $this->assertRefused('audience', $this->verify($this->rsaToken(array('aud' => array(self::CLIENT, 'another-client')))));
        $this->assertRefused('audience', $this->verify($this->rsaToken(array('aud' => null))));
        // A list with only the client in it is fine
        $this->assertTrue($this->verify($this->rsaToken(array('aud' => array(self::CLIENT))))['ok']);
    }

    public function testAWrongAzpIsRefused()
    {
        $this->assertRefused('azp', $this->verify($this->rsaToken(array('azp' => 'another-client'))));
        $this->assertTrue($this->verify($this->rsaToken(array('azp' => self::CLIENT)))['ok']);
    }

    public static function badSubjects()
    {
        return array('missing' => array(null), 'empty' => array(''), 'too long' => array(str_repeat('a', 256)),
            'not ASCII' => array('usér'), 'a control character' => array("user\n"), 'not a string' => array(123));
    }

    #[DataProvider('badSubjects')]
    public function testABadSubjectIsRefused($subject)
    {
        $this->assertRefused('subject', $this->verify($this->rsaToken(array('sub' => $subject))));
    }

    public function testTheLongestSubjectIsAccepted()
    {
        $this->assertSame(str_repeat('a', 255), $this->verify($this->rsaToken(array('sub' => str_repeat('a', 255))))['subject']);
        $this->assertTrue(SsoToken::validSubject('a'));
        $this->assertFalse(SsoToken::validSubject(str_repeat('a', 256)));
    }

    public function testExpAndIatMustBeIntegers()
    {
        $this->assertRefused('exp', $this->verify($this->rsaToken(array('exp' => null))));
        $this->assertRefused('exp', $this->verify($this->rsaToken(array('exp' => (string) (self::NOW + 300)))));
        $this->assertRefused('exp', $this->verify($this->rsaToken(array('exp' => self::NOW + 300.5))));
        $this->assertRefused('iat', $this->verify($this->rsaToken(array('iat' => null))));
        $this->assertRefused('iat', $this->verify($this->rsaToken(array('iat' => (string) self::NOW))));
        $this->assertRefused('iat', $this->verify($this->rsaToken(array('iat' => self::NOW + 0.5))));
    }

    public function testAnExpiredTokenIsRefused()
    {
        $this->assertRefused('expired', $this->verify($this->rsaToken(array('iat' => self::NOW - 1000, 'exp' => self::NOW - 61))));
        // Within the 60 seconds of leeway it's still accepted
        $this->assertTrue($this->verify($this->rsaToken(array('iat' => self::NOW - 1000, 'exp' => self::NOW - 30)))['ok']);
    }

    public function testATokenIssuedInTheFutureIsRefused()
    {
        $this->assertRefused('not_yet_valid', $this->verify($this->rsaToken(array('iat' => self::NOW + 3600, 'exp' => self::NOW + 7200))));
        // The library skips its own iat check when nbf is present, so a current nbf mustn't let it through
        $this->assertRefused('not_yet_valid', $this->verify($this->rsaToken(array('iat' => self::NOW + 3600, 'exp' => self::NOW + 7200,
            'nbf' => self::NOW))));
        // A future nbf is refused too
        $this->assertRefused('not_yet_valid', $this->verify($this->rsaToken(array('nbf' => self::NOW + 3600))));
    }

    public function testAWrongNonceIsRefused()
    {
        $this->assertRefused('nonce', $this->verify($this->rsaToken(array('nonce' => 'another-nonce'))));
        $this->assertRefused('nonce', $this->verify($this->rsaToken(array('nonce' => null))));
        $this->assertRefused('nonce', $this->verify($this->rsaToken(array('nonce' => 12345))));
        // An empty expected nonce never matches, not even an empty claim
        $keys = SsoToken::usableKeys(array('keys' => array(self::$rsa->jwk)));
        $this->assertRefused('nonce', SsoToken::verify($this->rsaToken(array('nonce' => '')), $keys, self::ISSUER, self::CLIENT, '', self::NOW));
    }

    public function testMfaIsCheckedWhenRequired()
    {
        $this->assertRefused('mfa', $this->verify($this->rsaToken(array('amr' => array('pwd'))), null, self::ISSUER, true));
        $this->assertRefused('mfa', $this->verify($this->rsaToken(), null, self::ISSUER, true));
        $this->assertRefused('mfa', $this->verify($this->rsaToken(array('amr' => 'mfa')), null, self::ISSUER, true));
        $this->assertTrue($this->verify($this->rsaToken(array('amr' => array('pwd', 'mfa'))), null, self::ISSUER, true)['ok']);
        // Not required: amr doesn't matter
        $this->assertTrue($this->verify($this->rsaToken(array('amr' => array('pwd'))))['ok']);
    }

    public function testEntraIdsSubjectIsItsOid()
    {
        $issuer = 'https://login.microsoftonline.com/0a1b2c3d-tenant/v2.0';
        $result = $this->verify($this->rsaToken(array('iss' => $issuer, 'oid' => 'object-id-1')), null, $issuer);

        $this->assertTrue($result['ok']);
        $this->assertSame('object-id-1', $result['subject']);
        // Without a valid oid, the token is refused
        $this->assertRefused('subject', $this->verify($this->rsaToken(array('iss' => $issuer)), null, $issuer));
        $this->assertRefused('subject', $this->verify($this->rsaToken(array('iss' => $issuer, 'oid' => '')), null, $issuer));
    }

    public function testTheProviderKinds()
    {
        $this->assertTrue(SsoToken::isGoogle('https://accounts.google.com'));
        $this->assertFalse(SsoToken::isGoogle('accounts.google.com'));
        $this->assertFalse(SsoToken::isGoogle('https://accounts.google.com/'));
        $this->assertTrue(SsoToken::isEntra('https://login.microsoftonline.com/tenant/v2.0'));
        $this->assertFalse(SsoToken::isEntra('https://login.microsoftonline.com/tenant/v2.0/'));
        $this->assertFalse(SsoToken::isEntra('https://login.microsoftonline.com/tenant'));
        $this->assertFalse(SsoToken::isEntra('https://login.microsoftonline.com/a/b/v2.0'));
        $this->assertFalse(SsoToken::isEntra('https://login.microsoftonline.com.evil.example/tenant/v2.0'));
    }

} //@formatter:on
