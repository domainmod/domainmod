<?php
/**
 * /tests/Unit/CalendarFeedTest.php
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
namespace DomainMOD\Tests\Unit;

use DomainMOD\CalendarFeed;
use DomainMOD\ChangeHistory;
use DomainMOD\Currency;
use DomainMOD\Hosting;
use DomainMOD\Ical;
use DomainMOD\RestoreRecovery;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The private calendar feed (see DomainMOD\CalendarFeed, calendar.php, and settings/calendar-feed/): its tokens, range,
 * choices, events, HTTP helpers, the database reads that guard a fetch, the restore's clean-up, and the source checks
 * that keep its pages in line (the order of calendar.php's checks, actions only from a POST, and the Change History's
 * placements).
 */
class CalendarFeedTest extends TestCase
{
    protected static function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    // A context for the event builders, with a formatter that needs no database
    protected static function context(array $values = array())
    {
        return CalendarFeed::context(array_merge(array('today' => '2026-12-05', 'hosting_today' => '2026-12-05',
            'range' => CalendarFeed::range('2026-12-05'), 'hosting_range' => CalendarFeed::range('2026-12-05'),
            'currency' => array('$', '0', '0'), 'uid' => array('1a2b3c4d5e6f7a8b', 'dm.example.com'),
            'base' => 'https://dm.example.com', 'formatter' => new class extends Currency {
                public function __construct() {}
            }), $values));
    }

    protected static function domain(array $values = array())
    {
        return (object) array_merge(array('id' => 123, 'domain' => 'example.com', 'expiry_date' => '2027-03-01', 'autorenew' => 1,
            'registrar_name' => 'Porkbun', 'username' => 'greg', 'owner_name' => 'Tom &amp; Jerry', 'has_fee' => 1, 'has_rate' => 1,
            'converted_cost' => '12.5'), $values);
    }

    public function testTokens()
    {
        $token = CalendarFeed::newToken();
        $this->assertTrue(CalendarFeed::isToken($token));
        $this->assertSame(43, strlen($token));
        $this->assertNotSame($token, CalendarFeed::newToken());
        $this->assertSame(hash('sha256', $token), CalendarFeed::tokenHash($token));
        $this->assertSame(64, strlen(CalendarFeed::tokenHash($token)));
        foreach (array(substr($token, 0, 42), $token . 'a', str_repeat('+', 43), str_repeat('a', 42) . '=', null, 12, array($token)) as $value) {
            $this->assertFalse(CalendarFeed::isToken($value), var_export($value, true));
        }
        $this->assertSame('https://dm.example.com/sub/calendar.php?feed=' . $token, CalendarFeed::feedUrl('https://dm.example.com/sub/', $token));
    }

    public function testTheRangeAndTheOwnersToday()
    {
        $this->assertSame(array('2026-09-06', '2028-12-05'), CalendarFeed::range('2026-12-05'));
        $this->assertTrue(CalendarFeed::inRange('2026-09-06', CalendarFeed::range('2026-12-05')));
        $this->assertTrue(CalendarFeed::inRange('2028-12-05', CalendarFeed::range('2026-12-05')));
        $this->assertFalse(CalendarFeed::inRange('2026-09-05', CalendarFeed::range('2026-12-05')));
        $this->assertFalse(CalendarFeed::inRange('2028-12-06', CalendarFeed::range('2026-12-05')));
        // 2026-12-05 03:00 UTC is still the 4th in Vancouver and already the 5th in Tokyo
        $now = gmmktime(3, 0, 0, 12, 5, 2026);
        $this->assertSame('2026-12-04', CalendarFeed::todayIn('America/Vancouver', $now));
        $this->assertSame('2026-12-05', CalendarFeed::todayIn('Asia/Tokyo', $now));
        $this->assertSame('2026-12-05', CalendarFeed::todayIn('Not/AZone', $now));
    }

    // A wider choice makes a new address: any segment change, a type or costs turned on. Narrowing keeps it.
    public function testWhatCountsAsWider()
    {
        $feed = array('include_domains' => 1, 'include_hosting' => 0, 'include_ssl' => 1, 'segment_id' => 4, 'include_costs' => 0);
        $this->assertFalse(CalendarFeed::isWider($feed, $feed));
        $this->assertFalse(CalendarFeed::isWider($feed, array('include_ssl' => 0) + $feed));
        $this->assertTrue(CalendarFeed::isWider($feed, array('include_hosting' => 1) + $feed));
        $this->assertTrue(CalendarFeed::isWider($feed, array('include_costs' => 1) + $feed));
        $this->assertTrue(CalendarFeed::isWider($feed, array('segment_id' => 0) + $feed));
        $this->assertTrue(CalendarFeed::isWider($feed, array('segment_id' => 5) + $feed));
        $this->assertTrue(CalendarFeed::isWider(array('segment_id' => 0) + $feed, $feed));
    }

