<?php
/**
 * /tests/Unit/DomainHealthTest.php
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

use DomainMOD\DomainHealth;
use DomainMOD\RedirectCheck;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/*
 * DomainHealth's SQL text and display, without a database: each check's expression and the overall health, the
 * filters, the dates the checks compare with, the setting, the list cell and export text, and where the pages read
 * them. The expressions themselves run against a database in the manual test plan.
 */
class DomainHealthTest extends TestCase
{
    const DATES = array('today' => '2026-12-04', 'soon' => '2027-01-03', 'expired_since' => '2026-11-04 08:00:00');

    protected function tearDown(): void
    {
        DomainHealth::resetAvailable();
        RedirectCheck::resetAvailable();
    }

    public function testEveryCheckIsWrittenOnTheDomainsTableAloneWithTheMarker()
    {
        foreach (DomainHealth::CHECKS as $check) {
            foreach (array('d', 'domains') as $outer) {
                $sql = DomainHealth::checkSql($check, $outer, self::DATES, DomainHealth::CHECKS);
                $this->assertStringContainsString(DomainHealth::SQL_MARKER, $sql, $check);
                $this->assertDoesNotMatchRegularExpression('/(?<![a-z_])(r|ra|o|cat|dns|ip|hs|f|dfd)\./', $sql, $check);
                if ($outer === 'domains') $this->assertDoesNotMatchRegularExpression('/(?<![a-z_])d\./', $sql, $check);
            }
        }
        // A check that isn't built is Not Checked for every domain
        $this->assertSame('NULL ' . DomainHealth::SQL_MARKER, DomainHealth::checkSql('dns', 'd', self::DATES, array('renewal')));
        $this->assertStringContainsString("d.expiry_date < '2026-12-04' THEN 2", DomainHealth::checkSql('renewal', 'd', self::DATES, array('renewal')));
        $this->assertStringContainsString("hss3.valid_to >= '2026-11-04 08:00:00'", DomainHealth::checkSql('ssl', 'd', self::DATES, array('ssl')));
        $redirect = DomainHealth::checkSql('redirect', 'd', self::DATES, array('redirect'));
        $this->assertStringContainsString(RedirectCheck::TABLE_SQL, $redirect);
        $this->assertStringContainsString('hrc.config_revision = d.redirect_revision', $redirect);
        $this->assertStringContainsString('hrc.domain = d.domain', $redirect);
        // A Problem state is 2 (Problem), a Warning 1, OK 0, and anything else Not Checked, and a domain that isn't a
        // redirect has no Redirect check
        $this->assertStringContainsString("CASE hrc.state WHEN 'problem' THEN 2 WHEN 'warning' THEN 1 WHEN 'ok' THEN 0 ELSE NULL END", $redirect);
        $this->assertStringStartsWith("(CASE WHEN d.redirect_url = '' THEN NULL ELSE ", $redirect);
    }

    // The overall health is the worst counted check, Not Checked when every one is, and none at all with every check off
    public function testTheOverallHealthCountsOnlyTheTurnedOnChecks()
    {
        $overall = DomainHealth::overallSql('d', self::DATES, array('renewal', 'lock'), DomainHealth::CHECKS);
        $this->assertStringStartsWith("(CASE WHEN d.active IN ('1', '2', '3', '4', '5', '6', '7', '8', '9') THEN NULLIF(GREATEST(-1, -1, COALESCE(", $overall);
        $this->assertStringEndsWith(", -1)), -1) ELSE NULL END)", $overall);
        $this->assertSame(2, substr_count($overall, 'COALESCE('));
        $this->assertStringNotContainsString('domain_dns_check', $overall);
        // One check still has GREATEST()'s two arguments
        $this->assertSame(1, substr_count(DomainHealth::overallSql('d', self::DATES, array('dns'), DomainHealth::CHECKS), 'COALESCE('));
        $this->assertNull(DomainHealth::overallSql('d', self::DATES, array(), DomainHealth::CHECKS));
    }

