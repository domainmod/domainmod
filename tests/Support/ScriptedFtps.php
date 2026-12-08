<?php
/**
 * /tests/Support/ScriptedFtps.php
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
use DomainMOD\ForSalePublishFtps;

/*
 * For Sale publishing's FTPS connection with its requests scripted (see ForSalePublishTest), so inspect()'s decisions
 * can be checked without a server. Each request is answered by its kind: 'mlst' (MLST, as a quote command), 'list'
 * (LIST of the path), 'folder' (the folder's own listing), 'head' (reading the file's first bytes), and 'cwd' (the
 * folder check), each array(errno, body, the last reply line). Every request's kind is recorded in order.
 */
class ScriptedFtps extends ForSalePublishFtps
{
    public $script = array();
    public $kinds = array();

    protected function request($url, $deadline, array $options, array $handled = array())
    {
        $single = ($options[CURLOPT_FTP_FILEMETHOD] ?? null) === CURLFTPMETHOD_SINGLECWD;
        if (isset($options[CURLOPT_QUOTE])) $kind = 'mlst';
        elseif (isset($options[CURLOPT_CUSTOMREQUEST])) $kind = 'list';
        elseif ($single && !empty($options[CURLOPT_NOBODY])) $kind = 'cwd';
        elseif ($single) $kind = 'folder';
        else $kind = 'head';
        $this->kinds[] = $kind;
        list($errno, $body, $reply) = $this->script[$kind] ?? array(0, '', '');
        $this->replies = $reply === '' ? array() : explode("\n", $reply);
        // The body goes to the request's write callback, as cURL would send it, which can stop the transfer (error 23)
        if ($errno === 0 && $body !== '' && isset($options[CURLOPT_WRITEFUNCTION])) {
            if (call_user_func($options[CURLOPT_WRITEFUNCTION], null, $body) !== strlen($body)) $errno = 23;
        }
        if ($errno !== 0 && !in_array($errno, $handled, true)) throw new ForSalePublishException('ftp');
        return array('errno' => $errno, 'body' => $body);
    }

} //@formatter:on
