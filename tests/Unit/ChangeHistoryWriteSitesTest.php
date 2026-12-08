<?php
/**
 * /tests/Unit/ChangeHistoryWriteSitesTest.php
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
 * A safety net for the Change History: every PHP file that writes the item tables (domains, ssl_certs, hosting_services,
 * their custom field data, and watch_domains), and from 5.0.0 the audit trail's tables (the assets, segments, custom
 * field definitions, settings, users, user settings, the Task Scheduler, and subdomains), or writes a table named by a
 * variable, must be a site that records its changes or an exempt one, so a new write can't skip the history. Files that
 * mix recorded writes with bookkeeping or past database updates' steps are checked by method (METHODS), and a shared
 * setter by its callers. Code review still checks the write sites by hand.
 */
class ChangeHistoryWriteSitesTest extends TestCase
{
    // The files that record their changes in the Change History
    // Files whose actions finish on more than one path, by how many finish() calls each has (both Refreshes finish a
    // quiet read early, as well as a full save, and a domain's Live DNS write finishes a stored check and a dropped one)
    const FINISHES = array('classes/DomainMOD/DomainRefresh.php' => 4, 'classes/DomainMOD/SslRefresh.php' => 2);

    const CAPTURED = array(
        'classes/DomainMOD/Csv.php', 'admin/domain-fields/add.php', 'admin/domain-fields/edit.php', 'admin/ssl-fields/add.php', 'admin/ssl-fields/edit.php',
        'assets/add/registrar-fee.php', 'assets/add/ssl-provider-fee.php', 'assets/edit/registrar-account.php',
        'assets/edit/registrar-fee.php', 'assets/edit/registrar.php', 'assets/edit/ssl-provider-account.php',
        'assets/edit/ssl-provider-fee.php', 'assets/edit/ssl-provider.php', 'assets/edit/ssl-type.php',
        // The Domains for Sale page's text and language (5.01.0), captured and compared as settings
        'domains/for-sale.php',
        // Profit and Loss (5.01.0): the entry page's closing date, and DomainLedger's status_revision raise and imported
        // closing dates, each inside its caller's recorded action (status_revision itself isn't a recorded field)
        'domains/ledger.php', 'classes/DomainMOD/DomainLedger.php',
        // Renew or Drop (5.01.0): a domain's renewal decision, and its Mark as Expired through Domain::writeExpired(), each
        // captured and compared inside the page's own recorded action
        'domains/renew-or-drop.php',
        'assets/zero-out-domain-fees.php', 'assets/zero-out-ssl-fees.php', 'bulk/cf/step-two/index.php',
        'bulk/main/index.php', 'classes/DomainMOD/CustomFieldSchema.php', 'classes/DomainMOD/Domain.php',
        'classes/DomainMOD/DomainQueue.php', 'classes/DomainMOD/DomainRefresh.php', 'classes/DomainMOD/Maintenance.php',
        'classes/DomainMOD/SslBulk.php', 'classes/DomainMOD/SslQueue.php', 'classes/DomainMOD/SslRefresh.php',
        'domains/add.php', 'domains/edit.php',
        'maintenance/update-domain-fees.php', 'maintenance/update-ssl-fees.php', 'queue/edit/index.php', 'ssl/add.php',
        'ssl/edit.php', 'classes/DomainMOD/WatchList.php', 'classes/DomainMOD/WatchCheck.php',
        // Hosting (DomainMOD\Hosting): the service pages and Mark Renewed (HostingRenewal), the asset pages that
        // reprice, move, or delete what services use, the fee maintenance, and the custom field delete
        'hosting/add.php', 'hosting/edit.php', 'classes/DomainMOD/HostingRenewal.php',
        'assets/edit/hosting-provider-account.php', 'assets/add/hosting-fee.php', 'assets/edit/hosting-fee.php',
        'assets/zero-out-hosting-fees.php', 'assets/edit/hosting-type.php', 'assets/edit/host.php',
        'admin/hosting-fields/add.php', 'admin/hosting-fields/edit.php',
        // A hosting service delete's unlink of its domains (each domain's Hosting Services change is recorded)
        'classes/DomainMOD/HostingServiceDelete.php',
        // Subdomains (5.0.0): a move takes its certificates' domain with it, and a delete keeps them with no subdomain
        'classes/DomainMOD/Subdomains.php',
        // The shared fee rules (5.0.0, OPTIONAL-FEES-PLAN.local.md): its callers capture and compare the costs, and its
        // fee_id resets are recorded through recordCleared() (see FeeAssignCallersTest)
        'classes/DomainMOD/FeeAssign.php',
        // The audit trail (5.0.0, AUDIT-TRAIL-PLAN.local.md): the asset pages, the zero-out pages, and the registrar's API
        // switch (Api::clearSecretAccountIds(), captured by its page)
        'assets/add/account-owner.php', 'assets/add/category.php', 'assets/add/dns.php', 'assets/add/host.php',
        'assets/add/hosting-provider-account.php', 'assets/add/hosting-type.php', 'assets/add/ip-address.php',
        'assets/add/registrar-account.php', 'assets/add/registrar.php', 'assets/add/ssl-provider-account.php',
        'assets/add/ssl-provider.php', 'assets/add/ssl-type.php', 'assets/edit/account-owner.php', 'assets/edit/category.php',
        'assets/edit/dns.php', 'assets/edit/ip-address.php',
        // The assets the queues, the CSV Importer, and Refresh add (in the caller's action, or one of their own)
        'classes/DomainMOD/Assets.php', 'classes/DomainMOD/RdapAssets.php', 'classes/DomainMOD/SslAssets.php',
        // Segments, custom field definitions (their edit pages and CustomFieldSchema, above), and the settings and users
        'segments/add.php', 'segments/edit.php', 'admin/settings/index.php', 'admin/defaults/index.php', 'debug/on/index.php',
        'debug/off/index.php', 'admin/users/add.php', 'admin/users/edit.php', 'admin/users/reset-password.php',
        'admin/scheduler/update.php', 'settings/profile/index.php', 'settings/defaults/index.php',
        'settings/display/index.php', 'settings/security/index.php', 'reset.php',
        // Single sign-on (5.0.0, SSO-PLAN.local.md): the Single Sign-On page's Save (the provider's row, and the group
        // role reset on users)
        'admin/sso/index.php');

