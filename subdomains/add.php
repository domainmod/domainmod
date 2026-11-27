<?php
/**
 * /subdomains/add.php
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
$sanitize = new DomainMOD\Sanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/subdomains-add.inc.php';

$system->authCheck();
$system->readOnlyCheck(WEB_ROOT . '/subdomains/');
$pdo = $deeb->cnxx;
$log = new DomainMOD\Log('/subdomains/add.php');

/*
 * Add a Subdomain (see DomainMOD\Subdomains). The parent domain comes from the link that opened the page (the
 * Subdomains card on Edit Domain, or Add Domain's Add It as a Subdomain) or, without one, from the hostname typed: every
 * stored domain it sits under is offered, the most specific first. A link carries the restore generation it was drawn
 * under, and one from before a restore opens an empty form, so a tab left open can't add under a different domain
 * with the same id.
 */
$available = DomainMOD\Subdomains::isAvailable($pdo);
$subdomains = new DomainMOD\Subdomains($pdo);
$generation = DomainMOD\RestoreGeneration::current();
$esc = function ($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};

$new_domain_id = 0;
$new_subdomain = '';
$new_ip_id = 0;
$new_service_ids = array();
$new_active = DomainMOD\Subdomains::LIVE;
$new_notes = '';
$parent_name = '';
$candidates = array();
// Whether the form shows the label field under a chosen parent: only for a parent from a link, and while a failed save
// redraws a form that showed it. Otherwise the field takes the full hostname.
$label_field = false;
$posted_label_field = false;

