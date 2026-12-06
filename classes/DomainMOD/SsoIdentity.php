<?php
/**
 * /classes/DomainMOD/SsoIdentity.php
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
 * Which DomainMOD user a single sign-on identity is (see .data/plans/SSO-PLAN.local.md, "Which DomainMOD user"):
 * finding a link, linking by email, creating a user, setting roles from groups, the link write every way of linking
 * shares, and the confirmed link from Settings -> Security or a link code.
 *
 * A link (a user_identities row) counts only while its user_key equals its user's identity_key, so it can never reach
 * a different person who has the same numeric id, such as after a restore that brought back users and user_identities
 * from different points in time. issuer and subject are compared byte for byte.
 *
 * Every write here runs in one transaction that starts its Change History action, then locks the settings row, the
 * provider's row, and the user's (the order credential encryption uses), and checks again that single sign-on is still
 * on with the same revision and restore generation as when the flow started.
 */
class SsoIdentity
{
    // The roles a group can give, from most access to least
    const ROLES = array('admin' => array(1, 0), 'readwrite' => array(0, 0), 'readonly' => array(0, 1));

    protected $pdo;
    protected $time;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->time = new Time();
    }

    // ===== Claims =====

    // A claim's value when it's a string, or null
    public static function claimString($claims, $name)
    {
        $value = is_object($claims) && property_exists($claims, $name) ? $claims->$name : null;
        return is_string($value) ? $value : null;
    }

    // A claim that's exactly true (a boolean)
    public static function claimTrue($claims, $name)
    {
        return is_object($claims) && property_exists($claims, $name) && $claims->$name === true;
    }

    // $value without the characters that need four bytes in UTF-8 (such as emoji), which the utf8 columns can't hold
    public static function withoutFourByte($value)
    {
        $value = (string) $value;
        if (!mb_check_encoding($value, 'UTF-8')) return '';
        return (string) preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $value);
    }

    // The administrator's Allowed Email Domains, lower case
    public static function allowedDomains($provider)
    {
        $domains = array();
        foreach (preg_split('/[\s,]+/', (string) ($provider['allowed_domains'] ?? '')) as $domain) {
            $domain = strtolower(trim($domain));
            if ($domain !== '') $domains[] = $domain;
        }
        return array_values(array_unique($domains));
    }

    // An email address's domain, lower case, or ''
    public static function emailDomain($email)
    {
        $at = strrpos((string) $email, '@');
        return $at === false ? '' : strtolower(substr((string) $email, $at + 1));
    }

    /*
     * The role the token's groups give: 'admin', 'readwrite', or 'readonly' (the most access any of the user's groups
     * gives), 'none' (in none of the three groups), or 'bad' (the claim is missing, isn't a list of strings, or is an
     * Entra ID overage pointer), compared exactly, case and all. Only used while group roles are on.
     */
    public static function groupRole($provider, $claims)
    {
        $claim_name = (string) ($provider['groups_claim'] ?? '');
        if ($claim_name === '' || !is_object($claims)) return 'bad';
        if (property_exists($claims, '_claim_names')) return 'bad';
        if (!property_exists($claims, $claim_name)) return 'bad';
        $groups = $claims->$claim_name;
        if (!is_array($groups)) return 'bad';
        foreach ($groups as $group) {
            if (!is_string($group)) return 'bad';
        }
        foreach (array('admin' => 'admin_group', 'readwrite' => 'readwrite_group', 'readonly' => 'readonly_group') as $role => $column) {
            $name = (string) ($provider[$column] ?? '');
            if ($name !== '' && in_array($name, $groups, true)) return $role;
        }
        return 'none';
    }

    /*
     * The token's email address when it can be trusted to link an account by email (see "By email, on the first
     * sign-in"). Entra ID's is never trusted. Google's needs email_verified true and its hd claim (the Workspace domain)
     * to be an allowed domain, and every other provider's needs email_verified true. The address's domain must be
     * allowed too, and it mustn't hold characters that need four bytes in UTF-8. Returns the address as the claim has
     * it, or null.
     */
    public static function trustedEmail($provider, $claims)
    {
        $issuer = (string) ($provider['issuer'] ?? '');
        if (SsoToken::isEntra($issuer)) return null;
        $email = self::claimString($claims, 'email');
        if ($email === null || $email === '' || !self::claimTrue($claims, 'email_verified')) return null;
        // An address the columns can't hold unchanged is never trusted, since leaving characters out could make it
        // another user's address
        if (self::withoutFourByte($email) !== $email) return null;
        $allowed = self::allowedDomains($provider);
        if (!in_array(self::emailDomain($email), $allowed, true)) return null;
        if (SsoToken::isGoogle($issuer)) {
            $hd = self::claimString($claims, 'hd');
            if ($hd === null || !in_array(strtolower($hd), $allowed, true)) return null;
        }
        return $email;
    }

    /*
     * Whether a user may be created at sign-in, and with which role: array(admin, read_only), or null. Group roles have
     * to be on and give one, except for Google Workspace (which never sends groups), where a verified email whose hd is
     * an allowed domain is enough, as a read-only user. For Entra ID, the token's xms_edov claim (Microsoft has verified
     * the owner of the email's domain) has to be true too.
     */
    public static function creationRole($provider, $claims, $role)
    {
        if ((int) ($provider['create_users'] ?? 0) !== 1) return null;
        $issuer = (string) ($provider['issuer'] ?? '');
        if (SsoToken::isEntra($issuer) && !self::claimTrue($claims, 'xms_edov')) return null;
        if ((int) $provider['group_roles'] === 1) {
            return $role !== null && isset(self::ROLES[$role]) ? self::ROLES[$role] : null;
        }
        if (SsoToken::isGoogle($issuer) && self::trustedEmail($provider, $claims) !== null) return self::ROLES['readonly'];
        return null;
    }

    /*
     * The roles Edit User saves when it turns password sign-in on for a user: array(admin, read_only). Roles left over
     * from the provider never become local ones, so the user becomes read-only and not an administrator unless the
     * administrator chose others in the same save: on the switches js/password-sign-in-roles.js set to those defaults
     * ($roles_shown), or, without JavaScript, by changing a switch from the value the form was opened with (a null
     * baseline, from an older form, counts as unchanged). $fixed is for the admin and administrator accounts, whose
     * roles the form never offers to change.
     */
    public static function passwordSignInRoles($roles_shown, $fixed, $admin, $read_only, $base_admin, $base_read_only)
    {
        if ($roles_shown || $fixed) return array((int) $admin, (int) $read_only);
        $chose_admin = $base_admin !== null && (string) $admin !== (string) $base_admin;
        $chose_read_only = $base_read_only !== null && (string) $read_only !== (string) $base_read_only;
        return array($chose_admin ? (int) $admin : 0, $chose_read_only ? (int) $read_only : 1);
    }

    // ===== Finding the user =====

    /*
     * The live link for an identity: array('link_id', 'user_id') where the row's user_key equals its user's non-empty
     * identity_key, or false. With $lock, the link's and the user's rows are locked.
     */
    public function findLinked($issuer, $subject, $lock = false)
    {
        $stmt = $this->pdo->prepare("
            SELECT ui.id AS link_id, u.id AS user_id
            FROM user_identities AS ui
            JOIN users AS u ON u.id = ui.user_id
            WHERE ui.issuer = :issuer
              AND ui.subject = :subject
              AND u.identity_key <> ''
              AND BINARY ui.user_key = BINARY u.identity_key" . ($lock ? "
            FOR UPDATE" : ''));
        $stmt->bindValue('issuer', (string) $issuer, \PDO::PARAM_LOB);
        $stmt->bindValue('subject', (string) $subject, \PDO::PARAM_LOB);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: false;
    }

    // The user's live link for the configured issuer: array('link_id', 'subject', 'linked_time', 'last_used_time',
    // 'registration'), or false
    public function linkFor($user_id, $issuer, $lock = false)
    {
        $stmt = $this->pdo->prepare("
            SELECT ui.id AS link_id, ui.subject, ui.linked_time, ui.last_used_time, ui.registration
            FROM user_identities AS ui
            JOIN users AS u ON u.id = ui.user_id
            WHERE ui.user_id = :user_id
              AND ui.issuer = :issuer
              AND u.identity_key <> ''
              AND BINARY ui.user_key = BINARY u.identity_key" . ($lock ? "
            FOR UPDATE" : ''));
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->bindValue('issuer', (string) $issuer, \PDO::PARAM_LOB);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: false;
    }

    /*
     * The active users whose email address matches $email without regard to case only: the column's collation finds
     * the candidates (it also treats accented and unaccented letters as equal), then each is compared in PHP as
     * mb_strtolower() of the stored (sanitized) address against the same of the claim's sanitized form, so
     * jose@example.org never matches an account added for josé@example.org
     */
    public function usersWithEmail($email, $lock = false, $active_only = true)
    {
        $sanitized = (new Sanitize())->text($email);
        $stmt = $this->pdo->prepare("
            SELECT id, username, email_address, admin, `read_only`, active, password_sign_in, sso_allowed, ever_signed_in,
                sso_ever_linked, identity_key
            FROM users
            WHERE email_address = :email_address" . ($active_only ? "
              AND active = '1'" : '') . "
            ORDER BY id" . ($lock ? "
            FOR UPDATE" : ''));
        $stmt->bindValue('email_address', $sanitized, \PDO::PARAM_STR);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $want = mb_strtolower($sanitized, 'UTF-8');
        return array_values(array_filter($rows, function ($row) use ($want) {
            return mb_strtolower((string) $row['email_address'], 'UTF-8') === $want;
        }));
    }

    // Whether any user (active or not) has $email by the column's collation, which only refuses more (creating a user)
    public function emailTaken($email)
    {
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM users
            WHERE email_address = :email_address");
        $stmt->bindValue('email_address', (new Sanitize())->text($email), \PDO::PARAM_STR);
        $stmt->execute();
        $taken = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();
        return $taken;
    }

    /*
     * The one user linking by email may link this identity to, or null: linking by email is on, the email can be
     * trusted (trustedEmail()), exactly one active user has it, and that user isn't an administrator, is set to Allowed,
     * has never signed in, and has never been linked
     */
    public function emailCandidate($provider, $claims, $lock = false)
    {
        if ((int) ($provider['link_by_email'] ?? 0) !== 1) return null;
        $email = self::trustedEmail($provider, $claims);
        if ($email === null) return null;
        $users = $this->usersWithEmail($email, $lock);
        if (count($users) !== 1) return null;
        $user = $users[0];
        if ((int) $user['admin'] === 1 || (int) $user['sso_allowed'] !== 1 || (int) $user['ever_signed_in'] !== 0
            || (int) $user['sso_ever_linked'] !== 0 || (string) $user['identity_key'] === '') {
            return null;
        }
        return $user;
    }

    /*
     * What a sign-in with this identity would do, from one consistent read: array('kind' => 'linked', 'email', 'create',
     * or 'refused', 'user_id' => the user, or 0)
     */
    public function plan($provider, $issuer, $subject, $claims, $lock = false)
    {
        $linked = $this->findLinked($issuer, $subject, $lock);
        if ($linked) return array('kind' => 'linked', 'user_id' => (int) $linked['user_id']);
        $candidate = $this->emailCandidate($provider, $claims, $lock);
        if ($candidate) return array('kind' => 'email', 'user_id' => (int) $candidate['id']);
        if ((int) ($provider['create_users'] ?? 0) === 1) {
            $email = self::claimString($claims, 'email');
            if ($email !== null && $email !== '' && !$this->emailTaken(self::withoutFourByte($email))) return array('kind' => 'create', 'user_id' => 0);
        }
        return array('kind' => 'refused', 'user_id' => 0);
    }

    // The refusal for a provider account that's already linked to someone else, worded for a provider with no saved name too
    public static function alreadyLinkedMessage($provider)
    {
        $name = Sso::displayName($provider);
        return $name !== '' ? sprintf(_('That %s account is already linked to another DomainMOD user.'), $name)
            : _('That provider account is already linked to another DomainMOD user.');
    }

    // ===== Writing =====

    // The user's row with the columns single sign-on needs, locked
    public function lockUser($user_id, $session_username = null)
    {
        $stmt = $this->pdo->prepare("
            SELECT id, username, first_name, last_name, email_address, `password`, active, admin, `read_only`,
                two_factor_stamp AS stamp, password_sign_in, sso_allowed, ever_signed_in, sso_ever_linked, password_proven,
                identity_key, sso_link_code_hash, sso_link_code_until" . ($session_username !== null ? ",
                (username = :session_username) AS same_username" : '') . "
            FROM users
            WHERE id = :user_id
            FOR UPDATE");
        if ($session_username !== null) $stmt->bindValue('session_username', (string) $session_username, \PDO::PARAM_STR);
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row ?: false;
    }

    /*
     * Inserts the link for a locked user row, inside the caller's transaction (see "Writing a link"): first locks the
     * rows that could block the insert through the unique keys (the same issuer with the same subject or the same
     * user), deletes each one that's stale (its user is gone, or its user_key doesn't match), and refuses on a live one:
     * 'other_user' (the identity is linked to someone else) or 'other_subject' (the user already has a link for this
     * issuer). Returns the new link's id, or that refusal. A unique key clash from a link written at the same moment
     * throws, so the caller's transaction rolls back.
     */
    public function writeLink(array $user, $issuer, $subject, $registration, $used)
    {
        $stmt = $this->pdo->prepare("
            SELECT ui.id, ui.user_id, ui.subject, ui.user_key, u.id AS live_user, u.identity_key
            FROM user_identities AS ui
            LEFT JOIN users AS u ON u.id = ui.user_id
            WHERE ui.issuer = :issuer
              AND (ui.subject = :subject OR ui.user_id = :user_id)
            FOR UPDATE");
        $stmt->bindValue('issuer', (string) $issuer, \PDO::PARAM_LOB);
        $stmt->bindValue('subject', (string) $subject, \PDO::PARAM_LOB);
        $stmt->bindValue('user_id', (int) $user['id'], \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        $delete = $this->pdo->prepare("DELETE FROM user_identities WHERE id = :id");
        foreach ($rows as $row) {
            $live = $row['live_user'] !== null && (string) $row['identity_key'] !== ''
                && hash_equals((string) $row['identity_key'], (string) $row['user_key']);
            if (!$live) {
                // A stale row was never a working link, so removing it isn't an unlink
                $delete->bindValue('id', (int) $row['id'], \PDO::PARAM_INT);
                $delete->execute();
                continue;
            }
            if ((int) $row['user_id'] !== (int) $user['id']) return 'other_user';
            return 'other_subject';
        }

        $stamp = $this->time->stamp();
        $stmt = $this->pdo->prepare("
            INSERT INTO user_identities
            (user_id, user_key, issuer, subject, linked_time, last_used_time, registration)
            VALUES
            (:user_id, :user_key, :issuer, :subject, :linked_time, :last_used_time, :registration)");
        $stmt->bindValue('user_id', (int) $user['id'], \PDO::PARAM_INT);
        $stmt->bindValue('user_key', (string) $user['identity_key'], \PDO::PARAM_STR);
        $stmt->bindValue('issuer', (string) $issuer, \PDO::PARAM_LOB);
        $stmt->bindValue('subject', (string) $subject, \PDO::PARAM_LOB);
        $stmt->bindValue('linked_time', $stamp, \PDO::PARAM_STR);
        $stmt->bindValue('last_used_time', $used ? $stamp : Sso::NEVER, \PDO::PARAM_STR);
        $stmt->bindValue('registration', (int) $registration, \PDO::PARAM_INT);
        $stmt->execute();
        $link_id = (int) $this->pdo->lastInsertId();

        // The user has been linked (never cleared), and counts as having signed in, so they're never linked by email
        $stmt = $this->pdo->prepare("
            UPDATE users
            SET sso_ever_linked = '1',
                ever_signed_in = '1'
            WHERE id = :user_id");
        $stmt->bindValue('user_id', (int) $user['id'], \PDO::PARAM_INT);
        $stmt->execute();

        return $link_id;
    }

    /*
     * Sets a user's administrator and read-only flags from their groups, for a user without password sign-in, with a
     * new MFA stamp (so their other sessions end) when they change, recorded as the user's admin and read_only changes
     * under the history's sso source. Returns the user's stamp as the write leaves it.
     */
    public function applyRole(ChangeHistoryOperation $history_op, array $user, array $role)
    {
        list($admin, $read_only) = $role;
        if ((int) $user['admin'] === $admin && (int) $user['read_only'] === $read_only) return (string) $user['stamp'];
        $before = $history_op->capture('user', array((int) $user['id']), array('admin', 'read_only'));
        $stamp = (new TwoFactor())->newStamp();
        $stmt = $this->pdo->prepare("
            UPDATE users
            SET admin = :admin,
                `read_only` = :read_only,
                two_factor_stamp = :stamp,
                update_time = :update_time
            WHERE id = :user_id");
        $stmt->bindValue('admin', $admin, \PDO::PARAM_INT);
        $stmt->bindValue('read_only', $read_only, \PDO::PARAM_INT);
        $stmt->bindValue('stamp', $stamp, \PDO::PARAM_STR);
        $stmt->bindValue('update_time', $this->time->stamp(), \PDO::PARAM_STR);
        $stmt->bindValue('user_id', (int) $user['id'], \PDO::PARAM_INT);
        $stmt->execute();
        $history_op->compare($before);
        return $stamp;
    }

    // The first and last name for a new user (see "By creating the user"), each cut a whole character at a time until
    // its sanitized form is at most 50 characters
    public static function newUserNames($claims, $email)
    {
        $first = self::withoutFourByte(self::claimString($claims, 'given_name') ?? '');
        $last = self::withoutFourByte(self::claimString($claims, 'family_name') ?? '');
        if (trim($first) === '' || trim($last) === '') {
            $name = trim(self::withoutFourByte(self::claimString($claims, 'name') ?? ''));
            $space = strrpos($name, ' ');
            if ($name !== '' && $space !== false) {
                $first = trim(substr($name, 0, $space));
                $last = trim(substr($name, $space + 1));
            } else {
                $at = strrpos((string) $email, '@');
                $first = $at === false ? (string) $email : substr((string) $email, 0, $at);
                $last = '-';
            }
        }
        return array(self::cutSanitized(trim($first), 50), self::cutSanitized(trim($last), 50));
    }

    // $value cut a whole character at a time, before sanitizing, until its sanitized form is at most $max characters
    public static function cutSanitized($value, $max)
    {
        $sanitize = new Sanitize();
        $value = (string) $value;
        while ($value !== '' && mb_strlen($sanitize->text($value), 'UTF-8') > $max) {
            $value = mb_substr($value, 0, mb_strlen($value, 'UTF-8') - 1, 'UTF-8');
        }
        return $value;
    }

    // The username for a new user: ASCII letters, digits, dots, underscores, and hyphens from preferred_username (or the
    // email's local part), "user" when nothing is left, and a number added when it's taken or one Edit User treats
    // specially (admin and administrator)
    public function newUsername($claims, $email)
    {
        $source = self::claimString($claims, 'preferred_username');
        if ($source === null || $source === '') {
            $at = strrpos((string) $email, '@');
            $source = $at === false ? (string) $email : substr((string) $email, 0, $at);
        }
        $base = (string) preg_replace('/[^A-Za-z0-9._-]/', '', $source);
        if ($base === '') $base = 'user';
        $base = substr($base, 0, 30);
        $candidate = $base;
        for ($n = 2; $n < 10000; $n++) {
            if (!in_array(strtolower($candidate), array('admin', 'administrator'), true) && !$this->usernameTaken($candidate)) return $candidate;
            $suffix = '-' . $n;
            $candidate = substr($base, 0, 30 - strlen($suffix)) . $suffix;
        }
        return false;
    }

    protected function usernameTaken($username)
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM users WHERE username = :username");
        $stmt->bindValue('username', $username, \PDO::PARAM_STR);
        $stmt->execute();
        $taken = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();
        return $taken;
    }

    /*
     * Creates the user (the same rows Add User creates, users and user_settings with the system defaults), inside the
     * caller's transaction after the settings row is locked: read-only and not an administrator unless $role says
     * otherwise, created_by 0, Password Sign-In off, and a password nobody knows. Returns the new user's id, or a
     * refusal: 'email' (missing, too long once sanitized, or taken) or 'username'.
     */
    public function createUser(ChangeHistoryOperation $history_op, $claims, array $role)
    {
        $sanitize = new Sanitize();
        // (an address with characters that need four bytes is refused rather than stored without them, since it would
        // then be a different address)
        $email = self::claimString($claims, 'email') ?? '';
        $stored_email = $sanitize->text($email);
        if ($email === '' || self::withoutFourByte($email) !== $email || mb_strlen($stored_email, 'UTF-8') > 100
            || $this->emailTaken($email)) return 'email';
        $username = $this->newUsername($claims, $email);
        if ($username === false) return 'username';
        list($first_name, $last_name) = self::newUserNames($claims, $email);
        list($admin, $read_only) = $role;

        $user = new User();
        $stamp = $this->time->stamp();
        $stmt = $this->pdo->prepare("
            INSERT INTO users
            (first_name, last_name, username, email_address, `password`, new_password, admin, `read_only`, created_by,
             password_sign_in, sso_allowed, password_proven, ever_signed_in, identity_key, insert_time)
            VALUES
            (:first_name, :last_name, :username, :email_address, :password, '0', :admin, :read_only, '0', '0', '1', '0',
             '0', :identity_key, :insert_time)");
        $stmt->bindValue('first_name', $sanitize->text($first_name), \PDO::PARAM_STR);
        $stmt->bindValue('last_name', $sanitize->text($last_name), \PDO::PARAM_STR);
        $stmt->bindValue('username', $username, \PDO::PARAM_STR);
        $stmt->bindValue('email_address', $stored_email, \PDO::PARAM_STR);
        $stmt->bindValue('password', $user->generateHash($user->generatePassword(72)), \PDO::PARAM_STR);
        $stmt->bindValue('admin', (int) $admin, \PDO::PARAM_INT);
        $stmt->bindValue('read_only', (int) $read_only, \PDO::PARAM_INT);
        $stmt->bindValue('identity_key', Sso::newIdentityKey(), \PDO::PARAM_STR);
        $stmt->bindValue('insert_time', $stamp, \PDO::PARAM_STR);
        $stmt->execute();
        $user_id = (int) $this->pdo->lastInsertId('id');
        $history_op->created('user', $user_id);

        $stmt = $this->pdo->prepare("
            INSERT INTO user_settings
            (user_id, default_currency, default_category_domains, default_category_ssl, default_dns, default_host,
             default_ip_address_domains, default_ip_address_ssl, default_owner_domains, default_owner_ssl, default_registrar,
             default_registrar_account, default_ssl_provider, default_ssl_provider_account, default_ssl_type, dark_mode,
             insert_time)
            SELECT :user_id, 'USD', s.default_category_domains, s.default_category_ssl, s.default_dns, s.default_host,
                s.default_ip_address_domains, s.default_ip_address_ssl, s.default_owner_domains, s.default_owner_ssl,
                s.default_registrar, s.default_registrar_account, s.default_ssl_provider, s.default_ssl_provider_account,
                s.default_ssl_type, '2', :insert_time
            FROM settings AS s
            LIMIT 1");
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->bindValue('insert_time', $stamp, \PDO::PARAM_STR);
        $stmt->execute();
        $history_op->created('user_set', $this->pdo->lastInsertId('id'));

        if (Hosting::isAvailable($this->pdo)) {
            $stmt = $this->pdo->prepare("
                UPDATE user_settings AS us, settings AS s
                SET us.default_category_hosting = s.default_category_hosting,
                    us.default_ip_address_hosting = s.default_ip_address_hosting,
                    us.default_owner_hosting = s.default_owner_hosting,
                    us.default_hosting_provider_account = s.default_hosting_provider_account,
                    us.default_hosting_type = s.default_hosting_type
                WHERE us.user_id = :user_id");
            $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
            $stmt->execute();
        }

        return $user_id;
    }

    // ===== The sign-in =====

    /*
     * Signs in with a checked identity (the callback, step 6 onward): one transaction that starts its Change History
     * action, locks the settings row, the provider's row, and the user's, checks single sign-on is still on with the
     * pending entry's revision, restore generation, and redirect URI, and then signs in a linked user, links by email,
     * or creates a user, setting roles from groups where they apply and copying the provider's registration onto the
     * link used. Returns array('ok' => true, 'user' => the user's row as the transaction left it, 'db_version',
     * 'csrf_token', 'revision', 'how' => 'linked', 'email', or 'create'), or array('ok' => false, 'message', 'reason').
     */
    public function signIn(array $pending, array $verified)
    {
        // A refusal, with the account it was for once one was found ($failed_user, set before the refusals that know it),
        // as user_id and username, for the Sign-in Log
        $failed_user = null;
        $failed = function ($reason, $message = null) use (&$failed_user) {
            return array('ok' => false, 'reason' => $reason, 'message' => $message ?? _('Single sign-on failed.'),
                'user_id' => is_array($failed_user) ? (int) $failed_user['id'] : 0,
                'username' => is_array($failed_user) ? (string) $failed_user['username'] : '');
        };
        $no_access = _('Single sign-on failed. Ask your administrator to give you access.');

        $provider = Sso::provider($this->pdo);
        if (!$provider) return $failed('unavailable');
        $issuer = (string) $provider['issuer'];
        $subject = (string) $verified['subject'];
        $claims = $verified['claims'];

        // Found first without locks, so the history's action can start as that user
        $plan = $this->plan($provider, $issuer, $subject, $claims);
        if ($plan['kind'] === 'refused') return $failed('no_user', $no_access);

        $this->pdo->beginTransaction();
        try {
            $history_op = (new ChangeHistory($this->pdo))->start(ChangeHistory::SOURCE_SSO, $plan['user_id']);

            $settings = Sso::lockSettings($this->pdo);
            $locked_provider = Sso::lockProvider($this->pdo);
            if (!$locked_provider || (int) $locked_provider['active'] !== 1 || (int) $locked_provider['revision'] !== (int) $pending['revision']
                || !RestoreGeneration::matches($pending['generation'] ?? '') || !is_array($settings)
                || Sso::httpsProblem($settings['full_url']) !== ''
                || !hash_equals(Sso::redirectUri($settings['full_url']), (string) $pending['redirect_uri'])) {
                $this->pdo->rollBack();
                return $failed('changed');
            }

            $locked_plan = $this->plan($locked_provider, $issuer, $subject, $claims, true);
            if ($locked_plan !== $plan) {
                $this->pdo->rollBack();
                return $failed('raced');
            }

            $role = (int) $locked_provider['group_roles'] === 1 ? self::groupRole($locked_provider, $claims) : null;
            if ($role === 'bad' || $role === 'none') {
                // The account the identity found, linked or by email address, for the Sign-in Log
                if ($plan['user_id'] > 0) $failed_user = $this->lockUser($plan['user_id']) ?: null;
                $this->pdo->rollBack();
                return $failed('groups_' . $role, $no_access);
            }

            $registration = (int) $locked_provider['registration'];
            if ($plan['kind'] === 'create') {
                $create_role = self::creationRole($locked_provider, $claims, $role);
                if ($create_role === null) {
                    $this->pdo->rollBack();
                    return $failed('no_user', $no_access);
                }
                $user_id = $this->createUser($history_op, $claims, $create_role);
                if (!is_int($user_id)) {
                    $this->pdo->rollBack();
                    return $failed('create_' . $user_id, $user_id === 'email'
                        ? _('Single sign-on failed, because your account has no email address DomainMOD can use. Ask your administrator to add you.')
                        : $no_access);
                }
                $user = $this->lockUser($user_id);
                $link = $this->writeLink($user, $issuer, $subject, $registration, true);
                if (!is_int($link)) {
                    $this->pdo->rollBack();
                    return $failed('link_' . $link);
                }
                $history_op->event('user', $user_id, 'sso_linked', 'linked');
            } else {
                $user = $this->lockUser($plan['user_id']);
                $failed_user = $user ?: null;
                if (!$user || (string) $user['active'] !== '1' || (int) $user['sso_allowed'] !== 1) {
                    $this->pdo->rollBack();
                    return $failed('not_allowed', $no_access);
                }
                if ($plan['kind'] === 'email') {
                    $link = $this->writeLink($user, $issuer, $subject, $registration, true);
                    if (!is_int($link)) {
                        $this->pdo->rollBack();
                        return $failed('link_' . $link, $link === 'other_user'
                            ? self::alreadyLinkedMessage($locked_provider) : null);
                    }
                    $history_op->event('user', (int) $user['id'], 'sso_linked', 'linked');
                } else {
                    $stmt = $this->pdo->prepare("
                        UPDATE user_identities
                        SET last_used_time = :last_used_time,
                            registration = :registration
                        WHERE issuer = :issuer
                          AND subject = :subject
                          AND user_id = :user_id");
                    $stmt->bindValue('last_used_time', $this->time->stamp(), \PDO::PARAM_STR);
                    $stmt->bindValue('registration', $registration, \PDO::PARAM_INT);
                    $stmt->bindValue('issuer', $issuer, \PDO::PARAM_LOB);
                    $stmt->bindValue('subject', $subject, \PDO::PARAM_LOB);
                    $stmt->bindValue('user_id', (int) $user['id'], \PDO::PARAM_INT);
                    $stmt->execute();
                    // (ever_signed_in is sign-in bookkeeping, as last_used_time is)
                    $stmt = $this->pdo->prepare("UPDATE users SET ever_signed_in = '1' WHERE id = :user_id AND ever_signed_in = '0'");
                    $stmt->bindValue('user_id', (int) $user['id'], \PDO::PARAM_INT);
                    $stmt->execute();
                }
                // Group roles never touch a user with password sign-in, so the break-glass administrators are set by hand
                if ($role !== null && (int) $user['password_sign_in'] === 0) $this->applyRole($history_op, $user, self::ROLES[$role]);
            }

            $user = $this->lockUser($user['id']);
            $history_op->finish();
            $csrf_token = bin2hex(random_bytes(32));
            $this->pdo->commit();

            return array('ok' => true, 'user' => $user, 'db_version' => $settings['db_version'], 'csrf_token' => $csrf_token,
                'revision' => (int) $locked_provider['revision'], 'how' => $plan['kind'], 'provider' => $locked_provider);

        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            (new Log('class.ssoidentity'))->error('A single sign-on sign-in could not be saved', array('Error' => get_class($e)));
            return $failed('error');
        }
    }

    // ===== Link codes =====

    // The stored form of a link code: SHA-256 over the code with the user's identity_key, MFA stamp, and the restore
    // generation, so a code made before an MFA reset, a stamp change, or a restore never matches again
    public static function codeHash($code, $identity_key, $stamp, $generation)
    {
        return hash('sha256', (string) $code . "\n" . (string) $identity_key . "\n" . (string) $stamp . "\n" . (string) $generation);
    }

    // Whether $code is a link code in the form Make Link Code makes (the base64url form of 32 random bytes)
    public static function codeLooksRight($code)
    {
        return is_string($code) && preg_match('/^[A-Za-z0-9_-]{43}$/', $code) === 1;
    }

    // Whether $code matches a user row's stored code, unexpired, under the current restore generation
    public static function codeMatches(array $user, $code, $now = null)
    {
        $now = $now ?? time();
        $generation = RestoreGeneration::current();
        if ($generation === null || !self::codeLooksRight($code) || (string) $user['sso_link_code_hash'] === '') return false;
        $until = strtotime((string) $user['sso_link_code_until'] . ' UTC');
        if ($until === false || $until <= $now) return false;
        return hash_equals((string) $user['sso_link_code_hash'], self::codeHash($code, $user['identity_key'], $user['stamp'], $generation));
    }

    // Whether $code is still the user's live link code, by the same checks sso/link.php makes (an active user set to
    // Allowed, and codeMatches()), so Edit User never shows an address that a newer code or a reset has replaced
    public function codeIsLive($user_id, $code)
    {
        $stmt = $this->pdo->prepare("
            SELECT active, sso_allowed, identity_key, two_factor_stamp AS stamp, sso_link_code_hash, sso_link_code_until
            FROM users
            WHERE id = :user_id");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $user = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $user && (string) $user['active'] === '1' && (int) $user['sso_allowed'] === 1 && self::codeMatches($user, $code);
    }

    // ===== The confirmed link =====

    /*
     * Writes a confirmed link (the confirming POST on sso/link.php): one transaction that starts its Change History
     * action as the user's own (source account), locks the settings row, the provider's row, and the user's, and checks
     * single sign-on is still on with the entry's revision, restore generation, and redirect URI, the user is still set
     * to Allowed, and, for a Settings -> Security link, that the session is still the user's with the same password
     * hash and stamp and may sign in with a password now, or, for a link code, that the code still matches (and is
     * then cleared). Returns array('ok' => true) or array('ok' => false, 'message').
     */
    public function confirm(array $entry, array $session)
    {
        $failed = function ($reason, $message = null) {
            return array('ok' => false, 'reason' => $reason, 'message' => $message ?? _('Single sign-on failed.'));
        };
        $user_id = (int) $entry['user_id'];

        $this->pdo->beginTransaction();
        try {
            $history_op = (new ChangeHistory($this->pdo))->start(ChangeHistory::SOURCE_ACCOUNT, $user_id);
            $settings = Sso::lockSettings($this->pdo);
            $provider = Sso::lockProvider($this->pdo);
            if (!$provider || (int) $provider['active'] !== 1 || (int) $provider['revision'] !== (int) $entry['revision']
                || !RestoreGeneration::matches($entry['generation'] ?? '') || !is_array($settings)
                || Sso::httpsProblem($settings['full_url']) !== ''
                || !hash_equals(Sso::redirectUri($settings['full_url']), (string) $entry['redirect_uri'])
                || !hash_equals((string) $provider['issuer'], (string) $entry['issuer'])) {
                $this->pdo->rollBack();
                return $failed('changed');
            }

            // (for a link from Settings -> Security, the session's username compared too, see Sso::sessionStillValid())
            $user = $this->lockUser($user_id, $entry['purpose'] === 'link' ? (string) ($session['s_username'] ?? '') : null);
            if (!$user || (string) $user['active'] !== '1' || (int) $user['sso_allowed'] !== 1) {
                $this->pdo->rollBack();
                return $failed('not_allowed');
            }

            if ($entry['purpose'] === 'link') {
                $locked = array('id' => $user['id'], 'active' => $user['active'], 'password' => $user['password'], 'stamp' => $user['stamp'],
                    'same_username' => $user['same_username'] ?? '0');
                if (!hash_equals((string) $user['password'], (string) $entry['password_hash'])
                    || !hash_equals((string) $user['stamp'], (string) $entry['stamp'])
                    || Sso::sessionStillValid($this->pdo, $session, $settings, $provider, $locked) !== ''
                    || Sso::isSsoSession($session)
                    || Sso::passwordRefusal($this->pdo, $settings, $provider, $user) !== '') {
                    $this->pdo->rollBack();
                    return $failed('session');
                }
            } elseif ($entry['purpose'] === 'link_code') {
                if (!self::codeMatches($user, $entry['code'] ?? '')) {
                    $this->pdo->rollBack();
                    return $failed('code', _('This link code has expired or been replaced, so nothing was linked. Ask your administrator for a new one.'));
                }
                $signed_in_as = (int) ($session['s_user_id'] ?? 0);
                if (($session['s_is_logged_in'] ?? 0) == 1 && $signed_in_as !== $user_id) {
                    $this->pdo->rollBack();
                    return $failed('session');
                }
            } else {
                $this->pdo->rollBack();
                return $failed('purpose');
            }

            $link = $this->writeLink($user, $provider['issuer'], $entry['subject'], 0, false);
            if (!is_int($link)) {
                $this->pdo->rollBack();
                return $failed('link_' . $link, $link === 'other_user'
                    ? self::alreadyLinkedMessage($provider)
                    : _('This account is already linked. An administrator can unlink it on Administration -> Users first.'));
            }
            $stmt = $this->pdo->prepare("
                UPDATE users
                SET sso_link_code_hash = '',
                    sso_link_code_until = :never
                WHERE id = :user_id");
            $stmt->bindValue('never', Sso::NEVER, \PDO::PARAM_STR);
            $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
            $stmt->execute();
            $history_op->event('user', $user_id, 'sso_linked', 'linked');
            $history_op->finish();
            $this->pdo->commit();
            return array('ok' => true);

        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            (new Log('class.ssoidentity'))->error('A single sign-on link could not be saved', array('Error' => get_class($e)));
            return $failed('error');
        }
    }

} //@formatter:on
