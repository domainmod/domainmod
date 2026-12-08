<?php
/**
 * /classes/DomainMOD/ChangeHistory.php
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
 * The Change History: every change to the items (domains, subdomains, SSL certificates, hosting services, and watched
 * domains), and from 5.0.0 to the assets, segments, custom field definitions, settings, users, and Task Scheduler
 * tasks, as an audit trail. One row in change_operations per action (one Save, one bulk action, one import, one fee
 * change), and one row in change_history per field that changed (or per item created or deleted, or per event). Every write site calls start() inside its own transaction, so a change and its history commit or roll back
 * together (see ChangeHistoryOperation). This class holds what's recorded and how values compare, and the history's
 * availability, retention, and pruning.
 */
class ChangeHistory
{
    /*
     * The two optional indexes for the Change History's Item sort (see install/go.php), by name. A backup taken where
     * they exist carries them in change_history's definition, so the restore leaves them out of it and adds them again
     * afterwards where the server allows (see RestoreImport). The backup can then still be restored on a server set up
     * with 4 KB pages, which refuses the indexes, and it's restored without them.
     */
    const OPTIONAL_KEYS = array(
        'item_name' => '(`item_name`, `changed_time` DESC, `operation_id` DESC)',
        'item_name_desc' => '(`item_name` DESC, `changed_time` DESC, `operation_id` DESC)');

    const SOURCE_USER = 'user';
    const SOURCE_BULK = 'bulk';
    const SOURCE_CSV_IMPORT = 'csv_import';
    const SOURCE_QUEUE = 'queue';
    const SOURCE_SSL_QUEUE = 'ssl_queue';
    const SOURCE_REFRESH = 'refresh';
    const SOURCE_SCHEDULED_REFRESH = 'scheduled_refresh';
    const SOURCE_ASSET = 'asset';
    const SOURCE_MAINTENANCE = 'maintenance';
    const SOURCE_CUSTOM_FIELD = 'custom_field';
    const SOURCE_WATCH_LIST = 'watch_list';
    const SOURCE_API = 'api';
    const SOURCE_UPGRADE = 'upgrade';
    const SOURCE_RESTORE = 'restore';
    const SOURCE_SYSTEM = 'system';
    // From 5.0.0: a segment's pages, an administrator's pages (System Settings, System Defaults, the Debug Log switch,
    // users, and the Task Scheduler), and a user's own settings and security pages
    const SOURCE_SEGMENT = 'segment';
    const SOURCE_ADMIN = 'admin';
    const SOURCE_ACCOUNT = 'account';
    // From 5.0.0, single sign-on's own writes at sign-in: linking by email, creating a user, and roles from groups
    const SOURCE_SSO = 'sso';
    // From 5.01.0, the Check Redirects task and a domain's Check Now (see RedirectCheck)
    const SOURCE_REDIRECT_CHECK = 'redirect_check';

    const SOURCES = array('user', 'bulk', 'csv_import', 'queue', 'ssl_queue', 'refresh', 'scheduled_refresh', 'asset',
        'maintenance', 'custom_field', 'watch_list', 'api', 'upgrade', 'restore', 'system', 'segment', 'admin', 'account', 'sso',
        'redirect_check');

    // The most a stored value holds (a TEXT column), in bytes
    const MAX_VALUE_BYTES = 65535;
    // A create or delete row's snapshot, in bytes of JSON
    const SNAPSHOT_BYTES = 262144;
    // The values one chunk's before-images may hold, and again its after-images, in bytes
    const CAPTURE_BUDGET = 16777216;
    // What one long field can bring from the database at most: 65,535 characters of up to three bytes each
    const LONG_FIELD_BYTES = 196605;
    const MAX_CHUNK = 1000;
    // History rows per INSERT, and the values per INSERT, in bytes
    const INSERT_ROWS = 500;
    const INSERT_BYTES = 1048576;
    // Pruning: rows per batch, and the time it may take, in seconds
    const PRUNE_BATCH = 5000;
    const PRUNE_BUDGET = 60;
    // The ids per statement when a removal locks and deletes its rows and tidies the operations it emptied: short enough
    // that the database reads each id through the primary key (MariaDB turns an IN list of 1,000 values or more into a
    // derived table, and its optimizer can choose to scan a whole index for a long list, see removePrefix())
    const IN_CHUNK = 500;
    // Clear Change History's longest run, in seconds, even when PHP has no time limit, and its lock wait, in seconds
    const CLEAR_BUDGET = 120;
    const CLEAR_LOCK_WAIT = 3;
    // The most domains a segment's Domains row keeps of those removed and of those added (see recordSegmentDomains())
    const SEGMENT_SAMPLE = 50;
    // Months the history is kept when the setting can't be read (0 in the setting is Forever)
    const DEFAULT_RETENTION_MONTHS = 36;
    const RETENTION_CHOICES = array(12, 24, 36, 60, 120, 0);
    // The first version with the Change History
    const FIRST_VERSION = '4.27.0';