// A prefilled link (parent and, from Add Domain, the name), only under the generation it was drawn with
if ($_SERVER['REQUEST_METHOD'] != 'POST' && (isset($_GET['did']) || isset($_GET['name']))) {
    if ($generation === null) {
        $_SESSION['s_message_danger'] .= $esc(DomainMOD\RestoreGeneration::unavailableMessage()) . '<BR>';
    } elseif (!DomainMOD\RestoreGeneration::matches(is_string($_GET['gen'] ?? null) ? $_GET['gen'] : '')) {
        $_SESSION['s_message_danger'] .= $esc(DomainMOD\RestoreGeneration::changedMessage()) . '<BR>';
    } else {
        $new_domain_id = DomainMOD\Hosting::postedInt(is_string($_GET['did'] ?? null) ? $_GET['did'] : '', 0);
        $new_subdomain = is_string($_GET['name'] ?? null) ? trim($_GET['name']) : '';
        $label_field = $new_domain_id > 0;
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $available) {

    $new_domain_id = DomainMOD\Hosting::postedInt(is_string($_POST['new_domain_id'] ?? null) ? $_POST['new_domain_id'] : '', 0);
    $new_subdomain = is_string($_POST['new_subdomain'] ?? null) ? trim($_POST['new_subdomain']) : '';
    $new_ip_id = DomainMOD\Hosting::postedInt(is_string($_POST['new_ip_id'] ?? null) ? $_POST['new_ip_id'] : '', 0);
    $posted_services = DomainMOD\DomainHostingLinks::postedIds($_POST[DomainMOD\DomainHostingLinks::FIELD] ?? null);
    $new_service_ids = $posted_services ?? array();
    $new_active = ($_POST['new_active'] ?? '') === '0' ? DomainMOD\Subdomains::INACTIVE : DomainMOD\Subdomains::LIVE;
    $new_notes = is_string($_POST['new_notes'] ?? null) ? $sanitize->text($_POST['new_notes']) : '';
    $posted_generation = is_string($_POST['generation'] ?? null) ? $_POST['generation'] : '';
    $posted_parent = is_string($_POST['parent_name'] ?? null) ? $_POST['parent_name'] : '';
    // The label field is shown only with a parent from a link, and a parent chosen among the offered domains comes
    // with the name it was offered under
    $posted_label_field = ($_POST['name_mode'] ?? '') === 'label';
    $label_field = $posted_label_field;
    $read_as_full = true;
    if ($posted_parent === '' && $new_domain_id > 0 && is_array($_POST['parent_names'] ?? null)
        && is_string($_POST['parent_names'][$new_domain_id] ?? null)) {
        $posted_parent = $_POST['parent_names'][$new_domain_id];
    }

    if (DEMO_INSTALLATION == true) {

        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';

    } elseif ($posted_services === null) {

        $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\Hosting::serviceGoneMessage());

    } elseif ($new_domain_id === 0) {

        // No parent chosen yet: the stored domains the typed hostname sits under
        $candidates = DomainMOD\Subdomains::parentCandidates($pdo, $new_subdomain);
        $rows = array();
        foreach ($candidates as $candidate) $rows = array_merge($rows, $candidate['rows']);
        if (DomainMOD\Domain::normalize($new_subdomain) === '') {
            $form->addFieldError('new_subdomain', _('Enter a valid subdomain, such as blog.example.com.'));
        } elseif (DomainMOD\Subdomains::isStoredDomain($pdo, $new_subdomain)) {
            // The name is a stored domain itself, so it's refused, and no domain it sits under is offered
            $candidates = array();
            $form->addFieldError('new_subdomain', DomainMOD\Subdomains::storedAsDomainMessage($esc(DomainMOD\Domain::normalize(trim($new_subdomain)))));
        } elseif (!$rows) {
            $form->addFieldError('new_subdomain', sprintf(_('%1$s isn\'t under any domain in %2$s. Add its domain first.'), $esc($new_subdomain), SOFTWARE_TITLE));
        } elseif (count($rows) === 1 && !isset($_POST['parent_names'])) {
            // A single domain is taken without asking only on the form's first showing: one that offered the domains
            // (parent_names) and came back with none chosen asks again
            $new_domain_id = $rows[0]['id'];
            $posted_parent = $candidates[0]['name'];
        } else {
            $_SESSION['s_message_info'] = ($_SESSION['s_message_info'] ?? '') . $esc(_('Choose the domain this subdomain belongs to, then save again.')) . '<BR>';
        }

    }

    if ($new_domain_id > 0 && !DomainMOD\Form::$field_errors && DEMO_INSTALLATION != true) {

        try {

            $read_as_full = DomainMOD\Subdomains::readAsFull($new_subdomain, $posted_parent, $posted_label_field,
                $posted_label_field ? DomainMOD\Subdomains::storedAncestorsOrSelf($pdo, $new_subdomain) : array());
            $saved = $subdomains->save(0, $new_domain_id, $new_subdomain, $new_ip_id, $new_service_ids, $new_active, $new_notes,
                (int) $_SESSION['s_user_id'], array('generation' => $posted_generation, 'parent_name' => $posted_parent,
                'full' => $read_as_full));

            if ($saved['status'] === 'saved') {
                $added = $subdomains->get($saved['id']);
                $_SESSION['s_message_success'] .= sprintf(_('Subdomain %s added.'), $layout->ltr((string) $added->subdomain)) . '<BR>';
                header('Location: ' . WEB_ROOT . '/subdomains/');
                exit;
            } elseif ($saved['status'] === 'errors') {
                foreach ($saved['errors'] as $field => $message) $form->addFieldError($field, $esc($message));
            } elseif ($saved['status'] === 'busy') {
                $_SESSION['s_message_danger'] .= $esc(DomainMOD\Subdomains::busyMessage()) . '<BR>';
            } elseif ($saved['status'] === 'unavailable') {
                $_SESSION['s_message_danger'] .= $esc(DomainMOD\RestoreGeneration::unavailableMessage()) . '<BR>';
            } else {
                $_SESSION['s_message_danger'] .= $esc(DomainMOD\RestoreGeneration::changedMessage()) . '<BR>';
                // The form is drawn again under the current generation and with no parent chosen, so the next Save can go
                // through, with the full hostname in the field, which then takes one (a label typed under the parent is
                // expanded, and a full hostname is kept as typed)
                if (!$read_as_full && $posted_parent !== '') {
                    $typed_full = DomainMOD\Subdomains::fullName($new_subdomain, $posted_parent);
                    if ($typed_full !== '') $new_subdomain = $typed_full;
                }
                $new_domain_id = 0;
                $label_field = false;
                $posted_generation = '';
                // The IP address and hosting services chosen before the restore may name other assets now, so they're
                // chosen again
                $new_ip_id = 0;
                $new_service_ids = array();
            }

        } catch (Throwable $e) {

            if (domainmod_restore_is_conflict($e)) {
                $_SESSION['s_message_danger'] .= domainmod_restore_conflict_form_message() . '<BR>';
            } else {
                $log->critical('Unable to add a subdomain', array('Error' => $e->getMessage()));
                $_SESSION['s_message_danger'] .= _("That didn't work. Please try again.") . '<BR>';
            }

        }

    }

}

