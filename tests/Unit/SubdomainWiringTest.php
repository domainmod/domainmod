<?php
/**
 * /tests/Unit/SubdomainWiringTest.php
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

use DomainMOD\SubdomainHostingLinks;
use DomainMOD\SubdomainList;
use DomainMOD\Subdomains;
use PHPUnit\Framework\TestCase;

/*
 * The Subdomains list's filters and rows (on SQLite, with the tables the list reads), and the wiring that keeps one
 * hostname in one place, the lock order, the restore generation, and the restore's clean-up in the pages and classes
 */
class SubdomainWiringTest extends TestCase
{
    private function source($path)
    {
        return file_get_contents(DIR_ROOT . '/' . $path);
    }

    private function database()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);
        foreach (array(
            "CREATE TABLE domains (id INTEGER PRIMARY KEY, domain TEXT, active TEXT, cat_id INTEGER, owner_id INTEGER)",
            "CREATE TABLE subdomains (id INTEGER PRIMARY KEY, domain_id INTEGER, subdomain TEXT, ip_id INTEGER, notes TEXT, active INTEGER, created_by INTEGER, insert_time TEXT)",
            "CREATE TABLE ip_addresses (id INTEGER PRIMARY KEY, name TEXT, ip TEXT)",
            "CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT)",
            "CREATE TABLE owners (id INTEGER PRIMARY KEY, name TEXT)",
            "CREATE TABLE ssl_certs (id INTEGER PRIMARY KEY, name TEXT, subdomain_id INTEGER, active TEXT, expiry_date TEXT)",
            "CREATE TABLE hosting_services (id INTEGER PRIMARY KEY, name TEXT)",
            "CREATE TABLE subdomain_hosting_services (id INTEGER PRIMARY KEY, subdomain_id INTEGER, service_id INTEGER, insert_time TEXT)",
            "INSERT INTO domains VALUES (1, 'example.com', '1', 7, 8), (2, 'sold.com', '10', 7, 9)",
            "INSERT INTO categories VALUES (7, 'Work')",
            "INSERT INTO owners VALUES (8, 'Avery'), (9, 'Quinn')",
            "INSERT INTO ip_addresses VALUES (5, 'Web', '192.0.2.5')",
            "INSERT INTO subdomains VALUES (11, 1, 'blog.example.com', 5, '', 1, 1, '2026-11-27 00:00:00'),"
                . " (12, 1, 'old.example.com', 0, '', 0, 1, '2026-11-27 00:00:00'), (13, 2, 'shop.sold.com', 0, '', 1, 1, '2026-11-27 00:00:00')",
            "INSERT INTO ssl_certs VALUES (21, 'blog.example.com', 11, '1', '2027-01-01'), (22, 'blog.example.com', 11, '1', '2028-01-01'),"
                . " (23, 'old.example.com', 12, '0', '2020-01-01')",
            "INSERT INTO hosting_services VALUES (31, 'Web 1'), (32, 'Web 2'), (33, 'Web 3')",
            "INSERT INTO subdomain_hosting_services VALUES (1, 11, 31, ''), (2, 11, 32, ''), (3, 11, 33, '')") as $sql) {
            $pdo->exec($sql);
        }
        return $pdo;
    }

    private function listCount(\PDO $pdo, array $request)
    {
        $list = new SubdomainList($pdo, 1);
        $filter = $list->filterParts(SubdomainList::normalizeState($request));
        return $list->count($filter['sql'], $filter['params']);
    }

    public function testEachFilterAloneAndTogether()
    {
        $pdo = $this->database();
        $this->assertSame(2, $this->listCount($pdo, array()), 'Live by default');
        $this->assertSame(3, $this->listCount($pdo, array('is_active' => 'ALL')));
        $this->assertSame(1, $this->listCount($pdo, array('is_active' => 'INACTIVE')));
        $this->assertSame(2, $this->listCount($pdo, array('is_active' => 'ALL', 'did' => '1')));
        $this->assertSame(1, $this->listCount($pdo, array('is_active' => 'ALL', 'parent' => 'notlive')));
        $this->assertSame(1, $this->listCount($pdo, array('ipid' => '5')));
        $this->assertSame(2, $this->listCount($pdo, array('is_active' => 'ALL', 'ipid' => (string) SubdomainList::NO_IP)));
        $this->assertSame(1, $this->listCount($pdo, array('hsid' => '32')));
        $this->assertSame(1, $this->listCount($pdo, array('oid' => '9')));
        $this->assertSame(2, $this->listCount($pdo, array('pcid' => '7')));
        $this->assertSame(1, $this->listCount($pdo, array('sslcert' => 'live')));
        $this->assertSame(2, $this->listCount($pdo, array('is_active' => 'ALL', 'sslcert' => 'none')), 'an expired certificate isn\'t live');
        $this->assertSame(1, $this->listCount($pdo, array('did' => '1', 'hsid' => '31', 'sslcert' => 'live', 'ipid' => '5')));
        $this->assertSame(0, $this->listCount($pdo, array('did' => '2', 'sslcert' => 'live')));
        // Anything that isn't one of a filter's values counts as no filter
        $this->assertSame(SubdomainList::normalizeState(array()), SubdomainList::normalizeState(array('is_active' => 'X',
            'did' => array('1'), 'parent' => 'maybe', 'sslcert' => 'some')));
    }

    public function testOneRowPerSubdomainWithItsLatestLiveCertificateAndEveryService()
    {
        $pdo = $this->database();
        $list = new SubdomainList($pdo, 1);
        $filter = $list->filterParts(SubdomainList::normalizeState(array('is_active' => 'ALL')));
        $rows = $list->rows($filter['sql'], array('sql' => '', 'params' => array()), ' ORDER BY s.subdomain', 0, 50, $filter['params']);
        $this->assertSame(array('blog.example.com', 'old.example.com', 'shop.sold.com'), array_column($rows, 'subdomain'));
        $this->assertSame(22, (int) $rows[0]->ssl_id, 'the live certificate with the latest expiry date');
        $this->assertNull($rows[1]->ssl_id, 'no live certificate');
        $rows = SubdomainList::addServices(new SubdomainHostingLinks($pdo), $rows);
        $this->assertSame(array('Web 1', 'Web 2', 'Web 3'), array_column($rows[0]->services, 'name'));
        $this->assertSame(array(), $rows[2]->services);
    }

    // One hostname, one place: every path that adds a domain refuses a name stored as a subdomain
    public function testEveryDomainAddPathRefusesANameStoredAsASubdomain()
    {
        $this->assertStringContainsString('DomainMOD\Subdomains::storedNames($pdo, array($new_domain))', $this->source('domains/add.php'));
        $this->assertStringContainsString('DomainMOD\Subdomains::storedNames($pdo, $domain_array)', $this->source('bulk/main/index.php'));
        $this->assertStringContainsString('DomainMOD\Subdomains::storedNames($pdo, array((string) $new_domain))', $this->source('queue/edit/index.php'));
        $this->assertStringContainsString('Subdomains::storedNames($pdo, array((string) $result[0]->domain), true)', $this->source('classes/DomainMOD/DomainQueue.php'));
        $this->assertStringContainsString('Subdomains::storedNames($this->deeb->cnxx, array($domain))', $this->source('classes/DomainMOD/Csv.php'));
    }

    // The hostname lock comes before the hosting lock, and is let go of after the save, on Add Domain and in the batches
    public function testTheHostnameLockComesFirst()
    {
        $add = $this->source('domains/add.php');
        $this->assertLessThan(strpos($add, '!DomainMOD\Hosting::lock($pdo'), strpos($add, 'DomainMOD\Subdomains::lockHostnames($pdo)'));
        $this->assertStringContainsString('if ($hostname_locked) DomainMOD\Subdomains::unlockHostnames($pdo);', $add);
        $bulk = $this->source('bulk/main/index.php');
        $this->assertLessThan(strpos($bulk, "\$new_service_ids && !DomainMOD\\Hosting::lock(\$pdo, DomainMOD\\Hosting::PAGE_WAIT)) {\n\n                        // Domains added"),
            strpos($bulk, 'DomainMOD\Subdomains::lockHostnames($pdo)'));
        $save = $this->source('classes/DomainMOD/Subdomains.php');
        $save = substr($save, strpos($save, 'public function save('));
        $hostname = strpos($save, 'self::lockHostnames($this->pdo)');
        $hosting = strpos($save, 'Hosting::lock($this->pdo');
        $begin = strpos($save, '$this->pdo->beginTransaction()');
        $domains = strpos($save, '$this->lockDomains(');
        $subdomain = strpos($save, '$this->lockSubdomain($id)');
        $certificates = strpos($save, '$this->lockCertificates(array($id))');
        $this->assertTrue($hostname < $hosting && $hosting < $begin && $begin < $domains && $domains < $subdomain && $subdomain < $certificates);
    }

    // The forms and the prefilled links carry the restore generation they were drawn under
    public function testTheFormsAndLinksCarryTheGeneration()
    {
        // A form shown again after a failed save keeps the generation it was first drawn under
        $this->assertStringContainsString("echo \$form->showInputHidden('generation', \$_SERVER['REQUEST_METHOD'] == 'POST' && DomainMOD\\RestoreGeneration::valid(\$posted_generation ?? null)", $this->source('subdomains/add.php'));
        $edit = $this->source('subdomains/edit.php');
        $this->assertStringContainsString("\$generation = \$_SERVER['REQUEST_METHOD'] == 'POST' && empty(\$generation_refused) && DomainMOD\\RestoreGeneration::valid(\$_POST['generation'] ?? null)", $edit);
        $this->assertSame(2, substr_count($edit, "showInputHidden('generation', (string) \$generation)"), 'the Save form and the Delete form');
        $this->assertStringContainsString("DomainMOD\\RestoreGeneration::matches(is_string(\$_GET['gen'] ?? null) ? \$_GET['gen'] : '')", $this->source('subdomains/add.php'));
        $this->assertStringContainsString("'gen' => DomainMOD\\RestoreGeneration::current()", $this->source('domains/edit.php'));
        $this->assertStringContainsString("'gen' => (string) DomainMOD\\RestoreGeneration::current()", $this->source('domains/add.php'));
        $this->assertStringContainsString("\$html .= \$form->showInputHidden('subdomain_generation', (string) \$generation);", $this->source('classes/DomainMOD/Subdomains.php'));
        // The restore writes its id as the generation before its flag, and doesn't go on without it
        $restore = $this->source('classes/DomainMOD/RestoreRecovery.php');
        // (with the installation's key state saved in between, see KeyState::saveForRestore())
        $this->assertStringContainsString('if (!RestoreGeneration::write($restore_id) || !KeyState::saveForRestore(Database::getInstance()->cnxx, $restore_id)', $restore);
        $this->assertStringContainsString('|| !self::writeFlag($restore_id)) {', $restore);
        $this->assertStringContainsString('self::subdomainsCleanup($pdo, $restore_id)', $restore);
    }

    // A certificate's subdomain is checked as a pair with its domain, and a choice left as it was drawn isn't held to the
    // generation
    public function testACertificatesSubdomainIsCheckedWithItsDomain()
    {
        foreach (array('ssl/add.php', 'ssl/edit.php') as $page) {
            $source = $this->source($page);
            $this->assertStringContainsString('DomainMOD\Subdomains::certificateChoiceError($pdo, $new_domain_id, $new_subdomain_id,', $source, $page);
            $this->assertStringContainsString("assetUrl('js/ssl-subdomain-menu.js')", $source, $page);
        }
        $edit = $this->source('ssl/edit.php');
        // Locked after the domain and before the certificate, the same order as the subdomain pages
        $lock = strpos($edit, "FROM ssl_certs\n                WHERE id = :record_id\n                FOR UPDATE");
        $this->assertNotFalse($lock);
        $this->assertLessThan($lock, strpos($edit, 'DomainMOD\Subdomains::certificateChoiceError('));
        $subdomains = strpos($edit, '"SELECT id, domain_id FROM subdomains WHERE id IN ("');
        $this->assertNotFalse($subdomains);
        $this->assertLessThan($lock, $subdomains);
        // The subdomains of a deleted domain go before its certificates' unlink, in the same order
        $domain = $this->source('domains/edit.php');
        $this->assertNotFalse(strpos($domain, '->deleteForDomains(array($did), $history_op)'));
        $this->assertLessThan(strpos($domain, '$domain->unlinkSslCertificatesRecorded('), strpos($domain, '->deleteForDomains(array($did), $history_op)'));
        $class = $this->source('classes/DomainMOD/Subdomains.php');
        $this->assertStringContainsString('if ((int) $subdomain_id !== (int) $subdomain_was) {', $class);
    }

    // Find Missing SSL Certificates' subdomain jobs are bound to their subdomain and generation, and a restore cancels
    // every pending job, which Retry Failed never reopens
    public function testSubdomainJobsAreBoundAndCancelledByARestore()
    {
        $queue = $this->source('classes/DomainMOD/SslQueue.php');
        $this->assertStringContainsString("\$bound_subdomain = array('bound_subdomain_id' => (int) \$subdomain_id, 'bound_generation' => \$generation);", $queue);
        $this->assertStringContainsString("!RestoreGeneration::matches((string) (\$row->bound_generation ?? ''))", $queue);
        $this->assertStringContainsString("AND message NOT IN ('stale_choice', 'restore_cancelled')", $queue);
        $this->assertStringContainsString('UPDATE ssl_find_subdomain_status', $queue);
        $restore = $this->source('classes/DomainMOD/RestoreRecovery.php');
        $this->assertStringContainsString("SET finished = '1', failed = '1', processing = '0', message = 'restore_cancelled'", $restore);
    }

    // Before the update, nothing shows: the menu item, the card, and the pages each check first
    public function testNothingShowsBeforeTheUpdate()
    {
        $this->assertStringContainsString('<?php if (DomainMOD\Subdomains::isAvailable()) { ?>', $this->source('_includes/layout/menu-main.inc.php'));
        $this->assertStringContainsString('if (DomainMOD\Subdomains::isAvailable($pdo)) {', $this->source('domains/edit.php'));
        foreach (array('subdomains/index.php', 'subdomains/add.php', 'subdomains/edit.php') as $page) {
            $this->assertStringContainsString('DomainMOD\Subdomains::isAvailable($pdo)', $this->source($page), $page);
        }
        Subdomains::forgetAvailability();
        $this->assertFalse(Subdomains::isAvailable(new \stdClass()), 'no database to ask');
    }


    // Add Subdomain posts which field it showed and the name each offered parent was offered under, and saves with
    // readAsFull()'s answer
    public function testAddSavesWithTheFieldsMode()
    {
        $add = $this->source('subdomains/add.php');
        $this->assertStringContainsString("echo \$form->showInputHidden('name_mode', \$label_field ? 'label' : 'full');", $add);
        // The label field is shown only for a parent from a link, or again after a failed save of a form that showed it
        $this->assertStringContainsString("\$label_field = \$new_domain_id > 0;", $add);
        $this->assertStringContainsString("\$label_field = \$posted_label_field;", $add);
        $this->assertStringContainsString("\$label_field = \$label_field && \$parent;", $add);
        $this->assertStringContainsString("    if (\$label_field) {\n", $add);
        $this->assertStringContainsString("\$parent_name = \$label_field ? (string) \$parent->domain : '';", $add);
        // Only a label is expanded when the form is shown again without its parent, never a full hostname
        $this->assertStringContainsString("if (!\$read_as_full && \$posted_parent !== '') {", $add);
        $this->assertStringContainsString("if (\$label_field && (\$posted_parent ?? '') !== '' && !DomainMOD\\Subdomains::readAsFull(", $add);
        // A domain chosen before stays chosen only while it's offered, and nothing else is chosen in its place
        $this->assertStringContainsString("\$chosen_id = \$new_domain_id > 0 ? \$new_domain_id : (isset(\$_POST['parent_names']) ? 0 : \$candidate_ids[0]);", $add);
        $this->assertStringContainsString("(string) \$candidate_row['id'], \$label, (string) \$chosen_id, '', '');", $add);
        $this->assertStringContainsString("echo \$form->showInputHidden('parent_names[' . (int) \$candidate_row['id'] . ']', \$candidate['name']);", $add);
        $this->assertStringContainsString("\$posted_label_field = (\$_POST['name_mode'] ?? '') === 'label';", $add);
        $this->assertStringContainsString("'full' => \$read_as_full));", $add);
    }

    // The Subdomains list and the two subdomain card tables have the shared dense style, without Responsive, each in
    // its named box (see DenseListTableTest)
    public function testTheSubdomainTablesUseTheDenseStyle()
    {
        $settings = $this->source('_includes/settings/subdomains-main.inc.php');
        $this->assertStringContainsString("\$datatable_class = 'table domainmod-dense-table domainmod-table-start';", $settings);
        $this->assertStringNotContainsString('dt-responsive', $settings);
        $this->assertDoesNotMatchRegularExpression('/["\']?responsive["\']?\s*:/i', $settings);
        $this->assertFileDoesNotExist(DIR_ROOT . '/css/datatables/subdomains-main.css');
        $this->assertMatchesRegularExpression('#<div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<\?php echo \$esc\(_\(\'Subdomains\'\)\); \?>">\n\s*<table id="<\?php echo \$slug; \?>" class="<\?php echo \$datatable_class; \?>"#',
            $this->source('subdomains/index.php'));
        foreach (array('domains/edit.php' => 'Subdomains', 'subdomains/edit.php' => 'SSL Certificates') as $page => $name) {
            $source = $this->source($page);
            $this->assertStringContainsString('<div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_(\'' . $name . '\'), ENT_QUOTES, \'UTF-8\'); ?>">'
                . "\n        <table class=\"table domainmod-dense-table domainmod-table-start\">", $source, $page);
        }
        $this->assertStringNotContainsString('table-striped', $this->source('subdomains/edit.php'));
    }


    // A numbered placeholder in double quotes is read by PHP as a variable ("%1$s" loses its $s, and sprintf() then
    // stops with an error), so no subdomain page has one, and the typed name in Add's field error is escaped
    public function testNoNumberedPlaceholderIsInDoubleQuotes()
    {
        foreach (array('subdomains/add.php', 'subdomains/edit.php', 'subdomains/index.php', 'subdomains/for-domain.php',
                     'subdomains/list-data.php', 'classes/DomainMOD/Subdomains.php', 'classes/DomainMOD/SubdomainList.php',
                     'classes/DomainMOD/SubdomainListColumns.php', 'classes/DomainMOD/RestoreGeneration.php') as $file) {
            $this->assertSame(0, preg_match('/_\("[^"]*%\d\$/', $this->source($file)), $file);
        }
        $this->assertStringContainsString("sprintf(_('%1\$s isn\\'t under any domain in %2\$s. Add its domain first.'), \$esc(\$new_subdomain), SOFTWARE_TITLE)",
            $this->source('subdomains/add.php'));
    }


    // The texts and labels round the subdomain pages: a parent picked among the offered domains is never taken without
    // asking after a redraw, the parents' account labels are decoded before they're escaped, the SSL list's combined cell
    // isolates both hostnames, and the delete texts name subdomains and say a delete can't be undone
    public function testTheParentChoiceLabelsAndDeleteTexts()
    {
        $add = $this->source('subdomains/add.php');
        $this->assertStringContainsString("} elseif (count(\$rows) === 1 && !isset(\$_POST['parent_names'])) {", $add);
        $this->assertStringContainsString("\$esc((new DomainMOD\\Unsanitize())->text(\$candidate_row['label']))", $add);
        $this->assertStringContainsString("\$esc((new DomainMOD\\Unsanitize())->text(\$label))", $this->source('subdomains/edit.php'));

        $columns = $this->source('classes/DomainMOD/SslListColumns.php');
        $this->assertStringContainsString("\$layout->ltr(\$row->subdomain_name)", $columns);
        $this->assertStringContainsString("\$layout->ltr(html_entity_decode((string) \$row->domain, ENT_QUOTES, 'UTF-8'))", $columns);

        $this->assertStringContainsString("It can only be deleted when no domains, subdomains, hosting services, or SSL certificates use it.", $this->source('assets/edit/ip-address.php'));
        $edit = $this->source('subdomains/edit.php');
        $this->assertStringContainsString("_('This removes %s from %s. It can\\'t be undone.')", $edit);
        $this->assertStringContainsString("_('It can\\'t be undone. Its earlier changes stay in the Change History.')", $edit);
    }


    // A move takes its certificates to the new parent and clears their last lookup and refresh schedule, as a domain
    // change on Edit SSL Certificate does
    public function testAMoveClearsItsCertificatesLookups()
    {
        $source = $this->source('classes/DomainMOD/Subdomains.php');
        $move = substr($source, strpos($source, '// A move takes its certificates\' domain with it'), 2400);
        $this->assertStringContainsString('UPDATE ssl_certs SET domain_id = ', $move);
        $this->assertStringContainsString('$ssl_queue->resetStatus((int) $cert_id);', $move);
        $this->assertStringContainsString("\$history->record('ssl', (int) \$cert_id, 'issuer', \$old_issuer, '', '', '', '', 'side_effect');", $move);
        $this->assertLessThan(strpos($move, 'resetStatus'), strpos($move, 'FOR UPDATE'));
        $this->assertStringContainsString('$ssl_queue->resetStatus($sslcid);', $this->source('ssl/edit.php'));
    }


    // A hosting service delete says subdomains keep going too, and counts the subdomains it unlinked
    public function testAHostingServiceDeleteNamesItsSubdomains()
    {
        $this->assertStringContainsString('$this->subdomains_unlinked = $this->unlinkSubdomains($service_id, $op);', $this->source('classes/DomainMOD/HostingServiceDelete.php'));
        $page = $this->source('hosting/edit.php');
        $this->assertStringContainsString("\$subdomains_kept = \$service_delete->subdomains_unlinked;", $page);
        $this->assertStringContainsString("'%s subdomains were kept, and only their links to this hosting service were removed.'", $page);
        $this->assertStringContainsString("_('Any linked domains and subdomains are kept, and only their links to this hosting service are removed.')", $page);
    }

    // The certificate menu reads at most MENU_LIMIT subdomains in its query, plus the chosen one
    public function testTheCertificateMenuLimitsItsQuery()
    {
        $source = $this->source('classes/DomainMOD/Subdomains.php');
        $this->assertStringContainsString('ORDER BY subdomain, id LIMIT " . max(1, (int) $limit));', $source);
        $this->assertStringContainsString('choicesForDomain($domain_id, self::MENU_LIMIT, (int) $selected)', $source);
        $this->assertStringContainsString('->choicesForDomain($did, DomainMOD\\Subdomains::MENU_LIMIT)', $this->source('subdomains/for-domain.php'));
    }


    // The Domain Queue's registrar path refuses a name stored as a subdomain before asking the registrar, and Run Now's
    // Find Missing SSL Certificates warning and summary count subdomains too
    public function testTheQueueAndRunNowCoverSubdomains()
    {
        $queue = $this->source('classes/DomainMOD/DomainQueue.php');
        $row = substr($queue, strpos($queue, 'private function processQueueDomainRow($row)'));
        $this->assertLessThan(strpos($row, '$this->fetchRegistrarInfo('), strpos($row, "if (Subdomains::storedNames(\$pdo, array((string) \$row->domain))) {"));
        $this->assertStringContainsString("\$this->markInvalidDomain(\$row->id, 'is_subdomain');", substr($row, 0, strpos($row, '$this->fetchRegistrarInfo(')));

        // Run Now runs through DomainMOD\TaskRunner::runNow(), and its messages come from DomainMOD\SslFindTask
        $run = $this->source('admin/scheduler/run.php');
        $task = $this->source('classes/DomainMOD/SslFindTask.php');
        // Run Now has no "run reliably" warning (cron.php's time limit is the row's note), and a run too short to check
        // anything sets the flag that leaves the note out of the row it sends back
        foreach (array($run, $task) as $source) {
            $this->assertStringNotContainsString('run reliably', $source);
            $this->assertStringNotContainsString('$ssl_find_fits', $source);
        }
        // Run Now runs the task with its shorter start (see SslFind::run())
        $this->assertStringContainsString('$ssl_find_summary = $ssl_find->run($context->runNow());', $task);
        $too_short = strpos($task, "if (\$result->fact('too_short')) {");
        $this->assertNotFalse($too_short);
        $this->assertLessThan(strpos($task, 'SslFind::$run_now_too_short = true;'), $too_short);
        // the messages are built inside runNow(), before the row is drawn
        $this->assertLessThan(strpos($run, 'echo $schedule->taskRow($task, $messages);'), strpos($run, '->runNow($id'));
        $this->assertStringContainsString("\$ssl_find->checkedMessage(\$ssl_find_summary['checked'], Subdomains::isAvailable(\$context->pdo()))", $task);
    }


    // The Bulk Updater's Delete Domains warning says their subdomains go too
    public function testTheBulkDeleteWarningNamesSubdomains()
    {
        $this->assertStringContainsString("(DomainMOD\\Subdomains::isAvailable(\$pdo) ? ' ' . _('Their subdomains are deleted too, with their links to hosting services.') : '')",
            $this->source('bulk/main/index.php'));
    }


    // Deleting domains locks all their certificates in one ascending pass before the subdomains' ones are changed, so
    // the certificate locks keep the ascending order other writers use
    public function testDeletingDomainsLocksTheirCertificatesInOrder()
    {
        $source = $this->source('classes/DomainMOD/Subdomains.php');
        $method = substr($source, strpos($source, 'public function deleteForDomains('), 2000);
        $lock = strpos($method, '"SELECT id FROM ssl_certs WHERE id IN (" . implode(\',\', $chunk) . ") ORDER BY id FOR UPDATE"');
        $this->assertNotFalse($lock);
        $this->assertLessThan(strpos($method, '$this->deleteLocked($ids, $history);'), $lock);
        $this->assertStringContainsString('DomainHostingLinks::sortedIds($cert_ids)', $method);
        // with the certificates the Bulk Updater read before its transaction in the same pass
        $this->assertStringContainsString("\$cert_ids = array_map('intval', \$known_ssl_ids);", $method);
        $this->assertStringContainsString('->deleteForDomains($domain_id_list, $history_op, $bulk_known_ssl_ids);', $this->source('bulk/main/index.php'));
    }


    // Each subdomain form dropdown shows its own field error beside it, so its aria-describedby reference resolves
    public function testTheDropdownsShowTheirOwnErrors()
    {
        $add = $this->source('subdomains/add.php');
        $edit = $this->source('subdomains/edit.php');
        foreach (array('new_ip_id', 'new_active') as $name) $this->assertStringContainsString("showDropdownBottom('', '" . $name . "')", $add, $name);
        foreach (array('new_domain_id', 'new_ip_id', 'new_active') as $name) $this->assertStringContainsString("showDropdownBottom('', '" . $name . "')", $edit, $name);
        $this->assertStringNotContainsString("showDropdownBottom('')", $add);
        $this->assertStringNotContainsString("showDropdownBottom('')", $edit);
    }


    // What Add Subdomain's readAsFull() is given: the stored domains a name sits under, or the name itself when it's a
    // stored domain, so example.net typed under example.com is read as the full hostname and refused
    public function testStoredAncestorsOrSelfFindsAStoredDomainItself()
    {
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is not loaded');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        foreach (array("CREATE TABLE domains (id INTEGER PRIMARY KEY, domain TEXT, account_id INTEGER, owner_id INTEGER)",
                     "CREATE TABLE registrar_accounts (id INTEGER PRIMARY KEY, registrar_id INTEGER, username TEXT)",
                     "CREATE TABLE registrars (id INTEGER PRIMARY KEY, name TEXT)",
                     "CREATE TABLE owners (id INTEGER PRIMARY KEY, name TEXT)",
                     "INSERT INTO domains VALUES (1, 'example.com', 0, 0), (3, 'example.net', 0, 0)") as $sql) {
            $pdo->exec($sql);
        }
        $this->assertSame('example.net', Subdomains::storedAncestorsOrSelf($pdo, 'example.net')[0]['name']);
        $this->assertSame('example.net', Subdomains::storedAncestorsOrSelf($pdo, 'Example.NET.')[0]['name']);
        $this->assertSame('example.com', Subdomains::storedAncestorsOrSelf($pdo, 'api.example.com')[0]['name']);
        $this->assertSame(array(), Subdomains::storedAncestorsOrSelf($pdo, 'blog'));
        $this->assertSame(array(), Subdomains::storedAncestorsOrSelf($pdo, 'other.org'));
        $this->assertTrue(Subdomains::readAsFull('example.net', 'example.com', true, Subdomains::storedAncestorsOrSelf($pdo, 'example.net')));
        $this->assertFalse(Subdomains::readAsFull('blog', 'example.com', true, Subdomains::storedAncestorsOrSelf($pdo, 'blog')));
        $this->assertSame(2, substr_count($this->source('subdomains/add.php'), 'DomainMOD\\Subdomains::storedAncestorsOrSelf($pdo, $new_subdomain)'));
        $this->assertTrue(Subdomains::isStoredDomain($pdo, 'Example.NET.'));
        $this->assertFalse(Subdomains::isStoredDomain($pdo, 'api.example.com'));
        $this->assertFalse(Subdomains::isStoredDomain($pdo, ''));
    }

    // Renaming a subdomain so it sits under another stored domain moves it there on the same Save, without the Domain
    // menu being changed too, and a name shared by several domains asks which one instead of guessing
    public function testARenameMovesToTheDomainTheNewNameSitsUnder()
    {
        $edit = $this->source('subdomains/edit.php');
        $this->assertStringContainsString("\$move_to = \$drawn_parent !== '' && !DomainMOD\\Subdomains::isUnder(\$new_subdomain, \$drawn_parent)\n                ? DomainMOD\\Subdomains::bestParent(\$pdo, \$new_subdomain) : null;", $edit);
        $this->assertStringContainsString("if (\$move_to && count(\$move_to['rows']) === 1) {\n                \$new_domain_id = (int) \$move_to['rows'][0]['id'];\n                \$drawn_parent = (string) \$move_to['name'];", $edit);
        $this->assertLessThan(strpos($edit, '$saved = $subdomains->save('), strpos($edit, '$move_to = '), 'picked before the save');
        // A shared name chooses no domain, so save() runs its own checks first and then asks which one
        $this->assertStringContainsString("} elseif (\$move_to) {\n                \$new_domain_id = 0;\n                \$drawn_parent = '';", $edit);
        $this->assertStringNotContainsString("'status' => 'choose'", $edit);
        // save() checks the picked domain again under the hostname lock
        $this->assertStringContainsString("'auto_parent' => \$move_to && \$new_domain_id > 0", $edit);
        $class = $this->source('classes/DomainMOD/Subdomains.php');
        $recheck = strpos($class, "if (\$parent && !empty(\$drawn['auto_parent'])) {");
        $this->assertNotFalse($recheck);
        $this->assertGreaterThan(strpos($class, 'if (!self::lockHostnames($this->pdo)) return $result(\'busy\');'), $recheck);
        $this->assertStringContainsString("if (!\$best || count(\$best['rows']) !== 1 || (int) \$best['rows'][0]['id'] !== (int) \$domain_id) {", $class);
    }

    // A name that's already a stored domain is refused with a message saying so, on Add with no domain chosen (rather
    // than "isn't under any domain") and on every save (rather than "has to be under" the chosen domain)
    public function testANameStoredAsADomainIsRefusedAsADomain()
    {
        if (!defined('SOFTWARE_TITLE')) define('SOFTWARE_TITLE', 'DomainMOD');
        $this->assertSame('example.net is already in DomainMOD as a domain, so it can\'t also be a subdomain.',
            Subdomains::storedAsDomainMessage('example.net'));
        $add = $this->source('subdomains/add.php');
        $as_domain = strpos($add, '} elseif (DomainMOD\\Subdomains::isStoredDomain($pdo, $new_subdomain)) {');
        $this->assertNotFalse($as_domain);
        // Before any domain it sits under is offered (such as a stored dev.example.com under two example.com rows)
        $this->assertLessThan(strpos($add, '} elseif (count($rows) === 1'), $as_domain);
        $this->assertLessThan(strpos($add, "isn\\'t under any domain"), $as_domain, 'and before the "isn\'t under any domain" message');
        $class = $this->source('classes/DomainMOD/Subdomains.php');
        $this->assertStringContainsString("if (\$full !== '' && self::isStoredDomain(\$this->pdo, \$full)) {\n                \$errors['new_subdomain'] = self::storedAsDomainMessage(\$full);\n                unset(\$errors['new_domain_id']);", $class,
            'the domain check runs even when the name has an error, and no domain is asked for');
        // and Edit's menu goes back to the saved domain, which is always among the saved hostname's choices, instead of
        // "Choose a domain"
        $edit = $this->source('subdomains/edit.php');
        $this->assertStringContainsString("if (DomainMOD\\Subdomains::isStoredDomain(\$pdo, \$new_subdomain)) {\n                    \$refused_as_domain = true;\n                    \$new_domain_id = (int) \$row->domain_id;", $edit);
        $this->assertStringNotContainsString('$posted_domain_id', $edit);
        $this->assertStringContainsString("&& empty(\$refused_as_domain)\n", $edit);
        // A refused name offers no domain to choose
        $this->assertStringContainsString("            \$candidates = array();\n            \$form->addFieldError('new_subdomain', DomainMOD\\Subdomains::storedAsDomainMessage(", $add);
        $this->assertGreaterThan(strpos($class, 'self::nameError($full'), strpos($class, '= self::storedAsDomainMessage($full)'),
            'so it replaces the "has to be under" error');
    }


    // The SSL list's table search matches the subdomain its Domain cell shows, once subdomains are there
    public function testTheSslTableSearchMatchesTheSubdomain()
    {
        // The constructor's Currency only fetches the shared Database object, so one that never connected stands in
        $instance = new \ReflectionProperty(\DomainMOD\Database::class, 'instance');
        $instance->setValue(null, \DomainMOD\Tests\Support\Instance::withoutConstructor(\DomainMOD\Database::class));
        try {
            $without = (new \DomainMOD\SslListColumns(array('s_display_ssl_domain' => '1'), array()))->searchExpressions();
            $with = (new \DomainMOD\SslListColumns(array('s_display_ssl_domain' => '1'), array(), true))->searchExpressions();
        } finally {
            $instance->setValue(null, null);
        }
        $subdomain = "COALESCE((SELECT ssd.subdomain FROM subdomains AS ssd WHERE ssd.id = sslc.subdomain_id), '')";
        $this->assertNotContains($subdomain, $without['lower']);
        $this->assertContains($subdomain, $with['lower']);
        $this->assertContains($subdomain, $with['idn']);
        $this->assertStringContainsString('new SslListColumns($settings, $this->fields, Subdomains::isAvailable($this->pdo));', $this->source('classes/DomainMOD/SslList.php'));
        // and every place that builds the columns for a search passes it
        $this->assertStringContainsString('new DomainMOD\\SslListColumns($settings, $sslfd_fields, DomainMOD\\Subdomains::isAvailable($pdo));', $this->source('ssl/list-data.php'));
        $this->assertStringContainsString('$sslfd_fields, DomainMOD\\Subdomains::isAvailable($pdo));', $this->source('ssl/index.php'));
    }


    // A save refused for a restore or a change shows the subdomain as it is now, its status and notes included, and Run
    // Now's too-short message comes from the run, which knows whether only subdomains were due
    public function testARefusedSaveShowsTheSubdomainAsItIsNow()
    {
        $edit = $this->source('subdomains/edit.php');
        $refused = substr($edit, strpos($edit, '$generation_refused = true;'), 1500);
        foreach (array('$new_domain_id = (int) $row->domain_id;', '$new_ip_id = (int) $row->ip_id;', '$new_service_ids = $links->idsForDomain($sid);',
                     '$new_notes = (string) $row->notes;', '$new_active = (int) $row->active;') as $line) {
            $this->assertStringContainsString($line, $refused, $line);
        }
        $this->assertStringContainsString("htmlspecialchars((string) \$result->fact('too_short_message'), ENT_QUOTES, 'UTF-8')", $this->source('classes/DomainMOD/SslFindTask.php'));
    }


    // Run Now's nothing-due message names subdomains once they're there, and the IP address delete text builds the
    // name once and picks its sentence before drawing the Danger Zone, as the host page does
    public function testTheNothingDueAndIpDeleteTexts()
    {
        $this->assertStringContainsString("_('No domains or subdomains are due to be checked for a missing SSL certificate.')", $this->source('classes/DomainMOD/SslFind.php'));
        $this->assertStringContainsString('nothingDueMessage($ssl_find_next_due, $task_after, new Scheduler(), $pdo)', $this->source('classes/DomainMOD/SslFindTask.php'));
        $ip = $this->source('assets/edit/ip-address.php');
        $this->assertSame(1, substr_count($ip, "html_entity_decode(\$new_name, ENT_QUOTES, 'UTF-8')"));
        $this->assertStringContainsString("_('Delete this IP address'), \$ip_delete_text, 2);", $ip);
    }


    // A queue import locks the host's subdomain after the domain and before the certificate match locks certificates
    public function testAQueueImportLocksTheSubdomainBeforeCertificates()
    {
        $queue = $this->source('classes/DomainMOD/SslQueue.php');
        $import = substr($queue, strpos($queue, 'protected function importLocked('), 12000);
        $lock = strpos($import, '$host_subdomain_id = $this->subdomainForHost(');
        $this->assertNotFalse($lock);
        $this->assertLessThan($lock, strpos($import, "\$domain = \$this->lockRow('domains', 'id', (int) \$row->domain_id"));
        $this->assertLessThan(strpos($import, '$this->boundMatch($details)'), $lock);
        $this->assertSame(1, substr_count($import, '$this->subdomainForHost('));
    }


    // A host pasted into the SSL Queue that's a stored subdomain gets the parent chosen for it, not the longest parent by
    // name, with the subdomain read unlocked before the domain is
    public function testTheQueueGivesASubdomainItsChosenParent()
    {
        $queue = $this->source('classes/DomainMOD/SslQueue.php');
        $find = substr($queue, strpos($queue, 'protected function findDomain('), 2500);
        $subdomain = strpos($find, '"SELECT domain_id FROM subdomains WHERE subdomain = :name"');
        $this->assertNotFalse($subdomain);
        $this->assertLessThan(strpos($find, 'self::storedSuffixes($host)'), $subdomain);
        $this->assertStringContainsString('if (!$exact && Subdomains::isAvailable($this->deeb->cnxx)) {', $find);
        $this->assertStringNotContainsString('subdomain = :name FOR UPDATE', $find);
    }


    // A claimed row whose host is now a stored subdomain of another domain (released or moved meanwhile) has its domain
    // found again, so it imports under the subdomain's parent
    public function testAClaimFindsASubdomainsParentAgain()
    {
        $queue = $this->source('classes/DomainMOD/SslQueue.php');
        $claim = substr($queue, strpos($queue, 'protected function prepareClaimed('), 2000);
        $this->assertStringContainsString("&& !\$this->subdomainElsewhere(\$target, \$exact, (int) \$row->domain_id)) {", $claim);
        $this->assertLessThan(strpos($claim, '$this->findDomain($target, $exact, false);'), strpos($claim, 'subdomainElsewhere('));
        $this->assertStringContainsString('protected function subdomainElsewhere($host, $exact, $domain_id)', $queue);
        // and an import whose host became a subdomain of another domain during its lookup is put back the same way
        $import = substr($queue, strpos($queue, 'protected function importLocked('), 6000);
        $this->assertStringContainsString("if (!\$bound && \$this->subdomainElsewhere((string) \$row->host, (int) \$row->exact_domain === 1, (int) \$row->domain_id)) {", $import);
        // with the hostname lock held from before the queue lock to the end of the import, as subdomain writers take it
        $outer = substr($queue, strpos($queue, 'protected function import($row, $code, $details, $noted)'), 4000);
        $this->assertLessThan(strpos($outer, '$this->getQueueLock();'), strpos($outer, 'if (!Subdomains::lockHostnames($pdo)) {'));
        // a busy lock puts the row back with no attempt counted
        $this->assertStringContainsString("\$this->writeResult(\$row, 'deferred');\n                return;", $outer);
        $this->assertSame(array('processing' => 0), \DomainMOD\SslQueue::afterResult((object) array('attempts' => 2), 'deferred'));
        $this->assertStringContainsString('if ($hostnames_locked) Subdomains::unlockHostnames($pdo);', $outer);
        $this->assertStringNotContainsString('FOR UPDATE', substr($queue, strpos($queue, 'protected function subdomainElsewhere('), 700));
        $this->assertStringNotContainsString("subdomainElsewhere((string) \$details['host']", $import);
    }


    // Edit Subdomain shown again after a failed save offers the domains the typed hostname sits under, so a name moved to
    // another stored domain can be saved without deleting the subdomain
    public function testEditOffersTheTypedNamesDomainsAfterAFailedSave()
    {
        $edit = $this->source('subdomains/edit.php');
        $this->assertStringContainsString('$candidates = DomainMOD\\Subdomains::parentCandidates($pdo, (string) $new_subdomain);', $edit);
        // and a typed name under no stored domain keeps the saved hostname's choices
        $this->assertStringContainsString('if (!$candidates) $candidates = DomainMOD\\Subdomains::parentCandidates($pdo, (string) $row->subdomain);', $edit);
        $this->assertStringContainsString("if (\$_SERVER['REQUEST_METHOD'] == 'POST' && empty(\$generation_refused) && empty(\$refused_as_domain)\n        && DomainMOD\\Domain::normalize(", $edit);
        $this->assertStringContainsString("echo \$form->showDropdownOption('0', _('Choose a domain'), '0');", $edit);
    }

} //@formatter:on
