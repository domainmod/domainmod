<?php
/**
 * /tests/Unit/ForSaleListTest.php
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
namespace DomainMOD\Tests\Unit;

use DomainMOD\Currency;
use DomainMOD\DomainInvesting;
use DomainMOD\DomainOffers;
use DomainMOD\ForSaleList;
use DomainMOD\Tests\Support\Instance;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The For Sale List (see ForSaleList and the domain investing plan, section 10.1): the hosts it compares, the listing
 * links it publishes, and the page and CSV it builds, which hold nothing private, no script, and nothing that loads
 */
class ForSaleListTest extends TestCase
{
    // A list built from the given settings and rows, with no database, and the locale switch answered by $switches
    private function list(array $settings, array $rows, $switches = true)
    {
        return new class($settings, $rows, $switches) extends ForSaleList {
            public $settings_given;
            public $rows_given;
            public $switches;
            public $locale_calls = array();

            public function __construct($settings, $rows, $switches)
            {
                $this->settings_given = $settings + array('title' => '', 'intro' => '', 'contact' => '', 'language' => '',
                    'full_url' => 'https://dm.example.net/');
                $this->rows_given = $rows;
                $this->switches = $switches;
            }

            public function settings()
            {
                return $this->settings_given;
            }

            public function rows()
            {
                return $this->rows_given;
            }

            protected function setLocale($language)
            {
                $this->locale_calls[] = $language;
                return $this->switches;
            }

            protected function currency()
            {
                return Instance::withoutConstructor(Currency::class);
            }
        };
    }

    private function row($domain, $asking, array $listings = array(), $min = '0.00')
    {
        return array('id' => crc32($domain), 'domain' => $domain, 'asking_price' => $asking, 'min_offer' => $min,
            'currency' => $asking === '0.00' ? '' : 'USD', 'symbol' => '$', 'symbol_order' => '0', 'symbol_space' => '0',
            'listings' => $listings);
    }

    public static function hosts(): array
    {
        return array(
            'a name, lowercased, without its root dot' => array('Sedo.COM.', 'sedo.com'),
            'a single-label name' => array('localhost', 'localhost'),
            'an internationalized name' => array('bücher.de', 'xn--bcher-kva.de'),
            'a dotted address' => array('127.0.0.1', '127.0.0.1'),
            'two parts' => array('127.1', '127.0.0.1'),
            'hex parts' => array('0x7f.1', '127.0.0.1'),
            'a hex part inside' => array('127.0x0.0.1', '127.0.0.1'),
            'octal parts' => array('0177.0.0.01', '127.0.0.1'),
            'one decimal number' => array('2130706433', '127.0.0.1'),
            'one decimal number above 2147483647' => array('2887778305', '172.32.0.1'),
            'the largest decimal number' => array('4294967295', '255.255.255.255'),
            'a decimal number too big for an address' => array('4294967296', null),
            'a decimal number too long to read' => array('9999999999999999', null),
            'a hex number too long to read' => array('0x10000000000', null),
            'an octal number too long to read' => array('01777777777777', null),
            'an empty hex part' => array('0x.0x.0x.0x', '0.0.0.0'),
            'a part over 255' => array('1.2.3.256', null),
            'five parts' => array('1.2.3.4.5', null),
            'a bad octal part' => array('09.0.0.1', null),
            'a last label that isn\'t a number' => array('1.2.3.a', '1.2.3.a'),
            'an IPv6 literal in brackets' => array('[::1]', '::1'),
            'an IPv6 literal written out' => array('0:0:0:0:0:0:0:1', '::1'),
            'a broken IPv6 literal' => array('[::g]', null),
            'nothing' => array('', null),
        );
    }

    /** @dataProvider hosts */
    #[\PHPUnit\Framework\Attributes\DataProvider('hosts')]
    public function testHostsAreComparedAsABrowserReadsThem($host, $expected): void
    {
        $this->assertSame($expected, ForSaleList::canonicalHost($host));
    }

    public function testCsvUrlsKeepIsolateCharactersPercentEncoded(): void
    {
        $this->assertSame('https://a.example/x%E2%81%A6y%E2%81%A9 https://b.example/', ForSaleList::csvUrls(array("https://a.example/x\u{2066}y\u{2069}", 'https://b.example/')));
    }

