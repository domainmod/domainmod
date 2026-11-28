<?php
/**
 * /admin/maintenance/clear-history.php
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
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-maintenance-clear-history.inc.php';

/*
 * Clear Change History (see DomainMOD\ChangeHistoryClear): an administrator removes the history by hand, Everything or
 * Everything before a date, after a red warning and a typed confirmation word. A GET shows the form, and only a POST
 * with a valid CSRF field clears anything. Who may is decided only by the live flags (System::authFlags(), read from the
 * database on each request, on the GET and again on the POST), never the session's copies, so an administrator demoted
 * or made read-only while signed in can't clear anything on their next request.
 */
$system->authCheck();
$pdo = $deeb->cnxx;
$flags = $system->authFlags();
if ($flags['admin'] !== 1 || $flags['read_only'] !== 0) {
    $_SESSION['s_message_danger'] = ($_SESSION['s_message_danger'] ?? '') . _('You are not authorized to perform that action.') . '<BR>';
    header('Location: ' . WEB_ROOT . '/admin/');
    exit;
}

$history_available = DomainMOD\ChangeHistory::isAvailable($pdo);
$demo = defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true;
$zone = $_SESSION['s_default_timezone'] ?? 'UTC';
$history_clear = new DomainMOD\ChangeHistoryClear($pdo);
$choices = array('scope' => '', 'date' => '', 'cutoff' => null, 'errors' => array());

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $csrf = new DomainMOD\Csrf();
    $csrf->check(WEB_ROOT . '/admin/maintenance/clear-history.php');

    // Before the database update, and on the demo, a POST does nothing: the page shows its line, as on a GET
    if ($history_available && !$demo) {

        $choices = DomainMOD\ChangeHistoryClear::checkChoices(array('scope' => $_POST['scope'] ?? null, 'date' => $_POST['datepick'] ?? null), $zone);
        foreach ($choices['errors'] as $error_field => $error_message) {
            $form->addFieldError($error_field === 'date' ? 'datepick' : $error_field, $error_message);
        }
        if (!DomainMOD\ChangeHistoryClear::confirmed($_POST['confirm'] ?? null)) {
            $form->addFieldError('confirm', sprintf(_('Type %s exactly to clear the Change History.'), DomainMOD\ChangeHistoryClear::word()));
            $choices['errors']['confirm'] = true;
        }

        // A refused POST draws the form again with its errors, and clears nothing. One that runs a clear (finished,
        // part-way, or with nothing to clear) comes back to the page's GET with its result, so a refresh can't send it
        // again.
        if (!$choices['errors']) {
            $run = $history_clear->run($choices['scope'], $choices['cutoff'], (int) $_SESSION['s_user_id'], DomainMOD\ChangeHistory::CLEAR_BUDGET);
            $message_key = in_array($run['result'], array('done', 'nothing'), true) ? 's_message_success' : 's_message_danger';
            $_SESSION[$message_key] = ($_SESSION[$message_key] ?? '') . DomainMOD\ChangeHistoryClear::resultMessage($run) . '<BR>';
            header('Location: ' . WEB_ROOT . '/admin/maintenance/clear-history.php');
            exit;
        }

    }

}

// The preview: how many changes each choice would remove, by the removal's own rule (an estimate, since changes keep
// arriving). Everything before a date is counted once a valid date has been chosen.
$preview_all = null;
$preview_before = null;
if ($history_available && !$demo) {
    $preview_all = $history_clear->count(null, $history_clear->highestId());
    if ($choices['cutoff'] !== null) $preview_before = $history_clear->count($choices['cutoff'], null);
}
// The date picker stops at today in the viewer's time zone, as the date's check does (see checkChoices())
$date_picker_max = (new DateTime('now', DomainMOD\Time::zone($zone)))->format('Y-m-d');
$preview = function ($count) {
    return sprintf(ngettext('About %s change would be removed.', 'About %s changes would be removed.', $count), number_format($count));
};
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
    <?php require_once DIR_INC . '/layout/date-picker-head.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php
if (!$history_available) { ?>

    <p><?php echo _('Clearing the Change History becomes available after the next database update.'); ?></p><?php

} elseif ($demo) { ?>

    <p><?php echo _("The Change History can't be cleared on the demo."); ?></p><?php

} else {

    ob_start(); ?>
    <div class="domainmod-span-all alert alert-danger d-flex align-items-start gap-2 py-2" id="domainmod-clear-history-warning">
        <i class="bi bi-exclamation-triangle-fill domainmod-message-icon" aria-hidden="true"></i>
        <div class="domainmod-message-text"><?php echo sprintf(htmlspecialchars(_("Clearing the Change History permanently deletes the changes you choose for every user. It can't be undone, and the only way to get them back is to restore a backup. %sMake a backup first%s."), ENT_QUOTES, 'UTF-8'), '<a class="alert-link" href="' . htmlspecialchars(WEB_ROOT . '/admin/backup/', ENT_QUOTES, 'UTF-8') . '">', '</a>'); ?></div>
    </div>
    <div class="domainmod-span-all"><?php
    echo $form->showRadioTop(_('What to Clear'), '', '');
    echo $form->showRadioOption('scope', 'all', _('Everything'), $choices['scope'] === '' ? 'all' : $choices['scope'], '', '');
    echo $form->showRadioOption('scope', 'before', _('Everything before'), $choices['scope'], '', '');
    echo $form->showRadioBottom('');
    echo $form->errorFeedback('scope');
    echo $form->showInputText('datepick', _('Date') . ' (YYYY-MM-DD)', '', $choices['date'], '10', '', '', '', '');
    ?>
    <p class="form-text"><?php echo htmlspecialchars(sprintf(_('%1$s: %2$s'), _('Everything'), $preview($preview_all)), ENT_QUOTES, 'UTF-8'); ?><?php
    if ($preview_before !== null) { ?><br><?php echo htmlspecialchars(sprintf(_('%1$s: %2$s'), sprintf(_('Everything before %s'), $choices['date']), $preview($preview_before)), ENT_QUOTES, 'UTF-8'); } ?></p><?php
    echo $form->showInputText('confirm', sprintf(_('Type %s to confirm'), htmlspecialchars(DomainMOD\ChangeHistoryClear::word(), ENT_QUOTES, 'UTF-8')), '', '', '50', '', '1', '', '');
    ?>
    </div>
    <div class="domainmod-span-all mb-3"><button type="submit" class="btn btn-danger domainmod-css-button"><?php echo _('Clear Change History'); ?></button></div><?php
    $clear_fields = ob_get_clean(); ?>
    <form method="post" class="domainmod-form">
    <?php echo $form->showCsrfField(); ?>
    <?php echo $layout->formSection(_('Clear Change History'), 'clear-history', $clear_fields); ?>
    </form><?php

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
<?php require_once DIR_INC . '/layout/date-picker-footer.inc.php'; ?>
</body>
</html>
