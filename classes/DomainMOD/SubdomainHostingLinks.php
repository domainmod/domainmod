<?php
/**
 * /classes/DomainMOD/SubdomainHostingLinks.php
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
namespace DomainMOD;

/*
 * A subdomain's hosting services (the subdomain_hosting_services table, added with subdomains in the 4.28.0 database
 * update): one row per subdomain and service, with the same rules and limit as a domain's (DomainHostingLinks, whose
 * reads and writes it shares). Writers hold the hosting lock before their transaction, then lock the parent domains
 * and the subdomains (see Subdomains), then the link rows.
 */
class SubdomainHostingLinks extends DomainHostingLinks
{
    const LINK_TABLE = 'subdomain_hosting_services';
    const ITEM_TABLE = 'subdomains';
    const ITEM_COLUMN = 'subdomain_id';

    // The link table's columns, for the restore's check of its shape
    const TABLE_COLUMNS = array('id', 'subdomain_id', 'service_id', 'insert_time');

    // Whether subdomains are available (the tables and columns are there, see Subdomains::isAvailable())
    public static function isAvailable($pdo = null)
    {
        return Subdomains::isAvailable($pdo);
    }

    // The link table, as install/go.php and the 4.28.0 update create it
    public static function tableSql()
    {
        return "
        CREATE TABLE IF NOT EXISTS `subdomain_hosting_services` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `subdomain_id` INT(10) UNSIGNED NOT NULL,
            `service_id` INT(10) UNSIGNED NOT NULL,
            `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (`id`),
            UNIQUE KEY `subdomain_service` (`subdomain_id`, `service_id`),
            KEY `service_subdomain` (`service_id`, `subdomain_id`)
        ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1";
    }

    // The message for more services than MAX_SERVICES
    public static function limitMessage()
    {
        return sprintf(ngettext('A subdomain can have up to %s hosting service.', 'A subdomain can have up to %s hosting services.',
            self::MAX_SERVICES), number_format(self::MAX_SERVICES));
    }

    // Deletes every link to a hosting service (the service's delete, in its transaction). Returns the rows removed.
    public function deleteForService($service_id)
    {
        $stmt = $this->pdo->prepare("DELETE FROM subdomain_hosting_services WHERE service_id = :service_id");
        $stmt->bindValue('service_id', (int) $service_id, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

} //@formatter:on
