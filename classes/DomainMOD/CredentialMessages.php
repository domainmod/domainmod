<?php
/**
 * /classes/DomainMOD/CredentialMessages.php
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

// What the Cleanup actions on saved credentials say (see CredentialCleanup), as plain text
class CredentialMessages
{
    // Encrypt Saved Credentials' result, and whether it worked
    public static function encrypted(array $run)
    {
        if ($run['result'] === 'done') {
            $unreadable = (int) ($run['unreadable'] ?? 0);
            $too_long = (int) ($run['too_long'] ?? 0);
            if ($run['count'] === 0 && $unreadable === 0 && $too_long === 0) return array(true, _('Nothing needed encrypting: every saved credential and MFA secret is already encrypted with the current key.'));
            $message = $run['count'] === 0 ? _('Nothing was encrypted.')
                : sprintf(ngettext('%s saved value was encrypted with the current key.', '%s saved values were encrypted with the current key.', $run['count']), number_format($run['count']));
            if ($unreadable > 0) {
                $message .= ' ' . sprintf(ngettext("%s saved value can't be read with this installation's keys, so it wasn't encrypted (see Administration -> MFA Key).",
                    "%s saved values can't be read with this installation's keys, so they weren't encrypted (see Administration -> MFA Key).", $unreadable), number_format($unreadable));
            }
            if ($too_long > 0) {
                $message .= ' ' . sprintf(ngettext("%s saved value is too long to store encrypted, so it's still stored without encryption. Enter a shorter one, or remove it.",
                    "%s saved values are too long to store encrypted, so they're still stored without encryption. Enter shorter ones, or remove them.", $too_long), number_format($too_long));
            }
            return array($unreadable === 0 && $too_long === 0, $message);
        }
        return array(false, self::refused($run['result']));
    }

    // Stop Encrypting's result, and whether it worked
    public static function stopped(array $run)
    {
        if ($run['result'] === 'done') {
            return array(true, sprintf(ngettext('Encryption was stopped, and %s saved value is now stored without encryption.', 'Encryption was stopped, and %s saved values are now stored without encryption.', $run['count']), number_format($run['count']))
                . ' ' . _('The MFA key can now be removed from the configuration.'));
        }
        if ($run['result'] === 'unreadable') {
            return array(false, sprintf(ngettext("Nothing was changed, because %s saved value can't be read with this installation's key. Enter it again or remove it, then try again.",
                "Nothing was changed, because %s saved values can't be read with this installation's key. Enter them again or remove them, then try again.", count($run['items'])), number_format(count($run['items']))));
        }
        if ($run['result'] === 'unstorable') {
            return array(false, sprintf(ngettext("Nothing was changed, because %s saved value has characters (such as emoji) that can't be stored without encryption. Enter it again without those characters, or remove it, then try again.",
                "Nothing was changed, because %s saved values have characters (such as emoji) that can't be stored without encryption. Enter them again without those characters, or remove them, then try again.", count($run['items'])), number_format(count($run['items']))));
        }
        return array(false, self::refused($run['result']));
    }

    // Use This Key Again's result, and whether it worked
    public static function usedAgain($result)
    {
        if ($result === 'done') return array(true, _('The configured MFA key is the key in use again, and new values are encrypted with it. Encrypt Saved Credentials (or the daily System Cleanup) encrypts the values saved without it.'));
        if ($result === 'already') return array(true, _('The configured MFA key is already the key in use.'));
        if ($result === 'unknown') return array(false, _("This installation hasn't used the configured MFA key before, so it starts using it the next time a credential is saved or Encrypt Saved Credentials runs."));
        return array(false, self::refused($result));
    }

    // Why an action didn't run
    public static function refused($result)
    {
        if ($result === 'not_ready') return _('This becomes available after the next database update.');
        if ($result === 'no_key') return _('No MFA key is set, so nothing was changed. Administration -> MFA Key shows how to set one.');
        if ($result === 'stopped') return _('Encryption was stopped with this key, so nothing was encrypted. Use This Key Again turns it back on.');
        if ($result === 'changed') return _("The configured MFA key isn't the key DomainMOD is using now, so nothing was changed. If you meant to go back to it, run Use This Key Again. Otherwise, restart the web server (or recreate the container) so every process loads the current key.");
        if ($result === 'pending') return _("Nothing was changed, because DomainMOD is still putting back its key settings after a restore. Please try again.");
        return _("Nothing was changed, because the saved credentials are encrypted but no MFA key is set.");
    }

} //@formatter:on
