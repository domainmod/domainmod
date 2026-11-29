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
     *
     * From 5.0.0 (see .data/plans/SSO-PLAN.local.md, "Break-glass"), wherever the users table has the password_sign_in
     * and password_proven columns, only administrators who also sign in with a password and have done so at least once
     * count, so a broken provider never locks everyone out. $password_sign_in and $password_proven are the user's after
     * the save (null keeps what they have).
     */
    public static function keepsOne($pdo, $user_id, $admin, $read_only, $active, $password_sign_in = null, $password_proven = null)
    {
        $ids = self::lockQualifying($pdo);
        return self::keepsOneOf($pdo, $ids, $user_id, $admin, $read_only, $active, $password_sign_in, $password_proven);
    }

    // Whether the users table has both break-glass columns (read once per request, see Sso::schema())
    public static function hasBreakGlassColumns($pdo)
    {
        try {
            return Sso::hasUserColumn($pdo, 'password_sign_in') && Sso::hasUserColumn($pdo, 'password_proven');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /*
     * keepsOne()'s first half: the ids of every qualifying administrator, with a locking read, so Edit User can lock
     * them, then lock and merge the user's row, then decide on the merged state (keepsOneOf())
     */
    public static function lockQualifying($pdo)
    {
        $break_glass = self::hasBreakGlassColumns($pdo) ? "
              AND password_sign_in = '1'
              AND password_proven = '1'" : '';
        $stmt = $pdo->prepare("
            SELECT id
            FROM users
            WHERE admin = '1'
              AND `read_only` = '0'
              AND active = '1'" . $break_glass . "
            ORDER BY id
            FOR UPDATE");
        $stmt->execute();
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $stmt->closeCursor();
        return $ids;
    }

    // keepsOne()'s second half: whether one qualifying administrator is left once the user is as the save leaves them
    public static function keepsOneOf($pdo, array $ids, $user_id, $admin, $read_only, $active, $password_sign_in = null, $password_proven = null)
    {
        // The user as they'll be after the save, in place of how they are now
        $was_counted = in_array((int) $user_id, $ids, true);
        $ids = array_values(array_diff($ids, array((int) $user_id)));
        $qualifies = (int) $admin === 1 && (int) $read_only === 0 && (int) $active === 1;
        if ($qualifies && self::hasBreakGlassColumns($pdo)) {
            // A flag left as it is counts as it is now (the user counted before only with both at 1)
            $sign_in = $password_sign_in === null ? ($was_counted ? 1 : self::flag($pdo, $user_id, 'password_sign_in')) : (int) $password_sign_in;
            $proven = $password_proven === null ? ($was_counted ? 1 : self::flag($pdo, $user_id, 'password_proven')) : (int) $password_proven;
            $qualifies = $sign_in === 1 && $proven === 1;
        }
        if ($qualifies) $ids[] = (int) $user_id;

        return count($ids) > 0;
    }

    // One of the user's break-glass flags as stored
    protected static function flag($pdo, $user_id, $column)
    {
        $stmt = $pdo->prepare("SELECT `" . $column . "` FROM users WHERE id = :user_id");
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $value = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $value;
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
    public static function editMessage($pdo = null)
    {
        if ($pdo !== null && self::hasBreakGlassColumns($pdo)) {
            return _("At least one active administrator who isn't read-only and signs in with a password is needed, so this change wasn't saved.");
        }
        return _("At least one active administrator who isn't read-only is needed, so this change wasn't saved.");
    }

    // Why a user wasn't deleted
    public static function deleteMessage($pdo = null)
    {
        if ($pdo !== null && self::hasBreakGlassColumns($pdo)) {
            return _("At least one active administrator who isn't read-only and signs in with a password is needed, so this user wasn't deleted.");
        }
        return _("At least one active administrator who isn't read-only is needed, so this user wasn't deleted.");
    }
} //@formatter:on
