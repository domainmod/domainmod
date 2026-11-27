<?php
/**
 * /classes/DomainMOD/DomainHostingLinks.php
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
 * A domain's hosting services (the domain_hosting_services table, added by the 4.28.0 database update): one row per
 * domain and service. Every page reads and writes the links through this class. Writers hold the hosting lock
 * (Hosting::lock()) before their transaction, then lock the domains in id order (lockDomains()), then the link rows
 * (lockedForDomains()), so two requests always take their locks in the same order.
 */
class DomainHostingLinks
{
    // The first database version with the link table
    const AVAILABLE_FROM = '4.28.0';

    // The link table, the item table it links, and the link table's item id column (SubdomainHostingLinks links
    // subdomains the same way)
    const LINK_TABLE = 'domain_hosting_services';
    const ITEM_TABLE = 'domains';
    const ITEM_COLUMN = 'domain_id';

    // The most services a domain can have (Greg's choice, 2026-11-25)
    const MAX_SERVICES = 10;

    // The hidden field a form sends after its Hosting Services menu, since a browser sends nothing for a multiple-choice
    // menu with nothing chosen
    const MARKER = 'new_services_shown';

    // The bytes an export allows for each of a domain's links, on top of the row's own estimate (a name and a separator)
    const EXPORT_BYTES_PER_LINK = 260;

    // Seconds the column drop waits for a lock before leaving the column (as HostingLinkImport::DROP_LOCK_WAIT)
    const DROP_LOCK_WAIT = 10;

    // Whether the link table is available, by connection, worked out once per request
    protected static $available = array();

    protected $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /*
     * Whether the database has been updated to 4.28.0, so the link table exists and domains.service_id is gone. Until
     * it has, nothing reads or writes hosting links: the pages show no Hosting Services menu, column, filter, or action.
     */
    public static function isAvailable($pdo = null)
    {
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
        } catch (\Throwable $e) {
            return false; // no database to ask (such as a page rendered in a unit test)
        }
        if (!is_object($pdo)) return false;
        $key = spl_object_id($pdo);

        if (!isset(self::$available[$key])) {

            try {
                $version = $pdo->query("SELECT db_version FROM settings LIMIT 1")->fetchColumn();
            } catch (\Throwable $e) {
                $version = false;
            }
            self::$available[$key] = $version !== false && version_compare((string) $version, self::AVAILABLE_FROM, '>=');

        }

