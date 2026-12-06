<?php
/**
 * /tests/Unit/SchedulerWarningDismissTest.php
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

use DomainMOD\Scheduler;
use DomainMOD\System;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * The Dashboard's "hasn't run since" Task Scheduler warning can be hidden until sign-out from its close button, keyed
 * to the last run it showed, so a newer outage shows it again. The Task Scheduler page always shows it (Greg's choice,
 * 2026-11-27).
 */
class SchedulerWarningDismissTest extends TestCase
{
    private function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    public static function dismissedCases()
    {
        return array(
            'the same last run' => array('2026-11-25 16:00:00', '2026-11-25 16:00:00', true),
            'a newer outage' => array('2026-11-25 16:00:00', '2026-11-26 09:10:00', false),
            'nothing dismissed' => array(null, '2026-11-25 16:00:00', false),
            'an empty last run' => array('', '', false),
            'a non-text dismissal' => array(array('2026-11-25 16:00:00'), '2026-11-25 16:00:00', false),
            'no last run' => array('2026-11-25 16:00:00', null, false),
        );
    }

    #[DataProvider('dismissedCases')]
    public function testOnlyTheDismissedLastRunStaysHidden($dismissed, $last_run, $expected)
    {
        $this->assertSame($expected, Scheduler::warningDismissed($dismissed, $last_run));
    }

    public static function runTimeCases()
    {
        return array(
            'a last run' => array('2026-11-25 16:00:00', true),
            'the never-run time' => array('1970-01-01 00:00:00', true),
            'a date only' => array('2026-11-25', false),
            'an impossible date' => array('2026-02-30 16:00:00', false),
            'an impossible time' => array('2026-11-25 24:00:00', false),
            'a far future that still parses' => array('9999-12-31 23:59:59', true),
            'a trailing newline' => array("2026-11-25 16:00:00\n", false),
            'extra text' => array('2026-11-25 16:00:00 OR 1', false),
            'empty' => array('', false),
            'an array' => array(array('2026-11-25 16:00:00'), false),
            'null' => array(null, false),
        );
    }

    #[DataProvider('runTimeCases')]
    public function testOnlyALastRunIsKept($value, $expected)
    {
        $this->assertSame($expected, Scheduler::isRunTime($value));
    }

    public function testTheSessionEntryIsTheSchedulersOwn()
    {
        $this->assertSame('s_cron_warning_dismissed', Scheduler::WARNING_DISMISSED);
    }

    // The endpoint checks the session, the method, the administrator, the token, and the last run, in that order,
    // before it writes the session, and answers with status codes only
    public function testTheEndpointChecksEverythingBeforeItSaves()
    {
        $source = $this->source('admin/scheduler/dismiss-warning.php');
        $steps = array(
            "if ((\$_SESSION['s_is_logged_in'] ?? 0) != 1) {\n    http_response_code(401);\n    exit;",
            '$system->authCheck();',
            "if ((\$_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {\n    http_response_code(405);\n    header('Allow: POST');\n    exit;",
            "if (\$system->authFlags()['admin'] !== 1) {\n    http_response_code(403);\n    exit;",
            "if (!\$csrf->isValid()) {\n    http_response_code(403);\n    exit;",
            // From 5.01.0, a kind that isn't a string is malformed, and the failure warning's kind comes after every check
            // above (see testTheFailuresKindSavesOnlyTheCurrentWarning())
            "if (isset(\$_POST['dismiss_kind']) && !is_string(\$_POST['dismiss_kind'])) {\n    http_response_code(400);\n    exit;",
            "if ((\$_POST['dismiss_kind'] ?? null) === 'failures') {",
            'http_response_code(204);',
            "if (!DomainMOD\\Scheduler::isRunTime(\$last_run)) {\n    http_response_code(400);\n    exit;",
            "if (\$last_run === \$schedule->getCronLastRun()) {\n    \$_SESSION[DomainMOD\\Scheduler::WARNING_DISMISSED] = \$last_run;",
            'http_response_code(204);',
        );
        $last = -1;
        foreach ($steps as $step) {
            $at = strpos($source, $step, $last + 1);
            $this->assertNotFalse($at, $step);
            $this->assertGreaterThan($last, $at, $step);
            $last = $at;
        }
        $this->assertSame(2, preg_match_all('/\$_SESSION\[[^\]]+\]\s*=(?!=)/', $source), 'it writes only the two dismissals');
        $this->assertSame(1, substr_count($source, "\$_SESSION[DomainMOD\\Scheduler::WARNING_DISMISSED]"));
        $this->assertStringNotContainsString("\$_SESSION['s_is_admin']", $source);
        $this->assertStringNotContainsString('header(\'Location', $source);
    }

