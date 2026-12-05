<?php
/**
 * /tests/Unit/SslBulkTest.php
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

use DomainMOD\ChangeHistoryListColumns;
use DomainMOD\SslBulk;
use DomainMOD\SslQueue;
use DomainMOD\SslRefresh;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The SSL Certificates Bulk Updater (DomainMOD\SslBulk): the raw input checks, the list, matching, the preview token,
 * the checks Apply makes, and the order of Apply's locks and writes, on a RecordingPdo, so no database is needed
 */
class SslBulkTest extends TestCase
{
    private $queue;

    protected function setUp(): void
    {
        $this->queue = Instance::withoutConstructor(SslQueue::class);
        $property = new \ReflectionProperty(SslRefresh::class, 'schedule_available');
        $property->setValue(null, array());
    }

    // SslQueue::asciiHostname(), which the page passes in
    private function ascii()
    {
        $queue = $this->queue;
        return function ($plain) use ($queue) {
            return $queue->asciiHostname($plain);
        };
    }

    private function row($id, $name, $domain_id = 0, $domain = null, array $extra = array())
    {
        return array_merge(array('id' => $id, 'name' => $name, 'domain_id' => $domain_id, 'domain' => $domain,
            'ssl_provider_id' => 1, 'account_id' => 1, 'type_id' => 1, 'expiry_date' => '2030-01-01', 'active' => 1), $extra);
    }

    // Raw input

    public function testRawInputIsCheckedBeforeAnyHelper()
    {
        $this->assertSame(array('', ''), SslBulk::rawValue(null));
        $this->assertSame(array('', 'missing'), SslBulk::rawValue(null, false));
        $this->assertSame(array('', 'invalid'), SslBulk::rawValue(array('a')));
        $this->assertSame(array('', 'encoding'), SslBulk::rawValue("caf\xC3"));
        $this->assertSame(array('', 'unstorable'), SslBulk::rawValue("Renewed \u{1F600}", true, true));
        // The list is only matched, so a four-byte character is fine there
        $this->assertSame(array("\u{1F600}.example", ''), SslBulk::rawValue("\u{1F600}.example", false, false));
        $this->assertSame(array('', ''), SslBulk::rawValue('', true, true));
        // A saved value is kept to what one history value holds
        $this->assertSame('', SslBulk::rawValue(str_repeat('a', SslBulk::MAX_NOTE_BYTES), true, true)[1]);
        $this->assertSame('long', SslBulk::rawValue(str_repeat('a', SslBulk::MAX_NOTE_BYTES + 1), true, true)[1]);
        // Measured as it's stored, escaped (& is stored as &amp;)
        $this->assertSame('long', SslBulk::rawValue(str_repeat('&', 14000), true, true)[1]);
    }

    // The list

    public function testTheListIsSanitizedTrimmedAndRepeatsCountOnce()
    {
        list($lines, $error) = SslBulk::parseList("  Équipe & Ops \r\n\r\nexample.com\nEXAMPLE.com.\r  \nb.example\n", $this->ascii());
        $this->assertSame('', $error);
        $this->assertSame(array('Équipe &amp; Ops', 'example.com', 'b.example'), $lines);
    }

    public function testTheListLimits()
    {
        $this->assertSame('bytes', SslBulk::parseList(str_repeat('a', SslBulk::MAX_BYTES + 1), $this->ascii())[1]);
        $this->assertSame('', SslBulk::parseList(implode("\n", range(1, SslBulk::MAX_LINES)), $this->ascii())[1]);
        $this->assertSame('lines', SslBulk::parseList(implode("\n", range(1, SslBulk::MAX_LINES + 1)), $this->ascii())[1]);
        // A repeated line counts once
        $this->assertSame(array(array('example.com'), ''), SslBulk::parseList(str_repeat("example.com\n", SslBulk::MAX_LINES + 1), $this->ascii()));
        // The line limit counts characters, not bytes
        $this->assertSame('', SslBulk::parseList(str_repeat('é', SslBulk::MAX_LINE_CHARS), $this->ascii())[1]);
        // The pasted line is measured as it is, spaces included
        $this->assertSame('length', SslBulk::parseList('example.com' . str_repeat(' ', 300), $this->ascii())[1]);
        $this->assertSame('length', SslBulk::parseList(str_repeat('é', SslBulk::MAX_LINE_CHARS + 1), $this->ascii())[1]);
        $this->assertStringContainsString('1,000', SslBulk::listMessage('lines'));
    }

    // Matching

    public function testMatchingByNameAndLinkedDomain()
    {
        $rows = array(1 => $this->row(1, 'www.example.com', 10, 'example.com'), 2 => $this->row(2, 'example.com'),
            3 => $this->row(3, 'mail.other.test', 11, 'other.test'), 4 => $this->row(4, 'www.example.com'));
        list($matched, $unmatched) = SslBulk::match(array('example.com', 'nothing.test'), $rows, $this->ascii());

        // By name (2) and by linked domain (1), never a parent (4 is www.example.com with no domain)
        $this->assertSame(array(1 => 'example.com', 2 => 'example.com'), $matched);
        $this->assertSame(array('nothing.test'), $unmatched);
    }

    public function testACertificateTwoLinesMatchIsListedOnceUnderTheFirst()
    {
        $rows = array(1 => $this->row(1, 'www.example.com', 10, 'example.com'));
        list($matched) = SslBulk::match(array('www.example.com', 'example.com'), $rows, $this->ascii());
        $this->assertSame(array(1 => 'www.example.com'), $matched);
    }

    public function testCaseFoldingBeyondAsciiPunycodeAndATrailingDot()
    {
        $rows = array(1 => $this->row(1, 'Équipe &amp; Ops'), 2 => $this->row(2, 'xn--mnchen-3ya.de'),
            3 => $this->row(3, 'bücher.example'), 4 => $this->row(4, 'xn--hj8c.example'), 5 => $this->row(5, 'xn--0xai.example'));
        $lines = array('ÉQUIPE &amp; OPS', 'MÜNCHEN.de.', 'xn--bcher-kva.example', "\u{10400}.example", 'ΟΣ.example');
        list($matched, $unmatched) = SslBulk::match($lines, $rows, $this->ascii());

        $this->assertSame(array(1, 2, 3, 4, 5), array_keys($matched));
        $this->assertSame(array(), $unmatched);

        // A capital sigma at the end of a label converts differently once folded (to a final sigma), so the line is
        // converted before any folding: ΟΣ.example is xn--0xai.example, not ος.example's xn--0xag.example
        list($matched) = SslBulk::match(array('ΟΣ.example'), array(1 => $this->row(1, 'xn--0xag.example')), $this->ascii());
        $this->assertSame(array(), $matched);
        // A failed conversion compares as text
        list($matched) = SslBulk::match(array('-bad-.example'), array(1 => $this->row(1, '-BAD-.example')), $this->ascii());
        $this->assertSame(array(1 => '-bad-.example'), $matched);
    }

    public function testANameThatIsntAHostnameMatchesOnlyAsText()
    {
        $rows = array(1 => $this->row(1, 'Shop cert'), 2 => $this->row(2, 'shop'));
        list($matched, $unmatched) = SslBulk::match(array('SHOP CERT', 'not a host!'), $rows, $this->ascii());
        $this->assertSame(array(1 => 'SHOP CERT'), $matched);
        $this->assertSame(array('not a host!'), $unmatched);
    }

