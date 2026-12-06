<?php
/**
 * /classes/DomainMOD/BulkDeleteConfirm.php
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
 * The confirm step before the Bulk Updater deletes anything (Delete Domains on bulk/main/, and the button on Delete SSL
 * Certificates' preview on bulk/ssl/main/). Delete Domains' first post deletes nothing: it shows what the list matched,
 * with a fingerprint of it (the matched domains' ids and how many subdomains and linked SSL certificates go with them).
 * The confirm post carries the fingerprint back, and the delete compares it with what it has locked, inside its
 * transaction, so a list that now matches anything else deletes nothing and is shown again to check.
 */
class BulkDeleteConfirm
{
    // The hidden field that carries the confirm page's fingerprint, and the Cancel button's name
    const FIELD = 'delete_fingerprint';
    const CANCEL = 'delete_cancel';

    // The fingerprint of what a delete acts on: the domains' ids (in any order, each counted once, as domainCounts()
    // reads them), and how many
    // subdomains and SSL certificates go with them, and whether their entries in the offers log go too (from 5.01.0)
    public static function fingerprint(array $domain_ids, $subdomains = 0, $ssl_certs = 0, $offers_log = false)
    {
        $ids = DomainHostingLinks::sortedIds($domain_ids);
        return hash('sha256', 'DD|' . implode(',', $ids) . '|' . (int) $subdomains . '|' . (int) $ssl_certs
            . ($offers_log ? '|offers' : ''));
    }

    // A posted fingerprint, or '' when none was posted or it isn't one (so the confirm page is shown)
    public static function posted($value)
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}\z/', $value) ? $value : '';
    }

    // Whether a posted fingerprint is the one worked out now
    public static function matches($posted, $fingerprint)
    {
        return is_string($posted) && $posted !== '' && hash_equals((string) $fingerprint, $posted);
    }

    /*
     * How many subdomains the domains have (none before the 5.0.0 update), and how many SSL certificates are linked to
     * them, as the delete counts them: array('subdomains' => ..., 'ssl_certs' => ...). Read before any transaction, as
     * the page reads the domains' ids.
     */
    public static function domainCounts(\PDO $pdo, array $domain_ids)
    {
        $ids = DomainHostingLinks::sortedIds($domain_ids);
        $subdomains = 0;
        if ($ids && Subdomains::isAvailable($pdo)) $subdomains = array_sum((new Subdomains($pdo))->countsForDomains($ids));
        $ssl_certs = 0;
        foreach (array_chunk($ids, 1000) as $chunk) {
            $stmt = $pdo->query("
                SELECT COUNT(*)
                FROM ssl_certs
                WHERE domain_id IN (" . implode(',', $chunk) . ")");
            $ssl_certs += (int) $stmt->fetchColumn();
            $stmt->closeCursor();
        }
        return array('subdomains' => (int) $subdomains, 'ssl_certs' => $ssl_certs);
    }

    /*
     * What the confirm page says goes with the domains, one sentence each (a count of none isn't mentioned), with the
     * warning that it can't be undone last. $offers_log says whether their entries in the offers log go with them (from
     * 5.01.0, see DomainInvesting::deleteForDomains()), mentioned without a count, as their custom field data is, so an
     * entry logged after the page was shown is still covered by what it says.
     */
    public static function domainSentences($count, $subdomains, $ssl_certs, $offers_log = false)
    {
        // TRANSLATORS: %s is the number of domains the Bulk Updater is about to delete.
        $sentences = array(sprintf(ngettext('%s domain and its custom field data will be deleted.',
            '%s domains and their custom field data will be deleted.', $count), number_format($count)));
        if ($subdomains > 0) {
            // TRANSLATORS: %s is the number of subdomains deleted with the domains.
            $sentences[] = sprintf(ngettext('%s subdomain and its links to hosting services will be deleted too.',
                '%s subdomains and their links to hosting services will be deleted too.', $subdomains), number_format($subdomains));
        }
        if ($offers_log) {
            // In the plural whatever the count, as the page's heading "The domains to delete" is: the sentence has no
            // number in it, so a form chosen by the count would read as one domain for counts such as 21 in languages
            // whose plural rules group those with 1
            $sentences[] = _("The domains' entries in the offers log will be deleted too.");
        }
        if ($ssl_certs > 0) {
            // TRANSLATORS: %s is the number of SSL certificates linked to the domains about to be deleted.
            $sentences[] = sprintf(ngettext('%s linked SSL certificate will be kept without a domain.',
                '%s linked SSL certificates will be kept without a domain.', $ssl_certs), number_format($ssl_certs));
        }
        $sentences[] = _("This can't be undone.");
        return $sentences;
    }

    // The confirm buttons' text
    public static function domainButton($count)
    {
        // TRANSLATORS: the button that deletes the domains, where %s is how many.
        return sprintf(ngettext('Delete %s Domain', 'Delete %s Domains', $count), number_format($count));
    }

    public static function sslButton($count)
    {
        // TRANSLATORS: the button that deletes the SSL certificates, where %s is how many.
        return sprintf(ngettext('Delete %s SSL Certificate', 'Delete %s SSL Certificates', $count), number_format($count));
    }

    // When the domains, their subdomains, or their SSL certificates changed between the confirm page and the delete
    public static function changedMessage()
    {
        return _('The domains, their subdomains, or their linked SSL certificates changed since the confirmation was shown, so nothing was deleted. Please check this fresh confirmation.');
    }

} //@formatter:on
