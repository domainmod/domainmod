<?php
/**
 * /classes/DomainMOD/NotifyServices.php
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
 * The notification channel types (see Notify): each type's form fields, how a save's posted values are checked and
 * split into the channel's config (plain) and secrets (sealed as one JSON object, see SecretBox), how a pasted URL is
 * taken apart, the masked "where it points" text the list shows, and the server a request goes to. Nothing here makes
 * a request: the address check is NotifyHttp's.
 */
class NotifyServices
{
    // Every type, in the order the form lists them, with its kind and whether its server is the user's (self-hosted)
    const TYPES = array(
        'telegram' => array('kind' => 'http', 'server' => false),
        'discord' => array('kind' => 'http', 'server' => false),
        'slack' => array('kind' => 'http', 'server' => false),
        'teams' => array('kind' => 'http', 'server' => false),
        'mattermost' => array('kind' => 'http', 'server' => true),
        'rocketchat' => array('kind' => 'http', 'server' => true),
        'googlechat' => array('kind' => 'http', 'server' => false),
        'matrix' => array('kind' => 'http', 'server' => true),
        'zulip' => array('kind' => 'http', 'server' => true),
        'ntfy' => array('kind' => 'http', 'server' => true),
        'pushover' => array('kind' => 'http', 'server' => false),
        'webhook' => array('kind' => 'http', 'server' => true),
        'email' => array('kind' => 'email', 'server' => false));

    // The keys each type keeps in config and in secrets (any other key is refused when saving and ignored when read)
    const KEYS = array(
        'telegram' => array(array('chat_id'), array('bot_token')),
        'discord' => array(array('webhook_id'), array('webhook_token')),
        'slack' => array(array('channel_id'), array('bot_token')),
        'teams' => array(array('host', 'port'), array('path')),
        'mattermost' => array(array('scheme', 'host', 'port', 'path', 'channel_id'), array('access_token')),
        'rocketchat' => array(array('scheme', 'host', 'port', 'channel'), array('hook')),
        'googlechat' => array(array('space'), array('key', 'token')),
        'matrix' => array(array('scheme', 'host', 'port', 'room'), array('access_token')),
        'zulip' => array(array('scheme', 'host', 'port', 'bot_email', 'channel', 'topic'), array('api_key')),
        'ntfy' => array(array('scheme', 'host', 'port', 'topic', 'username'), array('token', 'password')),
        'pushover' => array(array(), array('user_key', 'app_token')),
        'webhook' => array(array('header_name'), array('url', 'signing_secret', 'header_value')),
        'email' => array(array(), array()));

    // The secrets a type can't work without (the rest are optional: ntfy's token or password, the webhook's signing
    // secret and header value)
    const REQUIRED_SECRETS = array(
        'telegram' => array('bot_token'), 'discord' => array('webhook_token'), 'slack' => array('bot_token'),
        'teams' => array('path'), 'mattermost' => array('access_token'), 'rocketchat' => array('hook'),
        'googlechat' => array('key', 'token'), 'matrix' => array('access_token'), 'zulip' => array('api_key'),
        'ntfy' => array(), 'pushover' => array('user_key', 'app_token'), 'webhook' => array('url'), 'email' => array());

    // The types that may use plain http:// to a private address (system channels with the private network box only)
    const PLAIN_HTTP_TYPES = array('webhook', 'ntfy', 'matrix');

    // The fixed host each fixed-host service always sends to (Teams' and Google Chat's come from the pasted URL)
    const FIXED_HOSTS = array('telegram' => 'api.telegram.org', 'discord' => 'discord.com', 'slack' => 'slack.com',
        'googlechat' => 'chat.googleapis.com', 'pushover' => 'api.pushover.net');

    // The hosts a pasted Discord webhook URL may use
    const DISCORD_HOSTS = array('discord.com', 'discordapp.com', 'ptb.discord.com', 'canary.discord.com',
        'ptb.discordapp.com', 'canary.discordapp.com');

    // The Microsoft Teams Workflows hosts end in one of these
    const TEAMS_SUFFIXES = array('.logic.azure.com', '.powerplatform.com');

    const DEFAULT_NTFY_SERVER = 'https://ntfy.sh';
    const DEFAULT_ZULIP_TOPIC = 'DomainMOD';

    // The form's own field lengths, which keep every value (and the sealed secrets object) far below its column
    const MAX_URL = 2000;
    const MAX_TOKEN = 500;
    const MAX_FIELD = 255;
    const ZULIP_NAME_MAX = 60; // Zulip's own limit for a channel name or a topic, in characters

