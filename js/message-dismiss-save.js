/*
 * /js/message-dismiss-save.js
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
 * Saves a message's dismissal in the background when its close button is pressed, for a message that asks for it with
 * data-domainmod-dismiss-url (such as the Dashboard's Task Scheduler warning, which then stays hidden until sign-out).
 * It sends the message's data-domainmod-dismiss-value and its data-csrf-token, and its data-domainmod-dismiss-kind when it
 * has one (such as the Dashboard's warning about scheduled tasks that keep failing). The message closes as usual whatever
 * happens to the save, and keepalive lets the request carry on if the page is left straight after. A failed save (such
 * as an expired session) leaves the message closed on this page only, and the next page shows it again if it still
 * applies. Without JavaScript, the close button does nothing, as on every message. Loaded at the end of every page in
 * the main layout (_includes/layout/footer.inc.php), after Bootstrap's script.
 */
(function () {
    'use strict';

    document.addEventListener('close.bs.alert', function (event) {
        var alert = event.target;
        var url = alert instanceof Element ? alert.getAttribute('data-domainmod-dismiss-url') : null;
        if (!url || !window.fetch) return;
        var kind = alert.getAttribute('data-domainmod-dismiss-kind');
        window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'csrf_token=' + encodeURIComponent(alert.getAttribute('data-csrf-token') || '') + '&dismiss_value=' +
                encodeURIComponent(alert.getAttribute('data-domainmod-dismiss-value') || '') +
                (kind ? '&dismiss_kind=' + encodeURIComponent(kind) : '')
        }).catch(function () {
            // A failed save leaves the message closed on this page only, and the next page shows it if it still applies
        });
    });
}());
