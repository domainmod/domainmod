<?php
/**
 * /tests/Unit/LayoutTranslatedTextTest.php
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

use PHPUnit\Framework\TestCase;

/*
 * The footer's "Version" and the logos' alt text are translated (5.01.0: they stayed in English in a translated
 * build). These are layout includes, so this checks their source.
 */
class LayoutTranslatedTextTest extends TestCase
{
    public function testTheFooterTranslatesTheVersionLabel()
    {
        $source = self::source('_includes/layout/footer.inc.php');
        $this->assertStringContainsString("<?php echo sprintf(htmlspecialchars(_('Version %s'), ENT_QUOTES, 'UTF-8'), \$layout->ltr(SOFTWARE_VERSION)); ?>", $source);
        $this->assertSame(0, preg_match('/^\s*Version\s*<\?php/m', $source));
    }

    public function testEveryLogoHasATranslatedAltText()
    {
        $logos = 0;
        foreach (glob(dirname(__DIR__, 2) . '/_includes/layout/header*.inc.php') as $path) {
            $file = substr($path, strlen(dirname(__DIR__, 2)) + 1);
            preg_match_all('/<img src="[^"]*\/images\/logo[^"]*" alt="(.*?)" class="/', file_get_contents($path), $images,
                PREG_SET_ORDER);
            foreach ($images as $alt) {
                // Either the logo's own translated text, or empty for the decorative copy laid over it
                $this->assertSame(1, preg_match('/^(|<\?php echo htmlspecialchars\(_\(\'[^\']+\'\), ENT_QUOTES, \'UTF-8\'\); \?>)$/',
                    $alt[1]), $file . ': ' . $alt[0]);
                if ($alt[1] !== '') $logos++;
            }
        }
        // The sidebar's two logos, and the sign-in, installer, and bare pages' logo
        $this->assertSame(5, $logos);
    }

    private static function source($file)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }
} //@formatter:on
