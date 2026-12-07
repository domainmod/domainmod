<?php
/**
 * /classes/DomainMOD/NotifyWebhook.php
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
 * The generic webhook sender: a POST of DomainMOD's own JSON payload (NotifyMessage::webhookPayload()) through the
 * attempt's guarded client, with the X-DomainMOD headers, the optional signature, and the optional auth header. It
 * reads only the final status line and headers and then cancels the response, so a large or stalled body never changes
 * the result, and returns the same result array as NotifyTransports::send().
 */
class NotifyWebhook
{
    // The request's headers for one attempt (the timestamp is new on each attempt, and the signature with it)
    public static function headers(array $config, array $secrets, $event, $delivery_id, $body, $timestamp)
    {
        $headers = array(
            'Content-Type' => 'application/json',
            'X-DomainMOD-Event' => (string) $event,
            'X-DomainMOD-Delivery' => (string) $delivery_id,
            'X-DomainMOD-Timestamp' => (string) $timestamp);
        if (($secrets['signing_secret'] ?? '') !== '') {
            $headers['X-DomainMOD-Signature'] = NotifyMessage::signature($secrets['signing_secret'], $timestamp, $body);
        }
        $name = (string) ($config['header_name'] ?? '');
        $value = (string) ($secrets['header_value'] ?? '');
        if ($name !== '' && $value !== '' && !preg_match('/[\x00-\x1f\x7f]/', $name . $value)
            && stripos($name, 'X-DomainMOD-') !== 0) {
            $headers[$name] = $value;
        }
        return $headers;
    }

    public static function send(array $config, array $secrets, $event, $delivery_id, $body, NotifyGuardedClient $client)
    {
        $thrown = null;
        $response = null;
        try {
            $response = $client->request('POST', (string) $secrets['url'], array(
                'headers' => self::headers($config, $secrets, $event, $delivery_id, $body, time()),
                'body' => (string) $body));
            $response->getStatusCode();
            $response->getHeaders(false);
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        // A 2xx is a success once its status and headers have arrived, however the body would have ended
        $result = NotifyTransports::classify($client, null);
        if ($response !== null) {
            try {
                $response->cancel();
            } catch (\Throwable $ignored) {
            }
        }
        if ($result['result'] === 'ok' && $thrown !== null && $client->record['response'] === null) {
            $result['result'] = NotifyTransports::transportResult($thrown);
        }
        return $result;
    }

} //@formatter:on
