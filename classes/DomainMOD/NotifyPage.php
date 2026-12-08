<?php
/**
 * /classes/DomainMOD/NotifyPage.php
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
 * What Settings -> Notifications and Administration -> Notifications share (see Notify): a page's owner, the form's
 * choices and fields, the save, and the list. Each page file keeps its own bootstrap, checks, POST handling, and
 * redirects, as every other page does, and calls these for the parts the two kinds of channel have in common. $page is
 * 'settings' (a user's own channels) or 'admin' (the system channels, user_id 0).
 */
class NotifyPage
{
    const MAX_NAME = 100; // characters a channel's name can have, counted as it's stored (HTML-escaped)

    // The owner's id the page works with: the signed-in user's, or 0 for the system channels
    public static function ownerId($page, array $session)
    {
        return $page === 'admin' ? 0 : (int) ($session['s_user_id'] ?? 0);
    }

    // The page's folder, from the application root
    public static function folder($page)
    {
        return $page === 'admin' ? '/admin/notifications/' : '/settings/notifications/';
    }

    // The types a page offers: Email to me only on the personal page, and only while the user has none
    public static function types($page, array $channels = array(), $editing_id = 0)
    {
        $types = array();
        foreach (array_keys(NotifyServices::TYPES) as $type) {
            if ($type === 'email') {
                if ($page === 'admin') continue;
                foreach ($channels as $channel) {
                    if ((string) $channel['type'] === 'email' && (int) $channel['id'] !== (int) $editing_id) continue 2;
                }
            }
            $types[] = $type;
        }
        return $types;
    }

    // A new channel's choices: every alert on, the default sources, the default reminder days, and for a system channel
    // the creating administrator's language and time zone
    public static function defaults($page, array $session)
    {
        return array('name' => '', 'send_reminders' => 1, 'reminder_days' => Notify::DEFAULT_REMINDER_DAYS, 'remind_expired' => 1,
            'change_fields' => NotifyFields::allFieldCodes(), 'change_sources' => NotifyFields::DEFAULT_SOURCES,
            'expiry_earlier_only' => 0, 'change_delivery' => 'immediate', 'allow_private' => 0,
            'language' => $page === 'admin' ? (string) ($session['s_default_language'] ?? 'en_US.UTF-8') : '',
            'timezone' => $page === 'admin' ? (string) ($session['s_default_timezone'] ?? 'UTC') : '');
    }

    // A stored channel's choices, in the form's shape
    public static function choicesOf(array $channel)
    {
        return array('name' => htmlspecialchars_decode((string) $channel['name'], ENT_QUOTES),
            'send_reminders' => (int) $channel['send_reminders'], 'reminder_days' => implode(',', array_reverse(Notify::offsets($channel['reminder_days']))),
            'remind_expired' => (int) $channel['remind_expired'],
            'change_fields' => NotifyFields::listOf($channel['change_fields'], NotifyFields::allFieldCodes()),
            'change_sources' => NotifyFields::listOf($channel['change_sources'], array_keys(NotifyFields::SOURCE_GROUPS)),
            'expiry_earlier_only' => (int) $channel['expiry_earlier_only'],
            'change_delivery' => (string) $channel['change_delivery'] === 'daily' ? 'daily' : 'immediate',
            'allow_private' => (int) $channel['allow_private'], 'language' => (string) $channel['language'],
            'timezone' => (string) $channel['timezone']);
    }

    // A field's posted checkbox name
    public static function fieldName($code)
    {
        return 'new_field_' . str_replace(':', '_', $code);
    }