    public function testPostedChoices()
    {
        $post = array('new_include_domains' => '1', 'new_include_ssl' => '1', 'new_include_hosting' => '1', 'new_segment_id' => '7',
            'new_include_costs' => 'yes');
        $this->assertSame(array('include_domains' => 1, 'include_hosting' => 1, 'include_ssl' => 1, 'include_costs' => 0, 'segment_id' => 7),
            CalendarFeed::postedChoices($post, true));
        // Without the hosting choice on the form, the stored value is kept
        $this->assertSame(0, CalendarFeed::postedChoices($post, false, array('include_hosting' => 0))['include_hosting']);
        // A segment that isn't a whole number is refused (-1), and an array never counts as ticked
        foreach (array('x', '-1', '1.5', '', '12345678901', array('3')) as $segment) {
            $this->assertSame(-1, CalendarFeed::postedChoices(array('new_segment_id' => $segment), true)['segment_id']);
        }
        $this->assertSame(0, CalendarFeed::postedChoices(array('new_include_domains' => array('1')), true)['include_domains']);
        $this->assertSame(0, CalendarFeed::postedChoices(array(), true)['segment_id']);
    }

    public function testHttpHelpers()
    {
        $this->assertTrue(CalendarFeed::methodAllowed('GET'));
        $this->assertTrue(CalendarFeed::methodAllowed('HEAD'));
        foreach (array('POST', 'PUT', 'DELETE', 'OPTIONS', 'get', '') as $method) $this->assertFalse(CalendarFeed::methodAllowed($method));
        $etag = CalendarFeed::etag(hash('sha256', 'x'));
        $this->assertSame('W/"' . substr(hash('sha256', 'x'), 0, 32) . '"', $etag);
        $this->assertTrue(CalendarFeed::etagMatches($etag, $etag));
        $this->assertTrue(CalendarFeed::etagMatches(substr($etag, 2), $etag));
        $this->assertTrue(CalendarFeed::etagMatches('"other", ' . $etag, $etag));
        $this->assertTrue(CalendarFeed::etagMatches('*', $etag));
        $this->assertFalse(CalendarFeed::etagMatches('', $etag));
        $this->assertFalse(CalendarFeed::etagMatches('W/"other"', $etag));
    }

    public function testUidsAndLocks()
    {
        $this->assertNotSame(CalendarFeed::installId('https://example.com/client-a'), CalendarFeed::installId('https://example.com/client-b'));
        $this->assertSame(16, strlen(CalendarFeed::installId('https://example.com')));
        $this->assertSame('dm.example.com', CalendarFeed::uidHost('https://DM.example.com:8443/x'));
        $this->assertSame('fallback.example', CalendarFeed::uidHost('', 'Fallback.example:8080'));
        $this->assertSame('localhost', CalendarFeed::uidHost('', ''));
        $this->assertStringStartsWith('domainmod_calendar_', CalendarFeed::lockName(9));
        $this->assertStringEndsWith('_9', CalendarFeed::lockName(9));
        $this->assertLessThanOrEqual(64, strlen(CalendarFeed::lockName(4294967295)));
        // The largest ID keeps its own lock, also on 32-bit PHP, where an int cast would wrap it (or clamp it as text),
        // and leading zeros still name the same lock
        $this->assertStringEndsWith('_4294967295', CalendarFeed::lockName(4294967295));
        $this->assertStringEndsWith('_4294967295', CalendarFeed::lockName('4294967295'));
        $this->assertSame(CalendarFeed::lockName(9), CalendarFeed::lockName('0009'));
    }

    // A domain's event: the stored text decoded once, overdue before the owner's today, and left out of the range
    public function testADomainsEvent()
    {
        $event = CalendarFeed::domainEvent(self::domain(), self::context());
        $this->assertSame('domain-123-1a2b3c4d5e6f7a8b@dm.example.com', $event['uid']);
        $this->assertSame('2027-03-01', $event['date']);
        $this->assertSame('Domain expires: example.com', $event['summary']);
        $this->assertSame("Registrar: Porkbun\nAccount: greg\nAuto-Renewal: On\nOwner: Tom & Jerry", $event['description']);
        $this->assertSame('https://dm.example.com/domains/edit.php?did=123', $event['url']);
        $this->assertSame(array('DomainMOD', 'Domain'), $event['categories']);
        $this->assertSame('Domain expires: example.com (overdue)', CalendarFeed::domainEvent(self::domain(array('expiry_date' => '2026-12-04')), self::context())['summary']);
        $this->assertSame('Domain expires: example.com', CalendarFeed::domainEvent(self::domain(array('expiry_date' => '2026-12-05')), self::context())['summary']);
        $this->assertNull(CalendarFeed::domainEvent(self::domain(array('expiry_date' => '2026-09-05')), self::context()));
        $this->assertNull(CalendarFeed::domainEvent(self::domain(array('expiry_date' => '2028-12-06')), self::context()));
        // No registrar account: that line is left out, and auto-renewal off says so
        $this->assertSame("Registrar: Porkbun\nAuto-Renewal: Off\nOwner: Tom & Jerry",
            CalendarFeed::domainEvent(self::domain(array('username' => null, 'autorenew' => 0)), self::context())['description']);
    }

