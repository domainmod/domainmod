<?php
/**
 * /bulk/subdomains/index.php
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
require_once __DIR__ . '/../../_includes/start-session.inc.php';
require_once __DIR__ . '/../../_includes/init.inc.php';
require_once DIR_INC . '/config.inc.php';
require_once DIR_INC . '/software.inc.php';
require_once DIR_ROOT . '/vendor/autoload.php';

$deeb = DomainMOD\Database::getInstance();
$system = new DomainMOD\System();
$log = new DomainMOD\Log('/bulk/subdomains/index.php');
$layout = new DomainMOD\Layout();
$form = new DomainMOD\Form();
$sanitize = new DomainMOD\Sanitize();
$unsanitize = new DomainMOD\Unsanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/bulk-subdomains.inc.php';

$system->authCheck();
$system->readOnlyCheck($_SERVER['HTTP_REFERER'] ?? '');
$pdo = $deeb->cnxx;

/*
 * The Bulk Updater's Add Subdomains (see DomainMOD\SubdomainBulk): a list of full hostnames, each placed under the most
 * specific stored domain it sits under, with the same IP address, hosting services, status, and notes. Preview shows
 * where each one goes and asks which domain row to use for a name stored on more than one, and Apply adds them all
 * from the preview kept in the session, or none.
 */
$available = DomainMOD\Subdomains::isAvailable($pdo);
$bulk = new DomainMOD\SubdomainBulk($pdo);
$generation = DomainMOD\RestoreGeneration::current();
$session_key = DomainMOD\SubdomainBulk::SESSION_KEY;
$menu_limit = DomainMOD\SubdomainBulk::menuLimit(ini_get('max_input_vars'));
$esc = function ($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};
// Stored text (Sanitize::text()) escaped once for the page
$esc_stored = function ($text) use ($esc, $unsanitize) {
    return $esc($unsanitize->text((string) $text));
};
$step = is_string($_POST['step'] ?? null) ? $_POST['step'] : '';
// The preview's buttons come after its choices, so a post PHP cut short there loses the button too: with the token
// posted but not the marker, it's treated as an Apply, which then shows the same preview with the incomplete message
if ($step === '' && isset($_POST['token']) && !isset($_POST[DomainMOD\DomainHostingLinks::MARKER])) $step = 'apply';
$user_id = (int) ($_SESSION['s_user_id'] ?? 0);

// Both posts refuse a user who is read-only now, not only one who was at sign-in, so a user made read-only after a
// preview can't apply it
if ($_SERVER['REQUEST_METHOD'] == 'POST' && (int) ($system->authFlags()['read_only'] ?? 1) === 1) {

    $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
    header('Location: ../');
    exit;

}

// The form as it was filled in: the list and the notes as typed, the IP address, the hosting services, and the status
$empty_form = array('list' => '', 'ip_id' => 0, 'service_ids' => array(), 'active' => DomainMOD\Subdomains::LIVE, 'notes' => '');
$f = $empty_form;
// The generation the form is drawn under (see DomainMOD\RestoreGeneration)
$form_generation = (string) $generation;
$preview = null;
$token = '';
$choice_values = array();
$result = null;

// The form again under the current generation, after a restore: the IP address and hosting services chosen before it
// may name other assets now, so they're chosen again
$after_restore = function (array $kept) use ($generation, $esc) {
    $_SESSION['s_message_danger'] .= $esc($generation === null ? DomainMOD\RestoreGeneration::unavailableMessage()
        : DomainMOD\RestoreGeneration::changedMessage()) . '<BR>';
    $kept['ip_id'] = 0;
    $kept['service_ids'] = array();
    return $kept;
};

/*
 * Checks a filled-in form and builds its preview, under the generation it was drawn with: the preview's data (to save
 * under a token), or null with the mistakes marked on the form
 */
