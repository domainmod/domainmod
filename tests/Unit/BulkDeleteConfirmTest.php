<?php
/**
 * /tests/Unit/BulkDeleteConfirmTest.php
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

use DomainMOD\BulkDeleteConfirm;
use DomainMOD\Subdomains;
use DomainMOD\Tests\Support\RecordingPdo;
use PHPUnit\Framework\TestCase;

/*
 * The confirm step before the Bulk Updater deletes anything (DomainMOD\BulkDeleteConfirm): the fingerprint, the posted
 * value, the counts and text the confirm page shows, and the wiring in Delete Domains (bulk/main/), where nothing is
 * deleted until the confirm post's fingerprint matches what the delete has locked
 */
class BulkDeleteConfirmTest extends TestCase
{
    protected function setUp(): void
    {
        Subdomains::forgetAvailability();
    }

    protected function tearDown(): void
    {
        Subdomains::forgetAvailability();
    }

    private function source($path)
    {
        return file_get_contents(DIR_ROOT . '/' . $path);
    }

    // The fingerprint

    public function testTheFingerprintIgnoresOrderAndRepeats()
    {
        $this->assertSame(BulkDeleteConfirm::fingerprint(array(3, 1, 2), 4, 5),
            BulkDeleteConfirm::fingerprint(array('2', 1, 3, 3), '4', '5'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', BulkDeleteConfirm::fingerprint(array(1)));
    }

    public function testTheFingerprintChangesWithTheDomainsOrWhatGoesWithThem()
    {
        $shown = BulkDeleteConfirm::fingerprint(array(1, 2), 0, 1);
        $this->assertNotSame($shown, BulkDeleteConfirm::fingerprint(array(1, 2, 3), 0, 1), 'A domain added since');
        $this->assertNotSame($shown, BulkDeleteConfirm::fingerprint(array(1), 0, 1), 'A domain deleted since');
        $this->assertNotSame($shown, BulkDeleteConfirm::fingerprint(array(1, 2), 1, 1), 'A subdomain added since');
        $this->assertNotSame($shown, BulkDeleteConfirm::fingerprint(array(1, 2), 0, 2), 'A certificate linked since');
        $this->assertNotSame($shown, BulkDeleteConfirm::fingerprint(array(12), 0, 1), 'Ids joined differently');
        $this->assertNotSame($shown, BulkDeleteConfirm::fingerprint(array(1, 2), 0, 1, true), 'The offers log came since');
        $this->assertSame($shown, BulkDeleteConfirm::fingerprint(array(1, 2), 0, 1, false));
    }

    public function testOnlyAFingerprintCountsAsPosted()
    {
        $fingerprint = BulkDeleteConfirm::fingerprint(array(1));
        $this->assertSame($fingerprint, BulkDeleteConfirm::posted($fingerprint));
        foreach (array(null, '', 'yes', strtoupper($fingerprint), $fingerprint . "\n", substr($fingerprint, 1), array($fingerprint), 1) as $value) {
            $this->assertSame('', BulkDeleteConfirm::posted($value), var_export($value, true));
        }
    }

    public function testOnlyTheSameFingerprintMatches()
    {
        $fingerprint = BulkDeleteConfirm::fingerprint(array(1, 2));
        $this->assertTrue(BulkDeleteConfirm::matches($fingerprint, $fingerprint));
        $this->assertFalse(BulkDeleteConfirm::matches('', $fingerprint));
        $this->assertFalse(BulkDeleteConfirm::matches(null, $fingerprint));
        $this->assertFalse(BulkDeleteConfirm::matches(BulkDeleteConfirm::fingerprint(array(1)), $fingerprint));
    }

    // The counts

    public function testTheCountsBeforeTheUpdateHaveNoSubdomains()
    {
        $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '4.27.0'))),
            'FROM ssl_certs' => array(array(array('COUNT(*)' => 2)))));

        $this->assertSame(array('subdomains' => 0, 'ssl_certs' => 2), BulkDeleteConfirm::domainCounts($pdo, array(5, 3, 5)));
        $this->assertSame(array(), $pdo->statementsWith('FROM subdomains'));
        $this->assertStringContainsString('WHERE domain_id IN (3,5)', $pdo->statementsWith('FROM ssl_certs')[0]['sql']);
    }

    public function testTheCountsAddUpSubdomainsAndCertificatesInChunks()
    {
        $pdo = new RecordingPdo(array('SELECT db_version' => array(array(array('db_version' => '5.0.0'))),
            'INFORMATION_SCHEMA.TABLES' => array(array(array('COUNT(*)' => 3))),
            'INFORMATION_SCHEMA.COLUMNS' => array(array(array('COUNT(*)' => 5))),
            'FROM subdomains' => array(array(array('domain_id' => 1, 'COUNT(*)' => 2), array('domain_id' => 4, 'COUNT(*)' => 3))),
            'FROM ssl_certs' => array(array(array('COUNT(*)' => 4)), array(array('COUNT(*)' => 1)))));

        $this->assertSame(array('subdomains' => 5, 'ssl_certs' => 5), BulkDeleteConfirm::domainCounts($pdo, range(1, 1500)));
        $this->assertCount(2, $pdo->statementsWith('FROM ssl_certs'));
    }

    public function testNoDomainsReadNothing()
    {
        $pdo = new RecordingPdo();
        $this->assertSame(array('subdomains' => 0, 'ssl_certs' => 0), BulkDeleteConfirm::domainCounts($pdo, array()));
        $this->assertSame(array(), $pdo->log);
    }

    // The text

    public function testWhatTheConfirmPageSays()
    {
        $this->assertSame(array('1 domain and its custom field data will be deleted.', "This can't be undone."),
            BulkDeleteConfirm::domainSentences(1, 0, 0));
        $this->assertSame(array('1,250 domains and their custom field data will be deleted.',
            '1 subdomain and its links to hosting services will be deleted too.',
            '2 linked SSL certificates will be kept without a domain.', "This can't be undone."), BulkDeleteConfirm::domainSentences(1250, 1, 2));
        $this->assertSame(array('2 domains and their custom field data will be deleted.',
            '3 subdomains and their links to hosting services will be deleted too.',
            '1 linked SSL certificate will be kept without a domain.', "This can't be undone."), BulkDeleteConfirm::domainSentences(2, 3, 1));
        // The offers log's entries (whenever its table is there) go after the subdomains, before what's kept, without a
        // count, as the custom field data has none, so an entry logged after the page was shown is still covered
        $this->assertSame(array('2 domains and their custom field data will be deleted.',
            '3 subdomains and their links to hosting services will be deleted too.',
            "The domains' entries in the offers log will be deleted too.",
            '1 linked SSL certificate will be kept without a domain.', "This can't be undone."), BulkDeleteConfirm::domainSentences(2, 3, 1, true));
        $this->assertSame(array('1 domain and its custom field data will be deleted.', "The domains' entries in the offers log will be deleted too.",
            "This can't be undone."), BulkDeleteConfirm::domainSentences(1, 0, 0, true));
        $this->assertSame(BulkDeleteConfirm::domainSentences(1, 0, 0), BulkDeleteConfirm::domainSentences(1, 0, 0, false));
    }

    // The form's warning and the confirm page mention the offers log whenever its table is there, as the delete does
    public function testTheDeleteTextsMentionTheOffersLog()
    {
        $main = $this->source('bulk/main/index.php');
        $this->assertStringContainsString("\$offers_log = DomainMOD\\DomainInvesting::tableExists(\$pdo, 'domain_offers', 'domain_id');", $main);
        $this->assertStringContainsString("'offers_log' => \$offers_log,\n        'fingerprint' => DomainMOD\\BulkDeleteConfirm::fingerprint(\$ids, \$counts['subdomains'], \$counts['ssl_certs'], \$offers_log));", $main);
        $this->assertStringContainsString("\$bulk_confirm['subdomains'], \$bulk_confirm['ssl_certs'], \$bulk_confirm['offers_log'])), ENT_QUOTES, 'UTF-8')", $main);
        $this->assertStringContainsString("(DomainMOD\\DomainInvesting::tableExists(\$pdo, 'domain_offers', 'domain_id') ? ' ' . _(\"These domains' entries in the offers log are deleted as well.\") : '')", $main);
        $this->assertStringContainsString("(DomainMOD\\DomainInvesting::tableExists(\$pdo, 'domain_transactions', 'domain_id') ? ' ' . _(\"Their Profit and Loss entries are deleted too, so they drop out of the Profit and Loss report.\") : '')", $main);
        // The delete itself deletes them on the same condition
        $investing = $this->source('classes/DomainMOD/DomainInvesting.php');
        $this->assertStringContainsString("return self::tableExists(\$pdo, \$table, 'domain_id');", $investing);
        $this->assertContains('domain_offers', \DomainMOD\DomainInvesting::DELETE_TABLES);
    }

    public function testTheButtonsSayHowMany()
    {
        $this->assertSame('Delete 1 Domain', BulkDeleteConfirm::domainButton(1));
        $this->assertSame('Delete 1,000 Domains', BulkDeleteConfirm::domainButton(1000));
        $this->assertSame('Delete 1 SSL Certificate', BulkDeleteConfirm::sslButton(1));
        $this->assertSame('Delete 3 SSL Certificates', BulkDeleteConfirm::sslButton(3));
        $this->assertStringContainsString('nothing was deleted', BulkDeleteConfirm::changedMessage());
    }

    // Delete Domains' wiring

    public function testTheFirstPostShowsTheConfirmPageAndDeletesNothing()
    {
        $main = $this->source('bulk/main/index.php');
        $confirm = strpos($main, "} elseif (\$action == \"DD\" && DomainMOD\\BulkDeleteConfirm::posted(\$_POST[DomainMOD\\BulkDeleteConfirm::FIELD] ?? null) === '') {");
        $delete = strpos($main, "} elseif (\$action == \"DD\") {");
        $this->assertNotFalse($confirm);
        $this->assertNotFalse($delete);
        $this->assertLessThan($delete, $confirm, 'The confirm branch comes before the delete');
        $branch = substr($main, $confirm, $delete - $confirm);
        $this->assertStringContainsString('$bulk_confirm = $bulk_delete_summary($domain_array);', $branch);
        $this->assertStringNotContainsString('beginTransaction', $branch);
        $this->assertStringNotContainsString('DELETE', $branch);
        // The missing names are reported first, as for every action
        $this->assertLessThan($confirm, strpos($main, '$domain->findMissingDomains($domain_array))[1] > 0'));
        // The confirm page is never counted as done
        $this->assertStringContainsString('if (($submission_failed ?? 0) != 1 && $bulk_confirm === null) {', $main);
    }

    public function testTheDeleteChecksTheFingerprintUnderItsLocksBeforeTheDomainsGo()
    {
        $main = $this->source('bulk/main/index.php');
        $start = strpos($main, "} elseif (\$action == \"DD\") {");
        $end = strpos($main, "} elseif (\$action == \"E\") {", $start);
        $branch = substr($main, $start, $end - $start);

        $lock = strpos($branch, '$domain_id_list = $bulk_lock_ids($domain_array);');
        $unlink = strpos($branch, '$unlinked_ssl_certs = $domain->unlinkSslCertificatesRecorded(');
        $check = strpos($branch, '$bulk_list_changed = !DomainMOD\\BulkDeleteConfirm::matches($bulk_posted_fingerprint,');
        $delete = strpos($branch, 'DELETE FROM domains');
        $this->assertNotFalse($lock);
        $this->assertNotFalse($check);
        $this->assertLessThan($check, $unlink);
        $this->assertLessThan($delete, $check);
        $this->assertLessThan($check, strpos($branch, '$pdo->beginTransaction();'));
        $this->assertStringContainsString("DomainMOD\\BulkDeleteConfirm::fingerprint(\$domain_id_list, \$deleted_subdomains ?? 0, \$unlinked_ssl_certs,\n                                DomainMOD\\DomainInvesting::tableExists(\$pdo, 'domain_offers', 'domain_id')));", $branch);
        $this->assertStringContainsString('if ($domain_id_list && !$bulk_list_changed) {', $branch);
        // A changed list rolls back, so nothing commits, and the confirm page shows again with the message, or the form
        // with its missing-domains error (and not the message) for a name now gone
        $rollback = strpos($branch, "if (\$bulk_list_changed) {\n\n                            \$pdo->rollback();\n\n                        } else {");
        $this->assertNotFalse($rollback);
        $this->assertLessThan(strpos($branch, '$pdo->commit();'), $rollback);
        $this->assertStringContainsString("} else {\n                            \$_SESSION['s_message_danger'] .= DomainMOD\\BulkDeleteConfirm::changedMessage() . '<BR>';\n                            \$bulk_confirm = \$bulk_delete_summary(\$domain_array);", $branch);
        // The Change History's operation, the locks, and the steps keep their order
        $this->assertLessThan($lock, strpos($branch, "->start(DomainMOD\\ChangeHistory::SOURCE_BULK, \$_SESSION['s_user_id'], 'bulk_DD', \$new_notes);"));
        $this->assertLessThan(strpos($branch, '->deleteForDomains($domain_id_list, $history_op, $bulk_known_ssl_ids);'), $lock);
        $this->assertLessThan($unlink, strpos($branch, '->deleteForDomains($domain_id_list, $history_op, $bulk_known_ssl_ids);'));
    }

    public function testTheConfirmPageCarriesTheListAndCancelKeepsIt()
    {
        $main = $this->source('bulk/main/index.php');
        $this->assertStringContainsString("if (\$action == 'DD' && isset(\$_POST[DomainMOD\\BulkDeleteConfirm::CANCEL])) \$is_submitted = 0;", $main);
        $page = strpos($main, 'if ($bulk_confirm !== null) {');
        $this->assertNotFalse($page);
        $html = substr($main, $page, strpos($main, '} elseif ($done != "1") {', $page) - $page);
        $this->assertStringContainsString("\$form->showFormTop('')", $html);
        $this->assertStringContainsString("showInputHidden('raw_domain_list', \$unsanitize->text(\$raw_domain_list))", $html);
        // The fingerprint is the Delete button's own value, never a hidden field, so a submit without that button
        // (Cancel, or a form that lost its last fields) can't delete
        $this->assertStringNotContainsString("showInputHidden(DomainMOD\\BulkDeleteConfirm::FIELD", $html);
        $this->assertStringContainsString("'<button type=\"submit\" name=\"' . DomainMOD\\BulkDeleteConfirm::FIELD . '\" value=\"' . htmlspecialchars(\$bulk_confirm['fingerprint'], ENT_QUOTES, 'UTF-8') . '\" class=\"btn btn-primary btn-danger domainmod-css-button\">'", $html);
        $this->assertStringContainsString("showInputHidden('is_submitted', '1')", $html);
        $this->assertStringContainsString('alert alert-danger', $html);
        $this->assertStringContainsString('domainmod-confirm-list', $html);
        // Cancel comes first, so Enter never deletes, and the red button says how many
        $cancel = strpos($html, 'DomainMOD\\BulkDeleteConfirm::CANCEL');
        $button = strpos($html, 'DomainMOD\\BulkDeleteConfirm::domainButton($bulk_count)');
        $this->assertNotFalse($cancel);
        $this->assertLessThan($button, $cancel);
        $this->assertStringContainsString('btn btn-primary btn-danger', $html);
        $this->assertStringContainsString('.domainmod-confirm-list {', $this->source('css/base.css'));
    }

} //@formatter:on