    // A damaged stored date is left out rather than written as a DATE value a calendar app rejects
    public function testDamagedDates()
    {
        $range = CalendarFeed::range('2026-12-05');
        $this->assertTrue(CalendarFeed::inRange('2027-03-01', $range));
        foreach (array('2027-03-00', '2027-02-30', '2027-3-1', '2027-03-01 00:00:00', '', null) as $date) {
            $this->assertFalse(CalendarFeed::inRange($date, $range), var_export($date, true));
        }
        $this->assertNull(CalendarFeed::domainEvent(self::domain(array('expiry_date' => '2027-03-00')), self::context()));
        $service = (object) array('id' => 4, 'name' => 'Web', 'expiry_date' => '2027-02-30', 'billing_term' => '1', 'renewal_day' => 30);
        $this->assertSame(array(), CalendarFeed::hostingEvents($service, self::context()));
        // A damaged order date: no Reissue event telling the user the order runs until it
        $row = (object) array('id' => 8, 'name' => 'Main', 'expiry_date' => '2027-01-10', 'order_expiry_date' => '2027-02-30',
            'renewal_date' => '2027-02-30', 'provider_name' => 'Sectigo', 'username' => '', 'type' => '', 'owner_name' => '',
            'domain' => 'example.com', 'has_fee' => 1, 'has_rate' => 1, 'converted_cost' => '99');
        $this->assertSame(array(), CalendarFeed::sslEvents($row, self::context()));
    }

    // The new address is shown only while it matches the stored feed and the current Full DomainMOD URL, so one at an
    // old origin (the installation moved) is dropped
    public function testTheHeldNewAddress()
    {
        $token = str_repeat('A', 43);
        $feed = array('token_hash' => CalendarFeed::tokenHash($token));
        $held = function ($url) use ($feed) {
            return array('s_user_id' => 7, CalendarFeed::SESSION_KEY => array('user_id' => 7, 'token_hash' => $feed['token_hash'], 'url' => $url));
        };
        $session = $held('https://dm.example.com/calendar.php?feed=' . $token);
        $this->assertSame('https://dm.example.com/calendar.php?feed=' . $token, CalendarFeed::newAddress($session, $feed, 'https://dm.example.com/'));
        foreach (array('https://dm.example.com:8443', 'https://other.example.com', 'http://dm.example.com') as $moved) {
            $session = $held('https://dm.example.com/calendar.php?feed=' . $token);
            $this->assertSame('', CalendarFeed::newAddress($session, $feed, $moved), $moved);
            $this->assertArrayNotHasKey(CalendarFeed::SESSION_KEY, $session);
        }
        $session = $held('https://dm.example.com/calendar.php?feed=' . str_repeat('B', 43));
        $this->assertSame('', CalendarFeed::newAddress($session, $feed, 'https://dm.example.com'));
        $session = $held('https://dm.example.com/calendar.php?feed=' . $token);
        $session['s_user_id'] = 8;
        $this->assertSame('', CalendarFeed::newAddress($session, $feed, 'https://dm.example.com'));
        // The feed was turned off elsewhere: the held address goes
        $session = $held('https://dm.example.com/calendar.php?feed=' . $token);
        $this->assertSame('', CalendarFeed::newAddress($session, false, 'https://dm.example.com'));
        $this->assertArrayNotHasKey(CalendarFeed::SESSION_KEY, $session);
    }

    // The ETag's hash leaves out each event's DTSTAMP, so polls at different times get the same ETag
    public function testTheHashLeavesOutTheStamp()
    {
        $event = CalendarFeed::domainEvent(self::domain(), self::context());
        $digests = array();
        foreach (array(1764900000, 1764990000) as $time) {
            $stream = fopen('php://memory', 'w+b');
            $hash = hash_init('sha256');
            CalendarFeed::writeEvent($stream, $hash, $event, $time);
            rewind($stream);
            $this->assertStringContainsString("\r\nDTSTAMP:" . gmdate('Ymd\THis\Z', $time) . "\r\n", stream_get_contents($stream));
            $digests[] = hash_final($hash);
        }
        $this->assertSame($digests[0], $digests[1]);
    }

