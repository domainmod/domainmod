<?php
/**
 * /classes/DomainMOD/NotifyTransports.php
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

use Symfony\Component\Notifier\Bridge\Discord\DiscordOptions;
use Symfony\Component\Notifier\Bridge\Discord\DiscordTransport;
use Symfony\Component\Notifier\Bridge\GoogleChat\GoogleChatOptions;
use Symfony\Component\Notifier\Bridge\GoogleChat\GoogleChatTransport;
use Symfony\Component\Notifier\Bridge\Matrix\MatrixOptions;
use Symfony\Component\Notifier\Bridge\Matrix\MatrixTransport;
use Symfony\Component\Notifier\Bridge\Mattermost\MattermostOptions;
use Symfony\Component\Notifier\Bridge\Mattermost\MattermostTransport;
use Symfony\Component\Notifier\Bridge\MicrosoftTeams\MicrosoftTeamsOptions;
use Symfony\Component\Notifier\Bridge\MicrosoftTeams\MicrosoftTeamsTransport;
use Symfony\Component\Notifier\Bridge\Ntfy\NtfyOptions;
use Symfony\Component\Notifier\Bridge\Ntfy\NtfyTransport;
use Symfony\Component\Notifier\Bridge\Pushover\PushoverOptions;
use Symfony\Component\Notifier\Bridge\Pushover\PushoverTransport;
use Symfony\Component\Notifier\Bridge\RocketChat\RocketChatOptions;
use Symfony\Component\Notifier\Bridge\RocketChat\RocketChatTransport;
use Symfony\Component\Notifier\Bridge\Slack\Block\SlackSectionBlock;
use Symfony\Component\Notifier\Bridge\Slack\SlackOptions;
use Symfony\Component\Notifier\Bridge\Slack\SlackTransport;
use Symfony\Component\Notifier\Bridge\Telegram\TelegramOptions;
use Symfony\Component\Notifier\Bridge\Telegram\TelegramTransport;
use Symfony\Component\Notifier\Bridge\Zulip\ZulipOptions;
use Symfony\Component\Notifier\Bridge\Zulip\ZulipTransport;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\PushMessage;

/*
 * The only class that uses Symfony Notifier's bridges: for one attempt it builds the type's transport directly (never
 * from a DSN or a factory) with the attempt's guarded client (NotifyGuardedClient), builds the message from a summary
 * (NotifyMessage), sends it, and turns whatever happened into one result code. No Symfony exception, exception
 * message, or response body ever leaves it: only the code, the HTTP status, and a Retry-After value.
 */
