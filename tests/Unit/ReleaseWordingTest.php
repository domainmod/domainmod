<?php
/**
 * /tests/Unit/ReleaseWordingTest.php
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
 * Wording 5.0.0's tests found wrong or out of step with its neighbours, read from the source: GoDaddy's API notes no
 * longer give the 1,000 domain limit its paging removed (for new installs and upgrades alike), the MFA key is said to
 * encrypt saved credentials too, and smaller fixes on Subdomains, Reporting, the MFA Key page, the CSV importer, Backup &
 * Restore, Single Sign-On, and the SSL Certificates Bulk Updater.
 */
class ReleaseWordingTest extends TestCase
{
    const OLD_LIMIT = ' When retrieving your list of domains from GoDaddy, the current limit is 1,000 domains. If you have more than this you should export the full list of domains from GoDaddy and paste it into the <strong>Domains to add</strong> field when adding domains via the Domain Queue.';

    private function source($path)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    // The note a 4.25.0 to 4.27.0 install has, from the 4.25.0 block
    private function upgradedNote()
    {
        $updates = $this->source('_includes/updates/4.24.02-current.inc.php');
        $start = strpos($updates, "\$stmt->bindValue('notes', 'API Key: a Personal Access Token");
        $this->assertNotFalse($start);
        $start += strlen("\$stmt->bindValue('notes', '");
        return substr($updates, $start, strpos($updates, "', PDO::PARAM_STR);", $start) - $start);
    }

    public function testGoDaddysNotesNoLongerGiveTheOldLimit()
    {
        $install = $this->source('install/go.php');
        $this->assertSame(1, preg_match("/\('GoDaddy', (?:'[^']*', ){13}'([^']+)'/", $install, $match));
        $this->assertStringNotContainsString('1,000', $match[1]);

        // The 5.0.0 block takes out exactly the sentence 4.25.0 added, leaving the note a new install gets
        $old = $this->upgradedNote();
        $this->assertStringContainsString(self::OLD_LIMIT, $old);
        $this->assertSame($match[1], str_replace(self::OLD_LIMIT, '', $old));
        $updates = $this->source('_includes/updates/4.24.02-current.inc.php');
        $block = substr($updates, strpos($updates, "if (\$current_db_version === '4.27.0') {"));
        $this->assertStringContainsString("\$godaddy_old_limit = '" . self::OLD_LIMIT . "';", $block);
        $this->assertStringContainsString('SET notes = REPLACE(notes, :old_limit, \'\'),', $block);
        $this->assertLessThan(strpos($block, '$upgrade->database($new_version);'), strpos($block, '$godaddy_old_limit'));
        // And it runs
        $section = substr($block, strpos($block, '// ===== BEGIN: GoDaddy paging, notes'));
        $section = substr($section, 0, strpos($section, '// ===== END: GoDaddy paging, notes'));
        $this->assertStringContainsString("\$stmt->bindValue('update_time', \$time->stamp(), PDO::PARAM_STR);\n        \$stmt->execute();", $section);
    }

    public function testTheMfaKeyIsSaidToEncryptSavedCredentialsToo()
    {
        $key = $this->source('classes/DomainMOD/SecretKey.php');
        $this->assertStringNotContainsString("encrypt each user's MFA secret.\"", $key);
        $this->assertSame(3, substr_count($key, "so DomainMOD can encrypt each user's MFA secret and every saved credential.\")"));
        $settings = $this->source('admin/settings/index.php');
        $this->assertStringContainsString("_('" . 'The MFA key encrypts MFA secrets and saved credentials. Until a value is encrypted, a database backup includes it as it is. While a key is in use, Encrypt Saved Credentials on Administration -> Cleanup (or the daily System Cleanup) encrypts both kinds of value saved without it, and each MFA secret is also encrypted the next time its user enters a correct code from their authenticator app.' . "')", $settings);
    }

    public function testSmallerWordingFixes()
    {
        $this->assertStringContainsString("some stored values still need it, can't be read, or are damaged.", $this->source('admin/mfa-key/index.php'));
        // Like the other add and save messages, with no full stop
        $this->assertStringContainsString("_('Subdomain saved')", $this->source('subdomains/edit.php'));
        $this->assertStringContainsString("_('Subdomain %s added')", $this->source('subdomains/add.php'));
        // Reporting's at-risk cards all read "3 at risk", like the ones with a "within 3 days" count
        $this->assertStringContainsString("\$text = sprintf(ngettext('%s at risk', '%s at risk', \$count), number_format(\$count));\n    return array('text' => \$text,", $this->source('reporting/index.php'));
        $this->assertStringContainsString("'Unable to import CSV file'", $this->source('domains/csv-importer/index.php'));
    }

