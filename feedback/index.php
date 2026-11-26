<?php
/**
 * /feedback/index.php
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

$system = new DomainMOD\System();
$layout = new DomainMOD\Layout();

require_once DIR_INC . '/head.inc.php';
require_once DIR_INC . '/debug.inc.php';
require_once DIR_INC . '/settings/feedback-main.inc.php';

$system->authCheck();
?>
<?php require_once DIR_INC . '/doctype.inc.php'; ?>
<?php echo $layout->htmlTag(); ?>
<head>
    <title><?php echo $layout->pageTitle($page_title); ?></title>
    <?php require_once DIR_INC . '/layout/head-tags.inc.php'; ?>
</head>
<?php echo $layout->bodyTag(); ?>
<?php require_once DIR_INC . '/layout/header.inc.php'; ?>

<p class="domainmod-intro"><?php echo _("Have a question, a problem, or an idea (such as a new registrar integration)? Tell us in our Support Portal. Other users can vote on feature requests, which helps us decide what to work on next."); ?></p>
<?php // One red button for the main way to get in touch, and outline buttons for the others, wrapping on phones ?>
<div class="d-flex flex-wrap gap-2 mt-3"><?php
echo $layout->linkButton('https://support.domainmod.org/b/90pj1r0j/domainmod-support/idea/new', _('Submit Feedback'), 'primary', '', array('target' => '_blank', 'rel' => 'noopener'));
echo $layout->linkButton('https://github.com/domainmod/domainmod/issues/new/choose', _('Report a Bug on GitHub'), 'secondary', '', array('target' => '_blank', 'rel' => 'noopener'));
echo $layout->linkButton('https://support.domainmod.org/roadmap', _('View the Project Roadmap'), 'secondary', '', array('target' => '_blank', 'rel' => 'noopener')); ?>
</div>
<ul class="domainmod-intro mt-4">
    <li><strong><?php echo _('Developers'); ?>:</strong> <?php echo _('If you can point to a bug in the code, you can open an issue on GitHub instead.'); ?></li>
    <li><strong><?php echo _('Security'); ?>:</strong> <?php echo sprintf(_("Please don't report vulnerabilities publicly or in the Support Portal. Follow our %ssecurity policy%s."), '<a target="_blank" rel="noopener" href="https://github.com/domainmod/domainmod/security/policy">', '</a>'); ?></li>
    <li><strong><?php echo _('Privacy'); ?>:</strong> <?php echo _("Never post or email your passwords. If we need to look at your database, we'll arrange a safe, temporary way to do it privately."); ?></li>
</ul>

<?php require_once DIR_INC . '/layout/footer.inc.php'; ?>
</body>
</html>