$build_preview = function (array $f, $form_gen) use ($bulk, $form, $sanitize, $esc, $menu_limit) {
    $ok = true;
    list($lines, $repeats, $list_error) = DomainMOD\SubdomainBulk::parseList($f['list']);
    if ($list_error !== '' || !$lines) {
        $form->addFieldError('raw_list', $esc(DomainMOD\SubdomainBulk::listMessage($list_error)));
        $ok = false;
    }
    // One note is copied to every subdomain added, so it's checked first, as the SSL Certificates Bulk Updater checks its
    // note
    list($raw_notes, $note_error) = DomainMOD\SslBulk::rawValue($f['notes'], true, true);
    if ($note_error !== '') {
        $form->addFieldError('new_notes', $esc(DomainMOD\SslBulk::rawValueMessage($note_error)));
        $ok = false;
    }
    if (!$ok) return null;

    list($status, $data) = $bulk->preview($f, $lines, $repeats, $raw_notes === '' ? '' : $sanitize->text($raw_notes),
        $form_gen, $menu_limit);
    if ($status === 'errors') {
        foreach ($data as $field => $message) $form->addFieldError($field, $esc($message));
        return null;
    }
    if ($status === 'too_many') {
        $form->addFieldError('raw_list', $esc(DomainMOD\SubdomainBulk::tooManyChoicesMessage()));
        return null;
    }
    return $data;
};

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $available && $step === 'preview') {

    // The list and the notes as typed, and the status, kept whatever happens next
    list($posted_list, $list_error) = DomainMOD\SslBulk::rawValue($_POST['raw_list'] ?? null, false, false);
    if ($list_error !== '') {
        $form->addFieldError('raw_list', $esc($list_error === 'missing' ? DomainMOD\SubdomainBulk::listMessage('')
            : DomainMOD\SslBulk::rawValueMessage($list_error)));
    }
    $f['list'] = $posted_list;
    $f['notes'] = is_string($_POST['new_notes'] ?? null) ? $_POST['new_notes'] : '';
    // Notes posted as anything but text (such as an array) are refused, not dropped
    $notes_error = DomainMOD\SslBulk::rawValue($_POST['new_notes'] ?? null, true, true)[1] === 'invalid';
    if ($notes_error) $form->addFieldError('new_notes', $esc(DomainMOD\SslBulk::rawValueMessage('invalid')));
    $f['active'] = ($_POST['new_active'] ?? '') === '0' ? DomainMOD\Subdomains::INACTIVE : DomainMOD\Subdomains::LIVE;
    $posted_generation = is_string($_POST['generation'] ?? null) ? $_POST['generation'] : '';

    if (DEMO_INSTALLATION == true) {

        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';

    } elseif (!isset($_POST[DomainMOD\DomainHostingLinks::MARKER])) {

        // A post PHP cut short (such as by a low max_input_vars) may have lost some of the chosen services
        $_SESSION['s_message_danger'] .= $esc(DomainMOD\DomainHostingLinks::incompleteMessage()) . '<BR>';

    } elseif ($generation === null || !DomainMOD\RestoreGeneration::matches($posted_generation)) {

        // Checked before any IP address or service id is read from the post
        $f = $after_restore($f);

    } else {

        $f['ip_id'] = DomainMOD\Hosting::postedInt(is_string($_POST['new_ip_id'] ?? null) ? $_POST['new_ip_id'] : '', 0);
        $posted_services = DomainMOD\DomainHostingLinks::postedIds($_POST[DomainMOD\DomainHostingLinks::FIELD] ?? null);
        $f['service_ids'] = $posted_services ?? array();
        $form_generation = $posted_generation;
        if ($posted_services === null) $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, $esc(DomainMOD\Hosting::serviceGoneMessage()));

        if ($list_error === '' && $posted_services !== null && !$notes_error) {
            $preview = $build_preview($f, $posted_generation);
            if ($preview !== null) $token = DomainMOD\BulkPreviewTokens::saveToken($_SESSION, $session_key, $user_id, $preview, time());
        }

    }

} elseif ($_SERVER['REQUEST_METHOD'] == 'POST' && $available && ($step === 'apply' || $step === 'back')) {

    $posted_token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
    list($saved, $token_error) = DomainMOD\BulkPreviewTokens::readToken($_SESSION, $session_key, $posted_token, $user_id, time());

    if ($token_error !== '' || ($saved['action'] ?? '') !== DomainMOD\SubdomainBulk::ACTION) {

        $_SESSION['s_message_danger'] .= $esc(DomainMOD\BulkPreviewTokens::tokenMessage($token_error)) . '<BR>';

    } elseif ($step === 'back') {

        // The form as it was, under the generation the preview was made under, and the preview can't be applied from
        // another tab once it's being changed
        DomainMOD\BulkPreviewTokens::dropToken($_SESSION, $session_key, $posted_token);
        $f = $saved['form'];
        if ($generation !== null && DomainMOD\RestoreGeneration::matches($saved['generation'])) {
            $form_generation = $saved['generation'];
        } else {
            $f = $after_restore($f);
        }

    } elseif (DEMO_INSTALLATION == true) {

        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
        $preview = $saved;
        $token = $posted_token;

    } elseif (!isset($_POST[DomainMOD\DomainHostingLinks::MARKER])) {

        // The same preview, which can be applied again
        $_SESSION['s_message_danger'] .= $esc(DomainMOD\DomainHostingLinks::incompleteMessage()) . '<BR>';
        $preview = $saved;
        $token = $posted_token;

    } elseif ($generation === null || !DomainMOD\RestoreGeneration::matches($saved['generation'])) {

        // A restore always shows its own message, even when nothing would be added
        DomainMOD\BulkPreviewTokens::dropToken($_SESSION, $session_key, $posted_token);
        $f = $after_restore($saved['form']);

    } else {

        list($chosen, $choice_errors) = DomainMOD\SubdomainBulk::checkChoices($saved, $_POST['choice'] ?? null);

        if ($choice_errors) {

            // Nothing is written, and the same preview shows again, with the valid choices kept and each other menu marked
            foreach ($choice_errors as $number) $form->addFieldError('choice[' . (int) $number . ']', $esc(DomainMOD\SubdomainBulk::choiceMessage()));
            $preview = $saved;
            $token = $posted_token;
            $choice_values = $chosen;

        } else {

            list($add, $skipped) = DomainMOD\SubdomainBulk::rowsToAdd($saved, $chosen);
            $not_added = array_merge(array_values(array_filter($saved['rows'], function ($row) {
                return !in_array($row['group'], array(DomainMOD\SubdomainBulk::READY, DomainMOD\SubdomainBulk::CHOOSE), true);
            })), array_map(function ($row) {
                $row['group'] = DomainMOD\SubdomainBulk::SKIPPED;
                return $row;
            }, $skipped));

            if (!$add) {

                // Nothing left to add: no transaction is started
                DomainMOD\BulkPreviewTokens::dropToken($_SESSION, $session_key, $posted_token);
                $_SESSION['s_message_info'] = ($_SESSION['s_message_info'] ?? '') . $esc(_('No subdomains were added.')) . '<BR>';
                $result = array('added' => array(), 'not_added' => $not_added, 'repeats' => (int) $saved['repeats']);

            } else {

                $saved_result = null;
                try {

                    $saved_result = (new DomainMOD\Subdomains($pdo))->addMany($add, $saved['settings'], $saved['settings']['active'],
                        $saved['settings']['notes'], $user_id, $saved['generation']);

                } catch (Throwable $e) {

                    // Nothing was written (the apply rolled back), and the preview can't be applied again without a fresh one
                    DomainMOD\BulkPreviewTokens::dropToken($_SESSION, $session_key, $posted_token);
                    if (domainmod_restore_is_conflict($e)) {
                        $_SESSION['s_message_danger'] .= domainmod_restore_conflict_form_message() . '<BR>';
                    } else {
                        $log->critical('Unable to add subdomains', array('Error' => $e->getMessage()));
                        $_SESSION['s_message_danger'] .= _("That didn't work. Please try again.") . '<BR>';
                    }
                    $f = $saved['form'];
                    $form_generation = $saved['generation'];

                }

                $status = $saved_result['status'] ?? '';
                if ($status === 'busy') {

                    // The same preview, with the choices kept, which can be applied again
                    $_SESSION['s_message_danger'] .= $esc(DomainMOD\Subdomains::busyMessage()) . '<BR>';
                    $preview = $saved;
                    $token = $posted_token;
                    $choice_values = $chosen;

                } elseif ($status !== '') {

                    DomainMOD\BulkPreviewTokens::dropToken($_SESSION, $session_key, $posted_token);

                    if ($status === 'saved') {

                        $count = count($saved_result['ids']);
                        $_SESSION['s_message_success'] .= $esc(sprintf(ngettext('%s subdomain was added.', '%s subdomains were added.', $count), number_format($count)))
                            . ' <a href="' . $esc(WEB_ROOT . '/subdomains/') . '">' . $esc(_('View the subdomains')) . '</a>.<BR>';
                        $result = array('added' => $add, 'not_added' => $not_added, 'repeats' => (int) $saved['repeats']);

                    } elseif ($status === 'errors') {

                        $f = $saved['form'];
                        $form_generation = $saved['generation'];
                        foreach ($saved_result['errors'] as $field => $message) $form->addFieldError($field, $esc($message));

                    } elseif ($status === 'changed') {

                        // A fresh preview of the same form, under the generation the apply has just matched, or the form with
                        // the limit's message when the fresh preview is refused
                        $f = $saved['form'];
                        $form_generation = $saved['generation'];
                        $preview = $build_preview($f, $saved['generation']);
                        if ($preview !== null) {
                            $_SESSION['s_message_danger'] .= $esc(DomainMOD\SubdomainBulk::changedMessage()) . '<BR>';
                            $token = DomainMOD\BulkPreviewTokens::saveToken($_SESSION, $session_key, $user_id, $preview, time());
                        }

                    } else {

                        // A restore since the preview ('changed_generation'), or no usable generation ('unavailable')
                        $f = $after_restore($saved['form']);

                    }

                }

            }

        }

    }

}

