/*
 * /js/for-sale-section.js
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
 * The For Sale section on Add Domain and Edit Domain (see DomainMOD\DomainInvesting::editFields()). While the "This
 * domain is for sale" switch is off, this script greys the prices and listings and shows the note that they're kept
 * (a Save still saves them). Typing a Listing URL ticks its marketplace, since a URL is only saved with its box ticked
 * (unticking keeps the URL in the field, so a listing can still be removed). Without JavaScript, the page shows them as
 * they were drawn, and the switch still decides whether the domain is for sale.
 *
 * A Save sends only the Listing URLs it reads, the ticked marketplaces' ones that aren't blank (a ticked marketplace
 * without one is saved with no URL either way, and blank means only the characters PHP's trim() removes), so a site with very many marketplaces doesn't reach PHP's
 * max_input_vars with empty fields and lose the end of the form.
 */
(function () {
    'use strict';

    function sync(section) {
        var toggle = section.querySelector('[data-domainmod-for-sale-toggle] input[type="checkbox"]');
        var fields = section.querySelector('[data-domainmod-for-sale-fields]');
        var note = section.querySelector('[data-domainmod-for-sale-note]');
        if (!toggle || !fields) return;
        fields.classList.toggle('domainmod-for-sale-off', !toggle.checked);
        if (note) note.hidden = toggle.checked;
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-domainmod-for-sale-section]').forEach(function (section) {
            var toggle = section.querySelector('[data-domainmod-for-sale-toggle] input[type="checkbox"]');
            if (toggle) toggle.addEventListener('change', function () { sync(section); });
            section.querySelectorAll('input[id^="new_listing_url_"]').forEach(function (url) {
                url.addEventListener('input', function () {
                    var box = document.getElementById('new_listed_' + url.id.slice('new_listing_url_'.length));
                    if (box && url.value.trim() !== '') box.checked = true;
                });
            });
            var form = section.closest('form');
            if (form) {
                form.addEventListener('formdata', function (event) {
                    section.querySelectorAll('input[id^="new_listing_url_"]').forEach(function (url) {
                        var box = document.getElementById('new_listed_' + url.id.slice('new_listing_url_'.length));
                        if (!box || !box.checked || /^[ \t\n\r\0\x0B]*$/.test(url.value)) event.formData.delete(url.name);
                    });
                });
            }
            sync(section);
        });
    });
})();
