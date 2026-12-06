<?php
/**
 * /settings/calendar-feed/index.php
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
$log = new DomainMOD\Log('/settings/calendar-feed/index.php');
$layout = new DomainMOD\Layout();
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/config-demo.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/settings-calendar-feed.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

// A new feed's address can be on this page, so no copy of it is ever cached
header('Cache-Control: no-store');

/*
 * The Calendar Feed page (see DomainMOD\CalendarFeed): turns the user's private calendar feed on, saves its choices,
 * resets its address, and turns it off. Each is a POST with the session's security token (checked for every signed-in
 * POST in debug.inc.php), read only from $_POST, and ends with a redirect back here, so following a link never changes
 * a feed. Read-only users can use it, as it changes only their own feed. Every write checks the administrator setting,
 * HTTPS, and the session again on locked rows (CalendarFeed::ownerWrite()).
 */
$user_id = (int) $_SESSION['s_user_id'];
$is_admin = (int) ($_SESSION['s_is_admin'] ?? 0) === 1;
$available = DomainMOD\CalendarFeed::isAvailable($pdo);
$allowed = $available && DomainMOD\CalendarFeed::isAllowed($pdo);
$hosting_shown = DomainMOD\Hosting::isAvailable($pdo);
$host_header = (string) ($_SERVER['HTTP_HOST'] ?? '');
$full_url = $available ? (string) $pdo->query("
    SELECT full_url
    FROM settings
    LIMIT 1")->fetchColumn() : '';
$setup_problem = $allowed ? DomainMOD\CalendarFeed::setupProblem($full_url, $host_header) : '';
$feed = $available ? DomainMOD\CalendarFeed::forUser($pdo, $user_id) : false;
$posted = array();

$action = $_SERVER['REQUEST_METHOD'] === 'POST' && is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

if ($action === 'done') {

    // The new address has been copied, so it's never shown again (only the one this page showed, see addressMark())
    if (DomainMOD\CalendarFeed::marksHeld($_SESSION, $_POST['mark'] ?? null)) unset($_SESSION[DomainMOD\CalendarFeed::SESSION_KEY]);
    header('Location: index.php');
    exit;

} elseif (in_array($action, array('on', 'save', 'reset', 'off'), true) && $available && DEMO_INSTALLATION == false) {

    $choices = array();
    if ($action === 'save') {

        $choices = DomainMOD\CalendarFeed::postedChoices($_POST, $hosting_shown, $feed);
        if ($choices['include_domains'] + $choices['include_hosting'] + $choices['include_ssl'] === 0) {
            $form->addFieldError('new_include_domains', $hosting_shown
                ? _('Choose at least one of domains, hosting services, and SSL certificates.')
                : _('Choose at least one of domains and SSL certificates.'));
        }
        if ($choices['segment_id'] < 0) $form->addFieldError('new_segment_id', _('Choose a segment, or every item.'));

    }

    if ($action !== 'save' || empty(DomainMOD\Form::$field_errors)) {

        try {

            $result = DomainMOD\CalendarFeed::ownerWrite($pdo, $_SESSION, $action, $choices, $host_header);

        } catch (Exception $e) {

            $log_message = 'Unable to update the calendar feed';
            $log->critical($log_message, array('Error' => $e));

            // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
            if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= $log_message . '<BR>';

            throw $e;

        }

        if ($result['result'] === 'session') {

            // The session no longer passes the sign-in checks (the password or MFA changed in another session, say), so
            // it ends, recorded in the Sign-in Log as System::authCheck() records it
            DomainMOD\SignInLog::sessionEnded($pdo);
            header('Location: ' . WEB_ROOT . '/logout.php');
            exit;

        }

        if ($result['result'] === 'ok') {

            if ($result['token'] !== '') {

                // The new address, held in the session (and only there) until the user clicks Done, so the redirect
                // and a reload show the same address
                $_SESSION[DomainMOD\CalendarFeed::SESSION_KEY] = array('user_id' => $user_id,
                    'token_hash' => $result['hash'],
                    'url' => $result['url']);

            } elseif ($action === 'off') {

                unset($_SESSION[DomainMOD\CalendarFeed::SESSION_KEY]);

            }

            if ($action === 'on') {
                $_SESSION['s_message_success'] .= _('Your calendar feed was turned on. Copy its address into your calendar app.') . '<BR>';
            } elseif ($action === 'reset') {
                $_SESSION['s_message_success'] .= _('Your calendar feed has a new address, and the old one no longer works.') . '<BR>';
            } elseif ($action === 'off') {
                $_SESSION['s_message_success'] .= _('Your calendar feed was turned off, and its address no longer works.') . '<BR>';
            } elseif ($result['token'] !== '') {
                $_SESSION['s_message_success'] .= _('Your choices were saved. Your calendar feed has a new address, and the old one no longer works.') . '<BR>';
            } else {
                $_SESSION['s_message_success'] .= _('Your choices were saved.') . '<BR>';
            }

        } elseif ($result['result'] === 'off') {

            $_SESSION['s_message_danger'] .= _('Calendar feeds are turned off, so nothing was changed.') . '<BR>';

        } elseif ($result['result'] === 'setup') {

            $_SESSION['s_message_danger'] .= _('Calendar feeds can only be set up over HTTPS at the Full DomainMOD URL, so nothing was changed.') . '<BR>';

        } elseif ($result['result'] === 'exists') {

            $_SESSION['s_message_warning'] .= _('Your calendar feed is already turned on.') . '<BR>';

        } elseif ($result['result'] === 'segment') {

            $_SESSION['s_message_danger'] .= _("That segment no longer exists, so your choices weren't saved.") . '<BR>';

        } else {

            $_SESSION['s_message_warning'] .= _('Your calendar feed is turned off, so there was nothing to change.') . '<BR>';

        }

        header('Location: index.php');
        exit;

    }

    $posted = $choices;

} elseif ($action !== '') {

    header('Location: index.php');
    exit;

}

// The new address, shown once, and only on a request that could set one up. A held address that no longer matches a
// stored feed is dropped on every visit (see newAddress()).
$held_address = $available ? DomainMOD\CalendarFeed::newAddress($_SESSION, $feed, $full_url) : '';
$new_address = $feed && $allowed && $setup_problem === '' ? $held_address : '';

$segments = $available ? $pdo->query("
    SELECT id, `name`
    FROM segments
    ORDER BY `name`")->fetchAll() : array();
$segment_missing = $feed && !DomainMOD\CalendarFeed::segmentExists($pdo, $feed['segment_id']);

// Why setting up a feed isn't offered on this request, in plain words (no link built from a setting that failed its check)
$setup_note = '';
// System Settings is a link in the sentence for administrators, who can open it, and plain text for everyone else
$settings_open = $is_admin ? '<a href="' . htmlspecialchars(WEB_ROOT . '/admin/settings/', ENT_QUOTES, 'UTF-8') . '">' : '';
$settings_close = $is_admin ? '</a>' : '';
if ($setup_problem === 'https') {
    $setup_note = _('Calendar feeds work only over HTTPS, and this connection isn\'t HTTPS, so a feed can\'t be turned on or reset here, and choices that give it a new address can\'t be saved.')
        // TRANSLATORS: %1$s is the app's name, DomainMOD, and %2$s and %3$s go around the link to System Settings.
        . ' ' . sprintf(_('If you use HTTPS through a proxy, an administrator needs to check that the proxy sets the X-Forwarded-Proto header itself, replacing any value it is sent, and that the Full %1$s URL in %2$sSystem Settings%3$s is an https address.'), SOFTWARE_TITLE, $settings_open, $settings_close)
        . ' ' . _('If a feed\'s address was ever opened over plain HTTP, reset it.');
} elseif ($setup_problem === 'url') {
    // TRANSLATORS: %1$s is the app's name, DomainMOD, and %2$s and %3$s go around the link to System Settings.
    $setup_note = sprintf(_('The Full %1$s URL in %2$sSystem Settings%3$s isn\'t a plain https address of this installation, so a feed can\'t be turned on or reset, and choices that give it a new address can\'t be saved.'), SOFTWARE_TITLE, $settings_open, $settings_close);
} elseif ($setup_problem === 'host') {
    $setup_note = sprintf(_('Calendar feeds can only be set up at the Full %s URL.'), SOFTWARE_TITLE) . ' <a href="'
        . htmlspecialchars(DomainMOD\Sso::baseUrl($full_url) . '/settings/calendar-feed/', ENT_QUOTES, 'UTF-8') . '">'
        . _('Go there') . '</a>';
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
$intro = '<p class="domainmod-span-all">' . _('Your calendar feed is a private address that your calendar app can subscribe to, so the renewal dates of your domains, hosting services, and SSL certificates show up in the calendar you already use, without signing in.') . '</p>';
$privacy = '<p class="domainmod-span-all">' . _('Anyone with the address can read your renewals, so keep it private. Calendar services such as Google, Apple, and Microsoft keep a copy of every calendar you subscribe to on their servers, with each item\'s name, registrar or provider, account, type, owner, and (if you include them) costs, and events can link to this installation.') . ' '
    . _('A web server may record the address in its logs. If the address is ever shared or exposed, reset it.') . '</p>';
// The page's main cards have no title, which would only repeat the page's own (Calendar Feed)
$card = function ($body, $title = '', $id = 'calendar-feed') use ($layout) {
    return $layout->formSection($title, $id, $body);
};

if (DEMO_INSTALLATION == true) {

    // The demo explains the feature with the button turned off, and never allows feeds
    echo '<div class="domainmod-form mb-5">' . $card($intro . '<p class="domainmod-span-all">' . _('Calendar feeds are turned off on the demo.') . '</p>')
        . '<button type="button" class="btn btn-danger domainmod-css-button" disabled>' . htmlspecialchars(_('Turn On Calendar Feed'), ENT_QUOTES, 'UTF-8') . '</button></div>';

} elseif (!$allowed) {

    // Built like the Watch List's off state (see DomainMOD\WatchList::offState())
    if ($is_admin && $available) {
        echo $layout->emptyState('bi-calendar-check', _('Calendar feeds are turned off'),
            _('Turn them on in System Settings to let each user subscribe to renewal dates in their calendar app.'),
            '', '', '/admin/settings/#domainmod-section-calendar-feeds', _('System Settings'));
    } else {
        echo $layout->emptyState('bi-calendar-check', _('Calendar feeds are turned off'),
            _('An administrator can turn them on in System Settings.'));
    }

} elseif (!$feed) {

    echo '<div class="domainmod-form mb-5">' . $card($intro . $privacy
        . ($setup_note !== '' ? '<p class="domainmod-span-all">' . $setup_note . '</p>' : ''));
    if ($setup_problem === '') {
        echo $layout->postButton('index.php', _('Turn On Calendar Feed'), 'primary', '', array('action' => 'on'));
    }
    echo '</div>';

} else {

    if ($new_address !== '') {

        // The new address with Copy, and how to subscribe, until the user clicks Done
        $address_id = 'domainmod-calendar-feed-address';
        ob_start(); ?>
        <div class="domainmod-span-all">
            <p><?php echo _('Copy this address into your calendar app. It isn\'t shown again once you click Done, but you can reset it at any time to get a new one.'); ?></p>
            <div class="bg-body-tertiary border rounded p-2 mb-3 text-break" dir="ltr"><code id="<?php echo $address_id; ?>"><?php echo htmlspecialchars($new_address, ENT_QUOTES, 'UTF-8'); ?></code></div>
            <div class="d-flex flex-wrap gap-2 mb-4">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-domainmod-copy="<?php echo $address_id; ?>" data-domainmod-copied="<?php echo htmlspecialchars(_('Copied'), ENT_QUOTES, 'UTF-8'); ?>" data-domainmod-copy-failed="<?php echo htmlspecialchars(_('Selected. Copy it yourself.'), ENT_QUOTES, 'UTF-8'); ?>" hidden><i class="bi bi-clipboard me-1" aria-hidden="true"></i><span><?php echo htmlspecialchars(_('Copy'), ENT_QUOTES, 'UTF-8'); ?></span></button>
                <span class="visually-hidden" role="status"></span>
            </div>
            <ul>
                <li><?php echo _('Google Calendar: next to Other calendars, click the plus sign, choose From URL, and paste the address.'); ?></li>
                <li><?php echo _('Apple Calendar: choose File -> New Calendar Subscription and paste the address.'); ?></li>
                <li><?php echo _('Outlook: choose Add calendar -> Subscribe from web and paste the address.'); ?></li>
            </ul>
            <p><?php echo _('Calendar apps check for changes on their own schedule, from every few hours to once a day. Set your reminders for the subscribed calendar in your calendar app.'); ?></p>
        </div><?php
        echo '<div class="domainmod-form mb-5">' . $card(ob_get_clean(), _('Your Calendar Feed Address'), 'calendar-feed-address')
            . $layout->postButton('index.php', _('Done'), 'primary', '', array('action' => 'done',
                'mark' => DomainMOD\CalendarFeed::addressMark($feed['token_hash']))) . '</div>';

    }

    // The feed's choices, with Save. Values from a refused Save are shown again.
    $values = $posted ?: $feed;
    ob_start();
    echo $intro . $privacy;
    if ($segment_missing) {
        echo '<p class="domainmod-span-all"><strong>' . _('The segment this calendar showed no longer exists, so it shows nothing. Choose another segment or every item, then click Save.') . '</strong></p>';
    }
    echo '<div class="domainmod-span-all">';
    echo $form->showCheckbox('new_include_domains', '1', _('Domains'), '', (string) (int) $values['include_domains'], '', '');
    if ($hosting_shown) echo $form->showCheckbox('new_include_hosting', '1', _('Hosting Services'), '', (string) (int) $values['include_hosting'], '', '');
    echo $form->showCheckbox('new_include_ssl', '1', _('SSL Certificates'), '', (string) (int) $values['include_ssl'], '', '');
    echo '</div><div class="domainmod-span-all">';
    // TRANSLATORS: The two %s wrap the link to the Segments page and must stay.
    $segment_help = sprintf(_('This calendar follows the segment, so editing it in %sSegments%s changes what it shows.'),
        '<a href="' . htmlspecialchars(WEB_ROOT . '/segments/', ENT_QUOTES, 'UTF-8') . '">', '</a>');
    echo $form->showDropdownTop('new_segment_id', _('Segment'), $segment_help, '', '');
    // A segment that isn't in the menu (the saved one was deleted, a refused Save's choice was deleted meanwhile, or no
    // segment was chosen) leaves nothing chosen until the owner picks one, so a Save made for another change never
    // widens the feed to every item (an empty choice is refused, see postedChoices())
    $chosen_id = (int) $values['segment_id'];
    $chosen_segment = $chosen_id === 0 || in_array($chosen_id, array_map('intval', array_column($segments, 'id')), true)
        ? (string) $chosen_id : '';
    if ($chosen_segment === '') echo $form->showDropdownOption('', _('Choose a segment'), '');
    echo $form->showDropdownOption('0', _('Every item'), $chosen_segment);
    foreach ($segments as $segment) {
        echo $form->showDropdownOption((string) (int) $segment->id, $segment->name, $chosen_segment);
    }
    echo $form->showDropdownBottom('', 'new_segment_id');
    echo '</div><div class="domainmod-span-all">';
    echo $form->showCheckbox('new_include_costs', '1', _('Include renewal costs'), _('Costs are sent to your calendar service too.'), (string) (int) $values['include_costs'], '', '');
    echo '<p>' . _('Changing the segment, or adding a type or the costs, makes a new address, and the old one stops working. Clearing a type or the costs keeps the address.') . '</p>';
    echo '</div>';
    echo '<div class="domainmod-span-all">' . $layout->factList(array(
        array('label' => _('Turned On'), 'value' => $time->toUserTimezone($feed['insert_time'], 'Y-m-d H:i'), 'ltr' => true),
        array('label' => _('Last Used'), 'value' => $time->toUserTimezone($feed['last_used'], 'Y-m-d H:i', _('Never')), 'ltr' => true))) . '</div>';
    if ($setup_note !== '') echo '<p class="domainmod-span-all">' . $setup_note . '</p>';
    echo '<div class="domainmod-form mb-5">' . $form->showFormTop('') . $form->showInputHidden('action', 'save')
        . $card(ob_get_clean()) . $form->showSubmitButton(_('Save'), '', '') . $form->showFormBottom('') . '</div>';

    // Reset and Turn off, beside each other, wrapping on phones with space between the rows
    echo '<div class="d-flex flex-wrap gap-2 mb-5">';
    if ($setup_problem === '') echo $layout->postButton('index.php', _('Reset Address'), 'secondary', 'bi-arrow-repeat', array('action' => 'reset'));
    echo $layout->postButton('index.php', _('Turn Off Calendar Feed'), 'secondary', 'bi-x-circle', array('action' => 'off'));
    echo '</div>';
    if ($is_admin) {
        // TRANSLATORS: The two %s wrap the link to the Users page in Administration and must stay.
        echo '<p>' . sprintf(_('A user removed in your single sign-on provider keeps their calendar feed until an administrator makes them inactive or turns their feed off in %sAdministration -> Users%s.'),
            '<a href="' . htmlspecialchars(WEB_ROOT . '/admin/users/', ENT_QUOTES, 'UTF-8') . '">', '</a>') . '</p>';
    }

}
?>
<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
<script src="<?php echo $layout->assetUrl('js/copy-command.js'); ?>"></script><?php

?>
</body>
</html>
