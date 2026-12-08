<?php
/**
 * /classes/DomainMOD/SubdomainBulk.php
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
 * The Bulk Updater's Add Subdomains (bulk/subdomains/): the pasted list of hostnames, where each one goes, the preview
 * kept in the session under a token (see BulkPreviewTokens), and the choices Apply checks against it. The page draws
 * the form, the preview, and the result, Subdomains::addMany() writes, and this class does the rest, so it can be tested.
 *
 * Each valid, distinct hostname falls into one group, checked in this order: already a subdomain, already a domain, no
 * stored domain it sits under, ready (the most specific stored domain name it sits under is on one domain row), or a
 * choice (that name is on more than one row, so the preview asks which one, once for all the hostnames under it). Only
 * the most specific name is used, and a subdomain is never a parent, so two hostnames on the list never become each
 * other's parents.
 */
class SubdomainBulk
{
    const ACTION = 'ASD';                               // the action's code in the Bulk Updater's menu
    const HISTORY_ACTION = 'bulk_ASD';                  // the Change History's action name
    const SESSION_KEY = 's_subdomain_bulk_previews';    // where the previews are kept (see BulkPreviewTokens)
    const MAX_BYTES = SslBulk::MAX_BYTES;               // the most pasted text a list can be, in bytes
    const MAX_LINES = SslBulk::MAX_LINES;               // the most distinct entries a list can have
    const MAX_LINE_CHARS = SslBulk::MAX_LINE_CHARS;     // the longest a line can be, in characters
    const MAX_MENUS = 500;                              // the most domain choices one preview asks for
    const MAX_OPTIONS = 2000;                           // the most domain rows those choices can offer in all
    const SPARE_FIELDS = 20;                            // posted fields kept free for the token, the CSRF field, and the buttons
    const SKIP = 'skip';                                // a choice's "Don't add them" value

    // The groups a line falls into, and for the result, a hostname whose choice was "Don't add them"
    const INVALID = 'invalid';
    const SUBDOMAIN = 'subdomain';
    const DOMAIN = 'domain';
    const NO_DOMAIN = 'no_domain';
    const READY = 'ready';
    const CHOOSE = 'choose';
    const SKIPPED = 'skipped';

    protected $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /*
     * A typed line's hostname in its stored form (Domain::normalize(), which drops one root dot at the end), or '' when
     * it isn't a valid hostname: it doesn't normalize, has a wildcard or a space, is too long once stored (see
     * Subdomains::nameProblem()), or is a lone label with no dot
     */
    public static function storedName($typed)
    {
        $name = Domain::normalize(trim((string) $typed));
        if ($name === '' || Subdomains::nameProblem($name) !== '' || count(Subdomains::asciiLabels($name)) < 2) return '';
        return $name;
    }

    /*
     * The pasted list (already checked with SslBulk::rawValue()): array(lines, repeats, error). Each line is
     * array('typed', 'name'), its trimmed text and its stored form ('' when it isn't a valid hostname). Blank lines are
     * ignored, and a repeated line counts once (valid lines compared in their stored form, others as trimmed text),
     * keeping the first. Too much text (checked first), a line that's too long, or too many distinct entries is refused
     * before anything is read from the database, with the same limits as the SSL Certificates Bulk Updater.
     */
    public static function parseList($raw)
    {
        $raw = (string) $raw;
        if (strlen($raw) > self::MAX_BYTES) return array(array(), 0, 'bytes');

        $lines = array();
        $seen = array();
        $repeats = 0;
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $typed = trim($line);
            if ($typed === '') continue;
            // The pasted line as it is, spaces included
            if (mb_strlen($line, 'UTF-8') > self::MAX_LINE_CHARS) return array(array(), 0, 'length');
            $name = self::storedName($typed);
            $key = $name !== '' ? 'h:' . $name : 't:' . $typed;
            if (isset($seen[$key])) {
                $repeats++;
                continue;
            }
            $seen[$key] = true;
            // A repeated line counts once, so only distinct lines count toward the limit
            if (count($lines) >= self::MAX_LINES) return array(array(), 0, 'lines');
            $lines[] = array('typed' => $typed, 'name' => $name);
        }

