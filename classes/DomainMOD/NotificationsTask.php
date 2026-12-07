<?php
/**
 * /classes/DomainMOD/NotificationsTask.php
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
 * Send Notifications (see ScheduledTask and Notify). It runs last in each cron run (sort order 140) and gets the time
 * the run has left. An endpoint's failures are its channel's state, shown on the Notifications pages, never the task's,
 * so one broken webhook can't back off every other channel's sends. It isn't a turn task.
 */
class NotificationsTask extends ScheduledTask
{
    public function slug()
    {
        return 'notifications';
    }

    public function name()
    {
        return _('Send Notifications');
    }

    // The same text as Notify::TASK_DESCRIPTION, written out inside _() so the release's string scan finds it
    public function description()
    {
        return _('Sends expiry reminders and change alerts to the chat services, webhooks, and email channels that users set up in Settings -> Notifications and administrators set up in Administration -> Notifications. It sends nothing until a channel exists.');
    }

    public function logLabel()
    {
        return _('Send Notifications');
    }

    public function readyForSchedule(\PDO $pdo)
    {
        return Notify::isAvailable($pdo, true);
    }

    public function runNowRefusal(\PDO $pdo)
    {
        return !Notify::isAvailable($pdo, true) ? _("Notifications can't be sent until the database is upgraded.") : '';
    }

    // The worker, its own method so the tests can use a stand-in
    protected function worker(\PDO $pdo)
    {
        return new Notify($pdo);
    }

    public function run(TaskContext $context)
    {
        $started = microtime(true);
        $worker = $this->worker($context->pdo());
        $counts = $worker->run(Notify::budget($started), $context->runNow());
        $summary = array('sent' => (int) $counts['sent'], 'retry' => (int) $counts['retry'], 'failed' => (int) $counts['failed'],
            'waiting' => (int) $counts['waiting'], 'queued' => (int) $counts['queued']);

        // Nothing could start for lack of time: the task stays due, and an open failure streak stays open
        if (!$counts['started'] || ($counts['out_of_time'] && !$counts['work'] && $summary['waiting'] > 0)) {
            return TaskResult::busy(array('busy_level' => 'warning',
                'busy_message' => _("There wasn't enough time left to send notifications, so they'll go out on a later run.")));
        }
        return $counts['work'] ? TaskResult::success($summary) : TaskResult::nothing($summary);
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        $summary = $result->summary;
        if ($result->status === TaskResult::NOTHING) return array(array('success', _('No Notifications to Send')));
        $lines = array((int) ($summary['sent'] ?? 0) > 0 ? _('Notifications Sent') : _('No Notifications Sent'));
        foreach (array('sent', 'retry', 'failed', 'waiting') as $key) {
            $count = (int) ($summary[$key] ?? 0);
            if ($count === 0) continue;
            // TRANSLATORS: %s is a number.
            if ($key === 'sent') $line = sprintf(ngettext('%s alert sent.', '%s alerts sent.', $count), number_format($count));
            // TRANSLATORS: %s is a number.
            elseif ($key === 'retry') $line = sprintf(ngettext("%s alert couldn't be sent and will be tried again.", "%s alerts couldn't be sent and will be tried again.", $count), number_format($count));
            // TRANSLATORS: %s is a number.
            elseif ($key === 'failed') $line = sprintf(ngettext("%s alert couldn't be sent.", "%s alerts couldn't be sent.", $count), number_format($count));
            // TRANSLATORS: %s is a number.
            else $line = sprintf(ngettext('%s alert is waiting for a later run.', '%s alerts are waiting for a later run.', $count), number_format($count));
            $lines[] = $line;
        }
        return array(array((int) ($summary['failed'] ?? 0) > 0 ? 'warning' : 'success', implode('<BR>', $lines)));
    }

} //@formatter:on
