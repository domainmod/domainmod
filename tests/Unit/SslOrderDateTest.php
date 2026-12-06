<?php
/**
 * /tests/Unit/SslOrderDateTest.php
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
use DomainMOD\Email;
use DomainMOD\Reporting;
use DomainMOD\ReportFigures;
use DomainMOD\SslBulk;
use DomainMOD\SslOrderDate;
use DomainMOD\SslRefresh;
use DomainMOD\SslRefreshSchedule;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\QuotingPdo;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * SSL order dates (GitHub #120): the rules in SslOrderDate, in SQL and PHP, and the readers that pick a date from them
 * (the expiry email, At-Risk SSL Certificates, the renewal reports, Refresh, and the Bulk Updater's helpers), without a
 * database. The real queries run against MariaDB in the build's end-to-end check.
 */
class SslOrderDateTest extends TestCase
{

    protected function tearDown(): void
    {
        SslOrderDate::resetAvailable();
    }

    private static function row($expiry, $order = '1970-01-01', array $more = array())
    {
        return $more + array('expiry_date' => $expiry, 'order_expiry_date' => $order);
    }

    // ===== The SQL =====

    public function testBeforeTheColumnsAreThereEveryFragmentIsTheExpiryDateAlone()
    {
        foreach (array('sslc', '') as $alias) {
            $expiry = ($alias === '' ? 'ssl_certs' : $alias) . '.expiry_date';
            $this->assertSame($expiry, SslOrderDate::renewalSql($alias, false));
            $this->assertSame($expiry, SslOrderDate::nextSql($alias, false));
            $this->assertSame($expiry, SslOrderDate::latestSql($alias, false));
            $range = SslOrderDate::rangeSql($alias, '2027-01-01', '2027-01-31', new QuotingPdo(), false);
            $this->assertSame('(' . $expiry . " >= '2027-01-01' AND " . $expiry . " <= '2027-01-31')", $range);
            foreach (array(SslOrderDate::renewalSql($alias, false), SslOrderDate::nextSql($alias, false),
                SslOrderDate::latestSql($alias, false), $range) as $sql) {
                $this->assertStringNotContainsString('order_expiry_date', $sql);
            }
        }
    }

    public function testTheFragmentsNameBothColumnsOnceTheyAreThere()
    {
        $renewal = SslOrderDate::renewalSql('sslc', true);
        $this->assertSame("(CASE WHEN sslc.order_expiry_date > '1970-01-01' THEN sslc.order_expiry_date ELSE sslc.expiry_date END)", $renewal);
        $next = SslOrderDate::nextSql('', true);
        $this->assertSame("(CASE WHEN ssl_certs.order_expiry_date > '1970-01-01' THEN (CASE WHEN ssl_certs.expiry_date IN ('1970-01-01', '0000-00-00') THEN ssl_certs.order_expiry_date ELSE LEAST(ssl_certs.expiry_date, ssl_certs.order_expiry_date) END) ELSE ssl_certs.expiry_date END)", $next);
        $this->assertStringContainsString('GREATEST(sslc.expiry_date, sslc.order_expiry_date)', SslOrderDate::latestSql('sslc', true));
        $this->assertSame("(sslc.order_expiry_date > '1970-01-01' AND NOT sslc.expiry_date IN ('1970-01-01', '0000-00-00') AND sslc.expiry_date < sslc.order_expiry_date)",
            SslOrderDate::reissueFirstSql('sslc'));
    }

    // The two dates are written in as quoted literals, never placeholders (emulated prepares are off), and a typed
    // quote can't break out of them
    public function testTheRangeWritesItsDatesAsQuotedLiterals()
    {
        $range = SslOrderDate::rangeSql('sslc', '2027-01-01', "2027-01-31' OR '1'='1", new QuotingPdo(), true);
        $this->assertStringNotContainsString(':', $range);
        $this->assertStringContainsString("'2027-01-31\\' OR \\'1\\'=\\'1'", $range);
        $this->assertSame(2, substr_count($range, ">= '2027-01-01'"));
    }

    /*
     * The range condition, run in PHP over rows the way MariaDB would: either date in the range, each certificate once,
     * an unset Expiry Date matching only through the order date when one is set, and a certificate with no order date
     * matching exactly as before
     */
    public static function rangeRows()
    {
        return array(
            'expiry inside, no order' => array('2027-01-10', '1970-01-01', true),
            'expiry outside, no order' => array('2027-03-10', '1970-01-01', false),
            'expiry outside, order inside' => array('2026-11-01', '2027-01-20', true),
            'both inside' => array('2027-01-05', '2027-01-25', true),
            'expiry inside, order after' => array('2027-01-05', '2028-01-05', true),
            'neither' => array('2026-11-01', '2028-01-05', false),
            'unset expiry, order inside' => array('1970-01-01', '2027-01-15', true),
            'zero expiry, order inside' => array('0000-00-00', '2027-01-15', true),
        );
    }

    #[DataProvider('rangeRows')]
    public function testTheRangeRuleInPhpMatchesEitherDate($expiry, $order, $expected)
    {
        $row = self::row($expiry, $order);
        $in = function ($date) {
            return $date >= '2027-01-01' && $date <= '2027-01-31';
        };
        $matches = (!SslOrderDate::expiryUnset($row) || !SslOrderDate::hasOrderDate($row)) && $in($expiry)
            || SslOrderDate::hasOrderDate($row) && $in($order);
        $this->assertSame($expected, $matches);
        // The SQL has the same three parts the PHP rule above has
        $sql = SslOrderDate::rangeSql('sslc', '2027-01-01', '2027-01-31', new QuotingPdo(), true);
        $this->assertStringContainsString("AND NOT (sslc.order_expiry_date > '1970-01-01' AND sslc.expiry_date IN ('1970-01-01', '0000-00-00'))", $sql);
        $this->assertStringContainsString("OR (sslc.order_expiry_date > '1970-01-01' AND sslc.order_expiry_date >= '2027-01-01' AND sslc.order_expiry_date <= '2027-01-31')", $sql);
    }