    public function testTheInstallHostComesFromTheFullUrl(): void
    {
        $this->assertSame('dm.example.net', ForSaleList::installHost('https://DM.example.net:8443/domainmod/'));
        // Saved without a scheme
        $this->assertSame('dm.example.net', ForSaleList::installHost('dm.example.net/domainmod'));
        $this->assertSame('127.0.0.1', ForSaleList::installHost('http://127.1/'));
        $this->assertSame('::1', ForSaleList::installHost('http://[::1]:8080/'));
        $this->assertSame('intranet', ForSaleList::installHost('http://intranet/'));
        // Unusable
        $this->assertSame('', ForSaleList::installHost(''));
        $this->assertSame('', ForSaleList::installHost('https://'));
        $this->assertSame('', ForSaleList::installHost('http://1.2.3.256/'));
    }

    public function testOnlyPublicListingLinksArePublished(): void
    {
        $host = 'dm.example.net';
        $this->assertSame('', ForSaleList::linkProblem('https://sedo.com/search/details/?domain=example.com', $host));
        $this->assertSame(ForSaleList::LEFT_OUT_URL, ForSaleList::linkProblem('javascript:alert(1)', $host));
        $this->assertSame(ForSaleList::LEFT_OUT_URL, ForSaleList::linkProblem('ftp://sedo.com/x', $host));
        $this->assertSame(ForSaleList::LEFT_OUT_URL, ForSaleList::linkProblem('https://someone:secret@sedo.com/x', $host));
        $this->assertSame(ForSaleList::LEFT_OUT_URL, ForSaleList::linkProblem("https://sedo.com/a b", $host));
        // A percent-encoded host (which a browser decodes, so it could name the installation) is never published
        $this->assertSame(ForSaleList::LEFT_OUT_URL, ForSaleList::linkProblem('https://%64omains.example.com/admin/', ForSaleList::installHost('https://domains.example.com')));
        $this->assertSame(ForSaleList::LEFT_OUT_OWN_HOST, ForSaleList::linkProblem('https://DM.Example.net./domains/', $host));
        // The install's host spelled another way
        $this->assertSame(ForSaleList::LEFT_OUT_OWN_HOST, ForSaleList::linkProblem('https://0x7f.1/x', '127.0.0.1'));
        $this->assertSame(ForSaleList::LEFT_OUT_OWN_HOST, ForSaleList::linkProblem('https://127.0x0.0.1/x', '127.0.0.1'));
        // With no install host, nothing is published
        $this->assertSame(ForSaleList::LEFT_OUT_NO_HOST, ForSaleList::linkProblem('https://sedo.com/x', ''));
        // an install address with a percent-encoded host, which a browser would decode, can't be worked out, so no link
        // is published
        $this->assertSame('', ForSaleList::installHost('https://%64omains.example/admin'));
        $this->assertSame('domains.example', ForSaleList::installHost('https://domains.example/admin'));
        // a full-width address and a backslash before the path are read as a browser reads them
        $this->assertSame('127.0.0.1', ForSaleList::installHost('http://１２７。１/admin'));
        $this->assertSame('127.0.0.1', ForSaleList::installHost('http://１２７.1/admin'));
        $this->assertSame(ForSaleList::LEFT_OUT_OWN_HOST, ForSaleList::linkProblem('http://127.0.0.1/listing', ForSaleList::installHost('http://１２７。１/admin')));
        $this->assertSame('dm.example.net', ForSaleList::installHost('https://dm.example.net\\admin'));
        $this->assertSame('dm.example.net', ForSaleList::installHost("https://dm.exa\tmple.net/domainmod"));
        $this->assertSame('dm.example.net', ForSaleList::installHost('https:\\\\dm.example.net/domainmod'));
        $this->assertSame('dm.example.net', ForSaleList::installHost('https:///dm.example.net/domainmod'));
        $this->assertSame('dm.example.net', ForSaleList::installHost('HTTP:dm.example.net'));
        $this->assertSame('dm.example.net', ForSaleList::installHost("\x01https://dm.example.net/admin\x1f"));
        // a listing link with a #fragment is published, and one to the install's own host is still left out
        $this->assertSame('', ForSaleList::linkProblem('https://market.example/#/listing/example.com', 'dm.example.net'));
        $this->assertSame(ForSaleList::LEFT_OUT_OWN_HOST, ForSaleList::linkProblem('https://dm.example.net/#x', 'dm.example.net'));
    }