    // [K]'s second round: shorter, clearer Backup & Restore text, the Google Workspace rule for new users said as its own
    // sentence, and the delete message and the SSL renew action worded like their neighbours
    public function testFixRoundTwoWording()
    {
        // Like the other add, save, and delete messages, with no full stop
        $this->assertStringContainsString("_('Subdomain %s deleted')", $this->source('subdomains/edit.php'));
        $backup = $this->source('admin/backup/index.php');
        $this->assertStringContainsString("_('This is helpful if you want to back up your data regularly, move %s to a new server, or change your installation method.')", $backup);
        // The Change History's tables, out of the whole database
        $this->assertStringContainsString("_('Change History: %1\$s MB of the %2\$s MB database')", $backup);
        $this->assertStringContainsString("_(\"After restoring a database, you're signed out, and can then sign in with the accounts in the restored data.\")", $backup);
        $checklist = $this->source('classes/DomainMOD/BackupChecklist.php');
        $this->assertStringContainsString("_(\"Backups hold the saved credentials as they're stored, encrypted if a key was set, but never the key itself. Saved credentials are registrar and SSL provider account passwords, registrar API keys, API secrets, and account IDs, the Data Warehouse servers' API tokens and remote access keys, the SMTP password, and the single sign-on client secret. Each backup lists the key IDs its values need, so keep each key, labelled with its ID, for as long as you keep the backups that need it, but not in the same place.\")", $checklist);
        $this->assertStringContainsString('_("Since no MFA key is set, they also hold saved credentials, such as registrar API keys, and MFA secrets, unencrypted.")', $checklist);
        // Google Workspace never sends groups, so a verified address in an allowed domain takes their place
        $this->assertStringContainsString("_('Needs Roles From Groups, so only people in one of the three groups are created. For Google Workspace, with Roles From Groups off, they need a verified address in an allowed domain instead. New users are read-only unless their group says otherwise.')", $this->source('admin/sso/index.php'));
        // The renew action names Mark as Active as the action itself does, in the menu and in the Change History
        $renew = "_('Renew SSL Certificates (Update Expiry Date, Mark as Active, Add Note)')";
        $this->assertStringContainsString($renew, $this->source('classes/DomainMOD/SslBulk.php'));
        $this->assertStringContainsString($renew, $this->source('classes/DomainMOD/ChangeHistoryListColumns.php'));
        // The domains renew action names it the same way, in both menus and in the Change History
        $renew_domains = "_('Renew Domains (Update Expiry Date, Mark as Active, Add Note)')";
        foreach (array('bulk/index.php', 'bulk/main/index.php', 'classes/DomainMOD/ChangeHistoryListColumns.php') as $file) {
            $this->assertStringContainsString($renew_domains, $this->source($file));
            $this->assertStringNotContainsString('Mark Active,', $this->source($file));
        }
    }

    // With no filter set, an empty Subdomains list says they're all inactive, like the Domains, SSL Certificates, and
    // Hosting Services lists, and a filtered one says no subdomains match, worded like theirs
    public function testSubdomainsSaysWhenEveryOneIsInactive()
    {
        $page = $this->source('subdomains/index.php');
        $this->assertStringContainsString("echo \$layout->emptyState('bi-archive', _('No live subdomains'), _('Your subdomains are all inactive.'), '', '', '/subdomains/?is_active=ALL', _('Show all subdomains'));", $page);
        // Filters are judged the way the filter panel's address leaves them out (the default Live status isn't one)
        $this->assertStringContainsString("if (\$state[\$key] !== '' && \$state[\$key] !== 0 && !(\$key === 'is_active' && \$state[\$key] === 'LIVE')) \$subdomain_filters_active = true;", $page);
        $this->assertStringContainsString("if (\$value === '' || \$value === 0 || (\$key === 'is_active' && \$value === 'LIVE')) continue;", $page);
        $this->assertStringContainsString("_('No subdomains match your filters')", $page);
    }
}
