<?php
/**
 * /classes/DomainMOD/DomainListColumns.php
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
 * The Domains list's columns and each row's cells, for the page's own first page and for the rows the server-side
 * data endpoint (domains/list-data.php) sends, so the two can't differ. The columns follow the user's Display Settings
 * and custom fields, given as a copy of the session values ($settings), so the endpoint can let go of the session
 * early. The cells are built exactly as the list has always drawn them, with the same escaping (values from the
 * database are stored sanitized). What it shares with the SSL Certificates list's columns is in ListColumns.
 * Like that list, it has no control column for DataTables Responsive: the Domains list keeps every column and
 * scrolls sideways with the domain kept in view (see css/datatables/domains-main.css), so the domain comes first.
 */
class DomainListColumns extends ListColumns
{
    // Each optional column's key, its Display Settings session key, and its sort expressions
    const OPTIONAL = array(
        'expiry' => array('s_display_domain_expiry_date', array('d.expiry_date')),
        'fee' => array('s_display_domain_fee', array('d.total_cost * cc.conversion')),
        'tld' => array('s_display_domain_tld', array('d.tld')),
        'registrar' => array('s_display_domain_registrar', array('r.name')),
        'account' => array('s_display_domain_account', array('r.name', 'o.name', 'ra.username')),
        'dns' => array('s_display_domain_dns', array('dns.name')),
        'ip' => array('s_display_domain_ip', array('ip.name', 'ip.ip')),
        // The first hosting service name a cell shows (so a domain with none sorts first ascending and last descending,
        // as a blank cell always has), then how many services it has
        'service' => array('s_display_domain_host', array(self::SERVICE_SORT, self::SERVICE_COUNT)),
        'category' => array('s_display_domain_category', array('cat.name')),
        'owner' => array('s_display_domain_owner', array('o.name')),
        'lock' => array('s_display_domain_lock', array('d.transfer_lock', 'd.epp_status_time')),
        'live_dns' => array('s_display_domain_live_dns', array(LiveDns::LIST_SORT)),
        // The overall health's expression is written for the user's date, so it's filled in when the columns are built
        'health' => array('s_display_domain_health', array()),
        // The for-sale columns (from 5.01.0, see DomainInvesting). The prices sort by their converted value, written for
        // the user's rates, so they're filled in when the columns are built.
        'for_sale' => array('s_display_domain_for_sale', array('d.for_sale')),
        'asking_price' => array('s_display_domain_asking_price', array()),
        'min_offer' => array('s_display_domain_min_offer', array()),
        'listed_on' => array('s_display_domain_listed_on', array(DomainInvesting::LISTED_SORT)),
        // The offers log's columns (from 5.01.0, see DomainOffers): the number of offers and inquiries, the highest offer
        // (converted for the user's rates, so it's filled in when the columns are built), and the latest one's date (no
        // offers sorting first ascending)
        'offers' => array('s_display_domain_offers', array(DomainOffers::COUNT_SQL)),
        'highest_offer' => array('s_display_domain_highest_offer', array()),
        'latest_offer' => array('s_display_domain_latest_offer', array(DomainOffers::LATEST_SQL)),
        // Renew or Drop's current decision (see RenewalDecision), sorted by its state's name
        'renewal_decision' => array('s_display_domain_renewal_decision', array()));

    // The session values the columns and cells read, copied by sessionCopy()
    const SESSION_KEYS = array('s_display_domain_expiry_date', 's_display_domain_fee', 's_display_domain_tld',
        's_display_domain_registrar', 's_display_domain_account', 's_display_domain_dns', 's_display_domain_ip',
        's_display_domain_host', 's_display_domain_category', 's_display_domain_owner', 's_display_domain_lock',
        's_display_domain_live_dns', 's_display_domain_health', 's_display_domain_for_sale', 's_display_domain_asking_price',
        's_display_domain_min_offer', 's_display_domain_listed_on', 's_display_domain_offers', 's_display_domain_highest_offer',
        's_display_domain_latest_offer', 's_display_domain_renewal_decision', 's_cdf_data',
        's_default_currency', 's_default_currency_symbol', 's_default_currency_symbol_order',
        's_default_currency_symbol_space', 's_read_only');

