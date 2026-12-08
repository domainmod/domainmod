<?php
/**
 * /classes/DomainMOD/Conversion.php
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

class Conversion
{
    public $currency;
    public $deeb;
    public $log;
    public $out_of_time = false; // Whether the last batch of lookups was cut short by the overall time limit.
    public $skipped = 0; // How many rates the last updateRates() couldn't fetch (its message is then a warning).
    public $time;
    protected $last_timed_out = false; // Whether the last getConvRate() lookup was sent and then ran out of time.
    protected $currency_now = ''; // The user's default currency as the last stillInCurrency() read it ('' for none).
    protected $own_save = false; // Whether a rate is being saved in writeInCurrency()'s own transaction.

    const RATE_RETRY_AFTER = 3600; // after a failed rate lookup for a missing currency, wait an hour before trying again.
    const RATE_MAX = 99999999.9999; // The largest rate currency_conversions.conversion (DECIMAL(12,4)) can store.
    const BUDGET_SECONDS = 20; // The overall time limit for a batch of lookups, unless the caller turns it off.

    public function __construct()
    {
        $this->currency = new Currency();
        $this->deeb = Database::getInstance();
        $this->log = new Log('class.conversion');
        $this->time = new Time();
    }

    /*
     * Make sure a user has a conversion rate for every currency in use. The domain and SSL lists and the cost reports
     * join on the logged-in user's rates, so a currency without one hides every domain or certificate that uses it.
     * A user only gets rates for the currencies in use when they're added, edit fees, or the conversion task runs, so
     * a user added before any domains existed, or a currency someone else started using, left them with none.
     * Only missing rates are added (existing ones are left alone), and a currency whose rate can't be fetched is
     * skipped rather than saved as a wrong rate. It's tried again on a page load once RATE_RETRY_AFTER has passed.
     * The lookups run under the overall time limit (BUDGET_SECONDS), and a currency the limit stopped before its lookup
     * was sent gets no wait, so it's tried again on the next page load.
     */
    public function ensureRates($user_id, $default_currency)
    {
        $this->out_of_time = false;
        if ((int) $user_id === 0 || (string) $default_currency === '') return;

        $pdo = $this->deeb->cnxx;
        $missing = $this->missingRates($user_id);
        if (!$missing) return;

        // Two page loads at once could both look up and insert the same missing rate, so each takes a per-user lock and
        // checks again (the Task Scheduler's update doesn't take it, and updateConversionRate() handles that clash).
        // Named locks are shared by every database on the server, so the name includes a short hash of this database's
        // name, and two installations on one server don't block each other.
        $lock_name = 'domainmod_conversions_' . substr(md5(DB_NAME), 0, 12) . '_' . (int) $user_id;
        $lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, 10)');
        $lock->bindValue('lock_name', $lock_name, \PDO::PARAM_STR);
        $lock->execute();
        if ((int) $lock->fetchColumn() !== 1) return; // try again on the next page load

        try {

            $this->withBudget(true, function () use ($user_id, $default_currency) {
                $this->addMissingRates($user_id, $default_currency);
            });

        } finally {

            $release = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->bindValue('lock_name', $lock_name, \PDO::PARAM_STR);
            $release->execute();

        }
    }

    // ensureRates()' lookups and inserts, run under the overall time limit with the per-user lock held
    protected function addMissingRates($user_id, $default_currency)
    {
        $found = array();
        foreach ($this->missingRates($user_id) as $row) {

            $failed_file = '';

            if ($row->currency == $default_currency) {

                $conversion_rate = 1;

            } else {

                // A currency the rate service couldn't price is left alone for a while, so a fee in a currency it
                // has no rate for doesn't cause a lookup (and the lookup's PHP warning) on every page load.
                $failed_file = $this->failedRateFile($row->currency, $default_currency);
                $failed_age = is_readable($failed_file) ? time() - (int) @filemtime($failed_file) : -1;
                if ($failed_age >= 0 && $failed_age < self::RATE_RETRY_AFTER) continue; // A marker dated in the future (from a clock that was ahead) counts as expired.

                $conversion_rate = $this->getConvRate($row->currency, $default_currency);

                // A lookup the time limit stopped before it was sent isn't a failed one, so it gets no wait mark
                // and is tried again on the next page load.
                if ($conversion_rate === CurrencyRate::NOT_SENT) {

                    $this->out_of_time = true;
                    $log_message = 'Ran out of time before getting a conversion rate for a missing user currency';
                    $log_extra = array('User ID' => $user_id, 'Currency' => $row->currency, 'Default Currency' => $default_currency);
                    $this->log->info($log_message, $log_extra);
                    continue;

                }

            }

            // An investing currency's rate that would store as 0.0000 (too small for the column's four decimals) counts as
            // a failed lookup, with its wait, since missingRates() treats a stored 0.0000 as missing
            if (!self::validRate($conversion_rate) || (!empty($row->investing) && !self::storable($conversion_rate))) {

                if ($failed_file !== '') @touch($failed_file);

                $log_message = 'Unable to get a conversion rate for a missing user currency';
                $log_extra = array('User ID' => $user_id, 'Currency' => $row->currency, 'Default Currency' => $default_currency);
                $this->log->warning($log_message, $log_extra);
                continue;

            }

            if ($failed_file !== '' && is_file($failed_file)) @unlink($failed_file);

            $found[(int) $row->id] = $conversion_rate;

        }

        // Saved only while the user's default currency is still the one the rates were looked up in (see
        // writeInCurrency())
        if ($found) {
            $this->writeInCurrency($user_id, $default_currency, $found, function ($currency_id, $conversion_rate) use ($user_id) {
                $this->updateConversionRate($conversion_rate, $this->rateExists($currency_id, $user_id) ? '1' : '0', $currency_id, $user_id);
            });
        }
    }

    /*
     * Runs $work under the overall time limit for a batch of lookups (BUDGET_SECONDS from now, or a sooner deadline the
     * caller has already set), and puts the caller's deadline back afterwards, as Dynadot::request() does. With $budget
     * false, $work runs with whatever deadline the caller has (usually none), so only each lookup's own limits apply.
     */
    protected function withBudget($budget, callable $work)
    {
        if (!$budget) return $work();

        $caller_deadline = HttpClient::getDeadline();
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        if ($caller_deadline !== null && $caller_deadline < $deadline) $deadline = $caller_deadline;

        try {

            HttpClient::setDeadline($deadline);
            return $work();

        } finally {

            if ($caller_deadline === null) {
                HttpClient::clearDeadline();
            } else {
                HttpClient::setDeadline($caller_deadline);
            }

        }
    }

    // Whether a usable rate is still above zero once stored with the column's four decimals (DECIMAL(12,4))
    public static function storable($conversion_rate)
    {
        return self::validRate($conversion_rate) && round((float) $conversion_rate, 4) > 0;
    }

    /*
     * The currencies domain investing uses (5.01.0, see DomainInvesting): the asking prices' sale_currency_id (part 1)
     * and the offers' currency_id (part 2, while the offers log is there, see DomainOffers::isAvailable(), and never an
     * Inquiry's 0), as SQL selecting currency ids, or '' before the database update adds them. The ledger's currencies
     * join it with their part. They're rates for viewing only, never part of the fee currencies, so the
     * Profile page's all-or-nothing batch (getActiveCurrencies() and lockedActiveCurrencyIds()) never waits on them.
     */
    public function investingCurrencies()
    {
        if (!DomainInvesting::isAvailable($this->deeb->cnxx)) return '';
        $offers = DomainOffers::isAvailable($this->deeb->cnxx) ? "
               UNION
               SELECT currency_id
               FROM domain_offers
               WHERE currency_id <> 0" : '';
        // and, from part 3, the ledger's currencies, paid and booked (see DomainLedger)
        $ledger = DomainLedger::isAvailable($this->deeb->cnxx) ? "
               UNION
               SELECT currency_id
               FROM domain_transactions
               WHERE currency_id <> 0
               UNION
               SELECT booked_currency_id
               FROM domain_transactions
               WHERE booked_currency_id <> 0" : '';
        return "
               SELECT sale_currency_id
               FROM domains
               WHERE sale_currency_id <> 0" . $offers . $ledger;
    }

    // Whether a rate lookup gave a usable rate: a failed one gives false, null, or 0, and a broken answer can give text,
    // a negative number, INF, or a rate too big to store.
    public static function validRate($conversion_rate)
    {
        return is_numeric($conversion_rate) && (float) $conversion_rate > 0 && (float) $conversion_rate <= self::RATE_MAX;
    }

    // The file that marks a failed rate lookup for a currency pair. It's named after the rate service too, so choosing a
    // different service tries again straight away.
    public function failedRateFile($from_currency, $to_currency)
    {
        $parts = array($_SESSION['s_system_currency_converter'] ?? '', $from_currency, $to_currency);
        $parts = array_map(function ($part) { return strtolower(preg_replace('/[^A-Za-z0-9-]/', '', (string) $part)); }, $parts);
        return DIR_TEMP . '/conversion-rate-' . implode('_', $parts) . '.failed';
    }

    // The currencies any domain, SSL, or hosting fee uses (whether or not an asset uses that fee yet, so the fee
    // comparisons can convert every fee) that a user has no conversion rate for. Hosting fees count once the database
    // has the hosting tables (see Hosting::isAvailable()). Domain investing's currencies (investingCurrencies()) count
    // too, each row marked with investing = 1 when no fee uses it, and for those a stored 0.0000 rate counts as missing.
    // A currency a fee uses follows the fee rules even when an asking price uses it too, so a 0.0000 rate the fee rules
    // save isn't looked up again on every page load.
    public function missingRates($user_id)
    {
        $hosting_fees = Hosting::isAvailable($this->deeb->cnxx) ? "
               UNION
               SELECT currency_id
               FROM hosting_fees" : '';
        $fee_currencies = "
               SELECT currency_id
               FROM fees
               UNION
               SELECT currency_id
               FROM ssl_fees" . $hosting_fees;
        $investing = $this->investingCurrencies();
        if ($investing === '') {
            $stmt = $this->deeb->cnxx->prepare("
                SELECT c.id, c.currency, 0 AS investing
                FROM currencies AS c
                WHERE c.id IN
                (" . $fee_currencies . "
                )
                  AND NOT EXISTS (
                    SELECT 1
                    FROM currency_conversions AS cc
                    WHERE cc.currency_id = c.id
                      AND cc.user_id = :user_id)");
        } else {
            $stmt = $this->deeb->cnxx->prepare("
                SELECT c.id, c.currency, IF(c.id IN (" . $fee_currencies . "
                ), 0, 1) AS investing
                FROM currencies AS c
                WHERE (c.id IN
                (" . $fee_currencies . "
                )
                  AND NOT EXISTS (
                    SELECT 1
                    FROM currency_conversions AS cc
                    WHERE cc.currency_id = c.id
                      AND cc.user_id = :user_id))
                   OR (c.id IN
                (" . $investing . "
                )
                  AND c.id NOT IN
                (" . $fee_currencies . "
                )
                  AND NOT EXISTS (
                    SELECT 1
                    FROM currency_conversions AS cc
                    WHERE cc.currency_id = c.id
                      AND cc.user_id = :investing_user_id
                      AND cc.`conversion` > 0))");
            $stmt->bindValue('investing_user_id', (int) $user_id, \PDO::PARAM_INT);
        }
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /*
     * Domain investing's currencies that no fee uses, as rows (id, currency), for updateRates() to refresh after the fee
     * currencies, each on its own
     */
    protected function investingOnlyCurrencies()
    {
        $investing = $this->investingCurrencies();
        if ($investing === '') return array();
        $hosting_fees = Hosting::isAvailable($this->deeb->cnxx) ? "
               UNION
               SELECT currency_id
               FROM hosting_fees" : '';
        return $this->deeb->cnxx->query("
            SELECT c.id, c.currency
            FROM currencies AS c
            WHERE c.id IN (" . $investing . "
            )
              AND c.id NOT IN
            (  SELECT currency_id
               FROM fees
               UNION
               SELECT currency_id
               FROM ssl_fees" . $hosting_fees . "
            )
            ORDER BY c.currency")->fetchAll();
    }

    /*
     * After a default currency change (Settings -> User Profile), inside its transaction: deletes every one of the user's
     * rates except the currencies in $kept_ids (the ones it just wrote), so no rate into the old currency is left behind.
     * A currency left without a rate shows "No rate" until ensureRates() or the update task fetches it again.
     */
    public function dropOtherRates($user_id, array $kept_ids)
    {
        $kept_ids = array_values(array_unique(array_map('intval', $kept_ids)));
        $sql = "
            DELETE FROM currency_conversions
            WHERE user_id = ?";
        if ($kept_ids) $sql .= "
              AND currency_id NOT IN (" . implode(', ', array_fill(0, count($kept_ids), '?')) . ")";
        $stmt = $this->deeb->cnxx->prepare($sql);
        $stmt->execute(array_merge(array((int) $user_id), $kept_ids));
        return $stmt->rowCount();
    }

    /*
     * Looks up and saves a rate for every currency in use. A rate that can't be fetched is skipped (counted in $skipped)
     * and the one saved before is kept. The lookups run under the overall time limit unless $budget is false, which
     * Maintenance -> Update Conversion Rates, the Task Scheduler's Run Now, and cron.php pass, since they're refreshes
     * run on purpose. The fee currencies' lookups and the investing currencies' share that one limit. $from_cron only
     * says where the converter setting is read from (see getConvRate()).
     */
    public function updateRates($default_currency, $user_id, $from_cron = false, $budget = true)
    {
        return $this->withBudget($budget, function () use ($default_currency, $user_id, $from_cron, $budget) {
            return $this->updateRatesWithin($default_currency, $user_id, $from_cron, $budget);
        });
    }

    // updateRates()' work, under its time limit (each withBudget() inside keeps to the sooner deadline it's given)
    protected function updateRatesWithin($default_currency, $user_id, $from_cron, $budget)
    {
        $result_message = '';
        $skipped = 0;
        $this->skipped = 0;
        $this->out_of_time = false;
        $result = $this->getActiveCurrencies();

        if ($result) {

            $rates = $this->withBudget($budget, function () use ($result, $default_currency, $from_cron) {
                $rates = array();
                foreach ($result as $row) {
                    $rates[] = $this->lookupOne($row, $default_currency, $from_cron);
                }
                return $rates;
            });

            $found = array();
            foreach ($result as $index => $row) {

                $conversion_rate = $rates[$index];

                // A failed lookup's rate (0, for example, which would zero every fee in the currency) isn't saved, and
                // the rate saved before is kept (a missing one is added by ensureRates() once a lookup works).
                if (!self::validRate($conversion_rate)) {

                    $log_message = 'Unable to get a conversion rate for a user currency, so it wasn\'t changed';
                    $log_extra = array('User ID' => $user_id, 'Currency' => $row->currency, 'Default Currency' =>
                        $default_currency);
                    $this->log->warning($log_message, $log_extra);
                    $skipped++;
                    continue;

                }

                $found[(int) $row->id] = $conversion_rate;

            }

            // Saved only while the user's default currency is still the one the rates were looked up in, and each one
            // that isn't saved counts as skipped (see writeInCurrency())
            if ($found) {
                $skipped += count($found) - $this->writeInCurrency($user_id, $default_currency, $found,
                    function ($currency_id, $conversion_rate) use ($user_id, $default_currency) {
                        $this->saveRate($conversion_rate, $currency_id, $user_id, $default_currency);
                    });
            }

            if ($skipped === 0) {

                $result_message = _('Conversion Rates updated.') . '<BR>';

            } else {

                $result_message = _('Some conversion rates couldn\'t be fetched, so they weren\'t changed.') . '<BR>';

            }

        }

        // Domain investing's currencies (viewing rates only), after the fee currencies, each on its own, so one the rate
        // service can't price is only skipped and logged. They're refreshed even when no fee uses any currency yet.
        $this->updateInvestingRates($default_currency, $user_id, $from_cron, $budget);

        $this->skipped = $skipped;

        return $result_message;
    }

    // updateRates()' refresh of domain investing's currencies that no fee uses (see investingOnlyCurrencies())
    protected function updateInvestingRates($default_currency, $user_id, $from_cron, $budget)
    {
        $rows = $this->investingOnlyCurrencies();
        if (!$rows) return;
        $found = $this->withBudget($budget, function () use ($rows, $default_currency, $user_id, $from_cron) {
            $found = array();
            foreach ($rows as $row) {
                $conversion_rate = $this->lookupOne($row, $default_currency, $from_cron);
                if (!self::storable($conversion_rate)) {
                    $log_message = 'Unable to get a conversion rate for a domain investing currency, so it wasn\'t changed';
                    $log_extra = array('User ID' => $user_id, 'Currency' => $row->currency, 'Default Currency' => $default_currency);
                    $this->log->warning($log_message, $log_extra);
                    continue;
                }
                $found[(int) $row->id] = $conversion_rate;
            }
            return $found;
        });
        if (!$found) return;
        $this->writeInCurrency($user_id, $default_currency, $found, function ($currency_id, $conversion_rate) use ($user_id) {
            $this->updateConversionRate($conversion_rate, $this->rateExists($currency_id, $user_id) ? '1' : '0', $currency_id, $user_id);
        });
    }

    /*
     * Saves $rates (currency id => rate, looked up into $default_currency) by calling $write_one with each currency id
     * and rate, in currency id order, only while the user's default currency is still $default_currency, and returns
     * how many it saved. The lookups take a while and hold no lock, so a refresh that started before a change on
     * Settings -> User Profile could otherwise write a rate into the old currency after the change had replaced them.
     *
     * Each rate is saved in a short transaction of its own, which first reads the user's settings row with a shared
     * lock, so a currency change waits for that save, or the save waits for the change and then sees the new currency
     * and saves nothing more (logged). As each transaction saves one rate, none holds one rate row while waiting for
     * another. When two saves add the same missing rate at once, the one whose insert clashes rolls back, letting go of
     * the lock the clash gave it, and saves that rate again, as an update, in a new transaction. It doesn't update the
     * row while holding that lock, where two clashing saves (or a clashing save and a fee page's) would each wait for
     * the other's lock and deadlock. A save that's still chosen as a deadlock's victim is tried again once the same way.
     *
     * Inside a caller's transaction (a fee page's), the settings row is read once, with a shared lock, and the rates are
     * saved in the caller's transaction. The fee page took that lock at its start (see lockUserCurrency()), before any
     * fee row, so a currency change on Settings -> User Profile or Administration -> Users waits for the fee page, or
     * the fee page waits for the change and then sees the new currency and saves nothing (logged). A locked read gives
     * the row as it's saved now, not the transaction's snapshot, so a change saved just before the fee page's lock is
     * seen too.
     */
    protected function writeInCurrency($user_id, $default_currency, array $rates, callable $write_one)
    {
        $pdo = $this->deeb->cnxx;
        ksort($rates);

        if ($pdo->inTransaction()) {
            if (!$this->stillInCurrency($user_id, $default_currency, $this->lockingReads())) {
                $this->logCurrencyChange($user_id, $default_currency);
                return 0;
            }
            foreach ($rates as $currency_id => $conversion_rate) {
                $write_one($currency_id, $conversion_rate);
            }
            return count($rates);
        }

        $saved = 0;
        foreach ($rates as $currency_id => $conversion_rate) {
            for ($attempt = 1; ; $attempt++) {
                $pdo->beginTransaction();
                $this->own_save = true;
                try {
                    if (!$this->stillInCurrency($user_id, $default_currency, $this->lockingReads())) {
                        $this->own_save = false;
                        $pdo->rollBack();
                        // After the rollback, since the log can be written to the database
                        $this->logCurrencyChange($user_id, $default_currency);
                        return $saved;
                    }
                    $write_one($currency_id, $conversion_rate);
                    $this->own_save = false;
                    $pdo->commit();
                    $saved++;
                    break;
                } catch (\Throwable $e) {
                    $this->own_save = false;
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $retry = $e instanceof \PDOException && (self::isDuplicateKey($e) || self::isDeadlock($e));
                    if (!$retry || $attempt >= 2) throw $e;
                }
            }
        }
        return $saved;
    }

    // Whether a statement was chosen as a deadlock's victim (MySQL and MariaDB's error 1213), which rolls its
    // transaction back
    protected static function isDeadlock(\PDOException $e)
    {
        $info = is_array($e->errorInfo) ? $e->errorInfo : array();
        return (string) $e->getCode() === '40001' && (int) ($info[1] ?? 0) === 1213;
    }

    /*
     * Takes a shared lock on the user's settings row for the rest of the caller's transaction, for a fee page to call
     * right after its fee-change lock and before it locks any other row, so it locks rows in the same order as a default
     * currency change (the settings row, then the fees), and the rates it saves through updateRates() can never land in
     * a currency the user has just left (see writeInCurrency()). Without it, a fee page that held its fee rows while it
     * read the settings row could deadlock with a Profile save, which holds the settings row while it waits for them.
     */
    public function lockUserCurrency($user_id)
    {
        if (!$this->lockingReads()) return;
        $this->stillInCurrency($user_id, '', true);
    }

    // Whether the user's default currency is still $default_currency (see writeInCurrency()), read with a shared lock
    // when $lock is true
    protected function stillInCurrency($user_id, $default_currency, $lock)
    {
        $stmt = $this->deeb->cnxx->prepare("
            SELECT default_currency
            FROM user_settings
            WHERE user_id = :user_id
            ORDER BY id
            LIMIT 1" . ($lock ? "
            LOCK IN SHARE MODE" : ""));
        $stmt->bindValue('user_id', (int) $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $current = $stmt->fetchColumn();
        $stmt->closeCursor();
        $this->currency_now = $current === false ? '' : (string) $current;
        return $current !== false && (string) $current === (string) $default_currency;
    }

    // Logs that rates looked up into $default_currency weren't saved, since the default currency changed (see
    // writeInCurrency())
    protected function logCurrencyChange($user_id, $default_currency)
    {
        $log_message = 'The default currency changed while conversion rates were being looked up, so they weren\'t saved';
        $log_extra = array('User ID' => $user_id, 'Looked Up In' => $default_currency, 'Default Currency Now' => $this->currency_now);
        $this->log->info($log_message, $log_extra);
    }

    // Whether the database has locking reads (SQLite, the unit tests' database, doesn't)
    protected function lockingReads()
    {
        return $this->deeb->cnxx->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite';
    }

    /*
     * Looks up a rate for every currency in use (the default currency itself is 1), with no lock held and nothing
     * written, for a caller that saves them later with writeRates() (Settings -> User Profile). Returns currency id =>
     * rate when every lookup worked (an empty array when no fee uses any currency, which is a complete batch), or false
     * when any lookup failed or wasn't sent, with $out_of_time set when the time limit was the reason.
     */
    public function lookupRates($default_currency, $from_cron = false, $budget = true)
    {
        $this->out_of_time = false;
        $result = $this->getActiveCurrencies();
        if (!$result) return array();

        return $this->withBudget($budget, function () use ($result, $default_currency, $from_cron) {
            $rates = array();
            foreach ($result as $row) {
                $conversion_rate = $this->lookupOne($row, $default_currency, $from_cron);
                if (!self::validRate($conversion_rate)) {
                    $log_message = 'Unable to get a conversion rate for a user currency, so the batch is incomplete';
                    $log_extra = array('Currency' => $row->currency, 'Default Currency' => $default_currency);
                    $this->log->warning($log_message, $log_extra);
                    return false;
                }
                $rates[(int) $row->id] = $conversion_rate;
            }
            return $rates;
        });
    }

    /*
     * The ids of the currencies any fee uses, read inside the caller's transaction with a locking read of each fee table
     * (fees, ssl_fees, and hosting_fees once the database has the hosting tables), so a fee added in another currency
     * waits until the caller commits. Each table gets its own query, never a UNION, where the locking clause wouldn't
     * reach the tables. Only ids that are in currencies are kept, as getActiveCurrencies() keeps them. Sorted.
     */
    public function lockedActiveCurrencyIds($pdo)
    {
        $tables = array('fees', 'ssl_fees');
        if (Hosting::isAvailable($pdo)) $tables[] = 'hosting_fees';

        $ids = array();
        foreach ($tables as $table) {
            $stmt = $pdo->query("
                SELECT DISTINCT currency_id
                FROM `" . $table . "`
                LOCK IN SHARE MODE");
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $currency_id) {
                $ids[(int) $currency_id] = true;
            }
        }
        if (!$ids) return array();

        $placeholders = array();
        foreach (array_keys($ids) as $index => $currency_id) {
            $placeholders[] = ':currency_id_' . $index;
        }
        $stmt = $pdo->prepare("
            SELECT id
            FROM currencies
            WHERE id IN (" . implode(', ', $placeholders) . ")
            LOCK IN SHARE MODE");
        foreach (array_keys($ids) as $index => $currency_id) {
            $stmt->bindValue('currency_id_' . $index, $currency_id, \PDO::PARAM_INT);
        }
        $stmt->execute();

        $existing = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        sort($existing);
        return $existing;
    }

    // Saves each rate in $rates (currency id => rate, as lookupRates() gives them) for the user, adding or updating
    // its row, with no lookups. A rate that isn't usable is logged and left out.
    public function writeRates($user_id, array $rates)
    {
        foreach ($rates as $currency_id => $conversion_rate) {

            if (!self::validRate($conversion_rate)) {

                $log_message = 'A conversion rate that isn\'t usable was left out';
                $log_extra = array('User ID' => $user_id, 'Currency ID' => $currency_id);
                $this->log->warning($log_message, $log_extra);
                continue;

            }

            $this->saveRate($conversion_rate, (int) $currency_id, $user_id, '');

        }
    }

    // One currency's lookup in a batch: 1 for the default currency, otherwise getConvRate()'s answer. A lookup that
    // wasn't sent, or was sent and ran out of time, marks the batch as out of time.
    protected function lookupOne($row, $default_currency, $from_cron)
    {
        if ($row->currency == $default_currency) return 1;

        $this->last_timed_out = false;
        $conversion_rate = $this->getConvRate($row->currency, $default_currency, $from_cron);
        if ($conversion_rate === CurrencyRate::NOT_SENT || $this->last_timed_out) $this->out_of_time = true;

        return $conversion_rate;
    }

    // Saves one rate for the user, updating the row they have for the currency or adding one
    protected function saveRate($conversion_rate, $currency_id, $user_id, $default_currency)
    {
        $stmt = $this->deeb->cnxx->prepare("
            SELECT id
            FROM currency_conversions
            WHERE currency_id = :currency_id
              AND user_id = :user_id");
        $stmt->bindValue('currency_id', $currency_id, \PDO::PARAM_INT);
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->execute();

        $result_conversion = $stmt->fetchAll();

        if (!$result_conversion) {

            $is_existing = '0';
            $log_message = 'Unable to retrieve user currency';
            $log_extra = array('User ID' => $user_id, 'Currency ID' => $currency_id, 'Default Currency' =>
                $default_currency, 'Conversion Rate' => $conversion_rate);
            $this->log->critical($log_message, $log_extra);

        } else {

            $is_existing = '1';

        }

        $this->updateConversionRate($conversion_rate, $is_existing, $currency_id, $user_id);
    }

    // The currencies any domain, SSL, or hosting fee uses, whether or not an asset uses that fee yet, so the rates the
    // fee comparisons need are refreshed with the rest (hosting fees once the database has the hosting tables)
    public function getActiveCurrencies()
    {
        $hosting_fees = Hosting::isAvailable($this->deeb->cnxx) ? "
               UNION
               SELECT c.id, c.currency
               FROM currencies AS c, hosting_fees AS f
               WHERE c.id = f.currency_id
               GROUP BY c.currency" : '';
        $result = $this->deeb->cnxx->query("
            SELECT id, currency
            FROM
            (  SELECT c.id, c.currency
               FROM currencies AS c, fees AS f
               WHERE c.id = f.currency_id
               GROUP BY c.currency
               UNION
               SELECT c.id, c.currency
               FROM currencies AS c, ssl_fees AS f
               WHERE c.id = f.currency_id
               GROUP BY c.currency" . $hosting_fees . "
            ) AS temp
            GROUP BY currency")->fetchAll();

        if (!$result) {

            $log_message = 'Unable to retrieve active currencies';
            $this->log->critical($log_message);
            return false;

        } else {

            return $result;

        }
    }

    public function updateConversionRate($conversion_rate, $is_existing, $currency_id, $user_id)
    {
        $pdo = $this->deeb->cnxx;

        if ($is_existing == '1') {

            $stmt = $pdo->prepare("
                UPDATE currency_conversions
                SET `conversion` = :conversion_rate,
                    update_time = :update_time
                WHERE currency_id = :currency_id
                  AND user_id = :user_id");
            $stmt->bindValue('conversion_rate', strval($conversion_rate), \PDO::PARAM_STR);
            $bind_timestamp = $this->time->stamp();
            $stmt->bindValue('update_time', $bind_timestamp, \PDO::PARAM_STR);
            $stmt->bindValue('currency_id', $currency_id, \PDO::PARAM_INT);
            $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
            $stmt->execute();

            $log_message = 'Conversion rate updated';
            $log_extra = array('User ID' => $user_id, 'Currency ID' => $currency_id, 'Conversion Rate' => $conversion_rate, 'Update Time' => $this->time->stamp());
            $this->log->info($log_message, $log_extra);

        } else {

            $stmt = $pdo->prepare("
                INSERT INTO currency_conversions
                (currency_id, user_id, `conversion`, insert_time)
                VALUES
                (:currency_id, :user_id, :conversion_rate, :update_time)");
            $stmt->bindValue('currency_id', $currency_id, \PDO::PARAM_INT);
            $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
            $stmt->bindValue('conversion_rate', strval($conversion_rate), \PDO::PARAM_STR);
            $bind_timestamp = $this->time->stamp();
            $stmt->bindValue('update_time', $bind_timestamp, \PDO::PARAM_STR);

            /*
             * A page load's ensureRates() and the Task Scheduler's updateRates() can both find the same rate missing
             * and insert it. The table's unique key on user and currency (user_currency) stops the second insert, which
             * then updates the row the first one added, rather than failing and, for the scheduled task, stopping the
             * rest of its run. Any other error (another integrity rule included), or a clash with no row to update, is
             * passed on as before.
             */
            try {
                $stmt->execute();
            } catch (\PDOException $e) {
                // In writeInCurrency()'s own transaction, the clash is passed on, and the save is tried again
                if ($this->own_save || !self::isDuplicateKey($e) || !$this->rateExists($currency_id, $user_id, true)) throw $e;
                $this->updateConversionRate($conversion_rate, '1', $currency_id, $user_id);
                return;
            }

            $log_message = 'Conversion rate inserted';
            $log_extra = array('User ID' => $user_id, 'Currency ID' => $currency_id, 'Conversion Rate' => $conversion_rate, 'Update Time' => $this->time->stamp());
            $this->log->info($log_message, $log_extra);

        }
    }

    // Whether a failed insert broke a unique key (MySQL and MariaDB's error 1062, or SQLite's UNIQUE constraint), and
    // not some other integrity rule
    protected static function isDuplicateKey(\PDOException $e)
    {
        $info = is_array($e->errorInfo) ? $e->errorInfo : array();
        $code = (int) ($info[1] ?? 0);
        return (string) $e->getCode() === '23000'
            && ($code === 1062 || ($code === 19 && strpos((string) ($info[2] ?? ''), 'UNIQUE constraint failed') === 0));
    }

    /*
     * Whether the user has a rate saved for the currency (by its id), for a rate's save and a clashing insert. $current
     * reads the latest saved rows (a locking read) rather than the transaction's snapshot, so inside a transaction a
     * clashing insert finds the row another session added after the snapshot was taken.
     */
    protected function rateExists($currency_id, $user_id, $current = false)
    {
        $stmt = $this->deeb->cnxx->prepare("
            SELECT COUNT(*)
            FROM currency_conversions
            WHERE currency_id = :currency_id
              AND user_id = :user_id" . ($current && $this->lockingReads() ? "
            LOCK IN SHARE MODE" : ""));
        $stmt->bindValue('currency_id', $currency_id, \PDO::PARAM_INT);
        $stmt->bindValue('user_id', $user_id, \PDO::PARAM_INT);
        $stmt->execute();
        $exists = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();
        return $exists;
    }

    public function getConvRate($from_currency, $to_currency, $from_cron = false)
    {
        if ($from_cron === false) {

            $converter_source = $_SESSION['s_system_currency_converter'];

        } elseif ($from_cron === true) {

            $converter_source = $this->deeb->cnxx->query("
                SELECT `currency_converter`
                FROM `settings`")->fetchColumn();

        }

        $api_key = '';
        $currency = $this->currencyRate($converter_source, $api_key);

        // A lookup that throws (on an answer in an unexpected shape, for example) is handled like any other failed one.
        try {

            $conversion_rate = $currency->getConvRate($from_currency, $to_currency);
            $this->last_timed_out = $currency->timed_out;
            return $conversion_rate;

        } catch (\Throwable $e) {

            $log_message = 'Conversion rate lookup failed';
            $log_extra = array('From Currency' => $from_currency, 'To Currency' => $to_currency, 'Error' => $e->getMessage());
            $this->log->warning($log_message, $log_extra);
            return false;

        }
    }

    // The lookup for one rate (a seam the tests replace)
    protected function currencyRate($converter_source, $api_key)
    {
        return new CurrencyRate($converter_source, $api_key);
    }

} //@formatter:on
