<?php
/**
 * /admin/sso/index.php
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
$layout = new DomainMOD\Layout();
$form = new DomainMOD\Form();
$time = new DomainMOD\Time();
$log = new DomainMOD\Log('/admin/sso/index.php');

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/admin-sso.inc.php';

header('Cache-Control: no-store');

$system->authCheck();
$system->checkAdminUser($_SESSION['s_is_admin'] ?? 0);
// The live roles (System::authFlags()), never the session's cached flags, for viewing and for each Save and Test
$auth_flags = $system->authFlags();
$system->checkAdminUser($auth_flags['admin']);
$pdo = $deeb->cnxx;

/*
 * Administration -> Single Sign-On (see .data/plans/SSO-PLAN.local.md, "Settings"): one OpenID Connect provider, kept
 * in sso_providers' row 1. Save and Test are POSTs with the session's token (checked by debug.inc.php), and the
 * read-only and demo checks come before anything is written or fetched, so read-only administrators can view the page
 * but not save or test. Save fetches the discovery document and keys first (except a save that only turns single
 * sign-on off), then writes everything in one transaction that takes the settings row lock (KeyState::writer(), for the
 * client secret), then the provider's row, and checks the acting administrator again on the locked rows.
 */
$available = DomainMOD\Sso::isAvailableNow($pdo);
$provider = $available ? DomainMOD\Sso::provider($pdo) : false;
$settings = DomainMOD\Sso::settings($pdo);
$identity = new DomainMOD\SsoIdentity($pdo);
$test_lines = array();

// A field's posted text, or the stored value when the form wasn't posted
$field = function ($name, $stored = '') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return (string) $stored;
    return is_string($_POST['new_' . $name] ?? null) ? trim($_POST['new_' . $name]) : '';
};
$flag = function ($name, $stored = 0) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return (int) $stored;
    return (int) ($_POST['new_' . $name] ?? 0) === 1 ? 1 : 0;
};

$p = is_array($provider) ? $provider : array();
$new_active = $flag('active', $p['active'] ?? 0);
$new_name = $field('name', $p['name'] ?? '');
$new_issuer = $field('issuer', $p['issuer'] ?? '');
$new_client_id = $field('client_id', $p['client_id'] ?? '');
$new_client_secret = $_SERVER['REQUEST_METHOD'] === 'POST' && is_string($_POST['new_client_secret'] ?? null) ? $_POST['new_client_secret'] : '';
$new_client_secret_remove = (int) ($_POST['new_client_secret_remove'] ?? 0) === 1;
$new_client_auth = $field('client_auth', $p['client_auth'] ?? 'basic');
$new_scopes = $field('scopes', $p['scopes'] ?? '');
$new_link_by_email = $flag('link_by_email', $p['link_by_email'] ?? 0);
$new_create_users = $flag('create_users', $p['create_users'] ?? 0);
$new_allowed_domains = $field('allowed_domains', $p['allowed_domains'] ?? '');
$new_group_roles = $flag('group_roles', $p['group_roles'] ?? 0);
$new_groups_claim = $field('groups_claim', $p['groups_claim'] ?? '');
$new_admin_group = $field('admin_group', $p['admin_group'] ?? '');
$new_readwrite_group = $field('readwrite_group', $p['readwrite_group'] ?? '');
$new_readonly_group = $field('readonly_group', $p['readonly_group'] ?? '');
$new_require_mfa = $flag('require_mfa', $p['require_mfa'] ?? 0);
$new_provider_logout = $flag('provider_logout', $p['provider_logout'] ?? 0);
$new_session_hours = (int) $field('session_hours', $p['session_hours'] ?? DomainMOD\Sso::SESSION_HOURS_DEFAULT);
$action = is_string($_POST['sso_action'] ?? null) ? $_POST['sso_action'] : '';

