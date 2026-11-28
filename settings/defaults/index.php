<?php
/**
 * /settings/defaults/index.php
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
$time = new DomainMOD\Time();
$form = new DomainMOD\Form();

$timestamp = $time->stamp();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/settings-defaults.inc.php';

$system->authCheck();
$pdo = $deeb->cnxx;

// A default chosen on the form, or 0 when it's missing or isn't a string (a crafted form could send an array)
$posted_default = function ($name) {
    $value = $_POST[$name] ?? 0;
    return is_string($value) ? $value : 0;
};
$new_default_category_domains = $posted_default('new_default_category_domains');
$new_default_category_ssl = $posted_default('new_default_category_ssl');
$new_default_dns = $posted_default('new_default_dns');
$new_default_host = $posted_default('new_default_host');
$new_default_ip_address_domains = $posted_default('new_default_ip_address_domains');
$new_default_ip_address_ssl = $posted_default('new_default_ip_address_ssl');
$new_default_owner_domains = $posted_default('new_default_owner_domains');
$new_default_owner_ssl = $posted_default('new_default_owner_ssl');
$new_default_registrar = $posted_default('new_default_registrar');
$new_default_registrar_account = $posted_default('new_default_registrar_account');
$new_default_ssl_provider_account = $posted_default('new_default_ssl_provider_account');
$new_default_ssl_type = $posted_default('new_default_ssl_type');
$new_default_ssl_provider = $posted_default('new_default_ssl_provider');
// The Hosting defaults (DomainMOD\Hosting), saved only when the form offered them (from the 4.27.0 database update
// on), so a form loaded before that update can't change them
$hosting_available = DomainMOD\Hosting::isAvailable($pdo);
$hosting_offered = $hosting_available && ($_POST['hosting_offered'] ?? '') === '1';
$hosting_defaults = array('default_hosting_provider_account', 'default_hosting_type', 'default_ip_address_hosting',
    'default_category_hosting', 'default_owner_hosting');

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $stmt = $pdo->prepare("
        SELECT *
        FROM user_settings
        WHERE user_id = :user_id");
    $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();
    $stmt->closeCursor();

    if ($result) {

        $saved_default_category_domains = $result->default_category_domains;
        $saved_default_category_ssl = $result->default_category_ssl;
        $saved_default_dns = $result->default_dns;
        $saved_default_host = $result->default_host;
        $saved_default_ip_address_domains = $result->default_ip_address_domains;
        $saved_default_ip_address_ssl = $result->default_ip_address_ssl;
        $saved_default_owner_domains = $result->default_owner_domains;
        $saved_default_owner_ssl = $result->default_owner_ssl;
        $saved_default_registrar = $result->default_registrar;
        $saved_default_registrar_account = $result->default_registrar_account;
        $saved_default_ssl_provider_account = $result->default_ssl_provider_account;
        $saved_default_ssl_type = $result->default_ssl_type;
        $saved_default_ssl_provider = $result->default_ssl_provider;

    }

    // The save and its Change History action (each of the user's settings rows on its own, only the columns written)
    // commit together, and the session and the message follow the commit
    $pdo->beginTransaction();
    try {

        $history_op = (new DomainMOD\ChangeHistory($pdo))->start(DomainMOD\ChangeHistory::SOURCE_ACCOUNT, $_SESSION['s_user_id']);
        $stmt = $pdo->prepare("
            SELECT id
            FROM user_settings
            WHERE user_id = :user_id
            ORDER BY id
            FOR UPDATE");
        $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
        $stmt->execute();
        $history_settings_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt->closeCursor();
        $history_columns = array('default_category_domains', 'default_category_ssl', 'default_dns', 'default_host',
            'default_ip_address_domains', 'default_ip_address_ssl', 'default_owner_domains', 'default_owner_ssl',
            'default_registrar', 'default_registrar_account', 'default_ssl_provider_account', 'default_ssl_type',
            'default_ssl_provider');
        if ($hosting_offered) $history_columns = array_merge($history_columns, $hosting_defaults);
        $history_before = $history_op->capture('user_set', $history_settings_ids, $history_columns);

        $stmt = $pdo->prepare("
            UPDATE user_settings
            SET default_category_domains = :new_default_category_domains,
                default_category_ssl = :new_default_category_ssl,
                default_dns = :new_default_dns,
                default_host = :new_default_host,
                default_ip_address_domains = :new_default_ip_address_domains,
                default_ip_address_ssl = :new_default_ip_address_ssl,
                default_owner_domains = :new_default_owner_domains,
                default_owner_ssl = :new_default_owner_ssl,
                default_registrar = :new_default_registrar,
                default_registrar_account = :new_default_registrar_account,
                default_ssl_provider_account = :new_default_ssl_provider_account,
                default_ssl_type = :new_default_ssl_type,
                default_ssl_provider = :new_default_ssl_provider,
                update_time = :timestamp
            WHERE user_id = :user_id");
        $stmt->bindValue('new_default_category_domains', $new_default_category_domains, PDO::PARAM_INT);
        $stmt->bindValue('new_default_category_ssl', $new_default_category_ssl, PDO::PARAM_INT);
        $stmt->bindValue('new_default_dns', $new_default_dns, PDO::PARAM_INT);
        $stmt->bindValue('new_default_host', $new_default_host, PDO::PARAM_INT);
        $stmt->bindValue('new_default_ip_address_domains', $new_default_ip_address_domains, PDO::PARAM_INT);
        $stmt->bindValue('new_default_ip_address_ssl', $new_default_ip_address_ssl, PDO::PARAM_INT);
        $stmt->bindValue('new_default_owner_domains', $new_default_owner_domains, PDO::PARAM_INT);
        $stmt->bindValue('new_default_owner_ssl', $new_default_owner_ssl, PDO::PARAM_INT);
        $stmt->bindValue('new_default_registrar', $new_default_registrar, PDO::PARAM_INT);
        $stmt->bindValue('new_default_registrar_account', $new_default_registrar_account, PDO::PARAM_INT);
        $stmt->bindValue('new_default_ssl_provider_account', $new_default_ssl_provider_account, PDO::PARAM_INT);
        $stmt->bindValue('new_default_ssl_type', $new_default_ssl_type, PDO::PARAM_INT);
        $stmt->bindValue('new_default_ssl_provider', $new_default_ssl_provider, PDO::PARAM_INT);
        $timestamp = $time->stamp();
        $stmt->bindValue('timestamp', $timestamp, PDO::PARAM_STR);
        $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
        $stmt->execute();

        if ($hosting_offered) {

            $stmt = $pdo->prepare("
                UPDATE user_settings
                SET default_hosting_provider_account = :default_hosting_provider_account,
                    default_hosting_type = :default_hosting_type,
                    default_ip_address_hosting = :default_ip_address_hosting,
                    default_category_hosting = :default_category_hosting,
                    default_owner_hosting = :default_owner_hosting
                WHERE user_id = :user_id");
            foreach ($hosting_defaults as $column) {
                $stmt->bindValue($column, (int) ($_POST['new_' . $column] ?? 0), PDO::PARAM_INT);
            }
            $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
            $stmt->execute();

        }

        $history_op->compare($history_before);
        $history_op->finish();
        $pdo->commit();

    } catch (Exception $e) {

        if ($pdo->inTransaction()) $pdo->rollback();
        (new DomainMOD\Log('/settings/defaults/index.php'))->critical('Unable to update your Defaults', array('Error' => $e));
        // No message for a conflict, whose own page explains it (see domainmod_restore_is_conflict())
        if (!domainmod_restore_is_conflict($e)) $_SESSION['s_message_danger'] .= _('Unable to update your Defaults') . '<BR>';
        throw $e;

    }

    $_SESSION['s_default_category_domains'] = $new_default_category_domains;
    $_SESSION['s_default_category_ssl'] = $new_default_category_ssl;
    $_SESSION['s_default_dns'] = $new_default_dns;
    $_SESSION['s_default_host'] = $new_default_host;
    $_SESSION['s_default_ip_address_domains'] = $new_default_ip_address_domains;
    $_SESSION['s_default_ip_address_ssl'] = $new_default_ip_address_ssl;
    $_SESSION['s_default_owner_domains'] = $new_default_owner_domains;
    $_SESSION['s_default_owner_ssl'] = $new_default_owner_ssl;
    $_SESSION['s_default_registrar'] = $new_default_registrar;
    $_SESSION['s_default_registrar_account'] = $new_default_registrar_account;
    $_SESSION['s_default_ssl_provider_account'] = $new_default_ssl_provider_account;
    $_SESSION['s_default_ssl_type'] = $new_default_ssl_type;
    $_SESSION['s_default_ssl_provider'] = $new_default_ssl_provider;

    if ($hosting_offered) {

        foreach ($hosting_defaults as $column) {
            $_SESSION['s_' . $column] = (int) ($_POST['new_' . $column] ?? 0);
        }

    }

    $_SESSION['s_message_success'] .= _('Your Defaults were updated.') . '<BR>';

    header("Location: index.php");
    exit;

} else {

    $stmt = $pdo->prepare("
        SELECT *
        FROM user_settings
        WHERE user_id = :user_id");
    $stmt->bindValue('user_id', $_SESSION['s_user_id'], PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetchAll();

    foreach ($result as $row) {

        $new_default_category_domains = $row->default_category_domains;
        $new_default_category_ssl = $row->default_category_ssl;
        $new_default_dns = $row->default_dns;
        $new_default_host = $row->default_host;
        $new_default_ip_address_domains = $row->default_ip_address_domains;
        $new_default_ip_address_ssl = $row->default_ip_address_ssl;
        $new_default_owner_domains = $row->default_owner_domains;
        $new_default_owner_ssl = $row->default_owner_ssl;
        $new_default_registrar = $row->default_registrar;
        $new_default_registrar_account = $row->default_registrar_account;
        $new_default_ssl_provider_account = $row->default_ssl_provider_account;
        $new_default_ssl_type = $row->default_ssl_type;
        $new_default_ssl_provider = $row->default_ssl_provider;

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

<h2 class="h3"><?php echo _('Domain Defaults'); ?></h2><?php

echo $form->showFormTop('');

echo $form->showDropdownTop('new_default_registrar', _('Default Domain Registrar'), '', '', '');
$result = $pdo->query("
    SELECT id, `name`
    FROM registrars
    ORDER BY name")->fetchAll();

foreach ($result as $row) {

    echo $form->showDropdownOption($row->id, $row->name, $_SESSION['s_default_registrar']);

}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_default_registrar_account', _('Default Domain Registrar Account'), '', '', '');
$result = $pdo->query("
    SELECT ra.id, ra.username, r.name AS r_name, o.name AS o_name
    FROM registrars AS r, registrar_accounts AS ra, owners AS o
    WHERE r.id = ra.registrar_id
      AND ra.owner_id = o.id
    ORDER BY r.name, o.name, ra.username")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->r_name . ' :: ' . $row->o_name . ' :: ' . $row->username, $_SESSION['s_default_registrar_account']);
}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_default_dns', _('Default DNS Profile'), '', '', '');
$result = $pdo->query("
    SELECT id, `name`
    FROM dns
    ORDER BY name")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->name, $_SESSION['s_default_dns']);
}
echo $form->showDropdownBottom('');

// Once hosting is available, domains no longer have a hosting provider, and the default is where new hosting accounts
// start
echo $form->showDropdownTop('new_default_host', _('Default Hosting Provider'), $hosting_available
    ? _('The provider new hosting accounts start with.') : '', '', '');
$result = $pdo->query("
    SELECT id, `name`
    FROM hosting
    ORDER BY name")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->name, $_SESSION['s_default_host']);
}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_default_ip_address_domains', _('Default IP Address'), '', '', '');
$result = $pdo->query("
    SELECT id, ip, `name`
    FROM ip_addresses
    ORDER BY name")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->name . ' (' . $row->ip . ')', $_SESSION['s_default_ip_address_domains']);
}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_default_category_domains', _('Default Category'), '', '', '');
$result = $pdo->query("
    SELECT id, `name`
    FROM categories
    ORDER BY name")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->name, $_SESSION['s_default_category_domains']);
}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_default_owner_domains', _('Default Account Owner'), '', '', '');
$result = $pdo->query("
    SELECT id, `name`
    FROM owners
    ORDER BY name")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->name, $_SESSION['s_default_owner_domains']);
}
echo $form->showDropdownBottom('<BR>');

if ($hosting_available) { ?>

<h2 class="h3"><?php echo _('Hosting Defaults'); ?></h2><?php

    echo $form->showInputHidden('hosting_offered', '1');

    echo $form->showDropdownTop('new_default_hosting_provider_account', _('Default Hosting Account'),
        _('The account new hosting services start with. Without one, they start with the first account at the default hosting provider.'), '', '');
    echo $form->showDropdownOption('0', _('None'), $_SESSION['s_default_hosting_provider_account'] ?? '');
    $result = $pdo->query("
        SELECT hpa.id, hpa.username, h.name AS h_name, o.name AS o_name
        FROM hosting AS h, hosting_provider_accounts AS hpa, owners AS o
        WHERE h.id = hpa.hosting_id
          AND hpa.owner_id = o.id
        ORDER BY h.name, o.name, hpa.username")->fetchAll();
    foreach ($result as $row) {
        echo $form->showDropdownOption($row->id, $row->h_name . ' :: ' . $row->o_name . ' :: ' . $row->username, $_SESSION['s_default_hosting_provider_account'] ?? '');
    }
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('new_default_hosting_type', _('Default Service Type'), '', '', '');
    echo $form->showDropdownOption('0', _('None'), $_SESSION['s_default_hosting_type'] ?? '');
    $result = $pdo->query("
        SELECT id, type
        FROM hosting_types
        ORDER BY type")->fetchAll();
    foreach ($result as $row) {
        echo $form->showDropdownOption($row->id, $row->type, $_SESSION['s_default_hosting_type'] ?? '');
    }
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('new_default_ip_address_hosting', _('Default IP Address'), '', '', '');
    echo $form->showDropdownOption('0', _('None'), $_SESSION['s_default_ip_address_hosting'] ?? '');
    $result = $pdo->query("
        SELECT id, ip, `name`
        FROM ip_addresses
        ORDER BY name")->fetchAll();
    foreach ($result as $row) {
        echo $form->showDropdownOption($row->id, $row->name . ' (' . $row->ip . ')', $_SESSION['s_default_ip_address_hosting'] ?? '');
    }
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('new_default_category_hosting', _('Default Category'), '', '', '');
    echo $form->showDropdownOption('0', _('None'), $_SESSION['s_default_category_hosting'] ?? '');
    $result = $pdo->query("
        SELECT id, `name`
        FROM categories
        ORDER BY name")->fetchAll();
    foreach ($result as $row) {
        echo $form->showDropdownOption($row->id, $row->name, $_SESSION['s_default_category_hosting'] ?? '');
    }
    echo $form->showDropdownBottom('');

    echo $form->showDropdownTop('new_default_owner_hosting', _('Default Account Owner'), '', '', '');
    echo $form->showDropdownOption('0', _('None'), $_SESSION['s_default_owner_hosting'] ?? '');
    $result = $pdo->query("
        SELECT id, `name`
        FROM owners
        ORDER BY name")->fetchAll();
    foreach ($result as $row) {
        echo $form->showDropdownOption($row->id, $row->name, $_SESSION['s_default_owner_hosting'] ?? '');
    }
    echo $form->showDropdownBottom('<BR>');

}
?>

<h2 class="h3"><?php echo _('SSL Defaults'); ?></h2><?php

echo $form->showDropdownTop('new_default_ssl_provider', _('Default SSL Provider'), '', '', '');
$result = $pdo->query("
    SELECT id, `name`
    FROM ssl_providers
    ORDER BY name")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->name, $_SESSION['s_default_ssl_provider']);
}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_default_ssl_provider_account', _('Default SSL Provider Account'), '', '', '');
$result = $pdo->query("
    SELECT sslpa.id, sslpa.username, sslp.name AS p_name, o.name AS o_name
    FROM ssl_providers AS sslp, ssl_accounts AS sslpa, owners AS o
    WHERE sslp.id = sslpa.ssl_provider_id
      AND sslpa.owner_id = o.id
    ORDER BY sslp.name, o.name, sslpa.username")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->p_name . ' :: ' . $row->o_name . ' :: ' . $row->username, $_SESSION['s_default_ssl_provider_account']);
}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_default_ssl_type', _('Default SSL Type'), '', '', '');
$result = $pdo->query("
    SELECT id, type
    FROM ssl_cert_types
    ORDER BY type")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->type, $_SESSION['s_default_ssl_type']);
}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_default_ip_address_ssl', _('Default IP Address'), '', '', '');
$result = $pdo->query("
    SELECT id, ip, `name`
    FROM ip_addresses
    ORDER BY name")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->name . ' (' . $row->ip . ')', $_SESSION['s_default_ip_address_ssl']);
}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_default_category_ssl', _('Default Category'), '', '', '');
$result = $pdo->query("
    SELECT id, `name`
    FROM categories
    ORDER BY name")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->name, $_SESSION['s_default_category_ssl']);
}
echo $form->showDropdownBottom('');

echo $form->showDropdownTop('new_default_owner_ssl', _('Default Account Owner'), '', '', '');
$result = $pdo->query("
    SELECT id, `name`
    FROM owners
    ORDER BY name")->fetchAll();
foreach ($result as $row) {
    echo $form->showDropdownOption($row->id, $row->name, $_SESSION['s_default_owner_ssl']);
}
echo $form->showDropdownBottom('');


echo $form->showSubmitButton(_('Update User Defaults'), '<BR>', '');

echo $form->showFormBottom('');
?>

<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
