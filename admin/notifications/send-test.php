<?php
/**
 * /admin/notifications/send-test.php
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
$log = new DomainMOD\Log('/admin/notifications/send-test.php');

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
$csrf = new DomainMOD\Csrf();
$csrf->checkPost(WEB_ROOT . '/admin/notifications/');
$pdo = $deeb->cnxx;
$system->readOnlyCheck(WEB_ROOT . '/admin/notifications/'); // read-only users can't delete or change data

/*
 * Send Test for a system channel (see DomainMOD\Notify::sendTest()): the user and the channel checked
 * again on locked rows and the test allowance taken in one transaction, committed before anything is sent, then a test
 * message with made-up sample data. htmx gets the result line for the channel's row, and a plain POST goes back to the
 * list with the result as a message.
 */
$notify_page = 'admin';
require DIR_INC . '/notifications/send-test.inc.php';
