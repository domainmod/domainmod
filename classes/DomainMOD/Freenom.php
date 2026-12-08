<?php
/**
 * /classes/DomainMOD/Freenom.php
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

/*
 * Freenom's API has shut down: its calls time out and its documentation redirects elsewhere. From 5.01.0, nothing calls
 * it. Freenom registrars and accounts stay, and so do their domains, but the Domain Queue finishes their lists and
 * domains instead of retrying them, Refresh uses public data, and the pages that show a registrar's API say why. The
 * integration itself is removed in a later release.
 */
class Freenom
{
    const API_NAME = 'Freenom'; // api_registrars.name
    // The reason saved for a Freenom list or domain the Domain Queue ended without asking the API (see DomainQueue)
    const QUEUE_CODE = 'registrar_shut_down';

    // The log line for a call that's skipped (see isShutDown())
    const SHUT_DOWN_LOG = 'Freenom\'s API has shut down, so it was not called';

    public $format;
    public $log;

    public function __construct()
    {
        $this->format = new Format();
        $this->log = new Log('class.freenom');
    }

    // Whether a registrar API (an api_registrars.name) is Freenom's, which has shut down
    public static function isShutDown($api_registrar_name)
    {
        return (string) $api_registrar_name === self::API_NAME;
    }

    // The note on the pages that show a registrar's API (the registrar and registrar account pages)
    public static function shutDownNote()
    {
        return _("Freenom's API has shut down, so Freenom domains can't be imported through it, and their details are updated from public RDAP and WHOIS data only.");
    }

    // Why the Domain Queue didn't queue a Freenom account's domains (Add to Queue's second step)
    public static function queueRefusal()
    {
        return _("Freenom's API has shut down, so nothing was added to the queue.");
    }

    // Why a Freenom domain in the Domain Queue wasn't imported (see DomainQueue::getRdapMessage())
    public static function queueReason()
    {
        return _("Freenom's API has shut down");
    }

    // Refresh's line for a Freenom domain, which it looks up in public data instead
    public static function refreshLine()
    {
        return _("Freenom's API has shut down, so public RDAP and WHOIS data was used instead.");
    }

    public function getApiUrl($account_username, $account_password, $domain, $command)
    {
        // registrar APIs take the punycode form of the domain (xn--mnchen-3ya.de for münchen.de)
        $domain = Domain::forApi($domain);
        $base_url = 'https://api.freenom.com/v2/';
        if ($command == 'domainlist') {
            return $base_url . 'domain/list?results_per_page=10000&email=' . rawurlencode($account_username) . '&password=' . rawurlencode($account_password);
        } elseif ($command == 'info') {
            return $base_url . 'domain/getinfo?domainname=' . $domain . '&email=' . rawurlencode($account_username) . '&password=' . rawurlencode($account_password);
        } else {
            return _('Unable to build API URL');
        }
    }

    // The API has shut down, so nothing is sent: a call would only wait for its time limit
    public function apiCall($full_url)
    {
        $this->log->warning(self::SHUT_DOWN_LOG);
        return '';
    }

    /*
     * The Domain Queue finishes a Freenom list or domain before it gets here, and Refresh uses public data instead (see
     * isShutDown()), so these are only a backstop: each fails without asking the API, as a list or domain the API
     * didn't answer for
     */
    public function getDomainList($account_username, $account_password)
    {
        $this->log->warning(self::SHUT_DOWN_LOG);
        return array('', '');
    }

    public function getFullInfo($account_username, $account_password, $domain)
    {
        $this->log->warning(self::SHUT_DOWN_LOG, array('Domain' => $domain));
        return array('', array(), '', '');
    }

    public function convertToArray($api_result)
    {
        return json_decode($api_result, true);
    }

    public function processExpiry($expiry_result)
    {
        $expiry_formatted = substr_replace($expiry_result, '-', 4, 0);
        return substr_replace($expiry_formatted, '-', 7, 0);
    }

    public function processDns($dns_result)
    {
        $dns_servers = array();
        if (!empty($dns_result)) {
            $dns_servers = array();
            foreach ($dns_result as $nameserver) {
                $dns_servers[] = $nameserver['hostname'];
            }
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
        if ($autorenewal_result == 'enabled') {
            $autorenewal_status = '1';
        } else {
            $autorenewal_status = '0';
        }
        return $autorenewal_status;
    }

} //@formatter:on
