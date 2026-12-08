<?php
/**
 * /classes/DomainMOD/SignInLogList.php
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

/*
 * The Sign-In Log's list (admin/sign-in-log/): its filters as SQL (prepared statements with named parameters only), its
 * order, its cells, and its export chunks, so the page, its data endpoint, and its export share them. Administrators
 * only (the pages check the live role). The list has no search box, since a search would put text in the address, and
 * no IP address filter, for the same reason (sorting by IP Address groups an address's rows instead).
 *
 * Usernames are stored HTML-escaped, as everywhere in DomainMOD, so they're decoded once first (Unsanitize), then
 * escaped for the page, or passed through the export's formula protection.
 */
class SignInLogList extends ListQuery
{
    // Every order ends with the row's newest time and id, the list's default order and the export's cursor
    const TIE_BREAK = array('sl.last_time DESC', 'sl.id DESC');
    // Rows per export chunk
    const EXPORT_CHUNK = 1000;
    // The User filter's choices for rows without an account
    const USER_UNKNOWN = 'unknown';
    const USER_NONE = 'none';

    // The viewer's time zone
    protected $zone;
    protected $unsanitize;

    public function __construct(\PDO $pdo, $zone = 'UTC')
    {
        $this->pdo = $pdo;
        $this->user_id = 0;
        $this->fields = array();
        $this->field_columns = '';
        $this->zone = (string) $zone;
        $this->unsanitize = new Unsanitize();
    }

    public function fromSql()
    {
        return "
            FROM sign_in_log AS sl
            WHERE 1 = 1";
    }

    public function selectSql()
    {
        return "
            SELECT sl.id, sl.event, sl.user_id, sl.username, sl.method, sl.detail, sl.ip, sl.attempts, sl.logged_time,
                   sl.last_time,
                   (SELECT COUNT(*) FROM users AS u WHERE u.id = sl.user_id) AS user_exists";
    }

    protected function listColumns(array $settings)
    {
        return array();
    }

    // The columns, in order: each one's heading and whether it sorts
    public static function columns()
    {
        return array(
            array('key' => 'time', 'name' => _('Time'), 'sort' => true),
            array('key' => 'event', 'name' => _('Event'), 'sort' => true),
            array('key' => 'user', 'name' => _('User'), 'sort' => true),
            array('key' => 'ip', 'name' => _('IP Address'), 'sort' => true),
            array('key' => 'method', 'name' => _('Method'), 'sort' => true),
            array('key' => 'details', 'name' => _('Details'), 'sort' => false));
    }

    // Each sortable column's expressions, by its index
    public static function sortMap()
    {
        return array(0 => array('sl.last_time'), 1 => array('sl.event', 'sl.detail'), 2 => array('sl.username'),
            3 => array('sl.ip'), 4 => array('sl.method'));
    }

    // Newest first
    public static function defaultOrder()
    {
        return array(array(0, 'desc'));
    }

    // The filters from the request (or a posted form): event, user, range, and daterange, each checked
    public static function normalizeState(array $get)
    {
        $text = function ($key) use ($get) {
            return is_string($get[$key] ?? null) ? trim($get[$key]) : '';
        };
        $event = $text('event');
        if (!in_array($event, SignInLog::EVENTS, true)) $event = '';
        $user = $text('user');
        if ($user !== self::USER_UNKNOWN && $user !== self::USER_NONE) {
            $user = ctype_digit($user) && (int) $user > 0 && (int) $user <= 4294967295 ? (int) $user : 0;
        }
        $range = $text('range');
        if (!in_array($range, ChangeHistoryList::RANGES, true)) $range = ChangeHistoryList::DEFAULT_RANGE;
        $daterange = $text('daterange');
        $range_invalid = false;
        // Dates that were given but don't make a custom range fall back to the default range, as the Change History does
        if ($range === 'custom' && $daterange !== '' && !ChangeHistoryList::validDates($daterange)) {
            $range = ChangeHistoryList::DEFAULT_RANGE;
            $daterange = '';
            $range_invalid = true;
        }
        if ($range !== 'custom') $daterange = '';
        return array('event' => $event, 'user' => $user, 'range' => $range, 'daterange' => $daterange,
            'range_invalid' => $range_invalid);
    }

