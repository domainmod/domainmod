<?php
/**
 * /classes/DomainMOD/RenewalDecision.php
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
 * Renew or Drop's renewal decisions (see .data/plans/RENEW-OR-DROP-PLAN.local.md, and DomainInvesting's 'decision' part).
 * Each domain has a decision (Undecided, Renew, or Drop) stored with the expiry date it was made for. A decision counts
 * only while the domain's expiry date still equals that date, so once the date moves (a renewal recorded by hand, the
 * Bulk Updater, Refresh, or a correction) the domain is Undecided again, ready for its next review. A Drop whose expiry
 * date has since moved later shows as Date Moved Since Drop until the user chooses again. A Sold or Expired domain shows
 * its stored decision, marked as closed, and is never reviewed. current() and its SQL twin, currentSql(), are the one
 * rule every page, list, filter, email, and check reads, so they can never disagree.
 */
class RenewalDecision
{
    // The stored decisions (domains.renewal_decision)
    const UNDECIDED = 0;
    const RENEW = 1;
    const DROP = 2;

    // The current decision of a live domain (see current())
    const STATE_UNDECIDED = 'undecided';
    const STATE_RENEW = 'renew';
    const STATE_DROP = 'drop';
    const STATE_MOVED = 'moved';

    // The current decision of a Sold or Expired domain: its stored decision, marked as closed
    const STATE_CLOSED = 'closed';
    const STATE_CLOSED_RENEW = 'closed_renew';
    const STATE_CLOSED_DROP = 'closed_drop';

    // The live states, in the order the filters list them
    const LIVE_STATES = array(self::STATE_UNDECIDED, self::STATE_RENEW, self::STATE_DROP, self::STATE_MOVED);

    // The empty date, as the other date columns use it
    const NOT_SET = DomainInvesting::NOT_SET;
    const NOTE_DATE = '{date}'; // renewalNoteTemplate()'s stand-in for the date

    // How many days before its expiry date a Renew domain with auto-renewal off is warned about
    const WARN_DAYS = 30;

    // Whether the database has the decision columns (see DomainInvesting::isAvailable())
    public static function isAvailable($pdo = null)
    {
        return DomainInvesting::isAvailable($pdo, DomainInvesting::DECISION);
    }

    // A stored decision as a whole number: RENEW, DROP, or UNDECIDED for anything else
    public static function stored($decision)
    {
        $decision = is_numeric($decision) ? (int) $decision : self::UNDECIDED;
        return in_array($decision, array(self::RENEW, self::DROP), true) ? $decision : self::UNDECIDED;
    }

    /*
     * Whether an expiry date is set, so a decision can belong to it: a date after the unset 1970-01-01 (so never the
     * unset dates Time::isUnset() names, or an earlier one), the same test current() and currentSql() use
     */
    public static function isSetDate($expiry_date)
    {
        return preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', (string) $expiry_date) === 1 && strcmp((string) $expiry_date, self::NOT_SET) > 0;
    }

    // Whether a status is live (not Expired or Sold)
    public static function isLive($active)
    {
        return !DomainInvesting::isClosedStatus($active);
    }

    /*
     * A domain's current decision, from its stored decision, the expiry date it was made for, its expiry date, and its
     * status: for a live domain, STATE_RENEW or STATE_DROP while the decision's date equals the expiry date (and it's set),
     * STATE_MOVED for a Drop whose expiry date has since moved later, and otherwise STATE_UNDECIDED. For a Sold or
     * Expired domain, its stored decision marked as closed (STATE_CLOSED_RENEW, STATE_CLOSED_DROP, or STATE_CLOSED when
     * none was set), whatever the dates. Dates compare as YYYY-MM-DD text, as the database compares them.
     */
    public static function current($decision, $decision_expiry, $expiry_date, $active)
    {
        $decision = self::stored($decision);
        if (!self::isLive($active)) {
            if ($decision === self::RENEW) return self::STATE_CLOSED_RENEW;
            if ($decision === self::DROP) return self::STATE_CLOSED_DROP;
            return self::STATE_CLOSED;
        }
        $decision_expiry = (string) $decision_expiry;
        $expiry_date = (string) $expiry_date;
        // A decision counts only for a set expiry date (none is ever saved for an unset one)
        if ($decision !== self::UNDECIDED && $decision_expiry === $expiry_date && strcmp($expiry_date, self::NOT_SET) > 0) {
            return $decision === self::RENEW ? self::STATE_RENEW : self::STATE_DROP;
        }
        if ($decision === self::DROP && strcmp($expiry_date, $decision_expiry) > 0) return self::STATE_MOVED;
        return self::STATE_UNDECIDED;
    }