    // A type's name, which isn't translated, apart from the webhook's and Email to me
    public static function label($type)
    {
        $labels = array('telegram' => 'Telegram', 'discord' => 'Discord', 'slack' => 'Slack',
            'teams' => 'Microsoft Teams', 'mattermost' => 'Mattermost', 'rocketchat' => 'Rocket.Chat',
            'googlechat' => 'Google Chat', 'matrix' => 'Matrix', 'zulip' => 'Zulip', 'ntfy' => 'ntfy',
            'pushover' => 'Pushover', 'webhook' => _('Webhook'), 'email' => _('Email to me'));
        return $labels[$type] ?? (string) $type;
    }

    // A type's icon (Bootstrap Icons, so no new image files)
    public static function icon($type)
    {
        $icons = array('telegram' => 'bi-telegram', 'discord' => 'bi-discord', 'slack' => 'bi-slack',
            'teams' => 'bi-microsoft-teams', 'mattermost' => 'bi-chat-dots', 'rocketchat' => 'bi-chat-dots',
            'googlechat' => 'bi-chat-dots', 'matrix' => 'bi-chat-dots', 'zulip' => 'bi-chat-dots', 'ntfy' => 'bi-bell',
            'pushover' => 'bi-bell', 'webhook' => 'bi-broadcast', 'email' => 'bi-envelope');
        return $icons[$type] ?? 'bi-bell';
    }

    public static function isType($type)
    {
        return is_string($type) && isset(self::TYPES[$type]);
    }

    public static function kind($type)
    {
        return self::TYPES[$type]['kind'] ?? 'http';
    }

    // Whether the type has a server address of the user's choosing (so the private network box applies to it)
    public static function hasServer($type)
    {
        return !empty(self::TYPES[$type]['server']);
    }

