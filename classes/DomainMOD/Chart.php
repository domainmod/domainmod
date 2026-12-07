<?php
/**
 * /classes/DomainMOD/Chart.php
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
//@formatter:off
namespace DomainMOD;

/*
 * The reports' charts. Each method returns a card holding a canvas with the chart's data as JSON in its
 * data-domainmod-chart attribute, which js/charts.js (loaded by _includes/layout/chart-footer.inc.php) draws with
 * Chart.js. An attribute is never run by the browser, so the CSP doesn't apply to it, and it comes through an htmx swap
 * (which drops script blocks). Every chart sits above a table with the same figures, which screen readers and people
 * without JavaScript use instead.
 */
class Chart
{
    public $layout;

    const MAX_SLICES = 5;  // a cost report with up to 5 groups draws a doughnut, and one with more a bar chart
    const MAX_BARS = 15;   // a cost report's bar chart shows the largest 15 groups, and the rest together as "Other"
    const MAX_HEIGHT_BARS = 30; // horizontal bar charts grow with their bars up to 30, and stay that tall above it
    // The colours of the three types' costs, in their order, as css/base.css's --domainmod-chart-domains, -hosting, and
    // -ssl define them for each colour mode
    const SERIES_COLOURS = array('domains', 'hosting', 'ssl');

    public function __construct()
    {
        $this->layout = new Layout();
    }

    /*
     * A cost report's chart of each group's share, picked from the data. $labels are the groups' names (saved
     * HTML-escaped, as the tables print them) and $values their amounts, already in the user's currency. Up to 5 groups
     * draw a doughnut. More draw a horizontal bar chart, largest first, with the largest 15 and the rest together as one
     * "Other" bar. A doughnut can't show a negative amount, so when any is negative, the bar chart is drawn instead.
     * Groups with no cost are left out first (the table still lists them, and a note under the chart says so), so
     * they're not counted in the choice or in "Other", and when every group's cost is zero, no chart is drawn. $colour
     * is the bar chart's colour name (see bar()), while a doughnut's slices keep the palette's colours.
     *
     * $share_whole is the report's whole when the page shows each group's share of it (see Format::sharesShown()), or
     * null when it doesn't. The page fixes it from the table's own rows, so it doesn't change when the chart sorts the
     * values or forms "Other". Each slice's or bar's share is then its own value over that whole, the same figures the
     * table uses, so a group shows exactly the table's share, and Other's share is its added-up value over the whole too.
     * The doughnut's legend and tooltip and the bar chart's tooltip show them, and hiding a slice doesn't change them.
     */
    public function doughnut($id, $title, $labels, $values, $colour = '', $share_whole = null)
    {
        $labels = array_values($labels);
        $values = array_map('floatval', array_values($values));

        $with_cost = array_filter($values, function ($value) {
            return $value != 0;
        });
        if (!$with_cost) return '';
        $note = count($with_cost) < count($values) ? $this->noCostNote() : '';
        $labels = array_values(array_intersect_key($labels, $with_cost));
        $values = array_values($with_cost);

        $negative = false;
        foreach ($values as $value) {
            if ($value < 0) $negative = true;
        }

        $shares = function ($values) use ($share_whole) {
            return $share_whole === null ? array() : $this->shareData(array_map(function ($value) use ($share_whole) {
                return Format::percent($value, $share_whole);
            }, array_values($values)));
        };

        if (!$negative && count($values) <= self::MAX_SLICES) {
            return $this->card($id, 'doughnut', $title, $labels, $values, false, false, $note, $shares($values));
        }

        // Largest first, then the 15 largest and the rest together as "Other"
        arsort($values);
        $has_other = count($values) > self::MAX_BARS;
        $kept = array_slice($values, 0, self::MAX_BARS, true);
        $new_labels = array();
        $new_values = array();
        foreach ($kept as $index => $value) {
            $new_labels[] = $labels[$index];
            $new_values[] = $value;
        }
        if ($has_other) {
            $new_labels[] = _('Other');
            $new_values[] = array_sum(array_slice($values, self::MAX_BARS, null, true));
        }

        return $this->card($id, 'hbar', $title, $new_labels, $new_values, false, $has_other, $note,
            $this->colourExtra($colour) + $shares($new_values));
    }

