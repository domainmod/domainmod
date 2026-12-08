<?php
/**
 * /classes/DomainMOD/ForSalePublishSftp.php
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

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

/*
 * For Sale publishing over SFTP (see ForSalePublishTransport), through phpseclib, which is pure PHP, so it works
 * without the ssh2 extension. DomainMOD opens the TCP connection itself, to one of the addresses OutboundGuard checked
 * (in its order), and hands the open socket to phpseclib (ForSalePublishSftpClient, held to the run's deadline), so
 * phpseclib never looks a name up. The key exchange runs in
 * open(), so the server's host key is known, and compared by ForSalePublish, before signIn() sends anything about the
 * account. With a confirmed key, only that key's type is offered, so a server with several keys always shows the same
 * one.
 */
class ForSalePublishSftp extends ForSalePublishTransport
{
    // The host key algorithms each confirmed key type is offered with (an unknown type offers phpseclib's own list)
    const KEY_ALGORITHMS = array(
        'ssh-ed25519' => array('ssh-ed25519'),
        'ecdsa-sha2-nistp256' => array('ecdsa-sha2-nistp256'),
        'ecdsa-sha2-nistp384' => array('ecdsa-sha2-nistp384'),
        'ecdsa-sha2-nistp521' => array('ecdsa-sha2-nistp521'),
        'ssh-rsa' => array('rsa-sha2-512', 'rsa-sha2-256', 'ssh-rsa'));

    // SFTP's file types (SSH_FILEXFER_TYPE_*), as phpseclib gives them
    const TYPE_REGULAR = 1;
    const TYPE_DIRECTORY = 2;
    const TYPE_SYMLINK = 3;

    protected $sftp = null;
    protected $socket = null;
    protected $host_key = '';

    public function open(OutboundDestination $destination, $key_type, $deadline)
    {
        // A host that has switched stream_socket_client() off can't open the connection to the checked address
        if (!OutboundGuard::streamSocketsAvailable()) {
            OutboundGuard::recordLocalFailure('no_stream');
            throw new ForSalePublishException('server_problem');
        }
        $socket = null;
        foreach ($destination->addresses as $address) {
            $seconds = self::secondsLeft($deadline, ForSalePublish::CONNECT_LIMIT);
            $target = 'tcp://' . (strpos($address, ':') !== false ? '[' . $address . ']' : $address) . ':' . (int) $destination->port;
            $socket = @stream_socket_client($target, $errno, $errstr, $seconds, STREAM_CLIENT_CONNECT);
            if ($socket !== false) break;
            $socket = null;
        }
        if ($socket === null) {
            if ((float) $deadline - microtime(true) < 1) throw new ForSalePublishException('timeout');
            throw new ForSalePublishException('connect');
        }
        $this->socket = $socket;

        try {
            $this->sftp = new ForSalePublishSftpClient($socket, (int) $destination->port, $this->waitFor($deadline));
            $this->sftp->deadline = (float) $deadline;
            $this->sftp->disableStatCache();
            if (isset(self::KEY_ALGORITHMS[$key_type])) {
                $this->sftp->setPreferredAlgorithms(array('hostkey' => self::KEY_ALGORITHMS[$key_type]));
            }
            $key = $this->sftp->getServerPublicHostKey();
        } catch (ForSalePublishException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ForSalePublishException($this->timedOut() ? 'timeout' : 'ssh');
        }
        if (!is_string($key) || $key === '') throw new ForSalePublishException($this->timedOut() ? 'timeout' : 'ssh');
        $this->host_key = ForSalePublish::fingerprint($key);
        if ($this->host_key === '') throw new ForSalePublishException('ssh');
    }

    public function hostKey()
    {
        return $this->host_key;
    }

