<?php
/**
 * /subdomains/for-domain.php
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
 * The certificate pages' Subdomain menu (see js/ssl-subdomain-menu.js and DomainMOD\Subdomains::certificateMenu()): a
 * domain's subdomains, in JSON, as array(id, name) pairs. It only reads, so it records nothing in the Change History.
 */
require_once __DIR__ . '/../_includes/start-session.inc.php';
require_once __DIR__ . '/../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();

require_once DIR_INC . '/head.inc.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$respond = function ($status, array $body) {
    http_response_code($status);
    echo json_encode($body, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$generic_error = _("That didn't work. Please reload the page and try again.");

// Only DomainMOD's own pages may read it, so another site can't read a signed-in user's subdomains through their browser
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') $respond(405, array('error' => $generic_error));
if (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] !== 'same-origin') {
    $respond(403, array('error' => $generic_error));
}

if ($system->authCheckResult() !== 'valid') {
    $respond(401, array('error' => _('Your session has ended. Please sign in again.'), 'signin' => true));
}

if (!DomainMOD\ListQuery::requestShapeOk($_GET, array('did'))) $respond(400, array('error' => $generic_error));
$did = DomainMOD\Hosting::postedInt(is_string($_GET['did'] ?? null) ? $_GET['did'] : '', 0);

// Nothing else here needs the session, so it's let go of now
session_write_close();

try {

    $pdo = $deeb->cnxx;
    $choices = array();
    if ($did > 0 && DomainMOD\Subdomains::isAvailable($pdo)) {
        foreach ((new DomainMOD\Subdomains($pdo))->choicesForDomain($did, DomainMOD\Subdomains::MENU_LIMIT) as $id => $name) {
            $choices[] = array($id, $name);
        }
    }
    $respond(200, array('choices' => $choices));

} catch (Throwable $e) {

    (new DomainMOD\Log('/subdomains/for-domain.php'))->error('Unable to list a domain\'s subdomains', array('Error' => $e->getMessage()));
    $respond(500, array('error' => $generic_error));

} //@formatter:on
