<?php
/**
 * /classes/DomainMOD/Goal.php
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

class Goal
{
    public $deeb;
    public $time;

    public function __construct()
    {
        $this->deeb = Database::getInstance();
        $this->time = new Time();
    }

    public function installation()
    {
        $pdo = $this->deeb->cnxx;

        $act_software_version = SOFTWARE_VERSION;
        $act_ip_address = $this->getIp();
        $act_agent = $this->getAgent();
        $act_language = $this->getLanguage();
        list($install_columns, $install_values) = $this->installColumns();

        $stmt = $pdo->prepare("
            INSERT INTO goal_activity
            (type, old_version, new_version, ip, agent, `language`" . $install_columns . ", insert_time)
             VALUES
            ('i', 'n/a', :act_software_version, :act_ip_address, :act_agent, :act_language" . $install_values . ", :insert_time)");
        $stmt->bindValue('act_software_version', $act_software_version, \PDO::PARAM_STR);
        $stmt->bindValue('act_ip_address', $act_ip_address, \PDO::PARAM_STR);
        $stmt->bindValue('act_agent', $act_agent, \PDO::PARAM_LOB);
        $stmt->bindValue('act_language', $act_language, \PDO::PARAM_STR);
        $this->bindInstallDetails($stmt, $install_columns);
        $bind_timestamp = $this->time->stamp();
        $stmt->bindValue('insert_time', $bind_timestamp, \PDO::PARAM_STR);
        $stmt->execute();
    }

    public function upgrade($act_old_version)
    {
        $pdo = $this->deeb->cnxx;

        $act_new_version = SOFTWARE_VERSION;
        $act_ip_address = $this->getIp();
        $act_agent = $this->getAgent();
        $act_language = $this->getLanguage();
        list($install_columns, $install_values) = $this->installColumns();

        $stmt = $pdo->prepare("
            INSERT INTO goal_activity
            (type, old_version, new_version, ip, agent, `language`" . $install_columns . ", insert_time)
             VALUES
            ('u', :act_old_version, :act_new_version, :act_ip_address, :act_agent, :act_language" . $install_values . ", :insert_time)");
        $stmt->bindValue('act_old_version', $act_old_version, \PDO::PARAM_STR);
        $stmt->bindValue('act_new_version', $act_new_version, \PDO::PARAM_STR);
        $stmt->bindValue('act_ip_address', $act_ip_address, \PDO::PARAM_STR);
        $stmt->bindValue('act_agent', $act_agent, \PDO::PARAM_LOB);
        $stmt->bindValue('act_language', $act_language, \PDO::PARAM_STR);
        $this->bindInstallDetails($stmt, $install_columns);
        $bind_timestamp = $this->time->stamp();
        $stmt->bindValue('insert_time', $bind_timestamp, \PDO::PARAM_STR);
        $stmt->execute();
    }

    public function remote()
    {
        $pdo = $this->deeb->cnxx;
        $has_install_details = $this->hasInstallColumns();

        // Only what counting installs and upgrades needs is read and sent (as of 4.28.0): the event, the version (or both
        // versions), and the install type. No IP address, user agent, language, times, or file permissions are sent.
        $result = $pdo->query("
            SELECT id, type, old_version, new_version" .
            ($has_install_details ? ", install_type" : "") . "
            FROM goal_activity
            WHERE new_activity = '1'
            ORDER BY id ASC")->fetchAll();

        if ($result) {

            // Each row is deleted just before its notice is sent (as of 4.28.0), so nothing is kept once it's sent. A
            // notice is sent only when this request's delete removed the row, so two sign-ins at once never send the same
            // one. A failed send isn't retried, so an install that can't reach domainmod.org doesn't wait at every sign-in.
            $stmt = $pdo->prepare("
                DELETE FROM goal_activity
                WHERE id = :id
                  AND new_activity = '1'");

            foreach ($result as $row) {

                $stmt->bindValue('id', $row->id, \PDO::PARAM_INT);
                $stmt->execute();
                if ($stmt->rowCount() !== 1) continue;

                $goal_url = $this->getBaseUrl($row->type, $row->old_version, $row->new_version);
                if ($has_install_details) {
                    $goal_url .= '&it=' . urlencode($row->install_type);
                }
                $this->triggerGoal($goal_url);

            }

        }
    }

    public function getBaseUrl($goal, $old_version, $new_version)
    {
        if ($goal == 'i') { // install
            return 'https://domainmod.org/installed/index.php?v=' . urlencode($new_version);
        } else { // upgrade
            return 'https://domainmod.org/upgraded/index.php?ov=' . urlencode($old_version) . '&nv=' .
                urlencode($new_version);
        }
    }

    /*
     * The install details for the activity's insert: the extra columns and their placeholders, or two empty strings
     * when goal_activity doesn't have them yet (see hasInstallColumns()).
     */
    protected function installColumns()
    {
        if (!$this->hasInstallColumns()) return array('', '');

        return array(', install_type, files_writable', ', :act_install_type, :act_files_writable');
    }

    // Binds the install details (getInstallDetails()) when the insert has their columns ($install_columns isn't empty)
    protected function bindInstallDetails($stmt, $install_columns)
    {
        if ($install_columns === '') return;

        // Whether the files are writable isn't collected any more (as of 4.28.0), so its column gets 'unknown'
        list($act_install_type) = $this->getInstallDetails();
        $stmt->bindValue('act_install_type', $act_install_type, \PDO::PARAM_STR);
        $stmt->bindValue('act_files_writable', 'unknown', \PDO::PARAM_STR);
    }

    /*
     * Whether goal_activity has the install_type and files_writable columns, which the 4.27.0 database update adds. An
     * upgrade's activity is recorded from inside the database update, before the database's version changes, so the
     * columns themselves are checked rather than the version. A failed check counts as no, so the activity is still
     * recorded, without them.
     */
    protected function hasInstallColumns()
    {
        try {

            $columns = $this->deeb->cnxx->query("SHOW COLUMNS FROM `goal_activity`")->fetchAll(\PDO::FETCH_COLUMN);
            return in_array('install_type', $columns, true) && in_array('files_writable', $columns, true);

        } catch (\Throwable $e) {

            return false;

        }
    }

    /*
     * The kind of install (docker, git, zip, softaculous, or unknown), from InstallType, as the first item of the array.
     * Anything that goes wrong makes it unknown, so it never stops an install or an upgrade.
     */
    protected function getInstallDetails()
    {
        try {

            $install_type = new InstallType();
            $detected = $install_type->detect(defined('INSTALL_TYPE') ? INSTALL_TYPE : '');
            return array($detected['type']);

        } catch (\Throwable $e) {

            return array('unknown');

        }
    }

    /*
     * The IP address, user agent, and language aren't collected any more (as of 4.28.0), so nothing that identifies the
     * server or the person signing in is recorded or sent. Their goal_activity columns get 'unknown', as ip and language
     * do by default, so the table and older code that reads it keep working.
     */
    public function getIp()
    {
        return 'unknown';
    }

    public function getAgent()
    {
        return 'unknown';
    }

    public function getLanguage()
    {
        return 'unknown';
    }

    public function triggerGoal($goal_url)
    {
        $system = new System();
        $system->getFileContents('Log Goal', 'error', $goal_url);
    }

} //@formatter:on
