<?php
/**
 * /tests/Unit/DomainForSaleTest.php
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

use DomainMOD\DomainInvesting;
use DomainMOD\DomainOffers;
use DomainMOD\Form;
use DomainMOD\Tests\Support\FakeDatabase;
use PHPUnit\Framework\TestCase;

/*
 * Domain investing's for-sale details (part 1, see DomainInvesting): the checks a form's values go through, the
 * listings' fingerprint and export text, the read-only view, and the availability check
 */
class DomainForSaleTest extends TestCase
{
    protected function setUp(): void
    {
        Form::$field_errors = array();
        DomainInvesting::resetAvailable();
    }

    protected function tearDown(): void
    {
        Form::$field_errors = array();
        DomainInvesting::resetAvailable();
    }

    public static function prices(): array
    {
        return array(
            'blank, for no price' => array('', '', '0.00'),
            'a whole number' => array('2500', '', '2500.00'),
            'one decimal' => array('2500.5', '', '2500.50'),
            'leading zeros' => array('007.10', '', '7.10'),
            'zero' => array('0', '', '0.00'),
            'the largest' => array('9999999999.99', '', '9999999999.99'),
            'too large' => array('10000000000', 'The largest price that can be saved is 9999999999.99.', '0.00'),
            'a decimal comma' => array('2500,50', 'Use a period for decimals, such as 2500.00.', '0.00'),
            'negative' => array('-5', "A price can't be negative.", '0.00'),
            'three decimals' => array('1.234', 'Enter the price as a number with up to two decimal places, such as 2500.00.', '0.00'),
            'thousands separators' => array('2,500.00', 'Enter the price as a number with up to two decimal places, such as 2500.00.', '0.00'),
            'a currency symbol' => array('$5', 'Enter the price as a number with up to two decimal places, such as 2500.00.', '0.00'),
        );
    }

    /** @dataProvider prices */
    #[\PHPUnit\Framework\Attributes\DataProvider('prices')]
    public function testPricesAreReadExactly($typed, $message, $amount): void
    {
        $this->assertSame(array($message, $amount), DomainInvesting::parsePrice($typed));
    }

    public function testTheMinimumOfferCantBeMoreThanTheAskingPrice(): void
    {
        $this->assertSame('', DomainInvesting::priceOrderError('100.00', '100.00'));
        $this->assertSame('', DomainInvesting::priceOrderError('0.00', '500.00'));
        $this->assertSame('', DomainInvesting::priceOrderError('500.00', '0.00'));
        $this->assertSame("The Minimum Offer can't be more than the Asking Price.", DomainInvesting::priceOrderError('100.00', '100.01'));
        // Compared as exact decimals, not floats
        $this->assertSame(1, DomainInvesting::compare('9999999999.99', '9999999999.98'));
        $this->assertSame(0, DomainInvesting::compare('010.50', '10.5'));
    }

    public function testAPriceWithNoAmountHasNoCurrency(): void
    {
        $this->assertSame(0, DomainInvesting::savedCurrencyId('0.00', '0.00', 7));
        $this->assertSame(7, DomainInvesting::savedCurrencyId('0.00', '5.00', 7));
    }