    /*
     * The share data for js/charts.js: the shares, as text (see Format::percent()), and the two translated templates it
     * fills in by placeholder number, so a translation that reorders them still works. An empty list adds only the
     * templates, for a chart whose shares js/charts.js works out itself (see stackedShares()).
     */
    protected function shareData($shares = array())
    {
        $data = array(
            // TRANSLATORS: A percentage. %s is the number, such as "23.4", and %% is the percent sign, so a translation can
            // add a space ("23.4 %") or put the sign first ("%23.4").
            'percentTemplate' => _('%s%%'),
            // TRANSLATORS: A chart's name or amount followed by its share, such as "Personal (23.4%)" or "$1,234.56 (23.4%)".
            // %1$s is the name or amount, and %2$s the share.
            'shareTemplate' => _('%1$s (%2$s)'));
        if ($shares) $data['shares'] = array_values($shares);
        return $data;
    }

    /*
     * A stacked chart's share settings, for stackedMonthBars() and stackedBars(): js/charts.js shows each segment's share
     * of its bar, out of the series still shown, but only on bars marked as allowing it. $shares is false (no shares),
     * true (a bar allows them when its total is above zero and none of its values is negative), or an array with
     * 'allowed' (one flag per bar, from the page, such as All Costs, whose "Other" bar has to check the groups it adds
     * together) and, optionally, 'report' (each bar's share of the report, as text, which its tooltip shows as a
     * separate "Share of Total" line).
     */
    protected function stackedShares($shares, $series, $count)
    {
        if ($shares === false || $shares === null) return array();

        $allowed = is_array($shares) && isset($shares['allowed']) ? array_values(array_map('boolval', $shares['allowed'])) : null;
        if ($allowed === null) {
            $allowed = array();
            for ($index = 0; $index < $count; $index++) {
                $values = array();
                foreach ($series as $item) $values[] = $item['values'][$index] ?? 0;
                $allowed[] = Format::sharesShown(array_sum($values), $values);
            }
        }

        $data = $this->shareData() + array('allowed' => $allowed);
        if (is_array($shares) && isset($shares['report'])) {
            $data['reportShares'] = array_values($shares['report']);
            // TRANSLATORS: A line in an All Costs chart's tooltip. %s is the group's share of the whole report, such as
            // "12.5%".
            $data['reportShareLabel'] = _('Share of Total: %s');
        }
        return $data;
    }

    // The note under a chart of groups that leaves out the groups with no cost
    public function noCostNote()
    {
        return '<p class="small text-body-secondary mt-2 mb-0">' . _("Groups with no cost aren't shown in the chart.") . '</p>';
    }

    /*
     * A bar chart, one bar per label, such as a month. $colour names the bars' colour: one of SERIES_COLOURS (domains,
     * hosting, or ssl) for a chart of that type's costs, or empty for the palette's first colour. With
     * $first_is_overdue, the first bar is the Overdue bar, hatched in the bars' colour (red without one) with a red
     * label. $after is HTML shown in the card under the chart, such as a link. Without $card_title, the card has no
     * header, for a page that puts the title in a section heading above it (the title still names the chart for
     * screen readers).
     */
    public function bar($id, $title, $labels, $values, $first_is_overdue = false, $after = '', $card_title = true, $colour = '')
    {
        $labels = array_values($labels);
        $values = array_map('floatval', array_values($values));
        if (!$values) return '';

        return $this->card($id, 'bar', $title, $labels, $values, $first_is_overdue, false, $after,
            array('card_title' => $card_title) + $this->colourExtra($colour));
    }

    // A chart's own colour for card()'s data, when it's one of SERIES_COLOURS
    protected function colourExtra($colour)
    {
        return in_array($colour, self::SERIES_COLOURS, true) ? array('colour' => $colour) : array();
    }

    /*
     * A bar chart of amounts with each bar split into stacks, one bar per label (such as a month), so each bar is the
     * stacks' total, which is shown above it. $series is a list of the stacks, each array('name' => ...,
     * 'values' => one amount per label, in the user's currency, 'colour' => a colour name, such as 'domains' (see
     * SERIES_COLOURS) or a palette number). The legend shows the series names in their solid colours. $first_is_overdue,
     * $after, and $card_title work as in bar(), and each of the Overdue bar's stacks is hatched in its series' colour.
     * $shares turns on each segment's share of its bar in the tooltip (see stackedShares()).
     */
    public function stackedMonthBars($id, $title, $labels, $series, $first_is_overdue = false, $after = '', $card_title = true, $shares = false)
    {
        $labels = array_values($labels);
        if (!$labels || !$series) return '';

        $clean = array();
        $totals = array_fill(0, count($labels), 0.0);
        foreach ($series as $item) {
            $values = array_map('floatval', array_values($item['values']));
            foreach ($totals as $index => $total) {
                $totals[$index] = $total + ($values[$index] ?? 0.0);
            }
            $clean[] = array(
                'name' => html_entity_decode((string) $item['name'], ENT_QUOTES, 'UTF-8'),
                'values' => $values,
                'colour' => (string) $item['colour']);
        }

        return $this->card($id, 'bar', $title, $labels, $totals, $first_is_overdue, false, $after,
            array('card_title' => $card_title, 'series' => $clean, 'totalLabel' => _('Total Cost'))
                + $this->stackedShares($shares, $clean, count($labels)));
    }

