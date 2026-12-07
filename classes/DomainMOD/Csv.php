<?php
/**
 * /classes/DomainMOD/Csv.php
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

class Csv
{
    const COLUMNS = 64; // the number of columns in the CSV Import Template before 5.01.0
    /*
     * The template's width from 5.01.0: the 64 columns followed by fifteen for domain investing, in this order (see
     * importInvesting()). A file may use either width, and every row has one of the two.
     */
    const WIDE_COLUMNS = 79;
    const INVESTING_COLUMNS = array('for_sale', 'asking_price', 'min_offer', 'sale_listing_currency', 'listed_on',
        'purchase_price', 'purchase_currency', 'purchase_date', 'acquisition_method', 'purchase_years', 'purchase_marketplace',
        'sale_price', 'sale_currency', 'sale_date', 'sale_marketplace');

    public $assets;
    public $conversion;
    public $deeb;
    public $domainadd;
    public $log;
    public $maint;
    public $time;
    public $user;

    // Domains in the file that weren't imported because they aren't valid domain names
    public $invalid_domains = array();
    // Names skipped because they're stored as subdomains (see Subdomains), and added names that look like subdomains of
    // a stored domain (name => parent name)
    public $subdomain_names = array();
    public $look_like_subdomains = array();
    // The for-sale and Profit and Loss parts of rows that were skipped, each with its domain and why (the domain itself
    // was still imported)
    public $investing_notes = array();
    // Whether parse() stopped because the hostname lock was busy (see Subdomains)
    public $busy = false;

    // The first rows in the file (counted like a spreadsheet, so the header is row 1) that don't have the template's
    // columns, and how many such rows there are in all.
    public $invalid_rows = array();
    public $invalid_row_count = 0;
    // The first row (counted the same way) whose credential starts with SecretBox's prefix, which is refused so a new
    // import can't be mistaken for a sealed value, or 0
    public $encrypted_row = 0;
    // Why nothing was imported when a credential couldn't be stored (see CredentialWriter), or ''
    public $credential_error = '';
    // The template's credential columns: the registrar account's password, Account ID, API key, and API secret
    const CREDENTIAL_COLUMNS = array(26, 27, 32, 33);

    public function __construct()
    {
        $this->assets = new Assets();
        $this->conversion = new Conversion();
        $this->deeb = Database::getInstance();
        $this->domainadd = new DomainAdd();
        $this->log = new Log('class.csv');
        $this->maint = new Maintenance();
        $this->time = new Time();
        $this->user = new User();
    }

    /*
     * Imports the file, and returns whether it did. Nothing is imported if any row has a different number of columns
     * from the template, since the values would land in the wrong fields ($invalid_rows lists the first of them).
     */
    public function parse($filename, $user_id)
    {
        if (!$this->checkColumns($filename)) return false;
        if (!$this->checkCredentials($filename)) return false;

        // Whether the hosting tables are there, and whether domains still has its old hosting_id column, asked before the
        // transaction (Domain::addDomain() reads the cached answers), so their plain reads never open the transaction's
        // snapshot before the import's locking reads
        Hosting::legacyDomainColumn($this->deeb->cnxx);

        // The fifteen domain investing columns are imported only while the Profit and Loss part is there, with the rates
        // their rows need fetched in one pass here, before the transaction and its locks (see investingRates())
        $investing = DomainLedger::isAvailable($this->deeb->cnxx);
        // (without it, the database version decides what the skipped rows' note says: repair the table, or upgrade first)
        $investing_table = !$investing && version_compare((string) $this->deeb->cnxx->query("
            SELECT db_version
            FROM settings")->fetchColumn(), DomainInvesting::AVAILABLE_FROM, '>=');
        $investing_booked = $investing ? DomainLedger::defaultCurrency($this->deeb->cnxx, $user_id) : array(0, '');
        $investing_rates = $investing ? $this->investingRates($filename, $investing_booked[1]) : array();
        $investing_marketplaces = $investing ? $this->marketplacesByName() : array();

        // From the 5.0.0 update, the import holds the hostname lock until after its commit, so a subdomain with one of
        // its names can't be saved in between (see Subdomains). Without it, nothing is imported.
        $subdomains_on = Subdomains::isAvailable($this->deeb->cnxx);
        if ($subdomains_on && !Subdomains::lockHostnames($this->deeb->cnxx)) {
            $this->busy = true;
            return false;
        }

        // REPEATABLE READ, so the locking reads' next-key locks hold even on a server whose default is READ COMMITTED
        $this->deeb->cnxx->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
        $this->deeb->cnxx->beginTransaction();

        /*
         * The import is one Change History action, in this transaction: a create row for each new domain (its snapshot
         * taken at the end, after the fee recalculation), and a cost row for each domain already there whose cost the
         * recalculation after the loop changes. The existing domains' costs are captured first, before any fee or
         * domain is added, so a fee the import creates under a deleted fee's old id reads as "no prior currency".
         */
        $history_op = (new ChangeHistory($this->deeb->cnxx))->start(ChangeHistory::SOURCE_CSV_IMPORT, $user_id);
        // One fee change at a time (the import adds fees, and the fee pages take the same lock first)
        $history_op->holdNamedLock('domainmod_fee_changes_' . substr(md5(DB_NAME), 0, 12));
        // The settings lock, after the action's start and the fee lock and before any other row, for the accounts whose
        // credentials the import seals (see KeyState)
        $this->domainadd->credential_writer = KeyState::writer($this->deeb->cnxx);
        $history_costs = $history_op->captureCosts('domain');
        $this->domainadd->domain->history_op = $history_op;

        // The marketplaces the investing columns can name, locked (LOCK IN SHARE MODE) so none can be deleted before the
        // commit, with the names read again from the locked rows (see marketplacesByName())
        if ($investing && $investing_marketplaces) {
            $investing_marketplaces = $this->marketplacesByName(DomainInvesting::lockMarketplaces($this->deeb->cnxx,
                array_values($investing_marketplaces)));
        }

        $user_currency = $this->user->getDefaultCurrency($user_id);

        $handle = fopen($filename, "r");
        $count = 0;

        // Standard CSV (RFC 4180), as Export writes it: quotes are escaped by doubling them, with no backslash escape
        // character.
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {

            if ($count !== 0 && !$this->isBlankRow($row)) {

                $creation_type = 'CSV Importer';

                $domain = $row[0];
                $expiry = $row[1];
                // Function and Notes are stored HTML-escaped, as the add and edit forms store them (see storedText())
                $function = $this->storedText($row[2]);
                $auto_renewal = $row[3];
                $privacy = $row[4];
                $status = $row[5];
                $registration_fee = $row[6];
                $renewal_fee = $row[7];
                $transfer_fee = $row[8];
                $privacy_fee = $row[9];
                $misc_fee = $row[10];
                $fee_currency = $row[11];
                $domain_notes = $this->storedText($row[12]);
                /*
                 * The category, registrar, owner, account, IP address, and DNS profile columns are HTML-escaped too, as
                 * their asset forms store them, so an existing asset is matched by its stored value ("R&D" finds the
                 * "R&amp;D" the Categories form saved) instead of being added again. So are the credentials (the
                 * password, Account ID, API key, and API secret), as the Add and Edit Registrar Account forms store them
                 * before they're sealed, since the registrar API code decodes them when it uses them: stored as they
                 * came, a password with "&amp;" in it reached the registrar as "&".
                 */
                $category = $this->storedText($row[13]);
                $stakeholder = $this->storedText($row[14]);
                $category_notes = $this->storedText($row[15]);
                // Columns 16 to 18 (the hosting provider, its URL, and its notes) are still accepted, so older files
                // import, but they're ignored: domains no longer name a hosting provider (they can be given a hosting
                // service afterwards), so no provider is created
                $registrar = $this->storedText($row[19]);
                $registrar_url = $this->storedText($row[20]);
                $registrar_notes = $this->storedText($row[21]);
                $registrar_account_owner = $this->storedText($row[22]);
                $registrar_account_owner_notes = $this->storedText($row[23]);
                $registrar_account_email_address = $this->storedText($row[24]);
                $registrar_username = $this->storedText($row[25]);
                $registrar_password = $this->storedCredential($row[26]);
                $registrar_account_id = $this->storedCredential($row[27]);
                $registrar_reseller = $row[28];
                $registrar_reseller_id = $this->storedText($row[29]);
                $registrar_account_notes = $this->storedText($row[30]);
                $api_app_name = $this->storedText($row[31]);
                $api_key = $this->storedCredential($row[32]);
                $api_secret = $this->storedCredential($row[33]);
                $api_ip_address_name = $this->storedText($row[34]);
                $api_ip_address = $this->storedText($row[35]);
                $api_ip_address_rdns = $this->storedText($row[36]);
                $api_ip_address_notes = $this->storedText($row[37]);
                $domain_ip_address_name = $this->storedText($row[38]);
                $domain_ip_address = $this->storedText($row[39]);
                $domain_ip_address_rdns = $this->storedText($row[40]);
                $domain_ip_address_notes = $this->storedText($row[41]);
                $dns_server_name = $this->storedText($row[42]);
                $dns_server_1 = $this->storedText($row[43]);
                $dns_server_2 = $this->storedText($row[44]);
                $dns_server_3 = $this->storedText($row[45]);
                $dns_server_4 = $this->storedText($row[46]);
                $dns_server_5 = $this->storedText($row[47]);
                $dns_server_6 = $this->storedText($row[48]);
                $dns_server_7 = $this->storedText($row[49]);
                $dns_server_8 = $this->storedText($row[50]);
                $dns_server_9 = $this->storedText($row[51]);
                $dns_server_10 = $this->storedText($row[52]);
                $dns_notes = $this->storedText($row[53]);
                $dns_ip_1 = $this->storedText($row[54]);
                $dns_ip_2 = $this->storedText($row[55]);
                $dns_ip_3 = $this->storedText($row[56]);
                $dns_ip_4 = $this->storedText($row[57]);
                $dns_ip_5 = $this->storedText($row[58]);
                $dns_ip_6 = $this->storedText($row[59]);
                $dns_ip_7 = $this->storedText($row[60]);
                $dns_ip_8 = $this->storedText($row[61]);
                $dns_ip_9 = $this->storedText($row[62]);
                $dns_ip_10 = $this->storedText($row[63]);

                // the stored form first (example.com. and xn--mnchen-3ya.de are valid), then the format check
                $domain = Domain::normalizeOrKeep($domain);
                if (!$this->domainadd->domain->checkFormat($domain)) {
                    $this->invalid_domains[] = trim((string) $domain);
                    $count++;
                    continue;
                }
                if ($subdomains_on && Subdomains::storedNames($this->deeb->cnxx, array($domain))) {
                    $this->subdomain_names[] = $domain;
                    $count++;
                    continue;
                }
                // Against the domains stored before this name, and listed only once it's really added
                $parent = $subdomains_on ? Subdomains::bestParent($this->deeb->cnxx, $domain) : null;

                try {
                    $added = $this->domainadd->addDomainFull($user_id, $creation_type, $domain, $expiry, $function,
                        $auto_renewal, $privacy, $status, $registration_fee, $renewal_fee, $transfer_fee, $privacy_fee,
                        $misc_fee, $fee_currency, $domain_notes, $category, $stakeholder, $category_notes, $registrar,
                        $registrar_url, $registrar_notes, $registrar_account_owner, $registrar_account_owner_notes,
                        $registrar_account_email_address, $registrar_username, $registrar_password, $registrar_account_id,
                        $registrar_reseller, $registrar_reseller_id, $registrar_account_notes, $api_app_name, $api_key,
                        $api_secret, $api_ip_address_name, $api_ip_address, $api_ip_address_rdns, $api_ip_address_notes,
                        $domain_ip_address_name, $domain_ip_address, $domain_ip_address_rdns, $domain_ip_address_notes,
                        $dns_server_name, $dns_server_1, $dns_server_2, $dns_server_3, $dns_server_4, $dns_server_5,
                        $dns_server_6, $dns_server_7, $dns_server_8, $dns_server_9, $dns_server_10, $dns_notes, $dns_ip_1,
                        $dns_ip_2, $dns_ip_3, $dns_ip_4, $dns_ip_5, $dns_ip_6, $dns_ip_7, $dns_ip_8, $dns_ip_9, $dns_ip_10);
                } catch (CredentialSaveException $e) {
                    // A credential that couldn't be stored: nothing is imported
                    if ($this->deeb->cnxx->InTransaction()) $this->deeb->cnxx->rollBack();
                    $this->domainadd->domain->history_op = null;
                    $this->domainadd->credential_writer = null;
                    if ($subdomains_on) Subdomains::unlockHostnames($this->deeb->cnxx);
                    fclose($handle);
                    $this->credential_error = $e->getMessage();
                    return false;
                }
                if ($added !== false && $parent) $this->look_like_subdomains[$domain] = $parent['name'];
                // The row's own listings, Purchase, and Sale, only for a domain it really added (a skipped duplicate never
                // gains another row's details)
                if ($added !== false && $investing && count($row) === self::WIDE_COLUMNS) {
                    $this->importInvesting($history_op, (int) $added, $domain, array_slice($row, self::COLUMNS),
                        $row[11], $user_id, $investing_booked, $investing_rates, $investing_marketplaces);
                } elseif ($added !== false && count($row) === self::WIDE_COLUMNS
                    && implode('', array_map('trim', array_slice($row, self::COLUMNS))) !== '') {
                    // Filled-in investing columns that can't be saved are reported, never dropped without a word
                    $this->investingNote($domain, $investing_table
                        ? _("Its for-sale, Purchase, and Sale columns weren't imported, because the marketplace or Profit and Loss tables need repair.")
                        : _("Its for-sale, Purchase, and Sale columns weren't imported, because the database needs to be upgraded first."));
                }

            }

            $count++;

        }

        $this->maint->updateDomainFees();
        $history_op->compareCosts($history_costs);
        $this->domainadd->domain->history_op = null;
        $this->domainadd->credential_writer = null;

        $this->maint->updateSegments();

        $_SESSION['s_has_registrar'] = 1;
        $_SESSION['s_has_registrar_account'] = 1;
        $_SESSION['s_has_domain'] = 1;

        $history_op->finish();

        if ($this->deeb->cnxx->InTransaction()) $this->deeb->cnxx->commit();
        if ($subdomains_on) Subdomains::unlockHostnames($this->deeb->cnxx);
        // The action goes now, letting go of the fee lock it holds (see ChangeHistoryOperation::__destruct())
        unset($history_op);

        /*
         * The rates for the fees' currencies, looked up after the commit, with none of the import's locks held, since
         * each lookup is a network request. A currency the import started using has no rate until one is fetched (it
         * shows "No rate", and the cost reports leave it out, until ensureRates() or the update task fetches it),
         * rather than a made-up rate of 1. Conversion::updateRates() saves them only while the user's default currency
         * is still $user_currency. The import is saved by then, so a refresh that fails is logged, and the rates are
         * fetched on a later page load or by the update task, rather than the import being reported as failed.
         */
        try {
            $this->conversion->updateRates($user_currency, $user_id);
        } catch (\Throwable $e) {
            try {
                $this->log->error('Unable to update the conversion rates after a CSV import', array('Error' => $e->getMessage()));
            } catch (\Throwable $log_error) {
                // The log is written to the database, which may be what failed
            }
        }

        return true;
    }

    /*
     * A text column from the file (a domain's Function or Notes, or an asset's name, notes, or other details),
     * HTML-escaped as the add and edit forms store it (see Sanitize::text()), so the lists, the edit forms, and exports,
     * which all decode it, show what the file had, and an asset is matched by the value its form stored. Stored as it
     * came, a file's "R&amp;D" read back as "R&D", and a file's "R&D" didn't match the "R&amp;D" a form saved. A byte
     * that isn't UTF-8 (in a file saved as Windows-1252, say) becomes U+FFFD, as DwDisplay::escape() does, rather than
     * emptying the whole field, as Sanitize::text() would.
     */
    public function storedText($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /*
     * A credential from the file (a password, Account ID, API key, or API secret), HTML-escaped as the Add and Edit
     * Registrar Account forms store it (see Sanitize::text()), since the registrar API code decodes it when it uses it
     * (see Api): stored as it came, a password with "&amp;" in it reached the registrar as "&". Every other byte is kept
     * as it is, even one that isn't UTF-8, which storedText() would replace, so a credential reaches the registrar as
     * the file had it. For UTF-8 text, the result is what Sanitize::text() gives.
     */
    public function storedCredential($value)
    {
        return strtr((string) $value, array('&' => '&amp;', '"' => '&quot;', "'" => '&#039;', '<' => '&lt;', '>' => '&gt;'));
    }

    /*
     * Whether no row's credential starts with SecretBox's prefix, read from the file as it is: a credential that starts
     * with it is a sealed value copied from a database or a backup, which can't be used as a credential, so the first
     * such row is named instead ($encrypted_row). Blank lines are skipped.
     */
    public function checkCredentials($filename)
    {
        $handle = fopen($filename, "r");
        if ($handle === false) return true;
        $row_number = 0;
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $row_number++;
            if ($row_number === 1 || $this->isBlankRow($row)) continue;
            foreach (self::CREDENTIAL_COLUMNS as $column) {
                if (SecretBox::isSealed((string) ($row[$column] ?? ''))) {
                    fclose($handle);
                    $this->encrypted_row = $row_number;
                    return false;
                }
            }
        }
        fclose($handle);
        return true;
    }

    // Whether every row in the file, the header included, has the template's number of columns. Blank lines are skipped.
    public function checkColumns($filename)
    {
        $this->invalid_rows = array();
        $this->invalid_row_count = 0;

        $handle = fopen($filename, "r");
        $row_number = 0;

        // Read the same way as parse().
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {

            $row_number++;
            if ($this->isBlankRow($row)) continue;
            if (count($row) === self::COLUMNS || count($row) === self::WIDE_COLUMNS) continue;

            // Only the first few are kept, since a large file could have millions.
            $this->invalid_row_count++;
            if (count($this->invalid_rows) < 10) $this->invalid_rows[] = $row_number;

        }

        fclose($handle);

        return $this->invalid_row_count === 0;
    }

    /*
     * The rates the domain investing columns need, fetched before the import's transaction (each is a network request),
     * from each wide row's purchase and sale currencies (the fee currency when blank) into the user's currency $booked_code,
     * as array(currency code => rate or null)
     */
    public function investingRates($filename, $booked_code)
    {
        $codes = array();
        $handle = fopen($filename, "r");
        if ($handle === false) return array();
        $row_number = 0;
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $row_number++;
            if ($row_number === 1 || $this->isBlankRow($row) || count($row) !== self::WIDE_COLUMNS) continue;
            $columns = array_combine(self::INVESTING_COLUMNS, array_slice($row, self::COLUMNS));
            foreach (array('purchase', 'sale') as $part) {
                if (trim((string) $columns[$part . '_price']) === '') continue;
                $code = strtoupper(trim((string) $columns[$part . '_currency']));
                if ($code === '') $code = self::feeCurrencyCode($row[11]);
                $codes[$code] = true;
            }
        }
        fclose($handle);
        // Only the codes of currencies DomainMOD has (any other skips its part of the row), so nothing else is sent to
        // the rate provider
        $known = array();
        $known_codes = $this->deeb->cnxx->query("
            SELECT currency
            FROM currencies")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($known_codes as $known_code) $known[strtoupper((string) $known_code)] = true;
        $codes = array_intersect_key($codes, $known);
        // The lookups share one time limit (see DomainLedger::withRateBudget()), so a provider that stops answering can't
        // hold the import: a code it doesn't reach has no rate, as a failed lookup has
        return DomainLedger::withRateBudget(function () use ($codes, $booked_code) {
            $rates = array();
            foreach (array_keys($codes) as $code) {
                $rates[$code] = $code === (string) $booked_code ? '1' : DomainLedger::fetchRate($code, (string) $booked_code);
            }
            return $rates;
        });
    }

    // The marketplaces by name, ignoring case (names are unique that way), as array(lowercase name => id), from $rows (id =>
    // name) or every marketplace
    public function marketplacesByName(?array $rows = null)
    {
        $names = array();
        foreach ($rows ?? DomainInvesting::marketplaces($this->deeb->cnxx) as $id => $name) {
            $names[mb_strtolower(trim(htmlspecialchars_decode((string) $name, ENT_QUOTES)), 'UTF-8')] = (int) $id;
        }
        return $names;
    }

    // A row's fee currency as the import uses it: its code, or USD when it's blank, as DomainAdd does
    public static function feeCurrencyCode($fee_currency)
    {
        $code = strtoupper(trim((string) $fee_currency));
        return $code === '' ? 'USD' : $code;
    }

    // A note for a skipped part of a row (the domain itself was imported)
    protected function investingNote($domain, $message)
    {
        $this->investing_notes[] = array((string) $domain, (string) $message);
    }

    /*
     * A new domain's for-sale details, listings, Purchase, and Sale from its row's fifteen investing columns ($columns,
     * in INVESTING_COLUMNS' order), in the import's transaction and Change History action (section 6.6 of the plan).
     * Each part that can't be saved is skipped and noted ($investing_notes), never stopping the rest.
     */
    public function importInvesting(ChangeHistoryOperation $history_op, $domain_id, $domain, array $columns, $fee_currency,
                                    $user_id, array $booked, array $rates, array $marketplaces)
    {
        $pdo = $this->deeb->cnxx;
        $c = array_combine(self::INVESTING_COLUMNS, array_map(function ($value) {
            return trim((string) $value);
        }, $columns));
        $today = $this->time->userToday();
        $timestamp = $this->time->stamp();
        $stmt = $pdo->prepare("
            SELECT active
            FROM domains
            WHERE id = :domain_id");
        $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
        $stmt->execute();
        $active = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        $fee_code = self::feeCurrencyCode($fee_currency);
        $currency_of = function ($code) use ($pdo, $fee_code) {
            $code = strtoupper($code === '' ? $fee_code : $code);
            return array($code, (int) DomainInvesting::currencyId($pdo, $code));
        };
        $marketplace_of = function ($name) use ($marketplaces) {
            $key = mb_strtolower(trim($name), 'UTF-8');
            return $key === '' ? 0 : ($marketplaces[$key] ?? -1);
        };

        // For sale: yes or no (blank is no, and Sold or Expired is always no), the prices, their currency, and the listings
        $for_sale = in_array(strtolower($c['for_sale']), array('yes', '1', 'y', 'true'), true) && !DomainInvesting::isClosedStatus($active) ? 1 : 0;
        list($asking_error, $asking) = DomainInvesting::parsePrice($c['asking_price']);
        list($min_error, $min) = DomainInvesting::parsePrice($c['min_offer']);
        list(, $sale_listing_currency_id) = $currency_of($c['sale_listing_currency']);
        if ($asking_error !== '' || $min_error !== '') {
            $this->investingNote($domain, _("Its for-sale prices weren't valid amounts, so they weren't saved."));
            $asking = $min = '0.00';
        } elseif (DomainInvesting::priceOrderError($asking, $min) !== '') {
            // The domain forms' rule (see DomainInvesting::priceOrderError())
            $this->investingNote($domain, _("Its Minimum Offer was more than its Asking Price, so its prices weren't saved."));
            $asking = $min = '0.00';
        }
        $priced = !DomainInvesting::isZero($asking) || !DomainInvesting::isZero($min);
        if ($priced && $sale_listing_currency_id === 0) {
            $this->investingNote($domain, _("Its sale listing currency wasn't found, so its prices weren't saved."));
            $asking = $min = '0.00';
            $priced = false;
        }
        $listings = array();
        foreach ($c['listed_on'] === '' ? array() : explode('|', $c['listed_on']) as $name) {
            $marketplace_id = $marketplace_of($name);
            if ($marketplace_id > 0) {
                $listings[$marketplace_id] = '';
            } elseif (trim($name) !== '') {
                /* TRANSLATORS: %s is a marketplace name from the file. */
                $this->investingNote($domain, sprintf(_('The marketplace %s wasn\'t found, so that listing was skipped.'), trim($name)));
            }
        }
        if ($for_sale === 1 || $priced || $listings) {
            $stmt = $pdo->prepare("
                UPDATE domains
                SET for_sale = :for_sale,
                    for_sale_date = :for_sale_date,
                    asking_price = :asking_price,
                    min_offer = :min_offer,
                    sale_currency_id = :sale_currency_id
                WHERE id = :domain_id");
            $stmt->bindValue('for_sale', $for_sale, \PDO::PARAM_INT);
            $stmt->bindValue('for_sale_date', $for_sale === 1 ? $today : DomainInvesting::NOT_SET, \PDO::PARAM_STR);
            $stmt->bindValue('asking_price', $asking, \PDO::PARAM_STR);
            $stmt->bindValue('min_offer', $min, \PDO::PARAM_STR);
            $stmt->bindValue('sale_currency_id', $priced ? $sale_listing_currency_id : 0, \PDO::PARAM_INT);
            $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
            $stmt->execute();
            if ($listings) DomainInvesting::writeListings($pdo, (int) $domain_id, array(), $listings, $timestamp);
        }

        // The Purchase and the Sale, each only when its price is filled in
        $book = function ($part, $type, array $extra) use ($pdo, $history_op, $domain_id, $domain, $c, $currency_of, $marketplace_of,
            $booked, $rates, $user_id, $today, $timestamp) {
            if ($c[$part . '_price'] === '') return null;
            $label = $part === 'purchase' ? _('Its purchase') : _('Its sale');
            list($error, $amount) = DomainLedger::parseAmount($c[$part . '_price']);
            if ($error !== '') {
                /* TRANSLATORS: %1$s is "Its purchase" or "Its sale", and %2$s why it was skipped. */
                $this->investingNote($domain, sprintf(_('%1$s was skipped: %2$s'), $label, $error));
                return null;
            }
            list($code, $currency_id) = $currency_of($c[$part . '_currency']);
            if ($currency_id === 0) {
                $this->investingNote($domain, sprintf(_('%1$s was skipped: %2$s'), $label, _("Its currency wasn't found.")));
                return null;
            }
            $date = $c[$part . '_date'] === '' ? $today : $c[$part . '_date'];
            if (!DomainLedger::dateInRange($date, $today)) {
                /* TRANSLATORS: %1$s is the earliest date that can be saved, 1985-01-01, and %2$s is today's date. */
                $this->investingNote($domain, sprintf(_('%1$s was skipped: %2$s'), $label,
                    sprintf(_('Enter a date from %1$s to %2$s, as YYYY-MM-DD.'), DomainLedger::EARLIEST_DATE, $today)));
                return null;
            }
            if (isset($extra['not_before']) && strcmp($date, $extra['not_before']) < 0) {
                $this->investingNote($domain, sprintf(_('%1$s was skipped: %2$s'), $label, _("Its date is before the domain's purchase.")));
                return null;
            }
            $marketplace_id = $marketplace_of($c[$part . '_marketplace']);
            if ($marketplace_id < 0) {
                /* TRANSLATORS: %s is a marketplace name from the file. */
                $this->investingNote($domain, sprintf(_('The marketplace %s wasn\'t found, so it was left out.'), $c[$part . '_marketplace']));
                $marketplace_id = 0;
            }
            if ((int) $currency_id === (int) $booked[0]) {
                $booked_amount = $amount;
            } else {
                $booked_amount = DomainLedger::bookedFromRate($pdo, $amount, $rates[$code] ?? null);
                if ($booked_amount === null) {
                    /* TRANSLATORS: %s is a currency code, such as USD. */
                    $this->investingNote($domain, sprintf(_('%1$s was skipped: %2$s'), $label,
                        sprintf(_('No conversion rate into %s could be found.'), (string) $booked[1])));
                    return null;
                }
            }
            $values = $extra + array('type' => $type, 'date' => $date, 'amount' => $amount, 'currency_id' => $currency_id,
                'booked_amount' => $booked_amount, 'booked_currency_id' => (int) $booked[0], 'source' => DomainLedger::SOURCE_IMPORTED,
                'marketplace_id' => $marketplace_id);
            unset($values['not_before']);
            return array(DomainLedger::book($pdo, $history_op, $domain_id, $values, $user_id, $timestamp), $date);
        };

        $methods = array('hand' => DomainLedger::METHOD_HAND, 'aftermarket' => DomainLedger::METHOD_AFTERMARKET,
            'auction' => DomainLedger::METHOD_AUCTION, 'backorder' => DomainLedger::METHOD_BACKORDER, 'other' => DomainLedger::METHOD_OTHER);
        $method = $methods[strtolower($c['acquisition_method'])] ?? ($c['acquisition_method'] === '' ? DomainLedger::METHOD_OTHER : 0);
        $years = 0;
        $purchase_ok = true;
        if ($c['purchase_price'] !== '') {
            if ($method === 0) {
                $this->investingNote($domain, sprintf(_('%1$s was skipped: %2$s'), _('Its purchase'),
                    _('Its acquisition method should be hand, aftermarket, auction, backorder, or other.')));
                $purchase_ok = false;
            } elseif ($c['purchase_years'] !== '') {
                // Years (1 to 10, or blank, stored as 0) are kept only for Hand Registered
                $years = preg_match('/^(10|[1-9])$/', $c['purchase_years']) ? (int) $c['purchase_years'] : 0;
                if ($years === 0) {
                    /* TRANSLATORS: %s is the most years a renewal can pay for, 10. */
                    $this->investingNote($domain, sprintf(_('%1$s was skipped: %2$s'), _('Its purchase'),
                        sprintf(_('Enter a whole number of years from 1 to %s, or leave it blank.'), DomainLedger::MAX_YEARS)));
                    $purchase_ok = false;
                }
                if ($method !== DomainLedger::METHOD_HAND) $years = 0;
            }
        }
        // A Hand Registered Purchase has no marketplace
        $purchase = $purchase_ok ? $book('purchase', DomainLedger::TYPE_PURCHASE, array('method' => $method, 'years' => $years)
            + ($method === DomainLedger::METHOD_HAND ? array('marketplace_id' => 0) : array())) : null;
        $sale = $book('sale', DomainLedger::TYPE_SALE, array('period_id' => $purchase !== null ? $purchase[0] : 0)
            + ($purchase !== null ? array('not_before' => $purchase[1]) : array()));

        // A Sale recorded for a domain imported as Sold sets its closing date (any other Sold or Expired one stays Unknown)
        if ($sale !== null && $active === DomainLedger::STATUS_SOLD && DomainLedger::statusColumnsAvailable($pdo)) {
            $stmt = $pdo->prepare("
                UPDATE domains
                SET status_date = :status_date
                WHERE id = :domain_id");
            $stmt->bindValue('status_date', $sale[1], \PDO::PARAM_STR);
            $stmt->bindValue('domain_id', (int) $domain_id, \PDO::PARAM_INT);
            $stmt->execute();
        }
    }

    // fgetcsv() returns a blank line as a single null field.
    protected function isBlankRow($row)
    {
        return count($row) === 1 && $row[0] === null;
    }

}