    public function testMarketplaceNamesAndUrlsAreChecked(): void
    {
        $this->assertSame('', DomainInvesting::nameError('Sedo'));
        $this->assertSame('Enter the Marketplace name', DomainInvesting::nameError(' a '));
        $this->assertSame('Enter the Marketplace name', DomainInvesting::nameError(array('Sedo')));
        $this->assertSame("The name can't contain a | character.", DomainInvesting::nameError('Sedo | Afternic'));
        $this->assertSame('The name can be up to 100 characters long.', DomainInvesting::nameError(str_repeat('é', 101)));
        // measured as it's stored, HTML-escaped, so a name that fits as typed but not once its & is escaped is refused
        $this->assertSame('', DomainInvesting::nameError(str_repeat('a', 91) . ' & Co'));
        $this->assertSame('The name can be up to 100 characters long.', DomainInvesting::nameError(str_repeat('a', 90) . ' & Domains'));
        $url = 'https://sedo.com/?a=1&b=' . str_repeat('c', 231);
        $this->assertSame(255, strlen($url));
        $this->assertSame('', DomainInvesting::urlError($url, 255));
        $this->assertSame('The URL can be up to 255 characters long.', DomainInvesting::urlError($url, 255, true));
        // counted in characters, as the columns count them, not bytes
        $this->assertSame('', DomainInvesting::urlError('https://sedo.com/' . str_repeat('é', 120), 255));
        // a #fragment, as some marketplaces' listing links have, is fine, and the rest of the URL is still checked
        $this->assertSame('', DomainInvesting::urlError('https://market.example/#/listing/example.com', 2048));
        $this->assertSame('Enter a URL that starts with http:// or https://.', DomainInvesting::urlError('ftp://market.example/#x', 2048));
        // a host a browser refuses, since its last label is a number
        $this->assertSame('Enter a URL that starts with http:// or https://.', DomainInvesting::urlError('https://marketplace.123/listing', 2048));
        $this->assertSame('', DomainInvesting::urlError('https://127.1/listing', 2048));
        $this->assertNotSame('', DomainInvesting::urlError('https://user:pass@market.example/#x', 2048));
        $this->assertSame('', DomainInvesting::urlError('', 255));
        $this->assertSame('', DomainInvesting::urlError('https://sedo.com/search/?q=example', 255));
        $this->assertSame('Enter a URL that starts with http:// or https://.', DomainInvesting::urlError('javascript:alert(1)', 255));
        $this->assertSame('Enter a URL that starts with http:// or https://.', DomainInvesting::urlError('sedo.com', 255));
        $this->assertSame('Enter a URL that starts with http:// or https://.', DomainInvesting::urlError("https://sedo.com/a\tb", 255));
        $this->assertNotSame('', DomainInvesting::urlError('https://user:pass@sedo.com/', 255));
        $this->assertSame('The URL can be up to 20 characters long.', DomainInvesting::urlError('https://sedo.com/' . str_repeat('a', 10), 20));
    }

    public function testThePostedSectionIsReadSafely(): void
    {
        $state = DomainInvesting::postedState(array('new_for_sale' => '1', 'new_asking_price' => ' 100 ', 'new_min_offer' => array('x'),
            'new_sale_currency_id' => '3', 'new_listed' => array('2' => '1', '0' => '1', 'x' => '1', '5' => '0', '9' => '1'),
            'new_listing_url' => array('2' => ' https://sedo.com/x ', '9' => array('bad'))));
        $this->assertSame(array('on' => 1, 'asking' => '100', 'min' => '', 'currency_id' => 3,
            'listings' => array(2 => 'https://sedo.com/x', 9 => '')), $state);
        $this->assertSame(array(), DomainInvesting::postedListings('1', array()));
    }

    public function testACheckedSectionReturnsWhatToSave(): void
    {
        $form = new Form();
        $state = array('on' => 1, 'asking' => '1500', 'min' => '900.5', 'currency_id' => 3, 'listings' => array(2 => 'https://sedo.com/x', 4 => ''));
        $this->assertSame(array('1500.00', '900.50', 3, array(2 => 'https://sedo.com/x', 4 => '')),
            DomainInvesting::checkedState($form, $state, array(2 => 'Sedo', 4 => 'Afternic'), array(1, 3)));
        $this->assertSame(array(), Form::$field_errors);
    }

    public function testEachMistakeIsMarkedUnderItsField(): void
    {
        $form = new Form();
        $state = array('on' => 1, 'asking' => '100', 'min' => '200', 'currency_id' => 99,
            'listings' => array(2 => 'ftp://sedo.com/', 8 => ''));
        $this->assertNull(DomainInvesting::checkedState($form, $state, array(2 => 'Sedo'), array(1, 3)));
        $this->assertSame(array('new_min_offer', 'new_sale_currency_id', 'new_listing_url_2', 'new_listed'), array_keys(Form::$field_errors));
        $this->assertSame(array(DomainInvesting::marketplaceGoneMessage()), Form::$field_errors['new_listed']);
    }

