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
 *   'suggest'  No key yet (no MFA secret is a well-formed encrypted value): a suggestion to set one, linking to
 *              Administration -> MFA Key, which can be hidden for good with "Don't show this again" (settings.mfa_key_suggestion,
 *              on from the 4.28.0 database update and for new installs)
 *   'missing'  Key missing (some MFA secret is a well-formed encrypted value): put the original key back. It ignores the
 *              flag and can't be hidden.
 * Only RefreshSuggestion's flag handling is reused (isAvailable(), clear(), and COLUMN): this suggestion has no task, so
 * it has its own eligibility and rendering. Neither notice ever shows a key.
 */
class MfaKeySuggestion extends RefreshSuggestion
{
    // The name the "Don't show this again" form gives admin/scheduler/suggestion.php (not a task)
    const TASK_SLUG = 'mfa-key';
    const COLUMN = 'mfa_key_suggestion';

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

        try {
            $version = (string) $pdo->query("
                SELECT db_version
                FROM settings")->fetchColumn();
            if (!TwoFactor::isAvailable($version)) return '';
            $counts = SecretKey::counts($pdo, '');
        } catch (\Throwable $e) {
            return '';
        }
        if (SecretKey::state($counts, '') === 'missing') return 'missing';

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
        return _("MFA secrets aren't encrypted, because no MFA key is set. %sAdministration -> MFA Key%s shows how to set one, so do it before anyone turns on MFA.");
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

    // The "No key yet" suggestion, with a link to the MFA Key page and a form that hides it for good
    public static function html(System $system, $csrf_field)
    {
        $message = sprintf(static::message(), '<a href="' . htmlspecialchars(static::clearedUrl(), ENT_QUOTES, 'UTF-8') . '">', '</a>')
            . '<form method="post" action="' . htmlspecialchars(WEB_ROOT . '/admin/scheduler/suggestion.php', ENT_QUOTES, 'UTF-8') . '" class="mt-1 mb-0">'
            . $csrf_field
            . '<input type="hidden" name="task" value="' . htmlspecialchars(static::TASK_SLUG, ENT_QUOTES, 'UTF-8') . '">'
            . '<button type="submit" class="btn btn-link p-0 align-baseline">' . htmlspecialchars(_("Don't show this again"), ENT_QUOTES, 'UTF-8') . '</button>'
            . '</form>';
        return $system->showMessageInfo($message);
    }

    // The "Key missing" warning, which offers no key and can't be hidden
    public static function missingHtml(System $system)
    {
        return $system->showMessageWarning(htmlspecialchars(SecretKey::missingMessage(), ENT_QUOTES, 'UTF-8'));
    }

} //@formatter:on