    public static function privateHosts(): array
    {
        return array(
            'ten' => array('10.1.2.3'),
            '192.0.0.0/24' => array('192.0.0.8'),
            '192.0.0.0/24, after the anycast pair' => array('192.0.0.11'),
            'carrier-grade NAT' => array('100.64.0.1'),
            'loopback' => array('127.0.0.1'),
            'zero network' => array('0.0.0.0'),
            'link-local' => array('169.254.169.254'),
            '172.16' => array('172.16.0.1'),
            '172.31' => array('172.31.255.254'),
            '192.168' => array('192.168.1.10'),
            'multicast' => array('224.0.0.1'),
            'IPv6 loopback' => array('::1'),
            'IPv6 unspecified' => array('::'),
            'IPv6 unique local' => array('fd12:3456::1'),
            'IPv6 link-local' => array('fe80::1'),
            'IPv6 multicast' => array('ff02::1'),
            'IPv4-mapped' => array('::ffff:192.168.0.1'),
            'IPv4-mapped, hex' => array('::ffff:a00:1'),
            'NAT64' => array('64:ff9b::a00:1'),
            'localhost' => array('localhost'),
            'under localhost' => array('market.localhost'),
            'single label' => array('nas'),
            '.local' => array('printer.local'),
            '.internal' => array('market.corp.internal'),
            '.lan' => array('deals.lan'),
            'home.arpa' => array('box.home.arpa'),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateHosts')]
    public function testPrivateHostsAreRecognized($host): void
    {
        $this->assertTrue(ForSaleList::isPrivateHost($host));
    }

    public function testPublicHostsAreNotPrivate(): void
    {
        // 192.0.0.9 and 192.0.0.10 are the two globally reachable anycast addresses in 192.0.0.0/24 (5.01.0 small fixes)
        foreach (array('172.15.0.1', '172.32.0.1', '100.128.0.1', '8.8.8.8', '2001:4860:4860::8888', '::ffff:8.8.8.8',
            '192.0.0.9', '192.0.0.10', '::ffff:192.0.0.9',
            'sedo.com', 'local.example', 'lan.example.com', 'market.localhost.example') as $host) {
            $this->assertFalse(ForSaleList::isPrivateHost($host), $host);
        }
    }

    // A listing link to a private or internal address is left out of the public files, as the install's own host is.
    // IPv6 literals and single-label names are already refused by the shared URL parser, so they never get this far.
    public function testListingLinksToPrivateAddressesAreLeftOut(): void
    {
        foreach (array('https://10.1.2.3/x', 'https://127.1/x', 'https://169.254.169.254/latest/', 'https://172.16.0.1/x',
            'https://0xc0.0xa8.1.10/x', 'http://market.localhost/x', 'http://printer.local/x', 'http://deals.lan/x') as $url) {
            $this->assertSame(ForSaleList::LEFT_OUT_PRIVATE, ForSaleList::linkProblem($url, 'dm.example.net'), $url);
        }
        foreach (array('https://[::1]/x', 'https://[::ffff:192.168.0.1]/x', 'http://localhost:8080/x', 'http://nas/listing') as $url) {
            $this->assertNotSame('', ForSaleList::linkProblem($url, 'dm.example.net'), $url);
        }
        // public addresses above 127.255.255.255 too, dotted and in hex, whose parsed values are floats on 32-bit PHP
        foreach (array('https://172.32.0.1/x', 'https://8.8.8.8/x', 'https://local.example/x', 'https://151.101.1.1/x',
            'https://0x97.0x65.1.1/x') as $url) {
            $this->assertSame('', ForSaleList::linkProblem($url, 'dm.example.net'), $url);
        }
        // the install's own host is still named as such, even when it's a private address
        $this->assertSame(ForSaleList::LEFT_OUT_OWN_HOST, ForSaleList::linkProblem('https://192.168.1.10/x', '192.168.1.10'));
        $this->assertSame('It points to a private or internal address.', ForSaleList::problemText(ForSaleList::LEFT_OUT_PRIVATE));
    }

    public function testThePageHoldsOnlyWhatIsPublic(): void
    {
        $list = $this->list(array('title' => 'My <b>domains</b>', 'intro' => "Line one\nLine <two>", 'contact' => 'Email me'),
            array(
                $this->row('example.com', '1500.00', array(array('name' => 'Sedo', 'url' => 'https://sedo.com/example.com'),
                    array('name' => 'Afternic', 'url' => 'https://dm.example.net/private'),
                    array('name' => 'Dan', 'url' => '')), '900.00'),
                $this->row('offer.net', '0.00', array(array('name' => 'Bob&#039;s &quot;Market&quot;', 'url' => 'https://bob.example/"x'))),
            ));
        $built = $list->build();
        $html = $built['html'];

        $this->assertStringStartsWith("<!-- domains-for-sale-list -->\n<!DOCTYPE html>\n<html lang=\"en-US\" dir=\"ltr\">", $html);
        $this->assertStringContainsString('<meta http-equiv="Content-Security-Policy" content="default-src &#039;none&#039;; style-src &#039;unsafe-inline&#039;">', $html);
        $this->assertStringContainsString('<meta name="referrer" content="no-referrer">', $html);
        $this->assertStringContainsString('<title>My &lt;b&gt;domains&lt;/b&gt;</title>', $html);
        $this->assertStringContainsString('<p>Line one<br>' . "\n" . 'Line &lt;two&gt;</p>', $html);
        $this->assertStringContainsString('<p class="contact">Email me</p>', $html);
        $this->assertStringContainsString('$1,500.00 USD', $html);
        $this->assertStringContainsString('Make an offer', $html);
        $this->assertStringContainsString('<a href="https://sedo.com/example.com" rel="noopener noreferrer nofollow">Buy on Sedo</a>', $html);
        $this->assertStringContainsString('<a href="https://bob.example/&quot;x" rel="noopener noreferrer nofollow">Buy on Bob&#039;s &quot;Market&quot;</a>', $html);
        // Never the minimum offer, a link to the install, a listing without a link, a script, or anything that loads
        $this->assertStringNotContainsString('900', $html);
        $this->assertStringNotContainsString('dm.example.net', $html);
        $this->assertStringNotContainsString('Buy on Afternic', $html);
        $this->assertStringNotContainsString('Buy on Dan', $html);
        foreach (array('<script', '<img', '<link', '<iframe', '<form', '<base', 'url(', '@import') as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $html, $forbidden);
        }
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html);
        $this->assertSame(array(array('domain' => 'example.com', 'name' => 'Afternic', 'url' => 'https://dm.example.net/private',
            'reason' => ForSaleList::LEFT_OUT_OWN_HOST)), $built['left_out']);
        $this->assertFalse($built['no_host']);

        $this->assertSame(array(array('Domain', 'Asking Price', 'Currency', 'Listings'),
            array('example.com', '1500.00', 'USD', 'https://sedo.com/example.com'),
            array('offer.net', 'Make an offer', '', 'https://bob.example/"x')), $built['csv']);
    }

