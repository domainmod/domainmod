<?php
/**
 * /classes/DomainMOD/DomainRefreshTask.php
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

// Refresh Domains (see ScheduledTask): a few domains at a time, and for Run Now, one batch with a shorter budget
class DomainRefreshTask extends ScheduledTask
{
    public function slug()
    {
        return 'domain-refresh';
    }

    public function name()
    {
        return _('Refresh Domains');
    }

    public function description()
    {
        return _('Refreshes the expiry date, DNS servers, and other details of each live domain, a few domains at a time.');
    }

    public function logLabel()
    {
        return _('Refresh Domains');
    }

    public function run(TaskContext $context)
    {
        // Whether the database has the task's tables, asked strictly so an error fails the run instead of looking like
        // nothing to do (refreshDue() then uses the saved answer)
        DomainRefresh::scheduleAvailable($context->pdo(), true);

        // One batch with a shorter budget for Run Now, even while the task is off (Run Now never takes turns)
        $refresh = new DomainRefresh();
        $refresh_summary = $refresh->refreshDue($context->runNow());
        $facts = array('conflict' => $refresh->hadConflict());

        return array_sum($refresh_summary) === 0 ? TaskResult::nothing($refresh_summary, $facts)
            : TaskResult::success($refresh_summary, $facts);
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        $messages = array();
        $refresh_summary = $result->summary;
        if ($result->fact('conflict')) {
            $messages[] = array('danger', _("Someone else changed a domain at the same time, so Refresh Domains couldn't finish part of its work. Those domains are checked again on a later run."));
        }

        // When no domain was due, Run Now says so, then when the task will next check one, or that automatic checks are
        // off (see DomainRefresh::nothingDueMessage())
        $refresh_next_due = array_sum($refresh_summary) === 0 ? DomainRefresh::nextDue($context->pdo()) : false;
        if ($refresh_next_due !== false && $task_after) {
            $messages[] = array('success', DomainRefresh::nothingDueMessage($refresh_next_due, $task_after, new Scheduler()));
        } else {
            $messages[] = array('success', _('Domains Refreshed') . '<BR>'
                . sprintf(ngettext('%s domain checked.', '%s domains checked.', $refresh_summary['checked']), number_format($refresh_summary['checked'])) . '<BR>'
                . sprintf(ngettext('%s domain changed.', '%s domains changed.', $refresh_summary['changed']), number_format($refresh_summary['changed'])));
        }
        return $messages;
    }

    public function takesTurns()
    {
        return true;
    }

    public function turnNeeds()
    {
        return DomainRefresh::REFRESH_NEEDS;
    }

    public function hasWork(\PDO $pdo)
    {
        return DomainRefresh::reserveNeeded($pdo, true);
    }

} //@formatter:on
