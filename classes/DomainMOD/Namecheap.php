<?php
/**
 * /classes/DomainMOD/Namecheap.php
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

class Namecheap
{
    /*
     * namecheap.domains.getList returns at most 100 domains a call, so the list is read a page at a time (Page, the
     * first is 1), until the list has as many different domains as the TotalItems in its Paging (or, when Namecheap
     * gives none, until a page comes back with fewer than this many)
     */
    const LIST_PAGE_SIZE = 100;
    // The most pages the list is read in (100,000 domains), so a list whose pages never end fails instead
    const MAX_PAGES = 1000;
    // The auto renewal search's page size (see getFullInfo()), and the most pages it reads, so an answer that never
    // ends can't keep the queue waiting
    const SEARCH_PAGE_SIZE = 100;
    const SEARCH_MAX_PAGES = 20;

    public $format;
    public $log;
    // Namecheap's own error message from the last failed call to getDomainList() or getFullInfo(), with the API key
    // masked ('' when the last call worked, or when Namecheap gave no message, such as when it couldn't be reached)
    public $last_error = '';

    public function __construct()
    {
        $this->format = new Format();
        $this->log = new Log('class.namecheap');
    }

    public function getApiUrl($api_key, $command, $domain, $account_username, $api_ip_address, $page_number)
    {
        // registrar APIs take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $domain = Domain::forApi($domain);
        $base_url = 'https://api.namecheap.com/xml.response?&ApiUser=' . rawurlencode($account_username) . '&ApiKey=' . rawurlencode($api_key) . '&UserName=' . rawurlencode($account_username);
        if ($command == 'domainlist') {
            return $base_url . '&Command=namecheap.domains.getList&ClientIp=' . $api_ip_address . '&PageSize=' . self::LIST_PAGE_SIZE . '&Page=' . $page_number;
        } elseif ($command == 'info') {
            return $base_url . '&Command=namecheap.domains.getinfo&ClientIp=' . $api_ip_address . '&DomainName=' . $domain;
        } elseif ($command == 'autorenewal') {
            return $base_url . '&Command=namecheap.domains.getList&SearchTerm=' . $domain . '&ClientIp=' . $api_ip_address . '&PageSize=' . self::SEARCH_PAGE_SIZE . '&Page=' . ($page_number === '' ? 1 : $page_number);
        } else {
            return 'Unable to build API URL';
        }
    }

    public function apiCall($full_url)
    {
        $handle = HttpClient::init($full_url);
        $result = HttpClient::exec($handle, 'Namecheap API');
        return $result;
    }

    public function getDomainList($account_username, $api_key, $api_ip_address)
    {
        $domain_list = array();
        $listed = array();
        $first_total = null;
        $page_count = 0;
        $this->last_error = '';

        do {

            $page_count++;
            $api_url = $this->getApiUrl($api_key, 'domainlist', '', $account_username, $api_ip_address, $page_count);
            $api_results = $this->apiCall($api_url);
            $array_results = RegistrarResponse::parseXml($api_results);

            // confirm that the api call was successful (a failure on any page fails the whole list, so the Domain
            // Queue retries it rather than finishing with only the pages read so far)
            if (RegistrarResponse::get($array_results, 0, '@attributes', 'Status') !== 'OK'
                || !is_array(RegistrarResponse::get($array_results, 0, 'CommandResponse', 'DomainGetListResult'))) {

                $this->last_error = $this->errorMessage($api_results, $api_key);

                $log_message = 'Unable to get domain list';
                $log_extra = array('Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'IP Address' => $api_ip_address, 'Page' => $page_count, 'Error' => $this->last_error);
                $this->log->error($log_message, $log_extra);

                return array('', '');

            }

            $page = RegistrarResponse::toXmlList(RegistrarResponse::get($array_results, 0, 'CommandResponse', 'DomainGetListResult', 'Domain'));
            $new_on_page = 0;
            $repeats_on_page = 0;

            foreach ($page as $domain) {

                $name = RegistrarResponse::text(RegistrarResponse::get($domain, '@attributes', 'Name'));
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
             * The list ends once it has as many domains as the TotalItems Namecheap gives (a short page doesn't end it
             * early), or, with no Paging, on a page with fewer than LIST_PAGE_SIZE. A Paging whose CurrentPage isn't
             * the page asked for can't be counted as that page, and a TotalItems that's missing from the Paging, isn't
             * a whole number, or that a later page leaves out, can't say when the list ends.
             */
            $paging = RegistrarResponse::get($array_results, 0, 'CommandResponse', 'Paging');
            $has_total = $paging !== null;
            $current_page = trim(RegistrarResponse::text(RegistrarResponse::get($paging, 'CurrentPage')));
            if ($has_total && $current_page !== (string) $page_count) {

                $log_message = 'Unable to get the next page of the domain list';
                $log_extra = array('Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'IP Address' => $api_ip_address, 'Page' => $page_count);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            $total = trim(RegistrarResponse::text(RegistrarResponse::get($paging, 'TotalItems')));
            if (($has_total || $first_total !== null) && !ctype_digit($total)) {

                $log_message = 'Unable to read the domain list\'s total';
                $log_extra = array('Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'IP Address' => $api_ip_address, 'Page' => $page_count);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            // a total that changes while the list is read means the pages may have shifted, so a domain could be missed
            if ($first_total !== null && (int) $total !== $first_total) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Total' => (int) $total, 'Earlier Total' => $first_total, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'IP Address' => $api_ip_address);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            // more different domains than the total means the total is out of date, so the list can't say when it ends
            if ($has_total && count($domain_list) > (int) $total) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Total' => (int) $total, 'Domains' => count($domain_list), 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'IP Address' => $api_ip_address);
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
                $log_extra = array('Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'IP Address' => $api_ip_address, 'Page' => $page_count);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            $first_total = $has_total ? (int) $total : null;
            $more = $has_total ? count($domain_list) < (int) $total : count($page) >= self::LIST_PAGE_SIZE;

            /*
             * A page with domains but none new means the Page didn't move the list on, so asking again might never end.
             * A list that still needs more pages when an empty one comes back, or after MAX_PAGES pages, would end with
             * domains missing. Either way the list fails (it's retried) instead.
             */
            if (($new_on_page === 0 && ($more || $page)) || ($more && $page_count >= static::MAX_PAGES)) {

                $log_message = 'Unable to get the next page of the domain list';
                $log_extra = array('Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'IP Address' => $api_ip_address, 'Page' => $page_count);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }

        } while ($more);

        return array(count($domain_list), $domain_list);
    }

    public function getFullInfo($account_username, $api_key, $api_ip_address, $domain)
    {
        $expiration_date = '';
        $dns_servers = array();
        $privacy_status = '';
        $autorenewal_status = '';
        $this->last_error = '';

        $api_url = $this->getApiUrl($api_key, 'info', $domain, $account_username, $api_ip_address, '');
        $api_results = $this->apiCall($api_url);
        $array_results = RegistrarResponse::parseXml($api_results);

        // confirm that the api call was successful
        if (RegistrarResponse::get($array_results, 0, '@attributes', 'Status') === 'OK') {

            // get expiration date
            $expiration_date = $this->processExpiry($array_results[0]['CommandResponse']['DomainGetInfoResult']['DomainDetails']['ExpiredDate']);

            // get dns servers
            $dns_result = $array_results[0]['CommandResponse']['DomainGetInfoResult']['DnsDetails']['Nameserver'];
            $dns_servers = $this->processDns($dns_result);

            // get privacy status
            $privacy_result = $array_results[0]['CommandResponse']['DomainGetInfoResult']['Whoisguard']['@attributes']['Enabled'];
            $privacy_status = $this->processPrivacy($privacy_result);

        } else {

            $this->last_error = $this->errorMessage($api_results, $api_key);

            $log_message = 'Unable to get partial domain details';
            $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'IP Address' => $api_ip_address, 'Error' => $this->last_error);
            $this->log->error($log_message, $log_extra);

        }

        // since the auto renewal status can only be retrieved through Namecheap's getList command, I have to re-run
        // a new command just for this. The search term matches parts of names too (ab.com also finds cab.com), so the
        // answer can hold several domains, over several pages, which are read until the domain is found or a short (or
        // empty) page ends the list. A search with more than SEARCH_MAX_PAGES full pages fails (the domain is looked up
        // again on the next run), rather than asking without end.
        $page_number = 1;
        // stays empty (manual renewal) if the domain isn't in the list
        $autorenewal_result = '';

        while (true) {

            $api_url = $this->getApiUrl($api_key, 'autorenewal', $domain, $account_username, $api_ip_address, $page_number);
            $api_results = $this->apiCall($api_url);
            $array_results = RegistrarResponse::parseXml($api_results);

            // confirm that the api call was successful, as getDomainList() does
            if (RegistrarResponse::get($array_results, 0, '@attributes', 'Status') !== 'OK'
                || !is_array(RegistrarResponse::get($array_results, 0, 'CommandResponse', 'DomainGetListResult'))) {

                $error = $this->errorMessage($api_results, $api_key);
                // the first failure's message is kept, since it's the one that stopped the domain's details
                if ($this->last_error === '') $this->last_error = $error;

                $log_message = 'Unable to get auto renewal status';
                $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'IP Address' => $api_ip_address, 'Page' => $page_number, 'Error' => $error);
                $this->log->error($log_message, $log_extra);

                return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);

            }

            // Each domain is read as a list item, as getDomainList() reads them, since XML converted to an array gives a
            // single domain on its own rather than as a list of one
            $matches = RegistrarResponse::toXmlList(RegistrarResponse::get($array_results, 0, 'CommandResponse', 'DomainGetListResult', 'Domain'));
            $found = false;

            foreach ($matches as $value) {

                if (Domain::sameDomain(RegistrarResponse::text(RegistrarResponse::get($value, '@attributes', 'Name')), $domain)) {

                    $autorenewal_result = RegistrarResponse::text(RegistrarResponse::get($value, '@attributes', 'AutoRenew'));
                    $found = true;

                }

            }

            // A found domain without a readable AutoRenew value leaves the status unknown, so it's looked up again on the
            // next run rather than imported with auto renewal off
            if ($found && !in_array($autorenewal_result, array('true', 'false'), true)) {

                $log_message = 'Unable to read the auto renewal status';
                $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'IP Address' => $api_ip_address);
                $this->log->error($log_message, $log_extra);

                return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);

            }

            if ($found || count($matches) < self::SEARCH_PAGE_SIZE) break;

            if ($page_number >= self::SEARCH_MAX_PAGES) {

                $log_message = 'Unable to find the domain in the auto renewal search';
                $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'IP Address' => $api_ip_address, 'Pages' => $page_number);
                $this->log->error($log_message, $log_extra);

                return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);

            }

            $page_number++;

        }

        $autorenewal_status = $this->processAutorenew($autorenewal_result);

        return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);
    }

    // Namecheap's error message from a failed answer (see RegistrarResponse::xmlErrorText()), with the API key masked
    public function errorMessage($api_results, $api_key)
    {
        return RegistrarResponse::xmlErrorText($api_results, array((string) $api_key => $this->format->obfusc((string) $api_key)));
    }

    public function convertToArray($api_result)
    {
        $xml = simplexml_load_string($api_result);
        $json = json_encode((array($xml)), true);
        return json_decode($json, true);
    }

    // Namecheap's expiry date (such as 06/01/2040) as a date in PHP's time zone.
    public function processExpiry($expiry_result)
    {
        return RegistrarResponse::expiryDate($expiry_result, true);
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
        if ($privacy_result == 'True') {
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
