<?php
/**
 * /tests/Unit/NoGetActionsTest.php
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

use DomainMOD\Csrf;
use PHPUnit\Framework\TestCase;

/*
 * Following a link never runs an action (5.01.0): every action that changes data, settings, or files, or calls an
 * outside service, is a POST with the session's token, and its handler refuses a GET. A link prefetcher, a crawler, or
 * an old bookmark can then never delete anything or run a task. This scans the app's own code for the ways an action
 * used to be built as a link. It can't see a new GET that changes something without any of them, which the crawl
 * check at each release's [I] catches instead.
 */
class NoGetActionsTest extends TestCase
{
    // The pages that are both a page and an action's handler, whose actions are found by their parameters (rule 3)
    const PAGE_HANDLERS = array('queue/index.php', 'queue/ssl/index.php', 'checks.php', 'debug/on/index.php',
        'debug/off/index.php');

    // Every action handler that refuses a GET with Csrf::checkPost(), so one that loses its check fails here instead of
    // dropping out of the scans below (a new handler is added to the list)
    const HANDLERS = array('admin/dw/rebuild.php', 'admin/for-sale-publish/publish.php', 'admin/for-sale-publish/test.php',
        'admin/info/remote-ip.php', 'admin/maintenance/clear-log.php',
        'admin/maintenance/clear-queue-processing.php', 'admin/maintenance/clear-queues.php',
        'admin/maintenance/encrypt-credentials.php', 'admin/maintenance/use-key-again.php',
        'admin/notifications/send-test.php', 'admin/scheduler/run.php',
        'admin/scheduler/update.php', 'admin/tools/send-test-email.php', 'admin/users/reset-password.php',
        'admin/users/reset-two-factor.php', 'admin/users/unlock.php', 'install/go.php',
        'maintenance/update-conversions.php', 'maintenance/update-domain-fees.php', 'maintenance/update-hosting-fees.php',
        'maintenance/update-ssl-fees.php', 'settings/notifications/send-test.php',
        'settings/toggles/inactive-assets/index.php');

    // The deletes whose refusals each redirect back to the page on their own, so their branch ends with the redirect to
    // their list instead of one back to the page
    const DELETE_ONLY = array('admin/dw/edit-server.php' => "    header(\"Location: servers.php\");\n    exit;\n\n}\n",
        'assets/edit/hosting-fee.php' => "    header(\"Location: ../hosting-fees.php?hosting_id=\" . \$hosting_id);\n    exit;\n\n}\n");

    // The pages where read-only users delete their own things, so in place of the read-only check the delete branch
    // checks, on its locked row, that the item is the user's own (Settings -> Notifications' channels)
    const OWN_ITEMS = array('settings/notifications/edit.php' => '$deleted_channel = $actor_problem === \'\' ? DomainMOD\\Notify::ownedChannel($pdo, $ncid, $owner_id, true) : null;');

    // Where a POST-only page reads its item's id before its delete branch, on its own (the three fee edit pages read
    // fee_id from the form on a POST and from the address on a GET)
    const ID_CHOICES = array('assets/edit/hosting-fee.php' => "if (\$_SERVER['REQUEST_METHOD'] == 'POST') {\n    \$fee_id = ",
        'assets/edit/registrar-fee.php' => "if (\$_SERVER['REQUEST_METHOD'] == 'POST') {\n    \$fee_id = ",
        'assets/edit/ssl-provider-fee.php' => "if (\$_SERVER['REQUEST_METHOD'] == 'POST') {\n    \$fee_id = ");

    private static function root()
    {
        return dirname(__DIR__, 2);
    }

    private static function source($path)
    {
        return file_get_contents(self::root() . '/' . $path);
    }

