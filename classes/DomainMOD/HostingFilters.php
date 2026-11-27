<?php
/**
 * /classes/DomainMOD/HostingFilters.php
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
 * The Hosting Services list's filters with a fixed list of choices about the service itself: Auto-Renewal and Linked
 * Domains. Each one's values, labels, and SQL condition are here, so the list, its filter menus, its data endpoint, and
 * Export can't differ, as DomainFilters does for the Domains list.
 */
class HostingFilters
{
    // Each filter's values (request key => values). They're names rather than 0 and 1, so Off isn't taken for no filter.
    const FILTERS = array(
        'autorenew' => array('on', 'off'),
        'linked' => array('has', 'none'));

    // Where the Linked Domains condition reads its rows. raw.php looks for the table by this text.
    const LINKED_TABLE = 'FROM domain_hosting_services AS fdh';

    // Each filter's name
    public static function name($key)
    {
        return $key === 'autorenew' ? _('Auto-Renewal') : _('Linked Domains');
    }

    // A filter's choices, value => label, in the order its menu lists them
    public static function filterChoices($key)
    {
        if ($key === 'autorenew') return array('on' => _('On'), 'off' => _('Off'));
        return array('has' => _('Has Domains'), 'none' => _('None'));
    }

    /*
     * Whether the database has what a filter reads. Auto-Renewal reads the hosting tables, which the Hosting Services
     * list needs before it shows anything, so it's always available there. Linked Domains reads a domain's hosting
     * links, which the 4.28.0 update adds (see DomainHostingLinks::isAvailable()).
     */
    public static function isAvailable($key, $pdo = null)
    {
        if (!isset(self::FILTERS[$key])) return false;
        return $key !== 'linked' || DomainHostingLinks::isAvailable($pdo);
    }

    // A filter's value as the list uses it: one of its values, or '' (no filter) for anything else, or for a filter that
    // isn't available yet (so a bookmarked value is ignored)
    public static function normalize($key, $value)
    {
        if (!is_string($value) || !in_array($value, self::FILTERS[$key] ?? array(), true)) return '';
        if (!self::isAvailable($key)) return '';
        return $value;
    }

    /*
     * A filter's SQL condition, starting with " AND ", or '' for no filter, written on the hosting service table alone (as
     * hs). Auto-Renewal reads the service's switch as its edit page does (anything but 1 is off). Linked Domains counts any
     * domain linked to the service, whatever its status, as the service's Domains card lists them (a leftover link row
     * for a domain that's gone never counts).
     */
    public static function condition($key, $value)
    {
        if (self::normalize($key, $value) === '') return '';

        if ($key === 'autorenew') return " AND hs.autorenew " . ($value === 'on' ? "= '1'" : "<> '1'") . " ";

        return " AND " . ($value === 'none' ? 'NOT ' : '') . "EXISTS (SELECT 1 " . self::LINKED_TABLE
            . " JOIN domains AS fd ON fd.id = fdh.domain_id WHERE fdh.service_id = hs.id) ";
    }

} //@formatter:on
