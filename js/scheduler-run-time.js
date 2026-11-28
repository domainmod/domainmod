/**
 * /js/scheduler-run-time.js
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
 * The Task Scheduler's run time menus (one in each active daily task's row, see DomainMOD\Scheduler::taskRow()) save as
 * soon as they're changed, by submitting the row's form, just as its Change Time button does, so the button is hidden.
 * It follows js/report-filter-auto-apply.js where the two overlap:
 * - A menu saves when it's changed with the mouse or a touch, or picked from its open list. Arrowing through a closed
 *   menu changes its value at every key press in some browsers, so a change made that way waits until Enter or until
 *   focus leaves the menu.
 * - The keys that open the menu's list (Alt+Down, Alt+Up, F4, and Space) mark it open until the next change, Escape,
 *   Enter, Tab, mouse or touch press, or blur, and a choice made there saves at once.
 * Nothing is sent when the menu shows the time it loaded with. After the reload, focus goes back to the menu that
 * changed, through a one-time signal in sessionStorage (the same page, within a minute). Run Now swaps a task's whole row
 * (htmx), so the menus are found as they're used, and a new row's button is hidden too. Without JavaScript, Change Time
 * saves the time as before. Loaded by admin/scheduler/index.php.
 */
(function () {
    'use strict';

    var storage_key = 'domainmod-run-time-focus';
    var submitting = false;
    // The page's address without index.php, since saving comes back to /admin/scheduler/index.php
    var page_path = window.location.pathname.replace(/index\.php$/, '');
    var menu_selector = 'form.domainmod-task-time select[name="new_hour"]';

    // The rows' Change Time buttons, which the menus' own saving replaces
    var hideButtons = function (root) {
        Array.prototype.forEach.call(root.querySelectorAll('[data-domainmod-run-time-save]'), function (button) {
            button.hidden = true;
        });
    };
    hideButtons(document);
    document.addEventListener('htmx:afterSettle', function (event) {
        var element = event.detail ? event.detail.elt : null;
        if (element && element.querySelectorAll) hideButtons(element.parentNode || element);
    });

    // The time a menu loaded with: the option the page marked as chosen, or the first when none was
    var loaded = function (menu) {
        for (var i = 0; i < menu.options.length; i++) {
            if (menu.options[i].defaultSelected) return menu.options[i].value;
        }
        return menu.options.length ? menu.options[0].value : '';
    };
    var changed = function (menu) {
        return menu.value !== loaded(menu);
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

    // Asks the next page load to put focus back on the menu with the given id
    var saveSignal = function (id) {
        try {
            window.sessionStorage.setItem(storage_key, JSON.stringify({
                path: page_path,
                id: id,
                at: Date.now()
            }));
        } catch (error) {
            // Without storage the time still saves, with focus at the top of the page
        }
    };

    var save = function (menu) {
        if (submitting || !menu.form || !changed(menu)) return;
        // Set only briefly, against a change and a blur sending the form twice, so a submission stopped in the browser
        // doesn't leave the menus unable to save
        submitting = true;
        setTimeout(function () {
            submitting = false;
        }, 3000);
        saveSignal(menu.id);
        menu.form.submit();
    };

    // The keys that change a closed menu's value without opening its list, and the ones that open its list
    var stepping_keys = ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown'];
    var opensList = function (event) {
        return event.key === 'F4' || event.key === ' ' || (event.altKey && (event.key === 'ArrowDown' || event.key === 'ArrowUp'));
    };

    // Each menu's state, kept on the menu itself, so a row that Run Now swaps in starts afresh
    var state = function (menu) {
        if (!menu._domainmod_run_time) menu._domainmod_run_time = {stepped_at: -1, waiting: false, list_open: false};
        return menu._domainmod_run_time;
    };
    var menuFor = function (event) {
        var target = event.target instanceof Element ? event.target : null;
        return target && target.matches(menu_selector) ? target : null;
    };

    document.addEventListener('keydown', function (event) {
        var menu = menuFor(event);
        if (!menu) return;
        var menu_state = state(menu);
        if (opensList(event)) {
            menu_state.stepped_at = -1;
            menu_state.list_open = true;
            return;
        }
        if (event.key === 'Enter') {
            if (menu_state.list_open) {
                // The list's own choice saves through its change event, and once the list has closed, a time that
                // differs from the loaded one saves
                menu_state.list_open = false;
                setTimeout(function () {
                    save(menu);
                }, 0);
                return;
            }
            if (changed(menu)) {
                event.preventDefault();
                save(menu);
            }
            return;
        }
        if (event.key === 'Escape' || event.key === 'Tab') {
            menu_state.list_open = false;
            return;
        }
        if (menu_state.list_open) return;
        if (stepping_keys.indexOf(event.key) !== -1 || event.key.length === 1) menu_state.stepped_at = event.timeStamp;
    });
    // In some browsers (such as Chrome) the keys pressed in the open list never reach the page, but the release of the
    // Enter or Escape that closed it does
    document.addEventListener('keyup', function (event) {
        var menu = menuFor(event);
        if (!menu) return;
        var menu_state = state(menu);
        if (!menu_state.list_open || (event.key !== 'Enter' && event.key !== 'Escape')) return;
        menu_state.list_open = false;
        if (event.key === 'Enter') save(menu);
    });
    document.addEventListener('pointerdown', function (event) {
        var menu = menuFor(event);
        if (!menu) return;
        state(menu).stepped_at = -1;
        state(menu).list_open = false;
    });
    document.addEventListener('change', function (event) {
        var menu = menuFor(event);
        if (!menu) return;
        var menu_state = state(menu);
        if (menu_state.list_open) {
            menu_state.list_open = false;
        } else if (menu_state.stepped_at >= 0 && event.timeStamp - menu_state.stepped_at < 500) {
            // A change straight after a stepping key or a typed letter came from the keyboard on the closed menu
            menu_state.waiting = true;
            return;
        }
        save(menu);
    });
    // Blur doesn't bubble, so the menus' blur is caught on its way down
    document.addEventListener('blur', function (event) {
        var menu = menuFor(event);
        if (!menu) return;
        var menu_state = state(menu);
        menu_state.list_open = false;
        if (menu_state.waiting) {
            menu_state.waiting = false;
            save(menu);
        }
    }, true);

    // A page brought back from the browser's back-forward cache shows each menu's loaded time again, and can save again
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        submitting = false;
        Array.prototype.forEach.call(document.querySelectorAll(menu_selector), function (menu) {
            menu.value = loaded(menu);
            menu._domainmod_run_time = null;
        });
    });

    // Focus back on the menu that changed, after a change saved from here
    var signal = readSignal();
    if (!signal || signal.path !== page_path) return;
    if (typeof signal.at !== 'number' || Date.now() - signal.at > 60000) return;
    var menu = typeof signal.id === 'string' ? document.getElementById(signal.id) : null;
    if (menu && menu.matches(menu_selector)) menu.focus();
})();
