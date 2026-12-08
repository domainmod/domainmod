<?php
/**
 * /tests/Unit/NotificationsTest.php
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
namespace DomainMOD\Tests\Unit;

use DomainMOD\ChangeHistory;
use DomainMOD\ExpirationEmailTask;
use DomainMOD\Form;
use DomainMOD\NotificationsTask;
use DomainMOD\Notify;
use DomainMOD\NotifyFields;
use DomainMOD\NotifyGuardedClient;
use DomainMOD\NotifyHttp;
use DomainMOD\NotifyMessage;
use DomainMOD\NotifyPage;
use DomainMOD\NotifyServices;
use DomainMOD\NotifyTransports;
use DomainMOD\NotifyWebhook;
use DomainMOD\OutboundGuard;
use DomainMOD\ScheduledTasks;
use DomainMOD\SecretBox;
use DomainMOD\Smtp;
use DomainMOD\SmtpDeadline;
use DomainMOD\TaskContext;
use DomainMOD\TaskResult;
use DomainMOD\Tests\Support\PublicResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/*
 * Notifications (see DomainMOD\Notify and NOTIFICATIONS-PLAN.local.md): which changes can alert, the reminder offsets,
 * each service's message text and escaping, the webhook's payload and signature, the services' values, the guarded
 * client and each bridge's request against a stand-in server, and how the feature is wired into the rest of the app.
 * The worker's database passes are checked end to end against a real database (see the build's STATUS notes).
 */
class NotificationsTest extends TestCase
{
    // Every request the stand-in server got, as array(method, url, options)
    private $requests = array();

    protected function setUp(): void
    {
        PublicResolver::install();
        NotifyGuardedClient::resetPacing();
    }

    protected function tearDown(): void
    {
        NotifyHttp::$test_inner = null;
        PublicResolver::uninstall();
        NotifyGuardedClient::resetPacing();
    }

    private static function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    // A stand-in server answering every request with $responses in turn, recording each request
    private function server(array $responses)
    {
        $requests = &$this->requests;
        NotifyHttp::$test_inner = new MockHttpClient(function ($method, $url, $options) use (&$requests, &$responses) {
            $requests[] = array($method, $url, $options);
            return array_shift($responses) ?? new MockResponse('{"ok":true}', array('http_code' => 200));
        });
    }

    private function client($host, $scheme = 'https', $port = 443)
    {
        list($client, $result) = NotifyHttp::clientFor($scheme, $host, $port, OutboundGuard::PUBLIC, microtime(true) + 30);
        $this->assertSame('', $result);
        return $client;
    }

    private static function summary($type, ?array $items = null)
    {
        $items = $items ?? array(array('type' => 'domain', 'id' => 7, 'name' => 'example.com', 'expiry_date' => '2027-01-05', 'days_left' => 30));
        return NotifyMessage::summary($type, 'expiry.reminder', $items, count($items), 'https://dm.example.com');
    }

    public function testOnlyAlertableUpdatesAlert()
    {
        $this->assertTrue(NotifyFields::alertable('domain', 'expiry_date', '2026-01-01', '2027-01-01'));
        $this->assertFalse(NotifyFields::alertable('domain', 'expiry_date', '', '2027-01-01', 'create'));
        $this->assertFalse(NotifyFields::alertable('domain', 'notes', 'a', 'b'));
        $this->assertFalse(NotifyFields::alertable('hosting', 'expiry_date', 'a', 'b'));
        // A redirect alerts only on its way into a problem, and on its way back to working
        $this->assertTrue(NotifyFields::alertable('domain', 'redirect_state', 'warning', 'problem'));
        $this->assertTrue(NotifyFields::alertable('domain', 'redirect_state', '', 'problem'));
        $this->assertTrue(NotifyFields::alertable('domain', 'redirect_state', 'problem', 'ok'));
        $this->assertFalse(NotifyFields::alertable('domain', 'redirect_state', 'ok', 'warning'));
        $this->assertFalse(NotifyFields::alertable('domain', 'redirect_state', 'warning', 'ok'));
        $this->assertFalse(NotifyFields::alertable('domain', 'redirect_state', 'problem', ''));
        $this->assertSame('people', NotifyFields::groupFor('bulk'));
        $this->assertSame('', NotifyFields::groupFor('restore'));
        $this->assertSame(array('refresh', 'people'), NotifyFields::listOf('refresh,nope,people,refresh', array_keys(NotifyFields::SOURCE_GROUPS)));
    }

    public function testReminderOffsets()
    {
        $this->assertSame(array(1, 7, 30), Notify::offsets('30, 7,1,7'));
        $this->assertSame(array(0, 1, 2, 3, 4), Notify::offsets('0,1,2,3,4,5,181,x'));
        $offsets = Notify::offsets('30,7,1');
        $this->assertSame(30, Notify::applicableOffset($offsets, 30));
        $this->assertSame(7, Notify::applicableOffset($offsets, 5));
        $this->assertSame(1, Notify::applicableOffset($offsets, 0));
        $this->assertNull(Notify::applicableOffset($offsets, 31));
    }

    public function testEscapingForEachFormat()
    {
        $this->assertSame('a\\_b\\*c', NotifyMessage::escape('a_b*c', 'markdown'));
        $this->assertSame('example.com', NotifyMessage::escape('example.com', 'markdown'));
        $this->assertSame('VPS (London) \\[x\\]', NotifyMessage::escape('VPS (London) [x]', 'markdown'));
        // A URL in a name doesn't become a link: a zero-width space goes before its ://
        $this->assertSame("https\u{200B}://evil.example/x", NotifyMessage::escape('https://evil.example/x', 'slack'));
        $this->assertSame("http\u{200B}://evil.example", NotifyMessage::escape('http://evil.example', 'markdown'));
        $this->assertSame('&lt;b&gt; &amp;', NotifyMessage::escape('<b> &', 'slack'));
        $this->assertSame('&lt;b&gt;', NotifyMessage::escape('<b>', 'html'));
        $this->assertSame('<b>x</b>', NotifyMessage::escape('<b>x</b>', 'plain'));
    }

