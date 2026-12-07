/*
 * /js/ledger-sale.js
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
 * Edit Domain's Profit and Loss status fields (domains/edit.php, see DomainMOD\DomainLedger::saleBlockHtml()): the
 * Status Date shows while the chosen status is Sold or Expired, and the Sale block while Sold is chosen for a domain
 * that isn't Sold yet. In the block, the booked amounts show only while its currency isn't the booked currency. Without
 * JavaScript everything shows, and the server books a sale only when Sold is chosen.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var fields = document.querySelector('[data-domainmod-status-fields]');
        var status = document.querySelector('select[name="new_active"]');
        if (!fields || !status) return;
        var stored = fields.getAttribute('data-domainmod-stored-active') || '';
        var date_box = fields.querySelector('[data-domainmod-status-date]');
        var block = fields.querySelector('[data-domainmod-sale-block]');
        var currency = block ? block.querySelector('select[name="new_sale_price_currency_id"]') : null;
        var booked = block ? block.querySelector('[data-domainmod-sale-booked]') : null;
        var booked_currency = block ? (block.getAttribute('data-domainmod-booked-currency') || '') : '';

        var sync = function () {
            if (date_box) date_box.hidden = status.value !== '10' && status.value !== '0';
            if (block) {
                block.hidden = !(status.value === '10' && stored !== '10');
                // A hidden block posts nothing, so choosing another status after opening it books no sale
                block.querySelectorAll('input, select').forEach(function (element) {
                    element.disabled = block.hidden;
                });
            }
            if (booked && currency) booked.hidden = currency.value === booked_currency;
        };
        status.addEventListener('change', sync);
        if (currency) currency.addEventListener('change', sync);
        sync();
    });
})();