    public function testTheFilters()
    {
        $this->assertStringEndsWith(' = 2 ', DomainHealth::filterCondition('problem', 'd', self::DATES, array('renewal'), DomainHealth::CHECKS));
        $this->assertStringEndsWith(' >= 1 ', DomainHealth::filterCondition('attention', 'd', self::DATES, array('renewal'), DomainHealth::CHECKS));
        $this->assertSame('', DomainHealth::filterCondition('bad', 'd', self::DATES, array('renewal'), DomainHealth::CHECKS));
        $this->assertSame('', DomainHealth::filterCondition('ok', 'd', self::DATES, array(), DomainHealth::CHECKS));
        // Every Redirect choice holds the live condition, so Is and Not a Redirect together list exactly the live domains
        foreach (DomainHealth::REDIRECT_FILTERS as $choice) {
            $sql = DomainHealth::redirectCondition($choice, 'domains', DomainHealth::CHECKS);
            $this->assertStringContainsString("domains.active IN ('1', '2', '3', '4', '5', '6', '7', '8', '9')", $sql, $choice);
            $this->assertTrue(DomainHealth::sqlUsesHealth($sql), $choice);
        }
        $this->assertStringContainsString("d.redirect_url <> ''", DomainHealth::redirectCondition('is', 'd', DomainHealth::CHECKS));
        $this->assertStringContainsString("d.redirect_url = ''", DomainHealth::redirectCondition('not', 'd', DomainHealth::CHECKS));
        $this->assertSame('', DomainHealth::redirectCondition('nope', 'd', DomainHealth::CHECKS));
        $this->assertFalse(DomainHealth::sqlUsesHealth(' AND d.active = 1 '));
        $this->assertSame(DomainHealth::FILTERS, array_keys(DomainHealth::filterChoices()));
        $this->assertSame(DomainHealth::REDIRECT_FILTERS, array_keys(DomainHealth::redirectChoices()));
    }

    // The 30 days are measured from the user's date, and the SSL rules' cutoff is the start of that day in their zone, in UTC
    public function testTheDatesFollowTheUsersDayAndTimeZone()
    {
        $this->assertSame(array('today' => '2026-12-04', 'soon' => '2027-01-03', 'expired_since' => '2026-11-03 15:00:00'),
            DomainHealth::dates('2026-12-04', 'Asia/Tokyo'));
        $this->assertSame('2026-11-04 00:00:00', DomainHealth::dates('2026-12-04', 'UTC')['expired_since']);
        $this->expectException(\InvalidArgumentException::class);
        DomainHealth::dates("2026-12-04' OR 1", 'UTC');
    }

    // The setting keeps only known checks, in their order, and an empty one means every check off
    public function testTheSetting()
    {
        $this->assertSame(array('renewal', 'dns', 'redirect'), DomainHealth::parseSetting('redirect, dns,renewal,bogus'));
        $this->assertSame(array(), DomainHealth::parseSetting(''));
        $this->assertSame(DomainHealth::CHECKS, DomainHealth::parseSetting(DomainHealth::DEFAULT_SETTING));
        $this->assertSame('Renewal, DNS', DomainHealth::settingText('dns,renewal'));
        $this->assertSame('None', DomainHealth::settingText(''));
        $this->assertSame(DomainHealth::CHECKS, array_keys(DomainHealth::checkNames()));
        // Without a database there's no health, so nothing is built or shown
        $this->assertFalse(DomainHealth::isAvailable(new \DomainMOD\Tests\Support\UnconnectedDatabase()));
    }