    // Low 5: a certificate whose Order Expiry Date set the date says the order expires
    public function testAnOrderDateSaysTheOrderExpires()
    {
        $item = array('type' => 'ssl', 'id' => 3, 'name' => 'shop.example.com', 'expiry_date' => '2027-02-01', 'days_left' => 7,
            'date_field' => 'order_expiry_date');
        $this->assertSame('The order for shop.example.com expires in 7 days (2027-02-01)', NotifyMessage::line('expiry.reminder', $item, 'plain', false));
        $item['date_field'] = 'expiry_date';
        $this->assertSame('shop.example.com expires in 7 days (2027-02-01)', NotifyMessage::line('expiry.reminder', $item, 'plain', false));
        // An SSL certificate's status reads as Change History names it (3 is Pending (Renewal))
        $this->assertSame('cert.example.com: Status changed from Active to Pending (Renewal)', NotifyMessage::line('ssl.changed',
            array('type' => 'ssl', 'name' => 'cert.example.com', 'field' => 'active', 'old' => '1', 'new' => '3'), 'plain', false));
        // An SSL certificate's reminder title says renewal, since the order's date can set it
        $this->assertSame('2 SSL certificates are due for renewal soon', NotifyMessage::title('expiry.reminder', 2, array('ssl')));
        // The list names expired-item alerts when they're the only reminders a channel sends
        $this->assertSame('Expired items', NotifyPage::sendsText(array('send_reminders' => 0, 'remind_expired' => 1, 'reminder_days' => '',
            'change_fields' => '', 'change_sources' => '', 'change_delivery' => 'immediate')));
        // Changes are only listed when a source is ticked too
        $this->assertSame('Nothing', NotifyPage::sendsText(array('send_reminders' => 0, 'remind_expired' => 0, 'reminder_days' => '',
            'change_fields' => 'domain:expiry_date', 'change_sources' => '', 'change_delivery' => 'immediate')));
        $this->assertSame('Changes as they happen', NotifyPage::sendsText(array('send_reminders' => 0, 'remind_expired' => 0, 'reminder_days' => '',
            'change_fields' => 'domain:expiry_date', 'change_sources' => 'refresh', 'change_delivery' => 'immediate')));
        // A mixed expired summary doesn't call every item expired
        $this->assertSame('2 items are past their expiry or renewal dates', NotifyMessage::title('expiry.expired', 2, array('domain', 'hosting')));
        $this->assertSame('shop.example.com: the redirect has a problem',
            NotifyMessage::line('domain.changed', array('type' => 'domain', 'name' => 'shop.example.com', 'field' => 'redirect_state', 'new' => 'problem'), 'plain', false));
    }

    public function testASummaryFitsWholeLinesAndCountsTheRest()
    {
        $items = array();
        for ($i = 1; $i <= 40; $i++) $items[] = array('type' => 'domain', 'id' => $i, 'name' => str_repeat('a', 60) . $i . '.com',
            'expiry_date' => '2027-01-05', 'days_left' => 3);
        $summary = NotifyMessage::summary('pushover', 'expiry.reminder', $items, 40, 'https://dm.example.com');
        $this->assertLessThanOrEqual(1000, mb_strlen($summary['body']));
        $this->assertGreaterThan(0, $summary['shown']);
        $this->assertStringContainsString('and ' . (40 - $summary['shown']) . ' more', $summary['body']);
        // A chat summary names at most 25, and an urgent one is marked
        $summary = NotifyMessage::summary('discord', 'expiry.reminder', $items, 40, 'https://dm.example.com');
        $this->assertLessThanOrEqual(NotifyMessage::SUMMARY_ITEMS, $summary['shown']);
        $this->assertLessThanOrEqual(1900, mb_strlen($summary['body']));
        $this->assertTrue($summary['urgent']);
        $this->assertStringStartsWith('⚠️', $summary['title']);
        $this->assertStringEndsWith('https://dm.example.com/reporting/renewal-calendar.php', $summary['body']);
    }

    public function testTheWebhookPayloadAndSignature()
    {
        $item = array('type' => 'ssl', 'id' => 3, 'name' => 'a &amp; b', 'expiry_date' => '2027-02-01', 'days_left' => 7);
        $body = NotifyMessage::webhookPayload('expiry.reminder', 'd-1', 1, 2, array($item), 'https://dm.example.com/', 1767225600);
        $payload = json_decode($body, true);
        $this->assertSame(1, $payload['version']);
        $this->assertSame('2026-01-01T00:00:00Z', $payload['sent_at']);
        $this->assertSame('https://dm.example.com', $payload['install_url']);
        $this->assertSame('a & b', $payload['items'][0]['name']);
        $this->assertSame('https://dm.example.com/ssl/edit.php?sslcid=3', $payload['items'][0]['url']);
        $this->assertSame('sha256=' . hash_hmac('sha256', '1700000000.' . $body, 'secret'), NotifyMessage::signature('secret', 1700000000, $body));
        // The custom header never overwrites DomainMOD's own
        $headers = NotifyWebhook::headers(array('header_name' => 'X-DomainMOD-Event'), array('header_value' => 'x', 'signing_secret' => 's'), 'test', 'd', '{}', 5);
        $this->assertSame('test', $headers['X-DomainMOD-Event']);
        $this->assertSame(NotifyMessage::signature('s', 5, '{}'), $headers['X-DomainMOD-Signature']);
    }

    public function testPastedUrlsAreTakenApart()
    {
        $parsed = NotifyServices::parseUrl('discord', 'https://discord.com/api/webhooks/123456789012345678/' . str_repeat('A', 68));
        $this->assertIsArray($parsed);
        $this->assertSame('123456789012345678', $parsed[0]['webhook_id']);
        $this->assertIsString(NotifyServices::parseUrl('discord', 'https://evil.example/api/webhooks/1/x'));
        $this->assertIsString(NotifyServices::parseUrl('teams', 'https://evil.example/workflows/1'));
        $this->assertIsString(NotifyServices::parseUrl('webhook', 'https://user:pass@example.com/hook'));
    }

