<?php
/**
 * /tests/Unit/FormFieldNamesTest.php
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

use PHPUnit\Framework\TestCase;

/*
 * Every field in Edit Domain's and Add Domain's form has its own name and id (5.01.0). Two fields with one name post
 * only the later one, so a value typed in the first is saved from the second (the Profit and Loss Sale block's Currency
 * once shared the For Sale section's name, and a sale entered in EUR was saved in the For Sale currency), and a shared
 * id sends a label or an error message to the wrong field. The page's own fields and those drawn by each class method
 * it calls inside the form are read from the source, and no name or id may be written twice, in one of them or in
 * two. (A radio group's buttons share their name, so a group counts once in each source.)
 */
class FormFieldNamesTest extends TestCase
{
    // Form's methods whose first argument is the field's name, by the id each writes for it: Form::fieldId() of the
    // name, the name itself, or none (showSwitch() takes the name third and uses it as the id, showRadioOption() writes
    // the name and its value, and showDomainPicker() is given the name of the list it fills, writes no name of its own,
    // and writes four ids made from the list's)
    const BY_FIELD_ID = 'showInputText|showSavedPassword|showInputTextarea|showDropdownTop|showHostingServiceMenu';
    const PICKER = 'showDomainPicker';
    const BY_NAME = 'showCheckbox|showMultipleSelectTop|showHostingServicesMenu';
    const NO_ID = 'showInputHidden';

    public function testEditDomainFieldsAreUnique(): void
    {
        $this->assertUnique('domains/edit.php');
    }

    public function testAddDomainFieldsAreUnique(): void
    {
        $this->assertUnique('domains/add.php');
    }

    // (the check itself finds a name two sources share)
    public function testASharedNameIsFound(): void
    {
        $sources = array(array('page', self::fields("\$form->showDropdownTop('new_sale_currency_id', _('Currency'), '', '', '');")),
            array('block', self::fields("\$html .= \$form->showDropdownTop('new_sale_currency_id', _('Currency'), \$help, '', '');")));
        $this->assertSame(array('name new_sale_currency_id' => array('page', 'block'), 'id domainmod-field-new_sale_currency_id'
            => array('page', 'block')), self::shared($sources));
        // (and one written twice in one source, and an id another helper writes from a name)
        $this->assertSame(array('name new_domain' => array('page', 'page'), 'id domainmod-field-new_domain' => array('page', 'page')),
            self::shared(array(array('page', self::fields("->showInputText('new_domain', 'a'); ->showInputText('new_domain', 'b');")))));
        $this->assertSame(array('id new_confirm' => array('page', 'helper')), self::shared(array(
            array('page', self::fields("->showCheckbox('new_confirm', '1', 'Confirm');")),
            array('helper', self::fields('<input type="checkbox" name="confirmation" id="new_confirm">')))));
        // (a call written over two lines counts too)
        $this->assertSame(array('page', 'page'), self::shared(array(array('page',
            self::fields("->showDropdownTop('new_kind', 'A'); ->showDropdownTop(\n            'new_kind', 'B');"))))['name new_kind']);
        $this->assertSame(array('page', 'page'), self::shared(array(array('page', self::fields("->showSwitch(_('On'), '',\n"
            . "            'new_on', '1', '', ''); ->showCheckbox('new_on', '1', 'On');"))))['id new_on']);
        // (data-name and data-id attributes aren't fields)
        $this->assertSame(array('names' => array(), 'ids' => array()), self::fields('<div data-name="new_kind" data-id="new_kind">'));
        // (a radio group's buttons share one name, each with its own id)
        $radios = self::fields("->showRadioOption('new_kind', '1', 'A'); ->showRadioOption(\n            'new_kind',\n            '2', 'B');");
        $this->assertSame(array(), self::shared(array(array('page', $radios))));
        $this->assertSame(array('names' => array('new_kind'), 'ids' => array('new_kind1', 'new_kind2')), $radios);
        // (the domain picker names the list it fills, which it doesn't submit, and has ids of its own)
        $picker = self::fields("->showInputTextarea('new_domain_list', 'List'); ->showDomainPicker('new_domain_list', 'Find');");
        $this->assertSame(array(), self::shared(array(array('page', $picker))));
        $this->assertSame(array('new_domain_list'), $picker['names']);
        $this->assertContains('domainmod-field-new_domain_list-picker-more', $picker['ids']);
        // (and a method the form calls twice draws its fields twice)
        $this->assertSame(array('DomainLedger::saleBlockHtml', 'DomainLedger::saleBlockHtml'),
            self::shared(self::drawn("DomainMOD\\DomainLedger::saleBlockHtml(\$form); DomainMOD\\DomainLedger::saleBlockHtml(\$form);"))
            ['name new_sale_price_currency_id']);
    }