    public function testTheTitleDefaultsAndTheBlankTextIsLeftOut(): void
    {
        $html = $this->list(array(), array())->build()['html'];
        $this->assertStringContainsString('<title>Domains for Sale</title>', $html);
        $this->assertStringContainsString('<h1>Domains for Sale</h1>', $html);
        $this->assertStringNotContainsString('<p', $html);
    }

    public function testAnUnusableFullUrlPublishesNoLinks(): void
    {
        $built = $this->list(array('full_url' => ''), array($this->row('example.com', '10.00',
            array(array('name' => 'Sedo', 'url' => 'https://sedo.com/x')))))->build();
        $this->assertTrue($built['no_host']);
        $this->assertSame(array(), $built['left_out']);
        $this->assertStringNotContainsString('<a ', $built['html']);
        $this->assertSame('', $built['csv'][1][3]);
    }

    public function testARightToLeftPageLanguageSetsTheDirection(): void
    {
        $list = $this->list(array('language' => 'ar_SA.UTF-8'), array($this->row('example.com', '10.00')));
        $built = $list->build();
        $this->assertStringStartsWith("<!-- domains-for-sale-list -->\n<!DOCTYPE html>\n<html lang=\"ar-SA\" dir=\"rtl\">", $built['html']);
        $this->assertSame(array('ar_SA.UTF-8'), $list->locale_calls);
        $this->assertSame('ar_SA.UTF-8', $built['language']);
        // The domain stays left to right, and the amount is isolated
        $this->assertStringContainsString('<bdi dir="ltr">example.com</bdi>', $built['html']);
        $this->assertStringContainsString("\u{2066}\$10.00\u{2069} USD", $built['html']);
    }

