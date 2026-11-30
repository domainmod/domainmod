<?php
/**
 * /tests/Unit/BackupChecklistTest.php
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

use DomainMOD\BackupChecklist;
use DomainMOD\SecretKey;
use DomainMOD\TwoFactor;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * Backup & Restore's "Before You Back Up" checklist (DomainMOD\BackupChecklist, Greg's choice, 2026-11-27): the MFA key,
 * recovery codes, private storage, and the version a restore needs, each worked out from the database, in the Dashboard's
 * Getting Started card and circles. A check that fails is shown as one that couldn't be checked, never as done, and the
 * page shows the MFA key's backup lines in the checklist only, not in the Back Up card as well.
 */
#[RunTestsInSeparateProcesses]
class BackupChecklistTest extends TestCase
{
    const KEY = 'correct horse battery staple, but longer than 32';
    const SECRET = '12345678901234567890';

    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
        define('SOFTWARE_TITLE', 'DomainMOD');
        define('SOFTWARE_VERSION', '5.0.0');
    }

    protected function source($path)
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
        $this->assertNotFalse($source, $path);
        return $source;
    }

    // A stored secret for $user_id, encrypted with $key, or without encryption when $key is ''
    protected function stored($key, $user_id)
    {
        return Instance::withoutConstructor(TwoFactor::class, array('secret_key' => $key))->encodeSecret(self::SECRET, $user_id);
    }

    protected function counts(array $buckets = array())
    {
        return array_merge(array_fill_keys(SecretKey::BUCKETS, 0), $buckets);
    }

    // CredentialCleanup::counts() for a database with the key's columns, with this many plain values of each
    protected function keyCounts($plain_credentials = 0, $plain_mfa = 0)
    {
        $credentials = \DomainMOD\CredentialCleanup::emptyCounts();
        $credentials['plain'] = $plain_credentials;
        $mfa = \DomainMOD\CredentialCleanup::emptyCounts();
        $mfa['plain'] = $plain_mfa;
        return array('credentials' => $credentials, 'mfa' => $mfa);
    }

    protected function codes($mfa_users, $unconfirmed, $admin_unconfirmed = false, $used_up = 0)
    {
        return array('mfa_users' => $mfa_users, 'unconfirmed' => $unconfirmed, 'used_up' => $used_up, 'admin_unconfirmed' => $admin_unconfirmed);
    }

    // A database at $version whose users answer with these secrets (by id) and these recovery code counts (a Throwable
    // for either makes that query fail)
    protected function database($version, $secrets, $codes)
    {
        $rows = array();
        if (is_array($secrets)) {
            foreach ($secrets as $id => $secret) $rows[] = array('id' => $id, 'two_factor_secret' => $secret);
        }
        return new RecordingPdo(array(
            'SELECT db_version' => $version instanceof \Throwable ? $version : array(array(array('db_version' => $version))),
            'SELECT id, two_factor_secret' => $secrets instanceof \Throwable ? $secrets : array($rows),
            'AS admin_unconfirmed' => $codes instanceof \Throwable ? $codes : array(array($codes))));
    }

    // With a key: done, with its id and where to keep it, from SecretKey::backupLines()
    public function testTheMfaKeyIsDoneWithAKeySet()
    {
        $counts = $this->counts(array('fine' => 2));
        $item = BackupChecklist::mfaKeyItem($counts, self::KEY);
        $this->assertSame('done', $item['state']);
        $this->assertSame('MFA key', $item['title']);
        $this->assertSame(implode(' ', SecretKey::backupLines($counts, self::KEY)), $item['text']);
        $this->assertStringContainsString('(key ID <bdi dir="ltr">' . SecretKey::idOf(self::KEY) . '</bdi>) safely, apart from your backups', $item['text']);
        $this->assertStringNotContainsString(self::KEY, $item['text']);
        // A key set before anyone has MFA is done too
        $this->assertSame('done', BackupChecklist::mfaKeyItem($this->counts(), self::KEY)['state']);
    }

    // With a key that can't read some MFA secrets: a warning, since they need another key, linking to the MFA Key page
    public function testTheMfaKeyWarnsWhenTheKeyCantReadSomeSecrets()
    {
        $counts = $this->counts(array('fine' => 2, 'unreadable' => 1));
        $item = BackupChecklist::mfaKeyItem($counts, self::KEY);
        $this->assertSame('warning', $item['state']);
        $this->assertStringStartsWith(implode(' ', SecretKey::backupLines($counts, self::KEY)), $item['text']);
        $this->assertStringContainsString("Some MFA secrets here can&#039;t be read with the configured key", $item['text']);
        $this->assertStringEndsWith('<a href="/dm/admin/mfa-key/">Administration -&gt; MFA Key</a> has the details.', $item['text']);
        $this->assertSame('warning', BackupChecklist::mfaKeyItem($this->counts(array('unreadable' => 1)), self::KEY, $this->keyCounts())['state']);
    }

    // With a key, before the database has the key's columns, an MFA secret stored without encryption is a warning with the
    // MFA Key page's line for it. Once the columns are in, CredentialCleanup's counts cover it (see testTheMfaKeyCoversTheSavedCredentials).
    public function testTheMfaKeyWarnsWhenSecretsAreStoredWithoutEncryptionBeforeTheKeysColumns()
    {
        $counts = $this->counts(array('fine' => 1, 'raw' => 2));
        $item = BackupChecklist::mfaKeyItem($counts, self::KEY);
        $this->assertSame('warning', $item['state']);
        $this->assertStringContainsString(implode(' ', SecretKey::backupLines($counts, self::KEY)) . ' 2 users&#039; MFA secrets are stored without encryption until each one next uses a correct code', $item['text']);
        $this->assertStringEndsWith('<a href="/dm/admin/mfa-key/">Administration -&gt; MFA Key</a> has the details.', $item['text']);
        $this->assertSame('done', BackupChecklist::mfaKeyItem($counts, self::KEY, $this->keyCounts())['state'], 'the counts with the columns decide');
    }

    // No key, with MFA secrets saved as they are: a warning that the backups hold them, linking to the MFA Key page
    public function testTheMfaKeyWarnsWhenSecretsAreSavedWithoutAKey()
    {
        $counts = $this->counts(array('raw' => 3));
        $item = BackupChecklist::mfaKeyItem($counts, '');
        $this->assertSame('warning', $item['state']);
        $this->assertSame(implode(' ', SecretKey::backupLines($counts, '')), $item['text']);
        $this->assertStringContainsString('so these backups include them as they are. <a href="/dm/admin/mfa-key/">Administration -&gt; MFA Key</a>', $item['text']);
    }

    // No key and nothing to protect yet: a note that a key protects MFA secrets and saved credentials, linking to the
    // MFA Key page
    public function testTheMfaKeyIsANoteWhileThereIsNothingToProtect()
    {
        $item = BackupChecklist::mfaKeyItem($this->counts(), '');
        $this->assertSame('note', $item['state']);
        $this->assertStringStartsWith('An MFA key keeps MFA secrets and saved credentials encrypted, in your database and in your backups.', $item['text']);
        $this->assertSame('note', BackupChecklist::mfaKeyItem($this->counts(), '', $this->keyCounts())['state']);
        $this->assertStringContainsString('<a href="/dm/admin/mfa-key/">Administration -&gt; MFA Key</a> shows how to set one.', $item['text']);
    }

    // The key missing: the warning to put the original key back, with the keys the backups need
    public function testTheMfaKeyWarnsWhenTheKeyIsMissing()
    {
        $counts = $this->counts(array('encrypted' => 2));
        $item = BackupChecklist::mfaKeyItem($counts, '');
        $this->assertSame('warning', $item['state']);
        $this->assertStringStartsWith("Not set, but 2 users&#039; MFA secrets are encrypted. Put the original key back.", $item['text']);
        $this->assertStringContainsString(SecretKey::backupLines($counts, '')[0], $item['text']);
        $this->assertStringEndsWith('<a href="/dm/admin/mfa-key/">Administration -&gt; MFA Key</a> has the details.', $item['text']);
    }

    // The key missing while only saved credentials (or a recorded key) need it, with no MFA secret encrypted: KeyState's
    // 'missing' makes it the warning to put the original key back, never the suggestion to set a new one
    public function testTheMfaKeyWarnsWhenOnlySavedCredentialsNeedTheMissingKey()
    {
        $item = BackupChecklist::mfaKeyItem($this->counts(), '', $this->keyCounts(), 'missing');
        $this->assertSame('warning', $item['state']);
        $this->assertStringStartsWith('Not set, but saved values are encrypted. Put the original key back.', $item['text']);
        $this->assertStringContainsString('Backups hold the saved credentials as they&#039;re stored, encrypted if a key was set, but never the key itself.', $item['text']);
        $this->assertStringEndsWith('<a href="/dm/admin/mfa-key/">Administration -&gt; MFA Key</a> has the details.', $item['text']);
        $this->assertStringNotContainsString('shows how to set one', $item['text']);
        $this->assertStringNotContainsString('aren&#039;t encrypted', $item['text']);
        // Plain values beside them don't turn it into the no-key warning either
        $mixed = BackupChecklist::mfaKeyItem($this->counts(array('raw' => 1)), '', $this->keyCounts(2), 'missing');
        $this->assertStringStartsWith('Not set, but saved values are encrypted.', $mixed['text']);
        $this->assertStringNotContainsString('shows how to set one', $mixed['text']);
        // Before the database has the key's columns (a restore that stopped part-way), the same warning without them
        $this->assertSame('warning', BackupChecklist::mfaKeyItem($this->counts(), '', false, 'missing')['state']);
        // Encrypted MFA secrets keep their own words, and 'none' changes nothing
        $this->assertStringStartsWith("Not set, but 2 users&#039; MFA secrets are encrypted.", BackupChecklist::mfaKeyItem($this->counts(array('encrypted' => 2)), '', false, 'missing')['text']);
        $this->assertSame('note', BackupChecklist::mfaKeyItem($this->counts(), '', $this->keyCounts(), 'none')['state']);
        // Private storage doesn't say the backups hold them unencrypted
        $this->assertSame('Backups hold all of your data, so keep them somewhere private.', BackupChecklist::storageItem('', $this->counts(), 'missing')['text']);
    }

    // A restore's key settings still to be put back, with no key set: like MfaKeySuggestion, no new key is suggested and
    // nothing says the values aren't encrypted, only the Dashboard's warning to put the settings back
    public function testTheMfaKeyWarnsWhileARestoresKeySettingsArePending()
    {
        $item = BackupChecklist::mfaKeyItem($this->counts(array('raw' => 1)), '', $this->keyCounts(2), 'pending');
        $this->assertSame('warning', $item['state']);
        $this->assertStringStartsWith('DomainMOD&#039;s encryption key settings, saved before a restore, haven&#039;t been put back yet, so credentials can&#039;t be saved. <a href="/dm/admin/mfa-key/">Administration -&gt; MFA Key</a> says what to do.', $item['text']);
        $this->assertStringContainsString('Backups hold the saved credentials as they&#039;re stored, encrypted if a key was set, but never the key itself.', $item['text']);
        $this->assertStringNotContainsString('shows how to set one', $item['text']);
        $this->assertStringNotContainsString('aren&#039;t encrypted', $item['text']);
        $this->assertStringNotContainsString('as they are', $item['text']);
        // Nothing stored yet: still the warning, not the note suggesting a key
        $this->assertSame('warning', BackupChecklist::mfaKeyItem($this->counts(), '', false, 'pending')['state']);
        // Private storage doesn't say the backups hold them unencrypted
        $this->assertSame('Backups hold all of your data, so keep them somewhere private.', BackupChecklist::storageItem('', $this->counts(), 'pending')['text']);
    }

    // Once the database has the key's columns, the item also says what backups hold of the saved credentials
    // (BackupChecklist::credentialLines()), and a key set while values are still stored without encryption is a warning
    public function testTheMfaKeyCoversTheSavedCredentials()
    {
        $counts = $this->counts(array('fine' => 1));
        $done = BackupChecklist::mfaKeyItem($counts, self::KEY, $this->keyCounts());
        $this->assertSame('done', $done['state']);
        $this->assertStringContainsString('apart from your backups, and note that these backups need it.', $done['text']);
        $this->assertStringContainsString('Backups hold the saved credentials as they&#039;re stored, encrypted if a key was set, but never the key itself.', $done['text']);
        $this->assertStringNotContainsString('stored without encryption', $done['text']);

        $plain = BackupChecklist::mfaKeyItem($counts, self::KEY, $this->keyCounts(2));
        $this->assertSame('warning', $plain['state']);
        $this->assertStringContainsString('Saved credentials now: 2 not encrypted.', $plain['text']);
        $this->assertStringContainsString('Some values are stored without encryption, so a backup taken now contains them unencrypted. Keep it private.', $plain['text']);
        $this->assertStringEndsWith('<a href="/dm/admin/maintenance/">Administration -&gt; Cleanup</a> can encrypt them now with Encrypt Saved Credentials.', $plain['text']);
        // An MFA secret saved before the key was set counts too
        $this->assertSame('warning', BackupChecklist::mfaKeyItem($counts, self::KEY, $this->keyCounts(0, 1))['state']);

        // No key, with saved credentials only: SecretKey::backupLines()'s no-key line, which covers them
        $no_key = BackupChecklist::mfaKeyItem($this->counts(), '', $this->keyCounts(3));
        $this->assertSame('warning', $no_key['state']);
        $this->assertStringStartsWith(SecretKey::backupLines($this->counts(), '', 3)[0], $no_key['text']);
        $this->assertStringNotContainsString('Some values are stored without encryption', $no_key['text'], 'the no-key line already says so');

        // Before the database has the key's columns, none of the credential lines
        $this->assertSame(array(), BackupChecklist::credentialLines(false));
        $this->assertStringNotContainsString('saved credentials (', BackupChecklist::mfaKeyItem($counts, self::KEY)['text']);
    }

    // Counts that couldn't be read are never shown as done
    public function testTheMfaKeyCouldntBeChecked()
    {
        $item = BackupChecklist::mfaKeyItem(null, self::KEY);
        $this->assertSame('unknown', $item['state']);
        $this->assertSame("This couldn&#039;t be checked. Reload the page to try again.", $item['text']);
    }

    public function testRecoveryCodesAreDoneWhenEveryMfaUserHasConfirmedThem()
    {
        $item = BackupChecklist::recoveryCodesItem($this->codes(3, 0));
        $this->assertSame('done', $item['state']);
        $this->assertSame('Recovery codes', $item['title']);
        $this->assertStringStartsWith('Every user with MFA has confirmed saving their recovery codes.', $item['text']);
    }

    public function testRecoveryCodesAreANoteWhileNoOneHasMfa()
    {
        $item = BackupChecklist::recoveryCodesItem($this->codes(0, 0));
        $this->assertSame('note', $item['state']);
        $this->assertSame('No one has MFA on yet, so there are no recovery codes to save.', $item['text']);
    }

    // A count, never a name, linking to Settings -> Security, where each user gets new codes
    public function testRecoveryCodesWarnWithHowManyHaventConfirmed()
    {
        $one = BackupChecklist::recoveryCodesItem($this->codes(3, 1));
        $this->assertSame('warning', $one['state']);
        $this->assertStringStartsWith("1 user with MFA hasn&#039;t confirmed saving their recovery codes.", $one['text']);
        $this->assertStringNotContainsString('admin,', $one['text']);
        $this->assertStringEndsWith('Each user can get new codes in <a href="/dm/settings/security/">Settings -&gt; Security</a>.', $one['text']);

        $many = BackupChecklist::recoveryCodesItem($this->codes(1500, 1200));
        $this->assertStringStartsWith("1,200 users with MFA haven&#039;t confirmed saving their recovery codes.", $many['text']);
    }

    // The account with the username admin is named when it's one of them, since no one else can reset its MFA
    public function testRecoveryCodesNameTheAdminAccount()
    {
        $alone = BackupChecklist::recoveryCodesItem($this->codes(2, 1, true));
        $this->assertSame('warning', $alone['state']);
        $this->assertStringContainsString("It&#039;s the account with the username admin, and no one else can reset its MFA.", $alone['text']);

        $among = BackupChecklist::recoveryCodesItem($this->codes(4, 3, true));
        $this->assertStringContainsString('One of them is the account with the username admin, and no one else can reset its MFA.', $among['text']);
    }

    // Codes confirmed but all used up leave a user with none to sign in with, so they're a warning too
    public function testRecoveryCodesWarnWhenSomeHaveNoneLeft()
    {
        $one = BackupChecklist::recoveryCodesItem($this->codes(3, 0, false, 1));
        $this->assertSame('warning', $one['state']);
        $this->assertStringStartsWith('1 user with MFA has no recovery codes left.', $one['text']);
        $this->assertStringEndsWith('Each user can get new codes in <a href="/dm/settings/security/">Settings -&gt; Security</a>.', $one['text']);

        $both = BackupChecklist::recoveryCodesItem($this->codes(1500, 2, false, 1200));
        $this->assertStringStartsWith("2 users with MFA haven&#039;t confirmed saving their recovery codes. 1,200 users with MFA have no recovery codes left.", $both['text']);

        // The admin account alone among them, or one of several
        $alone = BackupChecklist::recoveryCodesItem($this->codes(2, 0, true, 1));
        $this->assertStringContainsString("It&#039;s the account with the username admin, and no one else can reset its MFA.", $alone['text']);
        $among = BackupChecklist::recoveryCodesItem($this->codes(4, 1, true, 1));
        $this->assertStringContainsString('One of them is the account with the username admin, and no one else can reset its MFA.', $among['text']);
    }

    public function testRecoveryCodesCouldntBeChecked()
    {
        $this->assertSame('unknown', BackupChecklist::recoveryCodesItem(null)['state']);
    }

    // Only active users with a saved secret count, and only counts come back
    public function testTheRecoveryCodeCountsComeFromActiveMfaUsers()
    {
        $pdo = $this->database('5.0.0', array(), array('mfa_users' => '4', 'unconfirmed' => '2', 'used_up' => '1', 'admin_unconfirmed' => '1'));
        $this->assertSame($this->codes(4, 2, true, 1), BackupChecklist::recoveryCodeCounts($pdo));
        $statement = $pdo->statementsWith('AS admin_unconfirmed')[0];
        $sql = preg_replace('/\s+/', ' ', $statement['sql']);
        // A confirmed user with no unused code left counts as having none
        $this->assertStringContainsString("two_factor_codes_confirmed = '1' AND NOT EXISTS ( SELECT 1 FROM user_recovery_codes WHERE user_id = users.id AND used_time = :never)", $sql);
        $this->assertSame(TwoFactor::NEVER, $statement['params']['never'] ?? null);
        // The account with the username admin counts when it hasn't confirmed its codes or has none left
        $this->assertStringContainsString("username = 'admin' AND (two_factor_codes_confirmed <> '1' OR NOT EXISTS ( SELECT 1 FROM user_recovery_codes WHERE user_id = users.id AND used_time = :never_admin))", $sql);
        $this->assertSame(TwoFactor::NEVER, $statement['params']['never_admin'] ?? null);
        $this->assertStringContainsString("WHERE active = '1' AND two_factor_secret <> ''", $sql);
        $this->assertStringContainsString("two_factor_codes_confirmed <> '1'", $sql);
        $this->assertStringContainsString("username = 'admin'", $sql);
        $this->assertStringNotContainsString('SELECT username', $sql);
    }

    // A note, always: backups hold all the data, and with no key, the saved credentials and MFA secrets unencrypted
    public function testPrivateStorageIsAlwaysANote()
    {
        $with_key = BackupChecklist::storageItem(self::KEY);
        $this->assertSame('note', $with_key['state']);
        $this->assertSame('Backups hold all of your data, so keep them somewhere private.', $with_key['text']);

        $without_key = BackupChecklist::storageItem('');
        $this->assertSame('note', $without_key['state']);
        $this->assertStringEndsWith('they also hold saved credentials, such as registrar API keys, and MFA secrets, unencrypted.', $without_key['text']);
        // Not while the key is missing, when the MFA key item says what the backups need
        $missing = BackupChecklist::storageItem('', $this->counts(array('encrypted' => 1)));
        $this->assertSame('Backups hold all of your data, so keep them somewhere private.', $missing['text']);
    }

    // The version that makes this installation's backups, isolated left to right
    public function testTheVersionIsANoteNamingThisVersion()
    {
        $item = BackupChecklist::versionItem('5.0.0');
        $this->assertSame('note', $item['state']);
        $this->assertSame('Restore a backup only to an installation on the same version of DomainMOD that made it. This installation is on version <bdi dir="ltr">5.0.0</bdi>.', $item['text']);
    }

    // The whole list from a database: each item from its own query, in order
    public function testTheItemsComeFromTheDatabase()
    {
        $pdo = $this->database('5.0.0', array(1 => $this->stored(self::KEY, 1), 2 => $this->stored(self::KEY, 2)),
            array('mfa_users' => '2', 'unconfirmed' => '0', 'used_up' => '0', 'admin_unconfirmed' => '0'));
        $items = BackupChecklist::items($pdo, self::KEY);
        $this->assertSame(array('MFA key', 'Recovery codes', 'Private storage', 'Version'), array_column($items, 'title'));
        $this->assertSame(array('done', 'done', 'note', 'note'), array_column($items, 'state'));
        $this->assertStringContainsString('<bdi dir="ltr">5.0.0</bdi>', $items[3]['text']);
        // The version is the database's, which the backup records, even before an upgrade has run
        $older = BackupChecklist::items($this->database('4.27.0', array(), array('mfa_users' => '0', 'unconfirmed' => '0', 'used_up' => '0', 'admin_unconfirmed' => '0')), self::KEY);
        $this->assertStringContainsString('This installation is on version <bdi dir="ltr">4.27.0</bdi>.', $older[count($older) - 1]['text']);

        $raw = BackupChecklist::items($this->database('5.0.0', array(1 => $this->stored('', 1)),
            array('mfa_users' => '1', 'unconfirmed' => '1', 'used_up' => '0', 'admin_unconfirmed' => '1')), '');
        $this->assertSame(array('warning', 'warning', 'note', 'note'), array_column($raw, 'state'));
    }

    // With the key's columns, the saved credentials are counted by CredentialCleanup, and a plain one with a key set makes
    // the MFA key a warning
    public function testTheItemsCountTheSavedCredentials()
    {
        $pdo = new RecordingPdo(array(
            'SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
            'INFORMATION_SCHEMA.COLUMNS' => array(array(
                array('settings', 'current_key_fingerprint', 'varchar', 'utf8mb4_bin'),
                array('settings', 'key_history', 'text', 'utf8mb4_bin'),
                array('settings', 'smtp_password', 'text', 'utf8mb4_bin'),
                array('users', 'two_factor_secret', 'varchar', 'utf8mb4_bin'))),
            'SELECT id, `smtp_password` AS stored' => array(array(array('id' => 1, 'stored' => 'a plain password', 'name' => ''))),
            'SELECT id, username, two_factor_secret' => array(array(array('id' => 1, 'username' => 'admin', 'two_factor_secret' => $this->stored(self::KEY, 1)))),
            'SELECT id, two_factor_secret' => array(array(array('id' => 1, 'two_factor_secret' => $this->stored(self::KEY, 1)))),
            'AS admin_unconfirmed' => array(array(array('mfa_users' => '1', 'unconfirmed' => '0', 'used_up' => '0', 'admin_unconfirmed' => '0')))));
        $items = BackupChecklist::items($pdo, self::KEY);
        $this->assertSame(array('warning', 'done', 'note', 'note'), array_column($items, 'state'));
        $this->assertStringContainsString('Saved credentials now: 1 not encrypted.', $items[0]['text']);
    }

    // No key, no one with MFA, and an encrypted saved credential: KeyState::status() finds the key missing, so the MFA key
    // item warns to put it back, and private storage doesn't say the backups hold the credentials unencrypted
    public function testTheItemsFindTheMissingKeyFromTheSavedCredentials()
    {
        $sealed = \DomainMOD\SecretBox::seal('a password', 'settings.smtp_password', self::KEY);
        $pdo = new RecordingPdo(array(
            'SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
            'INFORMATION_SCHEMA.COLUMNS' => array(array(
                array('settings', 'current_key_fingerprint', 'varchar', 'utf8mb4_bin'),
                array('settings', 'key_history', 'text', 'utf8mb4_bin'),
                array('settings', 'smtp_password', 'text', 'utf8mb4_bin'),
                array('users', 'two_factor_secret', 'varchar', 'utf8mb4_bin'))),
            'BINARY LEFT(`smtp_password`' => array(array(array('1' => 1))),
            'SELECT id, `smtp_password` AS stored' => array(array(array('id' => 1, 'stored' => $sealed, 'name' => ''))),
            'AS admin_unconfirmed' => array(array(array('mfa_users' => '0', 'unconfirmed' => '0', 'used_up' => '0', 'admin_unconfirmed' => '0')))));
        $items = BackupChecklist::items($pdo, '');
        $this->assertSame(array('warning', 'note', 'note', 'note'), array_column($items, 'state'));
        $this->assertStringStartsWith('Not set, but saved values are encrypted. Put the original key back.', $items[0]['text']);
        $this->assertStringNotContainsString('shows how to set one', $items[0]['text']);
        $this->assertSame('Backups hold all of your data, so keep them somewhere private.', $items[2]['text']);

        // A key state check that fails (a schema that couldn't be read) is never shown as "No key yet"
        \DomainMOD\KeyState::forget();
        $failed = BackupChecklist::items(new RecordingPdo(array(
            'SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
            'INFORMATION_SCHEMA.COLUMNS' => new \PDOException('gone'),
            'AS admin_unconfirmed' => array(array(array('mfa_users' => '0', 'unconfirmed' => '0', 'used_up' => '0', 'admin_unconfirmed' => '0'))))), '');
        $this->assertSame('unknown', $failed[0]['state']);
    }

    // A query that fails shows that item as couldn't be checked, and the others still show
    public function testAFailedCheckIsNeverShownAsDone()
    {
        $codes_fail = BackupChecklist::items($this->database('5.0.0', array(), new \PDOException('gone')), self::KEY);
        $this->assertSame(array('done', 'unknown', 'note', 'note'), array_column($codes_fail, 'state'));

        $counts_fail = BackupChecklist::items($this->database('5.0.0', new \PDOException('gone'),
            array('mfa_users' => '0', 'unconfirmed' => '0', 'used_up' => '0', 'admin_unconfirmed' => '0')), self::KEY);
        $this->assertSame(array('unknown', 'note', 'note', 'note'), array_column($counts_fail, 'state'));

        $version_fail = BackupChecklist::items($this->database(new \PDOException('gone'), array(), array()), self::KEY);
        $this->assertSame(array('unknown', 'unknown', 'note', 'note'), array_column($version_fail, 'state'));
    }

    // A database from before MFA has only the storage and version items
    // A database version that isn't one at all can't say whether there's MFA, so its items couldn't be checked, and the
    // Version item names no version
    public function testABlankDatabaseVersionCouldntBeChecked()
    {
        $items = BackupChecklist::items($this->database('', array(), array('mfa_users' => '0', 'unconfirmed' => '0', 'used_up' => '0', 'admin_unconfirmed' => '0')), self::KEY);
        $this->assertSame(array('MFA key', 'Recovery codes', 'Private storage', 'Version'), array_column($items, 'title'));
        $this->assertSame(array('unknown', 'unknown', 'note', 'note'), array_column($items, 'state'));
        $this->assertSame('Restore a backup only to an installation on the same version of DomainMOD that made it.', $items[3]['text']);
    }

    public function testADatabaseWithoutMfaLeavesTheMfaItemsOut()
    {
        $items = BackupChecklist::items($this->database('4.26.0', array(), array()), '');
        $this->assertSame(array('Private storage', 'Version'), array_column($items, 'title'));
    }

    // The Getting Started card and circles, each item's state in words for screen readers, and nothing to hide
    public function testTheHtmlUsesTheGettingStartedMarkup()
    {
        $html = BackupChecklist::html(array(
            array('state' => 'done', 'title' => 'MFA key', 'text' => 'Kept <b>safe</b>'),
            array('state' => 'warning', 'title' => 'Recovery codes', 'text' => 'Two'),
            array('state' => 'note', 'title' => 'Version', 'text' => 'Same or newer'),
            array('state' => 'unknown', 'title' => 'Private storage', 'text' => 'Unknown'),
            array('state' => 'bogus', 'title' => 'Odd', 'text' => 'Odd')));
        $this->assertStringContainsString('<div class="card card-outline card-danger domainmod-getting-started domainmod-backup-checklist mb-3">', $html);
        $this->assertStringContainsString('<h2 class="h5">Before You Back Up</h2>', $html);
        $this->assertStringContainsString('<ul class="domainmod-getting-started-steps mb-0">', $html);
        $this->assertStringContainsString('<li class="domainmod-getting-started-step is-done">', $html);
        $this->assertStringContainsString('<span class="domainmod-step-number" aria-hidden="true"><i class="bi bi-check-lg"></i></span>', $html);
        $this->assertStringContainsString('<i class="bi bi-exclamation-lg"></i>', $html);
        $this->assertStringContainsString('<i class="bi bi-info-lg"></i>', $html);
        $this->assertSame(2, substr_count($html, '<i class="bi bi-question-lg"></i>'), 'a state it doesn\'t know is shown as unknown');
        $this->assertStringContainsString('<span class="visually-hidden">Done: MFA key</span>', $html);
        $this->assertStringContainsString('<span class="visually-hidden">To do: Recovery codes</span>', $html);
        $this->assertStringContainsString('<span class="visually-hidden">Note: Version</span>', $html);
        $this->assertStringContainsString('<span class="visually-hidden">Couldn&#039;t check: Private storage</span>', $html);
        $this->assertStringContainsString('<span class="domainmod-getting-started-explanation">Kept <b>safe</b></span>', $html);
        $this->assertStringNotContainsString('Hide this checklist', $html);
        $this->assertSame('', BackupChecklist::html(array()));

        $css = $this->source('css/base.css');
        $this->assertStringContainsString('.domainmod-backup-checklist .domainmod-getting-started-step.is-warning .domainmod-step-number {', $css);
        $this->assertStringContainsString('.domainmod-backup-checklist .domainmod-getting-started-step.is-done .domainmod-getting-started-title {', $css);
    }

    // The page shows the checklist under its introduction, not after a failed restore, and the MFA key's backup lines
    // only there
    public function testThePageShowsTheChecklistOnce()
    {
        $page = $this->source('admin/backup/index.php');
        $this->assertStringContainsString("if (\$restore_finish_for === '' && empty(\$restore_failed)) {\n\n    \$backup_checklist = DomainMOD\\BackupChecklist::html(DomainMOD\\BackupChecklist::items(\$pdo));", $page);
        $intro_end = strpos($page, "</div>\n<?php echo \$backup_checklist; ?>");
        $this->assertNotFalse($intro_end);
        $this->assertLessThan(strpos($page, "formSection(_('Back Up')"), $intro_end);
        $this->assertStringNotContainsString('DomainMOD\\SecretKey::backupLines(DomainMOD', $page);
        $this->assertStringNotContainsString('CredentialCleanup::countLines(', $page);
        $this->assertStringNotContainsString('$mfa_backup_lines', $page);
    }

} //@formatter:on
