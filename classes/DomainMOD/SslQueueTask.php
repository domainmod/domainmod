<?php
/**
 * /classes/DomainMOD/SslQueueTask.php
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

// SSL Queue Processing (see ScheduledTask): reads the certificates of the sites in the SSL Queue
class SslQueueTask extends ScheduledTask
{
    public function slug()
    {
        return 'ssl-queue';
    }

    public function name()
    {
        return _('SSL Queue Processing');
    }

    public function description()
    {
        /* TRANSLATORS: %s is the software's name, DomainMOD */
        return sprintf(_('Reads the certificates of the sites in the SSL Queue and adds them to %s.'), SOFTWARE_TITLE);
    }

    public function logLabel()
    {
        return _('Process SSL Queue');
    }

    public function run(TaskContext $context)
    {
        $ssl_queue = new SslQueue();
        $ssl_queue->process();

        return TaskResult::success(array(), array('conflict' => $ssl_queue->hadConflict()));
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        $messages = array();
        if ($result->fact('conflict')) {
            $messages[] = array('danger', _("Someone else changed a certificate or domain at the same time, so the SSL Queue couldn't finish part of its work. The SSL Queue shows what's left to do."));
        }
        $messages[] = array('success', _('SSL Queue Processed'));
        return $messages;
    }

    public function takesTurns()
    {
        return true;
    }

    public function turnNeeds()
    {
        return SslQueue::SSL_QUEUE_NEEDS;
    }

    public function hasWork(\PDO $pdo)
    {
        return (new SslQueue())->hasWork();
    }

} //@formatter:on
