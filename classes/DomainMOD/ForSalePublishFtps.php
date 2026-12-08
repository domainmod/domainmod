<?php
/**
 * /classes/DomainMOD/ForSalePublishFtps.php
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
 * For Sale publishing over FTPS (see ForSalePublishTransport), through PHP's cURL, since ftp_ssl_connect() doesn't
 * verify the server's certificate. Explicit FTPS (AUTH TLS, usually on port 21) or implicit (usually 990). Every
 * request is the same guarded setup, set again on one handle (curl_reset() keeps its open connection): FTP or FTPS
 * only, TLS required on the control and data connections (CURLUSESSL_ALL, so a server that won't start TLS is refused
 * before the password is sent), the certificate verified against the CA bundle HttpClient chooses, the checked
 * addresses pinned with CURLOPT_RESOLVE (and, where libcurl has it, the connected address checked against them before
 * anything is sent), no proxy, passive mode only with the server's announced address ignored
 * (CURLOPT_FTP_SKIP_PASV_IP, so the data connection goes to the same checked address), no folders ever created, and
 * every path sent whole, never by changing folder one part at a time.
 */
class ForSalePublishFtps extends ForSalePublishTransport
{
    const PREREQ_MIN_VERSION = 0x075000; // 7.80.0, the first libcurl with CURLOPT_PREREQFUNCTION

    // cURL's errors, by what they mean here
    const CONNECT_ERRORS = array(5, 6, 7);
    const TLS_ERRORS = array(35, 51, 53, 54, 58, 59, 60, 66, 77, 80, 82, 83, 90, 91);

    // Test-only hook: the name of a guard option (such as 'CURLOPT_RESOLVE') to treat as one cURL refused to set
    public static $test_refused_option = null;

    protected $implicit;
    protected $destination = null;
    protected $handle = null;
    protected $username = '';
    protected $password = '';
    // The control connection's replies during the last request (from the header callback)
    protected $replies = array();
    // Set when the connected-address check refused a request
    protected $pin_refused = false;
    // The checked address the first request connected to: every later request uses only that one, so the checks and the
    // upload always reach the same server, even if a connection has to be opened again
    protected $pinned = '';

    public function __construct($implicit = false)
    {
        $this->implicit = (bool) $implicit;
    }

    public function open(OutboundDestination $destination, $key_type, $deadline)
    {
        if (!function_exists('curl_init') || OutboundGuard::curlTooOld()) throw new ForSalePublishException('server_problem');
        $this->destination = $destination;
        $this->handle = curl_init();
    }

    public function hostKey()
    {
        return '';
    }

    // Connects, starts TLS, and signs in, without changing folder or sending anything else
    public function signIn($username, $secret, $auth, $deadline)
    {
        $this->username = (string) $username;
        $this->password = (string) $secret;
        $this->request($this->rootUrl(), $deadline, array(CURLOPT_NOBODY => true));
    }

    /*
     * What's at the path: MLST, or on a server without MLST, a long listing of the path (LIST, as ls -l shows it). Both
     * name a link as a link on most servers, but a server set to follow links reports the file a link points to, which
     * FTP gives no way to tell apart, so such a file is still read for the marker like any other. A file is missing
     * only when the folder's own listing doesn't name it (a 550 reply can also mean the account may not look at it) and
     * it can't be read either, since a server can leave a file out of its listings. A file's first bytes are then read.
     */
    public function inspect($path, $head_bytes, $deadline)
    {
        $mlst = $this->request($this->rootUrl(), $deadline, array(CURLOPT_NOBODY => true, CURLOPT_QUOTE => array('MLST ' . $path)), array(21));
        $code = $this->lastReplyCode();
        if ($mlst['errno'] === 0) {
            $state = self::mlstState($this->replies);
            if ($state === null) throw new ForSalePublishException('check_failed');
        } elseif ($code === 550) {
            $state = self::MISSING;
        } elseif (in_array($code, array(500, 501, 502, 504), true)) {
            $state = $this->listState($path, $deadline);
        } else {
            throw new ForSalePublishException('check_failed');
        }

        if ($state === self::MISSING) {
            $folder = ForSalePublish::folderOf($path);
            $listed = $this->folderLists($folder, basename($path), $deadline);
            if ($listed === null) {
                // A folder that isn't there stops the run here, so a folder that comes back before a later check can
                // never make an unread file look missing
                if (!$this->folderExists($folder, $deadline)) throw new ForSalePublishException('folder_missing');
                throw new ForSalePublishException('check_failed');
            }
            if ($listed) throw new ForSalePublishException('check_failed');
            // A server can also leave a file out of its listings (vsftpd's hide_file, for one), so a file that can still
            // be read is checked like any other
            $head = $this->head($path, $head_bytes, $deadline);
            if ($head === null) return array('state' => self::MISSING, 'head' => '');
            return array('state' => self::FILE, 'head' => $head);
        }
        if ($state !== self::FILE) return array('state' => $state, 'head' => '');

        $head = $this->head($path, $head_bytes, $deadline);
        if ($head === null) throw new ForSalePublishException('check_failed');
        return array('state' => self::FILE, 'head' => $head);
    }

