<?php
/**
 * /classes/DomainMOD/ForSalePublishTask.php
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
 * Publish the For Sale Page (see ScheduledTask and ForSalePublish). A scheduled run uploads the page only when
 * publishing is switched on and the page changed, and Run Now (and Publish Now, which runs it the same way) always
 * uploads it, so a file deleted on the server can be put back. A failure records its reason as the task's error, so the
 * Task Scheduler page shows it in the viewer's language. One an administrator has to fix isn't retried in the same slot.
 */
class ForSalePublishTask extends ScheduledTask
{
    public function slug()
    {
        return ForSalePublish::TASK_SLUG;
    }

    public function name()
    {
        return _('Publish the For Sale Page');
    }

    // The same text as ForSalePublish::TASK_DESCRIPTION, written out inside _() so the release's string scan finds it
    public function description()
    {
        return _('Uploads the For Sale page to your own server whenever it changes, once publishing is set up and switched on in Administration -> For Sale Publishing.');
    }

    public function logLabel()
    {
        return _('Publish the For Sale Page');
    }

    // A scheduled run starts only once publishing is switched on and set up (a run that can't is skipped)
    public function readyForSchedule(\PDO $pdo)
    {
        if (defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true) return false;
        if (!ForSalePublish::isAvailable($pdo, true)) return false;
        $row = ForSalePublish::row($pdo);
        return $row !== null && (int) $row['enabled'] === 1;
    }

    public function runNowRefusal(\PDO $pdo)
    {
        if (!ForSalePublish::isAvailable($pdo, true)) return htmlspecialchars(ForSalePublish::unavailableMessage(), ENT_QUOTES, 'UTF-8');
        $row = ForSalePublish::row($pdo);
        if ($row === null || ForSalePublish::setupProblem($row) !== '') {
            return htmlspecialchars(ForSalePublish::errorText($row === null ? 'not_set_up' : ForSalePublish::setupProblem($row)), ENT_QUOTES, 'UTF-8');
        }
        return '';
    }

    // The worker, its own method so the tests can use a stand-in
    protected function worker(\PDO $pdo)
    {
        return new ForSalePublish($pdo);
    }

    public function run(TaskContext $context)
    {
        $result = $this->worker($context->pdo())->publish($context->runNow());
        if ($result['outcome'] === ForSalePublish::PUBLISHED) return TaskResult::success(array('published' => 1));
        if ($result['outcome'] === 'busy') return TaskResult::busy(array('busy_message' => $result['message']));
        if ($result['outcome'] === ForSalePublish::FAILED) {
            return TaskResult::failed('publish', array('reason' => $result['reason']),
                !in_array($result['reason'], ForSalePublish::NO_RETRY, true));
        }
        return TaskResult::nothing();
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        if ($result->isFailed()) {
            return array(array('danger', htmlspecialchars(ForSalePublish::errorText((string) ($result->error['reason'] ?? '')), ENT_QUOTES, 'UTF-8')));
        }
        if ($result->status === TaskResult::SUCCESS) return array(array('success', _('The For Sale page was published.')));
        return array(array('success', _("Publishing isn't switched on, so nothing was uploaded.")));
    }

} //@formatter:on
