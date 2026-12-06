<?php
/**
 * /classes/DomainMOD/VersionCheckTask.php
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
 * Check For New Version (see ScheduledTask). It calls System::checkLatestVersion(), which saves the upgrade flag, the
 * newest version, and the time of the check, so it knows whether the check worked: GitHub's answer that couldn't be had
 * or read, or a result that couldn't be saved, is a failure.
 */
class VersionCheckTask extends ScheduledTask
{
    public function slug()
    {
        return 'check-new-version';
    }

    public function name()
    {
        return _('Check For New Version');
    }

    public function description()
    {
        /* TRANSLATORS: %s is the software's name, DomainMOD */
        return sprintf(_('Checks whether a newer version of %s is available to download.'), SOFTWARE_TITLE);
    }

    public function logLabel()
    {
        return _('New Version Check');
    }

    protected function system()
    {
        return new System();
    }

    public function run(TaskContext $context)
    {
        $check = $this->system()->checkLatestVersion(SOFTWARE_VERSION);
        if ($check === 'failed') return TaskResult::failed('version_failed');
        return TaskResult::success(array(), array('available' => $check === 'available'));
    }

    public static function failedText()
    {
        return _("The check for a new version couldn't finish, so it isn't known whether an upgrade is available.");
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        if ($result->isFailed()) return array(array('danger', htmlspecialchars(self::failedText(), ENT_QUOTES, 'UTF-8')));
        // A newer version gets the administrators' upgrade message (see System::checkVersion())
        if ($result->fact('available')) return array(array('success', preg_replace('/<BR>$/', '', $this->system()->getUpgradeMessage())));
        return array(array('success', _('No Upgrade Available')));
    }

} //@formatter:on