// The chosen parent, read again for the form
$parent = null;
if ($available && $new_domain_id > 0) {
    $stmt = $pdo->prepare("SELECT id, domain FROM domains WHERE id = :id");
    $stmt->bindValue('id', $new_domain_id, PDO::PARAM_INT);
    $stmt->execute();
    $parent = $stmt->fetch(PDO::FETCH_OBJ) ?: null;
    $stmt->closeCursor();
    if (!$parent) {
        // The parent was deleted meanwhile: the form takes the full hostname now, so a label typed under it is expanded
        // (a full hostname is kept as typed)
        $new_domain_id = 0;
        if ($label_field && ($posted_parent ?? '') !== '' && !DomainMOD\Subdomains::readAsFull($new_subdomain, $posted_parent, true,
                DomainMOD\Subdomains::storedAncestorsOrSelf($pdo, $new_subdomain))) {
            $typed_full = DomainMOD\Subdomains::fullName($new_subdomain, $posted_parent);
            if ($typed_full !== '') $new_subdomain = $typed_full;
        }
    }
}
$label_field = $label_field && $parent;
$parent_name = $label_field ? (string) $parent->domain : '';
// A full-hostname form shown again with a domain chosen offers the domains the name sits under again, keeping the choice
// only while it's still one of them, so another is never chosen quietly
if ($available && !$label_field && $new_domain_id > 0 && !$candidates && DomainMOD\Domain::normalize($new_subdomain) !== '') {
    $candidates = DomainMOD\Subdomains::parentCandidates($pdo, $new_subdomain);
}

