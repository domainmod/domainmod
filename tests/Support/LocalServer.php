<?php
/**
 * /tests/Support/LocalServer.php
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
namespace DomainMOD\Tests\Support;

/*
 * A small server on 127.0.0.1 for the outbound request tests, run as a separate process so a test can connect to it
 * (nothing leaves the machine). Modes: 'http' answers every request with $options['status'] (200 by default), a
 * Location header when $options['location'] is set, and the body 'pinned-ok' (held back for $options['stall'] seconds
 * after the headers when that's set), after an interim 103 block when $options['interim'] is set, and with
 * $options['padding'] bytes of extra header lines. 'smtp' speaks just enough SMTP to take
 * one message, with $options['tls'] set to 'starttls' (offered after EHLO) or 'smtps' (TLS from the start), using the
 * certificate and key in $options['cert']. When $options['inject'] is set, its value is sent in the same write as the
 * reply to STARTTLS, before TLS starts. Each request's head (HTTP) or each command (SMTP) is written to log(), so a
 * test can see what arrived, and 'delivered' once a message is taken.
 */
class LocalServer
{
    public $port = 0;
    protected $process = null;
    protected $log_file = '';

    public static function start($mode, array $options = array())
    {
        $server = new self();
        $server->log_file = tempnam(sys_get_temp_dir(), 'domainmod-local-server-');
        $options['mode'] = $mode;
        $options['log'] = $server->log_file;
        $code = 'require ' . var_export(__FILE__, true) . '; \DomainMOD\Tests\Support\LocalServer::serve(json_decode($argv[1], true));';
        $server->process = proc_open(array(PHP_BINARY, '-r', $code, json_encode($options)),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        if (!is_resource($server->process)) throw new \RuntimeException("Couldn't start a local server");

        $read = array($pipes[1]);
        $write = $except = null;
        $address = stream_select($read, $write, $except, 10) > 0 ? trim((string) fgets($pipes[1])) : '';
        $server->port = (int) substr(strrchr($address, ':'), 1);
        if ($server->port === 0) throw new \RuntimeException("The local server didn't start");
        return $server;
    }

    // What arrived, as written by the server
    public function log()
    {
        return (string) @file_get_contents($this->log_file);
    }

    public function stop()
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        @unlink($this->log_file);
    }

    // The server process itself
    public static function serve(array $options)
    {
        $context = array();
        if (!empty($options['cert'])) $context = array('ssl' => array('local_cert' => $options['cert'], 'verify_peer' => false));
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create($context));
        if ($server === false) exit(2);
        fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
        fflush(STDOUT);
        $log = function ($line) use ($options) {
            file_put_contents($options['log'], $line . "\n", FILE_APPEND);
        };

        while (true) {
            $connection = @stream_socket_accept($server, 30);
            if ($connection === false) continue;
            stream_set_timeout($connection, 10);
            if ($options['mode'] === 'http') {
                $head = '';
                while (strpos($head, "\r\n\r\n") === false && !feof($connection)) {
                    $chunk = fread($connection, 4096);
                    if ($chunk === false || $chunk === '') break;
                    $head .= $chunk;
                }
                $log($head);
                $status = (int) ($options['status'] ?? 200);
                // $options['interim'] sends an interim 103 block with that Location first, and $options['padding'] adds
                // that many bytes of extra header lines to the final block
                $interim = !empty($options['interim']) ? "HTTP/1.1 103 Early Hints\r\nLocation: " . $options['interim'] . "\r\n\r\n" : '';
                $headers = $interim . "HTTP/1.1 " . $status . " Status\r\nContent-Length: 9\r\nConnection: close\r\n";
                for ($padded = 0; $padded < (int) ($options['padding'] ?? 0); $padded += 1012) {
                    $headers .= 'X-Padding: ' . str_repeat('p', 998) . "\r\n";
                }
                if (!empty($options['location'])) $headers .= 'Location: ' . $options['location'] . "\r\n";
                // $options['stall'] holds the body back for that many seconds after the complete headers
                if (!empty($options['stall'])) {
                    fwrite($connection, $headers . "\r\n");
                    fflush($connection);
                    sleep((int) $options['stall']);
                    $headers = '';
                } else {
                    $headers .= "\r\n";
                }
                // $options['short_body'] closes the connection before the body the headers announced
                @fwrite($connection, $headers . (!empty($options['short_body']) ? '' : 'pinned-ok'));
                fclose($connection);
                continue;
            }

            // SMTP
            $tls = $options['tls'] ?? '';
            if ($tls === 'smtps' && !@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                $log('tls failed');
                fclose($connection);
                continue;
            }
            fwrite($connection, "220 local ESMTP\r\n");
            while (($line = fgets($connection)) !== false) {
                $command = strtoupper(substr(trim($line), 0, 4));
                $log(trim($line));
                if ($command === 'EHLO' || $command === 'HELO') {
                    fwrite($connection, $tls === 'starttls' ? "250-local\r\n250 STARTTLS\r\n" : "250 local\r\n");
                } elseif ($command === 'STAR') {
                    // $options['inject'] is sent straight after the reply, in the same write, before TLS starts
                    fwrite($connection, "220 Go ahead\r\n" . ($options['inject'] ?? ''));
                    if (!@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                        $log('tls failed');
                        break;
                    }
                    $tls = 'done';
                } elseif ($command === 'DATA') {
                    fwrite($connection, "354 Go ahead\r\n");
                    while (($data = fgets($connection)) !== false && rtrim($data, "\r\n") !== '.') {
                    }
                    $log('delivered');
                    fwrite($connection, "250 Taken\r\n");
                } elseif ($command === 'QUIT') {
                    fwrite($connection, "221 Bye\r\n");
                    break;
                } else {
                    fwrite($connection, "250 OK\r\n");
                }
            }
            fclose($connection);
        }
    }

} //@formatter:on
