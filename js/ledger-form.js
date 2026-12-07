/*
 * /js/ledger-form.js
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
 * The Profit and Loss entry form (domains/ledger.php, see DomainMOD\DomainLedger::checked()). Each field shows only for
 * the types that use it: Method for a Purchase, Years for a Renewal, a Transfer, or a Hand Registered Purchase,
 * Marketplace for a Purchase, Sale, or Sale Fee, and Sale Of for a Sale. The booked amount shows only while the currency
 * paid isn't the booked currency. Without JavaScript every field shows, and the server ignores the ones a type doesn't
 * use.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.querySelector('[data-domainmod-ledger-form]');
        if (!form) return;
        var type = form.querySelector('select[name="new_type"]');
        var method = form.querySelector('select[name="new_method"]');
        var currency = form.querySelector('select[name="new_currency_id"]');
        var booked_currency = form.getAttribute('data-domainmod-booked-currency') || '';
        if (!type || !method || !currency) return;
        var box = function (name) {
            return form.querySelector('[data-domainmod-ledger-' + name + ']');
        };

        var sync = function () {
            var t = type.value;
            var show = {
                'method': t === '1',
                'years': t === '2' || t === '3' || (t === '1' && method.value === '1'),
                'marketplace': t === '1' || t === '5' || t === '6',
                'sale-of': t === '5',
                'booked': currency.value !== booked_currency
            };
            Object.keys(show).forEach(function (name) {
                var element = box(name);
                if (element) element.hidden = !show[name];
            });
        };
        type.addEventListener('change', sync);
        method.addEventListener('change', sync);
        currency.addEventListener('change', sync);
        sync();
    });
})();
