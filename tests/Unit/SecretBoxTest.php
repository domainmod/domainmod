<?php
/**
 * /tests/Unit/SecretBoxTest.php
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

use DomainMOD\Api;
use DomainMOD\CredentialCleanup;
use DomainMOD\DomainRefresh;
use DomainMOD\DwBuild;
use DomainMOD\DynadotSecretSuggestion;
use DomainMOD\KeyState;
use DomainMOD\RestoreRecovery;
use DomainMOD\SecretBox;
use DomainMOD\SecretKey;
use DomainMOD\SecretValue;
use DomainMOD\TwoFactor;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\TestCase;

/*
 * The saved credentials' encryption (DomainMOD\SecretBox, CREDENTIAL-ENCRYPTION-PLAN.local.md): sealing and opening,
 * what counts as sealed, the unreadable state, the previous key, the Account ID's kinds, the MFA secrets' envelope, the
 * key history, the counts, and the callers' handling of a value that can't be read.
 */
class SecretBoxTest extends TestCase
{
    const KEY = 'correct horse battery staple, but longer than 32';
    const OTHER_KEY = 'a different key that is also long enough';
    const CONTEXT = 'registrar_accounts.api_key:12';

    public function testARoundTripWithAKeyGivesBackTheSameValue()
    {
        $sealed = SecretBox::seal('s3cret-value', self::CONTEXT, self::KEY);
        $this->assertStringStartsWith('<enc1>' . SecretKey::idOf(self::KEY) . ':', $sealed);
        $this->assertNotSame($sealed, SecretBox::seal('s3cret-value', self::CONTEXT, self::KEY), 'a new nonce each time');
        $opened = SecretBox::open($sealed, self::CONTEXT, self::KEY, '');
        $this->assertTrue($opened->isReadable());
        $this->assertSame('s3cret-value', $opened->value);
        $this->assertSame('current', $opened->role);
    }

    public function testWithoutAKeyValuesAreStoredAsTheyAre()
    {
        $this->assertSame('plain-value', SecretBox::seal('plain-value', self::CONTEXT, ''));
        $opened = SecretBox::open('plain-value', self::CONTEXT, '', '');
        $this->assertTrue($opened->isReadable());
        $this->assertSame('plain', $opened->role);
    }

    public function testEmptyValuesStayEmpty()
    {
        $this->assertSame('', SecretBox::seal('', self::CONTEXT, self::KEY));
        $this->assertTrue(SecretBox::open('', self::CONTEXT, self::KEY, '')->isEmpty());
        $this->assertFalse(SecretBox::open('', self::CONTEXT, self::KEY, '')->isUnreadable());
    }

    public function testAnythingStartingWithThePrefixThatDoesNotOpenIsUnreadableNeverPlain()
    {
        foreach (array('<enc1>', '<enc1>not an envelope', '<enc1>0123456789abcdef:!!!', '<enc1>0123456789abcdef:' . base64_encode('short')) as $stored) {
            $opened = SecretBox::open($stored, self::CONTEXT, self::KEY, '');
            $this->assertTrue($opened->isUnreadable(), $stored);
            $this->assertSame('', $opened->value);
        }
        $this->assertTrue(SecretBox::isSealed('<enc1>x'));
        $this->assertFalse(SecretBox::isSealed('enc1:x'));
    }

    public function testTheWrongKeyAnotherRowOrColumnAndATamperedValueAreUnreadable()
    {
        $sealed = SecretBox::seal('s3cret-value', self::CONTEXT, self::KEY);
        $this->assertTrue(SecretBox::open($sealed, self::CONTEXT, self::OTHER_KEY, '')->isUnreadable());
        $this->assertTrue(SecretBox::open($sealed, 'registrar_accounts.api_key:13', self::KEY, '')->isUnreadable());
        $this->assertTrue(SecretBox::open($sealed, 'registrar_accounts.api_secret:12', self::KEY, '')->isUnreadable());
        $data = base64_decode(substr($sealed, strlen('<enc1>') + 17));
        $data[14] = chr(ord($data[14]) ^ 1);
        $tampered = substr($sealed, 0, strlen('<enc1>') + 17) . base64_encode($data);
        $this->assertTrue(SecretBox::open($tampered, self::CONTEXT, self::KEY, '')->isUnreadable());
        $this->assertTrue(SecretBox::open($sealed, self::CONTEXT, '', '')->isUnreadable(), 'no key');
    }

