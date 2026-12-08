<?php
/**
 * /classes/DomainMOD/Enom.php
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

class Enom
{
    /*
     * AdvancedDomainSearch returns at most 100 domains a call, so the list is read a page at a time, each asked for
     * with the position after the rows returned so far as its StartPosition (the first domain is 1), until the list has
     * as many different domains as its TotalResults (or, when eNom gives none, until a page comes back with fewer than
     * this many)
     */
    const LIST_PAGE_SIZE = 100;
    // The most pages the list is read in (100,000 domains), so a list whose pages never end fails instead
    const MAX_PAGES = 1000;

    public $format;
    public $log;

    public function __construct()
    {
        $this->format = new Format();
        $this->log = new Log('class.enom');
    }

    // $start_position is where the domain list's page starts (1 for the first page)
    public function getApiUrl($account_username, $account_password, $domain, $command, $start_position = 1)
    {
        // eNom takes the name and TLD separately, both in punycode, so split the punycode form (not getTld(), which
        // returns the TLD in Unicode)
        $domain = Domain::forApi($domain);
        $domainclass = new Domain();
        $domain_part = $domainclass->getDomainPart($domain);
        $tld = strpos($domain, '.') !== false ? substr($domain, strpos($domain, '.') + 1) : '';

        $base_url = 'https://reseller.enom.com/interface.asp?command=';
        if ($command == 'domainlist') {
            // sorted by name, so the pages don't shift as expiry dates change while the list is read
            return $base_url . 'AdvancedDomainSearch&uid=' . rawurlencode($account_username) . '&pw=' . rawurlencode($account_password) . '&OrderBy=SLD&RecordsToReturn=' . self::LIST_PAGE_SIZE . '&StartPosition=' . (int) $start_position . '&ResponseType=XML';
        } elseif ($command == 'info') {
            return $base_url . 'GetDomainInfo&uid=' . rawurlencode($account_username) . '&pw=' . rawurlencode($account_password) . '&sld=' . $domain_part . '&tld=' . $tld . '&ResponseType=XML';
        } elseif ($command == 'privacy') {
            return $base_url . 'GetWPPSInfo&uid=' . rawurlencode($account_username) . '&pw=' . rawurlencode($account_password) . '&sld=' . $domain_part . '&tld=' . $tld . '&ResponseType=XML';
        } elseif ($command == 'autorenewal') {
            return $base_url . 'GetRenew&uid=' . rawurlencode($account_username) . '&pw=' . rawurlencode($account_password) . '&sld=' . $domain_part . '&tld=' . $tld . '&ResponseType=XML';
        } else {
            return _('Unable to build API URL');
        }
    }

    public function apiCall($full_url)
    {
        $handle = HttpClient::init($full_url);
        $result = HttpClient::exec($handle, 'eNom API');
        return $result;
    }

    public function getDomainList($account_username, $account_password)
    {
        $domain_list = array();
        $listed = array();
        $first_total = null;
        $read = 0;
        $pages = 0;

        do {

            $api_url = $this->getApiUrl($account_username, $account_password, '', 'domainlist', $read + 1);
            $api_results = $this->apiCall($api_url);
            $array_results = RegistrarResponse::parseXml($api_results);
            $error_count = RegistrarResponse::get($array_results, 0, 'ErrCount');
            $pages++;

            // confirm that the api call was successful
            if ($error_count !== '0' || !RegistrarResponse::isXmlContainer($array_results, 0, 'DomainSearch', 'Domains')) {

                $log_message = 'Unable to get domain list';
                $log_extra = array('Start Position' => $read + 1, 'Username' => $account_username, 'Password' => $this->format->obfusc($account_password));
                $this->log->error($log_message, $log_extra);

                // a failed call isn't an account with no domains, so the Domain Queue retries the list
                return array('', '');

            }

            $page = RegistrarResponse::toXmlList(RegistrarResponse::get($array_results, 0, 'DomainSearch', 'Domains', 'Domain'));
            $new_on_page = 0;
            $repeats_on_page = 0;

            foreach ($page as $item) {

                $sld = RegistrarResponse::text(RegistrarResponse::get($item, 'SLD'));
                $tld = RegistrarResponse::text(RegistrarResponse::get($item, 'TLD'));
                $domain = ($sld === '' || $tld === '') ? '' : $sld . '.' . $tld;
                if ($domain === '') {

                    $this->log->error('Unable to read a domain in the domain list');

                    // one unreadable record fails the whole list (it's retried), rather than finishing with domains missing
                    return array('', '');

                }
                // a domain that moves between pages while the list is read, in any spelling, is kept once
                $key = Domain::normalizeOrKeep($domain);
                if (isset($listed[$key])) {
                    $repeats_on_page++;
                    continue;
                }
                $listed[$key] = true;
                $domain_list[] = $domain;
                $new_on_page++;

            }

            $read += count($page);

            /*
             * The list ends once it has as many domains as the TotalResults eNom gives (a short page doesn't end it
             * early), or, with no TotalResults, on a page with fewer than LIST_PAGE_SIZE. A TotalResults that isn't a
             * whole number, or that a later page leaves out, can't say when the list ends.
             */
            $total = RegistrarResponse::get($array_results, 0, 'DomainSearch', 'TotalResults');
            $has_total = $total !== null;
            if (($has_total || $first_total !== null) && !ctype_digit(RegistrarResponse::text($total))) {

                $log_message = 'Unable to read the domain list\'s total';
                $log_extra = array('Start Position' => $read - count($page) + 1, 'Username' => $account_username, 'Password' => $this->format->obfusc($account_password));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            // a total that changes while the list is read means the pages may have shifted, so a domain could be missed
            if ($first_total !== null && (int) $total !== $first_total) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Total' => (int) $total, 'Earlier Total' => $first_total, 'Username' => $account_username, 'Password' => $this->format->obfusc($account_password));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            // more different domains than the total means the total is out of date, so the list can't say when it ends
            if ($has_total && count($domain_list) > (int) $total) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Total' => (int) $total, 'Domains' => count($domain_list), 'Username' => $account_username, 'Password' => $this->format->obfusc($account_password));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            /*
             * A domain sent again means the list may have changed while it was read, so another domain may have been
             * skipped. With a total, the count shows whether one was. Without one, there's no way to tell, so the list
             * fails (it's retried). A page with nothing new is left to the check below.
             */
            if (!$has_total && $repeats_on_page > 0 && $new_on_page > 0) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Start Position' => $read - count($page) + 1, 'Username' => $account_username, 'Password' => $this->format->obfusc($account_password));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            $first_total = $has_total ? (int) $total : null;
            $more = $has_total ? count($domain_list) < (int) $total : count($page) >= self::LIST_PAGE_SIZE;

            /*
             * A page with domains but none new means the StartPosition didn't move the list on, so asking again might never
             * end. A list that still needs more pages when an empty one comes back, or after MAX_PAGES pages, would end
             * with domains missing. Either way the list fails (it's retried) instead.
             */
            if (($new_on_page === 0 && ($more || $page)) || ($more && $pages >= static::MAX_PAGES)) {

                $log_message = 'Unable to get the next page of the domain list';
                $log_extra = array('Start Position' => $read + 1, 'Username' => $account_username, 'Password' => $this->format->obfusc($account_password));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }

        } while ($more);

        return array(count($domain_list), $domain_list);
    }

    public function getFullInfo($account_username, $account_password, $domain)
    {
        $expiration_date = '';
        $dns_servers = array();
        $privacy_status = '';
        $autorenewal_status = '';

        $api_url = $this->getApiUrl($account_username, $account_password, $domain, 'info');
        $api_results = $this->apiCall($api_url);
        $array_results = $this->convertToArray($api_results);

        // confirm that the api call was successful
        if (isset($array_results[0]['GetDomainInfo']['status']['expiration']) && isset($array_results[0]["GetDomainInfo"]["services"]["entry"][0]["configuration"]["dns"])) {

            // get expiration date
            $expiry_result = $array_results[0]['GetDomainInfo']['status']['expiration'];
            $expiration_date = $this->processExpiry($expiry_result);

            // get dns servers
            $dns_result = $array_results[0]["GetDomainInfo"]["services"]["entry"][0]["configuration"]["dns"];
            $dns_servers = $this->processDns($dns_result);

        } else {

            $log_message = 'Unable to get partial domain details';
            $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'Password' => $this->format->obfusc($account_password));
            $this->log->error($log_message, $log_extra);

        }

        // get privacy status
        $api_url = $this->getApiUrl($account_username, $account_password, $domain, 'privacy');
        $api_results = $this->apiCall($api_url);
        $array_results = $this->convertToArray($api_results);

        // confirm that the api call was successful
        if (isset($array_results[0]['GetWPPSInfo']['WPPSEnabled'])) {

            $privacy_result = $array_results[0]['GetWPPSInfo']['WPPSEnabled'];
            $privacy_status = $this->processPrivacy($privacy_result);

        } else {

            $log_message = 'Unable to get privacy status';
            $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'Password' => $this->format->obfusc($account_password));
            $this->log->error($log_message, $log_extra);

        }

        // get auto renewal status
        $api_url = $this->getApiUrl($account_username, $account_password, $domain, 'autorenewal');
        $api_results = $this->apiCall($api_url);
        $array_results = $this->convertToArray($api_results);

        // confirm that the api call was successful
        if (isset($array_results[0]["auto-renew"])) {

            $autorenewal_result = $array_results[0]["auto-renew"];
            $autorenewal_status = $this->processAutorenew($autorenewal_result);

        } else {

            $log_message = 'Unable to get auto renewal status';
            $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'Password' => $this->format->obfusc($account_password));
            $this->log->error($log_message, $log_extra);

        }

        return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);
    }

    public function convertToArray($api_result)
    {
        $xml = simplexml_load_string($api_result);
        $json = json_encode((array($xml)), true);
        return json_decode($json, true);
    }

    public function processExpiry($expiry_result)
    {
        return RegistrarResponse::expiryDate($expiry_result);
    }

    public function processDns($dns_result)
    {
        $dns_servers = array();
        if (!empty($dns_result)) {
            $dns_servers = array_filter($dns_result);
        } else {
            $dns_servers[0] = 'no.dns-servers.1';
            $dns_servers[1] = 'no.dns-servers.2';
        }
        return $dns_servers;
    }

    public function processPrivacy($privacy_result)
    {
        if ($privacy_result == '1') {
            $privacy_status = '1';
        } else {
            $privacy_status = '0';
        }
        return $privacy_status;
    }

    public function processAutorenew($autorenewal_result)
    {
        if ($autorenewal_result == '1') {
            $autorenewal_status = '1';
        } else {
            $autorenewal_status = '0';
        }
        return $autorenewal_status;
    }

} //@formatter:on
