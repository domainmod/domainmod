<?php
/**
 * /domains/for-sale.php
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
<?php
require_once __DIR__ . '/../_includes/start-session.inc.php';
require_once __DIR__ . '/../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$log = new DomainMOD\Log('/domains/for-sale.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$currency = new DomainMOD\Currency();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/domains-for-sale.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

/*
 * The Domains for Sale page (DomainMOD\ForSaleList): the domains for sale in the page's own table (with the minimum
 * offer, for signed-in users only), and the public page and CSV to download and upload anywhere. Any signed-in user can
 * view and download them, read-only users and the demo included, since nothing leaves the server. The page's text and
 * language are install-wide, so only an administrator can change them.
 */
$available = DomainMOD\DomainInvesting::isAvailable($pdo);
$is_admin = (int) ($_SESSION['s_is_admin'] ?? 0) === 1;
$for_sale_list = new DomainMOD\ForSaleList($pdo);

$download = is_string($_GET['download'] ?? null) ? $_GET['download'] : '';
$view = is_string($_GET['view'] ?? null) ? $_GET['view'] : '';

// The public page, as a download or opened in its own tab (the same bytes), with its own strict policy, so nothing it
// holds can load anything
if ($available && ($download === 'html' || $view === 'html')) {

    $built = $for_sale_list->build();
    session_write_close();
    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Security-Policy: ' . DomainMOD\ForSaleList::CSP . "; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if ($download === 'html') header('Content-Disposition: attachment; filename="' . DomainMOD\ForSaleList::HTML_FILE . '"');
    echo $built['html'];
    exit;

}

// The CSV, the same rows and columns as the page, named exactly for-sale.csv
if ($available && $download === 'csv') {

    $built = $for_sale_list->build();
    $export = new DomainMOD\Export();
    $export_file = $export->openFile(DomainMOD\ForSaleList::CSV_FILE, null);
    foreach ($built['csv'] as $row_contents) {
        $export->writeRow($export_file, $row_contents);
    }
    $export->closeFile($export_file);
    exit;

}

