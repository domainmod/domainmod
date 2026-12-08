<?php
/**
 * /classes/DomainMOD/AtRiskSummary.php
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
//@formatter:off
namespace DomainMOD;

/*
 * The sentences that explain the At-Risk reports' numbers (Greg's choices, 2026-11-27), so every count says what it
 * covers: how the report's tiles overlap, how many of the domains with auto-renewal or the transfer lock off expire in
 * the next 30 days, and what the Dashboard's at-risk lines are made of. Each takes the counts the report or
 * ReportFigures::atRiskReasons() works out (keyed by the reports' reason keys) and returns plain text, made only of
 * numbers and translated words, for the caller to escape. Only reasons with an item are named.
 */
class AtRiskSummary
{
    // A list of phrases, as "a", "a and b", or "a, b, and c" (each language's translators choose its own joining words)
    public static function joinList(array $parts)
    {
        $parts = array_values($parts);
        $count = count($parts);
        if ($count === 0) return '';
        if ($count === 1) return $parts[0];
        // TRANSLATORS: Joins the last two items of a short list, such as "6 overdue and 1 with the transfer lock off".
        if ($count === 2) return sprintf(_('%1$s and %2$s'), $parts[0], $parts[1]);
        $head = $parts[0];
        for ($i = 1; $i < $count - 1; $i++) {
            /* TRANSLATORS: Joins two items in the middle of a list of three or more, such as "1 within 3 days, 10
               overdue". */
            $head = sprintf(_('%1$s, %2$s'), $head, $parts[$i]);
        }
        // TRANSLATORS: Joins the last item of a list of three or more, with the comma before "and" (the serial comma).
        return sprintf(_('%1$s, and %2$s'), $head, $parts[$count - 1]);
    }

    // "1 is due within 3 days", for the reports' lines, or null when nothing is due that soon
    protected static function soonPart(array $reasons)
    {
        $soon = (int) ($reasons['soon'] ?? 0);
        if ($soon <= 0) return null;
        // TRANSLATORS: %1$s is a number of items and %2$s a number of days
        return sprintf(ngettext('%1$s is due within %2$s days', '%1$s are due within %2$s days', $soon), number_format($soon),
            number_format(Reporting::DUE_SOON_DAYS));
    }

    /*
     * At-Risk Domains' line about the domains still to renew: how many are due within 3 days, and which have auto-renewal
     * or the transfer lock off ($reasons' soon, autorenew, and lock), as "Of the at-risk domains expiring in the next 30
     * days, 1 is due within 3 days, all have auto-renewal off, and 1 has the transfer lock off." "All" is used when every one
     * of them ($expiring, the at-risk domains that aren't overdue) has it. '' when none of those reasons has a domain.
     */
    public static function domainsExpiring(array $reasons, $expiring, $days)
    {
        $parts = array();
        $soon = self::soonPart($reasons);
        if ($soon !== null) $parts[] = $soon;
        $autorenew = (int) ($reasons['autorenew'] ?? 0);
        $lock = (int) ($reasons['lock'] ?? 0);
        if ($autorenew > 0) {
            /* TRANSLATORS: A clause in the list that goes into "Of the at-risk domains expiring in the next %1$s days,
               %2$s.", such as "all have auto-renewal off and 1 has the transfer lock off". */
            $parts[] = $autorenew === $expiring && $expiring > 1 ? _('all have auto-renewal off')
                // TRANSLATORS: %s is a number of items
                : sprintf(ngettext('%s has auto-renewal off', '%s have auto-renewal off', $autorenew), number_format($autorenew));
        }
        if ($lock > 0) {
            /* TRANSLATORS: A clause in the list that goes into "Of the at-risk domains expiring in the next %1$s days,
               %2$s.", such as "1 has auto-renewal off and all have the transfer lock off". */
            $parts[] = $lock === $expiring && $expiring > 1 ? _('all have the transfer lock off')
                // TRANSLATORS: %s is a number of items
                : sprintf(ngettext('%s has the transfer lock off', '%s have the transfer lock off', $lock), number_format($lock));
        }
        if (!$parts) return '';
        /* TRANSLATORS: %1$s is a number of days, and %2$s a list such as "all have auto-renewal off and 1 has the
           transfer lock off". */
        return sprintf(ngettext('Of the at-risk domains expiring in the next %1$s day, %2$s.',
            'Of the at-risk domains expiring in the next %1$s days, %2$s.', (int) $days), number_format($days), self::joinList($parts));
    }

