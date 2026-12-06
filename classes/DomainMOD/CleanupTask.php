<?php
/**
 * /classes/DomainMOD/CleanupTask.php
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
 * System Cleanup (see ScheduledTask). Its fee-change lock staying busy (such as during a long CSV import) is 'busy':
 * the clean-up stays due for the next run. A skipped hosting fee step (the hosting lock stayed busy) stays a warning,
 * logged by cron.php and shown by Run Now, and the next run catches up.
 */
class CleanupTask extends ScheduledTask
{
    public function slug()
    {
        return 'cleanup';
    }

    public function name()
    {
        return _('System Cleanup');
    }

    public function description()
    {
        return _('Converts domains to lowercase, checks that every TLD is correct, and records the status of each domain in your segments, which keeps segment filtering up to date. It also checks the domain, SSL certificate, and fee data against each other and updates the hosting services\' costs from their fees. The task also encrypts any saved credentials and MFA secrets that aren\'t yet encrypted with the current key. Finally, it removes change history and Sign-In Log entries older than their retention periods in System Settings.');
    }

    public function logLabel()
    {
        return _('Cleanup Tasks');
    }

    protected function maintenance()
    {
        return new Maintenance();
    }

    public function run(TaskContext $context)
    {
        try {
            // Run Now's clean-up is recorded in the Change History as the administrator's
            $cleanup_result = $context->runNow() ? $this->maintenance()->performCleanup($context->userId())
                : $this->maintenance()->performCleanup();
        } catch (RestoreLockException $e) {
            return TaskResult::busy(array('busy_message' => $e->getMessage()));
        }

        $hosting_warning = is_array($cleanup_result) ? (string) ($cleanup_result['hosting_warning'] ?? '') : '';
        return TaskResult::success(array(), array('hosting_warning' => $hosting_warning));
    }

    public function logEnd(Log $log, TaskResult $result, TaskContext $context)
    {
        if ($result->isBusy()) {
            $log->warning('Cleanup Tasks skipped, since DomainMOD was busy', array('Error' => (string) $result->fact('busy_message', '')));
            return;
        }
        // A skipped hosting fee step (the hosting lock stayed busy) is logged, and the next run catches up
        if ((string) $result->fact('hosting_warning', '') !== '') $log->warning((string) $result->fact('hosting_warning'));
        parent::logEnd($log, $result, $context);
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        if ($result->isBusy()) {
            return array(array('danger', htmlspecialchars((string) $result->fact('busy_message', ''), ENT_QUOTES, 'UTF-8')));
        }
        $messages = array(array('success', _('System Cleanup Performed')));
        // A skipped hosting fee step (the hosting lock stayed busy) is shown beside it, and the next run catches up
        if ((string) $result->fact('hosting_warning', '') !== '') {
            $messages[] = array('warning', htmlspecialchars((string) $result->fact('hosting_warning'), ENT_QUOTES, 'UTF-8'));
        }
        return $messages;
    }

} //@formatter:on
