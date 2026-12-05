<?php
/**
 * /tests/Unit/FormRadioOptionTest.php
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

use DomainMOD\Form;
use PHPUnit\Framework\TestCase;

/*
 * Form::showRadioOption() marks a radio button with its group's mistake only when asked, so the radio buttons of a group
 * with a mistake are marked as the other fields are, and the first one gets the focus
 */
class FormRadioOptionTest extends TestCase
{
    protected function setUp(): void
    {
        Form::$field_errors = array();
        Form::$error_focus_used = false;
        Form::$field_errors_shown = array();
    }

    private function input($html)
    {
        $this->assertSame(1, preg_match('/<input [^>]*>/', $html, $matches));
        return $matches[0];
    }

    public function testWithoutAMistakeNothingIsMarked()
    {
        $input = $this->input((new Form())->showRadioOption('choice[1]', '23', 'A', '', '', '', true));
        $this->assertStringContainsString('class="form-check-input"', $input);
        $this->assertStringNotContainsString('aria-invalid', $input);
    }

    public function testAGroupsMistakeMarksEachRadioButtonAndFocusesTheFirst()
    {
        Form::$field_errors['choice[1]'] = array('Choose one');
        $form = new Form();
        $first = $this->input($form->showRadioOption('choice[1]', '23', 'A', '', '', '', true));
        $second = $this->input($form->showRadioOption('choice[1]', 'skip', 'B', '', '', '', true));
        foreach (array($first, $second) as $input) {
            $this->assertStringContainsString('class="form-check-input is-invalid"', $input);
            $this->assertStringContainsString(' aria-invalid="true" aria-describedby="domainmod-field-choice-1--error"', $input);
        }
        $this->assertStringContainsString(' autofocus', $first);
        $this->assertStringNotContainsString('autofocus', $second);
        // The message the radio buttons name is the group's own
        $this->assertStringContainsString('id="domainmod-field-choice-1--error">Choose one</div>', $form->errorFeedback('choice[1]'));
    }

    // Existing callers don't ask, so a mistake recorded for their field leaves their radio buttons as they were
    public function testUnlessAskedAMistakeIsntMarked()
    {
        Form::$field_errors['new_domain_id'] = array('Choose one');
        $input = $this->input((new Form())->showRadioOption('new_domain_id', '5', 'A', '', '', ''));
        $this->assertStringContainsString('class="form-check-input"', $input);
        $this->assertStringNotContainsString('aria-invalid', $input);
        $this->assertFalse(Form::$error_focus_used);
    }

} //@formatter:on
