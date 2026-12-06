<?php
/**
 * /tests/Unit/RefreshStatusOffTest.php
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

use DomainMOD\DomainRefresh;
use DomainMOD\DomainRefreshSchedule;
use DomainMOD\SslOrderDate;
use DomainMOD\SslRefresh;
use DomainMOD\Tests\Support\RecordingPdo;
use DomainMOD\Tests\Support\UnconnectedDatabase;
use PHPUnit\Framework\TestCase;

/*
 * The status line at the top of Edit Domain's Change History section while the Refresh Domains task is off (5.01.0
 * small fixes): it said only "Automatic checks are off." and dropped why the last check failed, which the domain health
 * card's Refresh link points people to. It now gives both. Edit SSL Certificate's line does the same for Refresh SSL
 * Certificates.
 */
class RefreshStatusOffTest extends TestCase
{
    protected function tearDown(): void
    {
        DomainRefresh::resetScheduleAvailable();
    }

    // The line for a domain whose stored status is $status, with the task off
    private function line(array $status)
    {
        DomainRefresh::resetScheduleAvailable();
        $row = $status + array('expiry_date' => '2030-01-01', 'active' => 1, 'last_success' => null, 'next_due' => null,
            'hold_until' => null, 'failures' => 1, 'last_source' => 'rdap', 'last_result' => null, 'has_status' => 1);
        return DomainRefresh::statusLine(new RecordingPdo(array(
            'SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
            'INFORMATION_SCHEMA' => array(array(array('n' => count(DomainRefresh::STATUS_COLUMNS)))),
            'FROM domains AS d' => array(array($row)),
            "slug = 'domain-refresh'" => array(array(array('active' => '0'))))), 7);
    }

    public function testAFailedCheckStillSaysWhyWhileTheTaskIsOff()
    {
        $this->assertSame('The last check failed. The domain wasn&#039;t found. Automatic checks are off.',
            $this->line(array('last_result' => 'not_found')));
        $this->assertSame('The last check failed. The WHOIS lookup failed. Automatic checks are off.',
            $this->line(array('last_result' => 'whois_failed')));
    }

    // A successful check, one that was put off, and a domain never checked say only that the checks are off
    public function testOtherwiseTheLineSaysOnlyThatChecksAreOff()
    {
        foreach (array('ok', 'changed', 'rate_limited', DomainRefreshSchedule::BUSY, DomainRefreshSchedule::DEFERRED,
                     DomainRefreshSchedule::DEFERRED_AFTER_API, '') as $result) {
            $this->assertSame('Automatic checks are off.', $this->line(array('last_result' => $result)), $result);
        }
        $this->assertSame('Automatic checks are off.', $this->line(array('has_status' => null)));
    }

    // Edit SSL Certificate's line gives the failure's reason the same way, and only for a failure
    public function testTheSslLineSaysWhyToo()
    {
        UnconnectedDatabase::install();
        try {
            $this->assertSame('The last check failed. This certificate&#039;s Host / Label isn&#039;t part of its domain. Automatic checks are off.',
                $this->sslLine(array('last_result' => 'outside')));
            foreach (array('ok', '') as $result) {
                $this->assertSame('Automatic checks are off.', $this->sslLine(array('last_result' => $result)), $result);
            }
        } finally {
            UnconnectedDatabase::remove();
        }
    }

    // The line for a certificate whose stored status is $status, with the task off (both availability caches are
    // cleared before and after, since a later fixture's connection can reuse this one's object id)
    private function sslLine(array $status)
    {
        SslRefresh::resetScheduleAvailable();
        SslOrderDate::resetAvailable();
        $row = $status + array('expiry_date' => '2030-01-01', 'active' => 1, 'last_success' => null, 'next_due' => null,
            'hold_until' => null, 'failures' => 1, 'last_result' => null, 'has_status' => 1);
        $line = SslRefresh::statusLine(new RecordingPdo(array(
            'SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
            'INFORMATION_SCHEMA' => array(array(array('n' => count(SslRefresh::STATUS_COLUMNS)))),
            'FROM ssl_certs AS c' => array(array($row)),
            "slug = 'ssl-refresh'" => array(array(array('active' => '0'))))), 7);
        SslRefresh::resetScheduleAvailable();
        SslOrderDate::resetAvailable();
        return $line;
    }

} //@formatter:on
