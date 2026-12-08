<?php
/**
 * /classes/DomainMOD/RestoreRecovery.php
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
 * A restore, from the restore page (the web) or php restore.php (the command line), and the recovery of one that died
 * part-way. Every method here runs with the restore lock held exclusively (see _includes/restore-gate.inc.php).
 *
 * A restore copies the backup into a private staging folder (never temp/), reads the copy once for what it holds (see
 * scan()), writes the restore flag holding a new restore id, imports the copy, writes its verdict to temp/restore.result.php,
 * deletes the copy, and then runs the cleanup (see cleanup()), which decides whether the restored Change History can be
 * trusted and gives every user a new two-factor stamp. The flag is cleared only once the cleanup has finished, so a
 * restore that dies part-way leaves the flag, and the recovery runs the same cleanup from the saved verdict.
 *
 * The recovery runs from four places only: cron.php (from the command line or with its key), Backup & Restore after
 * its sign-in and administrator checks, php restore.php --recover, and a new restore's first step.
 */
class RestoreRecovery
{
    const KIND_WEB = 'web';
    const KIND_CLI = 'cli';
    const MANIFEST_PREFIX = '-- DomainMOD backup manifest: ';

    // The discard reasons the restore marker's action can hold, in the order the cleanup picks them ('' keeps the history)
    // What the staged record and the verdict start with, so a web server that runs them shows nothing
    const GUARD = "<?php exit; ?>\n";

    const REASONS = array('unfinished', 'newer', 'no_history', 'incomplete', 'format');

    // Which kind of process this is: the restore page and every other web request, or the command line
    public static function kind()
    {
        return PHP_SAPI === 'cli' ? self::KIND_CLI : self::KIND_WEB;
    }

    // A hash of the database name and DIR_ROOT, so two installs never touch each other's staged copies
    public static function installHash()
    {
        return substr(hash('sha256', ($GLOBALS['dbname'] ?? '') . "\n" . DIR_ROOT), 0, 16);
    }

    // Whether this process could finish a recovery: it can write temp/ (to clear the flag) and open the lock file to write
    public static function canRecoverHere()
    {
        clearstatcache();
        if (!is_dir(DIR_TEMP) || !is_writable(DIR_TEMP)) return false;
        // The verdict, the staged copy's record, and the flag have to be readable here too, or a verified import would be
        // judged unverified
        foreach (array('result', 'staged', 'flag') as $name) {
            if (is_file(domainmod_restore_path($name)) && !is_readable(domainmod_restore_path($name))) return false;
        }
        // The lock file, where it exists, opens for writing. A missing one passes here, since the recovery's exclusive lock
        // creates it (and recovery never runs without holding it, see domainmod_restore_holds_file_exclusive())
        if (!is_file(domainmod_restore_path('lock'))) return true;
        $handle = @fopen(domainmod_restore_path('lock'), 'r+');
        if ($handle === false) return false;
        fclose($handle);
        return true;
    }

    /*
     * Writes a small file atomically: to a temporary file in the same folder, read back and checked, then renamed into
     * place, so it's either whole or absent
     */
    protected static function writeAtomic($path, $contents, $mode = 0644)
    {
        // Contents that couldn't be made (see guarded()) are a failed write
        if (!is_string($contents)) return false;
        // A guarded .php file's temporary copy ends in .php too, so a copy a crash leaves behind is guarded the same way
        $temp = substr($path, -4) === '.php' ? substr($path, 0, -4) . '.tmp-' . bin2hex(random_bytes(8)) . '.php'
            : $path . '.tmp-' . bin2hex(random_bytes(8));
        // Written and synced to disk before the rename (PHP can't sync the folder itself, so a host that loses power
        // straight after the rename can still lose it)
        $umask = umask(0077);
        $handle = @fopen($temp, 'xb');
        umask($umask);
        $written = $handle !== false && @fwrite($handle, $contents) === strlen($contents) && @fflush($handle)
            && (!function_exists('fsync') || @fsync($handle));
        if ($handle !== false) $written = @fclose($handle) && $written && @chmod($temp, $mode);
        if (!$written || @file_get_contents($temp) !== $contents) {
            @unlink($temp);
            return false;
        }
        if (!@rename($temp, $path)) {
            @unlink($temp);
            return false;
        }
        return true;
    }

    /*
     * The restore id the flag holds, '' when there's no flag, null for a flag without one (a legacy flag), or false when
     * the flag is there but couldn't be read (it's never taken for a legacy flag, which would be given a new id)
     */
    public static function flagId()
    {
        clearstatcache();
        $path = domainmod_restore_path('flag');
        if (!is_file($path)) return '';
        $contents = @file_get_contents($path);
        if ($contents === false) return false;
        $id = trim($contents);
        return preg_match('/^[0-9a-f]{32}$/', $id) ? $id : null;
    }

    /*
     * What a Finish Restore form shown for the flag carries, so a form left open for one flag can't finish a later one:
     * the restore id the flag holds, or '' when there's no flag. With $give_id, a flag without an id is given one
     * first, as the recovery's first step would, but only while this request holds the lock file exclusively, and in a
     * sticky temp folder only when this process's user owns the flag's own entry (there, a flag replaced by another
     * user's copy could leave its owner, such as the command line, unable to remove it). A flag without an id that
     * isn't given one, or one that can't be read, gets 'flag:' and a hash of the file's own state (its device, inode,
     * size, change and modification times, and contents where they can be read, and the flag's own entry where it's a
     * link), so it matches only while that file is unchanged ('' when even its state can't be read).
     */
    public static function finishValue($give_id = false)
    {
        $restore_id = self::flagId();
        if ($restore_id === null && $give_id && function_exists('domainmod_restore_holds_file_exclusive')
            && domainmod_restore_holds_file_exclusive() && (!(@fileperms(DIR_TEMP) & 01000)
            || (function_exists('posix_geteuid') && (@lstat(domainmod_restore_path('flag'))['uid'] ?? -1) === posix_geteuid()))) {
            $new_id = bin2hex(random_bytes(16));
            if (self::writeFlag($new_id)) return $new_id;
        }
        if (is_string($restore_id)) return $restore_id;
        clearstatcache();
        $path = domainmod_restore_path('flag');
        $stat = @stat($path);
        $entry = @lstat($path);
        if ($stat === false || $entry === false) return '';
        $contents = @file_get_contents($path);
        return 'flag:' . hash('sha256', implode("\n", array($stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'],
            $stat['ctime'], $entry['ino'], $entry['ctime'], $contents === false ? 'unreadable' : hash('sha256', $contents))));
    }

    // Writes the flag holding a restore id, atomically, so a crash while writing it leaves no flag
    public static function writeFlag($restore_id)
    {
        return self::writeAtomic(domainmod_restore_path('flag'), $restore_id);
    }

    /*
     * The saved verdict and decision for a restore id, or null when there's none for it (missing, unreadable, or another
     * id). With $strict, a verdict that's there but can't be read throws instead, so the clean-up stops and leaves the
     * flag for a later recovery rather than taking the restore for an unfinished one.
     */
    public static function readResult($restore_id, $strict = false)
    {
        clearstatcache();
        $path = domainmod_restore_path('result');
        if (!is_file($path)) return null;
        $contents = @file_get_contents($path);
        if ($contents === false && $strict) throw new \RuntimeException("The restore's verdict couldn't be read from the temp folder");
        $result = self::unguarded($contents);
        if (!is_array($result) || ($result['restore_id'] ?? '') !== $restore_id) return null;
        return $result;
    }

    public static function writeResult(array $result)
    {
        return self::writeAtomic(domainmod_restore_path('result'), self::guarded($result), 0644);
    }

    // The installation's key state, saved before a restore's import (see KeyState::saveForRestore())
    public static function writeKeyState(array $record)
    {
        return self::writeAtomic(domainmod_restore_path('keys'), self::guarded($record), 0644);
    }

    // A record as the contents of a PHP file that exits before its JSON, so serving the file shows nothing, or false when
    // it can't be encoded (such as a staging path that isn't valid UTF-8), which writeAtomic() treats as a failed write
    protected static function guarded(array $record)
    {
        $json = json_encode($record);
        return $json === false ? false : self::GUARD . $json;
    }

    // A record read back from guarded()'s contents, or null when it isn't one
    protected static function unguarded($contents)
    {
        $contents = (string) $contents;
        if (strncmp($contents, self::GUARD, strlen(self::GUARD)) !== 0) return null;
        $record = json_decode(substr($contents, strlen(self::GUARD)), true);
        return is_array($record) ? $record : null;
    }

    /*
     * The staged copy's record (path, kind, token, marker), or null when there's none. A path or marker whose file name
     * doesn't carry this install's hash is left out (as ''), so nothing here ever deletes any other file.
     */
    public static function stagedRecord()
    {
        clearstatcache();
        $path = domainmod_restore_path('staged');
        if (!is_file($path)) return null;
        $record = self::unguarded(@file_get_contents($path));
        if (!is_array($record)) $record = array();
        $record += array('path' => '', 'kind' => '', 'token' => '', 'marker' => '');
        foreach (array('path' => 'sql', 'marker' => 'marker') as $key => $extension) {
            if (!self::isStagedName((string) $record[$key], $extension)) $record[$key] = '';
        }
        return $record;
    }

    // Whether a path names one of this install's staged files (domainmod-restore-<install hash>-<restore id>.<extension>)
    public static function isStagedName($path, $extension)
    {
        return preg_match('/^domainmod-restore-' . preg_quote(self::installHash(), '/') . '-[0-9a-f]{32}\.' . $extension . '$/D',
            basename((string) $path)) === 1;
    }

    /*
     * Deletes the staged copy the record names and clears the record, but only for the same kind of process, and only
     * when the copy is confirmed gone: unlink() worked, or the marker beside it holds the recorded token (so this process
     * really sees the folder the copy was made in) and the copy isn't there. The marker goes last. Returns true when no
     * record is left.
     */
    public static function clearStaged($kind)
    {
        $record = self::stagedRecord();
        if ($record === null) return true;
        if (($record['kind'] ?? '') !== $kind) return false;

        $copy = (string) ($record['path'] ?? '');
        $marker = (string) ($record['marker'] ?? '');
        clearstatcache();
        $gone = false;
        if ($copy !== '' && is_file($copy)) {
            $gone = @unlink($copy);
        } elseif ($marker !== '' && is_file($marker) && hash_equals((string) $record['token'], trim((string) @file_get_contents($marker)))) {
            $gone = true;
        }

        if (!$gone) {
            error_log('DomainMOD: a staged backup copy could not be confirmed deleted (' . $copy . ')');
            return false;
        }

        if (!@unlink(domainmod_restore_path('staged'))) return false;
        if ($marker !== '') @unlink($marker);
        return true;
    }

    /*
     * php restore.php's arguments as its mode (restore, recover, forget, alone, or usage), backup file, and --temp-dir
     * folder. --recover and --forget-staged work on what an earlier restore left, so either one given with a backup
     * file, a --temp-dir, or the other one is 'alone', refused with its own message instead of quietly ignoring the
     * rest. An argument it doesn't know, a second file, or a restore without both its file and folder is 'usage'.
     */
    public static function cliArguments(array $arguments)
    {
        $file = '';
        $temp_dir = null;
        $modes = array();
        foreach ($arguments as $argument) {
            if ($argument === '--recover') {
                $modes['recover'] = true;
            } elseif ($argument === '--forget-staged') {
                $modes['forget'] = true;
            } elseif (strpos($argument, '--temp-dir=') === 0) {
                $temp_dir = substr($argument, strlen('--temp-dir='));
            } elseif ($file === '' && strpos($argument, '--') !== 0) {
                // An empty argument (such as an unset shell variable) leaves the file still to come, as it always has
                $file = $argument;
            } else {
                return array('usage', '', '');
            }
        }
        if ($modes) {
            if (count($modes) > 1 || $file !== '' || $temp_dir !== null) return array('alone', '', '');
            return array(isset($modes['recover']) ? 'recover' : 'forget', '', '');
        }
        if ($file === '' || (string) $temp_dir === '') return array('usage', '', '');
        return array('restore', $file, $temp_dir);
    }

    // Clears the staged copy's record without checking the copy, for php restore.php --forget-staged
    public static function forgetStaged()
    {
        $record = self::stagedRecord();
        if ($record === null) return true;
        if (!@unlink(domainmod_restore_path('staged'))) return false;
        if (!empty($record['marker'])) @unlink($record['marker']);
        return true;
    }

    // The notice administrators see while a staged copy's record remains, or '' when there's none
    public static function stagedNotice()
    {
        $record = self::stagedRecord();
        if ($record === null) return '';
        // A record that can't be read (such as after a permissions change) names itself instead of an empty path
        if (($record['path'] ?? '') === '') {
            return _("A staged backup copy's record, temp/restore.staged.php, can't be read. Make it readable by the web server's user, then open Backup & Restore and press Finish Restore, or run php restore.php --recover on the server if the restore was started there.");
        }
        $text = sprintf(_('A staged backup copy is still at %s.'), $record['path'] ?? '');
        if (($record['kind'] ?? '') === self::KIND_CLI) {
            return $text . ' ' . _('Run php restore.php --recover on the server to remove it.') . ' '
                . _("If the copy is already gone and that can't clear its record, run php restore.php --forget-staged.");
        }
        return $text . ' ' . _('Please delete it, then open Backup & Restore and press Finish Restore.') . ' '
            . _("If Finish Restore can't clear it once the copy is gone, run php restore.php --forget-staged on the server.");
    }

    /*
     * Copies the backup into $folder as domainmod-restore-<install hash>-<restore id>.sql (mode 0600), after writing a
     * marker beside it and the record of where it is, so a crash at any point leaves something the next run can clean up.
     * Leftover markers of this install in the folder (from earlier crashes) are deleted first. Returns the copy's path,
     * or throws.
     */
    public static function stage($source, $folder, $kind, $restore_id)
    {
        $prefix = rtrim($folder, '/') . '/domainmod-restore-' . self::installHash() . '-';
        foreach (glob($prefix . '*.marker') ?: array() as $leftover) @unlink($leftover);

        $copy = $prefix . $restore_id . '.sql';
        $marker = $prefix . $restore_id . '.marker';
        $token = bin2hex(random_bytes(16));
        // Both files are private from the moment they're created, whatever the process's umask
        $umask = umask(0077);
        $written = @file_put_contents($marker, $token);
        umask($umask);
        if ($written !== strlen($token)) {
            throw new \RuntimeException(_("The backup file couldn't be copied for the restore."));
        }
        // Readable by every process that may finish the restore (the web server and the command line can be different
        // users and groups), like the flag. It holds only the copy's path and the marker's token, in a PHP file that
        // shows nothing if temp/ is served.
        if (!self::writeAtomic(domainmod_restore_path('staged'), self::guarded(array('path' => $copy, 'kind' => $kind,
            'token' => $token, 'marker' => $marker)), 0644)) {
            @unlink($marker);
            throw new \RuntimeException(_("The backup file couldn't be copied for the restore."));
        }

        $in = @fopen($source, 'rb');
        $umask = umask(0077);
        $out = @fopen($copy, 'xb');
        umask($umask);
        $copied = $in !== false && $out !== false && @chmod($copy, 0600) && stream_copy_to_stream($in, $out) !== false;
        if ($in !== false) fclose($in);
        if ($out !== false) $copied = fclose($out) && $copied;
        if (!$copied || filesize($copy) !== filesize($source)) {
            self::clearStaged($kind);
            throw new \RuntimeException(_("The backup file couldn't be copied for the restore."));
        }
        return $copy;
    }