    public function testASaveKeepsSavedSecretsAndRefusesPlainHttp()
    {
        $saved = array('type' => 'telegram', 'config' => array('chat_id' => '-1001'), 'secrets' => array('bot_token' => '12345:' . str_repeat('a', 35)), 'unreadable' => false);
        $values = NotifyServices::fromPost('telegram', array('n_telegram_chat_id' => '-1002', 'n_telegram_bot_token' => ''), $saved, false);
        $this->assertSame(array(), $values['errors']);
        $this->assertSame($saved['secrets']['bot_token'], $values['secrets']['bot_token']);
        $this->assertSame('-1002', $values['config']['chat_id']);
        // A personal channel's self-hosted server must be https
        $values = NotifyServices::fromPost('ntfy', array('n_ntfy_server' => 'http://ntfy.example.com', 'n_ntfy_topic' => 'alerts_abc'), null, false);
        $this->assertArrayHasKey('n_ntfy_server', $values['errors']);
        // A new server needs its credentials typed again
        $saved = array('type' => 'mattermost', 'config' => array('scheme' => 'https', 'host' => 'chat.example.com', 'port' => '443', 'path' => '',
            'channel_id' => str_repeat('a', 26)), 'secrets' => array('access_token' => str_repeat('t', 26)), 'unreadable' => false);
        $values = NotifyServices::fromPost('mattermost', array('n_mattermost_server' => 'https://other.example.com',
            'n_mattermost_channel_id' => str_repeat('a', 26)), $saved, false);
        $this->assertArrayHasKey('n_mattermost_access_token', $values['errors']);
        // and so does a new path on the same server
        $values = NotifyServices::fromPost('mattermost', array('n_mattermost_server' => 'https://chat.example.com/other',
            'n_mattermost_channel_id' => str_repeat('a', 26)), $saved, false);
        $this->assertArrayHasKey('n_mattermost_access_token', $values['errors']);
        $values = NotifyServices::fromPost('mattermost', array('n_mattermost_server' => 'https://chat.example.com',
            'n_mattermost_channel_id' => str_repeat('a', 26)), $saved, false);
        $this->assertSame(array(), $values['errors']);
    }

    public function testTheGuardedClientKeepsToItsDestination()
    {
        $this->server(array());
        $client = $this->client('api.telegram.org');
        try {
            $client->request('POST', 'https://evil.example/');
            $this->fail('A request to another host was sent');
        } catch (\Throwable $e) {
            $this->assertSame('not_allowed', $client->record['refusal']);
        }
        $client->request('POST', 'https://api.telegram.org/x', array('max_redirects' => 5, 'proxy' => 'http://p:1'))->getStatusCode();
        $options = $this->requests[0][2];
        $this->assertSame(0, $options['max_redirects']);
        $this->assertSame('', $options['proxy'] ?? '');
        $this->assertSame(PublicResolver::ADDRESS, $options['resolve']['api.telegram.org']);
        // A private address is never allowed for a personal channel
        PublicResolver::install(array('chat.lan.example' => array('192.168.1.5')));
        $this->assertSame(array(null, 'not_allowed'), NotifyHttp::clientFor('https', 'chat.lan.example', 443, OutboundGuard::PUBLIC));
    }

    public function testTelegramsRequestAndResults()
    {
        $token = '12345:' . str_repeat('a', 35);
        $this->server(array(new MockResponse('{"ok":true,"result":{"message_id":1}}', array('http_code' => 200))));
        $result = NotifyTransports::send('telegram', array('chat_id' => '-1001'), array('bot_token' => $token), self::summary('telegram'), $this->client('api.telegram.org'));
        $this->assertSame('ok', $result['result']);
        list($method, $url, $options) = $this->requests[0];
        $this->assertSame('POST', $method);
        $this->assertSame('https://api.telegram.org/bot' . $token . '/sendMessage', $url);
        $this->assertStringContainsString('"chat_id":"-1001"', $options['body']);
        $this->assertStringContainsString('"parse_mode":"HTML"', $options['body']);

        // A 429 is a rate limit with the service's wait, and a 401 a rejected token
        $this->requests = array();
        $this->server(array(new MockResponse('{"ok":false}', array('http_code' => 429, 'response_headers' => array('Retry-After: 120')))));
        $result = NotifyTransports::send('telegram', array('chat_id' => '-1001'), array('bot_token' => $token), self::summary('telegram'), $this->client('api.telegram.org'));
        $this->assertSame('rate_limited', $result['result']);
        $this->assertSame(120, $result['retry_after']);
        $this->server(array(new MockResponse('{"ok":false}', array('http_code' => 401))));
        $result = NotifyTransports::send('telegram', array('chat_id' => '-1001'), array('bot_token' => $token), self::summary('telegram'), $this->client('api.telegram.org'));
        $this->assertSame('http_401', $result['result']);
    }

    public function testEachBridgeSendsToItsOwnHost()
    {
        $cases = array(
            array('slack', 'slack.com', array('channel_id' => 'C0123456789'), array('bot_token' => 'xoxb-1-2-abc'), '{"ok":true,"channel":"C0123456789","ts":"1.2"}', '/api/chat.postMessage'),
            array('pushover', 'api.pushover.net', array(), array('user_key' => str_repeat('u', 30), 'app_token' => str_repeat('a', 30)), '{"status":1,"request":"abc"}', '/1/messages.json'),
            array('ntfy', 'ntfy.example.com', array('scheme' => 'https', 'host' => 'ntfy.example.com', 'port' => '443', 'topic' => 'alerts_x'), array('token' => 'tk_abc'), '{"id":"1"}', ''),
            array('zulip', 'z.example.com', array('scheme' => 'https', 'host' => 'z.example.com', 'port' => '443', 'bot_email' => 'b@z.example.com', 'channel' => 'ops', 'topic' => 'DomainMOD'), array('api_key' => 'k'), '{"result":"success","id":1}', '/api/v1/messages'),
        );
        foreach ($cases as $case) {
            list($type, $host, $config, $secrets, $answer, $path) = $case;
            $this->requests = array();
            NotifyGuardedClient::resetPacing();
            $this->server(array(new MockResponse($answer, array('http_code' => 200))));
            $result = NotifyTransports::send($type, $config, $secrets, self::summary($type), $this->client($host));
            $this->assertSame('ok', $result['result'], $type);
            $this->assertSame($host, parse_url($this->requests[0][1], PHP_URL_HOST), $type);
            if ($path !== '') $this->assertSame($path, parse_url($this->requests[0][1], PHP_URL_PATH), $type);
        }
        // ntfy's token is a bearer token
        $this->assertContains('Authorization: Bearer tk_abc', $this->ntfyHeaders());
    }

