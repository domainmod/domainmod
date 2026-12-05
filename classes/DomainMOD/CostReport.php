<?php
/**
 * /classes/DomainMOD/CostReport.php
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
 * The Domain Costs, SSL Costs, and Hosting Costs reports (reporting/domains/costs.php, reporting/ssl/costs.php, and
 * reporting/hosting/costs.php): what each Group By choice shows, and the queries behind it. Each grouping keeps the tables and order of the report it replaced (such as
 * Domain Cost by Registrar), but groups by id rather than by name, so two records with the same name (such as two
 * owners called Greg) get a row each, each linking to its own record.
 *
 * The SQL is built only from the fixed grouping data below, never from the request: the request's group only picks a
 * grouping, and the user and the dates are bound.
 *
 * Hosting's costs are yearly figures (each service's cost per term scaled to 12 months, see Hosting::yearlyCost()).
 * A group's services can have different billing terms, so the report never adds up costs per term. A service with a
 * billing term outside the allowed list is left out, as a service with no fee or no conversion rate is. Its Month
 * grouping shows projected renewals instead (see HostingReport::monthTotals()), worked out once per request in PHP
 * rather than by a grouped query.
 */
class CostReport
{
    /*
     * Each section's assets: their table and alias, their fee table, the statuses left out (Expired and Sold domains,
     * Expired SSL certificates, and Cancelled hosting services), the list their counts link to, and the grouping the
     * report opens at
     */
    const SECTIONS = array(
        'domains' => array('table' => 'domains', 'alias' => 'd', 'fees' => 'fees', 'inactive' => "'0', '10'",
            'list' => '../../domains/index.php', 'default' => 'registrar'),
        'ssl' => array('table' => 'ssl_certs', 'alias' => 'sslc', 'fees' => 'ssl_fees', 'inactive' => "'0'",
            'list' => '../../ssl/index.php', 'default' => 'provider'),
        'hosting' => array('table' => 'hosting_services', 'alias' => 'hs', 'fees' => 'hosting_fees', 'inactive' => "'0'",
            'list' => '../../hosting/index.php', 'default' => 'provider'),
    );

    // Hosting's Month grouping's projection, worked out once per range and read by rows(), totals(), and subtotals()
    protected $projections = array();

    protected $pdo;
    protected $user_id;

    // $pdo is the database connection (Database::getInstance()->cnxx), and $user_id the user whose conversion rates
    // turn every cost into their default currency
    public function __construct($pdo, $user_id)
    {
        $this->pdo = $pdo;
        $this->user_id = (int) $user_id;
    }

