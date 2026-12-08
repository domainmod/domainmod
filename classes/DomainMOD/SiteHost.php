<?php
/**
 * /classes/DomainMOD/SiteHost.php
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

class SiteHost
{
    public $format;
    public $log;

    // SiteHost returns its domain list in pages, so this is how many domains to ask for at a time
    const PAGE_SIZE = 100;
    // The most pages the list is read in (100,000 domains), so a list whose pages never end fails instead
    const MAX_PAGES = 1000;
    // The most pages getFullInfo() searches for one domain (10,000 matches), so an answer that never ends can't keep the
    // queue waiting
    const SEARCH_MAX_PAGES = 100;

    public function __construct()
    {
        $this->format = new Format();
        $this->log = new Log('class.sitehost');
    }

    public function getApiUrl($api_key, $client_id, $command, $domain, $page_number = 1)
    {
        // registrar APIs take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $domain = Domain::forApi($domain);
        $base_url = 'https://api.sitehost.nz/1.5/srs/';
        $parameters = array('apikey' => $api_key, 'client_id' => $client_id);

        if ($command == 'domainlist') {
            $parameters['filters[page_size]'] = self::PAGE_SIZE;
            $parameters['filters[page_number]'] = $page_number;
            return $base_url . 'list_domains.json?' . http_build_query($parameters);
        } elseif ($command == 'info') {
            // the domain list has everything except the DNS servers, including the privacy status that get_domain
            // doesn't return. The domain filter is a search, so the results are matched against the domain below
            $parameters['filters[domain]'] = $domain;
            $parameters['filters[page_size]'] = self::PAGE_SIZE;
            $parameters['filters[page_number]'] = $page_number;
            return $base_url . 'list_domains.json?' . http_build_query($parameters);
        } elseif ($command == 'dnsservers') {
            $parameters['domain'] = $domain;
            return $base_url . 'list_name_servers.json?' . http_build_query($parameters);
        } else {
            return _('Unable to build API URL');
        }
    }

    public function apiCall($full_url)
    {
        $handle = HttpClient::init($full_url);
        $result = HttpClient::exec($handle, 'SiteHost API');
        return $result;
    }

    public function getDomainList($api_key, $client_id)
    {
        $domain_list = array();
        $listed = array();
        $first_total_pages = null;
        $first_total_items = null;
        $page_number = 0;

        do {

            $page_number++;
            $api_url = $this->getApiUrl($api_key, $client_id, 'domainlist', '', $page_number);
            $api_results = $this->apiCall($api_url);
            $array_results = RegistrarResponse::parseJson($api_results);

            // confirm that the api call was successful
            if (!(RegistrarResponse::get($array_results, 'status') === true && RegistrarResponse::isJsonListAt($api_results, 'return', 'data'))) {

                $this->logFailure('Unable to get domain list', $array_results, $api_key, $client_id);

                // a failed call isn't an account with no domains, so the Domain Queue retries the list
                return array('', '');

            }

            $page = RegistrarResponse::toList(RegistrarResponse::get($array_results, 'return', 'data'));
            $new_on_page = 0;
            $repeats_on_page = 0;

            foreach ($page as $item) {

                $domain = RegistrarResponse::text(RegistrarResponse::get($item, 'domain'));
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
             * The list ends after the total_pages SiteHost gives (without it, a list that's only partly read could look
             * complete), so a page with domains must be one of them. A current_page that isn't the page asked for can't
             * be counted as that page, and a current_items that isn't the number of domains on the page means some
             * were left out of it.
             */
            $total_pages = $this->readCount(RegistrarResponse::get($array_results, 'return', 'total_pages'));
            if ($total_pages === null) {

                $this->logFailure('Unable to get domain list (no page count)', $array_results, $api_key, $client_id);
                return array('', '');

            }
            // A field that's there but null is checked like any other value, so it fails (see hasReturnField())
            $has_current_page = $this->hasReturnField($array_results, 'current_page');
            $has_current_items = $this->hasReturnField($array_results, 'current_items');
            if (($has_current_page && $this->readCount($array_results['return']['current_page']) !== $page_number)
                || ($has_current_items && $this->readCount($array_results['return']['current_items']) !== count($page))
                || ($page && $page_number > $total_pages)) {

                $this->logFailure('Unable to get the next page of the domain list', null, $api_key, $client_id, '', $page_number);
                return array('', '');

            }

            /*
             * total_items, when SiteHost gives it, is the number of domains the list must end with. One that isn't a whole
             * number, or that a later page leaves out, can't say that.
             */
            $has_total = $this->hasReturnField($array_results, 'total_items');
            $total_items = $this->readCount(RegistrarResponse::get($array_results, 'return', 'total_items'));
            if (($has_total || $first_total_items !== null) && $total_items === null) {

                $this->logFailure('Unable to read the domain list\'s total', null, $api_key, $client_id, '', $page_number);
                return array('', '');

            }

            /*
             * A page or domain count that changes while the list is read means the pages may have shifted, so a domain
             * could be missed, and more different domains than the total means the total is out of date. A domain sent
             * again means the same: with a total, the count at the end shows whether another was skipped, and without
             * one there's no way to tell, so the list fails (it's retried). A page with nothing new is left to the check
             * below.
             */
            if (($first_total_pages !== null && $total_pages !== $first_total_pages)
                || ($first_total_items !== null && $total_items !== $first_total_items)
                || ($has_total && count($domain_list) > $total_items)
                || (!$has_total && $repeats_on_page > 0 && $new_on_page > 0)) {

                $this->logFailure('The domain list changed while it was read', null, $api_key, $client_id, '', $page_number);
                return array('', '');

            }
            $first_total_pages = $total_pages;
            $first_total_items = $has_total ? $total_items : null;
            $more = $page_number < $total_pages;

            /*
             * A page with domains but none new means the page number didn't move the list on, so asking again might never
             * end. A list that still needs more pages when an empty one comes back, or whose last page comes back empty
             * after the first, would end with domains missing, and
             * one of more than MAX_PAGES pages can't be read in a run. Either way the list fails (it's retried) instead,
             * on the first page for a page count over MAX_PAGES, without asking for pages it could never finish (the page
             * count can't change after that, see above).
             */
            if (($new_on_page === 0 && ($more || $page || $page_number > 1)) || $total_pages > static::MAX_PAGES) {

                $this->logFailure('Unable to get the next page of the domain list', null, $api_key, $client_id, '', $page_number);
                return array('', '');

            }

        } while ($more);

        // fewer different domains than the total means one was skipped as the pages shifted
        if ($first_total_items !== null && count($domain_list) !== $first_total_items) {

            $this->logFailure('The domain list changed while it was read', null, $api_key, $client_id, '', $page_number);
            return array('', '');

        }

        return array(count($domain_list), $domain_list);
    }

    public function getFullInfo($api_key, $client_id, $domain)
    {
        $expiration_date = '';
        $dns_servers = array();
        $privacy_status = '';
        $autorenewal_status = '';

        // find the domain in the search results, which can run to more than one page
        $domain_details = null;
        $array_results = null;
        $page_number = 1;
        $total_pages = 1;

        while ($domain_details === null && $page_number <= $total_pages && $page_number <= self::SEARCH_MAX_PAGES) {

            $api_url = $this->getApiUrl($api_key, $client_id, 'info', $domain, $page_number);
            $api_results = $this->apiCall($api_url);
            $array_results = RegistrarResponse::parseJson($api_results);

            // confirm that the api call was successful
            if (!(RegistrarResponse::get($array_results, 'status') === true && RegistrarResponse::isJsonListAt($api_results, 'return', 'data'))) {
                break;
            }

            foreach (RegistrarResponse::toList(RegistrarResponse::get($array_results, 'return', 'data')) as $item) {

                if (Domain::sameDomain(RegistrarResponse::text(RegistrarResponse::get($item, 'domain')), $domain)) {
                    $domain_details = $item;
                    break;
                }

            }

            $total_pages = (int) $this->readCount(RegistrarResponse::get($array_results, 'return', 'total_pages'));
            $page_number++;

        }

        if ($domain_details === null) {

            $this->logFailure('Unable to get domain details', $array_results, $api_key, $client_id, $domain);
            return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);

        }

        // the privacy and auto renewal settings must be readable, or the domain would be imported with them turned off
        $privacy_result = RegistrarResponse::text(RegistrarResponse::get($domain_details, 'private'));
        $autorenewal_result = RegistrarResponse::text(RegistrarResponse::get($domain_details, 'autorenew_term'));
        if (!in_array($privacy_result, array('0', '1'), true) || $this->readCount($autorenewal_result) === null) {

            $this->logFailure('Unable to get domain details (unreadable privacy or auto renewal status)', null, $api_key, $client_id, $domain);
            return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);

        }

        // the expiry date must be a real date, or the domain stays in the queue to be tried again (SiteHost has no date
        // for a domain that isn't fully registered yet)
        $expiry_result = $this->processExpiry(RegistrarResponse::text(RegistrarResponse::get($domain_details, 'datebilleduntil')));
        if ($expiry_result === '') {

            $this->logFailure('Unable to get domain details (no valid expiry date)', null, $api_key, $client_id, $domain);
            return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);

        }

        // get dns servers. A failed call leaves the details empty, so the Domain Queue tries the domain again later
        // rather than importing it with placeholder DNS servers
        $dns_result = $this->getDnsServers($api_key, $client_id, $domain);
        if ($dns_result === null) {
            return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);
        }
        $dns_servers = $this->processDns($dns_result);

        // get expiration date
        $expiration_date = $expiry_result;

        // get privacy status
        $privacy_status = $this->processPrivacy($privacy_result);

        // get auto renewal status
        $autorenewal_status = $this->processAutorenew($autorenewal_result);

        return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);
    }

    // The domain's DNS servers, or null if the call failed
    public function getDnsServers($api_key, $client_id, $domain)
    {
        $dns_servers = array();

        $api_url = $this->getApiUrl($api_key, $client_id, 'dnsservers', $domain);
        $api_results = $this->apiCall($api_url);
        $array_results = RegistrarResponse::parseJson($api_results);

        // confirm that the api call was successful
        if (RegistrarResponse::get($array_results, 'status') === true && RegistrarResponse::isJsonListAt($api_results, 'return')) {

            foreach (RegistrarResponse::toList(RegistrarResponse::get($array_results, 'return')) as $item) {

                $dns_server = RegistrarResponse::text(RegistrarResponse::get($item, 'name'));
                if ($dns_server === '') {

                    // an unreadable record fails the call, rather than the domain being imported with DNS servers missing
                    $this->logFailure('Unable to read a DNS server', null, $api_key, $client_id, $domain);
                    return null;

                }
                $dns_servers[] = $dns_server;

            }

        } else {

            $this->logFailure('Unable to get DNS servers', $array_results, $api_key, $client_id, $domain);
            return null;

        }

        return $dns_servers;
    }

    public function processExpiry($expiry_result)
    {
        // a real date (YYYY-MM-DD) at the start, or '' (SiteHost uses 0000-00-00 00:00:00 for a date that isn't set)
        $expiration_date = substr($expiry_result, 0, 10);
        $date_parts = explode('-', $expiration_date);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiration_date)
            || !checkdate((int) $date_parts[1], (int) $date_parts[2], (int) $date_parts[0])) {
            return '';
        }
        return $expiration_date;
    }

    public function processDns($dns_result)
    {
        $dns_servers = array();
        if (!empty(array_filter($dns_result))) {
            $dns_servers = array_values(array_filter($dns_result));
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
        // autorenew_term is how many years each auto renewal is for, and 0 when auto renewal is off
        if ((int) $autorenewal_result > 0) {
            $autorenewal_status = '1';
        } else {
            $autorenewal_status = '0';
        }
        return $autorenewal_status;
    }

    // Whether SiteHost's answer has $field under return, even as null (RegistrarResponse::get() gives null either way)
    protected function hasReturnField($array_results, $field)
    {
        return is_array($array_results['return'] ?? null) && array_key_exists($field, $array_results['return']);
    }

    // A whole number from the API (SiteHost returns them as strings), or null if it isn't one
    protected function readCount($value)
    {
        $value = RegistrarResponse::text($value);
        return preg_match('/^[0-9]+$/', $value) ? (int) $value : null;
    }

    protected function logFailure($log_message, $array_results, $api_key, $client_id, $domain = '', $page_number = null)
    {
        $log_extra = array();
        if ($domain !== '') $log_extra['Domain'] = $domain;
        if ($page_number !== null) $log_extra['Page'] = $page_number;
        $log_extra['API Key'] = $this->format->obfusc($api_key);
        $log_extra['Client ID'] = $client_id;
        $api_message = RegistrarResponse::text(RegistrarResponse::get($array_results, 'msg'));
        if ($api_message !== '' && $api_key !== '') {
            // in case an error message ever echoes the request back
            $api_message = str_replace(array($api_key, rawurlencode($api_key), urlencode($api_key)), '[API key]', $api_message);
        }
        if ($api_message !== '') $log_extra['Message'] = $api_message;
        $this->log->error($log_message, $log_extra);
    }

} //@formatter:on