    /*
     * current() as an SQL expression on a domains row ($alias), returning the same state names, for the lists, the
     * filters, the email, and the checks
     */
    public static function currentSql($alias = 'd')
    {
        $a = preg_replace('/[^a-z0-9_]/i', '', (string) $alias);
        return "(CASE WHEN " . $a . ".active IN ('0', '10') THEN (CASE " . $a . ".renewal_decision WHEN '" . self::RENEW
            . "' THEN '" . self::STATE_CLOSED_RENEW . "' WHEN '" . self::DROP . "' THEN '" . self::STATE_CLOSED_DROP . "' ELSE '"
            . self::STATE_CLOSED . "' END)"
            . " WHEN " . $a . ".renewal_decision IN ('" . self::RENEW . "', '" . self::DROP . "') AND " . $a
            . ".renewal_decision_expiry = " . $a . ".expiry_date AND " . $a . ".expiry_date > '" . self::NOT_SET . "' THEN (CASE " . $a . ".renewal_decision WHEN '" . self::RENEW
            . "' THEN '" . self::STATE_RENEW . "' ELSE '" . self::STATE_DROP . "' END)"
            . " WHEN " . $a . ".renewal_decision = '" . self::DROP . "' AND " . $a . ".expiry_date > " . $a
            . ".renewal_decision_expiry THEN '" . self::STATE_MOVED . "'"
            . " ELSE '" . self::STATE_UNDECIDED . "' END)";
    }

    // The stored decisions, by value, as they're labelled (the buttons, the edit page's menu, and the Bulk Updater)
    public static function choices()
    {
        return array(self::UNDECIDED => _('Undecided'), self::RENEW => _('Renew'), self::DROP => _('Drop'));
    }

    // Every state, as it's labelled (STATE_CLOSED, a closed domain with no decision, is blank)
    public static function labels()
    {
        return array(self::STATE_UNDECIDED => _('Undecided'), self::STATE_RENEW => _('Renew'), self::STATE_DROP => _('Drop'),
            self::STATE_MOVED => _('Date Moved Since Drop'), self::STATE_CLOSED => '',
            // TRANSLATORS: A Sold or Expired domain's renewal decision, which no longer applies
            self::STATE_CLOSED_RENEW => _('Renew, closed'),
            // TRANSLATORS: A Sold or Expired domain's renewal decision, which no longer applies
            self::STATE_CLOSED_DROP => _('Drop, closed'));
    }

    // A state's label, or '' for an unknown one
    public static function label($state)
    {
        return self::labels()[(string) $state] ?? '';
    }

    // The Renewal Decision filter's choices (the live states), value => label
    public static function filterChoices()
    {
        $labels = self::labels();
        $choices = array();
        foreach (array(self::STATE_RENEW, self::STATE_DROP, self::STATE_UNDECIDED, self::STATE_MOVED) as $state) {
            $choices[$state] = $labels[$state];
        }
        return $choices;
    }

    // A stored decision as the Change History shows it (its label, never its number)
    public static function historyLabel($value)
    {
        if ((string) $value === '') return '';
        return self::choices()[self::stored($value)];
    }

    /*
     * The "Last time" note for a live domain whose stored Renew or Drop was made for another expiry date and no longer
     * applies (so it's Undecided now), such as "Last time: Renew, for the renewal due 2025-12-20", or '' when there's
     * none to show
     */
    public static function lastTime($decision, $decision_expiry, $expiry_date, $active)
    {
        $decision = self::stored($decision);
        if ($decision === self::UNDECIDED) return '';
        if (self::current($decision, $decision_expiry, $expiry_date, $active) !== self::STATE_UNDECIDED) return '';
        /* TRANSLATORS: %1$s is a renewal decision (Renew or Drop), and %2$s the expiry date it was made for, such as 2025-12-20. */
        return sprintf(_('Last time: %1$s, for the renewal due %2$s'), self::choices()[$decision], (string) $decision_expiry);
    }

