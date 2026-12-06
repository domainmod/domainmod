<?php
/**
 * /tests/Unit/FeeDeleteTest.php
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

use DomainMOD\FeeNotes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * The Danger Zones on Edit Registrar Fee and Edit SSL Provider Fee (FEE-CLEANUP-PLAN.local.md). Until 5.01.0 the daily
 * System Cleanup deleted every domain and SSL fee nothing used, so a fee entered before its first domain or certificate
 * was gone the next morning. Now a fee stays until someone deletes it from its own edit page, which refuses while any
 * item uses it. The delete is posted (never a link), checked against the page's own address, counted without locks
 * first, then done under the fee-change lock with the fee's row locked before its items, and recorded. These tests read
 * the page source, since the pages aren't classes. Each rule is a check that returns what's wrong, so a copy of a page
 * with an old mistake put back can be shown to fail it.
 */
class FeeDeleteTest extends TestCase
{
    // Each page, its fee table, its items' table, its history type and action, its group columns and the variables the
    // page holds them in, its refusal's section, and its fee list
    public static function pages()
    {
        return array(
            'edit registrar fee' => array('assets/edit/registrar-fee.php', 'fees', 'domains', 'dom_fee', 'registrar_fee_delete',
                array('registrar_id' => 'rid', 'tld' => 'new_tld'), 'domain', '../registrar-fees.php?rid='),
            'edit SSL provider fee' => array('assets/edit/ssl-provider-fee.php', 'ssl_fees', 'ssl_certs', 'ssl_fee', 'ssl_fee_delete',
                array('ssl_provider_id' => 'sslpid', 'type_id' => 'new_type_id'), 'ssl', '../ssl-provider-fees.php?sslpid='),
        );
    }

    #[DataProvider('pages')]
    public function testThePageFollowsEveryRule($page, $fee_table, $item_table, $history_type, $action, $keys, $section, $list)
    {
        $this->assertSame(array(), self::problems(self::source($page), $page, $fee_table, $item_table, $history_type, $action,
            $keys, $section, $list));
    }

    // A copy of each page with an old mistake put back fails the rule it breaks
    #[DataProvider('pages')]
    public function testTheRulesRefuseTheOldMistakes($page, $fee_table, $item_table, $history_type, $action, $keys, $section, $list)
    {
        $source = self::source($page);
        $mistakes = array(
            // the delete read from the address, so following a link deletes
            'del from the request' => array("\$del = DomainMOD\\Form::postedAction('del') ? 1 : 0;", "\$del = (int) (\$_GET['del'] ?? 0);"),
            // a refusal sent to the Referer
            'Referer address' => array('$csrf->check($edit_page);', "\$csrf->check(\$_SERVER['HTTP_REFERER'] ?? '');"),
            // no count before the transaction, so a fee in use is locked before it's refused
            'plain count' => array("FROM " . $item_table . "\n        WHERE fee_id = :fee_id\");", "FROM " . $item_table . "\n        WHERE fee_id = :fee_id LIMIT 0\");"),
            // the locked count by a named index, which an upgraded install may not have
            'forced index' => array("FROM " . $item_table . "\n                    WHERE fee_id = :fee_id\n                    LOCK IN SHARE MODE",
                "FROM " . $item_table . " FORCE INDEX (fee_id)\n                    WHERE fee_id = :fee_id\n                    LOCK IN SHARE MODE"),
            // the fee's keys locked but never compared
            'keys unchecked' => array('} elseif ((string) $locked_fee->', '} elseif (false && (string) $locked_fee->'),
            // a lock it can't get turned into a redirect on its own
            'restore lock caught' => array("\n        } catch (Exception \$e) {", "\n        } catch (DomainMOD\\RestoreLockException \$e) { \$outcome = 'busy'; } catch (Exception \$e) {"),
            // the error number read from getCode(), which holds the SQLSTATE
            'getCode' => array('in_array((int) ($e->errorInfo[1] ?? 0), array(1205, 1213), true)', 'in_array((int) $e->getCode(), array(1205, 1213), true)'),
            // a deadlock that picked this request rethrown rather than shown as busy
            'no deadlock' => array('array(1205, 1213), true)', 'array(1205), true)'),
            // the lock errors' guard turned around, so a lock timeout or deadlock is rethrown
            'not a PDOException' => array('if ($e instanceof PDOException && in_array(', 'if (!$e instanceof PDOException && in_array('),
            // a row lock timeout or deadlock rethrown rather than shown as busy
            'busy rethrown' => array("array(1205, 1213), true)) {\n\n                \$outcome = 'busy';", "array(1205, 1213), true)) {\n\n                throw \$e;"),
            // the locked count read but never acted on, so an item that took the fee meanwhile is left on a deleted fee
            'locked count ignored' => array("                if (\$history_refused !== '') {", "                if (false && \$history_refused !== '') {"),
            // the action kept after the transaction ends
            'no finally' => array('$history_op = null;', '$history_op_kept = true;'),
            // the delete through the Danger Zone's address
            'del in the address' => array("'&fee_id=' . \$fee_id, _('Delete this fee')", "'&fee_id=' . \$fee_id . '&del=1', _('Delete this fee')"),
        );
        foreach ($mistakes as $name => $change) {
            $this->assertSame(1, substr_count($source, $change[0]), $name);
            $copy = str_replace($change[0], $change[1], $source);
            $this->assertNotSame(array(), self::problems($copy, $page, $fee_table, $item_table, $history_type, $action, $keys,
                $section, $list), $name);
        }

        // the delete before the count, and the count after the commit
        $delete = "\$history_op->deleting('" . $history_type . "', array(\$fee_id));";
        $count = "\$history_refused = DomainMOD\\FeeNotes::deleteRefusal('" . $section . "', \$stmt->fetchColumn());\n                \$stmt->closeCursor();";
        $this->assertSame(1, substr_count($source, $count));
        $copy = str_replace(array($delete, $count), array('#DELETE#', '#COUNT#'), $source);
        $copy = str_replace(array('#DELETE#', '#COUNT#'), array($count, $delete), $copy);
        $this->assertNotSame(array(), self::problems($copy, $page, $fee_table, $item_table, $history_type, $action, $keys,
            $section, $list), 'count after the delete');
    }

