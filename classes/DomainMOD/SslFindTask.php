<?php
/**
 * /classes/DomainMOD/SslFindTask.php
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
 * Find Missing SSL Certificates (see ScheduledTask). It's skipped while it can't run, as an inactive task is, and while
 * PHP's time limit leaves no room for its lookups it runs with whatever time is left and never counts as its turn (see
 * DomainMOD\SslFind). It counts as its turn only once its run has checked something, so its turn is credited after the
 * run, and the time limit note follows the same flag. Every check here passes SslFind's $strict, so a query that fails
 * is recorded as a failure rather than taken for a task that isn't ready or a time limit that's too short.
 */
class SslFindTask extends ScheduledTask
{
    public function slug()
    {
        return 'ssl-find';
    }

    public function name()
    {
        return _('Find Missing SSL Certificates');
    }

    public function description()
    {
        return _('Looks up the sites of live domains and subdomains that have no live SSL certificate in DomainMOD and adds any certificate it finds through the SSL Queue, a few at a time.');
    }

    public function logLabel()
    {
        return _('Find Missing SSL Certificates');
    }

    public function readyForSchedule(\PDO $pdo)
    {
        return SslFind::isReady($pdo, true);
    }

    // Run Now runs a task whatever its switch says, but not this one while it can't run
    public function runNowRefusal(\PDO $pdo)
    {
        return SslFind::notReadyReason($pdo, true);
    }

    public function run(TaskContext $context)
    {
        $ssl_find = new SslFind();
        $ssl_find_summary = $ssl_find->run($context->runNow());
        $facts = array('too_short' => $ssl_find->tooShort(), 'too_short_message' => $ssl_find->tooShort() ? $ssl_find->tooShortMessage() : '');
        // Run Now's count of what was checked (see SslFind::checkedMessage()), from the run's own counts
        if ($context->runNow()) $facts['checked_message'] = $ssl_find->checkedMessage($ssl_find_summary['checked'], Subdomains::isAvailable($context->pdo()));

        return array_sum($ssl_find_summary) === 0 ? TaskResult::nothing($ssl_find_summary, $facts)
            : TaskResult::success($ssl_find_summary, $facts);
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        $ssl_find_summary = $result->summary;
        $pdo = $context->pdo();
        $ssl_find_next_due = array_sum($ssl_find_summary) === 0 && !$result->fact('too_short') ? SslFind::nextDue($pdo) : false;
        if ($result->fact('too_short')) {
            // PHP's time limit left the run less time than the due work's lookups need. The row sent back leaves out
            // cron.php's time limit note, so Run Now shows one time limit message (see Scheduler::taskRow()).
            SslFind::$run_now_too_short = true;
            return array(array('danger', htmlspecialchars((string) $result->fact('too_short_message'), ENT_QUOTES, 'UTF-8')));
        }
        if ($ssl_find_next_due !== false && $task_after) {
            return array(array('success', SslFind::nothingDueMessage($ssl_find_next_due, $task_after, new Scheduler(), $pdo)));
        }
        return array(array('success', _('Missing SSL Certificates Looked Up') . '<BR>'
            . $result->fact('checked_message') . '<BR>'
            . sprintf(ngettext('%s certificate added to the SSL Queue.', '%s certificates added to the SSL Queue.', $ssl_find_summary['found']), number_format($ssl_find_summary['found']))));
    }

    public function takesTurns()
    {
        return true;
    }

    public function turnNeeds()
    {
        return SslFind::FIND_NEEDS;
    }

    public function hasWork(\PDO $pdo)
    {
        return SslFind::reserveNeeded($pdo, true);
    }

    // It takes no turn while it isn't ready, or while PHP's time limit leaves no room for a domain's lookups
    public function leftOutOfTurns(\PDO $pdo)
    {
        return !SslFind::isReady($pdo, true) || !SslFind::fitsDueWork($pdo, true);
    }

    public function turnCreditWithheld(\PDO $pdo)
    {
        return !SslFind::fitsDueWork($pdo, true);
    }

    public function creditsTurnBeforeRun()
    {
        return false;
    }

    // A run left too little time to check a domain doesn't count as its turn
    public function countsAsTurn(TaskResult $result, $withheld)
    {
        return !$withheld && !$result->fact('too_short');
    }

    // The time limit note follows the same flag (see SslFind::noteTimeLimit()), as cron.php always noted it
    public function afterTurnCredit(TaskResult $result, $withheld)
    {
        SslFind::noteTimeLimit($withheld || $result->fact('too_short'));
    }

} //@formatter:on
