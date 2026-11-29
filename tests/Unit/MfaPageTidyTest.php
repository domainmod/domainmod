<?php
/**
 * /tests/Unit/MfaPageTidyTest.php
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

// Small leftovers from the MFA layout review
class MfaPageTidyTest extends TestCase
{
    private function security()
    {
        return file_get_contents(dirname(__DIR__, 2) . '/settings/security/index.php');
    }

    // After a recovery code sign-in, the button under MFA's card regenerates the codes without a code, so the form that
    // asks for one is left out, and the page has one Regenerate Recovery Codes control
    public function testARecoveryCodeSignInHasOneRegenerateControl(): void
    {
        $source = $this->security();
        $guard = strpos($source, 'if (!$has_recovery_permission) {');
        $this->assertNotFalse($guard);
        // The guard's block, up to its closing brace, holds the whole form that asks for a code
        $block = substr($source, $guard, strpos($source, "\n    }\n", $guard) - $guard);
        foreach (array("echo \$form->showFormTop('<div class=\"domainmod-form mb-5\">');", "echo \$form->showInputHidden('action', 'regenerate');",
                     "echo \$form->showSubmitButton(_('Regenerate Recovery Codes'), '', '');", "echo \$form->showFormBottom('</div>');") as $part) {
            $this->assertStringContainsString($part, $block);
        }
        // With recovery permission, the button under MFA's card regenerates the codes instead (the do=regenerate step)
        $this->assertStringContainsString("if (\$has_recovery_permission) {", $source);
        $this->assertStringContainsString("\$layout->linkButton('index.php?do=regenerate', _('Regenerate Recovery Codes'))", $source);
        $this->assertSame(1, substr_count($source, "\$layout->linkButton('index.php?do=regenerate', _('Regenerate Recovery Codes'))"));
    }

    // The regenerate confirmation is in a card, with its button under it, like the page's other steps
    public function testTheRegenerateConfirmationHasACard(): void
    {
        $source = $this->security();
        $start = strpos($source, "} elseif (\$do === 'regenerate' && \$do_permitted) {");
        $step = substr($source, $start, strpos($source, '} elseif', $start + 10) - $start);
        $this->assertStringContainsString("\$layout->formSection(_('Regenerate Recovery Codes'), 'regenerate-recovery', ob_get_clean());", $step);
        $this->assertStringContainsString("<p class=\"domainmod-span-all\">' . _('This replaces all of your recovery codes with a new set.') . '</p>'", $step);
        $this->assertLessThan(strpos($step, 'showSubmitButton('), strpos($step, 'formSection('));
    }

    public function testRequireMfaForAllUsersSaysPlainlyWhatUsersCanDo(): void
    {
        $admin = file_get_contents(dirname(__DIR__, 2) . '/admin/settings/index.php');
        $this->assertStringContainsString("_('Until users turn on MFA for their own account, they can only change their password and set up MFA. You need MFA on for your own account first. It applies to password sign-ins only, since a single sign-on provider handles its own MFA.')", $admin);
        $this->assertStringNotContainsString('set it up until they do', $admin);
    }
}
