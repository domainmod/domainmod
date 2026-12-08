/*
 * /js/domain-refresh.js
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
 * The domain edit page's in-place Refresh (see domains/edit.php). Refresh looks the domain up and saves the expiry
 * date, DNS profile, WHOIS privacy, auto renewal, and a note straight away. This script:
 * - asks first when the user has changed one of those fields and not saved, since the refresh replaces them,
 * - locks those fields, the date picker, and Save while the lookup runs (it can take up to 45 seconds),
 * - updates the fields to the saved values from the result, and highlights the ones that changed,
 * - updates the Renewal Decision field (Renew or Drop, see DomainMOD\RenewalDecision) to how it would be drawn now, since
 *   the expiry date it belongs to may have moved, or disables it when the domain's status changed,
 * - and handles the Live DNS section's "Use it" buttons, which pick a suggested DNS profile or IP Address in the form
 *   (the user still saves it).
 * Loaded by domains/edit.php after the date picker's footer. Without JavaScript, Refresh is a normal post.
 *
 * The second part, which runs with or without Refresh, keeps the Renewal Decision's help text ("For the renewal due
 * ...") on the date the choice applies to. A Save stores a new choice for the expiry date it saves, so once the menu
 * differs from how it was drawn, the note names a valid date typed in the Expiry Date field, as the page does when it's
 * drawn again after a failed Save. Otherwise it shows the note the page (or the last Refresh) drew.
 */