    /*
     * A file's first bytes, the download stopped once there are enough (cURL's error 23, which is expected here), or
     * null when the server says it can't be read (550, cURL's error 78). It's RETR alone: cURL's SIZE beforehand is
     * skipped (CURLOPT_IGNORE_CONTENT_LENGTH), since a server that refuses SIZE but allows RETR would otherwise look
     * like one without the file.
     */
    protected function head($path, $head_bytes, $deadline)
    {
        $head = '';
        $read = $this->request($this->url($path), $deadline, array(CURLOPT_IGNORE_CONTENT_LENGTH => true,
            CURLOPT_WRITEFUNCTION => function ($curl, $data) use (&$head, $head_bytes) {
                $head .= $data;
                return strlen($head) >= (int) $head_bytes ? 0 : strlen($data);
            }), array(23, 78));
        return $read['errno'] === 78 ? null : substr($head, 0, (int) $head_bytes);
    }

    /*
     * What a long listing of the path says is there (for a server without MLST): nothing listed is missing, one entry
     * with the path's own name is a file, a folder, or a link by its first character, several entries are a folder's
     * contents, and anything else (a listing in another format, or one entry with another name) can't be read, so
     * the run stops
     */
    protected function listState($path, $deadline)
    {
        // At most two lines are kept: a third means it's a folder's contents, and the listing stops there
        $lines = array();
        $enough = false;
        $keep = function ($line) use (&$lines, &$enough) {
            if (trim($line) === '' || strpos($line, 'total ') === 0) return true;
            $lines[] = $line;
            $enough = count($lines) >= 2;
            return !$enough;
        };
        $rest = '';
        $list = $this->request($this->rootUrl(), $deadline, array(CURLOPT_CUSTOMREQUEST => 'LIST ' . $path,
            CURLOPT_WRITEFUNCTION => self::lineReader($keep, $rest)), array(19, 23, 78));
        if ($list['errno'] === 0 && $rest !== '') $keep(rtrim($rest, "\r"));
        // Error 23 is only the stop after two lines: any other stop (such as a line too long to read) is a listing that
        // couldn't be read
        if ($list['errno'] === 23 && !$enough) throw new ForSalePublishException('check_failed');
        if ($list['errno'] !== 0 && $list['errno'] !== 23) {
            if (in_array($this->lastReplyCode(), array(450, 550), true)) return self::MISSING;
            throw new ForSalePublishException('check_failed');
        }
        if (!$lines) return self::MISSING;
        if (count($lines) > 1) return self::FOLDER;
        $state = self::listedState($lines[0], basename($path));
        if ($state === null) throw new ForSalePublishException('check_failed');
        return $state;
    }

