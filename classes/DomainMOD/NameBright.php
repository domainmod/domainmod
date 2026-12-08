<?php
/**
 * /classes/DomainMOD/NameBright.php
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

class NameBright
{
    /*
     * GET rest/account/domains gives the domain list a page at a time ({ResultsTotal, CurrentPage, Domains}), so it's
     * read page by page until it has ResultsTotal domains (or, when NameBright gives no ResultsTotal, until a page
     * comes back empty). This many a page is asked for, but NameBright may send fewer (its current API gives the list
     * 10 a page by default), so a short page isn't taken as the end.
     */
    const LIST_PAGE_SIZE = 100;
    // The most pages the list is read in (100,000 domains at 10 a page), so a list whose pages never end fails instead
    const MAX_PAGES = 10000;

    public $format;
    public $log;

    public function __construct()
    {
        $this->format = new Format();
        $this->log = new Log('class.namebright');
    }

    // $page is the page of the domain list to ask for
    public function getApiUrl($account_username, $api_app_name, $api_secret, $command, $domain, $page = 1)
    {
        // registrar APIs take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $domain = Domain::forApi($domain);
        $base_url = 'https://api.namebright.com/';
        if ($command == 'accesstoken') {
            $full_url = $base_url . "auth/token";
            $post_fields = 'grant_type=client_credentials&client_id=' . urlencode($account_username) . ':' . urlencode($api_app_name) . '&client_secret=' . urlencode($api_secret);
        } elseif ($command == 'domainlist') {
            $full_url = $base_url . 'rest/account/domains?page=' . (int) $page . '&domainsPerPage=' . self::LIST_PAGE_SIZE;
            $post_fields = '';
        } elseif ($command == 'info') {
            $full_url = $base_url . "rest/account/domains/" . $domain;
            $post_fields = '';
        } elseif ($command == 'dns') {
            $full_url = $base_url . "rest/account/domains/" . $domain . "/nameservers";
            $post_fields = '';
        } else {
            return array(_('Unable to build API URL'), '');
        }

        return array($full_url, $post_fields);
    }

    public function apiCall($full_url, $post_fields, $access_token, $command)
    {
        if ($command == 'accesstoken') {

            $handle = HttpClient::init($full_url);
            // the body only: response headers before the JSON would stop the access token being read
            curl_setopt($handle, CURLOPT_HEADER, false);
            curl_setopt($handle, CURLOPT_HTTPHEADER, array('Content-Type: application/x-www-form-urlencoded'));
            curl_setopt($handle, CURLOPT_POST, true);
            curl_setopt($handle, CURLOPT_POSTFIELDS, $post_fields);
            $result = HttpClient::exec($handle, 'NameBright API');

        } else {

            $handle = HttpClient::init($full_url);
            curl_setopt($handle, CURLOPT_HTTPHEADER, array(
                'Authorization: Bearer ' . $access_token,
                'Accept: application/json'));
            $result = HttpClient::exec($handle, 'NameBright API');

        }
        return $result;
    }

    public function getDomainList($account_username, $api_app_name, $api_secret)
    {
        $log_extra = array('Username' => $account_username, 'API App Name' => $api_app_name, 'API Secret' => $this->format->obfusc($api_secret));

        // get an access token
        list($api_url, $post_fields) = $this->getApiUrl($account_username, $api_app_name, $api_secret, 'accesstoken', '');
        $api_results = $this->apiCall($api_url, $post_fields, '', 'accesstoken');
        $access_token = RegistrarResponse::text(RegistrarResponse::get(RegistrarResponse::parseJson($api_results), 'access_token'));

        if ($access_token === '') {

            $log_message = 'Unable to get an access token for the domain list';
            $this->log->error($log_message, $log_extra);

            // a failed call isn't an account with no domains, so the Domain Queue retries the list
            return array('', '');

        }

        $domain_list = array();
        $listed = array();
        $first_total = null;
        $page_number = 0;

        do {

            $page_number++;
            list($api_url, $post_fields) = $this->getApiUrl($account_username, $api_app_name, $api_secret, 'domainlist', '', $page_number);
            $api_results = $this->apiCall($api_url, '', $access_token, 'domainlist');
            $array_results = RegistrarResponse::parseJson($api_results);

            if (!RegistrarResponse::isJsonListAt($api_results, 'Domains')) {

                $log_message = 'Unable to get domain list';
                $this->log->error($log_message, $log_extra + array('Page' => $page_number));

                return array('', '');

            }

            $page = RegistrarResponse::toList(RegistrarResponse::get($array_results, 'Domains'));
            $new_on_page = 0;
            $repeats_on_page = 0;

            foreach ($page as $domain) {

                $name = RegistrarResponse::text(RegistrarResponse::get($domain, 'DomainName'));
                if ($name === '') {

                    $this->log->error('Unable to read a domain in the domain list');

                    // one unreadable record fails the whole list (it's retried), rather than finishing with domains missing
                    return array('', '');

                }
                // a domain that moves between pages while the list is read, in any spelling, is kept once
                $key = Domain::normalizeOrKeep($name);
                if (isset($listed[$key])) {
                    $repeats_on_page++;
                    continue;
                }
                $listed[$key] = true;
                $domain_list[] = $name;
                $new_on_page++;

            }

            /*
             * The list ends once it has as many domains as NameBright says the account has (a short page doesn't end it
             * early), or, with no ResultsTotal, on an empty page. A ResultsTotal that's there (even as null) but isn't a
             * whole number, or that a later page leaves out, can't say when the list ends.
             */
            $has_total = array_key_exists('ResultsTotal', $array_results);
            $total = $has_total ? $array_results['ResultsTotal'] : null;
            if (($has_total || $first_total !== null) && !(is_int($total) && $total >= 0)) {

                $log_message = 'Unable to read the domain list\'s total';
                $this->log->error($log_message, $log_extra + array('Page' => $page_number));
                return array('', '');

            }
            // a total that changes while the list is read means the pages may have shifted, so a domain could be missed
            if ($first_total !== null && (int) $total !== $first_total) {

                $log_message = 'The domain list changed while it was read';
                $this->log->error($log_message, $log_extra + array('Total' => (int) $total, 'Earlier Total' => $first_total));
                return array('', '');

            }
            // more different domains than the total means the total is out of date, so the list can't say when it ends
            if ($has_total && count($domain_list) > (int) $total) {

                $log_message = 'The domain list changed while it was read';
                $this->log->error($log_message, $log_extra + array('Total' => (int) $total, 'Domains' => count($domain_list)));
                return array('', '');

            }
            /*
             * A domain sent again means the list may have changed while it was read, so another domain may have been
             * skipped. With a total, the count shows whether one was. Without one, there's no way to tell, so the list
             * fails (it's retried). A page with nothing new is left to the check below.
             */
            if (!$has_total && $repeats_on_page > 0 && $new_on_page > 0) {

                $log_message = 'The domain list changed while it was read';
                $this->log->error($log_message, $log_extra + array('Page' => $page_number));
                return array('', '');

            }
            $first_total = $has_total ? (int) $total : null;
            $more = $has_total ? count($domain_list) < $total : (bool) $page;

            /*
             * A page with domains but none new means the page number didn't move the list on, so asking again might never
             * end. A list that still needs more pages when an empty one comes back, or after MAX_PAGES pages, would end
             * with domains missing. Either way the list fails (it's retried) instead.
             */
            if (($new_on_page === 0 && ($more || $page)) || ($more && $page_number >= static::MAX_PAGES)) {

                $log_message = 'Unable to get the next page of the domain list';
                $this->log->error($log_message, $log_extra + array('Page' => $page_number));
                return array('', '');

            }

        } while ($more);

        return array(count($domain_list), $domain_list);
    }

    public function getFullInfo($account_username, $api_app_name, $api_secret, $domain)
    {
        $expiration_date = '';
        $dns_servers = array();
        $privacy_status = '';
        $autorenewal_status = '';

        // get an access token
        list($api_url, $post_fields) = $this->getApiUrl($account_username, $api_app_name, $api_secret, 'accesstoken', '');
        $api_results = $this->apiCall($api_url, $post_fields, '', 'accesstoken');
        $array_results = $this->convertToArray($api_results);
        $access_token = $array_results['access_token'];

        list($api_url, $post_fields) = $this->getApiUrl($account_username, $api_app_name, $api_secret, 'info', $domain);
        $api_results = $this->apiCall($api_url, '', $access_token, 'info');
        $array_results = $this->convertToArray($api_results);

        // confirm that the api call was successful
        if (isset($array_results["DomainName"])) {

            // get expiration date
            $expiration_date = substr($array_results['ExpirationDate'], 0, 10);

            // get privacy status
            $privacy_result = (string) $array_results['WhoIsPrivacy'];
            $privacy_status = $this->processPrivacy($privacy_result);

            // get auto renewal status
            $autorenewal_result = (string) $array_results['AutoRenew'];
            $autorenewal_status = $this->processAutorenew($autorenewal_result);

        } else {

            $log_message = 'Unable to get partial domain details';
            $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'API App Name' => $api_app_name, 'API Secret' => $this->format->obfusc($api_secret));
            $this->log->error($log_message, $log_extra);

        }

        // get dns servers
        list($api_url, $post_fields) = $this->getApiUrl($account_username, $api_app_name, $api_secret, 'dns', $domain);
        $api_results = $this->apiCall($api_url, '', $access_token, 'dns');
        $array_results = $this->convertToArray($api_results);

        // confirm that the api call was successful
        if (isset($array_results["DomainName"])) {

            $dns_result = $array_results['NameServers'];
            $dns_servers = $this->processDns($dns_result);

        } else {

            $log_message = 'Unable to get DNS servers';
            $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'API App Name' => $api_app_name, 'API Secret' => $this->format->obfusc($api_secret));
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