class NotifyTransports
{
    /*
     * Sends one summary (see NotifyMessage::summary()) to a channel through its guarded client: array('result' => code,
     * 'status' => HTTP status or 0, 'retry_after' => seconds or null, 'unsent' => whether nothing was sent because the
     * client refused the first request as unsent, see NotifyGuardedClient)
     */
    public static function send($type, array $config, array $secrets, array $summary, NotifyGuardedClient $client)
    {
        $thrown = null;
        set_error_handler(function ($severity, $message) {
            throw new \ErrorException('warning', 0, $severity);
        });
        try {
            try {
                list($transport, $message) = self::build($type, $config, $secrets, $summary, $client);
                $transport->send($message);
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            return self::classify($client, $thrown);
        } finally {
            restore_error_handler();
        }
    }

    // The type's transport and message, as array(transport, message)
    public static function build($type, array $config, array $secrets, array $summary, $client)
    {
        $host = (string) ($config['host'] ?? '');
        $port = (int) ($config['port'] ?? 0);
        $https = ($config['scheme'] ?? 'https') !== 'http';
        $at = function ($transport) use ($host, $port, $https) {
            if ($host !== '') $transport->setHost($host);
            if ($port > 0 && $port !== ($https ? 443 : 80)) $transport->setPort($port);
            return $transport;
        };
        $title = (string) $summary['title'];
        $body = (string) $summary['body'];
        $url = (string) ($summary['url'] ?? '');
        $urgent = !empty($summary['urgent']);

        switch ($type) {
            case 'telegram':
                $transport = new TelegramTransport((string) $secrets['bot_token'], (string) $config['chat_id'], $client);
                return array($transport, new ChatMessage($body, (new TelegramOptions())
                    ->parseMode(TelegramOptions::PARSE_MODE_HTML)->disableWebPagePreview(true)));
            case 'discord':
                $transport = new DiscordTransport((string) $secrets['webhook_token'], (string) $config['webhook_id'], $client);
                return array($transport, new ChatMessage($body, (new DiscordOptions())->username('DomainMOD')));
            case 'slack':
                $transport = new SlackTransport((string) $secrets['bot_token'], (string) $config['channel_id'], $client);
                return array($transport, new ChatMessage($title, (new SlackOptions())->mrkdwn(true)
                    ->block((new SlackSectionBlock())->text($body, true))));
            case 'teams':
                $transport = $at(new MicrosoftTeamsTransport((string) $secrets['path'], $client));
                return array($transport, new ChatMessage($title, (new MicrosoftTeamsOptions())->title($title)
                    ->summary($title)->text(str_replace("\n", "\n\n", $body))));
            case 'mattermost':
                $transport = $at(new MattermostTransport((string) $secrets['access_token'], (string) $config['channel_id'],
                    ($config['path'] ?? '') === '' ? null : (string) $config['path'], $client));
                return array($transport, new ChatMessage($body, new MattermostOptions()));
            case 'rocketchat':
                $channel = (string) ($config['channel'] ?? '');
                $transport = $at(new RocketChatTransport((string) $secrets['hook'], $channel === '' ? null : $channel, $client));
                return array($transport, new ChatMessage($body, new RocketChatOptions()));
            case 'googlechat':
                $transport = new GoogleChatTransport((string) $config['space'], (string) $secrets['key'], (string) $secrets['token'],
                    null, $client);
                return array($transport, new ChatMessage($body, (new GoogleChatOptions())->text($body)));
            case 'matrix':
                $transport = $at(new MatrixTransport((string) $secrets['access_token'], $https, $client));
                // An empty m.mentions says the message mentions no one, so a name such as "VPS @room" can't notify the room
                return array($transport, new ChatMessage($body, new MatrixOptions(array('recipient_id' => (string) $config['room'],
                    'msgtype' => 'm.text', 'format' => '', 'm.mentions' => new \stdClass()))));
            case 'zulip':
                $transport = $at(new ZulipTransport((string) $config['bot_email'], (string) $secrets['api_key'],
                    (string) $config['channel'], $client));
                $topic = (string) ($config['topic'] ?? '') !== '' ? (string) $config['topic'] : NotifyServices::DEFAULT_ZULIP_TOPIC;
                return array($transport, new ChatMessage($body, new ZulipOptions($topic)));
            case 'ntfy':
                $transport = $at(new NtfyTransport((string) $config['topic'], $https, $client));
                if (($config['username'] ?? '') !== '' && ($secrets['password'] ?? '') !== '') {
                    $transport->setUser((string) $config['username']);
                    $transport->setPassword((string) $secrets['password']);
                } elseif (($secrets['token'] ?? '') !== '') {
                    $transport->setPassword((string) $secrets['token']);
                }
                $options = (new NtfyOptions())->setTitle($title)->setMessage($body)
                    ->setPriority($urgent ? NtfyOptions::PRIORITY_HIGH : NtfyOptions::PRIORITY_DEFAULT);
                if ($url !== '') $options->setClick($url);
                return array($transport, new PushMessage($title, $body, $options));
            case 'pushover':
                $transport = new PushoverTransport((string) $secrets['user_key'], (string) $secrets['app_token'], $client);
                $short = mb_strlen($title) > NotifyMessage::PUSHOVER_TITLE ? mb_substr($title, 0, NotifyMessage::PUSHOVER_TITLE - 1) . '…' : $title;
                $options = (new PushoverOptions())->title($short)->priority($urgent ? 1 : 0);
                // The label comes with the summary, built in the channel's language (see NotifyMessage::linkTitle())
                if ($url !== '') $options->url($url)->urlTitle((string) ($summary['link_title'] ?? NotifyMessage::linkTitle()));
                return array($transport, new PushMessage($short, $body, $options));
        }
        throw new \InvalidArgumentException('type');
    }

    /*
     * The result, from the client's record first and then from what was thrown (see the plan's How a bridge send
     * works): unsent first, then a guard result, then the recorded status, then a transport error
     */
    public static function classify(NotifyGuardedClient $client, $thrown)
    {
        $record = $client->record;
        $out = array('result' => 'ok', 'status' => 0, 'retry_after' => null, 'unsent' => false);

        if ($record['refusal'] === 'unsent') return array('result' => '', 'status' => 0, 'retry_after' => null, 'unsent' => true);
        if ($record['guard'] === 'pin_mismatch') return array_merge($out, array('result' => 'server_problem'));
        if ($record['refusal'] === 'not_allowed') return array_merge($out, array('result' => 'not_allowed'));
        if ($record['refusal'] === 'timeout') return array_merge($out, array('result' => 'timeout'));

        $status = 0;
        $headers = array();
        $transport_error = null;
        if ($record['response'] !== null) {
            try {
                $status = (int) $record['response']->getStatusCode();
                $headers = $record['response']->getHeaders(false);
            } catch (\Throwable $e) {
                $transport_error = $e;
                $status = 0;
            }
        } elseif ($thrown !== null) {
            // Nothing was requested (bad stored input the form should have caught)
            return array_merge($out, array('result' => 'config_error'));
        }
        $out['status'] = $status;

        if ($status === 429) {
            $out['result'] = 'rate_limited';
            $out['retry_after'] = self::retryAfter($headers);
            return $out;
        }
        if ($status >= 200 && $status < 300) {
            if ($thrown === null) return $out;
            if ($record['too_large']) {
                $out['result'] = $record['message_request'] ? 'too_large' : 'timeout';
                return $out;
            }
            $out['result'] = $record['message_request'] ? 'bad_answer' : 'timeout';
            return $out;
        }
        if ($status >= 300 && $status < 400) return array_merge($out, array('result' => 'redirect'));
        if ($status === 408) return array_merge($out, array('result' => 'http_408'));
        if ($status >= 500) return array_merge($out, array('result' => 'http_5xx'));
        if ($status === 401) return array_merge($out, array('result' => 'http_401'));
        if ($status === 403) return array_merge($out, array('result' => 'http_403'));
        if ($status === 404 || $status === 410) return array_merge($out, array('result' => 'http_404'));
        if ($status >= 400) return array_merge($out, array('result' => 'http_4xx'));

        if ($record['too_large']) return array_merge($out, array('result' => 'too_large'));
        $out['result'] = self::transportResult($transport_error ?? $thrown, $record['response']);
        return $out;
    }

    // A transport error's result code, from cURL's own error (never shown or stored)
    public static function transportResult($e, $response = null)
    {
        $text = '';
        try {
            if ($response !== null) $text = (string) $response->getInfo('error');
        } catch (\Throwable $ignored) {
        }
        if ($text === '' && $e !== null) $text = $e->getMessage();
        $text = strtolower($text);
        if (strpos($text, 'resolve') !== false) return 'dns_failed';
        if (strpos($text, 'timed out') !== false || strpos($text, 'timeout') !== false || strpos($text, 'max duration') !== false) return 'timeout';
        if (strpos($text, 'ssl') !== false || strpos($text, 'certificate') !== false || strpos($text, 'tls') !== false) return 'tls_failed';
        return 'no_connect';
    }

    // Seconds to wait from a Retry-After header (seconds or an HTTP date), at most an hour, 10 minutes without one
    public static function retryAfter(array $headers)
    {
        $value = trim((string) ($headers['retry-after'][0] ?? ''));
        if ($value === '') return 600;
        if (preg_match('/^[0-9]{1,10}$/', $value)) return max(1, min(3600, (int) $value));
        $time = strtotime($value);
        if ($time === false) return 600;
        return max(1, min(3600, $time - time()));
    }

} //@formatter:on
