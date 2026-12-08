<?php
/**
 * /tests/Unit/TranslationTidyTest.php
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

use DomainMOD\SecretKey;
use DomainMOD\Sso;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * The smaller translation items from 5.0.0's step [D] (5.01.0 small fixes 3): messages with a fixed number in them go
 * through ngettext, so a language whose words change with the number can say it right, the clauses and table words
 * that stand on their own have TRANSLATORS comments, two messages whose pronouns pointed into the message before them
 * now say what they mean, and "Host / Label" is one message rather than two joined with a slash.
 */
class TranslationTidyTest extends TestCase
{
    private function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    public static function plurals()
    {
        return array(
            array('classes/DomainMOD/AtRiskSummary.php', 'Of the at-risk domains expiring in the next %1$s days, %2$s.'),
            array('classes/DomainMOD/AtRiskSummary.php', "It doesn\\'t expire in the next %s days."),
            array('classes/DomainMOD/AtRiskSummary.php', 'None of them expire in the next %s days.'),
            array('classes/DomainMOD/AtRiskSummary.php', 'It expires in the next %s days.'),
            array('classes/DomainMOD/AtRiskSummary.php', 'All of them expire in the next %s days.'),
            array('reporting/index.php', 'no renewals in the next %s days'),
            array('reporting/index.php', "What's overdue or needs attention in the next %s days, and hosting renewals to confirm"),
            array('reporting/index.php', "What's overdue or needs attention in the next %s days"),
            array('reporting/index.php', 'What renewals will cost, month by month, and in the next %s days'),
            array('classes/DomainMOD/SslBulk.php', 'The list has more than %s lines. Please split it and update each part on its own.'),
            // Counts before a plural noun in messages added for 5.01.0, moved to ngettext before translation
            array('_includes/notifications/send-test.inc.php', 'Please wait %s seconds between tests.'),
            array('classes/DomainMOD/NotifyPage.php', 'Please wait %s seconds, and then save again.'),
            array('classes/DomainMOD/RedirectCheck.php', 'The site redirected %s times without leaving its own names.'),
            array('classes/DomainMOD/RedirectCheck.php', 'The address is longer than %s characters.'),
            array('reporting/domains/profit-loss.php', 'The chart covers at most %s months. Choose By Year or a shorter date range to see it.'),
            array('admin/settings/index.php', 'Enter a host name of at most %d characters.'),
            array('classes/DomainMOD/OutboundGuard.php', 'Enter a host name of at most %d characters.'),
            array('classes/DomainMOD/DomainInvesting.php', 'The name can be up to %s characters long.'),
            array('classes/DomainMOD/DomainInvesting.php', 'The URL can be up to %s characters long.'),
            array('classes/DomainMOD/SubdomainBulk.php', 'The list has more than %s lines. Please split it and add each part on its own.'),
            array('domains/for-sale.php', 'This can be up to %s characters long.'),
            array('search/index.php', 'Search for %s characters or fewer.'),
            array('classes/DomainMOD/CombinedRenewalReport.php', 'Renewals that have passed or are due in the next %s days'),
            array('reporting/ssl/at-risk.php', 'Its order has ended or ends within %s days'),
            array('reporting/ssl/at-risk.php', 'Expires in the next %s days'),
            array('reporting/ssl/upcoming-renewals.php', 'Overdue SSL certificates and SSL certificates expiring in the next %s days'),
            array('reporting/ssl/upcoming-renewals.php', 'No live SSL certificates are overdue or expire in the next %s days.'),
            array('reporting/ssl/upcoming-renewals.php', 'Show the next %s days'),
            array('reporting/ssl/upcoming-renewals.php', 'Overdue SSL certificates and SSL certificates due for renewal in the next %s days'),
            array('reporting/ssl/upcoming-renewals.php', 'No live SSL certificates are overdue or due for renewal in the next %s days.'),
            array('classes/DomainMOD/SslBulk.php', 'A line is longer than %s characters. Please check the list.'),
            array('classes/DomainMOD/SslBulk.php', 'This can be at most %s characters.'),
            array('classes/DomainMOD/SslBulk.php', 'Only live certificates, and Expired ones whose expiry date or order expiry date is on or after the date %s days ago, are checked.'),
            array('classes/DomainMOD/SslBulk.php', 'Only live certificates, and Expired ones with an expiry date on or after the date %s days ago, are checked.'),
            array('classes/DomainMOD/Subdomains.php', 'A subdomain can be up to %s characters long.'),
            array('admin/sso/index.php', 'Choose between %1$s and %2$s hours.'),
            array('admin/sso/index.php', 'This can be at most %s characters, without emoji.'),
            array('classes/DomainMOD/ForSalePublish.php', 'This can be at most %s characters, without emoji.'),
            // The limits written into messages (5.01.0 small fixes 5), now placeholders filled from the code's constants
            array('admin/sso/index.php', 'Enter the issuer as an https:// address of at most %s characters.'),
            array('admin/sso/index.php', "The client secret can be at most %1\\\$s characters, without emoji, and can't start with %2\\\$s."),
            array('admin/sso/index.php', "The provider's signing keys are more than %s hours old or can't be used, so sign-ins through it are refused until they're refreshed. Check that the provider can be reached, then save this page."),
            array('classes/DomainMOD/Sso.php', "The provider's signing keys are more than %s hours old or can't be used, so sign-ins through it are refused until they're refreshed. Users who have password sign-in can still sign in with a password."),
            array('admin/users/edit.php', "Give this address to the user yourself, such as by email or chat. It works once, for %1\$s hours, and links the %2\$s account they sign in with. It won\\'t be shown again."),
            array('admin/users/edit.php', "Give this address to the user yourself, such as by email or chat. It works once, for %s hours, and links the provider account they sign in with. It won\\'t be shown again."),
            array('classes/DomainMOD/SecretKey.php', 'Set (key ID %1$s), shorter than %2$s characters'),
            array('classes/DomainMOD/ForSalePublish.php', "The password can be at most %1\\\$s characters, without emoji or line breaks, and can't start with %2\\\$s."),
            // The other numbers written into messages (5.01.0 small fixes 7)
            array('admin/notifications/edit.php', 'Notification channel %1$s is resuming. Alerts from the last %2$s days that are still waiting go out on the next runs.'),
            array('settings/notifications/edit.php', 'Notification channel %1$s is resuming. Alerts from the last %2$s days that are still waiting go out on the next runs.'),
            array('classes/DomainMOD/Email.php', 'The service kept asking DomainMOD to slow down for %s days, so alerts to it are paused.'),
            array('classes/DomainMOD/Email.php', 'Sending to it failed several times in a row for more than %s hours, so alerts to it are paused.'),
            array('classes/DomainMOD/Email.php', 'Check the channel, fix what stopped it, and then click Resume on its Notifications page. Alerts from the last %s days that are still waiting go out on the next runs after you click Resume.'),
            array('classes/DomainMOD/NotifyPage.php', 'Paused: the service kept asking DomainMOD to slow down for %s days.'),
            array('classes/DomainMOD/NotifyPage.php', 'Paused: sending failed several times in a row for more than %s hours.'),
            array('classes/DomainMOD/NotifyPage.php', 'Enter a name of up to %s characters.'),
            array('classes/DomainMOD/NotifyServices.php', 'Enter a channel name of up to %s characters.'),
            array('classes/DomainMOD/NotifyServices.php', 'Enter a topic of up to %s characters.'),
            array('settings/security/index.php', 'Devices you chose to remember skip the code step for %s days. This makes every one of them ask for a code again.'),
            array('classes/DomainMOD/DomainHealth.php', 'It expires within %s days and auto-renewal is off.'),
            array('classes/DomainMOD/DomainHealth.php', "A linked SSL certificate expires within %s days, or isn't trusted."),
            array('classes/DomainMOD/WatchCheck.php', "A change was found. It will be checked again in %s minutes before it\\'s recorded."),
            array('classes/DomainMOD/DomainLedger.php', 'Please choose a term of 1 to %s years.'),
            array('classes/DomainMOD/DomainLedger.php', "A renewal was entered in the last %s days. If this is a second payment, use Add Entry on the domain's page."),
            array('classes/DomainMOD/SslQueue.php', "This hostname is longer than the %s characters an SSL certificate\\'s Host / Label can hold."),
            array('admin/users/add.php', 'The username can be at most %s characters.'),
            array('admin/users/add.php', 'The email address can be at most %s characters.'),
            array('settings/profile/index.php', 'The email address can be at most %s characters.'),
        );
    }