    // A domain's first hosting service name, in name order, among the services that exist, and how many it has
    const SERVICE_SORT = "(SELECT MIN(sshs.name) FROM domain_hosting_services AS ssdh JOIN hosting_services AS sshs ON sshs.id = ssdh.service_id WHERE ssdh.domain_id = d.id)";
    const SERVICE_COUNT = "(SELECT COUNT(*) FROM domain_hosting_services AS csdh JOIN hosting_services AS cshs ON cshs.id = csdh.service_id WHERE csdh.domain_id = d.id)";

    // The search box's match on a domain's hosting service names (see ListQuery::searchSql()'s 'exists' kind), with
    // :word for the bound value
    const SERVICE_SEARCH = "EXISTS (SELECT 1 FROM domain_hosting_services AS wdh JOIN hosting_services AS whs ON whs.id = wdh.service_id WHERE wdh.domain_id = d.id AND whs.name LIKE :word ESCAPE '\\\\')";

    const FIELD_ALIAS = 'dfd';
    const NAME_KEY = 'domain';

    // The installation's base path, for the "No fee" cell's Add Fee link (see noCostCell())
    protected $web_root;

    /*
     * $settings is sessionCopy()'s array. $fields is the list's custom fields as they exist now
     * (CustomField::getFilterFields('domain_fields')), which give each custom field column its title and type: the
     * session's list (s_cdf_data) only says which ones are shown, and can still list a field that's since been deleted
     * or replaced. $hosting_available says whether the database has a domain's hosting services as link rows (see
     * DomainHostingLinks::isAvailable()), or is null to ask, which happens only when the Hosting Services column is
     * switched on: before the 5.0.0 update the column isn't offered, whatever the session says. $web_root is the
     * installation's base path, WEB_ROOT when it's left out, for the "No fee" cell's Add Fee link.
     */
    public function __construct(array $settings, array $fields, $hosting_available = null, $web_root = null)
    {
        $this->settings = $settings;
        $this->web_root = $web_root ?? (defined('WEB_ROOT') ? WEB_ROOT : '');
        $this->layout = new Layout();
        $this->currency = new Currency();

        $columns = array(array('key' => 'domain', 'title' => _('Domain'), 'sort' => array('d.domain')));
        $titles = array('expiry' => _('Expiry'),
            'fee' => _('Fee') . ' (' . ($settings['s_default_currency'] ?? '') . ')',
            'tld' => _('TLD'), 'registrar' => _('Registrar'), 'account' => _('Account'), 'dns' => _('DNS'),
            // TRANSLATORS: A Domains list column heading: the hosting services each domain uses
            'ip' => _('IP'), 'service' => _('Hosting Services'), 'category' => _('Category'), 'owner' => _('Owner'),
            'lock' => _('Transfer Lock'), 'live_dns' => _('Live DNS'), 'health' => _('Health'), 'for_sale' => _('For Sale'),
            'asking_price' => _('Asking Price') . ' (' . ($settings['s_default_currency'] ?? '') . ')',
            'min_offer' => _('Minimum Offer') . ' (' . ($settings['s_default_currency'] ?? '') . ')',
            'listed_on' => _('Listed On'), 'offers' => _('Offers'),
            'highest_offer' => _('Highest Offer') . ' (' . ($settings['s_default_currency'] ?? '') . ')',
            'latest_offer' => _('Latest Offer'), 'renewal_decision' => _('Renewal Decision'));
        foreach (self::OPTIONAL as $key => $optional) {
            if (($settings[$optional[0]] ?? '') == '1') {
                // The Transfer Lock column's columns come with the 4.27.0 database update, whatever the session says
                if ($key === 'lock' && !DomainStatus::isAvailable()) continue;
                // The Hosting Services column needs the 5.0.0 database update's link table (domain_hosting_services)
                if ($key === 'service' && !($hosting_available ?? self::hostingAvailable())) continue;
                // The Live DNS column's table comes with the 4.27.0 database update
                if ($key === 'live_dns' && !LiveDns::isAvailable()) continue;
                // The Health column comes with the 5.01.0 database update. It sorts by severity, then by the list's usual
                // tie-breakers, and with every check turned off it stays, showing a dash (sorted by domain).
                if ($key === 'health') {
                    if (!DomainHealth::isAvailable()) continue;
                    $optional[1] = array(DomainHealth::listSort());
                }
                // The for-sale columns come with the 5.01.0 database update
                if (in_array($key, array('for_sale', 'asking_price', 'min_offer', 'listed_on'), true)) {
                    if (!self::forSaleAvailable()) continue;
                    if ($key === 'asking_price' || $key === 'min_offer') {
                        // Written for no user's rates until useSortUser() names the user (only the list's endpoint sorts)
                        $optional[1] = DomainInvesting::priceSort($key, 0);
                    }
                }
                // The offers log's columns come with it (see DomainOffers::isAvailable())
                if (in_array($key, self::OFFER_COLUMNS, true)) {
                    if (!self::offersAvailable()) continue;
                    // Written for no user's rates until useSortUser() names the user (only the list's endpoint sorts)
                    if ($key === 'highest_offer') $optional[1] = DomainOffers::highestSort(0);
                }
                // The Renewal Decision column comes with Renew or Drop's columns
                if ($key === 'renewal_decision') {
                    if (!self::decisionAvailable()) continue;
                    $optional[1] = array(RenewalDecision::currentSql('d'));
                }
                $columns[] = array('key' => $key, 'title' => $titles[$key], 'sort' => $optional[1]);
            }
        }

        $this->columns = $this->withCustomFields($columns, $settings['s_cdf_data'] ?? array(), $fields);
    }

