<?php
/**
 * /admin/backup/download/index.php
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
// Hold back any notices or warnings printed before the download starts, so they can't break the download headers or
// spill the backup into the page
ob_start();

require_once __DIR__ . '/../../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$log = new DomainMOD\Log('/admin/backup/download/index.php');

// DEMO_INSTALLATION, so a session this page ends is recorded in the Sign-in Log (never on the demo), and the demo's
// backup blanks the log's visitors (below)
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';

$system->authCheck();
$backup_url = WEB_ROOT . '/admin/backup/';

// A backup is made only for a POST carrying the session's token (checked by debug.inc.php above, and again here), which
// the Back Up Entire Database button's form sends, so a link or a page on another site can't start one.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {

    header('Location: ' . $backup_url);
    exit;

}

// The administrator flag as the database has it now (see System::authFlags()), not the session's cached one
$system->checkAdminUser($system->authFlags()['admin']);
$csrf = new DomainMOD\Csrf();
$csrf->check($backup_url);
// The dump never runs without the request's shared restore lock (the bootstrap takes it, see restore-gate.inc.php)
if (domainmod_restore_lock_mode() === '') domainmod_restore_refuse(domainmod_restore_lock_error_message());

$download_filename = 'domainmod-backup.sql';

/*
 * The request's shared restore lock (taken by the bootstrap, see _includes/restore-gate.inc.php) is held until the dump
 * has finished, so a restore can't start part-way through it. Every item type's custom field lock is held for the whole
 * dump too (domain fields, then SSL fields, then hosting fields once the database update adds the hosting tables, each
 * with a short wait), so a field can't be added or deleted while the dump reads the table definitions. If any can't be
 * had, nothing is dumped.
 */
$pdo = $deeb->cnxx;
$custom_field_locks = array();
$custom_field_types = DomainMOD\Hosting::isAvailable($pdo) ? array('domain', 'ssl', 'hosting') : array('domain', 'ssl');
foreach ($custom_field_types as $custom_field_type) {

    if (!DomainMOD\ChangeHistory::lockCustomFields($pdo, $custom_field_type, 5)) {

        foreach ($custom_field_locks as $held_type) DomainMOD\ChangeHistory::unlockCustomFields($pdo, $held_type);
        domainmod_restore_refuse(DomainMOD\RestoreLock::message(false));

    }
    $custom_field_locks[] = $custom_field_type;

}
$backup_version = (string) $system->getDbVersion();

// Remove any files left in the web-accessible temp folder by older versions (a file that can't be deleted is logged)
$system->removeLegacyTempFiles();

use Ifsnop\Mysqldump as IMysqldump;

// Write the dump outside the web root, and always delete it once the request ends
$backup_dir = sys_get_temp_dir();
$backup_file = $system->isInsideWebRoot($backup_dir) ? false : tempnam($backup_dir, 'domainmod-backup-');

if ($backup_file === false || $system->isInsideWebRoot(dirname($backup_file))) {

    if ($backup_file !== false) {

        unlink($backup_file);

    }

    $log_message = sprintf('Unable to backup %s data', SOFTWARE_TITLE);
    $log_extra = array('Error' => 'Unable to create a temporary file outside the web root (PHP temp folder: ' . $backup_dir . ')');
    $log->critical($log_message, $log_extra);

    throw new Exception('Unable to create a temporary backup file');

}

register_shutdown_function(function () use ($backup_file) {

    if (file_exists($backup_file)) {

        unlink($backup_file);

    }

});

// Who made the backup, for its Change History event, read before the session is released
$backup_user_id = (int) ($_SESSION['s_user_id'] ?? 0);

// Every check has passed and the locks are held, so the session is released for the dump and the download, and the
// user's other pages and tabs can carry on meanwhile (see DomainMOD\SessionLock). Nothing after this writes to the
// session. A failed backup's error goes to the restore gate's handler, which only reads the session, or on to PHP's
// own error handling.
DomainMOD\SessionLock::release();

try {

    // The runtime tables (the sign-in limits, the calendar feeds, and the notification tables) are backed up empty, so a
    // restore never brings back a lock, a calendar feed's address, or a notification channel
    $DumpSettings = array(
        'add-drop-table' => true,
        'no-data' => DomainMOD\ChangeHistory::RUNTIME_TABLES
    );

    $dump = new IMysqldump\Mysqldump('mysql:host=' . $dbhostname . ';dbname=' . $dbname, $dbusername, $dbpassword, $DumpSettings,
        // Not persistent: PHP's persistent connection cache ignores TLS options, so it could reuse an older connection
        array(PDO::ATTR_PERSISTENT => false) + $deeb->connection_options);
    // The rows Ifsnop itself writes for each table (inside its own snapshot), for the manifest the restore checks
    $table_counts = array();
    $dump->setInfoHook(function ($object, $info) use (&$table_counts) {
        if ($object === 'table') $table_counts[(string) $info['name']] = (int) $info['rowCount'];
    });
    // Each dumped row's credentials and MFA secrets are counted as the dumper writes them (by the key that opens each
    // one, see DomainMOD\CredentialCleanup::countRow()), and the row is returned unchanged, so the backup's summary is of
    // exactly the rows in this file
    $key_counts = DomainMOD\CredentialCleanup::emptyCounts();
    $dump->setTransformTableRowHook(function ($table_name, array $row) use (&$key_counts) {
        if ($table_name === 'users' || isset(DomainMOD\SecretBox::COLUMNS[$table_name])) {
            DomainMOD\CredentialCleanup::countRow($key_counts, $table_name, $row);
        }
        // On the demo, the Sign-in Log's rows keep their count but show no visitor any address, name, or account
        if ($table_name === 'sign_in_log' && DEMO_INSTALLATION) {
            $row = DomainMOD\SignInLog::blankRow($row);
        }
        return $row;
    });
    $dump->start($backup_file);
    // The dump read through its own connection, so the lock is checked before the backup is finished: a database lock
    // lost meanwhile (its connection killed) means a restore or an upgrade could have run alongside, and the file is
    // thrown away instead
    if (!domainmod_restore_lock_still_held()) {
        throw new DomainMOD\RestoreLockException(_("The backup couldn't be finished, since DomainMOD's restore lock was lost while it ran. Please try again."));
    }
    DomainMOD\RestoreRecovery::addManifest($backup_file, $table_counts, $backup_version, DomainMOD\RestoreRecovery::keySummary($key_counts));

    // The dump is complete, so it's recorded once, as an administrator-only event on the system item (a backup that
    // fails before this point records nothing, and one whose event can't be written isn't handed out)
    $pdo->beginTransaction();
    try {
        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $backup_user_id, 'backup');
        $history_op->event('system', 0, 'backup_made', 'made', '', '', '');
        $history_op->finish();
        $pdo->commit();
    } catch (\Throwable $history_error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $history_error;
    }

    foreach ($custom_field_locks as $held_type) DomainMOD\ChangeHistory::unlockCustomFields($pdo, $held_type);

} catch (Exception $e) {

    // Logging never replaces the backup's own error, even when the database connection was lost
    try {
        $log_message = sprintf('Unable to backup %s data', SOFTWARE_TITLE);
        $log_extra = array('Error' => $e);
        $log->critical($log_message, $log_extra);
    } catch (\Throwable $log_error) {
        // nothing more can be done
    }

    throw $e;

}

while (ob_get_level() > 0) {

    ob_end_clean();

}

header('Content-Type: application/octet-stream');
header("Content-disposition: attachment; filename=" . $download_filename);
header('Content-Length: ' . filesize($backup_file));
readfile($backup_file);
unlink($backup_file);
exit();
