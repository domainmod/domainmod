<?php
/**
 * /tests/Unit/DomainHostingServiceTest.php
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
//@formatter:off
namespace DomainMOD\Tests\Unit;

use DomainMOD\Form;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * Domains and hosting services (13a): a domain picks an optional hosting service on its add and edit pages, the Bulk
 * Updater, and the Domain Queue's Fix and Import page, and no longer names a hosting provider. Before the database
 * update (Hosting::isAvailable() false) none of that is shown, and the five domain inserts write the old hosting_id as
 * 0, so it doesn't take its old default of 1 (a real provider on some installs, which the upgrade notice would count).
 */
class DomainHostingServiceTest extends TestCase
{
    const LEGACY_MARKER = '// Legacy: domains.hosting_id before 4.27.0';

    // The five domain inserts, each with the condition its pre-update branch sits behind
    public static function insertSites()
    {
        return array(
            'domain add' => array('domains/add.php', 'if (!DomainMOD\Hosting::legacyDomainColumn($pdo)) {'),
            'bulk add domains' => array('bulk/main/index.php', 'if (!DomainMOD\Hosting::legacyDomainColumn($pdo)) {'),
            'queue fix and import' => array('queue/edit/index.php', 'if (!DomainMOD\Hosting::legacyDomainColumn($pdo)) {'),
            'csv importer' => array('classes/DomainMOD/Domain.php', 'if (!Hosting::legacyDomainColumn($pdo)) {'),
            'queue import' => array('classes/DomainMOD/DomainQueue.php', 'if (!$this->legacy_domain_column) {'));
    }

    // Each insert writes hosting_id only as a literal 0, only in the else branch of its Hosting::legacyDomainColumn()
    // check, and that statement carries the legacy marker. The branch for an updated database never names hosting_id.
    #[DataProvider('insertSites')]
    public function testEachInsertWritesTheOldColumnAsZeroOnlyBeforeTheUpdate($path, $condition)
    {
        $source = file_get_contents(DIR_ROOT . '/' . $path);
        $this->assertSame(1, substr_count($source, self::LEGACY_MARKER), $path);
        $this->assertSame(1, preg_match('/' . preg_quote($condition, '/') . '(.*?)\} else \{\s*'
            . preg_quote(self::LEGACY_MARKER, '/') . '\s*(\$stmt = \$pdo->prepare\(".*?"\);)/s', $source, $match), $path);
        list(, $updated, $legacy) = $match;
        $this->assertStringContainsString('INSERT INTO domains', $updated, $path);
        $this->assertStringNotContainsString('hosting_id', $updated, $path);
        $this->assertStringContainsString('INSERT INTO domains', $legacy, $path);
        $this->assertStringContainsString('hosting_id', $legacy, $path);
        $this->assertStringNotContainsString(':hosting_id', $legacy, $path);
        $this->assertStringNotContainsString('service_id', $legacy, $path);
        // The two column lists line up, with 0 in hosting_id's place
        $this->assertSame(1, preg_match('/\((.*?)\)\s*VALUES\s*\((.*?)\)"\);/s', $legacy, $lists), $path);
        $columns = array_map('trim', explode(',', $lists[1]));
        $values = array_map('trim', explode(',', $lists[2]));
        $this->assertSame(count($columns), count($values), $path);
        $this->assertSame('0', $values[array_search('hosting_id', $columns, true)], $path);
        // Nothing else in the file names the old column in SQL
        $this->assertSame(1, preg_match_all('/\bhosting_id\b(?![^\n]*(?:\/\/|\*))/', preg_replace('/\/\/[^\n]*|\/\*.*?\*\//s', '', $source)), $path);
    }

