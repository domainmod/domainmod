<?php
/**
 * /tests/Unit/BackupDownloadTest.php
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
namespace DomainMOD\Tests\Unit;

use PHPUnit\Framework\TestCase;

/*
 * A backup is made only for a POST carrying the session's token, which the Back Up Entire Database button's form sends,
 * so a link someone else crafts (or a GET from an old bookmark) can't make and record one.
 */
class BackupDownloadTest extends TestCase
{
    private function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    /*
     * The download page refuses anything but a POST, and checks the administrator flag and the token before the Change
     * History locks and the dump. It doesn't refuse read-only administrators, who may still make backups (Greg's choice,
     * 2026-11-28: a backup changes no data, and only records itself in the Change History).
     */
    public function testTheDownloadNeedsAPostWithItsToken()
    {
        $page = $this->source('admin/backup/download/index.php');
        $debug = strpos($page, "require_once DIR_INC . '/debug.inc.php';");
        $auth = strpos($page, '$system->authCheck();');
        $post = preg_match("/if \\(\\(\\\$_SERVER\\['REQUEST_METHOD'\\] \\?\\? ''\\) !== 'POST'\\) \\{\\s*header\\('Location: ' \\. \\\$backup_url\\);\\s*exit;/", $page, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : false;
        $admin = strpos($page, "\$system->checkAdminUser(\$system->authFlags()['admin']);");
        $csrf = strpos($page, '$csrf->check($backup_url);');
        $locks = strpos($page, 'DomainMOD\ChangeHistory::lockCustomFields(');
        $dump = strpos($page, '$dump->start($backup_file);');
        foreach (array($debug, $auth, $post, $admin, $csrf, $locks, $dump) as $at) $this->assertNotFalse($at);
        $this->assertTrue($debug < $auth && $auth < $post && $post < $admin && $admin < $csrf && $csrf < $locks && $locks < $dump);
        $this->assertStringContainsString("\$backup_url = WEB_ROOT . '/admin/backup/';", $page);
        $this->assertStringNotContainsString('readOnlyCheck(', $page);
        // The file's name is unchanged
        $this->assertStringContainsString("\$download_filename = 'domainmod-backup.sql';", $page);
    }

    // The Back Up section is a POST form to the download page with the session's token, not a link
    public function testTheButtonIsAPostForm()
    {
        $page = $this->source('admin/backup/index.php');
        $this->assertStringNotContainsString("linkButton('download/'", $page);
        $form = strpos($page, '<form action="download/" method="post" class="domainmod-form">');
        $field = strpos($page, '<?php echo $form->showCsrfField(); ?>', (int) $form);
        $section = strpos($page, "<?php echo \$layout->formSection(_('Back Up'), 'backup', \$backup_fields); ?>", (int) $form);
        $close = strpos($page, '</form>', (int) $form);
        foreach (array($form, $field, $section, $close) as $at) $this->assertNotFalse($at);
        $this->assertTrue($form < $field && $field < $section && $section < $close);
        $this->assertStringContainsString("\$layout->showButton('submit', _('Back Up Entire Database'))", $page);
    }

    // Nothing else links to the download page: the button's form is the only way in
    public function testNothingLinksToTheDownload()
    {
        $root = dirname(__DIR__, 2);
        $found = array();
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            // Local scratch files for trying out classes by hand, which git ignores (as in SecurityPageTest)
            if (in_array($path, array('modules/test.php', 'test.php'), true)) continue;
            if (substr($path, -4) !== '.php' || preg_match('#^(vendor|tests|\.data|\.git|locales)/#', $path)) continue;
            if (strpos(file_get_contents($file->getPathname()), 'backup/download') !== false) $found[] = $path;
        }
        sort($found);
        $this->assertSame(array('admin/backup/download/index.php'), $found);
        // And the backup page's only relative address for it is the form's action
        $this->assertSame(1, preg_match_all('#["\']download/#', $this->source('admin/backup/index.php')));
    }
} //@formatter:on
