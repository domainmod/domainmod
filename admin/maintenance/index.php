<?php
/**
 * /admin/maintenance/index.php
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
$layout = new DomainMOD\Layout();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-maintenance-main.inc.php';

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php echo $layout->contentBoxTop(_('Cleanup Tasks'), '3'); ?>
<div id="domainmod-maintenance-result" data-domainmod-focus></div>
<?php echo $layout->htmxTaskLink('clear-queue-processing.php?' . (new DomainMOD\Csrf())->query(), _('Clear Queue Processing'), '#domainmod-maintenance-result', 'innerHTML', 'domainmod-maintenance-working-1') . $layout->htmxSpinner('domainmod-maintenance-working-1'); ?><BR><BR>
<?php echo $layout->htmxTaskLink('clear-queues.php?' . (new DomainMOD\Csrf())->query(), _('Clear Queues'), '#domainmod-maintenance-result', 'innerHTML', 'domainmod-maintenance-working-2') . $layout->htmxSpinner('domainmod-maintenance-working-2'); ?><BR><strong><?php echo DomainMOD\Format::toUpper(_('Warning')); ?>:</strong> <?php echo _('This will completely delete all queue lists and domains, regardless of their status. This should not be run until all legitimate lists and domains in the queue have been successfully processed.'); ?><BR><BR>
<?php echo $layout->htmxTaskLink('clear-log.php?' . (new DomainMOD\Csrf())->query(), _('Clear Debug Log'), '#domainmod-maintenance-result', 'innerHTML', 'domainmod-maintenance-working-3') . $layout->htmxSpinner('domainmod-maintenance-working-3'); ?>
<?php
// Clear Change History is a form with its own page (it needs choices and a typed confirmation), once the database has the
// Change History
if (DomainMOD\ChangeHistory::isAvailable(DomainMOD\Database::getInstance()->cnxx)) { ?><BR><BR>
<a href="clear-history.php"><?php echo _('Clear Change History'); ?></a><BR><strong><?php echo DomainMOD\Format::toUpper(_('Warning')); ?>:</strong> <?php echo _("This permanently deletes the changes you choose for every user. It can't be undone."); ?><?php
} ?>
<?php
// The saved credentials' encryption (see DomainMOD\CredentialCleanup), once the database has the key's columns: Encrypt
// Saved Credentials, Use This Key Again while the configured key is one this installation used before but isn't the key
// in use, and Stop Encrypting, which has its own page (it needs a typed confirmation)
$keys_pdo = DomainMOD\Database::getInstance()->cnxx;
if (DomainMOD\KeyState::isReady($keys_pdo)) {
    // (a status check that fails offers only Encrypt Saved Credentials, which checks the state again itself)
    try {
        $keys_status = DomainMOD\KeyState::status($keys_pdo);
    } catch (Throwable $e) {
        $keys_status = 'unknown';
    } ?><BR><BR>
<?php echo $layout->htmxTaskLink('encrypt-credentials.php?' . (new DomainMOD\Csrf())->query(), _('Encrypt Saved Credentials'), '#domainmod-maintenance-result', 'innerHTML', 'domainmod-maintenance-working-4') . $layout->htmxSpinner('domainmod-maintenance-working-4'); ?><BR><?php echo _('Encrypts every saved credential and MFA secret that is stored without encryption, or with the previous key, using the current MFA key. The System Cleanup task does this once a day too.'); ?><?php
    if (in_array($keys_status, array('changed', 'stopped'), true)) { ?><BR><BR>
<?php echo $layout->htmxTaskLink('use-key-again.php?' . (new DomainMOD\Csrf())->query(), _('Use This Key Again'), '#domainmod-maintenance-result', 'innerHTML', 'domainmod-maintenance-working-5') . $layout->htmxSpinner('domainmod-maintenance-working-5'); ?><BR><?php echo _("Makes the configured MFA key the key in use again. It's for going back to a key this installation used before, or turning encryption back on after Stop Encrypting."); ?><?php
    }
    if (in_array($keys_status, array('set', 'stopped'), true)) { ?><BR><BR>
<a href="stop-encrypting.php"><?php echo _('Stop Encrypting'); ?></a><BR><strong><?php echo DomainMOD\Format::toUpper(_('Warning')); ?>:</strong> <?php echo _('This stores every saved credential and MFA secret without encryption again.'); ?><?php
    }
} ?>
<?php echo $layout->contentBoxBottom(); ?>

<?php //@formatter:on ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