    /*
     * The posted choices, checked: array(choices, errors), errors being posted field name => message. The reminder
     * days are up to five whole numbers from 0 to 180, separated by commas.
     */
    public static function postedChoices(array $post, $page, \PDO $pdo)
    {
        $text = function ($name) use ($post) {
            return is_string($post[$name] ?? null) ? trim($post[$name]) : '';
        };
        $ticked = function ($name) use ($post) {
            return ($post[$name] ?? '') === '1' ? 1 : 0;
        };
        $errors = array();
        $choices = array('name' => $text('new_name'), 'send_reminders' => $ticked('new_send_reminders'),
            'reminder_days' => $text('new_reminder_days'), 'remind_expired' => $ticked('new_remind_expired'),
            'change_fields' => array(), 'change_sources' => array(), 'expiry_earlier_only' => $ticked('new_expiry_earlier_only'),
            'change_delivery' => $text('new_change_delivery') === 'daily' ? 'daily' : 'immediate',
            'allow_private' => $page === 'admin' ? $ticked('new_allow_private') : 0, 'language' => '', 'timezone' => '');
        foreach (NotifyFields::allFieldCodes() as $code) {
            if ($ticked(self::fieldName($code))) $choices['change_fields'][] = $code;
        }
        foreach (array_keys(NotifyFields::SOURCE_GROUPS) as $group) {
            if ($ticked('new_source_' . $group)) $choices['change_sources'][] = $group;
        }
        if ($choices['name'] === '' || mb_strlen(htmlspecialchars($choices['name'], ENT_QUOTES, 'UTF-8'), 'UTF-8') > self::MAX_NAME || preg_match('/[\x00-\x1f\x7f]/', $choices['name'])) {
            // TRANSLATORS: %s is a number of characters
            $errors['new_name'] = sprintf(ngettext('Enter a name of up to %s character.', 'Enter a name of up to %s characters.', self::MAX_NAME), self::MAX_NAME);
        } elseif (preg_match('/[\x{10000}-\x{10FFFF}]/u', $choices['name'])) {
            // The database's utf8 columns can't hold four-byte characters
            $errors['new_name'] = _("The name can't include emoji or other symbols outside the basic character set.");
        }
        $days = array_values(array_filter(array_map('trim', explode(',', $choices['reminder_days'])), 'strlen'));
        $valid_days = count($days) <= 5;
        foreach ($days as $day) {
            if (!ctype_digit($day) || (int) $day > Notify::MAX_REMINDER_DAYS) $valid_days = false;
        }
        if ($choices['send_reminders'] === 1 && ($days === array() || !$valid_days)) {
            $errors['new_reminder_days'] = _('Enter up to five numbers of days from 0 to 180, separated by commas, such as 30,7,1.');
        } elseif ($valid_days && $days !== array()) {
            $choices['reminder_days'] = implode(',', array_reverse(Notify::offsets(implode(',', $days))));
        } elseif ($choices['send_reminders'] === 0) {
            $choices['reminder_days'] = Notify::DEFAULT_REMINDER_DAYS;
        }
        if ($page === 'admin') {
            $choices['language'] = $text('new_language');
            $choices['timezone'] = $text('new_timezone');
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM languages WHERE language = :language");
            $stmt->bindValue('language', $choices['language'], \PDO::PARAM_STR);
            $stmt->execute();
            if ((int) $stmt->fetchColumn() === 0) $errors['new_language'] = _('Choose a language.');
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM timezones WHERE timezone = :timezone");
            $stmt->bindValue('timezone', $choices['timezone'], \PDO::PARAM_STR);
            $stmt->execute();
            if ((int) $stmt->fetchColumn() === 0) $errors['new_timezone'] = _('Choose a time zone.');
        }
        // A field whose text isn't valid UTF-8 is refused (it can't be escaped, stored, or sent as JSON)
        foreach ($post as $name => $value) {
            if (is_string($value) && !isset($errors[$name]) && !mb_check_encoding($value, 'UTF-8')) {
                $errors[$name] = _("This field has characters that can't be used.");
            }
        }
        return array($choices, $errors);
    }