    public function testThePreviousKeyStillReadsAValue()
    {
        $sealed = SecretBox::seal('s3cret-value', self::CONTEXT, self::OTHER_KEY);
        $opened = SecretBox::open($sealed, self::CONTEXT, self::KEY, self::OTHER_KEY);
        $this->assertTrue($opened->isReadable());
        $this->assertSame('previous', $opened->role);
        $this->assertSame('s3cret-value', $opened->value);
        $this->assertTrue(SecretBox::open($sealed, self::CONTEXT, '', self::OTHER_KEY)->isReadable(), 'a previous key alone still reads');
    }

    public function testAValueOnlyOpensWithTheKeyItsIdNames()
    {
        // A previous key's value relabelled with the current key's id opens with neither, so it's never counted as
        // already on the current key
        $sealed = SecretBox::seal('s3cret-value', self::CONTEXT, self::OTHER_KEY);
        $relabelled = '<enc1>' . SecretKey::idOf(self::KEY) . substr($sealed, strlen('<enc1>') + 16);
        $this->assertTrue(SecretBox::open($relabelled, self::CONTEXT, self::KEY, self::OTHER_KEY)->isUnreadable());
        $this->assertSame('unverified', SecretBox::group(SecretBox::open($relabelled, self::CONTEXT, self::KEY, self::OTHER_KEY)));
        $mfa = Instance::withoutConstructor(TwoFactor::class, array('secret_key' => self::OTHER_KEY, 'previous_key' => ''));
        $stored = $mfa->encodeSecret('12345678901234567890', 7);
        $relabelled = '<enc1>' . SecretKey::idOf(self::KEY) . substr($stored, strlen('<enc1>') + 16);
        $current = Instance::withoutConstructor(TwoFactor::class, array('secret_key' => self::KEY, 'previous_key' => self::OTHER_KEY));
        $this->assertFalse($current->decodeSecret($relabelled, 7));
    }

    public function testAnMfaSetupSavesNothingWhileTheConfiguredKeyIsRefused()
    {
        // sealingKey() gives null for a refused key, and saveSecret() stores nothing then
        $two_factor = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/TwoFactor.php');
        $this->assertStringContainsString("return \$mode['mode'] === 'plain' ? '' : null;", $two_factor);
        $this->assertStringContainsString("if (\$key === null) return KeyState::readSaved() !== null ? 'key_pending' : (\$this->hasSecretKey() ? 'key_state' : 'key_missing');", $two_factor);
        // With no key, nothing is stored unencrypted once encryption is in use (Greg's choice, 2026-11-28)
        $this->assertStringContainsString("return KeyState::readSaved() === null && !KeyState::anyEncrypted(\$this->pdo)", $two_factor);
        $this->assertStringContainsString("if (\$saved === 'key_missing') {", file_get_contents(dirname(__DIR__, 2) . '/settings/security/index.php'));
        $this->assertStringContainsString("if (is_string(\$key) && \$key !== '') \$new_secret", $two_factor);
        $security = file_get_contents(dirname(__DIR__, 2) . '/settings/security/index.php');
        $this->assertStringContainsString("\$saved === 'key_state'", $security);
    }

    public function testEncryptSavedCredentialsNeverGivesAnAllClearWhileValuesCannotBeRead()
    {
        $this->assertSame(true, \DomainMOD\CredentialMessages::encrypted(array('result' => 'done', 'count' => 0, 'unreadable' => 0))[0]);
        list($worked, $message) = \DomainMOD\CredentialMessages::encrypted(array('result' => 'done', 'count' => 0, 'unreadable' => 2));
        $this->assertFalse($worked);
        $this->assertStringNotContainsString('already encrypted', $message);
        $this->assertStringContainsString("2 saved values can't be read", $message);
        list($worked, $message) = \DomainMOD\CredentialMessages::encrypted(array('result' => 'done', 'count' => 3, 'unreadable' => 1));
        $this->assertFalse($worked);
        $this->assertStringStartsWith('3 saved values were encrypted', $message);
    }

    public function testStopEncryptingNeverWritesBackAValueTheConnectionWouldChange()
    {
        list($worked, $message) = \DomainMOD\CredentialMessages::stopped(array('result' => 'unstorable', 'count' => 0, 'items' => array(array('table' => 'settings', 'column' => 'smtp_password', 'name' => ''))));
        $this->assertFalse($worked);
        $this->assertStringContainsString("can't be stored without encryption", $message);
        $cleanup = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/CredentialCleanup.php');
        $this->assertStringContainsString("if (preg_match('/[\\x{10000}-\\x{10FFFF}]/u', \$opened->value) !== 0) {", $cleanup);
    }

