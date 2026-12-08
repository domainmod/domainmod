<?php
/**
 * /search/index.php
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
?>
<?php //@formatter:off
/*
 * The Search Results page, which the sidebar's search box opens (see DomainMOD\AssetSearch): domains, subdomains,
 * hosting services, and SSL certificates matching the term, each as its own list's Keyword Search matches it, with its
 * list's columns. Every signed-in user sees every section, as on the lists. Like the lists, it first adds any missing
 * conversion rates, and the search itself only reads, so it has no form token. The term comes from the address (?q=),
 * with ?status=all for every status.
 */
require_once __DIR__ . '/../_includes/start-session.inc.php';
require_once __DIR__ . '/../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/search-main.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

$term_state = DomainMOD\AssetSearch::normalizeTerm($_GET['q'] ?? null);
$term = $term_state['term'];
$scope = DomainMOD\AssetSearch::normalizeScope($_GET['status'] ?? null);
// The sidebar's search box shows the term (see _includes/layout/header.inc.php)
$sidebar_search_term = $term;

$sections = array();
if ($term_state['problem'] === '') {

    // What the reads need from the session, so the session's lock can be let go of while they run, and a broad search
    // never holds up the user's other tabs (as domains/list-data.php does). It's always taken back before any output, so
    // the header's clearing of the messages it shows is saved. A session that's gone meanwhile, or that's no longer
    // signed in as the same user (the user signed out in another tab, and another request opened a new session under
    // the old cookie), shows no results and goes to the sign-in page.
    $user_id = (int) ($_SESSION['s_user_id'] ?? 0);
    $search = new DomainMOD\AssetSearch($pdo, $user_id, DomainMOD\AssetSearch::sessionSettings($_SESSION));
    // Rates for every currency in use, as the lists get them first, so a fee shows its cost here as it does there
    (new DomainMOD\Conversion())->ensureRates($user_id, $_SESSION['s_default_currency'] ?? '');
    DomainMOD\SessionLock::release();
    try {
        // Every read in one read-only snapshot, so each section's rows, count, and custom fields agree
        $read = function () use ($pdo, $search, $term, $scope) {
            return DomainMOD\ListQuery::readInSnapshot($pdo, function () use ($search, $term, $scope) {
                return $search->search($term, $scope);
            });
        };
        try {
            $sections = $read();
        } catch (Throwable $e) {
            // A custom field changed (such as one deleted) while the search ran: the whole search runs once more, with the
            // fields read again
            if (!DomainMOD\CustomFieldFilter::fieldsChangedError($e)) throw $e;
            $sections = $read();
        }
    } finally {
        $session_open = DomainMOD\SessionLock::reacquire();
    }
    if (!$session_open || ($_SESSION['s_is_logged_in'] ?? 0) != 1 || (int) ($_SESSION['s_user_id'] ?? 0) !== $user_id) {
        header('Location: ' . WEB_ROOT . '/');
        exit;
    }

}

$total = 0;
foreach ($sections as $section) $total += $section['count'];
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php
if ($term_state['problem'] === 'empty') { ?>

    <p><?php echo _('Type a domain, subdomain, hosting service, or SSL certificate to search for.'); ?></p><?php

} elseif ($term_state['problem'] === 'long') { ?>

    <p><?php
    // TRANSLATORS: %s is the longest search allowed, a number of characters (200).
    echo sprintf(ngettext('Search for %s character or fewer.', 'Search for %s characters or fewer.', DomainMOD\ListQuery::MAX_SEARCH_LENGTH),
        number_format(DomainMOD\ListQuery::MAX_SEARCH_LENGTH)); ?></p><?php

} else { ?>

    <p><?php echo DomainMOD\AssetSearch::matchesLine($term, $layout); ?></p>

    <div class="mb-4"><?php echo DomainMOD\AssetSearch::scopeSwitch($term, $scope); ?></div><?php

    // Nothing live matches: says so, and offers every status (no query is run to count the others)
    if ($total === 0 && $scope === DomainMOD\AssetSearch::SCOPE_LIVE) { ?>

    <p><?php echo DomainMOD\AssetSearch::nothingLiveLine($term, $layout); ?></p><?php

    }

    foreach ($sections as $type => $section) {
        $heading_id = 'search-' . $type . '-heading'; ?>

    <section class="mb-4" aria-labelledby="<?php echo $heading_id; ?>">
        <h2 class="h5 mb-3" id="<?php echo $heading_id; ?>"><?php
        // TRANSLATORS: A Search Results section's heading. %1$s is the section's name (such as Domains), and %2$s is how many items in it match the search.
        echo htmlspecialchars(sprintf(_('%1$s (%2$s)'), DomainMOD\AssetSearch::title($type), number_format($section['count'])), ENT_QUOTES, 'UTF-8'); ?></h2><?php

        if (!$section['rows']) { ?>

        <p><?php echo DomainMOD\AssetSearch::noMatches($type); ?></p><?php

        } else { ?>

        <?php // The dense list style (see css/base.css), without DataTables: each section keeps its own order ?>
        <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(DomainMOD\AssetSearch::title($type), ENT_QUOTES, 'UTF-8'); ?>">
            <table id="search-main-<?php echo $type; ?>" class="table domainmod-dense-table domainmod-table-start">
                <thead>
                    <tr><?php
                    // The headings, as the list prints them (ListColumns::headerCells())
                    foreach ($section['table']['headers'] as $header_cell) {
                        echo $header_cell;
                    } ?>
                    </tr>
                </thead>
                <tbody><?php
                // Each cell has its column's class, as the list's cells do
                foreach ($section['table']['cells'] as $row_cells) { ?>
                    <tr><?php
                    foreach ($row_cells as $index => $cell) { ?>
                        <td class="<?php echo $section['table']['classes'][$index]; ?>"><?php echo $cell; ?></td><?php
                    } ?>
                    </tr><?php
                } ?>
                </tbody>
            </table>
        </div>

        <?php // Every section with matches links to its list, filtered to them ?>
        <p class="mt-2"><a href="<?php echo htmlspecialchars($section['url'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(DomainMOD\AssetSearch::seeAllText($type, $section['count']), ENT_QUOTES, 'UTF-8'); ?></a></p><?php

        } ?>
    </section><?php

    }

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
</body>
</html>