    // The offers log's columns (see DomainOffers)
    const OFFER_COLUMNS = array('offers', 'highest_offer', 'latest_offer');

    // The price and Highest Offer columns' sorts, written for the user whose rates convert them (see
    // DomainInvesting::priceSort() and DomainOffers::highestSort()). The list's endpoint calls it before sortMap(), since
    // the session copy doesn't carry the user.
    public function useSortUser($user_id)
    {
        foreach ($this->columns as $index => $column) {
            if ($column['key'] === 'asking_price' || $column['key'] === 'min_offer') {
                $this->columns[$index]['sort'] = DomainInvesting::priceSort($column['key'], (int) $user_id);
            }
            if ($column['key'] === 'highest_offer') $this->columns[$index]['sort'] = DomainOffers::highestSort((int) $user_id);
        }
        return $this;
    }

    // Whether any of the offers log's columns is shown, so the list reads their values (see DomainList::withOffers())
    public function hasOfferColumns()
    {
        return array_intersect(self::OFFER_COLUMNS, array_column($this->columns, 'key')) !== array();
    }

    // Whether the shared database has the offers log (a database that can't be asked counts as no)
    protected static function offersAvailable()
    {
        try {
            return DomainOffers::isAvailable();
        } catch (\Throwable $e) {
            return false;
        }
    }

    // Whether the shared database has Renew or Drop's columns (a database that can't be asked counts as no)
    protected static function decisionAvailable()
    {
        try {
            return RenewalDecision::isAvailable();
        } catch (\Throwable $e) {
            return false;
        }
    }

    // Whether the shared database has the for-sale columns (a database that can't be asked counts as no)
    protected static function forSaleAvailable()
    {
        try {
            return DomainInvesting::isAvailable();
        } catch (\Throwable $e) {
            return false;
        }
    }