    /*
     * The form's fields for a type: each with its posted name, label, help, whether it's a secret (shown through
     * Form::showSavedPassword()), and whether it's required. 'url' fields are pasted URLs that are taken apart when saved
     * (see fromPost()), so they're never shown back.
     */
    public static function fields($type)
    {
        switch ($type) {
            case 'telegram':
                return array(
                    array('name' => 'bot_token', 'label' => _('Bot Token'), 'secret' => true, 'required' => true,
                        'help' => _('Create a bot by messaging BotFather in Telegram, then copy the token it gives you.')),
                    array('name' => 'chat_id', 'label' => _('Chat ID'), 'secret' => false, 'required' => true,
                        'help' => _('Add the bot to the chat first. A chat ID is a number such as -1001234567890, or @channelname for a public channel.')));
            case 'discord':
                return array(array('name' => 'webhook_url', 'label' => _('Webhook URL'), 'secret' => true, 'required' => true,
                    'help' => _("In the Discord channel's settings, open Integrations -> Webhooks, create a webhook, and copy its URL.")));
            case 'slack':
                return array(
                    array('name' => 'bot_token', 'label' => _('Bot Token'), 'secret' => true, 'required' => true,
                        'help' => _('Create a Slack app with the chat:write scope, install it in your workspace, and copy its bot token (it starts with xoxb-). Slack incoming webhook URLs aren\'t supported.')),
                    array('name' => 'channel_id', 'label' => _('Channel ID'), 'secret' => false, 'required' => true,
                        'help' => _("Invite the app to the channel, then copy the channel's ID (such as C0123456789) from its details.")));
            case 'teams':
                return array(array('name' => 'webhook_url', 'label' => _('Workflows Webhook URL'), 'secret' => true, 'required' => true,
                    'help' => _('In Teams, add the Workflows template "Post to a channel when a webhook request is received", then copy its URL.')));
            case 'mattermost':
                return array(
                    array('name' => 'server', 'label' => _('Server Address'), 'secret' => false, 'required' => true,
                        'help' => _('Such as https://chat.example.com. A server in a sub-folder can include its path.')),
                    array('name' => 'access_token', 'label' => _('Access Token'), 'secret' => true, 'required' => true,
                        'help' => _("A bot account's token or a personal access token.")),
                    array('name' => 'channel_id', 'label' => _('Channel ID'), 'secret' => false, 'required' => true,
                        'help' => _("The channel's 26-character ID, from its View Info.")));
            case 'rocketchat':
                return array(
                    array('name' => 'webhook_url', 'label' => _('Incoming Webhook URL'), 'secret' => true, 'required' => true,
                        'help' => _('From Administration -> Integrations, create an incoming webhook and copy its URL.')),
                    array('name' => 'channel', 'label' => _('Channel'), 'secret' => false, 'required' => false,
                        'help' => _("Optional, such as #alerts. It overrides the integration's own channel.")));
            case 'googlechat':
                return array(array('name' => 'webhook_url', 'label' => _('Webhook URL'), 'secret' => true, 'required' => true,
                    'help' => _("In the space's Apps & integrations -> Webhooks, add a webhook and copy its URL.")));
            case 'matrix':
                return array(
                    array('name' => 'server', 'label' => _('Homeserver Address'), 'secret' => false, 'required' => true,
                        'help' => _('Such as https://matrix.example.org.')),
                    array('name' => 'access_token', 'label' => _('Access Token'), 'secret' => true, 'required' => true,
                        'help' => _('The access token of a bot account that has joined the room.')),
                    array('name' => 'room', 'label' => _('Room'), 'secret' => false, 'required' => true,
                        'help' => _('A room ID such as !abc123:example.org, or an alias such as #alerts:example.org.')));
            case 'zulip':
                return array(
                    array('name' => 'server', 'label' => _('Server Address'), 'secret' => false, 'required' => true,
                        'help' => _('Such as https://example.zulipchat.com.')),
                    array('name' => 'bot_email', 'label' => _('Bot Email'), 'secret' => false, 'required' => true,
                        'help' => _("The bot's email address, from Personal settings -> Bots.")),
                    array('name' => 'api_key', 'label' => _('API Key'), 'secret' => true, 'required' => true,
                        'help' => _("The bot's API key.")),
                    array('name' => 'channel', 'label' => _('Channel Name'), 'secret' => false, 'required' => true,
                        'help' => _('The Zulip channel (stream) to post in.')),
                    array('name' => 'topic', 'label' => _('Topic'), 'secret' => false, 'required' => true,
                        'help' => _('The topic messages go under.')));
            case 'ntfy':
                return array(
                    array('name' => 'server', 'label' => _('Server Address'), 'secret' => false, 'required' => true,
                        'help' => _("Such as https://ntfy.sh, or your own server. A server in a sub-folder isn't supported.")),
                    array('name' => 'topic', 'label' => _('Topic'), 'secret' => false, 'required' => true,
                        'help' => _('Letters, digits, hyphens, and underscores. On ntfy.sh, anyone who knows a topic\'s name can read it unless it\'s reserved, so use a long random name.')),
                    array('name' => 'token', 'label' => _('Access Token'), 'secret' => true, 'required' => false,
                        'help' => _('Optional, for a topic that needs one.')),
                    array('name' => 'username', 'label' => _('Username'), 'secret' => false, 'required' => false,
                        'help' => _('Optional, instead of an access token.')),
                    array('name' => 'password', 'label' => _('Password'), 'secret' => true, 'required' => false,
                        'help' => _('Optional, with the username.')));
            case 'pushover':
                return array(
                    array('name' => 'user_key', 'label' => _('User Key'), 'secret' => true, 'required' => true,
                        'help' => _('Your user key (or a group key), from the Pushover dashboard.')),
                    array('name' => 'app_token', 'label' => _('Application Token'), 'secret' => true, 'required' => true,
                        'help' => _('Create an application in the Pushover dashboard and copy its API token.')));
            case 'webhook':
                return array(
                    array('name' => 'url', 'label' => _('URL'), 'secret' => true, 'required' => true,
                        'help' => _("The address DomainMOD posts JSON to. It's treated as a secret, since many services put a token in it.")),
                    array('name' => 'signing_secret', 'label' => _('Signing Secret'), 'secret' => true, 'required' => false,
                        'help' => _('Optional. With one, each request carries an X-DomainMOD-Signature header your receiver can check.')),
                    array('name' => 'header_name', 'label' => _('Header Name'), 'secret' => false, 'required' => false,
                        'help' => _('Optional, for a receiver that checks a header: Authorization, or a name that starts with X-.')),
                    array('name' => 'header_value', 'label' => _('Header Value'), 'secret' => true, 'required' => false,
                        'help' => _("Optional, the header's value.")));
        }
        return array();
    }

    // The posted name of a type's field on the form
    public static function postName($type, $field)
    {
        return 'n_' . $type . '_' . $field;
    }