$ip_choices = array();
$services = array();
$service_ips = array();
if ($available) {
    foreach ($pdo->query("SELECT id, name, ip FROM ip_addresses ORDER BY name, id")->fetchAll(PDO::FETCH_OBJ) as $ip_row) {
        $ip_choices[(int) $ip_row->id] = $ip_row->name . ' (' . $ip_row->ip . ')';
    }
    $services = DomainMOD\Hosting::serviceMenu($pdo, $new_service_ids);
    $service_ips = DomainMOD\Hosting::serviceIps($pdo, array_keys($services));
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

    echo '<p>' . $esc(DomainMOD\Subdomains::unavailableMessage()) . '</p>';

} else {

    if ($generation === null) echo '<div class="alert alert-warning" role="alert">' . $esc(DomainMOD\RestoreGeneration::unavailableMessage()) . '</div>';

    echo $form->showFormTop('');
    ob_start();

    if ($label_field) {

        // The parent, chosen by the link
        echo '<p class="domainmod-span-all mb-2"><strong>' . _('Domain') . ':</strong> <a href="' . $esc(WEB_ROOT . '/domains/edit.php?did=' . (int) $parent->id) . '">'
            . $layout->ltr($parent_name) . '</a> <a class="small ms-2" href="add.php">' . _('Choose another domain') . '</a></p>';
        echo $form->showInputHidden('new_domain_id', (string) (int) $parent->id);
        echo $form->showInputText('new_subdomain', _('Subdomain'),
            sprintf(_('The part before %1$s, such as blog, or the full hostname, such as blog.%1$s.'), $parent_name),
            $new_subdomain, '255', '', '1', '', '', '', 'ltr');

    } else {

        if ($candidates) {
            // The stored domains the hostname sits under, the most specific first, each row of a name stored more than
            // once with its registrar account and owner
            echo $form->showRadioTop(_('Domain'), _('The domain this subdomain belongs to.'), '');
            // The domain chosen before, or, on the first showing, the most specific one (a form that offered domains and
            // came back with none chosen shows none chosen, so one is always picked by the user)
            $candidate_ids = array();
            foreach ($candidates as $candidate) $candidate_ids = array_merge($candidate_ids, array_column($candidate['rows'], 'id'));
            $chosen_id = $new_domain_id > 0 ? $new_domain_id : (isset($_POST['parent_names']) ? 0 : $candidate_ids[0]);
            foreach ($candidates as $candidate) {
                foreach ($candidate['rows'] as $candidate_row) {
                    $label = $layout->ltr($candidate['name']) . (count($candidate['rows']) > 1 ? ' <span class="text-body-secondary small">' . $esc((new DomainMOD\Unsanitize())->text($candidate_row['label'])) . '</span>' : '');
                    echo $form->showRadioOption('new_domain_id', (string) $candidate_row['id'], $label, (string) $chosen_id, '', '');
                }
            }
            echo $form->showRadioBottom('');
            foreach ($candidates as $candidate) {
                foreach ($candidate['rows'] as $candidate_row) echo $form->showInputHidden('parent_names[' . (int) $candidate_row['id'] . ']', $candidate['name']);
            }
        }
        echo $form->showInputText('new_subdomain', _('Subdomain'), sprintf(_('The full hostname, such as blog.example.com. Its domain has to be in %s already.'), SOFTWARE_TITLE),
            $new_subdomain, '255', '', '1', '', '', '', 'ltr');

    }

    echo $form->showDropdownTop('new_ip_id', _('IP Address'), '', '', '');
    echo $form->showDropdownOption('0', _('None'), (string) $new_ip_id);
    foreach ($ip_choices as $ip_id => $ip_label) echo $form->showDropdownOption((string) $ip_id, $esc((new DomainMOD\Unsanitize())->text($ip_label)), (string) $new_ip_id);
    echo $form->showDropdownBottom('', 'new_ip_id');

    echo $form->showHostingServicesMenu(DomainMOD\DomainHostingLinks::FIELD, $new_service_ids, $services, '', '', 'new_ip_id', $service_ips, true);

    echo $form->showDropdownTop('new_active', _('Status'), '', '', '');
    foreach (DomainMOD\Subdomains::statusNames() as $status_code => $status_name) echo $form->showDropdownOption((string) $status_code, $esc($status_name), (string) $new_active);
    echo $form->showDropdownBottom('', 'new_active');

    echo $form->showInputTextarea('new_notes', _('Notes'), '', (new DomainMOD\Unsanitize())->text($new_notes), '', '', '');

    echo $layout->formSection(_('Subdomain'), 'subdomain', ob_get_clean());

    // A form shown again after a failed save keeps the generation it was first drawn under
    echo $form->showInputHidden('generation', $_SERVER['REQUEST_METHOD'] == 'POST' && DomainMOD\RestoreGeneration::valid($posted_generation ?? null)
        ? $posted_generation : (string) $generation);
    echo $form->showInputHidden('parent_name', $parent_name);
    echo $form->showInputHidden('name_mode', $label_field ? 'label' : 'full');
    echo $form->showSubmitButton($label_field || $candidates ? _('Add Subdomain') : _('Continue'), '', '');
    echo $form->showFormBottom('');

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
</body>
</html>
