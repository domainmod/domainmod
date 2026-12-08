<?php
/**
 * /classes/DomainMOD/NotifyMessage.php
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
 * Every notification's text (see Notify): the summary a chat service, push service, or Email to me gets (a title, one
 * line per item, at most SUMMARY_ITEMS, then "and N more" and a link), escaped for the format the service uses and
 * fitted a whole line at a time within its limit, and the webhook's JSON payload and signature. Nothing here sends
 * anything, so the wording and escaping are tested without Symfony.
 *
 * An item is an array: type (domain, ssl, or hosting), id, name (as DomainMOD stores it, HTML-escaped), and either
 * field, old, new, source, via, and changed_at (a change), or expiry_date, days_left, and date_field (a reminder,
 * where date_field is 'order_expiry_date' when an SSL certificate's Order Expiry Date set the date).
 */
class NotifyMessage
{
    const SUMMARY_ITEMS = 25;
    const WEBHOOK_PART = 100;
    const WEBHOOK_VERSION = 1;

    // Each type's format, body limit, and whether the limit is in UTF-8 bytes (otherwise characters)
    const FORMATS = array(
        'telegram' => array('html', 4000, false),
        'discord' => array('markdown', 1900, false),
        'slack' => array('slack', 3000, false),
        'teams' => array('markdown', 20000, true),
        'mattermost' => array('markdown', 15000, false),
        'rocketchat' => array('markdown', 4500, false),
        'googlechat' => array('slack', 4000, false),
        'matrix' => array('plain', 30000, true),
        'zulip' => array('markdown', 9000, false),
        'ntfy' => array('plain', 4000, true),
        'pushover' => array('plain', 1000, false),
        'email' => array('plain', 0, false));

    const PUSHOVER_TITLE = 250;

