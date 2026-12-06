<?php
/**
 * /subdomains/edit.php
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
$unsanitize = new DomainMOD\Unsanitize();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/subdomains-edit.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;
$log = new DomainMOD\Log('/subdomains/edit.php');

/*
 * A subdomain's page (see DomainMOD\Subdomains): its details, the certificates linked to it, and its Change History.
 * Read-only users can open it, and every change (Save, and Delete with a confirmation) is a POST that's checked again on
 * the server. The Domain menu lists every stored domain the hostname sits under, so a subdomain can move to another
 * parent only when its name still fits under it. The form carries the restore generation and the names it was drawn
 * with, so a Save after a restore, or after someone renamed or moved the subdomain, is refused and shown again.
 */
$available = DomainMOD\Subdomains::isAvailable($pdo);
$subdomains = new DomainMOD\Subdomains($pdo);
$sid = DomainMOD\Hosting::postedInt(is_string($_GET['sid'] ?? null) ? $_GET['sid'] : '', 0);
$edit_url = WEB_ROOT . '/subdomains/edit.php?sid=' . $sid;
$read_only = ($_SESSION['s_read_only'] ?? '') == '1';
$esc = function ($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
};
$row = $available && $sid > 0 ? $subdomains->get($sid) : null;
$links = new DomainMOD\SubdomainHostingLinks($pdo);