    // Custom field values

    public function testCheckBoxPosts()
    {
        $this->assertSame('0', SslBulk::checkboxValue(array(), 'renewal'));
        $this->assertSame('0', SslBulk::checkboxValue(array('custom_fields' => array()), 'renewal'));
        $this->assertSame('1', SslBulk::checkboxValue(array('custom_fields' => array('renewal' => '1')), 'renewal'));
        $this->assertNull(SslBulk::checkboxValue(array('custom_fields' => array('renewal' => '2')), 'renewal'));
        $this->assertNull(SslBulk::checkboxValue(array('custom_fields' => array('renewal' => array('1'))), 'renewal'));
        $this->assertNull(SslBulk::checkboxValue(array('custom_fields' => 'renewal'), 'renewal'));
    }

    public function testCustomValuesThatCantBeStoredAsShown()
    {
        $this->assertSame('', SslBulk::customValueError(2, str_repeat('é', 255)));
        $this->assertNotSame('', SslBulk::customValueError(2, str_repeat('é', 256)));
        $this->assertNotSame('', SslBulk::customValueError(6, str_repeat('a', 256)));
        $this->assertNotSame('', SslBulk::customValueError(2, "a \u{1F600}"));
        $this->assertNotSame('', SslBulk::customValueError(3, "a \u{1F600}"));
        // A text area holds more than 255 characters
        $this->assertSame('', SslBulk::customValueError(3, str_repeat('a', 300)));
        // Malformed UTF-8 is refused before the four-byte check, which can't read it
        $this->assertNotSame('', SslBulk::customValueError(2, "caf\xC3"));
        $this->assertNotSame('', SslBulk::customValueError(3, "caf\xC3"));
        $this->assertNotSame('', SslBulk::customValueError(3, str_repeat('a', SslBulk::MAX_NOTE_BYTES + 1)));
        $this->assertNotSame('', SslBulk::customValueError(4, '2026-02-30'));
        $this->assertSame('', SslBulk::customValueError(4, ''));
    }

    // The token

    public function testATokenIsUsedOnceForItsUserUntilItExpires()
    {
        $session = array();
        $token = SslBulk::saveToken($session, 7, array('action' => 'CPC', 'rows' => array()), 1000);

        $this->assertSame(array('action' => 'CPC', 'rows' => array(), 'user_id' => 7, 'created' => 1000),
            SslBulk::readToken($session, $token, 7, 1000)[0]);
        $this->assertSame('user', SslBulk::readToken($session, $token, 8, 1000)[1]);
        $this->assertSame('expired', SslBulk::readToken($session, $token, 7, 1000 + SslBulk::TOKEN_LIFETIME + 1)[1]);
        $this->assertSame('missing', SslBulk::readToken($session, 'nope', 7, 1000)[1]);

        SslBulk::dropToken($session, $token);
        $this->assertSame('missing', SslBulk::readToken($session, $token, 7, 1000)[1]);
    }

    public function testAtMostFiveTokensAreKeptTheOldestDroppedFirst()
    {
        $session = array();
        $tokens = array();
        for ($i = 0; $i < 7; $i++) $tokens[] = SslBulk::saveToken($session, 1, array('n' => $i), 1000 + $i);

        $this->assertCount(SslBulk::MAX_TOKENS, $session[SslBulk::SESSION_KEY]);
        $this->assertSame('missing', SslBulk::readToken($session, $tokens[0], 1, 1010)[1]);
        $this->assertSame('missing', SslBulk::readToken($session, $tokens[1], 1, 1010)[1]);
        $this->assertSame('', SslBulk::readToken($session, $tokens[6], 1, 1010)[1]);
    }

    // What Apply checks again

    public function testEachActionChecksTheValuesItDependsOn()
    {
        $previewed = $this->row(1, 'a.example', 10);

        $this->assertTrue(SslBulk::rowChanged('CPC', $previewed, null));
        $this->assertTrue(SslBulk::rowChanged('CPC', $previewed, array('name' => 'b.example') + $previewed));
        $this->assertTrue(SslBulk::rowChanged('CPC', $previewed, array('domain_id' => 0) + $previewed));
        $this->assertFalse(SslBulk::rowChanged('CPC', $previewed, array('type_id' => 9) + $previewed));
        $this->assertTrue(SslBulk::rowChanged('CT', $previewed, array('type_id' => 9) + $previewed));
        $this->assertTrue(SslBulk::rowChanged('CSA', $previewed, array('ssl_provider_id' => 9) + $previewed));
        // A delete also needs the same expiry date and status, so a renewed certificate isn't deleted
        $this->assertFalse(SslBulk::rowChanged('CPC', $previewed, array('expiry_date' => '2031-01-01') + $previewed));
        $this->assertTrue(SslBulk::rowChanged('DD', $previewed, array('expiry_date' => '2031-01-01') + $previewed));
        $this->assertTrue(SslBulk::rowChanged('DD', $previewed, array('active' => 0) + $previewed));
        $this->assertFalse(SslBulk::rowChanged('DD', $previewed, $previewed));
    }

    public function testRefreshQueuesOnlyWhatTheTaskReads()
    {
        $ok = function () {
            return array('ok', 'a.example');
        };
        $label = function () {
            return array('label', '');
        };
        $now = strtotime('2030-01-15 00:00:00');

        $this->assertSame(array(true, ''), SslBulk::refreshDecision($this->row(1, 'a.example'), $ok, $now));
        $this->assertSame(array(false, 'label'), SslBulk::refreshDecision($this->row(1, 'My cert'), $label, $now));
        // Expired, and its expiry date more than 30 days ago
        $this->assertSame(array(false, 'status'), SslBulk::refreshDecision($this->row(1, 'a.example', 0, null,
            array('active' => 0, 'expiry_date' => '2029-12-01')), $ok, $now));
        $this->assertSame(array(true, ''), SslBulk::refreshDecision($this->row(1, 'a.example', 0, null,
            array('active' => 0, 'expiry_date' => '2030-01-01')), $ok, $now));
        $this->assertStringContainsString('30 days', SslBulk::refreshStatusReason());
    }

    // Only an administrator is sent to the Task Scheduler, which only administrators can open
    public function testTheRefreshOffMessages()
    {
        $this->assertStringContainsString('Administration -> Task Scheduler', SslBulk::refreshOffMessage(true));
        $this->assertStringContainsString('ask an administrator', SslBulk::refreshOffMessage(false));
        $this->assertStringContainsString('so nothing was changed', SslBulk::refreshOffMessage(false, true));
        $this->assertStringNotContainsString('Administration', SslBulk::refreshOffMessage(false, true));
    }

    public function testTheRenewalLine()
    {
        $this->assertSame('2026-11-26 - SSL Certificate Renewed Until 2027-11-26', SslBulk::renewalLine('2026-11-26', '2027-11-26'));
    }

    public function testEveryActionHasAChangeHistoryLabelButRefresh()
    {
        $labels = ChangeHistoryListColumns::actionNames();
        foreach (array_keys(SslBulk::actionNames()) as $code) {
            $this->assertLessThanOrEqual(30, strlen(SslBulk::historyAction($code)));
            if ($code === 'RF') {
                $this->assertArrayNotHasKey(SslBulk::historyAction($code), $labels);
            } else {
                $this->assertArrayHasKey(SslBulk::historyAction($code), $labels, $code);
            }
        }
        $this->assertSame(array_keys(SslBulk::ACTION_FIELDS), array_keys(SslBulk::actionNames()));
    }

