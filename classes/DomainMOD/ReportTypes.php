<?php
/**
 * /classes/DomainMOD/ReportTypes.php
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
 * The reports that come in one per type (domains, hosting services, and SSL certificates), each group reached from one
 * tile on the Reporting page with a switch at the top of each report: the Upcoming Renewals, Registrar and Provider
 * Fees, and At-Risk Renewals groups. It lists each group's pages in the usual order, builds the switch's links with the
 * values that carry over from one type to another, and remembers the type the user last opened in each group, in the
 * session. It needs no database: callers pass Hosting::isAvailable() in.
 */
class ReportTypes
{
    // Each group's pages, in the usual order, as paths under WEB_ROOT
    const GROUPS = array(
        'renewals' => array(
            'domains' => '/reporting/domains/upcoming-renewals.php',
            'hosting' => '/reporting/hosting/upcoming-renewals.php',
            'ssl' => '/reporting/ssl/upcoming-renewals.php'),
        'fees' => array(
            'domains' => '/reporting/domains/registrar-fees.php',
            'hosting' => '/reporting/hosting/provider-fees.php',
            'ssl' => '/reporting/ssl/provider-fees.php'),
        'atrisk' => array(
            'domains' => '/reporting/domains/at-risk.php',
            'hosting' => '/reporting/hosting/at-risk.php',
            'ssl' => '/reporting/ssl/at-risk.php'));

    // The value each group carries from one type to another: the renewal window and the fees scope always carry
    const CARRIED = array('renewals' => 'days', 'fees' => 'all', 'atrisk' => 'show');

    // The At-Risk groups each type has that another type can open too (the rest open the other type's All)
    const SHARED_SHOW = array(
        'domains' => array('overdue', 'nofee'),
        'hosting' => array('overdue', 'nofee', 'expiring'),
        'ssl' => array('overdue', 'nofee', 'expiring'));

    // Where the remembered types are kept in the session
    const SESSION_KEY = 's_report_types';

    // A group's types (domains, hosting, and ssl), leaving out Hosting until the hosting tables exist
    public static function types($group, $hosting_available)
    {
        if (!isset(self::GROUPS[$group])) return array();
        $types = array_keys(self::GROUPS[$group]);
        if (!$hosting_available) $types = array_values(array_diff($types, array('hosting')));
        return $types;
    }

    // A type's name on the switch and the tiles, as the Renewal Calendar's Show buttons name them
    public static function label($type)
    {
        switch ($type) {
            case 'domains': return _('Domains');
            case 'hosting': return _('Hosting Services');
            case 'ssl': return _('SSL Certificates');
        }
        return '';
    }

    /*
     * The address of $type's page in $group, relative to WEB_ROOT, opened from $from_type's page with that page's own
     * values in $query (already checked by the page: days as 30, 60, or 90, all as 0 or 1, and show). Only the group's
     * carried value goes across. The page's own type keeps every value as it is, so its selected button opens the page
     * as it is. For another type, show goes across only when both types have that group, and otherwise it opens All.
     */
    public static function url($group, $from_type, $type, array $query)
    {
        if (!isset(self::GROUPS[$group][$type])) return '';
        $key = self::CARRIED[$group];
        $carried = array();
        if ($from_type === $type) {
            $carried = $query;
        } elseif (isset($query[$key]) && is_scalar($query[$key])) {
            $value = (string) $query[$key];
            if ($group !== 'atrisk') {
                $carried[$key] = $value;
            } elseif (in_array($value, self::SHARED_SHOW[$from_type] ?? array(), true)
                && in_array($value, self::SHARED_SHOW[$type], true)) {
                $carried[$key] = $value;
            }
        }
        return self::GROUPS[$group][$type] . ($carried ? '?' . http_build_query($carried, '', '&') : '');
    }

    // Records $type as the last one the user opened in $group (a page calls it only when it's drawn, not exported)
    public static function remember($group, $type)
    {
        if (!isset(self::GROUPS[$group][$type])) return;
        if (!isset($_SESSION[self::SESSION_KEY]) || !is_array($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = array();
        }
        $_SESSION[self::SESSION_KEY][$group] = $type;
    }

    // The type the user last opened in $group, or Domains when there's none, it's unknown, or it isn't available
    public static function remembered($group, $hosting_available)
    {
        $saved = $_SESSION[self::SESSION_KEY] ?? null;
        $type = is_array($saved) ? ($saved[$group] ?? null) : null;
        return is_string($type) && in_array($type, self::types($group, $hosting_available), true) ? $type : 'domains';
    }

} //@formatter:on
