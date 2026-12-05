<?php
/**
 * /bulk/ssl/main/index.php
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
require_once __DIR__ . '/../../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$log = new DomainMOD\Log('/bulk/ssl/main/index.php');
$layout = new DomainMOD\Layout();
$date = new DomainMOD\Date();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

$timestamp = $time->stamp();
$timestamp_basic = $time->userToday();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/bulk-ssl-main.inc.php';

$system->authCheck();
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');
$pdo = $deeb->cnxx;

$bulk = new DomainMOD\SslBulk($pdo);
$ssl_queue = new DomainMOD\SslQueue();
$ssl_refresh = new DomainMOD\SslRefresh();
// How lines and names are compared (see DomainMOD\SslBulk::matchKey()), and which certificates Refresh SSL Certificates
// reads
$ascii = function ($plain) use ($ssl_queue) {
    return $ssl_queue->asciiHostname($plain);
};
$host_check = function ($plain, $domain_name) use ($ssl_refresh) {
    return $ssl_refresh->hostCheck($plain, $domain_name);
};
$esc = function ($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};
// Stored text (Sanitize::text()) escaped once for the page
$esc_stored = function ($text) use ($esc) {
    return $esc(htmlspecialchars_decode((string) $text, ENT_QUOTES));
};

$action = is_string($_REQUEST['action'] ?? null) ? $_REQUEST['action'] : '';
// Directions to the Administration pages are only for administrators, who can open them (the current flag, not the one
// saved at sign-in)
$is_admin = (int) ($system->authFlags()['admin'] ?? 0) === 1;
$step = is_string($_POST['step'] ?? null) ? $_POST['step'] : '';
$action_names = DomainMOD\SslBulk::actionNames();

// Refresh from Each Site is offered only once the 5.0.0 update has run, never on the demo, and while its task is on
$refresh_offered = DomainMOD\SslRefresh::scheduleAvailable($pdo) && !(defined('DEMO_INSTALLATION') && DEMO_INSTALLATION == true);

// The Order Expiry Date actions are offered only once the 5.01.0 update has run (an apply checks again, under its own
// transaction, and says so if a restore took the columns away after the preview)
$order_dates_available = DomainMOD\SslOrderDate::isAvailable($pdo);
$order_action = in_array($action, DomainMOD\SslBulk::ORDER_DATE_ACTIONS, true);

// (An apply checks the task itself, under the scheduler row's lock, and says so if it was turned off after the preview,
// and Go Back drops its preview whatever the task's setting)
if (!DomainMOD\SslBulk::isAction($action)
    || ($action === 'RF' && (!$refresh_offered || (!in_array($step, array('apply', 'back'), true) && !$bulk->refreshTaskOn())))
    || ($order_action && !$order_dates_available && !in_array($step, array('apply', 'back'), true))) {

    if ($action === 'RF') $_SESSION['s_message_danger'] .= $esc(DomainMOD\SslBulk::refreshOffMessage($is_admin)) . '<BR>';
    if ($order_action) $_SESSION['s_message_danger'] .= $esc(DomainMOD\SslBulk::orderDateOffMessage($step === 'preview')) . '<BR>';
    header('Location: ../');
    exit;

}

// Both posts refuse a user who is read-only now, not only one who was at sign-in, so a user made read-only after a
// preview can't apply it
if ($_SERVER['REQUEST_METHOD'] == 'POST' && (int) ($system->authFlags()['read_only'] ?? 1) === 1) {

    $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
    header('Location: ../');
    exit;

}

// The custom SSL fields, for Update Custom SSL Field, and the Date ones, for Copy Order Expiry Date from a Custom Field
$ssl_fields = array();
if ($action === 'UCF' || $action === 'COF') {
    foreach ($pdo->query("
        SELECT id, `name`, field_name, type_id, description
        FROM ssl_cert_fields" . ($action === 'COF' ? "
        WHERE type_id = " . DomainMOD\SslBulk::DATE_FIELD_TYPE : "") . "
        ORDER BY `name`")->fetchAll() as $row) {
        $ssl_fields[(int) $row->id] = $row;
    }
}

$status_names = array(1 => _('Active'), 5 => _('Pending (Registration)'), 3 => _('Pending (Renewal)'),
    4 => _('Pending (Other)'), 0 => _('Expired'));

/*
 * The form as it was filled in, from the post: the list, the note, the date, the order date (Change Order Expiry Date,
 * read from its own box only: a missing box is an error, never a clear), the chosen asset or custom field, and the
 * custom field's value (a check box as '1' or '0'). A value that can't be used is kept as an error for its field.
 */
