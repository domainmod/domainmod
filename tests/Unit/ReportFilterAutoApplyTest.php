<?php
/**
 * /tests/Unit/ReportFilterAutoApplyTest.php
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
 * The cost reports' Group By menu and date range apply as soon as they're changed (Greg's choice, 2026-11-25), through
 * js/report-filter-auto-apply.js. All Costs and the shared layout the other three include each load it once, after the
 * date range picker it works with, and keep Filter Report for the page without JavaScript. The date field starts with
 * the range the report used, so a change sends what the report shows.
 */
class ReportFilterAutoApplyTest extends TestCase
{
    const PAGES = array('reporting/costs.php', '_includes/layout/cost-report.inc.php');

    public function testEachCostReportLoadsTheScriptAfterTheDatePicker()
    {
        foreach (self::PAGES as $path) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
            $script = "<script src=\"<?php echo \$layout->assetUrl('js/report-filter-auto-apply.js'); ?>\"></script>";
            $this->assertSame(1, substr_count($source, "assetUrl('js/report-filter-auto-apply.js')"), $path);
            $this->assertSame(1, substr_count($source, $script), $path);
            $this->assertGreaterThan(strpos($source, "require_once DIR_INC . '/layout/date-range-picker-footer.inc.php';"), strpos($source, $script), $path);
            $this->assertStringNotContainsString('js/filter-auto-apply.js', $source, $path);
            $this->assertStringContainsString("echo \$form->showSubmitButton(_('Filter Report'), '', '');", $source, $path);
            $this->assertStringContainsString('<select name="group" id="group"', $source, $path);
        }
    }

    public function testTheDateFieldStartsWithTheRangeTheReportUsed()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/_includes/layout/cost-report.inc.php');
        $this->assertStringContainsString("\$daterange_field = \$submission_failed != 1 && \$new_start_date != '' && \$new_end_date != '' ? \$new_start_date . ' - ' . \$new_end_date : \$daterange;", $source);
        $this->assertStringContainsString('<input type="text" name="daterange" id="daterange" class="form-control w-auto" size="23" dir="ltr" value="<?php echo $daterange_field; ?>" />', $source);
    }

    // The script works on the report's own form, found by its Group By menu, and never sends anything but that form
    public function testTheScriptSubmitsOnlyTheReportsForm()
    {
        $script = file_get_contents(dirname(__DIR__, 2) . '/js/report-filter-auto-apply.js');
        $this->assertStringStartsWith("/**\n * /js/report-filter-auto-apply.js\n", $script);
        $this->assertStringContainsString("var group = document.querySelector('form select[name=\"group\"], form select[name=\"view\"]');", $script);
        $this->assertSame(1, substr_count($script, 'form.submit();'));
        $this->assertStringContainsString("var storage_key = 'domainmod-report-filter-focus';", $script);
        $this->assertStringNotContainsString('fetch(', $script);
        $this->assertStringNotContainsString('XMLHttpRequest', $script);
    }

    // Profit and Loss's View menu is treated as Group By wherever the script looks for one: the form lookup (above), the
    // press that waits for a pending date change, and the focus put back after the reload
    public function testTheViewMenuWorksAsGroupBy()
    {
        $script = file_get_contents(dirname(__DIR__, 2) . '/js/report-filter-auto-apply.js');
        $this->assertStringContainsString("var control = target.closest('a[href], [type=\"submit\"], select[name=\"group\"], select[name=\"view\"]');", $script);
        $this->assertStringContainsString("if (signal.name === group.name) {", $script);
        $this->assertStringNotContainsString("if (signal.name === 'group') {", $script);

        $page = file_get_contents(dirname(__DIR__, 2) . '/reporting/domains/profit-loss.php');
        $tag = "<script src=\"<?php echo \$layout->assetUrl('js/report-filter-auto-apply.js'); ?>\"></script>";
        $this->assertSame(1, substr_count($page, $tag));
        $this->assertGreaterThan(strpos($page, "require_once DIR_INC . '/layout/date-range-picker-footer.inc.php';"), strpos($page, $tag));
        $this->assertStringContainsString('<select name="view" id="view"', $page);
        $this->assertStringNotContainsString('<select name="group"', $page);
    }

    // A range typed while the calendar is closed is checked only after Flatpickr has read it on blur (the field's change
    // event comes first), so a range Flatpickr writes out in full, such as one with single-digit days, isn't thrown away
    public function testATypedRangeWaitsForFlatpickrToReadIt()
    {
        $script = file_get_contents(dirname(__DIR__, 2) . '/js/report-filter-auto-apply.js');
        $this->assertStringContainsString("range.addEventListener('change', function (event) {\n"
            . "            if (event.isTrusted && !picker.isOpen) setTimeout(closed, 0);\n        });", $script);
    }

    // A page brought back from the back-forward cache shows the filters it was loaded with, not a change applied since
    public function testAPageFromTheBackForwardCacheShowsItsOwnFilters()
    {
        $script = file_get_contents(dirname(__DIR__, 2) . '/js/report-filter-auto-apply.js');
        $this->assertStringContainsString("if (!event.persisted) return;\n        if (picker) picker.setDate(loaded_dates, false);\n"
            . "        group.value = initial_group;\n        if (range) range.value = initial_range;\n", $script);
    }

} //@formatter:on