    // The asset deletes refuse while SSL certificates use the asset, checked after a lock on the asset's own row
    public function testTheAssetDeletesCheckSslCertificatesUnderTheRowLock()
    {
        $root = dirname(__DIR__, 2);
        foreach (array('assets/edit/category.php' => array('categories', 'cat_id', 'Category'),
                     'assets/edit/ip-address.php' => array('ip_addresses', 'ip_id', 'IP Address'),
                     'assets/edit/ssl-provider-account.php' => array('ssl_accounts', 'account_id', 'SSL Account')) as $page => $asset) {
            $source = file_get_contents($root . '/' . $page);
            $delete = substr($source, strpos($source, 'if ($del === 1) {'));
            $isolation = strpos($delete, 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $lock = strpos($delete, 'FOR UPDATE');
            $check = strpos($delete, "FROM ssl_certs\n            WHERE " . $asset[1]);
            $this->assertNotFalse($isolation, $page);
            $this->assertNotFalse($check, $page);
            $this->assertTrue($isolation < $lock && $lock < $check, $page);
            $this->assertStringContainsString('FROM ' . $asset[0], substr($delete, 0, $lock), $page);
            // Only the asset's own row is locked: no join in the locking read
            $this->assertStringNotContainsString('JOIN', substr($delete, 0, $lock), $page);
            $this->assertStringContainsString("_('This " . $asset[2] . " has SSL certificates associated with it and cannot be deleted.')", $delete, $page);
            // A certificate found stops the delete
            $this->assertMatchesRegularExpression('/if \((\$existing_[a-z_]+ \|\| )*\$existing_ssl_certs\) \{/', $delete, $page);
        }
        // The Preview's date check is exact (checkDateFormat() alone lets a trailing line break through)
        $this->assertStringContainsString("preg_match('/^\\d{4}-\\d{2}-\\d{2}\\z/', (string) \$f['date'])", file_get_contents($root . '/bulk/ssl/main/index.php'));
        // The two warnings that list what stops a delete name SSL certificates, before and after the hosting tables exist
        foreach (array('assets/edit/category.php', 'assets/edit/ip-address.php') as $page) {
            $source = file_get_contents($root . '/' . $page);
            $this->assertStringContainsString('when no domains, hosting services, or SSL certificates use it', $source, $page);
            $this->assertStringContainsString('when no domains or SSL certificates use it', $source, $page);
        }
    }

    // The pages: the sidebar's Bulk Updater link shows as active, both pages show the switch, every post refuses a user
    // who is read-only now, and a preview's token is dropped when it's applied, changed, or gone back from
    public function testThePagesWiring()
    {
        $root = dirname(__DIR__, 2);
        foreach (array('bulk-ssl', 'bulk-ssl-main') as $slug) {
            $this->assertStringContainsString('$software_section = "bulk";', file_get_contents($root . '/_includes/settings/' . $slug . '.inc.php'));
        }
        foreach (array('bulk/index.php' => "_('Domains')", 'bulk/ssl/index.php' => "_('SSL Certificates')",
                     'bulk/ssl/main/index.php' => "_('SSL Certificates')") as $page => $current) {
            $this->assertStringContainsString("pageSwitch(array(_('Domains') => '/bulk/', _('SSL Certificates') => '/bulk/ssl/'), " . $current . ')',
                file_get_contents($root . '/' . $page), $page);
        }
        $main = file_get_contents($root . '/bulk/ssl/main/index.php');
        $read_only = strpos($main, "authFlags()['read_only']");
        $this->assertNotFalse($read_only);
        $this->assertLessThan(strpos($main, "if (\$_SERVER['REQUEST_METHOD'] == 'POST' && \$step === 'preview')"), $read_only);
        $this->assertSame(1, substr_count($main, 'readToken('));
        // Back, an error, and every outcome but busy, drop the token (busy keeps it, to apply again)
        $this->assertSame(3, substr_count($main, 'SslBulk::dropToken($_SESSION, $posted_token);'));
        $catch = strpos($main, '} catch (Throwable $e) {');
        $this->assertNotFalse($catch);
        $this->assertLessThan(strpos($main, 'throw $e;', $catch), strpos($main, 'SslBulk::dropToken($_SESSION, $posted_token);', $catch));
        // Apply and Back get past the Refresh task check (Apply checks the task itself, and Back always drops its token)
        $this->assertStringContainsString("(!in_array(\$step, array('apply', 'back'), true) && !\$bulk->refreshTaskOn())", $main);
        $back = strpos($main, "} elseif (\$step === 'back') {");
        $this->assertNotFalse($back);
        $this->assertStringStartsWith('DomainMOD\\SslBulk::dropToken($_SESSION, $posted_token);',
            trim(preg_replace('/^\s*\/\/.*$/m', '', substr($main, $back + 31, 300))));
        $this->assertStringContainsString("DomainMOD\\SslBulk::dropToken(\$_SESSION, \$posted_token);\n\n            if (\$outcome === 'done') {", $main);
    }

    public function testTheSwitchMarksTheCurrentPage()
    {
        if (!defined('WEB_ROOT')) define('WEB_ROOT', '');
        $html = (new \DomainMOD\Layout())->pageSwitch(array('Domains' => '/bulk/', 'SSL & More' => '/bulk/ssl/'), 'SSL & More');
        $this->assertStringContainsString('href="' . WEB_ROOT . '/bulk/" class="btn btn-sm btn-outline-secondary">Domains</a>', $html);
        $this->assertStringContainsString('class="btn btn-sm btn-danger active" aria-current="true">SSL &amp; More</a>', $html);
        $this->assertSame(1, substr_count($html, 'aria-current'));
    }

    // Apply's locks and writes

    private function preview($action, array $rows, array $extra = array())
    {
        return array_merge(array('action' => $action, 'values' => array('note' => '', 'date' => '', 'asset_id' => 0,
            'custom_value' => ''), 'asset' => null, 'rows' => $rows, 'order' => array_keys($rows), 'queued' => array()), $extra);
    }

    private function apply(RecordingPdo $pdo, array $preview)
    {
        $host_check = function () {
            return array('ok', '');
        };
        return (new SslBulk($pdo))->apply($preview, 1, '2026-11-26 12:00:00', '2026-11-26', $host_check, null,
            strtotime('2026-11-26 12:00:00'));
    }

    // The position of the first statement with $text, failing when there's none
    private function position(RecordingPdo $pdo, $text)
    {
        foreach ($pdo->log as $i => $entry) {
            if (strpos($entry['sql'], $text) !== false) return $i;
        }
        $this->fail('No statement with ' . $text);
    }

    public function testChangeCategoryLocksTheCategoryBeforeTheCertificates()
    {
        $rows = array(4 => $this->row(4, 'a.example'), 2 => $this->row(2, 'b.example'));
        $pdo = new RecordingPdo(array(
            'FROM categories' => array(array(array('id' => 3, 'name' => 'Web'))),
            'FROM ssl_certs AS c FORCE INDEX (PRIMARY)' => array(array($this->row(2, 'b.example'), $this->row(4, 'a.example')))));

        $result = $this->apply($pdo, $this->preview('CPC', $rows, array('values' => array('note' => 'Moved', 'date' => '',
            'asset_id' => 3, 'custom_value' => ''), 'asset' => array('id' => '3', 'name' => 'Web'))));

        $this->assertSame(array('done', array('count' => 2, 'no_fee' => 0)), $result);
        $this->assertStringContainsString('REPEATABLE READ', $pdo->log[0]['sql']);
        $this->assertStringContainsString('LOCK IN SHARE MODE', $pdo->statementsWith('FROM categories')[0]['sql']);
        $this->assertLessThan($this->position($pdo, 'FORCE INDEX (PRIMARY)'), $this->position($pdo, 'FROM categories'));
        // The certificates are locked in ascending id order
        $this->assertStringContainsString('WHERE c.id IN (2,4)', $pdo->statementsWith('FORCE INDEX (PRIMARY)')[0]['sql']);
        $updates = $pdo->statementsWith('UPDATE ssl_certs');
        $this->assertCount(2, $updates);
        // In the order the lines were pasted, with the note at the top and update_time set
        $this->assertSame(4, $updates[0]['params']['id']);
        $this->assertSame('Moved', $updates[0]['params']['new_notes']);
        $this->assertSame(3, $updates[0]['params']['new_id']);
        $this->assertStringContainsString("notes = CONCAT(:new_notes, '\r\n\r\n', notes)", $updates[0]['sql']);
        $this->assertSame('2026-11-26 12:00:00', $updates[0]['params']['update_time']);
        $this->assertSame('COMMIT', end($pdo->log)['sql']);
    }

    public function testAnAccountChangeTakesTheFeeLockAndSharedLocksFirst()
    {
        $rows = array(5 => $this->row(5, 'a.example', 0, null, array('type_id' => 2)));
        $asset = array('id' => '8', 'username' => 'ops', 'ssl_provider_id' => '6', 'owner_id' => '9', 'provider_name' => 'Acme',
            'owner_name' => 'Owner');
        $pdo = new RecordingPdo(array(
            'GET_LOCK' => array(array(array('got' => 1))),
            'FROM ssl_accounts' => array(array(array('id' => 8, 'username' => 'ops', 'ssl_provider_id' => 6, 'owner_id' => 9))),
            'FROM ssl_providers' => array(array(array('name' => 'Acme'))),
            'FROM owners' => array(array(array('name' => 'Owner'))),
            'FROM ssl_fees' => array(array(array('id' => 31, 'total_cost' => '12.50'))),
            'FORCE INDEX (PRIMARY)' => array(array($this->row(5, 'a.example', 0, null, array('type_id' => 2))))));

        $result = $this->apply($pdo, $this->preview('CSA', $rows, array('values' => array('note' => '', 'date' => '',
            'asset_id' => 8, 'custom_value' => ''), 'asset' => $asset)));

        $this->assertSame('done', $result[0]);
        $order = array('GET_LOCK', 'FROM ssl_accounts', 'FROM ssl_providers', 'FROM owners', 'FROM ssl_fees', 'FORCE INDEX (PRIMARY)');
        $positions = array_map(function ($text) use ($pdo) {
            return $this->position($pdo, $text);
        }, $order);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
        foreach (array('FROM ssl_accounts', 'FROM ssl_providers', 'FROM owners', 'FROM ssl_fees') as $text) {
            $this->assertStringContainsString('LOCK IN SHARE MODE', $pdo->statementsWith($text)[0]['sql'], $text);
        }
        // The fee for the new provider (6) and the certificate's own type (2), with the owner following the account
        $this->assertSame(array('provider_id' => 6, 'type_id' => 2), $pdo->statementsWith('FROM ssl_fees')[0]['params']);
        $update = $pdo->statementsWith('UPDATE ssl_certs')[0]['params'];
        $this->assertSame(array(8, 6, 9, 31, 1, '12.50'), array($update['new_account_id'], $update['new_provider_id'],
            $update['new_owner_id'], $update['fee_id'], $update['fee_fixed'], $update['total_cost']));
    }

    // A run longer than one chunk of a captured long field (the notes) takes several chunks in one transaction, and a
    // failure in a later chunk rolls back the earlier chunks' writes too (the throwaway install checks the saved data)
    public function testARunTakesSeveralChunksInOneTransaction()
    {
        $size = \DomainMOD\ChangeHistoryOperation::chunkSizeFor(1, 0);
        $rows = array();
        for ($id = 1; $id <= $size + 1; $id++) $rows[$id] = $this->row($id, 'h' . $id . '.example');
        $preview = $this->preview('AN', $rows, array('values' => array('note' => 'Checked', 'date' => '', 'asset_id' => 0,
            'custom_value' => '')));

        // With the Change History on, each chunk is captured just before its writes and compared just after them
        $pdo = new RecordingPdo(array('FORCE INDEX (PRIMARY)' => array(array_values($rows)),
            'FROM change_operations' => array(array(array('source' => 'system', 'action' => 'history_started'))),
            'INFORMATION_SCHEMA.TABLES' => array(array(array('n' => 1)))));
        $this->assertSame(array('done', array('count' => $size + 1, 'no_fee' => 0)), $this->apply($pdo, $preview));
        $this->assertCount($size + 1, $pdo->statementsWith('UPDATE ssl_certs'));
        $kinds = array();
        foreach ($pdo->log as $entry) {
            if (strpos($entry['sql'], 'UPDATE ssl_certs') !== false) {
                $kinds[] = 'u';
            } elseif (strpos($entry['sql'], 'FROM ssl_certs AS i') !== false) {
                $kinds[] = 'r';
            }
        }
        // The first chunk's capture, its writes, then the second chunk's capture and its single write (compare() reads
        // nothing here, since the fake database has no rows for the capture to find)
        $this->assertMatchesRegularExpression('/^r+u{' . $size . '}r+u$/', implode('', $kinds));
        $this->assertCount(1, $pdo->statementsWith('START TRANSACTION'));
        $this->assertCount(1, $pdo->statementsWith('COMMIT'));
        $this->assertCount(1, $pdo->statementsWith('FROM change_operations'));

        $failing = function ($sql, $params) use ($size) {
            if ((int) ($params['id'] ?? 0) === $size + 1) {
                $error = new \PDOException('forced');
                $error->errorInfo = array('HY000', 2006, 'forced');
                throw $error;
            }
            return array();
        };
        $pdo = new RecordingPdo(array('FORCE INDEX (PRIMARY)' => array(array_values($rows)), 'UPDATE ssl_certs' => $failing));
        try {
            $this->apply($pdo, $preview);
            $this->fail('Expected the forced error');
        } catch (\PDOException $e) {
            $this->assertCount($size + 1, $pdo->statementsWith('UPDATE ssl_certs'));
            $this->assertSame(array(), $pdo->statementsWith('COMMIT'));
            $this->assertSame('ROLLBACK', end($pdo->log)['sql']);
        }
    }

    public function testATypeChangeWithoutAFeeCountsTheCertificate()
    {
        $rows = array(5 => $this->row(5, 'a.example'));
        $pdo = new RecordingPdo(array(
            'GET_LOCK' => array(array(array('got' => 1))),
            'FROM ssl_cert_types' => array(array(array('id' => 4, 'type' => 'Wildcard'))),
            'FORCE INDEX (PRIMARY)' => array(array($this->row(5, 'a.example')))));

        $result = $this->apply($pdo, $this->preview('CT', $rows, array('values' => array('note' => '', 'date' => '',
            'asset_id' => 4, 'custom_value' => ''), 'asset' => array('id' => '4', 'type' => 'Wildcard'))));

        $this->assertSame(array('done', array('count' => 1, 'no_fee' => 1)), $result);
        $update = $pdo->statementsWith('UPDATE ssl_certs')[0]['params'];
        $this->assertSame(array(4, 0, 0, '0'), array($update['new_type_id'], $update['fee_id'], $update['fee_fixed'], $update['total_cost']));
    }

    public function testTheFeeLockNotComingFreeIsBusyAndWritesNothing()
    {
        $pdo = new RecordingPdo(array('GET_LOCK' => array(array(array('got' => 0)))));
        $result = $this->apply($pdo, $this->preview('CT', array(5 => $this->row(5, 'a.example')),
            array('values' => array('note' => '', 'date' => '', 'asset_id' => 4, 'custom_value' => ''), 'asset' => array('id' => '4', 'type' => 'T'))));

        $this->assertSame(array('busy', array()), $result);
        $this->assertSame(array(), $pdo->statementsWith('UPDATE ssl_certs'));
        $this->assertSame('ROLLBACK', end($pdo->log)['sql']);
    }

    public function testAChangedCertificateWritesNothing()
    {
        $pdo = new RecordingPdo(array('FORCE INDEX (PRIMARY)' => array(array($this->row(5, 'renamed.example')))));
        $result = $this->apply($pdo, $this->preview('A', array(5 => $this->row(5, 'a.example'))));

        $this->assertSame(array('changed', array()), $result);
        $this->assertSame(array(), $pdo->statementsWith('UPDATE ssl_certs'));
        $this->assertSame('ROLLBACK', end($pdo->log)['sql']);
    }

    public function testADeletedCertificateWritesNothing()
    {
        $pdo = new RecordingPdo();
        $this->assertSame('changed', $this->apply($pdo, $this->preview('E', array(5 => $this->row(5, 'a.example'))))[0]);
    }

    public function testAnAssetRenamedToTheSameNumberStillCountsAsChanged()
    {
        $pdo = new RecordingPdo(array('FROM categories' => array(array(array('id' => 3, 'name' => '1')))));
        $preview = $this->preview('CPC', array(5 => $this->row(5, 'a.example')), array('values' => array('note' => '',
            'date' => '', 'asset_id' => 3, 'custom_value' => ''), 'asset' => array('id' => '3', 'name' => '01')));
        $this->assertSame('changed', $this->apply($pdo, $preview)[0]);
    }

    // A certificate whose domain is gone keeps its stored domain_id, so another user setting its Domain to None counts
    // as a change
    public function testADanglingDomainLinkIsComparedAsStored()
    {
        // Preview keeps the stored link of a domain that's gone, with no domain name
        $pdo = new RecordingPdo(array('LEFT JOIN domains AS d' => array(array($this->row(5, 'a.example', 44, null)))));
        $previewed = (new SslBulk($pdo))->readCertificates()[5];
        $this->assertSame(array(44, null), array($previewed['domain_id'], $previewed['domain']));

        // Cleared to None since: a change. Still 44: no change, and the delete goes ahead
        $pdo = new RecordingPdo(array('FORCE INDEX (PRIMARY)' => array(array($this->row(5, 'a.example', 0, null)))));
        $this->assertSame('changed', $this->apply($pdo, $this->preview('DD', array(5 => $previewed)))[0]);
        list($result) = $this->delete(array(5 => $previewed), array($this->row(5, 'a.example', 44, null)),
            array($this->row(5, 'a.example', 44, null)), array('a.example'));
        $this->assertSame('done', $result[0]);
    }

    public function testAChangedOrDeletedAssetWritesNothing()
    {
        $pdo = new RecordingPdo(array('FROM categories' => array(array(array('id' => 3, 'name' => 'Renamed')))));
        $preview = $this->preview('CPC', array(5 => $this->row(5, 'a.example')), array('values' => array('note' => '',
            'date' => '', 'asset_id' => 3, 'custom_value' => ''), 'asset' => array('id' => '3', 'name' => 'Web')));
        $this->assertSame('changed', $this->apply($pdo, $preview)[0]);
        $this->assertSame(array(), $pdo->statementsWith('FORCE INDEX (PRIMARY)'));

        $this->assertSame('gone', $this->apply(new RecordingPdo(), $preview)[0]);
    }

    public function testADeadlockOrLockWaitTimeoutIsBusy()
    {
        foreach (array(1213, 1205) as $code) {
            $error = new \PDOException('lock');
            $error->errorInfo = array('40001', $code, 'lock');
            $pdo = new RecordingPdo(array('FORCE INDEX (PRIMARY)' => $error));
            $this->assertSame(array('busy', array()), $this->apply($pdo, $this->preview('A', array(5 => $this->row(5, 'a.example')))));
            $this->assertSame('ROLLBACK', end($pdo->log)['sql']);
        }

        // Any other error is thrown, after the rollback
        $error = new \PDOException('other');
        $error->errorInfo = array('HY000', 2006, 'gone away');
        $pdo = new RecordingPdo(array('FORCE INDEX (PRIMARY)' => $error));
        try {
            $this->apply($pdo, $this->preview('A', array(5 => $this->row(5, 'a.example'))));
            $this->fail('Expected the error');
        } catch (\PDOException $e) {
            $this->assertSame('ROLLBACK', end($pdo->log)['sql']);
        }
    }

    public function testRenewSetsTheDateActiveAndTheLines()
    {
        $pdo = new RecordingPdo(array('FORCE INDEX (PRIMARY)' => array(array($this->row(5, 'a.example')))));
        $this->apply($pdo, $this->preview('FR', array(5 => $this->row(5, 'a.example')), array('values' => array(
            'note' => 'Paid', 'date' => '2027-11-26', 'asset_id' => 0, 'custom_value' => ''))));

        $update = $pdo->statementsWith('UPDATE ssl_certs')[0];
        $this->assertStringContainsString("active = '1'", $update['sql']);
        $this->assertStringContainsString("notes = CONCAT(:new_notes, '\r\n\r\n', :renewal_line, '\r\n\r\n', notes)", $update['sql']);
        $this->assertSame(1, substr_count($update['sql'], 'notes = '));
        $this->assertSame(array('2027-11-26', 'Paid', '2026-11-26 - SSL Certificate Renewed Until 2027-11-26'),
            array($update['params']['new_expiry'], $update['params']['new_notes'], $update['params']['renewal_line']));
    }

    public function testRefreshChecksTheTaskFirstAndWritesNoHistory()
    {
        $pdo = new RecordingPdo(array('FROM scheduler' => array(array(array('active' => '0')))));
        $this->assertSame('task_off', $this->apply($pdo, $this->preview('RF', array(5 => $this->row(5, 'a.example')),
            array('queued' => array(5))))[0]);
        $this->assertStringContainsString('LOCK IN SHARE MODE', $pdo->statementsWith('FROM scheduler')[0]['sql']);
        $this->assertSame(array(), $pdo->statementsWith('FORCE INDEX (PRIMARY)'));

        $pdo = new RecordingPdo(array('FROM scheduler' => array(array(array('active' => '1'))),
            'SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
            'INFORMATION_SCHEMA`.`COLUMNS' => array(array(array('n' => count(SslRefresh::STATUS_COLUMNS)))),
            'FORCE INDEX (PRIMARY)' => array(array($this->row(5, 'a.example')))));
        $this->assertSame(array('done', array('count' => 1)), $this->apply($pdo, $this->preview('RF',
            array(5 => $this->row(5, 'a.example')), array('queued' => array(5)))));
        $this->assertLessThan($this->position($pdo, 'FORCE INDEX (PRIMARY)'), $this->position($pdo, 'FROM scheduler'));
        $write = $pdo->statementsWith('INSERT INTO ssl_refresh_status')[0];
        // Due now, its turn unset, and the revision raised (1 for a new row), with no guard, so it always wins
        $this->assertSame(array('2026-11-26 12:00:00', '2026-11-26 12:00:00', '1970-01-01 00:00:00'),
            array($write['params']['u_next_due'], $write['params']['u_hold_until'], $write['params']['u_last_turn']));
        $this->assertStringContainsString('revision = revision + 1', $write['sql']);
        $this->assertStringContainsString(', 1' . "\n", $write['sql']);
        $this->assertSame(array(), $pdo->statementsWith('UPDATE ssl_certs'));
    }

    public function testRefreshWritesNothingWhenTheQueuedSetChanged()
    {
        $pdo = new RecordingPdo(array('FROM scheduler' => array(array(array('active' => '1'))),
            'FORCE INDEX (PRIMARY)' => array(array($this->row(5, 'a.example')))));
        // The preview queued nothing, and the certificate is now eligible
        $this->assertSame('changed', $this->apply($pdo, $this->preview('RF', array(5 => $this->row(5, 'a.example'))))[0]);
        $this->assertSame(array(), $pdo->statementsWith('ssl_refresh_status'));
    }

    public function testACustomFieldUpdateAddsAMissingRowAndUpdatesTheRest()
    {
        $rows = array(5 => $this->row(5, 'a.example'), 6 => $this->row(6, 'b.example'));
        $asset = array('id' => '2', 'name' => 'Owner', 'field_name' => 'owner_name', 'type_id' => '2');
        $pdo = new RecordingPdo(array(
            'FROM ssl_cert_fields' => array(array($asset)),
            'FORCE INDEX (PRIMARY)' => array(array($this->row(5, 'a.example'), $this->row(6, 'b.example'))),
            'FROM ssl_cert_field_data' => array(array(array('ssl_id' => 6)))));

        $this->apply($pdo, $this->preview('UCF', $rows, array('values' => array('note' => '', 'date' => '', 'asset_id' => 2,
            'custom_value' => 'Ops'), 'asset' => $asset)));

        $this->assertStringContainsString('FOR UPDATE', $pdo->statementsWith('FROM ssl_cert_field_data')[0]['sql']);
        $inserts = $pdo->statementsWith('INSERT INTO ssl_cert_field_data');
        $this->assertCount(1, $inserts);
        $this->assertSame(5, $inserts[0]['params']['ssl_id']);
        $updates = $pdo->statementsWith('UPDATE ssl_cert_field_data');
        $this->assertCount(2, $updates);
        $this->assertStringContainsString('SET `owner_name` = :value', $updates[0]['sql']);
        $this->assertSame('Ops', $updates[0]['params']['value']);
    }

    // A delete, with the certificates the lock and the list's second match find ($now, every certificate as read then)
    private function delete(array $rows, array $locked, array $now, array $lines, $ascii = true)
    {
        $queue = new class {
            public $deleted = array();

            public function deleteStatus($ids)
            {
                $this->deleted = array_merge($this->deleted, $ids);
            }
        };
        $pdo = new RecordingPdo(array('FORCE INDEX (PRIMARY)' => array($locked), 'LEFT JOIN ssl_cert_types' => array($now)));
        $host_check = function () {
            return array('ok', '');
        };
        $result = (new SslBulk($pdo))->apply($this->preview('DD', $rows, array('list_lines' => $lines)), 1,
            '2026-11-26 12:00:00', '2026-11-26', $host_check, $queue, null, $ascii ? $this->ascii() : null);
        return array($result, $pdo, $queue);
    }

    public function testDeleteRemovesWhatTheEditPagesDeleteDoes()
    {
        $rows = array(5 => $this->row(5, 'a.example'));
        list($result, $pdo, $queue) = $this->delete($rows, array($this->row(5, 'a.example')),
            array($this->row(5, 'a.example'), $this->row(6, 'b.example')), array('A.example'));

        $this->assertSame(array('done', array('count' => 1)), $result);
        $this->assertSame(array(5), $pdo->statementsWith('DELETE FROM ssl_certs')[0]['params']);
        $this->assertSame(array(5), $pdo->statementsWith('DELETE FROM ssl_cert_field_data')[0]['params']);
        $this->assertSame(array(5), $queue->deleted);
        // The list is matched again after the certificates are locked, and before anything is deleted
        $this->assertLessThan($this->position($pdo, 'LEFT JOIN ssl_cert_types'), $this->position($pdo, 'FORCE INDEX (PRIMARY)'));
        $this->assertLessThan($this->position($pdo, 'DELETE FROM ssl_certs'), $this->position($pdo, 'LEFT JOIN ssl_cert_types'));
    }

    // The preview is the delete's confirm step, so a list that now matches another certificate (one added, or one
    // linked to a listed domain) deletes nothing, as does one whose shown certificate no longer matches
    public function testADeleteWhoseListMatchesSomethingElseNowDeletesNothing()
    {
        $rows = array(5 => $this->row(5, 'a.example', 9, 'example.com'));
        $locked = array($this->row(5, 'a.example', 9, 'example.com'));
        foreach (array('added' => array($this->row(5, 'a.example', 9, 'example.com'), $this->row(7, 'b.example', 9, 'example.com')),
                     'gone' => array()) as $case => $now) {
            list($result, $pdo, $queue) = $this->delete($rows, $locked, $now, array('example.com'));
            $this->assertSame(array('changed', array()), $result, $case);
            $this->assertSame(array(), $pdo->statementsWith('DELETE FROM'), $case);
            $this->assertSame(array(), $queue->deleted, $case);
            $this->assertSame('ROLLBACK', end($pdo->log)['sql'], $case);
        }
    }

    public function testADeleteWithoutTheMatcherOrTheLinesDeletesNothing()
    {
        $rows = array(5 => $this->row(5, 'a.example'));
        list($result, $pdo) = $this->delete($rows, array($this->row(5, 'a.example')), array($this->row(5, 'a.example')), array('a.example'), false);
        $this->assertSame('changed', $result[0]);
        $this->assertSame(array(), $pdo->statementsWith('DELETE FROM'));

        // A preview saved before the lines were kept
        $pdo = new RecordingPdo(array('FORCE INDEX (PRIMARY)' => array(array($this->row(5, 'a.example')))));
        $host_check = function () {
            return array('ok', '');
        };
        $result = (new SslBulk($pdo))->apply($this->preview('DD', $rows), 1, '2026-11-26 12:00:00', '2026-11-26',
            $host_check, null, null, $this->ascii());
        $this->assertSame('changed', $result[0]);
        $this->assertSame(array(), $pdo->statementsWith('DELETE FROM'));
    }

    // The delete's preview page: the lines kept with the preview, the matcher passed to Apply, and the confirm buttons
    public function testTheDeletePreviewIsItsConfirmStep()
    {
        $main = file_get_contents(dirname(__DIR__, 2) . '/bulk/ssl/main/index.php');
        $this->assertStringContainsString("'reasons' => \$reasons, 'sources' => \$sources, 'copies' => \$copies, 'list_lines' => \$lines);", $main);
        $this->assertStringContainsString('$host_check, $ssl_queue, null, $ascii);', $main);
        $this->assertStringContainsString("\$esc(\$action === 'DD' ? _('Cancel') : _('Go Back'))", $main);
        $this->assertStringContainsString("\$esc(\$action === 'DD' ? DomainMOD\\BulkDeleteConfirm::sslButton(\$count) : _('Apply'))", $main);
        // The warning stays on the form, and the preview's red box says what will be deleted
        $this->assertStringContainsString("Deleting these SSL certificates also deletes their custom field data.", $main);
        $this->assertStringContainsString("SSL certificates and their custom field data will be deleted. This can't be undone.", $main);
    }


    // ===== Change Order Expiry Date and Copy Order Expiry Date from a Custom Field (SSL order dates) =====

    // A RecordingPdo whose database has order dates (5.01.0, with both columns in their shape), plus $answers
    private function orderDatePdo(array $answers = array())
    {
        \DomainMOD\SslOrderDate::resetAvailable();
        return new RecordingPdo($answers + array(
            'SELECT db_version' => array(array(array('db_version' => '5.01.0'))),
            'INFORMATION_SCHEMA.COLUMNS' => array(array(
                array('ssl_certs', 'order_expiry_date', 'date', 'NO', "'1970-01-01'"),
                array('user_settings', 'display_ssl_order_expiry_date', 'tinyint(1)', 'NO', "'0'")))));
    }

    protected function tearDown(): void
    {
        \DomainMOD\SslOrderDate::resetAvailable();
    }

    public function testTheOrderDateActions()
    {
        $this->assertSame(array('order_expiry_date'), SslBulk::ACTION_FIELDS['COE']);
        $this->assertSame(array('order_expiry_date'), SslBulk::ACTION_FIELDS['COF']);
        $codes = array_keys(SslBulk::actionNames());
        $this->assertSame(array_search('CED', $codes) + 1, array_search('COE', $codes));
        $this->assertSame(array_search('COE', $codes) + 1, array_search('COF', $codes));
        $this->assertSame('Change Order Expiry Date', SslBulk::actionNames()['COE']);
        $this->assertSame('Copy Order Expiry Date from a Custom Field', SslBulk::actionNames()['COF']);
        // Offered only once the columns are there
        \DomainMOD\SslOrderDate::resetAvailable();
        $old = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.0.0')))));
        $this->assertFalse(SslBulk::isOffered('COE', $old));
        $this->assertFalse(SslBulk::isOffered('COF', $old));
        $this->assertTrue(SslBulk::isOffered('CED', $old));
        $this->assertFalse(SslBulk::isOffered('XX', $old));
        $this->assertTrue(SslBulk::isOffered('COF', $this->orderDatePdo()));
    }

    public function testCopyDatesSkipsWhatIsntAValidOrderDate()
    {
        $this->assertSame(array(1 => '2027-05-01', 2 => '', 3 => '', 4 => '', 5 => '', 6 => '', 7 => '9999-12-31'),
            SslBulk::copyDates(array(1 => '2027-05-01', 2 => '', 3 => '1970-01-01', 4 => '0000-00-00', 5 => null,
                6 => '2027-02-30', 7 => '9999-12-31')));
    }

    public function testTheOrderDateActionsCheckTheOrderDateAgain()
    {
        $previewed = $this->row(1, 'a.example', 10, null, array('order_expiry_date' => '2027-05-01'));
        $this->assertFalse(SslBulk::rowChanged('COE', $previewed, $previewed));
        $this->assertTrue(SslBulk::rowChanged('COE', $previewed, array('order_expiry_date' => '2028-05-01') + $previewed));
        $this->assertTrue(SslBulk::rowChanged('COF', $previewed, array('order_expiry_date' => '1970-01-01') + $previewed));
        $this->assertFalse(SslBulk::rowChanged('CPC', $previewed, array('order_expiry_date' => '2028-05-01') + $previewed));
        // A delete compares it too, and a preview made before the column was there never applies after
        $this->assertTrue(SslBulk::rowChanged('DD', $previewed, array('order_expiry_date' => '2028-05-01') + $previewed));
        $before = $this->row(1, 'a.example', 10);
        $this->assertTrue(SslBulk::rowChanged('DD', $before, $previewed));
        $this->assertFalse(SslBulk::rowChanged('DD', $before, $before));
    }

    private function orderPreview($action, array $rows, array $values, array $extra = array())
    {
        return $this->preview($action, $rows, array('values' => $values + array('note' => '', 'date' => '', 'asset_id' => 0,
            'custom_value' => '')) + $extra);
    }

    public function testChangeOrderExpiryDateSetsAndClears()
    {
        $rows = array(5 => $this->row(5, 'a.example', 0, null, array('order_expiry_date' => '1970-01-01')),
            6 => $this->row(6, 'b.example', 0, null, array('order_expiry_date' => '2026-01-01')));
        foreach (array('2027-05-01' => '2027-05-01', '' => '1970-01-01') as $date => $stored) {
            $pdo = $this->orderDatePdo(array('FORCE INDEX (PRIMARY)' => array(array_values($rows))));
            $result = $this->apply($pdo, $this->orderPreview('COE', $rows, array('date' => (string) $date)));
            $this->assertSame(array('done', array('count' => 2, 'no_fee' => 0)), $result);
            $updates = $pdo->statementsWith('UPDATE ssl_certs');
            $this->assertCount(2, $updates);
            foreach ($updates as $update) {
                $this->assertStringContainsString('order_expiry_date = :new_order_expiry', $update['sql']);
                $this->assertSame($stored, $update['params']['new_order_expiry']);
            }
            // The locking read selects the order date, so a change since the preview is noticed
            $this->assertStringContainsString('c.order_expiry_date', $pdo->statementsWith('FORCE INDEX (PRIMARY)')[0]['sql']);
            $this->assertSame('COMMIT', end($pdo->log)['sql']);
        }
    }

    public function testAnOrderDateChangedSinceThePreviewWritesNothing()
    {
        $rows = array(5 => $this->row(5, 'a.example', 0, null, array('order_expiry_date' => '1970-01-01')));
        $pdo = $this->orderDatePdo(array('FORCE INDEX (PRIMARY)' => array(array(
            $this->row(5, 'a.example', 0, null, array('order_expiry_date' => '2028-01-01'))))));
        $this->assertSame('changed', $this->apply($pdo, $this->orderPreview('COE', $rows, array('date' => '2027-05-01')))[0]);
        $this->assertCount(0, $pdo->statementsWith('UPDATE ssl_certs'));
    }

    // A posted action on a database without the columns (or after a restore took them away) writes nothing
    public function testTheOrderDateActionsWriteNothingWithoutTheColumns()
    {
        $rows = array(5 => $this->row(5, 'a.example'));
        foreach (array('COE', 'COF') as $action) {
            \DomainMOD\SslOrderDate::resetAvailable();
            $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
                'FORCE INDEX (PRIMARY)' => array(array($this->row(5, 'a.example')))));
            $this->assertSame(array('order_off', array()), $this->apply($pdo, $this->orderPreview($action, $rows, array('date' => '2027-05-01'))));
            $this->assertCount(0, $pdo->statementsWith('UPDATE ssl_certs'));
            $this->assertCount(0, $pdo->statementsWith('FORCE INDEX (PRIMARY)'));
        }
    }

    private function copyPreview(array $rows, array $sources, $note = '')
    {
        $asset = array('id' => '2', 'name' => 'Order Expiration', 'field_name' => 'order_expiration', 'type_id' => '4');
        return $this->orderPreview('COF', $rows, array('asset_id' => 2, 'note' => $note), array('asset' => $asset,
            'sources' => $sources, 'copies' => SslBulk::copyDates($sources)));
    }

    private function copyPdo(array $rows, array $values)
    {
        $asset = array('id' => '2', 'name' => 'Order Expiration', 'field_name' => 'order_expiration', 'type_id' => '4');
        return $this->orderDatePdo(array(
            'FROM ssl_cert_field_data' => array($values),
            'FROM ssl_cert_fields' => array(array($asset)),
            'FORCE INDEX (PRIMARY)' => array(array_values($rows))));
    }

    // Only the certificates with a valid date are written, given the note, and counted, and a skipped one is untouched
    public function testCopyWritesOnlyTheCertificatesWithADate()
    {
        $rows = array();
        foreach (array(5, 6, 7, 8) as $id) $rows[$id] = $this->row($id, $id . '.example', 0, null, array('order_expiry_date' => '1970-01-01'));
        $values = array(array('ssl_id' => 5, 'value' => '2027-05-01'), array('ssl_id' => 6, 'value' => '1970-01-01'),
            array('ssl_id' => 7, 'value' => '2028-02-29'));
        $sources = array(5 => '2027-05-01', 6 => '1970-01-01', 7 => '2028-02-29', 8 => null);
        $pdo = $this->copyPdo($rows, $values);

        $result = $this->apply($pdo, $this->copyPreview($rows, $sources, 'Copied'));

        $this->assertSame(array('done', array('count' => 2, 'no_fee' => 0)), $result);
        // The field is shared-locked before the certificates, and its values read under the locks
        $this->assertStringContainsString('LOCK IN SHARE MODE', $pdo->statementsWith('FROM ssl_cert_fields')[0]['sql']);
        $this->assertLessThan($this->position($pdo, 'FORCE INDEX (PRIMARY)'), $this->position($pdo, 'FROM ssl_cert_fields'));
        $this->assertStringContainsString('LOCK IN SHARE MODE', $pdo->statementsWith('FROM ssl_cert_field_data')[0]['sql']);
        $this->assertStringContainsString('SELECT ssl_id, `order_expiration` AS value', $pdo->statementsWith('FROM ssl_cert_field_data')[0]['sql']);
        $updates = $pdo->statementsWith('UPDATE ssl_certs');
        $this->assertSame(array(5, 7), array_column(array_column($updates, 'params'), 'id'));
        $this->assertSame(array('2027-05-01', '2028-02-29'), array_column(array_column($updates, 'params'), 'new_order_expiry'));
        $this->assertSame(array('Copied', 'Copied'), array_column(array_column($updates, 'params'), 'new_notes'));
        // The custom field isn't changed
        $this->assertCount(0, $pdo->statementsWith('UPDATE ssl_cert_field_data'));
    }

    // A source value changed since the preview (a blank field filled in, or a date changed) writes nothing
    public function testCopyWritesNothingWhenASourceValueChanged()
    {
        $rows = array(5 => $this->row(5, 'a.example', 0, null, array('order_expiry_date' => '1970-01-01')),
            6 => $this->row(6, 'b.example', 0, null, array('order_expiry_date' => '1970-01-01')));
        $sources = array(5 => '2027-05-01', 6 => null);
        foreach (array(array(array('ssl_id' => 5, 'value' => '2027-05-01'), array('ssl_id' => 6, 'value' => '2027-06-01')),
            array(array('ssl_id' => 5, 'value' => '2027-05-02'))) as $values) {
            $pdo = $this->copyPdo($rows, $values);
            $this->assertSame('changed', $this->apply($pdo, $this->copyPreview($rows, $sources))[0]);
            $this->assertCount(0, $pdo->statementsWith('UPDATE ssl_certs'));
        }
        // A preview without its sources never applies
        $pdo = $this->copyPdo($rows, array());
        $preview = $this->copyPreview($rows, $sources);
        unset($preview['sources']);
        $this->assertSame('changed', $this->apply($pdo, $preview)[0]);
    }

    // The field deleted (or no longer a Date field) since the preview is a stale choice, never a database error
    public function testCopyAfterTheFieldWasDeletedWritesNothing()
    {
        $rows = array(5 => $this->row(5, 'a.example', 0, null, array('order_expiry_date' => '1970-01-01')));
        $pdo = $this->orderDatePdo(array('FORCE INDEX (PRIMARY)' => array(array_values($rows))));
        $this->assertSame('gone', $this->apply($pdo, $this->copyPreview($rows, array(5 => '2027-05-01')))[0]);
        $this->assertCount(0, $pdo->statementsWith('FROM ssl_cert_field_data'));
        $this->assertStringContainsString('AND type_id = 4', $pdo->statementsWith('FROM ssl_cert_fields')[0]['sql']);
    }

    // The page: the order date box has its own name, a missing box is refused rather than read as a clear, and what
    // Apply will do is said from the saved value
    public function testTheOrderDatePagesWiring()
    {
        $main = file_get_contents(dirname(__DIR__, 2) . '/bulk/ssl/main/index.php');
        $this->assertStringContainsString("'order_date' => \$post[DomainMOD\\SslOrderDate::FIELD] ?? ''", $main);
        $this->assertStringContainsString("if (\$action === 'COE' && \$post && !array_key_exists(DomainMOD\\SslOrderDate::FIELD, \$post)) \$f['errors']['order_date'] = 'invalid';", $main);
        $this->assertStringContainsString("_('Clear the Order Expiry Date.')", $main);
        $this->assertStringContainsString("_('Set the Order Expiry Date to %s.')", $main);
        $this->assertStringContainsString("_('Skipped (no valid date)')", $main);
        $this->assertStringContainsString("_(\"The note is added at the top of the notes of each certificate that's updated.\")", $main);
        $this->assertStringContainsString("|| (\$order_action && !\$order_dates_available && !in_array(\$step, array('apply', 'back'), true))", $main);
        $menu = file_get_contents(dirname(__DIR__, 2) . '/bulk/ssl/index.php');
        $this->assertStringContainsString('if (!DomainMOD\\SslBulk::isOffered($code, $pdo)) continue;', $menu);
        $this->assertStringContainsString('if (!DomainMOD\\SslBulk::isOffered($action, $pdo) || ($action === \'RF\' && !$refresh_on)) {', $menu);
    }

} //@formatter:on
