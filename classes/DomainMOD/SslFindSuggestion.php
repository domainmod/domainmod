<?php
/**
 * /classes/DomainMOD/SslFindSuggestion.php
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
 * The Dashboard's one-time suggestion to turn on Find Missing SSL Certificates, a task new in 4.28.0 that's off by
 * default, since it adds certificates (and their providers and accounts) to people's data. It works as
 * RefreshSuggestion does: the 4.28.0 database update sets settings.ssl_find_suggestion while the task is off, and
 * administrators see the suggestion until they turn the task on or press its Hide button. A fresh install, which
 * imports certificates through the SSL Queue, never sets it.
 */
class SslFindSuggestion extends RefreshSuggestion
{
    const TASK_SLUG = 'ssl-find';
    const COLUMN = 'ssl_find_suggestion';
    const ICON = 'bi-search';

    public static function summary()
    {
        return _('Turn on Find Missing SSL Certificates');
    }

    protected static function message()
    {
        return _("Find Missing SSL Certificates is a new task that looks up the sites of your live domains and subdomains that have no live SSL certificate in DomainMOD, and adds any certificate it finds through the SSL Queue. It's off by default, since it adds certificates, providers, and accounts to your data, and you can turn it on in the %sTask Scheduler%s.");
    }

    public static function clearedMessage()
    {
        return _("The suggestion won't be shown again. You can turn on Find Missing SSL Certificates in the %sTask Scheduler%s at any time.");
    }

} //@formatter:on