    public function signIn($username, $secret, $auth, $deadline)
    {
        $this->ready($deadline);
        if ($auth === 'key') {
            try {
                $credential = PublicKeyLoader::loadPrivateKey((string) $secret);
            } catch (\Throwable $e) {
                throw new ForSalePublishException('bad_key');
            }
        } else {
            $credential = (string) $secret;
        }
        try {
            $signed_in = $this->sftp->login((string) $username, $credential);
        } catch (\Throwable $e) {
            throw new ForSalePublishException($this->timedOut() ? 'timeout' : 'ssh');
        }
        if (!$signed_in) throw new ForSalePublishException($this->timedOut() ? 'timeout' : 'sign_in');
    }

    public function inspect($path, $head_bytes, $deadline)
    {
        $this->ready($deadline);
        try {
            $attributes = $this->sftp->lstat($path);
        } catch (\Throwable $e) {
            throw new ForSalePublishException($this->timedOut() ? 'timeout' : 'check_failed');
        }
        // What LSTAT itself answered: phpseclib's lstat() asks STAT too when LSTAT's reply names no type, and then
        // returns STAT's answer (a link's target's, or a failure when the target is missing)
        $reply = $this->sftp->lstat_reply;
        if ($attributes === false) {
            if ($this->timedOut()) throw new ForSalePublishException('timeout');
            /*
             * Something is there (LSTAT described it), and STAT failed. When LSTAT's reply says it's a link, it's a link
             * (whose target is missing or can't be read). A reply that names no type could be a link or a file whose
             * STAT the server refused, so the check couldn't be made.
             */
            if ($reply !== null) {
                if (is_array($reply) && self::stateOf($reply) === self::LINK) return array('state' => self::LINK, 'head' => '');
                throw new ForSalePublishException('check_failed');
            }
            if (strpos((string) $this->sftp->getLastSFTPError(), 'NET_SFTP_STATUS_NO_SUCH_FILE') === 0) {
                return array('state' => self::MISSING, 'head' => '');
            }
            throw new ForSalePublishException('check_failed');
        }

        $state = self::stateOf($attributes);
        if ($state !== self::FILE) return array('state' => $state, 'head' => '');
        // A file counts only when LSTAT said so itself: without a type in its reply, a link can't be told from a file
        if (!is_array($reply) || self::stateOf($reply) !== self::FILE) throw new ForSalePublishException('check_failed');

        $this->ready($deadline);
        try {
            $head = $this->sftp->get($path, false, 0, (int) $head_bytes);
        } catch (\Throwable $e) {
            throw new ForSalePublishException($this->timedOut() ? 'timeout' : 'check_failed');
        }
        if (!is_string($head)) throw new ForSalePublishException($this->timedOut() ? 'timeout' : 'check_failed');
        // A read that failed part-way can come back short (even empty), so the bytes must be all the file has, up to
        // what was asked for
        if (!isset($attributes['size']) || strlen($head) !== (int) min((int) $attributes['size'], (int) $head_bytes)) {
            throw new ForSalePublishException('check_failed');
        }
        return array('state' => self::FILE, 'head' => $head);
    }

    public function folderExists($folder, $deadline)
    {
        $this->ready($deadline);
        try {
            $attributes = $this->sftp->stat($folder);
            // A server that refuses STAT is asked with LSTAT, and a link there (such as a public_html that's one) counts
            // only when it opens as a folder
            if ($attributes === false && !$this->timedOut()) {
                $attributes = $this->sftp->lstat($folder);
                if (is_array($attributes) && self::stateOf($attributes) === self::LINK) return $this->sftp->chdir($folder) === true;
            }
        } catch (\Throwable $e) {
            throw new ForSalePublishException($this->timedOut() ? 'timeout' : 'check_failed');
        }
        if ($attributes === false && $this->timedOut()) throw new ForSalePublishException('timeout');
        return is_array($attributes) && self::stateOf($attributes) === self::FOLDER;
    }

