<?php
/**
 * /tests/Support/FakePublishTransport.php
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

use DomainMOD\ForSalePublishException;
use DomainMOD\ForSalePublishTransport;
use DomainMOD\OutboundDestination;

/*
 * For Sale publishing's scripted connection (see ForSalePublishTest): what's at the path, whether the folder exists, the
 * host key, and failures to give, recording each call, the publisher's log lines, the destination it was opened to, the
 * secret it was given, and every upload
 */
class FakePublishTransport extends ForSalePublishTransport
{
    public $key = 'ssh-ed25519 SHA256:lz8cTui4YZPK/faLoV551xyq+wnki47SfmlzEK4jH9U';
    public $state = ForSalePublishTransport::MISSING;
    public $head = '';
    public $folder = true;
    public $sign_in_fails = false;
    public $upload_fails = '';
    public $on_inspect = null;
    public $on_upload = null;
    // Whether opening with a key type fails, as a server that no longer has a key of that type does
    public $refuse_key_types = false;
    public $key_types = array();

    public $calls = array();
    public $logs = array();
    public $uploaded = array();
    public $destination = null;
    public $secret = null;

    public function open(OutboundDestination $destination, $key_type, $deadline)
    {
        $this->calls[] = 'open';
        $this->key_types[] = $key_type;
        if ($this->refuse_key_types && $key_type !== '') throw new ForSalePublishException('ssh');
        $this->destination = $destination;
    }

    public function hostKey()
    {
        return $this->key;
    }

    public function signIn($username, $secret, $auth, $deadline)
    {
        $this->calls[] = 'signIn';
        $this->secret = $secret;
        if ($this->sign_in_fails) throw new ForSalePublishException('sign_in');
    }

    public function inspect($path, $head_bytes, $deadline)
    {
        $this->calls[] = 'inspect';
        if ($this->on_inspect) call_user_func($this->on_inspect);
        return array('state' => $this->state, 'head' => $this->state === self::FILE ? substr($this->head, 0, $head_bytes) : '');
    }

    public function folderExists($folder, $deadline)
    {
        $this->calls[] = 'folder';
        return $this->folder;
    }

    public function upload($path, $content, $deadline)
    {
        $this->calls[] = 'upload';
        if ($this->on_upload) call_user_func($this->on_upload);
        if ($this->upload_fails !== '') throw new ForSalePublishException($this->upload_fails);
        $this->uploaded[$path] = $content;
    }

    public function close()
    {
        $this->calls[] = 'close';
    }

} //@formatter:on