if ($row) {
    $new_domain_id = (int) $row->domain_id;
    $new_subdomain = (string) $row->subdomain;
    $new_ip_id = (int) $row->ip_id;
    $new_service_ids = $links->idsForDomain($sid);
    $new_active = (int) $row->active;
    $new_notes = (string) $row->notes;
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && $row) {

    $system->readOnlyCheck($edit_url);
    $action = is_string($_POST['subdomain_action'] ?? null) ? $_POST['subdomain_action'] : '';

    if (DEMO_INSTALLATION == true) {

        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
        header('Location: ' . $edit_url);
        exit;

    }

    try {

        if ($action === 'delete') {

            $outcome = $subdomains->delete($sid, (int) $_SESSION['s_user_id'], array(
                'generation' => is_string($_POST['generation'] ?? null) ? $_POST['generation'] : '',
                'name' => is_string($_POST['name_was'] ?? null) ? $_POST['name_was'] : '',
                'parent_was' => DomainMOD\Hosting::postedInt(is_string($_POST['parent_was'] ?? null) ? $_POST['parent_was'] : '', 0)));
            if ($outcome === 'deleted') {
                $_SESSION['s_message_success'] .= sprintf(_('Subdomain %s deleted'), $layout->ltr($new_subdomain)) . '<BR>';
            } elseif ($outcome === 'unavailable') {
                $_SESSION['s_message_danger'] .= $esc(DomainMOD\RestoreGeneration::unavailableMessage()) . '<BR>';
                header('Location: ' . $edit_url);
                exit;
            } elseif ($outcome === 'changed') {
                $_SESSION['s_message_danger'] .= $esc(_('This subdomain was renamed or moved to another domain after you opened the page, so it wasn\'t deleted. Check it, then try again.')) . '<BR>';
                header('Location: ' . $edit_url);
                exit;
            } else {
                $_SESSION['s_message_danger'] .= _('That subdomain no longer exists.') . '<BR>';
            }
            header('Location: ' . WEB_ROOT . '/subdomains/');
            exit;

        }

        $new_domain_id = DomainMOD\Hosting::postedInt(is_string($_POST['new_domain_id'] ?? null) ? $_POST['new_domain_id'] : '', 0);
        $new_subdomain = is_string($_POST['new_subdomain'] ?? null) ? trim($_POST['new_subdomain']) : '';
        $new_ip_id = DomainMOD\Hosting::postedInt(is_string($_POST['new_ip_id'] ?? null) ? $_POST['new_ip_id'] : '', 0);
        $posted_services = DomainMOD\DomainHostingLinks::postedIds($_POST[DomainMOD\DomainHostingLinks::FIELD] ?? null);
        $new_service_ids = $posted_services ?? $new_service_ids;
        $new_active = ($_POST['new_active'] ?? '') === '0' ? DomainMOD\Subdomains::INACTIVE : DomainMOD\Subdomains::LIVE;
        $new_notes = is_string($_POST['new_notes'] ?? null) ? $sanitize->text($_POST['new_notes']) : '';

        if ($posted_services === null) {

            $form->addFieldError(DomainMOD\DomainHostingLinks::FIELD, DomainMOD\Hosting::serviceGoneMessage());

        } else {

            // The parent's name as the form was drawn with it, for the chosen parent
            $drawn_parents = is_array($_POST['parent_names'] ?? null) ? $_POST['parent_names'] : array();
            $drawn_parent = is_string($drawn_parents[$new_domain_id] ?? null) ? $drawn_parents[$new_domain_id] : '';
            // A new name that no longer sits under the chosen domain moves to the most specific stored domain it sits
            // under, so a rename doesn't also need the Domain menu changed. save() checks that choice again under the
            // hostname lock. When that most specific name is stored more than once (under several registrar accounts),
            // none is chosen, so save() asks which one, after its own checks (such as a name that's a domain itself).
            $move_to = $drawn_parent !== '' && !DomainMOD\Subdomains::isUnder($new_subdomain, $drawn_parent)
                ? DomainMOD\Subdomains::bestParent($pdo, $new_subdomain) : null;
            if ($move_to && count($move_to['rows']) === 1) {
                $new_domain_id = (int) $move_to['rows'][0]['id'];
                $drawn_parent = (string) $move_to['name'];
            } elseif ($move_to) {
                $new_domain_id = 0;
                $drawn_parent = '';
            }

            $saved = $subdomains->save($sid, $new_domain_id, $new_subdomain, $new_ip_id, $new_service_ids, $new_active, $new_notes,
                (int) $_SESSION['s_user_id'], array('generation' => is_string($_POST['generation'] ?? null) ? $_POST['generation'] : '',
                    'parent_name' => $drawn_parent, 'name' => is_string($_POST['name_was'] ?? null) ? $_POST['name_was'] : '', 'full' => true,
                    'parent_was' => DomainMOD\Hosting::postedInt(is_string($_POST['parent_was'] ?? null) ? $_POST['parent_was'] : '', 0),
                    'auto_parent' => $move_to && $new_domain_id > 0));

            if ($saved['status'] === 'saved') {
                $_SESSION['s_message_success'] .= _('Subdomain saved') . '<BR>';
                header('Location: ' . $edit_url);
                exit;
            } elseif ($saved['status'] === 'errors') {
                foreach ($saved['errors'] as $field => $message) $form->addFieldError($field, $esc($message));
                // A name that's a domain itself can't be saved under any domain, so the menu goes back to the subdomain's
                // saved domain, with the saved hostname's choices (see below), rather than asking for one
                if (DomainMOD\Subdomains::isStoredDomain($pdo, $new_subdomain)) {
                    $refused_as_domain = true;
                    $new_domain_id = (int) $row->domain_id;
                }
            } elseif ($saved['status'] === 'busy') {
                $_SESSION['s_message_danger'] .= $esc(DomainMOD\Subdomains::busyMessage()) . '<BR>';
            } elseif ($saved['status'] === 'unavailable') {
                $_SESSION['s_message_danger'] .= $esc(DomainMOD\RestoreGeneration::unavailableMessage()) . '<BR>';
            } elseif ($saved['status'] === 'gone') {
                $_SESSION['s_message_danger'] .= _('That subdomain no longer exists.') . '<BR>';
                header('Location: ' . WEB_ROOT . '/subdomains/');
                exit;
            } else {
                // Drawn before a restore, or renamed or moved meanwhile: the page is drawn again from the subdomain as it
                // is now, keeping only a name the user changed (see below)
                $_SESSION['s_message_danger'] .= $esc(_('This subdomain or its domain changed after you opened the page, or a backup was restored, so your changes weren\'t saved yet. Check them and save again.')) . '<BR>';
                // The page is drawn again under the current generation, so the next Save can go through
                $generation_refused = true;
                $row = $subdomains->get($sid);
                if (!$row) {
                    header('Location: ' . WEB_ROOT . '/subdomains/');
                    exit;
                }
                // The domain, IP address, hosting services, status, and notes come from the subdomain as it is now, since
                // ids chosen before a restore may name other assets, and a restored subdomain's status and notes are never
                // overwritten by values the user didn't see
                $new_domain_id = (int) $row->domain_id;
                $new_ip_id = (int) $row->ip_id;
                $new_service_ids = $links->idsForDomain($sid);
                $new_active = (int) $row->active;
                $new_notes = (string) $row->notes;
                // A name the user didn't change shows as it is now, so the next Save never undoes someone else's rename
                if ($new_subdomain === (is_string($_POST['name_was'] ?? null) ? $_POST['name_was'] : null)) $new_subdomain = (string) $row->subdomain;
            }

        }

    } catch (Throwable $e) {

        if (domainmod_restore_is_conflict($e)) {
            $_SESSION['s_message_danger'] .= domainmod_restore_conflict_form_message() . '<BR>';
        } else {
            $log->critical('Unable to change a subdomain', array('Error' => $e->getMessage()));
            $_SESSION['s_message_danger'] .= _("That didn't work. Please try again.") . '<BR>';
        }

    }

}