    private function ntfyHeaders()
    {
        $this->requests = array();
        NotifyGuardedClient::resetPacing();
        $this->server(array(new MockResponse('{"id":"1"}', array('http_code' => 200))));
        NotifyTransports::send('ntfy', array('scheme' => 'https', 'host' => 'ntfy.example.com', 'port' => '443', 'topic' => 'alerts_x'),
            array('token' => 'tk_abc'), self::summary('ntfy'), $this->client('ntfy.example.com'));
        return $this->requests[0][2]['normalized_headers']['authorization'] ?? array();
    }

    public function testTheWebhookSendsASignedPost()
    {
        $this->server(array(new MockResponse('', array('http_code' => 204))));
        $secrets = array('url' => 'https://hooks.example.com/in?k=1', 'signing_secret' => 'shh');
        $result = NotifyWebhook::send(array(), $secrets, 'test', 'd-1', '{"a":1}', $this->client('hooks.example.com'));
        $this->assertSame('ok', $result['result']);
        list($method, $url, $options) = $this->requests[0];
        $this->assertSame('POST', $method);
        $this->assertSame('https://hooks.example.com/in?k=1', $url);
        $this->assertSame('{"a":1}', $options['body']);
        $timestamp = substr($options['normalized_headers']['x-domainmod-timestamp'][0], strlen('X-DomainMOD-Timestamp: '));
        $this->assertSame(array('X-DomainMOD-Signature: ' . NotifyMessage::signature('shh', $timestamp, '{"a":1}')), $options['normalized_headers']['x-domainmod-signature']);
        // A redirect is never followed
        $this->server(array(new MockResponse('', array('http_code' => 302, 'response_headers' => array('Location: https://elsewhere.example/')))));
        NotifyGuardedClient::resetPacing();
        $result = NotifyWebhook::send(array(), $secrets, 'test', 'd-2', '{}', $this->client('hooks.example.com'));
        $this->assertSame('redirect', $result['result']);
    }

    public function testResultsThatDontCountAgainstAChannel()
    {
        foreach (array('ok', 'rate_limited', 'server_problem', 'unreadable', 'interrupted') as $result) {
            $this->assertFalse(NotifyHttp::countsAsFailure($result), $result);
        }
        $this->assertTrue(NotifyHttp::countsAsFailure('http_401'));
        $this->assertTrue(NotifyHttp::isTemporary('http_5xx'));
        $this->assertFalse(NotifyHttp::isTemporary('http_401'));
        $this->assertSame(600, NotifyTransports::retryAfter(array()));
        $this->assertSame(3600, NotifyTransports::retryAfter(array('retry-after' => array('99999'))));
    }

    // A Notify whose database steps are stand-ins, recording the order of the run's steps (low 3 of the build)
    private static function turnTaker($count, $eligible = true)
    {
        return new class (new \PDO('sqlite::memory:'), $count, $eligible) extends Notify {
            public $order = array();
            public $count;
            private $eligible;
            public function __construct(\PDO $pdo, $count, $eligible) { parent::__construct($pdo); $this->count = $count; $this->eligible = $eligible; }
            public function fullUrl() { return ''; }
            public function recover() { $this->order[] = 'recover'; }
            public function purgeOldRevisions() { }
            public function resumeWork() { }
            protected function sendEligible() { return $this->eligible; }
            protected function countRun() { return ++$this->count; }
            public function sendStep() { $this->order[] = 'send'; }
            protected function background($first) { $this->order[] = $first ? 'background' : 'background after'; }
            public function housekeeping() { $this->order[] = 'housekeeping'; }
            protected function waitingCount() { return 0; }
        };
    }

    // With 18 seconds and a delivery that can be sent, an even counted run sends before any background batch, an odd
    // one queues first, and a run too short to send (8 seconds) isn't counted, so it never shifts the turns
    public function testShortRunsTakeTurns()
    {
        $run = self::turnTaker(1);
        $run->run(18);
        $this->assertSame(2, $run->count);
        $this->assertSame(array('recover', 'send', 'background after', 'housekeeping'), $run->order);

        $run = self::turnTaker(2);
        $run->run(18);
        $this->assertSame(3, $run->count);
        $this->assertSame('background', $run->order[1]);
        $this->assertSame('send', $run->order[2]);

        $run = self::turnTaker(1);
        $run->run(8);
        $this->assertSame(1, $run->count);

        // A full-length run, or one with nothing to send, isn't counted either
        $run = self::turnTaker(1);
        $run->run(60);
        $this->assertSame(1, $run->count);
        $run = self::turnTaker(1, false);
        $run->run(18);
        $this->assertSame(1, $run->count);
    }

    // Both channel lists use the dense list style, started like their neighbours' (sorted by name), with the state's
    // warning and Send Test's answer wrapping within their columns (each page's own stylesheet, loaded by its slug)
    public function testTheChannelListsUseTheDenseStyle()
    {
        $root = dirname(__DIR__, 2);
        $list = file_get_contents($root . '/_includes/notifications/channel-list.inc.php');
        $this->assertStringContainsString('<div class="domainmod-list-scroll" tabindex="0" role="region" aria-label=', $list);
        $this->assertStringContainsString('<table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">', $list);
        $this->assertStringContainsString('<div class="domainmod-notify-state">', $list);
        $this->assertStringContainsString('class="domainmod-notify-result" aria-live="polite"', $list);
        $loader = file_get_contents($root . '/css/detect-and-include-datatables-css.inc.php');
        foreach (array('admin-notifications-main', 'settings-notifications-main') as $slug) {
            $settings = file_get_contents($root . '/_includes/settings/' . $slug . '.inc.php');
            $this->assertStringContainsString("\$datatable_class = 'table domainmod-dense-table domainmod-table-start';", $settings, $slug);
            $this->assertStringContainsString('"order": [[ 0, "asc" ]]', $settings, $slug);
            $this->assertStringContainsString('r<"domainmod-list-scroll"t>', $settings, $slug);
            $this->assertStringNotContainsString('responsive', $settings, $slug);
            $this->assertStringContainsString("case '" . $slug . "':", $loader, $slug);
            $css = file_get_contents($root . '/css/datatables/' . $slug . '.css');
            $this->assertMatchesRegularExpression('/#' . $slug . ' :is\(\.domainmod-notify-state, \.domainmod-notify-result\) \{[^}]*white-space: normal;/', $css, $slug);
        }
    }

