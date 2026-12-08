<?php
/**
 * /classes/DomainMOD/KeyState.php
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
 * Which key the installation uses for its saved credentials and MFA secrets, kept in the database (see
 * .data/plans/CREDENTIAL-ENCRYPTION-PLAN.local.md, "Changing the key"): settings.current_key_fingerprint, the full
 * SecretKey::fingerprintOf() of the key in use ('' while none is, or once Stop Encrypting has run), and
 * settings.key_history, a JSON record of every key the installation has used (each one's id, fingerprint, and when it
 * started and stopped being used, never a key). An entry a restored backup brought in is marked as imported, and the
 * key encryption was stopped with is marked as stopped.
 *
 * Every transaction that writes the settings row or any credential, or changes a registrar's API, takes the settings
 * row lock (lock()) first, before any account, registrar, user, or other row, and after the Change History action's
 * start and any named lock the page takes. mode() then says what a write may do: seal with the key that's recorded as
 * current, store plain values (an install that has never had a key, or one in the stopped state), or refuse (the key is
 * missing, the key in use was changed, or a restore's key state hasn't been put back yet).
 *
 * The key state belongs to the installation, not to a backup: a restore saves it in the temp folder before the import
 * (saveForRestore()) and every recovery puts it back (restoreWriteBack()). While it's pending, it governs every decision
 * here, and no key transition is made until it has been written back.
 */
class KeyState
{
    // The two settings columns this feature adds
    const SETTINGS_COLUMNS = array('current_key_fingerprint', 'key_history');
    // The column types a sealed value fits in
    const WIDE_TYPES = array('text', 'mediumtext', 'longtext');

    // The schema facts, read once per request (see schema())
    protected static $schema = null;

    public static function forget()
    {
        self::$schema = null;
    }

