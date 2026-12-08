<?php
/**
 * /classes/DomainMOD/Subdomains.php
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
 * Subdomains (the subdomains table, added by the 5.0.0 database update): hostnames kept under their parent domain,
 * such as blog.example.com under example.com, each with its own status, IP address, hosting services
 * (SubdomainHostingLinks), and notes. Category and owner are the parent's. Every page reads and writes subdomains
 * through this class.
 *
 * A subdomain is stored as its full hostname, in the form domains are stored (Domain::normalize()), and names are
 * compared label by label in their ASCII (punycode) form (Domain::forApi()). One hostname is kept in one place: a name
 * stored as a domain can't be added as a subdomain, and a name stored as a subdomain can't be added as a domain. Every
 * write that creates or renames a domain or a subdomain holds the hostname lock (lockHostnames()) while it checks both
 * tables and saves.
 *
 * The lock order: the hostname lock, then the hosting lock (Hosting::lock()), then the transaction, in which the parent
 * domains are locked (ascending ids), then the subdomains (ascending ids), then their certificates, the same order as
 * the domain deletes and the SSL Queue's import.
 */
class Subdomains
{
    // The first database version with subdomains
    const AVAILABLE_FROM = '5.0.0';

    // The longest hostname a subdomain can have once stored
    const MAX_LENGTH = 255;

    // The subdomains the Subdomains card on Edit Domain lists before linking to the rest
    const CARD_LIMIT = 100;

    // Seconds a page waits for the hostname lock
    const LOCK_WAIT = 5;

    // The subdomains table's columns, for the restore's check of its shape
    const TABLE_COLUMNS = array('id', 'domain_id', 'subdomain', 'ip_id', 'notes', 'active', 'creation_type_id',
        'created_by', 'insert_time', 'update_time');

    // Statuses: Live and Inactive
    const LIVE = 1;
    const INACTIVE = 0;

    // Whether subdomains are available, by connection, worked out once per request
    protected static $available = array();