    public function testALanguageTheServerCantSwitchToFallsBackToEnglish(): void
    {
        $list = $this->list(array('language' => 'ar_SA.UTF-8'), array(), false);
        $built = $list->build();
        $this->assertSame(ForSaleList::FALLBACK_LANGUAGE, $built['language']);
        $this->assertStringStartsWith("<!-- domains-for-sale-list -->\n<!DOCTYPE html>\n<html lang=\"en-US\" dir=\"ltr\">", $built['html']);
    }

    public function testTheLocaleIsPutBackAfterTheBuild(): void
    {
        $before = setlocale(LC_ALL, 0);
        $lang = getenv('LANG');
        $this->list(array('language' => 'ar_SA.UTF-8'), array(), false)->build();
        $this->assertSame($before, setlocale(LC_ALL, 0));
        $this->assertSame($lang, getenv('LANG'));
    }

    // Only domains marked for sale, and never a Sold or Expired one, are read for the public files
    public function testOnlyDomainsForSaleAreRead(): void
    {
        $pdo = new RecordingPdo();
        $this->assertSame(array(), (new ForSaleList($pdo))->rows());
        $sql = $pdo->log[0]['sql'];
        $this->assertStringContainsString("WHERE d.for_sale = '1'", $sql);
        $this->assertStringContainsString("AND d.active NOT IN ('0', '10')", $sql);
    }

    // The public page stays a real table on narrow screens, with its headings, and its cells wrap rather than scroll
    public function testThePublicPageKeepsItsTableOnNarrowScreens(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/ForSaleList.php');
        $this->assertStringNotContainsString('thead{display:none}', $source);
        $this->assertStringNotContainsString('white-space:nowrap', $source);
        $this->assertStringContainsString('h1,td,.contact,main>p{overflow-wrap:anywhere}', $source);
    }

    // The page's own downloads and preview: signed-in only, with the strict policy, never a link that acts
    public function testThePageServesTheSameBytesWithAStrictPolicy(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/domains/for-sale.php');
        $this->assertLessThan(strpos($source, "\$download === 'html'"), strpos($source, '$system->authCheck();'));
        // The signed-in table sits in the dense tables' own scrolling box (see css/base.css), as a DataTable (see
        // testTheSignedInTableIsADataTable())
        $this->assertMatchesRegularExpression('#<div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<\?php echo htmlspecialchars\(_\(\'Domains for Sale\'\), ENT_QUOTES, \'UTF-8\'\); \?>">\n\s*<table id="<\?php echo \$slug; \?>" class="<\?php echo \$datatable_class; \?>">#', $source);
        // The missing-URL warning names the menu the setting is in
        $this->assertStringContainsString('Administration -> System Settings', ForSaleList::problemText(ForSaleList::LEFT_OUT_NO_HOST));
        $this->assertStringContainsString("header('Content-Security-Policy: ' . DomainMOD\\ForSaleList::CSP", $source);
        $this->assertStringContainsString("header('X-Content-Type-Options: nosniff');", $source);
        $this->assertStringContainsString('$export->openFile(DomainMOD\\ForSaleList::CSV_FILE, null);', $source);
        // The settings are saved only by an administrator's POST, with the CSRF check showFormTop() adds
        $post = strpos($source, "if (\$_SERVER['REQUEST_METHOD'] == 'POST' && \$available) {");
        $this->assertNotFalse($post);
        $this->assertLessThan(strpos($source, 'UPDATE settings'), strpos($source, '$system->checkAdminUser(', $post));
        $this->assertLessThan(strpos($source, 'UPDATE settings'), strpos($source, '$system->readOnlyCheck(', $post));
    }

