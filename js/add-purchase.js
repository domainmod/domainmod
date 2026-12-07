/*
 * /js/add-purchase.js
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
 * Add Domain's Purchase block (domains/add.php, see DomainMOD\DomainLedger::purchaseBlockHtml()): its fields open while
 * "Record a Purchase" is ticked, Years and "Use the Registrar's Registration Fee" show only for Hand Registered, the
 * Marketplace for every other method, and the Amount and Currency unless the registration fee is used. Without
 * JavaScript every field shows, and the server ignores the ones the method doesn't use.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var block = document.querySelector('[data-domainmod-purchase]');
        if (!block) return;
        var tick = block.querySelector('input[name="new_purchase_record"]');
        var method = block.querySelector('select[name="new_purchase_method"]');
        var use_fee = block.querySelector('input[name="new_purchase_use_fee"]');
        var fields = block.querySelector('[data-domainmod-purchase-fields]');
        var hand = block.querySelector('[data-domainmod-purchase-hand]');
        var market = block.querySelector('[data-domainmod-purchase-market]');
        var typed = block.querySelector('[data-domainmod-purchase-typed]');
        if (!tick || !method || !fields) return;

        var sync = function () {
            var is_hand = method.value === '1';
            fields.hidden = !tick.checked;
            if (hand) hand.hidden = !is_hand;
            if (market) market.hidden = is_hand;
            if (typed) typed.hidden = is_hand && use_fee && use_fee.checked;
        };
        [tick, method, use_fee].forEach(function (element) {
            if (element) element.addEventListener('change', sync);
        });
        sync();
    });
})();
