<?php
/**
 * /classes/DomainMOD/SubdomainListColumns.php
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
 * The Subdomains list's columns and each row's cells (see SubdomainList), for the page's first page and the data
 * endpoint's rows (subdomains/list-data.php), so the two can't differ, and the export's cells. Hostnames go into
 * Layout::ltr(), which escapes them and isolates them for right-to-left languages, and stored text (such as category
 * names, stored HTML-encoded) is decoded once and escaped exactly once.
 */
class SubdomainListColumns extends ListColumns
{
    const SESSION_KEYS = array('s_default_timezone', 's_read_only');
    const DEFAULT_SORT_KEY = 'subdomain';
    const NAME_KEY = 'subdomain';

    protected $unsanitize;

    public function __construct(array $settings)
    {
        $this->settings = $settings;
        $this->layout = new Layout();
        $this->unsanitize = new Unsanitize();
        $this->columns = array(
            array('key' => 'subdomain', 'title' => _('Subdomain'), 'sort' => array('s.subdomain')),
            array('key' => 'domain', 'title' => _('Domain'), 'sort' => array('d.domain', 's.subdomain')),
            array('key' => 'status', 'title' => _('Status'), 'sort' => array('s.active')),
            array('key' => 'ip', 'title' => _('IP Address'), 'sort' => array('ip.name IS NULL', 'ip.name')),
            array('key' => 'services', 'title' => _('Hosting Services'), 'sort' => false),
            array('key' => 'ssl', 'title' => _('SSL Certificate'), 'sort' => array(Subdomains::liveCertificateSql('s', 'expiry_date') . ' IS NULL',
                Subdomains::liveCertificateSql('s', 'expiry_date'))),
            array('key' => 'category', 'title' => _('Category'), 'sort' => array('cat.name')),
            array('key' => 'owner', 'title' => _('Owner'), 'sort' => array('o.name')),
            // TRANSLATORS: a Subdomains list column heading, the date the subdomain was added
            array('key' => 'added', 'title' => _('Added'), 'sort' => array('s.insert_time', 's.id')));
    }

    // The search box looks in the subdomain and its parent's name
    public function searchExpressions()
    {
        return array('lower' => array('s.subdomain', 'd.domain'), 'typed' => array(), 'idn' => array('s.subdomain', 'd.domain'),
            'encoded' => array());
    }

    // The column heading cells
    public function headerCells()
    {
        $cells = array();
        foreach ($this->columns as $column) {
            $cells[] = '<th class="' . $this->columnClass($column) . '">' . $this->esc($column['title']) . '</th>';
        }
        return $cells;
    }

    protected function esc($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }

    // Stored text as plain text (decoded once)
    public function plain($text)
    {
        return (string) $this->unsanitize->text((string) $text);
    }

    // A stored UTC time in the viewer's time zone, as a date
    public function when($time)
    {
        if (Time::isUnset($time)) return '';
        $date = new \DateTime((string) $time, new \DateTimeZone('UTC'));
        $date->setTimezone(Time::zone($this->settings['s_default_timezone'] ?? 'UTC'));
        return $date->format('Y-m-d');
    }

    // A row's IP address as text, or None
    public function ipText($row)
    {
        return $row->ip_name === null ? _('None') : $this->plain($row->ip_name) . ' (' . $this->plain($row->ip) . ')';
    }

    // A row's hosting services as text, or None
    public function servicesText($row)
    {
        $names = array_map(function ($service) {
            return $this->plain($service['name']);
        }, $row->services ?? array());
        return $names ? implode(', ', $names) : _('None');
    }

