<?php
/**
 * /classes/DomainMOD/SslBulk.php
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
 * The SSL Certificates Bulk Updater (bulk/ssl/): the pasted list, how its lines match certificates, the preview kept in
 * the session under a token, and each action's write. The pages draw the forms and the preview, and this class does the
 * rest, so it can be tested.
 *
 * A line matches every certificate whose name is the line, and every certificate linked to a domain whose name is the
 * line, compared in PHP (see matchKey()). Apply acts only on the certificates the preview listed, locked and checked
 * again inside one transaction, and writes nothing when any of them, or the chosen asset, has changed since. A delete's
 * preview is its confirm step, so a delete also matches the list again and deletes nothing when it now matches any
 * other certificates.
 */
class SslBulk
{
    const MAX_BYTES = 102400;       // the most pasted text a list can be, in bytes
    const MAX_LINES = 1000;         // the most lines a list can have (blank lines aren't counted)
    const MAX_LINE_CHARS = 255;     // the longest a line can be, in characters
    const MAX_MATCHES = 1000;       // the most certificates one run can change
    const TOKEN_LIFETIME = 1800;    // seconds a preview can be applied for
    const MAX_TOKENS = 5;           // previews kept per session, the oldest dropped first
    const SESSION_KEY = 's_ssl_bulk_previews';
    const LOCK_CHUNK = 1000;        // certificates locked per statement
    const TEXT_FIELD_CHARS = 255;   // a Text or URL custom field's column
    const MAX_NOTE_BYTES = 65535;   // the longest a note or Text Area value can be, in bytes, as one history value holds

    // The five SSL statuses, by action
    const STATUS_ACTIONS = array('A' => 1, 'PRg' => 5, 'PRn' => 3, 'PO' => 4, 'E' => 0);

    // The fields each action writes, for the Change History's capture (a note adds notes)
    const ACTION_FIELDS = array('AN' => array('notes'), 'FR' => array('expiry_date', 'active', 'notes'),
        'A' => array('active'), 'PRg' => array('active'), 'PRn' => array('active'), 'PO' => array('active'),
        'E' => array('active'), 'CPC' => array('cat_id'), 'CIP' => array('ip_id'), 'CED' => array('expiry_date'),
        'COE' => array('order_expiry_date'), 'COF' => array('order_expiry_date'),
        'CSA' => array('account_id', 'owner_id', 'ssl_provider_id', 'total_cost'), 'CT' => array('type_id', 'total_cost'),
        'UCF' => array(), 'RF' => array(), 'DD' => array());

    // The actions that set the Order Expiry Date, offered only while SslOrderDate::isAvailable()
    const ORDER_DATE_ACTIONS = array('COE', 'COF');

    // The custom field type Copy Order Expiry Date from a Custom Field copies from (Date)
    const DATE_FIELD_TYPE = 4;

    // The certificate columns the preview keeps, and Apply checks again (plus order_expiry_date while order dates are
    // available, see readCertificates())
    const ROW_COLUMNS = array('id', 'name', 'domain_id', 'ssl_provider_id', 'account_id', 'type_id', 'expiry_date', 'active');

    protected $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Every action's name, by its code, in the menu's order (Refresh from Each Site is offered by the page separately)
    public static function actionNames()
    {
        return array(
            'AN' => _('Add a Note'),
            'FR' => _('Renew SSL Certificates (Update Expiry Date, Mark as Active, Add Note)'),
            'A' => _('Mark as Active'),
            'PRg' => _('Mark as Pending (Registration)'),
            'PRn' => _('Mark as Pending (Renewal)'),
            'PO' => _('Mark as Pending (Other)'),
            'E' => _('Mark as Expired'),
            'CPC' => _('Change Category'),
            'CIP' => _('Change IP Address'),
            'CED' => _('Change Expiry Date'),
            'COE' => _('Change Order Expiry Date'),
            'COF' => _('Copy Order Expiry Date from a Custom Field'),
            'CSA' => _('Change SSL Provider Account'),
            'CT' => _('Change Certificate Type'),
            'UCF' => _('Update Custom SSL Field'),
            'RF' => _('Refresh from Each Site'),
            'DD' => _('Delete SSL Certificates'));
    }

    public static function isAction($code)
    {
        return is_string($code) && array_key_exists($code, self::ACTION_FIELDS);
    }

    // Whether an action can be used with this database: the Order Expiry Date actions only once its columns are there
    public static function isOffered($code, \PDO $pdo)
    {
        return self::isAction($code) && (!in_array($code, self::ORDER_DATE_ACTIONS, true) || SslOrderDate::isAvailable($pdo));
    }

    /*
     * Why an Order Expiry Date action can't be used (the database hasn't been upgraded, or a restore took the column
     * away), and when $nothing_changed, that an apply or preview wrote nothing
     */
    public static function orderDateOffMessage($nothing_changed = false)
    {
        return $nothing_changed
            ? _("The Order Expiry Date isn't available until the database is upgraded, so nothing was changed.")
            : _("The Order Expiry Date isn't available until the database is upgraded.");
    }

    // The Change History's action name for an action
    public static function historyAction($code)
    {
        return 'bulk_ssl_' . $code;
    }

