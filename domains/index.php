<?php
/**
 * /domains/index.php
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
require_once __DIR__ . '/../_includes/start-session.inc.php';
require_once __DIR__ . '/../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();
$date = new DomainMOD\Date();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$assets = new DomainMOD\Assets();
$currency = new DomainMOD\Currency();
$customField = new DomainMOD\CustomField();
$segment = new DomainMOD\Segment();
$validate = new DomainMOD\Validate();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/domains-main.inc.php';

$system->authCheck();
// Rates for every currency in use, or the lists and reports below would leave out what uses a missing one
(new DomainMOD\Conversion())->ensureRates($_SESSION['s_user_id'] ?? 0, $_SESSION['s_default_currency'] ?? '');
$pdo = $deeb->cnxx;

$export_data = (int) ($_GET['export_data'] ?? 0);
$pcid = (int) ($_REQUEST['pcid'] ?? 0);
$oid = (int) ($_REQUEST['oid'] ?? 0);
$dnsid = (int) ($_REQUEST['dnsid'] ?? 0);
$ipid = (int) ($_REQUEST['ipid'] ?? 0);
// The Hosting Service filter (see DomainMOD\DomainList::normalizeState()), only once the 5.0.0 update has added a
// domain's hosting links (see DomainMOD\DomainHostingLinks). An old Hosting Provider filter (whid) in a saved link is
// ignored, since a provider's id isn't a service's.
$links_available = DomainMOD\DomainHostingLinks::isAvailable();
$hsid = $links_available ? DomainMOD\DomainList::normalizeState($_REQUEST)['hsid'] : 0;
// The filtered service's name, as the domain pages' service menu labels it, for the filter toolbar (decoded, since it
// escapes its labels) and Export's heading (as stored, as the export's other names are)
$service_filter_name = $service_filter_export = '';
if ($hsid === DomainMOD\DomainList::NO_SERVICE) {
    $service_filter_name = $service_filter_export = _('None');
} elseif ($hsid !== 0) {
    $service_filter_labels = DomainMOD\Hosting::serviceLabels($pdo, array($hsid));
    $service_filter_export = $service_filter_labels[$hsid] ?? '';
    $service_filter_name = isset($service_filter_labels[$hsid]) ? DomainMOD\FilterToolbar::decode($service_filter_labels[$hsid])
        : DomainMOD\FilterToolbar::notFound();
}
$rid = (int) ($_REQUEST['rid'] ?? 0);
$raid = (int) ($_REQUEST['raid'] ?? 0);
$tld = isset($_REQUEST['tld']) ? $sanitize->text($_REQUEST['tld']) : '';
$segid = (int) ($_REQUEST['segid'] ?? 0);
$is_active = $_REQUEST['is_active'] ?? '';
$search_for = isset($_REQUEST['search_for']) ? $sanitize->text($_REQUEST['search_for']) : '';
$from_dropdown = (int) ($_REQUEST['from_dropdown'] ?? 0);
$expand = (int) ($_REQUEST['expand'] ?? 0);
$daterange = isset($_REQUEST['daterange']) ? $sanitize->text($_REQUEST['daterange']) : '';
// The Registry Status filter (DomainMOD\DomainStatus), only once the 4.27.0 database update has added its columns
$lock = DomainMOD\DomainList::normalizeLock($_REQUEST['lock'] ?? '');
// The Live DNS filter (DomainMOD\LiveDns), only once the 4.27.0 database update has added its table
$livedns = DomainMOD\DomainList::normalizeLiveDns($_REQUEST['livedns'] ?? '');
// The Health and Redirect filters (DomainMOD\DomainHealth), only once the 5.01.0 database update has added health's
// columns and a check counts, and the health signature the page draws its list and Export link with
$health = DomainMOD\DomainHealth::normalizeFilter($_REQUEST['health'] ?? '');
$redirect = DomainMOD\DomainHealth::normalizeRedirectFilter($_REQUEST['redirect'] ?? '');
$health_signature = DomainMOD\DomainHealth::signature();
// The filters with fixed choices about the domain itself (DomainMOD\DomainFilters)
$autorenew = DomainMOD\DomainFilters::normalize('autorenew', $_REQUEST['autorenew'] ?? '');
$privacy = DomainMOD\DomainFilters::normalize('privacy', $_REQUEST['privacy'] ?? '');
$sslcert = DomainMOD\DomainFilters::normalize('sslcert', $_REQUEST['sslcert'] ?? '');
$refresh = DomainMOD\DomainFilters::normalize('refresh', $_REQUEST['refresh'] ?? '');
$forsale = DomainMOD\DomainFilters::normalize('forsale', $_REQUEST['forsale'] ?? '');
// The Listed On filter (a marketplace's id, see DomainMOD\DomainInvesting), only once the 5.01.0 database update has added
// the listings
$mpid = DomainMOD\DomainList::normalizeMarketplace($_REQUEST['mpid'] ?? 0);
$investing_available = DomainMOD\DomainInvesting::isAvailable($pdo);
// The Offers filter (DomainMOD\DomainOffers), only once the 5.01.0 database update has added the offers log
$offers = DomainMOD\DomainFilters::normalize('offers', $_REQUEST['offers'] ?? '');
$offers_available = DomainMOD\DomainOffers::isAvailable($pdo);
// The Renewal Decision filter (DomainMOD\RenewalDecision), only once the database update has added Renew or Drop's columns
$decision = DomainMOD\DomainFilters::normalize('decision', $_REQUEST['decision'] ?? '');
$decision_available = DomainMOD\RenewalDecision::isAvailable($pdo);

list($new_start_date, $new_end_date) = $date->splitAndCheckRange($daterange);

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $from_dropdown = 0;

    $date = new DomainMOD\Date();

    if ($new_start_date > $new_end_date) {

        $_SESSION['s_message_danger'] .= _('The date range is invalid.') . '<BR>';

    }

}

if ($export_data !== 1) {

    if ($from_dropdown !== 1) {

        if ($search_for != "") {

            $_SESSION['s_search_for'] = $search_for;

        } else {

            $_SESSION['s_search_for'] = "";

        }

        if ($new_start_date != '' && $new_start_date != 'YYYY-MM-DD') {

            $_SESSION['s_start_date'] = $new_start_date;
            $_SESSION['s_end_date'] = $new_end_date;

        } else {

            $_SESSION['s_start_date'] = 'YYYY-MM-DD';
            $_SESSION['s_end_date'] = 'YYYY-MM-DD';

        }

    }

}

if (($_SESSION['s_start_date'] ?? '') == '') $_SESSION['s_start_date'] = 'YYYY-MM-DD';
if (($_SESSION['s_end_date'] ?? '') == '') $_SESSION['s_end_date'] = 'YYYY-MM-DD';

// A range saved by an older version may not have been checked, so anything that isn't a real date range is dropped.
if (!$date->checkDateFormat($_SESSION['s_start_date']) || !$date->checkDateFormat($_SESSION['s_end_date'])) {

    $_SESSION['s_start_date'] = 'YYYY-MM-DD';
    $_SESSION['s_end_date'] = 'YYYY-MM-DD';

}

// The keyword and date range the list is filtered by. An export reads them from its own request when its link carries
// them (FilterToolbar::exportUrl() always does), without touching the session, so another tab's filters can't leak into
// it. An older export link without them falls back to the session, as before.
$filter_search_for = $_SESSION['s_search_for'] ?? '';
$filter_start_date = $_SESSION['s_start_date'];
$filter_end_date = $_SESSION['s_end_date'];

if ($export_data === 1) {

    if (array_key_exists('search_for', $_GET)) $filter_search_for = $search_for;

    if (array_key_exists('daterange', $_GET)) {

        // The same test the list uses when it saves a range, so the export matches the list exactly
        if ($new_start_date != '' && $new_start_date != 'YYYY-MM-DD') {

            $filter_start_date = $new_start_date;
            $filter_end_date = $new_end_date;

        } else {

            $filter_start_date = 'YYYY-MM-DD';
            $filter_end_date = 'YYYY-MM-DD';

        }

    }

}

// The filter box shows the range the list uses, so a range that was ignored (one that isn't a real date range)
// leaves it empty rather than showing text the list didn't apply.
$daterange = $filter_start_date != 'YYYY-MM-DD' ? $filter_start_date . ' - ' . $filter_end_date : '';

// Anything else (including translated values in links from older versions) falls back to the default
$valid_is_active = array('0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', 'LIVE', 'ALL');
if (!is_string($is_active) || !in_array($is_active, $valid_is_active, true)) $is_active = 'LIVE';

if ($tld && $tld != '') {

    if ($validate->tld($tld) == false || $tld == '0') {

        $tld = '';

    } else {

        // the stored form, so xn--p1ai finds domains under рф (quoted by PDO wherever it's used in SQL below)
        $tld = DomainMOD\Domain::normalizeTld(htmlspecialchars_decode($tld, ENT_QUOTES));

    }

}

// Where an export that can't be made sends the user back: the list, with the export's filters. When an older export
// link leaves out the keyword or the date range, the export uses the saved one, so the saved value is added here for
// the list to keep. from_dropdown is left out, since it would make the list ignore them.
$back_filters = array_diff_key($_GET, array_flip(array('export_data', 'dt_search', 'dt_layout', 'from_dropdown')));
if (!array_key_exists('search_for', $back_filters)) $back_filters['search_for'] = htmlspecialchars_decode($filter_search_for, ENT_QUOTES);
if (!array_key_exists('daterange', $back_filters)) $back_filters['daterange'] = $daterange;

// An export with a Health or Redirect filter drawn under another health signature (a check turned off, health or
// redirects no longer available, or the user's date or time zone moved on) isn't made, so it never downloads more
// domains than the list showed
if ($export_data === 1 && (is_string($_GET['health'] ?? null) && $_GET['health'] !== ''
        || is_string($_GET['redirect'] ?? null) && $_GET['redirect'] !== '')
    && !hash_equals($health_signature, is_string($_GET['hsig'] ?? null) ? $_GET['hsig'] : '')) {

    $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainHealth::exportRefusedMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
    header('Location: index.php?' . http_build_query(array_diff_key($back_filters, array('hsig' => true))));
    exit;

}

// The same for an export with a For Sale or Listed On filter once a restore of an older backup has removed the for-sale
// columns (see DomainMOD\DomainInvesting), which would otherwise drop the filter and download every domain
if ($export_data === 1 && !$investing_available && (is_string($_GET['forsale'] ?? null) && $_GET['forsale'] !== ''
        || (int) (is_scalar($_GET['mpid'] ?? null) ? $_GET['mpid'] : 0) !== 0)) {

    $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainInvesting::exportRefusedMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
    header('Location: index.php?' . http_build_query(array_diff_key($back_filters, array('forsale' => true, 'mpid' => true))));
    exit;

}

// The same for an export with an Offers filter once the offers log (DomainMOD\DomainOffers) is gone
if ($export_data === 1 && !$offers_available && is_string($_GET['offers'] ?? null) && $_GET['offers'] !== '') {

    $_SESSION['s_message_danger'] .= htmlspecialchars(DomainMOD\DomainOffers::exportRefusedMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
    header('Location: index.php?' . http_build_query(array_diff_key($back_filters, array('offers' => true))));
    exit;

}

// The same for an export with a Renewal Decision filter once Renew or Drop's columns are gone
if ($export_data === 1 && !$decision_available && is_string($_GET['decision'] ?? null) && $_GET['decision'] !== '') {

    $_SESSION['s_message_danger'] .= htmlspecialchars(_("The Renewal Decision filter isn't available until the database is upgraded, so the export wasn't made. Check the list and export it again."), ENT_QUOTES, 'UTF-8') . '<BR>';
    header('Location: index.php?' . http_build_query(array_diff_key($back_filters, array('decision' => true))));
    exit;

}

// A segment that no longer exists (a link or tab from before it was deleted) is dropped, as if none were chosen. Its
// stored domain list is read once, here, and handed to the filters, so it can't change between this check and them.
$segment_list = null;
if ($segid !== 0) {

    $segment_row = DomainMOD\Segment::storedRow($pdo, $segid);

    if ($segment_row === false) {

        $_SESSION['s_message_danger'] .= _("That segment no longer exists, so the list isn't filtered by it.") . '<BR>';
        $segid = 0;

        // An export goes back to the list without the segment, with the message, rather than downloading a wider list
        if ($export_data === 1) {

            header('Location: index.php?' . http_build_query(array_diff_key($back_filters, array('segid' => true))));
            exit;

        }

    } else {

        $segment_list = $segment_row->segment;

    }

}

/*
 * The list's custom fields, read once, so the SELECT, the columns, Export, and the custom field filters all describe
 * the same fields. The custom field filters come from the request only, never the session: the panel's form on a POST,
 * otherwise the address, never the two mixed (the form posts to an address that can carry older ones), and for an
 * export only its own address. A request whose fields have changed since its address or form was made (see
 * CustomFieldFilter::requestOk()) loses them, and an export with custom field filters must carry their key (cfk), so
 * an old tab never turns a replaced field's old value into a new filter.
 */
