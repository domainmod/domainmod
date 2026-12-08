<?php
/**
 * /classes/DomainMOD/SecretKey.php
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
 * The MFA key ($secret_key in config.inc.php, SECRET_KEY), which encrypts each user's MFA secret (see TwoFactor). See
 * .data/plans/MFA-SECRET-KEY-PLAN.local.md for the design.
 *
 * DomainMOD never stores a key it made, since a key kept somewhere it can lose would leave every encrypted secret
 * unreadable. It suggests one instead (suggest()), shown only over HTTPS and never saved, logged, or put in a URL, and it
 * names the key in use by an id (idOf()), a label that can't be turned back into a strong key.
 *
 * Every stored MFA secret falls in exactly one bucket (bucket()): 'fine' (it opens with the key, or with the previous
 * key), 'unreadable' (a well-formed encrypted secret neither key opens), 'encrypted' (a well-formed encrypted secret
 * with no key set), 'raw' (a valid secret stored without encryption), or 'damaged' (anything no key can fix: a 'raw:'
 * value that isn't a secret, a malformed encrypted value, or a value in no format). An encrypted secret is 4.27.0's
 * 'enc1:' format or the saved credentials' envelope ('<enc1>' with the key's id, see SecretBox), each with its own exact
 * well-formed check. Users with no secret aren't counted.
 */
class SecretKey
{
    // A suggested key: 32 random bytes as 64 hex characters, as `openssl rand -hex 32` makes
    const SUGGESTION_BYTES = 32;
    // A key shorter than this is weak. It still works, since refusing it would lock out the users it already protects.
    const MIN_LENGTH = 32;
    // The id people see: the first characters of the key's fingerprint (fingerprintOf())
    const ID_LENGTH = 16;
    // The commands that make a key on the server, as config.SAMPLE.inc.php gives them
    const OPENSSL_COMMAND = 'openssl rand -hex 32';
    const PHP_COMMAND = 'php -r \'echo bin2hex(random_bytes(32)), "\n";\'';
    // The Docker image's variable for the key
    const DOCKER_VARIABLE = 'DOMAINMOD_SECRET_KEY';
    // A well-formed encrypted secret's bytes once decoded: the nonce, a 20-byte secret's ciphertext (GCM doesn't change
    // its length), and the tag
    const ENCRYPTED_BYTES = TwoFactor::NONCE_BYTES + TwoFactor::SECRET_BYTES + TwoFactor::TAG_BYTES;
    const BUCKETS = array('fine', 'unreadable', 'encrypted', 'raw', 'damaged');

    // The configured key (SECRET_KEY), or '' when there isn't one
    public static function configured()
    {
        return TwoFactor::configuredKey();
    }

    // Whether a key is set ($key, or the configured key when it's null)
    public static function isSet($key = null)
    {
        $key = $key ?? self::configured();
        return is_string($key) && $key !== '';
    }

    // A new key, never saved: 64 hex characters
    public static function suggest()
    {
        return bin2hex(random_bytes(self::SUGGESTION_BYTES));
    }

    // Whether a set key is shorter than MIN_LENGTH characters
    public static function isWeak($key = null)
    {
        $key = $key ?? self::configured();
        return self::isSet($key) && strlen($key) < self::MIN_LENGTH;
    }

    // The key's fingerprint, 64 hex characters, from a key derived for this purpose only, so it can't be turned back
    // into a strong key. It's kept whole so a later release can tell keys apart.
    public static function fingerprintOf($key)
    {
        return hash_hmac('sha256', 'domainmod-key-id', hash_hkdf('sha256', (string) $key, 32, 'domainmod-key-id'));
    }

    // The id people see, such as 3f9a12c0b7d41e55: the fingerprint's first ID_LENGTH characters
    public static function idOf($key)
    {
        return substr(self::fingerprintOf($key), 0, self::ID_LENGTH);
    }

