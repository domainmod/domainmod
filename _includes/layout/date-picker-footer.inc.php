<?php
/**
 * /_includes/layout/date-picker-footer.inc.php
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
?>
<?php
// Flatpickr's translation for the user's language, when it has one (DomainMOD's code, such as de_DE.UTF-8, to
// Flatpickr's, such as de). The files are the ones .data/release/vendor-theme.py vendors.
$flatpickr_codes = array('ar_SA' => 'ar', 'bn_BD' => 'bn', 'de_DE' => 'de', 'es_ES' => 'es', 'fa_IR' => 'fa',
    'fr_FR' => 'fr', 'hi_IN' => 'hi', 'id_ID' => 'id', 'it_IT' => 'it', 'ja_JP' => 'ja', 'ko_KR' => 'ko',
    'nl_NL' => 'nl', 'pl_PL' => 'pl', 'pt_BR' => 'pt', 'pt_PT' => 'pt', 'ru_RU' => 'ru', 'tr_TR' => 'tr',
    'vi_VN' => 'vn', 'zh_CN' => 'zh', 'zh_TW' => 'zh-tw');
$flatpickr_code = $flatpickr_codes[substr($_SESSION['s_default_language'] ?? '', 0, 5)] ?? 'default';
?>
<script src="<?php echo $layout->assetUrl(WEBROOT_THEME . '/plugins/flatpickr/flatpickr.min.js'); ?>"></script>
<?php if ($flatpickr_code !== 'default') { ?>
<script src="<?php echo $layout->assetUrl(WEBROOT_THEME . '/plugins/flatpickr/l10n/' . $flatpickr_code . '.js'); ?>"></script>
<?php } ?>
<script nonce="<?php echo CURRENT_NONCE; ?>">
    // Scrolled fully into view when it opens, so Safari doesn't scroll the page under the pointer partway through a
    // click (it scrolls to a day as the day takes focus) and lose the click
    function domainmodDatePickerOpen(selected_dates, date_string, picker) {
        picker.calendarContainer.scrollIntoView({block: 'nearest'});
    }

    // The Down arrow moves from the field into the open calendar (to the chosen day, then today), where Flatpickr's
    // arrow keys take over, and Escape closes it. Typing a date in the field still works. On phones, Flatpickr hides the
    // field behind the phone's own date input, which gets the field's id (so the label still names it), its help and
    // error links, its direction, and its focus.
    function domainmodDatePickerReady(selected_dates, date_string, picker) {
        if (picker.mobileInput) {
            var mobile = picker.mobileInput;
            // Flatpickr puts it first in the tab order (tabindex 1), so it takes the field's place there instead
            mobile.removeAttribute('tabindex');
            if (picker.input.id) {
                mobile.id = picker.input.id;
                picker.input.removeAttribute('id');
            }
            ['aria-describedby', 'aria-invalid', 'dir'].forEach(function (name) {
                if (picker.input.hasAttribute(name)) mobile.setAttribute(name, picker.input.getAttribute(name));
            });
            if (picker.input.autofocus) mobile.focus();
            return;
        }
        picker.input.addEventListener('keydown', function (event) {
            if (!picker.isOpen) return;
            if (event.key === 'Escape') {
                picker.close();
                return;
            }
            if (event.key !== 'ArrowDown') return;
            var days = picker.calendarContainer;
            // A date typed since the calendar opened is shown first, since Flatpickr only reads typed text when the field
            // loses the focus or Enter is pressed. Only a whole, real date in the field's format that's in the calendar's
            // range counts (Flatpickr's own reading turns 2027-08 into August 1 and 2027-02-30 into March 2).
            var text = picker.input.value.trim();
            var typed_date = picker.parseDate(text, picker.config.dateFormat);
            if (typed_date && (picker.formatDate(typed_date, picker.config.dateFormat) !== text
                || (picker.config.minDate && typed_date < picker.config.minDate)
                || (picker.config.maxDate && typed_date > picker.config.maxDate))) typed_date = undefined;
            if (typed_date) picker.jumpToDate(typed_date);
            var typed_day = typed_date ? Array.prototype.find.call(days.querySelectorAll('.flatpickr-day'), function (element) {
                return element.dateObj && element.dateObj.getTime() === typed_date.getTime();
            }) : null;
            var day = typed_day || days.querySelector('.flatpickr-day.selected') || days.querySelector('.flatpickr-day.today') ||
                days.querySelector('.flatpickr-day:not(.flatpickr-disabled):not(.prevMonthDay):not(.nextMonthDay)');
            if (day) {
                event.preventDefault();
                day.focus();
            }
        });
    }

    flatpickr('input[name="datepick"]', {
        dateFormat: 'Y-m-d',
        // Placed next to the field, so it stays with it when AdminLTE's main area scrolls
        static: true,
        allowInput: true,
        minDate: '<?php echo $time->timeBasicPlusYears(-9); ?>',
        maxDate: '<?php echo $date_picker_max ?? $time->timeBasicPlusYears(10); ?>',
        locale: flatpickr.l10ns['<?php echo $flatpickr_code; ?>'] || flatpickr.l10ns.default,
        onOpen: domainmodDatePickerOpen,
        onReady: domainmodDatePickerReady
    });

    // Only a real YYYY-MM-DD date is read, never rolled over into the next month (Flatpickr's own reading turns
    // 2027-02-30 into 2027-03-02)
    function domainmodDatePickerParse(text) {
        var parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(text).trim());
        if (!parts) return undefined;
        var date = new Date(Number(parts[1]), Number(parts[2]) - 1, Number(parts[3]));
        return date.getFullYear() === Number(parts[1]) && date.getMonth() === Number(parts[2]) - 1
            && date.getDate() === Number(parts[3]) ? date : undefined;
    }

    /*
     * A calendar (options, Flatpickr's) on a date field that keeps a typed value exactly as typed, for the server to
     * check: Flatpickr would otherwise turn an impossible date such as 2027-02-30 into 2027-03-02, and clear text it
     * can't read, when the field loses focus, so the date would be saved as empty, or the server's error shown on an
     * empty field. Only a day picked from the calendar, or a date the page's own script sets (it then sends the field a
     * domainmod-date-set event), replaces what was typed. on_ready, when given, runs with the picker once it's ready.
     */
    function domainmodDatePickerKeepTyped(field, options, on_ready) {
        // What was typed since a day was last picked, or null. It starts as the value the page was drawn with, so a
        // value the server refused (such as "today", which Flatpickr would read as today's date) is shown as it was.
        var typed = field.value;
        var keep = function () {
            if (typed !== null && field.value !== typed) field.value = typed;
        };
        field.addEventListener('input', function (event) {
            if (event.isTrusted) typed = field.value;
        });
        field.addEventListener('domainmod-date-set', function () {
            typed = null;
        });
        options.parseDate = domainmodDatePickerParse;
        options.onOpen = domainmodDatePickerOpen;
        options.onReady = function (selected_dates, date_string, picker) {
            domainmodDatePickerReady(selected_dates, date_string, picker);
            if (on_ready) on_ready(picker);
            // Phones get the browser's own date input instead of the calendar, and it can't hold typed text
            if (!picker.calendarContainer) return;
            // A day picked replaces what was typed: Flatpickr picks a day on its click (from a pointer or assistive
            // technology) or on Enter, and these run just before it does. A day outside the calendar's range can't be
            // picked, so it leaves what was typed.
            var picked = function (event) {
                var day = event.target.closest ? event.target.closest('.flatpickr-day') : null;
                if (day && !day.classList.contains('flatpickr-disabled')) typed = null;
            };
            picker.calendarContainer.addEventListener('click', picked, true);
            picker.calendarContainer.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') picked(event);
            }, true);
        };
        options.onChange = keep;
        options.onValueUpdate = keep;
        options.onClose = keep;
        var picker = flatpickr(field, options);
        keep();
        // The phone's own date input can't hold typed text, and every date picked in it is kept
        if (picker.mobileInput) typed = null;
        return picker;
    }

