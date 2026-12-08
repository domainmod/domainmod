<?php
/**
 * /tests/Unit/RenewOrDropReportTest.php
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

use DomainMOD\AtRiskSummary;
use DomainMOD\DomainHealth;
use DomainMOD\RenewOrDropReport;
use DomainMOD\RenewalDecision;
use DomainMOD\Reporting;
use PHPUnit\Framework\TestCase;

/*
 * Renew or Drop's report (RenewOrDropReport): the request values, the query built from fixed parts, the window's rows
 * and their order, the tiles, and the money cells' sort, read from an SQLite stand-in for the tables it reads. The
 * At-Risk, Dashboard, and Domain Health rules for a domain marked Drop are here too, since they read the same decision.
 */
class RenewOrDropReportTest extends TestCase
{
    const TODAY = '2026-12-06';
    const PARTS = array('decision' => true, 'for_sale' => true, 'offers' => false, 'ledger' => false);

    public function testTheRequestValues()
    {
        foreach (array(30, 60, 90) as $days) $this->assertSame($days, RenewOrDropReport::days((string) $days));
        foreach (array('45', '180', '', 'x', array('30'), null, '30 ', '-30') as $value) {
            $this->assertSame(90, RenewOrDropReport::days($value));
        }
        foreach (array('all', 'undecided', 'renew', 'drop', 'moved') as $decision) {
            $this->assertSame($decision, RenewOrDropReport::decisionFilter($decision));
        }
        foreach (array('closed', 'closed_drop', 'Drop', array('drop'), null) as $value) {
            $this->assertSame('all', RenewOrDropReport::decisionFilter($value));
        }
        $this->assertSame(array('all', 'undecided', 'renew', 'drop', 'moved'), array_keys(RenewOrDropReport::filterChoices()));
        // The page's address keeps the window and filter, normalized
        $this->assertSame('renew-or-drop.php?days=30&decision=drop&focus=5', RenewOrDropReport::url('30', 'drop', array('focus' => 5)));
        $this->assertSame('renew-or-drop.php?days=90&decision=all', RenewOrDropReport::url('7', 'x'));
    }

    // The query is built from fixed parts, with the user and the window's end bound, and each part's columns only once
    // the part is there
    public function testTheQuery()
    {
        $pdo = self::database();
        list($sql, $params) = (new RenewOrDropReport($pdo, 4, self::TODAY, array('decision' => false, 'for_sale' => false,
            'offers' => false, 'ledger' => false)))->sql('2027-01-05');
        $this->assertSame(array('user_id' => 4, 'window_end' => '2027-01-05'), $params);
        $this->assertStringContainsString("WHERE d.active NOT IN ('0', '10')", $sql);
        $this->assertStringContainsString('AND d.expiry_date <= :window_end', $sql);
        $this->assertStringNotContainsString('renewal_decision', $sql);
        $this->assertStringNotContainsString('asking_price', $sql);
        list($sql) = (new RenewOrDropReport($pdo, 4, self::TODAY, self::PARTS))->sql('2027-01-05');
        $this->assertStringContainsString('d.renewal_decision, d.renewal_decision_expiry, d.renewal_decision_date', $sql);
        $this->assertStringContainsString('d.asking_price', $sql);
        $this->assertStringContainsString("fscc.user_id = '4'", $sql);
    }

    // A few domains in every state, read back in the page's order
    public function testTheRowsTheirOrderAndTheTiles()
    {
        $report = new RenewOrDropReport(self::database(), 4, self::TODAY, self::PARTS);
        $rows = $report->rows('2027-01-05');
        $this->assertSame(array('lapsed.example', 'unset.example', 'old.example', 'soon.example', 'nofee.example',
            'norate.example', 'moved.example', 'keep.example'), array_column($rows, 'domain'));
        $by = array_column($rows, null, 'domain');
        // Sold and Expired domains, and domains past the window, are never listed
        $this->assertArrayNotHasKey('sold.example', $by);
        $this->assertArrayNotHasKey('later.example', $by);
        $this->assertSame('drop', $by['lapsed.example']['state']);
        $this->assertTrue($by['lapsed.example']['past_drop']);
        $this->assertSame(-6, $by['lapsed.example']['days_left']);
        $this->assertTrue($by['unset.example']['unset']);
        $this->assertSame('undecided', $by['old.example']['state']);
        $this->assertSame('Last time: Renew, for the renewal due 2025-12-01', $by['old.example']['last_time']);
        $this->assertSame('moved', $by['moved.example']['state']);
        $this->assertSame('renew', $by['keep.example']['state']);
        $this->assertSame('12.50', $by['keep.example']['cost']);
        $this->assertNull($by['nofee.example']['cost']);
        $this->assertNull($by['norate.example']['cost']);

        $tiles = RenewOrDropReport::tiles($rows);
        // The Reporting tile's count in SQL: the Undecided rows less the ones with no expiry date set
        $this->assertSame($tiles['undecided']['count'] - $tiles['undecided']['unset'], $report->undecidedCount('2027-01-05'));
        $this->assertSame(4, $report->undecidedCount('2027-01-05'));
        $this->assertSame(array('count' => 5, 'cost' => '37.50', 'missing' => 2, 'past' => 0, 'unset' => 1), $tiles['undecided']);
        $this->assertSame(array('count' => 1, 'cost' => '12.50', 'missing' => 0, 'past' => 0, 'unset' => 0), $tiles['renew']);
        $this->assertSame(array('count' => 1, 'cost' => '12.50', 'missing' => 0, 'past' => 1, 'unset' => 0), $tiles['drop']);
        $this->assertSame(array('count' => 1, 'cost' => '25.00', 'missing' => 0, 'past' => 0, 'unset' => 0), $tiles['moved']);

        $this->assertSame(array('lapsed.example'), array_column(RenewOrDropReport::filter($rows, 'drop'), 'domain'));
        $this->assertSame(array('moved.example'), array_column(RenewOrDropReport::filter($rows, 'moved'), 'domain'));
        $this->assertCount(8, RenewOrDropReport::filter($rows, 'other'));
        // The 30-day window leaves out what's due later
        $this->assertSame(array('lapsed.example', 'unset.example', 'old.example', 'soon.example', 'nofee.example',
            'norate.example'), array_column($report->rows('2027-01-01'), 'domain'));
    }

