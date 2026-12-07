<?php
/**
 * /classes/DomainMOD/NotifyFields.php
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
 * Which Change History rows can become change alerts (see Notify), and the choices a channel makes about them. The
 * write-time marking (ChangeHistoryOperation), the fan-out, and the claim's send-time checks all ask alertable(), so
 * they always agree.
 */
class NotifyFields
{
    // The fields that can alert, by item type
    const ALERTABLE = array(
        'domain' => array('expiry_date', 'dns_servers', 'privacy', 'autorenew', 'redirect_state'),
        'ssl' => array('expiry_date', 'active', 'issuer'));

    // The item types whose changes can alert, in the order the pages show them
    const CHANGE_TYPES = array('domain', 'ssl');

    // Each source group a channel ticks, with the Change History sources it covers
    const SOURCE_GROUPS = array(
        'refresh' => array('refresh'),
        'scheduled_refresh' => array('scheduled_refresh'),
        'redirect_check' => array('redirect_check'),
        'people' => array('user', 'bulk'),
        'imports' => array('csv_import', 'queue', 'ssl_queue', 'watch_list'));

    // The groups a new channel has ticked
    const DEFAULT_SOURCES = array('refresh', 'scheduled_refresh', 'redirect_check');

    /*
     * Whether a change can ever alert: an update row of a field in ALERTABLE, and for redirect_state, only a change into
     * problem from any other state, or from problem back to ok (the recovery). Create and delete rows never alert.
     */
    public static function alertable($item_type, $field, $old, $new, $change_type = 'update')
    {
        if ((string) $change_type !== 'update') return false;
        if (!in_array((string) $field, self::ALERTABLE[(string) $item_type] ?? array(), true)) return false;
        if ((string) $field === 'redirect_state') {
            $old = (string) $old;
            $new = (string) $new;
            return ($new === 'problem' && $old !== 'problem') || ($old === 'problem' && $new === 'ok');
        }
        return true;
    }

    // Every field code a channel can tick, as '<item type>:<field>'
    public static function allFieldCodes()
    {
        $codes = array();
        foreach (self::ALERTABLE as $type => $fields) {
            foreach ($fields as $field) $codes[] = $type . ':' . $field;
        }
        return $codes;
    }

    // The source group a Change History source belongs to, or '' for a source that never alerts
    public static function groupFor($source)
    {
        foreach (self::SOURCE_GROUPS as $group => $sources) {
            if (in_array((string) $source, $sources, true)) return $group;
        }
        return '';
    }

    // A comma list (as a channel stores it) as an array of its known values
    public static function listOf($stored, array $known)
    {
        $values = array();
        foreach (explode(',', (string) $stored) as $value) {
            $value = trim($value);
            if ($value !== '' && in_array($value, $known, true) && !in_array($value, $values, true)) $values[] = $value;
        }
        return $values;
    }

    // A field's label on the pages and in summaries
    public static function fieldLabel($item_type, $field)
    {
        $labels = array(
            'domain:expiry_date' => _('Expiry Date'),
            'domain:dns_servers' => _('DNS Servers'),
            // TRANSLATORS: A field whose changes can send an alert.
            'domain:privacy' => _('Privacy'),
            'domain:autorenew' => _('Auto Renew'),
            'domain:redirect_state' => _('Redirect Status'),
            'ssl:expiry_date' => _('Expiry Date'),
            // TRANSLATORS: An SSL certificate's status, a field whose changes can send an alert.
            'ssl:active' => _('Status'),
            // TRANSLATORS: An SSL certificate's issuer, a field whose changes can send an alert.
            'ssl:issuer' => _('Issuer'));
        return $labels[$item_type . ':' . $field] ?? $field;
    }

    // A source group's label on the pages
    public static function sourceLabel($group)
    {
        $labels = array(
            // TRANSLATORS: A source of changes a notification channel can alert on: the Refresh Domains task, not a command.
            'refresh' => _('Refresh'),
            'scheduled_refresh' => _('Scheduled Refresh'),
            'redirect_check' => _('Redirect Check'),
            'people' => _('Edits by People'),
            // TRANSLATORS: A source of changes a notification channel can alert on: imports such as the Import Queue and CSV imports.
            'imports' => _('Imports'));
        return $labels[$group] ?? $group;
    }

} //@formatter:on