    // A later request of one attempt asks the mark again, and a destination changed since the first gets nothing more
    public function testALaterRequestRechecksTheMark()
    {
        $this->requests = array();
        NotifyGuardedClient::resetPacing();
        $this->server(array());
        $calls = array();
        $mark = function ($again = false) use (&$calls) {
            $calls[] = $again;
            return !$again;
        };
        list($client) = NotifyHttp::clientFor('https', 'matrix.example.com', 443, OutboundGuard::PUBLIC, microtime(true) + 30, $mark);
        $client->request('GET', 'https://matrix.example.com/_matrix/client/v3/directory/room/x')->getStatusCode();
        NotifyGuardedClient::resetPacing();
        try {
            $client->request('PUT', 'https://matrix.example.com/_matrix/client/v3/rooms/x/send')->getStatusCode();
        } catch (\Throwable $e) {
        }
        $this->assertSame(array(false, true), $calls);
        $this->assertCount(1, $this->requests);
        // The message was never sent, so it counts as unsent, not as a failure
        $this->assertSame('unsent', $client->record['refusal']);
    }

    // The time left is read again after the mark, which can wait for a lock, so a slow mark can't start a late request
    public function testTheTimeLeftIsReadAgainAfterTheMark()
    {
        $this->requests = array();
        NotifyGuardedClient::resetPacing();
        $this->server(array());
        $mark = function ($again = false) {
            usleep(700000);
            return true;
        };
        list($client) = NotifyHttp::clientFor('https', 'matrix.example.com', 443, OutboundGuard::PUBLIC, microtime(true) + 30, $mark);
        // Just enough time left to start, until the mark has waited
        $deadline = new \ReflectionProperty(NotifyGuardedClient::class, 'deadline');
        $deadline->setValue($client, microtime(true) + NotifyGuardedClient::MIN_TIME + 0.4);
        try {
            $client->request('GET', 'https://matrix.example.com/_matrix/client/v3/directory/room/x')->getStatusCode();
        } catch (\Throwable $e) {
        }
        // Nothing was sent, so its claim is given back rather than counted as a failed attempt
        $this->assertSame('unsent', $client->record['refusal']);
        $this->assertCount(0, $this->requests);
    }

    public function testTheTaskAndItsSchedulerRow()
    {
        if (!defined('SOFTWARE_TITLE')) define('SOFTWARE_TITLE', 'DomainMOD');
        $this->assertSame(Notify::TASK_DESCRIPTION, (new NotificationsTask())->description());
        $this->assertSame(array('NotificationsTask', 140), ScheduledTasks::TASKS['notifications']);
        // (only For Sale publishing's task, from the same release, sorts after it)
        $this->assertSame(145, max(array_column(ScheduledTasks::TASKS, 1)));
        $installer = self::source('install/go.php');
        $this->assertStringContainsString("'notifications', '140', '0', '1'", $installer);
        $this->assertStringContainsString('DomainMOD\\Notify::tableSql()', $installer);
    }

    public function testBackupsAndCredentialsKnowTheTables()
    {
        foreach (Notify::TABLES as $table) $this->assertContains($table, ChangeHistory::RUNTIME_TABLES);
        $this->assertSame(array('secrets'), SecretBox::COLUMNS['notification_channels']);
        $this->assertStringContainsString('`notified_time`', ChangeHistory::tableSql()['change_history']);
        foreach (Notify::SETTINGS_COLUMNS as $column) $this->assertContains($column, ChangeHistory::NEVER['setting']);
        $this->assertSame(count(Notify::TABLES), count(Notify::tableSql()));
    }

    public function testARequiredSecretHasNoRemoveBox()
    {
        $form = new Form();
        $html = $form->showSavedPassword('n_telegram_bot_token', 'Bot token', true, '500', false, '', false, false);
        $this->assertStringNotContainsString('_remove', $html);
        $this->assertStringContainsString('Leave this empty to keep the saved value.', $html);
        $html = $form->showSavedPassword('n_x', 'X', true, '500', false, '', false, true, false);
        $this->assertStringContainsString('_remove', $html);
        $this->assertStringNotContainsString('Leave this empty', $html);
    }

    public function testThePagesPostedChoices()
    {
        $post = array('new_name' => 'Team', 'new_send_reminders' => '1', 'new_reminder_days' => '1, 30,7', 'new_remind_expired' => '1',
            'new_field_domain_expiry_date' => '1', 'new_source_people' => '1', 'new_change_delivery' => 'daily');
        list($choices, $errors) = NotifyPage::postedChoices($post, 'settings', new \PDO('sqlite::memory:'));
        $this->assertSame(array(), $errors);
        $this->assertSame('30,7,1', $choices['reminder_days']);
        // The edit page shows a stored channel's days in the same order, largest first
        $this->assertSame('30,7,1', NotifyPage::choicesOf(array('name' => 'Team', 'send_reminders' => 1, 'reminder_days' => '1,7,30',
            'remind_expired' => 1, 'change_types' => '', 'change_fields' => '', 'change_sources' => '', 'expiry_earlier_only' => 0,
            'change_delivery' => 'immediate', 'allow_private' => 0, 'language' => '', 'timezone' => ''))['reminder_days']);
        $this->assertSame(array('domain:expiry_date'), $choices['change_fields']);
        $this->assertSame(array('people'), $choices['change_sources']);
        $this->assertSame('daily', $choices['change_delivery']);
        $this->assertSame(0, $choices['allow_private']);
        list(, $errors) = NotifyPage::postedChoices(array('new_name' => '', 'new_send_reminders' => '1', 'new_reminder_days' => '1,2,3,4,5,6'), 'settings', new \PDO('sqlite::memory:'));
        $this->assertArrayHasKey('new_name', $errors);
        $this->assertArrayHasKey('new_reminder_days', $errors);
        // Email to me is only for the personal page, and only once
        $this->assertNotContains('email', NotifyPage::types('admin'));
        $this->assertNotContains('email', NotifyPage::types('settings', array(array('id' => 4, 'type' => 'email'))));
        $this->assertContains('email', NotifyPage::types('settings', array(array('id' => 4, 'type' => 'email')), 4));
    }

