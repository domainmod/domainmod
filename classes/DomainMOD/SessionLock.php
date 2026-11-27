<?php
/**
 * /classes/DomainMOD/SessionLock.php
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
 * Lets go of the session's lock during a long request, such as a Run Now or a domain's Refresh, so the user's other
 * pages and tabs aren't held up behind it (PHP keeps a session locked for as long as a request has it open), then
 * takes it back before the response is sent.
 *
 * release() saves the session and closes it, keeping a copy of what it held. While it's closed, the request can still
 * read $_SESSION and write to it, but nothing written is saved. reacquire() opens the session again, which reads what
 * other requests saved meanwhile, and then applies on top of that only what this request changed while it was closed:
 * the text added to a message (s_message_success and the others, which other pages may have shown or added to
 * meanwhile), and every other key set, changed, or removed.
 */
class SessionLock
{
    const MESSAGE_PREFIX = 's_message_';

    // What the session held when it was released, or null while it isn't released.
    private static $released = null;

    // The id of the session that was released.
    private static $released_id = '';

    // Saves and closes the session, if it's open. Returns whether it did.
    public static function release()
    {
        if (session_status() !== PHP_SESSION_ACTIVE) return false;

        self::$released = $_SESSION;
        self::$released_id = session_id();
        session_write_close();

        return true;
    }

    /*
     * Opens the session again after release(), with this request's changes applied. Does nothing if it wasn't released.
     * Returns whether the session is open afterwards. It has to run before any output: once output has started, the
     * session stays closed, and this request's later changes aren't saved.
     *
     * It opens only the session that was released, and sends no cookie. If that session is gone meanwhile (the user
     * signed out, or changed their password in another tab, which gives the session a new id), it isn't started again
     * under its old id, and no new session's cookie replaces the user's current one: the session stays closed, and this
     * request's later changes aren't saved.
     */
    public static function reacquire()
    {
        if (self::$released === null) return session_status() === PHP_SESSION_ACTIVE;

        $changes = self::changes(self::$released, is_array($_SESSION ?? null) ? $_SESSION : array());
        $id = self::$released_id;
        self::$released = null;
        self::$released_id = '';

        if (headers_sent() || $id === '') return false;

        session_id($id);
        if (!@session_start(array('use_strict_mode' => 1, 'use_cookies' => 0, 'cache_limiter' => ''))) return false;

        // A session id that's no longer saved is replaced by a new, empty one, which is removed again. A save handler that
        // can't tell PHP whether an id is saved opens it as an empty session instead, which a session still in use never
        // is (every page adds the message keys to it), so that's removed again too.
        if (session_id() !== $id || $_SESSION === array()) {
            session_destroy();
            return false;
        }

        $_SESSION = self::apply($changes, $_SESSION);

        return true;
    }

    /*
     * What changed between two copies of the session, as key => array(kind, value): 'append' (the text added to the end
     * of a message), 'set' (a new or changed value), or 'unset' (a removed key).
     */
    public static function changes(array $before, array $after)
    {
        $changes = array();

        foreach ($after as $key => $value) {

            if (array_key_exists($key, $before) && $before[$key] === $value) continue;

            $old = $before[$key] ?? null;
            if (self::isMessage($key) && is_string($value) && (is_string($old) || $old === null)
                && strncmp($value, (string) $old, strlen((string) $old)) === 0) {

                $changes[$key] = array('append', substr($value, strlen((string) $old)));

            } else {

                $changes[$key] = array('set', $value);

            }

        }

        foreach ($before as $key => $value) {
            if (!array_key_exists($key, $after)) $changes[$key] = array('unset', null);
        }

        return $changes;
    }

    // The session as saved now ($fresh), with changes() applied on top of it.
    public static function apply(array $changes, array $fresh)
    {
        foreach ($changes as $key => $change) {

            list($kind, $value) = $change;

            if ($kind === 'append') {
                $current = $fresh[$key] ?? '';
                $fresh[$key] = (is_string($current) ? $current : '') . $value;
            } elseif ($kind === 'unset') {
                unset($fresh[$key]);
            } else {
                $fresh[$key] = $value;
            }

        }

        return $fresh;
    }

    private static function isMessage($key)
    {
        return is_string($key) && strncmp($key, self::MESSAGE_PREFIX, strlen(self::MESSAGE_PREFIX)) === 0;
    }

} //@formatter:on
