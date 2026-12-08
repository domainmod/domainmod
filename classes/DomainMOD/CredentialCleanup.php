<?php
/**
 * /classes/DomainMOD/CredentialCleanup.php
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
 * The key's work on stored values (see .data/plans/CREDENTIAL-ENCRYPTION-PLAN.local.md): Encrypt Saved Credentials and
 * the daily System Cleanup step (encrypt()), Stop Encrypting (stop()), Use This Key Again (useAgain()), and the counts
 * the MFA Key page, Backup & Restore, and the restore results show (counts(), and countRow() for a backup's rows).
 *
 * Each is a storage-only rewrite: a value is written back only if it's still the value that was read (WHERE id = ...
 * AND BINARY column = the value read), so one replaced or removed meanwhile is never brought back, and nothing is
 * captured or compared in the Change History. Each Cleanup action records one administrator-only event on the system
 * item, with no value beyond how many values it rewrote.
 */
class CredentialCleanup
{
    // The events (see ChangeHistory::EVENT_FIELDS)
    const EVENT_ENCRYPTED = 'credentials_encrypted';
    const EVENT_USED_AGAIN = 'key_used_again';
    const EVENT_STOPPED = 'encryption_stopped';

    /*
     * Every stored credential that isn't empty, as rows of array('table', 'column', 'id', 'stored', 'kind' => the
     * Account ID's kind from its registrar's API, or null, 'name' => the row's name for a list), from the columns that
     * exist. LENGTH() rather than <> '', since utf8mb4_bin ignores trailing spaces, so a value of only spaces counts too.
     */
    public static function storedCredentials(\PDO $pdo)
    {
        $values = array();
        foreach (SecretBox::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                if (!KeyState::hasColumn($pdo, $table, $column)) continue;
                if ($table === 'registrar_accounts' && $column === 'account_id') {
                    $rows = $pdo->query("
                        SELECT ra.id, ra.account_id AS stored, ra.username AS name, COALESCE(apir.name, '') AS api_name
                        FROM registrar_accounts AS ra
                        LEFT JOIN registrars AS r ON r.id = ra.registrar_id
                        LEFT JOIN api_registrars AS apir ON apir.id = r.api_registrar_id
                        WHERE LENGTH(ra.account_id) > 0
                        ORDER BY ra.id")->fetchAll(\PDO::FETCH_ASSOC);
                } else {
                    $name = $table === 'settings' ? "''" : (in_array($table, array('dw_servers', 'sso_providers', 'notification_channels'), true) ? '`name`' : 'username');
                    $rows = $pdo->query("
                        SELECT id, `" . $column . "` AS stored, " . $name . " AS name
                        FROM `" . $table . "`
                        WHERE LENGTH(`" . $column . "`) > 0
                        ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
                }
                foreach ($rows as $row) {
                    $values[] = array('table' => $table, 'column' => $column, 'id' => (int) $row['id'], 'stored' => (string) $row['stored'],
                        'kind' => isset($row['api_name']) ? SecretBox::accountIdKind(Api::isSecretAccountIdApi($row['api_name'])) : null,
                        'name' => (string) $row['name']);
                }
            }
        }
        return $values;
    }

    // Every user's stored MFA secret that isn't empty, as rows of array('id', 'stored', 'name')
    public static function storedSecrets(\PDO $pdo)
    {
        if (empty(KeyState::schema($pdo)['mfa'])) return array();
        return array_map(function ($row) {
            return array('id' => (int) $row['id'], 'stored' => (string) $row['two_factor_secret'], 'name' => (string) $row['username']);
        }, $pdo->query("
            SELECT id, username, two_factor_secret
            FROM users
            WHERE LENGTH(two_factor_secret) > 0
            ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC));
    }

    // Writes a value back only if it's still the value that was read, and returns whether it was
    protected static function rewrite(\PDO $pdo, $table, $column, $id, $read, $stored)
    {
        $stmt = $pdo->prepare("
            UPDATE `" . $table . "`
            SET `" . $column . "` = :stored
            WHERE id = :id
              AND BINARY `" . $column . "` = :value_read");
        $stmt->bindValue('stored', (string) $stored, \PDO::PARAM_STR);
        $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
        $stmt->bindValue('value_read', (string) $read, \PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->rowCount() === 1;
    }

    /*
     * Starts a Cleanup action's transaction: the Change History action first (with $user_id), then the settings lock. A
     * restore's saved key state is written back on its own first (see KeyState::writeBack()), so an action that refuses
     * and rolls back doesn't undo it.
     */
    protected static function begin(\PDO $pdo, $user_id, $action, &$history_op)
    {
        KeyState::writeBack($pdo);
        $pdo->beginTransaction();
        $history_op = $user_id !== null ? (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_ADMIN, (int) $user_id, $action) : null;
        return KeyState::lock($pdo);
    }

    /*
     * Seals every plain value with the key recorded as current, and seals again every value read with the previous
     * key, MFA secrets included (an Account ID with the kind its registrar has under the settings lock, which a
     * registrar API change also takes). With $user_id, it's Encrypt Saved Credentials: a credential column that can't
     * hold a sealed value yet is widened first (the update's own column changes), and the run is recorded. Without it,
     * it's the daily System Cleanup step, which leaves anything it can't do for a later run. Returns array('result' =>
     * 'done', 'not_ready' (before the database update), 'no_key', 'stopped', 'changed' (the configured key isn't the
     * recorded one), 'pending' (a restore's key state hasn't been put back yet), or 'missing', 'count' => how many
     * values were rewritten, and, when it's done, 'unreadable' => how many values it skipped because neither configured
     * key opens them, and 'too_long' => how many it left as they are because their encrypted form wouldn't fit).
     */
    public static function encrypt(\PDO $pdo, $user_id = null)
    {
        KeyState::forget();
        if (!KeyState::isReady($pdo)) return array('result' => 'not_ready', 'count' => 0);
        if ($user_id !== null && !KeyState::allWide($pdo)) KeyState::upgradeSchema($pdo);
        if (!SecretKey::isSet()) return array('result' => 'no_key', 'count' => 0);

        $history_op = null;
        try {
            $state = self::begin($pdo, $user_id, 'credentials_encrypt', $history_op);
            if (KeyState::isStopped($state)) {
                $pdo->rollBack();
                return array('result' => 'stopped', 'count' => 0);
            }
            $mode = KeyState::mode($pdo, $state);
            if ($mode['mode'] !== 'seal') {
                $pdo->rollBack();
                return array('result' => $mode['reason'] !== '' ? $mode['reason'] : 'no_key', 'count' => 0);
            }
            $key = $mode['key'];
            $current_id = SecretKey::idOf($key);
            $count = 0;
            $unreadable = 0;
            $too_long = 0;

            foreach (self::storedCredentials($pdo) as $value) {
                if (!KeyState::isWide($pdo, $value['table'], $value['column'])) continue;
                $context = SecretBox::context($value['table'], $value['column'], $value['id'], $value['kind']);
                $opened = SecretBox::open($value['stored'], $context);
                if ($opened->isUnreadable()) $unreadable++;
                if ($opened->isUnreadable() || $opened->isEmpty()) continue;
                if ($opened->role === 'current' && SecretBox::idIn($value['stored']) === $current_id) continue;
                // (one whose sealed form wouldn't fit its column is left as it is, rather than cut short)
                $sealed = SecretBox::seal($opened->value, $context, $key);
                if (!KeyState::fits($pdo, $value['table'], $value['column'], $sealed)) {
                    $too_long++;
                    continue;
                }
                if (self::rewrite($pdo, $value['table'], $value['column'], $value['id'], $value['stored'], $sealed)) $count++;
            }

            $two_factor = new TwoFactor();
            foreach (self::storedSecrets($pdo) as $secret) {
                $raw = $two_factor->decodeSecret($secret['stored'], $secret['id']);
                if ($raw === false) {
                    $unreadable++;
                    continue;
                }
                if (!$two_factor->needsEncrypting($secret['stored'])) continue;
                if (self::rewrite($pdo, 'users', 'two_factor_secret', $secret['id'], $secret['stored'], $two_factor->encodeSecretWith($raw, $secret['id'], $key))) $count++;
            }

            if ($history_op !== null) {
                if ($count > 0) $history_op->event('system', 0, self::EVENT_ENCRYPTED, (string) $count, '', '', '');
                $history_op->finish();
            }
            $pdo->commit();
            return array('result' => 'done', 'count' => $count, 'unreadable' => $unreadable, 'too_long' => $too_long);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /*
     * The database update's part, inside its transaction, after upgradeSchema() (see KeyState): the key history's first
     * entry and the current key's fingerprint, when a key is set and the history is empty (a restore's recovery may
     * already have written one, which is left as it is), with the configured previous key added as used. Then, with the
     * key recorded as current, every non-empty plain credential is sealed (an Account ID with the kind its registrar's
     * API has), and every value that starts with the prefix is left as it is, so running it twice changes nothing. A
     * value that can't be sealed throws, so the update's transaction rolls back and the next run starts again. Returns
     * how many values were sealed.
     */
    public static function upgrade(\PDO $pdo)
    {
        KeyState::forget();
        $state = KeyState::lock($pdo);
        // (a restore's saved key state that can't be read yet leaves the key state alone, see KeyState::mode())
        if (!$state['row'] || !empty($state['saved_unreadable'])) return 0;
        $key = SecretKey::configured();
        if (SecretKey::isSet($key)) {
            $fingerprint = SecretKey::fingerprintOf($key);
            if ($state['history']['keys'] === array() && $state['current'] === '') {
                KeyState::recordCurrent($pdo, $state, $fingerprint);
            } elseif (SecretKey::isSet(SecretBox::previousKey())) {
                $previous_fp = SecretKey::fingerprintOf(SecretBox::previousKey());
                if (!KeyState::hasUsed($state['history'], $previous_fp) && !hash_equals($previous_fp, $fingerprint)) {
                    $state['history'] = KeyState::withKey($state['history'], $previous_fp, false);
                    KeyState::write($pdo, $state);
                }
            }
        }
        if (!SecretKey::isSet($key) || $state['current'] === '' || !hash_equals($state['current'], SecretKey::fingerprintOf($key))) return 0;

        $count = 0;
        foreach (self::storedCredentials($pdo) as $value) {
            if (SecretBox::isSealed($value['stored'])) continue;
            $sealed = SecretBox::seal($value['stored'], SecretBox::context($value['table'], $value['column'], $value['id'], $value['kind']), $key);
            if (!KeyState::fits($pdo, $value['table'], $value['column'], $sealed)) continue;
            if (self::rewrite($pdo, $value['table'], $value['column'], $value['id'], $value['stored'], $sealed)) $count++;
        }
        return $count;
    }

    /*
     * Stop Encrypting: opens every stored value, MFA secrets included, writes it back plain, and clears the recorded
     * key, in one transaction, marking the configured key as the one encryption was stopped with. Only when the
     * configured key is the recorded current one (or, for a repeat run, the key already marked as stopped while none is
     * current), so a worker still holding an older key can't stop encryption out from under the new one. If any value
     * can't be opened, or one can't be stored without encryption unchanged, it changes nothing and lists them. Returns
     * array('result' => 'done', 'no_key', 'changed', 'pending', 'not_ready', 'unreadable', or 'unstorable', 'count',
     * 'items' => the values that can't be opened or stored, as array('table', 'column', 'name')).
     */
    public static function stop(\PDO $pdo, $user_id)
    {
        KeyState::forget();
        if (!KeyState::isReady($pdo)) return array('result' => 'not_ready', 'count' => 0, 'items' => array());
        $key = SecretKey::configured();
        if (!SecretKey::isSet($key)) return array('result' => 'no_key', 'count' => 0, 'items' => array());
        $fingerprint = SecretKey::fingerprintOf($key);

        $history_op = null;
        try {
            $state = self::begin($pdo, $user_id, 'encryption_stop', $history_op);
            if ($state['pending'] || !$state['row']) {
                $pdo->rollBack();
                return array('result' => 'pending', 'count' => 0, 'items' => array());
            }
            // A configured key the installation has never used is recorded first, as any save would (see KeyState::mode())
            KeyState::mode($pdo, $state);
            $allowed = ($state['current'] !== '' && hash_equals($state['current'], $fingerprint))
                || ($state['current'] === '' && hash_equals(KeyState::stoppedFingerprint($state['history']), $fingerprint));
            if (!$allowed) {
                $pdo->rollBack();
                return array('result' => 'changed', 'count' => 0, 'items' => array());
            }

            $writes = array();
            $unreadable = array();
            // A value with characters beyond the connection's utf8 (such as emoji) stays sealed, since it can't be
            // written back without encryption unchanged
            $unstorable = array();
            foreach (self::storedCredentials($pdo) as $value) {
                if (!SecretBox::isSealed($value['stored'])) continue;
                $opened = SecretBox::open($value['stored'], SecretBox::context($value['table'], $value['column'], $value['id'], $value['kind']));
                if ($opened->isUnreadable()) {
                    $unreadable[] = array('table' => $value['table'], 'column' => $value['column'], 'name' => $value['name']);
                    continue;
                }
                // (preg_match() gives false for bytes that aren't UTF-8, which the connection would change too)
                if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $opened->value) !== 0) {
                    $unstorable[] = array('table' => $value['table'], 'column' => $value['column'], 'name' => $value['name']);
                    continue;
                }
                $writes[] = array($value['table'], $value['column'], $value['id'], $value['stored'], $opened->value);
            }
            $two_factor = new TwoFactor();
            foreach (self::storedSecrets($pdo) as $secret) {
                if (!$two_factor->isEncrypted($secret['stored'])) continue;
                $raw = $two_factor->decodeSecret($secret['stored'], $secret['id']);
                if ($raw === false) {
                    $unreadable[] = array('table' => 'users', 'column' => 'two_factor_secret', 'name' => $secret['name']);
                    continue;
                }
                $writes[] = array('users', 'two_factor_secret', $secret['id'], $secret['stored'], $two_factor->encodeSecretWith($raw, $secret['id'], ''));
            }
            if ($unreadable) {
                $pdo->rollBack();
                return array('result' => 'unreadable', 'count' => 0, 'items' => $unreadable);
            }
            if ($unstorable) {
                $pdo->rollBack();
                return array('result' => 'unstorable', 'count' => 0, 'items' => $unstorable);
            }

            $count = 0;
            foreach ($writes as list($table, $column, $id, $read, $plain)) {
                if (self::rewrite($pdo, $table, $column, $id, $read, $plain)) $count++;
            }

            $now = gmdate('Y-m-d H:i:s');
            foreach ($state['history']['keys'] as $i => $entry) {
                $is_this = hash_equals($entry['fp'], $fingerprint);
                $state['history']['keys'][$i]['stopped'] = $is_this;
                if ($is_this && $entry['to'] === '') $state['history']['keys'][$i]['to'] = $now;
            }
            if (KeyState::entry($state['history'], $fingerprint) === null) {
                $state['history'] = KeyState::withKey($state['history'], $fingerprint, false);
                foreach ($state['history']['keys'] as $i => $entry) {
                    if (hash_equals($entry['fp'], $fingerprint)) $state['history']['keys'][$i]['stopped'] = true;
                }
            }
            $state['current'] = '';
            KeyState::write($pdo, $state);

            if ($history_op !== null) {
                $history_op->event('system', 0, self::EVENT_STOPPED, (string) $count, '', '', '');
                $history_op->finish();
            }
            $pdo->commit();
            return array('result' => 'done', 'count' => $count, 'items' => array());
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /*
     * Use This Key Again: records the configured key as current again, when the installation has used it before (an
     * older key, or the one encryption was stopped with), which is never done automatically. Clears the stopped mark.
     * Returns 'done', 'already' (it's current), 'no_key', 'unknown' (the installation never used it, so it's recorded on
     * its own by the next save), 'pending', or 'not_ready'.
     */
    public static function useAgain(\PDO $pdo, $user_id)
    {
        KeyState::forget();
        if (!KeyState::isReady($pdo)) return 'not_ready';
        $key = SecretKey::configured();
        if (!SecretKey::isSet($key)) return 'no_key';
        $fingerprint = SecretKey::fingerprintOf($key);

        $history_op = null;
        try {
            $state = self::begin($pdo, $user_id, 'key_use_again', $history_op);
            if ($state['pending'] || !$state['row']) {
                $pdo->rollBack();
                return 'pending';
            }
            if ($state['current'] !== '' && hash_equals($state['current'], $fingerprint)) {
                $pdo->rollBack();
                return 'already';
            }
            if (!KeyState::hasUsed($state['history'], $fingerprint)) {
                $pdo->rollBack();
                return 'unknown';
            }
            KeyState::recordCurrent($pdo, $state, $fingerprint);
            if ($history_op !== null) {
                $history_op->event('system', 0, self::EVENT_USED_AGAIN, SecretKey::idOf($key), '', '', '');
                $history_op->finish();
            }
            $pdo->commit();
            return 'done';
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    // A value Stop Encrypting couldn't open, named for the page by where it's saved (names are stored HTML-escaped)
    public static function itemLabel(array $item)
    {
        $name = html_entity_decode((string) $item['name'], ENT_QUOTES, 'UTF-8');
        $columns = array('password' => _('Password'), 'account_id' => _('Account ID'), 'api_key' => _('API Key'),
            'api_secret' => _('API Secret'), 'api_token' => _('API Token'), 'hash' => _('Remote Access Key/Hash'),
            'smtp_password' => _('SMTP Password'), 'two_factor_secret' => _('MFA secret'), 'client_secret' => _('Client Secret'),
            'secrets' => _('Credentials'), 'private_key' => _('Private Key'));
        $column = $columns[$item['column']] ?? $item['column'];
        if ($item['table'] === 'registrar_accounts') return sprintf(_('Registrar account %1$s: %2$s'), $name, $column);
        if ($item['table'] === 'ssl_accounts') return sprintf(_('SSL provider account %1$s: %2$s'), $name, $column);
        if ($item['table'] === 'dw_servers') return sprintf(_('Data Warehouse server %1$s: %2$s'), $name, $column);
        if ($item['table'] === 'users') return sprintf(_('User %1$s: %2$s'), $name, $column);
        if ($item['table'] === 'sso_providers') return sprintf(_('Single Sign-On: %s'), $column);
        // TRANSLATORS: %1$s is the channel's name and %2$s what's saved, such as Credentials.
        if ($item['table'] === 'notification_channels') return sprintf(_('Notification channel %1$s: %2$s'), $name, $column);
        // TRANSLATORS: %s is what's saved, such as Password.
        if ($item['table'] === 'for_sale_publish') return sprintf(_('For Sale Publishing: %s'), $column);
        return sprintf(_('System Settings: %s'), $column);
    }

    // An empty set of counts
    public static function emptyCounts()
    {
        return array('plain' => 0, 'current' => 0, 'previous' => 0, 'damaged' => 0, 'unknown' => 0, 'unverified' => array());
    }

    /*
     * Adds one stored value to a set of counts: 'plain', 'current' or 'previous' (the configured key that opens it),
     * 'damaged', 'unverified' by the key id in it (well-formed, but neither configured key opens it), or, for an MFA
     * secret in 4.27.0's format, which has no id, 'unknown'. An Account ID counts as readable when it opens with either
     * kind, since the counts are about which keys a value needs. $table is 'users' for an MFA secret.
     */
    public static function countValue(array &$counts, $table, $column, $id, $stored, $kind = null)
    {
        $stored = (string) $stored;
        if ($stored === '') return;

        if ($table === 'users') {
            $current = SecretKey::configured();
            $previous = SecretBox::previousKey();
            if (strncmp($stored, TwoFactor::RAW_PREFIX, strlen(TwoFactor::RAW_PREFIX)) === 0) {
                $counts[TwoFactor::decodeWithKey($stored, $id, '') === false ? 'damaged' : 'plain']++;
                return;
            }
            if (!SecretKey::isWellFormedEncrypted($stored)) {
                $counts['damaged']++;
                return;
            }
            if (TwoFactor::decodeWithKey($stored, $id, $current) !== false) {
                $counts['current']++;
            } elseif ($previous !== '' && TwoFactor::decodeWithKey($stored, $id, $previous) !== false) {
                $counts['previous']++;
            } elseif (SecretBox::isSealed($stored)) {
                $key_id = SecretBox::idIn($stored, SecretKey::ENCRYPTED_BYTES);
                $counts['unverified'][$key_id] = ($counts['unverified'][$key_id] ?? 0) + 1;
            } else {
                $counts['unknown']++;
            }
            return;
        }

        $value = $column === 'account_id' && $table === 'registrar_accounts'
            ? SecretBox::openAccountIdEitherKind($stored, $id) : SecretBox::open($stored, SecretBox::context($table, $column, $id, $kind));
        $group = SecretBox::group($value);
        if ($group === 'empty') return;
        if ($group === 'unverified') {
            $key_id = SecretBox::idIn($stored);
            $counts['unverified'][$key_id] = ($counts['unverified'][$key_id] ?? 0) + 1;
            return;
        }
        $counts[$group]++;
    }

    // The counts for the database as it is now, credentials and MFA secrets apart: array('credentials', 'mfa')
    public static function counts(\PDO $pdo)
    {
        $credentials = self::emptyCounts();
        foreach (self::storedCredentials($pdo) as $value) {
            self::countValue($credentials, $value['table'], $value['column'], $value['id'], $value['stored'], $value['kind']);
        }
        $mfa = self::emptyCounts();
        foreach (self::storedSecrets($pdo) as $secret) self::countValue($mfa, 'users', 'two_factor_secret', $secret['id'], $secret['stored']);
        return array('credentials' => $credentials, 'mfa' => $mfa);
    }

    // How many values in a set of counts no configured key opens (unverified, plus MFA secrets with an unknown key)
    public static function unreadableCount(array $counts)
    {
        return array_sum($counts['unverified']) + $counts['unknown'];
    }

    /*
     * Counts one dumped row for a backup's summary (see Backup & Restore's row hook), returning nothing about the
     * values themselves
     */
    public static function countRow(array &$counts, $table, array $row)
    {
        if ($table === 'users') {
            if (isset($row['two_factor_secret'], $row['id'])) self::countValue($counts, 'users', 'two_factor_secret', (int) $row['id'], $row['two_factor_secret']);
            return;
        }
        foreach (SecretBox::COLUMNS[$table] ?? array() as $column) {
            if (isset($row[$column], $row['id'])) self::countValue($counts, $table, $column, (int) $row['id'], $row[$column]);
        }
    }

    /*
     * A set of counts as plain-text lines, for the MFA Key page, Backup & Restore, and the restore results: each key
     * that opens values (labelled by its role and id), each id no configured key opens (marked unverified), the
     * damaged values, the MFA secrets whose key is unknown, and the values stored without encryption. $what names the
     * values, such as "saved credentials".
     */
    public static function countLines(array $counts, $what)
    {
        $lines = array();
        $current_id = SecretKey::currentId();
        $previous = SecretBox::previousKey();
        if ($counts['current'] > 0) {
            // TRANSLATORS: %1$s names the values, such as "Saved credentials", %2$s is how many, and %3$s is a key ID
            $lines[] = sprintf(ngettext('%1$s: %2$s encrypted with the current key (key ID %3$s).',
                '%1$s: %2$s encrypted with the current key (key ID %3$s).', $counts['current']),
                $what, number_format($counts['current']), (string) $current_id);
        }
        if ($counts['previous'] > 0) {
            // TRANSLATORS: %1$s names the values, such as "Saved credentials", %2$s is how many, and %3$s is a key ID
            $lines[] = sprintf(ngettext('%1$s: %2$s encrypted with the previous key (key ID %3$s).',
                '%1$s: %2$s encrypted with the previous key (key ID %3$s).', $counts['previous']),
                $what, number_format($counts['previous']), SecretKey::idOf($previous));
        }
        foreach ($counts['unverified'] as $key_id => $count) {
            // TRANSLATORS: %1$s names the values, such as "Saved credentials", %2$s is how many, and %3$s is a key ID
            $lines[] = sprintf(ngettext('%1$s: %2$s encrypted with key ID %3$s (unverified), which the configured keys can\'t open.',
                '%1$s: %2$s encrypted with key ID %3$s (unverified), which the configured keys can\'t open.', $count),
                $what, number_format($count), $key_id);
        }
        if ($counts['unknown'] > 0) {
            // TRANSLATORS: %1$s names the values, such as "Saved credentials", and %2$s is how many
            $lines[] = sprintf(ngettext('%1$s: %2$s encrypted with a key that isn\'t known (from before key IDs were recorded).',
                '%1$s: %2$s encrypted with a key that isn\'t known (from before key IDs were recorded).', $counts['unknown']),
                $what, number_format($counts['unknown']));
        }
        if ($counts['damaged'] > 0) {
            // TRANSLATORS: %1$s names the values, such as "Saved credentials", and %2$s is how many
            $lines[] = sprintf(ngettext('%1$s: %2$s damaged, which no key can read.',
                '%1$s: %2$s damaged, which no key can read.', $counts['damaged']),
                $what, number_format($counts['damaged']));
        }
        if ($counts['plain'] > 0) {
            // TRANSLATORS: %1$s names the values, such as "Saved credentials", and %2$s is how many
            $lines[] = sprintf(ngettext('%1$s: %2$s not encrypted.',
                '%1$s: %2$s not encrypted.', $counts['plain']),
                $what, number_format($counts['plain']));
        }
        return $lines;
    }

} //@formatter:on
