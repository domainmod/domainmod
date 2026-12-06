<?php
/**
 * /tests/Unit/SubdomainServiceCheckTest.php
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
use DomainMOD\DomainHostingLinks;
use DomainMOD\Hosting;
use DomainMOD\RestoreGeneration;
use DomainMOD\SubdomainHostingLinks;
use DomainMOD\Subdomains;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * Add Subdomain and Edit Subdomain check the chosen hosting services as Add Domains and Edit Domain do (5.01.0 small
 * fixes): before, Subdomains::save() only checked that a service existed, so either page could link a subdomain to a
 * Cancelled service. A Cancelled service is now refused unless the subdomain is already linked to it.
 */
class SubdomainServiceCheckTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('DB_NAME')) define('DB_NAME', 'domainmod_test');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null, null);
    }

    private function generation()
    {
        if (!defined('DIR_TEMP')) define('DIR_TEMP', sys_get_temp_dir() . '/domainmod-generation-' . bin2hex(random_bytes(4)));
        if (!is_dir(DIR_TEMP)) @mkdir(DIR_TEMP, 0700, true);
        if (!is_dir(DIR_TEMP) || !is_writable(DIR_TEMP)) $this->markTestSkipped('No writable temp folder');
        $current = RestoreGeneration::current();
        if ($current === null) $this->markTestSkipped('No restore generation');
        return $current;
    }

    /*
     * A database with example.com (id 1) and, on Edit, www.example.com (id 7) linked to $linked, where hosting service 2
     * has the status $active (null: it's gone)
     */
    private function store($active, array $linked = array())
    {
        // lastInsertId() gives 100, for Add's insert
        $pdo = new class(array(
            'GET_LOCK' => array(array(array('got' => 1))),
            'SELECT id, domain, active FROM domains WHERE id IN' => array(array(array('id' => 1, 'domain' => 'example.com', 'active' => 1))),
            'SELECT * FROM subdomains WHERE id' => array(array(array('id' => 7, 'domain_id' => 1, 'subdomain' => 'www.example.com'))),
            'FROM subdomains AS s' => array(array(array('id' => 7, 'domain_id' => 1, 'subdomain' => 'www.example.com', 'domain' => 'example.com'))),
            'FROM subdomain_hosting_services' => array(array_map(function ($service_id) {
                return array(7, $service_id);
            }, $linked)),
            'SELECT active' => array($active === null ? array() : array(array('active' => $active))),
            'FROM creation_types' => array(array(array('id' => 3))),
        )) extends RecordingPdo {
            public function lastInsertId(?string $name = null): string|false
            {
                return '100';
            }
        };
        // A new subdomain's creation type is read through the shared connection
        (new \ReflectionProperty(Database::class, 'instance'))->setValue(null,
            Instance::withoutConstructor(Database::class, array('cnxx' => $pdo)));
        (new \ReflectionProperty(Subdomains::class, 'available'))->setValue(null, array(spl_object_id($pdo) => true));
        return $pdo;
    }

    private function save(RecordingPdo $pdo, $id, array $service_ids = array(2))
    {
        $drawn = array('generation' => $this->generation(), 'parent_name' => 'example.com', 'full' => true);
        if ($id > 0) $drawn['name'] = 'www.example.com';
        return (new Subdomains($pdo))->save($id, 1, 'www.example.com', 0, $service_ids, Subdomains::LIVE, '', 1, $drawn);
    }

    // Too many services are refused before any of them is read, so a long crafted list isn't read one by one under the
    // locks
    public function testTooManyServicesAreRefusedBeforeAnyIsRead()
    {
        $pdo = $this->store(Hosting::ACTIVE);
        $result = $this->save($pdo, 0, range(2, 2 + DomainHostingLinks::MAX_SERVICES));
        $this->assertSame(array(DomainHostingLinks::FIELD => SubdomainHostingLinks::limitMessage()), $result['errors']);
        $this->assertSame(array(), $pdo->statementsWith('SELECT active'));
    }

    public function testACancelledServiceIsRefusedOnAddAndOnEdit()
    {
        foreach (array('Add' => 0, 'Edit' => 7) as $label => $id) {
            $pdo = $this->store(Hosting::CANCELLED);
            $result = $this->save($pdo, $id);
            $this->assertSame('errors', $result['status'], $label);
            $this->assertSame(array(DomainHostingLinks::FIELD => Hosting::serviceCancelledMessage()), $result['errors'], $label);
            $this->assertSame(array(), $pdo->statementsWith('INSERT INTO'), $label);
            $this->assertSame(array(), $pdo->statementsWith('UPDATE subdomains'), $label);
            $this->assertNotEmpty($pdo->statementsWith('ROLLBACK'), $label);
            // The status is read under the hosting lock, for the service chosen
            $this->assertSame(2, $pdo->statementsWith('SELECT active')[0]['params']['service_id'], $label);
            $this->assertStringContainsString('LOCK IN SHARE MODE', $pdo->statementsWith('SELECT active')[0]['sql'], $label);
        }
    }

    public function testAServiceThatsGoneIsStillRefused()
    {
        $result = $this->save($this->store(null), 0);
        $this->assertSame(array(DomainHostingLinks::FIELD => Hosting::serviceGoneMessage()), $result['errors']);
    }

    // A subdomain already linked to a service that's since been cancelled still saves, as a domain does on Edit Domain
    public function testASubdomainAlreadyOnACancelledServiceStillSaves()
    {
        $pdo = $this->store(Hosting::CANCELLED, array(2));
        $result = $this->save($pdo, 7);
        $this->assertSame('saved', $result['status'], json_encode($result['errors']));
        $this->assertNotEmpty($pdo->statementsWith('UPDATE subdomains'));
    }

    public function testAnActiveServiceSaves()
    {
        $pdo = $this->store(Hosting::ACTIVE);
        $result = $this->save($pdo, 0);
        $this->assertSame('saved', $result['status'], json_encode($result['errors']));
        $this->assertNotEmpty($pdo->statementsWith('INSERT INTO subdomains'));
    }

} //@formatter:on