    /*
     * A cURL write callback that hands each whole line of a listing to $line (without its line ending), keeping only
     * the line in progress in $partial (a last line with no line ending is left there for the caller), so a huge listing
     * never sits in memory. $line returns false to stop the transfer (cURL's error 23). A line over 64 KB stops it too.
     */
    protected static function lineReader(callable $line, &$partial)
    {
        $partial = '';
        return function ($curl, $data) use (&$partial, $line) {
            $partial .= $data;
            while (($at = strpos($partial, "\n")) !== false) {
                $whole = rtrim(substr($partial, 0, $at), "\r");
                $partial = (string) substr($partial, $at + 1);
                if (strlen($whole) > 65536 || !call_user_func($line, $whole)) return 0;
            }
            return strlen($partial) > 65536 ? 0 : strlen($data);
        };
    }

    /*
     * One ls -l line's state, when it names $name (a link's line ends in "name -> target"), or null. The line is LIST's
     * answer for the path itself, so a server that pads its columns (more spaces or tabs before the name, such as
     * "22:19  domains.html") still names it. A name that starts with a space or a tab is matched only exactly, never by
     * trimming.
     */
    public static function listedState($line, $name)
    {
        $listed = self::listedName($line);
        if ($listed !== $name && ($listed === null || ltrim($listed, " \t") !== $name || ltrim($name, " \t") !== $name)) return null;
        return array('-' => self::FILE, 'd' => self::FOLDER, 'l' => self::LINK)[substr(ltrim($line), 0, 1)] ?? null;
    }

    // The name an ls -l line lists (without a link's " -> target"), or null for a line in another format
    public static function listedName($line)
    {
        if (!preg_match('/^([-dl])[rwxsStTl-]{9}[.+@]?\s+\S+\s+\S+\s+\S+\s+\d+\s+\S+\s+\S+\s+\S+\s(.+)$/', rtrim($line), $matches)) return null;
        $listed = $matches[2];
        if ($matches[1] === 'l') $listed = explode(' -> ', $listed, 2)[0];
        return basename($listed);
    }

    /*
     * Whether a folder's listing (LIST) names $name, or null when the folder can't be listed. Only a listing the server
     * sent counts: a refusal can also mean the account may not list the folder, so it's never taken as an empty folder.
     * A name is matched as a listing's last field (ls -l's form, or a link's "name -> target").
     */
    protected function folderLists($folder, $name, $deadline)
    {
        $pattern = '/(^|\s)' . preg_quote($name, '/') . '( -> .*)?$/';
        $found = false;
        $check = function ($line) use ($name, $pattern, &$found) {
            // An ls -l line's whole name, or any line ending in the name after a space (servers space their listings
            // differently, so this can only make the check refuse more, such as for "old domains.html", never less)
            if (self::listedName($line) === $name || preg_match($pattern, rtrim($line))) $found = true;
            return !$found;
        };
        $rest = '';
        $list = $this->request($this->url($folder, true), $deadline, array(CURLOPT_FTP_FILEMETHOD => CURLFTPMETHOD_SINGLECWD,
            CURLOPT_WRITEFUNCTION => self::lineReader($check, $rest)), array(9, 19, 23, 78));
        if ($list['errno'] === 0 && $rest !== '') $check(rtrim($rest, "\r"));
        if ($found) return true;
        if ($list['errno'] !== 0) return null;
        return false;
    }

    public function folderExists($folder, $deadline)
    {
        // One CWD to the whole path (error 9 when the server refuses it)
        $result = $this->request($this->url($folder, true), $deadline, array(CURLOPT_NOBODY => true,
            CURLOPT_FTP_FILEMETHOD => CURLFTPMETHOD_SINGLECWD), array(9));
        return $result['errno'] === 0;
    }

