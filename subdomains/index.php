<?php
/**
 * /subdomains/index.php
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
require_once __DIR__ . '/../_includes/start-session.inc.php';
require_once __DIR__ . '/../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();
$form = new DomainMOD\Form();
$time = new DomainMOD\Time();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/subdomains-main.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

/*
 * The Subdomains list (see DomainMOD\Subdomains and DomainMOD\SubdomainList): every subdomain, one row each, with its
 * parent domain, status, IP address, hosting services, live SSL certificate, and the parent's category and owner.
 * Read-only users see the list and can export it.
 */
$subdomains_available = DomainMOD\Subdomains::isAvailable($pdo);
$subdomain_list = new DomainMOD\SubdomainList($pdo, (int) $_SESSION['s_user_id']);
$esc = function ($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};
$filter_keys = array('search_for', 'is_active', 'did', 'parent', 'ipid', 'hsid', 'pcid', 'oid', 'sslcert');

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    // The filter panel posts its form here, and the page moves to the address of the filters it chose
    $posted = DomainMOD\SubdomainList::normalizeState($_POST);
    $query = array();
    foreach ($filter_keys as $key) {
        $value = $posted[$key];
        if ($value === '' || $value === 0 || ($key === 'is_active' && $value === 'LIVE')) continue;
        $query[$key] = $value;
    }
    header('Location: ' . WEB_ROOT . '/subdomains/' . ($query ? '?' . http_build_query($query) : ''));
    exit;

}

$state = DomainMOD\SubdomainList::normalizeState($_GET);
$expand = (int) ($_GET['expand'] ?? 0);
$export_data = (int) ($_GET['export_data'] ?? 0);
$filter = $subdomains_available ? $subdomain_list->filterParts($state) : array('sql' => ' AND 1 = 0', 'params' => array());
$list_columns = new DomainMOD\SubdomainListColumns(DomainMOD\SubdomainListColumns::sessionCopy($_SESSION));

// The Raw List comes out in the list's default order, by subdomain (SubdomainList::exportKeyBatches()), and keeps the
// query without its columns, so it can read only the names, in chunks, and add the table's search box when its link
// carries one (see raw.php). Subdomains have no custom fields, so there are no custom field filters' keys to save.
if ($subdomains_available) {
    $list_filter_sql = $filter['sql'];
    $list_filter_params = $filter['params'];
    $raw_list_from_sql = $subdomain_list->fromSql() . $list_filter_sql;
    $raw_list_sql = $subdomain_list->selectSql() . $raw_list_from_sql;
    $_SESSION['s_raw_list_type'] = 'subdomains';
    $_SESSION['s_raw_list_sql'] = $raw_list_sql . ' ORDER BY s.subdomain';
    $_SESSION['s_raw_list_unordered_sql'] = $raw_list_sql;
    $_SESSION['s_raw_list_from_sql'] = $raw_list_from_sql;
    $_SESSION['s_raw_list_params'] = $list_filter_params;
    $_SESSION['s_raw_list_filter_keys'] = array();
}

if ($export_data === 1 && $subdomains_available) {

    $back_url = 'index.php?' . http_build_query(array_diff_key($_GET, array_flip(array('export_data', 'dt_search', 'dt_layout'))));

    // A streamed export (see Export::begin()), read and written in chunks, as the Watch List's export is
    $export = new DomainMOD\Export();
    $export->begin($back_url);

    $table_search = $subdomain_list->tableSearchSql($_GET['dt_search'] ?? '', $_GET['dt_layout'] ?? '',
        DomainMOD\SubdomainListColumns::sessionCopy($_SESSION));
    if ($table_search['stale']) $table_search = array('sql' => '', 'params' => array());

    try {

        $export->startSnapshot($subdomain_list);
        $total_rows = $subdomain_list->count($filter['sql'] . $table_search['sql'], $table_search['params'] + $filter['params']);
        $export_file = $export->openStream(_('subdomains'), strtotime($time->stamp()));

        $export->writeRow($export_file, array(_('Subdomains Export')));
        $export->writeBlankRow($export_file);
        $export->writeRow($export_file, DomainMOD\SubdomainListColumns::exportHeadings());
        $export->chunkWritten();

        foreach ($subdomain_list->exportChunks($filter['sql'] . $table_search['sql'], $table_search['params'] + $filter['params']) as $chunk) {
            foreach ($chunk as $row) {
                $export->writeDataRow($export_file, $list_columns->exportCells($export, $row));
            }
            $export->chunkWritten();
        }

        $export->finish($total_rows);

    } catch (Throwable $e) {

        $export->fail($e);

    }

}