    public function testASealingFailureThrows()
    {
        $this->expectException(\RuntimeException::class);
        SecretBox::sealWith('value', self::CONTEXT, '', SecretBox::INFO);
    }

    public function testAValueWithHtmlEntitiesComesBackUnchanged()
    {
        $value = 'p&amp;ss&#039;w&lt;rd';
        $this->assertSame($value, SecretBox::open(SecretBox::seal($value, self::CONTEXT, self::KEY), self::CONTEXT, self::KEY, '')->value);
    }

    public function testTheCredentialKeyDiffersFromTheMfaKey()
    {
        $sealed = SecretBox::sealWith('12345678901234567890', 'user:7', self::KEY, SecretBox::INFO);
        $this->assertFalse(TwoFactor::decodeWithKey($sealed, 7, self::KEY), 'a credential envelope never opens as an MFA secret');
        $mfa = SecretBox::sealWith('12345678901234567890', 'user:7', self::KEY, TwoFactor::KEY_INFO);
        $this->assertFalse(SecretBox::openWith($mfa, 'user:7', self::KEY, SecretBox::INFO));
    }

    public function testAnAccountIdSealedAsASecretDoesNotOpenAsAPlainOne()
    {
        $secret = SecretBox::context('registrar_accounts', 'account_id', 5, SecretBox::KIND_SECRET);
        $plain = SecretBox::context('registrar_accounts', 'account_id', 5, SecretBox::KIND_PLAIN);
        $this->assertSame('registrar_accounts.account_id:5:secret', $secret);
        $sealed = SecretBox::seal('consumer-key', $secret, self::KEY);
        $this->assertTrue(SecretBox::open($sealed, $plain, self::KEY, '')->isUnreadable());
        $this->assertTrue(SecretBox::openAccountIdEitherKind($sealed, 5, self::KEY, '')->isReadable(), 'counted with either kind');
    }

    public function testTheCredentialEnvelopesCheckIsVariableAndTheMfaOneExact()
    {
        $short = SecretBox::seal('x', self::CONTEXT, self::KEY);
        $long = SecretBox::seal(str_repeat('y', 255), self::CONTEXT, self::KEY);
        $this->assertTrue(SecretBox::isWellFormed($short));
        $this->assertTrue(SecretBox::isWellFormed($long));
        $this->assertFalse(SecretBox::isWellFormed($short, SecretKey::ENCRYPTED_BYTES));
        $this->assertFalse(SecretBox::isWellFormed('<enc1>' . SecretKey::idOf(self::KEY) . ':' . base64_encode(str_repeat('z', 28))), 'no ciphertext');
        $mfa = (Instance::withoutConstructor(TwoFactor::class, array('secret_key' => self::KEY, 'previous_key' => '')))->encodeSecret('12345678901234567890', 7);
        $this->assertTrue(SecretBox::isWellFormed($mfa, SecretKey::ENCRYPTED_BYTES));
        $this->assertTrue(SecretKey::isWellFormedEncrypted($mfa));
        $this->assertSame('fine', SecretKey::bucket($mfa, 7, self::KEY));
    }

    public function testMfaSecretsUseTheEnvelopeAndThePreviousKeyAndTheOldFormatStillReads()
    {
        $new = Instance::withoutConstructor(TwoFactor::class, array('secret_key' => self::KEY, 'previous_key' => self::OTHER_KEY));
        $old = Instance::withoutConstructor(TwoFactor::class, array('secret_key' => self::OTHER_KEY, 'previous_key' => ''));
        $stored = $old->encodeSecret('12345678901234567890', 7);
        $this->assertStringStartsWith('<enc1>' . SecretKey::idOf(self::OTHER_KEY) . ':', $stored);
        $this->assertSame('12345678901234567890', $new->decodeSecret($stored, 7), 'the previous key reads it');
        $this->assertTrue($new->needsEncrypting($stored, 7), 'it is sealed again with the current key');
        $this->assertFalse($new->needsEncrypting($new->encodeSecret('12345678901234567890', 7), 7));
        $this->assertSame('fine', SecretKey::bucket($stored, 7, self::KEY, self::OTHER_KEY));
        $this->assertSame('unreadable', SecretKey::bucket($stored, 7, self::KEY));
    }