    // A database error in the feed's settings read is thrown (calendar.php answers 503), never taken as feeds being off
    public function testTheFeedsSettingsRead()
    {
        $pdo = new RecordingPdo(array('SELECT allow_calendar_feeds, full_url' => array(array(array('allow_calendar_feeds' => '1', 'full_url' => 'https://dm.example.com')))));
        $this->assertSame(array('allowed' => true, 'full_url' => 'https://dm.example.com'), CalendarFeed::feedSettings($pdo));
        $pdo = new RecordingPdo(array('SELECT allow_calendar_feeds, full_url' => array(array(array('allow_calendar_feeds' => '0', 'full_url' => '')))));
        $this->assertFalse(CalendarFeed::feedSettings($pdo)['allowed']);
        $pdo = new RecordingPdo(array('SELECT allow_calendar_feeds, full_url' => new \PDOException('Gone away')));
        try {
            CalendarFeed::feedSettings($pdo);
            $this->fail('A database error was taken as an answer');
        } catch (\PDOException $e) {
            $this->assertSame('Gone away', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        CalendarFeed::feedSettings(new RecordingPdo());
    }

    // Availability: pages take an error as "not available", while the clean-ups and calendar.php get the error, so a
    // database blip never skips a feed's deletion or answers a working feed with 404
    public function testAvailability()
    {
        $ready = array('SELECT db_version' => array(array(array('db_version' => '5.01.0'))),
            'AS has_table' => array(array(array('has_table' => '1', 'has_column' => '1'))));
        CalendarFeed::resetAvailable();
        $this->assertTrue(CalendarFeed::availableOrThrow(new RecordingPdo($ready)));
        CalendarFeed::resetAvailable();
        $this->assertFalse(CalendarFeed::availableOrThrow(new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.0.0')))))));
        CalendarFeed::resetAvailable();
        $this->assertFalse(CalendarFeed::availableOrThrow(new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.01.0'))),
            'AS has_table' => array(array(array('has_table' => '1', 'has_column' => '0')))))));
        $broken = new RecordingPdo(array('SELECT db_version' => new \PDOException('Gone away')));
        CalendarFeed::resetAvailable();
        $this->assertFalse(CalendarFeed::isAvailable($broken));
        // The error isn't remembered as "not available"
        try {
            CalendarFeed::availableOrThrow($broken);
            $this->fail('A database error was taken as an answer');
        } catch (\PDOException $e) {
            $this->assertSame('Gone away', $e->getMessage());
        }
        CalendarFeed::resetAvailable();
        $edit = self::source('admin/users/edit.php');
        $this->assertSame(2, substr_count($edit, 'CalendarFeed::tableExists($pdo)'));
        $this->assertStringNotContainsString('CalendarFeed::availableOrThrow(', $edit);
        $this->assertTrue(CalendarFeed::tableExists(new RecordingPdo(array('TABLE_NAME = \'calendar_feeds\'' => array(array(array('n' => '1')))))));
        $this->assertFalse(CalendarFeed::tableExists(new RecordingPdo()));
        $this->expectException(\PDOException::class);
        CalendarFeed::tableExists(new RecordingPdo(array('INFORMATION_SCHEMA.TABLES' => new \PDOException('Gone away'))));
    }

    // A Full DomainMOD URL that isn't a plain https address of the installation (a query string, say) gives no links,
    // never a link to the wrong page
    public function testNoLinksWithoutAUsableAddress()
    {
        $context = self::context(array('base' => ''));
        $this->assertSame('', CalendarFeed::domainEvent(self::domain(), $context)['url']);
        $this->assertStringNotContainsString("\r\nURL:", Ical::event(CalendarFeed::domainEvent(self::domain(), $context), 0)[0]);
        $this->assertStringContainsString("'base' => Sso::addressProblem(\$full_url) === '' ? Sso::baseUrl(\$full_url) : ''",
            self::source('classes/DomainMOD/CalendarFeed.php'));
    }

    // Done dismisses only the address its page showed, never a newer one from another tab, and the new address is
    // built from the Full DomainMOD URL ownerWrite() checked under its lock
    public function testDoneAndTheNewAddress()
    {
        $hash = hash('sha256', 'a');
        $session = array(CalendarFeed::SESSION_KEY => array('user_id' => 7, 'token_hash' => $hash, 'url' => 'https://x/'));
        $mark = CalendarFeed::addressMark($hash);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $mark);
        $this->assertStringNotContainsString($mark, $hash);
        $this->assertTrue(CalendarFeed::marksHeld($session, $mark));
        $this->assertFalse(CalendarFeed::marksHeld($session, CalendarFeed::addressMark(hash('sha256', 'b'))));
        $this->assertFalse(CalendarFeed::marksHeld($session, ''));
        $this->assertFalse(CalendarFeed::marksHeld($session, array($mark)));
        $this->assertFalse(CalendarFeed::marksHeld(array(), $mark));
        $page = self::source('settings/calendar-feed/index.php');
        $this->assertStringContainsString("if (DomainMOD\\CalendarFeed::marksHeld(\$_SESSION, \$_POST['mark'] ?? null)) unset(", $page);
        $this->assertStringContainsString("'url' => \$result['url']);", $page);
        $this->assertStringContainsString("\$chosen_segment = \$chosen_id === 0 || in_array(\$chosen_id, array_map('intval', array_column(\$segments, 'id')), true)", $page);
        $this->assertStringContainsString("if (\$chosen_segment === '') echo \$form->showDropdownOption('', _('Choose a segment'), '');", $page);
        $this->assertSame(-1, CalendarFeed::postedChoices(array('new_segment_id' => ''), true)['segment_id']);
        $this->assertStringContainsString("\$held_address = \$available ? DomainMOD\\CalendarFeed::newAddress(\$_SESSION, \$feed, \$full_url) : '';", $page);
        $this->assertStringNotContainsString('feedUrl($full_url', $page);
        $this->assertStringContainsString("\$url = \$token !== '' && \$settings ? self::feedUrl(\$settings['full_url'], \$token) : '';",
            self::source('classes/DomainMOD/CalendarFeed.php'));
    }

    // Costs only when chosen, never a zero amount, and isolated for a right-to-left owner along with the names
    public function testCostsAndDirection()
    {
        $costs = self::context(array('costs' => true));
        $this->assertStringEndsWith("\nRenewal Cost: $12.50", CalendarFeed::domainEvent(self::domain(), $costs)['description']);
        $this->assertStringEndsWith("\nRenewal Cost: No fee", CalendarFeed::domainEvent(self::domain(array('has_fee' => 0)), $costs)['description']);
        $this->assertStringEndsWith("\nRenewal Cost: No rate", CalendarFeed::domainEvent(self::domain(array('has_rate' => 0)), $costs)['description']);
        $this->assertStringNotContainsString('Renewal Cost', CalendarFeed::domainEvent(self::domain(), self::context())['description']);
        $rtl = CalendarFeed::domainEvent(self::domain(), self::context(array('costs' => true, 'rtl' => true)));
        $this->assertSame("Domain expires: \u{2066}example.com\u{2069}", $rtl['summary']);
        $this->assertStringEndsWith("Renewal Cost: \u{2066}$12.50\u{2069}", $rtl['description']);
    }

    // A certificate's renewal, and a Reissue event (without a cost) when the installed certificate expires first, each
    // only when its own date is in the range
    public function testCertificateEvents()
    {
        $row = (object) array('id' => 8, 'name' => 'Main', 'expiry_date' => '2027-01-10', 'order_expiry_date' => '2029-06-30',
            'renewal_date' => '2029-06-30', 'provider_name' => 'Sectigo', 'username' => 'acct', 'type' => 'Wildcard',
            'owner_name' => 'Acme', 'domain' => 'example.com', 'has_fee' => 1, 'has_rate' => 1, 'converted_cost' => '99');
        $events = CalendarFeed::sslEvents($row, self::context(array('costs' => true)));
        // The renewal (2029-06-30) is past the range's end, so only the Reissue is there
        $this->assertCount(1, $events);
        $this->assertSame('ssl-reissue-8-1a2b3c4d5e6f7a8b@dm.example.com', $events[0]['uid']);
        $this->assertSame('2027-01-10', $events[0]['date']);
        $this->assertSame('SSL certificate reissue: Main', $events[0]['summary']);
        $this->assertStringStartsWith('Reissue and install a new certificate (order runs until 2029-06-30)', $events[0]['description']);
        $this->assertStringNotContainsString('Renewal Cost', $events[0]['description']);

        $row->order_expiry_date = '2027-06-30';
        $row->renewal_date = '2027-06-30';
        $events = CalendarFeed::sslEvents($row, self::context(array('costs' => true)));
        $this->assertCount(2, $events);
        $this->assertSame('ssl-8-1a2b3c4d5e6f7a8b@dm.example.com', $events[0]['uid']);
        $this->assertSame('SSL certificate renewal: Main', $events[0]['summary']);
        $this->assertSame("Provider: Sectigo\nAccount: acct\nType: Wildcard\nOwner: Acme\nDomain: example.com\nRenewal Cost: $99.00", $events[0]['description']);
        $this->assertSame(array('DomainMOD', 'SSL Certificate'), $events[0]['categories']);

        // The order has ended too: the overdue Reissue says to renew the order, as the expiration email does
        $row->expiry_date = '2026-10-01';
        $row->order_expiry_date = '2026-11-01';
        $row->renewal_date = '2026-11-01';
        $events = CalendarFeed::sslEvents($row, self::context());
        $this->assertSame('SSL certificate reissue: Main (overdue)', $events[1]['summary']);
        $this->assertStringStartsWith('Certificate expired. Renew the order, which ended on 2026-11-01.', $events[1]['description']);

        // No order date: one event on the Expiry Date, overdue once it's passed
        $row->order_expiry_date = '1970-01-01';
        $row->renewal_date = '2026-12-01';
        $events = CalendarFeed::sslEvents($row, self::context());
        $this->assertCount(1, $events);
        $this->assertSame('SSL certificate renewal: Main (overdue)', $events[0]['summary']);
    }

    // A hosting service's renewals in the range, each with its own UID, and only the stored date can be overdue or
    // waiting for its renewal to be confirmed
    public function testHostingEvents()
    {
        $service = (object) array('id' => 5, 'name' => 'VPS', 'expiry_date' => '2026-12-01', 'billing_term' => '12', 'renewal_day' => 1,
            'autorenew' => 1, 'active' => Hosting::ACTIVE, 'provider_name' => 'Host', 'username' => 'h', 'type' => 'VPS',
            'owner_name' => 'Acme', 'has_fee' => 1, 'has_rate' => 1, 'converted_cost' => '10');
        $events = CalendarFeed::hostingEvents($service, self::context());
        $this->assertSame(array('2026-12-01', '2027-12-01', '2028-12-01'), array_column($events, 'date'));
        $this->assertSame('hosting-5-20261201-1a2b3c4d5e6f7a8b@dm.example.com', $events[0]['uid']);
        $this->assertSame('Hosting renewal: VPS (confirm renewal)', $events[0]['summary']);
        $this->assertSame('Hosting renewal: VPS', $events[1]['summary']);
        $this->assertSame(array('DomainMOD', 'Hosting Service'), $events[0]['categories']);
        $this->assertSame('https://dm.example.com/hosting/edit.php?hsid=5', $events[0]['url']);

        $service->autorenew = 0;
        $this->assertSame('Hosting renewal: VPS (overdue)', CalendarFeed::hostingEvents($service, self::context())[0]['summary']);

        // A monthly service has one event a month in the range
        $service->billing_term = '1';
        $this->assertCount(25, CalendarFeed::hostingEvents($service, self::context()));

        // A term DomainMOD doesn't know: only the stored date, and only in the range
        $service->billing_term = '7';
        $this->assertSame(array('2026-12-01'), array_column(CalendarFeed::hostingEvents($service, self::context()), 'date'));
        $service->expiry_date = '2026-01-01';
        $this->assertSame(array(), CalendarFeed::hostingEvents($service, self::context()));
    }

    // The feed lookup needs a token's form before it reads anything, and confirms the stored hash
    public function testFindingAFeedByItsToken()
    {
        $token = CalendarFeed::newToken();
        $pdo = new RecordingPdo();
        $this->assertFalse(CalendarFeed::findByToken($pdo, 'short'));
        $this->assertSame(array(), $pdo->log);

        $pdo = new RecordingPdo(array('FROM calendar_feeds AS cf' => function ($sql, $params) {
            return array(array('id' => 3, 'user_id' => 2, 'token_hash' => $params['token_hash'], 'revision' => 0));
        }));
        $feed = CalendarFeed::findByToken($pdo, $token);
        $this->assertSame(3, $feed['id']);
        $this->assertStringContainsString("u.active = '1'", $pdo->log[0]['sql']);
        $this->assertSame(CalendarFeed::tokenHash($token), $pdo->log[0]['params']['token_hash']);

        $pdo = new RecordingPdo(array('FROM calendar_feeds AS cf' => function () {
            return array(array('id' => 3, 'user_id' => 2, 'token_hash' => str_repeat('0', 64), 'revision' => 0));
        }));
        $this->assertFalse(CalendarFeed::findByToken($pdo, $token));
    }

    // The last check: a saved feed (same token, new revision) is told apart from one that's gone
    public function testTheLastCheck()
    {
        $feed = array('id' => 3, 'token_hash' => str_repeat('a', 64), 'revision' => 2);
        $answer = function (array $row) {
            return new RecordingPdo(array('FROM calendar_feeds AS cf' => function () use ($row) {
                return $row ? array($row) : array();
            }));
        };
        $this->assertSame('ok', CalendarFeed::lastCheck($answer(array('revision' => 2, 'active' => '1', 'allowed' => 1)), $feed));
        $this->assertSame('saved', CalendarFeed::lastCheck($answer(array('revision' => 3, 'active' => '1', 'allowed' => 1)), $feed));
        $this->assertSame('gone', CalendarFeed::lastCheck($answer(array('revision' => 2, 'active' => '0', 'allowed' => 1)), $feed));
        $this->assertSame('gone', CalendarFeed::lastCheck($answer(array('revision' => 2, 'active' => '1', 'allowed' => 0)), $feed));
        $this->assertSame('gone', CalendarFeed::lastCheck($answer(array()), $feed));
    }

    // last_used only on the row and revision the build used, at most once an hour, and a failure is ignored
    public function testNotingUse()
    {
        $now = gmmktime(12, 0, 0, 12, 5, 2026);
        $pdo = new RecordingPdo();
        $this->assertTrue(CalendarFeed::noteUse($pdo, array('id' => 3, 'token_hash' => 'h', 'revision' => 4), $now));
        $update = $pdo->statementsWith('UPDATE calendar_feeds')[0];
        $this->assertStringContainsString('AND revision = :revision', $update['sql']);
        $this->assertStringContainsString('AND last_used < :hour_ago', $update['sql']);
        $this->assertSame(array('now' => '2026-12-05 12:00:00', 'id' => 3, 'token_hash' => 'h', 'revision' => 4,
            'hour_ago' => '2026-12-05 11:00:00'), $update['params']);
        $failing = new RecordingPdo(array('UPDATE calendar_feeds' => new \PDOException('Lock wait timeout exceeded')));
        $this->assertFalse(CalendarFeed::noteUse($failing, array('id' => 3, 'token_hash' => 'h', 'revision' => 4), $now));
    }

    // Every restore leaves the table empty, created again only when the restored version has it, with the setting
    // added off when a hand-edited dump left it out
    public function testARestoreEmptiesTheFeeds()
    {
        $pdo = new RecordingPdo(array("COLUMN_NAME = 'db_version'" => array(array(array(1))),
            'SELECT db_version FROM settings' => array(array(array('5.01.0'))),
            "COLUMN_NAME = 'allow_calendar_feeds'" => array(array(array(0)))));
        RestoreRecovery::calendarFeedsCleanup($pdo);
        $this->assertCount(1, $pdo->statementsWith('DROP TABLE IF EXISTS `calendar_feeds`'));
        $this->assertCount(1, $pdo->statementsWith('CREATE TABLE IF NOT EXISTS `calendar_feeds`'));
        $this->assertCount(1, $pdo->statementsWith("ADD `allow_calendar_feeds` TINYINT(1) NOT NULL DEFAULT '0'"));

        $older = new RecordingPdo(array("COLUMN_NAME = 'db_version'" => array(array(array(1))),
            'SELECT db_version FROM settings' => array(array(array('5.0.0')))));
        RestoreRecovery::calendarFeedsCleanup($older);
        $this->assertCount(1, $older->statementsWith('DROP TABLE IF EXISTS `calendar_feeds`'));
        $this->assertCount(0, $older->statementsWith('CREATE TABLE'));
        $this->assertCount(0, $older->statementsWith('ALTER TABLE'));

        $cleanup = self::source('classes/DomainMOD/RestoreRecovery.php');
        $this->assertStringContainsString("self::signInLimitsCleanup(\$pdo);\n        self::calendarFeedsCleanup(\$pdo);", $cleanup);
        $this->assertContains('calendar_feeds', ChangeHistory::RUNTIME_TABLES);
    }

    public function testTheTableAndInstall()
    {
        $sql = CalendarFeed::tableSql();
        foreach (array('`token_hash` CHAR(64) CHARACTER SET utf8 COLLATE utf8_bin NOT NULL', "`include_costs` TINYINT(1) NOT NULL DEFAULT '0'",
                     'UNIQUE KEY `user_id` (`user_id`)', 'UNIQUE KEY `token_hash` (`token_hash`)', "`last_used` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'") as $part) {
            $this->assertStringContainsString($part, $sql);
        }
        $this->assertSame('5.01.0', CalendarFeed::AVAILABLE_FROM);
        $install = self::source('install/go.php');
        $this->assertStringContainsString('$pdo->query(DomainMOD\CalendarFeed::tableSql());', $install);
        $this->assertStringContainsString("`allow_calendar_feeds` TINYINT(1) NOT NULL DEFAULT '0',", $install);
    }

    // The feed's checks in the plan's order, with the restore gate left in place and the token kept out of the log
    public function testTheFeedsChecksAndLogging()
    {
        $feed = self::source('calendar.php');
        foreach (array('start-session.inc.php', 'head.inc.php', 'debug.inc.php') as $include) {
            $this->assertStringNotContainsString('/' . $include . "';", $feed, $include);
        }
        $order = array('CalendarFeed::methodAllowed(', 'DEMO_INSTALLATION == true', '$db_version !== SOFTWARE_VERSION',
            "define('DEBUG_MODE', \$debug_mode);", 'CalendarFeed::availableOrThrow($pdo)) $refuse(404);', 'CalendarFeed::feedSettings(', 'TwoFactor::isHttps(', 'CalendarFeed::findByToken(', '!DomainMOD\\SslOrderDate::isAvailable($pdo)) $refuse(503, 60);',
            'CalendarFeed::lock(', "} catch (Throwable \$e) {\n    \$refuse(503, 60);\n}\nif (!\$locked) \$refuse(503, 60);",
            'ListQuery::beginSnapshotOn(', 'ListQuery::endSnapshotOn($pdo, true)',
            'CalendarFeed::unlock($pdo, $feed[\'id\']);' . "\n\$etag = ", 'CalendarFeed::noteUse(', 'CalendarFeed::lastCheck(',
            "\nif (\$last_check === 'gone')", "header('Cache-Control: private, no-cache');");
        $last = -1;
        foreach ($order as $part) {
            $position = strpos($feed, $part);
            $this->assertNotFalse($position, $part);
            $this->assertGreaterThan($last, $position, $part);
            $last = $position;
        }
        $this->assertStringContainsString("header('Retry-After: ' . (int) \$retry_after);", $feed);
        $this->assertStringContainsString("\$refuse(503, 3600);", $feed);
        $this->assertStringNotContainsString('calendar.php', self::source('_includes/restore-gate.inc.php'));
        // The feed's URL is logged without its query, however the query is written
        $this->assertStringContainsString("|| basename((string) (\$_SERVER['SCRIPT_NAME'] ?? '')) === 'calendar.php') {\n                \$this->url = explode('?', (string) \$this->url, 2)[0];",
            self::source('classes/DomainMOD/Log.php'));
        // The lock is released once, after the build (or its failure), never between the last check and the headers
        $this->assertSame(2, substr_count($feed, 'CalendarFeed::unlock('));
        // No outbound requests from the feed
        foreach (array('ensureRates', 'HttpClient', 'OutboundGuard', 'curl_') as $outbound) {
            $this->assertStringNotContainsString($outbound, $feed);
            $this->assertStringNotContainsString($outbound, self::source('classes/DomainMOD/CalendarFeed.php'));
        }
    }

    // Following a link never changes a feed: the page reads its action only from a POST
    public function testThePageTakesActionsOnlyFromAPost()
    {
        $page = self::source('settings/calendar-feed/index.php');
        $this->assertStringNotContainsString('$_GET', $page);
        $this->assertStringNotContainsString('$_REQUEST', $page);
        $this->assertStringContainsString("\$action = \$_SERVER['REQUEST_METHOD'] === 'POST' && is_string(\$_POST['action'] ?? null) ? \$_POST['action'] : '';", $page);
        $this->assertStringContainsString("header('Cache-Control: no-store');", $page);
        $edit = self::source('admin/users/edit.php');
        $this->assertStringContainsString("if (\$_SERVER['REQUEST_METHOD'] == 'POST' && \$calendar_feed_action === 'off') {", $edit);
        $this->assertStringContainsString("\$calendar_feed_action = \$posted('calendar_feed_action') ?? '';", $edit);
    }

    // The Change History's placements for the setting and the user's feed events
    public function testTheChangeHistoryPlacements()
    {
        $this->assertSame('int', ChangeHistory::FIELDS['setting']['allow_calendar_feeds']);
        $this->assertContains('calendar_feed', ChangeHistory::EVENT_FIELDS['user']);
        $names = self::source('classes/DomainMOD/ChangeHistoryFieldNames.php');
        $this->assertStringContainsString("'allow_calendar_feeds' => _('Allow calendar feeds')", $names);
        $this->assertStringContainsString("'calendar_feed' => _('Calendar Feed')", $names);
        $columns = self::source('classes/DomainMOD/ChangeHistoryListColumns.php');
        $this->assertStringContainsString("'two_factor_required', 'allow_calendar_feeds');", $columns);
        $this->assertStringContainsString("array('on' => _('Turned on'), 'changed' => _('Choices changed'), 'reset' => _('Reset'),\n                'off' => _('Turned off'))[\$value] ?? '';", $columns);
        // Each feed write starts the history first, in its own transaction
        $class = self::source('classes/DomainMOD/CalendarFeed.php');
        $this->assertSame(2, substr_count($class, '(new ChangeHistory($pdo))->start('));
        $this->assertStringNotContainsString('token_hash', substr($class, strpos($class, 'public static function deleteAll('), 800));
    }

    // The page's links to other pages escape the whole address, so a web root with a quote can't break the attribute
    public function testThePageLinksEscapeTheWebRoot()
    {
        $page = self::source('settings/calendar-feed/index.php');
        $this->assertSame(0, preg_match('/href="\'\s*\.\s*WEB_ROOT/', $page));
        foreach (array('/admin/settings/', '/segments/', '/admin/users/') as $path) {
            $this->assertStringContainsString("htmlspecialchars(WEB_ROOT . '" . $path . "', ENT_QUOTES, 'UTF-8')", $page);
        }
    }

    // A numbered placeholder such as %1$s in a double-quoted string would be read as the variable $s, so the page's
    // translated strings never put an unescaped $ inside double quotes
    public function testThePageStringsHaveNoDollarInDoubleQuotes()
    {
        $this->assertSame(0, preg_match('/_\("(?:[^"\\\\$]|\\\\.)*\$/', self::source('settings/calendar-feed/index.php')));
    }

} //@formatter:on