    // At-Risk Domains' line about the domains marked to drop with auto-renewal on, '' when there are none
    public static function domainsDropping(array $reasons)
    {
        $dropping = (int) ($reasons['dropping'] ?? 0);
        if ($dropping === 0) return '';
        // TRANSLATORS: %s is a number of domains marked Drop on Renew or Drop
        return sprintf(ngettext('%s domain is marked to drop, but auto-renewal is on, so its registrar may renew it.',
            '%s domains are marked to drop, but auto-renewal is on, so their registrar may renew them.', $dropping), number_format($dropping));
    }

    // At-Risk Domains' line about the registry, '' when no domain is on hold or being deleted or restored
    public static function domainsRegistry(array $reasons)
    {
        $registry = (int) ($reasons['registry'] ?? 0);
        if ($registry === 0) return '';
        // TRANSLATORS: %s is a number of items
        return sprintf(ngettext('%s domain is on hold, or being deleted or restored, at the registry.',
            '%s domains are on hold, or being deleted or restored, at the registry.', $registry), number_format($registry));
    }

    /*
     * The sentence after a line such as "31 live domains have auto-renewal off.", saying how many of those $total
     * domains ($in_window) are the ones the report's tile counts, expiring in the next $days days: "6 of them expire in
     * the next 30 days.", "All of them expire...", "None of them expire...", or "It expires..." or "It doesn't expire..."
     * for a single domain, so the tile's count always has its sentence.
     */
    public static function inWindow($total, $in_window, $days)
    {
        $total = (int) $total;
        $in_window = (int) $in_window;
        if ($total <= 0) return '';
        if ($in_window <= 0) {
            // TRANSLATORS: %s is a number of days
            if ($total === 1) return sprintf(ngettext('It doesn\'t expire in the next %s day.', 'It doesn\'t expire in the next %s days.',
                (int) $days), number_format($days));
            // TRANSLATORS: %s is a number of days
            return sprintf(ngettext('None of them expire in the next %s day.', 'None of them expire in the next %s days.', (int) $days),
                number_format($days));
        }
        // TRANSLATORS: %s is a number of days
        if ($total === 1) return sprintf(ngettext('It expires in the next %s day.', 'It expires in the next %s days.', (int) $days),
            number_format($days));
        // TRANSLATORS: %s is a number of days
        if ($in_window >= $total) return sprintf(ngettext('All of them expire in the next %s day.', 'All of them expire in the next %s days.',
            (int) $days), number_format($days));
        // TRANSLATORS: %1$s is a number of items and %2$s a number of days
        return sprintf(ngettext('%1$s of them expires in the next %2$s days.', '%1$s of them expire in the next %2$s days.', $in_window),
            number_format($in_window), number_format($days));
    }

    /*
     * At-Risk SSL Certificates' line after its count, for more than one certificate: how many expire in the next $days
     * days (named only when some are overdue, since the count line already says when none are) and how many are on a
     * domain with a problem, as "Of these, 3 expire in the next 30 days and 2 are on a domain with a problem."
     */
    public static function certs(array $reasons, $total, $days)
    {
        if ((int) $total < 2) return '';
        $parts = array();
        $soon = self::soonPart($reasons);
        if ($soon !== null) $parts[] = $soon;
        $expiring = (int) ($reasons['expiring'] ?? 0);
        $domain = (int) ($reasons['domain'] ?? 0);
        if ($expiring > 0 && (int) ($reasons['overdue'] ?? 0) > 0) {
            // TRANSLATORS: %1$s is a number of items and %2$s a number of days
            $parts[] = sprintf(ngettext('%1$s expires in the next %2$s days', '%1$s expire in the next %2$s days', $expiring),
                number_format($expiring), number_format($days));
        }
        if ($domain > 0) {
            // TRANSLATORS: %s is a number of items
            $parts[] = sprintf(ngettext('%s is on a domain with a problem', '%s are on a domain with a problem', $domain), number_format($domain));
        }
        // An Order Expiry Date in the window or past (see SslOrderDate)
        $order = (int) ($reasons['order'] ?? 0);
        if ($order > 0) {
            // TRANSLATORS: %s is a number of SSL certificates
            $parts[] = sprintf(ngettext('%s has an order that ends soon or has ended', '%s have an order that ends soon or has ended', $order), number_format($order));
        }
        if (!$parts) return '';
        // TRANSLATORS: %s is a list such as "3 expire in the next 30 days and 2 are on a domain with a problem".
        return sprintf(_('Of these, %s.'), self::joinList($parts));
    }