    // The filters as SQL and bound values, array('sql' => ..., 'params' => ...), matched against last_time
    public function filterParts(array $state, $from_time, $to_time)
    {
        $sql = '';
        $params = array();
        if ($state['event'] !== '') {
            $sql .= " AND sl.event = :event";
            $params['event'] = $state['event'];
        }
        if ($state['user'] === self::USER_UNKNOWN) {
            $sql .= " AND sl.user_id = 0 AND sl.event = 'failed' AND sl.detail = 'unknown_user'";
        } elseif ($state['user'] === self::USER_NONE) {
            $sql .= " AND sl.user_id = 0 AND NOT (sl.event = 'failed' AND sl.detail = 'unknown_user')";
        } elseif ($state['user'] !== 0) {
            $sql .= " AND sl.user_id = :user_id";
            $params['user_id'] = (int) $state['user'];
        }
        if ($from_time !== '') {
            $sql .= " AND sl.last_time >= :from_time";
            $params['from_time'] = $from_time;
        }
        if ($to_time !== '') {
            $sql .= " AND sl.last_time < :to_time";
            $params['to_time'] = $to_time;
        }
        return array('sql' => $sql, 'params' => $params);
    }

    // Whether the log has any rows at all, so an empty list can say whether the filters hid them
    public function hasAnyRows()
    {
        return $this->pdo->query("SELECT 1 FROM sign_in_log LIMIT 1")->fetchColumn() !== false;
    }

    /*
     * The filtered rows in the list's default order (last_time DESC, id DESC), a chunk at a time, as a generator of row
     * arrays, read by that same order as a cursor, so a row that folds again while the export runs (its last_time moves
     * past the cursor) or rows that share a time are never skipped twice or read twice. The page runs it inside
     * beginSnapshot() and endSnapshot(), so every chunk reads the same snapshot.
     */
    public function exportChunks($filter_sql, array $params, $keys_per_chunk = null)
    {
        $limit = max(1, (int) ($keys_per_chunk ?? self::EXPORT_CHUNK));
        $last = null;
        do {
            $cursor_sql = '';
            $cursor_params = array();
            if ($last !== null) {
                $cursor_sql = " AND (sl.last_time < :cursor_time OR (sl.last_time = :cursor_time_same AND sl.id < :cursor_id))";
                $cursor_params = array('cursor_time' => $last[0], 'cursor_time_same' => $last[0], 'cursor_id' => $last[1]);
            }
            $stmt = $this->pdo->prepare($this->selectSql() . $this->fromSql() . $filter_sql . $cursor_sql
                . " ORDER BY sl.last_time DESC, sl.id DESC LIMIT " . $limit);
            $stmt->execute($params + $cursor_params);
            $rows = $stmt->fetchAll();
            $stmt->closeCursor();
            if (!$rows) break;
            $end = end($rows);
            $last = array((string) $end->last_time, (int) $end->id);
            yield $rows;
        } while (count($rows) === $limit);
    }

    // ===== Cells =====

    // A stored UTC time in the viewer's time zone, with or without its date, and with its UTC offset (such as UTC-04:00)
    // when $with_offset
    public function when($time, $with_date = true, $with_offset = false)
    {
        if (Time::isUnset($time)) return '';
        $date = new \DateTime((string) $time, new \DateTimeZone('UTC'));
        $date->setTimezone(Time::zone($this->zone));
        return $date->format(($with_date ? 'Y-m-d H:i' : 'H:i') . ($with_offset ? ' \U\T\CP' : ''));
    }

    // A stored UTC time's offset from UTC in the viewer's time zone, in seconds (0 for an unset time)
    protected function offsetOf($time)
    {
        if (Time::isUnset($time)) return 0;
        $date = new \DateTime((string) $time, new \DateTimeZone('UTC'));
        $date->setTimezone(Time::zone($this->zone));
        return $date->getOffset();
    }

    /*
     * Whether a stored UTC time's day, in the viewer's time zone, has a repeated hour (daylight saving time ends that
     * day, so the clock goes back). The Time column shows that day's times with their UTC offsets, so 01:10 UTC-08:00
     * listed above 01:20 UTC-07:00 (newest first) doesn't look backward.
     */
    public function dayRepeatsAnHour($time)
    {
        if (Time::isUnset($time)) return false;
        $zone = Time::zone($this->zone);
        $date = new \DateTime((string) $time, new \DateTimeZone('UTC'));
        $date->setTimezone($zone);
        $day = $date->format('Y-m-d');
        $at = $date->getTimestamp();
        // The changes in the two days either side (the first entry is the zone's state at the start, and each one after
        // it is a change). A change that sets the clock back repeats the local times from its new offset up to its old
        // one, so it counts on the day, or days, those repeated times fall on. Working from the change rather than from
        // the day's midnight still finds it when midnight itself is repeated (as in Havana).
        $changes = $zone->getTransitions($at - 2 * 86400, $at + 2 * 86400);
        if (!is_array($changes)) return false;
        for ($i = 1; $i < count($changes); $i++) {
            $back = $changes[$i - 1]['offset'] - $changes[$i]['offset'];
            if ($back <= 0) continue;
            $first = gmdate('Y-m-d', $changes[$i]['ts'] + $changes[$i]['offset']);
            $last = gmdate('Y-m-d', $changes[$i]['ts'] + $changes[$i - 1]['offset'] - 1);
            if ($day === $first || $day === $last) return true;
        }
        return false;
    }

