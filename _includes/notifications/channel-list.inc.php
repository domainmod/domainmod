<?php
/**
 * /_includes/notifications/channel-list.inc.php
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
/*
 * The notification channels' list, shared by Settings -> Notifications and Administration -> Notifications (each sets
 * $notify_page and $channels, see DomainMOD\NotifyPage). Each row has the channel's name (to edit it), its service,
 * where it points (masked), what it sends, and its state with any warning, then Send Test (htmx, or a plain POST
 * without JavaScript) and, for a paused channel, Resume (a POST to the edit page).
 */
if (!$channels) {

    echo $layout->emptyState('bi-bell', _('No notification channels yet'),
        _('Add a channel to get reminders and change alerts in a chat service, through a webhook, or by email.'),
        DEMO_INSTALLATION == false ? '/' . trim(DomainMOD\NotifyPage::folder($notify_page), '/') . '/add.php' : '', _('Add Channel'),
        '', '', 2, $notify_page === 'admin');

} else { ?>

    <div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="<?php echo htmlspecialchars(_('Notification Channels'), ENT_QUOTES, 'UTF-8'); ?>">
    <table id="<?php echo $slug; ?>" class="<?php echo $datatable_class; ?>">
        <thead>
        <tr>
            <th><?php echo _('Name'); ?></th>
            <th><?php echo _('Service'); ?></th>
            <th><?php echo _('Sends To'); ?></th>
            <th><?php echo _('Sends'); ?></th>
            <th><?php echo _('State'); ?></th>
            <th><?php echo _('Actions'); ?></th>
        </tr>
        </thead>
        <tbody><?php

        foreach ($channels as $channel) {
            $channel_id = (int) $channel['id'];
            $warning = DomainMOD\NotifyPage::channelWarning($pdo, $channel);
            $result_id = 'domainmod-notify-result-' . $channel_id;
            $spinner_id = 'domainmod-notify-spinner-' . $channel_id; ?>

            <tr>
            <td><a href="edit.php?ncid=<?php echo $channel_id; ?>"><?php echo $channel['name']; ?></a></td>
            <td><i class="bi <?php echo DomainMOD\NotifyServices::icon($channel['type']); ?> me-1" aria-hidden="true"></i><?php echo htmlspecialchars(DomainMOD\NotifyServices::label($channel['type']), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php // An email channel's target is shown in the reader's language, not the one it was saved in
                echo (string) $channel['type'] === 'email' ? htmlspecialchars(DomainMOD\NotifyServices::displayTarget('email', array(), array()), ENT_QUOTES, 'UTF-8') : $layout->ltr((string) $channel['display_target']); ?></td>
            <td><?php echo htmlspecialchars(DomainMOD\NotifyPage::sendsText($channel), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><div class="domainmod-notify-state"><?php echo htmlspecialchars(DomainMOD\Notify::stateLabel($channel), ENT_QUOTES, 'UTF-8');
                if ($warning !== '') { ?><br><span class="small text-danger-emphasis"><?php echo $warning; ?></span><?php } ?></div></td>
            <td><?php
                if (DEMO_INSTALLATION == false) {
                    echo $layout->htmxTaskButton('send-test.php', _('Send Test'), '#' . $result_id, 'innerHTML', $spinner_id, '', array('ncid' => $channel_id));
                    echo $layout->htmxSpinner($spinner_id);
                    if ((int) $channel['active'] !== 1 && (string) $channel['paused_reason'] !== 'resuming') {
                        echo ' ' . $layout->postButton('edit.php?ncid=' . $channel_id, _('Resume'), 'secondary', 'bi-play-circle', array('resume' => '1'),
                            array('class' => 'btn btn-link p-0 align-baseline ms-3'));
                    }
                } ?>
                <div id="<?php echo $result_id; ?>" class="domainmod-notify-result" aria-live="polite"></div></td>
            </tr><?php

        } ?>

        </tbody>
    </table>
    </div><?php

}
