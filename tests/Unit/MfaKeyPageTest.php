<?php
/**
 * /tests/Unit/MfaKeyPageTest.php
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
 * The MFA Key page (admin/mfa-key/index.php, Administration -> MFA Key), which shows the MFA key's status and how to set
 * one (see DomainMOD\SecretKey and .data/plans/MFA-SECRET-KEY-PLAN.local.md). It isn't a class, so these tests read its
 * source: it's built like the other Administration pages, a new key is shown only on a POST from an administrator who
 * isn't read-only, off the demo, over HTTPS judged with the live Full URL, and never cached. System Information keeps
 * only the status and a link here, and every page that points to the key's details links here.
 */
class MfaKeyPageTest extends TestCase
{
    private function source($path)
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
        $this->assertNotFalse($source, $path);
        return $source;
    }

    // The same bootstrap and supporting files as its neighbours, for administrators only, with its own title and slug
    public function testItIsBuiltLikeTheOtherAdministrationPages()
    {
        $page = $this->source('admin/mfa-key/index.php');
        $this->assertStringContainsString("require_once DIR_INC . '/settings/admin-mfa-key.inc.php';", $page);
        $this->assertStringContainsString("\$system->authCheck();\n\$system->checkAdminUser(\$_SESSION['s_is_admin'] ?? 0);", $page);
        // And again with the flag as the database has it now, so an administrator demoted in another session sees nothing
        $this->assertStringContainsString("\$auth_flags = \$system->authFlags();\n\$system->checkAdminUser(\$auth_flags['admin']);", $page);
        $this->assertLessThan(strpos($page, "SELECT db_version, full_url"), strpos($page, "\$system->checkAdminUser(\$auth_flags['admin']);"));

        $settings = $this->source('_includes/settings/admin-mfa-key.inc.php');
        $this->assertStringContainsString("\$page_title = _('MFA Key');", $settings);
        $this->assertStringContainsString('$software_section = "admin";', $settings);
        $this->assertStringContainsString('$slug = "admin-mfa-key";', $settings);
        $this->assertFileExists(dirname(__DIR__, 2) . '/_includes/breadcrumbs/admin-mfa-key.inc.php');
    }

    // In the Administration menu and on its landing page, straight after System Settings
    public function testTheMenuAndTheLandingPageListItAfterSystemSettings()
    {
        $menu = $this->source('_includes/layout/menu-main.inc.php');
        $entry = strpos($menu, '<a href="<?php echo $web_root; ?>/admin/mfa-key/" class="nav-link<?php if ($slug == "admin-mfa-key") echo " active"; ?>" aria-label="<?php echo _(\'MFA Key\'); ?>">');
        $this->assertNotFalse($entry);
        $this->assertLessThan($entry, strpos($menu, '/admin/settings/'));
        $this->assertGreaterThan($entry, strpos($menu, '/admin/defaults/'));

        $landing = $this->source('admin/index.php');
        $tile = strpos($landing, "\$layout->landingTile('/admin/mfa-key/', _('MFA Key'),");
        $this->assertNotFalse($tile);
        $this->assertLessThan($tile, strpos($landing, "landingTile('/admin/settings/'"));
        $this->assertGreaterThan($tile, strpos($landing, "landingTile('/admin/defaults/'"));
    }

    // A new key only on a POST from an administrator who isn't read-only, off the demo, over HTTPS judged with the live
    // Full URL, and never cached
    public function testItGuardsTheNewKey()
    {
        $page = $this->source('admin/mfa-key/index.php');
        $flat = preg_replace('/\s+/', ' ', $page);
        $this->assertStringContainsString("header('Cache-Control: no-store');", $page);
        $this->assertStringContainsString("require_once DIR_INC . '/config-demo.inc.php';", $page);
        $this->assertStringContainsString('SELECT db_version, full_url FROM settings', $flat);
        $this->assertStringContainsString("\$mfa_key_can_change = \$auth_flags['read_only'] === 0 && DEMO_INSTALLATION == false;", $page);
        // The full check, saved credentials included (see DomainMOD\KeyState::status())
        $this->assertStringContainsString("if (\$mfa_key_state === 'none' && \$keys_status === 'none' && \$mfa_key_can_change) {", $page);
        // and a credential check that failed never counts as "No key yet", nor does a schema that couldn't be read (which
        // KeyState::status() throws for)
        $this->assertStringContainsString("        self::checkedSchema(\$pdo);\n", file_get_contents(dirname(__DIR__, 2) . '/classes/DomainMOD/KeyState.php'));
        $this->assertStringContainsString("\$keys_lines = array(_(\"The saved credentials couldn't be checked.\"));\n    // (so Show a New Key isn't offered from a check that failed)\n    \$keys_status = 'unknown';", $page);
        $this->assertStringContainsString("if (!DomainMOD\\SecretKey::canShow(\$mfa_settings['full_url'] ?? '')) {", $page);
        $this->assertStringContainsString("} elseif (\$_SERVER['REQUEST_METHOD'] === 'POST' && (\$_POST['mfa_key_show'] ?? '') === '1') {", $page);
        $this->assertStringContainsString('(new DomainMOD\\Csrf())->field()', $page);
        // A POST without the session's token is refused by debug.inc.php before the page reads it
        $this->assertLessThan(strpos($page, "\$_POST['mfa_key_show']"), strpos($page, "require_once DIR_INC . '/debug.inc.php';"));
        $debug = $this->source('_includes/debug.inc.php');
        $this->assertStringContainsString("\$csrf->check(\$_SERVER['REQUEST_URI'] ?? '');", $debug);
        $this->assertStringContainsString("js/copy-command.js", $page);
        $this->assertStringNotContainsString('s_full_url', $page, 'never the session\'s cached Full URL');
        // The suggestion is made in the one branch that passed every check
        $this->assertSame(1, substr_count($page, 'DomainMOD\\SecretKey::suggest()'));
        $this->assertLessThan(strpos($page, 'DomainMOD\\SecretKey::suggest()'), strpos($page, '$mfa_key_can_change'));
    }

    // A check that fails says so, and a database waiting for its upgrade isn't queried
    public function testItSaysWhenTheKeyCantBeChecked()
    {
        $page = $this->source('admin/mfa-key/index.php');
        $this->assertStringContainsString("\$mfa_key_status = htmlspecialchars(_(\"Couldn't be checked\"), ENT_QUOTES, 'UTF-8');", $page);
        $this->assertStringContainsString("DomainMOD\\TwoFactor::isAvailable((string) \$mfa_settings['db_version'])", $page);
        $this->assertStringContainsString("_('MFA will be available once the database has been upgraded.')", $page);
        $this->assertStringContainsString('DomainMOD\\SecretKey::overallStatusHtml($pdo, $mfa_key_counts)', $page);
        // shown as not checked when a check fails, here or above, rather than stopping the page
        $this->assertStringContainsString("\$mfa_key_status = \$keys_status === 'unknown' ? htmlspecialchars(_(\"Couldn't be checked\"), ENT_QUOTES, 'UTF-8')", $page);
    }

    // System Information keeps the status, to administrators as the database has them, with a link here, and nothing
    // that shows or makes a key
    public function testSystemInformationShowsOnlyTheStatusAndALink()
    {
        $info = $this->source('admin/info/index.php');
        $this->assertStringContainsString("if (\$auth_flags['admin'] === 1) {", $info);
        $this->assertStringContainsString('DomainMOD\\SecretKey::overallStatusHtml($pdo, $mfa_key_counts)', $info);
        $this->assertStringContainsString("sprintf(_('%sAdministration -> MFA Key%s shows the MFA key\\'s details.'), '<a href=\"' . WEB_ROOT . '/admin/mfa-key/\">', '</a>')", $info);
        foreach (array('SecretKey::suggest()', 'SecretKey::setupHtml(', 'SecretKey::countLines(', 'mfa_key_show', 'Show a New Key',
                     'Cache-Control: no-store', 'js/copy-command.js') as $gone) {
            $this->assertStringNotContainsString($gone, $info, $gone);
        }
    }

    // Every page that points to the key's details links here, never to System Information
    public function testThePagesThatPointToTheKeyLinkHere()
    {
        foreach (array('classes/DomainMOD/MfaKeySuggestion.php', 'admin/settings/index.php', 'settings/security/index.php',
                     'classes/DomainMOD/SecretKey.php', '_includes/config.SAMPLE.inc.php') as $path) {
            $source = $this->source($path);
            $this->assertStringNotContainsString('Administration -> System Information', $source, $path);
            $this->assertStringNotContainsString('/admin/info/', $source, $path);
        }
        $this->assertStringContainsString("return WEB_ROOT . '/admin/mfa-key/';", $this->source('classes/DomainMOD/MfaKeySuggestion.php'));
        $this->assertStringContainsString("'<a href=\"' . WEB_ROOT . '/admin/mfa-key/\">'", $this->source('admin/settings/index.php'));
        $security = $this->source('settings/security/index.php');
        $this->assertStringContainsString("sprintf(_('%sAdministration -> MFA Key%s shows how to set one.'), '<a href=\"' . WEB_ROOT . '/admin/mfa-key/\">', '</a>')", $security);
        // During a sign-in step, the page can't be opened yet, so it's named without a link
        $this->assertStringContainsString("_(\"Once you've finished this step, Administration -> MFA Key shows how to set one.\")", $security);
    }

    // Keys Used's From and Until are stored in UTC and shown in the user's time zone, marked left-to-right (5.0.0's first
    // build showed them as stored)
    public function testKeysUsedTimesAreInTheUsersTimeZone()
    {
        $page = $this->source('admin/mfa-key/index.php');
        $this->assertStringContainsString("return \$time->toUserTimezone(\$stored, 'Y-m-d H:i');", $page);
        $this->assertStringContainsString("array(\$keys_entry['id'], \$keys_role, \$keys_time(\$keys_entry['from']), \$keys_time(\$keys_entry['to']));", $page);
        $this->assertStringContainsString("<td><?php echo \$keys_from === '' ? '' : \$layout->ltr(\$keys_from); ?></td><td><?php echo \$keys_to === '' ? '' : \$layout->ltr(\$keys_to); ?></td>", $page);

        $session = $_SESSION ?? null;
        $_SESSION = array('s_default_timezone' => 'Asia/Tokyo');
        try {
            $time = new \DomainMOD\Time();
            $this->assertSame('2026-11-30 05:00', $time->toUserTimezone('2026-11-29 20:00:00', 'Y-m-d H:i'));
            // The key in use has no Until, which stays empty
            $this->assertSame('', $time->toUserTimezone('', 'Y-m-d H:i'));
        } finally {
            $_SESSION = $session;
        }
    }

    // config.SAMPLE.inc.php's MFA Key comment names every kind of credential the key encrypts: each column in
    // SecretBox::COLUMNS has its words there (5.0.0's single sign-on secret and 5.01.0's notification and publishing
    // secrets were missing, found by the 5.01.0 docs audit)
    public function testTheSampleConfigNamesEveryEncryptedCredential()
    {
        $lines = array();
        $in_comment = false;
        foreach (explode("\n", $this->source('_includes/config.SAMPLE.inc.php')) as $line) {
            if (strpos($line, '// MFA Key (optional') === 0) $in_comment = true;
            elseif ($in_comment && strpos($line, '// $secret_key') === 0) break;
            elseif ($in_comment) $lines[] = substr($line, 3);
        }
        $comment = implode(' ', $lines);
        // Each encrypted column, by table, and the words that name it in the comment
        $words = array(
            'registrar_accounts' => array('password' => 'registrar and SSL provider account passwords', 'api_key' => 'API keys',
                'api_secret' => 'API secrets', 'account_id' => 'and Account IDs'),
            'ssl_accounts' => array('password' => 'registrar and SSL provider account passwords'),
            'dw_servers' => array('api_token' => "the Data Warehouse servers' API tokens", 'hash' => 'and remote access keys'),
            'settings' => array('smtp_password' => 'the SMTP password'),
            'sso_providers' => array('client_secret' => 'the single sign-on client secret'),
            'notification_channels' => array('secrets' => "each notification channel's secrets"),
            'for_sale_publish' => array('password' => 'the For Sale publishing password', 'private_key' => 'and private key'));
        $columns = array_map(function ($table_words) { return array_keys($table_words); }, $words);
        $expected = \DomainMOD\SecretBox::COLUMNS;
        ksort($columns);
        ksort($expected);
        foreach ($expected as &$table_columns) sort($table_columns);
        unset($table_columns);
        foreach ($columns as &$table_columns) sort($table_columns);
        unset($table_columns);
        $this->assertSame($expected, $columns);
        foreach ($words as $table => $table_words) {
            foreach ($table_words as $column => $phrase) $this->assertStringContainsString($phrase, $comment, $table . '.' . $column);
        }
        $this->assertStringContainsString("each user's MFA secret", $comment);
    }

} //@formatter:on