    public function testTheListCellAndTheExport()
    {
        // The Export's redirect columns are selected even when no check counts (here, with no database, none is built),
        // and the rows include them whenever health is available
        $select = DomainHealth::listSelect(self::DATES);
        $this->assertStringContainsString('d.redirect_url AS health_redirect_url, d.redirect_type AS health_redirect_type', $select);
        $this->assertStringNotContainsString('health_overall', $select);
        // The Health column stays while health is available, showing a dash with every check turned off
        $this->assertStringContainsString("if (!DomainHealth::isAvailable()) continue;",
            (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/DomainListColumns.php'));
        $this->assertSame('d.domain', DomainHealth::listSort());
        $this->assertStringContainsString('$this->with_health = $with && DomainHealth::isAvailable($this->pdo);',
            (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/DomainList.php'));
        // Change History's search never gives NULL for a value, so an excluded word still matches the rows without it
        $columns = (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/ChangeHistoryListColumns.php');
        $this->assertSame(2, substr_count($columns, " THEN ch.old_value ELSE '' END\"") + substr_count($columns, " THEN ch.new_value ELSE '' END\""));
        $this->assertSame(2, substr_count($columns, " THEN '' ELSE ch.old_value END\"") + substr_count($columns, " THEN '' ELSE ch.new_value END\""));
        $row = (object) array('id' => 7, 'active' => '1', 'health_overall' => '2', 'health_renewal' => '0',
            'health_lock' => '1', 'health_redirect' => '2');
        $cell = DomainHealth::listCell($row);
        $this->assertStringContainsString('href="edit.php?did=7#domainmod-section-health"', $cell);
        $this->assertStringContainsString('Problem', $cell);
        $this->assertStringContainsString("The redirect isn&#039;t working.", $cell);
        $this->assertSame("Problem " . DomainHealth::shortSentence('lock', 1) . " The redirect isn't working.", DomainHealth::exportText($row));
        // SSL Certificate's OK sentence names the live certificates, the only ones it can be OK for (an Expired one only
        // ever counts as a problem)
        $this->assertSame('The linked live SSL certificates are in date.', DomainHealth::sentence('ssl', 0, array()));
        // A redirect that reaches the right address with the wrong kind of redirect says so on the edit page and in the
        // list, rather than that its check didn't pass
        $wrong = array('health_redirect_url' => 'https://example.net/', 'health_redirect_result' => 'wrong_type');
        $this->assertSame('It redirects to the right address, but with a permanent redirect instead of a temporary one.',
            DomainHealth::sentence('redirect', 1, $wrong + array('health_redirect_type' => RedirectCheck::TYPE_TEMPORARY)));
        $this->assertSame('It redirects to the right address, but with a temporary redirect instead of a permanent one.',
            DomainHealth::sentence('redirect', 1, $wrong + array('health_redirect_type' => RedirectCheck::TYPE_PERMANENT)));
        $this->assertSame("Its last check didn't pass.", DomainHealth::sentence('redirect', 1,
            array('health_redirect_url' => 'https://example.net/', 'health_redirect_result' => 'wrong_target')));
        $wrong_row = (object) array('id' => 7, 'active' => '1', 'health_overall' => '1', 'health_redirect' => '1',
            'health_redirect_result' => 'wrong_type');
        $this->assertSame('Warning ' . RedirectCheck::resultHint('wrong_type'), DomainHealth::exportText($wrong_row));
        $this->assertStringContainsString('data-bs-title="' . htmlspecialchars(RedirectCheck::resultHint('wrong_type'), ENT_QUOTES, 'UTF-8') . '"',
            DomainHealth::listCell($wrong_row));
        $this->assertSame("Warning The redirect didn't pass its last check.", DomainHealth::exportText((object) array('id' => 7,
            'active' => '1', 'health_overall' => '1', 'health_redirect' => '1', 'health_redirect_result' => 'no_redirect')));
        // The edit page's query selects what the sentence needs
        $health = (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/DomainHealth.php');
        $this->assertStringContainsString("\$select[] = 'd.redirect_type AS health_redirect_type';", $health);
        $this->assertStringContainsString("\$select[] = '(SELECT hrr.result ' . RedirectCheck::TABLE_SQL . ' hrr WHERE hrr.domain_id = d.id AND hrr.domain = d.domain'\n"
            . "                . ' AND hrr.config_revision = d.redirect_revision) AS health_redirect_result';", $health);
        // Not Checked when every counted check is, and a dash for a domain that isn't live or a list without health
        $none = (object) array('id' => 8, 'active' => '1', 'health_overall' => null);
        $this->assertStringContainsString('Not Checked', DomainHealth::listCell($none));
        $this->assertSame('-', DomainHealth::listCell((object) array('id' => 9, 'active' => '10', 'health_overall' => '0')));
        $this->assertSame('-', DomainHealth::listCell((object) array('id' => 9, 'active' => '1')));
        $this->assertSame('', DomainHealth::exportText((object) array('id' => 9, 'active' => '0', 'health_overall' => '2')));
        foreach (array(null, '0', '1', '2') as $value) {
            $this->assertCount(3, DomainHealth::stateBadgeParts($value));
        }
    }

    // The pages read the same expressions: the list, its data endpoint, the Raw List, the Export, the Dashboard, and the
    // edit page, and the health signature travels with the list's state
    public function testEachCheckLinksToWhereItsDetailsAre()
    {
        $link = new \ReflectionMethod(DomainHealth::class, 'detailsLink');
        // Every certificate status, since a certificate Refresh has set to Expired can be the reason for a Problem
        $this->assertSame('../ssl/index.php?did=7&is_active=ALL', $link->invoke(null, 'ssl', 7));
        // A failed refresh is explained in the status line at the top of Change History
        $this->assertSame('#domainmod-section-history', $link->invoke(null, 'refresh', 7));
        // Every section a link points at is one the edit page draws
        $sources = '';
        foreach (array('domains/edit.php', 'classes/DomainMOD/DomainStatus.php', 'classes/DomainMOD/LiveDns.php',
                     'classes/DomainMOD/ChangeHistoryListColumns.php') as $file) {
            $sources .= (string) file_get_contents(DIR_ROOT . '/' . $file);
        }
        foreach (DomainHealth::CHECKS as $check) {
            $target = $link->invoke(null, $check, 7);
            if ($check === 'ssl') continue;
            $this->assertStringStartsWith('#domainmod-section-', $target);
            $this->assertMatchesRegularExpression("/formSection\(_\('[^']+'\), '" . preg_quote(substr($target, strlen('#domainmod-section-')), '/') . "'/", $sources, $check);
        }
    }

    public function testThePagesUseTheSameExpressions()
    {
        $page = (string) file_get_contents(DIR_ROOT . '/domains/index.php');
        $this->assertStringContainsString("\$health = DomainMOD\\DomainHealth::normalizeFilter(\$_REQUEST['health'] ?? '');", $page);
        $this->assertStringContainsString("\$_SESSION['s_raw_list_health'] = \$health_signature;", $page);
        $this->assertStringContainsString("'hsig' => \$health_signature", $page);
        // A refused export lands on a freshly drawn list, so it says nothing was exported rather than to reload
        $this->assertStringContainsString('htmlspecialchars(DomainMOD\\DomainHealth::exportRefusedMessage(), ENT_QUOTES', $page);
        $this->assertStringNotContainsString('DomainHealth::changedMessage()', $page);
        $this->assertStringContainsString('nothing was exported', \DomainMOD\DomainHealth::exportRefusedMessage());
        $this->assertStringNotContainsStringIgnoringCase('reload', \DomainMOD\DomainHealth::exportRefusedMessage());
        $this->assertStringContainsString("|| \$health !== '' || \$redirect !== '' ||", $page);
        // Redirects To is exported as stored, never HTML-decoded (an &amp; in a query string stays as it is)
        $this->assertStringContainsString('DomainMOD\\Export::decoded(DomainMOD\\RedirectCheck::displayUrl($redirect_to))', $page);
        $data = (string) file_get_contents(DIR_ROOT . '/domains/list-data.php');
        $this->assertStringContainsString("'reason' => 'health'", $data);
        // The list's own refresh answers with the reload message, never the export one
        $this->assertStringContainsString("\$respond(409, array('error' => DomainMOD\\DomainHealth::changedMessage(), 'reload' => true, 'reason' => 'health'));", $data);
        $this->assertStringContainsString("answer.reason === 'health'", (string) file_get_contents(DIR_ROOT . '/js/server-list.js'));
        // and its Reload link is the list's whole state, filters applied through the form included
        $this->assertStringContainsString("showMessage('reload', answer.error, messages.reloadLink, config.reloadUrl || window.location.href);",
            (string) file_get_contents(DIR_ROOT . '/js/server-list.js'));
        $edit = (string) file_get_contents(DIR_ROOT . '/domains/edit.php');
        $this->assertSame(3, substr_count($edit, 'DomainMOD\\DomainHealth::editCard($pdo, $did'));
        // Check Now is handled before the Save's checks, and its form is never inside the Save form
        $this->assertLessThan(strpos($edit, '$links_available = DomainMOD\\DomainHostingLinks::isAvailable($pdo);'),
            strpos($edit, "(\$_POST['redirect_check_now'] ?? '') === '1'"));
        $this->assertGreaterThan(strpos($edit, "echo \$form->showFormBottom('');"), strpos($edit, 'id="domainmod-redirect-check-form"'));
        $this->assertStringContainsString('DomainMOD\\RedirectCheck::generationMessage($_POST[\'generation\'] ?? null)', $edit);
        $this->assertStringNotContainsString('RestoreGeneration::unavailableMessage()', $edit);
        // Check Now stays hidden until htmx binds its form: hidden is on a plain wrapper, since d-flex would override it
        $this->assertStringContainsString("'<div data-domainmod-redirect-check hidden><div class=\"d-flex", $edit);
        // Check Now's button is described by its help text
        $this->assertStringContainsString('aria-describedby="domainmod-redirect-check-help"', $edit);
        $this->assertStringContainsString('<span id="domainmod-redirect-check-help" class="text-body-secondary small">', $edit);
        // Its answer takes focus only while focus is still on Check Now (or lost when the button was disabled), never
        // from a field the user moved to during the check
        $script = (string) file_get_contents(DIR_ROOT . '/js/redirect-section.js');
        $this->assertLessThan(strpos($script, 'focus.focus();'), strpos($script, "if (active && active !== document.body && !(check && check.contains(active))"));
        $this->assertLessThan(strpos($script, 'focus.focus();'), strpos($script, '&& !event.detail.target.contains(active)) return;'));
        // A Redirects To marked with a mistake (such as a Save refused because someone else turned the redirect off) stays
        // shown when the page is drawn, whatever the switch says, so its message can be read
        $this->assertStringContainsString("fields.hidden = !toggle.checked && !(keep_marked && fields.querySelector('.is-invalid'));", $script);
        $this->assertStringContainsString('syncFields(section, true);', $script);
        // A long saved or found address wraps inside the card
        $this->assertMatchesRegularExpression('/#domainmod-redirect-result \{\s*overflow-wrap: anywhere;\s*\}/',
            (string) file_get_contents(DIR_ROOT . '/css/base.css'));
        $this->assertStringContainsString('DomainMOD\\RedirectCheck::deleteRows($pdo, array($did));', $edit);
        $this->assertStringContainsString('DomainMOD\\RedirectCheck::deleteRows($pdo, $domain_id_list);',
            (string) file_get_contents(DIR_ROOT . '/bulk/main/index.php'));
    }

    /*
     * The restore's clean-up: a column whose contents can't be converted to its expected shape (here, a strict MODIFY
     * that fails, as it does for a character the new character set can't hold) is logged and left, and the rest of the
     * clean-up still runs (the empty table, and the task). In its own process, since logging reads the DEBUG_MODE constant.
     */
    #[RunInSeparateProcess]
    public function testARestoreRepairThatCantConvertAColumnLeavesIt()
    {
        // The repair's warning is logged, which reads the debug setting
        define('DEBUG_MODE', 0);
        $pdo = new \DomainMOD\Tests\Support\RecordingPdo(array(
            "COLUMN_NAME = 'db_version'" => array(array(array('n' => 1))),
            'SELECT db_version' => array(array(array('db_version' => '5.01.0'))),
            'INFORMATION_SCHEMA.TABLES' => array(array(array('t' => 'domains'), array('t' => 'settings'), array('t' => 'user_settings'),
                array('t' => 'scheduler'))),
            'SELECT @@SESSION.sql_mode' => array(array(array('m' => ''))),
            'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT' => function ($sql, $params) {
                $column = (string) ($params['column_name'] ?? $params[':column_name'] ?? '');
                if ($column === 'redirect_url') return array(array('t' => 'varchar(1024)', 'n' => 'NO', 'd' => ''));
                // The right type, but nullable: only the last MODIFY runs, and it fails
                if ($column === 'health_checks') return array(array('t' => 'varchar(100)', 'n' => 'YES', 'd' => DomainHealth::DEFAULT_SETTING));
                foreach (DomainHealth::COLUMN_SHAPES as $columns) {
                    if (isset($columns[$column])) return array(array('t' => $columns[$column][0], 'n' => 'NO', 'd' => $columns[$column][2]));
                }
                return array();
            },
            'SELECT COUNT(*) FROM `domains`' => array(array(array('n' => 0))),
            'MODIFY `redirect_url`' => self::dataError(),
            'MODIFY `health_checks`' => self::dataError(),
            "slug = 'redirect-check'" => array(array(array('n' => 1)))));
        \DomainMOD\RestoreRecovery::healthCleanup($pdo);
        $sql = implode("\n", array_column($pdo->log, 'sql'));
        $this->assertSame(1, substr_count($sql, 'MODIFY `redirect_url`'));
        $this->assertStringNotContainsString('UPDATE `domains` SET `redirect_url`', $sql);
        $this->assertSame(1, substr_count($sql, 'MODIFY `health_checks`'));
        $this->assertStringContainsString('UPDATE `settings` SET `health_checks`', $sql);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `domain_redirect_check`', $sql);
        // The check table is always created again, never kept and emptied
        $this->assertStringContainsString('DROP TABLE IF EXISTS `domain_redirect_check`', $sql);
        $this->assertStringNotContainsString('TRUNCATE', $sql);
        // The session's sql_mode is put back
        $this->assertStringContainsString('SET SESSION sql_mode = :mode', $sql);
    }

    // A strict MODIFY refused for a value it can't convert (MySQL's 1366, Incorrect string value)
    private static function dataError()
    {
        $error = new \PDOException('Incorrect string value');
        $error->errorInfo = array('22007', 1366, 'Incorrect string value');
        return $error;
    }

    // Any other failure, such as a lock wait timeout, stops the clean-up so a later recovery tries again
    #[RunInSeparateProcess]
    public function testARestoreRepairStoppedByTheServerIsTriedAgain()
    {
        define('DEBUG_MODE', 0);
        $timeout = new \PDOException('Lock wait timeout exceeded');
        $timeout->errorInfo = array('HY000', 1205, 'Lock wait timeout exceeded');
        $pdo = new \DomainMOD\Tests\Support\RecordingPdo(array(
            "COLUMN_NAME = 'db_version'" => array(array(array('n' => 1))),
            'SELECT db_version' => array(array(array('db_version' => '5.01.0'))),
            'INFORMATION_SCHEMA.TABLES' => array(array(array('t' => 'settings'))),
            'SELECT @@SESSION.sql_mode' => array(array(array('m' => ''))),
            'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT' => array(array(array('t' => 'varchar(100)', 'n' => 'YES', 'd' => DomainHealth::DEFAULT_SETTING))),
            'MODIFY `health_checks`' => $timeout));
        try {
            \DomainMOD\RestoreRecovery::healthCleanup($pdo);
            $this->fail('The lock wait timeout should stop the clean-up');
        } catch (\PDOException $e) {
            $this->assertSame($timeout, $e);
        }
        // The session's sql_mode is still put back
        $this->assertStringContainsString('SET SESSION sql_mode = :mode', implode("\n", array_column($pdo->log, 'sql')));
    }

    // Every write that sets a domain's status raises the redirect revision when it crosses Expired or Sold
    public function testEveryStatusWriteRaisesTheRedirectRevision()
    {
        $bulk = (string) file_get_contents(DIR_ROOT . '/bulk/main/index.php');
        preg_match_all("/SET active = '(\\d+)',/", $bulk, $sets);
        foreach (array_unique($sets[1]) as $status) {
            $this->assertStringContainsString("DomainMOD\\RedirectCheck::bumpForStatus(\$pdo, \$domain_array, '" . $status . "');", $bulk, $status);
        }
        $this->assertStringContainsString("DomainMOD\\RedirectCheck::bumpForStatus(\$pdo, array((int) \$row->id), '1', 'id');", $bulk);
        // Mark as Expired's write is shared with Renew or Drop's, and raises it by id
        $this->assertStringContainsString('DomainMOD\\Domain::writeExpired($pdo, $bulk_lock_ids($domain_array)', $bulk);
        $shared = (string) file_get_contents(DIR_ROOT . '/classes/DomainMOD/Domain.php');
        $this->assertStringContainsString("RedirectCheck::bumpForStatus(\$pdo, \$domain_ids, '0', 'id');", $shared);
        $edit = (string) file_get_contents(DIR_ROOT . '/domains/edit.php');
        $this->assertStringContainsString('DomainMOD\\RedirectCheck::statusCrossesLive($redirect_saved->active, $new_active)', $edit);
        // No other page sets a domain's status
        $found = array();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(DIR_ROOT, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen(DIR_ROOT) + 1));
            if ($file->getExtension() !== 'php' || preg_match('#^(vendor|tests|\.data|install|_includes/updates)/#', $path)) continue;
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match('/UPDATE\s+domains\b[^;]*?\bSET\b[^;]*?(?<![a-z_])active\s*=/is', $source)) $found[] = $path;
        }
        sort($found);
        $this->assertSame(array('bulk/main/index.php', 'classes/DomainMOD/Domain.php', 'domains/edit.php'), $found);
    }

} //@formatter:on
