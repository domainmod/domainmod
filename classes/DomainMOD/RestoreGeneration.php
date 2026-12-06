<?php
/**
 * /classes/DomainMOD/RestoreGeneration.php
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
 * The restore generation: a random 32-character id kept in temp/restore.generation, replaced by every restore (with the
 * restore's own id, before its flag is written) and by the installer and the 5.0.0 update. Work that spans two
 * requests (a subdomain form, a certificate form that sets a subdomain, a prefilled Add Subdomain link, and a subdomain
 * job Find Missing SSL Certificates queues) carries the generation it was drawn or queued under, and is refused under
 * another, so nothing opened before a restore can be saved against a different subdomain or domain with the same id.
 * Single sign-on needs one too (see Sso): each pending sign-in, link confirmation, link code, and SSO session carries
 * the generation it started under, so a restore ends them all, and nothing is started without a usable generation.
 *
 * Every write takes an exclusive flock on temp/restore.generation.lock, writes the value to a temporary file, reads it
 * back, and renames it into place, so a reader never sees half a value. Readers take the lock shared. A value that
 * isn't 32 hexadecimal characters (missing, empty, unreadable, or malformed) never counts as a known one: current()
 * replaces it with a new random value under the exclusive lock, after reading again, so two requests that find it
 * missing at once agree on one new value. Without a writable temp folder there's no usable generation: current()
 * returns null, and the work that needs one is refused (unavailableMessage()).
 */
class RestoreGeneration
{
    const FILE = 'restore.generation';
    const LOCK_FILE = 'restore.generation.lock';

    // A generation value: 32 lowercase hexadecimal characters (with D, so a trailing newline doesn't pass)
    public static function valid($value)
    {
        return is_string($value) && preg_match('/^[0-9a-f]{32}$/D', $value) === 1;
    }

    // A new random value
    public static function fresh()
    {
        return bin2hex(random_bytes(16));
    }

    // The temp folder, writable, or null
    protected static function folder()
    {
        $folder = defined('DIR_TEMP') ? DIR_TEMP : '';
        return ($folder !== '' && is_dir($folder) && is_writable($folder)) ? $folder : null;
    }

    // The message for work refused without a usable generation
    public static function unavailableMessage()
    {
        return sprintf(_("%s's temp folder isn't writable, so subdomains can't be saved. Make the temp folder writable by the web server, then try again."), SOFTWARE_TITLE);
    }

    // The message for a form or link drawn before a restore
    public static function changedMessage()
    {
        return _('A backup was restored after this page was opened, so nothing was saved. Check the page, then try again.');
    }

    /*
     * The current generation, replacing an unusable one with a new random value (see the class comment), or null when
     * the temp folder isn't writable
     */
    public static function current()
    {
        $folder = self::folder();
        if ($folder === null) return null;
        $lock = self::openLock($folder);
        if ($lock === false) return null;
        try {
            if (!flock($lock, LOCK_SH)) return null;
            $value = self::readFile($folder);
            flock($lock, LOCK_UN);
            if ($value !== null) return $value;

            if (!flock($lock, LOCK_EX)) return null;
            $value = self::readFile($folder);
            if ($value === null) {
                $value = self::fresh();
                if (!self::writeFile($folder, $value)) $value = null;
            }
            flock($lock, LOCK_UN);
            return $value;
        } finally {
            fclose($lock);
        }
    }

    /*
     * Writes a new generation ($value, or a new random one), and says whether it's in place (read back whole). The
     * restore refuses to go on without it, and the installer and the update write one when they can.
     */
    public static function write($value = null)
    {
        $value = $value ?? self::fresh();
        if (!self::valid($value)) return false;
        $folder = self::folder();
        if ($folder === null) return false;
        $lock = self::openLock($folder);
        if ($lock === false) return false;
        try {
            if (!flock($lock, LOCK_EX)) return false;
            $written = self::writeFile($folder, $value);
            flock($lock, LOCK_UN);
            return $written;
        } finally {
            fclose($lock);
        }
    }

