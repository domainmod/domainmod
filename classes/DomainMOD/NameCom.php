<?php
/**
 * /classes/DomainMOD/NameCom.php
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

class NameCom
{
    /*
     * GET /v4/domains returns 1,000 domains a page by default, so the list is read a page at a time (page, the first is
     * 1), asking for this many a page, until a page comes back without a nextPage
     */
    const LIST_PAGE_SIZE = 1000;
    // The most pages the list is read in (1,000,000 domains), so a list whose pages never end fails instead
    const MAX_PAGES = 1000;

    public $format;
    public $log;

    public function __construct()
    {
        $this->format = new Format();
        $this->log = new Log('class.namecom');
    }

    public function getDomainList($account_username, $api_key)
    {
        $domain_list = array();
        $listed = array();
        $first_last_page = null;
        $page_number = 0;
        $last_to = null;
        $rows_read = 0;
        // totalCount as a count of each page's domains, and as a count of the whole list (see below)
        $has_counts = false;
        $counts_each_page = true;
        $first_count = null;
        $counts_whole_list = true;

        do {

            $page_number++;
            $api_url = $this->getApiUrl('domainlist', '', $page_number);
            $api_results = $this->apiCall($api_url, $account_username, $api_key);
            $array_results = RegistrarResponse::parseJson($api_results);

            // confirm that the api call was successful: a JSON object holding only the list response's fields (Name.com
            // leaves out empty fields, so an account with no domains may return {}), with the domains as a list
            $known_fields = array('domains', 'currentPage', 'nextPage', 'lastPage', 'totalCount', 'from', 'to');
            if (!(is_array($array_results) && str_starts_with(ltrim((string) $api_results), '{')
                  && array_diff(array_keys($array_results), $known_fields) === array()
                  && (!array_key_exists('domains', $array_results) || RegistrarResponse::isJsonListAt($api_results, 'domains')))) {

                $log_message = 'Unable to get domain list';
                $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);

                // a failed call isn't an account with no domains, so the Domain Queue retries the list
                return array('', '');

            }

            $page = RegistrarResponse::toList(RegistrarResponse::get($array_results, 'domains'));
            $new_on_page = 0;
            $repeats_on_page = 0;

            foreach ($page as $item) {

                $domain = RegistrarResponse::text(RegistrarResponse::get($item, 'domainName'));
                if ($domain === '') {

                    $this->log->error('Unable to read a domain in the domain list');

                    // one unreadable record fails the whole list (it's retried), rather than finishing with domains missing
                    return array('', '');

                }
                // a domain sent again (in any spelling), as when it moves between pages while the list is read, is
                // listed once and counted as a repeat for the checks below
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
             * Name.com gives nextPage and lastPage only when another page follows, so the list ends on the page without
             * them. When they're given, nextPage must be the page after this one, and lastPage a whole number no lower
             * than nextPage (equal when the next page is the last), or the list can't be read on safely. A currentPage,
             * when given, must be the page asked for.
             *
             * Across pages, lastPage must stay the same, and the list must end on the page an earlier lastPage named.
             * Otherwise the pages may have shifted while the list was read.
             */
            $has_current = array_key_exists('currentPage', $array_results);
            $has_next = array_key_exists('nextPage', $array_results);
            $has_last = array_key_exists('lastPage', $array_results);
            $next_page = $has_next ? self::pageNumber($array_results['nextPage']) : null;
            $last_page = $has_last ? self::pageNumber($array_results['lastPage']) : null;
            if (($has_current && self::pageNumber($array_results['currentPage']) !== $page_number)
                || (($has_next || $has_last) && !($next_page === $page_number + 1 && $last_page !== null && $last_page >= $next_page))) {

                $log_message = 'Unable to get the next page of the domain list';
                $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            $more = $has_next;

            /*
             * from and to, when given, are the page's first and last records, so the page must hold exactly that many,
             * and must start just after the last page ended. Name.com leaves out empty fields, so when only one is
             * given, the other is 0. A page without them is taken to have followed on, so the next one must start after
             * its rows. The first page to give them must start just after the rows already read, counting from 0 or
             * from 1 (Name.com doesn't say which). Anything else means records were skipped or read twice while the
             * list was read.
             */
            if (!array_key_exists('from', $array_results) && !array_key_exists('to', $array_results) && $last_to !== null) $last_to += count($page);
            if (array_key_exists('from', $array_results) || array_key_exists('to', $array_results)) {

                $from = array_key_exists('from', $array_results) ? $array_results['from'] : 0;
                $to = array_key_exists('to', $array_results) ? $array_results['to'] : 0;
                if (!(is_int($from) && is_int($to) && $from >= 0 && $to >= 0 && $to - $from + 1 === count($page)
                      && ($last_to === null ? ($from === $rows_read || $from === $rows_read + 1) : $from === $last_to + 1))) {

                    $log_message = 'The domain list changed while it was read';
                    $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                    $this->log->error($log_message, $log_extra);
                    return array('', '');

                }
                $last_to = $to;

            }
            $rows_read += count($page);

            if ($first_last_page !== null && ($more ? $last_page !== $first_last_page : $page_number !== $first_last_page)) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            if ($more) $first_last_page = $last_page;

            /*
             * Name.com doesn't say whether totalCount counts the whole list or only this page, so it doesn't end the
             * list, but once the list ends, the totalCounts given must fit one reading or the other: each page's equal
             * to that page's domains, or every page's the same and equal to the whole list's. A missing totalCount is
             * read as 0, since Name.com leaves out empty fields. One that isn't a whole number can't be read at all.
             */
            $total_count = array_key_exists('totalCount', $array_results) ? $array_results['totalCount'] : 0;
            if (!(is_int($total_count) && $total_count >= 0)) {

                $log_message = 'Unable to read the domain list\'s total';
                $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            if (array_key_exists('totalCount', $array_results)) $has_counts = true;
            if ($total_count !== count($page)) $counts_each_page = false;
            if ($first_count === null) $first_count = $total_count;
            if ($total_count !== $first_count) $counts_whole_list = false;
            if ($has_counts && !$more && !($counts_each_page || ($counts_whole_list && $first_count === count($domain_list)))) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Page' => $page_number, 'Domains' => count($domain_list), 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }

            /*
             * A domain sent again means the list may have changed while it was read, so another domain may have been
             * skipped, and with no total Name.com documents clearly, there's no way to tell, so the list fails (it's
             * retried). A page with nothing new is left to the check below.
             */
            if ($repeats_on_page > 0 && $new_on_page > 0) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }

            /*
             * A page with domains but none new means the page number didn't move the list on, so asking again might never
             * end. A list that still needs more pages when an empty one comes back (any page after the first, which was
             * only asked for because another page said it follows), or after MAX_PAGES pages, would end with domains
             * missing. Either way the list fails (it's retried) instead.
             */
            if (($new_on_page === 0 && ($more || $page || $page_number > 1)) || ($more && $page_number >= static::MAX_PAGES)) {

                $log_message = 'Unable to get the next page of the domain list';
                $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }

        } while ($more);

        return array(count($domain_list), $domain_list);
    }

    // A page number from the list response (a whole number of 1 or more, sent as a number), or null for anything else
    protected static function pageNumber($value)
    {
        return (is_int($value) && $value >= 1) ? $value : null;
    }

    public function getApiUrl($command, $domain, $page_number = 1)
    {
        // registrar APIs take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $domain = Domain::forApi($domain);
        $base_url = 'https://api.name.com/v4/';

        if ($command == 'domainlist') {

            return $base_url . 'domains?perPage=' . self::LIST_PAGE_SIZE . '&page=' . (int) $page_number;

        } elseif ($command == 'info') {

            return $base_url . 'domains/' . $domain;

        } else {

            return _('Unable to build API URL');

        }
    }

    public function apiCall($full_url, $account_username, $api_key)
    {
        $handle = HttpClient::init($full_url);
        curl_setopt($handle, CURLOPT_USERPWD, $account_username . ':' . $api_key);
        $result = HttpClient::exec($handle, 'Name.com API');
        return $result;
    }

    public function convertToArray($api_result)
    {
        return json_decode($api_result, true);

    }

    public function getFullInfo($account_username, $api_key, $domain)
    {
        $expiration_date = '';
        $dns_servers = array();
        $privacy_status = '';
        $autorenewal_status = '';

        $api_url = $this->getApiUrl('info', $domain);
        $api_results = $this->apiCall($api_url, $account_username, $api_key);
        $array_results = $this->convertToArray($api_results);

        // confirm that the api call was successful
        if (Domain::sameDomain($array_results['domainName'] ?? '', $domain)) {

            // get expiration date
            $expiration_date = substr($array_results['expireDate'], 0, 10);

            // get dns servers
            $dns_result = $array_results['nameservers'];
            $dns_servers = $this->processDns($dns_result);

            // get privacy status
            $privacy_status = $this->processPrivacy($array_results['privacyEnabled']);

            // get auto renewal status
            $autorenewal_status = $this->processAutorenew($array_results['autorenewEnabled']);

        } else {

            $log_message = 'Unable to get domain details';
            $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
            $this->log->error($log_message, $log_extra);

        }

        return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);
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
        return ($privacy_result === true ? '1' : '0');
    }

    public function processAutorenew($autorenewal_result)
    {
        return ($autorenewal_result === true ? '1' : '0');
    }

} //@formatter:on
