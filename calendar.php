<?php
/**
 * /calendar.php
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
require_once __DIR__ . '/_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';
require_once DIR_INC . '/config-demo.inc.php';

/*
 * The private calendar feed (see DomainMOD\CalendarFeed): a user's renewal dates as an iCalendar file, for calendar apps
 * that subscribe by URL, at <full_url>/calendar.php?feed=<token>. It runs without a session (no cookie, no CSRF check,
 * and none of head.inc.php's HTML headers), beside cron.php. The restore gate has already run from init.inc.php, so no
 * feed is read while a restore or an upgrade holds the lock. After that, the checks in order: the method (405), the demo
 * (404), the database version (503 while the upgrade is waiting, before anything else reads the database), then the
 * feature and the administrator setting, HTTPS, and the token and its owner (all the same 404, so the answer never says
 * whether a token was ever valid).
 */

// A refusal: a short plain text body, never cached, and nothing that says why
$refuse = function ($status, $retry_after = 0) {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex');
    if ($retry_after > 0) header('Retry-After: ' . (int) $retry_after);
    if ($status === 405) header('Allow: GET, HEAD');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') exit;
    if ($status === 404) {
        echo _('This calendar feed was not found.') . "\n";
    } elseif ($status === 405) {
        echo _('This calendar feed can only be read.') . "\n";
    } else {
        echo _('The calendar feed is busy. Please try again later.') . "\n";
    }
    exit;
};

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
if (!DomainMOD\CalendarFeed::methodAllowed($method)) $refuse(405);
if (DEMO_INSTALLATION == true) $refuse(404);

// New code can expect database changes that only the upgrade makes, so the feed waits until it has run, as cron.php does.
// A database that can't be reached answers 503 too.
try {
    $deeb = DomainMOD\Database::getInstance();
    $system = new DomainMOD\System();
    $pdo = $deeb->cnxx;
    $db_version = $system->getDbVersion();
    $debug_mode = $system->getDebugMode();
} catch (Throwable $e) {
    $refuse(503, 60);
}
if ($db_version !== SOFTWARE_VERSION) $refuse(503, 3600);

// Log reads DEBUG_MODE, which debug.inc.php defines on a page (this page doesn't load it, since its CSRF check needs a
// session)
define('DEBUG_MODE', $debug_mode);

// A database error in these reads answers 503, so the calendar app tries again later
try {

    if (!DomainMOD\CalendarFeed::availableOrThrow($pdo)) $refuse(404);
    $settings = DomainMOD\CalendarFeed::feedSettings($pdo);
    if (!$settings['allowed']) $refuse(404);

    // HTTPS only: a token sent over plain HTTP is never confirmed (see DomainMOD\TwoFactor::isHttps())
    $full_url = $settings['full_url'];
    if (!DomainMOD\TwoFactor::isHttps($full_url)) $refuse(404);

    $feed = DomainMOD\CalendarFeed::findByToken($pdo, $_GET['feed'] ?? null);
    if (!$feed) $refuse(404);

    // Hosting services and SSL order dates come with every version the feed runs on, so either check answering false
    // here is a database error (or a damaged table Domain Health reports), answered 503 rather than a calendar without
    // them. It also leaves both answers remembered for the build's reports.
    if (!DomainMOD\Hosting::isAvailable($pdo) || !DomainMOD\SslOrderDate::isAvailable($pdo)) $refuse(503, 60);

    // One build per feed at a time, so a calendar app polling hard can't keep several workers building the same feed
    $locked = DomainMOD\CalendarFeed::lock($pdo, $feed['id']);

} catch (Throwable $e) {
    $refuse(503, 60);
}
if (!$locked) $refuse(503, 60);

