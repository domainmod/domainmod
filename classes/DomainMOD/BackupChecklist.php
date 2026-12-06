<?php
/**
 * /classes/DomainMOD/BackupChecklist.php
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
 * The "Before You Back Up" checklist at the top of Administration -> Backup & Restore (Greg's choice, 2026-11-27): what
 * to have in hand before relying on a backup, each item worked out from the database on every load, in the Dashboard's
 * Getting Started checklist's card and circles (Dashboard::gettingStarted()). Each item is an array of its state, its
 * title (plain text), and its text (HTML):
 *   'done'     ticked in the success colour
 *   'warning'  something to do, with the warning colour's exclamation mark
 *   'note'     always shown, with an outlined information mark
 *   'unknown'  a check that failed (such as a query error), with an outlined question mark, so it never reads as done
 * The items: the MFA key, which protects MFA secrets and saved credentials (SecretKey's state and backup lines, and
 * once the database has the key's columns, CredentialCleanup's counts, which this item shows in place of the Back Up
 * card's own lines), recovery codes (users with MFA on whose codes aren't confirmed as saved, naming only the account with the
 * username admin, which no one else can reset), private storage, the calendar feeds while they're allowed (see
 * CalendarFeed), and the version a restore needs. The MFA items are left out on a database without MFA
 * (TwoFactor::isAvailable()).
 */
class BackupChecklist
{
    const STATES = array('done', 'warning', 'note', 'unknown');

    // The checklist's items for this database, with $key (the configured key when it's null)
    public static function items(\PDO $pdo, $key = null)
    {
        $key = $key ?? SecretKey::configured();
        $items = array();
        $version = '';

        try {
            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
            // A version that isn't one at all (such as a blank one after a partial import) throws, so the MFA items show
            // as couldn't be checked rather than being left out
            $has_mfa = TwoFactor::isAvailableStrict($version);
        } catch (\Throwable $e) {
            $version = '';
            $has_mfa = null;
        }

        if ($has_mfa !== false) {
            $counts = null;
            $key_counts = null;
            $status = null;
            $codes = null;
            if ($has_mfa) {
                try {
                    $counts = SecretKey::counts($pdo, $key);
                    // The saved credentials' counts too, once the database has the key's columns (see KeyState)
                    $key_counts = KeyState::isReady($pdo) ? CredentialCleanup::counts($pdo) : false;
                    // With no key, the full "Key missing" check, which counts encrypted saved credentials and a recorded
                    // key as well as MFA secrets (a schema that couldn't be read throws, so the item couldn't be checked)
                    $status = SecretKey::isSet($key) ? null : KeyState::status($pdo);
                } catch (\Throwable $e) {
                    $counts = null;
                    $status = null;
                }
                try {
                    $codes = self::recoveryCodeCounts($pdo);
                } catch (\Throwable $e) {
                    $codes = null;
                }
            }
            $items[] = self::mfaKeyItem($counts, $key, $key_counts, $status);
            $items[] = self::recoveryCodesItem($codes);
        }

        $items[] = self::storageItem($key, $counts ?? null, $status ?? null);
        // Calendar feeds, once the database has them and while an administrator allows them
        if ($version !== '' && preg_match('/^[0-9]+(\.[0-9]+)+$/D', $version) && version_compare($version, CalendarFeed::AVAILABLE_FROM, '>=')
            && CalendarFeed::isAllowed($pdo)) {
            $items[] = self::calendarFeedsItem();
        }
        // The database's version, which a backup records and a restore checks ('' when it couldn't be read)
        $items[] = self::versionItem($version);
        return $items;
    }

    /*
     * Active users with MFA on (a saved secret, as TwoFactor::isOn() has it), how many of them haven't confirmed saving
     * their recovery codes, how many have confirmed them but have none left unused (TwoFactor::remainingCodes()), and
     * whether the account with the username admin is one of either. Only counts, never names.
     */
    public static function recoveryCodeCounts(\PDO $pdo)
    {
        $none_left = "NOT EXISTS (
                       SELECT 1
                       FROM user_recovery_codes
                       WHERE user_id = users.id
                         AND used_time = :never)";
        $stmt = $pdo->prepare("
            SELECT COUNT(*) AS mfa_users,
                   COALESCE(SUM(CASE WHEN two_factor_codes_confirmed <> '1' THEN 1 ELSE 0 END), 0) AS unconfirmed,
                   COALESCE(SUM(CASE WHEN two_factor_codes_confirmed = '1' AND " . $none_left . " THEN 1 ELSE 0 END), 0) AS used_up,
                   COALESCE(MAX(CASE WHEN username = 'admin' AND (two_factor_codes_confirmed <> '1' OR " . str_replace(':never', ':never_admin', $none_left) . ") THEN 1 ELSE 0 END), 0) AS admin_unconfirmed
            FROM users
            WHERE active = '1'
              AND two_factor_secret <> ''");
        $stmt->bindValue('never', TwoFactor::NEVER, \PDO::PARAM_STR);
        $stmt->bindValue('never_admin', TwoFactor::NEVER, \PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) throw new \RuntimeException('The recovery codes could not be counted');

        return array('mfa_users' => (int) $row['mfa_users'], 'unconfirmed' => (int) $row['unconfirmed'],
            'used_up' => (int) $row['used_up'], 'admin_unconfirmed' => (int) $row['admin_unconfirmed'] === 1);
    }

