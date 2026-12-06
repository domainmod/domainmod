/*
 * /js/offer-form.js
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
 * The offer form (domains/offer.php, see DomainMOD\DomainOffers::outcomeDate()). The Amount and Currency show only for an
 * Offer, and the Outcome Date only while the outcome isn't Open. Whenever the outcome changes to anything but Open, the
 * Outcome Date is set to today, and the form's drawn outcome and date are set to match, so a date the user then picks
 * (even the one the form was drawn with) is kept. Without JavaScript every field shows, and the server applies the
 * default itself when the field still holds the date the form was drawn with.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.querySelector('[data-domainmod-offer-form]');
        if (!form) return;
        var kind = form.querySelector('select[name="new_kind"]');
        var outcome = form.querySelector('select[name="new_outcome"]');
        var amount = form.querySelector('[data-domainmod-offer-amount]');
        var outcome_box = form.querySelector('[data-domainmod-offer-outcome-date]');
        var outcome_date = form.querySelector('input[name="new_outcome_date"]');
        var drawn_outcome = form.querySelector('input[name="new_drawn_outcome"]');
        var drawn_date = form.querySelector('input[name="new_drawn_outcome_date"]');
        var today = form.getAttribute('data-domainmod-today') || '';
        if (!kind || !outcome || !amount || !outcome_box || !outcome_date || !drawn_outcome || !drawn_date) return;

        var sync = function () {
            amount.hidden = kind.value !== '2';
            outcome_box.hidden = outcome.value === '1';
        };
        kind.addEventListener('change', sync);
        outcome.addEventListener('change', function () {
            if (outcome.value !== '1') {
                if (outcome_date._flatpickr) {
                    outcome_date._flatpickr.setDate(today, false);
                } else {
                    outcome_date.value = today;
                }
                // The calendar keeps typed text until it's told a date was set (see domainmodDatePickerKeepTyped() in
                // _includes/layout/date-picker-footer.inc.php)
                outcome_date.dispatchEvent(new CustomEvent('domainmod-date-set'));
                drawn_outcome.value = outcome.value;
                drawn_date.value = today;
            }
            sync();
        });
        sync();
    });
})();
