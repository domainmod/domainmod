/*
 * /js/dynadot-secret-notice.js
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

// The Add Registrar Account page's notice about Dynadot's API Secret (DomainMOD\DynadotSecretSuggestion::addNotice())
// shows while the Registrar menu has a registrar that uses Dynadot's API chosen (an option marked data-dynadot). The
// page shows it for the registrar chosen when it loads, so without JavaScript it only follows that first choice.
document.querySelectorAll('[data-dynadot-secret-notice]').forEach(function (notice) {
    var menu = notice.closest('form') ? notice.closest('form').elements.namedItem('new_registrar_id') : null;
    if (!menu || menu.tagName !== 'SELECT') return;
    var follow = function () {
        var chosen = menu.options[menu.selectedIndex];
        notice.hidden = !chosen || chosen.getAttribute('data-dynadot') !== '1';
    };
    menu.addEventListener('change', follow);
    follow();
});
