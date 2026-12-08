<?php
/**
 * /tests/Unit/EditPageMissingIdTest.php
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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * Edit Domain and Edit SSL Certificate opened with an ID that doesn't exist (5.01.0 small fixes): before, each drew an
 * empty form, and its custom fields section warned "Attempt to read property ... on bool" for every field. Now each
 * goes back to its list with the "no longer exists" message its Delete already uses, before any of the page is drawn,
 * and a record without a custom field data row shows its custom fields blank. Checked in the page source, since the
 * pages are scripts (the crawl and a Docker probe of every edit page with -1 and an unused ID cover them running).
 *
 * The other edit pages that drew an empty form for a missing ID (5.01.0 small fixes 3) now do the same: Edit User,
 * whose read joins the user's settings, checks the user's row the same way, and the rest, whose read is of the
 * record's own row, go back to the list when that read finds nothing. Every edit page is listed here, so a new one has
 * to say how it handles a missing ID.
 */
class EditPageMissingIdTest extends TestCase
{
    private function source($page)
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $page);
    }

    public static function pages()
    {
        return array(
            'Edit Domain' => array('domains/edit.php', 'SELECT id FROM domains WHERE id = :did', "_('That domain no longer exists.')",
                'header("Location: ../domains/index.php");', '$domain_exists'),
            'Edit SSL Certificate' => array('ssl/edit.php', 'SELECT id FROM ssl_certs WHERE id = :sslcid',
                "_('That SSL certificate no longer exists.')", 'header("Location: index.php");', '$cert_exists'),
            'Edit User' => array('admin/users/edit.php', 'SELECT id FROM users WHERE id = :user_id', "_('That user no longer exists.')",
                'header("Location: index.php");', '$user_exists'),
        );
    }

    /*
     * The pages whose GET read is of the record's own row, so finding nothing means it doesn't exist: the read's WHERE
     * line, the message, and where it goes
     */
    public static function singleReadPages()
    {
        return array(
            'Edit DW Server' => array('admin/dw/edit-server.php', 'WHERE id = :dwsid");', "_('That server no longer exists.')", 'header("Location: servers.php");'),
            'Edit Owner' => array('assets/edit/account-owner.php', 'WHERE id = :oid");', "_('That owner no longer exists.')", 'header("Location: ../account-owners.php");'),
            'Edit Category' => array('assets/edit/category.php', 'WHERE id = :pcid");', "_('That category no longer exists.')", 'header("Location: ../categories.php");'),
            'Edit DNS Profile' => array('assets/edit/dns.php', 'WHERE id = :dnsid");', "_('That DNS profile no longer exists.')", 'header("Location: ../dns.php");'),
            'Edit Hosting Account' => array('assets/edit/hosting-provider-account.php', 'WHERE id = :hpaid");',
                "_('That hosting account no longer exists.')", 'header("Location: ../hosting-accounts.php");'),
            'Edit Service Type' => array('assets/edit/hosting-type.php', 'WHERE id = :htid");', "_('That service type no longer exists.')",
                'header("Location: ../hosting-types.php");'),
            'Edit Hosting Provider' => array('assets/edit/host.php', 'WHERE id = :whid");', "_('That hosting provider no longer exists.')",
                'header("Location: ../hosting.php");'),
            'Edit IP Address' => array('assets/edit/ip-address.php', 'WHERE id = :ipid");', "_('That IP address no longer exists.')",
                'header("Location: ../ip-addresses.php");'),
            'Edit Marketplace' => array('assets/edit/marketplace.php', 'WHERE id = :mpid");', "_('That marketplace no longer exists.')",
                'header("Location: ../marketplaces.php");'),
            'Edit Registrar Account' => array('assets/edit/registrar-account.php', 'WHERE ra.id = :raid");',
                "_('That registrar account no longer exists.')", 'header("Location: ../registrar-accounts.php");'),
            'Edit Registrar' => array('assets/edit/registrar.php', 'WHERE id = :rid");', "_('That registrar no longer exists.')",
                'header("Location: ../registrars.php");'),
            'Edit SSL Provider Account' => array('assets/edit/ssl-provider-account.php', 'WHERE id = :sslpaid");',
                "_('That SSL provider account no longer exists.')", 'header("Location: ../ssl-accounts.php");'),
            'Edit SSL Provider' => array('assets/edit/ssl-provider.php', 'WHERE id = :sslpid");', "_('That SSL provider no longer exists.')",
                'header("Location: ../ssl-providers.php");'),
            'Edit SSL Type' => array('assets/edit/ssl-type.php', 'WHERE id = :ssltid");', "_('That SSL type no longer exists.')",
                'header("Location: ../ssl-types.php");'),
        );
    }

    /*
     * The edit pages that already handled a missing ID before these fixes, each with the message it uses (shown on the
     * page, or added before it goes back to its list)
     */
    public static function earlierPages()
    {
        return array(
            'admin/domain-fields/edit.php' => "_('That custom field no longer exists.')",
            'admin/hosting-fields/edit.php' => "_('That custom field no longer exists.')",
            'admin/ssl-fields/edit.php' => "_('That custom field no longer exists.')",
            'admin/notifications/edit.php' => "_('That notification channel no longer exists.')",
            'settings/notifications/edit.php' => "_('That notification channel no longer exists.')",
            'assets/edit/hosting-fee.php' => "_('That fee no longer exists.')",
            'assets/edit/registrar-fee.php' => "_('That fee no longer exists.')",
            'assets/edit/ssl-provider-fee.php' => "_('That fee no longer exists.')",
            'hosting/edit.php' => "_('That hosting service no longer exists.')",
            'segments/edit.php' => "_('That segment no longer exists.')",
            'subdomains/edit.php' => "_('That subdomain no longer exists.')",
            'watch/edit.php' => "_('That watched domain no longer exists.')",
            'queue/edit/index.php' => "_(\"That queue domain can't be fixed.",
        );
    }

    #[DataProvider('pages')]
    public function testAMissingIdGoesBackToTheListBeforeThePageIsDrawn($page, $exists_sql, $message, $redirect, $exists)
    {
        $source = $this->source($page);
        $check = strpos($source, $exists_sql);
        $this->assertNotFalse($check, 'the page checks that the record exists');
        // In the GET branch, once the record's own read found nothing
        $load = strrpos(substr($source, 0, $check), '$result = $stmt->fetch();');
        $this->assertNotFalse($load);
        $this->assertStringContainsString("    } else {\n", substr($source, $load, $check - $load));
        // Only when the read found no row, the message is added and the page goes back to the list
        $this->assertStringContainsString($exists_sql . "\");\n", $source);
        $after = substr($source, $check, 700);
        $this->assertStringContainsString("        " . $exists . " = \$stmt->fetchColumn() !== false;\n        \$stmt->closeCursor();\n\n"
            . "        if (!" . $exists . ") {\n\n            \$_SESSION['s_message_danger'] = (\$_SESSION['s_message_danger'] ?? '') . "
            . $message . " . '<BR>';\n            " . $redirect . "\n            exit;\n\n        }\n", $after);
        $this->assertLessThan(strpos($source, "require_once DIR_INC . '/doctype.inc.php';"), $check, 'before any output');
    }

    public static function customFieldPages()
    {
        return array_slice(self::pages(), 0, 2, true);
    }

    #[DataProvider('customFieldPages')]
    public function testTheCustomFieldsReadNothingFromAMissingRow($page)
    {
        $source = $this->source($page);
        $this->assertStringContainsString('$field_data = $result_data ? $result_data->{$row->field_name} : \'\';', $source);
        $this->assertStringNotContainsString('$field_data = $result_data->{$row->field_name};', $source);
    }

    #[DataProvider('singleReadPages')]
    public function testASingleReadPageGoesBackToTheListWhenItsReadFindsNothing($page, $where, $message, $redirect)
    {
        $source = $this->source($page);
        $doctype = strpos($source, "require_once DIR_INC . '/doctype.inc.php';");
        $this->assertNotFalse($doctype);
        // The message and the way back, before any output
        $back = "        \$_SESSION['s_message_danger'] = (\$_SESSION['s_message_danger'] ?? '') . " . $message . " . '<BR>';\n        "
            . $redirect . "\n        exit;\n\n    }\n";
        $missing = strpos($source, $back);
        $this->assertNotFalse($missing, 'the page goes back to the list with the message');
        $this->assertLessThan($doctype, $missing, 'before any output');
        // In the else of the GET read of the record's row (the last read before it)
        $read = strrpos(substr($source, 0, $missing), $where);
        $this->assertNotFalse($read, 'the page reads the record');
        $fetch = strpos($source, "\n    \$result = \$stmt->fetch();\n", $read);
        $if = strpos($source, "\n    if (\$result) {\n", $read);
        $else = strpos($source, "\n    } else {\n", $read);
        $this->assertNotFalse($fetch);
        $this->assertNotFalse($if);
        $this->assertNotFalse($else);
        $this->assertTrue($fetch < $if && $if < $else && $else < $missing);
        // It looks up the ID from the link, not a posted one
        preg_match('/:(\w+)"\);$/', $where, $placeholder);
        $this->assertStringContainsString("\$stmt->bindValue('" . $placeholder[1] . "', \$" . $placeholder[1] . ", PDO::PARAM_INT);",
            substr($source, $read, $fetch - $read));
        // The read is in the branch that isn't a save: the top-level if before it is the POST one, and the read follows
        // its else
        $top = strrpos(substr($source, 0, $read), "\nif (");
        $this->assertNotFalse($top);
        $this->assertStringContainsString("\$_SERVER['REQUEST_METHOD'] == 'POST'", substr($source, $top, strpos($source, "\n", $top + 1) - $top));
        $this->assertMatchesRegularExpression('/\n\} (else|elseif \(\$available\)) \{\n/', substr($source, $top, $read - $top));
        // The else is the read's own (no block of the same depth closes in between), with nothing else in it
        $this->assertStringNotContainsString("\n    }\n", substr($source, $if + 1, $else - $if));
        $this->assertStringNotContainsString("\n    }\n", substr($source, $else + 1, $missing - $else));
    }

    public function testTheRegistrarAccountEndsItsSnapshotBeforeGoingBack()
    {
        $source = $this->source('assets/edit/registrar-account.php');
        $this->assertStringContainsString("        if (\$draw_snapshot) \$pdo->exec(\"COMMIT\");\n        \$_SESSION['s_message_danger'] = (\$_SESSION['s_message_danger'] ?? '') . _('That registrar account no longer exists.')", $source);
    }

    public function testEveryEditPageHandlesAMissingId()
    {
        $root = dirname(__DIR__, 2);
        $pages = array_merge(glob($root . '/*/edit.php'), glob($root . '/*/*/edit.php'), glob($root . '/assets/edit/*.php'),
            glob($root . '/admin/dw/edit-*.php'), glob($root . '/queue/edit/*.php'));
        $pages = array_map(fn($p) => substr($p, strlen($root) + 1), $pages);
        $pages = array_values(array_unique(array_diff($pages, array('assets/edit/index.php'))));
        sort($pages);
        $this->assertGreaterThanOrEqual(30, count($pages));
        $known = array_merge(array_column(self::pages(), 0), array_column(self::singleReadPages(), 0), array_keys(self::earlierPages()));
        foreach ($pages as $page) {
            $this->assertContains($page, $known, $page . ' has to say how it handles a missing ID');
        }
        foreach (self::earlierPages() as $page => $message) {
            $this->assertStringContainsString($message, $this->source($page), $page);
        }
    }

} //@formatter:on
