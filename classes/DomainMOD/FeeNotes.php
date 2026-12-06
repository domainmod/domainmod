<?php
/**
 * /classes/DomainMOD/FeeNotes.php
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
 * The lines that say how many items a total leaves out because they can't be costed (Greg's choices, 2026-11-27): under
 * the Domains, SSL Certificates, and Hosting Services lists' totals, and under the cost reports. An item with no fee
 * ("1 domain has no fee and isn't in the total.") links to its fees report's Missing Fees section, and one whose fee's
 * currency has no conversion rate points to Update Conversion Rates on the Maintenance page, or for read-only users,
 * who can't run it, says when DomainMOD tries again. A fee whose currency no longer exists counts as having no rate,
 * but no rate update can fix it, so a line about those says to edit the fee. Each method returns HTML, escaped here.
 */
class FeeNotes
{
    // Each type's fees report, whose Missing Fees section lists what needs a fee
    const MISSING_URLS = array(
        'domains' => '/reporting/domains/registrar-fees.php?all=0#missing',
        'ssl' => '/reporting/ssl/provider-fees.php?all=0#missing',
        'hosting' => '/reporting/hosting/provider-fees.php?all=0#missing');

    protected $web_root;
    protected $read_only;

    // $read_only is whether the user is read-only (the session's s_read_only), and $web_root the installation's base
    // path, WEB_ROOT when it's left out
    public function __construct($read_only, $web_root = null)
    {
        $this->read_only = (bool) $read_only;
        $this->web_root = $web_root ?? (defined('WEB_ROOT') ? WEB_ROOT : '');
    }

    /*
     * The sentence for a type's items with no fee under a list's total, such as "3 domains have no fee and aren't in the
     * total.", plain text. With $filtered (a filter or keyword is on), it says the count covers only the results shown,
     * such as "3 domains in these results have no fee and aren't in the total.", since the Missing Fees section it links
     * to lists the missing fees of every item, not only those results.
     */
    public static function listNoFeeText($type, $count, $filtered = false)
    {
        $number = number_format((int) $count);
        if ($filtered) {
            if ($type === 'ssl') {
                return sprintf(ngettext("%s SSL certificate in these results has no fee and isn't in the total.",
                    "%s SSL certificates in these results have no fee and aren't in the total.", (int) $count), $number);
            }
            if ($type === 'hosting') {
                return sprintf(ngettext("%s hosting service in these results has no fee and isn't in the total.",
                    "%s hosting services in these results have no fee and aren't in the total.", (int) $count), $number);
            }
            return sprintf(ngettext("%s domain in these results has no fee and isn't in the total.",
                "%s domains in these results have no fee and aren't in the total.", (int) $count), $number);
        }
        if ($type === 'ssl') {
            return sprintf(ngettext("%s SSL certificate has no fee and isn't in the total.",
                "%s SSL certificates have no fee and aren't in the total.", (int) $count), $number);
        }
        if ($type === 'hosting') {
            return sprintf(ngettext("%s hosting service has no fee and isn't in the total.",
                "%s hosting services have no fee and aren't in the total.", (int) $count), $number);
        }
        return sprintf(ngettext("%s domain has no fee and isn't in the total.", "%s domains have no fee and aren't in the total.",
            (int) $count), $number);
    }

    // The sentence for a type's items with a fee but no conversion rate under a list's total, plain text, saying the
    // count covers only the results shown with $filtered (see listNoFeeText())
    public static function listNoRateText($type, $count, $filtered = false)
    {
        $number = number_format((int) $count);
        if ($filtered) {
            if ($type === 'ssl') {
                return sprintf(ngettext("The cost of %s SSL certificate in these results is left out of the total because there's no conversion rate for its fee currency.",
                    "The costs of %s SSL certificates in these results are left out of the total because there are no conversion rates for their fee currencies.",
                    (int) $count), $number);
            }
            if ($type === 'hosting') {
                return sprintf(ngettext("The cost of %s hosting service in these results is left out of the total because there's no conversion rate for its fee currency.",
                    "The costs of %s hosting services in these results are left out of the total because there are no conversion rates for their fee currencies.",
                    (int) $count), $number);
            }
            return sprintf(ngettext("The cost of %s domain in these results is left out of the total because there's no conversion rate for its fee currency.",
                "The costs of %s domains in these results are left out of the total because there are no conversion rates for their fee currencies.",
                (int) $count), $number);
        }
        if ($type === 'ssl') {
            return sprintf(ngettext("%s SSL certificate's cost is left out of the total because there's no conversion rate for its fee currency.",
                "%s SSL certificates' costs are left out of the total because there are no conversion rates for their fee currencies.",
                (int) $count), $number);
        }
        if ($type === 'hosting') {
            return sprintf(ngettext("%s hosting service's cost is left out of the total because there's no conversion rate for its fee currency.",
                "%s hosting services' costs are left out of the total because there are no conversion rates for their fee currencies.",
                (int) $count), $number);
        }
        return sprintf(ngettext("%s domain's cost is left out of the total because there's no conversion rate for its fee currency.",
            "%s domains' costs are left out of the total because there are no conversion rates for their fee currencies.",
            (int) $count), $number);
    }

