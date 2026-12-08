<?php
/**
 * /classes/DomainMOD/ForSalePublish.php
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
 * For Sale publishing (PROFIT-LOSS-PLAN.local.md, section 18): the Publish the For Sale Page task (ForSalePublishTask)
 * and Administration -> For Sale Publishing's Publish Now upload the For Sale page, exactly the bytes Download Page
 * gives (ForSaleList::build()), to one file on the user's own server, over SFTP or FTPS (see ForSalePublishTransport).
 *
 * The settings are one row in for_sale_publish, with the password and SFTP private key saved like every other
 * credential (SecretBox, through KeyState::writer()). The table is a runtime table (ChangeHistory::RUNTIME_TABLES):
 * backups hold none of its rows, and every restore empties it, so publishing is off after a restore until an
 * administrator sets it up again, and no backup ever carries another server's sign-in details.
 *
 * Every connection goes through OutboundGuard's ADMIN_PUBLISH rule first and then uses only the checked addresses, with
 * one 60-second budget for the lookup, connecting, signing in, and the transfer. For SFTP, the server's host key is
 * compared with the one an administrator confirmed before anything about the account is sent. Only the one remote file
 * is ever written, in place: a path that's a folder, a link, or a file that isn't the For Sale page (its first line
 * isn't MARKER) is refused, unless the administrator ticks Replace the Existing File, or the file is one this task
 * started writing and didn't finish (attempt_revision, which holds the destination_revision it was writing under).
 *
 * Revisions: config_revision is raised by every settings save, and a run saves its result only while it's unchanged,
 * so an upload to an old destination never makes a new one look current. destination_revision is raised by a save
 * that changes the protocol, host, port, username, or path, or by confirming a different host key.
 */
class ForSalePublish
{
    const AVAILABLE_FROM = '5.01.0';
    const TABLE = 'for_sale_publish';
    const ROW_ID = 1;
    const TASK_SLUG = 'publish-for-sale';
    // The task's description as the database stores it (ForSalePublishTask::description() has the same text inside _())
    const TASK_DESCRIPTION = 'Uploads the For Sale page to your own server whenever it changes, once publishing is set up and switched on in Administration -> For Sale Publishing.';

    // The protocols, each with its usual port
    const PROTOCOLS = array('sftp' => 22, 'ftps' => 21, 'ftps_implicit' => 990);

    const BUDGET = 60;          // seconds for one connection: the lookup, connecting, signing in, and the transfer
    const CONNECT_LIMIT = 10;   // seconds to open the connection
    const HEAD_BYTES = 64;      // how much of an existing file is read to find the marker

    const MAX_HOST = 255;
    const MAX_USERNAME = 255;
    const MAX_PATH = 1024;
    const MAX_PASSWORD = 1000;
    const MAX_KEY = 16384;

    // A run's outcomes, as last_outcome stores them
    const PUBLISHED = 'published';
    const UNCHANGED = 'unchanged';
    const FAILED = 'failed';

    // What the settings form shows and saves, fingerprinted for the form (see readMark()). Never the password or private
    // key, whose hash in the page would let anyone who can read it test guesses offline: every save that changes them
    // raises config_revision, which is in the mark.
    const MARK_COLUMNS = array('enabled', 'protocol', 'host', 'port', 'username', 'auth', 'host_key', 'remote_path',
        'replace_existing', 'config_revision');

    // The reasons a failure isn't worth retrying in the same slot, since only an administrator can fix them
    const NO_RETRY = array('not_set_up', 'host_key_new', 'host_key_changed', 'sign_in', 'bad_key', 'unreadable', 'not_ours',
        'not_a_file', 'folder_missing', 'not_allowed', 'write_refused', 'no_tls', 'server_problem', 'demo');

    // Whether the database has the table, by connection (see isAvailable())
    protected static $available = array();

