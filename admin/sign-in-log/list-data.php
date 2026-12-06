<?php
/**
 * /admin/sign-in-log/list-data.php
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
/*
 * The Sign-In Log's rows, one page at a time, for DataTables' server-side mode (see js/server-list.js), as
 * history/list-data.php does for the Change History. It answers in JSON and changes nothing. The filters come from the
 * request, the way the page put them in the table's address, never from the session. Only administrators get rows (by
 * the live role), and the list has no search, so a search in the request is refused.
 */
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$date = new DomainMOD\Date();
$sanitize = new DomainMOD\Sanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$respond = function ($status, array $body) {
    http_response_code($status);
    echo json_encode($body, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$generic_error = _("That didn't work. Please reload the page and try again.");
$empty = function () use ($respond) {
    // The request's own draw, so DataTables shows the empty answer rather than discarding it as stale
    $respond(200, array('draw' => (int) filter_var($_GET['draw'] ?? 0, FILTER_VALIDATE_INT, array('options' => array(
        'default' => 0, 'min_range' => 0, 'max_range' => 2147483647))), 'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => array()));
};

// Only the list's own page may read it, so another site can't read the log through an administrator's browser
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') $respond(405, array('error' => $generic_error));
if (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] !== 'same-origin') {
    $respond(403, array('error' => $generic_error));
}

if ($system->authCheckResult() !== 'valid') {
    $respond(401, array('error' => _('Your session has ended. Please sign in again.'), 'signin' => true));
}
// Administrators only, by the live role (never the session's copy), and never a redirect
if ((int) ($system->authFlags()['admin'] ?? 0) !== 1) $respond(403, array('error' => $generic_error));

// The request's shape: every value is a single value, order is a short list of column and direction pairs, and there's
// no search
$single_keys = array('draw', 'start', 'length', 'event', 'user', 'range', 'daterange');
if (!DomainMOD\ListQuery::requestShapeOk($_GET, $single_keys) || isset($_GET['search'])) $respond(400, array('error' => $generic_error));
$order = $_GET['order'] ?? array();

$zone = $_SESSION['s_default_timezone'] ?? 'UTC';
$page_sizes = DomainMOD\ListQuery::pageSizes($_SESSION['s_number_of_domains'] ?? 50);
session_write_close();

try {

    $pdo = $deeb->cnxx;
    if (DomainMOD\SignInLog::isOff() || !DomainMOD\SignInLog::isAvailable($pdo)) $empty();

    $columns = DomainMOD\SignInLogList::columns();
    if (count($order) > count($columns)) $respond(400, array('error' => $generic_error));
    $order_requests = array();
    foreach ($order as $entry) {
        $order_requests[] = array(ctype_digit($entry['column']) ? (int) $entry['column'] : -1, $entry['dir']);
    }

    $state = DomainMOD\SignInLogList::normalizeState($_GET);
    list($start_date, $end_date) = $date->splitAndCheckRange($sanitize->text($state['daterange']));
    list($from_time, $to_time) = DomainMOD\ChangeHistoryList::rangeTimes($state['range'], $zone,
        $start_date === 'YYYY-MM-DD' ? '' : $start_date, $end_date === 'YYYY-MM-DD' ? '' : $end_date);

    $log_list = new DomainMOD\SignInLogList($pdo, $zone);
    $filter = $log_list->filterParts($state, $from_time, $to_time);
    $records_total = $log_list->count($filter['sql'], $filter['params']);

    $start = DomainMOD\ListQuery::checkedStart($_GET['start'] ?? 0);
    $length = DomainMOD\ListQuery::checkedLength($_GET['length'] ?? '', $page_sizes);
    $data = array();
    if ($start < $records_total) {
        $order_sql = DomainMOD\SignInLogList::orderSql($order_requests, DomainMOD\SignInLogList::sortMap(),
            DomainMOD\SignInLogList::defaultOrder());
        foreach ($log_list->rows($filter['sql'], array('sql' => '', 'params' => array()), $order_sql, $start, $length,
            $filter['params']) as $row) {
            $data[] = $log_list->cells($row);
        }
    }

    $respond(200, array('draw' => (int) filter_var($_GET['draw'] ?? 0, FILTER_VALIDATE_INT, array('options' => array(
        'default' => 0, 'min_range' => 0, 'max_range' => 2147483647))), 'recordsTotal' => $records_total,
        'recordsFiltered' => $records_total, 'data' => $data));

} catch (Throwable $e) {

    (new DomainMOD\Log('/admin/sign-in-log/list-data.php'))->error('Unable to load the Sign-In Log', array('Error' => $e->getMessage()));
    $respond(500, array('error' => $generic_error));

} //@formatter:on