(function () {
    'use strict';

    var refresh_form = document.querySelector('form[data-domainmod-refresh]');
    var result_area = document.getElementById('domainmod-refresh-result');
    if (!refresh_form || !result_area) return;

    var refresh_button = refresh_form.querySelector('button[type="submit"]');
    var date_field = document.querySelector('input[name="datepick"]');
    var edit_form = date_field ? date_field.form : null;
    if (!edit_form) return;

    var fields = {
        expiry_date: date_field,
        dns_id: edit_form.querySelector('select[name="new_dns_id"]'),
        privacy: edit_form.querySelector('input[name="new_privacy"]'),
        autorenew: edit_form.querySelector('input[name="new_autorenew"]'),
        notes: edit_form.querySelector('textarea[name="new_notes"]'),
        decision: edit_form.querySelector('select[name="new_renewal_decision"]')
    };

    var currentValue = function (field) {
        if (!field) return '';
        return field.type === 'checkbox' ? (field.checked ? '1' : '0') : field.value;
    };

    // What each field held when the page was drawn (or after the last refresh), to tell an unsaved edit
    var rememberSaved = function (field) {
        if (field) field.setAttribute('data-domainmod-saved', currentValue(field));
    };
    Object.keys(fields).forEach(function (key) {
        rememberSaved(fields[key]);
    });

    // A page shown again after a failed Save holds the user's values, not the saved ones
    var unsaved_marker = document.querySelector('[data-domainmod-refresh-unsaved]');

    var fieldName = function (field) {
        // On phones a date field's id (and so its label) is on the browser's own date input Flatpickr shows in its place
        var labelled = field._flatpickr && field._flatpickr.mobileInput ? field._flatpickr.mobileInput : field;
        var label = labelled.id ? document.querySelector('label[for="' + labelled.id + '"]') : null;
        var name = field.getAttribute('aria-label') || field.name;
        if (label) {
            // The label's own words, without links or hints inside it (such as the notes' "view full notes")
            var copy = label.cloneNode(true);
            Array.prototype.forEach.call(copy.querySelectorAll('a, small, .form-text, .domainmod-css-normal-font-weight'), function (element) {
                element.remove();
            });
            name = copy.textContent;
        }
        // Without the format hint, the required-field star, or the question mark
        return name.replace(/\(.*?\)|\[.*?\]/g, '').replace(/[*?]/g, '').replace(/\s+/g, ' ').trim();
    };

    var editedFields = function () {
        return Object.keys(fields).filter(function (key) {
            var field = fields[key];
            if (!field) return false;
            if (unsaved_marker) return true;
            return currentValue(field) !== field.getAttribute('data-domainmod-saved');
        }).map(function (key) {
            return fieldName(fields[key]);
        });
    };

    var joinNames = function (names) {
        if (window.Intl && Intl.ListFormat) {
            return new Intl.ListFormat(document.documentElement.lang || undefined, {type: 'conjunction'}).format(names);
        }
        return names.join(', ');
    };

    // Ask before replacing unsaved edits
    var confirm_modal = document.getElementById('domainmod-refresh-confirm');
    var pending_request = null;
    if (confirm_modal) {
        confirm_modal.querySelector('[data-domainmod-refresh-anyway]').addEventListener('click', function () {
            var issue = pending_request;
            pending_request = null;
            bootstrap.Modal.getOrCreateInstance(confirm_modal).hide();
            if (issue) issue(true);
        });
        confirm_modal.addEventListener('hidden.bs.modal', function () {
            pending_request = null;
            if (refresh_button) refresh_button.focus();
        });
    }

    refresh_form.addEventListener('htmx:confirm', function (event) {
        var edited = editedFields();
        if (!edited.length || !confirm_modal) return;
        event.preventDefault();
        pending_request = event.detail.issueRequest;
        confirm_modal.querySelector('[data-domainmod-refresh-message]').textContent =
            confirm_modal.getAttribute('data-message').replace('%s', joinNames(edited));
        bootstrap.Modal.getOrCreateInstance(confirm_modal).show();
    });

    // Lock the fields Refresh owns, the date picker, and Save while the lookup runs, and put them back afterwards
    var save_button = edit_form.querySelector('button[type="submit"]');
    var locked = null;
    var lockFields = function () {
        locked = [];
        Object.keys(fields).forEach(function (key) {
            var field = fields[key];
            if (!field) return;
            if (field.tagName === 'TEXTAREA') {
                locked.push([field, 'readOnly', field.readOnly]);
                field.readOnly = true;
            } else {
                locked.push([field, 'disabled', field.disabled]);
                field.disabled = true;
            }
        });
        var picker = date_field._flatpickr;
        if (picker) {
            picker.close();
            locked.push([picker, 'clickOpens', picker.config.clickOpens]);
            picker.set('clickOpens', false);
            if (picker.mobileInput) {
                locked.push([picker.mobileInput, 'disabled', picker.mobileInput.disabled]);
                picker.mobileInput.disabled = true;
            }
        }
        if (save_button) {
            locked.push([save_button, 'disabled', save_button.disabled]);
            save_button.disabled = true;
        }
        edit_form.setAttribute('aria-busy', 'true');
    };
    var unlockFields = function () {
        if (!locked) return;
        locked.forEach(function (item) {
            if (item[1] === 'clickOpens') {
                item[0].set('clickOpens', item[2]);
            } else {
                item[0][item[1]] = item[2];
            }
        });
        locked = null;
        edit_form.removeAttribute('aria-busy');
    };
    refresh_form.addEventListener('htmx:beforeRequest', lockFields);
    // The tooltip stays open after a click or tap (and opens again when the button comes back on under the pointer),
    // where it would cover the result, so it's closed when the lookup starts and again once the result is in
    var hideTooltip = function () {
        var tooltip = refresh_button ? bootstrap.Tooltip.getInstance(refresh_button) : null;
        if (tooltip) tooltip.hide();
    };
    refresh_form.addEventListener('htmx:beforeRequest', hideTooltip);
    result_area.addEventListener('htmx:afterSettle', hideTooltip);
    refresh_form.addEventListener('htmx:afterRequest', unlockFields);
    // A restore or upgrade's 503 message, or a conflict's 409 (plain text, see _includes/restore-gate.inc.php), is shown
    // in the result area.
    // htmx fires htmx:beforeSwap on the target, so it's handled here, and stopped before the page's own handler on the
    // document (in the footer) adds its own alert as well.
    result_area.addEventListener('htmx:beforeSwap', function (event) {
        var xhr = event.detail ? event.detail.xhr : null;
        // Only the gate's own answer (plain text, marked with X-DomainMOD-Refused): another 503 or 409, such as a
        // proxy's page, gets the general message
        if (!xhr || (xhr.status !== 503 && xhr.status !== 409) || !xhr.responseText
            || xhr.getResponseHeader('X-DomainMOD-Refused') !== '1'
            || (xhr.getResponseHeader('Content-Type') || '').indexOf('text/plain') !== 0) return;
        event.detail.shouldSwap = false;
        event.detail.isError = false;
        event.stopPropagation();
        var message = document.createElement('div');
        message.className = 'alert alert-danger py-2 mb-0';
        message.setAttribute('role', 'alert');
        message.textContent = xhr.responseText;
        result_area.replaceChildren(message);
    });

    // Clear a field's mistake (from a failed Save), since it now holds the saved value. On phones, a date field's mistake
    // is also on the browser's own date input that Flatpickr shows in its place (see date-picker-footer.inc.php).
    var clearError = function (field) {
        if (field._flatpickr && field._flatpickr.mobileInput) clearFieldError(field._flatpickr.mobileInput);
        clearFieldError(field);
    };

    var clearFieldError = function (field) {
        field.classList.remove('is-invalid');
        field.removeAttribute('aria-invalid');
        var described = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
        var kept = described.filter(function (id) {
            if (!/-error$/.test(id)) return true;
            var error = document.getElementById(id);
            if (error) error.textContent = '';
            return false;
        });
        if (kept.length) {
            field.setAttribute('aria-describedby', kept.join(' '));
        } else {
            field.removeAttribute('aria-describedby');
        }
    };

    var highlight = function (field) {
        field.classList.remove('domainmod-refreshed');
        void field.offsetWidth;
        field.classList.add('domainmod-refreshed');
        window.setTimeout(function () {
            field.classList.remove('domainmod-refreshed');
        }, 2000);
    };

    var setExpiryDate = function (value) {
        var picker = date_field._flatpickr;
        if (!picker) {
            date_field.value = value;
            return;
        }
        // The picker only allows a range of years, while Refresh saves any valid date, so widen it to fit first
        var date = picker.parseDate(value, 'Y-m-d');
        if (date && picker.config.minDate && date < picker.config.minDate) picker.set('minDate', date);
        if (date && picker.config.maxDate && date > picker.config.maxDate) picker.set('maxDate', date);
        // On phones Flatpickr uses the browser's own date field, whose limits it only sets when it starts
        if (picker.mobileInput) {
            if (picker.config.minDate) picker.mobileInput.min = picker.formatDate(picker.config.minDate, 'Y-m-d');
            if (picker.config.maxDate) picker.mobileInput.max = picker.formatDate(picker.config.maxDate, 'Y-m-d');
        }
        picker.setDate(value, false);
    };

    // Picks an option in one of the form's menus, adding it first when the menu doesn't have it (a profile or asset
    // added after the page loaded)
    var setMenuOption = function (select, id, name) {
        var value = String(id);
        var exists = Array.prototype.some.call(select.options, function (option) {
            return option.value === value;
        });
        if (!exists) select.add(new Option(name, value));
        select.value = value;
    };

    var setDnsProfile = function (id, name) {
        setMenuOption(fields.dns_id, id, name);
    };

    // The Live DNS section's "Use it" buttons set the DNS Profile or IP Address menu and mark it as changed, so the
    // user still clicks Save. One listener on the document, so buttons in a section a refresh replaced keep working.
    // Nothing happens while a refresh is running and has the fields locked.
    var use_menus = ['new_dns_id', 'new_ip_id'];
    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-domainmod-use-menu]') : null;
        if (!button) return;
        event.preventDefault();
        if (locked) return;
        var menu = button.getAttribute('data-domainmod-use-menu');
        if (use_menus.indexOf(menu) === -1) return;
        var select = edit_form.querySelector('select[name="' + menu + '"]');
        if (!select) return;
        setMenuOption(select, button.getAttribute('data-domainmod-use-id'), button.getAttribute('data-domainmod-use-name') || '');
        select.dispatchEvent(new Event('change', { bubbles: true }));
        highlight(select);
        select.focus();
    });

    result_area.addEventListener('htmx:afterSwap', function () {
        var data_element = document.getElementById('domainmod-refresh-data');
        if (!data_element) return;

        var values;
        try {
            values = JSON.parse(data_element.getAttribute('data-values'));
        } catch (error) {
            return;
        }
        var changed = values.changed || [];

        // Fields locked during the lookup come back first, so the new values aren't overwritten on unlock
        unlockFields();

        Object.keys(fields).forEach(function (key) {
            var field = fields[key];
            if (!field || !(key in values) || key === 'decision') return;
            var wanted = key === 'privacy' || key === 'autorenew' ? (values[key] ? '1' : '0') : String(values[key]);
            var differs = currentValue(field) !== wanted;
            if (changed.indexOf(key) === -1 && !differs) return;

            if (key === 'expiry_date') {
                setExpiryDate(values.expiry_date);
            } else if (key === 'dns_id') {
                setDnsProfile(values.dns_id, values.dns_name || '');
            } else if (key === 'privacy' || key === 'autorenew') {
                field.checked = values[key] === 1;
            } else {
                field.value = values.notes;
            }

            // Read back from the control itself (a textarea turns CRLF into LF), so a later check doesn't see an edit
            rememberSaved(field);
            clearError(field);
            if (changed.indexOf(key) !== -1) highlight(field);
        });

        if ('decision' in values) updateDecision(values.decision);

        if (unsaved_marker) {
            unsaved_marker.remove();
            unsaved_marker = null;
        }
    });

    /*
     * The Renewal Decision field, updated in place from the Refresh answer: the menu stays (its options, value, and
     * enabled state are set), its help text, "Last time" note, and warnings are replaced (the server escapes them), and
     * the hidden values it was drawn with take the new ones, so a choice made after Refresh applies to the date it shows.
     * When the field would change form (a domain another tab closed, or reopened), the menu is disabled with a note to
     * reload instead.
     */
    var updateDecision = function (data) {
        var wrapper = edit_form.querySelector('[data-domainmod-decision-field]');
        if (!wrapper || !data) return;
        var select = fields.decision;
        if ((data.form === 'select') !== Boolean(select)) {
            if (select) select.disabled = true;
            var status = wrapper.querySelector('[data-domainmod-decision-status]');
            if (!status) {
                status = document.createElement('div');
                status.className = 'small text-body-secondary';
                status.setAttribute('role', 'status');
                status.setAttribute('data-domainmod-decision-status', '');
                wrapper.appendChild(status);
            }
            status.textContent = data.status_changed;
            status.hidden = false;
            // The disabled menu's note goes back to the drawn choice's (see the second part, below)
            wrapper.dispatchEvent(new CustomEvent('domainmod:decision-updated'));
            return;
        }
        // A notice from an earlier Refresh, when the domain's status changed back since
        var notice = wrapper.querySelector('[data-domainmod-decision-status]');
        if (notice) notice.hidden = true;
        if (!select) return;
        var differs = select.value !== String(data.value);
        select.replaceChildren();
        data.options.forEach(function (option) {
            // Each option takes its direction from its own text, as the page draws them
            var element = new Option(option[1], option[0]);
            element.dir = 'auto';
            select.add(element);
        });
        select.value = String(data.value);
        select.disabled = Boolean(data.disabled);
        var note = wrapper.querySelector('[data-domainmod-decision-note]');
        if (note) note.textContent = data.note;
        var extra = wrapper.querySelector('[data-domainmod-decision-extra]');
        if (extra) extra.innerHTML = data.extra;
        var drawn = edit_form.querySelector('input[name="new_renewal_decision_drawn"]');
        if (drawn) drawn.value = String(data.value);
        var drawn_expiry = edit_form.querySelector('input[name="new_renewal_decision_expiry_drawn"]');
        if (drawn_expiry) drawn_expiry.value = data.expiry;
        rememberSaved(select);
        clearError(select);
        if (differs) highlight(select);
        // The note the Refresh drew is the one to fall back on now (see the second part, below)
        wrapper.dispatchEvent(new CustomEvent('domainmod:decision-updated', {detail: {note: data.note}}));
    };
})();

