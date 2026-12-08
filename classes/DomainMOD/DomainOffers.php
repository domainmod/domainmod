<?php
/**
 * /classes/DomainMOD/DomainOffers.php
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
 * Domain investing's offers log (part 2 of the domain investing plan, .data/plans/PROFIT-LOSS-PLAN.local.md): one row per
 * inquiry or offer for a domain (domain_offers), with its date, amount, currency, marketplace, and outcome. It stores only
 * the user's own data, never a buyer's contact details. This class has the kinds and outcomes, the per-domain summary
 * (the Domains list's three columns, its export, the edit page, and Domains for Sale), the offer form's checks and
 * writes (domains/offer.php), and the Change History value. Its schema and availability are DomainInvesting's (OFFERS).
 */
class DomainOffers
{
    // The kinds: an inquiry has no amount
    const KIND_INQUIRY = 1;
    const KIND_OFFER = 2;

    // The outcomes. Open and Countered are still being talked about (OPEN_OUTCOMES), and the others are closed.
    const OUTCOME_OPEN = 1;
    const OUTCOME_COUNTERED = 2;
    const OUTCOME_DECLINED = 3;
    const OUTCOME_NO_REPLY = 4;
    const OUTCOME_ACCEPTED = 5;
    const OUTCOME_WITHDRAWN = 6;
    const OPEN_OUTCOMES = array(self::OUTCOME_OPEN, self::OUTCOME_COUNTERED);

    // The earliest date an offer or outcome can have, as the other domain investing dates
    const EARLIEST_DATE = '1985-01-01';

    // The Offers filter's condition on a domain (d), by value (see DomainFilters)
    const FILTER_ANY = "EXISTS (SELECT 1 FROM domain_offers AS fdo WHERE fdo.domain_id = d.id)";
    const FILTER_OPEN = "EXISTS (SELECT 1 FROM domain_offers AS fdo WHERE fdo.domain_id = d.id AND fdo.outcome IN ('1', '2'))";

    // The Offers and Latest Offer columns' values for a domain (d), as correlated subqueries on domain_offers (using its
    // domain_date key), never a join in DomainList::fromSql(), which also feeds the counts and the export's key batches
    const COUNT_SQL = "(SELECT COUNT(*) FROM domain_offers AS ocdo WHERE ocdo.domain_id = d.id)";
    const OFFER_ROWS_SQL = "(SELECT COUNT(*) FROM domain_offers AS ordo WHERE ordo.domain_id = d.id AND ordo.kind = '2')";
    const LATEST_SQL = "(SELECT MAX(oldo.offer_date) FROM domain_offers AS oldo WHERE oldo.domain_id = d.id)";

    // Whether the offers log is on: both part 1 (FOR_SALE, since offers read the marketplaces) and part 2 (OFFERS). Every
    // reader, writer, and request-time restore guard of the offers log asks this, never OFFERS alone.
    public static function isAvailable($pdo = null)
    {
        return DomainInvesting::isAvailable($pdo, DomainInvesting::FOR_SALE)
            && DomainInvesting::isAvailable($pdo, DomainInvesting::OFFERS);
    }

    /*
     * The message for a page or action that needs the offers log while it isn't available: that its table needs repair
     * when the database is upgraded but domain_offers isn't sound (see DomainInvesting::needsRepair()), and otherwise
     * that it comes with the next database update
     */
    public static function unavailableMessage($pdo = null)
    {
        if (DomainInvesting::isAvailable($pdo, DomainInvesting::FOR_SALE)
            && DomainInvesting::needsRepair($pdo, DomainInvesting::OFFERS)) {
            return _("The offers log table needs repair, so offers can't be added or changed until it's restored or repaired.");
        }
        return DomainInvesting::unavailableMessage();
    }

    // The kinds, by value, as they're labelled
    public static function kinds()
    {
        return array(self::KIND_INQUIRY => _('Inquiry'), self::KIND_OFFER => _('Offer'));
    }