    /*
     * A price comparison: a horizontal bar chart in the order given (the page sorts it cheapest first), every bar in the
     * palette's first colour except the bars whose indexes are in $highlight, which are drawn in green. Every
     * registrar or provider is listed, with no "Other". $values are amounts in the user's currency. $heading_level is
     * the card title's heading (2, or 3 when the chart sits inside a section with its own h2).
     */
    public function priceBars($id, $title, $labels, $values, $highlight = array(), $after = '', $heading_level = 2)
    {
        $labels = array_values($labels);
        $values = array_map('floatval', array_values($values));
        if (!$values) return '';

        return $this->card($id, 'pricebar', $title, $labels, $values, false, false, $after,
            array('highlight' => array_values(array_map('intval', $highlight)), 'heading_level' => $heading_level));
    }

    /*
     * A horizontal stacked bar chart of counts, one bar per label (such as a server). $series is a list of the stacks,
     * each array('name' => ..., 'values' => one count per label, 'colour' => a palette colour name, such as '3' for
     * green or 'other' for grey). The legend shows the series names, and the amounts are whole numbers, not money. With
     * $money, they're amounts in the user's currency instead (such as a group's costs), and a bar's tooltip has its total.
     * $shares turns on each segment's share of its bar in the tooltip (see stackedShares()).
     */
    public function stackedBars($id, $title, $labels, $series, $after = '', $money = false, $shares = false)
    {
        $labels = array_values($labels);
        if (!$labels || !$series) return '';

        $clean = array();
        foreach ($series as $item) {
            $clean[] = array(
                'name' => html_entity_decode((string) $item['name'], ENT_QUOTES, 'UTF-8'),
                'values' => array_map($money ? 'floatval' : 'intval', array_values($item['values'])),
                'colour' => (string) $item['colour']);
        }

        return $this->card($id, 'stacked', $title, $labels, array_fill(0, count($labels), 0), false, false, $after,
            array('series' => $clean) + ($money ? array('format' => 'money', 'totalLabel' => _('Total Cost')) : array('format' => 'count'))
                + $this->stackedShares($shares, $clean, count($labels)));
    }