    // The failure warning's kind takes only a 64-character hex value, and saves it only when it's the current warning's
    public function testTheFailuresKindSavesOnlyTheCurrentWarning()
    {
        $source = $this->source('admin/scheduler/dismiss-warning.php');
        $branch = substr($source, strpos($source, "if ((\$_POST['dismiss_kind'] ?? null) === 'failures') {"));
        $branch = substr($branch, 0, strpos($branch, "\$last_run = "));
        $steps = array(
            "if (!is_string(\$fingerprint) || preg_match('/^[0-9a-f]{64}\\z/', \$fingerprint) !== 1) {\n        http_response_code(400);\n        exit;",
            "if (hash_equals(\$schedule->currentFailureFingerprint(), \$fingerprint)) {\n        \$_SESSION[DomainMOD\\Scheduler::FAILURE_WARNING_DISMISSED] = \$fingerprint;",
            'http_response_code(204);',
        );
        $last = -1;
        foreach ($steps as $step) {
            $at = strpos($branch, $step);
            $this->assertNotFalse($at, $step);
            $this->assertGreaterThan($last, $at, $step);
            $last = $at;
        }
        $this->assertStringContainsString("var kind = alert.getAttribute('data-domainmod-dismiss-kind');", $this->source('js/message-dismiss-save.js'));
        $this->assertStringContainsString("(kind ? '&dismiss_kind=' + encodeURIComponent(kind) : '')", $this->source('js/message-dismiss-save.js'));
    }

    // Only the Dashboard's warning can be dismissed, and it carries what the save needs. The Task Scheduler page's
    // warning never checks the dismissal.
    public function testOnlyTheDashboardsWarningIsDismissed()
    {
        $source = $this->source('classes/DomainMOD/Scheduler.php');
        $start = strpos($source, 'public function healthAlert(');
        $alert = substr($source, $start, strpos($source, 'public static function warningDismissed(') - $start);
        $dashboard = strpos($alert, "if (\$page === 'dashboard') {");
        $check = strpos($alert, 'if (self::warningDismissed($_SESSION[self::WARNING_DISMISSED] ?? null, $last_run)) return \'\';');
        $this->assertNotFalse($check);
        $this->assertGreaterThan($dashboard, $check);
        // Inside the Dashboard's branch, so the Task Scheduler page never checks it
        $branch_end = strpos($alert, "\n            }\n", $dashboard);
        $this->assertLessThan($branch_end, $check);
        $this->assertSame(1, substr_count($alert, 'warningDismissed('));
        $this->assertStringContainsString("WEB_ROOT . '/admin/scheduler/dismiss-warning.php'", $alert);
        // The raw last run, as the endpoint compares it, never the time shown in the message
        $this->assertStringContainsString("'\" data-domainmod-dismiss-value=\"' . htmlspecialchars(\$last_run, ENT_QUOTES, 'UTF-8')", $alert);
        $this->assertStringContainsString('(new Csrf())->getToken()', $alert);
        $this->assertStringContainsString('return $system->showProblem($headline, $summary, $links, $details, $dismiss);', $alert);
        // The headline is plain text, so its date and time are isolated with Unicode marks for right-to-left pages
        $this->assertStringContainsString('"\\u{2066}" . $this->time->toUserTimezone($last_run, \'Y-m-d H:i\') . "\\u{2069}"', $alert);
        // The same More text on both pages, set before the Dashboard's branch, and the Task Scheduler link put first
        // there, before the User Guide's
        $this->assertSame(1, substr_count($alert, '$details = '));
        $this->assertLessThan($dashboard, strpos($alert, '$details = '));
        $unshift = strpos($alert, "array_unshift(\$links, array(WEB_ROOT . '/admin/scheduler/', _('Task Scheduler'), false));");
        $this->assertNotFalse($unshift);
        $this->assertGreaterThan($dashboard, $unshift);
        $this->assertLessThan($branch_end, $unshift);
        // The never-run warning keeps the plain alerts, with no dismissal
        $this->assertStringContainsString("return (\$page === 'scheduler') ? \$system->showMessageInfo(\$message) : \$system->showMaintenanceTable(\$message);", $alert);
        $this->assertSame(0, substr_count($alert, 'showMaintenanceTable($message, $dismiss)'));
    }

