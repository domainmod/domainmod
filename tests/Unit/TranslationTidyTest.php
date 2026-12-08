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
            array('classes/DomainMOD/SslBulk.php', 'A line is longer than %s characters. Please check the list.'),
            array('classes/DomainMOD/SslBulk.php', 'This can be at most %s characters.'),
            array('classes/DomainMOD/SslBulk.php', 'Only live certificates, and Expired ones whose expiry date or order expiry date is on or after the date %s days ago, are checked.'),
            array('classes/DomainMOD/SslBulk.php', 'Only live certificates, and Expired ones with an expiry date on or after the date %s days ago, are checked.'),
            array('classes/DomainMOD/Subdomains.php', 'A subdomain can be up to %s characters long.'),
            array('admin/sso/index.php', 'Choose between %1$s and %2$s hours.'),
            array('admin/sso/index.php', 'This can be at most %s characters, without emoji.'),
            array('classes/DomainMOD/ForSalePublish.php', 'This can be at most %s characters, without emoji.'),
        );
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

    private function lastUnit($text)
    {
        preg_match_all('/days|characters|lines|hours/', $text, $m);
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
