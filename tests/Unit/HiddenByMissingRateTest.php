<?php
/**
 * /tests/Unit/HiddenByMissingRateTest.php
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

class HiddenByMissingRateTest extends TestCase
{
    public static function lists(): array
    {
        return array(
            'domains' => array('domains/index.php', 'fees', 'd', 'Some domains are hidden until they have a fee'),
            'SSL certificates' => array('ssl/index.php', 'ssl_fees', 'sslc', 'Some SSL certificates are hidden until they have a fee'),
        );
    }

    private function hiddenState(string $page): string
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
        $start = strpos($source, '$hidden_empty_state = function ()');
        $this->assertNotFalse($start, $page . ' builds its hidden state in one place');
        return substr($source, $start, strpos($source, '};', $start) - $start);
    }

    // A list joins each fee's exchange rate, so a fee whose currency has no rate (such as while the rate service is
    // down) hides its items just as a missing fee does. The hidden state says the rate is missing only when every
    // hidden item has a fee.
    #[DataProvider('lists')]
    public function testTheHiddenStateTellsAMissingRateFromAMissingFee(string $page, string $fee_table, string $alias, string $fee_title): void
    {
        $state = $this->hiddenState($page);
        $this->assertStringContainsString('SUM(NOT EXISTS (SELECT 1 FROM ' . $fee_table . ' AS f WHERE f.id = ' . $alias . '.fee_id)) AS without_fee', $state);
        $this->assertStringContainsString('FROM ' . $fee_table . ' AS f, currency_conversions AS cc', $state);
        $this->assertStringContainsString("AND cc.user_id = '\" . (int) \$_SESSION['s_user_id'] . \"'", $state);
        $this->assertStringContainsString("if ((int) (\$hidden->without_fee ?? 0) > 0 || (int) (\$hidden->without_rate ?? 0) === 0) {", $state);
        $this->assertStringContainsString("_('" . $fee_title . "')", $state);
        $this->assertStringContainsString("currency has an exchange rate')", $state);
    }

    // Read-only users can't update the rates, so the link is marked as changing data and left out for them
    #[DataProvider('lists')]
    public function testTheUpdateRatesLinkIsLeftOutForReadOnlyUsers(string $page): void
    {
        $this->assertStringContainsString("'/maintenance/update-conversions.php?' . (new DomainMOD\\Csrf())->query(), _('Update Conversion Rates'), 2, true, true);", $this->hiddenState($page));
    }

    // Both places the list shows a hidden state use the one that checks
    #[DataProvider('lists')]
    public function testBothHiddenStatesCheckTheRate(string $page, string $fee_table, string $alias, string $fee_title): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
        $this->assertSame(2, substr_count($source, 'echo $hidden_empty_state();'));
        $this->assertSame(1, substr_count($source, "_('" . $fee_title . "')"));
    }
}