    /*
     * The schema facts, from the table catalogue: whether the two settings columns are there ('ready'), and each
     * credential column's type and collation ('types', table.column => array(type, collation)). A failed read counts as
     * not ready, with no columns, for the pages that show the state, and isn't kept, so the next look reads again. It
     * keeps the error ('error'), which checkedSchema() throws, so no write, column change, or restore step is decided
     * without the columns.
     */
    public static function schema($pdo)
    {
        if (self::$schema !== null) return self::$schema;
        $schema = array('ready' => false, 'types' => array(), 'settings' => array());
        try {
            $stmt = $pdo->query("
                SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLLATION_NAME
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME IN ('registrar_accounts', 'ssl_accounts', 'dw_servers', 'settings', 'users', 'sso_providers',
                                     'notification_channels', 'for_sale_publish')");
            while (is_array($row = $stmt->fetch(\PDO::FETCH_NUM))) {
                list($table, $column, $type, $collation) = $row;
                if ($table === 'settings' && in_array($column, self::SETTINGS_COLUMNS, true)) $schema['settings'][$column] = true;
                if (in_array($column, SecretBox::COLUMNS[$table] ?? array(), true)) {
                    $schema['types'][$table . '.' . $column] = array(strtolower((string) $type), (string) $collation);
                }
                if ($table === 'users' && $column === 'two_factor_secret') $schema['mfa'] = true;
            }
            $stmt->closeCursor();
            $schema['ready'] = count($schema['settings']) === count(self::SETTINGS_COLUMNS);
        } catch (\Throwable $e) {
            return array('ready' => false, 'types' => array(), 'settings' => array(), 'error' => $e);
        }
        return self::$schema = $schema;
    }

    // Whether the schema facts couldn't be read (see schema()), so a write mustn't be decided from them
    public static function schemaFailed($pdo)
    {
        return isset(self::schema($pdo)['error']);
    }

    // The schema facts for a write, a column change, or a restore step: a read that failed throws its error
    protected static function checkedSchema($pdo)
    {
        $schema = self::schema($pdo);
        if (isset($schema['error'])) throw $schema['error'];
        return $schema;
    }

    // Whether the settings columns are there (the database update, or a restore's recovery, has added them)
    public static function isReady($pdo)
    {
        return self::schema($pdo)['ready'];
    }

    // Whether a credential column exists
    public static function hasColumn($pdo, $table, $column)
    {
        return isset(self::schema($pdo)['types'][$table . '.' . $column]);
    }

    // Whether a credential column can hold a sealed value (TEXT, or dw_servers.hash's LONGTEXT)
    public static function isWide($pdo, $table, $column)
    {
        $type = self::schema($pdo)['types'][$table . '.' . $column] ?? null;
        return $type !== null && in_array($type[0], self::WIDE_TYPES, true);
    }

    // Whether a stored value fits its column: TEXT holds 65,535 bytes, and LONGTEXT (dw_servers.hash) far more
    public static function fits($pdo, $table, $column, $stored)
    {
        return self::fitsBytes($pdo, $table, $column, strlen((string) $stored));
    }

    // Whether a value of $bytes bytes fits its column (see fits())
    public static function fitsBytes($pdo, $table, $column, $bytes)
    {
        $type = self::schema($pdo)['types'][$table . '.' . $column] ?? null;
        return $type !== null && ($type[0] !== 'text' || (int) $bytes <= 65535);
    }

    // The credential columns that exist but can't hold a sealed value yet, as table.column names
    public static function narrowColumns($pdo)
    {
        $narrow = array();
        foreach (self::schema($pdo)['types'] as $name => $type) {
            if (!in_array($type[0], self::WIDE_TYPES, true)) $narrow[] = $name;
        }
        return $narrow;
    }

    // Whether every credential column that exists can hold a sealed value
    public static function allWide($pdo)
    {
        return self::schema($pdo)['types'] !== array() && self::narrowColumns($pdo) === array();
    }

    /*
     * The database update's column changes, each made only when it isn't done yet, since DDL commits on its own and a
     * run that stopped part-way must be able to run again: every credential column becomes TEXT (dw_servers.hash stays
     * LONGTEXT) with the utf8mb4_bin collation, so comparisons on them are exact, and settings gets current_key_fingerprint
     * and key_history. Shared by the update, a restore's recovery (an older backup's settings), and Encrypt Saved
     * Credentials (a restore that stopped part-way, leaving an older table beside newer settings). A table that isn't
     * there is skipped.
     */
    public static function upgradeSchema($pdo)
    {
        self::forget();
        $schema = self::checkedSchema($pdo);
        foreach (SecretBox::COLUMNS as $table => $columns) {
            $changes = array();
            foreach ($columns as $column) {
                $type = $schema['types'][$table . '.' . $column] ?? null;
                if ($type === null) continue;
                $target = ($table === 'dw_servers' && $column === 'hash') ? 'longtext' : 'text';
                if ($type[0] === $target && $type[1] === 'utf8mb4_bin') continue;
                $changes[] = "MODIFY `" . $column . "` " . strtoupper($target) . " CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL";
            }
            if ($changes) $pdo->query("ALTER TABLE `" . $table . "` " . implode(', ', $changes));
        }

        $has_settings = (int) $pdo->query("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'settings'")->fetchColumn() > 0;
        if ($has_settings) {
            if (empty($schema['settings']['current_key_fingerprint'])) {
                $pdo->query("ALTER TABLE `settings` ADD `current_key_fingerprint` VARCHAR(64) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT ''");
            }
            if (empty($schema['settings']['key_history'])) {
                $pdo->query("ALTER TABLE `settings` ADD `key_history` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL");
            }
        }
        self::forget();
    }

    // An empty history
    public static function emptyHistory()
    {
        return array('keys' => array(), 'restore_id' => '');
    }

    // The history from its stored JSON (an empty or unreadable one is empty)
    public static function decodeHistory($json)
    {
        $history = json_decode((string) $json, true);
        if (!is_array($history)) return self::emptyHistory();
        $keys = array();
        foreach ((array) ($history['keys'] ?? array()) as $entry) {
            if (!is_array($entry) || !is_string($entry['fp'] ?? null) || !preg_match('/^[0-9a-f]{64}$/D', $entry['fp'])) continue;
            $keys[] = array('id' => substr($entry['fp'], 0, SecretKey::ID_LENGTH), 'fp' => $entry['fp'],
                'from' => (string) ($entry['from'] ?? ''), 'to' => (string) ($entry['to'] ?? ''),
                'imported' => ($entry['imported'] ?? false) === true, 'stopped' => ($entry['stopped'] ?? false) === true);
        }
        $restore_id = (string) ($history['restore_id'] ?? '');
        return array('keys' => $keys, 'restore_id' => preg_match('/^[0-9a-f]{32}$/D', $restore_id) ? $restore_id : '');
    }

    public static function encodeHistory(array $history)
    {
        return json_encode(array('keys' => array_values($history['keys']), 'restore_id' => (string) $history['restore_id']));
    }

    // The history's entry for a fingerprint, or null
    public static function entry(array $history, $fingerprint)
    {
        foreach ($history['keys'] as $entry) {
            if (hash_equals($entry['fp'], (string) $fingerprint)) return $entry;
        }
        return null;
    }

    // Whether the installation itself has used a key (an entry that isn't imported)
    public static function hasUsed(array $history, $fingerprint)
    {
        $entry = self::entry($history, $fingerprint);
        return $entry !== null && !$entry['imported'];
    }

    // The fingerprint of the key encryption was stopped with, or ''
    public static function stoppedFingerprint(array $history)
    {
        foreach ($history['keys'] as $entry) {
            if ($entry['stopped']) return $entry['fp'];
        }
        return '';
    }

    protected static function now()
    {
        return gmdate('Y-m-d H:i:s');
    }

    /*
     * The history with a key recorded as used: added when it isn't there, or an imported entry turned into a used one.
     * With $current, it's the key in use from now on (the one before it stops, and every stopped mark is cleared).
     */
    public static function withKey(array $history, $fingerprint, $current)
    {
        $now = self::now();
        $found = false;
        foreach ($history['keys'] as $i => $entry) {
            if ($current) $history['keys'][$i]['stopped'] = false;
            if (hash_equals($entry['fp'], $fingerprint)) {
                $found = true;
                $history['keys'][$i]['imported'] = false;
                if ($current) $history['keys'][$i]['to'] = '';
            } elseif ($current && $entry['to'] === '' && !$entry['imported']) {
                $history['keys'][$i]['to'] = $now;
            }
        }
        if (!$found) {
            $history['keys'][] = array('id' => substr($fingerprint, 0, SecretKey::ID_LENGTH), 'fp' => $fingerprint,
                'from' => $now, 'to' => $current ? '' : $now, 'imported' => false, 'stopped' => false);
        }
        return $history;
    }

    /*
     * The settings row's key state, locked for the rest of the transaction (the caller's): array('ready' => whether the
     * settings columns are there, 'row' => whether there's a settings row, 'current', 'history', and 'pending' => true
     * when a restore's saved key state was waiting to be written back, which this transaction now writes, so no key
     * transition is made in it). Before the database update (not ready), only the row is locked.
     */
    public static function lock($pdo)
    {
        if (!$pdo->inTransaction()) throw new \LogicException('The key state has to be locked inside a transaction');
        // (a write is never decided without the columns, so a failed read of them fails the write, see schema())
        if (!self::checkedSchema($pdo)['ready']) {
            $row = $pdo->query("
                SELECT id
                FROM settings
                ORDER BY id
                LIMIT 1
                FOR UPDATE")->fetchColumn();
            // Read again now the row is locked, since another request (such as writeBack()) may have added the columns
            // after this request's first look
            self::forget();
        }
        if (!self::checkedSchema($pdo)['ready']) {
            // (a restore's saved key state still waiting, such as after a restore whose column changes failed, keeps
            // every save refused until it's written back, see mode())
            return array('ready' => false, 'row' => $row !== false, 'id' => (int) $row, 'current' => '',
                'history' => self::emptyHistory(), 'pending' => self::readSaved() !== null);
        }

        $row = $pdo->query("
            SELECT id, current_key_fingerprint, key_history
            FROM settings
            ORDER BY id
            LIMIT 1
            FOR UPDATE")->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return array('ready' => true, 'row' => false, 'id' => 0, 'current' => '', 'history' => self::emptyHistory(),
                'pending' => false);
        }

        $state = array('ready' => true, 'row' => true, 'id' => (int) $row['id'],
            'current' => (string) $row['current_key_fingerprint'], 'history' => self::decodeHistory($row['key_history']),
            'pending' => false);

        // A restore's saved key state, reread now this transaction holds the lock. One that's there but can't be read
        // keeps the state pending (see mode()), and nothing is written back until it can be.
        $saved = self::readSaved();
        if ($saved !== null && !empty($saved['unreadable'])) {
            $state['pending'] = true;
            $state['saved_unreadable'] = true;
        } elseif ($saved !== null) {
            if ($saved['restore_id'] !== '' && $saved['restore_id'] === $state['history']['restore_id']) {
                // Already written back by an earlier transaction that committed: only the file is left
                @unlink(self::savedPath());
            } else {
                $state = self::merged($state, $saved);
                self::write($pdo, $state);
                $state['pending'] = true;
            }
        }
        return $state;
    }

    // Writes the state's current key and history to its settings row
    public static function write($pdo, array $state)
    {
        $stmt = $pdo->prepare("
            UPDATE settings
            SET current_key_fingerprint = :current,
                key_history = :history
            WHERE id = :id");
        $stmt->bindValue('current', (string) $state['current'], \PDO::PARAM_STR);
        $stmt->bindValue('history', self::encodeHistory($state['history']), \PDO::PARAM_STR);
        $stmt->bindValue('id', (int) $state['id'], \PDO::PARAM_INT);
        $stmt->execute();
    }

    /*
     * Whether any stored credential is encrypted (starts with the prefix), and, once every credential column can hold a
     * sealed value, any MFA secret in either format (MFA secrets are encrypted from 4.27.0 on, without those columns, so
     * before then they don't count). Columns that aren't there are skipped.
     */
    public static function anyEncrypted($pdo)
    {
        // (a schema that couldn't be read throws, so its hidden columns never count as holding nothing encrypted)
        self::checkedSchema($pdo);
        foreach (SecretBox::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                if (!self::hasColumn($pdo, $table, $column)) continue;
                $found = $pdo->query("
                    SELECT 1
                    FROM `" . $table . "`
                    WHERE BINARY LEFT(`" . $column . "`, " . strlen(SecretBox::PREFIX) . ") = '" . SecretBox::PREFIX . "'
                    LIMIT 1")->fetchColumn();
                if ($found !== false) return true;
            }
        }
        if (self::allWide($pdo) && !empty(self::schema($pdo)['mfa'])) {
            $found = $pdo->query("
                SELECT 1
                FROM users
                WHERE BINARY LEFT(two_factor_secret, " . strlen(TwoFactor::ENCRYPTED_PREFIX) . ") = '" . TwoFactor::ENCRYPTED_PREFIX . "'
                   OR BINARY LEFT(two_factor_secret, " . strlen(SecretBox::PREFIX) . ") = '" . SecretBox::PREFIX . "'
                LIMIT 1")->fetchColumn();
            if ($found !== false) return true;
        }
        return false;
    }

    /*
     * What a write may do with the locked $state (see lock()), as array('mode' => 'seal', 'plain', or 'refuse', 'key' =>
     * the key to seal with, 'reason' => why a write is refused: 'missing', 'changed', 'pending', or 'no_settings').
     * With $record, a configured key the installation has never used is recorded as current, in the caller's
     * transaction (and the configured previous key as used), and $state is updated to match.
     *
     *   - A configured key that's the recorded current one seals.
     *   - The key encryption was stopped with, while no key is current, stores plain values (the stopped state).
     *   - A configured key the installation has never used is recorded, then seals.
     *   - Any other configured key (one it used before, such as a stale process's old key) is refused.
     *   - No key: refused once a current key is recorded or any stored value is encrypted, otherwise plain.
     *
     * Before the database update (no settings columns), nothing can be sealed, so values are stored plain unless
     * something is already encrypted (a restore that stopped part-way), which is refused, so an envelope is never
     * replaced by a plain value.
     */
    public static function mode($pdo, array &$state, $record = true)
    {
        if (!$state['ready']) {
            if (!empty($state['pending'])) return array('mode' => 'refuse', 'key' => '', 'reason' => 'pending');
            return self::anyEncrypted($pdo) ? array('mode' => 'refuse', 'key' => '', 'reason' => 'missing')
                : array('mode' => 'plain', 'key' => '', 'reason' => '');
        }
        if (!$state['row']) return array('mode' => 'refuse', 'key' => '', 'reason' => 'no_settings');
        // A restore's saved key state that can't be read yet: the restored row's state isn't the installation's
        if (!empty($state['saved_unreadable'])) return array('mode' => 'refuse', 'key' => '', 'reason' => 'pending');

        $key = SecretKey::configured();
        if (SecretKey::isSet($key)) {
            $fingerprint = SecretKey::fingerprintOf($key);
            if ($state['current'] !== '' && hash_equals($state['current'], $fingerprint)) {
                return array('mode' => 'seal', 'key' => $key, 'reason' => '');
            }
            if ($state['current'] === '' && hash_equals(self::stoppedFingerprint($state['history']), $fingerprint)) {
                return array('mode' => 'plain', 'key' => '', 'reason' => '');
            }
            if (!self::hasUsed($state['history'], $fingerprint)) {
                if (!$record || $state['pending']) return array('mode' => 'refuse', 'key' => '', 'reason' => 'pending');
                self::recordCurrent($pdo, $state, $fingerprint);
                return array('mode' => 'seal', 'key' => $key, 'reason' => '');
            }
            return array('mode' => 'refuse', 'key' => '', 'reason' => 'changed');
        }

        if ($state['current'] !== '' || self::anyEncrypted($pdo)) return array('mode' => 'refuse', 'key' => '', 'reason' => 'missing');
        return array('mode' => 'plain', 'key' => '', 'reason' => '');
    }

    // Records a key as current, and the configured previous key as used, in $state and its row
    public static function recordCurrent($pdo, array &$state, $fingerprint)
    {
        self::recordCurrentIn($state, $fingerprint);
        self::write($pdo, $state);
    }

    // recordCurrent() in $state only, for the installer, which writes the settings row itself
    public static function recordCurrentIn(array &$state, $fingerprint)
    {
        $previous = SecretBox::previousKey();
        if (SecretKey::isSet($previous)) {
            $previous_fp = SecretKey::fingerprintOf($previous);
            if (!hash_equals($previous_fp, $fingerprint)) $state['history'] = self::withKey($state['history'], $previous_fp, false);
        }
        $state['history'] = self::withKey($state['history'], $fingerprint, true);
        $state['current'] = $fingerprint;
    }

    /*
     * A writer for the caller's transaction: takes the settings row lock, decides the mode, and records a new key when
     * there's one (see mode()). Taken before any account, registrar, user, or other row is locked.
     */
    public static function writer($pdo)
    {
        $state = self::lock($pdo);
        $mode = self::mode($pdo, $state);
        return new CredentialWriter($pdo, $mode['mode'], $mode['key'], $mode['reason'], $state);
    }

    /*
     * The key state as it stands now, unlocked and unchanged (a saved restore state, when there is one, governs it), for
     * the pages that show it
     */
    public static function peek($pdo)
    {
        if (!self::isReady($pdo)) {
            // (a saved restore state keeps saves refused before the update too, see lock())
            $saved = self::readSaved();
            return array('ready' => false, 'row' => true, 'id' => 0, 'current' => '', 'history' => self::emptyHistory(),
                'pending' => $saved !== null, 'saved_unreadable' => $saved !== null && !empty($saved['unreadable']));
        }
        $row = $pdo->query("
            SELECT id, current_key_fingerprint, key_history
            FROM settings
            ORDER BY id
            LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) return array('ready' => true, 'row' => false, 'id' => 0, 'current' => '', 'history' => self::emptyHistory(), 'pending' => false);
        $state = array('ready' => true, 'row' => true, 'id' => (int) $row['id'], 'current' => (string) $row['current_key_fingerprint'],
            'history' => self::decodeHistory($row['key_history']), 'pending' => false);
        $saved = self::readSaved();
        if ($saved !== null && !empty($saved['unreadable'])) {
            $state['pending'] = true;
            $state['saved_unreadable'] = true;
        } elseif ($saved !== null && $saved['restore_id'] !== $state['history']['restore_id']) {
            $state = self::merged($state, $saved);
            $state['pending'] = true;
        }
        return $state;
    }

    /*
     * Settles the key state in a transaction of its own: a saved restore state is written back, and a configured key
     * the installation has never used is recorded as current. Run by the MFA Key page and the System Cleanup task. A
     * failure is logged and changes nothing.
     */
    public static function settle($pdo)
    {
        self::writeBack($pdo);
        if (!self::isReady($pdo)) return;
        try {
            $pdo->beginTransaction();
            $state = self::lock($pdo);
            if ($state['row'] && !$state['pending']) self::mode($pdo, $state);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log("DomainMOD: the encryption key's state couldn't be settled: " . $e->getMessage());
        }
    }

    /*
     * Writes a restore's saved key state back in a transaction of its own, when one is waiting (see lock()), so an action
     * that then refuses and rolls back its own transaction doesn't undo it. Before the update, with no restore running
     * (such as one that stopped before its flag was written), the settings columns are added first, as a restore's
     * recovery does, so the saved state can be put back instead of refusing every save. A failure is logged and changes
     * nothing.
     */
    public static function writeBack($pdo)
    {
        if ($pdo->inTransaction() || self::readSaved() === null) return;
        try {
            if (!self::checkedSchema($pdo)['ready']) {
                if (!function_exists('domainmod_restore_flag_exists') || domainmod_restore_flag_exists()) return;
                self::upgradeSchema($pdo);
                if (!self::checkedSchema($pdo)['ready']) return;
            }
            $pdo->beginTransaction();
            self::lock($pdo);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log("DomainMOD: the encryption key's state couldn't be put back after a restore: " . $e->getMessage());
        }
    }

    // Whether the installation is in the stopped state: no key current, and the configured key is the stopped one
    public static function isStopped(array $state, $key = null)
    {
        $key = $key ?? SecretKey::configured();
        return $state['ready'] && $state['current'] === '' && SecretKey::isSet($key)
            && hash_equals(self::stoppedFingerprint($state['history']), SecretKey::fingerprintOf($key));
    }

    /*
     * The key's state for the notices and the MFA Key page: 'none' (no key, nothing recorded or encrypted: "No key
     * yet"), 'missing' (no key, but a current key is recorded or something is encrypted), 'stopped' (see isStopped()),
     * 'changed' (a key is set, but another one is recorded as current: a stale process, or a key that needs Use This
     * Key Again), 'pending' (a restore's saved key state can't be read, or is waiting before the update, so saves are refused),
     * or 'set'. A schema that couldn't be read throws its error (see checkedSchema()), since the columns it hides could
     * hold encrypted values, so a failed check never reads as "No key yet".
     */
    public static function status($pdo, ?array $state = null)
    {
        self::checkedSchema($pdo);
        $state = $state ?? self::peek($pdo);
        if (!empty($state['saved_unreadable']) || (!$state['ready'] && !empty($state['pending']))) return 'pending';
        $key = SecretKey::configured();
        if (!SecretKey::isSet($key)) {
            if ($state['ready'] && $state['current'] !== '') return 'missing';
            return self::anyEncrypted($pdo) || SecretKey::encryptedSecretsExist($pdo) ? 'missing' : 'none';
        }
        if (self::isStopped($state, $key)) return 'stopped';
        // A key the installation has never used is recorded as current by the next save or Cleanup run (see mode()), so
        // only one it used before counts as changed
        $fingerprint = SecretKey::fingerprintOf($key);
        if ($state['ready'] && !hash_equals($state['current'], $fingerprint) && self::hasUsed($state['history'], $fingerprint)) {
            return 'changed';
        }
        return 'set';
    }

    /*
     * A restore's saved key state, merged into the restored row's: its current key and stopped marks replace the
     * restored ones, and its history is merged with the restored history, whose own entries are marked as imported
     */
    public static function merged(array $state, array $saved)
    {
        $history = array('keys' => array(), 'restore_id' => $saved['restore_id']);
        foreach ($saved['history']['keys'] as $entry) $history['keys'][] = $entry;
        foreach ($state['history']['keys'] as $entry) {
            if (self::entry($history, $entry['fp']) !== null) continue;
            $entry['imported'] = true;
            $entry['stopped'] = false;
            $history['keys'][] = $entry;
        }
        $state['current'] = (string) $saved['current'];
        $state['history'] = $history;
        return $state;
    }

    // Where a restore keeps the installation's key state (a PHP file that exits before its JSON)
    public static function savedPath()
    {
        return domainmod_restore_path('keys');
    }

    /*
     * The saved key state, or null when there's none. One that's there but can't be read or isn't valid comes back
     * marked 'unreadable', with nothing else in it, so it's never mistaken for no saved state.
     */
    public static function readSaved()
    {
        if (!function_exists('domainmod_restore_path') || !defined('DIR_TEMP')) return null;
        clearstatcache();
        $path = self::savedPath();
        if (!file_exists($path) && !is_link($path)) return null;
        $unreadable = array('unreadable' => true, 'restore_id' => '', 'current' => '', 'history' => self::emptyHistory());
        $contents = is_file($path) ? @file_get_contents($path) : false;
        if (!is_string($contents) || strncmp($contents, RestoreRecovery::GUARD, strlen(RestoreRecovery::GUARD)) !== 0) return $unreadable;
        $record = json_decode(substr($contents, strlen(RestoreRecovery::GUARD)), true);
        if (!is_array($record) || !preg_match('/^[0-9a-f]{32}$/D', (string) ($record['restore_id'] ?? ''))
            || !is_string($record['current'] ?? null) || !preg_match('/^(|[0-9a-f]{64})$/D', $record['current'])
            || !is_array($record['history']['keys'] ?? null)) return $unreadable;
        $history = self::decodeHistory(json_encode($record['history'] ?? array()));
        // (an entry decodeHistory() would drop, such as a damaged fingerprint, makes the whole record unreadable)
        if (count($history['keys']) !== count($record['history']['keys'])) return $unreadable;
        $current = (string) ($record['current'] ?? '');
        return array('restore_id' => (string) $record['restore_id'], 'current' => preg_match('/^[0-9a-f]{64}$/D', $current) ? $current : '',
            'history' => $history);
    }

    /*
     * Saves the installation's own key state before a restore's import, under the restore's id: the pending state when
     * one is still waiting (a replacement restore), otherwise the database's, so a saved file that was already written
     * back is never used again. Returns false when it can't be saved, or when a saved file is there but can't be read,
     * and then the restore doesn't start. A database without the settings columns saves the configured key as current
     * (or no key), and one without a settings row has nothing to save, which counts as saved.
     */
    public static function saveForRestore($pdo, $restore_id)
    {
        try {
            $saved = self::readSaved();
            if ($saved !== null && !empty($saved['unreadable'])) return false;
            // (a schema that can't be read is caught below, so the restore doesn't start)
            $ready = self::checkedSchema($pdo)['ready'];
            if ($ready) {
                // (peek() merges the saved state only while it hasn't been written back)
                $state = self::peek($pdo);
                if ($state['row']) $saved = array('current' => $state['current'], 'history' => $state['history']);
            }
            // Before the update (no settings columns), the installation's key state is the configured key, which MFA
            // secrets are sealed with then, or none, so a restored backup's state (such as a stopped mark) can't replace it
            if ($saved === null && !$ready) {
                $saved = array('current' => '', 'history' => self::emptyHistory());
                // (with the configured previous key recorded as used, as recordCurrent() does)
                if (SecretKey::isSet()) self::recordCurrentIn($saved, SecretKey::fingerprintOf(SecretKey::configured()));
            }
            if ($saved === null) return true;
            $history = $saved['history'];
            $history['keys'] = array_values(array_filter($history['keys'], function ($entry) { return !$entry['imported']; }));
            $record = array('restore_id' => (string) $restore_id, 'current' => (string) $saved['current'],
                'history' => array('keys' => $history['keys'], 'restore_id' => ''));
            // (written and synced before it's renamed into place, as the restore's other files are)
            return RestoreRecovery::writeKeyState($record);
        } catch (\Throwable $e) {
            error_log("DomainMOD: the encryption key's state couldn't be saved before a restore: " . $e->getMessage());
            return false;
        }
    }

    /*
     * Puts the saved key state back after a restore (every recovery, confirmed or not, before the flag is cleared), as
     * the restore's notices. A restored settings table without the columns gets them first (upgradeSchema()). With no
     * settings row, or a write that fails, the saved state is kept for the next restore or recovery, and the notices say
     * so: it never fails the restore. The notices also say when the backup's own recorded key differs from the
     * installation's.
     */
    public static function restoreWriteBack($pdo)
    {
        $saved = self::readSaved();
        if ($saved === null) return array();
        $notices = array();
        try {
            self::forget();
            if (!self::checkedSchema($pdo)['ready']) self::upgradeSchema($pdo);
            // (with the settings columns there, a saved state that can't be read keeps every save refused, see mode())
            if (!empty($saved['unreadable'])) {
                error_log("DomainMOD: the encryption key's state saved before a restore can't be read: " . self::savedPath());
                return array(_("The installation's encryption key settings, saved in the temp folder before the restore, can't be read, so they haven't been put back, and credentials can't be saved until they are. Make sure the web server can read the temp folder's restore.keys.php file. They're put back as soon as it can, such as when Administration -> MFA Key is opened."));
            }
            $row = $pdo->query("
                SELECT current_key_fingerprint
                FROM settings
                ORDER BY id
                LIMIT 1")->fetchColumn();
            if ($row === false) {
                return array(_("The installation's encryption key settings couldn't be put back yet, since the restored database has no settings. They're kept, and will be put back by the next restore or Finish Restore."));
            }
            $backup_current = (string) $row;
            $pdo->beginTransaction();
            self::lock($pdo);
            $pdo->commit();
            @unlink(self::savedPath());
            if ($backup_current !== '' && !hash_equals($backup_current, (string) $saved['current'])) {
                $notices[] = sprintf(_('The backup recorded a different key (key ID %s) from the one this installation uses, so this installation kept its own.'),
                    substr($backup_current, 0, SecretKey::ID_LENGTH));
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log("DomainMOD: the encryption key's state couldn't be put back after a restore: " . $e->getMessage());
            $notices[] = _("The installation's encryption key settings couldn't be put back yet. They're kept, and will be put back by the next restore or Finish Restore.");
        }
        return $notices;
    }

} //@formatter:on