// The page's text and language, saved by an administrator (with the Change History's record of the change)
$settings = $available ? $for_sale_list->settings() : array('title' => '', 'intro' => '', 'contact' => '', 'language' => '', 'full_url' => '');
$languages = $available ? $for_sale_list->languages() : array();
$new_title = $settings['title'];
$new_intro = $settings['intro'];
$new_contact = $settings['contact'];
$new_language = $settings['language'] !== '' ? $settings['language'] : (string) ($_SESSION['s_default_language'] ?? '');

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $available) {

    $system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
    $system->readOnlyCheck(WEB_ROOT . '/domains/for-sale.php'); // read-only users can't change data

    $text = function ($name) {
        return is_scalar($_POST[$name] ?? null) ? trim(str_replace(array("\r\n", "\r"), "\n", (string) $_POST[$name])) : '';
    };
    $new_title = $text('new_title');
    $new_intro = $text('new_intro');
    $new_contact = $text('new_contact');
    $new_language = $text('new_language');

    $valid = true;
    foreach (array('new_title' => array($new_title, DomainMOD\ForSaleList::MAX_TITLE), 'new_intro' => array($new_intro, DomainMOD\ForSaleList::MAX_INTRO),
        'new_contact' => array($new_contact, DomainMOD\ForSaleList::MAX_CONTACT)) as $field => $check) {
        if (mb_strlen($check[0], 'UTF-8') > $check[1]) {
            $limit = (int) $check[1];
            // TRANSLATORS: %s is a number of characters
            $form->addFieldError($field, sprintf(ngettext('This can be up to %s character long.', 'This can be up to %s characters long.', $limit),
                number_format($limit)));
            $valid = false;
        }
    }
    if (!isset($languages[$new_language])) {
        $form->addFieldError('new_language', _('Choose the Page Language'));
        $valid = false;
    }

    if ($valid) {

        try {

            $pdo->beginTransaction();
            // One admin action, recorded in the Change History (see DomainMOD\ChangeHistory)
            $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
            $history_before = $history_op->capture('setting', $pdo->query("SELECT id FROM settings FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN),
                array('for_sale_title', 'for_sale_intro', 'for_sale_contact', 'for_sale_language'));

            $stmt = $pdo->prepare("
                UPDATE settings
                SET for_sale_title = :new_title,
                    for_sale_intro = :new_intro,
                    for_sale_contact = :new_contact,
                    for_sale_language = :new_language,
                    update_time = :timestamp");
            $stmt->bindValue('new_title', $new_title, PDO::PARAM_STR);
            $stmt->bindValue('new_intro', $new_intro, PDO::PARAM_STR);
            $stmt->bindValue('new_contact', $new_contact, PDO::PARAM_STR);
            $stmt->bindValue('new_language', $new_language, PDO::PARAM_STR);
            $stmt->bindValue('timestamp', $time->stamp(), PDO::PARAM_STR);
            $stmt->execute();

            $history_op->compare($history_before);
            $history_op->finish();
            $pdo->commit();

        } catch (Exception $e) {

            if ($pdo->inTransaction()) $pdo->rollBack();

            $log_message = 'Unable to update the Domains for Sale settings';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

        $_SESSION['s_message_success'] .= _('The Domains for Sale page was updated.') . '<BR>';

        header('Location: for-sale.php');
        exit;

    }

}

$built = $available ? $for_sale_list->build() : null;
$rows = $available ? $for_sale_list->rows() : array();

// The page's own table shows each domain's offers (the offers log, see DomainMOD\DomainOffers), for signed-in users
// only, never in the downloads: how many, and the highest in the user's currency. Its prices sort by their value in the
// user's currency too, so any missing rate is looked up first, as the Domains list does.
$offers_available = $available && DomainMOD\DomainOffers::isAvailable($pdo);
$offer_summaries = array();
$price_sorts = array();
if ($rows) {
    (new DomainMOD\Conversion())->ensureRates($_SESSION['s_user_id'] ?? 0, $_SESSION['s_default_currency'] ?? '');
    // For the table's sort (see DomainMOD\DomainInvesting::priceOrder()), by domain id: each domain's sale currency and
    // prices, and its prices in the user's currency as exact decimals (null for no price, or when the currency has no
    // rate, see DomainMOD\DomainInvesting::conversionSql())
    $rate_sql = DomainMOD\DomainInvesting::conversionSql($_SESSION['s_user_id'] ?? 0);
    $price_sorts = $pdo->query("
        SELECT d.id, c.currency, d.asking_price, d.min_offer,
            (CASE WHEN d.asking_price > 0 THEN CAST(d.asking_price AS DECIMAL(65,2)) * CAST(" . $rate_sql . " AS DECIMAL(65,4)) END) AS asking_price_order,
            (CASE WHEN d.min_offer > 0 THEN CAST(d.min_offer AS DECIMAL(65,2)) * CAST(" . $rate_sql . " AS DECIMAL(65,4)) END) AS min_offer_order
        FROM domains AS d
        LEFT JOIN currencies AS c ON c.id = d.sale_currency_id
        WHERE d.for_sale = '1'")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    if ($offers_available) {
        $offer_summaries = DomainMOD\DomainOffers::summaries($pdo, array_column($rows, 'id'), $_SESSION['s_user_id'] ?? 0);
    }
}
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
if (!$available) {

    echo '<p>' . htmlspecialchars(DomainMOD\DomainInvesting::unavailableMessage(), ENT_QUOTES, 'UTF-8') . '</p>';

} else {

    $layout->addPageAction(_('Download Page'), 'for-sale.php?download=html', 'bi-filetype-html');
    $layout->addPageAction(_('Download CSV'), 'for-sale.php?download=csv', 'bi-filetype-csv');
    $layout->addPageAction(_('Preview'), 'for-sale.php?view=html', 'bi-eye', array('target' => '_blank', 'rel' => 'noopener'));

    echo '<p>' . htmlspecialchars(_('Download a page or a CSV of your domains for sale, then upload it wherever you like. Both show each domain, its asking price (or "Make an offer"), and links to its listings. The page also shows the title and introduction above the list and the contact line below it. Nothing else about your domains or this installation is included.'), ENT_QUOTES, 'UTF-8') . '</p>';

    // Publishing the page is set up in Administration, which only administrators can open
    if ($is_admin) {
        // TRANSLATORS: The two %s wrap the link to Administration -> For Sale Publishing and must stay.
        echo '<p>' . sprintf(htmlspecialchars(_('Set up %sAdministration -> For Sale Publishing%s to upload the page to your website automatically whenever it changes.'), ENT_QUOTES, 'UTF-8'),
            '<a href="' . WEB_ROOT . '/admin/for-sale-publish/">', '</a>') . '</p>';
    }

    // The page's own table, for signed-in users only, with the minimum offer
    if (!$rows) {

        echo $layout->emptyState('bi-shop', _('No domains are for sale'), _('Mark a domain as for sale on its edit page, or several at once with the Bulk Updater.'));

    } else { ?>

        <?php // The table's scroll box, for when JavaScript is off (domainmodTable() gives DataTables its own) ?>
        <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('Domains for Sale'), ENT_QUOTES, 'UTF-8'); ?>">
        <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
            <thead>
            <tr>
                <th><?php echo _('Domain'); ?></th>
                <th class="domainmod-col-amount"><?php echo _('Asking Price'); ?></th>
                <th class="domainmod-col-amount"><?php echo _('Minimum Offer'); ?></th>
                <th><?php echo _('Listed On'); ?></th><?php
                if ($offers_available) { ?>
                <th><?php echo _('Offers'); ?></th>
                <th class="domainmod-col-amount"><?php echo htmlspecialchars(_('Highest Offer') . ' (' . ($_SESSION['s_default_currency'] ?? '') . ')', ENT_QUOTES, 'UTF-8'); ?></th><?php
                } ?>
            </tr>
            </thead>
            <tbody><?php
            foreach ($rows as $row) {
                $price = function ($amount) use ($row, $currency) {
                    if (DomainMOD\DomainInvesting::isZero($amount) || $row['currency'] === '') return '';
                    return htmlspecialchars($currency->format((float) $amount, html_entity_decode($row['symbol'], ENT_QUOTES, 'UTF-8'),
                        $row['symbol_order'], $row['symbol_space']) . ' ' . $row['currency'], ENT_QUOTES, 'UTF-8');
                };
                $listed = array();
                foreach ($row['listings'] as $listing) $listed[] = DomainMOD\DomainInvesting::listingLink($listing['name'], $listing['url']); ?>
                <tr>
                    <td><a href="edit.php?did=<?php echo (int) $row['id']; ?>"><?php echo $layout->ltr(html_entity_decode($row['domain'], ENT_QUOTES, 'UTF-8')); ?></a></td>
                    <td data-order="<?php echo DomainMOD\DomainInvesting::priceOrder($row, 'asking_price', $price_sorts[(int) $row['id']] ?? null); ?>"><?php echo $price($row['asking_price']) !== '' ? $price($row['asking_price']) : htmlspecialchars(_('Make an offer'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td data-order="<?php echo DomainMOD\DomainInvesting::priceOrder($row, 'min_offer', $price_sorts[(int) $row['id']] ?? null); ?>"><?php echo $price($row['min_offer']) !== '' ? $price($row['min_offer']) : '-'; ?></td>
                    <td><?php echo $listed ? implode(', ', $listed) : '-'; ?></td><?php
                    if ($offers_available) {
                        $offer_summary = $offer_summaries[(int) $row['id']] ?? null;
                        $highest_text = $offer_summary === null ? '' : DomainMOD\DomainOffers::highestText($offer_summary['offer_rows'],
                            $offer_summary['highest'], $_SESSION, $currency); ?>
                    <td data-order="<?php echo $offer_summary === null ? 0 : (int) $offer_summary['count']; ?>"><?php echo $offer_summary === null ? '-' : number_format((int) $offer_summary['count']); ?></td>
                    <td data-order="<?php echo DomainMOD\DomainOffers::highestOrder($offer_summary); ?>"><?php echo $highest_text !== '' ? htmlspecialchars($highest_text, ENT_QUOTES, 'UTF-8') : '-'; ?></td><?php
                    } ?>
                </tr><?php
            } ?>
            </tbody>
        </table>
        </div><?php

    }

    // What the public files leave out, and why (beside the preview, never in it)
    if ($built['no_host']) {

        echo '<div class="alert alert-warning">' . htmlspecialchars(DomainMOD\ForSaleList::problemText(DomainMOD\ForSaleList::LEFT_OUT_NO_HOST), ENT_QUOTES, 'UTF-8') . '</div>';

    } elseif ($built['left_out']) {

        echo '<h2 class="h5 mt-4">' . htmlspecialchars(_('Listing links left out of the public files'), ENT_QUOTES, 'UTF-8') . '</h2><ul>';
        foreach ($built['left_out'] as $left_out) {
            echo '<li>' . $layout->ltr(html_entity_decode($left_out['domain'], ENT_QUOTES, 'UTF-8')) . ', <bdi>' . $left_out['name'] . '</bdi>: '
                . '<bdi dir="ltr">' . htmlspecialchars($left_out['url'], ENT_QUOTES, 'UTF-8') . '</bdi> ('
                . htmlspecialchars(DomainMOD\ForSaleList::problemText($left_out['reason']), ENT_QUOTES, 'UTF-8') . ')</li>';
        }
        echo '</ul>';

    }

    // The page's text and language, install-wide, so only an administrator can change them
    echo '<h2 class="h5 mt-4">' . htmlspecialchars(_("The Page's Text"), ENT_QUOTES, 'UTF-8') . '</h2>';
    if ($is_admin && ($_SESSION['s_read_only'] ?? '') != '1') {

        echo $form->showFormTop('');
        echo $form->showInputText('new_title', _('Title') . ' (' . DomainMOD\ForSaleList::MAX_TITLE . ')', htmlspecialchars(sprintf(_('Optional. Blank shows "%s".'), _('Domains for Sale')), ENT_QUOTES, 'UTF-8'), $new_title, DomainMOD\ForSaleList::MAX_TITLE, '', '', '', '');
        echo $form->showInputTextarea('new_intro', _('Introduction') . ' (' . DomainMOD\ForSaleList::MAX_INTRO . ')', htmlspecialchars(_('Optional. Shown above the list.'), ENT_QUOTES, 'UTF-8'), $new_intro, '', '', '');
        echo $form->showInputText('new_contact', _('Contact Line') . ' (' . DomainMOD\ForSaleList::MAX_CONTACT . ')', htmlspecialchars(_('Optional. Shown below the list, such as the email address buyers should use.'), ENT_QUOTES, 'UTF-8'), $new_contact, DomainMOD\ForSaleList::MAX_CONTACT, '', '', '', '');
        echo $form->showDropdownTop('new_language', _('Page Language'), '', '', '');
        foreach ($languages as $language_code => $language_name) {
            echo $form->showDropdownOption(htmlspecialchars($language_code, ENT_QUOTES, 'UTF-8'), $language_name, $new_language);
        }
        echo $form->showDropdownBottom('', 'new_language');
        echo '<p class="form-text">' . htmlspecialchars(_("These are the only things you add to the public files. They're plain text, shown as typed."), ENT_QUOTES, 'UTF-8') . '</p>';
        echo $form->showSubmitButton(_('Save'), '', '');
        echo $form->showFormBottom('');

    } else {

        echo '<p>' . htmlspecialchars(_("Only an administrator can change the page's title, introduction, contact line, and language."), ENT_QUOTES, 'UTF-8') . '</p>';

    }

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