    /*
     * At-Risk Hosting Services' line after its count, for more than one service: how many renew in the next $days days
     * without auto-renew, how many are waiting for their renewal to be confirmed, and how many have no fee or rate (the
     * only reason an auto-renewing service in the window is listed), as "Of these, 2 renew in the next 30 days without
     * auto-renew and 1 is waiting for its renewal to be confirmed."
     */
    public static function hosting(array $reasons, $total, $days)
    {
        if ((int) $total < 2) return '';
        $parts = array();
        $soon = self::soonPart($reasons);
        if ($soon !== null) $parts[] = $soon;
        $expiring = (int) ($reasons['expiring'] ?? 0);
        $confirm = (int) ($reasons['confirm'] ?? 0);
        if ($expiring > 0) {
            // TRANSLATORS: %1$s is a number of items and %2$s a number of days
            $parts[] = sprintf(ngettext('%1$s renews in the next %2$s days without auto-renew', '%1$s renew in the next %2$s days without auto-renew', $expiring),
                number_format($expiring), number_format($days));
        }
        if ($confirm > 0) {
            // TRANSLATORS: %s is a number of items
            $parts[] = sprintf(ngettext('%s is waiting for its renewal to be confirmed', '%s are waiting for their renewals to be confirmed', $confirm), number_format($confirm));
        }
        // A service in the window that auto-renews is listed only for its missing fee or rate, so that's named too
        $nofee = (int) ($reasons['nofee'] ?? 0);
        // TRANSLATORS: %s is a number of hosting services
        if ($nofee > 0) $parts[] = sprintf(ngettext('%s has no fee or rate', '%s have no fee or rate', $nofee), number_format($nofee));
        if (!$parts) return '';
        /* TRANSLATORS: %s is a list such as "2 renew in the next 30 days without auto-renew and 1 is waiting for its
           renewal to be confirmed". */
        return sprintf(_('Of these, %s.'), self::joinList($parts));
    }

    /*
     * The Dashboard's hint under "16 domains are at risk": what they're made of, as "10 overdue, 1 within 3 days, 6 with
     * auto-renewal off, 1 with the transfer lock off, and 1 marked to drop with auto-renewal on." The reasons overlap (a domain can have more than one), as
     * on the report, and they're in order of urgency: what's overdue, then what's due within 3 days.
     */
    public static function dashboardDomains(array $reasons)
    {
        $parts = array();
        // Each phrase is its own ngettext() call, so the strings can be extracted for translation
        $count = (int) ($reasons['overdue'] ?? 0);
        // TRANSLATORS: %s is a number of domains or SSL certificates, on the Dashboard's at-risk lines
        if ($count > 0) $parts[] = sprintf(ngettext('%s overdue', '%s overdue', $count), number_format($count));
        $soon = (int) ($reasons['soon'] ?? 0);
        if ($soon > 0) $parts[] = self::dashboardSoon($soon);
        $count = (int) ($reasons['autorenew'] ?? 0);
        // TRANSLATORS: %s is a number of domains
        if ($count > 0) $parts[] = sprintf(ngettext('%s with auto-renewal off', '%s with auto-renewal off', $count), number_format($count));
        $count = (int) ($reasons['lock'] ?? 0);
        // TRANSLATORS: %s is a number of domains
        if ($count > 0) $parts[] = sprintf(ngettext('%s with the transfer lock off', '%s with the transfer lock off', $count), number_format($count));
        $count = (int) ($reasons['registry'] ?? 0);
        // TRANSLATORS: %s is a number of domains
        if ($count > 0) $parts[] = sprintf(ngettext('%s on hold, or being deleted or restored, at the registry', '%s on hold, or being deleted or restored, at the registry', $count), number_format($count));
        $count = (int) ($reasons['dropping'] ?? 0);
        // TRANSLATORS: %s is a number of domains marked Drop on Renew or Drop whose auto-renewal is still on
        if ($count > 0) $parts[] = sprintf(ngettext('%s marked to drop with auto-renewal on', '%s marked to drop with auto-renewal on', $count), number_format($count));
        return self::sentence($parts);
    }

