<?php
/**
 * /classes/DomainMOD/ChangeHistoryFieldNames.php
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
 * The names of the audit trail's fields in the Change History (from 5.0.0): the assets', segments', custom field
 * definitions', settings', users', and tasks' columns, as their pages label them, and the events' names. Names only:
 * a secret's name labels its "(changed)" row, and no value is ever read here.
 */
class ChangeHistoryFieldNames
{
    /*
     * The names of the audit trail's fields (from 5.0.0), as their pages label them, or null for an item type. The
     * events' names are here too (see ChangeHistory::EVENT_FIELDS).
     */
    public static function forType($type)
    {
        $notes = _('Notes');
        $account = array('owner_id' => _('Account Owner'), 'username' => _('Username'), 'email_address' => _('Email Address'),
            'password' => _('Password'), 'reseller' => _('Reseller Account'), 'reseller_id' => _('Reseller ID'), 'notes' => $notes);
        $fee = array('initial_fee' => _('Initial Fee'), 'renewal_fee' => _('Renewal Fee'), 'misc_fee' => _('Misc Fee'),
            'currency_id' => _('Currency'));
        $field = array('name' => _('Display Name'), 'type_id' => _('Data Type'), 'description' => _('Description'), 'notes' => $notes);
        $defaults = array('default_registrar' => _('Default Domain Registrar'),
            'default_registrar_account' => _('Default Domain Registrar Account'), 'default_dns' => _('Default DNS Profile'),
            'default_host' => _('Default Hosting Provider'),
            'default_ip_address_domains' => sprintf('%1$s (%2$s)', _('Default IP Address'), _('Domains')),
            'default_category_domains' => sprintf('%1$s (%2$s)', _('Default Category'), _('Domains')),
            'default_owner_domains' => sprintf('%1$s (%2$s)', _('Default Account Owner'), _('Domains')),
            'default_hosting_provider_account' => _('Default Hosting Account'), 'default_hosting_type' => _('Default Service Type'),
            'default_ip_address_hosting' => sprintf('%1$s (%2$s)', _('Default IP Address'), _('Hosting')),
            'default_category_hosting' => sprintf('%1$s (%2$s)', _('Default Category'), _('Hosting')),
            'default_owner_hosting' => sprintf('%1$s (%2$s)', _('Default Account Owner'), _('Hosting')),
            'default_ssl_provider' => _('Default SSL Provider'), 'default_ssl_provider_account' => _('Default SSL Provider Account'),
            'default_ssl_type' => _('Default SSL Type'),
            'default_ip_address_ssl' => sprintf('%1$s (%2$s)', _('Default IP Address'), _('SSL Certificates')),
            'default_category_ssl' => sprintf('%1$s (%2$s)', _('Default Category'), _('SSL Certificates')),
            'default_owner_ssl' => sprintf('%1$s (%2$s)', _('Default Account Owner'), _('SSL Certificates')));

        switch ($type) {
            case 'registrar':
                return array('name' => _('Registrar Name'), 'url' => _("Registrar's URL"), 'api_registrar_id' => _('API Support'),
                    'notes' => $notes);
            case 'reg_acct':
                return array('registrar_id' => _('Registrar'), 'account_id' => _('Account ID'), 'api_app_name' => _('API App Name'),
                    'api_key' => _('API Key'), 'api_secret' => _('API Secret'), 'api_ip_id' => _('API IP Address')) + $account;
            case 'ssl_prov':
                return array('name' => _('SSL Provider Name'), 'url' => _("SSL Provider's URL"), 'notes' => $notes);
            case 'ssl_acct':
                return array('ssl_provider_id' => _('SSL Provider')) + $account;
            case 'host_prov':
                return array('name' => _('Hosting Provider Name'), 'url' => _("Hosting Provider's URL"), 'notes' => $notes);
            case 'host_acct':
                return array('hosting_id' => _('Hosting Provider')) + $account;
            case 'owner':
                return array('name' => _('Owner Name'), 'notes' => $notes);
            case 'category':
                return array('name' => _('Category Name'), 'stakeholder' => _('Stakeholder'), 'notes' => $notes);
            case 'market':
                return array('name' => _('Marketplace Name'), 'url' => _("Marketplace's URL"), 'notes' => $notes);
            case 'dns':
                $names = array('name' => _('Profile Name'));
                for ($n = 1; $n <= 10; $n++) {
                    $names['dns' . $n] = sprintf(_('DNS Server %s'), $n);
                    $names['ip' . $n] = sprintf(_('IP Address %s'), $n);
                }
                return $names + array('notes' => $notes);
            case 'ip':
                return array('name' => _('IP Address Name'), 'ip' => _('IP Address'), 'rdns' => _('rDNS'), 'notes' => $notes);
            case 'dom_fee':
                return array('registrar_id' => _('Registrar'), 'tld' => _('TLD'), 'transfer_fee' => _('Transfer Fee'),
                    'privacy_fee' => _('Privacy Fee')) + $fee;
            case 'ssl_fee':
                return array('ssl_provider_id' => _('SSL Provider'), 'type_id' => _('Type')) + $fee;
            case 'host_fee':
                return array('hosting_id' => _('Hosting Provider'), 'type_id' => _('Service Type'),
                    'billing_term' => _('Billing Term')) + $fee;
            case 'ssl_type':
                return array('type' => _('Type'), 'notes' => $notes);
            case 'host_type':
                return array('type' => _('Service Type'), 'notes' => $notes);
            case 'dom_field':
            case 'ssl_field':
            case 'host_field':
                return $field;
            case 'segment':
                return array('name' => _('Segment Name'), 'description' => _('Description'), 'notes' => $notes,
                    'domains' => _('Domains'));
            case 'setting':
                return array('full_url' => sprintf(_('Full %s URL'), SOFTWARE_TITLE), 'email_address' => _('System Email Address'),
                    'expiration_days' => _('Expiration Days to Display'), 'email_signature' => _('Email Signature'),
                    'currency_converter' => _('Currency Converter'), 'use_smtp' => _('Use SMTP Server'),
                    'smtp_server' => _('SMTP Server'), 'smtp_protocol' => _('SMTP Server Protocol'),
                    'smtp_port' => _('SMTP Server Port'), 'smtp_email_address' => _('SMTP Email Address'),
                    'smtp_username' => _('SMTP Username'), 'smtp_password' => _('SMTP Password'),
                    'debug_mode' => _('Debugging Mode'), 'local_php_log' => _('Local PHP Log'),
                    'two_factor_required' => _('Require MFA for All Users'),
                    'password_sign_in_admins_only' => _('Password Sign-In'),
                    'history_retention_months' => _('Keep change history for'), 'sign_in_log_days' => _('Keep the sign-in log for'), 'use_watch_list' => _('Use the Watch List'),
                    'health_checks' => _('Domain Health Checks'), 'allow_calendar_feeds' => _('Allow calendar feeds'),
                    'db_version' => _('Database Version'),
                    'for_sale_title' => sprintf('%1$s (%2$s)', _('Title'), _('Domains for Sale')),
                    'for_sale_intro' => sprintf('%1$s (%2$s)', _('Introduction'), _('Domains for Sale')),
                    'for_sale_contact' => sprintf('%1$s (%2$s)', _('Contact Line'), _('Domains for Sale')),
                    'for_sale_language' => sprintf('%1$s (%2$s)', _('Page Language'), _('Domains for Sale')),
                    'record_renewals' => _("Tick 'Record Renewals' by Default")) + $defaults;
            case 'user':
                return array('first_name' => _('First Name'), 'last_name' => _('Last Name'), 'username' => _('Username'),
                    'email_address' => _('Email Address'), 'admin' => _('Admin Privileges'), 'read_only' => _('Read-Only'),
                    'active' => _('Active Account'), 'password_changed' => _('Password Changed'), 'two_factor' => _('MFA'),
                    'authenticator_replaced' => _('Authenticator Replaced'),
                    'recovery_codes' => _('Recovery Codes Regenerated'),
                    'devices_forgotten' => _('Remembered Devices Forgotten'), 'password_sign_in' => _('Password Sign-In') . '?',
                    'sso_allowed' => _('Single Sign-On Allowed') . '?', 'sso_linked' => _('Single Sign-On Account'),
                    'sso_unlinked' => _('Single Sign-On Account'), 'sso_link_code' => _('Single Sign-On Link Code'),
                    'sign_in_unlocked' => _('Sign-In Unlocked'), 'calendar_feed' => _('Calendar Feed'));
            case 'sso':
                return array('active' => _('Single Sign-On'), 'name' => _('Provider Name'), 'issuer' => _('Issuer URL'),
                    'client_id' => _('Client ID'), 'client_secret' => _('Client Secret'),
                    'client_auth' => _('Send the Client Secret With'), 'scopes' => _('Extra Scopes'),
                    'link_by_email' => _('Link Accounts by Email'), 'create_users' => _('Create Users on First Sign-In'),
                    'allowed_domains' => _('Allowed Email Domains'), 'group_roles' => _('Roles From Groups'),
                    'groups_claim' => _('Groups Claim'), 'admin_group' => _('Administrator Group'),
                    'readwrite_group' => _('Read-Write Group'), 'readonly_group' => _('Read-Only Group'),
                    'require_mfa' => _('Require the Provider to Report MFA'),
                    'provider_logout' => _('Also Sign Out of the Provider'), 'session_hours' => _('Session Length'));
            case 'user_set':
                $domain_page = _('Main Domain Page');
                $ssl_page = _('Main SSL Certificate Page');
                $hosting_page = _('Main Hosting Page');
                $column = function ($label, $page) {
                    return sprintf('%1$s (%2$s)', $label, $page);
                };
                return array('default_language' => _('Language'), 'default_currency' => _('Currency'),
                    'default_timezone' => _('Time Zone'),
                    'expiration_emails' => _('Subscribe to expiration emails for domains, hosting services, and SSL certificates?'),
                    'number_of_domains' => _('Number of domains per page'),
                    'number_of_ssl_certs' => _('Number of SSL certificates per page'),
                    'number_of_hosting_services' => _('Number of hosting services per page'),
                    'display_domain_owner' => $column(_('Owner'), $domain_page),
                    'display_domain_registrar' => $column(_('Registrar'), $domain_page),
                    'display_domain_account' => $column(_('Account'), $domain_page),
                    'display_domain_expiry_date' => $column(_('Expiry Date'), $domain_page),
                    'display_domain_category' => $column(_('Category'), $domain_page),
                    'display_domain_dns' => $column(_('DNS'), $domain_page),
                    'display_domain_host' => $column(_('Hosting Services'), $domain_page),
                    'display_domain_ip' => $column(_('IP Address'), $domain_page),
                    'display_domain_tld' => $column(_('TLD'), $domain_page),
                    'display_domain_fee' => $column(_('Fee'), $domain_page),
                    'display_domain_lock' => $column(_('Transfer Lock'), $domain_page),
                    'display_domain_live_dns' => $column(_('Live DNS'), $domain_page),
                    'display_domain_health' => $column(_('Health'), $domain_page),
                    'display_domain_for_sale' => $column(_('For Sale'), $domain_page),
                    'display_domain_asking_price' => $column(_('Asking Price'), $domain_page),
                    'display_domain_min_offer' => $column(_('Minimum Offer'), $domain_page),
                    'display_domain_listed_on' => $column(_('Listed On'), $domain_page),
                    'display_domain_offers' => $column(_('Offers'), $domain_page),
                    'display_domain_highest_offer' => $column(_('Highest Offer'), $domain_page),
                    'display_domain_latest_offer' => $column(_('Latest Offer'), $domain_page),
                    'display_domain_renewal_decision' => $column(_('Renewal Decision'), $domain_page),
                    'display_ssl_owner' => $column(_('Owner'), $ssl_page),
                    'display_ssl_provider' => $column(_('SSL Provider'), $ssl_page),
                    'display_ssl_account' => $column(_('Account'), $ssl_page),
                    'display_ssl_domain' => $column(_('Domain'), $ssl_page),
                    'display_ssl_type' => $column(_('SSL Type'), $ssl_page),
                    'display_ssl_expiry_date' => $column(_('Expiry Date'), $ssl_page),
                    'display_ssl_order_expiry_date' => $column(_('Order Expiry Date'), $ssl_page),
                    'display_ssl_ip' => $column(_('IP Address'), $ssl_page),
                    'display_ssl_category' => $column(_('Category'), $ssl_page),
                    'display_ssl_fee' => $column(_('Fee'), $ssl_page),
                    'display_hosting_owner' => $column(_('Owner'), $hosting_page),
                    'display_hosting_provider' => $column(_('Provider'), $hosting_page),
                    'display_hosting_account' => $column(_('Account'), $hosting_page),
                    'display_hosting_type' => $column(_('Type'), $hosting_page),
                    'display_hosting_expiry_date' => $column(_('Renewal Date'), $hosting_page),
                    'display_hosting_ip' => $column(_('IP Address'), $hosting_page),
                    'display_hosting_category' => $column(_('Category'), $hosting_page),
                    'display_hosting_fee' => $column(_('Fee'), $hosting_page),
                    'display_inactive_assets' => _('Display inactive assets'),
                    'display_dw_intro_page' => _('Display intro page'),
                    'display_getting_started' => _('Show the Getting Started checklist on the Dashboard'),
                    'dark_mode' => _('Color Mode')) + $defaults;
            case 'task':
                return array('active' => _('Status'), 'interval' => _('Runs'), 'expression' => _('Run Time'),
                    'timezone' => _('Time Zone'));
            case 'system':
                return array('clear_log' => _('Debug Log Cleared'), 'clear_queues' => _('Queues Cleared'),
                    'clear_processing' => _('Queue Processing Cleared'), 'backup_made' => _('Backup Made'),
                    'history_clear' => _('Clearing Change History Started'), 'history_clear_done' => _('Change History Cleared'),
                    'credentials_encrypted' => _('Saved Credentials Encrypted'), 'key_used_again' => _('Key Used Again'),
                    'encryption_stopped' => _('Encryption Stopped'));
        }
        return null;
    }

} //@formatter:on
