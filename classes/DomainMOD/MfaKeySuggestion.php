<?php
/**
 * /classes/DomainMOD/MfaKeySuggestion.php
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
 * The Dashboard's MFA key notices for administrators while MFA is available and no MFA key is set (see SecretKey and
 * .data/plans/MFA-SECRET-KEY-PLAN.local.md), in two kinds:
 *   'suggest'  No key yet (no MFA secret is a well-formed encrypted value): a suggestion to set one, in the Dashboard's
 *              Suggestions card, linking to Administration -> MFA Key, which can be hidden for good with its Hide button
 *              (settings.mfa_key_suggestion, on from the 4.28.0 database update and for new installs)
 *   'missing'  Key missing (some MFA secret is a well-formed encrypted value): put the original key back. It's a problem
 *              warning above the card (System::showProblem()), since it's a problem rather than a tip, and it ignores the
 *              flag and can't be hidden for good (its close button only hides it until the next page).
 * Only RefreshSuggestion's flag handling (isAvailable(), clear(), and COLUMN) and its card row (row()) are reused: this
 * suggestion has no task, so it has its own eligibility and text. Neither notice ever shows a key.
 */
class MfaKeySuggestion extends RefreshSuggestion
{
    // The name the Hide form gives admin/scheduler/suggestion.php (not a task)
    const TASK_SLUG = 'mfa-key';
    const COLUMN = 'mfa_key_suggestion';
    const ICON = 'bi-key';

