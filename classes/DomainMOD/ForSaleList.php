<?php
/**
 * /classes/DomainMOD/ForSaleList.php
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
 * The For Sale List (see the domain investing plan, section 10.1): a plain, self-contained HTML page and a CSV of the
 * domains for sale, for the user to upload wherever they like. One class builds both, from the database alone, so the
 * signed-in preview, the downloads, and a later scheduled publish are always the same bytes.
 *
 * What's public: each domain's name, its asking price in its own currency ("Make an offer" when it has none), and a
 * link to each of its listings that has a Listing URL, plus the page's own title, introduction, and contact line.
 * Nothing else ever reaches the files (no minimum offer, owner, registrar, notes, dates, or anything about the install).
 *
 * A listing link is public only when it's http or https, holds no sign-in details, its host isn't the install's own
 * host (the host of settings.full_url, never the request's), and its host isn't private or internal (see
 * isPrivateHost()). Both hosts are compared in canonical form, with any host
 * whose last label is a number read with the URL Standard's IPv4 parser, as a browser reads it. When the install's host
 * can't be worked out, no listing link is published at all.
 *
 * The page is built in its own language (the Page Language setting), with gettext switched to that locale while it's
 * built and back afterwards. When the server can't switch to it, the page is built in English, with lang and dir to
 * match.
 */
class ForSaleList
{
    // Stops anything loading from the page, even if a value slipped through
    const CSP = "default-src 'none'; style-src 'unsafe-inline'";

    // The page's first line, which names neither DomainMOD nor the install, so For Sale publishing (ForSalePublish) can
    // tell its own file from another one at the same path
    const MARKER = '<!-- domains-for-sale-list -->';

    // The download names
    const HTML_FILE = 'for-sale.html';
    const CSV_FILE = 'for-sale';

    // The longest title, introduction, and contact line (the settings columns' lengths)
    const MAX_TITLE = 100;
    const MAX_INTRO = 1000;
    const MAX_CONTACT = 255;

    // The language a page falls back to when its own can't be switched to
    const FALLBACK_LANGUAGE = 'en_US.UTF-8';

    // Why a listing link was left out (see linkProblem())
    const LEFT_OUT_NO_HOST = 'no_host';
    const LEFT_OUT_URL = 'url';
    const LEFT_OUT_OWN_HOST = 'own_host';
    const LEFT_OUT_PRIVATE = 'private';

    // Private, internal, and other non-public IPv4 ranges (network, prefix length) a listing link is never published to
    const PRIVATE_IPV4 = array(array('0.0.0.0', 8), array('10.0.0.0', 8), array('100.64.0.0', 10), array('127.0.0.0', 8),
        array('169.254.0.0', 16), array('172.16.0.0', 12), array('192.0.0.0', 24), array('192.168.0.0', 16),
        array('198.18.0.0', 15), array('224.0.0.0', 3));

    // Addresses inside those ranges that IANA lists as globally reachable (two anycast services in 192.0.0.0/24)
    const PUBLIC_IPV4 = array('192.0.0.9', '192.0.0.10');

    // The same for IPv6: unspecified, loopback, unique local, link-local, site-local, and multicast
    const PRIVATE_IPV6 = array(array('::', 128), array('::1', 128), array('fc00::', 7), array('fe80::', 10),
        array('fec0::', 10), array('ff00::', 8));

    // Name endings used only on private networks (a name that is one of these, or ends in one after a dot)
    const PRIVATE_SUFFIXES = array('localhost', 'local', 'localdomain', 'internal', 'intranet', 'lan', 'home', 'corp',
        'home.arpa', 'test', 'invalid');

