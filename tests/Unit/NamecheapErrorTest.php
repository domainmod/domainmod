<?php
/**
 * /tests/Unit/NamecheapErrorTest.php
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
//@formatter:off
namespace DomainMOD\Tests\Unit;

use DomainMOD\Format;
use DomainMOD\Log;
use DomainMOD\Namecheap;
use DomainMOD\RegistrarResponse;
use PHPUnit\Framework\TestCase;

/*
 * Namecheap's own error message for a failed call (such as an IP address it doesn't allow) is read from its answer,
 * kept in $last_error for the Domain Queue, and logged, with the API key never kept in full. Auto renewal is read from
 * every domain a getList search finds, since a search for ab.com also finds cab.com.
 */
class NamecheapErrorTest extends TestCase
{
    const API_KEY = 'fake-key-1111111111111111';

    const ERROR_IP = '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="ERROR" xmlns="http://api.namecheap.com/xml.response"><Errors><Error Number="1011150">Invalid request IP: 198.51.100.7</Error></Errors><Warnings /><RequestedCommand>namecheap.domains.getList</RequestedCommand></ApiResponse>';

    const INFO_OK = '<ApiResponse Status="OK" xmlns="http://api.namecheap.com/xml.response"><CommandResponse><DomainGetInfoResult><DomainDetails><ExpiredDate>06/01/2040</ExpiredDate></DomainDetails><Whoisguard Enabled="True" /><DnsDetails><Nameserver>ns1.example.com</Nameserver><Nameserver>ns2.example.com</Nameserver></DnsDetails></DomainGetInfoResult></CommandResponse></ApiResponse>';

    public function testAFailedDomainListKeepsAndLogsNamecheapsMessage()
    {
        $namecheap = $this->namecheap(array('domains.getList' => array(self::ERROR_IP)));
        $logged = array();
        $namecheap->log->method('error')->willReturnCallback(function ($message, $extra = array()) use (&$logged) {
            $logged[] = array($message, $extra);
        });

        $this->assertSame(array('', ''), $namecheap->getDomainList('user', self::API_KEY, '203.0.113.5'));

        $this->assertSame('Invalid request IP: 198.51.100.7 (1011150)', $namecheap->last_error);
        $this->assertCount(1, $logged);
        $this->assertSame('Unable to get domain list', $logged[0][0]);
        $this->assertSame('Invalid request IP: 198.51.100.7 (1011150)', $logged[0][1]['Error']);
        $this->assertStringNotContainsString(self::API_KEY, var_export($logged, true));
    }

    public function testAKeyRepeatedInTheMessageIsMasked()
    {
        $answer = str_replace('Invalid request IP: 198.51.100.7', 'API Key ' . self::API_KEY . ' is invalid', self::ERROR_IP);
        $namecheap = $this->namecheap(array('domains.getList' => array($answer)));

        $namecheap->getDomainList('user', self::API_KEY, '203.0.113.5');

        $this->assertStringNotContainsString(self::API_KEY, $namecheap->last_error);
        $this->assertSame('API Key ' . str_repeat('*', strlen(self::API_KEY)) . ' is invalid (1011150)', $namecheap->last_error);

        // and percent-encoded, byte by byte
        $encoded = implode('', array_map(function ($byte) { return sprintf('%%%02X', ord($byte)); }, str_split(self::API_KEY)));
        $answer = str_replace('Invalid request IP: 198.51.100.7', 'Key ' . $encoded . ' refused', self::ERROR_IP);
        $namecheap = $this->namecheap(array('domains.getList' => array($answer)));
        $namecheap->getDomainList('user', self::API_KEY, '203.0.113.5');
        $this->assertStringNotContainsString(self::API_KEY, rawurldecode($namecheap->last_error));
        $this->assertSame('Key ' . str_repeat('*', strlen(self::API_KEY)) . ' refused (1011150)', $namecheap->last_error);

        // both copies in one answer
        $both = '<ApiResponse Status="ERROR"><Errors><Error>Key ' . self::API_KEY . '</Error><Error>Key ' . $encoded . '</Error></Errors></ApiResponse>';
        $namecheap = $this->namecheap(array('domains.getList' => array($both)));
        $namecheap->getDomainList('user', self::API_KEY, '203.0.113.5');
        $this->assertStringNotContainsString(self::API_KEY, rawurldecode($namecheap->last_error));
        $this->assertSame('Key ' . str_repeat('*', strlen(self::API_KEY)) . ', Key ' . str_repeat('*', strlen(self::API_KEY)), $namecheap->last_error);
    }