    public function testTheMoneyCells()
    {
        $this->assertSame('0|12.50', RenewOrDropReport::moneyOrder('12.50'));
        $this->assertSame('1|', RenewOrDropReport::moneyOrder(null));
        $this->assertSame('0|0', RenewOrDropReport::moneyOrder(null, true));
        $this->assertSame('150.00', RenewOrDropReport::askingValue(array('asking_price' => '100.00', 'sale_conversion' => '1.5000')));
        $this->assertNull(RenewOrDropReport::askingValue(array('asking_price' => '100.00', 'sale_conversion' => null)));
        $this->assertNull(RenewOrDropReport::askingValue(array('asking_price' => '0.00', 'sale_conversion' => '1.0000')));
    }

    // At-Risk Renewals, the Dashboard, and Reporting leave out the lapse warnings for a domain marked Drop, keep its other
    // warnings, and add "dropping" while auto-renewal is on
    public function testTheAtRiskRulesForADropDomain()
    {
        $reporting = \DomainMOD\Tests\Support\Instance::withoutConstructor(Reporting::class);
        $row = function (array $values) {
            return (object) ($values + array('expiry_date' => '2026-12-07', 'autorenew' => '1', 'has_fee' => 1, 'has_rate' => 1,
                'transfer_lock' => \DomainMOD\DomainStatus::LOCK_ON, 'registry_problem' => 0, 'active' => '1',
                'renewal_decision' => '2', 'renewal_decision_expiry' => $values['expiry_date'] ?? '2026-12-07'));
        };
        $check = function ($row) use ($reporting) {
            $listed = (bool) $reporting->atRiskDomains(array($row), self::TODAY, '2027-01-05');
            return array($listed, $listed ? Reporting::atRiskDomainReasons($row, self::TODAY, '2026-12-09') : array());
        };
        // Due tomorrow, auto-renewal on, everything else fine: listed for dropping only
        $this->assertSame(array(true, array('dropping')), $check($row(array())));
        // The same with the transfer lock off
        $this->assertSame(array(true, array('dropping', 'lock')), $check($row(array('transfer_lock' => \DomainMOD\DomainStatus::LOCK_OFF))));
        // Auto-renewal off and everything else fine: not listed
        $this->assertSame(array(false, array()), $check($row(array('autorenew' => '0'))));
        // Overdue with auto-renewal off and a registry hold: listed for the registry only
        $this->assertSame(array(true, array('registry')), $check($row(array('expiry_date' => '2026-12-01', 'autorenew' => '0',
            'registry_problem' => 1))));
        // Only a missing fee never lists a domain on its own
        $this->assertSame(array(false, array()), $check($row(array('autorenew' => '0', 'has_fee' => 0))));
        // A Drop for an earlier renewal (Date Moved Since Drop) is treated as before
        $this->assertSame(array(true, array('soon', 'autorenew')), $check($row(array('autorenew' => '0',
            'renewal_decision_expiry' => '2025-12-07'))));
        // A row read before the decision columns are there is treated as before
        $old = $row(array('autorenew' => '0'));
        unset($old->renewal_decision, $old->renewal_decision_expiry);
        $this->assertSame(array(true, array('soon', 'autorenew')), $check($old));
        $this->assertFalse(Reporting::isDropping($old));
        $this->assertSame('1 overdue and 2 marked to drop with auto-renewal on.', AtRiskSummary::dashboardDomains(array('overdue' => 1, 'dropping' => 2)));
        $this->assertSame('2 domains are marked to drop, but auto-renewal is on, so their registrar may renew them.',
            AtRiskSummary::domainsDropping(array('dropping' => 2)));
        $this->assertSame('', AtRiskSummary::domainsDropping(array()));
    }