    // The signed-in table is a standard DataTable, as the other lists are (see DenseListTableTest): sortable headings,
    // a search, entries per page, and paging, with its prices and offers sorted by the numbers in their data-order (the
    // prices in the user's currency). The public page and CSV stay plain, with none of it.
    public function testTheSignedInTableIsADataTable(): void
    {
        $root = dirname(__DIR__, 2);
        $settings = (string) file_get_contents($root . '/_includes/settings/domains-for-sale.inc.php');
        $this->assertStringContainsString('$slug = "domains-for-sale";', $settings);
        $this->assertStringContainsString("\$datatable_class = 'table domainmod-dense-table domainmod-table-start';", $settings);
        // The footer starts the table from $datatable_options (see _includes/layout/footer.inc.php)
        $this->assertSame(1, substr_count($settings, "domainmodTable("));
        $this->assertStringContainsString("\$datatable_options = 'domainmodTable(\\'#' . \$slug . '\\', {", $settings);
        $this->assertStringContainsString('<?php echo $datatable_options ?? \'\'; ?>', (string) file_get_contents($root . '/_includes/layout/footer.inc.php'));
        foreach (array('"paging": true,', '"lengthChange": true,', '"searching": true,', '"info": true,', '"ordering": true,',
                     '"order": [[ 0, "asc" ]],') as $option) {
            $this->assertStringContainsString($option, $settings, $option);
        }

        $source = (string) file_get_contents($root . '/domains/for-sale.php');
        $this->assertSame(1, substr_count($source, '<table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">'));
        $this->assertStringContainsString('<td data-order="<?php echo DomainMOD\\DomainInvesting::priceOrder($row, \'asking_price\', $price_sorts[(int) $row[\'id\']] ?? null); ?>">', $source);
        $this->assertStringContainsString('<td data-order="<?php echo DomainMOD\\DomainInvesting::priceOrder($row, \'min_offer\', $price_sorts[(int) $row[\'id\']] ?? null); ?>">', $source);
        $this->assertStringContainsString('<td data-order="<?php echo $offer_summary === null ? 0 : (int) $offer_summary[\'count\']; ?>">', $source);
        $this->assertStringContainsString('<td data-order="<?php echo DomainMOD\\DomainOffers::highestOrder($offer_summary); ?>">', $source);
        // The money columns sort "place|value" (see testTheMoneyColumnsSortAsTheDomainsListDoes()): the three headings
        // carry the class the settings give that sort type to
        $this->assertMatchesRegularExpression('/"columnDefs": \[ \{\s+type: "domainmod-in-group",\s+targets: +"\.domainmod-col-amount"\s+\} \],/', $settings);
        $this->assertSame(3, substr_count($source, '<th class="domainmod-col-amount">'));
        // Ties stay in the table's opening order (by domain) when a column is sorted descending too, as the Domains list
        // breaks them (DomainList::TIE_BREAK), where DataTables would otherwise reverse them
        $this->assertStringContainsString('"orderDescReverse": false,', $settings);
        foreach (array("_('Asking Price')", "_('Minimum Offer')", "_('Highest Offer')") as $heading) {
            $this->assertMatchesRegularExpression('/<th class="domainmod-col-amount"><\?php echo (htmlspecialchars\()?' . preg_quote($heading, '/') . '/', $source, $heading);
        }
        $this->assertStringContainsString("DataTable.type('domainmod-in-group', {", (string) file_get_contents($root . '/js/datatables.js'));
        // The rates are read only once the downloads have been served
        $this->assertGreaterThan(strpos($source, "if (\$available && \$download === 'csv') {"),
            strpos($source, 'DomainMOD\\DomainInvesting::conversionSql('));

        $class = (string) file_get_contents($root . '/classes/DomainMOD/ForSaleList.php');
        foreach (array('data-order', 'domainmodTable', 'datatable', 'dataTable') as $text) {
            $this->assertStringNotContainsString($text, $class, $text);
        }
    }