    /*
     * Saves a channel (a new one when $channel_id is 0) in one transaction: the credential writer and the settings row
     * lock, the fresh, locked authorization (Notify::lockedAuthorization()), the limits, then the row. A new destination
     * raises the revision (Notify::destinationEdited()), and a change to the reminder choices restarts the reminder scan.
     * $read (an edit's) is readMark() of the channel as the edit form showed it. Returns array(result,
     * channel id), result being 'ok', 'gone' (the channel no longer exists), 'changed' (the channel changed since $read),
     * 'limit', 'email' (the user already has an Email to me channel), 'actor' (the authorization failed), or a
     * credential message.
     */
    public static function save(\PDO $pdo, array $session, $page, $channel_id, $type, array $choices, array $config, array $secrets, $read = null)
    {
        $owner = self::ownerId($page, $session);
        $kind = NotifyServices::kind($type);
        $secrets_json = $secrets === array() ? '' : NotifyServices::encode($secrets);
        $config_json = NotifyServices::encode($config);
        $display = NotifyServices::displayTarget($type, $config, $secrets);
        $pdo->beginTransaction();
        try {
            $writer = KeyState::writer($pdo);
            $writer->check('notification_channels', 'secrets', $secrets_json);
            if (Notify::lockedAuthorization($pdo, $page === 'admin', $session) !== '') {
                $pdo->rollBack();
                return array('actor', $channel_id);
            }
            $owned = $pdo->prepare("
                SELECT id, type
                FROM notification_channels
                WHERE user_id = :user_id
                FOR UPDATE");
            $owned->bindValue('user_id', $owner, \PDO::PARAM_INT);
            $owned->execute();
            $rows = $owned->fetchAll(\PDO::FETCH_ASSOC);
            $owned->closeCursor();
            $existing = null;
            foreach ($rows as $row) {
                if ((int) $row['id'] === (int) $channel_id) $existing = $row;
                if ($type === 'email' && (string) $row['type'] === 'email' && (int) $row['id'] !== (int) $channel_id) {
                    $pdo->rollBack();
                    return array('email', $channel_id);
                }
            }
            if ((int) $channel_id > 0 && $existing === null) {
                $pdo->rollBack();
                return array('gone', $channel_id);
            }
            if ((int) $channel_id === 0 && count($rows) >= ($page === 'admin' ? Notify::MAX_SYSTEM : Notify::MAX_PER_USER)) {
                $pdo->rollBack();
                return array('limit', 0);
            }
            $now = Notify::utc();
            $values = array('name' => htmlspecialchars($choices['name'], ENT_QUOTES, 'UTF-8'), 'type' => $type, 'kind' => $kind,
                'config' => $config_json, 'display_target' => preg_replace('/[\x{10000}-\x{10FFFF}]/u', "\u{FFFD}", mb_substr($display, 0, 255, 'UTF-8')),
                // The private network box applies only to a self-hosted type (the fixed hosts never show it)
                'allow_private' => NotifyServices::hasServer($type) ? (int) $choices['allow_private'] : 0, 'language' => $choices['language'],
                'timezone' => $choices['timezone'], 'send_reminders' => (int) $choices['send_reminders'],
                'reminder_days' => $choices['reminder_days'], 'remind_expired' => (int) $choices['remind_expired'],
                'change_types' => implode(',', NotifyFields::CHANGE_TYPES),
                'change_fields' => implode(',', $choices['change_fields']), 'change_sources' => implode(',', $choices['change_sources']),
                'expiry_earlier_only' => (int) $choices['expiry_earlier_only'], 'change_delivery' => $choices['change_delivery']);
            if ((int) $channel_id === 0) {
                $columns = array_keys($values);
                $stmt = $pdo->prepare("
                    INSERT INTO notification_channels
                    (user_id, " . implode(', ', $columns) . ", destination_since, created_by, insert_time, update_time)
                    VALUES
                    (:user_id, :" . implode(', :', $columns) . ", :destination_since, :created_by, :insert_time, :update_time)");
                $stmt->bindValue('user_id', $owner, \PDO::PARAM_INT);
                foreach ($values as $column => $value) $stmt->bindValue($column, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
                $stmt->bindValue('destination_since', $now, \PDO::PARAM_STR);
                $stmt->bindValue('created_by', (int) ($session['s_user_id'] ?? 0), \PDO::PARAM_INT);
                $stmt->bindValue('insert_time', $now, \PDO::PARAM_STR);
                $stmt->bindValue('update_time', $now, \PDO::PARAM_STR);
                $stmt->execute();
                $channel_id = (int) $pdo->lastInsertId();
            } else {
                $channel = Notify::ownedChannel($pdo, $channel_id, $owner, true);
                // The saved values the form kept (blank secret fields) belong to what the edit form showed: if anything
                // the form shows changed since, nothing is saved, so a newer change is kept
                if ($read !== null && !hash_equals(self::readMark($channel), (string) $read)) {
                    $pdo->rollBack();
                    return array('changed', $channel_id);
                }
                list($old_config, $old_secrets, $old_state) = Notify::channelValues($channel);
                $old_key = NotifyServices::destinationKey((string) $channel['type'], $old_config, $old_secrets, (int) $channel['allow_private']);
                $new_key = NotifyServices::destinationKey($type, $config, $secrets, (int) $choices['allow_private']);
                // A system channel's time zone change alone keeps its reminder scan's progress. The scan carries on
                // whenever its date is today in the new zone, and like any scan from an earlier date, it's replaced
                // once the new zone has moved past it (see Notify::scanBatch()). A scan dated after today in the new
                // zone (a move west across a date) starts again instead, since its date would skip that day there.
                $zone_ahead = $page === 'admin' && (string) $channel['timezone'] !== $choices['timezone']
                    && self::scanAheadOf($channel, $choices['timezone']);
                if ($old_state !== '' || $old_key !== $new_key) Notify::destinationEdited($pdo, $channel_id);
                elseif ((string) $channel['reminder_days'] !== $choices['reminder_days'] || (int) $channel['send_reminders'] !== (int) $choices['send_reminders']
                    || (int) $channel['remind_expired'] !== (int) $choices['remind_expired'] || $zone_ahead) {
                    Notify::remindersChanged($pdo, $channel);
                }
                $sets = array();
                foreach (array_keys($values) as $column) $sets[] = "`" . $column . "` = :" . $column;
                $stmt = $pdo->prepare("
                    UPDATE notification_channels
                    SET " . implode(', ', $sets) . ", update_time = :update_time
                    WHERE id = :id");
                foreach ($values as $column => $value) $stmt->bindValue($column, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
                $stmt->bindValue('update_time', $now, \PDO::PARAM_STR);
                $stmt->bindValue('id', (int) $channel_id, \PDO::PARAM_INT);
                $stmt->execute();
            }
            // The secrets are sealed for the row's own id, so they're written once it has one
            $stmt = $pdo->prepare("UPDATE notification_channels SET secrets = :secrets WHERE id = :id");
            $stmt->bindValue('secrets', $writer->store('notification_channels', 'secrets', $channel_id, $secrets_json), \PDO::PARAM_STR);
            $stmt->bindValue('id', (int) $channel_id, \PDO::PARAM_INT);
            $stmt->execute();
            $pdo->commit();
        } catch (CredentialSaveException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return array($e->getMessage(), $channel_id);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return array('ok', (int) $channel_id);
    }

    /*
     * Whether a save's destination is allowed (OutboundGuard, through NotifyHttp::saveMessage()), checked before the save's
     * transaction: '' when it is, or the message to show. Email to me has no address of its own to check. A destination
     * that's the same as the saved one ($saved_key, from savedKey()) isn't resolved again. A new one first takes the
     * acting user's Send Test allowance (Notify::takeTestAllowance(), committed on its own before the name is resolved),
     * so saves can't make lookups faster than tests can.
     */
    public static function destinationProblem($owner_id, $type, array $choices, array $values, \PDO $pdo, $actor_id, $saved_key = '')
    {
        if (NotifyServices::kind($type) !== 'http') return '';
        $destination = NotifyServices::destination($type, $values['config'], $values['secrets']);
        if ($destination === null) return _("This address isn't allowed.");
        if ($saved_key !== '' && hash_equals($saved_key, NotifyServices::destinationKey($type, $values['config'], $values['secrets'], $choices['allow_private']))) {
            return '';
        }
        if (!Notify::takeTestAllowance($pdo, $owner_id === 0 ? (int) $actor_id : (int) $owner_id, false)) {
            // TRANSLATORS: %s is a number of seconds.
            return sprintf(ngettext('Please wait %s second, and then save again.', 'Please wait %s seconds, and then save again.', Notify::TEST_SECONDS),
                number_format(Notify::TEST_SECONDS));
        }
        return NotifyHttp::saveMessage($destination[0], $destination[1], $destination[2], NotifyHttp::rule($owner_id, $choices['allow_private'], $type));
    }

    // Whether a channel's reminder scan is dated after today in $zone (a time zone a date behind), so keeping it would skip
    // that day's scan there
    public static function scanAheadOf(array $channel, $zone)
    {
        $today = Notify::local($zone !== '' ? $zone : 'UTC')->format('Y-m-d');
        return (string) $channel['reminder_scan_date'] > $today || (string) $channel['last_reminder_date'] > $today;
    }

    // The saved destination's key for destinationProblem(): '' when there's none to compare (secrets that can't be read)
    public static function savedKey(array $channel, $saved)
    {
        if (!is_array($saved) || ($saved[2] ?? '') === 'unreadable') return '';
        return NotifyServices::destinationKey((string) $channel['type'], $saved[0], $saved[1], (int) $channel['allow_private']);
    }

    // The field a destination message is shown on: the server or URL field, or the type's first field
    public static function destinationField($type)
    {
        $names = array_column(NotifyServices::fields($type), 'name');
        foreach (array('server', 'url', 'webhook_url') as $name) {
            if (in_array($name, $names, true)) return NotifyServices::postName($type, $name);
        }
        return NotifyServices::postName($type, $names[0] ?? 'name');
    }

    // The message for a save that didn't happen (see save())
    public static function saveRefusal($result, $page)
    {
        if ($result === 'gone') return _('That notification channel no longer exists.');
        if ($result === 'changed') return _('This notification channel was changed while you were editing it. Check it, and then save again.');
        if ($result === 'limit') {
            // TRANSLATORS: %s is a number.
            return $page === 'admin' ? sprintf(_('There can be at most %s system channels.'), number_format(Notify::MAX_SYSTEM))
                // TRANSLATORS: %s is a number.
                : sprintf(_('You can have at most %s notification channels.'), number_format(Notify::MAX_PER_USER));
        }
        if ($result === 'email') return _('You already have an Email to me channel.');
        if ($result === 'actor') return LastAdministrator::actorMessage();
        return $result;
    }

    // Everything the edit form shows and saves (secrets as stored, sealed)
    const MARK_COLUMNS = array('name', 'type', 'config', 'secrets', 'allow_private', 'language', 'timezone', 'send_reminders',
        'reminder_days', 'remind_expired', 'change_fields', 'change_sources', 'expiry_earlier_only', 'change_delivery');

    // A fingerprint of what the edit form shows and saves, which the form carries so a save can tell the channel changed
    // after the form was shown
    public static function readMark(array $channel)
    {
        $parts = array();
        foreach (self::MARK_COLUMNS as $column) $parts[] = (string) ($channel[$column] ?? '');
        return hash('sha256', json_encode($parts));
    }

    // The type picker: a link for each type the page offers, to $url with the type added
    public static function typePicker(array $types, $url)
    {
        $html = '<div class="row g-2 mb-4">';
        foreach ($types as $type) {
            $link = $url . (strpos($url, '?') === false ? '?' : '&') . 'type=' . rawurlencode($type);
            $html .= '<div class="col-12 col-sm-6 col-lg-4"><a class="btn btn-outline-secondary w-100 text-start" href="'
                . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '"><i class="bi ' . NotifyServices::icon($type) . ' me-2" aria-hidden="true"></i>'
                . htmlspecialchars(NotifyServices::label($type), ENT_QUOTES, 'UTF-8') . '</a></div>';
        }
        return $html . '</div>';
    }

    /*
     * The form's sections after the service: the service's fields (secrets never shown, see Form::showSavedPassword()),
     * the privacy note, then the reminder and change alert choices, delivery, and for a system channel its language,
     * time zone, and private network box. $saved is the stored channel's values from Notify::channelValues() (or null),
     * used only to say which secrets are saved.
     */
    public static function formBody(Form $form, Layout $layout, \PDO $pdo, $page, $type, array $choices, array $posted, $saved)
    {
        $esc = function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
        $html = '';

        // The service's fields
        ob_start();
        echo $form->showInputText('new_name', _('Name') . ' (' . self::MAX_NAME . ')', _('Your own name for this channel, such as "Team Slack".'), (string) $choices['name'], (string) self::MAX_NAME, '', '1', '', '');
        if ($type === 'email') {
            echo '<p class="domainmod-span-all">' . _('Alerts go to the email address in your User Profile.') . '</p>';
        }
        $saved_secrets = is_array($saved) ? $saved[1] : array();
        $unreadable = is_array($saved) && $saved[2] === 'unreadable';
        foreach (NotifyServices::fields($type) as $field) {
            $name = NotifyServices::postName($type, $field['name']);
            $required = $field['required'] ? '1' : '';
            if ($field['secret']) {
                // A pasted webhook URL is saved in parts, so it's saved when those parts are complete
                $has_saved = is_array($saved) && (($saved_secrets[$field['name']] ?? '') !== '' || $unreadable
                    || ($field['name'] === 'webhook_url' && NotifyServices::isComplete($type, $saved[0], $saved_secrets)));
                $removable = !in_array($field['name'], NotifyServices::REQUIRED_SECRETS[$type] ?? array(), true)
                    && !in_array($field['name'], array('webhook_url', 'url'), true);
                $keep = !($unreadable && !$removable);
                // A required value is marked required unless a saved one is kept when the field is left empty
                // A URL field takes a whole URL, which can be longer than a token
                $max = in_array($field['name'], array('url', 'webhook_url'), true) ? NotifyServices::MAX_URL : NotifyServices::MAX_TOKEN;
                echo $form->showSavedPassword($name, $esc($field['label']), $has_saved, (string) $max,
                    ($posted[$name . '_remove'] ?? '') === '1', $esc($field['help']), $unreadable, $removable, $keep,
                    $field['required'] && (!$has_saved || !$keep) ? '1' : '');
            } else {
                $value = $posted[$name] ?? (is_array($saved) ? ($saved[0][$field['name']] ?? '') : '');
                if ($field['name'] === 'server' && !isset($posted[$name]) && is_array($saved) && isset($saved[0]['host'])) {
                    $value = NotifyServices::serverText($saved[0]['scheme'] ?? 'https', $saved[0]['host'], $saved[0]['port'] ?? 443) . ($saved[0]['path'] ?? '');
                }
                if ($field['name'] === 'server' && $value === '' && $type === 'ntfy') $value = NotifyServices::DEFAULT_NTFY_SERVER;
                if ($field['name'] === 'topic' && $value === '' && $type === 'ntfy') $value = NotifyServices::randomTopic();
                // A server address can carry a reverse proxy's path, so it takes as much as a URL does (see
                // NotifyServices::serverParts())
                $max = $field['name'] === 'server' ? NotifyServices::MAX_URL : NotifyServices::MAX_FIELD;
                echo $form->showInputText($name, $esc($field['label']), $esc($field['help']), is_string($value) ? $value : '', (string) $max, '', $required, '', '');
            }
        }
        if ($type !== 'email') {
            echo '<p class="domainmod-span-all form-text">' . $esc(_("This channel sends domain names, hosting service names, SSL certificate names, and changes to them to the service it points at, which is run by that service's company unless it's self-hosted. It never sends costs.")) . '</p>';
        }
        if ($page === 'admin' && NotifyServices::hasServer($type)) {
            echo '<div class="domainmod-span-all">' . $form->showCheckbox('new_allow_private', '1', _('This server is on a private network'),
                _('Lets this channel use a private address, such as a chat server on your LAN. Only administrators can set this.'), (string) $choices['allow_private'], '', '') . '</div>';
        }
        $html .= $layout->formSection(NotifyServices::label($type), 'notification-service', ob_get_clean());

        // Expiry reminders
        ob_start();
        echo '<div class="domainmod-span-all">';
        echo $form->showCheckbox('new_send_reminders', '1', _('Send expiry reminders'), _('A daily summary at 9:00 of the domains, hosting services, and SSL certificates that are due.'), (string) $choices['send_reminders'], '', '');
        echo '</div>';
        echo $form->showInputText('new_reminder_days', _('Days Before Expiry'), _('Up to five numbers of days, separated by commas. Each item gets one reminder as it reaches each number. 0 means the day it expires.'), $esc($choices['reminder_days']), '30', '', '', '', '');
        echo '<div class="domainmod-span-all">';
        echo $form->showCheckbox('new_remind_expired', '1', _('Remind me once an item has expired'), '', (string) $choices['remind_expired'], '', '');
        echo '</div>';
        $html .= $layout->formSection(_('Expiry Reminders'), 'notification-reminders', ob_get_clean());

        // Change alerts
        ob_start();
        foreach (NotifyFields::CHANGE_TYPES as $item_type) {
            echo '<div class="domainmod-span-all"><strong class="d-block mb-1">' . ($item_type === 'domain' ? _('Domains') : _('SSL Certificates')) . '</strong>';
            foreach (NotifyFields::ALERTABLE[$item_type] as $field) {
                $code = $item_type . ':' . $field;
                echo $form->showCheckbox(self::fieldName($code), '1', $esc(NotifyFields::fieldLabel($item_type, $field)), '', in_array($code, $choices['change_fields'], true) ? '1' : '0', '', '');
            }
            echo '</div>';
        }
        echo '<div class="domainmod-span-all">';
        echo $form->showCheckbox('new_expiry_earlier_only', '1', _('Only when an expiry date moves earlier'), _('Leaves out renewals, which move it later.'), (string) $choices['expiry_earlier_only'], '', '');
        // TRANSLATORS: The heading over the sources of changes, such as Refresh and Imports, that a notification channel alerts on.
        echo '</div><div class="domainmod-span-all"><strong class="d-block mb-1">' . _('Sources') . '</strong>';
        foreach (array_keys(NotifyFields::SOURCE_GROUPS) as $group) {
            echo $form->showCheckbox('new_source_' . $group, '1', $esc(NotifyFields::sourceLabel($group)), '', in_array($group, $choices['change_sources'], true) ? '1' : '0', '', '');
        }
        echo '</div><div class="domainmod-span-all">';
        echo $form->showRadioTop(_('Send Changes'), '', '');
        echo $form->showRadioOption('new_change_delivery', 'immediate', _('As they happen'), $choices['change_delivery'], '', '');
        echo $form->showRadioOption('new_change_delivery', 'daily', _('In a daily summary at 9:00'), $choices['change_delivery'], '', '');
        echo $form->showRadioBottom('');
        echo '</div>';
        $html .= $layout->formSection(_('Change Alerts'), 'notification-changes', ob_get_clean());

        // A system channel's own language and time zone
        if ($page === 'admin') {
            ob_start();
            echo $form->showDropdownTop('new_language', _('Language'), _('The language its messages are written in.'), '', '');
            foreach ($pdo->query("SELECT name, language FROM languages ORDER BY name")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                echo $form->showDropdownOption($row['language'], $row['name'] . ' [' . $row['language'] . ']', $choices['language']);
            }
            echo $form->showDropdownBottom('', 'new_language');
            echo $form->showDropdownTop('new_timezone', _('Time Zone'), _('Reminders and daily summaries go out at 9:00 in this time zone.'), '', '', true);
            foreach ($pdo->query("SELECT timezone FROM timezones ORDER BY timezone")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                echo $form->showDropdownOption($row['timezone'], $row['timezone'], $choices['timezone']);
            }
            echo $form->showDropdownBottom('', 'new_timezone');
            $html .= $layout->formSection(_('Language and Time Zone'), 'notification-place', ob_get_clean());
        }
        return $html;
    }

    // The page's warning lines for a channel: paused, failing, or alerts that ended failed (HTML)
    public static function channelWarning(\PDO $pdo, array $channel)
    {
        $lines = array();
        if ((int) $channel['active'] !== 1 && (string) $channel['paused_reason'] !== 'resuming') {
            if ((string) $channel['paused_reason'] === 'backlog') {
                // TRANSLATORS: %s is a number of days
                $lines[] = sprintf(ngettext('Paused: the service kept asking DomainMOD to slow down for %s day.',
                    'Paused: the service kept asking DomainMOD to slow down for %s days.', Notify::BACKLOG_DAYS), Notify::BACKLOG_DAYS);
            } else {
                // TRANSLATORS: %s is a number of hours
                $lines[] = sprintf(ngettext('Paused: sending failed several times in a row for more than %s hour.',
                    'Paused: sending failed several times in a row for more than %s hours.', Notify::PAUSE_HOURS), Notify::PAUSE_HOURS);
            }
        }
        $failed = Notify::failedCount($pdo, (int) $channel['id']);
        // TRANSLATORS: %s is a number.
        if ($failed > 0) $lines[] = sprintf(ngettext("%s alert couldn't be sent.", "%s alerts couldn't be sent.", $failed), number_format($failed));
        // A service's request to slow down shows on its own too while the channel waits it out, so a channel waiting out
        // a long Retry-After says why its alerts are late (and once the wait is over or cleared, it doesn't)
        $waiting = (string) $channel['last_result'] === 'rate_limited' && (string) ($channel['wait_until'] ?? '') > Notify::utc();
        if ((string) $channel['last_result'] !== '' && (string) $channel['last_result'] !== 'ok'
            && ($lines || (int) $channel['failures'] > 0 || $waiting)) {
            $lines[] = NotifyHttp::resultText((string) $channel['last_result']);
        }
        return implode(' ', array_map(function ($line) { return htmlspecialchars($line, ENT_QUOTES, 'UTF-8'); }, $lines));
    }

    // Send Test's line when the service took the test message
    public static function testSentText($type)
    {
        if ($type === 'webhook') return _('The webhook accepted the test request.');
        if ($type === 'email') return _('Sent. Check your email for the test message.');
        // TRANSLATORS: %s is the service's name, such as Telegram or Slack.
        return sprintf(_('Sent. Check %s for the test message.'), NotifyServices::label($type));
    }

    // What a channel sends, in a few words for the list
    public static function sendsText(array $channel)
    {
        $parts = array();
        if ((int) $channel['send_reminders'] === 1) {
            $offsets = array_reverse(Notify::offsets($channel['reminder_days']));
            if (count($offsets) === 1) {
                $offset = (int) $offsets[0];
                // TRANSLATORS: %s is a number of days, such as 30
                $parts[] = sprintf(ngettext('Reminders (%s day)', 'Reminders (%s days)', $offset), $offset);
            } else {
                // TRANSLATORS: %s is a list of numbers of days, such as 30, 7, 1.
                $parts[] = sprintf(_('Reminders (%s days)'), implode(', ', $offsets));
            }
        }
        if ((int) $channel['send_reminders'] !== 1 && (int) $channel['remind_expired'] === 1) $parts[] = _('Expired items');
        if (NotifyFields::listOf($channel['change_fields'], NotifyFields::allFieldCodes()) !== array()
            && NotifyFields::listOf($channel['change_sources'], array_keys(NotifyFields::SOURCE_GROUPS)) !== array()) {
            $parts[] = (string) $channel['change_delivery'] === 'daily' ? _('Daily change summary') : _('Changes as they happen');
        }
        // TRANSLATORS: What a notification channel sends, in the channel list, when it sends nothing.
        return $parts ? implode(', ', $parts) : _('Nothing');
    }

} //@formatter:on