    // The outcomes, by value, as they're labelled
    public static function outcomes()
    {
        return array(self::OUTCOME_OPEN => _('Open'), self::OUTCOME_COUNTERED => _('Countered'),
            self::OUTCOME_DECLINED => _('Declined'), self::OUTCOME_NO_REPLY => _('No Reply'),
            self::OUTCOME_ACCEPTED => _('Accepted'), self::OUTCOME_WITHDRAWN => _('Withdrawn'));
    }

    // Whether an outcome is still being talked about (Open or Countered)
    public static function isOpen($outcome)
    {
        return in_array((int) $outcome, self::OPEN_OUTCOMES, true);
    }

    // The marketplace an offer came from, when it's none of the managed list's (marketplace_id 0)
    public static function directLabel()
    {
        return _('Direct');
    }

    // The message for an offer someone else changed or deleted since the form was opened
    public static function changedMessage()
    {
        return _('This offer was changed or deleted by someone else after the form was opened, so nothing was saved. Open it again to see the current details.');
    }

    // The message under the offer form's Marketplace when the one chosen was deleted since the form was opened
    public static function marketplaceGoneMessage()
    {
        return _('This marketplace was deleted after the form was opened, so nothing was saved. Choose another and save again.');
    }

    // Why a Domains export with an Offers filter wasn't made (see domains/index.php)
    public static function exportRefusedMessage()
    {
        return _("The Offers filter isn't available until the database is upgraded, so the export wasn't made. Check the list and export it again.");
    }

    // Why the Domains list asks for a reload when its Offers filter is no longer available (see domains/list-data.php)
    public static function filtersGoneMessage()
    {
        return _("The Offers filter isn't available until the database is upgraded. Reload the page to see the list without it.");
    }

    // The offer form's Outcome Date hint (the field shows only while the outcome isn't Open)
    public static function outcomeDateHint()
    {
        return _('The date the offer or inquiry reached this outcome.');
    }

    // The offer form's notes hint (they're the user's own, and a buyer's contact details don't belong there)
    public static function notesHint()
    {
        return _("Don't add a buyer's contact details here.");
    }

    /*
     * ===== The per-domain summary =====
     */

    /*
     * A domain's highest Offer row converted for a user (an SQL expression on the domain d): each Offer row's amount
     * converted with the user's stored rate and rounded to cents on its own, the highest of them, or NULL when no Offer
     * row has a rate (a rate of 0.0000 counts as none, as DomainInvesting::conversionSql() treats it). Inquiries never
     * count.
     */
    public static function highestSql($user_id)
    {
        return "(SELECT MAX(" . self::convertedSql('ohdo', 'ohcc') . ") FROM domain_offers AS ohdo"
            . " JOIN currency_conversions AS ohcc ON ohcc.currency_id = ohdo.currency_id AND ohcc.user_id = '" . (int) $user_id . "'"
            . " AND ohcc.conversion > 0 WHERE ohdo.domain_id = d.id AND ohdo.kind = '2')";
    }

    // An offer row's amount ($offer.amount) converted with a rate row's rate ($rate.conversion) as an exact decimal
    // rounded to cents, both operands exact decimals before multiplying
    protected static function convertedSql($offer, $rate)
    {
        return "ROUND(CAST(" . $offer . ".amount AS DECIMAL(65,2)) * CAST(" . $rate . ".conversion AS DECIMAL(65,4)), 2)";
    }

    // The Domains list's offer columns (see DomainList::selectSql()), for the user whose rates convert the highest offer,
    // read only while an offer column is shown
    public static function listSelect($user_id)
    {
        return ", " . self::COUNT_SQL . " AS offer_count, " . self::OFFER_ROWS_SQL . " AS offer_rows, "
            . self::highestSql($user_id) . " AS offer_highest, " . self::LATEST_SQL . " AS offer_latest";
    }

    /*
     * The Highest Offer column's sort: domains with Offer rows but none with a rate ("No rate") last whichever way the
     * column is sorted, then the highest converted value as it's shown (rounded per row, so the order, the shown amount,
     * and the export always agree, with no offers counting as 0), then the list's usual tie-breakers
     */
    public static function highestSort($user_id)
    {
        $highest = self::highestSql($user_id);
        return array(array("(CASE WHEN " . self::OFFER_ROWS_SQL . " > 0 AND " . $highest . " IS NULL THEN 1 ELSE 0 END)", 'ASC'),
            "COALESCE(" . $highest . ", 0)");
    }

