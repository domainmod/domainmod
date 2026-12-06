<?php
/**
 * /admin/users/index.php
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
?>
<?php
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-users-main.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$pdo = $deeb->cnxx;

$export_data = (int) ($_GET['export_data'] ?? 0);

// Whether each user has two-factor sign-in on, once the database has the column
$two_factor = new DomainMOD\TwoFactor();
$two_factor_available = $two_factor->isAvailableNow();
$two_factor_column = $two_factor_available ? "u.two_factor_secret != '' AS two_factor_on" : "'0' AS two_factor_on";

// Whether each user has a calendar feed and when it was last used, once the database has the feature (see
// DomainMOD\CalendarFeed)
$calendar_available = DomainMOD\CalendarFeed::isAvailable($pdo);
$calendar_feeds = $calendar_available ? DomainMOD\CalendarFeed::lastUsedByUser($pdo) : array();
$calendar_text = function ($user_id) use ($calendar_feeds, $time) {
    if (!array_key_exists((int) $user_id, $calendar_feeds)) return array(_('Off'), '');
    return array(_('On'), $time->toUserTimezone($calendar_feeds[(int) $user_id], 'Y-m-d H:i', _('Never')));
};

$result = $pdo->query("
    SELECT u.id, u.first_name, u.last_name, u.username, u.email_address, u.admin, u.read_only, u.active, u.number_of_logins, u.last_login, u.creation_type_id, u.created_by, u.insert_time, u.update_time, us.default_language, us.default_currency, us.default_timezone, " . $two_factor_column . "
    FROM users AS u, user_settings AS us
    WHERE u.id = us.user_id
    ORDER BY u.first_name, u.last_name, u.username, u.email_address")->fetchAll();

if ($export_data === 1) {

    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export_file = $export->openFile(_('user_list'), strtotime($time->stamp()));

    $row_contents = array($page_title);
    $export->writeRow($export_file, $row_contents);

    $export->writeBlankRow($export_file);

    $row_contents = array(
        _('Status'),
        _('First Name'),
        _('Last Name'),
        _('Username'),
        _('Email Address'),
        _('Admin') . '?',
        _('Read-Only') . '?',
        _('MFA'),
    );
    if ($calendar_available) array_push($row_contents, _('Calendar Feed'), _('Calendar Feed Last Used'));
    array_push($row_contents,
        _('Default Language'),
        _('Default Currency'),
        _('Default Timezone'),
        _('Number of Logins'),
        _('Last Login'),
        _('Creation Type'),
        _('Created By'),
        _('Inserted'),
        _('Updated')
    );
    $export->writeRow($export_file, $row_contents);

    if ($result) {

        foreach ($result as $row) {

            if ($row->admin == '1') {

                $is_admin = '1';

            } else {

                $is_admin = '0';

            }

            if ($row->read_only == '1') {

                $is_read_only = '1';

            } else {

                $is_read_only = '0';

            }

            if ($row->active == '1') {

                $status = _('Active');

            } else {

                $status = _('Inactive');

            }

            $creation_type = $system->getCreationType($row->creation_type_id);

            if ($row->created_by == '0') {
                $created_by = _('Unknown');
            } else {
                $user = new DomainMOD\User();
                $created_by = $user->getFullName($row->created_by);
            }

            $row_contents = array(
                $status,
                $row->first_name,
                $row->last_name,
                $row->username,
                $row->email_address,
                $is_admin,
                $is_read_only,
                $row->two_factor_on == '1' ? _('On') : _('Off'),
            );
            if ($calendar_available) array_push($row_contents, ...$calendar_text($row->id));
            array_push($row_contents,
                $row->default_language,
                $row->default_currency,
                $row->default_timezone,
                $row->number_of_logins,
                $time->toUserTimezone($row->last_login),
                $creation_type,
                $created_by,
                $time->toUserTimezone($row->insert_time),
                $time->toUserTimezone($row->update_time)
            );
            $export->writeRow($export_file, $row_contents);

        }

    }

    $export->closeFile($export_file);

}
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<div class="domainmod-intro"><?php echo sprintf(_('Below is a list of all users that have access to %s.'), SOFTWARE_TITLE); ?></div>
<BR>
<?php
// The page's actions, drawn in the page header (see Layout::renderPageActions())
$layout->setPageAddAction(_('Add User'), 'add.php');
$layout->addPageAction(_('Export'), 'index.php?export_data=1', 'bi-download');

if ($result) { ?>

    <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('Users'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('User'); ?></th>
            <th><?php echo _('Username'); ?></th>
            <th><?php echo _('Email'); ?></th><?php
            if ($two_factor_available) { ?>
            <th><?php echo _('MFA'); ?></th><?php
            }
            if ($calendar_available) { ?>
            <th><?php echo _('Calendar Feed'); ?></th><?php
            } ?>
        </tr>
        </thead>
        <tbody><?php

        foreach ($result as $row) { ?>

            <tr>
            <td>
                <a href="edit.php?uid=<?php echo $row->id; ?>"><?php echo $row->first_name; ?> <?php echo $row->last_name; ?></a><?php
                // An admin and a read-only user get an icon, with its meaning in the tooltip and as hidden text (so the
                // list can be searched for it), and an inactive user a grey badge
                if ($row->admin == '1') echo ' ' . $layout->statusBadge(htmlspecialchars(_('Admin'), ENT_QUOTES, 'UTF-8'), _('Admin'), 'primary', 'bi-shield-fill');
                if ($row->read_only == '1') echo ' ' . $layout->statusBadge(htmlspecialchars(_('Read-Only'), ENT_QUOTES, 'UTF-8'), _('Read-Only'), 'muted', 'bi-eye-fill');
                if ($row->active != '1') { ?> <span class="badge text-bg-secondary"><?php echo _('Inactive'); ?></span><?php } ?>
            </td>
            <td>
                <a href="edit.php?uid=<?php echo $row->id; ?>"><?php echo $row->username; ?></a>
            </td>
            <td>
                <a href="edit.php?uid=<?php echo $row->id; ?>"><?php echo $row->email_address; ?></a>
            </td><?php
            if ($two_factor_available) { ?>
            <td><?php echo $row->two_factor_on == '1' ? _('On') : _('Off'); ?></td><?php
            }
            if ($calendar_available) {
                list($calendar_state, $calendar_used) = $calendar_text($row->id); ?>
            <td><?php echo htmlspecialchars($calendar_state, ENT_QUOTES, 'UTF-8');
                if ($calendar_used !== '') { ?><br><span class="small text-body-secondary"><?php echo sprintf(_('Last Used: %s'), $layout->ltr($calendar_used)); ?></span><?php } ?></td><?php
            } ?>
            </tr><?php

        } ?>

        </tbody>
    </table>
    </div><?php

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