    // The edit form's mark changes with anything the form shows and saves, and only with that
    public function testTheEditMarkFollowsWhatTheFormShows()
    {
        $channel = array('type' => 'slack', 'config' => '{"channel":"C1"}', 'secrets' => 'sealed-1', 'name' => 'Ops',
            'send_reminders' => '1', 'failures' => '0');
        $mark = NotifyPage::readMark($channel);
        $this->assertSame($mark, NotifyPage::readMark(array('failures' => '3') + $channel));
        $this->assertNotSame($mark, NotifyPage::readMark(array('name' => 'Renamed') + $channel));
        $this->assertNotSame($mark, NotifyPage::readMark(array('send_reminders' => '0') + $channel));
        $this->assertNotSame($mark, NotifyPage::readMark(array('secrets' => 'sealed-2') + $channel));
        $this->assertNotSame($mark, NotifyPage::readMark(array('config' => '{"channel":"C2"}') + $channel));
        $this->assertNotSame($mark, NotifyPage::readMark(array('type' => 'discord') + $channel));
    }

    // Every wait for an SMTP reply gets only what's left of the send's deadline, and none is read past it
    public function testSmtpRepliesShareOneDeadline()
    {
        $connection = new class extends SmtpDeadline {
            public function lines()
            {
                return $this->get_lines();
            }
        };
        $connection->Timelimit = 300;
        $connection->deadline = microtime(true) + 5;
        $connection->lines();
        $this->assertLessThanOrEqual(5, $connection->Timelimit);
        $this->assertGreaterThanOrEqual(4, $connection->Timelimit);
        $this->assertSame($connection->Timelimit, $connection->Timeout);
        // Past the deadline, nothing is read or written
        $connection->deadline = microtime(true) - 3;
        $this->assertSame('', $connection->lines());
        $this->assertFalse($connection->client_send("x\r\n"));
    }

    // The form shows a name and typed values once escaped, and marks a required credential that has to be typed
    public function testTheFormEscapesOnceAndMarksRequiredCredentials()
    {
        $form = new Form();
        $html = $form->showInputText('new_name', 'Name', '', 'R&D Alerts', '100', '', '1', '', '');
        $this->assertStringContainsString('value="R&amp;D Alerts"', $html);
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/NotifyPage.php');
        $this->assertStringNotContainsString("\$esc(\$choices['name'])", $source);
        $this->assertStringNotContainsString("\$esc(is_string(\$value)", $source);
        $required = $form->showSavedPassword('n_telegram_bot_token', 'Bot Token', false, '500', false, '', false, false, true, '1');
        $this->assertStringContainsString('*', strip_tags(explode('</label>', $required)[0]));
        $kept = $form->showSavedPassword('n_telegram_bot_token', 'Bot Token', true, '500', false, '', false, false, true, '');
        $this->assertStringNotContainsString('*', strip_tags(explode('</label>', $kept)[0]));
    }

    // A name with line breaks stays on one line in a message
    public function testANameCantAddLinesToAMessage()
    {
        $this->assertSame('example.com Renew now', NotifyMessage::plainName("example.com\r\nRenew now\u{2028}"));
        $line = NotifyMessage::line('domain.expiring', array('type' => 'domain', 'name' => "a.com\nFake warning", 'expiry_date' => '2027-01-01'), 'text', false);
        $this->assertStringNotContainsString("\n", $line);
    }

    // The pause emails go after any attempt that worked, a retry included, and never after a failed one
    public function testPauseEmailsFollowARetryThatWorked()
    {
        $email = new class {
            public $calls = 0;
            public function sendPauseNotices()
            {
                $this->calls++;
                return 0;
            }
        };
        $task = new class($email) extends ExpirationEmailTask {
            private $stub;
            public function __construct($stub)
            {
                $this->stub = $stub;
            }
            protected function email()
            {
                return $this->stub;
            }
        };
        $task->afterScheduledRun(TaskResult::success(), new TaskContext(false, null, null, 0, '2026-12-08 04:00:00', true));
        $task->afterScheduledRun(TaskResult::nothing(), new TaskContext(false, null));
        $this->assertSame(2, $email->calls);
        $task->afterScheduledRun(TaskResult::failed('no'), new TaskContext(false, null, null, 0, '2026-12-08 04:00:00', true));
        $this->assertSame(2, $email->calls);
    }

    // A queued reminder is checked against the item as it is now, and the message uses the item's current name and the
    // field that sets its date now
    public function testAReminderIsCheckedAgainstTheItemAsItIsNow()
    {
        $notify = new class (new \PDO('sqlite::memory:')) extends Notify {
            public $item = array();
            public function scanRows($type, $after, $limit, array $ids = array())
            {
                return array($this->item);
            }
        };
        $channel = array('send_reminders' => 1, 'remind_expired' => 1, 'reminder_days' => '30,7,1');
        $row = array('id' => 9, 'event' => 'expiry.reminder', 'item_type' => 'ssl', 'item_id' => 4, 'item_name' => 'old.example.com',
            'item_insert_time' => '2026-01-01 00:00:00', 'expiry_date' => '2026-12-14', 'field' => 'order_expiry_date', 'offset_days' => 7,
            'old_value' => '', 'new_value' => '', 'source' => '', 'via' => '', 'event_time' => '2026-12-07 00:00:00', 'days_left' => 7);
        $notify->item = array('id' => 4, 'name' => 'new.example.com', 'insert_time' => '2026-01-01 00:00:00', 'date' => '2026-12-14',
            'date_field' => 'order_expiry_date', 'active' => 1, 'autorenew' => 0);
        list($valid, $drop) = $notify->checkRows($channel, array($row), '2026-12-07', '2026-12-07', false);
        $this->assertCount(1, $valid);
        $this->assertSame('new.example.com', $valid[0]['item_name']);
        $this->assertSame('order_expiry_date', Notify::messageItems($valid)[0]['date_field']);
        // The certificate's own expiry now sets the same date: the reminder still goes, naming the certificate's expiry
        $notify->item['date_field'] = 'expiry_date';
        list($valid, $drop) = $notify->checkRows($channel, array($row), '2026-12-07', '2026-12-07', false);
        $this->assertCount(1, $valid);
        $this->assertSame('expiry_date', Notify::messageItems($valid)[0]['date_field']);
        // An expired alert goes only once the date has passed in the channel's zone today: if not (a time zone change
        // since it was queued), it's dropped, and its key is freed unless it was attempted
        $expired = array('event' => 'expiry.expired', 'item_type' => 'domain', 'field' => 'expiry_date', 'expiry_date' => '2026-12-07', 'offset_days' => 0) + $row;
        $notify->item = array('date' => '2026-12-07', 'date_field' => 'expiry_date') + $notify->item;
        list($valid, $drop, $release) = $notify->checkRows($channel, array($expired), '2026-12-07', '2026-12-07', false);
        $this->assertSame(array(array(), array(9), array(9)), array($valid, $drop, $release));
        list(, , $release) = $notify->checkRows($channel, array($expired), '2026-12-07', '2026-12-07', true);
        $this->assertSame(array(), $release);
        list($valid) = $notify->checkRows($channel, array($expired), '2026-12-08', '2026-12-08', false);
        $this->assertSame(-1, $valid[0]['days_left']);
        $notify->item = array('date' => '2026-12-14', 'date_field' => 'expiry_date') + $notify->item;
        // A reminder that's too early for its offset today (a time zone change) frees its key unless attempted
        list($valid, $drop, $release) = $notify->checkRows($channel, array($row), '2026-12-06', '2026-12-06', false);
        $this->assertSame(array(array(), array(9), array(9)), array($valid, $drop, $release));
        list(, , $release) = $notify->checkRows($channel, array($row), '2026-12-06', '2026-12-06', true);
        $this->assertSame(array(), $release);
        // A different date drops it
        $notify->item['date'] = '2026-12-20';
        list($valid, $drop) = $notify->checkRows($channel, array($row), '2026-12-07', '2026-12-07', false);
        $this->assertSame(array(), $valid);
        $this->assertSame(array(9), $drop);
    }

