<?php
/**
 * /tests/Unit/RenewalDecisionTest.php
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

use DomainMOD\DomainInvesting;
use DomainMOD\RenewalDecision;
use DomainMOD\Tests\Support\FakeDatabase;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\TestCase;

/*
 * Renew or Drop's renewal decisions (RenewalDecision): the one rule every reader uses, in PHP (current()) and in SQL
 * (currentSql()), which must agree on every combination, the labels, the "Last time" note, the warnings, the edit
 * page's field, and the decision part's schema.
 */
class RenewalDecisionTest extends TestCase
{
    const EXPIRY = '2026-12-20';

    protected function tearDown(): void
    {
        DomainInvesting::resetAvailable();
        \DomainMOD\Form::$field_errors = array();
    }

    // Every combination the rule can meet: each stored decision (and one out of range), for the same, an earlier, a later,
    // and the unset date, on a live domain (Active and Pending Renewal) and a Sold and an Expired one, with a set and an
    // unset expiry date
    public static function combinations()
    {
        $rows = array();
        foreach (array('0', '1', '2', '7') as $decision) {
            foreach (array(self::EXPIRY, '2025-12-20', '2027-12-20', '1970-01-01') as $decision_expiry) {
                foreach (array(self::EXPIRY, '1970-01-01') as $expiry) {
                    foreach (array('1', '3', '0', '10') as $active) {
                        $rows[] = array($decision, $decision_expiry, $expiry, $active);
                    }
                }
            }
        }
        return $rows;
    }

