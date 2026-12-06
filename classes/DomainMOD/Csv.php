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
    const COLUMNS = 64; // the number of columns in the CSV Import Template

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
                if ($added === true && $parent) $this->look_like_subdomains[$domain] = $parent['name'];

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
            if (count($row) === self::COLUMNS) continue;

            // Only the first few are kept, since a large file could have millions.
            $this->invalid_row_count++;
            if (count($this->invalid_rows) < 10) $this->invalid_rows[] = $row_number;

        }

        fclose($handle);

        return $this->invalid_row_count === 0;
    }

    // fgetcsv() returns a blank line as a single null field.
    protected function isBlankRow($row)
    {
        return count($row) === 1 && $row[0] === null;
    }

}