    /*
     * From the 5.0.0 update, a domain's hosting services are link rows (DomainHostingLinks), and domains.service_id is
     * dropped: no page writes or reads the old column any more. Every link write goes through DomainHostingLinks.
     */
    public function testNoPageWritesTheOldServiceColumn()
    {
        foreach (array('domains/add.php', 'domains/edit.php', 'bulk/main/index.php', 'queue/edit/index.php') as $path) {
            $source = preg_replace('/\/\/[^\n]*/', '', file_get_contents(DIR_ROOT . '/' . $path));
            $this->assertStringNotContainsString(':new_service_id', $source, $path);
            $this->assertStringNotContainsString('d.service_id', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/SET service_id\b/', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/INSERT INTO domain_hosting_services/', $source, $path);
            $this->assertStringNotContainsString('hosting_id = ', $source, $path);
        }
        $bulk = file_get_contents(DIR_ROOT . '/bulk/main/index.php');
        $this->assertStringContainsString("'CWH' => array(), 'AWH' => array(),", $bulk);
        $this->assertStringContainsString('$domain_links->setMany(array_map(function ($change) {', $bulk);
        $this->assertStringContainsString('$domain_links->add(array_keys($link_changes), $chosen_id, $current_links, $timestamp);', $bulk);
        $this->assertStringContainsString('$domain_links->remove(array_keys($link_changes), $chosen_id);', $bulk);
        $this->assertStringContainsString('$history_op->recordServicesMany($link_changes);', $bulk);
    }

    // A Save without the marker never writes links: Edit Domain refuses one cut short (no old new_service_id, and not a
    // form drawn with no hosting menu) and opens again with the check-every-field message, and refuses one from before
    // the update whose service differs with its field error, and the Bulk Updater shows an old Change Hosting Service
    // form again with its service chosen
    public function testPostsWithoutTheMarkerAreShownAgain()
    {
        $edit = file_get_contents(DIR_ROOT . '/domains/edit.php');
        $at = strpos($edit, "if (\$_SERVER['REQUEST_METHOD'] == 'POST' && \$links_available && !\$services_shown && \$did !== 0");
        $this->assertNotFalse($at);
        $block = substr($edit, $at, 1400);
        $this->assertStringContainsString("&& (\$_POST['refresh_domain'] ?? '') !== '1') {", $block);
        $this->assertStringContainsString("} elseif (!isset(\$_POST['new_service_id'])) {\n        \$_SESSION['s_message_danger'] .= DomainMOD\\DomainHostingLinks::incompleteMessage() . '<BR>';\n        header('Location: edit.php?did=' . \$did);", $block);
        $this->assertStringContainsString("if (isset(\$_POST['new_services_absent'])) {", $block);
        $this->assertStringContainsString("echo \$form->showInputHidden('new_services_absent', '1');", $edit);
        $this->assertStringContainsString('DomainMOD\\DomainHostingLinks::checkServicesMessage()', $block);

        $bulk = file_get_contents(DIR_ROOT . '/bulk/main/index.php');
        $at = strpos($bulk, "} elseif (\$action == 'CWH' && isset(\$_POST['new_service_id'])) {");
        $this->assertNotFalse($at);
        $this->assertStringContainsString('checkServicesMessage()', substr($bulk, $at, 700));
    }

    // Every domain-side menu is read with DomainHostingLinks::postedIds(), never a cast, and only once the link table is
    // there, and each form sends the marker last
    public static function postedSites()
    {
        return array(array('domains/add.php'), array('domains/edit.php'), array('bulk/main/index.php'), array('queue/edit/index.php'));
    }