    /*
     * A domain's warnings for its current decision ($state), each a sentence: a Drop with auto-renewal on, a Date Moved
     * Since Drop, a Renew with auto-renewal off and WARN_DAYS or fewer days left ($days_left, negative once overdue), a
     * Drop still for sale ($for_sale, only once part 1 is there), and a Drop past its expiry date
     */
    public static function warnings($state, $autorenew, $days_left, $for_sale = false)
    {
        $warnings = array();
        if ($state === self::STATE_DROP && (string) $autorenew === '1') {
            $warnings[] = _('Auto-renewal is on, so your registrar may renew it. Turn it off at your registrar.');
        }
        if ($state === self::STATE_MOVED) {
            $warnings[] = _('Its expiry date moved later after you chose Drop, so it may have renewed. Choose again for this renewal.');
        }
        if ($state === self::STATE_RENEW && (string) $autorenew !== '1' && (int) $days_left <= self::WARN_DAYS) {
            $warnings[] = _('Auto-renewal is off. Renew it at your registrar.');
        }
        if ($state === self::STATE_DROP && $for_sale) {
            $warnings[] = _("It's still for sale. It comes off sale when you mark it Expired.");
        }
        if ($state === self::STATE_DROP && (int) $days_left < 0) {
            $warnings[] = _("It's past its expiry date. Mark it Expired once you're sure it has lapsed.");
        }
        return $warnings;
    }

    // Warnings as HTML, each a line with its icon (text, never colour alone)
    public static function warningsHtml(array $warnings)
    {
        $html = '';
        foreach ($warnings as $warning) {
            $html .= '<div class="small mt-1"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> '
                . htmlspecialchars($warning, ENT_QUOTES, 'UTF-8') . '</div>';
        }
        return $html;
    }

    // A state as a badge (the Domains list's column), or '' for Undecided and for a closed domain with no decision
    public static function badge($state)
    {
        $colours = array(self::STATE_RENEW => 'text-bg-success', self::STATE_DROP => 'text-bg-danger',
            self::STATE_MOVED => 'text-bg-warning', self::STATE_CLOSED_RENEW => 'text-bg-secondary',
            self::STATE_CLOSED_DROP => 'text-bg-secondary');
        if (!isset($colours[(string) $state])) return '';
        return '<span class="badge ' . $colours[(string) $state] . '">' . htmlspecialchars(self::label($state), ENT_QUOTES, 'UTF-8')
            . '</span>';
    }

    // Days from $today to a domain's expiry date (negative once it's passed), by the calendar
    public static function daysLeft($expiry_date, $today)
    {
        $expiry = \DateTime::createFromFormat('!Y-m-d', (string) $expiry_date, new \DateTimeZone('UTC'));
        $from = \DateTime::createFromFormat('!Y-m-d', (string) $today, new \DateTimeZone('UTC'));
        if (!$expiry || !$from) return 0;
        return (int) $from->diff($expiry)->format('%r%a');
    }

    /*
     * ===== The edit page's Renewal Decision field =====
     */

    // The menu's value for the Date Moved Since Drop state, shown and chosen only in that state
    const MOVED_VALUE = 'moved';

    // The values the field can post: the three decisions, and MOVED_VALUE, which leaves the decision alone
    const FIELD_VALUES = array('0', '1', '2', self::MOVED_VALUE);