    // A range that includes 1970 still matches a certificate whose own Expiry Date is 1970-01-01 (as before), and never
    // one with a real Expiry Date outside it through its unset order date
    public function testARangeIncluding1970NeverMatchesThroughAnUnsetOrderDate()
    {
        $sql = SslOrderDate::rangeSql('sslc', '1969-01-01', '1970-12-31', new QuotingPdo(), true);
        $this->assertStringContainsString("sslc.order_expiry_date > '1970-01-01' AND sslc.order_expiry_date >= '1969-01-01'", $sql);
    }

    // ===== The same rules in PHP =====

    public static function dates()
    {
        // expiry, order, renewal, next, later, reissue first
        return array(
            'no order date' => array('2027-01-10', '1970-01-01', '2027-01-10', '2027-01-10', '2027-01-10', false),
            'order after the certificate' => array('2027-01-10', '2028-06-30', '2028-06-30', '2027-01-10', '2028-06-30', true),
            'order before the certificate' => array('2027-01-10', '2026-12-01', '2026-12-01', '2026-12-01', '2027-01-10', false),
            'the same day' => array('2027-01-10', '2027-01-10', '2027-01-10', '2027-01-10', '2027-01-10', false),
            'unset expiry with an order' => array('1970-01-01', '2027-05-01', '2027-05-01', '2027-05-01', '2027-05-01', false),
            'zero expiry with an order' => array('0000-00-00', '2027-05-01', '2027-05-01', '2027-05-01', '2027-05-01', false),
            'unset expiry, no order' => array('1970-01-01', '1970-01-01', '1970-01-01', '1970-01-01', '1970-01-01', false),
            'zero expiry, no order' => array('0000-00-00', '1970-01-01', '0000-00-00', '0000-00-00', '0000-00-00', false),
        );
    }

    #[DataProvider('dates')]
    public function testTheRenewalNextAndLaterDates($expiry, $order, $renewal, $next, $later, $reissue)
    {
        $row = self::row($expiry, $order);
        $this->assertSame($renewal, SslOrderDate::renewalDate($row));
        $this->assertSame($next, SslOrderDate::nextDate($row));
        $this->assertSame($later, SslOrderDate::latestDate($row));
        $this->assertSame($reissue, SslOrderDate::reissueFirst($row));
    }

    // A row read before the columns were there has no order date
    public function testARowWithoutTheColumnHasNoOrderDate()
    {
        $row = array('expiry_date' => '2027-01-10');
        $this->assertFalse(SslOrderDate::hasOrderDate($row));
        $this->assertSame('2027-01-10', SslOrderDate::nextDate($row));
        $this->assertSame('2027-01-10', SslOrderDate::renewalDate($row));
    }

    public function testAnOrderRunsThroughItsEndDate()
    {
        $row = self::row('2027-01-10', '2027-05-01');
        $this->assertTrue(SslOrderDate::orderRuns($row, '2027-04-30'));
        $this->assertTrue(SslOrderDate::orderRuns($row, '2027-05-01'));
        $this->assertFalse(SslOrderDate::orderRuns($row, '2027-05-02'));
        $this->assertFalse(SslOrderDate::orderRuns(self::row('2027-01-10'), '1960-01-01'));
    }

    public static function typed()
    {
        return array(
            'a date' => array('2027-05-01', true),
            'the last DATE' => array('9999-12-31', true),
            'the day after the empty value' => array('1970-01-02', true),
            'the empty value' => array('1970-01-01', false),
            'before it' => array('1969-12-31', false),
            'the zero date' => array('0000-00-00', false),
            'a day that does not exist' => array('2027-02-30', false),
            'a zero day' => array('2027-01-00', false),
            'a zero month' => array('2027-00-10', false),
            'a trailing line break' => array("2027-05-01\n", false),
            'spaces' => array(' 2027-05-01', false),
            'no leading zeros' => array('2027-5-1', false),
            'text' => array('next year', false),
            'empty' => array('', false),
            'an array' => array(array('2027-05-01'), false),
        );
    }

    #[DataProvider('typed')]
    public function testIsValid($value, $expected)
    {
        $this->assertSame($expected, SslOrderDate::isValid($value));
    }

    public function testShownAndStored()
    {
        $this->assertSame('', SslOrderDate::shown('1970-01-01'));
        $this->assertSame('', SslOrderDate::shown('0000-00-00'));
        $this->assertSame('', SslOrderDate::shown(null));
        $this->assertSame('2027-05-01', SslOrderDate::shown('2027-05-01'));
        $this->assertSame('1970-01-01', SslOrderDate::stored(''));
        $this->assertSame('2027-05-01', SslOrderDate::stored('2027-05-01'));
    }

    // ===== The edit page's notices =====