    // The app's own PHP and JS files, by path from the app's root
    private static function appFiles($extensions = array('php', 'js'))
    {
        $root = self::root();
        $found = array();
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            // Local scratch files for trying out classes by hand, which git ignores (as in BackupDownloadTest)
            if (in_array($path, array('modules/test.php', 'test.php'), true)) continue;
            if (preg_match('#^(vendor|theme|tests|\.data|\.git|locales|node_modules)/#', $path)) continue;
            if (!in_array(pathinfo($path, PATHINFO_EXTENSION), $extensions, true)) continue;
            $found[] = $path;
        }
        sort($found);
        return $found;
    }

    // The action handlers: every file that refuses a GET with Csrf::checkPost()
    private static function handlers()
    {
        $found = array();
        foreach (self::appFiles(array('php')) as $path) {
            // (logout.php is checked on its own, in testSignOutIsAPostForEverySession(), since DomainMOD's own redirects
            // still end a session there)
            if ($path !== 'classes/DomainMOD/Csrf.php' && $path !== 'logout.php' && strpos(self::source($path), '->checkPost(') !== false) $found[] = $path;
        }
        return $found;
    }

    // The pages that draw a shared Danger Zone
    private static function dangerZonePages()
    {
        $found = array();
        foreach (self::appFiles(array('php')) as $path) {
            if ($path !== 'classes/DomainMOD/Layout.php' && strpos(self::source($path), '->dangerZone(') !== false) $found[] = $path;
        }
        return $found;
    }

    /*
     * An address in $file's code, resolved to a file path from the app's root: PHP echoes (such as $web_root) and the
     * query string are dropped, an address starting with / is from the app's root (after WEB_ROOT), any other is from
     * $file's folder, and a folder is its index.php. Anything that isn't one of the app's own addresses is null.
     */
    private static function resolve($file, $address)
    {
        $address = preg_replace('/<\?php.*?\?>/s', '', $address);
        $address = preg_replace('/[?#].*$/s', '', $address);
        if ($address === '' || preg_match('#^(https?:|mailto:|javascript:|//)#i', $address)) return null;
        if (!preg_match('#^[\w./-]+$#', $address) || (strpos($address, '.php') === false && substr($address, -1) !== '/')) return null;
        $path = $address[0] === '/' ? ltrim($address, '/') : (dirname($file) === '.' ? '' : dirname($file) . '/') . $address;
        if ($path === '' || substr($path, -1) === '/') $path .= 'index.php';
        $parts = array();
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') continue;
            if ($part === '..') { array_pop($parts); continue; }
            $parts[] = $part;
        }
        return implode('/', $parts);
    }

    /*
     * The addresses each link builder in $file names: href and hx-get attributes, linkButton(), a class's own link()
     * (such as FeeNotes'), emptyState(), setPageAddAction(), addPageAddMenuItem(), addPageAction() without a
     * confirmation or a post, and header('Location: ...'). Each is
     * the builder's statement (to its first semicolon), whose string literals are the address's pieces.
     */
    private static function linkTargets($file)
    {
        $source = self::source($file);
        $targets = array();
        foreach (array('/\b(?:href|hx-get)=\\\\?["\']([^"\']*)/', '/\b(?:href|hx-get)=([^\s>"\']+)/') as $pattern) {
            preg_match_all($pattern, $source, $matches);
            foreach ($matches[1] as $address) $targets[] = $address;
        }
        preg_match_all('/(?:->linkButton\(|->link\(|->emptyState\(|->setPageAddAction\(|->addPageAddMenuItem\(|->addPageAction\(|header\(\s*["\']Location:)[^;]*;/s', $source, $calls);
        foreach ($calls[0] as $call) {
            if (strpos($call, 'addPageAction(') !== false && preg_match("/'(confirm|post)'\s*=>/", $call)) continue;
            preg_match_all('/\'([^\'\\\\]*)\'|"([^"\\\\]*)"/', $call, $literals, PREG_SET_ORDER);
            foreach ($literals as $literal) {
                $text = $literal[1] !== '' ? $literal[1] : ($literal[2] ?? '');
                $text = preg_replace('/^Location:\s*/', '', $text);
                $targets[] = $text;
            }
        }
        $resolved = array();
        foreach ($targets as $address) {
            $path = self::resolve($file, $address);
            if ($path !== null) $resolved[$path] = $address;
        }
        return $resolved;
    }

    /*
     * The conditions of the if and elseif blocks around $offset in $source, outermost first (an else adds 'else'),
     * worked out from PHP's own tokens, so a brace or a parenthesis in a string never counts.
     */
    private static function enclosingConditions($source, $offset)
    {
        $tokens = token_get_all($source);
        $position = 0;
        $depth = 0;
        $stack = array(); // each array(condition, the depth its block closes at, or -1 for one statement)
        $pending = null;
        $count = count($tokens);
        for ($i = 0; $i < $count && $position < $offset; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;
            $id = is_array($token) ? $token[0] : null;
            if ($id === T_IF || $id === T_ELSEIF || $id === T_ELSE) {
                $condition = 'else';
                $j = $i + 1;
                $position += strlen($text);
                if ($id !== T_ELSE) {
                    $parens = 0;
                    $condition = '';
                    for (; $j < $count; $j++) {
                        $part = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
                        $position += strlen($part);
                        $condition .= $part;
                        if ($part === '(') $parens++;
                        if ($part === ')' && --$parens === 0) break;
                    }
                    $j++;
                }
                $pending = trim($condition);
                $i = $j - 1;
                continue;
            }
            if ($pending !== null && !(is_array($token) && in_array($id, array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true))) {
                $stack[] = array($pending, $text === '{' ? $depth : -1);
                $pending = null;
            }
            if ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) $depth++;
            if ($text === '}') {
                $depth--;
                while ($stack && end($stack)[1] === $depth) array_pop($stack);
            }
            if ($text === ';') {
                while ($stack && end($stack)[1] === -1) array_pop($stack);
            }
            $position += strlen($text);
        }
        // A one-statement if whose statement starts at $offset
        if ($pending !== null) $stack[] = array($pending, -1);
        return array_map(function ($entry) { return $entry[0]; }, $stack);
    }

    // Whether $condition holds only for a POST: a POST check, a posted action, or a variable set from one
    private static function postOnly($condition)
    {
        return preg_match("/REQUEST_METHOD'\]\s*(\?\?\s*'[A-Z]*'\s*\))?\s*===?\s*'POST'/", $condition) === 1
            || strpos($condition, 'postedAction(') !== false || strpos($condition, '$del === 1') !== false
            || preg_match('/\$really_\w+ === 1/', $condition) === 1 || strpos($condition, "\$upgrade_approved == '1'") !== false;
    }

    // Whether everything after $offset is POST-only: an earlier top-level guard sends anything but a POST away
    private static function afterPostGuard($source, $offset)
    {
        return preg_match("/^if \(\(?\\\$_SERVER\['REQUEST_METHOD'\]( \?\? '')?\)? !==? 'POST'\) \{\n(?:(?!\}).*\n)*?\s*exit;\n\s*\}$/m",
            substr($source, 0, $offset)) === 1;
    }

    // 1. No token in any address, and no way left to put one there
    public function testNoTokenIsEverInAnAddress()
    {
        $found = array();
        foreach (self::appFiles() as $path) {
            $source = self::source($path);
            foreach (array('?csrf_token=', '&csrf_token=', '&amp;csrf_token=', 'htmxTaskLink', 'Csrf())->query(', '$csrf->query(') as $needle) {
                if (strpos($source, $needle) !== false) $found[] = $path . ': ' . $needle;
            }
        }
        $this->assertSame(array(), $found);
        $this->assertFalse(method_exists(Csrf::class, 'query'));
        $this->assertFalse(method_exists(\DomainMOD\Layout::class, 'htmxTaskLink'));
        $this->assertFalse(method_exists(\DomainMOD\Layout::class, 'deleteButton'));
        // A token at the start of a script's POST body is fine
        $this->assertStringContainsString("'csrf_token=' + encodeURIComponent(", self::source('js/colour-mode-save.js'));
    }

    // 2. No link anywhere names an action's handler, apart from each handler's own redirect back to its page
    public function testNoLinkNamesAnActionsHandler()
    {
        $handlers = self::handlers();
        $this->assertSame(self::HANDLERS, $handlers);
        foreach (self::PAGE_HANDLERS as $page) $this->assertNotContains($page, $handlers);

        $found = array();
        foreach (self::appFiles() as $path) {
            foreach (self::linkTargets($path) as $target => $address) {
                if (in_array($target, $handlers, true) && $target !== $path) $found[] = $path . ' -> ' . $address;
            }
        }
        $this->assertSame(array(), $found);
    }

    // Each handler refuses a GET before it does anything: only the page's setup (its includes, helper objects, and the
    // sign-in and administrator checks) comes before its Csrf::checkPost()
    public function testEveryHandlerChecksForAPostBeforeAnythingElse()
    {
        $setup = array('/^require_once (__DIR__|DIR_INC|DIR_ROOT) \. \'[a-z0-9\/._-]+\'$/',
            '/^\$[a-z_]+ = new DomainMOD\\\\[A-Za-z]+\([^()]*\)$/', '/^\$deeb = DomainMOD\\\\Database::getInstance\(\)$/',
            '/^\$timestamp = \$time->stamp\(\)$/', '/^\$system->authCheck\(\)$/',
            '/^\$system->checkAdminUser\(\$_SESSION\[\'s_is_admin\'\] \?\? 0\)$/');
        foreach (self::HANDLERS as $path) {
            $source = self::source($path);
            $code = '';
            foreach (token_get_all(substr($source, 0, strpos($source, '$csrf->checkPost('))) as $token) {
                if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML), true)) continue;
                $code .= is_array($token) ? $token[1] : $token;
            }
            foreach (array_filter(array_map('trim', explode(';', $code))) as $statement) {
                $statement = preg_replace('/\s+/', ' ', $statement);
                $allowed = false;
                foreach ($setup as $pattern) $allowed = $allowed || preg_match($pattern, $statement) === 1;
                $this->assertTrue($allowed, $path . ' runs ' . $statement . ' before its checkPost()');
            }
            // And nothing after it waits for a GET, which never gets that far, however the method is compared (a 'GET'
            // string in the code, not in a comment)
            foreach (token_get_all($source) as $token) {
                if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) $this->assertNotSame('GET', substr($token[1], 1, -1), $path);
            }
        }
    }

    // The scan itself finds an old-style link to a handler, by its resolved path and not its bare file name
    public function testTheLinkScanResolvesPaths()
    {
        $this->assertSame('maintenance/update-conversions.php', self::resolve('classes/DomainMOD/FeeNotes.php', '/maintenance/update-conversions.php?csrf_token=x'));
        $this->assertSame('maintenance/update-conversions.php', self::resolve('_includes/layout/menu-main.inc.php', '<?php echo $web_root; ?>/maintenance/update-conversions.php'));
        $this->assertSame('admin/maintenance/clear-log.php', self::resolve('admin/debug-log/index.php', '../maintenance/clear-log.php'));
        $this->assertSame('settings/toggles/inactive-assets/index.php', self::resolve('assets/categories.php', '/settings/toggles/inactive-assets/'));
        $this->assertSame('queue/index.php', self::resolve('queue/index.php', 'index.php?dell=1&list_id=4'));
        $this->assertNull(self::resolve('queue/index.php', 'https://domainmod.org/'));
        $this->assertNull(self::resolve('queue/index.php', '#top'));
    }

    // 3. The actions on pages that are also their handlers, and the Task Scheduler's change, are read only from a POST
    public function testPageActionsAreNeverReadFromTheAddress()
    {
        $found = array();
        foreach (self::appFiles(array('php')) as $path) {
            if (preg_match('/\$_(GET|REQUEST)\[\s*[\'"]really_/', self::source($path))) $found[] = $path . ': really_*';
        }
        if (preg_match('/\$_(GET|REQUEST)\[\s*[\'"]u[\'"]\s*\]/', self::source('checks.php'))) $found[] = 'checks.php: u';
        if (preg_match('/\$_(GET|REQUEST)\[\s*[\'"]a[\'"]\s*\]/', self::source('admin/scheduler/update.php'))) $found[] = 'admin/scheduler/update.php: a';
        foreach (self::dangerZonePages() as $path) {
            if (preg_match('/\$_(GET|REQUEST)\[\s*[\'"]del[\'"]\s*\]/', self::source($path))) $found[] = $path . ': del';
        }
        // No address carries one either, so a page action that goes back to being a link fails here instead of
        // silently doing nothing
        foreach (self::appFiles() as $path) {
            if (preg_match('/[?&](amp;)?really_[a-z]+=/', self::source($path))) $found[] = $path . ': really_* in an address';
        }
        $this->assertSame(array(), $found);
        $queue = self::source('queue/index.php');
        $this->assertSame(2, substr_count($queue, "'fields' => array('really_clear' => '1')"));
        $this->assertStringContainsString("array('post' => true, 'fields' => array('really_retry' => '1'))", $queue);
        // The SSL queue's first step still reads del from the address, since it only asks the question
        $this->assertStringContainsString("\$_GET['del']", self::source('queue/ssl/index.php'));
    }

    // 4. Every Danger Zone posts its delete, and the page reads it before anything that saves
    public function testEveryDangerZoneDeleteIsPostedAndComesFirst()
    {
        $pages = self::dangerZonePages();
        $this->assertCount(29, $pages);
        foreach ($pages as $path) {
            $source = self::source($path);
            $this->assertStringContainsString("\$del = DomainMOD\\Form::postedAction('del') ? 1 : 0;", $source, $path);
            preg_match_all('/->dangerZone\([^;]*;/s', $source, $calls);
            foreach ($calls[0] as $call) $this->assertStringNotContainsString('del=', $call, $path);

            $this->assertSame(1, preg_match('/^if \([^\n]*\$del === 1\) \{$/m', $source, $branch, PREG_OFFSET_CAPTURE), $path);
            $branch_at = $branch[0][1];
            // Any earlier check that a POST can pass (a GET-only one, such as Edit User's new link code, saves nothing)
            preg_match_all("/^if \([^\n]*REQUEST_METHOD'\]\s*={2,3}\s*'POST'[^\n]*$/m", substr($source, 0, $branch_at), $earlier, PREG_OFFSET_CAPTURE);
            foreach ($earlier[0] as $check) {
                $rest = substr($source, $check[1]);
                $guard = preg_match("/^if \(\\\$_SERVER\['REQUEST_METHOD'\] == 'POST'\) (\\\$system->readOnlyCheck\([^\n]*\);[^\n]*|\{\n\n    \\\$system->readOnlyCheck\([^\n]*\);\n\n\})/", $rest) === 1;
                $id_choice = isset(self::ID_CHOICES[$path]) && strpos($rest, self::ID_CHOICES[$path]) === 0;
                $this->assertTrue($guard || $id_choice, $path . ' has a POST check before its delete: ' . trim($check[0]));
            }
            // Its checks send a refusal back to the page itself, never to the Referer
            $check = isset(self::OWN_ITEMS[$path]) ? self::OWN_ITEMS[$path] : '$system->readOnlyCheck(';
            $start = substr($source, $branch_at, strpos($source, $check, $branch_at) - $branch_at + 200);
            $this->assertStringContainsString('$csrf->check($edit_page);', $start, $path);
            $this->assertStringContainsString(isset(self::OWN_ITEMS[$path]) ? self::OWN_ITEMS[$path] : '$system->readOnlyCheck($edit_page);', $start, $path);
            if (isset(self::OWN_ITEMS[$path])) $this->assertStringContainsString('$layout->dangerZone(', $source, $path);
            $this->assertStringNotContainsString('HTTP_REFERER', $start, $path);
            // And every outcome that doesn't delete ends with a redirect back to the page
            $end = self::DELETE_ONLY[$path] ?? "    header('Location: ' . \$edit_page);\n    exit;\n\n}\n";
            $this->assertSame(strpos($source, "\n}\n", $branch_at) + 3, strpos($source, $end, $branch_at) + strlen($end), $path);
        }
        // The subdomain page writes its own Danger Zone, whose confirmation posts its delete with the token
        $subdomain = self::source('subdomains/edit.php');
        $this->assertSame(1, preg_match('/<form method="post" class="d-inline">\s*<\?php echo \$form->showCsrfField\(\);\s*echo \$form->showInputHidden\(\'subdomain_action\', \'delete\'\);/', $subdomain));
        $this->assertStringContainsString("\$action = is_string(\$_POST['subdomain_action'] ?? null) ? \$_POST['subdomain_action'] : '';", $subdomain);
    }

    // A delete's success message names what it deleted from the stored row, since the Danger Zone's form posts only del
    // and the token: each variable it uses is set, from something other than the form, inside the delete branch or
    // before it
    public function testEveryDeleteMessageNamesTheStoredRow()
    {
        foreach (self::dangerZonePages() as $path) {
            $source = self::source($path);
            preg_match('/^if \([^\n]*\$del === 1\) \{$/m', $source, $branch, PREG_OFFSET_CAPTURE);
            $branch_at = $branch[0][1];
            $before = substr($source, 0, $branch_at);
            $inside = substr($source, $branch_at, strpos($source, "\n}\n", $branch_at) - $branch_at);
            preg_match_all("/s_message_success'\] \.= sprintf\(_\('(?:[^'\\\\]|\\\\.)*'\),([^\n]*)\) \. '<BR>';/", $inside, $messages, PREG_OFFSET_CAPTURE);
            $this->assertNotEmpty($messages[1], $path);
            foreach ($messages[1] as $message) {
                preg_match_all('/\$([a-z_]+)/', $message[0], $variables);
                foreach (array_diff(array_unique($variables[1]), array('sanitize', 'layout')) as $variable) {
                    $not_posted = ' = (?![^\n]*\$_(POST|REQUEST)\[)';
                    $set_inside = preg_match('/\$' . $variable . $not_posted . '/', substr($inside, 0, $message[1])) === 1;
                    $set_before = preg_match('/^\$' . $variable . $not_posted . '/m', $before) === 1;
                    $this->assertTrue($set_inside || $set_before, $path . ' names $' . $variable . ' in its delete message');
                }
            }
        }
    }

    // 5. Every token check runs only for a POST, so a new GET handler with a check fails here
    public function testEveryTokenCheckIsForAPost()
    {
        $found = array();
        foreach (self::appFiles(array('php')) as $path) {
            if ($path === 'classes/DomainMOD/Csrf.php') continue;
            $source = self::source($path);
            if (!preg_match_all('/(\$csrf|Csrf\(\)\))->check\(/', $source, $calls, PREG_OFFSET_CAPTURE)) continue;
            foreach ($calls[0] as $call) {
                $conditions = self::enclosingConditions($source, $call[1]);
                $post_only = self::afterPostGuard($source, $call[1]);
                foreach ($conditions as $condition) $post_only = $post_only || self::postOnly($condition);
                if (!$post_only) $found[] = $path . ' at ' . (substr_count(substr($source, 0, $call[1]), "\n") + 1);
            }
        }
        $this->assertSame(array(), $found);
    }

    // The condition reader itself: nested blocks, one-statement ifs, and a brace inside a string
    public function testTheConditionReaderFollowsTheBlocks()
    {
        $source = "<?php\nif (\$_SERVER['REQUEST_METHOD'] == 'POST') {\n    \$x = '{';\n    if (\$a) {\n        CHECK1;\n    }\n}\nif (\$b) foo();\nCHECK2;\nif (\$c) CHECK3;\n";
        $this->assertSame(array("(\$_SERVER['REQUEST_METHOD'] == 'POST')", '($a)'), self::enclosingConditions($source, strpos($source, 'CHECK1')));
        $this->assertSame(array(), self::enclosingConditions($source, strpos($source, 'CHECK2')));
        $this->assertSame(array('($c)'), self::enclosingConditions($source, strpos($source, 'CHECK3')));
        $this->assertTrue(self::postOnly("(\$_SERVER['REQUEST_METHOD'] == 'POST' && \$x)"));
        $this->assertTrue(self::postOnly("((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST')"));
        $this->assertFalse(self::postOnly("(\$_SERVER['REQUEST_METHOD'] != 'POST')"));
        $guarded = "<?php\nif ((\$_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {\n\n    header('Location: x');\n    exit;\n\n}\nCHECK;";
        $this->assertTrue(self::afterPostGuard($guarded, strpos($guarded, 'CHECK')));
        $this->assertFalse(self::afterPostGuard($guarded, strpos($guarded, 'header')));
    }

    // checks.php: only Upgrade Database's POST asks for the upgrade, worked out before the database is read, and the
    // request that asks takes the restore lock exclusively (the shared lock only in its else)
    public function testTheUpgradeIsPostedAndTakesTheExclusiveLock()
    {
        $source = self::source('checks.php');
        $request = strpos($source, "\$upgrade_request = DomainMOD\\Form::postedAction('u') && ");
        $this->assertNotFalse($request);
        $this->assertLessThan(strpos($source, 'DomainMOD\Database::getInstance()'), $request);
        $this->assertStringContainsString("\$upgrade_approved = DomainMOD\\Form::postedAction('u') ? '1' : '';", $source);

        $this->assertSame(1, preg_match("/^if \(\\\$upgrade_request\) \{\n(.*?)^\} else \{\n(.*?)^\}$/ms", $source, $branches));
        $this->assertStringContainsString('DomainMOD\RestoreLock::forUpgrade(true);', $branches[1]);
        $this->assertStringNotContainsString('domainmod_restore_gate()', $branches[1]);
        $this->assertStringContainsString('domainmod_restore_gate();', $branches[2]);
        $this->assertStringNotContainsString('forUpgrade(', $branches[2]);
    }

    /*
     * Signing out is a POST with the token for every session (small fixes batch 4), not only an SSO session's, so a
     * link prefetcher can't sign anyone out: no link names logout.php, and every redirect to it comes after DomainMOD
     * has ended the session itself (SignInLog::sessionEnded()) or a restore has finished (s_restore_signin), the two
     * cases logout.php still ends on a GET. logout.php refuses anything else before it reads or clears the session.
     */
    public function testSignOutIsAPostForEverySession()
    {
        $links = array();
        $redirects = 0;
        foreach (self::appFiles() as $path) {
            $source = self::source($path);
            foreach (self::linkTargets($path) as $target => $address) {
                if ($target !== 'logout.php' || $path === 'logout.php') continue;
                // A redirect is allowed only right after the session was ended or the restore's messages were set
                $at = strpos($source, $address);
                while ($at !== false) {
                    $before = substr($source, max(0, $at - 1500), min($at, 1500));
                    $line_start = strrpos(substr($source, 0, $at), "\n");
                    $line = substr($source, $line_start, strpos($source, "\n", $at) - $line_start);
                    if (strpos($line, 'header(') === false) {
                        $links[] = $path . ': ' . trim($line);
                    } elseif (strpos($before, 'SignInLog::sessionEnded(') === false && strpos($before, "\$_SESSION['s_restore_signin'] = ") === false) {
                        $links[] = $path . ' redirects without ending the session: ' . trim($line);
                    } else {
                        $redirects++;
                    }
                    $at = strpos($source, $address, $at + 1);
                }
            }
        }
        $this->assertSame(array(), $links);
        // (authCheck(), Settings -> Security, Calendar Feed, Notifications, and the two restore endings)
        $this->assertGreaterThanOrEqual(9, $redirects);

        // The Logout controls are forms posting the token, with no SSO-only branch left
        foreach (array('_includes/layout/header.inc.php' => 2, '_includes/layout/menu-main.inc.php' => 1) as $path => $forms) {
            $source = self::source($path);
            $this->assertSame($forms, substr_count($source, '<form method="post" action="<?php echo $web_root; ?>/logout.php" class="m-0">'), $path);
            $this->assertStringNotContainsString("\$_SESSION['s_sso_id_token']", $source, $path);
            $this->assertStringNotContainsString('href="<?php echo $web_root; ?>/logout.php"', $source, $path);
        }
        $this->assertStringContainsString("\$layout->postButton('logout.php', _('Logout'))", self::source('classes/DomainMOD/Notice.php'));

        // logout.php's gate: every session DomainMOD didn't end goes through checkPost() first, back to where it was, so a
        // link clears nothing (small fixes batch 4, rounds 3 and 5: a link cleared a single sign-on under way, and a
        // signed-out session's token, so the provider's answer or the sign-in form in another tab was refused)
        $logout = self::source('logout.php');
        $gate = strpos($logout, "if (!\$logout_ended) {\n    (new DomainMOD\\Csrf())->checkPost(WEB_ROOT . (\$logout_signed_in ? '/dashboard/' : (\$logout_code_step ? '/two-factor.php' : '/')));");
        $this->assertNotFalse($gate);
        $this->assertStringContainsString("\$logout_signed_in = (\$_SESSION['s_is_logged_in'] ?? 0) == 1;", $logout);
        $this->assertStringContainsString("\$logout_code_step = !\$logout_signed_in && is_array(\$_SESSION['s_two_factor_pending'] ?? null);", $logout);
        $this->assertStringContainsString("\$logout_ended = !empty(\$_SESSION['s_sign_in_log_ended']) || is_array(\$_SESSION['s_restore_signin'] ?? null);", $logout);
        foreach (array('$restore_signin = ', '$provider_logout = ', '$sign_in_log_row = ', '$_SESSION = array();', 'session_destroy();') as $later) {
            $this->assertGreaterThan($gate, strpos($logout, $later), $later);
        }
        // The gate reads nothing from the database: logout.php never loads DEBUG_MODE, which Csrf::check() needs to log
        $this->assertStringNotContainsString('debug.inc.php', $logout);
    }

    // The debugging pages change the setting only for a POST, and a GET just shows it
    public function testTheDebuggingPagesChangeOnlyForAPost()
    {
        foreach (array('on' => '1', 'off' => '0') as $page => $value) {
            $source = self::source('debug/' . $page . '/index.php');
            $update = strpos($source, "UPDATE settings SET debug_mode = '" . $value . "'");
            $this->assertNotFalse($update, $page);
            $this->assertSame(array("(\$_SERVER['REQUEST_METHOD'] == 'POST')"), self::enclosingConditions($source, $update), $page);
            $this->assertStringContainsString("echo \$debug_on ? \$layout->postButton(WEB_ROOT . '/debug/off/', _('Turn Debugging Mode Off'))", $source);
            $this->assertStringContainsString(": \$layout->postButton(WEB_ROOT . '/debug/on/', _('Turn Debugging Mode On'));", $source);
        }
    }

    // Hide and Show Inactive post the state they ask for, which the handler sets, so a stale tab's button can't flip it,
    // and the list they're on, which the handler goes back to, so it never lands on another tab's page (5.01.0 small
    // fixes 5: it went back to the page last drawn in the session)
    public function testTheInactiveToggleSetsWhatItsButtonAsksFor()
    {
        $handler = self::source('settings/toggles/inactive-assets/index.php');
        $this->assertStringContainsString("\$csrf->checkPost(\$_SESSION['s_redirect'] ?? WEB_ROOT . '/');", $handler);
        $this->assertStringContainsString("\$return = is_string(\$_POST['return'] ?? null) ? \$_POST['return'] : '';\n"
            . "\$back = \$return !== '' ? \$system->readOnlyTarget(\$return) : (\$_SESSION['s_redirect'] ?? WEB_ROOT . '/');\n", $handler);
        $this->assertStringContainsString("header('Location: ' . \$back);", $handler);
        $this->assertStringNotContainsString("header('Location: ' . \$_SESSION['s_redirect']);", $handler);
        $this->assertStringContainsString("if (\$display_inactive === '0' || \$display_inactive === '1') \$_SESSION['s_display_inactive_assets'] = \$display_inactive;", $handler);
        $this->assertStringNotContainsString('== "1"', $handler);

        $calls = 0;
        foreach (self::appFiles(array('php')) as $path) {
            $source = self::source($path);
            $calls += preg_match_all("#addPageAction\(_\('Hide Inactive'\), WEB_ROOT \. '/settings/toggles/inactive-assets/', 'bi-eye-slash',\s+array\('post' => true, 'fields' => array\('display_inactive' => '0', 'return' => \\\$_SERVER\['REQUEST_URI'\] \?\? ''\),\s+'read_only_ok' => true\)\)#", $source);
            $calls += preg_match_all("#addPageAction\(_\('Show Inactive'\), WEB_ROOT \. '/settings/toggles/inactive-assets/', 'bi-eye',\s+array\('post' => true, 'fields' => array\('display_inactive' => '1', 'return' => \\\$_SERVER\['REQUEST_URI'\] \?\? ''\),\s+'read_only_ok' => true\)\)#", $source);
        }
        $this->assertSame(24, $calls);
    }
} //@formatter:on