/*
 * The build, in one read-only snapshot (see DomainMOD\ListQuery::beginSnapshotOn()), so its reads agree: the owner's
 * settings and the segment's existence first, before the first unbuffered cursor opens, then the hosting services, the
 * domains, and the certificates. Each event goes to a temporary stream, and everything but its DTSTAMP line to the
 * ETag's hash, so memory stays bounded however many there are. No outbound request is ever made: a missing conversion
 * rate shows as "No rate" until the daily Update Conversion Rates task fills it.
 */
$stream = null;
$hash = hash_init('sha256');
try {

    DomainMOD\CalendarFeed::hook('build');
    $stream = fopen(DomainMOD\CalendarFeed::STREAM, 'w+b');
    if ($stream === false) throw new RuntimeException('The calendar feed could not be written');
    DomainMOD\ListQuery::beginSnapshotOn($pdo);
    $owner = DomainMOD\CalendarFeed::ownerSettings($pdo, $feed['user_id']);
    $owner['segment_exists'] = DomainMOD\CalendarFeed::segmentExists($pdo, $feed['segment_id']);
    // The owner's language for the events' text (DEFAULT_LANGUAGE is a constant, so it's never read after this), and
    // their direction for the names and amounts
    $owner_language = $owner['language'] !== '' ? $owner['language'] : DEFAULT_LANGUAGE;
    DomainMOD\CalendarFeed::useLanguage($owner['language']);
    $owner['rtl'] = (new DomainMOD\Layout())->isRtl($owner_language);
    DomainMOD\CalendarFeed::build($pdo, $feed, $owner, $full_url, $_SERVER['HTTP_HOST'] ?? '', $stream, $hash);
    DomainMOD\ListQuery::endSnapshotOn($pdo, true);

} catch (Throwable $e) {

    // Each step guarded on its own, so a dropped connection or a failing log write can't turn the 503 into a 500. Any
    // open cursor is let go when the build's generator is dropped, before the rollback, and the rollback comes before
    // the log entry, since Log writes through the same connection.
    try {
        if ($pdo->inTransaction()) DomainMOD\ListQuery::endSnapshotOn($pdo, false);
    } catch (Throwable $rollback) {
    }
    try {
        (new DomainMOD\Log('/calendar.php'))->critical('Unable to build a calendar feed', array('Error' => $e->getMessage()));
    } catch (Throwable $log_error) {
    }
    DomainMOD\CalendarFeed::unlock($pdo, $feed['id']);
    $refuse(503, 60);

}

// The build is done, so the lock goes now, leaving nothing but the last check between the build and the headers
DomainMOD\CalendarFeed::unlock($pdo, $feed['id']);
$etag = DomainMOD\CalendarFeed::etag(hash_final($hash));

// Usage tracking, best effort, before the last check (it can wait behind a Save, Reset, or Turn off holding the row), so
// nothing that can block comes between the last check and the headers
DomainMOD\CalendarFeed::noteUse($pdo, $feed);

// The last check: a feed saved meanwhile answers 503 (the app tries again and gets the new choices), and one reset or
// turned off, an owner made inactive, or feeds turned off meanwhile answer the usual 404
try {
    DomainMOD\CalendarFeed::hook('last_check');
    $last_check = DomainMOD\CalendarFeed::lastCheck($pdo, $feed);
} catch (Throwable $e) {
    $last_check = 'error';
}
if ($last_check === 'gone') $refuse(404);
if ($last_check !== 'ok') $refuse(503, 60);

// Every fetch is checked against the token again, so a reset or turned-off feed stops at once, while the ETag still
// saves the download
header('Cache-Control: private, no-cache');
header('ETag: ' . $etag);
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');

if (DomainMOD\CalendarFeed::etagMatches($_SERVER['HTTP_IF_NONE_MATCH'] ?? '', $etag)) {
    http_response_code(304);
    exit;
}

$size = ftell($stream);
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="domainmod-renewals.ics"');
if ($size !== false) header('Content-Length: ' . $size);
if ($method === 'HEAD') exit;

rewind($stream);
fpassthru($stream);
fclose($stream);
exit;