    // no answer at all (cURL failed) leaves the message empty, so the Domain Queue falls back to its own reason
    public function testNoAnswerLeavesNoMessageAndASuccessClearsIt()
    {
        $namecheap = $this->namecheap(array('domains.getList' => array(false)));
        $namecheap->last_error = 'An earlier message';
        $this->assertSame(array('', ''), $namecheap->getDomainList('user', self::API_KEY, '203.0.113.5'));
        $this->assertSame('', $namecheap->last_error);

        $namecheap = $this->namecheap(array('domains.getList' => array('<ApiResponse Status="OK"><CommandResponse><DomainGetListResult><Domain ID="1" Name="example.com" AutoRenew="true" /></DomainGetListResult></CommandResponse></ApiResponse>')));
        $namecheap->last_error = 'An earlier message';
        $this->assertSame(array(1, array('example.com')), $namecheap->getDomainList('user', self::API_KEY, '203.0.113.5'));
        $this->assertSame('', $namecheap->last_error);
    }

    public function testFailedDetailsKeepTheFirstMessage()
    {
        $second = str_replace(array('Invalid request IP: 198.51.100.7', '1011150'), array('A second problem', '2'), self::ERROR_IP);
        $namecheap = $this->namecheap(array('domains.getinfo' => array(self::ERROR_IP), 'domains.getList' => array($second)));

        list($expiration_date, , , $autorenewal_status) = $namecheap->getFullInfo('user', self::API_KEY, '203.0.113.5', 'ab.com');

        $this->assertSame('', $expiration_date);
        $this->assertSame('', $autorenewal_status);
        $this->assertSame('Invalid request IP: 198.51.100.7 (1011150)', $namecheap->last_error);

        // only the auto renewal call failing still gives its message
        $namecheap = $this->namecheap(array('domains.getinfo' => array(self::INFO_OK), 'domains.getList' => array($second)));
        $namecheap->getFullInfo('user', self::API_KEY, '203.0.113.5', 'ab.com');
        $this->assertSame('A second problem (2)', $namecheap->last_error);
    }

    // A search for ab.com also finds cab.com, and each domain is then an item of its own (only one match used to work)
    public function testAutoRenewalIsReadWhenTheSearchFindsSeveralDomains()
    {
        $cases = array(
            'two matches' => array('<Domain ID="1" Name="cab.com" AutoRenew="false" /><Domain ID="2" Name="ab.com" AutoRenew="true" />', '1'),
            'two matches, the other one last' => array('<Domain ID="2" Name="ab.com" AutoRenew="true" /><Domain ID="1" Name="cab.com" AutoRenew="false" />', '1'),
            'one match' => array('<Domain ID="2" Name="ab.com" AutoRenew="true" />', '1'),
            'off' => array('<Domain ID="1" Name="cab.com" AutoRenew="true" /><Domain ID="2" Name="ab.com" AutoRenew="false" />', '0'),
            'not found' => array('<Domain ID="1" Name="cab.com" AutoRenew="true" />', '0'),
            'nothing found' => array('', '0'),
        );

        foreach ($cases as $name => list($domains, $expected)) {

            $list = '<ApiResponse Status="OK" xmlns="http://api.namecheap.com/xml.response"><CommandResponse><DomainGetListResult>' . $domains . '</DomainGetListResult></CommandResponse></ApiResponse>';
            $namecheap = $this->namecheap(array('domains.getinfo' => array(self::INFO_OK), 'domains.getList' => array($list)));

            list($expiration_date, $dns_servers, $privacy_status, $autorenewal_status) = $namecheap->getFullInfo('user', self::API_KEY, '203.0.113.5', 'ab.com');

            $this->assertSame($expected, $autorenewal_status, $name);
            $this->assertSame('2040-06-01', $expiration_date, $name);
            $this->assertSame(array('ns1.example.com', 'ns2.example.com'), array_values($dns_servers), $name);
            $this->assertSame('1', $privacy_status, $name);
            $this->assertSame('', $namecheap->last_error, $name);

        }
    }

    // A short name can match more than a page of domains, so the search reads on until it finds the domain
    public function testAutoRenewalIsReadFromALaterPage()
    {
        $page_one = '';
        for ($i = 1; $i <= 100; $i++) $page_one .= '<Domain ID="' . $i . '" Name="x' . $i . 'ab.com" AutoRenew="false" />';
        $wrap = function ($domains) {
            return '<ApiResponse Status="OK"><CommandResponse><DomainGetListResult>' . $domains . '</DomainGetListResult></CommandResponse></ApiResponse>';
        };
        $namecheap = $this->namecheap(array('domains.getinfo' => array(self::INFO_OK),
            'domains.getList' => array($wrap($page_one), $wrap('<Domain ID="200" Name="ab.com" AutoRenew="true" />'))));

        list(, , , $autorenewal_status) = $namecheap->getFullInfo('user', self::API_KEY, '203.0.113.5', 'ab.com');

        $this->assertSame('1', $autorenewal_status);
        $this->assertSame(array('&PageSize=100&Page=1', '&PageSize=100&Page=2'), $namecheap->pages);
        $this->assertSame(array(), $namecheap->answers['domains.getList']);
    }