if ($row) {
    // A form shown again after a failed save keeps the generation it was first drawn under
    $generation = $_SERVER['REQUEST_METHOD'] == 'POST' && empty($generation_refused) && DomainMOD\RestoreGeneration::valid($_POST['generation'] ?? null)
        ? $_POST['generation'] : DomainMOD\RestoreGeneration::current();
    // Every stored domain the hostname sits under (the current parent always among them). A form shown again after a
    // failed save offers the domains the typed hostname sits under instead, so a name moved under another domain can
    // be saved, with "Choose a domain" shown when the chosen one isn't among them (see the Domain menu below)
    // (a typed name under no stored domain, such as a typo, keeps the saved hostname's choices)
    $candidates = array();
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && empty($generation_refused) && empty($refused_as_domain)
        && DomainMOD\Domain::normalize(trim((string) $new_subdomain)) !== '') {
        $candidates = DomainMOD\Subdomains::parentCandidates($pdo, (string) $new_subdomain);
    }
    if (!$candidates) $candidates = DomainMOD\Subdomains::parentCandidates($pdo, (string) $row->subdomain);
    $ip_choices = array();
    foreach ($pdo->query("SELECT id, name, ip FROM ip_addresses ORDER BY name, id")->fetchAll(PDO::FETCH_OBJ) as $ip_row) {
        $ip_choices[(int) $ip_row->id] = $unsanitize->text($ip_row->name) . ' (' . $ip_row->ip . ')';
    }
    $services = DomainMOD\Hosting::serviceMenu($pdo, $new_service_ids);
    $service_ips = DomainMOD\Hosting::serviceIps($pdo, array_keys($services));
    $stmt = $pdo->prepare("SELECT id, name, expiry_date, active FROM ssl_certs WHERE subdomain_id = :sid ORDER BY name, id");
    $stmt->bindValue('sid', $sid, PDO::PARAM_INT);
    $stmt->execute();
    $certificates = $stmt->fetchAll(PDO::FETCH_OBJ);
    $stmt->closeCursor();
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

} elseif (!$row) {

    echo '<p>' . _('That subdomain no longer exists.') . '</p>';
    echo '<div class="domainmod-back-next">' . $layout->linkButton('./', _('Go Back'), 'secondary', 'bi-arrow-left') . '</div>';

} else {

    $can_change = !$read_only && DEMO_INSTALLATION == false;
    echo '<h2 class="h4 mb-3">' . $layout->ltr((string) $row->subdomain) . '</h2>';
    if ($can_change && $generation === null) echo '<div class="alert alert-warning" role="alert">' . $esc(DomainMOD\RestoreGeneration::unavailableMessage()) . '</div>';

    echo $form->showFormTop('');
    ob_start();

    echo $form->showDropdownTop('new_domain_id', _('Domain'), _('A subdomain can move to another domain its name sits under.'), '', '');
    // A chosen domain that's no longer offered (deleted meanwhile) is never replaced by another one quietly: the menu asks
    $candidate_ids = array();
    foreach ($candidates as $candidate) $candidate_ids = array_merge($candidate_ids, array_column($candidate['rows'], 'id'));
    if (!in_array((int) $new_domain_id, $candidate_ids, true)) echo $form->showDropdownOption('0', _('Choose a domain'), '0');
    foreach ($candidates as $candidate) {
        foreach ($candidate['rows'] as $candidate_row) {
            $label = $candidate['name'] . (count($candidate['rows']) > 1 ? ' (' . $candidate_row['label'] . ')' : '');
            echo $form->showDropdownOption((string) $candidate_row['id'], $esc((new DomainMOD\Unsanitize())->text($label)), (string) $new_domain_id);
        }
    }
    echo $form->showDropdownBottom('', 'new_domain_id');

    echo $form->showInputText('new_subdomain', _('Subdomain'), _('The full hostname, such as blog.example.com.'), $new_subdomain, '255', '', '1', '', '', '', 'ltr');

    echo $form->showDropdownTop('new_ip_id', _('IP Address'), '', '', '');
    echo $form->showDropdownOption('0', _('None'), (string) $new_ip_id);
    foreach ($ip_choices as $ip_id => $ip_label) echo $form->showDropdownOption((string) $ip_id, $esc($ip_label), (string) $new_ip_id);
    echo $form->showDropdownBottom('', 'new_ip_id');

    echo $form->showHostingServicesMenu(DomainMOD\DomainHostingLinks::FIELD, $new_service_ids, $services, '', '', 'new_ip_id', $service_ips, true);

    echo $form->showDropdownTop('new_active', _('Status'), '', '', '');
    foreach (DomainMOD\Subdomains::statusNames() as $status_code => $status_name) echo $form->showDropdownOption((string) $status_code, $esc($status_name), (string) $new_active);
    echo $form->showDropdownBottom('', 'new_active');

    echo $form->showInputTextarea('new_notes', _('Notes'), '', $unsanitize->text($new_notes), '', '', '');

    echo $layout->formSection(_('Subdomain'), 'subdomain', ob_get_clean());

    foreach ($candidates as $candidate) {
        foreach ($candidate['rows'] as $candidate_row) echo $form->showInputHidden('parent_names[' . (int) $candidate_row['id'] . ']', $candidate['name']);
    }
    // A form shown again after a failed Save (busy, or a field error) keeps the name and parent it was first drawn with,
    // so a rename or move made meanwhile is still caught. Only a Save refused as changed is drawn again from the
    // subdomain as it is now.
    $keep_drawn = $_SERVER['REQUEST_METHOD'] == 'POST' && empty($generation_refused);
    echo $form->showInputHidden('name_was', $keep_drawn && is_string($_POST['name_was'] ?? null) ? $_POST['name_was'] : (string) $row->subdomain);
    echo $form->showInputHidden('parent_was', $keep_drawn && is_string($_POST['parent_was'] ?? null)
        ? (string) DomainMOD\Hosting::postedInt($_POST['parent_was'], 0) : (string) (int) $row->domain_id);
    echo $form->showInputHidden('generation', (string) $generation);
    echo $form->showInputHidden('subdomain_action', 'save');
    if ($can_change) echo $form->showSubmitButton(_('Save'), '', '');
    echo $form->showFormBottom('');

    // The certificates linked to it, read-only and outside the form
    ob_start();
    if (!$certificates) {
        echo '<p class="domainmod-span-all mb-3">' . _('No SSL certificates are linked to this subdomain. Choose it on a certificate\'s edit page.') . '</p>';
    } else { ?>
        <div class="domainmod-span-all mb-3"><div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('SSL Certificates'), ENT_QUOTES, 'UTF-8'); ?>">
        <table class="table domainmod-dense-table domainmod-table-start">
            <thead>
            <tr>
                <th scope="col"><?php echo _('SSL Certificate'); ?></th>
                <th scope="col"><?php echo _('Expiry Date'); ?></th>
            </tr>
            </thead>
            <tbody><?php
            foreach ($certificates as $certificate) { ?>
                <tr>
                    <td><a href="../ssl/edit.php?sslcid=<?php echo (int) $certificate->id; ?>"><?php echo $esc($unsanitize->text($certificate->name)); ?></a></td>
                    <td><?php echo $layout->ltr((string) $certificate->expiry_date); ?></td>
                </tr><?php
            } ?>
            </tbody>
        </table>
        </div></div><?php
    }
    // TRANSLATORS: The heading of the card listing a subdomain's SSL certificates. %s is how many there are.
    echo '<div class="domainmod-form">' . $layout->formSection(sprintf(_('SSL Certificates (%s)'), number_format(count($certificates))), 'certificates', ob_get_clean()) . '</div>';

    echo '<div class="domainmod-form">' . DomainMOD\ChangeHistoryListColumns::editSection($pdo, 'subdomain', $sid, (int) ($system->authFlags()['admin'] ?? 0) === 1) . '</div>';

    // Written out rather than the shared Danger Zone (Layout::dangerZone(), which posts del=1 and the page's own
    // fields), since its form posts subdomain_action=delete with the name, parent, and generation the page was drawn with
    if ($can_change) { ?>
        <div class="domainmod-danger-zone">
            <h2 class="h3 mt-5"><?php echo _('Danger Zone'); ?></h2>
            <div class="bg-danger-subtle border border-danger-subtle rounded-3 p-3">
                <div class="d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3">
                    <div>
                        <strong class="d-block"><?php echo _('Delete this subdomain'); ?></strong>
                        <span class="text-body-secondary"><?php echo sprintf(htmlspecialchars(_('This removes %s from %s. It can\'t be undone.'), ENT_QUOTES, 'UTF-8'), '<strong>' . $layout->ltr((string) $row->subdomain) . '</strong>', SOFTWARE_TITLE)
                            . ' ' . _('Its links to hosting services go with it, and any SSL certificates linked to it are kept without a subdomain.'); ?></span>
                    </div>
                    <div class="flex-shrink-0"><button type="button" class="btn btn-danger" data-bs-toggle="modal" data-bs-target="#subdomain-delete-confirm"><?php echo DomainMOD\Format::toUpper(_('Delete')); ?></button></div>
                </div>
            </div>
        </div>

        <div class="modal fade" id="subdomain-delete-confirm" tabindex="-1" aria-labelledby="subdomain-delete-confirm-title" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h4 class="modal-title" id="subdomain-delete-confirm-title"><?php echo _('Delete Subdomain'); ?></h4>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?php echo _('Close'); ?>"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-0"><?php echo sprintf(htmlspecialchars(_('Are you sure you want to delete %s?'), ENT_QUOTES, 'UTF-8'), '<strong>' . $layout->ltr((string) $row->subdomain) . '</strong>'); ?>
                            <?php echo _('It can\'t be undone. Its earlier changes stay in the Change History.'); ?></p>
                    </div>
                    <div class="modal-footer justify-content-between">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo DomainMOD\Format::toUpper(_('Cancel')); ?></button>
                        <form method="post" class="d-inline">
                            <?php echo $form->showCsrfField();
                            echo $form->showInputHidden('subdomain_action', 'delete');
                            echo $form->showInputHidden('name_was', (string) $row->subdomain);
                            echo $form->showInputHidden('parent_was', (string) (int) $row->domain_id);
                            echo $form->showInputHidden('generation', (string) $generation); ?>
                            <button type="submit" class="btn btn-danger"><?php echo DomainMOD\Format::toUpper(_('Yes, Delete')); ?></button>
                        </form>
                    </div>
                </div>
            </div>
        </div><?php
    }

    echo '<div class="domainmod-back-next mt-3">' . $layout->linkButton('./', _('Go Back'), 'secondary', 'bi-arrow-left') . '</div>';

} ?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; //@formatter:on ?>
</body>
</html>