    public function upload($path, $content, $deadline)
    {
        $this->ready($deadline);
        $errors = count($this->sftp->getSFTPErrors());
        try {
            // phpseclib's timeout is for each reply, so the whole upload is held to the time left here
            $written = $this->sftp->put($path, (string) $content, SFTP::SOURCE_STRING, -1, -1, function () use ($deadline) {
                if (microtime(true) > (float) $deadline) throw new ForSalePublishException('timeout');
            });
        } catch (ForSalePublishException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ForSalePublishException($this->timedOut() ? 'timeout' : 'upload_failed');
        }
        if (!$written) throw new ForSalePublishException($this->timedOut() ? 'timeout' : 'write_refused');
        // A WRITE the server refused is only logged when later replies are read in its place, so put() can still say it
        // worked: any error during the upload means the file isn't the page
        if (count($this->sftp->getSFTPErrors()) > $errors) throw new ForSalePublishException('upload_failed');
        // The last replies can come after the deadline, which phpseclib doesn't check: that's a timeout too, so the run
        // is never recorded as a success it took too long for (the next run uploads the page again)
        if (microtime(true) > (float) $deadline) throw new ForSalePublishException('timeout');
        // phpseclib can report a write that failed part-way as done (one of its replies taken for another's), so the
        // file's size is checked too (with LSTAT, as inspect() uses, since some servers don't allow STAT)
        $this->ready($deadline);
        try {
            $written_size = $this->sftp->lstat($path);
        } catch (\Throwable $e) {
            throw new ForSalePublishException($this->timedOut() ? 'timeout' : 'upload_failed');
        }
        if (!is_array($written_size) || !isset($written_size['size']) || (int) $written_size['size'] !== strlen((string) $content)) {
            throw new ForSalePublishException('upload_failed');
        }
    }

    public function close()
    {
        try {
            // phpseclib waits for the server while it says goodbye, so a server that stopped answering gets a second
            // at most, not another whole timeout
            if ($this->sftp !== null) {
                if (is_resource($this->socket)) stream_set_timeout($this->socket, 1);
                $this->sftp->setTimeout(1);
                $this->sftp->disconnect();
            }
        } catch (\Throwable $e) {
            // Closing never fails a run
        }
        if (is_resource($this->socket)) @fclose($this->socket);
        $this->sftp = null;
        $this->socket = null;
    }

    // A file's state from its attributes: the type SFTP gives, or the type bits of its permissions (SFTP version 3)
    public static function stateOf(array $attributes)
    {
        $type = $attributes['type'] ?? null;
        if ($type === null && isset($attributes['mode'])) {
            $type = array(0100000 => self::TYPE_REGULAR, 0040000 => self::TYPE_DIRECTORY,
                0120000 => self::TYPE_SYMLINK)[(int) $attributes['mode'] & 0170000] ?? 0;
        }
        if ((int) $type === self::TYPE_REGULAR) return self::FILE;
        if ((int) $type === self::TYPE_DIRECTORY) return self::FOLDER;
        if ((int) $type === self::TYPE_SYMLINK) return self::LINK;
        return self::OTHER;
    }

    // Sets the wait for each reply from the time left (a step needs at least a second to start)
    protected function ready($deadline)
    {
        if ($this->sftp === null) throw new ForSalePublishException('ssh');
        $this->sftp->setTimeout($this->waitFor($deadline));
    }

    /*
     * The seconds phpseclib may wait for a reply, and the socket's own read timeout, each half the time left: phpseclib
     * waits with stream_select() and then reads, and a read after a wait that ran out blocks for the socket's timeout,
     * so the two together stay within the time left
     */
    protected function waitFor($deadline)
    {
        $seconds = max(1, (int) ceil(self::secondsLeft($deadline, ForSalePublish::BUDGET) / 2));
        if (is_resource($this->socket)) stream_set_timeout($this->socket, $seconds);
        return $seconds;
    }

    protected function timedOut()
    {
        try {
            return $this->sftp !== null && $this->sftp->isTimeout();
        } catch (\Throwable $e) {
            return false;
        }
    }

} //@formatter:on