    /*
     * The field as a domain's stored values draw it ($stored has renewal_decision, renewal_decision_expiry, expiry_date,
     * active, autorenew, and for_sale, which is null before part 1 is there): its state, whether the domain is live and
     * its expiry date unset, the menu's options (value => label) and value as drawn, the help text, the "Last time" note,
     * and the warnings. $today is the user's date.
     */
    public static function fieldState(array $stored, $today)
    {
        $state = self::current($stored['renewal_decision'] ?? 0, $stored['renewal_decision_expiry'] ?? self::NOT_SET,
            $stored['expiry_date'] ?? '', $stored['active'] ?? 1);
        $live = self::isLive($stored['active'] ?? 1);
        $unset = !self::isSetDate($stored['expiry_date'] ?? '');
        $options = array();
        foreach (self::choices() as $value => $label) $options[(string) $value] = $label;
        if ($state === self::STATE_MOVED) $options[self::MOVED_VALUE] = self::movedOptionLabel();
        $values = array(self::STATE_RENEW => '1', self::STATE_DROP => '2', self::STATE_MOVED => self::MOVED_VALUE);
        $days_left = self::daysLeft($stored['expiry_date'] ?? '', $today);
        return array('state' => $state, 'live' => $live, 'unset' => $unset, 'options' => $options,
            'value' => $values[$state] ?? '0', 'expiry' => (string) ($stored['expiry_date'] ?? ''),
            'note' => $unset ? self::expiryUnsetMessage() : self::renewalNote($stored['expiry_date'] ?? ''),
            'last_time' => $live ? self::lastTime($stored['renewal_decision'] ?? 0, $stored['renewal_decision_expiry'] ?? self::NOT_SET,
                $stored['expiry_date'] ?? '', $stored['active'] ?? 1) : '',
            'warnings' => $live && !$unset ? self::warnings($state, $stored['autorenew'] ?? 0, $days_left,
                (int) ($stored['for_sale'] ?? 0) === 1) : array());
    }

    // The field's help text: the renewal its choice applies to
    public static function renewalNote($expiry_date)
    {
        /* TRANSLATORS: %s is the expiry date a renewal decision is for, such as 2026-12-20. */
        return sprintf(_('For the renewal due %s'), (string) $expiry_date);
    }

    /*
     * renewalNote() with NOTE_DATE in place of the date, for js/domain-refresh.js, which names the date typed in the
     * Expiry Date field once a new choice is made, since the Save stores that choice for the date it saves
     */
    public static function renewalNoteTemplate()
    {
        return self::renewalNote(self::NOTE_DATE);
    }

    // The menu's fourth choice, shown only in the Date Moved Since Drop state
    public static function movedOptionLabel()
    {
        // TRANSLATORS: A Renewal Decision menu choice, shown only when the expiry date moved later after Drop was chosen
        return _('Date Moved Since Drop (choose again)');
    }

