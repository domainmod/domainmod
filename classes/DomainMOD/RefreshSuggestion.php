<?php
/**
 * /classes/DomainMOD/RefreshSuggestion.php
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
 * The Dashboard's one-time suggestion to turn on Refresh Domains. New installs have the task on from 4.28.0, while an
 * install upgraded from an earlier version keeps the setting it had. The 4.28.0 database update sets
 * settings.refresh_suggestion on an install whose Refresh Domains is off at that moment (flagOnUpgrade()), and
 * administrators see the suggestion in the Dashboard's Suggestions card while the flag is set and the task is still off.
 * Turning the task on, or the suggestion's Hide button, clears the flag for good. A fresh install never sets it.
 * SslFindSuggestion asks the same way about Find Missing SSL Certificates, with its own task and flag (COLUMN), and
 * DynadotSecretSuggestion reuses the flag and its form for Dynadot accounts without an API Secret.
 */
class RefreshSuggestion
{
    const AVAILABLE_FROM = '4.28.0';
    const TASK_SLUG = 'domain-refresh';
    const COLUMN = 'refresh_suggestion';
    const LINK = '/admin/scheduler/'; // the page the suggestion and its cleared message link to
    const ICON = 'bi-arrow-repeat'; // the icon and its tint in the Dashboard's Suggestions card
    const COLOUR = 'info';

    // Whether the database has the settings flag (COLUMN): version AVAILABLE_FROM or later (code can arrive before the
    // database update that adds the column). A database that can't be read has no suggestion.
    public static function isAvailable(\PDO $pdo)
    {
        try {
            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
        return $version !== '' && version_compare($version, self::AVAILABLE_FROM, '>=');
    }

    /*
     * Run by the 4.28.0 database update, inside its transaction: sets the flag when Refresh Domains is off, and leaves it
     * clear otherwise. It only reads the task's row, so the upgrade never changes whether Refresh Domains runs.
     */
    public static function flagOnUpgrade(\PDO $pdo)
    {
        $stmt = $pdo->prepare("
            UPDATE settings
            SET `" . static::COLUMN . "` = CASE WHEN EXISTS (
                    SELECT 1
                    FROM scheduler
                    WHERE slug = :slug
                      AND active = '0') THEN 1 ELSE 0 END");
        $stmt->bindValue('slug', static::TASK_SLUG, \PDO::PARAM_STR);
        $stmt->execute();
    }

    /*
     * Whether to show the suggestion: to administrators who aren't read-only, never on the demo, once the database has
     * the column, while the flag is set and Refresh Domains is off. A flag left set after the task was turned on some
     * other way is cleared here, so it can't come back if the task is turned off again later.
     */
    public static function shows(\PDO $pdo, $is_admin, $read_only, $demo)
    {
        if ($demo || (int) $is_admin !== 1 || (string) $read_only === '1') return false;
        if (!static::isAvailable($pdo)) return false;

        try {
            $flag = (int) $pdo->query("
                SELECT `" . static::COLUMN . "`
                FROM settings")->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
        if ($flag !== 1) return false;

        $active = static::taskActive($pdo);
        if ($active === null) return false; // no task row to turn on, or it couldn't be read
        if ($active !== '0') {
            static::clear($pdo);
            return false;
        }
        return true;
    }

    // Clears the flag for good (the suggestion's button, or its task being turned on). Returns whether it saved.
    public static function clear(\PDO $pdo)
    {
        if (!static::isAvailable($pdo)) return false;
        try {
            $pdo->exec("
                UPDATE settings
                SET `" . static::COLUMN . "` = 0");
        } catch (\Throwable $e) {
            return false;
        }
        return true;
    }

    // Clears the flag once its task is on (after Enable All, which can leave a task it couldn't lock as it was)
    public static function clearIfOn(\PDO $pdo)
    {
        $active = static::taskActive($pdo);
        return $active !== null && $active !== '0' && static::clear($pdo);
    }

    // The task's active flag ('0' or '1'), or null when it has no row or can't be read
    protected static function taskActive(\PDO $pdo)
    {
        try {
            $stmt = $pdo->prepare("
                SELECT active
                FROM scheduler
                WHERE slug = :slug");
            $stmt->bindValue('slug', static::TASK_SLUG, \PDO::PARAM_STR);
            $stmt->execute();
            $active = $stmt->fetchColumn();
            $stmt->closeCursor();
        } catch (\Throwable $e) {
            return null;
        }
        return $active === false ? null : (string) $active;
    }

    // The suggestion's text, with %s placeholders around the Task Scheduler link
    protected static function message()
    {
        return _("Refresh Domains keeps the expiry dates, DNS servers, and other details of your domains up to date in the background, and new installations have it on by default. It's off on this installation, and you can turn it on in the %sTask Scheduler%s.");
    }

    // The message shown once the suggestion is hidden for good, with %s placeholders around the link (clearedUrl())
    public static function clearedMessage()
    {
        return _("The suggestion won't be shown again. You can turn on Refresh Domains in the %sTask Scheduler%s at any time.");
    }

    // Where the cleared message's link goes (admin/scheduler/suggestion.php fills in clearedMessage()'s %s with it): the
    // page the suggestion itself links to (LINK)
    public static function clearedUrl()
    {
        return WEB_ROOT . static::LINK;
    }

    // The suggestion's one line in the Dashboard's Suggestions card (plain text, escaped there)
    public static function summary()
    {
        return _('Turn on Refresh Domains');
    }

    // The suggestion's full text, shown under the card's More, with a link to the Task Scheduler
    public static function details()
    {
        return sprintf(htmlspecialchars(static::message(), ENT_QUOTES, 'UTF-8'), '<a href="' . htmlspecialchars(static::clearedUrl(), ENT_QUOTES, 'UTF-8') . '">', '</a>');
    }

    /*
     * The suggestion's row in the Dashboard's Suggestions card (see Dashboard::suggestions()): its task (the name its
     * Hide form gives admin/scheduler/suggestion.php, so it clears this suggestion and not another), icon, colour (a
     * Bootstrap colour, for the icon's tint), one-line summary, the link to where it's acted on (the page its cleared
     * message links to), and its full text
     */
    public static function row()
    {
        return array('task' => static::TASK_SLUG, 'icon' => static::ICON, 'colour' => static::COLOUR,
            'summary' => static::summary(), 'url' => static::clearedUrl(), 'details' => static::details());
    }

} //@formatter:on