    /*
     * A bar chart of amounts that can go below zero (such as a profit or a loss), one bar per label, with one or more
     * series side by side and an optional line over them. Each of $series, and $line, is array('name' => ...,
     * 'values' => one amount per label (plotted as numbers, so they can be approximate), 'texts' => each amount's exact
     * text, already formatted (Currency::formatDecimal()), 'colour' => a palette colour name, such as '3' for green).
     * The tooltips and the accessible list under the chart show each point's exact text, never the plotted number, so
     * a total past what a float holds to the cent still reads exactly. $options can set 'horizontal' (bars run
     * sideways, one row per label, for long names), 'titles' (each bar's tooltip title, such as "Marketplace: Sedo"),
     * 'italic' (the indexes of labels shown in italics, such as a special group), and 'currency' (array('symbol',
     * 'order', 'space') for the axis, when it isn't the session's). $after is HTML shown under the chart.
     */
    public function signedBars($id, $title, $labels, $series, $line = null, $after = '', $options = array())
    {
        $labels = array_values($labels);
        if (!$labels || !$series) return '';

        $clean = function ($item) {
            return array(
                'name' => html_entity_decode((string) $item['name'], ENT_QUOTES, 'UTF-8'),
                'values' => array_map('floatval', array_values($item['values'])),
                'texts' => array_map(function ($text) {
                    return html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8');
                }, array_values($item['texts'] ?? array())),
                'colour' => (string) $item['colour']);
        };
        $clean_series = array_map($clean, $series);
        $clean_line = $line === null ? null : $clean($line);
        $titles = array_map(function ($text) {
            return html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8');
        }, array_values($options['titles'] ?? array()));

        $extra = array('series' => $clean_series, 'horizontal' => !empty($options['horizontal']),
            'italic' => array_values(array_map('intval', $options['italic'] ?? array())), 'titles' => $titles);
        if ($clean_line !== null) $extra['line'] = $clean_line;
        if (isset($options['currency'])) {
            $extra['currency'] = array(
                'symbol' => html_entity_decode((string) $options['currency']['symbol'], ENT_QUOTES, 'UTF-8'),
                'order' => (string) $options['currency']['order'], 'space' => (string) $options['currency']['space']);
        }

        // The same figures for screen readers, as each point's name and exact amount (the canvas only names the chart)
        $items = '';
        $decoded_labels = array_map(function ($label) {
            return html_entity_decode((string) $label, ENT_QUOTES, 'UTF-8');
        }, $labels);
        foreach ($decoded_labels as $index => $label) {
            $parts = array();
            foreach (array_merge($clean_series, $clean_line === null ? array() : array($clean_line)) as $item) {
                if (!isset($item['texts'][$index])) continue;
                // TRANSLATORS: One amount in a chart's list for screen readers, such as "Money In: $1,234.56". %1$s is the
                // series' name and %2$s the amount.
                $parts[] = sprintf(_('%1$s: %2$s'), $item['name'], $item['texts'][$index]);
            }
            $name = $titles[$index] ?? $label;
            $items .= '<li>' . htmlspecialchars($name . ' (' . implode(', ', $parts) . ')', ENT_QUOTES, 'UTF-8') . '</li>';
        }
        $list = '<ul class="visually-hidden">' . $items . '</ul>';

        return $this->card($id, 'signed', $title, $labels, array_fill(0, count($labels), 0), false, false, $list . $after, $extra);
    }

    private function card($id, $type, $title, $labels, $values, $first_is_overdue, $has_other, $after = '', $extra = array())
    {
        $labels = array_map(function ($label) {
            return html_entity_decode((string) $label, ENT_QUOTES, 'UTF-8');
        }, $labels);

        $data = array(
            'type' => $type,
            'title' => $title,
            'labels' => $labels,
            'values' => $values,
            'firstIsOverdue' => (bool) $first_is_overdue,
            'hasOther' => (bool) $has_other,
            'currency' => array(
                'symbol' => html_entity_decode((string) ($_SESSION['s_default_currency_symbol'] ?? ''), ENT_QUOTES, 'UTF-8'),
                'order' => (string) ($_SESSION['s_default_currency_symbol_order'] ?? '0'),
                'space' => (string) ($_SESSION['s_default_currency_symbol_space'] ?? '0')));
        $data = array_merge($data, $extra);

        $json = json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
        $aria_label = sprintf(_('%s, chart. The table below lists the same figures.'), $title);
        $id = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');

        // A horizontal bar chart's height follows its bars, so each keeps the same thickness. A stacked chart also has a
        // legend above it, so it's never shorter than three bars' height.
        $bars = 0;
        if (in_array($type, array('hbar', 'pricebar', 'stacked'), true) || ($type === 'signed' && !empty($extra['horizontal']))) {
            $bars = min(count($values), self::MAX_HEIGHT_BARS);
            if ($type === 'stacked') $bars = max($bars, 3);
        }

        ob_start(); ?>

        <?php $card_title = !isset($extra['card_title']) || $extra['card_title']; ?>
        <div class="row<?php echo $card_title ? ' mt-4' : ''; ?>">
            <?php echo $this->layout->contentBoxTop($card_title ? htmlspecialchars($title, ENT_QUOTES, 'UTF-8') : '', '12', $extra['heading_level'] ?? 2); ?>
            <div class="domainmod-chart<?php echo $bars ? ' domainmod-chart-bars-' . $bars : ''; ?>">
                <canvas id="<?php echo $id; ?>" data-domainmod-chart="<?php echo htmlspecialchars($json, ENT_QUOTES, 'UTF-8'); ?>" role="img" aria-label="<?php echo htmlspecialchars($aria_label, ENT_QUOTES, 'UTF-8'); ?>"></canvas>
            </div>
            <?php echo $after; ?>
            <?php echo $this->layout->contentBoxBottom(); ?>
        </div><?php

        return ob_get_clean();
    }

} //@formatter:on