    // Domain Health's Renewal warning means something else for a domain marked Drop, in both its sentences
    public function testTheHealthSentencesForADropDomain()
    {
        $this->assertSame('You chose to drop this domain, but auto-renewal is on.', DomainHealth::shortSentence('renewal', 1, 'drop'));
        $this->assertSame('It expires within 30 days and auto-renewal is off.', DomainHealth::shortSentence('renewal', 1, 'undecided'));
        $this->assertSame('You chose to drop this domain, but auto-renewal is on.', DomainHealth::sentence('renewal', 1,
            array('expiry_date' => '2026-12-20', 'health_decision' => 'drop')));
        $this->assertSame('This domain expires on 2026-12-20, and auto-renewal is off.', DomainHealth::sentence('renewal', 1,
            array('expiry_date' => '2026-12-20')));
        // A Drop with auto-renewal off is OK, and its sentence says it's meant to lapse, whether or not its date has passed
        $this->assertSame('This domain expired on 2000-01-01, and you chose to drop it.', DomainHealth::sentence('renewal', 0,
            array('expiry_date' => '2000-01-01', 'health_decision' => 'drop')));
        $this->assertSame('This domain expires on 2999-01-01, and you chose to drop it.', DomainHealth::sentence('renewal', 0,
            array('expiry_date' => '2999-01-01', 'health_decision' => 'drop')));
        $row = (object) array('health_renewal' => 1, 'health_decision' => 'drop');
        $this->assertSame(array('You chose to drop this domain, but auto-renewal is on.'), DomainHealth::rowSentences($row));
        // The check's SQL reads the shared rule once the decision columns are there, and the health signature says so
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/DomainHealth.php');
        $this->assertStringContainsString("RenewalDecision::isAvailable() ? \" WHEN \" . RenewalDecision::currentSql(\$o)", $source);
        $this->assertStringContainsString("RenewalDecision::isAvailable() ? 'decision' : ''", $source);
    }

    // Mark as Expired's one write (Domain::writeExpired()), shared by Renew or Drop and the Bulk Updater: only the domains
    // given, by id, become Expired
    public function testTheSharedMarkAsExpiredWrite()
    {
        $pdo = self::database();
        \DomainMOD\Domain::writeExpired($pdo, array(1, '1', 3), '2026-12-06 10:00:00', self::TODAY);
        $this->assertSame(array('1' => '0', '2' => '1', '3' => '0'), array_map('strval', $pdo->query("SELECT id, active FROM domains WHERE id IN (1, 2, 3) ORDER BY id")->fetchAll(\PDO::FETCH_KEY_PAIR)));
        $this->assertSame('2026-12-06 10:00:00', $pdo->query("SELECT update_time FROM domains WHERE id = 3")->fetchColumn());
        \DomainMOD\Domain::writeExpired($pdo, array(), '2026-12-06 10:00:00', self::TODAY);
        $bulk = file_get_contents(DIR_ROOT . '/bulk/main/index.php');
        $page = file_get_contents(DIR_ROOT . '/domains/renew-or-drop.php');
        $this->assertStringContainsString('DomainMOD\\Domain::writeExpired($pdo, $bulk_lock_ids($domain_array), $timestamp, $time->userToday(), $new_notes);', $bulk);
        $this->assertStringContainsString('DomainMOD\\Domain::writeExpired($pdo, array($post_did), $time->stamp(), $today);', $page);
    }

    // With every part there, the shared write drops a domain's redirect checks by id when it leaves a live status, sets
    // Profit and Loss's status date and revision only on a real status change, takes it off sale, and adds the note
    public function testTheSharedWriteWithEveryPart()
    {
        $pdo = new \DomainMOD\Tests\Support\RecordingPdo(array(
            'SELECT id, active' => array(array(array('id' => 7, 'active' => '1'), array('id' => 9, 'active' => '0')))));
        $key = spl_object_id($pdo);
        $set = function ($class, $property, $value) {
            $reflection = new \ReflectionProperty($class, $property);
            $reflection->setValue(null, $value);
        };
        $set(\DomainMOD\DomainHealth::class, 'available', array($key => true));
        $set(\DomainMOD\DomainLedger::class, 'status_available', array($key => true));
        $set(\DomainMOD\DomainInvesting::class, 'available', array($key . ':for_sale' => true));
        try {
            \DomainMOD\Domain::writeExpired($pdo, array(9, 7), '2026-12-06 10:00:00', self::TODAY, 'Let it lapse');
        } finally {
            $set(\DomainMOD\DomainHealth::class, 'available', array());
            \DomainMOD\DomainLedger::resetAvailable();
            \DomainMOD\DomainInvesting::resetAvailable();
        }
        $sql = array_column($pdo->log, 'sql');
        $params = array_column($pdo->log, 'params');
        // The redirect checks: read by id, and only the domain leaving a live status (7) gets its revision raised
        $read = array_values(array_filter($sql, function ($q) { return strpos($q, 'SELECT id, active') !== false; }));
        $this->assertStringContainsString('WHERE id IN (?, ?)', $read[0]);
        $bump = array_values(array_filter($pdo->log, function ($e) { return strpos($e['sql'], 'SET redirect_revision') !== false; }));
        $this->assertCount(1, $bump);
        $this->assertSame(array(7), array_values($bump[0]['params']));
        // The status write, once per domain, by id
        $writes = array_values(array_filter($pdo->log, function ($e) { return strpos($e['sql'], "active = '0'") !== false; }));
        $this->assertCount(2, $writes);
        foreach ($writes as $write) {
            $this->assertStringContainsString('status_date = CASE WHEN active <> :status_check THEN :status_today ELSE status_date END', $write['sql']);
            $this->assertStringContainsString("for_sale = '0'", $write['sql']);
            $this->assertStringContainsString('notes = CONCAT(:new_notes', $write['sql']);
            $this->assertStringContainsString('WHERE id = :domain_id', $write['sql']);
            $this->assertSame(self::TODAY, $write['params']['status_today']);
            $this->assertSame('Let it lapse', $write['params']['new_notes']);
        }
        $this->assertSame(array(9, 7), array_column(array_column($writes, 'params'), 'domain_id'));
    }

