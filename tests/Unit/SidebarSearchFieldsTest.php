<?php
/**
 * /tests/Unit/SidebarSearchFieldsTest.php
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
namespace DomainMOD\Tests\Unit;

use PHPUnit\Framework\TestCase;

/*
 * The two fields at the top of the sidebar, read from _includes/layout/header.inc.php and css/base.css. The search is
 * a soft filled box (no outline, the app's usual field corners) with the placeholder "Search", and the menu filter
 * below it is a smaller plain field with no box and the placeholder "Filter the menu". The search sends q to the
 * Search Results page (search/index.php, see DomainMOD\AssetSearch), with a visually hidden hint saying what it
 * searches. The menu filter still drives AdminLTE's sidebar search. Each field keeps its visually hidden label, so it
 * still has an accessible name.
 */
class SidebarSearchFieldsTest extends TestCase
{
    // The sidebar's fields from the header, with each translated string as its English text and other PHP removed
    protected static function xpath()
    {
        $header = file_get_contents(dirname(__DIR__, 2) . '/_includes/layout/header.inc.php');
        $start = strpos($header, '<div class="sidebar-wrapper">');
        $end = strpos($header, '<!-- Sidebar menu -->');
        $html = substr($header, $start, $end - $start) . '</div>';
        $html = preg_replace("/<\?php echo _\('([^']*)'\); \?>/", '$1', $html);
        $html = preg_replace('/<\?php.*?\?>/s', '', $html);
        $document = new \DOMDocument();
        $document->loadHTML('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
        return new \DOMXPath($document);
    }

    protected static function one(\DOMXPath $xpath, $query)
    {
        $nodes = $xpath->query($query);
        return $nodes->length === 1 ? $nodes->item(0) : null;
    }

    protected static function classes(\DOMElement $element)
    {
        return preg_split('/\s+/', trim($element->getAttribute('class')));
    }

    // Every rule in css/base.css (those inside @media too), keyed by its selector, with comments removed
    protected static function rules()
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/css/base.css');
        $css = preg_replace('#/\*.*?\*/#s', '', $css);
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $matches, PREG_SET_ORDER);
        $rules = array();
        foreach ($matches as $match) {
            $rules[preg_replace('/\s+/', ' ', trim($match[1]))] = preg_replace('/\s+/', ' ', trim($match[2]));
        }
        return $rules;
    }

    public function testTheSearchOpensTheSearchResultsPage()
    {
        $xpath = self::xpath();
        $form = self::one($xpath, '//form[@role="search"]');
        $this->assertNotNull($form);
        $this->assertSame('/search/', $form->getAttribute('action'));
        $this->assertFalse($form->hasAttribute('method'));
        $this->assertSame('Search', $form->getAttribute('aria-label'));

        $input = self::one($xpath, '//form//input');
        $this->assertSame('sidebar-search-input-all', $input->getAttribute('id'));
        $this->assertSame('search', $input->getAttribute('type'));
        $this->assertSame('q', $input->getAttribute('name'));
        $this->assertSame('Search', $input->getAttribute('placeholder'));
        $this->assertContains('domainmod-css-search-filled', self::classes($input->parentNode));

        // A visually hidden hint says what it searches
        $hint = self::one($xpath, '//form//*[@id="' . $input->getAttribute('aria-describedby') . '"]');
        $this->assertNotNull($hint);
        $this->assertSame('Searches domains, subdomains, hosting, and SSL certificates.', trim($hint->textContent));
        $this->assertContains('visually-hidden', self::classes($hint));

        $button = self::one($xpath, '//form//button');
        $this->assertSame('submit', $button->getAttribute('type'));
        $this->assertSame('Search', $button->getAttribute('aria-label'));
        $this->assertSame('true', self::one($xpath, '//form//button/i[contains(@class, "bi-search")]')->getAttribute('aria-hidden'));
    }

    public function testTheMenuFilterStillFiltersTheMenu()
    {
        $xpath = self::xpath();
        $filter = self::one($xpath, '//div[@role="search"]');
        $this->assertNotNull($filter);
        $this->assertSame('Filter the Menu', $filter->getAttribute('aria-label'));

        $input = self::one($xpath, '//div[@role="search"]//input');
        $this->assertSame('sidebar-search-input', $input->getAttribute('id'));
        $this->assertFalse($input->hasAttribute('name'));
        $this->assertSame('sidebar-search', $input->getAttribute('data-lte-toggle'));
        $this->assertSame('#navigation', $input->getAttribute('data-lte-target'));
        $this->assertSame('Filter the menu', $input->getAttribute('placeholder'));
        $this->assertContains('domainmod-css-search-quiet', self::classes($input->parentNode));
        $this->assertSame('true', self::one($xpath, '//div[@role="search"]//span[i[contains(@class, "bi-funnel")]]')->getAttribute('aria-hidden'));
        $this->assertNotNull(self::one($xpath, '//div[@role="search"]/p[@data-lte-search-empty][@role="status"]'));
    }

    // Each field keeps a label that's hidden from view only, so screen readers still hear its name
    public function testEachFieldHasAVisuallyHiddenLabel()
    {
        $xpath = self::xpath();
        foreach (array('sidebar-search-input-all' => 'Search', 'sidebar-search-input' => 'Filter the Menu') as $id => $name) {
            $label = self::one($xpath, '//label[@for="' . $id . '"]');
            $this->assertNotNull($label, $id);
            $this->assertSame($name, trim($label->textContent));
            $this->assertContains('visually-hidden', self::classes($label));
        }
    }

    // The search comes first, so the keyboard reaches it, its button, and then the menu filter, in that order
    public function testTheFocusOrderIsUnchanged()
    {
        $xpath = self::xpath();
        $ids = array();
        foreach ($xpath->query('//input | //button') as $element) {
            $ids[] = $element->tagName . '#' . $element->getAttribute('id');
        }
        $this->assertSame(array('input#sidebar-search-input-all', 'button#', 'input#sidebar-search-input'), $ids);
        $this->assertSame(0, $xpath->query('//*[@tabindex]')->length);
    }

    // The box shows only the Search Results page's term, escaped, never a list's own Keyword Search ($search_for)
    public function testTheBoxShowsOnlyTheSearchTerm()
    {
        $header = file_get_contents(dirname(__DIR__, 2) . '/_includes/layout/header.inc.php');
        $this->assertStringNotContainsString('$search_for', $header);
        $this->assertStringContainsString("\$sidebar_search_term = \$sidebar_search_term ?? '';", $header);
        $this->assertStringContainsString("<?php if (\$sidebar_search_term !== '') echo ' value=\"' . htmlspecialchars(\$sidebar_search_term, ENT_QUOTES, 'UTF-8') . '\"'; ?>", $header);
    }

    // The placeholders are translated
    public function testThePlaceholdersAreTranslated()
    {
        $header = file_get_contents(dirname(__DIR__, 2) . '/_includes/layout/header.inc.php');
        $this->assertStringContainsString('placeholder="<?php echo _(\'Search\'); ?>"', $header);
        $this->assertStringContainsString('placeholder="<?php echo _(\'Filter the menu\'); ?>"', $header);
    }

    public function testTheSearchIsASoftFilledBox()
    {
        $rules = self::rules();
        $field = $rules['.sidebar-search .domainmod-css-search-filled .form-control'];
        $this->assertStringContainsString('border-color: transparent', $field);
        $this->assertStringContainsString('border-radius: var(--bs-border-radius)', $field);
        $this->assertMatchesRegularExpression('/background-color: rgba\(var\(--bs-emphasis-color-rgb\), \.\d+\)/', $field);
        $this->assertStringContainsString('border-color: transparent', $rules['[data-bs-theme="dark"] .sidebar-search .domainmod-css-search-filled .form-control']);
        $this->assertStringContainsString('background-color: #3b4252', $rules['[data-bs-theme="dark"] .sidebar-search .domainmod-css-search-filled .form-control']);
        // Focus brings back a border, in both modes
        $this->assertStringContainsString('border-color: var(--lte-search-field-focus-border-color)', $rules['.sidebar-search .domainmod-css-search-filled .form-control:focus']);
        $this->assertStringContainsString('border-color: #88c0d0', $rules['[data-bs-theme="dark"] .sidebar-search .domainmod-css-search-filled .form-control:focus']);
    }

    public function testTheMenuFilterIsASmallerPlainField()
    {
        $rules = self::rules();
        $field = $rules['.sidebar-search .domainmod-css-search-quiet .form-control'];
        $this->assertStringContainsString('background-color: transparent', $field);
        $this->assertStringContainsString('border-color: transparent', $field);
        $this->assertStringContainsString('font-size: .8125rem', $field);
        $this->assertStringContainsString('background-color: transparent', $rules['[data-bs-theme="dark"] .sidebar-search .domainmod-css-search-quiet .form-control']);
        $this->assertStringContainsString('border-color: #88c0d0', $rules['[data-bs-theme="dark"] .sidebar-search .domainmod-css-search-quiet .form-control:focus']);
    }

    // The fields line up with the menu below them: the full width of a menu item's highlight, and both icons at the
    // same inset, centred in the menu icons' column. They sit close together and close to the menu (its mt-2).
    public function testTheFieldsLineUpWithTheMenu()
    {
        $rules = self::rules();
        // The selector has two rules, so this one is read from the file itself
        $this->assertStringContainsString(".sidebar-wrapper .sidebar-search {\n    padding-inline: 0;\n}", file_get_contents(dirname(__DIR__, 2) . '/css/base.css'));
        $this->assertStringContainsString('inset-inline-start: .625rem', $rules['.sidebar-wrapper .sidebar-search .domainmod-css-search-icon, .sidebar-wrapper .sidebar-search .domainmod-css-search-submit']);
        $this->assertStringContainsString('padding-top: 0', $rules['.sidebar-wrapper .sidebar-search + .sidebar-search']);
        $menu = file_get_contents(dirname(__DIR__, 2) . '/_includes/layout/menu-main.inc.php');
        $this->assertStringContainsString('<nav class="mt-2" aria-label="<?php echo _(\'Main Menu\'); ?>">', $menu);
    }

    // Right-to-left layouts: the fields' rules use logical properties only
    public function testTheFieldsUseLogicalProperties()
    {
        $found = 0;
        foreach (self::rules() as $selector => $body) {
            if (strpos($selector, 'domainmod-css-search') === false) continue;
            $found++;
            $this->assertDoesNotMatchRegularExpression('/(^|[;\s])(left|right|(padding|margin|border)-(left|right)[a-z-]*)\s*:/', $body, $selector);
        }
        $this->assertGreaterThan(10, $found);
    }

} //@formatter:on