    // A price needs a currency from the list: with none chosen, the price would be saved with no currency
    public function testAPriceNeedsACurrency(): void
    {
        foreach (array(array('2500', ''), array('', '900')) as $prices) {
            $form = new Form();
            Form::$field_errors = array();
            $state = array('on' => 1, 'asking' => $prices[0], 'min' => $prices[1], 'currency_id' => 0, 'listings' => array());
            $this->assertNull(DomainInvesting::checkedState($form, $state, array(), array(1, 3)));
            $this->assertSame(array('new_sale_currency_id'), array_keys(Form::$field_errors));
        }
    }

    // The Bulk Updater sets for_sale_date before for_sale: MySQL sets a single-table UPDATE's columns left to right, so
    // the date's IF() would otherwise read the new for_sale and keep the empty date
    public function testTheBulkUpdaterDatesASaleBeforeMarkingIt(): void
    {
        $bulk = (string) file_get_contents(dirname(__DIR__, 2) . '/bulk/main/index.php');
        $this->assertMatchesRegularExpression('/\$bulk_set = "for_sale_date = IF\(for_sale = \'1\', for_sale_date, :for_sale_date\),\s+for_sale = \'1\',/', $bulk);
    }

    // The Domains for Sale page is a click from the Dashboard and the Domains page, once any domain is for sale: the
    // Dashboard's total before Sold Domains, and the Domains page's For Sale button, whatever the filters are
    public function testTheDomainsForSalePageIsLinkedWhileAnyDomainIsForSale(): void
    {
        $root = dirname(__DIR__, 2);
        $dashboard = (string) file_get_contents($root . '/dashboard/index.php');
        // The total is added inside its guard, so it never shows with a zero count
        $total = strpos($dashboard, "if (\$total_for_sale) {\n    \$totals[] = array('/domains/for-sale.php'");
        $this->assertNotFalse($total);
        $sold = strpos($dashboard, "\$totals[] = array('/domains/index.php?is_active=10'");
        $this->assertNotFalse($sold);
        $this->assertLessThan($sold, $total);
        // The Domains page's button is added after the list and its empty states, so a filter that empties the list
        // never hides it, and it's the page's only link to the Domains for Sale page
        $domains = (string) file_get_contents($root . '/domains/index.php');
        $button = strpos($domains, "if (\$investing_available && DomainMOD\\DomainInvesting::forSaleCount(\$pdo) > 0) {\n"
            . "    \$layout->addPageAction(_('For Sale'), \$web_root . '/domains/for-sale.php', 'bi-tag');\n}");
        $this->assertNotFalse($button);
        $empty_state = strrpos($domains, "_('No domains match your filters')");
        $this->assertNotFalse($empty_state);
        $this->assertLessThan($button, $empty_state);
        // It comes straight after the page's last top-level block closes, outside the list's if ($result) and its else
        $top = strpos($domains, "\n}\n\n// While any domain is for sale, a For Sale button");
        $this->assertNotFalse($top);
        $this->assertLessThan($button, $top);
        $this->assertStringNotContainsString('{', substr($domains, $top + 2, $button - $top - 2));
        $this->assertSame(1, substr_count($domains, '/domains/for-sale.php'));
        $this->assertStringNotContainsString("_('For Sale List')", $domains);
    }

    // Only live domains marked for sale are counted, and nothing before the 5.01.0 update
    public function testTheForSaleCountLeavesOutSoldAndExpiredDomains(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/DomainInvesting.php');
        $start = strpos($source, 'public static function forSaleCount(');
        $body = substr($source, $start, strpos($source, "\n    }\n", $start) - $start);
        $this->assertStringContainsString('if (!self::isAvailable($pdo)) return null;', $body);
        $this->assertStringContainsString("WHERE for_sale = '1'", $body);
        $this->assertStringContainsString("AND active NOT IN ('\" . implode(\"', '\", self::CLOSED_STATUSES) . \"')", $body);
        $this->assertSame(array(0, 10), DomainInvesting::CLOSED_STATUSES);
    }

