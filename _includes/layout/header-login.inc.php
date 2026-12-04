<?php
/**
 * /_includes/layout/header-login.inc.php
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
<?php echo $layout->skipLinks(false); ?>
<div class="login-box">
  <main id="main" data-domainmod-focus-home>
  <div class="login-logo">
      <?php // The application's root, not ./, since sso/start.php and sso/link.php use this header from a subfolder ?>
      <a href="<?php echo $web_root; ?>/"><span class="domainmod-login-logo"><img src="<?php echo $web_root; ?>/images/logo-lg.png" alt="<?php echo htmlspecialchars(_('DomainMOD Logo'), ENT_QUOTES, 'UTF-8'); ?>" class="domainmod-login-logo-image"><img src="<?php echo $web_root; ?>/images/logo-lg.png" alt="" class="domainmod-login-logo-icon"></span></a>
  </div>
  <!-- /.login-logo -->
  <?php // The page's heading for screen readers (the sign-in page has no title of its own, so it's "Sign In") ?>
  <h1 class="visually-hidden"><?php echo ($page_title ?? '') != '' ? $page_title : _('Sign In'); ?></h1>
    <?php

    $_SESSION['s_message_danger'] = $_SESSION['s_message_danger'] ?? '';
    if ($_SESSION['s_message_danger'] != "") {
        echo $system->showMessageDanger($_SESSION['s_message_danger']);
        $_SESSION['s_message_danger'] = '';
    }

    $_SESSION['s_message_success'] = $_SESSION['s_message_success'] ?? '';
    if ($_SESSION['s_message_success'] != "") {
        echo $system->showMessageSuccessInline($_SESSION['s_message_success']);
        $_SESSION['s_message_success'] = '';
    }

    $_SESSION['s_message_info'] = $_SESSION['s_message_info'] ?? '';
    if ($_SESSION['s_message_info'] != "") {
        echo $system->showMessageInfo($_SESSION['s_message_info']);
        $_SESSION['s_message_info'] = '';
    }

    require_once DIR_INC . '/layout/table-maintenance.inc.php';

    $full_filename = DIR_INC . '/layout/header.DEMO.inc.php';

    if (file_exists($full_filename)) {

        require_once DIR_INC . '/layout/header.DEMO.inc.php';

    }