    // The signed-in table's money columns sort as the Domains list sorts its matching columns (see
    // DomainInvesting::priceSort() and DomainOffers::highestSort()): an amount that can't be converted ("No rate") last
    // whichever way the column is sorted, then the converted amount, with no price or no offer counting as 0, then the
    // domain. Each cell's data-order is "place|value", which js/datatables.js's domainmod-in-group type sorts as the
    // place ascending, then the value in the chosen direction, with DataTables keeping ties in the table's order (by
    // domain) both ways, as sorted() does here.
    public function testTheMoneyColumnsSortAsTheDomainsListDoes(): void
    {
        $row = function ($domain, $asking, $min, $currency) {
            return array('id' => $domain, 'domain' => $domain . '.com', 'asking_price' => $asking, 'min_offer' => $min,
                'currency' => $currency);
        };
        $sort = function ($currency, $asking, $min, $asking_order, $min_order) {
            return array('currency' => $currency, 'asking_price' => $asking, 'min_offer' => $min,
                'asking_price_order' => $asking_order, 'min_offer_order' => $min_order);
        };
        // Domain 1: $1,200 (USD), 2: no price ("Make an offer"), 3: Lek100.00 (no rate), 4: EUR 1,000 (= $1,334.60),
        // 5: a price with no currency (shown as "Make an offer"), 6: £800 (= $1,252.64), 7: Lek5,000.00 (no rate)
        $rows = array($row(1, '1200.00', '1000.00', 'USD'), $row(2, '0.00', '0.00', 'USD'), $row(3, '100.00', '50.00', 'ALL'),
            $row(4, '1000.00', '0.00', 'EUR'), $row(5, '700.00', '0.00', ''), $row(6, '800.00', '500.00', 'GBP'),
            $row(7, '5000.00', '0.00', 'ALL'));
        $sorts = array(1 => $sort('USD', '1200.00', '1000.00', '1200.000000', '1000.000000'),
            2 => $sort('USD', '0.00', '0.00', null, null), 3 => $sort('ALL', '100.00', '50.00', null, null),
            4 => $sort('EUR', '1000.00', '0.00', '1334.600000', null), 5 => $sort(null, '700.00', '0.00', null, null),
            6 => $sort('GBP', '800.00', '500.00', '1252.640000', '782.900000'), 7 => $sort('ALL', '5000.00', '0.00', null, null));
        $orders = function ($key) use ($rows, $sorts) {
            $values = array();
            foreach ($rows as $index => $row) $values[$index + 1] = DomainInvesting::priceOrder($row, $key, $sorts[$row['id']]);
            return $values;
        };

        $asking = $orders('asking_price');
        $this->assertSame(array(1 => '0|1200.000000', 2 => '0|0', 3 => '1|', 4 => '0|1334.600000', 5 => '0|0',
            6 => '0|1252.640000', 7 => '1|'), $asking);
        $this->assertSame(array(2, 5, 1, 6, 4, 3, 7), $this->sorted($asking, 1));
        $this->assertSame(array(4, 6, 1, 2, 5, 3, 7), $this->sorted($asking, -1));

        // Minimum Offer: no minimum (shown as "-") counts as 0, and Lek50.00 has no rate
        $min = $orders('min_offer');
        $this->assertSame(array(2, 4, 5, 7, 6, 1, 3), $this->sorted($min, 1));
        $this->assertSame(array(1, 6, 2, 4, 5, 7, 3), $this->sorted($min, -1));

        // A price or currency that changed after the sort query read it can't be compared, so it sorts with "No rate",
        // never by a value the row doesn't show. A price with no sort row at all sorts with "No rate" too, and no price
        // still counts as 0.
        $this->assertSame('1|', DomainInvesting::priceOrder($row(1, '1300.00', '0.00', 'USD'), 'asking_price', $sorts[1]));
        $this->assertSame('1|', DomainInvesting::priceOrder($row(1, '1200.00', '0.00', 'EUR'), 'asking_price', $sorts[1]));
        $this->assertSame('1|', DomainInvesting::priceOrder($row(1, '1200.00', '0.00', 'USD'), 'asking_price', null));
        $this->assertSame('0|0', DomainInvesting::priceOrder($row(1, '0.00', '0.00', 'USD'), 'asking_price', null));

        // Highest Offer: no offers, or inquiries only (shown as "-"), count as 0, "No rate" sorts last, and 0.00 is an amount
        $summary = function ($offer_rows, $highest) {
            return array('count' => $offer_rows + 1, 'offer_rows' => $offer_rows, 'highest' => $highest);
        };
        $highest = array(1 => DomainOffers::highestOrder($summary(2, '1800.00')), 2 => DomainOffers::highestOrder(null),
            3 => DomainOffers::highestOrder($summary(1, null)), 4 => DomainOffers::highestOrder($summary(0, null)),
            5 => DomainOffers::highestOrder($summary(1, '80.08')), 6 => DomainOffers::highestOrder($summary(1, '0.00')));
        $this->assertSame(array(1 => '0|1800.00', 2 => '0|0', 3 => '1|', 4 => '0|0', 5 => '0|80.08', 6 => '0|0.00'), $highest);
        $this->assertSame(array(2, 4, 6, 5, 1, 3), $this->sorted($highest, 1));
        $this->assertSame(array(1, 5, 2, 4, 6, 3), $this->sorted($highest, -1));
    }

