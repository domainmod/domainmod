/**
 * /js/report-filter-auto-apply.js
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

/*
 * The cost reports' Group By menu (and Profit and Loss's View menu, which works the same way) and date range apply as
 * soon as they're changed, by submitting the report's form, just as Filter Report does, so the address is the same
 * either way. It follows js/filter-auto-apply.js (the list filter
 * panels' script) where the two overlap:
 * - Group By applies when it's changed with the mouse or a touch, or picked from its open list. Arrowing through the
 *   closed menu changes its value at every key press in some browsers, so a change made that way waits until Enter or
 *   until focus leaves the menu. Leaving it for Filter Report or a link (the type switch, Clear, or the page's actions)
 *   doesn't apply it, so that control does what it did before.
 * - The keys that open the menu's list (Alt+Down, Alt+Up, F4, and Space) mark it open until the next change, Escape,
 *   Enter, Tab, mouse or touch press, or blur (or, where the list keeps its keys, the release of the Enter or Escape
 *   that closed it), and a choice made there applies at once, even right after arrowing. Enter in the open list belongs
 *   to the list, and once it has closed, a value that differs from the loaded one applies.
 * - The date range applies when its calendar closes with a whole range that differs from the loaded one, or after the
 *   calendar's Clear button was pressed, not when the first day of a range is picked. A range left half-picked (the
 *   date range picker clears it as the calendar closes, on Escape or a click outside) puts the loaded range back, so a
 *   later change still sends the range the report shows. A close caused by pressing a link, a submit button, or Group By,
 *   or one that leaves the focus on Group By, doesn't apply the range: it goes with the Group By choice, or applies when
 *   focus leaves Group By without one. A range typed while the calendar is closed applies when the field is left.
 * Nothing reloads when a value is unchanged. After the reload, focus goes back to the field that changed, through a
 * one-time signal in sessionStorage (the same report, within a minute), so it never reaches an address, an export, or a
 * bookmark. Without JavaScript the form works as before with Filter Report. Loaded by the cost reports
 * (reporting/costs.php and _includes/layout/cost-report.inc.php) and Profit and Loss
 * (reporting/domains/profit-loss.php), after the date range picker.
 */
