<?php
/**
 * /admin/scheduler/dismiss-warning.php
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

$system = new DomainMOD\System();

require_once DIR_INC . '/head.inc.php';

/*
 * Saves an administrator's dismissal of the Dashboard's "hasn't run since" Task Scheduler warning, sent in the
 * background by js/message-dismiss-save.js when the warning's close button is pressed. The session keeps the last run
 * the warning showed (DomainMOD\Scheduler::WARNING_DISMISSED) until sign-out, so a newer outage shows the warning
 * again. It's a display choice for this session only, so read-only administrators can make it too. Only the current
 * last run is saved, so a warning closed in an older tab, about an earlier outage, changes nothing. Like the colour
 * mode switch's save, it answers with a status code rather than a page or a redirect: 204 when it's done (saved, or
 * nothing to change), 401 when the session has ended, 405 for anything but a POST, 403 for someone who isn't an
 * administrator or a request that can't be verified, and 400 when the last run sent isn't a real date and time in the
 * format YYYY-MM-DD HH:MM:SS. The session is checked before authCheck(), which would send the request to the sign-in
 * page and remember this address to return to.
 *
 * From 5.01.0, it also saves the dismissal of the Dashboard's warning about scheduled tasks that keep failing (sent with
 * dismiss_kind=failures, see DomainMOD\Scheduler::failureAlert()), after the same checks: a value that isn't a string of
 * 64 hex characters gets 400, and only the current warning's fingerprint is saved (DomainMOD\Scheduler::
 * FAILURE_WARNING_DISMISSED), so one closed in an older tab, for other tasks or an earlier streak, changes nothing (204).
 */
if (($_SESSION['s_is_logged_in'] ?? 0) != 1) {
    http_response_code(401);
    exit;
}

$system->authCheck();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

// The administrator flag as the database has it now (see System::authFlags()), not the session's cached one
if ($system->authFlags()['admin'] !== 1) {
    http_response_code(403);
    exit;
}

$csrf = new DomainMOD\Csrf();
if (!$csrf->isValid()) {
    http_response_code(403);
    exit;
}

// A kind that isn't a string (such as dismiss_kind[]=failures) is malformed
if (isset($_POST['dismiss_kind']) && !is_string($_POST['dismiss_kind'])) {
    http_response_code(400);
    exit;
}

if (($_POST['dismiss_kind'] ?? null) === 'failures') {

    $fingerprint = $_POST['dismiss_value'] ?? null;
    if (!is_string($fingerprint) || preg_match('/^[0-9a-f]{64}\z/', $fingerprint) !== 1) {
        http_response_code(400);
        exit;
    }

    $schedule = new DomainMOD\Scheduler();
    if (hash_equals($schedule->currentFailureFingerprint(), $fingerprint)) {
        $_SESSION[DomainMOD\Scheduler::FAILURE_WARNING_DISMISSED] = $fingerprint;
    }

    http_response_code(204);
    exit;

}

$last_run = $_POST['dismiss_value'] ?? '';
if (!DomainMOD\Scheduler::isRunTime($last_run)) {
    http_response_code(400);
    exit;
}

// Only the warning about the current outage is saved, so one closed in an older tab, about an earlier outage, never
// replaces the current one's dismissal (and a server clock that was set back can't block it either)
$schedule = new DomainMOD\Scheduler();
if ($last_run === $schedule->getCronLastRun()) {
    $_SESSION[DomainMOD\Scheduler::WARNING_DISMISSED] = $last_run;
}

http_response_code(204);
exit;