    // The comment on a domain insert's pre-update form (see HostingNamesTest)
    const LEGACY_MARKER = '// Legacy: domains.hosting_id before 4.27.0';

    // The files that write these tables without recording them, and why
    const EXEMPT = array(
        'install/go.php' => 'the installation, before there is anything to record',
        'classes/DomainMOD/ChangeHistoryOperation.php' => 'the recorder itself (its own temporary tables)',
        'classes/DomainMOD/RestoreRecovery.php' => "the restore's clean-up of the history tables",
        'classes/DomainMOD/RestoreImport.php' => 'the restore, which replaces every table',
        'classes/DomainMOD/DwBuild.php' => 'the Data Warehouse tables',
        'classes/DomainMOD/DwClean.php' => 'the Data Warehouse tables',
        'classes/DomainMOD/HostingLinkImport.php' => "the 4.27.0 database update's import of the old hosting links, before the history starts",
        'classes/DomainMOD/Segment.php' => 'the segment tables',
        // From 5.01.0, the notifications' own tables, and settings' notify_* bookkeeping columns (in NEVER)
        'classes/DomainMOD/Notify.php' => "the notification tables and the settings' notify_* bookkeeping (in NEVER)",
        // From 5.01.0, For Sale publishing's own runtime table, and its task's scheduler row added back by a restore's cleanup
        'classes/DomainMOD/ForSalePublish.php' => "for_sale_publish, and the Publish the For Sale Page task's row after a restore",
        // From 5.0.0, the audit trail's bookkeeping in files with no recorded writes (their UPDATE statements are checked
        // against NEVER in testBookkeepingWritesOnlyNeverColumns())
        'index.php' => "the password rehash at sign-in (users.password, in NEVER)",
        '_includes/update.inc.php' => "the upgrade's upgrade_available flag (in NEVER)",
        'classes/DomainMOD/DomainHostingLinks.php' => "the 5.0.0 database update's drop of domains.service_id (an ALTER, not a change to any item); its link writes are recorded by the pages that call it",
        // The credential encryption (CREDENTIAL-ENCRYPTION-PLAN.local.md): storage-only rewrites of the same values,
        // which aren't changes, and the key state (settings.current_key_fingerprint and key_history, in NEVER)
        'classes/DomainMOD/KeyState.php' => "the key state (in NEVER) and the database update's column changes",
        'classes/DomainMOD/CredentialCleanup.php' => 'storage-only rewrites of encrypted values, which hold the same values',
        // Single sign-on's sign-in bookkeeping (users.ever_signed_in and password_proven, in NEVER), checked against NEVER in
        // testBookkeepingWritesOnlyNeverColumns()
        'checks.php' => "the first password session with nothing left to do proving the password (users.password_proven, in NEVER)",
        'two-factor.php' => "the code step's sign-in bookkeeping (users.ever_signed_in and password_proven, in NEVER)");

