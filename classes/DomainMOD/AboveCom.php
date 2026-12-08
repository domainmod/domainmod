<?php
/**
 * /classes/DomainMOD/AboveCom.php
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

class AboveCom
{
    /*
     * The domain list returns at most 1,000 domains a query, so it's read a page at a time, each asked for with the
     * number of rows returned so far as its offset, until the list has as many different domains as the account's
     * total (or, when Above.com gives no total, until a page comes back with fewer than this many)
     */
    const LIST_PAGE_SIZE = 1000;
    // The most pages the list is read in (a million domains), so a list whose pages never end fails instead
    const MAX_PAGES = 1000;

    public $deeb;
    public $format;
    public $log;

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->format = new Format();
        $this->log = new Log('class.abovecom');
    }

    // $offset is the number of rows the domain list's page starts after
    public function getApiUrl($api_key, $command, $offset = 0)
    {
        $base_url = 'https://www.above.com/registrar/api/query.html?key=' . rawurlencode($api_key);
        if ($command == 'domainlist') {
            return $base_url . '&query=my_domains&limit=' . self::LIST_PAGE_SIZE . '&offset=' . (int) $offset;
        } else {
            return _('Unable to build API URL');
        }
    }

    public function apiCall($full_url)
    {
        $handle = HttpClient::init($full_url);
        $result = HttpClient::exec($handle, 'Above.com API');
        return $result;
    }

    public function getDomainList($api_key, $account_id)
    {
        /*
         * Read every page, and every record on it, first, so a failed page or an unreadable record fails the whole list
         * before anything is saved. Only each domain's values for domain_queue_temp are kept between pages, not the
         * parsed records, so a large account's list takes less memory.
         */
        $rows = array();
        $listed = array();
        $first_total = null;
        $offset = 0;
        $pages = 0;

        do {

            $api_url = $this->getApiUrl($api_key, 'domainlist', $offset);
            $api_results = $this->apiCall($api_url);
            $array_results = RegistrarResponse::parseXml($api_results);
            $pages++;

            // confirm that the api call was successful
            if (RegistrarResponse::text(RegistrarResponse::get($array_results, 0, '@attributes', 'code')) !== '100'
                || !RegistrarResponse::isXmlContainer($array_results, 0, 'domains')) {

                $log_message = 'Unable to get domain list';
                $log_extra = array('Offset' => $offset, 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
                $this->log->error($log_message, $log_extra);

                // a failed call isn't an account with no domains, so the Domain Queue retries the list
                return array('', '');

            }

            $page = RegistrarResponse::toXmlList(RegistrarResponse::get($array_results, 0, 'domains', 'r'));
            $new_on_page = 0;
            $repeats_on_page = 0;

            foreach ($page as $value) {

                $name = RegistrarResponse::text(RegistrarResponse::get($value, '@attributes', 'domain'));
                if ($name === '') {

                    $this->log->error('Unable to read a domain in the domain list');

                    // retried on the next run, rather than finishing with domains missing
                    return array('', '');

                }

                // cached under the stored form (münchen.de), which getFullInfo() is later given. A domain that moves
                // between pages while the list is read, in any spelling, is kept once.
                $domain = Domain::normalizeOrKeep($name);
                if (isset($listed[$domain])) {
                    $repeats_on_page++;
                    continue;
                }
                $listed[$domain] = true;
                $new_on_page++;

                // each domain's own name servers (an empty one is saved as empty, not carried over from the last domain)
                $name_servers = array();
                for ($i = 1; $i <= 10; $i++) {
                    $name_servers[] = RegistrarResponse::text(RegistrarResponse::get($value, 'dns' . $i));
                }
                $rows[] = array($domain, $this->processExpiry(RegistrarResponse::text(RegistrarResponse::get($value, 'expiry'))),
                    $name_servers, $this->processAutorenew(RegistrarResponse::text(RegistrarResponse::get($value, 'autorenew'))),
                    $this->processPrivacy(RegistrarResponse::text(RegistrarResponse::get($value, 'privacy'))));

            }

            $offset += count($page);

            /*
             * The list ends once it has as many domains as the total Above.com gives for the account (a short page
             * doesn't end it early), or, with no total, on a page with fewer than LIST_PAGE_SIZE. A total that isn't a
             * whole number, or that a later page leaves out, can't say when the list ends.
             */
            $total = RegistrarResponse::get($array_results, 0, 'domains', '@attributes', 'total');
            $has_total = $total !== null;
            if (($has_total || $first_total !== null) && !ctype_digit(RegistrarResponse::text($total))) {

                $log_message = 'Unable to read the domain list\'s total';
                $log_extra = array('Offset' => $offset - count($page), 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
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
            if ($has_total && count($rows) > (int) $total) {

                $log_message = 'The domain list changed while it was read';
                $log_extra = array('Total' => (int) $total, 'Domains' => count($rows), 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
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
                $log_extra = array('Offset' => $offset - count($page), 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }
            $first_total = $has_total ? (int) $total : null;
            $more = $has_total ? count($rows) < (int) $total : count($page) >= self::LIST_PAGE_SIZE;

            /*
             * A page with domains but none new means the offset didn't move the list on, so asking again might never
             * end. A list that still needs more pages when an empty one comes back, or after MAX_PAGES pages, would end
             * with domains missing. Either way the list fails (it's retried) instead.
             */
            if (($new_on_page === 0 && ($more || $page)) || ($more && $pages >= static::MAX_PAGES)) {

                $log_message = 'Unable to get the next page of the domain list';
                $log_extra = array('Offset' => $offset, 'API Key' => $this->format->obfusc($api_key), 'Account ID' => $account_id);
                $this->log->error($log_message, $log_extra);
                return array('', '');

            }

        } while ($more);

        $domain_list = array();
        $domain_count = 0;

        $pdo = $this->deeb->cnxx;
        $stmt = $pdo->prepare("
            INSERT INTO domain_queue_temp
            (account_id, domain, expiry_date, ns1, ns2, ns3, ns4, ns5, ns6, ns7, ns8, ns9, ns10, autorenew, privacy)
            VALUES
            (:account_id, :domain, :expiry_date, :ns1, :ns2, :ns3, :ns4, :ns5, :ns6, :ns7, :ns8, :ns9, :ns10,
             :autorenew, :privacy)");
        $stmt->bindValue('account_id', $account_id, \PDO::PARAM_INT);

        foreach ($rows as $row) {

            list($domain, $expiry_date, $name_servers, $autorenew, $privacy) = $row;
            $domain_list[] = $domain;

            $stmt->bindValue('domain', $domain, \PDO::PARAM_STR);
            $stmt->bindValue('expiry_date', $expiry_date, \PDO::PARAM_STR);
            for ($i = 1; $i <= 10; $i++) {
                $stmt->bindValue('ns' . $i, $name_servers[$i - 1], \PDO::PARAM_STR);
            }
            $stmt->bindValue('autorenew', $autorenew, \PDO::PARAM_INT);
            $stmt->bindValue('privacy', $privacy, \PDO::PARAM_INT);
            $stmt->execute();

            $domain_count++;

        }

        return array($domain_count, $domain_list);
    }

    public function getFullInfo($account_id, $domain)
    {
        $pdo = $this->deeb->cnxx;

        $expiration_date = '';
        $dns_servers = array();
        $privacy_status = '';
        $autorenewal_status = '';

        $stmt = $pdo->prepare("
            SELECT id, expiry_date, ns1, ns2, ns3, ns4, ns5, ns6, ns7, ns8, ns9, ns10, autorenew, privacy
            FROM domain_queue_temp
            WHERE account_id = :account_id
              AND domain = :domain
            ORDER BY id ASC");
        $stmt->bindValue('account_id', $account_id, \PDO::PARAM_INT);
        $stmt->bindValue('domain', $domain, \PDO::PARAM_STR);
        $stmt->execute();
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if (!$result) {

            $log_message = 'Unable to get domain details';
            $log_extra = array('Domain' => $domain, 'Account ID' => $account_id);
            $this->log->error($log_message, $log_extra);

        } else {

            $expiration_date = $result->expiry_date;

            $dns_result = array();

            $dns_result[0] = $result->ns1;
            $dns_result[1] = $result->ns2;
            $dns_result[2] = $result->ns3;
            $dns_result[3] = $result->ns4;
            $dns_result[4] = $result->ns5;
            $dns_result[5] = $result->ns6;
            $dns_result[6] = $result->ns7;
            $dns_result[7] = $result->ns8;
            $dns_result[8] = $result->ns9;
            $dns_result[9] = $result->ns10;
            $dns_servers = $this->processDns($dns_result);

            $privacy_status = $result->privacy;

            $autorenewal_status = $result->autorenew;

            $stmt = $pdo->prepare("
                DELETE FROM domain_queue_temp
                WHERE id = :id");
            $stmt->bindValue('id', $result->id, \PDO::PARAM_INT);
            $stmt->execute();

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
        if ($privacy_result == 'on') {
            $privacy_status = '1';
        } else {
            $privacy_status = '0';
        }
        return $privacy_status;
    }

    public function processAutorenew($autorenewal_result)
    {
        if ($autorenewal_result == 'on') {
            $autorenewal_status = '1';
        } else { // result messages - 'do not renew', 'no renew option'
            $autorenewal_status = '0';
        }
        return $autorenewal_status;
    }

} //@formatter:on