    // The page and its export read only the ledger figures the report keeps (RenewOrDropReport::FIGURE_KEYS)
    public function testThePageReadsOnlyTheKeptFigures()
    {
        $page = file_get_contents(DIR_ROOT . '/domains/renew-or-drop.php');
        preg_match_all("/\\\$figure\\(\\\$row, '([a-z_]+)'\\)|\\\$figures\\['([a-z_]+)'\\]/", $page, $matches);
        $used = array_values(array_unique(array_filter(array_merge($matches[1], $matches[2]))));
        sort($used);
        $kept = RenewOrDropReport::FIGURE_KEYS;
        sort($kept);
        $this->assertSame($kept, $used);
    }

    // Renew or Drop's page: every action is a POST with the security token, rechecked under the domain's lock, and
    // refused for read-only users and a form drawn before a restore, before anything is written
    public function testThePageChecksEveryChoice()
    {
        $page = file_get_contents(DIR_ROOT . '/domains/renew-or-drop.php');
        $post = substr($page, strpos($page, "if (\$_SERVER['REQUEST_METHOD'] === 'POST') {"));
        $order = array("\$system->readOnlyCheck(", "if (!\$available) \$refuse(", "!DomainMOD\\DomainInvesting::generationHolds(\$post_generation)",
            "->start(DomainMOD\\ChangeHistory::SOURCE_USER", "!DomainMOD\\DomainInvesting::generationHolds(\$post_generation)) \$problem",
            "FOR UPDATE", "->capture('domain', array(\$post_did)");
        $last = -1;
        foreach ($order as $step) {
            $at = strpos($post, $step);
            $this->assertNotFalse($at, $step);
            $this->assertGreaterThan($last, $at, $step);
            $last = $at;
        }
        // One form posts every choice, with the token, the restore generation, and the pressed button's choice, and no
        // row draws a form or a button of its own (js/renew-or-drop.js draws them for the rows shown)
        $this->assertSame(1, substr_count($page, '$form->showCsrfField()'));
        $this->assertSame(1, substr_count($page, "\$form->showInputHidden('generation', (string) DomainMOD\\RestoreGeneration::current())"));
        $this->assertSame(1, substr_count($page, "\$form->showInputHidden('choice', '')"));
        $this->assertSame(1, substr_count($page, '<form method="post"'));
        // posted to the page itself, at the same window and filter, so its handler saves the choice and comes back to the row
        $this->assertStringContainsString('<form method="post" action="<?php echo htmlspecialchars($back, ENT_QUOTES, \'UTF-8\'); ?>" id="rod-decide" hidden', $page);
        $this->assertStringContainsString('$back = DomainMOD\\RenewOrDropReport::url($days, $decision);', $page);
        $this->assertStringNotContainsString('<button', substr($page, strpos($page, '<tbody>')));
        // Each Decision cell carries its domain and drawn expiry date, the pressed choice, and whether it can be marked
        // Expired, and the page loads the script after the footer, which starts the table
        $this->assertStringContainsString("echo ' data-domainmod-decide=\"' . (int) \$row['id'] . ':' . htmlspecialchars((string) \$row['expiry_date'], ENT_QUOTES, 'UTF-8')", $page);
        $this->assertStringContainsString('data-domainmod-pressed', $page);
        $this->assertStringContainsString("(\$row['past_drop'] ? ' data-domainmod-expire' : '')", $page);
        $footer = strpos($page, "require_once DIR_INC . '/layout/footer.inc.php';");
        $this->assertGreaterThan($footer, strpos($page, "\$layout->assetUrl('js/renew-or-drop.js')"));
        // Without JavaScript, each row that would have buttons (not a Not set row) links to its Edit Domain page's
        // Renewal Decision field
        $this->assertStringContainsString('<noscript><div class="mt-1"><a href="edit.php?did=<?php echo (int) $row[\'id\']; ?>#new_renewal_decision">', $page);
        // Read-only users see no form, no buttons, and no link: each is drawn only inside its own read-only check
        $guarded = function ($guard, $drawn) use ($page) {
            $at = strpos($page, $guard);
            $this->assertNotFalse($at, $guard);
            $block = substr($page, $at, strpos($page, '}', $at + strlen($guard)) - $at);
            $this->assertStringContainsString($drawn, $block, $guard);
        };
        $guarded("if (!\$read_only) {\n        \$choices = DomainMOD\\RenewalDecision::choices();", 'id="rod-decide"');
        $guarded("if (!\$read_only && !\$row['unset']) {", ' data-domainmod-decide="');
        $guarded("if (!\$read_only) { ?>\n                    <noscript>", '#new_renewal_decision');
        $this->assertSame(1, substr_count($page, 'id="rod-decide"'));
        $this->assertSame(1, substr_count($page, ' data-domainmod-decide="'));
        $this->assertSame(1, substr_count($page, '<noscript>'));
    }