    /*
     * A summary's Highest Offer sort value on the Domains for Sale page's table ($summary is summaries()'s value, or null
     * with no offers), sorted as highestSort() sorts the Domains list's column. It's "place|value" for DataTables'
     * domainmod-in-group type (see DomainInvesting::priceOrder()): "No rate" ("1|") last whichever way the column is
     * sorted, then the exact amount shown, with no Offer row (shown as "-") counting as 0.
     */
    public static function highestOrder(?array $summary)
    {
        if ($summary === null || (int) $summary['offer_rows'] < 1) return '0|0';
        if ($summary['highest'] === null || (string) $summary['highest'] === '') return '1|';
        return '0|' . $summary['highest'];
    }

    /*
     * The domains' offer summaries for a user, as domain id => array('count' (rows, inquiries included), 'offer_rows',
     * 'open' (Open or Countered), 'latest' (the latest offer_date, or ''), 'highest' (the highest Offer row converted for
     * the user, as an exact two-decimal string, or null when no Offer row has a rate), 'highest_amount' and
     * 'highest_currency' (that row's own amount and currency code, or '')). The highest row is picked by its converted
     * value rounded to cents, then the later offer_date, then the higher id. Domains with no offers are left out. Read in
     * a few chunked, grouped queries.
     */
    public static function summaries(\PDO $pdo, $domain_ids, $user_id)
    {
        $domain_ids = array_values(array_unique(array_filter(array_map('intval', (array) $domain_ids))));
        $summaries = array();
        foreach (array_chunk($domain_ids, 1000) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare("
                SELECT domain_id, COUNT(*) AS offer_count, SUM(kind = '2') AS offer_rows,
                    SUM(outcome IN ('1', '2')) AS open_rows, MAX(offer_date) AS latest
                FROM domain_offers
                WHERE domain_id IN (" . $in . ")
                GROUP BY domain_id");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $summaries[(int) $row['domain_id']] = array('count' => (int) $row['offer_count'],
                    'offer_rows' => (int) $row['offer_rows'], 'open' => (int) $row['open_rows'],
                    'latest' => (string) ($row['latest'] ?? ''), 'highest' => null, 'highest_amount' => '',
                    'highest_currency' => '');
            }
            $stmt = $pdo->prepare("
                SELECT o.domain_id, o.amount, c.currency, " . self::convertedSql('o', 'cc') . " AS converted
                FROM domain_offers AS o
                JOIN currency_conversions AS cc ON cc.currency_id = o.currency_id AND cc.user_id = ? AND cc.conversion > 0
                JOIN currencies AS c ON c.id = o.currency_id
                WHERE o.domain_id IN (" . $in . ")
                  AND o.kind = '2'
                ORDER BY o.domain_id, converted DESC, o.offer_date DESC, o.id DESC");
            $stmt->execute(array_merge(array((int) $user_id), $chunk));
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $id = (int) $row['domain_id'];
                if (!isset($summaries[$id]) || $summaries[$id]['highest'] !== null) continue;
                $summaries[$id]['highest'] = (string) $row['converted'];
                $summaries[$id]['highest_amount'] = (string) $row['amount'];
                $summaries[$id]['highest_currency'] = (string) $row['currency'];
            }
        }
        return $summaries;
    }

    // Each row's offer summary (as offer_summary: summaries()'s value, or null with no offers), for the Domains export.
    // Rows keep their order.
    public static function attachSummaries(\PDO $pdo, array $rows, $user_id)
    {
        if (!$rows) return $rows;
        $summaries = self::summaries($pdo, array_map(function ($row) {
            return (int) $row->id;
        }, $rows), $user_id);
        foreach ($rows as $row) $row->offer_summary = $summaries[(int) $row->id] ?? null;
        return $rows;
    }

    /*
     * A summary's Highest Offer for the screen, in the user's currency ($settings has the session's currency symbol
     * settings): blank when the domain has no Offer row, "No rate" when none of them has a rate, and otherwise the
     * converted amount, formatted exactly from its decimal string (see Currency::formatDecimal()). Plain text, to be
     * escaped where it's shown.
     */
    public static function highestText($offer_rows, $highest, array $settings, ?Currency $currency = null)
    {
        if ((int) $offer_rows < 1) return '';
        if ($highest === null || $highest === '') return _('No rate');
        return ($currency ?? new Currency())->formatDecimal((string) $highest, $settings['s_default_currency_symbol'] ?? '',
            $settings['s_default_currency_symbol_order'] ?? '0', $settings['s_default_currency_symbol_space'] ?? '0');
    }

    /*
     * A domain's offers, newest first (offer_date, then id, both descending), with each one's currency code and symbol
     * settings and its marketplace's name (stored HTML-escaped, '' for Direct or a marketplace that's gone), for the
     * edit page's Offers table
     */
    public static function forDomain(\PDO $pdo, $domain_id)
    {
        $stmt = $pdo->prepare("
            SELECT o.id, o.offer_date, o.kind, o.amount, o.currency_id, o.marketplace_id, o.outcome, o.outcome_date,
                c.currency, c.symbol, c.symbol_order, c.symbol_space, m.`name` AS marketplace
            FROM domain_offers AS o
            LEFT JOIN currencies AS c ON c.id = o.currency_id
            LEFT JOIN marketplaces AS m ON m.id = o.marketplace_id
            WHERE o.domain_id = :domain_id
            ORDER BY o.offer_date DESC, o.id DESC");
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /*
     * The edit page's Offers section (its body, for Layout::formSection()): the summary (how many, the highest offer in
     * the user's currency or "No rate", and the latest date), then the domain's offers in a dense table, newest first
     * (date, kind, amount in its own currency with its code, or a dash for an Inquiry, marketplace or Direct, and outcome
     * with its date), or a line saying there are none yet. Display only, never part of the page's Save. Users who can
     * change data ($can_change) get Add an Offer and a link on each row's date to edit or delete it. $settings has the
     * session's currency settings, and $generation the restore generation the links carry ('' for none).
     */
    public static function editSection(\PDO $pdo, Layout $layout, $domain_id, $user_id, array $settings, $can_change, $generation)
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $currency = new Currency();
        $rows = self::forDomain($pdo, $domain_id);
        $html = '';
        if (!$rows) {
            $html .= '<p class="domainmod-span-all mb-3">' . $esc(_('No offers or inquiries yet.')) . '</p>';
        } else {
            $summary = self::summaries($pdo, array((int) $domain_id), $user_id)[(int) $domain_id] ?? null;
            $line = function ($label, $value) use ($esc) {
                return '<div><strong>' . $esc($label) . ':</strong> ' . $value . '</div>';
            };
            $html .= '<div class="domainmod-span-all mb-3">'
                . $line(_('Offers'), $esc(number_format(count($rows))))
                . ($summary !== null && $summary['offer_rows'] > 0
                    ? $line(_('Highest Offer'), $esc(self::highestText($summary['offer_rows'], $summary['highest'], $settings, $currency)))
                    : '')
                . $line(_('Latest Offer'), $esc($summary['latest'] ?? $rows[0]->offer_date)) . '</div>';
            $kinds = self::kinds();
            $outcomes = self::outcomes();
            // The accepted offers that can still be booked as the domain's sale (Profit and Loss, see
            // DomainLedger::saleOfferIds()), while the domain isn't Sold
            $sale_offer_ids = array();
            if ($can_change && DomainLedger::isAvailable($pdo)) {
                $stmt = $pdo->prepare("
                    SELECT active
                    FROM domains
                    WHERE id = :domain_id");
                $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
                $stmt->execute();
                $sold = (int) $stmt->fetchColumn() === DomainLedger::STATUS_SOLD;
                $stmt->closeCursor();
                if (!$sold) $sale_offer_ids = array_flip(DomainLedger::saleOfferIds($pdo, $domain_id, $rows));
            }
            $unsanitize = new Unsanitize();
            // The scroll region is named apart from its section (Offers), so the two landmarks don't share a name
            $html .= '<div class="domainmod-span-all mb-3"><div class="domainmod-list-scroll" tabindex="0" role="region" aria-label="'
                . $esc(_('Offers and Inquiries')) . '"><table class="table domainmod-dense-table domainmod-table-start"><thead><tr>'
                . '<th scope="col">' . $esc(_('Date')) . '</th><th scope="col">' . $esc(_('Kind')) . '</th>'
                . '<th scope="col">' . $esc(_('Amount')) . '</th><th scope="col">' . $esc(_('Marketplace')) . '</th>'
                . '<th scope="col">' . $esc(_('Outcome')) . '</th></tr></thead><tbody>';
            foreach ($rows as $row) {
                $date = $esc($row->offer_date);
                if ($can_change) {
                    $date = '<a href="offer.php?' . $esc(http_build_query(array('did' => (int) $domain_id, 'id' => (int) $row->id,
                        'gen' => (string) $generation))) . '">' . $date . '</a>';
                }
                $amount = '-';
                if ((int) $row->kind === self::KIND_OFFER) {
                    $amount = $row->currency === null ? $esc($row->amount)
                        : $esc($currency->format((float) $row->amount, html_entity_decode((string) $row->symbol, ENT_QUOTES, 'UTF-8'),
                            $row->symbol_order, $row->symbol_space) . ' ' . $row->currency);
                }
                $marketplace = (int) $row->marketplace_id === 0 ? $esc(self::directLabel())
                    : ($row->marketplace === null ? '-' : '<bdi>' . $esc($unsanitize->text($row->marketplace)) . '</bdi>');
                $outcome = $esc($outcomes[(int) $row->outcome] ?? '');
                if ((int) $row->outcome !== self::OUTCOME_OPEN) $outcome .= ', ' . $esc($row->outcome_date);
                // An accepted offer that can still be booked as the domain's sale links to the edit page with the Sale
                // block filled in from it (carrying the restore generation, so a link drawn before a restore fills nothing)
                if (isset($sale_offer_ids[(int) $row->id])) {
                    $outcome .= ' <a href="edit.php?' . $esc(http_build_query(array('did' => (int) $domain_id,
                        'sale_offer' => (int) $row->id, 'gen' => (string) $generation))) . '#details">' . $esc(_('Record the Sale')) . '</a>';
                }
                $html .= '<tr><td>' . $date . '</td><td>' . $esc($kinds[(int) $row->kind] ?? '') . '</td><td>' . $amount
                    . '</td><td>' . $marketplace . '</td><td>' . $outcome . '</td></tr>';
            }
            $html .= '</tbody></table></div></div>';
        }
        if ($can_change) {
            $html .= '<div class="domainmod-span-all mb-3">' . $layout->linkButton('offer.php?' . http_build_query(array(
                'did' => (int) $domain_id, 'gen' => (string) $generation)), _('Add an Offer'), 'outline-secondary', 'bi-plus-lg') . '</div>';
        }
        return $html;
    }

    // Whether a domain has an Offer row (not only inquiries), so its edit page looks up any missing rates first
    public static function hasOfferRows(\PDO $pdo, $domain_id)
    {
        $stmt = $pdo->prepare("
            SELECT 1
            FROM domain_offers
            WHERE domain_id = :domain_id
              AND kind = '2'
            LIMIT 1");
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $found;
    }

    /*
     * ===== The offer form (domains/offer.php) =====
     */

    // The form's fields, as posted: each a string ('' for anything that isn't one), notes with their line breaks
    // made \n
    public static function postedState(array $post)
    {
        $text = function ($value) {
            return is_string($value) ? trim($value) : '';
        };
        return array('kind' => $text($post['new_kind'] ?? ''), 'offer_date' => $text($post['new_offer_date'] ?? ''),
            'amount' => $text($post['new_amount'] ?? ''), 'currency_id' => $text($post['new_currency_id'] ?? ''),
            'marketplace_id' => $text($post['new_marketplace_id'] ?? ''), 'outcome' => $text($post['new_outcome'] ?? ''),
            'outcome_date' => $text($post['new_outcome_date'] ?? ''),
            'notes' => is_string($post['new_notes'] ?? null) ? str_replace(array("\r\n", "\r"), "\n", $post['new_notes']) : '');
    }

    /*
     * The Outcome Date a save stores, before it's checked: 1970-01-01 (none) while the outcome is Open. Otherwise the
     * date as posted, except that when the outcome changed from the one the form was drawn with ($drawn_outcome, 0 for a
     * new offer) and the field still holds the date it was drawn with ($drawn_date), it's today: the date defaults to
     * today whenever the outcome changes to anything but Open, and an outcome that stays the same keeps its stored date
     * unless the user changes it. The form's script applies the same default as the outcome is chosen and then sets the
     * drawn outcome and date to match, so a date the user picks after that is kept, even the one the form was drawn with.
     */
    public static function outcomeDate($outcome, $posted_date, $drawn_outcome, $drawn_date, $today)
    {
        if ((string) $outcome === (string) self::OUTCOME_OPEN) return DomainInvesting::NOT_SET;
        if ((string) $outcome !== (string) $drawn_outcome && ((string) $posted_date === (string) $drawn_date || (string) $posted_date === '')) {
            return (string) $today;
        }
        return (string) $posted_date;
    }

    // Whether a date is a real YYYY-MM-DD date between EARLIEST_DATE (or $earliest when it's later) and $today
    public static function dateInRange($value, $today, $earliest = self::EARLIEST_DATE)
    {
        if (!is_string($value) || !(new Date())->checkDateFormat($value)) return false;
        $earliest = strcmp((string) $earliest, self::EARLIEST_DATE) > 0 ? (string) $earliest : self::EARLIEST_DATE;
        return strcmp($value, $earliest) >= 0 && strcmp($value, (string) $today) <= 0;
    }

    /*
     * The form's values checked, with each mistake marked under its field ($form->addFieldError()). An Inquiry stores
     * amount 0.00 and currency 0 whatever was sent, applied before anything is checked. The kind and outcome must be
     * one of the class's own values, and the ids whole numbers. The Offer Date must be a real date from EARLIEST_DATE to
     * the user's $today, except that an edit may keep the date it was drawn with ($stored_date) as it is. An Offer's
     * amount is read as Asking Price is (DomainInvesting::parsePrice()) and must be above 0, with a currency from
     * $currency_ids. The marketplace must be 0 (Direct) or one of $marketplace_ids. The Outcome Date (see outcomeDate(),
     * worked out before this) must be a real date from the Offer Date to $today, except that an edit may keep the
     * Outcome Date it was drawn with ($stored_outcome_date) even when it's after this user's today (one saved by a user
     * whose today is a day ahead). Returns the values to save, array('kind',
     * 'offer_date', 'amount', 'currency_id', 'marketplace_id', 'outcome', 'outcome_date', 'notes'), or null when anything
     * is wrong.
     */
    public static function checked(Form $form, array $state, $today, array $currency_ids, array $marketplace_ids, $stored_date = '',
                                   $stored_outcome_date = '')
    {
        $ok = true;
        $whole = function ($value) {
            return is_string($value) && preg_match('/^(0|[1-9][0-9]{0,9})$/', $value) === 1;
        };

        $kind = $whole($state['kind']) ? (int) $state['kind'] : 0;
        if (!isset(self::kinds()[$kind])) {
            $form->addFieldError('new_kind', _('Choose Inquiry or Offer'));
            $ok = false;
        }
        $outcome = $whole($state['outcome']) ? (int) $state['outcome'] : 0;
        if (!isset(self::outcomes()[$outcome])) {
            $form->addFieldError('new_outcome', _('Choose the Outcome'));
            $ok = false;
        }

        $offer_date = (string) $state['offer_date'];
        $keeps_date = $stored_date !== '' && $offer_date === (string) $stored_date;
        if (!$keeps_date && !self::dateInRange($offer_date, $today)) {
            /* TRANSLATORS: %1$s is the earliest date that can be saved, 1985-01-01, and %2$s is today's date. */
            $form->addFieldError('new_offer_date', sprintf(_('Enter a date from %1$s to %2$s, as YYYY-MM-DD.'),
                self::EARLIEST_DATE, (string) $today));
            $ok = false;
        }

        $amount = '0.00';
        $currency_id = 0;
        if ($kind === self::KIND_OFFER) {
            list($amount_error, $amount) = DomainInvesting::parsePrice($state['amount']);
            if ($amount_error === '' && DomainInvesting::isZero($amount)) $amount_error = _('Enter an amount greater than 0.');
            if ($amount_error !== '') {
                $form->addFieldError('new_amount', $amount_error);
                $ok = false;
            }
            $currency_id = $whole($state['currency_id']) ? (int) $state['currency_id'] : 0;
            if (!in_array($currency_id, array_map('intval', $currency_ids), true)) {
                $form->addFieldError('new_currency_id', _('Choose the Currency'));
                $ok = false;
            }
        }

        $marketplace_id = $whole($state['marketplace_id']) ? (int) $state['marketplace_id'] : -1;
        if ($marketplace_id !== 0 && !in_array($marketplace_id, array_map('intval', $marketplace_ids), true)) {
            $form->addFieldError('new_marketplace_id', $marketplace_id > 0 ? self::marketplaceGoneMessage() : _('Choose the Marketplace'));
            $ok = false;
        }

        $outcome_date = (string) $state['outcome_date'];
        $outcome_latest = $stored_outcome_date !== '' && $outcome_date === (string) $stored_outcome_date
            ? max((string) $today, $outcome_date) : (string) $today;
        if ($outcome === self::OUTCOME_OPEN) {
            $outcome_date = DomainInvesting::NOT_SET;
        } elseif (isset(self::outcomes()[$outcome]) && !self::dateInRange($outcome_date, $outcome_latest, $offer_date)) {
            /* TRANSLATORS: %s is today's date. */
            $form->addFieldError('new_outcome_date', sprintf(_("Enter a date from the offer's date to %s, as YYYY-MM-DD."), (string) $today));
            $ok = false;
        }

        if (!$ok) return null;
        return array('kind' => $kind, 'offer_date' => $offer_date, 'amount' => $amount, 'currency_id' => $currency_id,
            'marketplace_id' => $marketplace_id, 'outcome' => $outcome, 'outcome_date' => $outcome_date,
            'notes' => (string) $state['notes']);
    }

    // A domain's offer for a write, locked (FOR UPDATE, after the domain's lock), loaded by both its id and its domain,
    // or null when there's none
    public static function lockOffer(\PDO $pdo, $domain_id, $offer_id)
    {
        $stmt = $pdo->prepare("
            SELECT id, domain_id, offer_date, kind, amount, currency_id, marketplace_id, outcome, outcome_date, notes, revision
            FROM domain_offers
            WHERE id = :id
              AND domain_id = :domain_id
            FOR UPDATE");
        $stmt->bindValue('id', (int) $offer_id, \PDO::PARAM_INT);
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row === false ? null : $row;
    }

    // A domain's offer as the form draws it, loaded by both its id and its domain, or null when there's none
    public static function offer(\PDO $pdo, $domain_id, $offer_id)
    {
        $stmt = $pdo->prepare("
            SELECT id, domain_id, offer_date, kind, amount, currency_id, marketplace_id, outcome, outcome_date, notes, revision
            FROM domain_offers
            WHERE id = :id
              AND domain_id = :domain_id");
        $stmt->bindValue('id', (int) $offer_id, \PDO::PARAM_INT);
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row === false ? null : $row;
    }

    // Whether a currency still exists, with a shared lock so it can't go before the write commits
    public static function lockCurrency(\PDO $pdo, $currency_id)
    {
        $stmt = $pdo->prepare("
            SELECT id
            FROM currencies
            WHERE id = :id
            LOCK IN SHARE MODE");
        $stmt->bindValue('id', (int) $currency_id, \PDO::PARAM_INT);
        $stmt->execute();
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $found;
    }

    /*
     * Writes an offer ($values from checked(), with notes stored HTML-escaped as the asset pages store theirs), in the
     * caller's transaction, after it has locked the domain (and, for an edit, the offer): a new one when $offer_id is 0,
     * otherwise the offer, with its revision raised. Returns the offer's id.
     */
    public static function write(\PDO $pdo, $domain_id, $offer_id, array $values, $user_id, $timestamp)
    {
        $params = array('offer_date' => (string) $values['offer_date'], 'kind' => (int) $values['kind'],
            'amount' => (string) $values['amount'], 'currency_id' => (int) $values['currency_id'],
            'marketplace_id' => (int) $values['marketplace_id'], 'outcome' => (int) $values['outcome'],
            'outcome_date' => (string) $values['outcome_date'], 'notes' => (string) $values['notes'],
            'update_time' => (string) $timestamp, 'domain_id' => (int) $domain_id);
        if ((int) $offer_id === 0) {
            $stmt = $pdo->prepare("
                INSERT INTO domain_offers
                (domain_id, offer_date, kind, amount, currency_id, marketplace_id, outcome, outcome_date, notes, revision,
                 created_by, insert_time, update_time)
                VALUES
                (:domain_id, :offer_date, :kind, :amount, :currency_id, :marketplace_id, :outcome, :outcome_date, :notes, 0,
                 :created_by, :insert_time, :update_time)");
            $stmt->execute($params + array('created_by' => (int) $user_id, 'insert_time' => (string) $timestamp));
            return (int) $pdo->lastInsertId();
        }
        $stmt = $pdo->prepare("
            UPDATE domain_offers
            SET offer_date = :offer_date,
                kind = :kind,
                amount = :amount,
                currency_id = :currency_id,
                marketplace_id = :marketplace_id,
                outcome = :outcome,
                outcome_date = :outcome_date,
                notes = :notes,
                revision = revision + 1,
                update_time = :update_time
            WHERE id = :id
              AND domain_id = :domain_id");
        $stmt->execute($params + array('id' => (int) $offer_id));
        return (int) $offer_id;
    }

    // Deletes a domain's offer, in the caller's transaction, after it has locked the domain and the offer
    public static function delete(\PDO $pdo, $domain_id, $offer_id)
    {
        $stmt = $pdo->prepare("
            DELETE FROM domain_offers
            WHERE id = :id
              AND domain_id = :domain_id");
        $stmt->bindValue('id', (int) $offer_id, \PDO::PARAM_INT);
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /*
     * An offer ($row has its columns, with notes as stored, HTML-escaped) as the Change History records it, under the
     * domain as the field offer:<id>: its kind, date, amount and currency code (none for an Inquiry), marketplace (its
     * name with its id, such as "Sedo (#7)", or Direct for 0, so a marketplace someone named Direct still reads as a
     * change), outcome and outcome date, and notes, on one line each. $marketplace is the marketplace's name as stored
     * (HTML-escaped), and $currency the currency's code. The value is escaped once, as the Change History stores text,
     * so a note typed with an entity (such as "A &amp; B") shows as typed.
     */
    public static function historyValue(array $row, $marketplace, $currency)
    {
        $kinds = self::kinds();
        $outcomes = self::outcomes();
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        $kind = (int) $row['kind'];
        $marketplace_id = (int) $row['marketplace_id'];
        $lines = array($esc($kinds[$kind] ?? (string) $kind) . ', ' . $esc($row['offer_date']));
        if ($kind === self::KIND_OFFER) $lines[] = $esc(trim($row['amount'] . ' ' . $currency));
        $lines[] = $marketplace_id === 0 ? $esc(self::directLabel())
            : ((string) $marketplace !== '' ? (string) $marketplace . ' (#' . $marketplace_id . ')' : '#' . $marketplace_id);
        $outcome = (int) $row['outcome'];
        $lines[] = $esc($outcomes[$outcome] ?? (string) $outcome)
            . ($outcome === self::OUTCOME_OPEN ? '' : ', ' . $esc($row['outcome_date']));
        if ((string) $row['notes'] !== '') $lines[] = $esc(_('Notes')) . ': ' . (string) $row['notes'];
        return implode("\n", $lines);
    }

    // The Change History field an offer is recorded under, on its domain
    public static function historyField($offer_id)
    {
        return 'offer:' . (int) $offer_id;
    }

} //@formatter:on