    public function testADeleteIsRefusedWhileAnyItemUsesTheFee()
    {
        $this->assertSame('', FeeNotes::deleteRefusal('domain', 0));
        $this->assertSame('', FeeNotes::deleteRefusal('ssl', '0'));
        $this->assertSame("1 domain uses this fee, so it can't be deleted.", FeeNotes::deleteRefusal('domain', 1));
        $this->assertSame("1,234 domains use this fee, so it can't be deleted.", FeeNotes::deleteRefusal('domain', '1234'));
        $this->assertSame("1 SSL certificate uses this fee, so it can't be deleted.", FeeNotes::deleteRefusal('ssl', 1));
        $this->assertSame("1,234 SSL certificates use this fee, so it can't be deleted.", FeeNotes::deleteRefusal('ssl', 1234));
    }

    // Each delete is listed in the Change History with its own label, as a hosting fee delete is
    public function testEachDeleteHasAnActionLabel()
    {
        $source = file_get_contents(DIR_ROOT . '/classes/DomainMOD/ChangeHistoryListColumns.php');
        foreach (array('registrar_fee_delete', 'ssl_fee_delete', 'hosting_fee_delete') as $action) {
            $this->assertStringContainsString("'" . $action . "' => _('Fee Deleted'),", $source, $action);
        }
    }

