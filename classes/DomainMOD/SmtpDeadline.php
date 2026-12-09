<?php
/**
 * /classes/DomainMOD/SmtpDeadline.php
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

use PHPMailer\PHPMailer\SMTP;

/*
 * PHPMailer's SMTP connection with one deadline for a whole send (a notification's, see Smtp::send()): every wait for a
 * server's reply gets only the seconds left before $deadline, where PHPMailer gives each reply its own full limit, and
 * once the deadline has passed nothing more is written or read, so the send fails without the message going after it.
 */
class SmtpDeadline extends SMTP
{
    // The send's deadline (microtime(true)), or null for PHPMailer's own limits
    public $deadline = null;
    // Whether the current connection was closed for a reply far too long (see get_lines()), which PHPMailer would
    // otherwise count as connected when it comes in the greeting
    public $cut_off = false;

    public function connect($host, $port = null, $timeout = 30, $options = array())
    {
        $this->cut_off = false;
        return parent::connect($host, $port, $timeout, $options);
    }

    // The most a reply can be, in bytes: real ones are a few lines of at most 512 bytes each (RFC 5321)
    const MAX_REPLY_SIZE = 65536;

    /*
     * A reply, read line by line without blocking, so no read can run past the deadline (a blocking read waits its whole
     * timeout for each piece of a line, so a server sending a byte at a time could hold it far longer). PHPMailer's own
     * loop gives every line of a multiline reply the whole limit it starts with, so one that stalls partway could wait a
     * full limit past the deadline. A reply the deadline or a closed connection cuts short gives nothing, so a partial
     * line such as "250 " never reads as a success.
     */
    protected function get_lines()
    {
        if ($this->deadline === null) return parent::get_lines();
        $left = $this->deadline - microtime(true);
        if ($left <= 0) return '';
        $this->Timeout = max(1, (int) ceil($left));
        $this->Timelimit = $this->Timeout;
        if (!is_resource($this->smtp_conn)) return '';

        stream_set_blocking($this->smtp_conn, false);
        try {
            $data = '';
            // The line read so far, since a line can arrive in pieces, and fgets() stops at MAX_REPLY_LENGTH
            $current = '';
            while (true) {
                $left = $this->deadline - microtime(true);
                if ($left <= 0) return '';
                $line = @fgets($this->smtp_conn, self::MAX_REPLY_LENGTH);
                if ($line === false || $line === '') {
                    // The connection closed before the reply's last line
                    if (feof($this->smtp_conn)) return '';
                    // Nothing to read yet: wait for more, only until the deadline
                    $read = array($this->smtp_conn);
                    $write = null;
                    $except = null;
                    error_clear_last();
                    $ready = @stream_select($read, $write, $except, (int) floor($left), (int) (($left - floor($left)) * 1000000));
                    // An interrupted wait (a signal) is tried again, as PHPMailer does: by the message, or by its error
                    // number, since the message is translated on a server in another language
                    if ($ready === false) {
                        $message = (string) (error_get_last()['message'] ?? '');
                        if (stripos($message, 'interrupted system call') !== false
                            || (defined('SOCKET_EINTR') && stripos($message, 'stream_select(): Unable to select [' . SOCKET_EINTR . ']') !== false)) continue;
                    }
                    if (!$ready) return '';
                    continue;
                }
                // A reply read after the deadline (the process may have waited for the processor) is too late
                if (microtime(true) >= $this->deadline) return '';
                $this->edebug('SMTP INBOUND: "' . trim($line) . '"', self::DEBUG_LOWLEVEL);
                $data .= $line;
                $current .= $line;
                // A reply far longer than any real one (a relay gone wrong) is no reply, before it can use up the memory,
                // and the connection is closed, so the rest of it is never read as the next command's reply
                if (strlen($data) > self::MAX_REPLY_SIZE) {
                    $this->cut_off = true;
                    $this->close();
                    return '';
                }
                // A piece of a line waits for the rest
                if (substr($line, -1) !== "\n") continue;
                // The reply's last line has a space (or nothing) after its code, checked on the whole line
                $complete = $current;
                $current = '';
                if (!isset($complete[3]) || $complete[3] === ' ' || $complete[3] === "\r" || $complete[3] === "\n") return $data;
            }
        } finally {
            // Blocking again, for PHPMailer's writes, with only the time left before the deadline (at least a millisecond,
            // since a zero timeout means none), so a relay that stops reading can't hold a write past it
            if (is_resource($this->smtp_conn)) {
                stream_set_blocking($this->smtp_conn, true);
                $left = max(0.001, $this->deadline - microtime(true));
                stream_set_timeout($this->smtp_conn, (int) floor($left), (int) (($left - floor($left)) * 1000000));
            }
        }
    }

    /*
     * PHPMailer's STARTTLS, with the TLS handshake run without blocking until the deadline (PHP's blocking handshake
     * waits for the connection's own timeout, however much of the send's time is left): the same command and crypto
     * methods, and false when the handshake fails or the deadline passes first
     */
    public function startTLS()
    {
        if ($this->deadline === null) return parent::startTLS();
        if (!$this->sendCommand('STARTTLS', 'STARTTLS', 220)) return false;
        // Bytes already read in with the reply to STARTTLS were sent before encryption started, so the connection is
        // closed instead of reading them later as if they came through TLS (the check PHPMailer's own startTLS() has
        // made since 7.4.0)
        $info = stream_get_meta_data($this->smtp_conn);
        if ($info['unread_bytes'] > 0) {
            $this->setError('STARTTLS command failed', 'Unexpected data received before TLS negotiation');
            $this->edebug('SMTP ERROR: ' . $this->error['error'] . ': ' . $this->error['detail'], self::DEBUG_CLIENT);
            $this->close();
            return false;
        }
        $crypto_method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
            $crypto_method |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            $crypto_method |= STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT;
        }
        set_error_handler(function () {
            call_user_func_array(array($this, 'errorHandler'), func_get_args());
        });
        $crypto_ok = false;
        try {
            stream_set_blocking($this->smtp_conn, false);
            while (true) {
                // Nothing more once the deadline has passed (a 220 can arrive just after it)
                if (microtime(true) >= $this->deadline) {
                    $crypto_ok = false;
                    break;
                }
                $crypto_ok = stream_socket_enable_crypto($this->smtp_conn, true, $crypto_method);
                // 0 means the handshake needs more from the server
                if ($crypto_ok !== 0) break;
                $left = $this->deadline - microtime(true);
                if ($left <= 0) {
                    $crypto_ok = false;
                    break;
                }
                $read = array($this->smtp_conn);
                $write = null;
                $except = null;
                stream_select($read, $write, $except, 0, (int) min(50000, $left * 1000000));
            }
        } finally {
            if (is_resource($this->smtp_conn)) stream_set_blocking($this->smtp_conn, true);
            restore_error_handler();
        }
        return (bool) $crypto_ok;
    }

    // Nothing is written once the deadline has passed (such as a message body after a late reply to DATA), and a write
    // waits only for the time left, so a relay that stops reading, or reads slowly, can't hold it past the deadline (PHP's
    // blocking write waits once, then returns what it has sent, as checked on PHP 8.2 to 8.5)
    public function client_send($data, $command = '')
    {
        if ($this->deadline !== null) {
            $left = $this->deadline - microtime(true);
            if ($left <= 0) return false;
            if (is_resource($this->smtp_conn)) stream_set_timeout($this->smtp_conn, (int) floor($left), (int) (($left - floor($left)) * 1000000));
        }
        return parent::client_send($data, $command);
    }

} //@formatter:on
