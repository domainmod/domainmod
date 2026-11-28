/**
 * /js/scheduler-switch.js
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
 * The Task Scheduler's switches (one in each task's row, see DomainMOD\Scheduler::taskSwitch()) turn a task on or off
 * as soon as they're changed, with a click, a tap, or Space, by submitting the row's form, just as its Enable or Disable
 * button does, so the button is hidden. After the reload, focus goes back to the switch that changed, through a one-time
 * signal in sessionStorage (the same page, within a minute), as js/scheduler-run-time.js does for the run time menus.
 * Run Now swaps a task's whole row (htmx), so the switches are found as they're used, and a new row's button is hidden
 * too. Without JavaScript, the Enable or Disable button sends the form as before. Loaded by admin/scheduler/index.php.
 */
(function () {
    'use strict';

    var storage_key = 'domainmod-task-switch-focus';
    var submitting = false;
    var switch_selector = 'form.domainmod-task-switch input[data-domainmod-task-switch]';
    // The page's address without index.php, since a change comes back to /admin/scheduler/index.php
    var page_path = window.location.pathname.replace(/index\.php$/, '');

    // The rows' Enable and Disable buttons, which the switches replace
    var hideButtons = function (root) {
        Array.prototype.forEach.call(root.querySelectorAll('[data-domainmod-switch-save]'), function (button) {
            button.hidden = true;
        });
    };
    hideButtons(document);
    document.addEventListener('htmx:afterSettle', function (event) {
        var element = event.detail ? event.detail.elt : null;
        if (element && element.querySelectorAll) hideButtons(element.parentNode || element);
    });

    var readSignal = function () {
        try {
            var saved = window.sessionStorage.getItem(storage_key);
            window.sessionStorage.removeItem(storage_key);
            return saved ? JSON.parse(saved) : null;
        } catch (error) {
            return null;
        }
    };

    // Asks the next page load to put focus back on the switch with the given id
    var saveSignal = function (id) {
        try {
            window.sessionStorage.setItem(storage_key, JSON.stringify({
                path: page_path,
                id: id,
                at: Date.now()
            }));
        } catch (error) {
            // Without storage the task still changes, with focus at the top of the page
        }
    };

    document.addEventListener('change', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        if (!target || !target.matches(switch_selector) || !target.form) return;
        // The switch shows the task's state until the page comes back, so a second change can't send the form twice
        if (submitting || target.checked === target.defaultChecked) {
            target.checked = target.defaultChecked;
            return;
        }
        // Set only briefly, so a submission stopped in the browser doesn't leave the switches unable to send
        submitting = true;
        setTimeout(function () {
            submitting = false;
        }, 3000);
        saveSignal(target.id);
        target.form.submit();
    });

    // A page brought back from the browser's back-forward cache shows each switch as the page loaded it, and can send
    // again
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        submitting = false;
        Array.prototype.forEach.call(document.querySelectorAll(switch_selector), function (control) {
            control.checked = control.defaultChecked;
        });
    });

    // Focus back on the switch that changed, after a change sent from here
    var signal = readSignal();
    if (!signal || signal.path !== page_path) return;
    if (typeof signal.at !== 'number' || Date.now() - signal.at > 60000) return;
    var control = typeof signal.id === 'string' ? document.getElementById(signal.id) : null;
    if (control && control.matches('input[role="switch"]')) control.focus();
})();