    // The Time column's text: the stored time with its date, and with its UTC offset on a day with a repeated hour
    public function timeText($time)
    {
        return $this->when($time, true, $this->dayRepeatsAnHour($time));
    }

    // Stored text as plain text (decoded once)
    public function plain($text)
    {
        return (string) $this->unsanitize->text((string) $text);
    }

    // The User column's text: the username, "Unknown Username" for an unknown name's row, or "No Account"
    public function userText($row)
    {
        if ((int) $row->user_id > 0) return $this->plain($row->username);
        if ($row->event === 'failed' && $row->detail === 'unknown_user') return _('Unknown Username');
        return _('No Account');
    }

    /*
     * The Details column's text: the detail's label, then, for a row of more than one attempt, a sentence with its count
     * and times, and for every overflow row (whatever its count) the hour it covers. Dates are shown with the times when
     * the row's range crosses midnight in the viewer's time zone, and UTC offsets when it crosses a daylight saving time
     * change, so a range that runs past the end of daylight saving time never reads as running backward.
     */
    public function detailsText($row)
    {
        $label = SignInLog::detailLabel((string) $row->event, (string) $row->detail);
        $attempts = (int) $row->attempts;
        $with_dates = $this->when($row->logged_time) !== '' && substr($this->when($row->logged_time), 0, 10) !== substr($this->when($row->last_time), 0, 10);
        $with_offsets = $this->when($row->logged_time) !== '' && $this->when($row->last_time) !== ''
            && $this->offsetOf($row->logged_time) !== $this->offsetOf($row->last_time);
        $first = $this->when($row->logged_time, $with_dates, $with_offsets);
        $last = $this->when($row->last_time, $with_dates, $with_offsets);
        $count = number_format($attempts);
        // TRANSLATORS: a detail's label and the sentence after it, such as "Wrong Password. 4 attempts from 14:02 to
        // 14:09" (%1$s the label, %2$s the sentence)
        $joined = _('%1$s. %2$s');
        if (SignInLog::isOverflow((string) $row->event, (string) $row->detail)) {
            // TRANSLATORS: an hour's attempts past the log's hourly limit, such as "12 more attempts in the hour from
            // 14:00, the last at 14:52" (%1$s attempts, %2$s the hour's start, %3$s the last attempt's time)
            $line = sprintf(ngettext('%1$s more attempt in the hour from %2$s, at %3$s',
                '%1$s more attempts in the hour from %2$s, the last at %3$s', $attempts), $count, $first, $last);
            return sprintf($joined, $label, $line);
        }
        if ($attempts > 1) {
            // TRANSLATORS: repeated attempts folded into one row, such as "4 attempts from 14:02 to 14:09" (%1$s
            // attempts, %2$s the first attempt's time, %3$s the last attempt's time)
            $line = sprintf(ngettext('%1$s attempt from %2$s to %3$s', '%1$s attempts from %2$s to %3$s', $attempts),
                $count, $first, $last);
            return sprintf($joined, $label, $line);
        }
        return $label;
    }

    // The row's cells for the page, escaped
    public function cells($row)
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $user = $esc($this->userText($row));
        if ((int) $row->user_id > 0 && (int) $row->user_exists > 0) {
            $user = '<a href="' . $esc(WEB_ROOT . '/admin/users/edit.php?uid=' . (int) $row->user_id) . '">' . $user . '</a>';
        }
        return array(
            '<bdi dir="ltr" class="text-nowrap">' . $esc($this->timeText($row->last_time)) . '</bdi>',
            $esc(SignInLog::eventLabel((string) $row->event, (string) $row->detail)),
            $user,
            '<bdi dir="ltr">' . $esc($row->ip) . '</bdi>',
            $esc(SignInLog::methodLabel((string) $row->method)),
            $esc($this->detailsText($row)));
    }

    // The row's export cells, every text cell through the export's formula protection
    public function exportCells(Export $export, $row)
    {
        return array(
            $this->timeText($row->last_time),
            SignInLog::eventLabel((string) $row->event, (string) $row->detail),
            $export->protectFormula($this->userText($row)),
            $export->protectFormula((string) $row->ip),
            SignInLog::methodLabel((string) $row->method),
            $export->protectFormula($this->detailsText($row)));
    }

    /*
     * The signed-in user's own last rows, for the Recent Sign-In Activity card on Settings -> Security, newest first
     * (the user_time index)
     */
    public function recentFor($user_id, $limit = 10)
    {
        $stmt = $this->pdo->prepare($this->selectSql() . $this->fromSql() . "
              AND sl.user_id = :user_id
            ORDER BY sl.last_time DESC, sl.id DESC
            LIMIT " . max(1, (int) $limit));
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

} //@formatter:on
