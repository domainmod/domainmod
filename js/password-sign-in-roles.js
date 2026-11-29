/**
 * /js/password-sign-in-roles.js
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
 * Edit User's Password Sign-In switch: turning it on for a user who doesn't have it sets the Admin Privileges and
 * Read-Only User switches to not an administrator and read-only, the roles the save gives that user unless others are
 * chosen, so the administrator sees them and can choose others before saving. The form's password_sign_in_roles_shown
 * field then tells admin/users/edit.php that the submitted roles are the ones chosen. Turning the switch back off puts
 * the role switches back as they were, or, when the form came back after a save that wasn't made, as the form was first
 * opened with them (its baselines), so cancelling never changes the user's roles. Without JavaScript, the save works the
 * roles out itself. Loaded by admin/users/edit.php.
 */
(function () {
    'use strict';

    // Only for a user who doesn't have password sign-in yet, by the value the form was opened with (the switch itself
    // can show it on, when the form comes back after a save that wasn't made)
    var control = document.getElementById('new_password_sign_in');
    if (!control || !control.form) return;
    var form = control.form;
    var baseline = form.elements.base_password_sign_in;
    if (!baseline || baseline.value !== '0') return;
    var marker = form.elements.password_sign_in_roles_shown;
    var admin = document.getElementById('new_is_admin');
    var read_only = document.getElementById('new_read_only');
    if (!marker) return;

    // The role switches as they were before Password Sign-In was turned on
    var saved = null;

    control.addEventListener('change', function () {
        if (control.checked) {
            saved = {
                admin: admin ? admin.checked : null,
                read_only: read_only ? read_only.checked : null
            };
            if (admin && admin.type === 'checkbox') admin.checked = false;
            if (read_only && read_only.type === 'checkbox') read_only.checked = true;
            marker.value = '1';
        } else {
            if (!saved) {
                var base_admin = form.elements.base_is_admin;
                var base_read_only = form.elements.base_read_only;
                saved = {
                    admin: base_admin && base_admin.value !== '' ? base_admin.value === '1' : null,
                    read_only: base_read_only && base_read_only.value !== '' ? base_read_only.value === '1' : null
                };
            }
            if (admin && admin.type === 'checkbox' && saved.admin !== null) admin.checked = saved.admin;
            if (read_only && read_only.type === 'checkbox' && saved.read_only !== null) read_only.checked = saved.read_only;
            saved = null;
            marker.value = '0';
        }
    });
})();
