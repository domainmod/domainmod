<?php
/**
 * /classes/DomainMOD/DnSimple.php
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

class DnSimple
{
    /*
     * GET /v2/:account/domains is paginated (30 domains a page unless asked for more, and at most 100), so the list is
     * read a page at a time, until it has as many domains as the pagination object's total_entries (or, when DNSimple
     * leaves the pagination key out, until a page comes back with fewer than this many)
     */
    const LIST_PAGE_SIZE = 100;
    // The most pages the list is read in (100,000 domains), so a list whose pages never end fails instead
    const MAX_PAGES = 1000;

    public $format;
    public $log;

    public function __construct()
    {
        $this->format = new Format();
        $this->log = new Log('class.dnsimple');
    }

    // $page is the page of the domain list to ask for
    public function getApiUrl($account_id, $command, $domain, $page = 1)
    {
        // registrar APIs take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $domain = Domain::forApi($domain);
        $base_url = 'https://api.dnsimple.com/v2/';
        if ($command == 'accountid') {
            return $base_url . 'whoami';
        } elseif ($command == 'domainlist') {
            return $base_url . $account_id . '/domains?per_page=' . self::LIST_PAGE_SIZE . '&page=' . (int) $page . '&sort=name:asc';
        } elseif ($command == 'info') {
            return $base_url . $account_id . '/domains/' . $domain;
        } elseif ($command == 'dns') {
            return $base_url . $account_id . '/registrar/domains/' . $domain . '/delegation';
        } else {
            return _('Unable to build API URL');
        }
    }

    public function apiCall($api_key, $full_url)
    {
        $handle = HttpClient::init($full_url);
        curl_setopt($handle, CURLOPT_HTTPHEADER, array(
            'Authorization: Bearer ' . $api_key,
            'Accept: application/json'));
        $result = HttpClient::exec($handle, 'DNSimple API');
        return $result;
    }

    public function getDomainList($api_key, $account_id)
    {
        $domain_list = array();
        $listed = array();
        $first_total = null;
        $page_number = 0;

        do {

            $page_number++;
            $api_url = $this->getApiUrl($account_id, 'domainlist', '', $page_number);
            $api_results = $this->apiCall($api_key, $api_url);
            $array_results = RegistrarResponse::parseJson($api_results);

            // confirm that the api call was successful
            if (!(RegistrarResponse::isJsonListAt($api_results, 'data'))) {

                $log_message = 'Unable to get domain list';
                $log_extra = array('Page' => $page_number, 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
                $this->log->error($log_message, $log_extra);

                // a failed call isn't an account with no domains, so the Domain Queue retries the list
                return array('', '');

            }

            $page = RegistrarResponse::toList(RegistrarResponse::get($array_results, 'data'));
            $new_on_page = 0;
            $repeats_on_page = 0;

            foreach ($page as $item) {

                $domain = RegistrarResponse::text(RegistrarResponse::get($item, 'name'));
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

            /*
             * The list ends once it has as many domains as DNSimple's total_entries (a short page doesn't end it early),
             * or, with the pagination key left out, on a page with fewer than LIST_PAGE_SIZE. A pagination that's there (even as
             * null) without a total_entries that's a whole number, or a later page that leaves it out, can't say when the
             * list ends.
             */
            $has_total = is_array($array_results) && array_key_exists('pagination', $array_results);
            $pagination = $has_total ? $array_results['pagination'] : null;
            $total = is_array($pagination) && array_key_exists('total_entries', $pagination) ? $pagination['total_entries'] : null;
            if (($has_total || $first_total !== null) && !(is_int($total) && $total >= 0)) {

                $log_message = 'Unable to read the domain list\'s total';
                $log_extra = array('Page' => $page_number, 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            // a total that changes while the list is read means the pages may have shifted, so a domain could be missed
            if ($first_total !== null && (int) $total !== $first_total) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Total' => (int) $total, 'Earlier Total' => $first_total, 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            // more different domains than the total means the total is out of date, so the list can't say when it ends
            if ($has_total && count($domain_list) > (int) $total) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Total' => (int) $total, 'Domains' => count($domain_list), 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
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
                $log_extra = array('Page' => $page_number, 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            $first_total = $has_total ? (int) $total : null;
            $more = $has_total ? count($domain_list) < $total : count($page) >= self::LIST_PAGE_SIZE;

            /*
             * A page with domains but none new means the page number didn't move the list on, so asking again might never
             * end. A list that still needs more pages when an empty one comes back, or after MAX_PAGES pages, would end
             * with domains missing. Either way the list fails (it's retried) instead.
             */
            if (($new_on_page === 0 && ($more || $page)) || ($more && $page_number >= static::MAX_PAGES)) {

                $log_message = 'Unable to get the next page of the domain list';
                $log_extra = array('Page' => $page_number, 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }

        } while ($more);

        return array(count($domain_list), $domain_list);
    }

    public function getFullInfo($api_key, $account_id, $domain)
    {
        $expiration_date = '';
        $dns_servers = array();
        $privacy_status = '';
        $autorenewal_status = '';

        $api_url = $this->getApiUrl($account_id, 'info', $domain);
        $api_results = $this->apiCall($api_key, $api_url);
        $array_results = $this->convertToArray($api_results);

        // confirm that the api call was successful
        if (isset($array_results['data']['name'])) {

            // get expiration date
            $expiration_date = $array_results['data']['expires_on'];

            // Privacy and auto renewal come from the domain's details, before they're replaced by the name server
            // response below (which only lists the name servers). A missing value stays blank rather than becoming
            // "off", so the Domain Queue and the refresh don't save a value DNSimple didn't report.
            $privacy_result = $array_results['data']['private_whois'] ?? null;
            $privacy_status = is_bool($privacy_result) ? $this->processPrivacy($privacy_result) : '';
            $autorenewal_result = $array_results['data']['auto_renew'] ?? null;
            $autorenewal_status = is_bool($autorenewal_result) ? $this->processAutorenew($autorenewal_result) : '';

            // get dns servers
            $api_url = $this->getApiUrl($account_id, 'dns', $domain);
            $api_results = $this->apiCall($api_key, $api_url);
            $array_results = $this->convertToArray($api_results);
            $dns_servers = $this->processDns($array_results['data']);

        } else {

            $log_message = 'Unable to get domain details';
            $log_extra = array('Domain' => $domain, 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
            $this->log->error($log_message, $log_extra);

        }

        return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);
    }

    public function convertToArray($api_result)
    {
        return json_decode($api_result, true);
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
        if ($privacy_result == 'true') {
            $privacy_status = '1';
        } else {
            $privacy_status = '0';
        }
        return $privacy_status;
    }

    public function processAutorenew($autorenewal_result)
    {
        if ($autorenewal_result == 'true') {
            $autorenewal_status = '1';
        } else {
            $autorenewal_status = '0';
        }
        return $autorenewal_status;
    }

} //@formatter:on