$web_root = WEB_ROOT;
$status_names = array('LIVE' => _('Live'), 'INACTIVE' => _('Inactive'), 'ALL' => _('All'));
$parent_names = array('live' => _('Live'), 'notlive' => _('Expired or Sold'));
$ssl_names = DomainMOD\DomainFilters::filterChoices('sslcert');

if ($subdomains_available) {
    $parent_choices = $subdomain_list->parentChoices();
    $ip_choices = $subdomain_list->ipChoices();
    $service_choices = $subdomain_list->serviceChoices();
    $category_choices = $subdomain_list->parentAssetChoices('category');
    $owner_choices = $subdomain_list->parentAssetChoices('owner');
} else {
    $parent_choices = $ip_choices = $service_choices = $category_choices = $owner_choices = array();
}
$unsanitize = new DomainMOD\Unsanitize();
$plain = function ($text) use ($unsanitize) {
    return (string) $unsanitize->text((string) $text);
};

$filter_toolbar = new DomainMOD\FilterToolbar('subdomain-filters', $web_root . '/subdomains/', $web_root . '/subdomains/');
if ($state['search_for'] !== '') $filter_toolbar->addFilter('search_for', $state['search_for'], '', '"' . $state['search_for'] . '"', _('Keyword Search'));
if ($state['is_active'] !== 'LIVE') $filter_toolbar->addFilter('is_active', $state['is_active'], 'LIVE', $status_names[$state['is_active']], _('Status'));
if ($state['did'] > 0) $filter_toolbar->addFilter('did', $state['did'], '', $parent_choices[$state['did']] ?? ('#' . $state['did']), _('Domain'));
if ($state['parent'] !== '') $filter_toolbar->addFilter('parent', $state['parent'], '', $parent_names[$state['parent']], _('Domain Status'));
if ($state['ipid'] !== 0) {
    $filter_toolbar->addFilter('ipid', $state['ipid'], '', $state['ipid'] === DomainMOD\SubdomainList::NO_IP ? _('None')
        : $plain($ip_choices[$state['ipid']] ?? ('#' . $state['ipid'])), _('IP Address'));
}
if ($state['hsid'] > 0) $filter_toolbar->addFilter('hsid', $state['hsid'], '', $plain($service_choices[$state['hsid']] ?? ('#' . $state['hsid'])), _('Hosting Service'));
if ($state['pcid'] > 0) $filter_toolbar->addFilter('pcid', $state['pcid'], '', $plain($category_choices[$state['pcid']] ?? ('#' . $state['pcid'])), _('Category'));
if ($state['oid'] > 0) $filter_toolbar->addFilter('oid', $state['oid'], '', $plain($owner_choices[$state['oid']] ?? ('#' . $state['oid'])), _('Owner'));
if ($state['sslcert'] !== '') $filter_toolbar->addFilter('sslcert', $state['sslcert'], '', $ssl_names[$state['sslcert']], _('SSL Certificate'));

if ($subdomains_available) {

    $total_rows = $subdomain_list->count($filter['sql'], $filter['params']);
    $list_page_sizes = DomainMOD\SubdomainList::pageSizes($_SESSION['s_number_of_domains'] ?? 50);
    $list_length = DomainMOD\SubdomainList::checkedLength($_GET['length'] ?? '', $list_page_sizes);
    $list_start = DomainMOD\SubdomainList::checkedStart($_GET['start'] ?? 0);
    $list_start -= $list_start % $list_length;
    if ($list_start >= $total_rows) $list_start = $total_rows > 0 ? (int) (floor(($total_rows - 1) / $list_length) * $list_length) : 0;
    $result = $total_rows > 0 ? $subdomain_list->rows($filter['sql'], array('sql' => '', 'params' => array()),
        DomainMOD\SubdomainList::orderSql(array(), $list_columns->sortMap(), $list_columns->defaultOrder()), $list_start,
        $list_length, $filter['params']) : array();
    $result = DomainMOD\SubdomainList::addServices(new DomainMOD\SubdomainHostingLinks($pdo), $result);
    $has_entries = $subdomain_list->hasEntries();

} else {

    $total_rows = 0;
    $result = array();
    $has_entries = false;

}
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php
if ($subdomains_available) {
    // The empty list's own Add button stands in for the header's
    if ($has_entries) $layout->setPageAddAction(_('Add a Subdomain'), $web_root . '/subdomains/add.php');
    if ($has_entries) {
        $filter_toolbar->addLink(_('Changes'), $web_root . '/history/?type=subdomain', 'bi-clock-history');
    } else {
        $layout->addPageAction(_('Changes'), $web_root . '/history/?type=subdomain', 'bi-clock-history');
    }
    if ($total_rows > 0) {
        // The Raw List link always names the list it was made for (see raw.php)
        $raw_list_url = $web_root . '/raw.php?' . http_build_query(array(
            'dt_list' => DomainMOD\SubdomainList::savedListKey($raw_list_from_sql, $list_filter_params), 'dt_type' => 'subdomains',
            'dt_cfk' => ''), '', '&');
        $layout->addPageAction(_('Raw List'), $raw_list_url, 'bi-list-ul', array('target' => '_blank', 'id' => 'subdomain-list-raw'));
        $layout->addPageAction(_('Export'), $filter_toolbar->exportUrl(), 'bi-download', array('id' => 'subdomain-list-export'));
    }
}
require_once DIR_INC . '/layout/header.inc.php';

