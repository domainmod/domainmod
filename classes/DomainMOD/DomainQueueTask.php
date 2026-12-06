<?php
/**
 * /classes/DomainMOD/DomainQueueTask.php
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

// Domain Queue Processing (see ScheduledTask): the Domain Queue's lists and domains, first in every run
class DomainQueueTask extends ScheduledTask
{
    public function slug()
    {
        return 'domain-queue';
    }

    public function name()
    {
        return _('Domain Queue Processing');
    }

    public function description()
    {
        /* TRANSLATORS: %s is the software's name, DomainMOD */
        return sprintf(_('Retrieves information for the domains in the Domain Queue and adds them to %s.'), SOFTWARE_TITLE);
    }

    public function logLabel()
    {
        return _('Process Domain Queue');
    }

    public function run(TaskContext $context)
    {
        $queue = new DomainQueue();
        $queue->processQueueList();
        $queue->processQueueDomain();

        return TaskResult::success(array(), array('conflict' => $queue->hadConflict()));
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        $messages = array();
        if ($result->fact('conflict')) {
            $messages[] = array('danger', _("Someone else changed a domain at the same time, so the Domain Queue couldn't finish part of its work. The Domain Queue shows what's left to do."));
        }
        $messages[] = array('success', _('Domain Queue Processed'));
        return $messages;
    }

    public function takesTurns()
    {
        return true;
    }

    // It runs first in every run, so it needs no time kept for it
    public function turnNeeds()
    {
        return 0;
    }

    public function hasWork(\PDO $pdo)
    {
        return (new DomainQueue())->hasRdapWork();
    }

} //@formatter:on