    /*
     * The MFA key, which protects MFA secrets and saved credentials, from SecretKey::counts() ($counts, or null when they
     * couldn't be read) and CredentialCleanup::counts() ($key_counts, or false before the database has the key's columns):
     * done with a key set (its id and where to keep it, from SecretKey::backupLines(), then what backups hold of the
     * saved credentials, credentialLines()), a warning with a key set while some MFA secrets can't be read with it or
     * some values are still stored without encryption, a warning while no key is set but MFA secrets or saved credentials are stored as they are
     * (backupLines() again), the "put the original key back" warning while the key is missing, and a note that a key
     * protects them while there's nothing to protect yet (with credentialLines() in every state). $status is
     * KeyState::status() with no key set, or null when it wasn't checked: its 'missing' also covers encrypted saved
     * credentials and a recorded key while no MFA secret is encrypted, so the key counts as missing then too, and a new
     * key is never suggested in place of the one that opens them. Its 'pending' (a restore's key settings not put back
     * yet) is a warning in the Dashboard's words, like MfaKeySuggestion, which suggests no new key then either.
     */
    public static function mfaKeyItem($counts, $key = null, $key_counts = false, $status = null)
    {
        $key = $key ?? SecretKey::configured();
        $esc = function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
        $title = _('MFA key');
        if (!is_array($counts)) return self::unknown($title);

        $link = '<a href="' . $esc(WEB_ROOT . '/admin/mfa-key/') . '">';
        $plain_credentials = is_array($key_counts) ? (int) $key_counts['credentials']['plain'] : 0;
        $lines = array_merge(SecretKey::backupLines($counts, $key, $plain_credentials), self::credentialLines($key_counts, $key));
        $state = SecretKey::state($counts, $key);
        if ($state === 'set') {
            // Before the database has the key's columns, MFA secrets stored without encryption are only in $counts, so the
            // MFA Key page's line for them (the last of SecretKey::countLines()) is added here
            $raw_lines = !is_array($key_counts) && ($counts['raw'] ?? 0) > 0 ? array_map($esc, array_slice(SecretKey::countLines($counts, $key), -1)) : array();
            // Secrets the configured key can't read need another key (backupLines() says so), and secrets stored without
            // encryption are in backups as they are, so neither leaves the item done
            if (($counts['unreadable'] ?? 0) > 0 || $raw_lines) {
                return self::item('warning', $title, implode(' ', array_merge($lines, $raw_lines)) . ' '
                    . sprintf($esc(_('%sAdministration -> MFA Key%s has the details.')), $link, '</a>'));
            }
            if (!is_array($key_counts) || ($key_counts['credentials']['plain'] <= 0 && $key_counts['mfa']['plain'] <= 0)) {
                return self::item('done', $title, implode(' ', $lines));
            }
            // (Encrypt Saved Credentials, in Administration -> Cleanup, seals them now, and System Cleanup once a day)
            return self::item('warning', $title, implode(' ', $lines) . ' '
                . sprintf($esc(_('%sAdministration -> Cleanup%s can encrypt them now with Encrypt Saved Credentials.')),
                    '<a href="' . $esc(WEB_ROOT . '/admin/maintenance/') . '">', '</a>'));
        }
        if ($state === 'missing') {
            return self::item('warning', $title, $esc(SecretKey::statusText($counts, $key)) . ' ' . implode(' ', $lines)
                . ' ' . sprintf($esc(_('%sAdministration -> MFA Key%s has the details.')), $link, '</a>'));
        }
        // The key missing with no MFA secret encrypted (saved credentials, or a recorded key): the MFA Key page's status
        // words, with the saved credentials' lines but not backupLines(), whose no-key line would say nothing is encrypted
        if ($status === 'missing') {
            return self::item('warning', $title, implode(' ', array_merge(array($esc(_('Not set, but saved values are encrypted. Put the original key back.'))),
                self::credentialLines($key_counts, $key))) . ' ' . sprintf($esc(_('%sAdministration -> MFA Key%s has the details.')), $link, '</a>'));
        }
        // A restore's key settings still to be put back (see MfaKeySuggestion::keyStateHtml()): no new key is suggested,
        // and backupLines()' no-key line isn't used, since the settings being put back can say a key is in use
        if ($status === 'pending') {
            return self::item('warning', $title, implode(' ', array_merge(array(sprintf($esc(_("DomainMOD's encryption key settings, saved before a restore, haven't been put back yet, so credentials can't be saved. %sAdministration -> MFA Key%s says what to do.")),
                $link, '</a>')), self::credentialLines($key_counts, $key))));
        }
        if (SecretKey::backupLines($counts, $key, $plain_credentials)) return self::item('warning', $title, implode(' ', $lines));
        return self::item('note', $title, implode(' ', array_merge(array(sprintf($esc(_("An MFA key keeps MFA secrets and saved credentials encrypted, in your database and in your backups. %sAdministration -> MFA Key%s shows how to set one.")),
            $link, '</a>')), $lines)));
    }

