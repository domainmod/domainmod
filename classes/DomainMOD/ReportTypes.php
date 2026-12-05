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
 * The reports that come in one per type (domains, hosting services, and SSL certificates), with a switch at the top of
 * each report: the Upcoming Renewals, Registrar and Provider Fees, and At-Risk Renewals groups, each with a menu card
 * on the Reporting page that lists its types, and the cost reports, reached from its Total Costs card. The Upcoming
 * Renewals switch and card start with the All Renewals report, and the cost reports' with All Costs. It lists each
 * group's pages in the usual order, builds the switch's links with the values that carry over from one type to another,
 * and builds the menu cards' links. It needs no database: callers pass Hosting::isAvailable() in.
 */
class ReportTypes
{
    // Each group's pages, in the usual order, as paths under WEB_ROOT
    const GROUPS = array(
        'renewals' => array(
            'all' => '/reporting/upcoming-renewals.php',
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
            'ssl' => '/reporting/ssl/at-risk.php'),
        'costs' => array(
            'all' => '/reporting/costs.php',
            'domains' => '/reporting/domains/costs.php',
            'hosting' => '/reporting/hosting/costs.php',
            'ssl' => '/reporting/ssl/costs.php'));

    // The value each group carries from one type to another: the renewal window and the fees scope always carry
    const CARRIED = array('renewals' => 'days', 'fees' => 'all', 'atrisk' => 'show', 'costs' => 'group');

    // The At-Risk groups each type has that another type can open too (the rest open the other type's All)
    const SHARED_SHOW = array(
        'domains' => array('overdue', 'soon', 'nofee'),
        'hosting' => array('overdue', 'soon', 'nofee', 'expiring'),
        'ssl' => array('overdue', 'soon', 'nofee', 'expiring'));

    // The cost groupings that mean the same thing in every type, the ones All Costs has (the rest open Category)
    const SHARED_GROUPS = array('category', 'ip-address', 'month', 'owner');

    // Each type's icon on the Reporting page's menu cards (layers for All, and the outline versions of the sidebar's
    // icons)
    const ICONS = array('all' => 'bi-layers', 'domains' => 'bi-globe2', 'hosting' => 'bi-hdd-rack', 'ssl' => 'bi-lock');

    // A group's types (domains, hosting, and ssl, with all first for the upcoming renewals and the cost reports), leaving
    // out Hosting until the hosting tables exist
    public static function types($group, $hosting_available)
    {
        if (!isset(self::GROUPS[$group])) return array();
        $types = array_keys(self::GROUPS[$group]);
        if (!$hosting_available) $types = array_values(array_diff($types, array('hosting')));
        return $types;
    }

    // A type's name on the switch and the Reporting page's menu cards, as the Renewal Calendar's Show buttons name them
    public static function label($type)
    {
        switch ($type) {
            case 'all': return _('All');
            case 'domains': return _('Domains');
            case 'hosting': return _('Hosting Services');
            case 'ssl': return _('SSL Certificates');
        }
        return '';
    }

    /*
     * The address of $type's page in $group, relative to WEB_ROOT, opened from $from_type's page with that page's own
     * values in $query (already checked by the page: days as 30, 60, or 90, all as 0 or 1, show, and a cost report's
     * group and daterange). Only the group's carried value goes across. The page's own type keeps every value as it is,
     * so its selected button opens the page as it is. For another type, show goes across only when both types have that
     * group, and otherwise it opens All. A cost grouping goes across only when every type has it, and otherwise it
     * opens Category (written out, since the sections' own default is Registrar or Provider), and the cost reports'
     * date range goes across only to a page that uses dates for the grouping it opens: any grouping on a section's
     * page, and only Month on All Costs. That page still checks the range itself.
     */
    public static function url($group, $from_type, $type, array $query)
    {
        if (!isset(self::GROUPS[$group][$type])) return '';
        $key = self::CARRIED[$group];
        $carried = array();
        if ($from_type === $type) {
            $carried = $query;
        } elseif ($group === 'costs') {
            $value = isset($query[$key]) && is_scalar($query[$key]) ? (string) $query[$key] : '';
            $carried[$key] = in_array($value, self::SHARED_GROUPS, true) ? $value : 'category';
            $range = isset($query['daterange']) && is_scalar($query['daterange']) ? (string) $query['daterange'] : '';
            if ($range !== '' && ($type !== 'all' || $carried[$key] === 'month')) $carried['daterange'] = $range;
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

    // The title of $type's report in $group, as its own page shows it (the cost reports' titles name their grouping
    // too, so theirs leave it out), which screen readers hear on the Reporting page's menu cards after the short type
    // name
    public static function title($group, $type)
    {
        switch ($group . ':' . $type) {
            case 'renewals:all': return _('All Renewals Report');
            case 'renewals:domains': return _('Domain Renewals Report');
            case 'renewals:hosting': return _('Hosting Renewals Report');
            case 'renewals:ssl': return _('SSL Renewals Report');
            case 'fees:domains': return _('Domain Fees');
            case 'fees:hosting': return _('Hosting Fees');
            case 'fees:ssl': return _('SSL Fees');
            case 'atrisk:domains': return _('At-Risk Domains Report');
            case 'atrisk:hosting': return _('At-Risk Hosting Services Report');
            case 'atrisk:ssl': return _('At-Risk SSL Certificates Report');
            case 'costs:all': return _('All Costs');
            case 'costs:domains': return _('Domain Costs');
            case 'costs:hosting': return _('Hosting Costs');
            case 'costs:ssl': return _('SSL Costs');
        }
        return '';
    }

    /*
     * The links for $group's menu card on the Reporting page (Greg's choice, 2026-11-26), in Layout::landingLinks()'s
     * form: one per type, in the usual order and leaving out Hosting until the hosting tables exist, each opening its
     * type's page with $query and showing the type's name, with its report's title for screen readers, and its icon
     */
    public static function menu($group, $hosting_available, array $query = array())
    {
        $links = array();
        foreach (self::types($group, $hosting_available) as $type) {
            if (!isset(self::ICONS[$type])) continue;
            $links[] = array(self::url($group, $type, $type, $query), self::label($type), self::title($group, $type),
                self::ICONS[$type]);
        }
        return $links;
    }

    // The Renewal Calendar's menu card on the Reporting page: All, then each type (the Upcoming Renewals group's types,
    // which start with All), each opening the calendar showing it
    public static function calendarMenu($hosting_available)
    {
        $links = array();
        foreach (self::types('renewals', $hosting_available) as $type) {
            $links[] = array('/reporting/renewal-calendar.php?show=' . $type, self::label($type),
                sprintf(_('Renewal Calendar: %s'), self::label($type)), self::ICONS[$type]);
        }
        return $links;
    }

} //@formatter:on