$dfd_fields = $customField->getFilterFields('domain_fields');
$cf = new DomainMOD\CustomFieldFilter($dfd_fields, 'dfd');
$cf_request = ($_SERVER['REQUEST_METHOD'] == 'POST' && $export_data !== 1) ? $_POST : $_GET;
$cf_changed_message = _("A custom field in your filters was changed or deleted, so the list isn't filtered by your custom field filters.");
if (!$cf->requestOk($cf_request) || ($export_data === 1 && DomainMOD\CustomFieldFilter::hasFilterKeys($cf_request)
        && !isset($cf_request['cfk']))) {

    $_SESSION['s_message_danger'] .= $cf_changed_message . '<BR>';

    // An export goes back to the list without them, with the message, rather than exporting an old filter
    if ($export_data === 1) {

        header('Location: index.php?' . http_build_query(array_diff_key(DomainMOD\CustomFieldFilter::withoutFilterKeys($back_filters),
            array('cff' => true, 'cfk' => true))));
        exit;

    }

    $cf_request = DomainMOD\CustomFieldFilter::withoutFilterKeys($cf_request);

}
$cf_state = $cf->normalize($cf_request, $cf_dropped);
if ($cf_dropped) {
    $_SESSION['s_message_danger'] .= _("Some custom field filters were left out because there are too many or they're too long. Use fewer or shorter ones.") . '<BR>';
}
$cf_filter = $cf->conditions($cf_state);
$cf_keys = DomainMOD\CustomFieldFilter::requestKeys($cf_state);
// The custom field filters' keys for the addresses the page makes, so the next request can tell whether their fields
// have changed since (see CustomFieldFilter::requestOk())
$cf_carry = $cf_state ? array('cff' => $cf->fieldsKey()) : array();

// The list's filters as SQL, from the same class as the list's data endpoint (domains/list-data.php), so the first
// page, the pages fetched afterwards, the counts, Export, and the Raw List all agree
$domain_list = new DomainMOD\DomainList($pdo, $_SESSION['s_user_id'], $dfd_fields);
// Whether Export adds the registry status columns (DomainMOD\DomainStatus), which come with the 4.27.0 database update
$export_status = $domain_list->hasStatusColumns();
// and the Live DNS column (DomainMOD\LiveDns), which comes with it too
$export_live_dns = $domain_list->hasLiveDns();
// and the Health and redirect columns (DomainMOD\DomainHealth), which come with the 5.01.0 one. The rows hold the health
// values only for the Export, or while the Health column is shown.
$export_health = DomainMOD\DomainHealth::isAvailable($pdo);
$domain_list->withHealth($export_data === 1 || ($_SESSION['s_display_domain_health'] ?? '') == '1');
$list_state = array('pcid' => $pcid, 'oid' => $oid, 'dnsid' => $dnsid, 'ipid' => $ipid, 'hsid' => $hsid, 'rid' => $rid,
    'raid' => $raid, 'segid' => $segid, 'tld' => $tld, 'is_active' => $is_active, 'lock' => $lock, 'livedns' => $livedns,
    'health' => $health, 'redirect' => $redirect, 'autorenew' => $autorenew, 'privacy' => $privacy, 'sslcert' => $sslcert, 'refresh' => $refresh,
    'forsale' => $forsale, 'mpid' => $mpid, 'offers' => $offers, 'decision' => $decision);
$filter_parts = $domain_list->filterParts($list_state, $filter_search_for, $filter_start_date, $filter_end_date,
    $segment_list);

// The segment's "filtered" flags follow the whole filtered list, not the page shown (see DomainList::writeSegmentFlags()).
// They're written first, so if the segment has to be dropped, the filters are built again without it before anything
// else uses them.
if ($segid !== 0) {

    try {

        $segment_flags = $domain_list->writeSegmentFlags($segid,
            DomainMOD\DomainList::filterSql(array('segid_string' => '') + $filter_parts) . $cf_filter['sql'], $segment_list,
            $cf_filter['params'], $cf_state ? $cf->fieldsKey() : null);

    } catch (Throwable $e) {

        // The page and Export work out their own counts, so only domains/results.php is left with the earlier flags
        $segment_flags = 'failed';
        (new DomainMOD\Log('/domains/index.php'))->error('Unable to update the segment flags',
            array('Segment ID' => $segid, 'Error' => $e->getMessage()));

    }

    // The custom fields changed while the flags were being written, so the page loads once more without the custom
    // field filters (an export goes back to the list the same way), and the next load writes the flags without them
    if ($segment_flags === 'fields_changed') {

        $_SESSION['s_message_danger'] .= $cf_changed_message . '<BR>';
        if ($export_data === 1) {

            header('Location: index.php?' . http_build_query(array_diff_key(DomainMOD\CustomFieldFilter::withoutFilterKeys($back_filters),
                array('cff' => true, 'cfk' => true))));

        } else {

            header('Location: index.php?' . http_build_query(array_merge($list_state,
                array_intersect_key($_GET, array('start' => true, 'length' => true)),
                array('search_for' => htmlspecialchars_decode($filter_search_for, ENT_QUOTES), 'daterange' => $daterange,
                    'expand' => $expand))));

        }
        exit;

    }

    if ($segment_flags === 'changed') {

        if ($export_data === 1) {

            // The filters were built from the segment's old list, so the export goes back to the list to load it again
            $_SESSION['s_message_danger'] .= _("The export couldn't be created. Please try again.") . '<BR>';
            header('Location: index.php?' . http_build_query($back_filters));
            exit;

        } elseif (($_GET['segreload'] ?? '') !== '1') {

            // The segment was edited while the page was loading, so the page loads once more with its new list
            header('Location: index.php?' . http_build_query(array_merge($list_state,
                array_intersect_key($_GET, array('start' => true, 'length' => true)),
                array('search_for' => htmlspecialchars_decode($filter_search_for, ENT_QUOTES), 'daterange' => $daterange,
                    'expand' => $expand), $cf_keys, $cf_carry, array('segreload' => 1))));
            exit;

        } else {

            // It changed again, so the list isn't filtered by it, as if it hadn't been chosen
            $_SESSION['s_message_danger'] .= _("That segment changed while the list was loading, so the list isn't filtered by it. Please choose it again.") . '<BR>';
            $segid = 0;
            $segment_list = null;
            $list_state['segid'] = 0;
            $filter_parts = $domain_list->filterParts($list_state, $filter_search_for, $filter_start_date,
                $filter_end_date);

        }

    }

}
// The list's filters as they are now, with the custom field filters (whose values are bound)
$list_filter_sql = DomainMOD\DomainList::filterSql($filter_parts) . $cf_filter['sql'];
$list_filter_params = $cf_filter['params'];

// Export and the Raw List come out in the list's default order (DomainList::EXPORT_ORDER_SQL). The Raw List also keeps
// the query without its order, so it can add the table's search box when its link carries one, and without its
// columns, so it can read only the names, in chunks (see raw.php).
$raw_list_from_sql = $domain_list->fromSql() . $list_filter_sql;
$raw_list_sql = $domain_list->selectSql() . $raw_list_from_sql;
$sql = $raw_list_sql . DomainMOD\DomainList::EXPORT_ORDER_SQL;
$_SESSION['s_raw_list_type'] = 'domains';
$_SESSION['s_raw_list_sql'] = $sql;
$_SESSION['s_raw_list_unordered_sql'] = $raw_list_sql;
$_SESSION['s_raw_list_from_sql'] = $raw_list_from_sql;
// The custom field filters' bound values, and their keys, for raw.php's checks (see raw.php)
$_SESSION['s_raw_list_params'] = $cf_filter['params'];
$_SESSION['s_raw_list_filter_keys'] = array_keys($cf_keys);
// The health signature the saved query's health SQL was written for (see raw.php)
$_SESSION['s_raw_list_health'] = $health_signature;

$list_has_range = $filter_parts['range_string'] != '';
$list_has_search = $filter_parts['search_string'] != '';

// How many domains the filters match, their total cost, and how many of them the total leaves out for having no fee or
// no conversion rate (the same joins and filters as the list, see DomainList::totalsSql()). Export reads its own inside
// its snapshot, so they aren't read twice.
if ($export_data !== 1) {

    $total_rows = $domain_list->count($list_filter_sql, $list_filter_params);

    $stmt = $pdo->prepare(DomainMOD\DomainList::totalsSql() . $domain_list->fromSql() . $list_filter_sql);
    $stmt->execute($list_filter_params);
    $list_totals = $stmt->fetch();
    $stmt->closeCursor();
    $no_fee_count = (int) $list_totals->no_fee_count;
    $no_rate_count = (int) $list_totals->no_rate_count;
    $no_currency_count = (int) $list_totals->no_currency_count;

    $grand_total = $currency->format($list_totals->grand_total, $_SESSION['s_default_currency_symbol'],
        $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);
    // A month's share of the yearly total, worked out as Hosting's is (see Hosting::averageMonthlyCost())
    $average_monthly = $currency->format(DomainMOD\Hosting::averageMonthlyCost($list_totals->grand_total), $_SESSION['s_default_currency_symbol'],
        $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);

}

