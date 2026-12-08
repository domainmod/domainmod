<?php
/**
 * /classes/DomainMOD/Porkbun.php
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

class Porkbun
{
    /*
     * POST /domain/listAll returns up to 1,000 domains a call, so the list is read a page at a time, each asked for with
     * the number of rows returned so far as its start, until a page comes back empty (Porkbun gives no total, and only
     * promises at most 1,000 a page, so a short page isn't taken as the end). This is the most pages the list is read
     * in, so a list whose pages never end fails instead. Only an empty page shows the end, so a list with domains still
     * on its last allowed page fails too (more than 999,000 domains at 1,000 a page).
     */
    const MAX_PAGES = 1000;

    public $format;
    public $log;

    public function __construct()
    {
        $this->format = new Format();
        $this->log = new Log('class.porkbun');
    }

    public function getApiUrl($domain, $command)
    {
        // registrar APIs take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $domain = Domain::forApi($domain);
        $base_url = 'https://api.porkbun.com/api/json/v3';

        if ($command == 'domainlist') {
            return $base_url . '/domain/listAll';
        } elseif ($command == 'dnsservers') {
            return $base_url . '/domain/getNs/' . $domain;
        } else {
            return _('Unable to build API URL');
        }

    }

    // $fields are sent in the body with the credentials (such as the domain list's start)
    public function apiCall($api_key, $api_secret, $full_url, $fields = array())
    {
        $post_data = $this->requestBody($api_key, $api_secret, $fields);

        $handle = HttpClient::init($full_url);
        curl_setopt($handle, CURLOPT_POST, 1);
        curl_setopt($handle, CURLOPT_POSTFIELDS, $post_data);
        $result = HttpClient::exec($handle, 'Porkbun API');
        return $result;
    }

    // A request's JSON body: the credentials, and any other fields
    public function requestBody($api_key, $api_secret, $fields = array())
    {
        return json_encode(array_merge($fields, array(
            'apikey' => $api_key,
            'secretapikey' => $api_secret)));
    }

    public function getDomainList($api_key, $api_secret)
    {
        $domain_list = array();
        $listed = array();
        $start = 0;
        $pages = 0;

        do {

            // sorted by name, so the pages don't shift as expiry dates change while the list is read
            $api_url = $this->getApiUrl('', 'domainlist');
            $api_results = $this->apiCall($api_key, $api_secret, $api_url, array('start' => $start, 'sortName' => 'domain'));
            $array_results = RegistrarResponse::parseJson($api_results);
            $pages++;

            // confirm that the api call was successful
            if (!(RegistrarResponse::get($array_results, 'status') === 'SUCCESS' && RegistrarResponse::isJsonListAt($api_results, 'domains'))) {

                $log_message = 'Unable to get domain list';
                $log_extra = array('Start' => $start, 'API Key' => $this->format->obfusc($api_key), 'API Secret' => $this->format->obfusc($api_secret));
                $this->log->error($log_message, $log_extra);

                // a failed call isn't an account with no domains, so the Domain Queue retries the list
                return array('', '');

            }

            $page = RegistrarResponse::toList(RegistrarResponse::get($array_results, 'domains'));
            $new_on_page = 0;
            $repeats_on_page = 0;

            foreach ($page as $item) {

                $domain = RegistrarResponse::text(RegistrarResponse::get($item, 'domain'));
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

            $start += count($page);

            /*
             * A domain sent again means the list may have changed while it was read, so another domain may have been
             * skipped, and with no total there's no way to tell, so the list fails (it's retried). A page with nothing
             * new is left to the check below.
             */
            if ($repeats_on_page > 0 && $new_on_page > 0) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Start' => $start - count($page), 'API Key' => $this->format->obfusc($api_key), 'API Secret' => $this->format->obfusc($api_secret));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }

            // an empty page is past the last one
            $more = (bool) $page;

            /*
             * A page with domains but none new means the start didn't move the list on, so asking again might never end,
             * and a list with domains still on its MAX_PAGES-th page might go on too. Either way the list fails (it's
             * retried), rather than finishing with domains missing.
             */
            if (($new_on_page === 0 && ($more || $page)) || ($more && $pages >= static::MAX_PAGES)) {

                $log_message = 'Unable to get the next page of the domain list';
                $log_extra = array('Start' => $start, 'API Key' => $this->format->obfusc($api_key), 'API Secret' => $this->format->obfusc($api_secret));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }

        } while ($more);

        return array(count($domain_list), $domain_list);
    }

    public function getFullInfo($api_key, $api_secret, $domain)
    {
        $expiration_date = '';
        $dns_servers = array();
        $privacy_status = '';
        $autorenewal_status = '';

        // The domain's details come from the domain list, asked for just this domain (the list's exact-match filter),
        // since the whole list only gives its first 1,000 domains in one call. The match below still checks the name.
        $api_url = $this->getApiUrl('', 'domainlist');
        $api_results = $this->apiCall($api_key, $api_secret, $api_url, array('domain' => Domain::forApi($domain)));
        $array_results = $this->convertToArray($api_results);

        // confirm that the api call was successful
        if (isset($array_results['domains'])) {

            foreach ($array_results['domains'] as $domain_details) {

                if (Domain::sameDomain($domain_details['domain'] ?? '', $domain)) {

                    // get expiration date
                    $expiration_date = substr($domain_details['expireDate'], 0, 10);

                    // get dns servers
                    $dns_result = $this->getDnsServers($api_key, $api_secret, $domain);
                    $dns_servers = $this->processDns($dns_result);

                    // get privacy status
                    $privacy_result = $domain_details['whoisPrivacy'] ?? null;
                    $privacy_status = $this->processPrivacy($privacy_result);

                    // get auto renewal status
                    $autorenewal_result = $domain_details['autoRenew'] ?? null;
                    $autorenewal_status = $this->processAutorenew($autorenewal_result);

                    // a flag that can't be read leaves its status unknown, so the domain is looked up again next run
                    if ($privacy_status === '' || $autorenewal_status === '') {

                        $log_message = 'Unable to read the privacy or auto renewal status';
                        $log_extra = array('Domain' => $domain, 'API Key' => $this->format->obfusc($api_key), 'API Secret' => $this->format->obfusc($api_secret));
                        $this->log->error($log_message, $log_extra);

                    }

                }

            }

        } else {

            $log_message = 'Unable to get domain details';
            $log_extra = array('Domain' => $domain, 'API Key' => $this->format->obfusc($api_key), 'API Secret' => $this->format->obfusc($api_secret));
            $this->log->error($log_message, $log_extra);

        }

        return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);
    }

    public function getDnsServers($api_key, $api_secret, $domain)
    {
        $dns_servers = array();

        $api_url = $this->getApiUrl($domain, 'dnsservers');
        $api_results = $this->apiCall($api_key, $api_secret, $api_url);
        $array_results = $this->convertToArray($api_results);

        // confirm that the api call was successful
        if (isset($array_results['ns'])) {

            $dns_servers = $array_results['ns'];

        } else {

            $log_message = 'Unable to get DNS servers';
            $log_extra = array('Domain' => $domain, 'API Key' => $this->format->obfusc($api_key), 'API Secret' => $this->format->obfusc($api_secret));
            $this->log->error($log_message, $log_extra);

        }

        return $dns_servers;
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

    /*
     * Porkbun's whoisPrivacy and autoRenew flags are 1 (on) or 0 (off), as integers since API v3.31. Earlier versions
     * sent the string "1" for on and the number 0 for off. The empty string and false are read as off, and true as on,
     * as before, and the string "0" is read as off too. Anything else, or a flag that's missing, leaves the status
     * unknown (''), so the domain is looked up again on the next run rather than imported with the wrong setting.
     */
    public function processFlag($flag_result)
    {
        if ($flag_result === 1 || $flag_result === '1' || $flag_result === true) {
            return '1';
        } elseif ($flag_result === 0 || $flag_result === '0' || $flag_result === false || $flag_result === '') {
            return '0';
        }
        return '';
    }

    public function processPrivacy($privacy_result)
    {
        return $this->processFlag($privacy_result);
    }

    public function processAutorenew($autorenewal_result)
    {
        return $this->processFlag($autorenewal_result);
    }

} //@formatter:on