    /*
     * What backups hold of the saved credentials (see CredentialCleanup), once the database has the key's columns
     * ($key_counts from CredentialCleanup::counts(), or false before then), as HTML lines: what backups from this
     * installation hold, the counts for the database as it is now (each backup's own counts are in its file, which the
     * restore reads, since the download can't show them on the page), that some values are stored without encryption
     * while a key is set (with no key, SecretKey::backupLines() already says so), and a note while a previous key is set
     */
    public static function credentialLines($key_counts, $key = null)
    {
        if (!is_array($key_counts)) return array();
        $key = $key ?? SecretKey::configured();
        $esc = function ($line) { return htmlspecialchars($line, ENT_QUOTES, 'UTF-8'); };
        $lines = array();
        $lines[] = $esc(_("Backups hold the saved credentials as they're stored, encrypted if a key was set, but never the key itself. Saved credentials are registrar and SSL provider account passwords, registrar API keys, API secrets, and account IDs, the Data Warehouse servers' API tokens and remote access keys, the SMTP password, and the single sign-on client secret. Each backup lists the key IDs its values need, so keep each key, labelled with its ID, for as long as you keep the backups that need it, but not in the same place."));
        foreach (CredentialCleanup::countLines($key_counts['credentials'], _('Saved credentials now')) as $line) $lines[] = $esc($line);
        if (SecretKey::isSet($key) && ($key_counts['credentials']['plain'] > 0 || $key_counts['mfa']['plain'] > 0)) {
            $lines[] = $esc(_("Some values are stored without encryption, so a backup taken now contains them unencrypted. Keep it private."));
        }
        if (SecretKey::isSet(SecretBox::previousKey())) {
            $lines[] = $esc(sprintf(_('A previous key (key ID %s) is set. Backups taken before the key was changed still need it, and so do backups taken since, until Encrypt Saved Credentials has sealed everything with the current key.'),
                SecretKey::idOf(SecretBox::previousKey())));
        }
        return $lines;
    }

    /*
     * Recovery codes, from recoveryCodeCounts() ($codes, or null when they couldn't be read): done when every user with
     * MFA has confirmed saving their codes and still has one to use, a warning with how many haven't confirmed them and
     * how many have none left (naming the account with the username admin when it's one of them), and a note while no
     * one has MFA
     */
    public static function recoveryCodesItem($codes)
    {
        $esc = function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
        $title = _('Recovery codes');
        if (!is_array($codes)) return self::unknown($title);

        $why = _('Recovery codes let a user sign in if their authenticator app or the MFA key is lost, such as after a restore.');
        if ($codes['mfa_users'] === 0) return self::item('note', $title, $esc(_('No one has MFA on yet, so there are no recovery codes to save.')));
        $used_up = (int) ($codes['used_up'] ?? 0);
        if ($codes['unconfirmed'] === 0 && $used_up === 0) {
            return self::item('done', $title, $esc(_('Every user with MFA has confirmed saving their recovery codes.') . ' ' . $why));
        }

        $sentences = array();
        if ($codes['unconfirmed'] > 0) {
            $sentences[] = sprintf(ngettext("%s user with MFA hasn't confirmed saving their recovery codes.",
                "%s users with MFA haven't confirmed saving their recovery codes.", $codes['unconfirmed']), number_format($codes['unconfirmed']));
        }
        if ($used_up > 0) {
            $sentences[] = sprintf(ngettext('%s user with MFA has no recovery codes left.',
                '%s users with MFA have no recovery codes left.', $used_up), number_format($used_up));
        }
        $text = implode(' ', $sentences);
        if ($codes['admin_unconfirmed']) {
            $text .= ' ' . ($codes['unconfirmed'] + $used_up === 1
                ? _("It's the account with the username admin, and no one else can reset its MFA.")
                : _("One of them is the account with the username admin, and no one else can reset its MFA."));
        }
        return self::item('warning', $title, $esc($text . ' ' . $why) . ' '
            . sprintf($esc(_('Each user can get new codes in %sSettings -> Security%s.')), '<a href="' . $esc(WEB_ROOT . '/settings/security/') . '">', '</a>'));
    }

