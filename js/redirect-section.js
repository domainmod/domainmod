/*
 * /js/redirect-section.js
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
 * The Redirect section on Add Domain and Edit Domain (see DomainMOD\RedirectCheck::editFields()). This script:
 * - hides Redirects To and Redirect Type while the "This domain redirects to another address" switch is off (a Save
 *   then stores no redirect, whatever the hidden field holds), apart from a field drawn marked with a mistake,
 * - and shows Edit Domain's Check Now button only once htmx has loaded and bound its form, so there's never a plain
 *   submit that would reload the page and lose unsaved edits.
 * Without JavaScript, both fields stay shown, the switch still decides what's saved, and the scheduled task checks the
 * domain.
 */
(function () {
    'use strict';

    // With keep_marked, when the page is drawn, a field marked with a mistake stays shown even with the switch off (a Save
    // refused because someone else turned the redirect off shows the saved settings, and the message is on Redirects To)
    function syncFields(section, keep_marked) {
        var toggle = section.querySelector('[data-domainmod-redirect-toggle] input[type="checkbox"]');
        var fields = section.querySelector('[data-domainmod-redirect-fields]');
        if (!toggle || !fields) return;
        fields.hidden = !toggle.checked && !(keep_marked && fields.querySelector('.is-invalid'));
    }

    function bindSections(root) {
        root.querySelectorAll('[data-domainmod-redirect-section]').forEach(function (section) {
            if (section.getAttribute('data-domainmod-redirect-bound') === '1') return;
            section.setAttribute('data-domainmod-redirect-bound', '1');
            var toggle = section.querySelector('[data-domainmod-redirect-toggle] input[type="checkbox"]');
            if (toggle) toggle.addEventListener('change', function () { syncFields(section, false); });
            syncFields(section, true);
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        bindSections(document);
    });

    // htmx:load fires once htmx has processed the page (and each swapped part), so the Check Now form is bound by then
    document.addEventListener('htmx:load', function () {
        var check = document.querySelector('[data-domainmod-redirect-check]');
        if (check && document.getElementById('domainmod-redirect-check-form')) check.hidden = false;
    });

    // After Check Now's answer, focus moves to its message, as the Watch List check's does, unless the user has moved on
    // to something else on the page while the check ran (focus still on Check Now, or lost when it was disabled, moves)
    document.addEventListener('htmx:afterSwap', function (event) {
        if (!event.detail || !event.detail.target || event.detail.target.id !== 'domainmod-redirect-result') return;
        var active = document.activeElement;
        var check = document.querySelector('[data-domainmod-redirect-check]');
        if (active && active !== document.body && !(check && check.contains(active))
            && !event.detail.target.contains(active)) return;
        var focus = event.detail.target.querySelector('[role="status"]');
        if (focus) {
            focus.setAttribute('tabindex', '-1');
            focus.focus();
        }
    });
})();
