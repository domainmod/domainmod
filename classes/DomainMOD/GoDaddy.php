<?php
/**
 * /classes/DomainMOD/GoDaddy.php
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

class GoDaddy
{
    /*
     * GET /v1/domains returns at most 1,000 domains a call (its limit can't be higher), so the list is read a page at a
     * time, each page asked for with the last domain of the one before as its marker, until a page comes back with fewer
     * than this many
     */
    const LIST_PAGE_SIZE = 1000;
    // The most pages the list is read in (a million domains), so a list whose pages never end fails instead
    const MAX_PAGES = 1000;

    public $format;
    public $log;

    public function __construct()
    {
        $this->format = new Format();
        $this->log = new Log('class.godaddy');
    }

    // $marker is the domain a page of the domain list starts after ('' for the first page)
    public function getApiUrl($domain, $command, $marker = '')
    {
        // registrar APIs take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $domain = Domain::forApi($domain);
        $base_url = 'https://api.godaddy.com/v1/';
        if ($command == 'domainlist') {
            return $base_url . 'domains?statusGroups=VISIBLE&limit=' . self::LIST_PAGE_SIZE
                . ((string) $marker !== '' ? '&marker=' . rawurlencode((string) $marker) : '');
        } elseif ($command == 'info') {
            return $base_url . 'domains/' . $domain;
        } else {
            return _('Unable to build API URL');
        }
    }

    public function apiCall($api_key, $api_secret, $full_url)
    {
        if (trim((string) $api_secret) === '') {
            $authorization = 'Authorization: Bearer ' . trim((string) $api_key);
        } else {
            $authorization = 'Authorization: sso-key ' . $api_key . ':' . $api_secret;
        }

        $handle = HttpClient::init($full_url);
        curl_setopt($handle, CURLOPT_HTTPHEADER, array(
            $authorization,
            'Accept: application/json'));
        $result = HttpClient::exec($handle, 'GoDaddy API');
        return $result;
    }

    public function getDomainList($api_key, $api_secret)
    {
        $domain_list = array();
        $listed = array();
        $marker = '';
        $used_markers = array();

        do {

            $used_markers[$marker] = true;
            $api_url = $this->getApiUrl('', 'domainlist', $marker);
            $api_results = $this->apiCall($api_key, $api_secret, $api_url);
            $array_results = RegistrarResponse::parseJson($api_results);

            // confirm that the api call was successful
            if (!(RegistrarResponse::isJsonList($api_results))) {

                $log_message = 'Unable to get domain list';
                $log_extra = array('API Key' => $this->format->obfusc($api_key), 'API Secret' => $this->format->obfusc($api_secret));
                $this->log->error($log_message, $log_extra);

                // a failed call isn't an account with no domains, so the Domain Queue retries the list
                return array('', '');

            }

            $page = RegistrarResponse::toList($array_results);
            $new_on_page = 0;

            foreach ($page as $item) {

                $domain = RegistrarResponse::text(RegistrarResponse::get($item, 'domain'));
                if ($domain === '') {

                    $this->log->error('Unable to read a domain in the domain list');

                    // one unreadable record fails the whole list (it's retried), rather than finishing with domains missing
                    return array('', '');

                }
                $marker = $domain;
                // a page that starts with the marker itself lists it again, so each domain is kept once
                if (isset($listed[$domain])) continue;
                $listed[$domain] = true;
                $domain_list[] = $domain;
                $new_on_page++;

            }

            /*
             * A full page with no new domains, or one that ends on a marker already asked with, means the marker didn't
             * move the list on, so asking again might never end, and so might a list with more than MAX_PAGES pages. The
             * list fails (it's retried), rather than finishing with domains missing.
             */
            if (count($page) >= self::LIST_PAGE_SIZE
                && ($new_on_page === 0 || isset($used_markers[$marker]) || count($used_markers) >= static::MAX_PAGES)) {

                $log_message = 'Unable to get the next page of the domain list';
                $log_extra = array('Marker' => $marker, 'API Key' => $this->format->obfusc($api_key), 'API Secret' => $this->format->obfusc($api_secret));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }

        } while (count($page) >= self::LIST_PAGE_SIZE);

        return array(count($domain_list), $domain_list);
    }

    public function getFullInfo($api_key, $api_secret, $domain)
    {
        $domain_status = '';
        $expiration_date = '';
        $dns_servers = array();
        $privacy_status = '';
        $autorenewal_status = '';

        $api_url = $this->getApiUrl($domain, 'info');
        $api_results = $this->apiCall($api_key, $api_secret, $api_url);
        $array_results = $this->convertToArray($api_results);

        // confirm that the api call was successful
        /*
         * The $array_results['expires'] and $array_results['contactRegistrant']['nameFirst'] checks were put in place
         * because GoDaddy's domain list API command returns domains that aren't necessarily registered with them (such
         * as domains that are registered elsewhere but the DNS is hosted at GoDaddy). These additional checks ensure
         * that the domain details will only be processed for domains that are actually registered at GoDaddy.
         */
        if (isset($array_results['domain']) && isset($array_results['expires']) && isset($array_results['contactRegistrant']['nameFirst'])) {

            // get expiration date
            $expiration_date = substr($array_results['expires'], 0, 10);

            // get dns servers
            $dns_result = $array_results['nameServers'];
            $dns_servers = $this->processDns($dns_result);

            // get privacy status
            $privacy_result = (string) $array_results['privacy'];
            $privacy_status = $this->processPrivacy($privacy_result);

            // get auto renewal status
            $autorenewal_result = (string) $array_results['renewAuto'];
            $autorenewal_status = $this->processAutorenew($autorenewal_result);

        } elseif (isset($array_results['domain']) && !isset($array_results['expires']) && !isset($array_results['contactRegistrant']['nameFirst'])) {

            $domain_status = Format::toLower(_('Invalid'));
            $log_message = 'Invalid domain (not registered at GoDaddy)';
            $log_extra = array('Domain' => $domain, 'API Key' => $this->format->obfusc($api_key), 'API Secret' => $this->format->obfusc($api_secret));
            $this->log->warning($log_message, $log_extra);

        } else {

            $log_message = 'Unable to get domain details';
            $log_extra = array('Domain' => $domain, 'API Key' => $this->format->obfusc($api_key), 'API Secret' => $this->format->obfusc($api_secret));
            $this->log->error($log_message, $log_extra);

        }

        return array($domain_status, $expiration_date, $dns_servers, $privacy_status, $autorenewal_status);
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
        if ($privacy_result == '') {
            $privacy_status = '0';
        } else {
            $privacy_status = '1';
        }
        return $privacy_status;
    }

    public function processAutorenew($autorenewal_result)
    {
        if ($autorenewal_result == '') {
            $autorenewal_status = '0';
        } else {
            $autorenewal_status = '1';
        }
        return $autorenewal_status;
    }

} //@formatter:on