    public function testTheRuleInPhpAndSqlAgreeOnEveryCombination()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE domains (id, active, expiry_date, renewal_decision, renewal_decision_expiry)");
        $insert = $pdo->prepare("INSERT INTO domains VALUES (?, ?, ?, ?, ?)");
        $expected = array();
        foreach (self::combinations() as $id => $row) {
            $insert->execute(array($id, $row[3], $row[2], $row[0], $row[1]));
            $expected[$id] = RenewalDecision::current($row[0], $row[1], $row[2], $row[3]);
        }
        $found = $pdo->query("SELECT id, " . RenewalDecision::currentSql('d') . " FROM domains AS d")->fetchAll(\PDO::FETCH_KEY_PAIR);
        foreach ($expected as $id => $state) {
            $this->assertSame($state, $found[$id], implode(' ', self::combinations()[$id]));
        }
        // and every state comes up somewhere
        $this->assertEqualsCanonicalizing(array_keys(RenewalDecision::labels()), array_values(array_unique($expected)));
    }

    public function testTheRule()
    {
        // Renew and Drop count only for the expiry date they were made for
        $this->assertSame('renew', RenewalDecision::current(1, self::EXPIRY, self::EXPIRY, 1));
        $this->assertSame('drop', RenewalDecision::current('2', self::EXPIRY, self::EXPIRY, '3'));
        $this->assertSame('undecided', RenewalDecision::current(1, '2025-12-20', self::EXPIRY, 1));
        $this->assertSame('undecided', RenewalDecision::current(1, '2027-12-20', self::EXPIRY, 1), 'a date put back earlier');
        // A Drop whose expiry date moved later may have renewed
        $this->assertSame('moved', RenewalDecision::current(2, '2025-12-20', self::EXPIRY, 1));
        $this->assertSame('undecided', RenewalDecision::current(2, '2027-12-20', self::EXPIRY, 1));
        // A date put back to the one the decision was made for brings it back, since it's the same renewal
        $this->assertSame('drop', RenewalDecision::current(2, self::EXPIRY, self::EXPIRY, 1));
        // Sold and Expired domains keep their stored decision, marked closed, whatever the dates
        $this->assertSame('closed_drop', RenewalDecision::current(2, '2025-12-20', self::EXPIRY, 0));
        $this->assertSame('closed_renew', RenewalDecision::current(1, self::EXPIRY, self::EXPIRY, 10));
        $this->assertSame('closed', RenewalDecision::current(0, self::EXPIRY, self::EXPIRY, 10));
        // Anything else stored is Undecided
        foreach (array('7', '-1', 'x', null, '') as $stored) {
            $this->assertSame(RenewalDecision::UNDECIDED, RenewalDecision::stored($stored));
            $this->assertSame('undecided', RenewalDecision::current($stored, self::EXPIRY, self::EXPIRY, 1));
        }
    }

    // A decision belongs only to a set expiry date, the same test for the writers and the rule
    public function testOnlyASetExpiryDateTakesADecision()
    {
        $this->assertTrue(RenewalDecision::isSetDate(self::EXPIRY));
        foreach (array('1970-01-01', '0000-00-00', '1969-12-31', '', null, '2026-12-20 00:00:00', 'x') as $date) {
            $this->assertFalse(RenewalDecision::isSetDate($date), (string) $date);
        }
        $this->assertSame('undecided', RenewalDecision::current(2, '1969-12-31', '1969-12-31', 1));
        $field = RenewalDecision::fieldState(array('renewal_decision' => 0, 'renewal_decision_expiry' => '1970-01-01',
            'expiry_date' => '1969-12-31', 'active' => 1, 'autorenew' => 0), '2026-12-06');
        $this->assertTrue($field['unset']);
        $source = file_get_contents(DIR_ROOT . '/domains/renew-or-drop.php') . file_get_contents(DIR_ROOT . '/domains/edit.php')
            . file_get_contents(DIR_ROOT . '/bulk/main/index.php');
        $this->assertSame(6, substr_count($source, 'DomainMOD\\RenewalDecision::isSetDate('));
    }

    public function testTheLabels()
    {
        $this->assertSame(array(0 => 'Undecided', 1 => 'Renew', 2 => 'Drop'), RenewalDecision::choices());
        $this->assertSame('Date Moved Since Drop', RenewalDecision::label('moved'));
        $this->assertSame('Drop, closed', RenewalDecision::label('closed_drop'));
        $this->assertSame('', RenewalDecision::label('closed'));
        $this->assertSame('', RenewalDecision::label('other'));
        $this->assertSame(array('renew', 'drop', 'undecided', 'moved'), array_keys(RenewalDecision::filterChoices()));
        // The Change History shows the decision's label, never its number
        $this->assertSame('Drop', RenewalDecision::historyLabel('2'));
        $this->assertSame('Undecided', RenewalDecision::historyLabel('0'));
        $this->assertSame('', RenewalDecision::historyLabel(''));
        // The Domains list's badge, blank for Undecided and a closed domain with no decision
        $this->assertSame('', RenewalDecision::badge('undecided'));
        $this->assertSame('', RenewalDecision::badge('closed'));
        $this->assertStringContainsString('>Drop</span>', RenewalDecision::badge('drop'));
        $this->assertStringContainsString('>Renew, closed</span>', RenewalDecision::badge('closed_renew'));
    }

    public function testTheLastTimeNote()
    {
        $this->assertSame('Last time: Renew, for the renewal due 2025-12-20', RenewalDecision::lastTime(1, '2025-12-20', self::EXPIRY, 1));
        $this->assertSame('', RenewalDecision::lastTime(1, self::EXPIRY, self::EXPIRY, 1), 'it still applies');
        $this->assertSame('', RenewalDecision::lastTime(2, '2025-12-20', self::EXPIRY, 1), 'Date Moved Since Drop has its own warning');
        $this->assertSame('', RenewalDecision::lastTime(0, '2025-12-20', self::EXPIRY, 1));
        $this->assertSame('', RenewalDecision::lastTime(1, '2025-12-20', self::EXPIRY, 0), 'a closed domain');
    }

    public function testTheWarnings()
    {
        $this->assertSame(array('Auto-renewal is on, so your registrar may renew it. Turn it off at your registrar.'),
            RenewalDecision::warnings('drop', '1', 10));
        $this->assertSame(array(), RenewalDecision::warnings('drop', '0', 10));
        $this->assertSame(array('Its expiry date moved later after you chose Drop, so it may have renewed. Choose again for this renewal.'),
            RenewalDecision::warnings('moved', '0', 300));
        $this->assertSame(array('Auto-renewal is off. Renew it at your registrar.'), RenewalDecision::warnings('renew', '0', 30));
        $this->assertSame(array(), RenewalDecision::warnings('renew', '0', 31));
        $this->assertSame(array(), RenewalDecision::warnings('renew', '1', 5));
        $this->assertSame(array("It's still for sale. It comes off sale when you mark it Expired."), RenewalDecision::warnings('drop', '0', 5, true));
        $this->assertSame(array("It's past its expiry date. Mark it Expired once you're sure it has lapsed."), RenewalDecision::warnings('drop', '0', -1));
        $this->assertSame(array(), RenewalDecision::warnings('undecided', '1', -1));
        // As text with an icon, never colour alone, and escaped
        $html = RenewalDecision::warningsHtml(array('a <b>'));
        $this->assertStringContainsString('bi-exclamation-triangle', $html);
        $this->assertStringContainsString('a &lt;b&gt;', $html);
    }

    public function testDaysLeftByTheCalendar()
    {
        $this->assertSame(0, RenewalDecision::daysLeft('2026-12-06', '2026-12-06'));
        $this->assertSame(14, RenewalDecision::daysLeft(self::EXPIRY, '2026-12-06'));
        $this->assertSame(-1, RenewalDecision::daysLeft('2026-12-05', '2026-12-06'));
        // Across a daylight saving change, and past 2038
        $this->assertSame(1, RenewalDecision::daysLeft('2026-03-09', '2026-03-08'));
        $this->assertSame(365, RenewalDecision::daysLeft('2041-01-01', '2040-01-02'));
    }

    // The edit page's field: the fourth choice only in the Date Moved Since Drop state, preselected, and a disabled menu
    // with "Set its expiry date first" for an unset expiry date
    public function testTheEditFieldState()
    {
        $row = array('renewal_decision' => 2, 'renewal_decision_expiry' => '2025-12-20', 'expiry_date' => self::EXPIRY,
            'active' => 1, 'autorenew' => 0, 'for_sale' => null);
        $field = RenewalDecision::fieldState($row, '2026-12-06');
        $this->assertSame('moved', $field['state']);
        $this->assertSame(array('0', '1', '2', 'moved'), array_map('strval', array_keys($field['options'])));
        $this->assertSame('moved', $field['value']);
        $this->assertSame('For the renewal due 2026-12-20', $field['note']);
        $this->assertCount(1, $field['warnings']);

        $field = RenewalDecision::fieldState(array('expiry_date' => '1970-01-01') + $row, '2026-12-06');
        $this->assertTrue($field['unset']);
        $this->assertSame('Set its expiry date first', $field['note']);
        $this->assertSame(array(), $field['warnings']);
        $html = RenewalDecision::editField(new \DomainMOD\Form(), $field, $field['value'], $field['value'], '1970-01-01', 'g');
        $this->assertMatchesRegularExpression('/<select[^>]+id="new_renewal_decision"[^>]* disabled/', $html);

        $field = RenewalDecision::fieldState(array('renewal_decision' => 1, 'renewal_decision_expiry' => self::EXPIRY) + $row, '2026-12-06');
        $this->assertSame('1', $field['value']);
        $this->assertSame(array('0', '1', '2'), array_map('strval', array_keys($field['options'])));
        $html = RenewalDecision::editField(new \DomainMOD\Form(), $field, '2', '1', self::EXPIRY, 'g');
        // The posted choice is shown, and the drawn values are carried, never the posted one
        $this->assertStringContainsString('<option value="2" dir="auto" selected>', $html);
        $this->assertStringContainsString('name="new_renewal_decision_drawn" value="1"', $html);
        $this->assertStringContainsString('name="new_renewal_decision_expiry_drawn" value="' . self::EXPIRY . '"', $html);

        // A closed domain and read-only users get text, with the drawn values still carried
        $field = RenewalDecision::fieldState(array('active' => 0) + $row, '2026-12-06');
        $html = RenewalDecision::editField(new \DomainMOD\Form(), $field, $field['value'], $field['value'], self::EXPIRY, 'g');
        $this->assertStringNotContainsString('<select', $html);
        $this->assertStringContainsString('Drop, closed', $html);
        $this->assertSame('text', RenewalDecision::refreshData($field)['form']);
        $html = RenewalDecision::editField(new \DomainMOD\Form(), RenewalDecision::fieldState($row, '2026-12-06'), 'moved', 'moved', self::EXPIRY, 'g', true);
        $this->assertStringNotContainsString('<select', $html);
    }

    // A choice refused because the domain was closed after the form was drawn says why, even though the domain's field is
    // now text
    public function testAClosedDomainsFieldShowsWhyAChoiceWasRefused()
    {
        $form = new \DomainMOD\Form();
        $form->addFieldError('new_renewal_decision', RenewalDecision::closedMessage());
        $field = RenewalDecision::fieldState(array('renewal_decision' => 0, 'renewal_decision_expiry' => '1970-01-01',
            'expiry_date' => self::EXPIRY, 'active' => 0, 'autorenew' => 0), '2026-12-06');
        $html = RenewalDecision::editField($form, $field, '2', '0', self::EXPIRY, 'g');
        $this->assertStringNotContainsString('<select', $html);
        $this->assertStringContainsString('This domain is Sold or Expired, so it has no renewal decision to make.', $html);
    }

    public function testTheRefreshAnswer()
    {
        $row = array('renewal_decision' => 2, 'renewal_decision_expiry' => '2025-12-20', 'expiry_date' => self::EXPIRY,
            'active' => 1, 'autorenew' => 1);
        $data = RenewalDecision::refreshData(RenewalDecision::fieldState($row, '2026-12-06'));
        $this->assertSame('select', $data['form']);
        $this->assertSame('moved', $data['value']);
        $this->assertSame(array('moved', 'Date Moved Since Drop (choose again)'), end($data['options']));
        $this->assertFalse($data['disabled']);
        $this->assertSame(self::EXPIRY, $data['expiry']);
        $this->assertStringContainsString('may have renewed', $data['extra']);
    }

    // The decision part: its own version and shapes, checked like the other parts
    public function testTheDecisionPart()
    {
        $this->assertSame(array('for_sale', 'offers', 'ledger', 'decision'), array_keys(DomainInvesting::PART_VERSIONS));
        $this->assertSame(array_keys(DomainInvesting::COLUMN_SHAPES), array_keys(DomainInvesting::PART_VERSIONS));
        $this->assertSame(array('domains' => array('renewal_decision', 'renewal_decision_expiry', 'renewal_decision_date'),
            'user_settings' => array('display_domain_renewal_decision')), array_map('array_keys', DomainInvesting::COLUMN_SHAPES['decision']));
        $this->assertSame(array_map('array_keys', DomainInvesting::COLUMN_SHAPES['decision']),
            array_map('array_keys', DomainInvesting::COLUMN_DEFINITIONS['decision']));
        // Before the part's version, it isn't there, whatever its columns are
        $this->assertFalse(DomainInvesting::isAvailable(new FakeDatabase(array('SELECT db_version' => '5.0.0')), 'decision'));
        $this->assertFalse(DomainInvesting::isAvailable(new FakeDatabase(array('SELECT db_version' => new \RuntimeException('no'))), 'decision'));
        // A saved list's SQL that reads the decision columns needs the part (Raw List), but a custom field of the same name doesn't
        $this->assertSame(array('decision'), DomainInvesting::sqlUsesInvesting("AND " . RenewalDecision::currentSql('d') . " = 'drop'"));
        $this->assertSame(array(), DomainInvesting::sqlUsesInvesting("AND dfd.renewal_decision = 'x'"));
        $this->assertSame(array(), DomainInvesting::sqlUsesInvesting("AND d.domain LIKE 'd.renewal_decision'"));
    }

    // The install and the update add the same columns and key
    public function testTheInstallHasTheColumns()
    {
        $install = file_get_contents(DIR_ROOT . '/install/go.php');
        foreach (DomainInvesting::COLUMN_DEFINITIONS['decision'] as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $this->assertStringContainsString('`' . $column . '` ' . $definition[0] . ' NOT NULL DEFAULT ' . $definition[1], $install, $column);
            }
        }
        $this->assertStringContainsString(DomainInvesting::DECISION_KEY_SQL, $install);
    }

    // The expiry email marks a Drop domain "*DROPPING*" in both versions, and a row read without the decision never
    public function testTheExpiryEmailMarksDropDomains()
    {
        $email = Instance::withoutConstructor(\DomainMOD\Email::class, array('full_url' => 'https://example.test'));
        $drop = (object) array('id' => 1, 'domain' => 'drop.example', 'expiry_date' => '2026-12-10', 'active' => '1',
            'renewal_decision' => '2', 'renewal_decision_expiry' => '2026-12-10');
        $overdue_drop = (object) array('id' => 2, 'domain' => 'gone.example', 'expiry_date' => '2026-12-01', 'active' => '1',
            'renewal_decision' => '2', 'renewal_decision_expiry' => '2026-12-01');
        $renew = (object) array('id' => 3, 'domain' => 'keep.example', 'expiry_date' => '2026-12-10', 'active' => '1',
            'renewal_decision' => '1', 'renewal_decision_expiry' => '2026-12-10');
        $old = (object) array('id' => 4, 'domain' => 'old.example', 'expiry_date' => '2026-12-10');
        $text = $email->showDomainsText(array($drop, $overdue_drop, $renew, $old), '2026-12-06');
        $this->assertStringContainsString("2026-12-10 - drop.example *DROPPING*\n", $text);
        $this->assertStringContainsString("2026-12-01 - gone.example *EXPIRED* *DROPPING*\n", $text);
        $this->assertStringContainsString("2026-12-10 - keep.example\n", $text);
        $this->assertStringContainsString("2026-12-10 - old.example\n", $text);
        $html = $email->showDomainsHtml(array($drop, $renew, $old), '2026-12-06');
        $this->assertSame(1, substr_count($html, '*DROPPING*'));
        $this->assertFalse(\DomainMOD\Email::isDropping($old));
    }

} //@formatter:on