    /*
     * Private storage, always a note: backups hold all the data, and with no key yet, the saved credentials and MFA
     * secrets unencrypted too (not while the key is missing, with $counts from SecretKey::counts() and $status from
     * KeyState::status(), when values are encrypted, or a restore's key settings are still to be put back, and the MFA
     * key item says so)
     */
    public static function storageItem($key = null, $counts = null, $status = null)
    {
        $key = $key ?? SecretKey::configured();
        $text = _('Backups hold all of your data, so keep them somewhere private.');
        if (SecretKey::state(is_array($counts) ? $counts : array(), $key) === 'none' && !in_array($status, array('missing', 'pending'), true)) {
            $text .= ' ' . _("Since no MFA key is set, they also hold saved credentials, such as registrar API keys, and MFA secrets, unencrypted.");
        }
        return self::item('note', _('Private storage'), htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    }

    // Calendar feeds, a note while they're allowed: backups hold none, and a restore turns every feed off
    public static function calendarFeedsItem()
    {
        return self::item('note', _('Calendar feeds'), htmlspecialchars(_("Calendar feeds aren't in backups. A restore turns every feed off. Each user has to turn their feed on again to get a new address."), ENT_QUOTES, 'UTF-8'));
    }

    /*
     * The version, always a note: a backup is restored to an installation on the same version that made it, as the User
     * Guide says, with this installation's version unless it's '' (the database's couldn't be read)
     */
    public static function versionItem($version)
    {
        $esc = function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
        if ((string) $version === '') {
            return self::item('note', _('Version'), sprintf($esc(_('Restore a backup only to an installation on the same version of %s that made it.')),
                $esc(SOFTWARE_TITLE)));
        }
        return self::item('note', _('Version'), sprintf($esc(_('Restore a backup only to an installation on the same version of %1$s that made it. This installation is on version %2$s.')),
            $esc(SOFTWARE_TITLE), (new Layout())->ltr($version)));
    }

    protected static function item($state, $title, $text)
    {
        return array('state' => $state, 'title' => $title, 'text' => $text);
    }

    // A check that failed is never shown as done
    protected static function unknown($title)
    {
        return self::item('unknown', $title, htmlspecialchars(_("This couldn't be checked. Reload the page to try again."), ENT_QUOTES, 'UTF-8'));
    }

    /*
     * The checklist as HTML: the Getting Started card and list (see Dashboard::gettingStarted()), each item's circle
     * showing its state, which screen readers hear in words before its title. Nothing to hide or tick off by hand, since
     * every item comes from the database.
     */
    public static function html(array $items)
    {
        if (!$items) return '';
        $esc = function ($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
        $icons = array('done' => 'bi-check-lg', 'warning' => 'bi-exclamation-lg', 'note' => 'bi-info-lg', 'unknown' => 'bi-question-lg');
        $spoken = array('done' => _('Done: %s'), 'warning' => _('To do: %s'), 'note' => _('Note: %s'), 'unknown' => _("Couldn't check: %s"));

        ob_start(); ?>

        <div class="card card-outline card-danger domainmod-getting-started domainmod-backup-checklist mb-3">
            <div class="card-body">
                <h2 class="h5"><?php echo $esc(_('Before You Back Up')); ?></h2>
                <ul class="domainmod-getting-started-steps mb-0"><?php
                foreach ($items as $item) {
                    $state = in_array($item['state'], self::STATES, true) ? $item['state'] : 'unknown'; ?>
                    <li class="domainmod-getting-started-step is-<?php echo $state; ?>">
                        <span class="domainmod-step-number" aria-hidden="true"><i class="bi <?php echo $icons[$state]; ?>"></i></span>
                        <div class="domainmod-getting-started-text">
                            <span class="visually-hidden"><?php echo $esc(sprintf($spoken[$state], $item['title'])); ?></span>
                            <span class="domainmod-getting-started-title" aria-hidden="true"><?php echo $esc($item['title']); ?></span>
                            <span class="domainmod-getting-started-explanation"><?php echo $item['text']; ?></span>
                        </div>
                    </li><?php
                } ?>
                </ul>
            </div>
        </div><?php

        return ob_get_clean();
    }

} //@formatter:on