    protected function cell(array $column, $row, $today)
    {
        switch ($column['key']) {
            case 'subdomain':
                return '<a href="' . $this->esc(WEB_ROOT . '/subdomains/edit.php?sid=' . (int) $row->id) . '">'
                    . $this->layout->ltr($this->plain($row->subdomain)) . '</a>';
            case 'domain':
                $text = '<a href="' . $this->esc(WEB_ROOT . '/domains/edit.php?did=' . (int) $row->domain_id) . '">'
                    . $this->layout->ltr($this->plain($row->domain_name)) . '</a>';
                // A parent that's Expired or Sold says so, since its subdomains keep their own status
                if (in_array((string) $row->domain_active, array('0', '10'), true)) {
                    $text .= ' <span class="text-body-secondary small">(' . $this->esc((string) $row->domain_active === '10' ? _('Sold') : _('Expired')) . ')</span>';
                }
                return $text;
            case 'status':
                return $this->esc(Subdomains::statusNames()[(int) $row->active] ?? '');
            // The IP address, category, and owner link to their edit pages, as the Domains list's do, and None stays text
            case 'ip':
                if ($row->ip_name === null) return $this->esc(_('None'));
                return '<a href="' . $this->esc(WEB_ROOT . '/assets/edit/ip-address.php?ipid=' . (int) $row->ip_id) . '">'
                    . $this->esc($this->ipText($row)) . '</a>';
            case 'services':
                $links = array();
                foreach ($row->services ?? array() as $service) {
                    $links[] = '<a href="' . $this->esc(WEB_ROOT . '/hosting/edit.php?hsid=' . (int) $service['id']) . '">'
                        . $this->esc($this->plain($service['name'])) . '</a>';
                }
                return $links ? implode(', ', $links) : $this->esc(_('None'));
            case 'ssl':
                if ($row->ssl_id === null) return $this->esc(_('None'));
                return '<a href="' . $this->esc(WEB_ROOT . '/ssl/edit.php?sslcid=' . (int) $row->ssl_id) . '">'
                    . $this->esc($this->plain($row->ssl_name)) . '</a> <span class="text-body-secondary small">'
                    . $this->layout->ltr((string) $row->ssl_expiry_date) . '</span>';
            case 'category':
                if ($row->cat_id === null) return $this->esc($this->plain($row->cat_name));
                return '<a href="' . $this->esc(WEB_ROOT . '/assets/edit/category.php?pcid=' . (int) $row->cat_id) . '">'
                    . $this->esc($this->plain($row->cat_name)) . '</a>';
            case 'owner':
                if ($row->owner_id === null) return $this->esc($this->plain($row->owner_name));
                return '<a href="' . $this->esc(WEB_ROOT . '/assets/edit/account-owner.php?oid=' . (int) $row->owner_id) . '">'
                    . $this->esc($this->plain($row->owner_name)) . '</a>';
            case 'added':
                $added = $this->when($row->insert_time);
                return $added !== '' ? $this->layout->ltr($added) : '';
        }
        return '';
    }

    // The export's headings
    public static function exportHeadings()
    {
        return array(_('Subdomain'), _('Domain'), _('Status'), _('IP Address'), _('Hosting Services'), _('SSL Certificate'),
            _('SSL Expiry Date'), _('Category'), _('Owner'), _('Notes'), _('Added'));
    }

    // A row's export cells, in exportHeadings()' order, with formula protection on anything someone could have typed
    public function exportCells(Export $export, $row)
    {
        $cell = function ($value) use ($export) {
            return $export->protectFormula((string) $value);
        };
        return array(
            $cell($this->plain($row->subdomain)),
            $cell($this->plain($row->domain_name)),
            Subdomains::statusNames()[(int) $row->active] ?? '',
            $cell($this->ipText($row)),
            $cell($this->servicesText($row)),
            $row->ssl_id === null ? _('None') : $cell($this->plain($row->ssl_name)),
            $row->ssl_id === null ? '' : (string) $row->ssl_expiry_date,
            $cell($this->plain($row->cat_name)),
            $cell($this->plain($row->owner_name)),
            $cell($this->plain($row->notes)),
            $this->when($row->insert_time));
    }

} //@formatter:on