// A value with a character that needs four bytes in UTF-8, which the utf8 columns and connection can't hold unchanged
$four_byte = function ($value) {
    return preg_match('/[\x{10000}-\x{10FFFF}]/u', (string) $value) === 1 || !mb_check_encoding((string) $value, 'UTF-8');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, array('save', 'test'), true)) {

    $system->readOnlyCheck(WEB_ROOT . '/admin/sso/');
    if (DEMO_INSTALLATION == true || !$available || !$provider) {
        $_SESSION['s_message_danger'] .= _('You are not authorized to perform that action.') . '<BR>';
        header('Location: ' . WEB_ROOT . '/admin/sso/');
        exit;
    }

    // ===== The form's own checks =====
    if (!in_array($new_client_auth, array('basic', 'post'), true)) $new_client_auth = 'basic';
    if ($new_session_hours < DomainMOD\Sso::SESSION_HOURS_MIN || $new_session_hours > DomainMOD\Sso::SESSION_HOURS_MAX) {
        // TRANSLATORS: %1$s and %2$s are the shortest and longest Session Length allowed, in hours (the plural follows %2$s)
        $form->addFieldError('new_session_hours', sprintf(ngettext('Choose between %1$s and %2$s hour.', 'Choose between %1$s and %2$s hours.',
            DomainMOD\Sso::SESSION_HOURS_MAX), DomainMOD\Sso::SESSION_HOURS_MIN, DomainMOD\Sso::SESSION_HOURS_MAX));
    }
    foreach (array('name' => 100, 'client_id' => 255, 'scopes' => 255, 'groups_claim' => 100, 'admin_group' => 255,
        'readwrite_group' => 255, 'readonly_group' => 255) as $name => $max) {
        $value = ${'new_' . $name};
        if (mb_strlen($value, 'UTF-8') > $max || $four_byte($value)) {
            // TRANSLATORS: %s is a number of characters
            $form->addFieldError('new_' . $name, sprintf(ngettext('This can be at most %s character, without emoji.',
                'This can be at most %s characters, without emoji.', $max), $max));
        }
    }
    if ($four_byte($new_allowed_domains) || mb_strlen($new_allowed_domains, 'UTF-8') > 10000) $form->addFieldError('new_allowed_domains', _('Enter domains only, such as example.com.'));
    if ($new_issuer !== '') {
        if (strlen($new_issuer) > DomainMOD\Sso::ISSUER_MAX || $four_byte($new_issuer) || !DomainMOD\Sso::isHttpsUrl($new_issuer)
            || strpos($new_issuer, '?') !== false || strpos($new_issuer, '#') !== false) {
            // TRANSLATORS: %s is a number of characters
            $form->addFieldError('new_issuer', sprintf(ngettext('Enter the issuer as an https:// address of at most %s character.',
                'Enter the issuer as an https:// address of at most %s characters.', DomainMOD\Sso::ISSUER_MAX), DomainMOD\Sso::ISSUER_MAX));
        } elseif (preg_match('~^https://login\.microsoftonline\.com/(common|organizations|consumers)/~i', $new_issuer)) {
            $form->addFieldError('new_issuer', _("Microsoft Entra ID's multi-tenant issuers aren't accepted. Use your own tenant's issuer, with its tenant ID."));
        }
    }
    if ($new_client_secret !== '' && (strlen($new_client_secret) > DomainMOD\Sso::SECRET_MAX || $four_byte($new_client_secret)
        || strpos($new_client_secret, DomainMOD\SecretBox::PREFIX) === 0)) {
        // TRANSLATORS: %1$s is a number of characters, and %2$s is the text the client secret can't start with
        $form->addFieldError('new_client_secret', sprintf(ngettext("The client secret can be at most %1\$s character, without emoji, and can't start with %2\$s.",
            "The client secret can be at most %1\$s characters, without emoji, and can't start with %2\$s.", DomainMOD\Sso::SECRET_MAX),
            number_format(DomainMOD\Sso::SECRET_MAX), '&lt;enc1&gt;'));
    }
    if ($new_active === 1) {
        if ($new_name === '') $form->addFieldError('new_name', _('Enter a name for the provider, for the sign-in button.'));
        if ($new_issuer === '') $form->addFieldError('new_issuer', _('Enter the issuer URL.'));
        if ($new_client_id === '') $form->addFieldError('new_client_id', _('Enter the client ID.'));
        if ($new_group_roles === 1 && ($new_groups_claim === '' || ($new_admin_group === '' && $new_readwrite_group === '' && $new_readonly_group === ''))) {
            $form->addFieldError('new_groups_claim', _('Enter the groups claim and at least one group, or turn off Roles From Groups.'));
        }
    }

    if (DomainMOD\Form::$field_errors === array() && $action === 'test') {

        // ===== Test: fetch and check the discovery document and keys for the form's values, never saving anything =====
        $unit = DomainMOD\Sso::fetchUnit($new_issuer, $new_client_auth);
        if (!$unit['ok']) {
            $test_lines[] = array('danger', $unit['problem']);
        } else {
            $types = array();
            foreach ($unit['keys'] as $key) $types[] = $key['alg'];
            $test_lines[] = array('success', _("The discovery document was found, and its issuer matches."));
            $test_lines[] = array('success', sprintf(ngettext('%1$s signing key DomainMOD can use (%2$s).', '%1$s signing keys DomainMOD can use (%2$s).', count($types)), count($types), implode(', ', array_unique($types))));
            $test_lines[] = array('info', sprintf(_('Token endpoint: %s'), $unit['doc']['token_endpoint']));
            $methods = $unit['doc']['code_challenge_methods_supported'] ?? null;
            if (is_array($methods) && !in_array('S256', $methods, true)) $test_lines[] = array('warning', _("The provider doesn't list PKCE's S256 method."));
            if (!isset($unit['doc']['end_session_endpoint']) && $new_provider_logout === 1) $test_lines[] = array('warning', sprintf(_('%s has no sign-out address, so Also Sign Out of the Provider does nothing.'), $new_name));
        }
        if (DomainMOD\Sso::httpsProblem($settings['full_url'] ?? '') !== '') {
            $test_lines[] = array('warning', _('Single sign-on only works while the Full DomainMOD URL is an https:// address for this installation and HTTPS is forced (see the User Guide).'));
        } elseif (!DomainMOD\Sso::hostMatches($settings['full_url'], $_SERVER['HTTP_HOST'] ?? '')) {
            $test_lines[] = array('warning', sprintf(_("This page was opened at a different host or port than the Full DomainMOD URL (%s), so sign-ins started here won't work."), DomainMOD\Sso::baseUrl($settings['full_url'])));
        }

    } elseif (DomainMOD\Form::$field_errors === array() && $action === 'save') {

        // ===== Save =====
        // A save that leaves single sign-on on fetches the discovery document and keys first, with no lock held
        $unit = null;
        if ($new_active === 1) {
            $unit = DomainMOD\Sso::fetchUnit($new_issuer, $new_client_auth);
            if (!$unit['ok']) $form->addFieldError('new_issuer', $unit['problem']);
        }

        if (DomainMOD\Form::$field_errors === array()) {

            $secret_to_store = DomainMOD\Form::savedSecretToStore($new_client_secret, $new_client_secret_remove);
            $pdo->beginTransaction();
            try {

                $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ADMIN, $_SESSION['s_user_id']);
                // The settings row lock first (for the client secret), then the provider's row
                $writer = DomainMOD\KeyState::writer($pdo);
                $locked_settings = DomainMOD\Sso::lockSettings($pdo);
                $locked = DomainMOD\Sso::lockProvider($pdo);
                if (!$locked) throw new DomainMOD\LastAdministratorException(_('You are not authorized to perform that action.'));
                if (DomainMOD\Sso::actorProblem($pdo, $_SESSION, $locked_settings, $locked) !== '') {
                    throw new DomainMOD\LastAdministratorException(DomainMOD\LastAdministrator::actorMessage());
                }

                // The secret checks, again on the locked row, so a form opened before another administrator's change
                // can't turn single sign-on on without a secret, or send a secret to an issuer it wasn't saved for
                $issuer_changed = $new_issuer !== (string) $locked['issuer'] || $new_client_id !== (string) $locked['client_id'];
                if ($issuer_changed && $secret_to_store === null && (string) $locked['client_secret'] !== '') {
                    $form->addFieldError('new_client_secret', _('Enter the client secret again, since the issuer or client ID changed.'));
                    throw new DomainMOD\LastAdministratorException('');
                }
                if ($issuer_changed && $secret_to_store === '' && $new_active === 1) {
                    $form->addFieldError('new_client_secret', _('Enter the client secret again, since the issuer or client ID changed.'));
                    throw new DomainMOD\LastAdministratorException('');
                }
                $secret_left = $secret_to_store === null ? (string) $locked['client_secret'] : $secret_to_store;
                if ($new_active === 1 && $secret_left === '') {
                    $form->addFieldError('new_client_secret', _('A client secret is needed while single sign-on is on.'));
                    throw new DomainMOD\LastAdministratorException('');
                }
                if ($secret_to_store !== null) $secret_to_store = $writer->store('sso_providers', 'client_secret', DomainMOD\Sso::PROVIDER_ID, $secret_to_store);

                // A change to who can sign in raises the registration counter, so a link must be used again before an
                // administrator can turn its user's password sign-in off
                $groups_changed = $new_group_roles !== (int) $locked['group_roles']
                    || ($new_group_roles === 1 && ($new_groups_claim !== (string) $locked['groups_claim']
                        || $new_admin_group !== (string) $locked['admin_group'] || $new_readwrite_group !== (string) $locked['readwrite_group']
                        || $new_readonly_group !== (string) $locked['readonly_group']));
                $registration_changed = $issuer_changed || $groups_changed || $new_require_mfa !== (int) $locked['require_mfa'];

                // Turning group roles on or off, or changing its claim or groups while it's on, sets every user without
                // password sign-in to read-only and not an administrator (recorded as this administrator's change), so
                // an administrator sets their roles again rather than finding roles left over from the provider
                if ($groups_changed) {
                    $stmt = $pdo->query("
                        SELECT id
                        FROM users
                        WHERE password_sign_in = '0'
                          AND (admin <> '0' OR `read_only` <> '1')
                        ORDER BY id
                        FOR UPDATE");
                    $reset_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
                    $stmt->closeCursor();
                    if ($reset_ids) {
                        $roles_before = $history_op->capture('user', $reset_ids, array('admin', 'read_only'));
                        $stmt = $pdo->prepare("
                            UPDATE users
                            SET admin = '0',
                                `read_only` = '1',
                                two_factor_stamp = :stamp
                            WHERE id = :user_id");
                        $two_factor = new DomainMOD\TwoFactor();
                        foreach ($reset_ids as $reset_id) {
                            $stmt->bindValue('stamp', $two_factor->newStamp(), PDO::PARAM_STR);
                            $stmt->bindValue('user_id', $reset_id, PDO::PARAM_INT);
                            $stmt->execute();
                        }
                        $history_op->compare($roles_before);
                    }
                }

                // A new issuer or client ID clears every outstanding link code (bookkeeping), so a code made for the old
                // provider can't link an identity from the new one
                if ($issuer_changed) {
                    $stmt = $pdo->prepare("UPDATE users SET sso_link_code_hash = '', sso_link_code_until = :never WHERE sso_link_code_hash <> ''");
                    $stmt->bindValue('never', DomainMOD\Sso::NEVER, PDO::PARAM_STR);
                    $stmt->execute();
                }

                $before = $history_op->capture('sso', array(DomainMOD\Sso::PROVIDER_ID));
                $stamp = $time->stamp();
                $sets = "
                    active = :active,
                    name = :name,
                    issuer = :issuer,
                    client_id = :client_id,
                    client_auth = :client_auth,
                    scopes = :scopes,
                    link_by_email = :link_by_email,
                    create_users = :create_users,
                    allowed_domains = :allowed_domains,
                    group_roles = :group_roles,
                    groups_claim = :groups_claim,
                    admin_group = :admin_group,
                    readwrite_group = :readwrite_group,
                    readonly_group = :readonly_group,
                    require_mfa = :require_mfa,
                    provider_logout = :provider_logout,
                    session_hours = :session_hours,
                    revision = revision + 1,
                    registration = registration + " . ($registration_changed ? '1' : '0') . ",
                    update_time = :update_time";
                if ($secret_to_store !== null) $sets .= ",
                    client_secret = :client_secret";
                if ($unit !== null) $sets .= ",
                    discovery = :discovery,
                    jwks = :jwks,
                    cache_time = :cache_time,
                    cache_attempt_time = :cache_attempt_time,
                    cache_version = cache_version + 1";
                $stmt = $pdo->prepare("UPDATE sso_providers SET " . $sets . " WHERE id = :id");
                foreach (array('active' => $new_active, 'link_by_email' => $new_link_by_email, 'create_users' => $new_create_users,
                    'group_roles' => $new_group_roles, 'require_mfa' => $new_require_mfa, 'provider_logout' => $new_provider_logout,
                    'session_hours' => $new_session_hours, 'id' => DomainMOD\Sso::PROVIDER_ID) as $name => $value) {
                    $stmt->bindValue($name, (int) $value, PDO::PARAM_INT);
                }
                foreach (array('name' => $new_name, 'issuer' => $new_issuer, 'client_id' => $new_client_id, 'client_auth' => $new_client_auth,
                    'scopes' => $new_scopes, 'allowed_domains' => $new_allowed_domains, 'groups_claim' => $new_groups_claim,
                    'admin_group' => $new_admin_group, 'readwrite_group' => $new_readwrite_group, 'readonly_group' => $new_readonly_group,
                    'update_time' => $stamp) as $name => $value) {
                    $stmt->bindValue($name, (string) $value, PDO::PARAM_STR);
                }
                if ($secret_to_store !== null) $stmt->bindValue('client_secret', $secret_to_store, PDO::PARAM_STR);
                if ($unit !== null) {
                    $stmt->bindValue('discovery', $unit['discovery'], PDO::PARAM_STR);
                    $stmt->bindValue('jwks', $unit['jwks'], PDO::PARAM_STR);
                    $stmt->bindValue('cache_time', $stamp, PDO::PARAM_STR);
                    $stmt->bindValue('cache_attempt_time', $stamp, PDO::PARAM_STR);
                }
                $stmt->execute();
                $history_op->compare($before);
                $history_op->finish();
                $pdo->commit();
                DomainMOD\Sso::forgetAvailability();

                $_SESSION['s_message_success'] .= _('The single sign-on settings were saved.') . '<BR>';
                if ($groups_changed && !empty($reset_ids)) {
                    $_SESSION['s_message_warning'] .= sprintf(ngettext('%s user without password sign-in was set to read-only. Set their roles again on Administration -> Users.',
                        '%s users without password sign-in were set to read-only. Set their roles again on Administration -> Users.', count($reset_ids)), count($reset_ids)) . '<BR>';
                }
                header('Location: ' . WEB_ROOT . '/admin/sso/');
                exit;

            } catch (DomainMOD\CredentialSaveException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $form->addFieldError('new_client_secret', $e->getMessage());
            } catch (DomainMOD\LastAdministratorException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($e->getMessage() !== '') $_SESSION['s_message_danger'] .= htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '<BR>';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $log->critical('Unable to save the single sign-on settings', array('Error' => get_class($e)));
                throw $e;
            }

        }

    }

}

// ===== What the page shows =====
$problems = array();
$linked_count = 0;
$token_endpoint = '';
if ($available && $provider) {
    if (DomainMOD\RestoreGeneration::current() === null) {
        $problems[] = array(_("Single sign-on can't start"), sprintf(_("%s's temp folder isn't writable, so single sign-on can't be used. Make the temp folder writable by the web server."), SOFTWARE_TITLE));
    }
    if ((int) $provider['active'] === 1 && DomainMOD\Sso::isStale($provider)) {
        $stale_hours = intdiv(DomainMOD\Sso::CACHE_MAX_AGE, 3600);
        $problems[] = array(_("Single sign-on's keys are out of date"),
            // TRANSLATORS: %s is a number of hours
            sprintf(ngettext("The provider's signing keys are more than %s hour old or can't be used, so sign-ins through it are refused until they're refreshed. Check that the provider can be reached, then save this page.",
                "The provider's signing keys are more than %s hours old or can't be used, so sign-ins through it are refused until they're refreshed. Check that the provider can be reached, then save this page.", $stale_hours), $stale_hours));
    }
    if ((int) $provider['active'] === 1 && DomainMOD\Sso::httpsProblem($settings['full_url'] ?? '') !== '') {
        $problems[] = array(_('Single sign-on needs HTTPS'), _('Single sign-on only works while the Full DomainMOD URL is an https:// address for this installation and HTTPS is forced (see the User Guide).'));
    }
    $secret_state = DomainMOD\Sso::secret($provider);
    if ($secret_state->isUnreadable()) {
        $problems[] = array(_("The client secret can't be read"), DomainMOD\Form::unreadableNote());
    }
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM user_identities AS ui
        JOIN users AS u ON u.id = ui.user_id
        WHERE ui.issuer = :issuer
          AND u.identity_key <> ''
          AND BINARY ui.user_key = BINARY u.identity_key");
    $stmt->bindValue('issuer', (string) $provider['issuer'], PDO::PARAM_LOB);
    $stmt->execute();
    $linked_count = (int) $stmt->fetchColumn();
    $stmt->closeCursor();
    $token_endpoint = (string) (DomainMOD\Sso::discovery($provider)['token_endpoint'] ?? '');
}
$can_change = $auth_flags['read_only'] === 0 && DEMO_INSTALLATION == false;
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
if (!$available || !$provider) {

    echo '<p>' . htmlspecialchars(_('Single sign-on becomes available after the next database update.'), ENT_QUOTES, 'UTF-8') . '</p>';

} else {

    foreach ($problems as list($headline, $summary)) echo $system->showProblem($headline, $summary);

    foreach ($test_lines as list($kind, $line)) {
        $method = array('success' => 'showMessageSuccessInline', 'danger' => 'showMessageDanger', 'warning' => 'showMessageWarning', 'info' => 'showMessageInfo')[$kind];
        echo $system->$method(htmlspecialchars($line, ENT_QUOTES, 'UTF-8'));
    }

    echo '<p>' . htmlspecialchars(_('Let people sign in through an OpenID Connect provider, such as Okta, Microsoft Entra ID, Google Workspace, Keycloak, or Authentik. Password sign-in keeps working alongside it.'), ENT_QUOTES, 'UTF-8') . '</p>';
    echo '<p>' . htmlspecialchars(_("A single sign-on session skips DomainMOD's own MFA, so make sure the provider requires MFA."), ENT_QUOTES, 'UTF-8') . '</p>';

    $facts = array(
        array('label' => _('Redirect URI'), 'value' => DomainMOD\Sso::redirectUri($settings['full_url'] ?? ''), 'ltr' => true),
        array('label' => _('Sign-Out Return Address'), 'value' => DomainMOD\Sso::signOutReturn($settings['full_url'] ?? ''), 'ltr' => true),
        array('label' => _('Linked Users'), 'value' => number_format($linked_count)));
    if ($token_endpoint !== '') $facts[] = array('label' => _('Token Endpoint in Use'), 'value' => $token_endpoint, 'ltr' => true);
    if (!DomainMOD\Time::isUnset($provider['cache_time'])) $facts[] = array('label' => _('Keys Last Fetched'), 'value' => $time->toUserTimezone($provider['cache_time'], 'Y-m-d H:i'), 'ltr' => true);
    echo $layout->factList($facts);

    echo $form->showFormTop('');
    ob_start();
    echo $form->showSwitch(_('Use Single Sign-On'), '', 'new_active', $new_active, '<div class="domainmod-span-all mb-3">', '</div>');
    echo $form->showInputText('new_name', _('Provider Name') . ' (100)', _('Shown on the sign-in button, such as Okta.'), $new_name, '100', '', '', '', '');
    echo $form->showInputText('new_issuer', _('Issuer URL'), $linked_count > 0 ? sprintf(ngettext('Changing it leaves the %s linked user unable to sign in until they link again.', 'Changing it leaves the %s linked users unable to sign in until they link again.', $linked_count), number_format($linked_count)) : '', $new_issuer, '255', '', '', '', '', '', 'ltr');
    echo $form->showInputText('new_client_id', _('Client ID'), _('Some providers give each app registration its own user IDs, so changing it can mean linking users again.'), $new_client_id, '255', '', '', '', '', '', 'ltr');
    echo $form->showSavedPassword('new_client_secret', _('Client Secret'), (string) $provider['client_secret'] !== '', '1000', $new_client_secret_remove,
        _('Enter it again whenever the issuer or client ID changes.'), isset($secret_state) && $secret_state->isUnreadable());
    echo $form->showRadioTop(_('Send the Client Secret With'), '', '<div class="domainmod-span-all">');
    echo $form->showRadioOption('new_client_auth', 'basic', _('Client Secret Basic'), $new_client_auth, '', '');
    echo $form->showRadioOption('new_client_auth', 'post', _('Client Secret Post'), $new_client_auth, '', '');
    echo $form->showRadioBottom('</div>');
    echo $form->showInputText('new_scopes', _('Extra Scopes'), _('Added to openid, email, and profile, separated by spaces, such as groups.'), $new_scopes, '255', '', '', '', '', '', 'ltr');
    echo $layout->formSection(_('Provider'), 'provider', ob_get_clean());

    ob_start();
    echo $form->showSwitch(_('Link Accounts by Email'), _("Links a user added on Administration -> Users who has never signed in, on their first sign-in, by an email address in the allowed domains. Turn it on only when the provider really verifies addresses and users can't change their own email without verifying it again. Microsoft Entra ID's email is never used, and administrators are never linked this way."), 'new_link_by_email', $new_link_by_email, '<div class="domainmod-span-all mb-3">', '</div>');
    echo $form->showSwitch(_('Create Users on First Sign-In'), _('Needs Roles From Groups, so only people in one of the three groups are created. For Google Workspace, with Roles From Groups off, they need a verified address in an allowed domain instead. New users are read-only unless their group says otherwise.'), 'new_create_users', $new_create_users, '<div class="domainmod-span-all mb-3">', '</div>');
    echo $form->showInputTextarea('new_allowed_domains', _('Allowed Email Domains'), _('One per line, such as example.com. Used for linking by email, and for Google Workspace accounts.'), $new_allowed_domains, '', '<div class="domainmod-span-all">', '</div>', '', 'ltr');
    echo $layout->formSection(_('Linking and New Users'), 'linking', ob_get_clean());

    ob_start();
    echo $form->showSwitch(_('Roles From Groups'), _("Each sign-in needs the user to be in one of the three groups, and sets the roles of users without password sign-in from them. Turning this on or off, or changing the claim or a group while it's on, sets every user without password sign-in to read-only. Google Workspace doesn't send groups."), 'new_group_roles', $new_group_roles, '<div class="domainmod-span-all mb-3">', '</div>');
    echo $form->showInputText('new_groups_claim', _('Groups Claim'), _('Such as groups, or roles for Microsoft Entra ID app roles.'), $new_groups_claim, '100', '', '', '', '', '', 'ltr');
    echo $form->showInputText('new_admin_group', _('Administrator Group'), '', $new_admin_group, '255', '', '', '', '', '', 'ltr');
    echo $form->showInputText('new_readwrite_group', _('Read-Write Group'), '', $new_readwrite_group, '255', '', '', '', '', '', 'ltr');
    echo $form->showInputText('new_readonly_group', _('Read-Only Group'), '', $new_readonly_group, '255', '', '', '', '', '', 'ltr');
    echo $layout->formSection(_('Roles'), 'roles', ob_get_clean());

    ob_start();
    echo $form->showDropdownTop('new_session_hours', _('Session Length'), _('A single sign-on session ends after this long, so someone the provider removes loses access within that time.'), '', '<div class="domainmod-span-all">');
    for ($hours = DomainMOD\Sso::SESSION_HOURS_MIN; $hours <= DomainMOD\Sso::SESSION_HOURS_MAX; $hours++) {
        echo $form->showDropdownOption($hours, sprintf(ngettext('%s Hour', '%s Hours', $hours), $hours), $new_session_hours);
    }
    echo $form->showDropdownBottom('</div>');
    echo $form->showSwitch(_('Require the Provider to Report MFA'), _("Refuses a sign-in unless the ID token's amr claim includes mfa. Leave it off for Microsoft Entra ID and Google, which don't send it."), 'new_require_mfa', $new_require_mfa, '<div class="domainmod-span-all mb-3">', '</div>');
    echo $form->showSwitch((DomainMOD\Sso::displayName($provider) !== '' ? sprintf(_('Also Sign Out of %s'), htmlspecialchars(DomainMOD\Sso::displayName($provider), ENT_QUOTES, 'UTF-8')) : _('Also Sign Out of the Provider')), _('When a user signs out, they are signed out of the provider too. Register the sign-out return address with the provider first.'), 'new_provider_logout', $new_provider_logout, '<div class="domainmod-span-all mb-3">', '</div>');
    echo $layout->formSection(_('Sessions'), 'sessions', ob_get_clean());

    if ($can_change) { ?>
    <div class="d-flex flex-wrap gap-2">
        <button type="submit" name="sso_action" value="save" class="btn btn-danger"><?php echo _('Save'); ?></button>
        <button type="submit" name="sso_action" value="test" class="btn btn-outline-secondary"><?php echo _('Test'); ?></button>
    </div><?php
    }
    echo $form->showFormBottom('');

}
?>
<p class="text-body-secondary small mt-3 mb-0"><?php
// TRANSLATORS: The two %s wrap the link to the Single Sign-On page of the User Guide and must stay.
echo sprintf(htmlspecialchars(_('See %sSingle Sign-On%s in the User Guide for how to set up a provider.'), ENT_QUOTES, 'UTF-8'), '<a target="_blank" href="https://domainmod.org/docs/userguide/single-sign-on/">', '</a>'); ?></p>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