    /*
     * The current generation as the file has it, or '' when it's missing, unusable, or the lock can't be had within a
     * quarter of a second. Unlike current(), it never writes one, and it never waits on a stalled restore holding the
     * lock, so the Sign-in Log can classify a session's row from it without holding up a page (see SignInLog).
     */
    public static function peek()
    {
        $folder = self::folder();
        if ($folder === null) return '';
        $lock = self::openLock($folder);
        if ($lock === false) return '';
        try {
            if (!self::lockWithin($lock, LOCK_SH)) return '';
            $value = self::readFile($folder);
            flock($lock, LOCK_UN);
            return $value ?? '';
        } finally {
            fclose($lock);
        }
    }

    /*
     * A generation for a new sign-in, made only when the file is missing or unusable (peek() first, see SignInLog): a new
     * random value written under the lock, taken without waiting more than a quarter of a second, when the temp folder is
     * writable. Returns the value in place, or '' (anything thrown, such as random_bytes() failing, gives '' too).
     */
    public static function initialize()
    {
        try {
            $folder = self::folder();
            if ($folder === null) return '';
            $lock = self::openLock($folder);
            if ($lock === false) return '';
            try {
                if (!self::lockWithin($lock, LOCK_EX)) return '';
                $value = self::readFile($folder);
                if ($value === null) {
                    $value = self::fresh();
                    if (!self::writeFile($folder, $value)) $value = null;
                }
                flock($lock, LOCK_UN);
                return $value ?? '';
            } finally {
                fclose($lock);
            }
        } catch (\Throwable $e) {
            return '';
        }
    }

    // Takes $operation (LOCK_SH or LOCK_EX) without blocking, trying for at most a quarter of a second
    protected static function lockWithin($lock, $operation)
    {
        $deadline = microtime(true) + 0.25;
        do {
            if (flock($lock, $operation | LOCK_NB)) return true;
            if (microtime(true) >= $deadline) return false;
            usleep(20000);
        } while (true);
    }

    // Whether $value (from a form, link, or queued job) is the current generation
    public static function matches($value)
    {
        $current = self::current();
        return $current !== null && self::valid($value) && hash_equals($current, $value);
    }

    /*
     * The lock file, opened (and created where it's missing) for flock(), or false. Like temp/restore.lock (see
     * RestoreLock), it's made group-writable (0664) by the user who owns it, so the web server and cron can share it when
     * they run as different users in one group, and a copy that still can't be opened for writing is opened read-only,
     * which flock() takes just the same.
     */
    protected static function openLock($folder)
    {
        $path = $folder . '/' . self::LOCK_FILE;
        $lock = @fopen($path, 'c');
        if ($lock === false) return @fopen($path, 'r');
        clearstatcache();
        if ((@fileperms($path) & 0777) !== 0664 && (!function_exists('posix_geteuid') || @fileowner($path) === posix_geteuid())) {
            @chmod($path, 0664);
        }
        return $lock;
    }

    // The file's value when it's a valid one, or null
    protected static function readFile($folder)
    {
        $path = $folder . '/' . self::FILE;
        if (!is_file($path) || !is_readable($path)) return null;
        $value = @file_get_contents($path);
        return self::valid($value) ? $value : null;
    }

    // Writes the value to a temporary file (0664), reads it back, and renames it into place
    protected static function writeFile($folder, $value)
    {
        $temp = $folder . '/' . self::FILE . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($temp, $value) !== strlen($value) || @file_get_contents($temp) !== $value) {
            @unlink($temp);
            return false;
        }
        // Readable and replaceable by the web server and cron alike, whoever writes it (see openLock())
        @chmod($temp, 0664);
        if (!@rename($temp, $folder . '/' . self::FILE)) {
            @unlink($temp);
            return false;
        }
        return true;
    }

} //@formatter:on
