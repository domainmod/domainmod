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

            return (new Unsanitize())->text((string) $result);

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
            return array($unsanitize->text((string) $result->api_key), $unsanitize->text((string) $result->api_secret));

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
            return array($unsanitize->text((string) $result->username), $unsanitize->text((string) $result->api_key));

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
                $unsanitize->text((string) $result->api_app_name), $unsanitize->text((string) $result->api_secret));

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
            return array($unsanitize->text((string) $result->username), $unsanitize->text((string) $result->api_key),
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
            return array($unsanitize->text((string) $result->reseller_id), $unsanitize->text((string) $result->api_key));

        }
    }

    public function getAccountId($account_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT account_id
            FROM registrar_accounts
            WHERE id = :account_id");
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

            return (new Unsanitize())->text((string) $result->account_id);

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
            return array($unsanitize->text((string) $result->username), $unsanitize->text((string) $result->password));

        }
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
     * What a registrar account's edit page saves in the Account ID. A plain one is saved as typed. A secret one (see
     * accountIdIsSecret()) works like the API Key, through Form::savedSecretToStore(), where null keeps the saved
     * value, except that moving the account to a registrar whose Account ID isn't a secret blanks it, so the old secret
     * can't turn up in that registrar's plain Account ID field.
     */
    public static function accountIdToStore($typed, $remove, $is_secret, $new_registrar_is_secret)
    {
        if (!$is_secret) return (string) $typed;

        $to_store = Form::savedSecretToStore($typed, $remove);
        return ($to_store === null && !$new_registrar_is_secret) ? '' : $to_store;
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

} //@formatter:on
