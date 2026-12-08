<?php
/**
 * /tests/Unit/PorkbunFlagsTest.php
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

use DomainMOD\Format;
use DomainMOD\Log;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\ScriptedPorkbun;
use PHPUnit\Framework\TestCase;

/*
 * Porkbun's whoisPrivacy and autoRenew flags were read as on whenever they weren't empty, so 0, Porkbun's "off", was
 * imported as on. They're now read as Porkbun documents them: 1 is on and 0 is off, as integers since API v3.31, and as
 * the string "1" and the number 0 before that. A flag that can't be read leaves its status unknown, so the Domain Queue
 * looks the domain up again rather than importing the wrong setting.
 */
class PorkbunFlagsTest extends TestCase
{
    protected $log;

    protected function porkbun(array $responses)
    {
        $this->log = $this->createMock(Log::class);
        $porkbun = Instance::withoutConstructor(ScriptedPorkbun::class, array('log' => $this->log, 'format' => new Format()));
        $porkbun->responses = $responses;
        return $porkbun;
    }

    /*
     * A one-domain answer from POST /domain/listAll for example.com (ScriptedPorkbun's example page), with its flags
     * set to $flags. A flag whose key isn't in $flags is left out, and a null value is sent as JSON null.
     */
    protected static function details(array $flags)
    {
        $answer = json_decode(ScriptedPorkbun::listPage(array('example.com')), true);
        unset($answer['domains'][0]['whoisPrivacy'], $answer['domains'][0]['autoRenew']);
        $answer['domains'][0] = array_merge($answer['domains'][0], $flags);
        return json_encode($answer);
    }

    // The privacy and auto renewal statuses getFullInfo() gives for an answer with these flags
    protected function statuses(array $flags)
    {
        $porkbun = $this->porkbun(array(self::details($flags), '{"status":"SUCCESS","ns":["ns1.example.com","ns2.example.com"]}'));
        list(, , $privacy_status, $autorenewal_status) = $porkbun->getFullInfo('key', 'secret', 'example.com');
        return array($privacy_status, $autorenewal_status);
    }

    // The documented integers, and the forms Porkbun sent before v3.31 ("1" for on, 0 for off)
    public function testDocumentedAndOlderFlagsAreRead()
    {
        $cases = array(
            'privacy on, auto renewal off' => array(1, 0, array('1', '0')),
            'privacy off, auto renewal on' => array(0, 1, array('0', '1')),
            'both off' => array(0, 0, array('0', '0')),
            'both on' => array(1, 1, array('1', '1')),
            'before v3.31' => array('1', 0, array('1', '0')),
            'before v3.31, the other way' => array(0, '1', array('0', '1')),
        );

        foreach ($cases as $name => list($privacy, $autorenew, $expected)) {
            $this->assertSame($expected, $this->statuses(array('whoisPrivacy' => $privacy, 'autoRenew' => $autorenew)), $name);
        }
    }

    // The string "0" as off, and forms the code before this change read the same way (the empty string, and booleans)
    public function testOtherKnownFormsAreRead()
    {
        $cases = array(
            'strings' => array('0', '1', array('0', '1')),
            'empty strings' => array('', '', array('0', '0')),
            'booleans' => array(true, false, array('1', '0')),
        );

        foreach ($cases as $name => list($privacy, $autorenew, $expected)) {
            $this->assertSame($expected, $this->statuses(array('whoisPrivacy' => $privacy, 'autoRenew' => $autorenew)), $name);
        }
    }

    // A flag that's missing, null, or in any other form leaves the status unknown (looked up again on the next run)
    public function testAFlagThatCannotBeReadLeavesTheStatusUnknown()
    {
        $cases = array(
            'missing' => array(array('autoRenew' => 1), array('', '1')),
            'null' => array(array('whoisPrivacy' => 1, 'autoRenew' => null), array('1', '')),
            'a word' => array(array('whoisPrivacy' => 'yes', 'autoRenew' => 0), array('', '0')),
            'another number' => array(array('whoisPrivacy' => 2, 'autoRenew' => 1), array('', '1')),
            'a list' => array(array('whoisPrivacy' => array(1), 'autoRenew' => 0), array('', '0')),
        );

        foreach ($cases as $name => list($flags, $expected)) {
            $porkbun = $this->porkbun(array(self::details($flags), '{"status":"SUCCESS","ns":["ns1.example.com"]}'));
            $this->log->expects($this->once())->method('error')->with('Unable to read the privacy or auto renewal status');
            list(, , $privacy_status, $autorenewal_status) = $porkbun->getFullInfo('key', 'secret', 'example.com');
            $this->assertSame($expected, array($privacy_status, $autorenewal_status), $name);
        }
    }

    public function testTheFlagHelpersReadEachForm()
    {
        $porkbun = Instance::withoutConstructor(ScriptedPorkbun::class);
        foreach (array(1, '1', true) as $on) {
            $this->assertSame('1', $porkbun->processPrivacy($on), var_export($on, true));
            $this->assertSame('1', $porkbun->processAutorenew($on), var_export($on, true));
        }
        foreach (array(0, '0', false, '') as $off) {
            $this->assertSame('0', $porkbun->processPrivacy($off), var_export($off, true));
            $this->assertSame('0', $porkbun->processAutorenew($off), var_export($off, true));
        }
        foreach (array(null, 2, -1, '01', ' 1', 'on', 'yes', 1.0, array()) as $unknown) {
            $this->assertSame('', $porkbun->processPrivacy($unknown), var_export($unknown, true));
            $this->assertSame('', $porkbun->processAutorenew($unknown), var_export($unknown, true));
        }
    }

} //@formatter:on