// The choices for the form: every IP address, and the hosting services (see subdomains/add.php)
$ip_choices = array();
$services = array();
$service_ips = array();
if ($available && $preview === null && $result === null) {
    foreach ($pdo->query("SELECT id, name, ip FROM ip_addresses ORDER BY name, id")->fetchAll(PDO::FETCH_OBJ) as $ip_row) {
        $ip_choices[(int) $ip_row->id] = $ip_row->name . ' (' . $ip_row->ip . ')';
    }
    $services = DomainMOD\Hosting::serviceMenu($pdo, $f['service_ids']);
    $service_ips = DomainMOD\Hosting::serviceIps($pdo, array_keys($services));
}

$heading = '<h2 class="h5">' . $esc(_('Add Subdomains')) . '</h2>';
// A hostname as the pages show it, set apart for right-to-left languages
$host = function ($name) use ($layout) {
    return $layout->ltr($name);
};
// A row's reason, with its hostname linked to its edit page when it's already a subdomain
$reason = function (array $row) use ($host, $esc) {
    $name = $row['name'] !== '' ? $host($row['name']) : '<bdi dir="auto">' . $esc($row['typed']) . '</bdi>';
    if ($row['group'] === DomainMOD\SubdomainBulk::SUBDOMAIN) {
        $name = '<a href="' . $esc(WEB_ROOT . '/subdomains/edit.php?sid=' . (int) $row['id']) . '">' . $name . '</a>';
    }
    return DomainMOD\SubdomainBulk::reasonHtml($row['group'], $name);
};
// The lines that can't be added (or weren't), as a table of each line as typed and its reason
$not_added_table = function (array $rows, $caption_id, $caption) use ($esc, $reason) {
    $html = '<div class="table-responsive mb-3" tabindex="0" role="region" aria-labelledby="' . $caption_id . '">'
        . '<table class="table table-sm table-striped mb-0 domainmod-table-start">'
        . '<caption id="' . $caption_id . '" class="visually-hidden">' . $esc($caption) . '</caption>'
        . '<thead><tr><th scope="col" class="text-nowrap">' . $esc(_('Line')) . '</th><th scope="col">' . $esc(_('Reason')) . '</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr><td dir="auto" class="text-break">' . $esc($row['typed']) . '</td><td>' . $reason($row) . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
};
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>
<?php echo $layout->pageSwitch(array(_('Domains') => '/bulk/', _('SSL Certificates') => '/bulk/ssl/'), _('Domains')); ?>
<?php echo $layout->calloutTop(); ?>
<?php echo _("The Bulk Updater allows you to add or modify multiple domains at the same time, whether it's a couple dozen or a couple thousand, all with a few clicks."); ?>
<?php echo $layout->calloutBottom(); ?>
<?php
if (!$available) {

    echo '<p>' . $esc(DomainMOD\Subdomains::unavailableMessage()) . '</p>';
    echo '<div class="domainmod-back-next">' . $layout->linkButton('../', _('Go Back'), 'secondary', 'bi-arrow-left') . '</div>';

} elseif ($result !== null) {

    // The result: what was added, and what wasn't, with each reason
    echo $heading;
    if ($result['added']) {
        echo '<h3 class="h6">' . $esc(_('Added')) . '</h3><ul>';
        foreach ($result['added'] as $row) {
            // TRANSLATORS: %1$s is the subdomain added, and %2$s the domain it was added under.
            echo '<li>' . sprintf($esc(_('%1$s (under %2$s)')), $host($row['name']), $host($row['domain'])) . '</li>';
        }
        echo '</ul>';
    }
    if ($result['not_added']) {
        echo '<h3 class="h6" id="subdomain-bulk-not-added">' . $esc(_('Not added')) . '</h3>';
        echo $not_added_table($result['not_added'], 'subdomain-bulk-not-added-caption', _('The lines that weren\'t added'));
    }
    if ($result['repeats'] > 0) {
        echo '<p>' . $esc(sprintf(ngettext('%s repeated line was left out.', '%s repeated lines were left out.', $result['repeats']), number_format($result['repeats']))) . '</p>';
    }
    echo '<div class="domainmod-back-next">' . $layout->linkButton('../', _('Go Back'), 'secondary', 'bi-arrow-left') . '</div>';

} elseif ($preview !== null) {

    // The preview: what every subdomain gets, where each hostname goes, the choices, and what can't be added
    echo $heading;
    $ready = DomainMOD\SubdomainBulk::rowsIn($preview, DomainMOD\SubdomainBulk::READY);
    $choose = DomainMOD\SubdomainBulk::rowsIn($preview, DomainMOD\SubdomainBulk::CHOOSE);
    $cant = array_values(array_filter($preview['rows'], function ($row) {
        return !in_array($row['group'], array(DomainMOD\SubdomainBulk::READY, DomainMOD\SubdomainBulk::CHOOSE), true);
    }));
    $settings = $preview['settings'];
    $status_of = function ($code) {
        return DomainMOD\ChangeHistoryListColumns::statusName('domain', (int) $code);
    };

    $summary = array();
    if ($ready) $summary[] = sprintf(ngettext('%s subdomain will be added.', '%s subdomains will be added.', count($ready)), number_format(count($ready)));
    if ($choose) $summary[] = sprintf(ngettext('Choose a domain for %s subdomain.', 'Choose a domain for %s subdomains.', count($choose)), number_format(count($choose)));
    if ($cant) $summary[] = sprintf(ngettext("%s line can't be added.", "%s lines can't be added.", count($cant)), number_format(count($cant)));
    echo '<p>' . $esc(implode(' ', $summary)) . '</p>';

    // What every subdomain added gets
    $service_labels = array();
    foreach ($settings['services'] as $service) $service_labels[] = '<bdi>' . $esc_stored($service['label']) . '</bdi>';
    echo '<h3 class="h6">' . $esc(_('Every subdomain added gets')) . '</h3><ul>';
    echo '<li><strong>' . $esc(_('IP Address')) . ':</strong> ' . ($settings['ip'] === null ? $esc(_('None'))
        : '<bdi>' . $esc_stored($settings['ip']['name']) . '</bdi> (' . $host($unsanitize->text($settings['ip']['ip'])) . ')') . '</li>';
    echo '<li><strong>' . $esc(_('Hosting Services')) . ':</strong> ' . ($service_labels ? implode(', ', $service_labels) : $esc(_('None'))) . '</li>';
    echo '<li><strong>' . $esc(_('Status')) . ':</strong> ' . $esc(DomainMOD\Subdomains::statusNames()[$settings['active']]) . '</li>';
    if ($settings['notes'] !== '') {
        echo '<li>' . $esc(_('The notes are added to each one.')) . '<div class="border rounded p-2 mt-1 small domainmod-history-text" dir="auto">' . $esc_stored($settings['notes']) . '</div></li>';
    }
    echo '</ul>';

    if ($ready) {
        echo '<h3 class="h6" id="subdomain-bulk-ready">' . $esc(_('To be added')) . '</h3>';
        echo '<div class="table-responsive mb-3" tabindex="0" role="region" aria-labelledby="subdomain-bulk-ready-caption">'
            . '<table class="table table-sm table-striped mb-0 domainmod-table-start">'
            . '<caption id="subdomain-bulk-ready-caption" class="visually-hidden">' . $esc(_('The subdomains to be added')) . '</caption>'
            . '<thead><tr><th scope="col" class="text-nowrap">' . $esc(_('Subdomain')) . '</th><th scope="col" class="text-nowrap">' . $esc(_('Domain')) . '</th>'
            . '<th scope="col" class="text-nowrap">' . $esc(_('Domain Status')) . '</th></tr></thead><tbody>';
        foreach ($ready as $row) {
            $parent_row = $preview['parents'][$row['parent']][0];
            echo '<tr><td class="text-nowrap">' . $host($row['name']) . '</td><td class="text-nowrap">' . $host($row['parent']) . '</td>'
                . '<td class="text-nowrap">' . $esc($status_of($parent_row['active'])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    echo $form->showFormTop('');
    echo $form->showInputHidden('token', $token);

    if ($choose) {
        // One group of choices for each domain name stored on more than one row, covering every hostname under it, with
        // nothing chosen at first
        echo '<h3 class="h6">' . $esc(_('Choose a domain')) . '</h3>';
        foreach ($preview['choices'] as $number => $name) {
            $field = 'choice[' . (int) $number . ']';
            $hosts = array();
            foreach ($choose as $row) {
                if ($row['parent'] === $name) $hosts[] = $row['name'];
            }
            $labels = DomainMOD\SubdomainBulk::choiceLabels($preview['parents'][$name]);
            $chosen = (string) ($choice_values[$number] ?? '');
            // A choice with a mistake marks each of its radio buttons, which name the message under the group
            echo '<fieldset class="mb-3' . $form->errorClass($field) . '">';
            // TRANSLATORS: %1$s is a domain name, and %2$s how many subdomains go under it.
            echo '<legend class="fs-6 fw-semibold mb-1">' . sprintf($esc(ngettext('%1$s (%2$s subdomain)', '%1$s (%2$s subdomains)', count($hosts))), $host($name), $esc(number_format(count($hosts)))) . '</legend>';
            echo '<p class="small mb-1">' . implode(', ', array_map($host, $hosts)) . '</p>';
            foreach ($preview['parents'][$name] as $candidate) {
                $id = (int) $candidate['id'];
                $label = $esc($unsanitize->text($labels[$id])) . ' <span class="text-body-secondary small">(' . $esc($status_of($candidate['active'])) . ')</span>';
                // TRANSLATORS: a link's accessible name: %1$s is a domain name, and %2$s its id number.
                $edit = ' <a class="small" href="' . $esc(WEB_ROOT . '/domains/edit.php?did=' . $id) . '" target="_blank" rel="noopener" aria-label="'
                    . $esc(sprintf(_('Edit %1$s (ID %2$s)'), $name, $id)) . '">' . $esc(_('Edit')) . '</a>';
                echo $form->showRadioOption($field, (string) $id, $label, $chosen, '<div class="d-block">', $edit . '</div>', true);
            }
            echo $form->showRadioOption($field, DomainMOD\SubdomainBulk::SKIP, $esc(_("Don't add them")), $chosen, '<div class="d-block">', '</div>', true);
            echo $form->errorFeedback($field);
            echo '</fieldset>';
        }
    }

    if ($cant) {
        echo '<h3 class="h6">' . $esc(_("Can't be added")) . '</h3>';
        echo $not_added_table($cant, 'subdomain-bulk-cant-caption', _("The lines that can't be added"));
    }
    if ($preview['repeats'] > 0) {
        echo '<p>' . $esc(sprintf(ngettext('%s repeated line was left out.', '%s repeated lines were left out.', $preview['repeats']), number_format($preview['repeats']))) . '</p>';
    }

    echo '<div class="domainmod-back-next"><button type="submit" name="step" value="back" class="btn btn-outline-secondary domainmod-css-button">'
        . '<i class="bi bi-arrow-left" aria-hidden="true"></i> ' . $esc(_('Go Back')) . '</button>';
    if ($ready || $choose) {
        echo '<button type="submit" name="step" value="apply" class="btn btn-primary btn-danger domainmod-css-button">' . $esc(_('Add Subdomains')) . '</button>';
    }
    echo '</div>';
    // Last on the form, so a post PHP cuts short is the one that loses it (see DomainMOD\DomainHostingLinks::MARKER)
    echo $form->servicesMarker();
    echo $form->showFormBottom('');

} else {

    // The form: the list, then the settings every subdomain added gets
    if ($generation === null) echo '<div class="alert alert-warning" role="alert">' . $esc(DomainMOD\RestoreGeneration::unavailableMessage()) . '</div>';
    echo $form->showFormTop('');
    // The routing fields first, so a post PHP cuts short still reaches the checks, which then find the marker missing
    echo $form->showInputHidden('step', 'preview');
    echo $form->showInputHidden('generation', $form_generation);
    echo $form->showInputTextarea('raw_list', _('Subdomains to add (one per line)'),
        $esc(sprintf(_('Enter each full hostname, such as blog.example.com. Each one is added to the most specific domain in %s that it belongs to.'), SOFTWARE_TITLE)),
        $f['list'], '1', $heading, '', '', 'ltr');

    echo $form->showDropdownTop('new_ip_id', _('IP Address'), '', '', '');
    echo $form->showDropdownOption('0', _('None'), (string) $f['ip_id']);
    foreach ($ip_choices as $ip_id => $ip_label) echo $form->showDropdownOption((string) $ip_id, $esc_stored($ip_label), (string) $f['ip_id']);
    echo $form->showDropdownBottom('', 'new_ip_id');

    // The first service chosen fills in the IP Address (js/hosting-service-ip.js), but not on a form shown again
    echo $form->showHostingServicesMenu(DomainMOD\DomainHostingLinks::FIELD, $f['service_ids'], $services, '', '',
        $_SERVER['REQUEST_METHOD'] == 'POST' ? '' : 'new_ip_id', $service_ips);

    echo $form->showDropdownTop('new_active', _('Status'), '', '', '');
    foreach (DomainMOD\Subdomains::statusNames() as $status_code => $status_name) echo $form->showDropdownOption((string) $status_code, $esc($status_name), (string) $f['active']);
    echo $form->showDropdownBottom('', 'new_active');

    echo $form->showInputTextarea('new_notes', _('Notes'), $esc(_('Added to every new subdomain.')), (string) $f['notes'], '', '', '');

    echo '<div class="domainmod-back-next">' . $layout->linkButton('../', _('Go Back'), 'secondary', 'bi-arrow-left')
        . $form->showSubmitButton(_('Preview'), '', '') . '</div>';
    // Last on the form, so a post PHP cuts short is the one that loses it (see DomainMOD\DomainHostingLinks::MARKER)
    echo $form->servicesMarker();
    echo $form->showFormBottom('');

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/hosting-service-ip.js'); ?>"></script>
</body>
</html>