    public function upload($path, $content, $deadline)
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) throw new ForSalePublishException('upload_failed');
        try {
            // The page is staged whole before anything is sent, so a local write that fails can't truncate the remote file
            if (fwrite($stream, (string) $content) !== strlen((string) $content) || !rewind($stream)) {
                throw new ForSalePublishException('upload_failed');
            }
            $result = $this->request($this->url($path), $deadline, array(CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream,
                CURLOPT_INFILESIZE => strlen((string) $content)), array(25));
        } finally {
            fclose($stream);
        }
        if ($result['errno'] === 25) throw new ForSalePublishException('write_refused');
    }

    // No curl_close(): it has done nothing since PHP 8.0 and is deprecated in 8.5 (the connection closes with the handle)
    public function close()
    {
        $this->handle = null;
        $this->password = '';
    }

    /*
     * What an MLST reply says is at the path, from its facts line (" type=file;size=...; /path"), or null when there's no
     * facts line: a file, a folder (dir, cdir, or pdir), a link (a type naming one, such as OS.unix=symlink), or other
     */
    public static function mlstState(array $replies)
    {
        foreach ($replies as $line) {
            if (!preg_match('/^ (\S*)/', $line, $matches)) continue;
            foreach (explode(';', $matches[1]) as $fact) {
                $pair = explode('=', $fact, 2);
                if (count($pair) !== 2 || strtolower($pair[0]) !== 'type') continue;
                $type = strtolower($pair[1]);
                if ($type === 'file') return self::FILE;
                if (in_array($type, array('dir', 'cdir', 'pdir'), true)) return self::FOLDER;
                if (strpos($type, 'link') !== false) return self::LINK;
                return self::OTHER;
            }
        }
        return null;
    }

    // The URL of the starting folder
    protected function rootUrl()
    {
        return ($this->implicit ? 'ftps' : 'ftp') . '://' . $this->destination->urlHost() . ':' . (int) $this->destination->port . '/';
    }

    /*
     * The URL of an absolute path: %2F keeps it absolute (cURL sends the path after the host's slash), and each part is
     * percent-encoded, so a space, # or ? in a name stays part of it
     */
    protected function url($path, $folder = false)
    {
        $parts = array_map('rawurlencode', explode('/', trim((string) $path, '/')));
        $encoded = implode('/', $parts);
        // (a folder's URL always ends in /, the top folder's too, so every libcurl reads its last part as a folder)
        return $this->rootUrl() . '%2F' . $encoded . ($folder ? '/' : '');
    }

    // The last reply code from the control connection in the last request, or 0
    protected function lastReplyCode()
    {
        for ($i = count($this->replies) - 1; $i >= 0; $i--) {
            if (preg_match('/^([0-9]{3}) /', $this->replies[$i], $matches)) return (int) $matches[1];
        }
        return 0;
    }

    /*
     * One request on the guarded handle: array('errno', 'body'). An error in $handled is returned for the caller to
     * read, and any other is thrown as its reason.
     */
    protected function request($url, $deadline, array $options, array $handled = array())
    {
        if ($this->handle === null) throw new ForSalePublishException('ftp');
        $handle = $this->handle;
        curl_reset($handle);
        $this->replies = array();
        $this->pin_refused = false;
        $this->guard($handle);

        $replies = &$this->replies;
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, function ($curl, $line) use (&$replies) {
            if (count($replies) < 200) $replies[] = rtrim($line, "\r\n");
            return strlen($line);
        });
        curl_setopt($handle, CURLOPT_URL, $url);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_USERNAME, $this->username);
        curl_setopt($handle, CURLOPT_PASSWORD, $this->password);
        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, self::secondsLeft($deadline, ForSalePublish::CONNECT_LIMIT));
        curl_setopt($handle, CURLOPT_TIMEOUT, self::secondsLeft($deadline, ForSalePublish::BUDGET));
        if (!isset($options[CURLOPT_FTP_FILEMETHOD])) $options[CURLOPT_FTP_FILEMETHOD] = CURLFTPMETHOD_NOCWD;
        foreach ($options as $option => $value) {
            if (!curl_setopt($handle, $option, $value)) throw new ForSalePublishException('ftp');
        }

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        if ($this->pin_refused) throw new ForSalePublishException('server_problem');
        if ($this->pinned === '') {
            $connected = (string) curl_getinfo($handle, CURLINFO_PRIMARY_IP);
            if ($connected !== '' && $this->destination->holds($connected)) $this->pinned = $connected;
        }
        if ($errno === 0 || in_array($errno, $handled, true)) return array('errno' => $errno, 'body' => is_string($body) ? $body : '');

        if ($errno === 28) throw new ForSalePublishException('timeout');
        if (in_array($errno, self::CONNECT_ERRORS, true)) throw new ForSalePublishException('connect');
        if (in_array($errno, self::TLS_ERRORS, true)) throw new ForSalePublishException('tls');
        if ($errno === 64) throw new ForSalePublishException('no_tls');
        if ($errno === 67) throw new ForSalePublishException('sign_in');
        if (!empty($options[CURLOPT_UPLOAD])) throw new ForSalePublishException('upload_failed');
        throw new ForSalePublishException('ftp');
    }

    /*
     * The guard options, set again for each request: a request never goes out half guarded, so an option cURL won't set
     * is a problem on this server (recorded for System Information)
     */
    protected function guard($handle)
    {
        $destination = $this->destination;
        $options = array(
            'CURLOPT_PROTOCOLS' => defined('CURLOPT_PROTOCOLS_STR') ? array(CURLOPT_PROTOCOLS_STR, $this->implicit ? 'ftps' : 'ftp')
                : array(CURLOPT_PROTOCOLS, $this->implicit ? CURLPROTO_FTPS : CURLPROTO_FTP),
            'CURLOPT_USE_SSL' => array(CURLOPT_USE_SSL, CURLUSESSL_ALL),
            'CURLOPT_SSL_VERIFYPEER' => array(CURLOPT_SSL_VERIFYPEER, true),
            'CURLOPT_SSL_VERIFYHOST' => array(CURLOPT_SSL_VERIFYHOST, 2),
            'CURLOPT_PROXY' => array(CURLOPT_PROXY, ''),
            'CURLOPT_NOPROXY' => array(CURLOPT_NOPROXY, '*'),
            'CURLOPT_FTP_SKIP_PASV_IP' => array(CURLOPT_FTP_SKIP_PASV_IP, true),
            'CURLOPT_FTP_CREATE_MISSING_DIRS' => array(CURLOPT_FTP_CREATE_MISSING_DIRS, 0),
            'CURLOPT_FOLLOWLOCATION' => array(CURLOPT_FOLLOWLOCATION, false));
        if (!$destination->literal) {
            $pin = $destination->pinFor();
            if ($this->pinned !== '') {
                // Only the address the first request connected to, for each spelling of the name (see pinFor())
                $address = strpos($this->pinned, ':') !== false ? '[' . $this->pinned . ']' : $this->pinned;
                $names = array($destination->host);
                if (substr($destination->host, -1) === '.') $names[] = substr($destination->host, 0, -1);
                $pin = array();
                foreach ($names as $name) $pin[] = $name . ':' . (int) $destination->port . ':' . $address;
            }
            $options['CURLOPT_RESOLVE'] = array(CURLOPT_RESOLVE, $pin);
        }
        foreach (HttpClient::caOptions() as $name => $path) {
            if ($name === 'cafile') $options['CURLOPT_CAINFO'] = array(CURLOPT_CAINFO, $path);
            if ($name === 'capath') $options['CURLOPT_CAPATH'] = array(CURLOPT_CAPATH, $path);
        }

        foreach ($options as $name => $option) {
            if (self::$test_refused_option === $name || !curl_setopt($handle, $option[0], $option[1])) {
                OutboundGuard::recordLocalFailure('option', $name);
                throw new ForSalePublishException('server_problem');
            }
        }

        if (defined('CURLOPT_PREREQFUNCTION') && (int) (curl_version()['version_number'] ?? 0) >= self::PREREQ_MIN_VERSION) {
            $refused = &$this->pin_refused;
            $pinned = $this->pinned;
            $set = curl_setopt($handle, CURLOPT_PREREQFUNCTION, function ($curl, $primary_ip) use ($destination, &$refused, $pinned) {
                if ($destination->holds((string) $primary_ip)
                    && ($pinned === '' || OutboundGuard::pack((string) $primary_ip) === OutboundGuard::pack($pinned))) return CURL_PREREQFUNC_OK;
                $refused = true;
                OutboundGuard::recordLocalFailure('pin_mismatch');
                return CURL_PREREQFUNC_ABORT;
            });
            if (!$set) {
                OutboundGuard::recordLocalFailure('option', 'CURLOPT_PREREQFUNCTION');
                throw new ForSalePublishException('server_problem');
            }
        }
    }

} //@formatter:on
