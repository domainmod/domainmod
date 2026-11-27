<?php
/**
 * /tests/Unit/AssetDefaultIconsTest.php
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
 * The asset lists mark the default (see Settings, User Defaults) with its type's icon, as Account Owners, Categories,
 * and IP Addresses already do, never with a star (Greg's choice, 2026-11-27). The default registrar, SSL provider, and
 * hosting provider preselect the provider for a new account, so their labels say so.
 */
class AssetDefaultIconsTest extends TestCase
{
    public static function pages(): array
    {
        return array(
            'registrars' => array('assets/registrars.php', 'Default for new registrar accounts', 'bi-globe2'),
            'registrar accounts' => array('assets/registrar-accounts.php', 'Default for domains', 'bi-globe2'),
            'DNS profiles' => array('assets/dns.php', 'Default for domains', 'bi-globe2'),
            'SSL providers' => array('assets/ssl-providers.php', 'Default for new SSL provider accounts', 'bi-shield-lock'),
            'SSL accounts' => array('assets/ssl-accounts.php', 'Default for SSL certificates', 'bi-shield-lock'),
            'SSL types' => array('assets/ssl-types.php', 'Default for SSL certificates', 'bi-shield-lock'),
            'hosting providers' => array('assets/hosting.php', 'Default for new hosting accounts', 'bi-server'),
            'hosting accounts' => array('assets/hosting-accounts.php', 'Default for hosting services', 'bi-server'),
            'hosting types' => array('assets/hosting-types.php', 'Default for hosting services', 'bi-server'),
        );
    }

    #[DataProvider('pages')]
    public function testTheDefaultUsesItsTypesIcon(string $page, string $label, string $icon): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
        $this->assertStringContainsString("statusBadge(htmlspecialchars(_('" . $label . "'), ENT_QUOTES, 'UTF-8'), _('" . $label . "'), 'warning', '" . $icon . "')", $source);
        $this->assertStringNotContainsString('bi-star', $source);
    }

    // The multi-type pages use the same three icons
    public function testTheMultiTypePagesUseTheSameIcons(): void
    {
        foreach (array('assets/account-owners.php', 'assets/categories.php', 'assets/ip-addresses.php') as $page) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
            foreach (array('bi-globe2', 'bi-shield-lock', 'bi-server') as $icon) $this->assertStringContainsString("'" . $icon . "')", $source, $page);
        }
    }

} //@formatter:on