    // Any change to a signed webhook's URL, even only its path, needs its secrets typed again
    public function testAWebhookUrlChangeNeedsItsSecretsAgain()
    {
        $saved = array('type' => 'webhook', 'config' => array(), 'unreadable' => false,
            'secrets' => array('url' => 'https://hooks.example.com/team-a', 'signing_secret' => 'sign-a', 'header_name' => 'Authorization', 'header_value' => 'Bearer a'));
        $values = NotifyServices::fromPost('webhook', array('n_webhook_url' => 'https://hooks.example.com/team-b', 'n_webhook_header_name' => 'Authorization'), $saved, false);
        $this->assertArrayHasKey('n_webhook_header_value', $values['errors']);
        $values = NotifyServices::fromPost('webhook', array('n_webhook_url' => '', 'n_webhook_header_name' => 'Authorization'), $saved, false);
        $this->assertSame(array(), $values['errors']);
        $this->assertSame('Bearer a', $values['secrets']['header_value']);
    }

    // Both edit pages save with the mark the form was posted with, and a redrawn form keeps it
    public function testTheEditPagesKeepThePostedMark()
    {
        foreach (array('settings', 'admin') as $page) {
            $source = file_get_contents(DIR_ROOT . '/' . $page . '/notifications/edit.php');
            $this->assertMatchesRegularExpression('/NotifyPage::save\\([^;]*\\$_POST\\[\'new_read\'\\]/s', $source, $page);
            $this->assertStringContainsString("\$read_mark = is_string(\$_POST['new_read'] ?? null) ? \$_POST['new_read'] : '';", $source, $page);
            $this->assertStringContainsString("echo \$form->showInputHidden('new_read', \$read_mark);", $source, $page);
            $this->assertStringContainsString("if (\$result === 'changed') {", $source, $page);
        }
    }