    // An OK answer without its search result, or a search that never ends, leaves auto renewal unknown (retried later)
    public function testAnUnreadableOrEndlessSearchLeavesAutoRenewalUnknown()
    {
        $namecheap = $this->namecheap(array('domains.getinfo' => array(self::INFO_OK),
            'domains.getList' => array('<ApiResponse Status="OK"><CommandResponse /></ApiResponse>')));
        list(, , , $autorenewal_status) = $namecheap->getFullInfo('user', self::API_KEY, '203.0.113.5', 'ab.com');
        $this->assertSame('', $autorenewal_status);

        $full = '<ApiResponse Status="OK"><CommandResponse><DomainGetListResult>'
            . str_repeat('<Domain ID="1" Name="xab.com" AutoRenew="true" />', Namecheap::SEARCH_PAGE_SIZE) . '</DomainGetListResult></CommandResponse></ApiResponse>';
        $namecheap = $this->namecheap(array('domains.getinfo' => array(self::INFO_OK),
            'domains.getList' => array_fill(0, Namecheap::SEARCH_MAX_PAGES + 5, $full)));
        list(, , , $autorenewal_status) = $namecheap->getFullInfo('user', self::API_KEY, '203.0.113.5', 'ab.com');
        $this->assertSame('', $autorenewal_status);
        $this->assertCount(Namecheap::SEARCH_MAX_PAGES, $namecheap->pages);

        foreach (array('<Domain ID="2" Name="ab.com" />', '<Domain ID="2" Name="ab.com" AutoRenew="maybe" />') as $domain) {
            $namecheap = $this->namecheap(array('domains.getinfo' => array(self::INFO_OK),
                'domains.getList' => array('<ApiResponse Status="OK"><CommandResponse><DomainGetListResult>' . $domain . '</DomainGetListResult></CommandResponse></ApiResponse>')));
            list(, , , $autorenewal_status) = $namecheap->getFullInfo('user', self::API_KEY, '203.0.113.5', 'ab.com');
            $this->assertSame('', $autorenewal_status, $domain);
        }
    }

    public function testTheErrorHelperReadsEveryErrorAndIgnoresOtherAnswers()
    {
        $two = '<ApiResponse Status="ERROR"><Errors><Error Number="1">First</Error><Error>Second  line' . "\n" . 'two</Error></Errors></ApiResponse>';
        $this->assertSame('First (1), Second line two', RegistrarResponse::xmlErrorText($two));
        $this->assertSame('', RegistrarResponse::xmlErrorText('<html><body>Bad gateway</body></html>'));
        $this->assertSame('', RegistrarResponse::xmlErrorText('not xml'));
        $this->assertSame('', RegistrarResponse::xmlErrorText(false));
        // an Errors element deeper in the answer isn't the answer's error
        $this->assertSame('', RegistrarResponse::xmlErrorText('<ApiResponse Status="OK"><CommandResponse><Errors><Error>x</Error></Errors></CommandResponse></ApiResponse>'));

        // four-byte characters, which the utf8 Debug Log can't hold, are replaced
        $this->assertSame("Bad \u{FFFD} key", RegistrarResponse::xmlErrorText("<ApiResponse Status=\"ERROR\"><Errors><Error>Bad \u{1F600} key</Error></Errors></ApiResponse>"));

        $long = '<ApiResponse Status="ERROR"><Errors><Error>' . str_repeat('é', 600) . '</Error></Errors></ApiResponse>';
        $this->assertSame(RegistrarResponse::MESSAGE_LENGTH, mb_strlen(RegistrarResponse::xmlErrorText($long), 'UTF-8'));
    }

    // A Namecheap whose API answers come from $answers (Namecheap command => answers, in order), with a mock log
    private function namecheap(array $answers)
    {
        $namecheap = new class extends Namecheap {
            public $answers = array();
            public $pages = array();

            public function __construct()
            {
            }

            public function apiCall($full_url)
            {
                foreach ($this->answers as $command => $list) {
                    if (strpos($full_url, '&Command=namecheap.' . $command . '&') === false) continue;
                    if (strpos($full_url, '&SearchTerm=') !== false && preg_match('/&PageSize=(\d+)&Page=\d+/', $full_url, $page)) $this->pages[] = $page[0];
                    return array_shift($this->answers[$command]);
                }
                throw new \RuntimeException('No answer for ' . $full_url);
            }
        };
        $namecheap->answers = $answers;
        $namecheap->format = new Format();
        $namecheap->log = $this->createMock(Log::class);
        return $namecheap;
    }

} //@formatter:on