    public function testTheSaveNotices()
    {
        $this->assertSame(array(), SslOrderDate::saveNotices('2027-01-10', '1970-01-01', '0', '2027-01-01'));
        $this->assertSame(array(), SslOrderDate::saveNotices('2027-01-10', '2028-01-10', '1', '2027-01-01'));
        $later = SslOrderDate::saveNotices('2028-03-01', '2028-01-10', '1', '2027-01-01');
        $this->assertSame(array('The installed certificate expires after its order ends. If the order was renewed, update its Order Expiry Date.'), $later);
        $expired = SslOrderDate::saveNotices('2026-12-01', '2027-01-01', '0', '2027-01-01');
        $this->assertSame(array("This certificate is marked Expired, so it's left out of reminders and renewal reports. Mark it Active if its order still runs."), $expired);
        $this->assertSame(array(), SslOrderDate::saveNotices('2026-12-01', '2026-12-31', '0', '2027-01-01'));
        // An unset Expiry Date never counts as later than the order
        $this->assertSame(array(), SslOrderDate::saveNotices('0000-00-00', '2027-05-01', '1', '2027-01-01'));
    }

    // ===== The expiry email =====

    public static function emailLines()
    {
        // expiry, order, the email's date, the line's date, the note
        return array(
            'no order date' => array('2027-01-10', '1970-01-01', '2027-01-01', '2027-01-10', ''),
            'reissue while the order runs' => array('2027-01-10', '2028-06-30', '2027-01-01', '2027-01-10',
                'Reissue and install a new certificate (order runs until 2028-06-30)'),
            'reissue on the order end date' => array('2027-01-10', '2027-02-01', '2027-02-01', '2027-01-10',
                'Reissue and install a new certificate (order runs until 2027-02-01)'),
            'the order ended too' => array('2027-01-10', '2027-02-01', '2027-02-02', '2027-01-10',
                'Certificate expired. Renew the order, which ended on 2027-02-01.'),
            'the order first' => array('2027-03-10', '2027-01-10', '2027-01-01', '2027-01-10', 'Renew the order'),
            'the same day' => array('2027-01-10', '2027-01-10', '2027-01-01', '2027-01-10', 'Renew the order'),
            'an unknown certificate date' => array('1970-01-01', '2027-01-10', '2027-01-01', '2027-01-10', 'Renew the order'),
        );
    }

    #[DataProvider('emailLines')]
    public function testTheEmailLineSaysWhatTheCertificateNeeds($expiry, $order, $today, $date, $note)
    {
        $row = (object) array('id' => 7, 'name' => 'www.example.com', 'type' => 'DV', 'expiry_date' => $expiry,
            'order_expiry_date' => $order, 'next_date' => SslOrderDate::nextDate(self::row($expiry, $order)));
        $this->assertSame(array($date, $note), Email::sslLine($row, $today));

        $email = Instance::withoutConstructor(Email::class, array('full_url' => 'https://dm.example'));
        $text = $email->showSslText(array($row), $today);
        $line = $date . ' - www.example.com (DV)' . ($note !== '' ? ' - ' . $note : '');
        $overdue = $date < $today ? ' *EXPIRED*' : '';
        $this->assertStringContainsString("\n" . $line . $overdue . "\n", $text);
        // The HTML version says the same, with the note set apart from the link
        $html = preg_replace('/\s+/', ' ', strip_tags(str_replace('&nbsp;', ' ', $email->showSslHtml(array($row), $today))));
        $this->assertStringContainsString($date . ' www.example.com (DV)' . ($note !== '' ? ' - ' . $note : ''), $html);
    }

    // A row read before the columns were there is shown as it always was
    public function testAnEmailRowWithoutTheNewColumnsIsUnchanged()
    {
        $row = (object) array('id' => 7, 'name' => 'www.example.com', 'type' => 'DV', 'expiry_date' => '2027-01-10');
        $email = Instance::withoutConstructor(Email::class, array('full_url' => 'https://dm.example'));
        $this->assertSame("[SSL Certificates]\n2027-01-10 - www.example.com (DV)\n\n", $email->showSslText(array($row), '2027-01-01'));
        $this->assertSame("[SSL Certificates]\n2027-01-10 - www.example.com (DV) *EXPIRED*\n\n", $email->showSslText(array($row), '2027-02-01'));
    }