    // Any file under these folders is exempt: the database updates run before the history exists, or build it
    // (modules/ holds local add-ons a checkout may have, which git doesn't track and DomainMOD doesn't ship)
    const EXEMPT_FOLDERS = array('_includes/updates/', 'vendor/', 'tests/', '.data/', 'theme/', 'modules/');

    // SQL keywords in capitals or in lower case, as MariaDB takes either (mixed case is left out, so English text such
    // as "Update domains" doesn't match)
    const VERBS = '(INSERT INTO|UPDATE|DELETE FROM|REPLACE INTO|ALTER TABLE|insert into|update|delete from|replace into|alter table)';

    // The tables the audit trail records from 5.0.0, as written in SQL
    const AUDITED = 'registrars|registrar_accounts|ssl_providers|ssl_accounts|hosting|hosting_provider_accounts|owners|categories'
        . '|dns|ip_addresses|fees|ssl_fees|hosting_fees|ssl_cert_types|hosting_types|domain_fields|ssl_cert_fields'
        . '|hosting_service_fields|segments|settings|users|user_settings|scheduler|subdomains|sso_providers';

    // Writes to the item tables or the audited ones (including a joined delete such as "DELETE s FROM subdomains AS s"),
    // and writes to a table named by a variable
    const WRITES = '/' . self::VERBS . '\s+`?(domains|ssl_certs|hosting_services|domain_field_data|ssl_cert_field_data|hosting_service_field_data|watch_domains|' . self::AUDITED . ')\b'
        . '|(DELETE|delete)\s+\w+\s+(FROM|from)\s+`?(domains|ssl_certs|hosting_services|watch_domains|' . self::AUDITED . ')\b'
        . '|(DELETE FROM|delete from)\s+`?(fees|ssl_fees|hosting_fees)\b|' . self::VERBS . '\s+`?"\s*\.\s*\$/';

    /*
     * The files checked by method: each method that writes an item or audited table is 'recorded' (it starts an action,
     * receives one, or records through TwoFactor::recordEvent()), 'bookkeeping' (its UPDATE statements name only NEVER
     * columns), 'update' (a past database update's step, called only from _includes/updates/), or a list of the files
     * allowed to call it, whose own writes record it (a shared setter, checked by caller). A method left out fails.
     */
    const METHODS = array(
        'classes/DomainMOD/Maintenance.php' => array(
            'lowercaseDomains' => array('classes/DomainMOD/Maintenance.php'),
            'lowercaseTlds' => 'recorded',
            'updateTlds' => array('classes/DomainMOD/Maintenance.php', 'bulk/main/index.php'),
            'updateDomainFees' => 'bookkeeping', 'updateDomainFee' => 'bookkeeping', 'updateSslFees' => 'bookkeeping',
            'updateHostingFees' => 'recorded', 'zeroInvalidIpIds' => 'recorded',
            'normalizeIdnData' => 'update', 'changeIdnCollations' => 'update', 'finishIdnUpgrade' => 'update', 'normalizeIdnTable' => 'update',
            'normalizeIdnFees' => 'update', 'normalizeIdnSegments' => 'update'),
        'classes/DomainMOD/Scheduler.php' => array('isRunning' => 'bookkeeping', 'isFinished' => 'bookkeeping',
            'updateTime' => 'bookkeeping', 'recordCronRun' => 'bookkeeping', 'changeAll' => 'recorded',
            'startAttempt' => 'bookkeeping', 'recoverInterrupted' => 'bookkeeping', 'finishTask' => 'bookkeeping'),
        // The Task Scheduler's runner: a result write that failed is left for recovery, with its attempt marked as one
        // that wasn't cut off (task bookkeeping, in NEVER)
        'classes/DomainMOD/TaskRunner.php' => array('record' => 'bookkeeping'),
        // The expiry email's day record (user_settings.expiration_email_day, in NEVER)
        'classes/DomainMOD/Email.php' => array('recordDay' => 'bookkeeping'),
        'classes/DomainMOD/System.php' => array('checkLatestVersion' => 'bookkeeping'),
        // Display Settings records both inside its action, and the header's toggles are left out (Greg's choice 2)
        'classes/DomainMOD/User.php' => array(
            'setDarkMode' => array('settings/display/index.php', 'settings/toggles/dark-mode/index.php'),
            'setGettingStartedDisplay' => array('settings/display/index.php', 'settings/toggles/getting-started/index.php')),
        'classes/DomainMOD/TwoFactor.php' => array('recordFailureIn' => 'bookkeeping', 'useCode' => 'bookkeeping',
            'saveSecret' => 'recorded', 'regenerateCodesIn' => 'recorded', 'setRequired' => 'recorded',
            'confirmCodes' => 'bookkeeping', 'newStampsForEveryone' => 'bookkeeping',
            // An administrator's Unlock, which records its sign_in_unlocked event
            'adminUnlock' => 'recorded',
            // An administrator's MFA reset (adminReset(), which records its event) and the Security page's turn-off
            'clearIn' => array('classes/DomainMOD/TwoFactor.php', 'settings/security/index.php')),
        'classes/DomainMOD/Login.php' => array('setLastLogin' => 'bookkeeping'),
        'classes/DomainMOD/Upgrade.php' => array('database' => 'recorded'),
        // The Dashboard suggestions' one-time flags, in NEVER (written through a column constant, so named here)
        'classes/DomainMOD/RefreshSuggestion.php' => array('flagOnUpgrade' => 'update', 'clear' => 'bookkeeping'),
        // The registrar's API switch, captured and compared by its page in the registrar's action
        'classes/DomainMOD/Api.php' => array('clearSecretAccountIds' => array('assets/edit/registrar.php'),
            'resealAccountIdsAsSecret' => array('assets/edit/registrar.php')),
        // Single sign-on (5.0.0): the stored discovery document and keys (in NEVER), the columns the update and a
        // restore's recovery add (identity_key, in NEVER), and the provider's seeded row (the update, the installer,
        // and recovery)
        'classes/DomainMOD/Sso.php' => array('refresh' => 'bookkeeping', 'addColumns' => 'bookkeeping',
            'seedProvider' => array('classes/DomainMOD/RestoreRecovery.php', 'install/go.php', '_includes/updates/4.24.02-current.inc.php')),
        // The sign-in's writes: a user created or linked and roles set from groups are recorded (source sso, or account
        // for a confirmed link), and the link write's flags (sso_ever_linked and ever_signed_in) are bookkeeping
        // A domain's redirect_revision (5.01.0), raised by Edit Domain's Save and the Bulk Updater's status actions (through
        // bumpForStatus()), inside their recorded actions (the revision itself isn't a recorded field)
        'classes/DomainMOD/RedirectCheck.php' => array('bumpRevision' => array('domains/edit.php', 'classes/DomainMOD/RedirectCheck.php')),
        'classes/DomainMOD/SsoIdentity.php' => array('signIn' => 'recorded', 'confirm' => 'recorded', 'createUser' => 'recorded',
            'applyRole' => 'recorded', 'writeLink' => 'bookkeeping'));