    // The sentence for a type's items with no fee under a cost report, plain text
    public static function reportNoFeeText($type, $count)
    {
        $number = number_format((int) $count);
        if ($type === 'ssl') {
            return sprintf(ngettext('%s SSL certificate has no fee, so its cost is left out of this report.',
                '%s SSL certificates have no fee, so their costs are left out of this report.', (int) $count), $number);
        }
        if ($type === 'hosting') {
            return sprintf(ngettext('%s hosting service has no fee, so its cost is left out of this report.',
                '%s hosting services have no fee, so their costs are left out of this report.', (int) $count), $number);
        }
        return sprintf(ngettext('%s domain has no fee, so its cost is left out of this report.',
            '%s domains have no fee, so their costs are left out of this report.', (int) $count), $number);
    }

    // The sentence for a type's items with a fee but no conversion rate under a cost report, plain text
    public static function reportNoRateText($type, $count)
    {
        $number = number_format((int) $count);
        if ($type === 'ssl') {
            return sprintf(ngettext("%s SSL certificate's cost is left out of this report because there's no conversion rate for its fee currency.",
                "%s SSL certificates' costs are left out of this report because there are no conversion rates for their fee currencies.",
                (int) $count), $number);
        }
        if ($type === 'hosting') {
            return sprintf(ngettext("%s hosting service's cost is left out of this report because there's no conversion rate for its fee currency.",
                "%s hosting services' costs are left out of this report because there are no conversion rates for their fee currencies.",
                (int) $count), $number);
        }
        return sprintf(ngettext("%s domain's cost is left out of this report because there's no conversion rate for its fee currency.",
            "%s domains' costs are left out of this report because there are no conversion rates for their fee currencies.",
            (int) $count), $number);
    }

    // The Missing Fees section's line under "Set All Missing Fees to 0", saying what it does for a section, plain text
    public static function zeroOutText($section)
    {
        if ($section === 'ssl') {
            return _("Gives each SSL certificate without a fee its provider's existing fee for the type when there is one, and adds a fee of 0 where there isn't. SSL certificates that already have a fee aren't changed.");
        }
        if ($section === 'hosting') {
            return _("Gives each hosting service without a fee its provider's existing fee for the type and billing term when there is one, and adds a fee of 0 where there isn't. Hosting services that already have a fee aren't changed, and those whose billing term needs fixing first are left as they are.");
        }
        return _("Gives each domain without a fee its registrar's existing fee for the TLD when there is one, and adds a fee of 0 where there isn't. Domains that already have a fee aren't changed.");
    }

    /*
     * The Missing Fees section's "Set All Missing Fees to 0" button for a section, under the table, with its line saying
     * what it does (zeroOutText()): a POST form to $action (such as /assets/zero-out-domain-fees.php), with the CSRF
     * token in its body, and the report's view ($all, 1 for All Fees), so the handler returns to the same view. The
     * aggregate fees reports show it only to administrators who can change data (Greg's choice, 2026-11-27), and the
     * handler checks that again from the database.
     */
    public function zeroOutForm($section, $action, $all = 0)
    {
        return '<p class="text-body-secondary small mb-2">' . $this->escape(self::zeroOutText($section)) . '</p>'
            . '<form method="post" action="' . $this->escape($this->web_root . $action) . '" class="mb-4">'
            . (new Csrf())->field()
            . '<input type="hidden" name="all" value="' . ((string) $all === '1' ? '1' : '0') . '">'
            . '<button type="submit" class="btn btn-outline-secondary">' . $this->escape(_('Set All Missing Fees to 0')) . '</button>'
            . '</form>';
    }

    // Whether the signed-in user sees "Set All Missing Fees to 0": an administrator who can change data
    public static function canZeroOut(array $session)
    {
        return ($session['s_is_admin'] ?? 0) == 1 && ($session['s_read_only'] ?? '1') != '1';
    }

    /*
     * The message after "Set All Missing Fees to 0", from FeeAssign::repairMissing()'s result: how many items were given
     * a fee, and how many fees of 0 were added, plain text
     */
    public static function repairMessage($section, array $repair)
    {
        $repaired = (int) ($repair['repaired'] ?? 0);
        $added = (int) ($repair['added'] ?? 0);
        if ($repaired === 0) {
            if ($section === 'ssl') return _('No SSL certificates were missing a fee.');
            if ($section === 'hosting') return _('No hosting services that can have a fee were missing one.');
            return _('No domains were missing a fee.');
        }
        $number = number_format($repaired);
        if ($section === 'ssl') {
            $text = sprintf(ngettext('%s SSL certificate was given a fee.', '%s SSL certificates were given a fee.', $repaired), $number);
        } elseif ($section === 'hosting') {
            $text = sprintf(ngettext('%s hosting service was given a fee.', '%s hosting services were given a fee.', $repaired), $number);
        } else {
            $text = sprintf(ngettext('%s domain was given a fee.', '%s domains were given a fee.', $repaired), $number);
        }
        if ($added > 0) {
            $text .= ' ' . sprintf(ngettext('%s fee of 0 was added.', '%s fees of 0 were added.', $added), number_format($added));
        }
        return $text;
    }