    // A Listing URL's mistake is tied to its field for screen readers, as Form's own fields tie theirs
    public function testAListingUrlMistakeIsTiedToItsField(): void
    {
        $form = new Form();
        $form->addFieldError('new_listing_url_2', 'Enter a URL that starts with http:// or https://.');
        $state = array('on' => 1, 'asking' => '', 'min' => '', 'currency_id' => 0, 'listings' => array(2 => 'ftp://sedo.com/'));
        $html = DomainInvesting::editFields($form, $state, array(2 => 'Sedo'), array(), '', '');
        $this->assertMatchesRegularExpression('/id="new_listing_url_2"[^>]* aria-invalid="true" aria-describedby="new_listing_url_2-error"/', $html);
        $this->assertStringContainsString('id="new_listing_url_2-error"', $html);
    }

    // Mark For Sale writes the rows the capture locked, never the ids looked up before the transaction
    public function testTheBulkUpdaterMarksTheLockedRows(): void
    {
        $bulk = (string) file_get_contents(dirname(__DIR__, 2) . '/bulk/main/index.php');
        $start = strpos($bulk, "'bulk_MFS'");
        $this->assertNotFalse($start);
        $block = substr($bulk, $start, (int) strpos($bulk, '} elseif ($action == "RFS")', $start) - $start);
        $this->assertStringContainsString('$bulk_ids = $bulk_lock_ids($domain_array);', $block);
        $this->assertStringNotContainsString('$bulk_known_ids', $block);
    }

    // A form drawn before a restore is drawn again without its marketplace and currency ids, which may name others now
    public function testAFormFromBeforeARestoreIsDrawnAgainWithoutItsIds(): void
    {
        $root = dirname(__DIR__, 2);
        $add = (string) file_get_contents($root . '/domains/add.php');
        $this->assertMatchesRegularExpression("/RestoreGeneration::changedMessage\\(\\) \\. '<BR>';\\s+\\\$for_sale_valid = false;\\s+\\/\\/[^\\n]+\\s+\\\$for_sale_state\\['listings'\\] = array\\(\\);\\s+\\\$for_sale_state\\['currency_id'\\] = 0;/", $add);
        // The Bulk Updater drops them before any other check, such as a missing domain, can draw the form again
        $bulk = (string) file_get_contents($root . '/bulk/main/index.php');
        $stale = strpos($bulk, '$bulk_for_sale_stale = ');
        $this->assertNotFalse($stale);
        $this->assertLessThan(strpos($bulk, '$domain->findInvalidDomains($domain_array)'), $stale);
        $this->assertMatchesRegularExpression("/if \\(\\\$bulk_for_sale_stale\\) \\{\\s+\\\$new_listed = array\\(\\);\\s+\\\$new_sale_currency_id = 0;/", $bulk);
        $this->assertStringContainsString("if (\$bulk_for_sale_stale) {\n                        \$_SESSION['s_message_danger'] .= DomainMOD\\RestoreGeneration::changedMessage()", $bulk);
    }

    // Typing a Listing URL ticks its marketplace, since a URL is only saved with its box ticked
    public function testTypingAListingUrlTicksItsMarketplace(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/js/for-sale-section.js');
        $this->assertStringContainsString("section.querySelectorAll('input[id^=\"new_listing_url_\"]')", $script);
        $this->assertStringContainsString("document.getElementById('new_listed_' + url.id.slice('new_listing_url_'.length))", $script);
        $this->assertStringContainsString("if (box && url.value.trim() !== '') box.checked = true;", $script);
    }

