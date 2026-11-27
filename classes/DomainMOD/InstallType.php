<?php
/**
 * /classes/DomainMOD/InstallType.php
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

/*
 * Works out how DomainMOD was installed (Docker, a Git clone, or the zip file), so the Upgrade page can show the right
 * steps and the install and upgrade activity can say which kind of install it was. It only reads a few files: it never
 * runs a command, never reads outside the install folder apart from the fixed Docker paths, and treats anything it
 * can't read as "no signal", so it can't stop a page. Softaculous leaves nothing the app can read, so it's never
 * detected, only set (the $install_type override in config.inc.php, or the Upgrade page's switch).
 */
class InstallType
{
    // The types detect() can return, and the ones an admin can set or choose ('softaculous' is never detected)
    const DETECTED_TYPES = array('docker', 'git', 'zip', 'unknown');
    const CHOSEN_TYPES = array('docker', 'git', 'zip', 'softaculous');

    // The archive marker: git archive (the zip, GitHub's archive, and the Docker build) writes the release's commit
    // into this file (export-subst in .gitattributes), while a clone keeps the placeholder
    const MARKER_FILE = '_includes/release-commit.txt';

    // The variable the official Docker image sets (ENV in its Dockerfile)
    const DOCKER_ENV = 'DOMAINMOD_INSTALL_TYPE';

    public $root;
    public $dockerenv_file;
    public $entrypoint_file;
    public $docker_root;

    /*
     * $root is the install folder (DIR_ROOT). The other paths are where the official Docker image puts things, used for
     * images built before it set DOMAINMOD_INSTALL_TYPE. Tests point them all at fixture folders.
     */
    public function __construct($root = null, $dockerenv_file = '/.dockerenv',
                                $entrypoint_file = '/usr/local/bin/entrypoint.sh', $docker_root = '/var/www/html')
    {
        $this->root = rtrim($root ?? DIR_ROOT, '/\\');
        $this->dockerenv_file = $dockerenv_file;
        $this->entrypoint_file = $entrypoint_file;
        $this->docker_root = $docker_root;
    }

    /*
     * The install type and why. $override is the $install_type setting from config.inc.php (INSTALL_TYPE), which wins
     * when it's one of CHOSEN_TYPES. Returns an array with:
     *   'type'     docker, git, zip, or unknown (or softaculous, only from the override)
     *   'signals'  what was found, in the order checked: 'override', 'docker_marker' (the image's variable),
     *              'docker_files' (an older image's files), 'git_folder', 'git_file' (a worktree or submodule), and
     *              'archive_marker'
     *   'git'      for a .git entry, its 'kind' (folder, or file for a worktree or submodule), or null when there's no
     *              .git entry
     * The first match wins, in this order: the override, Docker, Git, then the zip.
     */
    public function detect($override = '')
    {
        $override = strtolower(trim((string) $override));
        $git = $this->gitDetails();
        $result = array('type' => 'unknown', 'signals' => array(), 'git' => $git);

        if (in_array($override, self::CHOSEN_TYPES, true)) {

            $result['type'] = $override;
            $result['signals'][] = 'override';
            return $result;

        }

        $docker_signal = $this->dockerSignal();
        if ($docker_signal !== '') {

            $result['type'] = 'docker';
            $result['signals'][] = $docker_signal;
            return $result;

        }

        if ($git !== null) {

            $result['type'] = 'git';
            $result['signals'][] = $git['kind'] === 'folder' ? 'git_folder' : 'git_file';
            return $result;

        }

        if ($this->hasArchiveMarker()) {

            $result['type'] = 'zip';
            $result['signals'][] = 'archive_marker';

        }

        return $result;
    }

    /*
     * Whether the web server can write to DomainMOD's own files, from a quick look at a few folders and one file (no
     * file is written). 'yes' when all of them are writable, 'no' when any isn't, and 'unknown' from the command line,
     * where the user running PHP usually isn't the web server's.
     */
    public function filesWritable()
    {
        if ($this->isCli()) return 'unknown';

        foreach (array('', '/_includes', '/classes/DomainMOD', '/vendor', '/index.php') as $path) {

            if (!@is_writable($this->root . $path)) return 'no';

        }

        return 'yes';
    }

    protected function isCli()
    {
        return PHP_SAPI === 'cli';
    }

    // 'docker_marker' when the official image's variable is set, 'docker_files' when an older image's files are all
    // there, or '' for neither
    protected function dockerSignal()
    {
        if ($this->envValue(self::DOCKER_ENV) === 'docker') return 'docker_marker';

        // Older images: /.dockerenv is a Docker convention, not a promise, so all three must be there
        $real_root = @realpath($this->root);
        if (@file_exists($this->dockerenv_file) && $real_root !== false && $real_root === $this->docker_root
            && @file_exists($this->entrypoint_file)) {

            return 'docker_files';

        }

        return '';
    }

    // An environment variable's value, or '' when it isn't set (getenv() reads the web server's environment too)
    protected function envValue($name)
    {
        $value = getenv($name);
        return $value === false ? '' : trim((string) $value);
    }

    // Whether the archive marker holds a commit hash (SHA-1, or SHA-256 for a repository that uses it)
    protected function hasArchiveMarker()
    {
        $contents = $this->readFile($this->root . '/' . self::MARKER_FILE);
        return $contents !== null && preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', trim($contents)) === 1;
    }

    /*
     * The install folder's own .git entry, or null without one. Only the install folder itself is checked, so a zip
     * install inside a bigger repository isn't mistaken for a clone.
     */
    protected function gitDetails()
    {
        $git_path = $this->root . '/.git';
        if (@is_dir($git_path)) return array('kind' => 'folder');
        if (@is_file($git_path)) return array('kind' => 'file');
        return null;
    }

    // A small file's contents, or null when it can't be read (including a path open_basedir hides)
    protected function readFile($path)
    {
        if (!@is_file($path) || !@is_readable($path)) return null;

        $contents = @file_get_contents($path, false, null, 0, 65536);
        return $contents === false ? null : $contents;
    }

} //@formatter:on
