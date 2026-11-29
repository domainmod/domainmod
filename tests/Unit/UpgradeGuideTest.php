<?php
/**
 * /tests/Unit/UpgradeGuideTest.php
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

use DomainMOD\UpgradeGuide;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The Upgrade page's steps for each kind of install (DomainMOD\UpgradeGuide). SOFTWARE_TITLE is a constant, so each test
 * runs in its own process and defines it itself.
 */
#[RunTestsInSeparateProcesses]
class UpgradeGuideTest extends TestCase
{
    protected function setUp(): void
    {
        define('SOFTWARE_TITLE', 'DomainMOD');
        define('SOFTWARE_VERSION', '4.27.0');
    }

    public static function quoting()
    {
        return array(
            'a plain path' => array('/var/www/html/dm', '/var/www/html/dm'),
            'a space' => array('/home/me/public html/dm', "'/home/me/public html/dm'"),
            'a quote' => array("/srv/greg's site", "'/srv/greg'\\''s site'"),
            'a dollar sign' => array('/srv/$HOME', "'/srv/\$HOME'"),
            'a semicolon' => array('/srv/a;rm -rf x', "'/srv/a;rm -rf x'"),
            'a backtick' => array('/srv/`id`', "'/srv/`id`'"),
            'empty' => array('', "''"),
            'a newline at the end' => array("/srv/dm\n", "'/srv/dm\n'"),
        );
    }

    #[DataProvider('quoting')]
    public function testQuotesPathsForTheShell($path, $expected)
    {
        $this->assertSame($expected, UpgradeGuide::shellQuote($path));
    }

    public function testTheZipStepsNameThePathAndTheDownload()
    {
        $html = (new UpgradeGuide())->steps('zip', $this->context());

        $this->assertStringContainsString('<bdi dir="ltr">/var/www/html/dm</bdi>', $html);
        $this->assertStringContainsString('href="https://domainmod.org/download/"', $html);
        $this->assertStringContainsString('_includes/config.inc.php', $html);
        $this->assertStringContainsString('href="/dm/admin/backup/"', $html);
        $this->assertStringContainsString('Restart PHP', $html);
        $this->assertStringContainsString('php update.php', $html);
        $this->assertStringNotContainsString('<pre', $html);
    }

    public static function gitEntries()
    {
        return array(
            'a .git folder' => array(array('kind' => 'folder')),
            'a .git file (a worktree or submodule)' => array(array('kind' => 'file')),
            'no .git entry (chosen, not detected)' => array(null),
        );
    }

    // Git installs follow master (git clone, then git pull), so every Git install gets the one command, whatever its
    // .git entry, and never an example to adapt or a release tag to check out (Greg's choice, 2026-11-27)
    #[DataProvider('gitEntries')]
    public function testEveryGitInstallGetsGitPull($git)
    {
        $html = (new UpgradeGuide())->steps('git', $this->context(array('git' => $git)));

        $this->assertSame(1, preg_match_all('#<code id="domainmod-command-\d+">([^<]*)</code>#', $html, $matches));
        $this->assertSame('cd /var/www/html/dm &amp;&amp; git pull', $matches[1][0]);
        $this->assertStringContainsString('Run this command as the user who owns the DomainMOD files:', $html);
        $this->assertStringNotContainsString('git checkout', $html);
        $this->assertStringNotContainsString('git fetch', $html);
        $this->assertStringNotContainsString('X.Y.Z', $html);
        $this->assertStringNotContainsString('example', $html);
    }

    // The command doesn't depend on the newest release, so a missing or odd version changes nothing
    public function testTheGitStepIgnoresTheVersion()
    {
        $guide = new UpgradeGuide();
        $with = $guide->steps('git', $this->context());
        $this->assertSame(preg_replace('#domainmod-command-\d+#', '', $with),
            preg_replace('#domainmod-command-\d+#', '', $guide->steps('git', $this->context(array('version' => '')))));
        $this->assertStringNotContainsString('5.0.0', $with);
    }

    // Joined with &&, a cd to a path that isn't there stops git pull running in another folder
    public function testTheGitCommandOnlyRunsAfterTheCdWorks()
    {
        $html = (new UpgradeGuide())->steps('git', $this->context(array('root' => "/srv/greg's site")));

        $this->assertSame(1, preg_match('#<code id="domainmod-command-\d+">([^<]*)</code>#', $html, $matches));
        $this->assertStringNotContainsString("\n", $matches[1]);
        $this->assertSame('cd &#039;/srv/greg&#039;\\&#039;&#039;s site&#039; &amp;&amp; git pull', $matches[1]);
    }