    /*
     * While the switch is off, the fields are greyed without dimming their text (small fixes batch 4: opacity-50 took
     * the labels to 3.12:1 and the help text to 2.24:1, under WCAG's 4.5:1, and the fields aren't disabled): the server,
     * the script, and the stylesheet use the same class, and nothing uses opacity-50 any more
     */
    public function testTheFieldsAreGreyedWithoutDimmingTheirText(): void
    {
        $root = dirname(__DIR__, 2);
        $class = (string) file_get_contents($root . '/classes/DomainMOD/DomainInvesting.php');
        $script = (string) file_get_contents($root . '/js/for-sale-section.js');
        $css = (string) file_get_contents($root . '/css/base.css');
        $this->assertStringContainsString("\$html .= '<div data-domainmod-for-sale-fields' . (\$state['on'] ? '' : ' class=\"domainmod-for-sale-off\"') . '>';", $class);
        $this->assertStringContainsString("fields.classList.toggle('domainmod-for-sale-off', !toggle.checked);", $script);
        $this->assertStringNotContainsString('opacity-50', $class . $script);
        $rule = substr($css, strpos($css, '.domainmod-for-sale-off .form-control,'));
        $rule = substr($rule, 0, strpos($rule, '}'));
        $this->assertStringContainsString('background-color: var(--bs-secondary-bg);', $rule);
        $this->assertStringNotContainsString('opacity', $rule);
        $this->assertStringNotContainsString('color: var(--bs-secondary-color)', $rule);
    }

    /*
     * A Save sends only the ticked marketplaces' Listing URLs that aren't blank (5.01.0 small fixes): every
     * marketplace's field was posted, so a site with very many marketplaces and a low max_input_vars could lose the
     * form's end marker and refuse every save. The server reads only the ticked ones anyway (postedListings()).
     */
    public function testUntickedListingUrlsAreNotPosted(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/js/for-sale-section.js');
        $this->assertStringContainsString("form.addEventListener('formdata', function (event) {", $script);
        // (blank only as PHP's trim() sees it, so a URL of a non-breaking space still reaches the server's check)
        $this->assertStringContainsString('if (!box || !box.checked || /^[ \\t\\n\\r\\0\\x0B]*$/.test(url.value)) event.formData.delete(url.name);', $script);
        // The script's selectors and the name it deletes match the fields the section draws, inside a form
        $html = DomainInvesting::editFields(new Form(), array('on' => 1, 'asking' => '', 'min' => '', 'currency_id' => 0,
            'listings' => array()), array(2 => 'Sedo'), array(), '', '');
        $this->assertStringContainsString('name="new_listed[2]" id="new_listed_2"', $html);
        $this->assertMatchesRegularExpression('/name="new_listing_url\[2\]" id="new_listing_url_2"/', $html);
        $this->assertStringContainsString('data-domainmod-for-sale-section', $html);
        $this->assertStringContainsString("var form = section.closest('form');", $script);
        // An unticked marketplace's URL is never read, and a ticked one without a URL is saved with none, so leaving them
        // out changes nothing that's saved
        $this->assertSame(array(2 => 'https://sedo.com/x', 5 => ''), DomainInvesting::postedListings(array('2' => '1', '5' => '1'),
            array('2' => 'https://sedo.com/x')));
    }

    /*
     * The Marketplaces page counts every listed domain, Sold and Expired ones too (5.01.0 small fixes): their listings
     * are kept and still stop the marketplace being deleted, so a page that left them out could show a dash while Delete
     * said a domain was still listed, with no way to find it. The count's link opens the Domains list in All Statuses.
     */
    public function testTheMarketplacesPageCountsRetainedListings(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/marketplaces.php');
        // (nothing follows the join's condition on its line, whatever SQL the page adds after it)
        $this->assertMatchesRegularExpression('/LEFT JOIN domains AS d ON d\.id = dl\.domain_id(?="|\n)/', $page);
        $this->assertStringNotContainsString("d.active NOT IN ('0', '10')", $page);
        $this->assertStringContainsString('<a href="../domains/index.php?mpid=<?php echo (int) $row->id; ?>&amp;is_active=ALL">', $page);
        // The delete counts the same listings
        $edit = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/edit/marketplace.php');
        $this->assertStringContainsString("SELECT count(*)\n            FROM domain_listings\n            WHERE marketplace_id = :mpid", $edit);
    }