    // js/renew-or-drop.js: each draw adds buttons only to the rows shown that don't have them yet, from the cell's
    // attributes, and a button sends its choice in the shared form's choice field, the values the page has always posted
    public function testTheScriptDrawsTheShownRowsButtons()
    {
        $root = dirname(__DIR__, 2);
        $settings = (string) file_get_contents($root . '/_includes/settings/domains-renew-or-drop.inc.php');
        // DataTables calls it on every draw, through the table's own drawCallback option
        $this->assertStringContainsString("\"drawCallback\": function () {\n                            // Each row\\'s decision buttons, drawn when the row is shown (see js/renew-or-drop.js)\n                            domainmodRenewOrDropButtons(this.api());\n                          }", $settings);
        $script = (string) file_get_contents($root . '/js/renew-or-drop.js');
        $this->assertStringContainsString("api.rows({page: 'current'}).nodes()", $script);
        $this->assertStringContainsString("if (!cell || cell.querySelector('[data-domainmod-choice]')) return;", $script);
        $this->assertStringContainsString("'decide:' + decide + ':' + (on ? '0' : choice[0])", $script);
        $this->assertStringContainsString("'expire:' + decide", $script);
        // and a click on a button fills the form's choice field and sends the form
        $this->assertStringContainsString("api.table().node().addEventListener('click', function (event) {\n        var pressed_button = event.target.closest('button[data-domainmod-choice]');\n        if (!pressed_button) return;\n        form.elements.namedItem('choice').value = pressed_button.getAttribute('data-domainmod-choice');\n        form.submit();\n    });", $script);
        // The choices' values match what the page's handler reads
        $this->assertStringContainsString("[['1', labels.renew, 'success', 'bi-check-lg'], ['2', labels.drop, 'danger', 'bi-x-lg']]", $script);
        $this->assertSame(array(1, 2, 0), array(RenewalDecision::RENEW, RenewalDecision::DROP, RenewalDecision::UNDECIDED));
        // Real buttons, named for screen readers with the domain, with the pressed one marked
        $this->assertStringContainsString("element.type = 'button';", $script);
        $this->assertStringContainsString("group.setAttribute('role', 'group');", $script);
        $this->assertStringContainsString("element.setAttribute('aria-pressed', pressed ? 'true' : 'false');", $script);
        $this->assertStringContainsString("hidden.textContent = ' (' + name + ')';", $script);
    }

    // The decision control is two toggle buttons, Renew and Drop (Greg's choice, 2026-12-07): no Undecided button, and
    // pressing the chosen one again sends Undecided (0), so a domain can always go back to Undecided. The bold label the
    // buttons replace stays for read-only users and without JavaScript, and Date Moved Since Drop, which neither button
    // shows, stays as a small note.
    public function testTheDecisionIsTwoToggleButtons()
    {
        $root = dirname(__DIR__, 2);
        $script = (string) file_get_contents($root . '/js/renew-or-drop.js');
        $start = strpos($script, 'var choices = [');
        $choices = substr($script, $start, strpos($script, ";\n", $start) - $start);
        $this->assertSame(2, preg_match_all("/\\['[0-9]', labels\\./", $choices), 'exactly two choices');
        $this->assertStringNotContainsString('labels.undecided', $script);
        // Only that loop draws decision buttons, a button is pressed when it's the saved choice, and the pressed one posts 0
        $this->assertSame(1, substr_count($script, "'decide:'"));
        $this->assertStringContainsString("var on = choice[0] === pressed;", $script);
        $this->assertStringContainsString("'decide:' + decide + ':' + (on ? '0' : choice[0])", $script);
        $this->assertStringContainsString("'btn btn-sm ' + (on ? 'btn-' : 'btn-outline-') + choice[2], on)", $script);
        // The buttons replace the bold label, and each button's name ends with its domain for screen readers
        $this->assertStringContainsString("var label = cell.querySelector('[data-domainmod-state]');\n        if (label) label.remove();", $script);
        $this->assertStringContainsString("element.append(icon, ' ' + text, hidden);", $script);
        // The two buttons share a minimum width of 5.5rem (css/base.css), so the English pair lines up from row to row (the
        // light-mode outline colours are checked in LightOutlineButtonTest)
        $this->assertStringContainsString("group.className = 'domainmod-decision-toggle d-flex flex-wrap gap-2 mb-1';", $script);
        $css = (string) file_get_contents($root . '/css/base.css');
        $this->assertStringContainsString(".domainmod-decision-toggle .btn {\n    min-width: 5.5rem;\n}", $css);
        $page = (string) file_get_contents($root . '/domains/renew-or-drop.php');
        $this->assertStringNotContainsString("'undecided' => \$choices[", $page);
        $this->assertStringContainsString("DomainMOD\\RenewalDecision::STATE_DROP => DomainMOD\\RenewalDecision::DROP)[\$row['state']] ?? '';", $page);
        $this->assertStringContainsString("echo '<strong' . (!\$read_only ? ' data-domainmod-state' : '') . '>' . \$state_label . '</strong>';", $page);
        $this->assertStringContainsString("if (!\$read_only && \$row['state'] === DomainMOD\\RenewalDecision::STATE_MOVED) {\n                            echo '<div class=\"small\">' . \$state_label . '</div>';", $page);
    }