<?php if (isset($date_picker_offer)) { ?>
    // The offer form's two dates (domains/offer.php, see DomainMOD\DomainOffers), from the earliest date an offer can
    // have through the user's today, or a later date the stored offer has ($date_picker_offer). A typed date is kept as
    // typed, as the Order Expiry Date's is (below), so a date the server refuses is shown with its error.
    document.querySelectorAll('input[name="new_offer_date"], input[name="new_outcome_date"]').forEach(function (field) {
        domainmodDatePickerKeepTyped(field, {
            dateFormat: 'Y-m-d',
            static: true,
            allowInput: true,
            minDate: '<?php echo DomainMOD\DomainOffers::EARLIEST_DATE; ?>',
            maxDate: '<?php echo htmlspecialchars((string) $date_picker_offer, ENT_QUOTES, 'UTF-8'); ?>',
            locale: flatpickr.l10ns['<?php echo $flatpickr_code; ?>'] || flatpickr.l10ns.default
        });
    });
<?php } ?>

    // The Order Expiry Date (DomainMOD\SslOrderDate::field()) has the same calendar, without the Expiry Date's range. It
    // may be left empty, so a typed value is kept exactly as typed (see domainmodDatePickerKeepTyped()): Flatpickr would
    // otherwise clear text it can't read when the field loses focus, and the order date would be saved as empty.
    document.querySelectorAll('input[name="<?php echo DomainMOD\SslOrderDate::FIELD; ?>"]').forEach(function (field) {
        domainmodDatePickerKeepTyped(field, {
            dateFormat: 'Y-m-d',
            static: true,
            allowInput: true,
            locale: flatpickr.l10ns['<?php echo $flatpickr_code; ?>'] || flatpickr.l10ns.default
        }, function (picker) {
            // The phone's own date input offers only dates the server stores (after the empty 1970-01-01, through the
            // last date a DATE column holds), and a date it still can't read, such as one past the year 9999, never
            // reaches Flatpickr, which would clear the field and save the order date as empty. The browser then refuses
            // to send the form until it's corrected.
            var mobile = picker.mobileInput;
            if (mobile) {
                mobile.min = '1970-01-02';
                mobile.max = '<?php echo DomainMOD\SslOrderDate::LAST_DATE; ?>';
                if (mobile.parentNode) mobile.parentNode.addEventListener('change', function (event) {
                    if (event.target === mobile && mobile.value !== '' && !picker.parseDate(mobile.value, 'Y-m-d')) {
                        event.stopPropagation();
                    }
                }, true);
            }
        });
    });
</script>