    // Mark For Sale's success notice is shown only when a domain was marked (every one could be Sold or Expired)
    public function testTheBulkUpdaterSaysSoOnlyWhenADomainWasMarked(): void
    {
        $bulk = (string) file_get_contents(dirname(__DIR__, 2) . '/bulk/main/index.php');
        $this->assertStringContainsString("if (\$bulk_open) \$_SESSION['s_message_success'] .= _('Domains marked as for sale') . '<BR>';", $bulk);
    }

    // The Change History's listings value is escaped once throughout (the names are stored escaped, and so is the URL),
    // so two URLs that differ only by an escaped & still read differently once decoded
    public function testTheHistoryValueEscapesTheUrlAsTheNamesAre(): void
    {
        $names = array(2 => 'A &amp; B');
        $this->assertSame('A &amp; B: https://sedo.com/?a=1&amp;b=2', DomainInvesting::listingsHistoryValue(array(2 => 'https://sedo.com/?a=1&b=2'), $names));
        $this->assertSame('A &amp; B: https://sedo.com/?a=1&amp;amp;b=2', DomainInvesting::listingsHistoryValue(array(2 => 'https://sedo.com/?a=1&amp;b=2'), $names));
        $this->assertSame('A &amp; B', DomainInvesting::listingsHistoryValue(array(2 => ''), $names));
    }

    public function testNoPriceNeedsNoCurrency(): void
    {
        $form = new Form();
        $state = array('on' => 0, 'asking' => '', 'min' => '', 'currency_id' => 0, 'listings' => array());
        $this->assertSame(array('0.00', '0.00', 0, array()), DomainInvesting::checkedState($form, $state, array(), array(1)));
    }

    public function testTheFingerprintIgnoresOrderButNotUrls(): void
    {
        $a = DomainInvesting::fingerprint(array(4 => '', 2 => 'https://sedo.com/x'));
        $this->assertSame($a, DomainInvesting::fingerprint(array(2 => 'https://sedo.com/x', 4 => '')));
        $this->assertNotSame($a, DomainInvesting::fingerprint(array(2 => 'https://sedo.com/y', 4 => '')));
        $this->assertNotSame($a, DomainInvesting::fingerprint(array(2 => 'https://sedo.com/x')));
    }

    public function testTheExportWritesNamesAndUrls(): void
    {
        $this->assertSame('Bob\'s: https://bob.example/x | Sedo', DomainInvesting::exportListings(array(
            array('id' => 1, 'name' => 'Bob&#039;s', 'url' => 'https://bob.example/x'), array('id' => 2, 'name' => 'Sedo', 'url' => ''))));
        $this->assertSame('', DomainInvesting::exportListings(array()));
    }

    public function testReadOnlyUsersSeeTheSectionAsText(): void
    {
        $currencies = array((object) array('id' => 3, 'currency' => 'EUR', 'name' => 'Euro'));
        $html = DomainInvesting::viewText(array('on' => 1, 'asking' => '1500.00', 'min' => '0.00', 'currency_id' => 3,
            'listings' => array(2 => 'https://sedo.com/x', 4 => '')), array(2 => 'Sedo', 4 => 'Bob&#039;s'), $currencies);
        $this->assertStringContainsString('<strong>For Sale:</strong> Yes', $html);
        $this->assertStringContainsString('<strong>Asking Price:</strong> 1500.00 EUR', $html);
        $this->assertStringContainsString('<strong>Minimum Offer:</strong> <span class="text-body-secondary">None</span>', $html);
        $this->assertStringContainsString('<a href="https://sedo.com/x" target="_blank" rel="noopener noreferrer"><bdi>Sedo</bdi></a>, <bdi>Bob&#039;s</bdi>', $html);
        $this->assertStringNotContainsString('<input', $html);
        $html = DomainInvesting::viewText(array('on' => 0, 'asking' => '0.00', 'min' => '0.00', 'currency_id' => 0,
            'listings' => array()), array(), $currencies);
        $this->assertStringContainsString('<strong>For Sale:</strong> No', $html);
        $this->assertStringContainsString('<strong>Asking Price:</strong> Make an offer', $html);
    }

