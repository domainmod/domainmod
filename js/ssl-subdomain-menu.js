/*
 * /js/ssl-subdomain-menu.js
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

// The certificate pages' Subdomain menu (DomainMOD\Subdomains::certificateMenu()): when the Domain menu changes, the
// Subdomain menu goes back to None and lists the new domain's subdomains, fetched from subdomains/for-domain.php. Only
// the latest fetch counts, so a slow answer for an earlier choice never fills the menu. The server checks the pair
// either way. Without JavaScript the menu lists the subdomains of the domain the form was drawn with.
(function () {
    'use strict';

    document.querySelectorAll('select[data-subdomain-menu]').forEach(function (menu) {
        var domainMenu = document.getElementById(menu.getAttribute('data-domain-field'));
        if (!domainMenu) return;
        var latest = 0;

        var fill = function (choices) {
            menu.innerHTML = '';
            var none = document.createElement('option');
            none.value = '0';
            none.textContent = menu.getAttribute('data-none');
            menu.appendChild(none);
            choices.forEach(function (choice) {
                var option = document.createElement('option');
                option.value = String(choice[0]);
                option.textContent = choice[1];
                option.dir = 'auto';
                menu.appendChild(option);
            });
            menu.value = '0';
        };

        // A failed load says so under the menu, so None never stands for a domain whose subdomains weren't read
        var note = document.createElement('div');
        note.className = 'form-text text-danger';
        note.hidden = true;
        note.textContent = menu.getAttribute('data-error');
        menu.insertAdjacentElement('afterend', note);
        var failed = function (request) {
            if (request === latest) note.hidden = false;
        };

        domainMenu.addEventListener('change', function () {
            var request = ++latest;
            note.hidden = true;
            fill([]);
            var domainId = parseInt(domainMenu.value, 10);
            if (!(domainId > 0)) return;
            fetch(menu.getAttribute('data-url') + '?did=' + encodeURIComponent(domainId), {credentials: 'same-origin'})
                .then(function (response) {
                    return response.ok ? response.json() : null;
                })
                .then(function (body) {
                    if (!body || !Array.isArray(body.choices)) return failed(request);
                    if (request === latest) fill(body.choices);
                })
                .catch(function () {
                    failed(request);
                });
        });
    });
}());
