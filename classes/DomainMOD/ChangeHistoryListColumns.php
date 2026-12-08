<?php
/**
 * /classes/DomainMOD/ChangeHistoryListColumns.php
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
 * The Change History list's columns (see ChangeHistoryList), and how a history row reads: field names, values, sources,
 * and notes, translated when shown (the rows hold raw values and codes), for the list, the edit pages' Change History
 * sections, and the export. Stored text is already sanitised (entities such as &amp;), so it's decoded first and
 * escaped exactly once: domain and server names go into Layout::ltr(), which escapes them and isolates them for
 * right-to-left languages, and everything else through htmlspecialchars().
 */
class ChangeHistoryListColumns extends ListColumns
{
    const SESSION_KEYS = array('s_default_timezone');
    const DEFAULT_SORT_KEY = 'when';
    const NAME_KEY = 'item';

    // The most lines a notes change shows in its cell (the whole text is a click away)
    const SUMMARY_LINES = 20;

    // The columns the edit pages' sections show
    const SECTION_KEYS = array('when', 'field', 'from', 'to', 'source', 'by');

    protected $unsanitize;
    // Creation type and user names for a snapshot's facts (see setFactNames()), or null to show their ids
    protected $creation_type_names = null;
    protected $user_names = null;
    // The action line for each operation on the page: operation id => array(changes, items)
    protected $operation_counts = array();