    public function testSoldAndExpiredEndASale(): void
    {
        $this->assertTrue(DomainInvesting::isClosedStatus('0'));
        $this->assertTrue(DomainInvesting::isClosedStatus(10));
        $this->assertFalse(DomainInvesting::isClosedStatus(1));
    }

    public function testRawListTellsAListThatReadsTheForSaleSchema(): void
    {
        $for_sale = array(DomainInvesting::FOR_SALE);
        $offers = array(DomainInvesting::OFFERS);
        $this->assertSame($for_sale, DomainInvesting::sqlUsesInvesting("SELECT d.id FROM domains AS d WHERE 1=1 AND d.for_sale = '1' "));
        $this->assertSame($for_sale, DomainInvesting::sqlUsesInvesting(" AND EXISTS (SELECT 1 FROM domain_listings AS fdl WHERE fdl.domain_id = d.id)"));
        $this->assertSame($for_sale, DomainInvesting::sqlUsesInvesting('SELECT d.asking_price FROM domains AS d'));
        $this->assertSame(array(), DomainInvesting::sqlUsesInvesting('SELECT d.id, d.domain, d.expiry_date FROM domains AS d'));
        // a keyword that names one, quoted into the SQL, isn't taken for it
        $this->assertSame(array(), DomainInvesting::sqlUsesInvesting("SELECT d.id FROM domains AS d WHERE d.domain LIKE '%domain_listings%'"));
        $this->assertSame(array(), DomainInvesting::sqlUsesInvesting("SELECT d.id FROM domains AS d WHERE d.domain LIKE '%it\\'s d.for_sale%'"));
        $this->assertSame($for_sale, DomainInvesting::sqlUsesInvesting("SELECT d.id FROM domains AS d WHERE d.domain LIKE '%x%' AND d.for_sale = '1'"));
        // The offers log is its own part, named only as a table (the Offers filter's subquery), never as a custom field's
        // quoted column that happens to share its name
        $this->assertSame($offers, DomainInvesting::sqlUsesInvesting(" AND " . DomainOffers::FILTER_OPEN . " "));
        $this->assertSame($offers, DomainInvesting::sqlUsesInvesting("SELECT d.id FROM domains AS d JOIN `domain_offers` AS o ON o.domain_id = d.id"));
        $this->assertSame(array(), DomainInvesting::sqlUsesInvesting("SELECT d.id FROM domains AS d WHERE dfd.`domain_offers` = 'x'"));
        $this->assertSame(array(DomainInvesting::FOR_SALE, DomainInvesting::OFFERS),
            DomainInvesting::sqlUsesInvesting("SELECT d.id FROM domains AS d WHERE d.for_sale = '1' AND " . DomainOffers::FILTER_ANY));
    }

    public function testTheFeatureIsOffBeforeTheUpdateOrWhenTheDatabaseCantBeRead(): void
    {
        $this->assertFalse(DomainInvesting::isAvailable(new FakeDatabase(array('SELECT db_version' => '5.0.0'))));
        DomainInvesting::resetAvailable();
        $this->assertFalse(DomainInvesting::isAvailable(new FakeDatabase(array('SELECT db_version' => new \RuntimeException('gone')))));
        $this->assertFalse(DomainInvesting::isAvailable(new FakeDatabase(), 'no_such_part'));
    }