if ($export_data == 1) {

    // Where an export that can't be made sends the user back (see $back_filters)
    $back_url = 'index.php?' . http_build_query($back_filters);

    // A streamed export (see Export::begin()), read and written in chunks, so PHP holds only a chunk of the rows at once
    $export = new DomainMOD\Export();
    // Its rows write names, notes, and other text as stored, so they're decoded (see Export::decodesStoredText())
    $export->decodesStoredText();
    $export->begin($back_url);

    // The table's search box, when the link carries it (js/server-list.js adds it), so the export holds the rows the
    // table shows. An older link without it exports what the filters match, as before.
    $table_search_for = $_GET['dt_search'] ?? '';
    $table_search = $domain_list->tableSearchSql($table_search_for, $_GET['dt_layout'] ?? '',
        DomainMOD\DomainListColumns::sessionCopy($_SESSION));

    // The display settings changed after the table was drawn, so its search can't be matched: back to the list, with
    // its filters, to search again
    if ($table_search['stale']) {

        $_SESSION['s_message_danger'] .= _('Your display settings have changed since the list was loaded. Please search the list again.') . '<BR>';
        header('Location: ' . $back_url);
        exit;

    }

    try {

        // The header block's filters, read before the snapshot below (but inside the try, so an error still goes to
        // Export::fail()), since the name lookups write to the log when a name is missing, and nothing can write inside the
        // snapshot
        $search_filter_rows = array();

        $row_contents = array('[' . _('Search Filters') . ']');
        $search_filter_rows[] = $row_contents;

        if ($filter_search_for != "") {

            $row_contents = array(
                _('Keyword Search') . ':',
                $filter_search_for
            );
            $search_filter_rows[] = $row_contents;

        }

        if ($table_search['sql'] !== '') {

            $row_contents = array(
                _('Table Search') . ':',
                DomainMOD\Export::decoded($export->protectFormula($table_search_for))
            );
            $search_filter_rows[] = $row_contents;

        }

        if ($rid > 0) {

            $temp_registrar_name = $assets->getRegistrar($rid);

            $row_contents = array(
                _('Registrar') . ':',
                $temp_registrar_name
            );
            $search_filter_rows[] = $row_contents;

        }

        if ($raid > 0) {

            $stmt = $pdo->prepare("
                SELECT r.name AS registrar_name, o.name AS owner_name, ra.username
                FROM registrar_accounts AS ra, registrars AS r, owners AS o
                WHERE ra.registrar_id = r.id
                  AND ra.owner_id = o.id
                  AND ra.id = :raid");
            $stmt->bindValue('raid', $raid, PDO::PARAM_INT);
            $stmt->execute();
            $result_account = $stmt->fetch();
            $stmt->closeCursor();

            if ($result_account) {

                $row_contents = array(
                    _('Registrar Account') . ':',
                    $result_account->registrar_name . " - " . $result_account->owner_name . " - " . $result_account->username
                );
                $search_filter_rows[] = $row_contents;

            }

        }

        if ($dnsid > 0) {

            $temp_dns_name = $assets->getDnsName($dnsid);

            $row_contents = array(
                _('DNS Profile') . ':',
                $temp_dns_name
            );
            $search_filter_rows[] = $row_contents;

        }

        if ($ipid > 0) {

            list($temp_ip, $temp_ip_name) = $assets->getIpAndName($ipid);

            $row_contents = array(
                _('IP Address') . ':',
                $temp_ip_name . ' (' . $temp_ip . ')'
            );
            $search_filter_rows[] = $row_contents;

        }

        if ($hsid !== 0) {

            $row_contents = array(
                _('Hosting Service') . ':',
                $service_filter_export
            );
            $search_filter_rows[] = $row_contents;

        }

        if ($pcid > 0) {

            $temp_category = $assets->getCat($pcid);

            $row_contents = array(
                _('Category') . ':',
                $temp_category
            );
            $search_filter_rows[] = $row_contents;

        }

        if ($oid > 0) {

            $temp_owner = $assets->getOwner($oid);

            $row_contents = array(
                _('Owner') . ':',
                $temp_owner
            );
            $search_filter_rows[] = $row_contents;

        }

        foreach (array('autorenew', 'privacy') as $filter_key) {

            if ($list_state[$filter_key] !== '') {

                $search_filter_rows[] = array(
                    DomainMOD\DomainFilters::name($filter_key) . ':',
                    DomainMOD\DomainFilters::filterChoices($filter_key)[$list_state[$filter_key]]
                );

            }

        }

        if ($lock !== '') {

            $row_contents = array(
                _('Registry Status') . ':',
                DomainMOD\DomainStatus::filterChoices()[$lock]
            );
            $search_filter_rows[] = $row_contents;

        }

        if ($livedns !== '') {

            $row_contents = array(
                _('Live DNS') . ':',
                DomainMOD\LiveDns::filterChoices()[$livedns]
            );
            $search_filter_rows[] = $row_contents;

        }

        if ($health !== '') {

            $row_contents = array(
                _('Health') . ':',
                DomainMOD\DomainHealth::filterChoices()[$health]
            );
            $search_filter_rows[] = $row_contents;

        }

        if ($redirect !== '') {

            $row_contents = array(
                _('Redirect') . ':',
                DomainMOD\DomainHealth::redirectChoices()[$redirect]
            );
            $search_filter_rows[] = $row_contents;

        }

        foreach (array('sslcert', 'refresh') as $filter_key) {

            if ($list_state[$filter_key] !== '') {

                $search_filter_rows[] = array(
                    DomainMOD\DomainFilters::name($filter_key) . ':',
                    DomainMOD\DomainFilters::filterChoices($filter_key)[$list_state[$filter_key]]
                );

            }

        }

        // The For Sale and Listed On filters (DomainMOD\DomainInvesting), in the panel's order
        if ($forsale !== '') {

            $search_filter_rows[] = array(
                DomainMOD\DomainFilters::name('forsale') . ':',
                DomainMOD\DomainFilters::filterChoices('forsale')[$forsale]
            );

        }

        if ($mpid > 0) {

            $stmt = $pdo->prepare("
                SELECT `name`
                FROM marketplaces
                WHERE id = :mpid");
            $stmt->bindValue('mpid', $mpid, PDO::PARAM_INT);
            $stmt->execute();
            $temp_marketplace = $stmt->fetchColumn();
            $stmt->closeCursor();

            $search_filter_rows[] = array(
                _('Listed On') . ':',
                $temp_marketplace === false ? '' : $temp_marketplace
            );

        }

        if ($offers !== '') {

            $search_filter_rows[] = array(
                DomainMOD\DomainFilters::name('offers') . ':',
                DomainMOD\DomainFilters::filterChoices('offers')[$offers]
            );

        }

        if ($decision !== '') {

            $search_filter_rows[] = array(
                DomainMOD\DomainFilters::name('decision') . ':',
                DomainMOD\DomainFilters::filterChoices('decision')[$decision]
            );

        }

        if ($filter_start_date != '' && $filter_start_date != 'YYYY-MM-DD') {

            $row_contents = array(
                _('Expiry Date Range') . ':',
                $filter_start_date  . " to " . $filter_end_date
            );
            $search_filter_rows[] = $row_contents;

        }

        // The custom field filters, by field name, as their chips show them (names and values are the user's own text)
        foreach ($cf->describe($cf_state) as $cf_described) {

            $row_contents = array(
                DomainMOD\Export::decoded($export->protectFormula($cf_described['name'] . ':')),
                DomainMOD\Export::decoded($export->protectFormula($cf_described['label']))
            );
            $search_filter_rows[] = $row_contents;

        }

        unset($row_contents);
        $count = 0;

        $row_contents[$count++] = _('Domain Status') . ':';

        if ($is_active == 'ALL') {

            $row_contents[$count++] = DomainMOD\Format::toUpper(_('All'));

        } elseif ($is_active == 'LIVE' || $is_active == "") {

            $row_contents[$count++] = DomainMOD\Format::toUpper(_('Live')) . ' (' . _('Active') . ' / ' . _('Transfers') . ' / ' . _('Pending') . ')';

        } elseif ($is_active == "0") {

            $row_contents[$count++] = _('Expired');

        } elseif ($is_active == "1") {

            $row_contents[$count++] = _('Active');

        } elseif ($is_active == "2") {

            $row_contents[$count++] = _('Pending (Transfer)');

        } elseif ($is_active == "3") {

            $row_contents[$count++] = _('Pending (Renewal)');

        } elseif ($is_active == "4") {

            $row_contents[$count++] = _('Pending (Other)');

        } elseif ($is_active == "5") {

            $row_contents[$count++] = _('Pending (Registration)');

        } elseif ($is_active == "10") {

            $row_contents[$count++] = _('Sold');

        }
        $search_filter_rows[] = $row_contents;

        // Everything from here to the last row reads one snapshot of the database, so the header's numbers and the
        // rows always agree, however the data changes in the meantime
        $export->startSnapshot($domain_list);

        // The custom fields as the snapshot has them, which must be the ones the page read (the headings, the cells,
        // and the filters all come from that read), then the full row query once with LIMIT 0, the first query of the
        // custom field data, so a column that's gone fails here, before the file starts, rather than in a chunk
        if (!$cf->sameFields(DomainMOD\CustomField::readFilterFields($pdo, 'domain_fields'))) {

            throw new RuntimeException('The custom fields changed while the export was being made');

        }
        $domain_list->exportPreflight($list_filter_sql . $table_search['sql'], $table_search['params'] + $list_filter_params);

        // With a table search, the export's count and total cost are for the rows it holds, and the domains the search
        // leaves out count as filtered in a segment's results
        $table_search_excluded = 0;
        if ($table_search['sql'] !== '') {

            list($list_rows, $total_rows) = $domain_list->counts($list_filter_sql, $table_search, $list_filter_params);
            $table_search_excluded = $list_rows - $total_rows;

        } else {

            $total_rows = $domain_list->count($list_filter_sql, $list_filter_params);

        }

        // The export's total cost and how many of its domains the total leaves out, for the rows it holds (with a table
        // search, the rows it matches), so the file always agrees with its own rows
        $stmt = $pdo->prepare(DomainMOD\DomainList::totalsSql() . $domain_list->fromSql() . $list_filter_sql
            . $table_search['sql']);
        $stmt->execute($table_search['params'] + $list_filter_params);
        $export_totals = $stmt->fetch();
        $stmt->closeCursor();
        $grand_total = $currency->format($export_totals->grand_total, $_SESSION['s_default_currency_symbol'],
            $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);
        $average_monthly = $currency->format(DomainMOD\Hosting::averageMonthlyCost($export_totals->grand_total), $_SESSION['s_default_currency_symbol'],
            $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);
        $no_fee_count = (int) $export_totals->no_fee_count;
        $no_rate_count = (int) $export_totals->no_rate_count;

        if ($segid !== 0) {

            // The segment as the snapshot has it, which must be the one the filters were built from
            $snapshot_segment = DomainMOD\Segment::storedRow($pdo, $segid);
            if ($snapshot_segment === false || $snapshot_segment->segment !== $segment_list) {

                throw new RuntimeException('The segment changed while the export was being made');

            }

            $stmt = $pdo->prepare("
                SELECT count(*)
                FROM segment_data
                WHERE segment_id = :segid
                  AND inactive = '1'");
            $stmt->bindValue('segid', $segid, PDO::PARAM_INT);
            $stmt->execute();
            $totalrows_inactive = $stmt->fetchColumn();

            $stmt = $pdo->prepare("
                SELECT count(*)
                FROM segment_data
                WHERE segment_id = :segid
                  AND missing = '1'");
            $stmt->bindValue('segid', $segid, PDO::PARAM_INT);
            $stmt->execute();
            $totalrows_missing = $stmt->fetchColumn();

            // Worked out from this export's own filters, not read back from the segment's stored flags
            $totalrows_filtered = $domain_list->segmentFilteredCount($segid, $list_filter_sql, $list_filter_params)
                + $table_search_excluded;

            $number_of_domains = $snapshot_segment->number_of_domains;
            $temp_name = $snapshot_segment->name;

        }

        // The custom fields' columns, headings, and types all come from the page's one read of them (checked against
        // the snapshot above)
        $dfd_types = array_column($dfd_fields, 'type_id', 'field_name');
        $dfd_columns_array = array_column($dfd_fields, 'field_name');

        // The creation types and users, read once rather than once for each domain
        $creation_type_names = DomainMOD\Export::creationTypeNames($pdo);
        $user_names = DomainMOD\Export::userNames($pdo);

        $export_file = $export->openStream(_('domain_results'), strtotime($time->stamp()));

        $row_contents = array(_('Domain Search Results Export'));
        $export->writeRow($export_file, $row_contents);

        $export->writeBlankRow($export_file);

        if ($segid == 0) {

            $row_contents = array(
                _('Number of Domains') . ':',
                $total_rows
            );
            $export->writeRow($export_file, $row_contents);

            $row_contents = array(
                _('Total Yearly Cost') . ':',
                $grand_total,
                $_SESSION['s_default_currency']
            );
            $export->writeRow($export_file, $row_contents);

            $row_contents = array(
                _('Average Monthly Cost') . ':',
                $average_monthly,
                $_SESSION['s_default_currency']
            );
            $export->writeRow($export_file, $row_contents);

            foreach (DomainMOD\Export::leftOutRows($no_fee_count, $no_rate_count, _('Domains Without a Fee'), _('Domains Without a Conversion Rate')) as $row_contents) {

                $export->writeRow($export_file, $row_contents);

            }

            $export->writeBlankRow($export_file);

        } else {

            $row_contents = array(
                _('Total Yearly Cost') . ':',
                $grand_total,
                $_SESSION['s_default_currency']
            );
            $export->writeRow($export_file, $row_contents);

            $row_contents = array(
                _('Average Monthly Cost') . ':',
                $average_monthly,
                $_SESSION['s_default_currency']
            );
            $export->writeRow($export_file, $row_contents);

            foreach (DomainMOD\Export::leftOutRows($no_fee_count, $no_rate_count, _('Domains Without a Fee'), _('Domains Without a Conversion Rate')) as $row_contents) {

                $export->writeRow($export_file, $row_contents);

            }

            $export->writeBlankRow($export_file);

        }

        if ($tld != "") {

            $row_contents = array(
                _('TLD'),
                '.' . $tld
            );
            $export->writeRow($export_file, $row_contents);

        }

        if ($segid !== 0) {

            $row_contents = array('[' . _('Segment Results') . ']');
            $export->writeRow($export_file, $row_contents);

            $row_contents = array(
                _('Segment Filter') . ':',
                $temp_name
            );
            $export->writeRow($export_file, $row_contents);

            $row_contents = array(
                _('Domains in Segment') . ':',
                number_format($number_of_domains)
            );
            $export->writeRow($export_file, $row_contents);

            $row_contents = array(
                _('Matching Domains') . ':',
                $total_rows
            );
            $export->writeRow($export_file, $row_contents);

            if ($totalrows_inactive > 0) {

                $row_contents = array(
                    _('Matching But Inactive Domains') . ':',
                    number_format($totalrows_inactive)
                );
                $export->writeRow($export_file, $row_contents);

            }

            if ($totalrows_filtered > 0) {

                $row_contents = array(
                    _('Matching But Filtered Domains') . ':',
                    number_format($totalrows_filtered)
                );
                $export->writeRow($export_file, $row_contents);

            }

            if ($totalrows_missing > 0) {

                $row_contents = array(
                    _('Missing Domains') . ':',
                    number_format($totalrows_missing)
                );
                $export->writeRow($export_file, $row_contents);

            }

        }

        foreach ($search_filter_rows as $row_contents) {

            $export->writeRow($export_file, $row_contents);

        }

        $export->writeBlankRow($export_file);

        unset($row_contents);
        $count = 0;

        $row_contents[$count++] = _('Domain Status');
        $row_contents[$count++] = _('Expiry Date');
        $row_contents[$count++] = _('Initial Fee');
        $row_contents[$count++] = _('Renewal Fee');
        $row_contents[$count++] = _('Transfer Fee');
        $row_contents[$count++] = _('Privacy Fee');
        $row_contents[$count++] = _('Misc Fee');
        $row_contents[$count++] = _('Total Yearly Cost');
        // The same amounts in the fee's own currency, as the Hosting Services export has them
        $row_contents[$count++] = sprintf(_('Initial Fee (%s)'), _('Fee Currency'));
        $row_contents[$count++] = sprintf(_('Renewal Fee (%s)'), _('Fee Currency'));
        $row_contents[$count++] = sprintf(_('Transfer Fee (%s)'), _('Fee Currency'));
        $row_contents[$count++] = sprintf(_('Privacy Fee (%s)'), _('Fee Currency'));
        $row_contents[$count++] = sprintf(_('Misc Fee (%s)'), _('Fee Currency'));
        $row_contents[$count++] = sprintf(_('Total Yearly Cost (%s)'), _('Fee Currency'));
        $row_contents[$count++] = _('Fee Currency');
        $row_contents[$count++] = _('Domain');
        $row_contents[$count++] = _('TLD');
        $row_contents[$count++] = _('Function');
        $row_contents[$count++] = _('Renewal Status');
        $row_contents[$count++] = _('WHOIS Status');
        // The registry status columns (DomainMOD\DomainStatus) come with the 4.27.0 database update
        if ($export_status) {
            foreach (DomainMOD\DomainStatus::exportHeadings() as $heading) $row_contents[$count++] = $heading;
        }
        $row_contents[$count++] = _('Registrar');
        $row_contents[$count++] = _('Registrar Account');
        $row_contents[$count++] = _('Username');
        $row_contents[$count++] = _('DNS Profile');
        $row_contents[$count++] = _('IP Address Name');
        $row_contents[$count++] = _('IP Address');
        $row_contents[$count++] = _('IP Address rDNS');
        // The Live DNS column (DomainMOD\LiveDns) comes with the 4.27.0 database update, and the Hosting Services column
        // with the 5.0.0 one
        if ($export_live_dns) $row_contents[$count++] = _('Live DNS');
        if ($export_health) {
            $row_contents[$count++] = _('Health');
            $row_contents[$count++] = _('Redirects To');
            $row_contents[$count++] = _('Redirect Type');
            $row_contents[$count++] = _('Redirect Result');
            $row_contents[$count++] = _('Redirect Checked');
        }
        if ($links_available) $row_contents[$count++] = _('Hosting Services');
        // The for-sale columns (DomainMOD\DomainInvesting) come with the 5.01.0 database update. The prices are in their
        // own currency, as saved.
        if ($investing_available) {
            $row_contents[$count++] = _('For Sale');
            $row_contents[$count++] = _('Asking Price');
            $row_contents[$count++] = _('Minimum Offer');
            $row_contents[$count++] = _('Sale Currency');
            $row_contents[$count++] = _('Listed On');
        }
        // The offers log's summary (DomainMOD\DomainOffers), whatever the list shows: the number of offers and inquiries,
        // the highest offer in its own currency (with its code in the next column, so no rate is baked into the file),
        // and the latest one's date
        if ($offers_available) {
            $row_contents[$count++] = _('Offers');
            $row_contents[$count++] = _('Highest Offer');
            $row_contents[$count++] = _('Highest Offer Currency');
            $row_contents[$count++] = _('Latest Offer');
        }
        // Renew or Drop's current decision (DomainMOD\RenewalDecision), whatever the list shows, closed domains included
        if ($decision_available) $row_contents[$count++] = _('Renewal Decision');
        $row_contents[$count++] = _('Category');
        $row_contents[$count++] = _('Category Stakeholder');
        $row_contents[$count++] = _('Owner');
        $row_contents[$count++] = _('Notes');
        $row_contents[$count++] = _('Creation Type');
        $row_contents[$count++] = _('Created By');
        $row_contents[$count++] = _('Inserted');
        $row_contents[$count++] = _('Updated');
        $row_contents[$count++] = DomainMOD\Format::toUpper(_('Custom Fields'));

        // The headings are the fields' names, the user's own text
        foreach ($dfd_fields as $row_field) {

            $row_contents[$count++] = $export->protectFormula($row_field['name']);

        }

        $export->writeRow($export_file, $row_contents);

        $export->chunkWritten();

        foreach ($domain_list->exportChunks($list_filter_sql . $table_search['sql'], $table_search['params'] + $list_filter_params) as $result) {

            foreach ($result as $row) {

                /*
                 * A domain with no fee has empty fee cells, as the Hosting Services export shows them, and with a fee but
                 * no conversion rate, the amounts in the user's currency are empty (never the zero that multiplying by a
                 * missing rate would give), while the fee's own-currency amounts are kept, unless the fee's currency no
                 * longer exists, which leaves nothing to label them with (see DomainMOD\Export::feeCells())
                 */
                $fee_cells = DomainMOD\Export::feeCells($row, array($row->initial_fee, $row->renewal_fee, $row->transfer_fee,
                    $row->privacy_fee, $row->misc_fee, $row->total_cost), $row->currency, function ($amount) use ($currency) {
                    return $currency->format($amount, $_SESSION['s_default_currency_symbol'],
                        $_SESSION['s_default_currency_symbol_order'], $_SESSION['s_default_currency_symbol_space']);
                });

                // Blank for any value not listed below, rather than the previous domain's label.
                $domain_status = '';
                $autorenew_status = '';
                $privacy_status = '';

                if ($row->active == "0") {
                    $domain_status = DomainMOD\Format::toUpper(_('Expired'));
                } elseif ($row->active == "1") {
                    $domain_status = DomainMOD\Format::toUpper(_('Active'));
                } elseif ($row->active == "2") {
                    $domain_status = DomainMOD\Format::toUpper(_('Pending (Transfer)'));
                } elseif ($row->active == "3") {
                    $domain_status = DomainMOD\Format::toUpper(_('Pending (Renewal)'));
                } elseif ($row->active == "4") {
                    $domain_status = DomainMOD\Format::toUpper(_('Pending (Other)'));
                } elseif ($row->active == "5") {
                    $domain_status = DomainMOD\Format::toUpper(_('Pending (Registration)'));
                } elseif ($row->active == "10") {
                    $domain_status = DomainMOD\Format::toUpper(_('Sold'));
                }

                if ($row->autorenew == "1") {
                    $autorenew_status = _('Auto-Renewal');
                } elseif ($row->autorenew == "0") {
                    $autorenew_status = _('Manual Renewal');
                }

                if ($row->privacy == "1") {
                    $privacy_status = _('Private');
                } elseif ($row->privacy == "0") {
                    $privacy_status = _('Public');
                }

                unset($row_contents);
                $count = 0;

                $creation_type = DomainMOD\Export::creationTypeName($creation_type_names, $row->creation_type_id);

                $row_contents[$count++] = $domain_status;
                $row_contents[$count++] = $row->expiry_date;
                foreach ($fee_cells as $cell) $row_contents[$count++] = $cell;
                $row_contents[$count++] = $row->domain;
                $row_contents[$count++] = '.' . $row->tld;
                $row_contents[$count++] = $row->function;
                $row_contents[$count++] = $autorenew_status;
                $row_contents[$count++] = $privacy_status;
                if ($export_status) {
                    foreach (DomainMOD\DomainStatus::exportValues($row) as $value) $row_contents[$count++] = $value;
                }
                $row_contents[$count++] = $row->registrar_name;
                $row_contents[$count++] = $row->registrar_name . ', ' . $row->owner_name . '(' . $row->username . ')';
                $row_contents[$count++] = $row->username;
                $row_contents[$count++] = $row->dns_name;
                $row_contents[$count++] = $row->ip_name;
                $row_contents[$count++] = $row->ip;
                $row_contents[$count++] = $row->rdns;
                if ($export_live_dns) $row_contents[$count++] = DomainMOD\LiveDns::exportText($row);
                if ($export_health) {
                    // The addresses are stored as plain ASCII, not HTML-escaped text, so they're never decoded
                    // (Export::decoded() keeps the export from decoding an &amp; in one)
                    $redirect_to = (string) ($row->health_redirect_url ?? '');
                    $row_contents[$count++] = DomainMOD\DomainHealth::exportText($row);
                    $row_contents[$count++] = DomainMOD\Export::decoded(DomainMOD\RedirectCheck::displayUrl($redirect_to));
                    $row_contents[$count++] = $redirect_to === '' ? ''
                        : (DomainMOD\RedirectCheck::typeChoices()[(int) ($row->health_redirect_type ?? 0)] ?? '');
                    $row_contents[$count++] = $redirect_to === '' || ($row->health_redirect_result ?? '') === ''
                        ? '' : DomainMOD\RedirectCheck::resultName($row->health_redirect_result);
                    $row_contents[$count++] = $redirect_to === '' || DomainMOD\Time::isUnset($row->health_redirect_checked ?? '')
                        ? '' : (new DomainMOD\Time())->toUserTimezone($row->health_redirect_checked, 'Y-m-d H:i');
                }
                if ($links_available) {
                    $row_contents[$count++] = implode(', ', array_column((array) ($row->service_names ?? array()), 'name'));
                }
                if ($investing_available) {
                    $row_contents[$count++] = (int) ($row->for_sale ?? 0) === 1 ? _('Yes') : _('No');
                    $row_contents[$count++] = DomainMOD\DomainInvesting::isZero($row->asking_price ?? '0') ? '' : (string) $row->asking_price;
                    $row_contents[$count++] = DomainMOD\DomainInvesting::isZero($row->min_offer ?? '0') ? '' : (string) $row->min_offer;
                    $row_contents[$count++] = (string) ($row->sale_currency ?? '');
                    // The listings, as "Marketplace: URL", separated by " | " (a marketplace's name can't hold a |). The
                    // URLs are stored as plain text, so the names are decoded here and the cell isn't decoded again.
                    $row_contents[$count++] = DomainMOD\Export::decoded(DomainMOD\DomainInvesting::exportListings((array) ($row->listing_names ?? array())));
                }
                if ($offers_available) {
                    $offer_summary = $row->offer_summary ?? null;
                    $row_contents[$count++] = $offer_summary === null ? 0 : (int) $offer_summary['count'];
                    $row_contents[$count++] = $offer_summary === null ? '' : (string) $offer_summary['highest_amount'];
                    $row_contents[$count++] = $offer_summary === null ? '' : (string) $offer_summary['highest_currency'];
                    $row_contents[$count++] = $offer_summary === null ? '' : (string) $offer_summary['latest'];
                }
                if ($decision_available) {
                    $row_contents[$count++] = DomainMOD\RenewalDecision::label((string) ($row->renewal_state ?? ''));
                }
                $row_contents[$count++] = $row->category_name;
                $row_contents[$count++] = $row->stakeholder;
                $row_contents[$count++] = $row->owner_name;
                $row_contents[$count++] = $row->notes;
                $row_contents[$count++] = $creation_type;
                if ($row->created_by == '0') {
                    $row_contents[$count++] = _('Unknown');
                } else {
                    $row_contents[$count++] = DomainMOD\Export::userName($user_names, $row->created_by);
                }
                $row_contents[$count++] = $time->toUserTimezone($row->insert_time);
                $row_contents[$count++] = $time->toUserTimezone($row->update_time);
                $row_contents[$count++] = '';

                if ($dfd_columns_array != "") {

                    foreach ($dfd_columns_array as $column) {

                        // An empty Date or Time Stamp field is blank, as the list shows it
                        if (in_array((string) ($dfd_types[$column] ?? ''), array('4', '5'), true) && DomainMOD\Time::isUnset($row->{DomainMOD\CustomField::listAlias($column)})) {

                            $row_contents[$count++] = '';

                        } else {

                            $row_contents[$count++] = $row->{DomainMOD\CustomField::listAlias($column)};

                        }

                    }

                }

                $export->writeDataRow($export_file, $row_contents);

            }

            $export->chunkWritten();

        }

        $export->finish($total_rows);

    } catch (Throwable $e) {

        $export->fail($e);

    }

    // finish() and fail() both end the request
    exit;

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
$result_supported = $pdo->query("
    SELECT `name`
    FROM api_registrars
    ORDER BY name ASC")->fetchAll();

$supported_registrars = '';
foreach ($result_supported as $row_supported) {

    $supported_registrars .= ', ' . $row_supported->name;

}
$supported_registrars = substr($supported_registrars, 2);

// Double check to make sure there are still no domains in the system
if ($_SESSION['s_has_domain'] == '0') {
    
    $queryB = new DomainMOD\QueryBuild();
    $sql_asset_check = $queryB->singleAsset('domains');
    $_SESSION['s_has_domain'] = $system->checkForRows($sql_asset_check);

}

// Before anything exists, the list walks a new user through the order things are added in: a registrar, then an
// account at it, then domains, one step at a time (Layout::emptyState())
$first_run_link = sprintf(_('See %sFirst Run%s in the User Guide for more.'), '<a target="_blank" href="https://domainmod.org/docs/userguide/first-run/">', '</a>');

// Add Domains Automatically can add the registrar and its account itself (RDAP import), and the Import Queue menu item
// is hidden while the queues are empty, so the two setup messages below are the way in for users who can add domains.
// It's only offered once the database has the RDAP source, as queue/intro.php checks.
$automatic_link = '';
if (($_SESSION['s_read_only'] ?? '') != '1' && ($_SESSION['s_has_registrar'] != '1' || $_SESSION['s_has_registrar_account'] != '1')
    && (new DomainMOD\DomainQueue())->getRdapApiRegistrarId() > 0) {
    $automatic_link = ' ' . sprintf(_('Or use %sAdd Domains Automatically%s, which can add the registrar and account for you.'), '<a href="' . htmlspecialchars($web_root . '/queue/intro.php', ENT_QUOTES, 'UTF-8') . '">', '</a>');
}

if ($_SESSION['s_has_registrar'] != '1') {

    echo $layout->emptyState('bi-building', _('Add a registrar first'), _('Domains belong to a registrar account, so start by adding the registrar you use.') . $automatic_link . ' ' . $first_run_link, '/assets/add/registrar.php', _('Add Registrar'), '/domains/csv-importer/', _('Import from a CSV file instead'), 2, true, true);

}

if ($_SESSION['s_has_registrar_account'] != '1' && $_SESSION['s_has_registrar'] == '1') {

    echo $layout->emptyState('bi-person-badge', _('Add a registrar account next'), _('Add the account you hold at that registrar.') . $automatic_link . ' ' . $first_run_link, '/assets/add/registrar-account.php', _('Add Registrar Account'));

}

if ($_SESSION['s_has_domain'] != '1' && $_SESSION['s_has_registrar'] == '1' && $_SESSION['s_has_registrar_account'] == '1') {

    echo $layout->emptyState('bi-globe2', _('No domains yet'), sprintf(_('Add your first domain, or let %s import them from your registrar.'), SOFTWARE_TITLE) . ' ' . sprintf(_('See %sAdding Domains%s in the User Guide for more ways.'), '<a target="_blank" href="https://domainmod.org/docs/userguide/adding-domains/">', '</a>'), '/domains/add.php', _('Add Domain'), '/queue/intro.php', _('Add Domains Automatically'), 2, true, true);
    $ready_for_domains = 1;

} elseif ($_SESSION['s_has_domain'] == '1' && $_SESSION['s_has_registrar'] == '1' && $_SESSION['s_has_registrar_account'] == '1') {

    $ready_for_domains = 1;

}

/*
 * Server-side processing: the page prints one page of rows, in the default order, and DataTables fetches the others
 * from domains/list-data.php (see js/server-list.js). The page and its size come from the address (the no-JavaScript
 * pager's links), checked as the endpoint checks them, and a page past the end (an old link, after domains were
 * deleted) moves to the last one. A page always starts on a multiple of its size, as DataTables' own paging does.
 */
$list_columns = new DomainMOD\DomainListColumns(DomainMOD\DomainListColumns::sessionCopy($_SESSION), $dfd_fields);
// The offer columns' values, only while one of them is shown (see DomainMOD\DomainList::withOffers())
$domain_list->withOffers($list_columns->hasOfferColumns());
$list_page_sizes = DomainMOD\DomainList::pageSizes($_SESSION['s_number_of_domains']);
$list_length = DomainMOD\DomainList::checkedLength($_GET['length'] ?? '', $list_page_sizes);
$list_start = DomainMOD\DomainList::checkedStart($_GET['start'] ?? 0);
$list_start -= $list_start % $list_length;
if ($list_start >= $total_rows) $list_start = $total_rows > 0 ? (int) (floor(($total_rows - 1) / $list_length) * $list_length) : 0;

$result = $total_rows > 0 ? $domain_list->rows($list_filter_sql, array('sql' => '', 'params' => array()),
    DomainMOD\DomainList::orderSql(array(), $list_columns->sortMap(), $list_columns->defaultOrder()), $list_start,
    $list_length, $list_filter_params) : array();

if ($segid !== 0) {

    $number_of_domains = $segment->getNumberOfDomains($segid);

}

// The status names, as the status menu shows them, so the menu and the status chip always match
$status_names = array('0' => _('Expired'), '1' => _('Active'), '2' => _('Pending (Transfer)'),
    '3' => _('Pending (Renewal)'), '4' => _('Pending (Other)'), '5' => _('Pending (Registration)'), '10' => _('Sold'),
    'LIVE' => _('Live Domains') . ' (' . _('Active') . ' / ' . _('Transfers') . ' / ' . _('Pending') . ')',
    'ALL' => DomainMOD\Format::toUpper(_('All')));

/*
 * The filter toolbar's state (DomainMOD\FilterToolbar): every active filter with its plain-text name for its chip.
 * Each id filter's name is read with one small query, only when that filter is on, and an id that no longer exists
 * still gets a chip.
 */
$filter_toolbar = new DomainMOD\FilterToolbar('domain-filters', $web_root . '/domains/index.php', $web_root . '/domains/index.php');
$filter_name = function ($sql, $id) use ($pdo) {
    $stmt = $pdo->prepare($sql);
    $stmt->bindValue('id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $name = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $name === false ? DomainMOD\FilterToolbar::notFound() : DomainMOD\FilterToolbar::decode($name);
};
if ($_SESSION['s_search_for'] != '') {
    $filter_keyword = DomainMOD\FilterToolbar::decode($_SESSION['s_search_for']);
    $filter_toolbar->addFilter('search_for', $filter_keyword, '', '"' . $filter_keyword . '"', _('Keyword Search'));
}
if ($segid !== 0) $filter_toolbar->addFilter('segid', $segid, 0, $filter_name("SELECT `name` FROM segments WHERE id = :id", $segid), _('Segment'));
$filter_toolbar->addFilter('is_active', $is_active, 'LIVE', $status_names[$is_active] ?? $is_active, _('Status'));
if ($_SESSION['s_start_date'] != '' && $_SESSION['s_start_date'] != 'YYYY-MM-DD') {
    $filter_toolbar->addFilter('daterange', $_SESSION['s_start_date'] . ' - ' . $_SESSION['s_end_date'], '',
        sprintf(_('Expiring: %1$s to %2$s'), $_SESSION['s_start_date'], $_SESSION['s_end_date']));
}
if ($tld != '') $filter_toolbar->addFilter('tld', $tld, '', '.' . $tld, _('TLD'));
if ($rid !== 0) $filter_toolbar->addFilter('rid', $rid, 0, $filter_name("SELECT `name` FROM registrars WHERE id = :id", $rid), _('Registrar'));
if ($raid !== 0) $filter_toolbar->addFilter('raid', $raid, 0, $filter_name("
    SELECT CONCAT(r.name, ', ', o.name, ' (', ra.username, ')')
    FROM registrar_accounts AS ra, registrars AS r, owners AS o
    WHERE ra.registrar_id = r.id
      AND ra.owner_id = o.id
      AND ra.id = :id", $raid), _('Registrar Account'));
if ($dnsid !== 0) $filter_toolbar->addFilter('dnsid', $dnsid, 0, $filter_name("SELECT `name` FROM dns WHERE id = :id", $dnsid), _('DNS Profile'));
if ($ipid !== 0) $filter_toolbar->addFilter('ipid', $ipid, 0, $filter_name("SELECT CONCAT(`name`, ' (', ip, ')') FROM ip_addresses WHERE id = :id", $ipid), _('IP Address'));
if ($hsid !== 0) $filter_toolbar->addFilter('hsid', $hsid, 0, $service_filter_name, _('Hosting Service'));
if ($pcid !== 0) $filter_toolbar->addFilter('pcid', $pcid, 0, $filter_name("SELECT `name` FROM categories WHERE id = :id", $pcid), _('Category'));
if ($oid !== 0) $filter_toolbar->addFilter('oid', $oid, 0, $filter_name("SELECT `name` FROM owners WHERE id = :id", $oid), _('Owner'));
if ($autorenew !== '') $filter_toolbar->addFilter('autorenew', $autorenew, '', DomainMOD\DomainFilters::filterChoices('autorenew')[$autorenew], DomainMOD\DomainFilters::name('autorenew'));
if ($privacy !== '') $filter_toolbar->addFilter('privacy', $privacy, '', DomainMOD\DomainFilters::filterChoices('privacy')[$privacy], DomainMOD\DomainFilters::name('privacy'));
if ($lock !== '') $filter_toolbar->addFilter('lock', $lock, '', DomainMOD\DomainStatus::filterChoices()[$lock], _('Registry Status'));
if ($livedns !== '') $filter_toolbar->addFilter('livedns', $livedns, '', DomainMOD\LiveDns::filterChoices()[$livedns], _('Live DNS'));
if ($health !== '') $filter_toolbar->addFilter('health', $health, '', DomainMOD\DomainHealth::filterChoices()[$health], _('Health'));
if ($redirect !== '') $filter_toolbar->addFilter('redirect', $redirect, '', DomainMOD\DomainHealth::redirectChoices()[$redirect], _('Redirect'));
if ($sslcert !== '') $filter_toolbar->addFilter('sslcert', $sslcert, '', DomainMOD\DomainFilters::filterChoices('sslcert')[$sslcert], DomainMOD\DomainFilters::name('sslcert'));
if ($refresh !== '') $filter_toolbar->addFilter('refresh', $refresh, '', DomainMOD\DomainFilters::filterChoices('refresh')[$refresh], DomainMOD\DomainFilters::name('refresh'));
if ($forsale !== '') $filter_toolbar->addFilter('forsale', $forsale, '', DomainMOD\DomainFilters::filterChoices('forsale')[$forsale], DomainMOD\DomainFilters::name('forsale'));
if ($mpid !== 0) $filter_toolbar->addFilter('mpid', $mpid, 0, $filter_name("SELECT `name` FROM marketplaces WHERE id = :id", $mpid), _('Listed On'));
if ($offers !== '') $filter_toolbar->addFilter('offers', $offers, '', DomainMOD\DomainFilters::filterChoices('offers')[$offers], DomainMOD\DomainFilters::name('offers'));
if ($decision !== '') $filter_toolbar->addFilter('decision', $decision, '', DomainMOD\DomainFilters::filterChoices('decision')[$decision], DomainMOD\DomainFilters::name('decision'));
// The custom field filters' chips, and the keys that let the next request check their fields: the field set's (cff)
// on every address, and the filters' own (cfk) on the state and export addresses
$cf->addChips($filter_toolbar, $cf_state);
if ($cf_state) {
    $filter_toolbar->carry('cff', $cf->fieldsKey());
    $filter_toolbar->carryState('cfk', $cf->filterKey(array_keys($cf_keys)));
}
// The date range picker's inputs (see date-range-picker-footer.inc.php): Expiring Between and the date custom fields
$date_range_fields = array_merge(array('daterange'), $cf->dateKeys());

/*
 * The filter menus: each lists the choices the other filters leave, from the list's filters written on the domains table
 * alone (see DomainList::menuParts()), with its own filter left out. The custom field filters are matched by the domain's
 * id, since the menus don't join the custom field data (see CustomFieldFilter::subquery()).
 */
$cf_menu = $cf->subquery($cf_state, DomainMOD\DomainList::FIELD_DATA_TABLE, DomainMOD\DomainList::FIELD_DATA_ID, 'd.id');
$menu_parts = $domain_list->menuParts($list_state, $filter_search_for, $filter_start_date, $filter_end_date);
$menu_filters = function ($key) use ($menu_parts, $cf_menu) {
    return DomainMOD\DomainList::filterSqlWithout($menu_parts, $key) . $cf_menu['sql'];
};
$menu_rows = function ($sql) use ($pdo, $cf_menu) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($cf_menu['params']);
    $rows = $stmt->fetchAll();
    $stmt->closeCursor();
    return $rows;
};

if ($_SESSION['s_has_domain'] == '1' && $_SESSION['s_has_registrar'] == '1' && $_SESSION['s_has_registrar_account'] == '1') {

    // The no-JavaScript page (expand=1) draws the form as a card under the toolbar instead of in the side panel
    $filter_expanded = ($expand === 1);

    // The segments, for the toolbar's Segments menu and the panel's Segment menu
    $result_segment = $pdo->query("
        SELECT id, `name`
        FROM segments
        ORDER BY `name` ASC")->fetchAll();

    // With no segments, the Segments menu offers to add one, which read-only users can't do
    $segments_link = array('label' => _('Manage Segments'), 'url' => $web_root . '/segments/');
    if (!$result_segment && ($_SESSION['s_read_only'] ?? '') != '1') {
        $segments_menu_link = array('label' => _('Add Segment'), 'url' => $web_root . '/segments/add.php');
    } else {
        $segments_menu_link = $segments_link;
    }
    $filter_toolbar->addMenu('segid', _('Segments'), 'bi-collection',
        array_map(array('DomainMOD\FilterToolbar', 'decode'), array_column($result_segment, 'name', 'id')),
        _('No segments yet'), array($segments_menu_link));

    $filter_toolbar->addLink(_('Changes'), $web_root . '/history/?type=domain', 'bi-clock-history');
    echo $filter_toolbar->toolbar($filter_expanded);
    $list_toolbar_shown = true;
    echo $filter_toolbar->panelTop($filter_expanded);

        echo $form->showFormTop('');
 ?>

        <div><?php
                // KEYWORD SEARCH. The session keeps the keyword HTML-escaped, so it's decoded once here (the field escapes
                // it again), and Apply sends it back unchanged.
                echo $form->showInputText('search_for', _('Keyword Search'), '', DomainMOD\FilterToolbar::decode($_SESSION['s_search_for']), '100', '', '', '', '');


                // SEGMENT
                echo $form->showDropdownTop('segid', _('Segment'), '', '', '');
                echo $form->showDropdownOption('', _('Segment Filter') . ' - ' . DomainMOD\Format::toUpper(_('Off')), 'null');
                foreach ($result_segment as $row_segment) {

                    echo $form->showDropdownOption($row_segment->id, $row_segment->name, $segid);

                }
                echo $filter_toolbar->keepOption('segid', array_column($result_segment, 'id'));
                echo $form->showDropdownBottom('<div class="domainmod-filter-link"><a href="'
                    . htmlspecialchars($segments_link['url'], ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars($segments_link['label'], ENT_QUOTES, 'UTF-8') . '</a></div>');


                // STATUS
                $result_active = $menu_rows("
                SELECT active, count(*) AS total_count
                FROM domains AS d
                WHERE d.id != '0'
                  " . $menu_filters('is_active') . "
                GROUP BY active
                ORDER BY active asc");

                echo $form->showDropdownTop('is_active', _('Status'), '', '', '');
                echo $form->showDropdownOption('LIVE', _('Live Domains') . ' (' . _('Active') . ' / ' . _('Transfers') . ' / ' . _('Pending') . ')', 'LIVE');
                foreach ($result_active as $row_active) {

                    $display_text = $row_active->active;

                    if ($row_active->active == "0") {
                        $display_text = _('Expired');
                    } elseif ($row_active->active == "1") {
                        $display_text = _('Active');
                    } elseif ($row_active->active == "2") {
                        $display_text = _('Pending (Transfer)');
                    } elseif ($row_active->active == "3") {
                        $display_text = _('Pending (Renewal)');
                    } elseif ($row_active->active == "4") {
                        $display_text = _('Pending (Other)');
                    } elseif ($row_active->active == "5") {
                        $display_text = _('Pending (Registration)');
                    } elseif ($row_active->active == "10") {
                        $display_text = _('Sold');
                    }

                    /* TODO: This needs to be fixed, but it's going to be a very big refactoring job, and this is the best temporary band-aid solution. */
                    /*
                     * The problem is that the showDropdownOptionJump method uses the == comparison operator instead of ===,
                     * so 0 technically equals "LIVE", and Expired gets selected in the dropdown menu by default, since it
                     * overrides the actual "LIVE" option.
                     *
                     * It would be easy to just change the == operator to ===, however this may break other instances of
                     * the method, so to fix this properly it's going to take some time.
                     *
                     * This issue also exists on the main SSL page.
                     *
                     * START
                     */
                    if ($row_active->active === 0) $row_active->active = '0';
                    /*
                     * END
                     */

                    echo $form->showDropdownOption($row_active->active, $display_text, $is_active);

                }
                echo $form->showDropdownOption('ALL', DomainMOD\Format::toUpper(_('All')), $is_active);
                echo $filter_toolbar->keepOption('is_active', array_merge(array('LIVE', 'ALL'), array_map('strval', array_column($result_active, 'active'))));
                echo $form->showDropdownBottom('');


                // EXPIRING BETWEEN
                echo $form->showInputText('daterange', _('Expiring Between'), '', $daterange, '23', '', '', '', '');


                // TLD
                $result_tld = $menu_rows("
                SELECT tld, count(*) AS total_tld_count
                FROM domains AS d
                WHERE 1 = 1
                  " . $menu_filters('tld') . "
                GROUP BY tld
                ORDER BY tld asc");

                echo $form->showDropdownTop('tld', _('TLD'), '', '', '');
                echo $form->showDropdownOption('', _('TLD') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                foreach ($result_tld as $row_tld) {

                    echo $form->showDropdownOption($row_tld->tld, $row_tld->tld, $tld);

                }
                echo $filter_toolbar->keepOption('tld', array_column($result_tld, 'tld'));
                echo $form->showDropdownBottom('');


                // REGISTRAR
                $result_registrar = $menu_rows("
                SELECT r.id, r.name
                FROM registrars AS r, domains AS d
                WHERE r.id = d.registrar_id
                  " . $menu_filters('rid') . "
                GROUP BY r.name
                ORDER BY r.name asc");

                echo $form->showDropdownTop('rid', _('Registrar'), '', '', '');
                echo $form->showDropdownOption('', _('Registrar') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                foreach ($result_registrar as $row_registrar) {

                    echo $form->showDropdownOption($row_registrar->id, $row_registrar->name, $rid);

                }
                echo $filter_toolbar->keepOption('rid', array_column($result_registrar, 'id'));
                echo $form->showDropdownBottom('');


                // REGISTRAR ACCOUNT
                $result_account = $menu_rows("
                SELECT ra.id AS ra_id, ra.username, r.name AS r_name, o.name AS o_name
                FROM registrar_accounts AS ra, registrars AS r, owners AS o, domains AS d
                WHERE ra.registrar_id = r.id
                  AND ra.owner_id = o.id
                  AND ra.id = d.account_id
                  " . $menu_filters('raid') . "
                GROUP BY r.name, o.name, ra.username
                ORDER BY r.name asc, o.name asc, ra.username asc");

                echo $form->showDropdownTop('raid', _('Registrar Account'), '', '', '');
                echo $form->showDropdownOption('', _('Registrar Account') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                foreach ($result_account as $row_account) {

                    echo $form->showDropdownOption($row_account->ra_id, $row_account->r_name . ', ' . $row_account->o_name . ' (' . $row_account->username . ')', $raid);

                }
                echo $filter_toolbar->keepOption('raid', array_column($result_account, 'ra_id'));
                echo $form->showDropdownBottom('');


                // DNS
                $result_dns = $menu_rows("
                SELECT dns.id, dns.name
                FROM dns AS dns, domains AS d
                WHERE dns.id = d.dns_id
                  " . $menu_filters('dnsid') . "
                GROUP BY dns.name
                ORDER BY dns.name asc");

                echo $form->showDropdownTop('dnsid', _('DNS Profile'), '', '', '');
                echo $form->showDropdownOption('', _('DNS Profile') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                foreach ($result_dns as $row_dns) {

                    echo $form->showDropdownOption($row_dns->id, $row_dns->name, $dnsid);

                }
                echo $filter_toolbar->keepOption('dnsid', array_column($result_dns, 'id'));
                echo $form->showDropdownBottom('');


                // IP ADDRESS
                $result_ip = $menu_rows("
                SELECT ip.id, ip.name, ip.ip
                FROM ip_addresses AS ip, domains AS d
                WHERE ip.id = d.ip_id
                  " . $menu_filters('ipid') . "
                GROUP BY ip.name
                ORDER BY ip.name asc");

                echo $form->showDropdownTop('ipid', _('IP Address'), '', '', '');
                echo $form->showDropdownOption('', _('IP Address') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                foreach ($result_ip as $row_ip) {

                    echo $form->showDropdownOption($row_ip->id, $row_ip->name . ' (' . $row_ip->ip . ')', $ipid);

                }
                echo $filter_toolbar->keepOption('ipid', array_column($result_ip, 'id'));
                echo $form->showDropdownBottom('');


                // HOSTING SERVICE (once the 5.0.0 update has added a domain's hosting links)
                if ($links_available) {

                    // The services linked to any domain the other filters leave, one option per service (two services
                    // can share a name), labelled as the domain pages' service menu labels them
                    $result_service = $menu_rows("
                    SELECT hs.id
                    FROM hosting_services AS hs
                    JOIN domain_hosting_services AS dhs ON dhs.service_id = hs.id
                    JOIN domains AS d ON d.id = dhs.domain_id
                    WHERE 1 = 1
                      " . $menu_filters('hsid') . "
                    GROUP BY hs.id");
                    $service_menu = DomainMOD\Hosting::serviceLabels($pdo, array_map('intval', array_column($result_service, 'id')));

                    echo $form->showDropdownTop('hsid', _('Hosting Service'), '', '', '');
                    echo $form->showDropdownOption('', _('Hosting Service') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                    // TRANSLATORS: A Domains list filter choice: the domains that have no hosting service
                    echo $form->showDropdownOption(DomainMOD\DomainList::NO_SERVICE, _('None'), $hsid);
                    foreach ($service_menu as $service_id => $service_label) {

                        echo $form->showDropdownOption($service_id, $service_label, $hsid);

                    }
                    echo $filter_toolbar->keepOption('hsid', array_merge(array(DomainMOD\DomainList::NO_SERVICE), array_keys($service_menu)));
                    echo $form->showDropdownBottom('');

                }


                // CATEGORY
                $result_category = $menu_rows("
                SELECT c.id, c.name
                FROM categories AS c, domains AS d
                WHERE c.id = d.cat_id
                  " . $menu_filters('pcid') . "
                GROUP BY c.name
                ORDER BY c.name asc");

                echo $form->showDropdownTop('pcid', _('Category'), '', '', '');
                echo $form->showDropdownOption('', _('Category') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                foreach ($result_category as $row_category) {

                    echo $form->showDropdownOption($row_category->id, $row_category->name, $pcid);

                }
                echo $filter_toolbar->keepOption('pcid', array_column($result_category, 'id'));
                echo $form->showDropdownBottom('');


                // OWNER
                $result_owner = $menu_rows("
                SELECT o.id, o.name
                FROM owners AS o, domains AS d
                WHERE o.id = d.owner_id
                  " . $menu_filters('oid') . "
                GROUP BY o.name
                ORDER BY o.name asc");

                echo $form->showDropdownTop('oid', _('Owner'), '', '', '');
                echo $form->showDropdownOption('', _('Owner') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                foreach ($result_owner as $row_owner) {

                    echo $form->showDropdownOption($row_owner->id, $row_owner->name, $oid);

                }
                echo $filter_toolbar->keepOption('oid', array_column($result_owner, 'id'));
                echo $form->showDropdownBottom('');


                // AUTO-RENEWAL (DomainMOD\DomainFilters)
                echo $form->showDropdownTop('autorenew', DomainMOD\DomainFilters::name('autorenew'), '', '', '');
                echo $form->showDropdownOption('', DomainMOD\DomainFilters::name('autorenew') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                foreach (DomainMOD\DomainFilters::filterChoices('autorenew') as $autorenew_value => $autorenew_label) {

                    echo $form->showDropdownOption($autorenew_value, $autorenew_label, $autorenew);

                }
                echo $form->showDropdownBottom('');


                // WHOIS PRIVACY (DomainMOD\DomainFilters)
                echo $form->showDropdownTop('privacy', DomainMOD\DomainFilters::name('privacy'), '', '', '');
                echo $form->showDropdownOption('', DomainMOD\DomainFilters::name('privacy') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                foreach (DomainMOD\DomainFilters::filterChoices('privacy') as $privacy_value => $privacy_label) {

                    echo $form->showDropdownOption($privacy_value, $privacy_label, $privacy);

                }
                echo $form->showDropdownBottom('');


                // REGISTRY STATUS (DomainMOD\DomainStatus): a fixed list, once the 4.27.0 database update is done
                if ($domain_list->hasStatusColumns()) {

                    echo $form->showDropdownTop('lock', _('Registry Status'), '', '', '');
                    echo $form->showDropdownOption('', _('Registry Status') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                    foreach (DomainMOD\DomainStatus::filterChoices() as $lock_value => $lock_label) {

                        echo $form->showDropdownOption($lock_value, $lock_label, $lock);

                    }
                    echo $form->showDropdownBottom('');

                }


                // LIVE DNS (DomainMOD\LiveDns): a fixed list of badges, once the 4.27.0 database update is done
                if ($domain_list->hasLiveDns()) {

                    echo $form->showDropdownTop('livedns', _('Live DNS'), '', '', '');
                    echo $form->showDropdownOption('', _('Live DNS') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                    foreach (DomainMOD\LiveDns::filterChoices() as $livedns_value => $livedns_label) {

                        echo $form->showDropdownOption($livedns_value, $livedns_label, $livedns);

                    }
                    echo $form->showDropdownBottom('');

                }


                // HEALTH (DomainMOD\DomainHealth): fixed choices, once the 5.01.0 database update is done and a check counts
                if (DomainMOD\DomainHealth::builtChecks($pdo)) {

                    echo $form->showDropdownTop('health', _('Health'), '', '', '');
                    echo $form->showDropdownOption('', _('Health') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                    foreach (DomainMOD\DomainHealth::filterChoices() as $health_value => $health_label) {

                        echo $form->showDropdownOption($health_value, $health_label, $health);

                    }
                    echo $form->showDropdownBottom('');

                }


                // REDIRECT (DomainMOD\DomainHealth), while the Redirect check is on and its table is there
                if (DomainMOD\DomainHealth::redirectShown($pdo)) {

                    echo $form->showDropdownTop('redirect', _('Redirect'), '', '', '');
                    echo $form->showDropdownOption('', _('Redirect') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                    foreach (DomainMOD\DomainHealth::redirectChoices() as $redirect_value => $redirect_label) {

                        echo $form->showDropdownOption($redirect_value, $redirect_label, $redirect);

                    }
                    echo $form->showDropdownBottom('');

                }


                // SSL CERTIFICATE (DomainMOD\DomainFilters)
                echo $form->showDropdownTop('sslcert', DomainMOD\DomainFilters::name('sslcert'), '', '', '');
                echo $form->showDropdownOption('', DomainMOD\DomainFilters::name('sslcert') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                foreach (DomainMOD\DomainFilters::filterChoices('sslcert') as $sslcert_value => $sslcert_label) {

                    echo $form->showDropdownOption($sslcert_value, $sslcert_label, $sslcert);

                }
                echo $form->showDropdownBottom('');


                // REFRESH STATUS (DomainMOD\DomainFilters), once the 4.27.0 database update has added its table
                if (DomainMOD\DomainFilters::isAvailable('refresh', $pdo)) {

                    echo $form->showDropdownTop('refresh', DomainMOD\DomainFilters::name('refresh'), '', '', '');
                    echo $form->showDropdownOption('', DomainMOD\DomainFilters::name('refresh') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                    foreach (DomainMOD\DomainFilters::filterChoices('refresh') as $refresh_value => $refresh_label) {

                        echo $form->showDropdownOption($refresh_value, $refresh_label, $refresh);

                    }
                    echo $form->showDropdownBottom('');

                }


                // FOR SALE and LISTED ON (DomainMOD\DomainFilters and DomainMOD\DomainInvesting), once the 5.01.0 database
                // update has added the for-sale columns and listings
                if ($investing_available) {

                    echo $form->showDropdownTop('forsale', DomainMOD\DomainFilters::name('forsale'), '', '', '');
                    echo $form->showDropdownOption('', DomainMOD\DomainFilters::name('forsale') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                    foreach (DomainMOD\DomainFilters::filterChoices('forsale') as $forsale_value => $forsale_label) {

                        echo $form->showDropdownOption($forsale_value, $forsale_label, $forsale);

                    }
                    echo $form->showDropdownBottom('');

                    $result_marketplace = $menu_rows("
                    SELECT m.id, m.name
                    FROM marketplaces AS m
                    WHERE EXISTS (SELECT 1 FROM domain_listings AS mdl, domains AS d
                                  WHERE mdl.marketplace_id = m.id
                                    AND d.id = mdl.domain_id
                                    " . $menu_filters('mpid') . ")
                    ORDER BY m.name asc");

                    echo $form->showDropdownTop('mpid', _('Listed On'), '', '', '');
                    echo $form->showDropdownOption('', _('Listed On') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                    foreach ($result_marketplace as $row_marketplace) {

                        echo $form->showDropdownOption($row_marketplace->id, $row_marketplace->name, $mpid);

                    }
                    echo $filter_toolbar->keepOption('mpid', array_column($result_marketplace, 'id'));
                    echo $form->showDropdownBottom('');

                }


                // OFFERS (DomainMOD\DomainFilters and DomainMOD\DomainOffers), once the 5.01.0 database update has added the
                // offers log
                if ($offers_available) {

                    echo $form->showDropdownTop('offers', DomainMOD\DomainFilters::name('offers'), '', '', '');
                    echo $form->showDropdownOption('', DomainMOD\DomainFilters::name('offers') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                    foreach (DomainMOD\DomainFilters::filterChoices('offers') as $offers_value => $offers_label) {

                        echo $form->showDropdownOption($offers_value, $offers_label, $offers);

                    }
                    echo $form->showDropdownBottom('');

                }


                // RENEWAL DECISION (DomainMOD\DomainFilters and DomainMOD\RenewalDecision), once the database update has
                // added Renew or Drop's columns
                if ($decision_available) {

                    echo $form->showDropdownTop('decision', DomainMOD\DomainFilters::name('decision'), '', '', '');
                    echo $form->showDropdownOption('', DomainMOD\DomainFilters::name('decision') . ' - ' . DomainMOD\Format::toUpper(_('All')), 'null');
                    foreach (DomainMOD\DomainFilters::filterChoices('decision') as $decision_value => $decision_label) {

                        echo $form->showDropdownOption($decision_value, $decision_label, $decision);

                    }
                    echo $form->showDropdownBottom('');

                }


                // CUSTOM FIELDS
                echo $cf->panelHtml($form, $cf_state); ?>

                <div class="d-flex flex-wrap gap-2 domainmod-filter-actions">
                    <?php echo $form->showSubmitButton(_('Apply filters'), '', ''); ?>
                    <a class="btn btn-outline-secondary" href="<?php echo htmlspecialchars($web_root . '/domains/index.php', ENT_QUOTES, 'UTF-8'); ?>"><?php echo _('Clear filters'); ?></a>
                </div><?php

                echo $form->showFormBottom(''); ?>
        </div><?php

    echo $filter_toolbar->panelBottom($filter_expanded);

}

if ($segid !== 0) {

    $stmt = $pdo->prepare("
        SELECT count(*)
        FROM segment_data
        WHERE segment_id = :segid
          AND inactive = '1'");
    $stmt->bindValue('segid', $segid, PDO::PARAM_INT);
    $stmt->execute();
    $totalrows_inactive = $stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT count(*)
        FROM segment_data
        WHERE segment_id = :segid
          AND missing = '1'");
    $stmt->bindValue('segid', $segid, PDO::PARAM_INT);
    $stmt->execute();
    $totalrows_missing = $stmt->fetchColumn();

    // Worked out from the list's own filters, not read back from the segment's stored flags
    $totalrows_filtered = $domain_list->segmentFilteredCount($segid, $list_filter_sql, $list_filter_params);

    // The segment's summary as facts, with a link to each of its three results lists (domains/results.php) that has any
    $segment_facts = array(
        array('label' => _('Domains in Segment'), 'value' => number_format($number_of_domains)),
        array('label' => _('Matching Domains'), 'value' => number_format($total_rows)));
    if ($result) {
        $segment_facts[] = array('label' => _('Total Yearly Cost'), 'value' => $grand_total . ' ' . $_SESSION['s_default_currency'],
            'ltr' => true);
        $segment_facts[] = array('label' => _('Average Monthly Cost'), 'value' => $average_monthly . ' ' . $_SESSION['s_default_currency'],
            'ltr' => true);
    }
    // The segment's domains that the Total Yearly Cost leaves out, said under its summary, as under the list's own total
    $segment_left_out = $result ? (new DomainMOD\FeeNotes(($_SESSION['s_read_only'] ?? '') == '1'))->listLines('domains',
        $no_fee_count, $no_rate_count, $no_currency_count, $filter_toolbar->activeCount() > 0) : '';
    foreach (array('inactive' => array(_('Matching But Inactive Domains'), $totalrows_inactive),
                 'filtered' => array(_('Matching But Filtered Domains'), $totalrows_filtered),
                 'missing' => array(_('Missing Domains'), $totalrows_missing)) as $results_type => $results_fact) {
        if ($results_fact[1] > 0) {
            $segment_facts[] = array('label' => $results_fact[0], 'value' => number_format($results_fact[1]),
                'url' => 'results.php?type=' . $results_type . '&segid=' . $segid, 'link_label' => _('View'));
        }
    }
    echo $layout->factList($segment_facts);
    if ($segment_left_out !== '') echo '<p>' . $segment_left_out . '</p>';

}

// Without the filters' toolbar (before any domains exist), the Changes button goes in the page header, so the
// history stays a click away once the last one is deleted
$list_toolbar_shown = $list_toolbar_shown ?? false;
if (!$list_toolbar_shown) $layout->addPageAction(_('Changes'), $web_root . '/history/?type=domain', 'bi-clock-history');

if ($result) {

    // The page's actions, drawn in the page header (see Layout::renderPageActions()). Layout leaves the Add button
    // and its menu out for read-only users.
    $layout->setPageAddAction(_('Add Domain'), 'add.php');
    $layout->addPageAddMenuItem(_('Add Domains Automatically'), $web_root . '/queue/intro.php', 'bi-magic');
    $layout->addPageAddMenuItem(_('CSV Importer'), $web_root . '/domains/csv-importer/', 'bi-filetype-csv');
    // Both keep their ids, since js/server-list.js adds the table's search box to their links (dt_search). The Raw List
    // link always names the list it was made for, its saved query and bound values (dt_list), its type (dt_type), and
    // its custom field filters' key (dt_cfk), so raw.php never shows another tab's list or an old custom field filter.
    $raw_list_url = $web_root . '/raw.php?' . http_build_query(array(
        'dt_list' => DomainMOD\DomainList::savedListKey($raw_list_from_sql, $list_filter_params), 'dt_type' => 'domains',
        'dt_cfk' => $cf->filterKey(array_keys($cf_keys))), '', '&');
    $layout->addPageAction(_('Raw List'), $raw_list_url, 'bi-list-ul', array('target' => '_blank', 'id' => 'domain-list-raw'));
    // The export carries the filters the list is showing (FilterToolbar::exportUrl()), so it matches after Apply Filters too
    // It also carries the health signature, so an export with a Health or Redirect filter is only made under the same one
    $layout->addPageAction(_('Export'), $filter_toolbar->exportUrl() . '&' . http_build_query(array('hsig' => $health_signature), '', '&'),
        'bi-download', array('id' => 'domain-list-export')); ?>

    <?php // With a segment, the Total Yearly Cost is in the segment's summary above
    if ($segid === 0) { ?>
        <strong><?php echo _('Number of Domains'); ?>:</strong> <?php echo number_format($total_rows); ?><BR>
        <strong><?php echo _('Total Yearly Cost'); ?>:</strong> <?php echo htmlentities($grand_total, ENT_QUOTES, 'UTF-8'); ?> <?php echo htmlentities($_SESSION['s_default_currency'], ENT_QUOTES, 'UTF-8'); ?><BR>
        <strong><?php echo _('Average Monthly Cost'); ?>:</strong> <?php echo htmlentities($average_monthly, ENT_QUOTES, 'UTF-8'); ?> <?php echo htmlentities($_SESSION['s_default_currency'], ENT_QUOTES, 'UTF-8'); ?><BR><?php

        // The domains with no fee or no conversion rate are listed, with "No fee" or "No rate", but can't be costed,
        // so the total leaves them out (see DomainMOD\FeeNotes)
        $list_left_out = (new DomainMOD\FeeNotes(($_SESSION['s_read_only'] ?? '') == '1'))->listLines('domains', $no_fee_count,
            $no_rate_count, $no_currency_count, $filter_toolbar->activeCount() > 0);
        if ($list_left_out !== '') echo '<BR>' . $list_left_out; ?>
        <BR>

    <?php }

    if ($total_rows) {

        /*
         * Server-side processing (see js/server-list.js): the columns and cells come from DomainListColumns, as the
         * endpoint's do, and the table carries what the script needs, the endpoint's address with the list's whole state
         * (so another tab's filters can't change this tab's rows), the columns, the counts, the page, and its size.
         */
        $list_state_url = $filter_toolbar->stateUrl();
        $list_query = (string) parse_url($list_state_url, PHP_URL_QUERY);
        $list_data_url = $web_root . '/domains/list-data.php?' . ($list_query !== '' ? $list_query . '&' : '')
            . http_build_query(array('layout' => $list_columns->layoutKey(), 'hsig' => $health_signature), '', '&');
        $list_config = array(
            'url' => $list_data_url,
            // Each column carries its class (ListColumns::columnClass()) for the list's styles
            // (css/datatables/domains-main.css), which DataTables adds to the cells it draws
            'columns' => array_map(function ($column) use ($list_columns) {
                return array('orderable' => (bool) $column['sort'], 'control' => $column['key'] === 'control',
                    'className' => $list_columns->columnClass($column));
            }, $list_columns->columns()),
            // The list's styles cut long values short, so the script gives a cut-short cell its full text as a tooltip
            'cellTitles' => true,
            // Every column stays, and the table scrolls sideways in its own box instead of folding columns away
            'responsive' => false,
            'order' => $list_columns->defaultOrder(),
            'start' => $list_start,
            'length' => $list_length,
            'sizes' => $list_page_sizes['sizes'],
            'total' => $total_rows,
            'messages' => array(
                'error' => _("That didn't work. Please reload the page and try again."),
                'signin' => _('Your session has ended. Please sign in again.'),
                'signinLink' => _('Sign In'),
                'reload' => _('Your display settings have changed. Reload the page to see them.'),
                'filterReload' => _('A custom field in your filters was changed or deleted. Reload the page to see the list without your custom field filters.'),
                'reloadLink' => _('Reload'),
                'close' => _('Close'),
                'paging' => sprintf(_('Pages of %s'), _('Domains')),
                'scroll' => _('Domains'),
            ),
            'signinUrl' => $web_root . '/',
            // Where each Reload link goes: the list's whole state when Display Settings changed, and the state without the
            // custom field filters when one of their fields changed (see js/server-list.js)
            'reloadUrl' => $list_state_url,
            'filterReloadUrl' => $filter_toolbar->stateUrl('search_for', 'daterange', array(), array_keys($cf_keys)),
            // The links that follow the search box (by id), and what each carries with it (see raw.php)
            'searchLinks' => array(
                'domain-list-raw' => array('dt_layout' => $list_columns->layoutKey()),
                'domain-list-export' => array('dt_layout' => $list_columns->layoutKey()),
            ),
        );
        $today = $time->userToday(); // for marking past expiry dates, in the user's time zone ?>

        <div id="<?php echo $slug; ?>-message"></div>
        <?php // The table's scroll box, for when JavaScript is off (js/server-list.js gives DataTables its own) ?>
        <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('Domains'), ENT_QUOTES, 'UTF-8'); ?>">
        <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>" data-domainmod-list="<?php echo htmlspecialchars(json_encode($list_config), ENT_QUOTES, 'UTF-8'); ?>">
            <thead>
            <tr>
                <?php // The headings, as ListColumns::headerCells() prints them
                foreach ($list_columns->headerCells() as $header_cell) {
                    echo $header_cell;
                } ?>
            </tr>
            </thead>
            <tbody>
            <?php // Each cell has its column's class, as the headings do, for when JavaScript is off
            $list_cell_classes = array_map(array($list_columns, 'columnClass'), $list_columns->columns());
            foreach ($result as $row) { ?>
                <tr>
                    <?php foreach ($list_columns->cells($row, $today) as $index => $cell) { ?>
                        <td class="<?php echo $list_cell_classes[$index]; ?>"><?php echo $cell; ?></td>
                    <?php } ?>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        </div>
        <?php echo $layout->listPager($total_rows, $list_start, $list_length, $list_state_url, sprintf(_('Pages of %s'), _('Domains'))); ?>
        <?php echo $layout->statusLegend(DomainMOD\DomainListColumns::legendBadges()); ?>
        <BR><?php

    }

} else {

    $ready_for_domains = $ready_for_domains ?? 0;

    // With no domains at all, the "No domains yet" empty state above already offers the ways to add them
    if ($ready_for_domains === 1 && $_SESSION['s_has_domain'] == '1') {

        $layout->setPageAddAction(_('Add Domain'), 'add.php');
        $layout->addPageAddMenuItem(_('Add Domains Automatically'), $web_root . '/queue/intro.php', 'bi-magic');
        $layout->addPageAddMenuItem(_('CSV Importer'), $web_root . '/domains/csv-importer/', 'bi-filetype-csv');

    }

    if ($_SESSION['s_has_domain'] == '1' && $_SESSION['s_has_registrar'] == '1' && $_SESSION['s_has_registrar_account'] == '1') {

        // Domains exist but none are listed. Which empty state shows depends on why (see the empty states plan).
        $domain_filters_active = $segid !== 0 || $pcid !== 0 || $oid !== 0 || $dnsid !== 0 || $ipid !== 0 || $hsid !== 0
            || $rid !== 0 || $raid !== 0 || $tld != '' || $list_has_range || $list_has_search || $is_active != 'LIVE'
            || $cf_state !== array() || $lock !== '' || $livedns !== '' || $health !== '' || $redirect !== '' || $autorenew !== '' || $privacy !== '' || $sslcert !== ''
            || $refresh !== '' || $forsale !== '' || $mpid !== 0 || $offers !== '' || $decision !== '';

        // The list shows every domain, with or without a fee, so a domain the filters match that doesn't show was dropped
        // by one of the list's other joins (such as missing custom field data). This count reads
        // the domains table alone, with the filter menus' conditions (written on its own columns, such as its stored IP
        // address id, see menuParts()), so no domain drops out of it, even one whose IP address or custom field data
        // row is gone, to tell "nothing matches" apart from "some can't be listed".
        $domains_without_list_joins = "
            FROM domains AS d
            WHERE 1 = 1";

        // A domain that can't be listed is missing some of its details, which a backup can bring back. Only
        // administrators can restore one, so everyone else is pointed to them.
        $unlisted_empty_state = function () use ($layout) {
            $text = ($_SESSION['s_is_admin'] ?? 0) == 1
                ? _('Some of their details are missing, such as their custom field data. Restoring a backup can bring them back.')
                : _('Some of their details are missing. Ask your administrator to look into it.');
            return $layout->emptyState('bi-exclamation-triangle', _("Some domains can't be listed"), $text);
        };

        if (!$domain_filters_active) {

            $live_domains = (int) $pdo->query("SELECT count(*) FROM domains WHERE active IN ('1', '2', '3', '4', '5', '6', '7', '8', '9')")->fetchColumn();

            if ($live_domains === 0) {

                echo $layout->emptyState('bi-archive', _('No live domains'), _('Your domains are all expired, sold, or inactive.'), '', '', '/domains/index.php?is_active=ALL', _('Show all domains'));

            } else {

                echo $unlisted_empty_state();

            }

        } else {

            $stmt = $pdo->prepare("SELECT count(*)" . $domains_without_list_joins . DomainMOD\DomainList::filterSql($menu_parts) . $cf_menu['sql']);
            $stmt->execute($cf_menu['params']);
            $filtered_domains = (int) $stmt->fetchColumn();
            $stmt->closeCursor();

            if ($filtered_domains > 0) {

                echo $unlisted_empty_state();

            } else {

                echo $layout->emptyState('bi-search', _('No domains match your filters'), _('Try changing or clearing the filters.'), '', '', '/domains/index.php', _('Clear filters'));

            }

        }

    }

}

// While any domain is for sale, a For Sale button opens the Domains for Sale page (a page and a CSV to upload anywhere),
// whatever the filters are. Like the Changes button, it stays when the filters leave the list empty.
if ($investing_available && DomainMOD\DomainInvesting::forSaleCount($pdo) > 0) {
    $layout->addPageAction(_('For Sale'), $web_root . '/domains/for-sale.php', 'bi-tag');
}
// Renew or Drop, once the database update adds its decision columns (see DomainMOD\RenewOrDropReport)
if (DomainMOD\RenewalDecision::isAvailable($pdo)) {
    $layout->addPageAction(_('Renew or Drop'), $web_root . '/domains/renew-or-drop.php', 'bi-signpost-split');
} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php';  //@formatter:on ?>
<?php require_once DIR_INC . '/layout/date-range-picker-footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/filter-auto-apply.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/server-list.js'); ?>"></script>
</body>
</html>
