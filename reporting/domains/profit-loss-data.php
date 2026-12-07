<?php
/**
 * /reporting/domains/profit-loss-data.php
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
<?php //@formatter:off
/*
 * Profit and Loss's By Domain table, one page at a time, for DataTables' server-side mode (see js/server-list.js), as
 * watch/list-data.php does for the Watch List. It answers in JSON and changes nothing: it never looks rates up
 * (Conversion::ensureRates() writes, so only the page and its exports call it), and reads in one read-only snapshot.
 * The filters come from the request, the way the page put them in the table's address, never from the session.
 */
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout;
$time = new DomainMOD\Time();
$currency = new DomainMOD\Currency();

require_once DIR_INC . '/head.inc.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$respond = function ($status, array $body) {
    http_response_code($status);
    echo json_encode($body, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$generic_error = _("That didn't work. Please reload the page and try again.");

// Only the report's own page may read it, so another site can't read a signed-in user's figures through their browser
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') $respond(405, array('error' => $generic_error));
if (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] !== 'same-origin') {
    $respond(403, array('error' => $generic_error));
}

if ($system->authCheckResult() !== 'valid') {
    $respond(401, array('error' => _('Your session has ended. Please sign in again.'), 'signin' => true));
}

// The request's shape: every value is a single value, and order is a short list of column and direction pairs
$single_keys = array('draw', 'start', 'length', 'layout', 'view', 'status', 'segid', 'daterange', 'estimates', 'flag');
if (!DomainMOD\ListQuery::requestShapeOk($_GET, $single_keys)) $respond(400, array('error' => $generic_error));
$order = $_GET['order'] ?? array();

// What the rest of the request needs from the session, so the session can be let go of now
$user_id = (int) ($_SESSION['s_user_id'] ?? 0);
$page_sizes = DomainMOD\ListQuery::pageSizes($_SESSION['s_number_of_domains'] ?? 50);
session_write_close();

$draw = (int) filter_var($_GET['draw'] ?? 0, FILTER_VALIDATE_INT, array('options' => array('default' => 0,
    'min_range' => 0, 'max_range' => 2147483647)));

try {

    $pdo = $deeb->cnxx;
    $request = DomainMOD\ProfitLossReport::request($_GET);
    // Only By Domain has a server-paged table, and a range the page refused never reaches it
    if ($request['view'] !== 'domain' || $request['range_error'] || !DomainMOD\DomainLedger::isAvailable($pdo)) {
        $respond(400, array('error' => $generic_error));
    }
    $offers_available = DomainMOD\DomainOffers::isAvailable($pdo);
    $today = $time->userToday();

    // The answer is worked out inside the snapshot and sent after it ends (409 for a stale layout, 400 for a bad order)
    list($status, $total, $data) = DomainMOD\ListQuery::readInSnapshot($pdo, function () use ($pdo, $user_id, $today,
        $offers_available, $request, $order, $page_sizes, $layout, $currency) {
        $viewer = DomainMOD\ProfitLossReport::viewerCurrency($pdo, $user_id);
        $report = new DomainMOD\ProfitLossReport($pdo, $user_id, $viewer, $today, $offers_available);
        // A table drawn with other columns (estimates or offers changed since) has to be reloaded
        if (($_GET['layout'] ?? '') !== $report->layoutKey($request['estimates'])) return array(409, 0, array());
        if (count($order) > count($report->domainColumns($request['estimates']))) return array(400, 0, array());
        $request['sort'] = $report->sortFrom($order, $request['estimates']);
        $result = $report->domainReport($request);

        $start = DomainMOD\ListQuery::checkedStart($_GET['start'] ?? 0);
        $length = DomainMOD\ListQuery::checkedLength($_GET['length'] ?? '', $page_sizes);
        $rows = array();
        $end = min($result['count'], $start + $length);
        for ($index = $start; $index < $end; $index++) {
            $rows[] = $report->domainCells(DomainMOD\ProfitLossReport::unpack($result['results'][$index]), $result['names'][$index],
                $request['estimates'], $layout, $currency, WEB_ROOT);
        }
        return array(200, $result['count'], $rows);
    });
    if ($status === 409) $respond(409, array('error' => $generic_error, 'reload' => true));
    if ($status !== 200) $respond(400, array('error' => $generic_error));

    $respond(200, array('draw' => $draw, 'recordsTotal' => $total, 'recordsFiltered' => $total, 'data' => $data));

} catch (Throwable $e) {

    (new DomainMOD\Log('/reporting/domains/profit-loss-data.php'))->error('Unable to load Profit and Loss', array('Error' => $e->getMessage()));
    $respond(500, array('error' => $generic_error));

} //@formatter:on