    public function testTheTablesAreDefinedForEveryPathThatCreatesThem(): void
    {
        $listings = DomainInvesting::tableSql('domain_listings');
        $this->assertStringContainsString('UNIQUE KEY `domain_marketplace` (`domain_id`, `marketplace_id`)', $listings);
        $this->assertStringContainsString('`listing_url` VARCHAR(2048) CHARACTER SET utf8 COLLATE utf8_bin', $listings);
        $this->assertStringContainsString('UNIQUE KEY `name` (`name`)', DomainInvesting::tableSql('marketplaces'));
        $root = dirname(__DIR__, 2);
        $this->assertStringContainsString("DomainMOD\\DomainInvesting::tableSql(", file_get_contents($root . '/install/go.php'));
        $this->expectException(\InvalidArgumentException::class);
        DomainInvesting::tableSql('nothing');
    }

    // A domain's snapshot (written when it's created or deleted) carries its listings, in the 'listings' value the
    // listings changes use, read under a share lock, so a new domain's listings and a deleted domain's are both kept
    public function testADomainSnapshotKeepsItsListings(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/ChangeHistoryOperation.php');
        $this->assertStringContainsString("DomainInvesting::listings(\$this->pdo, array_keys(\$images), 'share')", $source);
        $this->assertStringContainsString("DomainInvesting::listingsHistoryValue(\$set, \$marketplace_names)", $source);
        $this->assertStringContainsString("if (isset(\$listings[\$id])) \$values['listings'] = \$listings[\$id];", $source);
        // The edit page takes the delete snapshot before it deletes the listings
        $edit = file_get_contents(dirname(__DIR__, 2) . '/domains/edit.php');
        $this->assertLessThan(strpos($edit, 'DomainMOD\\DomainInvesting::deleteForDomains($pdo, array($did));'),
            strpos($edit, "\$history_op->deleting('domain', array(\$did));"));
    }

    // Edit Domain reads the marketplaces after the listings, both when it first draws the form and when it draws it again,
    // so every marketplace a listing names has its row (a missing one would make a Save remove that listing)
    public function testEditDomainReadsTheMarketplacesAfterTheListings(): void
    {
        $edit = file_get_contents(dirname(__DIR__, 2) . '/domains/edit.php');
        $read_listings = '$listings_now = DomainMOD\\DomainInvesting::listings($pdo, array($did))[$did] ?? array();';
        $read_marketplaces = '$marketplaces = DomainMOD\\DomainInvesting::marketplaces($pdo);';
        $this->assertSame(2, substr_count($edit, $read_listings));
        $offset = 0;
        for ($i = 0; $i < 2; $i++) {
            $listings_at = strpos($edit, $read_listings, $offset);
            $marketplaces_at = strpos($edit, $read_marketplaces, $listings_at);
            $this->assertNotFalse($marketplaces_at);
            // within the same block, before the form is drawn
            $this->assertLessThan(1500, $marketplaces_at - $listings_at);
            $offset = $listings_at + 1;
        }
    }

    // A For Sale or Listed On filter sent to the list's data endpoint after domain investing went away (a restore of an
    // older backup) asks for a reload with its own message, before the filters are normalized away
    public function testTheListEndpointAsksForAReloadWhenItsInvestingFiltersAreGone(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/domains/list-data.php');
        $check = strpos($source, "&& !DomainMOD\\DomainInvesting::isAvailable(\$pdo)) {");
        $this->assertNotFalse($check);
        $this->assertStringContainsString("\$_GET['forsale']", substr($source, $check - 200, 200));
        $this->assertStringContainsString("\$_GET['mpid']", substr($source, $check - 200, 200));
        $this->assertStringContainsString("DomainMOD\\DomainInvesting::filtersGoneMessage(), 'reload' => true, 'reason' => 'health'", substr($source, $check, 200));
        $this->assertLessThan(strpos($source, '->useSortUser($user_id)'), $check);
        $this->assertStringContainsString('Reload the page', DomainInvesting::filtersGoneMessage());
    }

} //@formatter:on