    private function assertUnique($page)
    {
        $root = dirname(__DIR__, 2);
        $source = file_get_contents($root . '/' . $page);
        $start = strpos($source, "echo \$form->showFormTop('');");
        $this->assertNotFalse($start, $page);
        $end = strpos($source, "echo \$form->showFormBottom('');", $start);
        $this->assertNotFalse($end, $page);
        $form = substr($source, $start, $end - $start);
        $sources = self::drawn($form);
        $this->assertContains('new_domain', self::fields($form)['names'], $page);
        // (the blocks this check exists for are among them)
        if ($page === 'domains/edit.php') {
            $this->assertContains('DomainInvesting::editFields', array_column($sources, 0));
            $this->assertContains('DomainLedger::saleBlockHtml', array_column($sources, 0));
        }
        $this->assertSame(array(), self::shared($sources), $page);
    }

    /*
     * The fields $code draws, as a list of array(source, fields): its own, then those of each class method it calls,
     * and of the methods of its own class those call in turn, once for each call ($path stops a method that calls
     * itself)
     */
    private static function drawn($code, $label = 'page', $class = '', array $path = array())
    {
        $sources = array(array($label, self::fields($code)));
        preg_match_all('/DomainMOD\\\\([A-Za-z]+)::([A-Za-z]+)\(/', $code, $calls, PREG_SET_ORDER);
        if ($class !== '') {
            preg_match_all('/(?:self|static)::([A-Za-z]+)\(/', $code, $own);
            foreach ($own[1] as $called) $calls[] = array('', $class, $called);
        }
        foreach ($calls as $call) {
            $key = $call[1] . '::' . $call[2];
            if (in_array($key, $path, true) || !method_exists('DomainMOD\\' . $call[1], $call[2])) continue;
            $sources = array_merge($sources, self::drawn(self::body('DomainMOD\\' . $call[1], $call[2]), $key, $call[1],
                array_merge($path, array($key))));
        }
        return array_values(array_filter($sources, function ($source) {
            return $source[1]['names'] || $source[1]['ids'];
        }));
    }

    // A method's source
    private static function body($class, $method)
    {
        $reflection = new \ReflectionMethod($class, $method);
        $lines = file($reflection->getFileName());
        return implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
    }

    // The literal field names and ids in $code, each as often as it's written: names passed to Form's methods or
    // written as name="...", the ids those methods write for them, and ids written as id="..."
    private static function fields($code)
    {
        $named = function ($methods) use ($code) {
            preg_match_all("/->(?:" . $methods . ")\\(\\s*'([A-Za-z0-9_]+)'/", $code, $found);
            return $found[1];
        };
        $by_field_id = $named(self::BY_FIELD_ID);
        $pickers = $named(self::PICKER);
        $by_name = $named(self::BY_NAME);
        preg_match_all("/->showSwitch\\([^;]*?,\\s*'([A-Za-z0-9_]+)',\\s/", $code, $switches);
        preg_match_all("/->showRadioOption\\(\\s*'([A-Za-z0-9_]+)',\\s*'([^']*)'/", $code, $radios);
        preg_match_all('/(?<![\\w-])name="([A-Za-z0-9_]+)/', $code, $written);
        $names = array_merge($by_field_id, $by_name, $named(self::NO_ID), $switches[1], array_unique($radios[1]), $written[1]);
        preg_match_all('/(?<![\\w-])id="([A-Za-z][A-Za-z0-9_-]*)"/', $code, $ids);
        $ids = array_merge($ids[1], array_map(function ($name) {
            return 'domainmod-field-' . $name;
        }, $by_field_id), $by_name, $switches[1], array_map(function ($name, $value) {
            return $name . $value;
        }, $radios[1], $radios[2]));
        foreach ($pickers as $name) {
            foreach (array('', '-label', '-help', '-more') as $suffix) $ids[] = 'domainmod-field-' . $name . '-picker' . $suffix;
        }
        return array('names' => $names, 'ids' => $ids);
    }

    // Each name and id written more than once, with the sources that write it
    private static function shared(array $sources)
    {
        $found = array();
        foreach ($sources as list($label, $fields)) {
            foreach ($fields['names'] as $name) $found['name ' . $name][] = $label;
            foreach ($fields['ids'] as $id) $found['id ' . $id][] = $label;
        }
        return array_filter($found, function ($labels) {
            return count($labels) > 1;
        });
    }
} //@formatter:on
