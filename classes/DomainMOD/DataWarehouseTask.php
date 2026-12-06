<?php
/**
 * /classes/DomainMOD/DataWarehouseTask.php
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
 * Data Warehouse Build (see ScheduledTask). A partial build, a refused one (destinations that aren't allowed), and one
 * stopped by credentials that can't be read are failures that aren't retried in the same slot: only an administrator
 * can fix the last two, and every build drops the warehouse tables before fetching (DwBuild::buildResult()), so a
 * retry could replace a partly usable warehouse with a smaller one. For the same reason an attempt that threw or was cut
 * off waits for the next slot too. No servers is nothing to do.
 */
class DataWarehouseTask extends ScheduledTask
{
    public function slug()
    {
        return 'data-warehouse-build';
    }

    public function name()
    {
        return _('Data Warehouse Build');
    }

    public function description()
    {
        return _('Rebuilds the Data Warehouse, so it has the latest information from your servers.');
    }

    public function logLabel()
    {
        return _('Build Data Warehouse');
    }

    protected function build()
    {
        return (new DwBuild())->buildResult();
    }

    public function run(TaskContext $context)
    {
        $dw_result = $this->build();
        $facts = array('dw_result' => $dw_result);

        if ($dw_result['status'] === 'no-servers') return TaskResult::nothing(array(), $facts);
        if (in_array($dw_result['status'], array('partial', 'refused', 'unreadable'), true)) {
            // What the message is built from, kept as the error, so the row shows it in the viewer's language (see
            // DwBuild::failureMessage())
            return TaskResult::failed('dw', (array) ($dw_result['parts'] ?? array()), false, array(), $facts);
        }
        return TaskResult::success(array(), $facts);
    }

    public function retryAfterException()
    {
        return false;
    }

    public function retryAfterInterruption()
    {
        return false;
    }

    public function logEnd(Log $log, TaskResult $result, TaskContext $context)
    {
        // A build stopped by credentials that can't be read is recorded as the run's result, so it's never lost (see
        // DomainMOD\DwBuild::openCredentials()), and so is one that skipped or stopped servers whose destinations weren't
        // allowed (see DomainMOD\OutboundGuard)
        $dw_result = $result->fact('dw_result', array('status' => '', 'message' => ''));
        if (!$context->runNow() && ($dw_result['status'] === 'unreadable' || $dw_result['status'] === 'refused')) {
            $log->warning(html_entity_decode($dw_result['message'], ENT_QUOTES, 'UTF-8'));
            error_log('DomainMOD: ' . html_entity_decode($dw_result['message'], ENT_QUOTES, 'UTF-8'));
        }
        parent::logEnd($log, $result, $context);
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        // A build that failed says why (see DomainMOD\DwBuild::openCredentials() and DomainMOD\OutboundGuard), and so does
        // one that couldn't retrieve some servers' data
        $dw_result = $result->fact('dw_result', array('status' => '', 'message' => ''));
        if ($result->isFailed()) return array(array('danger', $dw_result['message']));
        return array(array('success', _('Data Warehouse Rebuilt')));
    }

} //@formatter:on