    /*
     * The edit page's field, for fieldState()'s $field: a menu for a live domain (disabled while its expiry date isn't
     * set), or the stored decision as text for a Sold or Expired domain and for read-only users ($read_only). $selected
     * is the menu's value (a failed Save's posted one, or the drawn one), and the hidden fields carry the values the form
     * was drawn with ($drawn, $drawn_expiry), never re-stamped on a failed Save, and the restore generation. The parts
     * Refresh updates in place (see js/domain-refresh.js) carry data-domainmod-decision-* attributes.
     */
    public static function editField(Form $form, array $field, $selected, $drawn, $drawn_expiry, $generation, $read_only = false)
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $html = '<div class="mb-3" data-domainmod-decision-field>';
        if (!$field['live'] || $read_only) {
            $label = self::label($field['state']);
            $html .= '<strong>' . $esc(_('Renewal Decision')) . ':</strong> <span data-domainmod-decision-text>'
                . ($label !== '' ? $esc($label) : '<span class="text-body-secondary">' . $esc(_('None')) . '</span>') . '</span>';
            if ($field['live'] && $field['last_time'] !== '') {
                $html .= '<div class="small text-body-secondary">' . $esc($field['last_time']) . '</div>';
            }
            if ($field['live']) $html .= self::warningsHtml($field['warnings']);
            // Why a choice wasn't saved, when the domain was closed after the form was drawn
            $html .= $form->errorFeedback('new_renewal_decision', 'new_renewal_decision');
        } else {
            $html .= '<label class="form-label" for="new_renewal_decision">' . $esc(_('Renewal Decision')) . '</label>'
                . '<select class="form-select' . $form->errorClass('new_renewal_decision') . '" name="new_renewal_decision"'
                . ' id="new_renewal_decision"' . ($field['unset'] ? ' disabled' : '')
                . $form->errorAttributes('new_renewal_decision', 'new_renewal_decision', 'new_renewal_decision_help') . '>';
            foreach ($field['options'] as $value => $label) {
                // Each option takes its direction from its own text, as Form::showDropdownOption() draws them
                $html .= '<option value="' . $esc($value) . '" dir="auto"' . ((string) $value === (string) $selected ? ' selected' : '') . '>'
                    . $esc($label) . '</option>';
            }
            $html .= '</select>'
                . '<div class="form-text" id="new_renewal_decision_help" data-domainmod-decision-note'
                . ' data-domainmod-decision-note-template="' . $esc(self::renewalNoteTemplate()) . '"'
                . ' data-domainmod-decision-note-date="' . $esc(self::NOTE_DATE) . '"'
                . ' data-domainmod-decision-not-set="' . $esc(self::NOT_SET) . '"'
                . ' data-domainmod-decision-drawn-note="' . $esc($field['drawn_note'] ?? $field['note']) . '">' . $esc($field['note']) . '</div>'
                . '<div data-domainmod-decision-extra' . (!empty($field['extra_hidden']) ? ' hidden' : '') . '>' . ($field['last_time'] !== ''
                    ? '<div class="small text-body-secondary">' . $esc($field['last_time']) . '</div>' : '')
                . self::warningsHtml($field['warnings']) . '</div>'
                . '<div class="small text-body-secondary" role="status" data-domainmod-decision-status hidden></div>'
                . $form->errorFeedback('new_renewal_decision', 'new_renewal_decision');
        }
        $html .= $form->showInputHidden('new_renewal_decision_drawn', (string) $drawn)
            . $form->showInputHidden('new_renewal_decision_expiry_drawn', (string) $drawn_expiry)
            . $form->showInputHidden('new_renewal_decision_generation', (string) $generation);
        return $html . '</div>';
    }

    /*
     * What the edit page's Refresh answer carries for the field (see js/domain-refresh.js), drawn as it would be now:
     * whether it's a menu (form: 'select', or 'text' for a closed domain), its options as [value, label] pairs, its
     * value, whether it's disabled, the help text, and the "Last time" note and warnings as HTML
     */
    public static function refreshData(array $field)
    {
        $options = array();
        foreach ($field['options'] as $value => $label) $options[] = array((string) $value, $label);
        return array('form' => $field['live'] ? 'select' : 'text', 'options' => $options, 'value' => $field['value'],
            'disabled' => $field['unset'], 'expiry' => $field['expiry'], 'note' => $field['note'],
            'extra' => ($field['last_time'] !== '' ? '<div class="small text-body-secondary">'
                . htmlspecialchars($field['last_time'], ENT_QUOTES, 'UTF-8') . '</div>' : '') . self::warningsHtml($field['warnings']),
            // TRANSLATORS: Shown beside the Renewal Decision field when Refresh finds the domain's status changed
            'status_changed' => _("This domain's status changed. Reload the page to see its renewal decision."));
    }

    // A domain's stored values fieldState() reads, or null when it's gone (FOR UPDATE with $lock)
    public static function storedRow(\PDO $pdo, $domain_id, $lock = false)
    {
        $stmt = $pdo->prepare("
            SELECT renewal_decision, renewal_decision_expiry, expiry_date, active, autorenew"
            . (DomainInvesting::isAvailable($pdo) ? ", for_sale" : "") . "
            FROM domains
            WHERE id = :did" . ($lock ? "
            FOR UPDATE" : ""));
        $stmt->bindValue('did', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row === false ? null : $row;
    }

    // The message for a decision refused because the domain's expiry date changed since the page was drawn
    public static function expiryChangedMessage()
    {
        return _("This domain's expiry date changed since you opened this page. Check its new date and choose again.");
    }

    // The message for an edit page Save refused because the domain's expiry date changed since the page was opened, to
    // $saved_date
    public static function saveExpiryChangedMessage($saved_date)
    {
        /* TRANSLATORS: %s is the domain's expiry date as it's saved now, such as 2027-02-10. */
        return sprintf(_("This domain's expiry date changed to %s since you opened this page, so nothing was saved. Check the date, then save again."), (string) $saved_date);
    }

    // The message for a decision chosen while the Save leaves the domain without an expiry date
    public static function chooseUnsetMessage()
    {
        return _('Set the expiry date before choosing a renewal decision.');
    }

    // The message for a decision on a domain whose expiry date isn't set
    public static function expiryUnsetMessage()
    {
        return _('Set its expiry date first');
    }

    // The message for a decision refused because the domain is Sold or Expired
    public static function closedMessage()
    {
        return _("This domain is Sold or Expired, so it has no renewal decision to make.");
    }

} //@formatter:on