    // The email picks and sorts certificates by the next date
    public function testTheEmailSelectsAndSortsByTheNextDate()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Email.php');
        $this->assertStringContainsString("\$next_date = SslOrderDate::nextSql('sslc', \$order_dates);", $source);
        $this->assertStringContainsString('AND " . $next_date . " <= :date', $source);
        $this->assertStringContainsString('ORDER BY next_date, sslc.name', $source);
    }

    // ===== At-Risk SSL Certificates =====

    private static function certRow($expiry, $order = '1970-01-01', array $more = array())
    {
        return (object) ($more + array('id' => 1, 'name' => 'www.example.com', 'expiry_date' => $expiry,
            'order_expiry_date' => $order, 'domain_id' => null, 'domain_active' => null, 'domain_expiry_date' => null,
            'has_fee' => 1, 'has_rate' => 1, 'converted_cost' => '10.00'));
    }

    private function atRisk(array $rows)
    {
        return (new Reporting())->atRiskCerts($rows, '2027-01-01', '2027-01-31', '2027-01-04');
    }

    public function testAtRiskAddsTheOrderReason()
    {
        $listed = $this->atRisk(array(
            self::certRow('2027-06-01', '2027-01-20'),
            self::certRow('2026-12-20', '2028-01-01'),
            self::certRow('2026-12-01', '2026-12-15'),
            self::certRow('2027-06-01', '2027-06-30'),
            self::certRow('2027-01-02'),
            self::certRow('1970-01-01', '2027-01-15'),
            self::certRow('1970-01-01', '2027-06-15')));
        $this->assertCount(5, $listed);
        $this->assertSame(array('order'), $listed[0]->reasons);
        $this->assertFalse($listed[0]->order_ended);
        $this->assertSame('2027-01-20', $listed[0]->next_date);
        $this->assertSame(array('overdue'), $listed[1]->reasons);
        $this->assertSame(array('overdue', 'order'), $listed[2]->reasons);
        $this->assertTrue($listed[2]->order_ended);
        $this->assertSame(array('soon', 'expiring'), $listed[3]->reasons);
        // An unknown certificate date is listed by its order date alone, never as overdue since 1970
        $this->assertSame(array('order'), $listed[4]->reasons);
        // With no order date, exactly as before
        $this->assertSame(array('overdue'), $this->atRisk(array(self::certRow('1970-01-01')))[0]->reasons);
    }

    public function testTheAtRiskSentencesNameTheOrderReason()
    {
        $this->assertSame('Of these, 2 have an order that ends soon or has ended.', AtRiskSummary::certs(array('order' => 2), 3, 30));
        $this->assertSame('Of these, 1 has an order that ends soon or has ended.', AtRiskSummary::certs(array('order' => 1), 3, 30));
        $this->assertStringContainsString('1 with an order ending or ended', AtRiskSummary::dashboardCerts(array('order' => 1, 'overdue' => 2), 30));
    }

    // ===== The renewal reports =====

    public function testTheRenewalReportsUseTheRenewalDate()
    {
        $rows = array(
            (object) array('expiry_date' => '2027-01-10', 'renewal_date' => '2027-03-10', 'has_fee' => 1, 'has_rate' => 1, 'converted_cost' => '5'),
            (object) array('expiry_date' => '2027-01-20', 'renewal_date' => '2027-01-20', 'has_fee' => 1, 'has_rate' => 1, 'converted_cost' => '7'),
        );
        $totals = ReportFigures::windowTotals($rows, '2027-01-01', array(30 => '2027-01-31', 90 => '2027-04-01'), 'renewal_date');
        $this->assertSame(1, $totals[30]['count']);
        $this->assertSame(7.0, $totals[30]['cost']);
        $this->assertSame(2, $totals[90]['count']);
        // By the Expiry Date (domains), both in the first window
        $this->assertSame(2, ReportFigures::windowTotals($rows, '2027-01-01', array(30 => '2027-01-31'))[30]['count']);

        $months = (new Reporting())->renewalMonths($rows, '2027-01-01', 'renewal_date');
        $this->assertSame(1, $months[0]['count']);
        $this->assertSame(1, $months[2]['count']);
        $this->assertSame(5.0, $months[2]['cost']);
    }

    // The Dashboard's chart puts a certificate's cost in its renewal date's month, and domains keep their expiry date
    public function testTheDashboardChartPlacesCertificatesByRenewalDate()
    {
        $certs = array((object) array('expiry_date' => '2027-01-10', 'renewal_date' => '2027-03-10', 'has_fee' => 1, 'has_rate' => 1, 'converted_cost' => '5'));
        $months = (new Reporting())->renewalMonthsBoth(array(), $certs, '2027-01-01');
        $this->assertSame(0, $months[0]['certs']['count']);
        $this->assertSame(1, $months[2]['certs']['count']);
    }

    public function testRenewalCertsBoundsAndColumns()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Reporting.php');
        $this->assertStringContainsString('$bounds = $next . " < :end_date";', $source);
        $this->assertStringContainsString('" AS renewal_date,', $source);
        $this->assertStringContainsString('" AS next_date,', $source);
        // Each placeholder used once in the calendar's month branch
        $this->assertStringContainsString(':start_date_reissue', $source);
        $this->assertStringContainsString(':end_date_reissue', $source);
        // The reports sort by their own date in SQL, so names tie-break in the database's own order, as before
        $this->assertStringContainsString('ORDER BY " . (in_array($sort_by, array(\'renewal_date\', \'next_date\'), true) ? $sort_by : "sslc.expiry_date") . ", sslc.name");', $source);
        $this->assertStringContainsString("'', false, 'renewal_date');", file_get_contents(DIR_ROOT . '/reporting/ssl/upcoming-renewals.php'));
        $this->assertStringNotContainsString('usort(', file_get_contents(DIR_ROOT . '/reporting/ssl/upcoming-renewals.php'));
        $this->assertStringNotContainsString('usort(', file_get_contents(DIR_ROOT . '/reporting/ssl/at-risk.php'));
    }

    // ===== Refresh =====

    public function testARunningOrderKeepsAnActiveCertificateActive()
    {
        $this->assertSame(1, SslRefresh::newStatus(1, 'expired', '2027-05-01', '2027-04-30'));
        $this->assertSame(1, SslRefresh::newStatus(1, 'expired', '2027-05-01', '2027-05-01'));
        $this->assertSame(0, SslRefresh::newStatus(1, 'expired', '2027-05-01', '2027-05-02'));
        $this->assertSame(0, SslRefresh::newStatus(1, 'expired', '', '2027-04-30'));
        $this->assertSame(0, SslRefresh::newStatus(1, 'expired', '2027-05-01'));
        // Pending and Expired are never changed by an expired lookup, order or not
        foreach (array(0, 3, 4, 5) as $status) $this->assertSame($status, SslRefresh::newStatus($status, 'expired', '2027-05-01', '2027-04-30'));
        $this->assertSame(1, SslRefresh::newStatus(0, 'ok', '2027-05-01', '2027-04-30'));
    }

    private function refresh()
    {
        return Instance::withoutConstructor(SslRefresh::class, array(
            'lookup' => Instance::withoutConstructor(\DomainMOD\SslLookup::class),
            'queue' => Instance::withoutConstructor(\DomainMOD\SslQueue::class, array('sanitize' => new \DomainMOD\Sanitize()))));
    }

    private static function lookup(array $values = array())
    {
        return $values + array('host' => 'www.example.com', 'fingerprint' => str_repeat('a', 64), 'issuer' => 'Example CA',
            'names' => array('www.example.com'), 'valid_from' => 0, 'valid_to' => 0, 'expiry_date' => '2027-01-31',
            'trusted' => true, 'reason' => '');
    }

    // The held status is its own value, never a change, and only for an Active certificate whose order kept it Active
    public function testTheHeldStatusIsNeverAChange()
    {
        $current = (object) array('expiry_date' => '2027-01-31', 'order_expiry_date' => '2027-05-01', 'active' => 1);
        $compared = $this->refresh()->compare($current, 'expired', self::lookup(), 'Example CA', '2027-02-10');
        $this->assertSame(1, $compared['active']);
        $this->assertSame('2027-05-01', $compared['held']);
        $this->assertSame(array(), $compared['changes']);
        $this->assertSame(array(), $compared['note_changes']);

        foreach (array(0, 3, 4, 5) as $status) {
            $current->active = $status;
            $this->assertSame('', $this->refresh()->compare($current, 'expired', self::lookup(), 'Example CA', '2027-02-10')['held'], (string) $status);
        }
        // Once the order has ended too, it becomes Expired, as before
        $current->active = 1;
        $ended = $this->refresh()->compare($current, 'expired', self::lookup(), 'Example CA', '2027-05-02');
        $this->assertSame(0, $ended['active']);
        $this->assertSame('', $ended['held']);
        // A row read without the column has no order date
        $old = (object) array('expiry_date' => '2027-01-31', 'active' => 1);
        $this->assertSame(0, $this->refresh()->compare($old, 'expired', self::lookup(), 'Example CA', '2027-02-10')['active']);
    }

    public function testTheHeldLine()
    {
        $this->assertSame(array(), $this->refresh()->heldNotes(''));
        $this->assertSame(array("The certificate this site serves has expired, but its order runs until 2027-05-01, so its status wasn't changed."),
            $this->refresh()->heldNotes('2027-05-01'));
    }

    // The locked reread reads the order date, and both result paths carry the held line
    public function testApplyReadsTheOrderDateUnderTheLockAndReturnsTheHeldDate()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/SslRefresh.php');
        $this->assertStringContainsString('$current = $this->lockRow("SELECT `name`, domain_id, account_id, expiry_date" . (SslOrderDate::isAvailable($pdo)', $source);
        $this->assertStringContainsString("return array(true, array(_('No changes were made.')), array(), 'saved', \$compared['held']);", $source);
        $this->assertStringContainsString("return array(true, array(), \$compared['changes'], 'saved', \$compared['held']);", $source);
        $this->assertStringContainsString("array_merge(\$this->trustNotes(\$outcome['code'], \$outcome['details']), \$this->heldNotes(\$outcome['held']))", $source);
    }

    // The 30-day window for Expired certificates runs from the later of the two dates
    public function testTheExpiredWindowRunsFromTheLaterDate()
    {
        $now = strtotime('2027-03-01 12:00:00 UTC');
        $since = SslRefreshSchedule::expiredSinceDate($now);
        $this->assertSame('2027-01-30', $since);
        // Expired 60 days before an order that ended yesterday: still read, and with no order date it isn't
        $this->assertTrue(SslRefreshSchedule::isEligible(0, '2026-12-30', $now, '2027-02-28'));
        $this->assertFalse(SslRefreshSchedule::isEligible(0, '2026-12-30', $now));
        $this->assertFalse(SslRefreshSchedule::isEligible(0, '2026-12-30', $now, '1970-01-01'));
        // A check delayed past the window loses it, as with the Expiry Date alone
        $this->assertFalse(SslRefreshSchedule::isEligible(0, '2026-12-30', strtotime('2027-04-01 12:00:00 UTC'), '2027-02-28'));
        $this->assertTrue(SslRefreshSchedule::isEligible(1, '2020-01-01', $now, '2020-01-01'));
        $this->assertStringContainsString("SslOrderDate::latestSql(\$alias, SslOrderDate::isAvailable(\$pdo)) . \" >= :expired_since", file_get_contents(DIR_ROOT . '/classes/DomainMOD/SslRefresh.php'));
    }

    // Every caller of the window's rule passes the order date
    public function testEveryCallerOfTheWindowPassesTheOrderDate()
    {
        $refresh = file_get_contents(DIR_ROOT . '/classes/DomainMOD/SslRefresh.php');
        // The scheduled lookup's rechecks before and under the lock, Run Now's next-due estimate, and the edit page's
        // schedule line (twice)
        $calls = explode('SslRefreshSchedule::isEligible($', $refresh);
        $this->assertCount(6, $calls);
        foreach (array_slice($calls, 1) as $call) {
            $arguments = substr($call, 0, strcspn($call, ';{'));
            $this->assertStringContainsString('order_expiry_date', $arguments);
        }
        $this->assertStringContainsString('c.expiry_date" . (SslOrderDate::isAvailable($this->deeb->cnxx) ? ", c.order_expiry_date" : "")', $refresh);
        $bulk = file_get_contents(DIR_ROOT . '/classes/DomainMOD/SslBulk.php');
        $this->assertStringContainsString("SslRefreshSchedule::isEligible(\$row['active'], \$row['expiry_date'], \$now, \$row['order_expiry_date'] ?? '')", $bulk);
        $row = array('active' => 0, 'expiry_date' => '2026-12-30', 'order_expiry_date' => '2027-02-28', 'name' => 'www.example.com', 'domain' => 'example.com');
        $ok = function () {
            return array('ok');
        };
        $this->assertSame(array(true, ''), SslBulk::refreshDecision($row, $ok, strtotime('2027-03-01 12:00:00 UTC')));
        unset($row['order_expiry_date']);
        $this->assertSame(array(false, 'status'), SslBulk::refreshDecision($row, $ok, strtotime('2027-03-01 12:00:00 UTC')));
    }

    public function testTheRefreshReasonNamesTheOrderDateOnceItIsThere()
    {
        $this->assertSame('Only live certificates, and Expired ones with an expiry date on or after the date 30 days ago, are checked.', SslBulk::refreshStatusReason());
        $this->assertSame('Only live certificates, and Expired ones whose expiry date or order expiry date is on or after the date 30 days ago, are checked.', SslBulk::refreshStatusReason(true));
    }

    // ===== Availability =====

    public function testAvailabilityNeedsTheVersionAndBothColumns()
    {
        $old = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.0.0')))));
        $this->assertFalse(SslOrderDate::isAvailable($old));
        $unreadable = new RecordingPdo(array('SELECT db_version' => new \PDOException('gone')));
        $this->assertFalse(SslOrderDate::isAvailable($unreadable));
        // Worked out once per connection
        $count = count($old->log);
        SslOrderDate::isAvailable($old);
        $this->assertCount($count, $old->log);
        SslOrderDate::resetAvailable();
        SslOrderDate::isAvailable($old);
        $this->assertCount($count * 2, $old->log);
        $this->assertSame(array('ssl_certs' => array('order_expiry_date' => array('date', 'NO', '1970-01-01')),
            'user_settings' => array('display_ssl_order_expiry_date' => array('tinyint', 'NO', '0'))), SslOrderDate::COLUMN_SHAPES);
    }

    // A restore clears every stored order date that isn't a real date: before 1970-01-01, a zero month or day, or a day
    // past its month's end (the UPDATE was run on MariaDB 11.8 with each kind, 2028-02-29 kept)
    public function testRestoreClearsEveryInvalidOrderDate()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/RestoreRecovery.php');
        foreach (array("order_expiry_date < '\" . SslOrderDate::NOT_SET . \"'", 'MONTH(order_expiry_date) = 0',
                     'DAYOFMONTH(order_expiry_date) = 0', 'DAYOFMONTH(order_expiry_date) > DAYOFMONTH(LAST_DAY(order_expiry_date))') as $part) {
            $this->assertStringContainsString($part, $source);
        }
    }

    /*
     * The order date field has the same calendar as the Expiry Date field (opened from the field, with the same
     * keyboard handling), without its range, and keeps a typed value exactly as typed: only a real YYYY-MM-DD date is
     * read, and only a day picked from the calendar replaces what was typed
     */
    public function testTheFieldsCalendar()
    {
        $footer = file_get_contents(DIR_ROOT . '/_includes/layout/date-picker-footer.inc.php');
        $order = substr($footer, strpos($footer, 'DomainMOD\\SslOrderDate::FIELD'));
        foreach (array('domainmodDatePickerKeepTyped(field, {', 'allowInput: true,', 'static: true,', '}, function (picker) {') as $part) {
            $this->assertStringContainsString($part, $order, $part);
        }
        // The calendar that keeps what was typed (shared with the offer form's dates)
        $helper = substr($footer, strpos($footer, 'function domainmodDatePickerKeepTyped(field, options, on_ready) {'));
        $helper = substr($helper, 0, strpos($helper, "\n    }\n"));
        foreach (array('var picker = flatpickr(field, options);', 'options.onOpen = domainmodDatePickerOpen;',
                     'domainmodDatePickerReady(selected_dates, date_string, picker);', 'options.parseDate = domainmodDatePickerParse;',
                     "if (event.isTrusted) typed = field.value;", 'if (!picker.calendarContainer) return;', "if (day && !day.classList.contains('flatpickr-disabled')) typed = null;",
                     "addEventListener('click', picked, true);", "if (event.key === 'Enter') picked(event);",
                     'var typed = field.value;', 'if (picker.mobileInput) typed = null;', "var picker = flatpickr(field, options);\n        keep();",
                     'options.onChange = keep;', 'options.onValueUpdate = keep;', 'options.onClose = keep;') as $part) {
            $this->assertStringContainsString($part, $helper, $part);
        }
        // The phone's input is set up after the shared ready handling and before the calendar's listeners
        $this->assertLessThan(strpos($helper, 'if (!picker.calendarContainer) return;'), strpos($helper, 'if (on_ready) on_ready(picker);'));
        $this->assertLessThan(strpos($helper, 'if (on_ready) on_ready(picker);'), strpos($helper, 'domainmodDatePickerReady(selected_dates, date_string, picker);'));
        $parse = substr($footer, strpos($footer, 'function domainmodDatePickerParse(text) {'));
        $this->assertStringContainsString('date.getDate() === Number(parts[3]) ? date : undefined;', substr($parse, 0, strpos($parse, "\n    }\n")));
        // On phones the native input offers only dates the server stores, and a date it can't read never clears the field
        foreach (array("mobile.min = '1970-01-02';", "mobile.max = '<?php echo DomainMOD\\SslOrderDate::LAST_DATE; ?>';",
                     "if (event.target === mobile && mobile.value !== '' && !picker.parseDate(mobile.value, 'Y-m-d')) {",
                     'event.stopPropagation();', '}, true);') as $part) {
            $this->assertStringContainsString($part, $order, $part);
        }
        // No range, no button, and the Expiry Date's calendar shares the same open and keyboard handling
        $this->assertStringNotContainsString('minDate', $order);
        $this->assertStringNotContainsString('maxDate', $order);
        $this->assertStringNotContainsString('minDate', $helper);
        $this->assertStringNotContainsString('maxDate', $helper);
        $this->assertStringNotContainsString('Choose a Date', $footer . SslOrderDate::field(new \DomainMOD\Form(), ''));
        $this->assertStringContainsString("onOpen: domainmodDatePickerOpen,\n        onReady: domainmodDatePickerReady", $footer);
        $this->assertStringNotContainsString("'mousedown'", $order);
        // On phones the native date input takes the field's id, help and error links, and focus
        foreach (array("if (event.key === 'Escape') {", "if (event.key !== 'ArrowDown') return;", 'if (typed_date) picker.jumpToDate(typed_date);', 'picker.formatDate(typed_date, picker.config.dateFormat) !== text',
                     '(picker.config.maxDate && typed_date > picker.config.maxDate)', 'mobile.id = picker.input.id;',
                     "['aria-describedby', 'aria-invalid', 'dir'].forEach(", 'if (picker.input.autofocus) mobile.focus();',
                     "mobile.removeAttribute('tabindex');") as $part) {
            $this->assertStringContainsString($part, $footer);
        }
    }

    // On Add and Edit SSL Certificate the help is under the field, which it describes, so the field lines up with the
    // Expiry Date field beside it, and on the Bulk Updater it stays under the label
    public function testTheHelpsPlace()
    {
        $form = new \DomainMOD\Form();
        $below = SslOrderDate::field($form, '', null, null, null, true);
        $id = $form->fieldId(SslOrderDate::FIELD);
        $this->assertStringContainsString('<div class="form-text" id="' . $id . '-help">When the order', $below);
        $this->assertStringContainsString('aria-describedby="' . $id . '-help"', $below);
        $this->assertLessThan(strpos($below, '-help">When'), strpos($below, '<input'));
        $above = SslOrderDate::field($form, '', null, 'Leave it empty to clear the Order Expiry Date.', 'New Order Expiry Date');
        $this->assertStringNotContainsString('form-text', $above);
        $this->assertLessThan(strpos($above, '<input'), strpos($above, 'Leave it empty'));
        foreach (array('ssl/add.php' => 'SslOrderDate::field($form, $new_order_expiry_date, null, null, null, true);',
                     'ssl/edit.php' => 'SslOrderDate::field($form, $new_order_expiry_date, $order_date_was, null, null, true);') as $file => $call) {
            $this->assertStringContainsString($call, file_get_contents(DIR_ROOT . '/' . $file), $file);
        }
    }

    // The order date field reads left to right on right-to-left pages, as the Expiry Date's field does
    public function testTheFieldIsLeftToRight()
    {
        $form = new \DomainMOD\Form();
        $this->assertStringContainsString(' dir="ltr"', $form->dirAttribute('datepick'));
        $html = SslOrderDate::field($form, '2027-06-30', '2027-06-30');
        $this->assertMatchesRegularExpression('/<input[^>]*name="' . SslOrderDate::FIELD . '"[^>]*dir="ltr"|<input[^>]*dir="ltr"[^>]*name="' . SslOrderDate::FIELD . '"/', $html);
    }

    // raw.php's check of a saved SSL list against the order dates, which never counts text inside a quoted value
    public function testSavedListsMatchTheOrderDates()
    {
        $old_range = " WHERE sslc.type_id = sslt.id AND (sslc.expiry_date >= '2026-01-01' AND sslc.expiry_date <= '2026-12-31')";
        $new_range = ' WHERE sslc.type_id = sslt.id AND ' . SslOrderDate::rangeSql('sslc', '2026-01-01', '2026-12-31', new QuotingPdo(), true);
        $keyword = " AND (sslc.name LIKE '%sslc.order_expiry_date%')";
        $escaped = " AND (sslc.name LIKE '%it\\'s sslc.order_expiry_date%')";
        $plain = ' WHERE sslc.type_id = sslt.id';
        // Before the update: a list naming the order date has changed, any other is current
        $this->assertFalse(SslOrderDate::savedListCurrent($new_range, false));
        $this->assertFalse(SslOrderDate::savedListCurrent($plain . ' AND sslc.order_expiry_date > \'1970-01-01\'', false));
        $this->assertTrue(SslOrderDate::savedListCurrent($old_range, false));
        $this->assertTrue(SslOrderDate::savedListCurrent($plain . $keyword, false));
        $this->assertTrue(SslOrderDate::savedListCurrent($plain . $escaped, false));
        // After it: an Expiry Date Range saved before it has changed, even with the column's name in a keyword search
        $this->assertFalse(SslOrderDate::savedListCurrent($old_range, true));
        $this->assertFalse(SslOrderDate::savedListCurrent($old_range . $keyword, true));
        $this->assertFalse(SslOrderDate::savedListCurrent($old_range . $escaped, true));
        $this->assertTrue(SslOrderDate::savedListCurrent($new_range, true));
        $this->assertTrue(SslOrderDate::savedListCurrent($new_range . $keyword, true));
        $this->assertTrue(SslOrderDate::savedListCurrent($plain, true));
        // A long keyword is read like a short one (no backtracking limit), and with a doubled quote inside it
        $long = " AND (sslc.name LIKE '%" . str_repeat('sslc.order_expiry_date ', 20000) . "''x%')";
        $this->assertFalse(SslOrderDate::savedListCurrent($old_range . $long, true));
        $this->assertTrue(SslOrderDate::savedListCurrent($old_range . $long, false));
        // A custom field with the same Database Field Name, under its own alias, isn't the certificate's column
        $this->assertTrue(SslOrderDate::savedListCurrent($plain . ' AND cf.order_expiry_date = \'x\'', false));
        $this->assertStringContainsString('!DomainMOD\\SslOrderDate::savedListCurrent($raw_list_from_sql, DomainMOD\\SslOrderDate::isAvailable($pdo))', file_get_contents(DIR_ROOT . '/raw.php'));
    }

    // Refresh's queries use the order date only when the connection they run on has it, whatever the shared one has
    public function testRefreshChecksTheConnectionItRunsOn()
    {
        foreach (array(false, true) as $available) {
            SslOrderDate::resetAvailable();
            $pdo = new RecordingPdo();
            (new \ReflectionProperty(SslOrderDate::class, 'available'))->setValue(null, array(spl_object_id($pdo) => $available));
            \DomainMOD\SslRefresh::candidates($pdo, 5);
            $sql = $pdo->statementsWith('FROM ssl_certs AS c')[0]['sql'];
            $this->assertSame($available, strpos($sql, 'GREATEST(c.expiry_date, c.order_expiry_date) ELSE c.expiry_date END) >= :expired_since') !== false);
            $this->assertSame(!$available, strpos($sql, "c.active = '0' AND c.expiry_date >= :expired_since") !== false);
        }
        SslOrderDate::resetAvailable();
    }

    // A 5.01.0 database is only ready when both columns are there in their exact shape (a restore can leave one out)
    public function testAvailabilityChecksEachColumnsShape()
    {
        $good = array(array('ssl_certs', 'order_expiry_date', 'date', 'NO', "'1970-01-01'"),
            array('user_settings', 'display_ssl_order_expiry_date', 'tinyint(1)', 'NO', "'0'"));
        $cases = array(
            'both, in shape' => array($good, true),
            'no order date column' => array(array($good[1]), false),
            'no display setting' => array(array($good[0]), false),
            'a text order date' => array(array(array('ssl_certs', 'order_expiry_date', 'varchar(20)', 'NO', "'1970-01-01'"), $good[1]), false),
            'a nullable order date' => array(array(array('ssl_certs', 'order_expiry_date', 'date', 'YES', "'1970-01-01'"), $good[1]), false),
            'another default' => array(array(array('ssl_certs', 'order_expiry_date', 'date', 'NO', 'NULL'), $good[1]), false),
        );
        foreach ($cases as $label => list($columns, $expected)) {
            SslOrderDate::resetAvailable();
            $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.01.0'))),
                'INFORMATION_SCHEMA.COLUMNS' => array($columns)));
            $this->assertSame($expected, SslOrderDate::isAvailable($pdo), $label);
        }
    }

    // The Renewal Calendar's month query, and the reports' query without a start date, bind exactly the placeholders
    // they use, before and after the update (emulated prepares are off, so a missing or unused one fails on a real
    // database)
    public function testTheRenewalQueryBindsEachPlaceholderOnce()
    {
        foreach (array(false, true) as $available) {
            SslOrderDate::resetAvailable();
            $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => $available ? '5.01.0' : '5.0.0'))),
                'INFORMATION_SCHEMA.COLUMNS' => array(array(array('ssl_certs', 'order_expiry_date', 'date', 'NO', "'1970-01-01'"),
                    array('user_settings', 'display_ssl_order_expiry_date', 'tinyint(1)', 'NO', "'0'")))));
            $this->assertSame($available, SslOrderDate::isAvailable($pdo));
            (new \ReflectionProperty(\DomainMOD\Database::class, 'instance'))->setValue(null,
                Instance::withoutConstructor(\DomainMOD\Database::class, array('cnxx' => $pdo)));
            try {
                foreach (array(array('2027-02-01', '2027-01-01'), array('2027-02-01', '')) as list($end, $start)) {
                    $pdo->log = array();
                    (new Reporting())->renewalCerts($end, $start);
                    $statement = $pdo->statementsWith('FROM ssl_certs AS sslc')[0];
                    preg_match_all('/:([a-z_]+)/', $statement['sql'], $used);
                    $used = $used[1];
                    sort($used);
                    $bound = array_keys($statement['params']);
                    sort($bound);
                    $label = ($available ? 'after' : 'before') . ' the update, ' . ($start === '' ? 'no start' : 'a month');
                    $this->assertSame($used, $bound, $label);
                    $this->assertSame(array_values(array_unique($used)), $used, $label);
                    $this->assertSame($start !== '' && $available, in_array('end_date_reissue', $used, true), $label);
                    $this->assertSame($available, strpos($statement['sql'], 'sslc.order_expiry_date') !== false, $label);
                }
            } finally {
                (new \ReflectionProperty(\DomainMOD\Database::class, 'instance'))->setValue(null, null);
            }
        }
    }

}