$posted_form = function (array $post) use ($action, $ssl_fields) {
    $f = array('list' => $post['raw_list'] ?? null, 'note' => $post['new_notes'] ?? '', 'date' => $post['datepick'] ?? '',
        'order_date' => $post[DomainMOD\SslOrderDate::FIELD] ?? '', 'asset_id' => $post['asset_id'] ?? '0',
        'field_id' => $post['field_id'] ?? ($_GET['field'] ?? '0'), 'custom_value' => '', 'errors' => array());
    if ($action === 'COE' && $post && !array_key_exists(DomainMOD\SslOrderDate::FIELD, $post)) $f['errors']['order_date'] = 'invalid';
    foreach (array('note', 'date', 'order_date', 'asset_id', 'field_id') as $key) {
        if (!is_string($f[$key])) {
            $f['errors'][$key] = 'invalid';
            $f[$key] = '';
        }
    }
    $field = $ssl_fields[(int) $f['field_id']] ?? null;
    if ($action === 'UCF' && $field) {
        if ((int) $field->type_id === 1) {
            $checked = DomainMOD\SslBulk::checkboxValue($post, (string) $field->field_name);
            if ($checked === null) $f['errors']['custom_value'] = 'invalid';
            $f['custom_value'] = $checked ?? '0';
        } else {
            $posted = $post['custom_fields'] ?? array();
            $value = is_array($posted) ? ($posted[(string) $field->field_name] ?? '') : null;
            if (!is_string($value)) {
                $f['errors']['custom_value'] = 'invalid';
                $value = '';
            }
            $f['custom_value'] = $value;
        }
    }
    return $f;
};

/*
 * Checks a filled-in form and builds its preview: the preview's data (saved under a token), or null with the mistakes
 * marked on the form
 */
