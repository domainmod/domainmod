<?php
/**
 * /admin/sign-in-log/index.php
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
//@formatter:off
?>
<?php //@formatter:off
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();
$date = new DomainMOD\Date();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$time = new DomainMOD\Time();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-sign-in-log.inc.php';

header('Cache-Control: no-store');

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
// The live role (System::authFlags()), never the session's cached flag
$system->checkAdminUser($system->authFlags()['admin']);
$pdo = $deeb->cnxx;

/*
 * The Sign-In Log (see DomainMOD\SignInLog): sign-ins, failed sign-ins, sign-outs, ended sessions, and password resets,
 * newest first, for administrators only, read-only administrators included. There's no way to clear it (retention
 * removes old entries, System Settings -> Sign-In Log), no search box, and no IP address filter, so addresses never go
 * into an address bar. The bootstrap's restore gate holds the shared restore lock until the request ends.
 */

// The filter panel posts its form here, and the page moves to the address of the filters it chose, so the filters
// always live in the address (as the data endpoint and the export read them)
if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    // Dates are a custom range when Custom Range is chosen, or when they're new, and are dropped when another preset is
    // chosen (as on the Change History)
    $post = $_POST;
    $posted_dates = is_string($post['daterange'] ?? null) ? trim($post['daterange']) : '';
    $previous_dates = is_string($post['daterange_was'] ?? null) ? trim($post['daterange_was']) : '';
    if (($post['range'] ?? '') === 'custom' || ($posted_dates !== '' && $posted_dates !== $previous_dates)) {
        $post['range'] = 'custom';
    } else {
        $post['daterange'] = '';
    }
    $posted = DomainMOD\SignInLogList::normalizeState($post);
    if ($posted['range_invalid']) {
        $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('The date range you entered is invalid.') . '<BR>';
    }
    $query = array();
    foreach (array('event', 'user', 'daterange') as $key) {
        if ($posted[$key] !== '' && $posted[$key] !== 0) $query[$key] = $posted[$key];
    }
    if ($posted['range'] !== DomainMOD\ChangeHistoryList::DEFAULT_RANGE) $query['range'] = $posted['range'];
    if (($query['daterange'] ?? '') !== '') $query['range'] = 'custom';
    header('Location: ' . WEB_ROOT . '/admin/sign-in-log/' . ($query ? '?' . http_build_query($query) : ''));
    exit;

}

$state = DomainMOD\SignInLogList::normalizeState($_GET);
$expand = (int) ($_GET['expand'] ?? 0);
$export_data = (int) ($_GET['export_data'] ?? 0);
list($start_date, $end_date) = $date->splitAndCheckRange($sanitize->text($state['daterange']));
if ($state['range_invalid']) {
    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('The date range you entered is invalid.') . '<BR>';
}
$start_date = $start_date === 'YYYY-MM-DD' ? '' : $start_date;
$end_date = $end_date === 'YYYY-MM-DD' ? '' : $end_date;
$zone = $_SESSION['s_default_timezone'] ?? 'UTC';
list($from_time, $to_time) = DomainMOD\ChangeHistoryList::rangeTimes($state['range'], $zone, $start_date, $end_date);

$log_available = !DomainMOD\SignInLog::isOff() && DomainMOD\SignInLog::isAvailable($pdo);
$log_list = new DomainMOD\SignInLogList($pdo, $zone);
$filter = $log_available ? $log_list->filterParts($state, $from_time, $to_time) : array('sql' => ' AND 1 = 0', 'params' => array());

$range_names = array('today' => _('Today'), '7' => _('Last 7 Days'), '30' => _('Last 30 Days'), '90' => _('Last 90 Days'),
    'all' => _('All Time'), 'custom' => _('Custom Range'));

if ($export_data === 1 && $log_available) {

    $back_url = 'index.php?' . http_build_query(array_diff_key($_GET, array_flip(array('export_data'))));

    // A streamed export (see Export::begin()), read and written in chunks inside one snapshot, always in the list's
    // default order (newest first), whatever column the list is sorted by
    $export = new DomainMOD\Export();
    $export->begin($back_url);

    try {

        $export->startSnapshot($log_list);
        $total_rows = $log_list->count($filter['sql'], $filter['params']);
        $export_file = $export->openStream(_('sign_in_log'), strtotime($time->stamp()));

        $export->writeRow($export_file, array(_('Sign-In Log Export')));
        $export->writeBlankRow($export_file);
        $export->writeRow($export_file, array_map(function ($column) {
            return $column['name'];
        }, DomainMOD\SignInLogList::columns()));
        $export->chunkWritten();

        foreach ($log_list->exportChunks($filter['sql'], $filter['params']) as $chunk) {
            foreach ($chunk as $row) {
                $export->writeDataRow($export_file, $log_list->exportCells($export, $row));
            }
            $export->chunkWritten();
        }

        $export->finish($total_rows);

    } catch (Throwable $e) {

        $export->fail($e);

    }

}