        return array($lines, $repeats, '');
    }

    // The message for one of parseList()'s errors, or for an empty list
    public static function listMessage($error)
    {
        if ($error === 'bytes') {
            // TRANSLATORS: %s is a size, such as 100 KB.
            return sprintf(_('The list is longer than %s. Please split it and add each part on its own.'), '100 KB');
        }
        if ($error === 'lines') {
            // TRANSLATORS: %s is a number of lines
            return sprintf(ngettext('The list has more than %s line. Please split it and add each part on its own.',
                'The list has more than %s lines. Please split it and add each part on its own.', self::MAX_LINES),
                number_format(self::MAX_LINES));
        }
        if ($error === 'length') return SslBulk::listMessage('length');
        return _('Enter the subdomains to add');
    }

    /*
     * How many domain choices one preview can ask for: MAX_MENUS, or fewer when PHP's max_input_vars leaves less room
     * once SPARE_FIELDS are kept for the rest of the form
     */
    public static function menuLimit($max_input_vars)
    {
        $vars = (int) $max_input_vars;
        return $vars > 0 ? max(0, min(self::MAX_MENUS, $vars - self::SPARE_FIELDS)) : self::MAX_MENUS;
    }

    /*
     * Whether the choices a preview would ask for fit: $best is host => array('name', 'count') (see
     * Subdomains::bestParentsMany()), and every name stored on more than one row is one menu, offering each of its rows
     * once
     */
    public static function withinLimits(array $best, $menu_limit)
    {
        $menus = array();
        foreach ($best as $entry) {
            if ((int) $entry['count'] > 1) $menus[(string) $entry['name']] = (int) $entry['count'];
        }
        return count($menus) <= (int) $menu_limit && array_sum($menus) <= self::MAX_OPTIONS;
    }

    public static function tooManyChoicesMessage()
    {
        return _('This list needs more domain choices than one preview can show. Split the list, or add these subdomains one at a time.');
    }

    // The message under a choice left on nothing, or posted with something that isn't one of its options
    public static function choiceMessage()
    {
        return _("Choose a domain, or choose Don't add them.");
    }

    // The message for an apply that found the domains, the hostnames, or the settings changed since its preview
    public static function changedMessage()
    {
        return _('Domains, subdomains, or settings changed since the preview, so nothing was added. Please check this fresh preview.');
    }

    /*
     * Where each line goes (see the class comment), read in the caller's snapshot: array('rows', 'parents', 'choices'),
     * or null when the choices wouldn't fit (see withinLimits()). Each row is array('typed', 'name', 'group'), plus
     * 'id' (the stored subdomain's, for its edit link) for SUBDOMAIN, and 'parent' (its best name) for READY and CHOOSE.
     * 'parents' maps each best name to its domain rows, once (see Subdomains::bestParentsMany()), and 'choices' numbers
     * the names that need a choice from 1, in the order they first appear.
     */
    public function classify(array $lines, $menu_limit)
    {
        $names = array();
        foreach ($lines as $line) {
            if ($line['name'] !== '') $names[] = $line['name'];
        }
        $subdomains = Subdomains::storedNames($this->pdo, $names);
        $others = array();
        foreach ($names as $name) {
            if (!isset($subdomains[$name])) $others[] = $name;
        }
        $domains = Subdomains::storedDomainNames($this->pdo, $others);
        $rest = array();
        foreach ($others as $name) {
            if (!isset($domains[$name])) $rest[] = $name;
        }
        $parents = Subdomains::bestParentsMany($this->pdo, $rest, function (array $best) use ($menu_limit) {
            return self::withinLimits($best, $menu_limit);
        });
        if ($parents === null) return null;

        $rows = array();
        $by_name = array();
        $choices = array();
        foreach ($lines as $line) {
            $row = array('typed' => $line['typed'], 'name' => $line['name']);
            $name = $line['name'];
            if ($name === '') {
                $row['group'] = self::INVALID;
            } elseif (isset($subdomains[$name])) {
                $row['group'] = self::SUBDOMAIN;
                $row['id'] = (int) $subdomains[$name];
            } elseif (isset($domains[$name])) {
                $row['group'] = self::DOMAIN;
            } elseif (!isset($parents[$name])) {
                $row['group'] = self::NO_DOMAIN;
            } else {
                $parent = $parents[$name];
                $row['parent'] = $parent['name'];
                $by_name[$parent['name']] = $parent['rows'];
                $row['group'] = count($parent['rows']) === 1 ? self::READY : self::CHOOSE;
                if ($row['group'] === self::CHOOSE && !in_array($parent['name'], $choices, true)) $choices[] = $parent['name'];
            }
            $rows[] = $row;
        }

        return array('rows' => $rows, 'parents' => $by_name,
            'choices' => $choices ? array_combine(range(1, count($choices)), $choices) : array());
    }

    /*
     * Builds the preview of a form whose list has been read (parseList()): array(status, data). 'preview' gives the
     * preview's data, to save under a token, 'errors' gives field => message (the IP address or a hosting service gone,
     * a service cancelled, or too many services), and 'too_many' says the choices wouldn't fit (see withinLimits()).
     * Every read runs in one read-only snapshot, so they all see the same rows. $form is the form as it was filled in
     * (kept for Go Back): 'list', 'ip_id', 'service_ids', 'active', and 'notes' (as typed), and $notes is the notes as
     * they're saved (Sanitize::text()).
     */
    public function preview(array $form, array $lines, $repeats, $notes, $generation, $menu_limit)
    {
        return ListQuery::readInSnapshot($this->pdo, function () use ($form, $lines, $repeats, $notes, $generation, $menu_limit) {
            list($settings, $errors) = $this->readSettings((int) $form['ip_id'], $form['service_ids']);
            if ($errors) return array('errors', $errors);
            $classified = $this->classify($lines, $menu_limit);
            if ($classified === null) return array('too_many', array());
            $settings['active'] = (int) $form['active'] === Subdomains::LIVE ? Subdomains::LIVE : Subdomains::INACTIVE;
            $settings['notes'] = (string) $notes;
            return array('preview', array('action' => self::ACTION, 'form' => $form, 'generation' => (string) $generation,
                'settings' => $settings, 'repeats' => (int) $repeats) + $classified);
        });
    }

    /*
     * The chosen IP address and hosting services as the preview shows them: array(settings, errors). settings is
     * array('ip' => null or array('id', 'name', 'ip'), 'services' => id => array('name', 'label')), with each service's
     * raw name, for Apply to compare, and its label as Hosting::serviceMenu() gives it on the form (worked out from the
     * whole menu, so two services with the same name can't be confused). errors is field => message.
     */
    protected function readSettings($ip_id, array $service_ids)
    {
        $errors = array();
        $ip = null;
        if ($ip_id > 0) {
            $stmt = $this->pdo->prepare("SELECT id, `name`, ip FROM ip_addresses WHERE id = :id");
            $stmt->bindValue('id', $ip_id, \PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if ($row) {
                $ip = array('id' => (int) $row['id'], 'name' => (string) $row['name'], 'ip' => (string) $row['ip']);
            } else {
                $errors['new_ip_id'] = Subdomains::ipGoneMessage();
            }
        }

        $services = array();
        $service_ids = DomainHostingLinks::sortedIds($service_ids);
        if (count($service_ids) > DomainHostingLinks::MAX_SERVICES) {
            $errors[DomainHostingLinks::FIELD] = SubdomainHostingLinks::limitMessage();
        } elseif ($service_ids) {
            $found = array();
            foreach ($this->pdo->query("SELECT id, `name`, active FROM hosting_services WHERE id IN (" . implode(',', $service_ids) . ") ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $found[(int) $row['id']] = $row;
            }
            $labels = Hosting::serviceMenu($this->pdo, $service_ids);
            foreach ($service_ids as $service_id) {
                if (!isset($found[$service_id])) {
                    $errors[DomainHostingLinks::FIELD] = Hosting::serviceGoneMessage();
                    break;
                }
                if ((int) $found[$service_id]['active'] === Hosting::CANCELLED) {
                    $errors[DomainHostingLinks::FIELD] = Hosting::serviceCancelledMessage();
                    break;
                }
                $services[$service_id] = array('name' => (string) $found[$service_id]['name'],
                    'label' => (string) ($labels[$service_id] ?? $found[$service_id]['name']));
            }
        }

        return array(array('ip' => $ip, 'services' => $errors ? array() : $services), $errors);
    }

    /*
     * The posted choices, checked against the preview: array(chosen, errors), where chosen maps each menu's number to
     * the domain id it chose (as a string) or SKIP, and errors lists the numbers of the menus left on nothing or posted
     * with anything that isn't one of that name's domain ids in the preview or SKIP
     */
    public static function checkChoices(array $preview, $posted)
    {
        $posted = is_array($posted) ? $posted : array();
        $chosen = array();
        $errors = array();
        foreach ($preview['choices'] as $number => $name) {
            $value = $posted[$number] ?? null;
            $ids = array_map('strval', array_column($preview['parents'][$name] ?? array(), 'id'));
            if (is_string($value) && ($value === self::SKIP || in_array($value, $ids, true))) {
                $chosen[$number] = $value;
            } else {
                $errors[] = $number;
            }
        }
        return array($chosen, $errors);
    }

    /*
     * What Apply adds, once every choice is valid: array(add, skipped). add lists the rows Subdomains::addMany() takes,
     * each array('name', 'domain_id', 'domain', 'candidates'), the ready hostnames and the chosen ones, in the list's
     * order. skipped lists the rows whose choice was "Don't add them", in the same order. Every hostname under one name
     * shares that name's one candidates array, so a long list under a name stored on many rows holds its ids once.
     */
    public static function rowsToAdd(array $preview, array $chosen)
    {
        $numbers = array_flip($preview['choices']);
        $candidates = array();
        foreach ($preview['parents'] as $name => $parent_rows) {
            $candidates[$name] = array_map('intval', array_column($parent_rows, 'id'));
        }
        $add = array();
        $skipped = array();
        foreach ($preview['rows'] as $row) {
            if ($row['group'] !== self::READY && $row['group'] !== self::CHOOSE) continue;
            $parent_rows = $preview['parents'][$row['parent']];
            if ($row['group'] === self::READY) {
                $domain_id = (int) $parent_rows[0]['id'];
            } else {
                $choice = $chosen[$numbers[$row['parent']]] ?? self::SKIP;
                if ($choice === self::SKIP) {
                    $skipped[] = $row;
                    continue;
                }
                $domain_id = (int) $choice;
            }
            $add[] = array('name' => $row['name'], 'domain_id' => $domain_id, 'domain' => $row['parent'],
                'candidates' => $candidates[$row['parent']]);
        }
        return array($add, $skipped);
    }

    // The preview's rows in one group
    public static function rowsIn(array $preview, $group)
    {
        return array_values(array_filter($preview['rows'], function ($row) use ($group) {
            return $row['group'] === $group;
        }));
    }

    /*
     * The labels for a name's domain rows in a choice: each row's registrar account and owner, and where two rows would
     * show the same label, also its expiry date and its id, which is unique, so identical-looking rows can be told
     * apart. Labels are compared as the page shows them, with each run of whitespace as one space, so two that differ
     * only in their spacing count as the same. Returns id => label (plain text, stored as Sanitize::text() keeps it).
     */
    public static function choiceLabels(array $rows)
    {
        $shown = function ($label) {
            return trim(preg_replace('/\s+/u', ' ', (string) $label));
        };
        $counts = array_count_values(array_map(function ($row) use ($shown) {
            return $shown($row['label']);
        }, $rows));
        $labels = array();
        foreach ($rows as $row) {
            $label = (string) $row['label'];
            if ($counts[$shown($label)] > 1) {
                // TRANSLATORS: a domain choice's label when two rows look the same: %1$s is the registrar account and owner, %2$s the expiry date, and %3$s the domain's id number.
                $label = sprintf(_('%1$s, expires %2$s, ID %3$s'), $label, (string) $row['expiry_date'], (int) $row['id']);
            }
            $labels[(int) $row['id']] = $label;
        }
        return $labels;
    }

    /*
     * Why a line can't be added, or wasn't, by its group, as HTML: the translated text escaped, with $name_html (the
     * hostname, already escaped and set apart for right-to-left languages, or linked) put in its place
     */
    public static function reasonHtml($group, $name_html)
    {
        $esc = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        };
        if ($group === self::SUBDOMAIN) return sprintf($esc(_('%s is already a subdomain.')), $name_html);
        if ($group === self::DOMAIN) {
            return sprintf($esc(_('%1$s is already in %2$s as a domain, so it can\'t also be a subdomain.')), $name_html, $esc(SOFTWARE_TITLE));
        }
        if ($group === self::NO_DOMAIN) {
            return sprintf($esc(_('%1$s isn\'t under any domain in %2$s. Add its domain first.')), $name_html, $esc(SOFTWARE_TITLE));
        }
        if ($group === self::SKIPPED) return sprintf($esc(_("%s wasn't added, since you chose not to add the hostnames under its domain.")), $name_html);
        return sprintf($esc(_("%s isn't a valid hostname.")), $name_html);
    }

} //@formatter:on