    /*
     * Which notice to show: 'suggest', 'missing', or '' for none. Only to administrators who aren't read-only (the flags
     * as the database has them now, see System::authFlags()), never on the demo, never with a key set ($key, or the
     * configured key when it's null), and only once the database has MFA. A check that can't be read shows nothing, so a
     * failed check never reads as "No key yet".
     */
    public static function kind(\PDO $pdo, $is_admin, $read_only, $demo, $key = null)
    {
        if ($demo || (int) $is_admin !== 1 || (string) $read_only !== '0') return '';
        if (SecretKey::isSet($key ?? SecretKey::configured())) return '';

        // From the credential encryption on, "Key missing" also counts encrypted saved credentials and a recorded key (see
        // KeyState::status()), and an install with no MFA gets both kinds once the key's columns are there
        try {
            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
            if (!TwoFactor::isAvailable($version) && !KeyState::isReady($pdo)) return '';
            $status = KeyState::status($pdo);
            if ($status === 'missing') return 'missing';
            // (a restore's key settings still to be put back: keyStateHtml() says so, and no new key is suggested)
            if ($status === 'pending') return '';
        } catch (\Throwable $e) {
            return '';
        }

        if (!static::isAvailable($pdo)) return '';
        try {
            $flag = (int) $pdo->query("
                SELECT `" . static::COLUMN . "`
                FROM settings")->fetchColumn();
        } catch (\Throwable $e) {
            return '';
        }
        return $flag === 1 ? 'suggest' : '';
    }

    // Whether the dismissable "No key yet" suggestion shows (see kind())
    public static function shows(\PDO $pdo, $is_admin, $read_only, $demo)
    {
        return static::kind($pdo, $is_admin, $read_only, $demo) === 'suggest';
    }

    // The suggestion's text, with %s placeholders around the MFA Key page's link
    protected static function message()
    {
        return _("MFA secrets and saved credentials aren't encrypted, because no MFA key is set. %sAdministration -> MFA Key%s shows how to set one, so do it before anyone turns on MFA or saves a credential.");
    }

    public static function clearedMessage()
    {
        return _("The suggestion won't be shown again. %sAdministration -> MFA Key%s shows how to set an MFA key at any time.");
    }

    // Where the suggestion and its cleared message link to
    public static function clearedUrl()
    {
        return WEB_ROOT . '/admin/mfa-key/';
    }

    // The "No key yet" suggestion's one line in the Suggestions card
    public static function summary()
    {
        return _('Set an MFA key');
    }

    // Its full text, with a link to the MFA Key page
    public static function details()
    {
        return sprintf(htmlspecialchars(static::message(), ENT_QUOTES, 'UTF-8'), '<a href="' . htmlspecialchars(static::clearedUrl(), ENT_QUOTES, 'UTF-8') . '">', '</a>');
    }

    /*
     * The "Key missing" warning, in the Dashboard's problem layout (System::showProblem()): a headline, what it means, a
     * link to the MFA Key page, and the full "Key missing" words behind More (covering the saved credentials once the
     * database has the key's columns). It offers no key, and it can't be hidden for good: the close button only hides it
     * until the next page, since it's a problem that stops credentials being saved, not a tip.
     */
    public static function missingHtml(System $system)
    {
        $pdo = Database::hasInstance() ? Database::getInstance()->cnxx : null;
        $credentials = $pdo !== null && KeyState::isReady($pdo);
        $message = $credentials ? SecretKey::credentialsMissingMessage($pdo) : SecretKey::missingMessage();
        $summary = $credentials
            ? _("Credentials can't be saved, and users with MFA may not be able to sign in.")
            : _('Users with MFA may not be able to sign in.');
        return $system->showProblem(_('The MFA key is missing'), $summary, static::problemLinks(), $message);
    }

    // The problem warnings' one link, to the MFA Key page, where they're fixed
    protected static function problemLinks()
    {
        return array(array(static::clearedUrl(), _('MFA Key'), false));
    }

    /*
     * The notice for the Dashboard's own block while the key settings saved before a restore haven't been put back yet
     * ('pending', a problem warning), or while the configured key isn't the one in use: encryption was stopped with it
     * (the key can come out once nothing is encrypted, or Use This Key Again turns encryption back on), or DomainMOD uses
     * another key (a process that hasn't loaded the new key yet, or a key to use again on purpose). The same
     * administrators as kind(), or '' for none.
     */
    public static function keyStateHtml(System $system, \PDO $pdo, $is_admin, $read_only, $demo)
    {
        if ($demo || (int) $is_admin !== 1 || (string) $read_only !== '0') return '';
        try {
            $status = KeyState::status($pdo);
            // A problem, in the same layout as "Key missing" (see missingHtml()). The MFA Key page tries to put the
            // settings back each time it opens (KeyState::settle()), and says what to check when it can't.
            if ($status === 'pending') {
                return $system->showProblem(_("The encryption key settings saved before a restore haven't been put back"),
                    _("Credentials can't be saved until they're put back."), static::problemLinks(),
                    _("Open Administration -> MFA Key, which tries to put them back and says what to check if it can't."));
            }
            if (!KeyState::isReady($pdo) || !SecretKey::isSet()) return '';
            if ($status === 'stopped') {
                $message = KeyState::anyEncrypted($pdo)
                    ? _('Encryption was stopped, but some saved values are encrypted again (such as from a restore). Run Stop Encrypting again on %sAdministration -> Cleanup%s before you remove the MFA key.')
                    : _('Encryption was stopped, so the MFA key can now be removed from the configuration. To turn encryption back on, run Use This Key Again on %sAdministration -> Cleanup%s.');
            } elseif ($status === 'changed') {
                // A problem, since saves are refused (see KeyState::mode()), in the same layout as "Key missing", with the
                // full words behind More (plain text there, so the Cleanup page is named rather than linked). "Stopped"
                // stays a plain warning: values are still saved then, just not encrypted.
                return $system->showProblem(_("The configured MFA key isn't the one in use"),
                    _("Credentials can't be saved until the configured key matches the one in use."), static::problemLinks(),
                    _("The configured MFA key isn't the key DomainMOD is using now, so credentials can't be saved. Restart the web server (or recreate the container) so every process loads the current key, or, to go back to this key on purpose, run Use This Key Again on Administration -> Cleanup."));
            } else {
                return '';
            }
        } catch (\Throwable $e) {
            return '';
        }
        return $system->showMessageWarning(sprintf(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'),
            '<a href="' . htmlspecialchars(WEB_ROOT . '/admin/maintenance/', ENT_QUOTES, 'UTF-8') . '">', '</a>'));
    }

} //@formatter:on