    public function testTheWarningCarriesItsDismissalDetails()
    {
        $system = Instance::withoutConstructor(System::class);
        $html = $system->showMaintenanceTable('The Task Scheduler hasn\'t run.', ' data-domainmod-dismiss-url="/x" data-csrf-token="t"');
        $this->assertMatchesRegularExpression('~<div class="alert alert-warning alert-dismissible[^"]*" data-domainmod-dismiss-url="/x" data-csrf-token="t">~', $html);
        $this->assertStringContainsString('data-bs-dismiss="alert"', $html);
        $plain = $system->showMaintenanceTable('Something else.');
        $this->assertStringNotContainsString('data-domainmod-dismiss-url', $plain);
    }

    // The problem layout (System::showProblem()): the headline, what it means, the escaped links, and More, in a
    // full-width warning that keeps the dismissal details and close button
    public function testTheProblemLayoutKeepsItsPartsAndDismissal()
    {
        $system = Instance::withoutConstructor(System::class);
        $html = $system->showProblem('Headline <b>', 'What it means.', array(array('https://example.com/?a=1&b=2', 'Guide', true),
            array('/dm/admin/scheduler/', 'Task Scheduler', false)), 'The details.', ' data-domainmod-dismiss-url="/x" data-csrf-token="t"');
        $this->assertMatchesRegularExpression('~<div class="alert alert-warning alert-dismissible[^"]* domainmod-problem" data-domainmod-dismiss-url="/x" data-csrf-token="t">~', $html);
        $this->assertStringContainsString('<strong class="d-block">Headline &lt;b&gt;</strong><span class="d-block">What it means.</span>', $html);
        $this->assertStringContainsString('<a href="https://example.com/?a=1&amp;b=2" target="_blank" rel="noopener">Guide', $html);
        $this->assertStringContainsString('<a href="/dm/admin/scheduler/">Task Scheduler', $html);
        $this->assertStringNotContainsString('bi-arrow-right', $html);
        $this->assertStringContainsString('<details class="domainmod-problem-more"><summary>More</summary><p class="mb-0">The details.</p></details>', $html);
        $this->assertStringContainsString('data-bs-dismiss="alert"', $html);
        $bare = $system->showProblem('Only a headline', '');
        $this->assertStringNotContainsString('domainmod-problem-actions', $bare);
    }

    public function testTheMainLayoutLoadsTheSaveAfterBootstrap()
    {
        $footer = $this->source('_includes/layout/footer.inc.php');
        $bootstrap = strpos($footer, 'bootstrap.bundle.min.js');
        $save = strpos($footer, "assetUrl('js/message-dismiss-save.js')");
        $this->assertNotFalse($save);
        $this->assertGreaterThan($bootstrap, $save);
        $script = $this->source('js/message-dismiss-save.js');
        $this->assertStringContainsString("document.addEventListener('close.bs.alert'", $script);
        $this->assertStringContainsString("getAttribute('data-domainmod-dismiss-url')", $script);
        $this->assertStringContainsString("'csrf_token=' + encodeURIComponent(alert.getAttribute('data-csrf-token') || '')", $script);
        $this->assertStringContainsString("'&dismiss_value=' +", $script);
        $this->assertStringContainsString("method: 'POST'", $script);
        $this->assertStringContainsString('keepalive: true', $script);
    }

} //@formatter:on
