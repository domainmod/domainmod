<?php
/**
 * /classes/DomainMOD/Smtp.php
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

class Smtp
{
    public $deeb;
    public $log;
    public $format;
    public $server;
    public $protocol;
    public $port;
    public $email_address;
    public $username;
    public $password;
    // Whether the saved password can't be read with this installation's key (see SecretBox), which fails a send only
    // when SMTP authentication is on
    public $password_unreadable = false;
    /*
     * Why the last send() failed: 'not_allowed' (OutboundGuard refused the server's destination, so nothing was sent),
     * 'local' (a cause on this server, such as TLS without stream_socket_client() or a $blocked_ranges value that can't
     * be read), or '' for an ordinary failure (and for a send that worked)
     */
    public $last_failure = '';

    // With destinations()' $first_only, the entry to start from next time
    public $next_entry = 0;

    const CONNECT_FAILED = 'SMTP Error: Could not connect to SMTP host.'; // PHPMailer's own message for it

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->log = new Log('class.smtp');
        $this->format = new Format();
        list($this->server, $this->protocol, $this->port, $this->email_address, $this->username, $this->password)
            = $this->getSettings();
    }

    /*
     * Sends one email through the SMTP server. The server's destination goes through OutboundGuard's ADMIN_SMTP rule
     * first, and PHPMailer is only ever given a checked address (in brackets for IPv6), with the TLS peer_name set to the
     * host name, so SNI and certificate checks still use the name the administrator entered: nothing reaches PHPMailer as
     * a name to resolve again. The message is built once (preSend()), then each checked address is tried in turn until
     * one connects (and finishes TLS and signing in), and the message goes once (postSend()) on that connection, so it's
     * never sent twice. Without stream_socket_client(), PHPMailer's fsockopen() fallback drops the TLS options, so a
     * server that uses TLS or SSL is refused then, and plain SMTP is still pinned. A value saved before 5.01.0 as a list,
     * or with a prefix or port in it, is split as PHPMailer would split it, and each entry checked and tried in order,
     * except with private hosts blocked, where it's refused.
     */
    public function send($email_title, $to_address, $reply_address, $subject, $message_html, $message_text, $timeout = null)
    {
        $this->last_failure = '';
        $mail = $this->getMailer();
        // A sender with a deadline (notifications) gives the whole send $timeout seconds: each connection attempt and SMTP
        // reply gets what's left of it (through SmtpDeadline, since PHPMailer gives each reply its own limit), and nothing
        // more is tried once it's used up
        $send_deadline = $timeout !== null ? microtime(true) + max(1, (int) $timeout) : null;
        $left = function () use ($send_deadline) {
            return max(1, (int) ceil($send_deadline - microtime(true)));
        };
        if ($timeout !== null) {
            $connection = new SmtpDeadline();
            $connection->deadline = $send_deadline;
            $mail->setSMTPInstance($connection);
            $mail->Timeout = $left();
        }
        // $mail->SMTPDebug = 3;  // Enable verbose debug output
        $mail->isSMTP();
        $mail->SMTPSecure = $this->protocol;
        $mail->Host = $this->server;
        $mail->Port = $this->port;
        // A server that takes mail without signing in (such as a local relay) has no username set. With no protocol,
        // PHPMailer doesn't switch to TLS on its own either, so a relay with a self-signed certificate can be used.
        $mail->SMTPAuth = (string) $this->username !== '';
        if ((string) $this->protocol === '') $mail->SMTPAutoTLS = false;
        $mail->Username = $this->username;
        $mail->Password = $this->password;
        $mail->setFrom(Email::address($this->email_address), SOFTWARE_TITLE);
        $mail->addReplyTo(Email::address($reply_address), SOFTWARE_TITLE . ' ' . _('Admin'));
        Email::setMessage($mail, $to_address, $subject, $message_html, $message_text);

        $log_extra = array(_('Method') => _('SMTP'), _('To') => $to_address, _('From') => $this->email_address,
            _('Subject') => $subject, _('Server') => $this->server, _('Port') => $this->port, _('Protocol') => $this->protocol,
            _('Username') => $this->format->obfusc($this->username), _('Password') => $this->format->obfusc($this->password),
            _('CharSet') => EMAIL_ENCODING_TYPE);

        // A username and password are never sent without encryption (System Settings only saves them with TLS or SSL,
        // so this only happens with settings saved some other way, such as an older version that saved any protocol).
        // A saved password this installation's key can't read is never sent, so with SMTP authentication on (a username
        // set) nothing is sent. With no username, the password isn't used, so it doesn't matter.
        if ($mail->SMTPAuth && $this->password_unreadable) {

            $log_extra[_('Error')] = _("The saved SMTP password can't be read with this installation's key, so nothing was sent. Enter it again in the System Settings.");
            $log_message = $email_title . ' ' . _('Email :: SEND FAILED');
            $this->logFailure($log_message, $log_extra);
            return false;

        }

        if ($mail->SMTPAuth && !in_array((string) $this->protocol, array('tls', 'ssl'), true)) {

            $log_extra[_('Error')] = _('An SMTP username is set, but the protocol isn\'t TLS or SSL, so nothing was sent. In the System Settings, choose TLS or SSL, or leave the username and password blank.');
            $log_message = $email_title . ' ' . _('Email :: SEND FAILED');
            $this->logFailure($log_message, $log_extra);
            return false;

        }

        // Every entry's destination, checked before anything is built or sent. A sender with a deadline checks them one at
        // a time instead (the first that's allowed, and the next only once that one has failed), so a slow lookup for a
        // later entry can't use up the time a working first one needs
        $lazy = $send_deadline !== null;
        list($candidates, $refusal) = $this->destinations($send_deadline, $lazy);
        if (!$candidates) {

            $this->last_failure = $refusal === '' ? '' : ($refusal === 'not_allowed' ? 'not_allowed' : 'local');
            if ($this->last_failure === 'not_allowed') {
                $log_extra[_('Error')] = _("The SMTP server's destination isn't allowed, so nothing was sent.");
            } elseif ($this->last_failure === 'local') {
                $log_extra[_('Error')] = _("This server couldn't make a guarded request, so nothing was sent.") . ' (' . $refusal . ')';
            } else {
                $log_extra[_('Error')] = $this->getSafeError(self::CONNECT_FAILED);
            }
            $log_message = $email_title . ' ' . _('Email :: SEND FAILED');
            $this->logFailure($log_message, $log_extra);
            return false;

        }

        // The same handling as PHPMailer's own send(): anything thrown is a logged failure, never an uncaught error
        $connected = false;
        $ssl_options = is_array($mail->SMTPOptions) ? $mail->SMTPOptions : array();
        $error = '';
        try {

            if ($mail->preSend()) {

                while ($candidates) {
                    foreach ($candidates as $candidate) {
                        list($destination, $secure, $plain, $entered) = $candidate;
                        foreach ($destination->addresses as $address) {
                            // An IPv4-mapped address goes in its IPv4 form, since PHPMailer's host check refuses dots in
                            // brackets
                            $packed = OutboundGuard::pack($address);
                            if ($packed !== null && strlen($packed) === 4) $address = (string) inet_ntop($packed);
                            $mail->Host = strpos($address, ':') !== false ? '[' . $address . ']' : $address;
                            $mail->Port = $destination->port;
                            $mail->SMTPSecure = $secure;
                            // PHPMailer skips opportunistic STARTTLS for a host of exactly localhost, which a pinned
                            // 127.0.0.1 would change, so a local relay that sends today still sends
                            $mail->SMTPAutoTLS = !$plain && strtolower(rtrim($entered, '.')) !== 'localhost';
                            // The TLS name is the host as entered (beside any options the mailer already has)
                            $mail->SMTPOptions = array_replace_recursive($ssl_options, array('ssl' => array('peer_name' => rtrim($entered, '.'))));
                            if ($send_deadline !== null) {
                                if (microtime(true) >= $send_deadline) break 3;
                                $mail->Timeout = $left();
                            }
                            try {
                                // A relay whose greeting was cut off (SmtpDeadline closes a connection that sends far too
                                // much) isn't connected, though PHPMailer counts a failed greeting as success without
                                // encryption or a sign-in, so the next address is tried
                                $connected = $mail->smtpConnect($mail->SMTPOptions);
                                if ($connected && $mail->getSMTPInstance() instanceof SmtpDeadline && $mail->getSMTPInstance()->cut_off) $connected = false;
                            } catch (\Throwable $e) {
                                $error = $e->getMessage();
                                $connected = false;
                            }
                            if ($connected) break 3;
                        }
                    }
                    // Only a lazy check has more entries to look at
                    $candidates = $lazy && microtime(true) < $send_deadline ? $this->destinations($send_deadline, true, $this->next_entry)[0] : array();
                }

                // Past the deadline, the message isn't started
                if ($connected && $send_deadline !== null && microtime(true) >= $send_deadline) {
                    $mail->smtpClose();
                    $connected = false;
                    $error = self::CONNECT_FAILED;
                }

                if ($connected) {
                    $sent = $mail->postSend();
                } else {
                    $sent = false;
                    if ($error === '') $error = (string) $mail->ErrorInfo;
                    if ($error === '') {
                        $smtp_error = $mail->getSMTPInstance()->getError();
                        $error = self::CONNECT_FAILED . (($smtp_error['error'] ?? '') !== '' ? ' ' . $smtp_error['error'] : '');
                    }
                }

            } else {

                $sent = false;

            }

        } catch (\Throwable $e) {

            $sent = false;
            $error = $e->getMessage();

        }

        if ($sent) {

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

            $log_extra[_('Error')] = $this->getSafeError($error !== '' ? $error : $mail->ErrorInfo, $connected);
            $log_message = $email_title . ' ' . _('Email :: SEND FAILED');
            $this->logFailure($log_message, $log_extra);
            return false;

        }
    }

    // A failed send's log line, which never stops the caller when it can't be written (the expiry email goes on to its
    // next user)
    protected function logFailure($log_message, array $log_extra)
    {
        try {
            $this->log->error($log_message, $log_extra);
        } catch (\Throwable $e) {
            error_log('DomainMOD: a failed email could not be logged (' . get_class($e) . ')');
        }
    }

    /*
     * The checked destinations to try, in order, as array(candidates, refusal). Each candidate is array(the
     * OutboundDestination, the entry's SMTPSecure, whether it's plain SMTP, the host as entered). The refusal says why
     * there's none: a local cause (such as bad_config, or no_stream for TLS without stream_socket_client()) when one came
     * up, 'not_allowed' when the guard refused every entry, or '' for an ordinary failure: nothing to try (every entry of
     * a saved list malformed by PHPMailer's own test, which are skipped as they are today), or, with private hosts
     * allowed, a name that didn't resolve, which is a DNS problem rather than a refusal, and wins over a refused entry as
     * an entry that was tried does. A lookup that ran out of time counts the same way whatever the setting. With $deadline, no lookup starts once it has passed. With $first_only, it stops at
     * the first allowed entry and sets next_entry, so a later call from $start checks the rest.
     */
    public function destinations($deadline = null, $first_only = false, $start = 0)
    {
        if (OutboundGuard::settings()['ranges_error'] !== '') return array(array(), 'bad_config');

        // Trimmed, as PHPMailer trims each host it's given, so a server saved with spaces around it still works
        $server = trim((string) $this->server);
        $old_form = self::isOldForm($server);
        if ($old_form && OutboundGuard::blocksPrivate()) return array(array(), 'not_allowed');

        $entries = $old_form ? self::entries($server, $this->port)
            : array(array('valid' => true, 'host' => $server, 'prefix' => '', 'port' => self::effectivePort($this->port)));

        $candidates = array();
        $refused = false;
        $unresolved = false;
        $local = '';
        $this->next_entry = count($entries);
        foreach (array_slice($entries, (int) $start, null, true) as $index => $entry) {
            if (!$entry['valid']) continue;
            // A send with a deadline resolves no more entries once it has passed (what's resolved so far is tried)
            if ($deadline !== null && microtime(true) >= $deadline) break;
            // An entry's own ssl:// or tls:// prefix wins over the protocol field, as PHPMailer has it, and only an
            // entry with neither is plain SMTP (any other protocol value, an unrecognized one included, can start
            // STARTTLS)
            $secure = $entry['prefix'] !== '' ? $entry['prefix'] : (string) $this->protocol;
            $plain = $entry['prefix'] === '' && (string) $this->protocol === '';
            $destination = OutboundGuard::check($entry['host'], $entry['port'], OutboundGuard::ADMIN_SMTP, $deadline);
            if (!$destination->allowed) {
                if ($destination->isServerProblem()) {
                    $local = $destination->reason;
                } elseif ($destination->reason === 'timeout'
                    || ($destination->reason === 'no_dns' && !OutboundGuard::blocksPrivate())) {
                    // A lookup that ran out of time is never a refusal, even with private hosts blocked
                    $unresolved = true;
                } else {
                    $refused = true;
                }
                continue;
            }
            if (!$plain && !OutboundGuard::streamSocketsAvailable()) {
                $local = 'no_stream';
                continue;
            }
            $candidates[] = array($destination, $secure, $plain, $entry['host']);
            if ($first_only) {
                $this->next_entry = $index + 1;
                break;
            }
        }

        if ($candidates) return array($candidates, '');
        if ($local !== '') return array(array(), $local);
        return array(array(), $refused && !$unresolved ? 'not_allowed' : '');
    }

    /*
     * Whether a saved SMTP server is in the form 5.01.0 no longer saves: a list, a protocol prefix, or a port in it,
     * rather than a single host name or IP address (judged without spaces around it, as sending trims it)
     */
    public static function isOldForm($server)
    {
        $server = trim((string) $server);
        if (strpos($server, ';') !== false || preg_match('#^\s*(ssl|tls)://#i', $server)) return true;
        if (strpos($server, ':') === false) return false;
        $inner = (substr($server, 0, 1) === '[' && substr($server, -1) === ']') ? substr($server, 1, -1) : $server;
        return filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false;
    }

    /*
     * An old-form value's entries, split exactly as PHPMailer splits them: each array('valid' => whether PHPMailer's own
     * test accepts it, 'host', 'prefix' => '', 'ssl', or 'tls', 'port' => the entry's own port when it's from 1 to
     * 65535, otherwise the port field, and 25 when that's blank or 0)
     */
    public static function entries($server, $port_field)
    {
        $entries = array();
        foreach (explode(';', (string) $server) as $entry) {
            if (!preg_match('/^(?:(ssl|tls):\/\/)?(.+?)(?::(\d+))?$/', trim($entry), $parts)) {
                $entries[] = array('valid' => false, 'host' => '', 'prefix' => '', 'port' => 0);
                continue;
            }
            $own_port = isset($parts[3]) && is_numeric($parts[3]) && $parts[3] > 0 && $parts[3] < 65536;
            $entries[] = array('valid' => PHPMailer::isValidHost($parts[2]), 'host' => $parts[2], 'prefix' => $parts[1],
                'port' => $own_port ? (int) $parts[3] : self::effectivePort($port_field));
        }
        return $entries;
    }

    // The port field as PHPMailer uses it: 25 when it's blank or 0 (System Settings stores a blank port as 0)
    public static function effectivePort($port)
    {
        if (is_int($port)) return $port === 0 ? 25 : $port;
        $port = trim((string) $port);
        if ($port === '' || $port === '0') return 25;
        return preg_match('/^[0-9]{1,5}$/', $port) ? (int) $port : -1;
    }

    // A new PHPMailer for one email (its own method, so the tests can use one that doesn't send anything).
    public function getMailer()
    {
        require_once DIR_ROOT . '/vendor/autoload.php';
        return new PHPMailer();
    }

    /*
     * PHPMailer's reason for a failed send, for the log. Its messages don't include the login, but they can quote the
     * mail server's reply, so anything that could be the username or password is hidden in case a server ever echoes
     * it back: any encoded word (as SMTP logins send them) that decodes to the login, then the values themselves and
     * any long enough piece of the password. Angle brackets become round ones, since the Debug Log shows the text as
     * it is.
     */
    public function getSafeError($error, $connected = false)
    {
        $error = trim((string) $error);

        // With private hosts blocked, the reply of a server a customer's administrator can aim (which can quote a banner
        // or name an address) is recorded only as a category
        if (OutboundGuard::blocksPrivate()) {
            if ($connected) return _('Refused by the server');
            if (stripos($error, 'timed out') !== false) return _('Timed out');
            if (preg_match('/certificate|crypto|ssl|tls/i', $error)) return _('Certificate check failed');
            return _('Could not connect');
        }

        $username = (string) $this->username;
        $password = (string) $this->password;

        // Encoded words first, such as the AUTH LOGIN, AUTH PLAIN, and CRAM-MD5 responses, before anything else can
        // break one up.
        $error = preg_replace_callback('/(?<![A-Za-z0-9+\/])[A-Za-z0-9+\/]{2,}={0,2}(?![A-Za-z0-9+\/=])/', function ($match) use ($username, $password) {

            $word = rtrim($match[0], '=');
            $decoded = base64_decode($word . str_repeat('=', (4 - strlen($word) % 4) % 4), true);
            if ($decoded === false || $decoded === '') return $match[0];

            $hide = strpos($decoded, "\0") !== false
                || ($username !== '' && stripos($decoded, $username) !== false)
                || $this->hasPasswordPiece($decoded, $password);

            return $hide ? '[hidden]' : $match[0];

        }, $error);

        foreach (array($password, $username) as $value) {

            if ($value !== '') $error = str_ireplace($value, '[hidden]', $error);

        }

        foreach ($this->getPasswordPieces($password) as $piece) $error = str_ireplace($piece, '[hidden]', $error);

        $error = str_replace(array('<', '>'), array('(', ')'), $error);

        if ($error === '') return _('No reason given');

        // Keep the log entry a sensible size without cutting a character in half (the byte cut is only for text that
        // isn't valid UTF-8 to begin with).
        return preg_match('/^.{0,1000}/su', $error, $match) ? $match[0] : substr($error, 0, 1000);
    }

    // The pieces of a password worth hiding, longest first: every piece at least six characters long, or the whole
    // password if it's shorter than that.
    protected function getPasswordPieces($password)
    {
        $length = strlen((string) $password);
        $pieces = array();

        for ($size = $length; $size >= min(6, $length) && $size > 0; $size--) {

            for ($start = 0; $start + $size <= $length; $start++) $pieces[] = substr($password, $start, $size);

        }

        return array_values(array_unique($pieces));
    }

    // Whether some text holds a piece of the password worth hiding. Checking the shortest pieces is enough, since any
    // longer piece contains one of them.
    protected function hasPasswordPiece($text, $password)
    {
        $password = (string) $password;
        $size = min(6, strlen($password));

        for ($start = 0; $size > 0 && $start + $size <= strlen($password); $start++) {

            if (stripos($text, substr($password, $start, $size)) !== false) return true;

        }

        return false;
    }

    public function getSettings()
    {
        $server = '';
        $protocol = '';
        $port = '';
        $email_address = '';
        $username = '';
        $password = '';

        $pdo = $this->deeb->cnxx;

        $stmt = $pdo->prepare("
            SELECT id, smtp_server, smtp_protocol, smtp_port, smtp_email_address, smtp_username, smtp_password
            FROM settings");
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to retrieve SMTP settings';
            $this->log->critical($log_message);

        } else {

            $server = $result->smtp_server;
            $protocol = $result->smtp_protocol;
            $port = $result->smtp_port;
            $email_address = $result->smtp_email_address;
            $username = $result->smtp_username;
            // Opened only when SMTP authentication is on (a username set, the same test send() makes), so a password
            // saved for a server that doesn't need one never matters (see SecretBox)
            if ((string) $username !== '') {
                $opened = SecretBox::open((string) $result->smtp_password, SecretBox::context('settings', 'smtp_password', (int) $result->id));
                $this->password_unreadable = $opened->isUnreadable();
                $password = $opened->value;
            }

        }
        return array($server, $protocol, $port, $email_address, $username, $password);
    }

} //@formatter:on