    protected $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /*
     * Whether the database has subdomains: it's at 5.0.0 or later, and the three tables and the five columns are there
     * (a partial restore can leave a newer version without them). Until then nothing shows or saves a subdomain. Only an
     * answer its queries gave is kept for the connection: a query that fails answers false without keeping it, or, with
     * $strict (the Task Scheduler's checks, see TaskRunner), throws.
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
            $version = $pdo->query("SELECT db_version FROM settings LIMIT 1")->fetchColumn();
            $ok = $version !== false && version_compare((string) $version, self::AVAILABLE_FROM, '>=');
            if ($ok) {
                $tables = (int) $pdo->query("
                    SELECT COUNT(*)
                    FROM INFORMATION_SCHEMA.TABLES
                    WHERE TABLE_SCHEMA = DATABASE()
                      AND TABLE_NAME IN ('subdomains', 'subdomain_hosting_services', 'ssl_find_subdomain_status')")->fetchColumn();
                $columns = (int) $pdo->query("
                    SELECT COUNT(*)
                    FROM INFORMATION_SCHEMA.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE()
                      AND ((TABLE_NAME = 'ssl_certs' AND COLUMN_NAME = 'subdomain_id')
                        OR (TABLE_NAME IN ('ssl_queue', 'ssl_queue_history') AND COLUMN_NAME IN ('bound_subdomain_id', 'bound_generation')))")->fetchColumn();
                $ok = $tables === 3 && $columns === 5;
            }
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            return false;
        }
        return self::$available[$key] = $ok;
    }

    // Forgets what isAvailable() worked out (the update, a restore, and tests)
    public static function forgetAvailability()
    {
        self::$available = array();
    }

    // The message for a page opened before the database update
    public static function unavailableMessage()
    {
        return _('Subdomains become available after the next database update.');
    }

    // The message for a form that chose a subdomain posted after subdomains became unavailable (an older backup restored)
    public static function unavailableChoiceMessage()
    {
        return _('This form chose a subdomain, which can only be saved once Upgrade Database has run. Run it, then try again.');
    }

    // The subdomains table, as install/go.php and the 5.0.0 update create it
    public static function tableSql()
    {
        return "
        CREATE TABLE IF NOT EXISTS `subdomains` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `subdomain` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL,
            `ip_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `notes` LONGTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
            `active` TINYINT(1) NOT NULL DEFAULT '1',
            `creation_type_id` TINYINT(2) NOT NULL DEFAULT '0',
            `created_by` INT(10) UNSIGNED NOT NULL DEFAULT '0',
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            `update_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `subdomain` (`subdomain`),
            KEY `domain_id` (`domain_id`, `subdomain`),
            KEY `ip_id` (`ip_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1";
    }

    /*
     * The 5.0.0 schema for subdomains, run outside the update's transaction (ALTER and CREATE commit by themselves):
     * leftover tables dropped and created empty (a database below 5.0.0 can't have valid ones), and the five columns
     * added only when they're missing, so a second Upgrade Database after a failure finishes the job
     */
    public static function upgradeSchema(\PDO $pdo)
    {
        foreach (array('subdomains', 'subdomain_hosting_services', 'ssl_find_subdomain_status') as $table) {
            $pdo->query("DROP TABLE IF EXISTS `" . $table . "`");
        }
        $pdo->query(self::tableSql());
        $pdo->query(SubdomainHostingLinks::tableSql());
        $pdo->query(SslFind::subdomainTableSql());
        self::addColumns($pdo);
        // A database below 5.0.0 can't have valid links to subdomains either (columns left by a partial restore over a
        // newer install), so they're cleared, and any subdomain job still waiting is cancelled
        $pdo->query("UPDATE ssl_certs SET subdomain_id = 0 WHERE subdomain_id <> 0");
        $pdo->query("
            UPDATE ssl_queue
            SET finished = '1', failed = '1', processing = '0', message = 'restore_cancelled'
            WHERE bound_subdomain_id <> 0
              AND finished = '0'");
    }

    // The five columns, each added (with its key) only when it isn't there yet
    public static function addColumns(\PDO $pdo)
    {
        $present = array();
        foreach ($pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('ssl_certs', 'ssl_queue', 'ssl_queue_history')")->fetchAll(\PDO::FETCH_NUM) as $row) {
            $present[$row[0]][strtolower($row[1])] = true;
        }
        if (isset($present['ssl_certs']) && !isset($present['ssl_certs']['subdomain_id'])) {
            $pdo->query("ALTER TABLE `ssl_certs` ADD `subdomain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0' AFTER `domain_id`, ADD KEY `subdomain_id` (`subdomain_id`)");
        }
        foreach (array('ssl_queue', 'ssl_queue_history') as $table) {
            if (!isset($present[$table])) continue;
            if (!isset($present[$table]['bound_subdomain_id'])) {
                $pdo->query("ALTER TABLE `" . $table . "` ADD `bound_subdomain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0'");
            }
            if (!isset($present[$table]['bound_generation'])) {
                $pdo->query("ALTER TABLE `" . $table . "` ADD `bound_generation` VARCHAR(32) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT ''");
            }
        }
    }

    // ===== Names =====

    // A name's labels in lowercase ASCII (punycode), or an empty list when it isn't a valid name
    public static function asciiLabels($name)
    {
        $ascii = strtolower(Domain::toAscii((string) $name));
        if ($ascii === '' || str_ends_with($ascii, '.')) $ascii = rtrim($ascii, '.');
        return $ascii === '' ? array() : explode('.', $ascii);
    }

    // Whether $child sits strictly under $parent at a label boundary (never the parent itself), compared in ASCII
    public static function isUnder($child, $parent)
    {
        $child_labels = self::asciiLabels($child);
        $parent_labels = self::asciiLabels($parent);
        if (!$parent_labels || count($child_labels) <= count($parent_labels)) return false;
        return array_slice($child_labels, -count($parent_labels)) === $parent_labels;
    }

    /*
     * The stored forms of a host's strict ancestors at label boundaries, with at least two labels, the most specific
     * first (api.dev.example.com gives dev.example.com and example.com), for the database to match with domain IN (...)
     */
    public static function ancestorNames($host)
    {
        $labels = self::asciiLabels($host);
        $names = array();
        for ($i = 1; $i < count($labels) - 1; $i++) {
            $name = Domain::normalize(implode('.', array_slice($labels, $i)));
            if ($name !== '' && !in_array($name, $names, true)) $names[] = $name;
        }
        return $names;
    }

    /*
     * A subdomain's full hostname in its stored form, from what was typed into the Subdomain field: a label (blog), or
     * a full hostname that ends with the parent's name. Returns '' when it doesn't make a valid name.
     */
    public static function fullName($typed, $parent_name)
    {
        // One dot at the end (a fully qualified name) is dropped, and Domain::normalize() refuses a name left with another
        $typed = trim((string) $typed);
        if (substr($typed, -1) === '.') $typed = substr($typed, 0, -1);
        if ($typed === '' || substr($typed, -1) === '.' || (string) $parent_name === '') return '';
        if (self::isUnder($typed, $parent_name)) return Domain::normalize($typed);
        return Domain::normalize($typed . '.' . $parent_name);
    }

    /*
     * Whether Add Subdomain's field is read as the full hostname rather than a label under the chosen parent. It always
     * is unless the form showed the label field (a parent from a link), and even then a name that already is the parent,
     * sits under it, ends with a dot, or sits under another stored domain ($stored_ancestors, from parentCandidates())
     * is the full hostname, so api.example.com with dev.example.com chosen is refused as not under it, never saved as
     * api.example.com.dev.example.com.
     */
    public static function readAsFull($typed, $parent_name, $label_field, array $stored_ancestors)
    {
        if (!$label_field) return true;
        // A name ending with a dot is written fully qualified, as in a DNS record, so it's the full hostname
        if (substr(trim((string) $typed), -1) === '.') return true;
        $typed = Domain::normalize(trim((string) $typed));
        if ($typed === '') return false;
        $parent_name = (string) $parent_name;
        if ($parent_name !== '' && ($typed === $parent_name || self::isUnder($typed, $parent_name))) return true;
        return (bool) $stored_ancestors;
    }

    /*
     * The field error for a full hostname under its parent, or '' when it can be saved (the database checks come later).
     * $full_field is true where the field takes the full hostname (Edit), so the example is one.
     */
    public static function nameError($full, $parent_name, $full_field = false)
    {
        $problem = self::nameProblem($full);
        if ($problem === 'invalid') {
            return $full_field ? _('Enter a valid subdomain, such as blog.example.com.') : _('Enter a valid subdomain, such as blog.');
        }
        if ($problem === 'long') {
            // TRANSLATORS: %s is a number of characters
            return sprintf(ngettext('A subdomain can be up to %s character long.', 'A subdomain can be up to %s characters long.',
                self::MAX_LENGTH), number_format(self::MAX_LENGTH));
        }
        if (!self::isUnder($full, $parent_name)) {
            return sprintf(_('The subdomain has to be under %s.'), $parent_name);
        }
        return '';
    }

    /*
     * Why a full hostname in its stored form can't be a subdomain under any parent: 'invalid' (empty, a wildcard, or a
     * space), 'long' (longer than MAX_LENGTH), or '' when it can be. nameError() and the Bulk Updater's list
     * (SubdomainBulk) share it.
     */
    public static function nameProblem($full)
    {
        $full = (string) $full;
        if ($full === '' || strpos($full, '*') !== false || preg_match('/\s/', $full)) return 'invalid';
        if (mb_strlen($full, 'UTF-8') > self::MAX_LENGTH) return 'long';
        return '';
    }

    // ===== The hostname lock =====

    // The hostname lock's name (named locks are server-wide, so it includes a short hash of the database's name)
    public static function lockName()
    {
        return 'domainmod_hostnames_' . substr(md5(defined('DB_NAME') ? DB_NAME : ''), 0, 12);
    }

    // Takes the hostname lock, waiting up to $wait seconds, and says whether it got it
    public static function lockHostnames(\PDO $pdo, $wait = self::LOCK_WAIT)
    {
        try {
            $stmt = $pdo->prepare("SELECT GET_LOCK(:lock_name, :wait)");
            $stmt->bindValue('lock_name', self::lockName(), \PDO::PARAM_STR);
            $stmt->bindValue('wait', (int) $wait, \PDO::PARAM_INT);
            $stmt->execute();
            $got = (int) $stmt->fetchColumn() === 1;
            $stmt->closeCursor();
            return $got;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // Lets go of the hostname lock (a failure is ignored: the lock goes with the connection)
    public static function unlockHostnames(\PDO $pdo)
    {
        try {
            $stmt = $pdo->prepare("SELECT RELEASE_LOCK(:lock_name)");
            $stmt->bindValue('lock_name', self::lockName(), \PDO::PARAM_STR);
            $stmt->execute();
            $stmt->closeCursor();
        } catch (\Throwable $e) {
        }
    }

    // The message for a busy hostname lock
    public static function busyMessage()
    {
        return _('Another change to domains or subdomains is being saved. Please try again in a moment.');
    }

    // ===== Reads =====

    /*
     * Which of $names (in their stored form) are stored as subdomains: name => subdomain id. An empty array before the
     * database update. $locking reads them with FOR UPDATE, for a caller inside a transaction whose snapshot may be
     * older than its hostname lock (the Domain Queue's imports), so it always sees the latest committed rows.
     */
    public static function storedNames($pdo, array $names, $locking = false)
    {
        $names = array_values(array_unique(array_filter(array_map('strval', $names), 'strlen')));
        if (!$names || !self::isAvailable($pdo)) return array();
        $found = array();
        foreach (array_chunk($names, 500) as $chunk) {
            $stmt = $pdo->prepare("SELECT id, subdomain FROM subdomains WHERE subdomain IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")"
                . ($locking ? " FOR UPDATE" : ""));
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $found[(string) $row[1]] = (int) $row[0];
            $stmt->closeCursor();
        }
        return $found;
    }

    /*
     * After a batch add (the Bulk Updater, the Domain Queue, and the CSV importer), the added names that look like
     * subdomains of a stored domain ($names maps name => parent name), with a link to the Subdomains list, added to the
     * session's info messages. Nothing changes for people who keep subdomains as domains on purpose.
     */
    public static function lookLikeMessage(array $names)
    {
        if (!$names) return;
        $layout = new Layout();
        $list = array();
        foreach (array_slice($names, 0, 20, true) as $name => $parent) {
            $list[] = sprintf(htmlspecialchars(_('%1$s (under %2$s)'), ENT_QUOTES, 'UTF-8'), $layout->ltr($name), $layout->ltr($parent));
        }
        if (count($names) > 20) $list[] = htmlspecialchars(sprintf(ngettext('and %s more', 'and %s more', count($names) - 20), number_format(count($names) - 20)), ENT_QUOTES, 'UTF-8');
        $_SESSION['s_message_info'] = ($_SESSION['s_message_info'] ?? '') . htmlspecialchars(sprintf(ngettext(
            'This added name looks like a subdomain of a domain already in %s:', 'These added names look like subdomains of domains already in %s:',
            count($names)), SOFTWARE_TITLE), ENT_QUOTES, 'UTF-8')
            . ' ' . implode(', ', $list) . '. <a href="' . htmlspecialchars(WEB_ROOT . '/subdomains/', ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars(_('Subdomains can be kept under their domain instead.'), ENT_QUOTES, 'UTF-8') . '</a><BR>';
    }

    // The message for a name refused as a domain because it's stored as a subdomain
    public static function storedAsSubdomainMessage($name)
    {
        return sprintf(_('%1$s is already in %2$s as a subdomain.'), $name, SOFTWARE_TITLE);
    }

    // The message for a name refused as a subdomain because it's stored as a domain
    public static function storedAsDomainMessage($name)
    {
        return sprintf(_('%1$s is already in %2$s as a domain, so it can\'t also be a subdomain.'), $name, SOFTWARE_TITLE);
    }

    /*
     * The stored domains a host sits strictly under, the most specific name first: a list of array('name', 'rows'),
     * each row array('id', 'label') with the registrar account and owner, so rows sharing a name can be told apart.
     * One indexed query for the host's ancestors, never a scan of every domain.
     */
    public static function parentCandidates(\PDO $pdo, $host)
    {
        $ancestors = self::ancestorNames($host);
        if (!$ancestors) return array();
        $stmt = $pdo->prepare("
            SELECT d.id, d.domain, r.name AS registrar_name, ra.username, o.name AS owner_name
            FROM domains AS d
            LEFT JOIN registrar_accounts AS ra ON ra.id = d.account_id
            LEFT JOIN registrars AS r ON r.id = ra.registrar_id
            LEFT JOIN owners AS o ON o.id = d.owner_id
            WHERE d.domain IN (" . implode(',', array_fill(0, count($ancestors), '?')) . ")
            ORDER BY d.id");
        $stmt->execute($ancestors);
        $by_name = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_OBJ) as $row) {
            $by_name[(string) $row->domain][] = array('id' => (int) $row->id, 'label' => self::candidateLabel($row));
        }
        $stmt->closeCursor();
        $candidates = array();
        foreach ($ancestors as $name) {
            if (isset($by_name[$name])) $candidates[] = array('name' => $name, 'rows' => $by_name[$name]);
        }
        return $candidates;
    }

    // A candidate domain row's label, its registrar, owner, and account, so rows sharing a name can be told apart
    protected static function candidateLabel($row)
    {
        return trim((string) $row->registrar_name . ', ' . (string) $row->owner_name . ' (' . (string) $row->username . ')', ', ');
    }

    /*
     * What readAsFull() needs to know about a typed name: the stored domains it sits strictly under (parentCandidates()),
     * or, with none, the name itself when it's a stored domain (so example.net typed under example.com is the full
     * hostname too)
     */
    public static function storedAncestorsOrSelf(\PDO $pdo, $typed)
    {
        $candidates = self::parentCandidates($pdo, $typed);
        if ($candidates) return $candidates;
        $name = Domain::normalize(trim((string) $typed));
        if ($name === '') return array();
        $stmt = $pdo->prepare("SELECT id FROM domains WHERE domain = :domain ORDER BY id LIMIT 1");
        $stmt->bindValue('domain', $name, \PDO::PARAM_STR);
        $stmt->execute();
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $id === false ? array() : array(array('name' => $name, 'rows' => array(array('id' => (int) $id, 'label' => ''))));
    }

    // Whether a typed name is itself a stored domain, so it can't be a subdomain
    public static function isStoredDomain(\PDO $pdo, $typed)
    {
        $name = Domain::normalize(trim((string) $typed));
        if ($name === '') return false;
        $stmt = $pdo->prepare("SELECT id FROM domains WHERE domain = :domain LIMIT 1");
        $stmt->bindValue('domain', $name, \PDO::PARAM_STR);
        $stmt->execute();
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $id !== false;
    }

    /*
     * Which of $names (in their stored form) are stored as domains: name => true, read 500 at a time, matched exactly as
     * parentCandidates() matches them (the column is binary)
     */
    public static function storedDomainNames(\PDO $pdo, array $names)
    {
        $names = array_values(array_unique(array_filter(array_map('strval', $names), 'strlen')));
        $found = array();
        foreach (array_chunk($names, 500) as $chunk) {
            $stmt = $pdo->prepare("SELECT DISTINCT domain FROM domains WHERE domain IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $name) $found[(string) $name] = true;
            $stmt->closeCursor();
        }
        return $found;
    }

    /*
     * The most specific stored parent of each of many hosts at once (the Bulk Updater's Add Subdomains), as
     * parentCandidates() would list it first for each one, in two steps. First, every host's ancestor names are
     * counted, 500 names a query, and each host's best name is the most specific one stored. $check, when given, sees
     * host => array('name', 'count') before any domain row is read, and returning false stops there (the method returns
     * null), so a name stored on thousands of rows is never read in full. Second, only the best names' rows are read,
     * 500 names a query, each row array('id', 'label', 'active', 'expiry_date') as parentCandidates() labels it.
     * Returns host => array('name', 'rows'), with hosts under no stored domain left out.
     */
    public static function bestParentsMany(\PDO $pdo, array $hosts, ?callable $check = null)
    {
        $ancestors = array();
        $all = array();
        foreach ($hosts as $host) {
            $ancestors[(string) $host] = self::ancestorNames($host);
            foreach ($ancestors[(string) $host] as $name) $all[$name] = true;
        }
        $counts = array();
        foreach (array_chunk(array_map('strval', array_keys($all)), 500) as $chunk) {
            $stmt = $pdo->prepare("SELECT domain, COUNT(*) FROM domains WHERE domain IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") GROUP BY domain");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $counts[(string) $row[0]] = (int) $row[1];
            $stmt->closeCursor();
        }
        $best = array();
        foreach ($ancestors as $host => $names) {
            foreach ($names as $name) {
                if (isset($counts[$name])) {
                    $best[(string) $host] = array('name' => $name, 'count' => $counts[$name]);
                    break;
                }
            }
        }
        if ($check !== null && $check($best) === false) return null;

        $rows = array();
        foreach (array_chunk(array_values(array_unique(array_map('strval', array_column($best, 'name')))), 500) as $chunk) {
            $stmt = $pdo->prepare("
                SELECT d.id, d.domain, d.active, d.expiry_date, r.name AS registrar_name, ra.username, o.name AS owner_name
                FROM domains AS d
                LEFT JOIN registrar_accounts AS ra ON ra.id = d.account_id
                LEFT JOIN registrars AS r ON r.id = ra.registrar_id
                LEFT JOIN owners AS o ON o.id = d.owner_id
                WHERE d.domain IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")
                ORDER BY d.id");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_OBJ) as $row) {
                $rows[(string) $row->domain][] = array('id' => (int) $row->id, 'label' => self::candidateLabel($row), 'active' => (int) $row->active,
                    'expiry_date' => (string) $row->expiry_date);
            }
            $stmt->closeCursor();
        }
        $parents = array();
        foreach ($best as $host => $entry) {
            if (isset($rows[$entry['name']])) $parents[(string) $host] = array('name' => $entry['name'], 'rows' => $rows[$entry['name']]);
        }
        return $parents;
    }

    // The most specific stored domain a host sits strictly under (see parentCandidates()), or null
    public static function bestParent(\PDO $pdo, $host)
    {
        $candidates = self::parentCandidates($pdo, $host);
        return $candidates ? $candidates[0] : null;
    }

    // One subdomain with its parent's name, or null
    public function get($id)
    {
        $stmt = $this->pdo->prepare("
            SELECT s.*, d.domain AS domain_name, d.active AS domain_active
            FROM subdomains AS s
            LEFT JOIN domains AS d ON d.id = s.domain_id
            WHERE s.id = :id");
        $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_OBJ);
        $stmt->closeCursor();
        return $row ?: null;
    }

    // How many subdomains a domain has
    public function countForDomain($domain_id)
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM subdomains WHERE domain_id = :domain_id");
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $count;
    }

    // How many subdomains each of the domains has: domain id => count (domains with none left out)
    public function countsForDomains(array $domain_ids)
    {
        $counts = array();
        foreach (array_chunk(DomainHostingLinks::sortedIds($domain_ids), ChangeHistory::MAX_CHUNK) as $chunk) {
            $stmt = $this->pdo->query("SELECT domain_id, COUNT(*) FROM subdomains WHERE domain_id IN (" . implode(',', $chunk) . ") GROUP BY domain_id");
            foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $counts[(int) $row[0]] = (int) $row[1];
            $stmt->closeCursor();
        }
        return $counts;
    }

    // The SQL for the linked live certificate with the latest expiry date (the lowest id on a tie), for subdomain $alias
    public static function liveCertificateSql($alias, $column = 'id')
    {
        return "(SELECT sc." . $column . " FROM ssl_certs AS sc WHERE sc.subdomain_id = " . $alias . ".id AND sc.active IN "
            . SslList::LIVE_STATUSES . " ORDER BY sc.expiry_date DESC, sc.id ASC LIMIT 1)";
    }

    /*
     * A domain's subdomains for its card, by name, up to $limit: each with its status, IP address, hosting services,
     * and its live certificate (see liveCertificateSql())
     */
    public function forDomain($domain_id, $limit = self::CARD_LIMIT)
    {
        $stmt = $this->pdo->prepare("
            SELECT s.id, s.subdomain, s.active, s.ip_id, ip.name AS ip_name, ip.ip,
                   " . self::liveCertificateSql('s') . " AS ssl_id,
                   " . self::liveCertificateSql('s', 'name') . " AS ssl_name,
                   " . self::liveCertificateSql('s', 'expiry_date') . " AS ssl_expiry_date
            FROM subdomains AS s
            LEFT JOIN ip_addresses AS ip ON ip.id = s.ip_id
            WHERE s.domain_id = :domain_id
            ORDER BY s.subdomain ASC, s.id ASC
            LIMIT " . max(1, (int) $limit));
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_OBJ);
        $stmt->closeCursor();
        $services = (new SubdomainHostingLinks($this->pdo))->forDomains(array_map(function ($row) {
            return (int) $row->id;
        }, $rows));
        foreach ($rows as $row) $row->services = $services[(int) $row->id] ?? array();
        return $rows;
    }

    /*
     * A domain's subdomains for the certificate pages' Subdomain menu: id => name, by name, the first $limit read in the
     * query itself, plus $also (the chosen one) when it's the domain's and wasn't among them
     */
    public function choicesForDomain($domain_id, $limit = self::MENU_LIMIT, $also = 0)
    {
        $stmt = $this->pdo->prepare("SELECT id, subdomain FROM subdomains WHERE domain_id = :domain_id ORDER BY subdomain, id LIMIT " . max(1, (int) $limit));
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $choices = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $choices[(int) $row[0]] = (string) $row[1];
        $stmt->closeCursor();
        if ((int) $also > 0 && !isset($choices[(int) $also])) {
            $stmt = $this->pdo->prepare("SELECT id, subdomain FROM subdomains WHERE id = :id AND domain_id = :domain_id");
            $stmt->bindValue('id', (int) $also, \PDO::PARAM_INT);
            $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(\PDO::FETCH_NUM);
            $stmt->closeCursor();
            if ($row) $choices[(int) $row[0]] = (string) $row[1];
        }
        return $choices;
    }

    // The most subdomains the certificate pages' menu lists for one domain
    const MENU_LIMIT = 1000;

    /*
     * The certificate pages' Subdomain menu, after Domain: the chosen domain's subdomains (None by default), with the
     * restore generation the form is drawn under. js/ssl-subdomain-menu.js fetches the list again when the Domain menu
     * changes (subdomains/for-domain.php). Without JavaScript it lists the subdomains of the domain the form was drawn
     * with, so changing the domain and choosing one of its subdomains takes two saves.
     */
    public static function certificateMenu(Form $form, \PDO $pdo, $domain_id, $selected, $was = null, $domain_was = null,
                                           $generation = null)
    {
        $domain_was = $domain_was ?? $domain_id;
        // A form shown again after a failed save keeps the generation it was first drawn under (see RestoreGeneration)
        $generation = RestoreGeneration::valid($generation) ? $generation : RestoreGeneration::current();
        $choices = (int) $domain_id > 0 ? (new self($pdo))->choicesForDomain($domain_id, self::MENU_LIMIT, (int) $selected) : array();
        $html = $form->showDropdownTop('new_subdomain_id', _('Subdomain'), _('The subdomain this certificate covers, if any.'), '', '',
            false, false, array('subdomain-menu' => '1', 'domain-field' => $form->fieldId('new_domain_id'),
                'url' => WEB_ROOT . '/subdomains/for-domain.php', 'none' => _('None'),
                'error' => _("This domain's subdomains couldn't be loaded. Reload the page to try again.")));
        $html .= $form->showDropdownOption('0', _('None'), (string) (int) $selected);
        // The chosen one stays listed even past the limit (choicesForDomain() adds it), so an ordinary edit never drops
        // the link
        $listed = $choices;
        foreach ($listed as $id => $name) {
            $html .= $form->showDropdownOption((string) $id, htmlspecialchars($name, ENT_QUOTES, 'UTF-8'), (string) (int) $selected);
        }
        $html .= $form->showDropdownBottom('', 'new_subdomain_id');
        $html .= $form->showInputHidden('subdomain_generation', (string) $generation);
        $html .= $form->showInputHidden('subdomain_was', (string) (int) ($was ?? $selected));
        $html .= $form->showInputHidden('subdomain_domain_was', (string) (int) $domain_was);
        return $html;
    }

    // The field error for an IP address that no longer exists
    public static function ipGoneMessage()
    {
        return _('That IP address no longer exists. Choose another one.');
    }

    // The status names, as the pages show them
    public static function statusNames()
    {
        return array(self::LIVE => _('Live'), self::INACTIVE => _('Inactive'));
    }

    // ===== Writes =====

    /*
     * Locks the domains (ascending ids), then returns their rows: id => object (id, domain, active). Domains that are
     * gone are left out.
     */
    protected function lockDomains(array $domain_ids)
    {
        $domain_ids = DomainHostingLinks::sortedIds($domain_ids);
        if (!$domain_ids) return array();
        $stmt = $this->pdo->query("SELECT id, domain, active FROM domains WHERE id IN (" . implode(',', $domain_ids) . ") ORDER BY id FOR UPDATE");
        $rows = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_OBJ) as $row) $rows[(int) $row->id] = $row;
        $stmt->closeCursor();
        return $rows;
    }

