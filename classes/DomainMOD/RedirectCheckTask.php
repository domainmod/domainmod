<?php
/**
 * /classes/DomainMOD/RedirectCheckTask.php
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
 * Check Redirects (see ScheduledTask). Its turn counts only once it has checked a domain, and never while PHP's time
 * limit can't fit one (see DomainMOD\RedirectCheck). The pre-run check doesn't look at reserveNeeded(), so a redirect
 * domain that becomes due after the turns were worked out and is checked still credits the turn.
 */
class RedirectCheckTask extends ScheduledTask
{
    public function slug()
    {
        return 'redirect-check';
    }

    public function name()
    {
        return _('Check Redirects');
    }

    public function description()
    {
        return _('Checks that each domain set up as a redirect still redirects to its expected address, a few domains at a time.');
    }

    public function logLabel()
    {
        return _('Check Redirects');
    }

    // Run Now runs a task whatever its switch says, but not this one while its table can't be used
    public function runNowRefusal(\PDO $pdo)
    {
        return !RedirectCheck::isAvailable($pdo, true) ? _("Redirects can't be checked until the database is upgraded.") : '';
    }

    // The checker, its own method so the tests can use a stand-in
    protected function redirectCheck(\PDO $pdo)
    {
        return new RedirectCheck($pdo);
    }

    public function run(TaskContext $context)
    {
        $redirect_check = $this->redirectCheck($context->pdo());
        $redirect_summary = $redirect_check->run($context->runNow());
        $facts = array('switched_off' => $redirect_check->wasSwitchedOff(), 'too_short' => $redirect_check->tooShort(),
            'lock_busy' => $redirect_check->lockWasBusy(), 'conflict' => $redirect_check->hadConflict());

        // Another check holding the run lock before any domain was checked is busy, so the task stays due and any open
        // failure stays open (see Scheduler::finishTask())
        if ($redirect_summary['checked'] === 0 && $facts['lock_busy']) {
            return TaskResult::busy($facts + array('busy_level' => 'warning',
                'busy_message' => _('Another redirect check was running, so nothing was checked. Try again in a moment.')));
        }

        return $redirect_summary['checked'] > 0 ? TaskResult::success($redirect_summary, $facts)
            : TaskResult::nothing($redirect_summary, $facts);
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        $messages = array();
        $redirect_summary = $result->summary;
        if ($result->fact('switched_off')) {
            // Turned off in System Settings, the task contacts nothing (see RedirectCheck::run())
            $messages[] = array('warning', _('The Redirect check is turned off in System Settings, so nothing was checked.'));
        } elseif ($result->fact('too_short')) {
            $messages[] = array('danger', _("PHP's time limit is too short for this task to check a domain, so nothing was checked."));
        } elseif ($result->fact('lock_busy')) {
            $messages[] = array('warning', _('Another redirect check was running, so nothing was checked. Try again in a moment.'));
        } elseif ($redirect_summary['checked'] === 0) {
            $messages[] = array('success', RedirectCheck::nothingDueMessage(RedirectCheck::nextDue($context->pdo()), $task_after, new Scheduler()));
        } else {
            $messages[] = array('success', _('Redirects Checked') . '<BR>'
                . sprintf(ngettext('%s domain checked.', '%s domains checked.', $redirect_summary['checked']), number_format($redirect_summary['checked'])) . '<BR>'
                . sprintf(ngettext('%s redirect working.', '%s redirects working.', $redirect_summary['passed']), number_format($redirect_summary['passed'])) . '<BR>'
                . sprintf(ngettext('%s redirect used the wrong redirect type.', '%s redirects used the wrong redirect type.', $redirect_summary['wrong_type']), number_format($redirect_summary['wrong_type'])) . '<BR>'
                . sprintf(ngettext("%s redirect not working.", "%s redirects not working.", $redirect_summary['failed']), number_format($redirect_summary['failed'])) . '<BR>'
                . sprintf(ngettext("%s check couldn't finish and will be tried again.", "%s checks couldn't finish and will be tried again.", $redirect_summary['retried']), number_format($redirect_summary['retried'])));
        }
        if ($result->fact('conflict')) {
            $messages[] = array('warning', _("Someone else was changing a domain at the same time, so a redirect check's result wasn't saved."));
        }
        return $messages;
    }

    public function takesTurns()
    {
        return true;
    }

    public function turnNeeds()
    {
        return RedirectCheck::REDIRECT_NEEDS;
    }

    public function hasWork(\PDO $pdo)
    {
        return RedirectCheck::reserveNeeded($pdo, true);
    }

    // It's left out when PHP's time limit can't fit one domain, or when no redirect domain is due, so nothing keeps
    // time for it (see RedirectCheck::fitsTimeLimit() and reserveNeeded())
    public function leftOutOfTurns(\PDO $pdo)
    {
        return !RedirectCheck::fitsTimeLimit() || !RedirectCheck::reserveNeeded($pdo, true);
    }

    public function turnCreditWithheld(\PDO $pdo)
    {
        return !RedirectCheck::fitsTimeLimit();
    }

    public function creditsTurnBeforeRun()
    {
        return false;
    }

    // A run that checked no domain (none was due, the time limit or the budget left no room, or another check held the
    // run lock) doesn't count as its turn
    public function countsAsTurn(TaskResult $result, $withheld)
    {
        return !$withheld && ($result->summary['checked'] ?? 0) > 0;
    }

} //@formatter:on