    // The Dashboard's hint under "4 SSL certificates are at risk", as "1 overdue, 1 within 3 days, 3 expiring in the
    // next 30 days, and 2 on a domain with a problem."
    public static function dashboardCerts(array $reasons, $days)
    {
        $parts = array();
        $overdue = (int) ($reasons['overdue'] ?? 0);
        $expiring = (int) ($reasons['expiring'] ?? 0);
        $domain = (int) ($reasons['domain'] ?? 0);
        $soon = (int) ($reasons['soon'] ?? 0);
        if ($overdue > 0) $parts[] = sprintf(ngettext('%s overdue', '%s overdue', $overdue), number_format($overdue));
        if ($soon > 0) $parts[] = self::dashboardSoon($soon);
        if ($expiring > 0) {
            // TRANSLATORS: %1$s is a number of items and %2$s a number of days
            $parts[] = sprintf(ngettext('%1$s expiring in the next %2$s days', '%1$s expiring in the next %2$s days', $expiring),
                number_format($expiring), number_format($days));
        }
        // TRANSLATORS: %s is a number of items
        if ($domain > 0) $parts[] = sprintf(ngettext('%s on a domain with a problem', '%s on a domain with a problem', $domain), number_format($domain));
        // An Order Expiry Date in the window or past (see SslOrderDate)
        $order = (int) ($reasons['order'] ?? 0);
        // TRANSLATORS: %s is a number of SSL certificates, on the Dashboard's at-risk line
        if ($order > 0) $parts[] = sprintf(ngettext('%s with an order ending or ended', '%s with an order ending or ended', $order), number_format($order));
        return self::sentence($parts);
    }

    // "1 within 3 days", in the Dashboard's at-risk hints when anything is due that soon, after what's overdue
    protected static function dashboardSoon($soon)
    {
        // TRANSLATORS: %1$s is a number of items and %2$s a number of days
        return sprintf(ngettext('%1$s within %2$s days', '%1$s within %2$s days', $soon), number_format($soon),
            number_format(Reporting::DUE_SOON_DAYS));
    }

    /*
     * The Reporting page's At-Risk Renewals figure when something is due within 3 days, as "3 at risk, 1 within 3
     * days", or null when nothing is, so the card shows just the count
     */
    public static function cardSoon($at_risk, array $reasons)
    {
        $soon = (int) ($reasons['soon'] ?? 0);
        if ($soon <= 0 || (int) $at_risk <= 0) return null;
        // TRANSLATORS: %1$s is how many items are at risk, %2$s how many of them are due within %3$s days (3)
        return sprintf(ngettext('%1$s at risk, %2$s within %3$s days', '%1$s at risk, %2$s within %3$s days', $soon),
            number_format($at_risk), number_format($soon), number_format(Reporting::DUE_SOON_DAYS));
    }

    // A list of phrases as a sentence, '' for none
    protected static function sentence(array $parts)
    {
        if (!$parts) return '';
        // TRANSLATORS: %s is a list such as "10 overdue, 6 with auto-renewal off, and 1 with the transfer lock off".
        return sprintf(_('%s.'), self::joinList($parts));
    }

} //@formatter:on
