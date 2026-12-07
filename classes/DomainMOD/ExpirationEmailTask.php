<?php
/**
 * /classes/DomainMOD/ExpirationEmailTask.php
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
 * Send Expiration Email (see ScheduledTask). On a scheduled run, each user's email is recorded for the scheduled day
 * (user_settings.expiration_email_day) once the mail transport accepts it, so a retry sends it only to the users who
 * haven't had it (see Email::sendExpirations()). The day is the date of the slot being run (TaskContext::scheduledDay()),
 * the same on the first attempt and every retry. Any send the transport didn't accept, or a send whose record couldn't
 * be saved, makes the attempt a failure (email_failed), retried in 30 minutes. Users whose address changed while they
 * were being sent it are left for the retry (pending), which isn't a failure. Run Now sends to every subscribed user
 * and records nothing (Greg's choice, 2026-12-05).
 */
class ExpirationEmailTask extends ScheduledTask
{
    public function slug()
    {
        return 'expiration-email';
    }

    public function name()
    {
        return _('Send Expiration Email');
    }

    public function description()
    {
        return _("Emails everyone who's subscribed about upcoming domain, hosting service, and SSL certificate renewals. Users can subscribe in their User Profile, and administrators can set the From address and the number of days the email covers in System Settings. It also sends the email that tells people a notification channel was paused.");
    }

    /*
     * After the report: the notification channels' pause emails (see Email::sendPauseNotices()), which never change the
     * task's result, after any attempt that worked (whether or not anything was expiring), a retry included, so a
     * failed first attempt doesn't hold them back. Each email is claimed before it's sent, so a second pass in the same
     * slot doesn't send it again.
     */
    public function afterScheduledRun(TaskResult $result, TaskContext $context)
    {
        if (!in_array($result->status, array(TaskResult::SUCCESS, TaskResult::NOTHING), true)) return;
        try {
            $this->email()->sendPauseNotices();
        } catch (\Throwable $e) {
            error_log('DomainMOD: the notification pause emails could not be sent (' . get_class($e) . ')');
        }
    }

    public function logLabel()
    {
        return _('Send Expiration Email');
    }

    // The mailer, its own method so the tests can use one that sends nothing
    protected function email()
    {
        return new Email();
    }

    public function run(TaskContext $context)
    {
        $counts = $this->email()->sendExpirations(!$context->runNow(), $context->runNow() ? '' : $context->scheduledDay());

        // Nothing to do also covers recipients who all unsubscribed (or left) before their send, so none was tried
        $tried = (int) $counts['sent'] + (int) $counts['failed'] + (int) $counts['pending'] + (int) $counts['unrecorded'];
        if (empty($counts['expiring']) || (int) $counts['recipients'] === 0 || $tried === 0) return TaskResult::nothing(array(), $counts);

        if ((int) $counts['failed'] > 0 || (int) $counts['unrecorded'] > 0) {
            $result = TaskResult::failed('email_failed', array('failed' => (int) $counts['failed'],
                'recipients' => (int) $counts['recipients'], 'unrecorded' => (int) $counts['unrecorded']), true, array(), $counts);
        } else {
            $result = TaskResult::success(array(), $counts);
        }
        $result->pending = (int) $counts['pending'];
        return $result;
    }

    // The failed sends as plain text, for Run Now's message and the Task Scheduler's row (see ScheduledTask::errorText())
    public static function failedText($failed, $recipients)
    {
        if ((int) $recipients === 1) {
            return _("The expiration email couldn't be sent to its recipient. Check the email settings in System Settings.");
        }

        // TRANSLATORS: %1$s is the number of users the email couldn't be sent to, and %2$s is the number of subscribed users it was to be sent to.
        return sprintf(ngettext("The expiration email couldn't be sent to %1\$s of %2\$s user. Check the email settings in System Settings.",
            "The expiration email couldn't be sent to %1\$s of %2\$s users. Check the email settings in System Settings.", (int) $recipients),
            number_format((int) $failed), number_format((int) $recipients));
    }

    /*
     * Today's messages, which never contradict each other: "No Upcoming Expirations" when nothing is expiring, "No Users
     * Are Subscribed" when something is and nobody is subscribed, and "Expiration Email Sent" only when every send was
     * accepted, with the failed sends' message in its place otherwise
     */
    public function runNowMessages(TaskResult $result, $task_after, TaskContext $context)
    {
        if (!$result->fact('expiring')) return array(array('success', _('No Upcoming Expirations')));
        if ((int) $result->fact('recipients', 0) === 0) return array(array('danger', _('No Users Are Subscribed')));
        if ((int) $result->fact('failed', 0) > 0) {
            return array(array('danger', htmlspecialchars(self::failedText($result->fact('failed'), $result->fact('recipients')), ENT_QUOTES, 'UTF-8')));
        }
        return array(array('success', _('Expiration Email Sent')));
    }

} //@formatter:on