        return self::$available[$key];
    }

    // The link table's columns, for the restore's check of its shape
    const TABLE_COLUMNS = array('id', 'domain_id', 'service_id', 'insert_time');

    // The link table, as install/go.php and the 4.28.0 update create it
    public static function tableSql()
    {
        return "
        CREATE TABLE IF NOT EXISTS `domain_hosting_services` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `domain_id` INT(10) UNSIGNED NOT NULL,
            `service_id` INT(10) UNSIGNED NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `domain_service` (`domain_id`, `service_id`),
            KEY `service_domain` (`service_id`, `domain_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1";
    }

    // The menu's field name on the domain pages and the Bulk Updater (a list, so the form posts new_service_ids[])
    const FIELD = 'new_service_ids';

    /*
     * Whether a domain's new set of services breaks the limit: more than MAX_SERVICES, and adding at least one it didn't
     * have. A domain already over the limit (from a restored dump, say) can still have services taken away.
     */
    public static function overLimit(array $service_ids, array $current)
    {
        return count($service_ids) > self::MAX_SERVICES && (bool) array_diff($service_ids, $current);
    }

    /*
     * Whether a post chose a hosting service on a form opened before this code was deployed (it sends the old
     * new_service_id) while the database is still waiting for the 4.28.0 update. Before the update nothing writes links,
     * so such a post is refused rather than saved without its service (see legacyChoiceMessage()).
     */
    public static function legacyChoiceRefused($links_available, array $post)
    {
        return !$links_available && Hosting::postedInt($post['new_service_id'] ?? '0', 0) > 0;
    }

    // The message for legacyChoiceRefused()
    public static function legacyChoiceMessage()
    {
        return _('This form chose a hosting service, which can only be saved once Upgrade Database has run. Run it, then try again.');
    }

    // The message for a hosting service action used before the 4.28.0 update has added the links
    public static function unavailableMessage()
    {
        return _("Domains can be linked to hosting services after the next database update.");
    }

    // The message for more services than MAX_SERVICES
    public static function limitMessage()
    {
        return sprintf(ngettext('A domain can have up to %s hosting service.', 'A domain can have up to %s hosting services.',
            self::MAX_SERVICES), number_format(self::MAX_SERVICES));
    }

    // The message for a create form posted without its marker, from a form opened before the 4.28.0 update
    public static function checkServicesMessage()
    {
        return _('Please check the hosting services, then save again.');
    }

    // The message for a create form whose post arrived cut short (no marker and no old hosting service)
    public static function incompleteMessage()
    {
        return _("The form didn't arrive complete. Check every field, then save again.");
    }

    // Forgets the cached availability (the upgrade, and tests)
    public static function forgetAvailability()
    {
        self::$available = array();
    }

    /*
     * A posted list of service ids as whole numbers, sorted, without duplicates or zeros, or null when it isn't a list of
     * whole numbers (refused with Hosting::serviceGoneMessage()). Nothing posted is an empty list.
     */
    public static function postedIds($value)
    {
        if ($value === null || $value === '') return array();
        if (!is_array($value)) $value = array($value);
        $ids = array();
        foreach ($value as $item) {
            if (!is_string($item) && !is_int($item)) return null;
            $item = trim((string) $item);
            if ($item === '' || $item === '0') continue;
            if (!preg_match('/^[1-9][0-9]{0,9}$/', $item)) return null;
            $ids[(int) $item] = true;
        }
        $ids = array_keys($ids);
        sort($ids);
        return $ids;
    }

    // Sorted, unique whole-number ids
    public static function sortedIds(array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
        sort($ids);
        return $ids;
    }

    // Whether two lists hold the same ids, in any order
    public static function sameIds(array $a, array $b)
    {
        return self::sortedIds($a) === self::sortedIds($b);
    }

    /*
     * Each domain's services that still exist, for display (the list's cells, exports, Segment results, and the edit
     * form): domain id => list of array('id', 'name'), sorted by name, then id. Domains with none aren't in the array.
     * A plain read, so it never waits for a writer.
     */
    public function forDomains(array $domain_ids)
    {
        $domain_ids = self::sortedIds($domain_ids);
        $links = array();
        foreach (array_chunk($domain_ids, ChangeHistory::MAX_CHUNK) as $chunk) {
            $stmt = $this->pdo->query("
                SELECT dhs." . static::ITEM_COLUMN . ", hs.id, hs.name
                FROM " . static::LINK_TABLE . " AS dhs
                JOIN hosting_services AS hs ON hs.id = dhs.service_id
                WHERE dhs." . static::ITEM_COLUMN . " IN (" . implode(',', $chunk) . ")
                ORDER BY dhs." . static::ITEM_COLUMN . ", hs.name, hs.id");
            foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) {
                $links[(int) $row[0]][] = array('id' => (int) $row[1], 'name' => (string) $row[2]);
            }
            $stmt->closeCursor();
        }
        return $links;
    }

    // One domain's service ids that still exist, sorted (a plain read, for drawing a form)
    public function idsForDomain($domain_id)
    {
        $links = $this->forDomains(array((int) $domain_id));
        return self::sortedIds(array_column($links[(int) $domain_id] ?? array(), 'id'));
    }

    // Locks the domains (in id order) before any link row, as every writer does. Returns the ids that exist.
    public function lockDomains(array $domain_ids)
    {
        $domain_ids = self::sortedIds($domain_ids);
        $found = array();
        foreach (array_chunk($domain_ids, ChangeHistory::MAX_CHUNK) as $chunk) {
            $stmt = $this->pdo->query("
                SELECT id
                FROM " . static::ITEM_TABLE . "
                WHERE id IN (" . implode(',', $chunk) . ")
                ORDER BY id
                FOR UPDATE");
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) $found[] = (int) $id;
            $stmt->closeCursor();
        }
        return $found;
    }

    /*
     * The domains' link rows, read with FOR UPDATE on the link table alone, after the caller has locked the domains
     * (lockDomains()): domain id => sorted service ids, every domain in $domain_ids included (an empty list for none). It
     * never locks a hosting_services row. Links to a service that's gone are included, since they're still rows.
     */
    public function lockedForDomains(array $domain_ids)
    {
        $domain_ids = self::sortedIds($domain_ids);
        $links = array_fill_keys($domain_ids, array());
        foreach (array_chunk($domain_ids, ChangeHistory::MAX_CHUNK) as $chunk) {
            $stmt = $this->pdo->query("
                SELECT " . static::ITEM_COLUMN . ", service_id
                FROM " . static::LINK_TABLE . "
                WHERE " . static::ITEM_COLUMN . " IN (" . implode(',', $chunk) . ")
                ORDER BY " . static::ITEM_COLUMN . ", service_id
                FOR UPDATE");
            foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $links[(int) $row[0]][] = (int) $row[1];
            $stmt->closeCursor();
        }
        return $links;
    }

    // The ids among $service_ids that name a service that exists (a plain read)
    public function existingServiceIds(array $service_ids)
    {
        $service_ids = self::sortedIds($service_ids);
        if (!$service_ids) return array();
        $stmt = $this->pdo->query("SELECT id FROM hosting_services WHERE id IN (" . implode(',', $service_ids) . ") ORDER BY id");
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $stmt->closeCursor();
        return $ids;
    }

    /*
     * The services' names (id => name), with the ones that are gone left out, for the Change History's display text and
     * messages (a plain read)
     */
    public function names(array $service_ids)
    {
        $service_ids = self::sortedIds($service_ids);
        $names = array();
        foreach (array_chunk($service_ids, ChangeHistory::MAX_CHUNK) as $chunk) {
            $stmt = $this->pdo->query("SELECT id, `name` FROM hosting_services WHERE id IN (" . implode(',', $chunk) . ")");
            foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $names[(int) $row[0]] = (string) $row[1];
            $stmt->closeCursor();
        }
        return $names;
    }

    /*
     * Makes a domain's links exactly $service_ids (adds the missing ones, deletes the others), under the caller's locks
     * and transaction. $current is the domain's locked links (from lockedForDomains()). Refuses (throws) a set that
     * adds a service and is over MAX_SERVICES (see overLimit()). Returns whether anything changed.
     */
    public function set($domain_id, array $service_ids, array $current, $insert_time)
    {
        $service_ids = self::sortedIds($service_ids);
        $current = self::sortedIds($current);
        if (self::overLimit($service_ids, $current)) throw new \InvalidArgumentException('Too many hosting services');
        $add = array_values(array_diff($service_ids, $current));
        $delete = array_values(array_diff($current, $service_ids));

        if ($delete) {
            $this->pdo->query("
                DELETE FROM " . static::LINK_TABLE . "
                WHERE " . static::ITEM_COLUMN . " = " . (int) $domain_id . "
                  AND service_id IN (" . implode(',', $delete) . ")");
        }
        if ($add) $this->insertPairs(array_map(function ($service_id) use ($domain_id) {
            return array((int) $domain_id, $service_id);
        }, $add), $insert_time);

        return $add || $delete;
    }

    /*
     * set() for many domains at once ($sets maps domain id => array(new ids, locked current ids)), as Change Hosting
     * Services writes them: the removed pairs are deleted and the added pairs inserted in chunks, not a few statements
     * per domain, so a large batch holds the hosting lock briefly. Refuses (throws) before writing anything when any
     * domain breaks the limit (see overLimit()). Returns the domain ids that changed.
     */
    public function setMany(array $sets, $insert_time)
    {
        $delete = array();
        $insert = array();
        $changed = array();
        foreach ($sets as $domain_id => $set) {
            $new = self::sortedIds($set[0]);
            $current = self::sortedIds($set[1]);
            if (self::overLimit($new, $current)) throw new \InvalidArgumentException('Too many hosting services');
            foreach (array_diff($current, $new) as $service_id) $delete[] = '(' . (int) $domain_id . ', ' . (int) $service_id . ')';
            foreach (array_diff($new, $current) as $service_id) $insert[] = array((int) $domain_id, (int) $service_id);
            if ($new !== $current) $changed[] = (int) $domain_id;
        }
        foreach (array_chunk($delete, 500) as $chunk) {
            $this->pdo->query("DELETE FROM " . static::LINK_TABLE . " WHERE (" . static::ITEM_COLUMN . ", service_id) IN (" . implode(', ', $chunk) . ")");
        }
        if ($insert) $this->insertPairs($insert, $insert_time);
        return $changed;
    }

    /*
     * Adds one service to each domain that doesn't have it yet, under the caller's locks and transaction. $current is
     * the domains' locked links. Refuses (throws) when a domain would end up over MAX_SERVICES. Returns the domain ids
     * that changed.
     */
    public function add(array $domain_ids, $service_id, array $current, $insert_time)
    {
        $pairs = array();
        $changed = array();
        foreach (self::sortedIds($domain_ids) as $domain_id) {
            $links = $current[$domain_id] ?? array();
            if (in_array((int) $service_id, $links, true)) continue;
            if (count($links) + 1 > self::MAX_SERVICES) throw new \InvalidArgumentException('Too many hosting services');
            $pairs[] = array($domain_id, (int) $service_id);
            $changed[] = $domain_id;
        }
        if ($pairs) $this->insertPairs($pairs, $insert_time);
        return $changed;
    }

    // Removes one service from the domains, under the caller's locks and transaction. Returns the rows removed.
    public function remove(array $domain_ids, $service_id)
    {
        $removed = 0;
        foreach (array_chunk(self::sortedIds($domain_ids), ChangeHistory::MAX_CHUNK) as $chunk) {
            $stmt = $this->pdo->prepare("
                DELETE FROM " . static::LINK_TABLE . "
                WHERE service_id = :service_id
                  AND " . static::ITEM_COLUMN . " IN (" . implode(',', $chunk) . ")");
            $stmt->bindValue('service_id', (int) $service_id, \PDO::PARAM_INT);
            $stmt->execute();
            $removed += $stmt->rowCount();
        }
        return $removed;
    }

    // Deletes every link the domains have (a domain delete, in its transaction). Returns the rows removed.
    public function deleteForDomains(array $domain_ids)
    {
        $removed = 0;
        foreach (array_chunk(self::sortedIds($domain_ids), ChangeHistory::MAX_CHUNK) as $chunk) {
            $removed += $this->pdo->exec("DELETE FROM " . static::LINK_TABLE . " WHERE " . static::ITEM_COLUMN . " IN (" . implode(',', $chunk) . ")");
        }
        return $removed;
    }

    // Inserts (domain id, service id) pairs, 500 at a time
    protected function insertPairs(array $pairs, $insert_time)
    {
        foreach (array_chunk($pairs, 500) as $chunk) {
            $values = array();
            $params = array();
            foreach ($chunk as $n => $pair) {
                $values[] = "(:d" . $n . ", :s" . $n . ", :t" . $n . ")";
                $params['d' . $n] = (int) $pair[0];
                $params['s' . $n] = (int) $pair[1];
                $params['t' . $n] = $insert_time;
            }
            $stmt = $this->pdo->prepare("
                INSERT INTO " . static::LINK_TABLE . "
                (" . static::ITEM_COLUMN . ", service_id, insert_time)
                VALUES " . implode(', ', $values));
            foreach ($params as $name => $value) {
                $stmt->bindValue($name, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
            }
            $stmt->execute();
        }
    }

    /*
     * The Change History's stored values for a set of services (see ChangeHistoryOperation::recordServices()): the sorted
     * ids separated by commas, and the names at the time, sorted and separated by commas, cut on a character boundary
     * to fit 255 characters with "and N more" when they're cut. $names maps id => name (a service that's gone shows by
     * its id).
     */
    public static function historyValue(array $service_ids, array $names)
    {
        $service_ids = self::sortedIds($service_ids);
        $labels = array();
        foreach ($service_ids as $id) $labels[] = isset($names[$id]) ? (string) $names[$id] : '#' . $id;
        $collator = class_exists('\Collator') ? \Collator::create('root') : null;
        usort($labels, function ($a, $b) use ($collator) {
            return $collator ? $collator->compare($a, $b) : strcmp(Format::toLower($a), Format::toLower($b));
        });
        return array(implode(',', $service_ids), self::displayList($labels, 255));
    }

    /*
     * Names joined with ", ", cut to $max characters on a whole name, ending with "and N more" (translated) when any are
     * left out. A first name too long on its own is cut on a character boundary.
     */
    public static function displayList(array $labels, $max)
    {
        $all = implode(', ', $labels);
        if (mb_strlen($all, 'UTF-8') <= $max) return $all;

        $count = count($labels);
        for ($kept = $count - 1; $kept >= 1; $kept--) {
            $more = sprintf(ngettext('and %s more', 'and %s more', $count - $kept), number_format($count - $kept));
            $text = implode(', ', array_slice($labels, 0, $kept)) . ', ' . $more;
            if (mb_strlen($text, 'UTF-8') <= $max) return $text;
        }
        $more = sprintf(ngettext('and %s more', 'and %s more', $count - 1), number_format($count - 1));
        $room = max(1, $max - mb_strlen(', ' . $more, 'UTF-8'));
        return mb_substr($labels[0], 0, $room, 'UTF-8') . ($count > 1 ? ', ' . $more : '');
    }

    /*
     * Drops domains.service_id, after the 4.28.0 update block has committed, with every index whose only column is
     * service_id (whatever its name, since 4.27.0 may have reused one or named its own differently) in the same ALTER.
     * Any error is ignored, so a finished upgrade is never reported as failed: the column left behind is never read
     * again.
     */
    public static function dropLegacyColumn(\PDO $pdo)
    {
        $old_wait = null;
        try {
            $old_wait = $pdo->query("SELECT @@SESSION.lock_wait_timeout")->fetchColumn();
            $pdo->query("SET SESSION lock_wait_timeout = " . self::DROP_LOCK_WAIT);
            $alter = self::dropColumnSql($pdo);
            if ($alter !== '') $pdo->query($alter);
        } catch (\Throwable $e) {
            // Left for a later update to drop
        }
        try {
            if ($old_wait !== null && $old_wait !== false) {
                $pdo->query("SET SESSION lock_wait_timeout = " . (int) $old_wait);
            }
        } catch (\Throwable $e) {
            // The connection ends with the request anyway
        }
    }

    // The ALTER that drops domains.service_id and its single-column indexes, or '' when the column is already gone
    public static function dropColumnSql(\PDO $pdo)
    {
        $has_column = (int) $pdo->query("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'domains'
              AND COLUMN_NAME = 'service_id'")->fetchColumn() > 0;
        if (!$has_column) return '';

        $indexes = array();
        foreach ($pdo->query("
            SELECT INDEX_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'domains'")->fetchAll(\PDO::FETCH_NUM) as $row) {
            $indexes[(string) $row[0]][] = strtolower((string) $row[1]);
        }

        $parts = array();
        foreach ($indexes as $name => $columns) {
            if ($name !== 'PRIMARY' && $columns === array('service_id')) {
                $parts[] = "DROP INDEX `" . str_replace('`', '``', $name) . "`";
            }
        }
        $parts[] = "DROP `service_id`";
        return "ALTER TABLE `domains` " . implode(', ', $parts);
    }

} //@formatter:on
