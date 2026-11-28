<?php
/**
 * /classes/DomainMOD/Upgrade.php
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
namespace DomainMOD;

class Upgrade
{
    public $deeb;
    public $log;
    public $time;

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->log = new Log('class.upgrade');
        $this->time = new Time();
    }

    /*
     * Moves the database to $new_version, the last step of each update block. Once the Change History is available
     * (asked afresh, so the 4.27.0 block that creates it records its own step and the steps before it record nothing),
     * the move is recorded on System Settings as db_version, from one version to the next, in an action of its own
     * (source upgrade), inside the block's transaction when one is open, and otherwise inside one opened here, so the
     * version never moves without its row (some older blocks' DDL commits by itself, and their final commits depend on
     * inTransaction()).
     */
    public function database($new_version)
    {
        $pdo = $this->deeb->cnxx;
        $timestamp = $this->time->stamp();
        ChangeHistory::forgetAvailability();
        if (!ChangeHistory::isAvailable($pdo)) {
            $pdo->query("
                UPDATE settings
                SET db_version = '" . $new_version . "',
                    update_time = '" . $timestamp . "'");
            return;
        }

        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $row = $pdo->query("
                SELECT id, db_version
                FROM settings
                LIMIT 1
                FOR UPDATE")->fetch(\PDO::FETCH_ASSOC);
            $op = (new ChangeHistory($pdo))->start(ChangeHistory::SOURCE_UPGRADE, (int) ($_SESSION['s_user_id'] ?? 0), 'db_version');
            $pdo->query("
                UPDATE settings
                SET db_version = '" . $new_version . "',
                    update_time = '" . $timestamp . "'");
            if ($row) $op->record('setting', (int) $row['id'], 'db_version', (string) $row['db_version'], (string) $new_version);
            $op->finish();
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function logFailedUpgrade($old_version, $new_version, $error)
    {
        $log_message = 'Upgrade failed';
        $log_extra = array('Current Version' => $old_version, 'New Version' => $new_version, 'Error' => $error);
        $this->log->critical($log_message, $log_extra);
    }

} //@formatter:on
