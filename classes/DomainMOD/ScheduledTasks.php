<?php
/**
 * /classes/DomainMOD/ScheduledTasks.php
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
 * The Task Scheduler's tasks (see ScheduledTask), by slug, in their sort order (scheduler.sort_order, as install/go.php
 * and the update files seed them). cron.php (through TaskRunner) and Run Now (admin/scheduler/run.php) both find a
 * task's class here, and Scheduler finds each task's name, description, and turn-taking facts here too.
 */
class ScheduledTasks
{
    // Each slug with its class and its sort order
    const TASKS = array(
        'domain-queue' => array('DomainQueueTask', 10),
        'ssl-queue' => array('SslQueueTask', 15),
        'expiration-email' => array('ExpirationEmailTask', 20),
        'update-conversion-rates' => array('ConversionRatesTask', 40),
        'cleanup' => array('CleanupTask', 60),
        'check-new-version' => array('VersionCheckTask', 80),
        'data-warehouse-build' => array('DataWarehouseTask', 100),
        'domain-refresh' => array('DomainRefreshTask', 120),
        'ssl-refresh' => array('SslRefreshTask', 125),
        'ssl-find' => array('SslFindTask', 128),
        'watch-list' => array('WatchListTask', 130),
        'redirect-check' => array('RedirectCheckTask', 135),
        'notifications' => array('NotificationsTask', 140),
        'publish-for-sale' => array('ForSalePublishTask', 145));

    // Every task, by slug, in sort order
    public static function all()
    {
        $tasks = array();
        foreach (array_keys(self::TASKS) as $slug) $tasks[$slug] = self::forSlug($slug);
        return $tasks;
    }

    // The task for a slug, or null for a slug DomainMOD doesn't know
    public static function forSlug($slug)
    {
        if (!is_string($slug) || !isset(self::TASKS[$slug])) return null;
        $class = __NAMESPACE__ . '\\' . self::TASKS[$slug][0];
        return new $class();
    }

    // A task's sort order, or null for a slug DomainMOD doesn't know
    public static function sortOrder($slug)
    {
        return is_string($slug) && isset(self::TASKS[$slug]) ? self::TASKS[$slug][1] : null;
    }

    // The slugs of the tasks that take turns (see Scheduler::turn()), in sort order, which is the order of TURN_TASKS
    public static function turnTasks()
    {
        $slugs = array();
        foreach (self::all() as $slug => $task) {
            if ($task->takesTurns()) $slugs[] = $slug;
        }
        return $slugs;
    }

} //@formatter:on