    /*
     * Each item type: its table, the column with its name, its custom field data table and that table's item id column,
     * its custom field definitions, and its fee table. A watched domain has no custom fields and no fees, so those are ''.
     * A type whose name is built from more than one column (an account, a fee, a user, or a user's settings) has '' as
     * its name column, and its names come from NAMES. The administration events' type (system) has no table: it's only
     * ever written by ChangeHistoryOperation::event().
     */
    const ITEM_TYPES = array(
        'domain' => array('table' => 'domains', 'name' => 'domain', 'field_data' => 'domain_field_data',
            'field_id' => 'domain_id', 'fields' => 'domain_fields', 'fee_table' => 'fees'),
        'ssl' => array('table' => 'ssl_certs', 'name' => 'name', 'field_data' => 'ssl_cert_field_data',
            'field_id' => 'ssl_id', 'fields' => 'ssl_cert_fields', 'fee_table' => 'ssl_fees'),
        'hosting' => array('table' => 'hosting_services', 'name' => 'name', 'field_data' => 'hosting_service_field_data',
            'field_id' => 'service_id', 'fields' => 'hosting_service_fields', 'fee_table' => 'hosting_fees'),
        'watch' => array('table' => 'watch_domains', 'name' => 'domain', 'field_data' => '', 'field_id' => '', 'fields' => '',
            'fee_table' => ''),
        // From the 5.0.0 update (Subdomains)
        'subdomain' => array('table' => 'subdomains', 'name' => 'subdomain', 'field_data' => '', 'field_id' => '',
            'fields' => '', 'fee_table' => ''),
        // From 5.0.0, the audit trail: the assets, segments, custom field definitions, and administration types
        'registrar' => array('table' => 'registrars', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'reg_acct' => array('table' => 'registrar_accounts', 'name' => '', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'ssl_prov' => array('table' => 'ssl_providers', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'ssl_acct' => array('table' => 'ssl_accounts', 'name' => '', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'host_prov' => array('table' => 'hosting', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'host_acct' => array('table' => 'hosting_provider_accounts', 'name' => '', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'owner' => array('table' => 'owners', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'category' => array('table' => 'categories', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        // From the 5.01.0 update, the Marketplaces list (DomainInvesting)
        'market' => array('table' => 'marketplaces', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'dns' => array('table' => 'dns', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'ip' => array('table' => 'ip_addresses', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'dom_fee' => array('table' => 'fees', 'name' => '', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'ssl_fee' => array('table' => 'ssl_fees', 'name' => '', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'host_fee' => array('table' => 'hosting_fees', 'name' => '', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'ssl_type' => array('table' => 'ssl_cert_types', 'name' => 'type', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'host_type' => array('table' => 'hosting_types', 'name' => 'type', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'dom_field' => array('table' => 'domain_fields', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'ssl_field' => array('table' => 'ssl_cert_fields', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'host_field' => array('table' => 'hosting_service_fields', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'segment' => array('table' => 'segments', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'setting' => array('table' => 'settings', 'name' => '', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        // From the 5.0.0 update, the single sign-on provider's one row (Sso)
        'sso' => array('table' => 'sso_providers', 'name' => '', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'user' => array('table' => 'users', 'name' => '', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'user_set' => array('table' => 'user_settings', 'name' => '', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'task' => array('table' => 'scheduler', 'name' => 'name', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''),
        'system' => array('table' => '', 'name' => '', 'field_data' => '', 'field_id' => '', 'fields' => '', 'fee_table' => ''));

    /*
     * The names of the types whose name comes from more than one column, read without locks (they're only for display,
     * and a lock here would come after the item's own, against the lock order), with %s for the ids. An account is
     * named as item rows already name one (its registrar or provider, its owner, and its username), a fee by what it's
     * for, and a user's settings by the user. System Settings has no name of its own: the page shows its type's name.
     */
    const NAMES = array(
        'reg_acct' => "SELECT i.id, CONCAT(COALESCE(r.name, ''), ', ', COALESCE(o.name, ''), ' (', i.username, ')') FROM registrar_accounts AS i LEFT JOIN registrars AS r ON r.id = i.registrar_id LEFT JOIN owners AS o ON o.id = i.owner_id WHERE i.id IN (%s)",
        'ssl_acct' => "SELECT i.id, CONCAT(COALESCE(p.name, ''), ', ', COALESCE(o.name, ''), ' (', i.username, ')') FROM ssl_accounts AS i LEFT JOIN ssl_providers AS p ON p.id = i.ssl_provider_id LEFT JOIN owners AS o ON o.id = i.owner_id WHERE i.id IN (%s)",
        'host_acct' => "SELECT i.id, CONCAT(COALESCE(h.name, ''), ', ', COALESCE(o.name, ''), ' (', i.username, ')') FROM hosting_provider_accounts AS i LEFT JOIN hosting AS h ON h.id = i.hosting_id LEFT JOIN owners AS o ON o.id = i.owner_id WHERE i.id IN (%s)",
        'dom_fee' => "SELECT i.id, CONCAT(COALESCE(r.name, ''), ' (.', i.tld, ')') FROM fees AS i LEFT JOIN registrars AS r ON r.id = i.registrar_id WHERE i.id IN (%s)",
        'ssl_fee' => "SELECT i.id, CONCAT(COALESCE(p.name, ''), ' (', COALESCE(t.type, ''), ')') FROM ssl_fees AS i LEFT JOIN ssl_providers AS p ON p.id = i.ssl_provider_id LEFT JOIN ssl_cert_types AS t ON t.id = i.type_id WHERE i.id IN (%s)",
        'host_fee' => "SELECT i.id, CONCAT(COALESCE(h.name, ''), ' (', COALESCE(t.type, ''), ', ', i.billing_term, ')') FROM hosting_fees AS i LEFT JOIN hosting AS h ON h.id = i.hosting_id LEFT JOIN hosting_types AS t ON t.id = i.type_id WHERE i.id IN (%s)",
        'setting' => "SELECT i.id, '' FROM settings AS i WHERE i.id IN (%s)",
        'sso' => "SELECT i.id, '' FROM sso_providers AS i WHERE i.id IN (%s)",
        'user' => "SELECT i.id, CONCAT(TRIM(CONCAT(i.first_name, ' ', i.last_name)), ' (', i.username, ')') FROM users AS i WHERE i.id IN (%s)",
        'user_set' => "SELECT i.id, COALESCE(CONCAT(TRIM(CONCAT(u.first_name, ' ', u.last_name)), ' (', u.username, ')'), '') FROM user_settings AS i LEFT JOIN users AS u ON u.id = i.user_id WHERE i.id IN (%s)");

    /*
     * The types only administrators see (Greg's choice 1): System Settings, users, each user's settings, the Task
     * Scheduler's tasks, and the administration events, and the custom field definitions, which are edited only on the
     * administrator's pages. Whether the viewer is an administrator comes from the live role (System::authFlags()), never
     * the session (see ChangeHistoryList::visibleTypesSql()).
     */
    const ADMIN_TYPES = array('dom_field', 'ssl_field', 'host_field', 'setting', 'sso', 'user', 'user_set', 'task', 'system');

    // The types in each group of the Change History's Item Type menu, in the menu's order
    const TYPE_GROUPS = array(
        'items' => array('domain', 'subdomain', 'hosting', 'ssl', 'watch'),
        'assets' => array('registrar', 'reg_acct', 'host_prov', 'host_acct', 'ssl_prov', 'ssl_acct', 'owner', 'category',
            'market', 'dns', 'ip', 'dom_fee', 'host_fee', 'ssl_fee', 'host_type', 'ssl_type'),
        'segments' => array('segment'),
        'fields' => array('dom_field', 'host_field', 'ssl_field'),
        'admin' => array('setting', 'sso', 'user', 'user_set', 'task', 'system'));

    /*
     * The recorded columns of each item type, and how each compares: 'text' as stored, 'long' (notes) by hash and length,
     * 'date' as Y-m-d (an unset date as blank), 'id' and 'int' as whole numbers (an id also keeps the referenced asset's name), 'cost' as a
     * two-decimal amount with its fee's currency, and 'money' (a fee's own amounts, from 5.0.0) as a two-decimal amount
     * with the row's own currency_id, read in the same capture. 'raw' (from 5.01.0, a domain's Redirects To) compares as
     * 'text' but is stored as plain ASCII rather than HTML-escaped text, so it's shown and exported exactly as stored,
     * never decoded first (see RAW_FIELDS). A secret is never here: see SECRET. Everything else (fee_id, fee_fixed, tld, the insert-only columns,
     * update_time, and the registry status columns) isn't recorded. A watched domain's check results (its stage, expiry
     * date, registrar, and statuses) are recorded with ChangeHistoryOperation::record() by WatchCheck, not compared.
     */
    const FIELDS = array(
        'domain' => array('domain' => 'text', 'account_id' => 'id', 'owner_id' => 'id', 'registrar_id' => 'id',
            'expiry_date' => 'date', 'cat_id' => 'id', 'dns_id' => 'id', 'ip_id' => 'id', 'service_id' => 'id',
            'function' => 'text', 'notes' => 'long', 'autorenew' => 'int', 'privacy' => 'int', 'active' => 'int',
            'total_cost' => 'cost', 'redirect_url' => 'raw', 'redirect_type' => 'int', 'for_sale' => 'int',
            'asking_price' => 'text', 'min_offer' => 'text', 'sale_currency_id' => 'id', 'for_sale_date' => 'date',
            'status_date' => 'date', 'renewal_decision' => 'int', 'renewal_decision_expiry' => 'date',
            'renewal_decision_date' => 'date'),
        'ssl' => array('name' => 'text', 'domain_id' => 'id', 'subdomain_id' => 'id', 'account_id' => 'id', 'owner_id' => 'id',
            'ssl_provider_id' => 'id', 'type_id' => 'id', 'ip_id' => 'id', 'cat_id' => 'id', 'expiry_date' => 'date',
            'order_expiry_date' => 'date', 'notes' => 'long', 'active' => 'int', 'total_cost' => 'cost'),
        'hosting' => array('name' => 'text', 'account_id' => 'id', 'owner_id' => 'id', 'hosting_id' => 'id',
            'type_id' => 'id', 'ip_id' => 'id', 'cat_id' => 'id', 'hostname' => 'text', 'billing_term' => 'int',
            'renewal_day' => 'int', 'expiry_date' => 'date', 'autorenew' => 'int', 'notes' => 'long', 'active' => 'int',
            'total_cost' => 'cost'),
        'watch' => array('reason' => 'text', 'notes' => 'long', 'archived' => 'int'),
        'subdomain' => array('subdomain' => 'text', 'domain_id' => 'id', 'ip_id' => 'id', 'active' => 'int', 'notes' => 'long'),
        // From 5.0.0, the audit trail. A registrar account's account_id is the registrar's own account number, compared as
        // text, unless its registrar keeps a secret there (see ChangeHistoryOperation::readImages()).
        'registrar' => array('name' => 'text', 'url' => 'text', 'api_registrar_id' => 'id', 'notes' => 'long'),
        'reg_acct' => array('owner_id' => 'id', 'registrar_id' => 'id', 'username' => 'text', 'email_address' => 'text',
            'account_id' => 'text', 'reseller' => 'int', 'api_ip_id' => 'id'),
        'ssl_prov' => array('name' => 'text', 'url' => 'text', 'notes' => 'long'),
        'ssl_acct' => array('owner_id' => 'id', 'ssl_provider_id' => 'id', 'username' => 'text', 'email_address' => 'text',
            'reseller' => 'int'),
        'host_prov' => array('name' => 'text', 'url' => 'text', 'notes' => 'long'),
        'host_acct' => array('owner_id' => 'id', 'hosting_id' => 'id', 'username' => 'text', 'email_address' => 'text',
            'reseller' => 'int'),
        'owner' => array('name' => 'text', 'notes' => 'long'),
        'category' => array('name' => 'text', 'stakeholder' => 'text', 'notes' => 'long'),
        'market' => array('name' => 'text', 'url' => 'text', 'notes' => 'long'),
        'dns' => array('name' => 'text', 'dns1' => 'text', 'dns2' => 'text', 'dns3' => 'text', 'dns4' => 'text', 'dns5' => 'text',
            'dns6' => 'text', 'dns7' => 'text', 'dns8' => 'text', 'dns9' => 'text', 'dns10' => 'text', 'ip1' => 'text',
            'ip2' => 'text', 'ip3' => 'text', 'ip4' => 'text', 'ip5' => 'text', 'ip6' => 'text', 'ip7' => 'text', 'ip8' => 'text',
            'ip9' => 'text', 'ip10' => 'text', 'notes' => 'long'),
        'ip' => array('name' => 'text', 'ip' => 'text', 'rdns' => 'text', 'notes' => 'long'),
        'dom_fee' => array('registrar_id' => 'id', 'tld' => 'text', 'initial_fee' => 'money', 'renewal_fee' => 'money',
            'transfer_fee' => 'money', 'privacy_fee' => 'money', 'misc_fee' => 'money', 'currency_id' => 'id'),
        'ssl_fee' => array('ssl_provider_id' => 'id', 'type_id' => 'id', 'initial_fee' => 'money', 'renewal_fee' => 'money',
            'misc_fee' => 'money', 'currency_id' => 'id'),
        'host_fee' => array('hosting_id' => 'id', 'type_id' => 'id', 'billing_term' => 'int', 'initial_fee' => 'money',
            'renewal_fee' => 'money', 'misc_fee' => 'money', 'currency_id' => 'id'),
        'ssl_type' => array('type' => 'text', 'notes' => 'long'),
        'host_type' => array('type' => 'text', 'notes' => 'long'),
        'dom_field' => array('name' => 'text', 'type_id' => 'id', 'description' => 'text', 'notes' => 'long'),
        'ssl_field' => array('name' => 'text', 'type_id' => 'id', 'description' => 'text', 'notes' => 'long'),
        'host_field' => array('name' => 'text', 'type_id' => 'id', 'description' => 'text', 'notes' => 'long'),
        'segment' => array('name' => 'text', 'description' => 'long', 'notes' => 'long'),
        'setting' => array('email_address' => 'text', 'expiration_days' => 'int', 'email_signature' => 'id',
            'currency_converter' => 'text', 'use_smtp' => 'int', 'smtp_server' => 'text', 'smtp_protocol' => 'text',
            'smtp_port' => 'text', 'smtp_email_address' => 'text', 'smtp_username' => 'text', 'debug_mode' => 'int',
            'local_php_log' => 'int', 'two_factor_required' => 'int', 'password_sign_in_admins_only' => 'int', 'history_retention_months' => 'int', 'sign_in_log_days' => 'int',
            'use_watch_list' => 'int', 'full_url' => 'text', 'default_category_domains' => 'id', 'default_category_ssl' => 'id',
            'default_category_hosting' => 'id', 'default_dns' => 'id', 'default_host' => 'id',
            'default_ip_address_domains' => 'id', 'default_ip_address_ssl' => 'id', 'default_ip_address_hosting' => 'id',
            'default_owner_domains' => 'id', 'default_owner_ssl' => 'id', 'default_owner_hosting' => 'id',
            'default_registrar' => 'id', 'default_registrar_account' => 'id', 'default_ssl_provider_account' => 'id',
            'default_ssl_type' => 'id', 'default_ssl_provider' => 'id', 'default_hosting_provider_account' => 'id',
            'default_hosting_type' => 'id', 'health_checks' => 'text', 'for_sale_title' => 'text', 'for_sale_intro' => 'text',
            'for_sale_contact' => 'text', 'for_sale_language' => 'text', 'record_renewals' => 'int', 'allow_calendar_feeds' => 'int'),
        'user' => array('first_name' => 'text', 'last_name' => 'text', 'username' => 'text', 'email_address' => 'text',
            'admin' => 'int', 'read_only' => 'int', 'active' => 'int', 'password_sign_in' => 'int', 'sso_allowed' => 'int'),
        // The single sign-on provider's settings (from 5.0.0, see Sso)
        'sso' => array('active' => 'int', 'name' => 'text', 'issuer' => 'text', 'client_id' => 'text', 'client_auth' => 'text',
            'scopes' => 'text', 'link_by_email' => 'int', 'create_users' => 'int', 'allowed_domains' => 'long',
            'group_roles' => 'int', 'groups_claim' => 'text', 'admin_group' => 'text', 'readwrite_group' => 'text',
            'readonly_group' => 'text', 'require_mfa' => 'int', 'provider_logout' => 'int', 'session_hours' => 'int'),
        'user_set' => array('default_language' => 'text', 'default_currency' => 'text', 'default_timezone' => 'text',
            'default_category_domains' => 'id', 'default_category_ssl' => 'id', 'default_category_hosting' => 'id',
            'default_dns' => 'id', 'default_host' => 'id', 'default_ip_address_domains' => 'id', 'default_ip_address_ssl' => 'id',
            'default_ip_address_hosting' => 'id', 'default_owner_domains' => 'id', 'default_owner_ssl' => 'id',
            'default_owner_hosting' => 'id', 'default_registrar' => 'id', 'default_registrar_account' => 'id',
            'default_ssl_provider_account' => 'id', 'default_ssl_type' => 'id', 'default_ssl_provider' => 'id',
            'default_hosting_provider_account' => 'id', 'default_hosting_type' => 'id', 'expiration_emails' => 'int',
            'number_of_domains' => 'int', 'number_of_ssl_certs' => 'int', 'number_of_hosting_services' => 'int',
            'display_domain_owner' => 'int', 'display_domain_registrar' => 'int', 'display_domain_account' => 'int',
            'display_domain_expiry_date' => 'int', 'display_domain_category' => 'int', 'display_domain_dns' => 'int',
            'display_domain_host' => 'int', 'display_domain_ip' => 'int', 'display_domain_tld' => 'int',
            'display_domain_fee' => 'int', 'display_domain_lock' => 'int', 'display_domain_live_dns' => 'int',
            'display_domain_health' => 'int', 'display_domain_for_sale' => 'int', 'display_domain_asking_price' => 'int',
            'display_domain_min_offer' => 'int', 'display_domain_listed_on' => 'int', 'display_domain_offers' => 'int',
            'display_domain_highest_offer' => 'int', 'display_domain_latest_offer' => 'int',
            'display_domain_renewal_decision' => 'int',
            'display_ssl_owner' => 'int', 'display_ssl_provider' => 'int', 'display_ssl_account' => 'int',
            'display_ssl_domain' => 'int', 'display_ssl_type' => 'int', 'display_ssl_expiry_date' => 'int',
            'display_ssl_order_expiry_date' => 'int',
            'display_ssl_ip' => 'int', 'display_ssl_category' => 'int', 'display_ssl_fee' => 'int',
            'display_hosting_owner' => 'int', 'display_hosting_provider' => 'int', 'display_hosting_account' => 'int',
            'display_hosting_type' => 'int', 'display_hosting_expiry_date' => 'int', 'display_hosting_ip' => 'int',
            'display_hosting_category' => 'int', 'display_hosting_fee' => 'int', 'display_inactive_assets' => 'int',
            'display_dw_intro_page' => 'int', 'display_getting_started' => 'int', 'dark_mode' => 'int'),
        'task' => array('active' => 'int', 'interval' => 'text', 'expression' => 'text', 'timezone' => 'text'),
        'system' => array());

    /*
     * Secrets, recorded as Changed only: a row says the value changed, never the value, a hash of it, or its length, and
     * a create or delete snapshot leaves it out (see ChangeHistoryOperation). An account's notes are here too, since
     * they're the likeliest place for a pasted key or password.
     */
    const SECRET = array(
        'reg_acct' => array('password', 'api_key', 'api_secret', 'api_app_name', 'reseller_id', 'notes'),
        'ssl_acct' => array('password', 'reseller_id', 'notes'),
        'host_acct' => array('reseller_id', 'notes'),
        'setting' => array('smtp_password'),
        'sso' => array('client_secret'));

    /*
     * The secrets stored encrypted (see SecretBox): compared by a hash of the opened value, in PHP, since a value sealed
     * again has new stored bytes but holds the same value (see ChangeHistoryOperation::readImages()). A registrar
     * account's Account ID is opened too, so a plain one is recorded as its text, never its envelope. The other SECRET
     * columns, which aren't encrypted, keep their hash worked out by the database.
     */
    const ENCRYPTED = array(
        'reg_acct' => array('password', 'api_key', 'api_secret', 'account_id'),
        'ssl_acct' => array('password'),
        'setting' => array('smtp_password'),
        'sso' => array('client_secret'));

    /*
     * The columns of each audited table that are never recorded: the row's id and update time, hashes and tokens, the
     * stored columns whose changes are recorded as derived events (a user's password and two-factor columns),
     * bookkeeping DomainMOD writes as it runs, and fixed metadata it sets itself. A unit test checks that every column
     * of each audited table is in exactly one of FIELDS, SECRET, SNAPSHOT_FACTS, or NEVER, so a new column has to be
     * placed.
     */
    const NEVER = array(
        'subdomain' => array('id', 'update_time'),
        'registrar' => array('id', 'update_time'),
        'reg_acct' => array('id', 'update_time'),
        'ssl_prov' => array('id', 'update_time'),
        'ssl_acct' => array('id', 'update_time'),
        'host_prov' => array('id', 'update_time'),
        'host_acct' => array('id', 'update_time'),
        'owner' => array('id', 'update_time'),
        'category' => array('id', 'update_time'),
        'market' => array('id', 'update_time'),
        // Counted from dns1 to dns10 whenever a profile is saved
        'dns' => array('id', 'number_of_servers', 'update_time'),
        'ip' => array('id', 'update_time'),
        'dom_fee' => array('id', 'fee_fixed', 'update_time'),
        'ssl_fee' => array('id', 'fee_fixed', 'update_time'),
        'host_fee' => array('id', 'fee_fixed', 'update_time'),
        'ssl_type' => array('id', 'update_time'),
        'host_type' => array('id', 'update_time'),
        'dom_field' => array('id', 'update_time'),
        'ssl_field' => array('id', 'update_time'),
        'host_field' => array('id', 'update_time'),
        // The raw list (recorded only as the Domains field) and the count the clean-up refreshes
        'segment' => array('id', 'segment', 'number_of_domains', 'update_time'),
        // db_version is recorded only by Upgrade::database()'s derived field, and the rest is bookkeeping and the
        // Dashboard suggestions' one-time flags
        'setting' => array('id', 'db_version', 'upgrade_available', 'latest_version', 'latest_version_checked',
            'cron_last_run', 'cron_raise_paused_until', 'refresh_suggestion', 'ssl_find_suggestion', 'mfa_key_suggestion', 'dynadot_secret_suggestion',
            'current_key_fingerprint', 'key_history', 'sign_in_limit_key', 'notify_fanout_batch', 'notify_housekeeping_batch',
            'notify_stuck_history_id', 'notify_stuck_attempts', 'notify_run_count', 'insert_time', 'update_time'),
        // The stored discovery document and keys and their bookkeeping, and the counters a save raises (see Sso)
        'sso' => array('id', 'discovery', 'jwks', 'cache_time', 'cache_attempt_time', 'cache_version', 'revision',
            'registration', 'update_time'),
        // The password and two-factor columns' changes are the derived events (see EVENT_FIELDS), and the rest is
        // sign-in bookkeeping, which belongs to the Sign-in Log
        'user' => array('id', 'password', 'new_password', 'number_of_logins', 'last_login', 'two_factor_secret',
            'two_factor_last_step', 'two_factor_failures', 'two_factor_locked_until', 'two_factor_stamp',
            'two_factor_codes_confirmed', 'two_factor_enabled_time', 'update_time', 'identity_key', 'sso_ever_linked',
            'ever_signed_in', 'password_proven', 'sso_link_code_hash', 'sso_link_code_until'),
        // The day a user's expiry email was last sent for, which the Task Scheduler writes as it runs
        'user_set' => array('id', 'expiration_email_day', 'update_time'),
        // A task's run bookkeeping and results, and the name, slug, and description DomainMOD sets itself
        'task' => array('id', 'name', 'slug', 'description', 'last_run', 'last_duration', 'next_run', 'sort_order',
            'is_running', 'last_result', 'last_error', 'failures', 'failing_since', 'last_success', 'scheduled_for', 'retries',
            'attempt', 'attempt_started', 'insert_time', 'update_time'));

    // Column names that must never be compared or recorded with their values, whatever list they turn up in (a unit test
    // checks FIELDS, SNAPSHOT_FACTS, and EXTRA_FIELDS against it)
    const SECRET_NAMES = array('password', 'api_key', 'api_secret', 'api_app_name', 'secret', 'token', 'two_factor_secret',
        'two_factor_stamp', 'code_hash', 'token_hash', 'smtp_password', 'reseller_id', 'new_password');

    // The fields that follow the account: recorded only when they change without the account changing
    // (Only the item types whose account_id is a reference follow one: a registrar account's account_id is the
    // registrar's own account number.)
    const FOLLOWS_ACCOUNT = array('domain' => array('owner_id', 'registrar_id'), 'ssl' => array('owner_id', 'ssl_provider_id'),
        'hosting' => array('owner_id', 'hosting_id'), 'watch' => array(), 'subdomain' => array(), 'registrar' => array(),
        'reg_acct' => array(), 'ssl_prov' => array(), 'ssl_acct' => array(), 'host_prov' => array(), 'host_acct' => array(),
        'owner' => array(), 'category' => array(), 'market' => array(), 'dns' => array(), 'ip' => array(), 'dom_fee' => array(), 'ssl_fee' => array(),
        'host_fee' => array(), 'ssl_type' => array(), 'host_type' => array(), 'dom_field' => array(), 'ssl_field' => array(),
        'host_field' => array(), 'segment' => array(), 'setting' => array(), 'sso' => array(), 'user' => array(), 'user_set' => array(),
        'task' => array(), 'system' => array());

    /*
     * The facts a create or delete snapshot keeps: the insert-only ones, and for a watched domain what its checks last
     * found, so a deleted entry's last known state can still be read
     */
    const SNAPSHOT_FACTS = array('domain' => array('creation_type_id', 'created_by', 'insert_time', 'tld'),
        'ssl' => array('creation_type_id', 'created_by', 'insert_time'),
        'hosting' => array('creation_type_id', 'created_by', 'insert_time'),
        'watch' => array('tld', 'stage', 'statuses', 'expiry_date', 'registration_date', 'registrar_name',
            'registrar_iana_id', 'moved_domain_id', 'created_by', 'insert_time'),
        'subdomain' => array('creation_type_id', 'created_by', 'insert_time'),
        // From 5.0.0, the audit trail's insert-only columns (a custom field's database column is set once, when it's
        // added, and a user's settings row belongs to one user)
        'registrar' => array('creation_type_id', 'created_by', 'insert_time'),
        'reg_acct' => array('creation_type_id', 'created_by', 'insert_time'),
        'ssl_prov' => array('creation_type_id', 'created_by', 'insert_time'),
        'ssl_acct' => array('creation_type_id', 'created_by', 'insert_time'),
        'host_prov' => array('creation_type_id', 'created_by', 'insert_time'),
        'host_acct' => array('creation_type_id', 'created_by', 'insert_time'),
        'owner' => array('creation_type_id', 'created_by', 'insert_time'),
        'category' => array('creation_type_id', 'created_by', 'insert_time'),
        'market' => array('creation_type_id', 'created_by', 'insert_time'),
        'dns' => array('creation_type_id', 'created_by', 'insert_time'),
        'ip' => array('creation_type_id', 'created_by', 'insert_time'),
        'dom_fee' => array('insert_time'),
        'ssl_fee' => array('insert_time'),
        'host_fee' => array('insert_time'),
        'ssl_type' => array('creation_type_id', 'created_by', 'insert_time'),
        'host_type' => array('creation_type_id', 'created_by', 'insert_time'),
        'dom_field' => array('field_name', 'creation_type_id', 'created_by', 'insert_time'),
        'ssl_field' => array('field_name', 'creation_type_id', 'created_by', 'insert_time'),
        'host_field' => array('field_name', 'creation_type_id', 'created_by', 'insert_time'),
        'segment' => array('creation_type_id', 'created_by', 'insert_time'),
        'setting' => array(),
        'sso' => array('insert_time'),
        'user' => array('creation_type_id', 'created_by', 'insert_time'),
        'user_set' => array('user_id', 'insert_time'),
        'task' => array(),
        'system' => array());

    // Fields that aren't columns, recorded with ChangeHistoryOperation::record() by the code that owns them (fee_id is a
    // deleted fee cleared to "No fee", see FeeAssign::recordCleared(), db_version is Upgrade::database()'s, and domains is
    // a segment's domain list)
    const EXTRA_FIELDS = array('dns_servers', 'transfer_lock', 'registry_problem', 'epp_status', 'live_ns', 'live_ips',
        'issuer', 'stage', 'registrar', 'statuses', 'moved_domain_id', 'services', 'fee_id', 'db_version', 'domains',
        'redirect_state', 'redirect_found_http', 'redirect_found_https', 'listings', 'offers');

    /*
     * The fields stored as plain ASCII rather than HTML-escaped text (from 5.01.0, a domain's Redirects To and the
     * addresses its redirect check found, see RedirectCheck), shown and exported exactly as stored, never decoded, so an
     * address holding &amp; keeps it. The table search matches them against the term as typed.
     */
    const RAW_FIELDS = array('redirect_url', 'redirect_found_http', 'redirect_found_https');

    /*
     * The events (ChangeHistoryOperation::event()): changes with no old and new value to compare, each on its own field.
     * A user's password and two-factor events, the administration actions on the system item, and Clear Change History's
     * two permanent records (see PERMANENT_FIELDS).
     */
    const EVENT_FIELDS = array(
        'user' => array('password_changed', 'two_factor', 'authenticator_replaced', 'recovery_codes', 'devices_forgotten',
            'sso_linked', 'sso_unlinked', 'sso_link_code', 'sign_in_unlocked', 'calendar_feed'),
        'system' => array('clear_log', 'clear_queues', 'clear_processing', 'backup_made', 'history_clear',
            'history_clear_done', 'credentials_encrypted', 'key_used_again', 'encryption_stopped'));

    // Clear Change History's records, which no clear or pruning ever removes (see removePrefix())
    const PERMANENT_FIELDS = array('history_clear', 'history_clear_done');

    // A custom field's display preference in a user's settings (the field's type and definition id, see
    // ChangeHistoryOperation::recordDisplayColumns())
    const DISPLAY_FIELD_PREFIX = 'cf_display:';

    // Custom field types (custom_field_types.id) and how their values compare: Text Area by hash and length, and a Date or
    // Time Stamp left blank as blank (see normalize())
    const CUSTOM_FIELD_KINDS = array(1 => 'int', 2 => 'text', 3 => 'long', 4 => 'date', 5 => 'stamp', 6 => 'text');
    // The custom field type that's a check box (custom_field_types id 1)
    const CUSTOM_FIELD_CHECKBOX = 1;

    /*
     * The tables a full backup made by each version holds, by the version that changed the set, for the restore's check
     * of whether a dump is complete (see RestoreHistory). The entry that applies is the newest one at or below the
     * dump's version. The Data Warehouse's runtime tables (dw_accounts, dw_dns_zones, dw_dns_records), which the
     * warehouse rebuilds from its servers, aren't in it. A unit test compares the newest entry with install/go.php.
     */
    const BACKUP_TABLES = array(
        '4.27.0' => array('api_registrars', 'categories', 'change_history', 'change_operations', 'creation_types',
            'currencies', 'currency_conversions', 'custom_field_types', 'dns', 'domain_dns_check',
            'domain_field_data', 'domain_fields',
            'domain_queue', 'domain_queue_history', 'domain_queue_list', 'domain_queue_list_history', 'domain_queue_temp',
            'domain_refresh_status',
            'domains', 'dw_servers', 'fees', 'goal_activity', 'hosting', 'hosting_fees', 'hosting_provider_accounts',
            'hosting_service_field_data', 'hosting_service_fields', 'hosting_services', 'hosting_types', 'ip_addresses',
            'languages', 'log', 'owners',
            'registrar_accounts', 'registrars', 'scheduler', 'segment_data', 'segments', 'settings', 'ssl_accounts',
            'ssl_cert_field_data', 'ssl_cert_fields', 'ssl_cert_status', 'ssl_cert_types', 'ssl_certs', 'ssl_fees',
            'ssl_providers', 'ssl_queue', 'ssl_queue_history', 'timezones', 'user_recovery_codes',
            'user_remembered_devices', 'user_settings', 'users', 'watch_domains'),
        // 5.0.0: domain_hosting_services, a domain's hosting services (DomainHostingLinks), ssl_refresh_status, the
        // Refresh SSL Certificates task's schedule (SslRefresh), ssl_find_status, what Find Missing SSL Certificates
        // last found for each domain (SslFind), and subdomains, subdomain_hosting_services, and
        // ssl_find_subdomain_status (Subdomains), and sso_providers and user_identities (Sso)
        '5.0.0' => array('api_registrars', 'categories', 'change_history', 'change_operations', 'creation_types',
            'currencies', 'currency_conversions', 'custom_field_types', 'dns', 'domain_dns_check',
            'domain_field_data', 'domain_fields', 'domain_hosting_services',
            'domain_queue', 'domain_queue_history', 'domain_queue_list', 'domain_queue_list_history', 'domain_queue_temp',
            'domain_refresh_status',
            'domains', 'dw_servers', 'fees', 'goal_activity', 'hosting', 'hosting_fees', 'hosting_provider_accounts',
            'hosting_service_field_data', 'hosting_service_fields', 'hosting_services', 'hosting_types', 'ip_addresses',
            'languages', 'log', 'owners',
            'registrar_accounts', 'registrars', 'scheduler', 'segment_data', 'segments', 'settings', 'ssl_accounts',
            'ssl_cert_field_data', 'ssl_cert_fields', 'ssl_cert_status', 'ssl_cert_types', 'ssl_certs', 'ssl_fees',
            'ssl_find_status', 'ssl_find_subdomain_status', 'ssl_providers', 'ssl_queue', 'ssl_queue_history', 'ssl_refresh_status',
            'sso_providers', 'subdomain_hosting_services', 'subdomains', 'timezones', 'user_identities', 'user_recovery_codes',
            'user_remembered_devices', 'user_settings', 'users', 'watch_domains'),
        // 5.01.0: domain_redirect_check, each redirect domain's latest redirect check (RedirectCheck), sign_in_log, the
        // Sign-in Log (SignInLog), marketplaces and domain_listings, the Marketplaces list and each domain's listings
        // (DomainInvesting), domain_offers, the offers log (DomainOffers), and domain_transactions, Profit and Loss's ledger
        // (DomainLedger). sign_in_limits and calendar_feeds are runtime tables, backed up empty (see RUNTIME_TABLES).
        '5.01.0' => array('api_registrars', 'categories', 'change_history', 'change_operations', 'creation_types',
            'currencies', 'currency_conversions', 'custom_field_types', 'dns', 'domain_dns_check',
            'domain_field_data', 'domain_fields', 'domain_hosting_services',
            'domain_listings', 'domain_offers', 'domain_queue', 'domain_queue_history', 'domain_queue_list', 'domain_queue_list_history',
            'domain_queue_temp', 'domain_redirect_check', 'domain_refresh_status', 'domain_transactions',
            'domains', 'dw_servers', 'fees', 'goal_activity', 'hosting', 'hosting_fees', 'hosting_provider_accounts',
            'hosting_service_field_data', 'hosting_service_fields', 'hosting_services', 'hosting_types', 'ip_addresses',
            'languages', 'log', 'marketplaces', 'owners',
            'registrar_accounts', 'registrars', 'scheduler', 'segment_data', 'segments', 'settings', 'sign_in_log', 'ssl_accounts',
            'ssl_cert_field_data', 'ssl_cert_fields', 'ssl_cert_status', 'ssl_cert_types', 'ssl_certs', 'ssl_fees',
            'ssl_find_status', 'ssl_find_subdomain_status', 'ssl_providers', 'ssl_queue', 'ssl_queue_history', 'ssl_refresh_status',
            'sso_providers', 'subdomain_hosting_services', 'subdomains', 'timezones', 'user_identities', 'user_recovery_codes',
            'user_remembered_devices', 'user_settings', 'users', 'watch_domains'));

    /*
     * Tables that hold only short-lived state, backed up with their structure but none of their rows (the backup's
     * no-data setting), left out of BACKUP_TABLES and the restore's completeness check, and emptied by every restore:
     * the sign-in limits (SignInLimit), the calendar feeds (CalendarFeed), so no feed reset or turned off after a
     * backup can work again, and from 5.01.0 the notification tables (Notify), so a restore removes every channel, and
     * For Sale publishing's settings (ForSalePublish), so no restore brings back another server's sign-in details
     */
    const RUNTIME_TABLES = array('sign_in_limits', 'calendar_feeds', 'notification_channels', 'notification_outbox',
        'notification_deliveries', 'notification_tests', 'notification_slow_ops', 'for_sale_publish');

    // Whether the history is on, by connection, worked out once per request (see isAvailable())
    protected static $available = array();

    protected $pdo;

    // $pdo is the shared connection (Database::getInstance()->cnxx), or a test's stand-in for it
    public function __construct($pdo)
    {
        $this->pdo = $pdo;
    }

    /*
     * Starts an action, inside the caller's transaction (it throws without one, so a write site that has none is found in
     * testing). Before the database update that adds the history, or while the start marker is missing, it returns an
     * operation that records nothing, so the write still goes ahead. It throws when a restore is in progress or the
     * restore lock is busy (see RestoreLock::forWrite()), so the caller's write rolls back.
     */
    public function start($source, $user_id, $action = '', $note = '', $note_code = '')
    {
        if (!$this->pdo->inTransaction()) {
            throw new \LogicException('The Change History has to start inside a transaction');
        }

        $available = self::isAvailable($this->pdo);
        RestoreLock::forWrite($available);

        return new ChangeHistoryOperation($this->pdo, $available, $source, (int) $user_id, (string) $action,
            (string) $note, (string) $note_code);
    }

    /*
     * Whether the history is recorded and shown: both tables exist and the start marker (written in the same
     * transaction as the database version, by the upgrade, a fresh install, or a restore's cleanup) is there. Worked out
     * once per request and connection. A database without the tables, or without the marker's columns, answers false,
     * and any other database error (such as a lock timeout) is thrown, so a write stops rather than going unrecorded.
     */
    public static function isAvailable($pdo)
    {
        $key = spl_object_id($pdo);
        if (isset(self::$available[$key])) return self::$available[$key];

        /*
         * A locking read, so a write site's check inside its transaction never opens the transaction's snapshot before
         * the write site's own locking reads (a plain read would, and later plain reads would then see the rows as they
         * were before those locks). The start marker is the first operation row (it's written into empty tables, and
         * pruning never removes it), so it's read as the lowest id: that locks only the gap below it, while every new
         * operation row goes in above the highest id, so the check never holds up another action's insert. A marker
         * that isn't first (which nothing writes) is looked for through the (source, action) index instead. The changes
         * table is checked in the table catalogue.
         */
        try {
            $stmt = $pdo->query("
                SELECT source, `action`
                FROM change_operations
                ORDER BY id
                LIMIT 1
                LOCK IN SHARE MODE");
            $first = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $available = is_array($first) && $first['source'] === 'system' && $first['action'] === 'history_started';
            if (!$available && is_array($first)) {
                $stmt = $pdo->query("
                    SELECT id
                    FROM change_operations
                    WHERE source = 'system'
                      AND `action` = 'history_started'
                    LIMIT 1
                    LOCK IN SHARE MODE");
                $available = $stmt->fetchColumn() !== false;
                $stmt->closeCursor();
            }
            if ($available) {
                $stmt = $pdo->query("
                    SELECT count(*)
                    FROM INFORMATION_SCHEMA.TABLES
                    WHERE TABLE_SCHEMA = DATABASE()
                      AND TABLE_NAME = 'change_history'");
                $available = (int) $stmt->fetchColumn() > 0;
                $stmt->closeCursor();
            }
        } catch (\PDOException $e) {
            // Only a missing table or column (before the database update, or a restore part-way) means no history. Any
            // other error, such as a lock timeout, stops the write rather than letting it go unrecorded.
            if (!in_array((int) ($e->errorInfo[1] ?? 0), array(1054, 1146), true)) throw $e;
            $available = false;
        }

        return self::$available[$key] = $available;
    }

    // Forgets what isAvailable() worked out, after the history's tables or markers change (a restore's cleanup)
    public static function forgetAvailability()
    {
        self::$available = array();
    }

    // The fields of an item type a capture reads (its secrets as 'secret', see SECRET), limited to $only when it's given
    // (unknown names are left out)
    public static function fields($type, $only = null)
    {
        $fields = self::FIELDS[$type];
        foreach (self::SECRET[$type] ?? array() as $secret) $fields[$secret] = 'secret';
        // From the 5.0.0 update, a domain's hosting services are link rows (DomainHostingLinks), recorded as 'services'
        // by the code that writes them (ChangeHistoryOperation::recordServices()), and domains.service_id is gone
        if ($type === 'domain' && DomainHostingLinks::isAvailable()) unset($fields['service_id']);
        // A domain's Redirects To and Redirect Type, System Settings' Domain Health switches, and the Health column's
        // Display Setting come with the 5.01.0 update's columns (DomainHealth), each recorded only while they're there
        if (in_array($type, array('domain', 'setting', 'user_set'), true) && !DomainHealth::isAvailable()) {
            unset($fields['redirect_url'], $fields['redirect_type'], $fields['health_checks'], $fields['display_domain_health']);
        }
        // A certificate's Order Expiry Date and its column's Display Setting come with the 5.01.0 update's columns
        // (SslOrderDate), each recorded only while they're there
        if (in_array($type, array('ssl', 'user_set'), true) && !SslOrderDate::isAvailable()) {
            unset($fields['order_expiry_date'], $fields['display_ssl_order_expiry_date']);
        }
        // A domain's for-sale details, the For Sale List's text, and the four for-sale columns' Display Settings come with
        // the 5.01.0 update's domain investing columns (DomainInvesting), each recorded only while they're there
        if (in_array($type, array('domain', 'setting', 'user_set'), true) && !DomainInvesting::isAvailable()) {
            unset($fields['for_sale'], $fields['asking_price'], $fields['min_offer'], $fields['sale_currency_id'],
                $fields['for_sale_date'], $fields['for_sale_title'], $fields['for_sale_intro'], $fields['for_sale_contact'],
                $fields['for_sale_language'], $fields['display_domain_for_sale'], $fields['display_domain_asking_price'],
                $fields['display_domain_min_offer'], $fields['display_domain_listed_on']);
        }
        // A domain's Status Date comes with Profit and Loss's two status columns, recorded whenever they're there (the
        // same check as the status writes, DomainLedger::statusColumnsAvailable()), and System Settings' "Record
        // Renewals" default with the ledger itself (DomainLedger::isAvailable())
        if ($type === 'domain' && !DomainLedger::statusColumnsAvailable()) unset($fields['status_date']);
        if ($type === 'setting' && !DomainLedger::isAvailable()) unset($fields['record_renewals']);
        // The offers log's three Display Settings come with it (DomainOffers)
        if ($type === 'user_set' && !DomainOffers::isAvailable()) {
            unset($fields['display_domain_offers'], $fields['display_domain_highest_offer'], $fields['display_domain_latest_offer']);
        }
        // A domain's renewal decision and the Renewal Decision column's Display Setting come with Renew or Drop's columns
        // (DomainInvesting's 'decision' part, see RenewalDecision)
        if (in_array($type, array('domain', 'user_set'), true) && !RenewalDecision::isAvailable()) {
            unset($fields['renewal_decision'], $fields['renewal_decision_expiry'], $fields['renewal_decision_date'],
                $fields['display_domain_renewal_decision']);
        }
        // A certificate's subdomain comes with the 5.0.0 update's subdomains (Subdomains)
        if ($type === 'ssl' && !Subdomains::isAvailable()) unset($fields['subdomain_id']);
        // A user's Password Sign-In and Single Sign-On, and System Settings' Password Sign-In, come with the 5.0.0
        // update's single sign-on columns (Sso), each recorded wherever its column is there
        if ($type === 'user' || $type === 'setting') {
            try {
                $pdo = Database::getInstance()->cnxx;
                if ($type === 'user') {
                    foreach (array('password_sign_in', 'sso_allowed') as $column) {
                        if (!Sso::hasUserColumn($pdo, $column)) unset($fields[$column]);
                    }
                } elseif (!Sso::hasAdminsOnlyColumn($pdo)) {
                    unset($fields['password_sign_in_admins_only']);
                }
            } catch (\Throwable $e) {
                unset($fields['password_sign_in'], $fields['sso_allowed'], $fields['password_sign_in_admins_only']);
            }
        }
        if ($only === null) return $fields;
        return array_intersect_key($fields, array_flip($only));
    }

    /*
     * A value as it's compared and stored: dates as Y-m-d, time stamps as stored, amounts as two-decimal strings, ids and
     * flags as whole numbers, and text as stored, with NULL as ''. A date or time stamp that was never set (Time::isUnset(),
     * such as the column default 1970-01-01 or the zero date a blank custom field is saved as) is '', so it shows blank
     * and a move between those placeholders isn't a change. Long values are compared by hash and length instead (see
     * same()).
     */
    public static function normalize($kind, $value)
    {
        if ($value === null) $value = '';
        if (($kind === 'date' || $kind === 'stamp') && Time::isUnset($value)) return '';
        if ($kind === 'date') return substr(trim((string) $value), 0, 10);
        if ($kind === 'cost' || $kind === 'money') return number_format((float) $value, 2, '.', '');
        if ($kind === 'id' || $kind === 'int') return (string) (int) $value;
        return (string) $value;
    }

    /*
     * Whether two captured values are the same. Each is array('v' => value, 'h' => hash, 'l' => length, 'd' => display):
     * a long value compares by its full value's SHA-256 and length, a secret by its SHA-256 alone (kept in memory only,
     * see ChangeHistoryOperation), a cost or a fee's amount by its amount and currency, and anything else by its
     * normalised value.
     */
    public static function same($kind, array $old, array $new)
    {
        if ($kind === 'long') return (string) $old['h'] === (string) $new['h'] && (int) $old['l'] === (int) $new['l'];
        if ($kind === 'secret') return (string) $old['h'] === (string) $new['h'];
        if ($kind === 'cost' || $kind === 'money') {
            return self::normalize('cost', $old['v']) === self::normalize('cost', $new['v'])
                && (string) $old['d'] === (string) $new['d'];
        }
        return self::normalize($kind, $old['v']) === self::normalize($kind, $new['v']);
    }

    /*
     * The longest start of $text that fits in $bytes bytes, cut on a character boundary (never part-way through a UTF-8
     * character), as array(text, whether anything was cut)
     */
    public static function cut($text, $bytes)
    {
        $text = (string) $text;
        if (strlen($text) <= $bytes) return array($text, false);
        if ($bytes <= 0) return array('', $text !== '');

        $kept = substr($text, 0, $bytes);
        // Step back over a character the cut split: continuation bytes are 10xxxxxx
        $end = strlen($kept);
        $start = $end;
        while ($start > 0 && (ord($kept[$start - 1]) & 0xC0) === 0x80) $start--;
        if ($start > 0) {
            $lead = ord($kept[$start - 1]);
            $need = $lead >= 0xF0 ? 4 : ($lead >= 0xE0 ? 3 : ($lead >= 0xC0 ? 2 : 1));
            if ($end - ($start - 1) < $need) $kept = substr($kept, 0, $start - 1);
        }
        return array($kept, true);
    }

    /*
     * A create or delete row's snapshot as JSON, within SNAPSHOT_BYTES. $values maps each key (the field code for a
     * column, 'cf:<field_name>' for a custom field, 'fact:<name>' for an insert-only fact) to array('v' => value,
     * 'd' => display, 'long' => whether it's long text, 'cut' => whether the capture already cut it, 'name' => a custom
     * field's name, 'cb' => whether a custom field is a check box). Every short value goes in first (custom field entries are left out when they'd crowd out the rest,
     * see below), and what's left is shared fairly among the long values, each cut on a character boundary to its share,
     * so a long note can't push out a later short field. A value is marked as cut whenever the capture's 64 KB prefix or
     * the share removed text. Shares are measured as JSON-encoded bytes, and the finished JSON is checked: if it's still
     * over, the long values are cut further until it fits.
     */
    public static function snapshotJson(array $values, $limit = self::SNAPSHOT_BYTES)
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        $entry = function ($value, $text, $cut) {
            $out = array('v' => $text);
            if ((string) ($value['d'] ?? '') !== '') $out['d'] = (string) $value['d'];
            if (isset($value['name'])) $out['name'] = (string) $value['name'];
            if (!empty($value['cb'])) $out['cb'] = 1;
            if ($cut) $out['cut'] = 1;
            return $out;
        };

        $snapshot = array();
        $long = array();
        foreach ($values as $key => $value) {
            if (!empty($value['long'])) {
                $long[] = $key;
                $snapshot[$key] = $entry($value, '', !empty($value['cut']));
            } else {
                $snapshot[$key] = $entry($value, (string) $value['v'], !empty($value['cut']));
            }
        }

        /*
         * Short values usually fit, but hundreds of custom fields with long labels may not: custom field entries are then
         * left out from the end, short ones first and then Text Areas (the item's own fields always stay), until the rest
         * takes at most half the limit when there are long values to share the rest, or the whole limit when there aren't.
         * '_cut' marks a snapshot that left entries out.
         */
        $trim = function (array $snapshot, array $long, $room) use ($flags) {
            $custom = array_filter(array_keys($snapshot), function ($key) {
                return strpos((string) $key, 'cf:') === 0;
            });
            $optional = array_merge(array_values(array_intersect($custom, $long)), array_values(array_diff($custom, $long)));
            while (strlen(json_encode($snapshot, $flags)) > $room && $optional) {
                unset($snapshot[array_pop($optional)]);
                $snapshot['_cut'] = 1;
            }
            return array($snapshot, array_values(array_filter($long, function ($key) use ($snapshot) {
                return isset($snapshot[$key]);
            })));
        };
        list($snapshot, $long) = $trim($snapshot, $long, $long ? (int) floor($limit / 2) : $limit);

        if (!$long) return json_encode($snapshot, $flags);

        // The room left is shared fairly: a value shorter than its share takes only what it needs, and what it leaves is
        // shared among the longer ones
        $base = strlen(json_encode($snapshot, $flags));
        $room = max(0, $limit - $base - 16 * count($long));
        $sizes = array();
        foreach ($long as $key) $sizes[$key] = strlen(json_encode((string) $values[$key]['v'], $flags)) - 2;
        asort($sizes);
        $shares = array();
        $left = count($sizes);
        foreach ($sizes as $key => $size) {
            $shares[$key] = min($size, (int) floor($room / $left));
            $room -= $shares[$key];
            $left--;
        }

        for ($attempt = 0, $scale = 1.0; $attempt < 20; $attempt++, $scale *= 0.9) {
            foreach ($long as $key) {
                $text = (string) $values[$key]['v'];
                // JSON escaping can make a value longer than its bytes, so the share is measured encoded
                $fit = self::cutEncoded($text, (int) floor($shares[$key] * $scale), $flags);
                $snapshot[$key] = $entry($values[$key], $fit, !empty($values[$key]['cut']) || $fit !== $text);
            }
            $json = json_encode($snapshot, $flags);
            if (strlen($json) <= $limit) return $json;
        }

        foreach ($long as $key) $snapshot[$key] = $entry($values[$key], '', true);
        list($snapshot) = $trim($snapshot, $long, $limit);
        return json_encode($snapshot, $flags);
    }

    // The longest start of $text whose JSON-encoded form (without its quotes) fits in $bytes, on a character boundary
    protected static function cutEncoded($text, $bytes, $flags)
    {
        if (strlen(json_encode($text, $flags)) - 2 <= $bytes) return $text;
        list($fit) = self::cut($text, $bytes);
        while ($fit !== '' && strlen(json_encode($fit, $flags)) - 2 > $bytes) {
            list($fit) = self::cut($fit, (int) floor(strlen($fit) * 0.9));
        }
        return $fit;
    }

    /*
     * The retention setting, in months (0 is Forever), or the default when the column can't be read (before the database
     * update adds it)
     */
    public static function retentionMonths(\PDO $pdo)
    {
        try {
            $stmt = $pdo->query("SELECT history_retention_months FROM settings LIMIT 1");
            $months = $stmt->fetchColumn();
            $stmt->closeCursor();
            return $months === false ? self::DEFAULT_RETENTION_MONTHS : (int) $months;
        } catch (\Throwable $e) {
            return self::DEFAULT_RETENTION_MONTHS;
        }
    }

    /*
     * Removes history older than the retention setting, run by the daily cleanup under its shared restore lock, through
     * removePrefix(): a prefix of ids, never rows picked by time alone, so a delete row (which always has a higher id
     * than the changes it ends) is never removed while an earlier change to the same item is kept. Each batch checks the
     * setting again inside its transaction, with a shared lock, and the run stops if it changed (such as to Forever). A
     * run while Clear Change History holds the removal lock is skipped. Returns how many change rows it removed.
     */
    public function prune($budget = self::PRUNE_BUDGET, $now = null)
    {
        if (!self::isAvailable($this->pdo)) return 0;

        $lock = RestoreLock::shared();
        if ($lock['state'] !== 'held' || $lock['flag']) return 0;

        $months = self::retentionMonths($this->pdo);
        if ($months <= 0) return 0;

        $cutoff = self::monthsBefore($now ?? 'now', $months);
        // Pruning doesn't start at all with less than five seconds to spare
        $budget = self::budgetLeft($budget);
        if ($budget < 5) return 0;

        // Clearing and pruning never remove rows at the same time: a run while a clear holds the lock is skipped
        if (!self::lockRemoval($this->pdo, 0)) return 0;
        try {
            $run = $this->removePrefix($cutoff, null, $budget, function () use ($months) {
                // The setting, read with a shared lock inside the batch, so a change saved meanwhile (such as to
                // Forever) either commits first and stops this run, or waits for this batch
                $setting = $this->pdo->query("SELECT history_retention_months FROM settings LIMIT 1 LOCK IN SHARE MODE")->fetchColumn();
                return $setting !== false && (int) $setting === $months;
            });
        } finally {
            self::unlockRemoval($this->pdo);
        }

        return $run['removed'];
    }

    /*
     * The time a removal may take: $budget cut down to the time the request has left less a margin, so a scheduler run
     * with little time left still finishes its other steps, and never more than $cap seconds (when given), even when
     * PHP has no time limit
     */
    public static function budgetLeft($budget, $cap = null)
    {
        if ($cap !== null) $budget = min($budget, $cap);
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0) {
            $elapsed = microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
            $budget = min($budget, $limit - $elapsed - 15);
        }
        return $budget;
    }

    // The named lock pruning and Clear Change History both hold for their whole run (keyed by the database name, as the
    // other named locks are)
    public static function removalLockName()
    {
        return 'domainmod_history_removal_' . substr(md5(DB_NAME), 0, 12);
    }

    // Takes the removal lock, waiting up to $wait seconds, and says whether it got it
    public static function lockRemoval(\PDO $pdo, $wait)
    {
        $stmt = $pdo->prepare("SELECT GET_LOCK(:lock_name, :wait)");
        $stmt->bindValue('lock_name', self::removalLockName(), \PDO::PARAM_STR);
        $stmt->bindValue('wait', (int) $wait, \PDO::PARAM_INT);
        $stmt->execute();
        $got = (int) $stmt->fetchColumn() === 1;
        $stmt->closeCursor();
        return $got;
    }

    // Lets go of the removal lock (a failure, such as a lost connection, is ignored: the lock goes with it)
    public static function unlockRemoval(\PDO $pdo)
    {
        try {
            $stmt = $pdo->prepare("SELECT RELEASE_LOCK(:lock_name)");
            $stmt->bindValue('lock_name', self::removalLockName(), \PDO::PARAM_STR);
            $stmt->execute();
            $stmt->closeCursor();
        } catch (\Throwable $e) {
        }
    }

    // Whether a history row is one of Clear Change History's permanent records, which no removal ever takes
    public static function isPermanent(array $row)
    {
        return ($row['item_type'] ?? '') === 'system' && in_array((string) ($row['field'] ?? ''), self::PERMANENT_FIELDS, true);
    }

    // The SQL condition for rows that aren't permanent records (see isPermanent()), over change_history aliased $alias
    public static function notPermanentSql($alias = 'ch')
    {
        return "NOT (" . $alias . ".item_type = 'system' AND " . $alias . ".field IN ('" . implode("', '", self::PERMANENT_FIELDS) . "'))";
    }

    /*
     * The removal shared by pruning and Clear Change History, so the two can't drift: the oldest rows in id order, up
     * to the first one dated at or after $cutoff (a UTC time, or null for none) or above $bound (the highest id to
     * remove, or null for none), a batch of PRUNE_BATCH rows at a time, each in its own transaction, followed by the
     * operations it left with no changes (never the start and restore markers). Clear Change History's permanent records
     * are stepped past and kept. Each batch reads the next rows after the last batch's without locks, so it never waits
     * on another action's rows that aren't committed yet, and locks just the ones it removes, by primary key. It reads
     * one row more than it removes, so the batch that removes the last rows already knows they're the last (it reached
     * the cutoff or the bound, or no row is left after them), and $last($removed) then runs inside that batch's
     * transaction (Clear Change History writes its completion record there). A batch that finds the end with nothing to
     * remove still runs $last in its own transaction.
     *
     * $budget is the deadline for starting another batch, in seconds. $check, when given, runs inside each batch's
     * transaction first, and a false answer rolls the batch back and stops the run. RestoreLock::shared() is checked
     * before each batch as a second guard (the request's own restore gate is the first). A batch that gives up on a lock
     * wait or is chosen as a deadlock's victim rolls back and ends the run part-way, and any other error rolls back and is
     * thrown. Returns array('removed' => change rows removed, 'finished' => whether the run reached its end, 'stopped' =>
     * '' or why it stopped: 'budget', 'check', 'restore', or 'lock').
     */
    public function removePrefix($cutoff, $bound, $budget, ?callable $check = null, ?callable $last = null)
    {
        $started = microtime(true);
        $removed = 0;
        $after = 0;

        while (true) {

            if (microtime(true) - $started >= $budget) return array('removed' => $removed, 'finished' => false, 'stopped' => 'budget');
            $lock = RestoreLock::shared();
            if ($lock['state'] !== 'held' || $lock['flag']) return array('removed' => $removed, 'finished' => false, 'stopped' => 'restore');

            $this->pdo->beginTransaction();
            try {

                if ($check !== null && !$check()) {
                    $this->pdo->rollBack();
                    return array('removed' => $removed, 'finished' => false, 'stopped' => 'check');
                }

                $stmt = $this->pdo->prepare("
                    SELECT id, operation_id, changed_time, item_type, field
                    FROM change_history FORCE INDEX (PRIMARY)
                    WHERE id > :after
                    ORDER BY id
                    LIMIT " . (self::PRUNE_BATCH + 1));
                $stmt->bindValue('after', $after, \PDO::PARAM_INT);
                $stmt->execute();
                $fetched = $stmt->fetchAll(\PDO::FETCH_ASSOC);
                $stmt->closeCursor();

                // The batch's prefix: its rows up to the first one out of scope (dated at or after the cutoff, or above
                // the bound), at most PRUNE_BATCH of them, with the permanent records stepped past
                $rows = array();
                $processed = 0;
                $finished = false;
                $next_after = $after;
                $full = false;
                foreach ($fetched as $row) {
                    if (self::outOfScope($row, $cutoff, $bound)) {
                        $finished = true;
                        break;
                    }
                    // A row in scope past a full batch
                    if ($processed === self::PRUNE_BATCH) {
                        $full = true;
                        break;
                    }
                    $processed++;
                    $next_after = (int) $row['id'];
                    if (!self::isPermanent($row)) $rows[] = $row;
                }
                // Every row read was in scope and taken, and none is left after them. After a full batch, the rows that
                // follow are looked at past any permanent records in scope, so a batch followed only by those knows
                // it's the last.
                if (!$finished && !$full && $processed === count($fetched)) $finished = true;
                if ($full && !$this->moreToRemove($next_after, $cutoff, $bound)) $finished = true;

                if ($rows) {
                    $ids = array_map('intval', array_column($rows, 'id'));
                    /*
                     * Just those rows are locked, by primary key, before they're removed, IN_CHUNK ids per statement: a
                     * locking read of a long list can scan the whole index instead (MariaDB turns a list of 1,000 values or
                     * more into a derived table, in_predicate_conversion_threshold), waiting on every other action's rows
                     */
                    foreach (array_chunk($ids, self::IN_CHUNK) as $chunk) {
                        $this->pdo->query("
                            SELECT id
                            FROM change_history
                            WHERE id IN (" . implode(',', $chunk) . ")
                            FOR UPDATE")->closeCursor();
                    }
                    foreach (array_chunk($ids, self::IN_CHUNK) as $chunk) {
                        $this->pdo->exec("DELETE FROM change_history WHERE id IN (" . implode(',', $chunk) . ")");
                    }
                    $operation_ids = array_values(array_unique(array_map('intval', array_column($rows, 'operation_id'))));
                    foreach (array_chunk($operation_ids, self::IN_CHUNK) as $chunk) {
                        $this->pdo->exec("
                            DELETE FROM change_operations
                            WHERE id IN (" . implode(',', $chunk) . ")
                              AND source NOT IN ('system', 'restore')
                              AND NOT EXISTS (SELECT 1 FROM change_history AS ch WHERE ch.operation_id = change_operations.id)");
                    }
                }
                if ($finished && $last !== null) $last($removed + count($rows));
                $this->pdo->commit();

            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                // A lock wait given up on (1205) or a deadlock's victim (1213) ends the run part-way
                if ($e instanceof \PDOException && in_array((int) ($e->errorInfo[1] ?? 0), array(1205, 1213), true)) {
                    return array('removed' => $removed, 'finished' => false, 'stopped' => 'lock');
                }
                throw $e;
            }

            $removed += count($rows);
            $after = $next_after;
            if ($finished) return array('removed' => $removed, 'finished' => true, 'stopped' => '');

        }
    }

    // Whether a row is past the removal's end: dated at or after the cutoff, or above the bound (see removePrefix())
    protected static function outOfScope(array $row, $cutoff, $bound)
    {
        return ($bound !== null && (int) $row['id'] > (int) $bound) || ($cutoff !== null && (string) $row['changed_time'] >= $cutoff);
    }

    /*
     * Whether any row after $after is still to remove: the next rows in id order, stepping past permanent records in
     * scope, until one that's removable (true) or one out of scope, or the end of the table (false)
     */
    protected function moreToRemove($after, $cutoff, $bound)
    {
        while (true) {
            $stmt = $this->pdo->prepare("
                SELECT id, changed_time, item_type, field
                FROM change_history FORCE INDEX (PRIMARY)
                WHERE id > :after
                ORDER BY id
                LIMIT 100");
            $stmt->bindValue('after', (int) $after, \PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            foreach ($rows as $row) {
                if (self::outOfScope($row, $cutoff, $bound)) return false;
                if (!self::isPermanent($row)) return true;
                $after = (int) $row['id'];
            }
            if (count($rows) < 100) return false;
        }
    }

    /*
     * A segment's stored list (segments.segment, which Format::formatForMysql() keeps as quoted, comma-separated names)
     * as bare names, in the same form as the edit page's normalized submission (Format::cleanAndSplitDomains())
     */
    public static function decodeSegmentList($stored)
    {
        $stored = trim((string) $stored);
        if (strlen($stored) >= 2 && $stored[0] === "'" && substr($stored, -1) === "'") $stored = substr($stored, 1, -1);
        if ($stored === '') return array();
        return explode("','", $stored);
    }

    // A segment's domains as a sorted list of distinct names, so the same list always gives the same sample
    public static function segmentNames(array $names)
    {
        $names = array_values(array_unique(array_filter(array_map('strval', $names), 'strlen')));
        sort($names, SORT_STRING);
        return $names;
    }

    // The domains a segment's Save removed and added, as array(removed, added), each sorted (see segmentNames())
    public static function segmentListChange(array $old, array $new)
    {
        $old = self::segmentNames($old);
        $new = self::segmentNames($new);
        return array(array_values(array_diff($old, $new)), array_values(array_diff($new, $old)));
    }

    // The columns this version creates in each history table, for the restore's check of a restored table's shape
    const EXPECTED_COLUMNS = array(
        'change_operations' => array('id', 'source', 'action', 'user_id', 'username', 'note', 'note_code', 'item_count',
            'insert_time'),
        'change_history' => array('id', 'operation_id', 'item_type', 'item_id', 'item_name', 'change_type', 'field',
            'old_value', 'new_value', 'old_display', 'new_display', 'old_hash', 'old_length', 'snapshot', 'via', 'detail',
            'source', 'user_id', 'changed_time'));

    /*
     * The two tables' CREATE TABLE statements, the same as install/go.php's (a unit test checks they match), for the
     * restore's cleanup when a restored table is missing or lacks one of this version's columns
     */
    public static function tableSql()
    {
        return array(
            'change_operations' => "
            CREATE TABLE IF NOT EXISTS `change_operations` (
                `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                `source` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `action` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `user_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
                `username` VARCHAR(30) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `note` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
                `note_code` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `item_count` INT(10) UNSIGNED NOT NULL DEFAULT '0',
                `insert_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
                PRIMARY KEY  (`id`),
                KEY `insert_time` (`insert_time`),
                KEY `source_action` (`source`, `action`)
            ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1",
            'change_history' => "
            CREATE TABLE IF NOT EXISTS `change_history` (
                `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                `operation_id` INT(10) UNSIGNED NOT NULL,
                `item_type` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
                `item_id` INT(10) UNSIGNED NOT NULL,
                `item_name` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `change_type` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
                `field` VARCHAR(64) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `old_value` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
                `new_value` TEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
                `old_display` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `new_display` VARCHAR(255) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `old_hash` CHAR(64) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `old_length` INT(10) UNSIGNED NOT NULL DEFAULT '0',
                `snapshot` MEDIUMTEXT CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL,
                `via` VARCHAR(10) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `detail` VARCHAR(50) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `source` VARCHAR(20) CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL DEFAULT '',
                `user_id` INT(10) UNSIGNED NOT NULL DEFAULT '0',
                `changed_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
                `notified_time` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
                PRIMARY KEY  (`id`),
                UNIQUE KEY `operation_item` (`operation_id`, `item_type`, `item_id`, `field`, `change_type`),
                KEY `item` (`item_type`, `item_id`, `id`),
                KEY `item_life` (`item_type`, `item_id`, `change_type`, `id`),
                KEY `changed_time` (`changed_time`, `id`),
                KEY `source` (`source`, `changed_time`),
                KEY `user_id` (`user_id`, `changed_time`),
                KEY `field` (`field`, `changed_time`),
                KEY `notified_time` (`notified_time`, `id`)
            ) ENGINE=InnoDB  DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci AUTO_INCREMENT=1");
    }

    /*
     * Writes the start marker (a system operation with the action history_started) unless one is there, inside the
     * caller's transaction. $note_code ties a restore's fresh marker to its restore id ('started:<id>'), so a retried
     * cleanup doesn't write it twice.
     */
    public static function writeStartMarker(\PDO $pdo, $note_code = '')
    {
        $stmt = $pdo->prepare("
            SELECT count(*)
            FROM change_operations
            WHERE source = 'system'
              AND `action` = 'history_started'" . ($note_code !== '' ? "
              AND note_code = :note_code" : ''));
        if ($note_code !== '') $stmt->bindValue('note_code', $note_code, \PDO::PARAM_STR);
        $stmt->execute();
        $exists = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();
        if ($exists) return;

        /*
         * Restore markers already there (written by a restore of an older backup, before its database recorded history)
         * are written again after the start marker, with higher ids, so the start marker is the first operation row, as
         * isAvailable() reads it. Only restore markers are moved, and only when no change rows point at them. Anything
         * else stays where it is.
         */
        $earlier = $pdo->query("
            SELECT *
            FROM change_operations
            ORDER BY id
            LIMIT 101")->fetchAll(\PDO::FETCH_ASSOC);
        $move = $earlier && count($earlier) <= 100;
        foreach ($earlier as $row) {
            if (($row['source'] ?? '') !== self::SOURCE_RESTORE) $move = false;
        }
        if ($move) {
            $ids = implode(',', array_map('intval', array_column($earlier, 'id')));
            $move = (int) $pdo->query("SELECT count(*) FROM change_history WHERE operation_id IN (" . $ids . ")")->fetchColumn() === 0;
        }
        if ($move) $pdo->exec("DELETE FROM change_operations WHERE id IN (" . $ids . ")");

        $stmt = $pdo->prepare("
            INSERT INTO change_operations
            (source, `action`, user_id, username, note, note_code, item_count, insert_time)
            VALUES
            ('system', 'history_started', 0, '', '', :note_code, 0, :insert_time)");
        $stmt->bindValue('note_code', $note_code, \PDO::PARAM_STR);
        $stmt->bindValue('insert_time', gmdate('Y-m-d H:i:s'), \PDO::PARAM_STR);
        $stmt->execute();

        if ($move) {
            foreach ($earlier as $row) {
                unset($row['id']);
                $columns = array_keys($row);
                foreach ($columns as $column) {
                    if (!preg_match('/^[a-z_]+$/', $column)) throw new \RuntimeException('Unexpected change_operations column');
                }
                $stmt = $pdo->prepare("
                    INSERT INTO change_operations
                    (`" . implode('`, `', $columns) . "`)
                    VALUES
                    (:" . implode(', :', $columns) . ")");
                foreach ($row as $column => $value) {
                    $stmt->bindValue($column, $value, $value === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR);
                }
                $stmt->execute();
            }
        }
        self::forgetAvailability();
    }

    /*
     * The named lock for an item type's custom fields (GET_LOCK(), keyed by the database name as the queue's named locks
     * are), held by a custom field add or delete from before its first write until after its last ALTER TABLE, by the
     * daily orphan column clean-up, and by the backup download for the whole dump. Named locks belong to the connection,
     * so they survive the commits ALTER TABLE makes.
     */
    public static function customFieldLockName($type)
    {
        return 'domainmod_custom_fields_' . $type . '_' . substr(md5(DB_NAME), 0, 12);
    }

    // Takes an item type's custom field lock, waiting up to $wait seconds, and says whether it got it
    public static function lockCustomFields(\PDO $pdo, $type, $wait = 10)
    {
        $stmt = $pdo->prepare("SELECT GET_LOCK(:lock_name, :wait)");
        $stmt->bindValue('lock_name', self::customFieldLockName($type), \PDO::PARAM_STR);
        $stmt->bindValue('wait', (int) $wait, \PDO::PARAM_INT);
        $stmt->execute();
        $got = (int) $stmt->fetchColumn() === 1;
        $stmt->closeCursor();
        return $got;
    }

    // Lets go of an item type's custom field lock (a failure, such as a lost connection, is ignored: the lock goes with it)
    public static function unlockCustomFields(\PDO $pdo, $type)
    {
        try {
            $stmt = $pdo->prepare("SELECT RELEASE_LOCK(:lock_name)");
            $stmt->bindValue('lock_name', self::customFieldLockName($type), \PDO::PARAM_STR);
            $stmt->execute();
            $stmt->closeCursor();
        } catch (\Throwable $e) {
        }
    }

    /*
     * Whether the history already knows an issuer for an SSL certificate in its current life (the rows after the newest
     * delete row for its id): an issuer row, or an issuer in its create snapshot. SSL Refresh's first lookup of a
     * certificate whose history has never had one isn't recorded as a change.
     */
    public static function knowsIssuer(\PDO $pdo, $ssl_id)
    {
        $stmt = $pdo->prepare("
            SELECT change_type, field, snapshot
            FROM change_history
            WHERE item_type = 'ssl'
              AND item_id = :item_id
              AND id > COALESCE((SELECT MAX(d.id)
                                 FROM change_history AS d
                                 WHERE d.item_type = 'ssl'
                                   AND d.item_id = :delete_item_id
                                   AND d.change_type = 'delete'), 0)
              AND (field = 'issuer' OR change_type = 'create')");
        $stmt->bindValue('item_id', (int) $ssl_id, \PDO::PARAM_INT);
        $stmt->bindValue('delete_item_id', (int) $ssl_id, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        foreach ($rows as $row) {
            if ($row['field'] === 'issuer') return true;
            $snapshot = json_decode((string) $row['snapshot'], true);
            if ((string) ($snapshot['issuer']['v'] ?? '') !== '') return true;
        }
        return false;
    }

    /*
     * A fee page's capture branches for ChangeHistoryOperation::captureCosts(): the items its reassignment reaches (the
     * registrar and TLD, the SSL provider and type, or the hosting provider, service type, and billing term in $key_c) and
     * every item on the fee row it edits or adds, whose currency follows that row, as two branches, each read through its
     * own index, rather than one OR, so neither scans the table. A third branch takes the items whose fee no longer
     * exists (FeeAssign::danglingScope()), since saving the fee clears them first (FeeAssign::feeSaved()).
     */
    public static function feeScope($type, $key_a, $key_b, $fee_id, $key_c = null)
    {
        if ($type === 'hosting') {
            return array(
                array(" AND i.hosting_id = :fee_scope_a AND i.type_id = :fee_scope_b AND i.billing_term = :fee_scope_c",
                    array('fee_scope_a' => (int) $key_a, 'fee_scope_b' => (int) $key_b, 'fee_scope_c' => (int) $key_c)),
                array(" AND i.fee_id = :fee_scope_fee", array('fee_scope_fee' => (int) $fee_id)),
                FeeAssign::danglingScope($type));
        }
        $columns = $type === 'ssl' ? array('ssl_provider_id', 'type_id') : array('registrar_id', 'tld');
        return array(
            array(" AND i." . $columns[0] . " = :fee_scope_a AND i." . $columns[1] . " = :fee_scope_b",
                array('fee_scope_a' => $key_a, 'fee_scope_b' => $key_b)),
            array(" AND i.fee_id = :fee_scope_fee", array('fee_scope_fee' => (int) $fee_id)),
            FeeAssign::danglingScope($type));
    }

    /*
     * A fee page's note for its action (with the note code 'fee'): the fee's registrar and TLD, or SSL provider and type,
     * as the administrator saw them, read from the fee's own keys (and, for hosting, its billing term in $key_c)
     */
    public static function feeNote(\PDO $pdo, $type, $key_a, $key_b, $key_c = null)
    {
        if ($type === 'hosting') {
            $stmt = $pdo->prepare("
                SELECT CONCAT(h.name, ' (', t.type, ', ', :key_c, ')')
                FROM hosting AS h, hosting_types AS t
                WHERE h.id = :key_a
                  AND t.id = :key_b");
            $stmt->bindValue('key_b', (int) $key_b, \PDO::PARAM_INT);
            $stmt->bindValue('key_c', Hosting::termLabel($key_c), \PDO::PARAM_STR);
        } elseif ($type === 'ssl') {
            $stmt = $pdo->prepare("
                SELECT CONCAT(p.name, ' (', t.type, ')')
                FROM ssl_providers AS p, ssl_cert_types AS t
                WHERE p.id = :key_a
                  AND t.id = :key_b");
            $stmt->bindValue('key_b', (int) $key_b, \PDO::PARAM_INT);
        } else {
            $stmt = $pdo->prepare("
                SELECT CONCAT(r.name, ' (.', :key_b, ')')
                FROM registrars AS r
                WHERE r.id = :key_a");
            $stmt->bindValue('key_b', (string) $key_b, \PDO::PARAM_STR);
        }
        $stmt->bindValue('key_a', (int) $key_a, \PDO::PARAM_INT);
        $stmt->execute();
        $note = $stmt->fetchColumn();
        $stmt->closeCursor();
        return (string) ($note === false ? '' : $note);
    }

    /*
     * The time $months months before $now (UTC), with the day kept within the target month, so 2028-02-29 less a year is
     * 2027-02-28, never 2027-03-01 (which would remove a day too many)
     */
    public static function monthsBefore($now, $months)
    {
        $date = new \DateTime($now, new \DateTimeZone('UTC'));
        $day = (int) $date->format('j');
        $target = (clone $date)->modify('first day of -' . (int) $months . ' months');
        $day = min($day, (int) $target->format('t'));
        $target->setDate((int) $target->format('Y'), (int) $target->format('n'), $day);
        return $target->format('Y-m-d H:i:s');
    }

    // The tables a full backup made by $version holds (see BACKUP_TABLES), or null for a version below the first entry
    public static function backupTables($version)
    {
        $tables = null;
        $versions = array_keys(self::BACKUP_TABLES);
        usort($versions, 'version_compare');
        foreach ($versions as $entry) {
            if (version_compare((string) $version, $entry, '>=')) $tables = self::BACKUP_TABLES[$entry];
        }
        return $tables;
    }

} //@formatter:on
