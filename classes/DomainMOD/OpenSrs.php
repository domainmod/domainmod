<?php
/**
 * /classes/DomainMOD/OpenSrs.php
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

class OpenSrs
{
    /*
     * GET_DOMAINS_BY_EXPIREDATE returns a page of domains at a time (40 by default, with no documented largest page), so
     * the list is read a page at a time (page, the first is 1), asking for this many a page, until it has as many
     * different domains as the total OpenSRS gives
     */
    const LIST_PAGE_SIZE = 10000;
    // The most pages the list is read in, so a list whose pages never end fails instead
    const MAX_PAGES = 1000;

    public $format;
    public $log;

    public function __construct()
    {
        $this->format = new Format();
        $this->log = new Log('class.opensrs');
    }

    /*
     * The domain list's last expiry date, 19 years from now in UTC. DateTime works it out, since mktime() can't give a
     * date after 2038 on 32-bit PHP (it warns, and the list's dates were wrong there).
     */
    protected static function listEndDate()
    {
        return (new \DateTime('now', new \DateTimeZone('UTC')))->modify('+19 years')->format('Y-m-d');
    }

    // The domain list's request for one page ($page, the first is 1). Every page of one list is asked for with the same
    // dates, worked out from now when they aren't given, so a list read across midnight doesn't change partway.
    public function domainList($page = 1, $start_date = '', $end_date = '')
    {
        if ($start_date === '') $start_date = gmdate("Y-m-d", mktime(date("H") - 12, date("i"), date("s"), date("m"), date("d"), date("Y")));
        if ($end_date === '') $end_date = self::listEndDate();
        $page = (int) $page;
        $limit = self::LIST_PAGE_SIZE;

        $xml = <<<EOD
                <?xml version='1.0' encoding='UTF-8' standalone='no' ?>
                <!DOCTYPE OPS_envelope SYSTEM 'ops.dtd'>
                <OPS_envelope>
                <header>
                    <version>0.9</version>
                </header>
                <body>
                <data_block>
                    <dt_assoc>
                        <item key="protocol">XCP</item>
                        <item key="object">DOMAIN</item>
                        <item key="action">GET_DOMAINS_BY_EXPIREDATE</item>
                        <item key="attributes">
                         <dt_assoc>
                                <item key="exp_from">$start_date</item>
                                <item key="exp_to">$end_date</item>
                                <item key="page">$page</item>
                                <item key="limit">$limit</item>
                         </dt_assoc>
                        </item>
                    </dt_assoc>
                </data_block>
                </body>
                </OPS_envelope>
EOD;
        return $xml;
    }

    public function domainInfo($domain)
    {
        // registrar APIs take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $domain = Domain::forApi($domain);
        $xml = <<<EOD
                <?xml version='1.0' encoding='UTF-8' standalone='no' ?>
                <!DOCTYPE OPS_envelope SYSTEM 'ops.dtd'>
                <OPS_envelope>
                <header>
                    <version>0.9</version>
                </header>
                <body>
                <data_block>
                    <dt_assoc>
                        <item key="protocol">XCP</item>
                        <item key="object">DOMAIN</item>
                        <item key="action">GET</item>
                        <item key="attributes">
                         <dt_assoc>
                                <item key="domain">$domain</item>
                                <item key="type">all_info</item>
                         </dt_assoc>
                        </item>
                    </dt_assoc>
                </data_block>
                </body>
                </OPS_envelope>
EOD;
        return $xml;
    }

    public function domainPrivacy($domain)
    {
        // registrar APIs take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $domain = Domain::forApi($domain);
        $xml = <<<EOD
                <?xml version='1.0' encoding='UTF-8' standalone='no' ?>
                <!DOCTYPE OPS_envelope SYSTEM 'ops.dtd'>
                <OPS_envelope>
                <header>
                    <version>0.9</version>
                </header>
                <body>
                <data_block>
                    <dt_assoc>
                        <item key="protocol">XCP</item>
                        <item key="object">DOMAIN</item>
                        <item key="action">GET</item>
                        <item key="attributes">
                         <dt_assoc>
                                <item key="domain">$domain</item>
                                <item key="type">whois_privacy_state</item>
                         </dt_assoc>
                        </item>
                    </dt_assoc>
                </data_block>
                </body>
                </OPS_envelope>
EOD;
        return $xml;
    }

    public function apiCall($xml, $account_username, $api_key)
    {
        $handle = HttpClient::init('https://rr-n1-tor.opensrs.net:55443'); // Production Environment
        // $handle = HttpClient::init('https://horizon.opensrs.net:55443'); // Test environment
        curl_setopt($handle, CURLOPT_HTTPHEADER, array(
            'Content-Type:text/xml',
            'X-Username:' . $account_username,
            'X-Signature:' . md5(md5($xml . $api_key) .  $api_key)));
        curl_setopt($handle, CURLOPT_POST, 1);
        curl_setopt($handle, CURLOPT_POSTFIELDS, $xml);
        $result = HttpClient::exec($handle, 'OpenSRS API');
        return $result;
    }

    public function getDomainList($account_username, $api_key)
    {
        $start_date = gmdate("Y-m-d", mktime(date("H") - 12, date("i"), date("s"), date("m"), date("d"), date("Y")));
        $end_date = self::listEndDate();
        $domain_list = array();
        $listed = array();
        $first_total = null;
        $page_number = 0;

        do {

            $page_number++;
            $api_xml = $this->domainList($page_number, $start_date, $end_date);
            $api_results = $this->apiCall($api_xml, $account_username, $api_key);
            $api_call_status = $this->apiStatus($api_results);

            // a success code alone isn't enough: the response must be complete XML holding the list (exp_domains as an
            // array), or, only when there's no exp_domains at all, a page with no domains on it
            $has_exp_domains = is_string($api_results) && preg_match('/<item\s+key="exp_domains"/', $api_results); // incl. <item .../>
            $has_list = RegistrarResponse::parseXml($api_results) !== null
                        && ($has_exp_domains ? (bool) preg_match('/<item\s+key="exp_domains"\s*>\s*<dt_array\s*>/', $api_results)
                                             : !preg_match('/<item\s+key="name"\s*>/', $api_results));

            if ($api_call_status !== '1' || !$has_list) {

                $log_message = 'Unable to get domain list';
                $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);

                // a failed call isn't an account with no domains, so the Domain Queue retries the list
                return array('', '');

            }

            /*
             * Each row of exp_domains (an item numbered from 0 holding a dt_assoc, inside exp_domains' own dt_array,
             * whose rows hold no arrays), wherever the response breaks its lines or puts spaces in its tags, and the
             * row's name, with any character references decoded. A row without a name is read as an empty name, which the check below fails.
             */
            $exp_domains = '';
            if (preg_match('/<item\s+key="exp_domains"\s*>\s*<dt_array\s*>/', (string) $api_results, $start, PREG_OFFSET_CAPTURE)) {
                $from = $start[0][1] + strlen($start[0][0]);
                $end = preg_match('/<\/dt_array\s*>/', $api_results, $close, PREG_OFFSET_CAPTURE, $from) ? $close[0][1] : $from;
                $exp_domains = substr($api_results, $from, $end - $from);
            }
            $page = array();
            // each row is matched on its own, with no pattern spanning the whole list, so a page of thousands of rows
            // stays within PCRE's limits
            if (preg_match_all('/<item\s+key="\d+"\s*>\s*<dt_assoc\s*>(.*?)<\/dt_assoc\s*>/s', $exp_domains, $rows) === false) $rows = array(1 => array(''));
            foreach ($rows[1] as $row) {
                $page[] = preg_match('/<item\s+key="name"\s*>([^<]*)<\/item\s*>/', $row, $match)
                    ? html_entity_decode($match[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : '';
            }

            $new_on_page = 0;

            foreach ($page as $domain) {

                if (trim($domain) === '') {

                    $this->log->error('Unable to read a domain in the domain list');

                    // one unreadable record fails the whole list (it's retried), rather than finishing with domains missing
                    return array('', '');

                }
                // a domain that moves between pages while the list is read, in any spelling, is kept once (the total
                // shows whether another was skipped)
                $key = Domain::normalizeOrKeep($domain);
                if (isset($listed[$key])) continue;
                $listed[$key] = true;
                $domain_list[] = $domain;
                $new_on_page++;

            }

            /*
             * Every page gives the page it is, the total, and whether any domains are left (remainder, 1 or 0). The list
             * ends once it has as many domains as the total (a short page doesn't end it early). A page that isn't the
             * one asked for can't be counted as that page, and a total or remainder that's missing or unreadable can't
             * say when the list ends.
             */
            $current_page = self::listValue($api_results, 'page');
            if ($current_page !== (string) $page_number) {

                $log_message = 'Unable to get the next page of the domain list';
                $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            $total = self::listValue($api_results, 'total');
            if ($total === null || !ctype_digit($total)) {

                $log_message = 'Unable to read the domain list\'s total';
                $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            $remainder = self::listValue($api_results, 'remainder');
            if ($remainder !== '0' && $remainder !== '1') {

                $log_message = 'Unable to read whether the domain list has more pages';
                $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            /*
             * A total that changes while the list is read means the pages may have shifted, so a domain could be missed.
             * More different domains than the total, or a remainder that doesn't match what's still to come, means the
             * total is out of date. Either way the list can't say when it ends, so it fails (it's retried).
             */
            $more = count($domain_list) < (int) $total;
            if (($first_total !== null && (int) $total !== $first_total) || count($domain_list) > (int) $total
                || $more !== ($remainder === '1')) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Total' => (int) $total, 'Domains' => count($domain_list), 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key), 'Page' => $page_number);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            $first_total = (int) $total;

            /*
             * A page with domains but none new means the page number didn't move the list on, so asking again might never
             * end. A list that still needs more pages when an empty one comes back, or after MAX_PAGES pages, would end
             * with domains missing. Either way the list fails (it's retried) instead.
             */
            if (($new_on_page === 0 && ($more || $page)) || ($more && $page_number >= static::MAX_PAGES)) {

                $log_message = 'Unable to get the next page of the domain list';
                $log_extra = array('Page' => $page_number, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }

        } while ($more);

        return array(count($domain_list), $domain_list);
    }

    // One of the list response's own values (page, total, or remainder), trimmed, or null when it isn't there exactly once
    protected static function listValue($api_results, $key)
    {
        if (preg_match_all('/<item\s+key="' . $key . '"\s*>([^<]*)<\/item\s*>/', (string) $api_results, $matches) !== 1) return null;
        return trim($matches[1][0]);
    }

    public function getFullInfo($account_username, $api_key, $domain)
    {
        $expiration_date = '';
        $dns_servers = array();
        $privacy_status = '';
        $autorenewal_status = '';

        // get the partial domain details (expiration date, dns servers, and auto renewal status)
        $api_xml = $this->domainInfo($domain);
        $api_results = $this->apiCall($api_xml, $account_username, $api_key);
        $api_call_status = $this->apiStatus($api_results);

        if ($api_call_status == '1') {

            $dns_result = array();

            foreach (preg_split("/((\r?\n)|(\r\n?))/", $api_results) as $xml_line) {

                // get expiration date
                if (preg_match('/<item key="expiredate">(.*)<\/item>/', $xml_line, $match)) {
                    $expiration_date = $this->processExpiry($match[1]);
                }

                // get dns servers
                if (preg_match('/<item key="name">(.*)<\/item>/', $xml_line, $match)) {
                    $dns_result[] = $match[1];
                }

                // get auto renewal status
                if (preg_match('/<item key="auto_renew">(.*)<\/item>/', $xml_line, $match)) {
                    $autorenewal_status = $this->processAutorenew($match[1]);
                }

            }
            $dns_servers = $this->processDns($dns_result);

        } else {

            $log_message = 'Unable to get partial domain details';
            $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
            $this->log->error($log_message, $log_extra);

        }

        // get the privacy status
        $api_xml = $this->domainPrivacy($domain);
        $api_results = $this->apiCall($api_xml, $account_username, $api_key);
        $api_call_status = $this->apiStatus($api_results);

        if ($api_call_status == '1') {

            foreach (preg_split("/((\r?\n)|(\r\n?))/", $api_results) as $xml_line) {

                // get privacy status
                if (preg_match('/<item key="state">(.*)<\/item>/', $xml_line, $match)) {
                    $privacy_status = $this->processPrivacy($match[1]);
                }

            }

        } else {

            $log_message = 'Unable to get privacy status';
            $log_extra = array('Domain' => $domain, 'Username' => $account_username, 'API Key' => $this->format->obfusc($api_key));
            $this->log->error($log_message, $log_extra);

        }

        return array($expiration_date, $dns_servers, $privacy_status, $autorenewal_status);
    }

    public function apiStatus($api_results)
    {
        $status = '';
        foreach (preg_split("/((\r?\n)|(\r\n?))/", $api_results) as $xml_line) {
            if (preg_match('/<item key="response_code">200<\/item>/', $xml_line)) {
                $status = '1';
            }
        }
        return $status;
    }

    public function processExpiry($expiry_result)
    {
        $unix_expiration_date = strtotime($expiry_result);
        return gmdate("Y-m-d", $unix_expiration_date);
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
        if ($privacy_result == 'enabled') {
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