    /*
     * Reads a backup once, before anything is changed, for what the cleanup needs to know: the tables it creates, the
     * database version in its settings rows, its manifest (the backup page's table row counts), and whether the file
     * ends cleanly (see RestoreImport::checkFile()). These don't depend on how far the import later gets.
     */
    public static function scan($file)
    {
        $facts = array('tables' => array(), 'version' => '', 'manifest' => null, 'keys' => null, 'complete' => true, 'error' => '');

        try {
            RestoreImport::checkFile($file);
        } catch (\Exception $e) {
            $facts['complete'] = false;
            $facts['error'] = $e->getMessage();
        }

        $fp = @fopen($file, 'r');
        if ($fp === false) {
            $facts['complete'] = false;
            return $facts;
        }

        $settings_columns = null;
        $in_settings = false;
        while (($line = fgets($fp)) !== false) {
            if (strpos($line, self::MANIFEST_PREFIX) === 0) {
                $manifest = json_decode(trim(substr($line, strlen(self::MANIFEST_PREFIX))), true);
                if (is_array($manifest) && isset($manifest['tables']) && is_array($manifest['tables'])) {
                    $facts['manifest'] = array_map('intval', $manifest['tables']);
                }
                // The key summary is optional (backups from before it have none, see manifestLine())
                if (is_array($manifest) && isset($manifest['keys']) && is_array($manifest['keys'])) $facts['keys'] = $manifest['keys'];
                continue;
            }
            if (preg_match('/^CREATE TABLE `([^`]+)`/', $line, $match)) {
                $facts['tables'][] = $match[1];
                $in_settings = $match[1] === 'settings';
                if ($in_settings) $settings_columns = array();
                continue;
            }
            if ($in_settings) {
                // The column lines, until the line that closes the definition
                if (preg_match('/^\s+`([^`]+)`/', $line, $match)) {
                    $settings_columns[] = $match[1];
                } elseif (strpos(ltrim($line), ')') === 0) {
                    $in_settings = false;
                }
                continue;
            }
            if ($facts['version'] === '' && $settings_columns && strpos($line, 'INSERT INTO `settings` VALUES (') === 0) {
                $values = self::firstTuple(substr($line, strlen('INSERT INTO `settings` VALUES ')));
                $position = array_search('db_version', $settings_columns, true);
                if ($position !== false && isset($values[$position])) $facts['version'] = (string) $values[$position];
            }
        }
        fclose($fp);

        $facts['tables'] = array_values(array_unique($facts['tables']));
        return $facts;
    }

