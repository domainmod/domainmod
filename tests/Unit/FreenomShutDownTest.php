<?php
/**
 * /tests/Unit/FreenomShutDownTest.php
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

use DomainMOD\DomainRefresh;
use DomainMOD\Freenom;
use DomainMOD\Log;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\TestCase;

/*
 * Freenom's API has shut down (its calls time out and its documentation redirects), so from 5.01.0 nothing calls it:
 * the Domain Queue finishes Freenom lists and domains instead of retrying them (DomainQueueLastErrorTest), Add to Queue
 * refuses a Freenom account, Refresh uses public data, and the registrar and registrar account pages say why. Freenom
 * stays in the database for now, and the integration is removed in a later release.
 */
class FreenomShutDownTest extends TestCase
{
    public function testOnlyFreenomsApiIsShutDown()
    {
        $this->assertTrue(Freenom::isShutDown('Freenom'));
        foreach (array('', 'freenom', 'Namecheap', 'RDAP', null) as $api_name) {
            $this->assertFalse(Freenom::isShutDown($api_name), var_export($api_name, true));
        }
    }

    public function testTheClassNeverCallsTheApi()
    {
        $log = $this->createMock(Log::class);
        $log->expects($this->exactly(3))->method('warning')->with(Freenom::SHUT_DOWN_LOG);
        $freenom = Instance::withoutConstructor(Freenom::class, array('log' => $log));

        // each fails as a list or domain the API didn't answer for, and the class has no way left to send a request
        $this->assertSame(array('', ''), $freenom->getDomainList('user@example.com', 'password'));
        $this->assertSame(array('', array(), '', ''), $freenom->getFullInfo('user@example.com', 'password', 'example.tk'));
        $this->assertSame('', $freenom->apiCall('https://api.freenom.com/v2/domain/list'));
        $this->assertDoesNotMatchRegularExpression('/curl_|HttpClient|Remote|file_get_contents|fsockopen|stream_socket/', self::source('classes/DomainMOD/Freenom.php'));
    }

    public function testTheMessages()
    {
        $this->assertSame("Freenom's API has shut down, so Freenom domains can't be imported through it, and their details are updated from public RDAP and WHOIS data only.", Freenom::shutDownNote());
        $this->assertSame("Freenom's API has shut down, so nothing was added to the queue.", Freenom::queueRefusal());
        $this->assertSame("Freenom's API has shut down", Freenom::queueReason());
        $this->assertSame("Freenom's API has shut down, so public RDAP and WHOIS data was used instead.", Freenom::refreshLine());
    }

    // Refresh never offers Freenom's API, and uses public data with its own line, before any credential check
    public function testRefreshUsesPublicData()
    {
        $refresh = new class extends DomainRefresh {
            public $row;

            public function __construct()
            {
            }

            protected function getDomainRow($domain_id, $lock)
            {
                return $this->row;
            }

            protected function hasUnreadableCredentials($row, $api_name)
            {
                return false;
            }

            protected function hasCredentials($row, $api_name)
            {
                return true;
            }
        };
        $refresh->row = (object) array('api_registrar_name' => 'Freenom');
        $this->assertSame('', $refresh->registrarApiName(1));
        $refresh->row = (object) array('api_registrar_name' => 'Namecheap');
        $this->assertSame('Namecheap', $refresh->registrarApiName(1));

        $source = self::source('classes/DomainMOD/DomainRefresh.php');
        $branch = strpos($source, "} elseif (Freenom::isShutDown(\$api_name)) {\n\n                // Freenom's API has shut down, so it isn't asked (see Freenom::isShutDown())\n                \$fallback_lines[] = Freenom::refreshLine();");
        $this->assertNotFalse($branch);
        $this->assertLessThan(strpos($source, '} elseif ($this->hasUnreadableCredentials($row, $api_name)) {'), $branch);
    }

    // Add to Queue's second step refuses a Freenom account in the first of its POST branches, before any that queue, and
    // says why on the page
    public function testAddToQueueRefusesAFreenomAccount()
    {
        $source = self::source('queue/add/step-two/index.php');
        $refusal = strpos($source, "if (\$_SERVER['REQUEST_METHOD'] == 'POST' && DomainMOD\\Freenom::isShutDown(\$api_registrar_name)) {\n\n"
            . "    // Refused: Freenom's API has shut down, so nothing it would need to answer is queued\n"
            . "    \$_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\\Freenom::queueRefusal(), ENT_QUOTES, 'UTF-8') . '<BR>';\n\n"
            . "} elseif (\$_SERVER['REQUEST_METHOD'] == 'POST' && \$unreadable_credentials) {");
        $this->assertNotFalse($refusal);
        $this->assertSame(1, substr_count($source, "\$_SERVER['REQUEST_METHOD'] == 'POST' && DomainMOD\\Freenom::isShutDown("));
        $this->assertStringContainsString("\$freenom_shut_down = DomainMOD\\Freenom::isShutDown(\$api_registrar_name);\n"
            . "if (\$freenom_shut_down) {\n"
            . "    echo \$system->showMessageWarning(htmlspecialchars(DomainMOD\\Freenom::shutDownNote(), ENT_QUOTES, 'UTF-8'));", $source);

        // Only the notice and Go Back: the requirements, notes, form fields, and Add Domains are left out
        $this->assertSame(3, substr_count($source, "if (\$new_raid !== 0 && !\$freenom_shut_down) {"));
        $this->assertStringContainsString("if (\$registrar_notes != '' && !\$freenom_shut_down) {", $source);
    }

