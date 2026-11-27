<?php
/**
 * /tests/Unit/SslTypeRecheckTest.php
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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * The Add and Edit SSL Certificate pages once saved whatever type the form posted, so a type deleted while the form was
 * open left a certificate pointing at nothing. Both saves now read the type's row with a shared lock inside their
 * transaction, before they write, and refuse when it's gone, and the type delete locks its own row before it checks for
 * certificates. A save and a delete at the same moment either wait for each other, or, when the database finds a
 * deadlock, it cancels one of them, so neither leaves a certificate without its type.
 */
class SslTypeRecheckTest extends TestCase
{
    public static function pages()
    {
        return array(
            'add SSL certificate' => array('ssl/add.php', 'INSERT INTO ssl_certs'),
            'edit SSL certificate' => array('ssl/edit.php', 'UPDATE ssl_certs'),
        );
    }

    #[DataProvider('pages')]
    public function testTheSaveLocksAndRechecksTheTypeBeforeWriting($page, $write)
    {
        $source = file_get_contents(DIR_ROOT . '/' . $page);
        $check = strpos($source, "FROM ssl_cert_types\n                WHERE id = :new_type_id\n                LOCK IN SHARE MODE");
        $this->assertNotFalse($check, $page);
        $this->assertGreaterThan(strpos($source, 'beginTransaction()'), $check, $page . ': inside the transaction');
        $this->assertLessThan(strpos($source, $write), $check, $page . ': before the write');
        $refusal = substr($source, $check, 900);
        $this->assertStringContainsString('if (!$type_exists) {', $refusal);
        $this->assertStringContainsString('$pdo->rollback();', $refusal);
        $this->assertStringContainsString("_('The SSL type you chose no longer exists. Please choose another one.')", $refusal);
        $this->assertStringContainsString('exit;', $refusal);
        // Both lock the domain before the type, the order the SSL Queue takes them in, and the edit locks its
        // certificate's row before the type too
        $this->assertLessThan($check, strpos($source, "FROM domains\n                        WHERE id = :new_domain_id\n                        FOR UPDATE"), $page . ': the domain before the type');
        $row_lock = strpos($source, "FROM ssl_certs\n                WHERE id = :record_id\n                FOR UPDATE");
        if ($row_lock !== false) $this->assertLessThan($check, $row_lock, $page . ': the certificate before the type');
    }

    public function testTheTypeDeleteLocksItsRowBeforeCheckingForCertificates()
    {
        $source = file_get_contents(DIR_ROOT . '/assets/edit/ssl-type.php');
        $lock = strpos($source, "FROM ssl_cert_types\n                WHERE id = :ssltid\n                FOR UPDATE");
        $this->assertNotFalse($lock);
        $this->assertGreaterThan(strpos($source, 'beginTransaction()'), $lock);
        $this->assertLessThan(strpos($source, "FROM ssl_certs\n                WHERE type_id = :ssltid\n                LIMIT 1\n                FOR UPDATE"), $lock);
    }

} //@formatter:on