// The User filter's menu: every user, plus Unknown Username and No Account. Usernames are stored HTML-escaped, which
// is how the menu's options print them (as the Change History's By menu does).
$user_rows = $pdo->query("SELECT id, username FROM users ORDER BY username, id")->fetchAll();

$web_root = WEB_ROOT;
$filter_toolbar = new DomainMOD\FilterToolbar('sign-in-log-filters', $web_root . '/admin/sign-in-log/', $web_root . '/admin/sign-in-log/');
if ($state['event'] !== '') {
    $filter_toolbar->addFilter('event', $state['event'], '', DomainMOD\SignInLog::eventLabels()[$state['event']], _('Event'));
}
if ($state['user'] === DomainMOD\SignInLogList::USER_UNKNOWN) {
    $filter_toolbar->addFilter('user', $state['user'], '', _('Unknown Username'), _('User'));
} elseif ($state['user'] === DomainMOD\SignInLogList::USER_NONE) {
    $filter_toolbar->addFilter('user', $state['user'], '', _('No Account'), _('User'));
} elseif ($state['user'] !== 0) {
    $user_name = false;
    foreach ($user_rows as $user_row) {
        if ((int) $user_row->id === $state['user']) $user_name = $user_row->username;
    }
    $filter_toolbar->addFilter('user', $state['user'], 0, $user_name === false ? DomainMOD\FilterToolbar::notFound()
        : DomainMOD\FilterToolbar::decode($user_name), _('User'));
}
if ($state['range'] === 'custom') {
    $filter_toolbar->addFilter('range', 'custom', DomainMOD\ChangeHistoryList::DEFAULT_RANGE,
        $start_date !== '' ? sprintf(_('%1$s to %2$s'), $start_date, $end_date) : $range_names['custom'], _('Date'));
    if ($start_date !== '') $filter_toolbar->carry('daterange', $start_date . ' - ' . $end_date);
    $filter_toolbar->removeTogether('range', array('daterange'));
} else {
    $filter_toolbar->addFilter('range', $state['range'], DomainMOD\ChangeHistoryList::DEFAULT_RANGE, $range_names[$state['range']], _('Date'));
}

$date_range_fields = array('daterange');

if ($log_available) {

    $total_rows = $log_list->count($filter['sql'], $filter['params']);
    $list_page_sizes = DomainMOD\ListQuery::pageSizes($_SESSION['s_number_of_domains'] ?? 50);
    $list_length = DomainMOD\ListQuery::checkedLength($_GET['length'] ?? '', $list_page_sizes);
    $list_start = DomainMOD\ListQuery::checkedStart($_GET['start'] ?? 0);
    $list_start -= $list_start % $list_length;
    if ($list_start >= $total_rows) $list_start = $total_rows > 0 ? (int) (floor(($total_rows - 1) / $list_length) * $list_length) : 0;
    $result = $total_rows > 0 ? $log_list->rows($filter['sql'], array('sql' => '', 'params' => array()),
        DomainMOD\SignInLogList::orderSql(array(), DomainMOD\SignInLogList::sortMap(), DomainMOD\SignInLogList::defaultOrder()),
        $list_start, $list_length, $filter['params']) : array();
    $has_any_rows = $total_rows > 0 || $log_list->hasAnyRows();

} else {

    $total_rows = 0;
    $result = array();
    $has_any_rows = false;

}
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
    <?php require_once DIR_INC . '/layout/date-range-picker-head.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php