    // After a choice, the row's Decision cell takes focus, and the box then scrolls back by whatever part of it is behind
    // the pinned Domain column, towards its start edge, so the focused cell is never partly behind that column (in a
    // right-to-left language, the pinned column is on the right and the box scrolls the other way)
    public function testTheFocusedCellClearsThePinnedColumn()
    {
        $page = file_get_contents(DIR_ROOT . '/domains/renew-or-drop.php');
        $focus = substr($page, strpos($page, 'if ($focus_index !== false) {'));
        $focus = substr($focus, 0, strpos($focus, "\n}\n"));
        $steps = array('if (rod_cell) {', 'rod_cell.focus();', "var rod_box = rod_cell.closest(\\'.domainmod-list-scroll\\');", 'if (rod_box) {',
            "var rod_rtl = getComputedStyle(rod_box).direction === \\'rtl\\';",
            'var rod_pinned = rod_cell.parentNode.cells[0].getBoundingClientRect();',
            'var rod_place = rod_cell.getBoundingClientRect();',
            'var rod_hidden = rod_rtl ? rod_place.right - rod_pinned.left : rod_pinned.right - rod_place.left;',
            'if (rod_hidden > 0) rod_box.scrollLeft += rod_rtl ? Math.ceil(rod_hidden) : -Math.ceil(rod_hidden);');
        $last = -1;
        foreach ($steps as $step) {
            $at = strpos($focus, $step);
            $this->assertNotFalse($at, $step);
            $this->assertGreaterThan($last, $at, $step);
            $last = $at;
        }
        $this->assertSame(1, substr_count($focus, 'rod_cell.focus();'));
        // The cell it looks up is the focused row's Decision cell, by the same ID the table draws
        $this->assertStringContainsString("var rod_cell = document.getElementById(\\'domainmod-decision-' . \$focus . '\\');", $focus);
        $this->assertSame(1, substr_count($page, '<td id="domainmod-decision-<?php echo (int) $row[\'id\']; ?>" tabindex="-1"'));
        // The pinned column is the table's first, a sticky cell at the start edge, and the Decision cell is never it
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/css/base.css');
        $this->assertStringContainsString(".domainmod-dense-table > :is(thead, tbody, tfoot) > tr > :first-child {\n    position: sticky;\n    inset-inline-start: 0;", $css);
        $this->assertStringStartsWith('<td><a href="edit.php?did=', ltrim(substr($page, strpos($page, '<tr>', strpos($page, '<tbody>')) + 4)));
    }

    // The Decision column comes right after Domain, in the heading and in each row, while the export keeps Decision
    // after the figures
    public function testTheDecisionColumnComesSecond()
    {
        $page = file_get_contents(DIR_ROOT . '/domains/renew-or-drop.php');
        $this->assertStringContainsString("<th><?php echo _('Domain'); ?></th>\n            <th><?php echo _('Decision'); ?></th>\n            <th><?php echo _('Expiry Date'); ?></th>", $page);
        $this->assertSame(1, substr_count($page, "<th><?php echo _('Decision'); ?></th>"));
        $body = substr($page, strpos($page, '<tbody>'));
        $domain = strpos($body, '<td><a href="edit.php?did=');
        $decision = strpos($body, '<td id="domainmod-decision-');
        $expiry = strpos($body, "<td data-order=\"<?php echo htmlspecialchars((string) \$row['expiry_date']");
        $this->assertNotFalse($domain);
        $this->assertGreaterThan($domain, $decision);
        $this->assertGreaterThan($decision, $expiry);
        // with no other cell between the Domain cell and the Decision cell
        $this->assertStringContainsString("<span class=\"badge text-bg-info ms-1\"><?php echo _('For Sale'); ?></span><?php\n                } ?></td>\n                <td id=\"domainmod-decision-", $body);
        $this->assertSame(1, substr_count(substr($body, $domain, $decision - $domain), '<td'));
        $this->assertStringContainsString("array_push(\$headings, _('Decision'), _('Last Time'), _('Currency'));", $page);
        $this->assertStringContainsString("\$headings = array(_('Domain'), _('Expiry Date'), _('Days Left'), _('Auto-Renewal'), _('Renewal Cost'));", $page);
        // and each exported row's values in the same order as the headings
        $this->assertStringContainsString("\$cells = array(\$row['domain'], \$row['unset'] ? '' : \$row['expiry_date'], \$days_left_text(\$row), \$yes_no(\$row['autorenew']),", $page);
        $this->assertStringContainsString("array_push(\$cells, DomainMOD\\RenewalDecision::label(\$row['state']), \$row['last_time'], \$viewer_currency['s_default_currency']);\n        \$export->writeRow(\$export_file, \$cells);", $page);
    }

