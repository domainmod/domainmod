<?php
/**
 * /classes/DomainMOD/DynadotSecretSuggestion.php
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
 * The Dashboard's suggestion to add the API Secret to Dynadot registrar accounts. Dynadot plans to retire its legacy
 * api3, likely in mid to late 2027 (Dynadot support, 2026-11-25), and a Dynadot account with an API Key but no API
 * Secret still uses it (see Dynadot). Administrators see the suggestion in the Dashboard's Suggestions card while any
 * such account exists, until they press its Hide button, which clears settings.dynadot_secret_suggestion for good.
 * Unlike RefreshSuggestion, whose flag handling it reuses, there's no task and no flag to set on upgrade: the column
 * starts at 1 on every install, and whether to show it is worked out from the accounts each time. The registrar
 * account's add and edit pages have their own notice (addNotice() and editNotice()), whether or not the suggestion was
 * hidden.
 */
class DynadotSecretSuggestion extends RefreshSuggestion
{
    const TASK_SLUG = 'dynadot-secret'; // not a task: the name admin/scheduler/suggestion.php knows the form by
    const COLUMN = 'dynadot_secret_suggestion';
    const LINK = '/assets/registrar-accounts.php';
    const API_NAME = 'Dynadot'; // api_registrars.name
    const ICON = 'bi-plug';
    const COLOUR = 'warning'; // an account that will stop working once Dynadot retires api3

    // Whether an account still uses api3: a Dynadot account with an API Key and no API Secret, as Dynadot::getDomainList()
    // and getFullInfo() decide it
    public static function usesLegacyApi($api_registrar_name, $api_key, $api_secret)
    {
        return (string) $api_registrar_name === self::API_NAME && trim((string) $api_key) !== ''
            && trim((string) $api_secret) === '';
    }

    /*
     * How many registrar accounts still use api3, or 0 when they can't be read. Each Dynadot account's key and secret
     * go through usesLegacyApi(), so the count follows the same test as the import, which SQL's TRIM() (spaces only)
     * wouldn't. Both are opened first (see SecretBox), since a sealed whitespace-only secret isn't empty to SQL, and an
     * unreadable one never counts as missing, since Dynadot never falls back to its legacy API because of one.
     */
    public static function legacyAccounts(\PDO $pdo)
    {
        try {
            $stmt = $pdo->prepare("
                SELECT ra.id, ra.api_key, ra.api_secret
                FROM registrar_accounts AS ra
                JOIN registrars AS r ON ra.registrar_id = r.id
                JOIN api_registrars AS ar ON r.api_registrar_id = ar.id
                WHERE ar.name = :api_name");
            $stmt->bindValue('api_name', self::API_NAME, \PDO::PARAM_STR);
            $stmt->execute();
            $count = 0;
            foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) {
                $key = SecretBox::open((string) $row[1], SecretBox::context('registrar_accounts', 'api_key', (int) $row[0]));
                $secret = SecretBox::open((string) $row[2], SecretBox::context('registrar_accounts', 'api_secret', (int) $row[0]));
                if ($key->isUnreadable() || $secret->isUnreadable()) continue;
                if (static::usesLegacyApi(self::API_NAME, $key->value, $secret->value)) $count++;
            }
        } catch (\Throwable $e) {
            return 0;
        }
        return $count;
    }