    public function testAnUnreadableValueDigestsApartFromReadableOnes()
    {
        $a = new SecretValue(SecretValue::UNREADABLE, '', '', '<enc1>aaa');
        $b = new SecretValue(SecretValue::UNREADABLE, '', '', '<enc1>bbb');
        $readable = new SecretValue(SecretValue::READABLE, 'v', 'current', '<enc1>ccc');
        $resealed = new SecretValue(SecretValue::READABLE, 'v', 'current', '<enc1>ddd');
        $this->assertNotSame($a->digest(), $b->digest());
        $this->assertSame($readable->digest(), $resealed->digest(), 'sealing again is not a change');
        $this->assertSame(hash('sha256', 'v'), $readable->digest());
    }

    public function testTheKeyHistoryRecordsKeysAndNeverAKey()
    {
        $fp = SecretKey::fingerprintOf(self::KEY);
        $other = SecretKey::fingerprintOf(self::OTHER_KEY);
        $history = KeyState::withKey(KeyState::emptyHistory(), $other, true);
        $history = KeyState::withKey($history, $fp, true);
        $this->assertTrue(KeyState::hasUsed($history, $other));
        $this->assertSame(substr($fp, 0, 16), KeyState::entry($history, $fp)['id']);
        $this->assertNotSame('', KeyState::entry($history, $other)['to'], 'the older key stopped being used');
        $json = KeyState::encodeHistory($history);
        $this->assertStringNotContainsString(self::KEY, $json);
        $this->assertEquals($history, KeyState::decodeHistory($json));
        $this->assertSame(KeyState::emptyHistory(), KeyState::decodeHistory('not json'));
    }

    public function testARestoreKeepsTheInstallationsKeyStateAndMarksTheBackupsKeysAsImported()
    {
        $own = SecretKey::fingerprintOf(self::KEY);
        $backup = SecretKey::fingerprintOf(self::OTHER_KEY);
        $restored = array('ready' => true, 'row' => true, 'id' => 1, 'current' => $backup,
            'history' => KeyState::withKey(KeyState::emptyHistory(), $backup, true), 'pending' => false);
        $saved = array('restore_id' => str_repeat('a', 32), 'current' => $own, 'history' => KeyState::withKey(KeyState::emptyHistory(), $own, true));
        $merged = KeyState::merged($restored, $saved);
        $this->assertSame($own, $merged['current']);
        $this->assertTrue(KeyState::entry($merged['history'], $backup)['imported']);
        $this->assertFalse(KeyState::hasUsed($merged['history'], $backup), 'an imported key never blocks recording it');
        $this->assertSame(str_repeat('a', 32), $merged['history']['restore_id']);
    }