    // With 13 seconds left (enough for HTTP, not for email), the HTTP send goes and the email waits for a later run,
    // and an email-only queue counts as out of time, not as nothing to do
    public function testShortRunsSendHttpAndLeaveEmail()
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE notification_channels (id INTEGER, revision INTEGER, active TEXT, wait_until TEXT, user_id INTEGER, kind TEXT)");
        $pdo->exec("CREATE TABLE notification_deliveries (id INTEGER, channel_id INTEGER, revision INTEGER, status TEXT, next_attempt TEXT)");
        $pdo->exec("CREATE TABLE users (id INTEGER, active TEXT)");
        $pdo->exec("INSERT INTO users VALUES (1, '1')");
        $pdo->exec("INSERT INTO notification_channels VALUES (1, 1, '1', '1970-01-01 00:00:00', 1, 'email'), (2, 1, '1', '1970-01-01 00:00:00', 1, 'http')");
        $pdo->exec("INSERT INTO notification_deliveries VALUES (10, 1, 1, 'pending', '2000-01-01 00:00:00'), (11, 1, 1, 'pending', '2000-01-01 00:00:01'), (20, 2, 1, 'pending', '2000-01-01 00:00:02')");
        $run = function () use ($pdo) {
            return new class ($pdo) extends Notify {
                public $sent = array();
                public function left()
                {
                    return 13;
                }
                public function attempt($delivery_row_id)
                {
                    $this->sent[] = $delivery_row_id;
                    $this->pdo->exec("UPDATE notification_deliveries SET status = 'sent' WHERE id = " . (int) $delivery_row_id);
                }
            };
        };
        $counts = new \ReflectionProperty(Notify::class, 'counts');
        $notify = $run();
        $notify->sendStep();
        $this->assertSame(array(20), $notify->sent);
        $this->assertTrue($counts->getValue($notify)['out_of_time']);
        $notify = $run();
        $notify->sendStep();
        $this->assertSame(array(), $notify->sent);
        $this->assertTrue($counts->getValue($notify)['out_of_time']);
        $this->assertFalse($counts->getValue($notify)['work']);
    }

    // A notification's send gives PHPMailer the deadline connection, and an ordinary send keeps PHPMailer's own
    public function testANotificationSendUsesTheDeadlineConnection()
    {
        $new_mailer = function () {
            return new class extends \PHPMailer\PHPMailer\PHPMailer {
                public $connection = null;
                public function isSMTP()
                {
                    $this->connection = $this->getSMTPInstance();
                    throw new \RuntimeException('stop');
                }
            };
        };
        $mailer = $new_mailer();
        $smtp = new class extends Smtp {
            public $mailer;
            public function __construct()
            {
            }
            public function getMailer()
            {
                return $this->mailer;
            }
        };
        $smtp->mailer = $mailer;
        try {
            $smtp->send('Test', 'a@example.com', 'b@example.com', 's', 'h', 't', 10);
        } catch (\RuntimeException $e) {
        }
        $this->assertInstanceOf(SmtpDeadline::class, $mailer->connection);
        $this->assertEqualsWithDelta(microtime(true) + 10, $mailer->connection->deadline, 2);
        $smtp->mailer = $new_mailer();
        try {
            $smtp->send('Test', 'a@example.com', 'b@example.com', 's', 'h', 't');
        } catch (\RuntimeException $e) {
        }
        $this->assertNotInstanceOf(SmtpDeadline::class, $smtp->mailer->connection);
    }

    // A name can't mention anyone in the chat services that format messages (Mattermost, Discord, Slack, and the rest)
    public function testANameCantMentionAnyone()
    {
        $this->assertSame("VPS @\u{200B}channel", NotifyMessage::escape('VPS @channel', 'markdown'));
        $this->assertSame("VPS @\u{200B}here", NotifyMessage::escape('VPS @here', 'slack'));
        $this->assertSame('VPS @channel', NotifyMessage::escape('VPS @channel', 'plain'));
        $this->assertSame("VPS @\u{200B}aliceops &amp;", NotifyMessage::escape('VPS @aliceops &', 'html'));
        // Matrix says the message mentions no one, so its body can't notify the room
        $bodies = array();
        $client = new MockHttpClient(function ($method, $url, $options) use (&$bodies) {
            $bodies[] = $options['body'] ?? '';
            return new MockResponse('{"event_id":"$e"}');
        });
        list($transport, $message) = NotifyTransports::build('matrix', array('scheme' => 'https', 'host' => 'matrix.example.com', 'port' => 443,
            'room' => '!room:example.com'), array('access_token' => 't'), array('title' => 'T', 'body' => 'VPS @room', 'url' => '', 'format' => 'plain'), $client);
        $transport->send($message);
        $sent = json_decode((string) end($bodies), true);
        $this->assertSame(array(), $sent['m.mentions']);
        $this->assertSame('{}', json_encode((object) array()));
        $this->assertStringContainsString('"m.mentions":{}', (string) end($bodies));
    }

    // The private network box applies only to a self-hosted type on a system channel: a fixed host always uses PUBLIC
    public function testTheFixedHostsAlwaysUseThePublicRule()
    {
        $this->assertSame(OutboundGuard::ADMIN_NOTIFY, NotifyHttp::rule(0, 1, 'mattermost'));
        $this->assertSame(OutboundGuard::PUBLIC, NotifyHttp::rule(0, 1, 'slack'));
        $this->assertSame(OutboundGuard::PUBLIC, NotifyHttp::rule(7, 1, 'mattermost'));
        $this->assertSame(NotifyServices::destinationKey('slack', array(), array('token' => 'x'), 1),
            NotifyServices::destinationKey('slack', array(), array('token' => 'x'), 0));
        $this->assertNotSame(NotifyServices::destinationKey('ntfy', array(), array(), 1), NotifyServices::destinationKey('ntfy', array(), array(), 0));
    }

    // A daily summary that stops at its cap of groups isn't marked done until a pass groups the rest
    public function testADailySummaryStoppedAtItsCapIsntMarkedDone()
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE notification_channels (id INTEGER, user_id INTEGER, active INTEGER, change_delivery TEXT, last_summary_date TEXT, last_finished_scan_id INTEGER)");
        $pdo->exec("INSERT INTO notification_channels VALUES (1, 0, 1, 'daily', '2026-12-06', 0)");
        $notify = new class ($pdo) extends Notify {
            public $left_to_group = 0;
            public function placeOf(array $channel)
            {
                return array('UTC', 'en_US.UTF-8');
            }
            // SQLite has no FOR UPDATE
            public function channel($id, $lock = false)
            {
                return parent::channel($id, false);
            }
            protected function fanOutWaiting($before)
            {
                return false;
            }
            protected function startGroup($channel_id, $event, $scan_id, array $place = array())
            {
                if ($event !== 'domain.changed' || $this->left_to_group === 0) return false;
                $this->left_to_group--;
                return true;
            }
        };
        Notify::$test_now = gmmktime(10, 0, 0, 12, 7, 2026);
        try {
            $notify->left_to_group = Notify::DAILY_GROUPS + 2;
            $notify->buildGroups(1);
            $this->assertSame('2026-12-06', $pdo->query("SELECT last_summary_date FROM notification_channels")->fetchColumn());
            $notify->buildGroups(1);
            $this->assertSame(0, $notify->left_to_group);
            $this->assertSame('2026-12-07', $pdo->query("SELECT last_summary_date FROM notification_channels")->fetchColumn());
        } finally {
            Notify::$test_now = null;
        }
    }

    // An attempt more than a day after the one before it ends the rate-limit period whatever its answer, and one less
    // than a day after it keeps the period
    public function testALongGapEndsTheRateLimitPeriod()
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE notification_channels (id INTEGER, rate_limited_since TEXT)");
        $pdo->exec("INSERT INTO notification_channels VALUES (1, '2026-11-30 10:00:00'), (2, '2026-11-30 10:00:00')");
        $notify = new class ($pdo) extends Notify {
        };
        $reset = new \ReflectionMethod(Notify::class, 'gapReset');
        $long = $reset->invoke($notify, array('id' => 1, 'rate_limited_since' => '2026-11-30 10:00:00',
            'previous_attempt_time' => '2026-11-30 10:00:00', 'last_attempt_time' => '2026-12-07 10:00:00'));
        $short = $reset->invoke($notify, array('id' => 2, 'rate_limited_since' => '2026-11-30 10:00:00',
            'previous_attempt_time' => '2026-12-06 23:00:00', 'last_attempt_time' => '2026-12-07 10:00:00'));
        $this->assertSame(Notify::UNSET_TIME, $long['rate_limited_since']);
        $this->assertSame('2026-11-30 10:00:00', $short['rate_limited_since']);
        $this->assertSame(array(Notify::UNSET_TIME, '2026-11-30 10:00:00'),
            $pdo->query("SELECT rate_limited_since FROM notification_channels ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
    }

} //@formatter:on
