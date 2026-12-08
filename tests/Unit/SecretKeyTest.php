<?php
/**
 * /tests/Unit/SecretKeyTest.php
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

use DomainMOD\SecretKey;
use DomainMOD\TwoFactor;
use DomainMOD\UpgradeGuide;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/*
 * The MFA key's helper (DomainMOD\SecretKey, MFA-SECRET-KEY-PLAN.local.md): suggested keys, the weak check, the key ID,
 * the HTTPS rule for showing a key, the buckets every stored secret falls in, and the text built from them.
 */
class SecretKeyTest extends TestCase
{
    const KEY = 'correct horse battery staple, but longer than 32';
    const OTHER_KEY = 'a different key that is also long enough';
    const SECRET = '12345678901234567890';

    protected function tearDown(): void
    {
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    }

    // A stored secret for $user_id, encrypted with $key, or without encryption when $key is ''
    protected function stored($key, $user_id = 7)
    {
        return Instance::withoutConstructor(TwoFactor::class, array('secret_key' => $key))->encodeSecret(self::SECRET, $user_id);
    }

    // A database whose users answer with these secrets, by id
    protected function database(array $secrets)
    {
        $rows = array();
        foreach ($secrets as $id => $secret) $rows[] = array('id' => $id, 'two_factor_secret' => $secret);
        return new RecordingPdo(array('SELECT id, two_factor_secret' => array($rows)));
    }