    // The ids of the registrars that use Dynadot's API, for the add page's Registrar menu, or none when they can't be read
    public static function registrarIds(\PDO $pdo)
    {
        try {
            $stmt = $pdo->prepare("
                SELECT r.id
                FROM registrars AS r
                JOIN api_registrars AS ar ON r.api_registrar_id = ar.id
                WHERE ar.name = :api_name");
            $stmt->bindValue('api_name', self::API_NAME, \PDO::PARAM_STR);
            $stmt->execute();
            $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        } catch (\Throwable $e) {
            return array();
        }
        return $ids;
    }

    /*
     * Whether to show the suggestion: to administrators who aren't read-only, never on the demo, once the database has
     * the column, while it hasn't been hidden and at least one account still uses api3
     */
    public static function shows(\PDO $pdo, $is_admin, $read_only, $demo)
    {
        return static::shownCount($pdo, $is_admin, $read_only, $demo) > 0;
    }

    // How many accounts the suggestion names, or 0 when it isn't shown (see shows())
    public static function shownCount(\PDO $pdo, $is_admin, $read_only, $demo)
    {
        if ($demo || (int) $is_admin !== 1 || (string) $read_only === '1') return 0;
        if (!static::isAvailable($pdo)) return 0;

        try {
            $flag = (int) $pdo->query("
                SELECT `" . static::COLUMN . "`
                FROM settings")->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
        return $flag === 1 ? static::legacyAccounts($pdo) : 0;
    }

    // Nothing to set on upgrade: the column's default shows the suggestion wherever an account needs it
    public static function flagOnUpgrade(\PDO $pdo)
    {
    }

    // There's no task to turn on
    public static function clearIfOn(\PDO $pdo)
    {
        return false;
    }

    // The suggestion's text for $count accounts, with %2$s and %3$s around the Registrar Accounts link
    protected static function countedMessage($count)
    {
        return ngettext("Dynadot plans to retire its legacy API (api3), likely in mid to late 2027, and %1\$s Dynadot registrar account still uses it because it has no API Secret. To move it to Dynadot's current API, open Tools -> API in your Dynadot account and enter the Secret Key as the account's API Secret in %2\$sRegistrar Accounts%3\$s. Until then, its domains keep importing and refreshing as they do now.",
            "Dynadot plans to retire its legacy API (api3), likely in mid to late 2027, and %1\$s Dynadot registrar accounts still use it because they have no API Secret. To move them to Dynadot's current API, open Tools -> API in each Dynadot account and enter its Secret Key as the account's API Secret in %2\$sRegistrar Accounts%3\$s. Until then, their domains keep importing and refreshing as they do now.",
            $count);
    }

    public static function clearedMessage()
    {
        return _("The suggestion won't be shown again. You can add the API Secret to your Dynadot accounts in %sRegistrar Accounts%s at any time.");
    }

    // The suggestion's one line in the Suggestions card, for $count accounts (see shownCount())
    public static function summary($count = 1)
    {
        return sprintf(ngettext('Add the API Secret to %s Dynadot account', 'Add the API Secret to %s Dynadot accounts', $count), number_format($count));
    }

    // Its full text for $count accounts, with a link to Registrar Accounts
    public static function details($count = 1)
    {
        return sprintf(htmlspecialchars(static::countedMessage($count), ENT_QUOTES, 'UTF-8'), number_format($count),
            '<a href="' . htmlspecialchars(static::clearedUrl(), ENT_QUOTES, 'UTF-8') . '">', '</a>');
    }

    // Its row in the Suggestions card for $count accounts (see RefreshSuggestion::row())
    public static function row($count = 1)
    {
        return array('task' => static::TASK_SLUG, 'icon' => static::ICON, 'colour' => static::COLOUR,
            'summary' => static::summary($count), 'url' => static::clearedUrl(), 'details' => static::details($count));
    }

    // The Add Registrar Account page's notice, for a registrar that uses Dynadot's API
    public static function addNotice()
    {
        return _("Dynadot plans to retire its legacy API (api3), likely in mid to late 2027. Enter both values from Tools -> API in your Dynadot account: the Production Key as the API Key and the Secret Key as the API Secret. Without the API Secret, the account uses the legacy API, which stops working once Dynadot retires it.");
    }

    // The Edit Registrar Account page's notice, for an account that still uses api3 (see usesLegacyApi())
    public static function editNotice()
    {
        return _("Dynadot plans to retire its legacy API (api3), likely in mid to late 2027, and this account still uses it because it has no API Secret. Open Tools -> API in your Dynadot account and enter the Secret Key as the API Secret below. The API Key stays the same, and until you add the API Secret, the account's domains keep importing and refreshing as they do now.");
    }

} //@formatter:on