    // A JSON object as a channel's config or secrets keep it
    public static function encode(array $values)
    {
        // Non-ASCII characters are written as \u escapes, so a four-byte one (such as an emoji in a Zulip stream's
        // name) survives the database's three-byte utf8 columns and connection
        return json_encode((object) $values, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /*
     * A stored config or secrets object as an array with only the type's keys, or null when it can't be read (bad
     * JSON, not an object, or a value that isn't a string), which the caller treats as config_error, never as empty
     */
    public static function decode($json, array $keys)
    {
        try {
            $values = json_decode((string) $json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return null;
        }
        if (!is_array($values)) return null;
        $kept = array();
        foreach ($keys as $key) {
            if (!array_key_exists($key, $values)) continue;
            if (!is_string($values[$key]) && !is_int($values[$key])) return null;
            $kept[$key] = (string) $values[$key];
        }
        return $kept;
    }

    // Whether a decoded config and secrets hold every key the type needs to send
    public static function isComplete($type, $config, $secrets)
    {
        if (!is_array($config) || !is_array($secrets)) return false;
        foreach (self::KEYS[$type][0] ?? array() as $key) {
            if (in_array($key, array('channel', 'username', 'header_name', 'path'), true)) continue;
            if (!array_key_exists($key, $config)) return false;
        }
        foreach (self::REQUIRED_SECRETS[$type] ?? array() as $key) {
            if (($secrets[$key] ?? '') === '') return false;
        }
        return true;
    }

    /*
     * A server address as typed (such as https://chat.example.com:8443/team) as array(scheme, host, port, path), with
     * the host lowercase and the path without a trailing slash, or null when it isn't an http or https address with a
     * host and nothing else (no user information, query, or fragment)
     */
    public static function serverParts($text)
    {
        $text = trim((string) $text);
        if ($text === '' || strlen($text) > self::MAX_URL) return null;
        $parts = OutboundGuard::urlParts($text);
        if ($parts === null || !in_array($parts[0], array('http', 'https'), true) || $parts[1] === '' || $parts[2] < 1) return null;
        if (!preg_match('#^[a-z]+://[^/?\#]*(/[^?\#]*)?$#i', $text, $matches)) return null;
        if (strpos(preg_replace('#^[a-z]+://#i', '', $text), '@') !== false) return null;
        $path = rtrim((string) ($matches[1] ?? ''), '/');
        return array($parts[0], strtolower($parts[1]), (int) $parts[2], $path);
    }

    // A server as it's shown (masked: scheme and host, and the port when it isn't the scheme's own)
    public static function serverText($scheme, $host, $port)
    {
        $default = $scheme === 'http' ? 80 : 443;
        return $scheme . '://' . $host . ((int) $port !== $default ? ':' . (int) $port : '');
    }

    /*
     * A pasted URL taken apart for its type, as array(config, secrets) or a message saying why it's refused. Each
     * type keeps only what its bridge needs, and never the URL itself.
     */
    public static function parseUrl($type, $url)
    {
        $url = trim((string) $url);
        // Every pasted URL has the same limit as the form's field
        if (strlen($url) > self::MAX_URL) return _('This value is too long or has characters that can\'t be used.');
        $parts = OutboundGuard::urlParts($url);
        $query = parse_url($url, PHP_URL_QUERY);
        $path = (string) parse_url($url, PHP_URL_PATH);
        $has_userinfo = $parts !== null && strpos(preg_replace('#^[a-z]+://#i', '', explode('/', $url, 4)[2] ?? ''), '@') !== false;
        $has_userinfo = $has_userinfo || ($parts !== null && preg_match('#^[a-z]+://[^/?\#]*@#i', $url));
        switch ($type) {
            case 'discord':
                if ($parts === null || $parts[0] !== 'https' || $has_userinfo || $parts[3] || $query !== null
                    || !in_array(strtolower($parts[1]), self::DISCORD_HOSTS, true)
                    || !preg_match('#^/api/webhooks/([0-9]{1,30})/([A-Za-z0-9_-]{1,200})/?$#', $path, $matches)
                    || strpos($url, '#') !== false) {
                    return _("Paste the webhook URL from Discord's Integrations settings.");
                }
                return array(array('webhook_id' => $matches[1]), array('webhook_token' => $matches[2]));
            case 'teams':
                if ($parts !== null && preg_match('/(^|\.)webhook\.office\.com$/i', $parts[1])) {
                    return _('Microsoft retired these connectors. Create a Workflows webhook in Teams and paste its URL.');
                }
                $host = $parts !== null ? strtolower($parts[1]) : '';
                $suffix_ok = false;
                foreach (self::TEAMS_SUFFIXES as $suffix) {
                    if ($host !== '' && substr($host, -strlen($suffix)) === $suffix && strlen($host) > strlen($suffix)) $suffix_ok = true;
                }
                parse_str((string) $query, $query_values);
                if ($parts === null || $parts[0] !== 'https' || $has_userinfo || !$suffix_ok || $path === '' || $path === '/'
                    || ($query_values['sig'] ?? '') === '' || strpos($url, '#') !== false) {
                    return _('Paste the Workflows webhook URL from Teams. It starts with https:// and includes sig= in its address.');
                }
                return array(array('host' => $host, 'port' => (string) $parts[2]), array('path' => $path . '?' . $query));
            case 'rocketchat':
                if ($parts === null || !in_array($parts[0], array('http', 'https'), true) || $has_userinfo || $query !== null
                    || strpos($url, '#') !== false
                    || !preg_match('#^/hooks/([A-Za-z0-9_-]{1,100}/[A-Za-z0-9_-]{1,200})/?$#', $path, $matches)) {
                    return _('Paste the incoming webhook URL from Rocket.Chat. It looks like https://chat.example.com/hooks/...');
                }
                return array(array('scheme' => $parts[0], 'host' => strtolower($parts[1]), 'port' => (string) $parts[2]),
                    array('hook' => $matches[1]));
            case 'googlechat':
                parse_str((string) $query, $query_values);
                $extra = array_diff(array_keys($query_values), array('key', 'token'));
                if ($parts === null || $parts[0] !== 'https' || $has_userinfo || strtolower($parts[1]) !== 'chat.googleapis.com'
                    || $parts[3] || strpos($url, '#') !== false
                    || !preg_match('#^/v1/spaces/([A-Za-z0-9_-]{1,100})/messages$#', $path, $matches)
                    || !is_string($query_values['key'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,200}$/', $query_values['key'])
                    || !is_string($query_values['token'] ?? null) || !preg_match('/^[A-Za-z0-9_=%.-]{1,300}$/', $query_values['token'])
                    || $extra) {
                    return _("Paste the webhook URL from the Google Chat space's Apps & integrations -> Webhooks.");
                }
                return array(array('space' => $matches[1]), array('key' => $query_values['key'], 'token' => $query_values['token']));
            case 'webhook':
                if ($parts === null || !in_array($parts[0], array('http', 'https'), true) || $parts[1] === '' || $parts[2] < 1
                    || strlen($url) > self::MAX_URL || strpos($url, '#') !== false) {
                    return _('Enter the full address, starting with https://.');
                }
                if ($has_userinfo) return _("Don't put a username or password in the URL. Use the header fields instead.");
                return array(array(), array('url' => $url));
        }
        return _('This address isn\'t valid.');
    }

    // The scheme, host, and port a type's requests go to, from its stored config and secrets, or null when unknown
    public static function destination($type, array $config, array $secrets)
    {
        if (isset(self::FIXED_HOSTS[$type])) {
            if ($type === 'discord') return array('https', 'discord.com', 443);
            return array('https', self::FIXED_HOSTS[$type], 443);
        }
        if ($type === 'teams') return array('https', (string) ($config['host'] ?? ''), (int) ($config['port'] ?? 443));
        if ($type === 'webhook') {
            $parts = OutboundGuard::urlParts((string) ($secrets['url'] ?? ''));
            return $parts === null ? null : array($parts[0], strtolower($parts[1]), (int) $parts[2]);
        }
        if (isset($config['host'])) {
            return array((string) ($config['scheme'] ?? 'https'), (string) $config['host'], (int) ($config['port'] ?? 443));
        }
        return null;
    }

    // Where a channel points, masked, as the list shows it (never a secret)
    public static function displayTarget($type, array $config, array $secrets)
    {
        $short = function ($value, $keep = 6) {
            $value = (string) $value;
            return strlen($value) > $keep ? substr($value, 0, $keep) . '…' : $value;
        };
        switch ($type) {
            case 'telegram':
                // TRANSLATORS: Shown after Telegram's address in the channel list. %s is the chat's ID, such as -1001234567890.
                return 'api.telegram.org, ' . sprintf(_('chat %s'), $short($config['chat_id'] ?? '', 7));
            case 'discord':
                return 'discord.com/…';
            case 'slack':
                return 'slack.com, ' . ($config['channel_id'] ?? '');
            case 'teams':
                return 'https://' . ($config['host'] ?? '') . '/…';
            case 'googlechat':
                return 'chat.googleapis.com, ' . $short($config['space'] ?? '', 8);
            case 'pushover':
                return 'api.pushover.net';
            case 'webhook':
                $destination = self::destination($type, $config, $secrets);
                return $destination === null ? '' : self::serverText($destination[0], $destination[1], $destination[2]) . '/…';
            case 'email':
                return _('Your email address');
            case 'mattermost':
            case 'rocketchat':
            case 'matrix':
            case 'zulip':
            case 'ntfy':
                $text = self::serverText($config['scheme'] ?? 'https', $config['host'] ?? '', $config['port'] ?? 443);
                if ($type === 'ntfy') return $text . ', ' . ($config['topic'] ?? '');
                if ($type === 'matrix') return $text . ', ' . ($config['room'] ?? '');
                if ($type === 'zulip') return $text . ', ' . ($config['channel'] ?? '');
                return $text . '/…';
        }
        return '';
    }

    // A destination's identity (the type plus every key in both objects except the webhook's signing secret, plus the
    // private network box), so a save compares decoded values, not JSON text
    public static function destinationKey($type, array $config, array $secrets, $allow_private)
    {
        unset($secrets['signing_secret']);
        ksort($config);
        ksort($secrets);
        // The box counts only where it applies (a self-hosted type)
        return hash('sha256', json_encode(array((string) $type, $config, $secrets, self::hasServer($type) ? (int) $allow_private : 0)));
    }

    /*
     * A save's posted values for a type, checked: array('config' => ..., 'secrets' => ..., 'errors' => array(field name
     * => message)). $saved is the stored channel's array('config', 'secrets', 'unreadable', 'type') or null for a new
     * one. A secret left empty keeps its saved value, except when the server changes (every required secret has to be
     * typed again, and each optional one is cleared unless it's typed), or when the saved secrets can't be read (every
     * required one typed again, and each optional one typed or its Remove box ticked). $allow_plain_http is whether a
     * plain http:// server may be saved (a system channel with the private network box, see NotifyHttp).
     */
    public static function fromPost($type, array $post, $saved, $allow_plain_http)
    {
        $errors = array();
        $config = array();
        $secrets = array();
        $same_type = is_array($saved) && ($saved['type'] ?? '') === $type;
        $saved_config = $same_type && is_array($saved['config'] ?? null) ? $saved['config'] : array();
        $unreadable = $same_type && !empty($saved['unreadable']);
        $saved_secrets = $same_type && !$unreadable && is_array($saved['secrets'] ?? null) ? $saved['secrets'] : array();
        $value = function ($field) use ($post, $type) {
            $posted = $post[self::postName($type, $field)] ?? '';
            return is_string($posted) ? trim($posted) : '';
        };
        $remove = function ($field) use ($post, $type) {
            return ($post[self::postName($type, $field) . '_remove'] ?? '') === '1';
        };
        $control = function ($text) {
            return preg_match('/[\x00-\x1f\x7f]/', $text) === 1;
        };

        // The pasted-URL types: a new URL replaces every part, an empty field keeps the saved parts
        if (in_array($type, array('discord', 'teams', 'rocketchat', 'googlechat'), true)) {
            $url = $value('webhook_url');
            if ($url !== '') {
                $parsed = self::parseUrl($type, $url);
                if (is_string($parsed)) {
                    $errors[self::postName($type, 'webhook_url')] = $parsed;
                } else {
                    list($config, $secrets) = $parsed;
                    if ($type === 'rocketchat' && $config['scheme'] === 'http' && !$allow_plain_http) {
                        $errors[self::postName($type, 'webhook_url')] = _('Use an https:// address.');
                    }
                }
            } elseif ($saved_config && !$unreadable && self::isComplete($type, $saved_config, $saved_secrets)) {
                foreach (self::KEYS[$type][0] as $key) if (isset($saved_config[$key])) $config[$key] = $saved_config[$key];
                foreach (self::KEYS[$type][1] as $key) if (isset($saved_secrets[$key])) $secrets[$key] = $saved_secrets[$key];
            } else {
                $errors[self::postName($type, 'webhook_url')] = $unreadable ? Form::requiredUnreadableNote() : _('Enter the webhook URL.');
            }
            if ($type === 'rocketchat') {
                $channel = $value('channel');
                if ($channel !== '' && (!preg_match('/^[#@]?[A-Za-z0-9._-]{1,80}$/', $channel))) {
                    $errors[self::postName($type, 'channel')] = _('Enter a channel such as #alerts, or leave it empty.');
                }
                $config['channel'] = $channel;
            }
            return array('config' => $config, 'secrets' => $secrets, 'errors' => $errors);
        }

        // A server address (Mattermost, Matrix, Zulip, and ntfy)
        $server_changed = false;
        if (in_array($type, array('mattermost', 'matrix', 'zulip', 'ntfy'), true)) {
            $server = $value('server');
            if ($server === '' && $type === 'ntfy') $server = self::DEFAULT_NTFY_SERVER;
            $parts = self::serverParts($server);
            if ($parts === null) {
                $errors[self::postName($type, 'server')] = _('Enter the server\'s address, starting with https://.');
            } elseif ($parts[0] === 'http' && (!$allow_plain_http || !in_array($type, self::PLAIN_HTTP_TYPES, true))) {
                $errors[self::postName($type, 'server')] = in_array($type, self::PLAIN_HTTP_TYPES, true) && $allow_plain_http
                    ? _('Use an https:// address.')
                    : _('Use an https:// address. A server on a private network needs HTTPS with a certificate this server trusts.');
            } elseif ($parts[3] !== '' && $type !== 'mattermost') {
                $errors[self::postName($type, 'server')] = _('Enter only the server\'s address, without a path.');
            } else {
                $config['scheme'] = $parts[0];
                $config['host'] = $parts[1];
                $config['port'] = (string) $parts[2];
                if ($type === 'mattermost') $config['path'] = $parts[3];
            }
            // A new path counts too, since one host can serve unrelated services under different paths
            $server_changed = !$saved_config || ($saved_config['scheme'] ?? '') !== ($config['scheme'] ?? '')
                || ($saved_config['host'] ?? '') !== ($config['host'] ?? '') || ($saved_config['port'] ?? '') !== ($config['port'] ?? '')
                || ($saved_config['path'] ?? '') !== ($config['path'] ?? '');
        }
        if ($type === 'webhook') {
            $url = $value('url');
            if ($url !== '') {
                $parsed = self::parseUrl('webhook', $url);
                if (is_string($parsed)) {
                    $errors[self::postName($type, 'url')] = $parsed;
                } else {
                    $secrets['url'] = $parsed[1]['url'];
                    $parts = OutboundGuard::urlParts($secrets['url']);
                    if ($parts[0] === 'http' && !$allow_plain_http) $errors[self::postName($type, 'url')] = _('Use an https:// address.');
                }
            } elseif (!$unreadable && ($saved_secrets['url'] ?? '') !== '') {
                $secrets['url'] = $saved_secrets['url'];
            } else {
                $errors[self::postName($type, 'url')] = $unreadable ? Form::requiredUnreadableNote() : _('Enter the URL.');
            }
            $old = OutboundGuard::urlParts((string) ($saved_secrets['url'] ?? ''));
            $new = OutboundGuard::urlParts((string) ($secrets['url'] ?? ''));
            // Any change to the URL counts, since one host can route different paths to different receivers
            $server_changed = $old === null || $new === null || (string) ($saved_secrets['url'] ?? '') !== (string) ($secrets['url'] ?? '');
        }

        // Every other field
        foreach (self::fields($type) as $field) {
            $name = $field['name'];
            if (in_array($name, array('server', 'url'), true)) continue;
            $typed = $value($name);
            $post_name = self::postName($type, $name);
            if ($typed !== '' && (strlen($typed) > ($field['secret'] ? self::MAX_TOKEN : self::MAX_FIELD) || $control($typed))) {
                $errors[$post_name] = _('This value is too long or has characters that can\'t be used.');
                continue;
            }
            if ($field['secret']) {
                $required = in_array($name, self::REQUIRED_SECRETS[$type], true);
                if ($typed !== '') {
                    $secrets[$name] = $typed;
                } elseif ($unreadable) {
                    if ($required) {
                        $errors[$post_name] = Form::requiredUnreadableNote();
                    } elseif (!$remove($name) && $saved !== null && self::wasSet($saved, $name)) {
                        $errors[$post_name] = _('Enter each saved value again, or remove it.');
                    }
                } elseif ($server_changed && $saved_config) {
                    if ($required) $errors[$post_name] = _('Enter the credentials again for the new server.');
                } elseif ($required) {
                    if (($saved_secrets[$name] ?? '') !== '') {
                        $secrets[$name] = $saved_secrets[$name];
                    } else {
                        // TRANSLATORS: %s is a field's label on the notification channel form, such as Bot Token or Chat ID.
                        $errors[$post_name] = sprintf(_('Enter a value for %s.'), $field['label']);
                    }
                } elseif (!$remove($name) && ($saved_secrets[$name] ?? '') !== '' && !($server_changed && $type === 'webhook')) {
                    $secrets[$name] = $saved_secrets[$name];
                }
            } else {
                if ($typed === '' && $type === 'zulip' && $name === 'topic') $typed = self::DEFAULT_ZULIP_TOPIC;
                if ($typed === '' && $field['required']) {
                    // TRANSLATORS: %s is a field's label on the notification channel form, such as Bot Token or Chat ID.
                    $errors[$post_name] = sprintf(_('Enter a value for %s.'), $field['label']);
                    continue;
                }
                $config[$name] = $typed;
            }
        }

        // A webhook whose server changed keeps no optional secret that wasn't typed again
        if ($type === 'webhook' && $server_changed && $saved_config !== array()) {
            foreach (array('signing_secret', 'header_value') as $name) {
                if ($value($name) === '') unset($secrets[$name]);
            }
        }

        $errors += self::validate($type, $config, $secrets);
        return array('config' => $config, 'secrets' => $secrets, 'errors' => $errors);
    }

    // Whether a saved channel had an optional secret set (unknown for an unreadable object, which counts as set)
    protected static function wasSet($saved, $name)
    {
        if (!empty($saved['unreadable'])) return true;
        return (($saved['secrets'][$name] ?? '') !== '');
    }

    // Each type's own value rules, as array(posted field name => message)
    public static function validate($type, array $config, array $secrets)
    {
        $errors = array();
        $bad = function ($field, $message) use (&$errors, $type) {
            $name = self::postName($type, $field);
            if (!isset($errors[$name])) $errors[$name] = $message;
        };
        switch ($type) {
            case 'telegram':
                if (isset($secrets['bot_token']) && !preg_match('/^[0-9]{5,15}:[A-Za-z0-9_-]{30,50}$/', $secrets['bot_token'])) {
                    $bad('bot_token', _("That doesn't look like a Telegram bot token, such as 123456789:AAE...."));
                }
                if (isset($config['chat_id']) && !preg_match('/^(-?[0-9]{1,20}|@[A-Za-z0-9_]{5,32})$/', $config['chat_id'])) {
                    $bad('chat_id', _('Enter a chat ID such as -1001234567890, or @channelname.'));
                }
                break;
            case 'slack':
                if (isset($secrets['bot_token']) && !preg_match('/^xox(b-|p-|a-2)[A-Za-z0-9-]+$/', $secrets['bot_token'])) {
                    $bad('bot_token', _('Enter a bot token that starts with xoxb-.'));
                }
                if (isset($config['channel_id']) && !preg_match('/^[CGD][A-Z0-9]{8,12}$/', $config['channel_id'])) {
                    $bad('channel_id', _('Enter a channel ID such as C0123456789.'));
                }
                break;
            case 'mattermost':
                if (isset($config['channel_id']) && !preg_match('/^[a-z0-9]{26}$/', $config['channel_id'])) {
                    $bad('channel_id', _('Enter the 26-character channel ID.'));
                }
                if (isset($secrets['access_token']) && !preg_match('/^[A-Za-z0-9]{26}$/', $secrets['access_token'])) {
                    $bad('access_token', _('Enter the 26-character access token.'));
                }
                break;
            case 'matrix':
                $room = (string) ($config['room'] ?? '');
                $room_ok = preg_match('/^![^\s\/?#]{1,255}$/', $room) || preg_match('/^#[^\s:\/?#]{1,255}:[A-Za-z0-9.:\[\]-]{1,255}$/', $room);
                if (isset($config['room']) && !$room_ok) {
                    $bad('room', _('Enter a room ID such as !abc123:example.org, or an alias such as #alerts:example.org.'));
                }
                break;
            case 'zulip':
                if (isset($config['bot_email']) && !filter_var($config['bot_email'], FILTER_VALIDATE_EMAIL)) {
                    $bad('bot_email', _('Enter the bot\'s email address.'));
                }
                if (isset($secrets['api_key']) && !preg_match('/^[A-Za-z0-9]{32}$/', $secrets['api_key'])) {
                    $bad('api_key', _('Enter the 32-character API key.'));
                }
                if (isset($config['channel']) && (mb_strlen($config['channel']) < 1 || mb_strlen($config['channel']) > self::ZULIP_NAME_MAX)) {
                    // TRANSLATORS: %s is a number of characters
                    $bad('channel', sprintf(ngettext('Enter a channel name of up to %s character.', 'Enter a channel name of up to %s characters.',
                        self::ZULIP_NAME_MAX), self::ZULIP_NAME_MAX));
                }
                if (isset($config['topic']) && (mb_strlen($config['topic']) < 1 || mb_strlen($config['topic']) > self::ZULIP_NAME_MAX || $config['topic'] === '0')) {
                    // TRANSLATORS: %s is a number of characters
                    $bad('topic', sprintf(ngettext('Enter a topic of up to %s character.', 'Enter a topic of up to %s characters.', self::ZULIP_NAME_MAX),
                        self::ZULIP_NAME_MAX));
                }
                break;
            case 'ntfy':
                if (isset($config['topic']) && !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $config['topic'])) {
                    $bad('topic', _('Use up to 64 letters, digits, hyphens, and underscores.'));
                }
                if (($secrets['token'] ?? '') !== '' && (($config['username'] ?? '') !== '' || ($secrets['password'] ?? '') !== '')) {
                    $bad('token', _('Use an access token or a username and password, not both.'));
                }
                if (($config['username'] ?? '') !== '' && ($secrets['password'] ?? '') === '') {
                    $bad('password', _('Enter the password for the username.'));
                }
                if (($config['username'] ?? '') === '' && ($secrets['password'] ?? '') !== '') {
                    $bad('username', _('Enter the username for the password.'));
                }
                break;
            case 'pushover':
                foreach (array('user_key', 'app_token') as $key) {
                    if (isset($secrets[$key]) && !preg_match('/^[A-Za-z0-9]{30}$/', $secrets[$key])) {
                        $bad($key, _('Enter the 30-character value from the Pushover dashboard.'));
                    }
                }
                break;
            case 'webhook':
                $name = (string) ($config['header_name'] ?? '');
                if ($name !== '' && !(strcasecmp($name, 'Authorization') === 0 || preg_match('/^X-[A-Za-z0-9-]{1,60}$/', $name))) {
                    $bad('header_name', _('Use Authorization, or a name that starts with X- (letters, digits, and hyphens).'));
                } elseif ($name !== '' && stripos($name, 'X-DomainMOD-') === 0) {
                    $bad('header_name', _("A header name can't start with X-DomainMOD-."));
                }
                if ($name !== '' && ($secrets['header_value'] ?? '') === '') $bad('header_value', _('Enter the header\'s value.'));
                if ($name === '' && ($secrets['header_value'] ?? '') !== '') $bad('header_name', _('Enter the header\'s name.'));
                break;
        }
        return $errors;
    }

    // A new webhook signing secret: 32 random bytes, base64url
    public static function newSigningSecret()
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    // A random ntfy topic name the page offers
    public static function randomTopic()
    {
        return 'domainmod-' . bin2hex(random_bytes(12));
    }

} //@formatter:on