    public function testTheTagStepComesBeforeTheDockerCommands()
    {
        $html = (new UpgradeGuide())->steps('docker', $this->context());

        $tag = strpos($html, 'The official Compose file uses the');
        $this->assertNotFalse($tag);
        $this->assertLessThan(strpos($html, 'docker compose pull'), $tag);
        $this->assertLessThan(strpos($html, 'docker pull domainmod'), $tag);
    }

    public function testTheTagExampleIsTheInstalledVersion()
    {
        $html = (new UpgradeGuide())->steps('docker', $this->context());

        $this->assertStringContainsString('(such as <bdi dir="ltr"><code>4.27.0</code></bdi> or <bdi dir="ltr"><code>4.27</code></bdi>)', $html);
    }

    public function testTheDockerStepsListTheCommandsAndTagsWithoutAPhpRestart()
    {
        $html = (new UpgradeGuide())->steps('docker', $this->context());

        $this->assertStringContainsString(">docker compose pull app &amp;&amp; docker compose up -d --no-deps app</code>", $html);
        $this->assertStringContainsString('It updates only DomainMOD\'s <bdi dir="ltr"><code>app</code></bdi> service, so the database keeps running:', $html);
        $this->assertStringNotContainsString('SERVICE', $html);
        $this->assertStringNotContainsString('docker-compose', $html);
        $this->assertStringContainsString('>docker pull domainmod/domainmod:latest</code>', $html);
        $this->assertStringContainsString('The newest image has these tags: <bdi dir="ltr"><code>latest</code></bdi>, <bdi dir="ltr"><code>5</code></bdi>, <bdi dir="ltr"><code>5.0</code></bdi>, <bdi dir="ltr"><code>5.0.0</code></bdi>.', $html);
        $this->assertStringContainsString('Restarting the same container', $html);
        $this->assertStringContainsString('<code>docker exec CONTAINER php update.php</code>', $html);
        $this->assertStringContainsString('stop and remove your container', $html);
        $this->assertStringNotContainsString('Restart PHP', $html);
        $this->assertStringNotContainsString('/var/www/html/dm', $html);
    }

    public function testAnOlderSavedVersionLeavesTheTagsOut()
    {
        $html = (new UpgradeGuide())->steps('docker', $this->context(array('version' => '4.26.0')));

        $this->assertStringNotContainsString('these tags', $html);
    }

    public function testTheInstalledVersionsTagsAreShownWhenItsTheNewest()
    {
        $html = (new UpgradeGuide())->steps('docker', $this->context(array('version' => '4.27.0')));

        $this->assertStringContainsString('<code>4.27.0</code></bdi>.', $html);
    }

    // The tag step covers Compose files, so a docker run container pinned to a version moves to the new version's tag
    // in the pull and when it's created again, as the User Guide's Docker page says
    public function testAPinnedDockerRunMovesToTheNewVersionsTag()
    {
        $html = (new UpgradeGuide())->steps('docker', $this->context());

        $this->assertStringContainsString('use the new version\'s tag in place of', $html);
        $this->assertStringNotContainsString('use that tag', $html);
    }

    public function testWithoutTheNewestVersionDockerLeavesTheTagsOut()
    {
        $html = (new UpgradeGuide())->steps('docker', $this->context(array('version' => 'not a version')));

        $this->assertStringNotContainsString('these tags', $html);
    }

    public function testSoftaculousLinksToItsInstructions()
    {
        $html = (new UpgradeGuide())->steps('softaculous', $this->context());

        $this->assertStringContainsString('href="' . UpgradeGuide::SOFTACULOUS_URL . '"', $html);
        $this->assertStringContainsString('Restart PHP', $html);
    }

    // When the type isn't known, the page asks the admin to choose one, so there are no steps for it
    public function testAnUnknownTypeHasNoSteps()
    {
        $guide = new UpgradeGuide();

        $this->assertSame('', $guide->steps('unknown', $this->context()));
        $this->assertSame('', $guide->steps('something else', $this->context()));
    }

