<?php
/**
 * /tests/Unit/DashboardSuggestionsTest.php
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

use DomainMOD\Dashboard;
use DomainMOD\DynadotSecretSuggestion;
use DomainMOD\MfaKeySuggestion;
use DomainMOD\RefreshSuggestion;
use DomainMOD\SslFindSuggestion;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The Dashboard's Suggestions card (Greg's choice, 2026-11-27, see Dashboard::suggestions()): the one-time tips
 * (Refresh Domains, Find Missing SSL Certificates, an MFA key, and the Dynadot API Secret) as one compact card, a row
 * each with a summary linking to where it's acted on, its full text under More, and a Hide form that posts what its
 * alert's "Don't show this again" button did. The problems (the Task Scheduler warning and "Key missing") stay full
 * alerts above it, and the card shows only with at least one tip.
 */
#[RunTestsInSeparateProcesses]
class DashboardSuggestionsTest extends TestCase
{
    const CSRF = '<input type="hidden" name="csrf_token" value="t0k3n">';

    protected function setUp(): void
    {
        define('WEB_ROOT', '/dm');
    }

    protected function source($path = 'dashboard/index.php')
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    protected function allRows()
    {
        return array(RefreshSuggestion::row(), SslFindSuggestion::row(), MfaKeySuggestion::row(), DynadotSecretSuggestion::row(2));
    }

    public function testNoTipsNoCard()
    {
        $this->assertSame('', Dashboard::suggestions(array(), self::CSRF));
    }

