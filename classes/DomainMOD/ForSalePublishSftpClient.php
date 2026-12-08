<?php
/**
 * /classes/DomainMOD/ForSalePublishSftpClient.php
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
//@formatter:off
namespace DomainMOD;

use phpseclib3\Net\SFTP;

/*
 * phpseclib's SFTP client held to For Sale publishing's deadline (see ForSalePublishSftp). phpseclib waits up to its
 * timeout for each reply on its own, so a server that answers slowly, one reply at a time, could keep a run going long
 * past its budget. Every wait for the server's next packet here is cut to the time left before $deadline, and once it
 * has passed, the run stops with a timeout.
 */
class ForSalePublishSftpClient extends SFTP
{
    // The run's deadline (an absolute time, as microtime(true) gives), or null for none
    public $deadline = null;

    // The attributes the server's own LSTAT reply gave in the last lstat(), or null when it gave none (an error)
    public $lstat_reply = null;

    // Attributes parsed while lstat() runs, or null outside it
    private $parsed = null;

    /*
     * phpseclib's lstat() asks STAT too when LSTAT's reply names no type, and then returns STAT's answer, so what it
     * returns can't say whether the path itself is a link. The LSTAT reply is kept (it's the first attributes parsed,
     * since a REALPATH reply's attributes aren't), so the caller can tell.
     */
    public function lstat($filename)
    {
        $this->lstat_reply = null;
        $this->parsed = array();
        try {
            return parent::lstat($filename);
        } finally {
            $this->lstat_reply = $this->parsed ? $this->parsed[0] : null;
            $this->parsed = null;
        }
    }

    protected function parseAttributes(&$response)
    {
        $attributes = parent::parseAttributes($response);
        if (is_array($this->parsed)) $this->parsed[] = $attributes;
        return $attributes;
    }

    protected function get_channel_packet($client_channel, $skip_extended = false)
    {
        $this->holdToDeadline();
        return parent::get_channel_packet($client_channel, $skip_extended);
    }

    // Cuts the wait for the next packet to the time left, or stops with a timeout once the deadline has passed
    protected function holdToDeadline()
    {
        if ($this->deadline === null) return;
        $left = (float) $this->deadline - microtime(true);
        if ($left <= 0) {
            $this->is_timeout = true;
            throw new ForSalePublishException('timeout');
        }
        if ($this->curTimeout === false || $this->curTimeout > $left) $this->curTimeout = $left;
    }

} //@formatter:on