if (!$subdomains_available) {

    echo '<p>' . $esc(DomainMOD\Subdomains::unavailableMessage()) . '</p>';

} elseif (!$has_entries) {

    echo $layout->emptyState('bi-signpost-split', _('No subdomains yet'), _("Keep track of subdomains such as blog.example.com under the domain they belong to, with each one's IP address, hosting services, and SSL certificate."), '/subdomains/add.php', _('Add a Subdomain'));

} else {

    $filter_expanded = ($expand === 1);
    echo $filter_toolbar->toolbar($filter_expanded);
    echo $filter_toolbar->panelTop($filter_expanded);
    echo $form->showFormTop('');

    echo $form->showInputText('search_for', _('Keyword Search'), '', $state['search_for'], '100', '', '', '', '');

    echo $form->showDropdownTop('is_active', _('Status'), '', '', '');
    foreach ($status_names as $status_code => $status_name) echo $form->showDropdownOption($status_code, $esc($status_name), $state['is_active']);
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('did', _('Domain'), '', '', '');
    echo $form->showDropdownOption('0', _('Domain') . ' - ' . DomainMOD\Format::toUpper(_('All')), (string) $state['did']);
    foreach ($parent_choices as $choice_id => $choice_name) echo $form->showDropdownOption((string) $choice_id, $esc($choice_name), (string) $state['did']);
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('parent', _('Domain Status'), '', '', '');
    echo $form->showDropdownOption('', _('Domain Status') . ' - ' . DomainMOD\Format::toUpper(_('All')), $state['parent']);
    foreach ($parent_names as $parent_code => $parent_name) echo $form->showDropdownOption($parent_code, $esc($parent_name), $state['parent']);
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('ipid', _('IP Address'), '', '', '');
    echo $form->showDropdownOption('0', _('IP Address') . ' - ' . DomainMOD\Format::toUpper(_('All')), (string) $state['ipid']);
    echo $form->showDropdownOption((string) DomainMOD\SubdomainList::NO_IP, _('None'), (string) $state['ipid']);
    foreach ($ip_choices as $choice_id => $choice_name) echo $form->showDropdownOption((string) $choice_id, $esc($plain($choice_name)), (string) $state['ipid']);
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('hsid', _('Hosting Service'), '', '', '');
    echo $form->showDropdownOption('0', _('Hosting Service') . ' - ' . DomainMOD\Format::toUpper(_('All')), (string) $state['hsid']);
    foreach ($service_choices as $choice_id => $choice_name) echo $form->showDropdownOption((string) $choice_id, $esc($plain($choice_name)), (string) $state['hsid']);
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('pcid', _('Category'), '', '', '');
    echo $form->showDropdownOption('0', _('Category') . ' - ' . DomainMOD\Format::toUpper(_('All')), (string) $state['pcid']);
    foreach ($category_choices as $choice_id => $choice_name) echo $form->showDropdownOption((string) $choice_id, $esc($plain($choice_name)), (string) $state['pcid']);
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('oid', _('Owner'), '', '', '');
    echo $form->showDropdownOption('0', _('Owner') . ' - ' . DomainMOD\Format::toUpper(_('All')), (string) $state['oid']);
    foreach ($owner_choices as $choice_id => $choice_name) echo $form->showDropdownOption((string) $choice_id, $esc($plain($choice_name)), (string) $state['oid']);
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('sslcert', _('SSL Certificate'), '', '', '');
    echo $form->showDropdownOption('', _('SSL Certificate') . ' - ' . DomainMOD\Format::toUpper(_('All')), $state['sslcert']);
    foreach ($ssl_names as $ssl_code => $ssl_name) echo $form->showDropdownOption($ssl_code, $esc($ssl_name), $state['sslcert']);
    echo $form->showDropdownBottom(''); ?>

    <div class="d-flex flex-wrap gap-2 domainmod-filter-actions">
        <?php echo $form->showSubmitButton(_('Apply filters'), '', ''); ?>
        <a class="btn btn-outline-secondary" href="<?php echo $esc($web_root . '/subdomains/'); ?>"><?php echo _('Clear filters'); ?></a>
    </div><?php

    echo $form->showFormBottom('');
    echo $filter_toolbar->panelBottom($filter_expanded);

    if ($total_rows > 0) {

        $list_state_url = $filter_toolbar->stateUrl();
        $list_query = (string) parse_url($list_state_url, PHP_URL_QUERY);
        $list_data_url = $web_root . '/subdomains/list-data.php?' . ($list_query !== '' ? $list_query . '&' : '')
            . http_build_query(array('layout' => $list_columns->layoutKey()), '', '&');
        $list_config = array(
            'url' => $list_data_url,
            'columns' => array_map(function ($column) use ($list_columns) {
                return array('orderable' => (bool) $column['sort'], 'control' => false,
                    'className' => $list_columns->columnClass($column));
            }, $list_columns->columns()),
            'cellTitles' => true,
            'responsive' => false,
            'order' => $list_columns->defaultOrder(),
            'start' => $list_start,
            'length' => $list_length,
            'sizes' => $list_page_sizes['sizes'],
            'total' => $total_rows,
            'messages' => array(
                'error' => _("That didn't work. Please reload the page and try again."),
                'signin' => _('Your session has ended. Please sign in again.'),
                'signinLink' => _('Sign In'),
                'reload' => _('Your display settings have changed. Reload the page to see them.'),
                'reloadLink' => _('Reload'),
                'close' => _('Close'),
                'paging' => sprintf(_('Pages of %s'), _('Subdomains')),
                'scroll' => _('Subdomains'),
            ),
            'signinUrl' => $web_root . '/',
            'reloadUrl' => $list_state_url,
            'searchLinks' => array(
                'subdomain-list-raw' => array('dt_layout' => $list_columns->layoutKey()),
                'subdomain-list-export' => array('dt_layout' => $list_columns->layoutKey()),
            ),
        ); ?>

        <div id="<?php echo $slug; ?>-message"></div>
        <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo $esc(_('Subdomains')); ?>">
        <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>" data-domainmod-list="<?php echo $esc(json_encode($list_config)); ?>">
            <thead>
            <tr>
                <?php foreach ($list_columns->headerCells() as $header_cell) {
                    echo $header_cell;
                } ?>
            </tr>
            </thead>
            <tbody>
            <?php
            $list_cell_classes = array_map(array($list_columns, 'columnClass'), $list_columns->columns());
            foreach ($result as $row) { ?>
                <tr>
                    <?php foreach ($list_columns->cells($row, '') as $index => $cell) { ?>
                        <td class="<?php echo $list_cell_classes[$index]; ?>"><?php echo $cell; ?></td>
                    <?php } ?>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        </div>
        <?php echo $layout->listPager($total_rows, $list_start, $list_length, $list_state_url, sprintf(_('Pages of %s'), _('Subdomains'))); ?>
        <BR><?php

    } else {

        // With no filter set, the default view shows only live subdomains, so an empty one means they're all inactive,
        // and it says so the way the Domains, SSL Certificates, and Hosting Services lists do
        $subdomain_filters_active = false;
        foreach ($filter_keys as $key) {
            if ($state[$key] !== '' && $state[$key] !== 0 && !($key === 'is_active' && $state[$key] === 'LIVE')) $subdomain_filters_active = true;
        }
        if (!$subdomain_filters_active) {
            echo $layout->emptyState('bi-archive', _('No live subdomains'), _('Your subdomains are all inactive.'), '', '', '/subdomains/?is_active=ALL', _('Show all subdomains'));
        } else {
            echo $layout->emptyState('bi-search', _('No subdomains match your filters'), _('Try changing or clearing the filters.'), '', '', '/subdomains/', _('Clear filters'));
        }

    }

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
<script src="<?php echo $layout->assetUrl('js/filter-auto-apply.js'); ?>"></script>
<script src="<?php echo $layout->assetUrl('js/server-list.js'); ?>"></script>
</body>
</html>