(function () {
    'use strict';

    var group = document.querySelector('form select[name="group"], form select[name="view"]');
    if (!group || !group.form) return;
    var form = group.form;
    var range = form.querySelector('input[name="daterange"]');
    var picker = range && range._flatpickr ? range._flatpickr : null;

    var storage_key = 'domainmod-report-filter-focus';
    var submitting = false;

    // Each field's value when the page loaded, so leaving one unchanged doesn't reload the page. The date range picker
    // has already written the loaded range in full (or cleared what isn't one).
    var initial_group = group.value;
    var initial_range = range ? range.value : '';
    var loaded_dates = picker ? picker.selectedDates.slice() : [];

    // A whole range, YYYY-MM-DD - YYYY-MM-DD, as the date range picker writes one
    var whole = function (value) {
        return /^\d{4}-\d{2}-\d{2} - \d{4}-\d{2}-\d{2}$/.test(value);
    };

    // Whether a whole range that isn't the loaded one waits in the date field
    var rangeChanged = function () {
        return range !== null && range.value !== initial_range && whole(range.value);
    };

    var readSignal = function () {
        try {
            var saved = window.sessionStorage.getItem(storage_key);
            window.sessionStorage.removeItem(storage_key);
            return saved ? JSON.parse(saved) : null;
        } catch (error) {
            return null;
        }
    };

    // Asks the next page load to put focus back on the field with the given name
    var saveSignal = function (name) {
        try {
            window.sessionStorage.setItem(storage_key, JSON.stringify({
                path: window.location.pathname,
                name: name,
                at: Date.now()
            }));
        } catch (error) {
            // Without storage the report still changes, with focus at the top of the page
        }
    };

    var submitFrom = function (control) {
        if (submitting) return;
        // Set only briefly, against a change and a blur sending the form twice, so a submission stopped in the browser
        // doesn't leave the report unable to apply anything
        submitting = true;
        setTimeout(function () {
            submitting = false;
        }, 3000);
        saveSignal(control.name);
        form.submit();
    };

    /*
     * What the last mouse or touch press was on, when it's Group By, or a link or submit button that leaves the page in
     * this tab. Some browsers (such as Safari) don't give a pressed link or button the focus, and the calendar closes
     * on the press, before the pressed control takes the focus, so the focus alone can't tell. The calendar's own
     * buttons don't count, and the next key press ends it.
     */
    var pressed = null;
    window.addEventListener('pointerdown', function (event) {
        pressed = null;
        var target = event.target instanceof Element ? event.target : null;
        if (!target || (picker && picker.calendarContainer.contains(target))) return;
        var control = target.closest('a[href], [type="submit"], select[name="group"], select[name="view"]');
        if (control === group || (control && event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey)) {
            pressed = control;
        }
    }, true);
    window.addEventListener('keydown', function () {
        pressed = null;
    }, true);

    // Whether focus has gone to a link or a submit button (pressed or reached by key), which then does its own job
    var leftForAControl = function (control) {
        if (pressed !== null && pressed !== group) return true;
        var active = document.activeElement;
        return active !== null && active !== document.body && active !== control && active.matches('a[href], [type="submit"]');
    };

    // Applied once the focus has settled, so a change left for Filter Report or a link behaves as it did before
    var applySoon = function (control) {
        if (submitting) return;
        setTimeout(function () {
            if (group.value === initial_group && !rangeChanged()) return;
            if (leftForAControl(control)) return;
            submitFrom(control);
        }, 0);
    };

    // Enter that confirms a word being composed (such as Japanese or Chinese input) belongs to the input method
    var composing = function (event) {
        return event.isComposing || event.keyCode === 229;
    };

    // The keys that change a closed menu's value without opening its list, and the ones that open its list
    var stepping_keys = ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown'];
    var opensList = function (event) {
        return event.key === 'F4' || event.key === ' ' || (event.altKey && (event.key === 'ArrowDown' || event.key === 'ArrowUp'));
    };

    var stepped_at = -1;
    var waiting = false;
    var list_open = false;
    group.addEventListener('keydown', function (event) {
        if (opensList(event)) {
            stepped_at = -1;
            list_open = true;
            return;
        }
        if (event.key === 'Enter') {
            if (list_open) {
                // The list's own choice applies through its change event. Confirming the option already showing makes
                // no change, so once the list has closed, a value that differs from the loaded one applies.
                list_open = false;
                setTimeout(function () {
                    if (group.value !== initial_group || rangeChanged()) submitFrom(group);
                }, 0);
                return;
            }
            if (group.value !== initial_group || rangeChanged()) {
                event.preventDefault();
                submitFrom(group);
            }
            return;
        }
        if (event.key === 'Escape' || event.key === 'Tab') {
            list_open = false;
            return;
        }
        if (list_open) return;
        if (stepping_keys.indexOf(event.key) !== -1 || event.key.length === 1) stepped_at = event.timeStamp;
    });
    // In some browsers (such as Chrome) the keys pressed in the open list never reach the page, but the release of the
    // Enter or Escape that closed it does. The list has closed then, and Enter on the option already showing (which
    // makes no change event) applies a value that differs from the loaded one, as the keydown above does where it
    // arrives.
    group.addEventListener('keyup', function (event) {
        if (!list_open || (event.key !== 'Enter' && event.key !== 'Escape')) return;
        list_open = false;
        if (event.key === 'Enter' && (group.value !== initial_group || rangeChanged())) submitFrom(group);
    });
    group.addEventListener('pointerdown', function () {
        stepped_at = -1;
        list_open = false;
    });
    group.addEventListener('change', function (event) {
        if (list_open) {
            list_open = false;
        } else if (stepped_at >= 0 && event.timeStamp - stepped_at < 500) {
            // A change straight after a stepping key or a typed letter came from the keyboard on the closed menu
            waiting = true;
            return;
        }
        if (group.value !== initial_group || rangeChanged()) submitFrom(group);
    });
    group.addEventListener('blur', function () {
        list_open = false;
        // A range waiting from the date field applies too, with focus coming back to the date field after the reload
        if (waiting) {
            applySoon(group);
        } else if (rangeChanged()) {
            applySoon(range);
        }
    });

    if (picker) {
        // Whether the calendar's Clear button was pressed, noted before the date range picker's own click handler
        // clears the range and closes the calendar (a mouse press, Enter, and Space all reach it as a click)
        var cleared = false;
        picker.calendarContainer.addEventListener('click', function (event) {
            if (event.target instanceof Element && event.target.closest('button.btn')) cleared = true;
        }, true);

        // The loaded range, back in the picker without a change event, and written in full, since Flatpickr writes a
        // one-day range as a single date
        var restoreLoaded = function () {
            if (loaded_dates.length === 2) {
                picker.setDate(loaded_dates, false);
                range.value = picker.formatDate(loaded_dates[0], 'Y-m-d') + ' - ' + picker.formatDate(loaded_dates[1], 'Y-m-d');
            } else if (range.value !== '') {
                picker.clear();
            }
        };

        var applyRangeSoon = function () {
            if (submitting) return;
            setTimeout(function () {
                if (range.value === initial_range) return;
                // Pressed or reached by Tab or Shift+Tab, Group By takes the range with its choice, or applies it when
                // focus leaves Group By without one
                if (pressed === group || document.activeElement === group) return;
                if (leftForAControl(range)) return;
                submitFrom(range);
            }, 0);
        };

        // After the date range picker's own closing code, which writes a whole range or clears a half-picked one
        var closed = function () {
            var was_cleared = cleared;
            cleared = false;
            if (whole(range.value) || (was_cleared && range.value === '')) {
                applyRangeSoon();
            } else {
                restoreLoaded();
            }
        };
        picker.config.onClose.push(closed);

        // A range typed while the calendar is closed (as it is after the focus comes back) is read by Flatpickr when
        // the field is left, without closing anything, so the field's own change event takes it through the same steps.
        // The change event comes before the blur that Flatpickr reads it on, so the steps wait for that, and a range
        // typed as Flatpickr reads it (such as single-digit days) is written out in full first. Flatpickr's own change
        // events, sent as days are picked or the range is cleared, aren't trusted, so they don't.
        range.addEventListener('change', function (event) {
            if (event.isTrusted && !picker.isOpen) setTimeout(closed, 0);
        });

        range.addEventListener('keydown', function (event) {
            // The picker applies a typed range and closes on Enter, so the form isn't also sent from here
            if (event.key === 'Enter' && !composing(event)) event.preventDefault();
        });

        // Enter that confirms a word being composed is stopped before it reaches Flatpickr, which would otherwise close
        // the calendar and apply the range mid-word
        form.addEventListener('keydown', function (event) {
            if (event.target === range && composing(event) && (event.key === 'Enter' || event.keyCode === 13)) {
                event.stopPropagation();
            }
        }, true);
    }

    // A page brought back from the browser's back-forward cache shows the filters it was loaded with again (the browser
    // keeps a change that was applied, though the report under it is the earlier one), and can apply a change again at
    // once. The picker takes its loaded dates first, and then both fields get the values this script found when the page
    // loaded (after the date range picker had written the range in full and in order), since Flatpickr writes a one-day
    // range as a single date.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        if (picker) picker.setDate(loaded_dates, false);
        group.value = initial_group;
        if (range) range.value = initial_range;
        submitting = false;
        pressed = null;
        waiting = false;
        list_open = false;
    });

    // Focus back on the field that changed, after a change applied from here
    var signal = readSignal();
    if (!signal || signal.path !== window.location.pathname) return;
    if (typeof signal.at !== 'number' || Date.now() - signal.at > 60000) return;
    if (signal.name === group.name) {
        group.focus();
    } else if (signal.name === 'daterange' && range) {
        range.focus();
        // Focus opens the date range picker's calendar, which isn't wanted on arrival
        if (picker) picker.close();
    }
})();