    // The registrar account's API Credentials, the registrar's API Support help, and both API Support menus say so
    public function testTheRegistrarPagesSaySo()
    {
        // The account's notice takes the place of the API's requirements and notes, which only lead to the refusal
        $account = self::source('assets/edit/registrar-account.php');
        $this->assertMatchesRegularExpression("#\\\$freenom_shut_down = DomainMOD\\\\Freenom::isShutDown\\(\\\$api_registrar_name\\);\n"
            . "    if \\(\\\$freenom_shut_down\\) \\{\n"
            . "        echo '<div class=\"domainmod-span-all\">' \\. \\\$system->showMessageWarning\\(htmlspecialchars\\(DomainMOD\\\\Freenom::shutDownNote\\(\\), ENT_QUOTES, 'UTF-8'\\)\\) \\. '</div>';\n"
            . "    \\}\n"
            . "    if \\(!\\\$freenom_shut_down\\) \\{ \\?>\n\n"
            . "    <div class=\"domainmod-span-all\">\n"
            . "        <h3 class=\"h6\"><\\?php echo _\\('API Requirements'\\); \\?></h3>.*?Registrar Notes.*?    </div><\\?php\n\n    \\}\n#s", $account);

        $edit = self::source('assets/edit/registrar.php');
        $this->assertStringContainsString("if ((int) \$row->id === (int) \$new_api_registrar_id && DomainMOD\\Freenom::isShutDown(\$row->name)) {\n"
            . "            \$api_support_help .= ' ' . htmlspecialchars(DomainMOD\\Freenom::shutDownNote(), ENT_QUOTES, 'UTF-8');", $edit);
        $option = "\$api_option_name = DomainMOD\\Freenom::isShutDown(\$row->name) ? sprintf(_('%s (unavailable)'), \$row->name) : \$row->name;\n"
            . "        echo \$form->showDropdownOption(\$row->id, \$api_option_name, \$new_api_registrar_id);";
        $this->assertStringContainsString($option, $edit);
        $this->assertStringContainsString(str_replace("\n        ", "\n    ", $option), self::source('assets/add/registrar.php'));
    }

    // The Import Queue page and its export show why a finished Freenom list has no domains, instead of Domains Added To
    // Queue, and the Domains column doesn't say Pending for it
    public function testTheImportQueueSaysWhyAFreenomListHasNoDomains()
    {
        $source = self::source('queue/index.php');
        $this->assertSame(2, substr_count($source, "// A list finished without its domains (Freenom's, whose API has shut down) gives its reason instead\n"));
        $this->assertSame(2, substr_count($source, "\$finished_reason = \$queue->getFinishedListReason(\$row_lists->last_error ?? '');"));
        $this->assertStringContainsString("\$export_processing = \$finished_reason != '' ? \$finished_reason : _('Domains Added To Queue');", $source);
        $this->assertStringContainsString("echo \$finished_reason != '' ? htmlspecialchars(\$finished_reason, ENT_QUOTES, 'UTF-8') : _('Domains Added To Queue');", $source);
        $this->assertStringContainsString("if (\$row_lists->domain_count == '0' && \$finished_reason == '') {", $source);
    }

    // Freenom stays in the database for now: the fresh install still adds its row
    public function testFreenomIsKeptInTheInstall()
    {
        $this->assertStringContainsString("('Freenom', '1', '1', '0', '0', '0', '0', '0', '0', '1', '1', '1', '1', '1', ", self::source('install/go.php'));
    }

    // A fresh install's Freenom row says its API has shut down, in the registrar pages' words, not that Freenom gives API
    // access to reseller accounts only, and the System Cleanup task's stored description no longer says it deletes all
    // unused fees, which it stopped doing in 5.01.0 (both found by the 5.01.0 docs audit)
    public function testTheInstallSeedsTodaysFreenomNoteAndCleanupText()
    {
        $install = self::source('install/go.php');
        $this->assertSame(1, preg_match("/^        \\('Freenom', .*$/m", $install, $freenom));
        $this->assertStringNotContainsString('reseller accounts', $freenom[0]);
        $this->assertSame(1, preg_match("/^        \\(:temp_task_scheduler_four, .*$/m", $install, $cleanup));
        $this->assertStringNotContainsString('unused fees', $cleanup[0]);
        $this->assertSame("Freenom's API has shut down, so Freenom domains can't be imported through it, and their details are updated from public RDAP and WHOIS data only.", Freenom::shutDownNote());
        $this->assertStringContainsString("('Freenom', '1', '1', '0', '0', '0', '0', '0', '0', '1', '1', '1', '1', '1', '" . str_replace("'", "\\'", Freenom::shutDownNote()) . "', '\" . \$timestamp . \"'),", $install);
        $this->assertStringContainsString("making sure that everything is accurate.', 'Daily', '0 0 * * *', 'cleanup',", $install);
    }

    private static function source($path)
    {
        return (string) file_get_contents(DIR_ROOT . '/' . $path);
    }

} //@formatter:on
