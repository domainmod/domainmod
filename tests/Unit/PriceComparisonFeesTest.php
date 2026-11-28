<?php
/**
 * /tests/Unit/PriceComparisonFeesTest.php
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

use DomainMOD\Database;
use DomainMOD\Reporting;
use DomainMOD\Tests\Support\Instance;
use PHPUnit\Framework\TestCase;

/*
 * TLD Price Comparison and SSL Price Comparison compare only the fees at registrars and SSL providers with at least one
 * live domain or certificate (Greg's choice, 2026-11-28), so a $0 fee at a registrar kept for someone else's domains,
 * or an old fee at a registrar that's no longer used, can't show as a saving
 */
class PriceComparisonFeesTest extends TestCase
{
    private $session;

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? null;
        $_SESSION['s_user_id'] = 1;
        $_SESSION['s_default_timezone'] = 'UTC';
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session ?? array();
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, null);
    }

    // An SQLite database. PDO::connect() and the Pdo\Sqlite class arrived in PHP 8.4. The shipped vendor/ has a
    // Pdo\Sqlite stub for older versions, so the version decides, as in RenewSharedNameTest.
    private function pdo()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = PHP_VERSION_ID >= 80400 ? \PDO::connect('sqlite::memory:') : new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        return $pdo;
    }

    private function useDatabase(\PDO $pdo)
    {
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, Instance::withoutConstructor(Database::class, array('cnxx' => $pdo)));
    }

    // tldPrices() keeps every fee at a registrar with a live domain in any live status, even for a TLD that registrar
    // has no domains in, and leaves out a registrar whose domains are all expired or sold, and one with no domains
    public function testTldPricesLeavesOutRegistrarsWithNoLiveDomains()
    {
        $pdo = $this->pdo();
        foreach (array(
            "CREATE TABLE registrars (id INTEGER, name TEXT)",
            "CREATE TABLE currencies (id INTEGER, currency TEXT)",
            "CREATE TABLE currency_conversions (id INTEGER, currency_id INTEGER, user_id INTEGER, conversion REAL)",
            "CREATE TABLE fees (id INTEGER, registrar_id INTEGER, tld TEXT, initial_fee REAL, renewal_fee REAL, transfer_fee REAL, privacy_fee REAL, misc_fee REAL, currency_id INTEGER)",
            "CREATE TABLE domains (id INTEGER, domain TEXT, tld TEXT, registrar_id INTEGER, privacy TEXT, fee_id INTEGER, active TEXT)",
            "INSERT INTO registrars VALUES (1, 'Active'), (2, 'Friends'), (3, 'Sold Only'), (4, 'Never Used'),
                (5, 'Pending Registration'), (6, 'Pending Renewal'), (7, 'Pending Transfer'), (8, 'Pending Other')",
            "INSERT INTO currencies VALUES (1, 'USD')",
            "INSERT INTO currency_conversions VALUES (1, 1, 1, 1.0)",
            "INSERT INTO fees VALUES (1, 1, 'com', 10.0, 12.0, 12.0, 0.0, 0.0, 1), (2, 2, 'com', 0.0, 0.0, 0.0, 0.0, 0.0, 1),
                (3, 3, 'com', 5.0, 5.0, 5.0, 0.0, 0.0, 1), (4, 4, 'com', 4.0, 4.0, 4.0, 0.0, 0.0, 1),
                (5, 5, 'com', 9.0, 9.0, 9.0, 0.0, 0.0, 1), (6, 6, 'com', 8.0, 8.0, 8.0, 0.0, 0.0, 1),
                (7, 7, 'com', 7.0, 7.0, 7.0, 0.0, 0.0, 1), (8, 8, 'com', 6.0, 6.0, 6.0, 0.0, 0.0, 1),
                (9, 1, 'net', 11.0, 11.0, 11.0, 0.0, 0.0, 1)",
            // A live .net domain at Active (so its .com fee counts too), an expired one at Friends, a sold one at Sold
            // Only, and one domain in each pending status at its own registrar
            "INSERT INTO domains VALUES (1, 'live.net', 'net', 1, '0', 9, '1'), (2, 'friend.com', 'com', 2, '0', 2, '0'),
                (3, 'sold.com', 'com', 3, '0', 3, '10'), (4, 'new.com', 'com', 5, '0', 5, '5'),
                (5, 'renewing.com', 'com', 6, '0', 6, '3'), (6, 'moving.com', 'com', 7, '0', 7, '2'),
                (7, 'other.com', 'com', 8, '0', 8, '4')",
        ) as $sql) {
            $pdo->exec($sql);
        }
        // tldPrices()'s domain query uses MySQL's IF(), which SQLite doesn't have
        $if = function ($condition, $then, $else) { return $condition ? $then : $else; };
        if ($pdo instanceof \Pdo\Sqlite) $pdo->createFunction('IF', $if); else $pdo->sqliteCreateFunction('IF', $if);
        $this->useDatabase($pdo);

        $prices = (new Reporting())->tldPrices();

        $this->assertSame(array('com Active', 'com Pending Other', 'com Pending Registration', 'com Pending Renewal', 'com Pending Transfer', 'net Active'),
            array_map(function ($fee) { return $fee->tld . ' ' . $fee->registrar_name; }, $prices['fees']));
        $this->assertSame(array('live.net', 'moving.com', 'new.com', 'other.com', 'renewing.com'),
            array_map(function ($domain) { return $domain->domain; }, $prices['domains']));
    }

    // sslPrices() does the same for SSL providers, by their live certificates in each live status
    public function testSslPricesLeavesOutProvidersWithNoLiveCertificates()
    {
        $pdo = $this->pdo();
        foreach (array(
            "CREATE TABLE ssl_providers (id INTEGER, name TEXT)",
            "CREATE TABLE ssl_cert_types (id INTEGER, type TEXT)",
            "CREATE TABLE currencies (id INTEGER, currency TEXT)",
            "CREATE TABLE currency_conversions (id INTEGER, currency_id INTEGER, user_id INTEGER, conversion REAL)",
            "CREATE TABLE ssl_fees (id INTEGER, ssl_provider_id INTEGER, type_id INTEGER, initial_fee REAL, renewal_fee REAL, misc_fee REAL, currency_id INTEGER)",
            "CREATE TABLE ssl_certs (id INTEGER, name TEXT, ssl_provider_id INTEGER, type_id INTEGER, fee_id INTEGER, active INTEGER)",
            "INSERT INTO ssl_providers VALUES (1, 'Active'), (2, 'Expired Only'), (3, 'Never Used'), (4, 'Pending Registration'),
                (5, 'Pending Renewal'), (6, 'Pending Other')",
            "INSERT INTO ssl_cert_types VALUES (1, 'Wildcard'), (2, 'Web Server SSL/TLS Certificate')",
            "INSERT INTO currencies VALUES (1, 'USD')",
            "INSERT INTO currency_conversions VALUES (1, 1, 1, 1.0)",
            "INSERT INTO ssl_fees VALUES (1, 1, 1, 0.0, 40.0, 0.0, 1), (2, 2, 1, 0.0, 0.0, 0.0, 1), (3, 3, 1, 0.0, 9.0, 0.0, 1),
                (4, 4, 1, 0.0, 30.0, 0.0, 1), (5, 5, 1, 0.0, 20.0, 0.0, 1), (6, 6, 1, 0.0, 10.0, 0.0, 1), (7, 1, 2, 0.0, 5.0, 0.0, 1)",
            // A live Web Server certificate at Active (so its Wildcard fee counts too), an expired one at Expired Only,
            // and one certificate in each pending status at its own provider
            "INSERT INTO ssl_certs VALUES (1, 'a.example.com', 1, 2, 7, 1), (2, 'b.example.com', 2, 1, 2, 0),
                (3, 'c.example.com', 4, 1, 4, 5), (4, 'd.example.com', 5, 1, 5, 3), (5, 'e.example.com', 6, 1, 6, 4)",
        ) as $sql) {
            $pdo->exec($sql);
        }
        $this->useDatabase($pdo);

        $prices = (new Reporting())->sslPrices();

        $this->assertSame(array('Web Server SSL/TLS Certificate Active', 'Wildcard Active', 'Wildcard Pending Other', 'Wildcard Pending Registration', 'Wildcard Pending Renewal'),
            array_map(function ($fee) { return $fee->type . ' ' . $fee->ssl_provider_name; }, $prices['fees']));
    }

} //@formatter:on