    protected $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /*
     * Whether the database has For Sale publishing: settings.db_version is AVAILABLE_FROM or later, the table is there,
     * and the For Sale List's columns are (DomainInvesting). Worked out once per request for each connection. A query
     * that fails answers false without keeping it, or, with $strict (the Task Scheduler's checks), throws.
     */
    public static function isAvailable($pdo = null, $strict = false)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }
        if (!is_object($pdo)) return false;
        $key = spl_object_id($pdo);
        if (isset(self::$available[$key])) return self::$available[$key];
        try {
            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
            $available = $version !== '' && version_compare($version, self::AVAILABLE_FROM, '>=') && self::tableExists($pdo)
                && DomainInvesting::isAvailable($pdo);
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }
        return self::$available[$key] = $available;
    }

    // Forgets what isAvailable() worked out (after the database update or a restore, and for tests)
    public static function resetAvailable()
    {
        self::$available = array();
    }

    public static function tableExists(\PDO $pdo)
    {
        return (int) $pdo->query("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = '" . self::TABLE . "'")->fetchColumn() === 1;
    }

    // The table, created empty (its one row is added by the first save, see ensureRow())
    public static function tableSql()
    {
        $u = "INT(10) UNSIGNED NOT NULL DEFAULT '0'";
        $t = "DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'";
        $v = function ($length, $default = '') {
            return "VARCHAR(" . $length . ") CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '" . $default . "'";
        };
        $text = "TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL";
        return "
            CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                `enabled` TINYINT(1) NOT NULL DEFAULT '0',
                `protocol` " . $v(15, 'sftp') . ",
                `host` " . $v(self::MAX_HOST) . ",
                `port` $u,
                `username` " . $v(self::MAX_USERNAME) . ",
                `auth` " . $v(10, 'password') . ",
                `password` $text,
                `private_key` $text,
                `host_key` " . $v(150) . ",
                `pending_host_key` " . $v(150) . ",
                `pending_revision` $u,
                `remote_path` " . $v(self::MAX_PATH) . ",
                `replace_existing` TINYINT(1) NOT NULL DEFAULT '0',
                `config_revision` $u,
                `destination_revision` $u,
                `attempt_revision` $u,
                `last_time` $t,
                `last_outcome` " . $v(20) . ",
                `last_error` " . $v(30) . ",
                `last_hash` " . $v(64) . ",
                `last_hash_revision` $u,
                `last_published` $t,
                `insert_time` $t,
                `update_time` $t,
                PRIMARY KEY  (`id`)
            ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci";
    }

    /*
     * The restore's cleanup (see RestoreRecovery::cleanup()): the table is dropped (backups hold none of its rows, but a
     * hand-made dump could), and for a restored database of AVAILABLE_FROM or later, created again empty, with the
     * task's row added if the restored scheduler doesn't have it. An older database is left to the next Upgrade
     * Database. Running it twice changes nothing more. A database error throws, as the other recovery steps' do.
     */
    public static function restoreCleanup(\PDO $pdo, $restored_version)
    {
        $pdo->exec("DROP TABLE IF EXISTS `" . self::TABLE . "`");
        if ($restored_version !== null && version_compare((string) $restored_version, self::AVAILABLE_FROM, '>=')) {
            $pdo->exec(self::tableSql());
            self::addTaskRow($pdo);
        }
        self::resetAvailable();
    }

    /*
     * The Publish the For Sale Page task's row, added (on, sorted last) when the scheduler doesn't have it. The check
     * is a locking read in a transaction (its own, at REPEATABLE READ so its next-key locks hold even on a server whose
     * default is READ COMMITTED, as Csv does, unless the caller's is open), so two requests adding it at once can't both
     * find it missing.
     */
    public static function addTaskRow(\PDO $pdo)
    {
        if ($pdo->query("SHOW TABLES LIKE 'scheduler'")->fetchColumn() === false) return;
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
            $pdo->beginTransaction();
        }
        try {
            self::insertTaskRow($pdo);
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    protected static function insertTaskRow(\PDO $pdo)
    {
        $count = (int) $pdo->query("
            SELECT COUNT(*)
            FROM scheduler
            WHERE slug = '" . self::TASK_SLUG . "'
            FOR UPDATE")->fetchColumn();
        if ($count > 0) return;
        $stmt = $pdo->prepare("
            INSERT INTO scheduler
            (`name`, description, `interval`, expression, slug, sort_order, is_running, active, `timezone`, next_run,
             insert_time)
             VALUES
            ('Publish the For Sale Page', :description, 'Every 10 Minutes', '*/10 * * * *', '" . self::TASK_SLUG . "', '145',
             '0', '1', 'UTC', :next_run, :insert_time)");
        $stmt->bindValue('description', self::TASK_DESCRIPTION, \PDO::PARAM_STR);
        $stmt->bindValue('next_run', (new Scheduler())->getNextRun('*/10 * * * *', 'UTC'), \PDO::PARAM_STR);
        $stmt->bindValue('insert_time', gmdate('Y-m-d H:i:s'), \PDO::PARAM_STR);
        $stmt->execute();
    }

    // The task's row id, with the row added back first when it's missing (such as one deleted by hand), as a restore's
    // cleanup does, so the pages always have its lock to take
    public static function ensureTaskId(\PDO $pdo)
    {
        $id = self::taskId($pdo);
        if ($id > 0) return $id;
        self::addTaskRow($pdo);
        return self::taskId($pdo);
    }

    // The task's row id, or 0 when the scheduler doesn't have it
    public static function taskId(\PDO $pdo)
    {
        $stmt = $pdo->prepare("
            SELECT id
            FROM scheduler
            WHERE slug = :slug");
        $stmt->bindValue('slug', self::TASK_SLUG, \PDO::PARAM_STR);
        $stmt->execute();
        $id = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $id;
    }

    // ---------------------------------------------------------------- the settings

    // The settings row, or null before the first save. $for_update locks it (inside the caller's transaction).
    public static function row(\PDO $pdo, $for_update = false)
    {
        $row = $pdo->query("
            SELECT *
            FROM `" . self::TABLE . "`
            WHERE id = " . self::ROW_ID . ($for_update ? "
            FOR UPDATE" : ""))->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    // Adds the settings row when it isn't there yet (inside the caller's transaction)
    protected static function ensureRow(\PDO $pdo, $stamp)
    {
        $stmt = $pdo->prepare("
            INSERT IGNORE INTO `" . self::TABLE . "`
            (id, protocol, port, password, private_key, config_revision, destination_revision, insert_time, update_time)
            VALUES
            (" . self::ROW_ID . ", 'sftp', 22, '', '', 1, 1, :insert_time, :update_time)");
        $stmt->bindValue('insert_time', $stamp, \PDO::PARAM_STR);
        $stmt->bindValue('update_time', $stamp, \PDO::PARAM_STR);
        $stmt->execute();
    }

    /*
     * A fingerprint of what the settings form shows and saves (null for no row yet), which the form carries, so a save
     * can tell the settings changed after the form was shown (such as another administrator's save, or Replace the
     * Existing File clearing itself after an upload) and never puts older values back
     */
    public static function readMark($row)
    {
        if (!is_array($row)) return hash('sha256', 'none');
        $parts = array();
        foreach (self::MARK_COLUMNS as $column) $parts[] = (string) ($row[$column] ?? '');
        return hash('sha256', json_encode($parts));
    }

    // Whether the protocol is SFTP (the only one with a host key and a private key)
    public static function isSftp($protocol)
    {
        return (string) $protocol === 'sftp';
    }

    // The saved password or private key, opened (a SecretValue)
    public static function secret(array $row, $column)
    {
        return SecretBox::open((string) ($row[$column] ?? ''), SecretBox::context(self::TABLE, $column, self::ROW_ID));
    }

    // The column holding the sign-in secret the row uses
    public static function secretColumn(array $row)
    {
        return self::isSftp($row['protocol'] ?? '') && (string) ($row['auth'] ?? '') === 'key' ? 'private_key' : 'password';
    }

    /*
     * What stops a run before it connects: '' (nothing), not_set_up (a setting is missing), or, for SFTP, host_key_new
     * (no host key confirmed yet, see confirmKey())
     */
    public static function setupProblem(array $row, $need_host_key = true)
    {
        if ((string) $row['host'] === '' || (string) $row['username'] === '' || (string) $row['remote_path'] === ''
            || !isset(self::PROTOCOLS[(string) $row['protocol']]) || (int) $row['port'] < 1
            || (string) $row[self::secretColumn($row)] === '') {
            return 'not_set_up';
        }
        if ($need_host_key && self::isSftp($row['protocol']) && (string) $row['host_key'] === '') return 'host_key_new';
        return '';
    }

    /*
     * The remote path's problem, or '' when it's usable: an absolute path ending in a file name with .html or .htm, at
     * most MAX_PATH bytes of UTF-8 a utf8 column can hold (no character that needs four bytes), with no control
     * character, backslash, or wildcard (* ? [ ]), no empty, . or .. part, and a file name that doesn't start with a dot
     */
    public static function pathProblem($path)
    {
        $message = _('Enter the full path of the file on the server, starting with / and ending in .html or .htm, such as /home/me/public_html/domains.html. It can\'t contain .. parts, wildcards, or backslashes, and the file\'s name can\'t start with a dot.');
        $path = (string) $path;
        if ($path === '' || $path[0] !== '/' || strlen($path) > self::MAX_PATH || !mb_check_encoding($path, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f\\\\*?\[\]]|[\x{80}-\x{9f}]|[\x{10000}-\x{10FFFF}]/u', $path)) {
            return $message;
        }
        $parts = explode('/', substr($path, 1));
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') return $message;
        }
        // (a name starting with a dot is left out of an FTP folder's listing, which is how a missing file is confirmed)
        if (!preg_match('/^[^.].*\.html?$/i', end($parts))) return $message;
        return '';
    }

    // The folder a valid path's file is in ('/' for one at the top)
    public static function folderOf($path)
    {
        $folder = substr((string) $path, 0, (int) strrpos((string) $path, '/'));
        return $folder === '' ? '/' : $folder;
    }

    /*
     * A host key as phpseclib gives it ("type base64") as "type SHA256:fingerprint", the type read from the key itself,
     * the fingerprint as OpenSSH's ssh-keygen -l shows it (unpadded base64 of the SHA-256 of the key), or '' when it
     * can't be read
     */
    public static function fingerprint($key_line)
    {
        $parts = explode(' ', trim((string) $key_line));
        $blob = base64_decode(end($parts), true);
        if (!is_string($blob) || strlen($blob) < 4) return '';
        $length = unpack('N', substr($blob, 0, 4))[1];
        $type = substr($blob, 4, $length);
        if ($length < 1 || $length > 60 || strlen($type) !== $length || !preg_match('/^[a-z0-9@.-]+$/', $type)) return '';
        return $type . ' SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    // A stored "type SHA256:fingerprint" key's type
    public static function keyType($host_key)
    {
        $parts = explode(' ', (string) $host_key, 2);
        return count($parts) === 2 ? $parts[0] : '';
    }

    // A value that needs a character outside a utf8 column (four bytes in UTF-8), or isn't UTF-8
    protected static function fourByte($value)
    {
        return !mb_check_encoding((string) $value, 'UTF-8') || preg_match('/[\x{10000}-\x{10FFFF}]/u', (string) $value) === 1;
    }

    /*
     * The settings form's own checks, before the save's transaction (OutboundGuard::saveCheck() can wait on DNS).
     * $input holds the posted fields: enabled, protocol, host, port (its raw text, blank for the protocol's usual port),
     * username, auth, password, private_key (typed, '' to keep the saved one), and remote_path, replace_existing.
     * $saved is the saved row, or null. Returns array('values' => the cleaned values, 'errors' => field name =>
     * message, 'page_error', 'warning').
     */
    public static function validate(array $input, $saved = null)
    {
        $errors = array();
        $text = function ($name) use ($input) {
            return is_scalar($input[$name] ?? null) ? trim((string) $input[$name]) : '';
        };
        $values = array('enabled' => (int) ($input['enabled'] ?? 0) === 1 ? 1 : 0, 'protocol' => $text('protocol'),
            'host' => $text('host'), 'username' => $text('username'), 'auth' => $text('auth'),
            'password' => is_string($input['password'] ?? null) ? $input['password'] : '',
            'private_key' => is_string($input['private_key'] ?? null) ? trim(str_replace(array("\r\n", "\r"), "\n", $input['private_key'])) : '',
            'remote_path' => $text('remote_path'), 'replace_existing' => (int) ($input['replace_existing'] ?? 0) === 1 ? 1 : 0);
        $page_error = '';
        $warning = '';

        if (!isset(self::PROTOCOLS[$values['protocol']])) {
            $errors['new_protocol'] = _('Choose SFTP or FTPS.');
            $values['protocol'] = 'sftp';
        }
        if (!self::isSftp($values['protocol']) || !in_array($values['auth'], array('password', 'key'), true)) $values['auth'] = 'password';

        $port_text = $text('port');
        $port = $port_text === '' ? self::PROTOCOLS[$values['protocol']] : OutboundGuard::portFromText($port_text);
        if ($port === null) $errors['new_port'] = _('Enter a port from 1 to 65535.');
        $values['port'] = (int) $port;

        // With publishing off, the saved server needn't pass the outbound rules again, so it can always be switched off
        // (its connections are still checked when they're made)
        $kept = $values['enabled'] === 0 && is_array($saved) && $values['host'] === (string) $saved['host']
            && $values['protocol'] === (string) $saved['protocol'] && (int) $port === (int) $saved['port'];

        if ($values['host'] === '') {
            if ($values['enabled'] === 1) $errors['new_host'] = _("Enter the server's host name or IP address.");
        } elseif ($kept) {
            // checked when it was saved, and again on every connection
        } elseif (self::fourByte($values['host'])) {
            $errors['new_host'] = _("This destination isn't allowed. Enter a different host name or IP address.");
        } else {
            $check = OutboundGuard::saveCheck($values['host'], $port, OutboundGuard::ADMIN_PUBLISH, self::MAX_HOST);
            $values['host'] = $check['host'];
            if ($check['host_error'] !== '') $errors['new_host'] = $check['host_error'];
            if ($check['port_error'] !== '' && !isset($errors['new_port'])) $errors['new_port'] = $check['port_error'];
            $page_error = $check['page_error'];
            $warning = $check['warning'];
        }

        if ($values['username'] === '') {
            if ($values['enabled'] === 1) $errors['new_username'] = _('Enter the username.');
        } elseif (mb_strlen($values['username'], 'UTF-8') > self::MAX_USERNAME || self::fourByte($values['username'])
            || preg_match('/[\x00-\x1f\x7f]/', $values['username'])) {
            // TRANSLATORS: %s is a number of characters
            $errors['new_username'] = sprintf(ngettext('This can be at most %s character, without emoji.',
                'This can be at most %s characters, without emoji.', self::MAX_USERNAME), self::MAX_USERNAME);
        }

        if ($values['password'] !== '' && (mb_strlen($values['password'], 'UTF-8') > self::MAX_PASSWORD || self::fourByte($values['password'])
            || preg_match('/[\x00-\x1f\x7f]/', $values['password']) || strpos($values['password'], SecretBox::PREFIX) === 0)) {
            // TRANSLATORS: %1$s is a number of characters, and %2$s is the text the password can't start with
            $errors['new_password'] = sprintf(ngettext("The password can be at most %1\$s character, without emoji or line breaks, and can't start with %2\$s.",
                "The password can be at most %1\$s characters, without emoji or line breaks, and can't start with %2\$s.", self::MAX_PASSWORD),
                number_format(self::MAX_PASSWORD), '&lt;enc1&gt;');
        }

        if ($values['private_key'] !== '') {
            if (strlen($values['private_key']) > self::MAX_KEY || self::fourByte($values['private_key'])
                || strpos($values['private_key'], SecretBox::PREFIX) === 0 || !self::keyReadable($values['private_key'])) {
                $errors['new_private_key'] = _('Paste a private key without a passphrase, in OpenSSH, PuTTY, or PEM format.');
            }
        }

        if ($values['remote_path'] === '') {
            if ($values['enabled'] === 1) $errors['new_remote_path'] = self::pathProblem('');
        } else {
            $problem = self::pathProblem($values['remote_path']);
            if ($problem !== '') $errors['new_remote_path'] = $problem;
        }

        return array('values' => $values, 'errors' => $errors, 'page_error' => $page_error, 'warning' => $warning);
    }

    // Whether a private key can be read without a passphrase
    public static function keyReadable($key)
    {
        try {
            \phpseclib3\Crypt\PublicKeyLoader::loadPrivateKey((string) $key);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /*
     * Whether the signed-in administrator can still act, checked on locked rows inside the caller's transaction (the
     * settings row, and single sign-on's provider row where its table exists, as every administration write does, see
     * Sso::actorProblem()): '' when they can, or the message to show
     */
    public static function actorProblem(\PDO $pdo, array $session)
    {
        list($settings, $provider) = Sso::lockForAdmin($pdo);
        return Sso::actorProblem($pdo, $session, $settings, $provider) === '' ? '' : LastAdministrator::actorMessage();
    }

    /*
     * Saves the settings validate() cleaned, in one transaction that takes the settings row lock first
     * (KeyState::writer(), for the credentials), checks the acting administrator again on the locked rows, then locks
     * this table's row. A change of protocol, host, or port clears the confirmed host key and needs the password or
     * private key typed again (or removed), so a saved credential is never sent to a server it wasn't entered for, and
     * on such a change the saved credential the new settings don't use is cleared. Returns array('errors' => field name
     * => message, 'saved' => whether it was, 'problem' => '' or why the administrator can't act, 'changed' => whether
     * the settings changed after the form was shown, which saves nothing, 'replace_cleared' => whether a ticked Replace
     * the Existing File was turned off because the destination or the sign-in changed). $read is the form's readMark(). A credential
     * that can't be stored is a field error. A database error throws.
     */
    public static function save(\PDO $pdo, array $values, $password_remove, $key_remove, $stamp, array $session, $read)
    {
        $errors = array();
        $password = Form::savedSecretToStore($values['password'], $password_remove);
        $private_key = Form::savedSecretToStore($values['private_key'], $key_remove);

        $pdo->beginTransaction();
        try {

            $writer = KeyState::writer($pdo);
            $problem = self::actorProblem($pdo, $session);
            if ($problem !== '') {
                $pdo->rollBack();
                return array('errors' => array(), 'saved' => false, 'problem' => $problem, 'changed' => false);
            }
            if (!hash_equals(self::readMark(self::row($pdo, true)), (string) $read)) {
                $pdo->rollBack();
                return array('errors' => array(), 'saved' => false, 'problem' => '', 'changed' => true);
            }
            self::ensureRow($pdo, $stamp);
            $locked = self::row($pdo, true);

            $server_changed = $values['protocol'] !== (string) $locked['protocol'] || $values['host'] !== (string) $locked['host']
                || (int) $values['port'] !== (int) $locked['port'];
            $destination_changed = $server_changed || $values['username'] !== (string) $locked['username']
                || $values['remote_path'] !== (string) $locked['remote_path'];

            // The credential the settings use, and the other one
            $use_key = self::isSftp($values['protocol']) && $values['auth'] === 'key';
            $used = $use_key ? 'private_key' : 'password';
            $to_store = array('password' => $password, 'private_key' => $private_key);
            if ($server_changed) {
                $field = $use_key ? 'new_private_key' : 'new_password';
                if ($to_store[$used] === null && (string) $locked[$used] !== '') {
                    $errors[$field] = $use_key ? _('Paste the private key again, since the server changed.')
                        : _('Enter the password again, since the server changed.');
                }
                $unused = $use_key ? 'password' : 'private_key';
                if ($to_store[$unused] === null) $to_store[$unused] = '';
            }
            // Replace the Existing File is for one destination and one sign-in (another key or password can sign in as an
            // account that sees a different folder): a save that changes either turns the box off, so it has to be
            // ticked again, on purpose. (An unfinished upload's attempt is kept across a new credential, as the plan
            // says, since it only lets a run replace an empty file or the start of the marker line, see isUnfinished().)
            $credential_changed = $values['auth'] !== (string) $locked['auth'] || $to_store[$used] !== null;
            $replace_cleared = ($destination_changed || $credential_changed) && (int) $values['replace_existing'] === 1;
            if ($destination_changed || $credential_changed) $values['replace_existing'] = 0;
            $left = $to_store[$used] === null ? (string) $locked[$used] : $to_store[$used];
            if ($values['enabled'] === 1 && $left === '' && !$errors) {
                $errors[$use_key ? 'new_private_key' : 'new_password'] = $use_key ? _('Paste the private key.') : _('Enter the password.');
            }
            if ($errors) {
                $pdo->rollBack();
                return array('errors' => $errors, 'saved' => false, 'problem' => '', 'changed' => false);
            }

            foreach ($to_store as $column => $plain) {
                if ($plain === null) continue;
                try {
                    $to_store[$column] = $writer->store(self::TABLE, $column, self::ROW_ID, $plain);
                } catch (CredentialSaveException $e) {
                    $pdo->rollBack();
                    return array('errors' => array(($column === 'private_key' ? 'new_private_key' : 'new_password') => $e->getMessage()), 'saved' => false, 'problem' => '', 'changed' => false);
                }
            }

            $sets = "
                enabled = :enabled,
                protocol = :protocol,
                host = :host,
                port = :port,
                username = :username,
                auth = :auth,
                remote_path = :remote_path,
                replace_existing = :replace_existing,
                config_revision = config_revision + 1,
                update_time = :update_time";
            if ($destination_changed) $sets .= ",
                destination_revision = destination_revision + 1,
                last_hash = '',
                last_hash_revision = 0";
            if ($server_changed) $sets .= ",
                host_key = '',
                pending_host_key = '',
                pending_revision = 0";
            foreach ($to_store as $column => $stored) {
                if ($stored !== null) $sets .= ",
                `" . $column . "` = :" . $column;
            }
            $stmt = $pdo->prepare("
                UPDATE `" . self::TABLE . "`
                SET " . $sets . "
                WHERE id = " . self::ROW_ID);
            $stmt->bindValue('enabled', $values['enabled'], \PDO::PARAM_INT);
            $stmt->bindValue('port', (int) $values['port'], \PDO::PARAM_INT);
            $stmt->bindValue('replace_existing', $values['replace_existing'], \PDO::PARAM_INT);
            foreach (array('protocol', 'host', 'username', 'auth', 'remote_path') as $name) {
                $stmt->bindValue($name, (string) $values[$name], \PDO::PARAM_STR);
            }
            $stmt->bindValue('update_time', $stamp, \PDO::PARAM_STR);
            foreach ($to_store as $column => $stored) {
                if ($stored !== null) $stmt->bindValue($column, $stored, \PDO::PARAM_STR);
            }
            $stmt->execute();
            $pdo->commit();

        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        return array('errors' => array(), 'saved' => true, 'problem' => '', 'changed' => false, 'replace_cleared' => $replace_cleared);
    }

    /*
     * Confirms the host key Test Connection last fetched, when it's still the one for the saved destination: it becomes
     * the key every connection must match. A different key from the one confirmed before raises destination_revision,
     * since the server was replaced. Returns '' or why it couldn't be confirmed (translated).
     */
    public static function confirmKey(\PDO $pdo, $fingerprint, $stamp, array $session)
    {
        $pdo->beginTransaction();
        try {
            $problem = self::actorProblem($pdo, $session);
            if ($problem !== '') {
                $pdo->rollBack();
                return $problem;
            }
            $row = self::row($pdo, true);
            if (!$row || !self::isSftp($row['protocol']) || (string) $row['pending_host_key'] === ''
                || !hash_equals((string) $row['pending_host_key'], (string) $fingerprint)
                || (int) $row['pending_revision'] !== (int) $row['destination_revision']) {
                $pdo->rollBack();
                return _('That host key is no longer the one Test Connection found. Run Test Connection again.');
            }
            $replaced = (string) $row['host_key'] !== '' && !hash_equals((string) $row['host_key'], (string) $fingerprint);
            $stmt = $pdo->prepare("
                UPDATE `" . self::TABLE . "`
                SET host_key = pending_host_key,
                    pending_host_key = '',
                    pending_revision = 0,
                    config_revision = config_revision + 1,
                    update_time = :update_time" . ($replaced ? ",
                    destination_revision = destination_revision + 1,
                    replace_existing = 0,
                    last_hash = '',
                    last_hash_revision = 0" : "") . "
                WHERE id = " . self::ROW_ID);
            $stmt->bindValue('update_time', $stamp, \PDO::PARAM_STR);
            $stmt->execute();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return '';
    }

    // ---------------------------------------------------------------- publishing

    // The page, exactly what Download Page gives (separate so the tests can use their own)
    protected function page()
    {
        return (new ForSaleList($this->pdo))->build()['html'];
    }

    // The connection for a protocol (separate so the tests can use a scripted one)
    protected function transport($protocol)
    {
        if (self::isSftp($protocol)) return new ForSalePublishSftp();
        return new ForSalePublishFtps($protocol === 'ftps_implicit');
    }

    // Logs one event in the Debug Log, never with a value (separate so the tests can keep them)
    protected function log($level, $message, array $extra = array())
    {
        (new Log('class.forsalepublish'))->$level($message, $extra);
    }

    // Logs a refusal from the outbound rules as every other outbound request does, never with the address
    protected function logRefusal(OutboundDestination $destination)
    {
        HttpClient::logDestinationRefusal($destination, 'For Sale Publishing');
    }

    // The time now, as stored
    protected function stamp()
    {
        return gmdate('Y-m-d H:i:s');
    }

    protected static function isDemo()
    {
        return defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true;
    }

    /*
     * One publish: builds the page and uploads it when it differs from the last one uploaded under these settings, when
     * an earlier upload never finished, or always with $always (Publish Now and Run Now). Holds the shared restore lock
     * throughout, so a restore waits for an upload in progress and no upload starts while one runs.
     *
     * Returns array('outcome' => published, unchanged, failed, off (publishing isn't switched on, for a scheduled run),
     * or busy, 'reason' => a failure's reason, 'message' => a busy run's message).
     */
    public function publish($always = false)
    {
        if (self::isDemo()) return array('outcome' => self::FAILED, 'reason' => 'demo', 'message' => '');

        $lock = RestoreLock::shared();
        if (($lock['state'] ?? '') !== 'held' || !empty($lock['flag'])) {
            return array('outcome' => 'busy', 'reason' => '', 'message' => RestoreLock::message(!empty($lock['flag'])));
        }

        $row = self::row($this->pdo);
        if (!$row || (!$always && (int) $row['enabled'] !== 1)) return array('outcome' => 'off', 'reason' => '', 'message' => '');

        $revision = (int) $row['config_revision'];
        $problem = self::setupProblem($row);
        if ($problem !== '') return $this->failed($revision, $problem, false);

        $page = $this->page();
        $hash = hash('sha256', $page);
        $interrupted = (int) $row['attempt_revision'] > 0 && (int) $row['attempt_revision'] === (int) $row['destination_revision'];
        if (!$always && !$interrupted && (string) $row['last_hash'] !== '' && hash_equals((string) $row['last_hash'], $hash)
            && (int) $row['last_hash_revision'] === $revision) {
            $this->record($revision, self::UNCHANGED, '');
            return array('outcome' => self::UNCHANGED, 'reason' => '', 'message' => '');
        }

        $secret = self::secret($row, self::secretColumn($row));
        if ($secret->isUnreadable() || $secret->isEmpty()) return $this->failed($revision, $secret->isEmpty() ? 'not_set_up' : 'unreadable', false);

        $path = (string) $row['remote_path'];
        $started = false;
        $transport = null;
        try {

            $deadline = microtime(true) + self::BUDGET;
            $transport = $this->connect($row, $deadline);
            $this->checkHostKey($row, $transport);
            $transport->signIn((string) $row['username'], $secret->value, (string) $row['auth'], $deadline);

            $target = $transport->inspect($path, self::HEAD_BYTES, $deadline);
            if ($target['state'] === ForSalePublishTransport::MISSING) {
                if (!$transport->folderExists(self::folderOf($path), $deadline)) throw new ForSalePublishException('folder_missing');
            } elseif ($target['state'] !== ForSalePublishTransport::FILE) {
                throw new ForSalePublishException('not_a_file');
            } elseif (!self::isOurs($target['head']) && !($interrupted && self::isUnfinished($target['head']))
                && (int) $row['replace_existing'] !== 1) {
                throw new ForSalePublishException('not_ours');
            }

            // From here a failure may leave a partly written file, so the attempt is saved first (and the run stops if
            // the settings changed since it read them)
            if (!$this->markAttempt($revision, (int) $row['destination_revision'])) throw new ForSalePublishException('changed');
            $started = true;
            $transport->upload($path, $page, $deadline);

        } catch (ForSalePublishException $e) {

            return $this->failed($revision, $e->reason, $started);

        } finally {

            if ($transport !== null) $transport->close();

        }

        $this->recordPublished($revision, $hash, (int) $row['destination_revision'], (int) $row['replace_existing'] === 1);
        $this->log('notice', 'The For Sale page was published', array('Bytes' => strlen($page)));
        return array('outcome' => self::PUBLISHED, 'reason' => '', 'message' => '');
    }

    // Whether a file's first bytes are the page's own marker line
    public static function isOurs($head)
    {
        return strncmp((string) $head, ForSaleList::MARKER . "\n", strlen(ForSaleList::MARKER) + 1) === 0;
    }

    /*
     * Whether a whole file (its first bytes, when it's shorter than the marker line) is what an upload stopped part-way
     * leaves: empty, or the start of the marker line. Only such a file is taken as this task's unfinished one, so a page
     * someone put at the path after an upload that never started writing is never replaced.
     */
    public static function isUnfinished($head)
    {
        $line = ForSaleList::MARKER . "\n";
        return strlen((string) $head) < strlen($line) && strncmp($line, (string) $head, strlen((string) $head)) === 0;
    }

    /*
     * Checks the destination with OutboundGuard (ADMIN_PUBLISH) within the deadline and opens the connection to the
     * checked addresses, offering only the confirmed host key's type unless $key_type says otherwise ('' for every
     * type), or throws the refusal's reason
     */
    protected function connect(array $row, $deadline, $key_type = null)
    {
        $destination = OutboundGuard::check((string) $row['host'], (int) $row['port'], OutboundGuard::ADMIN_PUBLISH, $deadline);
        if (!$destination->allowed) {
            $this->logRefusal($destination);
            throw new ForSalePublishException(self::refusalReason($destination));
        }
        $transport = $this->transport((string) $row['protocol']);
        try {
            $transport->open($destination, $key_type ?? self::keyType((string) $row['host_key']), $deadline);
        } catch (\Throwable $e) {
            $transport->close();
            throw $e;
        }
        return $transport;
    }

    // A guard refusal as a reason: a problem on this server, a lookup that ran out of time, a name that doesn't resolve
    // (only told apart while private hosts are allowed, as OutboundGuard::logReason() does), or not allowed
    public static function refusalReason(OutboundDestination $destination)
    {
        if ($destination->isServerProblem()) return 'server_problem';
        if ($destination->reason === 'timeout') return 'timeout';
        $reason = OutboundGuard::logReason($destination);
        if ($reason === 'no_dns') return 'dns';
        return 'not_allowed';
    }

    // For SFTP, the server's key must be the confirmed one before anything about the account is sent
    protected function checkHostKey(array $row, ForSalePublishTransport $transport)
    {
        if (!self::isSftp($row['protocol'])) return;
        $key = $transport->hostKey();
        if ((string) $row['host_key'] === '') throw new ForSalePublishException('host_key_new');
        if ($key === '' || !hash_equals((string) $row['host_key'], $key)) throw new ForSalePublishException('host_key_changed');
    }

    // Saves the attempt before the first byte is written, only while the settings are the ones the run read
    protected function markAttempt($revision, $destination_revision)
    {
        $stmt = $this->pdo->prepare("
            UPDATE `" . self::TABLE . "`
            SET attempt_revision = :attempt_revision
            WHERE id = " . self::ROW_ID . "
              AND config_revision = :config_revision
              AND destination_revision = :destination_revision");
        $stmt->bindValue('attempt_revision', (int) $destination_revision, \PDO::PARAM_INT);
        $stmt->bindValue('config_revision', (int) $revision, \PDO::PARAM_INT);
        $stmt->bindValue('destination_revision', (int) $destination_revision, \PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() === 1) return true;
        // An unchanged row is one that already held this attempt (MariaDB counts only changed rows)
        $row = self::row($this->pdo);
        return $row && (int) $row['config_revision'] === (int) $revision && (int) $row['attempt_revision'] === (int) $destination_revision;
    }

    /*
     * Records an upload that finished: the result and hash only while the settings are the ones the run read, and the
     * finished attempt (and a Replace the Existing File it used) cleared whatever they are now, so a file this task
     * finished writing is never taken for an unfinished one later, and the one-time permission is never used twice
     */
    protected function recordPublished($revision, $hash, $destination_revision, $used_replace)
    {
        // One statement, so both happen or neither: the attempt is cleared, and Replace the Existing File was used up by
        // this upload when the destination is still the one it wrote to, even if another setting changed meanwhile
        $stmt = $this->pdo->prepare("
            UPDATE `" . self::TABLE . "`
            SET attempt_revision = CASE WHEN attempt_revision = :attempt_revision THEN 0 ELSE attempt_revision END,
                replace_existing = CASE WHEN :used_replace = 1 AND destination_revision = :destination_revision THEN 0 ELSE replace_existing END
            WHERE id = " . self::ROW_ID);
        $stmt->bindValue('attempt_revision', (int) $destination_revision, \PDO::PARAM_INT);
        $stmt->bindValue('used_replace', $used_replace ? 1 : 0, \PDO::PARAM_INT);
        $stmt->bindValue('destination_revision', (int) $destination_revision, \PDO::PARAM_INT);
        $stmt->execute();

        $stamp = $this->stamp();
        $stmt = $this->pdo->prepare("
            UPDATE `" . self::TABLE . "`
            SET last_time = :last_time,
                last_outcome = :last_outcome,
                last_error = '',
                last_hash = :last_hash,
                last_hash_revision = :revision,
                last_published = :last_published,
                replace_existing = 0
            WHERE id = " . self::ROW_ID . "
              AND config_revision = :config_revision");
        $stmt->bindValue('last_time', $stamp, \PDO::PARAM_STR);
        $stmt->bindValue('last_outcome', self::PUBLISHED, \PDO::PARAM_STR);
        $stmt->bindValue('last_hash', (string) $hash, \PDO::PARAM_STR);
        $stmt->bindValue('revision', (int) $revision, \PDO::PARAM_INT);
        $stmt->bindValue('last_published', $stamp, \PDO::PARAM_STR);
        $stmt->bindValue('config_revision', (int) $revision, \PDO::PARAM_INT);
        $stmt->execute();
    }

    // Records an outcome with no upload (unchanged), or a failure, while the settings are unchanged
    protected function record($revision, $outcome, $reason, $clear_hash = false)
    {
        $stmt = $this->pdo->prepare("
            UPDATE `" . self::TABLE . "`
            SET last_time = :last_time,
                last_outcome = :last_outcome,
                last_error = :last_error" . ($clear_hash ? ",
                last_hash = '',
                last_hash_revision = 0" : "") . "
            WHERE id = " . self::ROW_ID . "
              AND config_revision = :config_revision");
        $stmt->bindValue('last_time', $this->stamp(), \PDO::PARAM_STR);
        $stmt->bindValue('last_outcome', (string) $outcome, \PDO::PARAM_STR);
        $stmt->bindValue('last_error', (string) $reason, \PDO::PARAM_STR);
        $stmt->bindValue('config_revision', (int) $revision, \PDO::PARAM_INT);
        $stmt->execute();
    }

    // A failure: recorded (with the saved hash cleared once the upload had started) and logged, never with a value
    protected function failed($revision, $reason, $started)
    {
        if ($reason !== 'changed') $this->record($revision, self::FAILED, $reason, $started);
        $this->log('error', 'The For Sale page could not be published', array('Reason' => $reason, 'Upload Started' => $started ? 'Yes' : 'No'));
        return array('outcome' => self::FAILED, 'reason' => $reason, 'message' => '');
    }

    // ---------------------------------------------------------------- Test Connection

    /*
     * Test Connection, for the saved settings, never writing anything on the server: the outbound rules, the
     * connection, the server's host key (fetched and kept as the pending key when none is confirmed or it has changed,
     * without signing in) or certificate, signing in, the remote folder, and what's at the remote path. Returns
     * array('lines' => list of array(type, text), each plain text in the viewer's language, type success, info,
     * warning, or danger, 'pending' => a host key waiting to be confirmed, or '').
     */
    public function test()
    {
        $lines = array();
        $pending = '';
        if (self::isDemo()) return array('lines' => array(array('danger', self::errorText('demo'))), 'pending' => '');

        $row = self::row($this->pdo);
        $problem = $row ? self::setupProblem($row, false) : 'not_set_up';
        if ($problem !== '') return array('lines' => array(array('danger', self::errorText($problem))), 'pending' => '');
        $secret = self::secret($row, self::secretColumn($row));
        if ($secret->isUnreadable()) return array('lines' => array(array('danger', self::errorText('unreadable'))), 'pending' => '');

        $path = (string) $row['remote_path'];
        $transport = null;
        try {

            $deadline = microtime(true) + self::BUDGET;
            try {
                $transport = $this->connect($row, $deadline);
            } catch (ForSalePublishException $e) {
                // A server that no longer offers the confirmed key's type is tried once more offering every type, so a
                // replaced key of another type can still be shown and confirmed
                if ($e->reason !== 'ssh' || !self::isSftp($row['protocol']) || (string) $row['host_key'] === '') throw $e;
                $transport = $this->connect($row, $deadline, '');
            }
            // FTPS connects when it signs in (see ForSalePublishFtps), so its connection is reported then
            $lines[] = array('success', self::isSftp($row['protocol']) ? _("The server's address is allowed, and DomainMOD connected to it.")
                : _("The server's address is allowed."));

            if (self::isSftp($row['protocol'])) {
                $key = $transport->hostKey();
                if ((string) $row['host_key'] === '' || !hash_equals((string) $row['host_key'], $key)) {
                    $pending = $key;
                    $this->keepPendingKey($key, (int) $row['destination_revision']);
                    $lines[] = array('warning', (string) $row['host_key'] === ''
                        // TRANSLATORS: %s is the server's host key fingerprint, such as ssh-ed25519 SHA256:abc...
                        ? sprintf(_("The server's host key isn't confirmed yet, so DomainMOD didn't sign in. Its fingerprint is %s. Compare it with the one your host gives you (in its control panel, or from ssh-keygen -l run somewhere you trust), and confirm it below if it matches."), $key)
                        // TRANSLATORS: %s is the server's host key fingerprint, such as ssh-ed25519 SHA256:abc...
                        : sprintf(_("The server's host key has changed, so DomainMOD didn't sign in, and publishing has stopped. Its fingerprint is now %s. If you expected the change, compare it with the one your host gives you, and confirm it below."), $key));
                    return array('lines' => $lines, 'pending' => $pending);
                }
                $lines[] = array('success', _("The server's host key matches the confirmed one."));
                // A different key an earlier test found is no longer the server's, so it's no longer offered
                if ((string) $row['pending_host_key'] !== '') $this->keepPendingKey('', (int) $row['destination_revision']);
            }

            $transport->signIn((string) $row['username'], $secret->value, (string) $row['auth'], $deadline);
            if (!self::isSftp($row['protocol'])) $lines[] = array('success', _("DomainMOD connected to the server, its certificate was verified, and the connection uses TLS."));
            $lines[] = array('success', _('Signed in.'));

            $folder = self::folderOf($path);
            if (!$transport->folderExists($folder, $deadline)) {
                $lines[] = array('danger', self::errorText('folder_missing'));
                return array('lines' => $lines, 'pending' => $pending);
            }
            $lines[] = array('success', _('The remote folder exists.'));

            $target = $transport->inspect($path, self::HEAD_BYTES, $deadline);
            // Whether the next publish would upload at all, so the closing note only follows a result that lets it
            $writable = true;
            if ($target['state'] === ForSalePublishTransport::MISSING) {
                $lines[] = array('info', _("There's no file at the remote path yet, so the first publish creates it."));
            } elseif ($target['state'] !== ForSalePublishTransport::FILE) {
                $lines[] = array('danger', self::errorText('not_a_file'));
                $writable = false;
            } elseif (self::isOurs($target['head'])) {
                $lines[] = array('success', _('The For Sale page is at the remote path, so publishing replaces it.'));
            } elseif ((int) $row['attempt_revision'] > 0 && (int) $row['attempt_revision'] === (int) $row['destination_revision']
                && self::isUnfinished($target['head'])) {
                $lines[] = array('info', _("The file at the remote path is one an earlier publish didn't finish, so publishing replaces it."));
            } elseif ((int) $row['replace_existing'] === 1) {
                $lines[] = array('warning', _("A file that isn't the For Sale page is at the remote path. Replace the Existing File is ticked, so the next publish replaces it."));
            } else {
                $lines[] = array('danger', self::errorText('not_ours'));
                $writable = false;
            }
            if ($writable) $lines[] = array('info', _("Test Connection doesn't write anything on the server, so the first publish checks that the server accepts the file."));

        } catch (ForSalePublishException $e) {

            $lines[] = array('danger', self::errorText($e->reason));

        } finally {

            if ($transport !== null) $transport->close();

        }

        return array('lines' => $lines, 'pending' => $pending);
    }

    // Keeps the host key Test Connection found, for confirmKey(), while the destination is still the one it tested
    protected function keepPendingKey($key, $destination_revision)
    {
        $stmt = $this->pdo->prepare("
            UPDATE `" . self::TABLE . "`
            SET pending_host_key = :pending_host_key,
                pending_revision = :pending_revision
            WHERE id = " . self::ROW_ID . "
              AND destination_revision = :destination_revision");
        $stmt->bindValue('pending_host_key', (string) $key, \PDO::PARAM_STR);
        $stmt->bindValue('pending_revision', (int) $destination_revision, \PDO::PARAM_INT);
        $stmt->bindValue('destination_revision', (int) $destination_revision, \PDO::PARAM_INT);
        $stmt->execute();
    }

    // ---------------------------------------------------------------- text

    // A failure's reason as a sentence for people, in the viewer's language (plain text)
    public static function errorText($reason)
    {
        switch ((string) $reason) {
            case 'not_set_up':
                return _("Publishing isn't set up yet. Fill in the server, sign-in, and remote file, then save.");
            case 'host_key_new':
                return _("The server's host key hasn't been confirmed yet. Use Test Connection, compare the fingerprint it shows, and confirm it.");
            case 'host_key_changed':
                return _("The server's host key has changed, so nothing was sent. If you expected the change, use Test Connection to confirm the new key.");
            case 'unreadable':
                return _("The saved password or private key can't be read with this installation's key. Enter it again.");
            case 'not_allowed':
                return _("This server's outbound rules don't allow connecting to the publishing server.");
            case 'dns':
                return _("The publishing server's host name couldn't be looked up.");
            case 'server_problem':
                return sprintf(_("%s can't connect right now because of a problem on this server. See System Information, or PHP's error log, for the reason."), SOFTWARE_TITLE);
            case 'timeout':
                return _("The publishing server didn't respond in time.");
            case 'connect':
                return _("The publishing server couldn't be reached.");
            case 'ssh':
                return _('The SFTP connection failed.');
            case 'ftp':
                return _('The FTPS connection failed.');
            case 'tls':
                return _("The TLS connection to the server couldn't be set up, such as when its certificate isn't from a trusted authority or doesn't match the Host, so publishing stopped.");
            case 'no_tls':
                return _("The server wouldn't use TLS for the connection or its file transfers, so publishing stopped. Plain FTP isn't used.");
            case 'sign_in':
                return _('The server refused the username, password, or private key.');
            case 'bad_key':
                return _("The saved private key can't be used. Paste it again, without a passphrase.");
            case 'folder_missing':
                return _("The remote folder doesn't exist, or this sign-in can't open it.");
            case 'not_a_file':
                return _("The remote path isn't a regular file (it's a folder, a link, or something else), so nothing was written.");
            case 'not_ours':
                return _("A file that isn't the For Sale page is already at the remote path, so nothing was written. To replace it, tick Replace the Existing File and save.");
            case 'check_failed':
                return _("The remote file couldn't be checked, so nothing was written.");
            case 'write_refused':
                return _('The server refused to write the file. Check that the account can write to that folder.');
            case 'upload_failed':
                // (a server that refused part of the upload can leave a file the next run won't replace on its own)
                return _('The upload stopped part-way. The next run tries the whole page again, and if it says another file is already at the remote path, tick Replace the Existing File and save.');
            case 'changed':
                return _('The settings changed while publishing, so the next run uses the new ones.');
            case 'demo':
                return _('Publishing is turned off on the demo.');
        }
        return _("The For Sale page couldn't be published.");
    }

    // The last run, as a sentence (plain text), or '' when there's been none
    public static function lastResultText(array $row)
    {
        if ((string) $row['last_outcome'] === self::PUBLISHED) return _('Published');
        if ((string) $row['last_outcome'] === self::UNCHANGED) return _('No changes');
        if ((string) $row['last_outcome'] === self::FAILED) return self::errorText((string) $row['last_error']);
        return '';
    }

    public static function unavailableMessage()
    {
        return _('For Sale publishing becomes available after the next database update.');
    }

} //@formatter:on
