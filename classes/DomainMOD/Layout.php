<?php
/**
 * /classes/DomainMOD/Layout.php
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

class Layout
{
    // How many expandable boxes this page has drawn, for their unique ids (see expandableBoxTop())
    private static $expandable_box_count = 0;

    // The page's actions, drawn in the page header beside the title (see addPageAction() and renderPageActions()).
    // They're static, so it doesn't matter which Layout object a page or an include declares them on.
    private static $page_actions = array();
    private static $page_add_action = null;
    private static $page_add_menu = array();

    // How many actions this page's cards have drawn (see renderCardActions()), so every confirmation's id is unique
    private static $card_action_count = 0;

    // Where the header leaves room for the page's actions. The footer swaps it for renderPageActions(), so a page can
    // declare its actions after the header is drawn, once it knows whether they apply (such as Export only with rows).
    const PAGE_ACTIONS_MARKER = '<!--domainmod-page-actions-->';


    public function pageTitle($page_title)
    {
        return SOFTWARE_TITLE . ' :: ' . $page_title;
    }

    public function showButton($button_type, $button_text)
    {
        // The gap after the button is a margin (css/base.css) rather than a trailing space, which a link wrapped around
        // the button would underline on hover
        ob_start(); ?><button type="<?php echo $button_type; ?>" class="btn btn-primary btn-danger domainmod-css-button"><?php echo $button_text; ?></button><?php
        return ob_get_clean();
    }

    /*
     * A page action, drawn in the page header as an outline button with an icon ($icon is a Bootstrap Icons class,
     * such as 'bi-download'). $label is plain translated text and $url a plain URL (not HTML-escaped), both escaped
     * when drawn. $options can set a 'target' (such as '_blank'), a 'rel', and an 'id'.
     *
     * Following a link never runs an action, so an action that changes something is posted instead, with the
     * session's security token (see DomainMOD\Csrf), and $options says how:
     *   'confirm'      the action is a button that opens a confirmation (see modal()), whose Yes button posts to $url.
     *                  It's the question as plain translated text, or an array with the question as 'message' and,
     *                  optionally, the confirmation's 'title' and its Yes 'button' (both the action's label when left
     *                  out), all escaped when drawn. For an action that changes data at once, such as Clear Debug Log.
     *   'post'         true for an action posted by the button itself, with no confirmation (such as Hide Inactive).
     *   'fields'       for either, the values posted with it (name => value), such as array('a' => 'da').
     *   'read_only_ok' true for a posted action read-only users can use too, since it only changes a display choice
     *                  (the inactive assets toggle).
     * A posted action stays on the page, so 'target' and 'rel' don't apply to it. Read-only users can't change data,
     * so a posted action isn't added for them unless it's marked 'read_only_ok' (the action's page turns them away
     * too).
     */
    public function addPageAction($label, $url, $icon, $options = array())
    {
        if ((isset($options['confirm']) || !empty($options['post'])) && empty($options['read_only_ok']) && $this->isReadOnly()) return;
        self::$page_actions[] = array('label' => $label, 'url' => $url, 'icon' => $icon, 'options' => $options);
    }

    /*
     * The page's main add action, the one red button in the page header. A second call replaces the first. Read-only
     * users can't add anything, so it does nothing for them (the add pages turn them away too), unless $read_only_ok
     * is true, for a page where they add only their own things (Settings -> Notifications).
     */
    public function setPageAddAction($label, $url, $icon = 'bi-plus-lg', $read_only_ok = false)
    {
        if ($this->isReadOnly() && !$read_only_ok) return;
        self::$page_add_action = array('label' => $label, 'url' => $url, 'icon' => $icon, 'options' => array());
    }

    /*
     * Another way to add, shown in the Add button's dropdown. Without a main add action it's drawn as an outline
     * button instead. Like setPageAddAction(), it does nothing for read-only users.
     */
    public function addPageAddMenuItem($label, $url, $icon)
    {
        if ($this->isReadOnly()) return;
        self::$page_add_menu[] = array('label' => $label, 'url' => $url, 'icon' => $icon, 'options' => array());
    }

    // Whether the signed-in user is read-only, and so can't add or change anything
    private function isReadOnly()
    {
        return ($_SESSION['s_read_only'] ?? '') == '1';
    }

    // One action as a link styled as a button (or as a dropdown item), with its label and URL escaped once
    private function pageActionLink($action, $class)
    {
        $escape = function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };
        $attributes = ' class="' . $class . '" href="' . $escape($action['url']) . '"';
        foreach (array('target', 'rel', 'id') as $name) {
            if (!empty($action['options'][$name])) $attributes .= ' ' . $name . '="' . $escape($action['options'][$name]) . '"';
        }
        $icon = $action['icon'] !== '' ? '<i class="bi ' . $escape($action['icon']) . ' me-1" aria-hidden="true"></i>' : '';
        return '<a' . $attributes . '>' . $icon . $escape($action['label']) . '</a>';
    }

    /*
     * A page action with a confirmation (see addPageAction()): the outline button that opens it, and the confirmation
     * itself, returned separately so the confirmation can go after the actions' group. $number makes its id unique.
     */
    private function pageActionConfirm($action, $number, $class)
    {
        $escape = function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };
        $confirm = $action['options']['confirm'];
        if (!is_array($confirm)) $confirm = array('message' => $confirm);
        $modal_id = 'domainmod-confirm-' . (int) $number;

        $attributes = ' type="button" class="' . $class . '" data-bs-toggle="modal" data-bs-target="#' . $modal_id . '"';
        if (!empty($action['options']['id'])) $attributes .= ' id="' . $escape($action['options']['id']) . '"';
        $icon = $action['icon'] !== '' ? '<i class="bi ' . $escape($action['icon']) . ' me-1" aria-hidden="true"></i>' : '';
        $button = '<button' . $attributes . '>' . $icon . $escape($action['label']) . '</button>';

        $title = isset($confirm['title']) && $confirm['title'] !== '' ? $confirm['title'] : $action['label'];
        $yes = isset($confirm['button']) && $confirm['button'] !== '' ? $confirm['button'] : $action['label'];
        // Without a question the title is shown instead, so the confirmation never falls back to asking about a delete
        $message = isset($confirm['message']) && $confirm['message'] !== '' ? $confirm['message'] : $title;
        $modal = $this->modal($escape($title), '', $action['url'], Format::toUpper(_('Cancel')),
            $escape(Format::toUpper($yes)), $escape($message), $modal_id, $action['options']['fields'] ?? array());

        return array($button, $modal);
    }

    /*
     * The page's actions for the page header: the outline buttons first, then the red Add button last, as a split
     * button with a dropdown when there are other ways to add. Empty when the page has none.
     */
    public function renderPageActions()
    {
        return $this->renderActions(_('Page actions'), 'domainmod-page-actions ', self::$card_action_count);
    }

    /*
     * The actions added so far (with addPageAction(), setPageAddAction(), and addPageAddMenuItem()), drawn for one card
     * of a page with several parts, such as the Import Queue's Domain Queue and SSL Queue, so each part's actions sit in
     * its own card header and it's clear which part they act on. They're drawn as renderPageActions() draws them, then
     * emptied, so the next card's (and the page header's) start afresh. $label names the group, plain translated text.
     */
    public function renderCardActions($label)
    {
        $html = $this->renderActions($label, '', self::$card_action_count);
        self::$card_action_count += count(self::$page_actions);
        self::$page_actions = array();
        self::$page_add_action = null;
        self::$page_add_menu = array();
        return $html;
    }

    // The actions as a named group (see renderPageActions()). $first is added to each confirmation's number.
    private function renderActions($label, $class, $first)
    {
        $outline = 'btn btn-outline-secondary btn-sm';
        $items = array();
        $confirmations = '';
        foreach (self::$page_actions as $index => $action) {
            if (!empty($action['options']['post']) && empty($action['options']['confirm'])) {
                $items[] = $this->postButton($action['url'], $action['label'], 'secondary', $action['icon'],
                    $action['options']['fields'] ?? array(), array('id' => $action['options']['id'] ?? '', 'class' => $outline));
            } elseif (empty($action['options']['confirm'])) {
                $items[] = $this->pageActionLink($action, $outline);
            } else {
                list($items[], $modal) = $this->pageActionConfirm($action, $first + $index + 1, $outline);
                $confirmations .= $modal;
            }
        }
        if (self::$page_add_action === null) {
            foreach (self::$page_add_menu as $action) {
                $items[] = $this->pageActionLink($action, $outline);
            }
        } elseif (!self::$page_add_menu) {
            $items[] = $this->pageActionLink(self::$page_add_action, 'btn btn-danger btn-sm');
        } else {
            $menu = '';
            foreach (self::$page_add_menu as $action) {
                $menu .= '<li>' . $this->pageActionLink($action, 'dropdown-item') . '</li>';
            }
            $items[] = '<div class="btn-group">' . $this->pageActionLink(self::$page_add_action, 'btn btn-danger btn-sm')
                . '<button type="button" class="btn btn-danger btn-sm dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false">'
                . '<span class="visually-hidden">' . htmlspecialchars(_('More ways to add'), ENT_QUOTES, 'UTF-8') . '</span></button>'
                . '<ul class="dropdown-menu dropdown-menu-end">' . $menu . '</ul></div>';
        }
        if (!$items) return '';
        return '<div class="' . $class . 'd-flex flex-wrap align-items-center gap-2" role="group" aria-label="'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '">' . implode('', $items) . '</div>' . $confirmations;
    }

    /*
     * A link styled as a button, for a button in a page's body that goes somewhere (such as Go Back), rather than a
     * button inside a link. $variant is 'secondary' (an outline button, the usual) or 'primary' (the one solid red
     * button, for a page's main way forward). $label is plain translated text and $url a plain URL (not HTML-escaped),
     * both escaped here. $icon is an optional Bootstrap Icons class (such as 'bi-arrow-left'). $options can set a
     * 'target' (such as '_blank'), a 'rel', and an 'id'. Form buttons that submit stay showButton().
     */
    public function linkButton($url, $label, $variant = 'secondary', $icon = '', $options = array())
    {
        $class = $variant === 'primary' ? 'btn btn-danger' : 'btn btn-outline-secondary';
        return $this->pageActionLink(array('label' => $label, 'url' => $url, 'icon' => $icon, 'options' => $options),
            $class . ' domainmod-css-button');
    }

    /*
     * A button that posts an action, for an action in a page's body that changes something (such as Upgrade
     * Database), since following a link never runs one: a small form posting to $url with the session's security token
     * (see DomainMOD\Csrf) and $fields (name => value, each a fixed name in the code) as hidden fields, and a submit
     * button that looks like linkButton()'s. $variant, $label, and $icon are as in linkButton(), and everything is
     * escaped here. $options can set an 'id' for the button, and a 'class' to draw it another way (such as a menu
     * link's, see the sidebar's Maintenance entries).
     */
    public function postButton($url, $label, $variant = 'secondary', $icon = '', $fields = array(), $options = array())
    {
        $escape = function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };
        $class = !empty($options['class']) ? $options['class']
            : ($variant === 'primary' ? 'btn btn-danger' : 'btn btn-outline-secondary') . ' domainmod-css-button';
        $attributes = ' type="submit" class="' . $escape($class) . '"';
        if (!empty($options['id'])) $attributes .= ' id="' . $escape($options['id']) . '"';
        $icon = $icon !== '' ? '<i class="bi ' . $escape($icon) . ' me-1" aria-hidden="true"></i>' : '';
        return '<form method="post" action="' . $escape($url) . '" class="d-inline">' . $this->postFields($fields)
            . '<button' . $attributes . '>' . $icon . $escape($label) . '</button></form>';
    }

    // The security token's hidden field, then a hidden field for each of $fields (name => value), for a posted action
    private function postFields($fields)
    {
        $form = new Form();
        $html = $form->showCsrfField();
        foreach ($fields as $name => $value) {
            $html .= $form->showInputHidden($name, (string) $value);
        }
        return $html;
    }

    /*
     * Read-only facts (such as a fee's details, or a report's date range) as a list of labels and their values, with
     * each label beside its value on wider screens and above it on phones, or always above it when $stacked is true
     * (in a narrow place, such as a table cell). Each of $pairs is an array with:
     *   'label'      the label, plain translated text
     *   'value'      the value, plain text
     *   'ltr'        true for a left-to-right value (a domain, date, IP address, or amount), isolated with ltr() so it
     *                keeps its order on right-to-left pages
     *   'url'        an optional link after the value, a plain URL (not HTML-escaped)
     *   'link_label' the link's text, plain translated text
     * Everything is escaped here, so no value is ever drawn as HTML. A pair with no value and no link is left out, and
     * a list with nothing in it is empty.
     */
    public function factList($pairs, $stacked = false)
    {
        $escape = function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };
        $items = '';
        foreach ($pairs as $pair) {
            $value = (string) ($pair['value'] ?? '');
            $url = (string) ($pair['url'] ?? '');
            $link_label = (string) ($pair['link_label'] ?? '');
            $has_link = $url !== '' && $link_label !== '';
            if ($value === '' && !$has_link) continue;

            $parts = array();
            if ($value !== '') $parts[] = !empty($pair['ltr']) ? $this->ltr($value) : $escape($value);
            if ($has_link) $parts[] = '<a href="' . $escape($url) . '">' . $escape($link_label) . '</a>';
            $items .= '<dt>' . $escape($pair['label'] ?? '') . '</dt><dd>' . implode(' ', $parts) . '</dd>';
        }
        if ($items === '') return '';
        return '<dl class="domainmod-facts' . ($stacked ? ' domainmod-facts-stacked' : '') . '">' . $items . '</dl>';
    }

    public function highlightText($colour, $text_to_display)
    {
        if ($colour == 'red') {
            $class = 'domainmod-css-text-highlight-red';
        } elseif ($colour == 'green') {
            $class = 'domainmod-css-text-highlight-green';
        }
        ob_start(); ?><strong><span class="<?php echo $class; ?>"><?php echo $text_to_display; ?></span></strong><?php
        return ob_get_clean();
    }

    /*
     * A list's status code (such as the translated letter for a pending transfer) as a small coloured badge. Hovering
     * or focusing it shows what it means (Bootstrap's tooltip, started in the footer), and screen readers read the
     * description instead of the code. The description is in attributes, not text, so the lists still sort and
     * search the cell as before (the code and the name).
     */
    public function statusBadge($code, $description, $colour, $icon = '')
    {
        $description = htmlspecialchars($description, ENT_QUOTES, 'UTF-8');
        if ($icon != '') {
            // The Domains and SSL lists show a status as just an icon in the colour's deeper (emphasis) shade, which
            // keeps it readable in both colour modes ('muted' is the plain grey used for privacy). The code stays as hidden text, so the lists still sort and search
            // on it.
            $icon_class = $colour == 'muted' ? 'text-body-secondary' : 'text-' . $colour . '-emphasis';
            ob_start(); ?><span class="domainmod-status-icon <?php echo $icon_class; ?>" role="img" aria-label="<?php echo $description; ?>" data-bs-toggle="tooltip" data-bs-title="<?php echo $description; ?>" tabindex="0"><i class="bi <?php echo $icon; ?>" aria-hidden="true"></i><span class="visually-hidden"><?php echo $code; ?></span></span><?php
            return ob_get_clean();
        }
        ob_start(); ?><span class="badge text-bg-<?php echo $colour; ?>" role="img" aria-label="<?php echo $description; ?>" data-bs-toggle="tooltip" data-bs-title="<?php echo $description; ?>" tabindex="0"><?php echo $code; ?></span><?php
        return ob_get_clean();
    }

    /*
     * A list's legend for its status icons (statusBadge() with an icon), shown under the table: each icon in its
     * colour, followed by what it means, so the icons don't have to be hovered one at a time to learn them. $badges are
     * the list's own (code, description, colour, and icon), and the icons are decoration here, since the text says it.
     */
    public function statusLegend(array $badges)
    {
        ob_start(); ?>
<div class="small text-body-secondary mt-2 domainmod-status-legend">
    <span class="fw-semibold" id="domainmod-status-legend-heading"><?php echo _('Icons:'); ?></span>
    <ul class="list-inline d-inline mb-0" aria-labelledby="domainmod-status-legend-heading"><?php
        foreach ($badges as $badge) {
            $icon_class = $badge[2] == 'muted' ? 'text-body-secondary' : 'text-' . $badge[2] . '-emphasis'; ?>
        <li class="list-inline-item text-nowrap"><i class="bi <?php echo $badge[3]; ?> <?php echo $icon_class; ?>" aria-hidden="true"></i> <?php echo htmlspecialchars($badge[1], ENT_QUOTES, 'UTF-8'); ?></li><?php
        } ?>
    </ul>
</div><?php
        return ob_get_clean();
    }

    /*
     * A page's introduction (a few sentences explaining the page) in an AdminLTE callout box, kept to the forms' width
     * like every other page introduction (domainmod-intro)
     */
    public function calloutTop()
    {
        ob_start(); ?>
<div class="callout callout-info domainmod-intro"><?php
        return ob_get_clean();
    }

    public function calloutBottom()
    {
        ob_start(); ?>
</div><?php
        return ob_get_clean();
    }

    /*
     * A button for a task that runs in place with htmx: a small form that posts to $url with the session's security
     * token (see DomainMOD\Csrf) and $fields (name => value, each a fixed name in the code), since following a link
     * never runs a task. The result replaces $target (with $swap, such as innerHTML or outerHTML), and the spinner with
     * $spinner_id (see htmxSpinner()) shows while it runs. A click while it's running is dropped, not queued. Without
     * JavaScript the form posts to $url as a plain POST, and the handler sends the browser back to its page. As in
     * linkButton(), $label is plain translated text and $icon an optional Bootstrap Icons class, and they, $url,
     * $target, $swap, and $spinner_id are escaped here. The button looks like an inline link (as the Dashboard's Hide
     * this checklist does) unless $attributes gives it a class. $attributes adds any extra attributes to the button,
     * already escaped, starting with a space (such as Run Now's small outline button class and data-domainmod-refocus,
     * so focus comes back to the new button after its card is replaced).
     */
    public function htmxTaskButton($url, $label, $target, $swap, $spinner_id, $attributes = '', $fields = array(), $icon = '')
    {
        $escape = function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };
        if (strpos($attributes, ' class=') === false) $attributes = ' class="btn btn-link p-0 align-baseline"' . $attributes;
        $icon = $icon !== '' ? '<i class="bi ' . $escape($icon) . ' me-1" aria-hidden="true"></i>' : '';
        ob_start(); ?><form method="post" action="<?php echo $escape($url); ?>" class="d-inline" hx-post="<?php echo $escape($url); ?>" hx-target="<?php echo $escape($target); ?>" hx-swap="<?php echo $escape($swap); ?>" hx-sync="this:drop" hx-indicator="#<?php echo $escape($spinner_id); ?>"><?php echo $this->postFields($fields); ?><button type="submit"<?php echo $attributes; ?>><?php echo $icon . $escape($label); ?></button></form><?php
        return ob_get_clean();
    }

    /*
     * The spinner for an htmxTaskButton(), hidden until its task runs, with a little space before it. It's separate from
     * the link so it can go where it reads best, such as after the brackets around Run Now.
     */
    public function htmxSpinner($spinner_id)
    {
        ob_start(); ?><span id="<?php echo $spinner_id; ?>" class="spinner-border spinner-border-sm htmx-indicator ms-2" role="status"><span class="visually-hidden"><?php echo _('Working'); ?></span></span><?php
        return ob_get_clean();
    }

    /*
     * A list's plain pager for when JavaScript is off (the Domains and SSL Certificates lists, see domains/index.php):
     * Previous, the page numbers around the current one with the first and last, and Next, as start and length links.
     * $base_url already carries the list's whole state as a query string (it never relies on the session), and $label
     * names the pages for screen readers. The list's script removes it when DataTables takes over the paging.
     */
    public function listPager($total, $start, $length, $base_url, $label)
    {
        $total = (int) $total;
        $length = max(1, (int) $length);
        $pages = (int) ceil($total / $length);
        if ($pages <= 1) return '';

        $current = (int) floor(max(0, (int) $start) / $length) + 1;
        $link = function ($page) use ($base_url, $length) {
            $separator = strpos($base_url, '?') === false ? '?' : '&';
            return htmlspecialchars($base_url . $separator . http_build_query(array('start' => ($page - 1) * $length,
                'length' => $length), '', '&'), ENT_QUOTES, 'UTF-8');
        };
        $item = function ($page, $text, $is_current = false) use ($link) {
            if ($is_current) {
                return '<li class="page-item active"><a class="page-link" href="' . $link($page) . '" aria-current="page">' . $text . '</a></li>';
            }
            return '<li class="page-item"><a class="page-link" href="' . $link($page) . '">' . $text . '</a></li>';
        };
        $gap = '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';

        $html = '<nav class="domainmod-list-pager" aria-label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '"><ul class="pagination pagination-sm flex-wrap">';
        if ($current > 1) $html .= $item($current - 1, htmlspecialchars(_('Previous'), ENT_QUOTES, 'UTF-8'));

        $from = max(1, $current - 2);
        $to = min($pages, $current + 2);
        if ($from > 1) $html .= $item(1, number_format(1)) . ($from > 2 ? $gap : '');
        for ($page = $from; $page <= $to; $page++) {
            $html .= $item($page, number_format($page), $page === $current);
        }
        if ($to < $pages) $html .= ($to < $pages - 1 ? $gap : '') . $item($pages, number_format($pages));

        if ($current < $pages) $html .= $item($current + 1, htmlspecialchars(_('Next'), ENT_QUOTES, 'UTF-8'));

        return $html . '</ul></nav>';
    }

    /*
     * A card that groups some of an edit form's fields (the edit domain and SSL certificate pages): a section, named by
     * its heading when it has a title, with the fields in two columns on wider screens and one on phones. $body is the
     * fields' markup, already built, so a card whose fields aren't drawn (a menu whose lookup table is empty) is left
     * out entirely rather than shown empty. $title is already translated and is escaped here. A $title of '' leaves out
     * the header and its heading, for a card whose title would only repeat the page's (the calendar feed page), so that
     * card has no domainmod-section-<id> heading to link to. $id names the section's heading. $heading_level is 2 by
     * default, a section under the page's h1, and the title looks the same at any level.
     */
    public function formSection($title, $id, $body, $heading_level = 2)
    {
        if (trim($body) === '') return '';
        $heading_level = max(2, min(6, (int) $heading_level));
        $heading_id = 'domainmod-section-' . preg_replace('/[^a-z0-9-]/', '-', strtolower($id));

        ob_start(); ?>

        <?php if ($title === '') { // A card with no title, such as one that would only repeat the page's own ?>
        <section class="card domainmod-form-section">
        <?php } else { ?>
        <section class="card domainmod-form-section" aria-labelledby="<?php echo $heading_id; ?>">
            <div class="card-header">
                <h<?php echo $heading_level; ?> class="card-title h5 mb-0" id="<?php echo $heading_id; ?>"><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></h<?php echo $heading_level; ?>>
            </div>
        <?php } ?>
            <div class="card-body domainmod-form-section-grid"><?php echo $body; ?>
            </div>
        </section><?php

        return ob_get_clean();
    }

    /*
     * A page's delete action in its own "Danger Zone" section at the bottom of the page: a heading, then a box with a
     * soft red tint and a thin red border, with what the delete does on the left and a DELETE button on the right
     * (under the text on phones), which opens a confirmation (see modal()). Its Yes button posts del=1 and $fields (any
     * value the delete needs, name => value) to $url with the session's security token, so following a link never
     * deletes anything. $url is the edit page's own plain address with the item's id (such as 'edit.php?did=7'),
     * escaped when drawn. The page reads the delete with Form::postedAction('del'). $action and $description are
     * already translated, and $description is already escaped for the page. $heading_level is 2 by default, a section
     * of its own under the page's h1, or 3 where it sits inside an h2 section, and the heading looks the same at either
     * level. The section stops at the same width as the forms (.domainmod-form). Read-only users can't delete
     * anything, so it's left out for them (the page turns them away too).
     */
    public function dangerZone($item_type, $item_name, $url, $action, $description, $heading_level = 2, $fields = array(), $read_only_ok = false)
    {
        // Read-only users can't delete anything, apart from their own things on a page that lets them ($read_only_ok,
        // such as their own notification channels)
        if ($this->isReadOnly() && !$read_only_ok) return;

        ob_start(); ?>

        <?php $heading_level = $heading_level === 2 ? 2 : 3; ?>
        <div class="domainmod-danger-zone">
            <h<?php echo $heading_level; ?> class="h3 mt-5"><?php echo _('Danger Zone'); ?></h<?php echo $heading_level; ?>>
            <?php // A soft red tint with a thin red border (Greg's choice, 2026-11-14), in both colour modes ?>
            <div class="bg-danger-subtle border border-danger-subtle rounded-3 p-3">
                <div class="d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3">
                    <div>
                        <strong class="d-block"><?php echo $action; ?></strong>
                        <span class="text-body-secondary"><?php echo $description; ?></span>
                    </div>
                    <div class="flex-shrink-0"><?php echo $this->modalButton(Format::toUpper(_('Delete'))); ?></div>
                </div>
            </div>
        </div><?php

        echo ob_get_clean();
        echo $this->modal(sprintf(_('Delete %s'), $item_type), $item_name, $url, Format::toUpper(_('Cancel')),
            Format::toUpper(_('Yes, Delete')), '', 'myModal', array('del' => '1') + $fields);
    }

    /*
     * A list's empty state: a large icon, a title, one line of text, and the main action as a button, with an optional
     * secondary link (another way in, or help). It's used when nothing exists yet, when filters or a search hide
     * everything, and the like. $title and $text are already translated, and are trusted HTML, so callers escape
     * anything that isn't theirs ($text may hold a link to the User Guide). The URLs and labels are escaped here, and a
     * URL starting with "/" is taken from the application root (WEB_ROOT). Read-only users can't add or change anything,
     * so an action marked as changing data ($action_changes_data, $secondary_changes_data) is left out for them, while
     * navigation and help links always show. $heading_level is the title's heading (2 under the page's h1, or 3 or 4
     * where the empty state follows an h2 or h3), and the title looks the same at any level. The icon is decorative.
     * Callers leave out an action or link the page already shows above the empty state, so nothing appears twice.
     */
    public function emptyState($icon, $title, $text, $action_url = '', $action_label = '', $secondary_url = '',
                               $secondary_label = '', $heading_level = 2, $action_changes_data = true,
                               $secondary_changes_data = false)
    {
        $read_only = $this->isReadOnly();
        $heading_level = max(2, min(6, (int) $heading_level));
        $url = function ($address) {
            if (strpos($address, '/') === 0) $address = WEB_ROOT . $address;
            return htmlspecialchars($address, ENT_QUOTES, 'UTF-8');
        };
        $show_action = $action_url !== '' && $action_label !== '' && !($read_only && $action_changes_data);
        $show_secondary = $secondary_url !== '' && $secondary_label !== '' && !($read_only && $secondary_changes_data);

        ob_start(); ?>

        <div class="domainmod-empty-state">
            <i class="bi <?php echo htmlspecialchars($icon, ENT_QUOTES, 'UTF-8'); ?> fs-2 text-body-secondary" aria-hidden="true"></i>
            <h<?php echo $heading_level; ?> class="h5 mt-2"><?php echo $title; ?></h<?php echo $heading_level; ?>>
            <p class="domainmod-empty-state-text text-body-secondary"><?php echo $text; ?></p><?php
            if ($show_action || $show_secondary) { ?>
            <div class="d-flex flex-wrap align-items-center gap-3"><?php
                if ($show_action) { ?>
                <a class="btn btn-danger" href="<?php echo $url($action_url); ?>"><?php echo htmlspecialchars($action_label, ENT_QUOTES, 'UTF-8'); ?></a><?php
                }
                if ($show_secondary) { ?>
                <a href="<?php echo $url($secondary_url); ?>"><?php echo htmlspecialchars($secondary_label, ENT_QUOTES, 'UTF-8'); ?></a><?php
                } ?>
            </div><?php
            } ?>
        </div><?php

        return ob_get_clean();
    }

    /*
     * A multi-step flow's progress (the installer, the Domain Queue's API add, and the Bulk Updater's custom field
     * update): a numbered row of steps, with the steps already done ticked, the current one highlighted, and the ones
     * still to come plain. $steps are the translated step names in order, $current is the current step's number
     * (1-based), and $label is the translated name of the flow for screen readers. The steps aren't links, since moving
     * between them out of order would skip their checks, and screen readers hear each step's position and state.
     */
    // $urls optionally gives each step's address, in the same order as $steps: the steps already done then link back to
    // their page, so a multi-step flow that keeps its answers (such as the installer) can go back to any earlier step.
    // $reached is the furthest step reached so far. After going back, the steps already done after the current one stay
    // ticked and linked, and the furthest step stays numbered and linked, so people can go forward again without redoing
    // them.
    public function stepIndicator($steps, $current, $label, $urls = array(), $reached = 0)
    {
        $steps = array_values($steps);
        $urls = array_values($urls);
        $total = count($steps);
        $current = (int) $current;
        $reached = max((int) $reached, $current);

        ob_start(); ?>

        <nav class="domainmod-steps" aria-label="<?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>">
            <ol><?php
            foreach ($steps as $index => $name) {
                $number = $index + 1;
                if ($number < $current || ($number > $current && $number < $reached)) {
                    $state = 'is-done';
                    $prefix = sprintf(_('Step %1$s of %2$s, done:'), $number, $total);
                } elseif ($number === $current) {
                    $state = 'is-current';
                    $prefix = sprintf(_('Step %1$s of %2$s, current:'), $number, $total);
                } elseif ($number === $reached) {
                    // The furthest step reached, after going back: not done yet, but it can be returned to
                    $state = 'is-reached';
                    $prefix = sprintf(_('Step %1$s of %2$s:'), $number, $total);
                } else {
                    $state = '';
                    $prefix = sprintf(_('Step %1$s of %2$s:'), $number, $total);
                } ?>
                <li class="domainmod-step<?php echo $state !== '' ? ' ' . $state : ''; ?>"<?php if ($state === 'is-current') echo ' aria-current="step"'; ?>><?php
                    $url = (($state === 'is-done' || $state === 'is-reached') && isset($urls[$index]) && $urls[$index] !== '') ? $urls[$index] : '';
                    // A step that links names where it goes in a tooltip, since on narrow screens only the current step shows its name
                    if ($url !== '') { ?><a class="domainmod-step-link" href="<?php echo htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); ?>" data-bs-toggle="tooltip" data-bs-title="<?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8'); ?>"><?php } ?>
                    <span class="domainmod-step-number" aria-hidden="true"><?php if ($state === 'is-done') { ?><i class="bi bi-check-lg"></i><?php } else { echo $number; } ?></span>
                    <span class="visually-hidden"><?php echo htmlspecialchars($prefix, ENT_QUOTES, 'UTF-8'); ?> </span>
                    <span class="domainmod-step-name"><?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8'); ?></span><?php
                    if ($url !== '') { ?></a><?php } ?>
                </li><?php
            } ?>
            </ol>
        </nav><?php

        return ob_get_clean();
    }

    public function modalButton($name)
    {
        ob_start(); ?>

            <button type="button" class="btn btn-danger" data-bs-toggle="modal" data-bs-target="#myModal">
              <?php echo $name; ?>
            </button><?php

        return ob_get_clean();
    }

    /*
     * A confirmation, opened by a button whose data-bs-target is its id (see modalButton()). By default it asks whether
     * to delete $item_name, with the id myModal. $message replaces that question with another (such as one for a page
     * action, see addPageAction()), and $id gives the confirmation another id, so a page can have more than one. The
     * title, item name, message, and button labels are HTML, so callers escape anything that isn't theirs. Its Yes
     * button posts to $url, a plain URL escaped here, with the session's security token and $fields (name => value,
     * each a fixed name in the code) as hidden fields, since every confirmation is for an action that changes data.
     */
    public function modal($title, $item_name, $url, $left_button, $right_button, $message = '', $id = 'myModal', $fields = array())
    {
        $id = htmlspecialchars((string) $id, ENT_QUOTES, 'UTF-8');
        ob_start(); ?>

            <div class="modal fade" id="<?php echo $id; ?>" tabindex="-1" aria-labelledby="<?php echo $id; ?>Title" aria-hidden="true">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h4 class="modal-title" id="<?php echo $id; ?>Title"><?php echo $title; ?></h4>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?php echo _('Close'); ?>"></button>
                        </div>
                        <div class="modal-body">
                            <p><?php echo $message !== '' ? $message : sprintf(_('Are you sure you want to delete %s'), '<strong>' . $item_name . '</strong>') . '?'; ?></p>
                        </div>
                        <div class="modal-footer justify-content-between">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo $left_button; ?></button>
                            <form method="post" action="<?php echo htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8'); ?>" class="d-inline"><?php echo $this->postFields($fields); ?>
                                <button type="submit" class="btn btn-danger"><?php echo $right_button; ?></button>
                            </form>
                        </div>
                    </div>
                    <!-- /.modal-content -->
                </div>
                <!-- /.modal-dialog -->
            </div>
            <!-- /.modal --><?php

        return ob_get_clean();
    }

    /*
     * A box that starts collapsed, opened and closed with the button beside its title. $heading_level sets the title's
     * heading (h2 by default, under the page's h1, or 3 for a box under an h2 section). The button is tied to the box's
     * body (aria-controls), says whether it's open (aria-expanded, kept up to date by the footer script on AdminLTE's
     * expanded and collapsed events), and is named "Show or hide" followed by the box's title, so each box's button
     * says which box it opens. A link after the title isn't part of that name.
     */
    public function expandableBoxTop($title, $url, $url_text, $heading_level = 2)
    {
        $heading_level = max(2, min(6, (int) $heading_level));
        // Ids unique on the page, for the button's name and the body it opens
        self::$expandable_box_count++;
        $box_id = 'domainmod-box-' . self::$expandable_box_count;
        ob_start(); ?>

        <div class="card card-outline card-danger collapsed-card">
            <div class="card-header">
                <h<?php echo $heading_level; ?> class="card-title">
                    <div class="card-tools">
                        <button type="button" class="btn btn-tool" data-lte-toggle="card-collapse" aria-controls="<?php echo $box_id; ?>-body" aria-expanded="false" aria-labelledby="<?php echo $box_id; ?>-action <?php echo $box_id; ?>-title" id="<?php echo $box_id; ?>-action-button">
                            <span class="visually-hidden" id="<?php echo $box_id; ?>-action"><?php echo _('Show or hide'); ?></span>
                            <i data-lte-icon="expand" class="bi bi-plus-lg" aria-hidden="true"></i>
                            <i data-lte-icon="collapse" class="bi bi-dash-lg" aria-hidden="true"></i>
                        </button>&nbsp;&nbsp;
                        <span id="<?php echo $box_id; ?>-title"><?php echo $title; ?></span><?php if ($url != '') { ?>&nbsp;&nbsp;[<a href='<?php echo $url; ?>'><?php echo $url_text; ?></a>]<?php } ?>
                    </div>
                </h<?php echo $heading_level; ?>>
                <!-- /.card-tools -->
            </div>
            <!-- /.card-header -->
            <div class="card-body" id="<?php echo $box_id; ?>-body"><?php

        return ob_get_clean();

    }

    public function expandableBoxBottom()
    {
        ob_start(); ?>

                </div>
                <!-- /.card-body -->
            </div>
            <!-- /.card --><?php

        return ob_get_clean();

    }

    // $heading_level is the title's heading: 2 by default, under the page's h1, or 3 for a box inside an h2 section
    public function contentBoxTop($title, $width, $heading_level = 2)
    {
        $heading_level = max(2, min(6, (int) $heading_level));
        ob_start(); ?>

            <div class="col-md-<?php echo $width; ?>">
                <div class="card card-outline card-danger">
                    <?php if ($title != '') { ?>
                        <div class="card-header">
                            <h<?php echo $heading_level; ?> class="card-title"><?php echo $title; ?></h<?php echo $heading_level; ?>>
                        </div>
                    <?php } ?>
                    <div class="card-body"><?php

        return ob_get_clean();

    }

    public function contentBoxBottom()
    {
        ob_start(); ?>

                    </div>
                    <!-- /.card-body -->
                </div>
                <!-- /.card -->
            </div>
            <!-- /.col --><?php

        return ob_get_clean();

    }

    /*
     * One tile on a section's landing page (Reporting, Assets, Administration, and Settings): an outline card with an
     * icon, the page's name as its one link (stretched over the whole card, so the card is clickable), a line saying
     * what's there, and an optional detail line (such as Assets' counts). $url is a path under WEB_ROOT, $icon is a
     * Bootstrap Icons class, $colour is a Bootstrap colour, and $heading is the title's heading level (3 under a
     * group's heading, 2 on a page without groups). The text is escaped here, so callers pass plain translated text.
     */
    public function landingTile($url, $title, $description, $icon, $colour = 'danger', $detail = '', $heading = 3)
    {
        $heading = (int) $heading;
        ob_start(); ?>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card card-outline card-<?php echo $colour; ?> h-100 mb-0 domainmod-landing-tile">
                <div class="card-body">
                    <div class="d-flex align-items-baseline gap-2 mb-1">
                        <i class="bi <?php echo $icon; ?> fs-4 text-<?php echo $colour; ?>" aria-hidden="true"></i>
                        <h<?php echo $heading; ?> class="h6 mb-0 domainmod-landing-title"><a href="<?php echo WEB_ROOT . $url; ?>" class="stretched-link link-underline-opacity-0 link-underline-opacity-75-hover"><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></a></h<?php echo $heading; ?>>
                    </div>
                    <div class="small text-body-secondary"><?php echo htmlspecialchars($description, ENT_QUOTES, 'UTF-8'); ?></div><?php
                    if ($detail != '') { ?>
                        <div class="small fw-semibold mt-1"><?php echo htmlspecialchars($detail, ENT_QUOTES, 'UTF-8'); ?></div><?php
                    } ?>
                </div>
            </div>
        </div><?php

        return ob_get_clean();
    }

    /*
     * The switch at the top of a report that comes in one per type (see ReportTypes): the Renewal Calendar's Show
     * buttons, as plain links to each type's page in $group, with $current selected. $query holds the page's own
     * checked values, which ReportTypes::url() carries across as each type allows. A page whose other types need other
     * values than its own button (the cost reports, whose button reopens the page with its address's values) passes
     * them in $other_query, and without it every button uses $query. It's left out when only one type is available.
     */
    public function reportTypeSwitch($group, $current, array $query, $hosting_available, $other_query = null)
    {
        $types = ReportTypes::types($group, $hosting_available);
        if (count($types) < 2) return '';
        ob_start(); ?>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <div class="btn-group" role="group" aria-label="<?php echo htmlspecialchars(_('Show'), ENT_QUOTES, 'UTF-8'); ?>"><?php
                foreach ($types as $type) {
                    $type_query = $type === $current || !is_array($other_query) ? $query : $other_query;
                    $url = WEB_ROOT . ReportTypes::url($group, $current, $type, $type_query); ?>
                    <a href="<?php echo htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm <?php echo $type === $current ? 'btn-danger active' : 'btn-outline-secondary'; ?>"<?php echo $type === $current ? ' aria-current="true"' : ''; ?>><?php echo htmlspecialchars(ReportTypes::label($type), ENT_QUOTES, 'UTF-8'); ?></a><?php
                } ?>
            </div>
        </div><?php
        return ob_get_clean();
    }

    /*
     * A row of buttons switching between pages of one kind, drawn as the reports' type switch is (reportTypeSwitch()),
     * for pages whose addresses aren't report addresses, such as the Bulk Updater's Domains and SSL Certificates.
     * $links maps each label to its path under WEB_ROOT, and $current is the label of the page shown, marked with
     * aria-current. The text is escaped here. $label names the group for screen readers ("Show" by default), so a page
     * with two switches, such as the fees reports' type and view, can tell them apart.
     */
    public function pageSwitch(array $links, $current, $label = null)
    {
        ob_start(); ?>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <div class="btn-group" role="group" aria-label="<?php echo htmlspecialchars($label ?? _('Show'), ENT_QUOTES, 'UTF-8'); ?>"><?php
                foreach ($links as $link_label => $path) { ?>
                    <a href="<?php echo htmlspecialchars(WEB_ROOT . $path, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm <?php echo $link_label === $current ? 'btn-danger active' : 'btn-outline-secondary'; ?>"<?php echo $link_label === $current ? ' aria-current="true"' : ''; ?>><?php echo htmlspecialchars($link_label, ENT_QUOTES, 'UTF-8'); ?></a><?php
                } ?>
            </div>
        </div><?php
        return ob_get_clean();
    }

    /*
     * A landing card that opens one group of reports as a short menu (Greg's choice, 2026-11-26): an icon, a title, and
     * a description, as a landing tile has, then each link on its own line, with its own icon and an arrow (which
     * points the other way in right-to-left languages, see css/base.css). Each $links entry is array(url, short label,
     * full name, icon): the line shows the short label (such as "Category", since the card's title says what it's a
     * list of), and screen readers hear it followed by the full name (such as "Category (All Costs by Category)"), so
     * the links make sense read out on their own, and voice control still finds them by what they show. $url is a path
     * under WEB_ROOT, and the text is escaped here. It sits in a row of landing tiles (landingTile()), at their width
     * and under the same section heading, so its title is a level 3 heading by default, as theirs are. An entry can add
     * a figure (Greg's choice, 2026-11-27), array('text' => ..., 'spoken' => ..., 'tone' => ...), shown before the
     * arrow in the line's small text, such as a count from ReportFigures: 'tone' is 'alert' (red, something needs
     * attention), 'none' (muted, such as "None"), or '' (the line's own colour). Screen readers hear 'spoken' after the
     * link's name instead of the text shown, so a bare number still says what it counts. On a right-to-left page, the
     * figure takes the direction of its own text (dir="auto"), so a figure not yet translated keeps its order (amounts
     * are isolated there, see Currency::format()). A left-to-right page keeps its own direction, so a currency symbol in
     * a right-to-left script can't turn the figure around.
     */
    public function landingLinks($title, $description, $links, $icon, $colour = 'success', $heading = 3)
    {
        $heading = (int) $heading;
        ob_start(); ?>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card card-outline card-<?php echo $colour; ?> h-100 mb-0">
                <div class="card-body pb-2">
                    <div class="d-flex align-items-baseline gap-2 mb-1">
                        <i class="bi <?php echo $icon; ?> fs-4 text-<?php echo $colour; ?>" aria-hidden="true"></i>
                        <h<?php echo $heading; ?> class="h6 mb-0 domainmod-landing-title"><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></h<?php echo $heading; ?>>
                    </div><?php
                    if ($description != '') { ?>
                        <div class="small text-body-secondary mb-1"><?php echo htmlspecialchars($description, ENT_QUOTES, 'UTF-8'); ?></div><?php
                    } ?>
                    <div class="list-group list-group-flush small domainmod-landing-links"><?php
                        foreach ($links as $link) {
                            // A line with a figure can wrap, so a long figure moves under the label with its arrow
                            // rather than pushing the arrow out of the card, and the icon stays with its label
                            $figure = isset($link[4]['text']); ?>
                            <a href="<?php echo WEB_ROOT . $link[0]; ?>" class="list-group-item list-group-item-action d-flex<?php if ($figure) echo ' flex-wrap'; ?> align-items-center gap-2 px-2 py-1"><?php if ($figure) { ?><span class="d-inline-flex align-items-center gap-2"><?php } ?><i class="bi <?php echo $link[3]; ?> text-<?php echo $colour; ?>" aria-hidden="true"></i><span><?php echo htmlspecialchars($link[1], ENT_QUOTES, 'UTF-8'); ?></span><?php if ($figure) { ?></span><?php } ?><span class="visually-hidden"> (<?php echo htmlspecialchars($link[2], ENT_QUOTES, 'UTF-8'); ?>)</span><?php
                            if ($figure) {
                                $tone = array('alert' => ' text-danger-emphasis fw-semibold', 'none' => ' text-body-secondary')[$link[4]['tone'] ?? ''] ?? ''; ?><span class="ms-auto d-inline-flex align-items-center gap-2"><span class="text-end<?php echo $tone; ?>"<?php if ($this->isRtl()) echo ' dir="auto"'; ?> aria-hidden="true"><?php echo htmlspecialchars($link[4]['text'], ENT_QUOTES, 'UTF-8'); ?></span><span class="visually-hidden">, <?php echo htmlspecialchars($link[4]['spoken'] ?? $link[4]['text'], ENT_QUOTES, 'UTF-8'); ?></span><i class="bi bi-chevron-right small text-body-secondary" aria-hidden="true"></i></span><?php
                            } else { ?><i class="bi bi-chevron-right ms-auto small text-body-secondary" aria-hidden="true"></i><?php
                            } ?></a><?php
                        } ?>
                    </div>
                </div>
            </div>
        </div><?php

        return ob_get_clean();
    }

    /*
     * The colour mode to show: the signed-in user's saved choice (0 Light, 1 Dark, 2 Auto), or Auto when nobody's signed
     * in (the sign-in and password reset pages, and the installer).
     */
    public function colourMode()
    {
        if (($_SESSION['s_is_logged_in'] ?? 0) != 1) return 'auto';
        $dark_mode = $_SESSION['s_dark_mode'] ?? 2;
        if ($dark_mode === 0) return 'light';
        if ($dark_mode === 1) return 'dark';
        return 'auto';
    }

    /*
     * The page's opening <html> tag, printed in one place so the theme's attributes only need setting here. The colour
     * mode is the user's choice, which js/colour-mode-init.js turns into light or dark before the page is drawn, and
     * data-lte-primary makes Bootstrap's red DomainMOD's main colour (buttons included). It ends with a line break
     * because PHP drops the one that follows the closing tag of the code that prints it.
     */
    public function htmlTag()
    {
        return '<html lang="' . $this->languageTag() . '" dir="' . ($this->isRtl() ? 'rtl' : 'ltr') . '" data-bs-theme="' . $this->colourMode() . '" data-lte-primary="danger">' . "\n";
    }

    /*
     * The page's language for browsers and screen readers, from DomainMOD's language code (en_US.UTF-8 is en-US). Before
     * sign-in it can be the server's locale, such as C.UTF-8, which isn't a language, so that's English.
     */
    public function languageTag($language_code = null)
    {
        // $language_code, when given, is used instead of the request's language (the For Sale List's Page Language)
        $language_code = $language_code ?? (defined('DEFAULT_LANGUAGE') ? (string) DEFAULT_LANGUAGE : '');
        $language = 'en';
        if (preg_match('/^([a-z]{2,3})_([A-Z]{2})/', (string) $language_code, $parts)) {
            $language = $parts[1] . '-' . $parts[2];
        }
        return $language;
    }

    // An email's opening <html> tag, with the same language and direction as the pages, so a mail client lays out an
    // Arabic, Persian, or Urdu email right to left
    public function emailHtmlTag()
    {
        return '<html lang="' . $this->languageTag() . '" dir="' . ($this->isRtl() ? 'rtl' : 'ltr') . '">';
    }

    /*
     * Whether the page's language is written right to left (Arabic, Persian, and Urdu today, plus Hebrew and Pashto so a
     * future translation in either needs no extra work). It's the one place the direction is decided: htmlTag() writes
     * it as the page's dir attribute, head-tags.inc.php and offline.php load the mirrored stylesheets from it, and the
     * CSS and scripts read the dir attribute. $language_code is another language to judge (the calendar feed's owner's,
     * or the For Sale List's Page Language), or null for the page's own.
     */
    public function isRtl($language_code = null)
    {
        $language = $language_code ?? (defined('DEFAULT_LANGUAGE') ? (string) DEFAULT_LANGUAGE : '');
        $language = (string) $language;
        return in_array(strtolower(substr($language, 0, 2)), array('ar', 'fa', 'ur', 'he', 'ps'), true);
    }

    /*
     * A left-to-right value (a domain, email address, date, IP address, or money amount) placed inside translated text,
     * isolated so a right-to-left page keeps its characters in order (example.com doesn't become com.example, and a
     * currency symbol stays on its side). $text is plain text, and is escaped here. In left-to-right languages the
     * isolation changes nothing.
     */
    public function ltr($text)
    {
        return '<bdi dir="ltr">' . htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8') . '</bdi>';
    }

    /*
     * A report table's percentage cell, as the report pages build their cells: its text (for the export, such as "23.4%"
     * or "-"), its HTML (isolated, see ltr()), and its sort value (the unrounded share, or '' for "-"). $whole is what the
     * share is out of, or null when the report shows no shares, which makes the cell "-" (see Format::percent()).
     */
    public function shareCell($part, $whole)
    {
        $text = $whole === null ? '-' : Format::percent($part, $whole);
        return array('text' => $text, 'html' => $this->ltr($text),
            'order' => $whole === null ? '' : Format::percentOrder($part, $whole));
    }

    /*
     * The page's opening <body> tag. 'main' is a page with the sidebar and header, 'login' the sign-in and password
     * reset pages, 'install' the installer, and 'raw' a bare page (such as the Raw List). Like htmlTag(), it ends with a
     * line break.
     */
    public function bodyTag($type = 'main')
    {
        if ($type === 'login') return '<body class="login-page bg-body-secondary">' . "\n";
        if ($type === 'install') return '<body class="bg-body-secondary">' . "\n";
        if ($type === 'raw') return '<body class="bg-body">' . "\n";
        return '<body class="layout-fixed sidebar-expand-lg sidebar-mini compact-mode nav-indent bg-body-tertiary">' . "\n";
    }

    /*
     * The skip links at the top of the page, drawn here so they're translated. AdminLTE adds its own English ones only
     * when a page has none. $with_navigation adds "Skip to navigation" (to the sidebar menu), which only the main
     * layout has, so the sign-in, bare, and installer layouts leave it out rather than point at nothing.
     */
    public function skipLinks($with_navigation = true)
    {
        $links = '<div class="skip-links"><a href="#main" class="skip-link">' . htmlspecialchars(_('Skip to main content'), ENT_QUOTES, 'UTF-8') . '</a>';
        if ($with_navigation) {
            $links .= '<a href="#navigation" class="skip-link">' . htmlspecialchars(_('Skip to navigation'), ENT_QUOTES, 'UTF-8') . '</a>';
        }
        return $links . '</div>' . "\n";
    }

    /*
     * The URL of one of DomainMOD's own stylesheets or scripts ($path is relative to the root, such as
     * 'theme/dist/css/adminlte.min.css'), with the version and the file's modification time added, so browsers fetch a
     * fresh copy after an upgrade rather than reusing an old one they've cached.
     */
    public function assetUrl($path)
    {
        return WEB_ROOT . '/' . $path . '?v=' . rawurlencode(SOFTWARE_VERSION) . '.' . (int) @filemtime(DIR_ROOT . '/' . $path);
    }

    // A custom field's text, escaped for the page, since custom field values are saved as typed.
    public function customFieldText($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /*
     * A URL custom field's "open" link. Only web, FTP, and mail addresses (or ones with no scheme) become links, so a
     * saved javascript: or data: address is shown as text instead of running when it's clicked.
     */
    public function customFieldLink($url)
    {
        $url = trim((string) $url);
        if ($url === '') return '';

        // Browsers ignore tabs, line breaks, and other control characters in a link, so they're ignored here too.
        $scheme_check = preg_replace('/[\x00-\x20\x7f]+/', '', $url);

        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $scheme_check, $matches) && !in_array(strtolower($matches[1]), array('http', 'https', 'ftp', 'ftps', 'sftp', 'mailto'), true)) {

            return $this->customFieldText($url);

        }

        return "[<a target='_blank' rel='noopener noreferrer' href='" . $this->customFieldText($url) . "'>" . _('open') . '</a>]';
    }

} //@formatter:on
