<?php
/**
 * /tests/Unit/FormSwitchHelpTest.php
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
 * Form::showSwitch() and showCheckbox() link their help text to the control with aria-describedby, so a screen reader
 * reads it with the control, and a mistake's message comes first when there is one
 */
class FormSwitchHelpTest extends TestCase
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

    public function testASwitchsHelpTextDescribesIt()
    {
        $html = (new Form())->showSwitch('Use the Watch List', 'Checks domains you want to register.', 'new_use_watch_list', '1', '', '');
        $this->assertStringContainsString('<span id="new_use_watch_list-help">Checks domains you want to register.</span>', $html);
        $this->assertStringContainsString(' aria-describedby="new_use_watch_list-help"', $this->input($html));
    }

    public function testATickBoxsHelpTextDescribesIt()
    {
        $html = (new Form())->showCheckbox('new_remove', '1', 'Remove', 'Clears the saved value.', '', '', '');
        $this->assertStringContainsString('<BR><span id="new_remove-help">Clears the saved value.</span>', $html);
        $this->assertStringContainsString(' aria-describedby="new_remove-help"', $this->input($html));
    }

    public function testWithoutHelpTextNothingIsDescribed()
    {
        $this->assertStringNotContainsString('aria-describedby', (new Form())->showSwitch('On', '', 'new_on', '0', '', ''));
        $this->assertStringNotContainsString('aria-describedby', (new Form())->showCheckbox('new_box', '1', 'Box', '', '', '', ''));
    }

    public function testAMistakeIsDescribedBeforeTheHelpText()
    {
        Form::$field_errors['new_on'] = array('Choose one');
        $input = $this->input((new Form())->showSwitch('On', 'Some help.', 'new_on', '0', '', ''));
        $this->assertStringContainsString(' aria-invalid="true" aria-describedby="new_on-error new_on-help"', $input);
        $this->assertSame(1, substr_count($input, 'aria-describedby'));
    }

    // A label that's already HTML (escaped text, such as a provider's name) isn't escaped twice in its aria-label
    public function testAnEscapedLabelIsntEscapedAgainInItsAriaLabel()
    {
        $input = $this->input((new Form())->showSwitch('Also Sign Out of Research &amp; Development', '', 'new_out', '0', '', ''));
        $this->assertStringContainsString(' aria-label="Also Sign Out of Research &amp; Development"', $input);
        $input = $this->input((new Form())->showSwitch('Tom & Jerry', '', 'new_tj', '0', '', ''));
        $this->assertStringContainsString(' aria-label="Tom &amp; Jerry"', $input);
    }

    // Other fields' attributes are as before
    public function testOtherFieldsAreUnchanged()
    {
        $this->assertSame('', (new Form())->errorAttributes('new_name', 'new_name'));
        Form::$field_errors['new_name'] = array('Enter a name');
        $this->assertSame(' aria-invalid="true" aria-describedby="new_name-error" autofocus', (new Form())->errorAttributes('new_name', 'new_name'));
    }
}