    /*
     * The section's groupings, keyed and ordered as the Group By menu lists them (the Reporting page's order). Each
     * one has:
     *   key, label    the URL value (the old report's file name) and the menu's text
     *   title, name   the old report's page title (the h1 and the export's first row) and its short name (the chart's
     *                 and the summary's title)
     *   export        the export's file name, with the _all form for every date
     *   select, from, where, group_by, order_by
     *                 the grouped query's own columns, extra tables, their join conditions, grouping, and order
     *   left_join     (optional) a table joined with LEFT JOIN instead, as its table, alias, and ON condition, so assets
     *                 without a match are kept, as one row whose columns from that table are NULL
     *   columns       the table's columns, in order from column 0. Each has its heading, its export heading
     *                 ('csv', when it differs), and its 'value': 'field' (the row's 'field', with 'tld' for a TLD),
     *                 'cost', 'count', or 'per' (the row's cost, number, and cost per asset), 'group_cost',
     *                 'group_count', or 'group_per' (the same for the row's registrar or provider), 'share' or
     *                 'group_share' (the row's or its group's share of the report, see withShares()), 'account' (owner and
     *                 username), or 'year', 'month', 'month_cost', and 'year_cost' (Month). 'link' is a count's link to
     *                 the list, as its parameter and the row's id field. 'group_only' cells show only on a group's
     *                 first row in the table (every row in the export). With a left_join, a field's 'null_label' is
     *                 its text and a count's 'null_link' its link's value on the NULL row (see fieldText() and
     *                 linkValue()).
     *   chart         'doughnut' or 'bar', and its labels: 'field' (a row's field), 'tld', 'ip' (name and IP address),
     *                 'month', or the chart query's field (Registrar and Provider, which have their own chart query),
     *                 with 'null_label' for a NULL field, as for the columns (for 'ip', the label of the row with no
     *                 IP address)
     *   subtotal      'year' (Month), or the registrar's or provider's id column and name field, with 'blank', the
     *                 text of a group cell on a group's later rows
     *   ordering      whether the table's columns sort, and 'page_length', the user setting a paged table opens at
     */
    public static function groupings($section)
    {
        $cost = array('heading' => _('Cost'), 'value' => 'cost');
        $per_domain = array('heading' => _('Per Domain'), 'value' => 'per');
        $per_cert = array('heading' => _('Per Cert'), 'value' => 'per');
        $domains = function ($param) {
            return array('heading' => _('Domains'), 'value' => 'count', 'link' => array($param, 'id'));
        };
        $ssl_certs = function ($param) {
            return array('heading' => _('SSL Certs'), 'value' => 'count', 'link' => array($param, 'id'));
        };

        if ($section === 'hosting') return self::withShares(self::hostingGroupings());

        if ($section === 'ssl') {

            return self::withShares(array(
                'category' => array('key' => 'category', 'label' => _('Category'),
                    'title' => _('SSL Cost by Category Report'), 'name' => _('SSL Cost by Category'),
                    'export' => _('ssl_cost_by_category_report'), 'export_all' => _('ssl_cost_by_category_report_all'),
                    'select' => 'cat.id, cat.name', 'from' => array('categories AS cat'),
                    'where' => array('sslc.cat_id = cat.id'), 'group_by' => 'cat.id, cat.name', 'order_by' => 'cat.name, cat.id',
                    'columns' => array(array('heading' => _('Category'), 'value' => 'field', 'field' => 'name'), $cost,
                        $ssl_certs('sslpcid'), $per_cert),
                    'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'name'), 'ordering' => true),
                'domain' => array('key' => 'domain', 'label' => _('Domain'),
                    'title' => _('SSL Cost by Domain Report'), 'name' => _('SSL Cost by Domain'),
                    'export' => _('ssl_cost_by_domain_report'), 'export_all' => _('ssl_cost_by_domain_report_all'),
                    // A certificate doesn't need a domain, so the certificates with no domain are one NULL row, None
                    'select' => 'd.id, d.domain', 'from' => array(), 'where' => array(),
                    'left_join' => array('table' => 'domains', 'alias' => 'd', 'on' => 'd.id = sslc.domain_id'),
                    'group_by' => 'd.id, d.domain', 'order_by' => 'd.domain, d.id',
                    'columns' => array(
                        array('heading' => _('Domain'), 'value' => 'field', 'field' => 'domain', 'null_label' => _('None')),
                        $cost, $ssl_certs('did') + array('null_link' => SslList::NO_DOMAIN), $per_cert),
                    'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'domain',
                        'null_label' => _('None')), 'ordering' => true,
                    'page_length' => 's_number_of_domains'),
                'ip-address' => array('key' => 'ip-address', 'label' => _('IP Address'),
                    'title' => _('SSL Cost by IP Address Report'), 'name' => _('SSL Cost by IP Address'),
                    'export' => _('ssl_cost_by_ip_address_report'),
                    'export_all' => _('ssl_cost_by_ip_address_report_all'),
                    'select' => 'ip.id, ip.name, ip.ip, ip.rdns', 'from' => array('ip_addresses AS ip'),
                    'where' => array('sslc.ip_id = ip.id'), 'group_by' => 'ip.id, ip.name, ip.ip, ip.rdns',
                    'order_by' => 'ip.name, ip.id',
                    'columns' => array(
                        array('heading' => _('Name'), 'csv' => _('IP Address Name'), 'value' => 'field', 'field' => 'name'),
                        array('heading' => _('IP Address'), 'value' => 'field', 'field' => 'ip'),
                        array('heading' => _('rDNS'), 'value' => 'field', 'field' => 'rdns'),
                        $cost, $ssl_certs('sslipid'), $per_cert),
                    'chart' => array('type' => 'doughnut', 'label' => 'ip'), 'ordering' => true),
                'month' => self::month('ssl'),
                'owner' => array('key' => 'owner', 'label' => _('Owner'),
                    'title' => _('SSL Cost by Owner Report'), 'name' => _('SSL Cost by Owner'),
                    'export' => _('ssl_cost_by_owner_report'), 'export_all' => _('ssl_cost_by_owner_report_all'),
                    'select' => 'o.id, o.name', 'from' => array('owners AS o'),
                    'where' => array('sslc.owner_id = o.id'), 'group_by' => 'o.id, o.name', 'order_by' => 'o.name, o.id',
                    'columns' => array(array('heading' => _('Owner'), 'value' => 'field', 'field' => 'name'), $cost,
                        $ssl_certs('oid'), $per_cert),
                    'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'name'), 'ordering' => true),
                'provider' => array('key' => 'provider', 'label' => _('Provider'),
                    'title' => _('SSL Cost by Provider Report'), 'name' => _('SSL Cost by Provider'),
                    'export' => _('ssl_cost_by_provider_report'), 'export_all' => _('ssl_cost_by_provider_report_all'),
                    'select' => 'sslp.id, sslp.name AS provider_name, o.name AS owner_name, sslpa.id AS account_id, sslpa.username',
                    'from' => array('ssl_providers AS sslp', 'ssl_accounts AS sslpa', 'owners AS o'),
                    'where' => array('sslc.ssl_provider_id = sslp.id', 'sslc.account_id = sslpa.id', 'sslc.owner_id = o.id'),
                    'group_by' => 'sslp.id, sslp.name, o.id, o.name, sslpa.id, sslpa.username',
                    'order_by' => 'sslp.name, sslp.id, o.name, o.id, sslpa.username, sslpa.id',
                    'columns' => array(
                        array('heading' => _('Provider'), 'value' => 'field', 'field' => 'provider_name', 'group_only' => true),
                        array('heading' => _('Cost'), 'value' => 'group_cost', 'group_only' => true),
                        array('heading' => _('Certs'), 'value' => 'group_count', 'link' => array('sslpid', 'id'), 'group_only' => true),
                        array('heading' => _('Per Cert'), 'value' => 'group_per', 'group_only' => true),
                        array('heading' => _('Account'), 'csv' => _('Provider Account'), 'value' => 'account'),
                        $cost,
                        array('heading' => _('Certs'), 'value' => 'count', 'link' => array('sslpaid', 'account_id')),
                        $per_cert),
                    'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'provider_name',
                        'select' => 'sslp.name AS provider_name', 'group_by' => 'sslp.id, sslp.name', 'order_by' => 'sslp.name, sslp.id'),
                    'subtotal' => array('id' => 'sslp.id', 'name' => 'provider_name', 'blank' => ''), 'ordering' => true),
                'type' => array('key' => 'type', 'label' => _('Type'),
                    'title' => _('SSL Cost by Type Report'), 'name' => _('SSL Cost by Type'),
                    'export' => _('ssl_cost_by_type_report'), 'export_all' => _('ssl_cost_by_type_report_all'),
                    'select' => 'sslt.id, sslt.type', 'from' => array('ssl_cert_types AS sslt'),
                    'where' => array('sslc.type_id = sslt.id'), 'group_by' => 'sslt.id, sslt.type', 'order_by' => 'sslt.type, sslt.id',
                    'columns' => array(array('heading' => _('Type'), 'value' => 'field', 'field' => 'type'), $cost,
                        array('heading' => _('Certs'), 'value' => 'count', 'link' => array('ssltid', 'id')), $per_cert),
                    'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'type'), 'ordering' => true),
            ));

        }

        $groupings = array(
            'category' => array('key' => 'category', 'label' => _('Category'),
                'title' => _('Domain Cost by Category Report'), 'name' => _('Domain Cost by Category'),
                'export' => _('domain_cost_by_category_report'), 'export_all' => _('domain_cost_by_category_report_all'),
                'select' => 'cat.id, cat.name', 'from' => array('categories AS cat'),
                'where' => array('d.cat_id = cat.id'), 'group_by' => 'cat.id, cat.name', 'order_by' => 'cat.name, cat.id',
                'columns' => array(array('heading' => _('Category'), 'value' => 'field', 'field' => 'name'), $cost,
                    $domains('pcid'), $per_domain),
                'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'name'), 'ordering' => true),
            'dns' => array('key' => 'dns', 'label' => _('DNS Profile'),
                'title' => _('Domain Cost by DNS Profile Report'), 'name' => _('Domain Cost by DNS Profile'),
                'export' => _('domain_cost_by_dns_report'), 'export_all' => _('domain_cost_by_dns_report_all'),
                'select' => 'dns.id, dns.name', 'from' => array('dns AS dns'),
                'where' => array('d.dns_id = dns.id'), 'group_by' => 'dns.id, dns.name', 'order_by' => 'dns.name, dns.id',
                'columns' => array(array('heading' => _('DNS Profile'), 'value' => 'field', 'field' => 'name'), $cost,
                    $domains('dnsid'), $per_domain),
                'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'name'), 'ordering' => true),
            'ip-address' => array('key' => 'ip-address', 'label' => _('IP Address'),
                'title' => _('Domain Cost by IP Address Report'), 'name' => _('Domain Cost by IP Address'),
                'export' => _('domain_cost_by_ip_address_report'),
                'export_all' => _('domain_cost_by_ip_address_report_all'),
                'select' => 'ip.id, ip.name, ip.ip, ip.rdns', 'from' => array('ip_addresses AS ip'),
                'where' => array('d.ip_id = ip.id'), 'group_by' => 'ip.id, ip.name, ip.ip, ip.rdns',
                    'order_by' => 'ip.name, ip.id',
                'columns' => array(
                    array('heading' => _('Name'), 'csv' => _('IP Address Name'), 'value' => 'field', 'field' => 'name'),
                    array('heading' => _('IP Address'), 'value' => 'field', 'field' => 'ip'),
                    array('heading' => _('rDNS'), 'value' => 'field', 'field' => 'rdns'),
                    $cost, $domains('ipid'), $per_domain),
                'chart' => array('type' => 'doughnut', 'label' => 'ip'), 'ordering' => true),
            'month' => self::month('domains'),
            'owner' => array('key' => 'owner', 'label' => _('Owner'),
                'title' => _('Domain Cost by Owner Report'), 'name' => _('Domain Cost by Owner'),
                'export' => _('domain_cost_by_owner_report'), 'export_all' => _('domain_cost_by_owner_report_all'),
                'select' => 'o.id, o.name', 'from' => array('owners AS o'),
                'where' => array('d.owner_id = o.id'), 'group_by' => 'o.id, o.name', 'order_by' => 'o.name, o.id',
                'columns' => array(array('heading' => _('Owner'), 'value' => 'field', 'field' => 'name'), $cost,
                    $domains('oid'), $per_domain),
                'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'name'), 'ordering' => true),
            'registrar' => array('key' => 'registrar', 'label' => _('Registrar'),
                'title' => _('Domain Cost by Registrar Report'), 'name' => _('Domain Cost by Registrar'),
                'export' => _('domain_cost_by_registrar_report'), 'export_all' => _('domain_cost_by_registrar_report_all'),
                'select' => 'r.id, r.name AS registrar_name, o.name AS owner_name, ra.id AS account_id, ra.username',
                'from' => array('registrars AS r', 'registrar_accounts AS ra', 'owners AS o'),
                'where' => array('d.registrar_id = r.id', 'd.account_id = ra.id', 'd.owner_id = o.id'),
                'group_by' => 'r.id, r.name, o.id, o.name, ra.id, ra.username',
                'order_by' => 'r.name, r.id, o.name, o.id, ra.username, ra.id',
                'columns' => array(
                    array('heading' => _('Registrar'), 'value' => 'field', 'field' => 'registrar_name', 'group_only' => true),
                    array('heading' => _('Cost'), 'value' => 'group_cost', 'group_only' => true),
                    array('heading' => _('Domains'), 'value' => 'group_count', 'link' => array('rid', 'id'), 'group_only' => true),
                    array('heading' => _('Per Domain'), 'value' => 'group_per', 'group_only' => true),
                    array('heading' => _('Account'), 'csv' => _('Registrar Account'), 'value' => 'account'),
                    $cost,
                    array('heading' => _('Domains'), 'value' => 'count', 'link' => array('raid', 'account_id')),
                    $per_domain),
                'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'registrar_name',
                    'select' => 'r.name AS registrar_name', 'group_by' => 'r.id, r.name', 'order_by' => 'r.name, r.id'),
                'subtotal' => array('id' => 'r.id', 'name' => 'registrar_name', 'blank' => ''), 'ordering' => true),
            'tld' => array('key' => 'tld', 'label' => _('TLD'),
                'title' => _('Domain Cost by TLD Report'), 'name' => _('Domain Cost by TLD'),
                'export' => _('domain_cost_by_tld_report'), 'export_all' => _('domain_cost_by_tld_report_all'),
                'select' => 'd.tld', 'from' => array(), 'where' => array(), 'group_by' => 'd.tld', 'order_by' => 'd.tld',
                'columns' => array(array('heading' => _('TLD'), 'value' => 'field', 'field' => 'tld', 'tld' => true),
                    $cost, array('heading' => _('Domains'), 'value' => 'count', 'link' => array('tld', 'tld')),
                    $per_domain),
                'chart' => array('type' => 'doughnut', 'label' => 'tld'), 'ordering' => true,
                // The export's Date Range row has the start and end dates in cells of their own
                'range_cells' => true),
        );

        /*
         * Hosting Service, once the 5.0.0 database update adds a domain's hosting links (see DomainHostingLinks). It
         * replaced the Hosting Provider grouping (host), whose old links now open the default grouping, since a
         * provider's id isn't a service's. A domain with several services counts under each of them, with its full cost
         * under each, while the total and the cards count each domain once (totals_unjoined).
         */
        if (self::hostingAvailable()) {
            $groupings['service'] = array('key' => 'service', 'label' => _('Hosting Service'),
                'title' => _('Domain Cost by Hosting Service Report'), 'name' => _('Domain Cost by Hosting Service'),
                'export' => _('domain_cost_by_hosting_service_report'),
                'export_all' => _('domain_cost_by_hosting_service_report_all'),
                // A domain doesn't need a hosting service, so the domains with no link to a service that exists are one
                // NULL row, None, and a domain is never under both a service and None
                'select' => 'hs.id, hs.name', 'from' => array(), 'where' => array(),
                'left_join' => array('table' => '(domain_hosting_services AS dhs JOIN hosting_services AS hs ON hs.id = dhs.service_id)',
                    'alias' => '', 'on' => 'dhs.domain_id = d.id'),
                'totals_unjoined' => true,
                'group_by' => 'hs.id, hs.name', 'order_by' => 'hs.name, hs.id',
                // The number of domains comes before the cost here, as it did for the Hosting Provider grouping
                'columns' => array(
                    array('heading' => _('Service'), 'csv' => _('Hosting Service'), 'value' => 'field', 'field' => 'name',
                        'null_label' => _('None')),
                    $domains('hsid') + array('null_link' => DomainList::NO_SERVICE), $cost, $per_domain),
                // The rows overlap, so they aren't shares of a whole: horizontal bars of each service's cost
                'chart' => array('type' => 'money_bars', 'label' => 'field', 'field' => 'name', 'null_label' => _('None')),
                'ordering' => true);
        }

        return self::withShares($groupings);
    }

    /*
     * Each group's share of the report, as a "% of Total" column after its cost, in the groupings whose chart is a
     * doughnut (shares of a whole). Month has none, since a month isn't a slice people compare, and neither has Domains
     * by Hosting Service, whose groups overlap, so its shares would add up to more than 100%. Registrar and Provider put
     * it after the group's cost, shown on the group's first row like the group's other cells, and their accounts get
     * none, since the chart is by registrar or provider.
     */
    protected static function withShares($groupings)
    {
        foreach ($groupings as $key => $grouping) {
            if ($grouping['chart']['type'] !== 'doughnut') continue;
            $values = array_column($grouping['columns'], 'value');
            $after = array_search('group_cost', $values, true);
            $column = array('heading' => _('% of Total'), 'value' => 'group_share', 'group_only' => true);
            if ($after === false) {
                $after = array_search('cost', $values, true);
                $column = array('heading' => _('% of Total'), 'value' => 'share');
            }
            array_splice($groupings[$key]['columns'], $after + 1, 0, array($column));
        }
        return $groupings;
    }

    // Whether the grouping shows each group's share of the report (see withShares())
    public static function hasShares($grouping)
    {
        return (bool) array_intersect(array('share', 'group_share'), array_column($grouping['columns'], 'value'));
    }

    /*
     * The whole that the grouping's shares are out of, or null when it shows none: the sum of the table's own rows'
     * unrounded costs, which is the report's total, as long as it's above zero and none of the figures that get a share
     * is negative (each registrar's or provider's total, or each row's cost, see Format::sharesShown()). The page works
     * this out once and hands it to the table, the export, and the chart, so they always agree.
     */
    public static function shareWhole($grouping, $rows, $subtotals)
    {
        if (!self::hasShares($grouping)) return null;

        $whole = 0.0;
        foreach ($rows as $row) $whole += (float) $row->total_cost;
        $parts = isset($grouping['subtotal']['id'])
            ? array_map(function ($group) {
                return $group->total_cost;
            }, $subtotals['group'] ?? array())
            : array_map(function ($row) {
                return $row->total_cost;
            }, $rows);

        return Format::sharesShown($whole, $parts) ? $whole : null;
    }

    // Whether the database has a domain's hosting links (see DomainHostingLinks::isAvailable()). A database that can't
    // be asked counts as no.
    protected static function hostingAvailable()
    {
        try {
            return DomainHostingLinks::isAvailable();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /*
     * Hosting's groupings. Each total is the yearly figure ('cost', with 'per' the yearly cost per service). There's no
     * cost per term, since a group's services can have different billing terms.
     */
    protected static function hostingGroupings()
    {
        $cost = array('heading' => _('Yearly Cost'), 'value' => 'cost');
        $per_service = array('heading' => _('Per Service'), 'value' => 'per');
        $services = function ($param, $field = 'id') {
            return array('heading' => _('Services'), 'csv' => _('Hosting Services'), 'value' => 'count',
                'link' => array($param, $field));
        };

        return array(
            'category' => array('key' => 'category', 'label' => _('Category'),
                'title' => _('Hosting Cost by Category Report'), 'name' => _('Hosting Cost by Category'),
                'export' => _('hosting_cost_by_category_report'), 'export_all' => _('hosting_cost_by_category_report_all'),
                'select' => 'cat.id, cat.name', 'from' => array('categories AS cat'),
                'where' => array('hs.cat_id = cat.id'), 'group_by' => 'cat.id, cat.name', 'order_by' => 'cat.name, cat.id',
                'columns' => array(array('heading' => _('Category'), 'value' => 'field', 'field' => 'name'), $cost,
                    $services('hcid'), $per_service),
                'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'name'), 'ordering' => true),
            'ip-address' => array('key' => 'ip-address', 'label' => _('IP Address'),
                'title' => _('Hosting Cost by IP Address Report'), 'name' => _('Hosting Cost by IP Address'),
                'export' => _('hosting_cost_by_ip_address_report'),
                'export_all' => _('hosting_cost_by_ip_address_report_all'),
                // A service doesn't need an IP address, so the services with none (or with one that's gone) are one
                // NULL row, None
                'select' => 'ip.id, ip.name, ip.ip, ip.rdns', 'from' => array(), 'where' => array(),
                'left_join' => array('table' => 'ip_addresses', 'alias' => 'ip', 'on' => 'ip.id = hs.ip_id'),
                'group_by' => 'ip.id, ip.name, ip.ip, ip.rdns', 'order_by' => 'ip.name, ip.id',
                'columns' => array(
                    array('heading' => _('Name'), 'csv' => _('IP Address Name'), 'value' => 'field', 'field' => 'name',
                        'null_label' => _('None')),
                    array('heading' => _('IP Address'), 'value' => 'field', 'field' => 'ip'),
                    array('heading' => _('rDNS'), 'value' => 'field', 'field' => 'rdns'),
                    $cost, $services('hipid') + array('null_link' => HostingList::NO_IP), $per_service),
                'chart' => array('type' => 'doughnut', 'label' => 'ip', 'null_label' => _('None')), 'ordering' => true),
            'month' => self::month('hosting'),
            'owner' => array('key' => 'owner', 'label' => _('Owner'),
                'title' => _('Hosting Cost by Owner Report'), 'name' => _('Hosting Cost by Owner'),
                'export' => _('hosting_cost_by_owner_report'), 'export_all' => _('hosting_cost_by_owner_report_all'),
                'select' => 'o.id, o.name', 'from' => array('owners AS o'),
                'where' => array('hs.owner_id = o.id'), 'group_by' => 'o.id, o.name', 'order_by' => 'o.name, o.id',
                'columns' => array(array('heading' => _('Owner'), 'value' => 'field', 'field' => 'name'), $cost,
                    $services('oid'), $per_service),
                'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'name'), 'ordering' => true),
            'provider' => array('key' => 'provider', 'label' => _('Provider'),
                'title' => _('Hosting Cost by Provider Report'), 'name' => _('Hosting Cost by Provider'),
                'export' => _('hosting_cost_by_provider_report'), 'export_all' => _('hosting_cost_by_provider_report_all'),
                'select' => 'h.id, h.name AS provider_name, o.name AS owner_name, hpa.id AS account_id, hpa.username',
                'from' => array('hosting AS h', 'hosting_provider_accounts AS hpa', 'owners AS o'),
                'where' => array('hs.hosting_id = h.id', 'hs.account_id = hpa.id', 'hs.owner_id = o.id'),
                'group_by' => 'h.id, h.name, o.id, o.name, hpa.id, hpa.username',
                'order_by' => 'h.name, h.id, o.name, o.id, hpa.username, hpa.id',
                'columns' => array(
                    array('heading' => _('Provider'), 'csv' => _('Hosting Provider'), 'value' => 'field',
                        'field' => 'provider_name', 'group_only' => true),
                    array('heading' => _('Yearly Cost'), 'value' => 'group_cost', 'group_only' => true),
                    array('heading' => _('Services'), 'csv' => _('Hosting Services'), 'value' => 'group_count',
                        'link' => array('hid', 'id'), 'group_only' => true),
                    array('heading' => _('Per Service'), 'value' => 'group_per', 'group_only' => true),
                    array('heading' => _('Account'), 'csv' => _('Hosting Account'), 'value' => 'account'),
                    $cost, $services('hpaid', 'account_id'), $per_service),
                'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'provider_name',
                    'select' => 'h.name AS provider_name', 'group_by' => 'h.id, h.name', 'order_by' => 'h.name, h.id'),
                'subtotal' => array('id' => 'h.id', 'name' => 'provider_name', 'blank' => ''), 'ordering' => true),
            'type' => array('key' => 'type', 'label' => _('Service Type'),
                'title' => _('Hosting Cost by Service Type Report'), 'name' => _('Hosting Cost by Service Type'),
                'export' => _('hosting_cost_by_type_report'), 'export_all' => _('hosting_cost_by_type_report_all'),
                'select' => 'ht.id, ht.type', 'from' => array('hosting_types AS ht'),
                'where' => array('hs.type_id = ht.id'), 'group_by' => 'ht.id, ht.type', 'order_by' => 'ht.type, ht.id',
                'columns' => array(array('heading' => _('Service Type'), 'value' => 'field', 'field' => 'type'), $cost,
                    $services('htid'), $per_service),
                'chart' => array('type' => 'doughnut', 'label' => 'field', 'field' => 'type'), 'ordering' => true),
        );
    }

    // The Month grouping, the same for every section apart from its names. The year and its cost show only on a year's
    // first row in the table. Hosting's shows projected renewals (see HostingReport::monthTotals()).
    protected static function month($section)
    {
        $names = array(
            'domains' => array(_('Domain Cost by Month Report'), _('Domain Cost by Month'), _('domain_cost_by_month_report'),
                _('domain_cost_by_month_report_all')),
            'ssl' => array(_('SSL Cost by Month Report'), _('SSL Cost by Month'), _('ssl_cost_by_month_report'),
                _('ssl_cost_by_month_report_all')),
            'hosting' => array(_('Hosting Cost by Month Report'), _('Hosting Cost by Month'),
                _('hosting_cost_by_month_report'), _('hosting_cost_by_month_report_all')));
        list($title, $name, $export, $export_all) = $names[$section];

        return array('key' => 'month', 'label' => _('Month'),
            'title' => $title, 'name' => $name, 'export' => $export, 'export_all' => $export_all,
            'from' => array(), 'where' => array(),
            'columns' => array(
                array('heading' => _('Year'), 'value' => 'year', 'group_only' => true),
                array('heading' => _('Month'), 'value' => 'month'),
                array('heading' => _('Cost'), 'value' => 'month_cost'),
                array('heading' => _('By Year'), 'value' => 'year_cost', 'group_only' => true)),
            'chart' => array('type' => 'bar', 'label' => 'month'),
            'subtotal' => array('year' => true, 'name' => 'year', 'blank' => '&nbsp;'), 'ordering' => false);
    }

    /*
     * What marks a row's group in the table, whose cells show only on the group's first row: the registrar's or
     * provider's id (so two with the same name stay apart), or the year (Month). Groupings without a subtotal have none.
     */
    public static function groupKey($grouping, $row)
    {
        if (!isset($grouping['subtotal'])) return null;
        if (isset($grouping['subtotal']['id'])) return $row->id;
        return $row->{$grouping['subtotal']['name']};
    }

    /*
     * How a grouping with a group per row id (Registrar and Provider) sorts (Greg's choice, 2026-11-27): the group's
     * columns sort whole groups, and the other columns sort the rows inside each group, so a group and its accounts
     * always stay together. It returns the table's column numbers (counting from 0) in 'group' (the
     * group's own columns) and 'member' (the others), or null for a grouping that doesn't sort this way.
     */
    public static function groupedSort($grouping)
    {
        if (!isset($grouping['subtotal']['id'])) return null;
        $columns = array('group' => array(), 'member' => array());
        foreach (array_values($grouping['columns']) as $index => $column) {
            $columns[empty($column['group_only']) ? 'member' : 'group'][] = $index;
        }
        return $columns;
    }

    /*
     * The parts of a cost report's DataTables options that depend on groupedSort(), for the three cost reports'
     * settings files: 'order' (Registrar and Provider open unsorted, in the order the database gives, since sorting
     * their names in the browser could order them differently, such as "Provider 10" and "Provider 2", and every other
     * grouping that sorts opens by its first column, while Month keeps its date order since it doesn't sort), and, for
     * Registrar and Provider only, 'defs' (each column's sort type) and 'table' (no Shift-click sorting by a second
     * column, since a group's rows already sort by their place within it, and the redraw of the group cells)
     */
    public static function groupedSortOptions($grouping)
    {
        $columns = self::groupedSort($grouping);
        if ($columns === null) return array('order' => '[[ 0, "asc" ]]', 'defs' => '', 'table' => '');
        $group = implode(', ', $columns['group']);
        return array(
            'order' => '[]',
            'defs' => '{
                                           type: "domainmod-group-first",
                                           targets: [ ' . $group . ' ]
                                           }, {
                                           type: "domainmod-in-group",
                                           targets: [ ' . implode(', ', $columns['member']) . ' ]
                                           }',
            'table' => ',
                          "orderMulti": false,
                          "drawCallback": function () {
                            domainmodShowGroupCells(this.api());
                          }');
    }

    // One grouping of the section, or the section's default when $key isn't one of its groupings (or isn't text)
    public static function grouping($section, $key)
    {
        $section = isset(self::SECTIONS[$section]) ? $section : 'domains';
        $groupings = self::groupings($section);
        if (is_string($key) && isset($groupings[$key])) return $groupings[$key];
        return $groupings[self::SECTIONS[$section]['default']];
    }

    /*
     * Where an old report's address (such as reporting/domains/cost-by-registrar.php) now leads: its grouping on the
     * section's costs page, relative to the old page's folder. Only the date range and an export request are carried
     * over, as the old page read them: the range from the form's POST first and otherwise from the address (as
     * $_REQUEST does), and the export only when export_data is exactly 1 in the address. $post and $get default to
     * the request's.
     */
    public static function redirectUrl($section, $key, $post = null, $get = null)
    {
        $post = is_array($post) ? $post : $_POST;
        $get = is_array($get) ? $get : $_GET;

        $params = array('group' => self::grouping($section, $key)['key']);
        $daterange = $post['daterange'] ?? $get['daterange'] ?? null;
        if (is_string($daterange) && $daterange !== '') $params['daterange'] = $daterange;
        if (self::exportRequested($get)) $params['export_data'] = 1;

        return 'costs.php?' . http_build_query($params);
    }

    // Whether the address asks for the export: export_data is text whose number is exactly 1
    public static function exportRequested($get)
    {
        return isset($get['export_data']) && is_string($get['export_data']) && (int) $get['export_data'] === 1;
    }

    /*
     * The grouped rows. Month lists every month with an asset, without the conversion rates (as the old report did),
     * and its costs come from subtotals(). Hosting's Month lists every month with a projected renewal.
     */
    public function rows($section, $grouping, $start_date, $end_date)
    {
        if ($this->projected($section, $grouping)) return $this->projection($start_date, $end_date)['rows'];

        if ($grouping['key'] === 'month') {
            $expiry = $this->dateSql($section);
            return $this->run($section, $grouping, 'YEAR(' . $expiry . ') AS year, MONTH(' . $expiry . ') AS month',
                'year, month', 'year, month', $start_date, $end_date, false);
        }

        return $this->run($section, $grouping, $grouping['select'] . ', ' . $this->costColumns($section),
            $grouping['group_by'], $grouping['order_by'], $start_date, $end_date);
    }

    /*
     * The report's total cost (grand_total) and number of assets (number_total), with the grouping's own tables.
     * Hosting's Month: the sum of the projected renewals, and the number of services with at least one.
     */
    public function totals($section, $grouping, $start_date, $end_date)
    {
        if ($this->projected($section, $grouping)) {
            $projection = $this->projection($start_date, $end_date);
            return (object) array('grand_total' => $projection['total'], 'number_total' => $projection['count']);
        }

        // A grouping whose join can list an asset more than once (Hosting Service) totals the assets without it
        if (!empty($grouping['totals_unjoined'])) unset($grouping['left_join']);
        $rows = $this->run($section, $grouping,
            'SUM(' . self::costSql($section) . ') AS grand_total, count(*) AS number_total',
            '', '', $start_date, $end_date);

        return $rows[0] ?? (object) array('grand_total' => null, 'number_total' => 0);
    }

    // The chart's own rows, for a grouping with its own chart query (Registrar and Provider, by id), or none
    public function chartRows($section, $grouping, $start_date, $end_date)
    {
        if (!isset($grouping['chart']['select'])) return array();

        return $this->run($section, $grouping, $grouping['chart']['select'] . ', SUM(' .
            self::costSql($section) . ') AS total_cost',
            $grouping['chart']['group_by'], $grouping['chart']['order_by'], $start_date, $end_date);
    }

    /*
     * The costs a row looks up rather than carries. Month: 'month' (keyed year-month) and 'year' (keyed year), each a
     * cost. Registrar and Provider: 'group', keyed by the registrar's or provider's id, each with total_cost and
     * number_of_assets. Other groupings have none. Hosting's Month comes from the projection.
     */
    public function subtotals($section, $grouping, $start_date, $end_date)
    {
        if (!isset($grouping['subtotal'])) return array();

        if ($this->projected($section, $grouping)) {
            $projection = $this->projection($start_date, $end_date);
            return array('month' => $projection['month'], 'year' => $projection['year']);
        }

        $alias = self::SECTIONS[$section]['alias'];
        $cost = 'SUM(' . self::costSql($section) . ')';

        if (!empty($grouping['subtotal']['year'])) {
            $expiry = $this->dateSql($section);
            $subtotals = array('month' => array(), 'year' => array());
            foreach ($this->run($section, $grouping, 'YEAR(' . $expiry . ') AS year, MONTH(' . $expiry .
                ') AS month, ' . $cost . ' AS cost', 'year, month', '', $start_date, $end_date) as $row) {
                $subtotals['month'][$row->year . '-' . $row->month] = $row->cost;
            }
            foreach ($this->run($section, $grouping, 'YEAR(' . $expiry . ') AS year, ' . $cost . ' AS cost', 'year',
                '', $start_date, $end_date) as $row) {
                $subtotals['year'][$row->year] = $row->cost;
            }
            return $subtotals;
        }

        $subtotals = array('group' => array());
        foreach ($this->run($section, $grouping, $grouping['subtotal']['id'] . ' AS id, ' .
            $this->costColumns($section), $grouping['subtotal']['id'], '', $start_date, $end_date) as $row) {
            $subtotals['group'][$row->id] = $row;
        }
        return $subtotals;
    }

    /*
     * How many of the assets the view would include are left out of it because they can't be costed (Greg's choice,
     * 2026-11-27): 'no_fee' (no fee, or a fee that no longer exists), 'no_rate' (a fee whose currency has no conversion
     * rate for the user, or no longer exists), and 'no_currency' (those of 'no_rate' whose currency is gone). They match
     * the view's own filters (its grouping's tables, the live assets, an allowed billing term for hosting, and the date
     * range), each asset counted once, even in a grouping whose join can list it more than once (Hosting Service).
     * Hosting's Month counts each service with a projected renewal in the range once (see HostingReport::monthTotals()).
     */
    public function leftOut($section, $grouping, $start_date, $end_date)
    {
        if ($this->projected($section, $grouping)) {
            $projection = $this->projection($start_date, $end_date);
            return array('no_fee' => (int) $projection['no_fee'], 'no_rate' => (int) $projection['no_rate'],
                'no_currency' => (int) $projection['no_currency']);
        }

        if (!empty($grouping['totals_unjoined'])) unset($grouping['left_join']);
        $assets = self::SECTIONS[$section];
        $a = $assets['alias'];

        // The fee, its currency, and the user's rate are LEFT JOINs here, written straight after the asset's table (with
        // the grouping's own LEFT JOIN), so the assets the costed views drop are the ones counted
        $asset_table = $assets['table'] . ' AS ' . $a . '
            LEFT JOIN ' . $assets['fees'] . ' AS f ON f.id = ' . $a . '.fee_id
            LEFT JOIN currencies AS c ON c.id = f.currency_id
            LEFT JOIN currency_conversions AS cc ON cc.currency_id = c.id AND cc.user_id = :user_id';
        if (isset($grouping['left_join'])) {
            $join = $grouping['left_join'];
            $asset_table .= ' LEFT JOIN ' . $join['table'] . ($join['alias'] !== '' ? ' AS ' . $join['alias'] : '') . ' ON ' . $join['on'];
        }
        $where = array_merge($grouping['where'], array($a . '.active NOT IN (' . $assets['inactive'] . ')'));
        if ($section === 'hosting') $where[] = $a . '.billing_term IN (' . implode(', ', Hosting::BILLING_TERMS) . ')';
        $params = array('user_id' => $this->user_id);
        if ($start_date != '' && $end_date != '') {
            $where[] = $this->dateSql($section) . ' BETWEEN :start_date AND :end_date';
            $params['start_date'] = (string) $start_date;
            $params['end_date'] = (string) $end_date;
        }

        $stmt = $this->pdo->prepare('
            SELECT COUNT(DISTINCT CASE WHEN f.id IS NULL THEN ' . $a . '.id END) AS no_fee,
                COUNT(DISTINCT CASE WHEN f.id IS NOT NULL AND cc.conversion IS NULL THEN ' . $a . '.id END) AS no_rate,
                COUNT(DISTINCT CASE WHEN f.id IS NOT NULL AND c.id IS NULL THEN ' . $a . '.id END) AS no_currency
            FROM ' . implode(', ', array_merge(array($asset_table), $grouping['from'])) . '
            WHERE ' . implode('
              AND ', $where));
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, $name === 'user_id' ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return array('no_fee' => (int) ($row['no_fee'] ?? 0), 'no_rate' => (int) ($row['no_rate'] ?? 0),
            'no_currency' => (int) ($row['no_currency'] ?? 0));
    }

    // A 'field' column's text for a row: the row's field, or the column's null_label when the field is NULL
    public static function fieldText($column, $row)
    {
        $text = $row->{$column['field']};
        if ($text === null && isset($column['null_label'])) return $column['null_label'];
        return $text;
    }

    // The value a count's link gives the list: the row's id field, or the column's null_link when that's NULL
    public static function linkValue($column, $row)
    {
        $value = $row->{$column['link'][1]};
        if ($value === null && isset($column['null_link'])) return $column['null_link'];
        return $value;
    }

    /*
     * The chart's labels and values: the grouped rows' (or Registrar's and Provider's chart rows'), or for Month, each
     * listed month with its cost (0 when it has none)
     */
    public function chartData($grouping, $rows, $chart_rows, $subtotals)
    {
        $reporting = new Reporting();
        $chart = $grouping['chart'];
        $source = isset($chart['select']) ? $chart_rows : $rows;

        $labels = array();
        $values = array();
        foreach ($source as $row) {
            if ($chart['label'] === 'month') {
                $labels[] = $reporting->monthName($row->month) . ' ' . $row->year;
                $values[] = $subtotals['month'][$row->year . '-' . $row->month] ?? 0;
                continue;
            }
            if ($chart['label'] === 'tld') {
                $labels[] = '.' . $row->tld;
            } elseif ($chart['label'] === 'ip') {
                // The NULL row of a LEFT JOIN (hosting's services with no IP address) has no name or address to show
                $labels[] = isset($chart['null_label']) && $row->id === null
                    ? $chart['null_label'] : $row->name . ' (' . $row->ip . ')';
            } else {
                $labels[] = self::fieldText($chart, $row);
            }
            $values[] = $row->total_cost;
        }

        return array($labels, $values);
    }

    // The cost and the number of assets of each group
    protected function costColumns($section)
    {
        return 'SUM(' . self::costSql($section) . ') AS total_cost, count(*) AS number_of_assets';
    }

    /*
     * The date an asset's cost falls on, as SQL: its expiry date, or for an SSL certificate its renewal date (the Order
     * Expiry Date when it's set, see SslOrderDate::renewalSql()), so a certificate's cost falls when its order renews
     */
    protected function dateSql($section)
    {
        $a = self::SECTIONS[$section]['alias'];
        if ($section === 'ssl') return SslOrderDate::renewalSql($a, SslOrderDate::isAvailable($this->pdo));
        return $a . '.expiry_date';
    }

    // One asset's cost in the user's currency, as SQL: hosting's yearly figure, or the cost itself for the others
    protected static function costSql($section)
    {
        $a = self::SECTIONS[$section]['alias'];
        if ($section === 'hosting') return Hosting::yearlyCostSql($a, $a . '.total_cost * cc.conversion');
        return $a . '.total_cost * cc.conversion';
    }

    // Whether the grouping is hosting's Month, which shows projected renewals rather than a grouped query's rows
    protected function projected($section, $grouping)
    {
        return $section === 'hosting' && $grouping['key'] === 'month';
    }

    /*
     * Hosting's Month figures for the range (HostingReport::monthTotals()), worked out once per request and range, so
     * the rows, totals, chart, and subtotals all add up the same projected renewals
     */
    protected function projection($start_date, $end_date)
    {
        $key = $start_date . '|' . $end_date;
        if (!isset($this->projections[$key])) {
            $report = new HostingReport($this->pdo, $this->user_id);
            $this->projections[$key] = HostingReport::monthTotals($report->services((string) $end_date),
                (string) $start_date, (string) $end_date);
        }
        return $this->projections[$key];
    }

    /*
     * The query's SQL and its parameters: the section's live assets with a fee, joined to the grouping's own tables
     * (and its LEFT JOIN, if it has one), and (unless $with_rates is false) to the user's conversion rates, between the
     * dates when both are set
     */
    public function sql($section, $grouping, $select, $group_by, $order_by, $start_date, $end_date, $with_rates = true)
    {
        $assets = self::SECTIONS[$section];
        $a = $assets['alias'];

        // A grouping's LEFT JOIN is written straight after the asset's table, as its ON can only name that table
        $asset_table = $assets['table'] . ' AS ' . $a;
        if (isset($grouping['left_join'])) {
            $join = $grouping['left_join'];
            $asset_table .= ' LEFT JOIN ' . $join['table'] . ($join['alias'] !== '' ? ' AS ' . $join['alias'] : '') . ' ON ' . $join['on'];
        }
        $from = array($asset_table, $assets['fees'] . ' AS f', 'currencies AS c');
        $where = array($a . '.fee_id = f.id', 'f.currency_id = c.id');
        $params = array();
        if ($with_rates) {
            $from[] = 'currency_conversions AS cc';
            $where[] = 'c.id = cc.currency_id';
        }
        $from = array_merge($from, $grouping['from']);
        $where = array_merge($where, $grouping['where']);
        $where[] = $a . '.active NOT IN (' . $assets['inactive'] . ')';
        // A hosting service whose billing term isn't an allowed one has no yearly figure, so it's left out
        if ($section === 'hosting') $where[] = $a . '.billing_term IN (' . implode(', ', Hosting::BILLING_TERMS) . ')';
        if ($with_rates) {
            $where[] = 'cc.user_id = :user_id';
            $params['user_id'] = $this->user_id;
        }
        if ($start_date != '' && $end_date != '') {
            $where[] = $this->dateSql($section) . ' BETWEEN :start_date AND :end_date';
            $params['start_date'] = (string) $start_date;
            $params['end_date'] = (string) $end_date;
        }

        $sql = 'SELECT ' . $select . '
            FROM ' . implode(', ', $from) . '
            WHERE ' . implode('
              AND ', $where);
        if ($group_by !== '') $sql .= '
            GROUP BY ' . $group_by;
        if ($order_by !== '') $sql .= '
            ORDER BY ' . $order_by;

        return array($sql, $params);
    }

    protected function run($section, $grouping, $select, $group_by, $order_by, $start_date, $end_date, $with_rates = true)
    {
        list($sql, $params) = $this->sql($section, $grouping, $select, $group_by, $order_by, $start_date, $end_date,
            $with_rates);

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, $name === 'user_id' ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt->fetchAll();
    }

} //@formatter:on
