<?php
/**
 * /classes/DomainMOD/FeeAssign.php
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
 * Which fee each domain, SSL certificate, and hosting service uses, and its stored cost, worked out by one set of rules
 * for every page and task that writes a fee_id (OPTIONAL-FEES plan, Greg's choices, 2026-11-27):
 *
 * - An item's group is its registrar and TLD (domains), provider and type (SSL certificates), or provider, type, and
 *   billing term (hosting services). A fee is valid for an item when it exists and belongs to the item's group.
 * - An item keeps a valid fee. Only an item without one (fee_id 0, the id of a fee that no longer exists, or a fee from
 *   another group) is given its group's fee, or 0 when the group has none.
 * - A group's fee, when it has more than one (older "set to 0" runs could add a $0 fee beside a priced one), is the one
 *   most of its items already use, the lowest id on a tie, so the result never depends on row order.
 * - An item's stored cost is always worked out from the fee it ends up with (0 with no fee): a domain's renewal fee plus
 *   its misc fee, and its privacy fee when privacy is on, and an SSL certificate's or hosting service's renewal fee
 *   plus its misc fee (one billing term's cost).
 * - A fee_id whose fee no longer exists is cleared to 0 before a new fee is added (clearDangling()), so a new fee that
 *   takes the deleted fee's id can never price an item it wasn't meant for.
 *
 * The methods never start, commit, or roll back a transaction and take no locks: their callers own both, and take the
 * fee-change named lock (or for hosting, the hosting lock) before their first item-row lock. Every query is plain SQL
 * that MariaDB, MySQL, and SQLite all run. Hosting services also get 1 added to their revision whenever their fee or
 * cost changes, so an Edit Hosting Service form opened before the change is refused as stale.
 */
class FeeAssign
{
    // Each section's item table, fee table, and group columns (named the same in both tables)
    const SECTIONS = array(
        'domain' => array('items' => 'domains', 'fees' => 'fees', 'group' => array('registrar_id', 'tld')),
        'ssl' => array('items' => 'ssl_certs', 'fees' => 'ssl_fees', 'group' => array('ssl_provider_id', 'type_id')),
        'hosting' => array('items' => 'hosting_services', 'fees' => 'hosting_fees',
            'group' => array('hosting_id', 'type_id', 'billing_term')));

    // How many ids a fallback repair (see captureMissing()) updates in one statement
    const ID_BATCH = 1000;

    // The ids captureMissing() fixed, by section, when a temporary table couldn't be created (null while it has one)
    protected static $captured = array();

    protected static function section($section)
    {
        if (!isset(self::SECTIONS[$section])) throw new \InvalidArgumentException('Unknown fee section: ' . $section);
        return self::SECTIONS[$section];
    }

    // The item and fee tables a section's repairs need (see RestoreRecovery)
    public static function tables($section)
    {
        $config = self::section($section);
        return array($config['items'], $config['fees']);
    }

    /*
     * The columns a section's repairs read or write, by table, so a restore can check them first (see RestoreRecovery):
     * an old backup's tables can lack newer ones
     */
    public static function columns($section)
    {
        $config = self::section($section);
        $item_columns = array_merge(array('id', 'fee_id', 'total_cost', 'fee_fixed'), $config['group']);
        $fee_columns = array_merge(array('id', 'renewal_fee', 'misc_fee'), $config['group']);
        if ($section === 'domain') {
            $item_columns[] = 'privacy';
            $fee_columns[] = 'privacy_fee';
        }
        if ($section === 'hosting') $item_columns[] = 'revision';
        return array($config['items'] => $item_columns, $config['fees'] => $fee_columns);
    }

    /*
     * The condition, on the item table (or $alias), that an item's fee is valid: it exists and belongs to the item's
     * group
     */
    public static function validSql($section, $alias = null)
    {
        $config = self::section($section);
        $item = $alias ?? $config['items'];
        $conditions = array('vf.id = ' . $item . '.fee_id');
        foreach ($config['group'] as $column) $conditions[] = 'vf.' . $column . ' = ' . $item . '.' . $column;
        return 'EXISTS (SELECT 1 FROM ' . $config['fees'] . ' AS vf WHERE ' . implode(' AND ', $conditions) . ')';
    }