    // The table is narrower than the export (Greg's choice, 2026-12-07): Days Left and Auto-Renewal are small lines in the
    // Expiry Date cell, the offer count is a small line in the Highest Offer cell, and Purchase and Recorded Costs aren't
    // in the table. The export keeps every one of those columns.
    public function testTheTableFoldsColumnsTheExportKeeps()
    {
        $page = file_get_contents(DIR_ROOT . '/domains/renew-or-drop.php');
        $thead = substr($page, strpos($page, '<thead>'), strpos($page, '</thead>') - strpos($page, '<thead>'));
        preg_match_all("/<th[^>]*><\\?php echo _\\('([^']+)'\\)/", $thead, $headings);
        $this->assertSame(array('Domain', 'Decision', 'Expiry Date', 'Renewal Cost', 'Recorded Profit or Loss', 'Asking Price',
            'Highest Offer'), $headings[1]);
        foreach (array('Days Left', 'Auto-Renewal', 'Purchase', 'Recorded Costs', 'Offers') as $removed) {
            $this->assertStringNotContainsString("_('" . $removed . "')", $thead, $removed);
        }
        // Each row draws one cell per heading, and each optional part (the ledger, for sale, and offers) draws its one
        // heading and its one cell under the same check, so the cells line up whichever parts are there
        $body = substr($page, strpos($page, '<tbody>'), strpos($page, '</tbody>') - strpos($page, '<tbody>'));
        $this->assertSame(count($headings[1]), substr_count($body, '<td'));
        $gated = function ($html, $part, $tag) {
            $at = strpos($html, "if (\$parts['" . $part . "']) {");
            $this->assertNotFalse($at, $part);
            $next = strpos($html, 'if ($parts[', $at + 1);
            $end = strpos($html, '</tr>', $at);
            return substr_count(substr($html, $at, ($next !== false && $next < $end ? $next : $end) - $at), $tag);
        };
        foreach (array('ledger', 'for_sale', 'offers') as $part) {
            $this->assertSame(1, $gated($thead, $part, '<th'), $part . ' heading');
            $this->assertSame(1, $gated($body, $part, '<td'), $part . ' cell');
        }
        // The folded lines
        $this->assertStringContainsString("if (!\$row['unset']) echo '<div class=\"small text-body-secondary\">' . htmlspecialchars(\$days_away_text((int) \$row['days_left']), ENT_QUOTES, 'UTF-8') . '</div>';", $body);
        $this->assertStringContainsString("if ((string) \$row['autorenew'] === '1') echo '<div class=\"small text-body-secondary\">' . _('Auto-renews') . '</div>';", $body);
        $this->assertStringContainsString("ngettext('%s offer or inquiry', '%s offers or inquiries', (int) \$summary['count'])", $body);
        // and the count is the Highest Offer cell's small link to the domain's offers, with the latest offer's date
        $highest = substr($body, strpos($body, '<td data-order="<?php echo DomainMOD\\DomainOffers::highestOrder($summary); ?>">'));
        $highest = substr($highest, 0, strpos($highest, '</td>'));
        $this->assertStringContainsString('<div class="small"><a href="edit.php?did=<?php echo (int) $row[\'id\']; ?>#domainmod-section-offers" data-bs-toggle="tooltip" data-bs-title="<?php echo htmlspecialchars($latest, ENT_QUOTES, \'UTF-8\'); ?>"><?php echo htmlspecialchars($offer_count, ENT_QUOTES, \'UTF-8\'); ?><span class="visually-hidden">, <?php echo htmlspecialchars($latest, ENT_QUOTES, \'UTF-8\'); ?></span></a></div>', $highest);
        $this->assertStringContainsString("if (\$days === 0) return _('Today');", $page);
        $this->assertStringContainsString("ngettext('In %s day', 'In %s days', \$days)", $page);
        $this->assertStringContainsString("ngettext('%s day ago', '%s days ago', -\$days)", $page);
        // Expiry Date and Highest Offer keep sorting by the date and the amount
        $this->assertStringContainsString("<td data-order=\"<?php echo htmlspecialchars((string) \$row['expiry_date'], ENT_QUOTES, 'UTF-8'); ?>\">", $body);
        $this->assertStringContainsString("<td data-order=\"<?php echo DomainMOD\\DomainOffers::highestOrder(\$summary); ?>\">", $body);
        // The export still has every column
        $this->assertStringContainsString("\$headings = array(_('Domain'), _('Expiry Date'), _('Days Left'), _('Auto-Renewal'), _('Renewal Cost'));", $page);
        $this->assertStringContainsString("array_push(\$headings, _('Purchase'), _('Recorded Costs'), _('Recorded Profit or Loss'), _('Complete'));", $page);
        $this->assertStringContainsString("array_push(\$headings, _('Offers'), _('Highest Offer'));", $page);
    }