if (!$log_available) {

    if (DomainMOD\SignInLog::isOff()) {
        echo $layout->emptyState('bi-person-lock', _('No sign-in activity recorded yet.'), _("The demo doesn't record sign-ins."));
    } else {
        echo $layout->emptyState('bi-person-lock', _('No sign-in activity recorded yet.'), sprintf(_('The Sign-In Log starts once an administrator runs Upgrade Database for this version of %s.'), SOFTWARE_TITLE));
    }

} else {

    // The no-JavaScript page (expand=1) draws the form as a card under the toolbar instead of in the side panel
    $filter_expanded = ($expand === 1);
    echo $filter_toolbar->toolbar($filter_expanded);
    echo $filter_toolbar->panelTop($filter_expanded);
    echo $form->showFormTop('');

    echo $form->showDropdownTop('event', _('Event'), '', '', '');
    echo $form->showDropdownOption('', _('Event') . ' - ' . DomainMOD\Format::toUpper(_('All')), $state['event']);
    foreach (DomainMOD\SignInLog::eventLabels() as $event_code => $event_name) {
        echo $form->showDropdownOption($event_code, $event_name, $state['event']);
    }
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('user', _('User'), '', '', '');
    $user_choice = $state['user'] === 0 ? '' : $state['user'];
    echo $form->showDropdownOption('', _('User') . ' - ' . DomainMOD\Format::toUpper(_('All')), $user_choice);
    echo $form->showDropdownOption(DomainMOD\SignInLogList::USER_UNKNOWN, _('Unknown Username'), $user_choice);
    echo $form->showDropdownOption(DomainMOD\SignInLogList::USER_NONE, _('No Account'), $user_choice);
    foreach ($user_rows as $user_row) {
        echo $form->showDropdownOption($user_row->id, $user_row->username, $user_choice);
    }
    // A deleted user's rows can still be filtered, so their choice stays when the filters are applied again
    echo $filter_toolbar->keepOption('user', array_merge(array(DomainMOD\SignInLogList::USER_UNKNOWN, DomainMOD\SignInLogList::USER_NONE),
        array_map(function ($user_row) {
            return $user_row->id;
        }, $user_rows)));
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('range', _('Date'), '', '', '');
    foreach ($range_names as $range_code => $range_name) {
        echo $form->showDropdownOption($range_code, $range_name, $state['range']);
    }
    echo $form->showDropdownBottom('');
    $custom_dates = $state['range'] === 'custom' && $start_date !== '' ? $start_date . ' - ' . $end_date : '';
    echo $form->showInputText('daterange', _('Custom Range'), '', $custom_dates, '23', '', '', '', '');
    echo $form->showInputHidden('daterange_was', $custom_dates); ?>

    <div class="d-flex flex-wrap gap-2 domainmod-filter-actions">
        <?php echo $form->showSubmitButton(_('Apply filters'), '', ''); ?>
        <a class="btn btn-outline-secondary" href="<?php echo htmlspecialchars($web_root . '/admin/sign-in-log/', ENT_QUOTES, 'UTF-8'); ?>"><?php echo _('Clear filters'); ?></a>
    </div><?php

    echo $form->showFormBottom('');
    echo $filter_toolbar->panelBottom($filter_expanded);

    if ($total_rows > 0) {

        $layout->addPageAction(_('Export'), $filter_toolbar->exportUrl('event', 'range'), 'bi-download', array('id' => 'sign-in-log-export'));

        // Server-side processing with no search (see js/server-list.js), as on the Change History
        $list_state_url = $filter_toolbar->stateUrl('event', 'range');
        $list_query = (string) parse_url($list_state_url, PHP_URL_QUERY);
        $list_data_url = $web_root . '/admin/sign-in-log/list-data.php' . ($list_query !== '' ? '?' . $list_query : '');
        $list_config = array(
            'url' => $list_data_url,
            'columns' => array_map(function ($column) {
                return array('orderable' => (bool) $column['sort'], 'control' => false, 'className' => '');
            }, DomainMOD\SignInLogList::columns()),
            'cellTitles' => true,
            'responsive' => false,
            'noSearch' => true,
            'order' => DomainMOD\SignInLogList::defaultOrder(),
            'start' => $list_start,
            'length' => $list_length,
            'sizes' => $list_page_sizes['sizes'],
            'total' => $total_rows,
            'messages' => array(
                'error' => _("That didn't work. Please reload the page and try again."),
                'signin' => _('Your session has ended. Please sign in again.'),
                'signinLink' => _('Sign In'),
                'reload' => _('Your display settings have changed. Reload the page to see them.'),
                'reloadLink' => _('Reload'),
                'close' => _('Close'),
                'paging' => sprintf(_('Pages of %s'), _('Sign-In Log Entries')),
                'scroll' => _('Sign-In Log'),
            ),
            'signinUrl' => $web_root . '/',
            'reloadUrl' => $list_state_url,
        ); ?>

        <div id="<?php echo $slug; ?>-message"></div>
        <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('Sign-In Log'), ENT_QUOTES, 'UTF-8'); ?>">
        <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>" data-domainmod-list="<?php echo htmlspecialchars(json_encode($list_config), ENT_QUOTES, 'UTF-8'); ?>">
            <thead>
            <tr>
                <?php foreach (DomainMOD\SignInLogList::columns() as $column) { ?>
                    <th><?php echo htmlspecialchars($column['name'], ENT_QUOTES, 'UTF-8'); ?></th>
                <?php } ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($result as $row) { ?>
                <tr>
                    <?php foreach ($log_list->cells($row) as $cell) { ?>
                        <td><?php echo $cell; ?></td>
                    <?php } ?>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        </div>
        <?php echo $layout->listPager($total_rows, $list_start, $list_length, $list_state_url, sprintf(_('Pages of %s'), _('Sign-In Log Entries'))); ?>
        <BR><?php

    } elseif (!$has_any_rows) {

        echo $layout->emptyState('bi-person-lock', _('No sign-in activity recorded yet.'), _('Sign-ins, failed sign-ins, and sign-outs will be listed here.'));

    } else {

        echo $layout->emptyState('bi-search', _('No entries match these filters.'), _('Try changing or clearing the filters.'), '', '', '/admin/sign-in-log/', _('Clear filters'));

    }

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
<?php require_once DIR_INC . '/layout/date-range-picker-footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/filter-auto-apply.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/server-list.js'); ?>"></script>
</body>
</html>
