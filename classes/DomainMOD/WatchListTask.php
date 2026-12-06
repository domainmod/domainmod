<?php
/**
 * /classes/DomainMOD/WatchListTask.php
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

// Check Watch List (see ScheduledTask): the Watch List's domains, a few at a time
class WatchListTask extends ScheduledTask
{
    public function slug()
    {
        return 'watch-list';
    }

    public function name()
    {
        return _('Check Watch List');
    }

    public function description()
    {
        return _('Checks the domains on the Watch List with public RDAP and WHOIS servers, a few at a time: weekly while a domain is far from expiry, daily near and after expiry, and more often once deletion is pending.');
    }

    public function logLabel()
    {
        return _('Check Watch List');
    }

    public function run(TaskContext $context)
    {
        $watch_check = new WatchCheck($context->pdo());
        $watch_summary = $watch_check->run($context->runNow());
        $facts = array('conflict' => $watch_check->hadConflict(), 'off' => !empty($watch_summary['off']));

        // Turned off in System Settings, the task does nothing (see WatchCheck::run())
        return !empty($watch_summary['off']) ? TaskResult::nothing($watch_summary, $facts) : TaskResult::success($watch_summary, $facts);
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        $messages = array();
        if ($result->fact('conflict')) {
            $messages[] = array('danger', _("Someone else changed a watched domain at the same time, so the Watch List check couldn't finish part of its work."));
        }
        // Turned off in System Settings, the task says so as a warning, which the htmx Run Now's result shows
        // (System::htmxTaskResult())
        if (!$result->fact('off')) {
            $messages[] = array('success', _('Watch List Checked'));
        } else {
            $messages[] = array('warning', _('The Watch List is turned off in System Settings, so nothing was checked.'));
        }
        return $messages;
    }

    public function takesTurns()
    {
        return true;
    }

    public function turnNeeds()
    {
        return WatchCheck::WATCH_NEEDS;
    }

    public function hasWork(\PDO $pdo)
    {
        return WatchCheck::reserveNeeded($pdo, true);
    }

} //@formatter:on
