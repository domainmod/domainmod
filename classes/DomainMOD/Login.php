<?php
/**
 * /classes/DomainMOD/Login.php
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

class Login
{
    public $deeb;
    public $time;

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->time = new Time();
    }

    public function getUserInfo($user_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT first_name, last_name, username, email_address, new_password, admin, `read_only`, number_of_logins,
                last_login
            FROM users
            WHERE id = :user_id
              AND active = '1'");
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        return $result;
    }

    /*
     * Puts the user's admin and read-only flags in the session, both ways, from getUserInfo()'s row. A session can
     * outlive a change to them (it continues after its own password change), so they're set from the account as it is
     * now rather than only ever raised.
     */
    public function setPermissions($user_info)
    {
        if ($user_info && $user_info->admin == 1) {
            $_SESSION['s_is_admin'] = 1;
        } else {
            unset($_SESSION['s_is_admin']);
        }
        $_SESSION['s_read_only'] = $user_info && $user_info->read_only == '0' ? '0' : '1';
    }

    public function getSystemSettings()
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT full_url, db_version, upgrade_available, email_address, default_category_domains,
                default_category_ssl, default_dns, default_host, default_ip_address_domains,
                default_ip_address_ssl, default_owner_domains, default_owner_ssl, default_registrar,
                default_registrar_account, default_ssl_provider_account, default_ssl_type, default_ssl_provider,
                expiration_days, email_signature, currency_converter, local_php_log" .
                (Hosting::isAvailable($pdo) ? ", default_category_hosting, default_ip_address_hosting,
                default_owner_hosting, default_hosting_provider_account, default_hosting_type" : "") . "
            FROM settings");
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        return $result;
    }

    public function getUserSettings($user_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT us.default_language, us.default_currency, us.default_timezone, us.default_category_domains, us.default_category_ssl,
                us.default_dns, us.default_host, us.default_ip_address_domains, us.default_ip_address_ssl, us.default_owner_domains,
                us.default_owner_ssl, us.default_registrar, us.default_registrar_account, us.default_ssl_provider_account,
                us.default_ssl_type, us.default_ssl_provider, us.expiration_emails, us.number_of_domains,
                us.number_of_ssl_certs, us.display_domain_owner, us.display_domain_registrar, us.display_domain_account,
                us.display_domain_expiry_date, us.display_domain_category, us.display_domain_dns, us.display_domain_host,
                us.display_domain_ip, us.display_domain_host, us.display_domain_tld, us.display_domain_fee,
                us.display_ssl_owner, us.display_ssl_provider, us.display_ssl_account, us.display_ssl_domain,
                us.display_ssl_type, us.display_ssl_ip, us.display_ssl_category, us.display_ssl_expiry_date, us.display_ssl_fee,
                us.display_inactive_assets, us.display_dw_intro_page, us.dark_mode, lang.name AS language_name" .
                (DomainStatus::isAvailable($pdo) ? ", us.display_domain_lock" : "") .
                (LiveDns::isAvailable($pdo) ? ", us.display_domain_live_dns" : "") .
                (DomainHealth::isAvailable($pdo) ? ", us.display_domain_health" : "") .
                (DomainInvesting::isAvailable($pdo) ? ", us.display_domain_for_sale, us.display_domain_asking_price,
                us.display_domain_min_offer, us.display_domain_listed_on" : "") .
                (DomainOffers::isAvailable($pdo) ? ", us.display_domain_offers, us.display_domain_highest_offer,
                us.display_domain_latest_offer" : "") .
                (RenewalDecision::isAvailable($pdo) ? ", us.display_domain_renewal_decision" : "") .
                (SslOrderDate::isAvailable($pdo) ? ", us.display_ssl_order_expiry_date" : "") .
                (Hosting::isAvailable($pdo) ? ", us.default_category_hosting, us.default_ip_address_hosting,
                us.default_owner_hosting, us.default_hosting_provider_account, us.default_hosting_type,
                us.number_of_hosting_services, us.display_hosting_owner, us.display_hosting_provider,
                us.display_hosting_account, us.display_hosting_type,
                us.display_hosting_expiry_date, us.display_hosting_ip, us.display_hosting_category,
                us.display_hosting_fee" : "") . "
            FROM user_settings AS us, languages AS lang
            WHERE us.default_language = lang.language
              AND us.user_id = :user_id");
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        return $result;
    }

    /*
     * Puts the user's language in the session, so the next page is shown in it, and returns whether it was found.
     * checks.php uses it before sending a user to the upgrade notice, since the rest of their settings are only loaded
     * once the database is up to date. If the language can't be read, the session is left as it was.
     */
    public function loadUserLanguage($user_id)
    {
        $result = $this->getUserLanguage($user_id);
        if (!$result) return false;

        $_SESSION['s_default_language'] = $result->default_language;
        $_SESSION['s_default_language_name'] = $result->language_name;

        return true;
    }

    /*
     * The user's language code and name, or false if they can't be read. It reads only the language, so it works before
     * a database upgrade (the sign-in page uses it for the code step), and it doesn't change the session.
     */
    public function getUserLanguage($user_id)
    {
        try {

            $stmt = $this->deeb->cnxx->prepare("
                SELECT us.default_language, lang.name AS language_name
                FROM user_settings AS us, languages AS lang
                WHERE us.default_language = lang.language
                  AND us.user_id = :user_id");
            $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
            $stmt->execute();
            $result = $stmt->fetch();
            $stmt->closeCursor();

        } catch (\Throwable $e) {

            return false;

        }

        return $result ? $result : false;
    }

    /*
     * The one place that sets a session as signed in (the sign-in page, the two-factor step once its code is right, and
     * a single sign-on callback): a new session ID and security token, so neither can be carried over from before, then
     * the user's keys. Returns false, leaving the session signed out, if the ID can't be replaced. Otherwise the caller
     * sends the user to checks.php.
     *
     * $two_factor is null before the database has two-factor sign-in, otherwise array('stamp' => the user's two-factor
     * stamp as read, 'verified' => 1 if the second step was passed, or 0), which System::authCheckResult() checks.
     * $id_replaced is true when the caller has already replaced the session ID for this sign-in (two-factor.php does
     * it before using a code, so a recovery code is never spent on a sign-in that can't finish).
     *
     * $prepared, when a caller's sign-in finished with a write (see .data/plans/SSO-PLAN.local.md, "Per user"), holds
     * what was made before that write committed, so nothing here reads the database or can fail after it: 'db_version'
     * (from the transaction's read of the settings row), 'csrf_token' (made before the commit), 'method' ('password' or
     * 'sso'), and for an SSO sign-in 'sso' (array with 'revision', 'generation', 'time', and, for "Also Sign Out of",
     * 'id_token', 'end_session', and 'logout_return'). Without it, the version is read and a new token made here.
     */
    public function completeSignIn($user_id, $username, $stored_hash, $two_factor = null, $id_replaced = false, ?array $prepared = null)
    {
        if (!$id_replaced && !$this->regenerateSession()) return false;
        if ($prepared !== null && isset($prepared['csrf_token']) && is_string($prepared['csrf_token']) && $prepared['csrf_token'] !== '') {
            $_SESSION['s_csrf_token'] = $prepared['csrf_token'];
        } else {
            (new Csrf())->newToken();
        }

        $_SESSION['s_user_id'] = $user_id;
        $_SESSION['s_username'] = $username;
        $_SESSION['s_stored_hash'] = $stored_hash;

        $_SESSION['s_system_db_version'] = $prepared !== null && array_key_exists('db_version', $prepared)
            ? $prepared['db_version'] : $this->getDbVersion();

        if (is_array($two_factor)) {
            $_SESSION['s_two_factor_stamp'] = (string) $two_factor['stamp'];
            $_SESSION['s_two_factor_verified'] = (int) $two_factor['verified'];
        } else {
            unset($_SESSION['s_two_factor_stamp'], $_SESSION['s_two_factor_verified']);
        }

        // Whatever the session still holds from another way of signing in is cleared: an SSO sign-in clears a pending
        // code step and Settings -> Security's password permissions, and either way every pending SSO sign-in and link
        // confirmation goes, with a password sign-in clearing the SSO keys too
        foreach (Sso::SESSION_KEYS as $key) unset($_SESSION[$key]);
        $method = $prepared['method'] ?? 'password';
        if ($method === 'sso') {
            unset($_SESSION['s_two_factor_pending'], $_SESSION['s_two_factor_permissions'], $_SESSION['s_two_factor_recovery']);
            $sso = is_array($prepared['sso'] ?? null) ? $prepared['sso'] : array();
            $_SESSION['s_sign_in_method'] = 'sso';
            $_SESSION['s_sso_time'] = (int) ($sso['time'] ?? time());
            $_SESSION['s_sso_revision'] = (int) ($sso['revision'] ?? 0);
            $_SESSION['s_sso_generation'] = (string) ($sso['generation'] ?? '');
            if (($sso['id_token'] ?? '') !== '') {
                $_SESSION['s_sso_id_token'] = (string) $sso['id_token'];
                $_SESSION['s_sso_end_session'] = (string) ($sso['end_session'] ?? '');
                $_SESSION['s_sso_logout_return'] = (string) ($sso['logout_return'] ?? '');
            }
        }

        // The restore generation the session signed in under, for its Sign-in Log rows (see SignInLog::sessionIdentity()),
        // and a fresh start for the log's once-per-session marker
        $_SESSION['s_sign_in_generation'] = SignInLog::captureGeneration();
        unset($_SESSION['s_sign_in_log_ended']);

        $_SESSION['s_is_logged_in'] = 1;
        // checks.php records the sign-in once
        unset($_SESSION['s_last_login_recorded']);

        return true;
    }

    // The database's version (System::getDbVersion())
    protected function getDbVersion()
    {
        return (new System())->getDbVersion();
    }

    protected function regenerateSession()
    {
        return session_regenerate_id(true);
    }

    // ===== The equal-time password check (see .data/plans/SIGNIN-LOG-PLAN.local.md, section 3) =====

    // The highest bcrypt cost the equal-time check pads to, so one unusually costly stored hash can't slow every attempt
    const EQUAL_TIME_MAX_COST = 14;

    // The equal-time cost, once worked out for this request
    protected static $equal_time_cost = null;

    /*
     * Fixed bcrypt hashes of a random password nobody knows, one for each cost from 4 (bcrypt's lowest) to 14, so the
     * check never hashes anything new while the request waits
     */
    public static function dummyHashes()
    {
        return array(
            4 => '$2y$04$sGmZjrNpANUF74O45lAmIuG6FQCGbu3DvL5c51wbiuSEs73dUd0qK',
            5 => '$2y$05$3oG7KWoVNAhft2zp/DnU8O1zxlTXw.ioxqquhKlMHFfCLQSaRekoe',
            6 => '$2y$06$7icH.tmS9sTdlM6HCbxlLe.V0QD54wLF81WJuU7Fcwb4tdoIDVlTG',
            7 => '$2y$07$OUGorpWRyY4ZAQgf8BaaWuKT66KIw2XDPxgukEsVZwhzmlqIOSReK',
            8 => '$2y$08$Gm2dxzdL/gk0puUXhXUJD.vv2WawwxVIAISVSQ7pMMl1jiZYAVGpa',
            9 => '$2y$09$YGaU.P2FqN7vrIVOmPeV.e63L1omk0aFTbwEv6oMkZXwLKQJ6/nR6',
            10 => '$2y$10$itwqSLqOUzPQy8O/X0RLN.p9tthwshAZStU1CEYiry7pLk9UID1QG',
            11 => '$2y$11$4HdV/r8UWCwe5NQrD.nuAeVLvyc2fVkSXcCM5E2sgA.kI/dGS.1dO',
            12 => '$2y$12$xdnKd2Du1VxhX5/IHQD0ueU47hYa0LDdzNk9IJLGQD2wF1/sQbhsm',
            13 => '$2y$13$EmRYEa4wGkGZTcur/8Zsf.DphdU8y7x3C4/0C5GprL5AEPbIl9.RK',
            14 => '$2y$14$pWPNagg6aTky7z73u7tHNeCswZ67WDLUuYgMRkAB3bXgWiG0qooBW',
        );
    }

    /*
     * The cost every failed password check is made to take: the higher of password_hash()'s cost on this PHP and the
     * highest bcrypt cost among the active accounts' stored hashes (one read, the same for every name), never above
     * EQUAL_TIME_MAX_COST. A read that fails leaves the PHP default.
     */
    public static function equalTimeCost($pdo)
    {
        if (self::$equal_time_cost !== null) return self::$equal_time_cost;
        $cost = defined('PASSWORD_BCRYPT_DEFAULT_COST') ? (int) PASSWORD_BCRYPT_DEFAULT_COST : 10;
        try {
            $stored = $pdo->query("
                SELECT MAX(CAST(SUBSTRING(`password`, 5, 2) AS UNSIGNED))
                FROM users
                WHERE active = '1'
                  AND `password` LIKE '\$2_\$__\$%'")->fetchColumn();
            if ($stored !== false && $stored !== null) $cost = max($cost, (int) $stored);
        } catch (\Throwable $e) {
            // the PHP default
        }
        return self::$equal_time_cost = max(4, min(self::EQUAL_TIME_MAX_COST, $cost));
    }

    // Forgets the equal-time cost (for tests)
    public static function resetEqualTimeCost()
    {
        self::$equal_time_cost = null;
    }

    // A stored hash's bcrypt cost, or 0 when it isn't a bcrypt hash (such as the older MySQL format)
    public static function hashCost($hash)
    {
        return preg_match('/^\$2[abxy]\$(\d{2})\$/', (string) $hash, $matches) === 1 ? (int) $matches[1] : 0;
    }

    // One check against the dummy hash at $cost (4 to 14), whose result is thrown away
    public static function dummyCheck($password, $cost)
    {
        $hashes = self::dummyHashes();
        $cost = max(4, min(self::EQUAL_TIME_MAX_COST, (int) $cost));
        password_verify((string) $password, $hashes[$cost]);
    }

    /*
     * The padding after a failed check against a stored hash of $hash_cost, so the total takes one check at $equal_cost:
     * dummy checks at $hash_cost, $hash_cost + 1, and on up to $equal_cost - 1 (2^c + 2^c + ... + 2^(n-1) = 2^n). A hash
     * that isn't bcrypt (0) gets one dummy check at $equal_cost, and one at or above $equal_cost gets none. Returns the
     * costs it checked, for the tests.
     */
    public static function padCheck($password, $hash_cost, $equal_cost)
    {
        $checked = array();
        if ($hash_cost <= 0) {
            self::dummyCheck($password, $equal_cost);
            return array((int) $equal_cost);
        }
        for ($cost = max(4, (int) $hash_cost); $cost < $equal_cost; $cost++) {
            self::dummyCheck($password, $cost);
            $checked[] = $cost;
        }
        return $checked;
    }

    public function setLastLogin($user_id)
    {
        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            UPDATE users
            SET last_login = :last_login,
                number_of_logins = number_of_logins + 1,
                update_time = :update_time
            WHERE id = :user_id");
        $timestamp = $this->time->stamp();
        $stmt->bindValue('last_login', $timestamp, \PDO::PARAM_STR);
        $stmt->bindValue('update_time', $timestamp, \PDO::PARAM_STR);
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->execute();

    }

} //@formatter:on