    // The row numbers of $values (row => "place|value") sorted as domainmod-in-group sorts them in $direction (1 or -1):
    // the place ascending, then the value (all numbers here) in the direction, then the row's place in the table
    private function sorted(array $values, $direction)
    {
        $rows = array_keys($values);
        usort($rows, function ($a, $b) use ($values, $direction) {
            list($a_place, $a_value) = explode('|', $values[$a], 2);
            list($b_place, $b_value) = explode('|', $values[$b], 2);
            $a_value = $a_value === '' ? null : (float) $a_value;
            $b_value = $b_value === '' ? null : (float) $b_value;
            if ((int) $a_place !== (int) $b_place) return (int) $a_place - (int) $b_place;
            if ($a_value !== null && $b_value !== null && $a_value != $b_value) return $direction * ($a_value <=> $b_value);
            return $a - $b;
        });
        return $rows;
    }

    // Empty cells on the signed-in table show "-", as the Marketplaces list's do: a missing Minimum Offer, Listed On,
    // Offers, or Highest Offer (none, or inquiries only). Asking Price always shows something ("Make an offer").
    public function testTheSignedInTableMarksEmptyCells(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/domains/for-sale.php');
        $this->assertStringContainsString("<?php echo \$price(\$row['min_offer']) !== '' ? \$price(\$row['min_offer']) : '-'; ?></td>", $source);
        $this->assertStringContainsString("<td><?php echo \$listed ? implode(', ', \$listed) : '-'; ?></td>", $source);
        $this->assertStringContainsString("<?php echo \$offer_summary === null ? '-' : number_format((int) \$offer_summary['count']); ?></td>", $source);
        $this->assertStringContainsString("<?php echo \$highest_text !== '' ? htmlspecialchars(\$highest_text, ENT_QUOTES, 'UTF-8') : '-'; ?></td>", $source);
        // The table's body has no cell left empty
        $body = substr($source, strpos($source, '<tbody>'), strpos($source, '</tbody>') - strpos($source, '<tbody>'));
        $this->assertSame(0, preg_match("/: '' ?;? ?\?><\/td>/", $body));
        $this->assertStringContainsString("DomainMOD\\DomainOffers::highestText(", $body);
        $this->assertSame('', DomainOffers::highestText(0, null, array()));
    }

    /*
     * Form::showInputText() and showInputTextarea() escape the value themselves, so the for-sale fields hand them the
     * plain value. Escaping it first showed "&lt;" in the field, and saving the form again stored that text.
     */
    public function testForSaleFieldValuesAreEscapedOnlyOnce(): void
    {
        $root = dirname(__DIR__, 2);
        $checks = array(
            'domains/for-sale.php' => array('$new_title', '$new_intro', '$new_contact'),
            'classes/DomainMOD/DomainInvesting.php' => array('$state[\'asking\']', '$state[\'min\']'),
            'bulk/main/index.php' => array('$new_asking_price', '$new_min_offer'));
        foreach ($checks as $file => $values) {
            $source = file_get_contents($root . '/' . $file);
            foreach ($values as $value) {
                $this->assertStringNotContainsString('htmlspecialchars(' . $value, $source, "$file escapes $value twice");
            }
        }
    }

    // GNU gettext also reads LANGUAGE, ahead of the locale, so the build clears an inherited one (an English page
    // would otherwise get, say, Arabic headings) and puts it back afterwards
    public function testAnInheritedLanguageVariableIsClearedForTheBuildAndPutBack(): void
    {
        $saved = getenv('LANGUAGE');
        putenv('LANGUAGE=ar_SA');
        try {
            $this->list(array('language' => 'en_US.UTF-8'), array(), false)->build();
            $this->assertSame('ar_SA', getenv('LANGUAGE'));
        } finally {
            putenv($saved === false ? 'LANGUAGE' : 'LANGUAGE=' . $saved);
        }
        $source = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/ForSaleList.php');
        $switch = substr($source, strpos($source, 'protected function switchLanguage('), 600);
        $this->assertLessThan(strpos($switch, 'self::isEnglish($language) ||'), strpos($switch, "putenv('LANGUAGE');"));
    }

} //@formatter:on