    // The old messages, with their numbers written in, are gone from every file that had them
    public static function writtenInNumbers()
    {
        return array(
            array('admin/sso/index.php', 'at most 255 characters'),
            array('admin/sso/index.php', 'at most 1,000 characters'),
            array('admin/sso/index.php', 'more than 24 hours old'),
            array('classes/DomainMOD/Sso.php', 'more than 24 hours old'),
            array('admin/users/edit.php', 'for 24 hours'),
            array('classes/DomainMOD/SecretKey.php', 'shorter than 32 characters'),
            array('classes/DomainMOD/ForSalePublish.php', 'at most 1,000 characters'),
            array('admin/notifications/edit.php', 'the last 7 days'),
            array('settings/notifications/edit.php', 'the last 7 days'),
            array('classes/DomainMOD/Email.php', 'for 7 days'),
            array('classes/DomainMOD/Email.php', 'more than 24 hours'),
            array('classes/DomainMOD/Email.php', 'the last 7 days'),
            array('classes/DomainMOD/NotifyPage.php', 'for 7 days'),
            array('classes/DomainMOD/NotifyPage.php', 'more than 24 hours'),
            array('classes/DomainMOD/NotifyPage.php', 'up to 100 characters'),
            array('classes/DomainMOD/NotifyServices.php', 'up to 60 characters'),
            array('settings/security/index.php', 'for 30 days'),
            array('classes/DomainMOD/DomainHealth.php', 'within 30 days and auto-renewal'),
            array('classes/DomainMOD/DomainHealth.php', '"A linked SSL certificate expires within 30 days'),
            array('classes/DomainMOD/WatchCheck.php', 'in 15 minutes'),
            array('classes/DomainMOD/LiveDns.php', 'more than 100 entries'),
            array('classes/DomainMOD/DomainLedger.php', '1 to 10 years'),
            array('classes/DomainMOD/DomainLedger.php', 'the last 60 days'),
            array('classes/DomainMOD/SslQueue.php', 'the 100 characters'),
            array('reporting/costs.php', 'shows the 12 months'),
            array('reporting/costs.php', 'at most 36 months'),
            array('reporting/hosting/costs.php', 'shows the 12 months'),
            array('admin/users/add.php', 'at most 30 characters'),
            array('admin/users/add.php', 'at most 100 characters'),
            array('settings/profile/index.php', 'at most 100 characters'),
        );
    }