    /*
     * Why a domain fee ($section 'domain') or SSL fee ('ssl') can't be deleted, given how many domains or SSL certificates
     * use it, or '' when none does, plain text (the fee edit pages' Danger Zones remove only a fee nothing uses, as
     * HostingFee::deleteRefusal() does for hosting fees)
     */
    public static function deleteRefusal($section, $count)
    {
        $count = (int) $count;
        if ($count <= 0) return '';
        if ($section === 'ssl') {
            return sprintf(ngettext("%s SSL certificate uses this fee, so it can't be deleted.",
                "%s SSL certificates use this fee, so it can't be deleted.", $count), number_format($count));
        }
        return sprintf(ngettext("%s domain uses this fee, so it can't be deleted.",
            "%s domains use this fee, so it can't be deleted.", $count), number_format($count));
    }

    /*
     * The lines under a list's total: how many of its items have no fee, with a link to the missing fees, and how many
     * have no conversion rate, with the way to get one ($no_currency_count of those have a fee whose currency no longer
     * exists). Each line only when it has items, and '' when neither has. $type is 'domains', 'ssl', or 'hosting'.
     * $filtered is whether any filter or keyword is on, so the lines say the counts cover only the results shown.
     */
    public function listLines($type, $no_fee_count, $no_rate_count, $no_currency_count = 0, $filtered = false)
    {
        return $this->lines($type, (int) $no_fee_count > 0 ? self::listNoFeeText($type, $no_fee_count, $filtered) : '',
            (int) $no_rate_count > 0 ? self::listNoRateText($type, $no_rate_count, $filtered) : '', $no_rate_count, $no_currency_count,
            _('It tries again when this list loads, at most once an hour.'));
    }

    // The same lines under a cost report, for each type that has items left out (see listLines())
    public function reportLines($type, $no_fee_count, $no_rate_count, $no_currency_count = 0)
    {
        return $this->lines($type, (int) $no_fee_count > 0 ? self::reportNoFeeText($type, $no_fee_count) : '',
            (int) $no_rate_count > 0 ? self::reportNoRateText($type, $no_rate_count) : '', $no_rate_count, $no_currency_count,
            _('It tries again when this report loads, at most once an hour.'));
    }

    // The two lines, each in its own span (the class the Hosting Services list's line has always had)
    protected function lines($type, $no_fee_text, $no_rate_text, $no_rate_count, $no_currency_count, $retry_text)
    {
        $html = '';
        if ($no_fee_text !== '') {
            // Read-only users can't add fees, so their link only offers to show the missing ones
            $label = $this->read_only ? _('View the missing fees') : _('Add the missing fees');
            $html .= '<span class="domainmod-list-no-fee">' . $this->escape($no_fee_text) . ' '
                . $this->link(self::MISSING_URLS[$type] ?? self::MISSING_URLS['domains'], $label) . '</span><BR>';
        }
        if ($no_rate_text !== '') {
            $html .= '<span class="domainmod-list-no-fee">' . $this->escape($no_rate_text);
            if ((int) $no_currency_count > 0) {
                $html .= ' ' . $this->escape(_('Some of these fees use a currency that no longer exists. Edit the fee to choose its currency.'));
            }
            // A rate update (or the retry) can only help a fee whose currency still exists. It needs write access, so
            // read-only users are told when DomainMOD tries again. Following a link never runs an action, and a form
            // can't go inside this line, so the link goes to the Maintenance page and names the button there that runs
            // it.
            if ((int) $no_currency_count < (int) $no_rate_count) {
                $html .= ' ' . ($this->read_only ? $this->escape($retry_text)
                    : sprintf($this->escape(_('Update the rates with Update Conversion Rates on the %sMaintenance%s page.')),
                        '<a href="' . $this->escape($this->web_root . '/maintenance/') . '">', '</a>'));
            }
            $html .= '</span><BR>';
        }
        return $html;
    }

    /*
     * A renewal month's "has no fee or rate" note, as a link to its type's missing fees (MISSING_URLS), where one fee
     * clears it from every month, when $no_fee of its renewals have no fee. When none has (each has a fee whose currency
     * has no rate, which Missing Fees doesn't list), the note stays plain. $text is the note, plain text, and $spoken
     * (plain text too) is added after it for screen readers only, for a note such as a bare count that says too little.
     */
    public function missingLink($type, $text, $no_fee, $spoken = '')
    {
        $hidden = $spoken === '' ? '' : '<span class="visually-hidden"> ' . $this->escape($spoken) . '</span>';
        if ((int) $no_fee <= 0) return $this->escape($text) . $hidden;
        return '<a href="' . $this->escape($this->web_root . self::MISSING_URLS[$type]) . '">' . $this->escape($text)
            . $hidden . '</a>';
    }

    private function link($url, $label)
    {
        return '<a href="' . $this->escape($this->web_root . $url) . '">' . $this->escape($label) . '</a>';
    }

    private function escape($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }

} //@formatter:on
