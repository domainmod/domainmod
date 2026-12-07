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

    protected function get_lines()
    {
        if ($this->deadline !== null) {
            $left = $this->deadline - microtime(true);
            if ($left <= 0) return '';
            $this->Timeout = max(1, (int) ceil($left));
            $this->Timelimit = $this->Timeout;
        }
        return parent::get_lines();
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

    // Nothing is written once the deadline has passed (such as a message body after a late reply to DATA)
    public function client_send($data, $command = '')
    {
        if ($this->deadline !== null && microtime(true) >= $this->deadline) return false;
        return parent::client_send($data, $command);
    }

} //@formatter:on