    /*
     * A posted value, checked before any helper touches it: array(value, error), with error '' when it can be used. It
     * must be a string (an absent value is '' when $optional, and refused otherwise) and valid UTF-8, since the
     * sanitizer turns malformed UTF-8 into an empty string, which could make a note quietly disappear. A value that's
     * saved ($storable) also mustn't have a character the three-byte utf8 columns can't store (such as an emoji).
     */
    public static function rawValue($value, $optional = true, $storable = false)
    {
        if ($value === null) return $optional ? array('', '') : array('', 'missing');
        if (!is_string($value)) return array('', 'invalid');
        if (!mb_check_encoding($value, 'UTF-8')) return array('', 'encoding');
        if ($storable && preg_match('/[\x{10000}-\x{10FFFF}]/u', $value)) return array('', 'unstorable');
        // A saved value (a note, stored as Sanitize::text() escapes it) is written to every matched certificate, so
        // it's kept to what one history value holds, measured as it's stored
        if ($storable && strlen(htmlspecialchars($value, ENT_QUOTES, 'UTF-8')) > self::MAX_NOTE_BYTES) return array('', 'long');
        return array($value, '');
    }

    // The message for one of rawValue()'s errors
    public static function rawValueMessage($error)
    {
        if ($error === 'unstorable') {
            return _("This has a character DomainMOD can't save, such as an emoji. Please remove it.");
        }
        if ($error === 'encoding') return _('This has characters that are not valid text. Please type it again.');
        if ($error === 'long') return sprintf(_('This is longer than %s. Please shorten it.'), '64 KB');
        return _('Invalid entry, please try again');
    }

    /*
     * The pasted list: array(lines, error). Each line goes through Sanitize::text(), as a certificate's name does when
     * it's saved, then its surrounding whitespace is trimmed. Blank lines are ignored and a repeated line counts once
     * (repeats are found by matchKey(), so two spellings of one hostname are one line). Too much text, too many lines,
     * or a line that's too long (counted in characters) is refused before anything is matched.
     */
    public static function parseList($raw, callable $ascii)
    {
        $raw = (string) $raw;
        if (strlen($raw) > self::MAX_BYTES) return array(array(), 'bytes');

        $sanitize = new Sanitize();
        $lines = array();
        $seen = array();

        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') continue;
            // The pasted line as it is, spaces included
            if (mb_strlen($line, 'UTF-8') > self::MAX_LINE_CHARS) return array(array(), 'length');
            $stored = trim($sanitize->text($trimmed));
            $key = self::matchKey($stored, $ascii);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            // A repeated line counts once, so only distinct lines count toward the limit
            if (count($lines) >= self::MAX_LINES) return array(array(), 'lines');
            $lines[] = $stored;
        }

