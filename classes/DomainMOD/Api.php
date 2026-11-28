<?php
/**
 * /classes/DomainMOD/Api.php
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

class Api
{
    // The registrar APIs whose accounts keep a secret in the Account ID (OVH's is its consumer key), which a registrar
    // account's edit page never shows (see accountIdIsSecret()).
    const SECRET_ACCOUNT_ID_APIS = array('OVH');

    public $assets;
    public $deeb;
    public $error;
    public $log;

    public function __construct()
    {
        $this->assets = new Assets();
        $this->deeb = Database::getInstance();
        $this->log = new Log('class.api');
    }

    public function getKey($account_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT api_key
            FROM registrar_accounts
            WHERE id = :account_id");
        $stmt->bindValue('account_id', $account_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchColumn();

        if (!$result) {

            $log_message = 'Unable to retrieve API Key';
            $log_extra = array('Account ID' => $account_id, 'Registrar' => $this->assets->getRegistrarByAcc($account_id),
                               'Account Username' => $this->assets->getUsername($account_id));
            $this->log->critical($log_message, $log_extra);
            return $log_message;

        } else {

            return (new Unsanitize())->text($this->opened($account_id, 'api_key', $result));

        }
    }

    public function getKeySecret($account_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT api_key, api_secret
            FROM registrar_accounts
            WHERE id = :account_id");
        $stmt->bindValue('account_id', $account_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to retrieve API Key & API Secret';
            $log_extra = array('Account ID' => $account_id, 'Registrar' => $this->assets->getRegistrarByAcc($account_id),
                               'Account Username' => $this->assets->getUsername($account_id));
            $this->log->critical($log_message, $log_extra);
            return array($log_message, $log_message);

        } else {

            $unsanitize = new Unsanitize();
            return array($unsanitize->text($this->opened($account_id, 'api_key', $result->api_key)),
                $unsanitize->text($this->opened($account_id, 'api_secret', $result->api_secret)));

        }
    }

    public function getUserKey($account_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT username, api_key
            FROM registrar_accounts
            WHERE id = :account_id");
        $stmt->bindValue('account_id', $account_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to retrieve Username & API Key';
            $log_extra = array('Account ID' => $account_id, 'Registrar' => $this->assets->getRegistrarByAcc($account_id),
                               'Account Username' => $this->assets->getUsername($account_id));
            $this->log->critical($log_message, $log_extra);
            return array($log_message, $log_message);

        } else {

            $unsanitize = new Unsanitize();
            return array($unsanitize->text((string) $result->username), $unsanitize->text($this->opened($account_id, 'api_key', $result->api_key)));

        }
    }

    public function getUserAppSecret($account_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT username, api_app_name, api_secret
            FROM registrar_accounts
            WHERE id = :account_id");
        $stmt->bindValue('account_id', $account_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to retrieve Username, API App Name, & API Secret';
            $log_extra = array('Account ID' => $account_id, 'Registrar' => $this->assets->getRegistrarByAcc($account_id),
                               'Account Username' => $this->assets->getUsername($account_id));
            $this->log->critical($log_message, $log_extra);
            return array($log_message, $log_message, $log_message);

        } else {

            $unsanitize = new Unsanitize();
            return array($unsanitize->text((string) $result->username),
                $unsanitize->text((string) $result->api_app_name), $unsanitize->text($this->opened($account_id, 'api_secret', $result->api_secret)));

        }
    }

    public function getUserKeyIp($account_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT ra.username, ra.api_key, ip.ip
            FROM registrar_accounts AS ra, ip_addresses AS ip
            WHERE ra.api_ip_id = ip.id
              AND ra.id = :account_id");
        $stmt->bindValue('account_id', $account_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to retrieve Username, API Key, & IP Address';
            $log_extra = array('Account ID' => $account_id, 'Registrar' => $this->assets->getRegistrarByAcc($account_id),
                               'Account Username' => $this->assets->getUsername($account_id));
            $this->log->critical($log_message, $log_extra);
            return array($log_message, $log_message, $log_message);

        } else {

            $unsanitize = new Unsanitize();
            return array($unsanitize->text((string) $result->username), $unsanitize->text($this->opened($account_id, 'api_key', $result->api_key)),
                $result->ip);

        }
    }

    public function getResellerIdKey($account_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT reseller_id, api_key
            FROM registrar_accounts
            WHERE id = :account_id");
        $stmt->bindValue('account_id', $account_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to retrieve Reseller ID & API Key';
            $log_extra = array('Account ID' => $account_id, 'Registrar' => $this->assets->getRegistrarByAcc($account_id),
                               'Account Username' => $this->assets->getUsername($account_id));
            $this->log->critical($log_message, $log_extra);
            return array($log_message, $log_message);

        } else {

            $unsanitize = new Unsanitize();
            return array($unsanitize->text((string) $result->reseller_id), $unsanitize->text($this->opened($account_id, 'api_key', $result->api_key)));

        }
    }

    public function getAccountId($account_id)
    {
        $pdo = $this->deeb->cnxx;

        // The registrar's API is read with the Account ID, since it says which kind the value is opened as (see
        // SecretBox::context())
        $stmt = $pdo->prepare("
            SELECT ra.account_id, apir.name AS api_name
            FROM registrar_accounts AS ra
            LEFT JOIN registrars AS r ON r.id = ra.registrar_id
            LEFT JOIN api_registrars AS apir ON apir.id = r.api_registrar_id
            WHERE ra.id = :account_id");
        $stmt->bindValue('account_id', $account_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to retrieve Registrar Account ID';
            $log_extra = array('Account ID' => $account_id, 'Registrar' => $this->assets->getRegistrarByAcc($account_id),
                'Account Username' => $this->assets->getUsername($account_id));
            $this->log->critical($log_message, $log_extra);
            return array($log_message, $log_message);

        } else {

            return (new Unsanitize())->text($this->opened($account_id, 'account_id', $result->account_id,
                SecretBox::accountIdKind(self::isSecretAccountIdApi($result->api_name ?? null))));

        }
    }

    public function getUserPass($account_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT username, `password`
            FROM registrar_accounts
            WHERE id = :account_id");
        $stmt->bindValue('account_id', $account_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to retrieve Username & Password';
            $log_extra = array('Account ID' => $account_id, 'Registrar' => $this->assets->getRegistrarByAcc($account_id),
                               'Account Username' => $this->assets->getUsername($account_id));
            $this->log->critical($log_message, $log_extra);
            return array($log_message, $log_message);

        } else {

            $unsanitize = new Unsanitize();
            return array($unsanitize->text((string) $result->username), $unsanitize->text($this->opened($account_id, 'password', $result->password)));

        }
    }

    /*
     * A registrar account's stored credential, opened (see SecretBox): the plain value, '' when nothing is saved, or a
     * CredentialUnreadableException when it can't be read with this installation's key, so no registrar is ever handed
     * an empty value or an envelope
     */
    protected function opened($account_id, $column, $stored, $kind = null)
    {
        $value = SecretBox::open((string) $stored, SecretBox::context('registrar_accounts', $column, (int) $account_id, $kind));
        if ($value->isUnreadable()) {
            $this->log->error("A registrar account's saved credential can't be read with this installation's key",
                array('Account ID' => $account_id, 'Credential' => $column));
            throw new CredentialUnreadableException();
        }
        return $value->value;
    }

    /*
     * The credentials saved for an account that can't be read with this installation's key, by column (password,
     * account_id, api_key, api_secret). Every saved one counts, not only the ones an API requires, since the queue's
     * dispatch opens optional ones too (such as GoDaddy's API secret, Dynadot's, which picks its current API, and the
     * username and password Cloudflare's reads). For Domain Queue step two, which refuses to queue an account's domains
     * while any is listed.
     */
    public static function unreadableCredentials(\PDO $pdo, $account_id)
    {
        $stmt = $pdo->prepare("
            SELECT ra.password, ra.account_id, ra.api_key, ra.api_secret, apir.name AS api_name
            FROM registrar_accounts AS ra
            JOIN registrars AS r ON r.id = ra.registrar_id
            JOIN api_registrars AS apir ON apir.id = r.api_registrar_id
            WHERE ra.id = :account_id");
        $stmt->bindValue('account_id', (int) $account_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ($row === false) return array();

        $unreadable = array();
        foreach (array('password', 'account_id', 'api_key', 'api_secret') as $column) {
            $kind = $column === 'account_id' ? SecretBox::accountIdKind(self::isSecretAccountIdApi($row['api_name'])) : null;
            if (SecretBox::open((string) $row[$column], SecretBox::context('registrar_accounts', $column, (int) $account_id, $kind))->isUnreadable()) {
                $unreadable[] = $column;
            }
        }
        return $unreadable;
    }

    public function getApiRegistrarName($api_registrar_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT `name`
            FROM api_registrars
            WHERE id = :api_registrar_id");
        $stmt->bindValue('api_registrar_id', $api_registrar_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchColumn();

        if (!$result) {

            $log_message = 'Unable to retrieve API Registrar Name';
            $log_extra = array('API Registrar ID' => $api_registrar_id);
            $this->log->critical($log_message, $log_extra);
            return $log_message;

        } else {

            return $result;

        }
    }

    /*
     * Whether a registrar's accounts keep a secret in their Account ID, from the registrar's API (OVH's is its consumer
     * key). A registrar without an API, or one that isn't found, doesn't.
     */
    public function accountIdIsSecret($registrar_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT apir.name
            FROM registrars AS r, api_registrars AS apir
            WHERE r.api_registrar_id = apir.id
              AND r.id = :registrar_id");
        $stmt->bindValue('registrar_id', $registrar_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchColumn();
        $stmt->closeCursor();

        return self::isSecretAccountIdApi($result);
    }

    // Whether an API (by its name in api_registrars) keeps a secret in its accounts' Account ID
    public static function isSecretAccountIdApi($api_name)
    {
        return is_string($api_name) && in_array($api_name, self::SECRET_ACCOUNT_ID_APIS, true);
    }

    /*
     * What a registrar account's edit page does with the Account ID, inside its save's transaction (see
     * .data/plans/CREDENTIAL-ENCRYPTION-PLAN.local.md, "The Account ID"), as array('write' => whether the column is
     * written, 'plain' => the value to store through the writer, 'kind' => the kind to seal it as, 'error' => a message
     * when nothing should be saved, 'cleared' => whether a move blanked it). $stored is the locked row's value,
     * $saved_secret and $new_secret the saved and chosen registrars' kinds read under the locks, and $typed and
     * $remove what was submitted. $drawn_masked says the form showed the field masked (a secret, or one that couldn't be
     * read), where empty means keep, so a value another editor saved since isn't wiped by an untouched field.
     *
     *   - A move from a registrar whose Account ID is a secret to one whose isn't always blanks it, even if something
     *     was typed, so a consumer key can't turn up in a plain field.
     *   - A secret field works like the API Key: empty keeps it, the Remove box blanks it, and a typed value replaces it.
     *   - A plain field that can't be read was shown empty with a Remove box, so it works the same way. One that can be
     *     read is kept when the value submitted is the one saved (compared with the saved value, never with what the
     *     form showed), and otherwise replaced by what was typed.
     *   - A move from a plain registrar to a secret one seals a kept, sealed Account ID again as a secret, even when the
     *     field was left as it was. A kept one that can't be opened under its old kind saves nothing.
     */
    public static function accountIdPlan($id, $stored, $saved_secret, $new_secret, $typed, $remove, $drawn_masked = false)
    {
        $typed = (string) $typed;
        $new_kind = SecretBox::accountIdKind($new_secret);
        $keep = array('write' => false, 'plain' => '', 'kind' => $new_kind, 'error' => '', 'cleared' => false);
        $write = function ($plain) use ($new_kind) {
            return array('write' => true, 'plain' => (string) $plain, 'kind' => $new_kind, 'error' => '', 'cleared' => false);
        };

        if ($saved_secret && !$new_secret) {
            return array('write' => true, 'plain' => '', 'kind' => $new_kind, 'error' => '',
                'cleared' => (string) $stored !== '' || $typed !== '');
        }

        $saved = SecretBox::open((string) $stored, SecretBox::context('registrar_accounts', 'account_id', (int) $id, SecretBox::accountIdKind($saved_secret)));

        if ($saved_secret || $saved->isUnreadable() || ($drawn_masked && $typed === '' && !$remove)) {
            $to_store = Form::savedSecretToStore($typed, $remove);
            if ($to_store !== null) return $write($to_store);
            if ($saved_secret === $new_secret) return $keep;
            // A kept Account ID moving from a plain registrar to a secret one
            if ($saved->isUnreadable()) {
                return array('write' => false, 'plain' => '', 'kind' => $new_kind, 'cleared' => false,
                    'error' => _("The saved Account ID can't be read with this installation's key, so the account wasn't moved. Enter the Account ID again, or remove it, then save."));
            }
            return SecretBox::isSealed($stored) ? $write($saved->value) : $keep;
        }

        if ($typed === $saved->value) {
            // Kept, but a sealed one moving to a secret registrar is sealed again with its new kind
            return ($saved_secret !== $new_secret && SecretBox::isSealed($stored)) ? $write($saved->value) : $keep;
        }
        return $write($typed);
    }

    /*
     * For a registrar account's save, inside its transaction: locks the registrars' rows, in id order, and returns
     * whether each one's accounts keep a secret in the Account ID (as accountIdIsSecret() does), read from the locked
     * rows. The registrar's edit page locks its row before it changes the API and clears the accounts' Account IDs (see
     * clearSecretAccountIds()), so an account save can't use a classification an API switch has just changed, and write
     * a consumer key back into a plain Account ID. Returns registrar id => true or false, leaving out a registrar
     * whose row is gone (deleted while the form was open).
     */
    public function lockedAccountIdSecrets(array $registrar_ids)
    {
        $pdo = $this->deeb->cnxx;
        $ids = array_values(array_unique(array_filter(array_map('intval', $registrar_ids))));
        sort($ids);

        $secrets = array();
        foreach ($ids as $id) {
            $stmt = $pdo->prepare("
                SELECT api_registrar_id
                FROM registrars
                WHERE id = :registrar_id
                FOR UPDATE");
            $stmt->bindValue('registrar_id', $id, \PDO::PARAM_INT);
            $stmt->execute();
            $api_registrar_id = $stmt->fetchColumn();
            $stmt->closeCursor();
            // A registrar deleted meanwhile is left out, so the save can tell it's gone
            if ($api_registrar_id === false) continue;
            $api_registrar_id = (int) $api_registrar_id;

            $name = false;
            if ($api_registrar_id > 0) {
                $stmt = $pdo->prepare("
                    SELECT `name`
                    FROM api_registrars
                    WHERE id = :api_registrar_id");
                $stmt->bindValue('api_registrar_id', $api_registrar_id, \PDO::PARAM_INT);
                $stmt->execute();
                $name = $stmt->fetchColumn();
                $stmt->closeCursor();
            }
            $secrets[$id] = self::isSecretAccountIdApi($name);
        }
        return $secrets;
    }

    /*
     * Run by the registrar's edit page after it saves the registrar's API: when the accounts kept a secret in their
     * Account ID under the old API ($was_secret) and don't under the new one, their Account IDs are blanked, so an OVH
     * consumer key can't turn up in the plain Account ID field. Returns how many accounts it blanked.
     */
    public function clearSecretAccountIds($registrar_id, $was_secret)
    {
        if (!$was_secret || $this->accountIdIsSecret($registrar_id)) return 0;

        $stmt = $this->deeb->cnxx->prepare("
            UPDATE registrar_accounts
            SET account_id = ''
            WHERE registrar_id = :registrar_id
              AND account_id <> ''");
        $stmt->bindValue('registrar_id', $registrar_id, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /*
     * A short fingerprint of every registrar's API (which registrars keep a secret in their accounts' Account ID), for
     * the registrar account add and edit forms: a form drawn before an API switch carries an older one, so its save is
     * refused (see the pages). $lock reads the rows with a shared lock, for a save that has to see what's committed now.
     */
    public static function apiFingerprint(\PDO $pdo, $lock = false)
    {
        $rows = $pdo->query("
            SELECT r.id, COALESCE(apir.name, '')
            FROM registrars AS r
            LEFT JOIN api_registrars AS apir ON apir.id = r.api_registrar_id
            ORDER BY r.id" . ($lock ? "
            LOCK IN SHARE MODE" : ''))->fetchAll(\PDO::FETCH_NUM);
        $parts = array();
        foreach ($rows as $row) $parts[] = (int) $row[0] . ':' . (self::isSecretAccountIdApi($row[1]) ? '1' : '0');
        return substr(hash('sha256', implode(',', $parts)), 0, 16);
    }

    /*
     * Run by the registrar's edit page after it saves the registrar's API, in the same transaction (which holds the
     * settings lock, see KeyState::writer()): when the accounts didn't keep a secret in their Account ID under the old
     * API ($was_secret false) and do under the new one, each account's sealed Account ID is sealed again as a secret
     * (or written plain while encryption is stopped), so it stays readable under its new kind. A plain one isn't tied to
     * a kind and needs no write. Returns the usernames of the accounts whose sealed Account ID can't be opened (then
     * nothing should be saved, so the caller rolls back), and a CredentialSaveException when the writer refuses.
     */
    public function resealAccountIdsAsSecret($registrar_id, $was_secret, CredentialWriter $writer)
    {
        if ($was_secret || !$this->accountIdIsSecret($registrar_id)) return array();

        $pdo = $this->deeb->cnxx;
        $stmt = $pdo->prepare("
            SELECT id, username, account_id
            FROM registrar_accounts
            WHERE registrar_id = :registrar_id
              AND account_id <> ''
            ORDER BY id
            FOR UPDATE");
        $stmt->bindValue('registrar_id', $registrar_id, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        $unreadable = array();
        $rewrites = array();
        foreach ($rows as $row) {
            if (!SecretBox::isSealed($row['account_id'])) continue;
            $value = SecretBox::open($row['account_id'], SecretBox::context('registrar_accounts', 'account_id', (int) $row['id'], SecretBox::KIND_PLAIN));
            if ($value->isUnreadable()) {
                $unreadable[] = (string) $row['username'];
                continue;
            }
            $rewrites[(int) $row['id']] = array($row['account_id'], $writer->store('registrar_accounts', 'account_id', (int) $row['id'], $value->value, SecretBox::KIND_SECRET));
        }
        if ($unreadable) return $unreadable;

        foreach ($rewrites as $id => list($read, $stored)) {
            $stmt = $pdo->prepare("
                UPDATE registrar_accounts
                SET account_id = :stored
                WHERE id = :id
                  AND BINARY account_id = :read");
            $stmt->bindValue('stored', $stored, \PDO::PARAM_STR);
            $stmt->bindValue('id', $id, \PDO::PARAM_INT);
            $stmt->bindValue('read', $read, \PDO::PARAM_STR);
            $stmt->execute();
        }
        return array();
    }

} //@formatter:on
