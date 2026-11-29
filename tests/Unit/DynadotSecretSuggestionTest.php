<?php
/**
 * /tests/Unit/DynadotSecretSuggestionTest.php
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

use DomainMOD\DynadotSecretSuggestion;
use DomainMOD\RefreshSuggestion;
use DomainMOD\SslFindSuggestion;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/*
 * The warning that Dynadot is retiring its legacy api3 (small fixes batch 5, Greg's choice 2026-11-27): a Dynadot
 * account with an API Key and no API Secret still uses it (see DomainMOD\Dynadot), so administrators see a Dashboard
 * suggestion while any such account exists, until they hide it, and the registrar account's add and edit pages have
 * their own notice
 */
#[RunTestsInSeparateProcesses]
class DynadotSecretSuggestionTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        define('WEB_ROOT', '/dm');
    }

    // A 5.0.0 database with the three flags, Dynadot and GoDaddy registrars, and the accounts given (registrar id, API
    // Key, API Secret)
    protected function database($flag, array $accounts, $version = '5.0.0')
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE settings (db_version TEXT NOT NULL, refresh_suggestion INTEGER NOT NULL DEFAULT 0,
            ssl_find_suggestion INTEGER NOT NULL DEFAULT 0, dynadot_secret_suggestion INTEGER NOT NULL DEFAULT 1)");
        $pdo->exec("INSERT INTO settings (db_version, refresh_suggestion, ssl_find_suggestion, dynadot_secret_suggestion)
            VALUES ('" . $version . "', 1, 1, " . (int) $flag . ")");
        $pdo->exec("CREATE TABLE api_registrars (id INTEGER, name TEXT)");
        $pdo->exec("INSERT INTO api_registrars VALUES (6, 'Dynadot'), (8, 'GoDaddy')");
        $pdo->exec("CREATE TABLE registrars (id INTEGER, api_registrar_id INTEGER)");
        // Two registrars use Dynadot's API, one GoDaddy's, and one none
        $pdo->exec("INSERT INTO registrars VALUES (1, 6), (2, 6), (3, 8), (4, 0)");
        $pdo->exec("CREATE TABLE registrar_accounts (id INTEGER, registrar_id INTEGER, api_key TEXT, api_secret TEXT)");
        foreach ($accounts as $n => $account) {
            $stmt = $pdo->prepare("INSERT INTO registrar_accounts VALUES (?, ?, ?, ?)");
            $stmt->execute(array($n + 1, $account[0], $account[1], $account[2]));
        }
        return $pdo;
    }

    public function testItUsesTheRefreshSuggestionsFlagHandlingWithItsOwnColumn()
    {
        $this->assertTrue(is_subclass_of(DynadotSecretSuggestion::class, RefreshSuggestion::class));
        $this->assertSame('dynadot_secret_suggestion', DynadotSecretSuggestion::COLUMN);
        $this->assertSame('dynadot-secret', DynadotSecretSuggestion::TASK_SLUG);
        $this->assertNotContains(DynadotSecretSuggestion::TASK_SLUG, array(RefreshSuggestion::TASK_SLUG, SslFindSuggestion::TASK_SLUG));
        $this->assertSame('/admin/scheduler/', RefreshSuggestion::LINK);
        $this->assertSame('/admin/scheduler/', SslFindSuggestion::LINK);
        $this->assertSame('/assets/registrar-accounts.php', DynadotSecretSuggestion::LINK);
    }

    // As Dynadot::getDomainList() and getFullInfo() decide it: a blank (or blank-looking) secret means api3
    public function testAnAccountUsesTheLegacyApiWithAKeyAndNoSecret()
    {
        $this->assertTrue(DynadotSecretSuggestion::usesLegacyApi('Dynadot', 'key', ''));
        $this->assertTrue(DynadotSecretSuggestion::usesLegacyApi('Dynadot', 'key', '  '));
        $this->assertFalse(DynadotSecretSuggestion::usesLegacyApi('Dynadot', 'key', 'secret'), 'it uses the RESTful API');
        $this->assertFalse(DynadotSecretSuggestion::usesLegacyApi('Dynadot', '', ''), 'no key, so no API at all');
        $this->assertFalse(DynadotSecretSuggestion::usesLegacyApi('GoDaddy', 'key', ''), 'another registrar');
        $this->assertFalse(DynadotSecretSuggestion::usesLegacyApi('', 'key', ''), 'a registrar without an API');
    }

    public function testItCountsOnlyDynadotAccountsWithAKeyAndNoSecret()
    {
        $pdo = $this->database(1, array(array(1, 'k1', ''), array(2, 'k2', ' '), array(1, 'k3', 's3'), array(1, '', ''),
            array(3, 'k5', ''), array(4, 'k6', '')));
        $this->assertSame(2, DynadotSecretSuggestion::legacyAccounts($pdo));
        // A secret of tabs or line breaks is blank to the import too, and a key of them is no key
        $this->assertSame(1, DynadotSecretSuggestion::legacyAccounts($this->database(1, array(array(2, 'k7', "\t\n")))));
        $this->assertSame(0, DynadotSecretSuggestion::legacyAccounts($this->database(1, array(array(1, "\t", '')))));
        $this->assertSame(array(1, 2), DynadotSecretSuggestion::registrarIds($pdo));
        $this->assertSame(0, DynadotSecretSuggestion::legacyAccounts(new \PDO('sqlite::memory:')), 'tables that can\'t be read');
    }

    // Live: it shows while an account needs it, goes once every account has a secret, and comes back if one loses it
    public function testItShowsWhileAnAccountUsesTheLegacyApiAndNeverToOthers()
    {
        $pdo = $this->database(1, array(array(1, 'k1', ''), array(2, 'k2', 's2')));
        $this->assertTrue(DynadotSecretSuggestion::shows($pdo, 1, '0', false));
        $this->assertSame(1, DynadotSecretSuggestion::shownCount($pdo, 1, '0', false));
        $this->assertFalse(DynadotSecretSuggestion::shows($pdo, 0, '0', false), 'not an administrator');
        $this->assertFalse(DynadotSecretSuggestion::shows($pdo, 1, '1', false), 'read-only');
        // The Dashboard passes System::authFlags(), whose flags are integers
        $this->assertTrue(DynadotSecretSuggestion::shows($pdo, 1, 0, false));
        $this->assertFalse(DynadotSecretSuggestion::shows($pdo, 1, 1, false), 'read-only, as an integer');
        $this->assertFalse(DynadotSecretSuggestion::shows($pdo, 1, '0', true), 'the demo');
        $this->assertFalse(DynadotSecretSuggestion::shows($this->database(1, array(array(1, 'k1', '')), '4.27.0'), 1, '0', false),
            'before the database update adds the column');

        $pdo->exec("UPDATE registrar_accounts SET api_secret = 's1' WHERE id = 1");
        $this->assertFalse(DynadotSecretSuggestion::shows($pdo, 1, '0', false), 'every account has its secret');
        $pdo->exec("UPDATE registrar_accounts SET api_secret = '' WHERE id = 2");
        $this->assertSame(1, DynadotSecretSuggestion::shownCount($pdo, 1, '0', false), 'a secret removed later');
    }

    // Its Hide button hides it for good, whatever the accounts, and leaves the other two suggestions as they were
    public function testHidingItClearsOnlyItsOwnFlag()
    {
        $pdo = $this->database(1, array(array(1, 'k1', '')));
        $this->assertTrue(DynadotSecretSuggestion::clear($pdo));
        $this->assertFalse(DynadotSecretSuggestion::shows($pdo, 1, '0', false));
        $this->assertSame(array('1', '1', '0'), array_map('strval', $pdo->query("SELECT refresh_suggestion, ssl_find_suggestion,
            dynadot_secret_suggestion FROM settings")->fetch(\PDO::FETCH_NUM)));
        $this->assertFalse(DynadotSecretSuggestion::clearIfOn($pdo), 'there\'s no task to turn on');
        DynadotSecretSuggestion::flagOnUpgrade($pdo);
        $this->assertSame(0, (int) $pdo->query("SELECT dynadot_secret_suggestion FROM settings")->fetchColumn(), 'the upgrade sets nothing');
    }

    // Its row in the Suggestions card counts the accounts in its summary and full text, and names its suggestion for the
    // card's Hide form
    public function testTheSuggestionCountsTheAccountsAndNamesItsDismissal()
    {
        $one = DynadotSecretSuggestion::row(1);
        $this->assertSame('dynadot-secret', $one['task']);
        $this->assertSame('Add the API Secret to 1 Dynadot account', $one['summary']);
        $this->assertSame('/dm/assets/registrar-accounts.php', $one['url']);
        $this->assertSame('bi-plug', $one['icon']);
        $this->assertSame('warning', $one['colour']);
        $this->assertStringContainsString('and 1 Dynadot registrar account still uses it because it has no API Secret.', $one['details']);
        $this->assertStringContainsString('open Tools -&gt; API in your Dynadot account and enter the Secret Key as the account&#039;s API Secret in <a href="/dm/assets/registrar-accounts.php">Registrar Accounts</a>.', $one['details']);
        $many = DynadotSecretSuggestion::row(1234);
        $this->assertSame('Add the API Secret to 1,234 Dynadot accounts', $many['summary']);
        $this->assertStringContainsString('and 1,234 Dynadot registrar accounts still use it because they have no API Secret.', $many['details']);
        $this->assertStringContainsString('Registrar Accounts', DynadotSecretSuggestion::clearedMessage());
        // The menu path uses an arrow, and the two values are the ones Dynadot's Tools -> API page names
        foreach (array(DynadotSecretSuggestion::addNotice(), DynadotSecretSuggestion::editNotice()) as $notice) {
            $this->assertStringContainsString('Tools -> API', $notice);
            $this->assertStringContainsString('Secret Key', $notice);
        }
        $this->assertStringContainsString('the Production Key as the API Key', DynadotSecretSuggestion::addNotice());
    }

    public function testTheDashboardThePagesAndTheDismissalUseIt()
    {
        $dashboard = file_get_contents(DIR_ROOT . '/dashboard/index.php');
        $this->assertStringContainsString("\$dynadot_flags = \$system->authFlags();", $dashboard);
        $this->assertStringContainsString("\$dynadot_legacy_count = DomainMOD\\DynadotSecretSuggestion::shownCount(\$pdo, \$dynadot_flags['admin'], \$dynadot_flags['read_only'], DEMO_INSTALLATION == true);", $dashboard);
        $this->assertStringContainsString("    \$suggestions[] = DomainMOD\\DynadotSecretSuggestion::row(\$dynadot_legacy_count);", $dashboard);

        $dismissal = file_get_contents(DIR_ROOT . '/admin/scheduler/suggestion.php');
        $this->assertStringContainsString('DomainMOD\\DynadotSecretSuggestion::TASK_SLUG => DomainMOD\\DynadotSecretSuggestion::class);', $dismissal);
        $this->assertStringContainsString("sprintf(\$suggestion::clearedMessage(), '<a href=\"' . htmlspecialchars(\$suggestion::clearedUrl(), ENT_QUOTES, 'UTF-8') . '\">', '</a>')", $dismissal);
        // The cleared message links where the suggestion does: the registrar accounts for this one
        $this->assertStringContainsString('return WEB_ROOT . static::LINK;', file_get_contents(DIR_ROOT . '/classes/DomainMOD/RefreshSuggestion.php'));

        // The add page marks the registrars that use Dynadot's API, shows the notice for the one chosen, and loads the
        // script that follows the menu
        $add = file_get_contents(DIR_ROOT . '/assets/add/registrar-account.php');
        $this->assertStringContainsString("in_array((int) \$row->id, \$dynadot_registrar_ids, true) ? array('dynadot' => '1') : array());", $add);
        $this->assertStringContainsString("echo '<div class=\"domainmod-span-all\" data-dynadot-secret-notice' . (\$dynadot_chosen ? '' : ' hidden') . '>'", $add);
        // It starts out shown when the menu opens on a Dynadot registrar: the saved or submitted one, or the first,
        // which the browser picks when none matches
        $this->assertStringContainsString("\$dynadot_opens_on = in_array((int) \$to_compare, array_map('intval', array_column(\$result, 'id')), true) ? (int) \$to_compare : (int) (\$result[0]->id ?? 0);", $add);
        $this->assertStringContainsString("\$dynadot_chosen = in_array(\$dynadot_opens_on, \$dynadot_registrar_ids, true);", $add);
        $this->assertLessThan(strpos($add, '$dynadot_opens_on = '), strpos($add, 'ORDER BY `name` ASC")->fetchAll();'));
        $this->assertStringContainsString("<script src=\"<?php echo \$layout->assetUrl('js/dynadot-secret-notice.js'); ?>\"></script>", $add);
        $script = file_get_contents(DIR_ROOT . '/js/dynadot-secret-notice.js');
        $this->assertStringContainsString("notice.hidden = !chosen || chosen.getAttribute('data-dynadot') !== '1';", $script);
        $this->assertStringContainsString("menu.addEventListener('change', follow);", $script);

        // The edit page shows its notice in the API Credentials, from the saved key and secret
        $edit = file_get_contents(DIR_ROOT . '/assets/edit/registrar-account.php');
        $this->assertStringContainsString('$uses_dynadot_legacy_api = DomainMOD\\DynadotSecretSuggestion::usesLegacyApi($api_registrar_name, $saved_api_key, $saved_api_secret);', $edit);
        $credentials = substr($edit, strpos($edit, 'if ($has_api_support >= 1) {'));
        $this->assertLessThan(strpos($credentials, "_('API Requirements')"), strpos($credentials, 'DomainMOD\\DynadotSecretSuggestion::editNotice()'));

        // The update block, in the draft until the version bump and in the update file's 4.27.0 block once it's there
        // (the dev preview, and the version bump), adds the column before the transaction, starting at 1, after
        // mfa_key_suggestion, sets no flag inside it, and changes the Dynadot notes' menu path inside it
        $draft = DIR_ROOT . '/.data/release/v5.0.0/v5.0.0-db/update-block.php';
        $updates = (string) file_get_contents(DIR_ROOT . '/_includes/updates/4.24.02-current.inc.php');
        $start = strpos($updates, "if (\$current_db_version === '4.27.0') {");
        $sources = array();
        if (is_file($draft)) $sources['the draft block'] = (string) file_get_contents($draft);
        if ($start !== false) $sources['the update file'] = substr($updates, $start);
        foreach ($sources as $name => $block) {
            $flat = preg_replace('/\s+/', ' ', $block);
            $column = strpos($flat, "ADD `dynadot_secret_suggestion` TINYINT(1) NOT NULL DEFAULT '1' AFTER `mfa_key_suggestion`");
            $this->assertNotFalse($column, $name);
            $mfa_column = strpos($flat, "ADD `mfa_key_suggestion` TINYINT(1)");
            $this->assertNotFalse($mfa_column, $name . ': the column it goes after is added first');
            $this->assertLessThan($column, $mfa_column, $name);
            $this->assertLessThan(strpos($flat, '$pdo->beginTransaction();'), $column, $name);
            $this->assertStringNotContainsString('DynadotSecretSuggestion::flagOnUpgrade', $block, $name);
            $notes = strpos($flat, "SET notes = REPLACE(notes, 'Tools > API', 'Tools -> API'),");
            $this->assertNotFalse($notes, $name);
            $this->assertGreaterThan(strpos($flat, '$pdo->beginTransaction();'), $notes, $name);
            $this->assertLessThan(strpos($flat, '$upgrade->database($new_version);'), $notes, $name);
        }

        // The installer, once it has this part, adds the column after mfa_key_suggestion, as an upgrade does, and its
        // Dynadot notes give the menu path with "->"
        $install = (string) file_get_contents(DIR_ROOT . '/install/go.php');
        if (strpos($install, 'dynadot_secret_suggestion') !== false) {
            $this->assertMatchesRegularExpression("/`mfa_key_suggestion` TINYINT\\(1\\) NOT NULL DEFAULT '1',\\s+`dynadot_secret_suggestion` TINYINT\\(1\\) NOT NULL DEFAULT '1',/", $install);
            $this->assertStringNotContainsString('Tools > API', $install);
            $this->assertStringContainsString('under Tools -> API in your Dynadot account', $install);
        }
    }
} //@formatter:on
