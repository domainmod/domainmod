<?php
/**
 * /classes/DomainMOD/LastAdministrator.php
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
 * Keeps at least one active administrator who isn't read-only, so a save can never leave an installation that nobody
 * can manage (such as its only administrator making themselves read-only). keepsOne() runs inside the save's
 * transaction, before the save's own write, and its locking read holds the administrators' rows until the transaction
 * ends, so two administrators who demote each other at the same moment can't both succeed: the second waits for the
 * first, and then finds it's the last one left.
 */
class LastAdministrator
{
    /*
     * Whether an active administrator who isn't read-only is left once user $user_id has $admin, $read_only, and
     * $active (1 or 0, all 0 for a user being deleted). It locks the rows of every such administrator as they are now.
     */
    public static function keepsOne($pdo, $user_id, $admin, $read_only, $active)
    {
        $stmt = $pdo->prepare("
            SELECT id
            FROM users
            WHERE admin = '1'
              AND `read_only` = '0'
              AND active = '1'
            ORDER BY id
            FOR UPDATE");
        $stmt->execute();
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $stmt->closeCursor();

        // The user as they'll be after the save, in place of how they are now
        $ids = array_values(array_diff($ids, array((int) $user_id)));
        if ((int) $admin === 1 && (int) $read_only === 0 && (int) $active === 1) $ids[] = (int) $user_id;

        return count($ids) > 0;
    }

    /*
     * Whether user $user_id (the administrator making the save) is still an active administrator who isn't read-only,
     * by a locking read made after keepsOne(), inside the same transaction. The page checked their role before the
     * transaction began, so this catches an administrator demoted by a save that committed while theirs waited for the
     * lock. An administrator who is still one already has their row locked by keepsOne(), so this read doesn't wait.
     */
    public static function stillManages($pdo, $user_id)
    {
        $stmt = $pdo->prepare("
            SELECT id
            FROM users
            WHERE id = :user_id
              AND admin = '1'
              AND `read_only` = '0'
              AND active = '1'
            FOR UPDATE");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $found = $stmt->fetchColumn();
        $stmt->closeCursor();

        return (int) $user_id > 0 && (int) $found === (int) $user_id;
    }

    // Why a save by an administrator who has lost their access wasn't made
    public static function actorMessage()
    {
        return _('You are not authorized to perform that action.');
    }

    // Why a change to a user wasn't saved
    public static function editMessage()
    {
        return _("At least one active administrator who isn't read-only is needed, so this change wasn't saved.");
    }

    // Why a user wasn't deleted
    public static function deleteMessage()
    {
        return _("At least one active administrator who isn't read-only is needed, so this user wasn't deleted.");
    }
} //@formatter:on
