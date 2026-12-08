<?php
/**
 * /classes/DomainMOD/Email.php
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

use PHPMailer\PHPMailer\PHPMailer;

class Email
{
    // The logo is sent with each email and shown from there (cid:), so it shows even when the mail app can't reach the
    // installation.
    const LOGO_CID = 'domainmod-logo';

    public $deeb;
    public $log;
    public $time;
    public $full_url;
    public $from_address;
    public $number_of_days;
    public $email_signature;
    public $first_name;
    public $last_name;
    public $email_address;
    public $use_smtp;
    // Whether the database has the hosting tables, and the hosting date (today in the hosting time zone), worked out
    // once per expiration email by checkExpiring() (see hostingExpiring())
    public $hosting_available = false;
    public $hosting_date = '';

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->log = new Log('class.email');
        $this->time = new Time();
        list($this->full_url, $this->from_address, $this->number_of_days, $this->email_signature, $this->use_smtp) = $this->getSettings();
        list($this->first_name, $this->last_name, $this->email_address) = $this->getEmailSignature();
    }

    // Returns whether the email was handed off successfully (to the SMTP server, or to PHP's mail())
    // Why the last send() through SMTP failed (see Smtp::$last_failure): 'not_allowed', 'local', or ''
    public $last_failure = '';

    // $timeout (seconds) limits the whole SMTP send, for a sender with a deadline (notifications). When it's null,
    // PHPMailer's own timeout applies.
    public function send($email_title, $to_address, $subject, $message_html, $message_text, $timeout = null)
    {
        $this->last_failure = '';

        if ($this->use_smtp == '1') {

            $smtp = $this->newSmtp();
            $sent = $smtp->send($email_title, $to_address, $this->from_address, $subject, $message_html, $message_text, $timeout);
            $this->last_failure = $smtp->last_failure;
            return $sent;

        } else {

            return $this->intPhpMail($email_title, $to_address, $subject, $message_html, $message_text);

        }
    }

    // A new Smtp for one email (its own method, so the tests can use one that doesn't send anything)
    public function newSmtp()
    {
        return new Smtp();
    }

    /*
     * The notification channels' pause emails (see Notify), sent after the Send Expiration Email task's scheduled run:
     * each paused channel's saved recipients not yet done, oldest pause first, at most 20 a run, stopping when less than
     * 20 seconds of the request's time limit is left. A recipient who's been deleted or made inactive, or who is no
     * longer an administrator for a system channel, is skipped and marked done. Each gets at most two tries: the try is
     * recorded before the send, and the recipient is marked done once it returns, whether it worked or not. Returns how
     * many were sent.
     */
    public function sendPauseNotices()
    {
        $pdo = $this->deeb->cnxx;
        if (!Notify::isAvailable($pdo)) return 0;
        $sent = 0;
        foreach (Notify::pendingPauseNotices($pdo) as $pending) {
            $limit = (int) ini_get('max_execution_time');
            if ($limit > 0 && $limit - (microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) < 20) break;
            list($channel, $user_id) = $pending;
            $channel_id = (int) $channel['id'];
            $paused_time = (string) $channel['paused_time'];
            $state = in_array($user_id . ':try1', explode(',', (string) $channel['pause_notices']), true) ? 'try1' : 'new';
            $stmt = $pdo->prepare("
                SELECT u.email_address, u.active, u.admin, COALESCE(us.default_language, '') AS default_language
                FROM users AS u
                LEFT JOIN user_settings AS us ON us.user_id = u.id
                WHERE u.id = :id");
            $stmt->bindValue('id', $user_id, \PDO::PARAM_INT);
            $stmt->execute();
            $user = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$user || (string) $user['active'] !== '1' || (string) $user['email_address'] === ''
                || ((int) $channel['user_id'] === 0 && (string) $user['admin'] !== '1')) {
                Notify::pauseNoticeStep($pdo, $channel_id, $paused_time, $user_id, $state, 'done');
                continue;
            }
            $try = $state === 'new' ? 'try1' : 'try2';
            if (!Notify::pauseNoticeStep($pdo, $channel_id, $paused_time, $user_id, $state, $try)) continue;
            $language = (string) $user['default_language'] !== '' ? (string) $user['default_language'] : 'en_US.UTF-8';
            $full_url = $this->full_url;
            list($subject, $html, $text) = Notify::inLanguage($language, function () use ($channel, $full_url) {
                return Email::pauseMessage($channel, $full_url);
            });
            if ($this->send(_('Notification Paused'), (string) $user['email_address'], $subject, $html, $text, 10)) $sent++;
            Notify::pauseNoticeStep($pdo, $channel_id, $paused_time, $user_id, $try, 'done');
        }
        return $sent;
    }

    // A pause email: array(subject, HTML, text) saying which channel was paused, why, and how to fix it
    public static function pauseMessage(array $channel, $full_url)
    {
        $esc = function ($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); };
        $name = html_entity_decode((string) $channel['name'], ENT_QUOTES, 'UTF-8');
        // TRANSLATORS: An email's subject. %s is the notification channel's name.
        $subject = sprintf(_('Notifications to %s are paused'), $name);
        if ((string) $channel['paused_reason'] === 'backlog') {
            // TRANSLATORS: %s is a number of days
            $why = sprintf(ngettext('The service kept asking DomainMOD to slow down for %s day, so alerts to it are paused.',
                'The service kept asking DomainMOD to slow down for %s days, so alerts to it are paused.', Notify::BACKLOG_DAYS), Notify::BACKLOG_DAYS);
        } else {
            // TRANSLATORS: %s is a number of hours
            $why = sprintf(ngettext('Sending to it failed several times in a row for more than %s hour, so alerts to it are paused.',
                'Sending to it failed several times in a row for more than %s hours, so alerts to it are paused.', Notify::PAUSE_HOURS), Notify::PAUSE_HOURS);
        }
        $last = (string) $channel['last_result'] !== '' ? NotifyHttp::resultText((string) $channel['last_result']) : '';
        // TRANSLATORS: %s is a number of days
        $fix = sprintf(ngettext('Check the channel, fix what stopped it, and then click Resume on its Notifications page. Alerts from the last %s day that are still waiting go out on the next runs after you click Resume.',
            'Check the channel, fix what stopped it, and then click Resume on its Notifications page. Alerts from the last %s days that are still waiting go out on the next runs after you click Resume.', Notify::RESUME_DAYS), Notify::RESUME_DAYS);
        $page = (int) $channel['user_id'] === 0 ? '/admin/notifications/' : '/settings/notifications/';
        $url = ((string) $full_url === '' || (string) $full_url === 'http://') ? '' : rtrim((string) $full_url, '/') . $page;
        $html = '<p>' . $esc($why) . '</p>' . ($last !== '' ? '<p>' . $esc($last) . '</p>' : '') . '<p>' . $esc($fix) . '</p>'
            . ($url !== '' ? '<p><a href="' . $esc($url) . '">' . $esc(_('Open the Notifications page')) . '</a></p>' : '');
        $text = $why . "\n\n" . ($last !== '' ? $last . "\n\n" : '') . $fix . ($url !== '' ? "\n\n" . $url : '') . "\n";
        return array($subject, $html, $text);
    }

    public function intPhpMail($email_title, $to_address, $subject, $message_html, $message_text)
    {
        $mail = $this->getMailer();
        $mail->isMail();
        // PHPMailer turns down an address it can't use (and would then send with no From), so that counts as a failed send.
        $from_ok = $mail->setFrom(self::address($this->from_address), SOFTWARE_TITLE);
        // The envelope sender (the Return-Path), passed to mail() as -f unless PHP's sendmail_path already sets one.
        $mail->Sender = self::address($this->from_address);
        $mail->addReplyTo(self::address($this->from_address));
        self::setMessage($mail, $to_address, $subject, $message_html, $message_text);

        $log_extra = array(_('Method') => 'PHP mail()', _('To') => $to_address, _('From') => $this->from_address,
            _('Subject') => $subject);

        if ($from_ok && $mail->send()) {

            // The email has gone, so a log line that can't be written never makes it a failed send (which the expiry email
            // would send again on its retry)
            try {
                $log_message = $email_title . ' ' . _('Email :: SEND SUCCEEDED');
                $this->log->info($log_message, $log_extra);
            } catch (\Throwable $e) {
                error_log('DomainMOD: a sent email could not be logged (' . get_class($e) . ')');
            }
            return true;

        } else {

            // A log line that can't be written never stops the caller (the expiry email goes on to its next user)
            try {
                $log_message = $email_title . ' ' . _('Email :: SEND FAILED');
                $this->log->error($log_message, $log_extra);
            } catch (\Throwable $e) {
                error_log('DomainMOD: a failed email could not be logged (' . get_class($e) . ')');
            }
            return false;

        }
    }

    // A new PHPMailer for one email (its own method, so the tests can use one that doesn't send anything).
    public function getMailer()
    {
        return new PHPMailer();
    }

    /*
     * The parts of an email that are the same however it's sent (PHP's mail() here, or SMTP in Smtp.php): the
     * recipient, subject, and HTML and plain-text versions, plus the logo as an inline image when the HTML shows it.
     */
    public static function setMessage($mail, $to_address, $subject, $message_html, $message_text)
    {
        $mail->CharSet = EMAIL_ENCODING_TYPE;
        $mail->addAddress(self::address($to_address));
        $mail->isHTML(true);  // Set email format to HTML
        $mail->Subject = $subject;
        $mail->Body = $message_html;
        $mail->AltBody = $message_text;

        if (strpos($message_html, 'cid:' . self::LOGO_CID) !== false) {

            $mail->addEmbeddedImage(self::logoFile(), self::LOGO_CID, 'logo.png', PHPMailer::ENCODING_BASE64,
                'image/png');

        }
    }

    /*
     * A stored email address as it was typed. Addresses are saved HTML-escaped (Sanitize::text()), so one with & or '
     * in it would otherwise reach the mailer escaped (such as o&#039;brien@example.com), and the email wouldn't go.
     */
    public static function address($address)
    {
        return (new Unsanitize())->text((string) $address);
    }

    // The logo file that's sent with the emails.
    public static function logoFile()
    {
        return DIR_ROOT . '/images/logo.png';
    }

    /*
     * The logo at the top of an email, linked to the installation. It's on a white cell so it stays readable when a mail
     * app shows the email in dark mode. If the file can't be read, so it can't be sent with the email, the logo is shown
     * from the installation instead, as before.
     */
    public function logoHtml()
    {
        $url = htmlspecialchars($this->full_url . '/', ENT_QUOTES);
        $src = is_readable(self::logoFile()) ? 'cid:' . self::LOGO_CID : $url . 'images/logo.png';
        return '<table cellspacing="0" cellpadding="6" border="0" bgcolor="#FFFFFF" style="background-color: #FFFFFF;"><tr>'
            . '<td bgcolor="#FFFFFF" style="background-color: #FFFFFF;"><a title="' . SOFTWARE_TITLE . '" href="' . $url
            . '"><img src="' . $src . '" width="204" height="32" border="0" alt="' . SOFTWARE_TITLE
            . '" style="display: block;"></a></td></tr></table>';
    }

    /*
     * Tags for an email's head that ask mail apps not to invert it in dark mode, so the logo and colours show as designed
     * in the apps that honour them (color-scheme, plus supported-color-schemes for older versions of Apple Mail).
     */
    public static function colorSchemeTags()
    {
        return '<meta name="color-scheme" content="light only"><meta name="supported-color-schemes" content="light only">';
    }

    /*
     * Sends the expiry email to every subscribed user, and returns what happened, for the Task Scheduler (see
     * ExpirationEmailTask): whether anything is expiring, and how many users it was for, sent to, not sent to (the
     * transport refused it), left for the retry (pending), and sent to without the day being saved (unrecorded).
     *
     * With a scheduled day ($day, Y-m-d), users already sent it for that day are left out, each user is read again just
     * before their send (so one made inactive, unsubscribed, or sent it by another attempt is skipped, and the email goes
     * to the address read then), and each accepted send saves the day for that user, only while the address is still the
     * one it went to. A user whose address changed in between is pending, and the retry sends to the new address. Run
     * Now gives no day, and sends to every subscribed user without saving anything.
     */
    public function sendExpirations($from_cron = false, $day = '')
    {
        $counts = array('expiring' => false, 'recipients' => 0, 'sent' => 0, 'failed' => 0, 'pending' => 0, 'unrecorded' => 0);

        $timestamp_basic = $this->time->timeBasic();
        $timestamp_long = $this->time->timeLong();

        $send_to = $this->getExpEmRecip($day);
        $subject = _('Upcoming Expirations') . ' - ' . $timestamp_long;

        // Nothing expiring: no email
        $expiring = $this->checkExpiring($from_cron);
        if ($expiring === false) return $counts;
        list($result_domains, $result_ssl, $result_hosting) = $expiring;
        $counts['expiring'] = true;
        $counts['recipients'] = count($send_to);
        if (!$send_to) return $counts;

        $message_html = '';
        $message_html .= $this->messageTopHtml($subject);
        $message_html .= $this->showDomainsHtml($result_domains, $timestamp_basic);
        $message_html .= $this->showHostingHtml($result_hosting);
        $message_html .= $this->showSslHtml($result_ssl, $timestamp_basic);
        $message_html .= $this->messageBottomHtml();

        $message_text = $subject . "\n\n";
        $message_text .= $this->messageTopText();
        $message_text .= $this->showDomainsText($result_domains, $timestamp_basic);
        $message_text .= $this->showHostingText($result_hosting);
        $message_text .= $this->showSslText($result_ssl, $timestamp_basic);
        $message_text .= $this->messageBottomText();

        $sent_since_pause = false;
        foreach ($send_to as $row_recipients) {

            // The pause between emails comes before the reread, so the address and subscription are read just before
            // the send. A pause comes before checking the next user only when a send was attempted since the last
            // pause, so users skipped in between add no time.
            if ($sent_since_pause) {
                $this->pause();
                $sent_since_pause = false;
            }

            $address = $row_recipients->email_address;
            if ($day !== '') {
                $address = $this->recipientAddress((int) $row_recipients->id, $day);
                if ($address === false) continue;
            }
            $sent_since_pause = true;

            if (!$this->send(_('Expiration'), $address, $subject, $message_html, $message_text)) {
                $counts['failed']++;
                continue;
            }
            $counts['sent']++;

            if ($day === '') continue;
            $recorded = $this->recordDay((int) $row_recipients->id, $address, $day);
            if ($recorded === null) {
                $counts['unrecorded']++;
            } elseif (!$recorded && $this->recipientAddress((int) $row_recipients->id, $day) !== false) {
                $counts['pending']++;
            }

        }

        return $counts;
    }

    /*
     * The address a subscribed user's expiry email goes to, read just before it's sent, or false when they're no longer
     * active or subscribed, or have already been sent it for $day (by another attempt). The address is as stored
     * (HTML-escaped, see address()), so it can be matched byte for byte when the day is saved.
     */
    protected function recipientAddress($user_id, $day)
    {
        $stmt = $this->deeb->cnxx->prepare("
            SELECT u.email_address
            FROM users AS u, user_settings AS us
            WHERE u.id = us.user_id
              AND u.id = :user_id
              AND u.active = '1'
              AND us.expiration_emails = '1'
              AND us.expiration_email_day <> :day");
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->bindValue('day', $day, \PDO::PARAM_STR);
        $stmt->execute();
        $address = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $address === false ? false : (string) $address;
    }

    /*
     * Saves $day as the day this user was sent the expiry email, only while their stored address is still exactly the
     * one it went to (BINARY, since the column's collation would match an address changed only in case). Returns true
     * when saved, false when the address no longer matches (or the day was already saved), and null when the write failed
     * twice, which the task counts as a failure, so the retry sends it again rather than missing it.
     */
    protected function recordDay($user_id, $address, $day)
    {
        for ($try = 1; $try <= 2; $try++) {
            try {
                $stmt = $this->deeb->cnxx->prepare("
                    UPDATE user_settings
                    SET expiration_email_day = :day
                    WHERE user_id = :user_id
                      AND EXISTS (SELECT 1
                                  FROM users AS u
                                  WHERE u.id = :address_user_id
                                    AND BINARY u.email_address = :address)");
                $stmt->bindValue('day', $day, \PDO::PARAM_STR);
                $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
                $stmt->bindValue('address_user_id', $user_id, \PDO::PARAM_INT);
                $stmt->bindValue('address', $address, \PDO::PARAM_STR);
                $stmt->execute();
                return $stmt->rowCount() > 0;
            } catch (\Throwable $e) {
                if ($try === 2) {
                    error_log('DomainMOD: the expiration email day could not be saved for user ' . (int) $user_id
                        . ' (' . get_class($e) . ')');
                }
            }
        }
        return null;
    }

    // The wait between two expiry emails, so a mail server isn't sent them all at once (its own method for the tests)
    protected function pause()
    {
        sleep(2);
    }

    public function getSettings()
    {
        $url = '';
        $email = '';
        $days = '';
        $signature = '';
        $use_smtp = '';

        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT full_url, email_address, expiration_days, email_signature, use_smtp
            FROM settings");
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to retrieve email settings';
            $this->log->critical($log_message);

        } else {

            $url = $result->full_url;
            $email = $result->email_address;
            $days = $result->expiration_days;
            $signature = $result->email_signature;
            $use_smtp = $result->use_smtp;

        }
        return array($url, $email, $days, $signature, $use_smtp);
    }

    public function getEmailSignature()
    {
        $first_name = '';
        $last_name = '';
        $email_address = '';

        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT first_name, last_name, email_address
            FROM users
            WHERE id = :user_id");
        $stmt->bindValue('user_id', $this->email_signature, \PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to retrieve email signature user ID';
            $this->log->critical($log_message);

        } else {

            $first_name = $result->first_name;
            $last_name = $result->last_name;
            $email_address = $result->email_address;

        }
        return array($first_name, $last_name, $email_address);
    }

    public function checkExpiring($from_cron = false)
    {
        $date = $this->time->timeBasicPlusDays($this->number_of_days);
        $pdo = $this->deeb->cnxx;

        // With Renew or Drop's columns (see RenewalDecision), each domain's decision, so one marked to drop is marked so
        $stmt = $pdo->prepare("
            SELECT id, expiry_date, domain" . (RenewalDecision::isAvailable($pdo)
                ? ", active, renewal_decision, renewal_decision_expiry" : "") . "
            FROM domains
            WHERE active NOT IN ('0', '10')
              AND expiry_date <= :date
            ORDER BY expiry_date, domain");
        $stmt->bindValue('date', $date, \PDO::PARAM_STR);
        $stmt->execute();
        $result = $stmt->fetchAll();

        if (!$result) {

            $domains_expiring = '0';

        } else {

            $domains_expiring = $result;

        }

        // SSL certificates by their next date (the earlier of the Expiry Date and the Order Expiry Date, see SslOrderDate)
        $order_dates = SslOrderDate::isAvailable($pdo);
        $next_date = SslOrderDate::nextSql('sslc', $order_dates);
        $stmt = $pdo->prepare("
            SELECT sslc.id, sslc.expiry_date" . ($order_dates ? ", sslc.order_expiry_date" : "") . ", " . $next_date . " AS next_date,
                sslc.name, sslt.type
            FROM ssl_certs AS sslc, ssl_cert_types AS sslt
            WHERE sslc.type_id = sslt.id
              AND sslc.active NOT IN ('0')
              AND " . $next_date . " <= :date
            ORDER BY next_date, sslc.name");
        $stmt->bindValue('date', $date, \PDO::PARAM_STR);
        $stmt->execute();
        $result = $stmt->fetchAll();

        if (!$result) {

            $ssl_expiring = '0';

        } else {

            $ssl_expiring = $result;

        }

        $hosting_expiring = $this->hostingExpiring();

        if ($domains_expiring != '0' || $ssl_expiring != '0' || $hosting_expiring) {
            return array($domains_expiring, $ssl_expiring, $hosting_expiring);
        } else {
            // Nothing expiring (Run Now's message says so, see ExpirationEmailTask::runNowMessages())
            return false;
        }
    }

    /*
     * The hosting services for the expiration email, once the database update has added the hosting tables (an empty
     * list before then): every service in any status except Cancelled whose renewal date is on or before the hosting
     * cut-off, the hosting date plus the email's number of days, each with its renewal state (see hostingRows()). The
     * hosting date, not the UTC date the domain and SSL sections use, is worked out once here, so just after midnight in
     * a zone ahead of UTC a one-day window still includes tomorrow there.
     */
    public function hostingExpiring()
    {
        $pdo = $this->deeb->cnxx;
        $this->hosting_available = Hosting::isAvailable($pdo);
        if (!$this->hosting_available) return array();

        $this->hosting_date = Hosting::hostingDate($pdo);
        $cutoff = Hosting::addDays($this->hosting_date, (int) $this->number_of_days);

        $stmt = $pdo->prepare("
            SELECT hs.id, hs.name, hs.expiry_date, hs.billing_term, hs.renewal_day, hs.autorenew, hs.active, ht.type
            FROM hosting_services AS hs
            LEFT JOIN hosting_types AS ht ON hs.type_id = ht.id
            WHERE hs.active <> 0
              AND hs.expiry_date <= :cutoff
            ORDER BY hs.expiry_date, hs.name");
        $stmt->bindValue('cutoff', $cutoff, \PDO::PARAM_STR);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        return self::hostingRows($rows, $this->hosting_date, $cutoff);
    }

    /*
     * Keeps the hosting service rows whose renewal date is on or before $cutoff, sorted by it (then by name), each with
     * its renewal state on $hosting_date (Hosting::renewalState()): state, and overdue and confirm saying which. Every
     * service is listed on its stored date, since DomainMOD never moves a date by itself, and one waiting for its
     * renewal to be confirmed keeps an otherwise empty email going, since it asks the reader to act.
     */
    public static function hostingRows($rows, $hosting_date, $cutoff)
    {
        $kept = array();
        foreach ($rows as $row) {
            if ((string) $row->expiry_date > $cutoff) continue;
            $row->state = Hosting::renewalState($row->active, $row->autorenew, $row->expiry_date, $row->billing_term,
                $hosting_date);
            $row->overdue = $row->state === Hosting::STATE_OVERDUE;
            $row->confirm = $row->state === Hosting::STATE_CONFIRM;
            $kept[] = $row;
        }

        usort($kept, function ($a, $b) {
            return array((string) $a->expiry_date, (string) $a->name) <=> array((string) $b->expiry_date, (string) $b->name);
        });

        return $kept;
    }

    /*
     * The users subscribed to the expiry email (each row's id and email_address), leaving out those already sent it for
     * $day when one is given (Y-m-d, see sendExpirations()). An empty list when there are none (Run Now's message says
     * so, see ExpirationEmailTask::runNowMessages()).
     */
    public function getExpEmRecip($day = '')
    {
        $stmt = $this->deeb->cnxx->prepare("
            SELECT u.id, u.email_address
            FROM users AS u, user_settings AS us
            WHERE u.id = us.user_id
              AND u.active = '1'
              AND us.expiration_emails = '1'" . ($day !== '' ? "
              AND us.expiration_email_day <> :day" : "") . "
            ORDER BY u.id");
        if ($day !== '') $stmt->bindValue('day', $day, \PDO::PARAM_STR);
        $stmt->execute();
        $result = $stmt->fetchAll();
        $stmt->closeCursor();

        return $result ? $result : array();
    }

    public function messageTopHtml($subject)
    {
        ob_start(); ?>
        <?php echo (new Layout())->emailHtmlTag(); ?>
        <head><?php echo self::colorSchemeTags(); ?><title><?php echo $subject; ?></title></head>
        <body bgcolor="#FFFFFF">
        <table width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#FFFFFF">
        <tr>
        <td width="100%" bgcolor="#FFFFFF">
        <font color="#000000" size="2" face="Verdana, Arial, Helvetica, sans-serif">
        <?php echo $this->logoHtml(); ?>
        <BR>
        <?php echo $this->introLine(); ?><BR>
        <BR>
        <?php echo sprintf(_('If you would like to change the frequency of this email notification please contact your %s administrator.'), SOFTWARE_TITLE); ?><BR>
        <BR><?php
        return ob_get_clean();
    }

    // The email's opening line, naming hosting services too once the database update has added them
    public function introLine()
    {
        if ($this->hosting_available) {
            return sprintf(ngettext('Below is a list of all the domains, hosting services, and SSL certificates in %1$s that are expiring or renewing in the next %2$s day.', 'Below is a list of all the domains, hosting services, and SSL certificates in %1$s that are expiring or renewing in the next %2$s days.', (int) $this->number_of_days), SOFTWARE_TITLE, $this->number_of_days);
        }
        return sprintf(_('Below is a list of all the Domains & SSL Certificates in %s that are expiring in the next %s days.'), SOFTWARE_TITLE, $this->number_of_days);
    }

    public function messageTopText()
    {
        $message = $this->introLine() . "\n\n";
        $message .= sprintf(_('If you would like to change the frequency of this email notification please contact your %s administrator.'), SOFTWARE_TITLE) . "\n\n";
        return $message;
    }

    /*
     * Whether an expiry email row is a domain whose current decision is Drop (see RenewalDecision::current()), marked
     * "*DROPPING*" in both versions. A row read without the decision columns never is.
     */
    public static function isDropping($row_domains)
    {
        if (!isset($row_domains->renewal_decision)) return false;
        return RenewalDecision::current($row_domains->renewal_decision, $row_domains->renewal_decision_expiry,
            $row_domains->expiry_date, $row_domains->active) === RenewalDecision::STATE_DROP;
    }

    // The "*DROPPING*" mark for a domain marked to drop, as the overdue mark is written
    public static function droppingMark()
    {
        // TRANSLATORS: Shown in capitals in the expiry email beside a domain marked Drop on Renew or Drop
        return '*' . Format::toUpper(_('Dropping')) . '*';
    }

    public function showDomainsHtml($result_domains, $timestamp_basic)
    {
        ob_start();
        if ($result_domains) { ?>
            <strong><u><?php echo _('Domains'); ?></u></strong><BR><?php
            foreach ($result_domains as $row_domains) {
                if ($row_domains->expiry_date < $timestamp_basic) { ?>

                    <font color="#CC0000"><?php echo $row_domains->expiry_date; ?></font>&nbsp;&nbsp;<a
                        href="<?php echo $this->full_url; ?>/domains/edit.php?did=<?php echo $row_domains->id;
                        ?>"><?php echo $row_domains->domain; ?></a>&nbsp;&nbsp;<font
                        color="#CC0000">*<?php echo Format::toUpper(_('Expired')); ?>*</font><?php
                    if (self::isDropping($row_domains)) { ?>&nbsp;&nbsp;<?php echo self::droppingMark(); } ?><BR><?php
                } else { ?>

                    <?php echo $row_domains->expiry_date; ?>&nbsp;&nbsp;<a href="<?php echo $this->full_url;
                    ?>/domains/edit.php?did=<?php echo $row_domains->id; ?>"><?php echo $row_domains->domain;
                        ?></a><?php
                    if (self::isDropping($row_domains)) { ?>&nbsp;&nbsp;<?php echo self::droppingMark(); } ?><BR><?php
                }
            }
        }
        return ob_get_clean();
    }

    public function showDomainsText($result_domains, $timestamp_basic)
    {
        $message = '';
        if ($result_domains) {
            $message .= "[" . Format::toUpper(_('Domains')) . "]\n";
            foreach ($result_domains as $row_domains) {
                if ($row_domains->expiry_date < $timestamp_basic) {
                    $message .= $row_domains->expiry_date . " - " . $row_domains->domain . " *" . Format::toUpper(_('Expired')) . "*"
                        . (self::isDropping($row_domains) ? " " . self::droppingMark() : "") . "\n";
                } else {
                    $message .= $row_domains->expiry_date . " - " . $row_domains->domain
                        . (self::isDropping($row_domains) ? " " . self::droppingMark() : "") . "\n";
                }
            }
            $message .= "\n";
        }
        return $message;
    }

    /*
     * An SSL certificate's date and note in the expiry email: its next date (the Expiry Date for a row read without one),
     * and what it needs when it has an Order Expiry Date (SslOrderDate::emailNote(), '' otherwise), worked out once so
     * the HTML and plain text versions always say the same
     */
    public static function sslLine($row_ssl, $timestamp_basic)
    {
        $row = (array) $row_ssl;
        $date = (string) ($row['next_date'] ?? $row['expiry_date']);
        return array($date, SslOrderDate::emailNote($row, $timestamp_basic));
    }

    public function showSslHtml($result_ssl, $timestamp_basic)
    {
        ob_start();
        if ($result_ssl) { ?>
            <BR><strong><u><?php echo _('SSL Certificates'); ?></u></strong><BR><?php
            foreach ($result_ssl as $row_ssl) {
                list($date, $note) = self::sslLine($row_ssl, $timestamp_basic);
                $note_html = $note !== '' ? '&nbsp;-&nbsp;' . htmlspecialchars($note, ENT_QUOTES, 'UTF-8') : '';
                if ($date < $timestamp_basic) { ?>
                    <font color="#CC0000"><?php echo $date; ?></font>&nbsp;&nbsp;<a
                        href="<?php echo $this->full_url; ?>/ssl/edit.php?sslcid=<?php echo $row_ssl->id;
                        ?>"><?php echo $row_ssl->name; ?> (<?php echo $row_ssl->type; ?>)</a><?php echo $note_html;
                        ?>&nbsp;&nbsp;<font color="#CC0000">*<?php echo Format::toUpper(_('Expired')); ?>*</font><BR><?php
                } else { ?>
                    <?php echo $date; ?>&nbsp;&nbsp;<a href="<?php echo $this->full_url;
                    ?>/ssl/edit.php?sslcid=<?php echo $row_ssl->id; ?>"><?php echo $row_ssl->name; ?>
                        (<?php echo $row_ssl->type; ?>)</a><?php echo $note_html; ?><BR><?php
                }
            }
        }
        return ob_get_clean();
    }

    public function showSslText($result_ssl, $timestamp_basic)
    {
        $message = '';
        if ($result_ssl) {
            $message .= "[" . _('SSL Certificates') . "]\n";
            foreach ($result_ssl as $row_ssl) {
                list($date, $note) = self::sslLine($row_ssl, $timestamp_basic);
                $note_text = $note !== '' ? " - " . $note : '';
                if ($date < $timestamp_basic) {
                    $message .= $date . " - " . $row_ssl->name . " (" . $row_ssl->type . ")" . $note_text . " *" . Format::toUpper(_('Expired')) . "*\n";
                } else {
                    $message .= $date . " - " . $row_ssl->name . " (" . $row_ssl->type . ")" . $note_text . "\n";
                }
            }
            $message .= "\n";
        }
        return $message;
    }

    // The Hosting section of the HTML email, by renewal date, with the overdue ones marked in red and those waiting for
    // their renewal to be confirmed in amber
    public function showHostingHtml($result_hosting)
    {
        ob_start();
        if ($result_hosting) { ?>
            <BR><strong><u><?php echo _('Hosting'); ?></u></strong><BR><?php
            foreach ($result_hosting as $row_hosting) {
                // Names and service types are stored HTML-escaped (as SSL certificates' are), so they're printed as is
                $hosting_name = (string) $row_hosting->name;
                if ((string) $row_hosting->type !== '') $hosting_name .= ' (' . $row_hosting->type . ')';
                if ($row_hosting->overdue) { ?>
                    <font color="#CC0000"><?php echo $row_hosting->expiry_date; ?></font>&nbsp;&nbsp;<a
                        href="<?php echo $this->full_url; ?>/hosting/edit.php?hsid=<?php echo (int) $row_hosting->id;
                        ?>"><?php echo $hosting_name; ?></a>&nbsp;&nbsp;<font
                        color="#CC0000">*<?php echo Format::toUpper(_('Overdue')); ?>*</font><BR><?php
                } elseif ($row_hosting->confirm) { ?>
                    <font color="#995C00"><?php echo $row_hosting->expiry_date; ?></font>&nbsp;&nbsp;<a
                        href="<?php echo $this->full_url; ?>/hosting/edit.php?hsid=<?php echo (int) $row_hosting->id;
                        ?>"><?php echo $hosting_name; ?></a>&nbsp;&nbsp;<font
                        color="#995C00">*<?php echo Format::toUpper(_('Confirm renewal')); ?>*</font><BR><?php
                } else { ?>
                    <?php echo $row_hosting->expiry_date; ?>&nbsp;&nbsp;<a href="<?php echo $this->full_url;
                    ?>/hosting/edit.php?hsid=<?php echo (int) $row_hosting->id; ?>"><?php echo $hosting_name; ?></a><BR><?php
                }
            }
        }
        return ob_get_clean();
    }

    // The Hosting section of the plain text email, by renewal date, with the overdue ones and those waiting for their
    // renewal to be confirmed marked
    public function showHostingText($result_hosting)
    {
        $message = '';
        if ($result_hosting) {
            $message .= "[" . _('Hosting') . "]\n";
            foreach ($result_hosting as $row_hosting) {
                // The plain text part shows the stored, HTML-escaped names as typed
                $unsanitize = new Unsanitize();
                $hosting_name = $unsanitize->text((string) $row_hosting->name);
                if ((string) $row_hosting->type !== '') $hosting_name .= " (" . $unsanitize->text((string) $row_hosting->type) . ")";
                if ($row_hosting->overdue) {
                    $message .= $row_hosting->expiry_date . " - " . $hosting_name . " *" . Format::toUpper(_('Overdue')) . "*\n";
                } elseif ($row_hosting->confirm) {
                    $message .= $row_hosting->expiry_date . " - " . $hosting_name . " *" . Format::toUpper(_('Confirm renewal')) . "*\n";
                } else {
                    $message .= $row_hosting->expiry_date . " - " . $hosting_name . "\n";
                }
            }
            $message .= "\n";
        }
        return $message;
    }

    public function messageBottomHtml()
    {
        ob_start(); ?>
        <BR><?php echo _('Best Regards'); ?>,<BR><BR><?php echo $this->first_name . ' ' . $this->last_name; ?><BR><a
            target="_blank" href="mailto:<?php echo $this->email_address; ?>"><?php echo $this->email_address; ?></a><BR>
        </font>
        </td></tr>
        </table>
        <table width="575" cellspacing="0" cellpadding="0" border="0" bgcolor="#FFFFFF"><tr>
        <td width="100%"><font color="#000000" size="2" face="Verdana, Arial, Helvetica, sans-serif">
        <BR><hr width="100%" size="2" noshade><?php echo sprintf(_("You've received this email because you're currently subscribed to receive expiration notifications from the %s installation located at"), SOFTWARE_TITLE) . ': '; ?><a target="_blank" href="<?php echo $this->full_url; ?>/"><?php echo $this->full_url; ?>/</a><BR><BR><?php echo _('To unsubscribe from these notifications please visit') . ':'; ?><BR><a target="_blank" href="<?php echo $this->full_url; ?>/settings/profile/"><?php echo $this->full_url; ?>/settings/profile/</a><BR><BR></font>
        </td></tr>
        </table>
        </body>
        </html><?php
        return ob_get_clean();
    }

    public function messageBottomText()
    {
        $message = '';
        $message .= _('Best Regards') . ",\n";
        $message .= "\n";
        $message .= $this->first_name . ' ' . $this->last_name . "\n";
        $message .= $this->email_address . "\n\n";
        $message .= "---\n\n";
        $message .= sprintf(_("You've received this email because you're currently subscribed to receive expiration notifications from the %s installation located at"), SOFTWARE_TITLE) . ': ' . $this->full_url . "\n\n";
        $message .= _('To unsubscribe from these notifications please visit') . ': ' . $this->full_url . "/settings/profile/";
        return $message;
    }

} //@formatter:on
