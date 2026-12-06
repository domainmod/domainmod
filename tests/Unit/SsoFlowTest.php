<?php
/**
 * /tests/Unit/SsoFlowTest.php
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

use DomainMOD\Sso;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Tests\Support\SsoFixtures;
use DomainMOD\Tests\Support\TestJwk;
use DomainMOD\Tests\Support\PublicResolver;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Single sign-on's flow (Sso, see .data/plans/SSO-PLAN.local.md, "Tests"): PKCE, the discovery document and keys, the
 * key refresh's claim and conditional save, the addresses and HTTPS conditions, the pending entries a flow starts, and
 * the code exchange, with the network replaced by Sso::$fetcher. Each test runs in its own process, since it defines
 * WEB_ROOT and DIR_TEMP (the restore generation lives there).
 */
#[RunTestsInSeparateProcesses]
class SsoFlowTest extends TestCase
{
    protected $temp;

    protected function setUp(): void
    {
        $this->temp = sys_get_temp_dir() . '/domainmod-sso-flow-' . bin2hex(random_bytes(6));
        mkdir($this->temp);
        define('DIR_TEMP', $this->temp);
        define('WEB_ROOT', '/dm');
        define('DEBUG_MODE', 0);
        // The token endpoint's destination is checked without a request, so its host gets a public address
        PublicResolver::install();
        define('SOFTWARE_TITLE', 'DomainMOD');
        $GLOBALS['force_https'] = 1;
        $_SESSION = array();
        Sso::$fetcher = null;
        Sso::forgetAvailability();
    }

    protected function tearDown(): void
    {
        Sso::$fetcher = null;
        PublicResolver::uninstall();
        $_SESSION = array();
        $this->removeTemp();
    }

    protected function removeTemp()
    {
        if (!is_dir($this->temp)) return;
        foreach (scandir($this->temp) as $name) {
            if ($name !== '.' && $name !== '..') unlink($this->temp . '/' . $name);
        }
        rmdir($this->temp);
    }

    // ===== PKCE and client authentication =====

