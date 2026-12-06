<?php
/**
 * /classes/DomainMOD/SslRefreshTask.php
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

// Refresh SSL Certificates (see ScheduledTask): a few certificates at a time, and for Run Now, one shorter batch
class SslRefreshTask extends ScheduledTask
{
    public function slug()
    {
        return 'ssl-refresh';
    }

    public function name()
    {
        return _('Refresh SSL Certificates');
    }

    public function description()
    {
        return _('Refreshes the expiry date and status of each live or recently expired SSL certificate from the certificate its site serves now, a few certificates at a time.');
    }

    public function logLabel()
    {
        return _('Refresh SSL Certificates');
    }

    public function run(TaskContext $context)
    {
        // Whether the database has the task's tables, asked strictly so an error fails the run instead of looking like
        // nothing to do (refreshDue() then uses the saved answer)
        SslRefresh::scheduleAvailable($context->pdo(), true);

        // One batch with a shorter budget for Run Now, even while the task is off (Run Now never takes turns)
        $ssl_refresh = new SslRefresh();
        $ssl_refresh_summary = $ssl_refresh->refreshDue($context->runNow());
        $facts = array('conflict' => $ssl_refresh->hadConflict());

        return array_sum($ssl_refresh_summary) === 0 ? TaskResult::nothing($ssl_refresh_summary, $facts)
            : TaskResult::success($ssl_refresh_summary, $facts);
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        $messages = array();
        $ssl_refresh_summary = $result->summary;
        if ($result->fact('conflict')) {
            $messages[] = array('danger', _("Someone else changed an SSL certificate at the same time, so Refresh SSL Certificates couldn't finish part of its work. Those certificates are checked again on a later run."));
        }

        // When no certificate was due, Run Now says so, then when the task will next check one, or that automatic checks
        // are off (see DomainMOD\SslRefresh::nothingDueMessage())
        $ssl_refresh_next_due = array_sum($ssl_refresh_summary) === 0 ? SslRefresh::nextDue($context->pdo()) : false;
        if ($ssl_refresh_next_due !== false && $task_after) {
            $messages[] = array('success', SslRefresh::nothingDueMessage($ssl_refresh_next_due, $task_after, new Scheduler()));
        } else {
            $messages[] = array('success', _('SSL Certificates Refreshed') . '<BR>'
                . sprintf(ngettext('%s SSL certificate checked.', '%s SSL certificates checked.', $ssl_refresh_summary['checked']), number_format($ssl_refresh_summary['checked'])) . '<BR>'
                . sprintf(ngettext('%s SSL certificate changed.', '%s SSL certificates changed.', $ssl_refresh_summary['changed']), number_format($ssl_refresh_summary['changed'])));
        }
        return $messages;
    }

    public function takesTurns()
    {
        return true;
    }

    public function turnNeeds()
    {
        return SslRefresh::REFRESH_NEEDS;
    }

    public function hasWork(\PDO $pdo)
    {
        return SslRefresh::reserveNeeded($pdo, true);
    }

} //@formatter:on