    // Each audited table's Change History type, for the NEVER check of bookkeeping writes
    const TABLE_TYPES = array('settings' => 'setting', 'users' => 'user', 'user_settings' => 'user_set', 'scheduler' => 'task', 'sso_providers' => 'sso',
        'fees' => 'dom_fee', 'ssl_fees' => 'ssl_fee', 'hosting_fees' => 'host_fee', 'registrar_accounts' => 'reg_acct');

    private function files()
    {
        $root = dirname(__DIR__, 2);
        $files = array();
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') continue;
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            foreach (self::EXEMPT_FOLDERS as $folder) {
                if (strpos($path, $folder) === 0) continue 2;
            }
            $files[] = $path;
        }
        sort($files);
        return $files;
    }

    public function testEveryWriteSiteIsCapturedOrExempt()
    {
        $unlisted = array();
        foreach ($this->files() as $path) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
            if (!preg_match(self::WRITES, $source)) continue;
            if (in_array($path, self::CAPTURED, true) || isset(self::EXEMPT[$path]) || isset(self::METHODS[$path])) continue;
            $unlisted[] = $path;
        }
        $this->assertSame(array(), $unlisted, 'Writes to the item tables that the Change History doesn\'t know about');
    }

    // The scanner finds the joined delete form and the audited tables, and leaves an English sentence alone
    public function testTheScannerFindsEveryWriteForm()
    {
        foreach (array('DELETE s FROM subdomains AS s', 'UPDATE settings SET x = 1', 'INSERT INTO owners', 'delete from scheduler',
                     'UPDATE `user_settings`', 'INSERT INTO hosting (`name`)') as $sql) {
            $this->assertSame(1, preg_match(self::WRITES, $sql), $sql);
        }
        foreach (array('UPDATE hosting_types_x', 'Update settings', 'SELECT * FROM settings') as $sql) {
            $this->assertSame(0, preg_match(self::WRITES, $sql), $sql);
        }
    }

    // The bodies of a file's functions, by name (each with its parameters, so an action it receives counts), read with
    // PHP's tokenizer
    private static function methods($path)
    {
        $tokens = token_get_all(file_get_contents(dirname(__DIR__, 2) . '/' . $path));
        $methods = array();
        $name = null;
        $pending = null;
        $depth = 0;
        $body = '';
        $signature = '';
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_FUNCTION && $name === null) {
                $pending = null;
                $signature = '';
                for ($j = $i + 1; $j < count($tokens); $j++) {
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                        $pending = $tokens[$j][1];
                        break;
                    }
                    if ($tokens[$j] === '(') break;
                }
                continue;
            }
            $text = is_array($token) ? $token[1] : $token;
            if ($name !== null) $body .= $text;
            if ($name === null && $pending !== null && $token !== '{') $signature .= $text;
            if ($token === '{' || (is_array($token) && in_array($token[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) {
                if ($name === null && $pending !== null) {
                    $name = $pending;
                    $pending = null;
                    $depth = 0;
                    $body = $signature . '{';
                    $signature = '';
                }
                $depth++;
            } elseif ($token === '}') {
                $depth--;
                if ($name !== null && $depth === 0) {
                    $methods[$name] = $body;
                    $name = null;
                }
            }
        }
        return $methods;
    }

    // Every method that writes an item or audited table in the files checked by method is placed, and each rule holds
    public function testEveryWritingMethodIsPlaced()
    {
        $root = dirname(__DIR__, 2);
        foreach (self::METHODS as $path => $rules) {
            $methods = self::methods($path);
            foreach ($methods as $method => $body) {
                if (!preg_match(self::WRITES, $body)) continue;
                $this->assertArrayHasKey($method, $rules, $path . '::' . $method . ' writes a recorded table but is not placed');
            }
            foreach ($rules as $method => $rule) {
                $this->assertArrayHasKey($method, $methods, $path . '::' . $method);
                $body = $methods[$method];
                if ($rule === 'recorded') {
                    $this->assertMatchesRegularExpression('/->start\(|ChangeHistoryOperation \$|->recordEvent\(/', $body, $path . '::' . $method);
                } elseif ($rule === 'bookkeeping') {
                    $this->assertNeverColumns($path . '::' . $method, $body);
                } elseif ($rule === 'update') {
                    // Called only from the database updates, or within its own file by another update step
                    foreach ($this->callers($method) as $caller) {
                        if ($caller === $path) {
                            foreach ($methods as $calling => $calling_body) {
                                if ($calling === $method || !preg_match('/(->|::)' . preg_quote($method, '/') . '\(/', $calling_body)) continue;
                                $this->assertSame('update', $rules[$calling] ?? '', $path . '::' . $method . ' called from ' . $calling);
                            }
                            continue;
                        }
                        $this->assertStringStartsWith('_includes/updates/', $caller, $path . '::' . $method . ' called from ' . $caller);
                    }
                } else {
                    // A shared setter: each file that calls it is listed (so a new caller fails until it's placed)
                    $callers = array_values(array_unique($this->callers($method)));
                    sort($callers);
                    $allowed = $rule;
                    sort($allowed);
                    $this->assertSame(array(), array_values(array_diff($callers, $allowed)), $path . '::' . $method);
                }
            }
        }
    }

    // The files that call a method by name (->name( or ::name(), outside the tests
    private function callers($method)
    {
        $found = array();
        $root = dirname(__DIR__, 2);
        foreach ($this->files() as $path) {
            if (preg_match('/(->|::)' . preg_quote($method, '/') . '\(/', file_get_contents($root . '/' . $path))) $found[] = $path;
        }
        foreach (glob($root . '/_includes/updates/*.php') as $file) {
            if (preg_match('/(->|::)' . preg_quote($method, '/') . '\(/', file_get_contents($file))) $found[] = '_includes/updates/' . basename($file);
        }
        return $found;
    }

    // Every UPDATE of an audited table in $code names only that table's NEVER columns, and nothing is inserted or deleted
    private function assertNeverColumns($label, $code)
    {
        $this->assertDoesNotMatchRegularExpression('/(INSERT INTO|DELETE FROM)\s+`?(' . self::AUDITED . ')\b/i', $code, $label);
        // (with or without an alias, such as UPDATE scheduler AS s SET)
        preg_match_all('/UPDATE\s+`?(' . self::AUDITED . ')`?(?:\s+(?:AS\s+)?(?!SET\b)[a-z_]\w*)?\s+SET\s+(.*?)(\bWHERE\b|"\)|";)/is', $code, $updates, PREG_SET_ORDER);
        foreach ($updates as $update) {
            $type = self::TABLE_TYPES[strtolower($update[1])] ?? null;
            $this->assertNotNull($type, $label . ': no type for ' . $update[1]);
            preg_match_all('/`?([a-z_0-9]+)`?\s*=/i', $update[2], $columns);
            // A column set through a constant (such as RefreshSuggestion::COLUMN) is one of the Dashboard suggestions' flags
            if (strpos($update[2], 'static::COLUMN') !== false) $columns[1][] = 'refresh_suggestion';
            $this->assertNotEmpty($columns[1], $label);
            foreach ($columns[1] as $column) {
                $this->assertContains(strtolower($column), \DomainMOD\ChangeHistory::NEVER[$type], $label . ' writes ' . $update[1] . '.' . $column);
            }
        }
    }

    // index.php and the update page's bookkeeping writes name only NEVER columns too
    public function testBookkeepingWritesOnlyNeverColumns()
    {
        foreach (array('index.php', '_includes/update.inc.php', 'checks.php', 'two-factor.php') as $path) {
            $this->assertNeverColumns($path, file_get_contents(dirname(__DIR__, 2) . '/' . $path));
        }
    }

    public function testEveryCapturedSiteStillRecords()
    {
        foreach (self::CAPTURED as $path) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
            $this->assertNotFalse($source, $path);
            // (a password write records through TwoFactor::changePassword(), in its own transaction)
            $this->assertMatchesRegularExpression('/ChangeHistory|history_op|CustomFieldSchema::|->changePassword\(/', $source, $path);
            // Every capture is compared, and every action is finished
            $this->assertSame(substr_count($source, '->captureCosts('), substr_count($source, '->compareCosts('), $path);
            $this->assertSame(preg_match_all('/\$history_before = /', $source), preg_match_all('/->compare\(\$history_before\b/', $source), $path);
            // Each action started has its own finish() (a branch that starts one must finish it, so a missing finish() in
            // one of the Bulk Updater's branches fails here even while the others finish theirs)
            $this->assertGreaterThanOrEqual(preg_match_all('/\$history_op = \(new (?:DomainMOD\\\\)?ChangeHistory\(/', $source),
                substr_count($source, '$history_op->finish();'), $path);
            // Every insert of an item is recorded as a create (its snapshot is written by finish()). A domain insert's
            // pre-update form (the legacy marker's hosting_id = 0, see HostingNamesTest) is the other branch of the same
            // insert, so it isn't counted again.
            $inserts = preg_match_all('/(INSERT INTO|insert into)\s+`?(domains|ssl_certs|hosting_services|watch_domains)\b/', $source)
                - preg_match_all('/' . preg_quote(self::LEGACY_MARKER, '/') . '\s+\$stmt = \$pdo->prepare\("\s*(INSERT INTO|insert into)\s+`?domains\b/', $source);
            $this->assertLessThanOrEqual(substr_count($source, '->created('), $inserts, $path);
            // and every delete of an item as a delete row with its snapshot (deleting() before the DELETE)
            $this->assertLessThanOrEqual(substr_count($source, '->deleting('), preg_match_all('/(DELETE|delete)\s+(?:\w+\s+)?(FROM|from)\s+`?(domains|ssl_certs|hosting_services|watch_domains)\b/', $source), $path);
            // The custom field delete names its action $op
            if ($path === 'classes/DomainMOD/CustomFieldSchema.php') {
                $this->assertSame(substr_count($source, '$op = (new ChangeHistory('), substr_count($source, '$op->finish();'), $path);
            }
            if (isset(self::FINISHES[$path])) $this->assertSame(self::FINISHES[$path], substr_count($source, '$history_op->finish();'), $path);
        }
    }

    // The Bulk Updater locks its listed domains in ascending id order, as every writer does: their ids are looked up
    // before any action's transaction starts, then locked through the primary key, and its capture and its delete both
    // use that lock (recording the rows in the order the domains were pasted)
    public function testTheBulkUpdaterLocksItsDomainsInIdOrder()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/bulk/main/index.php');
        $lookup = strpos($source, '$bulk_known_ids = $bulk_lookup_ids($domain_array);');
        $this->assertNotFalse($lookup);
        $this->assertLessThan(strpos($source, '$pdo->beginTransaction();'), $lookup);
        $this->assertStringContainsString('FROM domains FORCE INDEX (PRIMARY)', $source);
        // The ids are sorted before they're split into chunks, so the chunks, like the rows in each, lock in id order
        $lock = substr($source, strpos($source, '$bulk_lock_ids = function'));
        $this->assertSame(1, preg_match('~\$ids = array_values\(array_unique\(\$ids\)\);\s+sort\(\$ids\);~', $lock, $sorted, PREG_OFFSET_CAPTURE));
        $this->assertSame(1, preg_match('~foreach\s*\(\s*array_chunk\(\s*\$ids\s*,~', $lock, $chunked, PREG_OFFSET_CAPTURE));
        $this->assertLessThan($chunked[0][1], $sorted[0][1]);
        $this->assertStringContainsString('$ids = $bulk_pasted_order($bulk_lock_ids($domain_names), $domain_names);', $source);
        $this->assertStringContainsString('$domain_id_list = $bulk_lock_ids($domain_array);', $source);
        // Its rows are recorded in the order the domains were pasted, with the locks still taken in ascending id order
        $this->assertStringContainsString('$pasted_ids = $bulk_pasted_order($domain_id_list, $domain_array);', $source);
        $this->assertStringContainsString("\$history_op->deleting('domain', \$pasted_ids, true);", $source);
        $this->assertStringContainsString('$domain->unlinkSslCertificatesRecorded($pasted_ids, $history_op, $bulk_known_ssl_ids, true);', $source);
    }

    // A hosting service no longer points at a domain, so the domain deletes (the edit page's and the Bulk Updater's
    // Delete Domains) change no service, take no hosting lock, and name only SSL certificates as kept
    public function testTheDomainDeletesLeaveHostingAlone()
    {
        $root = dirname(__DIR__, 2);
        $domain_source = file_get_contents($root . '/classes/DomainMOD/Domain.php');
        $this->assertStringNotContainsString('unlinkHosting', $domain_source);
        $this->assertDoesNotMatchRegularExpression('/(UPDATE|update)\s+`?hosting_services\b/', $domain_source);
        foreach (array('domains/edit.php', 'bulk/main/index.php') as $path) {
            $source = file_get_contents($root . '/' . $path);
            $this->assertStringNotContainsString('unlinkHosting', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/hosting \w+ (was|were|are) kept without a domain/', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/(UPDATE|update)\s+`?hosting_services\b/', $source, $path);
        }
        // Neither delete takes the hosting lock. The edit page's delete is its Danger Zone branch, which comes before the
        // save (whose Hosting::lock() comes after it) and ends with its own redirect back to the page
        $edit = file_get_contents($root . '/domains/edit.php');
        $branch_start = strpos($edit, 'if ($del === 1) {');
        $this->assertNotFalse($branch_start);
        $branch_end = strpos($edit, "    header('Location: ' . \$edit_page);\n    exit;\n\n}\n", $branch_start);
        $this->assertNotFalse($branch_end);
        $delete_branch = substr($edit, $branch_start, $branch_end - $branch_start);
        $this->assertStringContainsString("\$history_op->deleting('domain', array(\$did));", $delete_branch);
        $this->assertStringNotContainsString('Hosting::lock(', $delete_branch);
        $bulk = file_get_contents($root . '/bulk/main/index.php');
        $this->assertDoesNotMatchRegularExpression('/\$action == "DD"[^\n]*Hosting::lock\(/', $bulk);
        $dd = strpos($bulk, '} elseif ($action == "DD") {');
        $this->assertNotFalse($dd);
        $this->assertStringNotContainsString('Hosting::', substr($bulk, $dd, strpos($bulk, '} elseif ($action ==', $dd + 10) - $dd));
        $this->assertStringNotContainsString('Hosting::', $delete_branch);
    }

    /*
     * Every domain write that sets hosting services or inserts a domain with them (13a, and from 5.0.0 the link rows, see
     * DomainHostingLinks) takes the hosting lock before its transaction, checks the services inside it (after the domain
     * rows are locked: the lock order is the hosting lock, the domains, the link rows, then the hosting rows), and lets the
     * lock go afterwards. Each entry: the file, where its write starts, and where it ends.
     */
    public static function serviceWriteSites()
    {
        return array(
            'domain add' => array('domains/add.php', "if (\$_SERVER['REQUEST_METHOD'] == 'POST') {", '} else {' . "\n\n" . '        if ($new_domain === \'\')'),
            'domain edit save' => array('domains/edit.php', "if (\$_SERVER['REQUEST_METHOD'] == 'POST') {\n\n    \$system->readOnlyCheck", "/doctype.inc.php'"),
            'bulk add domains' => array('bulk/main/index.php', '} elseif ($action == "AD") {', '} elseif ($action == "FR") {'),
            'bulk hosting services' => array('bulk/main/index.php', '                } elseif (in_array($action, $bulk_service_actions, true)) {', '} elseif ($action == "DD") {'),
            'queue fix and import' => array('queue/edit/index.php', "if (\$edited_creation_type_id && \$queue_row && \$_SERVER['REQUEST_METHOD'] == 'POST') {", '} elseif ($queue_row) {'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('serviceWriteSites')]
    public function testEveryDomainWriteWithAServiceTakesTheHostingLock($path, $start, $end)
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
        $from = strpos($source, $start);
        $this->assertNotFalse($from, $path . ': ' . $start);
        $to = strpos($source, $end, $from);
        $this->assertNotFalse($to, $path . ': ' . $end);
        $site = substr($source, $from, $to - $from);

        $lock = strpos($site, 'Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)');
        $begin = strpos($site, '$pdo->beginTransaction();');
        $check = strpos($site, 'Hosting::servicesErrors($pdo, $new_service_ids');
        $this->assertNotFalse($lock, $path);
        $this->assertNotFalse($check, $path);
        $this->assertLessThan($begin, $lock, $path . ': the lock comes before the transaction');
        $this->assertLessThan($check, $begin, $path . ': the check is inside the transaction');
        // The links are written after the check
        $this->assertMatchesRegularExpression('/->(set|setMany)\(/', substr($site, $check), $path);
        // Nothing is written when the lock can't be had, and it's let go afterwards
        $this->assertStringContainsString('Hosting::busyMessage()', $site, $path);
        $this->assertStringContainsString('Hosting::unlock($pdo)', $site, $path);
    }

    // Only a write that involves services waits for the lock: an insert with none, and a domain edit Save that leaves
    // the services as the form was drawn with them, never take it, while the Bulk Updater's hosting actions always do
    public function testOnlyWritesInvolvingAServiceTakeTheLock()
    {
        $root = dirname(__DIR__, 2);
        $this->assertStringContainsString('} elseif ($new_service_ids && !DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {',
            file_get_contents($root . '/domains/add.php'));
        $this->assertStringContainsString('} elseif ($new_service_ids && !DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {',
            file_get_contents($root . '/bulk/main/index.php'));
        $this->assertStringContainsString('            if ($new_service_ids) {' . "\n" . '                if (!DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {',
            file_get_contents($root . '/queue/edit/index.php'));
        $edit = file_get_contents($root . '/domains/edit.php');
        // (inside the Save's retry loop, see EditDomainSaveRetryTest)
        $this->assertStringContainsString('                if ($services_change) {' . "\n" . '                    if (!DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {', $edit);
        // The domain is locked and captured before its link rows, which are read with a locking read before the check
        $capture = strpos($edit, "\$history_before = \$history_op->capture('domain', array(\$did));");
        $this->assertLessThan(strpos($edit, '$domain_links->lockedForDomains(array($did))'), $capture);
        $this->assertLessThan(strpos($edit, 'Hosting::servicesErrors($pdo, $new_service_ids, $services_current)'),
            strpos($edit, '$domain_links->lockedForDomains(array($did))'));
        $bulk = file_get_contents($root . '/bulk/main/index.php');
        $actions = substr($bulk, strpos($bulk, '                } elseif (in_array($action, $bulk_service_actions, true)) {'));
        $this->assertStringContainsString('} elseif (!DomainMOD\Hosting::lock($pdo, DomainMOD\Hosting::PAGE_WAIT)) {', substr($actions, 0, 3000));
        // The bulk actions check the services after their capture locks the listed domains, and the links after that
        $capture = strpos($actions, '$history_before = $bulk_history_capture($history_op, $domain_array);');
        $this->assertLessThan(strpos($actions, '$domain_links->lockedForDomains($service_domain_ids)'), $capture);
        $this->assertLessThan(strpos($actions, 'Hosting::servicesErrors($pdo, $new_service_ids'), strpos($actions, '$domain_links->lockedForDomains($service_domain_ids)'));
    }

    // The SSL type delete refuses inside its transaction when a certificate uses the type, and still rolls back after
    // a failure once the fees are deleted (its catch block)
    public function testTheSslTypeDeleteRollsBackAfterAFailure()
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/assets/edit/ssl-type.php');
        $fees = strpos($source, 'DELETE FROM ssl_fees');
        $catch = strpos($source, 'catch (Exception $e)', $fees);
        $this->assertNotFalse($catch);
        $this->assertStringContainsString('$pdo->rollback()', substr($source, $catch, 200));
        $locked = strpos($source, 'FOR UPDATE', strpos($source, "'ssl_type_delete'"));
        $this->assertLessThan($fees, $locked);
        // The locking read's answer refuses the delete before the fees go: a certificate found sets the refusal, which
        // rolls back and leaves the page
        $refusal = strpos($source, 'if ($stmt->fetchColumn()) $history_refused = ', $locked);
        $this->assertNotFalse($refusal);
        $this->assertLessThan($fees, $refusal);
        $this->assertSame(1, preg_match('/if \(\$history_refused !== \'\'\) \{\s*if \(\$pdo->InTransaction\(\)\) \$pdo->rollback\(\);[^}]*exit;/',
            substr($source, $refusal, $fees - $refusal)));
    }
} //@formatter:on