    public function testThePkceChallengeMatchesRfc7636()
    {
        // RFC 7636, Appendix B
        $this->assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', Sso::pkceChallenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'));
    }

    public function testAVerifierIsSixtyFourUnreservedCharacters()
    {
        $verifier = Sso::pkceVerifier();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{64}$/', $verifier);
        $this->assertNotSame($verifier, Sso::pkceVerifier());
    }

    public function testBasicCredentialsFormEncodeTheIdAndSecret()
    {
        // RFC 6749 section 2.3.1: each part is form-encoded before they're joined, so a + or : in the secret survives
        $credentials = Sso::basicCredentials('client:id', 'a+b:c d/e');
        $this->assertSame('client%3Aid:a%2Bb%3Ac+d%2Fe', base64_decode($credentials));
    }

    // ===== The discovery document =====

    public function testAGoodDiscoveryDocumentPasses()
    {
        $this->assertSame('', Sso::discoveryProblem(SsoFixtures::discovery(), SsoFixtures::ISSUER, 'basic'));
        $this->assertSame('', Sso::discoveryProblem(SsoFixtures::discovery(), SsoFixtures::ISSUER, 'post'));
    }

    public function testADiscoveryDocumentWithAnotherIssuerIsRefused()
    {
        $this->assertNotSame('', Sso::discoveryProblem(SsoFixtures::discovery(array('issuer' => 'https://evil.example.com')), SsoFixtures::ISSUER, 'basic'));
        // Exactly: a trailing slash is another issuer
        $this->assertNotSame('', Sso::discoveryProblem(SsoFixtures::discovery(array('issuer' => SsoFixtures::ISSUER . '/')), SsoFixtures::ISSUER, 'basic'));
        $this->assertNotSame('', Sso::discoveryProblem(SsoFixtures::discovery(array('issuer' => null)), SsoFixtures::ISSUER, 'basic'));
    }

    public function testEveryEndpointMustBeHttps()
    {
        foreach (array('authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint', 'end_session_endpoint') as $name) {
            $doc = SsoFixtures::discovery(array($name => 'http://idp.example.com/' . $name));
            $this->assertSame('Every address in the discovery document has to be an https:// address, without a # part.',
                Sso::discoveryProblem($doc, SsoFixtures::ISSUER, 'basic'), $name);
        }
    }

    public function testTheMainEndpointsMustBeThere()
    {
        foreach (array('authorization_endpoint', 'token_endpoint', 'jwks_uri') as $name) {
            $doc = SsoFixtures::discovery();
            unset($doc[$name]);
            $this->assertNotSame('', Sso::discoveryProblem($doc, SsoFixtures::ISSUER, 'basic'), $name);
        }
        $this->assertNotSame('', Sso::discoveryProblem('not a document', SsoFixtures::ISSUER, 'basic'));
    }

    public function testTheChosenClientAuthenticationMustBeListed()
    {
        $basic_only = SsoFixtures::discovery(array('token_endpoint_auth_methods_supported' => array('client_secret_basic')));
        $this->assertNotSame('', Sso::discoveryProblem($basic_only, SsoFixtures::ISSUER, 'post'));

        // No list means only Client Secret Basic
        $none = SsoFixtures::discovery();
        unset($none['token_endpoint_auth_methods_supported']);
        $this->assertSame('', Sso::discoveryProblem($none, SsoFixtures::ISSUER, 'basic'));
        $this->assertNotSame('', Sso::discoveryProblem($none, SsoFixtures::ISSUER, 'post'));
        // An unknown method is never listed
        $this->assertNotSame('', Sso::discoveryProblem(SsoFixtures::discovery(), SsoFixtures::ISSUER, 'private_key_jwt'));
    }

    // A fetcher that answers the discovery document and key set, and records each request
    protected function fetcher(array $doc, $jwks, array &$requests, $status = 200)
    {
        return function ($url, $post, $headers) use ($doc, $jwks, &$requests, $status) {
            $requests[] = $url;
            if ($url === SsoFixtures::ISSUER . '/.well-known/openid-configuration') return array($status, json_encode($doc));
            if ($url === $doc['jwks_uri']) return array(200, json_encode($jwks));
            return array(404, 'not found');
        };
    }

    public function testFetchUnitReadsTheDocumentThenTheKeys()
    {
        $key = new TestJwk('RSA', 'k1');
        $requests = array();
        Sso::$fetcher = $this->fetcher(SsoFixtures::discovery(), array('keys' => array($key->jwk)), $requests);

        $unit = Sso::fetchUnit(SsoFixtures::ISSUER, 'basic');

        $this->assertTrue($unit['ok']);
        $this->assertSame(array(SsoFixtures::ISSUER . '/.well-known/openid-configuration', SsoFixtures::ISSUER . '/jwks'), $requests);
        $this->assertCount(1, $unit['keys']);
        $this->assertSame(SsoFixtures::ISSUER, json_decode($unit['discovery'], true)['issuer']);
    }

    public function testFetchUnitRefusesAKeySetWithOnlyEncryptionKeys()
    {
        $key = new TestJwk('RSA', 'k1');
        $requests = array();
        Sso::$fetcher = $this->fetcher(SsoFixtures::discovery(), array('keys' => array($key->with(array('use' => 'enc')))), $requests);

        $unit = Sso::fetchUnit(SsoFixtures::ISSUER, 'basic');
        $this->assertFalse($unit['ok']);
        $this->assertStringContainsString('no RSA or EC signing key', $unit['problem']);
    }

    public function testFetchUnitRefusesABadIssuerOrDocument()
    {
        $requests = array();
        Sso::$fetcher = $this->fetcher(SsoFixtures::discovery(), array('keys' => array()), $requests);
        $this->assertFalse(Sso::fetchUnit('http://idp.example.com', 'basic')['ok']);
        // A plain-HTTP issuer is refused before anything is fetched
        $this->assertSame(array(), $requests);

        Sso::$fetcher = $this->fetcher(SsoFixtures::discovery(), array('keys' => array()), $requests, 500);
        $this->assertFalse(Sso::fetchUnit(SsoFixtures::ISSUER, 'basic')['ok']);

        $requests = array();
        Sso::$fetcher = $this->fetcher(SsoFixtures::discovery(array('jwks_uri' => 'http://idp.example.com/jwks')), array('keys' => array()), $requests);
        $this->assertFalse(Sso::fetchUnit(SsoFixtures::ISSUER, 'basic')['ok']);
        // The key set's plain-HTTP address is never fetched
        $this->assertSame(array(SsoFixtures::ISSUER . '/.well-known/openid-configuration'), $requests);
    }

    // ===== The key refresh =====

    // A database that answers the refresh's claim and save with $claimed and $saved rows changed
    protected function refreshDb($claimed, $saved, $provider_after)
    {
        return new RecordingPdo(array(
            'SET cache_attempt_time = :now' => function () use ($claimed) { return $claimed ? array(array('changed' => 1)) : array(); },
            'SET discovery = :discovery' => function () use ($saved) { return $saved ? array(array('changed' => 1)) : array(); },
            'FROM sso_providers ORDER BY id LIMIT 2' => array(array($provider_after))));
    }

    public function testARefreshClaimsThenSavesOnlyOverTheSameRevisionAndCacheVersion()
    {
        $key = new TestJwk('RSA', 'k2');
        $requests = array();
        Sso::$fetcher = $this->fetcher(SsoFixtures::discovery(), array('keys' => array($key->jwk)), $requests);
        $provider = SsoFixtures::provider(array('revision' => '4', 'cache_version' => '9'));
        $after = SsoFixtures::provider(array('cache_version' => '10', 'jwks' => json_encode(array('keys' => array($key->jwk)))));
        $pdo = $this->refreshDb(true, true, $after);

        $this->assertSame($after, Sso::refresh($pdo, $provider, 300));

        $claim = $pdo->statementsWith('SET cache_attempt_time = :now');
        $this->assertCount(1, $claim);
        $this->assertStringContainsString('AND cache_attempt_time < :cutoff', $claim[0]['sql']);
        $this->assertEqualsWithDelta(time() - 300, strtotime($claim[0]['params']['cutoff'] . ' UTC'), 5);

        $save = $pdo->statementsWith('SET discovery = :discovery');
        $this->assertCount(1, $save);
        $this->assertStringContainsString('AND revision = :revision', $save[0]['sql']);
        $this->assertStringContainsString('AND cache_version = :cache_version', $save[0]['sql']);
        $this->assertSame(4, $save[0]['params']['revision']);
        $this->assertSame(9, $save[0]['params']['cache_version']);
        $this->assertSame('k2', json_decode($save[0]['params']['jwks'], true)['keys'][0]['kid']);
    }

    public function testARefreshThatIsNotClaimedFetchesNothing()
    {
        $requests = array();
        Sso::$fetcher = $this->fetcher(SsoFixtures::discovery(), array('keys' => array()), $requests);
        $pdo = $this->refreshDb(false, true, SsoFixtures::provider());

        $this->assertFalse(Sso::refresh($pdo, SsoFixtures::provider(), 300));
        $this->assertSame(array(), $requests);
        $this->assertSame(array(), $pdo->statementsWith('SET discovery = :discovery'));
    }

    public function testARefreshFinishingAfterANewerSaveIsNotStored()
    {
        // Two refreshes out of order, or one after the settings were saved: the row's revision or cache_version moved,
        // so the conditional save changes nothing
        $key = new TestJwk('RSA', 'k3');
        $requests = array();
        Sso::$fetcher = $this->fetcher(SsoFixtures::discovery(), array('keys' => array($key->jwk)), $requests);
        $pdo = $this->refreshDb(true, false, SsoFixtures::provider());

        $this->assertFalse(Sso::refresh($pdo, SsoFixtures::provider(), 300));
        $this->assertSame(array(), $pdo->statementsWith('ORDER BY id LIMIT 2'));
    }

    public function testAFailedRefreshSavesNothing()
    {
        $requests = array();
        Sso::$fetcher = $this->fetcher(SsoFixtures::discovery(), array('keys' => array()), $requests);
        $pdo = $this->refreshDb(true, true, SsoFixtures::provider());

        $this->assertFalse(Sso::refresh($pdo, SsoFixtures::provider(), 300));
        $this->assertSame(array(), $pdo->statementsWith('SET discovery = :discovery'));
        // Nor is anything claimed for a provider without an issuer
        $pdo = $this->refreshDb(true, true, SsoFixtures::provider());
        $this->assertFalse(Sso::refresh($pdo, SsoFixtures::provider(array('issuer' => '')), 300));
        $this->assertSame(array(), $pdo->log);
    }

    public function testStaleAndDue()
    {
        $now = 1700000000;
        $fresh = SsoFixtures::provider(array('cache_time' => gmdate('Y-m-d H:i:s', $now - 60)));
        $hour = SsoFixtures::provider(array('cache_time' => gmdate('Y-m-d H:i:s', $now - 3600)));
        $day = SsoFixtures::provider(array('cache_time' => gmdate('Y-m-d H:i:s', $now - 86400)));

        $this->assertFalse(Sso::isStale($fresh, $now));
        $this->assertFalse(Sso::isDue($fresh, $now));
        $this->assertFalse(Sso::isStale($hour, $now));
        $this->assertTrue(Sso::isDue($hour, $now));
        $this->assertTrue(Sso::isStale($day, $now));
        // Never fetched
        $this->assertTrue(Sso::isStale(SsoFixtures::provider(array('jwks' => '')), $now));
        $this->assertTrue(Sso::isStale(SsoFixtures::provider(array('discovery' => '')), $now));
        $this->assertTrue(Sso::isStale(SsoFixtures::provider(array('cache_time' => Sso::NEVER)), $now));
        $this->assertTrue(Sso::isStale(false, $now));
        $this->assertTrue(Sso::isDue(false, $now));
        // A fresh copy that can't be used (such as a damaged row a restore brought back) counts as stale, so
        // Administrators Only doesn't apply while no sign-in through the provider could work
        $at = array('cache_time' => gmdate('Y-m-d H:i:s', $now - 60));
        $this->assertTrue(Sso::isStale(SsoFixtures::provider($at + array('jwks' => '{"keys": [')), $now));
        $this->assertTrue(Sso::isStale(SsoFixtures::provider($at + array('jwks' => '{"keys": []}')), $now));
        $this->assertTrue(Sso::isStale(SsoFixtures::provider($at + array('discovery' => 'not json')), $now));
        $this->assertTrue(Sso::isStale(SsoFixtures::provider($at + array('discovery' => '{"token_endpoint": "https://idp.example/token"}')), $now));
        $this->assertTrue(Sso::isStale(SsoFixtures::provider($at + array('discovery' => json_encode(SsoFixtures::discovery(array('token_endpoint' => ''))))), $now));
    }

    // Discovery accepts the https scheme in any case, so the sign-out hand-off does too
    public function testSignOutAcceptsTheHttpsSchemeInAnyCase()
    {
        $logout = file_get_contents(dirname(__DIR__, 2) . '/logout.php');
        $this->assertStringContainsString("strncasecmp(\$provider_logout, 'https://', 8) === 0", $logout);
        $this->assertTrue(Sso::isHttpsUrl('HTTPS://idp.example.com/logout'));
    }

    // An endpoint with a # part would carry the sign-in's parameters after it, where the browser never sends them
    public function testAnAddressWithAFragmentIsntUsable()
    {
        $this->assertFalse(Sso::isHttpsUrl('https://idp.example.com/authorize#x'));
        $this->assertFalse(Sso::isHttpsUrl('https://idp.example.com/authorize#'));
        $doc = SsoFixtures::discovery(array('authorization_endpoint' => SsoFixtures::ISSUER . '/authorize#x'));
        $this->assertNotSame('', Sso::discoveryProblem($doc, SsoFixtures::ISSUER, 'basic'));
        $this->assertSame('', Sso::discoveryProblem(SsoFixtures::discovery(), SsoFixtures::ISSUER, 'basic'));
    }

    // A password in the older format counts as right only when it can move to the current one (password_hash() can't
    // take a NUL byte), so the sign-in never finishes, or proves password sign-in, on the older hash
    public function testALegacyPasswordThatCantBeRehashedIsRefused()
    {
        $page = file_get_contents(dirname(__DIR__, 2) . '/index.php');
        // (the older format's hash is worked out for every attempt, so its time is the same for every name)
        $this->assertStringContainsString('$legacy_hash = $user->generateLegacyHash($new_password);', $page);
        $legacy = strpos($page, "if (hash_equals((string) \$account['password'], \$legacy_hash)) {");
        $right = strpos($page, '$password_right = true;', $legacy);
        $rehash = strpos($page, "if (is_string(\$legacy_rehash) && \$legacy_rehash !== '') {", $legacy);
        foreach (array($legacy, $right, $rehash) as $at) $this->assertNotFalse($at);
        $this->assertTrue($legacy < $rehash && $rehash < $right);
        $this->assertStringContainsString('$save_hash = $legacy_rehash;', $page);
    }

    // Every answer is cut off once it's larger than FETCH_MAX, on every libcurl version (CURLOPT_MAXFILESIZE alone
    // doesn't stop a chunked answer before libcurl 8.4.0)
    public function testFetchStopsAnOversizedAnswer()
    {
        // By what has arrived, never by the expected total (0 for a chunked answer)
        $this->assertSame(0, Sso::stopOversized(null, 0, Sso::FETCH_MAX));
        $this->assertSame(1, Sso::stopOversized(null, 0, Sso::FETCH_MAX + 1));
        $this->assertSame(0, Sso::stopOversized(null, Sso::FETCH_MAX * 4, 1024));
        $source = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Sso.php');
        $this->assertStringContainsString('curl_setopt($handle, CURLOPT_NOPROGRESS, false);', $source);
        $this->assertStringContainsString("array(self::class, 'stopOversized'));", $source);
    }

    // ===== Addresses and HTTPS =====

    public function testHttpsProblem()
    {
        $this->assertSame('', Sso::httpsProblem('https://dm.example.com/dm'));
        $this->assertSame('', Sso::httpsProblem('https://dm.example.com/dm/'));
        $this->assertSame('', Sso::httpsProblem('HTTPS://dm.example.com/dm'));
        $this->assertSame('url', Sso::httpsProblem('http://dm.example.com/dm'));
        $this->assertSame('url', Sso::httpsProblem('https://dm.example.com/dm?x=1'));
        $this->assertSame('url', Sso::httpsProblem('https://dm.example.com/dm?'));
        $this->assertSame('url', Sso::httpsProblem('https://dm.example.com/dm#top'));
        $this->assertSame('url', Sso::httpsProblem('https://dm.example.com/dm#'));
        $this->assertSame('url', Sso::httpsProblem('https://user:pass@dm.example.com/dm'));
        $this->assertSame('url', Sso::httpsProblem('https:///dm'));
        $this->assertSame('url', Sso::httpsProblem(''));
        $this->assertSame('path', Sso::httpsProblem('https://dm.example.com/'));
        $this->assertSame('path', Sso::httpsProblem('https://dm.example.com/other'));
    }

    public function testHttpsProblemNeedsForceHttps()
    {
        $GLOBALS['force_https'] = 0;
        $this->assertSame('force_https', Sso::httpsProblem('https://dm.example.com/dm'));
        // Exactly 1, as the config file sets it
        $GLOBALS['force_https'] = '1';
        $this->assertSame('force_https', Sso::httpsProblem('https://dm.example.com/dm'));
        unset($GLOBALS['force_https']);
        $this->assertSame('force_https', Sso::httpsProblem('https://dm.example.com/dm'));
    }

    public function testTheRedirectAndSignOutAddresses()
    {
        $this->assertSame('https://dm.example.com/dm/sso/callback.php', Sso::redirectUri('https://dm.example.com/dm'));
        $this->assertSame('https://dm.example.com/dm/sso/callback.php', Sso::redirectUri('https://dm.example.com/dm/'));
        $this->assertSame('https://dm.example.com/dm/', Sso::signOutReturn('https://dm.example.com/dm//'));
    }

    public function testHostMatches()
    {
        $this->assertTrue(Sso::hostMatches('https://dm.example.com/dm', 'dm.example.com'));
        $this->assertTrue(Sso::hostMatches('https://dm.example.com/dm', 'DM.Example.COM'));
        $this->assertTrue(Sso::hostMatches('https://dm.example.com/dm', 'dm.example.com:443'));
        $this->assertTrue(Sso::hostMatches('https://dm.example.com:8443/dm', 'dm.example.com:8443'));
        $this->assertTrue(Sso::hostMatches('https://[::1]:8443/dm', '[::1]:8443'));
        $this->assertFalse(Sso::hostMatches('https://dm.example.com:8443/dm', 'dm.example.com'));
        $this->assertFalse(Sso::hostMatches('https://dm.example.com/dm', 'dm.example.com:8443'));
        $this->assertFalse(Sso::hostMatches('https://dm.example.com/dm', 'other.example.com'));
        $this->assertFalse(Sso::hostMatches('https://dm.example.com/dm', 'dm.example.com.evil.example'));
        $this->assertFalse(Sso::hostMatches('https://dm.example.com/dm', ''));
        $this->assertFalse(Sso::hostMatches('not a url', 'dm.example.com'));
    }

    // ===== Starting a flow =====

    protected function settings()
    {
        return array('full_url' => SsoFixtures::FULL_URL);
    }

    // The query a begin() address carries
    protected function query($url)
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        return $query;
    }

    public function testBeginKeepsAPendingEntryAndAsksForTheCode()
    {
        $url = Sso::begin(SsoFixtures::provider(), $this->settings(), 'sign_in', array(), 1700000000);

        $this->assertStringStartsWith(SsoFixtures::ISSUER . '/authorize?', $url);
        $query = $this->query($url);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('dm-client', $query['client_id']);
        $this->assertSame(SsoFixtures::FULL_URL . '/sso/callback.php', $query['redirect_uri']);
        $this->assertSame('openid email profile', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertArrayNotHasKey('prompt', $query);

        $entry = $_SESSION['s_sso_pending'][$query['state']];
        $this->assertSame($query['state'], $entry['state']);
        $this->assertSame($query['nonce'], $entry['nonce']);
        $this->assertSame(Sso::pkceChallenge($entry['verifier']), $query['code_challenge']);
        $this->assertSame(4, $entry['revision']);
        $this->assertSame(1700000000, $entry['time']);
        $this->assertSame(SsoFixtures::ISSUER . '/token', $entry['token_endpoint']);
        $this->assertSame(SsoFixtures::ISSUER . '/logout', $entry['end_session_endpoint']);
        $this->assertSame(\DomainMOD\RestoreGeneration::current(), $entry['generation']);
    }

    public function testALinkAsksTheProviderToSignInAgain()
    {
        $query = $this->query(Sso::begin(SsoFixtures::provider(), $this->settings(), 'link', array('user_id' => 7)));
        $this->assertSame('login', $query['prompt']);
        $this->assertSame(7, $_SESSION['s_sso_pending'][$query['state']]['user_id']);

        $google = SsoFixtures::provider(array('issuer' => 'https://accounts.google.com'));
        $this->assertSame('select_account', $this->query(Sso::begin($google, $this->settings(), 'link_code'))['prompt']);
    }

    public function testAnAuthorizationEndpointWithAQueryKeepsIt()
    {
        $provider = SsoFixtures::provider(array('discovery' => json_encode(SsoFixtures::discovery(array(
            'authorization_endpoint' => SsoFixtures::ISSUER . '/authorize?tenant=a')))));
        $url = Sso::begin($provider, $this->settings(), 'sign_in');
        $this->assertStringStartsWith(SsoFixtures::ISSUER . '/authorize?tenant=a&response_type=code&', $url);
    }

    public function testTheExtraScopesAreAddedOnce()
    {
        $this->assertSame('openid email profile groups offline_access',
            Sso::scopes(array('scopes' => "groups  openid\toffline_access groups bad\"scope")));
    }

    public function testASessionKeepsAtMostThreePendingEntries()
    {
        $states = array();
        for ($i = 0; $i < 4; $i++) {
            $states[] = $this->query(Sso::begin(SsoFixtures::provider(), $this->settings(), 'sign_in', array(), 1700000000 + $i))['state'];
        }

        $this->assertCount(Sso::PENDING_MAX, $_SESSION['s_sso_pending']);
        // The oldest went first
        $this->assertSame(array_slice($states, 1), array_keys($_SESSION['s_sso_pending']));
    }

    public function testAnExpiredEntryIsDroppedWhenAnotherStarts()
    {
        $old = $this->query(Sso::begin(SsoFixtures::provider(), $this->settings(), 'sign_in', array(), 1700000000))['state'];
        Sso::begin(SsoFixtures::provider(), $this->settings(), 'sign_in', array(), 1700000000 + Sso::PENDING_SECONDS);

        $this->assertArrayNotHasKey($old, $_SESSION['s_sso_pending']);
        $this->assertCount(1, $_SESSION['s_sso_pending']);
    }

    public function testBeginIsRefusedWithoutARestoreGeneration()
    {
        $this->removeTemp();
        $this->assertFalse(Sso::begin(SsoFixtures::provider(), $this->settings(), 'sign_in'));
        $this->assertArrayNotHasKey('s_sso_pending', $_SESSION);
    }

    public function testBeginIsRefusedWithoutTheEndpoints()
    {
        $this->assertFalse(Sso::begin(SsoFixtures::provider(array('discovery' => '')), $this->settings(), 'sign_in'));
    }

    public function testEachStateIsUsedOnce()
    {
        $state = $this->query(Sso::begin(SsoFixtures::provider(), $this->settings(), 'sign_in', array(), 1700000000))['state'];

        $entry = Sso::takePending($state, 1700000010);
        $this->assertSame($state, $entry['state']);
        // Reused
        $this->assertNull(Sso::takePending($state, 1700000011));
    }

    public function testAMissingOrUnknownStateFindsNothing()
    {
        Sso::begin(SsoFixtures::provider(), $this->settings(), 'sign_in', array(), 1700000000);

        $this->assertNull(Sso::takePending(null, 1700000001));
        $this->assertNull(Sso::takePending('', 1700000001));
        $this->assertNull(Sso::takePending(array('x'), 1700000001));
        $this->assertNull(Sso::takePending('unknown-state', 1700000001));
        $this->assertCount(1, $_SESSION['s_sso_pending']);
    }

    public function testAnExpiredStateIsRefusedAndRemoved()
    {
        $state = $this->query(Sso::begin(SsoFixtures::provider(), $this->settings(), 'sign_in', array(), 1700000000))['state'];

        $this->assertNull(Sso::takePending($state, 1700000000 + Sso::PENDING_SECONDS));
        $this->assertArrayNotHasKey($state, $_SESSION['s_sso_pending']);

        // One whose time is ahead of the clock is refused too
        $state = $this->query(Sso::begin(SsoFixtures::provider(), $this->settings(), 'sign_in', array(), 1700000000))['state'];
        $this->assertNull(Sso::takePending($state, 1699999999));
    }

    // ===== The code exchange =====

    // A fetcher for the token endpoint that records the request and answers with $status and $body
    protected function tokenFetcher(array &$sent, $status = 200, $body = '{"id_token":"the.id.token","access_token":"x"}')
    {
        return function ($url, $post, $headers) use (&$sent, $status, $body) {
            $sent = array('url' => $url, 'post' => $post, 'headers' => $headers);
            return array($status, $body);
        };
    }

    protected function pending()
    {
        return array('redirect_uri' => SsoFixtures::FULL_URL . '/sso/callback.php', 'verifier' => 'the-verifier',
            'token_endpoint' => SsoFixtures::ISSUER . '/token');
    }

    public function testTheExchangeSendsTheSecretWithClientSecretBasic()
    {
        $sent = array();
        Sso::$fetcher = $this->tokenFetcher($sent);

        $this->assertSame('the.id.token', Sso::exchange(SsoFixtures::provider(), $this->pending(), 'the-code', 'p+ss:word'));

        $this->assertSame(SsoFixtures::ISSUER . '/token', $sent['url']);
        $this->assertSame(array('grant_type' => 'authorization_code', 'code' => 'the-code',
            'redirect_uri' => SsoFixtures::FULL_URL . '/sso/callback.php', 'code_verifier' => 'the-verifier'), $sent['post']);
        $this->assertContains('Authorization: Basic ' . base64_encode('dm-client:p%2Bss%3Aword'), $sent['headers']);
        $this->assertContains('Content-Type: application/x-www-form-urlencoded', $sent['headers']);
    }

    public function testTheExchangeSendsTheSecretInTheFormWithClientSecretPost()
    {
        $sent = array();
        Sso::$fetcher = $this->tokenFetcher($sent);

        $this->assertSame('the.id.token', Sso::exchange(SsoFixtures::provider(array('client_auth' => 'post')), $this->pending(), 'the-code', 'p+ss:word'));

        $this->assertSame('dm-client', $sent['post']['client_id']);
        $this->assertSame('p+ss:word', $sent['post']['client_secret']);
        $this->assertSame('the-verifier', $sent['post']['code_verifier']);
        foreach ($sent['headers'] as $header) $this->assertStringStartsNotWith('Authorization:', $header);
    }

    public function testAFailedExchangeGivesNoToken()
    {
        $sent = array();
        Sso::$fetcher = $this->tokenFetcher($sent, 400, '{"error":"invalid_grant"}');
        $this->assertFalse(Sso::exchange(SsoFixtures::provider(), $this->pending(), 'c', 's'));

        // An error page's body that looks like tokens still doesn't count
        Sso::$fetcher = $this->tokenFetcher($sent, 500, '{"id_token":"the.id.token"}');
        $this->assertFalse(Sso::exchange(SsoFixtures::provider(), $this->pending(), 'c', 's'));

        Sso::$fetcher = $this->tokenFetcher($sent, 200, '{"access_token":"x"}');
        $this->assertFalse(Sso::exchange(SsoFixtures::provider(), $this->pending(), 'c', 's'));

        Sso::$fetcher = $this->tokenFetcher($sent, 200, '{"id_token":["x"]}');
        $this->assertFalse(Sso::exchange(SsoFixtures::provider(), $this->pending(), 'c', 's'));

        Sso::$fetcher = $this->tokenFetcher($sent, 200, 'not json');
        $this->assertFalse(Sso::exchange(SsoFixtures::provider(), $this->pending(), 'c', 's'));
    }

    // ===== The schema =====

    public function testTheTablesAreBuiltAsThePlanSays()
    {
        $sql = Sso::tableSql();
        $this->assertSame(array('sso_providers', 'user_identities'), array_keys($sql));
        foreach (Sso::PROVIDER_COLUMNS as $column) $this->assertStringContainsString('`' . $column . '`', $sql['sso_providers'], $column);
        foreach (Sso::IDENTITY_COLUMNS as $column) $this->assertStringContainsString('`' . $column . '`', $sql['user_identities'], $column);
        // issuer and subject are compared byte for byte, and each identity and each user links once per issuer
        $this->assertStringContainsString('`issuer` VARBINARY(255) NOT NULL', $sql['user_identities']);
        $this->assertStringContainsString('`subject` VARBINARY(255) NOT NULL', $sql['user_identities']);
        $this->assertStringContainsString('UNIQUE KEY `issuer_subject` (`issuer`, `subject`)', $sql['user_identities']);
        $this->assertStringContainsString('UNIQUE KEY `issuer_user` (`issuer`, `user_id`)', $sql['user_identities']);
        foreach ($sql as $table) $this->assertStringContainsString('ENGINE=InnoDB', $table);
    }

} //@formatter:on