    // Locks a subdomain's row and returns it, or null when it's gone
    protected function lockSubdomain($id)
    {
        $stmt = $this->pdo->prepare("SELECT * FROM subdomains WHERE id = :id FOR UPDATE");
        $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_OBJ);
        $stmt->closeCursor();
        return $row ?: null;
    }

    // Locks the certificates linked to the subdomains and returns their ids
    protected function lockCertificates(array $subdomain_ids)
    {
        $subdomain_ids = DomainHostingLinks::sortedIds($subdomain_ids);
        if (!$subdomain_ids) return array();
        $stmt = $this->pdo->query("SELECT id FROM ssl_certs WHERE subdomain_id IN (" . implode(',', $subdomain_ids) . ") ORDER BY id FOR UPDATE");
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $stmt->closeCursor();
        return $ids;
    }

    /*
     * Adds ($id 0) or saves a subdomain, in its own transaction, under the locks in the class comment. $typed is what was
     * typed into the Subdomain field (a label or a full hostname), $ip_id 0 for none, and $notes already sanitised.
     * $drawn holds what the form was drawn with: 'generation' (see RestoreGeneration), 'parent_name' (the chosen
     * parent's name), 'full' (true: the field holds the full hostname, always on Edit and on Add unless readAsFull() says
     * otherwise, and 'parent_name' is required), and on Edit 'name' (the subdomain's name). Returns array('status',
     * 'errors', 'id'), with status 'saved', 'errors' (field => message, nothing saved), 'busy', 'changed' (drawn before a restore, or the subdomain
     * or parent changed meanwhile), 'gone' (the subdomain was deleted), or 'unavailable' (no usable generation).
     */
    public function save($id, $domain_id, $typed, $ip_id, array $service_ids, $active, $notes, $user_id, array $drawn)
    {
        $id = (int) $id;
        $result = function ($status, array $errors = array(), $saved_id = 0) {
            return array('status' => $status, 'errors' => $errors, 'id' => (int) $saved_id);
        };

        if (RestoreGeneration::current() === null) return $result('unavailable');
        if (!RestoreGeneration::matches($drawn['generation'] ?? '')) return $result('changed');
        $service_ids = DomainHostingLinks::sortedIds($service_ids);
        $active = (int) $active === self::LIVE ? self::LIVE : self::INACTIVE;

        if (!self::lockHostnames($this->pdo)) return $result('busy');
        $hosting_locked = false;
        try {
            if (!Hosting::lock($this->pdo, Hosting::PAGE_WAIT)) return $result('busy');
            $hosting_locked = true;

            $this->pdo->beginTransaction();
            $history = (new ChangeHistory($this->pdo))->start(ChangeHistory::SOURCE_USER, $user_id);

            $old = $id > 0 ? $this->get($id) : null;
            if ($id > 0 && !$old) {
                $this->pdo->rollBack();
                return $result('gone');
            }
            $domains = $this->lockDomains(array_filter(array((int) $domain_id, $old ? (int) $old->domain_id : 0)));
            $current = $id > 0 ? $this->lockSubdomain($id) : null;
            if ($id > 0 && (!$current || (int) $current->domain_id !== (int) $old->domain_id)) {
                $this->pdo->rollBack();
                return $result($current ? 'changed' : 'gone');
            }
            if ($id > 0 && ((isset($drawn['name']) && (string) $current->subdomain !== (string) $drawn['name'])
                    || (isset($drawn['parent_was']) && (int) $current->domain_id !== (int) $drawn['parent_was']))) {
                $this->pdo->rollBack();
                return $result('changed');
            }
            $cert_ids = $id > 0 ? $this->lockCertificates(array($id)) : array();

            $errors = array();
            $parent = $domains[(int) $domain_id] ?? null;
            if (!$parent) {
                $errors['new_domain_id'] = _('Choose the domain the subdomain belongs to.');
            } elseif (((string) ($drawn['parent_name'] ?? '') !== '' || !empty($drawn['full']))
                && (string) $parent->domain !== (string) ($drawn['parent_name'] ?? '')) {
                $this->pdo->rollBack();
                return $result('changed');
            }

            // Edit's field holds the full hostname, so it's never added to the parent's name (a name that doesn't sit
            // under the chosen parent is refused below)
            if (!empty($drawn['full'])) {
                $full = Domain::normalize(trim((string) $typed));
            } else {
                $full = $parent ? self::fullName($typed, $parent->domain) : '';
            }
            // A parent Edit picked itself for a renamed subdomain (see subdomains/edit.php) is checked again now that the
            // hostname lock is held: it has to still be the one most specific stored domain the name sits under
            if ($parent && !empty($drawn['auto_parent'])) {
                $best = self::bestParent($this->pdo, $full);
                if (!$best || count($best['rows']) !== 1 || (int) $best['rows'][0]['id'] !== (int) $domain_id) {
                    $this->pdo->rollBack();
                    return $result('changed');
                }
            }
            if ($parent) {
                $name_error = self::nameError($full, $parent->domain, !empty($drawn['full']));
                if ($name_error !== '') $errors['new_subdomain'] = $name_error;
            }

            if (!isset($errors['new_subdomain']) && $full !== '') {
                $stmt = $this->pdo->prepare("SELECT id FROM subdomains WHERE subdomain = :name AND id <> :id LIMIT 1");
                $stmt->bindValue('name', $full, \PDO::PARAM_STR);
                $stmt->bindValue('id', $id, \PDO::PARAM_INT);
                $stmt->execute();
                if ($stmt->fetchColumn() !== false) $errors['new_subdomain'] = sprintf(_('%s is already a subdomain.'), $full);
                $stmt->closeCursor();
            }
            // A name stored as a domain says so, even when it isn't under the chosen domain, since that's why it's
            // refused (typing another domain's name would otherwise only hear that it has to be under this one)
            // It also takes the place of "Choose the domain", since no domain could make it save
            if ($full !== '' && self::isStoredDomain($this->pdo, $full)) {
                $errors['new_subdomain'] = self::storedAsDomainMessage($full);
                unset($errors['new_domain_id']);
            }

            if ((int) $ip_id > 0) {
                $stmt = $this->pdo->prepare("SELECT id FROM ip_addresses WHERE id = :id");
                $stmt->bindValue('id', (int) $ip_id, \PDO::PARAM_INT);
                $stmt->execute();
                if ($stmt->fetchColumn() === false) $errors['new_ip_id'] = self::ipGoneMessage();
                $stmt->closeCursor();
            }

            $links = new SubdomainHostingLinks($this->pdo);
            $locked_links = $id > 0 ? $links->lockedForDomains(array($id)) : array();
            $current_services = $locked_links[$id] ?? array();
            // Each chosen service has to exist, and a Cancelled one is refused unless the subdomain is already linked to
            // it, as Add Domains and Edit Domain check them (run under the hosting lock, after the domain rows are
            // locked, see Hosting::serviceError()). The limit is checked first, so a post with a long list of services
            // is refused before each one is read.
            if (DomainHostingLinks::overLimit($service_ids, $current_services)) {
                $errors[DomainHostingLinks::FIELD] = SubdomainHostingLinks::limitMessage();
            } else {
                $service_errors = Hosting::servicesErrors($this->pdo, $service_ids, $current_services);
                if ($service_errors) $errors[DomainHostingLinks::FIELD] = reset($service_errors);
            }

            if ($errors) {
                $this->pdo->rollBack();
                return $result('errors', $errors);
            }

            $now = gmdate('Y-m-d H:i:s');
            $moved = $id > 0 && (int) $current->domain_id !== (int) $parent->id;
            $renamed = $id > 0 && (string) $current->subdomain !== $full;

            if ($id === 0) {
                $stmt = $this->pdo->prepare("
                    INSERT INTO subdomains
                    (domain_id, subdomain, ip_id, notes, active, creation_type_id, created_by, insert_time, update_time)
                    VALUES
                    (:domain_id, :subdomain, :ip_id, :notes, :active, :creation_type_id, :created_by, :insert_time, :update_time)");
                $stmt->bindValue('creation_type_id', (int) (new System())->getCreationTypeId('Manual'), \PDO::PARAM_INT);
                $stmt->bindValue('created_by', (int) $user_id, \PDO::PARAM_INT);
                $stmt->bindValue('insert_time', $now, \PDO::PARAM_STR);
                $stmt->bindValue('update_time', $now, \PDO::PARAM_STR);
            } else {
                $before = $history->capture('subdomain', array($id));
                $stmt = $this->pdo->prepare("
                    UPDATE subdomains
                    SET domain_id = :domain_id, subdomain = :subdomain, ip_id = :ip_id, notes = :notes, active = :active,
                        update_time = :update_time
                    WHERE id = :id");
                $stmt->bindValue('update_time', $now, \PDO::PARAM_STR);
                $stmt->bindValue('id', $id, \PDO::PARAM_INT);
            }
            $stmt->bindValue('domain_id', (int) $parent->id, \PDO::PARAM_INT);
            $stmt->bindValue('subdomain', $full, \PDO::PARAM_STR);
            $stmt->bindValue('ip_id', max(0, (int) $ip_id), \PDO::PARAM_INT);
            $stmt->bindValue('notes', (string) $notes, \PDO::PARAM_STR);
            $stmt->bindValue('active', $active, \PDO::PARAM_INT);
            $stmt->execute();

            if ($id === 0) {
                $id = (int) $this->pdo->lastInsertId();
                $history->created('subdomain', $id);
            } else {
                $history->compare($before);
            }

            if ($links->set($id, $service_ids, $current_services, $now)) {
                $history->recordServicesMany(array($id => array($current_services, $service_ids)), '', 'subdomain');
            }

            // A move takes its certificates' domain with it, so each one's domain is always its subdomain's parent
            if ($moved && $cert_ids) {
                $cert_before = $history->capture('ssl', $cert_ids, array('domain_id'));
                $this->pdo->query("UPDATE ssl_certs SET domain_id = " . (int) $parent->id . ", update_time = " . $this->pdo->quote($now)
                    . " WHERE id IN (" . implode(',', $cert_ids) . ")");
                $history->compare($cert_before, 'side_effect');
                // A new domain means each certificate's last lookup describes another site, so its details and refresh
                // schedule are cleared, as Edit SSL Certificate does when a certificate's domain changes (the issuer the
                // reset clears is recorded going to none, read under the status row's lock first)
                $ssl_queue = new SslQueue();
                if ($ssl_queue->isAvailable()) {
                    foreach ($cert_ids as $cert_id) {
                        if ($history->enabled()) {
                            $stmt = $this->pdo->prepare("SELECT refreshed_issuer FROM ssl_cert_status WHERE ssl_id = :ssl_id FOR UPDATE");
                            $stmt->bindValue('ssl_id', (int) $cert_id, \PDO::PARAM_INT);
                            $stmt->execute();
                            $old_issuer = (string) $stmt->fetchColumn();
                            $stmt->closeCursor();
                            if ($old_issuer !== '') $history->record('ssl', (int) $cert_id, 'issuer', $old_issuer, '', '', '', '', 'side_effect');
                        }
                        $ssl_queue->resetStatus((int) $cert_id);
                    }
                }
            }
            // A new name or parent is looked up again from scratch by Find Missing SSL Certificates
            if ($moved || $renamed) SslFind::deleteSubdomainStatus($this->pdo, array($id));

            $history->finish();
            $this->pdo->commit();
            return $result('saved', array(), $id);

        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        } finally {
            if ($hosting_locked) Hosting::unlock($this->pdo);
            self::unlockHostnames($this->pdo);
        }
    }

    /*
     * Adds many subdomains at once, all or nothing, in one transaction (the Bulk Updater's Add Subdomains, see
     * SubdomainBulk), under the locks in the class comment. $rows lists each hostname as its preview showed it:
     * array('name' (its stored form), 'domain_id' (the chosen parent), 'domain' (the parent's name), 'candidates' (the id
     * of every domain row the parent's name had at the preview)). $settings is what the preview showed for the IP
     * address ('ip': null for none, or array('id', 'name', 'ip')) and the hosting services ('services': id =>
     * array('name')). $notes is already sanitised, and $generation is the restore generation the preview was made under.
     * Returns array('status', 'errors', 'ids'), with status 'saved' (ids: the new subdomains' ids, in $rows' order),
     * 'errors' (field => message: the IP address or a service gone, a service cancelled, or too many services),
     * 'busy' (a named lock, a deadlock, or a lock wait timeout), 'changed' (a hostname, a domain, or a setting isn't
     * what the preview showed), 'changed_generation' (a backup was restored since the preview), or 'unavailable' (no
     * usable generation). Nothing is saved unless it's 'saved', and the first outcome that applies wins: the
     * generation, then a gone or over-limit setting, then any other change.
     */
    public function addMany(array $rows, array $settings, $active, $notes, $user_id, $generation)
    {
        $result = function ($status, array $errors = array(), array $ids = array()) {
            return array('status' => $status, 'errors' => $errors, 'ids' => $ids);
        };

        if (RestoreGeneration::current() === null) return $result('unavailable');
        if (!RestoreGeneration::matches($generation)) return $result('changed_generation');
        $active = (int) $active === self::LIVE ? self::LIVE : self::INACTIVE;
        $service_ids = DomainHostingLinks::sortedIds(array_keys($settings['services'] ?? array()));
        $ip = $settings['ip'] ?? null;

        if (!self::lockHostnames($this->pdo)) return $result('busy');
        $hosting_locked = false;
        try {
            if (!Hosting::lock($this->pdo, Hosting::PAGE_WAIT)) return $result('busy');
            $hosting_locked = true;

            // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
            $this->pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
            $this->pdo->beginTransaction();
            $history = (new ChangeHistory($this->pdo))->start(ChangeHistory::SOURCE_BULK, $user_id, SubdomainBulk::HISTORY_ACTION, (string) $notes);

            // Every domain row each parent's name had at the preview, chosen or not, so none of them can be deleted
            // before the commit (a domain can't be added or renamed meanwhile either, since that takes the hostname lock)
            // Each name's candidates once (every hostname under a name carries the same ids)
            $by_name = array();
            foreach ($rows as $row) {
                if (!isset($by_name[(string) $row['domain']])) $by_name[(string) $row['domain']] = DomainHostingLinks::sortedIds($row['candidates']);
            }
            $candidates = array();
            foreach ($by_name as $name => $ids) {
                foreach ($ids as $candidate_id) $candidates[$candidate_id] = (string) $name;
            }
            $locked = $this->lockDomains(array_keys($candidates));
            $changed = false;
            foreach ($candidates as $candidate_id => $name) {
                if (!isset($locked[$candidate_id]) || (string) $locked[$candidate_id]->domain !== $name) $changed = true;
            }

            // The hostnames, read again now the rows are locked: none stored since, and each one's most specific stored
            // domain name and its rows still as the preview showed them (a row count that's changed stops before the
            // rows are read)
            $names = array_column($rows, 'name');
            // host => its parent's name
            $expected = array_column($rows, 'domain', 'name');
            if (!$changed && (self::storedNames($this->pdo, $names) || self::storedDomainNames($this->pdo, $names))) $changed = true;
            if (!$changed) {
                $parents = self::bestParentsMany($this->pdo, $names, function (array $best) use ($expected, $by_name) {
                    foreach ($expected as $host => $name) {
                        if (!isset($best[$host]) || $best[$host]['name'] !== (string) $name || $best[$host]['count'] !== count($by_name[(string) $name])) return false;
                    }
                    return true;
                });
                if ($parents === null) {
                    $changed = true;
                } else {
                    // Each name's rows are read once, so comparing one host under each name compares them all
                    $compared = array();
                    foreach ($expected as $host => $name) {
                        if (isset($compared[(string) $name])) continue;
                        $compared[(string) $name] = true;
                        if (DomainHostingLinks::sortedIds(array_column($parents[$host]['rows'] ?? array(), 'id')) !== $by_name[(string) $name]) $changed = true;
                    }
                }
            }

            // The settings, under shared locks so they stay as shown until the commit: one gone, cancelled, or over the
            // limit is an error under its field, and one whose name or address differs is a change
            $errors = array();
            if ($ip !== null) {
                $stmt = $this->pdo->prepare("SELECT id, `name`, ip FROM ip_addresses WHERE id = :id LOCK IN SHARE MODE");
                $stmt->bindValue('id', (int) $ip['id'], \PDO::PARAM_INT);
                $stmt->execute();
                $ip_now = $stmt->fetch(\PDO::FETCH_ASSOC);
                $stmt->closeCursor();
                if (!$ip_now) {
                    $errors['new_ip_id'] = self::ipGoneMessage();
                } elseif ((string) $ip_now['name'] !== (string) $ip['name'] || (string) $ip_now['ip'] !== (string) $ip['ip']) {
                    $changed = true;
                }
            }
            if (count($service_ids) > DomainHostingLinks::MAX_SERVICES) {
                $errors[DomainHostingLinks::FIELD] = SubdomainHostingLinks::limitMessage();
            } elseif ($service_ids) {
                // Run under the hosting lock and after the domain rows are locked (see Hosting::serviceError())
                $service_errors = Hosting::servicesErrors($this->pdo, $service_ids);
                if ($service_errors) {
                    $errors[DomainHostingLinks::FIELD] = reset($service_errors);
                } else {
                    $stmt = $this->pdo->query("SELECT id, `name` FROM hosting_services WHERE id IN (" . implode(',', $service_ids) . ") ORDER BY id LOCK IN SHARE MODE");
                    foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $service) {
                        if ((string) $service[1] !== (string) ($settings['services'][(int) $service[0]]['name'] ?? '')) $changed = true;
                    }
                    $stmt->closeCursor();
                }
            }

            if ($errors) {
                $this->pdo->rollBack();
                return $result('errors', $errors);
            }
            if ($changed) {
                $this->pdo->rollBack();
                return $result('changed');
            }

            $now = gmdate('Y-m-d H:i:s');
            $stmt = $this->pdo->prepare("
                INSERT INTO subdomains
                (domain_id, subdomain, ip_id, notes, active, creation_type_id, created_by, insert_time, update_time)
                VALUES
                (:domain_id, :subdomain, :ip_id, :notes, :active, :creation_type_id, :created_by, :insert_time, :update_time)");
            $creation_type_id = (int) (new System())->getCreationTypeId('Bulk Updater');
            $ids = array();
            $sets = array();
            foreach ($rows as $row) {
                $stmt->bindValue('domain_id', (int) $row['domain_id'], \PDO::PARAM_INT);
                $stmt->bindValue('subdomain', (string) $row['name'], \PDO::PARAM_STR);
                $stmt->bindValue('ip_id', $ip !== null ? (int) $ip['id'] : 0, \PDO::PARAM_INT);
                $stmt->bindValue('notes', (string) $notes, \PDO::PARAM_STR);
                $stmt->bindValue('active', $active, \PDO::PARAM_INT);
                $stmt->bindValue('creation_type_id', $creation_type_id, \PDO::PARAM_INT);
                $stmt->bindValue('created_by', (int) $user_id, \PDO::PARAM_INT);
                $stmt->bindValue('insert_time', $now, \PDO::PARAM_STR);
                $stmt->bindValue('update_time', $now, \PDO::PARAM_STR);
                $stmt->execute();
                $id = (int) $this->pdo->lastInsertId();
                $history->created('subdomain', $id);
                $ids[] = $id;
                if ($service_ids) $sets[$id] = array($service_ids, array());
            }
            // Every new subdomain's hosting links at once (each create snapshot records its final services, so no
            // separate service record is needed)
            if ($sets) (new SubdomainHostingLinks($this->pdo))->setMany($sets, $now);

            $history->finish();
            $this->pdo->commit();
            return $result('saved', array(), $ids);

        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            // A deadlock or a lock wait timeout wrote nothing, and the same preview can be applied again
            if (SslBulk::isBusy($e)) return $result('busy');
            throw $e;
        } finally {
            if ($hosting_locked) Hosting::unlock($this->pdo);
            self::unlockHostnames($this->pdo);
        }
    }

    /*
     * Deletes a subdomain, in its own transaction: its hosting links and its Find status go with it, and its
     * certificates are kept with no subdomain (their domain is unchanged). $drawn holds the 'name' and 'parent_was' the
     * page was drawn with, when it has them, and its 'generation'. Returns 'deleted', 'gone', 'changed' (it was renamed or
     * moved to another parent while the page was open, or a backup was restored), or 'unavailable' (no usable
     * generation, see RestoreGeneration).
     */
    public function delete($id, $user_id, array $drawn = array())
    {
        $id = (int) $id;
        try {
            $this->pdo->beginTransaction();
            $history = (new ChangeHistory($this->pdo))->start(ChangeHistory::SOURCE_USER, $user_id);
            $old = $this->get($id);
            if (!$old) {
                $this->pdo->rollBack();
                return 'gone';
            }
            $this->lockDomains(array((int) $old->domain_id));
            $current = $this->lockSubdomain($id);
            if (isset($drawn['generation']) && RestoreGeneration::current() === null) {
                $this->pdo->rollBack();
                return 'unavailable';
            }
            if (isset($drawn['generation']) && !RestoreGeneration::matches($drawn['generation'])) {
                $this->pdo->rollBack();
                return 'changed';
            }
            if (!$current || (int) $current->domain_id !== (int) $old->domain_id
                || (isset($drawn['name']) && (string) $current->subdomain !== (string) $drawn['name'])
                || (isset($drawn['parent_was']) && (int) $current->domain_id !== (int) $drawn['parent_was'])) {
                $this->pdo->rollBack();
                return $current ? 'changed' : 'gone';
            }
            $this->deleteLocked(array($id), $history);
            $history->finish();
            $this->pdo->commit();
            return 'deleted';
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /*
     * Deletes the domains' subdomains, inside the caller's transaction, after it has locked the domains (Edit Domain's
     * and the Bulk Updater's domain deletes). Each delete is recorded, and their certificates are kept with no
     * subdomain. Returns how many subdomains were deleted. Nothing happens before the database update.
     */
    public function deleteForDomains(array $domain_ids, ChangeHistoryOperation $history, array $known_ssl_ids = array())
    {
        if (!self::isAvailable($this->pdo)) return 0;
        $ids = array();
        foreach (array_chunk(DomainHostingLinks::sortedIds($domain_ids), ChangeHistory::MAX_CHUNK) as $chunk) {
            $stmt = $this->pdo->query("SELECT id FROM subdomains WHERE domain_id IN (" . implode(',', $chunk) . ") ORDER BY id FOR UPDATE");
            $ids = array_merge($ids, array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
            $stmt->closeCursor();
        }
        if (!$ids) return 0;
        // Every certificate of these domains (a subdomain's has its parent as its domain), and any the caller read before
        // its transaction ($known_ssl_ids, which Domain::unlinkSslCertificatesRecorded() locks too), is locked here in one
        // ascending pass, before deleteLocked() touches the subdomains' ones, so this keeps the ascending certificate
        // order the domain delete's own unlink and the SSL Bulk Updater use
        $cert_ids = array_map('intval', $known_ssl_ids);
        foreach (array_chunk(DomainHostingLinks::sortedIds($domain_ids), ChangeHistory::MAX_CHUNK) as $chunk) {
            $stmt = $this->pdo->query("SELECT id FROM ssl_certs WHERE domain_id IN (" . implode(',', $chunk) . ")");
            $cert_ids = array_merge($cert_ids, array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
            $stmt->closeCursor();
        }
        foreach (array_chunk(DomainHostingLinks::sortedIds($cert_ids), ChangeHistory::MAX_CHUNK) as $chunk) {
            $this->pdo->query("SELECT id FROM ssl_certs WHERE id IN (" . implode(',', $chunk) . ") ORDER BY id FOR UPDATE")->closeCursor();
        }
        $this->deleteLocked($ids, $history);
        return count($ids);
    }

    // Deletes locked subdomains (see delete() and deleteForDomains())
    protected function deleteLocked(array $ids, ChangeHistoryOperation $history)
    {
        $ids = DomainHostingLinks::sortedIds($ids);
        if (!$ids) return;
        $history->deleting('subdomain', $ids, true);
        foreach (array_chunk($ids, ChangeHistory::MAX_CHUNK) as $chunk) {
            $cert_ids = $this->lockCertificates($chunk);
            if ($cert_ids) {
                $before = $history->capture('ssl', $cert_ids, array('subdomain_id'));
                $this->pdo->query("UPDATE ssl_certs SET subdomain_id = 0 WHERE id IN (" . implode(',', $cert_ids) . ")");
                $history->compare($before, 'side_effect');
            }
            (new SubdomainHostingLinks($this->pdo))->deleteForDomains($chunk);
            SslFind::deleteSubdomainStatus($this->pdo, $chunk);
            $this->pdo->query("DELETE FROM subdomains WHERE id IN (" . implode(',', $chunk) . ")");
        }
    }

    /*
     * The daily cleanup (Maintenance): subdomains whose domain is gone, links whose subdomain or hosting service is gone,
     * and certificates whose subdomain is gone (set back to 0), in two maintenance actions, each in its own transaction
     * (from 5.0.0). In the first, each orphaned subdomain gets a delete row with its snapshot and its certificates a
     * subdomain_id change (see deleteLocked()), and the link rows go with their subdomain (a link to a hosting service
     * that's gone is a repair, not recorded). In the second, each certificate that pointed at a subdomain already gone
     * gets a subdomain_id change. Two transactions, so the certificates are never locked out of id order: the first
     * locks them as any subdomain delete does, and the second locks them all at once, in id order. $user_id is who
     * started the cleanup (0 for DomainMOD itself). A quiet day records nothing. Nothing happens before the database
     * update.
     */
    public static function sweepOrphans(\PDO $pdo, $user_id = 0)
    {
        if (!self::isAvailable($pdo)) return;
        self::cleanupAction($pdo, $user_id, function (ChangeHistoryOperation $history_op) use ($pdo) {
            $stmt = $pdo->query("
                SELECT s.id
                FROM subdomains AS s
                LEFT JOIN domains AS d ON d.id = s.domain_id
                WHERE d.id IS NULL
                ORDER BY s.id
                FOR UPDATE");
            $orphans = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            $stmt->closeCursor();
            if ($orphans) (new self($pdo))->deleteLocked($orphans, $history_op);
            $pdo->exec("
                DELETE shs
                FROM subdomain_hosting_services AS shs
                LEFT JOIN subdomains AS s ON s.id = shs.subdomain_id
                LEFT JOIN hosting_services AS hs ON hs.id = shs.service_id
                WHERE s.id IS NULL OR hs.id IS NULL");
        });
        self::cleanupAction($pdo, $user_id, function (ChangeHistoryOperation $history_op) use ($pdo) {
            $stmt = $pdo->query("
                SELECT sc.id
                FROM ssl_certs AS sc
                LEFT JOIN subdomains AS s ON s.id = sc.subdomain_id
                WHERE sc.subdomain_id <> 0
                  AND s.id IS NULL
                ORDER BY sc.id
                FOR UPDATE");
            $gone = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            $stmt->closeCursor();
            foreach (array_chunk($gone, ChangeHistory::MAX_CHUNK) as $chunk) {
                $history_before = $history_op->capture('ssl', $chunk, array('subdomain_id'));
                $pdo->exec("UPDATE ssl_certs SET subdomain_id = 0 WHERE id IN (" . implode(',', $chunk) . ")");
                $history_op->compare($history_before);
            }
        });
    }

    // One of sweepOrphans()' maintenance actions, in its own transaction: $work does the changes, and the action is
    // finished just before the commit
    protected static function cleanupAction(\PDO $pdo, $user_id, callable $work)
    {
        $pdo->beginTransaction();
        try {
            $history_op = (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_MAINTENANCE, (int) $user_id, 'cleanup');
            $work($history_op);
            $history_op->finish();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /*
     * The certificate pages' check of their Subdomain choice, inside their transaction after they've locked the domain:
     * '' when it can be saved, or the message to show. A choice left as the form was drawn ($subdomain_was) isn't
     * checked against the generation, so ordinary edits keep working without a writable temp folder. A changed choice
     * needs subdomains (after a restore of an older backup they're gone), the generation the form was drawn under, and
     * a subdomain of the chosen domain.
     */
    public static function certificateChoiceError(\PDO $pdo, $domain_id, $subdomain_id, $subdomain_was, $generation)
    {
        if ((int) $subdomain_id === 0 && (int) $subdomain_was === 0) return '';
        if (!self::isAvailable($pdo)) return (int) $subdomain_id === 0 ? '' : self::unavailableChoiceMessage();
        if ((int) $subdomain_id !== (int) $subdomain_was) {
            if (RestoreGeneration::current() === null) return RestoreGeneration::unavailableMessage();
            if (!RestoreGeneration::matches($generation)) return RestoreGeneration::changedMessage();
        }
        return (new self($pdo))->pairError($domain_id, $subdomain_id);
    }

    /*
     * The certificate pages' check of a domain and subdomain pair, under the caller's transaction, after it has locked
     * the domain: returns '' when the subdomain (0 for none) can be saved with the domain, or the field error. The
     * subdomain is locked too.
     */
    public function pairError($domain_id, $subdomain_id)
    {
        if ((int) $subdomain_id === 0) return '';
        $row = $this->lockSubdomain((int) $subdomain_id);
        if (!$row) return _('That subdomain no longer exists. Choose another one.');
        if ((int) $row->domain_id !== (int) $domain_id) return _("The subdomain has to be one of the chosen domain's subdomains.");
        return '';
    }

} //@formatter:on