    #[DataProvider('writtenInNumbers')]
    public function testNoLimitIsWrittenIntoTheMessage($file, $text)
    {
        $this->assertStringNotContainsString($text, $this->source($file));
    }

    /*
     * In a double-quoted string, PHP reads %1$s's "$s" as a variable, so the message loses its placeholder (and sprintf
     * can stop with an error): a positional placeholder there is written %1\$s. Checked in every PHP file, by PHP's own
     * tokenizer, which gives the text before such a variable as its own token.
     */
    public function testNoPositionalPlaceholderIsReadAsAVariable()
    {
        $root = dirname(__DIR__, 2);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $checked = 0;
        foreach ($iterator as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if (substr($path, -4) !== '.php' || preg_match('#^(vendor|\.data|\.git|temp|node_modules)/#', $path)
                || in_array($path, array('test.php', 'modules/test.php'), true)) continue;
            $tokens = token_get_all(file_get_contents($file->getPathname()));
            foreach ($tokens as $i => $token) {
                if (!is_array($token) || $token[0] !== T_VARIABLE || !isset($tokens[$i - 1]) || !is_array($tokens[$i - 1])) continue;
                if ($tokens[$i - 1][0] !== T_ENCAPSED_AND_WHITESPACE) continue;
                $this->assertDoesNotMatchRegularExpression('/%\d+$/', $tokens[$i - 1][1], $path . ' line ' . $token[2]);
            }
            $checked++;
        }
        $this->assertGreaterThan(500, $checked);
    }