    // The card is built like the Dashboard's other blocks, with its heading and the count at the end side of the header
    public function testTheCardCountsItsTips()
    {
        $html = Dashboard::suggestions($this->allRows(), self::CSRF);
        $this->assertStringContainsString('<section class="card card-outline card-danger domainmod-dashboard-block domainmod-suggestions mb-4" aria-labelledby="domainmod-suggestions-heading">', $html);
        $this->assertStringContainsString('<h2 class="card-title" id="domainmod-suggestions-heading">Suggestions</h2>', $html);
        $this->assertStringContainsString('<span class="domainmod-dashboard-block-note">4 suggestions</span>', $html);
        $this->assertSame(4, substr_count($html, '<li class="list-group-item domainmod-suggestion">'));
        $one = Dashboard::suggestions(array(MfaKeySuggestion::row()), self::CSRF);
        $this->assertStringContainsString('<span class="domainmod-dashboard-block-note">1 suggestion</span>', $one);
        $this->assertSame(1, substr_count($one, '<li class="list-group-item domainmod-suggestion">'));
        // No inline styles or scripts, for the CSP
        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    // Each row: the tinted icon, the summary linking to where it's acted on, More with the full text, and the Hide form
    // posting the tip's own name with the session's token to admin/scheduler/suggestion.php, which knows every name
    public function testEachRowLinksExplainsAndHides()
    {
        $html = Dashboard::suggestions($this->allRows(), self::CSRF);
        $handler = $this->source('admin/scheduler/suggestion.php');
        $expected = array(
            array('domain-refresh', 'Turn on Refresh Domains', '/dm/admin/scheduler/', 'bi-arrow-repeat', 'info', 'Refresh Domains keeps the expiry dates'),
            array('ssl-find', 'Turn on Find Missing SSL Certificates', '/dm/admin/scheduler/', 'bi-search', 'info', 'Find Missing SSL Certificates is a new task'),
            array('mfa-key', 'Set an MFA key', '/dm/admin/mfa-key/', 'bi-key', 'info', "MFA secrets and saved credentials aren't encrypted"),
            array('dynadot-secret', 'Add the API Secret to 2 Dynadot accounts', '/dm/assets/registrar-accounts.php', 'bi-plug', 'warning', 'and 2 Dynadot registrar accounts still use it'));
        $rows = explode('<li class="list-group-item domainmod-suggestion">', $html);
        array_shift($rows);
        $this->assertCount(4, $rows);
        foreach ($expected as $index => list($task, $summary, $url, $icon, $colour, $details)) {
            $row = $rows[$index];
            $this->assertStringContainsString('<span class="domainmod-attention-icon bg-' . $colour . '-subtle text-' . $colour . '-emphasis" aria-hidden="true"><i class="bi ' . $icon . '"></i></span>', $row, $task);
            $this->assertStringContainsString('<a href="' . $url . '" class="domainmod-suggestion-link link-underline-opacity-0 link-underline-opacity-75-hover">' . $summary . '</a>', $row, $task);
            $more = substr($row, strpos($row, '<details class="domainmod-suggestion-more">'));
            $this->assertStringContainsString('<summary><span aria-hidden="true">More</span><span class="visually-hidden">More about: ' . $summary . '</span></summary>', $more, $task);
            $this->assertStringContainsString($details, html_entity_decode(substr($more, 0, strpos($more, '</details>')), ENT_QUOTES, 'UTF-8'), $task);
            $form = substr($row, strpos($row, '<form'));
            $this->assertStringStartsWith('<form method="post" action="/dm/admin/scheduler/suggestion.php" class="mb-0">', $form, $task);
            $this->assertStringContainsString(self::CSRF, $form, $task);
            $this->assertStringContainsString('<input type="hidden" name="task" value="' . $task . '">', $form, $task);
            // The button's name for screen readers says which tip it hides
            $this->assertStringContainsString('<button type="submit" class="btn btn-sm btn-link domainmod-suggestion-hide"><i class="bi bi-eye-slash" aria-hidden="true"></i> <span aria-hidden="true">Hide</span><span class="visually-hidden">Hide: ' . $summary . '</span></button>', $form, $task);
        }
        // Every name the card posts is one the handler clears
        foreach (array(RefreshSuggestion::class, SslFindSuggestion::class, MfaKeySuggestion::class, DynadotSecretSuggestion::class) as $class) {
            $short = substr($class, strlen('DomainMOD\\'));
            $this->assertStringContainsString('DomainMOD\\' . $short . '::TASK_SLUG => DomainMOD\\' . $short . '::class', $handler, $class);
        }
    }

    // The summary, icon, and colour are plain text, escaped in the card, while the full text is the tip's own HTML (with
    // its link)
    public function testTheSummaryIsEscaped()
    {
        $html = Dashboard::suggestions(array(array('task' => 'x"y', 'icon' => 'bi-key" x="1', 'colour' => 'info" y="2',
            'summary' => 'A <b>tip</b>', 'url' => '/dm/a?b=1&c=2', 'details' => 'Go <a href="/dm/a">there</a>.')), self::CSRF);
        $this->assertStringContainsString('<i class="bi bi-key&quot; x=&quot;1"></i>', $html);
        $this->assertStringContainsString('class="domainmod-attention-icon bg-info&quot; y=&quot;2-subtle text-info&quot; y=&quot;2-emphasis"', $html);
        $this->assertStringContainsString('>A &lt;b&gt;tip&lt;/b&gt;</a>', $html);
        $this->assertStringContainsString('href="/dm/a?b=1&amp;c=2"', $html);
        $this->assertStringContainsString('<input type="hidden" name="task" value="x&quot;y">', $html);
        $this->assertStringContainsString('<p class="mb-0">Go <a href="/dm/a">there</a>.</p>', $html);
    }

    // Only tips go in the card: the Task Scheduler warning and "Key missing" are echoed above it as alerts, the card
    // comes before the totals, and no tip is an alert of its own any more
    public function testTheDashboardPutsTipsInTheCardAndProblemsAboveIt()
    {
        $source = $this->source();
        $card = strpos($source, "echo DomainMOD\\Dashboard::suggestions(\$suggestions, (new DomainMOD\\Csrf())->field());");
        $this->assertNotFalse($card);
        $health = strpos($source, "echo \$schedule->healthAlert('dashboard', \$show_getting_started);");
        $missing = strpos($source, 'echo DomainMOD\\MfaKeySuggestion::missingHtml($system);');
        $totals = strpos($source, "\$totals[] = array('/domains/index.php?is_active=LIVE'");
        $this->assertNotFalse($health);
        $this->assertNotFalse($missing);
        $this->assertNotFalse($totals);
        $this->assertLessThan($card, $health);
        $this->assertLessThan($card, $missing);
        $this->assertGreaterThan($card, $totals);
        foreach (array('RefreshSuggestion::row();', 'SslFindSuggestion::row();', 'MfaKeySuggestion::row();', 'DynadotSecretSuggestion::row($dynadot_legacy_count);') as $row) {
            $at = strpos($source, "\$suggestions[] = DomainMOD\\" . $row);
            $this->assertNotFalse($at, $row);
            $this->assertLessThan($card, $at, $row);
        }
        // The "Key missing" warning and, from the credential encryption, the key state warning (both problems, above the card)
        $this->assertSame(2, substr_count($source, 'echo DomainMOD\\MfaKeySuggestion::'));
        $this->assertLessThan($card, strpos($source, 'echo DomainMOD\\MfaKeySuggestion::keyStateHtml('));
        $this->assertStringNotContainsString('Suggestion::html(', $source);
        foreach (array(RefreshSuggestion::class, SslFindSuggestion::class, MfaKeySuggestion::class, DynadotSecretSuggestion::class) as $class) {
            $this->assertFalse(method_exists($class, 'html'), $class);
        }
        // The missing-key warning is never a row
        $html = Dashboard::suggestions($this->allRows(), self::CSRF);
        $this->assertStringNotContainsString('Put the original key back', $html);
        $this->assertStringNotContainsString('alert', $html);
    }

    // The card's rules are in css/base.css, after Needs Attention's, with logical properties for right-to-left
    public function testTheCardsStyles()
    {
        $css = $this->source('css/base.css');
        $attention = strpos($css, '.domainmod-attention-none .bi {');
        $suggestion = strpos($css, ".domainmod-suggestion {\n    display: flex;\n    align-items: flex-start;\n    gap: .75rem;\n}");
        $this->assertNotFalse($attention);
        $this->assertNotFalse($suggestion);
        $this->assertGreaterThan($attention, $suggestion);
        foreach (array('.domainmod-suggestion-text {', '.domainmod-suggestion-link {', '.domainmod-suggestion-more summary {', '.domainmod-suggestion-hide {') as $rule) {
            $this->assertStringContainsString($rule, $css, $rule);
        }
    }
} //@formatter:on
