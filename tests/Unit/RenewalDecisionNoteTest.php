<?php
/**
 * /tests/Unit/RenewalDecisionNoteTest.php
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
use PHPUnit\Framework\TestCase;

/*
 * The domain edit page's Renewal Decision note ("For the renewal due <date>") showed the saved expiry date and didn't
 * follow a new date typed before saving, though the Save stores a new choice for the date it saves. The note now
 * carries its text with a stand-in for the date (RenewalDecision::renewalNoteTemplate()), and js/domain-refresh.js
 * names the typed date once the menu differs from how it was drawn.
 */
class RenewalDecisionNoteTest extends TestCase
{
    protected function tearDown(): void
    {
        DomainInvesting::resetAvailable();
        \DomainMOD\Form::$field_errors = array();
    }

    private function row()
    {
        return array('renewal_decision' => 1, 'renewal_decision_expiry' => '2026-12-20', 'expiry_date' => '2026-12-20',
            'active' => 1, 'autorenew' => 0);
    }

    public function testTheTemplateIsTheNoteWithAStandInForTheDate()
    {
        $this->assertSame('For the renewal due {date}', RenewalDecision::renewalNoteTemplate());
        $this->assertSame(RenewalDecision::renewalNote('2027-01-05'),
            str_replace(RenewalDecision::NOTE_DATE, '2027-01-05', RenewalDecision::renewalNoteTemplate()));
    }

    // The menu's note carries the template, the stand-in, and the empty date for the script, beside the drawn note
    public function testTheMenusNoteCarriesTheTemplate()
    {
        $field = RenewalDecision::fieldState($this->row(), '2026-12-06');
        $html = RenewalDecision::editField(new \DomainMOD\Form(), $field, '1', '1', '2026-12-20', 'g');
        $this->assertStringContainsString('<div class="form-text" id="new_renewal_decision_help" data-domainmod-decision-note'
            . ' data-domainmod-decision-note-template="For the renewal due {date}" data-domainmod-decision-note-date="{date}"'
            . ' data-domainmod-decision-not-set="1970-01-01" data-domainmod-decision-drawn-note="For the renewal due 2026-12-20">'
            . 'For the renewal due 2026-12-20</div>', $html);
    }

    // A failed Save that draws a new choice's note for the typed date keeps the drawn choice's own note for the script,
    // which shows it if the menu is set back
    public function testAFailedSaveKeepsTheDrawnChoicesNote()
    {
        $field = RenewalDecision::fieldState($this->row(), '2026-12-06');
        $field['drawn_note'] = $field['note'];
        $field['note'] = RenewalDecision::renewalNote('2031-02-03');
        $html = RenewalDecision::editField(new \DomainMOD\Form(), $field, '2', '1', '2026-12-20', 'g');
        $this->assertStringContainsString(' data-domainmod-decision-drawn-note="For the renewal due 2026-12-20">'
            . 'For the renewal due 2031-02-03</div>', $html);
        $page = file_get_contents(dirname(__DIR__, 2) . '/domains/edit.php');
        $this->assertStringContainsString("\$decision_field['drawn_note'] = \$decision_field['note'];", $page);
        // The saved decision's warnings are kept, hidden beside the new choice's note, so the script can show them again
        // if the menu is set back (a failed Save used to leave them out)
        $field['warnings'] = array('A saved warning');
        $field['extra_hidden'] = true;
        $html = RenewalDecision::editField(new \DomainMOD\Form(), $field, '2', '1', '2026-12-20', 'g');
        $this->assertMatchesRegularExpression('#<div data-domainmod-decision-extra hidden>.*A saved warning#s', $html);
        unset($field['extra_hidden']);
        $this->assertStringContainsString('<div data-domainmod-decision-extra>', RenewalDecision::editField(new \DomainMOD\Form(), $field, '2', '1', '2026-12-20', 'g'));
        $this->assertStringNotContainsString("\$decision_field['warnings'] = array();", $page);
        $this->assertMatchesRegularExpression("/\\\$decision_field\\['note'\\] = DomainMOD\\\\RenewalDecision::renewalNote\\(\\\$new_expiry_date\\);\\s*\\n\\s*\\\$decision_field\\['extra_hidden'\\] = true;/", $page);
        // and the note names only a real date, such as never 2027-02-30, which Save refuses
        $this->assertMatchesRegularExpression("/if \\(\\\$decision_pending && DomainMOD\\\\RenewalDecision::isSetDate\\(\\\$new_expiry_date\\)\\s*\\n\\s*&& \\(new DomainMOD\\\\Date\\(\\)\\)->checkDateFormat\\(\\\$new_expiry_date\\)\\) \\{\\s*\\n\\s*\\\$decision_field\\['note'\\] = /", $page);
        $script = file_get_contents(dirname(__DIR__, 2) . '/js/domain-refresh.js');
        $this->assertStringContainsString("note.getAttribute('data-domainmod-decision-drawn-note')", $script);
        // The saved decision's warnings are hidden beside a new choice's note
        $this->assertStringContainsString("var extra = wrapper ? wrapper.querySelector('[data-domainmod-decision-extra]') : null;\n        if (extra) extra.hidden = pending;", $script);
        // The note is matched once to the date Flatpickr leaves in the field, which can differ from the one drawn
        $this->assertMatchesRegularExpression("/\\n    update\\(\\);\\n\\}\\)\\(\\);\\s*$/", $script);
        $page = file_get_contents(dirname(__DIR__, 2) . '/domains/edit.php');
        $footer = strpos($page, "layout/date-picker-footer.inc.php'");
        $this->assertNotFalse($footer);
        $this->assertLessThan(strpos($page, "assetUrl('js/domain-refresh.js')"), $footer);
    }

    // A closed domain's text has no menu, so no note to follow the date
    public function testAClosedDomainHasNoTemplate()
    {
        $field = RenewalDecision::fieldState(array('active' => 0) + $this->row(), '2026-12-06');
        $html = RenewalDecision::editField(new \DomainMOD\Form(), $field, $field['value'], $field['value'], '2026-12-20', 'g');
        $this->assertStringNotContainsString('data-domainmod-decision-note-template', $html);
    }

    // The script follows the Expiry Date field and the menu, and takes the note a Refresh draws as the one to fall back on
    public function testTheScriptFollowsTheDateAndTheMenu()
    {
        $script = file_get_contents(dirname(__DIR__, 2) . '/js/domain-refresh.js');
        foreach (array("date_field.addEventListener('input', update);", "date_field.addEventListener('change', update);",
            "select.addEventListener('change', update);", "wrapper.dispatchEvent(new CustomEvent('domainmod:decision-updated', {detail: {note: data.note}}));",
            "if (event.detail && typeof event.detail.note === 'string') drawn_note = event.detail.note;",
            "wrapper.addEventListener('domainmod:decision-updated'", "select.value !== drawn.value") as $piece) {
            $this->assertStringContainsString($piece, $script);
        }
        // A Refresh that disables the menu (the domain was closed in another tab) also sets the note back
        $mismatch = substr($script, strpos($script, 'status.textContent = data.status_changed;'));
        $mismatch = substr($mismatch, 0, strpos($mismatch, 'return;'));
        $this->assertStringContainsString("wrapper.dispatchEvent(new CustomEvent('domainmod:decision-updated'));", $mismatch);
        // The script is loaded by the edit page whether or not the domain can be refreshed
        $page = file_get_contents(dirname(__DIR__, 2) . '/domains/edit.php');
        $this->assertStringContainsString("<script src=\"<?php echo \$layout->assetUrl('js/domain-refresh.js'); ?>\"></script>", $page);
    }
}
//@formatter:on