    // Each of these plural messages has its translator note on the line just above the call, with no other gettext call
    // between them, as xgettext needs to attach a TRANSLATORS comment (another call between takes the comment)
    public function testEachNumberMessageHasItsTranslatorNote()
    {
        $messages = array(
            array('admin/sso/index.php', 'Enter the issuer as an https:// address of at most %s character.'),
            array('admin/sso/index.php', 'The client secret can be at most %1\\$s character'),
            array('admin/sso/index.php', "The provider's signing keys are more than %s hour old"),
            array('classes/DomainMOD/Sso.php', "The provider's signing keys are more than %s hour old"),
            array('admin/users/edit.php', 'It works once, for %1$s hour, and links the %2$s account'),
            array('admin/users/edit.php', 'It works once, for %s hour, and links the provider account'),
            // As text and as HTML
            array('classes/DomainMOD/SecretKey.php', 'Set (key ID %1$s), shorter than %2$s character', 2),
            array('classes/DomainMOD/ForSalePublish.php', 'The password can be at most %1\\$s character'),
            array('admin/notifications/edit.php', 'Notification channel %1$s is resuming. Alerts from the last %2$s day '),
            array('settings/notifications/edit.php', 'Notification channel %1$s is resuming. Alerts from the last %2$s day '),
            array('classes/DomainMOD/Email.php', 'The service kept asking DomainMOD to slow down for %s day,'),
            array('classes/DomainMOD/Email.php', 'Sending to it failed several times in a row for more than %s hour,'),
            array('classes/DomainMOD/Email.php', 'Alerts from the last %s day that'),
            array('classes/DomainMOD/NotifyPage.php', 'Paused: the service kept asking DomainMOD to slow down for %s day.'),
            array('classes/DomainMOD/NotifyPage.php', 'Paused: sending failed several times in a row for more than %s hour.'),
            array('classes/DomainMOD/NotifyPage.php', 'Enter a name of up to %s character.'),
            array('classes/DomainMOD/NotifyServices.php', 'Enter a channel name of up to %s character.'),
            array('classes/DomainMOD/NotifyServices.php', 'Enter a topic of up to %s character.'),
            array('settings/security/index.php', 'Devices you chose to remember skip the code step for %s day.'),
            array('classes/DomainMOD/DomainHealth.php', 'It expires within %s day and'),
            array('classes/DomainMOD/DomainHealth.php', 'A linked SSL certificate expires within %s day,'),
            array('classes/DomainMOD/WatchCheck.php', 'It will be checked again in %s minute before'),
            array('classes/DomainMOD/LiveDns.php', 'The answer had more than %1$s entry,'),
            array('classes/DomainMOD/DomainLedger.php', 'Please choose a term of 1 to %s year.'),
            array('classes/DomainMOD/DomainLedger.php', 'A renewal was entered in the last %s day.'),
            array('classes/DomainMOD/SslQueue.php', 'This hostname is longer than the %s character '),
            array('reporting/costs.php', 'The date range can be at most %s month.'),
            array('reporting/costs.php', 'The report shows the %s month starting this month instead.'),
            array('reporting/hosting/costs.php', 'The date range can be at most %s month.'),
            array('reporting/hosting/costs.php', 'The report shows the %s month starting this month instead.'),
            array('reporting/costs.php', 'The range is at most %s month.'),
            array('reporting/costs.php', 'The report shows the %s month starting this month by default.'),
        );
        foreach ($messages as $message) {
            list($file, $text) = $message;
            $count = $message[2] ?? 1;
            $tokens = token_get_all($this->source($file));
            $found = 0;
            foreach ($tokens as $i => $token) {
                if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'ngettext') continue;
                $k = $i + 1;
                while (isset($tokens[$k]) && ($tokens[$k] === '(' || (is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE))) $k++;
                $first = $tokens[$k] ?? null;
                if (!is_array($first) || $first[0] !== T_CONSTANT_ENCAPSED_STRING || strpos($first[1], $text) === false) continue;
                $found++;
                $j = $i - 1;
                while ($j > 0 && !(is_array($tokens[$j]) && $tokens[$j][0] === T_COMMENT)) {
                    $this->assertFalse(is_array($tokens[$j]) && $tokens[$j][0] === T_STRING
                        && in_array($tokens[$j][1], array('_', 'gettext', 'ngettext'), true), $file . ': another call first, ' . $text);
                    $j--;
                }
                $this->assertStringStartsWith('// TRANSLATORS:', $tokens[$j][1], $file . ': ' . $text);
                $this->assertSame($token[2] - 1, $tokens[$j][2], $file . ': the note is on the line above, ' . $text);
            }
            $this->assertSame($count, $found, $file . ': ' . $text);
        }
    }

    // The numbers come from the constants the checks themselves use
    public function testTheLimitsComeFromTheConstants()
    {
        $sso = $this->source('admin/sso/index.php');
        $this->assertStringContainsString("'Enter the issuer as an https:// address of at most %s characters.', DomainMOD\\Sso::ISSUER_MAX), DomainMOD\\Sso::ISSUER_MAX));", $sso);
        $this->assertStringContainsString("number_format(DomainMOD\\Sso::SECRET_MAX), '&lt;enc1&gt;'));", $sso);
        $this->assertStringContainsString('$stale_hours = intdiv(DomainMOD\\Sso::CACHE_MAX_AGE, 3600);', $sso);
        $this->assertStringContainsString('$stale_hours = intdiv(self::CACHE_MAX_AGE, 3600);', $this->source('classes/DomainMOD/Sso.php'));
        $this->assertStringContainsString('$link_code_hours = intdiv(DomainMOD\\Sso::LINK_CODE_SECONDS, 3600);', $this->source('admin/users/edit.php'));
        $this->assertStringContainsString("number_format(self::MAX_PASSWORD), '&lt;enc1&gt;');", $this->source('classes/DomainMOD/ForSalePublish.php'));
        $this->assertSame(24, intdiv(Sso::CACHE_MAX_AGE, 3600));
        $this->assertSame(24, intdiv(Sso::LINK_CODE_SECONDS, 3600));
        // 5.01.0 small fixes 7: the other numbers, each from the constant its check uses, which still reads as before
        $this->assertSame(array(7, 24, 7), array(\DomainMOD\Notify::BACKLOG_DAYS, \DomainMOD\Notify::PAUSE_HOURS, \DomainMOD\Notify::RESUME_DAYS));
        $this->assertSame(array(30, 30, 15, 100, 10, 60, 100), array(\DomainMOD\TwoFactor::REMEMBER_DAYS, \DomainMOD\Reporting::AT_RISK_DAYS,
            intdiv(\DomainMOD\WatchCheck::CONFIRM_GAP, 60), \DomainMOD\LiveDns::SET_CAP, \DomainMOD\DomainLedger::MAX_YEARS,
            \DomainMOD\DomainLedger::RECENT_DAYS, \DomainMOD\SslQueue::MAX_NAME_LENGTH));
        $this->assertSame(array(60, 100, 30, 100), array(\DomainMOD\NotifyServices::ZULIP_NAME_MAX, \DomainMOD\NotifyPage::MAX_NAME,
            \DomainMOD\User::MAX_USERNAME, \DomainMOD\User::MAX_EMAIL));
        $this->assertSame(array(36, 12), array(\DomainMOD\HostingReport::MAX_RANGE_MONTHS, \DomainMOD\HostingReport::DEFAULT_RANGE_MONTHS));
        foreach (array('$too_long($new_username, DomainMOD\\User::MAX_USERNAME)', '$too_long($new_email_address, DomainMOD\\User::MAX_EMAIL)') as $check) {
            $this->assertStringContainsString($check, $this->source('admin/users/add.php'));
            $this->assertStringContainsString($check, $this->source('admin/users/edit.php'));
        }
        $this->assertStringContainsString("mb_strlen(\$new_email_address, 'UTF-8') > DomainMOD\\User::MAX_EMAIL", $this->source('settings/profile/index.php'));
        $this->assertStringContainsString("'UTF-8') > self::MAX_NAME", $this->source('classes/DomainMOD/NotifyPage.php'));
        $this->assertSame(2, substr_count($this->source('classes/DomainMOD/NotifyServices.php'), '> self::ZULIP_NAME_MAX'));
        // The MFA key's status, as text and as HTML, still reads as it did, with the id isolated in the HTML
        $counts = array('encrypted' => 0, 'raw' => 0, 'unreadable' => 0, 'damaged' => 0, 'fine' => 1);
        $this->assertSame('Set (key ID ' . SecretKey::idOf('short') . '), shorter than ' . SecretKey::MIN_LENGTH . ' characters',
            SecretKey::statusText($counts, 'short'));
        $this->assertSame('Set (key ID <bdi dir="ltr">' . SecretKey::idOf('short') . '</bdi>), shorter than ' . SecretKey::MIN_LENGTH . ' characters',
            SecretKey::statusHtml($counts, 'short'));
        $this->assertSame(0, substr_count(SecretKey::statusHtml($counts, str_repeat('k', SecretKey::MIN_LENGTH)), 'shorter than'));
    }

    #[DataProvider('plurals')]
    public function testAFixedNumberGoesThroughNgettext($file, $plural)
    {
        $source = $this->source($file);
        $this->assertStringNotContainsString("_('" . $plural . "')", $source);
        $this->assertStringNotContainsString('_("' . $plural . '")', $source);
        // The plural is ngettext's second message, after its singular
        $unit = $this->lastUnit($plural);
        $singular = substr_replace($plural, substr($unit, 0, -1), strrpos($plural, $unit), strlen($unit));
        // The whole message, with its closing quote, so one message that starts another isn't taken for it
        $this->assertSame(1, preg_match('/[\'"]' . preg_quote($plural, '/') . '[\'"],\s*/', $source, $match, PREG_OFFSET_CAPTURE));
        $at = $match[0][1] + 1;
        $call = strrpos(substr($source, 0, $at), 'ngettext(');
        $this->assertNotFalse($call);
        $this->assertStringContainsString($singular, substr($source, $call, $at - $call));
        // The count is a number the message shows (a variable or constant sprintf is given too), never a literal
        $rest = substr($source, $match[0][1] + strlen($match[0][0]));
        $this->assertSame(1, preg_match('/^(\(int\) )?(\$\w+|[\w\\\\]+::\w+)\),/', $rest, $count), $plural);
        $this->assertStringContainsString($count[2], substr($rest, strlen($count[0]), strpos($rest, ');') - strlen($count[0])), $plural);
        // Its comment says what the number is
        $this->assertMatchesRegularExpression('#TRANSLATORS: [^\n]*(number of|in hours)#', substr($source, max(0, $call - 300), 300));
    }

    // Messages with the number's word in them twice, whose singular changes only the first (see plurals() for the rest),
    // and the report range's messages, whose two numbers are in sentences of their own
    public function testTheTwoNumberMessagesGoThroughNgettext()
    {
        $messages = array(
            array('classes/DomainMOD/LiveDns.php', 'The answer had more than %1$s entry, so only the first %1$s was kept.',
                'The answer had more than %1$s entries, so only the first %1$s were kept.', 'self::SET_CAP'),
            array('reporting/ssl/at-risk.php', "SSL certificates whose installed certificate expires, or whose order ends, in the next %1\$s day, plus any past either date. This report always looks %1\$s day ahead, separately from the Expiration Days setting (currently %2\$s) that the Dashboard and the reminder emails use. DomainMOD doesn\\'t record whether a certificate renews itself, so every certificate in the window is listed.",
                "SSL certificates whose installed certificate expires, or whose order ends, in the next %1\$s days, plus any past either date. This report always looks %1\$s days ahead, separately from the Expiration Days setting (currently %2\$s) that the Dashboard and the reminder emails use. DomainMOD doesn\\'t record whether a certificate renews itself, so every certificate in the window is listed.",
                '$risk_days'),
            array('reporting/ssl/at-risk.php', "SSL certificates expiring in the next %1\$s day, plus any past their expiry date. This report always looks %1\$s day ahead, separately from the Expiration Days setting (currently %2\$s) that the Dashboard and the reminder emails use. DomainMOD doesn\\'t record whether a certificate renews itself, so every certificate in the window is listed.",
                "SSL certificates expiring in the next %1\$s days, plus any past their expiry date. This report always looks %1\$s days ahead, separately from the Expiration Days setting (currently %2\$s) that the Dashboard and the reminder emails use. DomainMOD doesn\\'t record whether a certificate renews itself, so every certificate in the window is listed.",
                '$risk_days'),
            // Each count gets its own sentence, so each picks its own plural form
            array('reporting/costs.php', 'The date range can be at most %s month.', 'The date range can be at most %s months.',
                'DomainMOD\\HostingReport::MAX_RANGE_MONTHS'),
            array('reporting/costs.php', 'The report shows the %s month starting this month instead.',
                'The report shows the %s months starting this month instead.', 'DomainMOD\\HostingReport::DEFAULT_RANGE_MONTHS'),
            array('reporting/hosting/costs.php', 'The date range can be at most %s month.', 'The date range can be at most %s months.',
                'DomainMOD\\HostingReport::MAX_RANGE_MONTHS'),
            array('reporting/hosting/costs.php', 'The report shows the %s month starting this month instead.',
                'The report shows the %s months starting this month instead.', 'DomainMOD\\HostingReport::DEFAULT_RANGE_MONTHS'),
            array('reporting/costs.php', 'The range is at most %s month.', 'The range is at most %s months.',
                'DomainMOD\\HostingReport::MAX_RANGE_MONTHS'),
            array('reporting/costs.php', 'The report shows the %s month starting this month by default.',
                'The report shows the %s months starting this month by default.',
                'DomainMOD\\HostingReport::DEFAULT_RANGE_MONTHS'),
        );
        foreach ($messages as $message) {
            list($file, $singular, $plural, $count) = $message;
            $this->assertMatchesRegularExpression('/ngettext\(' . preg_quote("'" . $singular . "'", '/') . ',\s*' . preg_quote("'" . $plural . "'", '/')
                . ',\s*' . preg_quote($count, '/') . '\)/', $this->source($file), $file);
        }
    }

    // A channel's reminder days in the list: one day goes through ngettext with its number, and a list of days, which
    // has no single count, keeps its own message
    public function testTheRemindersLabelCountsOneDay()
    {
        $source = $this->source('classes/DomainMOD/NotifyPage.php');
        $this->assertStringContainsString("// TRANSLATORS: %s is a number of days, such as 30\n                \$parts[] = sprintf(ngettext('Reminders (%s day)', 'Reminders (%s days)', \$offset), \$offset);", $source);
        $this->assertStringContainsString("// TRANSLATORS: %s is a list of numbers of days, such as 30, 7, 1.\n                \$parts[] = sprintf(_('Reminders (%s days)'), implode(', ', \$offsets));", $source);
    }

    private function lastUnit($text)
    {
        preg_match_all('/days|characters|lines|hours|minutes|entries|years|months|seconds|times/', $text, $m);
        return end($m[0]);
    }

    public function testTheClausesAndRolesHaveComments()
    {
        $summary = $this->source('classes/DomainMOD/AtRiskSummary.php');
        foreach (array("_('all have auto-renewal off')", "_('all have the transfer lock off')") as $clause) {
            $at = strpos($summary, $clause);
            $this->assertNotFalse($at);
            $this->assertStringContainsString('TRANSLATORS: A clause in the list that goes into', substr($summary, $at - 300, 300));
        }
        $mfa = $this->source('admin/mfa-key/index.php');
        foreach (array("_('in use')", "_('encryption stopped with it')", "_('from a restored backup')", "_('used before')") as $role) {
            $at = strpos($mfa, $role);
            $this->assertNotFalse($at);
            // The comment is on the line just before the message's own line
            $line = strrpos(substr($mfa, 0, $at), "\n");
            $previous = strrpos(substr($mfa, 0, $line), "\n");
            $this->assertStringContainsString("// TRANSLATORS: A key's role in the MFA Key page's key history table", substr($mfa, $previous, $line - $previous));
        }
    }

    public function testThePronounsSayWhatTheyMean()
    {
        $this->assertStringContainsString("_(\"A new key won't open the encrypted MFA secrets.\")", $this->source('classes/DomainMOD/SecretKey.php'));
        $this->assertStringContainsString("_(\"Don't make a new key, since it won't open the encrypted values. ", $this->source('classes/DomainMOD/SecretKey.php'));
        $this->assertStringNotContainsString("won't open them", $this->source('classes/DomainMOD/SecretKey.php'));
        $report = $this->source('_includes/layout/cost-report.inc.php');
        $this->assertStringContainsString("_('The linked lists also show items without a fee or a conversion rate.')", $report);
        $this->assertStringNotContainsString('also show items without them', $report);
    }

    public function testHostAndLabelIsOneMessage()
    {
        $root = dirname(__DIR__, 2);
        $files = array('bulk/ssl/main/index.php', 'ssl/add.php', 'ssl/edit.php', 'ssl/index.php', 'classes/DomainMOD/ChangeHistoryListColumns.php');
        foreach ($files as $file) $this->assertStringContainsString("_('Host / Label')", $this->source($file), $file);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            // Local scratch files for trying out classes by hand, which git ignores (as in DemoModeTest), are left out
            if (substr($path, -4) !== '.php' || preg_match('#^(vendor|\.data|tests|\.git|temp|node_modules)/#', $path)
                || in_array($path, array('test.php', 'modules/test.php'), true)) continue;
            $this->assertStringNotContainsString("_('Host') . ' / ' . _('Label')", file_get_contents($file->getPathname()), $path);
        }
    }

} //@formatter:on