(function () {
    'use strict';

    var date_field = document.querySelector('input[name="datepick"]');
    var edit_form = date_field ? date_field.form : null;
    var select = edit_form ? edit_form.querySelector('select[name="new_renewal_decision"]') : null;
    var note = edit_form ? edit_form.querySelector('[data-domainmod-decision-note-template]') : null;
    var drawn = edit_form ? edit_form.querySelector('input[name="new_renewal_decision_drawn"]') : null;
    if (!select || !note || !drawn) return;
    var wrapper = note.closest('[data-domainmod-decision-field]');

    var template = note.getAttribute('data-domainmod-decision-note-template');
    var marker = note.getAttribute('data-domainmod-decision-note-date');
    var not_set = note.getAttribute('data-domainmod-decision-not-set');
    // The note for the choice as drawn, which differs from the note shown when a failed Save drew a new choice's note
    var drawn_note = note.hasAttribute('data-domainmod-decision-drawn-note')
        ? note.getAttribute('data-domainmod-decision-drawn-note') : note.textContent;

    // A real date in YYYY-MM-DD form after the empty date, as the Save accepts one for a decision
    var setDate = function (value) {
        var parts = /^([0-9]{4})-([0-9]{2})-([0-9]{2})$/.exec(value);
        if (!parts || value <= not_set) return false;
        var date = new Date(Date.UTC(Number(parts[1]), Number(parts[2]) - 1, Number(parts[3])));
        return date.getUTCFullYear() === Number(parts[1]) && date.getUTCMonth() === Number(parts[2]) - 1
            && date.getUTCDate() === Number(parts[3]);
    };

    var update = function () {
        var typed = date_field.value.trim();
        var pending = select.value !== drawn.value && !select.disabled && setDate(typed);
        var text = pending ? template.split(marker).join(typed) : drawn_note;
        if (note.textContent !== text) note.textContent = text;
        // The saved decision's "Last time" note and warnings don't describe a new choice, so they're hidden beside one,
        // as the page leaves them out when it's drawn again with one (a Refresh redraws them, so they're found each time)
        var extra = wrapper ? wrapper.querySelector('[data-domainmod-decision-extra]') : null;
        if (extra) extra.hidden = pending;
    };

    // Flatpickr sends change when a date is picked, and typing sends input
    date_field.addEventListener('input', update);
    date_field.addEventListener('change', update);
    select.addEventListener('change', update);
    if (wrapper) {
        // A Refresh that redrew the menu sends its note, and one that disabled it sends none, so the note it was drawn
        // with shows
        wrapper.addEventListener('domainmod:decision-updated', function (event) {
            if (event.detail && typeof event.detail.note === 'string') drawn_note = event.detail.note;
            update();
        });
    }
    // Once now too, since Flatpickr (started just before this) can change the date it was drawn with, such as an
    // impossible 2027-02-30 a failed Save kept, which it turns into 2027-03-02, so the note names the date Save would send
    update();
})();
