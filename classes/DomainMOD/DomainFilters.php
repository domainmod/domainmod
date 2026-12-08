<?php
/**
 * /classes/DomainMOD/DomainFilters.php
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
 * The Domains list's filters with a fixed list of choices about the domain itself: Auto-Renewal, WHOIS Privacy, SSL
 * Certificate, Refresh Status, For Sale, Offers, and Renewal Decision. Each one's values, labels, and SQL condition are here, so the list, its filter menus,
 * its data endpoint, and Export can't differ. (Registry Status and Live DNS have their own classes.)
 */
class DomainFilters
{
    // Each filter's values (request key => values). They're names rather than 0 and 1, so Off isn't taken for no filter.
    const FILTERS = array(
        'autorenew' => array('on', 'off'),
        'privacy' => array('on', 'off'),
        'sslcert' => array('live', 'none'),
        'refresh' => array('ok', 'failing', 'never'),
        'forsale' => array('yes', 'no'),
        'offers' => array('any', 'open', 'none'),
        'decision' => array(RenewalDecision::STATE_RENEW, RenewalDecision::STATE_DROP, RenewalDecision::STATE_UNDECIDED,
            RenewalDecision::STATE_MOVED));

    // Where the Refresh Status condition reads its rows
    const REFRESH_TABLE = 'FROM domain_refresh_status AS frs';

    // Each filter's name
    public static function name($key)
    {
        switch ($key) {
            case 'autorenew': return _('Auto-Renewal');
            case 'privacy': return _('WHOIS Privacy');
            case 'sslcert': return _('SSL Certificate');
            case 'forsale': return _('For Sale');
            case 'offers': return _('Offers');
            case 'decision': return _('Renewal Decision');
            default: return _('Refresh Status');
        }
    }

    // A filter's choices, value => label, in the order its menu lists them
    public static function filterChoices($key)
    {
        switch ($key) {
            case 'autorenew':
            case 'privacy':
                return array('on' => _('On'), 'off' => _('Off'));
            case 'sslcert':
                return array('live' => _('Has a Live Certificate'), 'none' => _('No Live Certificate'));
            case 'forsale':
                return array('yes' => _('For Sale'), 'no' => _('Not for Sale'));
            case 'decision':
                return RenewalDecision::filterChoices();
            case 'offers':
                return array('any' => _('Any Offers or Inquiries'), 'open' => _('Open Offers or Inquiries'),
                    'none' => _('No Offers or Inquiries'));
            default:
                // TRANSLATORS: A Refresh Status filter choice: the domains whose last refresh went well
                return array('ok' => _('OK'), 'failing' => _('Failing'), 'never' => _('Never Refreshed'));
        }
    }

    /*
     * Whether the database has what a filter reads. Refresh Status reads the Refresh Domains task's table, which comes
     * with the 4.27.0 database update, For Sale reads domains.for_sale, which comes with the 5.01.0 one (see
     * DomainInvesting), and the others read columns every version has.
     */
    public static function isAvailable($key, $pdo = null)
    {
        if ($key === 'forsale') return DomainInvesting::isAvailable($pdo);
        // Offers reads domain_offers, which comes with the 5.01.0 update's offers log (see DomainOffers::isAvailable())
        if ($key === 'offers') return DomainOffers::isAvailable($pdo);
        // Renewal Decision reads Renew or Drop's columns (see RenewalDecision::isAvailable())
        if ($key === 'decision') return RenewalDecision::isAvailable($pdo);
        return $key !== 'refresh' || DomainRefresh::scheduleAvailable($pdo);
    }

    // A filter's value as the list uses it: one of its values, or '' (no filter) for anything else, or for any value
    // before the database has what it reads
    public static function normalize($key, $value)
    {
        if (!is_string($value) || !in_array($value, self::FILTERS[$key] ?? array(), true)) return '';
        return self::isAvailable($key) ? $value : '';
    }

    /*
     * A filter's SQL condition, starting with " AND ", or '' for no filter, written on the domains table alone (as d). The
     * certificates are matched with the SSL Certificates list's live statuses. A domain has at most one refresh row, and
     * last_success holds the unset time until its first success, so the three Refresh Status choices hold every domain
     * once. raw.php looks for the refresh table by the text REFRESH_TABLE.
     */
    public static function condition($key, $value)
    {
        if (!is_string($value) || !in_array($value, self::FILTERS[$key] ?? array(), true)) return '';

        switch ($key) {

            case 'autorenew':
            case 'privacy':
                // Off is anything but 1, as the domain's edit page shows the switch
                return " AND d." . $key . ($value === 'on' ? " = '1' " : " <> '1' ");

            case 'sslcert':
                return " AND " . ($value === 'none' ? 'NOT ' : '') . "EXISTS (SELECT 1 FROM ssl_certs AS fsc"
                    . " WHERE fsc.domain_id = d.id AND fsc.active IN " . SslList::LIVE_STATUSES . ") ";

            case 'forsale':
                // Not for sale is anything but 1, as the domain's edit page shows the switch
                return " AND d.for_sale" . ($value === 'yes' ? " = '1' " : " <> '1' ");

            case 'decision':
                // The current decision by RenewalDecision's one rule, so a Sold or Expired domain matches no choice
                return " AND " . RenewalDecision::currentSql('d') . " = '" . $value . "' ";

            case 'offers':
                // Open is an outcome of Open or Countered, still being talked about (see DomainOffers::OPEN_OUTCOMES)
                if ($value === 'open') return " AND " . DomainOffers::FILTER_OPEN . " ";
                return " AND " . ($value === 'none' ? 'NOT ' : '') . DomainOffers::FILTER_ANY . " ";

            default:
                $row = "EXISTS (SELECT 1 " . self::REFRESH_TABLE . " WHERE frs.domain_id = d.id AND ";
                $succeeded = "frs.last_success > '" . DomainRefreshSchedule::UNSET_TIME . "'";
                if ($value === 'failing') return " AND " . $row . "frs.failures > 0) ";
                if ($value === 'ok') return " AND " . $row . "frs.failures = 0 AND " . $succeeded . ") ";
                return " AND NOT " . $row . "(frs.failures > 0 OR " . $succeeded . ")) ";

        }
    }

} //@formatter:on
