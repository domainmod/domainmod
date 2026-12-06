<?php
/**
 * /classes/DomainMOD/ConversionRatesTask.php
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
 * Update Conversion Rates (see ScheduledTask): every user's rates. It fails when any fee currency's rate couldn't be
 * fetched for any user ($conversion->skipped covers one updateRates() call, so it's summed over every user), or when no
 * user currency was found. A rate fetched only for an asking-price currency that no fee uses (domain investing's, see
 * Conversion::updateInvestingRates()) is left out of skipped by design, since it's for viewing only: it's logged, and
 * doesn't fail the task.
 */
class ConversionRatesTask extends ScheduledTask
{
    public function slug()
    {
        return 'update-conversion-rates';
    }

    public function name()
    {
        return _('Update Conversion Rates');
    }

    public function description()
    {
        /* TRANSLATORS: %s is the software's name, DomainMOD */
        return sprintf(_("Retrieves the current currency conversion rates and updates every user's costs, which keeps the financial information in %s accurate. Users can set their currency in their User Profile."), SOFTWARE_TITLE);
    }

    public function logLabel()
    {
        return _('Update Conversion Rates');
    }

    // The converter, its own method so the tests can use one that fetches nothing
    protected function conversion()
    {
        return new Conversion();
    }

    public function run(TaskContext $context)
    {
        $pdo = $context->pdo();
        $result_conversion = $pdo->query("
            SELECT user_id, default_currency
            FROM user_settings")->fetchAll();

        if (!$result_conversion) {

            $log_message = 'No user currencies found';
            if ($context->log()) $context->log()->critical($log_message);
            return TaskResult::failed('no_currencies');

        }

        // cron.php reads the converter setting from the database, Run Now from the session
        $conversion = $this->conversion();
        $conversion_skipped = 0;

        foreach ($result_conversion as $row_conversion) {

            $conversion->updateRates($row_conversion->default_currency, $row_conversion->user_id, !$context->runNow(), false);
            $conversion_skipped += $conversion->skipped;

        }

        if ($conversion_skipped > 0) return TaskResult::failed('rates_failed', array(), true, array(), array('skipped' => $conversion_skipped));

        return TaskResult::success();
    }

    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        if (($result->error['code'] ?? '') === 'no_currencies') {
            return array(array('danger', _('No user currencies were found, so no conversion rates were updated.')));
        }
        // A lookup that failed for any user is a warning, not a success
        if ($result->fact('skipped', 0) > 0) {
            return array(array('warning', _('Some conversion rates couldn\'t be fetched, so they weren\'t changed.')));
        }
        return array(array('success', _('Conversion Rates Updated')));
    }

} //@formatter:on
