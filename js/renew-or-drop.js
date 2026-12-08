/*
 * /js/renew-or-drop.js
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
 * Renew or Drop's decision buttons (see domains/renew-or-drop.php). The page draws no buttons, so a long list stays
 * quick to open: the table's drawCallback calls domainmodRenewOrDropButtons() with the table's API, and each row
 * DataTables shows gets its buttons the first time it's drawn, from its Decision cell's data-domainmod-* attributes:
 * the domain and the expiry date its row was drawn with (data-domainmod-decide), the choice pressed now
 * (data-domainmod-pressed, empty when none is), and whether it can be marked Expired (data-domainmod-expire). There are
 * two buttons, Renew and Drop, and they take the place of the decision's bold label (data-domainmod-state). Neither is
 * pressed for an Undecided domain or a Date Moved Since Drop one (whose small note stays), and pressing the chosen one
 * again makes the domain Undecided. A button puts its choice in
 * the page's one form (#rod-decide, with the security token and the restore generation) and sends it, so the post is the
 * one the page has always handled. Without JavaScript, each row that would have buttons links to its Edit Domain page
 * instead.
 */
function domainmodRenewOrDropButtons(api) {
    'use strict';

    var form = document.getElementById('rod-decide');
    if (!form) return;
    var labels = JSON.parse(form.getAttribute('data-domainmod-labels') || '{}');
    // The choices in the order they're shown, each with its colour (an outline until it's pressed) and icon. Pressing the
    // chosen one again sends Undecided (0).
    var choices = [['1', labels.renew, 'success', 'bi-check-lg'], ['2', labels.drop, 'danger', 'bi-x-lg']];

    // A translated template filled in by placeholder, as js/charts.js fills its own: %s takes the next value, %1$s its
    // own, and %% is a percent sign, so a translation that numbers its placeholder still works
    var fill = function (template, values) {
        var next = 0;
        return String(template).replace(/%(?:(\d+)\$)?([s%])/g, function (match, number, kind) {
            if (kind === '%') return '%';
            var index = number ? Number(number) - 1 : next++;
            return values[index] === undefined ? '' : values[index];
        });
    };

    // A button with its icon, its text, and the domain for screen readers, such as "Renew (example.com)"
    var button = function (choice, text, icon_class, name, classes, pressed) {
        var element = document.createElement('button');
        element.type = 'button';
        element.className = classes;
        element.setAttribute('data-domainmod-choice', choice);
        if (pressed !== null) element.setAttribute('aria-pressed', pressed ? 'true' : 'false');
        var icon = document.createElement('i');
        icon.className = 'bi ' + icon_class;
        icon.setAttribute('aria-hidden', 'true');
        var hidden = document.createElement('span');
        hidden.className = 'visually-hidden';
        hidden.textContent = ' (' + name + ')';
        element.append(icon, ' ' + text, hidden);
        return element;
    };

    api.rows({page: 'current'}).nodes().toArray().forEach(function (row) {
        var cell = row.querySelector('td[data-domainmod-decide]');
        if (!cell || cell.querySelector('[data-domainmod-choice]')) return;
        var decide = cell.getAttribute('data-domainmod-decide');
        var pressed = cell.getAttribute('data-domainmod-pressed');
        // The domain's name, without the For Sale badge that can follow it in its cell
        var name_box = row.cells[0] ? (row.cells[0].querySelector('bdi') || row.cells[0]) : null;
        var name = name_box ? name_box.textContent.trim() : '';

        var group = document.createElement('div');
        group.className = 'domainmod-decision-toggle d-flex flex-wrap gap-2 mb-1';
        group.setAttribute('role', 'group');
        group.setAttribute('aria-label', fill(labels.group || '', [name]));
        choices.forEach(function (choice) {
            var on = choice[0] === pressed;
            group.appendChild(button('decide:' + decide + ':' + (on ? '0' : choice[0]), choice[1], choice[3], name,
                'btn btn-sm ' + (on ? 'btn-' : 'btn-outline-') + choice[2], on));
        });
        // The buttons open the cell, in place of the bold label
        var label = cell.querySelector('[data-domainmod-state]');
        if (label) label.remove();
        cell.insertBefore(group, cell.firstChild);

        if (cell.hasAttribute('data-domainmod-expire')) {
            var expire = button('expire:' + decide, labels.expire, 'bi-x-octagon', name, 'btn btn-sm btn-outline-danger', null);
            var expire_box = document.createElement('div');
            expire_box.className = 'mt-1';
            expire_box.appendChild(expire);
            cell.appendChild(expire_box);
        }
    });

    // One listener for the whole table: a pressed button sends its choice through the form
    if (form.hasAttribute('data-domainmod-ready')) return;
    form.setAttribute('data-domainmod-ready', '');
    api.table().node().addEventListener('click', function (event) {
        var pressed_button = event.target.closest('button[data-domainmod-choice]');
        if (!pressed_button) return;
        form.elements.namedItem('choice').value = pressed_button.getAttribute('data-domainmod-choice');
        form.submit();
    });
}