    public function testSuggestionsAre64HexCharactersAndDifferEachTime()
    {
        $first = SecretKey::suggest();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $first);
        $this->assertNotSame($first, SecretKey::suggest());
    }

    public function testAKeyShorterThan32CharactersIsWeakButStillSet()
    {
        $this->assertTrue(SecretKey::isWeak(str_repeat('a', 31)));
        $this->assertTrue(SecretKey::isWeak('xyz!'));
        $this->assertFalse(SecretKey::isWeak(str_repeat('a', 32)));
        $this->assertFalse(SecretKey::isWeak(str_repeat('a', 64)));
        $this->assertFalse(SecretKey::isWeak(''), 'no key is "not set", not weak');
        $this->assertTrue(SecretKey::isSet(str_repeat('a', 31)));
        $this->assertFalse(SecretKey::isSet(''));
    }

    // The id is fixed for a key (so 5.01.0 can match it), 16 characters of its 64-character fingerprint, and never holds the key
    public function testTheIdIsFixedForAKeyAndNeverHoldsIt()
    {
        $this->assertSame('7b2e247c24d81d117725c7bbc4e74061103fe94dce8d8e299cf9229073d57233', SecretKey::fingerprintOf(self::KEY));
        $this->assertSame('7b2e247c24d81d11', SecretKey::idOf(self::KEY));
        $this->assertNotSame(SecretKey::idOf(self::KEY), SecretKey::idOf(self::OTHER_KEY));
        $short = 'xyz!';
        $this->assertStringNotContainsString($short, SecretKey::fingerprintOf($short));
        $this->assertStringNotContainsString(substr(self::KEY, 0, 8), SecretKey::fingerprintOf(self::KEY));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheCurrentIdIsNullWithoutAKey()
    {
        $this->assertFalse(defined('SECRET_KEY'));
        $this->assertNull(SecretKey::currentId());
        $this->assertFalse(SecretKey::isSet());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheCurrentIdComesFromTheConfiguredKey()
    {
        define('SECRET_KEY', self::KEY);
        $this->assertSame('7b2e247c24d81d11', SecretKey::currentId());
    }

    // A key is shown only over HTTPS: the web server's own flag, or a proxy's header only with an https Full URL
    public function testAKeyIsShownOnlyOverHttps()
    {
        $this->assertFalse(SecretKey::canShow('https://example.com/dm'));
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $this->assertFalse(SecretKey::canShow('http://example.com/dm'), 'a faked header with an http Full URL');
        $this->assertFalse(SecretKey::canShow(''), 'the installer has no Full URL, so the header never counts');
        $this->assertTrue(SecretKey::canShow('https://example.com/dm'));
        unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
        $_SERVER['HTTPS'] = 'on';
        $this->assertTrue(SecretKey::canShow(''));
        $_SERVER['HTTPS'] = 'off';
        $this->assertFalse(SecretKey::canShow(''));
    }

    // Every stored secret falls in exactly one bucket
    public function testEachSecretFallsInOneBucket()
    {
        $encrypted = $this->stored(self::KEY, 7);
        $this->assertSame('none', SecretKey::bucket('', 7, self::KEY));
        $this->assertSame('fine', SecretKey::bucket($encrypted, 7, self::KEY));
        $this->assertSame('unreadable', SecretKey::bucket($encrypted, 7, self::OTHER_KEY));
        $this->assertSame('unreadable', SecretKey::bucket($encrypted, 8, self::KEY), "another user's id");
        $this->assertSame('encrypted', SecretKey::bucket($encrypted, 7, ''));
        $this->assertSame('raw', SecretKey::bucket($this->stored(''), 7, self::KEY));
        $this->assertSame('raw', SecretKey::bucket($this->stored(''), 7, ''));
        $this->assertSame('damaged', SecretKey::bucket('raw:ABC', 7, self::KEY), 'a truncated raw: value needs no key');
        $this->assertSame('damaged', SecretKey::bucket('raw:ABC', 7, ''));
        $this->assertSame('damaged', SecretKey::bucket(substr($encrypted, 0, -4), 7, ''), 'a truncated enc1: value');
        $this->assertSame('damaged', SecretKey::bucket('enc1:not base64!', 7, self::KEY));
        $this->assertSame('damaged', SecretKey::bucket('something else', 7, self::KEY));
        $this->assertTrue(SecretKey::isWellFormedEncrypted($encrypted));
        $this->assertFalse(SecretKey::isWellFormedEncrypted('enc1:' . base64_encode(str_repeat('x', 49))));
    }

    public function testTheCountsSkipUsersWithoutASecret()
    {
        $pdo = $this->database(array(1 => $this->stored(self::KEY, 1), 2 => $this->stored(self::OTHER_KEY, 2),
            3 => $this->stored('', 3), 4 => 'raw:ABC', 5 => ''));
        $this->assertSame(array('fine' => 1, 'unreadable' => 1, 'encrypted' => 0, 'raw' => 1, 'damaged' => 1), SecretKey::counts($pdo, self::KEY));
        $this->assertStringContainsString("WHERE LENGTH(two_factor_secret) > 0", $pdo->log[0]['sql']);
        $this->assertSame(array('fine' => 0, 'unreadable' => 0, 'encrypted' => 2, 'raw' => 1, 'damaged' => 1), SecretKey::counts($pdo, ''));
        $this->assertTrue(SecretKey::encryptedSecretsExist($pdo));
        $this->assertSame(1, SecretKey::damagedSecretsCount($pdo));
        $this->assertFalse(SecretKey::encryptedSecretsExist($this->database(array(1 => 'enc1:short'))), 'malformed is damaged, not "Key missing"');
    }

    public function testTheStatusNamesTheStateAndTheId()
    {
        $counts = array('fine' => 0, 'unreadable' => 0, 'encrypted' => 0, 'raw' => 0, 'damaged' => 0);
        $this->assertSame('none', SecretKey::state($counts, ''));
        $this->assertSame('Not set', SecretKey::statusText($counts, ''));
        $this->assertSame('Set (key ID 7b2e247c24d81d11)', SecretKey::statusText($counts, self::KEY));
        $this->assertSame('Set (key ID ' . SecretKey::idOf('short') . '), shorter than 32 characters', SecretKey::statusText($counts, 'short'));
        $this->assertSame('Set (key ID <bdi dir="ltr">7b2e247c24d81d11</bdi>)', SecretKey::statusHtml($counts, self::KEY));
        $counts['encrypted'] = 2;
        $this->assertSame('missing', SecretKey::state($counts, ''));
        $this->assertSame("Not set, but 2 users' MFA secrets are encrypted. Put the original key back.", SecretKey::statusText($counts, ''));
        $counts['encrypted'] = 1;
        $this->assertSame("Not set, but 1 user's MFA secret is encrypted. Put the original key back.", SecretKey::statusText($counts, ''));
        $this->assertSame("Not set, but 1 user&#039;s MFA secret is encrypted. Put the original key back.", SecretKey::statusHtml($counts, ''));
        $this->assertSame('set', SecretKey::state($counts, self::KEY));
    }

    // The "Key missing" words name the current key when a previous key is set, and warn against a new key unless the
    // previous key opens every value that isn't damaged (no key opens a damaged one), and a count that fails keeps the
    // warning
    public function testTheCredentialsMissingMessageWarnsAgainstANewKeyOnlyWhenItWouldLoseValues()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/SecretKey.php');
        $this->assertStringContainsString('_("Saved values are encrypted, but the current MFA key isn\'t set.")', $source);
        $this->assertStringContainsString("\$needs = CredentialCleanup::unreadableCount(\$counts['credentials']) + CredentialCleanup::unreadableCount(\$counts['mfa']);", $source);
        $this->assertSame(2, substr_count($source, '$warn = '), 'set once, and cleared only when nothing needs the missing key');
        $this->assertStringContainsString("            \$warn = false;\n                }\n            } catch (\\Throwable \$e) {", $source);
        $this->assertStringContainsString("if (\$warn) {\n            \$message .= ' ' . _(\"Don't make a new key, since it won't open the encrypted values.", $source);
    }

    public function testTheCountLinesFollowTheKeyState()
    {
        $counts = array('fine' => 1, 'unreadable' => 2, 'encrypted' => 0, 'raw' => 1, 'damaged' => 1);
        $with_key = implode("\n", SecretKey::countLines($counts, self::KEY));
        $this->assertStringContainsString("1 user's MFA secret is damaged, so they need a recovery code or an administrator's reset. No one else can reset the account with the username admin, so if it's one of them, only a recovery code can let it back in.", $with_key);
        $this->assertStringContainsString("2 users' MFA secrets can't be read with this key.", $with_key);
        $this->assertStringContainsString("1 user's MFA secret is stored without encryption until they next use a correct code from their authenticator app.", $with_key);
        $this->assertSame(SecretKey::countLines($counts, self::KEY), SecretKey::countLines($counts, self::KEY, 'set'));
        // After Stop Encrypting, or with a key that isn't the one in use, a correct code doesn't encrypt it
        foreach (array('stopped', 'changed') as $status) {
            $this->assertStringContainsString("1 user's MFA secret is stored without encryption and won't be encrypted while the configured key isn't the key in use.",
                implode("\n", SecretKey::countLines($counts, self::KEY, $status)));
        }
        // nothing is promised when the key state couldn't be checked
        $this->assertContains("1 user's MFA secret is stored without encryption.", SecretKey::countLines($counts, self::KEY, 'unknown'));
        // nor while a restore's key settings are still to be put back, with or without a key
        foreach (array(self::KEY, '') as $key) {
            $this->assertStringContainsString("1 user's MFA secret is stored without encryption and won't be encrypted until the key settings saved before a restore are put back.",
                implode("\n", SecretKey::countLines($counts, $key, 'pending')));
        }
        $counts['unreadable'] = 0;
        $counts['raw'] = 3;
        $without = implode("\n", SecretKey::countLines($counts, ''));
        $this->assertStringContainsString("3 users' MFA secrets are stored without encryption. After an MFA key is set, each secret will be encrypted the next time its user enters a correct code from their authenticator app.", $without);
        $this->assertStringNotContainsString("can't be read", $without);
        $this->assertSame(array(), SecretKey::countLines(array('fine' => 4, 'unreadable' => 0, 'encrypted' => 0, 'raw' => 0, 'damaged' => 0), self::KEY));
    }

    // After a restore: nothing without the column or when counting fails, otherwise the damaged and unreadable (or Key
    // missing) notices, each once, never with the key or its id
    public function testTheRestoreNotices()
    {
        $no_column = new RecordingPdo(array("COLUMN_NAME = 'two_factor_secret'" => array(array(array('n' => 0)))));
        $this->assertSame(array(), SecretKey::restoreNotices($no_column, self::KEY));
        foreach ($no_column->log as $entry) {
            $this->assertStringNotContainsString('SELECT id, two_factor_secret', $entry['sql'], 'no users query without the column');
        }

        $failing = new RecordingPdo(array("COLUMN_NAME = 'two_factor_secret'" => new \RuntimeException('gone')));
        $log = ini_set('error_log', '/dev/null');
        $this->assertSame(array(), SecretKey::restoreNotices($failing, self::KEY));
        // and a count that throws after the column check passes
        $count_fails = new RecordingPdo(array("COLUMN_NAME = 'two_factor_secret'" => array(array(array('n' => 1))),
            'SELECT id, two_factor_secret' => new \RuntimeException('lost connection')));
        $this->assertSame(array(), SecretKey::restoreNotices($count_fails, self::KEY));
        ini_set('error_log', (string) $log);

        $rows = function (array $secrets) {
            $list = array();
            foreach ($secrets as $id => $secret) $list[] = array('id' => $id, 'two_factor_secret' => $secret);
            return new RecordingPdo(array("COLUMN_NAME = 'two_factor_secret'" => array(array(array('n' => 1))),
                'SELECT id, two_factor_secret' => array($list)));
        };

        $other = SecretKey::restoreNotices($rows(array(1 => $this->stored(self::OTHER_KEY, 1), 2 => 'raw:A')), self::KEY);
        $this->assertCount(2, $other);
        $this->assertStringContainsString('damaged', $other[0]);
        $this->assertStringContainsString("1 user's MFA secret can't be read with this installation's MFA key.", $other[1]);
        $this->assertStringContainsString('If you have the MFA key that encrypted these secrets, set it as $previous_secret_key in config.inc.php (or DOMAINMOD_PREVIOUS_SECRET_KEY for Docker, then recreate the container), keeping the current key as it is, before anyone signs in', $other[1]);
        $this->assertStringContainsString('only the current key and one previous key can be set', $other[1]);
        $this->assertStringContainsString("Administration -> MFA Key shows the key's ID.", $other[1]);
        $this->assertStringContainsString('No one else can reset the account with the username admin', $other[1]);

        $mixed = SecretKey::restoreNotices($rows(array(1 => $this->stored(self::OTHER_KEY, 1), 2 => $this->stored(self::KEY, 2))), self::KEY);
        $this->assertCount(1, $mixed);
        $this->assertStringContainsString('so keep it as the current key', $mixed[0]);
        $this->assertStringNotContainsString('If you have the MFA key', $mixed[0]);
        $this->assertStringContainsString('No one else can reset the account with the username admin', $mixed[0]);

        $missing = SecretKey::restoreNotices($rows(array(1 => $this->stored(self::KEY, 1))), '');
        $this->assertSame(array(SecretKey::missingMessage(true)), $missing);
        $this->assertStringContainsString('(or DOMAINMOD_SECRET_KEY for Docker, then recreate the container) before anyone signs in or sets up a new authenticator. A new key', $missing[0]);
        $this->assertStringContainsString('(or DOMAINMOD_SECRET_KEY for Docker, then recreate the container). A new key', SecretKey::missingMessage());
        $this->assertStringContainsString('No one else can reset the account with the username admin', $missing[0]);
        $this->assertStringContainsString('No one else can reset the account with the username admin', SecretKey::missingMessage());
        $this->assertStringContainsString('If the original key is lost, or the secrets were encrypted with more keys than the current and previous ones', SecretKey::missingMessage());

        $this->assertSame(array(), SecretKey::restoreNotices($rows(array(1 => $this->stored(self::KEY, 1), 2 => $this->stored('', 2))), self::KEY));
        foreach (array_merge($other, $mixed, $missing) as $notice) {
            $this->assertStringNotContainsString(self::KEY, $notice);
            $this->assertStringNotContainsString(SecretKey::idOf(self::KEY), $notice);
        }
    }

    public function testBackupAndRestoreSaysWhichKeysToKeep()
    {
        $counts = array('fine' => 0, 'unreadable' => 0, 'encrypted' => 0, 'raw' => 0, 'damaged' => 0);
        $this->assertSame(array(), SecretKey::backupLines($counts, ''));
        // No key yet, with MFA secrets saved as they are: the backups include them, and the line says where to set a key
        $raw = SecretKey::backupLines(array('fine' => 0, 'unreadable' => 0, 'encrypted' => 0, 'raw' => 2, 'damaged' => 0), '');
        $this->assertCount(1, $raw);
        $this->assertStringContainsString("so these backups include them as they are. <a href=\"" . WEB_ROOT . "/admin/mfa-key/\">Administration -&gt; MFA Key</a> shows how to set one.", $raw[0]);
        // The same one line covers saved credentials stored without encryption, even with no MFA secrets
        $credentials = SecretKey::backupLines(array('fine' => 0, 'unreadable' => 0, 'encrypted' => 0, 'raw' => 0, 'damaged' => 0), '', 3);
        $this->assertCount(1, $credentials);
        $this->assertStringContainsString('MFA secrets and saved credentials aren&#039;t encrypted', $credentials[0]);
        $this->assertSame(array("Backups don&#039;t include the MFA key. Store it (key ID <bdi dir=\"ltr\">7b2e247c24d81d11</bdi>) safely, apart from your backups."), SecretKey::backupLines($counts, self::KEY));
        $counts['fine'] = 2;
        $current = SecretKey::backupLines($counts, self::KEY);
        $this->assertCount(1, $current);
        $this->assertStringContainsString('Store the key configured now (key ID <bdi dir="ltr">7b2e247c24d81d11</bdi>) safely, apart from your backups, and note that these backups need it.', $current[0]);
        $counts['unreadable'] = 1;
        $mixed = SecretKey::backupLines($counts, self::KEY);
        $this->assertCount(2, $mixed);
        $this->assertStringContainsString('so keep those keys too', $mixed[1]);
        $counts['fine'] = 0;
        $unreadable = SecretKey::backupLines($counts, self::KEY);
        $this->assertCount(2, $unreadable);
        $this->assertStringContainsString('Store it (key ID <bdi dir="ltr">7b2e247c24d81d11</bdi>) safely', $unreadable[0]);
        $this->assertStringContainsString('so keep those keys too', $unreadable[1]);
        $missing = SecretKey::backupLines(array('fine' => 0, 'unreadable' => 0, 'encrypted' => 1, 'raw' => 0, 'damaged' => 0), '');
        $this->assertCount(1, $missing);
        $this->assertStringContainsString('they may need more than one key', $missing[0]);
    }

    // The installer's section is left out when the database already holds an MFA secret, or when the check fails
    public function testTheInstallerSuggestsAKeyOnlyForAnEmptyDatabase()
    {
        $column = function ($has, $secrets) {
            return new RecordingPdo(array("COLUMN_NAME = 'two_factor_secret'" => array(array(array('n' => $has))),
                'FROM users' => array(array(array('n' => $secrets)))));
        };
        $this->assertTrue(SecretKey::installerMayShow($column(0, 0)));
        $this->assertTrue(SecretKey::installerMayShow($column(1, 0)));
        $this->assertFalse(SecretKey::installerMayShow($column(1, 2)));
        $this->assertFalse(SecretKey::installerMayShow(new RecordingPdo(array('INFORMATION_SCHEMA' => new \RuntimeException('no')))));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheSetupTextGivesTheExactSettingOrTheCommand()
    {
        $key = str_repeat('ab', 32);
        $config = SecretKey::setupHtml('install', false, $key, new UpgradeGuide());
        $this->assertStringContainsString('Before you install, add this line to config.inc.php', $config);
        $this->assertMatchesRegularExpression('#<code id="domainmod-command-1">\$secret_key = &\#039;' . $key . '&\#039;;</code>#', $config);
        $this->assertStringContainsString('data-domainmod-copy="domainmod-command-1"', $config);
        $this->assertStringContainsString("If you&#039;ve set a \$secret_key in config.inc.php since opening this page, keep that one instead.", $config);
        $this->assertStringNotContainsString('note the key ID', $config);

        $docker = SecretKey::setupHtml('install', true, $key, new UpgradeGuide());
        $this->assertStringContainsString('<code id="domainmod-command-1">' . $key . '</code>', $docker);
        $this->assertStringContainsString('Recreating it now would start the installer again.', $docker);
        $this->assertStringContainsString("If you&#039;ve set DOMAINMOD_SECRET_KEY since opening this page, keep that one instead.", $docker);

        $http = SecretKey::setupHtml('page', false, null, new UpgradeGuide());
        $this->assertStringContainsString('<code id="domainmod-command-1">openssl rand -hex 32</code>', $http);
        $this->assertStringContainsString('<code id="domainmod-command-2">$secret_key = &#039;YOUR-KEY&#039;;</code>', $http);
        $this->assertStringNotContainsString('Before you install', $http);
        $this->assertStringContainsString('Set it once, then check that this page shows Set and note the key ID. To change it later, follow Changing the Key', $http);

        $http_docker = SecretKey::setupHtml('page', true, null, new UpgradeGuide());
        $this->assertStringContainsString('Then set DOMAINMOD_SECRET_KEY to it', $http_docker);
        $this->assertStringNotContainsString('after the installation finishes', $http_docker);
        $this->assertStringNotContainsString('YOUR-KEY', $http_docker);
    }
} //@formatter:on