$build_preview = function (array $f) use ($action, $bulk, $form, $date, $sanitize, $ascii, $host_check, $ssl_fields, $pdo) {

    $ok = true;
    // A custom field value's mistake shows under its own input
    $field = $ssl_fields[(int) $f['field_id']] ?? null;
    $custom_input = $field ? DomainMOD\CustomField::inputName($field->field_name) : 'field_id';
    foreach ($f['errors'] as $key => $error) {
        $form->addFieldError(array('list' => 'raw_list', 'note' => 'new_notes', 'date' => 'datepick', 'order_date' => DomainMOD\SslOrderDate::FIELD,
            'asset_id' => 'asset_id', 'field_id' => 'field_id')[$key] ?? $custom_input, DomainMOD\SslBulk::rawValueMessage($error));
        $ok = false;
    }

    list($raw_list, $list_error) = DomainMOD\SslBulk::rawValue($f['list'], false, false);
    $lines = array();
    if ($list_error !== '') {
        $form->addFieldError('raw_list', $list_error === 'missing' ? DomainMOD\SslBulk::listMessage('') : DomainMOD\SslBulk::rawValueMessage($list_error));
        $ok = false;
    } else {
        list($lines, $parse_error) = DomainMOD\SslBulk::parseList($raw_list, $ascii);
        if ($parse_error !== '' || !$lines) {
            $form->addFieldError('raw_list', DomainMOD\SslBulk::listMessage($parse_error));
            $ok = false;
        }
    }

    list($raw_note, $note_error) = DomainMOD\SslBulk::rawValue($f['note'], true, true);
    if ($note_error !== '') {
        $form->addFieldError('new_notes', DomainMOD\SslBulk::rawValueMessage($note_error));
        $ok = false;
    } elseif ($action === 'AN' && trim($raw_note) === '') {
        $form->addFieldError('new_notes', _('Enter the new Note'));
        $ok = false;
    }
    $note = $raw_note === '' ? '' : $sanitize->text($raw_note);

    $values = array('note' => $note, 'date' => '', 'asset_id' => 0, 'custom_value' => '');
    if ($action === 'FR' || $action === 'CED') {
        // Exactly YYYY-MM-DD (checkDateFormat()'s pattern lets a trailing line break through)
        if (!preg_match('/^\d{4}-\d{2}-\d{2}\z/', (string) $f['date']) || !$date->checkDateFormat((string) $f['date'])) {
            $form->addFieldError('datepick', _('The expiry date you entered is invalid'));
            $ok = false;
        }
        $values['date'] = (string) $f['date'];
    }
    if ($action === 'COE' && !isset($f['errors']['order_date'])) {
        // An empty box clears the order date, and anything else has to be a valid order date
        if ((string) $f['order_date'] !== '' && !DomainMOD\SslOrderDate::isValid((string) $f['order_date'])) {
            $form->addFieldError(DomainMOD\SslOrderDate::FIELD, DomainMOD\SslOrderDate::invalidMessage());
            $ok = false;
        }
        $values['date'] = (string) $f['order_date'];
    }

    $asset = null;
    $asset_labels = array('CPC' => _('Category'), 'CIP' => _('IP Address'), 'CSA' => _('SSL Provider Account'),
        'CT' => _('Certificate Type'), 'COF' => _('Custom Field'));
    if (isset($asset_labels[$action])) {
        $values['asset_id'] = (int) $f['asset_id'];
        $asset = $values['asset_id'] > 0 ? $bulk->readAsset($action, $values['asset_id']) : null;
        if ($asset === null) {
            $form->addFieldError('asset_id', sprintf(_('Please choose the new %s'), $asset_labels[$action]));
            $ok = false;
        }
    }
    if ($action === 'UCF') {
        $values['asset_id'] = (int) $f['field_id'];
        $asset = isset($ssl_fields[$values['asset_id']]) ? $bulk->readAsset('UCF', $values['asset_id']) : null;
        if ($asset === null) {
            $form->addFieldError('field_id', sprintf(_('Please choose the new %s'), _('Custom Field')));
            $ok = false;
        } elseif (!isset($f['errors']['custom_value'])) {
            $error = DomainMOD\SslBulk::customValueError((int) $asset['type_id'], (string) $f['custom_value']);
            if ($error !== '') {
                $form->addFieldError(DomainMOD\CustomField::inputName($asset['field_name']), $error);
                $ok = false;
            }
            $values['custom_value'] = (string) $f['custom_value'];
        }
    }

    if (!$ok) return null;

    $all = $bulk->readCertificates();
    list($matched, $unmatched) = DomainMOD\SslBulk::match($lines, $all, $ascii);
    if (count($matched) > DomainMOD\SslBulk::MAX_MATCHES) {
        $form->addFieldError('raw_list', sprintf(ngettext('The list matches %1$s SSL certificate, more than the %2$s one run can change. Please narrow the list.',
            'The list matches %1$s SSL certificates, more than the %2$s one run can change. Please narrow the list.', count($matched)),
            number_format(count($matched)), number_format(DomainMOD\SslBulk::MAX_MATCHES)));
        return null;
    }

    /*
     * Copy Order Expiry Date from a Custom Field: the field's definition and its values read together, the definition
     * shared-locked so it can't be deleted in between. A field (or its data column) gone meanwhile is a stale choice.
     */
    $sources = array();
    $copies = array();
    if ($action === 'COF') {
        try {
            $pdo->beginTransaction();
            $asset_now = $bulk->readAsset('COF', $values['asset_id'], true);
            if ($asset_now !== null && $asset_now === $asset) {
                $sources = $bulk->readFieldValues((string) $asset['field_name'], array_keys($matched));
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $asset_now = null;
        }
        if ($asset_now === null || $asset_now !== $asset) {
            $form->addFieldError('asset_id', _('That custom field changed or no longer exists. Please choose it again.'));
            return null;
        }
        $copies = DomainMOD\SslBulk::copyDates($sources);
    }

    $rows = array();
    $queued = array();
    $reasons = array();
    foreach ($matched as $id => $line) {
        $rows[$id] = $all[$id];
        if ($action === 'RF') {
            list($is_queued, $reason) = DomainMOD\SslBulk::refreshDecision($all[$id], $host_check, time());
            if ($is_queued) {
                $queued[] = (int) $id;
            } else {
                $reasons[$id] = $reason;
            }
        }
    }

    $form_kept = $f;
    unset($form_kept['errors']);
    // The list's lines too, so a delete can match them again under its locks (see DomainMOD\SslBulk::apply())
    return array('action' => $action, 'form' => $form_kept, 'values' => $values, 'asset' => $asset, 'rows' => $rows,
        'order' => array_keys($matched), 'lines' => $matched, 'unmatched' => $unmatched, 'queued' => $queued,
        'reasons' => $reasons, 'sources' => $sources, 'copies' => $copies, 'list_lines' => $lines);
};

$f = $posted_form(array());
$preview = null;
$token = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $step === 'preview') {

    $f = $posted_form($_POST);
    $preview = $build_preview($f);
    if ($preview !== null) $token = DomainMOD\SslBulk::saveToken($_SESSION, (int) $_SESSION['s_user_id'], $preview, time());

} elseif ($_SERVER['REQUEST_METHOD'] == 'POST' && ($step === 'apply' || $step === 'back')) {

    $posted_token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
    list($saved, $token_error) = DomainMOD\SslBulk::readToken($_SESSION, $posted_token, (int) $_SESSION['s_user_id'], time());

    if ($token_error !== '' || $saved['action'] !== $action) {

        $_SESSION['s_message_danger'] .= DomainMOD\SslBulk::tokenMessage($token_error) . '<BR>';

    } elseif ($step === 'back') {

        // The form as it was, and the preview can't be applied from another tab once it's being changed
        DomainMOD\SslBulk::dropToken($_SESSION, $posted_token);
        $f = $saved['form'] + array('errors' => array());

    } else {

        try {

            list($outcome, $details) = $bulk->apply($saved, (int) $_SESSION['s_user_id'], $timestamp, $timestamp_basic,
                $host_check, $ssl_queue, null, $ascii);

        } catch (Throwable $e) {

            // Nothing was written (the apply rolled back), and the preview can't be applied again without a fresh one
            DomainMOD\SslBulk::dropToken($_SESSION, $posted_token);

            $log_message = 'Unable to update SSL certificates in bulk';
            $log_extra = array('Error' => $e);
            $log->critical($log_message, $log_extra);

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

        if ($outcome === 'busy') {

            // The same preview, which can be applied again
            $_SESSION['s_message_danger'] .= _('Someone else was changing the same records at the same time, so nothing was changed. Please apply it again.') . '<BR>';
            $preview = $saved;
            $token = $posted_token;

        } else {

            DomainMOD\SslBulk::dropToken($_SESSION, $posted_token);

            if ($outcome === 'done') {

                $count = (int) $details['count'];

                if ($action === 'CSA' || $action === 'CT' || $action === 'DD') {
                    $_SESSION['s_missing_ssl_fees'] = $system->checkForRows((new DomainMOD\QueryBuild())->missingFees('ssl_certs'));
                }
                if ($action === 'DD') $system->checkExistingAssets();

                if ($action === 'DD') {
                    $message = sprintf(ngettext('%s SSL certificate was deleted.', '%s SSL certificates were deleted.', $count), number_format($count));
                } elseif ($action === 'RF') {
                    $message = sprintf(ngettext('%s SSL certificate is now due for Refresh SSL Certificates.', '%s SSL certificates are now due for Refresh SSL Certificates.', $count), number_format($count))
                        . ' ' . _('The task works through due certificates a few at a time on each run, and checks each one again at its turn, so one that no longer qualifies by then is skipped.');
                } else {
                    $message = sprintf(ngettext('%s SSL certificate was updated.', '%s SSL certificates were updated.', $count), number_format($count));
                }
                $_SESSION['s_message_success'] .= $esc($message) . '<BR>';

                $no_fee = (int) ($details['no_fee'] ?? 0);
                if ($no_fee > 0) {
                    $_SESSION['s_message_warning'] = ($_SESSION['s_message_warning'] ?? '') . $esc(sprintf(ngettext('%s of these SSL certificates now has no fee, so it\'s saved without a cost and left out of cost totals until its fee is added.',
                        '%s of these SSL certificates now have no fee, so they\'re saved without a cost and left out of cost totals until their fees are added.', $no_fee), number_format($no_fee)))
                        . ' <a href="' . $esc(WEB_ROOT . '/reporting/ssl/provider-fees.php?all=0#missing') . '">' . $esc(_('View the missing fees')) . '</a>.<BR>';
                }

                header('Location: index.php?action=' . $action);
                exit;

            } elseif ($outcome === 'order_off') {

                $_SESSION['s_message_danger'] .= $esc(DomainMOD\SslBulk::orderDateOffMessage(true)) . '<BR>';
                header('Location: ../');
                exit;

            } elseif ($outcome === 'task_off') {

                $_SESSION['s_message_danger'] .= $esc(DomainMOD\SslBulk::refreshOffMessage($is_admin, true)) . '<BR>';
                header('Location: ../');
                exit;

            } elseif ($outcome === 'gone') {

                $_SESSION['s_message_danger'] .= _('What you chose no longer exists, so nothing was changed. Please choose again.') . '<BR>';
                $f = $saved['form'] + array('errors' => array());

            } else {

                // A certificate or the chosen asset changed since the preview: a fresh preview of the same form
                $_SESSION['s_message_danger'] .= _('The matches changed since the preview, so nothing was changed. Please check this fresh preview.') . '<BR>';
                $f = $saved['form'] + array('errors' => array());
                $preview = $build_preview($f);
                if ($preview !== null) $token = DomainMOD\SslBulk::saveToken($_SESSION, (int) $_SESSION['s_user_id'], $preview, time());

            }

        }

    }

}

$breadcrumb_text = $esc($action_names[$action]);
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
<?php echo $layout->pageSwitch(array(_('Domains') => '/bulk/', _('SSL Certificates') => '/bulk/ssl/'), _('SSL Certificates')); ?>
<?php
if ($preview !== null) {

    // The preview: what matched, what didn't, and what the action will do
    $rows = $preview['rows'];
    $count = count($rows);
    echo '<h2 class="h5">' . $breadcrumb_text . '</h2>';

    $values = $preview['values'];
    $asset = $preview['asset'];
    // What the action will do, as HTML: the translated text escaped, with each value set apart for right-to-left
    // languages (dates and hostnames left to right, names in their own direction)
    $ltr = function ($text) use ($layout) {
        return $layout->ltr($text);
    };
    $bdi = function ($stored) use ($esc) {
        return '<bdi>' . $esc(htmlspecialchars_decode((string) $stored, ENT_QUOTES)) . '</bdi>';
    };
    if ($action === 'FR') {
        $what = sprintf($esc(_('Set the expiry date to %s, mark as Active, and add a renewal line to the notes.')), $ltr($values['date']));
    } elseif (isset(DomainMOD\SslBulk::STATUS_ACTIONS[$action])) {
        $what = $esc(sprintf(_('Change the status to %s.'), $status_names[DomainMOD\SslBulk::STATUS_ACTIONS[$action]]));
    } elseif ($action === 'CPC') {
        $what = sprintf($esc(_('Change Category to %s.')), $bdi($asset['name']));
    } elseif ($action === 'CIP') {
        $what = sprintf($esc(_('Change IP Address to %s.')), $bdi($asset['name']) . ' (' . $ltr(htmlspecialchars_decode($asset['ip'], ENT_QUOTES)) . ')');
    } elseif ($action === 'CED') {
        $what = sprintf($esc(_('Change Expiry Date to %s.')), $ltr($values['date']));
    } elseif ($action === 'COE') {
        $what = $values['date'] === '' ? $esc(_('Clear the Order Expiry Date.'))
            : sprintf($esc(_('Set the Order Expiry Date to %s.')), $ltr($values['date']));
    } elseif ($action === 'COF') {
        $will_copy = count(array_filter($preview['copies'], 'strlen'));
        $will_skip = count($preview['copies']) - $will_copy;
        // TRANSLATORS: %s is a Date custom SSL field's name.
        $what = sprintf($esc(_("Copy each certificate's %s into its Order Expiry Date.")), $bdi($asset['name']))
            . ' ' . $esc(sprintf(ngettext('%s SSL certificate will be updated.', '%s SSL certificates will be updated.', $will_copy), number_format($will_copy)));
        if ($will_skip > 0) {
            $what .= ' ' . $esc(sprintf(ngettext('%s SSL certificate has no valid date in that field and will be skipped.',
                '%s SSL certificates have no valid date in that field and will be skipped.', $will_skip), number_format($will_skip)));
        }
    } elseif ($action === 'CSA') {
        $what = sprintf($esc(_('Change SSL Provider Account to %s.')), $bdi($asset['provider_name']) . ', ' . $bdi($asset['owner_name'])
            . ' (' . $bdi($asset['username']) . ')') . ' ' . $esc(_("Each certificate's fee is worked out again from the new provider and its type."));
    } elseif ($action === 'CT') {
        $what = sprintf($esc(_('Change Certificate Type to %s.')), $bdi($asset['type']))
            . ' ' . $esc(_("Each certificate's fee is worked out again from its provider and the new type."));
    } elseif ($action === 'UCF') {
        $shown = (int) $asset['type_id'] === 1 ? $esc($values['custom_value'] === '1' ? _('Checked') : _('Not checked'))
            : ($values['custom_value'] === '' ? $esc(_('(empty)')) : '<bdi class="domainmod-history-text">' . $esc($values['custom_value']) . '</bdi>');
        // TRANSLATORS: %1$s is a custom field's name, and %2$s is its new value.
        $what = sprintf($esc(_('Change %1$s to %2$s.')), $bdi($asset['name']), $shown);
    } elseif ($action === 'RF') {
        $what = $esc(sprintf(ngettext('%s SSL certificate will be made due for Refresh SSL Certificates to check.',
            '%s SSL certificates will be made due for Refresh SSL Certificates to check.', count($preview['queued'])),
            number_format(count($preview['queued']))));
    } elseif ($action === 'DD') {
        $what = $esc(sprintf(ngettext("%s SSL certificate and its custom field data will be deleted. This can't be undone.",
            "%s SSL certificates and their custom field data will be deleted. This can't be undone.", $count), number_format($count)));
    } else {
        $what = $esc(_("Add the note at the top of each certificate's notes."));
    }

    if ($count === 0) {

        echo '<p>' . $esc(_('Nothing on the list matched an SSL certificate.')) . '</p>';

    } else {

        if ($action === 'DD') {
            echo '<div class="alert alert-danger d-flex align-items-start gap-2 py-2">'
                . '<i class="bi bi-exclamation-triangle-fill domainmod-message-icon" aria-hidden="true"></i>'
                . '<div class="domainmod-message-text">' . $what . '</div></div>';
        } else {
            echo '<p>' . $esc(sprintf(ngettext('%s SSL certificate matched.', '%s SSL certificates matched.', $count), number_format($count))) . ' ' . $what . '</p>';
        }
        // The note as it'll be saved (stored escaped, so it's shown unescaped once), keeping its line breaks and spaces
        // as the Change History's notes do, to check before it goes on every certificate
        if ($values['note'] !== '') {
            if ($action === 'COF') {
                echo '<p>' . $esc(_("The note is added at the top of the notes of each certificate that's updated.")) . '</p>';
            } elseif ($action !== 'AN') {
                echo '<p>' . $esc(_('The note is added at the top of each certificate\'s notes.')) . '</p>';
            }
            echo '<div class="border rounded p-2 mb-3 small" dir="auto"><div class="fw-semibold">' . $esc(_('Note')) . '</div>'
                . '<div class="domainmod-history-text">' . $esc_stored($values['note']) . '</div></div>';
        }

        // TRANSLATORS: the heading of the Bulk Updater preview's table of matched SSL certificates
        echo '<div class="table-responsive mb-3" tabindex="0" role="region" aria-labelledby="ssl-bulk-preview-caption">'
            . '<table class="table table-sm table-striped mb-0 domainmod-table-start">'
            . '<caption id="ssl-bulk-preview-caption" class="visually-hidden">' . $esc(_('The SSL certificates that matched')) . '</caption>'
            . '<thead><tr><th scope="col" class="text-nowrap">' . $esc(_('Matched Line')) . '</th><th scope="col" class="text-nowrap">' . $esc(_('Host') . ' / ' . _('Label')) . '</th>'
            . '<th scope="col" class="text-nowrap">' . $esc(_('Domain')) . '</th><th scope="col" class="text-nowrap">' . $esc(_('SSL Provider')) . '</th>'
            . '<th scope="col" class="text-nowrap">' . $esc(_('SSL Provider Account')) . '</th><th scope="col" class="text-nowrap">' . $esc(_('Certificate Type')) . '</th>'
            . '<th scope="col" class="text-nowrap">' . $esc(_('Expiry Date')) . '</th>'
            . ($order_action ? '<th scope="col" class="text-nowrap">' . $esc(_('Order Expiry Date')) . '</th>' : '')
            . '<th scope="col" class="text-nowrap">' . $esc(_('Certificate Status')) . '</th>'
            . ($action === 'RF' ? '<th scope="col" class="text-nowrap">' . $esc(_('Refresh')) . '</th>' : '')
            . ($action === 'COF' ? '<th scope="col" class="text-nowrap">' . $esc(_('New Order Expiry Date')) . '</th>' : '') . '</tr></thead><tbody>';
        foreach ($preview['order'] as $id) {
            $row = $rows[$id];
            $status = (int) $row['active'];
            $refresh_cell = '';
            if ($action === 'RF') {
                $reason = $preview['reasons'][$id] ?? '';
                if ($reason === '') {
                    $refresh_cell = $esc(_('Will be made due'));
                } else {
                    // refusalMessage() is already escaped, with the names set apart for right-to-left languages
                    $why = $reason === 'status' ? $esc(DomainMOD\SslBulk::refreshStatusReason($order_dates_available))
                        : $ssl_refresh->refusalMessage($reason, htmlspecialchars_decode((string) $row['name'], ENT_QUOTES), (string) $row['domain']);
                    $refresh_cell = $esc(_("Won't be checked")) . '<br><span class="small text-body-secondary">' . $why . '</span>';
                }
                $refresh_cell = '<td>' . $refresh_cell . '</td>';
            }
            // The order date the certificate has now, and for Copy, the one it will get, or why it's skipped
            $order_cell = $order_action ? '<td class="text-nowrap">' . $esc(DomainMOD\SslOrderDate::shown($row['order_expiry_date'] ?? '')) . '</td>' : '';
            $copy_cell = '';
            if ($action === 'COF') {
                $copy = (string) ($preview['copies'][$id] ?? '');
                $copy_cell = '<td class="text-nowrap">' . ($copy !== '' ? $esc($copy) : $esc(_('Skipped (no valid date)'))) . '</td>';
            }
            echo '<tr><td dir="auto" class="text-nowrap">' . $esc_stored($preview['lines'][$id]) . '</td><td dir="auto" class="text-nowrap">' . $esc_stored($row['name']) . '</td>'
                . '<td dir="auto" class="text-nowrap">' . ($row['domain'] !== null ? $esc($row['domain']) : $esc(_('None'))) . '</td>'
                . '<td dir="auto">' . $esc_stored($row['provider_name']) . '</td><td dir="auto" class="text-nowrap">' . $esc_stored($row['account_username']) . '</td>'
                . '<td dir="auto">' . $esc_stored($row['type_name']) . '</td><td class="text-nowrap">' . $esc($row['expiry_date']) . '</td>' . $order_cell
                . '<td class="text-nowrap">' . $esc($status_names[$status] ?? (string) $status) . '</td>' . $refresh_cell . $copy_cell . '</tr>';
        }
        echo '</tbody></table></div>';

    }

    if ($preview['unmatched']) {
        echo '<h3 class="h6">' . $esc(sprintf(ngettext('%s line matched nothing', '%s lines matched nothing', count($preview['unmatched'])), number_format(count($preview['unmatched'])))) . '</h3><ul>';
        foreach ($preview['unmatched'] as $line) echo '<li dir="auto">' . $esc_stored($line) . '</li>';
        echo '</ul>';
    }

    echo $form->showFormTop('');
    echo $form->showInputHidden('action', $action);
    echo $form->showInputHidden('token', $token);
    // A delete's preview is its confirm step: Cancel goes back to the form, with the list, and the button says how many
    // it deletes (see DomainMOD\BulkDeleteConfirm)
    echo '<div class="domainmod-back-next"><button type="submit" name="step" value="back" class="btn btn-outline-secondary domainmod-css-button">'
        . '<i class="bi bi-arrow-left" aria-hidden="true"></i> ' . $esc($action === 'DD' ? _('Cancel') : _('Go Back')) . '</button>';
    if ($count > 0 && !($action === 'RF' && !$preview['queued']) && !($action === 'COF' && !array_filter($preview['copies'], 'strlen'))) {
        echo '<button type="submit" name="step" value="apply" class="btn btn-primary btn-danger domainmod-css-button">'
            . $esc($action === 'DD' ? DomainMOD\BulkDeleteConfirm::sslButton($count) : _('Apply')) . '</button>';
    }
    echo '</div>';
    echo $form->showFormBottom('');

} elseif ($action === 'COF' && !$ssl_fields) {

    // Copy Order Expiry Date from a Custom Field needs a Date custom SSL field
    echo '<h2 class="h5">' . $breadcrumb_text . '</h2>';
    echo '<p>' . $esc($is_admin ? _('There are no Date custom SSL fields to copy from. You can add them in Administration -> Custom SSL Fields.')
        : _('There are no Date custom SSL fields to copy from. An administrator can add them.')) . '</p>';
    echo '<div class="domainmod-back-next">' . $layout->linkButton('../', _('Go Back'), 'secondary', 'bi-arrow-left') . '</div>';

} elseif ($action === 'UCF' && !isset($ssl_fields[(int) $f['field_id']])) {

    // Update Custom SSL Field starts by choosing the field
    echo '<h2 class="h5">' . $breadcrumb_text . '</h2>';
    if (!$ssl_fields) {
        echo '<p>' . $esc($is_admin ? _('There are no custom SSL fields yet. You can add them in Administration -> Custom SSL Fields.')
            : _('There are no custom SSL fields yet. An administrator can add them.')) . '</p>';
        echo '<div class="domainmod-back-next">' . $layout->linkButton('../', _('Go Back'), 'secondary', 'bi-arrow-left') . '</div>';
    } else {
        echo '<form method="get" action="index.php" class="domainmod-form">';
        echo $form->showInputHidden('action', 'UCF');
        echo $form->showDropdownTop('field', _('Custom Field'), '', '1', '');
        echo $form->showDropdownOption('', _('Choose the Custom Field'), '');
        foreach ($ssl_fields as $id => $field) echo $form->showDropdownOption($id, $esc_stored($field->name), '');
        echo $form->showDropdownBottom('', 'field');
        echo '<div class="domainmod-back-next">' . $layout->linkButton('../', _('Go Back'), 'secondary', 'bi-arrow-left')
            . $form->showSubmitButton(_('Next Step'), '', '') . '</div>';
        echo '</form>';
    }

} else {

    // The form: the list, the action's fields, and the note
    echo $form->showFormTop('');
    echo $form->showInputHidden('action', $action);
    echo $form->showInputHidden('step', 'preview');
    $before_list = '<h2 class="h5">' . $breadcrumb_text . '</h2>';
    if ($action === 'DD') {
        $before_list .= '<div class="alert alert-danger d-flex align-items-start gap-2 py-2">'
            . '<i class="bi bi-exclamation-triangle-fill domainmod-message-icon" aria-hidden="true"></i>'
            . '<div class="domainmod-message-text">' . $esc(_("Deleting these SSL certificates also deletes their custom field data. If you don't want to remove them completely, you may be better off marking them as expired instead.")) . '</div></div>';
    }
    echo $form->showInputTextarea('raw_list', _('SSL certificates to update (one per line)'),
        $esc(_('Enter each certificate\'s Host / Label, or a domain to update every certificate linked to it. Each line has to match a whole name, and capital letters don\'t matter. Enter a subdomain separately to select the certificates linked to it.')),
        is_string($f['list']) ? $f['list'] : '', '1', $before_list, '');

    if ($action === 'FR' || $action === 'CED') {

        echo $form->showInputText('datepick', _('New Expiry Date') . ' (YYYY-MM-DD)', '', (string) $f['date'] !== '' ? (string) $f['date'] : $time->userDatePlusYears(1), '10', '', '1', '', '');

    } elseif ($action === 'COE') {

        echo DomainMOD\SslOrderDate::field($form, (string) $f['order_date'], null, _('Leave it empty to clear the Order Expiry Date.'),
            _('New Order Expiry Date'));

    } elseif ($action === 'COF') {

        // Only Date custom fields can be copied, and an empty or placeholder date is skipped
        echo $form->showDropdownTop('asset_id', _('Custom Field'), $esc(_("Each certificate's date in this field is copied into its Order Expiry Date. Certificates without a valid date in it are skipped.")), '1', '');
        echo $form->showDropdownOption('', _('Choose the Custom Field'), $f['asset_id']);
        foreach ($ssl_fields as $id => $field) echo $form->showDropdownOption($id, $esc_stored($field->name), $f['asset_id']);
        echo $form->showDropdownBottom('', 'asset_id');

    } elseif ($action === 'CPC') {

        echo $form->showDropdownTop('asset_id', _('New Category'), '', '1', '');
        echo $form->showDropdownOption('', _('Choose the Category'), $f['asset_id']);
        foreach ($pdo->query("SELECT id, `name` FROM categories ORDER BY `name`")->fetchAll() as $row) {
            echo $form->showDropdownOption($row->id, $esc_stored($row->name), $f['asset_id']);
        }
        echo $form->showDropdownBottom('', 'asset_id');

    } elseif ($action === 'CIP') {

        echo $form->showDropdownTop('asset_id', _('New IP Address'), '', '1', '');
        echo $form->showDropdownOption('', _('Choose the IP Address'), $f['asset_id']);
        foreach ($pdo->query("SELECT id, `name`, ip FROM ip_addresses ORDER BY `name`")->fetchAll() as $row) {
            echo $form->showDropdownOption($row->id, $esc_stored($row->name) . ' (' . $esc_stored($row->ip) . ')', $f['asset_id']);
        }
        echo $form->showDropdownBottom('', 'asset_id');

    } elseif ($action === 'CSA') {

        echo $form->showDropdownTop('asset_id', _('New SSL Provider Account'), '', '1', '');
        echo $form->showDropdownOption('', _('Choose the SSL Provider Account'), $f['asset_id']);
        foreach ($pdo->query("
            SELECT sa.id, sa.username, o.`name` AS o_name, sp.`name` AS sp_name
            FROM ssl_accounts AS sa
            JOIN owners AS o ON o.id = sa.owner_id
            JOIN ssl_providers AS sp ON sp.id = sa.ssl_provider_id
            ORDER BY sp_name, o_name, sa.username")->fetchAll() as $row) {
            echo $form->showDropdownOption($row->id, $esc_stored($row->sp_name) . ', ' . $esc_stored($row->o_name) . ' (' . $esc_stored($row->username) . ')', $f['asset_id']);
        }
        echo $form->showDropdownBottom('', 'asset_id');

    } elseif ($action === 'CT') {

        echo $form->showDropdownTop('asset_id', _('New Certificate Type'), '', '1', '');
        echo $form->showDropdownOption('', _('Choose the Certificate Type'), $f['asset_id']);
        foreach ($pdo->query("SELECT id, type FROM ssl_cert_types ORDER BY type")->fetchAll() as $row) {
            echo $form->showDropdownOption($row->id, $esc_stored($row->type), $f['asset_id']);
        }
        echo $form->showDropdownBottom('', 'asset_id');

    } elseif ($action === 'UCF') {

        $field = $ssl_fields[(int) $f['field_id']];
        echo $form->showInputHidden('field_id', (string) (int) $f['field_id']);
        $input = DomainMOD\CustomField::inputName($field->field_name);
        $label = $esc_stored($field->name);
        $description = $esc_stored($field->description);
        $type_id = (int) $field->type_id;
        if ($type_id === 1) {
            echo $form->showCheckbox($input, '1', $label, $description, $f['custom_value'], '', '');
        } elseif ($type_id === 3) {
            echo $form->showInputTextarea($input, $label, $description, $f['custom_value'], '', '', '');
        } else {
            $lengths = array(2 => '255', 4 => '10', 5 => '19', 6 => '255');
            echo $form->showInputText($input, $label, $description, $f['custom_value'], $lengths[$type_id] ?? '255', '', '', '', '', '', $type_id === 2 ? '' : 'ltr');
        }

    }

    if ($action !== 'DD' && $action !== 'RF') {
        echo $form->showInputTextarea('new_notes', $action === 'AN' ? _('Note') : _('Notes (will be added at the top of the current notes)'), '', (string) $f['note'], $action === 'AN' ? '1' : '', '', '');
    }

    echo '<div class="domainmod-back-next">' . $layout->linkButton('../', _('Go Back'), 'secondary', 'bi-arrow-left')
        . $form->showSubmitButton(_('Preview'), '', '') . '</div>';
    echo $form->showFormBottom('');

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<?php require_once DIR_INC . '/layout/date-picker-footer.inc.php'; ?>
</body>
</html>