    // The values of the first row of an extended INSERT's VALUES list, unquoted, or array() when it can't be read
    public static function firstTuple($text)
    {
        $text = ltrim($text);
        if ($text === '' || $text[0] !== '(') return array();

        $values = array();
        $current = '';
        $quoted = false;
        $was_quoted = false;
        $length = strlen($text);
        for ($i = 1; $i < $length; $i++) {
            $char = $text[$i];
            if ($quoted) {
                if ($char === '\\' && $i + 1 < $length) {
                    $next = $text[++$i];
                    $current .= strtr($next, array('n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", 'Z' => "\x1a"));
                } elseif ($char === "'") {
                    if ($i + 1 < $length && $text[$i + 1] === "'") {
                        $current .= "'";
                        $i++;
                    } else {
                        $quoted = false;
                    }
                } else {
                    $current .= $char;
                }
                continue;
            }
            if ($char === "'") {
                $quoted = true;
                $was_quoted = true;
            } elseif ($char === ',' || $char === ')') {
                $value = $was_quoted ? $current : trim($current);
                $values[] = (!$was_quoted && strtoupper($value) === 'NULL') ? null : $value;
                $current = '';
                $was_quoted = false;
                if ($char === ')') return $values;
            } else {
                $current .= $char;
            }
        }
        return array();
    }

    /*
     * Runs a restore from start to finish, with the lock held exclusively: any earlier restore's recovery first, then the
     * staged copy, the scan, the flag, the import ($import is called with the copy's path and throws when the import
     * fails), the verdict, the copy's deletion, and the cleanup. Returns array('started' => whether the database was
     * touched, 'error' => '' or why it didn't finish, 'notices' => what administrators should be told, 'recovered' =>
     * whether an earlier restore was finished first, which changes the database even when this one doesn't start, and
     * 'recovered_imported' => whether that earlier restore's import was confirmed). $restore_id is the id its flag holds,
     * when the caller wants to know it (32 hex characters), otherwise a new one.
     */
    public static function restore($source, $folder, $kind, callable $import, $restore_id = null)
    {
        $notices = array();
        $recovered = false;
        $recovered_imported = false;

        if (self::flagId() !== '') {
            $recovery = self::recover($kind, false);
            $notices = array_merge($notices, $recovery['notices']);
            if (!$recovery['ok']) {
                // The earlier restore's recovery may have changed the database before it failed, and its flag stays
                // A recovery whose clean-up ran leaves that database in place, so its MFA secrets are counted
                return array('started' => false, 'error' => _("An earlier restore that didn't finish couldn't be finished, so this backup wasn't restored."),
                    'notices' => array_merge($notices, self::mfaNotices($recovery)), 'recovered' => false, 'recovery_failed' => true);
            }
            $recovered = true;
            $recovered_imported = !empty($recovery['imported']);
        }

        $result = self::restoreBackup($source, $folder, $kind, $import, $notices, $restore_id);
        // A backup turned down before its import leaves the recovered database in place, so that's the one counted
        if ($recovered && empty($result['started'])) $result['notices'] = array_merge($result['notices'], SecretKey::restoreNotices());
        $result['recovered'] = $recovered;
        $result['recovered_imported'] = $recovered && $recovered_imported;
        return $result;
    }

    /*
     * What a restore that didn't finish tells the administrator, as lines: the error, then what it left behind and what to
     * do next. $web says whether Finish Restore on Backup & Restore is offered as well as the command line.
     */
    public static function failureLines(array $restore, $web)
    {
        $finish = $web ? _('Once the problem is fixed, open Backup & Restore and press Finish Restore, or run php restore.php --recover on the server.')
            : _('Once the problem is fixed, run php restore.php --recover.');
        $lines = array(sprintf(_("The restore didn't finish: %s"), $restore['error']));
        if (!empty($restore['cleanup_failed'])) {
            $lines[] = _('The backup was imported.') . ' ' . $finish;
        } elseif (!empty($restore['recovery_failed'])) {
            $lines[] = _("DomainMOD stays closed until it's finished.") . ' ' . $finish;
        } elseif (!empty($restore['started'])) {
            $lines[] = _('Your database may now be partly restored, so restore a complete backup before going on.');
            // A clean-up that didn't finish leaves the flag, so DomainMOD stays closed until it's finished
            if (!empty($restore['flag_left'])) {
                $lines[] = _("The restore's clean-up couldn't be completed either, so DomainMOD stays closed until it's finished.") . ' ' . $finish;
            }
        } elseif (!empty($restore['recovered'])) {
            $lines[] = _("An earlier restore that didn't finish was finished first, but this backup wasn't restored.");
            // Its import wasn't confirmed, so the database it left may be partly restored
            if (empty($restore['recovered_imported'])) {
                $lines[] = _('Your database may now be partly restored, so restore a complete backup before going on.');
            }
        } else {
            $lines[] = _('Nothing was changed.');
        }
        return $lines;
    }

    // restore()'s steps after any earlier restore's recovery, from the staged copy on
    protected static function restoreBackup($source, $folder, $kind, callable $import, array $notices, $restore_id = null)
    {

        @unlink(domainmod_restore_path('result'));
        if (!self::clearStaged($kind) || self::stagedRecord() !== null) {
            return array('started' => false, 'error' => self::stagedNotice(), 'notices' => $notices);
        }

        if (!is_string($restore_id) || !preg_match('/^[0-9a-f]{32}$/', $restore_id)) $restore_id = bin2hex(random_bytes(16));
        try {
            $copy = self::stage($source, $folder, $kind, $restore_id);
        } catch (\Exception $e) {
            // A copy that failed part-way and couldn't be removed is named
            if (self::stagedRecord() !== null) $notices[] = self::stagedNotice();
            return array('started' => false, 'error' => $e->getMessage(), 'notices' => $notices);
        }

        $facts = self::scan($copy);
        if (!$facts['complete']) {
            // A backup that's been cut short is turned down before anything changes (a copy that can't be removed is named)
            if (!self::clearStaged($kind)) $notices[] = self::stagedNotice();
            return array('started' => false, 'error' => $facts['error'] !== '' ? $facts['error']
                : _('The backup file could not be read.'), 'notices' => $notices);
        }

        // The database lock still this request's (staging and the scan can take a while, and a database restart meanwhile
        // would have let requests in through it), checked before the flag, so a lost lock changes nothing at all
        if (function_exists('domainmod_restore_lock_still_held') && !domainmod_restore_lock_still_held()) {
            if (!self::clearStaged($kind)) $notices[] = self::stagedNotice();
            return array('started' => false, 'error' => _("DomainMOD's restore lock was lost before the import started, so nothing was changed. Please try again."),
                'notices' => $notices);
        }

        // The restore generation (see RestoreGeneration) is the restore's id, in place before the flag is published, so a
        // restore that dies in between has changed nothing but the generation, which only makes open forms and queued
        // subdomain jobs be refused once. Without it, the restore doesn't go on.
        // So is the installation's own key state (see KeyState::saveForRestore()), saved under the restore's id before the
        // import, so a backup's recorded key never becomes this installation's
        if (!RestoreGeneration::write($restore_id) || !KeyState::saveForRestore(Database::getInstance()->cnxx, $restore_id)
            || !self::writeFlag($restore_id)) {
            if (!self::clearStaged($kind)) $notices[] = self::stagedNotice();
            return array('started' => false, 'error' => _("DomainMOD can't write to its temp folder."),
                'notices' => $notices);
        }

        // Checked again once the flag is out (a lock lost while it was written would have let a request in without seeing
        // it). Nothing has been imported, so the flag comes away again and nothing changes.
        if (function_exists('domainmod_restore_lock_still_held') && !domainmod_restore_lock_still_held()) {
            $flag_removed = @unlink(domainmod_restore_path('flag'));
            if (!self::clearStaged($kind)) $notices[] = self::stagedNotice();
            // A flag that can't be removed (temp/ turned read-only meanwhile) keeps DomainMOD closed until Finish Restore
            return array('started' => false, 'error' => $flag_removed
                ? _("DomainMOD's restore lock was lost before the import started, so nothing was changed. Please try again.")
                : _("DomainMOD's restore lock was lost before the import started, so nothing was imported, but the restore's flag couldn't be removed. Make the temp folder writable, then press Finish Restore."),
                'notices' => $notices);
        }

        $error = '';
        try {
            $import($copy);
        } catch (\Exception $e) {
            $error = $e->getMessage();
        }

        // A verdict that can't be saved (a full temp folder) counts as an unverified import, so the restored history is
        // removed, and the restore says so
        if (!self::writeResult(array('restore_id' => $restore_id, 'tables' => $facts['tables'], 'version' => $facts['version'],
            'manifest' => $facts['manifest'], 'complete' => $facts['complete'], 'import_ok' => $error === ''))) {
            $notices[] = _("The restore's result couldn't be saved in the temp folder, so its import can't be verified.");
        }
        if (!self::clearStaged($kind)) $notices[] = self::stagedNotice();

        $finished = self::finish($restore_id);
        $notices = array_merge($notices, $finished['notices'], self::mfaNotices($finished));
        // Which keys the backup's own summary says its values need, that aren't configured here
        if ($error === '') $notices = array_merge($notices, self::keySummaryNotices($facts['keys']));
        // An import that worked but whose clean-up didn't leaves the flag and verdict, so the clean-up can be finished
        $cleanup_failed = !$finished['ok'] && $error === '';
        if ($cleanup_failed) $error = _("Its clean-up couldn't be completed. Please check the server's error log.");

        return array('started' => true, 'error' => $error, 'notices' => $notices, 'cleanup_failed' => $cleanup_failed,
            'flag_left' => !$finished['ok']);
    }

    /*
     * Finishes a restore that died part-way (the flag is there), or only cleans up a staged copy left by a restore that
     * died during its scan (no flag, but a record of the same kind). A flag without a restore id (written by an older
     * release) is converted first, so every later recovery uses the same id. Returns array('ok', 'notices', and, when a
     * flag was finished, 'imported': whether its verdict confirmed the import finished). A flag's recovery also counts
     * the restored MFA secrets (mfaNotices()), unless $count_mfa is false: restore() runs a recovery first, and the import
     * after it replaces that database, so the count would describe data that's gone.
     */
    public static function recover($kind, $count_mfa = true)
    {
        $notices = array();
        // Checked again under the exclusive lock: a verdict or flag this process can't read would be judged unverified (an
        // unreadable flag would be taken for an older release's and given a new id)
        foreach (array('result', 'staged', 'flag') as $name) {
            clearstatcache();
            if (is_file(domainmod_restore_path($name)) && !is_readable(domainmod_restore_path($name))) {
                return array('ok' => false, 'notices' => $notices);
            }
        }
        $restore_id = self::flagId();
        if ($restore_id === false) return array('ok' => false, 'notices' => $notices);

        if ($restore_id === null) {
            $restore_id = bin2hex(random_bytes(16));
            if (!self::writeFlag($restore_id)) return array('ok' => false, 'notices' => $notices);
        }

        if ($restore_id !== '') {
            // Whether the import itself was confirmed finished, read before the clean-up removes the verdict
            $result = self::readResult($restore_id);
            $finished = self::finish($restore_id, $kind);
            $finished['imported'] = is_array($result) && !empty($result['complete']) && !empty($result['import_ok']);
            if ($count_mfa) $finished['notices'] = array_merge($finished['notices'], self::mfaNotices($finished));
            return $finished;
        }

        if (self::stagedRecord() !== null && !self::clearStaged($kind)) $notices[] = self::stagedNotice();
        return array('ok' => true, 'notices' => $notices);
    }

    /*
     * The restored MFA secrets' notices (damaged ones, and ones this installation's MFA key can't read, see
     * SecretKey::restoreNotices()), for the database left in place once a finish() has run its clean-up, whatever the
     * clean-up's early returns skipped. A clean-up that threw has no count. Counting never fails the restore.
     */
    protected static function mfaNotices(array $finished)
    {
        return empty($finished['cleaned']) ? array() : SecretKey::restoreNotices();
    }

    // The cleanup, then the staged copy, then the flag (cleared first) and the verdict, as array('ok', 'notices', and
    // 'cleaned': whether the cleanup itself ran to the end)
    protected static function finish($restore_id, $kind = null)
    {
        $notices = array();
        try {
            $notices = array_merge($notices, self::cleanup($restore_id));
        } catch (\Throwable $e) {
            error_log('DomainMOD: the restore clean-up failed: ' . $e->getMessage());
            return array('ok' => false, 'notices' => $notices);
        }

        if ($kind !== null && self::stagedRecord() !== null && !self::clearStaged($kind)) $notices[] = self::stagedNotice();

        // The flag counts as gone only when temp/ can be searched and it isn't there
        if (!@unlink(domainmod_restore_path('flag'))) {
            $unlink_error = error_get_last()['message'] ?? '';
            clearstatcache();
            if (!is_file(DIR_TEMP . '/index.php') || is_file(domainmod_restore_path('flag'))) {
                // Logged with the reason (such as a flag owned by another user in a sticky temp folder), since the
                // message people see points to the error log
                error_log("DomainMOD: the restore's clean-up finished, but temp/restore.flag couldn't be removed: " . $unlink_error);
                return array('ok' => false, 'notices' => $notices, 'cleaned' => true);
            }
        }
        @unlink(domainmod_restore_path('result'));
        return array('ok' => true, 'notices' => $notices, 'cleaned' => true);
    }

    // From cron.php: the lock taken exclusively without waiting, the recovery, and the lock let go for the run's own
    public static function fromCron()
    {
        $lock = domainmod_restore_lock(true);
        // Only with the lock file held too, as for every recovery (see domainmod_restore_holds_file_exclusive())
        if ($lock['state'] === 'held' && $lock['flag'] && domainmod_restore_holds_file_exclusive()) {
            $recovery = self::recover(self::kind());
            // Nobody sees this run, so a finished restore whose import wasn't confirmed is logged for the administrator
            if ($recovery['ok'] && empty($recovery['imported'])) {
                error_log("DomainMOD: a restore that didn't finish was cleaned up, but its import wasn't confirmed, so the database may be partly restored. Restore a complete backup before going on.");
            }
            // And so is anything the clean-up would have told the administrator on the Backup page
            foreach ((array) ($recovery['notices'] ?? array()) as $notice) {
                error_log('DomainMOD: ' . $notice);
            }
        }
        domainmod_restore_unlock();
    }

    /*
     * The restore's cleanup: the Change History's check, the Watch List's, the Refresh Domains task's, the Refresh SSL
     * Certificates task's, Find Missing SSL Certificates', Live DNS's, domain health's, SSL order dates', the hosting
     * links', the subdomains', domain investing's, single sign-on's, the fees' (see feeCleanup()), the Sign-in Log's, the
     * sign-in limits', the calendar feeds', the notification tables', For Sale publishing's settings, the Task Scheduler's
     * result columns, the key state's write-back, then every user's new two-factor stamp (so sessions opened before the
     * restore end), each safe to run twice. Returns what administrators should be told.
     */
    public static function cleanup($restore_id)
    {
        $pdo = Database::getInstance()->cnxx;
        self::historyCleanup($pdo, $restore_id);
        ChangeHistory::forgetAvailability();
        // Every notification channel goes with a restore (see Notify::restoreCleanup())
        Notify::restoreCleanup($pdo, self::restoredVersion($pdo));
        // So do For Sale publishing's settings (see ForSalePublish::restoreCleanup())
        ForSalePublish::restoreCleanup($pdo, self::restoredVersion($pdo));
        self::watchCleanup($pdo, $restore_id);
        self::refreshCleanup($pdo, $restore_id);
        self::sslRefreshCleanup($pdo, $restore_id);
        self::sslFindCleanup($pdo, $restore_id);
        self::liveDnsCleanup($pdo, $restore_id);
        self::healthCleanup($pdo);
        self::sslOrderDateCleanup($pdo);
        $notices = self::hostingLinksCleanup($pdo, $restore_id);
        $notices = array_merge($notices, self::subdomainsCleanup($pdo, $restore_id));
        $notices = array_merge($notices, self::investingCleanup($pdo, $restore_id));
        $notices = array_merge($notices, self::ssoCleanup($pdo, $restore_id));
        $notices = array_merge($notices, self::feeCleanup($pdo));
        self::signInLogCleanup($pdo, $restore_id);
        self::signInLimitsCleanup($pdo);
        self::calendarFeedsCleanup($pdo);
        self::schedulerResultsCleanup($pdo);
        // The installation's own key state, saved before the import, put back (see KeyState::restoreWriteBack()). It
        // never fails the restore: a state that can't be written yet is kept, and the notices say so.
        $notices = array_merge($notices, KeyState::restoreWriteBack($pdo));
        KeyState::forget();

        /*
         * Every user gets a new two-factor stamp, so sessions opened before the restore end. Only a restored database that
         * can't have stamps skips it: no settings or users table (an import that died after dropping one), or a users
         * table without the stamp column (an older one), where every session fails its check anyway. Any other failure,
         * such as a lost connection, leaves the flag for a later recovery.
         */
        $stmt = $pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND ((TABLE_NAME = 'settings' AND COLUMN_NAME = 'db_version')
                OR (TABLE_NAME = 'users' AND COLUMN_NAME = 'two_factor_stamp'))");
        $present = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $stmt->closeCursor();
        if (!in_array('settings', $present, true) || !in_array('users', $present, true)) return $notices;
        // Nor a settings table without its row (an import that died after creating it). With the stamp column there, the
        // stamps are renewed directly, whatever the restored version says.
        if (self::restoredVersion($pdo) === null) return $notices;
        (new TwoFactor())->newStampsForEveryone();
        return $notices;
    }

    /*
     * Every domain's, SSL certificate's, and hosting service's fee after every restore (Greg's choices, 2026-11-27): an
     * item and its fee table can come from different backups (an import that stopped part-way, or a one-sided restore
     * such as a fees-only file), so a fee_id that exists can still be the wrong fee, and a stored cost can be stale. Each
     * fee_id whose fee is gone is cleared (FeeAssign::clearDangling()), then every item keeps a fee only when it belongs
     * to its group, and otherwise gets its group's fee or none, with every stored cost worked out again
     * (FeeAssign::resolve()). Running it twice changes nothing more. The Change History refuses writes while the restore
     * lock is held, and a restored database's history is the backup's own, so what changed goes into the restore's
     * notices and PHP's error log instead, which work with debugging off and without the restored log table.
     *
     * A section whose item or fee table is missing, or lacks a column the repair needs (an old backup's tables can lack
     * newer ones), is skipped and reported instead of failing Finish Restore, unless both tables are missing (a backup
     * from before the hosting tables). $columns, for the tests, returns the existing columns by table name (lowercase);
     * it defaults to INFORMATION_SCHEMA.
     */
    public static function feeCleanup(\PDO $pdo, $columns = null)
    {
        $existing = $columns !== null ? $columns() : self::existingColumns($pdo);
        $notices = array();
        $changes = array();

        /*
         * The whole repair is one transaction, so a dropped connection can't leave an item with its new fee_id but the
         * old fee's cost, and a failure in any section leaves every section as it was: a retried Finish Restore then
         * repeats them all, notices included. What changed is logged and reported only after the commit.
         */
        $pdo->beginTransaction();
        try {
            foreach (array('domain', 'ssl', 'hosting') as $section) {
                list($item_table, $fee_table) = FeeAssign::tables($section);
                if (!isset($existing[$item_table]) && !isset($existing[$fee_table])) continue;
                $complete = true;
                foreach (FeeAssign::columns($section) as $table => $needed) {
                    if (array_diff(array_map('strtolower', $needed), $existing[$table] ?? array())) $complete = false;
                }
                if (!$complete) {
                    $notice = self::feeSkippedNotice($section);
                    $notices[] = $notice;
                    error_log('DomainMOD: ' . $notice);
                    continue;
                }

                // The items without a valid fee are read first, so the notice counts only those whose fee changed, and
                // only their ids are read again afterwards, in batches
                $before = array();
                foreach ($pdo->query("
                    SELECT id, fee_id
                    FROM " . $item_table . "
                    WHERE NOT " . FeeAssign::validSql($section))->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $before[(int) $row['id']] = (int) $row['fee_id'];
                }
                $cleared = FeeAssign::clearDangling($pdo, $section);
                FeeAssign::resolve($pdo, $section);

                $after = array();
                foreach (array_chunk(array_keys($before), FeeAssign::ID_BATCH) as $ids) {
                    foreach ($pdo->query("
                        SELECT id, fee_id
                        FROM " . $item_table . "
                        WHERE id IN (" . implode(',', $ids) . ")")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                        $after[(int) $row['id']] = (int) $row['fee_id'];
                    }
                }
                $changes[$section] = array($item_table, array());
                foreach ($before as $id => $old_fee_id) {
                    if (($after[$id] ?? 0) !== $old_fee_id || isset($cleared[$id])) {
                        $changes[$section][1][$id] = array($old_fee_id, $after[$id] ?? 0);
                    }
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        foreach ($changes as $section => $section_changes) {
            foreach ($section_changes[1] as $id => $change) {
                error_log('DomainMOD: after the restore, ' . $section_changes[0] . ' ' . $id . "'s fee " . $change[0] . ' became ' . $change[1]);
            }
            if ($section_changes[1]) $notices[] = self::feeChangedNotice($section, count($section_changes[1]));
        }
        return $notices;
    }

    // The columns of every table in the database, as table name => list of column names (both lowercase)
    protected static function existingColumns(\PDO $pdo)
    {
        $columns = array();
        foreach ($pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(\PDO::FETCH_NUM) as $row) {
            $columns[strtolower($row[0])][] = strtolower($row[1]);
        }
        return $columns;
    }

    // The notice for a section feeCleanup() skipped
    protected static function feeSkippedNotice($section)
    {
        if ($section === 'ssl') {
            return _("SSL certificates' fees weren't checked after the restore, because their table or the SSL fees table is missing or out of date.");
        }
        if ($section === 'hosting') {
            return _("Hosting services' fees weren't checked after the restore, because their table or the hosting fees table is missing or out of date.");
        }
        return _("Domains' fees weren't checked after the restore, because their table or the domain fees table is missing or out of date.");
    }

    // The notice for the items whose fee feeCleanup() changed
    protected static function feeChangedNotice($section, $count)
    {
        $number = number_format((int) $count);
        if ($section === 'ssl') {
            return sprintf(ngettext("After the restore, %s SSL certificate's fee was set to the one for its provider and type, or to no fee, because it had none or its fee was missing or didn't match.",
                "After the restore, %s SSL certificates' fees were set to the ones for their providers and types, or to no fee, because they had none or their fees were missing or didn't match.", (int) $count), $number);
        }
        if ($section === 'hosting') {
            return sprintf(ngettext("After the restore, %s hosting service's fee was set to the one for its provider, type, and billing term, or to no fee, because it had none or its fee was missing or didn't match.",
                "After the restore, %s hosting services' fees were set to the ones for their providers, types, and billing terms, or to no fee, because they had none or their fees were missing or didn't match.", (int) $count), $number);
        }
        return sprintf(ngettext("After the restore, %s domain's fee was set to the one for its registrar and TLD, or to no fee, because it had none or its fee was missing or didn't match.",
            "After the restore, %s domains' fees were set to the ones for their registrars and TLDs, or to no fee, because they had none or their fees were missing or didn't match.", (int) $count), $number);
    }

    /*
     * A domain's hosting services after a restore of a 5.0.0 or later database (an older one leaves
     * domain_hosting_services alone: the next Upgrade Database drops and creates it, and copies the links from
     * domains.service_id). A missing table, or one without every column or its unique (domain_id, service_id) key, is
     * created again empty. With no saved result (the restore stopped before its import result was written, so the
     * database may not have been touched at all), the rows are left as they are, as every other table that points at
     * another by id is, and running the restore again replaces them. With a saved result, the decision is made once and
     * saved in it under 'links_kept', so a retry makes the same choice: the rows are kept only when the import
     * succeeded, the dump created the table, and either it had no manifest (a plain SQL dump) or the manifest's row
     * count for the table matches it. Otherwise the rows may belong to the database that was overwritten, so the table
     * is emptied and administrators are told. Then, when domains and hosting_services both exist, rows whose domain or
     * service doesn't are deleted. Returns the notices.
     */
    public static function hostingLinksCleanup(\PDO $pdo, $restore_id)
    {
        $version = self::restoredVersion($pdo);
        if ($version === null || version_compare($version, DomainHostingLinks::AVAILABLE_FROM, '<')) return array();

        $stmt = $pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('domain_hosting_services', 'domains', 'hosting_services')");
        $columns = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $columns[$row[0]][] = strtolower($row[1]);
        $stmt->closeCursor();

        // The table's columns, and its unique (domain_id, service_id) key, which the writes rely on to keep each pair once
        $shape_ok = isset($columns['domain_hosting_services'])
            && !array_diff(DomainHostingLinks::TABLE_COLUMNS, $columns['domain_hosting_services']);
        if ($shape_ok) {
            $stmt = $pdo->query("
                SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
                FROM INFORMATION_SCHEMA.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'domain_hosting_services'
                  AND NON_UNIQUE = 0
                GROUP BY INDEX_NAME");
            $shape_ok = in_array('domain_id,service_id', array_map('strtolower', $stmt->fetchAll(\PDO::FETCH_COLUMN)), true);
            $stmt->closeCursor();
        }
        $notices = array();
        $result = self::readResult($restore_id, true);

        if ($result !== null) {
            if (array_key_exists('links_kept', $result)) {
                $kept = (bool) $result['links_kept'];
            } else {
                $manifest = $result['manifest'] ?? null;
                $kept = $shape_ok && !empty($result['import_ok'])
                    && in_array('domain_hosting_services', (array) ($result['tables'] ?? array()), true);
                if ($kept && is_array($manifest)) {
                    $kept = array_key_exists('domain_hosting_services', $manifest)
                        && (int) $pdo->query("SELECT count(*) FROM `domain_hosting_services`")->fetchColumn()
                            === (int) $manifest['domain_hosting_services'];
                }
                if (!self::writeResult($result + array('links_kept' => $kept))) {
                    throw new \RuntimeException("The restore's clean-up decision couldn't be saved in the temp folder");
                }
            }
        } else {
            $kept = true;
        }

        if (!$shape_ok) {
            $pdo->exec("DROP TABLE IF EXISTS `domain_hosting_services`");
            $pdo->exec(DomainHostingLinks::tableSql());
        } elseif (!$kept) {
            $pdo->exec("TRUNCATE TABLE `domain_hosting_services`");
        }
        if (!$kept || !$shape_ok) {
            $notices[] = _("The domains' hosting services couldn't be restored, so no domain is linked to a hosting service. Link them again on each domain's edit page or with the Bulk Updater.");
        }

        if (in_array('id', $columns['domains'] ?? array(), true) && in_array('id', $columns['hosting_services'] ?? array(), true)) {
            $pdo->exec("
                DELETE FROM domain_hosting_services
                WHERE NOT EXISTS (SELECT 1 FROM domains AS d WHERE d.id = domain_hosting_services.domain_id)
                   OR NOT EXISTS (SELECT 1 FROM hosting_services AS hs WHERE hs.id = domain_hosting_services.service_id)");
        }

        DomainHostingLinks::forgetAvailability();
        return $notices;
    }

    /*
     * Each domain investing table's columns, and the unique key its writes rely on (see investingCleanup()). The offers
     * (domain_offers) have no unique key but their primary key, and must have no other: one a dump added (such as on
     * domain_id and marketplace_id) could make clearing their marketplaces to Direct collide and fail every retry.
     */
    const INVESTING_TABLE_SHAPES = array(
        'marketplaces' => array(array('id', 'name', 'url', 'notes', 'creation_type_id', 'created_by', 'insert_time', 'update_time'), 'name'),
        'domain_listings' => array(array('id', 'domain_id', 'marketplace_id', 'listing_url', 'insert_time', 'update_time'), 'domain_id,marketplace_id'),
        'domain_offers' => array(array('id', 'domain_id', 'offer_date', 'kind', 'amount', 'currency_id', 'marketplace_id', 'outcome',
            'outcome_date', 'notes', 'revision', 'created_by', 'insert_time', 'update_time'), 'id', true),
        'domain_transactions' => array(array('id', 'domain_id', 'type', 'transaction_date', 'amount', 'currency_id',
            'booked_amount', 'booked_currency_id', 'years', 'paid_through', 'method', 'marketplace_id', 'source', 'offer_id',
            'period_id', 'notes', 'revision', 'created_by', 'insert_time', 'update_time'), 'id', true));

    // The domain investing part a table belongs to (see DomainInvesting::TABLES)
    protected static function investingPart($table)
    {
        foreach (DomainInvesting::TABLES as $part => $part_tables) {
            if (in_array($table, $part_tables, true)) return $part;
        }
        return DomainInvesting::FOR_SALE;
    }

    /*
     * Domain investing (part 1, the for-sale details, part 2, the offers log, part 3, Profit and Loss's ledger, and part 4,
     * Renew or Drop's decision columns, see DomainInvesting) after a restore of a 5.01.0 or later database.
     * An older one is left alone: the next Upgrade Database drops and creates the tables as leftovers, and
     * DomainInvesting::isAvailable() is false until then, so no stale row is ever read.
     * - Each new column (DomainInvesting::COLUMN_DEFINITIONS) is repaired as healthCleanup() repairs its own: added when
     *   missing, and changed back to its shape, step by step, only when every saved value fits. A part whose version
     *   (DomainInvesting::PART_VERSIONS) is later than the restored database's is left alone. A renewal decision
     *   without its expiry date or the day it was set (restored from a dump missing that column) is cleared to
     *   Undecided, with a notice, since it can't be matched to a renewal.
     * - Each table (marketplaces, domain_listings, domain_offers, and domain_transactions) is decided as hostingLinksCleanup() decides its own: with a saved
     *   result, its rows are kept only when the import succeeded, the dump created the table, the table has its columns
     *   (those DomainInvesting::COLUMN_SHAPES lists in their expected shapes) and unique key, is one inserts can rely on
     *   (DomainHealth::tableIsSound()), and either there was no manifest or the manifest's row count matches. The decisions are saved in
     *   the result under 'investing_kept', so a retry makes the same choice. The listings are kept only when the
     *   marketplaces and domains came from the same dump too, as subdomainsCleanup() requires of its own tables, and the
     *   offers only when the domains did (a saved decision from before the offers log has none for them, so they're
     *   emptied), and the same for the ledger (a saved decision from before the ledger has none for it either). Kept offers
     *   and ledger rows whose marketplaces weren't kept are set to Direct or none (0), kept ledger rows whose offers weren't
     *   kept lose their offer link, and administrators are told. Otherwise
     *   the table is emptied (or created
     *   empty when it's missing or misshapen) and administrators are told. With no saved result, the marketplaces are left,
     *   but domain_listings is emptied, since its links are published, and a listing left from the overwritten database
     *   could pair a restored domain with another domain's buy link. domain_offers is emptied too, since an offer left
     *   from the overwritten database could be shown against another domain, and domain_transactions, since a row left from
     *   the overwritten database could add another install's money to a restored domain's figures.
     * - Then listings whose domain or marketplace no longer exists are deleted, and offers whose domain no longer exists,
     *   while an offer whose marketplace no longer exists is kept as Direct. Ledger rows whose domain no longer exists are
     *   deleted, and a kept row's marketplace, offer link (an offer that's gone or another domain's), and Sale period link
     *   (a row that's gone or isn't a Purchase of the same domain) are cleared to 0, with no revision or history entry
     *   (every form drawn before the restore is refused by the restore generation anyway).
     * Returns the notices. A database error throws, as the other recovery steps' errors do.
     */
    public static function investingCleanup(\PDO $pdo, $restore_id)
    {
        $version = self::restoredVersion($pdo);
        if ($version === null || version_compare($version, DomainInvesting::AVAILABLE_FROM, '<')) return array();

        $tables = array_map('strtolower', $pdo->query("
            SELECT TABLE_NAME
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('domains', 'settings', 'user_settings', 'marketplaces', 'domain_listings', 'domain_offers', 'domain_transactions')")->fetchAll(\PDO::FETCH_COLUMN));

        // The new columns on existing tables, repaired as healthCleanup() repairs its own
        $added = 0;
        $left = array();
        $mode = (string) $pdo->query("SELECT @@SESSION.sql_mode")->fetchColumn();
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        try {
            foreach (DomainInvesting::COLUMN_DEFINITIONS as $part => $part_tables) foreach ($part_tables as $table => $columns) {
                // A part that comes with a later version than the restored one (DomainInvesting::PART_VERSIONS) is left
                // out, so its columns are never added to an older database, and it stays off until Upgrade Database
                if (version_compare($version, DomainInvesting::PART_VERSIONS[$part] ?? DomainInvesting::AVAILABLE_FROM, '<')) continue;
                if (!in_array($table, $tables, true)) continue;
                foreach ($columns as $column => $definition) {
                    list($type_sql, $default_sql, , $fits) = $definition;
                    $shape = DomainInvesting::COLUMN_SHAPES[$part][$table][$column];
                    $have = self::columnShape($pdo, $table, $column);
                    if ($have === null) {
                        $pdo->exec("ALTER TABLE `" . $table . "` ADD `" . $column . "` " . $type_sql . " NOT NULL DEFAULT " . $default_sql);
                        $added++;
                        continue;
                    }
                    if ($have === $shape) continue;
                    if ($have[0] !== $shape[0]) {
                        $unfit = (int) $pdo->query("
                            SELECT COUNT(*)
                            FROM `" . $table . "`
                            WHERE `" . $column . "` IS NOT NULL
                              AND NOT (" . $fits . ")")->fetchColumn();
                        if ($unfit > 0) {
                            $left[] = $table . '.' . $column;
                            continue;
                        }
                    }
                    try {
                        if ($have[0] !== $shape[0]) {
                            $pdo->exec("ALTER TABLE `" . $table . "` MODIFY `" . $column . "` " . $type_sql . " NULL DEFAULT " . $default_sql);
                        }
                        $pdo->exec("UPDATE `" . $table . "` SET `" . $column . "` = " . $default_sql . " WHERE `" . $column . "` IS NULL");
                        $pdo->exec("ALTER TABLE `" . $table . "` MODIFY `" . $column . "` " . $type_sql . " NOT NULL DEFAULT " . $default_sql);
                    } catch (\PDOException $e) {
                        if (!self::isDataError($e)) throw $e;
                        $left[] = $table . '.' . $column;
                    }
                }
            }
        } finally {
            $stmt = $pdo->prepare("SET SESSION sql_mode = :mode");
            $stmt->bindValue('mode', $mode, \PDO::PARAM_STR);
            $stmt->execute();
        }
        /*
         * A Renew or Drop decision restored without its expiry date or the day it was set (a dump missing one of those
         * columns, which was just added empty) can't be matched to a renewal, so it's cleared to Undecided rather than
         * shown for the wrong date. It's worked out from the rows, never from what this run added, so a retry after an
         * interrupted restore clears the same rows. Every decision the app saves has both dates.
         */
        $decisions_cleared = 0;
        // Only once the three columns are in their shape (one left as it was, with values that don't fit, can't take the
        // write, and the part stays off until it's repaired)
        $decision_left = array_filter($left, function ($column) {
            return strpos($column, 'domains.renewal_decision') === 0;
        });
        if (in_array('domains', $tables, true) && !$decision_left
            && !version_compare($version, DomainInvesting::PART_VERSIONS[DomainInvesting::DECISION], '<')) {
            $decisions_cleared = (int) $pdo->exec("UPDATE `domains` SET `renewal_decision` = '" . RenewalDecision::UNDECIDED
                . "', `renewal_decision_expiry` = '" . DomainInvesting::NOT_SET . "', `renewal_decision_date` = '" . DomainInvesting::NOT_SET
                . "' WHERE `renewal_decision` <> '" . RenewalDecision::UNDECIDED . "' AND (`renewal_decision_expiry` <= '"
                . DomainInvesting::NOT_SET . "' OR `renewal_decision_date` <= '" . DomainInvesting::NOT_SET . "')");
        }
        if ($added > 0 || $left) {
            (new Log('restore'))->warning('Domain investing columns repaired after a restore', array('Added' => $added,
                'Left as they are' => implode(', ', $left)));
        }

        // Each table's shape: its columns and its unique key
        $shape_ok = array();
        foreach (self::INVESTING_TABLE_SHAPES as $table => $expected) {
            $stmt = $pdo->prepare("
                SELECT COLUMN_NAME
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = :table_name");
            $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
            $stmt->execute();
            $have = array_map('strtolower', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            $stmt->closeCursor();
            $ok = $have && !array_diff($expected[0], $have);
            if ($ok) {
                $stmt = $pdo->prepare("
                    SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
                    FROM INFORMATION_SCHEMA.STATISTICS
                    WHERE TABLE_SCHEMA = DATABASE()
                      AND TABLE_NAME = :table_name
                      AND NON_UNIQUE = 0
                    GROUP BY INDEX_NAME");
                $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
                $stmt->execute();
                $unique = array_map('strtolower', $stmt->fetchAll(\PDO::FETCH_COLUMN));
                $stmt->closeCursor();
                $ok = in_array($expected[1], $unique, true) && (empty($expected[2]) || $unique === array($expected[1]));
            }
            // and the columns the code reads and writes in the shapes DomainInvesting::isAvailable() expects, so a table
            // it would refuse is created again rather than leaving the whole feature off
            if ($ok) {
                $ok = DomainHealth::shapeProblems($pdo, array($table => DomainInvesting::COLUMN_SHAPES[self::investingPart($table)][$table])) === array();
            }
            // and one inserts can rely on (DomainHealth::tableIsSound()): InnoDB, since its writes roll back with the
            // domain's, its primary key on an id that's AUTO_INCREMENT (an id with a default would take the same value
            // twice), and no other column an insert would fail on (the offers' other unique indexes are checked above)
            if ($ok) {
                $ok = DomainHealth::tableIsSound($pdo, $table, 'id', array_values(array_diff($expected[0], array('id'))), true);
            }
            $shape_ok[$table] = $ok;
        }

        // Whether each table's rows are the backup's own (decided once, and saved, so a retry makes the same choice)
        $result = self::readResult($restore_id, true);
        if ($result !== null) {
            if (is_array($result['investing_kept'] ?? null)) {
                $kept = array();
                foreach (array_keys(self::INVESTING_TABLE_SHAPES) as $table) $kept[$table] = !empty($result['investing_kept'][$table]);
            } else {
                $manifest = $result['manifest'] ?? null;
                $from_dump = function ($table) use ($pdo, $result, $manifest, $tables) {
                    if (empty($result['import_ok']) || !in_array($table, (array) ($result['tables'] ?? array()), true)) return false;
                    if (!in_array($table, $tables, true)) return false;
                    if (!is_array($manifest)) return true;
                    return array_key_exists($table, $manifest)
                        && (int) $pdo->query("SELECT count(*) FROM `" . $table . "`")->fetchColumn() === (int) $manifest[$table];
                };
                // A listing pairs a domain with a marketplace, so it's kept only when both of those came from the dump
                // too (a partial dump with listings but not domains could pair a buy link with another domain)
                $kept = array('marketplaces' => $shape_ok['marketplaces'] && $from_dump('marketplaces'));
                $kept['domain_listings'] = $shape_ok['domain_listings'] && $from_dump('domain_listings') && $kept['marketplaces']
                    && $from_dump('domains');
                // An offer belongs to a domain, so it's kept only when the domains came from the dump too (its marketplace
                // is cleared below when the marketplaces didn't)
                $kept['domain_offers'] = $shape_ok['domain_offers'] && $from_dump('domain_offers') && $from_dump('domains');
                // A ledger row belongs to a domain too, so it's kept only when the domains came from the dump (its
                // marketplace and offer links are cleared below when those didn't)
                $kept['domain_transactions'] = $shape_ok['domain_transactions'] && $from_dump('domain_transactions')
                    && $from_dump('domains');
                if (!self::writeResult($result + array('investing_kept' => $kept))) {
                    throw new \RuntimeException("The restore's clean-up decision couldn't be saved in the temp folder");
                }
            }
        } else {
            $kept = array('marketplaces' => true, 'domain_listings' => false, 'domain_offers' => false,
                'domain_transactions' => false);
        }

        $notices = array();
        if ($decisions_cleared > 0) {
            $notices[] = sprintf(ngettext("%s domain's renewal decision couldn't be restored with its expiry date, so it's Undecided. Choose again on Renew or Drop.",
                "%s domains' renewal decisions couldn't be restored with their expiry dates, so they're Undecided. Choose again on Renew or Drop.",
                $decisions_cleared), number_format($decisions_cleared));
        }
        foreach (array_keys(self::INVESTING_TABLE_SHAPES) as $table) {
            if (!$shape_ok[$table]) {
                $pdo->exec("DROP TABLE IF EXISTS `" . $table . "`");
                $pdo->exec(DomainInvesting::tableSql($table));
            } elseif (!$kept[$table]) {
                $pdo->exec("DELETE FROM `" . $table . "`");
            }
        }
        if (!$shape_ok['marketplaces'] || !$kept['marketplaces']) {
            $notices[] = _("The marketplaces couldn't be restored, so the Marketplaces list is empty, and no domain is listed on one. Add them again under Assets -> Marketplaces.");
        } elseif (!$shape_ok['domain_listings'] || !$kept['domain_listings']) {
            $notices[] = _("The domains' marketplace listings couldn't be restored, so no domain is listed on a marketplace. List them again on each domain's edit page or with the Bulk Updater.");
        }
        if (!$shape_ok['domain_offers'] || !$kept['domain_offers']) {
            $notices[] = _("The domains' offers couldn't be restored, so no domain has any offers or inquiries. Add them again on each domain's edit page.");
        } elseif (!$shape_ok['marketplaces'] || !$kept['marketplaces']) {
            // The kept offers' marketplace ids may name the overwritten database's marketplaces
            $cleared = $pdo->exec("UPDATE domain_offers SET marketplace_id = 0 WHERE marketplace_id <> 0");
            if ($cleared > 0) {
                $notices[] = _("The offers' marketplaces couldn't be restored, so every offer is shown as Direct. Change them on each offer's page if needed.");
            }
        }

        if (!$shape_ok['domain_transactions'] || !$kept['domain_transactions']) {
            $notices[] = _("The domains' Profit and Loss entries couldn't be restored, so no domain has any. Add them again on each domain's edit page.");
        } else {
            // The kept rows' marketplace and offer ids may name the overwritten database's rows
            $cleared = 0;
            if (!$shape_ok['marketplaces'] || !$kept['marketplaces']) {
                $cleared += $pdo->exec("UPDATE domain_transactions SET marketplace_id = 0 WHERE marketplace_id <> 0");
            }
            if (!$shape_ok['domain_offers'] || !$kept['domain_offers']) {
                $cleared += $pdo->exec("UPDATE domain_transactions SET offer_id = 0 WHERE offer_id <> 0");
            }
            if ($cleared > 0) {
                $notices[] = _("Some Profit and Loss entries' marketplaces or offers couldn't be restored, so they were cleared from those entries. Check them on each domain's edit page if needed.");
            }
        }

        // Listings whose domain or marketplace no longer exists
        if (in_array('domains', $tables, true)) {
            $pdo->exec("
                DELETE FROM domain_listings
                WHERE NOT EXISTS (SELECT 1 FROM domains AS d WHERE d.id = domain_listings.domain_id)
                   OR NOT EXISTS (SELECT 1 FROM marketplaces AS m WHERE m.id = domain_listings.marketplace_id)");
            // Offers whose domain no longer exists, and an offer whose marketplace no longer exists is kept as Direct
            $pdo->exec("
                DELETE FROM domain_offers
                WHERE NOT EXISTS (SELECT 1 FROM domains AS d WHERE d.id = domain_offers.domain_id)");
            // Ledger rows whose domain no longer exists
            $pdo->exec("
                DELETE FROM domain_transactions
                WHERE NOT EXISTS (SELECT 1 FROM domains AS d WHERE d.id = domain_transactions.domain_id)");
        }
        // A ledger row's links that no longer name a row of its own domain: its marketplace, its offer (only a link to
        // its own domain's offer is kept), and a Sale's period (a Purchase row of the same domain)
        $pdo->exec("
            UPDATE domain_transactions
            SET marketplace_id = 0
            WHERE marketplace_id <> 0
              AND NOT EXISTS (SELECT 1 FROM marketplaces AS m WHERE m.id = domain_transactions.marketplace_id)");
        $pdo->exec("
            UPDATE domain_transactions
            SET offer_id = 0
            WHERE offer_id <> 0
              AND NOT EXISTS (SELECT 1 FROM domain_offers AS o WHERE o.id = domain_transactions.offer_id
                  AND o.domain_id = domain_transactions.domain_id)");
        $pdo->exec("
            UPDATE domain_transactions AS dt
            LEFT JOIN domain_transactions AS p ON p.id = dt.period_id AND p.domain_id = dt.domain_id AND p.type = '"
                . DomainLedger::TYPE_PURCHASE . "'
            SET dt.period_id = 0
            WHERE dt.period_id <> 0
              AND p.id IS NULL");
        $pdo->exec("
            UPDATE domain_offers
            SET marketplace_id = 0
            WHERE marketplace_id <> 0
              AND NOT EXISTS (SELECT 1 FROM marketplaces AS m WHERE m.id = domain_offers.marketplace_id)");

        DomainInvesting::resetAvailable();
        return $notices;
    }

    /*
     * The Sign-in Log after any restore (see SignInLog), before anyone can sign in again. The restore only runs the
     * backup's own statements, so a backup without the table would leave the replaced database's rows, whose user ids
     * could point at other accounts. The restored table is kept only when the restore's verdict found the backup complete
     * (decidedReason() is ''), the import finished, the dump created the table and its manifest has an entry for it, the
     * table has every column SignInLog::tableSql() makes, and its row count matches the manifest. The decision is saved in
     * the restore's result ('log_kept') before anything changes, so a retry makes the same choice. With no result at all
     * (Finish Restore after an interruption before the importer saved it), the log is always discarded. A discarded log
     * is dropped, and created empty only when the restored version has it (an older one gets it from the upgrade). A kept
     * log loses every row past the retention setting, so an old backup can't bring back entries past it: pruned in place
     * when its definition is SignInLog::tableSql()'s (as a backup DomainMOD made always is), or otherwise rebuilt (see
     * rebuildSignInLog()), so a hand-edited table can't stop new rows being written. A rebuild that fails keeps the
     * imported table and throws, so Finish Restore can retry the step.
     */
    public static function signInLogCleanup(\PDO $pdo, $restore_id)
    {
        $result = self::readResult($restore_id, true);
        if ($result !== null && array_key_exists('log_kept', $result)) {
            $kept = (bool) $result['log_kept'];
        } elseif ($result !== null) {
            $columns = self::tableColumns($pdo, $GLOBALS['dbname'] ?? '');
            $reason = self::decidedReason($result, function () use ($pdo, $result, $columns) {
                return self::reason($pdo, $result, $columns);
            });
            $manifest = $result['manifest'] ?? null;
            $kept = $reason === '' && !empty($result['import_ok'])
                && in_array('sign_in_log', (array) ($result['tables'] ?? array()), true)
                && is_array($manifest) && array_key_exists('sign_in_log', $manifest)
                && isset($columns['sign_in_log']) && !array_diff(SignInLog::COLUMNS, $columns['sign_in_log']);
            if ($kept) {
                $kept = (int) $pdo->query("SELECT count(*) FROM `sign_in_log`")->fetchColumn() === (int) $manifest['sign_in_log'];
            }
            if (!self::writeResult($result + array('log_kept' => $kept))) {
                throw new \RuntimeException("The restore's clean-up decision couldn't be saved in the temp folder");
            }
        } else {
            $kept = false;
        }

        $version = self::restoredVersion($pdo);
        $has_log = $version !== null && version_compare($version, SignInLog::AVAILABLE_FROM, '>=');
        SignInLog::resetAvailable();
        // Leftovers from an interrupted run (a rebuild stopped after its swap leaves the unpruned rows in sign_in_log_old)
        $pdo->exec("DROP TABLE IF EXISTS `sign_in_log_check`");
        $pdo->exec("DROP TABLE IF EXISTS `sign_in_log_rebuild`");
        $pdo->exec("DROP TABLE IF EXISTS `sign_in_log_old`");
        if ($kept && $has_log) {
            if (self::signInLogMatches($pdo)) {
                // (a retention setting that can't be read removes nothing, rather than guessing)
                $days = SignInLog::retentionDays($pdo, null);
                if ($days !== null) {
                    $stmt = $pdo->prepare("DELETE FROM sign_in_log WHERE last_time < :cutoff");
                    $stmt->bindValue('cutoff', SignInLog::stamp(time() - $days * 86400), \PDO::PARAM_STR);
                    $stmt->execute();
                }
            } else {
                self::rebuildSignInLog($pdo);
            }
        }
        if (!$kept) {
            $pdo->exec("DROP TABLE IF EXISTS `sign_in_log`");
            if ($has_log) $pdo->exec(SignInLog::tableSql());
        }
        SignInLog::resetAvailable();
    }

    // The columns' definitions of $table (type, nullability, default, and extra, in order), from INFORMATION_SCHEMA
    protected static function columnDefinitions(\PDO $pdo, $table)
    {
        $stmt = $pdo->prepare("
            SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table_name
            ORDER BY ORDINAL_POSITION");
        $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_NUM);
        $stmt->closeCursor();
        return $rows;
    }

    // The indexes of $table (name, uniqueness, and columns, in order), from INFORMATION_SCHEMA
    protected static function indexDefinitions(\PDO $pdo, $table)
    {
        $stmt = $pdo->prepare("
            SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE
            FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table_name
            ORDER BY INDEX_NAME, SEQ_IN_INDEX");
        $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_NUM);
        $stmt->closeCursor();
        return $rows;
    }

    // The storage engine of $table, from INFORMATION_SCHEMA
    protected static function tableEngine(\PDO $pdo, $table)
    {
        $stmt = $pdo->prepare("
            SELECT ENGINE
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table_name");
        $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
        $stmt->execute();
        $engine = $stmt->fetchColumn();
        $stmt->closeCursor();
        return is_string($engine) ? strtolower($engine) : '';
    }

    // Whether the restored sign_in_log's columns, indexes, and storage engine are defined as SignInLog::tableSql() defines
    // them (compared with an empty sign_in_log_check made from it, then dropped)
    protected static function signInLogMatches(\PDO $pdo)
    {
        $pdo->exec("DROP TABLE IF EXISTS `sign_in_log_check`");
        $pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS `sign_in_log`', 'CREATE TABLE `sign_in_log_check`', SignInLog::tableSql()));
        try {
            return self::columnDefinitions($pdo, 'sign_in_log') === self::columnDefinitions($pdo, 'sign_in_log_check')
                && self::indexDefinitions($pdo, 'sign_in_log') === self::indexDefinitions($pdo, 'sign_in_log_check')
                && self::tableEngine($pdo, 'sign_in_log') === self::tableEngine($pdo, 'sign_in_log_check');
        } finally {
            $pdo->exec("DROP TABLE IF EXISTS `sign_in_log_check`");
        }
    }

    /*
     * A kept Sign-in Log's rows within the retention setting (every row when it can't be read), copied into
     * sign_in_log_rebuild (made from SignInLog::tableSql()), which is swapped in with one RENAME TABLE before the old table
     * is dropped. Leftovers from an interrupted run are dropped first, so a retry starts over (the swap is atomic, so
     * sign_in_log is always there).
     */
    protected static function rebuildSignInLog(\PDO $pdo)
    {
        $pdo->exec("DROP TABLE IF EXISTS `sign_in_log_rebuild`");
        $pdo->exec("DROP TABLE IF EXISTS `sign_in_log_old`");
        $pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS `sign_in_log`', 'CREATE TABLE `sign_in_log_rebuild`', SignInLog::tableSql()));
        $columns = '`' . implode('`, `', SignInLog::COLUMNS) . '`';
        // (a retention setting that can't be read copies every row, rather than guessing)
        $days = SignInLog::retentionDays($pdo, null);
        $stmt = $pdo->prepare("
            INSERT INTO `sign_in_log_rebuild` (" . $columns . ")
            SELECT " . $columns . "
            FROM `sign_in_log`" . ($days !== null ? "
            WHERE last_time >= :cutoff" : ''));
        if ($days !== null) $stmt->bindValue('cutoff', SignInLog::stamp(time() - $days * 86400), \PDO::PARAM_STR);
        $stmt->execute();
        $pdo->exec("RENAME TABLE `sign_in_log` TO `sign_in_log_old`, `sign_in_log_rebuild` TO `sign_in_log`");
        $pdo->exec("DROP TABLE `sign_in_log_old`");
    }

    /*
     * The sign-in limits after any restore (see SignInLimit): no lock from before the restore survives it. The table is
     * always dropped and, when the restored version has it, created again empty from SignInLimit::tableSql(), whatever
     * the dump held (a missing table, or one with another definition), so the limits find the table they expect. The
     * limits' keying secret (settings.sign_in_limit_key) is added when it's missing and filled when it isn't 64
     * lowercase hexadecimal characters, so a damaged key can't leave every check failing open. Running it twice changes
     * nothing more.
     */
    public static function signInLimitsCleanup(\PDO $pdo)
    {
        $pdo->exec("DROP TABLE IF EXISTS `sign_in_limits`");
        $version = self::restoredVersion($pdo);
        if ($version !== null && version_compare($version, SignInLimit::AVAILABLE_FROM, '>=')) {
            $pdo->exec(SignInLimit::tableSql());
            $stmt = $pdo->query("
                SELECT COUNT(*)
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'settings'
                  AND COLUMN_NAME = 'sign_in_limit_key'");
            $key_exists = (int) $stmt->fetchColumn() > 0;
            $stmt->closeCursor();
            if (!$key_exists) {
                $pdo->exec("ALTER TABLE `settings` ADD `sign_in_limit_key` CHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL DEFAULT ''");
            }
            $stmt = $pdo->prepare("
                UPDATE settings
                SET sign_in_limit_key = :sign_in_limit_key
                WHERE sign_in_limit_key IS NULL
                   OR sign_in_limit_key NOT REGEXP '^[0-9a-f]{64}$'");
            $stmt->bindValue('sign_in_limit_key', bin2hex(random_bytes(32)), \PDO::PARAM_STR);
            $stmt->execute();
        }
        SignInLimit::resetAvailable();
    }

    /*
     * The calendar feeds after any restore (see CalendarFeed): no feed from before the restore survives it, so a leaked
     * address that was reset or turned off after the backup was taken can't start working again. The table is always
     * dropped and, when the restored version has it, created again empty from CalendarFeed::tableSql(), whatever the
     * dump held (rows from a hand-edited dump, or another definition). When the restored version has feeds and settings
     * has no allow_calendar_feeds column (a hand-edited dump), it's added with its default, off. A column that's there
     * keeps its restored value. Running it twice changes nothing more.
     */
    public static function calendarFeedsCleanup(\PDO $pdo)
    {
        $pdo->exec("DROP TABLE IF EXISTS `calendar_feeds`");
        $version = self::restoredVersion($pdo);
        if ($version !== null && version_compare($version, CalendarFeed::AVAILABLE_FROM, '>=')) {
            $pdo->exec(CalendarFeed::tableSql());
            $stmt = $pdo->query("
                SELECT COUNT(*)
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'settings'
                  AND COLUMN_NAME = 'allow_calendar_feeds'");
            $setting_exists = (int) $stmt->fetchColumn() > 0;
            $stmt->closeCursor();
            if (!$setting_exists) {
                $pdo->exec("ALTER TABLE `settings` ADD `allow_calendar_feeds` TINYINT(1) NOT NULL DEFAULT '0'");
            }
        }
        CalendarFeed::resetAvailable();
    }

    /*
     * The Task Scheduler's result columns after a restore of a 5.01.0 or later database (an older one is left to the next
     * Upgrade Database, and Scheduler::hasTaskResults() is false until then). An import that died part-way can leave a
     * restored 5.0.0-shaped scheduler, settings, or user_settings table beside a 5.01.0 settings row, so each column in
     * Scheduler::TASK_RESULT_COLUMNS that's missing from a table that's there is added with its default (no result, no
     * failures, no attempt, no day sent, and no pause), as a new install has it. A column that's there keeps its restored
     * value. Running it twice changes nothing more. A database error throws, as the other recovery steps' errors do.
     */
    public static function schedulerResultsCleanup(\PDO $pdo)
    {
        $version = self::restoredVersion($pdo);
        if ($version === null || version_compare($version, Scheduler::TASK_RESULTS_DB_VERSION, '<')) return;

        $tables = array_map('strtolower', $pdo->query("
            SELECT TABLE_NAME
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('scheduler', 'settings', 'user_settings')")->fetchAll(\PDO::FETCH_COLUMN));

        foreach (Scheduler::TASK_RESULT_COLUMNS as $task_result_column) {
            list($table, $column, $definition) = $task_result_column;
            if (!in_array($table, $tables, true) || self::columnShape($pdo, $table, $column) !== null) continue;
            $pdo->exec("ALTER TABLE `" . $table . "` ADD `" . $column . "` " . $definition);
        }
    }

    /*
     * Subdomains after any restore (see Subdomains). Every decision is made from the import result and the manifest
     * before any row changes, and saved in the restore's result, so a retry makes the same choice:
     *
     * - Pending Find Missing SSL Certificates jobs, whatever version was restored: every unfinished or retryable SSL
     *   Queue row with bound_domain_id set, or with created_by 0 (only the task queues rows with no user), is finished
     *   as restore_cancelled, a final state Retry Failed never reopens, since its target may belong to the overwritten
     *   database. The task looks the domains and subdomains up again.
     * - A restore of a database below 5.0.0 leaves the subdomain tables alone (Subdomains::isAvailable() is false, and
     *   the next Upgrade Database drops and creates them).
     * - From 5.0.0: the five columns are added, empty, where they're missing. subdomains and subdomain_hosting_services
     *   are each kept only when the import succeeded, the dump created them and every table their rows point at, and
     *   their manifest row counts match (or the dump had no manifest), and otherwise emptied (a table without its columns
     *   is created again empty), with administrators told. A subdomain's ip_id is kept only when ip_addresses came from
     *   the dump too and the address exists, and is otherwise set to 0. Certificates keep their subdomain_id only when
     *   ssl_certs, subdomains, and domains all came from the dump and the subdomain's parent is the certificate's domain.
     *   ssl_find_subdomain_status is created again empty. Rows pointing at a missing domain, subdomain, or service go.
     */
    public static function subdomainsCleanup(\PDO $pdo, $restore_id)
    {
        $notices = array();
        $stmt = $pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('subdomains', 'subdomain_hosting_services', 'ssl_find_subdomain_status', 'ssl_certs', 'ssl_queue',
                                 'ssl_queue_history', 'domains', 'hosting_services', 'ip_addresses')");
        $columns = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $columns[$row[0]][] = strtolower($row[1]);
        $stmt->closeCursor();

        // Pending Find jobs, whatever version was restored
        if (isset($columns['ssl_queue']) && in_array('created_by', $columns['ssl_queue'], true)) {
            $bound = in_array('bound_domain_id', $columns['ssl_queue'], true) ? "bound_domain_id > 0 OR " : '';
            $pdo->exec("
                UPDATE ssl_queue
                SET finished = '1', failed = '1', processing = '0', message = 'restore_cancelled'
                WHERE (" . $bound . "created_by = 0)
                  AND NOT (finished = '1' AND failed = '0')
                  AND NOT (finished = '1' AND message IN ('stale_choice', 'restore_cancelled'))");
        }

        $version = self::restoredVersion($pdo);
        if ($version === null || version_compare($version, Subdomains::AVAILABLE_FROM, '<')) {
            Subdomains::forgetAvailability();
            return $notices;
        }

        // The decisions, made once from the import result and the manifest, and saved
        $result = self::readResult($restore_id, true);
        if ($result !== null && array_key_exists('subdomains_kept', $result)) {
            $decisions = (array) $result['subdomains_kept'];
        } else {
            // With no import result (a restore that stopped before it saved one), the tables can't be shown to have come
            // from the dump, so nothing in them is kept
            $from_dump = function ($table) use ($result, $pdo, $columns) {
                if ($result === null) return false;
                if (empty($result['import_ok']) || !in_array($table, (array) ($result['tables'] ?? array()), true) || !isset($columns[$table])) return false;
                $manifest = $result['manifest'] ?? null;
                if (!is_array($manifest)) return true;
                return array_key_exists($table, $manifest)
                    && (int) $pdo->query("SELECT count(*) FROM `" . $table . "`")->fetchColumn() === (int) $manifest[$table];
            };
            $decisions = array(
                'subdomains' => $from_dump('subdomains') && $from_dump('domains'),
                'links' => $from_dump('subdomain_hosting_services') && $from_dump('subdomains') && $from_dump('domains') && $from_dump('hosting_services'),
                'ips' => $from_dump('ip_addresses'),
                'certificates' => $from_dump('ssl_certs') && $from_dump('subdomains') && $from_dump('domains'));
            if ($result !== null && !self::writeResult($result + array('subdomains_kept' => $decisions))) {
                throw new \RuntimeException("The restore's clean-up decision couldn't be saved in the temp folder");
            }
        }

        // The tables, created again empty when their shape is wrong, and emptied when they weren't kept
        $shapes = array('subdomains' => array(Subdomains::TABLE_COLUMNS, Subdomains::tableSql(), 'subdomains'),
            'subdomain_hosting_services' => array(SubdomainHostingLinks::TABLE_COLUMNS, SubdomainHostingLinks::tableSql(), 'links'));
        foreach ($shapes as $table => $shape) {
            if (!isset($columns[$table]) || array_diff($shape[0], $columns[$table])) {
                $pdo->exec("DROP TABLE IF EXISTS `" . $table . "`");
                $pdo->exec($shape[1]);
                if (!empty($decisions[$shape[2]])) $notices[] = _("The subdomains couldn't be restored completely. Check them in the Subdomains list.");
            } elseif (empty($decisions[$shape[2]])) {
                $pdo->exec("TRUNCATE TABLE `" . $table . "`");
            }
        }
        if (empty($decisions['subdomains'])) {
            $notices[] = _("The subdomains couldn't be restored, so there are none. Add them again in the Subdomains list.");
        } elseif (empty($decisions['links'])) {
            $notices[] = _("The subdomains' hosting services couldn't be restored, so no subdomain is linked to a hosting service. Link them again on each subdomain's page.");
        }
        $pdo->exec("DROP TABLE IF EXISTS `ssl_find_subdomain_status`");
        $pdo->exec(SslFind::subdomainTableSql());
        Subdomains::addColumns($pdo);

        // Rows pointing at something that's gone, each step only on the tables the import left (one that died part-way
        // can leave a table missing, and a missing parent table means no row can point at it)
        $has = function ($table, $column = 'id') use ($columns) {
            return in_array($column, $columns[$table] ?? array(), true);
        };
        $pdo->exec($has('domains') ? "DELETE FROM subdomains WHERE NOT EXISTS (SELECT 1 FROM domains AS d WHERE d.id = subdomains.domain_id)"
            : "TRUNCATE TABLE `subdomains`");
        $pdo->exec($has('hosting_services') ? "
            DELETE FROM subdomain_hosting_services
            WHERE NOT EXISTS (SELECT 1 FROM subdomains AS s WHERE s.id = subdomain_hosting_services.subdomain_id)
               OR NOT EXISTS (SELECT 1 FROM hosting_services AS hs WHERE hs.id = subdomain_hosting_services.service_id)"
            : "TRUNCATE TABLE `subdomain_hosting_services`");
        $ip_count = $pdo->exec(empty($decisions['ips']) || !$has('ip_addresses') ? "UPDATE subdomains SET ip_id = 0 WHERE ip_id <> 0"
            : "UPDATE subdomains SET ip_id = 0 WHERE ip_id <> 0 AND NOT EXISTS (SELECT 1 FROM ip_addresses AS ip WHERE ip.id = subdomains.ip_id)");
        if ($ip_count > 0) $notices[] = _("Some subdomains' IP addresses couldn't be restored, so they have none. Choose them again on each subdomain's page.");
        $cert_count = 0;
        if ($has('ssl_certs', 'subdomain_id')) {
            $cert_count = $pdo->exec(empty($decisions['certificates']) ? "UPDATE ssl_certs SET subdomain_id = 0 WHERE subdomain_id <> 0"
                : "UPDATE ssl_certs SET subdomain_id = 0 WHERE subdomain_id <> 0 AND NOT EXISTS (SELECT 1 FROM subdomains AS s
                    WHERE s.id = ssl_certs.subdomain_id AND s.domain_id = ssl_certs.domain_id)");
        }
        if ($cert_count > 0) $notices[] = _("Some SSL certificates' subdomains couldn't be restored, so they have none. Choose them again on each certificate's page.");

        Subdomains::forgetAvailability();
        return $notices;
    }

    /*
     * Single sign-on after any restore (see .data/plans/SSO-PLAN.local.md, "Restores"). The decision is made once, from
     * the import result, the manifest, and both tables' shape, before any row changes, and saved in the restore's
     * result, so a retry makes the same choice: sso_providers and user_identities are kept only when the import
     * succeeded, the dump created both of them and users, their manifest row counts match (or the dump had no manifest),
     * sso_providers holds exactly one row, with id 1, and both tables have the right shape. Otherwise both are emptied (a
     * table with the wrong shape is created again empty), so a restore never keeps a provider or links the backup didn't
     * have, or ones left over from before the restore. On every run the provider row is seeded again, turned off,
     * whenever the table is empty. Kept tables lose their stale links. Every outstanding link code is cleared either way.
     * Then, for a restored 5.0.0 or later, the users and settings columns are added where they're missing.
     */
    public static function ssoCleanup(\PDO $pdo, $restore_id)
    {
        $notices = array();
        $stmt = $pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, EXTRA, COLUMN_KEY
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('sso_providers', 'user_identities', 'users')");
        $columns = array();
        $types = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) {
            $columns[$row[0]][] = strtolower($row[1]);
            $types[$row[0] . '.' . strtolower($row[1])] = array(strtolower((string) $row[2]), strtolower((string) $row[3]), strtoupper((string) $row[4]));
        }
        $stmt->closeCursor();

        $result = self::readResult($restore_id, true);
        if ($result !== null && array_key_exists('sso_kept', $result)) {
            $kept = (bool) $result['sso_kept'];
        } else {
            $shapes_ok = self::ssoShapesOk($pdo, $columns, $types);
            $from_dump = function ($table) use ($result, $pdo, $columns) {
                if ($result === null) return false;
                if (empty($result['import_ok']) || !in_array($table, (array) ($result['tables'] ?? array()), true) || !isset($columns[$table])) return false;
                $manifest = $result['manifest'] ?? null;
                if (!is_array($manifest)) return true;
                return array_key_exists($table, $manifest)
                    && (int) $pdo->query("SELECT count(*) FROM `" . $table . "`")->fetchColumn() === (int) $manifest[$table];
            };
            $kept = $shapes_ok && $from_dump('sso_providers') && $from_dump('user_identities') && $from_dump('users');
            if ($kept) {
                $ids = $pdo->query("SELECT id FROM sso_providers ORDER BY id LIMIT 2")->fetchAll(\PDO::FETCH_COLUMN);
                $kept = count($ids) === 1 && (int) $ids[0] === Sso::PROVIDER_ID;
            }
            if ($result !== null && !self::writeResult($result + array('sso_kept' => $kept))) {
                throw new \RuntimeException("The restore's clean-up decision couldn't be saved in the temp folder");
            }
        }

        // Kept or dropped together: a table with the wrong shape is created again, and both are emptied
        if (!$kept) {
            $tables = Sso::tableSql();
            foreach (array('user_identities', 'sso_providers') as $table) {
                if (!self::ssoTableShapeOk($pdo, $table, $columns, $types)) {
                    $pdo->exec("DROP TABLE IF EXISTS `" . $table . "`");
                    $pdo->exec($tables[$table]);
                } else {
                    $pdo->exec("DELETE FROM `" . $table . "`");
                }
            }
        }

        // On every run: the provider's row, turned off, when the table is empty (a stop between rebuilding and seeding)
        $pdo->beginTransaction();
        try {
            Sso::seedProvider($pdo);
            $has_key = in_array('identity_key', $columns['users'] ?? array(), true);
            if ($kept && isset($columns['users'])) {
                // Stale links (a user that's gone, or a user_key that doesn't match), or every link without identity_key
                $pdo->exec($has_key ? "
                    DELETE FROM user_identities
                    WHERE NOT EXISTS (SELECT 1 FROM users AS u WHERE u.id = user_identities.user_id AND u.identity_key <> ''
                        AND BINARY u.identity_key = BINARY user_identities.user_key)" : "DELETE FROM user_identities");
            } elseif ($kept) {
                $pdo->exec("DELETE FROM user_identities");
            }
            // Every outstanding link code, so a restore can't bring a spent code back
            if (in_array('sso_link_code_hash', $columns['users'] ?? array(), true) && in_array('sso_link_code_until', $columns['users'] ?? array(), true)) {
                $pdo->exec("UPDATE users SET sso_link_code_hash = '', sso_link_code_until = '" . Sso::NEVER . "' WHERE sso_link_code_hash <> ''");
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $version = self::restoredVersion($pdo);
        if ($version !== null && version_compare($version, Sso::AVAILABLE_FROM, '>=')) {
            Sso::addColumns($pdo);
            if (!$kept) $notices[] = _('Single sign-on was turned off by the restore. Set it up again on Administration -> Single Sign-On.');
        }
        Sso::forgetAvailability();
        return $notices;
    }

    // Whether both single sign-on tables have the right shape (see ssoTableShapeOk())
    protected static function ssoShapesOk(\PDO $pdo, array $columns, array $types)
    {
        return self::ssoTableShapeOk($pdo, 'sso_providers', $columns, $types) && self::ssoTableShapeOk($pdo, 'user_identities', $columns, $types);
    }

    /*
     * A single sign-on table's shape: every column this version creates, the InnoDB engine (its writes rely on rolling
     * back with the other tables), and for user_identities an AUTO_INCREMENT primary key id, issuer and subject as
     * VARBINARY(255), and its two unique keys, (issuer, subject) and (issuer, user_id), so a restored table that would let
     * one identity reach two users is never kept
     */
    protected static function ssoTableShapeOk(\PDO $pdo, $table, array $columns, array $types)
    {
        $expected = $table === 'sso_providers' ? Sso::PROVIDER_COLUMNS : Sso::IDENTITY_COLUMNS;
        if (!isset($columns[$table]) || array_diff($expected, $columns[$table])) return false;
        $stmt = $pdo->prepare("
            SELECT ENGINE
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table_name");
        $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
        $stmt->execute();
        $engine = strtolower((string) $stmt->fetchColumn());
        $stmt->closeCursor();
        if ($engine !== 'innodb') return false;
        if ($table === 'sso_providers') return true;

        if (($types['user_identities.id'][2] ?? '') !== 'PRI' || strpos($types['user_identities.id'][1] ?? '', 'auto_increment') === false) return false;
        foreach (array('issuer', 'subject') as $column) {
            if (($types['user_identities.' . $column][0] ?? '') !== 'varbinary(255)') return false;
        }
        $stmt = $pdo->query("
            SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
            FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'user_identities'
              AND NON_UNIQUE = 0
            GROUP BY INDEX_NAME");
        $unique = array_map('strtolower', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $stmt->closeCursor();
        return in_array('issuer,subject', $unique, true) && in_array('issuer,user_id', $unique, true);
    }

    /*
     * The Watch List after a restore of a 4.27.0 or later database (an older one leaves watch_domains alone: the next
     * Upgrade Database empties it, and WatchList::isAvailable() is false until then). A missing watch_domains (a
     * restore that failed part-way) is created empty, so no page or task queries a missing table. One that's there is
     * emptied unless the verdict says the dump was complete, its import succeeded, and it held watch_domains, since
     * otherwise its rows may be the overwritten install's, which the task would go on looking up. Then the Check Watch
     * List task is added when the restored scheduler has none, leaving an existing one, enabled or not, as it is. Without a scheduler table (an import that died part-way), that step is
     * skipped.
     */
    public static function watchCleanup(\PDO $pdo, $restore_id)
    {
        $version = self::restoredVersion($pdo);
        if ($version === null || version_compare($version, WatchList::AVAILABLE_FROM, '<')) return;

        $stmt = $pdo->query("
            SELECT TABLE_NAME
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('watch_domains', 'scheduler')");
        $tables = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $stmt->closeCursor();

        // Read strictly, as the Change History's check does: a verdict that can't be read leaves the flag for a later
        // recovery rather than emptying a table that may have been restored in full
        $result = self::readResult($restore_id, true);
        $replaced = is_array($result) && !empty($result['complete']) && !empty($result['import_ok'])
            && in_array('watch_domains', (array) ($result['tables'] ?? array()), true);

        if (!in_array('watch_domains', $tables, true)) {
            $pdo->exec(WatchList::tableSql());
        } elseif (!$replaced) {
            $pdo->exec("TRUNCATE TABLE `watch_domains`");
        }

        if (in_array('scheduler', $tables, true)) {
            $exists = (int) $pdo->query("SELECT count(*) FROM scheduler WHERE slug = 'watch-list'")->fetchColumn() > 0;
            if (!$exists) {
                $stmt = $pdo->prepare("
                    INSERT INTO scheduler
                    (`name`, description, `interval`, expression, slug, sort_order, is_running, active, `timezone`, next_run,
                     insert_time)
                     VALUES
                    ('Check Watch List', :description, 'Every 10 Minutes', '*/10 * * * *', 'watch-list', '130', '0', '1',
                     'UTC', :next_run, :insert_time)");
                $stmt->bindValue('description', WatchList::TASK_DESCRIPTION, \PDO::PARAM_STR);
                $stmt->bindValue('next_run', (new Scheduler())->getNextRun('*/10 * * * *', 'UTC'), \PDO::PARAM_STR);
                $stmt->bindValue('insert_time', gmdate('Y-m-d H:i:s'), \PDO::PARAM_STR);
                $stmt->execute();
            }
        }

        WatchList::resetAvailable();
    }

    /*
     * The Refresh Domains task after a restore of a 4.27.0 or later database (an older one leaves domain_refresh_status
     * alone: the next Upgrade Database drops and creates it, and DomainRefresh::scheduleAvailable() is false until then).
     * A missing domain_refresh_status, or one without every column this version creates, is created again empty. One
     * that's there is emptied unless the Change History's check kept the restored history (a full backup whose manifest
     * row counts match, domain_refresh_status and domains included, and an import that succeeded), since otherwise its
     * rows may name another portfolio's domains (emptying only means every domain is checked again from the start).
     * Then the task's scheduler row is added, off, when the restored scheduler has none (skipped without a scheduler
     * table), and unless the history was kept, an existing one is turned off, so a restore that stopped part-way can't
     * leave the task checking a portfolio that isn't the one restored. The decision is the one historyCleanup() saved
     * under the restore id (see historyKept()), so a retry after a crash makes the same choice.
     */
    public static function refreshCleanup(\PDO $pdo, $restore_id)
    {
        $version = self::restoredVersion($pdo);
        if ($version === null || version_compare($version, DomainRefresh::AVAILABLE_FROM, '<')) return;

        $kept = self::historyKept($pdo, $restore_id);

        $stmt = $pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('domain_refresh_status', 'scheduler')");
        $columns = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $columns[$row[0]][] = strtolower($row[1]);
        $stmt->closeCursor();

        if (!isset($columns['domain_refresh_status']) || array_diff(DomainRefresh::STATUS_COLUMNS, $columns['domain_refresh_status'])) {
            $pdo->exec("DROP TABLE IF EXISTS `domain_refresh_status`");
            $pdo->exec(DomainRefresh::tableSql());
        } elseif (!$kept) {
            $pdo->exec("TRUNCATE TABLE `domain_refresh_status`");
        }

        if (isset($columns['scheduler'])) {
            $exists = (int) $pdo->query("SELECT count(*) FROM scheduler WHERE slug = 'domain-refresh'")->fetchColumn() > 0;
            if (!$exists) {
                $stmt = $pdo->prepare("
                    INSERT INTO scheduler
                    (`name`, description, `interval`, expression, slug, sort_order, is_running, active, `timezone`, next_run,
                     insert_time)
                     VALUES
                    (:name, :description, 'Every 10 Minutes', '*/10 * * * *', 'domain-refresh', '120', '0', '0', 'UTC',
                     :next_run, :insert_time)");
                $stmt->bindValue('name', DomainRefresh::TASK_NAME, \PDO::PARAM_STR);
                $stmt->bindValue('description', DomainRefresh::TASK_DESCRIPTION, \PDO::PARAM_STR);
                $stmt->bindValue('next_run', (new Scheduler())->getNextRun('*/10 * * * *', 'UTC'), \PDO::PARAM_STR);
                $stmt->bindValue('insert_time', gmdate('Y-m-d H:i:s'), \PDO::PARAM_STR);
                $stmt->execute();
            } elseif (!$kept) {
                $pdo->exec("UPDATE scheduler SET active = '0' WHERE slug = 'domain-refresh'");
            }
        }

        DomainRefresh::resetScheduleAvailable();
    }

    /*
     * The Refresh SSL Certificates task after a restore of a 5.0.0 or later database (an older one leaves
     * ssl_refresh_status alone: the next Upgrade Database drops and creates it), shaped like refreshCleanup(). A missing
     * ssl_refresh_status, or one without every column this version creates, is created again empty, and one that's
     * there is emptied unless the Change History's check kept the restored history, since otherwise its rows may name
     * other certificates (emptying only means every certificate is due). The task's scheduler row is added when the
     * restored scheduler has none, on, as a new install has it (skipped without a scheduler table). An existing row
     * keeps its switch, since the task only reads the certificates' own sites. The decision is the one historyCleanup()
     * saved, so a retry after a crash makes the same choice.
     */
    public static function sslRefreshCleanup(\PDO $pdo, $restore_id)
    {
        $version = self::restoredVersion($pdo);
        if ($version === null || version_compare($version, SslRefresh::AVAILABLE_FROM, '<')) return;

        $kept = self::historyKept($pdo, $restore_id);

        $stmt = $pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('ssl_refresh_status', 'scheduler')");
        $columns = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $columns[$row[0]][] = strtolower($row[1]);
        $stmt->closeCursor();

        if (!isset($columns['ssl_refresh_status']) || array_diff(SslRefresh::STATUS_COLUMNS, $columns['ssl_refresh_status'])) {
            $pdo->exec("DROP TABLE IF EXISTS `ssl_refresh_status`");
            $pdo->exec(SslRefresh::tableSql());
        } elseif (!$kept) {
            $pdo->exec("TRUNCATE TABLE `ssl_refresh_status`");
        }

        if (isset($columns['scheduler'])) {
            $exists = (int) $pdo->query("SELECT count(*) FROM scheduler WHERE slug = 'ssl-refresh'")->fetchColumn() > 0;
            if (!$exists) {
                $stmt = $pdo->prepare("
                    INSERT INTO scheduler
                    (`name`, description, `interval`, expression, slug, sort_order, is_running, active, `timezone`, next_run,
                     insert_time)
                     VALUES
                    (:name, :description, 'Every 10 Minutes', '*/10 * * * *', 'ssl-refresh', '125', '0', '1', 'UTC',
                     :next_run, :insert_time)");
                $stmt->bindValue('name', SslRefresh::TASK_NAME, \PDO::PARAM_STR);
                $stmt->bindValue('description', SslRefresh::TASK_DESCRIPTION, \PDO::PARAM_STR);
                $stmt->bindValue('next_run', (new Scheduler())->getNextRun('*/10 * * * *', 'UTC'), \PDO::PARAM_STR);
                $stmt->bindValue('insert_time', gmdate('Y-m-d H:i:s'), \PDO::PARAM_STR);
                $stmt->execute();
            }
        }

        SslRefresh::resetScheduleAvailable();
    }

    /*
     * Find Missing SSL Certificates after a restore. Whatever version the restored database reports, and whatever state
     * ssl_queue_history is in, a bound row in ssl_queue that isn't a finished success (an unfinished one, or a failed one
     * Retry Failed could reopen) is deleted unless the Change History's check kept the restored history, so a binding
     * from before the restore can never import into the restored portfolio, even when a restored domain has the same id
     * and name. For a 5.0.0 or later database: bound_domain_id is added to whichever queue table exists without it (a
     * missing table is left to the restore's handling of missing tables), a missing ssl_find_status, or one without
     * every column, is created again empty, one that's there is emptied unless the history was kept, and a missing task
     * row is added, off. The task is turned off whenever its table is created again or emptied, as refreshCleanup()
     * turns Refresh Domains off, so an old enabled row never starts looking up a restored portfolio by itself.
     */
    public static function sslFindCleanup(\PDO $pdo, $restore_id)
    {
        $kept = self::historyKept($pdo, $restore_id);

        $stmt = $pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('ssl_find_status', 'ssl_queue', 'ssl_queue_history', 'scheduler')");
        $columns = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $columns[$row[0]][] = strtolower($row[1]);
        $stmt->closeCursor();

        if (!$kept && in_array('bound_domain_id', $columns['ssl_queue'] ?? array(), true)) {
            $pdo->exec("
                DELETE FROM ssl_queue
                WHERE bound_domain_id > 0
                  AND NOT (finished = '1' AND failed = '0')");
        }

        $version = self::restoredVersion($pdo);
        if ($version === null || version_compare($version, SslFind::AVAILABLE_FROM, '<')) return;

        foreach (array('ssl_queue', 'ssl_queue_history') as $table) {
            if (isset($columns[$table]) && !in_array('bound_domain_id', $columns[$table], true)) {
                $pdo->exec("ALTER TABLE `" . $table . "` ADD `bound_domain_id` INT(10) UNSIGNED NOT NULL DEFAULT '0'");
            }
        }

        $reset = false;
        if (!isset($columns['ssl_find_status']) || array_diff(SslFind::STATUS_COLUMNS, $columns['ssl_find_status'])) {
            $pdo->exec("DROP TABLE IF EXISTS `ssl_find_status`");
            $pdo->exec(SslFind::tableSql());
            $reset = true;
        } elseif (!$kept) {
            $pdo->exec("TRUNCATE TABLE `ssl_find_status`");
            $reset = true;
        }

        if (isset($columns['scheduler'])) {
            $exists = (int) $pdo->query("SELECT count(*) FROM scheduler WHERE slug = 'ssl-find'")->fetchColumn() > 0;
            if (!$exists) {
                $stmt = $pdo->prepare("
                    INSERT INTO scheduler
                    (`name`, description, `interval`, expression, slug, sort_order, is_running, active, `timezone`, next_run,
                     insert_time)
                     VALUES
                    (:name, :description, 'Every 10 Minutes', '*/10 * * * *', 'ssl-find', '128', '0', '0', 'UTC',
                     :next_run, :insert_time)");
                $stmt->bindValue('name', SslFind::TASK_NAME, \PDO::PARAM_STR);
                $stmt->bindValue('description', SslFind::TASK_DESCRIPTION, \PDO::PARAM_STR);
                $stmt->bindValue('next_run', (new Scheduler())->getNextRun('*/10 * * * *', 'UTC'), \PDO::PARAM_STR);
                $stmt->bindValue('insert_time', gmdate('Y-m-d H:i:s'), \PDO::PARAM_STR);
                $stmt->execute();
            } elseif ($reset) {
                $pdo->exec("UPDATE scheduler SET active = '0' WHERE slug = 'ssl-find'");
            }
        }

        SslFind::resetReady();
        SslQueue::resetBoundColumns();
    }

    /*
     * Live DNS after a restore of a 4.27.0 or later database (an older one leaves domain_dns_check alone: the next Upgrade
     * Database drops and creates it, and LiveDns::isAvailable() is false until then). A missing domain_dns_check, one
     * without every column this version creates, or one with an extra column every insert here would fail on (no
     * default, and not nullable: a newer release's) is created again empty. One that's there is emptied unless the
     * Change History's check kept the restored history (see refreshCleanup()), since otherwise its rows may name other
     * domains or compare against assets the restore rolled back (emptying only means every domain shows Not checked until
     * its next Refresh). A user_settings without display_domain_live_dns gets it, since the database update that adds it
     * only runs from 4.26.0. The decision is the one historyCleanup() saved, so a retry after a crash makes the same one.
     */
    public static function liveDnsCleanup(\PDO $pdo, $restore_id)
    {
        $version = self::restoredVersion($pdo);
        if ($version === null || version_compare($version, LiveDns::AVAILABLE_FROM, '<')) return;

        $kept = self::historyKept($pdo, $restore_id);

        $stmt = $pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('domain_dns_check', 'user_settings')");
        $columns = array();
        $unwritable = false;
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) {
            $column = strtolower($row[1]);
            $columns[$row[0]][] = $column;
            if ($row[0] === 'domain_dns_check' && !in_array($column, LiveDns::TABLE_COLUMNS, true) && $row[2] === 'NO'
                && $row[3] === null && stripos((string) $row[4], 'auto_increment') === false) {
                $unwritable = true;
            }
        }
        $stmt->closeCursor();

        if (!isset($columns['domain_dns_check']) || array_diff(LiveDns::TABLE_COLUMNS, $columns['domain_dns_check'])
            || $unwritable) {
            $pdo->exec("DROP TABLE IF EXISTS `domain_dns_check`");
            $pdo->exec(LiveDns::tableSql());
        } elseif (!$kept) {
            $pdo->exec("TRUNCATE TABLE `domain_dns_check`");
        }

        if (isset($columns['user_settings']) && !in_array('display_domain_live_dns', $columns['user_settings'], true)) {
            $pdo->exec("
                ALTER TABLE `user_settings`
                ADD `display_domain_live_dns` TINYINT(1) NOT NULL DEFAULT '0'"
                . (in_array('display_domain_lock', $columns['user_settings'], true) ? " AFTER `display_domain_lock`" : ""));
        }

        LiveDns::resetAvailable();
    }

    /*
     * Domain health and redirect checks after a restore of a 5.01.0 or later database (an older one is left to the next
     * Upgrade Database, and DomainHealth::isAvailable() is false until then). Each step runs only when its parent table
     * is there, so an interrupted import never makes Finish Restore fail on every retry:
     * - domain_redirect_check is dropped and created again empty in its exact shape, since its results may describe the
     *   overwritten database (and a restored table may differ in ways the shape checks don't compare, such as a character
     *   set), so every redirect is checked again on the next runs,
     * - each new column (DomainHealth::COLUMN_SHAPES) that's missing is added with its default, and one restored in
     *   another shape is changed back, but only when every saved value fits: first to the expected type allowing NULL,
     *   then any NULL set to the default, then NOT NULL with the default, each step with strict mode on and only when
     *   the column isn't at that step's shape yet, so a retry resumes where an earlier attempt stopped. A column whose
     *   values don't fit, or that a step refuses for its data, is logged and left as it is (health stays unavailable
     *   until someone fixes it),
     * - and the Check Redirects task's scheduler row is added when it's missing, keeping an existing row's settings.
     * A database error throws, as the other recovery steps' errors do.
     */
    public static function healthCleanup(\PDO $pdo)
    {
        $version = self::restoredVersion($pdo);
        if ($version === null || version_compare($version, DomainHealth::AVAILABLE_FROM, '<')) return;

        $tables = $pdo->query("
            SELECT TABLE_NAME
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('domains', 'settings', 'user_settings', 'scheduler', 'domain_redirect_check')")->fetchAll(\PDO::FETCH_COLUMN);
        $tables = array_map('strtolower', $tables);

        $added = 0;
        $left = array();
        $mode = (string) $pdo->query("SELECT @@SESSION.sql_mode")->fetchColumn();
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        try {
            foreach (DomainHealth::COLUMN_SHAPES as $table => $columns) {
                if (!in_array($table, $tables, true)) continue;
                foreach ($columns as $column => $shape) {
                    list($type_sql, $default_sql, $fits) = DomainHealth::COLUMN_DEFINITIONS[$table][$column];
                    $have = self::columnShape($pdo, $table, $column);
                    if ($have === null) {
                        $pdo->exec("ALTER TABLE `" . $table . "` ADD `" . $column . "` " . $type_sql . " NOT NULL DEFAULT " . $default_sql);
                        $added++;
                        continue;
                    }
                    if ($have === $shape) continue;
                    if ($have[0] !== $shape[0]) {
                        $unfit = (int) $pdo->query("
                            SELECT COUNT(*)
                            FROM `" . $table . "`
                            WHERE `" . $column . "` IS NOT NULL
                              AND NOT (" . $fits . ")")->fetchColumn();
                        if ($unfit > 0) {
                            $left[] = $table . '.' . $column;
                            continue;
                        }
                    }
                    // A value that can't be converted (such as a character the new character set can't hold) fails a
                    // strict MODIFY, which leaves the column as it was: it's logged and left, and the clean-up goes on
                    try {
                        if ($have[0] !== $shape[0]) {
                            $pdo->exec("ALTER TABLE `" . $table . "` MODIFY `" . $column . "` " . $type_sql . " NULL DEFAULT " . $default_sql);
                        }
                        $pdo->exec("UPDATE `" . $table . "` SET `" . $column . "` = " . $default_sql . " WHERE `" . $column . "` IS NULL");
                        $pdo->exec("ALTER TABLE `" . $table . "` MODIFY `" . $column . "` " . $type_sql . " NOT NULL DEFAULT " . $default_sql);
                    } catch (\PDOException $e) {
                        // Any other failure (such as a lock wait timeout) stops the clean-up, so a later recovery tries again
                        if (!self::isDataError($e)) throw $e;
                        $left[] = $table . '.' . $column;
                    }
                }
            }
        } finally {
            $stmt = $pdo->prepare("SET SESSION sql_mode = :mode");
            $stmt->bindValue('mode', $mode, \PDO::PARAM_STR);
            $stmt->execute();
        }

        if ($added > 0 || $left) {
            (new Log('restore'))->warning('Domain health columns repaired after a restore', array('Added' => $added,
                'Left as they are' => implode(', ', $left)));
        }

        DomainHealth::resetAvailable();
        RedirectCheck::resetAvailable();

        // The check results never outlive a restore, so the table is always created again, empty and in its exact shape
        // (character sets included, which the shape checks don't compare)
        if (in_array('domains', $tables, true) && in_array('settings', $tables, true)) {
            $pdo->exec("DROP TABLE IF EXISTS `domain_redirect_check`");
            $pdo->exec(RedirectCheck::tableSql());
        }

        if (in_array('scheduler', $tables, true)) {
            $exists = (int) $pdo->query("SELECT count(*) FROM scheduler WHERE slug = 'redirect-check'")->fetchColumn() > 0;
            if (!$exists) {
                $stmt = $pdo->prepare("
                    INSERT INTO scheduler
                    (`name`, description, `interval`, expression, slug, sort_order, is_running, active, `timezone`, next_run,
                     insert_time)
                     VALUES
                    (:name, :description, 'Every 10 Minutes', '*/10 * * * *', 'redirect-check', '135', '0', '1', 'UTC',
                     :next_run, :insert_time)");
                $stmt->bindValue('name', RedirectCheck::TASK_NAME, \PDO::PARAM_STR);
                $stmt->bindValue('description', RedirectCheck::TASK_DESCRIPTION, \PDO::PARAM_STR);
                $stmt->bindValue('next_run', (new Scheduler())->getNextRun('*/10 * * * *', 'UTC'), \PDO::PARAM_STR);
                $stmt->bindValue('insert_time', gmdate('Y-m-d H:i:s'), \PDO::PARAM_STR);
                $stmt->execute();
            }
        }

        DomainHealth::resetAvailable();
        RedirectCheck::resetAvailable();
    }

    /*
     * SSL order dates after a restore of a 5.01.0 or later database (an older one is left to the next Upgrade Database,
     * and SslOrderDate::isAvailable() is false until then), built the same way as healthCleanup(), each step only when its
     * table is there:
     * - each new column (SslOrderDate::COLUMN_SHAPES) that's missing is added with its default, and one restored in
     *   another shape is changed back only when every saved value fits, or logged and left as it is (order dates stay
     *   unavailable until someone fixes it),
     * - and once ssl_certs.order_expiry_date is a DATE column, any stored order date that's neither the empty 1970-01-01
     *   nor a real date after it (one before 1970-01-01, such as a hand-edited 0000-00-00, one with a zero month or day,
     *   such as 2027-01-00, or a day past its month's end, such as 2027-02-29, which a dump imported with a looser SQL
     *   mode can hold) is set to the empty 1970-01-01, so no invalid date in a restored backup is ever read as a real
     *   order date.
     * The log entry says how many columns it added, which it left, and how many order dates it cleared. A database error
     * throws, as the other recovery steps' errors do.
     */
    public static function sslOrderDateCleanup(\PDO $pdo)
    {
        $version = self::restoredVersion($pdo);
        if ($version === null || version_compare($version, SslOrderDate::AVAILABLE_FROM, '<')) return;

        $tables = $pdo->query("
            SELECT TABLE_NAME
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('ssl_certs', 'user_settings')")->fetchAll(\PDO::FETCH_COLUMN);
        $tables = array_map('strtolower', $tables);

        $added = 0;
        $left = array();
        $cleared = 0;
        $mode = (string) $pdo->query("SELECT @@SESSION.sql_mode")->fetchColumn();
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        try {
            foreach (SslOrderDate::COLUMN_SHAPES as $table => $columns) {
                if (!in_array($table, $tables, true)) continue;
                foreach ($columns as $column => $shape) {
                    list($type_sql, $default_sql, , $fits) = SslOrderDate::COLUMN_DEFINITIONS[$table][$column];
                    $have = self::columnShape($pdo, $table, $column);
                    if ($have === null) {
                        $pdo->exec("ALTER TABLE `" . $table . "` ADD `" . $column . "` " . $type_sql . " NOT NULL DEFAULT " . $default_sql);
                        $added++;
                        continue;
                    }
                    if ($have === $shape) continue;
                    if ($have[0] !== $shape[0]) {
                        $unfit = (int) $pdo->query("
                            SELECT COUNT(*)
                            FROM `" . $table . "`
                            WHERE `" . $column . "` IS NOT NULL
                              AND NOT (" . $fits . ")")->fetchColumn();
                        if ($unfit > 0) {
                            $left[] = $table . '.' . $column;
                            continue;
                        }
                    }
                    try {
                        if ($have[0] !== $shape[0]) {
                            $pdo->exec("ALTER TABLE `" . $table . "` MODIFY `" . $column . "` " . $type_sql . " NULL DEFAULT " . $default_sql);
                        }
                        $pdo->exec("UPDATE `" . $table . "` SET `" . $column . "` = " . $default_sql . " WHERE `" . $column . "` IS NULL");
                        $pdo->exec("ALTER TABLE `" . $table . "` MODIFY `" . $column . "` " . $type_sql . " NOT NULL DEFAULT " . $default_sql);
                    } catch (\PDOException $e) {
                        if (!self::isDataError($e)) throw $e;
                        $left[] = $table . '.' . $column;
                    }
                }
            }

            // Only once the column is a DATE (a column left in another shape keeps order dates unavailable anyway)
            $order_shape = self::columnShape($pdo, 'ssl_certs', 'order_expiry_date');
            if ($order_shape !== null && $order_shape[0] === 'date') {
                $cleared = (int) $pdo->exec("
                    UPDATE ssl_certs
                    SET order_expiry_date = '" . SslOrderDate::NOT_SET . "'
                    WHERE order_expiry_date <> '" . SslOrderDate::NOT_SET . "'
                      AND (order_expiry_date < '" . SslOrderDate::NOT_SET . "'
                        OR MONTH(order_expiry_date) = 0
                        OR DAYOFMONTH(order_expiry_date) = 0
                        OR DAYOFMONTH(order_expiry_date) > DAYOFMONTH(LAST_DAY(order_expiry_date)))");
            }
        } finally {
            $stmt = $pdo->prepare("SET SESSION sql_mode = :mode");
            $stmt->bindValue('mode', $mode, \PDO::PARAM_STR);
            $stmt->execute();
        }

        if ($added > 0 || $left || $cleared > 0) {
            (new Log('restore'))->warning('SSL order date columns repaired after a restore', array('Added' => $added,
                'Left as they are' => implode(', ', $left), 'Invalid order dates cleared' => $cleared));
        }

        SslOrderDate::resetAvailable();
    }

    // Whether a failed statement was refused for its data (SQLSTATE class 22, or MySQL's incorrect, truncated, too long,
    // or out-of-range value errors), rather than for the server's state
    protected static function isDataError(\PDOException $e)
    {
        $info = is_array($e->errorInfo) ? $e->errorInfo : array();
        $state = (string) ($info[0] ?? $e->getCode());
        return strpos($state, '22') === 0 || in_array((int) ($info[1] ?? 0), array(1264, 1265, 1366, 1406), true);
    }

    // A column's shape as DomainHealth::shapeProblems() compares it (type, nullability, default), or null when missing
    protected static function columnShape(\PDO $pdo, $table, $column)
    {
        $stmt = $pdo->prepare("
            SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table_name
              AND COLUMN_NAME = :column_name");
        $stmt->bindValue('table_name', $table, \PDO::PARAM_STR);
        $stmt->bindValue('column_name', $column, \PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_NUM);
        $stmt->closeCursor();
        if (!$row) return null;
        return array(DomainHealth::normalizeType($row[0]), strtoupper((string) $row[1]), DomainHealth::normalizeDefault($row[2]));
    }

    /*
     * Whether historyCleanup() kept the restored history for this restore: the reason it saved in the verdict ('' when
     * kept), or else the one its restore marker records, never its return value (a retry after a crash returns early).
     * With no saved decision, the history counts as not kept.
     */
    public static function historyKept(\PDO $pdo, $restore_id)
    {
        $result = self::readResult($restore_id, true);
        if (is_array($result) && array_key_exists('reason', $result)) return (string) $result['reason'] === '';

        $stmt = $pdo->query("
            SELECT count(*)
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'change_operations'
              AND COLUMN_NAME = 'note_code'");
        $has_markers = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();
        if (!$has_markers) return false;

        $stmt = $pdo->prepare("
            SELECT `action`
            FROM change_operations
            WHERE source = 'restore'
              AND note_code = :note_code
            ORDER BY id DESC
            LIMIT 1");
        $stmt->bindValue('note_code', 'restore:' . $restore_id, \PDO::PARAM_STR);
        $stmt->execute();
        $reason = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $reason !== false && (string) $reason === '';
    }

    /*
     * The clean-up's reason: the one saved in the verdict by an earlier attempt (a retry after a crash, when the tables
     * the decision looked at may already have changed), or else a new one from $decide, saved before either table
     * changes. If it can't be saved, this throws, nothing changes now, and the flag stays for a later recovery.
     */
    public static function decidedReason($result, callable $decide)
    {
        if ($result !== null && array_key_exists('reason', $result)) return (string) $result['reason'];
        $reason = (string) $decide();
        if ($result !== null && !self::writeResult($result + array('reason' => $reason))) {
            throw new \RuntimeException("The restore's clean-up decision couldn't be saved in the temp folder");
        }
        return $reason;
    }

    /*
     * Keeps the restored history only when the dump was a full backup with a manifest whose row counts match, the import
     * succeeded, and both history tables have this version's columns. Otherwise the history rows are discarded: a table
     * with every column this version creates is only emptied (a newer release's extra columns survive), and one that's
     * missing or lacks a column is created again. The reason is decided once and saved under the restore id before
     * either table changes, so a retry after a crash writes the same notice. Then the restore marker (and, when the
     * history was emptied and the restored version is this one or later, a fresh start marker), each written only once.
     */
    public static function historyCleanup(\PDO $pdo, $restore_id)
    {
        $dbname = $GLOBALS['dbname'] ?? '';
        $columns = self::tableColumns($pdo, $dbname);

        // Already done for this restore: only the later cleanups run
        if (in_array('note_code', $columns['change_operations'] ?? array(), true)) {
            $stmt = $pdo->prepare("SELECT count(*) FROM change_operations WHERE note_code = :note_code");
            $stmt->bindValue('note_code', 'restore:' . $restore_id, \PDO::PARAM_STR);
            $stmt->execute();
            $done = (int) $stmt->fetchColumn() > 0;
            $stmt->closeCursor();
            if ($done) return;
        }

        $result = self::readResult($restore_id, true);
        $reason = self::decidedReason($result, function () use ($pdo, $result, $columns) {
            return self::reason($pdo, $result, $columns);
        });

        $restored_version = self::restoredVersion($pdo);

        if ($reason !== '') {
            foreach (ChangeHistory::tableSql() as $table => $sql) {
                $shape_ok = isset($columns[$table])
                    && !array_diff(ChangeHistory::EXPECTED_COLUMNS[$table], $columns[$table]);
                if ($shape_ok) {
                    // TRUNCATE empties it without undo for every row, however large it is, and keeps its shape
                    $pdo->exec("TRUNCATE TABLE `" . $table . "`");
                } else {
                    $pdo->exec("DROP TABLE IF EXISTS `" . $table . "`");
                    $pdo->exec($sql);
                }
            }
        }

        /*
         * A newer release's history table kept for its shape may have a column this release's writes leave out (one with
         * no default). Since its rows were discarded, it's created again in this release's shape, so the markers and
         * every later recorded change can be written.
         */
        if ($reason !== '' && self::unwritableColumns($pdo)) {
            foreach (ChangeHistory::tableSql() as $table => $sql) {
                $pdo->exec("DROP TABLE IF EXISTS `" . $table . "`");
                $pdo->exec($sql);
            }
        }

        /*
         * The markers: a discarded history's new start marker first (when the restored version records history), so it's
         * the first operation row, as ChangeHistory::isAvailable() reads it, then the restore marker
         */
        $write_markers = function () use ($pdo, $restore_id, $reason, $restored_version) {
            if ($reason !== '' && $restored_version !== null
                && version_compare($restored_version, ChangeHistory::FIRST_VERSION, '>=')) {
                ChangeHistory::writeStartMarker($pdo, 'started:' . $restore_id);
            }
            self::insertRestoreMarker($pdo, $restore_id, $reason);
        };
        $pdo->beginTransaction();
        try {
            $write_markers();
        } catch (\PDOException $e) {
            // A newer release's history table that this release can't write to (a column without a default, error 1364,
            // or an unknown column, error 1054) is created again in this release's shape. It's already empty, since its
            // history was discarded. Any other error leaves the flag for a later recovery.
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($reason === '' || !in_array((int) ($e->errorInfo[1] ?? 0), array(1054, 1364), true)) throw $e;
            foreach (ChangeHistory::tableSql() as $table => $sql) {
                $pdo->exec("DROP TABLE IF EXISTS `" . $table . "`");
                $pdo->exec($sql);
            }
            $pdo->beginTransaction();
            try {
                $write_markers();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }
        try {
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    // Whether either history table has a column this release doesn't write and that has no default
    protected static function unwritableColumns(\PDO $pdo)
    {
        $stmt = $pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('change_operations', 'change_history')
              AND IS_NULLABLE = 'NO'
              AND COLUMN_DEFAULT IS NULL
              AND EXTRA NOT LIKE '%auto_increment%'");
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) {
            $written = array_diff(ChangeHistory::EXPECTED_COLUMNS[$row[0]], array('id'));
            if (!in_array(strtolower($row[1]), $written, true)) return true;
        }
        return false;
    }

    // The restore marker, inside the caller's transaction, with the reason in its action ('' when the history was kept)
    protected static function insertRestoreMarker(\PDO $pdo, $restore_id, $reason)
    {
        $stmt = $pdo->prepare("
            INSERT INTO change_operations
            (source, `action`, user_id, username, note, note_code, item_count, insert_time)
            VALUES
            ('restore', :action, 0, '', '', :note_code, 0, :insert_time)");
        $stmt->bindValue('action', $reason, \PDO::PARAM_STR);
        $stmt->bindValue('note_code', 'restore:' . $restore_id, \PDO::PARAM_STR);
        $stmt->bindValue('insert_time', gmdate('Y-m-d H:i:s'), \PDO::PARAM_STR);
        $stmt->execute();
    }

    /*
     * Why the restored history is discarded, or '' to keep it. When several apply, the first in this order: the dump was
     * cut off, it came from a newer version, it had no change history, it lacked a table or its manifest, the import
     * failed, the row counts don't match the manifest, and last a history table missing one of this version's columns.
     * A missing or mismatched verdict counts as an unfinished import.
     */
    public static function reason(\PDO $pdo, $result, array $columns)
    {
        if ($result === null) return 'unfinished';
        if (empty($result['complete'])) return 'unfinished';

        $version = (string) ($result['version'] ?? '');
        if ($version !== '' && version_compare($version, SOFTWARE_VERSION, '>')) return 'newer';

        $tables = (array) ($result['tables'] ?? array());
        if (!in_array('change_operations', $tables, true) || !in_array('change_history', $tables, true)) return 'no_history';

        $required = $version === '' ? null : ChangeHistory::backupTables($version);
        if ($required === null || array_diff($required, $tables) || !is_array($result['manifest'] ?? null)) return 'incomplete';

        if (empty($result['import_ok'])) return 'unfinished';

        foreach ($result['manifest'] as $table => $count) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/', (string) $table)) return 'incomplete';
            if (!isset($columns[$table])) return 'incomplete';
            if ((int) $pdo->query("SELECT count(*) FROM `" . $table . "`")->fetchColumn() !== (int) $count) return 'incomplete';
        }
        foreach ($required as $table) {
            if (!array_key_exists($table, $result['manifest'])) return 'incomplete';
        }

        foreach (ChangeHistory::EXPECTED_COLUMNS as $table => $expected) {
            if (!isset($columns[$table]) || array_diff($expected, $columns[$table])) return 'format';
        }
        return '';
    }

    // Every table's columns in the database, by table name
    protected static function tableColumns(\PDO $pdo, $dbname)
    {
        $stmt = $pdo->prepare("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = :dbname");
        $stmt->bindValue('dbname', $dbname, \PDO::PARAM_STR);
        $stmt->execute();
        $columns = array();
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) $columns[$row[0]][] = strtolower($row[1]);
        $stmt->closeCursor();
        return $columns;
    }

    // The restored database's version, or null when it can't be read (an import that died after dropping settings)
    protected static function restoredVersion(\PDO $pdo)
    {
        // Only a missing settings table or row counts as unreadable: a failed query (a lost connection) throws, so the
        // flag stays for a later recovery
        $stmt = $pdo->query("
            SELECT count(*)
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'settings'
              AND COLUMN_NAME = 'db_version'");
        $exists = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();
        if (!$exists) return null;
        $version = $pdo->query("SELECT db_version FROM settings LIMIT 1")->fetchColumn();
        return $version === false ? null : (string) $version;
    }

    // The notice for a restore marker's reason (see REASONS), with %s for the date
    public static function markerMessage($reason)
    {
        $messages = array(
            '' => _("This database was restored from a backup on %s. Changes made between that backup and the restore aren't shown."),
            'no_history' => _('Changes recorded before this restore were removed, since the backup had no change history.'),
            'unfinished' => _("Changes recorded before this restore were removed, since the restore didn't finish or its result couldn't be verified."),
            'incomplete' => _('Changes recorded before this restore were removed, since the backup was incomplete.'),
            'newer' => _('Changes recorded before this restore were removed, since the backup came from a newer version of DomainMOD.'),
            'format' => _("Changes recorded before this restore were removed, since the backup's change history wasn't in the expected format."));
        return $messages[$reason] ?? $messages['unfinished'];
    }

    /*
     * The manifest line the backup page writes just before Ifsnop's completion line: each table and the rows Ifsnop
     * itself wrote (from its info hook), and the version
     */
    public static function manifestLine(array $counts, $version, ?array $keys = null)
    {
        $manifest = array('version' => (string) $version, 'tables' => $counts);
        // Optional, so a backup from before it reads as before: which keys the backup's values need (see keySummary())
        if ($keys !== null) $manifest['keys'] = $keys;
        return self::MANIFEST_PREFIX . json_encode($manifest) . PHP_EOL;
    }

    /*
     * A backup's key summary for its manifest, from the dumped rows' counts (see CredentialCleanup::countRow()): how
     * many values are encrypted with each key id, by the configured key's role when one opens them ('current' or
     * 'previous') or 'unverified', how many aren't encrypted, are damaged, or are MFA secrets whose key isn't known.
     * Never a value or a key.
     */
    public static function keySummary(array $counts)
    {
        $keys = array();
        if ($counts['current'] > 0) $keys[] = array('id' => (string) SecretKey::currentId(), 'role' => 'current', 'count' => (int) $counts['current']);
        if ($counts['previous'] > 0) $keys[] = array('id' => SecretKey::idOf(SecretBox::previousKey()), 'role' => 'previous', 'count' => (int) $counts['previous']);
        foreach ($counts['unverified'] as $id => $count) $keys[] = array('id' => (string) $id, 'role' => 'unverified', 'count' => (int) $count);
        return array('keys' => $keys, 'plain' => (int) $counts['plain'], 'damaged' => (int) $counts['damaged'], 'unknown' => (int) $counts['unknown']);
    }

    /*
     * What a backup's key summary (read from its manifest by scan()) tells the administrator after a restore, as
     * plain-text lines: each key id the values need that isn't configured here. A backup without a summary has none.
     */
    public static function keySummaryNotices($summary)
    {
        if (!is_array($summary)) return array();
        $configured = array_filter(array(SecretKey::currentId(), SecretKey::isSet(SecretBox::previousKey()) ? SecretKey::idOf(SecretBox::previousKey()) : null));
        $lines = array();
        foreach ((array) ($summary['keys'] ?? array()) as $key) {
            if (!is_array($key) || !preg_match('/^[0-9a-f]{16}$/D', (string) ($key['id'] ?? ''))) continue;
            if (in_array($key['id'], $configured, true)) continue;
            $lines[] = sprintf(ngettext("The backup holds %1\$s value encrypted with key ID %2\$s, which isn't configured here.",
                "The backup holds %1\$s values encrypted with key ID %2\$s, which isn't configured here.", (int) $key['count']), number_format((int) $key['count']), $key['id']);
        }
        return $lines;
    }

    /*
     * Puts the manifest into a finished dump: cuts the file at the start of its completion line, writes the manifest, and
     * writes the same completion line again, then checks the file ends with it
     */
    public static function addManifest($file, array $counts, $version, ?array $keys = null)
    {
        $fp = fopen($file, 'r+');
        if ($fp === false) throw new \RuntimeException('The backup could not be finished');
        try {
            $size = filesize($file);
            $tail_start = max(0, $size - 4096);
            fseek($fp, $tail_start);
            $tail = (string) stream_get_contents($fp);
            $at = strrpos($tail, "\n-- Dump completed");
            if ($at === false) throw new \RuntimeException('The backup has no completion line');
            $footer = substr($tail, $at + 1);
            ftruncate($fp, $tail_start + $at + 1);
            fseek($fp, $tail_start + $at + 1);
            fwrite($fp, self::manifestLine($counts, $version, $keys) . $footer);
            fflush($fp);
        } finally {
            fclose($fp);
        }
        clearstatcache();
        $check = fopen($file, 'r');
        fseek($check, max(0, filesize($file) - strlen($footer)));
        $ends = stream_get_contents($check) === $footer;
        fclose($check);
        if (!$ends) throw new \RuntimeException('The backup could not be finished');
    }

} //@formatter:on