    public function __construct(array $settings, $keys = null)
    {
        $this->settings = $settings;
        $this->layout = new Layout();
        $this->unsanitize = new Unsanitize();

        /*
         * Item, Type, Source, and By sort by what their cells show, and the rows that tie go newest first (see
         * ChangeHistoryList::orderSql()):
         * - Item, by the item's name as recorded. It's stored HTML-encoded and sorted that way, so an index on it can
         *   serve the sort, which can put a name with &, <, >, or a quote slightly out of place.
         * - Type and Source, by the type's and the source's names in the viewer's language. Source sorts by the first
         *   part of its cell only (what the Source filter picks): the action's name is in change_operations, and
         *   sorting by it as well made the sort several times slower.
         * - By, by the username recorded with the action (decoded), DomainMOD for the system, or the user's id.
         */
        $type_names = array();
        foreach (array_keys(ChangeHistory::ITEM_TYPES) as $type) $type_names[$type] = self::typeName($type);
        $source_names = array();
        foreach (ChangeHistory::SOURCES as $source) $source_names[$source] = self::sourceName($source);
        $by_sort = "CASE WHEN ch.user_id = 0 THEN " . self::sqlText(SOFTWARE_TITLE) . "
            ELSE COALESCE(NULLIF(" . self::decodedSql("(SELECT co.username FROM change_operations AS co WHERE co.id = ch.operation_id)")
            . ", ''), CONCAT('#', ch.user_id)) END";

        $columns = array(
            array('key' => 'when', 'title' => _('When'), 'sort' => array('ch.changed_time', 'ch.operation_id')),
            array('key' => 'item', 'title' => _('Item'), 'sort' => array('ch.item_name')),
            array('key' => 'type', 'title' => _('Type'), 'sort' => array(self::nameSort('ch.item_type', $type_names))),
            array('key' => 'field', 'title' => _('What Changed'), 'sort' => false),
            array('key' => 'from', 'title' => _('From'), 'sort' => false),
            array('key' => 'to', 'title' => _('To'), 'sort' => false),
            array('key' => 'source', 'title' => _('Source'), 'sort' => array(self::nameSort('ch.source', $source_names))),
            array('key' => 'by', 'title' => _('By'), 'sort' => array($by_sort)),
            array('key' => 'note', 'title' => _('Note'), 'sort' => false));
        if ($keys !== null) {
            $columns = array_values(array_filter($columns, function ($column) use ($keys) {
                return in_array($column['key'], $keys, true);
            }));
        }
        $this->columns = $columns;
    }

    /*
     * An edit page's Change History section: the item's last 20 changes in its current life (When, What Changed, From,
     * To, Source, and By), and a link to every change kept for it on the Change History page. It's wrapped in an element
     * that's always on the page (#domainmod-change-history), so an in-place Refresh can replace it with an out-of-band
     * swap ($oob). Before the database update that adds the history, it's an empty wrapper. $is_admin is the viewer's live
     * role (System::authFlags()['admin'] === 1, never the session's copy), so the section shows only the rows the viewer
     * can see (see ChangeHistoryList::visibleTypesSql()).
     */
    public static function editSection(\PDO $pdo, $type, $id, $is_admin, $oob = false, $intro = '')
    {
        $wrapper = '<div id="domainmod-change-history"' . ($oob ? ' hx-swap-oob="true"' : '') . '>';
        if (!ChangeHistory::isAvailable($pdo)) return $wrapper . '</div>';

        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $columns = new self(self::sessionCopy($_SESSION), self::SECTION_KEYS);
        $columns->setFactNames(Export::creationTypeNames($pdo), self::usernames($pdo));
        $list = new ChangeHistoryList($pdo, (int) ($_SESSION['s_user_id'] ?? 0), $is_admin);
        $rows = $list->itemRows($type, (int) $id, 20);
        $columns->setOperationCounts($list->operationCounts(array_map(function ($row) {
            return $row->operation_id;
        }, $rows)));

        // An optional line above the table, already escaped (the domain edit page's automatic check status, see
        // DomainRefresh::statusLine(), and the SSL certificate edit page's, SslRefresh::statusLine())
        $body = $intro !== '' ? '<p class="domainmod-span-all mb-2">' . $intro . '</p>' : '';

        if (!$rows) {
            $body .= '<p class="domainmod-span-all mb-2">' . $esc(_('No changes recorded yet.')) . '</p>';
        } else {
            // The scroll region's own name, since the section around it is already named Change History
            $body .= '<div class="domainmod-span-all domainmod-scroll-table domainmod-history-section mb-2" tabindex="0" role="region" aria-label="'
                . $esc(array('ssl' => _('Recent changes to this SSL certificate'),
                    'hosting' => _('Recent changes to this hosting service'),
                    'watch' => _('Recent changes to this watched domain'),
                    'subdomain' => _('Recent changes to this subdomain'),
                    'domain' => _('Recent changes to this domain'))[$type] ?? _('Recent changes'))
                . '"><table class="table table-sm mb-0"><thead><tr>';
            foreach ($columns->columns() as $column) $body .= '<th scope="col">' . $esc($column['title']) . '</th>';
            $body .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $body .= '<tr><td>' . implode('</td><td>', $columns->cells($row, '')) . '</td></tr>';
            }
            $body .= '</tbody></table></div>';
        }

        $link_texts = array('ssl' => _('See all changes to this SSL certificate'),
            'hosting' => _('See all changes to this hosting service'),
            'watch' => _('See all changes to this watched domain'),
            'subdomain' => _('See all changes to this subdomain'),
            'domain' => _('See all changes to this domain'));
        $link_text = $link_texts[$type] ?? _('See all changes');
        $body .= '<p class="domainmod-span-all mb-2"><a href="' . $esc(WEB_ROOT . '/history/?' . http_build_query(array(
            'type' => $type, 'id' => (int) $id, 'range' => 'all'))) . '">' . $esc($link_text) . '</a></p>';

        return $wrapper . (new Layout())->formSection(_('Change History'), 'history', $body) . '</div>';
    }

    /*
     * A sort expression that puts a column's stored codes in the order of their names ($names, code => name, in the
     * viewer's language), compared as the database compares any text. A code without a name sorts as itself.
     */
    public static function nameSort($column, array $names)
    {
        $sql = 'CASE ' . $column;
        foreach ($names as $code => $name) $sql .= ' WHEN ' . self::sqlText($code) . ' THEN ' . self::sqlText($name);
        return $sql . ' ELSE ' . $column . ' END';
    }

    // Stored text in SQL as the cells show it: the HTML entities the Sanitize class writes, decoded (&amp; last)
    public static function decodedSql($column)
    {
        foreach (array('&lt;' => '<', '&gt;' => '>', '&quot;' => '"', '&#039;' => "'", '&amp;' => '&') as $entity => $character) {
            $column = 'REPLACE(' . $column . ', ' . self::sqlText($entity) . ', ' . self::sqlText($character) . ')';
        }
        return $column;
    }

    /*
     * Text as a SQL string literal, for the names a sort compares (see nameSort()). A quote is doubled and a backslash
     * is doubled too, so a translation can't end the literal whether or not the server treats backslashes as escapes.
     */
    public static function sqlText($text)
    {
        return "'" . str_replace(array('\\', "'"), array('\\\\', "''"), (string) $text) . "'";
    }

    // Newest first
    public function defaultOrder()
    {
        return array(array(0, 'desc'));
    }

    // The search box looks in the item names and the values, which are stored HTML-encoded
    public function searchExpressions()
    {
        // The plain ASCII fields (ChangeHistory::RAW_FIELDS, from 5.01.0) match the term as typed, the rest its HTML form
        $raw = "ch.field IN ('" . implode("', '", ChangeHistory::RAW_FIELDS) . "')";
        // Each CASE gives '' outside its fields, never NULL, so an excluded word (a NOT search) still matches the other rows
        return array('lower' => array(), 'typed' => array('CASE WHEN ' . $raw . " THEN ch.old_value ELSE '' END",
            'CASE WHEN ' . $raw . " THEN ch.new_value ELSE '' END"), 'idn' => array('ch.item_name'),
            'encoded' => array('ch.item_name', 'CASE WHEN ' . $raw . " THEN '' ELSE ch.old_value END",
            'CASE WHEN ' . $raw . " THEN '' ELSE ch.new_value END", 'ch.old_display', 'ch.new_display'));
    }

    // The action lines' counts for the operations on this page (see ChangeHistoryList::operationCounts())
    public function setOperationCounts(array $counts)
    {
        $this->operation_counts = $counts;
    }

    protected function esc($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }

    // Stored text as plain text (decoded once, see the class comment)
    public function plain($text)
    {
        return (string) $this->unsanitize->text((string) $text);
    }

    // A stored value as plain text for its field: a plain ASCII field (ChangeHistory::RAW_FIELDS) exactly as stored,
    // anything else decoded once (see plain())
    public function plainFor($field, $text)
    {
        return in_array((string) $field, ChangeHistory::RAW_FIELDS, true) ? (string) $text : $this->plain($text);
    }

    protected function cell(array $column, $row, $today)
    {
        switch ($column['key']) {
            case 'when':
                // Left to right in a right-to-left language (the date before the time), and on one line, so a narrow
                // table scrolls rather than squeezing it
                return '<bdi dir="ltr" class="text-nowrap">' . $this->esc($this->when($row->changed_time)) . '</bdi>';
            case 'item':
                return $this->itemCell($row);
            case 'type':
                return $this->esc(self::typeName($row->item_type));
            case 'field':
                return $this->fieldCell($row);
            case 'from':
                return $this->valueCell($row, 'old');
            case 'to':
                return $this->valueCell($row, 'new');
            case 'source':
                return $this->sourceCell($row);
            case 'by':
                return $this->esc($this->byText($row));
            case 'note':
                return $this->esc($this->noteText($row));
        }
        return '';
    }

    // A stored UTC time in the viewer's time zone (the zone the endpoint copied from the session)
    public function when($time)
    {
        if (Time::isUnset($time)) return '';
        $date = new \DateTime((string) $time, new \DateTimeZone('UTC'));
        $date->setTimezone(Time::zone($this->settings['s_default_timezone'] ?? 'UTC'));
        return $date->format('Y-m-d H:i');
    }

    /*
     * The kinds of change (change_history.change_type) by their names, for the Change Type filter's menu and chip, and
     * the export's Change Type column
     */
    public static function changeTypeNames()
    {
        return array('create' => _('Added'), 'update' => _('Changed'), 'delete' => _('Deleted'));
    }

    public static function typeName($type)
    {
        if ($type === 'watch') return _('Watched Domain');
        if ($type === 'subdomain') return _('Subdomain');
        if ($type === 'hosting') return _('Hosting Service');
        // From 5.0.0, the audit trail's types, by the names their pages use
        $names = array('registrar' => _('Registrar'), 'reg_acct' => _('Registrar Account'), 'ssl_prov' => _('SSL Provider'),
            'ssl_acct' => _('SSL Provider Account'), 'host_prov' => _('Hosting Provider'), 'host_acct' => _('Hosting Account'),
            'owner' => _('Owner'), 'category' => _('Category'), 'market' => _('Marketplace'), 'dns' => _('DNS Profile'), 'ip' => _('IP Address'),
            'dom_fee' => _('Domain Fee'), 'ssl_fee' => _('SSL Fee'), 'host_fee' => _('Hosting Fee'), 'ssl_type' => _('SSL Type'),
            'host_type' => _('Service Type'), 'dom_field' => _('Custom Domain Field'), 'ssl_field' => _('Custom SSL Field'),
            'host_field' => _('Custom Hosting Field'), 'segment' => _('Segment'), 'setting' => _('System Settings'),
            'sso' => _('Single Sign-On'), 'user' => _('User'), 'user_set' => _('User Settings'), 'task' => _('Task'), 'system' => _('Administration'));
        if (isset($names[$type])) return $names[$type];
        return $type === 'ssl' ? _('SSL Certificate') : _('Domain');
    }

    // The Item Type menu's groups (ChangeHistory::TYPE_GROUPS) by their names
    public static function typeGroupNames()
    {
        return array('items' => _('Items'), 'assets' => _('Assets'), 'segments' => _('Segments'),
            'fields' => _('Custom Fields'), 'admin' => _('Settings and Users'));
    }

    // The item's edit page, while the row's item still exists (no delete row for its type and id after it)
    public static function itemUrl($row)
    {
        if ($row->change_type === 'delete' || (int) ($row->last_delete_id ?? 0) > (int) $row->id) return '';
        // System Settings and the Task Scheduler are one page each, the administration events have none, and a user's
        // settings link to the user they belong to
        if ($row->item_type === 'setting') return WEB_ROOT . '/admin/settings/';
        if ($row->item_type === 'sso') return WEB_ROOT . '/admin/sso/';
        if ($row->item_type === 'task') return WEB_ROOT . '/admin/scheduler/';
        if ($row->item_type === 'system') return '';
        if ($row->item_type === 'user_set') {
            return (int) ($row->set_user_id ?? 0) > 0 ? WEB_ROOT . '/admin/users/edit.php?uid=' . (int) $row->set_user_id : '';
        }
        $pages = array('ssl' => '/ssl/edit.php?sslcid=', 'hosting' => '/hosting/edit.php?hsid=', 'watch' => '/watch/edit.php?wid=',
            'subdomain' => '/subdomains/edit.php?sid=', 'registrar' => '/assets/edit/registrar.php?rid=',
            'reg_acct' => '/assets/edit/registrar-account.php?raid=', 'ssl_prov' => '/assets/edit/ssl-provider.php?sslpid=',
            'ssl_acct' => '/assets/edit/ssl-provider-account.php?sslpaid=', 'host_prov' => '/assets/edit/host.php?whid=',
            'host_acct' => '/assets/edit/hosting-provider-account.php?hpaid=', 'owner' => '/assets/edit/account-owner.php?oid=',
            'category' => '/assets/edit/category.php?pcid=', 'market' => '/assets/edit/marketplace.php?mpid=',
            'dns' => '/assets/edit/dns.php?dnsid=',
            'ip' => '/assets/edit/ip-address.php?ipid=', 'dom_fee' => '/assets/edit/registrar-fee.php?fee_id=',
            'ssl_fee' => '/assets/edit/ssl-provider-fee.php?fee_id=', 'host_fee' => '/assets/edit/hosting-fee.php?fee_id=',
            'ssl_type' => '/assets/edit/ssl-type.php?ssltid=', 'host_type' => '/assets/edit/hosting-type.php?htid=',
            'dom_field' => '/admin/domain-fields/edit.php?cdfid=', 'ssl_field' => '/admin/ssl-fields/edit.php?csfid=',
            'host_field' => '/admin/hosting-fields/edit.php?chfid=', 'segment' => '/segments/edit.php?segid=',
            'user' => '/admin/users/edit.php?uid=');
        return WEB_ROOT . ($pages[$row->item_type] ?? '/domains/edit.php?did=') . (int) $row->item_id;
    }

    // The item's name as text. System Settings and the administration events have no name of their own, so the type's
    // name stands for them.
    public function itemText($row)
    {
        $name = $this->plain($row->item_name);
        if ($name === '' && in_array($row->item_type, array('setting', 'sso', 'system'), true)) $name = self::typeName($row->item_type);
        return $name;
    }

    protected function itemCell($row)
    {
        $name = $this->itemText($row);
        $text = in_array($row->item_type, array('domain', 'watch', 'subdomain'), true) ? $this->layout->ltr($name) : $this->esc($name);
        $url = self::itemUrl($row);
        if ($url !== '') return '<a href="' . $this->esc($url) . '">' . $text . '</a>';
        // The administration events have no page, and are never deleted
        if ($row->item_type === 'system') return $text;
        $text .= ' <span class="text-body-secondary">(' . $this->esc(_('Deleted')) . ')</span>';
        // A delete row ends its item's life, which it links to, so an id used by several items in turn never mixes them
        if ($row->change_type === 'delete') {
            $text .= '<br><a class="small" href="' . $this->esc(WEB_ROOT . '/history/?' . http_build_query(array(
                'type' => $row->item_type, 'id' => (int) $row->item_id, 'life' => (int) $row->id, 'range' => 'all'))) . '">'
                . $this->esc(_("Show this item's changes")) . '</a>';
        }
        return $text;
    }

    /*
     * A field's name: the edit form's label for a column, the custom field's name at the time for a custom field, and
     * "Added" or "Deleted" for a whole item
     */
    public static function fieldName($row)
    {
        if ($row->change_type === 'create') return _('Added');
        if ($row->change_type === 'delete') return _('Deleted');

        $field = (string) $row->field;
        if (strpos($field, 'cf:') === 0) {
            $name = (string) $row->old_display;
            return $name !== '' ? (string) (new Unsanitize())->text($name) : substr($field, 3);
        }
        // A domain's offer (from 5.01.0, see DomainOffers), one field per offer, offer:<id>
        if ($row->item_type === 'domain' && strpos($field, 'offer:') === 0) return _('Offer');
        // A domain's Profit and Loss entry (from 5.01.0, see DomainLedger), one field per entry, ledger:<id>
        if ($row->item_type === 'domain' && strpos($field, 'ledger:') === 0) return _('Profit and Loss Entry');
        // A custom field's display preference keeps the field's name at the time (see ChangeHistory::DISPLAY_FIELD_PREFIX)
        if (strpos($field, ChangeHistory::DISPLAY_FIELD_PREFIX) === 0) return self::displayFieldName($row);

        $names = self::fieldNames($row->item_type);
        return $names[$field] ?? $field;
    }

    // A custom field display preference's name: the field's name as it was, and which list it's for
    public static function displayFieldName($row)
    {
        $parts = explode(':', (string) $row->field);
        $name = (string) (new Unsanitize())->text((string) ($row->old_display !== '' ? $row->old_display : $row->new_display));
        $lists = array('domain' => _('Main Domain Page'), 'ssl' => _('Main SSL Certificate Page'), 'hosting' => _('Main Hosting Page'));
        if ($name === '') $name = '#' . (int) ($parts[2] ?? 0);
        return isset($lists[$parts[1] ?? '']) ? sprintf('%1$s (%2$s)', $name, $lists[$parts[1]]) : $name;
    }

    // The names a snapshot's creation facts are shown with, read once for the page (Export::creationTypeNames() and
    // usernames())
    public function setFactNames(array $creation_type_names, array $user_names)
    {
        $this->creation_type_names = $creation_type_names;
        $this->user_names = $user_names;
    }

    // Every user's username by id, for a snapshot's Created By (see setFactNames())
    public static function usernames(\PDO $pdo)
    {
        $names = array();
        foreach ($pdo->query("SELECT id, username FROM users")->fetchAll(\PDO::FETCH_NUM) as $row) {
            $names[(int) $row[0]] = (string) $row[1];
        }
        return $names;
    }

    // An export cell anyone could have supplied: the isolation marks removed first and then formula protection, so a
    // value that starts with a mark and then = is still protected
    public static function exportCell(Export $export, $value)
    {
        return $export->protectFormula(str_replace(array("\u{2066}", "\u{2069}"), '', (string) $value));
    }

    // The fields' names by code, as their edit forms label them
    public static function fieldNames($type)
    {
        $asset = ChangeHistoryFieldNames::forType($type);
        if ($asset !== null) return $asset;
        if ($type === 'hosting') {
            return array('name' => _('Name'), 'account_id' => _('Account'), 'owner_id' => _('Owner'),
                'hosting_id' => _('Hosting Provider'), 'type_id' => _('Type'), 'ip_id' => _('IP Address'),
                'cat_id' => _('Category'), 'hostname' => _('Hostname'),
                'billing_term' => _('Billing Term'), 'renewal_day' => _('Renews On Day'), 'expiry_date' => _('Renewal Date'),
                'autorenew' => _('Auto-Renew'), 'notes' => _('Notes'), 'active' => _('Status'), 'total_cost' => _('Cost'),
                'fee_id' => _('Fee'));
        }
        $shared = array('account_id' => $type === 'ssl' ? _('SSL Provider Account') : _('Registrar Account'),
            'owner_id' => _('Owner'), 'expiry_date' => _('Expiry Date'), 'cat_id' => _('Category'),
            'ip_id' => _('IP Address'), 'notes' => _('Notes'),
            'active' => $type === 'ssl' ? _('Certificate Status') : _('Domain Status'), 'total_cost' => _('Cost'),
            'fee_id' => _('Fee'));
        if ($type === 'watch') {
            return array('stage' => _('Stage'), 'expiry_date' => _('Expiry Date'), 'registrar' => _('Registrar'),
                'statuses' => _('Registry Status'), 'reason' => _('Reason'), 'notes' => _('Notes'), 'archived' => _('Archived'),
                'moved_domain_id' => _('Moved to Domain'));
        }
        if ($type === 'subdomain') {
            return array('subdomain' => _('Subdomain'), 'domain_id' => _('Domain'), 'ip_id' => _('IP Address'),
                'services' => _('Hosting Services'), 'active' => _('Status'), 'notes' => _('Notes'));
        }
        if ($type === 'ssl') {
            return $shared + array('name' => _('Host / Label'), 'domain_id' => _('Domain'), 'subdomain_id' => _('Subdomain'),
                'ssl_provider_id' => _('SSL Provider'), 'type_id' => _('Certificate Type'), 'issuer' => _('Issuer'),
                'order_expiry_date' => _('Order Expiry Date'));
        }
        return $shared + array('domain' => _('Domain'), 'registrar_id' => _('Registrar'), 'dns_id' => _('DNS Profile'),
            'service_id' => _('Hosting Service'), 'services' => _('Hosting Services'), 'function' => _('Function'), 'autorenew' => _('Auto-Renewal'),
            'privacy' => _('Privacy Enabled'), 'dns_servers' => _('DNS Servers'), 'transfer_lock' => _('Transfer Lock'),
            'registry_problem' => _('Registry Problem'), 'epp_status' => _('Registry Status'), 'live_ns' => _('Live DNS Servers'),
            'live_ips' => _('Live IP Addresses'), 'redirect_url' => _('Redirects To'), 'redirect_type' => _('Redirect Type'),
            'redirect_state' => _('Redirect State'), 'redirect_found_http' => _('Redirect Found (HTTP)'),
            'redirect_found_https' => _('Redirect Found (HTTPS)'), 'for_sale' => _('For Sale'),
            'asking_price' => _('Asking Price'), 'min_offer' => _('Minimum Offer'), 'sale_currency_id' => _('Sale Currency'),
            'for_sale_date' => _('For Sale Since'), 'listings' => _('Listed On'), 'offers' => _('Offers'),
            'status_date' => _('Status Date'), 'ledger' => _('Profit and Loss Entries'),
            'renewal_decision' => _('Renewal Decision'), 'renewal_decision_expiry' => _('Expiry Date at Decision'),
            'renewal_decision_date' => _('Renewal Decision Date'));
    }

    protected function fieldCell($row)
    {
        $text = $this->esc(self::fieldName($row));
        if ($row->change_type !== 'create' && $row->change_type !== 'delete') return $text;

        // The snapshot, a click away
        $lines = array();
        foreach ($this->snapshotLines($row) as $line) {
            // Line breaks are kept by the stylesheet (domainmod-history-text), not one <br> per line
            // A domain name is isolated left to right, as the Item column and the edit pages show it
            $lines[] = '<dt>' . $this->esc($line[0]) . '</dt><dd class="domainmod-history-text">'
                . (!empty($line[2]) ? $this->layout->ltr($line[1]) : $this->esc($line[1])) . '</dd>';
        }
        if (!$lines) return $text;
        // The scrolling region is a div around the list, so the list keeps its own meaning, and its name is the row's own
        // (each region on the page has a different one)
        // TRANSLATORS: a snapshot's region, such as "Details of example.com, deleted (change 1234)"
        $region = sprintf(_('Details of %1$s, %2$s (change %3$s)'), $this->plain($row->item_name),
            $row->change_type === 'create' ? _('added') : _('deleted'), (int) $row->id);
        return $text . ' <details class="domainmod-history-details"><summary>' . $this->esc(_('Show details'))
            . '</summary><div tabindex="0" role="region" aria-label="' . $this->esc($region) . '"><dl class="mb-0">'
            . implode('', $lines) . '</dl></div></details>';
    }

    /*
     * A create or delete row's snapshot as (label, value) pairs, in plain text: every recorded field, then the custom
     * fields and the issuer
     */
    public function snapshotLines($row)
    {
        $snapshot = json_decode((string) $row->snapshot, true);
        if (!is_array($snapshot)) return array();

        $names = self::fieldNames($row->item_type) + array('fact:insert_time' => _('Added On'),
            'fact:creation_type_id' => _('Creation Type'), 'fact:created_by' => _('Created By'), 'fact:tld' => _('TLD'),
            'fact:stage' => _('Stage'), 'fact:statuses' => _('Registry Status'), 'fact:expiry_date' => _('Expiry Date'),
            'fact:registration_date' => _('Registration Date'), 'fact:registrar_name' => _('Registrar'),
            'fact:registrar_iana_id' => _('Registrar IANA ID'), 'fact:moved_domain_id' => _('Moved to Domain'),
            'fact:field_name' => _('Database Field Name'), 'fact:user_id' => _('User'));
        $lines = array();
        foreach ($snapshot as $key => $entry) {
            if (!is_array($entry)) continue;
            if (strpos($key, 'fact:') === 0) {
                $value = (string) ($entry['v'] ?? '');
                if ($key === 'fact:insert_time') $value = $this->when($value);
                if ($key === 'fact:creation_type_id') {
                    $value = $this->creation_type_names !== null
                        ? (string) $this->unsanitize->text(Export::creationTypeName($this->creation_type_names, (int) $value)) : '#' . (int) $value;
                }
                if ($key === 'fact:created_by') {
                    // By username, as the By column shows who made a change (a zero creator is Unknown, and a user who's
                    // been deleted is shown by number)
                    $value = (int) $value === 0 ? _('Unknown') : ($this->user_names !== null && isset($this->user_names[(int) $value])
                        ? trim((string) $this->unsanitize->text($this->user_names[(int) $value])) : '#' . (int) $value);
                    if ($value === '') $value = '#' . (int) ($entry['v'] ?? 0);
                }
                // A TLD as it's written, with its dot
                if ($key === 'fact:tld' && $value !== '' && $value[0] !== '.') $value = '.' . $value;
                // A watched domain's last known state, read as its page shows it
                if ($key === 'fact:stage') $value = WatchLifecycle::stageLabel($value);
                if ($key === 'fact:statuses') $value = implode("\n", DomainStatus::fromColumn($value));
                if ($key === 'fact:expiry_date' || $key === 'fact:registration_date') $value = Time::isUnset($value) ? '' : $value;
                // An unset expiry date reads as the watched domain's page shows it, unless the domain wasn't registered
                // or hadn't been checked yet, when the page shows none
                if ($key === 'fact:expiry_date' && $value === '') {
                    $stage = is_array($snapshot['fact:stage'] ?? null) ? (string) ($snapshot['fact:stage']['v'] ?? '') : '';
                    if (!in_array($stage, array('', 'not_registered', 'unknown'), true)) $value = _('Expiry date not published.');
                }
                if ($key === 'fact:registrar_name') $value = $this->plain($value);
                if ($key === 'fact:moved_domain_id') $value = (int) $value === 0 ? _('None') : '#' . (int) $value;
                // A user's settings row by its user's username, as Created By reads
                if ($key === 'fact:user_id') {
                    $value = $this->user_names !== null && isset($this->user_names[(int) $value])
                        ? trim((string) $this->unsanitize->text($this->user_names[(int) $value])) : '#' . (int) $value;
                }
                $lines[] = array($names[$key] ?? $key, $value);
                continue;
            }
            if (strpos($key, 'cf:') === 0) {
                $label = $this->plain($entry['name'] ?? substr($key, 3));
            } else {
                $label = $names[$key] ?? $key;
            }
            // A segment's Domains: its count, then its first domains (see segmentSnapshotText()), isolated left to right
            // as its change rows are
            if ($row->item_type === 'segment' && $key === 'domains') {
                $lines[] = array($label, $this->segmentSnapshotText($entry), true);
                continue;
            }
            $value = $this->valueText($row->item_type, $key, (string) ($entry['v'] ?? ''), (string) ($entry['d'] ?? ''),
                !empty($entry['cb']));
            if (!empty($entry['cut'])) $value .= ' (' . _('Shortened') . ')';
            // (a third element marks a domain name, a domain's own or an SSL certificate's linked one, or a domain's
            // redirect address)
            $lines[] = array($label, $value, $key === 'domain' || ($row->item_type === 'ssl' && $key === 'domain_id')
                || ($row->item_type === 'domain' && in_array($key, ChangeHistory::RAW_FIELDS, true) && (string) ($entry['v'] ?? '') !== ''));
        }
        // A snapshot too large for its limit left some custom fields out (see ChangeHistory::snapshotJson())
        if (!empty($snapshot['_cut'])) {
            $lines[] = array(_('Custom Fields'), _('Some custom fields were left out to keep this snapshot within its size limit.'));
        }
        return $lines;
    }

    /*
     * A value as plain text: a status by name, a flag as Yes or No, an id by the asset's name at the time (an SSL
     * certificate's domain, a hosting service's IP address, or a domain's hosting service when it's 0 or gone, as
     * None), a hosting service's billing term in months, a cost with its currency, and text decoded
     */
    public function valueText($type, $field, $value, $display, $checkbox = false, $detail = '')
    {
        // A secret (and a registrar account's notes) reads "(changed)" wherever it's shown: its row holds no value
        if (in_array('secret', explode(',', (string) $detail), true)) return _('(changed)');
        // An event's value, by its name (see ChangeHistory::EVENT_FIELDS)
        if (in_array('event', explode(',', (string) $detail), true)) return self::eventText($field, $value);
        $audit = $this->auditValueText($type, $field, $value, $display);
        if ($audit !== null) return $audit;
        // A custom check box recorded as one (see ChangeHistoryOperation) shows Yes or No, as the built-in flags do. Rows
        // from before that was recorded keep the stored value, since a field's name may since have been reused.
        if (strpos($field, 'cf:') === 0) {
            if ($checkbox && ($value === '0' || $value === '1')) return $value === '1' ? _('Yes') : _('No');
            return $this->plain($value);
        }
        $kind = ChangeHistory::FIELDS[$type][$field] ?? 'text';

        // A domain's redirect (from 5.01.0, see RedirectCheck): Redirects To and the addresses its check found exactly as
        // stored (plain ASCII, never decoded), its Redirect Type by name, and its Redirect check's state by name
        if ($type === 'domain' && in_array($field, ChangeHistory::RAW_FIELDS, true)) return $value === '' ? _('None') : $value;
        if ($type === 'domain' && $field === 'redirect_type') return RedirectCheck::typeChoices()[(int) $value] ?? (string) $value;
        if ($type === 'domain' && $field === 'redirect_state') return RedirectCheck::stateName($value);
        // System Settings' turned-on health checks, by name (see DomainHealth::settingText())
        if ($type === 'setting' && $field === 'health_checks') return DomainHealth::settingText($value);

        // A watched domain's fields (see WatchCheck and WatchList)
        if ($type === 'watch') {
            if ($field === 'stage') return WatchLifecycle::stageLabel($value);
            if ($field === 'reason') return WatchList::reasonLabel($value);
            if ($field === 'archived') return (int) $value === 1 ? _('Yes') : _('No');
            if ($field === 'moved_domain_id') return (int) $value === 0 ? _('None') : '#' . (int) $value;
            if ($field === 'expiry_date') return Time::isUnset($value) ? '' : $value;
            if ($field === 'statuses') return $value === '' ? _('None') : implode("\n", DomainStatus::fromColumn($value));
            if ($field === 'registrar') {
                // TRANSLATORS: a registrar's name and its IANA Registrar ID, such as "Example Registrar (IANA ID 1234)"
                return $display !== '' ? sprintf(_('%1$s (IANA ID %2$s)'), $this->plain($value), $display) : $this->plain($value);
            }
        }

        // A subdomain's status
        if ($type === 'subdomain' && $field === 'active') return Subdomains::statusNames()[(int) $value] ?? (string) $value;

        // A domain's or subdomain's hosting services (from the 5.0.0 update): their names at the time, or None for no
        // services
        if (($type === 'domain' || $type === 'subdomain') && $field === 'services') {
            if ($value === '') return _('None');
            return $display !== '' ? $this->plain($display) : $this->plain($value);
        }
        if ($field === 'active') return self::statusName($type, (int) $value);
        // A fee that was deleted, cleared to "No fee" or to the fee that replaced it (see FeeAssign::recordCleared()), so
        // the old id can't be looked up. A replacement fee is recorded with its id as the display, and reads as its id.
        if ($field === 'fee_id') {
            if ((int) $value === 0) return _('No fee');
            return $display !== '' ? '#' . (int) $display : sprintf(_('Deleted fee (#%s)'), (int) $value);
        }
        // The lock and registry problems by the names the Domains list and the edit page use (DomainMOD\DomainStatus)
        if ($field === 'transfer_lock') {
            return DomainStatus::stateLabel((int) $value === DomainStatus::LOCK_ON ? 'locked'
                : ((int) $value === DomainStatus::LOCK_OFF ? 'unlocked' : 'unknown'));
        }
        if ($field === 'registry_problem') {
            $problems = array_filter(explode(',', $value));
            if (!$problems) return _('None');
            $choices = DomainStatus::filterChoices();
            return implode(', ', array_map(function ($problem) use ($choices) {
                return $choices[$problem] ?? $problem;
            }, $problems));
        }
        if ($field === 'epp_status' && $value === '') return _('None');
        if ($field === 'autorenew' || $field === 'privacy') return (int) $value === 1 ? _('Yes') : _('No');
        // A domain's for-sale details (from 5.01.0, see DomainInvesting): the switch as Yes or No, a price of 0.00 as
        // None, and its listings as "Marketplace: URL" lines, or None
        if ($type === 'domain' && $field === 'for_sale') return (int) $value === 1 ? _('Yes') : _('No');
        if ($type === 'domain' && ($field === 'asking_price' || $field === 'min_offer')) {
            return (float) $value == 0.0 ? _('None') : $this->plain($value);
        }
        if ($type === 'domain' && $field === 'listings') return $value === '' ? _('None') : $this->plain($value);
        // A domain's renewal decision (from 5.01.0, see RenewalDecision) as its label, never its number
        if ($type === 'domain' && $field === 'renewal_decision') return RenewalDecision::historyLabel($value);
        if ($type === 'hosting' && $field === 'billing_term') return Hosting::termLabel((int) $value);
        if ($kind === 'id') {
            if ($display !== '') return $this->plain($display);
            // A certificate's domain, a hosting service's IP address, and a domain's hosting service are optional, so 0
            // (or one deleted before the change was recorded) reads None
            if (($type === 'ssl' && $field === 'domain_id') || ($type === 'hosting' && $field === 'ip_id')
                || ($type === 'domain' && $field === 'service_id')) return _('None');
            return (int) $value === 0 ? _('None') : '#' . (int) $value;
        }
        if ($kind === 'cost') {
            // A cost of 0 with no currency is an item that had no fee yet, so it reads "No fee", as the lists show it
            if ($display === '' && is_numeric($value) && (float) $value == 0) return _('No fee');
            return $display !== '' ? $value . ' ' . $this->plain($display) : sprintf(_('%s (no currency)'), $value);
        }
        if ($kind === 'date') return Time::isUnset($value) ? '' : $value;
        return $this->plain($value);
    }

    /*
     * The audit trail's values (from 5.0.0), or null for an item type's field: a fee's amount with its currency, flags
     * (single sign-on's switches too) as Yes or No or On or Off, fixed choices by their menu's text, a task's status,
     * interval, and time zone, and a segment's Domains as its count
     */
    protected function auditValueText($type, $field, $value, $display)
    {
        if (!isset(ChangeHistory::ITEM_TYPES[$type]) || in_array($type, ChangeHistory::TYPE_GROUPS['items'], true)) return null;
        $kind = ChangeHistory::FIELDS[$type][$field] ?? '';

        if ($kind === 'money') {
            return $display !== '' ? $value . ' ' . $this->plain($display) : sprintf(_('%s (no currency)'), $value);
        }
        if ($kind === 'id') {
            if ($display !== '') return $this->plain($display);
            return (int) $value === 0 ? _('None') : '#' . (int) $value;
        }
        $yes_no = array('reseller', 'admin', 'read_only', 'expiration_emails', 'use_smtp', 'use_watch_list', 'local_php_log',
            'debug_mode', 'two_factor_required', 'allow_calendar_feeds');
        if (in_array($field, $yes_no, true) || strpos($field, 'display_') === 0) return (int) $value === 1 ? _('Yes') : _('No');
        if ($type === 'user' && in_array($field, array('active', 'password_sign_in', 'sso_allowed'), true)) return (int) $value === 1 ? _('Yes') : _('No');
        if ($type === 'sso' && in_array($field, array('active', 'link_by_email', 'create_users', 'group_roles', 'require_mfa', 'provider_logout'), true)) {
            return (int) $value === 1 ? _('Yes') : _('No');
        }
        if ($type === 'setting' && $field === 'password_sign_in_admins_only') return (int) $value === 1 ? _('Administrators Only') : _('Everyone');
        if ($type === 'task') {
            if ($field === 'active') return (int) $value === 1 ? _('Active') : _('Inactive');
            if ($field === 'interval') return Scheduler::intervalText($value);
            return $this->plain($value);
        }
        if ($type === 'setting' && $field === 'smtp_protocol') {
            return array('tls' => _('TLS'), 'ssl' => _('SSL'), '' => _('None'))[$value] ?? $this->plain($value);
        }
        if ($type === 'setting' && $field === 'currency_converter') {
            return $value === 'fcra' ? _('Free Currency Rates API') : $this->plain($value);
        }
        if ($type === 'setting' && $field === 'history_retention_months') {
            return (int) $value === 0 ? _('Forever') : sprintf(ngettext('%s Year', '%s Years', (int) $value / 12), (int) $value / 12);
        }
        if ($type === 'setting' && $field === 'sign_in_log_days') return SignInLog::retentionLabel((int) $value);
        if ($type === 'user_set' && $field === 'dark_mode') {
            return array('0' => _('Light'), '1' => _('Dark'), '2' => _('Auto (follows your system setting)'))[$value] ?? $value;
        }
        if ($type === 'host_fee' && $field === 'billing_term') return Hosting::termLabel((int) $value);
        // A segment's Domains: the counts are in the display columns, and the values are the first domains (see
        // segmentDomainsText())
        return $this->plain($value);
    }

    // An event's value as text (see ChangeHistory::EVENT_FIELDS)
    public static function eventText($field, $value)
    {
        if ($field === 'two_factor') {
            return array('on' => _('On'), 'off' => _('Off'), 'reset' => _('Reset by an administrator'))[$value] ?? (string) $value;
        }
        // Single sign-on's link events, each with a fixed value code (no issuer, subject, or code is ever stored)
        if ($field === 'sso_linked' || $field === 'sso_unlinked' || $field === 'sso_link_code') {
            return array('linked' => _('Linked'), 'unlinked' => _('Unlinked'), 'made' => _('Link code made'))[$value] ?? '';
        }
        // An administrator ended a user's sign-in locks (admin/users/unlock.php)
        if ($field === 'sign_in_unlocked') return $value === 'unlocked' ? _('Unlocked') : '';
        // A user's calendar feed turned on, its choices saved, reset (a Save that widened it too), or turned off, with no
        // token or hash ever stored (see CalendarFeed)
        if ($field === 'calendar_feed') {
            return array('on' => _('Turned on'), 'changed' => _('Choices changed'), 'reset' => _('Reset'),
                'off' => _('Turned off'))[$value] ?? '';
        }
        if ($field === 'history_clear' || $field === 'history_clear_done') {
            return sprintf(ngettext('%s change', '%s changes', (int) $value), number_format((int) $value));
        }
        return '';
    }

    /*
     * A segment's Domains row as text, on one side: the domains removed (From) or added (To), as "%s domain removed"
     * and the first SEGMENT_SAMPLE names, with "and %s more" when there were more
     */
    public function segmentDomainsText($row, $side)
    {
        $count = (int) ($side === 'old' ? $row->old_display : $row->new_display);
        $names = array_values(array_filter(explode("\n", $this->plain($side === 'old' ? $row->old_value : $row->new_value)), 'strlen'));
        if ($count === 0) return '';
        $line = $side === 'old'
            ? sprintf(ngettext('%s domain removed', '%s domains removed', $count), number_format($count))
            : sprintf(ngettext('%s domain added', '%s domains added', $count), number_format($count));
        $more = $count - count($names);
        if ($more > 0) $names[] = sprintf(ngettext('and %s more', 'and %s more', $more), number_format($more));
        return $line . ($names ? "\n" . implode("\n", $names) : '');
    }

    /*
     * A segment's Domains in a create or delete snapshot: how many domains it had, then the first SEGMENT_SAMPLE names,
     * with "and %s more" when there were more
     */
    public function segmentSnapshotText(array $entry)
    {
        $count = (int) ($entry['d'] ?? 0);
        $names = array_values(array_filter(explode("\n", $this->plain((string) ($entry['v'] ?? ''))), 'strlen'));
        $line = sprintf(ngettext('%s domain', '%s domains', $count), number_format($count));
        $more = $count - count($names);
        if ($more > 0) $names[] = sprintf(ngettext('and %s more', 'and %s more', $more), number_format($more));
        return $line . ($names ? "\n" . implode("\n", $names) : '');
    }

    public static function statusName($type, $code)
    {
        // A hosting service's own statuses (DomainMOD\Hosting), so 0 reads Cancelled
        if ($type === 'hosting') {
            $name = Hosting::statusName((int) $code);
            return $name !== '' ? $name : (string) $code;
        }
        $names = array(0 => _('Expired'), 1 => _('Active'), 2 => _('Pending (Transfer)'), 3 => _('Pending (Renewal)'),
            4 => _('Pending (Other)'), 5 => _('Pending (Registration)'), 10 => _('Sold'));
        return $names[$code] ?? (string) $code;
    }

    // Whether the row's value on one side was cut to fit (see ChangeHistoryOperation)
    public static function shortened($row, $side)
    {
        return in_array($side . '_truncated', explode(',', (string) $row->detail), true);
    }

    protected function valueCell($row, $side)
    {
        if ($row->change_type !== 'update') return '';

        $field = (string) $row->field;
        $codes = explode(',', (string) $row->detail);
        // A secret (and a registrar account's notes) reads "(changed)" on its To side, before the notes' line diff
        if (in_array('secret', $codes, true)) {
            return $side === 'new' ? $this->esc(_('(changed)')) : '';
        }
        // An event has only a To side (see ChangeHistory::EVENT_FIELDS)
        if (in_array('event', $codes, true)) return $side === 'new' ? $this->esc(self::eventText($field, (string) $row->new_value)) : '';
        // A segment's Domains: the domains removed, and the domains added, one per line
        if ($row->item_type === 'segment' && $field === 'domains') {
            return implode('<br>', array_map(array($this->layout, 'ltr'), array_filter(explode("\n", $this->segmentDomainsText($row, $side)), 'strlen')));
        }
        // A custom field's display preference shows Yes or No
        if (strpos($field, ChangeHistory::DISPLAY_FIELD_PREFIX) === 0) {
            return $this->esc((int) $row->{$side . '_value'} === 1 ? _('Yes') : _('No'));
        }
        $value = (string) $row->{$side . '_value'};
        // A custom field's display column holds its name, not a value's
        $display = strpos($field, 'cf:') === 0 ? '' : (string) $row->{$side . '_display'};
        $shortened = self::shortened($row, $side)
            ? ' <span class="badge text-bg-secondary">' . $this->esc(_('Shortened')) . '</span>' : '';

        // Notes: the lines added (To) or removed (From), with the whole stored text a click away
        if ($field === 'notes' || $this->isLongCustomField($row)) {
            // A shortened side's last line may be cut part-way, so it's left out of the comparison (it's still in the
            // retained text a click away)
            $old_lines = $this->plain($row->old_value);
            $new_lines = $this->plain($row->new_value);
            if (self::shortened($row, 'old')) $old_lines = preg_replace('/(^|\r\n?|\n)[^\r\n]*\z/', '', $old_lines);
            if (self::shortened($row, 'new')) $new_lines = preg_replace('/(^|\r\n?|\n)[^\r\n]*\z/', '', $new_lines);
            list($removed, $added) = self::lineChanges($old_lines, $new_lines);
            // A shortened side may have lost lines past its end, so lines missing from it can't be called removed (or,
            // for the old side, added), and kept texts that differ only in a line left out can't be compared at all
            // (identical retained texts mean the change was past what's kept, which the message below says)
            $cut = self::shortened($row, 'old') || self::shortened($row, 'new');
            $same_kept = (string) $row->old_value === (string) $row->new_value;
            $unknown = !$same_kept && ((self::shortened($row, 'new') && $removed) || (self::shortened($row, 'old') && $added)
                || ($cut && !$removed && !$added));
            if (self::shortened($row, 'new')) $removed = array();
            if (self::shortened($row, 'old')) $added = array();
            $lines = $side === 'old' ? $removed : $added;
            if (!$removed && !$added && $unknown) {
                $summary = $side === 'new' ? $this->esc(_("This change can't be shown from the text kept in history.")) : '';
            } elseif (!$removed && !$added) {
                // The same lines: the change was past the text kept (a side was shortened and the kept text is the same),
                // only the line breaks changed, or only moved lines or blank lines
                $old_kept = (string) $row->old_value;
                $new_kept = (string) $row->new_value;
                if ($old_kept === $new_kept && (self::shortened($row, 'old') || self::shortened($row, 'new'))) {
                    $same_lines = _('The change is outside the text kept in history.');
                } elseif (preg_replace('/\r\n?/', "\n", $old_kept) === preg_replace('/\r\n?/', "\n", $new_kept)) {
                    $same_lines = _('Only the line breaks changed.');
                } else {
                    $same_lines = _('Only the order of the lines or the blank lines changed.');
                }
                $summary = $side === 'new' ? $this->esc($same_lines) : '';
                // Only blank lines added: From says nothing went
                if ($side === 'old' && !$cut && self::onlyAdded($old_lines, $new_lines)
                    && self::lineCount($new_lines) > self::lineCount($old_lines)) {
                    $summary = '<span class="text-body-secondary">' . $this->esc(_('Nothing removed')) . '</span>';
                }
            } elseif ($side === 'old' && !$removed && !self::shortened($row, 'new') && self::onlyAdded($old_lines, $new_lines)) {
                // Lines were only added (no line went, a blank one included), which From says rather than staying blank
                $summary = '<span class="text-body-secondary">' . $this->esc(_('Nothing removed')) . '</span>';
            } else {
                // At most SUMMARY_LINES lines, so a note of thousands of short lines stays a short cell
                $more = count($lines) > self::SUMMARY_LINES;
                $summary = '<span class="domainmod-history-text domainmod-history-preview">' . $this->esc(implode("\n", array_slice($lines, 0, self::SUMMARY_LINES))
                    . ($more ? "\n…" : '')) . '</span>';
            }
            return $summary . $shortened . $this->fullText($row, $side, $this->plain($value), $shortened !== '');
        }

        // A domain's offer or Profit and Loss entry (from 5.01.0, see DomainOffers::historyValue() and
        // DomainLedger::historyValue()): its details one per line, as a Notes change's lines are shown, at most
        // SUMMARY_LINES of them in a preview that stays short however long its notes are, with the whole value a click away
        if ($row->item_type === 'domain' && (strpos($field, 'offer:') === 0 || strpos($field, 'ledger:') === 0)) {
            $text = $this->valueText('domain', $field, $value, $display);
            if ($text === '') return $shortened;
            $lines = (array) preg_split('/\r\n|\r|\n/', $text);
            $more = count($lines) > self::SUMMARY_LINES;
            return '<span class="domainmod-history-text domainmod-history-preview">' . $this->esc(implode("\n",
                array_slice($lines, 0, self::SUMMARY_LINES)) . ($more ? "\n…" : '')) . '</span>' . $shortened
                . $this->fullText($row, $side, $text, $shortened !== '');
        }

        // A watched domain's statuses, one code per line
        if ($row->item_type === 'watch' && $field === 'statuses') {
            return implode('<br>', array_map(function ($code) {
                return $this->esc($code);
            }, explode("\n", $this->valueText('watch', $field, $value, $display)))) . $shortened;
        }

        // DNS servers, live name servers, and live addresses, one per line, each kept left to right
        if ($field === 'dns_servers' || $field === 'live_ns' || $field === 'live_ips') {
            $servers = array_filter(explode("\n", $this->plain($value)), 'strlen');
            return implode('<br>', array_map(array($this->layout, 'ltr'), $servers)) . $shortened;
        }

        $text = $this->valueText($row->item_type, $field, $value, $display, self::isCheckbox($row));
        if ($row->item_type === 'ssl' && $field === 'domain_id' && $display !== '') return $this->layout->ltr($text) . $shortened;
        if ($row->item_type === 'domain' && $field === 'domain') return $this->layout->ltr($text) . $shortened;
        // A redirect address (ChangeHistory::RAW_FIELDS) is kept left to right too, but not None
        if ($row->item_type === 'domain' && in_array($field, ChangeHistory::RAW_FIELDS, true) && $value !== '') {
            return $this->layout->ltr($text) . $shortened;
        }
        return $this->esc($text) . $shortened;
    }

    // A long value's whole stored text ($full, plain), a click away, or '' when it's empty. A shortened value shows the
    // text kept, never the whole value it came from.
    protected function fullText($row, $side, $full, $shortened)
    {
        if ($full === '') return '';
        $label = $shortened ? _('Show retained text') : _('Show full text');
        // The region's name is the row's own (each region on the page has a different one)
        // TRANSLATORS: a long value's region, such as "example.com, Notes, From (change 1234)"
        $region = sprintf(_('%1$s, %2$s, %3$s (change %4$s)'), $this->plain($row->item_name), self::fieldName($row),
            $side === 'old' ? _('From') : _('To'), (int) $row->id);
        return ' <details class="domainmod-history-details"><summary>' . $this->esc($label)
            . '</summary><div class="domainmod-history-text" tabindex="0" role="region" aria-label="' . $this->esc($region) . '">'
            . $this->esc($full) . '</div></details>';
    }

    // Whether every line of $old (blank ones too) is still in $new, so the change only added lines
    public static function onlyAdded($old, $new)
    {
        $split = function ($text) {
            return $text === '' ? array() : (array) preg_split('/\r\n|\r|\n/', $text);
        };
        $new_counts = array_count_values($split($new));
        foreach (array_count_values($split($old)) as $line => $count) {
            if (($new_counts[$line] ?? 0) < $count) return false;
        }
        return true;
    }

    // How many lines $text has, counting an empty text as none, as onlyAdded() does
    public static function lineCount($text)
    {
        return $text === '' ? 0 : count((array) preg_split('/\r\n|\r|\n/', $text));
    }

    // Whether a row is a custom check box's change, as it was when recorded (its cf_checkbox detail code)
    public static function isCheckbox($row)
    {
        return in_array('cf_checkbox', explode(',', (string) $row->detail), true);
    }

    // Whether a custom field row is long text: its value has line breaks, or a side was shortened to fit
    protected function isLongCustomField($row)
    {
        // A long value on one line (such as pasted JSON) counts too, so it gets the bounded preview and its disclosure
        return strpos((string) $row->field, 'cf:') === 0
            && (strpos((string) $row->old_value, "\n") !== false || strpos((string) $row->new_value, "\n") !== false
                || strlen((string) $row->old_value) > 500 || strlen((string) $row->new_value) > 500
                || self::shortened($row, 'old') || self::shortened($row, 'new'));
    }

    /*
     * The lines removed from $old and added in $new, as array(removed, added), compared as whole lines with their counts,
     * so a note that gained a line shows only that line
     */
    public static function lineChanges($old, $new)
    {
        $split = function ($text) {
            return $text === '' ? array() : preg_split('/\r\n|\r|\n/', $text);
        };
        $old_lines = $split($old);
        $new_lines = $split($new);
        $old_counts = array_count_values($old_lines);
        $new_counts = array_count_values($new_lines);

        $removed = array();
        foreach ($old_lines as $line) {
            if (($new_counts[$line] ?? 0) > 0) {
                $new_counts[$line]--;
            } else {
                $removed[] = $line;
            }
        }
        $added = array();
        foreach ($new_lines as $line) {
            if (($old_counts[$line] ?? 0) > 0) {
                $old_counts[$line]--;
            } else {
                $added[] = $line;
            }
        }
        $blank = function ($line) {
            return trim($line) !== '';
        };
        return array(array_values(array_filter($removed, $blank)), array_values(array_filter($added, $blank)));
    }

    // Where a change came from, such as "Bulk Updater: Change DNS Profile" or "Refresh, RDAP"
    public static function sourceText($source, $action, $via)
    {
        $actions = self::actionNames();
        $text = self::sourceName($source);
        if ($source === 'custom_field') {
            // A custom field's action names it whole ("Custom Field Added"), and a delete recorded before 5.0.0, which has
            // no action, reads as it always has
            $text = ($actions[$action] ?? '') !== '' ? $actions[$action] : _('Custom Field Deleted');
        } elseif (($actions[$action] ?? '') !== '') {
            $text .= ': ' . $actions[$action];
        }

        $vias = array('registrar' => _('Registrar API'), 'rdap' => 'RDAP', 'whois' => 'WHOIS', 'dns' => 'DNS',
            'tls' => 'TLS', 'self' => _('Security page'), 'admin' => _('Reset by an administrator'), 'email' => _('Emailed reset'));
        if (isset($vias[$via])) $text .= ', ' . $vias[$via];
        return $text;
    }

    // A source's own name, for the Source menu and the start of the Source column (a custom field's adds, changes, and
    // deletes all read Custom Field there)
    public static function sourceName($source)
    {
        $sources = array('user' => _('Add or Edit Page'), 'bulk' => _('Bulk Updater'), 'csv_import' => _('CSV Importer'),
            'queue' => _('Domain Queue'), 'ssl_queue' => _('SSL Queue'), 'refresh' => _('Refresh'),
            'scheduled_refresh' => _('Scheduled Refresh'), 'asset' => _('Asset Change'), 'maintenance' => _('Maintenance'),
            'custom_field' => _('Custom Field'), 'watch_list' => _('Watch List'), 'api' => _('API'),
            'upgrade' => _('Database Upgrade'), 'restore' => _('Restore'), 'system' => SOFTWARE_TITLE, 'segment' => _('Segment'),
            'admin' => _('Administration'), 'account' => _('Account'), 'sso' => _('Single Sign-On'),
            'redirect_check' => _('Redirect Check'));
        return $sources[$source] ?? $source;
    }

    // The finer actions' names (change_operations.action), such as a Bulk Updater action or an asset page
    public static function actionNames()
    {
        return array(
            'bulk_AD' => _('Add Domains'),
            'bulk_ASD' => _('Add Subdomains'),
            'bulk_RENEW' => _('Renew Domains (Update Expiry Date Only)'),
            'bulk_FR' => _('Renew Domains (Update Expiry Date, Mark as Active, Add Note)'),
            'bulk_E' => _('Mark as Expired'),
            'bulk_S' => _('Mark as Sold'),
            'bulk_A' => _('Mark as Active'),
            'bulk_T' => _('Mark as Pending Transfer'),
            'bulk_PRg' => _('Mark as Pending Registration'),
            'bulk_PRn' => _('Mark as Pending Renewal'),
            'bulk_PO' => _('Mark as Pending (Other)'),
            'bulk_AURNE' => _('Mark as Auto-Renewal'),
            'bulk_AURND' => _('Mark as Manual Renewal'),
            'bulk_PRVE' => _('Mark as Private WHOIS'),
            'bulk_PRVD' => _('Mark as Public WHOIS'),
            'bulk_CED' => _('Change Expiry Date'),
            'bulk_CPC' => _('Change Category'),
            'bulk_CDNS' => _('Change DNS Profile'),
            'bulk_CIP' => _('Change IP Address'),
            'bulk_CRA' => _('Change Registrar Account'),
            'bulk_CWH' => _('Change Hosting Service'),
            'bulk_CWHS' => _('Change Hosting Services'),
            'bulk_AWH' => _('Add a Hosting Service'),
            'bulk_RWH' => _('Remove a Hosting Service'),
            'bulk_DD' => _('Delete Domains'),
            'bulk_AN' => _('Add a Note'),
            'bulk_MFS' => _('Mark as For Sale'),
            'bulk_RFS' => _('Remove from Sale'),
            'bulk_SRD' => _('Set Renewal Decision'),
            'bulk_CF' => _('Update Custom Domain Field'),
            'bulk_ssl_AN' => _('Add a Note'),
            'bulk_ssl_FR' => _('Renew SSL Certificates (Update Expiry Date, Mark as Active, Add Note)'),
            'bulk_ssl_A' => _('Mark as Active'),
            'bulk_ssl_PRg' => _('Mark as Pending (Registration)'),
            'bulk_ssl_PRn' => _('Mark as Pending (Renewal)'),
            'bulk_ssl_PO' => _('Mark as Pending (Other)'),
            'bulk_ssl_E' => _('Mark as Expired'),
            'bulk_ssl_CPC' => _('Change Category'),
            'bulk_ssl_CIP' => _('Change IP Address'),
            'bulk_ssl_CED' => _('Change Expiry Date'),
            'bulk_ssl_COE' => _('Change Order Expiry Date'),
            'bulk_ssl_COF' => _('Copy Order Expiry Date from a Custom Field'),
            'bulk_ssl_CSA' => _('Change SSL Provider Account'),
            'bulk_ssl_CT' => _('Change Certificate Type'),
            'bulk_ssl_UCF' => _('Update Custom SSL Field'),
            'bulk_ssl_DD' => _('Delete SSL Certificates'),
            'queue_edit' => _('Fix and Import'),
            'domain_refresh' => '',
            'ssl_refresh' => '',
            'ssl_find' => _('Find Missing SSL Certificates'),
            'registrar_fee_add' => _('Fee Added'),
            'registrar_fee_edit' => _('Fee Changed'),
            'registrar_fee_delete' => _('Fee Deleted'),
            'ssl_fee_add' => _('Fee Added'),
            'ssl_fee_edit' => _('Fee Changed'),
            'ssl_fee_delete' => _('Fee Deleted'),
            'zero_out_domain_fees' => _('Missing Fees Set to Zero'),
            'zero_out_ssl_fees' => _('Missing Fees Set to Zero'),
            'registrar_account_edit' => _('Registrar Account Changed'),
            'ssl_account_edit' => _('SSL Provider Account Changed'),
            'registrar_delete' => _('Registrar Deleted'),
            'ssl_provider_delete' => _('SSL Provider Deleted'),
            'ssl_type_delete' => _('SSL Type Deleted'),
            'hosting_fee_add' => _('Fee Added'),
            'hosting_fee_edit' => _('Fee Changed'),
            'hosting_fee_delete' => _('Fee Deleted'),
            'zero_out_hosting_fees' => _('Missing Fees Set to Zero'),
            'registrar_fee_attach' => _('Existing Fee Used'),
            'ssl_fee_attach' => _('Existing Fee Used'),
            'hosting_fee_attach' => _('Existing Fee Used'),
            'hosting_account_edit' => _('Hosting Account Changed'),
            'hosting_provider_delete' => _('Hosting Provider Deleted'),
            'hosting_type_delete' => _('Service Type Deleted'),
            'hosting_renew' => _('Marked Renewed'),
            'cleanup' => _('System Cleanup'),
            'fee_reset' => _('Deleted Fees Cleared'),
            'update_domain_fees' => _('Update Domain Fees'),
            'update_ssl_fees' => _('Update SSL Fees'),
            'update_hosting_fees' => _('Update Hosting Fees'),
            'watch_check' => _('Scheduled Check'),
            'watch_check_now' => _('Check Now'),
            'watch_add' => _('Domains Added'),
            'watch_edit' => _('Details Saved'),
            'watch_archive' => _('Archived'),
            'watch_unarchive' => _('Unarchived'),
            'watch_delete' => _('Deleted'),
            'watch_bulk_archive' => _('Archive Selected'),
            'watch_bulk_unarchive' => _('Unarchive Selected'),
            'watch_bulk_delete' => _('Delete Selected'),
            'watch_bulk_reason' => _('Change Reason'),
            'watch_moved' => _('Now in Domains'),
            'watch_move' => _('Added to Domains'),
            // From 5.0.0, the audit trail. A custom field's actions are its source's whole name (see sourceText()).
            'custom_field_add' => _('Custom Field Added'),
            'custom_field_edit' => _('Custom Field Changed'),
            'custom_field_delete' => _('Custom Field Deleted'),
            'task_enable_all' => _('Enable All'),
            'task_disable_all' => _('Disable All'),
            'clear_log' => _('Clear Debug Log'),
            'clear_queues' => _('Clear Queues'),
            'clear_processing' => _('Clear Queue Processing'),
            'backup' => _('Backup Made'),
            'history_clear' => _('Clearing Change History Started'),
            'history_clear_done' => _('Change History Cleared'),
            'credentials_encrypt' => _('Encrypt Saved Credentials'),
            'key_use_again' => _('Use This Key Again'),
            'encryption_stop' => _('Stop Encrypting'),
            'db_version' => '');
    }

    protected function sourceCell($row)
    {
        $text = $this->esc(self::sourceText($row->source, (string) ($row->op_action ?? ''), $row->via));
        $operation_id = (int) $row->operation_id;
        $counts = $this->operation_counts[$operation_id] ?? null;
        if ($counts === null || $counts[0] < 2) return $text;

        // TRANSLATORS: one action's counts, such as "1,204 changes to 1,180 items" (%1$s changes, %2$s items)
        $line = sprintf(ngettext('%1$s change to %2$s items', '%1$s changes to %2$s items', $counts[0]),
            number_format($counts[0]), number_format($counts[1]));
        if ($counts[1] === 1) {
            $line = sprintf(ngettext('%s change to 1 item', '%s changes to 1 item', $counts[0]), number_format($counts[0]));
        }
        return $text . '<br><a class="small text-body-secondary" href="' . $this->esc(WEB_ROOT . '/history/?op=' . $operation_id
            . '&range=all') . '">' . $this->esc($line) . '</a>';
    }

    // Who made the change: the username at the time, or DomainMOD for the system
    public function byText($row)
    {
        if ((int) $row->user_id === 0) return SOFTWARE_TITLE;
        $name = $this->plain($row->op_username ?? '');
        return $name !== '' ? $name : '#' . (int) $row->user_id;
    }

    // Why: the Bulk Updater's note, a fee change's summary, or "Also changed by this action" for a side effect
    public function noteText($row)
    {
        $parts = array();
        if (in_array('side_effect', explode(',', (string) $row->detail), true)) $parts[] = _('Also changed by this action.');
        $code = (string) ($row->op_note_code ?? '');
        $note = $this->plain($row->op_note ?? '');
        if ($code === 'fee') {
            $action = (string) ($row->op_action ?? '');
            if (substr($action, -4) === '_add') {
                $parts[] = sprintf(_('The fee for %s was added.'), $note);
            } elseif (substr($action, -7) === '_delete') {
                $parts[] = sprintf(_('The fee for %s was deleted.'), $note);
            } else {
                $parts[] = sprintf(_('The fee for %s was changed.'), $note);
            }
        } elseif ($note !== '') {
            $parts[] = $note;
        }
        return implode(' ', $parts);
    }

} //@formatter:on