    #[DataProvider('postedSites')]
    public function testTheServicesAreReadWithPostedIds($path)
    {
        $source = file_get_contents(DIR_ROOT . '/' . $path);
        $this->assertStringContainsString('$links_available = DomainMOD\DomainHostingLinks::isAvailable($pdo);', $source, $path);
        $this->assertStringContainsString('DomainMOD\DomainHostingLinks::postedIds($_POST[DomainMOD\DomainHostingLinks::FIELD] ?? null)', $source, $path);
        $this->assertStringNotContainsString("(int) (\$_POST['new_service_id']", $source, $path);
        // A malformed choice and one over the limit are refused with field errors
        $this->assertStringContainsString('addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\Hosting::serviceGoneMessage());', $source, $path);
        $this->assertStringContainsString('DomainMOD\DomainHostingLinks::limitMessage()', $source, $path);
        $offset = 0;
        $menus = 0;
        while (($at = strpos($source, '$form->showHostingServicesMenu(', $offset)) !== false) {
            $before = substr($source, max(0, $at - 1400), min(1400, $at));
            // Drawn behind the availability check, or in Change Hosting Services, which is refused before the update
            $this->assertTrue(strpos($before, 'if ($links_available) {') !== false
                || strpos($before, '} elseif ($action == "CWH") {') !== false, $path);
            $offset = $at + 1;
            $menus++;
        }
        $this->assertGreaterThanOrEqual(1, $menus, $path);
        $this->assertStringNotContainsString('$form->showHostingServiceMenu(', $source, $path);
        // The marker is the form's last field, sent only once the link table is there
        $marker = strrpos($source, 'echo $form->servicesMarker();');
        $this->assertNotFalse($marker, $path);
        $this->assertLessThan(strrpos($source, "echo \$form->showFormBottom('');"), $marker, $path);
        $this->assertGreaterThan(strrpos($source, 'showSubmitButton('), $marker, $path);
        // No page offers the old provider menu or its "Choose" error
        $this->assertStringNotContainsString('new_hosting_id', $source, $path);
        $this->assertStringNotContainsString('new_whid', $source, $path);
        $this->assertStringNotContainsString("_('Choose the Hosting Provider')", $source, $path);
    }

    // Before the update, the hosting actions aren't offered, and a direct post of one is refused whatever it carries
    public function testTheHostingActionsNeedTheUpdate()
    {
        $index = file_get_contents(DIR_ROOT . '/bulk/index.php');
        $this->assertStringContainsString("if (DomainMOD\DomainHostingLinks::isAvailable()) {\n        echo \$form->showDropdownOption('CWH', _('Change Hosting Services'), \$action);", $index);
        $bulk = file_get_contents(DIR_ROOT . '/bulk/main/index.php');
        $this->assertStringContainsString("if (\$links_available) {\n            echo \$form->showDropdownOption('CWH', _('Change Hosting Services'), \$action);", $bulk);
        $refusal = strpos($bulk, "if (in_array(\$action, \$bulk_service_actions, true) && !\$links_available) {");
        $this->assertNotFalse($refusal);
        $this->assertStringContainsString("\$action = '';\n    \$is_submitted = 0;", substr($bulk, $refusal, 300));
        // It, and the check for a form without the marker, come before anything acts on the post
        $first_post = strpos($bulk, "if (\$_SERVER['REQUEST_METHOD'] == 'POST' && \$is_submitted === 1) {");
        $this->assertLessThan($first_post, $refusal);
        $this->assertLessThan($first_post, strpos($bulk, 'if ($links_available && $bulk_completed && !isset($_POST[DomainMOD\DomainHostingLinks::MARKER])) {'));
        foreach (array("_('The following domains had their Hosting Services changed')", "_('Hosting Services Changed')",
                     "_('Change Hosting Services')", "_('Add a Hosting Service')", "_('Remove a Hosting Service')",
                     "_('Hosting Service Added')", "_('Hosting Service Removed')") as $text) {
            $this->assertStringContainsString($text, $bulk);
        }
        $this->assertStringNotContainsString('Change Hosting Provider', $bulk);
        $this->assertStringNotContainsString('Change Hosting Provider', $index);
    }

    // The main footer loads the searchable menus' script after Tom Select, through assetUrl(), and the script copies
    // a field error's attributes to Tom Select's box
    public function testTheSearchableMenuWorksOnEveryPage()
    {
        $footer = file_get_contents(DIR_ROOT . '/_includes/layout/footer.inc.php');
        $tom = strpos($footer, "assetUrl(WEBROOT_THEME . '/plugins/tom-select/js/tom-select.complete.min.js')");
        $script = strpos($footer, "assetUrl('js/search-select.js')");
        $this->assertNotFalse($tom);
        $this->assertNotFalse($script);
        $this->assertLessThan($script, $tom);
        $js = file_get_contents(DIR_ROOT . '/js/search-select.js');
        $this->assertStringContainsString("['aria-invalid', 'aria-describedby'].forEach(function (attribute) {", $js);
        $this->assertStringContainsString('tom_select.control_input.setAttribute(attribute, select.getAttribute(attribute));', $js);
    }