    // The page's menu lists only the four types, with a "Choose one" placeholder only when the type isn't known, and a
    // type that isn't one of them (such as ?type=unknown) falls back to the detected type, Check Now's redirect included
    public function testThePageOffersOnlyTheFourTypes()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/admin/upgrade/index.php');

        $this->assertStringNotContainsString("array('unknown')", $source);
        $this->assertSame(2, substr_count($source, 'in_array($shown, DomainMOD\\UpgradeGuide::TYPES, true)')
            + substr_count($source, 'in_array($chosen, DomainMOD\\UpgradeGuide::TYPES, true)'));
        $this->assertStringContainsString("if (\$shown_type === 'unknown') echo \$form->showDropdownOption('', _('Choose one'), '');", $source);
        $this->assertStringContainsString("foreach (DomainMOD\\UpgradeGuide::TYPES as \$type) {", $source);
        $this->assertStringContainsString("_('Choose how %s was installed, above, to see its steps.')", $source);
        // Check Now goes back to the chosen type's steps
        $this->assertStringContainsString("\$query = in_array(\$shown, DomainMOD\\UpgradeGuide::TYPES, true) ? '?type=' . \$shown : '';\n    header('Location: ' . WEB_ROOT . '/admin/upgrade/' . \$query);", $source);
    }

    public function testEveryCommandBlockHasItsOwnCopyButton()
    {
        $guide = new UpgradeGuide();
        $html = $guide->steps('git', $this->context()) . $guide->steps('docker', $this->context());

        // Git has one block and Docker two
        $this->assertSame(3, preg_match_all('/<code id="(domainmod-command-\d+)">/', $html, $ids));
        $this->assertSame($ids[1], array_unique($ids[1]));
        foreach ($ids[1] as $id) {
            $this->assertStringContainsString('data-domainmod-copy="' . $id . '"', $html);
        }
        $this->assertSame(3, substr_count($html, ' hidden><i class="bi bi-clipboard'));
    }

    public function testPathsAreEscapedAndQuoted()
    {
        $context = $this->context(array('root' => '/srv/<b>"me" & you\'s</b>', 'git' => null));
        $guide = new UpgradeGuide();

        $git = $guide->steps('git', $context);
        $this->assertStringNotContainsString('<b>', $git);
        $this->assertStringContainsString('cd &#039;/srv/&lt;b&gt;&quot;me&quot; &amp; you&#039;\&#039;&#039;s&lt;/b&gt;&#039; &amp;&amp; git pull', $git);

        $zip = $guide->steps('zip', $context);
        $this->assertStringNotContainsString('<b>', $zip);
        $this->assertStringContainsString('<bdi dir="ltr">/srv/&lt;b&gt;&quot;me&quot; &amp; you&#039;s&lt;/b&gt;</bdi>', $zip);
    }

    public function testTheVersionIsEscapedWhereverItsUsed()
    {
        // Only a release's version is used, so anything else is left out of the newest image's tags
        $html = (new UpgradeGuide())->steps('docker', $this->context(array('version' => '5.0.0<script>')));

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('5.0.0', $html);
    }

    public static function signals()
    {
        return array(
            'override' => array('override', '<code>$install_type</code>'),
            'docker_marker' => array('docker_marker', 'Docker image says so'),
            'docker_files' => array('docker_files', 'Docker image adds'),
            'git_folder' => array('git_folder', '<code>.git</code></bdi> folder'),
            'git_file' => array('git_file', 'worktree or submodule'),
            'archive_marker' => array('archive_marker', 'release archive'),
            'none' => array('', 'No sign of a Docker, Git, or zip file installation was found.'),
        );
    }

    #[DataProvider('signals')]
    public function testExplainsEachSignal($signal, $expected)
    {
        $this->assertStringContainsString($expected, (new UpgradeGuide())->signalText($signal));
    }

    public function testNamesEachType()
    {
        $guide = new UpgradeGuide();

        $this->assertSame('Zip File', $guide->typeName('zip'));
        $this->assertSame('Softaculous', $guide->typeName('softaculous'));
        $this->assertSame("Couldn't tell", $guide->typeName('unknown'));
        $this->assertSame("Couldn't tell", $guide->typeName('something else'));
    }

    private function context($changes = array())
    {
        return array_merge(array('root' => '/var/www/html/dm', 'version' => '5.0.0', 'backup_url' => '/dm/admin/backup/'),
            $changes);
    }

} //@formatter:on