    /*
     * What's wrong with a fee edit page's delete, as a list of the rules it breaks (empty when it follows them all)
     */
    private static function problems($source, $page, $fee_table, $item_table, $history_type, $action, array $keys, $section, $list)
    {
        $problems = array();
        $file = basename($page);

        // 1. The delete is read from the post alone
        if (substr_count($source, "\$del = DomainMOD\\Form::postedAction('del') ? 1 : 0;") !== 1) $problems[] = 'del is not read with postedAction()';
        if (preg_match('/\$_(GET|REQUEST)\[\s*[\'"]del[\'"]\s*\]/', $source)) $problems[] = 'del is read from the address';
        if (strpos($source, 'HTTP_REFERER') !== false) $problems[] = 'a refusal goes to the Referer';
        if (strpos($source, "\$system->readOnlyCheck(WEB_ROOT . '/assets/edit/" . $file . "?fee_id=' . \$fee_id);") === false) {
            $problems[] = "the read-only guard doesn't use the page's own address";
        }

        // 2. One branch, after the fee's lookup and before anything that saves
        if (preg_match_all('/^if \(\$del === 1\) \{$/m', $source, $branches, PREG_OFFSET_CAPTURE) !== 1) return array_merge($problems, array('no single delete branch'));
        $start = $branches[0][0][1];
        $end = self::blockEnd($source, $start + strlen($branches[0][0][0]) - 1);
        if ($end === null) return array_merge($problems, array('the branch never closes'));
        $branch = substr($source, $start, $end + 1 - $start);
        $lookup = strpos($source, 'if (!$fee_row) {');
        $label = strpos($source, '$fee_label = ');
        $fee_error = strpos($source, '->feeError(');
        $save = strpos($source, '$pdo->beginTransaction();', $end);
        if ($lookup === false || $lookup > $start) $problems[] = 'the branch comes before the fee is looked up';
        if ($label === false || $label > $start) $problems[] = 'the label is made after the branch';
        foreach ($keys as $variable) {
            if (!preg_match('/^\$' . $variable . ' = /m', substr($source, 0, $start))) $problems[] = '$' . $variable . ' is set after the branch';
        }
        if ($fee_error === false || $fee_error < $end || $save === false) $problems[] = 'the branch comes after the save starts';

        // 3. Its checks use the page's own address
        $edit_page = "\$edit_page = WEB_ROOT . '/assets/edit/" . $file . '?';
        $at = array(
            'edit page' => strpos($branch, $edit_page),
            'csrf' => strpos($branch, "\$csrf = new DomainMOD\\Csrf();\n    \$csrf->check(\$edit_page);"),
            'read only' => strpos($branch, '$system->readOnlyCheck($edit_page);'),
        );

        // 4. The steps, in order: the plain count before the transaction, then the action, the fee-change lock, the
        //    fee row's lock, the locked count, the delete row, the delete, finish(), and the commit
        $plain = '/SELECT COUNT\(\*\)\s+FROM ' . $item_table . '\s+WHERE fee_id = :fee_id"\);/';
        $at['plain count'] = preg_match($plain, $branch, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : false;
        $at['plain refusal'] = strpos($branch, "\$history_refused = DomainMOD\\FeeNotes::deleteRefusal('" . $section . "', \$stmt->fetchColumn());");
        $at['transaction'] = strpos($branch, '$pdo->beginTransaction();');
        $at['start'] = strpos($branch, "'" . $action . "', DomainMOD\\ChangeHistory::feeNote(");
        $at['named lock'] = strpos($branch, "\$history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));");
        $row = '/SELECT ' . implode(', ', array_keys($keys)) . '\s+FROM ' . $fee_table . '\s+WHERE id = :fee_id\s+FOR UPDATE"\);/';
        $at['fee row'] = preg_match($row, $branch, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : false;
        $locked = '/SELECT COUNT\(\*\)\s+FROM ' . $item_table . '\s+WHERE fee_id = :fee_id\s+LOCK IN SHARE MODE"\);/';
        $at['locked count'] = preg_match($locked, $branch, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : false;
        $at['locked refusal'] = $at['locked count'] === false ? false : strpos($branch, "\$history_refused = DomainMOD\\FeeNotes::deleteRefusal('" . $section . "', \$stmt->fetchColumn());", $at['locked count']);
        $at['delete row'] = strpos($branch, "\$history_op->deleting('" . $history_type . "', array(\$fee_id));");
        $at['delete'] = preg_match('/DELETE FROM ' . $fee_table . '\s+WHERE id = :fee_id"\);/', $branch, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : false;
        $at['finish'] = strpos($branch, '$history_op->finish();');
        $at['commit'] = strpos($branch, '$pdo->commit();');
        $last = -1;
        foreach ($at as $step => $offset) {
            if ($offset === false) {
                $problems[] = 'no ' . $step;
                continue;
            }
            if ($offset <= $last) $problems[] = $step . ' is out of order';
            $last = max($last, $offset);
        }
        if (preg_match('/FORCE INDEX/i', $branch)) $problems[] = 'a count names its index';
        if (strpos($branch, 'captureCosts(') !== false) $problems[] = 'costs are captured for a fee nothing uses';
        if (substr_count($branch, '$pdo->commit();') !== 1) $problems[] = 'more than one commit';

        // 5. Every outcome that ends the transaction early rolls it back first, and changed keys are refused as busy
        foreach (array('gone', 'busy', 'refused') as $outcome) {
            if (!preg_match('/if \(\$pdo->InTransaction\(\)\) \$pdo->rollback\(\);\s+\$outcome = \'' . $outcome . '\';/', $branch)) {
                $problems[] = "the $outcome outcome doesn't roll back first";
            }
        }
        $compare = array();
        foreach ($keys as $column => $variable) $compare[] = '(string) $locked_fee->' . $column . ' !== (string) $' . $variable;
        $keys_at = strpos($branch, '} elseif (' . implode(' || ', $compare) . ') {');
        $busy_at = $keys_at === false ? false : strpos($branch, "\$outcome = 'busy';", $keys_at);
        if ($keys_at === false || $busy_at === false || ($at['fee row'] !== false && $keys_at < $at['fee row'])) $problems[] = "the locked fee's keys aren't compared";
        // The locked count's refusal decides whether the delete runs: it's checked between the count and the delete row
        $refuse = '/\G\s+\$stmt->closeCursor\(\);\s+if \(\$history_refused !== \'\'\) \{\s+if \(\$pdo->InTransaction\(\)\) \$pdo->rollback\(\);\s+\$outcome = \'refused\';\s+\} else \{\s+(\/\/[^\n]*\s+)?\$history_op->deleting\(/';
        $after = $at['locked refusal'] === false ? false : strpos($branch, ';', $at['locked refusal']);
        if ($after === false || !preg_match($refuse, $branch, $m, 0, $after + 1)) $problems[] = "the locked count doesn't decide the delete";

        // 6. The catch rolls back, treats a row lock timeout or a deadlock as busy, and rethrows anything else, a lock it couldn't
        //    get included (to the shared 503 page), and the action goes in a finally
        if (substr_count($branch, 'catch (') !== 1 || !preg_match('/\} catch \(Exception \$e\) \{\s+if \(\$pdo->InTransaction\(\)\) \$pdo->rollback\(\);/', $branch)) {
            $problems[] = "the catch doesn't roll back first";
        }
        if (strpos($branch, 'RestoreLockException') !== false) $problems[] = 'a lock it can\'t get is caught on its own';
        if (strpos($branch, 'if ($e instanceof PDOException && in_array((int) ($e->errorInfo[1] ?? 0), array(1205, 1213), true)) {') === false) {
            $problems[] = 'a row lock timeout or deadlock is not read from errorInfo';
        }
        if (!preg_match('/array\(1205, 1213\), true\)\) \{\s+\$outcome = \'busy\';\s+\} else \{/', $branch)) {
            $problems[] = "a row lock timeout or deadlock isn't shown as busy";
        }
        if (strpos($branch, 'getCode()') !== false) $problems[] = 'an error number is read from getCode()';
        if (strpos($branch, 'throw $e;') === false) $problems[] = "the catch doesn't rethrow";
        if (!preg_match('/\} finally \{\s+(\/\/[^\n]*\s+)?\$history_op = null;\s+\}/', $branch)) $problems[] = 'the action is not let go of in a finally';

        // 7. Every exit is a redirect, and the branch ends with one back to the page
        preg_match_all('/header\([^;]*\);\s*(\S+)/', $branch, $exits);
        foreach ($exits[1] as $next) if ($next !== 'exit;') $problems[] = 'a redirect without exit';
        if (count($exits[1]) !== 4) $problems[] = 'not one redirect per outcome';
        if (!preg_match('/    header\(\'Location: \' \. \$edit_page\);\n    exit;\n\n\}$/', $branch)) $problems[] = "the branch doesn't end with a redirect to the page";
        if (strpos($branch, 'header("Location: ' . $list . '" . $') === false) $problems[] = 'no redirect to the fee list';

        // 8. The Danger Zone posts the fee's id, with no del= in its address
        if (preg_match_all('/->dangerZone\([^;]*;/s', $source, $calls) !== 1) {
            $problems[] = 'no single Danger Zone';
        } else {
            if (strpos($calls[0][0], 'del=') !== false) $problems[] = 'the Danger Zone links to the delete';
            if (strpos($calls[0][0], "array('fee_id' => (string) \$fee_id)") === false) $problems[] = "the Danger Zone doesn't post the fee's id";
            if (strpos($calls[0][0], "'" . $file . '?') === false) $problems[] = "the Danger Zone doesn't post to the page";
        }

        return $problems;
    }

    // The offset of the brace that closes the block opened at the offset, counting only the code's braces
    private static function blockEnd($source, $open)
    {
        $depth = 0;
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->pos < $open) continue;
            if (in_array($token->id, array(ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true)) $depth++;
            if ($token->id === ord('}') && --$depth === 0) return $token->pos;
        }
        return null;
    }

    // The page's source with each comment blanked out (its line breaks kept), so code that's commented out doesn't count
    private static function source($page)
    {
        $source = file_get_contents(DIR_ROOT . '/' . $page);
        if ($source === false) self::fail('Unable to read ' . $page);
        $code = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            $code .= $token->is(array(T_COMMENT, T_DOC_COMMENT)) ? preg_replace('/[^\n]/', ' ', $token->text) : $token->text;
        }
        return $code;
    }

} //@formatter:on