    public function testASavedKeyStateThatCannotBeReadKeepsEverySaveRefused()
    {
        // A restore's saved key state that's there but can't be read refuses every save, and is never written back,
        // replayed by the next restore, or taken for no saved state
        $state = array('ready' => true, 'row' => true, 'id' => 1, 'current' => SecretKey::fingerprintOf(self::KEY),
            'history' => KeyState::withKey(KeyState::emptyHistory(), SecretKey::fingerprintOf(self::KEY), true),
            'pending' => true, 'saved_unreadable' => true);
        $this->assertSame(array('mode' => 'refuse', 'key' => '', 'reason' => 'pending'), KeyState::mode(null, $state));
        $key_state = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/KeyState.php');
        $this->assertStringContainsString("if (\$saved !== null && !empty(\$saved['unreadable'])) return false;", $key_state);
        $this->assertStringContainsString("if (count(\$history['keys']) !== count(\$record['history']['keys'])) return \$unreadable;", $key_state);
        $this->assertStringContainsString("if (\$state['row']) \$saved = array('current' => \$state['current'], 'history' => \$state['history']);", $key_state);
        // A key used before that isn't current counts as changed, also while none is current (after Stop Encrypting
        // with another key)
        $this->assertStringContainsString("if (\$state['ready'] && !hash_equals(\$state['current'], \$fingerprint) && self::hasUsed(\$state['history'], \$fingerprint)) {", $key_state);
        // Before the update, the installation's own key state (the configured key, or none) is saved too
        $this->assertStringContainsString("if (\$saved === null && !\$ready) {", $key_state);
        // and written the way the restore's other files are, synced before it's renamed into place
        $this->assertStringContainsString("return RestoreRecovery::writeKeyState(\$record);", $key_state);
        $this->assertStringContainsString("return self::writeAtomic(domainmod_restore_path('keys'), self::guarded(\$record), 0644);",
            file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/RestoreRecovery.php'));
        $two_factor = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/TwoFactor.php');
        $this->assertStringContainsString("if (!KeyState::isReady(\$this->pdo)) return KeyState::readSaved() === null ? \$this->secret_key : null;", $two_factor);
        // A value of only spaces is still a value to encrypt
        $cleanup = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/CredentialCleanup.php');
        $this->assertStringContainsString('WHERE LENGTH(ra.account_id) > 0', $cleanup);
        $this->assertStringContainsString('WHERE LENGTH(`" . $column . "`) > 0', $cleanup);
        // The Cleanup actions write a saved state back on its own before their own transaction
        $cleanup = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/CredentialCleanup.php');
        $this->assertStringContainsString("KeyState::writeBack(\$pdo);\n        \$pdo->beginTransaction();", $cleanup);
    }

    public function testASchemaThatCannotBeReadDecidesNoWrite()
    {
        // A database whose catalogue can't be read (SQLite has no INFORMATION_SCHEMA) counts as not ready for the pages,
        // but a write fails rather than being decided without the columns, and MFA setup seals and stores nothing
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        KeyState::forget();
        $this->assertFalse(KeyState::isReady($pdo));
        $this->assertTrue(KeyState::schemaFailed($pdo));
        $this->assertNull(Instance::withoutConstructor(TwoFactor::class, array('secret_key' => '', 'pdo' => $pdo))->sealingKey());
        $this->assertNull(Instance::withoutConstructor(TwoFactor::class, array('secret_key' => self::KEY, 'pdo' => $pdo))->sealingKey());
        // and a check for encrypted values, or the key's status, fails rather than finding nothing
        foreach (array('anyEncrypted', 'status') as $check) {
            try {
                KeyState::$check($pdo);
                $this->fail('KeyState::' . $check . '() answered without the schema');
            } catch (\PDOException $e) {
                $this->assertStringContainsStringIgnoringCase('information_schema', $e->getMessage());
            }
        }
        try {
            KeyState::upgradeSchema($pdo);
            $this->fail('upgradeSchema() changed the columns without the schema');
        } catch (\PDOException $e) {
            $this->assertStringContainsStringIgnoringCase('information_schema', $e->getMessage());
        }
        // The restore steps and the second look after the lock read it the same way
        $key_state = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/KeyState.php');
        $this->assertSame(2, substr_count($key_state, 'self::isReady($pdo)'), 'only peek() and settle(), whose lock() checks it, read it unchecked');
        $pdo->beginTransaction();
        try {
            KeyState::lock($pdo);
            $this->fail('lock() decided a write without the schema');
        } catch (\PDOException $e) {
            // (the schema read's own error, not a later query's)
            $this->assertStringContainsStringIgnoringCase('information_schema', $e->getMessage());
        } finally {
            $pdo->rollBack();
            KeyState::forget();
        }
    }

    public function testTheStoppedStateIsTheStoppedKeyWithNoCurrentKey()
    {
        $fp = SecretKey::fingerprintOf(self::KEY);
        $history = KeyState::withKey(KeyState::emptyHistory(), $fp, true);
        $history['keys'][0]['stopped'] = true;
        $state = array('ready' => true, 'current' => '', 'history' => $history);
        $this->assertTrue(KeyState::isStopped($state, self::KEY));
        $this->assertFalse(KeyState::isStopped($state, self::OTHER_KEY));
        $state['current'] = $fp;
        $this->assertFalse(KeyState::isStopped($state, self::KEY));
        $this->assertSame('', KeyState::stoppedFingerprint(KeyState::withKey($history, $fp, true)), 'using it again clears the mark');
    }

    public function testCountsGroupValuesByTheKeyThatOpensThemAndDamagedOnesApart()
    {
        $counts = CredentialCleanup::emptyCounts();
        CredentialCleanup::countValue($counts, 'registrar_accounts', 'api_key', 3, 'plain-key');
        CredentialCleanup::countValue($counts, 'registrar_accounts', 'api_key', 3, '<enc1>broken');
        CredentialCleanup::countValue($counts, 'registrar_accounts', 'api_key', 3, SecretBox::seal('v', 'registrar_accounts.api_key:3', self::OTHER_KEY));
        CredentialCleanup::countValue($counts, 'registrar_accounts', 'api_key', 3, '');
        $this->assertSame(1, $counts['plain']);
        $this->assertSame(1, $counts['damaged']);
        $this->assertSame(array(SecretKey::idOf(self::OTHER_KEY) => 1), $counts['unverified']);
        $this->assertSame(1, CredentialCleanup::unreadableCount($counts));
    }

    // Every count line goes through ngettext with the count it shows, so languages with more plural forms can agree
    public function testTheCountLinesArePluralByTheirCount()
    {
        $counts = CredentialCleanup::emptyCounts();
        $counts['plain'] = 1;
        $counts['damaged'] = 2;
        $counts['unknown'] = 1;
        $counts['unverified'] = array('0123456789abcdef' => 1200);
        $this->assertSame(array(
            "Saved credentials: 1,200 encrypted with key ID 0123456789abcdef (unverified), which the configured keys can't open.",
            "Saved credentials: 1 encrypted with a key that isn't known (from before key IDs were recorded).",
            'Saved credentials: 2 damaged, which no key can read.',
            'Saved credentials: 1 not encrypted.',
        ), CredentialCleanup::countLines($counts, 'Saved credentials'));
        $cleanup = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/CredentialCleanup.php');
        $this->assertStringNotContainsString("sprintf(_('%1\$s: %2\$s", $cleanup);
        foreach (array("\$counts['current']" => 'encrypted with the current key (key ID %3$s).',
                     "\$counts['previous']" => 'encrypted with the previous key (key ID %3$s).',
                     '$count' => "encrypted with key ID %3\$s (unverified), which the configured keys can\\'t open.",
                     "\$counts['unknown']" => "encrypted with a key that isn\\'t known (from before key IDs were recorded).",
                     "\$counts['damaged']" => 'damaged, which no key can read.',
                     "\$counts['plain']" => 'not encrypted.') as $count => $message) {
            $message = "'%1\$s: %2\$s " . $message . "'";
            $this->assertStringContainsString('$lines[] = sprintf(ngettext(' . $message . ",\n", $cleanup, $message);
            $this->assertStringContainsString($message . ', ' . $count . "),\n", $cleanup, $message);
            $this->assertStringContainsString('$what, number_format(' . $count . ')', $cleanup, $message);
        }
    }

    public function testABackupSummaryNamesKeyIdsNeverValues()
    {
        $counts = CredentialCleanup::emptyCounts();
        $counts['plain'] = 2;
        $counts['unverified'] = array('0123456789abcdef' => 3);
        $summary = RestoreRecovery::keySummary($counts);
        $this->assertSame(array(array('id' => '0123456789abcdef', 'role' => 'unverified', 'count' => 3)), $summary['keys']);
        $this->assertSame(2, $summary['plain']);
        $line = RestoreRecovery::manifestLine(array('settings' => 1), '5.0.0', $summary);
        $this->assertStringContainsString('"keys"', $line);
        $this->assertStringNotContainsString('"keys"', RestoreRecovery::manifestLine(array('settings' => 1), '4.27.0'), 'older manifests have none');
        $this->assertSame(array(), RestoreRecovery::keySummaryNotices(null));
        $this->assertCount(1, RestoreRecovery::keySummaryNotices($summary));
    }

    public function testTheDataWarehouseOpensTheCredentialEachBuildUsesAndStopsOnAnUnreadableOne()
    {
        $readable_token = (object) array('id' => 1, 'name' => 'one', 'api_token' => 'tok', 'hash' => '<enc1>unused-and-broken');
        $unreadable = (object) array('id' => 2, 'name' => 'two', 'api_token' => '', 'hash' => '<enc1>broken');
        list($rows, $names) = DwBuild::openCredentials(array($readable_token, $unreadable));
        $this->assertSame(array('two'), $names);
        $this->assertSame('tok', $rows[0]->api_token);
        $this->assertSame('', $rows[0]->hash, 'the unused hash is never sent');
        $this->assertSame('unreadable', DwBuild::unreadableResult($names)['status']);
    }

    public function testDynadotNeverCountsAnUnreadableSecretAsMissing()
    {
        $this->assertTrue(DynadotSecretSuggestion::usesLegacyApi('Dynadot', 'key', '   '));
        $this->assertFalse(DynadotSecretSuggestion::usesLegacyApi('Dynadot', 'key', 'unreadable'));
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/DynadotSecretSuggestion.php');
        $this->assertStringContainsString('if ($key->isUnreadable() || $secret->isUnreadable()) continue;', $source);
    }

    public function testTheRefreshFingerprintsOpenedValuesSoASealIsNotAChange()
    {
        $row = function ($stored) {
            return (object) array('account_id' => 9, 'api_registrar_name' => 'GoDaddy', 'username' => 'u', 'password' => '',
                'api_account_id' => '', 'reseller_id' => '', 'api_app_name' => '', 'api_key' => $stored, 'api_secret' => '', 'api_ip_id' => 0);
        };
        $refresh = Instance::withoutConstructor(DomainRefresh::class);
        $hash = new \ReflectionMethod(DomainRefresh::class, 'credentialHash');
        $plain = DomainRefresh::openCredentials($row('the-key'));
        $broken_a = DomainRefresh::openCredentials($row('<enc1>aaaa'));
        $broken_b = DomainRefresh::openCredentials($row('<enc1>bbbb'));
        $this->assertSame(array('api_key'), $broken_a->unreadable_credentials);
        $this->assertSame('', $broken_a->api_key, 'an envelope never reaches a registrar');
        $this->assertNotSame($hash->invoke($refresh, $broken_a), $hash->invoke($refresh, $broken_b));
        $this->assertSame($hash->invoke($refresh, $plain), $hash->invoke($refresh, DomainRefresh::openCredentials($row('the-key'))));
    }

    public function testTheAccountIdPlanBlanksASecretMovedToAPlainRegistrarAndKeepsAnUnchangedValue()
    {
        $moved = Api::accountIdPlan(5, 'consumer-key', true, false, 'typed', false);
        $this->assertTrue($moved['write']);
        $this->assertSame('', $moved['plain']);
        $this->assertTrue($moved['cleared']);
        $kept = Api::accountIdPlan(5, '12345', false, false, '12345', false);
        $this->assertFalse($kept['write'], 'the same value as saved is kept, not written again');
        $secret_kept = Api::accountIdPlan(5, 'consumer-key', true, true, '', false);
        $this->assertFalse($secret_kept['write']);
        $sealed = SecretBox::seal('12345', SecretBox::context('registrar_accounts', 'account_id', 5, SecretBox::KIND_PLAIN), self::KEY);
        $unreadable_move = Api::accountIdPlan(5, $sealed, false, true, '', false);
        $this->assertNotSame('', $unreadable_move['error'], 'a kept value that can\'t be opened stops the move');
    }

    public function testAnUntouchedMaskedAccountIdIsKeptEvenIfAnotherEditorMadeItReadable()
    {
        // Drawn masked (it couldn't be read), then replaced by a readable one before this save: empty still keeps it
        $kept = Api::accountIdPlan(5, '67890', false, false, '', false, true);
        $this->assertFalse($kept['write']);
        // Without the mark, an empty plain field replaces a readable value, as before
        $this->assertTrue(Api::accountIdPlan(5, '67890', false, false, '', false)['write']);
        // The Remove box still blanks it
        $removed = Api::accountIdPlan(5, '67890', false, false, '', true, true);
        $this->assertTrue($removed['write']);
        $this->assertSame('', $removed['plain']);
    }

    public function testASealedValueThatWouldNotFitItsColumnIsNeverStored()
    {
        // The sealed length is worked out exactly, so the writer refuses before anything is saved
        foreach (array(1, 2, 3, 30, 49129) as $length) {
            $plain = str_repeat('a', $length);
            $this->assertSame(strlen(SecretBox::seal($plain, self::CONTEXT, self::KEY)), \DomainMOD\CredentialWriter::sealedLength($plain));
        }
        $writer = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/CredentialWriter.php');
        $this->assertStringContainsString("if (!KeyState::fits(\$this->pdo, \$table, \$column, \$sealed)) throw new CredentialSaveException(self::message('too_long'));", $writer);
        $cleanup = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/CredentialCleanup.php');
        $this->assertSame(2, substr_count($cleanup, "if (!KeyState::fits(\$pdo, \$value['table'], \$value['column'], \$sealed))"));
    }

    public function testEveryUnreadableSavedCredentialStopsTheQueueAndTheRefreshAsking()
    {
        // Not only the ones an API requires: dispatch opens optional ones too (GoDaddy's API secret, Cloudflare's password)
        $api = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/Api.php');
        $this->assertStringContainsString("foreach (array('password', 'account_id', 'api_key', 'api_secret') as \$column) {", $api);
        $refresh = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/DomainRefresh.php');
        $this->assertStringContainsString("return (array) (\$row->unreadable_credentials ?? array()) !== array();", $refresh);
        // And Encrypt Saved Credentials says when a value was too long to encrypt
        list($worked, $message) = \DomainMOD\CredentialMessages::encrypted(array('result' => 'done', 'count' => 0, 'unreadable' => 0, 'too_long' => 1));
        $this->assertFalse($worked);
        $this->assertStringContainsString('too long to store encrypted', $message);
    }

    public function testNoPageOrClassReadsOrWritesACredentialColumnExceptThroughSecretBox()
    {
        // Every file that names a stored credential in SQL also opens or seals through SecretBox or its writer
        $files = array('assets/add/registrar-account.php', 'assets/edit/registrar-account.php', 'assets/add/ssl-provider-account.php',
            'assets/edit/ssl-provider-account.php', 'admin/dw/add-server.php', 'admin/dw/edit-server.php', 'admin/settings/index.php',
            'classes/DomainMOD/Api.php', 'classes/DomainMOD/Assets.php', 'classes/DomainMOD/DomainRefresh.php', 'classes/DomainMOD/Smtp.php',
            'classes/DomainMOD/DwBuild.php', 'classes/DomainMOD/DynadotSecretSuggestion.php', 'classes/DomainMOD/ChangeHistoryOperation.php');
        foreach ($files as $file) {
            $source = file_get_contents(DIR_ROOT . '/' . $file);
            $this->assertMatchesRegularExpression('/SecretBox::|credential_writer->store\(|CredentialWriter|DwBuild::openCredentials/', $source, $file);
        }
        // New rows are inserted with their credentials empty and sealed after the insert, in the caller's transaction
        $assets = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Assets.php');
        $this->assertStringContainsString("\$stmt->bindValue('api_key', '', \\PDO::PARAM_STR);", $assets);
        $this->assertLessThan(strpos($assets, "\$credential_writer->store('registrar_accounts'"), strpos($assets, 'INSERT INTO registrar_accounts'));
        $csv = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Csv.php');
        $this->assertLessThan(strpos($csv, '$history_costs = $history_op->captureCosts'), strpos($csv, 'KeyState::writer('));
    }

    public function testTheDomainQueueFailsARowWithUnreadableCredentialsInsteadOfRetryingIt()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/DomainQueue.php');
        $this->assertSame(2, substr_count($source, '} catch (CredentialUnreadableException $e) {'), 'both dispatch paths');
        $this->assertStringContainsString("\$this->markInvalidDomain(\$row->id, 'credentials_unreadable');", $source);
        $this->assertStringContainsString('$message = CredentialUnreadableException::queueMessage();', $source);
        // a list finished for that reason is in PHP's error log too, since the Debug Log keeps it only in Debug Mode
        $this->assertStringContainsString("error_log('DomainMOD: ' . \$e->getMessage() . ' (Domain Queue list ' . (int) \$row->id . ')');", $source);
        $step_two = file_get_contents(DIR_ROOT . '/queue/add/step-two/index.php');
        $this->assertStringContainsString("if (\$_SERVER['REQUEST_METHOD'] == 'POST' && \$unreadable_credentials) {", $step_two);
    }

    public function testEmailOpensTheSmtpPasswordOnlyWhenAuthenticationIsOn()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Smtp.php');
        $this->assertStringContainsString("if ((string) \$username !== '') {", $source);
        $this->assertStringContainsString('if ($mail->SMTPAuth && $this->password_unreadable) {', $source);
        $this->assertStringNotContainsString('empty($username)', $source);
    }

    public function testTheNewSettingsColumnsAreNeverRecordedAndTheCleanupEventsAreKnown()
    {
        $this->assertContains('current_key_fingerprint', \DomainMOD\ChangeHistory::NEVER['setting']);
        $this->assertContains('key_history', \DomainMOD\ChangeHistory::NEVER['setting']);
        foreach (array(CredentialCleanup::EVENT_ENCRYPTED, CredentialCleanup::EVENT_USED_AGAIN, CredentialCleanup::EVENT_STOPPED) as $event) {
            $this->assertContains($event, \DomainMOD\ChangeHistory::EVENT_FIELDS['system']);
        }
    }

} //@formatter:on