    // The help text links Profit and Loss where the sentence names it, not as a bare link after the sentence
    public function testTheHelpTextLinksProfitAndLossInPlace()
    {
        $page = file_get_contents(DIR_ROOT . '/domains/renew-or-drop.php');
        $this->assertStringContainsString("echo sprintf(htmlspecialchars(_(\"The recorded figures count only what's recorded in %sProfit and Loss%s, so renewals that weren't recorded aren't counted.\"), ENT_QUOTES, 'UTF-8'), '<a href=\"' . WEB_ROOT . '/reporting/domains/profit-loss.php\">', '</a>');", $page);
        $this->assertStringContainsString("// TRANSLATORS: The two %s wrap the link to the Profit and Loss report and must stay.\necho sprintf(htmlspecialchars(_(\"The recorded figures", $page);
        $this->assertSame(1, substr_count($page, '/reporting/domains/profit-loss.php'), 'the sentence is the only link to Profit and Loss');
    }

    // The filter bar (the window, the Decision filter, and Show) has no link out to Domain Renewals
    public function testTheFilterBarHasNoDomainRenewalsLink()
    {
        $page = file_get_contents(DIR_ROOT . '/domains/renew-or-drop.php');
        $start = strpos($page, '<form method="get" action="<?php echo DomainMOD\\RenewOrDropReport::PAGE; ?>#domain-list"');
        $this->assertNotFalse($start);
        $form = substr($page, $start, strpos($page, '</form>', $start) - $start);
        $this->assertStringContainsString("_('Show')", $form);
        $this->assertStringNotContainsString('upcoming-renewals.php', $form);
        $this->assertStringNotContainsString("_('See Domain Renewals')", $form);
    }

    // An SQLite stand-in for the tables the report reads
    private static function database()
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY, domain, expiry_date, autorenew, active, fee_id, total_cost,
            renewal_decision, renewal_decision_expiry, renewal_decision_date, for_sale, asking_price, sale_currency_id,
            update_time)");
        $pdo->exec("CREATE TABLE fees (id INTEGER PRIMARY KEY, currency_id)");
        $pdo->exec("CREATE TABLE currencies (id INTEGER PRIMARY KEY, currency)");
        $pdo->exec("CREATE TABLE currency_conversions (id INTEGER PRIMARY KEY, currency_id, user_id, conversion)");
        $pdo->exec("INSERT INTO currencies VALUES (1, 'USD'), (2, 'EUR')");
        $pdo->exec("INSERT INTO fees VALUES (1, 1), (2, 2)");
        $pdo->exec("INSERT INTO currency_conversions VALUES (1, 1, 4, '1.0000')");
        $insert = $pdo->prepare("INSERT INTO domains VALUES (?, ?, ?, ?, ?, ?, '12.50', ?, ?, '2026-11-01', '0', '0.00', '0', '')");
        foreach (array(
            array(1, 'keep.example', '2027-01-03', '0', '1', 1, '1', '2027-01-03'),
            array(2, 'soon.example', '2026-12-10', '1', '1', 1, '0', '1970-01-01'),
            array(3, 'lapsed.example', '2026-11-30', '1', '1', 1, '2', '2026-11-30'),
            array(4, 'moved.example', '2027-01-02', '1', '3', 1, '2', '2026-01-02'),
            array(5, 'nofee.example', '2026-12-12', '1', '1', 9, '0', '1970-01-01'),
            array(6, 'norate.example', '2026-12-12', '1', '1', 2, '0', '1970-01-01'),
            array(7, 'old.example', '2026-12-01', '1', '1', 1, '1', '2025-12-01'),
            array(8, 'sold.example', '2026-12-10', '1', '10', 1, '2', '2026-12-10'),
            array(9, 'later.example', '2027-03-01', '1', '1', 1, '0', '1970-01-01'),
            array(10, 'unset.example', '1970-01-01', '0', '1', 1, '0', '1970-01-01')) as $values) {
            $insert->execute($values);
        }
        $pdo->exec("UPDATE domains SET total_cost = '25.00' WHERE id = 4");
        return $pdo;
    }

} //@formatter:on