    // Whether the shared database has hosting links (a database that can't be asked counts as no)
    protected static function hostingAvailable()
    {
        try {
            return DomainHostingLinks::isAvailable();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /*
     * The search box's expressions for the visible columns, following what each cell shows: 'lower' ones are compared
     * with the word in lowercase (the domain and TLD, which are stored in lowercase in case-sensitive columns), 'typed'
     * ones with the word as typed (the expiry date, and text, date, and time stamp custom fields, with the empty
     * placeholder dates left out), and 'encoded' ones with the word HTML-encoded, as asset names are stored. The domain
     * also matches the word's stored IDN form (see DomainList::searchSql()).
     */
    public function searchExpressions()
    {
        $lower = array('d.domain');
        $typed = array();
        $encoded = array();
        $exists = array();

        foreach ($this->columns as $column) {
            switch ($column['key']) {
                case 'expiry': $typed[] = 'CAST(d.expiry_date AS CHAR)'; break;
                case 'tld': $lower[] = 'd.tld'; break;
                case 'registrar': $encoded[] = 'r.name'; break;
                case 'account': $encoded[] = "CONCAT(r.name, ', ', o.name, ' (', ra.username, ')')"; break;
                case 'dns': $encoded[] = 'dns.name'; break;
                case 'ip': $encoded[] = "CONCAT(ip.name, ' (', ip.ip, ')')"; break;
                // Any of a domain's services, as a positive EXISTS: an excluded word negates the whole group, so a domain
                // with no services isn't hidden by one, and one on Mail Host is hidden by "!mail"
                case 'service': $exists[] = self::SERVICE_SEARCH; break;
                case 'listed_on': $exists[] = DomainInvesting::LISTED_SEARCH; break;
                case 'category': $encoded[] = 'cat.name'; break;
                case 'owner': $encoded[] = 'o.name'; break;
                default:
                    if (isset($column['field'])) $typed = $this->customFieldSearch($column, $typed);
            }
        }

        return array('lower' => $lower, 'typed' => $typed, 'encoded' => $encoded, 'exists' => $exists);
    }

    // The status icons a domain can show before its name (Layout::statusBadge()), by its active code: code,
    // description, colour, and icon. The list's legend (Layout::statusLegend()) shows the same.
    public static function statusBadges()
    {
        return array(
            '0' => array('x', _('Inactive Domain'), 'secondary', 'bi-pause-circle'),
            '2' => array(_('Pending Transfer Characters'), _('Pending (Transfer)'), 'warning', 'bi-arrow-left-right'),
            '3' => array(_('Pending Renewal Characters'), _('Pending (Renewal)'), 'warning', 'bi-arrow-repeat'),
            '4' => array(_('Pending Other Characters'), _('Pending (Other)'), 'warning', 'bi-three-dots'),
            '5' => array(_('Pending Registration Characters'), _('Pending (Registration)'), 'warning', 'bi-plus-circle'),
            '10' => array(_('Pending Sold Characters'), _('Sold'), 'success', 'bi-tag'));
    }

    // The privacy icon shown after a domain's name, and in the list's legend
    public static function privacyBadge()
    {
        return array(_('Private WHOIS Characters'), _('Privacy Enabled'), 'muted', 'bi-shield-lock-fill');
    }

    // Every icon a domain's cell can show, for the list's legend: its statuses, privacy, and the registry's problems
    public static function legendBadges()
    {
        return array_merge(array_values(self::statusBadges()), array(self::privacyBadge()),
            array_values(DomainStatus::problemBadgeList()));
    }

    // A row's cell for one column. $today is the date past which a live domain's expiry is marked.
    protected function cell(array $column, $row, $today)
    {
        $layout = $this->layout;
        $s = $this->settings;

        switch ($column['key']) {

            case 'domain':
                $html = '';
                $badges = self::statusBadges();
                if (isset($badges[(string) $row->active])) {
                    $badge = $badges[(string) $row->active];
                    $html .= $layout->statusBadge($badge[0], $badge[1], $badge[2], $badge[3]) . '&nbsp;';
                }
                $html .= '<a href="edit.php?did=' . $row->id . '">' . $row->domain . '</a>';
                if ($row->privacy == '1') {
                    $html .= '&nbsp;' . $layout->statusBadge(...self::privacyBadge());
                }
                // On Hold, Being Deleted, or Being Restored at the registry, whether or not the Transfer Lock column is on
                if (isset($row->ds1_epp_status)) $html .= DomainStatus::problemBadges($row);
                return $html;

            case 'expiry':
                $expired = '';
                if (!in_array($row->active, array('0', '10')) && $row->expiry_date < $today) {
                    $expired = ' class="domainmod-css-expired" data-bs-toggle="tooltip" data-bs-title="'
                        . htmlspecialchars(_('Expired'), ENT_QUOTES, 'UTF-8') . '" aria-label="' . $row->expiry_date . ', '
                        . htmlspecialchars(_('Expired'), ENT_QUOTES, 'UTF-8') . '"';
                }
                return '<a href="edit.php?did=' . $row->id . '"' . $expired . '>' . $row->expiry_date . '</a>';

            // The fee and TLD link to the domain's fee, except for read-only users, who can't edit it (as on the
            // Domain Fees report). A domain with no fee, or no conversion rate, can't be costed (see noCostCell()).
            case 'fee':
                if ($row->f_id === null || $row->conversion === null) return $this->noCostCell($row);
                $amount = $this->currency->format($row->total_cost * $row->conversion, $s['s_default_currency_symbol'],
                    $s['s_default_currency_symbol_order'], $s['s_default_currency_symbol_space']);
                if (($s['s_read_only'] ?? '') == '1') return htmlentities($amount, ENT_QUOTES, 'UTF-8');
                return '<a href="../assets/edit/registrar-fee.php?rid=' . $row->r_id . '&fee_id=' . $row->f_id . '">'
                    . htmlentities($amount, ENT_QUOTES, 'UTF-8') . '</a>';

            // A domain with no fee links to Add Fee instead, the same link as its "No fee" cell, so the TLD never points at
            // a fee that isn't there
            case 'tld':
                if (($s['s_read_only'] ?? '') == '1') return '<bdi dir="ltr">.' . $row->tld . '</bdi>';
                if ($row->f_id === null) {
                    return '<a href="' . htmlspecialchars($this->web_root . FeeStatus::addDomainFeeUrl($this->feeRow($row)), ENT_QUOTES, 'UTF-8')
                        . '"><bdi dir="ltr">.' . $row->tld . '</bdi></a>';
                }
                return '<a href="../assets/edit/registrar-fee.php?rid=' . $row->r_id . '&fee_id=' . $row->f_id
                    . '"><bdi dir="ltr">.' . $row->tld . '</bdi></a>';

            case 'registrar':
                return '<a href="../assets/edit/registrar.php?rid=' . $row->r_id . '">' . $row->registrar_name . '</a>';

            case 'account':
                return '<a href="../assets/edit/registrar.php?rid=' . $row->r_id . '">' . $row->registrar_name . '</a>, '
                    . '<a href="../assets/edit/account-owner.php?oid=' . $row->o_id . '">' . $row->owner_name . '</a> '
                    . '(<a href="../assets/edit/registrar-account.php?raid=' . $row->ra_id . '">' . substr($row->username, 0, 15)
                    . (strlen($row->username) >= 16 ? '...' : '') . '</a>)';

            case 'dns':
                return '<a href="../assets/edit/dns.php?dnsid=' . $row->dnsid . '">' . $row->dns_name . '</a>';

            case 'ip':
                return '<a href="../assets/edit/ip-address.php?ipid=' . $row->ipid . '">' . $row->ip_name . ' (' . $row->ip . ')</a>';

            // Each of the domain's services (DomainList::attachServices()), linked to its page, in name order, separated by
            // commas, and blank for a domain with none
            case 'service':
                $links = array();
                foreach ((array) ($row->service_names ?? array()) as $service) {
                    $links[] = '<a href="../hosting/edit.php?hsid=' . (int) $service['id'] . '">' . $service['name'] . '</a>';
                }
                return implode(', ', $links);

            case 'category':
                return '<a href="../assets/edit/category.php?pcid=' . $row->pcid . '">' . $row->category_name . '</a>';

            case 'owner':
                return '<a href="../assets/edit/account-owner.php?oid=' . $row->o_id . '">' . $row->owner_name . '</a>';

            case 'lock':
                return DomainStatus::listCell($row);

            case 'live_dns':
                return LiveDns::listCell($row);

            case 'health':
                return DomainHealth::listCell($row);

            case 'for_sale':
                return (int) ($row->for_sale ?? 0) === 1 ? htmlspecialchars(_('Yes'), ENT_QUOTES, 'UTF-8') : '';

            case 'asking_price':
            case 'min_offer':
                return $this->priceCell($row, $column['key']);

            // Each of the domain's listings (DomainInvesting::attachListings()), in marketplace name order, linked to the
            // listing when it has a URL (http or https, checked when it was saved), separated by commas
            case 'listed_on':
                $links = array();
                foreach ((array) ($row->listing_names ?? array()) as $listing) {
                    $links[] = DomainInvesting::listingLink($listing['name'], $listing['url']);
                }
                return implode(', ', $links);

            // The offers log's columns (DomainOffers::listSelect()): the number of offers and inquiries (blank for none),
            // the highest offer in the user's currency (or "No rate"), and the latest one's date
            case 'offers':
                return (int) ($row->offer_count ?? 0) > 0 ? number_format((int) $row->offer_count) : '';

            case 'highest_offer':
                return htmlspecialchars(DomainOffers::highestText($row->offer_rows ?? 0, $row->offer_highest ?? null, $s,
                    $this->currency), ENT_QUOTES, 'UTF-8');

            case 'latest_offer':
                return htmlspecialchars((string) ($row->offer_latest ?? ''), ENT_QUOTES, 'UTF-8');

            // The current decision as a badge (blank for Undecided), and a Sold or Expired domain's stored one, closed
            case 'renewal_decision':
                return RenewalDecision::badge((string) ($row->renewal_state ?? ''));

            default:
                return $this->customFieldCell($column['field'], $row);

        }
    }

    /*
     * A price cell (Asking Price or Minimum Offer): the price converted into the user's currency with their stored rate,
     * as the Fee column is, blank for no price, or "No rate" when its currency has no rate. A domain that isn't for sale
     * keeps its prices, shown muted.
     */
    protected function priceCell($row, $key)
    {
        $s = $this->settings;
        $price = (string) ($row->$key ?? '0.00');
        if (DomainInvesting::isZero($price)) return '';
        if ($row->sale_conversion === null) {
            $html = htmlspecialchars(_('No rate'), ENT_QUOTES, 'UTF-8');
        } else {
            $html = htmlentities($this->currency->format((float) $price * (float) $row->sale_conversion,
                $s['s_default_currency_symbol'], $s['s_default_currency_symbol_order'], $s['s_default_currency_symbol_space']),
                ENT_QUOTES, 'UTF-8');
        }
        return (int) ($row->for_sale ?? 0) === 1 ? $html : '<span class="text-body-secondary">' . $html . '</span>';
    }

    /*
     * The fee cell of a domain that can't be costed, as the Hosting Services list shows it (see
     * HostingListColumns::noCostCell()): "No fee" when it has no fee, linked to Add Fee for its registrar and TLD, or "No
     * rate" when the fee's currency has no conversion rate (or no longer exists), linked to the fee, as the cost is,
     * where its currency can be changed. Read-only users, who can't add or edit fees, get plain text.
     */
    protected function noCostCell($row)
    {
        $read_only = ($this->settings['s_read_only'] ?? '') == '1';
        if ($row->f_id !== null) {
            $text = htmlspecialchars(_('No rate'), ENT_QUOTES, 'UTF-8');
            if ($read_only) return $text;
            return '<a href="../assets/edit/registrar-fee.php?rid=' . $row->r_id . '&fee_id=' . $row->f_id . '">' . $text . '</a>';
        }
        $text = htmlspecialchars(_('No fee'), ENT_QUOTES, 'UTF-8');
        if ($read_only) return $text;
        return '<a href="' . htmlspecialchars($this->web_root . FeeStatus::addDomainFeeUrl($this->feeRow($row)), ENT_QUOTES, 'UTF-8') . '">'
            . $text . '</a>';
    }

    // A list row as FeeStatus::addDomainFeeUrl() reads it: the domain's own registrar (the one its fee is matched by) as
    // registrar_id, and the TLD
    protected function feeRow($row)
    {
        return (object) array('registrar_id' => $row->fee_registrar_id ?? $row->r_id, 'tld' => $row->tld);
    }

} //@formatter:on