    // The configured key's id, or null when no key is set
    public static function currentId()
    {
        return self::isSet() ? self::idOf(self::configured()) : null;
    }

    /*
     * Whether a key may be shown on this request: only over HTTPS (TwoFactor::isHttps(), the trust "Remember This Device"
     * relies on), so a key never crosses an unencrypted connection. $full_url is the Full DomainMOD URL as the database
     * has it now. The installer has none yet, so it passes '' and only the web server's own HTTPS flag counts.
     */
    public static function canShow($full_url)
    {
        return TwoFactor::isHttps($full_url);
    }

    /*
     * Whether the installer's last step may suggest a key: only when the database has no users table holding an MFA secret
     * and no encrypted saved credential (a partly restored database the installer would keep, whose values need their own
     * key). A check that fails says no, and the installer works as before.
     */
    public static function installerMayShow(\PDO $pdo)
    {
        try {
            $has_column = (int) $pdo->query("
                SELECT COUNT(*)
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'users'
                  AND COLUMN_NAME = 'two_factor_secret'")->fetchColumn() > 0;
            if ($has_column && (int) $pdo->query("
                SELECT COUNT(*)
                FROM users
                WHERE two_factor_secret <> ''")->fetchColumn() > 0) return false;
            // Nor when any saved credential is encrypted (see KeyState::anyEncrypted())
            KeyState::forget();
            return !KeyState::anyEncrypted($pdo);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /*
     * How to set a key, as HTML, for the installer's last step ($context 'install') and the MFA Key page ('page'): with
     * $key (a suggestion, shown only over HTTPS), the exact setting to add, otherwise the command that makes one on the
     * server and the line to put it in. $docker picks DOMAINMOD_SECRET_KEY over config.inc.php. Each value is in a
     * copyable block (UpgradeGuide::commandBlock(), whose Copy button js/copy-command.js shows), left to right.
     */
    public static function setupHtml($context, $docker, $key, UpgradeGuide $guide)
    {
        $esc = function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
        $install = $context === 'install';
        $html = '';

        if ($key !== null) {
            if ($docker) {
                $html .= '<p>' . $esc($install
                    ? _("Before you install, set DOMAINMOD_SECRET_KEY to this value in your container's settings (in .env, if you use the Compose file), then recreate the container after the installation finishes, before anyone turns on MFA. Recreating it now would start the installer again.")
                    : _("Set DOMAINMOD_SECRET_KEY to this value in your container's settings (in .env, if you use the Compose file), then recreate the container.")) . '</p>';
                $html .= $guide->commandBlock(array($key));
            } else {
                $html .= '<p>' . $esc($install
                    ? _("Before you install, add this line to config.inc.php, so DomainMOD can encrypt each user's MFA secret and every saved credential.")
                    : _("Add this line to config.inc.php, so DomainMOD can encrypt each user's MFA secret and every saved credential.")) . '</p>';
                $html .= $guide->commandBlock(array("\$secret_key = '" . $key . "';"));
            }
        } else {
            $html .= '<p>' . $esc($install ? _('Before you install, run this command on your server to make a key.') : _('Run this command on your server to make a key.')) . '</p>';
            $html .= $guide->commandBlock(array(self::OPENSSL_COMMAND));
            if ($docker) {
                $html .= '<p>' . $esc($install
                    ? _("Then set DOMAINMOD_SECRET_KEY to it in your container's settings (in .env, if you use the Compose file), and recreate the container after the installation finishes, before anyone turns on MFA. Recreating it now would start the installer again.")
                    : _("Then set DOMAINMOD_SECRET_KEY to it in your container's settings (in .env, if you use the Compose file), and recreate the container.")) . '</p>';
            } else {
                $html .= '<p>' . $esc(_("Then add it to config.inc.php in this line, in place of YOUR-KEY, so DomainMOD can encrypt each user's MFA secret and every saved credential.")) . '</p>';
                $html .= $guide->commandBlock(array("\$secret_key = 'YOUR-KEY';"));
            }
        }

        $html .= '<p>' . $esc(_("Store the key safely, apart from your backups, since it isn't in them.")) . ' '
            . $esc($docker ? _("If you've set DOMAINMOD_SECRET_KEY since opening this page, keep that one instead.")
                : _("If you've set a \$secret_key in config.inc.php since opening this page, keep that one instead.")) . '</p>';
        if (!$install) {
            $html .= '<p>' . $esc(_("Set it once, then check that this page shows Set and note the key ID. To change it later, follow Changing the Key in the User Guide's Security and MFA page, since users with MFA on would otherwise be locked out and saved credentials couldn't be read.")) . '</p>';
        }
        return $html;
    }

    /*
     * Whether a stored secret is a well-formed encrypted value: 'enc1:' and strict base64 of exactly ENCRYPTED_BYTES
     * bytes, or the envelope (SecretBox::isWellFormed()) holding exactly as many
     */
    public static function isWellFormedEncrypted($stored)
    {
        if (SecretBox::isSealed($stored)) return SecretBox::isWellFormed($stored, self::ENCRYPTED_BYTES);
        if (!is_string($stored) || strncmp($stored, TwoFactor::ENCRYPTED_PREFIX, strlen(TwoFactor::ENCRYPTED_PREFIX)) !== 0) {
            return false;
        }
        $data = base64_decode(substr($stored, strlen(TwoFactor::ENCRYPTED_PREFIX)), true);
        return is_string($data) && strlen($data) === self::ENCRYPTED_BYTES;
    }

    // A stored secret's bucket with $key and $previous (see the class comment), or 'none' for a user with no secret
    public static function bucket($stored, $user_id, $key, $previous = '')
    {
        if (!is_string($stored) || $stored === '') return 'none';

        if (strncmp($stored, TwoFactor::RAW_PREFIX, strlen(TwoFactor::RAW_PREFIX)) === 0) {
            return TwoFactor::decodeWithKey($stored, $user_id, '') === false ? 'damaged' : 'raw';
        }

        if (!self::isWellFormedEncrypted($stored)) return 'damaged';
        if (!self::isSet($key)) return 'encrypted';

        if (TwoFactor::decodeWithKey($stored, $user_id, $key) !== false) return 'fine';
        if (self::isSet($previous) && $previous !== $key && TwoFactor::decodeWithKey($stored, $user_id, $previous) !== false) return 'fine';
        return 'unreadable';
    }

    /*
     * How many users' secrets are in each bucket with $key (the configured key when it's null), as an array keyed by
     * BUCKETS. Only for a database with MFA (TwoFactor::isAvailable()). Each user's secret is decoded with their own id.
     */
    public static function counts(\PDO $pdo, $key = null, $previous = null)
    {
        $key = $key ?? self::configured();
        // The previous key only counts beside the configured one: counts with no key ('') are about what's encrypted
        $previous = $key === '' ? '' : ($previous ?? SecretBox::previousKey());
        $counts = array_fill_keys(self::BUCKETS, 0);
        $stmt = $pdo->query("
            SELECT id, two_factor_secret
            FROM users
            WHERE LENGTH(two_factor_secret) > 0");
        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $bucket = self::bucket($row['two_factor_secret'], (int) $row['id'], $key, $previous);
            if ($bucket !== 'none') $counts[$bucket]++;
        }
        $stmt->closeCursor();
        return $counts;
    }

    // Whether any user's secret is a well-formed encrypted value, whatever the key: "Key missing" rather than "No key yet"
    public static function encryptedSecretsExist(\PDO $pdo)
    {
        $counts = self::counts($pdo, '');
        return $counts['encrypted'] > 0;
    }

    // How many users' secrets no key can fix, whatever the key
    public static function damagedSecretsCount(\PDO $pdo)
    {
        return self::counts($pdo, '')['damaged'];
    }

    /*
     * The key's state from the counts: 'set' (a key is set), 'missing' (no key, but some secret is a well-formed
     * encrypted value, which only the original key opens), or 'none' (no key yet)
     */
    public static function state(array $counts, $key = null)
    {
        if (self::isSet($key ?? self::configured())) return 'set';
        return ($counts['encrypted'] ?? 0) > 0 ? 'missing' : 'none';
    }

    /*
     * The key's status as plain text, for the MFA Key page, System Information, and System Settings: "Not set", "Not
     * set, but ... encrypted. Put the original key back.", or "Set (key ID ...)", noting a weak key. The id is
     * left-to-right text, so a page that shows it as HTML isolates it (statusHtml()).
     */
    public static function statusText(array $counts, $key = null)
    {
        $key = $key ?? self::configured();
        $state = self::state($counts, $key);
        if ($state === 'missing') {
            return sprintf(ngettext("Not set, but %s user's MFA secret is encrypted. Put the original key back.",
                "Not set, but %s users' MFA secrets are encrypted. Put the original key back.", $counts['encrypted']), number_format($counts['encrypted']));
        }
        if ($state === 'none') return _('Not set');
        if (!self::isWeak($key)) return sprintf(_('Set (key ID %s)'), self::idOf($key));
        // TRANSLATORS: %1$s is the key's ID, and %2$s is a number of characters
        return sprintf(ngettext('Set (key ID %1$s), shorter than %2$s character', 'Set (key ID %1$s), shorter than %2$s characters', self::MIN_LENGTH),
            self::idOf($key), self::MIN_LENGTH);
    }

    // statusText() as HTML, with the id isolated left to right (see Layout::ltr())
    public static function statusHtml(array $counts, $key = null)
    {
        $key = $key ?? self::configured();
        $esc = function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
        if (self::state($counts, $key) !== 'set') return $esc(self::statusText($counts, $key));
        if (!self::isWeak($key)) return sprintf($esc(_('Set (key ID %s)')), (new Layout())->ltr(self::idOf($key)));
        // TRANSLATORS: %1$s is the key's ID, and %2$s is a number of characters
        return sprintf($esc(ngettext('Set (key ID %1$s), shorter than %2$s character', 'Set (key ID %1$s), shorter than %2$s characters', self::MIN_LENGTH)),
            (new Layout())->ltr(self::idOf($key)), self::MIN_LENGTH);
    }

    /*
     * The key's status as HTML for the MFA Key page, System Information, and System Settings, covering the saved
     * credentials as well as MFA secrets once the database has the key's columns (see KeyState::status()): "Not set",
     * "Not set, but saved values are encrypted", "Set" with its id, encryption stopped, or a key that isn't the one in
     * use. Before then, statusHtml() from the MFA secrets' counts, as it was shown before this update.
     */
    public static function overallStatusHtml(\PDO $pdo, array $counts)
    {
        $esc = function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
        if (KeyState::status($pdo) === 'pending') return $esc(_('Key settings not put back after a restore yet (see Administration -> MFA Key)'));
        if (!KeyState::isReady($pdo)) return self::statusHtml($counts);
        $state = KeyState::peek($pdo);
        $status = KeyState::status($pdo, $state);
        $layout = new Layout();
        if ($status === 'missing') return $esc(_('Not set, but saved values are encrypted. Put the original key back.'));
        if ($status === 'none') return $esc(_('Not set'));
        $id = $layout->ltr(self::idOf(self::configured()));
        if ($status === 'stopped') return sprintf($esc(_('Set (key ID %s), but encryption was stopped')), $id);
        if ($status === 'changed') {
            if ($state['current'] === '') return sprintf($esc(_('Set (key ID %s), but encryption was stopped with another key')), $id);
            return sprintf($esc(_('Set (key ID %1$s), but DomainMOD uses key ID %2$s')), $id, $layout->ltr(substr($state['current'], 0, self::ID_LENGTH)));
        }
        return self::statusHtml($counts);
    }

    /*
     * What the counts mean, one plain-text line each, for the MFA Key page: damaged secrets in both key states, secrets
     * the key can't read (with a key), and secrets stored without encryption (worded for whether a key is set, and, with
     * KeyState::status() as $status, for a key that isn't the one in use, such as after Stop Encrypting, and for a
     * restore's key settings still to be put back, when a correct code doesn't encrypt a secret)
     */
    public static function countLines(array $counts, $key = null, $status = null)
    {
        $key = $key ?? self::configured();
        $lines = array();
        if ($counts['damaged'] > 0) $lines[] = self::damagedLine($counts['damaged']);
        if (self::isSet($key) && $counts['unreadable'] > 0) $lines[] = self::unreadableLine($counts['unreadable']);
        if ($counts['raw'] > 0) {
            $number = number_format($counts['raw']);
            if ($status === 'unknown') {
                // (a key state check that failed: nothing is promised)
                $lines[] = sprintf(ngettext("%s user's MFA secret is stored without encryption.", "%s users' MFA secrets are stored without encryption.", $counts['raw']), $number);
            } elseif ($status === 'pending') {
                $lines[] = sprintf(ngettext("%s user's MFA secret is stored without encryption and won't be encrypted until the key settings saved before a restore are put back.",
                    "%s users' MFA secrets are stored without encryption and won't be encrypted until the key settings saved before a restore are put back.", $counts['raw']), $number);
            } elseif (self::isSet($key) && in_array($status, array('stopped', 'changed'), true)) {
                $lines[] = sprintf(ngettext("%s user's MFA secret is stored without encryption and won't be encrypted while the configured key isn't the key in use.",
                    "%s users' MFA secrets are stored without encryption and won't be encrypted while the configured key isn't the key in use.", $counts['raw']), $number);
            } else {
                $lines[] = self::isSet($key)
                    ? sprintf(ngettext("%s user's MFA secret is stored without encryption until they next use a correct code from their authenticator app.",
                        "%s users' MFA secrets are stored without encryption until each one next uses a correct code from their authenticator app.", $counts['raw']), $number)
                    : sprintf(ngettext("%s user's MFA secret is stored without encryption. After an MFA key is set, it will be encrypted the next time they enter a correct code from their authenticator app.",
                        "%s users' MFA secrets are stored without encryption. After an MFA key is set, each secret will be encrypted the next time its user enters a correct code from their authenticator app.", $counts['raw']), $number);
            }
        }
        return $lines;
    }

    // No key opens a damaged secret, so the account with the username admin, which no one else can reset, needs a code
    protected static function damagedLine($count)
    {
        return sprintf(ngettext("%s user's MFA secret is damaged, so they need a recovery code or an administrator's reset.", "%s users' MFA secrets are damaged, so they need a recovery code or an administrator's reset.", $count), number_format($count))
            . ' ' . _("No one else can reset the account with the username admin, so if it's one of them, only a recovery code can let it back in.");
    }

    protected static function unreadableLine($count)
    {
        return sprintf(ngettext("%s user's MFA secret can't be read with this key. The key may have been changed or lost, and they need a recovery code or an administrator's reset to sign in.",
            "%s users' MFA secrets can't be read with this key. The key may have been changed or lost, and they need a recovery code or an administrator's reset to sign in.", $count), number_format($count));
    }

    /*
     * What Backup & Restore says about the MFA key, which isn't in backups, as HTML lines (the id isolated left to right):
     * with no key but well-formed encrypted secrets, keep every key that encrypted the data. With a key, store it (with its
     * id), noting the backups need it when some secrets open with it, and keep other keys too when some don't. With no key
     * and nothing encrypted, nothing. $plain_credentials is how many saved credentials are stored without encryption (see
     * CredentialCleanup), which the no-key line covers too.
     */
    public static function backupLines(array $counts, $key = null, $plain_credentials = 0)
    {
        $key = $key ?? self::configured();
        $esc = function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
        $state = self::state($counts, $key);
        if ($state === 'missing') {
            return array($esc(_("These backups include MFA secrets encrypted with an MFA key that isn't set now, and they may need more than one key. Keep every key that encrypted this data, including keys from any installation it was restored from, since each secret can only be read with the key that encrypted it.")));
        }
        // No key yet, with MFA secrets or saved credentials stored: they're in these backups as they are, so whoever holds a
        // backup can read them
        if ($state === 'none') {
            if (($counts['raw'] ?? 0) <= 0 && (int) $plain_credentials <= 0) return array();
            return array(sprintf($esc(_("MFA secrets and saved credentials aren't encrypted, because no MFA key is set, so these backups include them as they are. %sAdministration -> MFA Key%s shows how to set one.")),
                '<a href="' . $esc(WEB_ROOT . '/admin/mfa-key/') . '">', '</a>'));
        }
        if ($state !== 'set') return array();

        $id = (new Layout())->ltr(self::idOf($key));
        $lines = array();
        $lines[] = $counts['fine'] > 0
            ? sprintf($esc(_("Backups don't include the MFA key. Store the key configured now (key ID %s) safely, apart from your backups, and note that these backups need it.")), $id)
            : sprintf($esc(_("Backups don't include the MFA key. Store it (key ID %s) safely, apart from your backups.")), $id);
        if ($counts['unreadable'] > 0) {
            $lines[] = $esc(_("Some MFA secrets here can't be read with the configured key and may need another one, such as an earlier key or one from an installation this data was restored from, so keep those keys too."));
        }
        return $lines;
    }

    /*
     * The "Key missing" notice's words, shared by the Dashboard, the MFA Key page, and the restore results. After a
     * restore ($after_restore), it says to put the key back before anyone signs in or sets up a new authenticator, since a
     * replacement authenticator set up first would be saved without encryption.
     */
    public static function missingMessage($after_restore = false)
    {
        return _("Some users' MFA secrets are encrypted, but no MFA key is set.") . ' '
            . ($after_restore
                ? _('Put the original key back in config.inc.php (or DOMAINMOD_SECRET_KEY for Docker, then recreate the container) before anyone signs in or sets up a new authenticator.')
                : _('Put the original key back in config.inc.php (or DOMAINMOD_SECRET_KEY for Docker, then recreate the container).'))
            . ' ' . _("A new key won't open the encrypted MFA secrets.") . ' '
            . _("If the original key is lost, or the secrets were encrypted with more keys than the current and previous ones that can be set, users whose secrets can't be read need a recovery code or an administrator's reset.")
            . ' ' . self::adminSentence();
    }

    /*
     * The "Key missing" words once the saved credentials can be encrypted too (see KeyState): saved values are
     * encrypted, or a key is recorded as in use, but no MFA key is set. It gives the recorded key's id when one is known,
     * and says to put that key back, not to make a new one. With only a previous key set (which still reads values but
     * never seals any), it says the current key is missing and counts only the values neither configured key opens. A
     * read that fails leaves out what it would have added (the key ID, or the count), so the warning itself still shows.
     */
    public static function credentialsMissingMessage(\PDO $pdo, $after_restore = false)
    {
        try {
            $state = KeyState::peek($pdo);
            $known = $state['current'] !== '' ? substr($state['current'], 0, self::ID_LENGTH) : '';
        } catch (\Throwable $e) {
            $known = '';
        }
        $previous = self::isSet(SecretBox::previousKey());
        if ($previous) {
            $message = $known !== ''
                ? sprintf(_("Saved values are encrypted, but the current MFA key isn't set. DomainMOD was using the key with key ID %s."), $known)
                : _("Saved values are encrypted, but the current MFA key isn't set.");
        } else {
            $message = $known !== ''
                ? sprintf(_('Saved values are encrypted, but no MFA key is set. DomainMOD was using the key with key ID %s.'), $known)
                : _('Saved values are encrypted, but no MFA key is set.');
        }
        $message .= ' ' . ($after_restore
            ? _('Put that key back in config.inc.php (or DOMAINMOD_SECRET_KEY for Docker, then recreate the container) before anyone signs in, sets up a new authenticator, or saves a credential.')
            : _('Put that key back in config.inc.php (or DOMAINMOD_SECRET_KEY for Docker, then recreate the container).'));
        // A new key doesn't open the values only the missing key does, so it's warned against, unless a previous key is
        // set and opens every value that isn't damaged (no key opens a damaged one), and a count that fails keeps the
        // warning
        $warn = true;
        if ($previous) {
            try {
                $counts = CredentialCleanup::counts($pdo);
                $needs = CredentialCleanup::unreadableCount($counts['credentials']) + CredentialCleanup::unreadableCount($counts['mfa']);
                $damaged = $counts['credentials']['damaged'] + $counts['mfa']['damaged'];
                if ($needs > 0) {
                    // (the missing key may open them, but only the configured keys can be tried)
                    $message .= ' ' . sprintf(ngettext("A previous key is set, so values encrypted with it can still be read, but %s value can't be read with it.",
                        "A previous key is set, so values encrypted with it can still be read, but %s values can't be read with it.", $needs), number_format($needs));
                } else {
                    $message .= ' ' . ($damaged === 0
                        ? _('A previous key is set, and every encrypted value can still be read with it.')
                        : _("A previous key is set, and every encrypted value that isn't damaged can still be read with it."));
                    $warn = false;
                }
            } catch (\Throwable $e) {
                $message .= ' ' . _('A previous key is set, so values encrypted with it can still be read.');
            }
        }
        if ($warn) {
            $message .= ' ' . _("Don't make a new key, since it won't open the encrypted values. Credentials it can't read would have to be entered again, and users whose MFA secrets it can't read would need a recovery code or an administrator's reset.");
        }
        return $message . ' ' . _("No one else can reset the account with the username admin. If its MFA secret needs the missing key, only a recovery code or that key can let it back in.");
    }

    // Secrets in one database can come from more than one key, but only one key can be set
    protected static function severalKeysSentence()
    {
        return _("If they were encrypted with more than one key, only the current key and one previous key can be set, so users whose secrets neither opens need a recovery code or an administrator's reset.");
    }

    // No other administrator can reset the account with the username admin (see TwoFactor), so the key is its last way in
    protected static function adminSentence()
    {
        return _("No one else can reset the account with the username admin, so if it's one of them and has no recovery code, only the key that encrypted its secret can let it back in.");
    }

    /*
     * The restore's MFA notices (see RestoreRecovery::finish()), plain text: damaged secrets, then "Key missing" (no key,
     * well-formed encrypted secrets) or the secrets the key can't read. A database without users.two_factor_secret has
     * none, and any failure counts as "couldn't count", so it never turns a finished restore into a failed one. $pdo is
     * the restored database (DomainMOD's own connection when it's null).
     */
    public static function restoreNotices(?\PDO $pdo = null, $key = null)
    {
        $notices = array();
        try {
            $pdo = $pdo ?? Database::getInstance()->cnxx;
            $has_column = (int) $pdo->query("
                SELECT COUNT(*)
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'users'
                  AND COLUMN_NAME = 'two_factor_secret'")->fetchColumn() > 0;
            if ($has_column) {
                $key = $key ?? self::configured();
                $counts = self::counts($pdo, $key);
                $notices = self::restoreNoticesFor($counts, $key);
            }
        } catch (\Throwable $e) {
            error_log("DomainMOD: the restored MFA secrets couldn't be counted: " . $e->getMessage());
        }
        return array_merge($notices, self::credentialRestoreNotices($pdo));
    }

    /*
     * The restore's saved-credential notice: how many restored credentials can't be read with this installation's keys
     * (see CredentialCleanup::counts()), told apart from plain ones by SecretBox's prefix alone, whatever the restored
     * version says, and with each credential table and column checked before it's counted. Any failure is logged and
     * counts as "couldn't count", so it never turns a finished restore into a failed one.
     */
    public static function credentialRestoreNotices(?\PDO $pdo)
    {
        try {
            if ($pdo === null) return array();
            KeyState::forget();
            $counts = CredentialCleanup::counts($pdo)['credentials'];
            $unreadable = array_sum($counts['unverified']) + $counts['damaged'];
            if ($unreadable === 0) return array();
            return array(sprintf(ngettext("%s restored saved credential can't be read with this installation's MFA key.",
                    "%s restored saved credentials can't be read with this installation's MFA key.", $unreadable), number_format($unreadable))
                . ' ' . (SecretKey::isSet(SecretBox::previousKey())
                    ? _("A previous key is already set, so if you have the key that encrypted them, check on Administration -> MFA Key whether the previous key still opens any saved values before you replace it. Otherwise, enter them again on their edit pages. Administration -> MFA Key lists the key IDs they need, and the User Guide's Backup & Restore page says which keys to keep.")
                    : _("If you have the key that encrypted them, set it as \$previous_secret_key in config.inc.php (or DOMAINMOD_PREVIOUS_SECRET_KEY for Docker, then recreate the container), keeping the current key as it is, or enter them again on their edit pages. Administration -> MFA Key lists the key IDs they need, and the User Guide's Backup & Restore page says which keys to keep.")));
        } catch (\Throwable $e) {
            error_log("DomainMOD: the restored saved credentials couldn't be counted: " . $e->getMessage());
            return array();
        }
    }

    // restoreNotices()' lines for the counts with $key
    protected static function restoreNoticesFor(array $counts, $key)
    {
        $notices = array();
        if ($counts['damaged'] > 0) $notices[] = self::damagedLine($counts['damaged']);
        if (self::state($counts, $key) === 'missing') {
            $notices[] = self::missingMessage(true);
        } elseif ($counts['unreadable'] > 0) {
            $notices[] = sprintf(ngettext("%s user's MFA secret can't be read with this installation's MFA key.",
                "%s users' MFA secrets can't be read with this installation's MFA key.", $counts['unreadable']), number_format($counts['unreadable']))
                // Changing the key would lock out the users whose secrets open with this one, so it's only suggested
                // when none do
                . ' ' . ($counts['fine'] > 0
                    // With a previous key already set, which may still open other values, the advice is to check it first
                    ? (self::isSet(SecretBox::previousKey())
                        ? _("Other users' MFA secrets can be read with the configured keys, and a previous key is already set, so changing either key could lock those users out. The users whose secrets can't be read need a recovery code or an administrator's reset.")
                        : _("Other users' MFA secrets can be read with it, so keep it as the current key. If you have the key that encrypted these secrets, set it as \$previous_secret_key in config.inc.php (or DOMAINMOD_PREVIOUS_SECRET_KEY for Docker, then recreate the container). Otherwise, the users whose secrets can't be read need a recovery code or an administrator's reset."))
                    : (self::isSet(SecretBox::previousKey())
                        ? _("A previous key is already set, so check on Administration -> MFA Key whether it still opens any saved values before you replace it with the key that encrypted these secrets. Otherwise, those users need a recovery code or an administrator's reset.")
                        : _("If you have the MFA key that encrypted these secrets, set it as \$previous_secret_key in config.inc.php (or DOMAINMOD_PREVIOUS_SECRET_KEY for Docker, then recreate the container), keeping the current key as it is, before anyone signs in or sets up a new authenticator. Otherwise, those users need a recovery code or an administrator's reset."))
                        . ' ' . self::severalKeysSentence())
                . ' ' . self::adminSentence()
                . ' ' . _("Administration -> MFA Key shows the key's ID.");
        }
        return $notices;
    }

} //@formatter:on