        return array($lines, '');
    }

    // The message for one of parseList()'s errors
    public static function listMessage($error)
    {
        if ($error === 'bytes') {
            // TRANSLATORS: %s is a size, such as 100 KB.
            return sprintf(_('The list is longer than %s. Please split it and update each part on its own.'), '100 KB');
        }
        if ($error === 'lines') {
            return sprintf(_('The list has more than %s lines. Please split it and update each part on its own.'),
                number_format(self::MAX_LINES));
        }
        if ($error === 'length') {
            return sprintf(_('A line is longer than %s characters. Please check the list.'), number_format(self::MAX_LINE_CHARS));
        }
        return _('Enter the list of SSL certificates to apply the action to');
    }

    /*
     * How a line or a name is compared: a hostname that $ascii accepts (SslQueue::asciiHostname(), which drops a
     * trailing dot and converts to punycode) by that ASCII form, worked out from the unescaped text before any case
     * folding, and anything else by its text folded with mb_strtolower(). $escaped is stored text (Sanitize::text()).
     */
    public static function matchKey($escaped, callable $ascii)
    {
        $plain = trim(htmlspecialchars_decode((string) $escaped, ENT_QUOTES));
        $host = (string) $ascii($plain);
        return $host !== '' ? 'h:' . $host : 't:' . mb_strtolower($plain, 'UTF-8');
    }

    /*
     * Matches the lines to the certificates: array(matched, unmatched), where matched maps each certificate's id to the
     * first line that matched it, in the order of the lines (and by id within a line), and unmatched lists the lines
     * that matched nothing. Each row needs id, name, domain_id, and domain (the linked domain's name, or null).
     */
    public static function match(array $lines, array $rows, callable $ascii)
    {
        $by_key = array();
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $by_key[self::matchKey($row['name'], $ascii)][$id] = true;
            if ((int) $row['domain_id'] !== 0 && (string) ($row['domain'] ?? '') !== '') {
                $by_key[self::matchKey($row['domain'], $ascii)][$id] = true;
            }
        }

        $matched = array();
        $unmatched = array();
        foreach ($lines as $line) {
            $ids = array_keys($by_key[self::matchKey($line, $ascii)] ?? array());
            if (!$ids) {
                $unmatched[] = $line;
                continue;
            }
            sort($ids);
            foreach ($ids as $id) {
                if (!isset($matched[$id])) $matched[$id] = $line;
            }
        }

        return array($matched, $unmatched);
    }

    /*
     * A check box custom field's raw post: '1' when checked, '0' when unchecked, or null when it's refused. An absent
     * custom_fields (the browser sends none when the only field is an unchecked box) or an absent key in it is
     * unchecked, a custom_fields that's present but not an array is refused, '1' is checked, and anything else is
     * refused.
     */
    public static function checkboxValue(array $post, $field_name)
    {
        if (!array_key_exists('custom_fields', $post)) return '0';
        if (!is_array($post['custom_fields'])) return null;
        if (!array_key_exists($field_name, $post['custom_fields'])) return '0';
        return $post['custom_fields'][$field_name] === '1' ? '1' : null;
    }

    /*
     * Why a custom field value can't be saved as shown, or ''. Dates and time stamps are checked as the edit page
     * checks them (CustomField::valueError()). A Text or URL value longer than its column holds, or a Text, URL, or
     * Text Area value with a character the three-byte utf8 columns can't store, would be shortened or replaced by the
     * database.
     */
    public static function customValueError($type_id, $value)
    {
        $type_id = (int) $type_id;
        $value = (string) $value;
        if (!mb_check_encoding($value, 'UTF-8')) return self::rawValueMessage('encoding');
        if ($type_id === 3 && strlen($value) > self::MAX_NOTE_BYTES) return self::rawValueMessage('long');
        $error = CustomField::valueError($type_id, $value);
        if ($error !== '') return $error;

        if (in_array($type_id, array(2, 3, 6), true) && preg_match('/[\x{10000}-\x{10FFFF}]/u', $value)) {
            return self::rawValueMessage('unstorable');
        }
        if (in_array($type_id, array(2, 6), true) && mb_strlen($value, 'UTF-8') > self::TEXT_FIELD_CHARS) {
            return sprintf(_('This can be at most %s characters.'), number_format(self::TEXT_FIELD_CHARS));
        }
        return '';
    }

    /*
     * Saves a preview in the session and returns its token. At most MAX_TOKENS are kept, the oldest dropped first, and
     * expired ones are dropped too.
     */
    public static function saveToken(array &$session, $user_id, array $data, $now)
    {
        $previews = is_array($session[self::SESSION_KEY] ?? null) ? $session[self::SESSION_KEY] : array();
        foreach ($previews as $token => $preview) {
            if (!is_array($preview) || (int) ($preview['created'] ?? 0) + self::TOKEN_LIFETIME < (int) $now) unset($previews[$token]);
        }
        uasort($previews, function ($a, $b) {
            return (int) $a['created'] <=> (int) $b['created'];
        });
        while (count($previews) >= self::MAX_TOKENS) array_shift($previews);

        $token = bin2hex(random_bytes(16));
        $data['user_id'] = (int) $user_id;
        $data['created'] = (int) $now;
        $previews[$token] = $data;
        $session[self::SESSION_KEY] = $previews;

        return $token;
    }

    /*
     * The preview saved under a token: array(data, error), with error '' when it can be used, or 'missing' (never
     * saved, or already used), 'expired', or 'user' (saved for someone else). It stays saved: dropToken() removes it.
     */
    public static function readToken(array $session, $token, $user_id, $now)
    {
        $previews = is_array($session[self::SESSION_KEY] ?? null) ? $session[self::SESSION_KEY] : array();
        if (!is_string($token) || !preg_match('/^[0-9a-f]{32}$/', $token) || !isset($previews[$token])
            || !is_array($previews[$token])) {
            return array(null, 'missing');
        }
        $data = $previews[$token];
        if ((int) $data['created'] + self::TOKEN_LIFETIME < (int) $now) return array(null, 'expired');
        if ((int) $data['user_id'] !== (int) $user_id) return array(null, 'user');
        return array($data, '');
    }

    public static function dropToken(array &$session, $token)
    {
        if (is_string($token) && isset($session[self::SESSION_KEY][$token])) unset($session[self::SESSION_KEY][$token]);
    }

    // The message for one of readToken()'s errors
    public static function tokenMessage($error)
    {
        if ($error === 'expired') {
            return _('That preview has expired. Please check the list and preview it again.');
        }
        return _("That preview can't be applied anymore. Please check the list and preview it again.");
    }

    /*
     * Whether a certificate locked by Apply differs from its row in the preview, for the action: every action needs the
     * same name and domain link, Change SSL Provider Account and Change Certificate Type also the same provider and
     * type, the Order Expiry Date actions also the same order date, and Delete SSL Certificates every value the preview
     * kept (so a certificate renewed after the preview isn't deleted). The order date is compared whenever either row
     * has it, so a preview made before the columns were there never applies after.
     */
    public static function rowChanged($action, array $previewed, $locked)
    {
        if (!is_array($locked)) return true;
        $columns = array('name', 'domain_id');
        if ($action === 'CSA' || $action === 'CT') $columns = array('name', 'domain_id', 'ssl_provider_id', 'type_id');
        if (in_array($action, self::ORDER_DATE_ACTIONS, true)) $columns = array('name', 'domain_id', 'order_expiry_date');
        if ($action === 'DD') {
            $columns = array_diff(self::ROW_COLUMNS, array('id'));
            if (array_key_exists('order_expiry_date', $previewed) || array_key_exists('order_expiry_date', $locked)) {
                $columns[] = 'order_expiry_date';
            }
        }
        foreach ($columns as $column) {
            if ((string) ($previewed[$column] ?? '') !== (string) ($locked[$column] ?? '')) return true;
        }
        return false;
    }

    // The dated line Renew SSL Certificates adds to each certificate's notes
    public static function renewalLine($today, $expiry_date)
    {
        return $today . ' - ' . sprintf(_('SSL Certificate Renewed Until %s'), $expiry_date);
    }

    /*
     * Whether Refresh SSL Certificates would read a certificate, decided as the task decides: its status and expiry
     * date (SslRefreshSchedule::isEligible()), then its Host / Label and linked domain ($host_check,
     * SslRefresh::hostCheck() on the plain name and domain name). Returns array(queued, reason): reason is 'status',
     * 'label', or 'outside' when it isn't queued.
     */
    public static function refreshDecision(array $row, callable $host_check, $now)
    {
        if (!SslRefreshSchedule::isEligible($row['active'], $row['expiry_date'], $now, $row['order_expiry_date'] ?? '')) {
            return array(false, 'status');
        }
        $plain = htmlspecialchars_decode((string) $row['name'], ENT_QUOTES);
        list($status) = $host_check($plain, (string) ($row['domain'] ?? ''));
        return $status === 'ok' ? array(true, '') : array(false, (string) $status);
    }

    /*
     * Why Refresh from Each Site can't be used: the task is off ($turned_off: it was turned off after the preview, so
     * nothing was changed). An administrator is told where to turn it on, and anyone else to ask one.
     */
    public static function refreshOffMessage($is_admin, $turned_off = false)
    {
        if ($turned_off) {
            return $is_admin
                ? _('Refresh SSL Certificates was turned off, so nothing was changed. To use Refresh from Each Site, turn the task on in Administration -> Task Scheduler.')
                : _('Refresh SSL Certificates was turned off, so nothing was changed. To use Refresh from Each Site, ask an administrator to turn the task on.');
        }
        return $is_admin
            ? _('Refresh from Each Site needs the Refresh SSL Certificates task. To use it, turn the task on in Administration -> Task Scheduler.')
            : _('Refresh from Each Site needs the Refresh SSL Certificates task. To use it, ask an administrator to turn the task on.');
    }

    /*
     * Why Refresh SSL Certificates doesn't read a certificate because of its status or expiry date (and, while order dates
     * are available, its Order Expiry Date, the later of which starts an Expired certificate's window)
     */
    public static function refreshStatusReason($order_dates = false)
    {
        if ($order_dates) {
            return sprintf(_('Only live certificates, and Expired ones whose expiry date or order expiry date is on or after the date %s days ago, are checked.'),
                SslRefreshSchedule::NEAR_EXPIRY_DAYS);
        }
        return sprintf(_('Only live certificates, and Expired ones with an expiry date on or after the date %s days ago, are checked.'),
            SslRefreshSchedule::NEAR_EXPIRY_DAYS);
    }

    /*
     * The order dates Copy Order Expiry Date from a Custom Field would copy, from each certificate's value in the Date
     * custom field ($values: id => the stored value, or null for a certificate without a custom field data row): id =>
     * the date, or '' for a certificate skipped because its value is empty, the placeholder date, or not a valid order
     * date (SslOrderDate::isValid())
     */
    public static function copyDates(array $values)
    {
        $copies = array();
        foreach ($values as $id => $value) {
            $value = (string) $value;
            $copies[$id] = SslOrderDate::isValid($value) ? $value : '';
        }
        return $copies;
    }

    /*
     * Each certificate's value in a Date custom field ($field_name, checked by the caller), by id, null for one without a
     * custom field data row. $lock reads them with a shared locking read (inside Apply's transaction).
     */
    public function readFieldValues($field_name, array $ids, $lock = false)
    {
        $values = array();
        foreach ($ids as $id) $values[(int) $id] = null;
        if (!$ids || !preg_match('/^[a-zA-Z_]+$/', (string) $field_name)) return $values;
        foreach (array_chunk(array_map('intval', $ids), self::LOCK_CHUNK) as $chunk) {
            $stmt = $this->pdo->query("
                SELECT ssl_id, `" . $field_name . "` AS value
                FROM ssl_cert_field_data
                WHERE ssl_id IN (" . implode(',', $chunk) . ")
                ORDER BY ssl_id, id" . ($lock ? "
                LOCK IN SHARE MODE" : ""));
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                // The first row counts, as ssl/edit.php reads one row per certificate
                if (($values[(int) $row['ssl_id']] ?? null) === null) $values[(int) $row['ssl_id']] = (string) $row['value'];
            }
            $stmt->closeCursor();
        }
        return $values;
    }

    /*
     * Every certificate's id, name, domain link, provider, account, type, expiry date, status, and (while order dates are
     * available) Order Expiry Date, with the names the preview shows, read in one statement (so one snapshot), by id
     */
    public function readCertificates()
    {
        $stmt = $this->pdo->query("
            SELECT c.id, c.`name`, c.domain_id, d.domain, c.ssl_provider_id, p.`name` AS provider_name, c.account_id,
                a.username AS account_username, c.type_id, t.type AS type_name, c.expiry_date, c.active"
                . (SslOrderDate::isAvailable($this->pdo) ? ", c.order_expiry_date" : "") . "
            FROM ssl_certs AS c
            LEFT JOIN domains AS d ON d.id = c.domain_id
            LEFT JOIN ssl_providers AS p ON p.id = c.ssl_provider_id
            LEFT JOIN ssl_accounts AS a ON a.id = c.account_id
            LEFT JOIN ssl_cert_types AS t ON t.id = c.type_id
            ORDER BY c.id");
        $rows = array();
        // A domain_id whose domain is gone keeps its stored value (Apply compares it), with no domain name (null)
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) $rows[(int) $row['id']] = $row;
        $stmt->closeCursor();
        return $rows;
    }

    /*
     * The chosen asset's details as the preview shows them and Apply checks them, or null when it doesn't exist. $lock
     * reads it with a shared locking read (inside Apply's transaction).
     */
    public function readAsset($action, $id, $lock = false)
    {
        $id = (int) $id;
        $share = $lock ? "\n            LOCK IN SHARE MODE" : '';
        if ($action === 'CPC') {
            $sql = "SELECT id, `name` FROM categories WHERE id = :id" . $share;
        } elseif ($action === 'CIP') {
            $sql = "SELECT id, `name`, ip FROM ip_addresses WHERE id = :id" . $share;
        } elseif ($action === 'CSA') {
            $sql = "SELECT id, username, ssl_provider_id, owner_id FROM ssl_accounts WHERE id = :id" . $share;
        } elseif ($action === 'CT') {
            $sql = "SELECT id, type FROM ssl_cert_types WHERE id = :id" . $share;
        } elseif ($action === 'UCF') {
            $sql = "SELECT id, `name`, field_name, type_id FROM ssl_cert_fields WHERE id = :id" . $share;
        } elseif ($action === 'COF') {
            $sql = "SELECT id, `name`, field_name, type_id FROM ssl_cert_fields WHERE id = :id AND type_id = " . self::DATE_FIELD_TYPE . $share;
        } else {
            return null;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue('id', $id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$row) return null;

        if ($action === 'CSA') {
            foreach (array('provider' => array('ssl_providers', 'ssl_provider_id'), 'owner' => array('owners', 'owner_id')) as $key => $source) {
                $stmt = $this->pdo->prepare("SELECT `name` FROM " . $source[0] . " WHERE id = :id" . $share);
                $stmt->bindValue('id', (int) $row[$source[1]], \PDO::PARAM_INT);
                $stmt->execute();
                $name = $stmt->fetchColumn();
                $stmt->closeCursor();
                if ($name === false) return null;
                $row[$key . '_name'] = (string) $name;
            }
        }
        if (($action === 'UCF' || $action === 'COF') && !preg_match('/^[a-zA-Z_]+$/', (string) $row['field_name'])) return null;

        foreach ($row as $key => $value) $row[$key] = (string) $value;
        return $row;
    }

    // Whether Refresh SSL Certificates is on ($lock reads its scheduler row with a shared locking read)
    public function refreshTaskOn($lock = false)
    {
        $stmt = $this->pdo->query("
            SELECT active
            FROM scheduler
            WHERE slug = 'ssl-refresh'
            LIMIT 1" . ($lock ? "
            LOCK IN SHARE MODE" : ""));
        $active = $stmt->fetchColumn();
        $stmt->closeCursor();
        return (string) $active === '1';
    }

    /*
     * Applies a preview: array(outcome, details). Outcomes: 'done' (with count, and for an account or type change
     * no_fee, the certificates this run left without a fee), 'changed' (a certificate or the chosen asset isn't what
     * the preview showed: nothing was written), 'gone' (the chosen asset was deleted), 'task_off' (Refresh SSL
     * Certificates was turned off), 'order_off' (an Order Expiry Date action, while the columns aren't there), and 'busy' (a deadlock, a lock wait timeout, or the fee lock: nothing was written,
     * and the same preview can be applied again). Any other error is thrown, after the rollback.
     *
     * $preview is the token's data: action, values, assets, rows (id => row), queued (Refresh), sources and copies (Copy
     * Order Expiry Date from a Custom Field: each certificate's field value, and the date it gets or '' when skipped),
     * and list_lines (the list's lines). $host_check is SslRefresh::hostCheck(), $ssl_queue the SslQueue whose deleteStatus() a delete
     * calls, and $ascii SslQueue::asciiHostname(), which a delete matches the lines with again (see match()): without
     * it, or without the lines, a delete counts as changed.
     */
    public function apply(array $preview, $user_id, $timestamp, $today, callable $host_check, $ssl_queue, $now = null,
        ?callable $ascii = null)
    {
        $fixed_now = $now;
        $action = (string) $preview['action'];
        $values = $preview['values'];
        $rows = $preview['rows'];
        $ids = array_map('intval', array_keys($rows));
        sort($ids);
        $note = (string) ($values['note'] ?? '');
        $pdo = $this->pdo;
        $history_op = null;

        try {

            // REPEATABLE READ, so the locking reads' locks hold even on a server whose default is READ COMMITTED
            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
            $pdo->beginTransaction();

            // 1. The action is recorded in the Change History, in the same transaction, before any other lock
            $history_op = (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_BULK, (int) $user_id,
                self::historyAction($action), $note);

            // Refresh: the task's row, shared-locked until the commit, so it can't be turned off in between
            if ($action === 'RF' && !$this->refreshTaskOn(true)) return $this->stop($history_op, 'task_off');

            // The Order Expiry Date actions: only while the columns are there (a restore may have taken them away)
            if (in_array($action, self::ORDER_DATE_ACTIONS, true)) {
                SslOrderDate::resetAvailable();
                if (!SslOrderDate::isAvailable($pdo)) return $this->stop($history_op, 'order_off');
            }

            // 2. An account or type change: the fee lock, then the chosen account (with its provider and owner) or type
            $fees = array();
            if ($action === 'CSA' || $action === 'CT') {
                try {
                    $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(defined('DB_NAME') ? DB_NAME : ''), 0, 12));
                } catch (RestoreLockException $e) {
                    return $this->stop($history_op, 'busy');
                }
            }

            // 2 to 4. The chosen asset or custom field, shared-locked and checked against the preview
            if (in_array($action, array('CPC', 'CIP', 'CSA', 'CT', 'UCF', 'COF'), true)) {
                $asset = $this->readAsset($action, (int) $values['asset_id'], true);
                if ($asset === null) return $this->stop($history_op, 'gone');
                // Compared strictly, so a renamed asset whose names look like the same number still counts as changed
                if ($asset !== $preview['asset']) return $this->stop($history_op, 'changed');
            }

            if ($action === 'CSA' || $action === 'CT') {
                $pairs = array();
                foreach ($rows as $row) {
                    $provider_id = $action === 'CSA' ? (int) $preview['asset']['ssl_provider_id'] : (int) $row['ssl_provider_id'];
                    $type_id = $action === 'CT' ? (int) $values['asset_id'] : (int) $row['type_id'];
                    $pairs[$provider_id . '-' . $type_id] = array($provider_id, $type_id);
                }
                $fees = $this->readFees($pairs);
            }

            // 5. The previewed certificates, locked by primary key in ascending id order, and checked against the
            //    preview
            $locked = $this->lockCertificates($ids);
            foreach ($rows as $id => $row) {
                if (self::rowChanged($action, $row, $locked[(int) $id] ?? null)) return $this->stop($history_op, 'changed');
            }

            if ($action === 'RF') {

                // Decided again now the locks are held (the wait may have crossed midnight), as the preview decided it
                $now = $fixed_now ?? time();
                $queued = array();
                foreach ($locked as $id => $row) {
                    list($is_queued) = self::refreshDecision($row, $host_check, $now);
                    if ($is_queued) $queued[] = (int) $id;
                }
                sort($queued);
                $previewed = array_map('intval', $preview['queued']);
                sort($previewed);
                if ($queued !== $previewed) return $this->stop($history_op, 'changed');

                foreach ($queued as $id) SslRefresh::makeDue($pdo, $id, $now);
                $history_op->finish();
                $pdo->commit();
                return array('done', array('count' => count($queued)));

            }

            if ($action === 'DD') {

                // The list matched again, now the previewed certificates are locked: a certificate that matches it now
                // and wasn't shown, or one shown that no longer matches, means it isn't what the confirm step showed
                if ($ascii === null || !is_array($preview['list_lines'] ?? null)) return $this->stop($history_op, 'changed');
                $matched_now = array_map('intval', array_keys(self::match($preview['list_lines'], $this->readCertificates(), $ascii)[0]));
                sort($matched_now);
                if ($matched_now !== $ids) return $this->stop($history_op, 'changed');

                // The delete rows, with snapshots read under the locks already held, then what the edit page's delete
                // removes
                $history_op->deleting('ssl', $ids, true);
                foreach (array_chunk($ids, self::LOCK_CHUNK) as $chunk) {
                    $in = implode(', ', array_fill(0, count($chunk), '?'));
                    $pdo->prepare("DELETE FROM ssl_certs WHERE id IN (" . $in . ")")->execute($chunk);
                    $pdo->prepare("DELETE FROM ssl_cert_field_data WHERE ssl_id IN (" . $in . ")")->execute($chunk);
                    $ssl_queue->deleteStatus($chunk);
                }
                $history_op->finish();
                $pdo->commit();
                return array('done', array('count' => count($ids)));

            }

            // Copy Order Expiry Date from a Custom Field: the field's values, read again under the locks, must be the
            // ones the preview showed, and only the certificates with a valid date are written
            $write_ids = $ids;
            if ($action === 'COF') {
                $sources = $preview['sources'] ?? null;
                if (!is_array($sources)) return $this->stop($history_op, 'changed');
                $now_values = $this->readFieldValues((string) $preview['asset']['field_name'], $ids, true);
                foreach ($ids as $id) {
                    if (!array_key_exists($id, $sources) || $sources[$id] !== $now_values[$id]) return $this->stop($history_op, 'changed');
                }
                $copies = self::copyDates($now_values);
                $write_ids = array_values(array_filter($ids, function ($id) use ($copies) {
                    return $copies[$id] !== '';
                }));
                $preview['copies'] = $copies;
            }

            // 6. The capture, writes, and comparison, in chunks sized by the Change History's budget for the fields
            //    written
            $fields = self::ACTION_FIELDS[$action];
            if ($note !== '') $fields[] = 'notes';
            $fields = array_values(array_unique($fields));
            $custom = $action === 'UCF' ? array((string) $preview['asset']['field_name']) : array();
            $no_fee = 0;

            foreach (array_chunk($this->pastedOrder($write_ids, $preview['order'] ?? array()), $this->chunkSizeFor($fields, $custom, $preview)) as $chunk) {
                $history_before = $history_op->capture('ssl', $chunk, $fields, $custom ?: false);
                $no_fee += $this->write($action, $chunk, $values, $preview, $rows, $fees, $timestamp, $today);
                $history_op->compare($history_before);
            }

            $history_op->finish();
            $pdo->commit();
            return array('done', array('count' => count($write_ids), 'no_fee' => $no_fee));

        } catch (\PDOException $e) {

            if ($pdo->inTransaction()) $pdo->rollBack();
            if (self::isBusy($e)) return array('busy', array());
            throw $e;

        } catch (\Throwable $e) {

            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;

        }
    }

    // A deadlock (1213) or a row lock wait timeout (1205)
    public static function isBusy(\Throwable $e)
    {
        return $e instanceof \PDOException && in_array((int) ($e->errorInfo[1] ?? 0), array(1205, 1213), true);
    }

    // Rolls back an apply that writes nothing
    protected function stop($history_op, $outcome)
    {
        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        return array($outcome, array());
    }

    // The ids in the order their lines were pasted (the preview's order), so the Change History lists them that way
    protected function pastedOrder(array $ids, array $order)
    {
        $order = array_values(array_intersect(array_map('intval', $order), $ids));
        return array_values(array_unique(array_merge($order, $ids)));
    }

    // How many certificates a chunk holds, from the kinds of the fields written (see
    // ChangeHistoryOperation::chunkSizeFor())
    protected function chunkSizeFor(array $fields, array $custom, array $preview)
    {
        $long = 0;
        $short = 0;
        foreach ($fields as $field) (ChangeHistory::FIELDS['ssl'][$field] ?? '') === 'long' ? $long++ : $short++;
        foreach ($custom as $field) (int) ($preview['asset']['type_id'] ?? 0) === 3 ? $long++ : $short++;
        return ChangeHistoryOperation::chunkSizeFor($long, $short);
    }

    /*
     * Locks the certificates by primary key, in ascending id order and in chunks, and returns their rows by id (a
     * certificate deleted since the preview isn't there)
     */
    protected function lockCertificates(array $ids)
    {
        $locked = array();
        foreach (array_chunk($ids, self::LOCK_CHUNK) as $chunk) {
            $stmt = $this->pdo->query("
                SELECT c.id, c.`name`, c.domain_id, c.ssl_provider_id, c.account_id, c.type_id, c.expiry_date, c.active,"
                    . (SslOrderDate::isAvailable($this->pdo) ? " c.order_expiry_date," : "") . "
                    (SELECT d.domain FROM domains AS d WHERE d.id = c.domain_id) AS domain
                FROM ssl_certs AS c FORCE INDEX (PRIMARY)
                WHERE c.id IN (" . implode(',', array_map('intval', $chunk)) . ")
                ORDER BY c.id
                FOR UPDATE");
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) $locked[(int) $row['id']] = $row;
            $stmt->closeCursor();
        }
        return $locked;
    }

    /*
     * The fees for each provider and type pair (array(provider_id, type_id)), with shared locking reads so the fee and
     * cost written are the current ones: array('provider-type' => array(fee_id, total_cost)), with no entry for a pair
     * without a fee. Each pair's fee is the one FeeAssign::pickId() would give it (the one most of its certificates use,
     * the lowest id on a tie), for the certificates that move into the pair, and a certificate that stays in its pair
     * keeps its own valid fee (see write()).
     */
    protected function readFees(array $pairs)
    {
        $fees = array();
        foreach ($pairs as $key => $pair) {
            $stmt = $this->pdo->prepare("
                SELECT f.id, (f.renewal_fee + f.misc_fee) AS total_cost
                FROM ssl_fees AS f
                WHERE f.ssl_provider_id = :provider_id
                  AND f.type_id = :type_id
                ORDER BY (SELECT COUNT(*) FROM ssl_certs AS u WHERE u.fee_id = f.id AND u.ssl_provider_id = f.ssl_provider_id AND u.type_id = f.type_id) DESC, f.id ASC
                LIMIT 1
                LOCK IN SHARE MODE");
            $stmt->bindValue('provider_id', (int) $pair[0], \PDO::PARAM_INT);
            $stmt->bindValue('type_id', (int) $pair[1], \PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if ($row) $fees[$key] = array((int) $row['id'], (string) $row['total_cost']);
        }
        return $fees;
    }

    // One chunk's writes, returning how many certificates it left without a fee (an account or type change)
    protected function write($action, array $chunk, array $values, array $preview, array $rows, array $fees, $timestamp, $today)
    {
        $pdo = $this->pdo;
        $note = (string) ($values['note'] ?? '');
        $no_fee = 0;

        if ($action === 'UCF') {
            $this->writeCustomField($chunk, (string) $preview['asset']['field_name'], (string) $values['custom_value'], $timestamp);
            if ($note !== '') {
                foreach ($chunk as $id) $this->update($id, '', array(), $note, $timestamp);
            }
            return 0;
        }

        foreach ($chunk as $id) {

            $set = array();
            $binds = array();

            if ($action === 'AN') {
                // Only the note, at the top
            } elseif (isset(self::STATUS_ACTIONS[$action])) {
                $set[] = 'active = :new_active';
                $binds['new_active'] = array(self::STATUS_ACTIONS[$action], \PDO::PARAM_INT);
            } elseif ($action === 'FR') {
                $set[] = 'expiry_date = :new_expiry';
                $set[] = "active = '1'";
                $binds['new_expiry'] = array((string) $values['date'], \PDO::PARAM_STR);
                $renewal = self::renewalLine($today, (string) $values['date']);
                $set[] = "notes = CONCAT(" . ($note !== '' ? ":new_notes, '\r\n\r\n', " : '') . ":renewal_line, '\r\n\r\n', notes)";
                $binds['renewal_line'] = array($renewal, \PDO::PARAM_LOB);
            } elseif ($action === 'CED') {
                $set[] = 'expiry_date = :new_expiry';
                $binds['new_expiry'] = array((string) $values['date'], \PDO::PARAM_STR);
            } elseif ($action === 'COE' || $action === 'COF') {
                // An empty date clears it (Change Order Expiry Date only: Copy writes only certificates with a date)
                $order_date = $action === 'COE' ? (string) $values['date'] : (string) $preview['copies'][$id];
                $set[] = 'order_expiry_date = :new_order_expiry';
                $binds['new_order_expiry'] = array(SslOrderDate::stored($order_date), \PDO::PARAM_STR);
            } elseif ($action === 'CPC') {
                $set[] = 'cat_id = :new_id';
                $binds['new_id'] = array((int) $values['asset_id'], \PDO::PARAM_INT);
            } elseif ($action === 'CIP') {
                $set[] = 'ip_id = :new_id';
                $binds['new_id'] = array((int) $values['asset_id'], \PDO::PARAM_INT);
            } elseif ($action === 'CSA' || $action === 'CT') {
                $provider_id = $action === 'CSA' ? (int) $preview['asset']['ssl_provider_id'] : (int) $rows[$id]['ssl_provider_id'];
                $type_id = $action === 'CT' ? (int) $values['asset_id'] : (int) $rows[$id]['type_id'];
                $fee = $fees[$provider_id . '-' . $type_id] ?? null;
                // A certificate that stays with its provider and type keeps its own fee when that's valid, so a group
                // with more than one fee never has a priced certificate moved onto another (see FeeAssign::itemFee()).
                // Its fee is read from its row, already locked in step 5, since the preview's rows don't carry it.
                if ($fee && (int) $rows[$id]['ssl_provider_id'] === $provider_id && (int) $rows[$id]['type_id'] === $type_id) {
                    $stmt = $pdo->prepare("SELECT fee_id FROM ssl_certs WHERE id = :id FOR UPDATE");
                    $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
                    $stmt->execute();
                    $own_fee_id = (int) $stmt->fetchColumn();
                    $stmt->closeCursor();
                    if ($own_fee_id !== $fee[0]) {
                        $own = FeeAssign::itemFee($pdo, 'ssl', array('ssl_provider_id' => $provider_id, 'type_id' => $type_id),
                            $own_fee_id);
                        if ($own[0] !== 0) $fee = array($own[0], (string) $own[1]);
                    }
                }
                if ($action === 'CSA') {
                    $set[] = 'account_id = :new_account_id';
                    $set[] = 'ssl_provider_id = :new_provider_id';
                    $set[] = 'owner_id = :new_owner_id';
                    $binds['new_account_id'] = array((int) $values['asset_id'], \PDO::PARAM_INT);
                    $binds['new_provider_id'] = array($provider_id, \PDO::PARAM_INT);
                    $binds['new_owner_id'] = array((int) $preview['asset']['owner_id'], \PDO::PARAM_INT);
                } else {
                    $set[] = 'type_id = :new_type_id';
                    $binds['new_type_id'] = array($type_id, \PDO::PARAM_INT);
                }
                $set[] = 'fee_id = :fee_id';
                $set[] = 'fee_fixed = :fee_fixed';
                $set[] = 'total_cost = :total_cost';
                $binds['fee_id'] = array($fee ? $fee[0] : 0, \PDO::PARAM_INT);
                $binds['fee_fixed'] = array($fee ? 1 : 0, \PDO::PARAM_INT);
                $binds['total_cost'] = array($fee ? $fee[1] : '0', \PDO::PARAM_STR);
                if (!$fee) $no_fee++;
            }

            $this->update($id, implode(', ', $set), $binds, $action === 'FR' ? '' : $note, $timestamp, $action === 'FR' ? $note : '');

        }

        return $no_fee;
    }

    /*
     * Updates one certificate: $set (the action's columns), the note at the top of its notes (unless the action's own
     * notes line carries it, $line_note), and update_time
     */
    protected function update($id, $set, array $binds, $note, $timestamp, $line_note = '')
    {
        $parts = array();
        if ($set !== '') $parts[] = $set;
        if ($note !== '') $parts[] = "notes = CONCAT(:new_notes, '\r\n\r\n', notes)";
        $parts[] = 'update_time = :update_time';

        $stmt = $this->pdo->prepare("
            UPDATE ssl_certs
            SET " . implode(",\n                ", $parts) . "
            WHERE id = :id");
        foreach ($binds as $name => $bind) $stmt->bindValue($name, $bind[0], $bind[1]);
        if ($note !== '' || $line_note !== '') $stmt->bindValue('new_notes', $note !== '' ? $note : $line_note, \PDO::PARAM_LOB);
        $stmt->bindValue('update_time', (string) $timestamp, \PDO::PARAM_STR);
        $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /*
     * Writes one custom field's value: a certificate with a data row gets it updated, and one without gets a row added,
     * as ssl/add.php adds it. The existing rows are read first with a locking read on the ssl_id index, which also
     * blocks another insert for that certificate until the commit, so no second row appears.
     */
    protected function writeCustomField(array $chunk, $field_name, $value, $timestamp)
    {
        $in = implode(', ', array_fill(0, count($chunk), '?'));
        $stmt = $this->pdo->prepare("
            SELECT ssl_id
            FROM ssl_cert_field_data
            WHERE ssl_id IN (" . $in . ")
            FOR UPDATE");
        $stmt->execute(array_values($chunk));
        $have = array_flip(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
        $stmt->closeCursor();

        foreach ($chunk as $id) {
            if (!isset($have[(int) $id])) {
                $stmt = $this->pdo->prepare("
                    INSERT INTO ssl_cert_field_data
                    (ssl_id, insert_time)
                    VALUES
                    (:ssl_id, :timestamp)");
                $stmt->bindValue('ssl_id', (int) $id, \PDO::PARAM_INT);
                $stmt->bindValue('timestamp', (string) $timestamp, \PDO::PARAM_STR);
                $stmt->execute();
            }
            $stmt = $this->pdo->prepare("
                UPDATE ssl_cert_field_data
                SET `" . $field_name . "` = :value,
                    update_time = :timestamp
                WHERE ssl_id = :ssl_id");
            $stmt->bindValue('value', $value, \PDO::PARAM_STR);
            $stmt->bindValue('timestamp', (string) $timestamp, \PDO::PARAM_STR);
            $stmt->bindValue('ssl_id', (int) $id, \PDO::PARAM_INT);
            $stmt->execute();
            $stmt = $this->pdo->prepare("
                UPDATE ssl_certs
                SET update_time = :timestamp
                WHERE id = :id");
            $stmt->bindValue('timestamp', (string) $timestamp, \PDO::PARAM_STR);
            $stmt->bindValue('id', (int) $id, \PDO::PARAM_INT);
            $stmt->execute();
        }
    }

} //@formatter:on