    private $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /*
     * The page's settings, as stored: array('title', 'intro', 'contact', 'language', 'full_url'). Plain text, kept as
     * typed (escaped when drawn). The language is a languages.language code, '' meaning the default.
     */
    public function settings()
    {
        $row = $this->pdo->query("
            SELECT for_sale_title, for_sale_intro, for_sale_contact, for_sale_language, full_url
            FROM settings
            ORDER BY id
            LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        return array('title' => (string) ($row['for_sale_title'] ?? ''), 'intro' => (string) ($row['for_sale_intro'] ?? ''),
            'contact' => (string) ($row['for_sale_contact'] ?? ''), 'language' => (string) ($row['for_sale_language'] ?? ''),
            'full_url' => (string) ($row['full_url'] ?? ''));
    }

    // The languages a page can be built in, as language code => name
    public function languages()
    {
        return $this->pdo->query("
            SELECT language, `name`
            FROM languages
            ORDER BY `name`")->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /*
     * Every domain for sale whose status is live (not Sold or Expired), by name, as rows: array('id', 'domain',
     * 'asking_price' (a two-decimal string, '0.00' for none), 'min_offer', 'currency' (its code, '' for none), 'symbol',
     * 'symbol_order', 'symbol_space', 'listings' => array of array('name' (stored HTML-escaped), 'url'))
     */
    public function rows()
    {
        $rows = $this->pdo->query("
            SELECT d.id, d.domain, d.asking_price, d.min_offer, c.currency, c.symbol, c.symbol_order, c.symbol_space
            FROM domains AS d
            LEFT JOIN currencies AS c ON c.id = d.sale_currency_id
            WHERE d.for_sale = '1'
              AND d.active NOT IN ('" . implode("', '", DomainInvesting::CLOSED_STATUSES) . "')
            ORDER BY d.domain, d.id")->fetchAll(\PDO::FETCH_ASSOC);
        if (!$rows) return array();

        $by_id = array();
        foreach ($rows as $row) {
            $by_id[(int) $row['id']] = array('id' => (int) $row['id'], 'domain' => (string) $row['domain'],
                'asking_price' => (string) $row['asking_price'], 'min_offer' => (string) $row['min_offer'],
                'currency' => (string) ($row['currency'] ?? ''), 'symbol' => (string) ($row['symbol'] ?? ''),
                'symbol_order' => (string) ($row['symbol_order'] ?? '0'), 'symbol_space' => (string) ($row['symbol_space'] ?? '0'),
                'listings' => array());
        }
        foreach (array_chunk(array_keys($by_id), 1000) as $chunk) {
            $stmt = $this->pdo->prepare("
                SELECT dl.domain_id, m.name, dl.listing_url
                FROM domain_listings AS dl
                JOIN marketplaces AS m ON m.id = dl.marketplace_id
                WHERE dl.domain_id IN (" . implode(', ', array_fill(0, count($chunk), '?')) . ")
                ORDER BY dl.domain_id, m.name, m.id");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $listing) {
                $by_id[(int) $listing['domain_id']]['listings'][] = array('name' => (string) $listing['name'],
                    'url' => (string) $listing['listing_url']);
            }
        }
        return array_values($by_id);
    }

    /*
     * ===== Hosts =====
     */

    /*
     * The install's own host, from its full address (settings.full_url), in canonical form (see canonicalHost()), or ''
     * when none can be worked out. A value saved without a scheme is read with https:// added first. A host with a
     * percent escape in it (which a browser would decode) can't be worked out, as a listing's can't, so no link is
     * published rather than one that could point back at the install.
     */
    public static function installHost($full_url)
    {
        // A browser drops every tab and line break in an address, and any control character or space at either end, before
        // reading it
        $full_url = trim(str_replace(array("\t", "\n", "\r"), '', (string) $full_url), "\x00..\x20");
        if ($full_url === '') return '';
        // A browser reads a backslash in an http or https address as a slash, and any number of slashes (even none) after
        // http: or https: as the start of the host
        $full_url = str_replace('\\', '/', $full_url);
        if (preg_match('#^(https?):/*#i', $full_url, $scheme)) {
            $full_url = $scheme[1] . '://' . substr($full_url, strlen($scheme[0]));
        } elseif (!preg_match('#^[A-Za-z][A-Za-z0-9+.-]*://#', $full_url)) {
            $full_url = 'https://' . $full_url;
        }
        $host = parse_url($full_url, PHP_URL_HOST);
        if (!is_string($host) || $host === '' || strpos($host, '%') !== false) return '';
        $canonical = self::canonicalHost($host);
        return is_string($canonical) ? $canonical : '';
    }

    /*
     * A host in canonical form, as a browser compares it: lowercase, without a trailing dot, an internationalized name in
     * ASCII, an IPv6 literal (with or without brackets) as inet_ntop() writes it, and a host whose last label is a number
     * read with the URL Standard's IPv4 parser (so 127.1, 0x7f.1, and 127.0x0.0.1 are all 127.0.0.1, and so is a
     * full-width form such as １２７。１, read once it's in ASCII). Single-label names
     * are kept. Returns null for a host that looks like an IPv4 address but doesn't parse as one (a browser refuses it),
     * or that can't be read at all.
     */
    public static function canonicalHost($host)
    {
        $host = strtolower(trim((string) $host));
        if ($host !== '' && $host[0] === '[' && substr($host, -1) === ']') $host = substr($host, 1, -1);
        if ($host === '') return null;
        if (strpos($host, ':') !== false) {
            $packed = @inet_pton($host);
            return $packed === false ? null : inet_ntop($packed);
        }
        $host = rtrim($host, '.');
        if ($host === '') return null;
        // convert to ASCII first, as a browser does, so full-width digits and dots are read as an IPv4 address
        if (preg_match('/[^\x00-\x7f]/', $host)) {
            $ascii = Domain::toAscii($host);
            if ($ascii === '') return null;
            $host = strtolower(rtrim($ascii, '.'));
            if ($host === '') return null;
        }
        $ipv4 = self::parseIpv4($host);
        if ($ipv4 !== false) return $ipv4;
        return $host;
    }

    /*
     * The URL Standard's IPv4 parser (https://url.spec.whatwg.org/#concept-ipv4-parser) for a host already lowercased
     * and without its trailing dot: false when the host isn't one it reads as an address (its last label isn't a
     * number), the dotted address when it parses, and null when it's numeric but fails (a browser refuses such a URL).
     * Each part may be decimal, 0x hex, or leading-zero octal, and up to four parts are read, the last filling the
     * remaining bytes.
     */
    public static function parseIpv4($host)
    {
        $labels = explode('.', (string) $host);
        $last = end($labels);
        if (!self::isNumberLabel($last)) return false;
        if (count($labels) > 4) return null;
        $numbers = array();
        foreach ($labels as $label) {
            $number = self::ipv4Number($label);
            if ($number === null) return null;
            $numbers[] = $number;
        }
        $count = count($numbers);
        for ($i = 0; $i < $count - 1; $i++) {
            if ($numbers[$i] > 255) return null;
        }
        if ($numbers[$count - 1] >= pow(256, 5 - $count)) return null;
        $address = $numbers[$count - 1];
        for ($i = 0; $i < $count - 1; $i++) {
            $address += $numbers[$i] * pow(256, 3 - $i);
        }
        // Built octet by octet, since an address above 127.255.255.255 is a float on 32-bit PHP, where an int cast for
        // long2ip() wraps it (with a warning since PHP 8.5)
        $octets = array();
        for ($i = 3; $i >= 0; $i--) {
            $octets[] = (int) fmod(floor($address / pow(256, $i)), 256);
        }
        return implode('.', $octets);
    }

    // Whether a label is one the URL Standard reads as a number ("ends in a number"): all decimal digits, or 0x with hex
    // digits (or nothing after it)
    private static function isNumberLabel($label)
    {
        $label = (string) $label;
        if ($label === '') return false;
        if (preg_match('/^[0-9]+$/', $label)) return true;
        return preg_match('/^0x[0-9a-f]*$/', $label) === 1;
    }

    // One IPv4 part as a number (decimal, 0x hex, or leading-zero octal), or null when it isn't one. Big values are
    // kept as floats, since only their comparison with the limits matters, and one too long to read becomes 2^32, which
    // is past every limit (PHP_INT_MAX isn't on 32-bit PHP).
    private static function ipv4Number($label)
    {
        $label = (string) $label;
        if ($label === '') return null;
        if (preg_match('/^0x([0-9a-f]*)$/', $label, $parts)) {
            if ($parts[1] === '') return 0;
            return strlen(ltrim($parts[1], '0')) > 10 ? 4294967296.0 : hexdec($parts[1]);
        }
        if (strlen($label) > 1 && $label[0] === '0') {
            if (!preg_match('/^[0-7]+$/', $label)) return null;
            return strlen(ltrim($label, '0')) > 12 ? 4294967296.0 : octdec($label);
        }
        if (!preg_match('/^[0-9]+$/', $label)) return null;
        return strlen($label) > 15 ? 4294967296.0 : (float) $label;
    }

    /*
     * Why a listing's link can't be published (one of the LEFT_OUT_* values), or '' when it can: $install_host is
     * installHost()'s answer
     */
    public static function linkProblem($url, $install_host)
    {
        if ((string) $install_host === '') return self::LEFT_OUT_NO_HOST;
        $url = (string) $url;
        if (preg_match('/[\x00-\x20\x7f]/', $url)) return self::LEFT_OUT_URL;
        $parts = RedirectCheck::normalizeAbsolute(DomainInvesting::withoutFragment($url));
        if (!is_array($parts)) return self::LEFT_OUT_URL;
        // The host as written, read again in canonical form (normalizeAbsolute() keeps a numeric host as it was typed)
        $raw_host = parse_url($url, PHP_URL_HOST);
        $host = self::canonicalHost(is_string($raw_host) ? $raw_host : $parts['host']);
        if ($host === null) return self::LEFT_OUT_URL;
        $parsed_host = self::canonicalHost($parts['host']);
        if ($host === (string) $install_host || $parsed_host === (string) $install_host) {
            return self::LEFT_OUT_OWN_HOST;
        }
        if (self::isPrivateHost($host) || ($parsed_host !== null && self::isPrivateHost($parsed_host))) {
            return self::LEFT_OUT_PRIVATE;
        }
        return '';
    }

    /*
     * Whether a host, in canonical form (see canonicalHost()), is private or internal: an address in one of the
     * PRIVATE_IPV4 or PRIVATE_IPV6 ranges, apart from the PUBLIC_IPV4 addresses (an IPv6 address that carries an IPv4
     * one, mapped, compatible, or NAT64, is judged by that IPv4 address), a single-label name such as nas, or a name
     * ending in one of the PRIVATE_SUFFIXES
     */
    public static function isPrivateHost($host)
    {
        $host = (string) $host;
        if ($host === '') return true;
        if (strpos($host, ':') !== false) {
            $packed = @inet_pton($host);
            if ($packed === false || strlen($packed) !== 16) return true;
            $prefix = substr($packed, 0, 12);
            if ($prefix === str_repeat("\0", 10) . "\xff\xff" || $prefix === str_repeat("\0", 12)
                || $prefix === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
                // ::ffff:a.b.c.d, ::a.b.c.d, and 64:ff9b::a.b.c.d, judged by their IPv4 address (:: and ::1 included)
                if ($packed === str_repeat("\0", 16) || $packed === str_repeat("\0", 15) . "\x01") return true;
                return self::isPrivateIpv4(substr($packed, 12));
            }
            return self::inRanges($packed, self::PRIVATE_IPV6);
        }
        if (preg_match('/^[0-9]+(\.[0-9]+){3}$/', $host)) {
            $packed = @inet_pton($host);
            return $packed === false || self::isPrivateIpv4($packed);
        }
        if (strpos($host, '.') === false) return true;
        foreach (self::PRIVATE_SUFFIXES as $suffix) {
            if ($host === $suffix || substr($host, -strlen($suffix) - 1) === '.' . $suffix) return true;
        }
        return false;
    }

    // Whether a packed IPv4 address (as inet_pton() returns it) is private: in a PRIVATE_IPV4 range, and not a PUBLIC_IPV4 one
    private static function isPrivateIpv4($packed)
    {
        if (in_array(inet_ntop($packed), self::PUBLIC_IPV4, true)) return false;
        return self::inRanges($packed, self::PRIVATE_IPV4);
    }

    // Whether a packed address ($packed, as inet_pton() returns it) is in one of $ranges, each array(network, prefix length)
    private static function inRanges($packed, array $ranges)
    {
        foreach ($ranges as $range) {
            $network = inet_pton($range[0]);
            if (strlen($network) !== strlen($packed)) continue;
            $bytes = intdiv($range[1], 8);
            $bits = $range[1] % 8;
            if (substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) continue;
            if ($bits === 0) return true;
            $mask = (0xff << (8 - $bits)) & 0xff;
            if ((ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask)) return true;
        }
        return false;
    }

    // A linkProblem() reason as the signed-in page shows it
    public static function problemText($problem)
    {
        switch ($problem) {
            case self::LEFT_OUT_NO_HOST: return _("The installation's full URL isn't set or can't be read, so no listing links are published. Set it under Administration -> System Settings.");
            case self::LEFT_OUT_OWN_HOST: return _('It points to this installation.');
            case self::LEFT_OUT_PRIVATE: return _('It points to a private or internal address.');
            default: return _("It isn't a public http or https address.");
        }
    }

    /*
     * ===== Building the page =====
     */

    /*
     * The page and the CSV, built from the database in the page's own language: array('html' => the page, 'csv' => its
     * rows (headings first), 'left_out' => the listing links left out, each array('domain', 'name', 'url', 'reason'),
     * 'no_host' => whether no links could be published at all, 'language' => the language it was built in)
     */
    public function build()
    {
        $settings = $this->settings();
        $rows = $this->rows();
        $install_host = self::installHost($settings['full_url']);

        $left_out = array();
        foreach ($rows as $index => $row) {
            $links = array();
            foreach ($row['listings'] as $listing) {
                if ($listing['url'] === '') continue;
                $problem = self::linkProblem($listing['url'], $install_host);
                if ($problem === '') {
                    $links[] = $listing;
                } elseif ($problem !== self::LEFT_OUT_NO_HOST) {
                    $left_out[] = array('domain' => $row['domain'], 'name' => $listing['name'], 'url' => $listing['url'],
                        'reason' => $problem);
                }
            }
            $rows[$index]['links'] = $links;
        }

        $language = $settings['language'] !== '' ? $settings['language'] : self::FALLBACK_LANGUAGE;
        $built_in = $this->switchLanguage($language);
        try {
            $html = $this->html($rows, $settings, $built_in);
            $csv = $this->csv($rows);
        } finally {
            $this->restoreLanguage();
        }

        return array('html' => $html, 'csv' => $csv, 'left_out' => $left_out, 'no_host' => $install_host === '',
            'language' => $built_in);
    }

    private $saved_locale = null;

    /*
     * Switches gettext to $language for the build, and returns the language the page is built in: $language when the
     * switch works, otherwise FALLBACK_LANGUAGE (with English text, since the C locale has no translations)
     */
    protected function switchLanguage($language)
    {
        $this->saved_locale = array('locale' => setlocale(LC_ALL, 0), 'LANG' => getenv('LANG'), 'LC_ALL' => getenv('LC_ALL'),
            'LANGUAGE' => getenv('LANGUAGE'));
        putenv('LANGUAGE');
        if (self::isEnglish($language) || !$this->setLocale($language)) {
            putenv('LANG=C');
            putenv('LC_ALL=C');
            setlocale(LC_ALL, 'C');
            return self::isEnglish($language) ? $language : self::FALLBACK_LANGUAGE;
        }
        return $language;
    }

    // Sets the locale for gettext (separate so a test can make it fail), and says whether it worked
    protected function setLocale($language)
    {
        putenv('LANG=' . $language);
        putenv('LC_ALL=' . $language);
        return setlocale(LC_ALL, $language) !== false;
    }

    // Puts back the locale the build started with
    protected function restoreLanguage()
    {
        if ($this->saved_locale === null) return;
        foreach (array('LANG', 'LC_ALL', 'LANGUAGE') as $name) {
            $value = $this->saved_locale[$name];
            putenv($value === false ? $name : $name . '=' . $value);
        }
        if (is_string($this->saved_locale['locale'])) {
            // setlocale(LC_ALL, 0) can return a composite of every category, which is set back one category at a time
            if (strpos($this->saved_locale['locale'], ';') !== false) {
                foreach (explode(';', $this->saved_locale['locale']) as $part) {
                    $pair = explode('=', $part, 2);
                    if (count($pair) === 2 && defined($pair[0])) setlocale(constant($pair[0]), $pair[1]);
                }
            } else {
                setlocale(LC_ALL, $this->saved_locale['locale']);
            }
        }
        $this->saved_locale = null;
    }

    // Whether a language code is English (its text is the source text, so it needs no locale)
    private static function isEnglish($language)
    {
        return strtolower(substr((string) $language, 0, 3)) === 'en_';
    }

    // A row's price as the page shows it: in its own currency, never converted, or "Make an offer" with none
    private function priceText(array $row, $language)
    {
        if (DomainInvesting::isZero($row['asking_price']) || $row['currency'] === '') return _('Make an offer');
        return $this->currency()->formatIn((float) $row['asking_price'], html_entity_decode($row['symbol'], ENT_QUOTES, 'UTF-8'),
            $row['symbol_order'], $row['symbol_space'], $language) . ' ' . $row['currency'];
    }

    // The money formatter (separate so a test can use one without a database)
    protected function currency()
    {
        return new Currency();
    }

    // Plain text with its line breaks kept, escaped
    private static function paragraphs($text)
    {
        $text = str_replace(array("\r\n", "\r"), "\n", trim((string) $text));
        return nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), false);
    }

    // The page itself (see the class comment): inline CSS only, no script, images, fonts, or links but the listings'
    protected function html(array $rows, array $settings, $language)
    {
        $layout = new Layout();
        $lang = $layout->languageTag($language);
        $dir = $layout->isRtl($language) ? 'rtl' : 'ltr';
        $title = $settings['title'] !== '' ? $settings['title'] : _('Domains for Sale');
        $e = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };

        $html = self::MARKER . "\n<!DOCTYPE html>\n<html lang=\"" . $e($lang) . "\" dir=\"" . $dir . "\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta http-equiv=\"Content-Security-Policy\" content=\"" . $e(self::CSP) . "\">\n"
            . "<meta name=\"referrer\" content=\"no-referrer\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . "<title>" . $e($title) . "</title>\n<style>\n"
            . ":root{color-scheme:light dark;--fg:#1f2328;--bg:#fff;--muted:#59636e;--line:#d1d9e0;--link:#0969da}\n"
            . "@media (prefers-color-scheme:dark){:root{--fg:#e6edf3;--bg:#0d1117;--muted:#9198a1;--line:#3d444d;--link:#4493f8}}\n"
            . "body{margin:0;padding:1.5rem 1rem;font-family:system-ui,-apple-system,\"Segoe UI\",Roboto,sans-serif;line-height:1.5;color:var(--fg);background:var(--bg)}\n"
            . "main{max-width:60rem;margin:0 auto}h1{font-size:1.75rem;margin:0 0 1rem}p{margin:0 0 1rem}\n"
            . "table{width:100%;border-collapse:collapse}th,td{text-align:start;padding:.5rem;border-bottom:1px solid var(--line);vertical-align:top}\n"
            . "th{color:var(--muted);font-weight:600}h1,td,.contact,main>p{overflow-wrap:anywhere}a{color:var(--link)}.links a{margin-inline-end:1rem}\n"
            . ".contact{color:var(--muted)}\n"
            . "</style>\n</head>\n<body>\n<main>\n<h1>" . $e($title) . "</h1>\n";
        if (trim($settings['intro']) !== '') $html .= "<p>" . self::paragraphs($settings['intro']) . "</p>\n";
        $html .= "<table>\n<thead><tr><th>" . $e(_('Domain')) . "</th><th>" . $e(_('Price')) . "</th><th>"
            . $e(_('Listings')) . "</th></tr></thead>\n<tbody>\n";
        foreach ($rows as $row) {
            $links = array();
            foreach ($row['links'] as $link) {
                $name = html_entity_decode($link['name'], ENT_QUOTES, 'UTF-8');
                $links[] = '<a href="' . $e($link['url']) . '" rel="noopener noreferrer nofollow">'
                    /* TRANSLATORS: A link on the public For Sale List. %s is a marketplace's name, such as Sedo. */
                    . $e(sprintf(_('Buy on %s'), $name)) . '</a>';
            }
            $html .= '<tr><td><bdi dir="ltr">' . $e(html_entity_decode($row['domain'], ENT_QUOTES, 'UTF-8')) . '</bdi></td><td>'
                . $e($this->priceText($row, $language)) . '</td><td class="links">' . implode(' ', $links) . "</td></tr>\n";
        }
        $html .= "</tbody>\n</table>\n";
        if (trim($settings['contact']) !== '') $html .= '<p class="contact">' . self::paragraphs($settings['contact']) . "</p>\n";
        return $html . "</main>\n</body>\n</html>\n";
    }

    // The CSV's rows, the same rows and columns as the page, with the price as a plain number and its currency code
    /*
     * The listing URLs for the CSV, space-separated, with U+2066 and U+2069 percent-encoded as a browser sends them: the
     * CSV writer strips those two characters from every cell, which would otherwise change the address
     */
    public static function csvUrls(array $urls)
    {
        return str_replace(array("\u{2066}", "\u{2069}"), array('%E2%81%A6', '%E2%81%A9'), implode(' ', $urls));
    }

    protected function csv(array $rows)
    {
        $csv = array(array(_('Domain'), _('Asking Price'), _('Currency'), _('Listings')));
        foreach ($rows as $row) {
            $no_price = DomainInvesting::isZero($row['asking_price']) || $row['currency'] === '';
            $csv[] = array(html_entity_decode($row['domain'], ENT_QUOTES, 'UTF-8'), $no_price ? _('Make an offer') : $row['asking_price'],
                $no_price ? '' : $row['currency'], self::csvUrls(array_column($row['links'], 'url')));
        }
        return $csv;
    }

} //@formatter:on