    // A name as DomainMOD stores it (escaped for HTML), decoded once, with an IDN in Unicode
    public static function plainName($name)
    {
        // On one line, so a name can't add lines of its own to a message
        $name = trim(preg_replace('/[\s\p{Zl}\p{Zp}]+/u', ' ', html_entity_decode((string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (strpos($name, 'xn--') !== false && function_exists('idn_to_utf8')) {
            $unicode = @idn_to_utf8($name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($unicode) && $unicode !== '') $name = $unicode;
        }
        return $name;
    }

    /*
     * Text escaped for a format, so a value can never add formatting or links: HTML for Telegram, a backslash before
     * each Markdown character for the Markdown services (not parentheses, which only make a link after a bracket, and
     * brackets are escaped, so a name such as "VPS (London)" shows no backslashes where a service doesn't remove them),
     * and for Slack and Google Chat (whose formats have no backslash escapes) &, <, and > as entities and a zero-width
     * space after each formatting character. In these and in HTML, a zero-width space after each @ keeps a name such
     * as "VPS @channel" from mentioning anyone. Plain text stays as is.
     */
    public static function escape($text, $format)
    {
        $text = (string) $text;
        if ($format === 'html') return str_replace('@', "@\u{200B}", htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        // A URL in a name (such as https://...) gets a zero-width space before its ://, so the chat services don't
        // turn it into a link or a preview
        if ($format === 'markdown' || $format === 'slack') {
            $text = preg_replace('#(?<=[a-z0-9])://#iu', "\u{200B}://", $text);
            $text = str_replace('@', "@\u{200B}", $text);
        }
        if ($format === 'markdown') return preg_replace('/([\\\\`*_~\[\]<>#|])/u', '\\\\$1', $text);
        if ($format === 'slack') {
            $text = str_replace(array('&', '<', '>'), array('&amp;', '&lt;', '&gt;'), $text);
            return preg_replace('/([*_~`])/u', "$1\u{200B}", $text);
        }
        return $text;
    }

    // Bold text in a format (plain text stays as it is)
    public static function bold($text, $format)
    {
        if ($format === 'html') return '<b>' . $text . '</b>';
        if ($format === 'slack') return '*' . $text . '*';
        if ($format === 'markdown') return '**' . $text . '**';
        return $text;
    }

    // An item type's noun, for one or several
    public static function noun($type, $count)
    {
        if ($type === 'ssl') return ngettext('SSL certificate', 'SSL certificates', $count);
        if ($type === 'hosting') return ngettext('hosting service', 'hosting services', $count);
        // TRANSLATORS: An item type, in lower case, inside a notification line.
        return ngettext('domain', 'domains', $count);
    }

    /*
     * The summary's title for $count items of $event, naming the item type when they're all one type ($types holds the
     * distinct types), otherwise a neutral count
     */
    public static function title($event, $count, array $types)
    {
        $count = (int) $count;
        $one = count($types) === 1 ? reset($types) : '';
        $n = number_format($count);
        switch ($event) {
            case 'expiry.reminder':
                // TRANSLATORS: A notification's title. %s is a number.
                if ($one === 'domain') return sprintf(ngettext('%s domain expires soon', '%s domains expire soon', $count), $n);
                // An SSL certificate's reminder can come from its order's date, so its title says renewal, as hosting's does
                // TRANSLATORS: A notification's title. %s is a number.
                if ($one === 'ssl') return sprintf(ngettext('%s SSL certificate is due for renewal soon', '%s SSL certificates are due for renewal soon', $count), $n);
                // TRANSLATORS: A notification's title. %s is a number.
                if ($one === 'hosting') return sprintf(ngettext('%s hosting service is due for renewal soon', '%s hosting services are due for renewal soon', $count), $n);
                // TRANSLATORS: A notification's title. %s is a number.
                return sprintf(ngettext('%s item expires soon', '%s items expire soon', $count), $n);
            case 'expiry.expired':
                // TRANSLATORS: A notification's title. %s is a number.
                if ($one === 'domain') return sprintf(ngettext('%s domain has expired', '%s domains have expired', $count), $n);
                // TRANSLATORS: A notification's title. %s is a number.
                if ($one === 'ssl') return sprintf(ngettext('%s SSL certificate is overdue for renewal', '%s SSL certificates are overdue for renewal', $count), $n);
                // TRANSLATORS: A notification's title. %s is a number.
                if ($one === 'hosting') return sprintf(ngettext('%s hosting service is overdue', '%s hosting services are overdue', $count), $n);
                // TRANSLATORS: A notification's title. %s is a number.
                return sprintf(ngettext('%s item is past its expiry or renewal date', '%s items are past their expiry or renewal dates', $count), $n);
            case 'expiry.confirm':
                // TRANSLATORS: A notification's title. %s is a number.
                return sprintf(ngettext('%s hosting renewal to confirm', '%s hosting renewals to confirm', $count), $n);
            case 'domain.changed':
                // TRANSLATORS: A notification's title. %s is a number.
                return sprintf(ngettext('%s domain change', '%s domain changes', $count), $n);
            case 'ssl.changed':
                // TRANSLATORS: A notification's title. %s is a number.
                return sprintf(ngettext('%s SSL certificate change', '%s SSL certificate changes', $count), $n);
            case 'test':
                return _('Test notification from DomainMOD');
        }
        // TRANSLATORS: A notification's title. %s is a number.
        return sprintf(ngettext('%s notification', '%s notifications', $count), $n);
    }

    // Whether a message is urgent: a reminder of 7 days or less, an expired item, or an expiry date that moved earlier
    public static function isUrgent($event, array $items)
    {
        if ($event === 'expiry.expired') return true;
        foreach ($items as $item) {
            if ($event === 'expiry.reminder' && (int) ($item['days_left'] ?? 99) <= 7) return true;
            if (in_array($event, array('domain.changed', 'ssl.changed'), true) && ($item['field'] ?? '') === 'expiry_date'
                && (string) $item['new'] < (string) $item['old']) return true;
        }
        return false;
    }

    // A value as a line shows it (shortened, and '' as "(none)")
    protected static function shownValue($value)
    {
        $value = trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($value === '') return _('(none)');
        if (mb_strlen($value) > 100) $value = mb_substr($value, 0, 99) . '…';
        return $value;
    }

    // A change's old or new value in words (on and off for the switches, the redirect states' names)
    protected static function valueWords($field, $value)
    {
        if (in_array($field, array('privacy', 'autorenew'), true)) {
            // TRANSLATORS: A setting's value in a change alert, such as Privacy changed from Off to On.
            if ((string) $value === '1') return _('On');
            // TRANSLATORS: A setting's value in a change alert, such as Privacy changed from Off to On.
            if ((string) $value === '0') return _('Off');
        }
        if ($field === 'active') {
            // The same names as Change History's (the SSL certificate statuses)
            if (preg_match('/^\d+$/', (string) $value)) return ChangeHistoryListColumns::statusName('ssl', (int) $value);
        }
        return self::shownValue($value);
    }

    /*
     * One item's line, in plain words, with its name escaped for $format: for a change, the field and its old and new
     * values, for a redirect status, that the redirect has a problem or works again, and for a reminder, when it
     * expires, or for an SSL certificate whose Order Expiry Date set the date, when its order expires
     */
    public static function line($event, array $item, $format, $mixed)
    {
        $name = self::escape(self::plainName($item['name'] ?? ''), $format);
        if ($mixed) $name .= ' (' . self::escape(self::noun($item['type'], 1), $format) . ')';
        $type = (string) ($item['type'] ?? '');

        if ($event === 'domain.changed' || $event === 'ssl.changed') {
            $field = (string) ($item['field'] ?? '');
            if ($field === 'redirect_state') {
                return (string) ($item['new'] ?? '') === 'problem'
                    // TRANSLATORS: %s is the domain's name.
                    ? sprintf(_('%s: the redirect has a problem'), $name)
                    // TRANSLATORS: %s is the domain's name.
                    : sprintf(_('%s: the redirect works again'), $name);
            }
            // TRANSLATORS: %1$s is the item's name, %2$s the field, such as DNS Servers, and %3$s and %4$s its old and new values.
            return sprintf(_('%1$s: %2$s changed from %3$s to %4$s'), $name,
                self::escape(NotifyFields::fieldLabel($type, $field), $format),
                self::escape(self::valueWords($field, $item['old'] ?? ''), $format),
                self::escape(self::valueWords($field, $item['new'] ?? ''), $format));
        }

        $date = self::escape((string) ($item['expiry_date'] ?? ''), $format);
        $days = (int) ($item['days_left'] ?? 0);
        $order = ($item['date_field'] ?? '') === 'order_expiry_date';

        if ($event === 'expiry.confirm') {
            // TRANSLATORS: %1$s is the hosting service's name and %2$s its renewal date.
            return sprintf(_('%1$s was due for renewal on %2$s. Confirm that it renewed.'), $name, $date);
        }
        if ($event === 'expiry.expired') {
            $ago = max(1, -$days);
            // TRANSLATORS: %1$s is the item's name, %2$s the number of days, and %3$s the date.
            if ($order) return sprintf(ngettext('The order for %1$s expired %2$s day ago (%3$s)', 'The order for %1$s expired %2$s days ago (%3$s)', $ago), $name, number_format($ago), $date);
            // TRANSLATORS: %1$s is the item's name, %2$s the number of days, and %3$s the date.
            if ($type === 'hosting') return sprintf(ngettext('%1$s is overdue: its renewal date was %2$s day ago (%3$s)', '%1$s is overdue: its renewal date was %2$s days ago (%3$s)', $ago), $name, number_format($ago), $date);
            // TRANSLATORS: %1$s is the item's name, %2$s the number of days, and %3$s the date.
            return sprintf(ngettext('%1$s expired %2$s day ago (%3$s)', '%1$s expired %2$s days ago (%3$s)', $ago), $name, number_format($ago), $date);
        }
        if ($days === 0) {
            // TRANSLATORS: %1$s is the item's name and %2$s the date.
            if ($order) return sprintf(_('The order for %1$s expires today (%2$s)'), $name, $date);
            // TRANSLATORS: %1$s is the item's name and %2$s the date.
            if ($type === 'hosting') return sprintf(_('%1$s is due for renewal today (%2$s)'), $name, $date);
            // TRANSLATORS: %1$s is the item's name and %2$s the date.
            return sprintf(_('%1$s expires today (%2$s)'), $name, $date);
        }
        // TRANSLATORS: %1$s is the item's name, %2$s the number of days, and %3$s the date.
        if ($order) return sprintf(ngettext('The order for %1$s expires in %2$s day (%3$s)', 'The order for %1$s expires in %2$s days (%3$s)', $days), $name, number_format($days), $date);
        // TRANSLATORS: %1$s is the item's name, %2$s the number of days, and %3$s the date.
        if ($type === 'hosting') return sprintf(ngettext('%1$s is due for renewal in %2$s day (%3$s)', '%1$s is due for renewal in %2$s days (%3$s)', $days), $name, number_format($days), $date);
        // TRANSLATORS: %1$s is the item's name, %2$s the number of days, and %3$s the date.
        return sprintf(ngettext('%1$s expires in %2$s day (%3$s)', '%1$s expires in %2$s days (%3$s)', $days), $name, number_format($days), $date);
    }

    // An item's own page, or ''
    public static function itemUrl($full_url, array $item)
    {
        if ((string) $full_url === '' || (string) $full_url === 'http://') return '';
        $base = rtrim((string) $full_url, '/');
        $id = (int) ($item['id'] ?? 0);
        if ($item['type'] === 'ssl') return $base . '/ssl/edit.php?sslcid=' . $id;
        if ($item['type'] === 'hosting') return $base . '/hosting/edit.php?hsid=' . $id;
        return $base . '/domains/edit.php?did=' . $id;
    }

    // The page a summary links to: the item for one item, otherwise the Change History filtered to the type for changes,
    // the Hosting list for Confirm renewal alerts, or the Renewal Calendar for the other reminders
    public static function linkFor($full_url, $event, array $items, $total)
    {
        if ((string) $full_url === '' || (string) $full_url === 'http://') return '';
        $base = rtrim((string) $full_url, '/');
        if ((int) $total === 1 && count($items) === 1) return self::itemUrl($full_url, $items[0]);
        if ($event === 'domain.changed') return $base . '/history/?type=domain';
        if ($event === 'ssl.changed') return $base . '/history/?type=ssl';
        if ($event === 'expiry.confirm') return $base . '/hosting/';
        if ($event === 'test') return $base . '/';
        return $base . '/reporting/renewal-calendar.php';
    }

    // A text's length the way a service measures it
    protected static function size($text, $bytes)
    {
        return $bytes ? strlen($text) : mb_strlen($text, 'UTF-8');
    }

    /*
     * The summary for a type: array('title' => plain title, 'body' => body in the type's format (for Telegram, Discord,
     * Slack, Mattermost, Rocket.Chat, Google Chat, Matrix, and Zulip, the title is its first line), 'shown' => item lines
     * included, 'url' => the link, 'urgent' => bool). $items are the rows checked at the claim (at most SUMMARY_ITEMS
     * are named), $total the summary's count, so "and N more" counts every valid item left out, for space too.
     * $all_types are the types of every item $total counts, so the title of a group whose named items are all one type
     * still counts a mixed group as items.
     */
    public static function summary($type, $event, array $items, $total, $full_url, array $all_types = array())
    {
        list($format, $limit, $bytes) = self::FORMATS[$type] ?? array('plain', 0, false);
        $total = max((int) $total, count($items));
        $types = array_values(array_unique(array_map(function ($item) { return (string) $item['type']; }, $items)));
        $mixed = count($types) > 1;
        $urgent = self::isUrgent($event, $items);
        $title = self::title($event, $total, array_values(array_unique(array_merge($types, array_map('strval', $all_types)))));
        if ($urgent && $type !== 'email' && $type !== 'ntfy' && $type !== 'pushover') $title = '⚠️ ' . $title;
        $url = self::linkFor($full_url, $event, $items, $total);

        $title_in_body = !in_array($type, array('teams', 'ntfy', 'pushover', 'email'), true);
        $head = $title_in_body ? self::bold(self::escape($title, $format), $format) . "\n" : '';
        $link_line = $url === '' ? '' : "\n" . self::escape($url, in_array($format, array('markdown', 'slack'), true) ? 'plain' : $format);
        // TRANSLATORS: The last line of a notification. %s is how many more items it leaves out.
        $more_room = "\n" . sprintf(_('and %s more'), number_format($total));

        $lines = array();
        $length = self::size($head . $link_line . $more_room, $bytes);
        foreach (array_slice($items, 0, self::SUMMARY_ITEMS) as $item) {
            $line = '• ' . self::line($event, $item, $format, $mixed);
            $add = self::size("\n" . $line, $bytes);
            if ($limit > 0 && $length + $add > $limit) break;
            $lines[] = $line;
            $length += $add;
        }
        $more = $total - count($lines);
        $body = $head . implode("\n", $lines);
        // TRANSLATORS: The last line of a notification. %s is how many more items it leaves out.
        if ($more > 0) $body .= "\n" . self::escape(sprintf(_('and %s more'), number_format($more)), $format);
        $body .= $link_line;

        return array('title' => $title, 'body' => $body, 'shown' => count($lines), 'url' => $url, 'urgent' => $urgent,
            'format' => $format, 'link_title' => self::linkTitle());
    }

    // The test message's summary
    public static function testSummary($type, $full_url)
    {
        list($format) = self::FORMATS[$type] ?? array('plain');
        $title = self::title('test', 1, array());
        $text = _('This channel is set up and working.');
        $url = self::linkFor($full_url, 'test', array(), 0);
        $title_in_body = !in_array($type, array('teams', 'ntfy', 'pushover', 'email'), true);
        $body = ($title_in_body ? self::bold(self::escape($title, $format), $format) . "\n" : '')
            . self::escape($text, $format) . ($url === '' ? '' : "\n" . self::escape($url, in_array($format, array('markdown', 'slack'), true) ? 'plain' : $format));
        return array('title' => $title, 'body' => $body, 'shown' => 0, 'url' => $url, 'urgent' => false, 'format' => $format,
            'link_title' => self::linkTitle());
    }

    // The link's label where a service shows one (Pushover), translated with the rest of the summary, so it's in the
    // channel's language rather than the language of the run that sends it
    public static function linkTitle()
    {
        return _('Open DomainMOD');
    }

    // An item as the webhook payload lists it (fixed English codes, raw values, the name decoded once)
    public static function webhookItem($event, array $item, $full_url)
    {
        $out = array('type' => (string) $item['type'], 'id' => (int) $item['id'], 'name' => self::plainName($item['name']),
            'url' => self::itemUrl($full_url, $item));
        if ($event === 'domain.changed' || $event === 'ssl.changed') {
            $out['field'] = (string) $item['field'];
            $out['old'] = (string) $item['old'];
            $out['new'] = (string) $item['new'];
            $out['source'] = (string) $item['source'];
            $out['via'] = (string) $item['via'];
            $out['changed_at'] = self::isoTime($item['changed_at'] ?? '');
        } else {
            $out['expiry_date'] = (string) $item['expiry_date'];
            $out['days_left'] = (int) $item['days_left'];
        }
        return $out;
    }

    public static function isoTime($utc)
    {
        $time = strtotime((string) $utc . ' UTC');
        return $time === false ? '' : gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    // The webhook payload (version 1), as the JSON text the request carries
    public static function webhookPayload($event, $delivery_id, $part, $parts, array $items, $full_url, $sent_at = null)
    {
        $types = array_values(array_unique(array_map(function ($item) { return (string) $item['type']; }, $items)));
        $payload = array(
            'version' => self::WEBHOOK_VERSION,
            'event' => (string) $event,
            'delivery_id' => (string) $delivery_id,
            'part' => (int) $part,
            'parts' => (int) $parts,
            'sent_at' => gmdate('Y-m-d\TH:i:s\Z', $sent_at ?? time()),
            'install_url' => ((string) $full_url === 'http://') ? '' : rtrim((string) $full_url, '/'),
            'summary' => $event === 'test' ? self::title('test', 1, array()) : self::title($event, count($items), $types),
            'items' => array_map(function ($item) use ($event, $full_url) {
                return NotifyMessage::webhookItem($event, $item, $full_url);
            }, $items));
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    // The X-DomainMOD-Signature value: sha256= and the HMAC-SHA256 of "<timestamp>.<body>", keyed with the secret
    public static function signature($secret, $timestamp, $body)
    {
        return 'sha256=' . hash_hmac('sha256', (string) $timestamp . '.' . (string) $body, (string) $secret);
    }

    // An Email to me message: array(subject, HTML, plain text), built from the plain summary
    public static function email(array $summary)
    {
        $esc = function ($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); };
        $lines = explode("\n", $summary['body']);
        $html = '<p><strong>' . $esc($summary['title']) . '</strong></p><ul>';
        $text = $summary['title'] . "\n\n";
        $url = (string) $summary['url'];
        foreach ($lines as $line) {
            if ($line === '' || $line === $url) continue;
            if (strpos($line, '• ') === 0) {
                $html .= '<li>' . $esc(substr($line, strlen('• '))) . '</li>';
            } else {
                $html .= '</ul><p>' . $esc($line) . '</p><ul>';
            }
            $text .= $line . "\n";
        }
        $html .= '</ul>';
        $html = str_replace('<ul></ul>', '', $html);
        if ($url !== '') {
            $html .= '<p><a href="' . $esc($url) . '">' . $esc(_('Open DomainMOD')) . '</a></p>';
            $text .= "\n" . $url . "\n";
        }
        return array($summary['title'], $html, $text);
    }

} //@formatter:on