    // The menu: optional (no required mark), searchable, "None" first, then the services as given
    public function testTheServiceMenuStartsWithNone()
    {
        $html = (new Form())->showHostingServiceMenu('new_service_id', 9, array(4 => 'Shared (Acme, Greg, greg)',
            9 => 'VPS (Acme, Greg, greg)'));
        $this->assertStringContainsString('domainmod-search-select', $html);
        $this->assertStringContainsString('Hosting Service', $html);
        $this->assertStringNotContainsString('*', strip_tags($html));
        $this->assertSame(3, preg_match_all('/<option value="(\d+)"[^>]*?( selected)?>([^<]*)<\/option>/', $html, $options));
        $this->assertSame(array('0', '4', '9'), $options[1]);
        $this->assertSame(array('None', 'Shared (Acme, Greg, greg)', 'VPS (Acme, Greg, greg)'), $options[3]);
        $this->assertSame(array('', '', ' selected'), $options[2]);
    }

    // The CSV importer still takes the hosting provider columns, so older files import, but creates no provider
    public function testTheCsvImporterIgnoresTheProviderColumns()
    {
        $csv = file_get_contents(DIR_ROOT . '/classes/DomainMOD/Csv.php');
        $this->assertStringNotContainsString('$row[16]', $csv);
        $this->assertStringNotContainsString('$row[17]', $csv);
        $this->assertStringNotContainsString('$row[18]', $csv);
        $this->assertStringContainsString('$registrar = $this->storedText($row[19]);', $csv);
        $add = file_get_contents(DIR_ROOT . '/classes/DomainMOD/DomainAdd.php');
        foreach (array('createHost(', 'checkForHostByName(', 'getHostId(', 'hosting_provider', '$host_id') as $text) {
            $this->assertStringNotContainsString($text, $add, $text);
        }
        $parameters = array_map(function ($parameter) {
            return $parameter->getName();
        }, (new \ReflectionMethod(\DomainMOD\Domain::class, 'addDomain'))->getParameters());
        $this->assertNotContains('hosting_id', $parameters);
        $this->assertSame(18, count($parameters));
        // The template keeps its shape, with the fifteen domain investing columns after the 64 (from 5.01.0)
        $sample = file(DIR_ROOT . '/import-template-sample.csv');
        $this->assertNotFalse($sample);
        $this->assertSame(\DomainMOD\Csv::WIDE_COLUMNS, count(str_getcsv($sample[0], ',', '"', '')));
        $this->assertSame(79, \DomainMOD\Csv::WIDE_COLUMNS);
    }

    // The service delete's unlink changes only the given domains that still have that service
    public function testClearHostingServiceUnlinksOnlyTheGivenDomains()
    {
        $pdo = new \DomainMOD\Tests\Support\RecordingPdo();
        $domain = \DomainMOD\Tests\Support\Instance::withoutConstructor(\DomainMOD\Domain::class);
        $domain->deeb = (object) array('cnxx' => $pdo);
        $domain->time = new class {
            public function stamp() { return '2026-11-21 10:00:00'; }
        };

        $this->assertSame(0, $domain->clearHostingService(array(), 4));
        $this->assertSame(0, $domain->clearHostingService(array(1, 2), 0));
        $this->assertSame(array(), $pdo->log);

        $domain->clearHostingService(array('3', 1, 3), 4);
        $this->assertCount(1, $pdo->log);
        $sql = preg_replace('/\s+/', ' ', $pdo->log[0]['sql']);
        $this->assertStringContainsString('UPDATE domains SET service_id = 0, update_time = :update_time WHERE id IN (3,1) AND service_id = :service_id', $sql);
        $this->assertSame(4, $pdo->log[0]['params']['service_id']);
    }
} //@formatter:on