    /*
     * The condition, on the item table (or $alias), that an item has no usable fee: fee_id 0, or the id of a fee that no
     * longer exists. It's what the Missing Fees sections, the Dashboard, and the lists' "No fee" count all use, so a
     * count and the table it links to never disagree.
     */
    public static function missingSql($section, $alias = null)
    {
        $config = self::section($section);
        $item = $alias ?? $config['items'];
        return '(' . $item . ".fee_id = '0' OR NOT EXISTS (SELECT 1 FROM " . $config['fees'] . ' AS mf WHERE mf.id = '
            . $item . '.fee_id))';
    }

    // An item's cost from the fee joined as f, on the item table (or $alias): see the class comment
    public static function costSql($section, $alias = null)
    {
        $item = $alias ?? self::section($section)['items'];
        if ($section === 'domain') {
            return "f.renewal_fee + f.misc_fee + CASE WHEN " . $item . ".privacy = '1' THEN f.privacy_fee ELSE 0 END";
        }
        return 'f.renewal_fee + f.misc_fee';
    }

    /*
     * The fee to give an item of a group that has no valid fee: the group's fee most of its items use, the lowest id on
     * a tie, or 0 when the group has none. $group holds the group's values by column name.
     */
    public static function pickId(\PDO $pdo, $section, array $group)
    {
        $config = self::section($section);
        $conditions = array();
        $uses = array();
        $params = array();
        foreach ($config['group'] as $n => $column) {
            $conditions[] = 'f.' . $column . ' = :g' . $n;
            $uses[] = 'u.' . $column . ' = f.' . $column;
            $params['g' . $n] = $group[$column] ?? null;
        }
        $stmt = $pdo->prepare("
            SELECT f.id
            FROM " . $config['fees'] . " AS f
            WHERE " . implode(' AND ', $conditions) . "
            ORDER BY (SELECT COUNT(*) FROM " . $config['items'] . " AS u WHERE u.fee_id = f.id AND " . implode(' AND ', $uses) . ") DESC, f.id ASC
            LIMIT 1" . self::currentRead($pdo));
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $stmt->execute();
        $fee_id = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $fee_id === false ? 0 : (int) $fee_id;
    }

    /*
     * Every group's fee (see pickId()), read once: a list of array('id' => fee id, column => value...) for each group
     * that has a fee, in a fixed order
     */
    public static function picks(\PDO $pdo, $section)
    {
        $config = self::section($section);
        $columns = array();
        $uses = array();
        foreach ($config['group'] as $column) {
            $columns[] = 'f.' . $column;
            $uses[] = 'u.' . $column . ' = f.' . $column;
        }
        $rows = $pdo->query("
            SELECT f.id, " . implode(', ', $columns) . ",
                (SELECT COUNT(*) FROM " . $config['items'] . " AS u WHERE u.fee_id = f.id AND " . implode(' AND ', $uses) . ") AS uses
            FROM " . $config['fees'] . " AS f
            ORDER BY " . implode(', ', $columns) . ", uses DESC, f.id ASC" . self::currentRead($pdo))->fetchAll(\PDO::FETCH_ASSOC);
        $picks = array();
        foreach ($rows as $row) {
            $key = self::groupKey($config, $row);
            if (isset($picks[$key])) continue;
            $pick = array('id' => (int) $row['id']);
            foreach ($config['group'] as $column) $pick[$column] = $row[$column];
            $picks[$key] = $pick;
        }
        return array_values($picks);
    }

    protected static function groupKey(array $config, array $row)
    {
        $key = array();
        foreach ($config['group'] as $column) $key[] = (string) $row[$column];
        return implode("\x1f", $key);
    }

    /*
     * The fee and cost for one item, before it's saved (adding or editing an item): its current fee when that's valid
     * for $group, otherwise the group's fee (pickId()), or 0. Returns array(fee id, cost), the cost worked out from the
     * same fee row, so a caller can never save one fee's id with another's cost. $privacy is the domain's privacy (1 or
     * 0), and is ignored for the other sections.
     */
    public static function itemFee(\PDO $pdo, $section, array $group, $current_fee_id = 0, $privacy = 0)
    {
        $config = self::section($section);
        $current_fee_id = (int) $current_fee_id;
        $fee = $current_fee_id !== 0 ? self::feeRow($pdo, $section, $current_fee_id) : false;
        if ($fee !== false) {
            foreach ($config['group'] as $column) {
                if ((string) $fee[$column] !== (string) ($group[$column] ?? '')) {
                    $fee = false;
                    break;
                }
            }
        }
        if ($fee === false) {
            $pick = self::pickId($pdo, $section, $group);
            $fee = $pick !== 0 ? self::feeRow($pdo, $section, $pick) : false;
        }
        if ($fee === false) return array(0, 0);
        return array((int) $fee['id'], self::feeCost($section, $fee, $privacy));
    }

    // A fee's row (its id, group columns, and amounts), or false when it doesn't exist
    protected static function feeRow(\PDO $pdo, $section, $fee_id)
    {
        $config = self::section($section);
        $stmt = $pdo->prepare("
            SELECT *
            FROM " . $config['fees'] . "
            WHERE id = :fee_id" . self::currentRead($pdo));
        $stmt->bindValue('fee_id', (int) $fee_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row;
    }

    /*
     * A fee row's cost for an item (see the class comment), as a two-decimal string, as DECIMAL(10,2) stores it. A
     * negative amount (the CSV importer can store one, such as a credit in the misc fee) keeps its sign, as the SQL
     * recalculations (costSql()) keep it, so saving an item gives the same cost a recalculation would.
     */
    public static function feeCost($section, array $fee, $privacy = 0)
    {
        $cents = self::signedCents($fee['renewal_fee']) + self::signedCents($fee['misc_fee']);
        if ($section === 'domain' && (int) $privacy === 1) $cents += self::signedCents($fee['privacy_fee']);
        return ($cents < 0 ? '-' : '') . HostingFee::fromCents(abs($cents));
    }

    // A stored amount in cents, with its sign (HostingFee::toCents() reads only the amount)
    protected static function signedCents($amount)
    {
        $amount = trim((string) $amount);
        $cents = HostingFee::toCents($amount);
        return $amount !== '' && $amount[0] === '-' ? -$cents : $cents;
    }

    /*
     * Applies the rules to every item in a section, or to the items $scope_sql picks (a condition on the item table,
     * starting with " AND ", with its values bound from $params): each item without a valid fee gets its group's fee
     * (or 0), each item keeps a valid one, and every item's stored cost is worked out again from its fee. Returns how
     * many items' fees changed.
     */
    public static function resolve(\PDO $pdo, $section, $scope_sql = '', array $params = array())
    {
        $config = self::section($section);
        $items = $config['items'];
        $valid = self::validSql($section);
        $revision = $section === 'hosting' ? ', revision = revision + 1' : '';
        $changed = 0;

        // The groups that have an item without a valid fee, and every group's fee, both read before any item changes, so
        // the order the groups are worked through can't matter
        $stmt = $pdo->prepare("
            SELECT DISTINCT " . implode(', ', $config['group']) . "
            FROM " . $items . "
            WHERE NOT " . $valid . $scope_sql . self::currentRead($pdo));
        self::execute($stmt, $params);
        $groups = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$groups) {
            self::updateCosts($pdo, $section, $scope_sql, $params);
            return 0;
        }
        $picks = array();
        foreach (self::picks($pdo, $section) as $pick) $picks[self::groupKey($config, $pick)] = $pick['id'];

        foreach ($groups as $group) {
            $conditions = array();
            $group_params = array();
            foreach ($config['group'] as $n => $column) {
                $conditions[] = $column . ' = :g' . $n;
                $group_params['g' . $n] = $group[$column];
            }
            $pick = $picks[self::groupKey($config, $group)] ?? 0;
            // An item without a valid fee gets its group's fee, or none when the group has no fee
            $stmt = $pdo->prepare("
                UPDATE " . $items . "
                SET fee_id = :pick" . $revision . "
                WHERE " . implode(' AND ', $conditions) . "
                  AND NOT " . $valid . ($pick === 0 ? " AND fee_id <> '0'" : '') . $scope_sql);
            self::execute($stmt, array('pick' => $pick) + $group_params + $params);
            $changed += $stmt->rowCount();
        }

        self::updateCosts($pdo, $section, $scope_sql, $params);
        return $changed;
    }

    /*
     * Works out the stored cost of every item in a section (or the items $scope_sql picks, see resolve()) again from the
     * fee it uses, 0 with no fee, and sets fee_fixed to match. Hosting services whose cost changes get 1 added to their
     * revision.
     */
    public static function updateCosts(\PDO $pdo, $section, $scope_sql = '', array $params = array())
    {
        $config = self::section($section);
        $items = $config['items'];
        $cost = "COALESCE((SELECT " . self::costSql($section) . " FROM " . $config['fees'] . " AS f WHERE f.id = " . $items . ".fee_id), 0)";
        $revision = $section === 'hosting' ? ', revision = revision + CASE WHEN total_cost <> ' . $cost . ' THEN 1 ELSE 0 END' : '';
        $stmt = $pdo->prepare("
            UPDATE " . $items . "
            SET fee_fixed = CASE WHEN EXISTS (SELECT 1 FROM " . $config['fees'] . " AS xf WHERE xf.id = " . $items . ".fee_id) THEN '1' ELSE '0' END" . $revision . ",
                total_cost = " . $cost . "
            WHERE 1 = 1" . $scope_sql);
        self::execute($stmt, $params);
    }

    /*
     * Clears every fee_id in a section whose fee no longer exists to 0, with its cost, so a fee added later that takes
     * the deleted fee's id can't price the item. Returns the items it cleared, as item id => the old fee id, for the
     * caller to record. The callers that add a fee call it first, in the same transaction.
     */
    public static function clearDangling(\PDO $pdo, $section)
    {
        $config = self::section($section);
        $items = $config['items'];
        $dangling = self::danglingSql($section, $items);
        $cleared = array();
        foreach ($pdo->query("
            SELECT id, fee_id
            FROM " . $items . "
            WHERE " . $dangling . "
            ORDER BY id" . self::currentRead($pdo))->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $cleared[(int) $row['id']] = (int) $row['fee_id'];
        }
        if (!$cleared) return array();
        $revision = $section === 'hosting' ? ', revision = revision + 1' : '';
        $pdo->exec("
            UPDATE " . $items . "
            SET fee_id = '0', total_cost = '0', fee_fixed = '0'" . $revision . "
            WHERE " . $dangling);
        return $cleared;
    }

    // The condition, on the item table (or $alias), that an item's fee_id is a fee that no longer exists
    protected static function danglingSql($section, $alias = null)
    {
        $config = self::section($section);
        $item = $alias ?? $config['items'];
        return $item . ".fee_id <> '0' AND NOT EXISTS (SELECT 1 FROM " . $config['fees'] . " AS df WHERE df.id = " . $item . ".fee_id)";
    }

    /*
     * A ChangeHistoryOperation::captureCosts() branch for the items clearDangling() will clear, on the item alias i. A
     * fee page that clears them captures it before the clear, beside its own branches, so each one's cost is recorded
     * from what it was (an item in another group from its old cost to 0) in the same action. An item in two branches is
     * captured once.
     */
    public static function danglingScope($section)
    {
        return array(' AND ' . self::danglingSql($section, 'i'), array());
    }

    /*
     * Records each item clearDangling() cleared in the Change History, as an explicit change from the deleted fee to "No
     * fee" (the usual comparison skips fee_id, and a cost that was already 0 wouldn't show a change). A caller that gives
     * the items a fee afterwards (the "Set All Missing Fees to 0" pages, see repairMissing()) passes $pdo and calls it
     * after that, so each change ends at the fee the item has now, its replacement fee, with that fee's id as the new
     * display (see ChangeHistoryListColumns::valueText()), or at "No fee" when it got none.
     */
    public static function recordCleared(ChangeHistoryOperation $op, $section, array $cleared, ?\PDO $pdo = null)
    {
        $current = ($pdo !== null && $cleared && $op->enabled()) ? self::currentFeeIds($pdo, $section, array_keys($cleared)) : array();
        foreach ($cleared as $id => $old_fee_id) {
            $new_fee_id = $current[(int) $id] ?? 0;
            $op->record($section, $id, 'fee_id', (string) $old_fee_id, (string) $new_fee_id, '', '',
                $new_fee_id !== 0 ? (string) $new_fee_id : '');
        }
    }

    // The fee_id each of these items has now, by item id, read in batches of ID_BATCH
    protected static function currentFeeIds(\PDO $pdo, $section, array $ids)
    {
        $config = self::section($section);
        $fee_ids = array();
        foreach (array_chunk(array_map('intval', $ids), self::ID_BATCH) as $chunk) {
            foreach ($pdo->query("
                SELECT id, fee_id
                FROM " . $config['items'] . "
                WHERE id IN (" . implode(',', $chunk) . ")")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $fee_ids[(int) $row['id']] = (int) $row['fee_id'];
            }
        }
        return $fee_ids;
    }

    /*
     * The name of the temporary table that holds the ids of the items a repair will change, fixed before any fee is
     * added (see captureMissing())
     */
    protected static function repairTable($section)
    {
        return 'domainmod_fee_repair_' . $section;
    }

    /*
     * Fixes which items a repair will change, before it adds any fee: the ids of the items with no fee (after
     * clearDangling(), fee_id 0), or only those in one group ($group, by column name), go into a temporary table, so a
     * fee added afterwards that takes a deleted fee's id can't make an item look priced. Hosting services with a billing
     * term no fee can use are left out, since no fee can be added for them. Returns how many items it holds.
     */
    public static function captureMissing(\PDO $pdo, $section, array $group = array())
    {
        $config = self::section($section);
        $table = self::repairTable($section);
        $conditions = array("fee_id = '0'");
        $params = array();
        foreach ($group as $column => $value) {
            if (!in_array($column, $config['group'], true)) continue;
            $conditions[] = $column . ' = :' . $column;
            $params[$column] = $value;
        }
        if ($section === 'hosting') $conditions[] = "billing_term IN ('" . implode("', '", array_map('intval', Hosting::BILLING_TERMS)) . "')";
        $select = "
            SELECT id
            FROM " . $config['items'] . "
            WHERE " . implode(' AND ', $conditions);

        /*
         * Where a temporary table can't be created (no permission, or a server that refuses one inside a transaction),
         * the ids are kept in memory instead, as ChangeHistoryOperation::captureCosts() falls back, still fixed before
         * any fee is added, and assignCaptured() then updates them in batches
         */
        self::$captured[$section] = null;
        try {
            self::dropTemporary($pdo, $table);
            $pdo->exec((self::sqlite($pdo) ? "CREATE TEMP TABLE " : "CREATE TEMPORARY TABLE ") . $table . " (id INT UNSIGNED NOT NULL PRIMARY KEY)");
        } catch (\PDOException $e) {
            $stmt = $pdo->prepare($select . " ORDER BY id");
            self::execute($stmt, $params);
            self::$captured[$section] = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            $stmt->closeCursor();
            return count(self::$captured[$section]);
        }
        $stmt = $pdo->prepare("
            INSERT INTO " . $table . " (id)" . $select);
        self::execute($stmt, $params);
        return (int) $pdo->query("SELECT COUNT(*) FROM " . $table)->fetchColumn();
    }

    // The groups of the items captureMissing() holds, each as its values by column name, in a fixed order
    public static function capturedGroups(\PDO $pdo, $section)
    {
        $config = self::section($section);
        $columns = implode(', ', array_map(function ($column) {
            return 'i.' . $column;
        }, $config['group']));
        if (isset(self::$captured[$section])) {
            $groups = array();
            foreach (array_chunk(self::$captured[$section], self::ID_BATCH) as $ids) {
                foreach ($pdo->query("
                    SELECT DISTINCT " . $columns . "
                    FROM " . $config['items'] . " AS i
                    WHERE i.id IN (" . implode(',', $ids) . ")")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $groups[self::groupKey($config, $row)] = $row;
                }
            }
            ksort($groups);
            return array_values($groups);
        }
        return $pdo->query("
            SELECT DISTINCT " . $columns . "
            FROM " . $config['items'] . " AS i
            JOIN " . self::repairTable($section) . " AS r ON r.id = i.id
            ORDER BY " . $columns)->fetchAll(\PDO::FETCH_ASSOC);
    }

    /*
     * Gives $fee_id to the items captureMissing() holds in its group ($group, by column name), with their cost from it,
     * and with $timestamp (when given) as their update time, as the fee pages have always set it. Returns how many items
     * it gave the fee to.
     */
    public static function assignCaptured(\PDO $pdo, $section, $fee_id, array $group, $timestamp = null)
    {
        $config = self::section($section);
        $table = self::repairTable($section);
        $conditions = array();
        $params = array('fee_id' => (int) $fee_id);
        $update_time = '';
        if ($timestamp !== null) {
            $update_time = ', update_time = :update_time';
            $params['update_time'] = (string) $timestamp;
        }
        foreach ($config['group'] as $n => $column) {
            $conditions[] = $column . ' = :g' . $n;
            $params['g' . $n] = $group[$column] ?? null;
        }
        $revision = $section === 'hosting' ? ', revision = revision + 1' : '';
        $scopes = array();
        if (isset(self::$captured[$section])) {
            foreach (array_chunk(self::$captured[$section], self::ID_BATCH) as $ids) {
                $scopes[] = " AND id IN (" . implode(',', $ids) . ") AND " . implode(' AND ', $conditions);
            }
        } else {
            $scopes[] = " AND id IN (SELECT id FROM " . $table . ") AND " . implode(' AND ', $conditions);
        }
        $count = 0;
        foreach ($scopes as $scope) {
            $stmt = $pdo->prepare("
                UPDATE " . $config['items'] . "
                SET fee_id = :fee_id" . $revision . $update_time . "
                WHERE 1 = 1" . $scope);
            self::execute($stmt, $params);
            $count += $stmt->rowCount();
            $cost_params = $params;
            unset($cost_params['fee_id'], $cost_params['update_time']);
            self::updateCosts($pdo, $section, $scope, $cost_params);
        }
        return $count;
    }

    // Drops captureMissing()'s temporary table
    public static function releaseCaptured(\PDO $pdo, $section)
    {
        if (isset(self::$captured[$section])) {
            unset(self::$captured[$section]);
            return;
        }
        self::dropTemporary($pdo, self::repairTable($section));
    }

    // Drops a temporary table, if it's there (SQLite, which the unit tests use, has no DROP TEMPORARY TABLE)
    protected static function dropTemporary(\PDO $pdo, $table)
    {
        $pdo->exec((self::sqlite($pdo) ? "DROP TABLE IF EXISTS temp." : "DROP TEMPORARY TABLE IF EXISTS ") . $table);
    }

    /*
     * A shared locking read inside a transaction on MariaDB or MySQL, so the fees and their usage are read as they are
     * now, under the caller's fee-change (or hosting) lock, rather than from a snapshot the transaction took before it,
     * which could miss a fee another request added and committed while this one waited for the lock. Outside a
     * transaction, and on SQLite (the unit tests), a plain read is current already.
     */
    protected static function currentRead(\PDO $pdo)
    {
        return !self::sqlite($pdo) && $pdo->inTransaction() ? ' LOCK IN SHARE MODE' : '';
    }

    protected static function sqlite(\PDO $pdo)
    {
        return $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    /*
     * "Set all missing fees to 0" for a section: clears dangling fee_ids (see clearDangling()), fixes the items with no
     * fee (captureMissing()), and for each of their groups uses the group's existing fee (pickId()) or, when it has
     * none, adds a 0 fee in $currency_id, then gives that fee to those items only. A priced item is never changed, and no
     * group gets a second fee. Returns array('repaired' => items given a fee, 'added' => fees added, 'added_ids' => the
     * added fees' ids (for their create rows in the Change History), 'cleared' => clearDangling()'s list).
     */
    public static function repairMissing(\PDO $pdo, $section, $currency_id, $timestamp)
    {
        $cleared = self::clearDangling($pdo, $section);
        self::captureMissing($pdo, $section);
        $repaired = 0;
        $added = 0;
        $added_ids = array();
        foreach (self::capturedGroups($pdo, $section) as $group) {
            $fee_id = self::pickId($pdo, $section, $group);
            if ($fee_id === 0) {
                $fee_id = $added_ids[] = self::insertZeroFee($pdo, $section, $group, $currency_id, $timestamp);
                $added++;
            }
            $repaired += self::assignCaptured($pdo, $section, $fee_id, $group, $timestamp);
        }
        self::releaseCaptured($pdo, $section);
        return array('repaired' => $repaired, 'added' => $added, 'added_ids' => $added_ids, 'cleared' => $cleared);
    }

    // Adds a fee of 0 for a group, in $currency_id, and returns its id
    protected static function insertZeroFee(\PDO $pdo, $section, array $group, $currency_id, $timestamp)
    {
        $config = self::section($section);
        $amounts = $section === 'domain'
            ? array('initial_fee', 'renewal_fee', 'transfer_fee', 'privacy_fee', 'misc_fee')
            : array('initial_fee', 'renewal_fee', 'misc_fee');
        $columns = array_merge($config['group'], $amounts, array('currency_id', 'fee_fixed', 'insert_time'));
        $values = array();
        foreach ($config['group'] as $n => $column) $values[] = ':g' . $n;
        foreach ($amounts as $amount) $values[] = "'0.00'";
        $values = array_merge($values, array(':currency_id', "'1'", ':timestamp'));
        $stmt = $pdo->prepare("
            INSERT INTO " . $config['fees'] . "
            (" . implode(', ', $columns) . ")
            VALUES
            (" . implode(', ', $values) . ")");
        $params = array('currency_id' => (int) $currency_id, 'timestamp' => (string) $timestamp);
        foreach ($config['group'] as $n => $column) $params['g' . $n] = $group[$column];
        self::execute($stmt, $params);
        return (int) $pdo->lastInsertId();
    }

    /*
     * Add Fee's "Use the Existing Fee": gives an existing fee to the items in its group with no fee (after
     * clearDangling()), as the Add Fee pages do with a new one, with $timestamp (when given) as their update time.
     * Returns array('repaired' => items given the fee, 'cleared' => clearDangling()'s list), or false when the fee
     * doesn't exist.
     */
    public static function attach(\PDO $pdo, $section, $fee_id, $timestamp = null)
    {
        $config = self::section($section);
        $fee = self::feeRow($pdo, $section, $fee_id);
        if ($fee === false) return false;
        $cleared = self::clearDangling($pdo, $section);
        $group = array();
        foreach ($config['group'] as $column) $group[$column] = $fee[$column];
        self::captureMissing($pdo, $section, $group);
        $repaired = self::assignCaptured($pdo, $section, $fee['id'], $group, $timestamp);
        self::releaseCaptured($pdo, $section);
        return array('repaired' => $repaired, 'cleared' => $cleared);
    }

    /*
     * How many items in a group have no usable fee (see missingSql()), for Add Fee's "Use the Existing Fee", and for a
     * hosting group, only those with a billing term a fee can use
     */
    public static function missingInGroup(\PDO $pdo, $section, array $group)
    {
        $config = self::section($section);
        $conditions = array(self::missingSql($section));
        $params = array();
        foreach ($config['group'] as $n => $column) {
            $conditions[] = $column . ' = :g' . $n;
            $params['g' . $n] = $group[$column] ?? null;
        }
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM " . $config['items'] . "
            WHERE " . implode(' AND ', $conditions));
        self::execute($stmt, $params);
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $count;
    }

    /*
     * After a fee is saved on its Edit Fee page: the items using it, in its group, get their cost worked out again from
     * it, and the items in its group with no fee (after clearDangling()) are given it. An item using another valid fee
     * in the group keeps that fee. With $timestamp, the items using the fee in its group get it as their update time, as
     * the Edit Fee pages have always set it. Returns clearDangling()'s list.
     */
    public static function feeSaved(\PDO $pdo, $section, $fee_id, $timestamp = null)
    {
        $config = self::section($section);
        $fee = self::feeRow($pdo, $section, $fee_id);
        if ($fee === false) return array();
        $cleared = self::clearDangling($pdo, $section);
        $group = array();
        foreach ($config['group'] as $column) $group[$column] = $fee[$column];
        self::captureMissing($pdo, $section, $group);
        self::assignCaptured($pdo, $section, $fee['id'], $group);
        self::releaseCaptured($pdo, $section);

        $conditions = array('fee_id = :scope_fee');
        $params = array('scope_fee' => (int) $fee['id']);
        foreach ($config['group'] as $n => $column) {
            $conditions[] = $column . ' = :scope_g' . $n;
            $params['scope_g' . $n] = $fee[$column];
        }
        self::updateCosts($pdo, $section, ' AND ' . implode(' AND ', $conditions), $params);
        if ($timestamp !== null) {
            $stmt = $pdo->prepare("
                UPDATE " . $config['items'] . "
                SET update_time = :update_time
                WHERE " . implode(' AND ', $conditions));
            self::execute($stmt, array('update_time' => (string) $timestamp) + $params);
        }
        return $cleared;
    }

    // Runs a statement with its values, binding whole numbers as integers
    protected static function execute(\PDOStatement $stmt, array $params)
    {
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $stmt->execute();
    }

} //@formatter:on
