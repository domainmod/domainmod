<?php
/**
 * /classes/DomainMOD/ForSalePublishTransport.php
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
 * One For Sale publishing connection (see ForSalePublish), over SFTP (ForSalePublishSftp) or FTPS (ForSalePublishFtps).
 * It only ever connects to the addresses OutboundGuard checked, and it can only look at one path, check one folder,
 * and write one file: there's no way to list, create, rename, or delete anything. Every method finishes by $deadline
 * (an absolute time, as microtime(true) gives) or throws ForSalePublishException with the reason, as does anything
 * else that goes wrong, so a caller never sees a server's own error text.
 */
abstract class ForSalePublishTransport
{
    // What inspect() finds at a path
    const MISSING = 'missing';
    const FILE = 'file';
    const FOLDER = 'folder';
    const LINK = 'link';
    const OTHER = 'other';

    /*
     * Opens the connection to the checked destination. For SFTP that includes the key exchange, so hostKey() can be read
     * before anything is sent that identifies the account. $key_type is the confirmed host key's type, or '' for none.
     */
    abstract public function open(OutboundDestination $destination, $key_type, $deadline);

    // The server's host key as "type SHA256:fingerprint" (SFTP), or '' for a protocol that has none (FTPS)
    abstract public function hostKey();

    // Signs in with the username and the password, or the private key ($auth 'key', SFTP only)
    abstract public function signIn($username, $secret, $auth, $deadline);

    /*
     * What's at $path, without following a link where the protocol allows: array('state' => one of the constants above,
     * 'head' => the first HEAD bytes of a regular file, '' otherwise)
     */
    abstract public function inspect($path, $head_bytes, $deadline);

    // Whether $folder exists and is a folder (a link to a folder counts, since sites often keep public_html as one)
    abstract public function folderExists($folder, $deadline);

    // Writes $content to $path, replacing it in place
    abstract public function upload($path, $content, $deadline);

    // Closes the connection, never throwing
    abstract public function close();

    // The whole seconds left before $deadline, at most $cap, or a timeout when there's less than $minimum
    protected static function secondsLeft($deadline, $cap, $minimum = 1)
    {
        $left = (float) $deadline - microtime(true);
        if ($left < $minimum) throw new ForSalePublishException('timeout');
        return max(1, (int) floor(min((float) $cap, $left)));
    }

} //@formatter:on
